<?php
/**
 * OceanViewFlats - Shared API Utility Library
 * PHP 8 Compatible
 * 
 * Unifies core reusable subroutines: Database PDO initialization, inputs sanitization,
 * response dispatching, rate limiting, and mathematical captcha generation & verification.
 */

declare(strict_types=1);

if (!defined('PRIVACY_POLICY_VERSION')) {
    define('PRIVACY_POLICY_VERSION', '2026-10');
}

/**
 * Centrally manages the database connection using PDO.
 * 
 * @param array{host: string, dbname: string, user: string, pass: string} $dbConfig Database credentials mapping.
 * @return PDO Established database connection handle.
 */
function get_db_connection(array $dbConfig): PDO {
    $dsn = "mysql:host={$dbConfig['host']};dbname={$dbConfig['dbname']};charset=utf8mb4";
    return new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

/**
 * Extracts a scalar string parameter from an associative input array (`$_GET`, `$_POST`, or decoded JSON).
 *
 * Accepts a single parameter key or an ordered list of alias keys (e.g., `['property_id', 'property']`).
 * Returns `null` if ANY provided key is present with a non-scalar or boolean value (such as an array
 * or object) so callers can fail closed with HTTP 400 Bad Request instead of triggering PHP TypeError
 * fatals or `Array to string conversion` warnings.
 *
 * Missing keys and explicit `null` values fall through to the next alias or `$default`.
 *
 * @param array<string|int, mixed> $source Input source array (`$_GET`, `$_POST`, decoded JSON).
 * @param string|list<string> $keys Parameter key or ordered alias keys.
 * @param string $default Fallback value when no key is present (or all present keys are `null`).
 * @return string|null String value when valid or defaulted, or `null` when a non-scalar value was supplied.
 */
function ovf_get_scalar_param(array $source, string|array $keys, string $default = ''): ?string {
    $keyList = is_array($keys) ? $keys : [$keys];
    $resolved = null;

    foreach ($keyList as $key) {
        if (!array_key_exists($key, $source)) {
            continue;
        }

        $value = $source[$key];
        if ($value === null) {
            continue;
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            if ($resolved === null) {
                $resolved = (string) $value;
            }
            continue;
        }

        return null;
    }

    return $resolved ?? $default;
}

/**
 * Extracts a scalar string parameter or terminates with an HTTP 400 JSON error when non-scalar.
 *
 * @param array<string|int, mixed> $source Input source array (`$_GET`, `$_POST`, decoded JSON).
 * @param string|list<string> $keys Parameter key or ordered alias keys.
 * @param string $default Fallback value when no key is present (or all present keys are `null`).
 * @param string $errorMessage Error message returned in the HTTP 400 JSON payload.
 * @param array<string, mixed> $extra Optional extra JSON keys merged into the HTTP 400 response.
 * @return string Validated scalar string value.
 */
function ovf_require_scalar_param(
    array $source,
    string|array $keys,
    string $default = '',
    string $errorMessage = 'Invalid parameter format: expected scalar value.',
    array $extra = []
): string {
    $value = ovf_get_scalar_param($source, $keys, $default);
    if ($value === null) {
        ovf_record_abuse_strike('non_scalar_param');
        http_response_code(400);
        send_json_response(false, $errorMessage, $extra);
    }

    return $value;
}

/**
 * Unconditionally validates both query (`$_GET['lang']`) and body (`$bodySource['lang']`) locale inputs
 * as scalars and returns the validated locale code.
 *
 * @param array<string|int, mixed> $bodySource Optional request body array (`$_POST` or decoded JSON).
 * @param string $errorMessage Error message returned in the HTTP 400 JSON payload.
 * @param array<string, mixed> $extra Optional extra JSON keys merged into the HTTP 400 response.
 * @return string Validated locale code (`en`, `es`, `fr`, `it`, `de`, `ja`).
 */
function ovf_require_request_lang(
    array $bodySource = [],
    string $errorMessage = 'Invalid request parameter.',
    array $extra = []
): string {
    $queryLang = ovf_require_scalar_param($_GET, 'lang', '', $errorMessage, $extra);
    $bodyLang = ovf_require_scalar_param($bodySource, 'lang', '', $errorMessage, $extra);

    return get_validated_lang($bodyLang !== '' ? $bodyLang : $queryLang);
}

/**
 * Validates that a Reservation UID lookup token adheres strictly to opaque ASCII token syntax
 * (`^[A-Za-z0-9_-]{3,64}$`) before opening a database connection.
 *
 * Accepts Direct (`ovf_*`), Manual (`res-man-*`), and External (`res-abnb-*`) Reservation UIDs while
 * rejecting SQL injection probes, path traversals, quotes, whitespace, and oversized strings.
 *
 * @param string $code Trimmed raw Reservation UID token.
 * @return bool True when syntactically valid; false otherwise.
 */
function ovf_is_valid_reservation_uid_token(string $code): bool {
    return preg_match('/^[A-Za-z0-9_-]{3,64}$/D', $code) === 1;
}

/**
 * Cleans and sanitizes string inputs to prevent Cross-Site Scripting (XSS).
 * 
 * @param string $data Raw input string.
 * @return string Cleaned and safe sanitization string.
 */
function clean_input(string $data): string {
    return htmlspecialchars(trim(stripslashes($data)), ENT_QUOTES, 'UTF-8');
}

/**
 * Normalizes raw UTF-8 text input by trimming whitespace and stripping ASCII control
 * characters without applying HTML entity encoding prior to validation or storage.
 * Output escaping must be enforced at HTML/email rendering boundaries.
 *
 * @param string $data Raw input string.
 * @return string Normalized UTF-8 string.
 */
function normalize_utf8_input(string $data): string {
    $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $data);
    return trim($cleaned !== null ? $cleaned : $data);
}

/**
 * Strips carriage returns and newlines to prevent email header injection attacks.
 * 
 * @param string $str Raw header input.
 * @return string Stripped line safe for headers.
 */
function strip_newlines(string $str): string {
    return str_replace(["\r", "\n", "%0a", "%0d"], '', $str);
}

/**
 * Dispatches a standard JSON response to the client and terminates execution.
 * 
 * @param bool $success Operation status.
 * @param string $message Narrative text response.
 * @param array<string, mixed> $extra Optional key-value pairs to merge into response.
 * @return never
 */
function send_json_response(bool $success, string $message, array $extra = []): never {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $res = array_merge(['success' => $success], $extra);
    if ($success) {
        $res['message'] = $message;
    } else {
        $res['error'] = $message;
    }
    echo json_encode($res);
    exit;
}

/**
 * Detects if the current request is an AJAX/XMLHttpRequest request.
 * 
 * @return bool True if AJAX, false otherwise.
 */
function is_ajax_request(): bool {
    return (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') 
        || (isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false)
        || (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
}

/**
 * Ensures the Composer autoloader is loaded when CaptchaChallengeService is referenced directly.
 */
function ovf_ensure_captcha_service_loaded(): void {
    if (!class_exists(\OceanViewFlats\Domain\Security\CaptchaChallengeService::class)) {
        $autoloader = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (file_exists($autoloader)) {
            require_once $autoloader;
        }
    }
}

/**
 * Resolves the optional test override for the CAPTCHA nonce store.
 */
function ovf_resolve_captcha_nonce_store(
    ?\OceanViewFlats\Domain\Security\CaptchaNonceStoreInterface $nonceStore = null
): ?\OceanViewFlats\Domain\Security\CaptchaNonceStoreInterface {
    if ($nonceStore !== null) {
        return $nonceStore;
    }

    if (
        isset($GLOBALS['TEST_CAPTCHA_NONCE_STORE'])
        && $GLOBALS['TEST_CAPTCHA_NONCE_STORE'] instanceof \OceanViewFlats\Domain\Security\CaptchaNonceStoreInterface
    ) {
        return $GLOBALS['TEST_CAPTCHA_NONCE_STORE'];
    }

    return null;
}

/**
 * Resolves localized CAPTCHA error messages from the shared booking translation slice.
 *
 * @param array<string, mixed> $bookingTranslations
 * @return array{sign: string, invalid: string, wrong: string, expired: string, replayed: string, unavailable: string}
 */
function ovf_captcha_error_messages(array $bookingTranslations): array {
    return [
        'sign' => is_string($bookingTranslations['err_captcha_sign'] ?? null)
            ? $bookingTranslations['err_captcha_sign']
            : 'Security check failed. Please refresh the page and try again.',
        'invalid' => is_string($bookingTranslations['err_captcha_invalid'] ?? null)
            ? $bookingTranslations['err_captcha_invalid']
            : 'Invalid verification challenge.',
        'wrong' => is_string($bookingTranslations['err_captcha_wrong'] ?? null)
            ? $bookingTranslations['err_captcha_wrong']
            : 'Incorrect answer to the security verification question.',
        'expired' => is_string($bookingTranslations['err_captcha_expired'] ?? null)
            ? $bookingTranslations['err_captcha_expired']
            : 'Security verification expired. Please refresh and solve the new challenge.',
        'replayed' => is_string($bookingTranslations['err_captcha_replayed'] ?? null)
            ? $bookingTranslations['err_captcha_replayed']
            : 'This security verification has already been used. Please solve the new challenge.',
        'unavailable' => is_string($bookingTranslations['err_captcha_unavailable'] ?? null)
            ? $bookingTranslations['err_captcha_unavailable']
            : 'Security verification is temporarily unavailable.',
    ];
}

/**
 * Resolves CAPTCHA_SECRET from environment and fails closed with HTTP 500 JSON when missing in production.
 *
 * @param string|null $errorMessage Optional localized error message returned on HTTP 500 failure.
 * @return string Validated non-empty CAPTCHA signing secret.
 */
function require_captcha_secret(?string $errorMessage = null): string {
    ovf_ensure_captcha_service_loaded();

    $envSecret = getenv('CAPTCHA_SECRET');
    $hasConfiguredSecret = (isset($_ENV['CAPTCHA_SECRET']) && is_string($_ENV['CAPTCHA_SECRET']) && trim($_ENV['CAPTCHA_SECRET']) !== '')
        || (isset($_SERVER['CAPTCHA_SECRET']) && is_string($_SERVER['CAPTCHA_SECRET']) && trim($_SERVER['CAPTCHA_SECRET']) !== '')
        || (is_string($envSecret) && trim($envSecret) !== '');

    if (!$hasConfiguredSecret && class_exists(\OceanViewFlats\Domain\Support\EnvLoader::class)) {
        \OceanViewFlats\Domain\Support\EnvLoader::load();
    }

    try {
        return \OceanViewFlats\Domain\Security\CaptchaChallengeService::resolveSecret();
    } catch (\RuntimeException $e) {
        error_log('[CAPTCHA Configuration Error] ' . $e->getMessage());
        $resolvedMessage = $errorMessage;
        if ($resolvedMessage === null || trim($resolvedMessage) === '') {
            $translationsPath = __DIR__ . '/translations.php';
            if (is_file($translationsPath)) {
                $allTranslations = require $translationsPath;
                $lang = get_validated_lang();
                $bookingT = is_array($allTranslations[$lang]['booking'] ?? null)
                    ? $allTranslations[$lang]['booking']
                    : (is_array($allTranslations['en']['booking'] ?? null) ? $allTranslations['en']['booking'] : []);
                $resolvedMessage = ovf_captcha_error_messages($bookingT)['unavailable'];
            } else {
                $resolvedMessage = 'Security verification is temporarily unavailable.';
            }
        }
        http_response_code(500);
        send_json_response(false, $resolvedMessage);
    }
}

/**
 * Generates an expiring, single-use HMAC-SHA256 mathematical captcha challenge.
 * 
 * @param string $secret Cryptographic signing secret.
 * @param int|null $now Optional Unix timestamp override for deterministic tests.
 * @param int $ttlSeconds Expiration TTL in seconds (default 600 = 10 minutes).
 * @return array{challenge: string, signature: string, expires_at: int} Challenge formula, signed v2 token, and expiry timestamp.
 */
function generate_captcha_challenge(
    string $secret,
    ?int $now = null,
    int $ttlSeconds = \OceanViewFlats\Domain\Security\CaptchaChallengeService::DEFAULT_TTL_SECONDS
): array {
    ovf_ensure_captcha_service_loaded();

    return \OceanViewFlats\Domain\Security\CaptchaChallengeService::generate($secret, $now, $ttlSeconds);
}

/**
 * Verifies the mathematical captcha solution, TTL expiration, and single-use nonce consumption.
 * 
 * @param string $challenge Challenged arithmetic equation.
 * @param string $signature Signed v2 CAPTCHA token.
 * @param string $response Provided user response value.
 * @param string $secret HMAC encryption salt.
 * @param string $errorSign Custom error signature failure text.
 * @param string $errorInvalid Custom invalid formula format text.
 * @param string $errorWrong Custom incorrect math sum text.
 * @param string|null $errorExpired Optional custom expired challenge text.
 * @param string|null $errorReplayed Optional custom replayed challenge text.
 * @param \OceanViewFlats\Domain\Security\CaptchaNonceStoreInterface|null $nonceStore Optional nonce store override.
 * @param int|null $now Optional Unix timestamp override.
 * @return true|string True if valid and atomically consumed, or the matched error message string on failure.
 */
function verify_captcha_challenge(
    string $challenge,
    string $signature,
    string $response,
    string $secret,
    string $errorSign = 'Security check failed. Please refresh the page and try again.',
    string $errorInvalid = 'Invalid verification challenge.',
    string $errorWrong = 'Incorrect answer.',
    ?string $errorExpired = null,
    ?string $errorReplayed = null,
    ?\OceanViewFlats\Domain\Security\CaptchaNonceStoreInterface $nonceStore = null,
    ?int $now = null
): bool|string {
    ovf_ensure_captcha_service_loaded();

    try {
        return \OceanViewFlats\Domain\Security\CaptchaChallengeService::verify(
            challenge: $challenge,
            signature: $signature,
            response: $response,
            secret: $secret,
            nonceStore: ovf_resolve_captcha_nonce_store($nonceStore),
            now: $now,
            errorSign: $errorSign,
            errorInvalid: $errorInvalid,
            errorWrong: $errorWrong,
            errorExpired: $errorExpired,
            errorReplayed: $errorReplayed
        );
    } catch (\RuntimeException $e) {
        error_log('[CAPTCHA Nonce Store Error] ' . $e->getMessage());
        return $errorSign;
    }
}

/**
 * Issues a single-use, expiring, stay-bound payment continuation token after book-request.php
 * verifies the guest's math CAPTCHA.
 */
function issue_payment_captcha_token(
    string $reservationUid,
    string $propertyId,
    string $checkIn,
    string $checkOut,
    string $secret,
    ?int $now = null,
    int $ttlSeconds = \OceanViewFlats\Domain\Security\CaptchaChallengeService::DEFAULT_TTL_SECONDS
): string {
    ovf_ensure_captcha_service_loaded();

    return \OceanViewFlats\Domain\Security\CaptchaChallengeService::issuePaymentToken(
        $reservationUid,
        $propertyId,
        $checkIn,
        $checkOut,
        $secret,
        $now,
        $ttlSeconds
    );
}

/**
 * Verifies and atomically consumes a single-use, stay-bound payment continuation token.
 *
 * @return true|string True when valid and consumed, or error string otherwise.
 */
function verify_payment_captcha_token(
    string $token,
    string $reservationUid,
    string $propertyId,
    string $checkIn,
    string $checkOut,
    string $secret,
    string $errorSign = 'Security check failed. Please refresh the page and try again.',
    ?string $errorExpired = null,
    ?string $errorReplayed = null,
    ?\OceanViewFlats\Domain\Security\CaptchaNonceStoreInterface $nonceStore = null,
    ?int $now = null
): bool|string {
    ovf_ensure_captcha_service_loaded();

    try {
        return \OceanViewFlats\Domain\Security\CaptchaChallengeService::verifyPaymentToken(
            token: $token,
            reservationUid: $reservationUid,
            propertyId: $propertyId,
            checkIn: $checkIn,
            checkOut: $checkOut,
            secret: $secret,
            nonceStore: ovf_resolve_captcha_nonce_store($nonceStore),
            now: $now,
            errorSign: $errorSign,
            errorExpired: $errorExpired,
            errorReplayed: $errorReplayed
        );
    } catch (\RuntimeException $e) {
        error_log('[CAPTCHA Nonce Store Error] ' . $e->getMessage());
        return $errorSign;
    }
}

if (!defined('OVF_RATE_LIMIT_MAX_ENTRIES')) {
    define('OVF_RATE_LIMIT_MAX_ENTRIES', 1000);
}
if (!defined('OVF_ABUSE_STRIKES_FILE')) {
    define('OVF_ABUSE_STRIKES_FILE', 'ovf_api_abuse_strikes.json');
}
if (!defined('OVF_ABUSE_STRIKE_THRESHOLD')) {
    define('OVF_ABUSE_STRIKE_THRESHOLD', 10);
}
if (!defined('OVF_ABUSE_STRIKE_WINDOW_SECONDS')) {
    define('OVF_ABUSE_STRIKE_WINDOW_SECONDS', 600);
}
if (!defined('OVF_ABUSE_COOLDOWN_SECONDS')) {
    define('OVF_ABUSE_COOLDOWN_SECONDS', 1800);
}
if (!defined('OVF_ABUSE_MAX_ENTRIES')) {
    define('OVF_ABUSE_MAX_ENTRIES', 1000);
}

/**
 * Resolves the SHA-256 hash of the caller's REMOTE_ADDR so ephemeral /tmp state stores zero raw IP PII.
 */
function ovf_get_client_ip_hash(): string {
    $remoteAddr = is_string($_SERVER['REMOTE_ADDR'] ?? null) && $_SERVER['REMOTE_ADDR'] !== ''
        ? $_SERVER['REMOTE_ADDR']
        : '127.0.0.1';
    return hash('sha256', $remoteAddr);
}

/**
 * Resolves the current Unix timestamp, respecting deterministic `$GLOBALS['TEST_NOW']` overrides in tests.
 */
function ovf_current_timestamp(): int {
    if (isset($GLOBALS['TEST_NOW'])) {
        if (is_int($GLOBALS['TEST_NOW'])) {
            return $GLOBALS['TEST_NOW'];
        }
        if ($GLOBALS['TEST_NOW'] instanceof \DateTimeInterface) {
            return $GLOBALS['TEST_NOW']->getTimestamp();
        }
        if (is_string($GLOBALS['TEST_NOW']) && trim($GLOBALS['TEST_NOW']) !== '') {
            try {
                return (new \DateTimeImmutable($GLOBALS['TEST_NOW'], new \DateTimeZone('America/Bogota')))->getTimestamp();
            } catch (\Throwable) {
                // Fall back to system clock when override string is not parseable
            }
        }
    }

    return time();
}

/**
 * Coerces a decoded JSON numeric value into an integer Unix timestamp, or returns null when invalid.
 */
function ovf_coerce_int_timestamp(mixed $value): ?int {
    if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
        return (int) $value;
    }

    return null;
}

/**
 * Emits an HTTP 429 Too Many Requests JSON response with a Retry-After header and terminates execution.
 *
 * @return never
 */
function ovf_send_rate_limit_response(int $retryAfter, string $errorMessage): never {
    http_response_code(429);
    if (!headers_sent()) {
        header('Retry-After: ' . max(1, $retryAfter));
    }
    send_json_response(false, $errorMessage);
}

/**
 * Evicts lowest-priority entries from a bounded associative map until its size is at most $maxEntries,
 * preserving $protectHash whenever possible.
 *
 * @template TEntry
 * @param array<string, TEntry> $entries
 * @param-out array<string, TEntry> $entries
 * @param array<string, int> $priorityByHash Ascending eviction priority per key (lowest evicted first).
 * @param int $maxEntries
 * @param string $protectHash Key to retain unless $maxEntries is 1 and it is the only key.
 */
function ovf_evict_bounded_map(array &$entries, array $priorityByHash, int $maxEntries, string $protectHash): void {
    if (count($entries) <= $maxEntries) {
        return;
    }

    asort($priorityByHash, SORT_NUMERIC);

    $evictCount = count($entries) - $maxEntries;
    foreach (array_keys($priorityByHash) as $evictHash) {
        if ($evictCount <= 0) {
            break;
        }
        if ($evictHash === $protectHash && count($entries) > 1) {
            continue;
        }
        if (array_key_exists($evictHash, $entries)) {
            unset($entries[$evictHash]);
            $evictCount--;
        }
    }

    while (count($entries) > $maxEntries) {
        $firstKey = array_key_first($entries);
        if ($firstKey === null) {
            break;
        }
        unset($entries[$firstKey]);
    }
}

/**
 * Atomically reads, mutates, and persists a JSON object file under an exclusive file lock (`flock(LOCK_EX)`).
 *
 * Rejects symlinked targets, enforces `0600` permissions, decodes existing JSON content (passing `mixed` to
 * `$mutator`), writes the array returned by `$mutator` via `ftruncate` + `rewind` + `fwrite` + `fflush`,
 * and always releases the lock and closes the file handle before returning.
 *
 * @param string $path Absolute path to the JSON storage file.
 * @param callable(mixed): array<string, mixed> $mutator Receives decoded JSON data and returns updated state to persist.
 * @param string $logPrefix Prefix used for error_log messages on I/O or lock failure.
 */
function ovf_with_locked_json_store(string $path, callable $mutator, string $logPrefix = '[API Store]'): void {
    if (is_link($path)) {
        error_log($logPrefix . ' Refusing to use symlinked storage file: ' . $path);
        return;
    }

    $fp = @fopen($path, 'c+b');
    if ($fp === false) {
        error_log($logPrefix . ' Unable to open storage file: ' . $path);
        return;
    }

    @chmod($path, 0600);

    try {
        if (!flock($fp, LOCK_EX)) {
            error_log($logPrefix . ' Unable to acquire exclusive lock on storage file: ' . $path);
            return;
        }

        try {
            rewind($fp);
            $raw = stream_get_contents($fp);
            $decoded = ($raw !== false && trim($raw) !== '') ? json_decode($raw, true) : [];

            $updated = $mutator($decoded);

            $encoded = json_encode($updated);
            if ($encoded !== false && ftruncate($fp, 0)) {
                rewind($fp);
                fwrite($fp, $encoded);
                fflush($fp);
            }
        } finally {
            flock($fp, LOCK_UN);
        }
    } finally {
        fclose($fp);
    }
}

/**
 * Enforces the ephemeral cross-endpoint abuse cooldown for the calling IP hash.
 *
 * Reads the shared `/tmp` strike/cooldown store under a shared lock (`flock(LOCK_SH)`),
 * releases the lock and file handle before responding, and emits HTTP 429 with a
 * `Retry-After` header when the caller is within an active cooldown window.
 *
 * @param string $errorMessage Localized HTTP 429 error message.
 * @param string $filename Storage JSON filename inside sys_get_temp_dir().
 */
function ovf_enforce_abuse_cooldown(
    string $errorMessage = 'Too many requests. Please wait a few minutes and try again.',
    string $filename = OVF_ABUSE_STRIKES_FILE
): void {
    $storagePath = rtrim(sys_get_temp_dir(), '/\\') . '/' . ltrim($filename, '/\\');

    if (is_link($storagePath)) {
        error_log('[Abuse Guard] Refusing to use symlinked abuse strikes storage file: ' . $storagePath);
        return;
    }

    if (!file_exists($storagePath)) {
        return;
    }

    $fp = @fopen($storagePath, 'rb');
    if ($fp === false) {
        return;
    }

    $ipHash = ovf_get_client_ip_hash();
    $now = ovf_current_timestamp();
    $retryAfter = 0;

    try {
        if (!flock($fp, LOCK_SH)) {
            return;
        }

        try {
            rewind($fp);
            $raw = stream_get_contents($fp);
            $decoded = ($raw !== false && trim($raw) !== '') ? json_decode($raw, true) : [];

            if (is_array($decoded) && isset($decoded[$ipHash]) && is_array($decoded[$ipHash])) {
                $cooldownUntil = ovf_coerce_int_timestamp($decoded[$ipHash]['cooldown_until'] ?? null) ?? 0;
                if ($cooldownUntil > $now) {
                    $retryAfter = max(1, $cooldownUntil - $now);
                }
            }
        } finally {
            flock($fp, LOCK_UN);
        }
    } finally {
        fclose($fp);
    }

    if ($retryAfter > 0) {
        ovf_send_rate_limit_response($retryAfter, $errorMessage);
    }
}

/**
 * Atomically records a high-confidence scanner abuse strike for the calling IP hash.
 *
 * Persists only SHA-256 IP hashes (zero raw IP PII, zero MySQL writes) in bounded `/tmp`
 * storage under an exclusive file lock (`flock(LOCK_EX)`). Reaching `$strikeThreshold`
 * strikes within `$strikeWindowSeconds` activates a `$cooldownSeconds` cross-endpoint
 * HTTP 429 cooldown for that IP hash.
 *
 * @param string $reason High-confidence signal identifier.
 * @param string $filename Storage JSON filename inside sys_get_temp_dir().
 * @param int $strikeThreshold Strikes required within the rolling window to activate cooldown.
 * @param int $strikeWindowSeconds Rolling strike window in seconds.
 * @param int $cooldownSeconds Cross-endpoint cooldown duration in seconds.
 * @param int $maxEntries Maximum distinct IP hashes persisted in storage.
 * @return int Remaining cooldown duration in seconds if cooldown is now active, or 0 otherwise.
 */
function ovf_record_abuse_strike(
    string $reason = 'abuse',
    string $filename = OVF_ABUSE_STRIKES_FILE,
    int $strikeThreshold = OVF_ABUSE_STRIKE_THRESHOLD,
    int $strikeWindowSeconds = OVF_ABUSE_STRIKE_WINDOW_SECONDS,
    int $cooldownSeconds = OVF_ABUSE_COOLDOWN_SECONDS,
    int $maxEntries = OVF_ABUSE_MAX_ENTRIES
): int {
    $storagePath = rtrim(sys_get_temp_dir(), '/\\') . '/' . ltrim($filename, '/\\');
    $ipHash = ovf_get_client_ip_hash();
    $now = ovf_current_timestamp();
    $effectiveThreshold = max(1, $strikeThreshold);
    $effectiveWindow = max(1, $strikeWindowSeconds);
    $effectiveCooldown = max(1, $cooldownSeconds);
    $effectiveMaxEntries = max(1, $maxEntries);
    $safeReason = substr(preg_replace('/[^a-zA-Z0-9_.-]/', '', $reason) ?? 'abuse', 0, 64);
    if ($safeReason === '') {
        $safeReason = 'abuse';
    }

    $cooldownRemaining = 0;

    ovf_with_locked_json_store(
        $storagePath,
        static function (mixed $decoded) use (
            $ipHash,
            $now,
            $effectiveThreshold,
            $effectiveWindow,
            $effectiveCooldown,
            $effectiveMaxEntries,
            $safeReason,
            &$cooldownRemaining
        ): array {
            /** @var array<string, array{strikes: list<int>, cooldown_until: int, last_seen: int, last_reason: string}> $entries */
            $entries = [];

            if (is_array($decoded)) {
                foreach ($decoded as $hash => $entry) {
                    $hashKey = (string) $hash;
                    if ($hashKey === '' || !is_array($entry)) {
                        continue;
                    }

                    /** @var list<int> $validStrikes */
                    $validStrikes = [];
                    if (isset($entry['strikes']) && is_array($entry['strikes'])) {
                        foreach ($entry['strikes'] as $ts) {
                            $tsInt = ovf_coerce_int_timestamp($ts);
                            if ($tsInt !== null && ($now - $tsInt) < $effectiveWindow) {
                                $validStrikes[] = $tsInt;
                            }
                        }
                    }

                    $cooldownUntil = ovf_coerce_int_timestamp($entry['cooldown_until'] ?? null) ?? 0;
                    if ($cooldownUntil <= $now) {
                        $cooldownUntil = 0;
                    }

                    if ($validStrikes === [] && $cooldownUntil === 0) {
                        continue;
                    }

                    $lastSeen = ovf_coerce_int_timestamp($entry['last_seen'] ?? null)
                        ?? ($validStrikes !== [] ? max($validStrikes) : $now);
                    $entryReason = is_string($entry['last_reason'] ?? null) ? substr($entry['last_reason'], 0, 64) : 'abuse';

                    $entries[$hashKey] = [
                        'strikes' => $validStrikes,
                        'cooldown_until' => $cooldownUntil,
                        'last_seen' => $lastSeen,
                        'last_reason' => $entryReason,
                    ];
                }
            }

            $current = $entries[$ipHash] ?? [
                'strikes' => [],
                'cooldown_until' => 0,
                'last_seen' => $now,
                'last_reason' => $safeReason,
            ];

            $current['last_seen'] = $now;
            $current['last_reason'] = $safeReason;

            if ($current['cooldown_until'] > $now) {
                $current['strikes'] = [];
                $cooldownRemaining = max(1, $current['cooldown_until'] - $now);
            } else {
                $current['strikes'][] = $now;
                if (count($current['strikes']) >= $effectiveThreshold) {
                    $current['cooldown_until'] = $now + $effectiveCooldown;
                    $current['strikes'] = [];
                    $cooldownRemaining = $effectiveCooldown;
                }
            }

            $entries[$ipHash] = $current;

            // Enforce bounded max entry cap: evict oldest non-cooldown entries before active cooldowns
            if (count($entries) > $effectiveMaxEntries) {
                /** @var array<string, int> $priorityByHash */
                $priorityByHash = [];
                foreach ($entries as $hash => $entry) {
                    if ($entry['cooldown_until'] > $now) {
                        $priorityByHash[$hash] = $entry['cooldown_until'];
                    } elseif ($entry['strikes'] !== []) {
                        $priorityByHash[$hash] = max($entry['strikes']);
                    } else {
                        $priorityByHash[$hash] = $entry['last_seen'];
                    }
                }
                ovf_evict_bounded_map($entries, $priorityByHash, $effectiveMaxEntries, $ipHash);
            }

            return $entries;
        },
        '[Abuse Guard]'
    );

    return $cooldownRemaining;
}

/**
 * Enforces IP-based rate-limiting with atomic file-backed storage inside sys_get_temp_dir().
 *
 * Performs read, expired-window pruning, cap eviction, limit enforcement, and persistence
 * inside a single exclusive file lock (`flock(LOCK_EX)`) so concurrent bursts cannot race
 * past limits or corrupt JSON state. Releases the lock and closes the file descriptor before
 * emitting HTTP 429 with a `Retry-After` header.
 *
 * @param string $filename Local storage JSON filename inside sys_get_temp_dir().
 * @param int $maxSubmissions Max requests permitted in the window.
 * @param int $windowSeconds Expiration window timer in seconds.
 * @param string $errorMessage Localized rate limiting message.
 * @param int $maxEntries Maximum distinct IP hashes persisted in the file (oldest evicted when full).
 * @param bool $enforceAbuseCooldown Whether to enforce the shared cross-endpoint abuse cooldown first.
 */
function enforce_rate_limit(
    string $filename,
    int $maxSubmissions,
    int $windowSeconds,
    string $errorMessage = 'Too many requests. Please wait a few minutes and try again.',
    int $maxEntries = OVF_RATE_LIMIT_MAX_ENTRIES,
    bool $enforceAbuseCooldown = true
): void {
    if ($enforceAbuseCooldown) {
        ovf_enforce_abuse_cooldown($errorMessage);
    }

    $tempDir = sys_get_temp_dir();
    $rateLimitPath = rtrim($tempDir, '/\\') . '/' . ltrim($filename, '/\\');
    $ipHash = ovf_get_client_ip_hash();
    $now = ovf_current_timestamp();
    $effectiveMaxEntries = max(1, $maxEntries);

    $rateLimited = false;
    $retryAfter = 1;

    ovf_with_locked_json_store(
        $rateLimitPath,
        static function (mixed $decoded) use (
            $ipHash,
            $now,
            $maxSubmissions,
            $windowSeconds,
            $effectiveMaxEntries,
            &$rateLimited,
            &$retryAfter
        ): array {
            /** @var array<string, non-empty-list<int>> $limits */
            $limits = [];

            // Prune expired timestamps across all tracked IP hashes
            if (is_array($decoded)) {
                foreach ($decoded as $hash => $timestamps) {
                    $hashKey = (string) $hash;
                    if ($hashKey === '' || !is_array($timestamps)) {
                        continue;
                    }

                    /** @var list<int> $validTimestamps */
                    $validTimestamps = [];
                    foreach ($timestamps as $ts) {
                        $tsInt = ovf_coerce_int_timestamp($ts);
                        if ($tsInt !== null && ($now - $tsInt) < $windowSeconds) {
                            $validTimestamps[] = $tsInt;
                        }
                    }

                    if ($validTimestamps !== []) {
                        $limits[$hashKey] = $validTimestamps;
                    }
                }
            }

            // Enforce per-IP request limit inside the exclusive lock
            $currentTimestamps = $limits[$ipHash] ?? [];
            if (count($currentTimestamps) >= $maxSubmissions) {
                $rateLimited = true;
                if ($currentTimestamps !== []) {
                    $oldestTs = min($currentTimestamps);
                    $elapsed = max(0, $now - $oldestTs);
                    $retryAfter = max(1, $windowSeconds - $elapsed);
                } else {
                    $retryAfter = max(1, $windowSeconds);
                }
            } else {
                $currentTimestamps[] = $now;
                $limits[$ipHash] = $currentTimestamps;
            }

            // Enforce bounded max entry cap by evicting oldest-activity IP hashes
            if (count($limits) > $effectiveMaxEntries) {
                /** @var array<string, int> $latestByHash */
                $latestByHash = [];
                foreach ($limits as $hash => $timestamps) {
                    $latestByHash[$hash] = max($timestamps);
                }
                ovf_evict_bounded_map($limits, $latestByHash, $effectiveMaxEntries, $ipHash);
            }

            return $limits;
        },
        '[Rate Limit]'
    );

    if ($rateLimited) {
        $cooldownRemaining = ovf_record_abuse_strike('rate_limit_exceeded');
        if ($enforceAbuseCooldown && $cooldownRemaining > $retryAfter) {
            $retryAfter = $cooldownRemaining;
        }
        ovf_send_rate_limit_response($retryAfter, $errorMessage);
    }
}

/**
 * Determines whether the current API request runs in an explicit non-production environment.
 */
function ovf_is_non_production_env(): bool {
    if (class_exists(\OceanViewFlats\Domain\Support\AppEnvironment::class)) {
        return \OceanViewFlats\Domain\Support\AppEnvironment::isNonProduction(allowPhpUnit: false);
    }
    $env = strtolower(trim((string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? (getenv('APP_ENV') ?: 'production'))));
    return in_array($env, ['development', 'local', 'testing', 'test'], true);
}

/**
 * Enforces security headers and CORS (Cross-Origin Resource Sharing) restrictions.
 * 
 * @param list<string> $allowedMethods Allowed HTTP methods for this endpoint.
 */
function enforce_security_headers_and_cors(array $allowedMethods = ['GET', 'POST', 'OPTIONS']): void {
    // 1. Send Security Headers (emit Vary: Origin unconditionally to prevent shared-cache CORS poisoning)
    if (!headers_sent()) {
        header_remove('X-Powered-By');
        header("Vary: Origin");
        header("X-Frame-Options: DENY");
        header("X-Content-Type-Options: nosniff");
        header("Referrer-Policy: strict-origin-when-cross-origin");
        header("Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(self)");
    }

    $isNonProduction = ovf_is_non_production_env();

    // 2. Validate Origin if set
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin !== null) {
        $originClean = trim($origin);
        $allowed = false;

        if ($originClean === 'https://www.oceanviewflats.com' || $originClean === 'https://oceanviewflats.com') {
            $allowed = true;
        } elseif ($isNonProduction && preg_match('/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/i', $originClean)) {
            $allowed = true;
        }

        if ($allowed) {
            header("Access-Control-Allow-Origin: " . $originClean);
            header("Access-Control-Allow-Methods: " . implode(', ', $allowedMethods));
            header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
            header("Access-Control-Max-Age: 86400"); // 24 Hours
        } else {
            http_response_code(403);
            send_json_response(false, 'CORS Policy: Access Denied.');
        }
    }

    // 3. Handle OPTIONS preflight requests
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }

    // 4. Validate Method
    if (!in_array($_SERVER['REQUEST_METHOD'], $allowedMethods, true)) {
        ovf_record_abuse_strike('method_not_allowed');
        http_response_code(405);
        send_json_response(false, 'Method Not Allowed');
    }
}

/**
 * Restricts access to forms to prevent direct browser address bar accesses (missing Referer)
 * or accesses from unauthorized foreign domains.
 * 
 * @param list<string>|null $allowedHosts Optional explicit allowed referrer domain names.
 */
function enforce_referer_check(?array $allowedHosts = null): void {
    if ($allowedHosts === null) {
        $allowedHosts = ovf_is_non_production_env()
            ? ['oceanviewflats.com', 'localhost', '127.0.0.1']
            : ['oceanviewflats.com'];
    }
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if (empty($referer)) {
        // Enforce restriction for browser clients only (to avoid blocking legitimate curl tests or server webhooks)
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if (!empty($userAgent) && stripos($userAgent, 'Mozilla') !== false) {
            http_response_code(403);
            send_json_response(false, 'Direct access to this processing script is not permitted.');
        }
    } else {
        $host = parse_url($referer, PHP_URL_HOST);
        $host = strtolower($host ?: '');
        $allowed = false;
        foreach ($allowedHosts as $allowedHost) {
            if ($host === $allowedHost || (strlen($host) > strlen($allowedHost) && substr($host, -(strlen($allowedHost) + 1)) === '.' . $allowedHost)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            http_response_code(403);
            send_json_response(false, 'Unauthorized access origin.');
        }
    }
}

/**
 * Resolves, sanitizes, and validates the lang parameter.
 * Supports: 'en', 'es', 'fr', 'it', 'de', 'ja'.
 * Falls back to 'en' if missing, empty, or invalid.
 * 
 * @param string|null $explicitLang Optional explicit language code to validate.
 * @return string The validated lang code.
 */
function get_validated_lang(?string $explicitLang = null): string {
    $lang = ($explicitLang !== null && $explicitLang !== '') ? $explicitLang : ($_POST['lang'] ?? $_GET['lang'] ?? 'en');
    if (!is_string($lang) && !is_int($lang) && !is_float($lang)) {
        return 'en';
    }
    $langStr = htmlspecialchars(trim(stripslashes((string) $lang)), ENT_QUOTES, 'UTF-8');
    if (!in_array($langStr, ['en', 'es', 'fr', 'it', 'de', 'ja'], true)) {
        return 'en';
    }
    return $langStr;
}
