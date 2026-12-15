<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationalAlert;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationsEvent;
use OceanViewFlats\Domain\Reservation\MaintenanceBlock;

/**
 * Immutable per-recipient evaluated Daily Operational Digest payload (ADR 0017).
 *
 * All dates are evaluated strictly in America/Bogota (COT), all Operational Alerts
 * are already RBAC-filtered for the target recipient, and quiet-day trigger rules
 * are determined deterministically via shouldSend().
 */
final class OperationalDigestPayload
{
    /**
     * @param list<OperationsEvent> $todayMovements
     * @param list<OperationsEvent> $tomorrowMovements
     * @param list<MaintenanceBlock> $nearTermMaintenanceBlocks Maintenance blocks starting in [todayDate, tomorrowDate]
     * @param list<OperationalAlert> $alerts Active, non-dismissed, RBAC-filtered Operational Alerts
     * @param array<string, AlertSeverity> $escalatedAlerts Map of alertId => prior recorded AlertSeverity for escalated alerts
     * @param list<string> $firstTimeInfoAlertIds Alert IDs of INFO alerts detected for the first time for this recipient
     * @param list<ChannelSyncStatus> $unhealthyChannelFeeds Channel Sync feeds currently degraded or in error
     * @param array<string, list<OperationsEvent>> $outlookMovementsByDate Days +2..+6 movements keyed by YYYY-MM-DD
     * @param list<MaintenanceBlock> $outlookMaintenanceBlocks Maintenance blocks starting in Days +2..+6
     */
    public function __construct(
        public readonly string $digestDate,
        public readonly string $todayDate,
        public readonly string $tomorrowDate,
        public readonly string $recipientName,
        public readonly string $recipientRole,
        public readonly array $todayMovements,
        public readonly array $tomorrowMovements,
        public readonly array $nearTermMaintenanceBlocks,
        public readonly array $alerts,
        public readonly array $escalatedAlerts,
        public readonly array $firstTimeInfoAlertIds,
        public readonly array $unhealthyChannelFeeds,
        public readonly array $outlookMovementsByDate,
        public readonly array $outlookMaintenanceBlocks,
        public readonly int $activeStaysCount,
        public readonly bool $isTestPreview = false
    ) {
    }

    /**
     * True when any Check-in, Check-out, Turnover, or starting Maintenance Block falls in Today + Tomorrow (48h).
     */
    public function hasNearTermActivity(): bool
    {
        return $this->todayMovements !== []
            || $this->tomorrowMovements !== []
            || $this->nearTermMaintenanceBlocks !== [];
    }

    /**
     * True when any visible Operational Alert is WARNING/CRITICAL, or a first-time INFO alert,
     * or any Channel Sync feed is degraded/error.
     */
    public function hasTriggerWorthyAlerts(): bool
    {
        if ($this->unhealthyChannelFeeds !== [] || $this->firstTimeInfoAlertIds !== []) {
            return true;
        }

        foreach ($this->alerts as $alert) {
            if ($alert->severity === AlertSeverity::CRITICAL || $alert->severity === AlertSeverity::WARNING) {
                return true;
            }
        }

        return false;
    }

    /**
     * Quiet-day gate: returns true when this recipient should receive the digest email.
     */
    public function shouldSend(): bool
    {
        return $this->isTestPreview
            || $this->hasNearTermActivity()
            || $this->hasTriggerWorthyAlerts();
    }

    public function getEscalationPreviousSeverity(string $alertId): ?AlertSeverity
    {
        return $this->escalatedAlerts[$alertId] ?? null;
    }

    public function isFirstTimeInfoAlert(string $alertId): bool
    {
        return in_array($alertId, $this->firstTimeInfoAlertIds, true);
    }

    public function nearTermMovementCount(): int
    {
        return count($this->todayMovements) + count($this->tomorrowMovements);
    }

    public function criticalAlertCount(): int
    {
        $count = 0;
        foreach ($this->alerts as $alert) {
            if ($alert->severity === AlertSeverity::CRITICAL) {
                $count++;
            }
        }

        return $count;
    }

    public function hasAnyOutlookItems(): bool
    {
        if ($this->outlookMaintenanceBlocks !== []) {
            return true;
        }

        foreach ($this->outlookMovementsByDate as $events) {
            if ($events !== []) {
                return true;
            }
        }

        return false;
    }
}
