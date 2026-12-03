<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

/**
 * Raw unvalidated input for creating or updating an Operational Expense,
 * preserving exact Admin User input strings when validation fails.
 */
final class ExpenseInput
{
    public function __construct(
        public readonly string $propertyId,
        public readonly string $category,
        public readonly string $title,
        public readonly string $amountRaw,
        public readonly string $expenseDate,
        public readonly string $vendorName = '',
        public readonly string $referenceCode = '',
        public readonly string $reservationUid = '',
        public readonly string $notes = ''
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            propertyId: trim((string) ($data['property_id'] ?? '')),
            category: trim((string) ($data['category'] ?? '')),
            title: (string) ($data['title'] ?? ''),
            amountRaw: trim((string) ($data['amount'] ?? '')),
            expenseDate: trim((string) ($data['expense_date'] ?? '')),
            vendorName: (string) ($data['vendor_name'] ?? ''),
            referenceCode: (string) ($data['reference_code'] ?? ''),
            reservationUid: (string) ($data['reservation_uid'] ?? ''),
            notes: (string) ($data['notes'] ?? '')
        );
    }

    /**
     * @return array<string, string>
     */
    public function toFormArray(): array
    {
        return [
            'property_id' => $this->propertyId,
            'category' => $this->category,
            'title' => $this->title,
            'amount' => $this->amountRaw,
            'expense_date' => $this->expenseDate,
            'vendor_name' => $this->vendorName,
            'reference_code' => $this->referenceCode,
            'reservation_uid' => $this->reservationUid,
            'notes' => $this->notes,
        ];
    }
}
