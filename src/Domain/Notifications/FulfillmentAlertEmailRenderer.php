<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use OceanViewFlats\Domain\Fulfillment\CondominiumClearance;
use OceanViewFlats\Domain\Reservation\Reservation;

/**
 * English-only, strictly ADR 0012 PII-masked HTML email renderer for immediate
 * fulfillment failure alerts (ADR 0017):
 * - Condominium Clearance Sync submission and manual retry failures.
 * - Guest-facing transactional email delivery failures (Reservation Confirmation,
 *   Access Dispatch, Cancellation Notice, Cancellation Settlement Notice).
 *
 * Never exposes raw guest email, phone, government document numbers, URL secrets,
 * or smart-lock Access Credential PINs. Links exclusively to authenticated
 * Admin Console reservation detail routes.
 */
final class FulfillmentAlertEmailRenderer
{
    public const DEFAULT_ADMIN_RESERVATIONS_BASE_URL = 'https://admin.oceanviewflats.com/reservations/';

    public const STAGE_CONFIRMATION = 'confirmation';
    public const STAGE_ACCESS_DISPATCH = 'access_dispatch';
    public const STAGE_CANCELLATION = 'cancellation';
    public const STAGE_CANCELLATION_SETTLEMENT_ADJUSTMENT = 'cancellation_settlement_adjustment';

    private const FOOTER_HTML = 'OceanViewFlats Admin Notifications &middot; Immediate Operational Alert (ADR 0012 PII-Masked)';

    private readonly string $adminReservationsBaseUrl;

    public function __construct(string $adminReservationsBaseUrl = self::DEFAULT_ADMIN_RESERVATIONS_BASE_URL)
    {
        $trimmed = trim($adminReservationsBaseUrl);
        $this->adminReservationsBaseUrl = $trimmed !== ''
            ? rtrim($trimmed, '/') . '/'
            : self::DEFAULT_ADMIN_RESERVATIONS_BASE_URL;
    }

    public function renderClearanceFailureSubject(
        string $propertyId,
        string $reservationUid,
        bool $isRetry = false
    ): string {
        $actionLabel = $isRetry ? 'Condominium Clearance Retry Failed' : 'Condominium Clearance Sync Failed';

        return sprintf(
            '[Ocean View Flats] %s - Property %s (%s)',
            $actionLabel,
            AdminAlertEmailLayout::sanitizeHeaderFragment($propertyId),
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservationUid)
        );
    }

    public function renderClearanceFailureLedgerSubject(
        string $propertyId,
        string $reservationUid,
        int $attempts,
        bool $isRetry = false
    ): string {
        $actionLabel = $isRetry ? 'Condominium Clearance Retry Failed' : 'Condominium Clearance Sync Failed';

        return sprintf(
            '%s: Prop %s (%s, Attempt #%d)',
            $actionLabel,
            AdminAlertEmailLayout::sanitizeHeaderFragment($propertyId),
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservationUid),
            max(1, $attempts)
        );
    }

    public function renderClearanceFailureHtml(
        CondominiumClearance $clearance,
        string $checkIn,
        string $checkOut,
        ?string $primaryGuestName,
        ?string $primaryGuestEmail,
        ?string $primaryGuestPhone,
        int $occupantCount,
        bool $isRetry,
        DateTimeImmutable $occurredAt
    ): string {
        $safePropertyId = AdminAlertEmailLayout::escape($clearance->propertyId);
        $safeUid = AdminAlertEmailLayout::escape($clearance->reservationUid);
        $safeCheckIn = AdminAlertEmailLayout::escape($checkIn !== '' ? $checkIn : 'N/A');
        $safeCheckOut = AdminAlertEmailLayout::escape($checkOut !== '' ? $checkOut : 'N/A');
        $safeGuestName = AdminAlertEmailLayout::escape(
            ($primaryGuestName !== null && trim($primaryGuestName) !== '') ? trim($primaryGuestName) : 'N/A'
        );
        $safeMaskedEmail = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskEmailOrFallback($primaryGuestEmail));
        $safeMaskedPhone = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskPhoneOrFallback($primaryGuestPhone));
        $safeReason = AdminAlertEmailLayout::escape(
            AdminAlertEmailLayout::sanitizeDiagnosticMessage(
                $clearance->errorMessage ?? 'Condominium portal synchronization failed.',
                fallback: 'Operational fulfillment failure.'
            )
        );
        $safeTimestamp = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $adminUrl = AdminAlertEmailLayout::escape($this->buildReservationUrl($clearance->reservationUid));
        $triggerLabel = $isRetry ? 'Manual Admin Retry' : 'Initial Guest Registry Sync';
        $attemptNumber = max(1, $clearance->attempts);
        $guestSummary = max(0, $occupantCount) === 1
            ? '1 registered guest'
            : sprintf('%d registered guests', max(0, $occupantCount));

        $title = $isRetry
            ? "Condominium Clearance Retry Failed &mdash; Property {$safePropertyId}"
            : "Condominium Clearance Sync Failed &mdash; Property {$safePropertyId}";

        $lead = sprintf(
            'Outbound guest clearance synchronization to the Condominium Administration Portal failed for reservation <code>%s</code>. Please review the diagnostic details below and retry clearance or register guests directly in the portal before check-in.',
            $safeUid
        );

        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Reservation UID' => "<code>{$safeUid}</code>",
            'Property' => "OceanViewFlats {$safePropertyId}",
            'Stay Dates' => "{$safeCheckIn} &rarr; {$safeCheckOut}",
            'Trigger' => AdminAlertEmailLayout::escape($triggerLabel),
            'Sync Attempt' => '#' . $attemptNumber,
            'Registered Guests' => AdminAlertEmailLayout::escape($guestSummary),
            'Primary Guest' => $safeGuestName,
            'Guest Email (Masked)' => $safeMaskedEmail,
            'Guest Phone (Masked)' => $safeMaskedPhone,
            'Failure Reason' => $safeReason,
            'Detected At (COT)' => $safeTimestamp,
        ]);

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#b91c1c',
            badgeLabel: 'IMMEDIATE OPERATIONAL ALERT',
            titleHtml: $title,
            leadHtml: $lead,
            detailRowsHtml: $rows,
            noticeBg: '#fef2f2',
            noticeBorder: '#fecaca',
            noticeColor: '#991b1b',
            noticeText: 'Action required: Open the reservation in the Admin Console to inspect full occupant details behind authentication and run 1-click Clearance Retry (or register manually at the Condominium Administration Portal prior to arrival).',
            ctaUrl: $adminUrl,
            ctaBg: '#b91c1c',
            ctaLabel: 'Retry Clearance in Admin Console',
            footerHtml: self::FOOTER_HTML
        );
    }

    public function renderEmailFailureSubject(
        string $propertyId,
        string $reservationUid,
        string $stage
    ): string {
        return sprintf(
            '[Ocean View Flats] Guest Email Delivery Failed (%s) - Property %s (%s)',
            AdminAlertEmailLayout::sanitizeHeaderFragment($this->stageLabel($stage)),
            AdminAlertEmailLayout::sanitizeHeaderFragment($propertyId),
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservationUid)
        );
    }

    public function renderEmailFailureLedgerSubject(
        string $propertyId,
        string $reservationUid,
        string $stage
    ): string {
        return sprintf(
            'Guest Email Delivery Failed (%s): Prop %s (%s)',
            AdminAlertEmailLayout::sanitizeHeaderFragment($this->stageLabel($stage)),
            AdminAlertEmailLayout::sanitizeHeaderFragment($propertyId),
            AdminAlertEmailLayout::sanitizeHeaderFragment($reservationUid)
        );
    }

    public function renderEmailFailureHtml(
        Reservation $reservation,
        string $stage,
        string $eventType,
        string $failureReason,
        DateTimeImmutable $occurredAt,
        ?string $recipientEmailOverride = null
    ): string {
        $stageLabel = $this->stageLabel($stage);
        $safeStageLabel = AdminAlertEmailLayout::escape($stageLabel);
        $safePropertyId = AdminAlertEmailLayout::escape($reservation->propertyId);
        $safeUid = AdminAlertEmailLayout::escape($reservation->reservationUid);
        $safeCheckIn = AdminAlertEmailLayout::escape($reservation->checkIn);
        $safeCheckOut = AdminAlertEmailLayout::escape($reservation->checkOut);
        $safeEventType = AdminAlertEmailLayout::escape($eventType);
        $safeGuestName = AdminAlertEmailLayout::escape(
            trim($reservation->guestName) !== '' ? trim($reservation->guestName) : 'N/A'
        );
        $effectiveEmail = ($recipientEmailOverride !== null && trim($recipientEmailOverride) !== '')
            ? trim($recipientEmailOverride)
            : $reservation->guestEmail;
        $safeMaskedEmail = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskEmailOrFallback($effectiveEmail));
        $safeMaskedPhone = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::maskPhoneOrFallback($reservation->guestPhone));
        $safeReason = AdminAlertEmailLayout::escape(
            AdminAlertEmailLayout::sanitizeDiagnosticMessage($failureReason, fallback: 'Operational fulfillment failure.')
        );
        $safeTimestamp = AdminAlertEmailLayout::escape(AdminAlertEmailLayout::formatBogotaTimestamp($occurredAt));
        $adminUrl = AdminAlertEmailLayout::escape($this->buildReservationUrl($reservation->reservationUid));

        $title = "Guest Email Delivery Failed &mdash; Property {$safePropertyId}";
        $lead = sprintf(
            'The guest-facing <strong>%s</strong> email failed to dispatch for reservation <code>%s</code>. The reservation state itself was preserved, but manual follow-up is required so the guest receives their reservation details.',
            $safeStageLabel,
            $safeUid
        );

        // Strictly omit $reservation->doorCode and all raw contact/document PII (ADR 0012 / ADR 0017)
        $rows = AdminAlertEmailLayout::renderDetailRows([
            'Reservation UID' => "<code>{$safeUid}</code>",
            'Property' => "OceanViewFlats {$safePropertyId}",
            'Stay Dates' => "{$safeCheckIn} &rarr; {$safeCheckOut}",
            'Email Stage' => $safeStageLabel,
            'Failure Event' => "<code>{$safeEventType}</code>",
            'Primary Guest' => $safeGuestName,
            'Recipient Email (Masked)' => $safeMaskedEmail,
            'Guest Phone (Masked)' => $safeMaskedPhone,
            'Failure Reason' => $safeReason,
            'Detected At (COT)' => $safeTimestamp,
        ]);

        return AdminAlertEmailLayout::renderLayout(
            headerBg: '#b45309',
            badgeLabel: 'IMMEDIATE OPERATIONAL ALERT',
            titleHtml: $title,
            leadHtml: $lead,
            detailRowsHtml: $rows,
            noticeBg: '#fffbeb',
            noticeBorder: '#fde68a',
            noticeColor: '#92400e',
            noticeText: 'Action required: Open the reservation in the Admin Console to verify the guest email address and resend the required notice manually. Duplicate alerts for this reservation and stage are suppressed for the rest of the day (COT).',
            ctaUrl: $adminUrl,
            ctaBg: '#b45309',
            ctaLabel: 'Open Reservation in Admin Console',
            footerHtml: self::FOOTER_HTML
        );
    }

    public function stageLabel(string $stage): string
    {
        return match ($stage) {
            self::STAGE_CONFIRMATION => 'Reservation Confirmation',
            self::STAGE_ACCESS_DISPATCH => 'Access Dispatch',
            self::STAGE_CANCELLATION => 'Cancellation Notice',
            self::STAGE_CANCELLATION_SETTLEMENT_ADJUSTMENT => 'Cancellation Settlement Notice',
            default => 'Guest Transactional Email',
        };
    }

    private function buildReservationUrl(string $reservationUid): string
    {
        return $this->adminReservationsBaseUrl . rawurlencode(trim($reservationUid));
    }
}
