<?php
/**
 * OceanViewFlats Secure Contact Form Processor
 * PHP 8 Compatible
 */

declare(strict_types=1);

// 1. Load Shared Utilities & Configuration
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/utils.php';

use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Security\PiiMasker;
use OceanViewFlats\Domain\Support\AppEnvironment;

// Configuration from Environment Variables ($_ENV)
if (!defined('RECIPIENT_EMAIL')) {
    $initialRecipient = $_ENV['RECIPIENT_EMAIL'] ?? $_SERVER['RECIPIENT_EMAIL'] ?? getenv('RECIPIENT_EMAIL');
    define(
        'RECIPIENT_EMAIL',
        (is_string($initialRecipient) && trim($initialRecipient) !== '') ? trim($initialRecipient) : 'recipe@mail.com'
    );
}

const RATE_LIMIT_FILE = 'ovf_rate_limits.json';
const MAX_SUBMISSIONS = 3;
const RATE_LIMIT_WINDOW = 600; // 10 minutes (600 seconds)

// Enforce security headers & CORS policy dynamically
enforce_security_headers_and_cors(['GET', 'POST', 'OPTIONS']);

// Enforce cross-endpoint abuse cooldown immediately after method validation
ovf_enforce_abuse_cooldown();

$invalidParamMsg = 'Invalid request parameter format: expected scalar values.';
$action = ovf_require_scalar_param($_GET, 'action', '', $invalidParamMsg);

// 2. Check if the request is for generating a new captcha challenge
if ($action === 'captcha') {
    ovf_require_request_lang([], $invalidParamMsg);
    $captchaSecret = require_captcha_secret();
    $captcha = generate_captcha_challenge($captchaSecret);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($captcha);
    exit;
}

// 3. Reject non-POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ovf_record_abuse_strike('method_not_allowed');
    http_response_code(405);
    send_json_response(false, 'Method Not Allowed');
}

// Enforce referer check for actual submissions (prevent direct script browsing)
enforce_referer_check();

// Fail closed if CAPTCHA_SECRET is not configured outside explicit local/test environments
$captchaSecret = require_captcha_secret();

// Load Unified Translations after validating scalar locale input
$all_translations = require __DIR__ . '/translations.php';
$lang = ovf_require_request_lang($_POST, $invalidParamMsg);
$t = $all_translations[$lang]['contact'];
$bookingT = $all_translations[$lang]['booking'] ?? $all_translations['en']['booking'];

$is_ajax = is_ajax_request();

// 4. Honeypot check (Abuse prevention)
$honeypot = ovf_require_scalar_param($_POST, 'website_url', '', $invalidParamMsg);
if ($honeypot !== '') {
    if ($is_ajax) {
        send_json_response(true, $t['msg_success']);
    } else {
        header('Location: /contact/?success=1');
        exit;
    }
}

// 5. Rate Limiting (Abuse prevention)
enforce_rate_limit(RATE_LIMIT_FILE, MAX_SUBMISSIONS, RATE_LIMIT_WINDOW, $t['err_send_failed']);

// 6. Input Validation & Sanitization
$name = ovf_require_scalar_param($_POST, 'name', '', $invalidParamMsg);
$email = ovf_require_scalar_param($_POST, 'email', '', $invalidParamMsg);
$phone_country_code = ovf_require_scalar_param($_POST, 'phone_country_code', '', $invalidParamMsg);
$phone_number = ovf_require_scalar_param($_POST, 'phone_number', '', $invalidParamMsg);
$check_in = ovf_require_scalar_param($_POST, 'check_in', '', $invalidParamMsg);
$check_out = ovf_require_scalar_param($_POST, 'check_out', '', $invalidParamMsg);
$message = ovf_require_scalar_param($_POST, 'message', '', $invalidParamMsg);
$privacy_consent_raw = ovf_require_scalar_param($_POST, 'privacy_consent', '', $invalidParamMsg);
$privacy_policy_version_raw = ovf_require_scalar_param($_POST, 'privacy_policy_version', PRIVACY_POLICY_VERSION, $invalidParamMsg);

// Captcha inputs
$captcha_challenge = ovf_require_scalar_param($_POST, 'captcha_challenge', '', $invalidParamMsg);
$captcha_signature = ovf_require_scalar_param($_POST, 'captcha_signature', '', $invalidParamMsg);
$captcha_response = ovf_require_scalar_param($_POST, 'captcha_response', '', $invalidParamMsg);

// Verify Captcha
$captchaErrors = ovf_captcha_error_messages($bookingT);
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

// Verify Personal Data Authorization (Ley 1581 of 2012)
$has_privacy_consent = PiiMasker::isTruthyConsent($privacy_consent_raw);
if (!$has_privacy_consent) {
    http_response_code(400);
    send_json_response(false, $t['err_privacy_consent']);
}

// Sanitize inputs using shared utils
$name = clean_input($name);
$email = filter_var(trim($email), FILTER_VALIDATE_EMAIL);
$phone_country_code = preg_replace('/[^\+\d]/', '', $phone_country_code) ?? '';
$phone_number = preg_replace('/[^\d\s\-\(\)]/', '', $phone_number) ?? '';
$message = clean_input($message);

if (empty($name) || strlen($name) < 2 || strlen($name) > 100) {
    send_json_response(false, $t['err_name']);
}

if (!$email) {
    send_json_response(false, $t['err_email']);
}

if (empty($phone_number) || strlen($phone_number) < 6 || strlen($phone_number) > 20) {
    send_json_response(false, $t['err_phone']);
}

$full_phone = $phone_country_code . ' ' . $phone_number;

// Validate optional dates
if (!empty($check_in)) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $check_in) || strtotime($check_in) === false) {
        send_json_response(false, $t['err_dates_format']);
    }
}
if (!empty($check_out)) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $check_out) || strtotime($check_out) === false) {
        send_json_response(false, $t['err_dates_format']);
    }
}
if (!empty($check_in) && !empty($check_out)) {
    if (strtotime($check_in) >= strtotime($check_out)) {
        send_json_response(false, $t['err_dates_invalid']);
    }
}

if (empty($message) || strlen($message) < 10) {
    send_json_response(false, $t['err_message_short']);
}
if (strlen($message) > 5000) {
    send_json_response(false, $t['err_message_long']);
}

// 7. Safe Email Construction
$clean_name = strip_newlines($name);
$clean_email = strip_newlines($email);
$clean_phone = strip_newlines($full_phone);

$subject = sprintf($t['email_subject'], $clean_name);
$subject = strip_newlines($subject);

$email_body = $t['email_intro'] . "\n\n";
$email_body .= "--------------------------------------------------\n";
$email_body .= "Name:       $clean_name\n";
$email_body .= "Email:      $clean_email\n";
$email_body .= "Phone:      $clean_phone\n";
if (!empty($check_in)) {
    $email_body .= "Check-in:   $check_in\n";
}
if (!empty($check_out)) {
    $email_body .= "Check-out:  $check_out\n";
}
$email_body .= "--------------------------------------------------\n\n";
$email_body .= "Message:\n$message\n\n";
$email_body .= "--------------------------------------------------\n";
$client_ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
$clean_policy_version = strip_newlines(clean_input((string) $privacy_policy_version_raw));
if ($clean_policy_version === '') {
    $clean_policy_version = PRIVACY_POLICY_VERSION;
}
$consent_timestamp = (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d H:i:s P');
$email_body .= "IP Address:             " . $client_ip . "\n";
$email_body .= "Privacy Policy Version: " . $clean_policy_version . "\n";
$email_body .= "Privacy Consent At:     " . $consent_timestamp . "\n";
$email_body .= "Privacy Consent IP:     " . $client_ip . "\n";

$headers = [
    'From' => 'no-reply@oceanviewflats.com',
    'Reply-To' => "$clean_name <$clean_email>",
    'Content-Type' => 'text/plain; charset=UTF-8',
    'X-Mailer' => 'PHP/' . phpversion()
];

// Resolve EmailSenderInterface (supports TEST_EMAIL_SENDER and legacy __ovf_contact_mail_callback test hooks)
if (isset($GLOBALS['TEST_EMAIL_SENDER']) && $GLOBALS['TEST_EMAIL_SENDER'] instanceof EmailSenderInterface) {
    $mailSender = $GLOBALS['TEST_EMAIL_SENDER'];
} elseif (isset($GLOBALS['__ovf_contact_mail_callback']) && is_callable($GLOBALS['__ovf_contact_mail_callback'])) {
    $mailCallback = Closure::fromCallable($GLOBALS['__ovf_contact_mail_callback']);
    $mailSender = new class ($mailCallback) implements EmailSenderInterface {
        public function __construct(private readonly Closure $callback)
        {
        }

        /**
         * @param array<string, string> $headers
         */
        public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
        {
            return (bool) ($this->callback)($to, $subject, $htmlBody, $headers);
        }
    };
} else {
    $mailSender = AppEnvironment::isNonProduction(allowPhpUnit: false)
        ? new MaskedLogEmailSender()
        : new PhpMailSender();
}

// Connect to MySQL inside a guarded try/catch to route via AdminNotificationDispatcher (ADR 0017)
$pdo = null;
try {
    if (isset($GLOBALS['TEST_PDO']) && $GLOBALS['TEST_PDO'] instanceof PDO) {
        $pdo = $GLOBALS['TEST_PDO'];
    } else {
        $config = require __DIR__ . '/config.php';
        if (
            !is_array($config)
            || !isset($config['db'])
            || !is_array($config['db'])
            || !isset($config['db']['host'], $config['db']['dbname'], $config['db']['user'], $config['db']['pass'])
            || !is_string($config['db']['host'])
            || !is_string($config['db']['dbname'])
            || !is_string($config['db']['user'])
            || !is_string($config['db']['pass'])
        ) {
            throw new RuntimeException('Database configuration is unavailable.');
        }

        $pdo = get_db_connection([
            'host' => $config['db']['host'],
            'dbname' => $config['db']['dbname'],
            'user' => $config['db']['user'],
            'pass' => $config['db']['pass'],
        ]);
    }
} catch (Throwable $e) {
    error_log('[Contact Processor DB Fallback] ' . $e->getMessage());
    $pdo = null;
}

$envRecipient = $_ENV['RECIPIENT_EMAIL'] ?? $_SERVER['RECIPIENT_EMAIL'] ?? getenv('RECIPIENT_EMAIL');
$fallbackRecipient = (is_string($envRecipient) && trim($envRecipient) !== '')
    ? trim($envRecipient)
    : RECIPIENT_EMAIL;

$ledgerSubject = 'New Contact Inquiry - OceanViewFlats';
$dedupeKey = 'contact_inquiry:' . bin2hex(random_bytes(12));

$success = false;
$needsEmergencyFallback = ($pdo === null);

if ($pdo !== null) {
    $trackingSender = new class ($mailSender) implements EmailSenderInterface {
        public int $sentCount = 0;

        public function __construct(private readonly EmailSenderInterface $inner)
        {
        }

        /**
         * @param array<string, string> $headers
         */
        public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
        {
            $result = $this->inner->send($to, $subject, $htmlBody, $headers);
            if ($result) {
                $this->sentCount++;
            }
            return $result;
        }
    };

    try {
        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $pdo,
            emailSender: $trackingSender,
            fallbackEmail: $fallbackRecipient
        );
        $dispatchResult = $dispatcher->dispatch(
            category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
            eventType: 'contact_inquiry',
            dedupeKey: $dedupeKey,
            subject: $subject,
            htmlBody: $email_body,
            headers: $headers,
            ledgerSubject: $ledgerSubject
        );

        if ($dispatchResult->totalAttempted() > 0) {
            $success = $dispatchResult->hasDeliveries();
        } else {
            $needsEmergencyFallback = true;
        }
    } catch (Throwable $e) {
        error_log('[Contact Processor DB Fallback] ' . $e->getMessage());
        if ($trackingSender->sentCount > 0) {
            // At least one Admin User already received the inquiry; never double-send to RECIPIENT_EMAIL
            $success = true;
        } else {
            $needsEmergencyFallback = true;
        }
    }
}

if ($needsEmergencyFallback) {
    try {
        $success = $mailSender->send($fallbackRecipient, $subject, $email_body, $headers);
    } catch (Throwable $e) {
        error_log('[Contact Processor Error] ' . $e->getMessage());
        $success = false;
    }
}

if ($success) {
    if ($is_ajax) {
        send_json_response(true, $t['msg_success']);
    } else {
        $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
        if ($referer === '') {
            $referer = '/contact/';
        }
        $redirect = strtok($referer, '?') . '?success=1';
        header("Location: $redirect");
        exit;
    }
} else {
    http_response_code(500);
    send_json_response(false, $t['err_send_failed']);
}
