<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OceanViewFlats\Domain\Access\DoorCodeGenerator;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Notifications\PaymentSecurityAnomalyAlertService;
use OceanViewFlats\Domain\Payment\BookingPaymentRequest;
use OceanViewFlats\Domain\Payment\BookingPaymentResult;
use OceanViewFlats\Domain\Payment\PaymentDetails;
use OceanViewFlats\Domain\Payment\PaymentGatewayException;
use OceanViewFlats\Domain\Payment\PaymentGatewayInterface;
use OceanViewFlats\Domain\Payment\PaymentIntent;
use OceanViewFlats\Domain\Payment\RefundLineItem;
use OceanViewFlats\Domain\Payment\WebhookSettlementResult;
use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Quote\QuoteEngine;
use OceanViewFlats\Domain\Quote\QuoteEngineInterface;
use OceanViewFlats\Domain\Reservation\Event\CancellationSettlementAdjustedEvent;
use OceanViewFlats\Domain\Reservation\Event\DirectHoldCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\PendingPaymentCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationCancelledEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationConfirmedEvent;
use OceanViewFlats\Domain\Reservation\Port\AuditPort;
use OceanViewFlats\Domain\Reservation\Port\LifecycleEventPublisherPort;
use OceanViewFlats\Domain\Reservation\Port\ReservationPersistencePort;
use OceanViewFlats\Domain\Support\PathResolver;
use OceanViewFlats\Domain\Support\PublicUrlBuilder;
use Throwable;

/**
 * Authoritative, deep Reservation Lifecycle Engine domain module.
 * Enforces calendar availability, dynamic hold windows, seasonal minimum stays,
 * two-step Direct Reservation checkout settlement, asynchronous webhook reconciliation,
 * channel block absorption (ADR 0007), pre-transaction gateway refund dispatch (ADR 0011),
 * resurrection defense against cancelled/concluded bookings (ADR 0009),
 * and statutory access credential withholding (ADR 0001).
 */
final class ReservationLifecycleEngine implements ReservationLifecycleEngineInterface
{
    private readonly ReservationLedgerInterface $ledger;
    private readonly QuoteEngineInterface $quoteEngine;
    private readonly ?PaymentSecurityAnomalyAlertService $anomalyAlertService;
    /**
     * @var array<string, array<string, mixed>>
     */
    private readonly array $translations;

    /**
     * @param array<string, array<string, mixed>>|null $translations
     */
    public function __construct(
        private readonly ReservationPersistencePort $persistencePort,
        private readonly PaymentGatewayInterface $paymentGateway,
        private readonly LifecycleEventPublisherPort $eventPublisherPort,
        private readonly AuditPort $auditPort,
        ?ReservationLedgerInterface $ledger = null,
        ?QuoteEngineInterface $quoteEngine = null,
        private readonly string $publicSiteUrl = PublicUrlBuilder::DEFAULT_PUBLIC_SITE_URL,
        ?array $translations = null,
        ?AdminNotificationServiceInterface $notificationService = null,
        private readonly ?DateTimeImmutable $now = null
    ) {
        $this->ledger = $ledger ?? ReservationLedger::createDefault();
        $this->quoteEngine = $quoteEngine ?? QuoteEngine::createDefault();
        $this->translations = $translations ?? PathResolver::loadTranslations();
        $this->anomalyAlertService = $notificationService !== null
            ? new PaymentSecurityAnomalyAlertService($notificationService, now: $this->now)
            : null;
    }

    /**
     * @inheritDoc
     */
    public function holdDirect(DirectHoldRequest $request): DirectHoldResult
    {
        $this->validateDates($request->checkIn, $request->checkOut);

        // 1. Authoritative Quote & seasonal minimum stay validation (ADR 0004)
        $quote = $this->quoteEngine->quote($request->propertyId, $request->checkIn, $request->checkOut);
        if (!$quote->isValid()) {
            throw ReservationValidationException::minimumStayViolated(
                $quote->minimumStayRequired(),
                $quote->nightsCount()
            );
        }

        // 2. Calendar availability check (ADR 0002 & ADR 0003)
        $conflicts = $this->ledger->getConflictReasons($request->propertyId, $request->checkIn, $request->checkOut);
        if (count($conflicts) > 0) {
            throw ReservationConflictException::forDates(
                $request->propertyId,
                $request->checkIn,
                $request->checkOut,
                implode('; ', $conflicts)
            );
        }

        // 3. Compute hold duration and expiration (ADR 0003)
        $tz = new DateTimeZone('America/Bogota');
        $now = ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $payment = $request->payment;
        $paymentMethodId = $payment !== null ? $payment->paymentMethodId : $request->paymentMethodId;
        $mercadopagoPreferenceId = $payment?->mercadopagoPreferenceId;
        $mercadopagoPaymentId = $payment?->mercadopagoPaymentId;
        $paymentStatus = $payment?->paymentStatus;
        $paymentDetail = $payment?->paymentDetail;

        $isEfecty = $paymentMethodId !== null && strtolower($paymentMethodId) === 'efecty';

        if ($isEfecty) {
            $holdExpiresAt = $now->modify('+' . Reservation::DEFAULT_VOUCHER_HOLD_HOURS . ' hours');
        } else {
            $minutes = $request->customHoldMinutes ?? Reservation::DEFAULT_STANDARD_HOLD_MINUTES;
            $holdExpiresAt = $now->modify('+' . $minutes . ' minutes');
        }

        $uid = $request->reservationUid ?? ('ovf_' . bin2hex(random_bytes(6)));
        $doorCode = DoorCodeGenerator::generateRandom();

        $reservation = Reservation::create(
            reservationUid: $uid,
            propertyId: $request->propertyId,
            guestName: $request->primaryGuest->name,
            guestEmail: $request->primaryGuest->email,
            guestPhone: $request->primaryGuest->phone,
            checkIn: $request->checkIn,
            checkOut: $request->checkOut,
            totalPrice: $quote->totalCop(),
            status: ReservationStatus::PENDING_PAYMENT,
            paymentMethodId: $paymentMethodId,
            mercadopagoPreferenceId: $mercadopagoPreferenceId,
            mercadopagoPaymentId: $mercadopagoPaymentId,
            paymentStatus: $paymentStatus,
            paymentDetail: $paymentDetail,
            lang: $request->primaryGuest->lang,
            createdAt: $now,
            registryCompleted: false,
            doorCode: $doorCode,
            source: 'web',
            notes: $request->notes,
            privacyPolicyVersion: $request->privacyPolicyVersion,
            privacyConsentAt: $request->privacyConsentAt,
            privacyConsentIp: $request->privacyConsentIp ?? ($request->privacyPolicyVersion !== null ? $request->actor?->ipAddress : null)
        );

        // 4. Concurrency-safe atomic hold persistence
        $persisted = $this->persistencePort->holdAtomic($reservation, $now);

        // 5. Immutable audit logging
        $actor = $request->actor ?? ActorContext::guest();
        $this->auditPort->record(
            action: 'direct_hold_created',
            entityType: 'reservation',
            entityId: $persisted->reservationUid,
            payloadBefore: null,
            payloadAfter: [
                'property_id' => $persisted->propertyId,
                'check_in' => $persisted->checkIn,
                'check_out' => $persisted->checkOut,
                'total_price' => $persisted->totalPrice,
                'payment_method_id' => $persisted->paymentMethodId,
                'mercadopago_payment_id' => $persisted->mercadopagoPaymentId,
                'payment_status' => $persisted->paymentStatus,
                'hold_expires_at' => $holdExpiresAt->format('c'),
            ],
            actor: $actor
        );

        // 6. Post-commit hold receipt notification
        if ($request->sendHoldEmail) {
            $this->eventPublisherPort->publishHoldCreated(
                new DirectHoldCreatedEvent(
                    reservation: $persisted,
                    quote: $quote,
                    actorContext: $actor,
                    sendHoldEmail: true
                )
            );
        }

        return new DirectHoldResult(
            reservation: $persisted,
            quote: $quote,
            holdExpiresAt: $holdExpiresAt
        );
    }

    /**
     * @inheritDoc
     */
    public function confirmOrRecord(ReservationDraft $draft): ReservationResult
    {
        $this->validateDates($draft->checkIn, $draft->checkOut);

        // 1. Existing reservation retrieval & Resurrection Defense (ADR 0009 & ADR 0011)
        $existing = null;
        if ($draft->reservationUid !== null) {
            $existing = $this->persistencePort->getReservation($draft->reservationUid);
            if ($existing !== null) {
                if ($existing->status === ReservationStatus::CANCELLED) {
                    throw InvalidReservationStateException::resurrectionRejected(
                        $existing->reservationUid,
                        'cancelled',
                        'confirm'
                    );
                }
                if ($existing->isConcluded()) {
                    throw InvalidReservationStateException::resurrectionRejected(
                        $existing->reservationUid,
                        'concluded',
                        'confirm'
                    );
                }
            }
        }

        // 2. Authoritative Quote Calculation and Price Resolution
        $quote = null;
        if ($draft->isDirect()) {
            if ($existing === null) {
                $quote = $this->quoteEngine->quote($draft->propertyId, $draft->checkIn, $draft->checkOut);
                if (!$quote->isValid()) {
                    throw ReservationValidationException::minimumStayViolated(
                        $quote->minimumStayRequired(),
                        $quote->nightsCount()
                    );
                }
                $totalPrice = $draft->totalPrice ?? $quote->totalCop();
            } else {
                $totalPrice = $draft->totalPrice ?? $existing->totalPrice;
                try {
                    $quote = $this->quoteEngine->quote($draft->propertyId, $draft->checkIn, $draft->checkOut);
                } catch (\Throwable) {
                    $quote = null;
                }
            }
        } elseif ($draft->totalPrice !== null) {
            $totalPrice = $draft->totalPrice;
        } else {
            try {
                $quote = $this->quoteEngine->quote($draft->propertyId, $draft->checkIn, $draft->checkOut);
                $totalPrice = $quote->totalCop();
            } catch (\Throwable) {
                $totalPrice = 0.0;
            }
        }

        // 3. Channel Block Absorption and Calendar Availability Check (ADR 0007)
        $wasChannelBlockAbsorbed = false;
        $absorbedChannelBlockUid = null;
        $absorbingSource = $draft->isAirbnb() ? 'airbnb' : null;

        if ($existing === null) {
            if ($draft->isAirbnb()) {
                if ($draft->channelBlockUid !== null) {
                    $wasChannelBlockAbsorbed = true;
                    $absorbedChannelBlockUid = $draft->channelBlockUid;
                } else {
                    $channelConflict = $this->ledger->findChannelConflict(
                        $draft->propertyId,
                        $draft->checkIn,
                        $draft->checkOut,
                        absorbingSource: null
                    );
                    if ($channelConflict !== null && strtolower($channelConflict->source) === 'airbnb') {
                        $wasChannelBlockAbsorbed = true;
                        $absorbedChannelBlockUid = $channelConflict->summary;
                    }
                }
            }

            if (!$this->ledger->isAvailable($draft->propertyId, $draft->checkIn, $draft->checkOut, null, $absorbingSource)) {
                $conflicts = $this->ledger->getConflictReasons(
                    propertyId: $draft->propertyId,
                    checkIn: $draft->checkIn,
                    checkOut: $draft->checkOut,
                    absorbingSource: $absorbingSource
                );
                throw ReservationConflictException::forDates(
                    $draft->propertyId,
                    $draft->checkIn,
                    $draft->checkOut,
                    !empty($conflicts) ? implode('; ', $conflicts) : 'with an existing reservation or channel block.'
                );
            }
        } else {
            // Disregard self-conflict when transitioning an existing reservation
            $otherConflict = $this->ledger->findReservationConflict(
                propertyId: $draft->propertyId,
                checkIn: $draft->checkIn,
                checkOut: $draft->checkOut,
                excludeReservationUid: $existing->reservationUid
            );
            if ($otherConflict !== null) {
                throw ReservationConflictException::forDates(
                    $draft->propertyId,
                    $draft->checkIn,
                    $draft->checkOut,
                    sprintf('Dates overlap active direct reservation %s (%s to %s)', $otherConflict->reservationUid, $otherConflict->checkIn, $otherConflict->checkOut)
                );
            }
        }

        // 4. UID and Smart Lock Access PIN Generation (ADR 0001)
        if ($draft->reservationUid !== null) {
            $uid = $draft->reservationUid;
        } elseif ($draft->isAirbnb()) {
            $uid = 'res-abnb-' . bin2hex(random_bytes(4));
        } elseif ($draft->isManual()) {
            $uid = 'res-man-' . bin2hex(random_bytes(6));
        } else {
            $uid = 'ovf_' . bin2hex(random_bytes(6));
        }

        $doorCode = $existing->doorCode ?? DoorCodeGenerator::generateRandom();
        $registryCompleted = $draft->preMarkRegistry || ($existing->registryCompleted ?? false);
        $registryCompletedAt = $registryCompleted ? ($existing->registryCompletedAt ?? new DateTimeImmutable()) : null;

        $tz = new DateTimeZone('America/Bogota');
        $now = ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $payment = $draft->payment ?? DraftPaymentDetails::empty();

        $maxGuests = $draft->maxGuests !== Reservation::DEFAULT_MAX_GUESTS
            ? $draft->maxGuests
            : ($existing->maxGuests ?? $draft->maxGuests);

        $reservation = Reservation::create(
            reservationUid: $uid,
            propertyId: $draft->propertyId,
            guestName: $draft->primaryGuest->name,
            guestEmail: $draft->primaryGuest->email,
            guestPhone: $draft->primaryGuest->phone,
            checkIn: $draft->checkIn,
            checkOut: $draft->checkOut,
            totalPrice: $totalPrice,
            status: ReservationStatus::CONFIRMED,
            paymentMethodId: $payment->paymentMethodId ?? $existing?->paymentMethodId,
            id: $existing?->id,
            mercadopagoPreferenceId: $payment->mercadopagoPreferenceId ?? $existing?->mercadopagoPreferenceId,
            mercadopagoPaymentId: $payment->mercadopagoPaymentId ?? $existing?->mercadopagoPaymentId,
            paymentStatus: $payment->paymentStatus ?? $existing->paymentStatus ?? 'approved',
            paymentDetail: $payment->paymentDetail ?? $existing?->paymentDetail,
            lang: $draft->primaryGuest->lang,
            createdAt: $existing->createdAt ?? $now,
            updatedAt: $now,
            registryCompleted: $registryCompleted,
            registryCompletedAt: $registryCompletedAt,
            doorCode: $doorCode,
            source: $draft->source,
            notes: $draft->notes ?? $existing?->notes,
            refundedAmount: $existing->refundedAmount ?? 0.0,
            externalConfirmationCode: $draft->externalConfirmationCode ?? $existing?->externalConfirmationCode,
            channelBlockUid: $absorbedChannelBlockUid ?? $draft->channelBlockUid ?? $existing?->channelBlockUid,
            maxGuests: $maxGuests,
            privacyPolicyVersion: $draft->privacyPolicyVersion ?? $existing?->privacyPolicyVersion,
            privacyConsentAt: $draft->privacyConsentAt ?? $existing?->privacyConsentAt,
            privacyConsentIp: $draft->privacyConsentIp ?? $existing?->privacyConsentIp,
            piiRedactedAt: $existing?->piiRedactedAt
        );

        // 5. Transactional Persistence and Audit Logging
        $saved = $this->persistencePort->executeInTransaction(function () use ($reservation, $draft, $existing) {
            $saved = $this->persistencePort->save($reservation);

            $action = match (true) {
                $draft->actor?->source === 'webhook' => 'payment_approved_webhook',
                $draft->isAirbnb() => 'airbnb_reservation_created',
                $draft->isManual() => 'manual_reservation_created',
                default => 'reservation_confirmed',
            };

            $this->auditPort->record(
                action: $action,
                entityType: 'reservation',
                entityId: $saved->reservationUid,
                payloadBefore: $existing?->toArray(),
                payloadAfter: $saved->toArray(),
                actor: $draft->actor
            );

            return $saved;
        });

        // 6. Post-Commit Domain Event Dispatch
        $this->eventPublisherPort->publishConfirmed(
            new ReservationConfirmedEvent(
                reservation: $saved,
                actorContext: $draft->actor ?? ActorContext::system(),
                wasChannelBlockAbsorbed: $wasChannelBlockAbsorbed,
                sendConfirmationEmail: $draft->sendConfirmationEmail
            )
        );

        return new ReservationResult(
            reservation: $saved,
            quote: $quote,
            wasChannelBlockAbsorbed: $wasChannelBlockAbsorbed,
            absorbedChannelBlockUid: $absorbedChannelBlockUid,
            accessPinAllocated: true,
            accessPinReleasedToGuest: $saved->registryCompleted,
            doorCode: $doorCode
        );
    }

    /**
     * @inheritDoc
     */
    public function settleDirectCheckout(BookingPaymentRequest $request): BookingPaymentResult
    {
        $lang = $request->lang;

        // 1. Input validation
        $propertyId = trim($request->propertyId);
        if (!in_array($propertyId, ['1707', '1606'], true)) {
            return BookingPaymentResult::error(
                $this->trans($lang, 'booking', 'err_property', 'Invalid property selected.'),
                400
            );
        }

        if (trim($request->checkIn) === '' || trim($request->checkOut) === '') {
            return BookingPaymentResult::error(
                $this->trans($lang, 'booking', 'err_dates_empty', 'Please select valid check-in and check-out dates.'),
                400
            );
        }

        $tz = new DateTimeZone('America/Bogota');
        $todayStr = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
        $inTs = strtotime($request->checkIn);
        $outTs = strtotime($request->checkOut);
        if ($inTs === false || $outTs === false || $request->checkIn >= $request->checkOut || $request->checkIn < $todayStr) {
            return BookingPaymentResult::error(
                $this->trans($lang, 'booking', 'err_dates_invalid', 'Invalid stay dates selected.'),
                400
            );
        }

        $guestName = trim($request->guestName);
        if ($guestName === '' || mb_strlen($guestName) < 3) {
            return BookingPaymentResult::error(
                $this->trans($lang, 'booking', 'err_guest_name', 'Please provide your full name.'),
                400
            );
        }

        $guestEmail = trim($request->guestEmail);
        if ($guestEmail === '' || !filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) {
            return BookingPaymentResult::error(
                $this->trans($lang, 'booking', 'err_guest_email', 'Please provide a valid email address.'),
                400
            );
        }

        $guestPhone = trim($request->guestPhone);
        if ($guestPhone === '' || mb_strlen($guestPhone) < 6) {
            return BookingPaymentResult::error(
                $this->trans($lang, 'booking', 'err_guest_phone', 'Please provide a contact phone number or WhatsApp.'),
                400
            );
        }

        $paymentMethodId = trim($request->paymentMethodId);
        if ($paymentMethodId === '') {
            return BookingPaymentResult::error('Missing payment method.', 400);
        }

        // Law 1581 Personal Data Authorization check (ADR 0012)
        if (!$request->privacyConsent) {
            return BookingPaymentResult::error(
                $this->trans(
                    $lang,
                    'booking',
                    'err_privacy_consent',
                    'You must authorize the processing of your personal data under our Data Processing Policy to proceed.'
                ),
                400
            );
        }

        // 2. Idempotency replay protection (ADR 0011)
        if ($request->idempotencyKey !== null && trim($request->idempotencyKey) !== '') {
            $cleanIdempotencyKey = trim($request->idempotencyKey);
            $existingPaymentId = $this->persistencePort->findPaymentIdByIdempotencyKey($cleanIdempotencyKey);
            if ($existingPaymentId !== null) {
                $existingReservation = $this->persistencePort->findByPaymentId($existingPaymentId);
                $resolvedUid = $existingReservation !== null
                    ? $existingReservation->reservationUid
                    : ($request->reservationUid !== null && trim($request->reservationUid) !== ''
                        ? trim($request->reservationUid)
                        : $cleanIdempotencyKey);

                if ($existingReservation !== null && $existingReservation->status === ReservationStatus::PENDING_PAYMENT) {
                    return BookingPaymentResult::pendingPayment(
                        reservationUid: $resolvedUid,
                        message: 'Payment already processed.',
                        extra: [
                            'payment_id' => $existingPaymentId,
                            'reservation_code' => $resolvedUid,
                            'status' => 'pending_payment',
                        ]
                    );
                }

                return BookingPaymentResult::confirmed(
                    reservationUid: $resolvedUid,
                    message: 'Payment already processed.',
                    extra: [
                        'payment_id' => $existingPaymentId,
                        'reservation_code' => $resolvedUid,
                        'status' => 'confirmed',
                    ]
                );
            }
        }

        // 3. Two-step Pending Reservation continuity validation (book-request.php -> payment.php)
        $requestedUid = ($request->reservationUid !== null && trim($request->reservationUid) !== '')
            ? trim($request->reservationUid)
            : null;
        $heldReservation = $requestedUid !== null
            ? $this->persistencePort->getReservation($requestedUid)
            : null;

        if ($requestedUid !== null && $heldReservation === null) {
            return BookingPaymentResult::conflict(
                'Reservation hold not found. Please start a new reservation.'
            );
        }

        if ($heldReservation !== null) {
            if ($heldReservation->status === ReservationStatus::CANCELLED || $heldReservation->isConcluded()) {
                return BookingPaymentResult::conflict(
                    'This reservation hold is no longer active. Please start a new reservation.'
                );
            }

            if ($heldReservation->status === ReservationStatus::CONFIRMED) {
                return BookingPaymentResult::conflict(
                    'This reservation has already been confirmed.'
                );
            }

            if (
                $heldReservation->propertyId !== $propertyId
                || $heldReservation->checkIn !== $request->checkIn
                || $heldReservation->checkOut !== $request->checkOut
            ) {
                return BookingPaymentResult::error(
                    'Reservation dates or property do not match the active hold.',
                    400
                );
            }
        }

        // 4. Calendar availability verification via ReservationLedger (excluding held reservation UID)
        $channelConflict = $this->ledger->findChannelConflict($propertyId, $request->checkIn, $request->checkOut);
        if ($channelConflict !== null) {
            $msgTpl = $this->trans(
                $lang,
                'booking',
                'err_overlap_airbnb',
                'The selected dates overlap with an existing Airbnb booking (%s). Please choose other dates.'
            );
            return BookingPaymentResult::conflict(sprintf($msgTpl, $channelConflict->startDate));
        }

        $maintenanceConflict = $this->ledger->findMaintenanceConflict($propertyId, $request->checkIn, $request->checkOut);
        if ($maintenanceConflict !== null) {
            return BookingPaymentResult::conflict(
                'The selected dates overlap with scheduled maintenance. Please select another range.'
            );
        }

        $resConflict = $this->ledger->findReservationConflict(
            propertyId: $propertyId,
            checkIn: $request->checkIn,
            checkOut: $request->checkOut,
            excludeReservationUid: $heldReservation?->reservationUid
        );
        if ($resConflict !== null) {
            return BookingPaymentResult::conflict(
                $this->trans(
                    $lang,
                    'booking',
                    'err_overlap_db',
                    'The selected dates are already locked in our direct booking system. Please select another range.'
                )
            );
        }

        // 5. Authoritative Quote computation via QuoteEngine (ADR 0004)
        try {
            $quote = $this->quoteEngine->quote($propertyId, $request->checkIn, $request->checkOut);
        } catch (InvalidArgumentException $e) {
            return BookingPaymentResult::error(
                $this->trans($lang, 'booking', 'err_dates_invalid', $e->getMessage()),
                400
            );
        }

        if (!$quote->isValid()) {
            $msgTpl = $this->trans(
                $lang,
                'booking',
                'err_min_stay',
                'The minimum stay for the selected season is %d nights. Your requested stay is %d nights.'
            );
            return BookingPaymentResult::error(
                sprintf($msgTpl, $quote->minimumStayRequired(), $quote->nightsCount()),
                422
            );
        }

        // 6. Resolve Reservation UID & Idempotency Key
        $uid = $heldReservation !== null
            ? $heldReservation->reservationUid
            : ('ovf_' . bin2hex(random_bytes(6)));
        $effectiveIdempotencyKey = ($request->idempotencyKey !== null && trim($request->idempotencyKey) !== '')
            ? trim($request->idempotencyKey)
            : $uid;

        // 7. Build PaymentIntent and dispatch to unified PaymentGatewayInterface
        $intent = new PaymentIntent(
            reservationUid: $uid,
            transactionAmount: $quote->totalCop(),
            paymentMethodId: $paymentMethodId,
            payerEmail: $guestEmail,
            token: $request->token,
            installments: $request->installments,
            issuerId: $request->issuerId,
            identificationType: $request->identificationType,
            identificationNumber: $request->identificationNumber,
            financialInstitution: $request->financialInstitution,
            description: 'Reserva OceanViewFlats Apto ' . $propertyId,
            notificationUrl: rtrim($this->publicSiteUrl, '/') . '/api/mercadopago-webhook.php?source_news=webhooks',
            idempotencyKey: $effectiveIdempotencyKey,
            ipAddress: $request->clientIp,
            payerEntityType: ($paymentMethodId === 'pse' ? 'individual' : null)
        );

        try {
            $gatewayResult = $this->paymentGateway->createPayment($intent);
        } catch (PaymentGatewayException $e) {
            error_log('[Booking Payment Gateway Exception] ' . $e->getMessage());
            return BookingPaymentResult::error(
                'Payment gateway declined or rejected the transaction.',
                $e->httpCode >= 400 && $e->httpCode < 600 ? $e->httpCode : 502
            );
        } catch (Throwable $e) {
            error_log('[Booking Payment Error] ' . $e->getMessage());
            return BookingPaymentResult::error(
                'Payment gateway communication error. Please try again later.',
                500
            );
        }

        // 8. Gateway rejection handling — preserves existing Pending Reservation hold for retry
        if ($gatewayResult->isRejected()) {
            $errorMsg = $gatewayResult->errorMessage ?? 'Payment was declined or rejected';
            return BookingPaymentResult::rejected(
                message: $errorMsg,
                statusDetail: $gatewayResult->statusDetail,
                extra: array_filter([
                    'payment_id' => $gatewayResult->paymentId,
                ], static fn($v): bool => $v !== null),
                httpStatusCode: 400
            );
        }

        $tz = new DateTimeZone('America/Bogota');
        $now = ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $consentPolicyVersion = ($request->privacyPolicyVersion !== null && trim($request->privacyPolicyVersion) !== '')
            ? trim($request->privacyPolicyVersion)
            : Reservation::DEFAULT_PRIVACY_POLICY_VERSION;
        $consentIp = ($request->clientIp !== null && trim($request->clientIp) !== '')
            ? trim($request->clientIp)
            : '127.0.0.1';
        $actor = ActorContext::guest(ipAddress: $consentIp);

        // 9. Instant Settlement (approved) -> promote hold or create Confirmed Reservation
        if ($gatewayResult->isApproved()) {
            $draft = ReservationDraft::direct(
                propertyId: $propertyId,
                checkIn: $request->checkIn,
                checkOut: $request->checkOut,
                primaryGuest: PrimaryGuest::create(
                    name: $guestName,
                    email: $guestEmail,
                    phone: $guestPhone,
                    lang: $lang
                ),
                totalPrice: $quote->totalCop(),
                payment: DraftPaymentDetails::direct(
                    paymentMethodId: $gatewayResult->paymentMethodId ?? $paymentMethodId,
                    mercadopagoPaymentId: (string) $gatewayResult->paymentId,
                    paymentStatus: 'approved',
                    paymentDetail: $gatewayResult->statusDetail
                ),
                reservationUid: $uid,
                actor: $actor,
                privacyPolicyVersion: $consentPolicyVersion,
                privacyConsentAt: $heldReservation !== null && $heldReservation->privacyConsentAt !== null
                    ? $heldReservation->privacyConsentAt
                    : $now,
                privacyConsentIp: $heldReservation !== null && $heldReservation->privacyConsentIp !== null
                    ? $heldReservation->privacyConsentIp
                    : $consentIp
            );

            try {
                $this->confirmOrRecord($draft);
            } catch (ReservationConflictException $e) {
                return BookingPaymentResult::conflict($e->getMessage());
            }

            $paymentIdStr = (string) ($gatewayResult->paymentId ?? $uid);
            $this->persistencePort->recordIdempotencyKey($effectiveIdempotencyKey, $paymentIdStr);
            if ($effectiveIdempotencyKey !== $uid) {
                $this->persistencePort->recordIdempotencyKey($uid, $paymentIdStr);
            }

            return BookingPaymentResult::confirmed(
                reservationUid: $uid,
                message: 'Payment request processed successfully',
                extra: [
                    'payment_id' => $gatewayResult->paymentId,
                    'status' => 'approved',
                ]
            );
        }

        // 10. Asynchronous Settlement (Cash Voucher / PSE pending) -> extend/create Pending Reservation
        if ($gatewayResult->isPending()) {
            $resolvedMethod = $gatewayResult->paymentMethodId ?? $paymentMethodId;
            $isEfecty = strtolower($resolvedMethod) === 'efecty';
            $holdExpiresAt = $isEfecty
                ? $now->modify('+' . Reservation::DEFAULT_VOUCHER_HOLD_HOURS . ' hours')
                : $now->modify('+' . Reservation::DEFAULT_STANDARD_HOLD_MINUTES . ' minutes');

            $pendingReservation = Reservation::create(
                reservationUid: $uid,
                propertyId: $propertyId,
                guestName: $guestName,
                guestEmail: $guestEmail,
                guestPhone: $guestPhone,
                checkIn: $request->checkIn,
                checkOut: $request->checkOut,
                totalPrice: $quote->totalCop(),
                status: ReservationStatus::PENDING_PAYMENT,
                paymentMethodId: $resolvedMethod,
                id: $heldReservation?->id,
                mercadopagoPreferenceId: $heldReservation?->mercadopagoPreferenceId,
                mercadopagoPaymentId: (string) $gatewayResult->paymentId,
                paymentStatus: $gatewayResult->status,
                paymentDetail: $gatewayResult->statusDetail,
                lang: $lang,
                createdAt: $now,
                updatedAt: $now,
                registryCompleted: false,
                doorCode: $heldReservation !== null && $heldReservation->doorCode !== null
                    ? $heldReservation->doorCode
                    : DoorCodeGenerator::generateRandom(),
                source: 'web',
                notes: $heldReservation?->notes,
                privacyPolicyVersion: $consentPolicyVersion,
                privacyConsentAt: $heldReservation !== null && $heldReservation->privacyConsentAt !== null
                    ? $heldReservation->privacyConsentAt
                    : $now,
                privacyConsentIp: $heldReservation !== null && $heldReservation->privacyConsentIp !== null
                    ? $heldReservation->privacyConsentIp
                    : $consentIp
            );

            try {
                $persisted = $this->persistencePort->holdAtomic($pendingReservation, $now);
            } catch (ReservationConflictException $e) {
                return BookingPaymentResult::conflict($e->getMessage());
            }

            $this->auditPort->record(
                action: $heldReservation !== null ? 'direct_hold_updated' : 'direct_hold_created',
                entityType: 'reservation',
                entityId: $persisted->reservationUid,
                payloadBefore: $heldReservation?->toArray(),
                payloadAfter: [
                    'property_id' => $persisted->propertyId,
                    'check_in' => $persisted->checkIn,
                    'check_out' => $persisted->checkOut,
                    'total_price' => $persisted->totalPrice,
                    'payment_method_id' => $persisted->paymentMethodId,
                    'mercadopago_payment_id' => $persisted->mercadopagoPaymentId,
                    'payment_status' => $persisted->paymentStatus,
                    'hold_expires_at' => $holdExpiresAt->format('c'),
                ],
                actor: $actor
            );

            $paymentIdStr = (string) ($gatewayResult->paymentId ?? $uid);
            $this->persistencePort->recordIdempotencyKey($effectiveIdempotencyKey, $paymentIdStr);
            if ($effectiveIdempotencyKey !== $uid) {
                $this->persistencePort->recordIdempotencyKey($uid, $paymentIdStr);
            }

            $this->eventPublisherPort->publishPendingPayment(
                new PendingPaymentCreatedEvent(
                    reservation: $persisted,
                    quote: $quote,
                    gatewayResult: $gatewayResult,
                    actorContext: $actor
                )
            );

            $extra = [
                'payment_id' => $gatewayResult->paymentId,
                'status' => $gatewayResult->status,
            ];

            if ($gatewayResult->externalResourceUrl !== null && $gatewayResult->externalResourceUrl !== '') {
                $extra['external_resource_url'] = $gatewayResult->externalResourceUrl;
                if (strtolower($paymentMethodId) === 'efecty') {
                    $extra['printable_voucher_url'] = $gatewayResult->externalResourceUrl;
                }
            }

            if ($gatewayResult->barcode !== null && $gatewayResult->barcode !== '') {
                $extra['barcode'] = $gatewayResult->barcode;
            }

            if ($gatewayResult->verificationCode !== null && $gatewayResult->verificationCode !== '') {
                $extra['verification_code'] = $gatewayResult->verificationCode;
            }

            return BookingPaymentResult::pendingPayment(
                reservationUid: $uid,
                message: 'Payment request processed successfully',
                extra: $extra
            );
        }

        return BookingPaymentResult::error(
            'Unhandled gateway transaction status: ' . $gatewayResult->status,
            500
        );
    }

    /**
     * @inheritDoc
     */
    public function reconcileWebhookPayment(
        string $paymentId,
        ?ActorContext $actor = null
    ): WebhookSettlementResult {
        $cleanPaymentId = trim($paymentId);
        if ($cleanPaymentId === '') {
            return WebhookSettlementResult::gatewayError(
                message: 'Missing payment ID.',
                httpStatusCode: 400
            );
        }

        // 1. Fetch authoritative payment status & refund history from PaymentGatewayInterface
        try {
            $details = $this->paymentGateway->getPayment($cleanPaymentId);
        } catch (PaymentGatewayException $e) {
            error_log('[Webhook Settlement Gateway Error] ' . $e->getMessage());
            return WebhookSettlementResult::gatewayError(
                message: 'Failed to retrieve payment from Mercado Pago: ' . $e->getMessage(),
                httpStatusCode: 502,
                data: ['payment_id' => $cleanPaymentId, 'error_type' => $e->errorType]
            );
        } catch (Throwable $e) {
            error_log('[Webhook Settlement Error] ' . $e->getMessage());
            return WebhookSettlementResult::gatewayError(
                message: 'Unexpected gateway error retrieving payment.',
                httpStatusCode: 502,
                data: ['payment_id' => $cleanPaymentId]
            );
        }

        // 2. Reservation External Reference Lookup via PersistencePort
        $externalRef = trim($details->externalReference);
        if ($externalRef === '') {
            return WebhookSettlementResult::unknownReservation(
                reservationUid: null,
                data: ['payment_id' => $cleanPaymentId, 'status' => $details->status],
                message: 'Payment does not contain external_reference.'
            );
        }

        try {
            $reservation = $this->persistencePort->getReservation($externalRef);
        } catch (Throwable $e) {
            error_log('[Webhook Settlement DB Error] ' . $e->getMessage());
            return WebhookSettlementResult::databaseError(
                message: 'Database query failure.',
                httpStatusCode: 500,
                data: ['payment_id' => $cleanPaymentId, 'reservation_uid' => $externalRef],
                reservationUid: $externalRef
            );
        }

        if ($reservation === null) {
            return WebhookSettlementResult::unknownReservation(
                reservationUid: $externalRef,
                data: ['payment_id' => $cleanPaymentId, 'status' => $details->status],
                message: sprintf('Reservation %s not found in database.', $externalRef)
            );
        }

        $webhookActor = $actor ?? ActorContext::webhook();
        $resStatus = $reservation->status->value;
        $resTotalPrice = $reservation->totalPrice;
        $totalRefundedAmount = $details->totalRefundedAmount;
        $tz = new DateTimeZone('America/Bogota');
        $now = ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);

        // 3. Branch 1: Full Refund Synchronization
        $isFullRefund = $details->isRefunded() || ($resTotalPrice > 0.0 && $totalRefundedAmount >= $resTotalPrice);
        if ($isFullRefund) {
            $actualRefundAmount = $totalRefundedAmount > 0.0 ? $totalRefundedAmount : $resTotalPrice;

            if ($reservation->status !== ReservationStatus::CANCELLED && !$reservation->isConcluded()) {
                try {
                    $refunds = $details->refunds;
                    $lastRefundId = !empty($refunds) ? end($refunds)->refundId : null;
                    $remainingToRefund = max(0.0, round($actualRefundAmount - $reservation->refundedAmount, 2));
                    $refundableBalance = max(0.0, round($resTotalPrice - $reservation->refundedAmount, 2));
                    $cancelRefundAmount = min($remainingToRefund, $refundableBalance);

                    $cancellationRequest = new CancellationRequest(
                        reason: 'External Refund Sync: Mercado Pago full refund webhook',
                        refundAmountCop: $cancelRefundAmount,
                        dispatchGatewayRefund: false,
                        externalRefundId: $lastRefundId,
                        actor: $webhookActor,
                        sendCancellationEmail: true,
                        recordRefundItem: empty($refunds)
                    );

                    $this->cancel($externalRef, $cancellationRequest);

                    if (!empty($refunds)) {
                        $this->persistencePort->executeInTransaction(function () use (
                            $externalRef,
                            $cleanPaymentId,
                            $refunds,
                            $actualRefundAmount
                        ): void {
                            $this->syncExternalRefundItems($externalRef, $cleanPaymentId, $refunds, $actualRefundAmount);
                        });
                    }
                } catch (Throwable $e) {
                    error_log('[Webhook Full Refund Error] ' . $e->getMessage());
                    return WebhookSettlementResult::databaseError(
                        message: 'Failed to process full refund cancellation.',
                        httpStatusCode: 500,
                        data: ['payment_id' => $cleanPaymentId, 'reservation_uid' => $externalRef],
                        reservationUid: $externalRef
                    );
                }

                return WebhookSettlementResult::refundCancelled(
                    reservationUid: $externalRef,
                    data: [
                        'payment_id' => $cleanPaymentId,
                        'refunded_amount' => $actualRefundAmount,
                        'reservation_status' => 'cancelled',
                    ]
                );
            }

            // Already cancelled or concluded: synchronize cumulative refunded amount & refund items via ports
            try {
                $this->persistencePort->executeInTransaction(function () use (
                    $reservation,
                    $externalRef,
                    $cleanPaymentId,
                    $details,
                    $actualRefundAmount,
                    $webhookActor,
                    $now
                ): void {
                    $updated = $reservation->withTotalRefundedAmount(
                        totalRefundedAmount: $actualRefundAmount,
                        paymentStatus: 'refunded',
                        updatedAt: $now
                    );
                    $this->persistencePort->save($updated);
                    $this->syncExternalRefundItems($externalRef, $cleanPaymentId, $details->refunds, $actualRefundAmount);

                    if ($reservation->isConcluded()) {
                        $this->auditPort->record(
                            action: 'external_post_stay_refund',
                            entityType: 'reservation',
                            entityId: $externalRef,
                            payloadBefore: [
                                'payment_status' => $reservation->paymentStatus,
                                'refunded_amount' => $reservation->refundedAmount,
                            ],
                            payloadAfter: [
                                'payment_status' => 'refunded',
                                'refunded_amount' => $actualRefundAmount,
                            ],
                            actor: $webhookActor
                        );
                    }
                });
            } catch (Throwable $e) {
                error_log('[Webhook Refund Sync Error] ' . $e->getMessage());
                return WebhookSettlementResult::databaseError(
                    message: 'Failed to sync refund items on terminal reservation.',
                    httpStatusCode: 500,
                    data: ['payment_id' => $cleanPaymentId, 'reservation_uid' => $externalRef],
                    reservationUid: $externalRef
                );
            }

            if ($reservation->isConcluded() && $this->anomalyAlertService !== null) {
                $this->anomalyAlertService->notifyExternalRefund(
                    refundType: PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_POST_STAY_REFUND,
                    reservation: $reservation,
                    paymentDetails: $details,
                    refundedAmount: $actualRefundAmount,
                    previousRefundedAmount: $reservation->refundedAmount,
                    now: $now
                );
            }

            return WebhookSettlementResult::refundCancelled(
                reservationUid: $externalRef,
                data: [
                    'payment_id' => $cleanPaymentId,
                    'refunded_amount' => $actualRefundAmount,
                    'reservation_status' => $resStatus,
                ],
                message: $reservation->isConcluded()
                    ? 'Reservation has already concluded; synchronized financial refund ledger.'
                    : 'Reservation was already cancelled; synchronized refund items.'
            );
        }

        // 4. Branch 2: Partial Refund Synchronization
        $isPartialRefund = $details->isPartiallyRefunded()
            || ($totalRefundedAmount > 0.0 && $totalRefundedAmount < $resTotalPrice);
        if ($isPartialRefund) {
            try {
                $this->persistencePort->executeInTransaction(function () use (
                    $reservation,
                    $externalRef,
                    $cleanPaymentId,
                    $details,
                    $totalRefundedAmount,
                    $webhookActor,
                    $now
                ): void {
                    $updated = $reservation->withTotalRefundedAmount(
                        totalRefundedAmount: $totalRefundedAmount,
                        paymentStatus: 'partially_refunded',
                        updatedAt: $now
                    );
                    $this->persistencePort->save($updated);
                    $this->syncExternalRefundItems($externalRef, $cleanPaymentId, $details->refunds, $totalRefundedAmount);
                    $this->auditPort->record(
                        action: 'external_partial_refund',
                        entityType: 'reservation',
                        entityId: $externalRef,
                        payloadBefore: [
                            'payment_status' => $reservation->paymentStatus,
                            'refunded_amount' => $reservation->refundedAmount,
                        ],
                        payloadAfter: [
                            'payment_status' => 'partially_refunded',
                            'refunded_amount' => $totalRefundedAmount,
                        ],
                        actor: $webhookActor
                    );
                });
            } catch (Throwable $e) {
                error_log('[Webhook Partial Refund Error] ' . $e->getMessage());
                return WebhookSettlementResult::databaseError(
                    message: 'Failed to synchronize partial refund.',
                    httpStatusCode: 500,
                    data: ['payment_id' => $cleanPaymentId, 'reservation_uid' => $externalRef],
                    reservationUid: $externalRef
                );
            }

            if ($this->anomalyAlertService !== null) {
                $this->anomalyAlertService->notifyExternalRefund(
                    refundType: PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_PARTIAL_REFUND,
                    reservation: $reservation,
                    paymentDetails: $details,
                    refundedAmount: $totalRefundedAmount,
                    previousRefundedAmount: $reservation->refundedAmount,
                    now: $now
                );
            }

            return WebhookSettlementResult::partialRefundSynced(
                reservationUid: $externalRef,
                data: [
                    'payment_id' => $cleanPaymentId,
                    'refunded_amount' => $totalRefundedAmount,
                    'reservation_status' => $resStatus,
                ]
            );
        }

        // 5. Branch 3: Approved Payment
        if ($details->isApproved()) {
            // Resurrection Defense: cancelled and concluded reservations are strictly terminal
            if ($reservation->status === ReservationStatus::CANCELLED || $reservation->isConcluded()) {
                $this->recordResurrectionDefenseHit(
                    reservation: $reservation,
                    paymentId: $cleanPaymentId,
                    details: $details,
                    actor: $webhookActor,
                    occurredAt: $now
                );

                return WebhookSettlementResult::ignoredCancelled(
                    reservationUid: $externalRef,
                    data: [
                        'payment_id' => $cleanPaymentId,
                        'current_status' => $resStatus,
                    ]
                );
            }

            // Idempotency replay guard
            if ($reservation->status === ReservationStatus::CONFIRMED) {
                return WebhookSettlementResult::alreadyConfirmed(
                    reservationUid: $externalRef,
                    data: [
                        'payment_id' => $cleanPaymentId,
                        'current_status' => $resStatus,
                    ]
                );
            }

            // Settlement integrity check: fail closed unless currency is COP and amount covers Quote
            $currencyId = strtoupper(trim($details->currencyId));
            if ($currencyId !== 'COP') {
                error_log(sprintf(
                    '[Webhook Settlement Security] Currency mismatch or missing currency for %s (payment %s): expected COP, got %s',
                    $externalRef,
                    $cleanPaymentId,
                    $currencyId !== '' ? $currencyId : '(empty)'
                ));
                if ($this->anomalyAlertService !== null) {
                    $this->anomalyAlertService->notifyWebhookAnomaly(
                        anomalyType: PaymentSecurityAnomalyAlertService::ANOMALY_CURRENCY_MISMATCH,
                        context: [
                            'payment_id' => $cleanPaymentId,
                            'reservation_uid' => $externalRef,
                            'property_id' => $reservation->propertyId,
                            'expected_currency' => 'COP',
                            'observed_currency' => $currencyId !== '' ? $currencyId : '(empty)',
                            'client_ip' => $webhookActor->ipAddress,
                            'reason' => 'Payment currency does not match settlement currency (COP).',
                        ],
                        now: $now
                    );
                }
                return WebhookSettlementResult::gatewayError(
                    message: 'Payment currency does not match settlement currency (COP).',
                    httpStatusCode: 422,
                    data: ['payment_id' => $cleanPaymentId, 'reservation_uid' => $externalRef]
                );
            }

            if ($resTotalPrice <= 0.0 || $details->transactionAmount <= 0.0 || ($details->transactionAmount + 1.0) < $resTotalPrice) {
                error_log(sprintf(
                    '[Webhook Settlement Security] Amount mismatch for %s (payment %s): expected %.2f COP, got %.2f COP',
                    $externalRef,
                    $cleanPaymentId,
                    $resTotalPrice,
                    $details->transactionAmount
                ));
                if ($this->anomalyAlertService !== null) {
                    $this->anomalyAlertService->notifyWebhookAnomaly(
                        anomalyType: PaymentSecurityAnomalyAlertService::ANOMALY_UNDERPAYMENT,
                        context: [
                            'payment_id' => $cleanPaymentId,
                            'reservation_uid' => $externalRef,
                            'property_id' => $reservation->propertyId,
                            'expected_amount_cop' => $resTotalPrice,
                            'observed_amount_cop' => $details->transactionAmount,
                            'client_ip' => $webhookActor->ipAddress,
                            'reason' => 'Settled payment amount does not cover reservation quote.',
                        ],
                        now: $now
                    );
                }
                return WebhookSettlementResult::gatewayError(
                    message: 'Settled payment amount does not cover reservation quote.',
                    httpStatusCode: 422,
                    data: ['payment_id' => $cleanPaymentId, 'reservation_uid' => $externalRef]
                );
            }

            try {
                $paymentMethodId = $details->paymentMethodId !== ''
                    ? $details->paymentMethodId
                    : $reservation->paymentMethodId;

                $draft = ReservationDraft::direct(
                    propertyId: $reservation->propertyId,
                    checkIn: $reservation->checkIn,
                    checkOut: $reservation->checkOut,
                    primaryGuest: PrimaryGuest::create(
                        name: $reservation->guestName,
                        email: $reservation->guestEmail,
                        phone: $reservation->guestPhone,
                        lang: $reservation->lang
                    ),
                    payment: DraftPaymentDetails::create(
                        paymentMethodId: $paymentMethodId,
                        mercadopagoPaymentId: $cleanPaymentId,
                        paymentStatus: 'approved'
                    ),
                    totalPrice: $resTotalPrice,
                    reservationUid: $externalRef,
                    actor: $webhookActor,
                    sendConfirmationEmail: true
                );

                $this->confirmOrRecord($draft);

                return WebhookSettlementResult::confirmed(
                    reservationUid: $externalRef,
                    data: [
                        'payment_id' => $cleanPaymentId,
                        'fulfillment_success' => true,
                        'fulfillment_errors' => [],
                    ]
                );
            } catch (InvalidReservationStateException $e) {
                $latestReservation = $this->persistencePort->getReservation($externalRef) ?? $reservation;
                $this->recordResurrectionDefenseHit(
                    reservation: $latestReservation,
                    paymentId: $cleanPaymentId,
                    details: $details,
                    actor: $webhookActor,
                    occurredAt: $now
                );

                return WebhookSettlementResult::ignoredCancelled(
                    reservationUid: $externalRef,
                    data: [
                        'payment_id' => $cleanPaymentId,
                        'current_status' => $latestReservation->status->value,
                        'reason' => $e->getMessage(),
                    ]
                );
            } catch (Throwable $e) {
                error_log('[Webhook Confirm Error] ' . $e->getMessage());
                return WebhookSettlementResult::databaseError(
                    message: 'Failed to confirm reservation.',
                    httpStatusCode: 500,
                    data: ['payment_id' => $cleanPaymentId, 'reservation_uid' => $externalRef],
                    reservationUid: $externalRef
                );
            }
        }

        // 6. Default / Unrecognized Status
        return WebhookSettlementResult::unhandledStatus(
            status: $details->status,
            reservationUid: $externalRef,
            data: ['payment_id' => $cleanPaymentId]
        );
    }

    /**
     * @inheritDoc
     */
    public function previewCancellation(string $reservationUid): CancellationPreview
    {
        $reservation = $this->persistencePort->getReservation($reservationUid);
        if ($reservation === null) {
            throw new InvalidArgumentException(sprintf('Reservation not found: %s', $reservationUid));
        }

        // Resurrection & Terminal Status Defense (ADR 0009 & ADR 0011)
        if ($reservation->status === ReservationStatus::CANCELLED) {
            throw InvalidReservationStateException::alreadyCancelled($reservationUid, 'preview_cancellation');
        }
        if ($reservation->isConcluded()) {
            throw InvalidReservationStateException::alreadyConcluded($reservationUid, 'preview_cancellation');
        }

        $totalPrice = $reservation->totalPrice;
        $alreadyRefunded = $reservation->refundedAmount;
        $refundableBalance = max(0.0, round($totalPrice - $alreadyRefunded, 2));
        $isOnlinePayment = !empty($reservation->mercadopagoPaymentId);
        $mpPaymentId = $isOnlinePayment ? $reservation->mercadopagoPaymentId : null;

        // Days until check-in calculation
        $tz = new DateTimeZone('America/Bogota');
        $today = new DateTimeImmutable('today', $tz);
        $checkInDate = new DateTimeImmutable($reservation->checkIn, $tz);
        $diff = $today->diff($checkInDate);
        $daysUntilCheckIn = (int) $diff->format('%r%a');

        // Suggested policy retention & max refund calculation
        if ($daysUntilCheckIn >= 14) {
            $suggestedPolicyRetention = 0.0;
            $suggestedMaxRefund = $refundableBalance;
        } elseif ($daysUntilCheckIn >= 7) {
            $suggestedPolicyRetention = round($totalPrice * 0.50, 2);
            $suggestedMaxRefund = min($refundableBalance, max(0.0, round($totalPrice - $suggestedPolicyRetention - $alreadyRefunded, 2)));
        } else {
            $suggestedPolicyRetention = $totalPrice;
            $suggestedMaxRefund = 0.0;
        }

        return new CancellationPreview(
            reservationUid: $reservationUid,
            totalPrice: $totalPrice,
            alreadyRefundedCop: $alreadyRefunded,
            refundableBalanceCop: $refundableBalance,
            daysUntilCheckIn: $daysUntilCheckIn,
            suggestedPolicyRetentionCop: $suggestedPolicyRetention,
            suggestedMaxRefundCop: $suggestedMaxRefund,
            isOnlinePayment: $isOnlinePayment,
            mercadopagoPaymentId: $mpPaymentId,
            reservationStatus: $reservation->status,
            isFinanciallySettled: $reservation->isFinanciallySettled(),
            noRefundPolicyRetentionCop: $reservation->computePolicyRetention()
        );
    }

    /**
     * @inheritDoc
     */
    public function cancel(string $reservationUid, CancellationRequest $request): CancellationResult
    {
        $reason = trim($request->reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Cancellation reason cannot be empty');
        }

        $reservation = $this->persistencePort->getReservation($reservationUid);
        if ($reservation === null) {
            throw new InvalidArgumentException(sprintf('Reservation not found: %s', $reservationUid));
        }

        // 1. Resurrection & Terminal Status Defense (ADR 0009 & ADR 0011)
        if ($reservation->status === ReservationStatus::CANCELLED) {
            throw InvalidReservationStateException::alreadyCancelled($reservationUid, 'cancel');
        }
        if ($reservation->isConcluded()) {
            throw InvalidReservationStateException::alreadyConcluded($reservationUid, 'cancel');
        }

        // 2. Refund Amount Resolution and Balance Validation
        $totalPrice = $reservation->totalPrice;
        $alreadyRefunded = $reservation->refundedAmount;
        $refundableBalance = max(0.0, round($totalPrice - $alreadyRefunded, 2));
        $isOnlinePayment = !empty($reservation->mercadopagoPaymentId);
        $mpPaymentId = $isOnlinePayment ? $reservation->mercadopagoPaymentId : null;
        $isVoid = $request->refundInstruction->isVoid();

        if ($isVoid) {
            if ($isOnlinePayment) {
                throw new ReservationValidationException(
                    'No Payment Collected / Void is not allowed for live Mercado Pago-backed reservations. Use Full Refund, Partial Refund, or Policy Retention instead.',
                    ['Cannot void a reservation backed by a Mercado Pago payment ID.'],
                    'VOID_NOT_ALLOWED_FOR_GATEWAY_PAYMENT'
                );
            }
            if ($alreadyRefunded > 0.0) {
                throw new ReservationValidationException(
                    'No Payment Collected / Void is not allowed when refunds have already been recorded on this reservation.',
                    ['Cannot void a reservation with prior refunds.'],
                    'VOID_NOT_ALLOWED_WITH_PRIOR_REFUNDS'
                );
            }
            $refundAmount = 0.0;
        } elseif ($request->refundInstruction->isNone()) {
            $refundAmount = 0.0;
        } elseif ($request->refundInstruction->isFull()) {
            $refundAmount = $refundableBalance;
        } elseif ($request->refundInstruction->isPartial()) {
            $partial = (float) $request->refundInstruction->amountCop;
            if ($partial > $refundableBalance) {
                throw ExcessiveRefundException::forAmount($reservationUid, $partial, $refundableBalance);
            }
            $refundAmount = round($partial, 2);
        } else {
            $refundAmount = 0.0;
        }

        // 3. Pre-Transaction Gateway Refund Dispatch (CRITICAL INVARIANT per ADR 0011)
        // Dispatches remote HTTP call BEFORE opening database transaction to prevent row lock contention.
        $receipt = null;
        $mpRefundId = null;

        $dispatchGatewayRefund = $request->dispatchGatewayRefund;
        if ($isOnlinePayment && $refundAmount > 0.0 && $dispatchGatewayRefund) {
            $idempotencyKey = $request->idempotencyKey ?? sprintf('ref_%s_%d', $reservationUid, (int) $refundAmount);
            $receipt = $this->paymentGateway->issueRefund((string) $mpPaymentId, $refundAmount, $idempotencyKey);
            $mpRefundId = $receipt->refundId;
        } elseif (!$dispatchGatewayRefund && $request->externalRefundId !== null) {
            $mpRefundId = $request->externalRefundId;
        }

        // 4. Database Transaction for Local State Mutation
        $tz = new DateTimeZone('America/Bogota');
        $now = ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $newRefundedAmount = round($alreadyRefunded + $refundAmount, 2);

        if ($isVoid) {
            $newPaymentStatus = 'voided';
        } else {
            $newPaymentStatus = $reservation->paymentStatus ?? 'pending_payment';
            if ($newRefundedAmount >= $totalPrice && $totalPrice > 0.0) {
                $newPaymentStatus = 'refunded';
            } elseif ($newRefundedAmount > 0.0) {
                $newPaymentStatus = 'partially_refunded';
            }
        }

        // Actual recognized Policy Retention aligns strictly with FinancialReportEngine:
        // $0 whenever voided OR financially unsettled (e.g. unpaid pending_payment stay).
        $policyRetention = Reservation::calculatePolicyRetention($totalPrice, $newRefundedAmount, $newPaymentStatus);

        /** @var array{0: Reservation, 1: int|null} $transactionResult */
        $transactionResult = $this->persistencePort->executeInTransaction(function () use (
            $reservation,
            $reservationUid,
            $reason,
            $refundAmount,
            $alreadyRefunded,
            $newRefundedAmount,
            $newPaymentStatus,
            $policyRetention,
            $isOnlinePayment,
            $isVoid,
            $mpPaymentId,
            $mpRefundId,
            $request,
            $now
        ): array {
            $dateStr = $now->format('Y-m-d H:i');
            $cancelNote = sprintf('[Cancelled %s] %s', $dateStr, $reason);
            if ($isVoid) {
                $cancelNote .= ' (Voided: No payment collected, $0 retained)';
            } elseif ($refundAmount > 0.0) {
                $cancelNote .= sprintf(
                    ' (Refund: COP %s, type: %s)',
                    number_format($refundAmount, 2, '.', ''),
                    $request->refundInstruction->type
                );
            } else {
                $cancelNote .= ' (Policy retention: No refund)';
            }

            $existingNotes = $reservation->notes !== null ? trim($reservation->notes) : '';
            $updatedNotes = $existingNotes !== '' ? $existingNotes . "\n" . $cancelNote : $cancelNote;

            $cancelledReservation = $reservation->withRefund(
                additionalRefundAmount: $refundAmount,
                notes: $updatedNotes,
                status: ReservationStatus::CANCELLED,
                paymentStatus: $newPaymentStatus,
                updatedAt: $now
            );

            $saved = $this->persistencePort->save($cancelledReservation);

            $isWebhook = $request->actor?->source === 'webhook';
            $source = match (true) {
                $isWebhook => 'mercadopago_webhook',
                $isOnlinePayment => 'admin_pms',
                default => 'admin_manual',
            };
            if ($refundAmount > 0.0 && $request->recordRefundItem) {
                $alreadyRecorded = $mpRefundId !== null
                    && trim($mpRefundId) !== ''
                    && $this->persistencePort->hasRefund($reservationUid, $mpRefundId);

                if (!$alreadyRecorded) {
                    $this->persistencePort->recordRefund([
                        'reservation_uid' => $reservationUid,
                        'mercadopago_refund_id' => $mpRefundId,
                        'mercadopago_payment_id' => $mpPaymentId ?? 'offline',
                        'amount' => $refundAmount,
                        'status' => 'approved',
                        'reason' => $reason,
                        'source' => $source,
                        'admin_user_id' => $request->actor?->adminUserId,
                    ]);
                }
            }

            $auditAction = $isWebhook ? 'refund_cancellation' : 'reservation_cancelled';

            $auditLogId = $this->auditPort->record(
                action: $auditAction,
                entityType: 'reservation',
                entityId: $reservationUid,
                payloadBefore: [
                    'status' => $reservation->status->value,
                    'payment_status' => $reservation->paymentStatus,
                    'refunded_amount' => $alreadyRefunded,
                ],
                payloadAfter: [
                    'status' => 'cancelled',
                    'payment_status' => $newPaymentStatus,
                    'reason' => $reason,
                    'refund_type' => $request->refundInstruction->type,
                    'refund_amount' => $refundAmount,
                    'new_refunded_amount' => $newRefundedAmount,
                    'policy_retention' => $policyRetention,
                ],
                actor: $request->actor
            );

            if ($refundAmount > 0.0) {
                $this->auditPort->record(
                    action: 'refund_issued',
                    entityType: 'reservation',
                    entityId: $reservationUid,
                    payloadBefore: [
                        'refunded_amount' => $alreadyRefunded,
                    ],
                    payloadAfter: [
                        'refunded_amount' => $newRefundedAmount,
                        'refund_amount' => $refundAmount,
                        'mercadopago_refund_id' => $mpRefundId,
                        'refund_type' => $request->refundInstruction->type,
                        'source' => $source,
                    ],
                    actor: $request->actor
                );
            }

            return [$saved, $auditLogId];
        });

        [$savedReservation, $auditLogId] = $transactionResult;
        $effectiveSendEmail = $isVoid ? false : $request->sendCancellationEmail;

        $cancellationResult = new CancellationResult(
            reservation: $savedReservation,
            refundReceipt: $receipt,
            refundAmountCop: $refundAmount,
            policyRetentionCop: $policyRetention,
            emailSent: $effectiveSendEmail,
            auditLogId: $auditLogId
        );

        // 5. Post-Commit Domain Event Dispatch
        $this->eventPublisherPort->publishCancelled(
            new ReservationCancelledEvent(
                reservation: $savedReservation,
                actorContext: $request->actor ?? ActorContext::system(),
                cancellationResult: $cancellationResult,
                reason: $reason
            )
        );

        return $cancellationResult;
    }

    /**
     * @inheritDoc
     */
    public function previewCancellationSettlementAdjustment(
        string $reservationUid
    ): CancellationSettlementAdjustmentPreview {
        $reservation = $this->persistencePort->getReservation($reservationUid);
        if ($reservation === null) {
            throw new ReservationNotFoundException(sprintf('Reservation not found: %s', $reservationUid));
        }

        $ineligibleReason = $this->evaluateSettlementAdjustmentEligibility($reservation);
        $eligible = $ineligibleReason === null;

        $totalPrice = round(max(0.0, $reservation->totalPrice), 2);
        $currentRefunded = round(max(0.0, $reservation->refundedAmount), 2);
        $isZeroPrice = $totalPrice <= 0.0;
        $isSettled = $reservation->isFinanciallySettled();
        $currentPolicyRetention = $reservation->computePolicyRetention();
        $isMercadoPagoBacked = trim((string) ($reservation->mercadopagoPaymentId ?? '')) !== '';
        $verifiedGatewayRefunded = round(
            max(0.0, $this->persistencePort->getVerifiedGatewayRefundedAmount($reservationUid)),
            2
        );

        $isPiiRedacted = $reservation->isPiiRedacted();
        $hasExternalOrPlaceholderEmail = Reservation::isPlaceholderEmail($reservation->guestEmail)
            || filter_var(trim($reservation->guestEmail), FILTER_VALIDATE_EMAIL) === false;
        $emailNotificationAllowed = !$isPiiRedacted && !$hasExternalOrPlaceholderEmail;
        $emailDisabledReason = null;
        if ($isPiiRedacted) {
            $emailDisabledReason = 'Disabled: this reservation has undergone PII Redaction (Law 1581).';
        } elseif ($hasExternalOrPlaceholderEmail) {
            $emailDisabledReason = sprintf(
                'Disabled: guest email (%s) is a placeholder or external address.',
                $reservation->guestEmail !== '' ? $reservation->guestEmail : 'none'
            );
        }

        $hasVerifiedFloor = $verifiedGatewayRefunded > 0.0;
        $minPartialCop = $hasVerifiedFloor ? max(1, (int) ceil($verifiedGatewayRefunded)) : 1;
        $maxPartialCop = $totalPrice > 1.0 ? (int) floor($totalPrice - 1.0) : 0;
        $canPartialRefund = !$isZeroPrice && $maxPartialCop >= $minPartialCop && $verifiedGatewayRefunded < $totalPrice;

        $isFullyGatewayRefunded = !$isZeroPrice && $verifiedGatewayRefunded >= $totalPrice;
        $paymentStatusNorm = strtolower(trim((string) ($reservation->paymentStatus ?? '')));
        $allModesBlockedByGatewayFloor = $isFullyGatewayRefunded
            && $paymentStatusNorm === 'refunded'
            && abs($currentRefunded - $totalPrice) < 0.005;

        return new CancellationSettlementAdjustmentPreview(
            reservation: $reservation,
            eligible: $eligible,
            ineligibleReason: $ineligibleReason,
            isSettled: $isSettled,
            totalPriceCop: $totalPrice,
            currentRefundedCop: $currentRefunded,
            currentPolicyRetentionCop: $currentPolicyRetention,
            isMercadoPagoBacked: $isMercadoPagoBacked,
            verifiedGatewayRefundedCop: $verifiedGatewayRefunded,
            isZeroPrice: $isZeroPrice,
            isPiiRedacted: $isPiiRedacted,
            hasExternalOrPlaceholderEmail: $hasExternalOrPlaceholderEmail,
            emailNotificationAllowed: $emailNotificationAllowed,
            emailDisabledReason: $emailDisabledReason,
            canPartialRefund: $canPartialRefund,
            minPartialCop: $minPartialCop,
            maxPartialCop: $maxPartialCop,
            isFullyGatewayRefunded: $isFullyGatewayRefunded,
            allModesBlockedByGatewayFloor: $allModesBlockedByGatewayFloor
        );
    }

    /**
     * @inheritDoc
     */
    public function adjustCancellationSettlement(
        string $reservationUid,
        CancellationSettlementAdjustmentRequest $request
    ): CancellationSettlementAdjustmentResult {
        $reason = trim($request->reason);
        if ($reason === '') {
            throw ReservationValidationException::withViolations(
                ['Adjustment reason is required.'],
                'EMPTY_ADJUSTMENT_REASON'
            );
        }

        $preview = $this->previewCancellationSettlementAdjustment($reservationUid);
        $reservation = $preview->reservation;

        // 1. Eligibility & Terminal Invariants (ADR 0009 & ADR 0011)
        if (!$preview->eligible) {
            if ($reservation->isConcluded()) {
                throw InvalidReservationStateException::alreadyConcluded(
                    $reservationUid,
                    'adjust_cancellation_settlement'
                );
            }

            throw new InvalidReservationStateException(
                reservationUid: $reservationUid,
                currentStatus: $reservation->status->value,
                attemptedTransition: 'adjust_cancellation_settlement',
                message: (string) $preview->ineligibleReason
            );
        }

        $mpPaymentId = trim((string) ($reservation->mercadopagoPaymentId ?? ''));
        $isOnlinePayment = $preview->isMercadoPagoBacked;

        // 2. Current Financial Snapshot & Verified Mercado Pago Gateway Refund Floor (ADR 0011)
        $totalPrice = $preview->totalPriceCop;
        $currentRefunded = $preview->currentRefundedCop;
        $verifiedGatewayRefunded = $preview->verifiedGatewayRefundedCop;
        $currentPaymentStatusNorm = strtolower(trim((string) ($reservation->paymentStatus ?? '')));
        $previousPolicyRetention = $preview->currentPolicyRetentionCop;

        // 3. Zero-Price Monetary Guard & Target Settlement Resolution
        if ($preview->isZeroPrice && !$request->targetMode->isVoid()) {
            throw ReservationValidationException::withViolations(
                ['Monetary refund and retention modes are not allowed on $0 reservations. Only voiding an erroneous approved status is permitted.'],
                'ZERO_PRICE_MONETARY_ADJUSTMENT_DISALLOWED'
            );
        }

        switch ($request->targetMode) {
            case CancellationSettlementMode::FULL_REFUND:
                $targetRefundedAmount = $totalPrice;
                $targetPaymentStatus = 'refunded';
                $newPolicyRetention = 0.0;
                break;

            case CancellationSettlementMode::PARTIAL_REFUND:
                $requestedAmount = $request->targetRefundedAmountCop;
                if ($requestedAmount === null || !is_finite($requestedAmount) || $requestedAmount <= 0.0) {
                    throw ReservationValidationException::withViolations(
                        ['Partial refund target amount must be greater than 0 COP.'],
                        'INVALID_PARTIAL_REFUND_AMOUNT'
                    );
                }
                $roundedRequested = round($requestedAmount, 2);
                if ($roundedRequested > $totalPrice) {
                    throw ExcessiveRefundException::forAmount($reservationUid, $roundedRequested, $totalPrice);
                }
                if ($roundedRequested >= $totalPrice) {
                    throw ReservationValidationException::withViolations(
                        ['Partial refund target amount must be strictly less than total price; select Full Refund instead.'],
                        'PARTIAL_REFUND_EQUALS_TOTAL'
                    );
                }
                $targetRefundedAmount = $roundedRequested;
                $targetPaymentStatus = 'partially_refunded';
                $newPolicyRetention = max(0.0, round($totalPrice - $targetRefundedAmount, 2));
                break;

            case CancellationSettlementMode::POLICY_RETENTION:
                $targetRefundedAmount = 0.0;
                $targetPaymentStatus = 'approved';
                $newPolicyRetention = $totalPrice;
                break;

            case CancellationSettlementMode::VOID:
                $targetRefundedAmount = 0.0;
                $targetPaymentStatus = 'voided';
                $newPolicyRetention = 0.0;
                break;
        }

        // 4. Verified Mercado Pago Gateway Refund Floor Enforcement
        if ($request->targetMode->isVoid() && $verifiedGatewayRefunded > 0.0) {
            throw ReservationValidationException::withViolations(
                [sprintf(
                    'Cannot mark reservation as Void because $%s COP has already been refunded via verified Mercado Pago Gateway Refunds.',
                    number_format($verifiedGatewayRefunded, 0, '.', ',')
                )],
                'VOID_DISALLOWED_WITH_VERIFIED_GATEWAY_REFUND'
            );
        }

        if ($verifiedGatewayRefunded - $targetRefundedAmount >= 0.005) {
            throw ReservationValidationException::withViolations(
                [sprintf(
                    'Target refunded amount ($%s COP) cannot be less than verified Mercado Pago Gateway Refunds ($%s COP).',
                    number_format($targetRefundedAmount, 0, '.', ','),
                    number_format($verifiedGatewayRefunded, 0, '.', ',')
                )],
                'BELOW_VERIFIED_GATEWAY_REFUND_FLOOR'
            );
        }

        // 5. No-Op Rejection & Zero-Price Void Source Guard
        if ($currentPaymentStatusNorm === $targetPaymentStatus && abs($targetRefundedAmount - $currentRefunded) < 0.005) {
            throw ReservationValidationException::withViolations(
                ['No settlement changes detected: the selected settlement matches the current reservation state.'],
                'NOOP_SETTLEMENT_ADJUSTMENT'
            );
        }

        if ($preview->isZeroPrice && $currentPaymentStatusNorm !== 'approved') {
            throw ReservationValidationException::withViolations(
                ['Zero-price cancelled reservations can only be voided when erroneously marked as approved.'],
                'ZERO_PRICE_VOID_ONLY_FROM_APPROVED'
            );
        }

        $refundDelta = round($targetRefundedAmount - $currentRefunded, 2);

        // 6. Pre-Transaction Live Incremental Gateway Refund Dispatch (CRITICAL INVARIANT per ADR 0011)
        // Dispatches remote HTTP call strictly BEFORE opening database transaction to prevent row lock contention.
        $receipt = null;
        $mpRefundId = null;
        if ($request->dispatchGatewayRefund) {
            if (!$isOnlinePayment) {
                throw ReservationValidationException::withViolations(
                    ['Live gateway refund dispatch requires a Mercado Pago payment ID.'],
                    'GATEWAY_REFUND_REQUIRES_PAYMENT_ID'
                );
            }
            if ($refundDelta < 0.005) {
                throw ReservationValidationException::withViolations(
                    ['Live gateway refund dispatch is only permitted when increasing the refunded amount.'],
                    'GATEWAY_REFUND_REQUIRES_POSITIVE_DELTA'
                );
            }

            $idempotencyKey = ($request->idempotencyKey !== null && trim($request->idempotencyKey) !== '')
                ? trim($request->idempotencyKey)
                : sprintf('ref_adj_%s_%d', $reservationUid, (int) round($targetRefundedAmount));

            $receipt = $this->paymentGateway->issueRefund($mpPaymentId, $refundDelta, $idempotencyKey);
            $mpRefundId = $receipt->refundId;
        }

        // 7. Guest Cancellation Notice Opt-In & Suppression Rules (Law 1581 PII, placeholder/external email, void)
        $effectiveSendEmail = $request->sendCancellationEmail
            && !$request->targetMode->isVoid()
            && $preview->emailNotificationAllowed;

        // 8. Atomic Local Persistence, Append-Only Refund Ledger, Note, and Audit Log
        $tz = new DateTimeZone('America/Bogota');
        $now = ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);

        /** @var array{0: Reservation, 1: int|null} $transactionResult */
        $transactionResult = $this->persistencePort->executeInTransaction(function () use (
            $reservation,
            $reservationUid,
            $reason,
            $request,
            $isOnlinePayment,
            $mpPaymentId,
            $mpRefundId,
            $verifiedGatewayRefunded,
            $currentPaymentStatusNorm,
            $currentRefunded,
            $previousPolicyRetention,
            $targetPaymentStatus,
            $targetRefundedAmount,
            $newPolicyRetention,
            $refundDelta,
            $effectiveSendEmail,
            $now
        ): array {
            $dateStr = $now->format('Y-m-d H:i');
            $gatewaySuffix = $mpRefundId !== null && trim($mpRefundId) !== ''
                ? sprintf(' | Gateway Refund: %s', $mpRefundId)
                : '';
            $adjustmentNote = sprintf(
                '[Settlement Adjusted %s] %s (Mode: %s | Payment Status: %s -> %s | Refunded: COP %s -> COP %s | Policy Retention: COP %s -> COP %s%s)',
                $dateStr,
                $reason,
                $request->targetMode->value,
                $currentPaymentStatusNorm !== '' ? $currentPaymentStatusNorm : 'none',
                $targetPaymentStatus,
                number_format($currentRefunded, 2, '.', ''),
                number_format($targetRefundedAmount, 2, '.', ''),
                number_format($previousPolicyRetention, 2, '.', ''),
                number_format($newPolicyRetention, 2, '.', ''),
                $gatewaySuffix
            );

            $existingNotes = $reservation->notes !== null ? trim($reservation->notes) : '';
            $updatedNotes = $existingNotes !== '' ? $existingNotes . "\n" . $adjustmentNote : $adjustmentNote;

            $adjustedReservation = $reservation->withSettlementAdjustment(
                refundedAmount: $targetRefundedAmount,
                paymentStatus: $targetPaymentStatus,
                notes: $updatedNotes,
                updatedAt: $now
            );

            $saved = $this->persistencePort->save($adjustedReservation);

            // Strictly append-only refund ledger (positive approved rows, negative reversed rows, no row on zero delta).
            if (abs($refundDelta) >= 0.005) {
                $ledgerStatus = $refundDelta > 0.0 ? 'approved' : 'reversed';
                $ledgerSource = $request->dispatchGatewayRefund ? 'admin_pms' : 'admin_adjustment';
                $alreadyRecorded = $mpRefundId !== null
                    && trim($mpRefundId) !== ''
                    && $this->persistencePort->hasRefund($reservationUid, $mpRefundId);

                if (!$alreadyRecorded) {
                    $this->persistencePort->recordRefund([
                        'reservation_uid' => $reservationUid,
                        'mercadopago_refund_id' => $mpRefundId,
                        'mercadopago_payment_id' => $isOnlinePayment ? $mpPaymentId : 'offline',
                        'amount' => $refundDelta,
                        'status' => $ledgerStatus,
                        'reason' => $reason,
                        'source' => $ledgerSource,
                        'admin_user_id' => $request->actor?->adminUserId,
                    ]);
                }
            }

            $auditLogId = $this->auditPort->record(
                action: 'cancellation_settlement_adjusted',
                entityType: 'reservation',
                entityId: $reservationUid,
                payloadBefore: [
                    'status' => $reservation->status->value,
                    'payment_status' => $reservation->paymentStatus,
                    'refunded_amount' => $currentRefunded,
                    'policy_retention' => $previousPolicyRetention,
                ],
                payloadAfter: [
                    'status' => $saved->status->value,
                    'payment_status' => $targetPaymentStatus,
                    'refunded_amount' => $targetRefundedAmount,
                    'policy_retention' => $newPolicyRetention,
                    'refund_delta' => $refundDelta,
                    'settlement_mode' => $request->targetMode->value,
                    'reason' => $reason,
                    'dispatch_gateway_refund' => $request->dispatchGatewayRefund,
                    'mercadopago_refund_id' => $mpRefundId,
                    'verified_gateway_floor' => $verifiedGatewayRefunded,
                    'send_cancellation_email' => $effectiveSendEmail,
                ],
                actor: $request->actor
            );

            return [$saved, $auditLogId];
        });

        [$savedReservation, $auditLogId] = $transactionResult;

        $adjustmentResult = new CancellationSettlementAdjustmentResult(
            reservation: $savedReservation,
            refundReceipt: $receipt,
            refundDeltaCop: $refundDelta,
            newRefundedAmountCop: $targetRefundedAmount,
            newPolicyRetentionCop: $newPolicyRetention,
            emailSent: $effectiveSendEmail,
            auditLogId: $auditLogId
        );

        // 9. Post-Commit Domain Event Dispatch (guest email governed by $adjustmentResult->emailSent; host notice per ADR 0017)
        $this->eventPublisherPort->publishCancellationSettlementAdjusted(
            new CancellationSettlementAdjustedEvent(
                reservation: $savedReservation,
                actorContext: $request->actor ?? ActorContext::system(),
                adjustmentResult: $adjustmentResult,
                reason: $reason
            )
        );

        return $adjustmentResult;
    }

    private function evaluateSettlementAdjustmentEligibility(Reservation $reservation): ?string
    {
        if ($reservation->isConcluded()) {
            return sprintf('Reservation %s has already concluded past departure threshold (ADR 0009).', $reservation->reservationUid);
        }

        if ($reservation->status !== ReservationStatus::CANCELLED) {
            return sprintf(
                'Cancellation settlement adjustment is only allowed for cancelled reservations (current status: %s).',
                $reservation->status->value
            );
        }

        if ($reservation->isOwnerStay()) {
            return 'Cancellation settlement adjustment is not allowed for non-commercial owner stays.';
        }

        return null;
    }

    private function validateDates(string $checkIn, string $checkOut): void
    {
        $inTime = strtotime($checkIn);
        $outTime = strtotime($checkOut);

        if ($inTime === false || $outTime === false || $checkIn >= $checkOut) {
            throw ReservationValidationException::invalidDates(
                sprintf('Check-out date (%s) must be strictly after check-in date (%s)', $checkOut, $checkIn)
            );
        }
    }

    /**
     * Synchronizes individual external refund line items idempotently via PersistencePort.
     *
     * @param array<int, RefundLineItem> $refunds
     */
    private function syncExternalRefundItems(
        string $reservationUid,
        string $paymentId,
        array $refunds,
        float $fallbackTotalAmount
    ): void {
        if (!empty($refunds)) {
            foreach ($refunds as $item) {
                if ($item->refundId !== '' && $this->persistencePort->hasRefund($reservationUid, $item->refundId)) {
                    continue;
                }

                $this->persistencePort->recordRefund([
                    'reservation_uid' => $reservationUid,
                    'mercadopago_refund_id' => $item->refundId !== '' ? $item->refundId : null,
                    'mercadopago_payment_id' => $paymentId,
                    'amount' => $item->amount,
                    'status' => $item->status,
                    'reason' => 'External Refund Sync (Mercado Pago)',
                    'source' => 'mercadopago_webhook',
                    'admin_user_id' => null,
                ]);
            }
            return;
        }

        if ($fallbackTotalAmount > 0.0 && !$this->persistencePort->hasRefund($reservationUid, null, 'mercadopago_webhook')) {
            $this->persistencePort->recordRefund([
                'reservation_uid' => $reservationUid,
                'mercadopago_refund_id' => null,
                'mercadopago_payment_id' => $paymentId,
                'amount' => $fallbackTotalAmount,
                'status' => 'approved',
                'reason' => 'External Refund Sync (Mercado Pago)',
                'source' => 'mercadopago_webhook',
                'admin_user_id' => null,
            ]);
        }
    }

    private function recordResurrectionDefenseHit(
        Reservation $reservation,
        string $paymentId,
        PaymentDetails $details,
        ActorContext $actor,
        DateTimeImmutable $occurredAt
    ): void {
        try {
            $this->auditPort->record(
                action: PaymentSecurityAnomalyAlertService::EVENT_RESURRECTION_DEFENSE,
                entityType: 'reservation',
                entityId: $reservation->reservationUid,
                payloadBefore: [
                    'status' => $reservation->status->value,
                    'is_concluded' => $reservation->isConcluded(),
                    'payment_status' => $reservation->paymentStatus,
                ],
                payloadAfter: [
                    'payment_id' => $paymentId,
                    'payment_status' => $details->status,
                    'transaction_amount' => $details->transactionAmount,
                    'currency_id' => $details->currencyId,
                    'payment_method_id' => $details->paymentMethodId,
                ],
                actor: $actor
            );
        } catch (Throwable $e) {
            error_log('[Resurrection Defense Audit Error] ' . $e->getMessage());
        }

        if ($this->anomalyAlertService !== null) {
            $this->anomalyAlertService->notifyResurrectionDefense(
                reservation: $reservation,
                paymentDetails: $details,
                now: $occurredAt
            );
        }
    }

    private function trans(string $lang, string $section, string $key, string $fallback): string
    {
        if (isset($this->translations[$lang][$section][$key]) && is_string($this->translations[$lang][$section][$key])) {
            return $this->translations[$lang][$section][$key];
        }
        if (isset($this->translations['en'][$section][$key]) && is_string($this->translations['en'][$section][$key])) {
            return $this->translations['en'][$section][$key];
        }
        return $fallback;
    }
}
