<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Support;

use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;

final class AdminDatabaseTestHelper
{
    /**
     * Creates an in-memory SQLite database wrapped in StrictMysqlPdo and initialized
     * with all authoritative tables matching scripts/schema.sql.
     */
    public static function createDatabase(): PDO
    {
        $pdo = StrictMysqlPdo::sqliteMemory();

        self::initializeSchema($pdo);

        return $pdo;
    }

    /**
     * Creates an in-memory SQLite database initialized with all authoritative tables
     * and seeds a default admin user (id: 1, name: 'Manuel Admin', email: 'admin@oceanviewflats.com').
     */
    public static function createDatabaseWithDefaultAdmin(): PDO
    {
        $pdo = self::createDatabase();
        self::seedDefaultAdmin($pdo);

        return $pdo;
    }

    public static function initializeSchema(PDO $pdo): void
    {
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS admin_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL DEFAULT "",
                name TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT "admin",
                is_active INTEGER NOT NULL DEFAULT 1,
                failed_login_attempts INTEGER NOT NULL DEFAULT 0,
                locked_until TEXT DEFAULT NULL,
                last_login_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS admin_audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER DEFAULT NULL,
                action TEXT NOT NULL,
                entity_type TEXT NOT NULL,
                entity_id TEXT NOT NULL,
                payload_before TEXT DEFAULT NULL,
                payload_after TEXT DEFAULT NULL,
                ip_address TEXT NOT NULL DEFAULT "",
                user_agent TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS reservations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT NOT NULL UNIQUE,
                property_id TEXT NOT NULL,
                guest_name TEXT NOT NULL,
                guest_email TEXT NOT NULL,
                guest_phone TEXT NOT NULL,
                check_in TEXT NOT NULL,
                check_out TEXT NOT NULL,
                total_price NUMERIC NOT NULL,
                refunded_amount NUMERIC NOT NULL DEFAULT 0.00,
                source TEXT NOT NULL DEFAULT "web",
                external_confirmation_code TEXT DEFAULT NULL,
                channel_block_uid TEXT DEFAULT NULL,
                mercadopago_preference_id TEXT DEFAULT NULL,
                mercadopago_payment_id TEXT DEFAULT NULL,
                payment_status TEXT DEFAULT NULL,
                payment_method_id TEXT DEFAULT NULL,
                payment_detail TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT "pending_payment",
                lang TEXT NOT NULL DEFAULT "en",
                registry_completed INTEGER NOT NULL DEFAULT 0,
                registry_completed_at TEXT DEFAULT NULL,
                door_code TEXT DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                max_guests INTEGER NOT NULL DEFAULT 6,
                privacy_policy_version TEXT DEFAULT NULL,
                privacy_consent_at TEXT DEFAULT NULL,
                privacy_consent_ip TEXT DEFAULT NULL,
                pii_redacted_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS guest_registries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT NOT NULL,
                property_id TEXT NOT NULL,
                check_in TEXT NOT NULL,
                check_out TEXT NOT NULL,
                guest_count INTEGER NOT NULL DEFAULT 1,
                guests_payload TEXT NOT NULL,
                car_plates TEXT DEFAULT NULL,
                car_model TEXT DEFAULT NULL,
                ip_address TEXT DEFAULT NULL,
                privacy_policy_version TEXT DEFAULT NULL,
                privacy_consent_at TEXT DEFAULT NULL,
                privacy_consent_ip TEXT DEFAULT NULL,
                minor_guardian_consent INTEGER NOT NULL DEFAULT 0,
                pii_redacted_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS reservation_refunds (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT NOT NULL,
                mercadopago_refund_id TEXT DEFAULT NULL UNIQUE,
                mercadopago_payment_id TEXT NOT NULL DEFAULT "offline",
                amount NUMERIC NOT NULL,
                status TEXT NOT NULL DEFAULT "approved",
                reason TEXT DEFAULT NULL,
                source TEXT NOT NULL DEFAULT "admin_pms",
                admin_user_id INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS property_rates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                property_id TEXT NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                season_name TEXT NOT NULL,
                price_per_night REAL NOT NULL,
                min_stay INTEGER NOT NULL DEFAULT 2,
                cleaning_fee REAL NOT NULL DEFAULT 0.0,
                resort_fee REAL NOT NULL DEFAULT 0.0,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS calendar_blocks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                property_id TEXT NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                reason TEXT NOT NULL,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS payment_idempotency (
                idempotency_key TEXT PRIMARY KEY,
                payment_id TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS condominium_clearances (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT UNIQUE NOT NULL,
                property_id TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT "pending",
                clearance_number TEXT DEFAULT NULL,
                error_message TEXT DEFAULT NULL,
                request_payload TEXT DEFAULT NULL,
                attempts INTEGER DEFAULT 0,
                last_attempt_at TEXT DEFAULT NULL,
                synced_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS operational_alert_dismissals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                alert_id TEXT NOT NULL UNIQUE,
                alert_type TEXT NOT NULL,
                property_id TEXT NOT NULL,
                reservation_uid TEXT DEFAULT NULL,
                dismissed_by INTEGER DEFAULT NULL,
                dismissed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS operational_expenses (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                expense_uid TEXT NOT NULL UNIQUE,
                property_id TEXT NOT NULL,
                category TEXT NOT NULL,
                title TEXT NOT NULL,
                amount NUMERIC NOT NULL,
                expense_date TEXT NOT NULL,
                vendor_name TEXT DEFAULT NULL,
                reference_code TEXT DEFAULT NULL,
                reservation_uid TEXT DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (created_by) REFERENCES admin_users (id) ON DELETE SET NULL
            );
            CREATE INDEX IF NOT EXISTS idx_oe_property_date ON operational_expenses (property_id, expense_date);
            CREATE INDEX IF NOT EXISTS idx_oe_expense_date ON operational_expenses (expense_date);
            CREATE INDEX IF NOT EXISTS idx_oe_category ON operational_expenses (category);
            CREATE INDEX IF NOT EXISTS idx_oe_reservation_uid ON operational_expenses (reservation_uid);
            CREATE INDEX IF NOT EXISTS idx_oe_created_by ON operational_expenses (created_by);

            CREATE TABLE IF NOT EXISTS parafiscal_settlements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                settlement_uid TEXT NOT NULL UNIQUE,
                property_id TEXT NOT NULL,
                rnt_number TEXT NOT NULL,
                period_key TEXT NOT NULL,
                period_start TEXT NOT NULL,
                period_end TEXT NOT NULL,
                due_date TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT "pending",
                settled_taxable_base NUMERIC DEFAULT NULL,
                settled_calculated_amount NUMERIC DEFAULT NULL,
                settled_amount NUMERIC DEFAULT NULL,
                payment_date TEXT DEFAULT NULL,
                reference_code TEXT DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                operational_expense_id INTEGER DEFAULT NULL,
                settled_by INTEGER DEFAULT NULL,
                settled_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (property_id, period_key),
                FOREIGN KEY (operational_expense_id) REFERENCES operational_expenses (id) ON DELETE SET NULL,
                FOREIGN KEY (settled_by) REFERENCES admin_users (id) ON DELETE SET NULL
            );
            CREATE UNIQUE INDEX IF NOT EXISTS uniq_pfs_property_period ON parafiscal_settlements (property_id, period_key);
            CREATE INDEX IF NOT EXISTS idx_pfs_status ON parafiscal_settlements (status);
            CREATE INDEX IF NOT EXISTS idx_pfs_due_date ON parafiscal_settlements (due_date);
            CREATE INDEX IF NOT EXISTS idx_pfs_expense_id ON parafiscal_settlements (operational_expense_id);
            CREATE INDEX IF NOT EXISTS idx_pfs_settled_by ON parafiscal_settlements (settled_by);

            CREATE TABLE IF NOT EXISTS admin_notification_preferences (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER NOT NULL,
                category TEXT NOT NULL,
                is_enabled INTEGER NOT NULL DEFAULT 1,
                updated_by INTEGER DEFAULT NULL,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (admin_user_id, category),
                FOREIGN KEY (admin_user_id) REFERENCES admin_users (id) ON DELETE CASCADE,
                FOREIGN KEY (updated_by) REFERENCES admin_users (id) ON DELETE SET NULL
            );
            CREATE UNIQUE INDEX IF NOT EXISTS uniq_anp_user_category ON admin_notification_preferences (admin_user_id, category);
            CREATE INDEX IF NOT EXISTS idx_anp_category ON admin_notification_preferences (category);
            CREATE INDEX IF NOT EXISTS idx_anp_updated_by ON admin_notification_preferences (updated_by);

            CREATE TABLE IF NOT EXISTS admin_notification_deliveries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                dedupe_key TEXT NOT NULL,
                recipient_scope TEXT NOT NULL,
                category TEXT NOT NULL,
                event_type TEXT NOT NULL,
                recipient_user_id INTEGER DEFAULT NULL,
                recipient_email_masked TEXT NOT NULL,
                subject TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT "sent",
                error_message TEXT DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (dedupe_key, recipient_scope),
                FOREIGN KEY (recipient_user_id) REFERENCES admin_users (id) ON DELETE SET NULL
            );
            CREATE UNIQUE INDEX IF NOT EXISTS uniq_and_dedupe_recipient ON admin_notification_deliveries (dedupe_key, recipient_scope);
            CREATE INDEX IF NOT EXISTS idx_and_category_created ON admin_notification_deliveries (category, created_at);
            CREATE INDEX IF NOT EXISTS idx_and_event_created ON admin_notification_deliveries (event_type, created_at);
            CREATE INDEX IF NOT EXISTS idx_and_recipient_user ON admin_notification_deliveries (recipient_user_id);
            CREATE INDEX IF NOT EXISTS idx_and_status_created ON admin_notification_deliveries (status, created_at);
        ');
    }

    public static function seedDefaultAdmin(PDO $pdo): void
    {
        $stmt = $pdo->prepare('
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES (1, :email, :hash, :name, :role, 1)
            ON CONFLICT(id) DO UPDATE SET email = :email_update, name = :name_update
        ');
        $stmt->execute([
            ':email' => 'admin@oceanviewflats.com',
            ':hash' => password_hash('secret123', PASSWORD_DEFAULT),
            ':name' => 'Manuel Admin',
            ':role' => 'admin',
            ':email_update' => 'admin@oceanviewflats.com',
            ':name_update' => 'Manuel Admin',
        ]);
    }
}
