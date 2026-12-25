<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Shared PHPUnit assertions verifying Apache mod_rewrite early-deny (403 [F,L])
 * scanner/VCS/CMS blocking rules, /.well-known/ AutoSSL exemptions, and strict
 * rule ordering across public/.htaccess, public/api/.htaccess, and admin/public/.htaccess.
 *
 * @phpstan-type RewriteCond array{variable: string, pattern: string, flags: list<string>}
 * @phpstan-type RewriteStanza array{
 *     conditions: list<RewriteCond>,
 *     pattern: string,
 *     target: string,
 *     flags: list<string>,
 *     offset: int
 * }
 */
final class HtaccessEarlyDenyAssertions
{
    /**
     * Relative scanner probe paths that must be denied with HTTP 403 [F,L]
     * across all Apache webroots and subdirectories.
     *
     * @return list<string>
     */
    public static function blockedRelativeProbePaths(): array
    {
        return [
            // VCS & cloud-config hidden directories at root and nested depths
            '.git',
            '.git/',
            '.git/config',
            '.git/HEAD',
            'nested/.git/config',
            'a/b/.git',
            '.GIT/config',
            '.svn',
            '.svn/entries',
            'nested/.svn/wc.db',
            '.hg',
            '.hg/requires',
            'nested/.hg/dirstate',
            '.bzr',
            '.bzr/branch-format',
            'nested/.bzr/README',
            '.aws',
            '.aws/credentials',
            'nested/.aws/config',

            // .env* files at root and nested depths
            '.env',
            '.env.local',
            '.env.production',
            '.env.bak',
            '.env-prod',
            '.env_backup',
            '.envrc',
            'nested/.env',
            'nested/.env.production.local',
            '.ENV',

            // Non-existent CMS & exploit scanner probes at root and nested depths
            'wp-login.php',
            'blog/wp-login.php',
            'WP-LOGIN.PHP',
            'wp-admin',
            'wp-admin/',
            'wp-admin/install.php',
            'wordpress/wp-admin/setup-config.php',
            'wp-content',
            'wp-content/',
            'wp-content/plugins/akismet/akismet.php',
            'blog/wp-content/uploads/shell.php',
            'wp-includes',
            'wp-includes/',
            'wp-includes/wlwmanifest.xml',
            'xmlrpc.php',
            'blog/xmlrpc.php',
            'XMLRPC.PHP',
            'phpmyadmin',
            'phpmyadmin/',
            'phpMyAdmin/index.php',
            'db/phpMyAdmin/setup/',
        ];
    }

    public static function extractRewriteBlock(string $relativePath, string $htaccessContent): string
    {
        $matched = preg_match('/<IfModule\s+mod_rewrite\.c>(.*?)<\/IfModule>/is', $htaccessContent, $matches);
        Assert::assertSame(1, $matched, "{$relativePath} must contain a <IfModule mod_rewrite.c> block.");

        return $matches[1];
    }

    /**
     * Parses RewriteCond + RewriteRule stanzas inside a <IfModule mod_rewrite.c> block in declaration order.
     *
     * @return list<RewriteStanza>
     */
    public static function parseRewriteStanzas(string $rewriteBlock): array
    {
        $stanzas = [];
        $pendingConditions = [];
        $offset = 0;

        foreach (preg_split('/\R/', $rewriteBlock) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                $offset += strlen($line) + 1;
                continue;
            }

            if (preg_match('/^RewriteCond\s+(\S+)\s+(\S+)(?:\s+\[([^\]]+)\])?$/i', $trimmed, $condMatch) === 1) {
                $flags = isset($condMatch[3])
                    ? array_values(array_filter(array_map(
                        static fn (string $flag): string => strtoupper(trim($flag)),
                        explode(',', $condMatch[3])
                    )))
                    : [];

                $pendingConditions[] = [
                    'variable' => $condMatch[1],
                    'pattern' => $condMatch[2],
                    'flags' => $flags,
                ];
                $offset += strlen($line) + 1;
                continue;
            }

            if (preg_match('/^RewriteRule\s+(\S+)\s+(\S+)(?:\s+\[([^\]]+)\])?$/i', $trimmed, $ruleMatch) === 1) {
                $flags = isset($ruleMatch[3])
                    ? array_values(array_filter(array_map(
                        static fn (string $flag): string => strtoupper(trim($flag)),
                        explode(',', $ruleMatch[3])
                    )))
                    : [];

                $stanzas[] = [
                    'conditions' => $pendingConditions,
                    'pattern' => $ruleMatch[1],
                    'target' => $ruleMatch[2],
                    'flags' => $flags,
                    'offset' => $offset,
                ];
                $pendingConditions = [];
            }

            $offset += strlen($line) + 1;
        }

        return $stanzas;
    }

    /**
     * Asserts that an .htaccess file defines ordered mod_rewrite early-deny [F,L] rules
     * blocking all VCS/hidden-directory/.env* and CMS/exploit probes, explicitly exempting
     * /.well-known/ for cPanel AutoSSL, allowing all legitimate URIs, and executing strictly
     * before any subsequent redirect or front-controller rule at $mustPrecedeOffset.
     *
     * @param list<string> $allowedUris Full request URIs (starting with "/") that must not be blocked.
     */
    public static function assertEarlyDenyContract(
        string $relativePath,
        string $htaccessContent,
        string $dirPrefix,
        array $allowedUris,
        ?int $mustPrecedeOffset = null,
        string $mustPrecedeLabel = ''
    ): void {
        $rewriteBlock = self::extractRewriteBlock($relativePath, $htaccessContent);

        Assert::assertMatchesRegularExpression(
            '/^\s*RewriteEngine\s+On\s*$/im',
            $rewriteBlock,
            "{$relativePath} must enable RewriteEngine On."
        );

        $stanzas = self::parseRewriteStanzas($rewriteBlock);
        Assert::assertNotEmpty($stanzas, "{$relativePath} must declare RewriteRule stanzas.");

        $multipartStanza = null;
        $pathEarlyDenyStanzas = [];

        foreach ($stanzas as $stanza) {
            if ($stanza['target'] !== '-' || !in_array('F', $stanza['flags'], true) || !in_array('L', $stanza['flags'], true)) {
                continue;
            }

            $isMultipartRule = false;
            foreach ($stanza['conditions'] as $cond) {
                if (strcasecmp($cond['variable'], '%{CONTENT_TYPE}') === 0) {
                    $isMultipartRule = true;
                    break;
                }
            }

            if ($isMultipartRule) {
                $multipartStanza = $stanza;
            } else {
                $pathEarlyDenyStanzas[] = $stanza;
            }
        }

        Assert::assertNotNull(
            $multipartStanza,
            "{$relativePath} must retain multipart/form-data [F,L] hardening rule."
        );
        Assert::assertGreaterThanOrEqual(
            2,
            count($pathEarlyDenyStanzas),
            "{$relativePath} must declare path-based early-deny [F,L] rules for VCS/hidden dirs and CMS probes."
        );

        foreach ($pathEarlyDenyStanzas as $stanza) {
            Assert::assertContains(
                'NC',
                $stanza['flags'],
                "{$relativePath} early-deny rule '{$stanza['pattern']}' must use [NC,F,L] for case-insensitive probe matching."
            );

            Assert::assertGreaterThan(
                $multipartStanza['offset'],
                $stanza['offset'],
                "{$relativePath} path early-deny rule '{$stanza['pattern']}' must appear after multipart hardening."
            );

            if ($mustPrecedeOffset !== null) {
                Assert::assertLessThan(
                    $mustPrecedeOffset,
                    $stanza['offset'],
                    "{$relativePath} early-deny rule '{$stanza['pattern']}' must appear strictly BEFORE {$mustPrecedeLabel}."
                );
            }

            $hasWellKnownExemption = false;
            foreach ($stanza['conditions'] as $cond) {
                if (
                    strcasecmp($cond['variable'], '%{REQUEST_URI}') === 0
                    && str_starts_with($cond['pattern'], '!^/\\.well-known')
                ) {
                    $hasWellKnownExemption = true;
                    break;
                }
            }

            Assert::assertTrue(
                $hasWellKnownExemption,
                "{$relativePath} early-deny rule '{$stanza['pattern']}' must explicitly exempt /.well-known/ via RewriteCond %{REQUEST_URI}."
            );
        }

        $normalizedPrefix = '/' . trim($dirPrefix, '/');
        if ($normalizedPrefix !== '/') {
            $normalizedPrefix .= '/';
        }

        foreach (self::blockedRelativeProbePaths() as $probeRelativePath) {
            $fullUri = $normalizedPrefix . ltrim($probeRelativePath, '/');
            Assert::assertTrue(
                self::isDeniedByEarlyRules($pathEarlyDenyStanzas, $fullUri, $normalizedPrefix),
                "{$relativePath} must deny scanner probe URI '{$fullUri}' with HTTP 403 [F,L]."
            );
        }

        foreach ($allowedUris as $allowedUri) {
            Assert::assertFalse(
                self::isDeniedByEarlyRules($pathEarlyDenyStanzas, $allowedUri, $normalizedPrefix),
                "{$relativePath} must allow legitimate URI '{$allowedUri}' without a false-positive 403."
            );
        }

        // Verify /.well-known/ exemption explicitly prevents 403 even on nested ACME/AutoSSL paths
        if ($normalizedPrefix === '/') {
            foreach ([
                '/.well-known/acme-challenge/sample',
                '/.well-known/pki-validation/sample.txt',
                '/.WELL-KNOWN/acme-challenge/sample',
                '/.well-known/acme-challenge/.env',
            ] as $autoSslUri) {
                Assert::assertFalse(
                    self::isDeniedByEarlyRules($pathEarlyDenyStanzas, $autoSslUri, $normalizedPrefix),
                    "{$relativePath} must explicitly exempt AutoSSL URI '{$autoSslUri}' from early-deny rules."
                );
            }
        }
    }

    /**
     * Simulates Apache per-directory mod_rewrite evaluation for path-based [F,L] early-deny stanzas.
     *
     * @param list<RewriteStanza> $earlyDenyStanzas
     */
    private static function isDeniedByEarlyRules(
        array $earlyDenyStanzas,
        string $fullRequestUri,
        string $normalizedPrefix
    ): bool {
        $relativePath = str_starts_with($fullRequestUri, $normalizedPrefix)
            ? substr($fullRequestUri, strlen($normalizedPrefix))
            : ltrim($fullRequestUri, '/');

        foreach ($earlyDenyStanzas as $stanza) {
            $ruleModifier = in_array('NC', $stanza['flags'], true) ? 'i' : '';
            $ruleRegex = '~' . str_replace('~', '\~', $stanza['pattern']) . '~' . $ruleModifier;

            $ruleMatched = preg_match($ruleRegex, $relativePath);
            Assert::assertNotFalse($ruleMatched, "Invalid RewriteRule PCRE pattern: {$stanza['pattern']}");
            if ($ruleMatched !== 1) {
                continue;
            }

            $allConditionsPass = true;
            foreach ($stanza['conditions'] as $cond) {
                if (strcasecmp($cond['variable'], '%{REQUEST_URI}') !== 0) {
                    continue;
                }

                $negated = str_starts_with($cond['pattern'], '!');
                $condPattern = $negated ? substr($cond['pattern'], 1) : $cond['pattern'];
                $condModifier = in_array('NC', $cond['flags'], true) ? 'i' : '';
                $condRegex = '~' . str_replace('~', '\~', $condPattern) . '~' . $condModifier;

                $condMatched = preg_match($condRegex, $fullRequestUri);
                Assert::assertNotFalse($condMatched, "Invalid RewriteCond PCRE pattern: {$cond['pattern']}");
                $passed = $negated ? ($condMatched === 0) : ($condMatched === 1);

                if (!$passed) {
                    $allConditionsPass = false;
                    break;
                }
            }

            if ($allConditionsPass) {
                return true;
            }
        }

        return false;
    }
}
