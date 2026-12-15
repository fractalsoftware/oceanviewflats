<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Audit\AuditLogger;
use OceanViewFlats\Admin\Auth\AuthService;
use OceanViewFlats\Admin\Auth\InMemoryIpRateLimiter;
use OceanViewFlats\Admin\Auth\IpRateLimiterInterface;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Http\ServerErrorHandler;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Admin\Tests\Support\ErrorHandlingTestHelper;
use OceanViewFlats\Admin\Views\ViewRenderer;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillment;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillmentInterface;
use OceanViewFlats\Domain\Fulfillment\CondominiumClearanceSyncInterface;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Reservation\Search\ReservationSearchInterface;
use OceanViewFlats\Infrastructure\Reservation\TransactionalLifecycleEventPublisherAdapter;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class AdminAppTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
    }

    public function testVersionReturnsSemanticVersion(): void
    {
        $this->assertSame('1.0.0', AdminApp::getVersion());
        $this->assertSame('1.0.0', AdminApp::VERSION);
    }

    public function testKernelConstructionWithDefaultDependencies(): void
    {
        $app = AdminApp::createDefault($this->pdo);

        $this->assertInstanceOf(AdminApp::class, $app);

        $session = [];
        $request = new Request('GET', '/login');
        $response = $app->handle($request, $session);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Sign in', $response->getBody());
    }

    public function testKernelConstructionWithOptionsOverridesAppliedViaBehavior(): void
    {
        // 1. Custom rate limiter override: pre-exhaust attempts for client IP
        $rateLimiter = new InMemoryIpRateLimiter(maxAttempts: 1);
        $rateLimiter->recordFailure('127.0.0.1');

        // 2. Custom audit logger override with dedicated separate PDO database
        $auditPdo = StrictMysqlPdo::sqliteMemory();
        $auditPdo->exec('
            CREATE TABLE admin_audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                action TEXT NOT NULL,
                entity_type TEXT NOT NULL,
                entity_id TEXT NOT NULL,
                payload_before TEXT DEFAULT NULL,
                payload_after TEXT DEFAULT NULL,
                admin_user_id INTEGER DEFAULT NULL,
                ip_address TEXT DEFAULT NULL,
                user_agent TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
        ');
        $auditLogger = new AuditLogger($auditPdo);

        // 3. Custom CSV pricing path override
        $tempCsv = tempnam(sys_get_temp_dir(), 'rates_') . '.csv';
        file_put_contents(
            $tempCsv,
            "property_id,start_date,end_date,nightly_rate_cop,minimum_stay\n1707,2026-12-01,2026-12-10,888777,2\n"
        );

        $customDomain = 'https://custom-admin-test.example.com';

        $app = AdminApp::createDefault($this->pdo, [
            'rate_limiter' => $rateLimiter,
            'audit_logger' => $auditLogger,
            'csv_path' => $tempCsv,
            'public_site_url' => $customDomain,
        ]);

        $this->assertInstanceOf(AdminApp::class, $app);

        // Verify Rate Limiter override behavior: POST /login is rejected with rate-limited status
        $session = ['csrf_token' => 'test-csrf-token'];
        $loginRequest = new Request(
            method: 'POST',
            uri: '/login',
            post: [
                'email' => 'admin@oceanviewflats.com',
                'password' => 'WrongPassword!',
                'csrf_token' => 'test-csrf-token',
            ],
            server: ['REMOTE_ADDR' => '127.0.0.1']
        );
        $loginResponse = $app->handle($loginRequest, $session);
        $this->assertSame(429, $loginResponse->getStatusCode());
        $this->assertStringContainsString('Too many failed login attempts', $loginResponse->getBody());

        // Verify Audit Logger override behavior: failure was logged to $auditPdo
        $stmt = $auditPdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'login_failure'");
        $this->assertInstanceOf(\PDOStatement::class, $stmt);
        $auditCount = (int) $stmt->fetchColumn();
        $this->assertSame(1, $auditCount);

        // Verify CSV path propagation override behavior: quote calculation uses custom CSV rate ($888,777 * 2 nights = $1,777,554)
        $quoteSession = [
            'admin_user_id' => 1,
            'admin_user_role' => 'admin',
            'csrf_token' => 'quote-token',
        ];
        $quoteRequest = new Request(
            method: 'POST',
            uri: '/reservations/quote-preview',
            post: [
                'property_id' => '1707',
                'check_in' => '2026-12-01',
                'check_out' => '2026-12-03',
                'source' => 'manual_override',
                'csrf_token' => 'quote-token',
            ]
        );
        $quoteResponse = $app->handle($quoteRequest, $quoteSession);
        $this->assertSame(200, $quoteResponse->getStatusCode());
        $this->assertStringContainsString('1,777,554', $quoteResponse->getBody());
        $this->assertStringContainsString('1877554', $quoteResponse->getBody());

        // Verify public site URL override behavior: registry link contains custom site domain
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status)
            VALUES ('res_custom_url_test', '1707', 'Guest', 'guest@example.com', '123', '2026-10-01', '2026-10-05', 1000, 'confirmed');
        ");
        $registrySession = [
            'admin_user_id' => 1,
            'csrf_token' => 'reg-token',
        ];
        $registryRequest = new Request('GET', '/reservations/res_custom_url_test/registry');
        $registryResponse = $app->handle($registryRequest, $registrySession);
        $this->assertSame(200, $registryResponse->getStatusCode());
        $this->assertStringContainsString($customDomain, $registryResponse->getBody());

        @unlink($tempCsv);
    }

    public function testAllTwentySevenRoutesAreRegistered(): void
    {
        $app = AdminApp::createDefault($this->pdo);

        $expectedRoutes = [
            // Static routes (15)
            ['GET', '/login'],
            ['POST', '/login'],
            ['POST', '/logout'],
            ['GET', '/'],
            ['GET', '/reservations'],
            ['GET', '/reservations/new'],
            ['POST', '/reservations/quote-preview'],
            ['POST', '/reservations/create-manual'],
            ['GET', '/rates'],
            ['GET', '/rates/new'],
            ['POST', '/rates'],
            ['POST', '/rates/seed-from-csv'],
            ['GET', '/calendar-blocks'],
            ['GET', '/calendar-blocks/new'],
            ['POST', '/calendar-blocks'],
            ['GET', '/financial-report'],
            ['GET', '/financial-report/export/expenses.csv'],
            ['GET', '/financial-report/export/reservations.csv'],
            ['GET', '/financial-report/expenses/new'],
            ['POST', '/financial-report/expenses'],
            ['GET', '/notifications'],
            ['POST', '/notifications/preferences'],
            ['POST', '/notifications/test'],

            // Dynamic routes
            ['POST', '/notifications/team/3/preferences'],
            ['GET', '/reservations/res_test_uid'],
            ['GET', '/reservations/res_test_uid/registry'],
            ['POST', '/reservations/res_test_uid/registry/complete'],
            ['POST', '/reservations/res_test_uid/door-code/override'],
            ['POST', '/reservations/res_test_uid/door-code/regenerate'],
            ['GET', '/reservations/res_test_uid/cancel-modal'],
            ['POST', '/reservations/res_test_uid/cancel'],
            ['GET', '/rates/42/edit'],
            ['POST', '/rates/42'],
            ['DELETE', '/rates/42'],
            ['DELETE', '/calendar-blocks/42'],
            ['POST', '/calendar-blocks/42/delete'],
            ['POST', '/calendar-blocks/42/release'],
            ['GET', '/financial-report/expenses/42/edit'],
            ['POST', '/financial-report/expenses/42'],
            ['DELETE', '/financial-report/expenses/42'],
            ['POST', '/financial-report/expenses/42/delete'],
        ];

        $this->assertCount(41, $expectedRoutes);

        foreach ($expectedRoutes as [$method, $path]) {
            $session = ['admin_user_id' => 1];
            // Non-mutating OPTIONS request to inspect router registration and advertised Allow headers
            $request = new Request('OPTIONS', $path);
            $response = $app->handle($request, $session);

            $this->assertSame(405, $response->getStatusCode(), "Route {$method} {$path} returned {$response->getStatusCode()} instead of 405");
            $allow = $response->getHeaders()['Allow'] ?? '';
            $this->assertStringContainsString($method, $allow, "Route {$method} {$path} does not advertise {$method} in Allow header: '{$allow}'");
        }

        // Verify unregistered routes return 404
        $session = ['admin_user_id' => 1];
        $unknownRouteResponse = $app->handle(new Request('OPTIONS', '/completely-unknown-route'), $session);
        $this->assertSame(404, $unknownRouteResponse->getStatusCode());

        $unknownSubpathResponse = $app->handle(new Request('OPTIONS', '/reservations/res_test_uid/unknown-subpath'), $session);
        $this->assertSame(404, $unknownSubpathResponse->getStatusCode());
    }

    public function testHandleRedirectsUnauthenticatedRequestsOnProtectedRoutesToLogin(): void
    {
        $app = AdminApp::createDefault($this->pdo);

        $session = [];
        $request = new Request('GET', '/');
        $response = $app->handle($request, $session);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);

        $requestReservations = new Request('GET', '/reservations');
        $responseReservations = $app->handle($requestReservations, $session);

        $this->assertSame(302, $responseReservations->getStatusCode());
        $this->assertSame('/login', $responseReservations->getHeaders()['Location'] ?? null);
    }

    public function testHandleCorrectlyDispatchesAuthenticatedRequestsToDashboard(): void
    {
        $app = AdminApp::createDefault($this->pdo);

        $session = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'dummy-token',
        ];
        $request = new Request('GET', '/');
        $response = $app->handle($request, $session);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Dashboard', $response->getBody());
        $this->assertStringContainsString('Manuel Admin', $response->getBody());
    }

    public function testHandleDispatchesPublicWhitelistedRoutesWithoutAuthentication(): void
    {
        $app = AdminApp::createDefault($this->pdo);

        $session = [];
        $request = new Request('GET', '/login');
        $response = $app->handle($request, $session);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Sign in', $response->getBody());
    }

    public function testHandleReturns404ForUnknownRoutes(): void
    {
        $app = AdminApp::createDefault($this->pdo);

        $session = ['admin_user_id' => 1];
        $request = new Request('GET', '/unknown-route-that-does-not-exist');
        $response = $app->handle($request, $session);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('404 Not Found', $response->getBody());

        // Verify obsolete manual booking route returns 404
        $obsoleteRequest = new Request('GET', '/bookings/manual');
        $obsoleteResponse = $app->handle($obsoleteRequest, $session);

        $this->assertSame(404, $obsoleteResponse->getStatusCode());
        $this->assertStringContainsString('404 Not Found', $obsoleteResponse->getBody());
    }

    public function testHandleReturns405WithAllowHeaderForMethodMismatch(): void
    {
        $app = AdminApp::createDefault($this->pdo);

        $session = ['admin_user_id' => 1];
        // GET on POST-only route /rates/seed-from-csv (GET is non-mutating so CSRF is not required)
        $request = new Request('GET', '/rates/seed-from-csv');
        $response = $app->handle($request, $session);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('DELETE, POST', $response->getHeaders()['Allow'] ?? null);
        $this->assertStringContainsString('405 Method Not Allowed', $response->getBody());

        // Mutating method POST on GET-only route / with valid CSRF token
        $csrfToken = 'test-valid-csrf-token';
        $session = [
            'admin_user_id' => 1,
            'csrf_token' => $csrfToken,
        ];
        $request = new Request('POST', '/', [], ['csrf_token' => $csrfToken]);
        $response = $app->handle($request, $session);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET', $response->getHeaders()['Allow'] ?? null);
        $this->assertStringContainsString('405 Method Not Allowed', $response->getBody());
    }

    private function extractBookingFulfillment(AdminApp $app): ?BookingFulfillmentInterface
    {
        $appRef = new ReflectionClass($app);
        $router = $appRef->getProperty('router')->getValue($app);

        $routerRef = new ReflectionClass($router);
        /** @var array<string, array<string, array{0: object, 1: string}>> $staticRoutes */
        $staticRoutes = $routerRef->getProperty('staticRoutes')->getValue($router);

        $handler = $staticRoutes['GET']['/reservations'] ?? null;
        $this->assertIsArray($handler);
        $controller = $handler[0];

        $controllerRef = new ReflectionClass($controller);
        $engine = $controllerRef->getProperty('lifecycleEngine')->getValue($controller);

        $engineRef = new ReflectionClass($engine);
        $publisher = $engineRef->getProperty('eventPublisherPort')->getValue($engine);
        $this->assertInstanceOf(TransactionalLifecycleEventPublisherAdapter::class, $publisher);

        $publisherRef = new ReflectionClass($publisher);
        /** @var ?BookingFulfillmentInterface $fulfillment */
        $fulfillment = $publisherRef->getProperty('bookingFulfillment')->getValue($publisher);

        return $fulfillment;
    }

    public function testKernelConstructsWithDefaultBookingFulfillment(): void
    {
        $app = AdminApp::createDefault($this->pdo);
        $fulfillment = $this->extractBookingFulfillment($app);

        $this->assertInstanceOf(BookingFulfillmentInterface::class, $fulfillment);
        $this->assertInstanceOf(BookingFulfillment::class, $fulfillment);
    }

    public function testKernelWiresCustomBookingFulfillmentOverride(): void
    {
        $mockFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $app = AdminApp::createDefault($this->pdo, [
            'booking_fulfillment' => $mockFulfillment,
        ]);
        $fulfillment = $this->extractBookingFulfillment($app);

        $this->assertSame($mockFulfillment, $fulfillment);
    }

    public function testKernelWiresRecipientEmailIntoBookingFulfillment(): void
    {
        $app = AdminApp::createDefault($this->pdo, [
            'recipient_email' => 'host-override@oceanviewflats.com',
        ]);
        $fulfillment = $this->extractBookingFulfillment($app);

        $this->assertInstanceOf(BookingFulfillment::class, $fulfillment);
        $fRef = new ReflectionClass($fulfillment);
        $hostEmail = $fRef->getProperty('hostEmail')->getValue($fulfillment);
        $this->assertSame('host-override@oceanviewflats.com', $hostEmail);
    }

    public function testKernelWiresHostEmailIntoBookingFulfillmentWhenRecipientEmailOmitted(): void
    {
        $app = AdminApp::createDefault($this->pdo, [
            'host_email' => 'host-fallback@oceanviewflats.com',
        ]);
        $fulfillment = $this->extractBookingFulfillment($app);

        $this->assertInstanceOf(BookingFulfillment::class, $fulfillment);
        $fRef = new ReflectionClass($fulfillment);
        $hostEmail = $fRef->getProperty('hostEmail')->getValue($fulfillment);
        $this->assertSame('host-fallback@oceanviewflats.com', $hostEmail);
    }

    public function testKernelWiresBookingFulfillmentDirectlyIntoReservationController(): void
    {
        $mockFulfillment = $this->createMock(BookingFulfillmentInterface::class);
        $app = AdminApp::createDefault($this->pdo, [
            'booking_fulfillment' => $mockFulfillment,
        ]);

        $appRef = new ReflectionClass($app);
        $router = $appRef->getProperty('router')->getValue($app);
        $routerRef = new ReflectionClass($router);
        /** @var array<string, array<string, array{0: object, 1: string}>> $staticRoutes */
        $staticRoutes = $routerRef->getProperty('staticRoutes')->getValue($router);
        $controller = $staticRoutes['GET']['/reservations'][0];

        $controllerRef = new ReflectionClass($controller);
        $injectedFulfillment = $controllerRef->getProperty('bookingFulfillment')->getValue($controller);
        $this->assertSame($mockFulfillment, $injectedFulfillment);
    }

    public function testKernelDefaultsPublicSiteUrlToCanonicalWwwDomain(): void
    {
        $prevEnv = getenv('PUBLIC_SITE_URL');
        putenv('PUBLIC_SITE_URL');

        try {
            $app = AdminApp::createDefault($this->pdo);

            $appRef = new ReflectionClass($app);
            $router = $appRef->getProperty('router')->getValue($app);
            $routerRef = new ReflectionClass($router);
            /** @var array<string, array<string, array{0: object, 1: string}>> $staticRoutes */
            $staticRoutes = $routerRef->getProperty('staticRoutes')->getValue($router);
            $reservationController = $staticRoutes['GET']['/reservations'][0];
            $dashboardController = $staticRoutes['GET']['/'][0];

            $resRef = new ReflectionClass($reservationController);
            $this->assertSame('https://www.oceanviewflats.com', $resRef->getProperty('publicSiteUrl')->getValue($reservationController));

            $dashRef = new ReflectionClass($dashboardController);
            $this->assertSame('https://www.oceanviewflats.com', $dashRef->getProperty('publicSiteUrl')->getValue($dashboardController));
        } finally {
            if ($prevEnv !== false) {
                putenv('PUBLIC_SITE_URL=' . $prevEnv);
            }
        }
    }

    public function testKernel500BoundaryRendersAuthenticatedLayoutInProductionAndLogsCorrelationRef(): void
    {
        $throwingSearch = $this->createMock(ReservationSearchInterface::class);
        $throwingSearch->method('search')->willThrowException(
            new PDOException('SQLSTATE[HY093]: Invalid parameter number: SELECT * FROM reservations WHERE secret_col = :search')
        );

        $app = AdminApp::createDefault($this->pdo, [
            'reservation_search' => $throwingSearch,
        ]);

        // Test both unset APP_ENV and explicit APP_ENV=production
        foreach ([null, 'production'] as $appEnv) {
            $session = [
                'admin_user_id' => 1,
                'admin_user_name' => 'Manuel Admin',
                'admin_user_email' => 'admin@oceanviewflats.com',
                'admin_user_role' => 'admin',
                'csrf_token' => 'err-csrf-token',
            ];

            $captured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
                $appEnv,
                static fn (): Response => $app->handle(new Request('GET', '/reservations', query: ['search' => 'res_123']), $session)
            );

            $response = $captured['result'];
            $log = $captured['log'];
            $body = $response->getBody();

            $this->assertSame(500, $response->getStatusCode());
            $this->assertSame('text/html; charset=UTF-8', $response->getHeader('Content-Type'));

            $errorRef = $response->getHeader('X-Error-Ref');
            $this->assertNotNull($errorRef);
            $this->assertMatchesRegularExpression('/^ERR-[0-9A-F]{8}$/', $errorRef);

            // Standard Admin Console layout + 500 error view
            $this->assertStringContainsString('id="global-progress-bar"', $body);
            $this->assertStringContainsString('id="global-alert-container"', $body);
            $this->assertStringContainsString('Manuel Admin', $body);
            $this->assertStringContainsString('Sign Out', $body);
            $this->assertStringContainsString('500 - Server Error', $body);
            $this->assertStringContainsString(ServerErrorHandler::SAFE_PRODUCTION_MESSAGE, $body);
            $this->assertStringContainsString($errorRef, $body);
            $this->assertStringContainsString('href="/"', $body);
            $this->assertStringContainsString('Return to Dashboard', $body);

            // Production redaction: never leak SQL, HY093, or stack trace
            $this->assertStringNotContainsString('HY093', $body);
            $this->assertStringNotContainsString('secret_col', $body);
            $this->assertStringNotContainsString('SELECT * FROM reservations', $body);
            $this->assertStringNotContainsString('#0 ', $body);

            // Server error log correlation matches X-Error-Ref with real exception + trace
            $this->assertStringContainsString($errorRef, $log);
            $this->assertStringContainsString('HY093', $log);
            $this->assertStringContainsString('secret_col', $log);
            $this->assertStringContainsString('#0 ', $log);
        }
    }

    public function testKernel500BoundaryIncludesSanitizedDiagnosticsInNonProduction(): void
    {
        $throwingSearch = $this->createMock(ReservationSearchInterface::class);
        $throwingSearch->method('search')->willThrowException(
            new RuntimeException('Broken query <script>alert(1)</script> on reservations')
        );

        $app = AdminApp::createDefault($this->pdo, [
            'reservation_search' => $throwingSearch,
        ]);

        $session = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Dev Admin',
            'admin_user_role' => 'admin',
            'csrf_token' => 'dev-csrf',
        ];

        $captured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
            'development',
            static fn (): Response => $app->handle(new Request('GET', '/reservations', query: ['view' => 'list']), $session)
        );

        $response = $captured['result'];
        $body = $response->getBody();
        $errorRef = $response->getHeader('X-Error-Ref');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertNotNull($errorRef);
        $this->assertMatchesRegularExpression('/^ERR-[0-9A-F]{8}$/', $errorRef);
        $this->assertStringContainsString($errorRef, $body);
        $this->assertStringContainsString('Broken query &lt;script&gt;alert(1)&lt;/script&gt; on reservations', $body);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
        $this->assertStringNotContainsString('#0 ', $body);
        $this->assertStringContainsString($errorRef, $captured['log']);
    }

    public function testRequestScopedAppEnvOverridesConflictingGlobalEnvInBothDirections(): void
    {
        $throwingSearch = $this->createMock(ReservationSearchInterface::class);
        $throwingSearch->method('search')->willThrowException(
            new RuntimeException('Sensitive diagnostic detail for precedence test')
        );

        $app = AdminApp::createDefault($this->pdo, [
            'reservation_search' => $throwingSearch,
        ]);

        $session = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Precedence Admin',
            'admin_user_role' => 'admin',
            'csrf_token' => 'prec-csrf',
        ];

        // Direction 1: Request APP_ENV=development overrides global $_ENV['APP_ENV']='production'
        $devOverrideReq = new Request('GET', '/reservations', query: ['view' => 'list'], server: ['APP_ENV' => 'development']);
        $devCaptured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
            'production',
            function () use ($app, $devOverrideReq, &$session): Response {
                $this->assertFalse(ServerErrorHandler::isProduction($devOverrideReq));
                return $app->handle($devOverrideReq, $session);
            }
        );

        $this->assertSame(500, $devCaptured['result']->getStatusCode());
        $this->assertStringContainsString('Sensitive diagnostic detail for precedence test', $devCaptured['result']->getBody());

        // Direction 2: Request APP_ENV=production (and fail-closed unknown values like 'staging') overrides global $_ENV['APP_ENV']='development'
        $prodOverrideReq = new Request('GET', '/reservations', query: ['view' => 'list'], server: ['APP_ENV' => 'production']);
        $stagingOverrideReq = new Request('GET', '/reservations', query: ['view' => 'list'], server: ['APP_ENV' => 'staging']);
        $blankOverrideReq = new Request('GET', '/reservations', query: ['view' => 'list'], server: ['APP_ENV' => '   ']);

        $prodCaptured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
            'development',
            function () use ($app, $prodOverrideReq, $stagingOverrideReq, $blankOverrideReq, &$session): Response {
                $this->assertTrue(ServerErrorHandler::isProduction($prodOverrideReq));
                $this->assertTrue(ServerErrorHandler::isProduction($stagingOverrideReq));
                $this->assertFalse(ServerErrorHandler::isProduction($blankOverrideReq));
                return $app->handle($prodOverrideReq, $session);
            }
        );

        $this->assertSame(500, $prodCaptured['result']->getStatusCode());
        $this->assertStringContainsString(ServerErrorHandler::SAFE_PRODUCTION_MESSAGE, $prodCaptured['result']->getBody());
        $this->assertStringNotContainsString('Sensitive diagnostic detail for precedence test', $prodCaptured['result']->getBody());
    }

    public function testKernel500BoundaryRendersStandaloneHtmlForUnauthenticatedRequests(): void
    {
        $throwingLimiter = $this->createMock(IpRateLimiterInterface::class);
        $throwingLimiter->method('isAllowed')->willThrowException(
            new RuntimeException('Internal Redis/filesystem socket error: /var/private/secret.sock')
        );

        $app = AdminApp::createDefault($this->pdo, [
            'rate_limiter' => $throwingLimiter,
        ]);

        $session = ['csrf_token' => 'unauth-csrf'];
        $request = new Request(
            method: 'POST',
            uri: '/login',
            post: [
                'email' => 'admin@oceanviewflats.com',
                'password' => 'Secret123!',
                'csrf_token' => 'unauth-csrf',
            ],
            server: ['REMOTE_ADDR' => '127.0.0.1']
        );

        $captured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
            'production',
            static fn (): Response => $app->handle($request, $session)
        );

        $response = $captured['result'];
        $body = $response->getBody();
        $errorRef = $response->getHeader('X-Error-Ref');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('text/html; charset=UTF-8', $response->getHeader('Content-Type'));
        $this->assertNotNull($errorRef);
        $this->assertMatchesRegularExpression('/^ERR-[0-9A-F]{8}$/', $errorRef);

        // Complete standalone styled HTML5 document without layout or external dependencies
        $this->assertStringContainsString('<!DOCTYPE html>', $body);
        $this->assertStringContainsString('<style>', $body);
        $this->assertStringContainsString('500 - Server Error', $body);
        $this->assertStringContainsString(ServerErrorHandler::SAFE_PRODUCTION_MESSAGE, $body);
        $this->assertStringContainsString($errorRef, $body);
        $this->assertStringContainsString('href="/"', $body);
        $this->assertStringContainsString('Return to Dashboard', $body);
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('/assets/admin.css', $body);
        $this->assertStringNotContainsString('secret.sock', $body);

        $this->assertStringContainsString($errorRef, $captured['log']);
        $this->assertStringContainsString('secret.sock', $captured['log']);
    }

    public function testKernel500BoundaryFallsBackToStandaloneHtmlAndCleansOutputBufferOnLayoutFailure(): void
    {
        $brokenViewsDir = sys_get_temp_dir() . '/ovf_broken_views_' . bin2hex(random_bytes(4));
        mkdir($brokenViewsDir . '/errors', 0777, true);
        // Simulate a partial output leak right before layout rendering throws
        file_put_contents($brokenViewsDir . '/errors/500.php', '<?php echo "PARTIAL_LEAK_BEFORE_THROW"; throw new \RuntimeException("Layout template crashed");');

        $throwingSearch = $this->createMock(ReservationSearchInterface::class);
        $throwingSearch->method('search')->willThrowException(
            new RuntimeException('Primary repository failure')
        );

        $app = AdminApp::createDefault($this->pdo, [
            'reservation_search' => $throwingSearch,
            'view_renderer' => new ViewRenderer($brokenViewsDir),
        ]);

        $session = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_role' => 'admin',
            'csrf_token' => 'fallback-csrf',
        ];

        $obLevelBefore = ob_get_level();

        try {
            $captured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
                'production',
                static fn (): Response => $app->handle(new Request('GET', '/reservations', query: ['view' => 'list']), $session)
            );

            $response = $captured['result'];
            $body = $response->getBody();
            $errorRef = $response->getHeader('X-Error-Ref');

            $this->assertSame($obLevelBefore, ob_get_level(), 'ViewRenderer must close its output buffer on throw.');
            $this->assertSame(500, $response->getStatusCode());
            $this->assertNotNull($errorRef);
            $this->assertMatchesRegularExpression('/^ERR-[0-9A-F]{8}$/', $errorRef);
            $this->assertStringContainsString('<!DOCTYPE html>', $body);
            $this->assertStringContainsString('<style>', $body);
            $this->assertStringContainsString(ServerErrorHandler::SAFE_PRODUCTION_MESSAGE, $body);
            $this->assertStringContainsString($errorRef, $body);
            $this->assertStringContainsString('href="/"', $body);
            $this->assertStringNotContainsString('PARTIAL_LEAK_BEFORE_THROW', $body);
            $this->assertStringNotContainsString('Layout template crashed', $body);
            $this->assertStringNotContainsString('<script', $body);

            // Both primary error and secondary render fallback failure are logged under the same reference ID
            $this->assertStringContainsString('Primary repository failure', $captured['log']);
            $this->assertStringContainsString('Layout template crashed', $captured['log']);
            $this->assertGreaterThanOrEqual(2, substr_count($captured['log'], $errorRef));
        } finally {
            @unlink($brokenViewsDir . '/errors/500.php');
            @rmdir($brokenViewsDir . '/errors');
            @rmdir($brokenViewsDir);
        }
    }

    public function testKernel500BoundaryReturnsMinimalNoSwapHtmxResponseWithErrorRef(): void
    {
        $throwingSearch = $this->createMock(ReservationSearchInterface::class);
        $throwingSearch->method('search')->willThrowException(
            new PDOException('SQLSTATE[HY093]: duplicate :search placeholder')
        );

        $app = AdminApp::createDefault($this->pdo, [
            'reservation_search' => $throwingSearch,
        ]);

        $session = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_role' => 'admin',
            'csrf_token' => 'htmx-csrf',
        ];

        $request = new Request(
            method: 'GET',
            uri: '/reservations',
            query: ['search' => 'res_manual_1'],
            server: ['HTTP_HX_REQUEST' => 'true']
        );

        $captured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
            'production',
            static fn (): Response => $app->handle($request, $session)
        );

        $response = $captured['result'];
        $body = $response->getBody();
        $errorRef = $response->getHeader('X-Error-Ref');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertNotNull($errorRef);
        $this->assertMatchesRegularExpression('/^ERR-[0-9A-F]{8}$/', $errorRef);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $body);
        $this->assertStringNotContainsString('<header', $body);
        $this->assertStringContainsString(ServerErrorHandler::SAFE_PRODUCTION_MESSAGE, $body);
        $this->assertStringContainsString($errorRef, $body);
        $this->assertStringNotContainsString('HY093', $body);
        $this->assertStringContainsString($errorRef, $captured['log']);
        $this->assertStringContainsString('HY093', $captured['log']);
    }

    public function testKernel500BoundaryReturnsStructuredJsonPayloadForJsonAcceptingRequests(): void
    {
        $throwingClearance = $this->createMock(CondominiumClearanceSyncInterface::class);
        $throwingClearance->method('syncForReservation')->willThrowException(
            new RuntimeException('Upstream portal timeout: SQL SELECT * FROM clearances')
        );

        $app = AdminApp::createDefault($this->pdo, [
            'condominium_clearance_sync' => $throwingClearance,
        ]);

        $session = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_role' => 'admin',
            'csrf_token' => 'json-csrf',
        ];

        $request = new Request(
            method: 'POST',
            uri: '/reservations/res_abc/clearance-retry',
            post: ['csrf_token' => 'json-csrf'],
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => 'json-csrf',
            ]
        );

        // Production mode: redacted JSON error payload
        $prodCaptured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
            'production',
            static fn (): Response => $app->handle($request, $session)
        );

        $prodResp = $prodCaptured['result'];
        $prodRef = $prodResp->getHeader('X-Error-Ref');
        $this->assertSame(500, $prodResp->getStatusCode());
        $this->assertSame('application/json; charset=UTF-8', $prodResp->getHeader('Content-Type'));
        $this->assertNotNull($prodRef);
        $this->assertMatchesRegularExpression('/^ERR-[0-9A-F]{8}$/', $prodRef);

        $prodPayload = json_decode($prodResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($prodPayload);
        $this->assertSame(ServerErrorHandler::SAFE_PRODUCTION_MESSAGE, $prodPayload['error'] ?? null);
        $this->assertSame($prodRef, $prodPayload['reference'] ?? null);
        $this->assertStringNotContainsString('SELECT * FROM clearances', $prodResp->getBody());
        $this->assertStringContainsString($prodRef, $prodCaptured['log']);

        // Non-production mode: diagnostic exception message in JSON alongside reference
        $devCaptured = ErrorHandlingTestHelper::withAppEnvAndCapturedErrorLog(
            'local',
            static fn (): Response => $app->handle($request, $session)
        );

        $devResp = $devCaptured['result'];
        $devRef = $devResp->getHeader('X-Error-Ref');
        $this->assertSame(500, $devResp->getStatusCode());
        $this->assertSame('application/json; charset=UTF-8', $devResp->getHeader('Content-Type'));
        $this->assertNotNull($devRef);

        $devPayload = json_decode($devResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($devPayload);
        $this->assertSame('Upstream portal timeout: SQL SELECT * FROM clearances', $devPayload['error'] ?? null);
        $this->assertSame($devRef, $devPayload['reference'] ?? null);
        $this->assertStringContainsString($devRef, $devCaptured['log']);
    }

    public function testPostLoginBruteForceLockoutDispatchesThrottledPrivilegedSecurityAlert(): void
    {
        $pdo = AdminDatabaseTestHelper::createDatabase();
        $emailSender = new InMemoryEmailSender();
        $rateLimiter = new InMemoryIpRateLimiter(maxAttempts: 25, windowSeconds: 900);
        $tz = new DateTimeZone('America/Bogota');
        $t0 = new DateTimeImmutable('2026-10-15 18:00:00', $tz);

        $passwordHash = password_hash('ValidOperatorPass!456', PASSWORD_ARGON2ID, [
            'memory_cost' => 1024,
            'time_cost' => 2,
            'threads' => 1,
        ]);

        $stmt = $pdo->prepare('
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES (:id, :email, :hash, :name, :role, 1)
        ');
        $stmt->execute(['id' => 1, 'email' => 'super@oceanviewflats.com', 'hash' => $passwordHash, 'name' => 'Sofia Super', 'role' => 'superadmin']);
        $stmt->execute(['id' => 2, 'email' => 'admin@oceanviewflats.com', 'hash' => $passwordHash, 'name' => 'Andres Admin', 'role' => 'admin']);
        $stmt->execute(['id' => 3, 'email' => 'manager@oceanviewflats.com', 'hash' => $passwordHash, 'name' => 'Mateo Manager', 'role' => 'manager']);
        $stmt->execute(['id' => 4, 'email' => 'viewer@oceanviewflats.com', 'hash' => $passwordHash, 'name' => 'Valeria Viewer', 'role' => 'viewer']);

        $app = AdminApp::createDefault($pdo, [
            'email_sender' => $emailSender,
            'rate_limiter' => $rateLimiter,
            'notifications_now' => $t0,
        ]);

        $csrf = 'login-lockout-csrf-token';
        $badPassword = 'AttackerGuessPassword!777';

        $attemptLogin = static function (AdminApp $kernel, string $ip) use ($csrf, $badPassword): Response {
            $session = ['csrf_token' => $csrf];
            $request = new Request(
                method: 'POST',
                uri: '/login',
                post: [
                    'csrf_token' => $csrf,
                    'email' => 'manager@oceanviewflats.com',
                    'password' => $badPassword,
                ],
                server: ['REMOTE_ADDR' => $ip]
            );

            return $kernel->handle($request, $session);
        };

        // Attempts 1..4: 401 invalid credentials, zero lockout alerts
        for ($i = 1; $i <= 4; $i++) {
            $resp = $attemptLogin($app, '203.0.113.55');
            $this->assertSame(401, $resp->getStatusCode());
        }
        $this->assertCount(0, $emailSender->getSentMessages());

        // Attempt 5: locks account & sends privileged alert ONLY to superadmin and admin
        $resp5 = $attemptLogin($app, '203.0.113.55');
        $this->assertSame(401, $resp5->getStatusCode());

        $messages = $emailSender->getSentMessages();
        $this->assertCount(2, $messages);
        $recipients = array_column($messages, 'to');
        sort($recipients);
        $this->assertSame(['admin@oceanviewflats.com', 'super@oceanviewflats.com'], $recipients);

        $this->assertStringContainsString('m****@oceanviewflats.com', $messages[0]['subject']);
        $this->assertStringNotContainsString('manager@oceanviewflats.com', $messages[0]['subject']);
        $this->assertStringContainsString('m****@oceanviewflats.com', $messages[0]['htmlBody']);
        $this->assertStringNotContainsString('manager@oceanviewflats.com', $messages[0]['htmlBody']);
        $this->assertStringContainsString('203.0.113.55', $messages[0]['htmlBody']);
        $this->assertStringNotContainsString($badPassword, $messages[0]['htmlBody']);
        $this->assertStringNotContainsString('ValidOperatorPass!456', $messages[0]['htmlBody']);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/audit-logs', $messages[0]['htmlBody']);

        // Attempt 6 during active lockout window -> returns 401 Account temporarily locked, zero new emails
        $resp6 = $attemptLogin($app, '203.0.113.55');
        $this->assertSame(401, $resp6->getStatusCode());
        $this->assertStringContainsString('Account temporarily locked', $resp6->getBody());
        $this->assertCount(2, $emailSender->getSentMessages());

        // After 16 minutes (lockout expired), next failed login triggers a new lockout window & fresh alert
        $appAfter = AdminApp::createDefault($pdo, [
            'email_sender' => $emailSender,
            'rate_limiter' => $rateLimiter,
            'notifications_now' => $t0->modify('+16 minutes'),
        ]);
        $respAfter = $attemptLogin($appAfter, '203.0.113.56');
        $this->assertSame(401, $respAfter->getStatusCode());
        $this->assertCount(4, $emailSender->getSentMessages());
        $this->assertStringContainsString('203.0.113.56', $emailSender->getSentMessages()[2]['htmlBody']);
    }
}
