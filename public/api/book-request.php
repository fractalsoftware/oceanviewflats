<?php
/**
 * OceanViewFlats - Secure Direct Booking Inquiry Processor
 * 
 * Validates request dates, prevents overlaps against cached Airbnb data,
 * computes night-by-night CSV rate sheets, logs to local MySQL database,
 * forwards to Google Sheet, and delivers details to host and guest.
 * Supports complete multi-language localization (EN, ES, FR, IT, DE, JA).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\DirectHoldRequest;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncService;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncServiceInterface;
use OceanViewFlats\Domain\Reservation\PrimaryGuest;
use OceanViewFlats\Domain\Reservation\ReservationConflictException;
use OceanViewFlats\Domain\Reservation\ReservationValidationException;
use OceanViewFlats\Domain\Security\PiiMasker;
use OceanViewFlats\Domain\Support\AppEnvironment;
use OceanViewFlats\Domain\Support\PathResolver;
use OceanViewFlats\Infrastructure\Reservation\ReservationLifecycleEngineFactory;

// Load central utilities & configuration
require_once __DIR__ . '/utils.php';
$config = require __DIR__ . '/config.php';

// Configuration parameters
define('RECIPIENT_EMAIL', $_ENV['RECIPIENT_EMAIL'] ?? $_SERVER['RECIPIENT_EMAIL'] ?? getenv('RECIPIENT_EMAIL') ?: 'rentals@oceanviewflats.com');

// Enforce security headers & CORS policy dynamically
enforce_security_headers_and_cors(['GET', 'POST', 'OPTIONS']);

// Enforce cross-endpoint abuse cooldown immediately after method validation
ovf_enforce_abuse_cooldown();

$invalidParamMsg = 'Invalid request parameter format: expected scalar values.';
$action = ovf_require_scalar_param($_GET, 'action', '', $invalidParamMsg);

// 1. Math Captcha Action (GET)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'captcha') {
    ovf_require_request_lang([], $invalidParamMsg);
    $captchaSecret = require_captcha_secret();
    $captcha = generate_captcha_challenge($captchaSecret);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($captcha);
    exit;
}

// Reject non-POST submissions for checkout requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ovf_record_abuse_strike('method_not_allowed');
    http_response_code(405);
    send_json_response(false, 'Method Not Allowed');
}

// Enforce referer check for actual submissions (prevent direct script browsing)
enforce_referer_check();

// Fail closed if CAPTCHA_SECRET is not configured outside explicit local/test environments
$captchaSecret = require_captcha_secret();

// 2. Honeypot check (anti-spam)
$honeypot = ovf_require_scalar_param($_POST, 'website_url', '', $invalidParamMsg);
if ($honeypot !== '') {
    send_json_response(true, 'Your reservation inquiry has been received (honeypot triggered).');
}

// 3. Multi-language Localization Dictionary Setup
$lang = ovf_require_request_lang($_POST, $invalidParamMsg);

$all_translations = require __DIR__ . '/translations.php';
$t = $all_translations[$lang]['booking'] ?? $all_translations['en']['booking'];

// 4. Scalar Input & Captcha Verification
$captcha_challenge = ovf_require_scalar_param($_POST, 'captcha_challenge', '', $invalidParamMsg);
$captcha_signature = ovf_require_scalar_param($_POST, 'captcha_signature', '', $invalidParamMsg);
$captcha_response = ovf_require_scalar_param($_POST, 'captcha_response', '', $invalidParamMsg);

$propertyIdRaw = ovf_require_scalar_param($_POST, 'property_id', '', $invalidParamMsg);
$checkInRaw = ovf_require_scalar_param($_POST, 'check_in', '', $invalidParamMsg);
$checkOutRaw = ovf_require_scalar_param($_POST, 'check_out', '', $invalidParamMsg);
$guestNameRaw = ovf_require_scalar_param($_POST, 'guest_name', '', $invalidParamMsg);
$guestEmailRaw = ovf_require_scalar_param($_POST, 'guest_email', '', $invalidParamMsg);
$guestPhoneRaw = ovf_require_scalar_param($_POST, 'guest_phone', '', $invalidParamMsg);
$totalPriceCopRaw = ovf_require_scalar_param($_POST, 'total_price_cop', '0', $invalidParamMsg);
$privacyConsentRaw = ovf_require_scalar_param($_POST, 'privacy_consent', '', $invalidParamMsg);
$privacyPolicyVersionParam = ovf_require_scalar_param($_POST, 'privacy_policy_version', PRIVACY_POLICY_VERSION, $invalidParamMsg);

$captchaErrors = ovf_captcha_error_messages($t);

$captcha_check = verify_captcha_challenge(
    $captcha_challenge,
    $captcha_signature,
    $captcha_response,
    $captchaSecret,
    $captchaErrors['sign'],
    $captchaErrors['invalid'],
    $captchaErrors['wrong'],
    $captchaErrors['expired'],
    $captchaErrors['replayed']
);
if ($captcha_check !== true) {
    http_response_code(400);
    send_json_response(false, $captcha_check);
}

const RATE_LIMIT_FILE = 'ovf_booking_rate_limits.json';
const MAX_SUBMISSIONS = 3;
const RATE_LIMIT_WINDOW = 600; // 10 minutes (600 seconds)

// Record timestamp and enforce rate-limit
enforce_rate_limit(RATE_LIMIT_FILE, MAX_SUBMISSIONS, RATE_LIMIT_WINDOW, $t['err_rate_limit']);

// 5. Gather & Validate Core Input Details
$propertyId = clean_input($propertyIdRaw);
$checkInStr = clean_input($checkInRaw);
$checkOutStr = clean_input($checkOutRaw);
$guestName = clean_input($guestNameRaw);
$guestEmail = clean_input($guestEmailRaw);
$guestPhone = clean_input($guestPhoneRaw);
$clientPriceCop = (float) $totalPriceCopRaw;
$privacyPolicyVersionRaw = clean_input($privacyPolicyVersionParam);

$hasPrivacyConsent = PiiMasker::isTruthyConsent($privacyConsentRaw);
if (!$hasPrivacyConsent) {
    http_response_code(400);
    send_json_response(false, $t['err_privacy_consent']);
}
$privacyPolicyVersion = $privacyPolicyVersionRaw !== '' ? $privacyPolicyVersionRaw : PRIVACY_POLICY_VERSION;
$privacyConsentAt = new DateTimeImmutable('now', new DateTimeZone('America/Bogota'));
$privacyConsentIp = clean_input((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
if ($privacyConsentIp === '') {
    $privacyConsentIp = '127.0.0.1';
}

if ($propertyId !== '1606' && $propertyId !== '1707') {
    send_json_response(false, $t['err_property']);
}
if (empty($guestName) || strlen($guestName) < 3) {
    send_json_response(false, $t['err_name']);
}
if (!filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) {
    send_json_response(false, $t['err_email']);
}
if (empty($guestPhone) || strlen($guestPhone) < 6) {
    send_json_response(false, $t['err_phone']);
}

$checkIn = strtotime($checkInStr);
$checkOut = strtotime($checkOutStr);

if (!$checkIn || !$checkOut || $checkIn >= $checkOut) {
    send_json_response(false, $t['err_dates_invalid']);
}

if ($checkIn < strtotime(date('Y-m-d'))) {
    send_json_response(false, $t['err_dates_past']);
}

// 6. Overlap Booking Check, Quote Computation, and Atomic Hold via ReservationLifecycleEngine (ADR 0011)
$pdo = $GLOBALS['TEST_PDO'] ?? null;
if ($pdo === null && !empty($config['db']['host']) && !empty($config['db']['dbname'])) {
    try {
        $pdo = get_db_connection($config['db']);
    } catch (PDOException $e) {
        error_log("Direct booking MySQL connection failed: " . $e->getMessage());
    }
}

$icalFeeds = isset($config['ical_feeds']) && is_array($config['ical_feeds']) ? $config['ical_feeds'] : [];
$defaultCacheDir = $GLOBALS['TEST_CACHE_DIR'] ?? PathResolver::resolveDirectory('cache');
if (!file_exists($defaultCacheDir)) {
    mkdir($defaultCacheDir, 0755, true);
}

/** @var InboundChannelSyncServiceInterface $syncService */
$syncService = $GLOBALS['TEST_CHANNEL_SYNC_SERVICE'] ?? new InboundChannelSyncService($icalFeeds, $defaultCacheDir);
$cacheDir = ($syncService instanceof InboundChannelSyncService) ? $syncService->getCacheDir() : $defaultCacheDir;
if (!file_exists($cacheDir)) {
    mkdir($cacheDir, 0755, true);
}

try {
    if ($syncService->isCacheStale($propertyId, 300)) {
        $syncService->sync($propertyId, force: false, initiatedBy: 'public_traffic');
    }
} catch (Throwable $syncError) {
    error_log('[Book Request Channel Sync Warning] ' . $syncError->getMessage());
}

$mailSender = null;
if (isset($GLOBALS['TEST_EMAIL_SENDER']) && $GLOBALS['TEST_EMAIL_SENDER'] instanceof EmailSenderInterface) {
    $mailSender = $GLOBALS['TEST_EMAIL_SENDER'];
} elseif (AppEnvironment::isNonProduction(allowPhpUnit: false)) {
    $mailSender = new MaskedLogEmailSender();
} else {
    $mailSender = new PhpMailSender();
}

$lifecycleEngine = ReservationLifecycleEngineFactory::create($pdo, [
    'cacheDir' => $cacheDir,
    'emailSender' => $mailSender,
    'hostNotificationEmail' => RECIPIENT_EMAIL,
]);

$holdRequest = DirectHoldRequest::create(
    propertyId: $propertyId,
    checkIn: $checkInStr,
    checkOut: $checkOutStr,
    primaryGuest: PrimaryGuest::create(
        name: $guestName,
        email: $guestEmail,
        phone: $guestPhone,
        lang: $lang
    ),
    actor: ActorContext::guest(ipAddress: $privacyConsentIp),
    privacyPolicyVersion: $privacyPolicyVersion,
    privacyConsentAt: $privacyConsentAt,
    privacyConsentIp: $privacyConsentIp,
    sendHoldEmail: true
);

try {
    $holdResult = $lifecycleEngine->holdDirect($holdRequest);
} catch (ReservationValidationException $e) {
    if ($e->getErrorCode() === 'MINIMUM_STAY_VIOLATED') {
        send_json_response(false, sprintf($t['err_min_stay'], $e->getExpected() ?? 1, $e->getActual() ?? 1));
    }
    send_json_response(false, $t['err_dates_invalid']);
} catch (ReservationConflictException $e) {
    if ($e->isChannelBlock()) {
        $conflictDate = $e->getConflictDate() ?? $checkInStr;
        send_json_response(false, sprintf($t['err_overlap_airbnb'], $conflictDate));
    }
    send_json_response(false, $t['err_overlap_db']);
} catch (Throwable $e) {
    error_log('[Book Request Error] ' . $e->getMessage());
    http_response_code(500);
    send_json_response(false, 'Internal server error processing booking request.');
}

$reservation = $holdResult->reservation;
$quote = $holdResult->quote;
$uid = $reservation->reservationUid;
$serverTotalCop = $quote->totalCop();

// Security verification: compare computed total against client total
if (abs($serverTotalCop - $clientPriceCop) > 1.0) {
    // Audit mismatch: log and enforce server resolution
    error_log("Direct booking pricing audit mismatch: Client: $clientPriceCop, Server: $serverTotalCop.");
}

// Output successful response to client - fully localized!
$copFormatter = '$ ' . number_format($serverTotalCop, 0, ',', '.') . ' COP';
$localizedMessage = "
  <div class='space-y-2'>
    <p class='font-bold text-base text-emerald-900'>{$t['msg_success_title']}</p>
    <p class='text-emerald-800 opacity-90 leading-relaxed'>" . sprintf($t['msg_success_desc1'], $propertyId, $uid) . "</p>
    <p class='text-emerald-800 opacity-90 leading-relaxed'>" . sprintf($t['msg_success_desc2'], $copFormatter, $guestEmail) . "</p>
  </div>
";

$paymentToken = issue_payment_captcha_token(
    $uid,
    $propertyId,
    $checkInStr,
    $checkOutStr,
    $captchaSecret
);

send_json_response(true, $localizedMessage, [
    'reservation_uid' => $uid,
    'total_price' => $serverTotalCop,
    'payment_token' => $paymentToken,
]);
