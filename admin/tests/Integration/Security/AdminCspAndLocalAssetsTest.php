<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration\Security;

use OceanViewFlats\Admin\Http\Response;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Security regression tests for Issue #271:
 * - Local bundling of Admin Console Tailwind CSS + pinned HTMX + extracted admin.js
 * - Zero inline <script> blocks, zero inline on* event handlers, and zero third-party CDN tags
 * - Enforcing strict CSP on Admin Console and Report-Only CSP rollout on public site
 */
final class AdminCspAndLocalAssetsTest extends TestCase
{
    private string $rootDir;
    private string $adminDir;

    protected function setUp(): void
    {
        $this->rootDir = dirname(__DIR__, 4);
        $this->adminDir = $this->rootDir . '/admin';
    }

    public function testLocalAdminAssetsExistAndVendorPinnedHtmx(): void
    {
        $adminCssPath = $this->adminDir . '/public/assets/admin.css';
        $htmxPath = $this->adminDir . '/public/assets/htmx.min.js';
        $calendarSelectionJsPath = $this->adminDir . '/public/assets/calendar-selection.js';
        $avatarGeneratorPath = $this->adminDir . '/public/assets/random-avatar-generator.js';
        $adminJsPath = $this->adminDir . '/public/assets/admin.js';

        $this->assertFileExists($adminCssPath);
        $this->assertFileExists($htmxPath);
        $this->assertFileExists($calendarSelectionJsPath);
        $this->assertFileExists($avatarGeneratorPath);
        $this->assertFileExists($adminJsPath);

        $adminCss = (string) file_get_contents($adminCssPath);
        $htmxJs = (string) file_get_contents($htmxPath);
        $calendarSelectionJs = (string) file_get_contents($calendarSelectionJsPath);
        $avatarGeneratorJs = (string) file_get_contents($avatarGeneratorPath);
        $adminJs = (string) file_get_contents($adminJsPath);
        $this->assertNotEmpty($calendarSelectionJs, 'calendar-selection.js must not be empty.');

        $this->assertNotEmpty($adminCss, 'Compiled Admin Tailwind CSS must not be empty.');
        $this->assertStringContainsString('.htmx-indicator', $adminCss);
        $this->assertStringContainsString('@keyframes progress-shimmer', $adminCss);

        // Domain presenter classes (ExpenseCategory, ParafiscalPeriod, HeatmapCellPresenter in src/Domain/)
        foreach ([
            'bg-sky-50',
            'text-sky-700',
            'bg-sky-500',
            'bg-orange-500',
            'text-orange-700',
            'bg-teal-500',
            'text-teal-700',
            'border-rose-700',
            'ring-amber-400',
        ] as $domainClass) {
            $this->assertStringContainsString(
                '.' . $domainClass,
                $adminCss,
                "Compiled admin.css must include domain presenter utility class '{$domainClass}' from src/Domain/."
            );
        }

        $packageJson = json_decode((string) file_get_contents($this->rootDir . '/package.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($packageJson);
        $devDependencies = $packageJson['devDependencies'] ?? null;
        $this->assertIsArray($devDependencies);
        $pinnedHtmxVersion = $devDependencies['htmx.org'] ?? null;
        $this->assertIsString($pinnedHtmxVersion);
        $this->assertMatchesRegularExpression(
            '/^\d+\.\d+\.\d+$/',
            $pinnedHtmxVersion,
            'htmx.org in package.json must be pinned to an exact semver version.'
        );
        $this->assertStringContainsString(
            'version:"' . $pinnedHtmxVersion . '"',
            $htmxJs,
            "Vendored htmx.min.js must match the pinned version ({$pinnedHtmxVersion}) in package.json."
        );

        $pinnedAvatarVersion = $devDependencies['@fractalsoftware/random-avatar-generator'] ?? null;
        $this->assertIsString($pinnedAvatarVersion);
        $this->assertMatchesRegularExpression(
            '/^\d+\.\d+\.\d+$/',
            $pinnedAvatarVersion,
            '@fractalsoftware/random-avatar-generator in package.json must be pinned to an exact semver version.'
        );
        $this->assertSame(
            '1.0.11',
            $pinnedAvatarVersion,
            '@fractalsoftware/random-avatar-generator must be pinned to exact version 1.0.11.'
        );

        $packageLock = json_decode((string) file_get_contents($this->rootDir . '/package-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($packageLock);
        $lockPackages = $packageLock['packages'] ?? null;
        $this->assertIsArray($lockPackages);
        $avatarLockEntry = $lockPackages['node_modules/@fractalsoftware/random-avatar-generator'] ?? null;
        $this->assertIsArray($avatarLockEntry);
        $this->assertSame(
            $pinnedAvatarVersion,
            $avatarLockEntry['version'] ?? null,
            'package-lock.json resolved version for @fractalsoftware/random-avatar-generator must match package.json.'
        );

        $this->assertNotEmpty($avatarGeneratorJs, 'Vendored random-avatar-generator.js must not be empty.');
        $this->assertStringContainsString('randomAvatarGenerator', $avatarGeneratorJs);
        $this->assertStringContainsString('getAvatarFromData', $avatarGeneratorJs);

        $nodeModulesAvatarPath = $this->rootDir . '/node_modules/@fractalsoftware/random-avatar-generator/dist/random-avatar-generator.js';
        if (is_file($nodeModulesAvatarPath)) {
            $this->assertSame(
                (string) file_get_contents($nodeModulesAvatarPath),
                $avatarGeneratorJs,
                'Vendored admin/public/assets/random-avatar-generator.js must match node_modules UMD bundle byte-for-byte.'
            );
        }

        $this->assertNotEmpty($adminJs, 'Extracted admin.js must not be empty.');
        $this->assertMatchesRegularExpression(
            '/document\.addEventListener\(\s*"change"[\s\S]+?true,\s*\);/',
            $adminJs,
            'admin.js must register capture-phase change listener so dependent inputs mutate before HTMX serializes requests.'
        );
        $this->assertMatchesRegularExpression(
            '/document\.addEventListener\(\s*"click"[\s\S]+?true,\s*\);/',
            $adminJs,
            'admin.js must register capture-phase click listener so pre-HTMX state mutations run before hx-get dispatch.'
        );
    }

    public function testLayoutUsesLocalAssetsOnlyAndStrictHtmxConfig(): void
    {
        $layout = (string) file_get_contents($this->adminDir . '/src/Views/layout.php');

        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/admin.css">', $layout);
        $this->assertStringContainsString('<script src="/assets/htmx.min.js"></script>', $layout);
        $this->assertStringContainsString('<script src="/assets/random-avatar-generator.js"></script>', $layout);
        $this->assertStringContainsString('<script src="/assets/calendar-selection.js"></script>', $layout);
        $this->assertStringContainsString('<script src="/assets/admin.js"></script>', $layout);
        $avatarScriptPos = strpos($layout, '<script src="/assets/random-avatar-generator.js"></script>');
        $adminScriptPos = strpos($layout, '<script src="/assets/admin.js"></script>');
        $this->assertIsInt($avatarScriptPos);
        $this->assertIsInt($adminScriptPos);
        $this->assertLessThan(
            $adminScriptPos,
            $avatarScriptPos,
            'Vendored random-avatar-generator.js must load before admin.js so avatar slots hydrate reliably.'
        );
        $this->assertStringContainsString('"allowEval": false', $layout);
        $this->assertStringContainsString('"allowScriptTags": false', $layout);
        $this->assertStringContainsString('"includeIndicatorStyles": false', $layout);

        $this->assertStringNotContainsString('cdn.tailwindcss.com', $layout);
        $this->assertStringNotContainsString('unpkg.com', $layout);
        $this->assertStringNotContainsString('<style>', $layout);
    }

    public function testAdminViewsControllersAndSetupContainNoInlineScriptsOrHandlersOrThirdPartyCdns(): void
    {
        $filesToScan = [
            $this->adminDir . '/public/setup.php',
        ];

        foreach ([$this->adminDir . '/src/Views', $this->adminDir . '/src/Controller'] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $filesToScan[] = $file->getPathname();
                }
            }
        }

        $this->assertGreaterThan(
            10,
            count($filesToScan),
            'Expected to scan setup.php plus all Admin Console views and controllers.'
        );

        foreach ($filesToScan as $filePath) {
            $relative = str_replace($this->rootDir . '/', '', $filePath);
            $content = (string) file_get_contents($filePath);

            // 1. No inline <script> blocks (only external /assets/*.js allowed in layout.php)
            preg_match_all('/<script\b[^>]*>/i', $content, $scriptMatches);
            foreach ($scriptMatches[0] as $scriptTag) {
                $this->assertMatchesRegularExpression(
                    '/^<script\s+src="\/assets\/(?:htmx\.min|calendar-selection|random-avatar-generator|admin)\.js"><\/script>$|^<script\s+src="\/assets\/(?:htmx\.min|calendar-selection|random-avatar-generator|admin)\.js">$/i',
                    $scriptTag,
                    "{$relative} contains a disallowed <script> tag: {$scriptTag}"
                );
            }

            // 2. No inline DOM event handler attributes (onclick=, onchange=, oninput=, onsubmit=, etc.)
            $this->assertDoesNotMatchRegularExpression(
                '/\bon(?:click|dblclick|change|input|submit|keydown|keyup|keypress|focus|blur|load|error|mouseover|mouseout|mouseenter|mouseleave)\s*=/i',
                $content,
                "{$relative} must not contain inline DOM event handler attributes (blocked by strict script-src 'self' CSP)."
            );

            // 3. No third-party CDN or external font URLs
            $this->assertDoesNotMatchRegularExpression(
                '/https?:\/\/(?:cdn\.tailwindcss\.com|unpkg\.com|fonts\.googleapis\.com|fonts\.gstatic\.com|cdn\.jsdelivr\.net|cdnjs\.cloudflare\.com)/i',
                $content,
                "{$relative} must not reference third-party CDN origins."
            );
        }
    }

    public function testAdminAndPublicHtaccessCspDirectivesAreConfigured(): void
    {
        $adminHtaccess = (string) file_get_contents($this->adminDir . '/public/.htaccess');
        $publicHtaccess = (string) file_get_contents($this->rootDir . '/public/.htaccess');

        // Admin Console enforces strict CSP without 'unsafe-inline' or 'unsafe-eval' in script-src
        $quotedAdminCsp = preg_quote(Response::CONTENT_SECURITY_POLICY, '/');
        $this->assertMatchesRegularExpression(
            '/Header\s+always\s+set\s+Content-Security-Policy\s+"' . $quotedAdminCsp . '"/',
            $adminHtaccess
        );
        $this->assertMatchesRegularExpression('/^\s*Header\s+unset\s+Content-Security-Policy\s*$/m', $adminHtaccess);

        // Public site stages Report-Only CSP with validated Mercado Pago, Matomo, Google Fonts, and FX origins
        $this->assertMatchesRegularExpression(
            '/Header\s+always\s+set\s+Content-Security-Policy-Report-Only\s+"[^"]+"/',
            $publicHtaccess
        );
        foreach ([
            'https://sdk.mercadopago.com',
            'https://api.mercadopago.com',
            'https://api-static.mercadopago.com',
            'https://http2.mlstatic.com',
            'https://stats.fractalserver.com',
            'https://fonts.googleapis.com',
            'https://fonts.gstatic.com',
            'https://open.er-api.com',
        ] as $origin) {
            $this->assertStringContainsString(
                $origin,
                $publicHtaccess,
                "Public site CSP-Report-Only must allow required origin {$origin}."
            );
        }
    }
}
