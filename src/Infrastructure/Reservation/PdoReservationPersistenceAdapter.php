<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Reservation;

use DateTimeImmutable;
use PDO;
use Throwable;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\Port\ReservationPersistencePort;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;

/**
 * Production PDO persistence adapter for reservation storage and concurrency controls.
 */
final class PdoReservationPersistenceAdapter implements ReservationPersistencePort
{
    private ReservationRepositoryInterface $repository;

    public function __construct(
        private readonly PDO $pdo,
        ?ReservationRepositoryInterface $repository = null
    ) {
        $this->repository = $repository ?? new PdoReservationRepository($this->pdo);
    }

    /**
     * @inheritDoc
     */
    public function getReservation(string $reservationUid): ?Reservation
    {
        return $this->repository->findByUid($reservationUid);
    }

    /**
     * @inheritDoc
     */
    public function findByPaymentId(string $paymentId): ?Reservation
    {
        $cleanPaymentId = trim($paymentId);
        if ($cleanPaymentId === '') {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT reservation_uid FROM reservations WHERE mercadopago_payment_id = :payment_id ORDER BY id DESC LIMIT 1'
            );
            $stmt->execute([':payment_id' => $cleanPaymentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false && isset($row['reservation_uid']) && is_string($row['reservation_uid'])) {
                return $this->repository->findByUid($row['reservation_uid']);
            }
        } catch (Throwable $e) {
            error_log('[ReservationPersistencePort::findByPaymentId Error] ' . $e->getMessage());
            return null;
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function save(Reservation $reservation): Reservation
    {
        return $this->repository->save($reservation);
    }

    /**
     * @inheritDoc
     */
    public function holdAtomic(
        Reservation $reservation,
        ?DateTimeImmutable $now = null
    ): Reservation {
        return $this->repository->holdAtomic($reservation, $now);
    }

    /**
     * @inheritDoc
     */
    public function recordRefund(array $data): void
    {
        $this->repository->recordRefund($data);
    }

    /**
     * @inheritDoc
     */
    public function hasRefund(
        string $reservationUid,
        ?string $mercadopagoRefundId = null,
        ?string $source = null
    ): bool {
        if ($mercadopagoRefundId !== null && trim($mercadopagoRefundId) !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT id FROM reservation_refunds WHERE mercadopago_refund_id = :mp_refund_id LIMIT 1'
            );
            $stmt->execute([':mp_refund_id' => trim($mercadopagoRefundId)]);
            return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        }

        if ($source !== null && trim($source) !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT id FROM reservation_refunds WHERE reservation_uid = :uid AND source = :source LIMIT 1'
            );
            $stmt->execute([
                ':uid' => $reservationUid,
                ':source' => trim($source),
            ]);
            return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id FROM reservation_refunds WHERE reservation_uid = :uid LIMIT 1'
        );
        $stmt->execute([':uid' => $reservationUid]);
        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /**
     * @inheritDoc
     */
    public function getVerifiedGatewayRefundedAmount(string $reservationUid): float
    {
        $stmt = $this->pdo->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM reservation_refunds
            WHERE reservation_uid = :uid
              AND LOWER(TRIM(status)) = 'approved'
              AND mercadopago_refund_id IS NOT NULL
              AND TRIM(mercadopago_refund_id) != ''
        ");
        $stmt->execute([':uid' => $reservationUid]);
        $val = $stmt->fetchColumn();

        return round(max(0.0, is_numeric($val) ? (float) $val : 0.0), 2);
    }

    /**
     * @inheritDoc
     */
    public function findPaymentIdByIdempotencyKey(string $key): ?string
    {
        $cleanKey = trim($key);
        if ($cleanKey === '') {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT payment_id FROM payment_idempotency WHERE idempotency_key = :key LIMIT 1'
            );
            $stmt->execute([':key' => $cleanKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false && isset($row['payment_id'])) {
                return (string) $row['payment_id'];
            }
        } catch (Throwable) {
            // Silently tolerate unmigrated environments
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function recordIdempotencyKey(string $key, string $paymentId): void
    {
        $cleanKey = trim($key);
        if ($cleanKey === '') {
            return;
        }

        try {
            $stmt = $this->pdo->prepare('
                INSERT INTO payment_idempotency (idempotency_key, payment_id)
                VALUES (:key, :pay_id)
            ');
            $stmt->execute([
                ':key' => $cleanKey,
                ':pay_id' => trim($paymentId),
            ]);
        } catch (Throwable) {
            // Silently tolerate duplicate keys or unmigrated environments
        }
    }

    /**
     * @inheritDoc
     */
    public function executeInTransaction(callable $operation): mixed
    {
        $alreadyInTransaction = $this->pdo->inTransaction();
        if (!$alreadyInTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $operation();
            if (!$alreadyInTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if (!$alreadyInTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
