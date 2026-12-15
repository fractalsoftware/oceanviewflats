<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Database;

use OceanViewFlats\Domain\Database\MigrationRunner;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class MigrationRunnerTest extends TestCase
{
    public function testRunsMigrationsAgainstSqlite(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $logs = MigrationRunner::run($pdo, 'memory_db');

        $this->assertNotEmpty($logs);
        $this->assertContains('Table `reservations` verified/created.', $logs);
        $this->assertContains('Table `admin_users` verified/created.', $logs);
        $this->assertContains('Table `calendar_blocks` verified/created.', $logs);
        $this->assertContains('Table `condominium_clearances` verified/created.', $logs);
        $this->assertContains('Table `operational_alert_dismissals` verified/created.', $logs);
        $this->assertContains('Table `operational_expenses` verified/created.', $logs);
        $this->assertContains('Table `parafiscal_settlements` verified/created.', $logs);
        $this->assertContains('Table `admin_notification_preferences` verified/created.', $logs);
        $this->assertContains('Table `admin_notification_deliveries` verified/created.', $logs);

        // Verify tables exist in SQLite master
        $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'");
        $tables = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];

        $this->assertContains('reservations', $tables);
        $this->assertContains('payment_idempotency', $tables);
        $this->assertContains('guest_registries', $tables);
        $this->assertContains('admin_users', $tables);
        $this->assertContains('admin_audit_logs', $tables);
        $this->assertContains('calendar_blocks', $tables);
        $this->assertContains('property_rates', $tables);
        $this->assertContains('reservation_refunds', $tables);
        $this->assertContains('condominium_clearances', $tables);
        $this->assertContains('operational_alert_dismissals', $tables);
        $this->assertContains('operational_expenses', $tables);
        $this->assertContains('parafiscal_settlements', $tables);
        $this->assertContains('admin_notification_preferences', $tables);
        $this->assertContains('admin_notification_deliveries', $tables);

        // Verify columns and indexes in admin_notification_preferences table
        $anpColsStmt = $pdo->query("PRAGMA table_info(admin_notification_preferences)");
        $anpCols = $anpColsStmt !== false ? array_column($anpColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('id', $anpCols);
        $this->assertContains('admin_user_id', $anpCols);
        $this->assertContains('category', $anpCols);
        $this->assertContains('is_enabled', $anpCols);
        $this->assertContains('updated_by', $anpCols);
        $this->assertContains('updated_at', $anpCols);

        $anpIdxStmt = $pdo->query("PRAGMA index_list(admin_notification_preferences)");
        $anpIndexes = $anpIdxStmt !== false ? array_column($anpIdxStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('uniq_anp_user_category', $anpIndexes);
        $this->assertContains('idx_anp_category', $anpIndexes);
        $this->assertContains('idx_anp_updated_by', $anpIndexes);

        // Verify columns and indexes in admin_notification_deliveries table
        $andColsStmt = $pdo->query("PRAGMA table_info(admin_notification_deliveries)");
        $andCols = $andColsStmt !== false ? array_column($andColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('id', $andCols);
        $this->assertContains('dedupe_key', $andCols);
        $this->assertContains('recipient_scope', $andCols);
        $this->assertContains('category', $andCols);
        $this->assertContains('event_type', $andCols);
        $this->assertContains('recipient_user_id', $andCols);
        $this->assertContains('recipient_email_masked', $andCols);
        $this->assertContains('subject', $andCols);
        $this->assertContains('status', $andCols);
        $this->assertContains('error_message', $andCols);
        $this->assertContains('created_at', $andCols);

        $andIdxStmt = $pdo->query("PRAGMA index_list(admin_notification_deliveries)");
        $andIndexes = $andIdxStmt !== false ? array_column($andIdxStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('uniq_and_dedupe_recipient', $andIndexes);
        $this->assertContains('idx_and_category_created', $andIndexes);
        $this->assertContains('idx_and_event_created', $andIndexes);
        $this->assertContains('idx_and_recipient_user', $andIndexes);
        $this->assertContains('idx_and_status_created', $andIndexes);

        // Verify columns and indexes in parafiscal_settlements table
        $pfsColsStmt = $pdo->query("PRAGMA table_info(parafiscal_settlements)");
        $pfsCols = $pfsColsStmt !== false ? array_column($pfsColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('id', $pfsCols);
        $this->assertContains('settlement_uid', $pfsCols);
        $this->assertContains('property_id', $pfsCols);
        $this->assertContains('rnt_number', $pfsCols);
        $this->assertContains('period_key', $pfsCols);
        $this->assertContains('period_start', $pfsCols);
        $this->assertContains('period_end', $pfsCols);
        $this->assertContains('due_date', $pfsCols);
        $this->assertContains('status', $pfsCols);
        $this->assertContains('settled_taxable_base', $pfsCols);
        $this->assertContains('settled_calculated_amount', $pfsCols);
        $this->assertContains('settled_amount', $pfsCols);
        $this->assertContains('payment_date', $pfsCols);
        $this->assertContains('reference_code', $pfsCols);
        $this->assertContains('notes', $pfsCols);
        $this->assertContains('operational_expense_id', $pfsCols);
        $this->assertContains('settled_by', $pfsCols);
        $this->assertContains('settled_at', $pfsCols);
        $this->assertContains('created_at', $pfsCols);
        $this->assertContains('updated_at', $pfsCols);

        $pfsIdxStmt = $pdo->query("PRAGMA index_list(parafiscal_settlements)");
        $pfsIndexes = $pfsIdxStmt !== false ? array_column($pfsIdxStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('uniq_pfs_property_period', $pfsIndexes);
        $this->assertContains('idx_pfs_status', $pfsIndexes);
        $this->assertContains('idx_pfs_due_date', $pfsIndexes);
        $this->assertContains('idx_pfs_expense_id', $pfsIndexes);
        $this->assertContains('idx_pfs_settled_by', $pfsIndexes);

        // Verify columns and indexes in operational_expenses table
        $oeColsStmt = $pdo->query("PRAGMA table_info(operational_expenses)");
        $oeCols = $oeColsStmt !== false ? array_column($oeColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('id', $oeCols);
        $this->assertContains('expense_uid', $oeCols);
        $this->assertContains('property_id', $oeCols);
        $this->assertContains('category', $oeCols);
        $this->assertContains('title', $oeCols);
        $this->assertContains('amount', $oeCols);
        $this->assertContains('expense_date', $oeCols);
        $this->assertContains('vendor_name', $oeCols);
        $this->assertContains('reference_code', $oeCols);
        $this->assertContains('reservation_uid', $oeCols);
        $this->assertContains('notes', $oeCols);
        $this->assertContains('created_by', $oeCols);
        $this->assertContains('created_at', $oeCols);
        $this->assertContains('updated_at', $oeCols);

        $oeIdxStmt = $pdo->query("PRAGMA index_list(operational_expenses)");
        $oeIndexes = $oeIdxStmt !== false ? array_column($oeIdxStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('idx_oe_property_date', $oeIndexes);
        $this->assertContains('idx_oe_expense_date', $oeIndexes);
        $this->assertContains('idx_oe_category', $oeIndexes);
        $this->assertContains('idx_oe_reservation_uid', $oeIndexes);
        $this->assertContains('idx_oe_created_by', $oeIndexes);

        // Verify columns in operational_alert_dismissals table
        $oadColsStmt = $pdo->query("PRAGMA table_info(operational_alert_dismissals)");
        $oadCols = $oadColsStmt !== false ? array_column($oadColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('alert_id', $oadCols);
        $this->assertContains('alert_type', $oadCols);
        $this->assertContains('property_id', $oadCols);
        $this->assertContains('reservation_uid', $oadCols);
        $this->assertContains('dismissed_by', $oadCols);
        $this->assertContains('dismissed_at', $oadCols);

        // Verify columns in condominium_clearances table
        $ccColsStmt = $pdo->query("PRAGMA table_info(condominium_clearances)");
        $ccCols = $ccColsStmt !== false ? array_column($ccColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('reservation_uid', $ccCols);
        $this->assertContains('property_id', $ccCols);
        $this->assertContains('status', $ccCols);
        $this->assertContains('clearance_number', $ccCols);
        $this->assertContains('error_message', $ccCols);
        $this->assertContains('request_payload', $ccCols);
        $this->assertContains('attempts', $ccCols);
        $this->assertContains('last_attempt_at', $ccCols);
        $this->assertContains('synced_at', $ccCols);

        // Verify newly added columns in reservations table
        $colsStmt = $pdo->query("PRAGMA table_info(reservations)");
        $cols = $colsStmt !== false ? array_column($colsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('external_confirmation_code', $cols);
        $this->assertContains('channel_block_uid', $cols);
        $this->assertContains('max_guests', $cols);
        $this->assertContains('privacy_policy_version', $cols);
        $this->assertContains('privacy_consent_at', $cols);
        $this->assertContains('privacy_consent_ip', $cols);
        $this->assertContains('pii_redacted_at', $cols);

        // Verify newly added columns in guest_registries table
        $regColsStmt = $pdo->query("PRAGMA table_info(guest_registries)");
        $regCols = $regColsStmt !== false ? array_column($regColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('privacy_policy_version', $regCols);
        $this->assertContains('privacy_consent_at', $regCols);
        $this->assertContains('privacy_consent_ip', $regCols);
        $this->assertContains('minor_guardian_consent', $regCols);
        $this->assertContains('pii_redacted_at', $regCols);
    }

    public function testMigrationsAreIdempotent(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $firstRunLogs = MigrationRunner::run($pdo, 'memory_db');
        $this->assertNotEmpty($firstRunLogs);

        // Second run must succeed with zero errors or schema conflicts
        $secondRunLogs = MigrationRunner::run($pdo, 'memory_db');
        $this->assertSame($firstRunLogs, $secondRunLogs);
    }

    public function testSelfHealsMissingColumnsOnPreexistingReservationsTable(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // Pre-create reservations and guest_registries tables without new columns
        $pdo->exec('
            CREATE TABLE reservations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT NOT NULL UNIQUE,
                property_id TEXT NOT NULL,
                guest_name TEXT NOT NULL,
                guest_email TEXT NOT NULL,
                guest_phone TEXT NOT NULL,
                check_in TEXT NOT NULL,
                check_out TEXT NOT NULL,
                total_price NUMERIC NOT NULL,
                status TEXT NOT NULL DEFAULT "pending_payment"
            );
            CREATE TABLE guest_registries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT NOT NULL,
                property_id TEXT NOT NULL,
                check_in TEXT NOT NULL,
                check_out TEXT NOT NULL,
                guest_count INTEGER NOT NULL DEFAULT 1,
                guests_payload TEXT NOT NULL
            );
        ');

        $logs = MigrationRunner::run($pdo, 'memory_db');

        $this->assertContains('Upgrading SQLite reservations: Added column `external_confirmation_code`.', $logs);
        $this->assertContains('Upgrading SQLite reservations: Added column `channel_block_uid`.', $logs);
        $this->assertContains('Upgrading SQLite reservations: Added column `max_guests`.', $logs);
        $this->assertContains('Upgrading SQLite reservations: Added column `privacy_policy_version`.', $logs);
        $this->assertContains('Upgrading SQLite reservations: Added column `privacy_consent_at`.', $logs);
        $this->assertContains('Upgrading SQLite reservations: Added column `privacy_consent_ip`.', $logs);
        $this->assertContains('Upgrading SQLite reservations: Added column `pii_redacted_at`.', $logs);
        $this->assertContains('Upgrading SQLite guest_registries: Added column `privacy_policy_version`.', $logs);
        $this->assertContains('Upgrading SQLite guest_registries: Added column `privacy_consent_at`.', $logs);
        $this->assertContains('Upgrading SQLite guest_registries: Added column `privacy_consent_ip`.', $logs);
        $this->assertContains('Upgrading SQLite guest_registries: Added column `minor_guardian_consent`.', $logs);
        $this->assertContains('Upgrading SQLite guest_registries: Added column `pii_redacted_at`.', $logs);

        $colsStmt = $pdo->query("PRAGMA table_info(reservations)");
        $cols = $colsStmt !== false ? array_column($colsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('external_confirmation_code', $cols);
        $this->assertContains('channel_block_uid', $cols);
        $this->assertContains('max_guests', $cols);
        $this->assertContains('privacy_policy_version', $cols);
        $this->assertContains('privacy_consent_at', $cols);
        $this->assertContains('privacy_consent_ip', $cols);
        $this->assertContains('pii_redacted_at', $cols);

        $regColsStmt = $pdo->query("PRAGMA table_info(guest_registries)");
        $regCols = $regColsStmt !== false ? array_column($regColsStmt->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $this->assertContains('privacy_policy_version', $regCols);
        $this->assertContains('privacy_consent_at', $regCols);
        $this->assertContains('privacy_consent_ip', $regCols);
        $this->assertContains('minor_guardian_consent', $regCols);
        $this->assertContains('pii_redacted_at', $regCols);
    }

    public function testConnectThrowsExpectedPdoExceptionForInvalidHost(): void
    {
        $this->expectException(PDOException::class);

        MigrationRunner::connect([
            'host' => '127.0.0.1',
            'port' => 65432, // Non-existent MySQL port
            'dbname' => 'nonexistent_db',
            'user' => 'bad_user',
            'pass' => 'bad_pass',
        ]);
    }

    public function testMigrationRunnerBackfillsAndEncryptsLegacyPlaintextGuestRegistriesInPlace(): void
    {
        $prevEnvKey = $_ENV['APP_ENCRYPTION_KEY'] ?? null;
        $prevGetEnvKey = getenv('APP_ENCRYPTION_KEY');

        try {
            $pdo = new PDO('sqlite::memory:', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);

            MigrationRunner::run($pdo, 'memory_db');

            // Insert a legacy plaintext JSON row and an empty '[]' row
            $stmt = $pdo->prepare('
                INSERT INTO guest_registries (reservation_uid, property_id, check_in, check_out, guest_count, guests_payload)
                VALUES (:uid, :prop, :in, :out, :cnt, :payload)
            ');
            $stmt->execute([
                ':uid' => 'res_legacy_plain',
                ':prop' => '1606',
                ':in' => '2026-11-01',
                ':out' => '2026-11-05',
                ':cnt' => 1,
                ':payload' => '[{"index":1,"name":"Legacy Guest","doc_type":"Passport","doc_num":"PA77665544","age":40}]',
            ]);
            $stmt->execute([
                ':uid' => 'res_empty_redacted',
                ':prop' => '1707',
                ':in' => '2026-10-01',
                ':out' => '2026-10-05',
                ':cnt' => 1,
                ':payload' => '[]',
            ]);

            // When APP_ENCRYPTION_KEY is NOT configured, MigrationRunner skips encrypting legacy rows instead of using DEFAULT_TEST_KEY
            unset($_ENV['APP_ENCRYPTION_KEY'], $_SERVER['APP_ENCRYPTION_KEY']);
            putenv('APP_ENCRYPTION_KEY');

            $logsWithoutKey = MigrationRunner::run($pdo, 'memory_db');
            $this->assertNotContains('Encrypted 1 legacy guest_registries row(s).', $logsWithoutKey);
            $stmtPlain = $pdo->query("SELECT guests_payload FROM guest_registries WHERE reservation_uid = 'res_legacy_plain'");
            $this->assertNotFalse($stmtPlain);
            $rawStillPlain = (string) $stmtPlain->fetchColumn();
            $this->assertFalse(\OceanViewFlats\Domain\Security\PayloadEncryptor::isEncryptedEnvelope($rawStillPlain));

            // Configure APP_ENCRYPTION_KEY and run MigrationRunner again: should encrypt res_legacy_plain and skip res_empty_redacted
            $_ENV['APP_ENCRYPTION_KEY'] = 'test-migration-encryption-key-32bytes!';
            putenv('APP_ENCRYPTION_KEY=test-migration-encryption-key-32bytes!');

            $logs = MigrationRunner::run($pdo, 'memory_db');
            $this->assertContains('Encrypted 1 legacy guest_registries row(s).', $logs);

            $stmtEncrypted = $pdo->query("SELECT guests_payload FROM guest_registries WHERE reservation_uid = 'res_legacy_plain'");
            $this->assertNotFalse($stmtEncrypted);
            $rawEncrypted = (string) $stmtEncrypted->fetchColumn();
            $this->assertTrue(\OceanViewFlats\Domain\Security\PayloadEncryptor::isEncryptedEnvelope($rawEncrypted));
            $this->assertStringNotContainsString('PA77665544', $rawEncrypted);

            $decrypted = \OceanViewFlats\Domain\Security\PayloadEncryptor::decrypt($rawEncrypted);
            $this->assertCount(1, $decrypted);
            $this->assertSame('Legacy Guest', $decrypted[0]['name']);
            $this->assertSame('PA77665544', $decrypted[0]['doc_num']);

            // Empty '[]' row remains '[]'
            $stmtEmpty = $pdo->query("SELECT guests_payload FROM guest_registries WHERE reservation_uid = 'res_empty_redacted'");
            $this->assertNotFalse($stmtEmpty);
            $rawEmpty = (string) $stmtEmpty->fetchColumn();
            $this->assertSame('[]', $rawEmpty);

            // Subsequent run is idempotent and does not re-encrypt already-encrypted rows
            $logsNext = MigrationRunner::run($pdo, 'memory_db');
            $this->assertNotContains('Encrypted 1 legacy guest_registries row(s).', $logsNext);
        } finally {
            if ($prevEnvKey !== null) {
                $_ENV['APP_ENCRYPTION_KEY'] = $prevEnvKey;
            } else {
                unset($_ENV['APP_ENCRYPTION_KEY']);
            }

            if ($prevGetEnvKey !== false) {
                putenv("APP_ENCRYPTION_KEY={$prevGetEnvKey}");
            } else {
                putenv('APP_ENCRYPTION_KEY');
            }
        }
    }
}
