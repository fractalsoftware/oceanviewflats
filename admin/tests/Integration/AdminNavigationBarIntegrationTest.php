<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardHubViewData;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardQueryServiceInterface;
use OceanViewFlats\Domain\Reservation\Dashboard\DayDetailViewData;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Full-kernel HTTP integration tests for Ticket #395:
 * - Responsive desktop navigation breakpoint (`lg`) and non-wrapping safeguards
 * - Single shared navigation definition across desktop and mobile menus
 * - Role-gated privileged links (`Financial Report`, `Audit Logs`) and desktop vertical divider
 * - Sub-route and alias active navigation styling + `aria-current="page"` across desktop and mobile
 * - Unified Admin User session email resolution across every controller, RBAC 403, and 500 handler
 */
final class AdminNavigationBarIntegrationTest extends TestCase
{
    private PDO $pdo;
    private AdminApp $app;

    protected function setUp(): void
    {
        date_default_timezone_set('America/Bogota');
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
        $this->seedFixtureRecords();
        $this->app = AdminApp::createDefault($this->pdo);
    }

    public function testResponsiveBreakpointNonWrappingAndSharedDesktopMobileNavStructure(): void
    {
        $session = $this->createSession('admin', 'operator@oceanviewflats.com');
        $response = $this->app->handle(new Request('GET', '/'), $session);

        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->createXPath($response->getBody());

        // 1. Desktop navigation uses `lg` breakpoint (not `md`)
        $desktopNav = $this->requireSingleElement($xpath, '//header//nav[@aria-label="Primary navigation"]');
        $desktopNavClasses = $this->getClassList($desktopNav);
        $this->assertContains('hidden', $desktopNavClasses);
        $this->assertContains('lg:flex', $desktopNavClasses);
        $this->assertNotContains('md:flex', $desktopNavClasses);

        // 2. Mobile hamburger button wrapper & drawer use `lg:hidden` (not `md:hidden`)
        $mobileButtonWrapper = $this->requireSingleElement($xpath, '//header//button[@id="mobile-menu-button"]/..');
        $mobileButtonWrapperClasses = $this->getClassList($mobileButtonWrapper);
        $this->assertContains('lg:hidden', $mobileButtonWrapperClasses);
        $this->assertNotContains('md:hidden', $mobileButtonWrapperClasses);

        $mobileDrawer = $this->requireSingleElement($xpath, '//header//div[@id="mobile-menu"]');
        $mobileDrawerClasses = $this->getClassList($mobileDrawer);
        $this->assertContains('hidden', $mobileDrawerClasses);
        $this->assertContains('lg:hidden', $mobileDrawerClasses);
        $this->assertNotContains('md:hidden', $mobileDrawerClasses);

        // 3. Brand lockup prevents wrapping and shrinking
        $brandLink = $this->requireSingleElement($xpath, '//header//a[@href="/" and contains(., "Ocean View Flats")]');
        $brandClasses = $this->getClassList($brandLink);
        $this->assertContains('shrink-0', $brandClasses);
        $this->assertContains('whitespace-nowrap', $brandClasses);

        // 4. Every desktop link prevents wrapping and shrinking
        $desktopLinks = $this->extractNavLinks($xpath, '//header//nav[@aria-label="Primary navigation"]//a');
        $mobileLinks = $this->extractNavLinks($xpath, '//header//nav[@aria-label="Mobile navigation"]//a');

        $this->assertSame(
            array_map(static fn (array $item): array => ['href' => $item['href'], 'label' => $item['label']], $desktopLinks),
            array_map(static fn (array $item): array => ['href' => $item['href'], 'label' => $item['label']], $mobileLinks),
            'Desktop and mobile navigation must render identical ordered links from a single shared definition.'
        );

        foreach ($desktopLinks as $link) {
            $classes = $this->getClassList($link['element']);
            $this->assertContains('shrink-0', $classes, "Desktop nav link '{$link['label']}' must include shrink-0.");
            $this->assertContains('whitespace-nowrap', $classes, "Desktop nav link '{$link['label']}' must include whitespace-nowrap.");
        }
    }

    /**
     * @return array<string, array{role: ?string, expectedPrivileged: bool, expectedRoleText: string}>
     */
    public static function roleVisibilityProvider(): array
    {
        return [
            'superadmin sees privileged links and divider' => [
                'role' => 'superadmin',
                'expectedPrivileged' => true,
                'expectedRoleText' => '(superadmin)',
            ],
            'admin sees privileged links and divider' => [
                'role' => 'admin',
                'expectedPrivileged' => true,
                'expectedRoleText' => '(admin)',
            ],
            'manager hides privileged links and divider' => [
                'role' => 'manager',
                'expectedPrivileged' => false,
                'expectedRoleText' => '(manager)',
            ],
            'viewer hides privileged links and divider' => [
                'role' => 'viewer',
                'expectedPrivileged' => false,
                'expectedRoleText' => '(viewer)',
            ],
            'missing role fails closed to viewer without privileged links or divider' => [
                'role' => null,
                'expectedPrivileged' => false,
                'expectedRoleText' => '(viewer)',
            ],
            'unknown role fails closed to viewer without privileged links or divider' => [
                'role' => 'superuser',
                'expectedPrivileged' => false,
                'expectedRoleText' => '(viewer)',
            ],
        ];
    }

    #[DataProvider('roleVisibilityProvider')]
    public function testRoleGatedPrivilegedLinksAndDesktopDivider(
        ?string $role,
        bool $expectedPrivileged,
        string $expectedRoleText
    ): void {
        $session = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Role Check User',
            'admin_user_email' => 'rolecheck@oceanviewflats.com',
            'csrf_token' => 'csrf_token_role_check',
        ];
        if ($role !== null) {
            $session['admin_user_role'] = $role;
        }

        $response = $this->app->handle(new Request('GET', '/'), $session);
        $this->assertSame(200, $response->getStatusCode());

        $xpath = $this->createXPath($response->getBody());
        $expectedLinks = $expectedPrivileged
            ? [
                ['href' => '/', 'label' => 'Dashboard'],
                ['href' => '/reservations', 'label' => 'Reservations'],
                ['href' => '/rates', 'label' => 'Rates'],
                ['href' => '/calendar-blocks', 'label' => 'Calendar Blocks'],
                ['href' => '/financial-report', 'label' => 'Financial Report'],
                ['href' => '/audit-logs', 'label' => 'Audit Logs'],
            ]
            : [
                ['href' => '/', 'label' => 'Dashboard'],
                ['href' => '/reservations', 'label' => 'Reservations'],
                ['href' => '/rates', 'label' => 'Rates'],
                ['href' => '/calendar-blocks', 'label' => 'Calendar Blocks'],
            ];

        $desktopLinks = $this->extractNavLinks($xpath, '//header//nav[@aria-label="Primary navigation"]//a');
        $mobileLinks = $this->extractNavLinks($xpath, '//header//nav[@aria-label="Mobile navigation"]//a');

        $this->assertSame(
            $expectedLinks,
            array_map(static fn (array $item): array => ['href' => $item['href'], 'label' => $item['label']], $desktopLinks)
        );
        $this->assertSame(
            $expectedLinks,
            array_map(static fn (array $item): array => ['href' => $item['href'], 'label' => $item['label']], $mobileLinks)
        );

        // Verify desktop vertical divider placement / absence
        $dividers = $xpath->query('//header//nav[@aria-label="Primary navigation"]//*[@data-nav-privileged-divider="true"]');
        $this->assertNotFalse($dividers);

        if ($expectedPrivileged) {
            $this->assertSame(1, $dividers->length, 'Privileged Admin Users must see exactly one desktop vertical divider.');
            $dividerNode = $dividers->item(0);
            $this->assertInstanceOf(DOMElement::class, $dividerNode);
            $this->assertSame('true', $dividerNode->getAttribute('aria-hidden'));

            // Verify divider sits directly between Calendar Blocks (4th) and Financial Report (5th)
            $navChildren = $xpath->query('//header//nav[@aria-label="Primary navigation"]/*');
            $this->assertNotFalse($navChildren);
            $this->assertSame(7, $navChildren->length);

            $beforeDivider = $navChildren->item(3);
            $dividerAtSlot = $navChildren->item(4);
            $afterDivider = $navChildren->item(5);
            $this->assertInstanceOf(DOMElement::class, $beforeDivider);
            $this->assertInstanceOf(DOMElement::class, $dividerAtSlot);
            $this->assertInstanceOf(DOMElement::class, $afterDivider);
            $this->assertSame('/calendar-blocks', $beforeDivider->getAttribute('href'));
            $this->assertSame('true', $dividerAtSlot->getAttribute('data-nav-privileged-divider'));
            $this->assertSame('/financial-report', $afterDivider->getAttribute('href'));
        } else {
            $this->assertSame(0, $dividers->length, 'Non-privileged Admin Users must not see the privileged desktop divider.');
        }

        // Mobile drawer never renders the desktop vertical divider
        $mobileDividers = $xpath->query('//header//nav[@aria-label="Mobile navigation"]//*[@data-nav-privileged-divider="true"]');
        $this->assertNotFalse($mobileDividers);
        $this->assertSame(0, $mobileDividers->length);

        // Verify fail-closed role text in header
        $header = $this->requireSingleElement($xpath, '//header');
        $this->assertStringContainsString($expectedRoleText, $header->textContent);
    }

    /**
     * @return array<string, array{uri: string, role: string, expectedStatus: int, expectedActiveHref: string, expectedActiveLabel: string}>
     */
    public static function activeRouteProvider(): array
    {
        return [
            'Root Dashboard (/)' => [
                'uri' => '/',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/',
                'expectedActiveLabel' => 'Dashboard',
            ],
            'Nested Dashboard Hub (/dashboard/hub)' => [
                'uri' => '/dashboard/hub',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/',
                'expectedActiveLabel' => 'Dashboard',
            ],
            'Reservations Index (/reservations)' => [
                'uri' => '/reservations',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/reservations',
                'expectedActiveLabel' => 'Reservations',
            ],
            'Nested Reservation Detail (/reservations/{uid})' => [
                'uri' => '/reservations/ovf_nav_test_001',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/reservations',
                'expectedActiveLabel' => 'Reservations',
            ],
            'Nested Reservation Create (/reservations/new)' => [
                'uri' => '/reservations/new',
                'role' => 'manager',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/reservations',
                'expectedActiveLabel' => 'Reservations',
            ],
            'Nested Reservation Edit (/reservations/{uid}/edit)' => [
                'uri' => '/reservations/ovf_nav_test_001/edit',
                'role' => 'manager',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/reservations',
                'expectedActiveLabel' => 'Reservations',
            ],
            'Rates Index (/rates)' => [
                'uri' => '/rates',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/rates',
                'expectedActiveLabel' => 'Rates',
            ],
            'Nested Rates Sub-Route via RBAC 403 (/rates/new as viewer)' => [
                'uri' => '/rates/new',
                'role' => 'viewer',
                'expectedStatus' => 403,
                'expectedActiveHref' => '/rates',
                'expectedActiveLabel' => 'Rates',
            ],
            'Calendar Blocks Index (/calendar-blocks)' => [
                'uri' => '/calendar-blocks',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/calendar-blocks',
                'expectedActiveLabel' => 'Calendar Blocks',
            ],
            'Calendar Blocks Aliased Route (/calendar/blocks)' => [
                'uri' => '/calendar/blocks',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/calendar-blocks',
                'expectedActiveLabel' => 'Calendar Blocks',
            ],
            'Financial Report Index (/financial-report)' => [
                'uri' => '/financial-report',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/financial-report',
                'expectedActiveLabel' => 'Financial Report',
            ],
            'Audit Logs Index (/audit-logs)' => [
                'uri' => '/audit-logs',
                'role' => 'superadmin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/audit-logs',
                'expectedActiveLabel' => 'Audit Logs',
            ],
            'Nested Audit Log Detail (/audit-logs/{id})' => [
                'uri' => '/audit-logs/1',
                'role' => 'admin',
                'expectedStatus' => 200,
                'expectedActiveHref' => '/audit-logs',
                'expectedActiveLabel' => 'Audit Logs',
            ],
        ];
    }

    #[DataProvider('activeRouteProvider')]
    public function testSubRouteAndAliasActiveHighlightingWithAriaCurrentPage(
        string $uri,
        string $role,
        int $expectedStatus,
        string $expectedActiveHref,
        string $expectedActiveLabel
    ): void {
        $session = $this->createSession($role, 'nav@oceanviewflats.com');
        $response = $this->app->handle(new Request('GET', $uri), $session);

        $this->assertSame($expectedStatus, $response->getStatusCode(), "Unexpected status for GET {$uri} as {$role}.");

        $xpath = $this->createXPath($response->getBody());

        foreach (['Primary navigation', 'Mobile navigation'] as $navAriaLabel) {
            $links = $this->extractNavLinks($xpath, "//header//nav[@aria-label=\"{$navAriaLabel}\"]//a");
            $activeLinks = [];

            foreach ($links as $link) {
                $classes = $this->getClassList($link['element']);
                $ariaCurrent = $link['element']->getAttribute('aria-current');

                if ($link['href'] === $expectedActiveHref) {
                    $activeLinks[] = $link;
                    $this->assertSame('page', $ariaCurrent, "{$navAriaLabel} link '{$link['label']}' must set aria-current=\"page\" on {$uri}.");
                    $this->assertContains('bg-indigo-50', $classes);
                    $this->assertContains('text-indigo-700', $classes);
                    $this->assertContains('font-semibold', $classes);
                    $this->assertSame($expectedActiveLabel, $link['label']);
                } else {
                    $this->assertSame('', $ariaCurrent, "{$navAriaLabel} inactive link '{$link['label']}' must omit aria-current on {$uri}.");
                    $this->assertContains('text-gray-600', $classes);
                    $this->assertNotContains('bg-indigo-50', $classes);
                }
            }

            $this->assertCount(1, $activeLinks, "{$navAriaLabel} must have exactly one active link on {$uri}.");
        }
    }

    /**
     * @return array<string, array{uri: string, role: string, expectedStatus: int}>
     */
    public static function allFullPageRoutesProvider(): array
    {
        return [
            'DashboardController (/)' => ['uri' => '/', 'role' => 'admin', 'expectedStatus' => 200],
            'ReservationController (/reservations)' => ['uri' => '/reservations', 'role' => 'admin', 'expectedStatus' => 200],
            'RateController (/rates)' => ['uri' => '/rates', 'role' => 'admin', 'expectedStatus' => 200],
            'CalendarBlockController (/calendar-blocks)' => ['uri' => '/calendar-blocks', 'role' => 'admin', 'expectedStatus' => 200],
            'CalendarBlockController alias (/calendar/blocks)' => ['uri' => '/calendar/blocks', 'role' => 'admin', 'expectedStatus' => 200],
            'FinancialReportController (/financial-report)' => ['uri' => '/financial-report', 'role' => 'admin', 'expectedStatus' => 200],
            'AuditLogController (/audit-logs)' => ['uri' => '/audit-logs', 'role' => 'admin', 'expectedStatus' => 200],
            'RbacMiddleware 403 (/audit-logs as viewer)' => ['uri' => '/audit-logs', 'role' => 'viewer', 'expectedStatus' => 403],
        ];
    }

    #[DataProvider('allFullPageRoutesProvider')]
    public function testConsistentSessionEmailResolutionAcrossControllersAndRbac(
        string $uri,
        string $role,
        int $expectedStatus
    ): void {
        // 1. Primary `admin_user_email` takes precedence over legacy `admin_email`
        $primarySession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Elena Primary',
            'admin_user_email' => 'elena.primary@example.org',
            'admin_email' => 'legacy.ignored@example.org',
            'admin_user_role' => $role,
            'csrf_token' => 'csrf_primary',
        ];
        $primaryResponse = $this->app->handle(new Request('GET', $uri), $primarySession);
        $this->assertSame($expectedStatus, $primaryResponse->getStatusCode());
        $this->assertHeaderResolvedEmail($primaryResponse->getBody(), 'elena.primary@example.org');

        // 2. Falls back cleanly to legacy `admin_email` when `admin_user_email` is absent
        $legacySession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Carlos Legacy',
            'admin_email' => 'carlos.legacy@example.org',
            'admin_user_role' => $role,
            'csrf_token' => 'csrf_legacy',
        ];
        $legacyResponse = $this->app->handle(new Request('GET', $uri), $legacySession);
        $this->assertSame($expectedStatus, $legacyResponse->getStatusCode());
        $this->assertHeaderResolvedEmail($legacyResponse->getBody(), 'carlos.legacy@example.org');

        // 3. Returns empty string (no fabricated admin@oceanviewflats.com) when neither key is set
        $missingEmailSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'No Email User',
            'admin_user_role' => $role,
            'csrf_token' => 'csrf_missing_email',
        ];
        $missingResponse = $this->app->handle(new Request('GET', $uri), $missingEmailSession);
        $this->assertSame($expectedStatus, $missingResponse->getStatusCode());
        $this->assertHeaderResolvedEmail($missingResponse->getBody(), '');
    }

    public function testServerErrorHandlerResolvesSessionEmailConsistentlyWithoutFabrication(): void
    {
        $throwingQueryService = new class implements DashboardQueryServiceInterface {
            public function getDashboardHubData(
                string $propertyId = 'all',
                ?DateTimeImmutable $now = null
            ): DashboardHubViewData {
                throw new RuntimeException('Simulated kernel error for 500 layout verification');
            }

            public function getDaySummary(
                string $date,
                string $propertyFilter = 'all',
                ?DateTimeImmutable $now = null
            ): DayDetailViewData {
                throw new RuntimeException('Simulated kernel error');
            }
        };

        $failingApp = AdminApp::createDefault($this->pdo, [
            'dashboard_query_service' => $throwingQueryService,
        ]);

        // Primary admin_user_email
        $primarySession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Error Primary',
            'admin_user_email' => 'err.primary@example.org',
            'admin_email' => 'err.legacy@example.org',
            'admin_user_role' => 'admin',
            'csrf_token' => 'csrf_500_primary',
        ];
        $primaryResp = $failingApp->handle(new Request('GET', '/'), $primarySession);
        $this->assertSame(500, $primaryResp->getStatusCode());
        $this->assertHeaderResolvedEmail($primaryResp->getBody(), 'err.primary@example.org');

        // Legacy admin_email
        $legacySession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Error Legacy',
            'admin_email' => 'err.legacy@example.org',
            'admin_user_role' => 'admin',
            'csrf_token' => 'csrf_500_legacy',
        ];
        $legacyResp = $failingApp->handle(new Request('GET', '/'), $legacySession);
        $this->assertSame(500, $legacyResp->getStatusCode());
        $this->assertHeaderResolvedEmail($legacyResp->getBody(), 'err.legacy@example.org');

        // Missing email -> empty string, never fabricates admin@oceanviewflats.com
        $missingSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Error No Email',
            'admin_user_role' => 'admin',
            'csrf_token' => 'csrf_500_missing',
        ];
        $missingResp = $failingApp->handle(new Request('GET', '/'), $missingSession);
        $this->assertSame(500, $missingResp->getStatusCode());
        $this->assertHeaderResolvedEmail($missingResp->getBody(), '');
    }

    public function testCompiledAdminStylesheetIncludesResponsiveNavUtilities(): void
    {
        $cssPath = dirname(__DIR__, 2) . '/public/assets/admin.css';
        $this->assertFileExists($cssPath);
        $css = (string) file_get_contents($cssPath);

        foreach (['.lg\\:flex', '.lg\\:hidden', '.whitespace-nowrap', '.shrink-0', '.w-px'] as $selector) {
            $this->assertStringContainsString(
                $selector,
                $css,
                "Compiled admin.css must contain utility selector '{$selector}'."
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createSession(string $role, string $email): array
    {
        return [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_email' => $email,
            'admin_user_role' => $role,
            'csrf_token' => 'secure_csrf_nav_test',
        ];
    }

    private function seedFixtureRecords(): void
    {
        $checkIn = (new DateTimeImmutable('today +10 days'))->format('Y-m-d');
        $checkOut = (new DateTimeImmutable('today +14 days'))->format('Y-m-d');

        $stmt = $this->pdo->prepare("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, source, status, lang
            ) VALUES (
                'ovf_nav_test_001', '1606', 'Test Primary Guest', 'guest@example.com', '+573001112233',
                :check_in, :check_out, 1400000, 'web', 'confirmed', 'en'
            )
        ");
        $stmt->execute([
            ':check_in' => $checkIn,
            ':check_out' => $checkOut,
        ]);

        $this->pdo->exec("
            INSERT INTO admin_audit_logs (
                id, admin_user_id, action, entity_type, entity_id,
                payload_before, payload_after, ip_address, user_agent
            ) VALUES (
                1, 1, 'rate_updated', 'rate_tier', '1606',
                NULL, '{\"nightly_rate\": 350000}', '127.0.0.1', 'PHPUnit'
            );
        ");
    }

    private function assertHeaderResolvedEmail(string $html, string $expectedEmail): void
    {
        $xpath = $this->createXPath($html);
        $header = $this->requireSingleElement($xpath, '//header');

        $identityNodes = $xpath->query('.//div[contains(@class, "text-gray-700") and .//span[contains(@class, "bg-emerald-500")]]', $header);
        $this->assertNotFalse($identityNodes);
        $this->assertSame(2, $identityNodes->length, 'Expected desktop and mobile Admin User identity containers inside <header>.');

        for ($i = 0; $i < $identityNodes->length; $i++) {
            $node = $identityNodes->item($i);
            $this->assertInstanceOf(DOMElement::class, $node);

            if ($expectedEmail !== '') {
                $this->assertSame($expectedEmail, $node->getAttribute('title'));
            } else {
                $this->assertFalse($node->hasAttribute('title'), 'Header identity must not emit a title attribute when session email is empty.');
            }
        }

        if ($expectedEmail === '') {
            $headerHtml = $header->ownerDocument?->saveHTML($header) ?: '';
            $this->assertStringNotContainsString(
                'admin@oceanviewflats.com',
                $headerHtml,
                'Header must never fabricate a fallback admin@oceanviewflats.com address when session email is absent.'
            );
        }
    }

    private function createXPath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($dom);
    }

    private function requireSingleElement(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes, "Invalid XPath query: {$query}");
        $this->assertSame(1, $nodes->length, "Expected exactly 1 element matching {$query}, found {$nodes->length}.");
        $item = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $item);

        return $item;
    }

    /**
     * @return list<array{href: string, label: string, element: DOMElement}>
     */
    private function extractNavLinks(DOMXPath $xpath, string $query): array
    {
        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes);

        $links = [];
        for ($i = 0; $i < $nodes->length; $i++) {
            $node = $nodes->item($i);
            if ($node instanceof DOMElement) {
                $links[] = [
                    'href' => $node->getAttribute('href'),
                    'label' => trim((string) preg_replace('/\s+/', ' ', $node->textContent)),
                    'element' => $node,
                ];
            }
        }

        return $links;
    }

    /**
     * @return list<string>
     */
    private function getClassList(DOMElement $element): array
    {
        $raw = trim($element->getAttribute('class'));
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/\s+/', $raw);
        return $parts !== false ? $parts : [];
    }
}
