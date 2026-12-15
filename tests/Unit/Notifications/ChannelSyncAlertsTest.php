<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatchResult;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipient;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Notifications\ChannelSyncAlertEvaluator;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\Cli\SyncChannelsCommand;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncService;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Deterministic test suite for Ticket #417: Immediate Channel Sync Alerts
 * (error, 2-failure degraded, 6-hour cooldown, single recovery notice, and PII/secret sanitization).
 */
final class ChannelSyncAlertsTest extends TestCase
{
    private const VALID_ICAL = <<<'ICAL'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Airbnb Inc//Hosting Calendar 0.8.8//EN
BEGIN:VEVENT
DTSTART;VALUE=DATE:20261110
DTEND;VALUE=DATE:20261112
SUMMARY:Airbnb (Not available)
UID:sync-alert-test@airbnb.com
END:VEVENT
END:VCALENDAR
ICAL;

    private PDO $pdo;
    private PdoAdminNotificationPreferenceRepository $preferenceRepo;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;
    private InMemoryEmailSender $emailSender;
    private string $tempCacheDir;
    private DateTimeZone $bogotaTz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bogotaTz = new DateTimeZone('America/Bogota');
        $this->pdo = StrictMysqlPdo::sqliteMemory();
        MigrationRunner::run($this->pdo, 'memory_db');

        $this->preferenceRepo = new PdoAdminNotificationPreferenceRepository($this->pdo);
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);
        $this->emailSender = new InMemoryEmailSender();

        $this->tempCacheDir = sys_get_temp_dir() . '/ovf_channel_sync_alerts_' . uniqid('', true);
        mkdir($this->tempCacheDir, 0777, true);

        $this->seedAdminTeam();
    }

    protected function tearDown(): void
    {
        $files = glob($this->tempCacheDir . '/*');
        if ($files !== false) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
        @rmdir($this->tempCacheDir);

        parent::tearDown();
    }

    public function testSingleTransientDegradedBlipIsSuppressedAndRecoveryStaysSilent(): void
    {
        // Pre-seed cached availability so an upstream failure enters degraded (not error)
        file_put_contents($this->tempCacheDir . '/avail_1606.json', json_encode(['2026-11-10', '2026-11-11']));

        $transportState = new class {
            public bool $shouldFail = true;
        };
        $now = new DateTimeImmutable('2026-10-20 08:00:00', $this->bogotaTz);

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $service = new InboundChannelSyncService(
            feedUrls: ['1606' => 'https://www.airbnb.com/calendar/ical/1606.ics?t=secret_token_xyz'],
            cacheDir: $this->tempCacheDir,
            httpTransport: static function () use ($transportState): array {
                if ($transportState->shouldFail) {
                    return ['statusCode' => 503, 'body' => 'Service Unavailable', 'error' => null];
                }
                return ['statusCode' => 200, 'body' => self::VALID_ICAL, 'error' => null];
            },
            notificationService: $dispatcher,
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            }
        );

        // 1st degraded failure (single transient blip) -> suppressed, counter = 1, alert_state = healthy
        $first = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($first->getStatus()->isDegraded());
        $this->assertSame(1, $first->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_HEALTHY, $first->getStatus()->getAlertState());
        $this->assertSame(0, $this->emailSender->count());

        // 15 minutes later: recovers to healthy -> resets counter to 0, NO recovery email sent because never alerted
        $now = $now->modify('+15 minutes');
        $transportState->shouldFail = false;
        $recovered = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($recovered->getStatus()->isHealthy());
        $this->assertSame(0, $recovered->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_HEALTHY, $recovered->getStatus()->getAlertState());
        $this->assertSame(0, $this->emailSender->count());
        $this->assertCount(0, $this->deliveryRepo->listRecent(50));
    }

    public function testDegradedAlertsOnSecondConsecutiveFailureAppliesSixHourCooldownAndSendsSingleRecovery(): void
    {
        file_put_contents($this->tempCacheDir . '/avail_1606.json', json_encode(['2026-11-10', '2026-11-11']));

        // Manager opts out of immediate alerts to verify preference + RBAC enforcement
        $this->preferenceRepo->setUserPreference(3, NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS, false, 3);

        $transportState = new class {
            public bool $shouldFail = true;
        };
        $now = new DateTimeImmutable('2026-10-20 08:00:00', $this->bogotaTz);

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $service = new InboundChannelSyncService(
            feedUrls: ['1606' => 'https://www.airbnb.com/calendar/ical/1606.ics?t=top_secret_token_999#frag'],
            cacheDir: $this->tempCacheDir,
            httpTransport: static function () use ($transportState): array {
                if ($transportState->shouldFail) {
                    return [
                        'statusCode' => 0,
                        'body' => '',
                        'error' => 'Timed out fetching https://www.airbnb.com/calendar/ical/1606.ics?t=top_secret_token_999',
                    ];
                }
                return ['statusCode' => 200, 'body' => self::VALID_ICAL, 'error' => null];
            },
            notificationService: $dispatcher,
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            }
        );

        // T+0m: 1st failure -> suppressed
        $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertSame(0, $this->emailSender->count());

        // T+15m: 2nd consecutive failure -> degraded alert sent to subscribed superadmin & admin ONLY
        $now = $now->modify('+15 minutes');
        $second = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($second->getStatus()->isDegraded());
        $this->assertSame(2, $second->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_DEGRADED, $second->getStatus()->getAlertState());
        $this->assertSame(2, $this->emailSender->count());

        $sentDegraded = $this->emailSender->getSentMessages();
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com'],
            array_map(static fn (array $m): string => $m['to'], $sentDegraded)
        );
        foreach ($sentDegraded as $msg) {
            $this->assertStringContainsString('Channel Sync Degraded', $msg['subject']);
            $this->assertStringContainsString('Property 1606', $msg['subject']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/', $msg['htmlBody']);
            $this->assertStringContainsString('https://www.airbnb.com/calendar/ical/1606.ics', $msg['htmlBody']);
            $this->assertStringNotContainsString('top_secret_token_999', $msg['htmlBody']);
            $this->assertStringNotContainsString('top_secret_token_999', $msg['subject']);
            $this->assertStringNotContainsString('?t=', $msg['htmlBody']);
        }

        // Verify persisted JSON cache contains consecutive_failures=2 and alert_state=alerted_degraded
        $persisted = $this->readStatusJson();
        $this->assertArrayHasKey('1606', $persisted);
        $this->assertSame(2, $persisted['1606']['consecutive_failures']);
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_DEGRADED, $persisted['1606']['alert_state']);

        // T+30m, T+3h, T+6h14m00s (5h59m00s since alert at 08:15): suppressed by 6-hour cooldown
        foreach (['2026-10-20 08:30:00', '2026-10-20 11:15:00', '2026-10-20 14:14:00'] as $ts) {
            $now = new DateTimeImmutable($ts, $this->bogotaTz);
            $res = $service->sync('1606', force: false, initiatedBy: 'cron');
            $this->assertFalse($res->wasSkippedDueToCooldown());
            $this->assertSame(ChannelSyncStatus::ALERT_STATE_DEGRADED, $res->getStatus()->getAlertState());
        }
        $this->assertSame(2, $this->emailSender->count(), '6-hour cooldown must suppress repeat degraded reminders.');

        // T+6h15m01s (6h00m01s since alert at 08:15, and >60s after 14:14:00): cooldown elapsed -> reminder dispatched
        $now = new DateTimeImmutable('2026-10-20 14:15:01', $this->bogotaTz);
        $reminder = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertFalse($reminder->wasSkippedDueToCooldown());
        $this->assertSame(6, $reminder->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_DEGRADED, $reminder->getStatus()->getAlertState());
        $this->assertCount(4, $this->emailSender->getSentMessages());

        // T+6h30m: suppressed again under fresh 6-hour cooldown window
        $now = new DateTimeImmutable('2026-10-20 14:30:01', $this->bogotaTz);
        $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertCount(4, $this->emailSender->getSentMessages());

        // T+6h45m: returns to healthy -> dispatches ONE "Recovered to Healthy" email per subscribed user & resets state
        $now = new DateTimeImmutable('2026-10-20 14:45:01', $this->bogotaTz);
        $transportState->shouldFail = false;
        $recovered = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($recovered->getStatus()->isHealthy());
        $this->assertSame(0, $recovered->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_HEALTHY, $recovered->getStatus()->getAlertState());
        $this->assertSame(6, $this->emailSender->count());

        $recoveryMsgs = array_slice($this->emailSender->getSentMessages(), 4);
        $this->assertCount(2, $recoveryMsgs);
        foreach ($recoveryMsgs as $msg) {
            $this->assertStringContainsString('Recovered to Healthy', $msg['subject']);
            $this->assertStringContainsString('Recovered to Healthy', $msg['htmlBody']);
            $this->assertStringContainsString('Property 1606', $msg['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/', $msg['htmlBody']);
            $this->assertStringNotContainsString('top_secret_token_999', $msg['htmlBody']);
        }

        // T+7h00m: subsequent healthy sync sends ZERO additional recovery emails
        $now = new DateTimeImmutable('2026-10-20 15:00:01', $this->bogotaTz);
        $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertSame(6, $this->emailSender->count());
    }

    public function testErrorAlertsImmediatelyEnforcesPerPropertySixHourCooldownAndRecoversOnce(): void
    {
        // No avail_*.json cache exists -> upstream failure enters error immediately
        $failingProps = ['1606' => true, '1707' => false];
        $now = new DateTimeImmutable('2026-10-21 09:00:00', $this->bogotaTz);

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $service = new InboundChannelSyncService(
            feedUrls: [
                '1606' => 'https://www.airbnb.com/calendar/ical/1606.ics?t=secret1606',
                '1707' => 'https://www.airbnb.com/calendar/ical/1707.ics?t=secret1707',
            ],
            cacheDir: $this->tempCacheDir,
            httpTransport: static function (string $url) use (&$failingProps): array {
                $prop = str_contains($url, '1606') ? '1606' : '1707';
                if ($failingProps[$prop]) {
                    return ['statusCode' => 502, 'body' => 'Bad Gateway', 'error' => null];
                }
                return ['statusCode' => 200, 'body' => self::VALID_ICAL, 'error' => null];
            },
            notificationService: $dispatcher,
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            }
        );

        // T+0m: Property 1606 enters error on 1st failure -> immediate alert to superadmin, admin, manager (3 emails)
        $res1606 = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($res1606->getStatus()->isError());
        $this->assertSame(1, $res1606->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_ERROR, $res1606->getStatus()->getAlertState());
        $this->assertSame(3, $this->emailSender->count());

        $errorMsgs = $this->emailSender->getSentMessages();
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            array_map(static fn (array $m): string => $m['to'], $errorMsgs)
        );
        foreach ($errorMsgs as $msg) {
            $this->assertStringContainsString('Channel Sync Error', $msg['subject']);
            $this->assertStringContainsString('Property 1606', $msg['subject']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/', $msg['htmlBody']);
            $this->assertStringNotContainsString('secret1606', $msg['htmlBody']);
            $this->assertStringNotContainsString('?t=', $msg['htmlBody']);
        }

        // T+15m: Property 1606 stays in error (suppressed by 6h cooldown), while Property 1707 enters error -> 1707 alerts immediately!
        $now = $now->modify('+15 minutes');
        $failingProps['1707'] = true;
        $service->syncAll(force: false, initiatedBy: 'cron');
        $this->assertSame(6, $this->emailSender->count(), 'Per-property cooldown must suppress 1606 while allowing 1707 to alert.');

        $prop1707Msgs = array_slice($this->emailSender->getSentMessages(), 3);
        foreach ($prop1707Msgs as $msg) {
            $this->assertStringContainsString('Property 1707', $msg['subject']);
            $this->assertStringNotContainsString('secret1707', $msg['htmlBody']);
        }

        // T+6h01m: 1606 reminder fires (cooldown elapsed since 09:00), while 1707 is still inside cooldown (09:15 + 6h = 15:15)
        $now = new DateTimeImmutable('2026-10-21 15:01:00', $this->bogotaTz);
        $service->syncAll(force: false, initiatedBy: 'cron');
        $this->assertSame(9, $this->emailSender->count());
        $this->assertStringContainsString('Property 1606', $this->emailSender->getSentMessages()[6]['subject']);

        // T+6h30m: 1606 recovers -> 3 recovery emails, state resets to healthy; subsequent healthy run stays silent
        $now = new DateTimeImmutable('2026-10-21 15:30:00', $this->bogotaTz);
        $failingProps['1606'] = false;
        $recovered = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($recovered->getStatus()->isHealthy());
        $this->assertSame(0, $recovered->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_HEALTHY, $recovered->getStatus()->getAlertState());
        $this->assertSame(12, $this->emailSender->count());
        $this->assertStringContainsString('Recovered to Healthy', $this->emailSender->getSentMessages()[9]['subject']);

        // T+6h45m: still healthy -> zero extra emails
        $now = new DateTimeImmutable('2026-10-21 15:45:00', $this->bogotaTz);
        $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertSame(12, $this->emailSender->count());

        // T+7h00m: fresh outage AFTER recovery alerts immediately (not blocked by pre-recovery alert window)
        @unlink($this->tempCacheDir . '/avail_1606.json');
        $failingProps['1606'] = true;
        $now = new DateTimeImmutable('2026-10-21 16:00:00', $this->bogotaTz);
        $newOutage = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($newOutage->getStatus()->isError());
        $this->assertSame(1, $newOutage->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_ERROR, $newOutage->getStatus()->getAlertState());
        $this->assertSame(15, $this->emailSender->count());
    }

    public function testDegradedEscalationToErrorAlertsImmediately(): void
    {
        file_put_contents($this->tempCacheDir . '/avail_1606.json', json_encode(['2026-11-10']));

        $now = new DateTimeImmutable('2026-10-22 10:00:00', $this->bogotaTz);
        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $service = new InboundChannelSyncService(
            feedUrls: ['1606' => 'https://www.airbnb.com/calendar/ical/1606.ics?t=tok'],
            cacheDir: $this->tempCacheDir,
            httpTransport: static fn (): array => ['statusCode' => 500, 'body' => 'Error', 'error' => null],
            notificationService: $dispatcher,
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            }
        );

        // 1st degraded -> suppressed
        $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertSame(0, $this->emailSender->count());

        // 2nd degraded -> alerts degraded (3 emails)
        $now = $now->modify('+15 minutes');
        $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertSame(3, $this->emailSender->count());
        $this->assertStringContainsString('Channel Sync Degraded', $this->emailSender->getSentMessages()[0]['subject']);

        // Cache disappears -> escalates from alerted_degraded to error -> alerts error immediately!
        @unlink($this->tempCacheDir . '/avail_1606.json');
        $now = $now->modify('+15 minutes');
        $escalated = $service->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertTrue($escalated->getStatus()->isError());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_ERROR, $escalated->getStatus()->getAlertState());
        $this->assertSame(6, $this->emailSender->count());
        $this->assertStringContainsString('Channel Sync Error', $this->emailSender->getSentMessages()[3]['subject']);
    }

    public function testUnwiredPublicTrafficSyncPreservesAlertStateUntilCronSendsRecovery(): void
    {
        $transportState = new class {
            public bool $shouldFail = true;
        };
        $now = new DateTimeImmutable('2026-10-23 12:00:00', $this->bogotaTz);
        $transport = static function () use ($transportState): array {
            if ($transportState->shouldFail) {
                return ['statusCode' => 502, 'body' => 'Bad Gateway', 'error' => null];
            }
            return ['statusCode' => 200, 'body' => self::VALID_ICAL, 'error' => null];
        };

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $cronService = new InboundChannelSyncService(
            feedUrls: ['1606' => 'https://www.airbnb.com/calendar/ical/1606.ics?t=secret'],
            cacheDir: $this->tempCacheDir,
            httpTransport: $transport,
            notificationService: $dispatcher,
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            }
        );

        // Cron detects error -> sends alert and marks alert_state=alerted_error
        $cronService->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertSame(3, $this->emailSender->count());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_ERROR, $cronService->getStatus('1606')?->getAlertState());

        // 5 minutes later, PDO-free public traffic service observes healthy feed
        $now = $now->modify('+5 minutes');
        $transportState->shouldFail = false;
        $publicService = new InboundChannelSyncService(
            feedUrls: ['1606' => 'https://www.airbnb.com/calendar/ical/1606.ics?t=secret'],
            cacheDir: $this->tempCacheDir,
            httpTransport: $transport,
            clock: static function () use (&$now): DateTimeImmutable {
                return $now;
            }
        );
        $publicRes = $publicService->sync('1606', force: false, initiatedBy: 'public_traffic');
        $this->assertTrue($publicRes->getStatus()->isHealthy());
        $this->assertSame(0, $publicRes->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_ERROR, $publicRes->getStatus()->getAlertState());
        $this->assertSame(3, $this->emailSender->count());

        // 10 minutes later, cron runs -> observes alerted_error -> healthy and sends single Recovery notice
        $now = $now->modify('+10 minutes');
        $cronRecovered = $cronService->sync('1606', force: false, initiatedBy: 'cron');
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_HEALTHY, $cronRecovered->getStatus()->getAlertState());
        $this->assertSame(6, $this->emailSender->count());
        $this->assertStringContainsString('Recovered to Healthy', $this->emailSender->getSentMessages()[3]['subject']);
    }

    public function testSyncChannelsCommandEndToEndEvaluatesAlertsViaInjectedPdoAndInMemorySender(): void
    {
        file_put_contents($this->tempCacheDir . '/avail_1606.json', json_encode(['2026-11-10']));

        $transportState = new class {
            public bool $shouldFail = true;
        };
        $now = new DateTimeImmutable('2026-10-24 07:00:00', $this->bogotaTz);

        // Construct PDO-free InboundChannelSyncService and wire notifications via SyncChannelsCommand::run()
        $unwiredSyncService = new InboundChannelSyncService(
            feedUrls: ['1606' => 'https://www.airbnb.com/calendar/ical/1606.ics?t=cli_secret_token'],
            cacheDir: $this->tempCacheDir,
            httpTransport: static function () use ($transportState): array {
                if ($transportState->shouldFail) {
                    return ['statusCode' => 504, 'body' => 'Gateway Timeout', 'error' => null];
                }
                return ['statusCode' => 200, 'body' => self::VALID_ICAL, 'error' => null];
            }
        );

        // Run #1 (07:00): 1st degraded failure -> exit 0, suppressed
        $run1 = $this->runCommand($unwiredSyncService, $now);
        $this->assertSame(0, $run1['exitCode']);
        $this->assertStringContainsString('degraded', $run1['stdout']);
        $this->assertSame(0, $this->emailSender->count());

        // Run #2 (07:15): 2nd consecutive degraded failure -> alerts 3 active admins
        $now = $now->modify('+15 minutes');
        $run2 = $this->runCommand($unwiredSyncService, $now);
        $this->assertSame(0, $run2['exitCode']);
        $this->assertSame(3, $this->emailSender->count());
        $this->assertStringContainsString('Channel Sync Degraded', $this->emailSender->getSentMessages()[0]['subject']);
        $this->assertStringNotContainsString('cli_secret_token', $this->emailSender->getSentMessages()[0]['htmlBody']);

        // Run #3 (09:15): within 6-hour cooldown -> suppressed
        $now = $now->modify('+2 hours');
        $run3 = $this->runCommand($unwiredSyncService, $now);
        $this->assertSame(0, $run3['exitCode']);
        $this->assertSame(3, $this->emailSender->count());

        // Run #4 (09:30): feed recovers -> 3 "Recovered to Healthy" notices & delivery ledger is PII-free
        $now = $now->modify('+15 minutes');
        $transportState->shouldFail = false;
        $run4 = $this->runCommand($unwiredSyncService, $now);
        $this->assertSame(0, $run4['exitCode']);
        $this->assertStringContainsString('[OK] Channel Sync Completed', $run4['stdout']);
        $this->assertSame(6, $this->emailSender->count());
        $this->assertStringContainsString('Recovered to Healthy', $this->emailSender->getSentMessages()[3]['subject']);

        // Verify PII-free delivery ledger records (6 sent + 3 cooldown-suppressed from Run #3)
        $deliveries = $this->deliveryRepo->listRecent(50);
        $this->assertCount(9, $deliveries);
        $sentDeliveries = $this->deliveryRepo->listRecent(50, null, 'sent');
        $suppressedDeliveries = $this->deliveryRepo->listRecent(50, null, 'suppressed');
        $this->assertCount(6, $sentDeliveries);
        $this->assertCount(3, $suppressedDeliveries);
        foreach ($deliveries as $record) {
            $this->assertSame(NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS->value, $record->category);
            $this->assertContains($record->status, ['sent', 'suppressed']);
            $this->assertStringContainsString('****@oceanviewflats.com', $record->recipientEmailMasked);
            $this->assertStringNotContainsString('cli_secret_token', $record->subject);
            $this->assertContains(
                $record->eventType,
                [ChannelSyncAlertEvaluator::EVENT_DEGRADED, ChannelSyncAlertEvaluator::EVENT_RECOVERED]
            );
        }
    }

    public function testNotificationExceptionDoesNotBreakCalendarCaching(): void
    {
        $throwingService = new class implements AdminNotificationServiceInterface {
            public function dispatch(
                NotificationCategory $category,
                string $eventType,
                string $dedupeKey,
                string $subject,
                string $htmlBody,
                array $headers = [],
                ?string $ledgerSubject = null,
                bool $force = false,
                bool $dryRun = false,
                ?int $cooldownSeconds = null,
                ?string $cooldownDedupePrefix = null,
                ?DateTimeImmutable $now = null
            ): AdminNotificationDispatchResult {
                throw new RuntimeException('Simulated DB outage during notification dispatch');
            }

            public function dispatchPerRecipient(
                NotificationCategory $category,
                string $eventType,
                string $dedupeKey,
                callable $messageBuilder,
                bool $force = false,
                bool $dryRun = false,
                bool $recordSuppressed = false,
                ?DateTimeImmutable $now = null
            ): AdminNotificationDispatchResult {
                throw new RuntimeException('Not used');
            }

            public function dispatchToRecipient(
                AdminNotificationRecipient $recipient,
                NotificationCategory $category,
                string $eventType,
                string $dedupeKey,
                string $subject,
                string $htmlBody,
                array $headers = [],
                ?string $ledgerSubject = null,
                bool $force = false,
                bool $dryRun = false,
                ?DateTimeImmutable $now = null
            ): AdminNotificationDispatchResult {
                throw new RuntimeException('Not used');
            }
        };

        $service = new InboundChannelSyncService(
            feedUrls: ['1606' => 'https://www.airbnb.com/calendar/ical/1606.ics'],
            cacheDir: $this->tempCacheDir,
            httpTransport: static fn (): array => ['statusCode' => 500, 'body' => 'Boom', 'error' => null],
            notificationService: $throwingService,
            clock: new DateTimeImmutable('2026-10-25 10:00:00', $this->bogotaTz)
        );

        // Must NOT throw; status must still be persisted atomically
        $result = $service->sync('1606', force: true, initiatedBy: 'cron');
        $this->assertTrue($result->getStatus()->isError());
        $this->assertSame(1, $result->getStatus()->getConsecutiveFailures());
        $this->assertSame(ChannelSyncStatus::ALERT_STATE_HEALTHY, $result->getStatus()->getAlertState());
        $this->assertNotNull($service->getStatus('1606'));
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runCommand(InboundChannelSyncService $syncService, DateTimeImmutable $now): array
    {
        $stdout = fopen('php://temp', 'w+');
        $stderr = fopen('php://temp', 'w+');
        $this->assertNotFalse($stdout);
        $this->assertNotFalse($stderr);

        $exitCode = SyncChannelsCommand::run(
            argv: ['scripts/sync-channels.php'],
            syncService: $syncService,
            stdout: $stdout,
            stderr: $stderr,
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            clock: $now
        );

        rewind($stdout);
        $outStr = (string) stream_get_contents($stdout);
        fclose($stdout);

        rewind($stderr);
        $errStr = (string) stream_get_contents($stderr);
        fclose($stderr);

        return ['exitCode' => $exitCode, 'stdout' => $outStr, 'stderr' => $errStr];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    private function readStatusJson(): array
    {
        $raw = (string) file_get_contents($this->tempCacheDir . '/' . InboundChannelSyncService::STATUS_FILENAME);
        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded);

        /** @var array<int|string, array<string, mixed>> $decoded */
        return $decoded;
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
