<?php
/**
 * OceanViewFlats - Scheduled Admin Notification Digest CLI Runner
 * PHP 8.3 Compatible
 *
 * Dispatches scheduled RBAC-scoped Admin Notification digests per ADR 0017,
 * evaluating all business windows strictly in America/Bogota (COT):
 * - Daily Operational Digest (07:00 COT): `--type=operational-digest`
 * - Monthly Financial Digest (1st of month, 08:00 COT): `--type=monthly-financial`
 *
 * Usage:
 *   php scripts/send-admin-notifications.php --type=operational-digest [--dry-run] [--force] [--help]
 */

declare(strict_types=1);

$sapi = (isset($_SERVER['PHP_SAPI_OVERRIDE']) && is_string($_SERVER['PHP_SAPI_OVERRIDE']))
    ? $_SERVER['PHP_SAPI_OVERRIDE']
    : (defined('PHP_SAPI') ? PHP_SAPI : php_sapi_name());

if ($sapi !== 'cli') {
    http_response_code(403);
    echo "This script must be run from the command line.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

use OceanViewFlats\Domain\Cli\SendAdminNotificationsCommand;
use OceanViewFlats\Domain\Support\EnvLoader;

$root = dirname(__DIR__);
EnvLoader::load($root);

$rawArgs = $argv ?? ($_SERVER['argv'] ?? []);
$cliArgs = is_array($rawArgs) ? array_values(array_filter($rawArgs, 'is_string')) : [];

$exitCode = SendAdminNotificationsCommand::run($cliArgs);
exit($exitCode);
