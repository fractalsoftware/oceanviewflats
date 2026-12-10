<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use PHPUnit\Framework\TestCase;

final class RelativeStayDatesTest extends TestCase
{
    public function testFutureStayDatesAreNonConcludedUnderAdr0009(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(30, 5);

        $reservation = new Reservation(
            reservationUid: 'ovf_future_test',
            propertyId: '1606',
            guestName: 'Future Guest',
            guestEmail: 'future@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED
        );

        $this->assertFalse($reservation->isConcluded());
        $this->assertSame(5, (int) (new DateTimeImmutable($checkIn))->diff(new DateTimeImmutable($checkOut))->days);
    }

    public function testPastStayDatesAreConcludedUnderAdr0009(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::past(30, 4);

        $reservation = new Reservation(
            reservationUid: 'ovf_past_test',
            propertyId: '1606',
            guestName: 'Past Guest',
            guestEmail: 'past@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1200000.0,
            status: ReservationStatus::CONFIRMED
        );

        $this->assertTrue($reservation->isConcluded());
        $this->assertSame(4, (int) (new DateTimeImmutable($checkIn))->diff(new DateTimeImmutable($checkOut))->days);
    }

    public function testColombiaTimezoneBoundaryIsUsedWhenComputingRelativeDates(): void
    {
        // 2029-05-02 02:30:00 UTC is still 2029-05-01 21:30:00 in America/Bogota (UTC-5)
        $utcAfterMidnight = new DateTimeImmutable('2029-05-02 02:30:00', new DateTimeZone('UTC'));

        $this->assertSame(['2029-05-11', '2029-05-15'], RelativeStayDates::future(10, 4, $utcAfterMidnight));
        $this->assertSame(['2029-04-21', '2029-04-26'], RelativeStayDates::past(5, 5, $utcAfterMidnight));
        $this->assertSame('2029-05-01', RelativeStayDates::date(0, $utcAfterMidnight));
        $this->assertSame('2029-04-30', RelativeStayDates::date(-1, $utcAfterMidnight));
    }

    public function testTodayReturnsMidnightInColombiaTimezone(): void
    {
        $today = RelativeStayDates::today();

        $this->assertSame(RelativeStayDates::TIMEZONE, $today->getTimezone()->getName());
        $this->assertSame('00:00:00', $today->format('H:i:s'));
    }

    public function testInvalidArgumentsThrowInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RelativeStayDates::past(0, 4);
    }
}
