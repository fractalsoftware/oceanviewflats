<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;
use OceanViewFlats\Domain\Reservation\ChannelSyncStatus;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertType;
use OceanViewFlats\Domain\Reservation\Dashboard\MovementType;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationalAlert;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationsEvent;
use OceanViewFlats\Domain\Reservation\MaintenanceBlock;
use OceanViewFlats\Domain\Security\PiiMasker;

/**
 * English-only HTML email renderer for the Daily Operational Digest (ADR 0017).
 *
 * Security & Privacy Invariants (ADR 0012 / ADR 0014 / ADR 0017):
 * - Strictly omits smart-lock Access Credential PINs (doorCode is never read or rendered).
 * - Masks guest phone numbers via PiiMasker::maskPhone().
 * - Links exclusively to authenticated Admin Console routes (https://admin.oceanviewflats.com/...).
 * - Produces strictly PII-free subjects suitable for admin_notification_deliveries storage.
 */
final class OperationalDigestEmailRenderer
{
    public const DEFAULT_ADMIN_BASE_URL = 'https://admin.oceanviewflats.com';

    private readonly string $adminBaseUrl;

    public function __construct(
        string $adminBaseUrl = self::DEFAULT_ADMIN_BASE_URL
    ) {
        $trimmed = rtrim(trim($adminBaseUrl), '/');
        $this->adminBaseUrl = $trimmed !== '' ? $trimmed : self::DEFAULT_ADMIN_BASE_URL;
    }

    public function renderSubject(OperationalDigestPayload $payload): string
    {
        $parts = [];
        $movements = $payload->nearTermMovementCount();
        $maintenance = count($payload->nearTermMaintenanceBlocks);
        $alerts = count($payload->alerts);
        $unhealthyFeeds = count($payload->unhealthyChannelFeeds);

        if ($movements > 0) {
            $parts[] = $movements === 1 ? '1 movement' : "{$movements} movements";
        }
        if ($maintenance > 0) {
            $parts[] = $maintenance === 1 ? '1 maintenance block' : "{$maintenance} maintenance blocks";
        }
        if ($alerts > 0) {
            $criticalCount = $payload->criticalAlertCount();
            if ($criticalCount > 0) {
                $parts[] = $criticalCount === 1
                    ? "{$alerts} alert(s), 1 critical"
                    : "{$alerts} alert(s), {$criticalCount} critical";
            } else {
                $parts[] = $alerts === 1 ? '1 alert' : "{$alerts} alerts";
            }
        }
        if ($unhealthyFeeds > 0) {
            $parts[] = $unhealthyFeeds === 1 ? '1 feed issue' : "{$unhealthyFeeds} feed issues";
        }

        $prefix = $payload->isTestPreview ? '[TEST] ' : '';
        $summarySuffix = $parts !== [] ? ' (' . implode(', ', $parts) . ')' : ($payload->isTestPreview ? ' (Quiet Day Preview)' : '');

        return $this->stripNewlines(sprintf(
            '%s[OceanViewFlats] Daily Operational Digest — %s%s',
            $prefix,
            $payload->digestDate,
            $summarySuffix
        ));
    }

    public function renderLedgerSubject(OperationalDigestPayload $payload): string
    {
        // Subject already contains strictly operational counts and dates (zero guest PII)
        return $this->renderSubject($payload);
    }

    public function renderMessage(OperationalDigestPayload $payload): AdminNotificationMessage
    {
        return new AdminNotificationMessage(
            subject: $this->renderSubject($payload),
            htmlBody: $this->renderHtml($payload),
            headers: [
                'Content-Type' => 'text/html; charset=UTF-8',
            ],
            ledgerSubject: $this->renderLedgerSubject($payload)
        );
    }

    public function renderHtml(OperationalDigestPayload $payload): string
    {
        $formattedDate = $this->formatDisplayDate($payload->digestDate);
        $safeFormattedDate = $this->escape($formattedDate);
        $safeRecipientName = $this->escape($payload->recipientName);
        $safeRecipientRole = $this->escape(ucfirst($payload->recipientRole));
        $dashboardUrl = $this->escape($this->adminUrl('/'));
        $notificationsUrl = $this->escape($this->adminUrl('/notifications'));

        $todayCount = count($payload->todayMovements);
        $tomorrowCount = count($payload->tomorrowMovements);
        $attentionCount = count($payload->alerts) + count($payload->unhealthyChannelFeeds);
        $activeStaysCount = $payload->activeStaysCount;

        $testBannerHtml = '';
        if ($payload->isTestPreview) {
            $quietNote = !$payload->hasNearTermActivity() && !$payload->hasTriggerWorthyAlerts()
                ? ' Today is a quiet day — scheduled delivery would normally be suppressed.'
                : '';
            $testBannerHtml = <<<HTML
      <div class="test-banner">
        <strong>Test Preview</strong> — Dispatched manually from the Admin Console without modifying scheduled digest idempotency or alert state.{$quietNote}
      </div>
HTML;
        }

        $nearTermHtml = $this->renderNearTermSection($payload);
        $alertsHtml = $this->renderAlertsAndChannelHealthSection($payload);
        $outlookHtml = $this->renderOutlookSection($payload);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Daily Operational Digest — {$safeFormattedDate}</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f1f5f9; color: #0f172a; margin: 0; padding: 0; line-height: 1.55; }
    .container { max-width: 680px; margin: 28px auto; background-color: #ffffff; border-radius: 16px; overflow: hidden; border: 1px solid #e2e8f0; }
    .header { background-color: #0f172a; padding: 26px 28px; color: #ffffff; }
    .header-kicker { font-size: 11px; text-transform: uppercase; letter-spacing: 1.2px; color: #38bdf8; font-weight: 700; margin: 0 0 6px 0; }
    .header h1 { margin: 0; font-size: 22px; font-weight: 800; color: #ffffff; }
    .header-date { margin: 6px 0 0 0; font-size: 13px; color: #94a3b8; }
    .content { padding: 24px 28px; }
    .test-banner { background-color: #eff6ff; border: 1px solid #93c5fd; color: #1e3a8a; border-radius: 10px; padding: 12px 16px; font-size: 13px; margin-bottom: 20px; }
    .kpi-grid { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 0 -8px 22px -8px; }
    .kpi-cell { background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 10px; text-align: center; width: 25%; }
    .kpi-value { font-size: 22px; font-weight: 800; color: #0f172a; line-height: 1.2; }
    .kpi-value-alert { color: #be123c; }
    .kpi-label { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #64748b; font-weight: 600; margin-top: 4px; }
    .section { margin-bottom: 24px; }
    .section-header { font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.8px; color: #334155; border-bottom: 2px solid #e2e8f0; padding-bottom: 8px; margin: 0 0 14px 0; }
    .sub-heading { font-size: 13px; font-weight: 700; color: #0f172a; margin: 14px 0 8px 0; }
    .item-card { background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 14px; margin-bottom: 10px; }
    .item-card-critical { background-color: #fff1f2; border-color: #fecdd3; }
    .item-card-warning { background-color: #fffbeb; border-color: #fde68a; }
    .item-card-info { background-color: #eef2ff; border-color: #c7d2fe; }
    .item-card-maintenance { background-color: #f8fafc; border-left: 4px solid #6366f1; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; vertical-align: middle; margin-right: 6px; }
    .badge-checkin { background-color: #dcfce7; color: #166534; }
    .badge-checkout { background-color: #e0f2fe; color: #075985; }
    .badge-turnover { background-color: #fef3c7; color: #92400e; }
    .badge-maintenance { background-color: #e0e7ff; color: #3730a3; }
    .badge-prop { background-color: #e2e8f0; color: #334155; }
    .badge-critical { background-color: #dc2626; color: #ffffff; }
    .badge-warning { background-color: #d97706; color: #ffffff; }
    .badge-info { background-color: #4f46e5; color: #ffffff; }
    .badge-escalated { background-color: #7c2d12; color: #ffedd5; }
    .badge-new { background-color: #0284c7; color: #ffffff; }
    .badge-ok { background-color: #d1fae5; color: #065f46; }
    .badge-pending { background-color: #fee2e2; color: #991b1b; }
    .item-title { font-size: 14px; font-weight: 700; color: #0f172a; margin: 4px 0; }
    .item-meta { font-size: 13px; color: #475569; margin: 4px 0 0 0; }
    .item-actions { margin-top: 8px; }
    .btn-link { display: inline-block; padding: 5px 12px; background-color: #0f172a; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-size: 12px; font-weight: 600; }
    .btn-link-secondary { display: inline-block; padding: 5px 12px; background-color: #ffffff; color: #0f172a !important; border: 1px solid #cbd5e1; text-decoration: none; border-radius: 6px; font-size: 12px; font-weight: 600; margin-left: 6px; }
    .empty-note { background-color: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 10px; padding: 14px 16px; font-size: 13px; color: #64748b; }
    .outlook-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .outlook-table th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #64748b; padding: 8px 10px; border-bottom: 1px solid #e2e8f0; background-color: #f8fafc; }
    .outlook-table td { padding: 8px 10px; border-bottom: 1px solid #f1f5f9; vertical-align: top; color: #334155; }
    .outlook-link { color: #0284c7; text-decoration: none; font-weight: 600; }
    .cta-bar { text-align: center; padding: 16px 0 4px 0; }
    .cta-primary { display: inline-block; padding: 10px 20px; background-color: #0284c7; color: #ffffff !important; text-decoration: none; border-radius: 8px; font-size: 14px; font-weight: 700; }
    .footer { background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 18px 28px; font-size: 12px; color: #64748b; text-align: center; }
    .footer a { color: #0284c7; text-decoration: none; }
  </style>
</head>
<body>
  <div class="container">
    <div class="header">
      <div class="header-kicker">OceanViewFlats Operations</div>
      <h1>Daily Operational Digest</h1>
      <p class="header-date">{$safeFormattedDate} &bull; America/Bogota (COT)</p>
    </div>

    <div class="content">
      {$testBannerHtml}

      <table class="kpi-grid" role="presentation">
        <tr>
          <td class="kpi-cell">
            <div class="kpi-value">{$todayCount}</div>
            <div class="kpi-label">Today</div>
          </td>
          <td class="kpi-cell">
            <div class="kpi-value">{$tomorrowCount}</div>
            <div class="kpi-label">Tomorrow</div>
          </td>
          <td class="kpi-cell">
            <div class="kpi-value {$this->attentionValueClass($attentionCount)}">{$attentionCount}</div>
            <div class="kpi-label">Alerts &amp; Feeds</div>
          </td>
          <td class="kpi-cell">
            <div class="kpi-value">{$activeStaysCount}</div>
            <div class="kpi-label">Active Stays</div>
          </td>
        </tr>
      </table>

      {$nearTermHtml}
      {$alertsHtml}
      {$outlookHtml}

      <div class="cta-bar">
        <a href="{$dashboardUrl}" class="cta-primary">Open Admin Dashboard Hub &rarr;</a>
      </div>
    </div>

    <div class="footer">
      <p style="margin: 0 0 6px 0;">
        Prepared for <strong>{$safeRecipientName}</strong> ({$safeRecipientRole}) &bull;
        <a href="{$notificationsUrl}">Manage Notification Preferences</a>
      </p>
      <p style="margin: 0; color: #94a3b8;">
        Guest contact details are masked and smart-lock PINs are omitted per Colombian Law 1581 (ADR 0012).
      </p>
    </div>
  </div>
</body>
</html>
HTML;
    }

    private function renderNearTermSection(OperationalDigestPayload $payload): string
    {
        $inner = '';

        if (!$payload->hasNearTermActivity()) {
            $inner = '<div class="empty-note">No check-ins, check-outs, turnovers, or starting maintenance blocks scheduled for Today or Tomorrow.</div>';
        } else {
            if ($payload->todayMovements !== []) {
                $todayLabel = $this->escape($this->formatShortDate($payload->todayDate));
                $inner .= "<div class=\"sub-heading\">Today ({$todayLabel})</div>";
                foreach ($payload->todayMovements as $event) {
                    $inner .= $this->renderMovementCard($event);
                }
            }

            if ($payload->tomorrowMovements !== []) {
                $tomorrowLabel = $this->escape($this->formatShortDate($payload->tomorrowDate));
                $inner .= "<div class=\"sub-heading\">Tomorrow ({$tomorrowLabel})</div>";
                foreach ($payload->tomorrowMovements as $event) {
                    $inner .= $this->renderMovementCard($event);
                }
            }

            if ($payload->nearTermMaintenanceBlocks !== []) {
                $inner .= '<div class="sub-heading">Starting Maintenance Blocks (Next 48 Hours)</div>';
                foreach ($payload->nearTermMaintenanceBlocks as $block) {
                    $inner .= $this->renderMaintenanceBlockCard($block);
                }
            }
        }

        return <<<HTML
      <div class="section">
        <h2 class="section-header">Today &amp; Tomorrow (Next 48 Hours)</h2>
        {$inner}
      </div>
HTML;
    }

    private function renderMovementCard(OperationsEvent $event): string
    {
        $badgeClass = match ($event->movementType) {
            MovementType::CHECK_IN => 'badge-checkin',
            MovementType::CHECK_OUT => 'badge-checkout',
            MovementType::TURNOVER => 'badge-turnover',
        };
        $movementLabel = match ($event->movementType) {
            MovementType::CHECK_IN => 'Check-in',
            MovementType::CHECK_OUT => 'Check-out',
            MovementType::TURNOVER => 'Same-Day Turnover',
        };

        $safeProp = $this->escape($event->propertyId);
        $safeGuest = $this->escape($event->guestName);
        $safeSource = $this->escape(strtoupper($event->source));
        $safeUid = $this->escape($event->reservationUid);
        $resUrl = $this->escape($this->adminUrl('/reservations/' . rawurlencode($event->reservationUid)));

        $metaParts = ["Ref: <code>{$safeUid}</code>", "Source: {$safeSource}"];

        // Strictly mask guestPhone via PiiMasker (ADR 0012); NEVER read or render $event->doorCode
        if ($event->guestPhone !== null && trim($event->guestPhone) !== '') {
            $maskedPhone = (string) PiiMasker::maskPhone($event->guestPhone);
            $metaParts[] = 'Phone: <code>' . $this->escape($maskedPhone) . '</code>';
        }

        $registryBadge = '';
        if ($event->movementType === MovementType::CHECK_IN || $event->movementType === MovementType::TURNOVER) {
            $registryBadge = $event->registryCompleted
                ? '<span class="badge badge-ok">Registry Complete</span>'
                : '<span class="badge badge-pending">Registry Pending</span>';
        }

        $turnoverLine = '';
        $secondaryAction = '';
        if ($event->movementType === MovementType::TURNOVER && $event->departingGuestName !== null) {
            $safeDeparting = $this->escape($event->departingGuestName);
            $turnoverLine = "<div class=\"item-meta\">Departing: <strong>{$safeDeparting}</strong> &rarr; Arriving: <strong>{$safeGuest}</strong></div>";
            if ($event->departingReservationUid !== null && $event->departingReservationUid !== '') {
                $depUrl = $this->escape($this->adminUrl('/reservations/' . rawurlencode($event->departingReservationUid)));
                $secondaryAction = "<a href=\"{$depUrl}\" class=\"btn-link-secondary\">Departing Stay</a>";
            }
        }

        $metaHtml = implode(' &bull; ', $metaParts);

        return <<<HTML
        <div class="item-card">
          <div>
            <span class="badge {$badgeClass}">{$movementLabel}</span>
            <span class="badge badge-prop">Property {$safeProp}</span>
            {$registryBadge}
          </div>
          <div class="item-title">{$safeGuest}</div>
          {$turnoverLine}
          <div class="item-meta">{$metaHtml}</div>
          <div class="item-actions">
            <a href="{$resUrl}" class="btn-link">View Reservation &rarr;</a>
            {$secondaryAction}
          </div>
        </div>
HTML;
    }

    private function renderMaintenanceBlockCard(MaintenanceBlock $block): string
    {
        $safeProp = $this->escape($block->propertyId);
        $safeReason = $this->escape($block->reason);
        $safeStart = $this->escape($block->startDate);
        $safeEnd = $this->escape($block->endDate);
        $blockPath = $block->id !== null ? '/calendar-blocks/' . $block->id : '/calendar-blocks';
        $blockUrl = $this->escape($this->adminUrl($blockPath));

        return <<<HTML
        <div class="item-card item-card-maintenance">
          <div>
            <span class="badge badge-maintenance">Maintenance Block</span>
            <span class="badge badge-prop">Property {$safeProp}</span>
          </div>
          <div class="item-title">{$safeReason}</div>
          <div class="item-meta">Blocked nights: <strong>{$safeStart}</strong> to <strong>{$safeEnd}</strong></div>
          <div class="item-actions">
            <a href="{$blockUrl}" class="btn-link">Manage Calendar Blocks &rarr;</a>
          </div>
        </div>
HTML;
    }

    private function renderAlertsAndChannelHealthSection(OperationalDigestPayload $payload): string
    {
        if ($payload->alerts === [] && $payload->unhealthyChannelFeeds === []) {
            return <<<HTML
      <div class="section">
        <h2 class="section-header">Active Operational Alerts &amp; Channel Sync</h2>
        <div class="empty-note">All operational alerts are clear and inbound Channel Sync feeds are healthy.</div>
      </div>
HTML;
        }

        $cards = '';

        foreach ($payload->unhealthyChannelFeeds as $feed) {
            $cards .= $this->renderUnhealthyChannelFeedCard($feed);
        }

        foreach ($payload->alerts as $alert) {
            $cards .= $this->renderAlertCard($alert, $payload);
        }

        return <<<HTML
      <div class="section">
        <h2 class="section-header">Active Operational Alerts &amp; Channel Sync</h2>
        {$cards}
      </div>
HTML;
    }

    private function renderUnhealthyChannelFeedCard(ChannelSyncStatus $feed): string
    {
        $isError = $feed->isError();
        $cardClass = $isError ? 'item-card-critical' : 'item-card-warning';
        $badgeClass = $isError ? 'badge-critical' : 'badge-warning';
        $statusLabel = $isError ? 'CHANNEL SYNC ERROR' : 'CHANNEL SYNC DEGRADED';

        $safeProp = $this->escape($feed->getPropertyId());
        $fallbackError = $isError
            ? 'Inbound Airbnb iCal feed failed with no cached availability retained.'
            : 'Inbound Airbnb iCal feed failed; serving stale cached availability.';
        $safeError = $this->escape(
            AdminAlertEmailLayout::sanitizeDiagnosticMessage(
                $feed->getErrorMessage() ?? $fallbackError,
                fallback: $fallbackError
            )
        );
        $lastSynced = $feed->getLastSyncedAt() !== null ? $this->escape($feed->getLastSyncedAt()) : 'Never';
        $dashboardUrl = $this->escape($this->adminUrl('/'));

        return <<<HTML
        <div class="item-card {$cardClass}">
          <div>
            <span class="badge {$badgeClass}">{$statusLabel}</span>
            <span class="badge badge-prop">Property {$safeProp}</span>
          </div>
          <div class="item-title">Airbnb Channel Sync Unhealthy (Property {$safeProp})</div>
          <div class="item-meta">{$safeError}</div>
          <div class="item-meta">Last healthy sync: <code>{$lastSynced}</code></div>
          <div class="item-actions">
            <a href="{$dashboardUrl}" class="btn-link">Inspect Channel Sync &rarr;</a>
          </div>
        </div>
HTML;
    }

    private function renderAlertCard(OperationalAlert $alert, OperationalDigestPayload $payload): string
    {
        $cardClass = match ($alert->severity) {
            AlertSeverity::CRITICAL => 'item-card-critical',
            AlertSeverity::WARNING => 'item-card-warning',
            AlertSeverity::INFO => 'item-card-info',
        };
        $badgeClass = match ($alert->severity) {
            AlertSeverity::CRITICAL => 'badge-critical',
            AlertSeverity::WARNING => 'badge-warning',
            AlertSeverity::INFO => 'badge-info',
        };
        $severityLabel = strtoupper($alert->severity->value);

        $escalationBadge = '';
        $previousSeverity = $payload->getEscalationPreviousSeverity($alert->id);
        if ($previousSeverity !== null) {
            $prevLabel = strtoupper($previousSeverity->value);
            $escalationBadge = "<span class=\"badge badge-escalated\">Escalated from {$prevLabel}</span>";
        }

        $newBadge = '';
        if ($alert->severity === AlertSeverity::INFO && $payload->isFirstTimeInfoAlert($alert->id)) {
            $newBadge = '<span class="badge badge-new">New</span>';
        }

        $safeProp = $this->escape($alert->propertyId);
        $safeTitle = $this->escape($alert->title);
        $safeDescription = $this->escape($alert->description);
        $safeDueDate = $this->escape($alert->dueDate);

        [$ctaUrl, $ctaLabel] = $this->resolveAlertDeepLink($alert);
        $safeCtaUrl = $this->escape($ctaUrl);
        $safeCtaLabel = $this->escape($ctaLabel);

        return <<<HTML
        <div class="item-card {$cardClass}">
          <div>
            <span class="badge {$badgeClass}">{$severityLabel}</span>
            {$escalationBadge}
            {$newBadge}
            <span class="badge badge-prop">Property {$safeProp}</span>
          </div>
          <div class="item-title">{$safeTitle}</div>
          <div class="item-meta">{$safeDescription}</div>
          <div class="item-meta">Target date: <strong>{$safeDueDate}</strong></div>
          <div class="item-actions">
            <a href="{$safeCtaUrl}" class="btn-link">{$safeCtaLabel} &rarr;</a>
          </div>
        </div>
HTML;
    }

    private function renderOutlookSection(OperationalDigestPayload $payload): string
    {
        if (!$payload->hasAnyOutlookItems()) {
            return <<<HTML
      <div class="section">
        <h2 class="section-header">Days +2 to +6 Outlook</h2>
        <div class="empty-note">No movements or maintenance blocks scheduled for Days +2 through +6.</div>
      </div>
HTML;
        }

        $rows = '';
        foreach ($payload->outlookMovementsByDate as $date => $events) {
            foreach ($events as $event) {
                $safeDate = $this->escape($this->formatShortDate($date));
                $safeProp = $this->escape($event->propertyId);
                $safeGuest = $this->escape($event->guestName);
                $label = match ($event->movementType) {
                    MovementType::CHECK_IN => 'Check-in',
                    MovementType::CHECK_OUT => 'Check-out',
                    MovementType::TURNOVER => 'Turnover',
                };
                $url = $this->escape($this->adminUrl('/reservations/' . rawurlencode($event->reservationUid)));

                $rows .= <<<HTML
            <tr>
              <td><strong>{$safeDate}</strong></td>
              <td>Property {$safeProp}</td>
              <td>{$label}</td>
              <td><a href="{$url}" class="outlook-link">{$safeGuest}</a></td>
            </tr>
HTML;
            }
        }

        foreach ($payload->outlookMaintenanceBlocks as $block) {
            $safeDate = $this->escape($this->formatShortDate($block->startDate));
            $safeProp = $this->escape($block->propertyId);
            $safeReason = $this->escape($block->reason);
            $safeEnd = $this->escape($block->endDate);
            $blockPath = $block->id !== null ? '/calendar-blocks/' . $block->id : '/calendar-blocks';
            $url = $this->escape($this->adminUrl($blockPath));

            $rows .= <<<HTML
            <tr>
              <td><strong>{$safeDate}</strong></td>
              <td>Property {$safeProp}</td>
              <td>Maintenance</td>
              <td><a href="{$url}" class="outlook-link">{$safeReason}</a> (until {$safeEnd})</td>
            </tr>
HTML;
        }

        return <<<HTML
      <div class="section">
        <h2 class="section-header">Days +2 to +6 Outlook</h2>
        <table class="outlook-table">
          <thead>
            <tr>
              <th>Date</th>
              <th>Property</th>
              <th>Event</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            {$rows}
          </tbody>
        </table>
      </div>
HTML;
    }

    /**
     * Resolves an authenticated Admin Console URL and action label for an OperationalAlert.
     * Strictly guarantees every URL points to $this->adminBaseUrl (never unauthenticated public links).
     *
     * @return array{0: string, 1: string}
     */
    private function resolveAlertDeepLink(OperationalAlert $alert): array
    {
        if (
            ($alert->type === AlertType::INCOMPLETE_GUEST_REGISTRY || $alert->type === AlertType::FAILED_CONDOMINIUM_CLEARANCE)
            && $alert->reservationUid !== null
            && $alert->reservationUid !== ''
        ) {
            return [
                $this->adminUrl('/reservations/' . rawurlencode($alert->reservationUid)),
                'Inspect Reservation',
            ];
        }

        if ($alert->type === AlertType::UNONBOARDED_CHANNEL_BLOCK) {
            $startDate = is_string($alert->actionPayload['start_date'] ?? null)
                ? $alert->actionPayload['start_date']
                : (is_string($alert->actionPayload['startDate'] ?? null) ? $alert->actionPayload['startDate'] : '');
            $endDate = is_string($alert->actionPayload['end_date'] ?? null)
                ? $alert->actionPayload['end_date']
                : (is_string($alert->actionPayload['endDate'] ?? null) ? $alert->actionPayload['endDate'] : '');

            if ($startDate !== '' && $endDate !== '') {
                $path = '/reservations/new?property_id=' . rawurlencode($alert->propertyId)
                    . '&check_in=' . rawurlencode($startDate)
                    . '&check_out=' . rawurlencode($endDate)
                    . '&source=airbnb';
                return [$this->adminUrl($path), 'Onboard Airbnb Guest'];
            }

            return [$this->adminUrl('/reservations/new'), 'Onboard Airbnb Guest'];
        }

        if ($alert->type === AlertType::PENDING_PARAFISCAL_SETTLEMENT) {
            $rawTarget = is_string($alert->actionPayload['target_url'] ?? null)
                ? trim($alert->actionPayload['target_url'])
                : '';
            $safePath = ($rawTarget !== '' && str_starts_with($rawTarget, '/') && !str_starts_with($rawTarget, '//'))
                ? $rawTarget
                : ParafiscalPeriod::DEEP_LINK_URL;

            return [$this->adminUrl($safePath), 'Review Parafiscal Settlement'];
        }

        return [$this->adminUrl('/'), 'Open Dashboard Hub'];
    }

    private function adminUrl(string $path): string
    {
        $normalized = str_starts_with($path, '/') ? $path : '/' . $path;

        return $this->adminBaseUrl . $normalized;
    }

    private function attentionValueClass(int $count): string
    {
        return $count > 0 ? 'kpi-value-alert' : '';
    }

    private function formatDisplayDate(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('America/Bogota'));

        return $dt instanceof DateTimeImmutable ? $dt->format('l, F j, Y') : $ymd;
    }

    private function formatShortDate(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('America/Bogota'));

        return $dt instanceof DateTimeImmutable ? $dt->format('D, M j') : $ymd;
    }

    private function escape(string $value): string
    {
        return AdminAlertEmailLayout::escape($value);
    }

    private function stripNewlines(string $value): string
    {
        return AdminAlertEmailLayout::stripNewlines($value);
    }
}
