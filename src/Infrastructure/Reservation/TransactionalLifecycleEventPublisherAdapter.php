<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Reservation;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillmentInterface;
use OceanViewFlats\Domain\Fulfillment\CancellationEmailRendererInterface;
use OceanViewFlats\Domain\Fulfillment\DirectHoldEmailRenderer;
use OceanViewFlats\Domain\Fulfillment\DirectHoldEmailRendererInterface;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Notifications\FulfillmentAlertEmailRenderer;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Payment\PendingPaymentEmailRenderer;
use OceanViewFlats\Domain\Payment\PendingPaymentEmailRendererInterface;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\Event\CancellationSettlementAdjustedEvent;
use OceanViewFlats\Domain\Reservation\Event\DirectHoldCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\PendingPaymentCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationCancelledEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationConfirmedEvent;
use OceanViewFlats\Domain\Reservation\Port\AuditPort;
use OceanViewFlats\Domain\Reservation\Port\LifecycleEventPublisherPort;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Security\PiiMasker;
use OceanViewFlats\Domain\Support\PathResolver;

/**
 * Production transactional lifecycle event publisher adapter.
 * Dispatches confirmation emails via booking fulfillment, cancellation notices,
 * direct hold receipts, and pending-payment instructions via email sender.
 */
final class TransactionalLifecycleEventPublisherAdapter implements LifecycleEventPublisherPort
{
    private readonly DirectHoldEmailRendererInterface $directHoldRenderer;
    private readonly PendingPaymentEmailRendererInterface $pendingPaymentRenderer;
    private readonly FulfillmentAlertEmailRenderer $alertRenderer;
    private readonly string $hostNotificationEmail;
    /**
     * @var array<string, array<string, mixed>>
     */
    private readonly array $translations;

    /**
     * @param array<string, array<string, mixed>>|null $translations
     */
    public function __construct(
        private readonly ?CancellationEmailRendererInterface $cancellationRenderer = null,
        private readonly ?EmailSenderInterface $emailSender = null,
        private readonly ?BookingFulfillmentInterface $bookingFulfillment = null,
        private readonly ?AuditPort $auditPort = null,
        ?DirectHoldEmailRendererInterface $directHoldRenderer = null,
        ?PendingPaymentEmailRendererInterface $pendingPaymentRenderer = null,
        ?string $hostNotificationEmail = null,
        ?array $translations = null,
        private readonly ?AdminNotificationServiceInterface $notificationService = null,
        ?FulfillmentAlertEmailRenderer $alertRenderer = null,
        private readonly ?DateTimeImmutable $now = null
    ) {
        $this->translations = $translations ?? PathResolver::loadTranslations();
        $this->directHoldRenderer = $directHoldRenderer ?? new DirectHoldEmailRenderer($this->translations);
        $this->pendingPaymentRenderer = $pendingPaymentRenderer ?? new PendingPaymentEmailRenderer($this->translations);
        $this->alertRenderer = $alertRenderer ?? new FulfillmentAlertEmailRenderer();
        $this->hostNotificationEmail = $hostNotificationEmail
            ?? (defined('RECIPIENT_EMAIL') && is_string(RECIPIENT_EMAIL) && trim(RECIPIENT_EMAIL) !== ''
                ? trim(RECIPIENT_EMAIL)
                : 'rentals@oceanviewflats.com');
    }

    /**
     * @inheritDoc
     */
    public function publishConfirmed(ReservationConfirmedEvent $event): void
    {
        if (!$event->sendConfirmationEmail || $this->bookingFulfillment === null) {
            return;
        }

        try {
            $reservation = $event->reservation->registryCompleted
                ? $event->reservation
                : $event->reservation->withDoorCode(null);

            $extra = array_filter([
                'payment_id' => $reservation->mercadopagoPaymentId,
                'payment_status' => $reservation->paymentStatus,
            ], static fn(?string $v): bool => $v !== null);

            $result = $this->bookingFulfillment->fulfillConfirmation($reservation, $extra);
            if (!$result->isSuccess() && $this->auditPort !== null) {
                $this->auditPort->record(
                    action: 'booking_fulfillment_failed',
                    entityType: 'reservation',
                    entityId: $reservation->reservationUid,
                    payloadBefore: null,
                    payloadAfter: [
                        'errors' => $result->errors,
                        'guest_email_sent' => $result->isGuestEmailSent,
                        'host_email_sent' => $result->isHostEmailSent,
                    ],
                    actor: $event->actorContext
                );
            }

            // Trigger immediate operational alert strictly on guest-facing email failure (never on host-only failure to prevent recursion)
            if (!$result->isGuestEmailSent) {
                $failureReason = !empty($result->errors)
                    ? implode('; ', $result->errors)
                    : 'Failed to dispatch Reservation Confirmation email to Primary Guest.';
                $this->dispatchEmailDeliveryFailureAlert(
                    reservation: $reservation,
                    stage: FulfillmentAlertEmailRenderer::STAGE_CONFIRMATION,
                    eventType: 'booking_fulfillment_failed',
                    failureReason: $failureReason
                );
            }
        } catch (Throwable $e) {
            // Best effort post-commit notification resilience
            $failureReason = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
            try {
                $this->auditPort?->record(
                    action: 'booking_fulfillment_failed',
                    entityType: 'reservation',
                    entityId: $event->reservation->reservationUid,
                    payloadBefore: null,
                    payloadAfter: [
                        'errors' => [$failureReason],
                        'guest_email_sent' => false,
                        'host_email_sent' => false,
                    ],
                    actor: $event->actorContext
                );
            } catch (Throwable) {
            }

            $this->dispatchEmailDeliveryFailureAlert(
                reservation: $event->reservation,
                stage: FulfillmentAlertEmailRenderer::STAGE_CONFIRMATION,
                eventType: 'booking_fulfillment_failed',
                failureReason: $failureReason
            );
        }
    }

    /**
     * @inheritDoc
     */
    public function publishCancelled(ReservationCancelledEvent $event): void
    {
        $trigger = match ($event->actorContext->source) {
            'webhook' => 'mercadopago_webhook',
            'admin' => 'admin_cancellation',
            default => $event->actorContext->source,
        };

        if ($event->cancellationResult->emailSent) {
            $this->dispatchGuestCancellationNotice(
                reservation: $event->reservation,
                refundAmount: $event->cancellationResult->refundAmountCop,
                policyRetention: $event->cancellationResult->policyRetentionCop,
                trigger: $trigger,
                actorContext: $event->actorContext
            );
        }

        $this->dispatchHostCancellationNotice(
            reservation: $event->reservation,
            refundAmount: $event->cancellationResult->refundAmountCop,
            policyRetention: $event->cancellationResult->policyRetentionCop,
            reason: $event->reason,
            eventType: 'reservation_cancelled',
            dedupeKey: sprintf(
                'host_cancellation:%s:%s',
                $event->reservation->reservationUid,
                number_format($event->cancellationResult->refundAmountCop, 2, '.', '')
            ),
            isSettlementAdjustment: false
        );
    }

    /**
     * @inheritDoc
     */
    public function publishCancellationSettlementAdjusted(CancellationSettlementAdjustedEvent $event): void
    {
        if ($event->adjustmentResult->emailSent) {
            $this->dispatchGuestCancellationNotice(
                reservation: $event->reservation,
                refundAmount: $event->adjustmentResult->newRefundedAmountCop,
                policyRetention: $event->adjustmentResult->newPolicyRetentionCop,
                trigger: 'cancellation_settlement_adjustment',
                actorContext: $event->actorContext
            );
        }

        $auditSuffix = $event->adjustmentResult->auditLogId !== null
            ? 'audit_' . $event->adjustmentResult->auditLogId
            : ($event->reservation->paymentStatus ?? 'adj');

        $reason = $event->reason !== ''
            ? 'Settlement Adjustment: ' . $event->reason
            : 'Cancellation Settlement Adjusted';

        $this->dispatchHostCancellationNotice(
            reservation: $event->reservation,
            refundAmount: $event->adjustmentResult->newRefundedAmountCop,
            policyRetention: $event->adjustmentResult->newPolicyRetentionCop,
            reason: $reason,
            eventType: 'cancellation_settlement_adjusted',
            dedupeKey: sprintf(
                'host_settlement_adjusted:%s:%s:%s',
                $event->reservation->reservationUid,
                number_format($event->adjustmentResult->newRefundedAmountCop, 2, '.', ''),
                $auditSuffix
            ),
            isSettlementAdjustment: true
        );
    }

    private function dispatchHostCancellationNotice(
        Reservation $reservation,
        float $refundAmount,
        float $policyRetention,
        string $reason,
        string $eventType,
        string $dedupeKey,
        bool $isSettlementAdjustment
    ): void {
        try {
            if ($this->cancellationRenderer === null) {
                return;
            }

            $subject = $this->cancellationRenderer->renderHostSubject($reservation, $isSettlementAdjustment);
            $htmlBody = $this->cancellationRenderer->renderHostNotificationHtml(
                $reservation,
                $refundAmount,
                $policyRetention,
                $reason
            );
            $ledgerSubject = $isSettlementAdjustment
                ? sprintf('Cancellation Settlement Adjusted: Prop %s (%s)', $reservation->propertyId, $reservation->reservationUid)
                : sprintf('Reservation Cancelled: Prop %s (%s)', $reservation->propertyId, $reservation->reservationUid);

            if ($this->notificationService !== null) {
                $this->notificationService->dispatch(
                    category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
                    eventType: $eventType,
                    dedupeKey: $dedupeKey,
                    subject: $subject,
                    htmlBody: $htmlBody,
                    ledgerSubject: $ledgerSubject
                );
            } elseif ($this->emailSender !== null) {
                $this->emailSender->send($this->hostNotificationEmail, $subject, $htmlBody);
            }
        } catch (Throwable) {
            // Best effort post-commit notification resilience
        }
    }

    private function dispatchGuestCancellationNotice(
        Reservation $reservation,
        float $refundAmount,
        float $policyRetention,
        string $trigger,
        ActorContext $actorContext
    ): void {
        try {
            if ($this->cancellationRenderer === null || $this->emailSender === null) {
                return;
            }

            $maskedRecipient = PiiMasker::maskEmail($reservation->guestEmail);
            $stage = $trigger === 'cancellation_settlement_adjustment'
                ? FulfillmentAlertEmailRenderer::STAGE_CANCELLATION_SETTLEMENT_ADJUSTMENT
                : FulfillmentAlertEmailRenderer::STAGE_CANCELLATION;

            try {
                $subject = $this->cancellationRenderer->renderGuestSubject($reservation);
                $htmlBody = $this->cancellationRenderer->renderGuestCancellationHtml(
                    $reservation,
                    $refundAmount,
                    $policyRetention
                );

                $sent = $this->emailSender->send($reservation->guestEmail, $subject, $htmlBody);
                if ($sent) {
                    $this->auditPort?->record(
                        action: 'cancellation_email_sent',
                        entityType: 'reservation',
                        entityId: $reservation->reservationUid,
                        payloadBefore: null,
                        payloadAfter: [
                            'recipient' => $maskedRecipient,
                            'refund_amount' => $refundAmount,
                            'policy_retention' => $policyRetention,
                            'trigger' => $trigger,
                        ],
                        actor: $actorContext
                    );
                } else {
                    $this->auditPort?->record(
                        action: 'email_delivery_failed',
                        entityType: 'reservation',
                        entityId: $reservation->reservationUid,
                        payloadBefore: null,
                        payloadAfter: [
                            'recipient' => $maskedRecipient,
                            'error' => 'Email sender returned false',
                            'trigger' => $trigger,
                        ],
                        actor: $actorContext
                    );
                    $this->dispatchEmailDeliveryFailureAlert(
                        reservation: $reservation,
                        stage: $stage,
                        eventType: 'email_delivery_failed',
                        failureReason: 'Email sender returned false'
                    );
                }
            } catch (Throwable $e) {
                $failureReason = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
                $this->auditPort?->record(
                    action: 'email_delivery_failed',
                    entityType: 'reservation',
                    entityId: $reservation->reservationUid,
                    payloadBefore: null,
                    payloadAfter: [
                        'recipient' => $maskedRecipient,
                        'error' => $failureReason,
                        'trigger' => $trigger,
                    ],
                    actor: $actorContext
                );
                $this->dispatchEmailDeliveryFailureAlert(
                    reservation: $reservation,
                    stage: $stage,
                    eventType: 'email_delivery_failed',
                    failureReason: $failureReason
                );
            }
        } catch (Throwable) {
            // Best effort post-commit notification resilience
        }
    }

    /**
     * Dispatches a deduplicated immediate operational alert when a guest-facing transactional email fails (ADR 0017).
     * Never throws and never recurses if alert delivery itself fails.
     */
    private function dispatchEmailDeliveryFailureAlert(
        Reservation $reservation,
        string $stage,
        string $eventType,
        string $failureReason
    ): void {
        if ($this->notificationService === null) {
            return;
        }

        try {
            $effectiveNow = ($this->now ?? new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))
                ->setTimezone(new DateTimeZone('America/Bogota'));
            $dedupeKey = sprintf(
                'email_fulfillment_failed:%s:%s:%s',
                $reservation->reservationUid,
                $stage,
                $effectiveNow->format('Y-m-d')
            );

            $this->notificationService->dispatch(
                category: NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS,
                eventType: $eventType,
                dedupeKey: $dedupeKey,
                subject: $this->alertRenderer->renderEmailFailureSubject(
                    propertyId: $reservation->propertyId,
                    reservationUid: $reservation->reservationUid,
                    stage: $stage
                ),
                htmlBody: $this->alertRenderer->renderEmailFailureHtml(
                    reservation: $reservation,
                    stage: $stage,
                    eventType: $eventType,
                    failureReason: $failureReason,
                    occurredAt: $effectiveNow
                ),
                ledgerSubject: $this->alertRenderer->renderEmailFailureLedgerSubject(
                    propertyId: $reservation->propertyId,
                    reservationUid: $reservation->reservationUid,
                    stage: $stage
                ),
                now: $effectiveNow
            );
        } catch (Throwable $e) {
            error_log(sprintf(
                '[TransactionalLifecycleEventPublisherAdapter] Failed to dispatch email delivery failure alert for %s: %s',
                $reservation->reservationUid,
                preg_replace('/[\r\n]+/', ' ', $e->getMessage()) ?? $e->getMessage()
            ));
        }
    }

    /**
     * @inheritDoc
     */
    public function publishHoldCreated(DirectHoldCreatedEvent $event): void
    {
        try {
            if (!$event->sendHoldEmail) {
                return;
            }

            $reservation = $event->reservation;
            $subjectHost = $this->directHoldRenderer->renderHostSubject($reservation);
            $hostHtml = $this->directHoldRenderer->renderHostNotificationHtml($reservation, $event->quote);

            if ($this->notificationService !== null) {
                $this->notificationService->dispatch(
                    category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
                    eventType: 'direct_hold_created',
                    dedupeKey: 'host_direct_hold:' . $reservation->reservationUid,
                    subject: $subjectHost,
                    htmlBody: $hostHtml,
                    ledgerSubject: sprintf(
                        'Direct Reservation Hold: Prop %s (%s)',
                        $reservation->propertyId,
                        $reservation->reservationUid
                    )
                );
            } elseif ($this->emailSender !== null) {
                $this->emailSender->send($this->hostNotificationEmail, $subjectHost, $hostHtml);
            }

            if ($this->emailSender !== null) {
                $guestHtml = $this->directHoldRenderer->renderHoldEmailHtml($reservation, $event->quote);
                $subjectGuest = $this->directHoldRenderer->renderGuestSubject($reservation);
                $this->emailSender->send($reservation->guestEmail, $subjectGuest, $guestHtml);
            }
        } catch (Throwable) {
            // Best effort post-commit notification resilience
        }
    }

    /**
     * @inheritDoc
     */
    public function publishPendingPayment(PendingPaymentCreatedEvent $event): void
    {
        try {
            $reservation = $event->reservation;
            $lang = $reservation->lang;

            $subjectHost = $this->pendingPaymentRenderer->renderHostSubject($reservation);
            $hostHtml = $this->pendingPaymentRenderer->renderHostNotificationHtml(
                $reservation,
                $event->quote,
                $event->gatewayResult
            );
            $paymentIdPart = $event->gatewayResult->paymentId !== null && $event->gatewayResult->paymentId !== ''
                ? ':' . $event->gatewayResult->paymentId
                : '';

            if ($this->notificationService !== null) {
                $this->notificationService->dispatch(
                    category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
                    eventType: 'pending_payment_created',
                    dedupeKey: 'host_pending_payment:' . $reservation->reservationUid . $paymentIdPart,
                    subject: $subjectHost,
                    htmlBody: $hostHtml,
                    ledgerSubject: sprintf(
                        'Pending Reservation Hold: Prop %s (%s)',
                        $reservation->propertyId,
                        $reservation->reservationUid
                    )
                );
            } elseif ($this->emailSender !== null) {
                $this->emailSender->send($this->hostNotificationEmail, $subjectHost, $hostHtml);
            }

            if ($this->emailSender !== null) {
                $guestHtml = $this->pendingPaymentRenderer->renderPendingEmailHtml(
                    $reservation,
                    $event->quote,
                    $event->gatewayResult
                );

                $guestSubjectTpl = 'Your Booking Inquiry for OceanViewFlats %s';
                if (isset($this->translations[$lang]['booking']['email_subject_guest']) && is_string($this->translations[$lang]['booking']['email_subject_guest'])) {
                    $guestSubjectTpl = $this->translations[$lang]['booking']['email_subject_guest'];
                } elseif (isset($this->translations['en']['booking']['email_subject_guest']) && is_string($this->translations['en']['booking']['email_subject_guest'])) {
                    $guestSubjectTpl = $this->translations['en']['booking']['email_subject_guest'];
                }
                $subjectGuest = sprintf($guestSubjectTpl, $reservation->propertyId);
                $this->emailSender->send($reservation->guestEmail, $subjectGuest, $guestHtml);
            }
        } catch (Throwable) {
            // Best effort post-commit notification resilience
        }
    }
}
