<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use OceanViewFlats\Tests\Support\BuiltInHttpServer;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use PHPUnit\Framework\TestCase;

final class GuideAccessEndpointTest extends TestCase
{
    private function getSqliteSetupCode(): string
    {
        [$pendingIn, $pendingOut] = RelativeStayDates::future(20, 3);
        [$unregIn, $unregOut] = RelativeStayDates::future(24, 4);
        [$completedIn, $completedOut] = RelativeStayDates::future(31, 4);
        [$dynamicIn, $dynamicOut] = RelativeStayDates::future(40, 5);
        [$concludedIn, $concludedOut] = RelativeStayDates::past(30, 4);
        [$concludedUnregIn, $concludedUnregOut] = RelativeStayDates::past(15, 4);

        return strtr(<<<'PHP'
$_ENV['PROPERTY_1606_DOOR_CODE'] = '0111606#';
$_ENV['PROPERTY_1606_WIFI_PASSWORD'] = 'TestWifi1606!';
$_ENV['PROPERTY_1707_DOOR_CODE'] = '0111707#';
$_ENV['PROPERTY_1707_WIFI_PASSWORD'] = 'TestWifi1707!';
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
    source TEXT DEFAULT 'web',
    external_confirmation_code TEXT DEFAULT NULL,
    channel_block_uid TEXT DEFAULT NULL,
    refunded_amount REAL DEFAULT 0.0,
    lang TEXT,
    registry_completed INTEGER DEFAULT 0,
    registry_completed_at TEXT,
    door_code TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, created_at)
    VALUES ('ovf_pending_1', '1606', 'Pending Guest', 'pending@example.com', '__PENDING_IN__', '__PENDING_OUT__', 1500000, 'pending_payment', 0, datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, created_at)
    VALUES ('ovf_unregistered_1', '1606', 'Unregistered Guest', 'unregistered@example.com', '__UNREG_IN__', '__UNREG_OUT__', 1800000, 'confirmed', 0, datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, registry_completed_at, created_at)
    VALUES ('ovf_completed_1', '1707', 'Completed Guest', 'completed@example.com', '__COMPLETED_IN__', '__COMPLETED_OUT__', 2200000, 'confirmed', 1, datetime('now'), datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, registry_completed_at, door_code, created_at)
    VALUES ('ovf_dynamic_1', '1606', 'Dynamic Guest', 'dynamic@example.com', '__DYNAMIC_IN__', '__DYNAMIC_OUT__', 2500000, 'confirmed', 1, datetime('now'), '0876543#', datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, registry_completed_at, door_code, created_at)
    VALUES ('ovf_concluded_1', '1606', 'Concluded Past Guest', 'past@example.com', '__CONCLUDED_IN__', '__CONCLUDED_OUT__', 1200000, 'confirmed', 1, datetime('now'), '0987654#', datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, created_at)
    VALUES ('ovf_concluded_unregistered', '1707', 'Unregistered Concluded Guest', 'unreg_past@example.com', '__CONCLUDED_UNREG_IN__', '__CONCLUDED_UNREG_OUT__', 1300000, 'confirmed', 0, datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, registry_completed_at, door_code, source, created_at)
    VALUES ('res-man-completed1', '1606', 'Manual Completed Guest', 'manual_completed@example.com', '__COMPLETED_IN__', '__COMPLETED_OUT__', 2000000, 'confirmed', 1, datetime('now'), '0654321#', 'manual', datetime('now'))");
$pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, check_in, check_out, total_price, status, registry_completed, registry_completed_at, door_code, source, created_at)
    VALUES ('res-abnb-completed1', '1707', 'Airbnb Completed Guest', 'abnb_completed@example.com', '__COMPLETED_IN__', '__COMPLETED_OUT__', 2100000, 'confirmed', 1, datetime('now'), '0765432#', 'airbnb', datetime('now'))");
$GLOBALS['TEST_PDO'] = $pdo;
PHP, [
            '__PENDING_IN__' => $pendingIn,
            '__PENDING_OUT__' => $pendingOut,
            '__UNREG_IN__' => $unregIn,
            '__UNREG_OUT__' => $unregOut,
            '__COMPLETED_IN__' => $completedIn,
            '__COMPLETED_OUT__' => $completedOut,
            '__DYNAMIC_IN__' => $dynamicIn,
            '__DYNAMIC_OUT__' => $dynamicOut,
            '__CONCLUDED_IN__' => $concludedIn,
            '__CONCLUDED_OUT__' => $concludedOut,
            '__CONCLUDED_UNREG_IN__' => $concludedUnregIn,
            '__CONCLUDED_UNREG_OUT__' => $concludedUnregOut,
        ]);
    }

    public function testGuideAccessEndpointReturns400WhenCodeIsMissing(): void
    {
        $res = $this->callEndpoint([]);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertFalse($res['json']['verified']);
        $this->assertSame('not_found', $res['json']['status']);
        $this->assertSame('missing_code', $res['json']['reason']);
    }

    public function testGuideAccessEndpointReturns404WhenReservationNotFound(): void
    {
        $res = $this->callEndpoint(['code' => 'ovf_nonexistent_999'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertFalse($res['json']['verified']);
        $this->assertSame('not_found', $res['json']['status']);
    }

    public function testGuideAccessEndpointReturns403WhenReservationIsPending(): void
    {
        $res = $this->callEndpoint(['code' => 'ovf_pending_1'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertFalse($res['json']['verified']);
        $this->assertSame('unauthorized', $res['json']['status']);
        $this->assertArrayNotHasKey('credentials', $res['json']);
    }

    public function testGuideAccessEndpointReturnsRegistryRequiredAndWithholdsCredentials(): void
    {
        $res = $this->callEndpoint(['code' => 'ovf_unregistered_1', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertFalse($res['json']['verified']);
        $this->assertSame('registry_required', $res['json']['status']);
        $this->assertSame('registry_required', $res['json']['reason']);
        $this->assertArrayNotHasKey('credentials', $res['json']);
        $this->assertArrayHasKey('registry_url', $res['json']);
        $this->assertStringStartsWith('/registry/?', (string) $res['json']['registry_url']);
        $this->assertStringNotContainsString('/index.html', (string) $res['json']['registry_url']);
        $this->assertStringContainsString('ovf_unregistered_1', $res['json']['registry_url']);
        $this->assertStringContainsString('1606', $res['json']['registry_url']);
    }

    public function testGuideAccessEndpointReturnsVerifiedAndReleasesCredentials(): void
    {
        $res = $this->callEndpoint(['code' => 'ovf_completed_1', 'lang' => 'es'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertTrue($res['json']['verified']);
        $this->assertSame('verified', $res['json']['status']);
        $this->assertArrayHasKey('credentials', $res['json']);
        $this->assertSame('0111707#', $res['json']['credentials']['door_code']);
        $this->assertSame('APTO1707', $res['json']['credentials']['wifi_ssid']);
        $this->assertSame('TestWifi1707!', $res['json']['credentials']['wifi_password']);
        $this->assertSame('95', $res['json']['credentials']['parking_spot']);
        $this->assertArrayHasKey('reservation', $res['json']);
        $this->assertSame('Completed Guest', $res['json']['reservation']['guest_name']);
        $this->assertSame('1707', $res['json']['reservation']['property_id']);
    }

    public function testGuideAccessEndpointReturnsDynamicGuestSpecificDoorCode(): void
    {
        $res = $this->callEndpoint(['code' => 'ovf_dynamic_1', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertTrue($res['json']['verified']);
        $this->assertSame('verified', $res['json']['status']);
        $this->assertArrayHasKey('credentials', $res['json']);
        $this->assertSame('0876543#', $res['json']['credentials']['door_code']);
        $this->assertSame('APTO1606', $res['json']['credentials']['wifi_ssid']);
        $this->assertSame('TestWifi1606!', $res['json']['credentials']['wifi_password']);
        $this->assertSame('87', $res['json']['credentials']['parking_spot']);
    }

    public function testGuideAccessEndpointHandlesCorsPreflightOptionsRequest(): void
    {
        $res = $this->callEndpoint([], '', 'OPTIONS');

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame('', trim($res['stdout']));
    }

    public function testGuideAccessEndpointReturnsLocalizedRegistryRequiredMessage(): void
    {
        $resEs = $this->callEndpoint(['code' => 'ovf_unregistered_1', 'lang' => 'es'], $this->getSqliteSetupCode());
        $this->assertSame(0, $resEs['exitCode'], $resEs['stderr']);
        $this->assertStringContainsString('registro', strtolower($resEs['json']['message']));

        $resJa = $this->callEndpoint(['code' => 'ovf_unregistered_1', 'lang' => 'ja'], $this->getSqliteSetupCode());
        $this->assertSame(0, $resJa['exitCode'], $resJa['stderr']);
        $this->assertStringContainsString('名簿登録', $resJa['json']['message']);
    }

    public function testGuideAccessEndpointReturns403AndConcludedStatusForConcludedReservation(): void
    {
        // 1. English localized response
        $resEn = $this->callEndpoint(['code' => 'ovf_concluded_1', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $resEn['exitCode'], $resEn['stderr']);
        $this->assertIsArray($resEn['json']);
        $this->assertFalse($resEn['json']['success']);
        $this->assertFalse($resEn['json']['verified']);
        $this->assertSame('concluded', $resEn['json']['status']);
        $this->assertSame('concluded', $resEn['json']['reason']);
        $this->assertSame('This reservation has concluded and its details are no longer accessible.', $resEn['json']['message']);

        // Zero credentials & zero reservation disclosure contract
        $this->assertArrayNotHasKey('credentials', $resEn['json']);
        $this->assertArrayNotHasKey('reservation', $resEn['json']);
        $this->assertArrayNotHasKey('registry_url', $resEn['json']);
        $this->assertStringNotContainsString('0987654#', $resEn['stdout']);
        $this->assertStringNotContainsString('APTO1606', $resEn['stdout']);
        $this->assertStringNotContainsString('TestWifi1606!', $resEn['stdout']);

        // 2. Spanish localized response
        $resEs = $this->callEndpoint(['code' => 'ovf_concluded_1', 'lang' => 'es'], $this->getSqliteSetupCode());
        $this->assertSame(0, $resEs['exitCode'], $resEs['stderr']);
        $this->assertIsArray($resEs['json']);
        $this->assertFalse($resEs['json']['success']);
        $this->assertSame('concluded', $resEs['json']['status']);
        $this->assertSame('Esta reservación ha concluido y sus detalles ya no se encuentran disponibles.', $resEs['json']['message']);
        $this->assertArrayNotHasKey('credentials', $resEs['json']);
        $this->assertArrayNotHasKey('reservation', $resEs['json']);

        // 3. Japanese localized response
        $resJa = $this->callEndpoint(['code' => 'ovf_concluded_1', 'lang' => 'ja'], $this->getSqliteSetupCode());
        $this->assertSame(0, $resJa['exitCode'], $resJa['stderr']);
        $this->assertIsArray($resJa['json']);
        $this->assertFalse($resJa['json']['success']);
        $this->assertSame('concluded', $resJa['json']['status']);
        $this->assertSame('この予約はすでに終了しており、詳細は表示されません。', $resJa['json']['message']);
        $this->assertArrayNotHasKey('credentials', $resJa['json']);
        $this->assertArrayNotHasKey('reservation', $resJa['json']);
    }

    public function testGuideAccessEndpointReturnsConcludedEvenWhenRegistryWasNeverCompleted(): void
    {
        $res = $this->callEndpoint(['code' => 'ovf_concluded_unregistered', 'lang' => 'en'], $this->getSqliteSetupCode());

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertFalse($res['json']['verified']);
        $this->assertSame('concluded', $res['json']['status']);
        $this->assertSame('concluded', $res['json']['reason']);
        $this->assertArrayNotHasKey('credentials', $res['json']);
        $this->assertArrayNotHasKey('reservation', $res['json']);
        $this->assertArrayNotHasKey('registry_url', $res['json']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function nonScalarParameterProvider(): array
    {
        return [
            'array code' => [['code' => ['ovf_completed_1']]],
            'array reservation_code' => [['reservation_code' => ['ovf_completed_1']]],
            'array token' => [['token' => ['ovf_completed_1']]],
            'mixed scalar code with array token alias' => [[
                'code' => 'ovf_completed_1',
                'token' => ['evil'],
            ]],
            'array lang' => [[
                'code' => 'ovf_completed_1',
                'lang' => ['es'],
            ]],
            'nested object-like code' => [['code' => ['nested' => 'ovf_completed_1']]],
            'boolean code' => [['code' => true]],
            'boolean lang' => [[
                'code' => 'ovf_completed_1',
                'lang' => false,
            ]],
        ];
    }

    /**
     * @dataProvider nonScalarParameterProvider
     * @param array<string, mixed> $params
     */
    public function testGuideAccessGetReturns400WithoutPhpErrorsOnNonScalarParams(array $params): void
    {
        $res = $this->callEndpoint($params, $this->getSqliteSetupCode(), 'GET');

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertFalse($res['json']['verified'] ?? true);
        $this->assertSame('invalid_request', $res['json']['status'] ?? null);
        $this->assertIsString($res['json']['error'] ?? null);
        $this->assertArrayNotHasKey('credentials', $res['json']);
    }

    /**
     * @dataProvider nonScalarParameterProvider
     * @param array<string, mixed> $payload
     */
    public function testGuideAccessPostJsonReturns400WithoutPhpErrorsOnNonScalarParams(array $payload): void
    {
        $jsonBody = json_encode($payload);
        $this->assertIsString($jsonBody);

        $res = $this->callEndpoint([], $this->getSqliteSetupCode(), 'POST', [], $jsonBody);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertFalse($res['json']['verified'] ?? true);
        $this->assertSame('invalid_request', $res['json']['status'] ?? null);
        $this->assertIsString($res['json']['error'] ?? null);
        $this->assertArrayNotHasKey('credentials', $res['json']);
    }

    /**
     * @dataProvider nonScalarParameterProvider
     * @param array<string, mixed> $postParams
     */
    public function testGuideAccessPostFormReturns400WithoutPhpErrorsOnNonScalarParams(array $postParams): void
    {
        $res = $this->callEndpoint([], $this->getSqliteSetupCode(), 'POST', $postParams);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertFalse($res['json']['verified'] ?? true);
        $this->assertSame('invalid_request', $res['json']['status'] ?? null);
        $this->assertIsString($res['json']['error'] ?? null);
        $this->assertArrayNotHasKey('credentials', $res['json']);
    }

    public function testGuideAccessPostRejectsNonScalarQueryLangEvenWhenBodyLangIsValidScalar(): void
    {
        // POST JSON with ?lang[]=es and valid body lang="en"
        $resJson = $this->callEndpoint(
            ['lang' => ['es']],
            $this->getSqliteSetupCode(),
            'POST',
            [],
            (string) json_encode(['code' => 'ovf_completed_1', 'lang' => 'en'])
        );
        $this->assertSame(0, $resJson['exitCode'], $resJson['stderr']);
        $this->assertSame(400, $resJson['statusCode'], $resJson['stdout']);
        $this->assertSame('', trim($resJson['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($resJson['json']);
        $this->assertFalse($resJson['json']['success'] ?? true);
        $this->assertFalse($resJson['json']['verified'] ?? true);
        $this->assertSame('invalid_request', $resJson['json']['status'] ?? null);
        $this->assertArrayNotHasKey('credentials', $resJson['json']);

        // POST form with ?lang[]=es and valid body lang="en"
        $resForm = $this->callEndpoint(
            ['lang' => ['es']],
            $this->getSqliteSetupCode(),
            'POST',
            ['code' => 'ovf_completed_1', 'lang' => 'en']
        );
        $this->assertSame(0, $resForm['exitCode'], $resForm['stderr']);
        $this->assertSame(400, $resForm['statusCode'], $resForm['stdout']);
        $this->assertSame('', trim($resForm['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($resForm['json']);
        $this->assertFalse($resForm['json']['success'] ?? true);
        $this->assertFalse($resForm['json']['verified'] ?? true);
        $this->assertSame('invalid_request', $resForm['json']['status'] ?? null);
        $this->assertArrayNotHasKey('credentials', $resForm['json']);
    }

    public function testGuideAccessPostJsonAndFormPreserveAdr0001AndAdr0009Invariants(): void
    {
        // Valid POST JSON releases credentials when registry is completed
        $resVerified = $this->callEndpoint(
            [],
            $this->getSqliteSetupCode(),
            'POST',
            [],
            (string) json_encode(['code' => 'ovf_completed_1', 'lang' => 'es'])
        );
        $this->assertSame(0, $resVerified['exitCode'], $resVerified['stderr']);
        $this->assertSame(200, $resVerified['statusCode'], $resVerified['stdout']);
        $this->assertSame('', trim($resVerified['stderr']));
        $this->assertTrue($resVerified['json']['verified'] ?? false);
        $this->assertSame('0111707#', $resVerified['json']['credentials']['door_code'] ?? null);

        // Valid POST form enforces ADR 0001 gating when registry is not completed
        $resUnreg = $this->callEndpoint(
            [],
            $this->getSqliteSetupCode(),
            'POST',
            ['token' => 'ovf_unregistered_1', 'lang' => 'en']
        );
        $this->assertSame(0, $resUnreg['exitCode'], $resUnreg['stderr']);
        $this->assertSame(200, $resUnreg['statusCode'], $resUnreg['stdout']);
        $this->assertSame('', trim($resUnreg['stderr']));
        $this->assertFalse($resUnreg['json']['verified'] ?? true);
        $this->assertSame('registry_required', $resUnreg['json']['status'] ?? null);
        $this->assertArrayNotHasKey('credentials', $resUnreg['json']);

        // Valid POST JSON enforces ADR 0009 concluded reservation redaction
        $resConcluded = $this->callEndpoint(
            [],
            $this->getSqliteSetupCode(),
            'POST',
            [],
            (string) json_encode(['reservation_code' => 'ovf_concluded_1', 'lang' => 'en'])
        );
        $this->assertSame(0, $resConcluded['exitCode'], $resConcluded['stderr']);
        $this->assertSame(403, $resConcluded['statusCode'], $resConcluded['stdout']);
        $this->assertSame('', trim($resConcluded['stderr']));
        $this->assertFalse($resConcluded['json']['success'] ?? true);
        $this->assertSame('concluded', $resConcluded['json']['status'] ?? null);
        $this->assertArrayNotHasKey('credentials', $resConcluded['json']);
        $this->assertArrayNotHasKey('reservation', $resConcluded['json']);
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
            'embedded spaces' => ['ovf bad code'],
            'backslash escape attempt' => ['ovf\\12345'],
            'html angle brackets' => ['<script>alert(1)</script>'],
        ];
    }

    /**
     * @dataProvider malformedReservationUidProvider
     */
    public function testGuideAccessGetRejectsMalformedUidBeforeDbAndRecordsAbuseStrike(string $malformedCode): void
    {
        $scannerIp = '203.0.113.51';
        $res = $this->callEndpoint(
            ['code' => $malformedCode, 'lang' => 'es'],
            $this->getUnreachableDbSetupCode($scannerIp),
            'GET'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(404, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Malformed UID must fail before get_db_connection() with zero stderr output.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success'] ?? true);
        $this->assertFalse($res['json']['verified'] ?? true);
        $this->assertSame('not_found', $res['json']['status'] ?? null);
        $this->assertSame('not_found', $res['json']['reason'] ?? null);
        $this->assertSame('No se encontró ninguna reserva asociada a este código.', $res['json']['message'] ?? null);
        $this->assertSame('No se encontró ninguna reserva asociada a este código.', $res['json']['error'] ?? null);
        $this->assertArrayNotHasKey('credentials', $res['json']);

        // Verify exact JSON parity with DB-backed unknown UID (zero format oracle)
        $dbNotFound = $this->callEndpoint(['code' => 'ovf_nonexistent_999', 'lang' => 'es'], $this->getSqliteSetupCode(), 'GET');
        $this->assertSame(404, $dbNotFound['statusCode'], $dbNotFound['stdout']);
        $this->assertSame($dbNotFound['json'], $res['json']);

        // Verify cross-endpoint abuse strike recorded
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

    /**
     * @dataProvider malformedReservationUidProvider
     */
    public function testGuideAccessPostJsonRejectsMalformedUidBeforeDbAndRecordsAbuseStrike(string $malformedCode): void
    {
        $scannerIp = '203.0.113.52';
        $body = json_encode(['code' => $malformedCode, 'lang' => 'en']);
        $this->assertIsString($body);

        $res = $this->callEndpoint(
            [],
            $this->getUnreachableDbSetupCode($scannerIp),
            'POST',
            [],
            $body
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(404, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Malformed POST JSON UID must fail before get_db_connection().');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success'] ?? true);
        $this->assertFalse($res['json']['verified'] ?? true);
        $this->assertSame('not_found', $res['json']['status'] ?? null);
        $this->assertSame('not_found', $res['json']['reason'] ?? null);
        $this->assertArrayNotHasKey('credentials', $res['json']);

        // Verify exact JSON parity with DB-backed unknown UID
        $dbNotFound = $this->callEndpoint(
            [],
            $this->getSqliteSetupCode(),
            'POST',
            [],
            (string) json_encode(['code' => 'ovf_nonexistent_999', 'lang' => 'en'])
        );
        $this->assertSame(404, $dbNotFound['statusCode'], $dbNotFound['stdout']);
        $this->assertSame($dbNotFound['json'], $res['json']);

        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        $this->assertFileExists($strikesPath);
        $decoded = json_decode((string) file_get_contents($strikesPath), true);
        $this->assertIsArray($decoded);
        $ipHash = hash('sha256', $scannerIp);
        $this->assertArrayHasKey($ipHash, $decoded);
        $this->assertCount(1, $decoded[$ipHash]['strikes']);
    }

    public function testGuideAccessPostFormRejectsMalformedUidBeforeDbAndRecordsAbuseStrikes(): void
    {
        $scannerIp = '203.0.113.53';
        $cases = [
            ['code' => "test' AND SLEEP(4)-- -", 'lang' => 'en'],
            ['reservation_code' => '../etc/passwd', 'lang' => 'es'],
            ['token' => str_repeat('z', 65), 'lang' => 'en'],
        ];

        foreach ($cases as $postParams) {
            $res = $this->callEndpoint([], $this->getUnreachableDbSetupCode($scannerIp), 'POST', $postParams);
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame(404, $res['statusCode'], $res['stdout']);
            $this->assertSame('', trim($res['stderr']));
            $this->assertFalse($res['json']['success'] ?? true);
            $this->assertFalse($res['json']['verified'] ?? true);
            $this->assertSame('not_found', $res['json']['status'] ?? null);
            $this->assertArrayNotHasKey('credentials', $res['json']);
        }

        $strikesPath = sys_get_temp_dir() . '/ovf_api_abuse_strikes.json';
        $this->assertFileExists($strikesPath);
        $decoded = json_decode((string) file_get_contents($strikesPath), true);
        $this->assertIsArray($decoded);
        $ipHash = hash('sha256', $scannerIp);
        $this->assertArrayHasKey($ipHash, $decoded);
        $this->assertCount(3, $decoded[$ipHash]['strikes']);
    }

    public function testGuideAccessValidUnknownUidsQueryDbReturn404AndRecordZeroAbuseStrikes(): void
    {
        $guestIp = '198.51.100.51';

        // 1. Prove unreachable DB returns 503 for syntactically valid UID (confirming malformed UIDs truly bypassed DB)
        $unreachableRes = $this->callEndpoint(
            ['code' => 'ovf_nonexistent_999', 'lang' => 'en'],
            $this->getUnreachableDbSetupCode($guestIp),
            'GET'
        );
        $this->assertSame(0, $unreachableRes['exitCode']);
        $this->assertSame(503, $unreachableRes['statusCode'], $unreachableRes['stdout']);
        $this->assertSame('service_unavailable', $unreachableRes['json']['status'] ?? null);

        // 2. Valid unknown Direct, Manual, and External UIDs query DB across GET & POST and record ZERO abuse strikes
        $ipPrepend = $this->getSqliteSetupCode() . sprintf(' $_SERVER["REMOTE_ADDR"] = %s;', var_export($guestIp, true));
        foreach (['ovf_nonexistent_999', 'res-man-nonexistent', 'res-abnb-nonexistent'] as $unknownUid) {
            $resGet = $this->callEndpoint(['code' => $unknownUid, 'lang' => 'en'], $ipPrepend, 'GET');
            $this->assertSame(0, $resGet['exitCode'], $resGet['stderr']);
            $this->assertSame(404, $resGet['statusCode'], $resGet['stdout']);
            $this->assertSame('not_found', $resGet['json']['status'] ?? null);

            $resPost = $this->callEndpoint([], $ipPrepend, 'POST', [], (string) json_encode(['code' => $unknownUid, 'lang' => 'en']));
            $this->assertSame(0, $resPost['exitCode'], $resPost['stderr']);
            $this->assertSame(404, $resPost['statusCode'], $resPost['stdout']);
            $this->assertSame('not_found', $resPost['json']['status'] ?? null);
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

    public function testGuideAccessSupportsValidDirectManualAndExternalUidPrefixes(): void
    {
        foreach ([
            'ovf_completed_1' => '0111707#',
            'res-man-completed1' => '0654321#',
            'res-abnb-completed1' => '0765432#',
        ] as $uid => $expectedDoorCode) {
            $res = $this->callEndpoint(['code' => $uid, 'lang' => 'en'], $this->getSqliteSetupCode(), 'GET');
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame(200, $res['statusCode'], $res['stdout']);
            $this->assertTrue($res['json']['verified'] ?? false);
            $this->assertSame($expectedDoorCode, $res['json']['credentials']['door_code'] ?? null);
        }
    }

    public function testTenMalformedUidProbesOnGuideAccessTriggerCrossEndpoint30MinCooldown(): void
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

if (\$path === '/api/guide-access.php') {
    unset(\$GLOBALS['TEST_PDO']);
    \$_ENV['DB_HOST'] = '127.0.0.1;port=1';
    \$_ENV['DB_NAME'] = 'unreachable_db';
    \$_ENV['DB_USER'] = 'unreachable';
    \$_ENV['DB_PASS'] = 'unreachable';
    require {$apiDir} . '/guide-access.php';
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
            $scannerHeaders = ['X-Test-Ip' => '203.0.113.58'];
            $bystanderHeaders = ['X-Test-Ip' => '198.51.100.58'];

            $getPayloads = [
                "test' AND SLEEP(4)-- -",
                "test' OR 1=1--",
                '../etc/passwd',
                str_repeat('a', 65),
                'ab',
            ];
            foreach ($getPayloads as $payload) {
                $probeRes = $server->get('/api/guide-access.php?code=' . rawurlencode($payload), $scannerHeaders);
                $this->assertSame(404, $probeRes['status'], $probeRes['body']);
                $decoded = json_decode($probeRes['body'], true);
                $this->assertIsArray($decoded);
                $this->assertFalse($decoded['verified'] ?? true);
                $this->assertSame('not_found', $decoded['status'] ?? null);
            }

            $postPayloads = [
                "1' UNION SELECT 1-- -",
                'bad code spaces',
                '../config.php',
                'x',
                "0' OR '1'='1",
            ];
            foreach ($postPayloads as $payload) {
                $probeRes = $server->post(
                    '/api/guide-access.php',
                    (string) json_encode(['code' => $payload, 'lang' => 'en']),
                    array_merge($scannerHeaders, ['Content-Type' => 'application/json'])
                );
                $this->assertSame(404, $probeRes['status'], $probeRes['body']);
                $decoded = json_decode($probeRes['body'], true);
                $this->assertIsArray($decoded);
                $this->assertFalse($decoded['verified'] ?? true);
                $this->assertSame('not_found', $decoded['status'] ?? null);
            }

            [$quoteIn, $quoteOut] = RelativeStayDates::future(15, 3);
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

    private function getUnreachableDbSetupCode(string $remoteAddr = '203.0.113.50'): string
    {
        return sprintf(
            'unset($GLOBALS["TEST_PDO"]); $_ENV["DB_HOST"] = "127.0.0.1;port=1"; $_ENV["DB_NAME"] = "unreachable_db"; $_ENV["DB_USER"] = "unreachable"; $_ENV["DB_PASS"] = "unreachable"; $_SERVER["REMOTE_ADDR"] = %s;',
            var_export($remoteAddr, true)
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ovf_guide_access_rate_limits.json', 'ovf_quote_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $path = sys_get_temp_dir() . '/' . $file;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (['ovf_guide_access_rate_limits.json', 'ovf_quote_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $path = sys_get_temp_dir() . '/' . $file;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $postParams
     * @return array{exitCode: int, statusCode: int, stdout: string, stderr: string, json: mixed}
     */
    private function callEndpoint(
        array $params = [],
        string $prependCode = '',
        string $method = 'GET',
        array $postParams = [],
        ?string $rawBody = null
    ): array {
        $rateLimitFile = sys_get_temp_dir() . '/ovf_guide_access_rate_limits.json';
        if (file_exists($rateLimitFile)) {
            @unlink($rateLimitFile);
        }

        $statusFile = tempnam(sys_get_temp_dir(), 'ovf_guide_access_status_');
        if ($statusFile === false) {
            $this->fail('Failed to allocate temporary status file for guide-access endpoint test.');
        }

        $phpCode = sprintf(
            'register_shutdown_function(function () { file_put_contents(%s, (string) (http_response_code() ?: 200)); }); %s; $_SERVER["REQUEST_METHOD"] = %s; $_GET = %s; $_POST = %s; require %s;',
            var_export($statusFile, true),
            $prependCode,
            var_export($method, true),
            var_export($params, true),
            var_export($postParams, true),
            var_export(dirname(__DIR__, 3) . '/public/api/guide-access.php', true)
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
            $this->fail('Failed to spawn php process for guide-access endpoint test.');
        }

        if ($rawBody !== null) {
            fwrite($pipes[0], $rawBody);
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

        return [
            'exitCode' => $exitCode,
            'statusCode' => $statusCode,
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'json' => json_decode((string) $stdout, true),
        ];
    }
}
