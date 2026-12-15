<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Finance\BookingSourceGroup;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\FinancialMetricComparison;
use OceanViewFlats\Domain\Finance\FinancialReportSlice;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;

/**
 * English-only self-contained HTML email renderer for the Monthly Financial Digest (ADR 0017).
 *
 * Security & Compliance Invariants (ADR 0012 / ADR 0013 / ADR 0014 / ADR 0017):
 * - Zero CSV or file attachments (Content-Type: text/html; charset=UTF-8 only).
 * - Zero guest PII (aggregated financial metrics, reservation UIDs only for unpriced Airbnb follow-up).
 * - Links exclusively to authenticated Admin Console routes (https://admin.oceanviewflats.com/financial-report?period=YYYY-MM).
 * - Produces strictly PII-free subjects suitable for admin_notification_deliveries storage.
 */
final class MonthlyFinancialDigestEmailRenderer
{
    public const DEFAULT_ADMIN_BASE_URL = 'https://admin.oceanviewflats.com';

    private readonly string $adminBaseUrl;

    public function __construct(
        string $adminBaseUrl = self::DEFAULT_ADMIN_BASE_URL
    ) {
        $trimmed = rtrim(trim($adminBaseUrl), '/');
        $this->adminBaseUrl = $trimmed !== '' ? $trimmed : self::DEFAULT_ADMIN_BASE_URL;
    }

    public function renderSubject(MonthlyFinancialDigestPayload $payload): string
    {
        $prefix = $payload->isTestPreview ? '[TEST] ' : '';
        $fullMonth = $this->formatFullMonthLabel($payload->periodStart, $payload->periodLabel);

        $cues = [];
        $overdueCount = $payload->overdueParafiscalCount();
        $unsettledCount = count($payload->unsettledClosedParafiscalPeriods());
        $varianceCount = count($payload->recalculationVariancePeriods());
        $unpricedCount = $payload->totalUnpricedAirbnbCount();

        if ($overdueCount > 0) {
            $cues[] = $overdueCount === 1 ? '1 Parafiscal Overdue' : "{$overdueCount} Parafiscal Overdue";
        } elseif ($unsettledCount > 0) {
            $cues[] = $unsettledCount === 1 ? '1 Parafiscal Pending' : "{$unsettledCount} Parafiscal Pending";
        }

        if ($varianceCount > 0) {
            $cues[] = $varianceCount === 1 ? '1 Parafiscal Variance' : "{$varianceCount} Parafiscal Variances";
        }

        if ($unpricedCount > 0) {
            $cues[] = $unpricedCount === 1
                ? '1 Unpriced External Reservation (Airbnb)'
                : "{$unpricedCount} Unpriced External Reservations (Airbnb)";
        }

        $cues[] = 'NOI ' . $this->formatCop($payload->portfolioSlice->noi);

        return $this->stripNewlines(sprintf(
            '%s[OceanViewFlats] Monthly Financial Digest — %s (%s: %s)',
            $prefix,
            $fullMonth,
            $payload->periodKey,
            implode(', ', $cues)
        ));
    }

    public function renderLedgerSubject(MonthlyFinancialDigestPayload $payload): string
    {
        // Strictly PII-free financial summary subject
        return $this->renderSubject($payload);
    }

    public function renderMessage(MonthlyFinancialDigestPayload $payload): AdminNotificationMessage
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

    public function renderHtml(MonthlyFinancialDigestPayload $payload): string
    {
        $fullMonth = $this->formatFullMonthLabel($payload->periodStart, $payload->periodLabel);
        $safeFullMonth = $this->escape($fullMonth);
        $safePeriodKey = $this->escape($payload->periodKey);
        $safePeriodRange = $this->escape(sprintf('%s to %s (exclusive)', $payload->periodStart, $payload->periodEnd));
        $safeComparisonNote = $this->escape(sprintf(
            'Month-over-Month deltas compared against %s to %s (%s).',
            $payload->comparisonStart,
            $payload->comparisonEnd,
            $payload->comparisonLabel
        ));
        $safeRecipientName = $this->escape($payload->recipientName);
        $safeRecipientRole = $this->escape(ucfirst($payload->recipientRole));

        $reportUrl = $this->escape($this->financialReportUrl($payload->periodKey));
        $notificationsUrl = $this->escape($this->adminUrl('/notifications'));

        $testBannerHtml = '';
        if ($payload->isTestPreview) {
            $testBannerHtml = <<<HTML
      <div class="test-banner">
        <strong>Test Preview</strong> — Dispatched manually from the Admin Console without modifying the scheduled <code>monthly_financial:{$safePeriodKey}</code> idempotency key.
      </div>
HTML;
        }

        $portfolioKpiHtml = $this->renderPortfolioKpiSection($payload, $safeComparisonNote);
        $unpricedHtml = $this->renderUnpricedAirbnbWarningSection($payload);
        $propertyMatrixHtml = $this->renderPerPropertyMatrixSection($payload);
        $sourceBreakdownHtml = $this->renderBookingSourceSection($payload);
        $expenseBreakdownHtml = $this->renderExpenseCategorySection($payload);
        $parafiscalHtml = $this->renderParafiscalSection($payload);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Monthly Financial Digest — {$safeFullMonth} ({$safePeriodKey})</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f1f5f9; color: #0f172a; margin: 0; padding: 0; line-height: 1.55; }
    .container { max-width: 720px; margin: 28px auto; background-color: #ffffff; border-radius: 16px; overflow: hidden; border: 1px solid #e2e8f0; }
    .header { background-color: #0f172a; padding: 26px 28px; color: #ffffff; }
    .header-kicker { font-size: 11px; text-transform: uppercase; letter-spacing: 1.2px; color: #38bdf8; font-weight: 700; margin: 0 0 6px 0; }
    .header h1 { margin: 0; font-size: 22px; font-weight: 800; color: #ffffff; }
    .header-meta { margin: 6px 0 0 0; font-size: 13px; color: #94a3b8; }
    .content { padding: 24px 28px; }
    .test-banner { background-color: #eff6ff; border: 1px solid #93c5fd; color: #1e3a8a; border-radius: 10px; padding: 12px 16px; font-size: 13px; margin-bottom: 20px; }
    .section { margin-bottom: 26px; }
    .section-header { font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.8px; color: #334155; border-bottom: 2px solid #e2e8f0; padding-bottom: 8px; margin: 0 0 14px 0; }
    .sub-heading { font-size: 13px; font-weight: 700; color: #0f172a; margin: 14px 0 8px 0; }
    .kpi-grid { width: 100%; border-collapse: separate; border-spacing: 8px 8px; margin: 0 -8px 8px -8px; }
    .kpi-cell { background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 13px 12px; width: 33.33%; vertical-align: top; }
    .kpi-label { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #64748b; font-weight: 700; }
    .kpi-value { font-size: 18px; font-weight: 800; color: #0f172a; margin-top: 5px; line-height: 1.25; }
    .kpi-value-negative { color: #be123c; }
    .kpi-sub { font-size: 12px; color: #475569; margin-top: 4px; }
    .delta-pill { display: inline-block; padding: 2px 7px; border-radius: 999px; font-size: 11px; font-weight: 700; margin-top: 6px; }
    .delta-favorable { background-color: #d1fae5; color: #065f46; }
    .delta-unfavorable { background-color: #ffe4e6; color: #9f1239; }
    .delta-neutral { background-color: #e2e8f0; color: #475569; }
    .delta-inline { font-size: 11px; font-weight: 600; display: block; margin-top: 2px; }
    .delta-inline-favorable { color: #047857; }
    .delta-inline-unfavorable { color: #be123c; }
    .delta-inline-neutral { color: #64748b; }
    .footnote { font-size: 12px; color: #64748b; margin: 4px 0 0 0; }
    .data-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .data-table th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #64748b; padding: 9px 10px; border-bottom: 1px solid #cbd5e1; background-color: #f8fafc; }
    .data-table td { padding: 9px 10px; border-bottom: 1px solid #f1f5f9; vertical-align: top; color: #0f172a; }
    .num { text-align: right; white-space: nowrap; }
    .muted { color: #64748b; font-size: 12px; }
    .alert-card { border-radius: 10px; padding: 14px 16px; margin-bottom: 12px; border: 1px solid #e2e8f0; background-color: #f8fafc; }
    .alert-card-critical { background-color: #fff1f2; border-color: #fecdd3; }
    .alert-card-warning { background-color: #fffbeb; border-color: #fde68a; }
    .alert-card-ok { background-color: #ecfdf5; border-color: #a7f3d0; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; vertical-align: middle; margin-right: 6px; }
    .badge-critical { background-color: #dc2626; color: #ffffff; }
    .badge-warning { background-color: #d97706; color: #ffffff; }
    .badge-variance { background-color: #7c2d12; color: #ffedd5; }
    .badge-inprogress { background-color: #4f46e5; color: #ffffff; }
    .badge-settled { background-color: #059669; color: #ffffff; }
    .badge-prop { background-color: #e2e8f0; color: #334155; }
    .card-title { font-size: 14px; font-weight: 700; color: #0f172a; margin: 6px 0 4px 0; }
    .card-meta { font-size: 13px; color: #334155; margin: 3px 0; }
    .uid-list { margin: 8px 0 10px 0; padding-left: 18px; font-size: 13px; }
    .uid-list li { margin-bottom: 4px; }
    .link { color: #0284c7; text-decoration: none; font-weight: 600; }
    .action-row { margin-top: 10px; }
    .btn-link { display: inline-block; padding: 6px 12px; background-color: #0f172a; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-size: 12px; font-weight: 600; margin-right: 6px; }
    .btn-link-secondary { display: inline-block; padding: 6px 12px; background-color: #ffffff; color: #0f172a !important; border: 1px solid #cbd5e1; text-decoration: none; border-radius: 6px; font-size: 12px; font-weight: 600; margin-right: 6px; }
    .empty-note { background-color: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 10px; padding: 13px 15px; font-size: 13px; color: #64748b; }
    .cta-bar { text-align: center; padding: 14px 0 4px 0; }
    .cta-primary { display: inline-block; padding: 11px 22px; background-color: #0284c7; color: #ffffff !important; text-decoration: none; border-radius: 8px; font-size: 14px; font-weight: 700; }
    .attachment-note { text-align: center; font-size: 12px; color: #64748b; margin-top: 10px; }
    .footer { background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 18px 28px; font-size: 12px; color: #64748b; text-align: center; }
    .footer a { color: #0284c7; text-decoration: none; }
  </style>
</head>
<body>
  <div class="container">
    <div class="header">
      <div class="header-kicker">OceanViewFlats Financial &amp; Compliance</div>
      <h1>Monthly Financial Digest — {$safeFullMonth}</h1>
      <p class="header-meta">Closed Period: {$safePeriodKey} ({$safePeriodRange}) &bull; America/Bogota (COT)</p>
    </div>

    <div class="content">
      {$testBannerHtml}

      {$portfolioKpiHtml}
      {$unpricedHtml}
      {$propertyMatrixHtml}
      {$sourceBreakdownHtml}
      {$expenseBreakdownHtml}
      {$parafiscalHtml}

      <div class="cta-bar">
        <a href="{$reportUrl}" class="cta-primary">Open Full Financial Report ({$safePeriodKey}) &rarr;</a>
      </div>
      <p class="attachment-note">
        Detailed CSV exports are protected behind Admin Console authentication &mdash; no attachments are included in this email.
      </p>
    </div>

    <div class="footer">
      <p style="margin: 0 0 6px 0;">
        Prepared for <strong>{$safeRecipientName}</strong> ({$safeRecipientRole}) &bull; Privileged Financial &amp; Parafiscal Report &bull;
        <a href="{$notificationsUrl}">Manage Notification Preferences</a>
      </p>
      <p style="margin: 0; color: #94a3b8;">
        Sent exclusively to subscribed Admin &amp; Superadmin users per ADR 0017 and Colombian Law 1581 (ADR 0012).
      </p>
    </div>
  </div>
</body>
</html>
HTML;
    }

    private function renderPortfolioKpiSection(MonthlyFinancialDigestPayload $payload, string $safeComparisonNote): string
    {
        $slice = $payload->portfolioSlice;
        $deltas = $payload->portfolioDeltas;

        $grossRevVal = $this->escape($this->formatCop($slice->grossRevenue));
        $grossRevDelta = $this->renderDeltaPill($deltas['gross_revenue'] ?? null, false);
        $grossRevSub = $this->escape(sprintf('%d active stay(s)', $slice->activeStaysCount));

        $expVal = $this->escape($this->formatCop($slice->totalExpenses));
        $expDelta = $this->renderDeltaPill($deltas['total_expenses'] ?? null, false);
        $expSub = $this->escape(sprintf(
            'Direct %s · Shared %s',
            $this->formatCop($slice->directExpenses),
            $this->formatCop($slice->allocatedSharedExpenses)
        ));

        $noiVal = $this->escape($this->formatCop($slice->noi));
        $noiClass = $slice->noi < 0.0 ? 'kpi-value-negative' : '';
        $noiDelta = $this->renderDeltaPill($deltas['noi'] ?? null, false);
        $noiMargin = $this->escape(sprintf('NOI Margin: %s', $this->formatPercent($slice->noiMarginPct)));

        $occVal = $this->escape($this->formatPercent($slice->occupancyPct));
        $occDelta = $this->renderDeltaPill($deltas['occupancy_pct'] ?? null, true);
        $occSub = $this->escape(sprintf('%d / %d available nights', $slice->occupiedNights, $slice->availableNights));

        $adrVal = $this->escape($this->formatCop($slice->adr));
        $adrDelta = $this->renderDeltaPill($deltas['adr'] ?? null, false);
        $adrSub = $this->escape(sprintf('%d priced night(s)', $slice->pricedOccupiedNights));

        $revparVal = $this->escape($this->formatCop($slice->revpar));
        $revparDelta = $this->renderDeltaPill($deltas['revpar'] ?? null, false);
        $revparSub = $this->escape(sprintf('Across %d available night(s)', $slice->availableNights));

        return <<<HTML
      <div class="section">
        <h2 class="section-header">Portfolio Executive Summary</h2>
        <table class="kpi-grid" role="presentation">
          <tr>
            <td class="kpi-cell">
              <div class="kpi-label">Gross Revenue</div>
              <div class="kpi-value">{$grossRevVal}</div>
              <div class="kpi-sub">{$grossRevSub}</div>
              {$grossRevDelta}
            </td>
            <td class="kpi-cell">
              <div class="kpi-label">Operational Expenses</div>
              <div class="kpi-value">{$expVal}</div>
              <div class="kpi-sub">{$expSub}</div>
              {$expDelta}
            </td>
            <td class="kpi-cell">
              <div class="kpi-label">Net Operating Income</div>
              <div class="kpi-value {$noiClass}">{$noiVal}</div>
              <div class="kpi-sub">{$noiMargin}</div>
              {$noiDelta}
            </td>
          </tr>
          <tr>
            <td class="kpi-cell">
              <div class="kpi-label">Occupancy</div>
              <div class="kpi-value">{$occVal}</div>
              <div class="kpi-sub">{$occSub}</div>
              {$occDelta}
            </td>
            <td class="kpi-cell">
              <div class="kpi-label">Average Daily Rate (ADR)</div>
              <div class="kpi-value">{$adrVal}</div>
              <div class="kpi-sub">{$adrSub}</div>
              {$adrDelta}
            </td>
            <td class="kpi-cell">
              <div class="kpi-label">RevPAR</div>
              <div class="kpi-value">{$revparVal}</div>
              <div class="kpi-sub">{$revparSub}</div>
              {$revparDelta}
            </td>
          </tr>
        </table>
        <p class="footnote">{$safeComparisonNote}</p>
      </div>
HTML;
    }

    private function renderUnpricedAirbnbWarningSection(MonthlyFinancialDigestPayload $payload): string
    {
        $uids = $payload->unpricedAirbnbUids();
        $count = max($payload->totalUnpricedAirbnbCount(), count($uids));
        if ($count <= 0) {
            return '';
        }

        $stayWord = $count === 1 ? 'External Reservation' : 'External Reservations';
        $listItems = '';
        foreach ($uids as $uid) {
            $safeUid = $this->escape($uid);
            $resUrl = $this->escape($this->adminUrl('/reservations/' . rawurlencode($uid)));
            $listItems .= "<li><code>{$safeUid}</code> &mdash; <a href=\"{$resUrl}\" class=\"link\">Enter Net Payout in Admin Console &rarr;</a></li>";
        }

        $listHtml = $listItems !== '' ? "<ul class=\"uid-list\">{$listItems}</ul>" : '';
        $airbnbTabUrl = $this->escape($this->financialReportUrl($payload->periodKey, ['tab' => 'reservations', 'source' => 'airbnb']));

        return <<<HTML
      <div class="section">
        <div class="alert-card alert-card-warning">
          <div>
            <span class="badge badge-warning">Action Required</span>
            <span class="badge badge-prop">Airbnb Pricing</span>
          </div>
          <div class="card-title">{$count} Unpriced {$stayWord} Detected in {$this->escape($payload->periodKey)}</div>
          <div class="card-meta">
            External Reservations (Airbnb) with zero recorded payout (<code>$ 0 COP</code>) understate Gross Revenue, ADR, RevPAR, and the FONTUR Parafiscal Taxable Base. Please enter the net host payout for each reservation below:
          </div>
          {$listHtml}
          <div class="action-row">
            <a href="{$airbnbTabUrl}" class="btn-link">Review Airbnb Reservations &rarr;</a>
          </div>
        </div>
      </div>
HTML;
    }

    private function renderPerPropertyMatrixSection(MonthlyFinancialDigestPayload $payload): string
    {
        $pAll = $payload->portfolioSlice;
        $p1606 = $payload->property1606Slice;
        $p1707 = $payload->property1707Slice;

        $dAll = $payload->portfolioDeltas;
        $d1606 = $payload->property1606Deltas;
        $d1707 = $payload->property1707Deltas;

        $rows = '';
        $rows .= $this->renderMatrixRow(
            label: 'Gross Revenue',
            portfolioValue: $this->formatCop($pAll->grossRevenue),
            portfolioDelta: $this->renderInlineDelta($dAll['gross_revenue'] ?? null, false),
            prop1606Value: $this->formatCop($p1606->grossRevenue),
            prop1606Delta: $this->renderInlineDelta($d1606['gross_revenue'] ?? null, false),
            prop1707Value: $this->formatCop($p1707->grossRevenue),
            prop1707Delta: $this->renderInlineDelta($d1707['gross_revenue'] ?? null, false)
        );
        $rows .= $this->renderMatrixRow(
            label: 'Operational Expenses',
            portfolioValue: $this->formatCop($pAll->totalExpenses),
            portfolioDelta: $this->renderInlineDelta($dAll['total_expenses'] ?? null, false),
            prop1606Value: $this->formatCop($p1606->totalExpenses),
            prop1606Delta: $this->renderInlineDelta($d1606['total_expenses'] ?? null, false),
            prop1707Value: $this->formatCop($p1707->totalExpenses),
            prop1707Delta: $this->renderInlineDelta($d1707['total_expenses'] ?? null, false)
        );
        $rows .= $this->renderMatrixRow(
            label: 'Net Operating Income (NOI)',
            portfolioValue: sprintf('%s (%s)', $this->formatCop($pAll->noi), $this->formatPercent($pAll->noiMarginPct)),
            portfolioDelta: $this->renderInlineDelta($dAll['noi'] ?? null, false),
            prop1606Value: sprintf('%s (%s)', $this->formatCop($p1606->noi), $this->formatPercent($p1606->noiMarginPct)),
            prop1606Delta: $this->renderInlineDelta($d1606['noi'] ?? null, false),
            prop1707Value: sprintf('%s (%s)', $this->formatCop($p1707->noi), $this->formatPercent($p1707->noiMarginPct)),
            prop1707Delta: $this->renderInlineDelta($d1707['noi'] ?? null, false)
        );
        $rows .= $this->renderMatrixRow(
            label: 'Occupancy %',
            portfolioValue: sprintf('%s (%d/%d nts)', $this->formatPercent($pAll->occupancyPct), $pAll->occupiedNights, $pAll->availableNights),
            portfolioDelta: $this->renderInlineDelta($dAll['occupancy_pct'] ?? null, true),
            prop1606Value: sprintf('%s (%d/%d nts)', $this->formatPercent($p1606->occupancyPct), $p1606->occupiedNights, $p1606->availableNights),
            prop1606Delta: $this->renderInlineDelta($d1606['occupancy_pct'] ?? null, true),
            prop1707Value: sprintf('%s (%d/%d nts)', $this->formatPercent($p1707->occupancyPct), $p1707->occupiedNights, $p1707->availableNights),
            prop1707Delta: $this->renderInlineDelta($d1707['occupancy_pct'] ?? null, true)
        );
        $rows .= $this->renderMatrixRow(
            label: 'Average Daily Rate (ADR)',
            portfolioValue: $this->formatCop($pAll->adr),
            portfolioDelta: $this->renderInlineDelta($dAll['adr'] ?? null, false),
            prop1606Value: $this->formatCop($p1606->adr),
            prop1606Delta: $this->renderInlineDelta($d1606['adr'] ?? null, false),
            prop1707Value: $this->formatCop($p1707->adr),
            prop1707Delta: $this->renderInlineDelta($d1707['adr'] ?? null, false)
        );
        $rows .= $this->renderMatrixRow(
            label: 'RevPAR',
            portfolioValue: $this->formatCop($pAll->revpar),
            portfolioDelta: $this->renderInlineDelta($dAll['revpar'] ?? null, false),
            prop1606Value: $this->formatCop($p1606->revpar),
            prop1606Delta: $this->renderInlineDelta($d1606['revpar'] ?? null, false),
            prop1707Value: $this->formatCop($p1707->revpar),
            prop1707Delta: $this->renderInlineDelta($d1707['revpar'] ?? null, false)
        );

        $url1606 = $this->escape($this->financialReportUrl($payload->periodKey, ['property_id' => '1606']));
        $url1707 = $this->escape($this->financialReportUrl($payload->periodKey, ['property_id' => '1707']));

        return <<<HTML
      <div class="section">
        <h2 class="section-header">Per-Property Performance (Property 1606 &amp; Property 1707)</h2>
        <table class="data-table">
          <thead>
            <tr>
              <th>Metric</th>
              <th class="num">Portfolio</th>
              <th class="num">Property 1606</th>
              <th class="num">Property 1707</th>
            </tr>
          </thead>
          <tbody>
            {$rows}
          </tbody>
        </table>
        <div class="action-row">
          <a href="{$url1606}" class="btn-link-secondary">Property 1606 Report &rarr;</a>
          <a href="{$url1707}" class="btn-link-secondary">Property 1707 Report &rarr;</a>
        </div>
      </div>
HTML;
    }

    private function renderMatrixRow(
        string $label,
        string $portfolioValue,
        string $portfolioDelta,
        string $prop1606Value,
        string $prop1606Delta,
        string $prop1707Value,
        string $prop1707Delta
    ): string {
        $safeLabel = $this->escape($label);
        $safePortVal = $this->escape($portfolioValue);
        $safe1606Val = $this->escape($prop1606Value);
        $safe1707Val = $this->escape($prop1707Value);

        return <<<HTML
            <tr>
              <td><strong>{$safeLabel}</strong></td>
              <td class="num"><strong>{$safePortVal}</strong>{$portfolioDelta}</td>
              <td class="num">{$safe1606Val}{$prop1606Delta}</td>
              <td class="num">{$safe1707Val}{$prop1707Delta}</td>
            </tr>
HTML;
    }

    private function renderBookingSourceSection(MonthlyFinancialDigestPayload $payload): string
    {
        $slice = $payload->portfolioSlice;
        $totalRevenue = $slice->grossRevenue;

        /** @var list<string> $orderedKeys */
        $orderedKeys = array_map(
            static fn (BookingSourceGroup $g): string => $g->value,
            BookingSourceGroup::commercialCases()
        );
        foreach (array_keys($slice->bySource) as $sourceKey) {
            if (!in_array($sourceKey, $orderedKeys, true)) {
                $orderedKeys[] = $sourceKey;
            }
        }

        $rows = '';
        $hasAnyActivity = false;

        foreach ($orderedKeys as $sourceKey) {
            $entry = $slice->bySource[$sourceKey] ?? [
                'revenue' => 0.0,
                'active_revenue' => 0.0,
                'policy_retention' => 0.0,
                'nights' => 0,
                'count' => 0,
            ];

            $revenue = (float) $entry['revenue'];
            $nights = (int) $entry['nights'];
            $count = (int) $entry['count'];
            $retention = (float) $entry['policy_retention'];

            if ($revenue > 0.0 || $nights > 0 || $count > 0) {
                $hasAnyActivity = true;
            }

            $sourceEnum = BookingSourceGroup::tryFrom($sourceKey);
            $label = $sourceEnum !== null ? $sourceEnum->label() : ucfirst(str_replace('_', ' ', $sourceKey));
            $safeLabel = $this->escape($label);
            $sharePct = $totalRevenue > 0.0001 ? ($revenue / $totalRevenue) * 100.0 : 0.0;

            $retentionNote = $retention > 0.0001
                ? '<div class="muted">Incl. ' . $this->escape($this->formatCop($retention)) . ' policy retention</div>'
                : '';

            $safeRevenue = $this->escape($this->formatCop($revenue));
            $safeShare = $this->escape($this->formatPercent($sharePct));

            $rows .= <<<HTML
            <tr>
              <td><strong>{$safeLabel}</strong>{$retentionNote}</td>
              <td class="num">{$count}</td>
              <td class="num">{$nights}</td>
              <td class="num"><strong>{$safeRevenue}</strong></td>
              <td class="num">{$safeShare}</td>
            </tr>
HTML;
        }

        $reservationsUrl = $this->escape($this->financialReportUrl($payload->periodKey, ['tab' => 'reservations']));

        $body = $hasAnyActivity
            ? <<<HTML
        <table class="data-table">
          <thead>
            <tr>
              <th>Booking Source</th>
              <th class="num">Stays</th>
              <th class="num">Nights</th>
              <th class="num">Revenue</th>
              <th class="num">Share</th>
            </tr>
          </thead>
          <tbody>
            {$rows}
          </tbody>
        </table>
HTML
            : '<div class="empty-note">No commercial reservations attributed to this closed calendar month.</div>';

        return <<<HTML
      <div class="section">
        <h2 class="section-header">Booking Source Breakdown</h2>
        {$body}
        <div class="action-row">
          <a href="{$reservationsUrl}" class="btn-link-secondary">Inspect Attributed Reservations &rarr;</a>
        </div>
      </div>
HTML;
    }

    private function renderExpenseCategorySection(MonthlyFinancialDigestPayload $payload): string
    {
        $slice = $payload->portfolioSlice;
        $p1606 = $payload->property1606Slice;
        $p1707 = $payload->property1707Slice;
        $totalExpenses = $slice->totalExpenses;

        $sortedCategories = $slice->byCategory;
        arsort($sortedCategories);

        $rows = '';
        foreach ($sortedCategories as $categoryKey => $amount) {
            if ($amount <= 0.0001) {
                continue;
            }
            $catEnum = ExpenseCategory::tryFrom($categoryKey);
            $label = $catEnum !== null ? $catEnum->label() : ucfirst(str_replace('_', ' ', $categoryKey));
            $safeLabel = $this->escape($label);

            $amt1606 = (float) ($p1606->byCategory[$categoryKey] ?? 0.0);
            $amt1707 = (float) ($p1707->byCategory[$categoryKey] ?? 0.0);
            $sharePct = $totalExpenses > 0.0001 ? ($amount / $totalExpenses) * 100.0 : 0.0;

            $safeTotal = $this->escape($this->formatCop($amount));
            $safe1606 = $this->escape($this->formatCop($amt1606));
            $safe1707 = $this->escape($this->formatCop($amt1707));
            $safeShare = $this->escape($this->formatPercent($sharePct));

            $rows .= <<<HTML
            <tr>
              <td><strong>{$safeLabel}</strong></td>
              <td class="num">{$safe1606}</td>
              <td class="num">{$safe1707}</td>
              <td class="num"><strong>{$safeTotal}</strong></td>
              <td class="num">{$safeShare}</td>
            </tr>
HTML;
        }

        $sharedNote = '';
        if ($slice->rawSharedExpenses > 0.0001) {
            $safeShared = $this->escape($this->formatCop($slice->rawSharedExpenses));
            $sharedNote = "<p class=\"footnote\">Includes {$safeShared} in portfolio-shared expenses allocated 50/50 between Property 1606 and Property 1707.</p>";
        }

        $body = $rows !== ''
            ? <<<HTML
        <table class="data-table">
          <thead>
            <tr>
              <th>Expense Category</th>
              <th class="num">Prop 1606</th>
              <th class="num">Prop 1707</th>
              <th class="num">Total</th>
              <th class="num">Share</th>
            </tr>
          </thead>
          <tbody>
            {$rows}
          </tbody>
        </table>
        {$sharedNote}
HTML
            : '<div class="empty-note">No operational expenses were recorded during this closed calendar month.</div>';

        $expensesUrl = $this->escape($this->financialReportUrl($payload->periodKey, ['tab' => 'expenses']));

        return <<<HTML
      <div class="section">
        <h2 class="section-header">Expense Category Breakdown</h2>
        {$body}
        <div class="action-row">
          <a href="{$expensesUrl}" class="btn-link-secondary">Inspect Expense Ledger &rarr;</a>
        </div>
      </div>
HTML;
    }

    private function renderParafiscalSection(MonthlyFinancialDigestPayload $payload): string
    {
        $unsettled = $payload->unsettledClosedParafiscalPeriods();
        $variances = $payload->recalculationVariancePeriods();
        $inProgress = $payload->inProgressParafiscalPeriods();
        $settledCompliant = array_slice($payload->compliantSettledParafiscalPeriods(), 0, 4);

        $parafiscalUrl = $this->escape(
            $this->financialReportUrl($payload->periodKey, ['tab' => 'legal']) . '#fontur-parafiscal-section'
        );

        $blocks = '';

        // 1. Closed unsettled quarters (pending or overdue) with 20-Colombian-business-day countdown
        if ($unsettled !== []) {
            $blocks .= '<div class="sub-heading">Closed Unsettled Quarters (Statutory Filing Required)</div>';
            foreach ($unsettled as $period) {
                $blocks .= $this->renderUnsettledParafiscalCard($period, $parafiscalUrl);
            }
        }

        // 2. Settled quarters exhibiting recalculation variance
        if ($variances !== []) {
            $blocks .= '<div class="sub-heading">Settled Quarter Recalculation Variance Warnings</div>';
            foreach ($variances as $period) {
                $blocks .= $this->renderVarianceParafiscalCard($period, $parafiscalUrl);
            }
        }

        // 3. Current in-progress quarter accruals
        if ($inProgress !== []) {
            $blocks .= '<div class="sub-heading">Current In-Progress Parafiscal Quarter</div>';
            $blocks .= $this->renderParafiscalSummaryTable($inProgress, includeSettlementInfo: false);
        }

        // 4. Recently settled compliant quarters
        if ($settledCompliant !== []) {
            $blocks .= '<div class="sub-heading">Recently Settled Quarters</div>';
            $blocks .= $this->renderParafiscalSummaryTable($settledCompliant, includeSettlementInfo: true);
        }

        if ($blocks === '') {
            $blocks = '<div class="empty-note">No quarterly FONTUR Parafiscal Periods are currently evaluated.</div>';
        } elseif ($unsettled === [] && $variances === []) {
            $compliantBanner = <<<HTML
        <div class="alert-card alert-card-ok">
          <div><span class="badge badge-settled">Compliant</span></div>
          <div class="card-title">All Closed FONTUR Parafiscal Quarters Settled</div>
          <div class="card-meta">No unsettled closed quarters or recalculation variances are currently open.</div>
        </div>
HTML;
            $blocks = $compliantBanner . $blocks;
        }

        return <<<HTML
      <div class="section">
        <h2 class="section-header">FONTUR Parafiscal Compliance &amp; Settlements (0.25%)</h2>
        {$blocks}
        <div class="action-row">
          <a href="{$parafiscalUrl}" class="btn-link">Manage FONTUR Parafiscal Settlements &rarr;</a>
        </div>
      </div>
HTML;
    }

    private function renderUnsettledParafiscalCard(ParafiscalPeriod $period, string $safeParafiscalUrl): string
    {
        $isUrgent = $period->isOverdue() || $period->daysUntilDue <= 7;
        $cardClass = $isUrgent ? 'alert-card-critical' : 'alert-card-warning';
        $badgeClass = $isUrgent ? 'badge-critical' : 'badge-warning';
        $statusLabel = $period->isOverdue() ? 'OVERDUE' : 'PENDING SETTLEMENT';

        $countdownText = $this->formatDueDateCountdown($period);
        $safePeriodKey = $this->escape($period->periodKey);
        $safePeriodLabel = $this->escape($period->periodLabel);
        $safeProp = $this->escape($period->propertyId);
        $safeRnt = $this->escape($period->rntNumber);
        $safeDueDate = $this->escape($period->dueDate);
        $safeCountdown = $this->escape($countdownText);
        $safeBase = $this->escape($this->formatCop($period->taxableBase));
        $safeContribution = $this->escape($this->formatCop($period->calculatedContribution));

        return <<<HTML
        <div class="alert-card {$cardClass}">
          <div>
            <span class="badge {$badgeClass}">{$statusLabel}</span>
            <span class="badge badge-prop">Property {$safeProp} &middot; RNT #{$safeRnt}</span>
          </div>
          <div class="card-title">{$safePeriodKey} &mdash; {$safePeriodLabel}</div>
          <div class="card-meta">
            <strong>Statutory Due Date (20th Colombian business day):</strong> {$safeDueDate} (<strong>{$safeCountdown}</strong>)
          </div>
          <div class="card-meta">
            Taxable Base: <strong>{$safeBase}</strong> &bull; Assessed 0.25% Contribution: <strong>{$safeContribution}</strong>
          </div>
          <div class="action-row">
            <a href="{$safeParafiscalUrl}" class="btn-link">Record Parafiscal Settlement &rarr;</a>
          </div>
        </div>
HTML;
    }

    private function renderVarianceParafiscalCard(ParafiscalPeriod $period, string $safeParafiscalUrl): string
    {
        $settledAmount = $period->settlement !== null ? ($period->settlement->settledAmount ?? 0.0) : 0.0;
        $safePeriodKey = $this->escape($period->periodKey);
        $safePeriodLabel = $this->escape($period->periodLabel);
        $safeProp = $this->escape($period->propertyId);
        $safeRnt = $this->escape($period->rntNumber);
        $safeSettled = $this->escape($this->formatCop($settledAmount));
        $safeCalculated = $this->escape($this->formatCop($period->calculatedContribution));
        $safeDelta = $this->escape($this->formatSignedCop($period->recalculationVarianceDelta));

        return <<<HTML
        <div class="alert-card alert-card-warning">
          <div>
            <span class="badge badge-variance">Recalculation Variance</span>
            <span class="badge badge-prop">Property {$safeProp} &middot; RNT #{$safeRnt}</span>
          </div>
          <div class="card-title">{$safePeriodKey} &mdash; {$safePeriodLabel} (Settled Snapshot Drift)</div>
          <div class="card-meta">
            Settled Amount: <strong>{$safeSettled}</strong> &bull; Recalculated 0.25% Contribution: <strong>{$safeCalculated}</strong> &bull; Variance: <strong>{$safeDelta}</strong>
          </div>
          <div class="card-meta">
            Retroactive reservation pricing, cancellation, or payout updates changed the live taxable base after settlement. Review and reconcile in the Admin Console.
          </div>
          <div class="action-row">
            <a href="{$safeParafiscalUrl}" class="btn-link">Review Recalculation Variance &rarr;</a>
          </div>
        </div>
HTML;
    }

    /**
     * @param list<ParafiscalPeriod> $periods
     */
    private function renderParafiscalSummaryTable(array $periods, bool $includeSettlementInfo): string
    {
        $rows = '';
        foreach ($periods as $period) {
            $safeKey = $this->escape($period->periodKey);
            $safeProp = $this->escape($period->propertyId);
            $safeRnt = $this->escape($period->rntNumber);
            $safeBase = $this->escape($this->formatCop($period->taxableBase));
            $safeContribution = $this->escape($this->formatCop($period->calculatedContribution));
            $safeDue = $this->escape($period->dueDate);

            if ($includeSettlementInfo) {
                $settledAmount = $period->settlement !== null && $period->settlement->settledAmount !== null
                    ? $period->settlement->settledAmount
                    : $period->calculatedContribution;
                $settledLabel = $period->isZeroDeclaration()
                    ? 'Zero Declaration ($ 0 COP)'
                    : $this->formatCop($settledAmount);
                $paymentDate = $period->settlement !== null && $period->settlement->paymentDate !== null
                    ? $period->settlement->paymentDate
                    : '';
                $detail = $paymentDate !== '' ? "{$settledLabel} ({$paymentDate})" : $settledLabel;
                $safeDetail = $this->escape($detail);

                $rows .= <<<HTML
            <tr>
              <td><strong>{$safeKey}</strong></td>
              <td>Prop {$safeProp} <span class="muted">(RNT #{$safeRnt})</span></td>
              <td><span class="badge badge-settled">Settled</span></td>
              <td class="num">{$safeBase}</td>
              <td class="num">{$safeDetail}</td>
            </tr>
HTML;
            } else {
                $rows .= <<<HTML
            <tr>
              <td><strong>{$safeKey}</strong></td>
              <td>Prop {$safeProp} <span class="muted">(RNT #{$safeRnt})</span></td>
              <td><span class="badge badge-inprogress">In Progress</span></td>
              <td class="num">{$safeBase}</td>
              <td class="num">{$safeContribution} <div class="muted">Due {$safeDue}</div></td>
            </tr>
HTML;
            }
        }

        $lastHeader = $includeSettlementInfo ? 'Settled Amount' : 'Accrued 0.25%';

        return <<<HTML
        <table class="data-table">
          <thead>
            <tr>
              <th>Quarter</th>
              <th>Property &amp; RNT</th>
              <th>Status</th>
              <th class="num">Taxable Base</th>
              <th class="num">{$lastHeader}</th>
            </tr>
          </thead>
          <tbody>
            {$rows}
          </tbody>
        </table>
HTML;
    }

    private function renderDeltaPill(?FinancialMetricComparison $comparison, bool $isPoints): string
    {
        if ($comparison === null) {
            return '';
        }

        $text = $isPoints
            ? $comparison->formatPointsDeltaText()
            : $comparison->formatPercentageText() . ' (' . $comparison->formatCopDeltaText() . ')';

        $cssClass = $this->resolveDeltaClass($comparison, pill: true);

        return '<div class="delta-pill ' . $cssClass . '">' . $this->escape($text) . '</div>';
    }

    private function renderInlineDelta(?FinancialMetricComparison $comparison, bool $isPoints): string
    {
        if ($comparison === null) {
            return '';
        }

        $text = $isPoints
            ? $comparison->formatPointsDeltaText()
            : $comparison->formatPercentageText();

        $cssClass = $this->resolveDeltaClass($comparison, pill: false);

        return '<span class="delta-inline ' . $cssClass . '">' . $this->escape($text) . '</span>';
    }

    private function resolveDeltaClass(FinancialMetricComparison $comparison, bool $pill): string
    {
        if (abs($comparison->deltaAmount) <= 0.0001) {
            return $pill ? 'delta-neutral' : 'delta-inline-neutral';
        }

        $isPositive = $comparison->deltaAmount > 0.0;
        $isFavorable = $comparison->invertColors ? !$isPositive : $isPositive;

        if ($pill) {
            return $isFavorable ? 'delta-favorable' : 'delta-unfavorable';
        }

        return $isFavorable ? 'delta-inline-favorable' : 'delta-inline-unfavorable';
    }

    private function formatDueDateCountdown(ParafiscalPeriod $period): string
    {
        if ($period->isOverdue() || $period->daysUntilDue < 0) {
            $daysOverdue = abs($period->daysUntilDue);

            return sprintf('%d %s overdue', $daysOverdue, $daysOverdue === 1 ? 'day' : 'days');
        }

        if ($period->daysUntilDue === 0) {
            return 'due today';
        }

        return sprintf('due in %d %s', $period->daysUntilDue, $period->daysUntilDue === 1 ? 'day' : 'days');
    }

    /**
     * @param array<string, string> $extraParams
     */
    private function financialReportUrl(string $periodKey, array $extraParams = []): string
    {
        $params = array_merge(['period' => $periodKey], $extraParams);

        return $this->adminUrl('/financial-report?' . http_build_query($params));
    }

    private function adminUrl(string $path): string
    {
        $normalized = str_starts_with($path, '/') ? $path : '/' . $path;

        return $this->adminBaseUrl . $normalized;
    }

    private function formatCop(float $amount): string
    {
        return AdminAlertEmailLayout::formatCop($amount);
    }

    private function formatSignedCop(float $amount): string
    {
        return AdminAlertEmailLayout::formatSignedCop($amount);
    }

    private function formatPercent(float $pct): string
    {
        return number_format($pct, 1) . '%';
    }

    private function formatFullMonthLabel(string $periodStart, string $fallbackLabel): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $periodStart, new DateTimeZone('America/Bogota'));

        return $dt instanceof DateTimeImmutable ? $dt->format('F Y') : $fallbackLabel;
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
