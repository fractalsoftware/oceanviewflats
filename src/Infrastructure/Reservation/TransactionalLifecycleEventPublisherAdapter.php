<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Reservation;

use Throwable;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillmentInterface;
use OceanViewFlats\Domain\Fulfillment\CancellationEmailRendererInterface;
use OceanViewFlats\Domain\Fulfillment\DirectHoldEmailRenderer;
use OceanViewFlats\Domain\Fulfillment\DirectHoldEmailRendererInterface;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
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
        ?array $translations = null
    ) {
        $this->translations = $translations ?? PathResolver::loadTranslations();
        $this->directHoldRenderer = $directHoldRenderer ?? new DirectHoldEmailRenderer($this->translations);
        $this->pendingPaymentRenderer = $pendingPaymentRenderer ?? new PendingPaymentEmailRenderer($this->translations);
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
        try {
            if ($event->sendConfirmationEmail && $this->bookingFulfillment !== null) {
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
            }
        } catch (Throwable) {
            // Best effort post-commit notification resilience
        }
    }

    /**
     * @inheritDoc
     */
    public function publishCancelled(ReservationCancelledEvent $event): void
    {
        if (!$event->cancellationResult->emailSent) {
            return;
        }

        $trigger = match ($event->actorContext->source) {
            'webhook' => 'mercadopago_webhook',
            'admin' => 'admin_cancellation',
            default => $event->actorContext->source,
        };

        $this->dispatchGuestCancellationNotice(
            reservation: $event->reservation,
            refundAmount: $event->cancellationResult->refundAmountCop,
            policyRetention: $event->cancellationResult->policyRetentionCop,
            trigger: $trigger,
            actorContext: $event->actorContext
        );
    }

    /**
     * @inheritDoc
     */
    public function publishCancellationSettlementAdjusted(CancellationSettlementAdjustedEvent $event): void
    {
        if (!$event->adjustmentResult->emailSent) {
            return;
        }

        $this->dispatchGuestCancellationNotice(
            reservation: $event->reservation,
            refundAmount: $event->adjustmentResult->newRefundedAmountCop,
            policyRetention: $event->adjustmentResult->newPolicyRetentionCop,
            trigger: 'cancellation_settlement_adjustment',
            actorContext: $event->actorContext
        );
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
                }
            } catch (Throwable $e) {
                $this->auditPort?->record(
                    action: 'email_delivery_failed',
                    entityType: 'reservation',
                    entityId: $reservation->reservationUid,
                    payloadBefore: null,
                    payloadAfter: [
                        'recipient' => $maskedRecipient,
                        'error' => $e->getMessage(),
                        'trigger' => $trigger,
                    ],
                    actor: $actorContext
                );
            }
        } catch (Throwable) {
            // Best effort post-commit notification resilience
        }
    }

    /**
     * @inheritDoc
     */
    public function publishHoldCreated(DirectHoldCreatedEvent $event): void
    {
        try {
            if (!$event->sendHoldEmail || $this->emailSender === null) {
                return;
            }

            $reservation = $event->reservation;
            $htmlMessage = $this->directHoldRenderer->renderHoldEmailHtml($reservation, $event->quote);

            $subjectHost = $this->directHoldRenderer->renderHostSubject($reservation);
            $this->emailSender->send($this->hostNotificationEmail, $subjectHost, $htmlMessage);

            $subjectGuest = $this->directHoldRenderer->renderGuestSubject($reservation);
            $this->emailSender->send($reservation->guestEmail, $subjectGuest, $htmlMessage);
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
            if ($this->emailSender === null) {
                return;
            }

            $reservation = $event->reservation;
            $lang = $reservation->lang;
            $htmlMessage = $this->pendingPaymentRenderer->renderPendingEmailHtml(
                $reservation,
                $event->quote,
                $event->gatewayResult
            );

            $subjectHost = sprintf(
                'BOOKING INQUIRY: Prop %s (%s) - [%s]',
                $reservation->propertyId,
                $reservation->guestName,
                strtoupper($lang)
            );
            $this->emailSender->send($this->hostNotificationEmail, $subjectHost, $htmlMessage);

            $guestSubjectTpl = 'Your Booking Inquiry for OceanViewFlats %s';
            if (isset($this->translations[$lang]['booking']['email_subject_guest']) && is_string($this->translations[$lang]['booking']['email_subject_guest'])) {
                $guestSubjectTpl = $this->translations[$lang]['booking']['email_subject_guest'];
            } elseif (isset($this->translations['en']['booking']['email_subject_guest']) && is_string($this->translations['en']['booking']['email_subject_guest'])) {
                $guestSubjectTpl = $this->translations['en']['booking']['email_subject_guest'];
            }
            $subjectGuest = sprintf($guestSubjectTpl, $reservation->propertyId);
            $this->emailSender->send($reservation->guestEmail, $subjectGuest, $htmlMessage);
        } catch (Throwable) {
            // Best effort post-commit notification resilience
        }
    }
}
