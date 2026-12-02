<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Payment;

use OceanViewFlats\Domain\Reservation\GatewayRefundException;
use OceanViewFlats\Domain\Reservation\RefundReceipt;
use Throwable;

/**
 * In-memory test stand-in implementing PaymentGatewayInterface.
 * Enables zero-network, sub-millisecond unit and integration testing across
 * payment capture, webhook verification, and pre-transaction refunds.
 */
final class InMemoryPaymentGateway implements PaymentGatewayInterface
{
    /**
     * @var list<PaymentIntent>
     */
    private array $recordedIntents = [];

    /**
     * @var array<string, PaymentDetails>
     */
    private array $payments = [];

    /**
     * @var array<string, RefundReceipt>
     */
    private array $issuedRefunds = [];

    /**
     * @var list<array{paymentId: string, amountCop: float, idempotencyKey: string}>
     */
    private array $refundCalls = [];

    private ?PaymentGatewayResult $stagedCreateResult = null;
    private ?RefundReceipt $stagedRefundReceipt = null;
    private ?Throwable $stagedException = null;
    private bool $shouldFailRefund = false;
    private int $refundFailureStatusCode = 428;
    private string $refundFailureReason = 'Simulated gateway refund failure';
    private ?string $refundFailureErrorCode = null;
    private int $nextRefundId = 998877;

    /**
     * Pre-stages an authoritative payment details record for getPayment().
     */
    public function stagePayment(PaymentDetails $details): void
    {
        $this->payments[$details->paymentId] = $details;
    }

    /**
     * Convenience helper to stage raw Mercado Pago JSON array into PaymentDetails.
     *
     * @param array<string, mixed> $data
     */
    public function stagePaymentArray(array $data): void
    {
        $this->stagePayment(PaymentDetails::fromArray($data));
    }

    /**
     * Pre-stages the next result returned by createPayment().
     */
    public function stageCreateResult(PaymentGatewayResult $result): void
    {
        $this->stagedCreateResult = $result;
    }

    /**
     * Pre-stages a custom RefundReceipt returned by issueRefund().
     */
    public function stageRefundReceipt(?RefundReceipt $receipt): self
    {
        $this->stagedRefundReceipt = $receipt;
        return $this;
    }

    /**
     * Pre-stages an exception to be thrown by createPayment() or getPayment().
     */
    public function stageException(Throwable $e): void
    {
        $this->stagedException = $e;
    }

    /**
     * Simulates a refund failure on issueRefund().
     */
    public function simulateRefundFailure(
        string $reason = 'Simulated gateway refund failure',
        int $statusCode = 502,
        ?string $errorCode = null
    ): self {
        $this->shouldFailRefund = true;
        $this->refundFailureReason = $reason;
        $this->refundFailureStatusCode = $statusCode;
        $this->refundFailureErrorCode = $errorCode;
        return $this;
    }

    public function simulateRefundSuccess(): self
    {
        $this->shouldFailRefund = false;
        return $this;
    }

    /**
     * @return list<PaymentIntent>
     */
    public function getRecordedIntents(): array
    {
        return $this->recordedIntents;
    }

    /**
     * @return array<string, RefundReceipt>
     */
    public function getIssuedRefunds(): array
    {
        return $this->issuedRefunds;
    }

    /**
     * @return list<array{paymentId: string, amountCop: float, idempotencyKey: string}>
     */
    public function getRefundCalls(): array
    {
        return $this->refundCalls;
    }

    /**
     * Clears all recorded intents, refunds, and staged responses.
     */
    public function clear(): void
    {
        $this->recordedIntents = [];
        $this->payments = [];
        $this->issuedRefunds = [];
        $this->refundCalls = [];
        $this->stagedCreateResult = null;
        $this->stagedRefundReceipt = null;
        $this->stagedException = null;
        $this->shouldFailRefund = false;
        $this->refundFailureStatusCode = 428;
        $this->refundFailureReason = 'Simulated gateway refund failure';
        $this->refundFailureErrorCode = null;
    }

    /**
     * @inheritDoc
     */
    public function createPayment(PaymentIntent $intent): PaymentGatewayResult
    {
        if ($this->stagedException !== null) {
            throw $this->stagedException;
        }

        $this->recordedIntents[] = $intent;

        if ($this->stagedCreateResult !== null) {
            return $this->stagedCreateResult;
        }

        $syntheticPaymentId = 'mock_pay_' . ($intent->reservationUid !== '' ? $intent->reservationUid : uniqid());
        $raw = [
            'id' => $syntheticPaymentId,
            'status' => 'approved',
            'status_detail' => 'accredited',
            'currency_id' => 'COP',
            'external_reference' => $intent->reservationUid,
            'transaction_amount' => $intent->transactionAmount,
            'payment_method_id' => $intent->paymentMethodId,
        ];

        $result = new PaymentGatewayResult(
            success: true,
            paymentId: $syntheticPaymentId,
            status: 'approved',
            statusDetail: 'accredited',
            paymentMethodId: $intent->paymentMethodId,
            transactionAmount: $intent->transactionAmount,
            rawResponse: $raw
        );

        $this->payments[$syntheticPaymentId] = PaymentDetails::fromArray($raw);

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function getPayment(string $paymentId): PaymentDetails
    {
        if ($this->stagedException !== null) {
            throw $this->stagedException;
        }

        $cleanPaymentId = trim($paymentId);
        if (isset($this->payments[$cleanPaymentId])) {
            return $this->payments[$cleanPaymentId];
        }

        throw new PaymentGatewayException(
            "Payment {$cleanPaymentId} not found in in-memory gateway store",
            404,
            'payment_not_found'
        );
    }

    /**
     * @inheritDoc
     */
    public function issueRefund(string $paymentId, float $amountCop, string $idempotencyKey): RefundReceipt
    {
        $this->refundCalls[] = [
            'paymentId' => $paymentId,
            'amountCop' => $amountCop,
            'idempotencyKey' => $idempotencyKey,
        ];

        if ($this->shouldFailRefund) {
            $reason = $this->refundFailureErrorCode !== null || $this->refundFailureStatusCode !== 502
                ? MercadoPagoPaymentGateway::formatRefundErrorMessage(
                    $this->refundFailureReason,
                    $this->refundFailureStatusCode,
                    $this->refundFailureErrorCode
                )
                : $this->refundFailureReason;

            throw GatewayRefundException::forPayment($paymentId, $amountCop, $reason);
        }

        if ($this->stagedRefundReceipt !== null) {
            $receipt = $this->stagedRefundReceipt;
            $this->issuedRefunds[$idempotencyKey] = $receipt;
            return $receipt;
        }

        $refundId = (string) ($this->nextRefundId++);
        $receipt = new RefundReceipt(
            refundId: $refundId,
            paymentId: $paymentId,
            amountCop: $amountCop,
            status: 'approved',
            idempotencyKey: $idempotencyKey,
            rawResponse: [
                'id' => $refundId,
                'payment_id' => $paymentId,
                'amount' => $amountCop,
                'status' => 'approved',
                'date_created' => date('c'),
            ]
        );

        $this->issuedRefunds[$idempotencyKey] = $receipt;
        return $receipt;
    }
}
