<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Repository\AdminAuditLogRepository;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Domain\Cli\SendAdminNotificationsCommand;
use PDO;
use PHPUnit\Framework\TestCase;

final class NotificationControllerTest extends TestCase
{
    private PDO $pdo;
    private InMemoryEmailSender $emailSender;
    private AdminApp $app;
    private PdoAdminNotificationPreferenceRepository $preferenceRepo;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;
    private AdminAuditLogRepository $auditRepo;
    private DateTimeImmutable $now;

    /** @var array<string, mixed> */
    private array $superadminSession;

    /** @var array<string, mixed> */
    private array $adminSession;

    /** @var array<string, mixed> */
    private array $managerSession;

    /** @var array<string, mixed> */
    private array $viewerSession;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-10-20 08:30:00', new DateTimeZone('America/Bogota'));
        $this->pdo = AdminDatabaseTestHelper::createDatabase();
        $this->emailSender = new InMemoryEmailSender();
        $this->preferenceRepo = new PdoAdminNotificationPreferenceRepository($this->pdo);
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);
        $this->auditRepo = new AdminAuditLogRepository($this->pdo);

        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'admin@oceanviewflats.com', 'hash', 'Manuel Admin', 'admin', 1),
                (2, 'super@oceanviewflats.com', 'hash', 'Super Dave', 'superadmin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Manager Bob', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Viewer Charlie', 'viewer', 1),
                (5, 'inactive@oceanviewflats.com', 'hash', 'Inactive Dana', 'admin', 0);
        ");

        $this->app = AdminApp::createDefault($this->pdo, [
            'email_sender' => $this->emailSender,
            'recipient_email' => 'fallback@oceanviewflats.com',
            'notifications_now' => $this->now,
        ]);

        $this->adminSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'valid-csrf-token',
        ];

        $this->superadminSession = [
            'admin_user_id' => 2,
            'admin_user_name' => 'Super Dave',
            'admin_user_email' => 'super@oceanviewflats.com',
            'admin_user_role' => 'superadmin',
            'csrf_token' => 'valid-csrf-token',
        ];

        $this->managerSession = [
            'admin_user_id' => 3,
            'admin_user_name' => 'Manager Bob',
            'admin_user_email' => 'manager@oceanviewflats.com',
            'admin_user_role' => 'manager',
            'csrf_token' => 'valid-csrf-token',
        ];

        $this->viewerSession = [
            'admin_user_id' => 4,
            'admin_user_name' => 'Viewer Charlie',
            'admin_user_email' => 'viewer@oceanviewflats.com',
            'admin_user_role' => 'viewer',
            'csrf_token' => 'valid-csrf-token',
        ];
    }

    public function testUnauthenticatedRequestsAreBlockedAndCsrfIsEnforced(): void
    {
        $session = [];
        $getResp = $this->app->handle(new Request('GET', '/notifications'), $session);
        $this->assertSame(302, $getResp->getStatusCode());
        $this->assertSame('/login', $getResp->getHeader('Location'));

        $htmxSession = [];
        $htmxResp = $this->app->handle(
            new Request('GET', '/notifications', server: ['HTTP_HX_REQUEST' => 'true']),
            $htmxSession
        );
        $this->assertSame(401, $htmxResp->getStatusCode());
        $this->assertSame('/login', $htmxResp->getHeader('HX-Redirect'));

        // POST without CSRF token fails closed with 403
        $missingCsrf = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'preferences' => ['operational_digest' => '0'],
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $missingCsrf->getStatusCode());

        // POST with wrong CSRF token fails closed with 403
        $badCsrf = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'csrf_token' => 'wrong-token',
                'preferences' => ['operational_digest' => '0'],
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $badCsrf->getStatusCode());
    }

    public function testGetNotificationsRendersRoleScopedCategoriesForAllFourRoles(): void
    {
        // 1. Admin & Superadmin see all 5 categories editable and checked by default
        foreach ([$this->adminSession, $this->superadminSession] as $sess) {
            $sessionCopy = $sess;
            $resp = $this->app->handle(new Request('GET', '/notifications'), $sessionCopy);
            $this->assertSame(200, $resp->getStatusCode());
            $body = $resp->getBody();

            $this->assertStringContainsString('Notification Preferences', $body);
            $this->assertStringContainsString('Save Preferences', $body);
            foreach (NotificationCategory::cases() as $category) {
                $this->assertStringContainsString(
                    'data-notification-category="' . $category->value . '"',
                    $body
                );
                $this->assertStringContainsString(
                    'name="preferences[' . $category->value . ']"',
                    $body
                );
            }
        }

        // 2. Manager sees 3 operational/host categories editable and 2 privileged categories locked
        $managerSess = $this->managerSession;
        $managerResp = $this->app->handle(new Request('GET', '/notifications'), $managerSess);
        $this->assertSame(200, $managerResp->getStatusCode());
        $managerBody = $managerResp->getBody();
        $this->assertStringContainsString('Manager Role Ceiling', $managerBody);
        $this->assertStringContainsString('Save Preferences', $managerBody);
        $this->assertStringContainsString('name="preferences[operational_digest]"', $managerBody);
        $this->assertStringContainsString('name="preferences[immediate_operational_alerts]"', $managerBody);
        $this->assertStringContainsString('name="preferences[transactional_host_notices]"', $managerBody);
        $this->assertStringNotContainsString('name="preferences[financial_parafiscal_reports]"', $managerBody);
        $this->assertStringNotContainsString('name="preferences[payment_security_anomalies]"', $managerBody);
        $this->assertStringContainsString('Locked &middot; Superadmin, Admin only', $managerBody);

        // 3. Viewer sees read-only explanation, all 5 categories locked, no Save button
        $viewerSess = $this->viewerSession;
        $viewerResp = $this->app->handle(new Request('GET', '/notifications'), $viewerSess);
        $this->assertSame(200, $viewerResp->getStatusCode());
        $viewerBody = $viewerResp->getBody();
        $this->assertStringContainsString('data-viewer-locked-notice="true"', $viewerBody);
        $this->assertStringContainsString('Read-Only Role Ceiling', $viewerBody);
        $this->assertStringNotContainsString('Save Preferences', $viewerBody);
        foreach (NotificationCategory::cases() as $category) {
            $this->assertStringNotContainsString('name="preferences[' . $category->value . ']"', $viewerBody);
        }
    }

    public function testSelfServicePreferenceUpdatePersistsAuditsAndAffectsSendTimeDispatch(): void
    {
        // Manager disables operational_digest via standard browser POST
        $postResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/preferences',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'preferences' => [
                        'operational_digest' => '0',
                        'immediate_operational_alerts' => '1',
                        'transactional_host_notices' => '1',
                    ],
                ],
                server: [
                    'REMOTE_ADDR' => '198.51.100.42',
                    'HTTP_USER_AGENT' => 'OVFTestBrowser/1.0',
                ]
            ),
            $this->managerSession
        );

        $this->assertSame(302, $postResp->getStatusCode());
        $this->assertSame('/notifications', $postResp->getHeader('Location'));
        $this->assertSame('Your notification preferences have been saved.', $this->managerSession['flash_success'] ?? null);

        // Following redirect renders flash success and Muted badge for operational_digest
        $afterGet = $this->app->handle(new Request('GET', '/notifications'), $this->managerSession);
        $this->assertSame(200, $afterGet->getStatusCode());
        $this->assertStringContainsString('Your notification preferences have been saved.', $afterGet->getBody());
        $this->assertStringContainsString('Muted', $afterGet->getBody());

        // Verify persisted preferences
        $effective = $this->preferenceRepo->getEffectivePreferencesForUser(3, 'manager', true);
        $this->assertFalse($effective['operational_digest']);
        $this->assertTrue($effective['immediate_operational_alerts']);
        $this->assertTrue($effective['transactional_host_notices']);
        $this->assertFalse($effective['financial_parafiscal_reports']);
        $this->assertFalse($effective['payment_security_anomalies']);

        // Verify audit log recorded notification_preferences_updated with before/after diff and is filterable under cat:notifications
        $auditSearch = $this->auditRepo->search(['action' => 'cat:notifications']);
        $this->assertSame(1, $auditSearch['total']);
        $entry = $auditSearch['items'][0];
        $this->assertSame('notification_preferences_updated', $entry['action']);
        $this->assertSame('notification_preference', $entry['entity_type']);
        $this->assertSame('user:3', $entry['entity_id']);
        $this->assertSame(3, $entry['admin_user_id']);
        $this->assertSame('198.51.100.42', $entry['ip_address']);
        $this->assertSame('OVFTestBrowser/1.0', $entry['user_agent']);
        $this->assertTrue($entry['payload_before']['preferences']['operational_digest']);
        $this->assertFalse($entry['payload_after']['preferences']['operational_digest']);

        // Verify send-time dispatcher respects Manager's opt-out while still emailing Admin and Superadmin
        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $this->now
        );
        $dispatchResult = $dispatcher->dispatch(
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: 'operational_digest',
            dedupeKey: 'operational_digest:2026-10-20',
            subject: '[Ocean View Flats] Operational Digest',
            htmlBody: '<p>Briefing</p>'
        );
        $this->assertSame(2, $dispatchResult->sentCount);
        $this->assertSame(
            ['admin@oceanviewflats.com', 'super@oceanviewflats.com'],
            array_map(static fn (array $m): string => $m['to'], $this->emailSender->getSentMessages())
        );

        // HTMX POST re-enables operational_digest and returns 200 inline partial without full layout
        $htmxResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/preferences',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'preferences' => [
                        'operational_digest' => '1',
                    ],
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->managerSession
        );
        $this->assertSame(200, $htmxResp->getStatusCode());
        $this->assertStringNotContainsString('<!DOCTYPE html>', $htmxResp->getBody());
        $this->assertStringContainsString('Your notification preferences have been saved.', $htmxResp->getBody());
        $this->assertTrue($this->preferenceRepo->isCategoryEnabledForUser(3, 'manager', NotificationCategory::OPERATIONAL_DIGEST));
    }

    public function testOutOfCeilingAndInvalidPreferenceUpdatesFailClosedWithoutSideEffects(): void
    {
        // 1. Manager attempts to toggle privileged financial_parafiscal_reports alongside a valid key -> 403, ZERO DB writes
        $tamperedManager = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'operational_digest' => '0',
                    'financial_parafiscal_reports' => '1',
                ],
            ]),
            $this->managerSession
        );
        $this->assertSame(403, $tamperedManager->getStatusCode());
        $this->assertSame([], $this->preferenceRepo->getRawPreferencesForUser(3));
        $this->assertSame(0, $this->auditRepo->search(['action' => 'cat:notifications'])['total']);

        // 2. Manager attempts top-level payment_security_anomalies tampering -> 403
        $topLevelTamper = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'payment_security_anomalies' => '1',
            ], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->managerSession
        );
        $this->assertSame(403, $topLevelTamper->getStatusCode());
        $this->assertStringContainsString('Permission Denied', $topLevelTamper->getBody());

        // 3. Viewer attempts to toggle any category -> 403
        $viewerTamper = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'operational_digest' => '1',
                ],
            ]),
            $this->viewerSession
        );
        $this->assertSame(403, $viewerTamper->getStatusCode());
        $this->assertSame([], $this->preferenceRepo->getRawPreferencesForUser(4));

        // 4. Stale admin session whose DB role was demoted to manager -> 403 fail-closed
        $this->pdo->exec("UPDATE admin_users SET role = 'manager' WHERE id = 1");
        $staleDemoted = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'financial_parafiscal_reports' => '0',
                ],
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $staleDemoted->getStatusCode());
        $this->assertSame([], $this->preferenceRepo->getRawPreferencesForUser(1));

        // 5. Inactive account (id=5) with stale session -> 403 fail-closed
        $inactiveSession = [
            'admin_user_id' => 5,
            'admin_user_name' => 'Inactive Dana',
            'admin_user_email' => 'inactive@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'valid-csrf-token',
        ];
        $inactiveResp = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'operational_digest' => '0',
                ],
            ]),
            $inactiveSession
        );
        $this->assertSame(403, $inactiveResp->getStatusCode());

        // 6. Unknown category -> 422 Unprocessable Entity, ZERO DB writes
        $unknownResp = $this->app->handle(
            new Request('POST', '/notifications/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'nonexistent_category' => '1',
                ],
            ]),
            $this->superadminSession
        );
        $this->assertSame(422, $unknownResp->getStatusCode());
        $this->assertStringContainsString('Unknown notification category', $unknownResp->getBody());
        $this->assertSame([], $this->preferenceRepo->getRawPreferencesForUser(2));
        $this->assertSame(0, $this->auditRepo->search(['action' => 'cat:notifications'])['total']);
    }

    public function testPrivilegedPanelsRenderExclusivelyForAdminAndSuperadmin(): void
    {
        // 1. Admin & Superadmin see Team Recipients, Recent Delivery Log, and Send Test / Preview panels
        foreach ([$this->adminSession, $this->superadminSession] as $sess) {
            $sessionCopy = $sess;
            $resp = $this->app->handle(new Request('GET', '/notifications'), $sessionCopy);
            $this->assertSame(200, $resp->getStatusCode());
            $body = $resp->getBody();

            $this->assertStringContainsString('data-privileged-panel="test-preview"', $body);
            $this->assertStringContainsString('data-privileged-panel="team-recipients"', $body);
            $this->assertStringContainsString('data-privileged-panel="delivery-log"', $body);
            $this->assertStringContainsString('Send Test Operational Digest', $body);
            $this->assertStringContainsString('Send Test Monthly Financial Digest', $body);
            // Deterministic notifications_now (2026-10-20 -> closed month 2026-09)
            $this->assertStringContainsString('2026-10-20 COT', $body);
            $this->assertStringContainsString('Period 2026-09', $body);

            // Team Recipients lists all 5 Admin Users (both active & inactive) with role badges
            $this->assertStringContainsString('data-team-recipient-id="1"', $body);
            $this->assertStringContainsString('data-team-recipient-id="2"', $body);
            $this->assertStringContainsString('data-team-recipient-id="3"', $body);
            $this->assertStringContainsString('data-team-recipient-id="4"', $body);
            $this->assertStringContainsString('data-team-recipient-id="5"', $body);
            $this->assertStringContainsString('Inactive Dana', $body);
            $this->assertStringContainsString('4 Active', $body);
            $this->assertStringContainsString('1 Inactive', $body);
            $this->assertStringContainsString('action="/notifications/team/3/preferences"', $body);
        }

        // 2. Manager and Viewer NEVER see any privileged panel, team members, delivery log, or test actions
        foreach ([$this->managerSession, $this->viewerSession] as $sess) {
            $sessionCopy = $sess;
            $resp = $this->app->handle(new Request('GET', '/notifications'), $sessionCopy);
            $this->assertSame(200, $resp->getStatusCode());
            $body = $resp->getBody();

            $this->assertStringNotContainsString('data-privileged-panel="test-preview"', $body);
            $this->assertStringNotContainsString('data-privileged-panel="team-recipients"', $body);
            $this->assertStringNotContainsString('data-privileged-panel="delivery-log"', $body);
            $this->assertStringNotContainsString('Team Recipients', $body);
            $this->assertStringNotContainsString('Recent Delivery Log', $body);
            $this->assertStringNotContainsString('Send Test / Preview', $body);
            $this->assertStringNotContainsString('/notifications/team/', $body);
            $this->assertStringNotContainsString('/notifications/test', $body);
            $this->assertStringNotContainsString('Inactive Dana', $body);

            // Non-privileged HTMX attempt to fetch delivery log partial fails closed with 403
            $htmxCopy = $sess;
            $htmxLogResp = $this->app->handle(
                new Request(
                    method: 'GET',
                    uri: '/notifications',
                    query: ['partial' => 'delivery_log', 'delivery_status' => 'sent'],
                    server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'delivery-log-container']
                ),
                $htmxCopy
            );
            $this->assertSame(403, $htmxLogResp->getStatusCode());
            $this->assertStringContainsString('Permission Denied', $htmxLogResp->getBody());
        }

        // 3. Stale admin session demoted in DB to manager also hides all privileged panels
        $this->pdo->exec("UPDATE admin_users SET role = 'manager' WHERE id = 1");
        $demotedSession = $this->adminSession;
        $demotedResp = $this->app->handle(new Request('GET', '/notifications'), $demotedSession);
        $this->assertSame(200, $demotedResp->getStatusCode());
        $this->assertStringNotContainsString('data-privileged-panel="team-recipients"', $demotedResp->getBody());
        $this->assertStringNotContainsString('data-privileged-panel="delivery-log"', $demotedResp->getBody());
        $this->assertStringNotContainsString('data-privileged-panel="test-preview"', $demotedResp->getBody());
    }

    public function testPrivilegedEndpointsEnforceRbacAndCsrfProtection(): void
    {
        // 1. Missing CSRF on both privileged endpoints -> 403
        $teamNoCsrf = $this->app->handle(
            new Request('POST', '/notifications/team/3/preferences', post: [
                'preferences' => ['operational_digest' => '0'],
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $teamNoCsrf->getStatusCode());

        $testNoCsrf = $this->app->handle(
            new Request('POST', '/notifications/test', post: [
                'digest_type' => 'operational_digest',
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $testNoCsrf->getStatusCode());

        // 2. Unauthenticated with CSRF token present -> 302 /login (and HTMX 401)
        $unauthSess = ['csrf_token' => 'valid-csrf-token'];
        $unauthTeam = $this->app->handle(
            new Request('POST', '/notifications/team/3/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => ['operational_digest' => '0'],
            ]),
            $unauthSess
        );
        $this->assertSame(302, $unauthTeam->getStatusCode());
        $this->assertSame('/login', $unauthTeam->getHeader('Location'));

        $unauthTestHtmx = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/test',
                post: ['csrf_token' => 'valid-csrf-token', 'digest_type' => 'operational_digest'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $unauthSess
        );
        $this->assertSame(401, $unauthTestHtmx->getStatusCode());
        $this->assertSame('/login', $unauthTestHtmx->getHeader('HX-Redirect'));

        // 3. Manager & Viewer receive 403 Forbidden from RbacMiddleware on both privileged routes
        foreach ([$this->managerSession, $this->viewerSession] as $sess) {
            $sessCopy = $sess;
            $teamForbidden = $this->app->handle(
                new Request('POST', '/notifications/team/3/preferences', post: [
                    'csrf_token' => 'valid-csrf-token',
                    'preferences' => ['operational_digest' => '0'],
                ]),
                $sessCopy
            );
            $this->assertSame(403, $teamForbidden->getStatusCode());

            $testForbidden = $this->app->handle(
                new Request('POST', '/notifications/test', post: [
                    'csrf_token' => 'valid-csrf-token',
                    'digest_type' => 'operational_digest',
                ]),
                $sessCopy
            );
            $this->assertSame(403, $testForbidden->getStatusCode());
        }

        // 4. Stale admin session demoted to manager in DB -> 403 fail-closed on both routes
        $this->pdo->exec("UPDATE admin_users SET role = 'manager' WHERE id = 1");
        $demotedTeam = $this->app->handle(
            new Request('POST', '/notifications/team/3/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => ['operational_digest' => '0'],
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $demotedTeam->getStatusCode());

        $demotedTest = $this->app->handle(
            new Request('POST', '/notifications/test', post: [
                'csrf_token' => 'valid-csrf-token',
                'digest_type' => 'operational_digest',
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $demotedTest->getStatusCode());

        $this->assertCount(0, $this->emailSender->getSentMessages());
        $this->assertSame([], $this->preferenceRepo->getRawPreferencesForUser(3));
    }

    public function testTeamPreferenceUpdatesEnforceTargetRoleCeilingAndRecordAuditDiffs(): void
    {
        // 1. Admin updates Manager Bob (id=3) within Manager's 3-category ceiling via browser POST
        $resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/team/3/preferences',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'preferences' => [
                        'operational_digest' => '0',
                        'immediate_operational_alerts' => '1',
                        'transactional_host_notices' => '0',
                    ],
                ],
                server: [
                    'REMOTE_ADDR' => '203.0.113.15',
                    'HTTP_USER_AGENT' => 'OVFAdminConsole/1.0',
                ]
            ),
            $this->adminSession
        );

        $this->assertSame(302, $resp->getStatusCode());
        $this->assertSame('/notifications', $resp->getHeader('Location'));
        $this->assertSame('Updated notification preferences for Manager Bob.', $this->adminSession['flash_success'] ?? null);

        $effective = $this->preferenceRepo->getEffectivePreferencesForUser(3, 'manager', true);
        $this->assertFalse($effective['operational_digest']);
        $this->assertTrue($effective['immediate_operational_alerts']);
        $this->assertFalse($effective['transactional_host_notices']);
        $this->assertFalse($effective['financial_parafiscal_reports']);
        $this->assertFalse($effective['payment_security_anomalies']);

        // Verify updated_by attribution in DB
        $stmt = $this->pdo->query("SELECT updated_by FROM admin_notification_preferences WHERE admin_user_id = 3 AND category = 'operational_digest'");
        $this->assertNotFalse($stmt);
        $this->assertSame(1, (int) $stmt->fetchColumn());

        // Verify audit log before/after diff with actor=1, entity=user:3
        $auditSearch = $this->auditRepo->search(['action' => 'notification_preferences_updated']);
        $this->assertSame(1, $auditSearch['total']);
        $entry = $auditSearch['items'][0];
        $this->assertSame('notification_preferences_updated', $entry['action']);
        $this->assertSame('notification_preference', $entry['entity_type']);
        $this->assertSame('user:3', $entry['entity_id']);
        $this->assertSame(1, $entry['admin_user_id']);
        $this->assertSame('203.0.113.15', $entry['ip_address']);
        $this->assertSame('team_admin', $entry['payload_after']['scope'] ?? null);
        $this->assertTrue($entry['payload_before']['preferences']['operational_digest']);
        $this->assertTrue($entry['payload_before']['preferences']['transactional_host_notices']);
        $this->assertFalse($entry['payload_after']['preferences']['operational_digest']);
        $this->assertFalse($entry['payload_after']['preferences']['transactional_host_notices']);

        // 2. Superadmin updates Admin (id=1) via HTMX and receives updated row partial
        $htmxResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/team/1/preferences',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'preferences' => [
                        'financial_parafiscal_reports' => '0',
                    ],
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->superadminSession
        );
        $this->assertSame(200, $htmxResp->getStatusCode());
        $this->assertStringNotContainsString('<!DOCTYPE html>', $htmxResp->getBody());
        $this->assertStringContainsString('id="team-recipient-row-1"', $htmxResp->getBody());
        $this->assertStringContainsString('Updated notification preferences for Manuel Admin.', $htmxResp->getBody());
        $this->assertFalse(
            $this->preferenceRepo->isCategoryEnabledForUser(1, 'admin', NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS)
        );

        // 3. Fail-closed: Admin attempts to grant privileged financial_parafiscal_reports to Manager (id=3) -> 403, ZERO DB changes
        $ceilingBreach = $this->app->handle(
            new Request('POST', '/notifications/team/3/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'operational_digest' => '1',
                    'financial_parafiscal_reports' => '1',
                ],
            ]),
            $this->adminSession
        );
        $this->assertSame(403, $ceilingBreach->getStatusCode());
        // operational_digest must remain false (fail-closed before mutation)
        $this->assertFalse(
            $this->preferenceRepo->isCategoryEnabledForUser(3, 'manager', NotificationCategory::OPERATIONAL_DIGEST)
        );

        // 4. Fail-closed: Superadmin attempts to enable any category for Viewer (id=4) -> 403, ZERO DB rows
        $viewerBreach = $this->app->handle(
            new Request('POST', '/notifications/team/4/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'operational_digest' => '1',
                ],
            ]),
            $this->superadminSession
        );
        $this->assertSame(403, $viewerBreach->getStatusCode());
        $this->assertSame([], $this->preferenceRepo->getRawPreferencesForUser(4));

        // 5. Fail-closed: Admin attempts to modify Inactive Dana (id=5) -> 422, ZERO DB rows
        $inactiveUpdate = $this->app->handle(
            new Request('POST', '/notifications/team/5/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => [
                    'operational_digest' => '0',
                ],
            ], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(422, $inactiveUpdate->getStatusCode());
        $this->assertStringContainsString('Inactive Admin User accounts cannot receive or configure notification preferences.', $inactiveUpdate->getBody());
        $this->assertSame([], $this->preferenceRepo->getRawPreferencesForUser(5));

        // 6. Unknown target user id -> 404
        $missingUser = $this->app->handle(
            new Request('POST', '/notifications/team/999/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => ['operational_digest' => '0'],
            ]),
            $this->adminSession
        );
        $this->assertSame(404, $missingUser->getStatusCode());

        // 7. Unknown category for valid target user -> 422
        $unknownCategory = $this->app->handle(
            new Request('POST', '/notifications/team/3/preferences', post: [
                'csrf_token' => 'valid-csrf-token',
                'preferences' => ['invalid_cat' => '1'],
            ]),
            $this->adminSession
        );
        $this->assertSame(422, $unknownCategory->getStatusCode());

        // Audit count should reflect ONLY the 2 valid mutations (Manager + Admin)
        $this->assertSame(2, $this->auditRepo->search(['action' => 'notification_preferences_updated'])['total']);
    }

    public function testRecentDeliveryLogShowsLatest50PiiFreeRowsAndFiltersByCategoryAndStatus(): void
    {
        // Seed 54 operator-visible deliveries + 1 internal alert-state marker (excluded from log)
        for ($i = 1; $i <= 52; $i++) {
            $ts = $this->now->modify(sprintf('-%d minutes', 120 - $i));
            $this->deliveryRepo->record(
                dedupeKey: sprintf('seed_op_%03d', $i),
                recipientScope: 'user:1',
                category: NotificationCategory::OPERATIONAL_DIGEST,
                eventType: 'operational_digest',
                recipientUserId: 1,
                recipientEmailMasked: 'a***@oceanviewflats.com',
                subject: sprintf('[Ocean View Flats] Operational Digest #%03d', $i),
                status: AdminNotificationDeliveryRepositoryInterface::STATUS_SENT,
                errorMessage: null,
                createdAt: $ts
            );
        }

        // Add a failed financial report delivery (newest #2)
        $this->deliveryRepo->record(
            dedupeKey: 'seed_fin_failed',
            recipientScope: 'user:2',
            category: NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS,
            eventType: 'monthly_financial_digest',
            recipientUserId: 2,
            recipientEmailMasked: 's***@oceanviewflats.com',
            subject: '[Ocean View Flats] Monthly Financial Digest — September 2026',
            status: AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED,
            errorMessage: 'SMTP relay temporarily unavailable',
            createdAt: $this->now->modify('-2 minutes')
        );

        // Add a suppressed fallback delivery (newest #1)
        $this->deliveryRepo->record(
            dedupeKey: 'seed_fallback_suppressed',
            recipientScope: 'fallback',
            category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            eventType: 'channel_sync_degraded',
            recipientUserId: null,
            recipientEmailMasked: 'f***@oceanviewflats.com',
            subject: '[Ocean View Flats] Channel Sync Degraded — Property 1707',
            status: AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
            errorMessage: null,
            createdAt: $this->now->modify('-1 minutes')
        );

        // Internal operational_alert_state marker must NEVER appear in operator delivery log
        $this->deliveryRepo->record(
            dedupeKey: 'info_alert_seen:internal_secret_marker',
            recipientScope: 'user:1',
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: AdminNotificationDeliveryRepositoryInterface::EVENT_TYPE_ALERT_STATE,
            recipientUserId: 1,
            recipientEmailMasked: 'a***@oceanviewflats.com',
            subject: 'INTERNAL_MARKER_SHOULD_NOT_RENDER',
            status: AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
            errorMessage: null,
            createdAt: $this->now
        );

        // 1. Unfiltered GET /notifications caps at 50 latest rows and excludes oldest #001-#004 and internal marker
        $fullResp = $this->app->handle(new Request('GET', '/notifications'), $this->adminSession);
        $this->assertSame(200, $fullResp->getStatusCode());
        $body = $fullResp->getBody();

        $this->assertStringContainsString('data-delivery-log-count="50"', $body);
        $this->assertStringContainsString('Showing 50 recent deliveries (latest 50 max)', $body);
        $this->assertStringContainsString('a***@oceanviewflats.com', $body);
        $this->assertStringContainsString('s***@oceanviewflats.com', $body);
        $this->assertStringContainsString('f***@oceanviewflats.com', $body);
        $this->assertStringContainsString('Fallback', $body);
        $this->assertStringContainsString('SMTP relay temporarily unavailable', $body);
        $this->assertStringContainsString('Operational Digest #052', $body);
        $this->assertStringNotContainsString('Operational Digest #001', $body);
        $this->assertStringNotContainsString('Operational Digest #004', $body);
        $this->assertStringNotContainsString('INTERNAL_MARKER_SHOULD_NOT_RENDER', $body);

        // 2. Filter by category + status via HTMX partial
        $filteredResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/notifications',
                query: [
                    'partial' => 'delivery_log',
                    'delivery_category' => 'financial_parafiscal_reports',
                    'delivery_status' => 'failed',
                ],
                server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'delivery-log-container']
            ),
            $this->superadminSession
        );
        $this->assertSame(200, $filteredResp->getStatusCode());
        $filteredBody = $filteredResp->getBody();

        $this->assertStringNotContainsString('<!DOCTYPE html>', $filteredBody);
        $this->assertStringContainsString('data-delivery-log-count="1"', $filteredBody);
        $this->assertStringContainsString('Monthly Financial Digest — September 2026', $filteredBody);
        $this->assertStringContainsString('s***@oceanviewflats.com', $filteredBody);
        // Verify raw email address is NOT exposed inside the delivery log partial
        $this->assertStringNotContainsString('super@oceanviewflats.com', $filteredBody);
        $this->assertStringNotContainsString('admin@oceanviewflats.com', $filteredBody);
        $this->assertStringNotContainsString('fallback@oceanviewflats.com', $filteredBody);
        $this->assertStringNotContainsString('Operational Digest #052', $filteredBody);
    }

    public function testSendTestDispatchesOperationalAndMonthlyDigestsToActingUserWithoutTouchingScheduledKeys(): void
    {
        // Seed a September 2026 reservation (closed month for Financial Digest) and an October 2026 check-in (for Operational Digest)
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, source)
            VALUES
                ('res_sep_financial', '1707', 'Ana Financial', 'ana.fin@example.com', '+573001112233', '2026-09-10', '2026-09-14', 2400000, 'confirmed', 'direct_web'),
                ('res_oct_today', '1606', 'Carlos Checkin', 'carlos.in@example.com', '+573009998877', '2026-10-20', '2026-10-23', 1800000, 'confirmed', 'direct_web');
        ");

        // 1. Admin dispatches Operational Digest test via standard POST (including spoofed recipient fields that MUST be ignored)
        $opTestResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/test',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'digest_type' => 'operational_digest',
                    'recipient_email' => 'attacker@evil.example',
                    'user_id' => '2',
                ],
                server: [
                    'REMOTE_ADDR' => '198.51.100.77',
                    'HTTP_USER_AGENT' => 'OVFTestRunner/1.0',
                ]
            ),
            $this->adminSession
        );

        $this->assertSame(302, $opTestResp->getStatusCode());
        $this->assertSame('/notifications', $opTestResp->getHeader('Location'));
        $this->assertStringContainsString('Test Operational Digest sent to your email address (a****@oceanviewflats.com)', (string) ($this->adminSession['flash_success'] ?? ''));

        // Strictly 1 email sent to acting admin only
        $sentAfterOp = $this->emailSender->getSentMessages();
        $this->assertCount(1, $sentAfterOp);
        $this->assertSame('admin@oceanviewflats.com', $sentAfterOp[0]['to']);
        $this->assertStringStartsWith('[TEST] ', $sentAfterOp[0]['subject']);
        $this->assertStringContainsString('2026-10-20', $sentAfterOp[0]['subject']);
        $this->assertStringNotContainsString('+573009998877', $sentAfterOp[0]['htmlBody']); // ADR 0012 masked phone

        // Verify test delivery row recorded with distinct test dedupe key; scheduled key untouched
        $opDeliveries = $this->deliveryRepo->listRecent(10, 'operational_digest');
        $this->assertCount(1, $opDeliveries);
        $this->assertSame('operational_digest_test', $opDeliveries[0]->eventType);
        $this->assertStringStartsWith('test_operational_digest:20261020083000-', $opDeliveries[0]->dedupeKey);
        $this->assertSame('sent', $opDeliveries[0]->status);
        $this->assertSame('a****@oceanviewflats.com', $opDeliveries[0]->recipientEmailMasked);
        $this->assertSame('2026-10-20 08:30:00', $opDeliveries[0]->createdAt);
        $this->assertFalse($this->deliveryRepo->hasDedupeKey('operational_digest:2026-10-20'));

        // 2. Superadmin dispatches Monthly Financial Digest test via HTMX -> receives inline status + OOB delivery log refresh
        $finTestResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/test',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'digest_type' => 'monthly_financial',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->superadminSession
        );

        $this->assertSame(200, $finTestResp->getStatusCode());
        $finBody = $finTestResp->getBody();
        $this->assertStringNotContainsString('<!DOCTYPE html>', $finBody);
        $this->assertStringContainsString('Test Monthly Financial Digest sent to your email address (s****@oceanviewflats.com)', $finBody);
        $this->assertStringContainsString('id="delivery-log-container" hx-swap-oob="innerHTML"', $finBody);
        $this->assertStringContainsString('monthly_financial_digest_test', $finBody);

        $sentAfterFin = $this->emailSender->getSentMessages();
        $this->assertCount(2, $sentAfterFin);
        $this->assertSame('super@oceanviewflats.com', $sentAfterFin[1]['to']);
        $this->assertStringStartsWith('[TEST] ', $sentAfterFin[1]['subject']);
        $this->assertStringContainsString('September 2026', $sentAfterFin[1]['subject']);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/financial-report?period=2026-09', $sentAfterFin[1]['htmlBody']);

        // Scheduled monthly_financial:2026-09 dedupe key remains untouched
        $this->assertFalse($this->deliveryRepo->hasDedupeKey('monthly_financial:2026-09'));

        // 3. Prove scheduled CLI digests still dispatch cleanly without colliding with test dedupe keys!
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        $this->assertIsResource($stdout);
        $this->assertIsResource($stderr);

        $opCliExit = SendAdminNotificationsCommand::run(
            argv: ['send-admin-notifications.php', '--type=operational-digest'],
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            now: $this->now,
            stdout: $stdout,
            stderr: $stderr
        );
        $this->assertSame(0, $opCliExit);
        $this->assertTrue($this->deliveryRepo->hasDedupeKey('operational_digest:2026-10-20'));

        $finCliExit = SendAdminNotificationsCommand::run(
            argv: ['send-admin-notifications.php', '--type=monthly-financial'],
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            now: $this->now,
            stdout: $stdout,
            stderr: $stderr
        );
        $this->assertSame(0, $finCliExit);
        $this->assertTrue($this->deliveryRepo->hasDedupeKey('monthly_financial:2026-09'));

        fclose($stdout);
        fclose($stderr);

        // 4. Verify Audit Log recorded both notification_test_dispatched events and is accessible on GET /audit-logs?action=cat:notifications
        $auditSearch = $this->auditRepo->search(['action' => 'notification_test_dispatched']);
        $this->assertSame(2, $auditSearch['total']);
        $this->assertSame('monthly_financial', $auditSearch['items'][0]['payload_after']['digest_type'] ?? null);
        $this->assertSame(2, $auditSearch['items'][0]['admin_user_id']);
        $this->assertSame('s****@oceanviewflats.com', $auditSearch['items'][0]['payload_after']['recipient_email_masked'] ?? null);
        $this->assertSame('operational_digest', $auditSearch['items'][1]['payload_after']['digest_type'] ?? null);
        $this->assertSame(1, $auditSearch['items'][1]['admin_user_id']);
        $this->assertSame('a****@oceanviewflats.com', $auditSearch['items'][1]['payload_after']['recipient_email_masked'] ?? null);

        $auditPage = $this->app->handle(
            new Request('GET', '/audit-logs', query: ['action' => 'cat:notifications']),
            $this->adminSession
        );
        $this->assertSame(200, $auditPage->getStatusCode());
        $this->assertStringContainsString('Notification Test Dispatched', $auditPage->getBody());
        $this->assertStringContainsString('test_operational_digest:', $auditPage->getBody());
        $this->assertStringContainsString('test_monthly_financial:', $auditPage->getBody());

        // 5. Invalid digest_type -> 422 Unprocessable Entity, zero extra emails or audit entries
        $emailCountBeforeInvalid = count($this->emailSender->getSentMessages());
        $invalidResp = $this->app->handle(
            new Request('POST', '/notifications/test', post: [
                'csrf_token' => 'valid-csrf-token',
                'digest_type' => 'unknown_digest',
            ], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(422, $invalidResp->getStatusCode());
        $this->assertStringContainsString('Invalid test digest type', $invalidResp->getBody());
        $this->assertCount($emailCountBeforeInvalid, $this->emailSender->getSentMessages());
        $this->assertSame(2, $this->auditRepo->search(['action' => 'notification_test_dispatched'])['total']);
    }

    public function testSendTestTransportFailureRecordsFailedDeliveryAndAuditEntry(): void
    {
        $failingSender = new InMemoryEmailSender(shouldFail: true);

        $failingApp = AdminApp::createDefault($this->pdo, [
            'email_sender' => $failingSender,
            'recipient_email' => 'fallback@oceanviewflats.com',
            'notifications_now' => $this->now,
        ]);

        $resp = $failingApp->handle(
            new Request(
                method: 'POST',
                uri: '/notifications/test',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'digest_type' => 'operational_digest',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertStringContainsString('Test Operational Digest dispatch failed', $resp->getBody());
        $this->assertStringContainsString('failed', $resp->getBody());

        $deliveries = $this->deliveryRepo->listRecent(10, 'operational_digest', 'failed');
        $this->assertCount(1, $deliveries);
        $this->assertSame('operational_digest_test', $deliveries[0]->eventType);
        $this->assertSame('failed', $deliveries[0]->status);

        $audit = $this->auditRepo->search(['action' => 'notification_test_dispatched']);
        $this->assertSame(1, $audit['total']);
        $this->assertSame('failed', $audit['items'][0]['payload_after']['status'] ?? null);
        $this->assertSame(0, $audit['items'][0]['payload_after']['sent_count'] ?? null);
        $this->assertSame(1, $audit['items'][0]['payload_after']['failed_count'] ?? null);
    }

    public function testDeletedPrivilegedUserWithLiveSessionFailsClosedOnIndexAndDeliveryLogPartial(): void
    {
        // Seed a delivery record so any leak on Team Recipients or Delivery Log would be unmistakable
        $this->deliveryRepo->record(
            dedupeKey: 'confidential_financial:2026-09',
            recipientScope: 'user:1',
            category: NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS,
            eventType: 'monthly_financial_digest',
            recipientUserId: 1,
            recipientEmailMasked: 'a****@oceanviewflats.com',
            subject: 'Confidential Monthly Financial Digest',
            status: AdminNotificationDeliveryRepositoryInterface::STATUS_SENT,
            createdAt: $this->now
        );

        // Delete superadmin (id=2) from admin_users while they still hold a live privileged session
        $this->pdo->exec('DELETE FROM admin_users WHERE id = 2');

        // 1. GET /notifications must fail closed: non-privileged locked view, zero privileged panels
        $deletedSession = $this->superadminSession;
        $indexResp = $this->app->handle(new Request('GET', '/notifications'), $deletedSession);
        $this->assertSame(200, $indexResp->getStatusCode());
        $body = $indexResp->getBody();

        $this->assertStringNotContainsString('data-privileged-panel="team-recipients"', $body);
        $this->assertStringNotContainsString('data-privileged-panel="delivery-log"', $body);
        $this->assertStringNotContainsString('Team Recipients', $body);
        $this->assertStringNotContainsString('Recent Delivery Log', $body);
        $this->assertStringNotContainsString('Send Test / Preview', $body);
        $this->assertStringNotContainsString('Confidential Monthly Financial Digest', $body);
        $this->assertStringNotContainsString('Save Preferences', $body);

        // 2. GET /notifications?partial=delivery_log (HTMX) must fail closed with HTTP 403
        $partialSession = $this->superadminSession;
        $partialResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/notifications',
                query: ['partial' => 'delivery_log', 'delivery_status' => 'sent'],
                server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'delivery-log-container']
            ),
            $partialSession
        );
        $this->assertSame(403, $partialResp->getStatusCode());
        $this->assertStringContainsString('Permission Denied', $partialResp->getBody());
        $this->assertStringNotContainsString('Confidential Monthly Financial Digest', $partialResp->getBody());
    }
}
