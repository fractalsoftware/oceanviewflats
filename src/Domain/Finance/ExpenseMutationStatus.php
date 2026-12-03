<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

enum ExpenseMutationStatus: string
{
    case SAVED = 'saved';
    case DELETED = 'deleted';
    case VALIDATION_FAILED = 'validation_failed';
    case NOT_FOUND = 'not_found';
    case PERSISTENCE_FAILED = 'persistence_failed';
}
