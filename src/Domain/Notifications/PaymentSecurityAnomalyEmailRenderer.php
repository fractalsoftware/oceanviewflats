<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use OceanViewFlats\Domain\Payment\PaymentDetails;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;

/**
 * English-only, strictly ADR 0012 PII-masked HTML email renderer for privileged
 * Payment & Security Anomaly alerts (ADR 0017):
 * - Resurrection Defense interceptions on cancelled/concluded reservations
 * - External partial & post-stay Mercado Pago refund reconciliations
 * - Payment webhook security rejections (HMAC, replay, currency mismatch, underpayment)
 * - Admin User brute-force login lockouts
 *
 * Strictly omits raw guest/user contact details, government IDs, smart-lock PINs,
 * webhook secrets, and passwords, and deep-links exclusively to authenticated
 * Admin Console routes on admin.oceanviewflats.com.
 */
final class PaymentSecurityAnomalyEmailRenderer
{
    public const DEFAULT_ADMIN_BASE_URL = 'https://admin.oceanviewflats.com';

    private const FOOTER_HTML = 'OceanViewFlats Admin Notifications &middot; Privileged Security &amp; Payment Alert (ADR 0012 PII-Masked)';

    private readonly string $adminBaseUrl;

    public function __construct(string $adminBaseUrl = self::DEFAULT_ADMIN_BASE_URL)
    {
        $trimmed = trim($adminBaseUrl);
        $this->adminBaseUrl = $trimmed !== ''
            ? rtrim($trimmed, '/')
            : self::DEFAULT_ADMIN_BASE_URL;
    }

    public function renderResurrectionDefenseSubject(Reservation $reservation): string
    {
        return sprintf(
            '[Ocean View Flats] Security Alert: Resurrection Defense Blocked Payment on %s',
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservation->reservationUid)
        );
    }

    public function renderResurrectionDefenseLedgerSubject(Reservation $reservation): string
    {
        return sprintf(
            'Resurrection Defense Blocked Payment - %s',
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservation->reservationUid)
        );
    }

    public function renderResurrectionDefenseHtml(
        Reservation $reservation,
        PaymentDetails $paymentDetails,
        DateTimeImmutable $occurredAt
    ): string {
        $uid = AdminAlertEmailLayout::escape($reservation->reservationUid);
        $propertyId = AdminAlertEmailLayout::escape($reservation->propertyId);
        $terminalLabel = $reservation->status === ReservationStatus::CANCELLED
            ? 'Cancelled (Terminal)'
            : 'Confirmed — Stay Concluded (Terminal)';
        $stayDates = AdminAlertEmailLayout::escape($reservation->checkIn . ' to ' . $reservation->checkOut);
        $guestName = AdminAlertEmailLayout::escape($reservation->guestName);
        $maskedEmail = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskEmailOrFallback($reservation->guestEmail));
        $maskedPhone = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskPhoneOrFallback($reservation->guestPhone));
        $paymentId = AdminAlertEmailLayout::escape($paymentDetails->paymentId);
        $amountFormatted = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCurrencyAmount(
            $paymentDetails->transactionAmount,
            $paymentDetails->currencyId !== '' ? $paymentDetails->currencyId : 'COP'
        ));
        $paymentMethod = AdminAlertEmailLayout::escape($paymentDetails->paymentMethodId !== '' ? $paymentDetails->paymentMethodId : 'unknown');
        $timestampCot = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $reservationUrl = AdminAlertEmailLayout::escape($this->buildReservationUrl($reservation->reservationUid));

        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Reservation UID' => $uid,
            'Property' => "Property {$propertyId}",
            'Terminal Status' => AdminAlertEmailLayout::escape($terminalLabel),
            'Stay Dates' => $stayDates,
            'Primary Guest' => $guestName,
            'Guest Email (Masked)' => $maskedEmail,
            'Guest Phone (Masked)' => $maskedPhone,
            'Mercado Pago Payment ID' => $paymentId,
            'Settled Amount' => $amountFormatted,
            'Payment Method' => $paymentMethod,
            'Detected At (COT)' => $timestampCot,
        ], labelWidth: '44%');

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#991b1b',
            badgeLabel: 'PRIVILEGED PAYMENT SECURITY ALERT',
            titleHtml: "Resurrection Defense Triggered — {$uid}",
            leadHtml: 'A late approved Mercado Pago payment webhook arrived for a reservation in a strictly terminal state. Resurrection Defense blocked status reactivation and logged the interception in the Audit Log.',
            detailRowsHtml: $rows,
            noticeBg: '#fef2f2',
            noticeBorder: '#fecaca',
            noticeColor: '#991b1b',
            noticeText: 'Action Required: Review the Mercado Pago payment settlement immediately to reconcile collected funds or issue a manual gateway refund so the guest is not double-charged for a cancelled or concluded stay.',
            ctaUrl: $reservationUrl,
            ctaBg: '#991b1b',
            ctaLabel: 'Inspect Reservation in Admin Console',
            footerHtml: self::FOOTER_HTML
        );
    }

    public function renderExternalRefundSubject(string $refundType, Reservation $reservation): string
    {
        $label = $refundType === PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_POST_STAY_REFUND
            ? 'External Post-Stay Refund Synced'
            : 'External Partial Refund Synced';

        return sprintf(
            '[Ocean View Flats] Payment Alert: %s - %s',
            $label,
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservation->reservationUid)
        );
    }

    public function renderExternalRefundLedgerSubject(string $refundType, Reservation $reservation): string
    {
        $label = $refundType === PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_POST_STAY_REFUND
            ? 'External Post-Stay Refund'
            : 'External Partial Refund';

        return sprintf(
            '%s - %s',
            $label,
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservation->reservationUid)
        );
    }

    public function renderExternalRefundHtml(
        string $refundType,
        Reservation $reservation,
        PaymentDetails $paymentDetails,
        float $refundedAmount,
        float $previousRefundedAmount,
        DateTimeImmutable $occurredAt
    ): string {
        $isPostStay = $refundType === PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_POST_STAY_REFUND;
        $uid = AdminAlertEmailLayout::escape($reservation->reservationUid);
        $propertyId = AdminAlertEmailLayout::escape($reservation->propertyId);
        $stayDates = AdminAlertEmailLayout::escape($reservation->checkIn . ' to ' . $reservation->checkOut);
        $guestName = AdminAlertEmailLayout::escape($reservation->guestName);
        $maskedEmail = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskEmailOrFallback($reservation->guestEmail));
        $maskedPhone = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskPhoneOrFallback($reservation->guestPhone));
        $paymentId = AdminAlertEmailLayout::escape($paymentDetails->paymentId);
        $totalPrice = $reservation->totalPrice;
        $netRetained = max(0.0, round($totalPrice - $refundedAmount, 2));
        $incrementalDelta = max(0.0, round($refundedAmount - $previousRefundedAmount, 2));
        $timestampCot = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $reservationUrl = AdminAlertEmailLayout::escape($this->buildReservationUrl($reservation->reservationUid));

        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Refund Classification' => $isPostStay ? 'External Post-Stay Refund (Concluded Stay)' : 'External Partial Refund',
            'Reservation UID' => $uid,
            'Property' => "Property {$propertyId}",
            'Reservation Status' => AdminAlertEmailLayout::escape($reservation->status->value),
            'Stay Dates' => $stayDates,
            'Primary Guest' => $guestName,
            'Guest Email (Masked)' => $maskedEmail,
            'Guest Phone (Masked)' => $maskedPhone,
            'Mercado Pago Payment ID' => $paymentId,
            'Reservation Total' => AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCop($totalPrice)),
            'Previously Refunded' => AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCop($previousRefundedAmount)),
            'Incremental Refund Synced' => AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCop($incrementalDelta)),
            'Cumulative Refunded' => AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCop($refundedAmount)),
            'Net Retained / Policy Balance' => AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCop($netRetained)),
            'Detected At (COT)' => $timestampCot,
        ], labelWidth: '44%');

        $title = $isPostStay
            ? "External Post-Stay Refund Synced — {$uid}"
            : "External Partial Refund Synced — {$uid}";

        $lead = $isPostStay
            ? 'Mercado Pago reported a refund against a concluded stay. The financial refund ledger has been synchronized without altering the completed stay history.'
            : 'Mercado Pago reported an external partial refund against this reservation. The cumulative refunded amount and payment status have been updated in the ledger.';

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#b45309',
            badgeLabel: 'PRIVILEGED PAYMENT RECONCILIATION ALERT',
            titleHtml: $title,
            leadHtml: $lead,
            detailRowsHtml: $rows,
            noticeBg: '#fffbeb',
            noticeBorder: '#fde68a',
            noticeColor: '#92400e',
            noticeText: 'Verify the synced refund amount, policy retention balance, and any impact on monthly Financial Reports or FONTUR Parafiscal taxable bases inside the Admin Console.',
            ctaUrl: $reservationUrl,
            ctaBg: '#b45309',
            ctaLabel: 'Review Reservation Financials',
            footerHtml: self::FOOTER_HTML
        );
    }

    public function renderWebhookAnomalySubject(string $anomalyType, int $incidentCount): string
    {
        $count = max(1, $incidentCount);
        $label = $this->webhookAnomalyLabel($anomalyType);
        $suffix = $count === 1 ? '1 incident' : "{$count} incidents";

        return sprintf(
            '[Ocean View Flats] Security Alert: Webhook %s (%s)',
            $label,
            $suffix
        );
    }

    public function renderWebhookAnomalyLedgerSubject(string $anomalyType, int $incidentCount): string
    {
        $count = max(1, $incidentCount);
        $label = $this->webhookAnomalyLabel($anomalyType);

        return sprintf('Webhook Security Anomaly: %s (%d)', $label, $count);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function renderWebhookAnomalyHtml(
        string $anomalyType,
        int $incidentCount,
        string $hourWindowLabel,
        array $context,
        DateTimeImmutable $occurredAt
    ): string {
        $count = max(1, $incidentCount);
        $label = $this->webhookAnomalyLabel($anomalyType);
        $timestampCot = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));

        $rowsData = [
            'Anomaly Type' => AdminAlertEmailLayout::escape($label . ' (' . $anomalyType . ')'),
            'Incident Count' => AdminAlertEmailLayout::escape((string) $count . ' incident(s) recorded since last alert'),
            'Rolling Window (COT)' => AdminAlertEmailLayout::escape($hourWindowLabel),
        ];

        $rawHttpMethod = isset($context['http_method']) && is_scalar($context['http_method'])
            ? AdminAlertEmailLayout::sanitizeSingleLine((string) $context['http_method'], 32)
            : '';
        $httpMethod = strtoupper(trim((string) (preg_replace('/[^A-Za-z0-9_-]+/', '', $rawHttpMethod) ?? '')));
        if ($httpMethod !== '') {
            $rowsData['HTTP Method'] = AdminAlertEmailLayout::escape($httpMethod);
        }

        $paymentId = isset($context['payment_id']) && is_scalar($context['payment_id'])
            ? trim((string) $context['payment_id'])
            : '';
        if ($paymentId !== '') {
            $rowsData['Payment ID'] = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::sanitizeSingleLine($paymentId));
        }

        $reservationUid = isset($context['reservation_uid']) && is_scalar($context['reservation_uid'])
            ? trim((string) $context['reservation_uid'])
            : '';
        if ($reservationUid !== '') {
            $rowsData['Reservation UID'] = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::sanitizeSingleLine($reservationUid));
        }

        $propertyId = isset($context['property_id']) && is_scalar($context['property_id'])
            ? trim((string) $context['property_id'])
            : '';
        if ($propertyId !== '') {
            $rowsData['Property'] = 'Property ' . AdminAlertEmailLayout::escape(AdminAlertEmailLayout::sanitizeSingleLine($propertyId));
        }

        if (isset($context['expected_currency'], $context['observed_currency'])) {
            $rowsData['Currency Check'] = AdminAlertEmailLayout::escape(sprintf(
                'Expected %s, received %s',
                AdminAlertEmailLayout::sanitizeSingleLine((string) $context['expected_currency']),
                AdminAlertEmailLayout::sanitizeSingleLine((string) $context['observed_currency'])
            ));
        }

        if (isset($context['expected_amount_cop'], $context['observed_amount_cop'])) {
            $expected = is_numeric($context['expected_amount_cop']) ? (float) $context['expected_amount_cop'] : 0.0;
            $observed = is_numeric($context['observed_amount_cop']) ? (float) $context['observed_amount_cop'] : 0.0;
            $rowsData['Expected Quote Total'] = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCop($expected));
            $rowsData['Observed Settled Amount'] = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatCop($observed));
        }

        $reason = isset($context['reason']) && is_scalar($context['reason'])
            ? trim((string) $context['reason'])
            : '';
        if ($reason !== '') {
            $rowsData['Rejection Reason'] = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::sanitizeSingleLine($reason, 220));
        }

        $clientIp = isset($context['client_ip']) && is_scalar($context['client_ip'])
            ? trim((string) $context['client_ip'])
            : '';
        $rowsData['Client IP'] = AdminAlertEmailLayout::escape($clientIp !== '' ? AdminAlertEmailLayout::sanitizeSingleLine($clientIp) : 'Unknown');
        $rowsData['Detected At (COT)'] = $timestampCot;

        $ctaUrl = $reservationUid !== ''
            ? $this->buildReservationUrl($reservationUid)
            : $this->adminBaseUrl . '/audit-logs';
        $ctaLabel = $reservationUid !== ''
            ? 'Inspect Reservation in Admin Console'
            : 'Open Admin Console Audit Logs';

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#991b1b',
            badgeLabel: 'PRIVILEGED WEBHOOK SECURITY ALERT',
            titleHtml: "Mercado Pago Webhook {$label}",
            leadHtml: 'The Mercado Pago payment webhook rejected an incoming notification due to a security or settlement integrity violation. The request was denied fail-closed with zero unauthorized reservation confirmations.',
            detailRowsHtml: AdminAlertEmailLayout::renderDetailRows($rowsData, labelWidth: '44%'),
            noticeBg: '#fef2f2',
            noticeBorder: '#fecaca',
            noticeColor: '#991b1b',
            noticeText: 'Anti-storm protection active: at most 1 alert per anomaly type is sent per rolling hour. Any additional matching rejections during this hour are counted silently and summarized in the next window.',
            ctaUrl: AdminAlertEmailLayout::escape($ctaUrl),
            ctaBg: '#991b1b',
            ctaLabel: $ctaLabel,
            footerHtml: self::FOOTER_HTML
        );
    }

    public function renderAdminLockoutSubject(string $maskedEmail): string
    {
        return sprintf(
            '[Ocean View Flats] Security Alert: Admin Account Locked Out (%s)',
            AdminAlertEmailLayout::sanitizeHeaderFragment($maskedEmail)
        );
    }

    public function renderAdminLockoutLedgerSubject(int $userId): string
    {
        return sprintf('Admin Account Locked Out - User #%d', $userId);
    }

    public function renderAdminLockoutHtml(
        int $userId,
        string $maskedEmail,
        string $accountRole,
        int $failedAttempts,
        string $lockedUntil,
        string $clientIp,
        DateTimeImmutable $occurredAt
    ): string {
        $safeMaskedEmail = AdminAlertEmailLayout::escape($maskedEmail);
        $safeRole = AdminAlertEmailLayout::escape($accountRole !== '' ? $accountRole : 'unknown');
        $safeLockedUntilCot = AdminAlertEmailLayout::escape(
            AdminAlertEmailLayout::formatOptionalBogotaTimestamp($lockedUntil, 'Unknown')
        );
        $safeIp = AdminAlertEmailLayout::escape($clientIp !== '' ? AdminAlertEmailLayout::sanitizeSingleLine($clientIp) : 'Unknown');
        $timestampCot = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $auditUrl = AdminAlertEmailLayout::escape($this->adminBaseUrl . '/audit-logs?action=cat%3Aauth');

        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Locked Account (Masked)' => $safeMaskedEmail,
            'Admin User ID' => '#' . $userId,
            'Account Role' => $safeRole,
            'Failed Login Attempts' => (string) $failedAttempts,
            'Locked Until (COT)' => $safeLockedUntilCot,
            'Source Client IP' => $safeIp,
            'Detected At (COT)' => $timestampCot,
        ], labelWidth: '44%');

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#7c2d12',
            badgeLabel: 'PRIVILEGED AUTHENTICATION SECURITY ALERT',
            titleHtml: "Admin Account Locked Out — {$safeMaskedEmail}",
            leadHtml: 'Repeated failed sign-in attempts exceeded the brute-force protection threshold and automatically locked this Admin Console account. No password or credential data is included in this alert.',
            detailRowsHtml: $rows,
            noticeBg: '#fff7ed',
            noticeBorder: '#fed7aa',
            noticeColor: '#9a3412',
            noticeText: 'This alert is throttled to once per locked user per lockout window. Review the Authentication Audit Log to verify whether this was a brute-force attempt or a legitimate operator needing assistance.',
            ctaUrl: $auditUrl,
            ctaBg: '#7c2d12',
            ctaLabel: 'Review Authentication Audit Logs',
            footerHtml: self::FOOTER_HTML
        );
    }

    private function webhookAnomalyLabel(string $anomalyType): string
    {
        return match ($anomalyType) {
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_MISSING => 'Missing HMAC Signature Headers',
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_INVALID => 'Invalid HMAC Signature',
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_EXPIRED => 'Expired Signature Timestamp',
            PaymentSecurityAnomalyAlertService::ANOMALY_CURRENCY_MISMATCH => 'Currency Mismatch (Non-COP)',
            PaymentSecurityAnomalyAlertService::ANOMALY_UNDERPAYMENT => 'Underpayment Rejected',
            default => 'Security Rejection',
        };
    }

    private function buildReservationUrl(string $reservationUid): string
    {
        return $this->adminBaseUrl . '/reservations/' . rawurlencode($reservationUid);
    }
}
