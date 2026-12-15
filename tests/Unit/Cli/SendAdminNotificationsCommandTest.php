<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Cli;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Cli\SendAdminNotificationsCommand;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Finance\ColombianStatutoryCalendar;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\OperationalExpense;
use OceanViewFlats\Domain\Finance\ParafiscalSettlement;
use OceanViewFlats\Domain\Finance\PdoOperationalExpenseRepository;
use OceanViewFlats\Domain\Finance\PdoParafiscalSettlementRepository;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Reservation\ChannelSyncResult;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertType;
use OceanViewFlats\Domain\Reservation\Dashboard\PdoOperationalAlertDismissalRepository;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncServiceInterface;
use OceanViewFlats\Domain\Reservation\MaintenanceBlock;
use OceanViewFlats\Domain\Reservation\PdoMaintenanceBlockRepository;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SendAdminNotificationsCommandTest extends TestCase
{
    private DateTimeZone $bogotaTz;
    private string $tempCacheDir;

    protected function setUp(): void
    {
        $this->bogotaTz = new DateTimeZone('America/Bogota');
        $this->tempCacheDir = sys_get_temp_dir() . '/ovf_notif_test_cache_' . bin2hex(random_bytes(4));
        mkdir($this->tempCacheDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempCacheDir)) {
            $files = glob($this->tempCacheDir . '/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
            @rmdir($this->tempCacheDir);
        }
    }

    /**
     * @param array<int, string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function executeCommand(
        array $args,
        ?PDO $pdo = null,
        ?EmailSenderInterface $emailSender = null,
        ?DateTimeImmutable $now = null,
        ?InboundChannelSyncServiceInterface $channelSyncService = null
    ): array {
        $argv = array_merge(['scripts/send-admin-notifications.php'], $args);
        $stdoutStream = fopen('php://temp', 'w+');
        $stderrStream = fopen('php://temp', 'w+');
        $this->assertNotFalse($stdoutStream);
        $this->assertNotFalse($stderrStream);

        $exitCode = SendAdminNotificationsCommand::run(
            argv: $argv,
            pdo: $pdo,
            emailSender: $emailSender,
            now: $now,
            stdout: $stdoutStream,
            stderr: $stderrStream,
            channelSyncService: $channelSyncService,
            cacheDir: $this->tempCacheDir
        );

        rewind($stdoutStream);
        $stdout = (string) stream_get_contents($stdoutStream);
        fclose($stdoutStream);

        rewind($stderrStream);
        $stderr = (string) stream_get_contents($stderrStream);
        fclose($stderrStream);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    public function testHelpAndArgumentValidation(): void
    {
        $help = $this->executeCommand(['--help']);
        $this->assertSame(0, $help['exitCode']);
        $this->assertStringContainsString('Scheduled Admin Notification Digest CLI', $help['stdout']);
        $this->assertStringContainsString('--type=<digest>', $help['stdout']);
        $this->assertStringContainsString('--dry-run', $help['stdout']);
        $this->assertStringContainsString('--force', $help['stdout']);
        $this->assertSame('', $help['stderr']);

        $missingType = $this->executeCommand([]);
        $this->assertSame(1, $missingType['exitCode']);
        $this->assertStringContainsString("Option '--type' is required", $missingType['stderr']);

        $badType = $this->executeCommand(['--type=invalid-digest']);
        $this->assertSame(1, $badType['exitCode']);
        $this->assertStringContainsString("Invalid value 'invalid-digest'", $badType['stderr']);

        $unknownFlag = $this->executeCommand(['--type=operational-digest', '--bogus']);
        $this->assertSame(1, $unknownFlag['exitCode']);
        $this->assertStringContainsString("Unrecognized option '--bogus'", $unknownFlag['stderr']);
    }

    public function testEndToEndOperationalDigestCoversMovementsDismissalsDryRunIdempotencyAndForce(): void
    {
        $pdo = $this->createSeededPdo();
        $now = new DateTimeImmutable('2026-06-15 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();
        $healthySync = $this->createStubChannelSync([
            '1606' => new ChannelSyncStatus('1606', ChannelSyncStatus::STATUS_HEALTHY, '2026-06-15T11:45:00+00:00', '2026-06-15T11:45:00+00:00', 200, 4),
            '1707' => new ChannelSyncStatus('1707', ChannelSyncStatus::STATUS_HEALTHY, '2026-06-15T11:45:00+00:00', '2026-06-15T11:45:00+00:00', 200, 2),
        ]);

        $reservationRepo = new PdoReservationRepository($pdo);
        // Today check-in with registry completed, raw phone, and door PIN
        $todayRes = Reservation::create(
            reservationUid: 'res-e2e-today',
            propertyId: '1707',
            guestName: 'Camila Torres',
            guestEmail: 'camila@example.com',
            guestPhone: '+573201114455',
            checkIn: '2026-06-15',
            checkOut: '2026-06-18',
            totalPrice: 1800000.0,
            status: ReservationStatus::CONFIRMED,
            registryCompleted: true,
            doorCode: '055123#'
        );
        $reservationRepo->save($todayRes);

        // Tomorrow check-in with incomplete registry (we will globally dismiss this alert)
        $dismissedRes = Reservation::create(
            reservationUid: 'res-e2e-dismissed',
            propertyId: '1606',
            guestName: 'Dismissed Alert Guest',
            guestEmail: 'dismissed@example.com',
            guestPhone: '+573159998877',
            checkIn: '2026-06-16',
            checkOut: '2026-06-19',
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED,
            registryCompleted: false
        );
        $reservationRepo->save($dismissedRes);

        // Day +4 outlook check-in
        $reservationRepo->save(Reservation::create(
            reservationUid: 'res-e2e-outlook',
            propertyId: '1707',
            guestName: 'Outlook Guest',
            guestEmail: 'outlook@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-06-19',
            checkOut: '2026-06-22',
            totalPrice: 1600000.0,
            status: ReservationStatus::CONFIRMED,
            registryCompleted: true
        ));

        // Tomorrow maintenance block
        $blockRepo = new PdoMaintenanceBlockRepository($pdo);
        $blockRepo->save(new MaintenanceBlock('1707', '2026-06-16', '2026-06-17', 'Elevator inspection hold'));

        // Globally dismiss the incomplete guest registry alert for res-e2e-dismissed
        $dismissalRepo = new PdoOperationalAlertDismissalRepository($pdo);
        $dismissalRepo->dismiss(
            alertId: AlertType::registryAlertId('res-e2e-dismissed'),
            alertType: AlertType::INCOMPLETE_GUEST_REGISTRY->value,
            propertyId: '1606',
            reservationUid: 'res-e2e-dismissed',
            dismissedBy: 1
        );

        $deliveryRepo = new PdoAdminNotificationDeliveryRepository($pdo);

        // 1. Dry-run evaluates cleanly without sending or persisting anything
        $dryRes = $this->executeCommand(
            ['--type=operational-digest', '--dry-run'],
            $pdo,
            $sender,
            $now,
            $healthySync
        );
        $this->assertSame(0, $dryRes['exitCode']);
        $this->assertSame('', $dryRes['stderr']);
        $this->assertStringContainsString('[DRY-RUN]', $dryRes['stdout']);
        $this->assertStringContainsString('would_send=3, suppressed=0, skipped_duplicate=0, failed=0', $dryRes['stdout']);
        $this->assertSame(0, $sender->count());
        $this->assertCount(0, $deliveryRepo->listRecent(50));

        // 2. Real scheduled run dispatches to 3 active operational admins
        $realRes = $this->executeCommand(
            ['--type=operational-digest'],
            $pdo,
            $sender,
            $now,
            $healthySync
        );
        $this->assertSame(0, $realRes['exitCode']);
        $this->assertStringContainsString('[OK]', $realRes['stdout']);
        $this->assertStringContainsString('sent=3, suppressed=0, skipped_duplicate=0, failed=0', $realRes['stdout']);
        $this->assertSame(3, $sender->count());

        $body = $sender->getSentMessages()[0]['htmlBody'];
        $this->assertStringContainsString('Camila Torres', $body);
        $this->assertStringContainsString('Elevator inspection hold', $body);
        $this->assertStringContainsString('Outlook Guest', $body);
        // Globally dismissed alert is excluded immediately
        $this->assertStringNotContainsString('Check-in Tomorrow: Guest Registry Required (Dismissed Alert Guest)', $body);
        // Strict ADR 0012 masking & zero door PINs
        $this->assertStringContainsString('****4455', $body);
        $this->assertStringNotContainsString('+573201114455', $body);
        $this->assertStringNotContainsString('055123#', $body);

        // 3. Duplicate cron run on the same COT date skips all 3 via operational_digest:2026-06-15 idempotency
        $dupRes = $this->executeCommand(
            ['--type=operational-digest'],
            $pdo,
            $sender,
            $now,
            $healthySync
        );
        $this->assertSame(0, $dupRes['exitCode']);
        $this->assertStringContainsString('sent=0, suppressed=0, skipped_duplicate=3, failed=0', $dupRes['stdout']);
        $this->assertSame(3, $sender->count());

        // 4. --force bypasses operational_digest:2026-06-15 idempotency and sends again
        $forceRes = $this->executeCommand(
            ['--type=operational-digest', '--force'],
            $pdo,
            $sender,
            $now,
            $healthySync
        );
        $this->assertSame(0, $forceRes['exitCode']);
        $this->assertStringContainsString('sent=3, suppressed=0, skipped_duplicate=0, failed=0', $forceRes['stdout']);
        $this->assertStringContainsString('operational_digest:2026-06-15:force:', $forceRes['stdout']);
        $this->assertSame(6, $sender->count());
    }

    public function testEndToEndParafiscalOnlyAlertSuppressesManagerViaRealFinancialEngine(): void
    {
        $pdo = $this->createSeededPdo();
        // Q1 2026 is closed on 2026-04-10 with an unsettled confirmed stay in Feb 2026; zero near-term movements
        $now = new DateTimeImmutable('2026-04-10 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();
        $healthySync = $this->createStubChannelSync([
            '1606' => new ChannelSyncStatus('1606', ChannelSyncStatus::STATUS_HEALTHY, '2026-04-10T11:45:00+00:00', '2026-04-10T11:45:00+00:00', 200, 0),
            '1707' => new ChannelSyncStatus('1707', ChannelSyncStatus::STATUS_HEALTHY, '2026-04-10T11:45:00+00:00', '2026-04-10T11:45:00+00:00', 200, 0),
        ]);

        $reservationRepo = new PdoReservationRepository($pdo);
        $reservationRepo->save(Reservation::create(
            reservationUid: 'res-q1-stay',
            propertyId: '1707',
            guestName: 'Q1 Guest',
            guestEmail: 'q1@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-02-10',
            checkOut: '2026-02-15',
            totalPrice: 2500000.0,
            status: ReservationStatus::CONFIRMED,
            registryCompleted: true
        ));

        $res = $this->executeCommand(
            ['--type=operational-digest'],
            $pdo,
            $sender,
            $now,
            $healthySync
        );

        $this->assertSame(0, $res['exitCode']);
        // Only superadmin & admin receive the digest; manager is suppressed!
        $this->assertStringContainsString('sent=2, suppressed=1, skipped_duplicate=0, failed=0', $res['stdout']);
        $this->assertSame(2, $sender->count());

        $sent = $sender->getSentMessages();
        $recipients = array_map(static fn (array $m): string => $m['to'], $sent);
        $this->assertSame(['super@oceanviewflats.com', 'admin@oceanviewflats.com'], $recipients);
        $this->assertStringContainsString('FONTUR', $sent[0]['htmlBody']);
        $this->assertStringContainsString('/financial-report?tab=legal#fontur-parafiscal-section', $sent[0]['htmlBody']);
    }

    public function testEndToEndGlobalDismissalSuppressesQuietDayWhenSoleTriggerAlertIsDismissed(): void
    {
        $pdo = $this->createSeededPdo();
        // Mid-Q1 date so no closed quarterly Parafiscal period exists yet
        $now = new DateTimeImmutable('2026-01-15 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();
        $healthySync = $this->createStubChannelSync([
            '1606' => new ChannelSyncStatus('1606', ChannelSyncStatus::STATUS_HEALTHY, '2026-01-15T11:45:00+00:00', '2026-01-15T11:45:00+00:00', 200, 0),
            '1707' => new ChannelSyncStatus('1707', ChannelSyncStatus::STATUS_HEALTHY, '2026-01-15T11:45:00+00:00', '2026-01-15T11:45:00+00:00', 200, 0),
        ]);

        // Reservation checking in on Day +3 (outside 48h movement window) with incomplete registry (INFO alert)
        $reservationRepo = new PdoReservationRepository($pdo);
        $reservationRepo->save(Reservation::create(
            reservationUid: 'res-only-alert',
            propertyId: '1606',
            guestName: 'Future Unregistered',
            guestEmail: 'future@example.com',
            guestPhone: '+573001119999',
            checkIn: '2026-01-18',
            checkOut: '2026-01-21',
            totalPrice: 1200000.0,
            status: ReservationStatus::CONFIRMED,
            registryCompleted: false
        ));

        // Globally dismiss that sole alert
        $dismissalRepo = new PdoOperationalAlertDismissalRepository($pdo);
        $dismissalRepo->dismiss(
            alertId: AlertType::registryAlertId('res-only-alert'),
            alertType: AlertType::INCOMPLETE_GUEST_REGISTRY->value,
            propertyId: '1606',
            reservationUid: 'res-only-alert',
            dismissedBy: 1
        );

        $res = $this->executeCommand(
            ['--type=operational-digest'],
            $pdo,
            $sender,
            $now,
            $healthySync
        );

        $this->assertSame(0, $res['exitCode']);
        $this->assertStringContainsString('sent=0, suppressed=3, skipped_duplicate=0, failed=0', $res['stdout']);
        $this->assertSame(0, $sender->count());
    }

    public function testEndToEndQuietDaySendsZeroEmails(): void
    {
        $pdo = $this->createSeededPdo();
        // Mid-Q1 date so no closed quarterly Parafiscal period exists yet
        $now = new DateTimeImmutable('2026-01-15 07:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();
        $healthySync = $this->createStubChannelSync([
            '1606' => new ChannelSyncStatus('1606', ChannelSyncStatus::STATUS_HEALTHY, '2026-01-15T11:45:00+00:00', '2026-01-15T11:45:00+00:00', 200, 0),
            '1707' => new ChannelSyncStatus('1707', ChannelSyncStatus::STATUS_HEALTHY, '2026-01-15T11:45:00+00:00', '2026-01-15T11:45:00+00:00', 200, 0),
        ]);

        $res = $this->executeCommand(
            ['--type=operational-digest'],
            $pdo,
            $sender,
            $now,
            $healthySync
        );

        $this->assertSame(0, $res['exitCode']);
        $this->assertStringContainsString('sent=0, suppressed=3, skipped_duplicate=0, failed=0', $res['stdout']);
        $this->assertSame(0, $sender->count());
    }

    public function testEndToEndMonthlyFinancialDigestCliCoversRbacDryRunIdempotencyForceAndComplianceSignals(): void
    {
        $pdo = $this->createSeededPdo();
        // April 1st, 2026 at 08:00 COT -> closes March 2026 (2026-03) and Q1 2026
        $now = new DateTimeImmutable('2026-04-01 08:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        $reservationRepo = new PdoReservationRepository($pdo);
        $expenseRepo = new PdoOperationalExpenseRepository($pdo);
        $parafiscalRepo = new PdoParafiscalSettlementRepository($pdo);

        // Closed-month (March 2026) priced stay + unpriced Airbnb stay
        $reservationRepo->save(Reservation::create(
            reservationUid: 'res-cli-mar-1707',
            propertyId: '1707',
            guestName: 'March Guest',
            guestEmail: 'march.guest@example.com',
            guestPhone: '+573101112233',
            checkIn: '2026-03-04',
            checkOut: '2026-03-09',
            totalPrice: 2500000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web',
            registryCompleted: true
        ));
        $reservationRepo->save(Reservation::create(
            reservationUid: 'res-cli-abnb-zero',
            propertyId: '1606',
            guestName: 'Zero Payout Airbnb',
            guestEmail: 'zero@example.com',
            guestPhone: '+573109998877',
            checkIn: '2026-03-14',
            checkOut: '2026-03-17',
            totalPrice: 0.0,
            status: ReservationStatus::CONFIRMED,
            source: 'airbnb',
            externalConfirmationCode: 'HMCLI0001',
            registryCompleted: true
        ));

        // Closed-month expense
        $expenseRepo->save(new OperationalExpense(
            propertyId: 'shared',
            category: ExpenseCategory::UTILITIES,
            title: 'Fiber Internet',
            amount: 200000.0,
            expenseDate: '2026-03-05'
        ));

        // Settle Q1 2026 for Property 1707 at an outdated amount to trigger Recalculation Variance,
        // while leaving Property 1606 unsettled (PENDING SETTLEMENT with 20-business-day countdown)
        $q1DueDate = ColombianStatutoryCalendar::calculateQuarterDueDate('2026-Q1');
        $parafiscalRepo->save(new ParafiscalSettlement(
            propertyId: '1707',
            periodKey: '2026-Q1',
            periodStart: '2026-01-01',
            periodEnd: '2026-04-01',
            dueDate: $q1DueDate,
            status: ParafiscalSettlement::STATUS_SETTLED,
            settledTaxableBase: 1000000.0,
            settledCalculatedAmount: 2500.0,
            settledAmount: 2500.0,
            paymentDate: '2026-04-01',
            referenceCode: 'FONTUR-CLI-1707'
        ));

        $deliveryRepo = new PdoAdminNotificationDeliveryRepository($pdo);

        // 1. --dry-run evaluates strictly 2 privileged recipients (superadmin + admin), sending 0 emails
        $dryRes = $this->executeCommand(
            ['--type=monthly-financial', '--dry-run'],
            $pdo,
            $sender,
            $now
        );
        $this->assertSame(0, $dryRes['exitCode'], 'stderr: ' . $dryRes['stderr']);
        $this->assertSame('', $dryRes['stderr']);
        $this->assertStringContainsString('[DRY-RUN]', $dryRes['stdout']);
        $this->assertStringContainsString('dedupe=monthly_financial:2026-03', $dryRes['stdout']);
        $this->assertStringContainsString('would_send=2, suppressed=0, skipped_duplicate=0, failed=0', $dryRes['stdout']);
        $this->assertSame(0, $sender->count());
        $this->assertCount(0, $deliveryRepo->listRecent(50));

        // 2. Real scheduled run dispatches exclusively to superadmin & admin (never manager or viewer)
        $realRes = $this->executeCommand(
            ['--type=monthly-financial'],
            $pdo,
            $sender,
            $now
        );
        $this->assertSame(0, $realRes['exitCode'], 'stderr: ' . $realRes['stderr']);
        $this->assertStringContainsString('[OK]', $realRes['stdout']);
        $this->assertStringContainsString('dedupe=monthly_financial:2026-03', $realRes['stdout']);
        $this->assertStringContainsString('sent=2, suppressed=0, skipped_duplicate=0, failed=0', $realRes['stdout']);
        $this->assertSame(2, $sender->count());

        $sent = $sender->getSentMessages();
        $recipients = array_map(static fn (array $m): string => $m['to'], $sent);
        $this->assertSame(['super@oceanviewflats.com', 'admin@oceanviewflats.com'], $recipients);

        $body = $sent[0]['htmlBody'];
        $this->assertStringContainsString('Monthly Financial Digest — March 2026', $body);
        $this->assertStringContainsString('$ 2.500.000 COP', $body);
        $this->assertStringContainsString('$ 200.000 COP', $body);
        $this->assertStringContainsString('res-cli-abnb-zero', $body);
        $this->assertStringContainsString('PENDING SETTLEMENT', $body);
        $this->assertStringContainsString('Recalculation Variance', $body);
        $this->assertStringContainsString($q1DueDate, $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/financial-report?period=2026-03', $body);
        $this->assertStringNotContainsString('march.guest@example.com', $body);

        // 3. Duplicate cron run skips both via monthly_financial:2026-03 idempotency
        $dupRes = $this->executeCommand(
            ['--type=monthly-financial'],
            $pdo,
            $sender,
            $now
        );
        $this->assertSame(0, $dupRes['exitCode']);
        $this->assertStringContainsString('sent=0, suppressed=0, skipped_duplicate=2, failed=0', $dupRes['stdout']);
        $this->assertSame(2, $sender->count());

        // 4. --force bypasses monthly_financial:2026-03 idempotency with a distinct forced key
        $forceRes = $this->executeCommand(
            ['--type=monthly-financial', '--force'],
            $pdo,
            $sender,
            $now
        );
        $this->assertSame(0, $forceRes['exitCode']);
        $this->assertStringContainsString('sent=2, suppressed=0, skipped_duplicate=0, failed=0', $forceRes['stdout']);
        $this->assertStringContainsString('monthly_financial:2026-03:force:', $forceRes['stdout']);
        $this->assertSame(4, $sender->count());
    }

    public function testCliSubprocessSmokeTestWithSqliteHookAndSapiGuard(): void
    {
        $tmpDb = tempnam(sys_get_temp_dir(), 'ovf_notif_cli_');
        $this->assertNotFalse($tmpDb);

        try {
            $pdo = new PDO('sqlite:' . $tmpDb);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            MigrationRunner::run($pdo, 'sqlite_test');
            $pdo->exec("
                INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
                VALUES (1, 'ops@oceanviewflats.com', 'hash', 'Ops Lead', 'admin', 1);
            ");

            // Seed a check-in today (in America/Bogota) so the subprocess run triggers a digest
            $todayBogota = (new DateTimeImmutable('now', $this->bogotaTz))->format('Y-m-d');
            $checkOutBogota = (new DateTimeImmutable('now', $this->bogotaTz))->modify('+2 days')->format('Y-m-d');
            $repo = new PdoReservationRepository($pdo);
            $repo->save(Reservation::create(
                reservationUid: 'res-subproc-digest',
                propertyId: '1707',
                guestName: 'Subprocess Guest',
                guestEmail: 'subproc@example.com',
                guestPhone: '+573001234567',
                checkIn: $todayBogota,
                checkOut: $checkOutBogota,
                totalPrice: 900000.0,
                status: ReservationStatus::CONFIRMED,
                registryCompleted: true,
                doorCode: '011223#'
            ));
            unset($pdo);

            $projectRoot = dirname(__DIR__, 3);
            $scriptPath = $projectRoot . '/scripts/send-admin-notifications.php';
            $env = array_merge($_ENV, [
                'OVF_TEST_SQLITE_DB' => $tmpDb,
                'APP_ENV' => 'testing',
            ]);

            // 1. Dry-run subprocess exits 0 and prints would_send=1
            $dryRun = $this->runSubprocess(['php', $scriptPath, '--type=operational-digest', '--dry-run'], $projectRoot, $env);
            $this->assertSame(0, $dryRun['exitCode'], 'stderr: ' . $dryRun['stderr']);
            $this->assertStringContainsString('[DRY-RUN]', $dryRun['stdout']);
            $this->assertStringContainsString('would_send=1', $dryRun['stdout']);

            // 2. Real subprocess run exits 0 and marks sent=1
            $realRun = $this->runSubprocess(['php', $scriptPath, '--type=operational-digest'], $projectRoot, $env);
            $this->assertSame(0, $realRun['exitCode'], 'stderr: ' . $realRun['stderr']);
            $this->assertStringContainsString('[OK]', $realRun['stdout']);
            $this->assertStringContainsString('sent=1', $realRun['stdout']);

            // 2b. Monthly Financial Digest subprocess dry-run & real run exit 0
            $finDry = $this->runSubprocess(['php', $scriptPath, '--type=monthly-financial', '--dry-run'], $projectRoot, $env);
            $this->assertSame(0, $finDry['exitCode'], 'stderr: ' . $finDry['stderr']);
            $this->assertStringContainsString('[DRY-RUN]', $finDry['stdout']);
            $this->assertStringContainsString('type=monthly-financial', $finDry['stdout']);
            $this->assertStringContainsString('would_send=1', $finDry['stdout']);

            $finReal = $this->runSubprocess(['php', $scriptPath, '--type=monthly-financial'], $projectRoot, $env);
            $this->assertSame(0, $finReal['exitCode'], 'stderr: ' . $finReal['stderr']);
            $this->assertStringContainsString('[OK]', $finReal['stdout']);
            $this->assertStringContainsString('sent=1', $finReal['stdout']);

            // 3. Invalid argument exits 1
            $missingArg = $this->runSubprocess(['php', $scriptPath], $projectRoot, $env);
            $this->assertSame(1, $missingArg['exitCode']);
            $this->assertStringContainsString("Option '--type' is required", $missingArg['stderr']);

            // 4. CLI SAPI guard rejects non-CLI execution with exit 1
            $sapiRejected = $this->runSubprocess(
                ['php', '-r', '$_SERVER["PHP_SAPI_OVERRIDE"] = "fpm-fcgi"; require ' . var_export($scriptPath, true) . ';'],
                $projectRoot,
                $env
            );
            $this->assertSame(1, $sapiRejected['exitCode']);
            $this->assertStringContainsString('This script must be run from the command line.', $sapiRejected['stdout']);
        } finally {
            if (is_file($tmpDb)) {
                @unlink($tmpDb);
            }
        }
    }

    /**
     * @param list<string> $cmd
     * @param array<string, mixed> $env
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runSubprocess(array $cmd, string $cwd, array $env): array
    {
        $cleanEnv = [];
        foreach ($env as $key => $val) {
            if (is_string($val) || is_int($val) || is_float($val)) {
                $cleanEnv[(string) $key] = (string) $val;
            }
        }

        $process = proc_open(
            $cmd,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $cwd,
            $cleanEnv
        );

        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    private function createSeededPdo(): PDO
    {
        $pdo = StrictMysqlPdo::sqliteMemory();
        MigrationRunner::run($pdo, 'memory_db');
        $pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Super Admin', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Primary Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Ops Manager', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Readonly Viewer', 'viewer', 1);
        ");

        return $pdo;
    }

    /**
     * @param array<string|int, ChannelSyncStatus> $statuses
     */
    private function createStubChannelSync(array $statuses): InboundChannelSyncServiceInterface
    {
        return new class($statuses) implements InboundChannelSyncServiceInterface {
            /**
             * @param array<string|int, ChannelSyncStatus> $statuses
             */
            public function __construct(private readonly array $statuses)
            {
            }

            public function sync(string $propertyId, bool $force = false, string $initiatedBy = 'system'): ChannelSyncResult
            {
                throw new RuntimeException('Not used');
            }

            public function syncAll(bool $force = false, string $initiatedBy = 'system'): array
            {
                throw new RuntimeException('Not used');
            }

            public function getStatus(string $propertyId): ?ChannelSyncStatus
            {
                return $this->statuses[$propertyId] ?? null;
            }

            public function getAllStatuses(): array
            {
                return $this->statuses;
            }

            public function getFeedUrls(): array
            {
                return [];
            }

            public function parseIcalToBlockedNights(string $icalContent): array
            {
                return [];
            }

            public function isCacheStale(string $propertyId, int $maxAgeSeconds = 900): bool
            {
                return false;
            }

            public function hasCacheFile(string $propertyId): bool
            {
                return false;
            }

            public function getCachedNights(string $propertyId): ?array
            {
                return null;
            }
        };
    }
}
