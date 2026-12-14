<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Reservation\InMemory;

use DateTimeImmutable;
use OceanViewFlats\Domain\Reservation\InMemoryReservationRepository;
use OceanViewFlats\Domain\Reservation\Port\ReservationPersistencePort;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationConflictException;

use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;

/**
 * In-memory test adapter for ReservationPersistencePort with rollback simulation.
 */
class InMemoryReservationPersistenceAdapter implements ReservationPersistencePort
{
    /**
     * @var array<string, Reservation>
     */
    private array $reservations = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $refunds = [];

    /**
     * @var array<string, string>
     */
    private array $idempotencyKeys = [];

    private ?ReservationRepositoryInterface $repository;

    /**
     * @param list<Reservation> $initialReservations
     */
    public function __construct(
        array $initialReservations = [],
        ?ReservationRepositoryInterface $repository = null
    ) {
        $this->repository = $repository;
        foreach ($initialReservations as $reservation) {
            $this->reservations[$reservation->reservationUid] = $reservation;
            $this->repository?->save($reservation);
        }
        if ($this->repository instanceof InMemoryReservationRepository) {
            foreach ($this->repository->all() as $res) {
                $this->reservations[$res->reservationUid] = $res;
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function getReservation(string $reservationUid): ?Reservation
    {
        if (isset($this->reservations[$reservationUid])) {
            return $this->reservations[$reservationUid];
        }

        if ($this->repository !== null) {
            $reservation = $this->repository->findByUid($reservationUid);
            if ($reservation !== null) {
                $this->reservations[$reservationUid] = $reservation;
                return $reservation;
            }
        }

        return null;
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

        foreach ($this->reservations as $reservation) {
            if ($reservation->mercadopagoPaymentId === $cleanPaymentId) {
                return $reservation;
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function save(Reservation $reservation): Reservation
    {
        $this->reservations[$reservation->reservationUid] = $reservation;
        $this->repository?->save($reservation);
        return $reservation;
    }

    /**
     * @inheritDoc
     */
    public function holdAtomic(
        Reservation $reservation,
        ?DateTimeImmutable $now = null
    ): Reservation {
        foreach ($this->reservations as $existing) {
            if ($existing->reservationUid === $reservation->reservationUid) {
                continue;
            }

            if ($existing->propertyId !== $reservation->propertyId) {
                continue;
            }

            if ($existing->overlaps($reservation->checkIn, $reservation->checkOut) && $existing->isHolding($now)) {
                throw ReservationConflictException::forDates(
                    $reservation->propertyId,
                    $reservation->checkIn,
                    $reservation->checkOut,
                    sprintf('Dates conflict with active reservation %s', $existing->reservationUid)
                );
            }
        }

        $this->reservations[$reservation->reservationUid] = $reservation;
        $this->repository?->save($reservation);
        return $reservation;
    }

    /**
     * @inheritDoc
     */
    public function recordRefund(array $data): void
    {
        $this->refunds[] = $data;
        $this->repository?->recordRefund($data);
    }

    /**
     * @inheritDoc
     */
    public function hasRefund(
        string $reservationUid,
        ?string $mercadopagoRefundId = null,
        ?string $source = null
    ): bool {
        foreach ($this->refunds as $refund) {
            if ($mercadopagoRefundId !== null && trim($mercadopagoRefundId) !== '') {
                if (($refund['mercadopago_refund_id'] ?? null) === trim($mercadopagoRefundId)) {
                    return true;
                }
                continue;
            }

            if (($refund['reservation_uid'] ?? null) !== $reservationUid) {
                continue;
            }

            if ($source !== null && trim($source) !== '') {
                if (($refund['source'] ?? null) === trim($source)) {
                    return true;
                }
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @inheritDoc
     */
    public function getVerifiedGatewayRefundedAmount(string $reservationUid): float
    {
        $sum = 0.0;
        foreach ($this->refunds as $refund) {
            if (($refund['reservation_uid'] ?? null) !== $reservationUid) {
                continue;
            }

            $status = strtolower(trim((string) ($refund['status'] ?? 'approved')));
            if ($status !== 'approved') {
                continue;
            }

            $mpRefundId = $refund['mercadopago_refund_id'] ?? null;
            if (!is_scalar($mpRefundId) || trim((string) $mpRefundId) === '') {
                continue;
            }

            $sum += (float) ($refund['amount'] ?? 0.0);
        }

        return round(max(0.0, $sum), 2);
    }

    /**
     * @inheritDoc
     */
    public function findPaymentIdByIdempotencyKey(string $key): ?string
    {
        $cleanKey = trim($key);
        return $cleanKey !== '' && isset($this->idempotencyKeys[$cleanKey])
            ? $this->idempotencyKeys[$cleanKey]
            : null;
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

        if (!isset($this->idempotencyKeys[$cleanKey])) {
            $this->idempotencyKeys[$cleanKey] = trim($paymentId);
        }
    }

    /**
     * @inheritDoc
     */
    public function executeInTransaction(callable $operation): mixed
    {
        $snapshotReservations = $this->reservations;
        $snapshotRefunds = $this->refunds;
        $snapshotIdempotency = $this->idempotencyKeys;

        try {
            return $operation();
        } catch (\Throwable $e) {
            $this->reservations = $snapshotReservations;
            $this->refunds = $snapshotRefunds;
            $this->idempotencyKeys = $snapshotIdempotency;
            throw $e;
        }
    }

    /**
     * @return array<string, Reservation>
     */
    public function all(): array
    {
        return $this->reservations;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRefunds(): array
    {
        return $this->refunds;
    }

    /**
     * @return array<string, string>
     */
    public function getIdempotencyKeys(): array
    {
        return $this->idempotencyKeys;
    }

    public function clear(): void
    {
        $this->reservations = [];
        $this->refunds = [];
        $this->idempotencyKeys = [];
    }
}
