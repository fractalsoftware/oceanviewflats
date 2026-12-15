<?php
/**
 * OceanViewFlats Admin Condominium Clearance Retry API
 * Authenticated Administrative Endpoint for 1-Click HOA Clearance Synchronization
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/utils.php';

use OceanViewFlats\Admin\Audit\AuditLogger;
use OceanViewFlats\Admin\Auth\AdminRole;
use OceanViewFlats\Admin\Middleware\SessionMiddleware;
use OceanViewFlats\Domain\Fulfillment\AdminContext;
use OceanViewFlats\Domain\Fulfillment\CondominiumClearanceRepositoryInterface;
use OceanViewFlats\Domain\Fulfillment\CondominiumClearanceSyncInterface;
use OceanViewFlats\Domain\Fulfillment\CurlHttpTransport;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\GuestRegistryRequiredException;
use OceanViewFlats\Domain\Fulfillment\HttpTransportInterface;
use OceanViewFlats\Domain\Fulfillment\HuespedManagerClearanceSync;
use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Fulfillment\PdoCondominiumClearanceRepository;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\ReservationNotFoundException;
use OceanViewFlats\Domain\Reservation\Search\PdoReservationSearchAdapter;
use OceanViewFlats\Domain\Support\AppEnvironment;

// 1. Enforce Security Headers, CORS, Rate Limiting, and Allowed Methods
enforce_security_headers_and_cors(['POST', 'OPTIONS']);
enforce_rate_limit('ovf_admin_clearance_retry_rate_limits.json', 20, 600, 'Too many requests. Please wait a few minutes and try again.');

// 2. Manage Isolated Admin Session State via SessionMiddleware
SessionMiddleware::startNativeSession();

// 3. Authenticate Administrative Session & Enforce Idle/Absolute Session Timeouts
if (SessionMiddleware::isSessionExpired($_SESSION)) {
    SessionMiddleware::destroySession();
    http_response_code(401);
    send_json_response(false, 'Unauthorized: Administrative session expired.');
}

$adminUserId = $_SESSION['admin_user_id'] ?? null;
if ($adminUserId === null || (int) $adminUserId <= 0) {
    http_response_code(401);
    send_json_response(false, 'Unauthorized: Active administrative session required.');
}

// 3b. Fail-Closed RBAC Check (viewer and missing roles are denied)
if (!AdminRole::fromSession($_SESSION)->canManage()) {
    http_response_code(403);
    send_json_response(false, 'Forbidden: Insufficient administrative privileges.');
}
$_SESSION['last_activity'] = time();

// 4. Validate CSRF Token
$sessionCsrf = (string) ($_SESSION['csrf_token'] ?? '');
$headerCsrf = (string) (
    $_SERVER['HTTP_HX_CSRF_TOKEN']
    ?? $_SERVER['HTTP_X_CSRF_TOKEN']
    ?? ''
);

// Read input from request body with CLI STDIN support and $_POST fallback
$rawInput = file_get_contents('php://input');
if (($rawInput === false || $rawInput === '') && PHP_SAPI === 'cli' && defined('STDIN')) {
    $rawInput = @stream_get_contents(STDIN);
}
$input = !empty($rawInput) ? json_decode((string) $rawInput, true) : [];
if (!is_array($input)) {
    $input = [];
}
if (!empty($_POST)) {
    $input = array_merge($_POST, $input);
}

$bodyCsrf = (string) ($input['csrf_token'] ?? '');
$providedCsrf = $headerCsrf !== '' ? $headerCsrf : $bodyCsrf;

if ($sessionCsrf === '' || $providedCsrf === '' || !hash_equals($sessionCsrf, $providedCsrf)) {
    http_response_code(403);
    send_json_response(false, 'Forbidden: Invalid or missing CSRF token.');
}

// 5. Validate Required Input
$reservationUid = trim((string) ($input['reservation_uid'] ?? ''));
if ($reservationUid === '') {
    http_response_code(422);
    send_json_response(false, 'Missing required field: reservation_uid.');
}

// 6. Database Connection & Service Resolution
try {
    if (isset($GLOBALS['TEST_PDO']) && $GLOBALS['TEST_PDO'] instanceof PDO) {
        $pdo = $GLOBALS['TEST_PDO'];
    } else {
        $config = require __DIR__ . '/config.php';
        $pdo = get_db_connection($config['db']);
    }

    $clearanceRepo = (isset($GLOBALS['TEST_CLEARANCE_REPO']) && $GLOBALS['TEST_CLEARANCE_REPO'] instanceof CondominiumClearanceRepositoryInterface)
        ? $GLOBALS['TEST_CLEARANCE_REPO']
        : new PdoCondominiumClearanceRepository($pdo);

    if (isset($GLOBALS['TEST_CLEARANCE_SYNC']) && $GLOBALS['TEST_CLEARANCE_SYNC'] instanceof CondominiumClearanceSyncInterface) {
        $clearanceSync = $GLOBALS['TEST_CLEARANCE_SYNC'];
    } else {
        /** @var HttpTransportInterface $clearanceTransport */
        $clearanceTransport = (isset($GLOBALS['TEST_CLEARANCE_TRANSPORT']) && $GLOBALS['TEST_CLEARANCE_TRANSPORT'] instanceof HttpTransportInterface)
            ? $GLOBALS['TEST_CLEARANCE_TRANSPORT']
            : new CurlHttpTransport();

        if (isset($GLOBALS['TEST_EMAIL_SENDER']) && $GLOBALS['TEST_EMAIL_SENDER'] instanceof EmailSenderInterface) {
            $mailSender = $GLOBALS['TEST_EMAIL_SENDER'];
        } elseif (AppEnvironment::isNonProduction(allowPhpUnit: false)) {
            $mailSender = new MaskedLogEmailSender();
        } else {
            $mailSender = new PhpMailSender();
        }

        $notificationService = (isset($GLOBALS['TEST_ADMIN_NOTIFICATION_SERVICE']) && $GLOBALS['TEST_ADMIN_NOTIFICATION_SERVICE'] instanceof AdminNotificationServiceInterface)
            ? $GLOBALS['TEST_ADMIN_NOTIFICATION_SERVICE']
            : AdminNotificationDispatcher::createDefault(
                pdo: $pdo,
                emailSender: $mailSender
            );

        $clearanceSync = new HuespedManagerClearanceSync(
            repository: $clearanceRepo,
            reservationRepository: new PdoReservationRepository($pdo),
            searchAdapter: new PdoReservationSearchAdapter($pdo),
            transport: $clearanceTransport,
            auditLogger: new AuditLogger($pdo),
            notificationService: $notificationService
        );
    }

    // 7. Execute Condominium Clearance Synchronization
    $currentUser = ['id' => (int) $adminUserId];
    $adminContext = new AdminContext(
        adminUserId: $currentUser['id'],
        ipAddress: (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
        userAgent: (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
    );

    $clearance = $clearanceSync->syncForReservation($reservationUid, $adminContext);
} catch (ReservationNotFoundException) {
    http_response_code(404);
    send_json_response(false, 'Reservation not found.');
} catch (GuestRegistryRequiredException) {
    http_response_code(400);
    send_json_response(false, 'Guest registry must be submitted before condominium clearance can be synced.');
} catch (Throwable $e) {
    error_log('[Admin Clearance Retry Error] ' . $e->getMessage());
    http_response_code(500);
    send_json_response(false, 'Internal server error synchronizing condominium clearance.');
}

// 8. Return JSON Response
send_json_response(
    $clearance->isSynced(),
    $clearance->isSynced() ? 'Condominium clearance synchronization complete.' : ($clearance->errorMessage ?? 'Clearance synchronization failed.'),
    [
        'status' => $clearance->status,
        'clearance_number' => $clearance->clearanceNumber,
        'error' => $clearance->errorMessage,
        'attempts' => $clearance->attempts,
        'last_attempt_at' => $clearance->lastAttemptAt,
        'synced_at' => $clearance->syncedAt,
    ]
);
