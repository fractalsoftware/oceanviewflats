<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\InboundChannelSyncService;

/**
 * English-only, strictly PII-free HTML email renderer for immediate Channel Sync
 * outage alerts (error, 2-failure degraded) and recovery notices (ADR 0017).
 *
 * Sanitizes feed URLs and diagnostic messages so secret query parameters or tokens
 * are never leaked, and deep-links exclusively to the authenticated Admin Console Dashboard Hub.
 */
final class ChannelSyncAlertEmailRenderer
{
    public const DEFAULT_ADMIN_DASHBOARD_URL = 'https://admin.oceanviewflats.com/';

    private const FOOTER_HTML = 'OceanViewFlats Admin Notifications &middot; Operational Alert (No guest personal data included)';

    private readonly string $adminDashboardUrl;

    public function __construct(string $adminDashboardUrl = self::DEFAULT_ADMIN_DASHBOARD_URL)
    {
        $trimmed = trim($adminDashboardUrl);
        $this->adminDashboardUrl = $trimmed !== ''
            ? rtrim($trimmed, '/') . '/'
            : self::DEFAULT_ADMIN_DASHBOARD_URL;
    }

    public function renderErrorSubject(ChannelSyncStatus $status): string
    {
        return sprintf(
            '[Ocean View Flats] Channel Sync Error - Property %s (No Cached Availability)',
            AdminAlertEmailLayout::sanitizeHeaderFragment($status->getPropertyId())
        );
    }

    public function renderDegradedSubject(ChannelSyncStatus $status): string
    {
        $failures = max(1, $status->getConsecutiveFailures());

        return sprintf(
            '[Ocean View Flats] Channel Sync Degraded - Property %s (%d Consecutive Failures)',
            AdminAlertEmailLayout::sanitizeHeaderFragment($status->getPropertyId()),
            $failures
        );
    }

    public function renderRecoveredSubject(ChannelSyncStatus $status): string
    {
        return sprintf(
            '[Ocean View Flats] Channel Sync Recovered to Healthy - Property %s',
            AdminAlertEmailLayout::sanitizeHeaderFragment($status->getPropertyId())
        );
    }

    public function renderErrorHtml(ChannelSyncStatus $status, DateTimeImmutable $occurredAt): string
    {
        $propertyId = AdminAlertEmailLayout::escape($status->getPropertyId());
        $failures = max(1, $status->getConsecutiveFailures());
        $httpCode = $status->getHttpCode() !== null ? (string) $status->getHttpCode() : 'N/A';
        $errorSummary = AdminAlertEmailLayout::escape(
            AdminAlertEmailLayout::sanitizeDiagnosticMessage(
                $status->getErrorMessage() ?? 'Upstream calendar fetch failed',
                fallback: 'Upstream calendar fetch failed'
            )
        );
        $sanitizedFeed = AdminAlertEmailLayout::escape($this->sanitizeFeedMetadata($status->getFeedUrl()));
        $initiatedBy = AdminAlertEmailLayout::escape($status->getInitiatedBy() ?? 'system');
        $timestampCot = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $dashboardUrl = AdminAlertEmailLayout::escape($this->adminDashboardUrl);

        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Property' => "Property {$propertyId}",
            'Sync Status' => 'ERROR — No cached availability on disk',
            'Consecutive Failures' => (string) $failures,
            'HTTP Status' => $httpCode,
            'Diagnostic' => $errorSummary,
            'Feed Endpoint' => $sanitizedFeed,
            'Initiated By' => $initiatedBy,
            'Detected At (COT)' => $timestampCot,
        ]);

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#b91c1c',
            badgeLabel: 'CRITICAL OPERATIONAL ALERT',
            titleHtml: "Channel Sync Error — Property {$propertyId}",
            leadHtml: 'External OTA calendar synchronization failed and no cached availability file exists on disk. Immediate review is recommended to prevent calendar drift or double-bookings.',
            detailRowsHtml: $rows,
            noticeBg: '#fef2f2',
            noticeBorder: '#fecaca',
            noticeColor: '#991b1b',
            noticeText: 'Repeat alerts for this feed are throttled to once every 6 hours while the outage continues. You will receive a single "Recovered to Healthy" email automatically once synchronization succeeds.',
            ctaUrl: $dashboardUrl,
            ctaBg: '#b91c1c',
            ctaLabel: 'Open Admin Console Dashboard Hub',
            footerHtml: self::FOOTER_HTML
        );
    }

    public function renderDegradedHtml(ChannelSyncStatus $status, DateTimeImmutable $occurredAt): string
    {
        $propertyId = AdminAlertEmailLayout::escape($status->getPropertyId());
        $failures = max(1, $status->getConsecutiveFailures());
        $retainedNights = $status->getBlockedNightsCount();
        $httpCode = $status->getHttpCode() !== null ? (string) $status->getHttpCode() : 'N/A';
        $errorSummary = AdminAlertEmailLayout::escape(
            AdminAlertEmailLayout::sanitizeDiagnosticMessage(
                $status->getErrorMessage() ?? 'Upstream calendar fetch failed',
                fallback: 'Upstream calendar fetch failed'
            )
        );
        $sanitizedFeed = AdminAlertEmailLayout::escape($this->sanitizeFeedMetadata($status->getFeedUrl()));
        $lastSynced = AdminAlertEmailLayout::escape(
            AdminAlertEmailLayout::formatOptionalBogotaTimestamp($status->getLastSyncedAt(), 'Never')
        );
        $initiatedBy = AdminAlertEmailLayout::escape($status->getInitiatedBy() ?? 'system');
        $timestampCot = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $dashboardUrl = AdminAlertEmailLayout::escape($this->adminDashboardUrl);

        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Property' => "Property {$propertyId}",
            'Sync Status' => "DEGRADED — Retained {$retainedNights} cached blocked night(s)",
            'Consecutive Failures' => (string) $failures,
            'Last Successful Sync' => $lastSynced,
            'HTTP Status' => $httpCode,
            'Diagnostic' => $errorSummary,
            'Feed Endpoint' => $sanitizedFeed,
            'Initiated By' => $initiatedBy,
            'Detected At (COT)' => $timestampCot,
        ]);

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#b45309',
            badgeLabel: 'OPERATIONAL WARNING',
            titleHtml: "Channel Sync Degraded — Property {$propertyId}",
            leadHtml: "External OTA calendar synchronization has failed {$failures} consecutive times. Existing cached blocks remain protected on disk, but new External Reservations will not appear until synchronization recovers.",
            detailRowsHtml: $rows,
            noticeBg: '#fffbeb',
            noticeBorder: '#fde68a',
            noticeColor: '#92400e',
            noticeText: 'Repeat alerts for this feed are throttled to once every 6 hours while the outage continues. You will receive a single "Recovered to Healthy" email automatically once synchronization succeeds.',
            ctaUrl: $dashboardUrl,
            ctaBg: '#b45309',
            ctaLabel: 'Open Admin Console Dashboard Hub',
            footerHtml: self::FOOTER_HTML
        );
    }

    public function renderRecoveredHtml(
        ChannelSyncStatus $status,
        string $previousAlertState,
        DateTimeImmutable $occurredAt
    ): string {
        $propertyId = AdminAlertEmailLayout::escape($status->getPropertyId());
        $blockedNights = $status->getBlockedNightsCount();
        $previousLabel = match ($previousAlertState) {
            ChannelSyncStatus::ALERT_STATE_ERROR => 'Error (No Cached Availability)',
            ChannelSyncStatus::ALERT_STATE_DEGRADED => 'Degraded (Retained Cache)',
            default => 'Unhealthy',
        };
        $sanitizedFeed = AdminAlertEmailLayout::escape($this->sanitizeFeedMetadata($status->getFeedUrl()));
        $initiatedBy = AdminAlertEmailLayout::escape($status->getInitiatedBy() ?? 'system');
        $timestampCot = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $dashboardUrl = AdminAlertEmailLayout::escape($this->adminDashboardUrl);

        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Property' => "Property {$propertyId}",
            'Current Status' => 'Recovered to Healthy',
            'Previous Alert State' => $previousLabel,
            'Synchronized Blocked Nights' => (string) $blockedNights,
            'Feed Endpoint' => $sanitizedFeed,
            'Initiated By' => $initiatedBy,
            'Recovered At (COT)' => $timestampCot,
        ]);

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#047857',
            badgeLabel: 'RECOVERY CONFIRMATION',
            titleHtml: "Channel Sync Recovered to Healthy — Property {$propertyId}",
            leadHtml: "External OTA calendar synchronization for Property {$propertyId} has recovered to healthy status and refreshed availability on disk.",
            detailRowsHtml: $rows,
            noticeBg: '#ecfdf5',
            noticeBorder: '#a7f3d0',
            noticeColor: '#065f46',
            noticeText: 'No further action is required. Automated 15-minute calendar synchronization is operating normally.',
            ctaUrl: $dashboardUrl,
            ctaBg: '#047857',
            ctaLabel: 'Open Admin Console Dashboard Hub',
            footerHtml: self::FOOTER_HTML
        );
    }

    private function sanitizeFeedMetadata(?string $feedUrl): string
    {
        if ($feedUrl === null || trim($feedUrl) === '') {
            return 'Configured OTA iCal feed (redacted)';
        }

        $sanitized = InboundChannelSyncService::sanitizeFeedUrlForStorage($feedUrl);

        return $sanitized !== '' ? $sanitized : 'Configured OTA iCal feed (redacted)';
    }
}
