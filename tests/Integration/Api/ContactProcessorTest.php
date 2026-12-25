<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Security\CaptchaChallengeService;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;

final class ContactProcessorTest extends TestCase
{
    private const TEST_CAPTCHA_SECRET = 'test-contact-captcha-secret-2026';

    private string $nonceStorePath;

    /** @var list<string> */
    private array $tempDbPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(sys_get_temp_dir() . '/ovf_api_abuse_strikes.json');
        $this->nonceStorePath = sys_get_temp_dir() . '/ovf_test_contact_nonces_' . bin2hex(random_bytes(6)) . '/store.json';
        $this->tempDbPaths = [];
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['ovf_rate_limits.json', 'ovf_booking_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $path = sys_get_temp_dir() . '/' . $file;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        if (file_exists($this->nonceStorePath)) {
            @unlink($this->nonceStorePath);
        }
        $nonceDir = dirname($this->nonceStorePath);
        if (is_dir($nonceDir)) {
            @rmdir($nonceDir);
        }
        foreach ($this->tempDbPaths as $dbPath) {
            if (file_exists($dbPath)) {
                @unlink($dbPath);
            }
        }
    }

    public function testContactProcessorRejectsMissingPrivacyConsentWith400(): void
    {
        $res = $this->callContactProcessor([
            'name' => 'Ana Maria Lopez',
            'email' => 'ana@example.com',
            'phone_country_code' => '+57',
            'phone_number' => '3001234567',
            'message' => 'Hello, I would like to inquire about availability in November.',
            'lang' => 'en',
        ]);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['httpCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('personal data processing policy', strtolower((string) ($res['json']['error'] ?? '')));
        $this->assertNull($res['mail']);
    }

    public function testContactProcessorRejectsFalsePrivacyConsentInSpanishWith400(): void
    {
        $res = $this->callContactProcessor([
            'name' => 'Ana Maria Lopez',
            'email' => 'ana@example.com',
            'phone_country_code' => '+57',
            'phone_number' => '3001234567',
            'message' => 'Hola, quisiera consultar disponibilidad para el mes de noviembre.',
            'privacy_consent' => '0',
            'lang' => 'es',
        ]);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['httpCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('política de tratamiento de datos personales', mb_strtolower((string) ($res['json']['error'] ?? '')));
        $this->assertNull($res['mail']);
    }

    public function testContactProcessorAcceptsConsentedSubmissionAndAppendsConsentProofToEmail(): void
    {
        $res = $this->callContactProcessor([
            'name' => 'Ana Maria Lopez',
            'email' => 'ana@example.com',
            'phone_country_code' => '+57',
            'phone_number' => '3001234567',
            'check_in' => '2026-11-10',
            'check_out' => '2026-11-15',
            'message' => 'Hello, I would like to inquire about availability in November.',
            'privacy_consent' => '1',
            'privacy_policy_version' => '2026-10',
            'lang' => 'en',
        ], [
            'REMOTE_ADDR' => '181.55.102.44',
        ]);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertNotNull($res['mail']);
        $emailBody = (string) ($res['mail']['body'] ?? '');
        $this->assertStringContainsString('Privacy Policy Version: 2026-10', $emailBody);
        $this->assertStringContainsString('Privacy Consent At:', $emailBody);
        $this->assertStringContainsString('Privacy Consent IP:     181.55.102.44', $emailBody);
    }

    public function testContactProcessorRoutesToMaskedLogEmailSenderInNonProductionEnvironment(): void
    {
        $res = $this->callContactProcessorWithRealDispatcher(
            [
                'name' => 'Ana Maria Lopez',
                'email' => 'ana@example.com',
                'phone_country_code' => '+57',
                'phone_number' => '3001234567',
                'message' => 'Hello, I would like to inquire about availability in November.',
                'privacy_consent' => '1',
                'lang' => 'en',
            ],
            appEnv: 'local',
            recipientEmail: 'reservations@example.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertTrue($res['json']['success']);
        $this->assertNull($res['phpMail']);
        $this->assertStringContainsString('[Local Mock Email] To: r****@example.com, Subject:', $res['errorLog']);
        $this->assertStringNotContainsString('reservations@example.com', $res['errorLog']);
    }

    public function testContactProcessorRoutesToPhpMailSenderInProductionPreservingPlainTextAndReplyTo(): void
    {
        $res = $this->callContactProcessorWithRealDispatcher(
            [
                'name' => 'Ana Maria%0ALopez',
                'email' => 'ana@example.com',
                'phone_country_code' => '+57',
                'phone_number' => '3001234567',
                'message' => 'Hello, I would like to inquire about availability in November.',
                'privacy_consent' => '1',
                'lang' => 'en',
            ],
            appEnv: 'production',
            recipientEmail: 'reservations@example.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertTrue($res['json']['success']);
        $this->assertNotNull($res['phpMail'], 'Expected contact-processor.php to dispatch via PhpMailSender in production.');
        $this->assertSame('reservations@example.com', $res['phpMail']['to']);

        $headers = (string) ($res['phpMail']['headers'] ?? '');
        $this->assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $headers);
        $this->assertStringContainsString('From: no-reply@oceanviewflats.com', $headers);
        $this->assertStringContainsString('Reply-To: Ana MariaLopez <ana@example.com>', $headers);
        $this->assertStringNotContainsString('text/html', $headers);
        $this->assertStringNotContainsString('%0a', strtolower($headers));
    }

    public function testBookRequestEndpointRejectsMissingPrivacyConsentWith400(): void
    {
        $res = $this->callBookRequestEndpoint([
            'property_id' => '1707',
            'check_in' => '2026-11-10',
            'check_out' => '2026-11-14',
            'guest_name' => 'Carlos Rodriguez',
            'guest_email' => 'carlos@example.com',
            'guest_phone' => '+573001234567',
            'lang' => 'en',
        ]);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['httpCode']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertStringContainsString('personal data processing policy', strtolower((string) ($res['json']['error'] ?? '')));
    }

    public function testContactProcessorNonAjaxFallbackRedirectsToCanonicalContactTrailingSlash(): void
    {
        // 1. Valid non-AJAX submission without HTTP_REFERER falls back to /contact/?success=1
        $validPost = $this->withValidCaptcha([
            'name' => 'Ana Maria Lopez',
            'email' => 'ana@example.com',
            'phone_country_code' => '+57',
            'phone_number' => '3001234567',
            'message' => 'Hello, I would like to inquire about availability in November.',
            'privacy_consent' => '1',
            'lang' => 'en',
        ]);
        $validResponse = $this->postContactProcessorOverHttp($validPost);
        $this->assertSame(302, $validResponse['statusCode'], $validResponse['raw']);
        $this->assertSame('/contact/?success=1', $validResponse['headers']['location'] ?? null);
        $this->assertStringNotContainsString('index.html', $validResponse['headers']['location']);

        // 2. Honeypot non-AJAX submission redirects directly to /contact/?success=1
        $honeypotResponse = $this->postContactProcessorOverHttp([
            'website_url' => 'https://spam.example',
            'lang' => 'en',
        ]);
        $this->assertSame(302, $honeypotResponse['statusCode'], $honeypotResponse['raw']);
        $this->assertSame('/contact/?success=1', $honeypotResponse['headers']['location'] ?? null);
        $this->assertStringNotContainsString('index.html', $honeypotResponse['headers']['location']);
    }

    public function testContactProcessorFansOutToEligibleSubscribedAdminsWithUnmaskedBodyAndPiiFreeLedger(): void
    {
        [$dbPath, $pdo] = $this->createNotificationSqliteDatabase();
        $this->seedAdminUser($pdo, 1, 'super@oceanviewflats.com', 'Super Ops', 'superadmin', true);
        $this->seedAdminUser($pdo, 2, 'admin@oceanviewflats.com', 'Main Admin', 'admin', true);
        $this->seedAdminUser($pdo, 3, 'manager@oceanviewflats.com', 'Floor Manager', 'manager', true);

        $visitorName = 'Camila Restrepo';
        $visitorEmail = 'camila.restrepo@visitor.example';
        $visitorPhone = '3129876543';
        $visitorMessage = 'Hello! We are a family of 4 looking for beachfront dates in December.';

        $res = $this->callContactProcessorWithTestHooks(
            postData: [
                'name' => $visitorName,
                'email' => $visitorEmail,
                'phone_country_code' => '+57',
                'phone_number' => $visitorPhone,
                'check_in' => '2026-12-10',
                'check_out' => '2026-12-15',
                'message' => $visitorMessage,
                'privacy_consent' => '1',
                'privacy_policy_version' => '2026-10',
                'lang' => 'en',
            ],
            dbPath: $dbPath,
            recipientEmail: 'fallback@oceanviewflats.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        // 3 individual per-admin emails; RECIPIENT_EMAIL must NOT receive a duplicate copy
        $this->assertCount(3, $res['sentMessages']);
        $recipients = array_map(static fn (array $m): string => (string) $m['to'], $res['sentMessages']);
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            $recipients
        );
        $this->assertNotContains('fallback@oceanviewflats.com', $recipients);

        foreach ($res['sentMessages'] as $sent) {
            $body = (string) $sent['htmlBody'];
            // Stateless Inquiry exception: unmasked visitor reply details and message stay in email body
            $this->assertStringContainsString("Name:       {$visitorName}", $body);
            $this->assertStringContainsString("Email:      {$visitorEmail}", $body);
            $this->assertStringContainsString("Phone:      +57 {$visitorPhone}", $body);
            $this->assertStringContainsString('Check-in:   2026-12-10', $body);
            $this->assertStringContainsString('Check-out:  2026-12-15', $body);
            $this->assertStringContainsString($visitorMessage, $body);
            $this->assertStringContainsString('Privacy Policy Version: 2026-10', $body);

            $this->assertSame("Inquiry from {$visitorName} - OceanViewFlats", $sent['subject']);
            $headers = is_array($sent['headers']) ? $sent['headers'] : [];
            $this->assertSame("{$visitorName} <{$visitorEmail}>", $headers['Reply-To'] ?? null);
            $this->assertSame('text/plain; charset=UTF-8', $headers['Content-Type'] ?? null);
            $this->assertArrayNotHasKey('Cc', $headers);
            $this->assertArrayNotHasKey('Bcc', $headers);
        }

        // Verify strictly PII-free delivery ledger in admin_notification_deliveries
        $deliveries = $this->fetchDeliveryRows($pdo);
        $this->assertCount(3, $deliveries);

        $expectedScopes = ['user:1', 'user:2', 'user:3'];
        $expectedMaskedEmails = [
            's****@oceanviewflats.com',
            'a****@oceanviewflats.com',
            'm****@oceanviewflats.com',
        ];
        foreach ($deliveries as $index => $row) {
            $this->assertSame($expectedScopes[$index], $row['recipient_scope']);
            $this->assertSame($index + 1, (int) $row['recipient_user_id']);
            $this->assertSame('transactional_host_notices', $row['category']);
            $this->assertSame('contact_inquiry', $row['event_type']);
            $this->assertSame('sent', $row['status']);
            $this->assertSame($expectedMaskedEmails[$index], $row['recipient_email_masked']);
            $this->assertSame('New Contact Inquiry - OceanViewFlats', $row['subject']);

            $serializedRow = json_encode($row) ?: '';
            $this->assertStringNotContainsString($visitorName, $serializedRow);
            $this->assertStringNotContainsString($visitorEmail, $serializedRow);
            $this->assertStringNotContainsString($visitorPhone, $serializedRow);
            $this->assertStringNotContainsString($visitorMessage, $serializedRow);
            $this->assertStringNotContainsString('super@oceanviewflats.com', $serializedRow);
            $this->assertStringNotContainsString('admin@oceanviewflats.com', $serializedRow);
            $this->assertStringNotContainsString('manager@oceanviewflats.com', $serializedRow);
        }
    }

    public function testContactProcessorRespectsPreferenceOptOutViewerCeilingAndInactiveStatus(): void
    {
        [$dbPath, $pdo] = $this->createNotificationSqliteDatabase();
        $this->seedAdminUser($pdo, 1, 'super@oceanviewflats.com', 'Super Ops', 'superadmin', true);
        $this->seedAdminUser($pdo, 2, 'optedout@oceanviewflats.com', 'Opted Out Admin', 'admin', true);
        $this->seedAdminUser($pdo, 3, 'manager@oceanviewflats.com', 'Active Manager', 'manager', true);
        $this->seedAdminUser($pdo, 4, 'viewer@oceanviewflats.com', 'Read Only Viewer', 'viewer', true);
        $this->seedAdminUser($pdo, 5, 'inactive@oceanviewflats.com', 'Inactive Admin', 'admin', false);

        // Admin #2 explicitly opts out; Manager #3 explicitly opts in; Viewer #4 has a stale opt-in row
        $this->seedNotificationPreference($pdo, 2, 'transactional_host_notices', false);
        $this->seedNotificationPreference($pdo, 3, 'transactional_host_notices', true);
        $this->seedNotificationPreference($pdo, 4, 'transactional_host_notices', true);

        $res = $this->callContactProcessorWithTestHooks(
            postData: $this->validContactPostData(),
            dbPath: $dbPath,
            recipientEmail: 'fallback@oceanviewflats.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        $recipients = array_map(static fn (array $m): string => (string) $m['to'], $res['sentMessages']);
        $this->assertSame(['super@oceanviewflats.com', 'manager@oceanviewflats.com'], $recipients);
        $this->assertNotContains('optedout@oceanviewflats.com', $recipients);
        $this->assertNotContains('viewer@oceanviewflats.com', $recipients);
        $this->assertNotContains('inactive@oceanviewflats.com', $recipients);
        $this->assertNotContains('fallback@oceanviewflats.com', $recipients);

        $deliveries = $this->fetchDeliveryRows($pdo);
        $this->assertCount(2, $deliveries);
        $this->assertSame(['user:1', 'user:3'], array_column($deliveries, 'recipient_scope'));
    }

    public function testContactProcessorFallsBackToRecipientEmailWhenZeroEligibleAdminsResolve(): void
    {
        [$dbPath, $pdo] = $this->createNotificationSqliteDatabase();
        // Only a viewer and an opted-out admin exist -> zero eligible active recipients
        $this->seedAdminUser($pdo, 1, 'viewer@oceanviewflats.com', 'Read Only Viewer', 'viewer', true);
        $this->seedAdminUser($pdo, 2, 'optedout@oceanviewflats.com', 'Opted Out Admin', 'admin', true);
        $this->seedNotificationPreference($pdo, 2, 'transactional_host_notices', false);

        $res = $this->callContactProcessorWithTestHooks(
            postData: $this->validContactPostData(),
            dbPath: $dbPath,
            recipientEmail: 'emergency-fallback@oceanviewflats.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        $this->assertCount(1, $res['sentMessages']);
        $this->assertSame('emergency-fallback@oceanviewflats.com', $res['sentMessages'][0]['to']);
        $this->assertStringContainsString('ana@example.com', (string) $res['sentMessages'][0]['htmlBody']);

        $deliveries = $this->fetchDeliveryRows($pdo);
        $this->assertCount(1, $deliveries);
        $this->assertSame('fallback', $deliveries[0]['recipient_scope']);
        $this->assertNull($deliveries[0]['recipient_user_id']);
        $this->assertSame('e****@oceanviewflats.com', $deliveries[0]['recipient_email_masked']);
        $this->assertSame('New Contact Inquiry - OceanViewFlats', $deliveries[0]['subject']);
        $this->assertSame('sent', $deliveries[0]['status']);
        $this->assertStringNotContainsString('ana@example.com', json_encode($deliveries[0]) ?: '');
    }

    public function testContactProcessorFallsBackToRecipientEmailDuringDatabaseConnectionOutage(): void
    {
        $res = $this->callContactProcessorWithTestHooks(
            postData: $this->validContactPostData(),
            dbPath: null,
            recipientEmail: 'outage-fallback@oceanviewflats.com',
            envOverrides: [
                'DB_HOST' => '127.0.0.1;port=1',
                'DB_NAME' => 'unreachable_db',
                'DB_USER' => 'invalid_user',
                'DB_PASS' => 'invalid_pass',
            ]
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        $this->assertCount(1, $res['sentMessages']);
        $this->assertSame('outage-fallback@oceanviewflats.com', $res['sentMessages'][0]['to']);
        $this->assertStringContainsString('ana@example.com', (string) $res['sentMessages'][0]['htmlBody']);
        $this->assertStringContainsString('[Contact Processor DB Fallback]', $res['errorLog']);
        $this->assertStringNotContainsString('ana@example.com', $res['errorLog']);
    }

    public function testContactProcessorFallsBackToRecipientEmailWhenDatabaseSchemaQueryFails(): void
    {
        // Empty SQLite database lacking admin_users triggers emergency fallback inside AdminNotificationRecipientResolver
        $emptyDbPath = sys_get_temp_dir() . '/ovf_contact_empty_' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->tempDbPaths[] = $emptyDbPath;
        new StrictMysqlPdo('sqlite:' . $emptyDbPath);

        $res = $this->callContactProcessorWithTestHooks(
            postData: $this->validContactPostData(),
            dbPath: $emptyDbPath,
            recipientEmail: 'schema-fallback@oceanviewflats.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        $this->assertCount(1, $res['sentMessages']);
        $this->assertSame('schema-fallback@oceanviewflats.com', $res['sentMessages'][0]['to']);
        $this->assertStringContainsString(
            '[AdminNotificationRecipientResolver] Recipient lookup unavailable, using emergency fallback:',
            $res['errorLog']
        );
        $this->assertStringNotContainsString('ana@example.com', $res['errorLog']);
    }

    public function testContactProcessorIsolatesPerRecipientFailureWithoutFallbackDoubleSend(): void
    {
        [$dbPath, $pdo] = $this->createNotificationSqliteDatabase();
        $this->seedAdminUser($pdo, 1, 'bouncing@oceanviewflats.com', 'Bouncing Admin', 'admin', true);
        $this->seedAdminUser($pdo, 2, 'healthy@oceanviewflats.com', 'Healthy Manager', 'manager', true);

        $res = $this->callContactProcessorWithTestHooks(
            postData: $this->validContactPostData(),
            dbPath: $dbPath,
            recipientEmail: 'fallback@oceanviewflats.com',
            failRecipientEmail: 'bouncing@oceanviewflats.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);

        $this->assertCount(1, $res['sentMessages']);
        $this->assertSame('healthy@oceanviewflats.com', $res['sentMessages'][0]['to']);

        $deliveries = $this->fetchDeliveryRows($pdo);
        $this->assertCount(2, $deliveries);
        $this->assertSame('failed', $deliveries[0]['status']);
        $this->assertSame('user:1', $deliveries[0]['recipient_scope']);
        $this->assertSame('sent', $deliveries[1]['status']);
        $this->assertSame('user:2', $deliveries[1]['recipient_scope']);
    }

    public function testContactProcessorReturns500WhenAllAdminDeliveriesFailWithoutFallbackDoubleSend(): void
    {
        [$dbPath, $pdo] = $this->createNotificationSqliteDatabase();
        $this->seedAdminUser($pdo, 1, 'admin@oceanviewflats.com', 'Main Admin', 'admin', true);

        $res = $this->callContactProcessorWithTestHooks(
            postData: $this->validContactPostData(),
            dbPath: $dbPath,
            recipientEmail: 'fallback@oceanviewflats.com',
            failRecipientEmail: 'admin@oceanviewflats.com'
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(500, $res['httpCode'], $res['stdout'] . "\n" . $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertCount(0, $res['sentMessages']);

        $deliveries = $this->fetchDeliveryRows($pdo);
        $this->assertCount(1, $deliveries);
        $this->assertSame('failed', $deliveries[0]['status']);
        $this->assertSame('user:1', $deliveries[0]['recipient_scope']);
    }

    public function testContactProcessorRemainsCompatibleWithLegacyMailCallbackWhenTestPdoIsInjected(): void
    {
        [$dbPath, $pdo] = $this->createNotificationSqliteDatabase();
        $this->seedAdminUser($pdo, 1, 'admin1@oceanviewflats.com', 'Admin One', 'admin', true);
        $this->seedAdminUser($pdo, 2, 'manager2@oceanviewflats.com', 'Manager Two', 'manager', true);

        $this->clearRateLimitFile('ovf_rate_limits.json');
        $mailCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_legacy_cb_');
        $statusCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_status_');

        $mergedPost = $this->withValidCaptcha($this->validContactPostData());
        $mergedServer = $this->defaultContactServerVars();

        $preamble = sprintf(
            'require_once %s; '
            . '$GLOBALS["TEST_PDO"] = new \\OceanViewFlats\\Tests\\Support\\StrictMysqlPdo("sqlite:" . %s); '
            . '$captured = []; '
            . '$GLOBALS["__ovf_contact_mail_callback"] = static function (string $to, string $subject, string $body, array $headers) use (&$captured): bool { '
            . '    $captured[] = ["to" => $to, "subject" => $subject, "body" => $body, "headers" => $headers]; '
            . '    return true; '
            . '}; '
            . 'register_shutdown_function(static function () use (&$captured): void { '
            . '    file_put_contents(%s, json_encode($captured)); '
            . '}); ',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export($dbPath, true),
            var_export($mailCaptureFile, true)
        );
        $phpCode = $this->buildContactBootstrapPhp($mergedServer, $mergedPost, $statusCaptureFile, $preamble);

        $result = $this->runPhpSubprocess(['php', '-r', $phpCode], $statusCaptureFile);
        $captured = $this->readAndRemoveJsonFile($mailCaptureFile);

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertSame(200, $result['httpCode'], $result['stdout'] . "\n" . $result['stderr']);
        $this->assertIsArray($result['json']);
        $this->assertTrue($result['json']['success']);
        $this->assertIsArray($captured);
        $this->assertCount(2, $captured);
        $this->assertSame(['admin1@oceanviewflats.com', 'manager2@oceanviewflats.com'], array_column($captured, 'to'));

        $deliveries = $this->fetchDeliveryRows($pdo);
        $this->assertCount(2, $deliveries);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function nonScalarContactPostProvider(): array
    {
        $base = [
            'name' => 'Ana Maria Lopez',
            'email' => 'ana@example.com',
            'phone_country_code' => '+57',
            'phone_number' => '3001234567',
            'check_in' => '2026-11-10',
            'check_out' => '2026-11-15',
            'message' => 'Hello, I would like to inquire about availability in November.',
            'privacy_consent' => '1',
            'privacy_policy_version' => '2026-10',
            'lang' => 'en',
        ];

        return [
            'array lang' => [array_merge($base, ['lang' => ['es']])],
            'array website_url' => [array_merge($base, ['website_url' => ['https://spam.example']])],
            'array name' => [array_merge($base, ['name' => ['Ana Maria Lopez']])],
            'boolean name' => [array_merge($base, ['name' => true])],
            'array email' => [array_merge($base, ['email' => ['ana@example.com']])],
            'array phone_country_code' => [array_merge($base, ['phone_country_code' => ['+57']])],
            'array phone_number' => [array_merge($base, ['phone_number' => ['3001234567']])],
            'array check_in' => [array_merge($base, ['check_in' => ['2026-11-10']])],
            'array check_out' => [array_merge($base, ['check_out' => ['2026-11-15']])],
            'array message' => [array_merge($base, ['message' => ['Hello availability inquiry']])],
            'array privacy_consent' => [array_merge($base, ['privacy_consent' => ['1']])],
            'array privacy_policy_version' => [array_merge($base, ['privacy_policy_version' => ['2026-10']])],
            'array captcha_challenge' => [array_merge($base, ['captcha_challenge' => ['3 + 4']])],
            'array captcha_signature' => [array_merge($base, ['captcha_signature' => ['v2.sig']])],
            'array captcha_response' => [array_merge($base, ['captcha_response' => ['7']])],
        ];
    }

    /**
     * @dataProvider nonScalarContactPostProvider
     * @param array<string, mixed> $postData
     */
    public function testContactProcessorReturns400WithoutPhpErrorsOnNonScalarPostParameters(array $postData): void
    {
        $res = $this->callContactProcessor($postData);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['httpCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertIsString($res['json']['error'] ?? null);
        $this->assertStringContainsString('Invalid request parameter format', (string) $res['json']['error']);
        $this->assertNull($res['mail']);
    }

    public function testContactProcessorGetCaptchaHandlesValidAndNonScalarQueryParameters(): void
    {
        $valid = $this->callContactProcessorGet(['action' => 'captcha']);
        $this->assertSame(0, $valid['exitCode'], $valid['stderr']);
        $this->assertSame(200, $valid['httpCode'], $valid['stdout']);
        $this->assertSame('', trim($valid['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($valid['json']);
        $this->assertIsString($valid['json']['challenge'] ?? null);
        $this->assertIsString($valid['json']['signature'] ?? null);

        foreach ([
            ['action' => ['captcha']],
            ['action' => 'captcha', 'lang' => ['es']],
        ] as $malformedGet) {
            $res = $this->callContactProcessorGet($malformedGet);
            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertSame(400, $res['httpCode'], $res['stdout']);
            $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
            $this->assertIsArray($res['json']);
            $this->assertFalse($res['json']['success']);
            $this->assertStringContainsString('Invalid request parameter format', (string) ($res['json']['error'] ?? ''));
        }
    }

    /**
     * Sends a real non-AJAX HTTP POST to contact-processor.php over a short-lived local PHP built-in server
     * so emitted HTTP Location redirect headers are captured verbatim.
     *
     * @param array<string, string> $postData
     * @return array{statusCode: int, headers: array<string, string>, raw: string}
     */
    private function postContactProcessorOverHttp(array $postData): array
    {
        $this->clearRateLimitFile('ovf_rate_limits.json');

        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            $this->fail("Failed to allocate ephemeral port: {$errstr} ({$errno})");
        }
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        if (!is_string($address) || $address === '') {
            $this->fail('Failed to resolve ephemeral localhost address.');
        }

        $routerFile = tempnam(sys_get_temp_dir(), 'ovf_contact_router_');
        if ($routerFile === false) {
            $this->fail('Failed to create temporary router script.');
        }

        $routerPhp = sprintf(
            "<?php\n"
            . "\$_ENV['CAPTCHA_SECRET'] = %s;\n"
            . "\$_SERVER['CAPTCHA_SECRET'] = %s;\n"
            . "\$_ENV['CAPTCHA_NONCE_STORE_PATH'] = %s;\n"
            . "\$_ENV['APP_ENV'] = 'local';\n"
            . "\$_ENV['DB_HOST'] = '127.0.0.1;port=1';\n"
            . "\$_SERVER['DB_HOST'] = '127.0.0.1;port=1';\n"
            . "\$GLOBALS['__ovf_contact_mail_callback'] = static fn (): bool => true;\n"
            . "require %s;\n",
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export($this->nonceStorePath, true),
            var_export(dirname(__DIR__, 3) . '/public/api/contact-processor.php', true)
        );
        file_put_contents($routerFile, $routerPhp);

        $serverProcess = proc_open(
            ['php', '-S', $address, $routerFile],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );

        if (!is_resource($serverProcess)) {
            @unlink($routerFile);
            $this->fail('Failed to start temporary PHP HTTP server.');
        }

        try {
            $client = false;
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline) {
                $client = @stream_socket_client("tcp://{$address}", $cErr, $cStr, 0.2);
                if ($client !== false) {
                    break;
                }
                usleep(25000);
            }

            if ($client === false) {
                $this->fail('Timed out waiting for temporary PHP HTTP server to accept connections.');
            }

            $body = http_build_query($postData);
            $request = "POST /api/contact-processor.php HTTP/1.1\r\n"
                . "Host: {$address}\r\n"
                . "User-Agent: PHPUnit-ContactRedirectTest\r\n"
                . "Content-Type: application/x-www-form-urlencoded\r\n"
                . "Content-Length: " . strlen($body) . "\r\n"
                . "Connection: close\r\n\r\n"
                . $body;

            fwrite($client, $request);
            $raw = (string) stream_get_contents($client);
            fclose($client);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($serverProcess);
            proc_close($serverProcess);
            @unlink($routerFile);
        }

        $headerBlock = explode("\r\n\r\n", $raw, 2)[0];
        $lines = explode("\r\n", $headerBlock);
        $statusCode = 0;
        if (preg_match('/^HTTP\/\d\.\d\s+(\d{3})/', $lines[0], $m) === 1) {
            $statusCode = (int) $m[1];
        }

        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }

        return [
            'statusCode' => $statusCode,
            'headers' => $headers,
            'raw' => $raw,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validContactPostData(): array
    {
        return [
            'name' => 'Ana Maria Lopez',
            'email' => 'ana@example.com',
            'phone_country_code' => '+57',
            'phone_number' => '3001234567',
            'message' => 'Hello, I would like to inquire about availability in November.',
            'privacy_consent' => '1',
            'lang' => 'en',
        ];
    }

    /**
     * @return array{0: string, 1: PDO}
     */
    private function createNotificationSqliteDatabase(): array
    {
        $dbPath = sys_get_temp_dir() . '/ovf_contact_notif_' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->tempDbPaths[] = $dbPath;

        $pdo = new StrictMysqlPdo('sqlite:' . $dbPath);
        AdminDatabaseTestHelper::initializeSchema($pdo);

        return [$dbPath, $pdo];
    }

    private function seedAdminUser(
        PDO $pdo,
        int $id,
        string $email,
        string $name,
        string $role,
        bool $isActive
    ): void {
        $stmt = $pdo->prepare('
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES (:id, :email, :password_hash, :name, :role, :is_active)
        ');
        $stmt->execute([
            ':id' => $id,
            ':email' => $email,
            ':password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            ':name' => $name,
            ':role' => $role,
            ':is_active' => $isActive ? 1 : 0,
        ]);
    }

    private function seedNotificationPreference(
        PDO $pdo,
        int $adminUserId,
        string $category,
        bool $isEnabled
    ): void {
        $stmt = $pdo->prepare('
            INSERT INTO admin_notification_preferences (admin_user_id, category, is_enabled)
            VALUES (:admin_user_id, :category, :is_enabled)
        ');
        $stmt->execute([
            ':admin_user_id' => $adminUserId,
            ':category' => $category,
            ':is_enabled' => $isEnabled ? 1 : 0,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchDeliveryRows(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT * FROM admin_notification_deliveries ORDER BY id ASC');
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Invokes contact-processor.php in a subprocess with $GLOBALS['TEST_EMAIL_SENDER'] and optional $GLOBALS['TEST_PDO'].
     *
     * @param array<string, string> $postData
     * @param array<string, string> $envOverrides
     * @return array{
     *     exitCode: int,
     *     httpCode: int,
     *     stdout: string,
     *     stderr: string,
     *     json: ?array<string, mixed>,
     *     sentMessages: list<array<string, mixed>>,
     *     errorLog: string
     * }
     */
    private function callContactProcessorWithTestHooks(
        array $postData,
        ?string $dbPath,
        string $recipientEmail,
        array $envOverrides = [],
        ?string $failRecipientEmail = null
    ): array {
        $this->clearRateLimitFile('ovf_rate_limits.json');
        $sentCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_sent_');
        $statusCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_status_');
        $errorLogFile = tempnam(sys_get_temp_dir(), 'ovf_errlog_');

        $mergedPost = $this->withValidCaptcha($postData);
        $mergedServer = array_merge($this->defaultContactServerVars(), [
            'RECIPIENT_EMAIL' => $recipientEmail,
        ], $envOverrides);

        $envAssign = '';
        foreach (array_merge(['RECIPIENT_EMAIL' => $recipientEmail], $envOverrides) as $k => $v) {
            $envAssign .= sprintf('$_ENV[%s] = %s; $_SERVER[%s] = %s; ', var_export($k, true), var_export($v, true), var_export($k, true), var_export($v, true));
        }

        $pdoSetup = $dbPath !== null
            ? sprintf('$GLOBALS["TEST_PDO"] = new \\OceanViewFlats\\Tests\\Support\\StrictMysqlPdo("sqlite:" . %s); ', var_export($dbPath, true))
            : '';

        if ($failRecipientEmail !== null) {
            $senderSetup = sprintf(
                '$innerSender = new \\OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender(); '
                . '$failTo = %s; '
                . '$GLOBALS["TEST_EMAIL_SENDER"] = new class ($innerSender, $failTo) implements \\OceanViewFlats\\Domain\\Fulfillment\\EmailSenderInterface { '
                . '    public function __construct(private readonly \\OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender $inner, private readonly string $failTo) {} '
                . '    public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool { '
                . '        if ($to === $this->failTo) { return false; } '
                . '        return $this->inner->send($to, $subject, $htmlBody, $headers); '
                . '    } '
                . '}; '
                . 'register_shutdown_function(static function () use ($innerSender): void { '
                . '    file_put_contents(%s, json_encode($innerSender->getSentMessages())); '
                . '}); ',
                var_export($failRecipientEmail, true),
                var_export($sentCaptureFile, true)
            );
        } else {
            $senderSetup = sprintf(
                '$inMemorySender = new \\OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender(); '
                . '$GLOBALS["TEST_EMAIL_SENDER"] = $inMemorySender; '
                . 'register_shutdown_function(static function () use ($inMemorySender): void { '
                . '    file_put_contents(%s, json_encode($inMemorySender->getSentMessages())); '
                . '}); ',
                var_export($sentCaptureFile, true)
            );
        }

        $preamble = sprintf(
            'ini_set("error_log", %s); require_once %s; %s%s%s',
            var_export($errorLogFile, true),
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            $envAssign,
            $pdoSetup,
            $senderSetup
        );

        $phpCode = $this->buildContactBootstrapPhp($mergedServer, $mergedPost, $statusCaptureFile, $preamble);
        $result = $this->runPhpSubprocess(['php', '-r', $phpCode], $statusCaptureFile);
        $decodedMessages = $this->readAndRemoveJsonFile($sentCaptureFile);
        /** @var list<array<string, mixed>> $sentMessages */
        $sentMessages = is_array($decodedMessages) ? array_values($decodedMessages) : [];

        $errorLog = '';
        if ($errorLogFile !== false && file_exists($errorLogFile)) {
            $errorLog = (string) file_get_contents($errorLogFile);
            @unlink($errorLogFile);
        }

        return array_merge($result, [
            'sentMessages' => $sentMessages,
            'errorLog' => $errorLog,
        ]);
    }

    /**
     * @param array<string, mixed> $postData
     * @param array<string, string> $serverVars
     * @return array{exitCode: int, httpCode: int, stdout: string, stderr: string, json: ?array<string, mixed>, mail: ?array<string, mixed>}
     */
    private function callContactProcessor(array $postData, array $serverVars = []): array
    {
        $this->clearRateLimitFile('ovf_rate_limits.json');
        $mailCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_mail_');
        $statusCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_status_');

        $mergedPost = $this->withValidCaptcha($postData);
        $mergedServer = array_merge($this->defaultContactServerVars(), $serverVars);

        $callbackPreamble = sprintf(
            '$GLOBALS["__ovf_contact_mail_callback"] = function ($to, $subject, $body, $headers) { '
            . 'file_put_contents(%s, json_encode(["to" => $to, "subject" => $subject, "body" => $body, "headers" => $headers])); '
            . 'return true; }; ',
            var_export($mailCaptureFile, true)
        );
        $phpCode = $this->buildContactBootstrapPhp($mergedServer, $mergedPost, $statusCaptureFile, $callbackPreamble);

        $result = $this->runPhpSubprocess(['php', '-r', $phpCode], $statusCaptureFile);
        $mail = $this->readAndRemoveJsonFile($mailCaptureFile);

        return array_merge($result, ['mail' => $mail]);
    }

    /**
     * @param array<string, mixed> $getParams
     * @return array{exitCode: int, httpCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function callContactProcessorGet(array $getParams): array
    {
        $statusCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_status_');
        $mergedServer = array_merge($this->defaultContactServerVars(), [
            'REQUEST_METHOD' => 'GET',
        ]);
        $getPreamble = sprintf('$_GET = %s; ', var_export($getParams, true));
        $phpCode = $this->buildContactBootstrapPhp($mergedServer, [], $statusCaptureFile, $getPreamble);

        return $this->runPhpSubprocess(['php', '-r', $phpCode], $statusCaptureFile);
    }

    /**
     * Invokes contact-processor.php without setting $__ovf_contact_mail_callback so
     * production PhpMailSender vs non-production MaskedLogEmailSender dispatch is exercised.
     *
     * @param array<string, string> $postData
     * @return array{exitCode: int, httpCode: int, stdout: string, stderr: string, json: ?array<string, mixed>, phpMail: ?array<string, mixed>, errorLog: string}
     */
    private function callContactProcessorWithRealDispatcher(
        array $postData,
        string $appEnv,
        string $recipientEmail
    ): array {
        $this->clearRateLimitFile('ovf_rate_limits.json');
        $phpMailCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_phpmail_');
        $statusCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_status_');
        $errorLogFile = tempnam(sys_get_temp_dir(), 'ovf_errlog_');

        $mergedPost = $this->withValidCaptcha($postData);
        $mergedServer = array_merge($this->defaultContactServerVars(), [
            'APP_ENV' => $appEnv,
            'RECIPIENT_EMAIL' => $recipientEmail,
        ]);

        $envPreamble = sprintf(
            'ini_set("error_log", %s); $_ENV["APP_ENV"] = %s; $_ENV["RECIPIENT_EMAIL"] = %s; ',
            var_export($errorLogFile, true),
            var_export($appEnv, true),
            var_export($recipientEmail, true)
        );
        $bootstrap = $this->buildContactBootstrapPhp($mergedServer, $mergedPost, $statusCaptureFile, $envPreamble);

        $phpCode = sprintf(
            'namespace OceanViewFlats\\Domain\\Fulfillment { '
            . 'function mail(string $to, string $subject, string $message, array|string $additional_headers = [], string $additional_params = ""): bool { '
            . 'file_put_contents(%s, json_encode(["to" => $to, "subject" => $subject, "body" => $message, "headers" => $additional_headers])); '
            . 'return true; } } '
            . 'namespace { %s }',
            var_export($phpMailCaptureFile, true),
            $bootstrap
        );

        $result = $this->runPhpSubprocess(['php', '-d', 'sendmail_path=/usr/bin/false', '-r', $phpCode], $statusCaptureFile);
        $phpMail = $this->readAndRemoveJsonFile($phpMailCaptureFile);

        $errorLog = '';
        if ($errorLogFile !== false && file_exists($errorLogFile)) {
            $errorLog = (string) file_get_contents($errorLogFile);
            @unlink($errorLogFile);
        }

        return array_merge($result, [
            'phpMail' => $phpMail,
            'errorLog' => $errorLog,
        ]);
    }

    /**
     * @param array<string, string> $mergedServer
     * @param array<string, mixed> $mergedPost
     */
    private function buildContactBootstrapPhp(
        array $mergedServer,
        array $mergedPost,
        string|false $statusCaptureFile,
        string $preamble = ''
    ): string {
        return sprintf(
            '%s$_ENV["CAPTCHA_SECRET"] = %s; $_SERVER["CAPTCHA_SECRET"] = %s; $_ENV["CAPTCHA_NONCE_STORE_PATH"] = %s; '
            . '$_SERVER = array_merge($_SERVER, %s); $_POST = %s; '
            . 'register_shutdown_function(function () { file_put_contents(%s, (string) (http_response_code() ?: 200)); }); '
            . 'require %s;',
            $preamble,
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export($this->nonceStorePath, true),
            var_export($mergedServer, true),
            var_export($mergedPost, true),
            var_export($statusCaptureFile, true),
            var_export(dirname(__DIR__, 3) . '/public/api/contact-processor.php', true)
        );
    }

    private function clearRateLimitFile(string $filename): void
    {
        $path = sys_get_temp_dir() . '/' . $filename;
        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /**
     * @param array<string, mixed> $postData
     * @return array<string, mixed>
     */
    private function withValidCaptcha(array $postData): array
    {
        $generated = CaptchaChallengeService::generate(self::TEST_CAPTCHA_SECRET);
        [$a, $b] = array_map('intval', explode('+', $generated['challenge']));

        return array_merge([
            'captcha_challenge' => $generated['challenge'],
            'captcha_signature' => $generated['signature'],
            'captcha_response' => (string) ($a + $b),
        ], $postData);
    }

    /**
     * @return array<string, string>
     */
    private function defaultContactServerVars(): array
    {
        return [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => 'oceanviewflats.com',
            'HTTP_REFERER' => 'https://oceanviewflats.com/contact/index.html',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'REMOTE_ADDR' => '127.0.0.1',
            'DB_HOST' => '127.0.0.1;port=1',
        ];
    }

    /**
     * @param list<string> $command
     * @return array{exitCode: int, httpCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function runPhpSubprocess(array $command, string|false $statusCaptureFile): array
    {
        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );

        if (!is_resource($process)) {
            $this->fail('Failed to spawn php process for endpoint test.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $httpCode = 200;
        if ($statusCaptureFile !== false && file_exists($statusCaptureFile)) {
            $rawStatus = trim((string) file_get_contents($statusCaptureFile));
            if ($rawStatus !== '' && is_numeric($rawStatus)) {
                $httpCode = (int) $rawStatus;
            }
            @unlink($statusCaptureFile);
        }

        $decoded = json_decode((string) $stdout, true);

        return [
            'exitCode' => $exitCode,
            'httpCode' => $httpCode,
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'json' => is_array($decoded) ? $decoded : null,
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    private function readAndRemoveJsonFile(string|false $path): ?array
    {
        if ($path === false || !file_exists($path)) {
            return null;
        }

        $raw = trim((string) file_get_contents($path));
        @unlink($path);
        if ($raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, string> $postData
     * @return array{exitCode: int, httpCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function callBookRequestEndpoint(array $postData): array
    {
        $rateLimitFile = sys_get_temp_dir() . '/ovf_booking_rate_limits.json';
        if (file_exists($rateLimitFile)) {
            @unlink($rateLimitFile);
        }

        $statusCaptureFile = tempnam(sys_get_temp_dir(), 'ovf_book_status_');
        $generated = CaptchaChallengeService::generate(self::TEST_CAPTCHA_SECRET);
        [$a, $b] = array_map('intval', explode('+', $generated['challenge']));

        $mergedPost = array_merge([
            'captcha_challenge' => $generated['challenge'],
            'captcha_signature' => $generated['signature'],
            'captcha_response' => (string) ($a + $b),
        ], $postData);

        $mergedServer = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => 'oceanviewflats.com',
            'HTTP_REFERER' => 'https://oceanviewflats.com/Oceanview1707/index.html',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'REMOTE_ADDR' => '127.0.0.1',
        ];

        $phpCode = sprintf(
            '$_ENV["CAPTCHA_SECRET"] = %s; $_SERVER["CAPTCHA_SECRET"] = %s; $_ENV["CAPTCHA_NONCE_STORE_PATH"] = %s; '
            . '$_SERVER = array_merge($_SERVER, %s); $_POST = %s; '
            . 'register_shutdown_function(function () { file_put_contents(%s, (string) (http_response_code() ?: 200)); }); '
            . 'require %s;',
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export($this->nonceStorePath, true),
            var_export($mergedServer, true),
            var_export($mergedPost, true),
            var_export($statusCaptureFile, true),
            var_export(dirname(__DIR__, 3) . '/public/api/book-request.php', true)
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
            $this->fail('Failed to spawn php process for book-request endpoint test.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $httpCode = 200;
        if ($statusCaptureFile !== false && file_exists($statusCaptureFile)) {
            $rawStatus = trim((string) file_get_contents($statusCaptureFile));
            if ($rawStatus !== '' && is_numeric($rawStatus)) {
                $httpCode = (int) $rawStatus;
            }
            @unlink($statusCaptureFile);
        }

        return [
            'exitCode' => $exitCode,
            'httpCode' => $httpCode,
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'json' => json_decode((string) $stdout, true),
        ];
    }
}
