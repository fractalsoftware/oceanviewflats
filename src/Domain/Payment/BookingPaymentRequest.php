<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Payment;

use JsonSerializable;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Security\PiiMasker;

/**
 * Immutable typed Data Transfer Object representing a booking payment checkout request.
 */
final class BookingPaymentRequest implements JsonSerializable
{
    public function __construct(
        public readonly string $propertyId,
        public readonly string $checkIn,
        public readonly string $checkOut,
        public readonly string $guestName,
        public readonly string $guestEmail,
        public readonly string $guestPhone,
        public readonly string $paymentMethodId,
        public readonly ?string $token = null,
        public readonly int $installments = 1,
        public readonly ?string $issuerId = null,
        public readonly ?string $identificationType = null,
        public readonly ?string $identificationNumber = null,
        public readonly ?string $financialInstitution = null,
        public readonly string $lang = 'en',
        public readonly ?string $clientIp = null,
        public readonly ?string $idempotencyKey = null,
        public readonly bool $privacyConsent = false,
        public readonly ?string $privacyPolicyVersion = null,
        public readonly ?string $reservationUid = null
    ) {
    }

    /**
     * Factory to build request from raw associative array.
     *
     * @param array<string, mixed> $data
     * @param string $lang
     * @param string|null $clientIp
     * @return self
     */
    public static function fromArray(array $data, string $lang = 'en', ?string $clientIp = null): self
    {
        $propertyId = self::sanitize((string) ($data['property_id'] ?? ''));
        $checkIn = self::sanitize((string) ($data['check_in'] ?? ''));
        $checkOut = self::sanitize((string) ($data['check_out'] ?? ''));
        $guestName = self::sanitize((string) ($data['guest_name'] ?? ''));
        $guestEmail = self::sanitize((string) ($data['guest_email'] ?? ($data['payer']['email'] ?? '')));
        $guestPhone = self::sanitize((string) ($data['guest_phone'] ?? ''));
        $paymentMethodId = self::sanitize((string) ($data['payment_method_id'] ?? ''));

        $token = isset($data['token']) && is_string($data['token']) && trim($data['token']) !== ''
            ? self::sanitize($data['token'])
            : null;
        if ($token === '') {
            $token = null;
        }

        $installments = isset($data['installments']) ? (int) $data['installments'] : 1;
        if ($installments < 1) {
            $installments = 1;
        }

        $issuerId = isset($data['issuer_id']) && (is_string($data['issuer_id']) || is_numeric($data['issuer_id']))
            ? self::sanitize((string) $data['issuer_id'])
            : null;
        if ($issuerId === '') {
            $issuerId = null;
        }

        $idType = null;
        if (isset($data['payer']['identification']['type']) && is_string($data['payer']['identification']['type'])) {
            $idType = self::sanitize($data['payer']['identification']['type']);
        } elseif (isset($data['identification_type']) && is_string($data['identification_type'])) {
            $idType = self::sanitize($data['identification_type']);
        }
        if ($idType === '') {
            $idType = null;
        }

        $idNumber = null;
        if (isset($data['payer']['identification']['number']) && (is_string($data['payer']['identification']['number']) || is_numeric($data['payer']['identification']['number']))) {
            $idNumber = self::sanitize((string) $data['payer']['identification']['number']);
        } elseif (isset($data['identification_number']) && (is_string($data['identification_number']) || is_numeric($data['identification_number']))) {
            $idNumber = self::sanitize((string) $data['identification_number']);
        }
        if ($idNumber === '') {
            $idNumber = null;
        }

        $financialInstitution = null;
        if (isset($data['transaction_details']['financial_institution']) && is_string($data['transaction_details']['financial_institution'])) {
            $financialInstitution = self::sanitize($data['transaction_details']['financial_institution']);
        } elseif (isset($data['financial_institution']) && is_string($data['financial_institution'])) {
            $financialInstitution = self::sanitize($data['financial_institution']);
        }
        if ($financialInstitution === '') {
            $financialInstitution = null;
        }

        $effectiveLang = isset($data['lang']) && is_string($data['lang']) && trim($data['lang']) !== ''
            ? strtolower(self::sanitize($data['lang']))
            : strtolower(self::sanitize($lang));

        $effectiveClientIp = isset($data['client_ip']) && is_string($data['client_ip']) && trim($data['client_ip']) !== ''
            ? self::sanitize($data['client_ip'])
            : ($clientIp !== null ? self::sanitize($clientIp) : null);
        if ($effectiveClientIp === '') {
            $effectiveClientIp = null;
        }

        $idempotencyKey = null;
        if (isset($data['idempotency_key']) && is_string($data['idempotency_key']) && trim($data['idempotency_key']) !== '') {
            $idempotencyKey = self::sanitize($data['idempotency_key']);
            if ($idempotencyKey === '') {
                $idempotencyKey = null;
            }
        }

        $reservationUid = null;
        if (isset($data['reservation_uid']) && is_string($data['reservation_uid']) && trim($data['reservation_uid']) !== '') {
            $reservationUid = self::sanitize($data['reservation_uid']);
            if ($reservationUid === '') {
                $reservationUid = null;
            }
        }

        $rawConsent = $data['privacy_consent'] ?? $data['privacyConsent'] ?? false;
        $privacyConsent = PiiMasker::isTruthyConsent($rawConsent);

        $rawPolicyVersion = $data['privacy_policy_version'] ?? $data['privacyPolicyVersion'] ?? null;
        $privacyPolicyVersion = is_string($rawPolicyVersion) && trim($rawPolicyVersion) !== ''
            ? self::sanitize($rawPolicyVersion)
            : ($privacyConsent ? Reservation::DEFAULT_PRIVACY_POLICY_VERSION : null);
        if ($privacyPolicyVersion === '') {
            $privacyPolicyVersion = $privacyConsent ? Reservation::DEFAULT_PRIVACY_POLICY_VERSION : null;
        }

        return new self(
            propertyId: $propertyId,
            checkIn: $checkIn,
            checkOut: $checkOut,
            guestName: $guestName,
            guestEmail: $guestEmail,
            guestPhone: $guestPhone,
            paymentMethodId: $paymentMethodId,
            token: $token,
            installments: $installments,
            issuerId: $issuerId,
            identificationType: $idType,
            identificationNumber: $idNumber,
            financialInstitution: $financialInstitution,
            lang: $effectiveLang,
            clientIp: $effectiveClientIp,
            idempotencyKey: $idempotencyKey,
            privacyConsent: $privacyConsent,
            privacyPolicyVersion: $privacyPolicyVersion,
            reservationUid: $reservationUid
        );
    }

    private static function sanitize(string $value): string
    {
        return htmlspecialchars(trim(stripslashes($value)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'property_id' => $this->propertyId,
            'check_in' => $this->checkIn,
            'check_out' => $this->checkOut,
            'guest_name' => $this->guestName,
            'guest_email' => $this->guestEmail,
            'guest_phone' => $this->guestPhone,
            'payment_method_id' => $this->paymentMethodId,
            'token' => $this->token,
            'installments' => $this->installments,
            'issuer_id' => $this->issuerId,
            'identification_type' => $this->identificationType,
            'identification_number' => $this->identificationNumber,
            'financial_institution' => $this->financialInstitution,
            'lang' => $this->lang,
            'client_ip' => $this->clientIp,
            'idempotency_key' => $this->idempotencyKey,
            'privacy_consent' => $this->privacyConsent,
            'privacy_policy_version' => $this->privacyPolicyVersion,
            'reservation_uid' => $this->reservationUid,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
