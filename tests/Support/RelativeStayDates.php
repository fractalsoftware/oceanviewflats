<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Generates wall-clock-independent stay dates in Colombia time (America/Bogota, ADR 0009).
 */
final class RelativeStayDates
{
    public const TIMEZONE = 'America/Bogota';

    /**
     * Returns today's midnight instant in Colombia time (America/Bogota) for pinning paired relative calculations.
     */
    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone(self::TIMEZONE));
    }

    /**
     * Generates a non-concluded upcoming check-in / check-out pair in Colombia time.
     *
     * @return array{0: string, 1: string}
     */
    public static function future(int $offsetDays = 30, int $nights = 4, ?DateTimeImmutable $referenceNow = null): array
    {
        if ($offsetDays < 0 || $nights < 1) {
            throw new InvalidArgumentException('offsetDays must be >= 0 and nights must be >= 1.');
        }

        $today = self::colombiaToday($referenceNow);

        return [
            $today->modify("+{$offsetDays} days")->format('Y-m-d'),
            $today->modify('+' . ($offsetDays + $nights) . ' days')->format('Y-m-d'),
        ];
    }

    /**
     * Generates a concluded past check-in / check-out pair in Colombia time (check-out strictly before today).
     *
     * @return array{0: string, 1: string}
     */
    public static function past(int $daysBeforeToday = 30, int $nights = 4, ?DateTimeImmutable $referenceNow = null): array
    {
        if ($daysBeforeToday < 1 || $nights < 1) {
            throw new InvalidArgumentException('daysBeforeToday must be >= 1 and nights must be >= 1.');
        }

        $today = self::colombiaToday($referenceNow);
        $checkOut = $today->modify("-{$daysBeforeToday} days");
        $checkIn = $checkOut->modify("-{$nights} days");

        return [
            $checkIn->format('Y-m-d'),
            $checkOut->format('Y-m-d'),
        ];
    }

    /**
     * Returns a single calendar date offset from today in Colombia time.
     */
    public static function date(int $offsetDays, ?DateTimeImmutable $referenceNow = null): string
    {
        $modifier = $offsetDays >= 0 ? "+{$offsetDays} days" : "{$offsetDays} days";

        return self::colombiaToday($referenceNow)->modify($modifier)->format('Y-m-d');
    }

    private static function colombiaToday(?DateTimeImmutable $referenceNow = null): DateTimeImmutable
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        if ($referenceNow === null) {
            return self::today();
        }

        return $referenceNow->setTimezone($tz)->setTime(0, 0, 0);
    }
}
