<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation\Port;

use DateTimeImmutable;
use OceanViewFlats\Domain\Reservation\Reservation;

/**
 * Hexagonal persistence port for reservation storage and concurrency locks.
 */
interface ReservationPersistencePort
{
    /**
     * Retrieves a reservation by unique business reservation UID (e.g. ovf_..., res-man-...).
     */
    public function getReservation(string $reservationUid): ?Reservation;

    /**
     * Retrieves a reservation by its external payment gateway transaction ID.
     */
    public function findByPaymentId(string $paymentId): ?Reservation;

    /**
     * Persists a reservation entity (insert or update).
     */
    public function save(Reservation $reservation): Reservation;

    /**
     * Atomically validates that no active reservation overlaps the requested dates and persists the hold.
     * Throws ReservationConflictException if a collision occurs.
     */
    public function holdAtomic(
        Reservation $reservation,
        ?DateTimeImmutable $now = null
    ): Reservation;

    /**
     * Records a refund ledger entry associated with a reservation UID.
     *
     * @param array<string, mixed> $data
     */
    public function recordRefund(array $data): void;

    /**
     * Checks whether a refund entry already exists (for idempotent webhook reconciliation).
     */
    public function hasRefund(
        string $reservationUid,
        ?string $mercadopagoRefundId = null,
        ?string $source = null
    ): bool;

    /**
     * Returns the verified Mercado Pago Gateway Refund sum for a reservation UID:
     * strictly the sum of approved refund ledger rows with a non-null, non-empty
     * external Mercado Pago refund identifier (ADR 0011).
     */
    public function getVerifiedGatewayRefundedAmount(string $reservationUid): float;

    /**
     * Looks up a previously processed gateway payment ID by Idempotency Key.
     */
    public function findPaymentIdByIdempotencyKey(string $key): ?string;

    /**
     * Records a processed Idempotency Key → payment ID mapping.
     */
    public function recordIdempotencyKey(string $key, string $paymentId): void;

    /**
     * Executes the given callable within a database transaction.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function executeInTransaction(callable $operation): mixed;
}
