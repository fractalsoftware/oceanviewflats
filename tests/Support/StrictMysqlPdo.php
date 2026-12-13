<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Support;

use PDO;
use PDOException;
use PDOStatement;

/**
 * PDO test decorator that enforces MySQL native prepared-statement parameter uniqueness
 * (PDO::ATTR_EMULATE_PREPARES => false) on SQLite test connections.
 *
 * Rejects any prepared SQL statement containing duplicate named parameter placeholders
 * with a SQLSTATE[HY093] PDOException while ignoring colons inside single- and double-quoted
 * SQL string literals, double-colon operators, and SQL comments.
 */
final class StrictMysqlPdo extends PDO
{
    /**
     * Single-pass alternation stripping single-quoted literals, double-quoted literals,
     * single-line SQL comments (-- ...), and block SQL comments (/* ... *\/).
     */
    private const SQL_NON_CODE_PATTERN = "/'(?:''|\\\\.|[^'\\\\])*'|\"(?:\"\"|\\\\.|[^\"\\\\])*\"|--[^\r\n]*|\/\*.*?\*\//s";

    /**
     * Matches identifier-form named SQL parameter placeholders (e.g., :search, :_param_1)
     * while excluding double-colon syntax (e.g., ::text).
     */
    private const NAMED_PLACEHOLDER_PATTERN = '/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)/';

    /**
     * @param array<int, mixed>|null $options
     */
    public function __construct(
        string $dsn = 'sqlite::memory:',
        ?string $username = null,
        ?string $password = null,
        ?array $options = null
    ) {
        $mergedOptions = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];

        if ($options !== null) {
            foreach ($options as $attribute => $value) {
                $mergedOptions[$attribute] = $value;
            }
        }

        parent::__construct($dsn, $username, $password, $mergedOptions);
    }

    /**
     * Convenience factory for an in-memory SQLite connection with strict MySQL placeholder checks.
     *
     * @param array<int, mixed>|null $options
     */
    public static function sqliteMemory(?array $options = null): self
    {
        return new self('sqlite::memory:', null, null, $options);
    }

    /**
     * @param array<mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement
    {
        self::assertNoDuplicateNamedPlaceholders($query);

        $statement = parent::prepare($query, $options);
        if ($statement === false) {
            throw new PDOException('Failed to prepare SQL statement.');
        }

        return $statement;
    }

    /**
     * Validates that no named SQL placeholder appears more than once outside quoted literals or comments.
     *
     * @throws PDOException with SQLSTATE HY093 when a duplicate named placeholder is detected.
     */
    public static function assertNoDuplicateNamedPlaceholders(string $query): void
    {
        $stripped = preg_replace(self::SQL_NON_CODE_PATTERN, ' ', $query) ?? $query;

        preg_match_all(self::NAMED_PLACEHOLDER_PATTERN, $stripped, $matches);
        if ($matches[1] === []) {
            return;
        }

        $counts = array_count_values($matches[1]);
        foreach ($counts as $param => $count) {
            if ($count > 1) {
                $detail = "Invalid parameter number: :{$param} duplicated {$count} times";
                $exception = new PDOException("SQLSTATE[HY093]: {$detail}", 93);
                $exception->errorInfo = ['HY093', 0, $detail];

                throw $exception;
            }
        }
    }
}
