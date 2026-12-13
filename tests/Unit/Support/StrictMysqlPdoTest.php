<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Support;

use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class StrictMysqlPdoTest extends TestCase
{
    public function testRejectsDuplicateNamedPlaceholdersWithHy093(): void
    {
        $pdo = StrictMysqlPdo::sqliteMemory();
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, code TEXT)');

        try {
            $pdo->prepare('SELECT * FROM items WHERE name LIKE :search OR code LIKE :search');
            $this->fail('Expected PDOException with SQLSTATE HY093 for duplicate :search placeholder.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('HY093', $e->getMessage());
            $this->assertStringContainsString(':search', $e->getMessage());
            $this->assertIsArray($e->errorInfo);
            $this->assertSame('HY093', $e->errorInfo[0] ?? null);
        }
    }

    public function testAllowsDistinctNamedPlaceholdersAndExecutesQuery(): void
    {
        $pdo = StrictMysqlPdo::sqliteMemory();
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, code TEXT)');
        $pdo->exec("INSERT INTO items (name, code) VALUES ('Ocean Property 1606', 'OVF-1606')");

        $stmt = $pdo->prepare('SELECT * FROM items WHERE name LIKE :search_name OR code LIKE :search_code');
        $stmt->execute([
            ':search_name' => '%1606%',
            ':search_code' => '%1606%',
        ]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame('OVF-1606', $rows[0]['code']);
    }

    public function testIgnoresColonsInsideSingleAndDoubleQuotedLiterals(): void
    {
        $pdo = StrictMysqlPdo::sqliteMemory();
        $pdo->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, created_at TEXT, note TEXT)');
        $pdo->exec("INSERT INTO events (created_at, note) VALUES ('2026-10-01 12:30:00', 'status: :search and :search')");

        $stmt = $pdo->prepare(
            "SELECT * FROM events
             WHERE created_at >= '2026-10-01 00:00:00'
               AND created_at <= \"2026-10-01 23:59:59\"
               AND note != 'literal :foo :foo'
               AND note != \"literal :bar :bar\"
               AND note LIKE :search"
        );
        $stmt->execute([':search' => '%:search%']);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll();
        $this->assertCount(1, $rows);
    }

    public function testHandlesEscapedAndMixedQuotesWithoutDesynchronizing(): void
    {
        $pdo = StrictMysqlPdo::sqliteMemory();
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');

        // Cross-quoted and SQL-escaped literals containing duplicate :foo tokens must NOT trigger false positives
        $stmt = $pdo->prepare(
            "SELECT * FROM notes
             WHERE body != 'don\"t :foo :foo'
               AND body != 'it''s :foo :foo'
               AND body != \"she's :bar :bar\"
               AND body != \"doubled \"\" :baz :baz\"
               AND body = :foo"
        );
        $stmt->execute([':foo' => 'ok']);
        $this->assertSame([], $stmt->fetchAll());

        // MySQL backslash-escaped quotes inside literals are also stripped cleanly
        StrictMysqlPdo::assertNoDuplicateNamedPlaceholders(
            "SELECT * FROM notes WHERE body != 'escaped \\' :foo :foo' AND body != \"escaped \\\" :bar :bar\" AND body = :foo"
        );

        // Real duplicate named placeholder after mixed-quote literal MUST still be rejected
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('HY093');
        $pdo->prepare("SELECT * FROM notes WHERE body != 'don\"t :foo' AND (body = :dup OR body LIKE :dup)");
    }

    public function testIgnoresDoubleColonSyntaxAndSqlComments(): void
    {
        StrictMysqlPdo::assertNoDuplicateNamedPlaceholders(
            "SELECT val::text, other::text -- :search :search\nFROM t /* :search :search */ WHERE a = :search"
        );
        $this->addToAssertionCount(1);
    }

    public function testPreservesNativePdoTransactionsAndAttributes(): void
    {
        $pdo = StrictMysqlPdo::sqliteMemory();
        $pdo->exec('CREATE TABLE ledger (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT)');

        $this->assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        $this->assertSame(PDO::FETCH_ASSOC, $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
        $this->assertFalse($pdo->inTransaction());

        $this->assertTrue($pdo->beginTransaction());
        $this->assertTrue($pdo->inTransaction());
        $pdo->exec("INSERT INTO ledger (label) VALUES ('entry-1')");
        $this->assertSame('1', $pdo->lastInsertId());
        $this->assertTrue($pdo->commit());
        $this->assertFalse($pdo->inTransaction());

        $this->assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO ledger (label) VALUES ('rolled-back')");
        $this->assertTrue($pdo->rollBack());
        $this->assertFalse($pdo->inTransaction());

        $queryStmt = $pdo->query('SELECT COUNT(*) FROM ledger');
        $this->assertNotFalse($queryStmt);
        $this->assertSame(1, (int) $queryStmt->fetchColumn());

        $this->assertTrue($pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_NATURAL));
        $this->assertSame(PDO::CASE_NATURAL, $pdo->getAttribute(PDO::ATTR_CASE));
    }
}
