<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

/**
 * Raw unvalidated input for settling or updating a quarterly Parafiscal Period.
 */
final class ParafiscalSettlementInput
{
    public function __construct(
        public readonly string $periodKey,
        public readonly string $propertyId,
        public readonly string $settledAmountRaw,
        public readonly string $paymentDate,
        public readonly string $referenceCode = '',
        public readonly string $notes = ''
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(string $periodKey, string $propertyId, array $data): self
    {
        return new self(
            periodKey: strtoupper(trim($periodKey)),
            propertyId: trim($propertyId),
            settledAmountRaw: trim((string) ($data['settled_amount'] ?? '')),
            paymentDate: trim((string) ($data['payment_date'] ?? '')),
            referenceCode: (string) ($data['reference_code'] ?? ''),
            notes: (string) ($data['notes'] ?? '')
        );
    }

    /**
     * @return array<string, string>
     */
    public function toFormArray(): array
    {
        return [
            'settled_amount' => $this->settledAmountRaw,
            'payment_date' => $this->paymentDate,
            'reference_code' => $this->referenceCode,
            'notes' => $this->notes,
        ];
    }
}
