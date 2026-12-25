<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use OceanViewFlats\Domain\Security\CaptchaChallengeService;
use OceanViewFlats\Tests\Support\PdoQueryAssertionsTrait;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use PDO;
use PHPUnit\Framework\TestCase;

final class GuestRegistryEndpointTest extends TestCase
{
    use PdoQueryAssertionsTrait;

    private const TEST_CAPTCHA_SECRET = 'test-registry-captcha-secret-2026';

    private string $dbPath;
    private string $nonceStorePath;
    private PDO $pdo;
    private string $activeCheckIn;
    private string $activeCheckOut;
    private string $concludedCheckIn;
    private string $concludedCheckOut;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->activeCheckIn, $this->activeCheckOut] = RelativeStayDates::future(30, 5);
        [$this->concludedCheckIn, $this->concludedCheckOut] = RelativeStayDates::past(30, 4);

        $_ENV['APP_ENCRYPTION_KEY'] = 'test-registry-encryption-key-32b';

        $this->dbPath = sys_get_temp_dir() . '/test_registry_' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->nonceStorePath = sys_get_temp_dir() . '/ovf_test_registry_nonces_' . bin2hex(random_bytes(6)) . '/store.json';
        $this->pdo = new PDO('sqlite:' . $this->dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->createSchema();
        $this->seedFixtures();

        foreach (['ovf_registry_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $rateLimitFile = sys_get_temp_dir() . '/' . $file;
            if (file_exists($rateLimitFile)) {
                @unlink($rateLimitFile);
            }
        }
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_ENCRYPTION_KEY']);
        parent::tearDown();

        foreach (['ovf_registry_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $rateLimitFile = sys_get_temp_dir() . '/' . $file;
            if (file_exists($rateLimitFile)) {
                @unlink($rateLimitFile);
            }
        }

        if (isset($this->dbPath) && file_exists($this->dbPath)) {
            @unlink($this->dbPath);
        }

        if (isset($this->nonceStorePath) && file_exists($this->nonceStorePath)) {
            @unlink($this->nonceStorePath);
        }
        if (isset($this->nonceStorePath) && is_dir(dirname($this->nonceStorePath))) {
            @rmdir(dirname($this->nonceStorePath));
        }
    }

    private function createSchema(): void
    {
        $this->pdo->exec("
            CREATE TABLE reservations (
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
                mercadopago_preference_id TEXT,
                mercadopago_payment_id TEXT,
                payment_status TEXT,
                payment_detail TEXT,
                notes TEXT,
                source TEXT DEFAULT 'web',
                external_confirmation_code TEXT DEFAULT NULL,
                channel_block_uid TEXT DEFAULT NULL,
                refunded_amount REAL DEFAULT 0.0,
                lang TEXT,
                registry_completed INTEGER DEFAULT 0,
                registry_completed_at TEXT,
                door_code TEXT,
                max_guests INTEGER NOT NULL DEFAULT 6,
                privacy_policy_version TEXT DEFAULT NULL,
                privacy_consent_at TEXT DEFAULT NULL,
                privacy_consent_ip TEXT DEFAULT NULL,
                pii_redacted_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE guest_registries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT,
                property_id TEXT,
                check_in TEXT,
                check_out TEXT,
                guest_count INTEGER DEFAULT 1,
                guests_payload TEXT,
                car_plates TEXT,
                car_model TEXT,
                ip_address TEXT,
                privacy_policy_version TEXT DEFAULT NULL,
                privacy_consent_at TEXT DEFAULT NULL,
                privacy_consent_ip TEXT DEFAULT NULL,
                minor_guardian_consent INTEGER NOT NULL DEFAULT 0,
                pii_redacted_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE admin_audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER,
                action TEXT,
                entity_type TEXT,
                entity_id TEXT,
                payload_before TEXT,
                payload_after TEXT,
                ip_address TEXT,
                user_agent TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE condominium_clearances (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT UNIQUE NOT NULL,
                property_id TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                clearance_number TEXT DEFAULT NULL,
                error_message TEXT DEFAULT NULL,
                request_payload TEXT DEFAULT NULL,
                attempts INTEGER DEFAULT 0,
                last_attempt_at TEXT DEFAULT NULL,
                synced_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
        ");
    }

    private function seedFixtures(): void
    {
        [$cancelledCheckIn, $cancelledCheckOut] = RelativeStayDates::future(40, 4);

        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_status, registry_completed
            ) VALUES (
                'ovf_conf_100', '1606', 'Maria Gomez', 'maria@example.com', '+573001234567',
                '{$this->activeCheckIn}', '{$this->activeCheckOut}', 1600000.0, 'confirmed', 'approved', 0
            );

            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_status, registry_completed
            ) VALUES (
                'ovf_canc_200', '1606', 'Cancelled Guest', 'canc@example.com', '+573009998877',
                '{$cancelledCheckIn}', '{$cancelledCheckOut}', 1200000.0, 'cancelled', 'refunded', 0
            );

            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_status, registry_completed
            ) VALUES (
                'ovf_concluded_300', '1606', 'Concluded Guest', 'concluded@example.com', '+573009998877',
                '{$this->concludedCheckIn}', '{$this->concludedCheckOut}', 1200000.0, 'confirmed', 'approved', 0
            );
        ");
    }

    /**
     * @return array{captcha_challenge: string, captcha_signature: string, captcha_response: string}
     */
    private function createValidCaptcha(string $secret = self::TEST_CAPTCHA_SECRET): array
    {
        $generated = CaptchaChallengeService::generate($secret);
        [$a, $b] = array_map('intval', explode('+', $generated['challenge']));

        return [
            'captcha_challenge' => $generated['challenge'],
            'captcha_signature' => $generated['signature'],
            'captcha_response' => (string) ($a + $b),
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function createValidRegistryData(array $overrides = []): array
    {
        $captcha = $this->createValidCaptcha();

        return array_merge([
            'reservation_code' => 'ovf_conf_100',
            'property' => '1606',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
            'guest_count' => 2,
            'guest_email_1' => 'maria.gomez@example.com',
            'guest_name_1' => 'Maria Gomez',
            'guest_age_1' => 34,
            'guest_doc_type_1' => 'Passport',
            'guest_doc_num_1' => 'US12345678',
            'guest_name_2' => 'Carlos Gomez',
            'guest_age_2' => 36,
            'guest_doc_type_2' => 'Passport',
            'guest_doc_num_2' => 'US87654321',
            'car_plates' => 'ABC-123',
            'car_model' => 'Mazda CX-5',
            'privacy_consent' => '1',
            'privacy_policy_version' => '2026-10',
            'lang' => 'en',
        ], $captcha, $overrides);
    }

    public function testRegistryEndpointRejectsNonPostMethodWith405(): void
    {
        $res = $this->callRegistryEndpoint([], 'GET');

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(405, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Method Not Allowed', $res['json']['error']);
    }

    public function testRegistryEndpointEnforcesRefererCheckForDirectBrowserAccess(): void
    {
        $res = $this->callRegistryEndpoint(
            $this->createValidRegistryData(),
            'POST',
            [
                'HTTP_REFERER' => '',
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
            ]
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Direct access to this processing script is not permitted.', $res['json']['error']);
    }

    public function testRegistryEndpointRejectsUnauthorizedRefererHost(): void
    {
        $res = $this->callRegistryEndpoint(
            $this->createValidRegistryData(),
            'POST',
            [
                'HTTP_REFERER' => 'https://malicious-phishing.com/attack',
            ]
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Unauthorized access origin.', $res['json']['error']);
    }

    public function testRegistryEndpointCatchesHoneypotSubmission(): void
    {
        $resWithHp = $this->callRegistryEndpoint($this->createValidRegistryData([
            'website_hp' => 'http://spam-bot.xyz',
        ]));

        $this->assertSame(0, $resWithHp['exitCode'], $resWithHp['stderr']);
        $this->assertSame(200, $resWithHp['statusCode']);
        $this->assertIsArray($resWithHp['json']);
        $this->assertTrue($resWithHp['json']['success']);
        $this->assertSame('Guest registration completed successfully.', $resWithHp['json']['message']);

        // Database must remain unaffected
        $regCount = (int) $this->assertQueryColumn($this->pdo, 'SELECT COUNT(*) FROM guest_registries');
        $this->assertSame(0, $regCount);

        $resWithUrl = $this->callRegistryEndpoint($this->createValidRegistryData([
            'website_url' => 'http://spam-bot.xyz',
        ]));

        $this->assertSame(0, $resWithUrl['exitCode'], $resWithUrl['stderr']);
        $this->assertSame(200, $resWithUrl['statusCode']);
        $this->assertIsArray($resWithUrl['json']);
        $this->assertTrue($resWithUrl['json']['success']);
        $this->assertSame('Guest registration completed successfully.', $resWithUrl['json']['message']);

        $regCountAfter = (int) $this->assertQueryColumn($this->pdo, 'SELECT COUNT(*) FROM guest_registries');
        $this->assertSame(0, $regCountAfter);
    }

    public function testRegistryEndpointRejectsInvalidCaptchaChallenge(): void
    {
        // 1. Wrong response calculation
        $wrongResponseData = $this->createValidRegistryData([
            'captcha_response' => '99',
        ]);
        $resWrong = $this->callRegistryEndpoint($wrongResponseData);

        $this->assertSame(0, $resWrong['exitCode'], $resWrong['stderr']);
        $this->assertSame(400, $resWrong['statusCode']);
        $this->assertIsArray($resWrong['json']);
        $this->assertFalse($resWrong['json']['success']);
        $this->assertNotEmpty($resWrong['json']['error']);

        // 2. Tampered signature
        $badSignData = $this->createValidRegistryData([
            'captcha_challenge' => '4 + 5',
            'captcha_signature' => 'forged_invalid_signature',
            'captcha_response' => '9',
        ]);
        $resSign = $this->callRegistryEndpoint($badSignData);

        $this->assertSame(0, $resSign['exitCode'], $resSign['stderr']);
        $this->assertSame(400, $resSign['statusCode']);
        $this->assertIsArray($resSign['json']);
        $this->assertFalse($resSign['json']['success']);
        $this->assertNotEmpty($resSign['json']['error']);

        // Ensure database was not altered
        $regCount = (int) $this->assertQueryColumn($this->pdo, 'SELECT COUNT(*) FROM guest_registries');
        $this->assertSame(0, $regCount);
    }

    public function testValidSubmissionSucceedsEndToEnd(): void
    {
        $payload = $this->createValidRegistryData();

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertSame('Guest registration completed successfully.', $res['json']['message']);

        // Validate Door PIN format per ADR 0001 & ADR 0012 (cryptographically random 0XXXXXX#)
        $doorCode = $res['json']['door_code'] ?? null;
        $this->assertIsString($doorCode);
        $this->assertStringEndsWith('#', $doorCode);
        $this->assertMatchesRegularExpression('/^0[1-9]\d{5}#$/', $doorCode);

        // Guide URL
        $guideUrl = $res['json']['guide_url'] ?? null;
        $this->assertIsString($guideUrl);
        $this->assertStringContainsString('ovf_conf_100', $guideUrl);
        $this->assertStringContainsString('https://www.oceanviewflats.com/guide/?code=ovf_conf_100', $guideUrl);
        $this->assertStringNotContainsString('/index.html', $guideUrl);
        $this->assertStringNotContainsString('https://oceanviewflats.com/', $guideUrl);
        $this->assertStringNotContainsString('lang=', $guideUrl);

        // Reservation code
        $this->assertSame('ovf_conf_100', $res['json']['reservation_code'] ?? null);

        // Verify Database updates on reservations table
        $stmt = $this->pdo->prepare('SELECT * FROM reservations WHERE reservation_uid = :uid');
        $stmt->execute([':uid' => 'ovf_conf_100']);
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame(1, (int) $row['registry_completed']);
        $this->assertSame($doorCode, $row['door_code']);
        $this->assertNotNull($row['registry_completed_at']);

        // Verify guest_registries table entry (encrypted at rest per ADR 0012)
        $stmtReg = $this->pdo->prepare('SELECT * FROM guest_registries WHERE reservation_uid = :uid');
        $stmtReg->execute([':uid' => 'ovf_conf_100']);
        $reg = $stmtReg->fetch();
        $this->assertIsArray($reg);
        $this->assertSame('1606', $reg['property_id']);
        $this->assertSame($this->activeCheckIn, $reg['check_in']);
        $this->assertSame($this->activeCheckOut, $reg['check_out']);
        $this->assertSame(2, (int) $reg['guest_count']);
        $this->assertSame('ABC-123', $reg['car_plates']);
        $this->assertSame('Mazda CX-5', $reg['car_model']);
        $this->assertSame('127.0.0.1', $reg['ip_address']);
        $this->assertSame('2026-10', $reg['privacy_policy_version']);
        $this->assertNotEmpty($reg['privacy_consent_at']);
        $this->assertSame('127.0.0.1', $reg['privacy_consent_ip']);
        $this->assertSame(0, (int) $reg['minor_guardian_consent']);

        $this->assertTrue(\OceanViewFlats\Domain\Security\PayloadEncryptor::isEncryptedEnvelope((string) $reg['guests_payload']));
        $occupantsPayload = \OceanViewFlats\Domain\Security\PayloadEncryptor::decrypt((string) $reg['guests_payload']);
        $this->assertCount(2, $occupantsPayload);
        $this->assertSame('Maria Gomez', $occupantsPayload[0]['name']);
        $this->assertSame('US12345678', $occupantsPayload[0]['doc_num']);

        // Verify admin_audit_logs entry
        $stmtAudit = $this->pdo->prepare("SELECT * FROM admin_audit_logs WHERE action = 'guest_registry_submitted'");
        $stmtAudit->execute();
        $audit = $stmtAudit->fetch();
        $this->assertIsArray($audit);
        $this->assertSame('reservation', $audit['entity_type']);
        $this->assertSame('ovf_conf_100', $audit['entity_id']);
    }

    public function testValidSubmissionWithStructuredOccupantsPayloadSucceeds(): void
    {
        $captcha = $this->createValidCaptcha();
        $payload = array_merge([
            'reservation_code' => 'ovf_conf_100',
            'property_id' => '1606',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
            'primary_guest_email' => 'maria.gomez@example.com',
            'occupants' => [
                [
                    'index' => 1,
                    'name' => 'Maria Gomez',
                    'age' => 34,
                    'doc_type' => 'Passport',
                    'doc_num' => 'US12345678',
                ],
            ],
            'privacy_consent' => '1',
            'privacy_policy_version' => '2026-10',
            'lang' => 'es',
        ], $captcha);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $guideUrl = (string) $res['json']['guide_url'];
        $this->assertStringContainsString('/guide/es.html?code=ovf_conf_100', $guideUrl);
        $this->assertStringNotContainsString('lang=', $guideUrl);
    }

    public function testSubmitRegistryRejectsEmptyCodeWithoutDateFallback(): void
    {
        $payload = $this->createValidRegistryData([
            'reservation_code' => '',
            'property' => '1606',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertArrayNotHasKey('door_code', $res['json']);
    }

    public function testInvalidSubmissionRejectsZeroOccupantsWith400(): void
    {
        $payload = $this->createValidRegistryData([
            'occupants' => [],
            'guest_count' => 0,
        ]);
        // Remove flat keys
        unset(
            $payload['guest_name_1'], $payload['guest_age_1'], $payload['guest_doc_type_1'], $payload['guest_doc_num_1'],
            $payload['guest_name_2'], $payload['guest_age_2'], $payload['guest_doc_type_2'], $payload['guest_doc_num_2']
        );

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertNotEmpty($res['json']['errors']);
        $this->assertContains('A reservation must register between 1 and 6 guests.', $res['json']['errors']);
    }

    public function testInvalidSubmissionRejectsAgeOver120With400(): void
    {
        $payload = $this->createValidRegistryData([
            'guest_age_1' => 135,
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('age', strtolower((string) $res['json']['error']));
    }

    public function testInvalidSubmissionRejectsReversedDatesWith400(): void
    {
        $payload = $this->createValidRegistryData([
            'check_in' => $this->activeCheckOut,
            'check_out' => $this->activeCheckIn,
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertNotEmpty($res['json']['errors']);
    }

    public function testInvalidSubmissionRejectsMalformedDateFormatWith400(): void
    {
        $payload = $this->createValidRegistryData([
            'check_in' => 'not-a-valid-date',
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertNotEmpty($res['json']['errors']);
    }

    public function testInvalidOccupantDocumentRejectionReturns400(): void
    {
        $payload = $this->createValidRegistryData([
            'occupants' => [
                [
                    'index' => 1,
                    'name' => 'Maria Gomez',
                    'age' => 30,
                    'doc_type' => 'AlienID',
                    'doc_num' => '12345',
                ],
            ],
        ]);
        unset(
            $payload['guest_name_1'], $payload['guest_age_1'], $payload['guest_doc_type_1'], $payload['guest_doc_num_1'],
            $payload['guest_name_2'], $payload['guest_age_2'], $payload['guest_doc_type_2'], $payload['guest_doc_num_2']
        );

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('Invalid document type', (string) $res['json']['error']);
    }

    public function testUnmatchedReservationReturns400Error(): void
    {
        [$unmatchedCheckIn, $unmatchedCheckOut] = RelativeStayDates::future(70, 4);
        $payload = $this->createValidRegistryData([
            'reservation_code' => 'ovf_nonexistent_999',
            'property' => '1707',
            'check_in' => $unmatchedCheckIn,
            'check_out' => $unmatchedCheckOut,
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('matches the provided booking details', (string) $res['json']['error']);

        $regCount = (int) $this->assertQueryColumn($this->pdo, 'SELECT COUNT(*) FROM guest_registries');
        $this->assertSame(0, $regCount);
    }

    public function testCancelledReservationRejectionReturns400(): void
    {
        $payload = $this->createValidRegistryData([
            'reservation_code' => 'ovf_canc_200',
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('cancelled', strtolower((string) $res['json']['error']));
    }

    public function testConcludedReservationRejectionReturns400(): void
    {
        $payload = $this->createValidRegistryData([
            'reservation_code' => 'ovf_concluded_300',
            'check_in' => $this->concludedCheckIn,
            'check_out' => $this->concludedCheckOut,
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('concluded', strtolower((string) $res['json']['error']));
    }

    public function testRegistryEndpointRejectsMissingPrimaryGuestEmailWith400(): void
    {
        $payload = $this->createValidRegistryData();
        unset($payload['guest_email_1']);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Please provide a valid email address for the primary guest.', $res['json']['error']);
        $this->assertContains('Please provide a valid email address for the primary guest.', $res['json']['errors']);
    }

    public function testRegistryEndpointRejectsInvalidPrimaryGuestEmailWith400(): void
    {
        $payload = $this->createValidRegistryData([
            'guest_email_1' => 'not-an-email-address',
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Please provide a valid email address for the primary guest.', $res['json']['error']);
    }

    public function testRegistryEndpointRejectsEmailLongerThan100CharsWith400(): void
    {
        $payload = $this->createValidRegistryData([
            'guest_email_1' => str_repeat('a', 95) . '@example.com',
        ]);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Please provide a valid email address for the primary guest.', $res['json']['error']);
    }

    public function testRegistryEndpointAcceptsFallbackEmailFields(): void
    {
        $payload = $this->createValidRegistryData();
        unset($payload['guest_email_1']);
        $payload['guest_email'] = 'fallback.guest@example.com';

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
    }

    public function testSelectiveEmailEnrichmentForAirbnbVsWebReservations(): void
    {
        [$abnbCheckIn, $abnbCheckOut] = RelativeStayDates::future(37, 3);
        // 1. Airbnb reservation: initial relay email should be enriched
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, source, payment_status, registry_completed
            ) VALUES (
                'res-abnb-endpoint-test', '1606', 'Airbnb Guest', 'relay-encrypted@guest.airbnb.com', '+12025550199',
                '{$abnbCheckIn}', '{$abnbCheckOut}', 0.0, 'confirmed', 'airbnb', 'approved', 0
            );
        ");

        $abnbPayload = $this->createValidRegistryData([
            'reservation_code' => 'res-abnb-endpoint-test',
            'check_in' => $abnbCheckIn,
            'check_out' => $abnbCheckOut,
            'guest_email_1' => 'verified.traveler@example.com',
            'guest_name_1' => 'Verified Traveler',
        ]);
        $resAbnb = $this->callRegistryEndpoint($abnbPayload);
        $this->assertSame(0, $resAbnb['exitCode'], $resAbnb['stderr']);
        $this->assertSame(200, $resAbnb['statusCode']);
        $this->assertTrue($resAbnb['json']['success'] ?? false);

        $abnbEmail = $this->assertQueryColumn($this->pdo, "SELECT guest_email FROM reservations WHERE reservation_uid = 'res-abnb-endpoint-test'");
        $this->assertSame('verified.traveler@example.com', $abnbEmail);

        // 2. Direct web reservation with valid customer email: preserved, not overwritten
        $webPayload = $this->createValidRegistryData([
            'reservation_code' => 'ovf_conf_100',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
            'guest_email_1' => 'companion.traveler@example.com',
            'guest_name_1' => 'Companion Traveler',
        ]);
        $resWeb = $this->callRegistryEndpoint($webPayload);
        $this->assertSame(0, $resWeb['exitCode'], $resWeb['stderr']);
        $this->assertSame(200, $resWeb['statusCode']);
        $this->assertTrue($resWeb['json']['success'] ?? false);

        $webEmail = $this->assertQueryColumn($this->pdo, "SELECT guest_email FROM reservations WHERE reservation_uid = 'ovf_conf_100'");
        $this->assertSame('maria@example.com', $webEmail);

        [$placeholderCheckIn, $placeholderCheckOut] = RelativeStayDates::future(41, 4);
        // 3. Direct web reservation with placeholder email: enriched
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, source, payment_status, registry_completed
            ) VALUES (
                'ovf_web_placeholder_test', '1606', 'Web Placeholder', 'guest@oceanviewflats.com', '+12025550199',
                '{$placeholderCheckIn}', '{$placeholderCheckOut}', 500000.0, 'confirmed', 'web', 'approved', 0
            );
        ");
        $placeholderPayload = $this->createValidRegistryData([
            'reservation_code' => 'ovf_web_placeholder_test',
            'check_in' => $placeholderCheckIn,
            'check_out' => $placeholderCheckOut,
            'guest_email_1' => 'actual.guest@example.com',
            'guest_name_1' => 'Actual Guest',
        ]);
        $resPlaceholder = $this->callRegistryEndpoint($placeholderPayload);
        $this->assertSame(0, $resPlaceholder['exitCode'], $resPlaceholder['stderr']);
        $this->assertSame(200, $resPlaceholder['statusCode']);
        $this->assertTrue($resPlaceholder['json']['success'] ?? false);

        $placeholderEmail = $this->assertQueryColumn($this->pdo, "SELECT guest_email FROM reservations WHERE reservation_uid = 'ovf_web_placeholder_test'");
        $this->assertSame('actual.guest@example.com', $placeholderEmail);
    }

    public function testValidSubmissionDispatchesAccessCredentialsEmailToPrimaryGuest(): void
    {
        $logFile = sys_get_temp_dir() . '/test_access_dispatch_emails_' . uniqid('', true) . '.json';
        if (file_exists($logFile)) {
            @unlink($logFile);
        }

        $payload = $this->createValidRegistryData();
        $escapedLogFile = addslashes($logFile);
        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);

        $prependCode = <<<PHP
            require_once {$autoloadPath};
            \$emailSender = new class implements \OceanViewFlats\Domain\Fulfillment\EmailSenderInterface {
                public function send(string \$to, string \$subject, string \$htmlBody, array \$headers = []): bool {
                    \$log = '{$escapedLogFile}';
                    \$messages = file_exists(\$log) ? json_decode((string) file_get_contents(\$log), true) : [];
                    \$messages[] = [
                        'to' => \$to,
                        'subject' => \$subject,
                        'htmlBody' => \$htmlBody,
                    ];
                    file_put_contents(\$log, json_encode(\$messages));
                    return true;
                }
            };
            \$GLOBALS['TEST_LIFECYCLE_SERVICE'] = \OceanViewFlats\Domain\Fulfillment\GuestLifecycleFulfillmentService::createDefault(
                \$GLOBALS['TEST_PDO'],
                [
                    'email_sender' => \$emailSender,
                    'clearance_sync' => null,
                ]
            );
PHP;

        $res = $this->callRegistryEndpoint($payload, 'POST', [], $prependCode);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $doorCode = (string) ($res['json']['door_code'] ?? '');
        $this->assertMatchesRegularExpression('/^0[1-9]\d{5}#$/', $doorCode);

        $this->assertFileExists($logFile);
        $sentMessages = json_decode((string) file_get_contents($logFile), true);
        @unlink($logFile);

        $this->assertIsArray($sentMessages);
        $this->assertCount(2, $sentMessages);

        // Host Notification
        $this->assertSame('rentals@oceanviewflats.com', $sentMessages[0]['to']);
        $this->assertStringContainsString('OceanViewFlats Guest Registry Report', $sentMessages[0]['subject']);

        // Access Dispatch Email to Primary Guest
        $guestEmail = $sentMessages[1];
        $this->assertSame('maria.gomez@example.com', $guestEmail['to']);
        $this->assertStringContainsString('Access Credentials & Arrival Guide', $guestEmail['subject']);
        $this->assertStringContainsString($doorCode, $guestEmail['htmlBody']);
        $this->assertStringContainsString('Maria Gomez', $guestEmail['htmlBody']);
        $this->assertStringContainsString('https://www.oceanviewflats.com/guide/?code=ovf_conf_100', $guestEmail['htmlBody']);
        $this->assertStringNotContainsString('/index.html', $guestEmail['htmlBody']);
        $this->assertStringNotContainsString('https://oceanviewflats.com/', $guestEmail['htmlBody']);
    }

    public function testValidSubmissionSucceedsEvenIfEmailSendingFails(): void
    {
        $payload = $this->createValidRegistryData();
        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);

        $prependCode = <<<PHP
            require_once {$autoloadPath};
            \$emailSender = new class implements \OceanViewFlats\Domain\Fulfillment\EmailSenderInterface {
                public function send(string \$to, string \$subject, string \$htmlBody, array \$headers = []): bool {
                    throw new \RuntimeException('Outbound mail server unavailable');
                }
            };
            \$GLOBALS['TEST_LIFECYCLE_SERVICE'] = \OceanViewFlats\Domain\Fulfillment\GuestLifecycleFulfillmentService::createDefault(
                \$GLOBALS['TEST_PDO'],
                [
                    'email_sender' => \$emailSender,
                    'clearance_sync' => null,
                ]
            );
PHP;

        $res = $this->callRegistryEndpoint($payload, 'POST', [], $prependCode);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $doorCode = (string) ($res['json']['door_code'] ?? '');
        $this->assertMatchesRegularExpression('/^0[1-9]\d{5}#$/', $doorCode);

        // Assert database was still updated
        $stmt = $this->pdo->prepare('SELECT * FROM reservations WHERE reservation_uid = :uid');
        $stmt->execute([':uid' => 'ovf_conf_100']);
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame(1, (int) $row['registry_completed']);
        $this->assertSame($doorCode, $row['door_code']);
    }

    public function testRegistryEndpointAcceptsStructuredGuestFields(): void
    {
        $captcha = $this->createValidCaptcha();
        $payload = array_merge([
            'reservation_code' => 'ovf_conf_100',
            'property' => '1606',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
            'guest_count' => 2,
            'guest_email_1' => 'lucia.mendez@example.com',
            'guest_first_name_1' => 'Lucia',
            'guest_last_name_1' => 'Mendez',
            'guest_phone_1' => '+57 312 456 7890',
            'guest_country_1' => 'COLOMBIA',
            'guest_age_1' => 32,
            'guest_doc_type_1' => 'Cédula de Ciudadanía',
            'guest_doc_num_1' => 'CC52889900',
            'guest_first_name_2' => 'Mateo',
            'guest_last_name_2' => 'Mendez',
            'guest_phone_2' => '+57 312 111 2233',
            'guest_country_2' => 'COLOMBIA',
            'guest_age_2' => 8,
            'guest_doc_type_2' => 'Tarjeta de Identidad',
            'guest_doc_num_2' => 'TI11223344',
            'car_plates' => 'COL-999',
            'car_model' => 'Renault Duster',
            'privacy_consent' => '1',
            'minor_guardian_consent' => '1',
            'privacy_policy_version' => '2026-10',
            'lang' => 'es',
        ], $captcha);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertArrayHasKey('door_code', $res['json']);

        // Check occupants in SQLite database (encrypted at rest per ADR 0012)
        $stmt = $this->pdo->prepare('SELECT guests_payload FROM guest_registries WHERE reservation_uid = :uid');
        $stmt->execute([':uid' => 'ovf_conf_100']);
        $jsonStr = $stmt->fetchColumn();
        $this->assertIsString($jsonStr);
        $this->assertTrue(\OceanViewFlats\Domain\Security\PayloadEncryptor::isEncryptedEnvelope($jsonStr));
        $occupants = \OceanViewFlats\Domain\Security\PayloadEncryptor::decrypt($jsonStr);
        $this->assertCount(2, $occupants);
        $this->assertSame('Lucia Mendez', $occupants[0]['name']);
        $this->assertSame('+57 312 456 7890', $occupants[0]['phone']);
        $this->assertSame('COLOMBIA', $occupants[0]['country']);
    }

    public function testRegistryEndpointRejectsStructuredGuestWhenPrimaryPhoneMissing(): void
    {
        $captcha = $this->createValidCaptcha();
        $payload = array_merge([
            'reservation_code' => 'ovf_conf_100',
            'property' => '1606',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
            'guest_count' => 1,
            'guest_email_1' => 'lucia.mendez@example.com',
            'guest_first_name_1' => 'Lucia',
            'guest_last_name_1' => 'Mendez',
            // Missing guest_phone_1!
            'guest_country_1' => 'COLOMBIA',
            'guest_age_1' => 32,
            'guest_doc_type_1' => 'Cédula de Ciudadanía',
            'guest_doc_num_1' => 'CC52889900',
            'lang' => 'en',
        ], $captcha);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Please provide a valid phone number for the primary guest.', $res['json']['error']);
    }

    public function testRegistryEndpointRejectsInvalidCompanionPhone(): void
    {
        $captcha = $this->createValidCaptcha();
        $payload = array_merge([
            'reservation_code' => 'ovf_conf_100',
            'property' => '1606',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
            'guest_count' => 2,
            'guest_email_1' => 'lucia.mendez@example.com',
            'guest_first_name_1' => 'Lucia',
            'guest_last_name_1' => 'Mendez',
            'guest_phone_1' => '+57 312 456 7890',
            'guest_country_1' => 'COLOMBIA',
            'guest_age_1' => 32,
            'guest_doc_type_1' => 'Passport',
            'guest_doc_num_1' => 'P12345',
            'guest_first_name_2' => 'Mateo',
            'guest_last_name_2' => 'Mendez',
            'guest_phone_2' => '12', // Invalid: too short (< 6 chars)
            'guest_country_2' => 'COLOMBIA',
            'guest_age_2' => 8,
            'guest_doc_type_2' => 'Tarjeta de Identidad',
            'guest_doc_num_2' => 'TI11223344',
            'lang' => 'en',
        ], $captcha);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Please enter a valid phone number for Guest 2 (6-30 characters).', $res['json']['error']);
    }

    public function testSuccessfulRegistrySubmissionCreatesCondominiumClearanceRecord(): void
    {
        $payload = $this->createValidRegistryData();

        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $prependCode = "
            require_once {$autoloadPath};
            class IntegrationTestClearanceTransport implements \\OceanViewFlats\\Domain\\Fulfillment\\HttpTransportInterface {
                public function post(string \$url, array|string \$data = [], array \$headers = [], array \$options = []): array {
                    if (strpos(\$url, 'reg_guest_owner_pre.php') !== false) {
                        return [
                            'statusCode' => 200,
                            'body' => json_encode(['status' => true, 'last_id' => 789]),
                            'headers' => [],
                            'cookies' => ['PHPSESSID' => 'test_sess_clearance'],
                            'error' => null,
                        ];
                    }
                    return [
                        'statusCode' => 200,
                        'body' => 'Registro exitoso',
                        'headers' => [],
                        'cookies' => [],
                        'error' => null,
                    ];
                }
            }
            \$GLOBALS['TEST_CLEARANCE_TRANSPORT'] = new IntegrationTestClearanceTransport();
        ";

        $res = $this->callRegistryEndpoint(
            $payload,
            'POST',
            [],
            $prependCode
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        // Assert clearance record was persisted in condominium_clearances table
        $stmt = $this->pdo->prepare('SELECT * FROM condominium_clearances WHERE reservation_uid = :uid');
        $stmt->execute([':uid' => 'ovf_conf_100']);
        $clearanceRow = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotEmpty($clearanceRow);
        $this->assertSame('ovf_conf_100', $clearanceRow['reservation_uid']);
        $this->assertSame('1606', $clearanceRow['property_id']);
        $this->assertSame('synced', $clearanceRow['status']);
        $this->assertSame('789', $clearanceRow['clearance_number']);
        $this->assertSame(1, (int) $clearanceRow['attempts']);
    }

    public function testOccupancyOverrideAllows8And12GuestsAndRejectsExceedingOrCompleted(): void
    {
        [$override8In, $override8Out] = RelativeStayDates::future(50, 4);
        [$override12In, $override12Out] = RelativeStayDates::future(55, 4);

        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_status, registry_completed, max_guests
            ) VALUES (
                'ovf_override_8', '1707', 'Group Host 8', 'group8@example.com', '+573001234567',
                '{$override8In}', '{$override8Out}', 2500000.0, 'confirmed', 'approved', 0, 8
            ), (
                'ovf_override_12', '1707', 'Group Host 12', 'group12@example.com', '+573001234567',
                '{$override12In}', '{$override12Out}', 3500000.0, 'confirmed', 'approved', 0, 12
            );
        ");

        // 1. Reject 7 guests on default max_guests = 6 reservation ('ovf_conf_100')
        $sevenData = $this->createValidCaptcha();
        $sevenData['reservation_code'] = 'ovf_conf_100';
        $sevenData['property'] = '1606';
        $sevenData['check_in'] = $this->activeCheckIn;
        $sevenData['check_out'] = $this->activeCheckOut;
        $sevenData['guest_count'] = 7;
        $sevenData['guest_email_1'] = 'maria@example.com';
        $sevenData['guest_phone_1'] = '+573001234567';
        $sevenData['privacy_consent'] = '1';
        for ($i = 1; $i <= 7; $i++) {
            $sevenData["guest_first_name_{$i}"] = "First{$i}";
            $sevenData["guest_last_name_{$i}"] = "Last{$i}";
            $sevenData["guest_age_{$i}"] = 25;
            $sevenData["guest_doc_type_{$i}"] = 'Passport';
            $sevenData["guest_doc_num_{$i}"] = "PA1000{$i}";
            $sevenData["guest_country_{$i}"] = 'COLOMBIA';
        }
        $res7On6 = $this->callRegistryEndpoint($sevenData);
        $this->assertSame(400, $res7On6['statusCode']);
        $this->assertIsArray($res7On6['json']);
        $this->assertFalse($res7On6['json']['success']);
        $this->assertContains('A reservation must register between 1 and 6 guests.', $res7On6['json']['errors']);

        // 2. Reject 9 guests on max_guests = 8 reservation ('ovf_override_8')
        $nineData = $this->createValidCaptcha();
        $nineData['reservation_code'] = 'ovf_override_8';
        $nineData['property'] = '1707';
        $nineData['check_in'] = $override8In;
        $nineData['check_out'] = $override8Out;
        $nineData['guest_count'] = 9;
        $nineData['guest_email_1'] = 'group8@example.com';
        $nineData['guest_phone_1'] = '+573001234567';
        $nineData['privacy_consent'] = '1';
        for ($i = 1; $i <= 9; $i++) {
            $nineData["guest_first_name_{$i}"] = "First{$i}";
            $nineData["guest_last_name_{$i}"] = "Last{$i}";
            $nineData["guest_age_{$i}"] = 25;
            $nineData["guest_doc_type_{$i}"] = 'Passport';
            $nineData["guest_doc_num_{$i}"] = "PA2000{$i}";
            $nineData["guest_country_{$i}"] = 'COLOMBIA';
        }
        $res9On8 = $this->callRegistryEndpoint($nineData);
        $this->assertSame(400, $res9On8['statusCode']);
        $this->assertIsArray($res9On8['json']);
        $this->assertFalse($res9On8['json']['success']);
        $this->assertContains('A reservation must register between 1 and 8 guests.', $res9On8['json']['errors']);

        // 3. Accept 12 guests on max_guests = 12 reservation ('ovf_override_12')
        $twelveData = $this->createValidCaptcha();
        $twelveData['reservation_code'] = 'ovf_override_12';
        $twelveData['property'] = '1707';
        $twelveData['check_in'] = $override12In;
        $twelveData['check_out'] = $override12Out;
        $twelveData['guest_count'] = 12;
        $twelveData['guest_email_1'] = 'group12@example.com';
        $twelveData['guest_phone_1'] = '+573001234567';
        $twelveData['privacy_consent'] = '1';
        for ($i = 1; $i <= 12; $i++) {
            $twelveData["guest_first_name_{$i}"] = "First{$i}";
            $twelveData["guest_last_name_{$i}"] = "Last{$i}";
            $twelveData["guest_age_{$i}"] = 20 + $i;
            $twelveData["guest_doc_type_{$i}"] = 'Passport';
            $twelveData["guest_doc_num_{$i}"] = sprintf('PA3000%02d', $i);
            $twelveData["guest_country_{$i}"] = 'COLOMBIA';
        }
        $res12On12 = $this->callRegistryEndpoint($twelveData);
        $this->assertSame(200, $res12On12['statusCode']);
        $this->assertIsArray($res12On12['json']);
        $this->assertTrue($res12On12['json']['success']);

        $stmtReg12 = $this->pdo->prepare('SELECT guest_count, guests_payload FROM guest_registries WHERE reservation_uid = :uid');
        $stmtReg12->execute([':uid' => 'ovf_override_12']);
        $regRow12 = $stmtReg12->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($regRow12);
        $this->assertSame(12, (int) $regRow12['guest_count']);
        $decoded12 = \OceanViewFlats\Domain\Security\PayloadEncryptor::decrypt((string) $regRow12['guests_payload']);
        $this->assertCount(12, $decoded12);

        // 4. Reject re-submission once registry_completed = 1 (using a fresh single-use CAPTCHA)
        $resubmit = $this->callRegistryEndpoint(array_merge($twelveData, $this->createValidCaptcha()));
        $this->assertSame(400, $resubmit['statusCode']);
        $this->assertIsArray($resubmit['json']);
        $this->assertFalse($resubmit['json']['success']);
        $this->assertContains('Guest registry has already been completed for this reservation.', $resubmit['json']['errors']);
    }

    public function testRegistryEndpointRejectsMissingOrFalsePrivacyConsentWith400(): void
    {
        // 1. Omitted privacy_consent
        $missingConsent = $this->createValidRegistryData();
        unset($missingConsent['privacy_consent']);

        $resMissing = $this->callRegistryEndpoint($missingConsent);
        $this->assertSame(400, $resMissing['statusCode']);
        $this->assertIsArray($resMissing['json']);
        $this->assertFalse($resMissing['json']['success']);
        $this->assertSame('Personal data processing authorization is required.', $resMissing['json']['error']);

        // 2. False privacy_consent in Spanish
        $falseConsentEs = $this->createValidRegistryData([
            'privacy_consent' => '0',
            'lang' => 'es',
        ]);
        $resEs = $this->callRegistryEndpoint($falseConsentEs);
        $this->assertSame(400, $resEs['statusCode']);
        $this->assertIsArray($resEs['json']);
        $this->assertFalse($resEs['json']['success']);
        $this->assertSame('Se requiere la autorización para el tratamiento de datos personales.', $resEs['json']['error']);
    }

    public function testRegistryEndpointEnforcesMinorGuardianAttestationAndPersistsProof(): void
    {
        // 1. Reject minor by age (< 18) when minor_guardian_consent is omitted
        $minorByAge = $this->createValidRegistryData([
            'guest_age_2' => 11,
            'guest_doc_type_2' => 'Passport',
        ]);
        $resAge = $this->callRegistryEndpoint($minorByAge);
        $this->assertSame(400, $resAge['statusCode']);
        $this->assertIsArray($resAge['json']);
        $this->assertFalse($resAge['json']['success']);
        $this->assertSame(
            'Parental authority or legal guardian attestation is required when registering minors under 18.',
            $resAge['json']['error']
        );

        // 2. Reject minor by document type (Tarjeta de Identidad / Registro Civil) even when age >= 18
        $minorByDoc = $this->createValidRegistryData([
            'guest_age_2' => 18,
            'guest_doc_type_2' => 'Registro Civil',
            'lang' => 'es',
        ]);
        $resDoc = $this->callRegistryEndpoint($minorByDoc);
        $this->assertSame(400, $resDoc['statusCode']);
        $this->assertIsArray($resDoc['json']);
        $this->assertFalse($resDoc['json']['success']);
        $this->assertSame(
            'Se requiere la declaración de patria potestad o representación legal cuando se registran menores de 18 años.',
            $resDoc['json']['error']
        );

        // 3. Accept minor when minor_guardian_consent = '1' and persist proof in guest_registries
        $validMinor = $this->createValidRegistryData([
            'guest_age_2' => 11,
            'guest_doc_type_2' => 'Tarjeta de Identidad',
            'privacy_consent' => '1',
            'minor_guardian_consent' => '1',
            'privacy_policy_version' => '2026-10',
        ]);
        $resOk = $this->callRegistryEndpoint($validMinor, 'POST', ['REMOTE_ADDR' => '190.85.10.22']);
        $this->assertSame(200, $resOk['statusCode']);
        $this->assertIsArray($resOk['json']);
        $this->assertTrue($resOk['json']['success']);

        $stmt = $this->pdo->prepare('SELECT * FROM guest_registries WHERE reservation_uid = :uid');
        $stmt->execute([':uid' => 'ovf_conf_100']);
        $reg = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($reg);
        $this->assertSame('2026-10', $reg['privacy_policy_version']);
        $this->assertNotEmpty($reg['privacy_consent_at']);
        $this->assertSame('190.85.10.22', $reg['privacy_consent_ip']);
        $this->assertSame(1, (int) $reg['minor_guardian_consent']);
    }

    public function testRegistryEndpointCatchesUnexpectedThrowableAndReturnsClean500Json(): void
    {
        $payload = $this->createValidRegistryData();
        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);

        $prependCode = <<<PHP
            require_once {$autoloadPath};
            \$GLOBALS['TEST_PDO'] = new class('sqlite::memory:') extends \\PDO {
                public function prepare(string \$query, array \$options = []): \\PDOStatement|false {
                    throw new \\RuntimeException('Simulated unexpected fatal storage failure');
                }
            };
PHP;

        $res = $this->callRegistryEndpoint($payload, 'POST', [], $prependCode);

        $this->assertSame(0, $res['exitCode'], 'Endpoint must catch Throwable and exit cleanly without fatal worker crash');
        $this->assertSame(500, $res['statusCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Internal server error processing guest registration.', $res['json']['error']);
    }

    public function testRegistryEndpointAcceptsApostropheEmailAndPreservesRawUtf8NamesWithoutEntityEncoding(): void
    {
        $payload = $this->createValidRegistryData([
            'guest_count' => 1,
            'guest_first_name_1' => 'José',
            'guest_last_name_1' => "O'Connor",
            'guest_name_1' => "José O'Connor",
            'guest_email_1' => "d'angelo@example.com",
            'guest_phone_1' => '+573001234567',
            'guest_country_1' => 'COLOMBIA',
            'guest_age_1' => '34',
            'guest_doc_type_1' => 'Cédula de Ciudadanía',
            'guest_doc_num_1' => '1082999888',
            'lang' => 'es',
        ]);
        unset($payload['guest_name_2'], $payload['guest_age_2'], $payload['guest_doc_type_2'], $payload['guest_doc_num_2']);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['statusCode'], $res['stdout']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        $stmt = $this->pdo->prepare('SELECT guests_payload FROM guest_registries WHERE reservation_uid = :uid');
        $stmt->execute([':uid' => 'ovf_conf_100']);
        $row = $stmt->fetch();
        $this->assertIsArray($row);

        $occupants = \OceanViewFlats\Domain\Security\PayloadEncryptor::decrypt((string) $row['guests_payload']);
        $this->assertCount(1, $occupants);
        $this->assertSame("José O'Connor", $occupants[0]['name']);
        $this->assertSame("O'Connor", $occupants[0]['last_name']);
        $this->assertSame("d'angelo@example.com", $occupants[0]['email']);
    }

    public function testRegistryEndpointReturnsLocalizedPerGuestValidationErrorsAcrossLocales(): void
    {
        // Spanish out-of-range age (birth year) on Guest 1
        $resEsAge = $this->callRegistryEndpoint($this->createValidRegistryData([
            'guest_age_1' => '1990',
            'lang' => 'es',
        ]));
        $this->assertSame(400, $resEsAge['statusCode']);
        $this->assertSame(
            'Por favor, ingrese una edad válida (0-120) para el Huésped 1.',
            $resEsAge['json']['error'] ?? null
        );

        // Spanish 1-character document number on Guest 1
        $resEsDoc = $this->callRegistryEndpoint($this->createValidRegistryData([
            'guest_doc_num_1' => '5',
            'lang' => 'es',
        ]));
        $this->assertSame(400, $resEsDoc['statusCode']);
        $this->assertSame(
            'Por favor, ingrese un número de documento válido para el Huésped 1.',
            $resEsDoc['json']['error'] ?? null
        );

        // French 1-character name on Guest 1
        $resFrName = $this->callRegistryEndpoint($this->createValidRegistryData([
            'guest_name_1' => 'A',
            'lang' => 'fr',
        ]));
        $this->assertSame(400, $resFrName['statusCode']);
        $this->assertSame(
            'Veuillez entrer un nom valide pour le client 1 (2-100 caractères).',
            $resFrName['json']['error'] ?? null
        );

        // Japanese decimal age on Guest 2
        $resJaAge = $this->callRegistryEndpoint($this->createValidRegistryData([
            'guest_age_2' => '35.5',
            'lang' => 'ja',
        ]));
        $this->assertSame(400, $resJaAge['statusCode']);
        $this->assertSame(
            'ゲスト 2 の有効な年齢を入力してください（0〜120）。',
            $resJaAge['json']['error'] ?? null
        );

        // English invalid document type on Guest 1
        $resEnDocType = $this->callRegistryEndpoint($this->createValidRegistryData([
            'guest_doc_type_1' => 'AlienID',
            'lang' => 'en',
        ]));
        $this->assertSame(400, $resEnDocType['statusCode']);
        $this->assertSame(
            'Invalid document type for Guest 1.',
            $resEnDocType['json']['error'] ?? null
        );

        // Italian invalid document type on Guest 2
        $resItDocType = $this->callRegistryEndpoint($this->createValidRegistryData([
            'guest_doc_type_2' => 'UnknownDoc',
            'lang' => 'it',
        ]));
        $this->assertSame(400, $resItDocType['statusCode']);
        $this->assertSame(
            "Tipo di documento non valido per l'Ospite 2.",
            $resItDocType['json']['error'] ?? null
        );

        // German invalid companion phone on Guest 2
        $resDePhone = $this->callRegistryEndpoint($this->createValidRegistryData([
            'guest_phone_2' => '123',
            'lang' => 'de',
        ]));
        $this->assertSame(400, $resDePhone['statusCode']);
        $this->assertSame(
            'Bitte geben Sie eine gültige Telefonnummer für Gast 2 ein (6-30 Zeichen).',
            $resDePhone['json']['error'] ?? null
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function nonScalarRegistryFieldProvider(): array
    {
        return [
            'array lang' => [['lang' => ['en']]],
            'array website_url' => [['website_url' => ['https://spam.example']]],
            'array website_hp' => [['website_hp' => ['spam']]],
            'array reservation_code' => [['reservation_code' => ['ovf_conf_100']]],
            'boolean reservation_code' => [['reservation_code' => true]],
            'array property' => [['property' => ['1606']]],
            'array check_in' => [['check_in' => ['2026-08-01']]],
            'array check_out' => [['check_out' => ['2026-08-05']]],
            'array car_plates' => [['car_plates' => ['ABC-123']]],
            'array car_model' => [['car_model' => ['Mazda CX-5']]],
            'array privacy_consent' => [['privacy_consent' => ['1']]],
            'array minor_guardian_consent' => [['minor_guardian_consent' => ['1']]],
            'array privacy_policy_version' => [['privacy_policy_version' => ['2026-10']]],
            'array captcha_challenge' => [['captcha_challenge' => ['3 + 4']]],
            'array captcha_signature' => [['captcha_signature' => ['sig']]],
            'array captcha_response' => [['captcha_response' => ['7']]],
            'array guest_count' => [['guest_count' => ['2']]],
            'array guest_email_1' => [['guest_email_1' => ['maria.gomez@example.com']]],
            'array guest_name_1' => [['guest_name_1' => ['Maria Gomez']]],
            'non-array guests' => [['guests' => 'not-an-array']],
            'guests entry with array scalar field' => [[
                'guests' => [
                    [
                        'name' => ['Maria Gomez'],
                        'age' => 34,
                        'doc_type' => 'Passport',
                        'doc_num' => 'US12345678',
                        'email' => 'maria.gomez@example.com',
                    ],
                ],
            ]],
        ];
    }

    /**
     * @dataProvider nonScalarRegistryFieldProvider
     * @param array<string, mixed> $overrides
     */
    public function testRegistryEndpointReturns400WithoutPhpErrorsOnNonScalarFields(array $overrides): void
    {
        $payload = $this->createValidRegistryData($overrides);

        $res = $this->callRegistryEndpoint($payload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertIsString($res['json']['error'] ?? null);
        $this->assertStringContainsString('Invalid parameter format', $res['json']['error']);
    }

    public function testRegistryEndpointReturns400WithoutPhpErrorsOnNonScalarFormPostFields(): void
    {
        $formPayload = $this->createValidRegistryData([
            'reservation_code' => ['ovf_conf_100'],
            'lang' => ['es'],
        ]);

        $res = $this->callRegistryEndpoint([], 'POST', [], '', $formPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['statusCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('Invalid parameter format', (string) ($res['json']['error'] ?? ''));
    }

    public function testRegistryEndpointRejectsNonScalarQueryLangEvenWhenBodyLangIsValidScalar(): void
    {
        $validPayload = $this->createValidRegistryData(['lang' => 'en']);

        // POST JSON with ?lang[]=es and valid body lang="en"
        $resJson = $this->callRegistryEndpoint($validPayload, 'POST', [], '', [], ['lang' => ['es']]);
        $this->assertSame(0, $resJson['exitCode'], $resJson['stderr']);
        $this->assertSame(400, $resJson['statusCode'], $resJson['stdout']);
        $this->assertSame('', trim($resJson['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($resJson['json']);
        $this->assertFalse($resJson['json']['success'] ?? true);
        $this->assertStringContainsString('Invalid parameter format', (string) ($resJson['json']['error'] ?? ''));

        // POST form with ?lang[]=es and valid body lang="en"
        $resForm = $this->callRegistryEndpoint([], 'POST', [], '', $validPayload, ['lang' => ['es']]);
        $this->assertSame(0, $resForm['exitCode'], $resForm['stderr']);
        $this->assertSame(400, $resForm['statusCode'], $resForm['stdout']);
        $this->assertSame('', trim($resForm['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($resForm['json']);
        $this->assertFalse($resForm['json']['success'] ?? true);
        $this->assertStringContainsString('Invalid parameter format', (string) ($resForm['json']['error'] ?? ''));
    }

    public function testValidMultiGuestSubmissionWithStructuredGuestsArrayAndMinorConsentSucceeds(): void
    {
        $basePayload = [
            'reservation_code' => 'ovf_conf_100',
            'property' => '1606',
            'check_in' => $this->activeCheckIn,
            'check_out' => $this->activeCheckOut,
            'guests' => [
                [
                    'name' => 'Maria Gomez',
                    'age' => 34,
                    'doc_type' => 'Passport',
                    'doc_num' => 'US12345678',
                    'email' => 'maria.gomez@example.com',
                    'phone' => '+573001234567',
                ],
                [
                    'name' => 'Sofia Gomez',
                    'age' => 10,
                    'doc_type' => 'Tarjeta de Identidad',
                    'doc_num' => 'TI99887766',
                ],
            ],
            'car_plates' => 'XYZ-987',
            'car_model' => 'Toyota Corolla',
            'privacy_policy_version' => '2026-10',
            'lang' => 'en',
        ];

        // 1. Missing Personal Data Authorization fails with 400 and zero PHP errors
        $missingPrivacy = array_merge($basePayload, $this->createValidCaptcha());
        $resNoPrivacy = $this->callRegistryEndpoint($missingPrivacy);
        $this->assertSame(0, $resNoPrivacy['exitCode'], $resNoPrivacy['stderr']);
        $this->assertSame(400, $resNoPrivacy['statusCode'], $resNoPrivacy['stdout']);
        $this->assertSame('', trim($resNoPrivacy['stderr']));
        $this->assertFalse($resNoPrivacy['json']['success'] ?? true);
        $this->assertSame('Personal data processing authorization is required.', $resNoPrivacy['json']['error'] ?? null);

        // 2. Missing Minor Guardian Attestation fails with 400 and zero PHP errors
        $missingMinorConsent = array_merge($basePayload, $this->createValidCaptcha(), [
            'privacy_consent' => '1',
        ]);
        $resNoMinor = $this->callRegistryEndpoint($missingMinorConsent);
        $this->assertSame(0, $resNoMinor['exitCode'], $resNoMinor['stderr']);
        $this->assertSame(400, $resNoMinor['statusCode'], $resNoMinor['stdout']);
        $this->assertSame('', trim($resNoMinor['stderr']));
        $this->assertFalse($resNoMinor['json']['success'] ?? true);
        $this->assertSame(
            'Parental authority or legal guardian attestation is required when registering minors under 18.',
            $resNoMinor['json']['error'] ?? null
        );

        // 3. Complete multi-Guest `guests` array with both consents succeeds cleanly
        $validPayload = array_merge($basePayload, $this->createValidCaptcha(), [
            'privacy_consent' => '1',
            'minor_guardian_consent' => '1',
        ]);
        $resOk = $this->callRegistryEndpoint($validPayload);
        $this->assertSame(0, $resOk['exitCode'], $resOk['stderr']);
        $this->assertSame(200, $resOk['statusCode'], $resOk['stdout']);
        $this->assertStringNotContainsString('Warning:', $resOk['stderr']);
        $this->assertStringNotContainsString('Fatal error:', $resOk['stderr']);
        $this->assertStringNotContainsString('TypeError', $resOk['stderr']);
        $this->assertStringNotContainsString('Array to string conversion', $resOk['stderr']);
        $this->assertIsArray($resOk['json']);
        $this->assertTrue($resOk['json']['success']);
        $this->assertMatchesRegularExpression('/^0[1-9]\d{5}#$/', (string) ($resOk['json']['door_code'] ?? ''));

        $stmt = $this->pdo->prepare('SELECT guest_count, guests_payload, minor_guardian_consent FROM guest_registries WHERE reservation_uid = :uid');
        $stmt->execute([':uid' => 'ovf_conf_100']);
        $reg = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($reg);
        $this->assertSame(2, (int) $reg['guest_count']);
        $this->assertSame(1, (int) $reg['minor_guardian_consent']);
        $occupants = \OceanViewFlats\Domain\Security\PayloadEncryptor::decrypt((string) $reg['guests_payload']);
        $this->assertCount(2, $occupants);
        $this->assertSame('Maria Gomez', $occupants[0]['name']);
        $this->assertSame('Sofia Gomez', $occupants[1]['name']);
    }

    /**
     * Executes public/api/registry-processor.php via a sub-process to test HTTP guards in complete isolation.
     *
     * @param array<string, mixed> $bodyData
     * @param string $method
     * @param array<string, string> $serverVars
     * @param string $prependCode
     * @param array<string, mixed> $postData
     * @param array<string, mixed> $queryParams
     * @return array{exitCode: int, stdout: string, stderr: string, statusCode: int, json: ?array<string, mixed>}
     */
    private function callRegistryEndpoint(
        array $bodyData = [],
        string $method = 'POST',
        array $serverVars = [],
        string $prependCode = '',
        array $postData = [],
        array $queryParams = []
    ): array {
        $rateLimitFile = sys_get_temp_dir() . '/ovf_registry_rate_limits.json';
        if (file_exists($rateLimitFile)) {
            @unlink($rateLimitFile);
        }

        $statusFile = tempnam(sys_get_temp_dir(), 'ovf_registry_status_');
        if ($statusFile === false) {
            $this->fail('Failed to allocate temporary status file for registry-processor endpoint test.');
        }

        $defaultServer = [
            'REQUEST_METHOD' => $method,
            'HTTP_HOST' => 'oceanviewflats.com',
            'HTTP_REFERER' => 'https://oceanviewflats.com/registry',
            'REMOTE_ADDR' => '127.0.0.1',
        ];
        $mergedServer = array_merge($defaultServer, $serverVars);

        $jsonInput = $bodyData !== [] ? json_encode($bodyData) : '';

        $dbInit = sprintf(
            '$GLOBALS["TEST_PDO"] = new PDO("sqlite:%s"); $GLOBALS["TEST_PDO"]->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $GLOBALS["TEST_PDO"]->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);',
            $this->dbPath
        );

        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $defaultClearanceTransport = sprintf(
            '$_ENV["APP_ENV"] = "testing"; $_ENV["RECIPIENT_EMAIL"] = "rentals@oceanviewflats.com"; $_ENV["CAPTCHA_SECRET"] = %s; $_SERVER["CAPTCHA_SECRET"] = %s; $_ENV["CAPTCHA_NONCE_STORE_PATH"] = %s; $_ENV["APP_ENCRYPTION_KEY"] = "test-registry-encryption-key-32b"; $_ENV["HUESPED_MANAGER_1606_CHECK"] = "test-check-1606"; $_ENV["HUESPED_MANAGER_1707_CHECK"] = "test-check-1707"; $_ENV["PROPERTY_1606_DOOR_CODE"] = "0111606#"; $_ENV["PROPERTY_1606_WIFI_PASSWORD"] = "TestWifi1606!"; $_ENV["PROPERTY_1707_DOOR_CODE"] = "0111707#"; $_ENV["PROPERTY_1707_WIFI_PASSWORD"] = "TestWifi1707!"; require_once %s; $GLOBALS["TEST_CLEARANCE_TRANSPORT"] = new class implements \OceanViewFlats\Domain\Fulfillment\HttpTransportInterface { public function post(string $url, array|string $data = [], array $headers = [], array $options = []): array { if (strpos($url, "reg_guest_owner_pre.php") !== false) { return ["statusCode" => 200, "body" => json_encode(["status" => true, "last_id" => 100]), "headers" => [], "cookies" => ["PHPSESSID" => "test_default_sess"], "error" => null]; } return ["statusCode" => 200, "body" => "Registro exitoso", "headers" => [], "cookies" => [], "error" => null]; } };',
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export($this->nonceStorePath, true),
            $autoloadPath
        );

        $fullPrepend = sprintf(
            'register_shutdown_function(function() { file_put_contents(%s, (string) (http_response_code() ?: 200)); }); %s; %s; %s',
            var_export($statusFile, true),
            $dbInit,
            $defaultClearanceTransport,
            $prependCode
        );

        $phpCode = sprintf(
            '%s; foreach (%s as $k => $v) { $_SERVER[$k] = $v; }; $_GET = %s; $_POST = %s; require %s;',
            $fullPrepend,
            var_export($mergedServer, true),
            var_export($queryParams, true),
            var_export($postData, true),
            var_export(dirname(__DIR__, 3) . '/public/api/registry-processor.php', true)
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
            $this->fail('Failed to spawn php process for registry-processor endpoint test.');
        }

        if ($jsonInput !== false && $jsonInput !== '') {
            fwrite($pipes[0], $jsonInput);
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
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'statusCode' => $statusCode,
            'json' => json_decode((string) $stdout, true),
        ];
    }
}
