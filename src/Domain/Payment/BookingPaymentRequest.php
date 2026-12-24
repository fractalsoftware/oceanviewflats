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
        $propertyId = self::sanitize(self::scalarString($data['property_id'] ?? ''));
        $checkIn = self::sanitize(self::scalarString($data['check_in'] ?? ''));
        $checkOut = self::sanitize(self::scalarString($data['check_out'] ?? ''));
        $guestName = self::sanitize(self::scalarString($data['guest_name'] ?? ''));
        $payer = isset($data['payer']) && is_array($data['payer']) ? $data['payer'] : [];
        $guestEmailRaw = array_key_exists('guest_email', $data) && $data['guest_email'] !== null
            ? $data['guest_email']
            : ($payer['email'] ?? '');
        $guestEmail = self::sanitize(self::scalarString($guestEmailRaw));
        $guestPhone = self::sanitize(self::scalarString($data['guest_phone'] ?? ''));
        $paymentMethodId = self::sanitize(self::scalarString($data['payment_method_id'] ?? ''));

        $token = isset($data['token']) && is_string($data['token']) && trim($data['token']) !== ''
            ? self::sanitize($data['token'])
            : null;
        if ($token === '') {
            $token = null;
        }

        $installments = isset($data['installments']) && is_numeric($data['installments'])
            ? (int) $data['installments']
            : 1;
        if ($installments < 1) {
            $installments = 1;
        }

        $issuerId = self::optionalScalarString($data['issuer_id'] ?? null);

        $payerIdentification = isset($payer['identification']) && is_array($payer['identification'])
            ? $payer['identification']
            : [];

        $idType = null;
        if (isset($payerIdentification['type']) && is_string($payerIdentification['type'])) {
            $idType = self::sanitize($payerIdentification['type']);
        } elseif (isset($data['identification_type']) && is_string($data['identification_type'])) {
            $idType = self::sanitize($data['identification_type']);
        }
        if ($idType === '') {
            $idType = null;
        }

        $idNumber = self::optionalScalarString($payerIdentification['number'] ?? null)
            ?? self::optionalScalarString($data['identification_number'] ?? null);

        $transactionDetails = isset($data['transaction_details']) && is_array($data['transaction_details'])
            ? $data['transaction_details']
            : [];
        $financialInstitution = null;
        if (isset($transactionDetails['financial_institution']) && is_string($transactionDetails['financial_institution'])) {
            $financialInstitution = self::sanitize($transactionDetails['financial_institution']);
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

    private static function scalarString(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    private static function optionalScalarString(mixed $value): ?string
    {
        $sanitized = self::sanitize(self::scalarString($value));

        return $sanitized !== '' ? $sanitized : null;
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
