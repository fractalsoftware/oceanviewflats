<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

enum StayWindowDisposition: string
{
    case OWNER_STAY = 'owner_stay';
    case CONFIRMED_COMMERCIAL = 'confirmed_commercial';
    case CANCELLED_SETTLED = 'cancelled_settled';
}
