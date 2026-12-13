<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Support;

use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDOException;
use PHPUnit\Framework\TestCase;

final class AdminDatabaseTestHelperTest extends TestCase
{
    public function testCreateDatabaseReturnsStrictMysqlPdoAndRejectsDuplicateNamedPlaceholders(): void
    {
        $pdo = AdminDatabaseTestHelper::createDatabase();

        $this->assertInstanceOf(StrictMysqlPdo::class, $pdo);

        try {
            $pdo->prepare('SELECT * FROM reservations WHERE guest_name LIKE :search OR guest_email LIKE :search');
            $this->fail('Expected StrictMysqlPdo to throw HY093 PDOException for duplicate named placeholders.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('HY093', $exception->getMessage());
            $this->assertSame('HY093', $exception->errorInfo[0] ?? null);
        }
    }

    public function testCreateDatabaseWithDefaultAdminReturnsStrictMysqlPdoAndSupportsStrictUpsert(): void
    {
        $pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();

        $this->assertInstanceOf(StrictMysqlPdo::class, $pdo);

        // Re-seeding exercises the ON CONFLICT(id) DO UPDATE upsert under strict placeholder checks
        AdminDatabaseTestHelper::seedDefaultAdmin($pdo);

        $stmt = $pdo->query('SELECT id, email, name, role FROM admin_users WHERE id = 1');
        $this->assertNotFalse($stmt);
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('admin@oceanviewflats.com', $row['email']);
        $this->assertSame('Manuel Admin', $row['name']);

        try {
            $pdo->prepare('SELECT * FROM admin_users WHERE email = :val OR name = :val');
            $this->fail('Expected StrictMysqlPdo to throw HY093 PDOException for duplicate named placeholders.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('HY093', $exception->getMessage());
            $this->assertSame('HY093', $exception->errorInfo[0] ?? null);
        }
    }
}
