<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertType;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardHubViewData;
use OceanViewFlats\Domain\Reservation\Dashboard\DashboardQueryServiceInterface;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationalAlert;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationsEvent;
use OceanViewFlats\Domain\Reservation\MaintenanceBlock;
use Throwable;

/**
 * Orchestrates evaluation, per-recipient RBAC filtering, quiet-day suppression,
 * INFO first-detection tracking, severity escalation highlighting, and dispatch
 * for the Daily Operational Digest (ADR 0017).
 *
 * Depends strictly on domain ports (DashboardQueryServiceInterface) with zero coupling
 * to OceanViewFlats\Admin\*.
 */
final class OperationalDigestService
{
    public const EVENT_TYPE = 'operational_digest';
    public const EVENT_TYPE_TEST = 'operational_digest_test';
    public const DEDUPE_KEY_PREFIX = 'operational_digest:';
    public const INFO_SEEN_KEY_PREFIX = 'info_alert_seen:';
    public const ALERT_SEVERITY_KEY_PREFIX = 'alert_severity:';

    private const MAX_NORMALIZED_ALERT_ID_LEN = 140;

    private readonly OperationalDigestEmailRenderer $renderer;

    public function __construct(
        private readonly DashboardQueryServiceInterface $dashboardQueryService,
        private readonly AdminNotificationServiceInterface $notificationService,
        private readonly AdminNotificationRecipientResolverInterface $recipientResolver,
        private readonly AdminNotificationDeliveryRepositoryInterface $deliveryRepository,
        ?OperationalDigestEmailRenderer $renderer = null
    ) {
        $this->renderer = $renderer ?? new OperationalDigestEmailRenderer();
    }

    /**
     * Evaluates and dispatches the scheduled Daily Operational Digest for all eligible recipients.
     *
     * Idempotency key: `operational_digest:YYYY-MM-DD` (America/Bogota), bypassed only when $force = true.
     * Quiet-day suppression and per-recipient RBAC filtering are evaluated individually per recipient.
     */
    public function dispatch(
        bool $force = false,
        bool $dryRun = false,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult {
        $effectiveNow = $this->normalizeNow($now);
        $todayStr = $effectiveNow->format('Y-m-d');
        $dedupeKey = self::DEDUPE_KEY_PREFIX . $todayStr;

        $hub = $this->dashboardQueryService->getDashboardHubData('all', $effectiveNow);

        /** @var array<string, OperationalDigestPayload> $evaluatedPayloads */
        $evaluatedPayloads = [];

        $result = $this->notificationService->dispatchPerRecipient(
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: self::EVENT_TYPE,
            dedupeKey: $dedupeKey,
            messageBuilder: function (AdminNotificationRecipient $recipient) use ($hub, $effectiveNow, &$evaluatedPayloads): ?AdminNotificationMessage {
                $payload = $this->buildPayloadForRecipient(
                    hub: $hub,
                    recipient: $recipient,
                    now: $effectiveNow,
                    isTestPreview: false
                );

                if (!$payload->shouldSend()) {
                    return null;
                }

                $evaluatedPayloads[$recipient->recipientScope()] = $payload;

                return $this->renderer->renderMessage($payload);
            },
            force: $force,
            dryRun: $dryRun,
            recordSuppressed: false,
            now: $effectiveNow
        );

        // Persist INFO first-detection and severity-escalation markers ONLY for recipients
        // whose digest was actually delivered (never on dry-run, failure, or duplicate skip).
        if (!$dryRun) {
            foreach ($result->recipientOutcomes as $outcome) {
                if ($outcome['status'] !== AdminNotificationDeliveryRepositoryInterface::STATUS_SENT) {
                    continue;
                }

                $scope = $outcome['recipient_scope'];
                $payload = $evaluatedPayloads[$scope] ?? null;
                if ($payload === null) {
                    continue;
                }

                $this->recordAlertStateForRecipient(
                    payload: $payload,
                    recipientScope: $scope,
                    recipientUserId: $outcome['recipient_user_id'],
                    maskedEmail: $outcome['email_masked'],
                    now: $effectiveNow
                );
            }
        }

        return $result;
    }

    /**
     * Builds the evaluated OperationalDigestPayload for a single recipient from Dashboard Hub data.
     */
    public function buildPayloadForRecipient(
        DashboardHubViewData $hub,
        AdminNotificationRecipient $recipient,
        ?DateTimeImmutable $now = null,
        bool $isTestPreview = false
    ): OperationalDigestPayload {
        $effectiveNow = $this->normalizeNow($now);
        $today = $effectiveNow->format('Y-m-d');
        $tomorrow = $effectiveNow->modify('+1 day')->format('Y-m-d');
        $outlookStart = $effectiveNow->modify('+2 days')->format('Y-m-d');
        $outlookEnd = $effectiveNow->modify('+6 days')->format('Y-m-d');

        /** @var list<OperationsEvent> $todayMovements */
        $todayMovements = $hub->scheduleByDate[$today] ?? [];
        /** @var list<OperationsEvent> $tomorrowMovements */
        $tomorrowMovements = $hub->scheduleByDate[$tomorrow] ?? [];

        /** @var array<string, list<OperationsEvent>> $outlookMovementsByDate */
        $outlookMovementsByDate = [];
        for ($i = 2; $i <= 6; $i++) {
            $dateKey = $effectiveNow->modify("+{$i} days")->format('Y-m-d');
            $dayEvents = $hub->scheduleByDate[$dateKey] ?? [];
            if ($dayEvents !== []) {
                $outlookMovementsByDate[$dateKey] = $dayEvents;
            }
        }

        /** @var list<MaintenanceBlock> $nearTermMaintenanceBlocks */
        $nearTermMaintenanceBlocks = [];
        /** @var list<MaintenanceBlock> $outlookMaintenanceBlocks */
        $outlookMaintenanceBlocks = [];
        foreach ($hub->upcomingMaintenanceBlocks as $block) {
            if ($block->startDate >= $today && $block->startDate <= $tomorrow) {
                $nearTermMaintenanceBlocks[] = $block;
            } elseif ($block->startDate >= $outlookStart && $block->startDate <= $outlookEnd) {
                $outlookMaintenanceBlocks[] = $block;
            }
        }

        $unhealthyChannelFeeds = $this->extractUnhealthyChannelFeeds($hub);

        // Per-recipient RBAC filtering of Operational Alerts
        $canViewParafiscal = $this->canRecipientViewParafiscalAlerts($recipient);
        /** @var list<OperationalAlert> $visibleAlerts */
        $visibleAlerts = [];
        foreach ($hub->alerts as $alert) {
            if ($alert->type === AlertType::PENDING_PARAFISCAL_SETTLEMENT && !$canViewParafiscal) {
                continue;
            }
            $visibleAlerts[] = $alert;
        }

        $scope = $recipient->recipientScope();
        /** @var list<string> $firstTimeInfoAlertIds */
        $firstTimeInfoAlertIds = [];
        /** @var array<string, AlertSeverity> $escalatedAlerts */
        $escalatedAlerts = [];

        foreach ($visibleAlerts as $alert) {
            if ($alert->severity === AlertSeverity::INFO) {
                $infoSeenKey = $this->infoSeenDedupeKey($alert->id);
                if (!$this->deliveryRepository->hasDelivery($infoSeenKey, $scope)) {
                    $firstTimeInfoAlertIds[] = $alert->id;
                }
            }

            $previousSeverity = $this->findLastRecordedAlertSeverity($alert->id, $scope);
            if ($previousSeverity !== null && $this->severityRank($alert->severity) > $this->severityRank($previousSeverity)) {
                $escalatedAlerts[$alert->id] = $previousSeverity;
            }
        }

        return new OperationalDigestPayload(
            digestDate: $today,
            todayDate: $today,
            tomorrowDate: $tomorrow,
            recipientName: $recipient->name,
            recipientRole: $recipient->role,
            todayMovements: $todayMovements,
            tomorrowMovements: $tomorrowMovements,
            nearTermMaintenanceBlocks: $nearTermMaintenanceBlocks,
            alerts: $visibleAlerts,
            escalatedAlerts: $escalatedAlerts,
            firstTimeInfoAlertIds: $firstTimeInfoAlertIds,
            unhealthyChannelFeeds: $unhealthyChannelFeeds,
            outlookMovementsByDate: $outlookMovementsByDate,
            outlookMaintenanceBlocks: $outlookMaintenanceBlocks,
            activeStaysCount: $hub->activeStaysCount,
            isTestPreview: $isTestPreview
        );
    }

    /**
     * Builds the rendered AdminNotificationMessage for a single recipient (or null when quiet-day suppressed).
     * Pass $isTestPreview = true to always render a preview message even on quiet days.
     */
    public function buildMessageForRecipient(
        AdminNotificationRecipient $recipient,
        ?DateTimeImmutable $now = null,
        bool $isTestPreview = false
    ): ?AdminNotificationMessage {
        $effectiveNow = $this->normalizeNow($now);
        $hub = $this->dashboardQueryService->getDashboardHubData('all', $effectiveNow);
        $payload = $this->buildPayloadForRecipient(
            hub: $hub,
            recipient: $recipient,
            now: $effectiveNow,
            isTestPreview: $isTestPreview
        );

        if (!$payload->shouldSend()) {
            return null;
        }

        return $this->renderer->renderMessage($payload);
    }

    /**
     * Dispatches a manual test / preview Operational Digest directly to a single recipient
     * (used by Admin Console POST /notifications/test) without colliding with the scheduled
     * `operational_digest:YYYY-MM-DD` idempotency key or mutating INFO/escalation tracking state.
     */
    public function sendTestToRecipient(
        AdminNotificationRecipient $recipient,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult {
        $effectiveNow = $this->normalizeNow($now);
        $hub = $this->dashboardQueryService->getDashboardHubData('all', $effectiveNow);
        $payload = $this->buildPayloadForRecipient(
            hub: $hub,
            recipient: $recipient,
            now: $effectiveNow,
            isTestPreview: true
        );
        $message = $this->renderer->renderMessage($payload);

        $testDedupeKey = sprintf(
            'test_operational_digest:%s-%s',
            $effectiveNow->format('YmdHis'),
            bin2hex(random_bytes(3))
        );

        return $this->notificationService->dispatchToRecipient(
            recipient: $recipient,
            category: NotificationCategory::OPERATIONAL_DIGEST,
            eventType: self::EVENT_TYPE_TEST,
            dedupeKey: $testDedupeKey,
            subject: $message->subject,
            htmlBody: $message->htmlBody,
            headers: $message->headers,
            ledgerSubject: $message->effectiveLedgerSubject(),
            force: false,
            dryRun: false,
            now: $effectiveNow
        );
    }

    private function canRecipientViewParafiscalAlerts(AdminNotificationRecipient $recipient): bool
    {
        if (!$recipient->isPrivileged()) {
            return false;
        }

        return $this->recipientResolver->isCategoryEnabledForRecipient(
            $recipient,
            NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS
        );
    }

    /**
     * @return list<ChannelSyncStatus>
     */
    private function extractUnhealthyChannelFeeds(DashboardHubViewData $hub): array
    {
        $rawStatuses = $hub->channelSyncData['statuses'] ?? [];
        if (!is_array($rawStatuses)) {
            return [];
        }

        /** @var list<ChannelSyncStatus> $unhealthy */
        $unhealthy = [];
        foreach ($rawStatuses as $entry) {
            if ($entry instanceof ChannelSyncStatus) {
                $status = $entry;
            } elseif (is_array($entry)) {
                try {
                    $status = ChannelSyncStatus::fromArray($entry);
                } catch (Throwable) {
                    continue;
                }
            } else {
                continue;
            }

            if (!$status->isHealthy()) {
                $unhealthy[] = $status;
            }
        }

        usort($unhealthy, static function (ChannelSyncStatus $a, ChannelSyncStatus $b): int {
            $rankA = $a->isError() ? 0 : 1;
            $rankB = $b->isError() ? 0 : 1;
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }

            return strcmp($a->getPropertyId(), $b->getPropertyId());
        });

        return $unhealthy;
    }

    private function recordAlertStateForRecipient(
        OperationalDigestPayload $payload,
        string $recipientScope,
        ?int $recipientUserId,
        string $maskedEmail,
        DateTimeImmutable $now
    ): void {
        foreach ($payload->alerts as $alert) {
            if ($alert->severity === AlertSeverity::INFO) {
                $infoSeenKey = $this->infoSeenDedupeKey($alert->id);
                if (!$this->deliveryRepository->hasDelivery($infoSeenKey, $recipientScope)) {
                    $this->safeRecordAlertStateMarker(
                        dedupeKey: $infoSeenKey,
                        recipientScope: $recipientScope,
                        recipientUserId: $recipientUserId,
                        maskedEmail: $maskedEmail,
                        subject: 'INFO alert seen: ' . $alert->id,
                        now: $now
                    );
                }
            }

            $severityKey = $this->alertSeverityDedupeKey($alert->id, $alert->severity);
            if (!$this->deliveryRepository->hasDelivery($severityKey, $recipientScope)) {
                $this->safeRecordAlertStateMarker(
                    dedupeKey: $severityKey,
                    recipientScope: $recipientScope,
                    recipientUserId: $recipientUserId,
                    maskedEmail: $maskedEmail,
                    subject: sprintf('Alert severity state: %s (%s)', $alert->id, strtoupper($alert->severity->value)),
                    now: $now
                );
            }
        }
    }

    private function safeRecordAlertStateMarker(
        string $dedupeKey,
        string $recipientScope,
        ?int $recipientUserId,
        string $maskedEmail,
        string $subject,
        DateTimeImmutable $now
    ): void {
        try {
            $this->deliveryRepository->record(
                dedupeKey: $dedupeKey,
                recipientScope: $recipientScope,
                category: NotificationCategory::OPERATIONAL_DIGEST,
                eventType: AdminNotificationDeliveryRepositoryInterface::EVENT_TYPE_ALERT_STATE,
                recipientUserId: $recipientUserId,
                recipientEmailMasked: $maskedEmail,
                subject: $subject,
                status: AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
                errorMessage: null,
                createdAt: $now
            );
        } catch (Throwable $e) {
            error_log(sprintf(
                '[OperationalDigestService] Alert state marker write failed key=%s scope=%s error=%s',
                $dedupeKey,
                $recipientScope,
                preg_replace('/[\r\n]+/', ' ', $e->getMessage()) ?? $e->getMessage()
            ));
        }
    }

    private function findLastRecordedAlertSeverity(string $alertId, string $recipientScope): ?AlertSeverity
    {
        $prefix = $this->alertSeverityPrefix($alertId);
        $latest = $this->deliveryRepository->findLatestByDedupeKeyPrefix($prefix, $recipientScope);
        if ($latest === null || !str_starts_with($latest->dedupeKey, $prefix)) {
            return null;
        }

        $severityValue = substr($latest->dedupeKey, strlen($prefix));

        return AlertSeverity::tryFrom($severityValue);
    }

    private function infoSeenDedupeKey(string $alertId): string
    {
        return self::INFO_SEEN_KEY_PREFIX . $this->normalizeAlertId($alertId);
    }

    private function alertSeverityPrefix(string $alertId): string
    {
        return self::ALERT_SEVERITY_KEY_PREFIX . $this->normalizeAlertId($alertId) . ':';
    }

    private function alertSeverityDedupeKey(string $alertId, AlertSeverity $severity): string
    {
        return $this->alertSeverityPrefix($alertId) . $severity->value;
    }

    private function normalizeAlertId(string $alertId): string
    {
        $trimmed = trim($alertId);
        if (strlen($trimmed) <= self::MAX_NORMALIZED_ALERT_ID_LEN) {
            return $trimmed;
        }

        return substr($trimmed, 0, self::MAX_NORMALIZED_ALERT_ID_LEN - 17) . '_' . substr(hash('sha256', $trimmed), 0, 16);
    }

    private function severityRank(AlertSeverity $severity): int
    {
        return match ($severity) {
            AlertSeverity::INFO => 1,
            AlertSeverity::WARNING => 2,
            AlertSeverity::CRITICAL => 3,
        };
    }

    private function normalizeNow(?DateTimeImmutable $now): DateTimeImmutable
    {
        $tz = new DateTimeZone('America/Bogota');

        return ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
    }
}
