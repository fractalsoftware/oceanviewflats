<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Payment\PaymentDetails;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Security\PiiMasker;
use Throwable;

/**
 * Coordinates privileged Payment & Security Anomaly alerts strictly under
 * NotificationCategory::PAYMENT_SECURITY_ANOMALIES (superadmin/admin only, ADR 0017).
 *
 * Enforces:
 * - Per-incident deduplication for Resurrection Defense hits and external refunds
 * - Rolling 1-hour throttling with incident counting for webhook security anomalies
 * - Per-lockout-window deduplication for Admin User brute-force login lockouts
 * - Strict ADR 0012 PII masking and failure isolation (alert failures never break HTTP flows)
 */
final class PaymentSecurityAnomalyAlertService
{
    public const EVENT_RESURRECTION_DEFENSE = 'resurrection_defense_blocked';
    public const EVENT_EXTERNAL_PARTIAL_REFUND = 'external_partial_refund';
    public const EVENT_EXTERNAL_POST_STAY_REFUND = 'external_post_stay_refund';
    public const EVENT_WEBHOOK_ANOMALY = 'webhook_security_anomaly';
    public const EVENT_ADMIN_LOCKOUT = 'admin_account_locked';

    public const ANOMALY_HMAC_MISSING = 'hmac_missing';
    public const ANOMALY_HMAC_INVALID = 'hmac_invalid';
    public const ANOMALY_HMAC_EXPIRED = 'hmac_expired';
    public const ANOMALY_CURRENCY_MISMATCH = 'currency_mismatch';
    public const ANOMALY_UNDERPAYMENT = 'underpayment';

    public const WEBHOOK_ANOMALY_COOLDOWN_SECONDS = 3600; // 1 rolling hour

    private readonly ?AdminNotificationDeliveryRepositoryInterface $deliveryRepository;
    private readonly PaymentSecurityAnomalyEmailRenderer $emailRenderer;

    public function __construct(
        private readonly AdminNotificationServiceInterface $notificationService,
        ?AdminNotificationDeliveryRepositoryInterface $deliveryRepository = null,
        ?PaymentSecurityAnomalyEmailRenderer $emailRenderer = null,
        private readonly ?DateTimeImmutable $now = null,
        private readonly int $webhookCooldownSeconds = self::WEBHOOK_ANOMALY_COOLDOWN_SECONDS
    ) {
        if ($deliveryRepository !== null) {
            $this->deliveryRepository = $deliveryRepository;
        } elseif ($notificationService instanceof AdminNotificationDispatcher) {
            $this->deliveryRepository = $notificationService->getDeliveryRepository();
        } else {
            $this->deliveryRepository = null;
        }

        $this->emailRenderer = $emailRenderer ?? new PaymentSecurityAnomalyEmailRenderer();
    }

    /**
     * Emits an immediate alert when Resurrection Defense intercepts an approved
     * payment webhook targeting a cancelled or concluded reservation.
     *
     * Deduplicated by (reservation_uid, payment_id).
     */
    public function notifyResurrectionDefense(
        Reservation $reservation,
        PaymentDetails $paymentDetails,
        ?DateTimeImmutable $now = null
    ): ?AdminNotificationDispatchResult {
        $effectiveNow = $this->resolveBogotaNow($now);
        $paymentId = trim($paymentDetails->paymentId);
        $dedupeKey = sprintf(
            'resurrection_defense:%s:%s',
            $this->sanitizeKeySegment($reservation->reservationUid),
            $this->sanitizeKeySegment($paymentId !== '' ? $paymentId : 'unknown')
        );

        return $this->safeDispatch(
            eventType: self::EVENT_RESURRECTION_DEFENSE,
            dedupeKey: $dedupeKey,
            subject: $this->emailRenderer->renderResurrectionDefenseSubject($reservation),
            htmlBody: $this->emailRenderer->renderResurrectionDefenseHtml($reservation, $paymentDetails, $effectiveNow),
            ledgerSubject: $this->emailRenderer->renderResurrectionDefenseLedgerSubject($reservation),
            cooldownSeconds: null,
            cooldownDedupePrefix: null,
            now: $effectiveNow
        );
    }

    /**
     * Emits an immediate alert when a Mercado Pago webhook reconciles an
     * external_partial_refund or external_post_stay_refund.
     *
     * Deduplicated by (reservation_uid, payment_id, refunded_amount).
     */
    public function notifyExternalRefund(
        string $refundType,
        Reservation $reservation,
        PaymentDetails $paymentDetails,
        float $refundedAmount,
        float $previousRefundedAmount = 0.0,
        ?DateTimeImmutable $now = null
    ): ?AdminNotificationDispatchResult {
        $effectiveNow = $this->resolveBogotaNow($now);
        $normalizedType = $refundType === self::EVENT_EXTERNAL_POST_STAY_REFUND
            ? self::EVENT_EXTERNAL_POST_STAY_REFUND
            : self::EVENT_EXTERNAL_PARTIAL_REFUND;
        $paymentId = trim($paymentDetails->paymentId);
        $amountKey = number_format(round($refundedAmount, 2), 2, '.', '');

        $dedupeKey = sprintf(
            'external_refund:%s:%s:%s',
            $this->sanitizeKeySegment($reservation->reservationUid),
            $this->sanitizeKeySegment($paymentId !== '' ? $paymentId : 'unknown'),
            $amountKey
        );

        return $this->safeDispatch(
            eventType: $normalizedType,
            dedupeKey: $dedupeKey,
            subject: $this->emailRenderer->renderExternalRefundSubject($normalizedType, $reservation),
            htmlBody: $this->emailRenderer->renderExternalRefundHtml(
                refundType: $normalizedType,
                reservation: $reservation,
                paymentDetails: $paymentDetails,
                refundedAmount: $refundedAmount,
                previousRefundedAmount: $previousRefundedAmount,
                occurredAt: $effectiveNow
            ),
            ledgerSubject: $this->emailRenderer->renderExternalRefundLedgerSubject($normalizedType, $reservation),
            cooldownSeconds: null,
            cooldownDedupePrefix: null,
            now: $effectiveNow
        );
    }

    /**
     * Dispatches a throttled webhook security anomaly alert (at most 1 per anomaly type
     * per rolling hour) including the incident count since the previous alert.
     *
     * Dedupe key: webhook_anomaly:<type>:<YYYY-MM-DD-HH>
     * Rolling cooldown prefix: webhook_anomaly:<type>:
     *
     * @param array<string, mixed> $context
     */
    public function notifyWebhookAnomaly(
        string $anomalyType,
        array $context = [],
        ?int $explicitIncidentCount = null,
        ?DateTimeImmutable $now = null
    ): ?AdminNotificationDispatchResult {
        $effectiveNow = $this->resolveBogotaNow($now);
        $cleanType = $this->normalizeAnomalyType($anomalyType);
        $hourBucket = $effectiveNow->format('Y-m-d-H');
        $hourWindowLabel = $effectiveNow->format('Y-m-d H:00 \C\O\T');

        $dedupeKey = sprintf('webhook_anomaly:%s:%s', $cleanType, $hourBucket);
        $cooldownPrefix = sprintf('webhook_anomaly:%s:', $cleanType);
        $incidentPrefix = sprintf('webhook_incident:%s:', $cleanType);

        $incidentCount = $explicitIncidentCount !== null
            ? max(1, $explicitIncidentCount)
            : $this->resolveWebhookIncidentCount($cooldownPrefix, $incidentPrefix, $effectiveNow);

        $result = $this->safeDispatch(
            eventType: self::EVENT_WEBHOOK_ANOMALY,
            dedupeKey: $dedupeKey,
            subject: $this->emailRenderer->renderWebhookAnomalySubject($cleanType, $incidentCount),
            htmlBody: $this->emailRenderer->renderWebhookAnomalyHtml(
                anomalyType: $cleanType,
                incidentCount: $incidentCount,
                hourWindowLabel: $hourWindowLabel,
                context: $context,
                occurredAt: $effectiveNow
            ),
            ledgerSubject: $this->emailRenderer->renderWebhookAnomalyLedgerSubject($cleanType, $incidentCount),
            cooldownSeconds: $this->webhookCooldownSeconds,
            cooldownDedupePrefix: $cooldownPrefix,
            now: $effectiveNow
        );

        // When throttled (duplicate hour bucket or rolling cooldown active), record an internal
        // PII-free incident marker so the next alert accurately reports the accumulated incident count.
        if (
            $result !== null
            && $result->sentCount === 0
            && ($result->skippedDuplicateCount > 0 || $result->suppressedCount > 0)
        ) {
            $this->safeRecordSuppressedWebhookIncident($cleanType, $hourBucket, $effectiveNow);
        }

        return $result;
    }

    /**
     * Dispatches a throttled alert when repeated failed sign-in attempts lock an Admin User account.
     *
     * Deduplicated per locked user per lockout window: admin_lockout:<user_id>:<locked_until>.
     * Strictly masks the locked account email and omits any password/credential data.
     */
    public function notifyAdminLockout(
        int $userId,
        string $email,
        string $accountRole,
        int $failedAttempts,
        string $lockedUntil,
        string $clientIp = '',
        ?DateTimeImmutable $now = null
    ): ?AdminNotificationDispatchResult {
        $effectiveNow = $this->resolveBogotaNow($now);
        $maskedEmail = PiiMasker::maskEmail($email);
        if ($maskedEmail === null || $maskedEmail === '') {
            $maskedEmail = '****';
        }

        $normalizedWindow = str_replace(' ', 'T', trim($lockedUntil));
        $dedupeKey = sprintf(
            'admin_lockout:%d:%s',
            $userId,
            $this->sanitizeKeySegment($normalizedWindow !== '' ? $normalizedWindow : $effectiveNow->format('Y-m-d\TH:i:s'))
        );

        return $this->safeDispatch(
            eventType: self::EVENT_ADMIN_LOCKOUT,
            dedupeKey: $dedupeKey,
            subject: $this->emailRenderer->renderAdminLockoutSubject($maskedEmail),
            htmlBody: $this->emailRenderer->renderAdminLockoutHtml(
                userId: $userId,
                maskedEmail: $maskedEmail,
                accountRole: $accountRole,
                failedAttempts: $failedAttempts,
                lockedUntil: $lockedUntil,
                clientIp: $clientIp,
                occurredAt: $effectiveNow
            ),
            ledgerSubject: $this->emailRenderer->renderAdminLockoutLedgerSubject($userId),
            cooldownSeconds: null,
            cooldownDedupePrefix: null,
            now: $effectiveNow
        );
    }

    private function resolveWebhookIncidentCount(
        string $cooldownPrefix,
        string $incidentPrefix,
        DateTimeImmutable $effectiveNow
    ): int {
        if ($this->deliveryRepository === null) {
            return 1;
        }

        try {
            $since = $effectiveNow->modify('-' . max(3600, $this->webhookCooldownSeconds) . ' seconds');
            $lastAlert = $this->deliveryRepository->findLatestByDedupeKeyPrefix(
                dedupeKeyPrefix: $cooldownPrefix,
                recipientScope: null,
                statuses: [AdminNotificationDeliveryRepositoryInterface::STATUS_SENT]
            );
            if ($lastAlert !== null && $lastAlert->createdAt !== '') {
                $parsed = DateTimeImmutable::createFromFormat(
                    'Y-m-d H:i:s',
                    $lastAlert->createdAt,
                    new DateTimeZone('America/Bogota')
                );
                if ($parsed instanceof DateTimeImmutable) {
                    $since = $parsed;
                }
            }

            $suppressedSinceLast = $this->deliveryRepository->countRecentDeliveries(
                eventType: AdminNotificationDeliveryRepositoryInterface::EVENT_TYPE_ALERT_STATE,
                since: $since,
                dedupeKeyPrefix: $incidentPrefix,
                statuses: [AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED]
            );

            return 1 + max(0, $suppressedSinceLast);
        } catch (Throwable) {
            return 1;
        }
    }

    private function safeRecordSuppressedWebhookIncident(
        string $cleanType,
        string $hourBucket,
        DateTimeImmutable $effectiveNow
    ): void {
        if ($this->deliveryRepository === null) {
            return;
        }

        try {
            $markerKey = sprintf(
                'webhook_incident:%s:%s:%s',
                $cleanType,
                $hourBucket,
                bin2hex(random_bytes(6))
            );
            $this->deliveryRepository->record(
                dedupeKey: $markerKey,
                recipientScope: 'system',
                category: NotificationCategory::PAYMENT_SECURITY_ANOMALIES,
                eventType: AdminNotificationDeliveryRepositoryInterface::EVENT_TYPE_ALERT_STATE,
                recipientUserId: null,
                recipientEmailMasked: 'system',
                subject: sprintf('Throttled webhook anomaly incident (%s)', $cleanType),
                status: AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
                errorMessage: null,
                createdAt: $effectiveNow
            );
        } catch (Throwable $e) {
            error_log(sprintf(
                '[PaymentSecurityAnomalyAlertService] Failed to record suppressed incident marker type=%s error=%s',
                $cleanType,
                preg_replace('/[\r\n]+/', ' ', $e->getMessage()) ?? $e->getMessage()
            ));
        }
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
                category: NotificationCategory::PAYMENT_SECURITY_ANOMALIES,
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
                '[PaymentSecurityAnomalyAlertService] Alert dispatch failed event=%s dedupe=%s error=%s',
                $eventType,
                $dedupeKey,
                preg_replace('/[\r\n]+/', ' ', $e->getMessage()) ?? $e->getMessage()
            ));

            return null;
        }
    }

    private function resolveBogotaNow(?DateTimeImmutable $now): DateTimeImmutable
    {
        $tz = new DateTimeZone('America/Bogota');

        return ($now ?? $this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
    }

    private function normalizeAnomalyType(string $anomalyType): string
    {
        $lower = strtolower(trim($anomalyType));
        $clean = preg_replace('/[^a-z0-9_]+/', '_', $lower) ?? 'unknown';
        $trimmed = trim($clean, '_');

        return $trimmed !== '' ? $trimmed : 'unknown';
    }

    private function sanitizeKeySegment(string $segment): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._:-]+/', '_', trim($segment)) ?? '';

        return $clean !== '' ? $clean : 'unknown';
    }
}
