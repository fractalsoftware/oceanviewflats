<?php
/**
 * OceanViewFlats Secure Guest Registry Processor
 * PHP 8 Compatible HTTP Adapter
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/utils.php';

use OceanViewFlats\Domain\Fulfillment\CurlHttpTransport;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\GuestLifecycleFulfillmentService;
use OceanViewFlats\Domain\Fulfillment\GuestLifecycleFulfillmentServiceInterface;
use OceanViewFlats\Domain\Fulfillment\GuestRegistryInputValidator;
use OceanViewFlats\Domain\Fulfillment\GuestRegistrySubmission;
use OceanViewFlats\Domain\Fulfillment\HttpTransportInterface;
use OceanViewFlats\Domain\Fulfillment\HuespedManagerClearanceSync;
use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Fulfillment\PdoCondominiumClearanceRepository;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Support\AppEnvironment;

// Enforce security headers & CORS policy dynamically
enforce_security_headers_and_cors(['POST', 'OPTIONS']);

// Reject non-POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ovf_record_abuse_strike('method_not_allowed');
    http_response_code(405);
    send_json_response(false, 'Method Not Allowed');
}

// Enforce referer check for actual submissions (prevent direct script browsing)
enforce_referer_check();

// Fail closed if CAPTCHA_SECRET is not configured outside explicit local/test environments
$captchaSecret = require_captcha_secret();

// Read input from request body with CLI STDIN support and $_POST fallback
$rawInput = file_get_contents('php://input');
if (($rawInput === false || $rawInput === '') && PHP_SAPI === 'cli' && defined('STDIN')) {
    $rawInput = @stream_get_contents(STDIN);
}
$data = !empty($rawInput) ? json_decode((string) $rawInput, true) : [];
if (!is_array($data)) {
    $data = [];
}
if (!empty($_POST)) {
    $data = array_merge($_POST, $data);
}
// Always derive client IP authoritatively from server transport (Ley 1581 consent proof integrity)
$data['ip_address'] = (isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) && trim($_SERVER['REMOTE_ADDR']) !== '')
    ? trim($_SERVER['REMOTE_ADDR'])
    : '127.0.0.1';

// Normalize input strings (trim and strip ASCII control chars without HTML-entity corruption;
// output escaping is applied strictly at HTML/email rendering boundaries).
$sanitizedData = [];
foreach ($data as $key => $val) {
    if (is_string($val)) {
        $sanitizedData[$key] = normalize_utf8_input($val);
    } elseif (is_array($val)) {
        $sanitizedData[$key] = array_map(static function ($item) {
            if (is_array($item)) {
                return array_map(static fn ($v) => is_string($v) ? normalize_utf8_input($v) : $v, $item);
            }
            return is_string($item) ? normalize_utf8_input($item) : $item;
        }, $val);
    } else {
        $sanitizedData[$key] = $val;
    }
}
$data = $sanitizedData;

// Validate scalar fields up front (preserving the structured `guests` / `occupants` array)
$invalidParamMsg = 'Invalid parameter format: expected scalar values.';
$invalidParamExtra = ['errors' => [$invalidParamMsg]];

$lang = ovf_require_request_lang($data, $invalidParamMsg, $invalidParamExtra);
$websiteHp = ovf_require_scalar_param($data, 'website_hp', '', $invalidParamMsg, $invalidParamExtra);
$websiteUrl = ovf_require_scalar_param($data, 'website_url', '', $invalidParamMsg, $invalidParamExtra);

// Load translations for validated language
$data['lang'] = $lang;
$allTranslations = require __DIR__ . '/translations.php';
$t = $allTranslations[$lang]['registry'] ?? $allTranslations['en']['registry'];
$successMessage = $t['msg_success'] ?? 'Registration successfully processed.';

// Honeypot check (Abuse prevention)
if (!empty($websiteHp) || !empty($websiteUrl)) {
    send_json_response(true, $successMessage);
}

// Rate Limiting (Abuse prevention)
const RATE_LIMIT_FILE = 'ovf_registry_rate_limits.json';
const MAX_SUBMISSIONS = 5;
const RATE_LIMIT_WINDOW = 600; // 10 minutes

enforce_rate_limit(RATE_LIMIT_FILE, MAX_SUBMISSIONS, RATE_LIMIT_WINDOW, $t['err_rate_limit'] ?? 'Too many requests. Please wait a few minutes and try again.');

// Validate all scalar stay metadata, consent, CAPTCHA, and guest fields before verification/domain execution
$captchaChallenge = ovf_require_scalar_param($data, 'captcha_challenge', '', $invalidParamMsg, $invalidParamExtra);
$captchaSignature = ovf_require_scalar_param($data, 'captcha_signature', '', $invalidParamMsg, $invalidParamExtra);
$captchaResponse = ovf_require_scalar_param($data, 'captcha_response', '', $invalidParamMsg, $invalidParamExtra);

ovf_require_scalar_param($data, ['reservation_code', 'reservationCode', 'code'], '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, ['property', 'property_id', 'propertyId'], '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, ['check_in', 'checkIn'], '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, ['check_out', 'checkOut'], '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, ['car_plates', 'carPlates'], '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, ['car_model', 'carModel'], '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, ['privacy_policy_version', 'privacyPolicyVersion'], '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, 'guest_count', '', $invalidParamMsg, $invalidParamExtra);
ovf_require_scalar_param($data, 'country', '', $invalidParamMsg, $invalidParamExtra);

foreach (['privacy_consent', 'privacyConsent', 'minor_guardian_consent', 'minorGuardianConsent'] as $consentKey) {
    if (array_key_exists($consentKey, $data) && $data[$consentKey] !== null && !is_bool($data[$consentKey])) {
        ovf_require_scalar_param($data, $consentKey, '', $invalidParamMsg, $invalidParamExtra);
    }
}

$topLevelEmail = ovf_require_scalar_param(
    $data,
    ['guest_email_1', 'guest_email', 'primary_email', 'primary_guest_email', 'primaryGuestEmail'],
    '',
    $invalidParamMsg,
    $invalidParamExtra
);
$topLevelPhone = ovf_require_scalar_param(
    $data,
    ['guest_phone_1', 'guest_phone', 'phone'],
    '',
    $invalidParamMsg,
    $invalidParamExtra
);

foreach (array_keys($data) as $fieldKey) {
    if (
        is_string($fieldKey)
        && preg_match('/^guest_(name|first_name|middle_name|last_name|second_last_name|age|doc_type|doc_num|phone|country|email)_\d+$/', $fieldKey) === 1
    ) {
        ovf_require_scalar_param($data, $fieldKey, '', $invalidParamMsg, $invalidParamExtra);
    }
}

// Preserve structured `occupants` / `guests` arrays while ensuring each occupant entry only contains scalar values
foreach (['occupants', 'guests'] as $rosterKey) {
    if (!array_key_exists($rosterKey, $data) || $data[$rosterKey] === null) {
        continue;
    }
    if (!is_array($data[$rosterKey])) {
        http_response_code(400);
        send_json_response(false, $invalidParamMsg, $invalidParamExtra);
    }
    foreach ($data[$rosterKey] as $guestEntry) {
        if (!is_array($guestEntry)) {
            http_response_code(400);
            send_json_response(false, $invalidParamMsg, $invalidParamExtra);
        }
        foreach (array_keys($guestEntry) as $entryKey) {
            ovf_require_scalar_param($guestEntry, (string) $entryKey, '', $invalidParamMsg, $invalidParamExtra);
        }
    }
}

// Mathematical CAPTCHA Verification
$captchaErrors = ovf_captcha_error_messages($allTranslations[$lang]['booking'] ?? $allTranslations['en']['booking'] ?? []);
$captchaCheck = verify_captcha_challenge(
    clean_input($captchaChallenge),
    clean_input($captchaSignature),
    clean_input($captchaResponse),
    $captchaSecret,
    $captchaErrors['sign'],
    $captchaErrors['invalid'],
    $captchaErrors['wrong'],
    $captchaErrors['expired'],
    $captchaErrors['replayed']
);
if ($captchaCheck !== true) {
    http_response_code(400);
    send_json_response(false, $captchaCheck);
}

// Extract & validate primary guest email
$fallbackStructuredEmail = '';
if ($topLevelEmail === '') {
    $fallbackStructuredEmail = (string) ($data['occupants'][0]['email'] ?? $data['guests'][0]['email'] ?? '');
}
$primaryEmail = trim($topLevelEmail !== '' ? $topLevelEmail : $fallbackStructuredEmail);

if ($primaryEmail === '' || !filter_var($primaryEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($primaryEmail, 'UTF-8') > GuestRegistryInputValidator::MAX_EMAIL_CHARS) {
    http_response_code(400);
    $emailError = $t['err_guest_email'] ?? '';
    send_json_response(false, $emailError, [
        'errors' => [$emailError],
    ]);
}
$data['guest_email_1'] = $primaryEmail;
$data['primary_guest_email'] = $primaryEmail;

// Extract & validate primary guest phone for modern structured form submissions
$isStructuredSubmission = isset($data['guest_first_name_1']) || isset($data['guest_last_name_1']);
$fallbackStructuredPhone = '';
if ($topLevelPhone === '') {
    $fallbackStructuredPhone = (string) ($data['occupants'][0]['phone'] ?? $data['guests'][0]['phone'] ?? '');
}
$primaryPhone = trim($topLevelPhone !== '' ? $topLevelPhone : $fallbackStructuredPhone);

if ($isStructuredSubmission) {
    if (
        $primaryPhone === ''
        || mb_strlen($primaryPhone, 'UTF-8') < GuestRegistryInputValidator::MIN_PHONE_CHARS
        || mb_strlen($primaryPhone, 'UTF-8') > GuestRegistryInputValidator::MAX_PHONE_CHARS
    ) {
        http_response_code(400);
        $phoneError = $t['err_guest_phone_primary'] ?? 'Please provide a valid phone number for the primary guest.';
        send_json_response(false, $phoneError, [
            'errors' => [$phoneError],
        ]);
    }
} elseif ($primaryPhone !== '') {
    if (
        mb_strlen($primaryPhone, 'UTF-8') < GuestRegistryInputValidator::MIN_PHONE_CHARS
        || mb_strlen($primaryPhone, 'UTF-8') > GuestRegistryInputValidator::MAX_PHONE_CHARS
    ) {
        http_response_code(400);
        $phoneError = sprintf($t['err_guest_phone'] ?? 'Please enter a valid phone number for Guest %d (6-30 characters).', 1);
        send_json_response(false, $phoneError, [
            'errors' => [$phoneError],
        ]);
    }
}

if ($primaryPhone !== '') {
    $data['guest_phone_1'] = $primaryPhone;
    $data['phone'] = $primaryPhone;
}

// Validate per-Guest fields (multibyte character bounds & localized per-Guest errors)
$guestValidationFailure = GuestRegistryInputValidator::validateGuests($data, $primaryEmail);
if ($guestValidationFailure !== null) {
    $errorKey = $guestValidationFailure['key'];
    $guestIdx = $guestValidationFailure['guest_index'];
    $fallbackTemplates = [
        'err_guest_name' => 'Please enter a valid name for Guest %d (2-100 characters).',
        'err_guest_age' => 'Please enter a valid age (0-120) for Guest %d.',
        'err_guest_doc_type' => 'Invalid document type for Guest %d.',
        'err_guest_doc' => 'Please enter a valid document number for Guest %d.',
        'err_guest_email' => 'Please provide a valid email address for the primary guest.',
        'err_guest_phone_primary' => 'Please provide a valid phone number for the primary guest.',
        'err_guest_phone' => 'Please enter a valid phone number for Guest %d (6-30 characters).',
    ];
    $template = $t[$errorKey] ?? ($fallbackTemplates[$errorKey] ?? 'Validation failed.');
    $localizedError = str_contains($template, '%d') ? sprintf($template, $guestIdx) : $template;
    http_response_code(400);
    send_json_response(false, $localizedError, [
        'errors' => [$localizedError],
    ]);
}

// Database & Service Resolution
try {
    if (isset($GLOBALS['TEST_LIFECYCLE_SERVICE']) && $GLOBALS['TEST_LIFECYCLE_SERVICE'] instanceof GuestLifecycleFulfillmentServiceInterface) {
        $service = $GLOBALS['TEST_LIFECYCLE_SERVICE'];
    } else {
        if (isset($GLOBALS['TEST_PDO']) && $GLOBALS['TEST_PDO'] instanceof PDO) {
            $pdo = $GLOBALS['TEST_PDO'];
        } else {
            $config = require __DIR__ . '/config.php';
            $pdo = get_db_connection($config['db']);
        }

        $mailSender = null;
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

        $clearanceRepo = new PdoCondominiumClearanceRepository($pdo);
        /** @var HttpTransportInterface $clearanceTransport */
        $clearanceTransport = (isset($GLOBALS['TEST_CLEARANCE_TRANSPORT']) && $GLOBALS['TEST_CLEARANCE_TRANSPORT'] instanceof HttpTransportInterface)
            ? $GLOBALS['TEST_CLEARANCE_TRANSPORT']
            : new CurlHttpTransport();
        $clearanceSync = new HuespedManagerClearanceSync(
            repository: $clearanceRepo,
            transport: $clearanceTransport,
            notificationService: $notificationService
        );

        $service = GuestLifecycleFulfillmentService::createDefault($pdo, [
            'email_sender' => $mailSender,
            'condominium_clearance_sync' => $clearanceSync,
            'admin_notification_service' => $notificationService,
        ]);
    }

    $submission = GuestRegistrySubmission::fromArray($data);
    $result = $service->submitRegistry($submission);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    send_json_response(false, $e->getMessage(), [
        'errors' => [$e->getMessage()],
    ]);
} catch (Throwable $e) {
    error_log('[Registry Processor Error] ' . $e->getMessage());
    http_response_code(500);
    send_json_response(false, 'Internal server error processing guest registration.');
}

if (!$result->success) {
    $firstError = !empty($result->errors) ? $result->errors[0] : 'Validation failed';
    http_response_code(400);
    send_json_response(false, $firstError, [
        'errors' => $result->errors,
    ]);
}

http_response_code(200);
send_json_response(true, $successMessage, [
    'door_code' => $result->doorCode,
    'guide_url' => $result->guideUrl,
    'reservation_code' => $result->reservation->reservationUid ?? $submission->reservationCode,
]);
