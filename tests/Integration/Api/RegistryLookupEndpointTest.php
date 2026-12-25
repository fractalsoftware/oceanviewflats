<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use DateTimeImmutable;
use OceanViewFlats\Tests\Support\BuiltInHttpServer;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use PHPUnit\Framework\TestCase;

final class RegistryLookupEndpointTest extends TestCase
{
    private DateTimeImmutable $today;
    private string $manualCheckIn;
    private string $manualCheckOut;

    private function getSqliteSetupCode(): string
    {
        [$pendingIn, $pendingOut] = RelativeStayDates::future(20, 3, $this->today);
        [$completedIn, $completedOut] = RelativeStayDates::future(31, 4, $this->today);
        [$concludedIn, $concludedOut] = RelativeStayDates::past(30, 4, $this->today);

        return strtr(<<<'PHP'
$pdo = new PDO("sqlite::memory:");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE reservations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reservation_uid TEXT UNIQUE,
    property_id TEXT,
    guest_name TEXT,
    guest_email TEXT,
    guest_phone TEXT,
    check_in TEXT,
    check_out TEXT,
    total_price REAL,
    status TEXT,
    payment_method_id TEXT,
    mercadopago_payment_id TEXT,
    payment_status TEXT,
    payment_detail TEXT,
    lang TEXT,
    registry_completed INTEGER DEFAULT 0,
    registry_completed_at TEXT,
    door_code TEXT,
    source TEXT,
    external_confirmation_code TEXT DEFAULT NULL,
    channel_block_uid TEXT DEFAULT NULL,
    refunded_amount REAL DEFAULT 0.0,
    notes TEXT,
    max_guests INTEGER NOT NULL DEFAULT 6,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, registry_completed, door_code, created_at)
    VALUES ('res-man-pending1', '1606', 'Pending User', 'pending@example.com', '+573001112233', '__PENDING_IN__', '__PENDING_OUT__', 1500000, 'pending_payment', 0, '123456#', datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, registry_completed, door_code, max_guests, created_at)
    VALUES ('res-man-123456789abc', '1707', 'Manual Guest', 'manual@example.com', '+573009998877', '__MANUAL_IN__', '__MANUAL_OUT__', 1800000, 'confirmed', 0, '998877#', 6, datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, registry_completed, door_code, max_guests, created_at)
    VALUES ('res-man-override10', '1707', 'Large Group Guest', 'group@example.com', '+573009998877', '__MANUAL_IN__', '__MANUAL_OUT__', 2500000, 'confirmed', 0, '887766#', 10, datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, registry_completed, registry_completed_at, door_code, created_at)
    VALUES ('res-man-completed1', '1606', 'Registered Guest', 'completed@example.com', '+573004445566', '__COMPLETED_IN__', '__COMPLETED_OUT__', 2200000, 'confirmed', 1, datetime('now'), '0160600#', datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, registry_completed, door_code, created_at)
    VALUES ('res-man-concluded1', '1606', 'Concluded Guest', 'concluded@example.com', '+573005556677', '__CONCLUDED_IN__', '__CONCLUDED_OUT__', 1000000, 'confirmed', 0, '112233#', datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, registry_completed, door_code, max_guests, created_at)
    VALUES ('ovf_direct_12345', '1606', 'Direct Guest', 'direct@example.com', '+573007778899', '__MANUAL_IN__', '__MANUAL_OUT__', 1900000, 'confirmed', 0, '0554433#', 4, datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, registry_completed, door_code, max_guests, source, created_at)
    VALUES ('res-abnb-987654321', '1707', 'Airbnb Guest', 'abnb@example.com', '+573006667788', '__MANUAL_IN__', '__MANUAL_OUT__', 2100000, 'confirmed', 0, '0443322#', 6, 'airbnb', datetime('now'))");
$GLOBALS['TEST_PDO'] = $pdo;
PHP, [
            '__PENDING_IN__' => $pendingIn,
            '__PENDING_OUT__' => $pendingOut,
            '__MANUAL_IN__' => $this->manualCheckIn,
            '__MANUAL_OUT__' => $this->manualCheckOut,
            '__COMPLETED_IN__' => $completedIn,
            '__COMPLETED_OUT__' => $completedOut,
            '__CONCLUDED_IN__' => $concludedIn,
            '__CONCLUDED_OUT__' => $concludedOut,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = RelativeStayDates::today();
        [$this->manualCheckIn, $this->manualCheckOut] = RelativeStayDates::future(24, 4, $this->today);
        foreach (['ovf_registry_lookup_rate_limits.json', 'ovf_quote_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $path = sys_get_temp_dir() . '/' . $file;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (['ovf_registry_lookup_rate_limits.json', 'ovf_quote_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $path = sys_get_temp_dir() . '/' . $file;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testRegistryLookupReturns400WhenCodeIsMissing(): void
    {
        $res = $this->callEndpoint([]);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('not_found', $res['json']['status']);
        $this->assertSame('missing_code', $res['json']['reason']);
    }

    public function testRegistryLookupReturns404WhenReservationNotFound(): void
    {
        $res = $this->callEndpoint(['code' => 'res-man-nonexistent'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('not_found', $res['json']['status']);
    }

    public function testRegistryLookupReturns403WhenReservationNotConfirmed(): void
    {
        $res = $this->callEndpoint(['code' => 'res-man-pending1'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('unauthorized', $res['json']['status']);
    }

    public function testRegistryLookupReturnsStayDataAndStrictlyWithholdsSensitiveFields(): void
    {
        $res = $this->callEndpoint(['code' => 'res-man-123456789abc', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertSame('success', $res['json']['status']);
        $this->assertArrayHasKey('reservation', $res['json']);

        $reservation = $res['json']['reservation'];
        $this->assertSame('res-man-123456789abc', $reservation['reservation_uid']);
        $this->assertSame('1707', $reservation['property_id']);
        $this->assertSame($this->manualCheckIn, $reservation['check_in']);
        $this->assertSame($this->manualCheckOut, $reservation['check_out']);
        $this->assertSame('Manual Guest', $reservation['guest_name']);
        $this->assertSame('confirmed', $reservation['status']);
        $this->assertFalse($reservation['registry_completed']);
        $this->assertSame(6, $reservation['max_guests']);

        // Assert strictly zero leakage of credentials, price, phone, email, notes
        $this->assertArrayNotHasKey('door_code', $res['json']);
        $this->assertArrayNotHasKey('door_code', $reservation);
        $this->assertArrayNotHasKey('credentials', $res['json']);
        $this->assertArrayNotHasKey('wifi_ssid', $res['json']);
        $this->assertArrayNotHasKey('wifi_password', $res['json']);
        $this->assertArrayNotHasKey('total_price', $reservation);
        $this->assertArrayNotHasKey('guest_phone', $reservation);
        $this->assertArrayNotHasKey('guest_email', $reservation);
        $this->assertArrayNotHasKey('notes', $reservation);
    }

    public function testRegistryLookupReturnsMaxGuestsOverrideWithoutLeakingPii(): void
    {
        $res = $this->callEndpoint(['code' => 'res-man-override10', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $reservation = $res['json']['reservation'];
        $this->assertSame(10, $reservation['max_guests']);
        $this->assertArrayNotHasKey('door_code', $reservation);
        $this->assertArrayNotHasKey('guest_email', $reservation);
        $this->assertArrayNotHasKey('guest_phone', $reservation);
        $this->assertArrayNotHasKey('total_price', $reservation);
        $this->assertArrayNotHasKey('notes', $reservation);
    }

    public function testRegistryLookupReportsCompletedStatusAndGuideUrl(): void
    {
        $res = $this->callEndpoint(['code' => 'res-man-completed1', 'lang' => 'es'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertSame('success', $res['json']['status']);
        $this->assertTrue($res['json']['reservation']['registry_completed']);
        $this->assertArrayHasKey('guide_url', $res['json']);
        $this->assertSame('guide/es.html?code=res-man-completed1', $res['json']['guide_url']);
    }

    public function testRegistryLookupEnglishReturnsCanonicalTrailingSlashGuideUrl(): void
    {
        $res = $this->callEndpoint(['code' => 'res-man-completed1', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertSame('success', $res['json']['status']);
        $this->assertTrue($res['json']['reservation']['registry_completed']);
        $this->assertSame('guide/?code=res-man-completed1', $res['json']['guide_url'] ?? null);
        $this->assertStringNotContainsString('index.html', (string) $res['json']['guide_url']);
    }

    public function testRegistryLookupHandlesCorsPreflight(): void
    {
        $res = $this->callEndpoint([], '', 'OPTIONS');

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame('', trim($res['stdout']));
    }

    public function testRegistryLookupReturns403AndConcludedStatusForConcludedReservation(): void
    {
        // Test in English
        $resEn = $this->callEndpoint(['code' => 'res-man-concluded1', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $resEn['exitCode'], $resEn['stderr']);
        $this->assertIsArray($resEn['json']);
        $this->assertFalse($resEn['json']['success']);
        $this->assertSame('concluded', $resEn['json']['status']);
        $this->assertSame('This reservation has concluded and registration is closed.', $resEn['json']['message']);
        $this->assertArrayNotHasKey('reservation', $resEn['json']);
        $this->assertArrayNotHasKey('credentials', $resEn['json']);

        // Test in Spanish
        $resEs = $this->callEndpoint(['code' => 'res-man-concluded1', 'lang' => 'es'], $this->getSqliteSetupCode());

        $this->assertSame(0, $resEs['exitCode'], $resEs['stderr']);
        $this->assertIsArray($resEs['json']);
        $this->assertFalse($resEs['json']['success']);
        $this->assertSame('concluded', $resEs['json']['status']);
        $this->assertSame('Esta reserva ha concluido y el registro se encuentra cerrado.', $resEs['json']['message']);
        $this->assertArrayNotHasKey('reservation', $resEs['json']);
        $this->assertArrayNotHasKey('credentials', $resEs['json']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function nonScalarQueryParameterProvider(): array
    {
        return [
            'array code' => [['code' => ['res-man-123456789abc']]],
            'array reservation_code' => [['reservation_code' => ['res-man-123456789abc']]],
            'array token' => [['token' => ['res-man-123456789abc']]],
            'mixed scalar code with array token alias' => [[
                'code' => 'res-man-123456789abc',
                'token' => ['evil'],
            ]],
            'array lang' => [[
                'code' => 'res-man-123456789abc',
                'lang' => ['en'],
            ]],
            'boolean code' => [['code' => true]],
            'boolean lang' => [[
                'code' => 'res-man-123456789abc',
                'lang' => false,
            ]],
        ];
    }

    /**
     * @dataProvider nonScalarQueryParameterProvider
     * @param array<string, mixed> $params
     */
    public function testRegistryLookupReturns400WithoutPhpErrorsOnNonScalarQueryParameters(array $params): void
    {
        $res = $this->callEndpoint($params, $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('invalid_request', $res['json']['status'] ?? null);
        $this->assertIsString($res['json']['error'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedReservationUidProvider(): array
    {
        return [
            'sqli sleep payload' => ["test' AND SLEEP(4)-- -"],
            'sqli boolean tautology' => ["test' OR 1=1--"],
            'path traversal' => ['../etc/passwd'],
            'overly long (>64 chars)' => [str_repeat('a', 65)],
            'too short (<3 chars)' => ['ab'],
            'embedded spaces' => ['res man 1234'],
            'backslash escape attempt' => ['res\\man-123'],
            'html angle brackets' => ['<script>alert(1)</script>'],
        ];
    }

    /**
     * @dataProvider malformedReservationUidProvider
     */
    public function testRegistryLookupRejectsMalformedUidBeforeDbAndRecordsAbuseStrike(string $malformedCode): void
    {
        $scannerIp = '203.0.113.41';
        $unreachableDbCode = $this->getUnreachableDbSetupCode($scannerIp);

        $res = $this->callEndpoint(['code' => $malformedCode, 'lang' => 'es'], $unreachableDbCode);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(404, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Malformed UID must fail before get_db_connection() with zero stderr output.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success'] ?? true);
        $this->assertSame('not_found', $res['json']['status'] ?? null);
        $this->assertSame('No se encontró ninguna reserva asociada a este código.', $res['json']['error'] ?? null);

        // Verify parity with a real DB-backed unknown UID response (zero format oracle)
        $dbNotFound = $this->callEndpoint(['code' => 'res-man-nonexistent', 'lang' => 'es'], $this->getSqliteSetupCode());
        $this->assertSame(404, $dbNotFound['statusCode'], $dbNotFound['stdout']);
        $this->assertSame($dbNotFound['json'], $res['json']);

        // Verify cross-endpoint abuse strike was recorded for the scanner IP hash
        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        $this->assertFileExists($strikesPath);
        $decoded = json_decode((string) file_get_contents($strikesPath), true);
        $this->assertIsArray($decoded);
        $ipHash = hash('sha256', $scannerIp);
        $this->assertArrayHasKey($ipHash, $decoded);
        $this->assertIsArray($decoded[$ipHash]['strikes'] ?? null);
        $this->assertCount(1, $decoded[$ipHash]['strikes']);
        $this->assertSame('malformed_reservation_uid', $decoded[$ipHash]['last_reason'] ?? null);
    }

    public function testRegistryLookupValidUnknownUidsQueryDbReturn404AndRecordZeroAbuseStrikes(): void
    {
        $guestIp = '198.51.100.41';

        // 1. Prove unreachable DB returns 503 for syntactically valid UID (confirming malformed UIDs truly skipped DB)
        $unreachableRes = $this->callEndpoint(
            ['code' => 'res-man-nonexistent', 'lang' => 'en'],
            $this->getUnreachableDbSetupCode($guestIp)
        );
        $this->assertSame(0, $unreachableRes['exitCode']);
        $this->assertSame(503, $unreachableRes['statusCode'], $unreachableRes['stdout']);
        $this->assertSame('service_unavailable', $unreachableRes['json']['status'] ?? null);

        // 2. Valid unknown Direct, Manual, and External UIDs query DB, return 404, and record ZERO abuse strikes
        $ipPrepend = $this->getSqliteSetupCode() . sprintf(' $_SERVER["REMOTE_ADDR"] = %s;', var_export($guestIp, true));
        foreach (['ovf_nonexistent_999', 'res-man-nonexistent', 'res-abnb-nonexistent'] as $unknownUid) {
            $res = $this->callEndpoint(['code' => $unknownUid, 'lang' => 'en'], $ipPrepend);
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame(404, $res['statusCode'], $res['stdout']);
            $this->assertSame('', trim($res['stderr']));
            $this->assertFalse($res['json']['success'] ?? true);
            $this->assertSame('not_found', $res['json']['status'] ?? null);
        }

        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        if (file_exists($strikesPath)) {
            $decoded = json_decode((string) file_get_contents($strikesPath), true);
            $this->assertIsArray($decoded);
            $this->assertArrayNotHasKey(hash('sha256', $guestIp), $decoded);
        } else {
            $this->assertFileDoesNotExist($strikesPath);
        }
    }

    public function testRegistryLookupSupportsValidDirectManualAndExternalUidPrefixes(): void
    {
        foreach ([
            'ovf_direct_12345' => '1606',
            'res-man-123456789abc' => '1707',
            'res-abnb-987654321' => '1707',
        ] as $uid => $expectedProperty) {
            $res = $this->callEndpoint(['code' => $uid, 'lang' => 'en'], $this->getSqliteSetupCode());
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame(200, $res['statusCode'], $res['stdout']);
            $this->assertTrue($res['json']['success'] ?? false);
            $this->assertSame($uid, $res['json']['reservation']['reservation_uid'] ?? null);
            $this->assertSame($expectedProperty, $res['json']['reservation']['property_id'] ?? null);
            $this->assertArrayNotHasKey('door_code', $res['json']['reservation']);
        }
    }

    public function testTenMalformedUidProbesOnRegistryLookupTriggerCrossEndpoint30MinCooldown(): void
    {
        $rootDir = dirname(__DIR__, 3);
        $apiDir = var_export($rootDir . '/public/api', true);

        $routerCode = <<<PHP
<?php
declare(strict_types=1);

\$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (isset(\$_SERVER['HTTP_X_TEST_IP']) && is_string(\$_SERVER['HTTP_X_TEST_IP']) && \$_SERVER['HTTP_X_TEST_IP'] !== '') {
    \$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_TEST_IP'];
}
\$_ENV['APP_ENV'] = 'testing';
\$_SERVER['APP_ENV'] = 'testing';

if (\$path === '/api/registry-lookup.php') {
    unset(\$GLOBALS['TEST_PDO']);
    \$_ENV['DB_HOST'] = '127.0.0.1;port=1';
    \$_ENV['DB_NAME'] = 'unreachable_db';
    \$_ENV['DB_USER'] = 'unreachable';
    \$_ENV['DB_PASS'] = 'unreachable';
    require {$apiDir} . '/registry-lookup.php';
    return true;
}

if (\$path === '/api/quote.php') {
    \$pdo = new PDO('sqlite::memory:');
    \$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    \$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    \$pdo->exec('CREATE TABLE property_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, property_id TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL, season_name TEXT NOT NULL, price_per_night REAL NOT NULL, min_stay INTEGER NOT NULL DEFAULT 2, cleaning_fee REAL NOT NULL DEFAULT 0.0, created_by INTEGER DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    \$GLOBALS['TEST_PDO'] = \$pdo;
    require {$apiDir} . '/quote.php';
    return true;
}

http_response_code(404);
echo 'Not found';
return true;
PHP;

        $server = BuiltInHttpServer::start($routerCode, $rootDir);

        try {
            $scannerHeaders = ['X-Test-Ip' => '203.0.113.47'];
            $bystanderHeaders = ['X-Test-Ip' => '198.51.100.47'];

            $payloads = [
                "test' AND SLEEP(4)-- -",
                "test' OR 1=1--",
                '../etc/passwd',
                str_repeat('a', 65),
                'ab',
                "1' UNION SELECT 1-- -",
                'bad code spaces',
                '../config.php',
                'x',
                "0' OR '1'='1",
            ];

            foreach ($payloads as $payload) {
                $probeRes = $server->get('/api/registry-lookup.php?code=' . rawurlencode($payload), $scannerHeaders);
                $this->assertSame(404, $probeRes['status'], $probeRes['body']);
                $decoded = json_decode($probeRes['body'], true);
                $this->assertIsArray($decoded);
                $this->assertFalse($decoded['success'] ?? true);
                $this->assertSame('not_found', $decoded['status'] ?? null);
            }

            [$quoteIn, $quoteOut] = RelativeStayDates::future(15, 3, $this->today);
            $quotePath = "/api/quote.php?property_id=1606&check_in={$quoteIn}&check_out={$quoteOut}";

            // Cross-endpoint 30-min cooldown is now active for scanner IP on quote.php
            $blocked = $server->get($quotePath, $scannerHeaders);
            $this->assertSame(429, $blocked['status'], $blocked['body']);
            $this->assertArrayHasKey('retry-after', $blocked['headers']);
            $this->assertMatchesRegularExpression('/^\d+$/', $blocked['headers']['retry-after']);
            $retryAfter = (int) $blocked['headers']['retry-after'];
            $this->assertGreaterThanOrEqual(1790, $retryAfter);
            $this->assertLessThanOrEqual(1800, $retryAfter);

            // Unrelated bystander IP is completely unaffected
            $bystander = $server->get($quotePath, $bystanderHeaders);
            $this->assertSame(200, $bystander['status'], $bystander['body']);
        } finally {
            $server->stop();
        }
    }

    private function getUnreachableDbSetupCode(string $remoteAddr = '203.0.113.40'): string
    {
        return sprintf(
            'unset($GLOBALS["TEST_PDO"]); $_ENV["DB_HOST"] = "127.0.0.1;port=1"; $_ENV["DB_NAME"] = "unreachable_db"; $_ENV["DB_USER"] = "unreachable"; $_ENV["DB_PASS"] = "unreachable"; $_SERVER["REMOTE_ADDR"] = %s;',
            var_export($remoteAddr, true)
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array{exitCode: int, statusCode: int, stdout: string, stderr: string, json: mixed}
     */
    private function callEndpoint(array $params = [], string $prependCode = '', string $method = 'GET'): array
    {
        $rateLimitFile = sys_get_temp_dir() . '/ovf_registry_lookup_rate_limits.json';
        if (file_exists($rateLimitFile)) {
            @unlink($rateLimitFile);
        }

        $statusFile = tempnam(sys_get_temp_dir(), 'ovf_reg_lookup_status_');
        if ($statusFile === false) {
            $this->fail('Failed to allocate temporary status file for registry-lookup endpoint test.');
        }

        $phpCode = sprintf(
            'register_shutdown_function(function () { file_put_contents(%s, (string) (http_response_code() ?: 200)); }); %s; $_SERVER["REQUEST_METHOD"] = %s; $_GET = %s; require %s;',
            var_export($statusFile, true),
            $prependCode,
            var_export($method, true),
            var_export($params, true),
            var_export(dirname(__DIR__, 3) . '/public/api/registry-lookup.php', true)
        );

        $process = proc_open(
            ['php', '-r', $phpCode],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );

        if (!is_resource($process)) {
            @unlink($statusFile);
            $this->fail('Failed to spawn php process for registry-lookup endpoint test.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        $statusRaw = is_file($statusFile) ? trim((string) file_get_contents($statusFile)) : '';
        @unlink($statusFile);
        $statusCode = is_numeric($statusRaw) ? (int) $statusRaw : 0;
        $json = json_decode((string)$stdout, true);

        return [
            'exitCode' => $exitCode,
            'statusCode' => $statusCode,
            'stdout' => (string)$stdout,
            'stderr' => (string)$stderr,
            'json' => is_array($json) ? $json : null,
        ];
    }
}
