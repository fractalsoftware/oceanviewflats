<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Domain\Reservation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Payment\BookingPaymentRequest;
use OceanViewFlats\Domain\Payment\InMemoryPaymentGateway;
use OceanViewFlats\Domain\Payment\PaymentDetails;
use OceanViewFlats\Domain\Payment\PaymentGatewayException;
use OceanViewFlats\Domain\Payment\PaymentGatewayInterface;
use OceanViewFlats\Domain\Payment\PaymentGatewayResult;
use OceanViewFlats\Domain\Payment\PaymentIntent;
use OceanViewFlats\Domain\Quote\QuoteEngine;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\CancellationRequest;
use OceanViewFlats\Domain\Reservation\CancellationSettlementAdjustmentRequest;
use OceanViewFlats\Domain\Reservation\CancellationSettlementMode;
use OceanViewFlats\Domain\Reservation\ChannelBlock;
use OceanViewFlats\Domain\Reservation\DirectHoldRequest;
use OceanViewFlats\Domain\Reservation\DraftPaymentDetails;
use OceanViewFlats\Domain\Reservation\ExcessiveRefundException;
use OceanViewFlats\Domain\Reservation\GatewayRefundException;
use OceanViewFlats\Domain\Reservation\InMemoryChannelBlockSource;
use OceanViewFlats\Domain\Reservation\InMemoryMaintenanceBlockSource;
use OceanViewFlats\Domain\Reservation\InMemoryReservationRepository;
use OceanViewFlats\Domain\Reservation\InvalidReservationStateException;
use OceanViewFlats\Domain\Reservation\Port\ReservationPersistencePort;
use OceanViewFlats\Domain\Reservation\PrimaryGuest;
use OceanViewFlats\Domain\Reservation\RefundInstruction;
use OceanViewFlats\Domain\Reservation\RefundReceipt;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationConflictException;
use OceanViewFlats\Domain\Reservation\ReservationDraft;
use OceanViewFlats\Domain\Reservation\ReservationLedger;
use OceanViewFlats\Domain\Reservation\ReservationLifecycleEngine;
use OceanViewFlats\Domain\Reservation\ReservationNotFoundException;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use OceanViewFlats\Domain\Reservation\ReservationValidationException;
use OceanViewFlats\Infrastructure\Reservation\InMemory\InMemoryAuditAdapter;
use OceanViewFlats\Infrastructure\Reservation\InMemory\InMemoryLifecycleEventPublisherAdapter;
use OceanViewFlats\Infrastructure\Reservation\InMemory\InMemoryReservationPersistenceAdapter;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use PHPUnit\Framework\TestCase;

/**
 * Authoritative unit test suite for ReservationLifecycleEngine (ADR 0011).
 * Tests all lifecycle invariants, checkout settlement, webhook reconciliation,
 * hexagonal ports, and error boundaries in-memory.
 */
final class ReservationLifecycleEngineTest extends TestCase
{
    private InMemoryReservationRepository $repository;
    private InMemoryChannelBlockSource $channelBlockSource;
    private InMemoryMaintenanceBlockSource $maintenanceBlockSource;
    private ReservationLedger $ledger;
    private InMemoryReservationPersistenceAdapter $persistenceAdapter;
    private InMemoryPaymentGateway $paymentGateway;
    private InMemoryLifecycleEventPublisherAdapter $eventPublisherAdapter;
    private InMemoryAuditAdapter $auditAdapter;
    private QuoteEngine $quoteEngine;
    private ReservationLifecycleEngine $engine;
    private DateTimeZone $tz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tz = new DateTimeZone('America/Bogota');
        $this->repository = new InMemoryReservationRepository();
        $this->channelBlockSource = new InMemoryChannelBlockSource();
        $this->maintenanceBlockSource = new InMemoryMaintenanceBlockSource();

        $this->ledger = new ReservationLedger(
            repository: $this->repository,
            channelBlockSource: $this->channelBlockSource,
            maintenanceBlockSource: $this->maintenanceBlockSource
        );

        $this->persistenceAdapter = new InMemoryReservationPersistenceAdapter([], $this->repository);
        $this->paymentGateway = new InMemoryPaymentGateway();
        $this->eventPublisherAdapter = new InMemoryLifecycleEventPublisherAdapter();
        $this->auditAdapter = new InMemoryAuditAdapter();
        $this->quoteEngine = QuoteEngine::createDefault();

        $this->engine = new ReservationLifecycleEngine(
            persistencePort: $this->persistenceAdapter,
            paymentGateway: $this->paymentGateway,
            eventPublisherPort: $this->eventPublisherAdapter,
            auditPort: $this->auditAdapter,
            ledger: $this->ledger,
            quoteEngine: $this->quoteEngine
        );
    }

    // =========================================================================
    // 1. DIRECT HOLD INVARIANTS (ADR 0003 & ADR 0004)
    // =========================================================================

    public function testHoldDirectCreatesPendingPaymentWithCalculatedQuoteAndExpiresAt(): void
    {
        $guest = PrimaryGuest::create('Carlos Vives', 'carlos@example.com', '+573001234567', 'es');
        $request = DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: '2026-08-10',
            checkOut: '2026-08-14',
            primaryGuest: $guest,
            paymentMethodId: 'credit_card',
            customHoldMinutes: 45,
            notes: 'Late check-in requested'
        );

        $result = $this->engine->holdDirect($request);

        $reservation = $result->reservation;
        $this->assertSame('1606', $reservation->propertyId);
        $this->assertSame('2026-08-10', $reservation->checkIn);
        $this->assertSame('2026-08-14', $reservation->checkOut);
        $this->assertSame(ReservationStatus::PENDING_PAYMENT, $reservation->status);
        $this->assertSame('credit_card', $reservation->paymentMethodId);
        $this->assertSame('web', $reservation->source);
        $this->assertNotEmpty($reservation->doorCode);
        $this->assertFalse($reservation->registryCompleted);
        $this->assertGreaterThan(0.0, $reservation->totalPrice);
        $this->assertSame($result->quote->totalCop(), $reservation->totalPrice);

        // Hold expiration check (approx 45 minutes)
        $now = new DateTimeImmutable('now', $this->tz);
        $diffMinutes = ($result->holdExpiresAt->getTimestamp() - $now->getTimestamp()) / 60;
        $this->assertEqualsWithDelta(45, $diffMinutes, 2);

        // Verify persistence & audit
        $saved = $this->persistenceAdapter->getReservation($reservation->reservationUid);
        $this->assertNotNull($saved);
        $this->assertSame($reservation->reservationUid, $saved->reservationUid);

        $auditRecords = $this->auditAdapter->getRecords();
        $this->assertCount(1, $auditRecords);
        $this->assertSame('direct_hold_created', $auditRecords[0]['action']);
        $this->assertSame($reservation->reservationUid, $auditRecords[0]['entityId']);
    }

    public function testHoldDirectEfectySets72HourHoldWindow(): void
    {
        $guest = PrimaryGuest::create('Elena Gomez', 'elena@example.com', '+573119876543');
        $request = DirectHoldRequest::create(
            propertyId: '1707',
            checkIn: '2026-09-01',
            checkOut: '2026-09-04',
            primaryGuest: $guest,
            paymentMethodId: 'efecty'
        );

        $result = $this->engine->holdDirect($request);

        $now = new DateTimeImmutable('now', $this->tz);
        $diffHours = ($result->holdExpiresAt->getTimestamp() - $now->getTimestamp()) / 3600;
        $this->assertEqualsWithDelta(72, $diffHours, 0.5);
    }

    public function testHoldDirectRejectsMinimumStayViolation(): void
    {
        $guest = PrimaryGuest::create('Short Stay Guest', 'short@example.com');
        $request = DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: '2026-08-10',
            checkOut: '2026-08-11', // 1 night, but minimum stay is 2
            primaryGuest: $guest
        );

        $this->expectException(ReservationValidationException::class);
        $this->expectExceptionMessage('Seasonal minimum stay not met');

        try {
            $this->engine->holdDirect($request);
        } catch (ReservationValidationException $e) {
            $this->assertSame('MINIMUM_STAY_VIOLATED', $e->getErrorCode());
            $this->assertSame(2, $e->getExpected());
            $this->assertSame(1, $e->getActual());
            throw $e;
        }
    }

    public function testHoldDirectRejectsCalendarCollision(): void
    {
        // Place an active reservation on the dates
        $existing = Reservation::create(
            reservationUid: 'ovf_existing_123',
            propertyId: '1606',
            guestName: 'Existing Guest',
            guestEmail: 'existing@example.com',
            guestPhone: '',
            checkIn: '2026-08-10',
            checkOut: '2026-08-15',
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED
        );
        $this->persistenceAdapter->save($existing);

        $guest = PrimaryGuest::create('Colliding Guest', 'colliding@example.com');
        $request = DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: '2026-08-12',
            checkOut: '2026-08-14',
            primaryGuest: $guest
        );

        $this->expectException(ReservationConflictException::class);
        $this->expectExceptionMessage('Calendar conflict for property 1606');

        $this->engine->holdDirect($request);
    }

    public function testHoldDirectRejectsInvalidDates(): void
    {
        $guest = PrimaryGuest::create('Backwards Guest', 'backwards@example.com');
        $request = DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: '2026-08-15',
            checkOut: '2026-08-10',
            primaryGuest: $guest
        );

        $this->expectException(ReservationValidationException::class);
        $this->expectExceptionMessage('must be strictly after check-in date');

        try {
            $this->engine->holdDirect($request);
        } catch (ReservationValidationException $e) {
            $this->assertSame('INVALID_DATES', $e->getErrorCode());
            throw $e;
        }
    }

    // =========================================================================
    // 2. CONFIRM OR RECORD INVARIANTS (ADR 0001, ADR 0007, ADR 0009, ADR 0011)
    // =========================================================================

    public function testConfirmOrRecordDirectCheckoutSuccess(): void
    {
        $guest = PrimaryGuest::create('Maria Santos', 'maria@example.com', '+573105554321', 'en');
        $payment = DraftPaymentDetails::create(
            paymentMethodId: 'credit_card',
            mercadopagoPaymentId: 'mp_pay_556677',
            paymentStatus: 'approved'
        );

        $draft = ReservationDraft::direct(
            propertyId: '1707',
            checkIn: '2026-10-01',
            checkOut: '2026-10-05',
            primaryGuest: $guest,
            payment: $payment,
            preMarkRegistry: false,
            sendConfirmationEmail: true
        );

        $result = $this->engine->confirmOrRecord($draft);

        $reservation = $result->reservation;
        $this->assertSame(ReservationStatus::CONFIRMED, $reservation->status);
        $this->assertSame('approved', $reservation->paymentStatus);
        $this->assertSame('mp_pay_556677', $reservation->mercadopagoPaymentId);
        $this->assertTrue($result->accessPinAllocated);
        // Statutory Requirement (ADR 0001): Pin withheld until statutory registry completed!
        $this->assertFalse($result->accessPinReleasedToGuest);
        $this->assertFalse($reservation->registryCompleted);
        $this->assertNotEmpty($result->doorCode);

        // Verify Domain Event dispatch
        $confirmedEvents = $this->eventPublisherAdapter->getConfirmedEvents();
        $this->assertCount(1, $confirmedEvents);
        $this->assertSame($reservation->reservationUid, $confirmedEvents[0]->reservation->reservationUid);
        $this->assertTrue($confirmedEvents[0]->sendConfirmationEmail);
        $this->assertFalse($confirmedEvents[0]->wasChannelBlockAbsorbed);

        // Verify Audit Log
        $records = $this->auditAdapter->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('reservation_confirmed', $records[0]['action']);
        $this->assertSame($reservation->reservationUid, $records[0]['entityId']);
    }

    public function testConfirmOrRecordReleasesPinWhenPreMarkRegistryIsTrue(): void
    {
        $guest = PrimaryGuest::create('Verified Guest', 'verified@example.com', '+573100000000');
        $draft = ReservationDraft::direct(
            propertyId: '1606',
            checkIn: '2026-10-10',
            checkOut: '2026-10-13',
            primaryGuest: $guest,
            preMarkRegistry: true
        );

        $result = $this->engine->confirmOrRecord($draft);

        $this->assertTrue($result->accessPinAllocated);
        $this->assertTrue($result->accessPinReleasedToGuest);
        $this->assertTrue($result->reservation->registryCompleted);
        $this->assertNotNull($result->reservation->registryCompletedAt);
    }

    public function testConfirmOrRecordAbsorbsAirbnbChannelBlockWithoutCollision(): void
    {
        // 1. Add external ephemeral channel block from airbnb (ADR 0002 & ADR 0007)
        $channelBlock = new ChannelBlock(
            propertyId: '1606',
            startDate: '2026-11-01',
            endDate: '2026-11-06',
            source: 'airbnb',
            summary: 'abnb_block_999'
        );
        $this->channelBlockSource->addBlock($channelBlock);

        // 2. An external reservation arrives from Airbnb matching the blocked dates
        $guest = PrimaryGuest::create('Airbnb Traveler', 'airbnb.guest@example.com');
        $draft = ReservationDraft::external(
            propertyId: '1606',
            checkIn: '2026-11-01',
            checkOut: '2026-11-06',
            primaryGuest: $guest,
            source: 'airbnb',
            totalPrice: 1800000.0,
            externalConfirmationCode: 'HM99XYZ88',
            channelBlockUid: 'abnb_block_999'
        );

        $result = $this->engine->confirmOrRecord($draft);

        $this->assertTrue($result->wasChannelBlockAbsorbed);
        $this->assertSame('abnb_block_999', $result->absorbedChannelBlockUid);
        $this->assertSame(ReservationStatus::CONFIRMED, $result->reservation->status);
        $this->assertSame('airbnb', $result->reservation->source);
        $this->assertSame('HM99XYZ88', $result->reservation->externalConfirmationCode);

        // Verify event and audit
        $events = $this->eventPublisherAdapter->getConfirmedEvents();
        $this->assertCount(1, $events);
        $this->assertTrue($events[0]->wasChannelBlockAbsorbed);

        $records = $this->auditAdapter->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('airbnb_reservation_created', $records[0]['action']);
    }

    public function testConfirmOrRecordManualDraftSuccess(): void
    {
        $guest = PrimaryGuest::create('VIP Friend', 'vip@example.com');
        $actor = ActorContext::admin(42, '192.168.1.100', 'AdminDesk/1.0');
        $draft = ReservationDraft::manual(
            propertyId: '1707',
            checkIn: '2026-11-10',
            checkOut: '2026-11-14',
            primaryGuest: $guest,
            totalPrice: 1200000.0,
            actor: $actor,
            notes: 'Comped stay authorized by owner'
        );

        $result = $this->engine->confirmOrRecord($draft);

        $this->assertSame('manual_override', $result->reservation->source);
        $this->assertSame(1200000.0, $result->reservation->totalPrice);
        $this->assertSame('Comped stay authorized by owner', $result->reservation->notes);

        $records = $this->auditAdapter->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('manual_reservation_created', $records[0]['action']);
        $this->assertNotNull($records[0]['actor']);
        $this->assertSame(42, $records[0]['actor']->adminUserId);
    }

    public function testConfirmOrRecordTransitionsExistingPendingHold(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        // 1. Create a pending hold first
        $guest = PrimaryGuest::create('Hold Guest', 'hold@example.com', '+573009998877');
        $hold = $this->engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest
        ));

        $uid = $hold->reservation->reservationUid;
        $originalDoorCode = $hold->reservation->doorCode;

        // 2. Confirm the pending hold
        $draft = ReservationDraft::direct(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest,
            reservationUid: $uid,
            payment: DraftPaymentDetails::create('credit_card', 'mp_pay_9999', 'approved')
        );

        $result = $this->engine->confirmOrRecord($draft);

        $this->assertSame($uid, $result->reservation->reservationUid);
        $this->assertSame(ReservationStatus::CONFIRMED, $result->reservation->status);
        $this->assertSame('approved', $result->reservation->paymentStatus);
        $this->assertSame($originalDoorCode, $result->reservation->doorCode);
    }

    public function testConfirmOrRecordResurrectionDefenseRejectsCancelledReservation(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $existing = Reservation::create(
            reservationUid: 'ovf_cancelled_111',
            propertyId: '1606',
            guestName: 'Cancelled Guest',
            guestEmail: 'cancelled@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1400000.0,
            status: ReservationStatus::CANCELLED
        );
        $this->persistenceAdapter->save($existing);

        $guest = PrimaryGuest::create('Revive Guest', 'revive@example.com');
        $draft = ReservationDraft::direct(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest,
            reservationUid: 'ovf_cancelled_111'
        );

        $this->expectException(InvalidReservationStateException::class);
        $this->expectExceptionMessage('Resurrection defense rejected transition "confirm"');

        try {
            $this->engine->confirmOrRecord($draft);
        } catch (InvalidReservationStateException $e) {
            $this->assertSame('RESURRECTION_REJECTED', $e->getErrorCode());
            $this->assertSame('cancelled', $e->getCurrentState());
            $this->assertSame('confirm', $e->getAttemptedTransition());
            throw $e;
        }
    }

    public function testConfirmOrRecordResurrectionDefenseRejectsConcludedReservation(): void
    {
        [$concludedIn, $concludedOut] = RelativeStayDates::past(30, 4);
        $existing = Reservation::create(
            reservationUid: 'ovf_concluded_222',
            propertyId: '1707',
            guestName: 'Past Guest',
            guestEmail: 'past@example.com',
            guestPhone: '',
            checkIn: $concludedIn,
            checkOut: $concludedOut,
            totalPrice: 1800000.0,
            status: ReservationStatus::CONFIRMED
        );
        $this->persistenceAdapter->save($existing);

        $guest = PrimaryGuest::create('Past Guest', 'past@example.com');
        $draft = ReservationDraft::direct(
            propertyId: '1707',
            checkIn: $concludedIn,
            checkOut: $concludedOut,
            primaryGuest: $guest,
            reservationUid: 'ovf_concluded_222'
        );

        $this->expectException(InvalidReservationStateException::class);
        $this->expectExceptionMessage('Resurrection defense rejected transition "confirm"');

        try {
            $this->engine->confirmOrRecord($draft);
        } catch (InvalidReservationStateException $e) {
            $this->assertSame('RESURRECTION_REJECTED', $e->getErrorCode());
            $this->assertSame('concluded', $e->getCurrentState());
            $this->assertSame('confirm', $e->getAttemptedTransition());
            throw $e;
        }
    }

    // =========================================================================
    // 3. PREVIEW CANCELLATION INVARIANTS (ADR 0011)
    // =========================================================================

    public function testPreviewCancellationCalculationsForVariousWindows(): void
    {
        $today = new DateTimeImmutable('today', $this->tz);

        // Case A: 20 days ahead (>= 14 days) -> 0% retention, 100% max refund
        $inA = $today->modify('+20 days')->format('Y-m-d');
        $outA = $today->modify('+24 days')->format('Y-m-d');
        $resA = Reservation::create(
            reservationUid: 'ovf_preview_a',
            propertyId: '1606',
            guestName: 'Guest A',
            guestEmail: 'a@example.com',
            guestPhone: '',
            checkIn: $inA,
            checkOut: $outA,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            mercadopagoPaymentId: 'mp_pay_a'
        );
        $this->persistenceAdapter->save($resA);

        $previewA = $this->engine->previewCancellation('ovf_preview_a');
        $this->assertSame(1000000.0, $previewA->totalPrice);
        $this->assertSame(0.0, $previewA->alreadyRefundedCop);
        $this->assertSame(1000000.0, $previewA->refundableBalanceCop);
        $this->assertSame(20, $previewA->daysUntilCheckIn);
        $this->assertSame(0.0, $previewA->suggestedPolicyRetentionCop);
        $this->assertSame(1000000.0, $previewA->suggestedMaxRefundCop);
        $this->assertTrue($previewA->isOnlinePayment);
        $this->assertSame('mp_pay_a', $previewA->mercadopagoPaymentId);

        // Case B: 10 days ahead (7 to 13 days) -> 50% retention, 50% max refund
        $inB = $today->modify('+10 days')->format('Y-m-d');
        $outB = $today->modify('+14 days')->format('Y-m-d');
        $resB = Reservation::create(
            reservationUid: 'ovf_preview_b',
            propertyId: '1707',
            guestName: 'Guest B',
            guestEmail: 'b@example.com',
            guestPhone: '',
            checkIn: $inB,
            checkOut: $outB,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED
        );
        $this->persistenceAdapter->save($resB);

        $previewB = $this->engine->previewCancellation('ovf_preview_b');
        $this->assertSame(10, $previewB->daysUntilCheckIn);
        $this->assertSame(500000.0, $previewB->suggestedPolicyRetentionCop);
        $this->assertSame(500000.0, $previewB->suggestedMaxRefundCop);
        $this->assertFalse($previewB->isOnlinePayment);

        // Case C: 3 days ahead (< 7 days) -> 100% retention, 0% max refund
        $inC = $today->modify('+3 days')->format('Y-m-d');
        $outC = $today->modify('+7 days')->format('Y-m-d');
        $resC = Reservation::create(
            reservationUid: 'ovf_preview_c',
            propertyId: '1606',
            guestName: 'Guest C',
            guestEmail: 'c@example.com',
            guestPhone: '',
            checkIn: $inC,
            checkOut: $outC,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED
        );
        $this->persistenceAdapter->save($resC);

        $previewC = $this->engine->previewCancellation('ovf_preview_c');
        $this->assertSame(3, $previewC->daysUntilCheckIn);
        $this->assertSame(1000000.0, $previewC->suggestedPolicyRetentionCop);
        $this->assertSame(0.0, $previewC->suggestedMaxRefundCop);

        // Case D: Partial prior refund reduces balance
        $resD = Reservation::create(
            reservationUid: 'ovf_preview_d',
            propertyId: '1606',
            guestName: 'Guest D',
            guestEmail: 'd@example.com',
            guestPhone: '',
            checkIn: $inA,
            checkOut: $outA,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            refundedAmount: 400000.0
        );
        $this->persistenceAdapter->save($resD);

        $previewD = $this->engine->previewCancellation('ovf_preview_d');
        $this->assertSame(400000.0, $previewD->alreadyRefundedCop);
        $this->assertSame(600000.0, $previewD->refundableBalanceCop);
        $this->assertSame(600000.0, $previewD->suggestedMaxRefundCop);
    }

    public function testPreviewCancellationTerminalStateDefense(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $cancelled = Reservation::create(
            reservationUid: 'ovf_prev_cancel',
            propertyId: '1606',
            guestName: 'Cancelled',
            guestEmail: 'c@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED
        );
        $this->persistenceAdapter->save($cancelled);

        $this->expectException(InvalidReservationStateException::class);
        $this->expectExceptionMessage('Reservation ovf_prev_cancel is already cancelled');

        $this->engine->previewCancellation('ovf_prev_cancel');
    }

    public function testPreviewCancellationNotFoundThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Reservation not found: unknown_uid');

        $this->engine->previewCancellation('unknown_uid');
    }

    // =========================================================================
    // 4. CANCELLATION & PRE-COMMIT REFUND DISPATCH (ADR 0009 & ADR 0011)
    // =========================================================================

    public function testCancelWithoutRefund(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_cancel_norefund',
            propertyId: '1606',
            guestName: 'No Refund Guest',
            guestEmail: 'norefund@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            notes: 'Existing special request'
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create(
            reason: 'Guest requested cancellation outside refund window',
            refundInstruction: RefundInstruction::none(),
            actor: ActorContext::admin(1, 'admin1')
        );

        $result = $this->engine->cancel('ovf_cancel_norefund', $request);

        $this->assertSame(ReservationStatus::CANCELLED, $result->reservation->status);
        $this->assertSame(0.0, $result->refundAmountCop);
        $this->assertSame(1500000.0, $result->policyRetentionCop);
        $this->assertNull($result->refundReceipt);
        $this->assertStringContainsString('Policy retention: No refund', (string) $result->reservation->notes);
        $this->assertStringContainsString('Existing special request', (string) $result->reservation->notes);

        // Payment gateway must NOT be called for none()
        $this->assertEmpty($this->paymentGateway->getRefundCalls());

        // Event Publisher
        $cancelledEvents = $this->eventPublisherAdapter->getCancelledEvents();
        $this->assertCount(1, $cancelledEvents);
        $this->assertSame('ovf_cancel_norefund', $cancelledEvents[0]->reservation->reservationUid);

        // Audit log
        $records = $this->auditAdapter->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('reservation_cancelled', $records[0]['action']);
        $this->assertSame('ovf_cancel_norefund', $records[0]['entityId']);
    }

    public function testCancelUnsettledPendingPaymentReportsZeroPolicyRetention(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(46, 4);
        $pending = Reservation::create(
            reservationUid: 'ovf_cancel_unsettled_pending',
            propertyId: '1606',
            guestName: 'Unpaid Hold Guest',
            guestEmail: 'unpaid@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1500000.0,
            status: ReservationStatus::PENDING_PAYMENT,
            paymentStatus: 'pending'
        );
        $this->persistenceAdapter->save($pending);

        $preview = $this->engine->previewCancellation('ovf_cancel_unsettled_pending');
        $this->assertFalse($preview->isFinanciallySettled);
        $this->assertSame(0.0, $preview->noRefundPolicyRetentionCop);

        $result = $this->engine->cancel(
            'ovf_cancel_unsettled_pending',
            CancellationRequest::create(
                reason: 'Guest abandoned pending payment hold',
                refundInstruction: RefundInstruction::none(),
                actor: ActorContext::admin(1, '127.0.0.1')
            )
        );

        $this->assertSame(ReservationStatus::CANCELLED, $result->reservation->status);
        $this->assertSame('pending', $result->reservation->paymentStatus);
        $this->assertSame(0.0, $result->refundAmountCop);
        $this->assertSame(0.0, $result->policyRetentionCop);

        $records = $this->auditAdapter->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('reservation_cancelled', $records[0]['action']);
        $this->assertIsArray($records[0]['payloadAfter']);
        $this->assertSame(0.0, $records[0]['payloadAfter']['policy_retention']);
    }

    public function testCancelWithFullRefundOnlinePaymentPreTransaction(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_cancel_full',
            propertyId: '1707',
            guestName: 'Full Refund Guest',
            guestEmail: 'full@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 2000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'credit_card',
            mercadopagoPaymentId: 'pay_online_789'
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create(
            reason: 'Emergency cancellation granted full refund',
            refundInstruction: RefundInstruction::full(),
            actor: ActorContext::admin(2, 'admin2')
        );

        $result = $this->engine->cancel('ovf_cancel_full', $request);

        // 1. Verify gateway refund dispatch
        $calls = $this->paymentGateway->getRefundCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('pay_online_789', $calls[0]['paymentId']);
        $this->assertSame(2000000.0, $calls[0]['amountCop']);
        $this->assertSame('ref_ovf_cancel_full_2000000', $calls[0]['idempotencyKey']);

        // 2. Verify cancellation result
        $this->assertNotNull($result->refundReceipt);
        $this->assertSame('pay_online_789', $result->refundReceipt->paymentId);
        $this->assertSame(2000000.0, $result->refundAmountCop);
        $this->assertSame(0.0, $result->policyRetentionCop);

        // 3. Verify reservation updated state
        $updated = $this->persistenceAdapter->getReservation('ovf_cancel_full');
        $this->assertNotNull($updated);
        $this->assertSame(ReservationStatus::CANCELLED, $updated->status);
        $this->assertSame('refunded', $updated->paymentStatus);
        $this->assertSame(2000000.0, $updated->refundedAmount);

        // 4. Verify refund table record in persistence port
        $refundRecords = $this->persistenceAdapter->getRefunds();
        $this->assertCount(1, $refundRecords);
        $this->assertSame('ovf_cancel_full', $refundRecords[0]['reservation_uid']);
        $this->assertSame('pay_online_789', $refundRecords[0]['mercadopago_payment_id']);
        $this->assertSame(2000000.0, $refundRecords[0]['amount']);
        $this->assertSame('admin_pms', $refundRecords[0]['source']);

        // 5. Verify audit logs: cancellation AND refund recorded
        $records = $this->auditAdapter->getRecords();
        $this->assertCount(2, $records);
        $this->assertSame('reservation_cancelled', $records[0]['action']);
        $this->assertSame('refund_issued', $records[1]['action']);
        $this->assertIsArray($records[1]['payloadAfter']);
        $this->assertSame(2000000.0, $records[1]['payloadAfter']['refund_amount']);
    }

    public function testCancelWithPartialRefund(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_cancel_partial',
            propertyId: '1606',
            guestName: 'Partial Refund Guest',
            guestEmail: 'partial@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            mercadopagoPaymentId: 'pay_partial_123'
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create(
            reason: '50% policy retention applied',
            refundInstruction: RefundInstruction::partial(500000.0),
            actor: ActorContext::admin(3, 'admin3')
        );

        $result = $this->engine->cancel('ovf_cancel_partial', $request);

        $this->assertSame(500000.0, $result->refundAmountCop);
        $this->assertSame(500000.0, $result->policyRetentionCop);

        $updated = $this->persistenceAdapter->getReservation('ovf_cancel_partial');
        $this->assertNotNull($updated);
        $this->assertSame('partially_refunded', $updated->paymentStatus);
        $this->assertSame(500000.0, $updated->refundedAmount);
    }

    public function testCancelPreTransactionGatewayFailureLeavesDatabaseUnmutated(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_gateway_failure',
            propertyId: '1707',
            guestName: 'Network Fail Guest',
            guestEmail: 'netfail@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            mercadopagoPaymentId: 'pay_timeout_999'
        );
        $this->persistenceAdapter->save($reservation);

        // Instruct in-memory gateway adapter to simulate network 504 Gateway Timeout
        $this->paymentGateway->simulateRefundFailure('MercadoPago API connection timeout (504)');

        $request = CancellationRequest::create(
            reason: 'Refund attempted during gateway outage',
            refundInstruction: RefundInstruction::full()
        );

        $this->expectException(GatewayRefundException::class);
        $this->expectExceptionMessage('MercadoPago API connection timeout (504)');

        try {
            $this->engine->cancel('ovf_gateway_failure', $request);
        } finally {
            // CRITICAL INVARIANT: Database must remain completely UNMUTATED!
            $unmutated = $this->persistenceAdapter->getReservation('ovf_gateway_failure');
            $this->assertNotNull($unmutated);
            $this->assertSame(ReservationStatus::CONFIRMED, $unmutated->status);
            $this->assertSame('approved', $unmutated->paymentStatus);
            $this->assertSame(0.0, $unmutated->refundedAmount);

            // No refunds recorded in persistence
            $this->assertEmpty($this->persistenceAdapter->getRefunds());

            // No cancellation audit logs recorded
            $this->assertEmpty($this->auditAdapter->getRecords());

            // No domain events published
            $this->assertEmpty($this->eventPublisherAdapter->getCancelledEvents());
        }
    }

    public function testCancelRejectsExcessiveRefundAmount(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_excessive_refund',
            propertyId: '1606',
            guestName: 'Greedy Refund Guest',
            guestEmail: 'greedy@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            refundedAmount: 600000.0 // Only 400000 refundable balance remaining!
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create(
            reason: 'Excessive refund request',
            refundInstruction: RefundInstruction::partial(500000.0) // 500000 > 400000
        );

        $this->expectException(ExcessiveRefundException::class);
        $this->expectExceptionMessage('exceeds remaining refundable balance');

        try {
            $this->engine->cancel('ovf_excessive_refund', $request);
        } catch (ExcessiveRefundException $e) {
            $this->assertSame('EXCESSIVE_REFUND', $e->getErrorCode());
            $this->assertSame('ovf_excessive_refund', $e->getReservationUid());
            $this->assertSame(500000.0, $e->getRequestedAmount());
            $this->assertSame(400000.0, $e->getRemainingBalance());
            throw $e;
        } finally {
            // Gateway must never have been called
            $this->assertEmpty($this->paymentGateway->getRefundCalls());
        }
    }

    public function testCancelTerminalStateDefenseRejectsAlreadyCancelled(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_already_cancelled',
            propertyId: '1606',
            guestName: 'Cancelled Guest',
            guestEmail: 'canc@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create('Repeated cancel', RefundInstruction::none());

        $this->expectException(InvalidReservationStateException::class);
        $this->expectExceptionMessage('Reservation ovf_already_cancelled is already cancelled');

        $this->engine->cancel('ovf_already_cancelled', $request);
    }

    public function testCancelTerminalStateDefenseRejectsConcluded(): void
    {
        [$concludedIn, $concludedOut] = RelativeStayDates::past(30, 4);
        $reservation = Reservation::create(
            reservationUid: 'ovf_already_concluded',
            propertyId: '1606',
            guestName: 'Concluded Guest',
            guestEmail: 'conc@example.com',
            guestPhone: '',
            checkIn: $concludedIn,
            checkOut: $concludedOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create('Cancel past stay', RefundInstruction::none());

        $this->expectException(InvalidReservationStateException::class);
        $this->expectExceptionMessage('Reservation ovf_already_concluded has already concluded');

        $this->engine->cancel('ovf_already_concluded', $request);
    }

    public function testCancelRejectsEmptyReason(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_blank_reason',
            propertyId: '1606',
            guestName: 'Blank Reason Guest',
            guestEmail: 'blank@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create('   ', RefundInstruction::none());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cancellation reason cannot be empty');

        $this->engine->cancel('ovf_blank_reason', $request);
    }

    public function testCancelWithVoidDirectiveOnNonGatewayReservation(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'res-abnb-void-test',
            propertyId: '1707',
            guestName: 'Airbnb Cancelled Guest',
            guestEmail: 'airbnb-void@guest.oceanviewflats.com',
            guestPhone: '+573001234567',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1800000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'airbnb',
            notes: 'Imported from Airbnb'
        );
        $this->persistenceAdapter->save($reservation);

        $instruction = RefundInstruction::void();
        $this->assertSame('void', $instruction->type);
        $this->assertSame(0.0, $instruction->amountCop);
        $this->assertTrue($instruction->isVoid());
        $this->assertFalse($instruction->isNone());
        $this->assertFalse($instruction->isFull());
        $this->assertFalse($instruction->isPartial());

        $request = CancellationRequest::asVoid(
            reason: 'Cancelled on Airbnb with $0 host payout',
            actor: ActorContext::admin(1, '127.0.0.1')
        );

        $result = $this->engine->cancel('res-abnb-void-test', $request);

        $this->assertSame(ReservationStatus::CANCELLED, $result->reservation->status);
        $this->assertSame('voided', $result->reservation->paymentStatus);
        $this->assertSame(0.0, $result->reservation->refundedAmount);
        $this->assertSame(1800000.0, $result->reservation->totalPrice);
        $this->assertSame(0.0, $result->refundAmountCop);
        $this->assertSame(0.0, $result->policyRetentionCop);
        $this->assertNull($result->refundReceipt);
        $this->assertFalse($result->emailSent);
        $this->assertStringContainsString('Imported from Airbnb', (string) $result->reservation->notes);
        $this->assertStringContainsString('Voided: No payment collected, $0 retained', (string) $result->reservation->notes);

        // Persisted state matches
        $persisted = $this->persistenceAdapter->getReservation('res-abnb-void-test');
        $this->assertNotNull($persisted);
        $this->assertSame(ReservationStatus::CANCELLED, $persisted->status);
        $this->assertSame('voided', $persisted->paymentStatus);
        $this->assertSame(0.0, $persisted->refundedAmount);
        $this->assertSame(1800000.0, $persisted->totalPrice);

        // Zero gateway calls and zero refund ledger rows
        $this->assertEmpty($this->paymentGateway->getRefundCalls());
        $this->assertEmpty($this->persistenceAdapter->getRefunds());

        // Audit log records voided status and $0 policy retention
        $records = $this->auditAdapter->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('reservation_cancelled', $records[0]['action']);
        $this->assertSame('res-abnb-void-test', $records[0]['entityId']);
        $this->assertIsArray($records[0]['payloadAfter']);
        $this->assertSame('voided', $records[0]['payloadAfter']['payment_status']);
        $this->assertSame('void', $records[0]['payloadAfter']['refund_type']);
        $this->assertSame(0.0, $records[0]['payloadAfter']['refund_amount']);
        $this->assertSame(0.0, $records[0]['payloadAfter']['new_refunded_amount']);
        $this->assertSame(0.0, $records[0]['payloadAfter']['policy_retention']);
    }

    public function testCancelWithVoidDirectiveRejectsLiveMercadoPagoDirectReservation(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'ovf_mp_void_rejected',
            propertyId: '1606',
            guestName: 'Direct MP Guest',
            guestEmail: 'mp@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 2000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'credit_card',
            mercadopagoPaymentId: 'pay_live_mp_555',
            paymentStatus: 'approved',
            source: 'web'
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::create(
            reason: 'Attempting to void online payment',
            refundInstruction: RefundInstruction::void(),
            actor: ActorContext::admin(1, '127.0.0.1')
        );

        $this->expectException(ReservationValidationException::class);
        $this->expectExceptionMessage('Mercado Pago');

        try {
            $this->engine->cancel('ovf_mp_void_rejected', $request);
        } catch (ReservationValidationException $e) {
            $this->assertSame('VOID_NOT_ALLOWED_FOR_GATEWAY_PAYMENT', $e->getErrorCode());
            throw $e;
        } finally {
            $unmutated = $this->persistenceAdapter->getReservation('ovf_mp_void_rejected');
            $this->assertNotNull($unmutated);
            $this->assertSame(ReservationStatus::CONFIRMED, $unmutated->status);
            $this->assertSame('approved', $unmutated->paymentStatus);
            $this->assertSame(0.0, $unmutated->refundedAmount);
            $this->assertEmpty($this->paymentGateway->getRefundCalls());
            $this->assertEmpty($this->persistenceAdapter->getRefunds());
            $this->assertEmpty($this->auditAdapter->getRecords());
            $this->assertEmpty($this->eventPublisherAdapter->getCancelledEvents());
        }
    }

    public function testCancelWithVoidDirectiveRejectsReservationWithPriorRefunds(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 5);
        $reservation = Reservation::create(
            reservationUid: 'res-man-void-prior-refund',
            propertyId: '1707',
            guestName: 'Prior Refund Guest',
            guestEmail: 'prior@example.com',
            guestPhone: '+573009998877',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1200000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'partially_refunded',
            source: 'manual_override',
            refundedAmount: 300000.0
        );
        $this->persistenceAdapter->save($reservation);

        $request = CancellationRequest::asVoid(
            reason: 'Attempting void after prior refund',
            actor: ActorContext::admin(1, '127.0.0.1')
        );

        $this->expectException(ReservationValidationException::class);
        $this->expectExceptionMessage('refunds have already been recorded');

        try {
            $this->engine->cancel('res-man-void-prior-refund', $request);
        } catch (ReservationValidationException $e) {
            $this->assertSame('VOID_NOT_ALLOWED_WITH_PRIOR_REFUNDS', $e->getErrorCode());
            throw $e;
        } finally {
            $unmutated = $this->persistenceAdapter->getReservation('res-man-void-prior-refund');
            $this->assertNotNull($unmutated);
            $this->assertSame(ReservationStatus::CONFIRMED, $unmutated->status);
            $this->assertSame(300000.0, $unmutated->refundedAmount);
        }
    }

    public function testConfirmOrRecordPersistsDefaultAndOverriddenMaxGuests(): void
    {
        $guest = PrimaryGuest::create('Large Family Guest', 'family@example.com', '+573101112233');

        $manualDefault = ReservationDraft::manual(
            propertyId: '1606',
            checkIn: '2026-10-10',
            checkOut: '2026-10-14',
            primaryGuest: $guest,
            totalPrice: 1200000.0
        );
        $resDefault = $this->engine->confirmOrRecord($manualDefault);
        $this->assertSame(6, $resDefault->reservation->maxGuests);

        $manualOverride = ReservationDraft::manual(
            propertyId: '1707',
            checkIn: '2026-10-15',
            checkOut: '2026-10-20',
            primaryGuest: $guest,
            totalPrice: 2000000.0,
            maxGuests: 10
        );
        $resOverride = $this->engine->confirmOrRecord($manualOverride);
        $this->assertSame(10, $resOverride->reservation->maxGuests);
        $this->assertSame(10, $this->persistenceAdapter->getReservation($resOverride->reservation->reservationUid)?->maxGuests);

        $externalOverride = ReservationDraft::external(
            propertyId: '1606',
            checkIn: '2026-10-22',
            checkOut: '2026-10-26',
            primaryGuest: $guest,
            externalConfirmationCode: 'HM12GUESTS',
            maxGuests: 12
        );
        $resExt = $this->engine->confirmOrRecord($externalOverride);
        $this->assertSame(12, $resExt->reservation->maxGuests);
    }

    public function testReservationDraftRejectsOutOfRangeMaxGuests(): void
    {
        $guest = PrimaryGuest::create('Invalid Capacity Guest', 'cap@example.com', '+573101112233');

        $this->expectException(ReservationValidationException::class);
        $this->expectExceptionMessage('Maximum occupancy (max_guests) must be between 1 and 12');

        ReservationDraft::manual(
            propertyId: '1606',
            checkIn: '2026-10-10',
            checkOut: '2026-10-14',
            primaryGuest: $guest,
            totalPrice: 1200000.0,
            maxGuests: 15
        );
    }

    // =========================================================================
    // 5. DIRECT CHECKOUT SETTLEMENT & TWO-STEP HOLD CONTINUITY (ADR 0011)
    // =========================================================================

    public function testHoldDirectPublishesHoldCreatedEventWhenRequested(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $guest = PrimaryGuest::create('Hold Email Guest', 'hold@example.com', '+573001112233', 'es');
        $result = $this->engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest,
            sendHoldEmail: true
        ));

        $this->assertTrue($this->eventPublisherAdapter->hasHoldCreated($result->reservation->reservationUid));
    }

    public function testSettleDirectCheckoutPromotesHeldPendingReservationWithoutSelfCollision(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $guest = PrimaryGuest::create('Ana Checkout', 'ana@example.com', '+573001112233', 'en');
        $hold = $this->engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest
        ));
        $heldUid = $hold->reservation->reservationUid;
        $originalDoorCode = $hold->reservation->doorCode;

        $paymentRequest = BookingPaymentRequest::fromArray([
            'reservation_uid' => $heldUid,
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Ana Checkout',
            'guest_email' => 'ana@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'token' => 'tok_card_ok',
            'privacy_consent' => true,
            'privacy_policy_version' => '2026-11',
        ], 'en', '190.1.2.3');

        $result = $this->engine->settleDirectCheckout($paymentRequest);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->httpStatusCode);
        $this->assertSame($heldUid, $result->reservationUid);
        $this->assertCount(1, $this->persistenceAdapter->all());

        $intents = $this->paymentGateway->getRecordedIntents();
        $this->assertCount(1, $intents);
        $this->assertSame(
            'https://www.oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->notificationUrl
        );
        $this->assertSame(
            'https://www.oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->toArray()['notification_url'] ?? null
        );

        $persisted = $this->persistenceAdapter->getReservation($heldUid);
        $this->assertNotNull($persisted);
        $this->assertSame(ReservationStatus::CONFIRMED, $persisted->status);
        $this->assertSame('approved', $persisted->paymentStatus);
        $this->assertSame($originalDoorCode, $persisted->doorCode);
        $this->assertTrue($this->eventPublisherAdapter->hasConfirmed($heldUid));
    }

    public function testSettleDirectCheckoutPreservesHoldOnDeclinedPaymentForRetry(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $guest = PrimaryGuest::create('Retry Guest', 'retry@example.com', '+573001112233', 'en');
        $hold = $this->engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1707',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest
        ));
        $heldUid = $hold->reservation->reservationUid;

        $this->paymentGateway->stageCreateResult(new PaymentGatewayResult(
            success: false,
            paymentId: 'pay_declined_1',
            status: 'rejected',
            statusDetail: 'cc_rejected_insufficient_amount',
            paymentMethodId: 'visa',
            transactionAmount: $hold->quote->totalCop(),
            errorMessage: 'Insufficient funds'
        ));

        $declinedReq = BookingPaymentRequest::fromArray([
            'reservation_uid' => $heldUid,
            'property_id' => '1707',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Retry Guest',
            'guest_email' => 'retry@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'token' => 'tok_declined',
            'privacy_consent' => true,
        ]);

        $declined = $this->engine->settleDirectCheckout($declinedReq);
        $this->assertFalse($declined->success);
        $this->assertSame(400, $declined->httpStatusCode);

        // Hold must remain PENDING_PAYMENT so guest can retry
        $stillHeld = $this->persistenceAdapter->getReservation($heldUid);
        $this->assertNotNull($stillHeld);
        $this->assertSame(ReservationStatus::PENDING_PAYMENT, $stillHeld->status);

        // Retry with approved card settles the same reservation_uid
        $this->paymentGateway->clear();
        $retryResult = $this->engine->settleDirectCheckout($declinedReq);
        $this->assertTrue($retryResult->success);
        $this->assertSame($heldUid, $retryResult->reservationUid);
        $this->assertSame(
            ReservationStatus::CONFIRMED,
            $this->persistenceAdapter->getReservation($heldUid)?->status
        );
    }

    public function testSettleDirectCheckoutCashVoucherExtendsHeldReservationAndPublishesPendingEvent(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $guest = PrimaryGuest::create('Voucher Guest', 'voucher@example.com', '+573001112233', 'es');
        $hold = $this->engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest
        ));
        $heldUid = $hold->reservation->reservationUid;

        $this->paymentGateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_efecty_888',
            status: 'pending',
            statusDetail: 'pending_waiting_payment',
            paymentMethodId: 'efecty',
            transactionAmount: $hold->quote->totalCop(),
            externalResourceUrl: 'https://mp.example/voucher/888',
            barcode: '888000111',
            verificationCode: 'VCH888'
        ));

        $req = BookingPaymentRequest::fromArray([
            'reservation_uid' => $heldUid,
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Voucher Guest',
            'guest_email' => 'voucher@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'efecty',
            'privacy_consent' => true,
        ], 'es');

        $res = $this->engine->settleDirectCheckout($req);
        $this->assertTrue($res->success);
        $this->assertSame($heldUid, $res->reservationUid);
        $this->assertSame('https://mp.example/voucher/888', $res->extra['printable_voucher_url'] ?? null);
        $this->assertSame('888000111', $res->extra['barcode'] ?? null);

        $intents = $this->paymentGateway->getRecordedIntents();
        $this->assertCount(1, $intents);
        $this->assertSame('efecty', $intents[0]->paymentMethodId);
        $this->assertSame(
            'https://www.oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->notificationUrl
        );
        $this->assertSame(
            'https://www.oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->toArray()['notification_url'] ?? null
        );

        $persisted = $this->persistenceAdapter->getReservation($heldUid);
        $this->assertNotNull($persisted);
        $this->assertSame(ReservationStatus::PENDING_PAYMENT, $persisted->status);
        $this->assertSame('efecty', $persisted->paymentMethodId);
        $this->assertSame('pay_efecty_888', $persisted->mercadopagoPaymentId);
        $this->assertTrue($this->eventPublisherAdapter->hasPendingPayment($heldUid));
    }

    public function testSettleDirectCheckoutFailsClosedOnHoldMismatchOrTerminalState(): void
    {
        $today = RelativeStayDates::today();
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4, $today);
        [$concludedIn, $concludedOut] = RelativeStayDates::past(30, 4, $today);

        $guest = PrimaryGuest::create('Mismatch Guest', 'mismatch@example.com', '+573001112233');
        $hold = $this->engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: $guest
        ));

        $mismatchedReq = BookingPaymentRequest::fromArray([
            'reservation_uid' => $hold->reservation->reservationUid,
            'property_id' => '1707', // Mismatched property
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Mismatch Guest',
            'guest_email' => 'mismatch@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'privacy_consent' => true,
        ]);

        $mismatchResult = $this->engine->settleDirectCheckout($mismatchedReq);
        $this->assertFalse($mismatchResult->success);
        $this->assertSame(400, $mismatchResult->httpStatusCode);
        $this->assertEmpty($this->paymentGateway->getRecordedIntents());

        // Cancel the hold and verify settlement fails closed with 409
        $this->engine->cancel(
            $hold->reservation->reservationUid,
            CancellationRequest::create('Cancelled before payment', RefundInstruction::none())
        );

        $cancelledReq = BookingPaymentRequest::fromArray([
            'reservation_uid' => $hold->reservation->reservationUid,
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Mismatch Guest',
            'guest_email' => 'mismatch@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'privacy_consent' => true,
        ]);

        $cancelledResult = $this->engine->settleDirectCheckout($cancelledReq);
        $this->assertFalse($cancelledResult->success);
        $this->assertSame(409, $cancelledResult->httpStatusCode);

        // Nonexistent reservation_uid must fail closed with 409
        $nonexistentReq = BookingPaymentRequest::fromArray([
            'reservation_uid' => 'ovf_does_not_exist',
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Ghost Guest',
            'guest_email' => 'ghost@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'privacy_consent' => true,
        ]);
        $nonexistentResult = $this->engine->settleDirectCheckout($nonexistentReq);
        $this->assertFalse($nonexistentResult->success);
        $this->assertSame(409, $nonexistentResult->httpStatusCode);
        $this->assertEmpty($this->paymentGateway->getRecordedIntents());

        // Concluded reservation_uid must fail closed with 400
        $this->persistenceAdapter->save(Reservation::create(
            reservationUid: 'ovf_concluded_hold',
            propertyId: '1606',
            guestName: 'Past Guest',
            guestEmail: 'past@example.com',
            guestPhone: '+573001112233',
            checkIn: $concludedIn,
            checkOut: $concludedOut,
            totalPrice: 1480000.0,
            status: ReservationStatus::PENDING_PAYMENT
        ));
        $concludedReq = BookingPaymentRequest::fromArray([
            'reservation_uid' => 'ovf_concluded_hold',
            'property_id' => '1606',
            'check_in' => $concludedIn,
            'check_out' => $concludedOut,
            'guest_name' => 'Past Guest',
            'guest_email' => 'past@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'privacy_consent' => true,
        ]);
        $concludedResult = $this->engine->settleDirectCheckout($concludedReq);
        $this->assertFalse($concludedResult->success);
        $this->assertSame(400, $concludedResult->httpStatusCode);
    }

    public function testSettleDirectCheckoutExpiredHoldProceedsWhenDatesRemainFree(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $expiredHold = Reservation::create(
            reservationUid: 'ovf_expired_free',
            propertyId: '1606',
            guestName: 'Delayed Guest',
            guestEmail: 'delayed@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1480000.0,
            status: ReservationStatus::PENDING_PAYMENT,
            createdAt: (new DateTimeImmutable('now', $this->tz))->modify('-2 hours')
        );
        $this->persistenceAdapter->save($expiredHold);

        $req = BookingPaymentRequest::fromArray([
            'reservation_uid' => 'ovf_expired_free',
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Delayed Guest',
            'guest_email' => 'delayed@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'token' => 'tok_expired_ok',
            'privacy_consent' => true,
        ]);

        $result = $this->engine->settleDirectCheckout($req);
        $this->assertTrue($result->success);
        $this->assertSame('ovf_expired_free', $result->reservationUid);
        $this->assertSame(
            ReservationStatus::CONFIRMED,
            $this->persistenceAdapter->getReservation('ovf_expired_free')?->status
        );
    }

    public function testSettleDirectCheckoutExpiredHoldRevalidatesAvailability(): void
    {
        $today = RelativeStayDates::today();
        [$holdIn, $holdOut] = RelativeStayDates::future(45, 4, $today);
        [$competitorIn, $competitorOut] = RelativeStayDates::future(46, 4, $today);

        // Save an expired Pending Reservation (>30 minutes old)
        $expiredHold = Reservation::create(
            reservationUid: 'ovf_expired_hold',
            propertyId: '1606',
            guestName: 'Slow Guest',
            guestEmail: 'slow@example.com',
            guestPhone: '+573001112233',
            checkIn: $holdIn,
            checkOut: $holdOut,
            totalPrice: 1480000.0,
            status: ReservationStatus::PENDING_PAYMENT,
            createdAt: (new DateTimeImmutable('now', $this->tz))->modify('-2 hours')
        );
        $this->persistenceAdapter->save($expiredHold);

        // Another guest confirms overlapping dates after hold expired
        $this->persistenceAdapter->save(Reservation::create(
            reservationUid: 'ovf_competitor',
            propertyId: '1606',
            guestName: 'Fast Guest',
            guestEmail: 'fast@example.com',
            guestPhone: '+573009998877',
            checkIn: $competitorIn,
            checkOut: $competitorOut,
            totalPrice: 1480000.0,
            status: ReservationStatus::CONFIRMED
        ));

        $req = BookingPaymentRequest::fromArray([
            'reservation_uid' => 'ovf_expired_hold',
            'property_id' => '1606',
            'check_in' => $holdIn,
            'check_out' => $holdOut,
            'guest_name' => 'Slow Guest',
            'guest_email' => 'slow@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'privacy_consent' => true,
        ]);

        $result = $this->engine->settleDirectCheckout($req);
        $this->assertFalse($result->success);
        $this->assertSame(409, $result->httpStatusCode);
        $this->assertEmpty($this->paymentGateway->getRecordedIntents());
    }

    public function testSettleDirectCheckoutEnforcesIdempotencyKeyReplayGuard(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $req = BookingPaymentRequest::fromArray([
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Idem Guest',
            'guest_email' => 'idem@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'idempotency_key' => 'idem-checkout-001',
            'privacy_consent' => true,
        ]);

        $first = $this->engine->settleDirectCheckout($req);
        $this->assertTrue($first->success);
        $this->assertCount(1, $this->paymentGateway->getRecordedIntents());

        $replay = $this->engine->settleDirectCheckout($req);
        $this->assertTrue($replay->success);
        $this->assertSame('Payment already processed.', $replay->message);
        $this->assertCount(1, $this->paymentGateway->getRecordedIntents());
    }

    public function testSettleDirectCheckoutAppendsSignedWebhookQueryParamForCardPseAndCashVoucher(): void
    {
        $engineWithTrailingSlash = new ReservationLifecycleEngine(
            persistencePort: $this->persistenceAdapter,
            paymentGateway: $this->paymentGateway,
            eventPublisherPort: $this->eventPublisherAdapter,
            auditPort: $this->auditAdapter,
            ledger: $this->ledger,
            quoteEngine: $this->quoteEngine,
            publicSiteUrl: 'https://www.oceanviewflats.com/'
        );

        $expectedNotificationUrl = 'https://www.oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks';

        // 1. Credit/Debit Card (Instant Settlement)
        [$cardIn, $cardOut] = RelativeStayDates::future(45, 3);
        $cardReq = BookingPaymentRequest::fromArray([
            'property_id' => '1606',
            'check_in' => $cardIn,
            'check_out' => $cardOut,
            'guest_name' => 'Card Webhook Guest',
            'guest_email' => 'card.wh@example.com',
            'guest_phone' => '+573001112233',
            'payment_method_id' => 'visa',
            'token' => 'tok_card_wh_1',
            'idempotency_key' => 'idem_wh_card_1',
            'privacy_consent' => true,
        ], 'en', '190.1.2.3');
        $cardResult = $engineWithTrailingSlash->settleDirectCheckout($cardReq);
        $this->assertTrue($cardResult->success);
        $this->assertSame('confirmed', $cardResult->status);

        // 2. PSE (Asynchronous Settlement)
        [$pseIn, $pseOut] = RelativeStayDates::future(55, 3);
        $this->paymentGateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_pse_wh_2',
            status: 'pending',
            statusDetail: 'pending_waiting_transfer',
            paymentMethodId: 'pse',
            transactionAmount: 1450000.0,
            externalResourceUrl: 'https://mercadopago.com/pse/redirect/wh2'
        ));
        $pseReq = BookingPaymentRequest::fromArray([
            'property_id' => '1606',
            'check_in' => $pseIn,
            'check_out' => $pseOut,
            'guest_name' => 'PSE Webhook Guest',
            'guest_email' => 'pse.wh@example.com',
            'guest_phone' => '+573004445566',
            'payment_method_id' => 'pse',
            'identification_type' => 'CC',
            'identification_number' => '1020304050',
            'financial_institution' => '1077',
            'idempotency_key' => 'idem_wh_pse_2',
            'privacy_consent' => true,
        ], 'es', '190.1.2.4');
        $pseResult = $engineWithTrailingSlash->settleDirectCheckout($pseReq);
        $this->assertTrue($pseResult->success);
        $this->assertSame('pending_payment', $pseResult->status);

        // 3. Cash Voucher (Efecty Asynchronous Settlement)
        [$cashIn, $cashOut] = RelativeStayDates::future(65, 3);
        $this->paymentGateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_efecty_wh_3',
            status: 'pending',
            statusDetail: 'pending_waiting_payment',
            paymentMethodId: 'efecty',
            transactionAmount: 1450000.0,
            externalResourceUrl: 'https://mercadopago.com/ticket/wh3',
            barcode: '333444555',
            verificationCode: 'VCH333'
        ));
        $cashReq = BookingPaymentRequest::fromArray([
            'property_id' => '1606',
            'check_in' => $cashIn,
            'check_out' => $cashOut,
            'guest_name' => 'Cash Webhook Guest',
            'guest_email' => 'cash.wh@example.com',
            'guest_phone' => '+573007778899',
            'payment_method_id' => 'efecty',
            'idempotency_key' => 'idem_wh_efecty_3',
            'privacy_consent' => true,
        ], 'es', '190.1.2.5');
        $cashResult = $engineWithTrailingSlash->settleDirectCheckout($cashReq);
        $this->assertTrue($cashResult->success);
        $this->assertSame('pending_payment', $cashResult->status);

        $intents = $this->paymentGateway->getRecordedIntents();
        $this->assertCount(3, $intents);
        $this->assertSame(['visa', 'pse', 'efecty'], array_map(
            static fn (PaymentIntent $intent): string => $intent->paymentMethodId,
            $intents
        ));

        foreach ($intents as $intent) {
            $this->assertSame($expectedNotificationUrl, $intent->notificationUrl);
            $this->assertSame($expectedNotificationUrl, $intent->toArray()['notification_url'] ?? null);
        }

        $this->assertSame('individual', $intents[1]->payerEntityType);
    }

    // =========================================================================
    // 6. WEBHOOK RECONCILIATION (APPROVED, RESURRECTION, FULL & PARTIAL REFUNDS)
    // =========================================================================

    public function testReconcileWebhookPaymentConfirmsPendingReservationAndGuardsIntegrity(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 3);
        $pending = Reservation::create(
            reservationUid: 'ovf_wh_pending',
            propertyId: '1707',
            guestName: 'Webhook Guest',
            guestEmail: 'wh@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1450000.0,
            status: ReservationStatus::PENDING_PAYMENT,
            paymentMethodId: 'efecty'
        );
        $this->persistenceAdapter->save($pending);

        // Wrong currency must fail closed with 422
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_bad_currency',
            'status' => 'approved',
            'currency_id' => 'USD',
            'external_reference' => 'ovf_wh_pending',
            'transaction_amount' => 1450000.0,
            'payment_method_id' => 'efecty',
        ]);
        $badCurrency = $this->engine->reconcileWebhookPayment('pay_bad_currency');
        $this->assertFalse($badCurrency->success);
        $this->assertSame(422, $badCurrency->httpStatusCode);

        // Underpaid COP amount must fail closed with 422
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_underpaid',
            'status' => 'approved',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_wh_pending',
            'transaction_amount' => 500000.0,
            'payment_method_id' => 'efecty',
        ]);
        $underpaid = $this->engine->reconcileWebhookPayment('pay_underpaid');
        $this->assertFalse($underpaid->success);
        $this->assertSame(422, $underpaid->httpStatusCode);

        // Valid COP payment confirms reservation
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_wh_ok',
            'status' => 'approved',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_wh_pending',
            'transaction_amount' => 1450000.0,
            'payment_method_id' => 'efecty',
        ]);
        $ok = $this->engine->reconcileWebhookPayment('pay_wh_ok');
        $this->assertTrue($ok->success);
        $this->assertSame('confirmed', $ok->status);
        $this->assertSame(
            ReservationStatus::CONFIRMED,
            $this->persistenceAdapter->getReservation('ovf_wh_pending')?->status
        );
        $this->assertTrue($this->eventPublisherAdapter->hasConfirmed('ovf_wh_pending'));

        // Replay is idempotent
        $replay = $this->engine->reconcileWebhookPayment('pay_wh_ok');
        $this->assertTrue($replay->success);
        $this->assertSame('already_confirmed', $replay->status);
    }

    public function testReconcileWebhookPaymentPartialAndFullRefundsWithoutRawSql(): void
    {
        $today = RelativeStayDates::today();
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4, $today);
        [$multiIn, $multiOut] = RelativeStayDates::future(55, 4, $today);

        $confirmed = Reservation::create(
            reservationUid: 'ovf_wh_ref',
            propertyId: '1606',
            guestName: 'Refund Webhook Guest',
            guestEmail: 'refwh@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'visa',
            mercadopagoPaymentId: 'pay_wh_ref_1',
            paymentStatus: 'approved'
        );
        $this->persistenceAdapter->save($confirmed);

        // 1. Partial refund webhook updates status, records refund item & audit log
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_wh_ref_1',
            'status' => 'partially_refunded',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_wh_ref',
            'transaction_amount' => 1000000.0,
            'transaction_amount_refunded' => 300000.0,
            'payment_method_id' => 'visa',
            'refunds' => [
                ['id' => 'mp_ref_part_1', 'payment_id' => 'pay_wh_ref_1', 'amount' => 300000.0, 'status' => 'approved'],
            ],
        ]);

        $partial = $this->engine->reconcileWebhookPayment('pay_wh_ref_1');
        $this->assertTrue($partial->success);
        $this->assertSame('partial_refund_synced', $partial->status);
        $afterPartial = $this->persistenceAdapter->getReservation('ovf_wh_ref');
        $this->assertNotNull($afterPartial);
        $this->assertSame(ReservationStatus::CONFIRMED, $afterPartial->status);
        $this->assertSame('partially_refunded', $afterPartial->paymentStatus);
        $this->assertSame(300000.0, $afterPartial->refundedAmount);
        $this->assertCount(1, $this->persistenceAdapter->getRefunds());
        $partialAuditRecords = array_filter(
            $this->auditAdapter->getRecords(),
            static fn(array $r): bool => $r['action'] === 'external_partial_refund'
        );
        $this->assertCount(1, $partialAuditRecords);

        // 2. Subsequent full refund webhook cancels reservation for remaining 700,000 COP and deduplicates prior refund item
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_wh_ref_1',
            'status' => 'refunded',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_wh_ref',
            'transaction_amount' => 1000000.0,
            'transaction_amount_refunded' => 1000000.0,
            'payment_method_id' => 'visa',
            'refunds' => [
                ['id' => 'mp_ref_part_1', 'payment_id' => 'pay_wh_ref_1', 'amount' => 300000.0, 'status' => 'approved'],
                ['id' => 'mp_ref_full_2', 'payment_id' => 'pay_wh_ref_1', 'amount' => 700000.0, 'status' => 'approved'],
            ],
        ]);

        $full = $this->engine->reconcileWebhookPayment('pay_wh_ref_1');
        $this->assertTrue($full->success);
        $this->assertSame('refund_cancelled', $full->status);
        $afterFull = $this->persistenceAdapter->getReservation('ovf_wh_ref');
        $this->assertNotNull($afterFull);
        $this->assertSame(ReservationStatus::CANCELLED, $afterFull->status);
        $this->assertSame('refunded', $afterFull->paymentStatus);
        $this->assertSame(1000000.0, $afterFull->refundedAmount);
        $this->assertCount(2, $this->persistenceAdapter->getRefunds());
        $this->assertTrue($this->eventPublisherAdapter->hasCancelled('ovf_wh_ref'));

        // 3. Replaying full refund webhook on already-cancelled reservation is idempotent (still 2 refund rows)
        $fullReplay = $this->engine->reconcileWebhookPayment('pay_wh_ref_1');
        $this->assertTrue($fullReplay->success);
        $this->assertSame('refund_cancelled', $fullReplay->status);
        $this->assertCount(2, $this->persistenceAdapter->getRefunds());

        // 4. Multi-item full refund on an active stay must record exact line-item amounts without double counting
        $multiStay = Reservation::create(
            reservationUid: 'ovf_wh_multi_ref',
            propertyId: '1707',
            guestName: 'Multi Refund Guest',
            guestEmail: 'multi@example.com',
            guestPhone: '+573001112233',
            checkIn: $multiIn,
            checkOut: $multiOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'visa',
            mercadopagoPaymentId: 'pay_wh_multi_1',
            paymentStatus: 'approved'
        );
        $this->persistenceAdapter->save($multiStay);
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_wh_multi_1',
            'status' => 'refunded',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_wh_multi_ref',
            'transaction_amount' => 1000000.0,
            'transaction_amount_refunded' => 1000000.0,
            'payment_method_id' => 'visa',
            'refunds' => [
                ['id' => 'mp_multi_1', 'payment_id' => 'pay_wh_multi_1', 'amount' => 300000.0, 'status' => 'approved'],
                ['id' => 'mp_multi_2', 'payment_id' => 'pay_wh_multi_1', 'amount' => 700000.0, 'status' => 'approved'],
            ],
        ]);
        $multiRes = $this->engine->reconcileWebhookPayment('pay_wh_multi_1');
        $this->assertTrue($multiRes->success);
        $multiRefundRows = array_values(array_filter(
            $this->persistenceAdapter->getRefunds(),
            static fn(array $r): bool => $r['reservation_uid'] === 'ovf_wh_multi_ref'
        ));
        $this->assertCount(2, $multiRefundRows);
        $this->assertSame(1000000.0, array_sum(array_column($multiRefundRows, 'amount')));
    }

    public function testReconcileWebhookPaymentHandlesFullRefundOnConcludedStayWithout500(): void
    {
        [$concludedIn, $concludedOut] = RelativeStayDates::past(30, 4);
        $concluded = Reservation::create(
            reservationUid: 'ovf_wh_concluded_ref',
            propertyId: '1606',
            guestName: 'Concluded Refund Guest',
            guestEmail: 'concref@example.com',
            guestPhone: '+573001112233',
            checkIn: $concludedIn,
            checkOut: $concludedOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'visa',
            mercadopagoPaymentId: 'pay_wh_conc_1',
            paymentStatus: 'approved'
        );
        $this->persistenceAdapter->save($concluded);

        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_wh_conc_1',
            'status' => 'refunded',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_wh_concluded_ref',
            'transaction_amount' => 1000000.0,
            'transaction_amount_refunded' => 1000000.0,
            'payment_method_id' => 'visa',
            'refunds' => [
                ['id' => 'mp_conc_1', 'payment_id' => 'pay_wh_conc_1', 'amount' => 1000000.0, 'status' => 'approved'],
            ],
        ]);

        $res = $this->engine->reconcileWebhookPayment('pay_wh_conc_1');
        $this->assertTrue($res->success);
        $this->assertSame(200, $res->httpStatusCode);
        $after = $this->persistenceAdapter->getReservation('ovf_wh_concluded_ref');
        $this->assertNotNull($after);
        $this->assertSame('refunded', $after->paymentStatus);
        $this->assertSame(1000000.0, $after->refundedAmount);
    }

    public function testReconcileWebhookPaymentEnforcesResurrectionDefenseAndGatewayErrorHandling(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $cancelled = Reservation::create(
            reservationUid: 'ovf_wh_cancelled',
            propertyId: '1606',
            guestName: 'Cancelled Guest',
            guestEmail: 'c@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED
        );
        $this->persistenceAdapter->save($cancelled);

        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_late_approved',
            'status' => 'approved',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_wh_cancelled',
            'transaction_amount' => 1000000.0,
        ]);

        $res = $this->engine->reconcileWebhookPayment('pay_late_approved');
        $this->assertTrue($res->success);
        $this->assertSame('ignored_cancelled_terminal', $res->status);
        $this->assertSame(
            ReservationStatus::CANCELLED,
            $this->persistenceAdapter->getReservation('ovf_wh_cancelled')?->status
        );

        // Gateway failure returns 502 cleanly
        $this->paymentGateway->stageException(new PaymentGatewayException('Mercado Pago timeout', 504, 'network_timeout'));
        $err = $this->engine->reconcileWebhookPayment('pay_timeout');
        $this->assertFalse($err->success);
        $this->assertSame(502, $err->httpStatusCode);
    }

    // =========================================================================
    // Cancellation Settlement Adjustment Tests (Ticket #390 / ADR 0011)
    // =========================================================================

    public function testAdjustCancellationSettlementBidirectionalTransitionsAndAppendOnlyReversals(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(50, 4);
        $cancelled = Reservation::create(
            reservationUid: 'res-abnb-adj-1',
            propertyId: '1707',
            guestName: 'Sofia Airbnb',
            guestEmail: 'airbnb-adj1@guest.oceanviewflats.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'airbnb',
            paymentStatus: 'approved',
            doorCode: '048291#',
            source: 'airbnb',
            notes: '[Cancelled 2026-06-01 10:00] Initial Airbnb cancel',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($cancelled);

        $actor = ActorContext::admin(7, '10.0.0.5', 'PHPUnit');

        // 1. Policy Retention (approved, 0 refunded) -> Partial Refund (400,000)
        $step1 = $this->engine->adjustCancellationSettlement(
            'res-abnb-adj-1',
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Airbnb partial payout reconciliation',
                targetRefundedAmountCop: 400000.0,
                actor: $actor
            )
        );

        $this->assertSame(400000.0, $step1->refundDeltaCop);
        $this->assertSame(400000.0, $step1->newRefundedAmountCop);
        $this->assertSame(600000.0, $step1->newPolicyRetentionCop);
        $this->assertFalse($step1->emailSent);
        $this->assertNull($step1->refundReceipt);
        $this->assertNotNull($step1->auditLogId);
        $this->assertSame(ReservationStatus::CANCELLED, $step1->reservation->status);
        $this->assertSame('partially_refunded', $step1->reservation->paymentStatus);
        $this->assertSame(400000.0, $step1->reservation->refundedAmount);
        $this->assertSame($checkIn, $step1->reservation->checkIn);
        $this->assertSame($checkOut, $step1->reservation->checkOut);
        $this->assertSame('1707', $step1->reservation->propertyId);
        $this->assertSame('048291#', $step1->reservation->doorCode);
        $this->assertSame(1000000.0, $step1->reservation->totalPrice);
        $this->assertStringContainsString('[Settlement Adjusted ', (string) $step1->reservation->notes);
        $this->assertStringContainsString('Airbnb partial payout reconciliation', (string) $step1->reservation->notes);

        // 2. Partial Refund (400,000) -> Full Refund (1,000,000) => +600,000 approved delta
        $step2 = $this->engine->adjustCancellationSettlement(
            'res-abnb-adj-1',
            CancellationSettlementAdjustmentRequest::fullRefund(
                reason: 'Airbnb refunded full balance',
                actor: $actor
            )
        );

        $this->assertSame(600000.0, $step2->refundDeltaCop);
        $this->assertSame(1000000.0, $step2->newRefundedAmountCop);
        $this->assertSame(0.0, $step2->newPolicyRetentionCop);
        $this->assertSame('refunded', $step2->reservation->paymentStatus);

        // 3. Full Refund (1,000,000) -> Partial Refund (250,000) => -750,000 reversed delta
        $step3 = $this->engine->adjustCancellationSettlement(
            'res-abnb-adj-1',
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Corrected retention after resolution center payout',
                targetRefundedAmountCop: 250000.0,
                actor: $actor
            )
        );

        $this->assertSame(-750000.0, $step3->refundDeltaCop);
        $this->assertSame(250000.0, $step3->newRefundedAmountCop);
        $this->assertSame(750000.0, $step3->newPolicyRetentionCop);
        $this->assertSame('partially_refunded', $step3->reservation->paymentStatus);

        // 4. Partial Refund (250,000) -> Void (0 refunded, voided) => -250,000 reversed delta
        $step4 = $this->engine->adjustCancellationSettlement(
            'res-abnb-adj-1',
            CancellationSettlementAdjustmentRequest::void(
                reason: 'No funds were ever collected',
                actor: $actor
            )
        );

        $this->assertSame(-250000.0, $step4->refundDeltaCop);
        $this->assertSame(0.0, $step4->newRefundedAmountCop);
        $this->assertSame(0.0, $step4->newPolicyRetentionCop);
        $this->assertSame('voided', $step4->reservation->paymentStatus);

        // 5. Void (0 refunded) -> Full Policy Retention (approved, 0 refunded) => 0 delta, NO ledger row
        $step5 = $this->engine->adjustCancellationSettlement(
            'res-abnb-adj-1',
            CancellationSettlementAdjustmentRequest::policyRetention(
                reason: 'Restored policy retention after confirming bank receipt',
                actor: $actor
            )
        );

        $this->assertSame(0.0, $step5->refundDeltaCop);
        $this->assertSame(0.0, $step5->newRefundedAmountCop);
        $this->assertSame(1000000.0, $step5->newPolicyRetentionCop);
        $this->assertSame('approved', $step5->reservation->paymentStatus);

        // Verify strictly append-only refund ledger: 4 rows (steps 1..4), none for zero-delta step 5, summing to 0.0
        $refundRows = $this->persistenceAdapter->getRefunds();
        $this->assertCount(4, $refundRows);
        $this->assertSame(400000.0, $refundRows[0]['amount']);
        $this->assertSame('approved', $refundRows[0]['status']);
        $this->assertSame('admin_adjustment', $refundRows[0]['source']);
        $this->assertSame('offline', $refundRows[0]['mercadopago_payment_id']);
        $this->assertSame(600000.0, $refundRows[1]['amount']);
        $this->assertSame('approved', $refundRows[1]['status']);
        $this->assertSame(-750000.0, $refundRows[2]['amount']);
        $this->assertSame('reversed', $refundRows[2]['status']);
        $this->assertSame('admin_adjustment', $refundRows[2]['source']);
        $this->assertSame(-250000.0, $refundRows[3]['amount']);
        $this->assertSame('reversed', $refundRows[3]['status']);

        $ledgerSum = array_sum(array_map(static fn(array $r): float => (float) $r['amount'], $refundRows));
        $this->assertEqualsWithDelta($step5->reservation->refundedAmount, $ledgerSum, 0.001);

        // Verify no gateway calls and no outbound lifecycle events
        $this->assertEmpty($this->paymentGateway->getRefundCalls());
        $this->assertEmpty($this->eventPublisherAdapter->getCancelledEvents());

        // Verify immutable audit logs with before/after diffs
        $auditRecords = $this->auditAdapter->getRecords();
        $this->assertCount(5, $auditRecords);
        $firstAudit = $auditRecords[0];
        $this->assertSame('cancellation_settlement_adjusted', $firstAudit['action']);
        $this->assertSame('res-abnb-adj-1', $firstAudit['entityId']);
        $this->assertIsArray($firstAudit['payloadBefore']);
        $this->assertIsArray($firstAudit['payloadAfter']);
        $this->assertSame('approved', $firstAudit['payloadBefore']['payment_status']);
        $this->assertSame(0.0, $firstAudit['payloadBefore']['refunded_amount']);
        $this->assertSame(1000000.0, $firstAudit['payloadBefore']['policy_retention']);
        $this->assertSame('partially_refunded', $firstAudit['payloadAfter']['payment_status']);
        $this->assertSame(400000.0, $firstAudit['payloadAfter']['refunded_amount']);
        $this->assertSame(600000.0, $firstAudit['payloadAfter']['policy_retention']);
        $this->assertSame('partial_refund', $firstAudit['payloadAfter']['settlement_mode']);
    }

    public function testAdjustCancellationSettlementZeroDeltaApprovedToVoidAppendsNoRefundRow(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 3);
        $cancelled = Reservation::create(
            reservationUid: 'res-man-void-1',
            propertyId: '1606',
            guestName: 'Unpaid Manual Guest',
            guestEmail: 'unpaid@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 900000.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'bank_transfer',
            paymentStatus: 'approved',
            source: 'bank_transfer',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($cancelled);

        $result = $this->engine->adjustCancellationSettlement(
            'res-man-void-1',
            CancellationSettlementAdjustmentRequest::void(
                reason: 'Guest never completed bank transfer',
                actor: ActorContext::admin(1, '127.0.0.1', 'PHPUnit')
            )
        );

        $this->assertSame('voided', $result->reservation->paymentStatus);
        $this->assertSame(0.0, $result->newRefundedAmountCop);
        $this->assertSame(0.0, $result->newPolicyRetentionCop);
        $this->assertSame(0.0, $result->refundDeltaCop);
        $this->assertEmpty($this->persistenceAdapter->getRefunds());
        $this->assertCount(1, $this->auditAdapter->getRecords());
        $voidAudit = $this->auditAdapter->getRecords()[0];
        $this->assertIsArray($voidAudit['payloadBefore']);
        $this->assertIsArray($voidAudit['payloadAfter']);
        $this->assertSame(900000.0, $voidAudit['payloadBefore']['policy_retention']);
        $this->assertSame(0.0, $voidAudit['payloadAfter']['policy_retention']);
    }

    public function testAdjustCancellationSettlementAllowsPiiRedactedAndCancelledOfflineHolds(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(40, 3);
        $redacted = Reservation::create(
            reservationUid: 'res-man-redacted',
            propertyId: '1606',
            guestName: 'Redacted Guest',
            guestEmail: 'redacted@oceanviewflats.local',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 800000.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'cash',
            paymentStatus: 'approved',
            source: 'cash',
            refundedAmount: 0.0,
            piiRedactedAt: new DateTimeImmutable('2026-01-10 12:00:00', $this->tz)
        );
        $this->persistenceAdapter->save($redacted);

        $redactedResult = $this->engine->adjustCancellationSettlement(
            'res-man-redacted',
            CancellationSettlementAdjustmentRequest::void('Historical bookkeeping correction')
        );
        $this->assertSame('voided', $redactedResult->reservation->paymentStatus);
        $this->assertTrue($redactedResult->reservation->isPiiRedacted());

        // Cancelled non-gateway hold (payment_status = pending_payment)
        $cancelledHold = Reservation::create(
            reservationUid: 'res-hold-offline',
            propertyId: '1707',
            guestName: 'Hold Guest',
            guestEmail: 'hold@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 700000.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'bank_transfer',
            paymentStatus: 'pending_payment',
            source: 'bank_transfer',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($cancelledHold);

        $holdResult = $this->engine->adjustCancellationSettlement(
            'res-hold-offline',
            CancellationSettlementAdjustmentRequest::policyRetention('Partial deposit retained before cancellation')
        );
        $this->assertSame('approved', $holdResult->reservation->paymentStatus);
        $this->assertSame(700000.0, $holdResult->newPolicyRetentionCop);
    }

    public function testAdjustCancellationSettlementEnforcesZeroPriceGuard(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 2);
        $zeroApproved = Reservation::create(
            reservationUid: 'res-zero-approved',
            propertyId: '1606',
            guestName: 'Zero Guest',
            guestEmail: 'zero@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 0.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'airbnb',
            paymentStatus: 'approved',
            source: 'airbnb',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($zeroApproved);

        // Monetary mode rejected on $0 stay
        try {
            $this->engine->adjustCancellationSettlement(
                'res-zero-approved',
                CancellationSettlementAdjustmentRequest::fullRefund('Should fail on zero price')
            );
            $this->fail('Expected ReservationValidationException for monetary mode on $0 stay');
        } catch (ReservationValidationException $e) {
            $this->assertSame('ZERO_PRICE_MONETARY_ADJUSTMENT_DISALLOWED', $e->getErrorCode());
        }

        // Voiding erroneous approved status on $0 stay is permitted
        $voidResult = $this->engine->adjustCancellationSettlement(
            'res-zero-approved',
            CancellationSettlementAdjustmentRequest::void('Clear erroneous approved status on $0 Reservation')
        );
        $this->assertSame('voided', $voidResult->reservation->paymentStatus);
        $this->assertEmpty($this->persistenceAdapter->getRefunds());

        // Voiding a $0 stay that is not 'approved' (e.g. pending_payment) is rejected
        $zeroPending = Reservation::create(
            reservationUid: 'res-zero-pending',
            propertyId: '1606',
            guestName: 'Zero Pending',
            guestEmail: 'zerop@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 0.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'manual_override',
            paymentStatus: 'pending_payment',
            source: 'manual_override',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($zeroPending);

        $this->expectException(ReservationValidationException::class);
        $this->engine->adjustCancellationSettlement(
            'res-zero-pending',
            CancellationSettlementAdjustmentRequest::void('Not approved')
        );
    }

    public function testAdjustCancellationSettlementRejectsIneligibleStates(): void
    {
        [$futureIn, $futureOut] = RelativeStayDates::future(45, 4);
        [$pastIn, $pastOut] = RelativeStayDates::past(25, 3);

        $cases = [
            'active_confirmed' => Reservation::create(
                reservationUid: 'res-inelig-confirmed',
                propertyId: '1606',
                guestName: 'Active Confirmed',
                guestEmail: 'ac@example.com',
                guestPhone: '',
                checkIn: $futureIn,
                checkOut: $futureOut,
                totalPrice: 1000000.0,
                status: ReservationStatus::CONFIRMED,
                paymentStatus: 'approved',
                source: 'manual_override'
            ),
            'active_pending' => Reservation::create(
                reservationUid: 'res-inelig-pending',
                propertyId: '1606',
                guestName: 'Active Pending',
                guestEmail: 'ap@example.com',
                guestPhone: '',
                checkIn: $futureIn,
                checkOut: $futureOut,
                totalPrice: 1000000.0,
                status: ReservationStatus::PENDING_PAYMENT,
                paymentStatus: 'pending_payment',
                source: 'manual_override'
            ),
            'concluded' => Reservation::create(
                reservationUid: 'res-inelig-concluded',
                propertyId: '1606',
                guestName: 'Concluded',
                guestEmail: 'conc@example.com',
                guestPhone: '',
                checkIn: $pastIn,
                checkOut: $pastOut,
                totalPrice: 1000000.0,
                status: ReservationStatus::CONFIRMED,
                paymentStatus: 'approved',
                source: 'manual_override'
            ),
            'owner_stay' => Reservation::create(
                reservationUid: 'res-inelig-owner',
                propertyId: '1606',
                guestName: 'Owner Stay',
                guestEmail: 'owner@example.com',
                guestPhone: '',
                checkIn: $futureIn,
                checkOut: $futureOut,
                totalPrice: 0.0,
                status: ReservationStatus::CANCELLED,
                paymentStatus: 'approved',
                source: 'owner_stay'
            ),
        ];

        foreach ($cases as $label => $res) {
            $this->persistenceAdapter->save($res);
            try {
                $this->engine->adjustCancellationSettlement(
                    $res->reservationUid,
                    CancellationSettlementAdjustmentRequest::void('Attempting ineligible adjustment: ' . $label)
                );
                $this->fail('Expected InvalidReservationStateException for case: ' . $label);
            } catch (InvalidReservationStateException $e) {
                $this->assertSame('adjust_cancellation_settlement', $e->getAttemptedTransition());
            }
        }

        // Missing reservation throws ReservationNotFoundException
        $this->expectException(ReservationNotFoundException::class);
        $this->engine->adjustCancellationSettlement(
            'res-does-not-exist',
            CancellationSettlementAdjustmentRequest::void('Missing stay')
        );
    }

    public function testAdjustCancellationSettlementRejectsEmptyReasonNoOpAndInvalidPartialAmounts(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(55, 4);
        $cancelled = Reservation::create(
            reservationUid: 'res-val-checks',
            propertyId: '1606',
            guestName: 'Validation Guest',
            guestEmail: 'val@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'approved',
            source: 'manual_override',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($cancelled);

        // 1. Empty reason
        try {
            $this->engine->adjustCancellationSettlement(
                'res-val-checks',
                CancellationSettlementAdjustmentRequest::void('   ')
            );
            $this->fail('Expected ReservationValidationException for empty reason');
        } catch (ReservationValidationException $e) {
            $this->assertSame('EMPTY_ADJUSTMENT_REASON', $e->getErrorCode());
        }

        // 2. No-op (already approved with $0 refunded -> policy_retention)
        try {
            $this->engine->adjustCancellationSettlement(
                'res-val-checks',
                CancellationSettlementAdjustmentRequest::policyRetention('No change here')
            );
            $this->fail('Expected ReservationValidationException for no-op adjustment');
        } catch (ReservationValidationException $e) {
            $this->assertSame('NOOP_SETTLEMENT_ADJUSTMENT', $e->getErrorCode());
        }

        // 3. Excessive partial refund (> totalPrice)
        try {
            $this->engine->adjustCancellationSettlement(
                'res-val-checks',
                CancellationSettlementAdjustmentRequest::partialRefund('Too much', 1200000.0)
            );
            $this->fail('Expected ExcessiveRefundException');
        } catch (ExcessiveRefundException $e) {
            $this->assertSame('EXCESSIVE_REFUND', $e->getErrorCode());
        }

        // 4. Partial amount equal to total price
        try {
            $this->engine->adjustCancellationSettlement(
                'res-val-checks',
                CancellationSettlementAdjustmentRequest::partialRefund('Use full instead', 1000000.0)
            );
            $this->fail('Expected ReservationValidationException for partial == total');
        } catch (ReservationValidationException $e) {
            $this->assertSame('PARTIAL_REFUND_EQUALS_TOTAL', $e->getErrorCode());
        }

        // 5. Partial amount <= 0
        try {
            $this->engine->adjustCancellationSettlement(
                'res-val-checks',
                CancellationSettlementAdjustmentRequest::partialRefund('Zero partial', 0.0)
            );
            $this->fail('Expected ReservationValidationException for partial <= 0');
        } catch (ReservationValidationException $e) {
            $this->assertSame('INVALID_PARTIAL_REFUND_AMOUNT', $e->getErrorCode());
        }

        // 6. Live gateway dispatch requested on non-gateway stay
        try {
            $this->engine->adjustCancellationSettlement(
                'res-val-checks',
                CancellationSettlementAdjustmentRequest::fullRefund(
                    reason: 'Invalid gateway flag',
                    dispatchGatewayRefund: true
                )
            );
            $this->fail('Expected ReservationValidationException for gateway dispatch without MP payment ID');
        } catch (ReservationValidationException $e) {
            $this->assertSame('GATEWAY_REFUND_REQUIRES_PAYMENT_ID', $e->getErrorCode());
        }

        $this->assertEmpty($this->persistenceAdapter->getRefunds());
        $this->assertEmpty($this->auditAdapter->getRecords());
    }

    // =========================================================================
    // Mercado Pago Guardrails, Live Incremental Refunds & Opt-In Notice (#391)
    // =========================================================================

    public function testAdjustCancellationSettlementEnforcesVerifiedMercadoPagoGatewayRefundFloor(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(60, 4);
        $mpCancelled = Reservation::create(
            reservationUid: 'ovf_mp_floor_1',
            propertyId: '1606',
            guestName: 'Laura Direct',
            guestEmail: 'laura@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1200000.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'visa',
            mercadopagoPaymentId: 'pay_mp_floor_1',
            paymentStatus: 'partially_refunded',
            source: 'web',
            refundedAmount: 600000.0
        );
        $this->persistenceAdapter->save($mpCancelled);

        // 1. Verified approved gateway refund -> counts toward floor (400,000)
        $this->persistenceAdapter->recordRefund([
            'reservation_uid' => 'ovf_mp_floor_1',
            'mercadopago_refund_id' => 'mp_ref_400k',
            'mercadopago_payment_id' => 'pay_mp_floor_1',
            'amount' => 400000.0,
            'status' => 'approved',
            'reason' => 'Initial partial MP refund',
            'source' => 'admin_pms',
        ]);
        // 2. Ledger-only approved refund (null MP refund ID) -> excluded from verified floor
        $this->persistenceAdapter->recordRefund([
            'reservation_uid' => 'ovf_mp_floor_1',
            'mercadopago_refund_id' => null,
            'mercadopago_payment_id' => 'pay_mp_floor_1',
            'amount' => 200000.0,
            'status' => 'approved',
            'reason' => 'Out-of-band wire adjustment',
            'source' => 'admin_adjustment',
        ]);
        // 3. Rejected row with MP refund ID -> excluded from verified floor
        $this->persistenceAdapter->recordRefund([
            'reservation_uid' => 'ovf_mp_floor_1',
            'mercadopago_refund_id' => 'mp_ref_rejected',
            'mercadopago_payment_id' => 'pay_mp_floor_1',
            'amount' => 150000.0,
            'status' => 'rejected',
            'reason' => 'Rejected attempt',
            'source' => 'admin_pms',
        ]);
        // 4. Blank whitespace MP refund ID -> excluded from verified floor
        $this->persistenceAdapter->recordRefund([
            'reservation_uid' => 'ovf_mp_floor_1',
            'mercadopago_refund_id' => '   ',
            'mercadopago_payment_id' => 'pay_mp_floor_1',
            'amount' => 100000.0,
            'status' => 'approved',
            'reason' => 'Blank ref id',
            'source' => 'admin_adjustment',
        ]);

        $this->assertSame(400000.0, $this->persistenceAdapter->getVerifiedGatewayRefundedAmount('ovf_mp_floor_1'));

        // Reject partial refund strictly below verified floor (399,999 < 400,000)
        try {
            $this->engine->adjustCancellationSettlement(
                'ovf_mp_floor_1',
                CancellationSettlementAdjustmentRequest::partialRefund('Below floor', 399999.0)
            );
            $this->fail('Expected ReservationValidationException below verified gateway floor');
        } catch (ReservationValidationException $e) {
            $this->assertSame('BELOW_VERIFIED_GATEWAY_REFUND_FLOOR', $e->getErrorCode());
        }

        // Reject policy_retention (target 0 < 400,000)
        try {
            $this->engine->adjustCancellationSettlement(
                'ovf_mp_floor_1',
                CancellationSettlementAdjustmentRequest::policyRetention('Attempt full retention')
            );
            $this->fail('Expected ReservationValidationException for policy_retention below verified floor');
        } catch (ReservationValidationException $e) {
            $this->assertSame('BELOW_VERIFIED_GATEWAY_REFUND_FLOOR', $e->getErrorCode());
        }

        // Reject void when verified gateway refunds > 0
        try {
            $this->engine->adjustCancellationSettlement(
                'ovf_mp_floor_1',
                CancellationSettlementAdjustmentRequest::void('Attempt void with verified MP refund')
            );
            $this->fail('Expected ReservationValidationException for void with verified gateway refund');
        } catch (ReservationValidationException $e) {
            $this->assertSame('VOID_DISALLOWED_WITH_VERIFIED_GATEWAY_REFUND', $e->getErrorCode());
        }

        // Allow downward ledger-only adjustment down to exact verified floor (600,000 -> 400,000)
        $result = $this->engine->adjustCancellationSettlement(
            'ovf_mp_floor_1',
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Reversed mistaken offline wire entry back to verified gateway floor',
                targetRefundedAmountCop: 400000.0,
                actor: ActorContext::admin(1, '127.0.0.1', 'PHPUnit')
            )
        );

        $this->assertSame(-200000.0, $result->refundDeltaCop);
        $this->assertSame(400000.0, $result->newRefundedAmountCop);
        $this->assertSame(800000.0, $result->newPolicyRetentionCop);
        $this->assertSame('partially_refunded', $result->reservation->paymentStatus);
        $this->assertNull($result->refundReceipt);
        $this->assertEmpty($this->paymentGateway->getRefundCalls());

        $refunds = $this->persistenceAdapter->getRefunds();
        $lastRefund = $refunds[count($refunds) - 1];
        $this->assertSame(-200000.0, $lastRefund['amount']);
        $this->assertSame('reversed', $lastRefund['status']);
        $this->assertSame('admin_adjustment', $lastRefund['source']);
        $this->assertNull($lastRefund['mercadopago_refund_id']);
        $this->assertSame('pay_mp_floor_1', $lastRefund['mercadopago_payment_id']);
    }

    public function testAdjustCancellationSettlementDispatchesPreTransactionLiveIncrementalGatewayRefund(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(62, 3);
        $mpCancelled = Reservation::create(
            reservationUid: 'ovf_mp_live_1',
            propertyId: '1707',
            guestName: 'Andres Direct',
            guestEmail: 'andres@example.com',
            guestPhone: '+573009998877',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1200000.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'master',
            mercadopagoPaymentId: 'pay_mp_live_1',
            paymentStatus: 'partially_refunded',
            source: 'web',
            refundedAmount: 400000.0
        );
        $this->persistenceAdapter->save($mpCancelled);
        $this->persistenceAdapter->recordRefund([
            'reservation_uid' => 'ovf_mp_live_1',
            'mercadopago_refund_id' => 'mp_initial_400',
            'mercadopago_payment_id' => 'pay_mp_live_1',
            'amount' => 400000.0,
            'status' => 'approved',
            'reason' => 'Initial cancellation partial refund',
            'source' => 'admin_pms',
        ]);

        // Reject live gateway dispatch on a real non-no-op downward adjustment (current refunded 400k, verified floor 0, target 200k -> delta -200k)
        $downwardStay = Reservation::create(
            reservationUid: 'ovf_mp_downward_1',
            propertyId: '1707',
            guestName: 'Downward Delta Guest',
            guestEmail: 'downward@example.com',
            guestPhone: '+573009998877',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1200000.0,
            status: ReservationStatus::CANCELLED,
            paymentMethodId: 'master',
            mercadopagoPaymentId: 'pay_mp_downward_1',
            paymentStatus: 'partially_refunded',
            source: 'web',
            refundedAmount: 400000.0
        );
        $this->persistenceAdapter->save($downwardStay);

        try {
            $this->engine->adjustCancellationSettlement(
                'ovf_mp_downward_1',
                new CancellationSettlementAdjustmentRequest(
                    targetMode: CancellationSettlementMode::PARTIAL_REFUND,
                    reason: 'Trying live refund on downward delta',
                    targetRefundedAmountCop: 200000.0,
                    dispatchGatewayRefund: true
                )
            );
            $this->fail('Expected ReservationValidationException for downward adjustment with live gateway dispatch');
        } catch (ReservationValidationException $e) {
            $this->assertSame('GATEWAY_REFUND_REQUIRES_POSITIVE_DELTA', $e->getErrorCode());
            $this->assertEmpty($this->paymentGateway->getRefundCalls());
        }

        // Dispatch live incremental refund: 400,000 -> 900,000 (delta = +500,000)
        $result = $this->engine->adjustCancellationSettlement(
            'ovf_mp_live_1',
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Customer service goodwill incremental refund',
                targetRefundedAmountCop: 900000.0,
                actor: ActorContext::admin(2, '10.0.0.8', 'PHPUnit'),
                dispatchGatewayRefund: true
            )
        );

        $this->assertNotNull($result->refundReceipt);
        $this->assertSame(500000.0, $result->refundDeltaCop);
        $this->assertSame(900000.0, $result->newRefundedAmountCop);
        $this->assertSame(300000.0, $result->newPolicyRetentionCop);
        $this->assertSame('partially_refunded', $result->reservation->paymentStatus);
        $this->assertFalse($result->emailSent);

        // Verify deterministic collision-safe idempotency key and exact incremental delta
        $calls = $this->paymentGateway->getRefundCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('pay_mp_live_1', $calls[0]['paymentId']);
        $this->assertSame(500000.0, $calls[0]['amountCop']);
        $this->assertSame('ref_adj_ovf_mp_live_1_900000', $calls[0]['idempotencyKey']);

        // Verify refund ledger row recorded with source = 'admin_pms' and external refund ID
        $refunds = $this->persistenceAdapter->getRefunds();
        $this->assertCount(2, $refunds);
        $this->assertSame(500000.0, $refunds[1]['amount']);
        $this->assertSame('approved', $refunds[1]['status']);
        $this->assertSame('admin_pms', $refunds[1]['source']);
        $this->assertSame($result->refundReceipt->refundId, $refunds[1]['mercadopago_refund_id']);
        $this->assertSame('pay_mp_live_1', $refunds[1]['mercadopago_payment_id']);

        // Verified gateway floor is now 900,000 (400k + 500k)
        $this->assertSame(900000.0, $this->persistenceAdapter->getVerifiedGatewayRefundedAmount('ovf_mp_live_1'));

        // Audit payload captures gateway dispatch and external refund ID
        $auditRecords = $this->auditAdapter->getRecords();
        $this->assertCount(1, $auditRecords);
        $this->assertIsArray($auditRecords[0]['payloadAfter']);
        $this->assertTrue($auditRecords[0]['payloadAfter']['dispatch_gateway_refund']);
        $this->assertSame($result->refundReceipt->refundId, $auditRecords[0]['payloadAfter']['mercadopago_refund_id']);
    }

    public function testAdjustCancellationSettlementLiveGatewayFailureLeavesPersistenceAndAuditUntouched(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(65, 3);
        $mpCancelled = Reservation::create(
            reservationUid: 'ovf_mp_fail_1',
            propertyId: '1606',
            guestName: 'Failure Case Guest',
            guestEmail: 'failcase@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED,
            mercadopagoPaymentId: 'pay_mp_fail_1',
            paymentStatus: 'approved',
            source: 'web',
            notes: '[Cancelled 2026-06-01 09:00] Initial cancel',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($mpCancelled);
        $this->paymentGateway->simulateRefundFailure('Mercado Pago 504 timeout');

        try {
            $this->engine->adjustCancellationSettlement(
                'ovf_mp_fail_1',
                CancellationSettlementAdjustmentRequest::fullRefund(
                    reason: 'Attempt live refund during gateway outage',
                    actor: ActorContext::admin(1, '127.0.0.1', 'PHPUnit'),
                    dispatchGatewayRefund: true,
                    sendCancellationEmail: true
                )
            );
            $this->fail('Expected GatewayRefundException when gateway fails');
        } catch (GatewayRefundException $e) {
            $this->assertStringContainsString('Mercado Pago 504 timeout', $e->getMessage());
        }

        // Database state, refund ledger, audit log, and event publisher MUST remain untouched
        $persisted = $this->persistenceAdapter->getReservation('ovf_mp_fail_1');
        $this->assertNotNull($persisted);
        $this->assertSame('approved', $persisted->paymentStatus);
        $this->assertSame(0.0, $persisted->refundedAmount);
        $this->assertSame('[Cancelled 2026-06-01 09:00] Initial cancel', $persisted->notes);
        $this->assertEmpty($this->persistenceAdapter->getRefunds());
        $this->assertEmpty($this->auditAdapter->getRecords());
        $this->assertEmpty($this->eventPublisherAdapter->getSettlementAdjustedEvents());
    }

    public function testAdjustCancellationSettlementLedgerOnlyOnMercadoPagoMakesZeroGatewayCallsAndAllowsVoidWhenFloorZero(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(68, 3);
        $mpCancelled = Reservation::create(
            reservationUid: 'ovf_mp_ledger_1',
            propertyId: '1606',
            guestName: 'Ledger Only Guest',
            guestEmail: 'ledger@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED,
            mercadopagoPaymentId: 'pay_mp_ledger_1',
            paymentStatus: 'approved',
            source: 'web',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($mpCancelled);

        // 1. Ledger-only partial refund (refunded directly in MP web dashboard)
        $step1 = $this->engine->adjustCancellationSettlement(
            'ovf_mp_ledger_1',
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Refunded directly in Mercado Pago dashboard',
                targetRefundedAmountCop: 300000.0,
                dispatchGatewayRefund: false
            )
        );
        $this->assertNull($step1->refundReceipt);
        $this->assertSame(300000.0, $step1->newRefundedAmountCop);
        $this->assertEmpty($this->paymentGateway->getRefundCalls());

        $refunds = $this->persistenceAdapter->getRefunds();
        $this->assertCount(1, $refunds);
        $this->assertSame('admin_adjustment', $refunds[0]['source']);
        $this->assertNull($refunds[0]['mercadopago_refund_id']);
        $this->assertSame('pay_mp_ledger_1', $refunds[0]['mercadopago_payment_id']);
        $this->assertSame(0.0, $this->persistenceAdapter->getVerifiedGatewayRefundedAmount('ovf_mp_ledger_1'));

        // 2. Reject live gateway dispatch when decreasing refund (300,000 -> 100,000)
        try {
            $this->engine->adjustCancellationSettlement(
                'ovf_mp_ledger_1',
                CancellationSettlementAdjustmentRequest::partialRefund(
                    reason: 'Cannot live refund downward',
                    targetRefundedAmountCop: 100000.0,
                    dispatchGatewayRefund: true
                )
            );
            $this->fail('Expected ReservationValidationException for live dispatch with negative delta');
        } catch (ReservationValidationException $e) {
            $this->assertSame('GATEWAY_REFUND_REQUIRES_POSITIVE_DELTA', $e->getErrorCode());
        }

        // 3. Void allowed because verified gateway floor is $0
        $step2 = $this->engine->adjustCancellationSettlement(
            'ovf_mp_ledger_1',
            CancellationSettlementAdjustmentRequest::void('Payment chargebacked / unsettled')
        );
        $this->assertSame('voided', $step2->reservation->paymentStatus);
        $this->assertSame(0.0, $step2->newRefundedAmountCop);
        $this->assertSame(-300000.0, $step2->refundDeltaCop);
        $this->assertEmpty($this->paymentGateway->getRefundCalls());
    }

    public function testAdjustCancellationSettlementOptInCancellationNoticeAndSuppressionRules(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(70, 3);

        // 1. Eligible stay with real email: unchecked by default -> NO event; opted in -> 1 event
        $eligible = Reservation::create(
            reservationUid: 'ovf_notice_eligible',
            propertyId: '1606',
            guestName: 'Maria Real',
            guestEmail: 'maria.real@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'approved',
            source: 'web',
            lang: 'es',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($eligible);

        $noOptIn = $this->engine->adjustCancellationSettlement(
            'ovf_notice_eligible',
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Internal adjustment without email',
                targetRefundedAmountCop: 250000.0,
                sendCancellationEmail: false
            )
        );
        $this->assertFalse($noOptIn->emailSent);
        $noOptInEvents = $this->eventPublisherAdapter->getSettlementAdjustedEvents();
        $this->assertCount(1, $noOptInEvents);
        $this->assertFalse($noOptInEvents[0]->adjustmentResult->emailSent);
        $this->assertSame('Internal adjustment without email', $noOptInEvents[0]->reason);
        $this->eventPublisherAdapter->clear();

        $optedIn = $this->engine->adjustCancellationSettlement(
            'ovf_notice_eligible',
            CancellationSettlementAdjustmentRequest::fullRefund(
                reason: 'Full goodwill refund with guest notice',
                actor: ActorContext::admin(1, '127.0.0.1', 'PHPUnit'),
                sendCancellationEmail: true
            )
        );
        $this->assertTrue($optedIn->emailSent);
        $events = $this->eventPublisherAdapter->getSettlementAdjustedEvents();
        $this->assertCount(1, $events);
        $this->assertSame('ovf_notice_eligible', $events[0]->reservation->reservationUid);
        $this->assertTrue($events[0]->adjustmentResult->emailSent);
        $this->assertSame('Full goodwill refund with guest notice', $events[0]->reason);
        $this->assertSame(1000000.0, $events[0]->adjustmentResult->newRefundedAmountCop);
        $this->assertSame(0.0, $events[0]->adjustmentResult->newPolicyRetentionCop);
        $this->eventPublisherAdapter->clear();

        // 2. Void mode suppresses guest email even when sendCancellationEmail = true
        $voidSuppressed = $this->engine->adjustCancellationSettlement(
            'ovf_notice_eligible',
            new CancellationSettlementAdjustmentRequest(
                targetMode: CancellationSettlementMode::VOID,
                reason: 'Voiding suppresses notice',
                sendCancellationEmail: true
            )
        );
        $this->assertFalse($voidSuppressed->emailSent);
        $voidEvents = $this->eventPublisherAdapter->getSettlementAdjustedEvents();
        $this->assertCount(1, $voidEvents);
        $this->assertFalse($voidEvents[0]->adjustmentResult->emailSent);
        $this->eventPublisherAdapter->clear();

        // 3. PII-redacted stay suppresses guest email even when sendCancellationEmail = true
        $redacted = Reservation::create(
            reservationUid: 'ovf_notice_redacted',
            propertyId: '1606',
            guestName: 'Redacted Guest',
            guestEmail: 'redacted@oceanviewflats.local',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 800000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'approved',
            source: 'cash',
            refundedAmount: 0.0,
            piiRedactedAt: new DateTimeImmutable('2026-01-15 12:00:00', $this->tz)
        );
        $this->persistenceAdapter->save($redacted);

        $redactedResult = $this->engine->adjustCancellationSettlement(
            'ovf_notice_redacted',
            CancellationSettlementAdjustmentRequest::fullRefund(
                reason: 'Redacted stay refund',
                sendCancellationEmail: true
            )
        );
        $this->assertFalse($redactedResult->emailSent);
        $redactedEvents = $this->eventPublisherAdapter->getSettlementAdjustedEvents();
        $this->assertCount(1, $redactedEvents);
        $this->assertFalse($redactedEvents[0]->adjustmentResult->emailSent);
        $this->eventPublisherAdapter->clear();

        // 4. Placeholder / external email addresses suppress guest email even when sendCancellationEmail = true
        foreach ([
            'res-abnb-ph1' => 'airbnb-123@guest.oceanviewflats.com',
            'res-abnb-ph2' => 'masked-guest@guest.airbnb.com',
            'res-man-ph3' => 'guest@example.com',
        ] as $uid => $placeholderEmail) {
            $this->persistenceAdapter->save(Reservation::create(
                reservationUid: $uid,
                propertyId: '1707',
                guestName: 'Placeholder Guest',
                guestEmail: $placeholderEmail,
                guestPhone: '',
                checkIn: $checkIn,
                checkOut: $checkOut,
                totalPrice: 900000.0,
                status: ReservationStatus::CANCELLED,
                paymentStatus: 'approved',
                source: 'airbnb',
                refundedAmount: 0.0
            ));

            $res = $this->engine->adjustCancellationSettlement(
                $uid,
                CancellationSettlementAdjustmentRequest::fullRefund(
                    reason: 'Placeholder email suppression test',
                    sendCancellationEmail: true
                )
            );
            $this->assertFalse($res->emailSent, 'Expected email suppression for ' . $placeholderEmail);
        }
        $placeholderEvents = $this->eventPublisherAdapter->getSettlementAdjustedEvents();
        $this->assertCount(3, $placeholderEvents);
        foreach ($placeholderEvents as $placeholderEvent) {
            $this->assertFalse($placeholderEvent->adjustmentResult->emailSent);
        }
    }

    public function testAdjustCancellationSettlementDispatchesGatewayRefundStrictlyBeforeDbTransaction(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(75, 3);
        $mpCancelled = Reservation::create(
            reservationUid: 'ovf_mp_ordering_1',
            propertyId: '1606',
            guestName: 'Ordering Invariant Guest',
            guestEmail: 'ordering@example.com',
            guestPhone: '+573001112233',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1200000.0,
            status: ReservationStatus::CANCELLED,
            mercadopagoPaymentId: 'pay_mp_ordering_1',
            paymentStatus: 'approved',
            source: 'web',
            refundedAmount: 0.0
        );
        $this->persistenceAdapter->save($mpCancelled);

        /** @var list<string> $callOrder */
        $callOrder = [];
        $recordCall = static function (string $event) use (&$callOrder): void {
            $callOrder[] = $event;
        };

        $persistenceSpy = new class($this->persistenceAdapter, $recordCall) implements ReservationPersistencePort {
            /**
             * @param \Closure(string): void $recordCall
             */
            public function __construct(
                private readonly ReservationPersistencePort $inner,
                private readonly \Closure $recordCall
            ) {
            }

            public function getReservation(string $reservationUid): ?Reservation
            {
                return $this->inner->getReservation($reservationUid);
            }

            public function findByPaymentId(string $paymentId): ?Reservation
            {
                return $this->inner->findByPaymentId($paymentId);
            }

            public function save(Reservation $reservation): Reservation
            {
                return $this->inner->save($reservation);
            }

            public function holdAtomic(Reservation $reservation, ?DateTimeImmutable $now = null): Reservation
            {
                return $this->inner->holdAtomic($reservation, $now);
            }

            public function recordRefund(array $data): void
            {
                $this->inner->recordRefund($data);
            }

            public function hasRefund(string $reservationUid, ?string $mercadopagoRefundId = null, ?string $source = null): bool
            {
                return $this->inner->hasRefund($reservationUid, $mercadopagoRefundId, $source);
            }

            public function getVerifiedGatewayRefundedAmount(string $reservationUid): float
            {
                return $this->inner->getVerifiedGatewayRefundedAmount($reservationUid);
            }

            public function findPaymentIdByIdempotencyKey(string $key): ?string
            {
                return $this->inner->findPaymentIdByIdempotencyKey($key);
            }

            public function recordIdempotencyKey(string $key, string $paymentId): void
            {
                $this->inner->recordIdempotencyKey($key, $paymentId);
            }

            public function executeInTransaction(callable $operation): mixed
            {
                ($this->recordCall)('db:transactionStart');
                try {
                    return $this->inner->executeInTransaction($operation);
                } finally {
                    ($this->recordCall)('db:transactionEnd');
                }
            }
        };

        $gatewaySpy = new class($this->paymentGateway, $recordCall) implements PaymentGatewayInterface {
            /**
             * @param \Closure(string): void $recordCall
             */
            public function __construct(
                private readonly PaymentGatewayInterface $inner,
                private readonly \Closure $recordCall
            ) {
            }

            public function createPayment(PaymentIntent $intent): PaymentGatewayResult
            {
                return $this->inner->createPayment($intent);
            }

            public function getPayment(string $paymentId): PaymentDetails
            {
                return $this->inner->getPayment($paymentId);
            }

            public function issueRefund(string $paymentId, float $amountCop, string $idempotencyKey): RefundReceipt
            {
                ($this->recordCall)('gateway:issueRefund');
                return $this->inner->issueRefund($paymentId, $amountCop, $idempotencyKey);
            }
        };

        $engineWithSpies = new ReservationLifecycleEngine(
            persistencePort: $persistenceSpy,
            paymentGateway: $gatewaySpy,
            eventPublisherPort: $this->eventPublisherAdapter,
            auditPort: $this->auditAdapter,
            ledger: $this->ledger,
            quoteEngine: $this->quoteEngine
        );

        $result = $engineWithSpies->adjustCancellationSettlement(
            'ovf_mp_ordering_1',
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Verify ADR 0011 pre-transaction gateway call ordering',
                targetRefundedAmountCop: 500000.0,
                actor: ActorContext::admin(1, '127.0.0.1', 'PHPUnit'),
                dispatchGatewayRefund: true
            )
        );

        $this->assertSame(500000.0, $result->refundDeltaCop);
        $this->assertSame(['gateway:issueRefund', 'db:transactionStart', 'db:transactionEnd'], $callOrder);
    }

    public function testPreviewCancellationSettlementAdjustmentComputesEligibilityFloorBoundsAndDeliverability(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(80, 3);

        // 1. Fully verified-gateway-refunded stay locks all adjustment modes and disables partial refund
        $fullyRefunded = Reservation::create(
            reservationUid: 'ovf_prev_full_mp',
            propertyId: '1606',
            guestName: 'Fully Refunded Guest',
            guestEmail: 'full@example.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 1000000.0,
            status: ReservationStatus::CANCELLED,
            mercadopagoPaymentId: 'pay_full_mp',
            paymentStatus: 'refunded',
            source: 'web',
            refundedAmount: 1000000.0
        );
        $this->persistenceAdapter->save($fullyRefunded);
        $this->persistenceAdapter->recordRefund([
            'reservation_uid' => 'ovf_prev_full_mp',
            'mercadopago_refund_id' => 'mp_ref_full_1000',
            'mercadopago_payment_id' => 'pay_full_mp',
            'amount' => 1000000.0,
            'status' => 'approved',
            'source' => 'admin_pms',
        ]);

        $fullPreview = $this->engine->previewCancellationSettlementAdjustment('ovf_prev_full_mp');
        $this->assertTrue($fullPreview->eligible);
        $this->assertTrue($fullPreview->isSettled);
        $this->assertSame(0.0, $fullPreview->currentPolicyRetentionCop);
        $this->assertSame(1000000.0, $fullPreview->verifiedGatewayRefundedCop);
        $this->assertFalse($fullPreview->canPartialRefund);
        $this->assertTrue($fullPreview->isFullyGatewayRefunded);
        $this->assertTrue($fullPreview->allModesBlockedByGatewayFloor);
        $this->assertTrue($fullPreview->emailNotificationAllowed);

        // 2. Non-cancelled owner stay reports ineligible with reason
        $ownerCancelled = Reservation::create(
            reservationUid: 'ovf_prev_owner',
            propertyId: '1707',
            guestName: 'Owner',
            guestEmail: 'owner@oceanviewflats.com',
            guestPhone: '',
            checkIn: $checkIn,
            checkOut: $checkOut,
            totalPrice: 0.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'approved',
            source: 'owner_stay'
        );
        $this->persistenceAdapter->save($ownerCancelled);

        $ownerPreview = $this->engine->previewCancellationSettlementAdjustment('ovf_prev_owner');
        $this->assertFalse($ownerPreview->eligible);
        $this->assertNotNull($ownerPreview->ineligibleReason);
        $this->assertStringContainsString('owner stays', $ownerPreview->ineligibleReason);

        // 3. Unknown UID throws ReservationNotFoundException
        $this->expectException(ReservationNotFoundException::class);
        $this->engine->previewCancellationSettlementAdjustment('ovf_does_not_exist');
    }

    // =========================================================================
    // Privileged Payment & Security Anomaly Alerts (Ticket #419 / ADR 0017)
    // =========================================================================

    /**
     * @return array{engine: ReservationLifecycleEngine, emailSender: InMemoryEmailSender, pdo: \PDO}
     */
    private function createAlertWiredEngine(DateTimeImmutable $now, ?\PDO $existingPdo = null, ?InMemoryEmailSender $existingSender = null): array
    {
        $pdo = $existingPdo ?? AdminDatabaseTestHelper::createDatabase();
        if ($existingPdo === null) {
            $pdo->exec("
                INSERT INTO admin_users (id, email, password_hash, name, role, is_active) VALUES
                    (1, 'super@oceanviewflats.com', 'hash', 'Sofia Super', 'superadmin', 1),
                    (2, 'admin@oceanviewflats.com', 'hash', 'Andres Admin', 'admin', 1),
                    (3, 'manager@oceanviewflats.com', 'hash', 'Mateo Manager', 'manager', 1),
                    (4, 'viewer@oceanviewflats.com', 'hash', 'Valeria Viewer', 'viewer', 1);
            ");
        }

        $emailSender = $existingSender ?? new InMemoryEmailSender();
        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $pdo,
            emailSender: $emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $engine = new ReservationLifecycleEngine(
            persistencePort: $this->persistenceAdapter,
            paymentGateway: $this->paymentGateway,
            eventPublisherPort: $this->eventPublisherAdapter,
            auditPort: $this->auditAdapter,
            ledger: $this->ledger,
            quoteEngine: $this->quoteEngine,
            notificationService: $dispatcher,
            now: $now
        );

        return ['engine' => $engine, 'emailSender' => $emailSender, 'pdo' => $pdo];
    }

    public function testResurrectionDefenseRecordsAuditLogAndEmitsDeduplicatedPrivilegedAlertForCancelledAndConcluded(): void
    {
        $now = new DateTimeImmutable('2026-10-15 10:00:00', $this->tz);
        $wired = $this->createAlertWiredEngine($now);
        $engine = $wired['engine'];
        $emailSender = $wired['emailSender'];

        [$futureIn, $futureOut] = RelativeStayDates::future(30, 4);
        $cancelled = Reservation::create(
            reservationUid: 'ovf_resurrect_cancel_419',
            propertyId: '1606',
            guestName: 'Cancelled Target',
            guestEmail: 'cancel.raw@example.com',
            guestPhone: '+573001119999',
            checkIn: $futureIn,
            checkOut: $futureOut,
            totalPrice: 1200000.0,
            status: ReservationStatus::CANCELLED,
            doorCode: '077889#'
        );
        $this->persistenceAdapter->save($cancelled);

        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_late_cancel_419',
            'status' => 'approved',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_resurrect_cancel_419',
            'transaction_amount' => 1200000.0,
            'payment_method_id' => 'visa',
        ]);

        // 1. First late approved webhook on cancelled stay -> audit log + privileged alert only
        $res1 = $engine->reconcileWebhookPayment('pay_late_cancel_419');
        $this->assertTrue($res1->success);
        $this->assertSame('ignored_cancelled_terminal', $res1->status);

        $auditActions = array_values(array_filter(
            $this->auditAdapter->getRecords(),
            static fn (array $r): bool => $r['action'] === 'resurrection_defense_blocked'
                && $r['entityId'] === 'ovf_resurrect_cancel_419'
        ));
        $this->assertCount(1, $auditActions);
        $this->assertSame('reservation', $auditActions[0]['entityType']);
        $this->assertSame('pay_late_cancel_419', $auditActions[0]['payloadAfter']['payment_id'] ?? null);

        $messages = $emailSender->getSentMessages();
        $this->assertCount(2, $messages);
        $recipients = array_column($messages, 'to');
        sort($recipients);
        $this->assertSame(['admin@oceanviewflats.com', 'super@oceanviewflats.com'], $recipients);

        $body = $messages[0]['htmlBody'];
        $this->assertStringContainsString('c****@example.com', $body);
        $this->assertStringContainsString('****9999', $body);
        $this->assertStringNotContainsString('cancel.raw@example.com', $body);
        $this->assertStringNotContainsString('+573001119999', $body);
        $this->assertStringNotContainsString('077889#', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_resurrect_cancel_419', $body);

        // 2. Replay of identical payment ID -> deduplicated (no additional emails)
        $resReplay = $engine->reconcileWebhookPayment('pay_late_cancel_419');
        $this->assertSame('ignored_cancelled_terminal', $resReplay->status);
        $this->assertCount(2, $emailSender->getSentMessages());

        // 3. Concluded reservation also triggers Resurrection Defense audit log & privileged alert
        [$pastIn, $pastOut] = RelativeStayDates::past(25, 3);
        $concluded = Reservation::create(
            reservationUid: 'ovf_resurrect_concluded_419',
            propertyId: '1707',
            guestName: 'Concluded Target',
            guestEmail: 'concluded.raw@example.com',
            guestPhone: '+573109998888',
            checkIn: $pastIn,
            checkOut: $pastOut,
            totalPrice: 950000.0,
            status: ReservationStatus::CONFIRMED,
            doorCode: '066554#'
        );
        $this->persistenceAdapter->save($concluded);

        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_late_concluded_419',
            'status' => 'approved',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_resurrect_concluded_419',
            'transaction_amount' => 950000.0,
            'payment_method_id' => 'pse',
        ]);

        $resConcluded = $engine->reconcileWebhookPayment('pay_late_concluded_419');
        $this->assertSame('ignored_cancelled_terminal', $resConcluded->status);

        $concludedAudits = array_values(array_filter(
            $this->auditAdapter->getRecords(),
            static fn (array $r): bool => $r['action'] === 'resurrection_defense_blocked'
                && $r['entityId'] === 'ovf_resurrect_concluded_419'
        ));
        $this->assertCount(1, $concludedAudits);
        $this->assertCount(4, $emailSender->getSentMessages());
    }

    public function testExternalPartialAndPostStayRefundsEmitDeduplicatedPrivilegedAlerts(): void
    {
        $now = new DateTimeImmutable('2026-10-15 11:00:00', $this->tz);
        $wired = $this->createAlertWiredEngine($now);
        $engine = $wired['engine'];
        $emailSender = $wired['emailSender'];

        // 1. External partial refund on active stay
        [$futureIn, $futureOut] = RelativeStayDates::future(35, 4);
        $confirmed = Reservation::create(
            reservationUid: 'ovf_ext_part_419',
            propertyId: '1606',
            guestName: 'Partial Refund Guest',
            guestEmail: 'partial.raw@example.com',
            guestPhone: '+573112223344',
            checkIn: $futureIn,
            checkOut: $futureOut,
            totalPrice: 1600000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'visa',
            mercadopagoPaymentId: 'pay_ext_part_419',
            paymentStatus: 'approved',
            doorCode: '033445#'
        );
        $this->persistenceAdapter->save($confirmed);

        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_ext_part_419',
            'status' => 'partially_refunded',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_ext_part_419',
            'transaction_amount' => 1600000.0,
            'transaction_amount_refunded' => 400000.0,
            'refunds' => [
                ['id' => 'mp_ref_p1', 'payment_id' => 'pay_ext_part_419', 'amount' => 400000.0, 'status' => 'approved'],
            ],
        ]);

        $r1 = $engine->reconcileWebhookPayment('pay_ext_part_419');
        $this->assertTrue($r1->success);
        $this->assertSame('partial_refund_synced', $r1->status);
        $this->assertCount(2, $emailSender->getSentMessages());

        $recipients = array_column($emailSender->getSentMessages(), 'to');
        sort($recipients);
        $this->assertSame(['admin@oceanviewflats.com', 'super@oceanviewflats.com'], $recipients);

        $partBody = $emailSender->getSentMessages()[0]['htmlBody'];
        $this->assertStringContainsString('$ 1.600.000 COP', $partBody);
        $this->assertStringContainsString('$ 400.000 COP', $partBody);
        $this->assertStringContainsString('$ 1.200.000 COP', $partBody);
        $this->assertStringContainsString('p****@example.com', $partBody);
        $this->assertStringNotContainsString('partial.raw@example.com', $partBody);
        $this->assertStringNotContainsString('033445#', $partBody);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_ext_part_419', $partBody);

        // Replay same refunded amount -> deduplicated
        $engine->reconcileWebhookPayment('pay_ext_part_419');
        $this->assertCount(2, $emailSender->getSentMessages());

        // 2. External post-stay full refund on concluded stay
        [$pastIn, $pastOut] = RelativeStayDates::past(20, 4);
        $concluded = Reservation::create(
            reservationUid: 'ovf_ext_post_419',
            propertyId: '1707',
            guestName: 'Post Stay Guest',
            guestEmail: 'poststay.raw@example.com',
            guestPhone: '+573156667788',
            checkIn: $pastIn,
            checkOut: $pastOut,
            totalPrice: 1100000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'pse',
            mercadopagoPaymentId: 'pay_ext_post_419',
            paymentStatus: 'approved'
        );
        $this->persistenceAdapter->save($concluded);

        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_ext_post_419',
            'status' => 'refunded',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_ext_post_419',
            'transaction_amount' => 1100000.0,
            'transaction_amount_refunded' => 1100000.0,
            'refunds' => [
                ['id' => 'mp_ref_ps1', 'payment_id' => 'pay_ext_post_419', 'amount' => 1100000.0, 'status' => 'approved'],
            ],
        ]);

        $rPost = $engine->reconcileWebhookPayment('pay_ext_post_419');
        $this->assertTrue($rPost->success);
        $this->assertCount(4, $emailSender->getSentMessages());
        $this->assertStringContainsString('External Post-Stay Refund', $emailSender->getSentMessages()[2]['subject']);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_ext_post_419', $emailSender->getSentMessages()[2]['htmlBody']);

        // Replay post-stay refund with same amount -> deduplicated
        $engine->reconcileWebhookPayment('pay_ext_post_419');
        $this->assertCount(4, $emailSender->getSentMessages());
    }

    public function testWebhookCurrencyMismatchAndUnderpaymentThrottlePerAnomalyTypePerHourWithIncidentCount(): void
    {
        $t0 = new DateTimeImmutable('2026-10-15 12:15:00', $this->tz);
        $wired = $this->createAlertWiredEngine($t0);
        $engine = $wired['engine'];
        $emailSender = $wired['emailSender'];
        $pdo = $wired['pdo'];

        [$futureIn, $futureOut] = RelativeStayDates::future(40, 3);
        $pending = Reservation::create(
            reservationUid: 'ovf_sec_419',
            propertyId: '1707',
            guestName: 'Integrity Guest',
            guestEmail: 'integrity@example.com',
            guestPhone: '+573001112233',
            checkIn: $futureIn,
            checkOut: $futureOut,
            totalPrice: 1450000.0,
            status: ReservationStatus::PENDING_PAYMENT
        );
        $this->persistenceAdapter->save($pending);

        // 1. First currency mismatch -> sends 1 alert to superadmin + admin (2 emails)
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_curr_1',
            'status' => 'approved',
            'currency_id' => 'USD',
            'external_reference' => 'ovf_sec_419',
            'transaction_amount' => 1450000.0,
        ]);
        $rCurr1 = $engine->reconcileWebhookPayment('pay_curr_1');
        $this->assertSame(422, $rCurr1->httpStatusCode);
        $this->assertCount(2, $emailSender->getSentMessages());
        $this->assertStringContainsString('Currency Mismatch', $emailSender->getSentMessages()[0]['subject']);
        $this->assertStringContainsString('(1 incident)', $emailSender->getSentMessages()[0]['subject']);

        // 2. Second & third currency mismatches in same hour -> throttled (0 new emails)
        $engine->reconcileWebhookPayment('pay_curr_1');
        $engine->reconcileWebhookPayment('pay_curr_1');
        $this->assertCount(2, $emailSender->getSentMessages());

        // 3. Underpayment in the SAME hour -> separate anomaly type, sends immediately!
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_under_1',
            'status' => 'approved',
            'currency_id' => 'COP',
            'external_reference' => 'ovf_sec_419',
            'transaction_amount' => 450000.0,
        ]);
        $rUnder1 = $engine->reconcileWebhookPayment('pay_under_1');
        $this->assertSame(422, $rUnder1->httpStatusCode);
        $this->assertCount(4, $emailSender->getSentMessages());
        $this->assertStringContainsString('Underpayment Rejected', $emailSender->getSentMessages()[2]['subject']);

        // 4. Next rolling hour (+61 min) currency mismatch -> sends alert summarizing 3 incidents (2 throttled + 1 new)
        $wiredNextHour = $this->createAlertWiredEngine($t0->modify('+61 minutes'), $pdo, $emailSender);
        $this->paymentGateway->stagePaymentArray([
            'id' => 'pay_curr_next_hr',
            'status' => 'approved',
            'currency_id' => 'EUR',
            'external_reference' => 'ovf_sec_419',
            'transaction_amount' => 1450000.0,
        ]);
        $rCurrNext = $wiredNextHour['engine']->reconcileWebhookPayment('pay_curr_next_hr');
        $this->assertSame(422, $rCurrNext->httpStatusCode);
        $this->assertCount(6, $emailSender->getSentMessages());
        $this->assertStringContainsString('(3 incidents)', $emailSender->getSentMessages()[4]['subject']);
        $this->assertStringContainsString('3 incident(s)', $emailSender->getSentMessages()[4]['htmlBody']);
    }
}
