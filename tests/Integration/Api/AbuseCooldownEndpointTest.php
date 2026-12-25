<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use OceanViewFlats\Tests\Support\BuiltInHttpServer;
use PHPUnit\Framework\TestCase;

final class AbuseCooldownEndpointTest extends TestCase
{
    private ?BuiltInHttpServer $server = null;

    /** @var list<string> */
    private array $tempFiles = [];

    private string $webhookHmac = 'test-mp-hmac';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempFiles = [
            'ovf_api_abuse_strikes.json',
            'ovf_avail_rate_limits.json',
            'ovf_quote_rate_limits.json',
            'ovf_registry_lookup_rate_limits.json',
            'ovf_guide_access_rate_limits.json',
            'ovf_ical_rate_limits.json',
            'ovf_webhook_rate_limits.json',
            'ovf_webhook_anomaly_throttle.json',
            'ovf_payments_rate_limits.json',
            'ovf_booking_rate_limits.json',
            'ovf_rate_limits.json',
            'ovf_registry_rate_limits.json',
        ];
        $this->cleanupTempFiles();

        $rootDir = dirname(__DIR__, 3);
        $apiDir = var_export($rootDir . '/public/api', true);
        $mpHmacExport = var_export($this->webhookHmac, true);

        $routerCode = <<<PHP
<?php
declare(strict_types=1);

\$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (isset(\$_SERVER['HTTP_X_TEST_IP']) && is_string(\$_SERVER['HTTP_X_TEST_IP']) && \$_SERVER['HTTP_X_TEST_IP'] !== '') {
    \$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_TEST_IP'];
}
if (isset(\$_SERVER['HTTP_X_TEST_NOW']) && is_numeric(\$_SERVER['HTTP_X_TEST_NOW'])) {
    \$GLOBALS['TEST_NOW'] = (int) \$_SERVER['HTTP_X_TEST_NOW'];
}

\$_ENV['APP_ENV'] = 'testing';
\$_SERVER['APP_ENV'] = 'testing';
\$_ENV['MERCADOPAGO_WEBHOOK_SECRET'] = {$mpHmacExport};
\$_SERVER['MERCADOPAGO_WEBHOOK_SECRET'] = {$mpHmacExport};
\$_ENV['CAPTCHA_SECRET'] = 'test-captcha';
\$_SERVER['CAPTCHA_SECRET'] = 'test-captcha';

\$createTestPdo = static function (): PDO {
    \$pdo = new PDO('sqlite::memory:');
    \$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    \$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    \$pdo->exec('CREATE TABLE property_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, property_id TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL, season_name TEXT NOT NULL, price_per_night REAL NOT NULL, min_stay INTEGER NOT NULL DEFAULT 2, cleaning_fee REAL NOT NULL DEFAULT 0.0, created_by INTEGER DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    \$pdo->exec('CREATE TABLE reservations (id INTEGER PRIMARY KEY AUTOINCREMENT, reservation_uid TEXT NOT NULL UNIQUE, property_id TEXT NOT NULL, check_in TEXT NOT NULL, check_out TEXT NOT NULL, guest_name TEXT NOT NULL, guest_email TEXT DEFAULT NULL, guest_phone TEXT DEFAULT NULL, status TEXT NOT NULL DEFAULT "confirmed", payment_status TEXT NOT NULL DEFAULT "approved", registry_completed INTEGER NOT NULL DEFAULT 0, max_guests INTEGER NOT NULL DEFAULT 4, source TEXT NOT NULL DEFAULT "web", total_price_cop REAL NOT NULL DEFAULT 0, door_code TEXT DEFAULT NULL, notes TEXT DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    \$pdo->exec('CREATE TABLE maintenance_blocks (id INTEGER PRIMARY KEY AUTOINCREMENT, property_id TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL, reason TEXT DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    \$pdo->exec('CREATE TABLE admin_users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, password_hash TEXT NOT NULL, name TEXT NOT NULL, role TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1)');
    \$pdo->exec('CREATE TABLE admin_notification_preferences (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NOT NULL, category TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1)');
    \$pdo->exec('CREATE TABLE admin_notification_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER DEFAULT NULL, recipient_email TEXT NOT NULL, category TEXT NOT NULL, event_key TEXT NOT NULL, dedupe_key TEXT NOT NULL, status TEXT NOT NULL, error_message TEXT DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    return \$pdo;
};

if (\$path === '/api/quote.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/quote.php';
    return true;
}

if (\$path === '/api/availability.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/availability.php';
    return true;
}

if (\$path === '/api/registry-lookup.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/registry-lookup.php';
    return true;
}

if (\$path === '/api/guide-access.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/guide-access.php';
    return true;
}

if (\$path === '/api/ical.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/ical.php';
    return true;
}

if (\$path === '/api/mercadopago-webhook.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/mercadopago-webhook.php';
    return true;
}

if (\$path === '/api/payment.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/payment.php';
    return true;
}

if (\$path === '/api/book-request.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/book-request.php';
    return true;
}

if (\$path === '/api/contact-processor.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/contact-processor.php';
    return true;
}

if (\$path === '/api/registry-processor.php') {
    \$GLOBALS['TEST_PDO'] = \$createTestPdo();
    require {$apiDir} . '/registry-processor.php';
    return true;
}

if (\$path === '/__probe/abuse') {
    require_once {$apiDir} . '/utils.php';

    \$mode = is_string(\$_GET['mode'] ?? null) ? \$_GET['mode'] : 'check';
    \$file = is_string(\$_GET['file'] ?? null) ? basename(\$_GET['file']) : OVF_ABUSE_STRIKES_FILE;
    \$cap = isset(\$_GET['cap']) && is_numeric(\$_GET['cap']) ? (int) \$_GET['cap'] : OVF_ABUSE_MAX_ENTRIES;
    \$reason = is_string(\$_GET['reason'] ?? null) ? \$_GET['reason'] : 'probe';

    if (\$mode === 'strike') {
        ovf_record_abuse_strike(
            reason: \$reason,
            filename: \$file,
            maxEntries: \$cap
        );
        send_json_response(true, 'strike_recorded');
    }

    ovf_enforce_abuse_cooldown('Abuse cooldown active.', \$file);
    send_json_response(true, 'allowed');
}

http_response_code(404);
echo 'Not found';
return true;
PHP;

        $this->server = BuiltInHttpServer::start($routerCode, $rootDir);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        $this->cleanupTempFiles();

        parent::tearDown();
    }

    public function testCrossEndpointStrikesTrigger30MinCooldownWithRetryAfterAcrossPublicApis(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $scannerIp = '203.0.113.77';
        $scannerHeaders = ['X-Test-Ip' => $scannerIp];
        $bystanderHeaders = ['X-Test-Ip' => '198.51.100.88'];

        // 1-3: Non-scalar array parameter rejections (400) on quote.php
        for ($i = 0; $i < 3; $i++) {
            $res = $server->get('/api/quote.php?property_id[]=1606&check_in=2026-06-01&check_out=2026-06-04', $scannerHeaders);
            $this->assertSame(400, $res['status'], $res['body']);
        }

        // 4-5: Disallowed HTTP methods (405) on quote.php and registry-lookup.php
        $res4 = $server->post('/api/quote.php', '', $scannerHeaders);
        $this->assertSame(405, $res4['status'], $res4['body']);

        $res5 = $server->post('/api/registry-lookup.php', '', $scannerHeaders);
        $this->assertSame(405, $res5['status'], $res5['body']);

        // 6-7: Disallowed HTTP methods (405) on mercadopago-webhook.php and payment.php
        $res6 = $server->get('/api/mercadopago-webhook.php', $scannerHeaders);
        $this->assertSame(405, $res6['status'], $res6['body']);

        $res7 = $server->get('/api/payment.php', $scannerHeaders);
        $this->assertSame(405, $res7['status'], $res7['body']);

        // 8-9: Failed Mercado Pago webhook HMAC checks (403)
        $res8 = $server->post('/api/mercadopago-webhook.php', '{"data":{"id":"123"}}', $scannerHeaders);
        $this->assertSame(403, $res8['status'], $res8['body']);

        $res9 = $server->post(
            '/api/mercadopago-webhook.php',
            '{"data":{"id":"123"}}',
            array_merge($scannerHeaders, [
                'X-Signature' => 'ts=' . time() . ',v1=deadbeef',
                'X-Request-Id' => 'req-bad-sig-1',
            ])
        );
        $this->assertSame(403, $res9['status'], $res9['body']);

        // After 9 strikes (< 10 threshold), valid public API requests MUST still succeed
        $beforeThreshold = $server->get(
            '/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04',
            $scannerHeaders
        );
        $this->assertSame(200, $beforeThreshold['status'], $beforeThreshold['body']);

        // 10th strike: per-endpoint rate-limit breach (429) on ical.php
        $scannerHash = hash('sha256', $scannerIp);
        $now = time();
        file_put_contents(
            sys_get_temp_dir() . '/ovf_ical_rate_limits.json',
            json_encode([$scannerHash => array_fill(0, 100, $now - 5)])
        );
        $res10 = $server->get('/api/ical.php?property=1606', $scannerHeaders);
        $this->assertSame(429, $res10['status'], $res10['body']);
        $this->assertArrayHasKey('retry-after', $res10['headers'], 'Missing Retry-After on 10th-strike 429 transition.');
        $this->assertMatchesRegularExpression('/^\d+$/', $res10['headers']['retry-after']);
        $transitionRetryAfter = (int) $res10['headers']['retry-after'];
        $this->assertGreaterThanOrEqual(
            1790,
            $transitionRetryAfter,
            'Expected 10th-strike 429 transition Retry-After to reflect the 30-minute cooldown.'
        );
        $this->assertLessThanOrEqual(1800, $transitionRetryAfter);

        // Cooldown is now active (~1800s) across ALL public APIs for the scanner IP
        $protectedEndpoints = [
            '/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04',
            '/api/registry-lookup.php?code=res-valid-1234',
            '/api/guide-access.php?code=res-valid-1234',
            '/api/ical.php?property=1606',
            '/api/book-request.php?action=captcha',
            '/api/contact-processor.php?action=captcha',
        ];

        foreach ($protectedEndpoints as $endpoint) {
            $blocked = $server->get($endpoint, $scannerHeaders);
            $this->assertSame(429, $blocked['status'], "Expected HTTP 429 on {$endpoint}, got: {$blocked['body']}");
            $this->assertArrayHasKey('retry-after', $blocked['headers'], "Missing Retry-After on {$endpoint}");
            $this->assertMatchesRegularExpression('/^\d+$/', $blocked['headers']['retry-after']);
            $retryAfter = (int) $blocked['headers']['retry-after'];
            $this->assertGreaterThanOrEqual(1790, $retryAfter, "Expected ~30m Retry-After on {$endpoint}");
            $this->assertLessThanOrEqual(1800, $retryAfter, "Expected <=1800s Retry-After on {$endpoint}");

            $json = json_decode($blocked['body'], true);
            $this->assertIsArray($json);
            $this->assertFalse($json['success']);
            $this->assertIsString($json['error'] ?? null);
        }

        // Unrelated bystander IP remains completely unaffected
        $bystanderRes = $server->get(
            '/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04',
            $bystanderHeaders
        );
        $this->assertSame(200, $bystanderRes['status'], $bystanderRes['body']);

        // Storage hygiene: SHA-256 hash only (zero raw IP PII) and 0600 permissions
        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        $this->assertFileExists($strikesPath);
        $rawContent = (string) file_get_contents($strikesPath);
        $this->assertStringNotContainsString($scannerIp, $rawContent, 'Raw IP address must never be persisted.');
        $this->assertStringContainsString($scannerHash, $rawContent);
        $perms = fileperms($strikesPath);
        $this->assertIsInt($perms);
        $this->assertSame(0600, $perms & 0777);
    }

    public function testMercadoPagoWebhookPostBypassesCrossEndpointCooldownWhile405And403AddStrikes(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $sharedCloudIp = '203.0.113.55';
        $headers = ['X-Test-Ip' => $sharedCloudIp];

        // 5x GET 405 probes + 5x POST 403 invalid/expired HMAC probes = 10 strikes -> activates cooldown
        for ($i = 0; $i < 5; $i++) {
            $res405 = $server->get('/api/mercadopago-webhook.php', $headers);
            $this->assertSame(405, $res405['status']);
        }

        // 3x missing headers (403) + 1x bad signature (403) + 1x expired timestamp (403)
        for ($i = 0; $i < 3; $i++) {
            $resMissing = $server->post('/api/mercadopago-webhook.php', '{}', $headers);
            $this->assertSame(403, $resMissing['status']);
        }

        $resBadSig = $server->post(
            '/api/mercadopago-webhook.php',
            '{"data":{"id":"999"}}',
            array_merge($headers, [
                'X-Signature' => 'ts=' . time() . ',v1=0000',
                'X-Request-Id' => 'req-invalid-1',
            ])
        );
        $this->assertSame(403, $resBadSig['status']);

        $expiredTs = (string) (time() - 600);
        $expiredReqId = 'req-expired-1';
        $expiredManifest = "id:;request-id:{$expiredReqId};ts:{$expiredTs};";
        $expiredV1 = hash_hmac('sha256', $expiredManifest, $this->webhookHmac);
        $resExpired = $server->post(
            '/api/mercadopago-webhook.php',
            '{}',
            array_merge($headers, [
                'X-Signature' => "ts={$expiredTs},v1={$expiredV1}",
                'X-Request-Id' => $expiredReqId,
            ])
        );
        $this->assertSame(403, $resExpired['status']);

        // Confirm another public API (quote.php) IS cooled down with HTTP 429 + Retry-After for this IP
        $quoteBlocked = $server->get(
            '/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04',
            $headers
        );
        $this->assertSame(429, $quoteBlocked['status'], $quoteBlocked['body']);
        $this->assertArrayHasKey('retry-after', $quoteBlocked['headers']);

        // Legitimate signed POST to mercadopago-webhook.php from the EXACT SAME cooled-down IP MUST succeed (200)
        $validTs = (string) time();
        $validReqId = 'req-valid-post-1';
        $validManifest = "id:;request-id:{$validReqId};ts:{$validTs};";
        $validV1 = hash_hmac('sha256', $validManifest, $this->webhookHmac);

        $validWebhookRes = $server->post(
            '/api/mercadopago-webhook.php',
            '{}',
            array_merge($headers, [
                'Content-Type' => 'application/json',
                'X-Signature' => "ts={$validTs},v1={$validV1}",
                'X-Request-Id' => $validReqId,
            ])
        );
        $this->assertSame(200, $validWebhookRes['status'], $validWebhookRes['body']);
        $this->assertArrayNotHasKey('retry-after', $validWebhookRes['headers']);

        $json = json_decode($validWebhookRes['body'], true);
        $this->assertIsArray($json);
        $this->assertTrue($json['success']);
    }

    public function testNormalGuestValidationErrorsRecordZeroAbuseStrikes(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $guestIp = '198.51.100.20';
        $headers = ['X-Test-Ip' => $guestIp];

        // 5x inverted stay dates (400)
        for ($i = 0; $i < 5; $i++) {
            $res = $server->get('/api/quote.php?property_id=1606&check_in=2026-06-10&check_out=2026-06-05', $headers);
            $this->assertSame(400, $res['status'], $res['body']);
        }

        // 3x missing required parameters (400)
        for ($i = 0; $i < 3; $i++) {
            $res = $server->get('/api/quote.php?property_id=1606', $headers);
            $this->assertSame(400, $res['status'], $res['body']);
        }

        // 3x invalid scalar property ID (400)
        for ($i = 0; $i < 3; $i++) {
            $res = $server->get('/api/quote.php?property_id=9999&check_in=2026-06-01&check_out=2026-06-04', $headers);
            $this->assertSame(400, $res['status'], $res['body']);
        }

        // 3x minimum-stay violation on quote.php (1-night stay -> 200 with is_valid=false, violation_reason=min_stay)
        for ($i = 0; $i < 3; $i++) {
            $res = $server->get('/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-02', $headers);
            $this->assertSame(200, $res['status'], $res['body']);
            $quoteJson = json_decode($res['body'], true);
            $this->assertIsArray($quoteJson);
            $this->assertFalse($quoteJson['data']['is_valid'] ?? true);
            $this->assertSame('min_stay', $quoteJson['data']['violation_reason'] ?? null);
        }

        // 2x wrong CAPTCHA submission on book-request.php (400)
        for ($i = 0; $i < 2; $i++) {
            $captchaRes = $server->get('/api/book-request.php?action=captcha', $headers);
            $this->assertSame(200, $captchaRes['status'], $captchaRes['body']);
            $captchaJson = json_decode($captchaRes['body'], true);
            $this->assertIsArray($captchaJson);

            $wrongBookRes = $server->post(
                '/api/book-request.php',
                http_build_query([
                    'property_id' => '1606',
                    'check_in' => '2026-06-01',
                    'check_out' => '2026-06-04',
                    'guest_name' => 'Normal Guest',
                    'guest_email' => 'guest@example.com',
                    'guest_phone' => '+573001112233',
                    'privacy_consent' => '1',
                    'captcha_challenge' => (string) ($captchaJson['challenge'] ?? ''),
                    'captcha_signature' => (string) ($captchaJson['signature'] ?? ''),
                    'captcha_response' => '999',
                ]),
                array_merge($headers, [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Referer' => 'https://www.oceanviewflats.com/en/1606/',
                ])
            );
            $this->assertSame(400, $wrongBookRes['status'], $wrongBookRes['body']);
        }

        // 2x wrong CAPTCHA submission on contact-processor.php (400)
        for ($i = 0; $i < 2; $i++) {
            $captchaRes = $server->get('/api/contact-processor.php?action=captcha', $headers);
            $this->assertSame(200, $captchaRes['status'], $captchaRes['body']);
            $captchaJson = json_decode($captchaRes['body'], true);
            $this->assertIsArray($captchaJson);

            $wrongContactRes = $server->post(
                '/api/contact-processor.php',
                http_build_query([
                    'name' => 'Normal Guest',
                    'email' => 'guest@example.com',
                    'phone_country_code' => '+57',
                    'phone_number' => '3001112233',
                    'message' => 'Hello, checking availability for next month.',
                    'privacy_consent' => '1',
                    'captcha_challenge' => (string) ($captchaJson['challenge'] ?? ''),
                    'captcha_signature' => (string) ($captchaJson['signature'] ?? ''),
                    'captcha_response' => '999',
                ]),
                array_merge($headers, [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Referer' => 'https://www.oceanviewflats.com/en/contact/',
                ])
            );
            $this->assertSame(400, $wrongContactRes['status'], $wrongContactRes['body']);
        }

        // 2x invalid scalar property on availability.php (400)
        for ($i = 0; $i < 2; $i++) {
            $availRes = $server->get('/api/availability.php?property=invalid', $headers);
            $this->assertSame(400, $availRes['status'], $availRes['body']);
        }

        // 5x syntactically valid unknown Reservation UID on registry-lookup.php (404)
        for ($i = 0; $i < 5; $i++) {
            $res = $server->get('/api/registry-lookup.php?code=res-unknown-12345', $headers);
            $this->assertSame(404, $res['status'], $res['body']);
        }

        // 5x syntactically valid unknown Reservation UID on guide-access.php (404)
        for ($i = 0; $i < 5; $i++) {
            $res = $server->get('/api/guide-access.php?code=res-unknown-12345', $headers);
            $this->assertSame(404, $res['status'], $res['body']);
        }

        // Zero strikes must be recorded for this guest IP (21 normal validation/404 errors > 10 threshold)
        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        if (file_exists($strikesPath)) {
            $decoded = json_decode((string) file_get_contents($strikesPath), true);
            $this->assertIsArray($decoded);
            $this->assertArrayNotHasKey(hash('sha256', $guestIp), $decoded);
        } else {
            $this->assertFileDoesNotExist($strikesPath);
        }

        // Subsequent valid request succeeds with 200
        $okRes = $server->get('/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04', $headers);
        $this->assertSame(200, $okRes['status'], $okRes['body']);
    }

    public function testExplicit405GuardsOnFormProcessorsRecordAbuseStrikes(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $ip = '203.0.113.91';
        $headers = ['X-Test-Ip' => $ip];

        $resBook = $server->get('/api/book-request.php', $headers);
        $this->assertSame(405, $resBook['status'], $resBook['body']);

        $resContact = $server->get('/api/contact-processor.php', $headers);
        $this->assertSame(405, $resContact['status'], $resContact['body']);

        $resRegistry = $server->get('/api/registry-processor.php', $headers);
        $this->assertSame(405, $resRegistry['status'], $resRegistry['body']);

        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        $this->assertFileExists($strikesPath);
        $decoded = json_decode((string) file_get_contents($strikesPath), true);
        $this->assertIsArray($decoded);

        $ipHash = hash('sha256', $ip);
        $this->assertArrayHasKey($ipHash, $decoded);
        $this->assertIsArray($decoded[$ipHash]['strikes'] ?? null);
        $this->assertCount(3, $decoded[$ipHash]['strikes']);
    }

    public function testStrikeWindowPruningAndCooldownExpirationWithDeterministicClock(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $probeFile = 'ovf_test_abuse_clock_' . bin2hex(random_bytes(4)) . '.json';
        $this->tempFiles[] = $probeFile;

        $ip = '198.51.100.44';
        $baseNow = 1_800_000_000;

        // 9 strikes at baseNow
        for ($i = 0; $i < 9; $i++) {
            $res = $server->get(
                '/__probe/abuse?' . http_build_query(['mode' => 'strike', 'file' => $probeFile]),
                ['X-Test-Ip' => $ip, 'X-Test-Now' => (string) $baseNow]
            );
            $this->assertSame(200, $res['status']);
        }

        // 10th strike arrives 601s later (outside 600s strike window) -> old 9 pruned, no cooldown!
        $resExpiredWindow = $server->get(
            '/__probe/abuse?' . http_build_query(['mode' => 'strike', 'file' => $probeFile]),
            ['X-Test-Ip' => $ip, 'X-Test-Now' => (string) ($baseNow + 601)]
        );
        $this->assertSame(200, $resExpiredWindow['status']);

        $checkAllowed = $server->get(
            '/__probe/abuse?' . http_build_query(['mode' => 'check', 'file' => $probeFile]),
            ['X-Test-Ip' => $ip, 'X-Test-Now' => (string) ($baseNow + 601)]
        );
        $this->assertSame(200, $checkAllowed['status']);

        // 9 more strikes within the same window -> total 10 active strikes -> activates 1800s cooldown
        $activationTime = $baseNow + 700;
        for ($i = 0; $i < 9; $i++) {
            $res = $server->get(
                '/__probe/abuse?' . http_build_query(['mode' => 'strike', 'file' => $probeFile]),
                ['X-Test-Ip' => $ip, 'X-Test-Now' => (string) $activationTime]
            );
            $this->assertSame(200, $res['status']);
        }

        // At activationTime + 1799 -> still cooled down with Retry-After: 1
        $stillBlocked = $server->get(
            '/__probe/abuse?' . http_build_query(['mode' => 'check', 'file' => $probeFile]),
            ['X-Test-Ip' => $ip, 'X-Test-Now' => (string) ($activationTime + 1799)]
        );
        $this->assertSame(429, $stillBlocked['status']);
        $this->assertSame('1', $stillBlocked['headers']['retry-after'] ?? null);

        // At activationTime + 1800 -> cooldown expired cleanly -> allowed (200)
        $afterCooldown = $server->get(
            '/__probe/abuse?' . http_build_query(['mode' => 'check', 'file' => $probeFile]),
            ['X-Test-Ip' => $ip, 'X-Test-Now' => (string) ($activationTime + 1800)]
        );
        $this->assertSame(200, $afterCooldown['status']);
        $this->assertArrayNotHasKey('retry-after', $afterCooldown['headers']);
    }

    public function testAbuseStrikeStoragePrunesExpiredEntriesBoundsCapAndPreservesActiveCooldowns(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $now = time();
        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';

        /** @var array<string, array{strikes: list<int>, cooldown_until: int, last_seen: int, last_reason: string}> $seeded */
        $seeded = [];

        // 120 expired strike-only entries
        for ($i = 0; $i < 120; $i++) {
            $seeded[hash('sha256', "192.0.2.{$i}")] = [
                'strikes' => [$now - 900],
                'cooldown_until' => 0,
                'last_seen' => $now - 900,
                'last_reason' => 'method_not_allowed',
            ];
        }

        // 30 expired cooldown entries
        for ($i = 0; $i < 30; $i++) {
            $seeded[hash('sha256', "192.0.3.{$i}")] = [
                'strikes' => [],
                'cooldown_until' => $now - 10,
                'last_seen' => $now - 1810,
                'last_reason' => 'non_scalar_param',
            ];
        }

        // 10 active cooldown entries (must NOT be evicted before non-cooldown strike noise)
        $activeCooldownHashes = [];
        for ($i = 0; $i < 10; $i++) {
            $hash = hash('sha256', "203.0.114.{$i}");
            $activeCooldownHashes[] = $hash;
            $seeded[$hash] = [
                'strikes' => [],
                'cooldown_until' => $now + 1500 + $i,
                'last_seen' => $now - 300,
                'last_reason' => 'webhook_hmac_invalid',
            ];
        }

        // 1050 active strike-only entries with monotonically increasing timestamps
        $oldestStrikeHashes = [];
        $newestStrikeHashes = [];
        for ($i = 0; $i < 1050; $i++) {
            $hash = hash('sha256', "198.18.1.{$i}");
            $ts = ($now - 590) + (int) floor(($i / 1050) * 580);
            $seeded[$hash] = [
                'strikes' => [$ts],
                'cooldown_until' => 0,
                'last_seen' => $ts,
                'last_reason' => 'non_scalar_param',
            ];
            if ($i < 40) {
                $oldestStrikeHashes[] = $hash;
            }
            if ($i >= 1010) {
                $newestStrikeHashes[] = $hash;
            }
        }

        file_put_contents($strikesPath, json_encode($seeded));

        $callerIp = '203.0.113.200';
        $res = $server->get(
            '/api/quote.php?property_id[]=1606&check_in=2026-06-01&check_out=2026-06-04',
            ['X-Test-Ip' => $callerIp]
        );
        $this->assertSame(400, $res['status']);

        $persisted = json_decode((string) file_get_contents($strikesPath), true);
        $this->assertSame(JSON_ERROR_NONE, json_last_error());
        $this->assertIsArray($persisted);
        $this->assertCount(1000, $persisted, 'Abuse strike store must remain bounded to OVF_ABUSE_MAX_ENTRIES (1000).');

        // All expired strike and expired cooldown entries pruned
        for ($i = 0; $i < 120; $i++) {
            $this->assertArrayNotHasKey(hash('sha256', "192.0.2.{$i}"), $persisted);
        }
        for ($i = 0; $i < 30; $i++) {
            $this->assertArrayNotHasKey(hash('sha256', "192.0.3.{$i}"), $persisted);
        }

        // Active cooldowns preserved over strike-only entries
        foreach ($activeCooldownHashes as $cooldownHash) {
            $this->assertArrayHasKey($cooldownHash, $persisted, 'Active cooldown must not be evicted before non-cooldown noise.');
        }

        // Oldest non-cooldown strike entries evicted; newest + active caller preserved
        foreach ($oldestStrikeHashes as $oldHash) {
            $this->assertArrayNotHasKey($oldHash, $persisted);
        }
        foreach ($newestStrikeHashes as $newHash) {
            $this->assertArrayHasKey($newHash, $persisted);
        }
        $this->assertArrayHasKey(hash('sha256', $callerIp), $persisted);
    }

    public function testAlreadyCooledDownIpImmediatelyGets429BeforeRefererParamBodyOrCaptchaChecks(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $cooledIp = '203.0.113.140';
        $now = time();
        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        file_put_contents(
            $strikesPath,
            json_encode([
                hash('sha256', $cooledIp) => [
                    'strikes' => [],
                    'cooldown_until' => $now + 1800,
                    'last_seen' => $now,
                    'last_reason' => 'rate_limit_exceeded',
                ],
            ])
        );

        // Include Mozilla UA + no Referer to prove cooldown executes BEFORE enforce_referer_check(),
        // body decoding, scalar validation, and CAPTCHA checks.
        $headers = [
            'X-Test-Ip' => $cooledIp,
            'User-Agent' => 'Mozilla/5.0 (Scanner)',
        ];

        $postEndpoints = [
            '/api/book-request.php' => http_build_query([
                'property_id' => '1606',
                'captcha_response' => 'invalid',
            ]),
            '/api/contact-processor.php' => http_build_query([
                'name' => 'Bot',
                'captcha_response' => 'invalid',
            ]),
            '/api/payment.php' => '{"lang":["en"],"property_id":"1606"}',
            '/api/registry-processor.php' => '{"lang":["en"],"reservation_code":"bad"}',
        ];

        foreach ($postEndpoints as $endpoint => $body) {
            $res = $server->post($endpoint, $body, $headers);
            $this->assertSame(429, $res['status'], "Expected immediate HTTP 429 on POST {$endpoint}, got: {$res['body']}");
            $this->assertArrayHasKey('retry-after', $res['headers'], "Missing Retry-After on POST {$endpoint}");
            $retryAfter = (int) $res['headers']['retry-after'];
            $this->assertGreaterThanOrEqual(1790, $retryAfter, "Expected ~30m Retry-After on POST {$endpoint}");
            $this->assertLessThanOrEqual(1800, $retryAfter);

            $json = json_decode($res['body'], true);
            $this->assertIsArray($json);
            $this->assertFalse($json['success']);
        }

        $getEndpoints = [
            '/api/availability.php?property=invalid',
            '/api/availability.php?property[]=1606',
        ];

        foreach ($getEndpoints as $endpoint) {
            $res = $server->get($endpoint, $headers);
            $this->assertSame(429, $res['status'], "Expected immediate HTTP 429 on GET {$endpoint}, got: {$res['body']}");
            $this->assertArrayHasKey('retry-after', $res['headers'], "Missing Retry-After on GET {$endpoint}");
            $retryAfter = (int) $res['headers']['retry-after'];
            $this->assertGreaterThanOrEqual(1790, $retryAfter, "Expected ~30m Retry-After on GET {$endpoint}");
            $this->assertLessThanOrEqual(1800, $retryAfter);

            $json = json_decode($res['body'], true);
            $this->assertIsArray($json);
            $this->assertFalse($json['success']);
        }
    }

    public function testWebhookRateLimit10thStrikePreservesPerEndpointRetryAfterWhenCooldownExempt(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $ip = '203.0.113.155';
        $ipHash = hash('sha256', $ip);
        $now = 1_800_005_000;
        $headers = [
            'X-Test-Ip' => $ip,
            'X-Test-Now' => (string) $now,
        ];

        // Seed 9 active abuse strikes and an already-full webhook rate-limit window (150 requests 10s ago)
        file_put_contents(
            sys_get_temp_dir() . '/ovf_api_abuse_strikes.json',
            json_encode([
                $ipHash => [
                    'strikes' => array_fill(0, 9, $now - 30),
                    'cooldown_until' => 0,
                    'last_seen' => $now - 30,
                    'last_reason' => 'webhook_hmac_invalid',
                ],
            ])
        );
        file_put_contents(
            sys_get_temp_dir() . '/ovf_webhook_rate_limits.json',
            json_encode([$ipHash => array_fill(0, 150, $now - 10)])
        );

        // 10th strike on webhook rate limit: activates cooldown in store, but keeps webhook Retry-After (590s, NOT 1800s)
        $res = $server->post('/api/mercadopago-webhook.php', '{}', $headers);
        $this->assertSame(429, $res['status'], $res['body']);
        $this->assertSame('590', $res['headers']['retry-after'] ?? null);

        // Meanwhile, a non-exempt endpoint sees the activated 1800s cooldown
        $quoteRes = $server->get(
            '/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04',
            $headers
        );
        $this->assertSame(429, $quoteRes['status'], $quoteRes['body']);
        $this->assertSame('1800', $quoteRes['headers']['retry-after'] ?? null);
    }

    public function testAvailabilityNonScalarPropertyRecordsAbuseStrikeAndReturns400(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $ip = '203.0.113.166';
        $res = $server->get('/api/availability.php?property[]=1606', ['X-Test-Ip' => $ip]);
        $this->assertSame(400, $res['status'], $res['body']);

        $json = json_decode($res['body'], true);
        $this->assertIsArray($json);
        $this->assertFalse($json['success'] ?? true);
        $this->assertStringContainsString('Invalid property ID', (string) ($json['error'] ?? ''));

        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        $this->assertFileExists($strikesPath);
        $decoded = json_decode((string) file_get_contents($strikesPath), true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey(hash('sha256', $ip), $decoded);
        $this->assertCount(1, $decoded[hash('sha256', $ip)]['strikes'] ?? []);
    }

    private function cleanupTempFiles(): void
    {
        foreach ($this->tempFiles as $filename) {
            $path = sys_get_temp_dir() . '/' . $filename;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
    }
}
