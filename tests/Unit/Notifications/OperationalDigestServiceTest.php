<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipientResolver;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\OperationalDigestEmailRenderer;
use OceanViewFlats\Domain\Notifications\OperationalDigestService;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertType;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardHubViewData;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardQueryServiceInterface;
use OceanViewFlats\Domain\Reservation\Dashboard\DayDetailViewData;
use OceanViewFlats\Domain\Reservation\Dashboard\MovementType;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationalAlert;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationsEvent;
use OceanViewFlats\Domain\Reservation\MaintenanceBlock;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OperationalDigestServiceTest extends TestCase
{
    private PDO $pdo;
    private PdoAdminNotificationPreferenceRepository $preferenceRepo;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;
    private DateTimeZone $bogotaTz;

    protected function setUp(): void
    {
        $this->bogotaTz = new DateTimeZone('America/Bogota');
        $this->pdo = StrictMysqlPdo::sqliteMemory();
        MigrationRunner::run($this->pdo, 'memory_db');

        $this->preferenceRepo = new PdoAdminNotificationPreferenceRepository($this->pdo);
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);
        $this->seedAdminTeam();
    }

    public function testQuietDaySuppressesDeliveryWhenOnlyDaysPlus2ToPlus6HaveActivity(): void
    {
        $now = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        $hub = $this->createHubData(
            now: $now,
            scheduleByDate: [
                '2026-06-17' => [
                    $this->createEvent('2026-06-17', MovementType::CHECK_IN, '1707', 'res-day2', 'Future Guest'),
                ],
                '2026-06-20' => [
                    $this->createEvent('2026-06-20', MovementType::CHECK_OUT, '1606', 'res-day5', 'Later Guest'),
                ],
            ],
            maintenanceBlocks: [
                new MaintenanceBlock('1606', '2026-06-18', '2026-06-20', 'AC preventive service', 10),
            ]
        );

        $service = $this->createService($hub, $sender, $now);
        $result = $service->dispatch(now: $now);

        $this->assertSame(0, $result->sentCount);
        $this->assertSame(3, $result->suppressedCount);
        $this->assertSame(0, $sender->count());
        $this->assertCount(0, $this->deliveryRepo->listRecent(50));
    }

    public function testNearTermMovementsAndMaintenanceTriggerDigestWithOutlookAndStrictPiiPrivacy(): void
    {
        $now = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        $todayCheckIn = new OperationsEvent(
            date: '2026-06-15',
            movementType: MovementType::CHECK_IN,
            propertyId: '1707',
            reservationUid: 'res-today-ci',
            guestName: 'Elena Vargas',
            guestPhone: '+573105559876',
            status: 'confirmed',
            registryCompleted: true,
            doorCode: '084921#',
            source: 'web'
        );

        $tomorrowTurnover = new OperationsEvent(
            date: '2026-06-16',
            movementType: MovementType::TURNOVER,
            propertyId: '1606',
            reservationUid: 'res-tmrw-in',
            guestName: 'Carlos Mendez',
            guestPhone: '+573009991234',
            status: 'confirmed',
            registryCompleted: false,
            doorCode: '077123#',
            source: 'airbnb',
            departingReservationUid: 'res-tmrw-out',
            departingGuestName: 'Sofia Rios'
        );

        $day3Event = $this->createEvent('2026-06-18', MovementType::CHECK_IN, '1707', 'res-day3', 'Lucas Navarro');

        $maintenanceTomorrow = new MaintenanceBlock('1707', '2026-06-16', '2026-06-18', 'Balcony glass sealing', 42);
        $maintenanceDay4 = new MaintenanceBlock('1606', '2026-06-19', '2026-06-20', 'Smart lock battery check', 43);

        $hub = $this->createHubData(
            now: $now,
            scheduleByDate: [
                '2026-06-15' => [$todayCheckIn],
                '2026-06-16' => [$tomorrowTurnover],
                '2026-06-18' => [$day3Event],
            ],
            maintenanceBlocks: [$maintenanceTomorrow, $maintenanceDay4],
            activeStaysCount: 2
        );

        $service = $this->createService($hub, $sender, $now);
        $result = $service->dispatch(now: $now);

        $this->assertSame(3, $result->sentCount);
        $this->assertSame(0, $result->failedCount);
        $this->assertSame(0, $result->suppressedCount);
        $this->assertSame(3, $sender->count());

        $sent = $sender->getSentMessages();
        $recipients = array_map(static fn (array $m): string => $m['to'], $sent);
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            $recipients
        );

        $body = $sent[0]['htmlBody'];
        $subject = $sent[0]['subject'];

        // Strictly PII-free subject
        $this->assertStringContainsString('Daily Operational Digest', $subject);
        $this->assertStringContainsString('2026-06-15', $subject);
        $this->assertStringNotContainsString('Elena', $subject);
        $this->assertStringNotContainsString('9876', $subject);

        // Prominent ordering: Today & Tomorrow -> Active Alerts -> Days +2 to +6 Outlook
        $posNearTerm = strpos($body, 'Today &amp; Tomorrow (Next 48 Hours)');
        $posAlerts = strpos($body, 'Active Operational Alerts &amp; Channel Sync');
        $posOutlook = strpos($body, 'Days +2 to +6 Outlook');
        $this->assertIsInt($posNearTerm);
        $this->assertIsInt($posAlerts);
        $this->assertIsInt($posOutlook);
        $this->assertLessThan($posAlerts, $posNearTerm);
        $this->assertLessThan($posOutlook, $posAlerts);

        // Content assertions
        $this->assertStringContainsString('Elena Vargas', $body);
        $this->assertStringContainsString('Same-Day Turnover', $body);
        $this->assertStringContainsString('Sofia Rios', $body);
        $this->assertStringContainsString('Carlos Mendez', $body);
        $this->assertStringContainsString('Balcony glass sealing', $body);
        $this->assertStringContainsString('Lucas Navarro', $body);
        $this->assertStringContainsString('Smart lock battery check', $body);

        // Strict ADR 0012 PII masking & PIN exclusion
        $this->assertStringContainsString('****9876', $body);
        $this->assertStringContainsString('****1234', $body);
        $this->assertStringNotContainsString('+573105559876', $body);
        $this->assertStringNotContainsString('+573009991234', $body);
        $this->assertStringNotContainsString('084921#', $body);
        $this->assertStringNotContainsString('077123#', $body);

        // Strict authenticated Admin Console deep links only
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/res-today-ci', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/res-tmrw-in', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/res-tmrw-out', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/calendar-blocks/42', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/notifications', $body);
        $this->assertDoesNotMatchRegularExpression('/href="https?:\/\/(?!admin\.oceanviewflats\.com)/i', $body);
    }

    public function testAmericaBogotaTimezoneBoundaryEvaluatesDatesInCot(): void
    {
        // 2026-06-16 02:30:00 UTC is still 2026-06-15 21:30:00 America/Bogota!
        $utcClock = new DateTimeImmutable('2026-06-16 02:30:00', new DateTimeZone('UTC'));
        $sender = new InMemoryEmailSender();

        $capturedNow = null;
        $stubDashboard = new class($capturedNow) implements DashboardQueryServiceInterface {
            public function __construct(
                public ?DateTimeImmutable &$capturedNow
            ) {
            }

            public function getDashboardHubData(string $propertyId = 'all', ?DateTimeImmutable $now = null): DashboardHubViewData
            {
                $this->capturedNow = $now;
                $todayEvent = new OperationsEvent(
                    date: '2026-06-15',
                    movementType: MovementType::CHECK_IN,
                    propertyId: '1707',
                    reservationUid: 'res-cot-boundary',
                    guestName: 'COT Guest',
                    guestPhone: '+573001112233',
                    status: 'confirmed',
                    registryCompleted: true,
                    doorCode: '012345#',
                    source: 'web'
                );

                return new DashboardHubViewData(
                    selectedPropertyFilter: $propertyId,
                    alerts: [],
                    scheduleByDate: ['2026-06-15' => [$todayEvent]],
                    rateStatus: [],
                    upcomingMaintenanceBlocks: [],
                    channelSyncData: ['statuses' => [], 'is_healthy' => true],
                    todayArrivalsCount: 1,
                    todayDeparturesCount: 0,
                    activeStaysCount: 0
                );
            }

            public function getDaySummary(string $date, string $propertyFilter = 'all', ?DateTimeImmutable $now = null): DayDetailViewData
            {
                throw new RuntimeException('Not used');
            }
        };

        $service = $this->createServiceWithDashboard($stubDashboard, $sender, $utcClock);
        $result = $service->dispatch(now: $utcClock);

        $this->assertSame('operational_digest:2026-06-15', $result->dedupeKey);
        $this->assertSame(3, $result->sentCount);
        $this->assertNotNull($capturedNow);
        $this->assertSame('America/Bogota', $capturedNow->getTimezone()->getName());
        $this->assertSame('2026-06-15', $capturedNow->format('Y-m-d'));
        $this->assertStringContainsString('2026-06-15', $sender->getSentMessages()[0]['subject']);
    }

    public function testUnhealthyChannelSyncTriggersDigestAndRendersErrorAndDegradedFeeds(): void
    {
        $now = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        $statuses = [
            '1707' => new ChannelSyncStatus(
                propertyId: '1707',
                status: ChannelSyncStatus::STATUS_DEGRADED,
                lastSyncedAt: '2026-06-15T04:00:00+00:00',
                lastAttemptedAt: '2026-06-15T11:45:00+00:00',
                httpCode: 503,
                blockedNightsCount: 12,
                errorMessage: 'Airbnb upstream returned HTTP 503'
            ),
            '1606' => new ChannelSyncStatus(
                propertyId: '1606',
                status: ChannelSyncStatus::STATUS_ERROR,
                lastSyncedAt: null,
                lastAttemptedAt: '2026-06-15T11:45:00+00:00',
                httpCode: 0,
                blockedNightsCount: 0,
                errorMessage: 'Connection timed out with no cached feed'
            ),
        ];

        $hub = $this->createHubData(
            now: $now,
            channelSyncStatuses: $statuses
        );

        $service = $this->createService($hub, $sender, $now);
        $result = $service->dispatch(now: $now);

        $this->assertSame(3, $result->sentCount);
        $body = $sender->getSentMessages()[0]['htmlBody'];
        $this->assertStringContainsString('CHANNEL SYNC ERROR', $body);
        $this->assertStringContainsString('CHANNEL SYNC DEGRADED', $body);
        $this->assertStringContainsString('Connection timed out with no cached feed', $body);
        $this->assertStringContainsString('Airbnb upstream returned HTTP 503', $body);

        // Error feed appears before Degraded feed
        $posError = strpos($body, 'CHANNEL SYNC ERROR');
        $posDegraded = strpos($body, 'CHANNEL SYNC DEGRADED');
        $this->assertIsInt($posError);
        $this->assertIsInt($posDegraded);
        $this->assertLessThan($posDegraded, $posError);
    }

    public function testInfoFirstDetectionRideAlongAndSeverityEscalationLifecycle(): void
    {
        $sender = new InMemoryEmailSender();
        $alertId = AlertType::registryAlertId('res-escalate-1');

        // Day 1: First-time INFO alert -> triggers digest with 'New' badge, records state without polluting sent/listRecent
        $day1 = new DateTimeImmutable('2026-06-10 07:00:00', $this->bogotaTz);
        $infoAlert = new OperationalAlert(
            id: $alertId,
            type: AlertType::INCOMPLETE_GUEST_REGISTRY,
            severity: AlertSeverity::INFO,
            propertyId: '1707',
            title: 'Upcoming Arrival: Guest Registry Pending (Ana Silva)',
            description: 'Check-in in 3 days; guest registry pending.',
            dueDate: '2026-06-13',
            reservationUid: 'res-escalate-1',
            guestName: 'Ana Silva',
            actionPayload: [
                'registryUrl' => 'https://oceanviewflats.com/register?token=secret-token',
                'guest_phone' => '+573112223344',
            ]
        );

        $resDay1 = $this->createService($this->createHubData($day1, alerts: [$infoAlert]), $sender, $day1)->dispatch(now: $day1);
        $this->assertSame(3, $resDay1->sentCount);
        $this->assertSame(3, $sender->count());
        $day1Body = $sender->getSentMessages()[0]['htmlBody'];
        $this->assertStringContainsString('>New<', $day1Body);
        $this->assertStringNotContainsString('Escalated from', $day1Body);
        // Never leak public token URL or raw phone from actionPayload
        $this->assertStringNotContainsString('secret-token', $day1Body);
        $this->assertStringNotContainsString('+573112223344', $day1Body);

        // Internal state rows must NOT appear in operator-facing listRecent() or inflate sent count
        $recent = $this->deliveryRepo->listRecent(50);
        $this->assertCount(3, $recent);
        $this->assertTrue($this->deliveryRepo->hasDelivery('info_alert_seen:' . $alertId, 'user:1'));

        // Day 2: Same INFO alert still active with no other triggers -> quiet day suppression!
        $day2 = new DateTimeImmutable('2026-06-11 07:00:00', $this->bogotaTz);
        $resDay2 = $this->createService($this->createHubData($day2, alerts: [$infoAlert]), $sender, $day2)->dispatch(now: $day2);
        $this->assertSame(0, $resDay2->sentCount);
        $this->assertSame(3, $resDay2->suppressedCount);
        $this->assertSame(3, $sender->count());

        // Day 3: Same INFO alert rides along with a Today Check-in (no 'New' badge, no 'Escalated' badge)
        $day3 = new DateTimeImmutable('2026-06-12 07:00:00', $this->bogotaTz);
        $day3Hub = $this->createHubData(
            now: $day3,
            scheduleByDate: ['2026-06-12' => [$this->createEvent('2026-06-12', MovementType::CHECK_IN, '1606', 'res-other', 'Other Guest')]],
            alerts: [$infoAlert]
        );
        $resDay3 = $this->createService($day3Hub, $sender, $day3)->dispatch(now: $day3);
        $this->assertSame(3, $resDay3->sentCount);
        $this->assertSame(6, $sender->count());
        $day3Body = $sender->getSentMessages()[3]['htmlBody'];
        $this->assertStringContainsString('Upcoming Arrival: Guest Registry Pending', $day3Body);
        $this->assertStringNotContainsString('>New<', $day3Body);
        $this->assertStringNotContainsString('Escalated from', $day3Body);

        // Day 4: Quiet movements, alert escalates INFO -> WARNING -> triggers digest with 'Escalated from INFO'
        $day4 = new DateTimeImmutable('2026-06-13 07:00:00', $this->bogotaTz);
        $warningAlert = new OperationalAlert(
            id: $alertId,
            type: AlertType::INCOMPLETE_GUEST_REGISTRY,
            severity: AlertSeverity::WARNING,
            propertyId: '1707',
            title: 'Check-in Tomorrow: Guest Registry Required (Ana Silva)',
            description: 'Arrival tomorrow without guest registry.',
            dueDate: '2026-06-14',
            reservationUid: 'res-escalate-1',
            guestName: 'Ana Silva'
        );
        $resDay4 = $this->createService($this->createHubData($day4, alerts: [$warningAlert]), $sender, $day4)->dispatch(now: $day4);
        $this->assertSame(3, $resDay4->sentCount);
        $this->assertSame(9, $sender->count());
        $this->assertStringContainsString('Escalated from INFO', $sender->getSentMessages()[6]['htmlBody']);

        // Day 5: Alert remains WARNING -> repeats daily, WITHOUT falsely showing 'Escalated from' again
        $day5 = new DateTimeImmutable('2026-06-14 07:00:00', $this->bogotaTz);
        $resDay5 = $this->createService($this->createHubData($day5, alerts: [$warningAlert]), $sender, $day5)->dispatch(now: $day5);
        $this->assertSame(3, $resDay5->sentCount);
        $this->assertSame(12, $sender->count());
        $this->assertStringNotContainsString('Escalated from', $sender->getSentMessages()[9]['htmlBody']);

        // Day 6: Alert escalates WARNING -> CRITICAL -> triggers digest with 'Escalated from WARNING'
        $day6 = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);
        $criticalAlert = new OperationalAlert(
            id: $alertId,
            type: AlertType::INCOMPLETE_GUEST_REGISTRY,
            severity: AlertSeverity::CRITICAL,
            propertyId: '1707',
            title: 'Check-in Today: Missing Guest Registry (Ana Silva)',
            description: 'Check-in today with no guest registry.',
            dueDate: '2026-06-15',
            reservationUid: 'res-escalate-1',
            guestName: 'Ana Silva'
        );
        $resDay6 = $this->createService($this->createHubData($day6, alerts: [$criticalAlert]), $sender, $day6)->dispatch(now: $day6);
        $this->assertSame(3, $resDay6->sentCount);
        $this->assertSame(15, $sender->count());
        $this->assertStringContainsString('Escalated from WARNING', $sender->getSentMessages()[12]['htmlBody']);
    }

    public function testPerRecipientRbacFiltersParafiscalAlertsAndSuppressesEmptyDigests(): void
    {
        // Admin (user:2) explicitly disables financial_parafiscal_reports while keeping operational_digest ON
        $this->preferenceRepo->setUserPreference(2, NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, false, 2);

        $parafiscalAlert = new OperationalAlert(
            id: AlertType::parafiscalAlertId('2026-Q1', '1707'),
            type: AlertType::PENDING_PARAFISCAL_SETTLEMENT,
            severity: AlertSeverity::WARNING,
            propertyId: '1707',
            title: 'Unsettled FONTUR Parafiscal Contribution (2026-Q1 · Apt 1707)',
            description: 'Closed quarterly parafiscal settlement is pending filing.',
            dueDate: '2026-04-30',
            actionPayload: [
                'target_url' => '/financial-report?tab=legal#fontur-parafiscal-section',
            ]
        );

        // Day 1: ONLY Parafiscal alert is active -> ONLY superadmin receives digest; admin & manager are suppressed!
        $day1 = new DateTimeImmutable('2026-04-10 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();
        $res1 = $this->createService($this->createHubData($day1, alerts: [$parafiscalAlert]), $sender, $day1)->dispatch(now: $day1);

        $this->assertSame(1, $res1->sentCount);
        $this->assertSame(2, $res1->suppressedCount);
        $this->assertSame(1, $sender->count());
        $day1Msg = $sender->getSentMessages()[0];
        $this->assertSame('super@oceanviewflats.com', $day1Msg['to']);
        $this->assertStringContainsString('FONTUR Parafiscal Contribution', $day1Msg['htmlBody']);
        $this->assertStringContainsString(
            'https://admin.oceanviewflats.com/financial-report?tab=legal#fontur-parafiscal-section',
            $day1Msg['htmlBody']
        );

        // Day 2: Both a Today Check-in AND Parafiscal alert -> all 3 receive digest, ONLY superadmin sees Parafiscal!
        $day2 = new DateTimeImmutable('2026-04-11 07:00:00', $this->bogotaTz);
        $day2Hub = $this->createHubData(
            now: $day2,
            scheduleByDate: [
                '2026-04-11' => [$this->createEvent('2026-04-11', MovementType::CHECK_IN, '1606', 'res-apr11', 'Maria Gomez')],
            ],
            alerts: [$parafiscalAlert]
        );
        $res2 = $this->createService($day2Hub, $sender, $day2)->dispatch(now: $day2);
        $this->assertSame(3, $res2->sentCount);
        $this->assertSame(4, $sender->count());

        $byRecipient = [];
        foreach (array_slice($sender->getSentMessages(), 1) as $msg) {
            $byRecipient[$msg['to']] = $msg['htmlBody'];
        }

        $this->assertStringContainsString('FONTUR Parafiscal Contribution', $byRecipient['super@oceanviewflats.com']);
        $this->assertStringNotContainsString('FONTUR Parafiscal Contribution', $byRecipient['admin@oceanviewflats.com']);
        $this->assertStringNotContainsString('FONTUR Parafiscal Contribution', $byRecipient['manager@oceanviewflats.com']);
    }

    public function testRoleDemotionAndDeactivationEnforcedAtSendTime(): void
    {
        // Admin (user:2) had explicit financial preference saved before demotion
        $this->preferenceRepo->setUserPreference(2, NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, true, 2);

        // Demote admin -> manager and deactivate superadmin
        $this->pdo->exec("UPDATE admin_users SET role = 'manager' WHERE id = 2");
        $this->pdo->exec("UPDATE admin_users SET is_active = 0 WHERE id = 1");

        $now = new DateTimeImmutable('2026-04-12 07:00:00', $this->bogotaTz);
        $parafiscalAlert = new OperationalAlert(
            id: AlertType::parafiscalAlertId('2026-Q1', '1606'),
            type: AlertType::PENDING_PARAFISCAL_SETTLEMENT,
            severity: AlertSeverity::CRITICAL,
            propertyId: '1606',
            title: 'Overdue FONTUR Parafiscal Contribution',
            description: 'Overdue filing.',
            dueDate: '2026-04-01'
        );

        $sender = new InMemoryEmailSender();
        $result = $this->createService($this->createHubData($now, alerts: [$parafiscalAlert]), $sender, $now)->dispatch(now: $now);

        // Active recipients are user:2 (demoted manager) and user:3 (manager); both must be suppressed!
        $this->assertSame(0, $result->sentCount);
        $this->assertSame(2, $result->suppressedCount);
        $this->assertSame(0, $sender->count());
    }

    public function testSendTestToRecipientDeliversQuietDayPreviewWithoutMutatingIdempotencyOrAlertState(): void
    {
        $now = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        $infoAlert = new OperationalAlert(
            id: AlertType::channelBlockAlertId('blk-test-1'),
            type: AlertType::UNONBOARDED_CHANNEL_BLOCK,
            severity: AlertSeverity::INFO,
            propertyId: '1606',
            title: 'Un-onboarded Airbnb Booking (Apt 1606)',
            description: 'External Airbnb hold in 2 weeks.',
            dueDate: '2026-06-30',
            actionPayload: ['start_date' => '2026-06-30', 'end_date' => '2026-07-03']
        );

        // 1. Quiet day test preview (zero alerts, zero movements) still sends a [TEST] preview!
        $resolver = new AdminNotificationRecipientResolver($this->preferenceRepo);
        $superRecipient = $resolver->resolveDirectRecipient(1);
        $this->assertNotNull($superRecipient);

        $quietService = $this->createService($this->createHubData($now), $sender, $now);
        $testResult = $quietService->sendTestToRecipient($superRecipient, $now);

        $this->assertSame(1, $testResult->sentCount);
        $this->assertSame(OperationalDigestService::EVENT_TYPE_TEST, $testResult->eventType);
        $this->assertStringStartsWith('test_operational_digest:', $testResult->dedupeKey);
        $firstSent = $sender->getSentMessages()[0];
        $this->assertStringStartsWith('[TEST] [OceanViewFlats] Daily Operational Digest', $firstSent['subject']);
        $this->assertStringContainsString('Test Preview', $firstSent['htmlBody']);
        $this->assertStringContainsString('quiet day', $firstSent['htmlBody']);

        // 2. Test preview with unseen INFO alert does NOT mark info_alert_seen:* or operational_digest:YYYY-MM-DD
        $infoService = $this->createService($this->createHubData($now, alerts: [$infoAlert]), $sender, $now);
        $infoTestRes = $infoService->sendTestToRecipient($superRecipient, $now);
        $this->assertSame(1, $infoTestRes->sentCount);
        $this->assertFalse($this->deliveryRepo->hasDelivery('info_alert_seen:' . $infoAlert->id, 'user:1'));
        $this->assertFalse($this->deliveryRepo->hasDelivery('operational_digest:2026-06-15', 'user:1'));

        // 3. Scheduled dispatch on the same day still runs cleanly and triggers on the unseen INFO alert!
        $scheduledRes = $infoService->dispatch(now: $now);
        $this->assertSame(3, $scheduledRes->sentCount);
        $this->assertTrue($this->deliveryRepo->hasDelivery('info_alert_seen:' . $infoAlert->id, 'user:1'));
    }

    public function testFailedDeliveryDoesNotMarkInfoAlertSeenForFailedRecipient(): void
    {
        $day1 = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);
        $day2 = new DateTimeImmutable('2026-06-16 07:00:00', $this->bogotaTz);
        $infoAlert = new OperationalAlert(
            id: AlertType::channelBlockAlertId('blk-fail-1'),
            type: AlertType::UNONBOARDED_CHANNEL_BLOCK,
            severity: AlertSeverity::INFO,
            propertyId: '1707',
            title: 'Un-onboarded Airbnb Booking (Apt 1707)',
            description: 'External hold.',
            dueDate: '2026-06-28'
        );

        // Fail delivery for superadmin only on Day 1
        $selectiveSender = new class implements EmailSenderInterface {
            public bool $failSuper = true;
            /** @var list<string> */
            public array $deliveredTo = [];

            public function send(string $to, string $subject, string $body, array $headers = []): bool
            {
                if ($this->failSuper && $to === 'super@oceanviewflats.com') {
                    return false;
                }
                $this->deliveredTo[] = $to;
                return true;
            }
        };

        $resDay1 = $this->createService($this->createHubData($day1, alerts: [$infoAlert]), $selectiveSender, $day1)->dispatch(now: $day1);
        $this->assertSame(2, $resDay1->sentCount);
        $this->assertSame(1, $resDay1->failedCount);
        $this->assertFalse($this->deliveryRepo->hasDelivery('info_alert_seen:' . $infoAlert->id, 'user:1'));
        $this->assertTrue($this->deliveryRepo->hasDelivery('info_alert_seen:' . $infoAlert->id, 'user:2'));
        $this->assertTrue($this->deliveryRepo->hasDelivery('info_alert_seen:' . $infoAlert->id, 'user:3'));

        // Day 2: mail transport recovers -> ONLY superadmin receives it (admin & manager already saw INFO on Day 1)
        $selectiveSender->failSuper = false;
        $selectiveSender->deliveredTo = [];
        $resDay2 = $this->createService($this->createHubData($day2, alerts: [$infoAlert]), $selectiveSender, $day2)->dispatch(now: $day2);
        $this->assertSame(1, $resDay2->sentCount);
        $this->assertSame(2, $resDay2->suppressedCount);
        $this->assertSame(['super@oceanviewflats.com'], $selectiveSender->deliveredTo);
    }

    private function createService(
        DashboardHubViewData $hub,
        EmailSenderInterface $sender,
        DateTimeImmutable $now
    ): OperationalDigestService {
        $stubDashboard = new class($hub) implements DashboardQueryServiceInterface {
            public function __construct(private readonly DashboardHubViewData $hub)
            {
            }

            public function getDashboardHubData(string $propertyId = 'all', ?DateTimeImmutable $now = null): DashboardHubViewData
            {
                return $this->hub;
            }

            public function getDaySummary(string $date, string $propertyFilter = 'all', ?DateTimeImmutable $now = null): DayDetailViewData
            {
                throw new RuntimeException('Not used');
            }
        };

        return $this->createServiceWithDashboard($stubDashboard, $sender, $now);
    }

    private function createServiceWithDashboard(
        DashboardQueryServiceInterface $dashboardService,
        EmailSenderInterface $sender,
        DateTimeImmutable $now
    ): OperationalDigestService {
        $resolver = new AdminNotificationRecipientResolver($this->preferenceRepo);
        $dispatcher = new AdminNotificationDispatcher(
            recipientResolver: $resolver,
            deliveryRepository: $this->deliveryRepo,
            emailSender: $sender,
            now: $now
        );

        return new OperationalDigestService(
            dashboardQueryService: $dashboardService,
            notificationService: $dispatcher,
            recipientResolver: $resolver,
            deliveryRepository: $this->deliveryRepo,
            renderer: new OperationalDigestEmailRenderer()
        );
    }

    public function testUnhealthyChannelSyncDiagnosticSanitizesUrlQueryTokensAndUsesCanonicalPropertyLanguage(): void
    {
        $now = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);

        $hubData = $this->createHubData(
            now: $now,
            scheduleByDate: [
                '2026-06-15' => [
                    $this->createEvent('2026-06-15', MovementType::CHECK_IN, '1606', 'ovf_prop_lang', 'Elena Guest'),
                ],
            ],
            channelSyncStatuses: [
                '1606' => new ChannelSyncStatus(
                    propertyId: '1606',
                    status: ChannelSyncStatus::STATUS_ERROR,
                    lastSyncedAt: null,
                    lastAttemptedAt: '2026-06-15T11:45:00+00:00',
                    httpCode: 500,
                    blockedNightsCount: 0,
                    errorMessage: 'HTTP 500 fetching https://www.airbnb.com/calendar/ical/1606.ics?s=secret-token&t=supersecret#frag for host@example.com'
                ),
                '1707' => new ChannelSyncStatus('1707', ChannelSyncStatus::STATUS_HEALTHY, '2026-06-15T11:45:00+00:00', '2026-06-15T11:45:00+00:00', 200, 3),
            ]
        );

        $sender = new InMemoryEmailSender();
        $service = $this->createService($hubData, $sender, $now);

        $result = $service->dispatch(now: $now);
        $this->assertSame(3, $result->sentCount);

        $html = $sender->getSentMessages()[0]['htmlBody'];
        // Secret iCal URL query strings & fragments must be stripped from diagnostic errors
        $this->assertStringContainsString('https://www.airbnb.com/calendar/ical/1606.ics', $html);
        $this->assertStringNotContainsString('secret-token', $html);
        $this->assertStringNotContainsString('supersecret', $html);
        $this->assertStringNotContainsString('#frag', $html);
        $this->assertStringNotContainsString('host@example.com', $html);
        // Canonical ubiquitous language: Property 1606 (never "Apt 1606")
        $this->assertStringContainsString('Property 1606', $html);
        $this->assertStringNotContainsString('Apt 1606', $html);
    }

    /**
     * @param array<string, list<OperationsEvent>> $scheduleByDate
     * @param list<MaintenanceBlock> $maintenanceBlocks
     * @param list<OperationalAlert> $alerts
     * @param array<string|int, ChannelSyncStatus> $channelSyncStatuses
     */
    private function createHubData(
        DateTimeImmutable $now,
        array $scheduleByDate = [],
        array $maintenanceBlocks = [],
        array $alerts = [],
        array $channelSyncStatuses = [],
        int $activeStaysCount = 0
    ): DashboardHubViewData {
        $normalizedSchedule = [];
        for ($i = 0; $i < 7; $i++) {
            $dateKey = $now->modify("+{$i} days")->format('Y-m-d');
            $normalizedSchedule[$dateKey] = $scheduleByDate[$dateKey] ?? [];
        }

        if ($channelSyncStatuses === []) {
            $channelSyncStatuses = [
                '1606' => new ChannelSyncStatus('1606', ChannelSyncStatus::STATUS_HEALTHY, '2026-06-15T11:45:00+00:00', '2026-06-15T11:45:00+00:00', 200, 5),
                '1707' => new ChannelSyncStatus('1707', ChannelSyncStatus::STATUS_HEALTHY, '2026-06-15T11:45:00+00:00', '2026-06-15T11:45:00+00:00', 200, 3),
            ];
        }

        $isHealthy = true;
        foreach ($channelSyncStatuses as $status) {
            if (!$status->isHealthy()) {
                $isHealthy = false;
                break;
            }
        }

        return new DashboardHubViewData(
            selectedPropertyFilter: 'all',
            alerts: $alerts,
            scheduleByDate: $normalizedSchedule,
            rateStatus: [],
            upcomingMaintenanceBlocks: $maintenanceBlocks,
            channelSyncData: [
                'statuses' => $channelSyncStatuses,
                'is_healthy' => $isHealthy,
            ],
            todayArrivalsCount: 0,
            todayDeparturesCount: 0,
            activeStaysCount: $activeStaysCount
        );
    }

    private function createEvent(
        string $date,
        MovementType $movementType,
        string $propertyId,
        string $uid,
        string $guestName
    ): OperationsEvent {
        return new OperationsEvent(
            date: $date,
            movementType: $movementType,
            propertyId: $propertyId,
            reservationUid: $uid,
            guestName: $guestName,
            guestPhone: '+573001234567',
            status: 'confirmed',
            registryCompleted: true,
            doorCode: '099887#',
            source: 'web'
        );
    }

    private function seedAdminTeam(): void
    {
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Super Admin', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Primary Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Ops Manager', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Readonly Viewer', 'viewer', 1),
                (5, 'inactive@oceanviewflats.com', 'hash', 'Former Admin', 'admin', 0);
        ");
    }
}
