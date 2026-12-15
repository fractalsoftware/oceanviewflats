<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Infrastructure\Reservation;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillment;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillmentInterface;
use OceanViewFlats\Domain\Fulfillment\CancellationEmailRenderer;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\FulfillmentResult;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Payment\PaymentGatewayResult;
use OceanViewFlats\Domain\Quote\QuoteEngine;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\CancellationResult;
use OceanViewFlats\Domain\Reservation\CancellationSettlementAdjustmentResult;
use OceanViewFlats\Domain\Reservation\Event\CancellationSettlementAdjustedEvent;
use OceanViewFlats\Domain\Reservation\Event\DirectHoldCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\PendingPaymentCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationCancelledEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationConfirmedEvent;
use OceanViewFlats\Domain\Reservation\Port\AuditPort;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use OceanViewFlats\Infrastructure\Reservation\TransactionalLifecycleEventPublisherAdapter;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TransactionalLifecycleEventPublisherAdapterTest extends TestCase
{
    private function createReservation(
        bool $registryCompleted = false,
        ?string $doorCode = '1234#*',
        ?string $paymentId = 'pay_mp_123',
        ?string $paymentStatus = 'approved'
    ): Reservation {
        return new Reservation(
            reservationUid: 'ovf_adapter_123',
            propertyId: '1707',
            guestName: 'Jane Doe',
            guestEmail: 'jane@example.com',
            guestPhone: '+57 300 123 4567',
            checkIn: '2026-11-10',
            checkOut: '2026-11-15',
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: 'card',
            mercadopagoPaymentId: $paymentId,
            paymentStatus: $paymentStatus,
            lang: 'en',
            createdAt: new DateTimeImmutable('2026-10-01 10:00:00'),
            registryCompleted: $registryCompleted,
            doorCode: $doorCode
        );
    }

    public function testPublishConfirmedMasksDoorCodeWhenRegistryCompletedIsFalse(): void
    {
        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $bookingFulfillment->expects($this->once())
            ->method('fulfillConfirmation')
            ->with(
                $this->callback(function (Reservation $res): bool {
                    return $res->doorCode === null && $res->registryCompleted === false;
                }),
                $this->anything()
            )
            ->willReturn(new FulfillmentResult(true, true));

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment
        );

        $reservation = $this->createReservation(registryCompleted: false, doorCode: '9876#*');
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system()
        );

        $adapter->publishConfirmed($event);
    }

    public function testPublishConfirmedPreservesDoorCodeWhenRegistryCompletedIsTrue(): void
    {
        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $bookingFulfillment->expects($this->once())
            ->method('fulfillConfirmation')
            ->with(
                $this->callback(function (Reservation $res): bool {
                    return $res->doorCode === '9876#*' && $res->registryCompleted === true;
                }),
                $this->anything()
            )
            ->willReturn(new FulfillmentResult(true, true));

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment
        );

        $reservation = $this->createReservation(registryCompleted: true, doorCode: '9876#*');
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system()
        );

        $adapter->publishConfirmed($event);
    }

    public function testPublishConfirmedForwardsPaymentMetadataInExtra(): void
    {
        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $bookingFulfillment->expects($this->once())
            ->method('fulfillConfirmation')
            ->with(
                $this->isInstanceOf(Reservation::class),
                $this->identicalTo([
                    'payment_id' => 'pay_custom_789',
                    'payment_status' => 'approved',
                ])
            )
            ->willReturn(new FulfillmentResult(true, true));

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment
        );

        $reservation = $this->createReservation(
            paymentId: 'pay_custom_789',
            paymentStatus: 'approved'
        );
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system()
        );

        $adapter->publishConfirmed($event);
    }

    public function testPublishConfirmedFiltersNullPaymentMetadataInExtra(): void
    {
        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $bookingFulfillment->expects($this->once())
            ->method('fulfillConfirmation')
            ->with(
                $this->isInstanceOf(Reservation::class),
                $this->identicalTo([])
            )
            ->willReturn(new FulfillmentResult(true, true));

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment
        );

        $reservation = $this->createReservation(
            paymentId: null,
            paymentStatus: null
        );
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system()
        );

        $adapter->publishConfirmed($event);
    }

    public function testPublishConfirmedSkipsFulfillmentWhenSendConfirmationEmailIsFalse(): void
    {
        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);

        $bookingFulfillment->expects($this->never())->method('fulfillConfirmation');

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment
        );

        $reservation = $this->createReservation();
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system(),
            sendConfirmationEmail: false
        );

        $adapter->publishConfirmed($event);
    }

    public function testPublishConfirmedCatchesAndSuppressesBookingFulfillmentException(): void
    {
        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $bookingFulfillment->expects($this->once())
            ->method('fulfillConfirmation')
            ->willThrowException(new RuntimeException('Downstream API connection timeout'));

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment
        );

        $reservation = $this->createReservation();
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system()
        );

        // Should not throw and exception should be suppressed
        $adapter->publishConfirmed($event);
    }

    public function testPublishConfirmedNoOpsWhenNoFulfillmentServicesInjected(): void
    {
        $this->expectNotToPerformAssertions();

        $adapter = new TransactionalLifecycleEventPublisherAdapter();

        $reservation = $this->createReservation();
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system()
        );

        $adapter->publishConfirmed($event);
    }

    public function testPublishConfirmedRecordsAuditEntryWhenFulfillmentFailsAndAuditPortPresent(): void
    {
        $reservation = $this->createReservation();
        $actorContext = ActorContext::system();
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: $actorContext
        );

        $failedResult = new FulfillmentResult(
            isGuestEmailSent: false,
            isHostEmailSent: true,
            errors: ['SMTP timeout error']
        );

        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $bookingFulfillment->expects($this->once())
            ->method('fulfillConfirmation')
            ->willReturn($failedResult);

        $auditPort = $this->createMock(AuditPort::class);
        $auditPort->expects($this->once())
            ->method('record')
            ->with(
                'booking_fulfillment_failed',
                'reservation',
                $reservation->reservationUid,
                null,
                [
                    'errors' => ['SMTP timeout error'],
                    'guest_email_sent' => false,
                    'host_email_sent' => true,
                ],
                $actorContext
            );

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment,
            auditPort: $auditPort
        );

        $adapter->publishConfirmed($event);
    }

    public function testPublishHoldCreatedDispatchesHostAndGuestReceipts(): void
    {
        $emailSender = new InMemoryEmailSender();
        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            emailSender: $emailSender,
            hostNotificationEmail: 'host@oceanviewflats.com'
        );

        $reservation = $this->createReservation();
        $quote = QuoteEngine::createDefault()->quote('1707', '2026-11-10', '2026-11-15');
        $adapter->publishHoldCreated(new DirectHoldCreatedEvent(
            reservation: $reservation,
            quote: $quote,
            actorContext: ActorContext::guest(),
            sendHoldEmail: true
        ));

        $sent = $emailSender->getSentMessages();
        $this->assertCount(2, $sent);
        $this->assertSame('host@oceanviewflats.com', $sent[0]['to']);
        $this->assertSame('jane@example.com', $sent[1]['to']);
        $this->assertStringContainsString('ovf_adapter_123', $sent[1]['htmlBody']);
    }

    public function testPublishPendingPaymentDispatchesVoucherInstructions(): void
    {
        $emailSender = new InMemoryEmailSender();
        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            emailSender: $emailSender,
            hostNotificationEmail: 'host@oceanviewflats.com'
        );

        $reservation = $this->createReservation();
        $quote = QuoteEngine::createDefault()->quote('1707', '2026-11-10', '2026-11-15');
        $gatewayResult = new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_efecty_777',
            status: 'pending',
            statusDetail: 'pending_waiting_payment',
            paymentMethodId: 'efecty',
            transactionAmount: $quote->totalCop(),
            externalResourceUrl: 'https://mercadopago.com/ticket/777',
            barcode: '1234567890',
            verificationCode: 'VRF-99'
        );

        $adapter->publishPendingPayment(new PendingPaymentCreatedEvent(
            reservation: $reservation,
            quote: $quote,
            gatewayResult: $gatewayResult,
            actorContext: ActorContext::guest()
        ));

        $sent = $emailSender->getSentMessages();
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('https://mercadopago.com/ticket/777', $sent[1]['htmlBody']);
        $this->assertStringContainsString('VRF-99', $sent[1]['htmlBody']);
    }

    private function createNotificationDatabase(): PDO
    {
        $pdo = StrictMysqlPdo::sqliteMemory();
        MigrationRunner::run($pdo, 'test_db');
        $pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Super Admin', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Primary Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Ops Manager', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Viewer User', 'viewer', 1);
        ");

        return $pdo;
    }

    public function testPublishConfirmedDispatchesDeduplicatedMaskedAlertOnGuestConfirmationFailure(): void
    {
        $pdo = $this->createNotificationDatabase();
        $fixedNow = new DateTimeImmutable('2026-10-25 13:15:00', new DateTimeZone('America/Bogota'));
        $deliveryRepo = new PdoAdminNotificationDeliveryRepository($pdo);

        // Recipient-selective failing EmailSenderInterface: fail ONLY the guest email, succeed for admin recipients
        $selectiveSender = new class implements EmailSenderInterface {
            /** @var list<array{to: string, subject: string, htmlBody: string}> */
            public array $sent = [];

            public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
            {
                if ($to === 'jane@example.com') {
                    return false;
                }
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'htmlBody' => $htmlBody];
                return true;
            }
        };

        $notificationService = AdminNotificationDispatcher::createDefault(
            pdo: $pdo,
            emailSender: $selectiveSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $fixedNow
        );
        $bookingFulfillment = BookingFulfillment::createDefault(
            hostEmail: 'fallback@oceanviewflats.com',
            emailSender: $selectiveSender,
            notificationService: $notificationService
        );

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            emailSender: $selectiveSender,
            bookingFulfillment: $bookingFulfillment,
            notificationService: $notificationService,
            now: $fixedNow
        );

        $reservation = $this->createReservation(registryCompleted: true, doorCode: '0654321#');
        $event = new ReservationConfirmedEvent(
            reservation: $reservation,
            actorContext: ActorContext::system()
        );

        $adapter->publishConfirmed($event);

        $alerts = array_values(array_filter(
            $selectiveSender->sent,
            static fn (array $m): bool => str_contains($m['subject'], 'Guest Email Delivery Failed')
        ));
        $this->assertCount(3, $alerts);
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            array_column($alerts, 'to')
        );

        foreach ($alerts as $alert) {
            $this->assertStringContainsString('Reservation Confirmation', $alert['subject']);
            $this->assertStringContainsString('booking_fulfillment_failed', $alert['htmlBody']);
            $this->assertStringContainsString('ovf_adapter_123', $alert['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_adapter_123', $alert['htmlBody']);

            // Strict ADR 0012 masking & zero smart-lock PIN exposure
            $this->assertStringContainsString('j****@example.com', $alert['htmlBody']);
            $this->assertStringContainsString('****4567', $alert['htmlBody']);
            $this->assertStringNotContainsString('jane@example.com', $alert['htmlBody']);
            $this->assertStringNotContainsString('300 123 4567', $alert['htmlBody']);
            $this->assertStringNotContainsString('0654321#', $alert['htmlBody']);
        }

        // Deduplication check: a second failure on the same date (COT) sends ZERO duplicate alerts
        $countBefore = count($selectiveSender->sent);
        $adapter->publishConfirmed($event);
        $this->assertCount($countBefore, $selectiveSender->sent);

        $alertRows = $deliveryRepo->listRecent(20, NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS->value);
        $this->assertCount(3, $alertRows);
        foreach ($alertRows as $row) {
            $this->assertSame('email_fulfillment_failed:ovf_adapter_123:confirmation:2026-10-25', $row->dedupeKey);
            $this->assertSame('booking_fulfillment_failed', $row->eventType);
            $this->assertSame(AdminNotificationDeliveryRepositoryInterface::STATUS_SENT, $row->status);
        }
    }

    public function testPublishConfirmedDoesNotAlertWhenOnlyHostEmailFailed(): void
    {
        $pdo = $this->createNotificationDatabase();
        $fixedNow = new DateTimeImmutable('2026-10-25 13:30:00', new DateTimeZone('America/Bogota'));
        $emailSender = new InMemoryEmailSender();
        $notificationService = AdminNotificationDispatcher::createDefault($pdo, $emailSender, 'fallback@oceanviewflats.com', $fixedNow);

        $bookingFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $bookingFulfillment->expects($this->once())
            ->method('fulfillConfirmation')
            ->willReturn(new FulfillmentResult(
                isGuestEmailSent: true,
                isHostEmailSent: false,
                errors: ['Failed to dispatch confirmation notification to host.']
            ));

        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            bookingFulfillment: $bookingFulfillment,
            notificationService: $notificationService,
            now: $fixedNow
        );

        $adapter->publishConfirmed(new ReservationConfirmedEvent(
            reservation: $this->createReservation(),
            actorContext: ActorContext::system()
        ));

        // Guardrail: failing host/admin delivery must NEVER trigger an immediate operational alert
        $this->assertSame(0, $emailSender->count());
    }

    public function testPublishCancelledAndSettlementAdjustedDispatchDeduplicatedAlertsOnGuestEmailFailure(): void
    {
        $pdo = $this->createNotificationDatabase();
        $fixedNow = new DateTimeImmutable('2026-10-25 16:00:00', new DateTimeZone('America/Bogota'));
        $deliveryRepo = new PdoAdminNotificationDeliveryRepository($pdo);

        // Recipient-selective failing double: fail ONLY guest email (throwing exception), succeed for admins
        $selectiveSender = new class implements EmailSenderInterface {
            /** @var list<array{to: string, subject: string, htmlBody: string}> */
            public array $sent = [];

            public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
            {
                if ($to === 'jane@example.com') {
                    throw new RuntimeException('SMTP 550 mailbox unavailable for jane@example.com');
                }
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'htmlBody' => $htmlBody];
                return true;
            }
        };

        $notificationService = AdminNotificationDispatcher::createDefault($pdo, $selectiveSender, 'fallback@oceanviewflats.com', $fixedNow);
        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            cancellationRenderer: new CancellationEmailRenderer(),
            emailSender: $selectiveSender,
            notificationService: $notificationService,
            now: $fixedNow
        );

        $reservation = $this->createReservation(registryCompleted: true, doorCode: '0443322#');

        // 1. Cancellation guest email fails -> alerts 3 subscribed admins
        $cancelEvent = new ReservationCancelledEvent(
            reservation: $reservation,
            actorContext: ActorContext::admin(1),
            cancellationResult: new CancellationResult(
                reservation: $reservation,
                refundAmountCop: 1500000.0,
                policyRetentionCop: 0.0,
                emailSent: true
            ),
            reason: 'Guest requested cancellation'
        );
        $adapter->publishCancelled($cancelEvent);

        $cancelAlerts = array_values(array_filter(
            $selectiveSender->sent,
            static fn (array $m): bool => str_contains($m['subject'], 'Cancellation Notice')
        ));
        $this->assertCount(3, $cancelAlerts);
        foreach ($cancelAlerts as $alert) {
            $this->assertStringContainsString('email_delivery_failed', $alert['htmlBody']);
            $this->assertStringContainsString('j****@example.com', $alert['htmlBody']);
            $this->assertStringContainsString('****4567', $alert['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_adapter_123', $alert['htmlBody']);
            $this->assertStringNotContainsString('jane@example.com', $alert['htmlBody']);
            $this->assertStringNotContainsString('0443322#', $alert['htmlBody']);
        }

        // Same-day replay deduplicates cleanly
        $countAfterFirst = count($selectiveSender->sent);
        $adapter->publishCancelled($cancelEvent);
        $this->assertCount($countAfterFirst, $selectiveSender->sent);

        // 2. Settlement adjustment stage uses its own stage dedupe key
        $adjustEvent = new CancellationSettlementAdjustedEvent(
            reservation: $reservation,
            actorContext: ActorContext::admin(1),
            adjustmentResult: new CancellationSettlementAdjustmentResult(
                reservation: $reservation,
                refundDeltaCop: 750000.0,
                newRefundedAmountCop: 1500000.0,
                newPolicyRetentionCop: 0.0,
                emailSent: true,
                auditLogId: 99
            ),
            reason: 'Full goodwill refund'
        );
        $adapter->publishCancellationSettlementAdjusted($adjustEvent);

        $adjustAlerts = array_values(array_filter(
            $selectiveSender->sent,
            static fn (array $m): bool => str_contains($m['subject'], 'Cancellation Settlement Notice')
        ));
        $this->assertCount(3, $adjustAlerts);

        $alertRows = $deliveryRepo->listRecent(20, NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS->value);
        $this->assertCount(6, $alertRows);
        $dedupeKeys = array_unique(array_map(static fn ($r): string => $r->dedupeKey, $alertRows));
        sort($dedupeKeys);
        $this->assertSame([
            'email_fulfillment_failed:ovf_adapter_123:cancellation:2026-10-25',
            'email_fulfillment_failed:ovf_adapter_123:cancellation_settlement_adjustment:2026-10-25',
        ], $dedupeKeys);
    }

    public function testFailingAdminAlertOnGuestCancellationFailureRecordsFailedLedgerWithoutRecursion(): void
    {
        $pdo = $this->createNotificationDatabase();
        $fixedNow = new DateTimeImmutable('2026-10-25 17:00:00', new DateTimeZone('America/Bogota'));
        $deliveryRepo = new PdoAdminNotificationDeliveryRepository($pdo);

        // Fail ALL sends (both guest cancellation mail AND admin alert mail)
        $allFailSender = new class implements EmailSenderInterface {
            /** @var list<array{to: string, subject: string}> */
            public array $attempts = [];

            public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
            {
                $this->attempts[] = ['to' => $to, 'subject' => $subject];
                return false;
            }
        };

        $notificationService = AdminNotificationDispatcher::createDefault($pdo, $allFailSender, 'fallback@oceanviewflats.com', $fixedNow);
        $adapter = new TransactionalLifecycleEventPublisherAdapter(
            cancellationRenderer: new CancellationEmailRenderer(),
            emailSender: $allFailSender,
            notificationService: $notificationService,
            now: $fixedNow
        );

        $reservation = $this->createReservation();
        $adapter->publishCancelled(new ReservationCancelledEvent(
            reservation: $reservation,
            actorContext: ActorContext::admin(1),
            cancellationResult: new CancellationResult(
                reservation: $reservation,
                refundAmountCop: 1500000.0,
                policyRetentionCop: 0.0,
                emailSent: true
            ),
            reason: 'Admin cancel'
        ));

        // 1 guest cancellation attempt + 3 immediate alert attempts + 3 host cancellation notice attempts = 7 total (ZERO recursion!)
        $this->assertCount(7, $allFailSender->attempts);

        $failedAlertRows = $deliveryRepo->listRecent(
            20,
            NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS->value,
            AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED
        );
        $this->assertCount(3, $failedAlertRows);
        foreach ($failedAlertRows as $row) {
            $this->assertSame('email_delivery_failed', $row->eventType);
            $this->assertSame('email_fulfillment_failed:ovf_adapter_123:cancellation:2026-10-25', $row->dedupeKey);
        }
    }
}
