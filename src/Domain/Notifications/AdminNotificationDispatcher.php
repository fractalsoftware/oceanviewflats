<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use PDO;
use Throwable;

/**
 * Authoritative Admin Notification dispatcher implementing ADR 0017 invariants:
 * - Individual per-recipient delivery via EmailSenderInterface (never shared To/Cc/Bcc headers).
 * - Send-time RBAC recipient resolution with strict emergency-only RECIPIENT_EMAIL fallback.
 * - Database-enforced (dedupe_key, recipient_scope) idempotency and optional cooldown windows.
 * - Per-recipient failure isolation with strictly zero recursive failure-alert loops.
 * - PII-free delivery ledger recording (masked recipient emails and sanitized subjects).
 */
final class AdminNotificationDispatcher implements AdminNotificationServiceInterface
{
    private const MAX_DEDUPE_KEY_LEN = 191;

    public function __construct(
        private readonly AdminNotificationRecipientResolverInterface $recipientResolver,
        private readonly AdminNotificationDeliveryRepositoryInterface $deliveryRepository,
        private readonly EmailSenderInterface $emailSender,
        private readonly ?DateTimeImmutable $now = null
    ) {
    }

    public static function createDefault(
        PDO $pdo,
        EmailSenderInterface $emailSender,
        ?string $fallbackEmail = null,
        ?DateTimeImmutable $now = null
    ): self {
        $preferenceRepository = new PdoAdminNotificationPreferenceRepository($pdo);
        $deliveryRepository = new PdoAdminNotificationDeliveryRepository($pdo);
        $recipientResolver = new AdminNotificationRecipientResolver($preferenceRepository, $fallbackEmail);

        return new self(
            recipientResolver: $recipientResolver,
            deliveryRepository: $deliveryRepository,
            emailSender: $emailSender,
            now: $now
        );
    }

    public function getDeliveryRepository(): AdminNotificationDeliveryRepositoryInterface
    {
        return $this->deliveryRepository;
    }

    /**
     * @param array<string, string> $headers
     */
    public function dispatch(
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        string $subject,
        string $htmlBody,
        array $headers = [],
        ?string $ledgerSubject = null,
        bool $force = false,
        bool $dryRun = false,
        ?int $cooldownSeconds = null,
        ?string $cooldownDedupePrefix = null,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult {
        $message = new AdminNotificationMessage(
            subject: $subject,
            htmlBody: $htmlBody,
            headers: $headers,
            ledgerSubject: $ledgerSubject
        );

        $recipients = $this->recipientResolver->resolveRecipients($category);

        return $this->executeForRecipients(
            recipients: $recipients,
            category: $category,
            eventType: $eventType,
            dedupeKey: $dedupeKey,
            messageBuilder: static fn (AdminNotificationRecipient $_recipient): AdminNotificationMessage => $message,
            force: $force,
            dryRun: $dryRun,
            recordSuppressed: false,
            cooldownSeconds: $cooldownSeconds,
            cooldownDedupePrefix: $cooldownDedupePrefix,
            cooldownSuppressedSubject: $message->effectiveLedgerSubject(),
            now: $now
        );
    }

    /**
     * @param callable(AdminNotificationRecipient): ?AdminNotificationMessage $messageBuilder
     */
    public function dispatchPerRecipient(
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        callable $messageBuilder,
        bool $force = false,
        bool $dryRun = false,
        bool $recordSuppressed = false,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult {
        $recipients = $this->recipientResolver->resolveRecipients($category);

        return $this->executeForRecipients(
            recipients: $recipients,
            category: $category,
            eventType: $eventType,
            dedupeKey: $dedupeKey,
            messageBuilder: $messageBuilder,
            force: $force,
            dryRun: $dryRun,
            recordSuppressed: $recordSuppressed,
            cooldownSeconds: null,
            cooldownDedupePrefix: null,
            cooldownSuppressedSubject: null,
            now: $now
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public function dispatchToRecipient(
        AdminNotificationRecipient $recipient,
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        string $subject,
        string $htmlBody,
        array $headers = [],
        ?string $ledgerSubject = null,
        bool $force = false,
        bool $dryRun = false,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult {
        $message = new AdminNotificationMessage(
            subject: $subject,
            htmlBody: $htmlBody,
            headers: $headers,
            ledgerSubject: $ledgerSubject
        );

        return $this->executeForRecipients(
            recipients: [$recipient],
            category: $category,
            eventType: $eventType,
            dedupeKey: $dedupeKey,
            messageBuilder: static fn (AdminNotificationRecipient $_r): AdminNotificationMessage => $message,
            force: $force,
            dryRun: $dryRun,
            recordSuppressed: false,
            cooldownSeconds: null,
            cooldownDedupePrefix: null,
            cooldownSuppressedSubject: null,
            now: $now
        );
    }

    /**
     * @param list<AdminNotificationRecipient> $recipients
     * @param callable(AdminNotificationRecipient): ?AdminNotificationMessage $messageBuilder
     */
    private function executeForRecipients(
        array $recipients,
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        callable $messageBuilder,
        bool $force,
        bool $dryRun,
        bool $recordSuppressed,
        ?int $cooldownSeconds,
        ?string $cooldownDedupePrefix,
        ?string $cooldownSuppressedSubject,
        ?DateTimeImmutable $now
    ): AdminNotificationDispatchResult {
        $effectiveNow = ($now ?? $this->now ?? new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))
            ->setTimezone(new DateTimeZone('America/Bogota'));

        $effectiveDedupeKey = $force
            ? $this->buildForcedDedupeKey($dedupeKey, $effectiveNow)
            : $this->truncateDedupeKey($dedupeKey);

        $usedFallback = count($recipients) === 1 && $recipients[0]->isFallback;

        $sentCount = 0;
        $failedCount = 0;
        $suppressedCount = 0;
        $skippedDuplicateCount = 0;
        /** @var list<array{recipient_scope: string, recipient_user_id: int|null, email_masked: string, status: string, subject: string|null, reason: string|null, error: string|null}> $outcomes */
        $outcomes = [];

        foreach ($recipients as $recipient) {
            $scope = $recipient->recipientScope();
            $maskedEmail = $recipient->maskedEmail();

            // 1. Per-(dedupe_key, recipient_scope) idempotency check (skipped when --force uses a fresh key)
            if (!$force && $this->safeHasDelivery($category, $eventType, $effectiveDedupeKey, $scope, $maskedEmail)) {
                $skippedDuplicateCount++;
                $outcomes[] = [
                    'recipient_scope' => $scope,
                    'recipient_user_id' => $recipient->userId,
                    'email_masked' => $maskedEmail,
                    'status' => 'skipped_duplicate',
                    'subject' => null,
                    'reason' => 'already_recorded',
                    'error' => null,
                ];
                continue;
            }

            // 2. Optional anti-storm cooldown window check
            if (!$force && $cooldownSeconds !== null && $cooldownSeconds > 0) {
                $since = $effectiveNow->modify("-{$cooldownSeconds} seconds");
                if ($this->safeHasRecentDelivery(
                    category: $category,
                    eventType: $eventType,
                    dedupeKey: $effectiveDedupeKey,
                    since: $since,
                    dedupeKeyPrefix: $cooldownDedupePrefix,
                    recipientScope: $scope,
                    maskedEmail: $maskedEmail
                )) {
                    $suppressedCount++;
                    $suppressedSubject = ($cooldownSuppressedSubject !== null && trim($cooldownSuppressedSubject) !== '')
                        ? $cooldownSuppressedSubject
                        : 'Cooldown suppressed (' . $eventType . ')';
                    $suppressedDedupeKey = $this->buildCooldownSuppressedDedupeKey($effectiveDedupeKey);

                    // Record cooldown-suppressed dispatches under a distinct :suppressed key so:
                    // - /notifications Recent Delivery Log ("Suppressed" filter) surfaces real operational suppressions,
                    // - STATUS_SENT cooldown windows are never extended (safeHasRecentDelivery filters STATUS_SENT),
                    // - coarse bucketed keys (e.g. hourly webhook buckets) can still send once the rolling cooldown expires.
                    if (!$dryRun && !$this->safeHasDelivery($category, $eventType, $suppressedDedupeKey, $scope, $maskedEmail)) {
                        $this->safeRecordDelivery(
                            dedupeKey: $suppressedDedupeKey,
                            recipientScope: $scope,
                            category: $category,
                            eventType: $eventType,
                            recipientUserId: $recipient->userId,
                            recipientEmailMasked: $maskedEmail,
                            subject: $suppressedSubject,
                            status: AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
                            errorMessage: null,
                            createdAt: $effectiveNow
                        );
                    }

                    $outcomes[] = [
                        'recipient_scope' => $scope,
                        'recipient_user_id' => $recipient->userId,
                        'email_masked' => $maskedEmail,
                        'status' => AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
                        'subject' => $suppressedSubject,
                        'reason' => 'cooldown_active',
                        'error' => null,
                    ];
                    continue;
                }
            }

            // 3. Build per-recipient payload (may return null to suppress quiet-day / RBAC-filtered digest)
            try {
                $message = $messageBuilder($recipient);
            } catch (Throwable $e) {
                $errorMessage = 'Message rendering failed: ' . $e->getMessage();
                $failedCount++;
                $this->logSafeError($category, $eventType, $effectiveDedupeKey, $maskedEmail, $errorMessage);

                if (!$dryRun) {
                    $this->safeRecordDelivery(
                        dedupeKey: $effectiveDedupeKey,
                        recipientScope: $scope,
                        category: $category,
                        eventType: $eventType,
                        recipientUserId: $recipient->userId,
                        recipientEmailMasked: $maskedEmail,
                        subject: 'Notification render failed',
                        status: AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED,
                        errorMessage: $errorMessage,
                        createdAt: $effectiveNow
                    );
                }

                $outcomes[] = [
                    'recipient_scope' => $scope,
                    'recipient_user_id' => $recipient->userId,
                    'email_masked' => $maskedEmail,
                    'status' => AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED,
                    'subject' => null,
                    'reason' => 'render_error',
                    'error' => $errorMessage,
                ];
                continue;
            }

            if ($message === null) {
                $suppressedCount++;
                if ($recordSuppressed && !$dryRun) {
                    $this->safeRecordDelivery(
                        dedupeKey: $effectiveDedupeKey,
                        recipientScope: $scope,
                        category: $category,
                        eventType: $eventType,
                        recipientUserId: $recipient->userId,
                        recipientEmailMasked: $maskedEmail,
                        subject: 'Suppressed (' . $eventType . ')',
                        status: AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
                        errorMessage: null,
                        createdAt: $effectiveNow
                    );
                }

                $outcomes[] = [
                    'recipient_scope' => $scope,
                    'recipient_user_id' => $recipient->userId,
                    'email_masked' => $maskedEmail,
                    'status' => AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
                    'subject' => null,
                    'reason' => 'suppressed_by_builder',
                    'error' => null,
                ];
                continue;
            }

            $ledgerSubject = $message->effectiveLedgerSubject();

            // 4. Dry-run short-circuit (no email sent, no ledger row persisted)
            if ($dryRun) {
                $outcomes[] = [
                    'recipient_scope' => $scope,
                    'recipient_user_id' => $recipient->userId,
                    'email_masked' => $maskedEmail,
                    'status' => 'would_send',
                    'subject' => $ledgerSubject,
                    'reason' => 'dry_run',
                    'error' => null,
                ];
                continue;
            }

            // 5. Individual per-recipient send with strict failure isolation and zero recursive alerts
            $sanitizedHeaders = $this->stripSharedRecipientHeaders($message->headers);
            $sent = false;
            $errorMessage = null;

            try {
                $sent = $this->emailSender->send(
                    $recipient->email,
                    $message->subject,
                    $message->htmlBody,
                    $sanitizedHeaders
                );
                if (!$sent) {
                    $errorMessage = 'Mail transport rejected delivery.';
                }
            } catch (Throwable $e) {
                $sent = false;
                $errorMessage = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
            }

            if ($sent) {
                $sentCount++;
                $this->safeRecordDelivery(
                    dedupeKey: $effectiveDedupeKey,
                    recipientScope: $scope,
                    category: $category,
                    eventType: $eventType,
                    recipientUserId: $recipient->userId,
                    recipientEmailMasked: $maskedEmail,
                    subject: $ledgerSubject,
                    status: AdminNotificationDeliveryRepositoryInterface::STATUS_SENT,
                    errorMessage: null,
                    createdAt: $effectiveNow
                );
                $outcomes[] = [
                    'recipient_scope' => $scope,
                    'recipient_user_id' => $recipient->userId,
                    'email_masked' => $maskedEmail,
                    'status' => AdminNotificationDeliveryRepositoryInterface::STATUS_SENT,
                    'subject' => $ledgerSubject,
                    'reason' => null,
                    'error' => null,
                ];
            } else {
                $failedCount++;
                // Guardrail (ADR 0017): log failure and record in ledger, NEVER trigger recursive admin alerts
                $this->logSafeError($category, $eventType, $effectiveDedupeKey, $maskedEmail, $errorMessage ?? 'Delivery failed.');
                $this->safeRecordDelivery(
                    dedupeKey: $effectiveDedupeKey,
                    recipientScope: $scope,
                    category: $category,
                    eventType: $eventType,
                    recipientUserId: $recipient->userId,
                    recipientEmailMasked: $maskedEmail,
                    subject: $ledgerSubject,
                    status: AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED,
                    errorMessage: $errorMessage,
                    createdAt: $effectiveNow
                );
                $outcomes[] = [
                    'recipient_scope' => $scope,
                    'recipient_user_id' => $recipient->userId,
                    'email_masked' => $maskedEmail,
                    'status' => AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED,
                    'subject' => $ledgerSubject,
                    'reason' => 'transport_failed',
                    'error' => $errorMessage,
                ];
            }
        }

        return new AdminNotificationDispatchResult(
            dedupeKey: $effectiveDedupeKey,
            category: $category,
            eventType: $eventType,
            sentCount: $sentCount,
            failedCount: $failedCount,
            suppressedCount: $suppressedCount,
            skippedDuplicateCount: $skippedDuplicateCount,
            usedFallback: $usedFallback,
            dryRun: $dryRun,
            recipientOutcomes: $outcomes
        );
    }

    /**
     * Strips any accidental Cc/Bcc headers so Admin Notifications are strictly 1-to-1 per recipient.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function stripSharedRecipientHeaders(array $headers): array
    {
        $filtered = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower(trim($name));
            if ($lower === 'cc' || $lower === 'bcc' || $lower === 'to') {
                continue;
            }
            $filtered[$name] = $value;
        }

        return $filtered;
    }

    private function buildForcedDedupeKey(string $baseKey, DateTimeImmutable $now): string
    {
        $suffix = ':force:' . $now->format('YmdHis') . '-' . bin2hex(random_bytes(3));
        $maxBaseLen = self::MAX_DEDUPE_KEY_LEN - strlen($suffix);
        $trimmedBase = strlen($baseKey) > $maxBaseLen ? substr($baseKey, 0, $maxBaseLen) : $baseKey;

        return $trimmedBase . $suffix;
    }

    private function buildCooldownSuppressedDedupeKey(string $baseKey): string
    {
        $suffix = ':suppressed';
        $maxBaseLen = self::MAX_DEDUPE_KEY_LEN - strlen($suffix);
        $trimmedBase = strlen($baseKey) > $maxBaseLen ? substr($baseKey, 0, $maxBaseLen) : $baseKey;

        return $trimmedBase . $suffix;
    }

    private function truncateDedupeKey(string $dedupeKey): string
    {
        return strlen($dedupeKey) > self::MAX_DEDUPE_KEY_LEN
            ? substr($dedupeKey, 0, self::MAX_DEDUPE_KEY_LEN)
            : $dedupeKey;
    }

    private function safeHasDelivery(
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        string $recipientScope,
        string $maskedEmail
    ): bool {
        try {
            return $this->deliveryRepository->hasDelivery($dedupeKey, $recipientScope);
        } catch (Throwable $e) {
            $this->logSafeError(
                $category,
                $eventType,
                $dedupeKey,
                $maskedEmail,
                'Delivery ledger lookup error: ' . $e->getMessage()
            );

            return false;
        }
    }

    private function safeHasRecentDelivery(
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        DateTimeImmutable $since,
        ?string $dedupeKeyPrefix,
        string $recipientScope,
        string $maskedEmail
    ): bool {
        try {
            return $this->deliveryRepository->hasRecentDelivery(
                eventType: $eventType,
                since: $since,
                dedupeKeyPrefix: $dedupeKeyPrefix,
                recipientScope: $recipientScope,
                statuses: [AdminNotificationDeliveryRepositoryInterface::STATUS_SENT]
            );
        } catch (Throwable $e) {
            $this->logSafeError(
                $category,
                $eventType,
                $dedupeKey,
                $maskedEmail,
                'Delivery ledger cooldown lookup error: ' . $e->getMessage()
            );

            return false;
        }
    }

    private function safeRecordDelivery(
        string $dedupeKey,
        string $recipientScope,
        NotificationCategory $category,
        string $eventType,
        ?int $recipientUserId,
        string $recipientEmailMasked,
        string $subject,
        string $status,
        ?string $errorMessage,
        DateTimeImmutable $createdAt
    ): void {
        try {
            $this->deliveryRepository->record(
                dedupeKey: $dedupeKey,
                recipientScope: $recipientScope,
                category: $category,
                eventType: $eventType,
                recipientUserId: $recipientUserId,
                recipientEmailMasked: $recipientEmailMasked,
                subject: $subject,
                status: $status,
                errorMessage: $errorMessage,
                createdAt: $createdAt
            );
        } catch (Throwable $e) {
            // Isolate ledger write errors (e.g., concurrent duplicate race) so remaining recipients are unaffected
            $this->logSafeError(
                $category,
                $eventType,
                $dedupeKey,
                $recipientEmailMasked,
                'Delivery ledger write error: ' . $e->getMessage()
            );
        }
    }

    private function logSafeError(
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        string $maskedEmail,
        string $message
    ): void {
        error_log(sprintf(
            '[AdminNotificationDispatcher] Failed delivery category=%s event=%s dedupe=%s recipient=%s error=%s',
            $category->value,
            $eventType,
            $dedupeKey,
            $maskedEmail,
            preg_replace('/[\r\n]+/', ' ', $message) ?? $message
        ));
    }
}
