<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

enum FinancialCsvDataset: string
{
    case OPERATIONAL_EXPENSES = 'operational_expenses';
    case ATTRIBUTED_RESERVATIONS = 'attributed_reservations';
}
