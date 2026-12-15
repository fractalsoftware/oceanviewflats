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
$normalizeInput = static function (string $val): string {
    $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $val);
    return trim($cleaned !== null ? $cleaned : $val);
};

$sanitizedData = [];
foreach ($data as $key => $val) {
    if (is_string($val)) {
        $sanitizedData[$key] = $normalizeInput($val);
    } elseif (is_array($val)) {
        $sanitizedData[$key] = array_map(static function ($item) use ($normalizeInput) {
            if (is_array($item)) {
                return array_map(static fn ($v) => is_string($v) ? $normalizeInput($v) : $v, $item);
            }
            return is_string($item) ? $normalizeInput($item) : $item;
        }, $val);
    } else {
        $sanitizedData[$key] = $val;
    }
}
$data = $sanitizedData;

// Validate language and load translations
$lang = get_validated_lang((string) ($data['lang'] ?? ''));
$data['lang'] = $lang;
$allTranslations = require __DIR__ . '/translations.php';
$t = $allTranslations[$lang]['registry'] ?? $allTranslations['en']['registry'];
$successMessage = $t['msg_success'] ?? 'Registration successfully processed.';

// Honeypot check (Abuse prevention)
if (!empty($data['website_hp']) || !empty($data['website_url'])) {
    send_json_response(true, $successMessage);
}

// Rate Limiting (Abuse prevention)
const RATE_LIMIT_FILE = 'ovf_registry_rate_limits.json';
const MAX_SUBMISSIONS = 5;
const RATE_LIMIT_WINDOW = 600; // 10 minutes

enforce_rate_limit(RATE_LIMIT_FILE, MAX_SUBMISSIONS, RATE_LIMIT_WINDOW, $t['err_rate_limit'] ?? 'Too many requests. Please wait a few minutes and try again.');

// Mathematical CAPTCHA Verification
$captchaErrors = ovf_captcha_error_messages($allTranslations[$lang]['booking'] ?? $allTranslations['en']['booking'] ?? []);
$captchaCheck = verify_captcha_challenge(
    clean_input((string) ($data['captcha_challenge'] ?? '')),
    clean_input((string) ($data['captcha_signature'] ?? '')),
    clean_input((string) ($data['captcha_response'] ?? '')),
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
$primaryEmail = trim((string) (
    $data['guest_email_1']
    ?? $data['guest_email']
    ?? $data['primary_email']
    ?? $data['primary_guest_email']
    ?? ($data['occupants'][0]['email'] ?? '')
));

if ($primaryEmail === '' || !filter_var($primaryEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($primaryEmail, 'UTF-8') > 100) {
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
$primaryPhone = trim((string) (
    $data['guest_phone_1']
    ?? $data['guest_phone']
    ?? $data['phone']
    ?? ($data['occupants'][0]['phone'] ?? '')
));

if ($isStructuredSubmission) {
    if ($primaryPhone === '' || mb_strlen($primaryPhone, 'UTF-8') < 6 || mb_strlen($primaryPhone, 'UTF-8') > 30) {
        http_response_code(400);
        $phoneError = $t['err_guest_phone_primary'] ?? 'Please provide a valid phone number for the primary guest.';
        send_json_response(false, $phoneError, [
            'errors' => [$phoneError],
        ]);
    }
} elseif ($primaryPhone !== '') {
    if (mb_strlen($primaryPhone, 'UTF-8') < 6 || mb_strlen($primaryPhone, 'UTF-8') > 30) {
        http_response_code(400);
        $phoneError = sprintf($t['err_guest_phone'] ?? 'Please enter a valid phone number for Guest %d.', 1);
        send_json_response(false, $phoneError, [
            'errors' => [$phoneError],
        ]);
    }
}

if ($primaryPhone !== '') {
    $data['guest_phone_1'] = $primaryPhone;
    $data['phone'] = $primaryPhone;
}

// Validate companion phone numbers if provided
$guestCountRaw = $data['guest_count'] ?? 1;
$guestCount = min(12, max(1, (int)$guestCountRaw));
for ($i = 2; $i <= $guestCount; $i++) {
    $compPhone = trim((string)($data["guest_phone_{$i}"] ?? ''));
    if ($compPhone !== '' && (mb_strlen($compPhone, 'UTF-8') < 6 || mb_strlen($compPhone, 'UTF-8') > 30)) {
        http_response_code(400);
        $phoneError = sprintf($t['err_guest_phone'] ?? 'Please enter a valid phone number for Guest %d.', $i);
        send_json_response(false, $phoneError, [
            'errors' => [$phoneError],
        ]);
    }
}

// Validate per-Guest fields with multibyte character counts and localized error messages
$validateGuestEntry = static function (
    int $guestIndex,
    string $resolvedName,
    mixed $rawAge,
    string $docNum,
    ?string $phone
) use ($t): ?string {
    $nameLen = mb_strlen(trim($resolvedName), 'UTF-8');
    if ($nameLen < 2 || $nameLen > 100) {
        return sprintf($t['err_guest_name'] ?? 'Please enter a valid name for Guest %d (2-100 characters).', $guestIndex);
    }

    $ageStr = is_int($rawAge) ? (string) $rawAge : trim((string) $rawAge);
    if ($ageStr === '' || !preg_match('/^\d{1,3}$/', $ageStr) || (int) $ageStr < 0 || (int) $ageStr > 120) {
        return sprintf($t['err_guest_age'] ?? 'Please enter a valid age (0-120) for Guest %d.', $guestIndex);
    }

    $docLen = mb_strlen(trim($docNum), 'UTF-8');
    if ($docLen < 2 || $docLen > 50) {
        return sprintf($t['err_guest_doc'] ?? 'Please enter a valid document number for Guest %d.', $guestIndex);
    }

    if ($phone !== null && trim($phone) !== '') {
        $phoneLen = mb_strlen(trim($phone), 'UTF-8');
        if ($phoneLen < 6 || $phoneLen > 30) {
            return $guestIndex === 1
                ? ($t['err_guest_phone_primary'] ?? 'Please provide a valid phone number for the primary guest.')
                : sprintf($t['err_guest_phone'] ?? 'Please enter a valid phone number for Guest %d (6-30 characters).', $guestIndex);
        }
    }

    return null;
};

if (isset($data['occupants']) && is_array($data['occupants'])) {
    foreach ($data['occupants'] as $idx => $item) {
        if (!is_array($item)) {
            continue;
        }
        $guestIdx = (int) ($item['index'] ?? (is_int($idx) ? $idx + 1 : 1));
        $name = trim((string) ($item['name'] ?? $item['full_name'] ?? $item["guest_name_{$guestIdx}"] ?? $item['guest_name'] ?? ''));
        if ($name === '') {
            $name = trim(implode(' ', array_filter([
                trim((string) ($item['first_name'] ?? $item['firstName'] ?? $item['guest_first_name'] ?? $item["guest_first_name_{$guestIdx}"] ?? '')),
                trim((string) ($item['middle_name'] ?? $item['middleName'] ?? $item['guest_middle_name'] ?? $item["guest_middle_name_{$guestIdx}"] ?? '')),
                trim((string) ($item['last_name'] ?? $item['lastName'] ?? $item['guest_last_name'] ?? $item["guest_last_name_{$guestIdx}"] ?? '')),
                trim((string) ($item['second_last_name'] ?? $item['secondLastName'] ?? $item['guest_second_last_name'] ?? $item["guest_second_last_name_{$guestIdx}"] ?? '')),
            ])));
        }
        $rawAge = $item['age'] ?? $item["guest_age_{$guestIdx}"] ?? '';
        $docNum = (string) ($item['doc_num'] ?? $item['docNum'] ?? $item['doc_number'] ?? $item["guest_doc_num_{$guestIdx}"] ?? '');
        $occPhone = isset($item['phone']) || isset($item['guest_phone']) || isset($item["guest_phone_{$guestIdx}"])
            ? (string) ($item['phone'] ?? $item['guest_phone'] ?? $item["guest_phone_{$guestIdx}"])
            : null;
        $guestError = $validateGuestEntry($guestIdx, $name, $rawAge, $docNum, $occPhone);
        if ($guestError !== null) {
            http_response_code(400);
            send_json_response(false, $guestError, ['errors' => [$guestError]]);
        }
    }
} elseif (isset($data['guests']) && is_array($data['guests'])) {
    foreach ($data['guests'] as $idx => $item) {
        if (!is_array($item)) {
            continue;
        }
        $guestIdx = (int) ($item['index'] ?? (is_int($idx) ? $idx + 1 : 1));
        $name = trim((string) ($item['name'] ?? $item['full_name'] ?? $item["guest_name_{$guestIdx}"] ?? $item['guest_name'] ?? ''));
        if ($name === '') {
            $name = trim(implode(' ', array_filter([
                trim((string) ($item['first_name'] ?? $item['firstName'] ?? $item['guest_first_name'] ?? $item["guest_first_name_{$guestIdx}"] ?? '')),
                trim((string) ($item['middle_name'] ?? $item['middleName'] ?? $item['guest_middle_name'] ?? $item["guest_middle_name_{$guestIdx}"] ?? '')),
                trim((string) ($item['last_name'] ?? $item['lastName'] ?? $item['guest_last_name'] ?? $item["guest_last_name_{$guestIdx}"] ?? '')),
                trim((string) ($item['second_last_name'] ?? $item['secondLastName'] ?? $item['guest_second_last_name'] ?? $item["guest_second_last_name_{$guestIdx}"] ?? '')),
            ])));
        }
        $rawAge = $item['age'] ?? $item["guest_age_{$guestIdx}"] ?? '';
        $docNum = (string) ($item['doc_num'] ?? $item['docNum'] ?? $item['doc_number'] ?? $item["guest_doc_num_{$guestIdx}"] ?? '');
        $occPhone = isset($item['phone']) || isset($item['guest_phone']) || isset($item["guest_phone_{$guestIdx}"])
            ? (string) ($item['phone'] ?? $item['guest_phone'] ?? $item["guest_phone_{$guestIdx}"])
            : null;
        $guestError = $validateGuestEntry($guestIdx, $name, $rawAge, $docNum, $occPhone);
        if ($guestError !== null) {
            http_response_code(400);
            send_json_response(false, $guestError, ['errors' => [$guestError]]);
        }
    }
} else {
    $flatGuestCount = min(50, max(1, (int) ($data['guest_count'] ?? 1)));
    for ($i = 1; $i <= $flatGuestCount; $i++) {
        $hasName = isset($data["guest_first_name_{$i}"])
            || isset($data["guest_name_{$i}"])
            || isset($data["guest_last_name_{$i}"]);
        if (!$hasName) {
            continue;
        }
        $name = trim((string) ($data["guest_name_{$i}"] ?? ''));
        if ($name === '') {
            $name = trim(implode(' ', array_filter([
                trim((string) ($data["guest_first_name_{$i}"] ?? '')),
                trim((string) ($data["guest_middle_name_{$i}"] ?? '')),
                trim((string) ($data["guest_last_name_{$i}"] ?? '')),
                trim((string) ($data["guest_second_last_name_{$i}"] ?? '')),
            ])));
        }
        $rawAge = $data["guest_age_{$i}"] ?? '';
        $docNum = (string) ($data["guest_doc_num_{$i}"] ?? '');
        $guestError = $validateGuestEntry($i, $name, $rawAge, $docNum, null);
        if ($guestError !== null) {
            http_response_code(400);
            send_json_response(false, $guestError, ['errors' => [$guestError]]);
        }
    }
}

// Validate optional vehicle fields
$rawCarPlates = trim((string) ($data['car_plates'] ?? $data['carPlates'] ?? ''));
if ($rawCarPlates !== '' && mb_strlen($rawCarPlates, 'UTF-8') > 20) {
    http_response_code(400);
    $platesError = $t['err_car_plates'] ?? 'Car plates cannot exceed 20 characters.';
    send_json_response(false, $platesError, ['errors' => [$platesError]]);
}
$rawCarModel = trim((string) ($data['car_model'] ?? $data['carModel'] ?? ''));
if ($rawCarModel !== '' && mb_strlen($rawCarModel, 'UTF-8') > 100) {
    http_response_code(400);
    $modelError = $t['err_car_model'] ?? 'Car model cannot exceed 100 characters.';
    send_json_response(false, $modelError, ['errors' => [$modelError]]);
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
