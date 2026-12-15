<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Cli;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OceanViewFlats\Admin\Config\ConfigPathResolver;
use OceanViewFlats\Admin\Repository\AdminCalendarBlockRepository;
use OceanViewFlats\Admin\Repository\AdminRateRepository;
use OceanViewFlats\Admin\Repository\AdminReservationRepository;
use OceanViewFlats\Admin\Service\DashboardQueryService;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Finance\FinancialReportEngine;
use OceanViewFlats\Domain\Finance\FinancialReportEngineInterface;
use OceanViewFlats\Domain\Finance\PdoOperationalExpenseRepository;
use OceanViewFlats\Domain\Finance\PdoParafiscalSettlementRepository;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Fulfillment\PdoCondominiumClearanceRepository;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatchResult;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipientResolver;
use OceanViewFlats\Domain\Notifications\MonthlyFinancialDigestEmailRenderer;
use OceanViewFlats\Domain\Notifications\MonthlyFinancialDigestService;
use OceanViewFlats\Domain\Notifications\OperationalDigestEmailRenderer;
use OceanViewFlats\Domain\Notifications\OperationalDigestService;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Domain\Quote\CsvRateSource;
use OceanViewFlats\Domain\Quote\PdoRateSource;
use OceanViewFlats\Domain\Quote\PropertyRatesConfig;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardQueryServiceInterface;
use OceanViewFlats\Domain\Reservation\Dashboard\PdoOperationalAlertDismissalRepository;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncService;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncServiceInterface;
use OceanViewFlats\Domain\Reservation\PdoMaintenanceBlockRepository;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\ReservationLedger;
use OceanViewFlats\Domain\Reservation\Search\PdoReservationSearchAdapter;
use OceanViewFlats\Domain\Support\AppEnvironment;
use OceanViewFlats\Domain\Support\EnvLoader;
use PDO;
use Throwable;

/**
 * Unified scheduled CLI runner for Admin Notification Digests (ADR 0017).
 *
 * Designed for cPanel Pattern A cron jobs evaluating all business windows in America/Bogota (COT):
 * - `--type=operational-digest` (daily 07:00 COT)
 * - `--type=monthly-financial`  (1st of month 08:00 COT)
 *
 * Usage:
 *   php scripts/send-admin-notifications.php --type=operational-digest [--dry-run] [--force] [--help]
 *   php scripts/send-admin-notifications.php --type=monthly-financial [--dry-run] [--force] [--help]
 */
final class SendAdminNotificationsCommand
{
    public const TYPE_OPERATIONAL_DIGEST = 'operational-digest';
    public const TYPE_MONTHLY_FINANCIAL = 'monthly-financial';

    /** @var list<string> */
    public const SUPPORTED_TYPES = [
        self::TYPE_OPERATIONAL_DIGEST,
        self::TYPE_MONTHLY_FINANCIAL,
    ];

    /**
     * Executes the scheduled Admin Notification digest CLI command.
     *
     * @param array<int, string> $argv
     * @param mixed $stdout Stream resource or null for STDOUT
     * @param mixed $stderr Stream resource or null for STDERR
     * @return int Shell exit code (0 on success, 1 on argument/runtime/delivery error)
     */
    public static function run(
        array $argv,
        ?PDO $pdo = null,
        ?EmailSenderInterface $emailSender = null,
        ?DateTimeImmutable $now = null,
        mixed $stdout = null,
        mixed $stderr = null,
        ?DashboardQueryServiceInterface $dashboardQueryService = null,
        ?FinancialReportEngineInterface $financialReportEngine = null,
        ?InboundChannelSyncServiceInterface $channelSyncService = null,
        ?string $fallbackEmail = null,
        ?string $adminBaseUrl = null,
        ?string $cacheDir = null
    ): int {
        $out = is_resource($stdout) ? $stdout : (defined('STDOUT') ? STDOUT : fopen('php://stdout', 'w'));
        $err = is_resource($stderr) ? $stderr : (defined('STDERR') ? STDERR : fopen('php://stderr', 'w'));

        try {
            $parsed = self::parseArguments($argv);
        } catch (InvalidArgumentException $e) {
            self::writeStream($err, 'Error: ' . $e->getMessage() . "\n");
            self::writeStream($err, "Run with --help for usage information.\n");
            return 1;
        }

        if ($parsed['help']) {
            self::printHelp($out);
            return 0;
        }

        $type = $parsed['type'];
        if ($type === null) {
            self::writeStream($err, "Error: Option '--type' is required (supported: " . implode(', ', self::SUPPORTED_TYPES) . ").\n");
            self::writeStream($err, "Run with --help for usage information.\n");
            return 1;
        }

        $dryRun = $parsed['dry_run'];
        $force = $parsed['force'];
        $effectiveNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))
            ->setTimezone(new DateTimeZone('America/Bogota'));

        try {
            $activePdo = $pdo ?? self::resolveDefaultPdo();
            $activeEmailSender = $emailSender ?? self::resolveDefaultEmailSender();
            $resolvedAdminBaseUrl = self::resolveAdminBaseUrl($adminBaseUrl);

            $preferenceRepo = new PdoAdminNotificationPreferenceRepository($activePdo);
            $deliveryRepo = new PdoAdminNotificationDeliveryRepository($activePdo);
            $recipientResolver = new AdminNotificationRecipientResolver($preferenceRepo, $fallbackEmail);
            $dispatcher = new AdminNotificationDispatcher(
                recipientResolver: $recipientResolver,
                deliveryRepository: $deliveryRepo,
                emailSender: $activeEmailSender,
                now: $effectiveNow
            );

            $result = match ($type) {
                self::TYPE_OPERATIONAL_DIGEST => self::runOperationalDigest(
                    pdo: $activePdo,
                    dispatcher: $dispatcher,
                    recipientResolver: $recipientResolver,
                    deliveryRepo: $deliveryRepo,
                    adminBaseUrl: $resolvedAdminBaseUrl,
                    force: $force,
                    dryRun: $dryRun,
                    now: $effectiveNow,
                    dashboardQueryService: $dashboardQueryService,
                    financialReportEngine: $financialReportEngine,
                    channelSyncService: $channelSyncService,
                    cacheDir: $cacheDir
                ),
                self::TYPE_MONTHLY_FINANCIAL => self::runMonthlyFinancialDigest(
                    pdo: $activePdo,
                    dispatcher: $dispatcher,
                    adminBaseUrl: $resolvedAdminBaseUrl,
                    force: $force,
                    dryRun: $dryRun,
                    now: $effectiveNow,
                    financialReportEngine: $financialReportEngine
                ),
                default => throw new InvalidArgumentException("Unsupported digest type '{$type}'."),
            };
        } catch (Throwable $e) {
            self::writeStream($err, '[ERROR] Admin Notification Digest Failed: ' . $e->getMessage() . "\n");
            return 1;
        }

        self::renderDispatchSummary($type, $effectiveNow, $result, $out);

        return (!$dryRun && $result->hasFailures()) ? 1 : 0;
    }

    /**
     * Parses CLI arguments into structured options.
     *
     * @param array<int, string> $argv
     * @return array{help: bool, type: ?string, dry_run: bool, force: bool}
     * @throws InvalidArgumentException On invalid option, unknown type, or unexpected argument
     */
    public static function parseArguments(array $argv): array
    {
        $help = false;
        $type = null;
        $dryRun = false;
        $force = false;

        $count = count($argv);
        $start = (isset($argv[0]) && !str_starts_with($argv[0], '-')) ? 1 : 0;

        for ($i = $start; $i < $count; $i++) {
            $arg = trim($argv[$i]);
            if ($arg === '') {
                continue;
            }

            if ($arg === '--help' || $arg === '-h') {
                $help = true;
                continue;
            }

            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($arg === '--force' || $arg === '-f') {
                $force = true;
                continue;
            }

            if (str_starts_with($arg, '--type=')) {
                $type = self::validateType(trim(substr($arg, 7)), '--type');
                continue;
            }

            if (str_starts_with($arg, '-t=')) {
                $type = self::validateType(trim(substr($arg, 3)), '-t');
                continue;
            }

            if ($arg === '--type' || $arg === '-t') {
                if ($i + 1 >= $count || str_starts_with($argv[$i + 1], '-')) {
                    throw new InvalidArgumentException(
                        "Option '{$arg}' requires a digest type (" . implode('|', self::SUPPORTED_TYPES) . ').'
                    );
                }
                $i++;
                $type = self::validateType(trim($argv[$i]), $arg);
                continue;
            }

            if (str_starts_with($arg, '-')) {
                throw new InvalidArgumentException("Unrecognized option '{$arg}'.");
            }

            throw new InvalidArgumentException("Unexpected argument '{$arg}'.");
        }

        return [
            'help' => $help,
            'type' => $type,
            'dry_run' => $dryRun,
            'force' => $force,
        ];
    }

    public static function printHelp(mixed $out): void
    {
        $help = <<<HELP
OceanViewFlats - Scheduled Admin Notification Digest CLI (ADR 0017)

Usage:
  php scripts/send-admin-notifications.php --type=<digest> [options]

Options:
  -t, --type=<digest>   Digest type to execute (required):
                          operational-digest  Daily 07:00 COT operational briefing
                          monthly-financial   Monthly 1st 08:00 COT financial executive digest
      --dry-run         Evaluate recipients, triggers, and subjects without sending emails
                        or writing delivery ledger rows
  -f, --force           Bypass period idempotency (e.g. operational_digest:YYYY-MM-DD)
                        for deliberate manual re-runs
  -h, --help            Display this help message

Examples:
  # Scheduled daily Operational Digest (07:00 COT)
  php scripts/send-admin-notifications.php --type=operational-digest

  # Scheduled Monthly Financial Digest (1st of month, 08:00 COT)
  php scripts/send-admin-notifications.php --type=monthly-financial

  # Preview today's Operational Digest or closed-month Financial Digest without sending emails
  php scripts/send-admin-notifications.php --type=operational-digest --dry-run
  php scripts/send-admin-notifications.php --type=monthly-financial --dry-run

  # Force a deliberate manual re-send bypassing period idempotency lock
  php scripts/send-admin-notifications.php --type=operational-digest --force
  php scripts/send-admin-notifications.php --type=monthly-financial --force

HELP;

        self::writeStream($out, $help);
    }

    private static function runOperationalDigest(
        PDO $pdo,
        AdminNotificationDispatcher $dispatcher,
        AdminNotificationRecipientResolver $recipientResolver,
        AdminNotificationDeliveryRepositoryInterface $deliveryRepo,
        string $adminBaseUrl,
        bool $force,
        bool $dryRun,
        DateTimeImmutable $now,
        ?DashboardQueryServiceInterface $dashboardQueryService = null,
        ?FinancialReportEngineInterface $financialReportEngine = null,
        ?InboundChannelSyncServiceInterface $channelSyncService = null,
        ?string $cacheDir = null
    ): AdminNotificationDispatchResult {
        $activeDashboardService = $dashboardQueryService ?? self::buildDefaultDashboardQueryService(
            pdo: $pdo,
            financialReportEngine: $financialReportEngine,
            channelSyncService: $channelSyncService,
            cacheDir: $cacheDir
        );

        $digestService = new OperationalDigestService(
            dashboardQueryService: $activeDashboardService,
            notificationService: $dispatcher,
            recipientResolver: $recipientResolver,
            deliveryRepository: $deliveryRepo,
            renderer: new OperationalDigestEmailRenderer($adminBaseUrl)
        );

        return $digestService->dispatch(
            force: $force,
            dryRun: $dryRun,
            now: $now
        );
    }

    /**
     * Evaluates and dispatches the Monthly Financial Digest (`monthly_financial:YYYY-MM`)
     * exclusively to active privileged Admin Users (`superadmin` and `admin`).
     */
    private static function runMonthlyFinancialDigest(
        PDO $pdo,
        AdminNotificationDispatcher $dispatcher,
        string $adminBaseUrl,
        bool $force,
        bool $dryRun,
        DateTimeImmutable $now,
        ?FinancialReportEngineInterface $financialReportEngine = null
    ): AdminNotificationDispatchResult {
        $activeFinancialEngine = $financialReportEngine ?? self::buildDefaultFinancialReportEngine($pdo);

        $digestService = new MonthlyFinancialDigestService(
            financialReportEngine: $activeFinancialEngine,
            notificationService: $dispatcher,
            renderer: new MonthlyFinancialDigestEmailRenderer($adminBaseUrl)
        );

        return $digestService->dispatch(
            force: $force,
            dryRun: $dryRun,
            now: $now
        );
    }

    private static function buildDefaultFinancialReportEngine(
        PDO $pdo,
        ?PdoReservationRepository $reservationRepo = null,
        ?PdoMaintenanceBlockRepository $calendarBlockRepo = null,
        ?PropertyRatesConfig $ratesConfig = null
    ): FinancialReportEngineInterface {
        return new FinancialReportEngine(
            reservationRepository: $reservationRepo ?? new PdoReservationRepository($pdo),
            maintenanceBlockSource: $calendarBlockRepo ?? new PdoMaintenanceBlockRepository($pdo),
            expenseRepository: new PdoOperationalExpenseRepository($pdo),
            ratesConfig: $ratesConfig ?? PropertyRatesConfig::createDefault(),
            parafiscalRepository: new PdoParafiscalSettlementRepository($pdo)
        );
    }

    private static function buildDefaultDashboardQueryService(
        PDO $pdo,
        ?FinancialReportEngineInterface $financialReportEngine = null,
        ?InboundChannelSyncServiceInterface $channelSyncService = null,
        ?string $cacheDir = null
    ): DashboardQueryServiceInterface {
        $ratesConfig = PropertyRatesConfig::createDefault();
        $csvRateSource = new CsvRateSource();
        $rateRepo = new PdoRateSource($pdo, $csvRateSource);

        $reservationRepo = new PdoReservationRepository($pdo);
        $reservationSearch = new PdoReservationSearchAdapter($pdo);
        $calendarBlockRepo = new PdoMaintenanceBlockRepository($pdo);
        $ledger = ReservationLedger::createDefault(
            pdo: $pdo,
            cacheDir: $cacheDir,
            maintenanceBlockSource: $calendarBlockRepo,
            repository: $reservationRepo
        );
        $clearanceRepo = new PdoCondominiumClearanceRepository($pdo);
        $dismissalRepo = new PdoOperationalAlertDismissalRepository($pdo);

        $activeFinancialEngine = $financialReportEngine ?? self::buildDefaultFinancialReportEngine(
            pdo: $pdo,
            reservationRepo: $reservationRepo,
            calendarBlockRepo: $calendarBlockRepo,
            ratesConfig: $ratesConfig
        );

        $activeChannelSync = $channelSyncService ?? InboundChannelSyncService::createDefault(cacheDir: $cacheDir);

        return new DashboardQueryService(
            reservationRepo: new AdminReservationRepository($pdo, $reservationSearch, $reservationRepo),
            calendarBlockRepo: new AdminCalendarBlockRepository($calendarBlockRepo),
            rateRepo: new AdminRateRepository($pdo, $ratesConfig, $rateRepo),
            channelSyncService: $activeChannelSync,
            ledger: $ledger,
            clearanceRepo: $clearanceRepo,
            dismissalRepo: $dismissalRepo,
            ratesConfig: $ratesConfig,
            financialReportEngine: $activeFinancialEngine
        );
    }

    private static function renderDispatchSummary(
        string $type,
        DateTimeImmutable $now,
        AdminNotificationDispatchResult $result,
        mixed $out
    ): void {
        $dateStr = $now->format('Y-m-d');
        if ($result->dryRun) {
            $header = sprintf(
                "[DRY-RUN] Admin Notification Digest (type=%s, date=%s, dedupe=%s)\n",
                $type,
                $dateStr,
                $result->dedupeKey
            );
        } elseif ($result->hasFailures()) {
            $header = sprintf(
                "[ERROR] Admin Notification Digest Completed with Failures (type=%s, date=%s, dedupe=%s)\n",
                $type,
                $dateStr,
                $result->dedupeKey
            );
        } else {
            $header = sprintf(
                "[OK] Admin Notification Digest Completed (type=%s, date=%s, dedupe=%s)\n",
                $type,
                $dateStr,
                $result->dedupeKey
            );
        }

        self::writeStream($out, $header);

        if ($result->dryRun) {
            $wouldSendCount = 0;
            foreach ($result->recipientOutcomes as $outcome) {
                if ($outcome['status'] === 'would_send') {
                    $wouldSendCount++;
                }
            }
            self::writeStream(
                $out,
                sprintf(
                    "Summary: would_send=%d, suppressed=%d, skipped_duplicate=%d, failed=%d\n",
                    $wouldSendCount,
                    $result->suppressedCount,
                    $result->skippedDuplicateCount,
                    $result->failedCount
                )
            );
        } else {
            self::writeStream(
                $out,
                sprintf(
                    "Summary: sent=%d, suppressed=%d, skipped_duplicate=%d, failed=%d\n",
                    $result->sentCount,
                    $result->suppressedCount,
                    $result->skippedDuplicateCount,
                    $result->failedCount
                )
            );
        }

        if ($result->recipientOutcomes === []) {
            self::writeStream($out, " - No eligible recipients matched.\n");
            return;
        }

        foreach ($result->recipientOutcomes as $outcome) {
            $detail = '';
            if ($outcome['subject'] !== null && $outcome['subject'] !== '') {
                $detail = ' — ' . $outcome['subject'];
            } elseif ($outcome['error'] !== null && $outcome['error'] !== '') {
                $detail = ' (' . $outcome['error'] . ')';
            } elseif ($outcome['reason'] !== null && $outcome['reason'] !== '') {
                $detail = ' (' . $outcome['reason'] . ')';
            }

            self::writeStream(
                $out,
                sprintf(
                    " - %s (%s): %s%s\n",
                    $outcome['recipient_scope'],
                    $outcome['email_masked'],
                    $outcome['status'],
                    $detail
                )
            );
        }
    }

    private static function validateType(string $value, string $optionName): string
    {
        $normalized = strtolower(trim($value));
        if ($normalized === '' || !in_array($normalized, self::SUPPORTED_TYPES, true)) {
            throw new InvalidArgumentException(sprintf(
                "Invalid value '%s' for option '%s'. Supported types: %s.",
                $value,
                $optionName,
                implode(', ', self::SUPPORTED_TYPES)
            ));
        }

        return $normalized;
    }

    private static function resolveDefaultPdo(): PDO
    {
        $sqliteTestDb = $_ENV['OVF_TEST_SQLITE_DB'] ?? $_SERVER['OVF_TEST_SQLITE_DB'] ?? getenv('OVF_TEST_SQLITE_DB');
        if (is_string($sqliteTestDb) && $sqliteTestDb !== '') {
            $pdo = new PDO('sqlite:' . $sqliteTestDb);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            return $pdo;
        }

        $root = getenv('OVF_CONFIG_ROOT') ?: dirname(__DIR__, 3);
        EnvLoader::load($root);

        $configPath = ConfigPathResolver::resolveConfigPath($root);
        /** @var mixed $config */
        $config = require $configPath;
        $dbConfig = is_array($config) && isset($config['db']) && is_array($config['db']) ? $config['db'] : [];

        return MigrationRunner::connect($dbConfig);
    }

    private static function resolveDefaultEmailSender(): EmailSenderInterface
    {
        return AppEnvironment::isNonProduction(allowPhpUnit: false)
            ? new MaskedLogEmailSender()
            : new PhpMailSender();
    }

    private static function resolveAdminBaseUrl(?string $explicitBaseUrl): string
    {
        $candidates = [
            $explicitBaseUrl,
            $_ENV['ADMIN_BASE_URL'] ?? null,
            $_SERVER['ADMIN_BASE_URL'] ?? null,
            getenv('ADMIN_BASE_URL') ?: null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return rtrim(trim($candidate), '/');
            }
        }

        return OperationalDigestEmailRenderer::DEFAULT_ADMIN_BASE_URL;
    }

    private static function writeStream(mixed $stream, string $data): void
    {
        if (is_resource($stream)) {
            fwrite($stream, $data);
        } else {
            echo $data;
        }
    }
}
