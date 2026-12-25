<?php
/**
 * OceanViewFlats - MercadoPago Webhook / IPN Listener Endpoint
 * PHP 8 Compatible HTTP Adapter
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/utils.php';

use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\PaymentSecurityAnomalyAlertService;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Support\AppEnvironment;
use OceanViewFlats\Infrastructure\Reservation\ReservationLifecycleEngineFactory;

// Enforce security headers & CORS policy dynamically
enforce_security_headers_and_cors(['POST', 'OPTIONS']);

// Reject non-POST requests before rate-limiting, DB access, HMAC verification, or ADR 0017 alerts
$rawRequestMethod = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
    ? $_SERVER['REQUEST_METHOD']
    : '';
if ($rawRequestMethod !== 'POST') {
    ovf_record_abuse_strike('method_not_allowed');
    http_response_code(405);
    send_json_response(false, 'Method Not Allowed');
}

$requestMethod = 'POST';

// Enforce per-endpoint rate-limit while exempting POST webhooks from cross-endpoint abuse cooldowns
enforce_rate_limit(
    'ovf_webhook_rate_limits.json',
    150,
    600,
    'Too many requests. Please wait a few minutes and try again.',
    enforceAbuseCooldown: false
);

$config = require __DIR__ . '/config.php';

$clientIp = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
    ? $_SERVER['REMOTE_ADDR']
    : '127.0.0.1';

// Resolve optional deterministic clock for tests ($GLOBALS['TEST_NOW'])
$testNow = null;
if (isset($GLOBALS['TEST_NOW'])) {
    if ($GLOBALS['TEST_NOW'] instanceof DateTimeImmutable) {
        $testNow = $GLOBALS['TEST_NOW'];
    } elseif (is_string($GLOBALS['TEST_NOW']) && trim($GLOBALS['TEST_NOW']) !== '') {
        try {
            $testNow = new DateTimeImmutable($GLOBALS['TEST_NOW'], new DateTimeZone('America/Bogota'));
        } catch (Throwable) {
            $testNow = null;
        }
    }
}

// Resolve EmailSenderInterface (respects TEST_EMAIL_SENDER and non-production masking)
if (isset($GLOBALS['TEST_EMAIL_SENDER']) && $GLOBALS['TEST_EMAIL_SENDER'] instanceof EmailSenderInterface) {
    $webhookEmailSender = $GLOBALS['TEST_EMAIL_SENDER'];
} else {
    $webhookEmailSender = AppEnvironment::isNonProduction(allowPhpUnit: false)
        ? new MaskedLogEmailSender()
        : new PhpMailSender();
}

/**
 * Lightweight file-backed pre-throttle guard for unauthenticated pre-HMAC 403 rejections.
 * Prevents unauthenticated 403 floods from opening repeat MySQL connections while already
 * throttled within the rolling 1-hour window, while accumulating suppressed incident counts
 * for the next alert window.
 *
 * @return array{should_open_db: bool, explicit_incident_count: ?int}
 */
$evaluatePreHmacThrottleGuard = static function (
    string $anomalyType,
    int $nowEpoch
): array {
    $throttleFile = sys_get_temp_dir() . '/ovf_webhook_anomaly_throttle.json';
    $cooldownSeconds = PaymentSecurityAnomalyAlertService::WEBHOOK_ANOMALY_COOLDOWN_SECONDS;

    $fp = @fopen($throttleFile, 'c+');
    if ($fp === false) {
        return ['should_open_db' => true, 'explicit_incident_count' => null];
    }

    try {
        if (!@flock($fp, LOCK_EX)) {
            return ['should_open_db' => true, 'explicit_incident_count' => null];
        }

        $raw = stream_get_contents($fp);
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($state)) {
            $state = [];
        }

        $entry = isset($state[$anomalyType]) && is_array($state[$anomalyType])
            ? $state[$anomalyType]
            : ['last_attempt_at' => 0, 'suppressed_count' => 0];
        $lastAttemptAt = isset($entry['last_attempt_at']) && is_int($entry['last_attempt_at'])
            ? $entry['last_attempt_at']
            : (int) ($entry['last_attempt_at'] ?? 0);
        $suppressedCount = isset($entry['suppressed_count']) && is_int($entry['suppressed_count'])
            ? $entry['suppressed_count']
            : (int) ($entry['suppressed_count'] ?? 0);

        $isWithinCooldown = $lastAttemptAt > 0
            && ($nowEpoch >= $lastAttemptAt)
            && (($nowEpoch - $lastAttemptAt) < $cooldownSeconds);

        if ($isWithinCooldown) {
            $state[$anomalyType] = [
                'last_attempt_at' => $lastAttemptAt,
                'suppressed_count' => max(0, $suppressedCount) + 1,
            ];
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($state));
            fflush($fp);

            return ['should_open_db' => false, 'explicit_incident_count' => null];
        }

        $explicitCount = $suppressedCount > 0 ? (1 + $suppressedCount) : null;
        $state[$anomalyType] = [
            'last_attempt_at' => $nowEpoch,
            'suppressed_count' => 0,
        ];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) json_encode($state));
        fflush($fp);

        return ['should_open_db' => true, 'explicit_incident_count' => $explicitCount];
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
};

/**
 * Guarded lazy PDO lookup for pre-HMAC/replay webhook security anomaly alerts.
 * Uses get_db_connection() bounded by the file-backed pre-throttle guard (when TEST_PDO is not
 * injected) so unauthenticated 403 floods never hammer MySQL, and DB outages never interfere
 * with returning the HTTP 403 response.
 *
 * @param array<string, mixed> $context
 */
$notifyWebhookSecurityAnomaly = static function (
    string $anomalyType,
    array $context = []
) use ($config, $clientIp, $requestMethod, $testNow, $webhookEmailSender, $evaluatePreHmacThrottleGuard): void {
    try {
        $pdo = null;
        $explicitIncidentCount = null;

        if (isset($GLOBALS['TEST_PDO']) && $GLOBALS['TEST_PDO'] instanceof PDO) {
            $pdo = $GLOBALS['TEST_PDO'];
        } elseif (
            is_array($config)
            && isset($config['db'])
            && is_array($config['db'])
            && isset($config['db']['host'], $config['db']['dbname'], $config['db']['user'], $config['db']['pass'])
            && is_string($config['db']['host'])
            && is_string($config['db']['dbname'])
            && is_string($config['db']['user'])
            && is_string($config['db']['pass'])
        ) {
            $nowEpoch = $testNow !== null ? $testNow->getTimestamp() : time();
            $guard = $evaluatePreHmacThrottleGuard($anomalyType, $nowEpoch);
            if (!$guard['should_open_db']) {
                return;
            }
            $explicitIncidentCount = $guard['explicit_incident_count'];
            $pdo = get_db_connection([
                'host' => $config['db']['host'],
                'dbname' => $config['db']['dbname'],
                'user' => $config['db']['user'],
                'pass' => $config['db']['pass'],
            ]);
        }

        if (!$pdo instanceof PDO) {
            return;
        }

        $envRecipient = $_ENV['RECIPIENT_EMAIL'] ?? $_SERVER['RECIPIENT_EMAIL'] ?? getenv('RECIPIENT_EMAIL');
        $fallbackEmail = (is_string($envRecipient) && trim($envRecipient) !== '')
            ? trim($envRecipient)
            : null;

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $pdo,
            emailSender: $webhookEmailSender,
            fallbackEmail: $fallbackEmail,
            now: $testNow
        );
        $alertService = new PaymentSecurityAnomalyAlertService($dispatcher, now: $testNow);
        $alertService->notifyWebhookAnomaly(
            anomalyType: $anomalyType,
            context: array_merge(['client_ip' => $clientIp, 'http_method' => $requestMethod], $context),
            explicitIncidentCount: $explicitIncidentCount,
            now: $testNow
        );
    } catch (Throwable $e) {
        error_log('[MercadoPago Webhook Security Alert Skipped] ' . $e->getMessage());
    }
};

// Extract payment ID from raw JSON body or GET query parameters
$rawInput = file_get_contents('php://input');
if (($rawInput === false || $rawInput === '') && PHP_SAPI === 'cli' && defined('STDIN')) {
    $rawInput = @stream_get_contents(STDIN);
}
$data = !empty($rawInput) ? json_decode((string) $rawInput, true) : null;

$resolvedPaymentId = '';
if (is_array($data)) {
    if (isset($data['data']) && is_array($data['data'])) {
        $resolvedPaymentId = trim(ovf_get_scalar_param($data['data'], 'id') ?? '');
    }
    if ($resolvedPaymentId === '') {
        $resolvedPaymentId = trim(ovf_get_scalar_param($data, 'id') ?? '');
    }
}
if ($resolvedPaymentId === '') {
    $resolvedPaymentId = trim(ovf_get_scalar_param($_GET, ['id', 'data_id']) ?? '');
}
$safeLogPaymentId = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', '', $resolvedPaymentId) ?? '';

// Validate cryptographic webhook signature (x-signature & x-request-id) before settlement processing;
// rejected requests trigger at most one guarded, file-throttled lazy DB lookup per anomaly type per hour
// for privileged ADR 0017 security alerts without ever blocking the HTTP 403 response.
$fetchedHeaders = function_exists('getallheaders') ? getallheaders() : false;
$headers = [];
if (is_array($fetchedHeaders)) {
    foreach ($fetchedHeaders as $headerName => $headerValue) {
        if (is_string($headerName)) {
            $headers[strtolower($headerName)] = $headerValue;
        }
    }
}

/**
 * Resolves a webhook HTTP header by falling through unset or empty/whitespace-only
 * candidates across $_SERVER['HTTP_*'], $_SERVER['REDIRECT_HTTP_*'], and getallheaders().
 *
 * @param list<string> $serverKeys
 */
$resolveWebhookHeader = static function (array $serverKeys, string $headerKey) use ($headers): string {
    $candidates = [];
    foreach ($serverKeys as $serverKey) {
        if (array_key_exists($serverKey, $_SERVER)) {
            $candidates[] = $_SERVER[$serverKey];
        }
    }
    if (array_key_exists($headerKey, $headers)) {
        $candidates[] = $headers[$headerKey];
    }

    foreach ($candidates as $candidate) {
        if (is_string($candidate) || is_int($candidate) || is_float($candidate)) {
            $trimmed = trim((string) $candidate);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }
    }

    return '';
};

$xSignature = $resolveWebhookHeader(['HTTP_X_SIGNATURE', 'REDIRECT_HTTP_X_SIGNATURE'], 'x-signature');
$xRequestId = $resolveWebhookHeader(['HTTP_X_REQUEST_ID', 'REDIRECT_HTTP_X_REQUEST_ID'], 'x-request-id');

if ($xSignature === '' || $xRequestId === '') {
    ovf_record_abuse_strike('webhook_hmac_missing');
    error_log(sprintf('[MercadoPago Webhook Security] Missing required x-signature or x-request-id header (method=%s).', $requestMethod));
    $notifyWebhookSecurityAnomaly(PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_MISSING, [
        'payment_id' => $resolvedPaymentId,
        'reason' => 'Missing required x-signature or x-request-id header.',
    ]);
    http_response_code(403);
    send_json_response(false, 'Forbidden: Missing webhook signature headers.');
}

$ts = '';
$v1 = '';
foreach (explode(',', $xSignature) as $part) {
    $kv = explode('=', trim($part), 2);
    if (count($kv) === 2) {
        $key = trim($kv[0]);
        $value = trim($kv[1]);
        if ($key === 'ts') {
            $ts = $value;
        } elseif ($key === 'v1') {
            $v1 = $value;
        }
    }
}

$webhookSecret = (string) (
    $config['mercadopago']['webhook_secret']
    ?? $config['mercadopago_webhook_secret']
    ?? $_ENV['MERCADOPAGO_WEBHOOK_SECRET']
    ?? $_SERVER['MERCADOPAGO_WEBHOOK_SECRET']
    ?? getenv('MERCADOPAGO_WEBHOOK_SECRET')
    ?: ''
);

$manifest = "id:{$resolvedPaymentId};request-id:{$xRequestId};ts:{$ts};";
$expectedSignature = $webhookSecret !== '' ? hash_hmac('sha256', $manifest, $webhookSecret) : '';

if ($ts === '' || $v1 === '' || $webhookSecret === '' || !hash_equals($expectedSignature, $v1)) {
    ovf_record_abuse_strike('webhook_hmac_invalid');
    error_log(sprintf('[MercadoPago Webhook Security] Invalid webhook signature for payment ID: %s (method=%s)', $safeLogPaymentId, $requestMethod));
    $notifyWebhookSecurityAnomaly(PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_INVALID, [
        'payment_id' => $resolvedPaymentId,
        'reason' => 'HMAC-SHA256 signature verification failed.',
    ]);
    http_response_code(403);
    send_json_response(false, 'Forbidden: Invalid webhook signature.');
}

// Enforce ±5 minute replay window on webhook signature timestamp
if (!ctype_digit($ts)) {
    ovf_record_abuse_strike('webhook_hmac_invalid');
    error_log(sprintf('[MercadoPago Webhook Security] Malformed webhook timestamp for payment ID: %s (method=%s)', $safeLogPaymentId, $requestMethod));
    $notifyWebhookSecurityAnomaly(PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_INVALID, [
        'payment_id' => $resolvedPaymentId,
        'reason' => 'Malformed x-signature timestamp.',
    ]);
    http_response_code(403);
    send_json_response(false, 'Forbidden: Invalid webhook timestamp.');
}
$tsSeconds = strlen($ts) >= 13 ? intdiv((int) $ts, 1000) : (int) $ts;
$nowEpoch = $testNow !== null ? $testNow->getTimestamp() : time();
if (abs($nowEpoch - $tsSeconds) > 300) {
    ovf_record_abuse_strike('webhook_hmac_expired');
    error_log(sprintf('[MercadoPago Webhook Security] Expired webhook signature timestamp for payment ID: %s (method=%s)', $safeLogPaymentId, $requestMethod));
    $notifyWebhookSecurityAnomaly(PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_EXPIRED, [
        'payment_id' => $resolvedPaymentId,
        'reason' => 'Webhook signature timestamp outside ±5 minute replay window.',
    ]);
    http_response_code(403);
    send_json_response(false, 'Forbidden: Expired webhook signature.');
}

if ($resolvedPaymentId === '') {
    http_response_code(200);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => true, 'message' => 'Waiting for payment data.'], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $pdo = $GLOBALS['TEST_PDO'] ?? get_db_connection($config['db']);

    $engineOptions = [
        'emailSender' => $webhookEmailSender,
    ];
    if (isset($config['mercadopago']['access_token']) && is_string($config['mercadopago']['access_token'])) {
        $engineOptions['mpAccessToken'] = $config['mercadopago']['access_token'];
    }
    if (isset($GLOBALS['TEST_PAYMENT_GATEWAY'])) {
        $engineOptions['paymentGateway'] = $GLOBALS['TEST_PAYMENT_GATEWAY'];
    }
    if ($testNow !== null) {
        $engineOptions['notificationsNow'] = $testNow;
    }

    $ua = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
        ? $_SERVER['HTTP_USER_AGENT']
        : null;

    $engine = ReservationLifecycleEngineFactory::create($pdo, $engineOptions);
    $result = $engine->reconcileWebhookPayment($resolvedPaymentId, ActorContext::webhook($clientIp, $ua));

    http_response_code($result->httpStatusCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($result->toArray(), JSON_UNESCAPED_SLASHES);
    exit;
} catch (Throwable $e) {
    error_log('[MercadoPago Webhook Error] ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'error' => 'Internal server error processing webhook.'], JSON_UNESCAPED_SLASHES);
    exit;
}
