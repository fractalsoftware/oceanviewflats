<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationMessage;
use OceanViewFlats\Domain\Notifications\AdminNotificationPreferenceRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipient;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipientResolver;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AdminNotificationCoreTest extends TestCase
{
    private PDO $pdo;
    private PdoAdminNotificationPreferenceRepository $preferenceRepo;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;
    private DateTimeZone $bogotaTz;

    protected function setUp(): void
    {
        $this->bogotaTz = new DateTimeZone('America/Bogota');
        $this->pdo = StrictMysqlPdo::sqliteMemory();
        MigrationRunner::run($this->pdo, 'memory_db');

        $this->preferenceRepo = new PdoAdminNotificationPreferenceRepository($this->pdo);
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);
    }

    public function testNotificationCategoryRoleCeilingsAreFailClosed(): void
    {
        $this->assertCount(5, NotificationCategory::cases());

        // Operational + Host Notices: superadmin, admin, manager
        foreach ([
            NotificationCategory::OPERATIONAL_DIGEST,
            NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
        ] as $category) {
            $this->assertTrue($category->isRoleEligible('superadmin'));
            $this->assertTrue($category->isRoleEligible('ADMIN'));
            $this->assertTrue($category->isRoleEligible(' manager '));
            $this->assertFalse($category->isRoleEligible('viewer'));
            $this->assertFalse($category->isRoleEligible(''));
            $this->assertFalse($category->isRoleEligible('owner'));
            $this->assertFalse($category->isPrivilegedOnly());
        }

        // Financial + Security Anomalies: superadmin, admin only
        foreach ([
            NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS,
            NotificationCategory::PAYMENT_SECURITY_ANOMALIES,
        ] as $category) {
            $this->assertTrue($category->isRoleEligible('superadmin'));
            $this->assertTrue($category->isRoleEligible('admin'));
            $this->assertFalse($category->isRoleEligible('manager'));
            $this->assertFalse($category->isRoleEligible('viewer'));
            $this->assertFalse($category->isRoleEligible('unknown'));
            $this->assertTrue($category->isPrivilegedOnly());
        }

        $this->assertCount(5, NotificationCategory::eligibleForRole('superadmin'));
        $this->assertCount(5, NotificationCategory::eligibleForRole('admin'));
        $this->assertCount(3, NotificationCategory::eligibleForRole('manager'));
        $this->assertCount(0, NotificationCategory::eligibleForRole('viewer'));
    }

    public function testRecipientResolutionAppliesDefaultOnAndSendTimeRoleCeilings(): void
    {
        $this->seedStandardAdminTeam();

        $resolver = new AdminNotificationRecipientResolver(
            $this->preferenceRepo,
            'emergency-fallback@oceanviewflats.com'
        );

        // Operational Digest: superadmin, admin, manager (viewer and inactive admin excluded; no fallback)
        $digestRecipients = $resolver->resolveRecipients(NotificationCategory::OPERATIONAL_DIGEST);
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            array_map(static fn (AdminNotificationRecipient $r): string => $r->email, $digestRecipients)
        );
        foreach ($digestRecipients as $recipient) {
            $this->assertFalse($recipient->isFallback);
            $this->assertStringStartsWith('user:', $recipient->recipientScope());
        }

        // Financial Reports: superadmin and admin ONLY (manager, viewer, inactive excluded)
        $financialRecipients = $resolver->resolveRecipients(NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS);
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com'],
            array_map(static fn (AdminNotificationRecipient $r): string => $r->email, $financialRecipients)
        );
    }

    public function testRoleDemotionAndDeactivationTakeEffectImmediatelyDespiteStalePreferenceRows(): void
    {
        $this->seedStandardAdminTeam();

        // Admin (id=2) explicitly saves financial_parafiscal_reports = true and operational_digest = true
        $this->preferenceRepo->setUserPreference(2, NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, true, 2);
        $this->preferenceRepo->setUserPreference(2, NotificationCategory::OPERATIONAL_DIGEST, true, 2);
        // Superadmin (id=1) opts out of financial reports so we can observe Admin's exclusion clearly
        $this->preferenceRepo->setUserPreference(1, NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, false, 1);

        $resolver = new AdminNotificationRecipientResolver(
            $this->preferenceRepo,
            'emergency-fallback@oceanviewflats.com'
        );

        // Before demotion: Admin (id=2) receives financial reports
        $before = $resolver->resolveRecipients(NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS);
        $this->assertSame(['admin@oceanviewflats.com'], array_map(static fn ($r) => $r->email, $before));
        $this->assertTrue($resolver->isCategoryEnabledForRecipient($before[0], NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS));

        // Demote Admin (id=2) to manager in DB -> stale preference row MUST NOT grant financial reports
        $this->pdo->exec("UPDATE admin_users SET role = 'manager' WHERE id = 2");

        $afterDemotion = $resolver->resolveRecipients(NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS);
        // Zero eligible active privileged users -> MUST fail closed (never leak privileged categories to RECIPIENT_EMAIL)
        $this->assertSame([], $afterDemotion);
        $this->assertFalse($resolver->isCategoryEnabledForRecipient($before[0], NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS));

        // Demoted user still receives operational digest while active
        $opAfterDemotion = $resolver->resolveRecipients(NotificationCategory::OPERATIONAL_DIGEST);
        $this->assertContains('admin@oceanviewflats.com', array_map(static fn ($r) => $r->email, $opAfterDemotion));

        // Deactivate user (id=2) -> immediately excluded from operational digest too despite stale row
        $this->pdo->exec("UPDATE admin_users SET is_active = 0 WHERE id = 2");
        $opAfterDeactivation = $resolver->resolveRecipients(NotificationCategory::OPERATIONAL_DIGEST);
        $this->assertNotContains('admin@oceanviewflats.com', array_map(static fn ($r) => $r->email, $opAfterDeactivation));
    }

    public function testFallbackEmailIsUsedIfAndOnlyIfZeroEligibleActiveAdminUsersMatch(): void
    {
        // Only a viewer exists -> zero eligible users -> fallback resolves
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES (10, 'viewer@oceanviewflats.com', 'hash', 'Viewer Only', 'viewer', 1);
        ");

        $resolver = new AdminNotificationRecipientResolver(
            $this->preferenceRepo,
            'fallback@oceanviewflats.com'
        );

        $fallbackOnly = $resolver->resolveRecipients(NotificationCategory::TRANSACTIONAL_HOST_NOTICES);
        $this->assertCount(1, $fallbackOnly);
        $this->assertTrue($fallbackOnly[0]->isFallback);
        $this->assertNull($fallbackOnly[0]->userId);
        $this->assertSame('fallback@oceanviewflats.com', $fallbackOnly[0]->email);
        $this->assertSame('fallback', $fallbackOnly[0]->recipientScope());

        // Add an active manager -> manager resolves and fallback MUST NOT be added (no double-sending)
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES (11, 'mgr@oceanviewflats.com', 'hash', 'Manager One', 'manager', 1);
        ");
        $withManager = $resolver->resolveRecipients(NotificationCategory::TRANSACTIONAL_HOST_NOTICES);
        $this->assertCount(1, $withManager);
        $this->assertFalse($withManager[0]->isFallback);
        $this->assertSame('mgr@oceanviewflats.com', $withManager[0]->email);

        // Manager explicitly opts out -> zero eligible active users -> fallback resolves again
        $this->preferenceRepo->setUserPreference(11, NotificationCategory::TRANSACTIONAL_HOST_NOTICES, false, 11);
        $afterOptOut = $resolver->resolveRecipients(NotificationCategory::TRANSACTIONAL_HOST_NOTICES);
        $this->assertCount(1, $afterOptOut);
        $this->assertTrue($afterOptOut[0]->isFallback);
        $this->assertSame('fallback@oceanviewflats.com', $afterOptOut[0]->email);
    }

    public function testPrivilegedCategoriesNeverFallBackToRecipientEmail(): void
    {
        // Only non-privileged manager & viewer exist (zero active admin/superadmin)
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (10, 'viewer@oceanviewflats.com', 'hash', 'Viewer Only', 'viewer', 1),
                (11, 'mgr@oceanviewflats.com', 'hash', 'Manager Only', 'manager', 1),
                (12, 'inactive.admin@oceanviewflats.com', 'hash', 'Inactive Admin', 'admin', 0);
        ");

        $resolver = new AdminNotificationRecipientResolver(
            $this->preferenceRepo,
            'shared-fallback@oceanviewflats.com'
        );

        // Both privileged-only categories MUST return [] even when RECIPIENT_EMAIL is configured (and even with override)
        $this->assertSame(
            [],
            $resolver->resolveRecipients(NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, 'override-fallback@oceanviewflats.com')
        );
        $this->assertSame(
            [],
            $resolver->resolveRecipients(NotificationCategory::PAYMENT_SECURITY_ANOMALIES, 'override-fallback@oceanviewflats.com')
        );

        // Even if an active admin exists and explicitly opts out of both privileged categories, MUST return []
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES (13, 'optout.admin@oceanviewflats.com', 'hash', 'OptOut Admin', 'admin', 1);
        ");
        $this->preferenceRepo->setUserPreference(13, NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, false, 13);
        $this->preferenceRepo->setUserPreference(13, NotificationCategory::PAYMENT_SECURITY_ANOMALIES, false, 13);

        $this->assertSame([], $resolver->resolveRecipients(NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS));
        $this->assertSame([], $resolver->resolveRecipients(NotificationCategory::PAYMENT_SECURITY_ANOMALIES));

        // When DB lookup fails, privileged-only categories STILL fail closed while non-privileged uses emergency fallback
        $throwingRepo = new class implements AdminNotificationPreferenceRepositoryInterface {
            public function listActiveAdminUsers(): array
            {
                throw new \RuntimeException('DB unavailable');
            }
            public function listAllAdminUsers(): array
            {
                throw new \RuntimeException('DB unavailable');
            }
            public function findAdminUserById(int $adminUserId): ?array
            {
                return null;
            }
            public function getRawPreferencesForUser(int $adminUserId): array
            {
                return [];
            }
            public function getRawPreferencesForUsers(array $adminUserIds): array
            {
                return [];
            }
            public function getEffectivePreferencesForUser(int $adminUserId, string $role, bool $isActive = true): array
            {
                return [];
            }
            public function isCategoryEnabledForUser(int $adminUserId, string $role, NotificationCategory $category, bool $isActive = true): bool
            {
                return false;
            }
            public function setUserPreference(int $adminUserId, NotificationCategory $category, bool $isEnabled, ?int $updatedBy = null, ?DateTimeImmutable $now = null): void
            {
            }
            public function saveUserPreferences(int $adminUserId, array $preferences, ?int $updatedBy = null, ?DateTimeImmutable $now = null): void
            {
            }
        };

        $dbOutageResolver = new AdminNotificationRecipientResolver($throwingRepo, 'shared-fallback@oceanviewflats.com');
        $this->assertSame([], $dbOutageResolver->resolveRecipients(NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS));
        $this->assertSame([], $dbOutageResolver->resolveRecipients(NotificationCategory::PAYMENT_SECURITY_ANOMALIES));

        $opFallback = $dbOutageResolver->resolveRecipients(NotificationCategory::TRANSACTIONAL_HOST_NOTICES);
        $this->assertCount(1, $opFallback);
        $this->assertTrue($opFallback[0]->isFallback);
        $this->assertSame('shared-fallback@oceanviewflats.com', $opFallback[0]->email);
    }

    public function testDeliveryRepositoryLikePrefixEscapesSpecialCharactersWithPortableEscapeChar(): void
    {
        $t0 = new DateTimeImmutable('2026-10-20 08:00:00', $this->bogotaTz);

        // Seed literal keys vs wildcard-lookalike keys exercising %, _, and ! characters
        $this->deliveryRepo->record(
            dedupeKey: 'alert_100%!_exact:2026-10-20',
            recipientScope: 'user:1',
            category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            eventType: 'special_prefix_event',
            recipientUserId: null,
            recipientEmailMasked: 's****@oceanviewflats.com',
            subject: 'Exact match row',
            status: AdminNotificationDeliveryRepositoryInterface::STATUS_SENT,
            createdAt: $t0
        );
        // Would falsely match if % or _ were unescaped SQL wildcards
        $this->deliveryRepo->record(
            dedupeKey: 'alertX100ZZZ!Xexact:2026-10-20',
            recipientScope: 'user:1',
            category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            eventType: 'special_prefix_event',
            recipientUserId: null,
            recipientEmailMasked: 's****@oceanviewflats.com',
            subject: 'Wildcard trap row',
            status: AdminNotificationDeliveryRepositoryInterface::STATUS_SENT,
            createdAt: $t0->modify('+5 minutes')
        );

        $prefix = 'alert_100%!_';
        $this->assertTrue($this->deliveryRepo->hasRecentDelivery(
            eventType: 'special_prefix_event',
            since: $t0->modify('-1 minute'),
            dedupeKeyPrefix: $prefix,
            recipientScope: 'user:1'
        ));
        $this->assertSame(1, $this->deliveryRepo->countRecentDeliveries(
            eventType: 'special_prefix_event',
            since: $t0->modify('-1 minute'),
            dedupeKeyPrefix: $prefix
        ));
        $latest = $this->deliveryRepo->findLatestByDedupeKeyPrefix($prefix, 'user:1');
        $this->assertNotNull($latest);
        $this->assertSame('alert_100%!_exact:2026-10-20', $latest->dedupeKey);

        // Non-existent literal prefix with wildcards must match 0 rows
        $this->assertFalse($this->deliveryRepo->hasRecentDelivery(
            eventType: 'special_prefix_event',
            since: $t0->modify('-1 minute'),
            dedupeKeyPrefix: 'alert_%!_missing:',
            recipientScope: 'user:1'
        ));
        $this->assertSame(0, $this->deliveryRepo->countRecentDeliveries(
            eventType: 'special_prefix_event',
            since: $t0->modify('-1 minute'),
            dedupeKeyPrefix: 'alert_%!_missing:'
        ));
        $this->assertNull($this->deliveryRepo->findLatestByDedupeKeyPrefix('alert_%!_missing:', 'user:1'));
    }

    public function testDispatcherSendsIndividuallyEnforcesIdempotencyAndRecordsPiiFreeLedger(): void
    {
        $this->seedStandardAdminTeam();
        $sender = new InMemoryEmailSender();
        $now = new DateTimeImmutable('2026-10-20 07:00:00', $this->bogotaTz);

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $sender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        // Pass accidental Cc/Bcc headers to prove dispatcher strips shared recipient headers
        $first = $dispatcher->dispatch(
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: 'operational_digest',
            dedupeKey: 'operational_digest:2026-10-20',
            subject: '[Ocean View Flats] Operational Digest - 2026-10-20',
            htmlBody: '<p>Morning summary</p>',
            headers: ['Cc' => 'leak@example.com', 'Bcc' => 'hidden@example.com', 'X-OVF-Test' => '1']
        );

        $this->assertSame(3, $first->sentCount);
        $this->assertSame(0, $first->failedCount);
        $this->assertSame(0, $first->skippedDuplicateCount);
        $this->assertFalse($first->usedFallback);
        $this->assertSame(3, $sender->count());

        $sentMessages = $sender->getSentMessages();
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            array_map(static fn (array $m): string => $m['to'], $sentMessages)
        );
        foreach ($sentMessages as $msg) {
            $this->assertArrayNotHasKey('Cc', $msg['headers']);
            $this->assertArrayNotHasKey('Bcc', $msg['headers']);
            $this->assertSame('1', $msg['headers']['X-OVF-Test'] ?? null);
        }

        // Verify PII-free delivery ledger rows
        $records = $this->deliveryRepo->listRecent(50);
        $this->assertCount(3, $records);
        foreach ($records as $record) {
            $this->assertSame('sent', $record->status);
            $this->assertSame('operational_digest', $record->category);
            $this->assertStringContainsString('****@oceanviewflats.com', $record->recipientEmailMasked);
            $this->assertStringNotContainsString('super@oceanviewflats.com', $record->recipientEmailMasked);
            $this->assertStringNotContainsString('admin@oceanviewflats.com', $record->recipientEmailMasked);
            $this->assertStringNotContainsString('manager@oceanviewflats.com', $record->recipientEmailMasked);
        }

        // Second dispatch with identical dedupe_key is idempotent (zero new emails)
        $duplicate = $dispatcher->dispatch(
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: 'operational_digest',
            dedupeKey: 'operational_digest:2026-10-20',
            subject: '[Ocean View Flats] Operational Digest - 2026-10-20',
            htmlBody: '<p>Morning summary</p>'
        );
        $this->assertSame(0, $duplicate->sentCount);
        $this->assertSame(3, $duplicate->skippedDuplicateCount);
        $this->assertSame(3, $sender->count());

        // Forced re-run bypasses idempotency and records distinct forced delivery rows
        $forced = $dispatcher->dispatch(
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: 'operational_digest',
            dedupeKey: 'operational_digest:2026-10-20',
            subject: '[Ocean View Flats] Operational Digest - 2026-10-20',
            htmlBody: '<p>Forced rerun</p>',
            force: true
        );
        $this->assertSame(3, $forced->sentCount);
        $this->assertStringStartsWith('operational_digest:2026-10-20:force:', $forced->dedupeKey);
        $this->assertSame(6, $sender->count());
        $this->assertCount(6, $this->deliveryRepo->listRecent(50));
    }

    public function testFallbackDeliveryIsIdempotentViaNonNullRecipientScope(): void
    {
        $sender = new InMemoryEmailSender();
        $now = new DateTimeImmutable('2026-10-20 09:00:00', $this->bogotaTz);

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $sender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $first = $dispatcher->dispatch(
            category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
            eventType: 'contact_inquiry',
            dedupeKey: 'contact_inquiry:abc123',
            subject: 'New Contact Inquiry from Jane Doe',
            htmlBody: '<p>Hello!</p>',
            ledgerSubject: 'New Contact Inquiry'
        );

        $this->assertSame(1, $first->sentCount);
        $this->assertTrue($first->usedFallback);
        $this->assertSame(1, $sender->count());

        // Ledger stores PII-free ledgerSubject and masked fallback email with recipient_scope='fallback'
        $record = $this->deliveryRepo->findByDedupeKeyAndScope('contact_inquiry:abc123', 'fallback');
        $this->assertNotNull($record);
        $this->assertNull($record->recipientUserId);
        $this->assertSame('f****@oceanviewflats.com', $record->recipientEmailMasked);
        $this->assertSame('New Contact Inquiry', $record->subject);
        $this->assertStringNotContainsString('Jane Doe', $record->subject);

        // Replaying the same fallback dedupe_key does NOT double-send
        $second = $dispatcher->dispatch(
            category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
            eventType: 'contact_inquiry',
            dedupeKey: 'contact_inquiry:abc123',
            subject: 'New Contact Inquiry from Jane Doe',
            htmlBody: '<p>Hello!</p>',
            ledgerSubject: 'New Contact Inquiry'
        );
        $this->assertSame(0, $second->sentCount);
        $this->assertSame(1, $second->skippedDuplicateCount);
        $this->assertSame(1, $sender->count());
    }

    public function testPerRecipientFailureIsolationDoesNotAbortRemainingRecipientsOrTriggerRecursiveAlerts(): void
    {
        $this->seedStandardAdminTeam();

        // Recipient-selective failing double: fails with false for super@, throws for admin@, succeeds for manager@
        $selectiveSender = new class implements EmailSenderInterface {
            /** @var list<array{to: string, subject: string}> */
            public array $attempts = [];
            /** @var list<array{to: string, subject: string}> */
            public array $delivered = [];

            public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
            {
                $this->attempts[] = ['to' => $to, 'subject' => $subject];

                if ($to === 'super@oceanviewflats.com') {
                    return false;
                }
                if ($to === 'admin@oceanviewflats.com') {
                    throw new RuntimeException('SMTP connection refused for recipient');
                }

                $this->delivered[] = ['to' => $to, 'subject' => $subject];

                return true;
            }
        };

        $now = new DateTimeImmutable('2026-10-20 10:15:00', $this->bogotaTz);
        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $selectiveSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        $result = $dispatcher->dispatch(
            category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            eventType: 'clearance_sync_failed',
            dedupeKey: 'clearance_sync_failed:res_001:attempt_1',
            subject: '[Alert] Condominium Clearance Sync Failed (res_001)',
            htmlBody: '<p>Clearance failed</p>'
        );

        $this->assertSame(1, $result->sentCount);
        $this->assertSame(2, $result->failedCount);
        $this->assertTrue($result->hasDeliveries());
        $this->assertTrue($result->hasFailures());

        // Exactly 3 send attempts (strictly zero recursive failure-alert emails)
        $this->assertCount(3, $selectiveSender->attempts);
        $this->assertCount(1, $selectiveSender->delivered);
        $this->assertSame('manager@oceanviewflats.com', $selectiveSender->delivered[0]['to']);

        // Ledger captures 2 failed + 1 sent rows with sanitized error messages
        $failedRows = $this->deliveryRepo->listRecent(50, null, AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED);
        $sentRows = $this->deliveryRepo->listRecent(50, null, AdminNotificationDeliveryRepositoryInterface::STATUS_SENT);
        $this->assertCount(2, $failedRows);
        $this->assertCount(1, $sentRows);
        $this->assertSame('user:3', $sentRows[0]->recipientScope);

        $adminFailure = $this->deliveryRepo->findByDedupeKeyAndScope('clearance_sync_failed:res_001:attempt_1', 'user:2');
        $this->assertNotNull($adminFailure);
        $this->assertSame('failed', $adminFailure->status);
        $this->assertSame('SMTP connection refused for recipient', $adminFailure->errorMessage);
    }

    public function testDryRunPerRecipientSuppressionAndCooldownWindow(): void
    {
        $this->seedStandardAdminTeam();
        $sender = new InMemoryEmailSender();
        $t0 = new DateTimeImmutable('2026-10-20 07:00:00', $this->bogotaTz);

        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $sender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $t0
        );

        // 1. Dry-run evaluates per-recipient suppression without sending or persisting
        $dryRun = $dispatcher->dispatchPerRecipient(
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: 'operational_digest',
            dedupeKey: 'operational_digest:2026-10-20',
            messageBuilder: static function (AdminNotificationRecipient $recipient): ?AdminNotificationMessage {
                if (!$recipient->isPrivileged()) {
                    return null; // Suppress manager when only privileged alert is active
                }
                return new AdminNotificationMessage(
                    subject: 'Digest for ' . $recipient->role,
                    htmlBody: '<p>Privileged alert</p>',
                    ledgerSubject: 'Daily Operational Digest'
                );
            },
            dryRun: true
        );

        $this->assertTrue($dryRun->dryRun);
        $this->assertSame(0, $dryRun->sentCount);
        $this->assertSame(1, $dryRun->suppressedCount);
        $this->assertSame(0, $sender->count());
        $this->assertCount(0, $this->deliveryRepo->listRecent(50));

        // 2. Real per-recipient dispatch sends to privileged users and suppresses manager
        $real = $dispatcher->dispatchPerRecipient(
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: 'operational_digest',
            dedupeKey: 'operational_digest:2026-10-20',
            messageBuilder: static function (AdminNotificationRecipient $recipient): ?AdminNotificationMessage {
                if (!$recipient->isPrivileged()) {
                    return null;
                }
                return new AdminNotificationMessage(
                    subject: 'Digest for ' . $recipient->role,
                    htmlBody: '<p>Privileged alert</p>',
                    ledgerSubject: 'Daily Operational Digest'
                );
            },
            recordSuppressed: true
        );

        $this->assertSame(2, $real->sentCount);
        $this->assertSame(1, $real->suppressedCount);
        $this->assertSame(2, $sender->count());
        $this->assertCount(
            1,
            $this->deliveryRepo->listRecent(50, null, AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED)
        );

        // 3. Cooldown window check with underscore prefix (verifies portable ESCAPE '!')
        $alertFirst = $dispatcher->dispatch(
            category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            eventType: 'channel_sync_degraded',
            dedupeKey: 'channel_sync_degraded:1606:2026-10-20-07-00',
            subject: 'Channel Sync Degraded (1606)',
            htmlBody: '<p>Degraded</p>',
            cooldownSeconds: 21600, // 6 hours
            cooldownDedupePrefix: 'channel_sync_degraded:1606:',
            now: $t0
        );
        $this->assertSame(3, $alertFirst->sentCount);

        // 2 hours later: suppressed by 6h cooldown and recorded with status='suppressed'
        $t2h = new DateTimeImmutable('2026-10-20 09:00:00', $this->bogotaTz);
        $alertSuppressed = $dispatcher->dispatch(
            category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            eventType: 'channel_sync_degraded',
            dedupeKey: 'channel_sync_degraded:1606:2026-10-20-09-00',
            subject: 'Channel Sync Degraded (1606)',
            htmlBody: '<p>Still degraded</p>',
            cooldownSeconds: 21600,
            cooldownDedupePrefix: 'channel_sync_degraded:1606:',
            now: $t2h
        );
        $this->assertSame(0, $alertSuppressed->sentCount);
        $this->assertSame(3, $alertSuppressed->suppressedCount);
        $this->assertSame(
            3,
            $this->deliveryRepo->countRecentDeliveries(
                'channel_sync_degraded',
                $t0,
                'channel_sync_degraded:1606:',
                [AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED]
            )
        );
        // Cooldown suppression rows are surfaced in Recent Delivery Log under status='suppressed'
        $this->assertCount(
            3,
            $this->deliveryRepo->listRecent(
                50,
                NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS->value,
                AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED
            )
        );

        // 7 hours after first send (only 5h after 09:00 suppressed row): STATUS_SUPPRESSED must NOT extend cooldown -> sends again!
        $t7h = new DateTimeImmutable('2026-10-20 14:00:00', $this->bogotaTz);
        $alertAfterCooldown = $dispatcher->dispatch(
            category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
            eventType: 'channel_sync_degraded',
            dedupeKey: 'channel_sync_degraded:1606:2026-10-20-14-00',
            subject: 'Channel Sync Degraded (1606)',
            htmlBody: '<p>Still degraded after 7h</p>',
            cooldownSeconds: 21600,
            cooldownDedupePrefix: 'channel_sync_degraded:1606:',
            now: $t7h
        );
        $this->assertSame(3, $alertAfterCooldown->sentCount);

        $latest = $this->deliveryRepo->findLatestByDedupeKeyPrefix('channel_sync_degraded:1606:', 'user:1');
        $this->assertNotNull($latest);
        $this->assertSame('channel_sync_degraded:1606:2026-10-20-14-00', $latest->dedupeKey);
        $this->assertSame(
            6,
            $this->deliveryRepo->countRecentDeliveries(
                'channel_sync_degraded',
                $t0,
                'channel_sync_degraded:1606:',
                [AdminNotificationDeliveryRepositoryInterface::STATUS_SENT]
            )
        );
        $this->assertSame(
            9,
            $this->deliveryRepo->countRecentDeliveries('channel_sync_degraded', $t0, 'channel_sync_degraded:1606:')
        );
    }

    private function seedStandardAdminTeam(): void
    {
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Super Admin', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Primary Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Ops Manager', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Readonly Viewer', 'viewer', 1),
                (5, 'inactive@oceanviewflats.com', 'hash', 'Former Admin', 'admin', 0);
        ");
    }
}
