<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

enum ParafiscalMutationStatus: string
{
    case SETTLED = 'settled';
    case REVERTED = 'reverted';
    case VALIDATION_FAILED = 'validation_failed';
    case INVALID_IDENTIFIER = 'invalid_identifier';
    case NOT_FOUND = 'not_found';
}
