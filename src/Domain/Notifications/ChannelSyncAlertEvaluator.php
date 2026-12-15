<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use Throwable;

/**
 * Evaluates Channel Sync health transitions per Property and dispatches throttled
 * Immediate Operational Alerts (error, 2-failure degraded, 6-hour cooldown) and
 * single "Recovered to Healthy" notices via AdminNotificationServiceInterface (ADR 0017).
 */
final class ChannelSyncAlertEvaluator
{
    public const EVENT_ERROR = 'channel_sync_error';
    public const EVENT_DEGRADED = 'channel_sync_degraded';
    public const EVENT_RECOVERED = 'channel_sync_recovered';

    public const DEGRADED_FAILURE_THRESHOLD = 2;
    public const CONTINUOUS_FAILURE_COOLDOWN_SECONDS = 21600; // 6 hours

    private readonly ChannelSyncAlertEmailRenderer $emailRenderer;

    public function __construct(
        private readonly AdminNotificationServiceInterface $notificationService,
        ?ChannelSyncAlertEmailRenderer $emailRenderer = null,
        private readonly int $degradedFailureThreshold = self::DEGRADED_FAILURE_THRESHOLD,
        private readonly int $cooldownSeconds = self::CONTINUOUS_FAILURE_COOLDOWN_SECONDS,
    ) {
        $this->emailRenderer = $emailRenderer ?? new ChannelSyncAlertEmailRenderer();
    }

    /**
     * Evaluates the transition from $previousAlertState to $currentStatus at $now,
     * dispatches any eligible Admin Notification under IMMEDIATE_OPERATIONAL_ALERTS,
     * and returns the updated alert_state to persist atomically in channel_sync_status.json.
     */
    public function evaluateAndNotify(
        ChannelSyncStatus $currentStatus,
        string $previousAlertState,
        DateTimeImmutable $now
    ): string {
        $effectiveNow = $now->setTimezone(new DateTimeZone('America/Bogota'));
        $utcStamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $propertyId = $currentStatus->getPropertyId();

        if ($currentStatus->isHealthy()) {
            if ($previousAlertState === ChannelSyncStatus::ALERT_STATE_HEALTHY) {
                return ChannelSyncStatus::ALERT_STATE_HEALTHY;
            }

            $this->safeDispatch(
                eventType: self::EVENT_RECOVERED,
                dedupeKey: sprintf('%s:%s:%s', self::EVENT_RECOVERED, $propertyId, $utcStamp),
                subject: $this->emailRenderer->renderRecoveredSubject($currentStatus),
                htmlBody: $this->emailRenderer->renderRecoveredHtml($currentStatus, $previousAlertState, $effectiveNow),
                ledgerSubject: sprintf('Channel Sync Recovered to Healthy - Property %s', $propertyId),
                cooldownSeconds: null,
                cooldownDedupePrefix: null,
                now: $effectiveNow
            );

            return ChannelSyncStatus::ALERT_STATE_HEALTHY;
        }

        if ($currentStatus->isError()) {
            $isContinuingError = ($previousAlertState === ChannelSyncStatus::ALERT_STATE_ERROR);
            $result = $this->safeDispatch(
                eventType: self::EVENT_ERROR,
                dedupeKey: sprintf('%s:%s:%s', self::EVENT_ERROR, $propertyId, $utcStamp),
                subject: $this->emailRenderer->renderErrorSubject($currentStatus),
                htmlBody: $this->emailRenderer->renderErrorHtml($currentStatus, $effectiveNow),
                ledgerSubject: sprintf('Channel Sync Error - Property %s', $propertyId),
                cooldownSeconds: $isContinuingError ? $this->cooldownSeconds : null,
                cooldownDedupePrefix: $isContinuingError
                    ? sprintf('%s:%s:', self::EVENT_ERROR, $propertyId)
                    : null,
                now: $effectiveNow
            );

            if ($isContinuingError) {
                return ChannelSyncStatus::ALERT_STATE_ERROR;
            }

            if ($result !== null && ($result->sentCount > 0 || $result->suppressedCount > 0 || $result->skippedDuplicateCount > 0)) {
                return ChannelSyncStatus::ALERT_STATE_ERROR;
            }

            return $previousAlertState;
        }

        // Degraded state: suppress single transient blip; alert once consecutive_failures >= threshold
        if ($currentStatus->getConsecutiveFailures() < $this->degradedFailureThreshold) {
            return $previousAlertState;
        }

        $isContinuingDegraded = ($previousAlertState === ChannelSyncStatus::ALERT_STATE_DEGRADED);
        $result = $this->safeDispatch(
            eventType: self::EVENT_DEGRADED,
            dedupeKey: sprintf('%s:%s:%s', self::EVENT_DEGRADED, $propertyId, $utcStamp),
            subject: $this->emailRenderer->renderDegradedSubject($currentStatus),
            htmlBody: $this->emailRenderer->renderDegradedHtml($currentStatus, $effectiveNow),
            ledgerSubject: sprintf('Channel Sync Degraded - Property %s', $propertyId),
            cooldownSeconds: $isContinuingDegraded ? $this->cooldownSeconds : null,
            cooldownDedupePrefix: $isContinuingDegraded
                ? sprintf('%s:%s:', self::EVENT_DEGRADED, $propertyId)
                : null,
            now: $effectiveNow
        );

        if ($isContinuingDegraded) {
            return ChannelSyncStatus::ALERT_STATE_DEGRADED;
        }

        if ($result !== null && ($result->sentCount > 0 || $result->suppressedCount > 0 || $result->skippedDuplicateCount > 0)) {
            return ChannelSyncStatus::ALERT_STATE_DEGRADED;
        }

        return $previousAlertState;
    }

    private function safeDispatch(
        string $eventType,
        string $dedupeKey,
        string $subject,
        string $htmlBody,
        string $ledgerSubject,
        ?int $cooldownSeconds,
        ?string $cooldownDedupePrefix,
        DateTimeImmutable $now
    ): ?AdminNotificationDispatchResult {
        try {
            return $this->notificationService->dispatch(
                category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
                eventType: $eventType,
                dedupeKey: $dedupeKey,
                subject: $subject,
                htmlBody: $htmlBody,
                ledgerSubject: $ledgerSubject,
                cooldownSeconds: $cooldownSeconds,
                cooldownDedupePrefix: $cooldownDedupePrefix,
                now: $now
            );
        } catch (Throwable $e) {
            error_log(sprintf(
                '[ChannelSyncAlertEvaluator] Alert dispatch failed event=%s dedupe=%s error=%s',
                $eventType,
                $dedupeKey,
                preg_replace('/[\r\n]+/', ' ', $e->getMessage()) ?? $e->getMessage()
            ));

            return null;
        }
    }
}
