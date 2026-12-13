<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration;

use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Integration test suite for Ticket #123, Ticket #124 & Ticket #125:
 * - Global Animated Top Progress Bar with Debounced HTMX Request Counter (#123).
 * - Immediate Button-Level Mutation Locking and Double-Submit Protection (#124).
 * - Asynchronous Error Resiliency (Red Bar Flash & Floating Alert Banner) (#125).
 *
 * Verifies that all primary administrative authenticated pages render:
 * 1. Pinned top progress bar (#global-progress-bar) with Tailwind classes and ARIA attributes.
 * 2. Keyframe animations for indeterminate shimmer and prefers-reduced-motion media query.
 * 3. Preserved explicit .htmx-indicator rules.
 * 4. Client-side HTMX lifecycle script handling htmx:beforeRequest and htmx:afterRequest
 *    with an activeRequests counter, 150ms debounce threshold, and width transitions.
 * 5. Button-level mutation locking CSS rules for in-flight requests.
 * 6. Client-side mutating request detection (POST, DELETE, PUT) and trigger lock/unlock lifecycle hooks.
 * 7. Global alert container (#global-alert-container) with role="alert" and aria-live="assertive".
 * 8. Asynchronous error resilience script handling htmx:responseError and htmx:sendError,
 *    flashing bg-rose-500, displaying floating toast alert, and releasing mutation locks.
 */
final class AdminLayoutAsyncIndicatorTest extends TestCase
{
    private PDO $pdo;
    private AdminApp $app;
    private string $adminJs;
    private string $adminCss;

    /**
     * @var array<string, mixed>
     */
    private array $authenticatedSession;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
        $this->app = AdminApp::createDefault($this->pdo);

        $assetsDir = dirname(__DIR__, 2) . '/public/assets';
        $this->adminJs = (string) file_get_contents($assetsDir . '/admin.js');
        $this->adminCss = (string) file_get_contents($assetsDir . '/admin.css');

        $this->authenticatedSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'secure_csrf_token_async_indicator_test',
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function authenticatedRoutesProvider(): array
    {
        return [
            'Dashboard Hub' => ['/'],
            'Reservations Ledger' => ['/reservations'],
            'Property Rates' => ['/rates'],
            'Calendar Maintenance Blocks' => ['/calendar-blocks'],
        ];
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testAuthenticatedRoutesRenderGlobalProgressBarElement(string $route): void
    {
        $request = new Request('GET', $route);
        $response = $this->app->handle($request, $this->authenticatedSession);

        $this->assertSame(200, $response->getStatusCode(), "Expected HTTP 200 for authenticated GET {$route}");
        $html = $response->getBody();

        // 1. Progress bar element existence and ID
        $this->assertStringContainsString('id="global-progress-bar"', $html);

        // 2. Accessibility attributes
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
        $this->assertStringContainsString('aria-label="Loading"', $html);

        // 3. Tailwind styling and initial state
        $this->assertStringContainsString('fixed top-0 left-0 w-full h-1 bg-indigo-600 z-50 pointer-events-none transition-all duration-300 ease-out opacity-0', $html);
        $this->assertStringContainsString('w-full', $html);
        $this->assertStringContainsString('style="width: 0%;"', $html);
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testAuthenticatedRoutesIncludeHtmxLifecycleScript(string $route): void
    {
        $request = new Request('GET', $route);
        $response = $this->app->handle($request, $this->authenticatedSession);

        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Layout loads external local admin.js (no inline <script> blocks under strict CSP)
        $this->assertStringContainsString('<script src="/assets/admin.js"></script>', $html);
        $this->assertStringNotContainsString('<script>', $html);

        // 1. HTMX lifecycle listeners in /assets/admin.js
        $this->assertStringContainsString('htmx:beforeRequest', $this->adminJs);
        $this->assertStringContainsString('htmx:afterRequest', $this->adminJs);

        // 2. Active requests counter
        $this->assertStringContainsString('activeRequests', $this->adminJs);

        // 3. 150ms debounce logic
        $this->assertStringContainsString('150', $this->adminJs);
        $this->assertStringContainsString('150ms debounce', $this->adminJs);

        // 4. Smooth progression markers (25% -> 60% -> 85% -> 100% -> 0%)
        $this->assertStringContainsString('25%', $this->adminJs);
        $this->assertStringContainsString('60%', $this->adminJs);
        $this->assertStringContainsString('85%', $this->adminJs);
        $this->assertStringContainsString('100%', $this->adminJs);
        $this->assertStringContainsString('0%', $this->adminJs);
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testAuthenticatedRoutesIncludeShimmerAndAccessibilityStyles(string $route): void
    {
        $request = new Request('GET', $route);
        $response = $this->app->handle($request, $this->authenticatedSession);

        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Layout loads compiled local admin.css
        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/admin.css">', $html);

        // 1. Shimmer animation keyframes, reachable selector, and theme variables
        $this->assertStringContainsString('@keyframes progress-shimmer', $this->adminCss);
        $this->assertStringContainsString('#global-progress-bar.loading', $this->adminCss);
        $this->assertStringContainsString('body.htmx-request #global-progress-bar', $this->adminCss);
        $this->assertStringContainsString('var(--color-indigo-600,#4f46e5)', $this->adminCss);
        $this->assertStringContainsString('var(--color-indigo-400,#818cf8)', $this->adminCss);

        // 2. Reduced motion media query
        $this->assertStringContainsString('prefers-reduced-motion:reduce', $this->adminCss);
        $this->assertStringContainsString('animation:none!important', $this->adminCss);

        // 3. Preserved existing .htmx-indicator rules
        $this->assertStringContainsString('.htmx-indicator{display:none}', $this->adminCss);
        $this->assertStringContainsString('.htmx-request .htmx-indicator', $this->adminCss);
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testAuthenticatedRoutesIncludeButtonMutationLockStyles(string $route): void
    {
        $request = new Request('GET', $route);
        $response = $this->app->handle($request, $this->authenticatedSession);

        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/admin.css">', $html);

        // 1. Selector targeting mutation buttons and submit controls
        $this->assertStringContainsString('.htmx-request:is(button,[type=submit],a[hx-post],a[hx-delete],a[hx-put])', $this->adminCss);
        $this->assertStringContainsString('form.htmx-request button[type=submit]', $this->adminCss);
        $this->assertStringContainsString('form.htmx-request input[type=submit]', $this->adminCss);

        // 2. Button mutation lock styling rules
        $this->assertStringContainsString('pointer-events:none!important', $this->adminCss);
        $this->assertStringContainsString('opacity:.75!important', $this->adminCss);
        $this->assertStringContainsString('cursor:wait!important', $this->adminCss);
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testAuthenticatedRoutesIncludeMutationLockingLifecycleScript(string $route): void
    {
        $request = new Request('GET', $route);
        $response = $this->app->handle($request, $this->authenticatedSession);

        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        $this->assertStringContainsString('<script src="/assets/admin.js"></script>', $html);

        // 1. Mutating HTTP verb detection (POST, DELETE, PUT)
        $this->assertStringContainsString('isMutatingVerb', $this->adminJs);
        $this->assertStringContainsString('post', $this->adminJs);
        $this->assertStringContainsString('delete', $this->adminJs);
        $this->assertStringContainsString('put', $this->adminJs);

        // 2. HTMX lifecycle hooks and error handlers for locking/unlocking
        $this->assertStringContainsString('htmx:beforeRequest', $this->adminJs);
        $this->assertStringContainsString('htmx:afterRequest', $this->adminJs);
        $this->assertStringContainsString('htmx:sendError', $this->adminJs);
        $this->assertStringContainsString('htmx:responseError', $this->adminJs);

        // 3. Trigger locking and unlocking logic
        $this->assertStringContainsString('requestConfig', $this->adminJs);
        $this->assertStringContainsString('verb', $this->adminJs);
        $this->assertStringContainsString('button[type="submit"]', $this->adminJs);
        $this->assertStringContainsString('input[type="submit"]', $this->adminJs);
        $this->assertStringContainsString('data-mutation-locked', $this->adminJs);
        $this->assertStringContainsString('lockMutatingTriggers', $this->adminJs);
        $this->assertStringContainsString('unlockMutatingTriggers', $this->adminJs);
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testAuthenticatedRoutesRenderGlobalAlertContainer(string $route): void
    {
        $request = new Request('GET', $route);
        $response = $this->app->handle($request, $this->authenticatedSession);

        $this->assertSame(200, $response->getStatusCode(), "Expected HTTP 200 for authenticated GET {$route}");
        $html = $response->getBody();

        // 1. Alert container element existence and ID
        $this->assertStringContainsString('id="global-alert-container"', $html);

        // 2. Accessibility and localization attributes
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('aria-live="assertive"', $html);
        $this->assertStringContainsString('data-msg-error="Network or server error occurred. Please try again."', $html);
        $this->assertStringContainsString('data-msg-dismiss="Dismiss alert"', $html);

        // 3. Tailwind positioning and layout classes
        $this->assertStringContainsString('fixed top-4 right-4 z-50 pointer-events-none space-y-2', $html);
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testAuthenticatedRoutesIncludeErrorResilienceLifecycleScript(string $route): void
    {
        $request = new Request('GET', $route);
        $response = $this->app->handle($request, $this->authenticatedSession);

        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        $this->assertStringContainsString('<script src="/assets/admin.js"></script>', $html);
        $this->assertStringContainsString('Network or server error occurred. Please try again.', $html);
        $this->assertStringContainsString('Dismiss alert', $html);

        // 1. HTMX error event handlers
        $this->assertStringContainsString('htmx:responseError', $this->adminJs);
        $this->assertStringContainsString('htmx:sendError', $this->adminJs);

        // 2. Error handling clears/decrements activeRequests counter
        $this->assertStringContainsString('decrementActiveRequests', $this->adminJs);

        // 3. HTTP 500+ / network error detection
        $this->assertStringContainsString('status >= 500', $this->adminJs);

        // 4. Progress bar rose error flash and duration
        $this->assertStringContainsString('bg-rose-500', $this->adminJs);
        $this->assertStringContainsString('bg-indigo-600', $this->adminJs);
        $this->assertStringContainsString('1200', $this->adminJs);

        // 5. Floating alert toast creation, localization data-msg reading, and Tailwind rose tokens
        $this->assertStringContainsString('global-alert-container', $this->adminJs);
        $this->assertStringContainsString('bg-rose-50', $this->adminJs);
        $this->assertStringContainsString('border-rose-200', $this->adminJs);
        $this->assertStringContainsString('text-rose-800', $this->adminJs);
        $this->assertStringContainsString('data-msg-error', $this->adminJs);
        $this->assertStringContainsString('data-msg-dismiss', $this->adminJs);

        // 6. Toast auto-dismiss duration (4000ms)
        $this->assertStringContainsString('4000', $this->adminJs);

        // 7. Mutation lock release on error for user retry
        $this->assertStringContainsString('unlockAllButtons', $this->adminJs);
    }

    #[DataProvider('authenticatedRoutesProvider')]
    public function testUnauthenticatedRequestsRedirectToLogin(string $route): void
    {
        $request = new Request('GET', $route);
        $emptySession = [];
        $response = $this->app->handle($request, $emptySession);

        $this->assertSame(302, $response->getStatusCode(), "Unauthenticated GET {$route} must redirect");
        $this->assertSame('/login', $response->getHeader('Location'));
    }

    public function testLayoutChecksHtml5FormValidityBeforeLockingAndStacksGlobalAlertsAboveModals(): void
    {
        $response = $this->app->handle(new Request('GET', '/financial-report'), $this->authenticatedSession);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        $this->assertStringContainsString('<script src="/assets/admin.js"></script>', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/admin.css">', $html);

        // 1. Prevent premature button locking when HTML5 form constraint validation fails
        $this->assertStringContainsString('checkValidity', $this->adminJs);

        // 2. Global progress bar and alert container stack above z-40/z-50 modals via explicit z-index
        $this->assertStringContainsString('z-index:70', $this->adminCss);

        // 3. Surface non-422 4xx errors (e.g. 403 CSRF) via handleAsyncError()
        $this->assertStringContainsString('status >= 400 && status !== 422', $this->adminJs);
    }

    public function testHtmxErrorHandlerReadsErrorRefHeaderAndPreservesAdr0005NoSwapContract(): void
    {
        $response = $this->app->handle(new Request('GET', '/reservations'), $this->authenticatedSession);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // 1. ADR 0005 strict HTMX no-swap configuration for 4xx/5xx responses remains intact
        $this->assertStringContainsString('{"code": "[45]..", "swap": false, "error": true}', $html);
        $this->assertStringContainsString('"allowEval": false', $html);
        $this->assertStringContainsString('"allowScriptTags": false', $html);
        $this->assertStringNotContainsString('<script>', $html);

        // 2. Client-side htmx:responseError reads X-Error-Ref header and formats toast message
        $this->assertStringContainsString('getResponseHeader("X-Error-Ref")', $this->adminJs);
        $this->assertStringContainsString('function showFloatingAlert(customMessage, errorRef)', $this->adminJs);
        $this->assertStringContainsString('function handleAsyncError(errorRef)', $this->adminJs);
        $this->assertStringContainsString('showFloatingAlert(undefined, errorRef)', $this->adminJs);
        $this->assertStringContainsString('Ref: ${trimmedRef}', $this->adminJs);
        $this->assertSame(1, substr_count($this->adminJs, 'data-msg-error'));

        // 3. Assertive floating alert toast & mutation lock release remain preserved
        $this->assertStringContainsString('flashErrorProgressBar();', $this->adminJs);
        $this->assertStringContainsString('unlockAllButtons();', $this->adminJs);
        $this->assertStringContainsString('messageSpan.textContent = messageText;', $this->adminJs);
    }
}
