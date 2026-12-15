<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation\Cli;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Notifications\ChannelSyncAlertEvaluator;
use OceanViewFlats\Domain\Reservation\ChannelSyncResult;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncService;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncServiceInterface;
use OceanViewFlats\Domain\Support\AppEnvironment;
use OceanViewFlats\Domain\Support\EnvLoader;
use OceanViewFlats\Domain\Support\PathResolver;
use PDO;
use Throwable;

/**
 * Command-line runner for inbound channel synchronization (ADR 0002).
 *
 * Supports invocation via cPanel 15-minute cron jobs or manual CLI administration,
 * providing structured summaries, cooldown bypass (--force), and per-property scoping (--property).
 */
final class SyncChannelsCommand
{
    public const SOURCE_CRON = 'cron';

    /**
     * Executes the CLI synchronization command.
     *
     * @param array<int, string> $argv
     * @param ?InboundChannelSyncServiceInterface $syncService
     * @param mixed $stdout Stream resource or null for STDOUT
     * @param mixed $stderr Stream resource or null for STDERR
     * @param ?AdminNotificationServiceInterface $notificationService Optional Admin Notification port override
     * @param ?PDO $pdo Optional PDO connection used to build AdminNotificationDispatcher when $notificationService is omitted
     * @param ?EmailSenderInterface $emailSender Optional email transport used with $pdo or default DB bootstrap
     * @param (callable(): DateTimeImmutable)|DateTimeImmutable|null $clock Optional deterministic clock for timestamps & cooldowns
     * @return int Shell exit code (0 on success or degraded with retained cache, 1 on error)
     */
    public static function run(
        array $argv,
        ?InboundChannelSyncServiceInterface $syncService = null,
        mixed $stdout = null,
        mixed $stderr = null,
        ?AdminNotificationServiceInterface $notificationService = null,
        ?PDO $pdo = null,
        ?EmailSenderInterface $emailSender = null,
        DateTimeImmutable|callable|null $clock = null,
    ): int {
        $out = is_resource($stdout) ? $stdout : (defined('STDOUT') ? STDOUT : fopen('php://stdout', 'w'));
        $err = is_resource($stderr) ? $stderr : (defined('STDERR') ? STDERR : fopen('php://stderr', 'w'));

        try {
            $parsed = self::parseArguments($argv);
        } catch (InvalidArgumentException $e) {
            self::writeStream($err, "Error: " . $e->getMessage() . "\n");
            self::writeStream($err, "Run with --help for usage information.\n");
            return 1;
        }

        if ($parsed['help']) {
            self::printHelp($out);
            return 0;
        }

        try {
            $service = $syncService ?? InboundChannelSyncService::createDefault(clock: $clock);
        } catch (Throwable $e) {
            self::writeStream($err, "[ERROR] Failed to initialize synchronization service: " . $e->getMessage() . "\n");
            return 1;
        }

        $property = $parsed['property'];
        $force = $parsed['force'];

        // Validate property if specified and service exposes configured feed URLs
        if ($property !== null) {
            /** @var array<string|int, string> $feedUrls */
            $feedUrls = $service->getFeedUrls();
            if (!empty($feedUrls) && !array_key_exists($property, $feedUrls)) {
                $configured = implode(', ', array_map('strval', array_keys($feedUrls)));
                self::writeStream(
                    $err,
                    "Error: Unknown property '{$property}'. Configured properties: {$configured}.\n"
                );
                return 1;
            }
        }

        // Resolve optional Admin Notification port (ADR 0017) without blocking iCal sync on DB outages
        $effectiveNotificationService = $notificationService;
        if ($effectiveNotificationService === null && $pdo !== null) {
            $effectiveNotificationService = AdminNotificationDispatcher::createDefault(
                pdo: $pdo,
                emailSender: $emailSender ?? self::resolveDefaultEmailSender(),
                fallbackEmail: self::resolveFallbackEmail(),
                now: self::resolveClockInstant($clock),
            );
        } elseif ($effectiveNotificationService === null && $syncService === null) {
            $effectiveNotificationService = self::resolveDefaultNotificationService($emailSender, $clock);
        }

        $externalAlertEvaluator = null;
        /** @var array<string, string> $previousAlertStates */
        $previousAlertStates = [];

        if ($effectiveNotificationService !== null) {
            if ($service instanceof InboundChannelSyncService) {
                if (!$service->hasAlertEvaluator()) {
                    $service = $service->withAlertHook($effectiveNotificationService, $clock);
                }
            } else {
                $externalAlertEvaluator = new ChannelSyncAlertEvaluator($effectiveNotificationService);
                $propertiesToInspect = $property !== null
                    ? [$property]
                    : array_map('strval', array_keys($service->getFeedUrls()));
                foreach ($propertiesToInspect as $propKey) {
                    $previousAlertStates[$propKey] = $service->getStatus($propKey)?->getAlertState()
                        ?? ChannelSyncStatus::ALERT_STATE_HEALTHY;
                }
            }
        }

        /** @var array<string|int, ChannelSyncResult> $results */
        $results = [];

        try {
            if ($property !== null) {
                $results[$property] = $service->sync($property, $force, self::SOURCE_CRON);
            } else {
                $results = $service->syncAll($force, self::SOURCE_CRON);
            }
        } catch (InvalidArgumentException $e) {
            self::writeStream($err, "Error: " . $e->getMessage() . "\n");
            return 1;
        } catch (Throwable $e) {
            self::writeStream($err, "[ERROR] Fatal synchronization error: " . $e->getMessage() . "\n");
            return 1;
        }

        if ($externalAlertEvaluator !== null) {
            $evaluationTime = self::resolveClockInstant($clock) ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
            foreach ($results as $propId => $result) {
                if ($result->wasSkippedDueToCooldown()) {
                    continue;
                }
                $propKey = (string) $propId;
                $previousState = $previousAlertStates[$propKey] ?? ChannelSyncStatus::ALERT_STATE_HEALTHY;
                $externalAlertEvaluator->evaluateAndNotify($result->getStatus(), $previousState, $evaluationTime);
            }
        }

        return self::renderSummary($results, $out);
    }

    /**
     * Parses CLI arguments into structured options.
     *
     * @param array<int, string> $argv
     * @return array{help: bool, force: bool, property: ?string}
     * @throws InvalidArgumentException On invalid option or missing argument value
     */
    public static function parseArguments(array $argv): array
    {
        $help = false;
        $force = false;
        $property = null;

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

            if ($arg === '--force' || $arg === '-f') {
                $force = true;
                continue;
            }

            if (str_starts_with($arg, '--property=')) {
                $val = trim(substr($arg, 11));
                if ($val === '') {
                    throw new InvalidArgumentException("Option '--property' requires a non-empty property identifier.");
                }
                $property = $val;
                continue;
            }

            if (str_starts_with($arg, '-p=')) {
                $val = trim(substr($arg, 3));
                if ($val === '') {
                    throw new InvalidArgumentException("Option '-p' requires a non-empty property identifier.");
                }
                $property = $val;
                continue;
            }

            if ($arg === '--property' || $arg === '-p') {
                if ($i + 1 >= $count || str_starts_with($argv[$i + 1], '-')) {
                    throw new InvalidArgumentException("Option '{$arg}' requires a property identifier.");
                }
                $i++;
                $val = trim($argv[$i]);
                if ($val === '') {
                    throw new InvalidArgumentException("Option '{$arg}' requires a non-empty property identifier.");
                }
                $property = $val;
                continue;
            }

            if (str_starts_with($arg, '-')) {
                throw new InvalidArgumentException("Unrecognized option '{$arg}'.");
            }

            throw new InvalidArgumentException("Unexpected argument '{$arg}'.");
        }

        return [
            'help' => $help,
            'force' => $force,
            'property' => $property,
        ];
    }

    /**
     * Renders human-readable summary to stdout and determines exit code.
     *
     * @param array<string|int, ChannelSyncResult> $results
     * @param mixed $out Output stream
     * @return int Shell exit code (0 on success or degraded with retained cache, 1 on error)
     */
    private static function renderSummary(array $results, mixed $out): int
    {
        if (empty($results)) {
            self::writeStream($out, "[WARNING] No channel feeds configured for synchronization.\n");
            return 0;
        }

        $hasError = false;
        $hasDegraded = false;

        foreach ($results as $result) {
            $status = $result->getStatus();
            if ($status->isError()) {
                $hasError = true;
            } elseif ($status->isDegraded()) {
                $hasDegraded = true;
            }
        }

        if ($hasError) {
            self::writeStream($out, "[ERROR] Channel Sync Completed with errors (source: " . self::SOURCE_CRON . ")\n");
        } elseif ($hasDegraded) {
            self::writeStream($out, "[WARNING] Channel Sync Completed with warnings (source: " . self::SOURCE_CRON . ")\n");
        } else {
            self::writeStream($out, "[OK] Channel Sync Completed (source: " . self::SOURCE_CRON . ")\n");
        }

        foreach ($results as $propertyId => $result) {
            $status = $result->getStatus();
            $blockedCount = $result->getBlockedNightsCount();
            $propLabel = (string) $propertyId;

            if ($status->isHealthy()) {
                if ($result->wasSkippedDueToCooldown()) {
                    self::writeStream($out, " - Property {$propLabel}: healthy ({$blockedCount} blocked nights, skipped due to cooldown)\n");
                } else {
                    self::writeStream($out, " - Property {$propLabel}: healthy ({$blockedCount} blocked nights)\n");
                }
            } elseif ($status->isDegraded()) {
                $reason = $status->getErrorMessage() ?? $result->getMessage() ?? 'Upstream channel unavailable';
                self::writeStream($out, " - Property {$propLabel}: degraded ({$blockedCount} blocked nights, retained from cache - {$reason})\n");
            } else {
                $reason = $status->getErrorMessage() ?? $result->getMessage() ?? 'Upstream channel fetch failed';
                self::writeStream($out, " - Property {$propLabel}: error ({$blockedCount} blocked nights, no cached dates available - {$reason})\n");
            }
        }

        // Return exit code 0 on success or retained cache on degraded; non-zero on fatal error
        return $hasError ? 1 : 0;
    }

    /**
     * Prints CLI usage instructions.
     *
     * @param mixed $out
     */
    public static function printHelp(mixed $out): void
    {
        $help = <<<HELP
OceanViewFlats - Inbound Channel Synchronization CLI

Usage:
  php scripts/sync-channels.php [options]

Options:
  -p, --property=<id>   Synchronize only the specified property (e.g. 1606, 1707)
  -f, --force           Bypass the 60-second cooldown window
  -h, --help            Display this help message

Examples:
  # Background cron run (sync all properties)
  php scripts/sync-channels.php

  # Synchronize a specific property
  php scripts/sync-channels.php --property=1606

  # Force immediate refresh bypassing 60-second cooldown
  php scripts/sync-channels.php --force

HELP;

        self::writeStream($out, $help);
    }

    /**
     * Resolves an optional default AdminNotificationDispatcher for CLI/cron runs.
     * Falls back cleanly to null if DB configuration is absent or unreachable so iCal sync still succeeds.
     *
     * @param (callable(): DateTimeImmutable)|DateTimeImmutable|null $clock
     */
    private static function resolveDefaultNotificationService(
        ?EmailSenderInterface $emailSender = null,
        DateTimeImmutable|callable|null $clock = null
    ): ?AdminNotificationServiceInterface {
        try {
            $sqliteTestDb = $_ENV['OVF_TEST_SQLITE_DB'] ?? $_SERVER['OVF_TEST_SQLITE_DB'] ?? getenv('OVF_TEST_SQLITE_DB');
            if (is_string($sqliteTestDb) && $sqliteTestDb !== '') {
                $pdo = new PDO('sqlite:' . $sqliteTestDb);
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

                return AdminNotificationDispatcher::createDefault(
                    pdo: $pdo,
                    emailSender: $emailSender ?? self::resolveDefaultEmailSender(),
                    fallbackEmail: self::resolveFallbackEmail(),
                    now: self::resolveClockInstant($clock),
                );
            }

            $root = getenv('OVF_CONFIG_ROOT') ?: dirname(__DIR__, 4);
            EnvLoader::load($root);

            $configPath = PathResolver::resolveIfExists('api/config.php', $root);
            if ($configPath === null) {
                return null;
            }

            /** @var mixed $config */
            $config = require $configPath;
            if (!is_array($config) || !isset($config['db']) || !is_array($config['db']) || $config['db'] === []) {
                return null;
            }

            $pdo = MigrationRunner::connect($config['db']);
            $configFallback = isset($config['recipient_email']) && is_string($config['recipient_email'])
                ? $config['recipient_email']
                : null;

            return AdminNotificationDispatcher::createDefault(
                pdo: $pdo,
                emailSender: $emailSender ?? self::resolveDefaultEmailSender(),
                fallbackEmail: self::resolveFallbackEmail($configFallback),
                now: self::resolveClockInstant($clock),
            );
        } catch (Throwable) {
            return null;
        }
    }

    private static function resolveDefaultEmailSender(): EmailSenderInterface
    {
        return AppEnvironment::isNonProduction(allowPhpUnit: false)
            ? new MaskedLogEmailSender()
            : new PhpMailSender();
    }

    private static function resolveFallbackEmail(?string $configFallback = null): ?string
    {
        $envFallback = $_ENV['RECIPIENT_EMAIL']
            ?? $_SERVER['RECIPIENT_EMAIL']
            ?? (getenv('RECIPIENT_EMAIL') ?: null);

        if (is_string($envFallback) && trim($envFallback) !== '') {
            return trim($envFallback);
        }

        if ($configFallback !== null && trim($configFallback) !== '') {
            return trim($configFallback);
        }

        return null;
    }

    /**
     * @param (callable(): DateTimeImmutable)|DateTimeImmutable|null $clock
     */
    private static function resolveClockInstant(DateTimeImmutable|callable|null $clock): ?DateTimeImmutable
    {
        if ($clock instanceof DateTimeImmutable) {
            return $clock;
        }

        if (is_callable($clock)) {
            return $clock();
        }

        return null;
    }

    /**
     * Writes string to given resource stream safely.
     *
     * @param mixed $stream
     * @param string $data
     */
    private static function writeStream(mixed $stream, string $data): void
    {
        if (is_resource($stream)) {
            fwrite($stream, $data);
        } else {
            echo $data;
        }
    }
}
