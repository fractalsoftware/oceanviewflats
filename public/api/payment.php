<?php
/**
 * OceanViewFlats - Secure Direct Booking & MercadoPago Checkout Processor
 * PHP 8 Compatible HTTP Adapter
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/utils.php';

use OceanViewFlats\Domain\Fulfillment\MaskedLogEmailSender;
use OceanViewFlats\Domain\Payment\BookingPaymentRequest;
use OceanViewFlats\Domain\Support\AppEnvironment;
use OceanViewFlats\Infrastructure\Reservation\ReservationLifecycleEngineFactory;

// Enforce security headers & CORS policy dynamically
enforce_security_headers_and_cors(['POST', 'OPTIONS']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ovf_record_abuse_strike('method_not_allowed');
    http_response_code(405);
    send_json_response(false, 'Method Not Allowed');
}

// Enforce valid referer origin (prevents direct address bar typing)
enforce_referer_check();

$config = require __DIR__ . '/config.php';

// Fail closed if CAPTCHA_SECRET is not configured outside explicit local/test environments
$captchaSecret = require_captcha_secret();

// Read JSON input from request body
$rawInput = file_get_contents('php://input');
if (($rawInput === false || $rawInput === '') && PHP_SAPI === 'cli' && defined('STDIN')) {
    $rawInput = @stream_get_contents(STDIN);
}
$data = !empty($rawInput) ? json_decode((string) $rawInput, true) : [];
if (!is_array($data)) {
    $data = [];
}

// Validate language and load translations
$invalidParamMsg = 'Invalid request parameter format: expected scalar values.';
$lang = ovf_require_request_lang($data, $invalidParamMsg);
$allTranslations = require __DIR__ . '/translations.php';
$t = $allTranslations[$lang]['booking'] ?? $allTranslations['en']['booking'];

// Honeypot check
$honeypot = ovf_require_scalar_param($data, 'website_url', '', $invalidParamMsg);
if ($honeypot !== '') {
    send_json_response(true, 'Booking request received.');
}

// Enforce rate limiting
enforce_rate_limit('ovf_payments_rate_limits.json', 5, 600, $t['err_rate_limit']);

// Validate scalar checkout & CAPTCHA parameters before verification or domain delegation
$paymentToken = clean_input(ovf_require_scalar_param($data, 'payment_token', '', $invalidParamMsg));
$reservationUidInput = clean_input(ovf_require_scalar_param($data, 'reservation_uid', '', $invalidParamMsg));
$propertyIdInput = clean_input(ovf_require_scalar_param($data, 'property_id', '', $invalidParamMsg));
$checkInInput = clean_input(ovf_require_scalar_param($data, 'check_in', '', $invalidParamMsg));
$checkOutInput = clean_input(ovf_require_scalar_param($data, 'check_out', '', $invalidParamMsg));
$captchaChallengeInput = clean_input(ovf_require_scalar_param($data, 'captcha_challenge', '', $invalidParamMsg));
$captchaSignatureInput = clean_input(ovf_require_scalar_param($data, 'captcha_signature', '', $invalidParamMsg));
$captchaResponseInput = clean_input(ovf_require_scalar_param($data, 'captcha_response', '', $invalidParamMsg));

foreach ([
    'guest_name',
    'guest_email',
    'guest_phone',
    'payment_method_id',
    'token',
    'installments',
    'issuer_id',
    'identification_type',
    'identification_number',
    'financial_institution',
    'client_ip',
    'idempotency_key',
] as $scalarField) {
    ovf_require_scalar_param($data, $scalarField, '', $invalidParamMsg);
}
ovf_require_scalar_param($data, ['privacy_policy_version', 'privacyPolicyVersion'], '', $invalidParamMsg);

foreach (['privacy_consent', 'privacyConsent'] as $consentKey) {
    if (array_key_exists($consentKey, $data) && $data[$consentKey] !== null && !is_bool($data[$consentKey])) {
        ovf_require_scalar_param($data, $consentKey, '', $invalidParamMsg);
    }
}

/**
 * Validates an optional associative-array nested JSON object and returns it, or null when absent/null.
 *
 * @param array<string|int, mixed> $source
 * @return array<string|int, mixed>|null
 */
$requireOptionalObject = static function (array $source, string $key) use ($invalidParamMsg): ?array {
    if (!array_key_exists($key, $source) || $source[$key] === null) {
        return null;
    }
    $value = $source[$key];
    if (!is_array($value) || ($value !== [] && array_is_list($value))) {
        http_response_code(400);
        send_json_response(false, $invalidParamMsg);
    }

    return $value;
};

$payer = $requireOptionalObject($data, 'payer');
if ($payer !== null) {
    ovf_require_scalar_param($payer, 'email', '', $invalidParamMsg);
    $payerIdentification = $requireOptionalObject($payer, 'identification');
    if ($payerIdentification !== null) {
        ovf_require_scalar_param($payerIdentification, 'type', '', $invalidParamMsg);
        ovf_require_scalar_param($payerIdentification, 'number', '', $invalidParamMsg);
    }
}

$transactionDetails = $requireOptionalObject($data, 'transaction_details');
if ($transactionDetails !== null) {
    ovf_require_scalar_param($transactionDetails, 'financial_institution', '', $invalidParamMsg);
}

// Mathematical CAPTCHA or single-use stay-bound payment continuation token verification
$captchaErrors = ovf_captcha_error_messages($t);
if ($paymentToken !== '') {
    $captchaCheck = verify_payment_captcha_token(
        $paymentToken,
        $reservationUidInput,
        $propertyIdInput,
        $checkInInput,
        $checkOutInput,
        $captchaSecret,
        $captchaErrors['sign'],
        $captchaErrors['expired'],
        $captchaErrors['replayed']
    );
} else {
    $captchaCheck = verify_captcha_challenge(
        $captchaChallengeInput,
        $captchaSignatureInput,
        $captchaResponseInput,
        $captchaSecret,
        $captchaErrors['sign'],
        $captchaErrors['invalid'],
        $captchaErrors['wrong'],
        $captchaErrors['expired'],
        $captchaErrors['replayed']
    );
}
if ($captchaCheck !== true) {
    http_response_code(400);
    send_json_response(false, $captchaCheck);
}

// Connect to database and delegate to domain processor
try {
    $pdo = $GLOBALS['TEST_PDO'] ?? get_db_connection($config['db']);

    $request = BookingPaymentRequest::fromArray($data, $lang, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $engineOptions = [];
    if (isset($config['mercadopago']['access_token']) && is_string($config['mercadopago']['access_token'])) {
        $engineOptions['mpAccessToken'] = $config['mercadopago']['access_token'];
    }
    if (isset($GLOBALS['TEST_PAYMENT_GATEWAY'])) {
        $engineOptions['paymentGateway'] = $GLOBALS['TEST_PAYMENT_GATEWAY'];
    }

    if (isset($GLOBALS['TEST_EMAIL_SENDER'])) {
        $engineOptions['emailSender'] = $GLOBALS['TEST_EMAIL_SENDER'];
    } elseif (AppEnvironment::isNonProduction(allowPhpUnit: false)) {
        $engineOptions['emailSender'] = new MaskedLogEmailSender();
    }

    if (isset($GLOBALS['TEST_CACHE_DIR']) && is_string($GLOBALS['TEST_CACHE_DIR'])) {
        $engineOptions['cacheDir'] = $GLOBALS['TEST_CACHE_DIR'];
    }

    $engine = ReservationLifecycleEngineFactory::create($pdo, $engineOptions);
    $result = $engine->settleDirectCheckout($request);

    http_response_code($result->httpStatusCode);
    send_json_response($result->success, $result->message, $result->extra);
} catch (Throwable $e) {
    error_log('[Payment API Error] ' . $e->getMessage());
    http_response_code(500);
    send_json_response(false, 'Internal server error processing payment.');
}
