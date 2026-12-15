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
use OceanViewFlats\Domain\Finance\FinanceLedgerEngineInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationPreferenceRepositoryInterface;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardHubViewData;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardQueryServiceInterface;
use OceanViewFlats\Domain\Reservation\Dashboard\DayDetailViewData;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Full-kernel HTTP integration tests for Tickets #395, #396, and #426:
 * - Responsive desktop navigation breakpoint (`lg`) and non-wrapping safeguards
 * - Single shared primary navigation definition across desktop and mobile menus (excluding `/notifications`)
 * - Role-gated privileged links (`Financial Report`, `Audit Logs`) and desktop vertical divider
 * - Relocated `Notifications` (`/notifications`) account menu item inside desktop Admin User dropdown and
 *   vertically stacked mobile drawer account section with active-route orientation across 200/403/500 responses
 * - Sub-route and alias active navigation styling + `aria-current="page"` across desktop and mobile
 * - Unified Admin User session email resolution across every controller, RBAC 403, and 500 handler
 * - Compact Admin User desktop dropdown, ARIA menu wiring, role-tinted pill badges, SSR initials slots,
 *   mobile drawer parity, incomplete-session fail-closed defaults, and CSRF-protected POST /logout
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
        $session = $this->createSession('admin', 'admin.user@oceanviewflats.com');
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
     * @return array<string, array{role: ?string, expectedPrivileged: bool, expectedRoleValue: string, expectedBadgeClasses: list<string>}>
     */
    public static function roleVisibilityProvider(): array
    {
        return [
            'superadmin sees privileged links, divider, and indigo badge' => [
                'role' => 'superadmin',
                'expectedPrivileged' => true,
                'expectedRoleValue' => 'superadmin',
                'expectedBadgeClasses' => ['bg-indigo-50', 'text-indigo-700', 'border-indigo-200'],
            ],
            'admin sees privileged links, divider, and indigo badge' => [
                'role' => 'admin',
                'expectedPrivileged' => true,
                'expectedRoleValue' => 'admin',
                'expectedBadgeClasses' => ['bg-indigo-50', 'text-indigo-700', 'border-indigo-200'],
            ],
            'manager hides privileged links and divider with amber badge' => [
                'role' => 'manager',
                'expectedPrivileged' => false,
                'expectedRoleValue' => 'manager',
                'expectedBadgeClasses' => ['bg-amber-50', 'text-amber-800', 'border-amber-200'],
            ],
            'viewer hides privileged links and divider with gray badge' => [
                'role' => 'viewer',
                'expectedPrivileged' => false,
                'expectedRoleValue' => 'viewer',
                'expectedBadgeClasses' => ['bg-gray-100', 'text-gray-700', 'border-gray-200'],
            ],
            'missing role fails closed to viewer gray badge without privileged links or divider' => [
                'role' => null,
                'expectedPrivileged' => false,
                'expectedRoleValue' => 'viewer',
                'expectedBadgeClasses' => ['bg-gray-100', 'text-gray-700', 'border-gray-200'],
            ],
            'unknown role fails closed to viewer gray badge without privileged links or divider' => [
                'role' => 'superuser',
                'expectedPrivileged' => false,
                'expectedRoleValue' => 'viewer',
                'expectedBadgeClasses' => ['bg-gray-100', 'text-gray-700', 'border-gray-200'],
            ],
        ];
    }

    /**
     * @param list<string> $expectedBadgeClasses
     */
    #[DataProvider('roleVisibilityProvider')]
    public function testRoleGatedPrivilegedLinksAndDesktopDivider(
        ?string $role,
        bool $expectedPrivileged,
        string $expectedRoleValue,
        array $expectedBadgeClasses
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

        // Notifications link is visible in both desktop dropdown and mobile account section for every role (including viewer & fail-closed)
        $desktopNotifications = $this->requireSingleElement(
            $xpath,
            '//header//div[@id="admin-user-menu"]//a[@href="/notifications" and @role="menuitem"]'
        );
        $this->assertSame('Notifications', trim($desktopNotifications->textContent));

        $mobileNotifications = $this->requireSingleElement(
            $xpath,
            '//header//div[@id="mobile-menu"]//div[@data-mobile-account-section="true"]//a[@href="/notifications"]'
        );
        $this->assertSame('Notifications', trim($mobileNotifications->textContent));

        // Verify canonical role-tinted pill badges in both desktop dropdown and mobile drawer (no retired parenthesized role)
        $header = $this->requireSingleElement($xpath, '//header');
        $this->assertStringNotContainsString("({$expectedRoleValue})", $header->textContent);

        foreach (['//header//div[@id="admin-user-menu"]', '//header//div[@id="mobile-menu"]'] as $surfaceXPath) {
            $badge = $this->requireSingleElement($xpath, $surfaceXPath . '//span[@data-admin-role-badge="true"]');
            $this->assertSame($expectedRoleValue, trim($badge->textContent));
            $badgeClasses = $this->getClassList($badge);
            $this->assertContains('rounded-full', $badgeClasses);
            foreach ($expectedBadgeClasses as $expectedClass) {
                $this->assertContains(
                    $expectedClass,
                    $badgeClasses,
                    "Role badge for '{$expectedRoleValue}' inside {$surfaceXPath} must include '{$expectedClass}'."
                );
            }
        }
    }

    public function testDesktopAdminUserDropdownMarkupAriaAndMobileDrawerParity(): void
    {
        $session = [
            'admin_user_id' => 7,
            'admin_user_name' => 'Manuel Enrique Herrera',
            'admin_user_email' => 'manuel@oceanviewflats.com',
            'admin_user_role' => 'superadmin',
            'csrf_token' => 'csrf_dropdown_parity_token',
        ];

        $response = $this->app->handle(new Request('GET', '/'), $session);
        $this->assertSame(200, $response->getStatusCode());

        $xpath = $this->createXPath($response->getBody());

        // 1. Desktop wrapper is strictly desktop-only (lg+) — no separate top-bar dropdown on mobile
        $wrapper = $this->requireSingleElement($xpath, '//header//div[@id="admin-user-menu-wrapper"]');
        $wrapperClasses = $this->getClassList($wrapper);
        $this->assertContains('hidden', $wrapperClasses);
        $this->assertContains('lg:flex', $wrapperClasses);
        $this->assertContains('relative', $wrapperClasses);

        // 2. Desktop dropdown trigger ARIA & visual slots
        $trigger = $this->requireSingleElement($xpath, '//header//div[@id="admin-user-menu-wrapper"]/button[@id="admin-user-menu-button"]');
        $this->assertSame('button', $trigger->getAttribute('type'));
        $this->assertSame('menu', $trigger->getAttribute('aria-haspopup'));
        $this->assertSame('false', $trigger->getAttribute('aria-expanded'));
        $this->assertSame('admin-user-menu', $trigger->getAttribute('aria-controls'));
        $this->assertStringContainsString('Manuel Enrique Herrera', $trigger->getAttribute('aria-label'));

        $triggerAvatar = $this->requireSingleElement($xpath, './/span[@data-admin-avatar-slot="desktop-trigger"]', $trigger);
        $this->assertSame('MH', trim($triggerAvatar->textContent));
        $triggerAvatarClasses = $this->getClassList($triggerAvatar);
        $this->assertContains('h-8', $triggerAvatarClasses);
        $this->assertContains('w-8', $triggerAvatarClasses);
        $this->assertContains('rounded-full', $triggerAvatarClasses);

        $triggerPresence = $this->requireSingleElement($xpath, './/span[@data-admin-presence-indicator="true"]', $trigger);
        $this->assertContains('bg-emerald-500', $this->getClassList($triggerPresence));

        $triggerName = $this->requireSingleElement($xpath, './/span[@data-admin-trigger-name="true"]', $trigger);
        $this->assertSame('Manuel Enrique Herrera', trim($triggerName->textContent));
        $triggerNameClasses = $this->getClassList($triggerName);
        $this->assertContains('hidden', $triggerNameClasses);
        $this->assertContains('xl:inline-block', $triggerNameClasses);
        $this->assertContains('truncate', $triggerNameClasses);

        $this->requireSingleElement($xpath, './/*[local-name()="svg" and @id="admin-user-menu-chevron"]', $trigger);

        // 3. Desktop dropdown menu panel (immediate sibling of trigger):
        //    identity header -> <hr> -> Notifications link -> <hr> -> Sign Out form
        $menu = $this->requireSingleElement($xpath, '//header//div[@id="admin-user-menu-wrapper"]/div[@id="admin-user-menu"]');
        $this->assertSame('menu', $menu->getAttribute('role'));
        $this->assertSame('admin-user-menu-button', $menu->getAttribute('aria-labelledby'));
        $this->assertContains('hidden', $this->getClassList($menu));

        $menuChildren = $xpath->query('./*', $menu);
        $this->assertNotFalse($menuChildren);
        $this->assertSame(5, $menuChildren->length, 'Desktop Admin User dropdown must contain identity header, <hr>, account links, <hr>, and logout form.');

        $identitySection = $menuChildren->item(0);
        $firstDivider = $menuChildren->item(1);
        $accountLinksSection = $menuChildren->item(2);
        $secondDivider = $menuChildren->item(3);
        $logoutFormSection = $menuChildren->item(4);

        $this->assertInstanceOf(DOMElement::class, $identitySection);
        $this->assertInstanceOf(DOMElement::class, $firstDivider);
        $this->assertInstanceOf(DOMElement::class, $accountLinksSection);
        $this->assertInstanceOf(DOMElement::class, $secondDivider);
        $this->assertInstanceOf(DOMElement::class, $logoutFormSection);

        $this->assertSame('div', strtolower($identitySection->tagName));
        $this->assertSame('hr', strtolower($firstDivider->tagName));
        $this->assertSame('true', $firstDivider->getAttribute('aria-hidden'));
        $this->assertSame('div', strtolower($accountLinksSection->tagName));
        $this->assertSame('hr', strtolower($secondDivider->tagName));
        $this->assertSame('true', $secondDivider->getAttribute('aria-hidden'));
        $this->assertSame('form', strtolower($logoutFormSection->tagName));

        $menuAvatar = $this->requireSingleElement($xpath, './/span[@data-admin-avatar-slot="desktop-menu"]', $identitySection);
        $this->assertSame('MH', trim($menuAvatar->textContent));
        $menuAvatarClasses = $this->getClassList($menuAvatar);
        $this->assertContains('h-10', $menuAvatarClasses);
        $this->assertContains('w-10', $menuAvatarClasses);
        $this->assertContains('rounded-full', $menuAvatarClasses);

        $menuName = $this->requireSingleElement($xpath, './/*[@data-admin-user-name="true"]', $identitySection);
        $this->assertSame('Manuel Enrique Herrera', trim($menuName->textContent));

        $menuEmail = $this->requireSingleElement($xpath, './/*[@data-admin-user-email="true"]', $identitySection);
        $this->assertSame('manuel@oceanviewflats.com', trim($menuEmail->textContent));

        $menuBadge = $this->requireSingleElement($xpath, './/span[@data-admin-role-badge="true"]', $identitySection);
        $this->assertSame('superadmin', trim($menuBadge->textContent));
        $this->assertContains('bg-indigo-50', $this->getClassList($menuBadge));

        $desktopNotificationsLink = $this->requireSingleElement($xpath, './/a[@href="/notifications" and @role="menuitem"]', $accountLinksSection);
        $this->assertSame('Notifications', trim($desktopNotificationsLink->textContent));
        $this->assertFalse($desktopNotificationsLink->hasAttribute('aria-current'));
        $desktopBellIcon = $this->requireSingleElement($xpath, './/*[local-name()="svg"]', $desktopNotificationsLink);
        $this->assertSame('true', $desktopBellIcon->getAttribute('aria-hidden'));
        $desktopBellIconClasses = $this->getClassList($desktopBellIcon);
        $this->assertContains('h-4', $desktopBellIconClasses);
        $this->assertContains('w-4', $desktopBellIconClasses);
        $this->assertContains('shrink-0', $desktopBellIconClasses);

        $desktopLogoutForm = $this->requireSingleElement($xpath, './/form[@method="POST" and @action="/logout"]', $menu);
        $desktopCsrfInput = $this->requireSingleElement($xpath, './/input[@type="hidden" and @name="csrf_token"]', $desktopLogoutForm);
        $this->assertSame('csrf_dropdown_parity_token', $desktopCsrfInput->getAttribute('value'));
        $desktopLogoutBtn = $this->requireSingleElement($xpath, './/button[@type="submit" and @role="menuitem"]', $desktopLogoutForm);
        $this->assertSame('Sign Out', trim($desktopLogoutBtn->textContent));

        // 4. Mobile drawer parity below lg: vertically stacked account section with identity block on top,
        //    followed by full-width Notifications (bell icon) and Sign Out (logout icon) rows
        $mobileDrawer = $this->requireSingleElement($xpath, '//header//div[@id="mobile-menu"]');
        $mobileAccountSection = $this->requireSingleElement($xpath, './div[@data-mobile-account-section="true"]', $mobileDrawer);
        $mobileAccountClasses = $this->getClassList($mobileAccountSection);
        $this->assertContains('space-y-3', $mobileAccountClasses);
        $this->assertNotContains('justify-between', $mobileAccountClasses);

        $mobileAccountChildren = $xpath->query('./*', $mobileAccountSection);
        $this->assertNotFalse($mobileAccountChildren);
        $this->assertSame(2, $mobileAccountChildren->length, 'Mobile account section must stack identity block above actions container.');
        $mobileIdentityBlock = $mobileAccountChildren->item(0);
        $mobileActionsBlock = $mobileAccountChildren->item(1);
        $this->assertInstanceOf(DOMElement::class, $mobileIdentityBlock);
        $this->assertInstanceOf(DOMElement::class, $mobileActionsBlock);

        $mobileAvatar = $this->requireSingleElement($xpath, './/span[@data-admin-avatar-slot="mobile-drawer"]', $mobileIdentityBlock);
        $this->assertSame('MH', trim($mobileAvatar->textContent));
        $mobileAvatarClasses = $this->getClassList($mobileAvatar);
        $this->assertContains('h-8', $mobileAvatarClasses);
        $this->assertContains('w-8', $mobileAvatarClasses);
        $this->assertContains('rounded-full', $mobileAvatarClasses);

        $mobilePresence = $this->requireSingleElement($xpath, './/span[@data-admin-presence-indicator="true"]', $mobileIdentityBlock);
        $this->assertContains('bg-emerald-500', $this->getClassList($mobilePresence));

        $mobileName = $this->requireSingleElement($xpath, './/*[@data-admin-user-name="true"]', $mobileIdentityBlock);
        $this->assertSame('Manuel Enrique Herrera', trim($mobileName->textContent));

        $mobileEmail = $this->requireSingleElement($xpath, './/*[@data-admin-user-email="true"]', $mobileIdentityBlock);
        $this->assertSame('manuel@oceanviewflats.com', trim($mobileEmail->textContent));

        $mobileBadge = $this->requireSingleElement($xpath, './/span[@data-admin-role-badge="true"]', $mobileIdentityBlock);
        $this->assertSame('superadmin', trim($mobileBadge->textContent));
        $this->assertContains('bg-indigo-50', $this->getClassList($mobileBadge));

        $mobileNotificationsLink = $this->requireSingleElement($xpath, './/a[@href="/notifications"]', $mobileActionsBlock);
        $this->assertSame('Notifications', trim($mobileNotificationsLink->textContent));
        $this->assertFalse($mobileNotificationsLink->hasAttribute('aria-current'));
        $this->assertContains('w-full', $this->getClassList($mobileNotificationsLink));
        $mobileBellIcon = $this->requireSingleElement($xpath, './/*[local-name()="svg"]', $mobileNotificationsLink);
        $this->assertSame('true', $mobileBellIcon->getAttribute('aria-hidden'));
        $this->assertContains('h-4', $this->getClassList($mobileBellIcon));
        $this->assertContains('w-4', $this->getClassList($mobileBellIcon));

        $mobileLogoutForm = $this->requireSingleElement($xpath, './/form[@method="POST" and @action="/logout"]', $mobileActionsBlock);
        $this->assertContains('w-full', $this->getClassList($mobileLogoutForm));
        $mobileCsrfInput = $this->requireSingleElement($xpath, './/input[@type="hidden" and @name="csrf_token"]', $mobileLogoutForm);
        $this->assertSame('csrf_dropdown_parity_token', $mobileCsrfInput->getAttribute('value'));
        $mobileLogoutBtn = $this->requireSingleElement($xpath, './/button[@type="submit"]', $mobileLogoutForm);
        $this->assertSame('Sign Out', trim($mobileLogoutBtn->textContent));
        $this->assertContains('w-full', $this->getClassList($mobileLogoutBtn));
        $mobileLogoutIcon = $this->requireSingleElement($xpath, './/*[local-name()="svg"]', $mobileLogoutBtn);
        $this->assertSame('true', $mobileLogoutIcon->getAttribute('aria-hidden'));
        $this->assertContains('h-4', $this->getClassList($mobileLogoutIcon));
        $this->assertContains('w-4', $this->getClassList($mobileLogoutIcon));

        // Exactly two logout forms exist in <header> (desktop dropdown + mobile drawer; no standalone desktop form)
        $allHeaderLogoutForms = $xpath->query('//header//form[@method="POST" and @action="/logout"]');
        $this->assertNotFalse($allHeaderLogoutForms);
        $this->assertSame(2, $allHeaderLogoutForms->length);
    }

    public function testIncompleteSessionFailsClosedAcrossDropdownAndMobileDrawer(): void
    {
        // Only admin_user_id is present; name, email, and role are absent
        $session = [
            'admin_user_id' => 1,
            'csrf_token' => 'csrf_incomplete_session',
        ];

        $response = $this->app->handle(new Request('GET', '/'), $session);
        $this->assertSame(200, $response->getStatusCode());

        $xpath = $this->createXPath($response->getBody());

        // Safe fallback name 'Admin' and initials 'AD' across all 3 circular avatar slots
        foreach (['desktop-trigger', 'desktop-menu', 'mobile-drawer'] as $slot) {
            $avatar = $this->requireSingleElement($xpath, "//header//span[@data-admin-avatar-slot=\"{$slot}\"]");
            $this->assertSame('AD', trim($avatar->textContent));
        }

        $triggerName = $this->requireSingleElement($xpath, '//header//span[@data-admin-trigger-name="true"]');
        $this->assertSame('Admin', trim($triggerName->textContent));

        // Fail-closed viewer gray pill badge in both desktop menu and mobile drawer
        foreach (['//header//div[@id="admin-user-menu"]', '//header//div[@id="mobile-menu"]'] as $surfaceXPath) {
            $nameNode = $this->requireSingleElement($xpath, $surfaceXPath . '//*[@data-admin-user-name="true"]');
            $this->assertSame('Admin', trim($nameNode->textContent));

            $badgeNode = $this->requireSingleElement($xpath, $surfaceXPath . '//span[@data-admin-role-badge="true"]');
            $this->assertSame('viewer', trim($badgeNode->textContent));
            $this->assertContains('bg-gray-100', $this->getClassList($badgeNode));

            // Email line omitted completely
            $emailNodes = $xpath->query($surfaceXPath . '//*[@data-admin-user-email="true"]');
            $this->assertNotFalse($emailNodes);
            $this->assertSame(0, $emailNodes->length);
        }

        // Privileged links and desktop divider hidden, while Notifications remains accessible in both account menus
        $this->assertStringNotContainsString('href="/financial-report"', $response->getBody());
        $this->assertStringNotContainsString('href="/audit-logs"', $response->getBody());
        $dividers = $xpath->query('//header//*[@data-nav-privileged-divider="true"]');
        $this->assertNotFalse($dividers);
        $this->assertSame(0, $dividers->length);

        $this->requireSingleElement($xpath, '//header//div[@id="admin-user-menu"]//a[@href="/notifications" and @role="menuitem"]');
        $this->requireSingleElement($xpath, '//header//div[@id="mobile-menu"]//div[@data-mobile-account-section="true"]//a[@href="/notifications"]');
    }

    public function testInitialsDerivationHandlesAccentedAndSingleWordDisplayNames(): void
    {
        $accentedSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Álvaro Núñez',
            'admin_user_email' => 'alvaro@oceanviewflats.com',
            'admin_user_role' => 'manager',
            'csrf_token' => 'csrf_accented',
        ];

        $accentedResp = $this->app->handle(new Request('GET', '/'), $accentedSession);
        $this->assertSame(200, $accentedResp->getStatusCode());
        $accentedXPath = $this->createXPath($accentedResp->getBody());

        foreach (['desktop-trigger', 'desktop-menu', 'mobile-drawer'] as $slot) {
            $avatar = $this->requireSingleElement($accentedXPath, "//header//span[@data-admin-avatar-slot=\"{$slot}\"]");
            $this->assertSame('ÁN', trim($avatar->textContent));
        }
    }

    public function testDropdownSignOutFormExecutesCsrfProtectedLogoutAndRejectsMissingToken(): void
    {
        $session = $this->createSession('admin', 'admin.user@oceanviewflats.com');
        $getResponse = $this->app->handle(new Request('GET', '/'), $session);
        $this->assertSame(200, $getResponse->getStatusCode());

        $xpath = $this->createXPath($getResponse->getBody());
        $csrfInput = $this->requireSingleElement(
            $xpath,
            '//header//div[@id="admin-user-menu"]//form[@method="POST" and @action="/logout"]//input[@type="hidden" and @name="csrf_token"]'
        );
        $csrfToken = $csrfInput->getAttribute('value');
        $this->assertNotSame('', $csrfToken);

        // 1. Missing/invalid CSRF token fails closed with 403
        $invalidSession = $session;
        $rejectedResponse = $this->app->handle(
            new Request('POST', '/logout', [], ['csrf_token' => 'invalid_token']),
            $invalidSession
        );
        $this->assertSame(403, $rejectedResponse->getStatusCode());
        $this->assertSame(1, $invalidSession['admin_user_id']);

        // 2. Valid CSRF token from dropdown form terminates session and redirects to /login
        $logoutResponse = $this->app->handle(
            new Request('POST', '/logout', [], ['csrf_token' => $csrfToken]),
            $session
        );
        $this->assertSame(302, $logoutResponse->getStatusCode());
        $this->assertSame('/login?reason=logged_out', $logoutResponse->getHeader('Location'));
        $this->assertArrayNotHasKey('admin_user_id', $session);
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

        $this->assertSingleActiveNavigationLink($response->getBody(), $expectedActiveHref, $expectedActiveLabel, $uri);
    }

    public function testNestedFinancialReportSubRouteHighlightsFinancialReportInDesktopAndMobileNav(): void
    {
        $failingLedgerEngine = $this->createStub(FinanceLedgerEngineInterface::class);
        $failingLedgerEngine->method('findExpense')
            ->willThrowException(new RuntimeException('Simulated finance ledger error for nested sub-route layout verification'));

        $failingApp = AdminApp::createDefault($this->pdo, [
            'finance_ledger_engine' => $failingLedgerEngine,
        ]);

        // 1. Privileged Admin User on registered nested `/financial-report/expenses/{id}/edit` route
        $adminSession = $this->createSession('admin', 'nav@oceanviewflats.com');
        $nestedUri = '/financial-report/expenses/1/edit';
        $adminResponse = $failingApp->handle(new Request('GET', $nestedUri), $adminSession);

        $this->assertSame(500, $adminResponse->getStatusCode());
        $this->assertSingleActiveNavigationLink(
            $adminResponse->getBody(),
            '/financial-report',
            'Financial Report',
            $nestedUri
        );

        // 2. Non-privileged viewer hitting nested `/financial-report/expenses/new` gets RBAC 403 without leaking or falsely highlighting any link
        $viewerSession = $this->createSession('viewer', 'viewer@oceanviewflats.com');
        $viewerResponse = $this->app->handle(new Request('GET', '/financial-report/expenses/new'), $viewerSession);

        $this->assertSame(403, $viewerResponse->getStatusCode());
        $viewerXPath = $this->createXPath($viewerResponse->getBody());
        foreach (['Primary navigation', 'Mobile navigation'] as $navAriaLabel) {
            $activeNodes = $viewerXPath->query("//header//nav[@aria-label=\"{$navAriaLabel}\"]//a[@aria-current=\"page\"]");
            $this->assertNotFalse($activeNodes);
            $this->assertSame(0, $activeNodes->length, "{$navAriaLabel} must not falsely highlight any link for viewer on /financial-report/expenses/new.");
        }
    }

    public function testNotificationsRouteHighlightsAccountMenuLinksAndDesktopTriggerAcrossRoles(): void
    {
        $roleSessions = [
            'superadmin' => $this->createSession('superadmin', 'super@oceanviewflats.com'),
            'admin' => $this->createSession('admin', 'admin@oceanviewflats.com'),
            'manager' => $this->createSession('manager', 'manager@oceanviewflats.com'),
            'viewer' => $this->createSession('viewer', 'viewer@oceanviewflats.com'),
            'incomplete fail-closed' => [
                'admin_user_id' => 1,
                'csrf_token' => 'csrf_notifications_incomplete',
            ],
        ];

        foreach ($roleSessions as $label => $session) {
            $response = $this->app->handle(new Request('GET', '/notifications'), $session);
            $this->assertSame(200, $response->getStatusCode(), "Expected HTTP 200 on GET /notifications for {$label}.");
            $this->assertNotificationsActiveRouteOrientation($response->getBody(), "/notifications ({$label})");
        }
    }

    public function testNestedNotificationsSubRouteErrorResponsesPreserveAccountMenuActiveOrientation(): void
    {
        // 1. Nested `/notifications/test` RBAC 403 as non-privileged viewer
        $viewerSession = $this->createSession('viewer', 'viewer@oceanviewflats.com');
        $rbacResponse = $this->app->handle(
            new Request('POST', '/notifications/test', [], ['csrf_token' => $viewerSession['csrf_token']]),
            $viewerSession
        );
        $this->assertSame(403, $rbacResponse->getStatusCode());
        $this->assertNotificationsActiveRouteOrientation($rbacResponse->getBody(), 'POST /notifications/test (403)');

        // 2. Nested `/notifications/preferences` kernel 500 error as admin
        $throwingPreferenceRepo = $this->createStub(AdminNotificationPreferenceRepositoryInterface::class);
        $throwingPreferenceRepo->method('findAdminUserById')
            ->willThrowException(new RuntimeException('Simulated notification preference repository failure'));

        $failingApp = AdminApp::createDefault($this->pdo, [
            'notification_preference_repository' => $throwingPreferenceRepo,
        ]);

        $adminSession = $this->createSession('admin', 'admin@oceanviewflats.com');
        $errorResponse = $failingApp->handle(
            new Request('POST', '/notifications/preferences', [], ['csrf_token' => $adminSession['csrf_token']]),
            $adminSession
        );
        $this->assertSame(500, $errorResponse->getStatusCode());
        $this->assertNotificationsActiveRouteOrientation($errorResponse->getBody(), 'POST /notifications/preferences (500)');
    }

    private function assertNotificationsActiveRouteOrientation(string $html, string $context): void
    {
        $xpath = $this->createXPath($html);

        // 1. Zero primary navigation links are highlighted in desktop or mobile nav
        foreach (['Primary navigation', 'Mobile navigation'] as $navAriaLabel) {
            $links = $this->extractNavLinks($xpath, "//header//nav[@aria-label=\"{$navAriaLabel}\"]//a");
            $this->assertNotEmpty($links, "{$navAriaLabel} must render primary links on {$context}.");
            foreach ($links as $link) {
                $this->assertNotSame('/notifications', $link['href'], "{$navAriaLabel} must not contain /notifications on {$context}.");
                $this->assertSame('', $link['element']->getAttribute('aria-current'), "{$navAriaLabel} link '{$link['label']}' must not set aria-current on {$context}.");
                $this->assertNotContains('bg-indigo-50', $this->getClassList($link['element']), "{$navAriaLabel} link '{$link['label']}' must not carry active indigo background on {$context}.");
            }
        }

        // 2. Closed desktop Admin User dropdown trigger carries subtle active tint/ring + semantic data attribute WITHOUT aria-current
        $trigger = $this->requireSingleElement($xpath, '//header//button[@id="admin-user-menu-button"]');
        $this->assertFalse(
            $trigger->hasAttribute('aria-current'),
            "Desktop Admin User trigger button must never set aria-current on {$context}."
        );
        $this->assertSame('true', $trigger->getAttribute('data-admin-user-menu-active'));
        $triggerClasses = $this->getClassList($trigger);
        $this->assertContains('bg-indigo-50', $triggerClasses);
        $this->assertContains('text-indigo-700', $triggerClasses);
        $this->assertContains('ring-1', $triggerClasses);
        $this->assertContains('ring-indigo-200', $triggerClasses);

        $triggerName = $this->requireSingleElement($xpath, './/span[@data-admin-trigger-name="true"]', $trigger);
        $triggerNameClasses = $this->getClassList($triggerName);
        $this->assertContains('text-indigo-700', $triggerNameClasses);
        $this->assertContains('font-semibold', $triggerNameClasses);

        $triggerChevron = $this->requireSingleElement($xpath, './/*[local-name()="svg" and @id="admin-user-menu-chevron"]', $trigger);
        $this->assertContains('text-indigo-600', $this->getClassList($triggerChevron));

        // 3. Desktop dropdown Notifications link carries aria-current="page" and active indigo styling
        $desktopNotifications = $this->requireSingleElement(
            $xpath,
            '//header//div[@id="admin-user-menu"]//a[@href="/notifications" and @role="menuitem"]'
        );
        $this->assertSame('page', $desktopNotifications->getAttribute('aria-current'));
        $desktopNotifClasses = $this->getClassList($desktopNotifications);
        $this->assertContains('bg-indigo-50', $desktopNotifClasses);
        $this->assertContains('text-indigo-700', $desktopNotifClasses);
        $this->assertContains('font-semibold', $desktopNotifClasses);

        // 4. Mobile drawer account section Notifications link carries aria-current="page" and active indigo styling
        $mobileNotifications = $this->requireSingleElement(
            $xpath,
            '//header//div[@id="mobile-menu"]//div[@data-mobile-account-section="true"]//a[@href="/notifications"]'
        );
        $this->assertSame('page', $mobileNotifications->getAttribute('aria-current'));
        $mobileNotifClasses = $this->getClassList($mobileNotifications);
        $this->assertContains('bg-indigo-50', $mobileNotifClasses);
        $this->assertContains('text-indigo-700', $mobileNotifClasses);
        $this->assertContains('font-semibold', $mobileNotifClasses);
    }

    private function assertSingleActiveNavigationLink(
        string $html,
        string $expectedActiveHref,
        string $expectedActiveLabel,
        string $uri
    ): void {
        $xpath = $this->createXPath($html);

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

        // On non-account routes, desktop trigger and Notifications links remain inactive
        $trigger = $this->requireSingleElement($xpath, '//header//button[@id="admin-user-menu-button"]');
        $this->assertFalse($trigger->hasAttribute('aria-current'));
        $this->assertFalse($trigger->hasAttribute('data-admin-user-menu-active'));
        $triggerClasses = $this->getClassList($trigger);
        $this->assertNotContains('bg-indigo-50', $triggerClasses);
        $this->assertNotContains('ring-indigo-200', $triggerClasses);

        $desktopNotifications = $this->requireSingleElement(
            $xpath,
            '//header//div[@id="admin-user-menu"]//a[@href="/notifications" and @role="menuitem"]'
        );
        $this->assertFalse($desktopNotifications->hasAttribute('aria-current'));
        $this->assertNotContains('bg-indigo-50', $this->getClassList($desktopNotifications));

        $mobileNotifications = $this->requireSingleElement(
            $xpath,
            '//header//div[@id="mobile-menu"]//div[@data-mobile-account-section="true"]//a[@href="/notifications"]'
        );
        $this->assertFalse($mobileNotifications->hasAttribute('aria-current'));
        $this->assertNotContains('bg-indigo-50', $this->getClassList($mobileNotifications));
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
            'NotificationController (/notifications)' => ['uri' => '/notifications', 'role' => 'admin', 'expectedStatus' => 200],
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

        foreach ([
            '.lg\\:flex',
            '.lg\\:hidden',
            '.xl\\:inline-block',
            '.whitespace-nowrap',
            '.shrink-0',
            '.w-px',
            '.max-w-36',
            '.truncate',
            '.w-64',
            '.top-full',
            '.rotate-180',
            '.bg-amber-50',
            '.text-amber-800',
            '.border-amber-200',
            '.border-indigo-200',
            '.ring-1',
            '.ring-indigo-200',
            '.hover\\:bg-indigo-100',
            '.focus-visible\\:bg-indigo-100',
            '.focus-visible\\:ring-inset',
            '.text-indigo-600',
            '.space-y-0\\.5',
            '.space-y-3',
            '.gap-2\\.5',
            '.object-cover',
        ] as $selector) {
            $this->assertStringContainsString(
                $selector,
                $css,
                "Compiled admin.css must contain utility selector '{$selector}'."
            );
        }
    }

    public function testDeterministicAvatarDataConsistentAcrossAllSlotsAndRoutesForSameAdminUser(): void
    {
        $session = [
            'admin_user_id' => 7,
            'admin_user_name' => 'Elena Vargas',
            'admin_user_email' => 'elena.vargas@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'csrf_avatar_consistency',
        ];

        $routes = [
            '/',
            '/reservations',
            '/reservations/ovf_nav_test_001',
            '/rates',
            '/calendar-blocks',
            '/calendar/blocks',
            '/notifications',
            '/financial-report',
            '/audit-logs',
            '/audit-logs/1',
        ];

        $canonicalAvatarData = null;

        foreach ($routes as $uri) {
            $response = $this->app->handle(new Request('GET', $uri), $session);
            $this->assertSame(200, $response->getStatusCode(), "Expected HTTP 200 for {$uri}");

            $slotData = $this->extractAvatarSlots($response->getBody());
            $this->assertSame(['desktop-trigger', 'desktop-menu', 'mobile-drawer'], array_keys($slotData));

            foreach ($slotData as $slotName => $slot) {
                $this->assertSame(
                    'EV',
                    $slot['initials'],
                    "Slot '{$slotName}' on {$uri} must preserve SSR initials fallback."
                );
                $this->assertValidComplexity8AvatarData($slot['avatarData'], "{$uri} ({$slotName})");

                if ($canonicalAvatarData === null) {
                    $canonicalAvatarData = $slot['avatarData'];
                } else {
                    $this->assertSame(
                        $canonicalAvatarData,
                        $slot['avatarData'],
                        "Slot '{$slotName}' on {$uri} must emit identical data-avatar-data for the same Admin User."
                    );
                }
            }
        }

        // Email normalization (case & surrounding whitespace) must yield the exact same deterministic avatar code
        $normalizedVariantSession = [
            'admin_user_id' => 99,
            'admin_user_name' => 'Elena V.',
            'admin_user_email' => '  ELENA.VARGAS@OceanViewFlats.COM  ',
            'admin_user_role' => 'admin',
            'csrf_token' => 'csrf_avatar_norm',
        ];
        $variantResponse = $this->app->handle(new Request('GET', '/'), $normalizedVariantSession);
        $this->assertSame(200, $variantResponse->getStatusCode());
        $variantSlots = $this->extractAvatarSlots($variantResponse->getBody());
        $this->assertSame(
            $canonicalAvatarData,
            $variantSlots['desktop-trigger']['avatarData'],
            'Normalized email identity must produce the same deterministic data-avatar-data regardless of casing or display name.'
        );
    }

    public function testDistinctAdminUsersAndIdentityFallbacksReceiveDistinctValidAvatarData(): void
    {
        // 1. Distinct email addresses -> distinct valid codes
        $sessionA = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Shared Name',
            'admin_user_email' => 'alice@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'csrf_a',
        ];
        $userAResp = $this->app->handle(new Request('GET', '/'), $sessionA);

        $sessionB = [
            'admin_user_id' => 2,
            'admin_user_name' => 'Shared Name',
            'admin_user_email' => 'bob@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'csrf_b',
        ];
        $userBResp = $this->app->handle(new Request('GET', '/'), $sessionB);

        $codeA = $this->extractAvatarSlots($userAResp->getBody())['desktop-trigger']['avatarData'];
        $codeB = $this->extractAvatarSlots($userBResp->getBody())['desktop-trigger']['avatarData'];
        $this->assertValidComplexity8AvatarData($codeA, 'alice@oceanviewflats.com');
        $this->assertValidComplexity8AvatarData($codeB, 'bob@oceanviewflats.com');
        $this->assertNotSame($codeA, $codeB, 'Distinct Admin User emails must produce distinct avatarData codes.');

        // 2. Missing email falls back to numeric Admin User ID
        $sessionId11 = [
            'admin_user_id' => 11,
            'admin_user_name' => 'Sofia Mendoza',
            'admin_user_role' => 'manager',
            'csrf_token' => 'csrf_id_11',
        ];
        $idOnly11Resp = $this->app->handle(new Request('GET', '/'), $sessionId11);

        $sessionId12 = [
            'admin_user_id' => 12,
            'admin_user_name' => 'Sofia Mendoza',
            'admin_user_role' => 'manager',
            'csrf_token' => 'csrf_id_12',
        ];
        $idOnly12Resp = $this->app->handle(new Request('GET', '/'), $sessionId12);

        $slots11 = $this->extractAvatarSlots($idOnly11Resp->getBody());
        $slots12 = $this->extractAvatarSlots($idOnly12Resp->getBody());
        $this->assertValidComplexity8AvatarData($slots11['desktop-trigger']['avatarData'], 'id=11');
        $this->assertValidComplexity8AvatarData($slots12['desktop-trigger']['avatarData'], 'id=12');
        $this->assertSame($slots11['desktop-trigger']['avatarData'], $slots11['desktop-menu']['avatarData']);
        $this->assertSame($slots11['desktop-trigger']['avatarData'], $slots11['mobile-drawer']['avatarData']);
        $this->assertNotSame(
            $slots11['desktop-trigger']['avatarData'],
            $slots12['desktop-trigger']['avatarData'],
            'When email is absent, distinct numeric Admin User IDs must produce distinct avatarData codes.'
        );

        // 3. Missing email and missing numeric ID falls back to display name (still deterministic across all 3 slots)
        $sessionNameAlpha = [
            'admin_user_id' => 'non-numeric',
            'admin_user_name' => 'Camila Torres',
            'admin_user_role' => 'viewer',
            'csrf_token' => 'csrf_name_alpha',
        ];
        $nameOnlyAlphaResp = $this->app->handle(new Request('GET', '/audit-logs'), $sessionNameAlpha);

        $sessionNameBeta = [
            'admin_user_id' => 'non-numeric',
            'admin_user_name' => 'Mateo Silva',
            'admin_user_role' => 'viewer',
            'csrf_token' => 'csrf_name_beta',
        ];
        $nameOnlyBetaResp = $this->app->handle(new Request('GET', '/audit-logs'), $sessionNameBeta);
        $this->assertSame(403, $nameOnlyAlphaResp->getStatusCode());
        $this->assertSame(403, $nameOnlyBetaResp->getStatusCode());

        $slotsAlpha = $this->extractAvatarSlots($nameOnlyAlphaResp->getBody());
        $slotsBeta = $this->extractAvatarSlots($nameOnlyBetaResp->getBody());
        $this->assertSame('CT', $slotsAlpha['desktop-trigger']['initials']);
        $this->assertSame('MS', $slotsBeta['desktop-trigger']['initials']);
        $this->assertValidComplexity8AvatarData($slotsAlpha['desktop-trigger']['avatarData'], 'name=Camila Torres');
        $this->assertValidComplexity8AvatarData($slotsBeta['desktop-trigger']['avatarData'], 'name=Mateo Silva');
        $this->assertNotSame(
            $slotsAlpha['desktop-trigger']['avatarData'],
            $slotsBeta['desktop-trigger']['avatarData'],
            'When email and numeric ID are absent, distinct display names must produce distinct avatarData codes.'
        );
    }

    /**
     * @return array<string, array{avatarData: string, initials: string}>
     */
    private function extractAvatarSlots(string $html): array
    {
        $xpath = $this->createXPath($html);
        $expectedSlots = [
            'desktop-trigger' => '//header//button[@id="admin-user-menu-button"]//*[@data-admin-avatar-slot="desktop-trigger"]',
            'desktop-menu' => '//header//div[@id="admin-user-menu"]//*[@data-admin-avatar-slot="desktop-menu"]',
            'mobile-drawer' => '//header//div[@id="mobile-menu"]//*[@data-admin-avatar-slot="mobile-drawer"]',
        ];

        $result = [];
        foreach ($expectedSlots as $slotName => $query) {
            $slotEl = $this->requireSingleElement($xpath, $query);
            $this->assertTrue(
                $slotEl->hasAttribute('data-avatar-data'),
                "Avatar slot '{$slotName}' must emit a data-avatar-data attribute."
            );
            $result[$slotName] = [
                'avatarData' => $slotEl->getAttribute('data-avatar-data'),
                'initials' => trim($slotEl->textContent),
            ];
        }

        return $result;
    }

    private function assertValidComplexity8AvatarData(string $code, string $context): void
    {
        $this->assertMatchesRegularExpression(
            '/^[0-9a-z]+(?:-[0-9a-z]+){9}$/',
            $code,
            "Avatar data for {$context} must contain 10 lowercase base-36 segments (complexity = 8), got '{$code}'."
        );

        $parts = explode('-', $code);
        $this->assertCount(10, $parts);

        $xAxis = intval($parts[0], 36);
        $yAxis = intval($parts[1], 36);

        $this->assertGreaterThanOrEqual(0, $xAxis, "xAxis out of lower bound for {$context}");
        $this->assertLessThan(128, $xAxis, "xAxis must be < 2^(8-1)=128 for {$context}");
        $this->assertGreaterThanOrEqual(1, $yAxis, "yAxis must be >= 1 for {$context}");
        $this->assertLessThan(256, $yAxis, "yAxis must be < 2^8=256 for {$context}");

        for ($i = 2; $i < 10; $i++) {
            $rgb = intval($parts[$i], 36);
            $this->assertGreaterThanOrEqual(0, $rgb, "Row color {$i} out of lower bound for {$context}");
            $this->assertLessThanOrEqual(0xFFFFFF, $rgb, "Row color {$i} must fit 24-bit RGB for {$context}");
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

        foreach (['//header//div[@id="admin-user-menu"]', '//header//div[@id="mobile-menu"]'] as $surfaceXPath) {
            $emailNodes = $xpath->query($surfaceXPath . '//*[@data-admin-user-email="true"]');
            $this->assertNotFalse($emailNodes);

            if ($expectedEmail !== '') {
                $this->assertSame(1, $emailNodes->length, "Expected exactly 1 email row inside {$surfaceXPath}.");
                $emailNode = $emailNodes->item(0);
                $this->assertInstanceOf(DOMElement::class, $emailNode);
                $this->assertSame($expectedEmail, trim($emailNode->textContent));
            } else {
                $this->assertSame(0, $emailNodes->length, "Expected email row to be omitted inside {$surfaceXPath} when session email is empty.");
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
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($dom);
    }

    private function requireSingleElement(DOMXPath $xpath, string $query, ?DOMElement $contextNode = null): DOMElement
    {
        $nodes = $contextNode !== null ? $xpath->query($query, $contextNode) : $xpath->query($query);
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
