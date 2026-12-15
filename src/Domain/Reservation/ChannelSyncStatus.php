<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;

/**
 * Value object representing the health, synchronization timestamps, and metrics
 * for an inbound Online Travel Agency (Airbnb) calendar feed (ADR 0002).
 */
final class ChannelSyncStatus implements JsonSerializable
{
    public const STATUS_HEALTHY = 'healthy';
    public const STATUS_DEGRADED = 'degraded';
    public const STATUS_ERROR = 'error';

    public const ALERT_STATE_HEALTHY = 'healthy';
    public const ALERT_STATE_DEGRADED = 'alerted_degraded';
    public const ALERT_STATE_ERROR = 'alerted_error';

    private const VALID_ALERT_STATES = [
        self::ALERT_STATE_HEALTHY,
        self::ALERT_STATE_DEGRADED,
        self::ALERT_STATE_ERROR,
    ];

    public function __construct(
        private readonly string $propertyId,
        private readonly string $status,
        private readonly ?string $lastSyncedAt,
        private readonly string $lastAttemptedAt,
        private readonly ?int $httpCode,
        private readonly int $blockedNightsCount,
        private readonly ?string $errorMessage = null,
        private readonly ?string $initiatedBy = null,
        private readonly ?string $feedUrl = null,
        private readonly int $consecutiveFailures = 0,
        private readonly string $alertState = self::ALERT_STATE_HEALTHY,
    ) {
        if (!in_array($this->status, [self::STATUS_HEALTHY, self::STATUS_DEGRADED, self::STATUS_ERROR], true)) {
            throw new InvalidArgumentException("Invalid channel sync status: {$this->status}");
        }

        if ($this->consecutiveFailures < 0) {
            throw new InvalidArgumentException("Consecutive failures cannot be negative: {$this->consecutiveFailures}");
        }

        if (!in_array($this->alertState, self::VALID_ALERT_STATES, true)) {
            throw new InvalidArgumentException("Invalid channel sync alert state: {$this->alertState}");
        }
    }

    /**
     * Reconstruct a ChannelSyncStatus instance from raw array data.
     * Backward-compatible with legacy channel_sync_status.json payloads lacking
     * consecutive_failures or alert_state fields.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $property = (string) ($data['property'] ?? $data['property_id'] ?? '');
        $status = (string) ($data['status'] ?? self::STATUS_ERROR);
        $lastSyncedAt = isset($data['last_synced_at']) && is_string($data['last_synced_at'])
            ? $data['last_synced_at']
            : null;
        $lastAttemptedAt = (string) ($data['last_attempted_at'] ?? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeImmutable::ATOM));
        $httpCode = isset($data['http_code']) && is_numeric($data['http_code'])
            ? (int) $data['http_code']
            : null;
        $blockedNightsCount = (int) ($data['blocked_nights_count'] ?? 0);
        $errorMessage = isset($data['error_message']) && is_string($data['error_message'])
            ? $data['error_message']
            : null;
        $initiatedBy = isset($data['initiated_by']) && is_string($data['initiated_by'])
            ? $data['initiated_by']
            : null;
        $feedUrl = isset($data['feed_url']) && is_string($data['feed_url'])
            ? $data['feed_url']
            : null;
        $consecutiveFailures = isset($data['consecutive_failures']) && is_numeric($data['consecutive_failures'])
            ? max(0, (int) $data['consecutive_failures'])
            : 0;
        $rawAlertState = isset($data['alert_state']) && is_string($data['alert_state'])
            ? $data['alert_state']
            : self::ALERT_STATE_HEALTHY;
        $alertState = in_array($rawAlertState, self::VALID_ALERT_STATES, true)
            ? $rawAlertState
            : self::ALERT_STATE_HEALTHY;

        return new self(
            propertyId: $property,
            status: $status,
            lastSyncedAt: $lastSyncedAt,
            lastAttemptedAt: $lastAttemptedAt,
            httpCode: $httpCode,
            blockedNightsCount: $blockedNightsCount,
            errorMessage: $errorMessage,
            initiatedBy: $initiatedBy,
            feedUrl: $feedUrl,
            consecutiveFailures: $consecutiveFailures,
            alertState: $alertState,
        );
    }

    public function getPropertyId(): string
    {
        return $this->propertyId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getLastSyncedAt(): ?string
    {
        return $this->lastSyncedAt;
    }

    public function getLastAttemptedAt(): string
    {
        return $this->lastAttemptedAt;
    }

    public function getHttpCode(): ?int
    {
        return $this->httpCode;
    }

    public function getBlockedNightsCount(): int
    {
        return $this->blockedNightsCount;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function getInitiatedBy(): ?string
    {
        return $this->initiatedBy;
    }

    public function getFeedUrl(): ?string
    {
        return $this->feedUrl;
    }

    public function getConsecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }

    public function getAlertState(): string
    {
        return $this->alertState;
    }

    public function isAlerted(): bool
    {
        return $this->alertState !== self::ALERT_STATE_HEALTHY;
    }

    public function withAlertState(string $alertState): self
    {
        return new self(
            propertyId: $this->propertyId,
            status: $this->status,
            lastSyncedAt: $this->lastSyncedAt,
            lastAttemptedAt: $this->lastAttemptedAt,
            httpCode: $this->httpCode,
            blockedNightsCount: $this->blockedNightsCount,
            errorMessage: $this->errorMessage,
            initiatedBy: $this->initiatedBy,
            feedUrl: $this->feedUrl,
            consecutiveFailures: $this->consecutiveFailures,
            alertState: $alertState,
        );
    }

    public function isHealthy(): bool
    {
        return $this->status === self::STATUS_HEALTHY;
    }

    public function isDegraded(): bool
    {
        return $this->status === self::STATUS_DEGRADED;
    }

    public function isError(): bool
    {
        return $this->status === self::STATUS_ERROR;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'property' => $this->propertyId,
            'status' => $this->status,
            'last_synced_at' => $this->lastSyncedAt,
            'last_attempted_at' => $this->lastAttemptedAt,
            'http_code' => $this->httpCode,
            'blocked_nights_count' => $this->blockedNightsCount,
            'error_message' => $this->errorMessage,
            'initiated_by' => $this->initiatedBy,
            'feed_url' => $this->feedUrl,
            'consecutive_failures' => $this->consecutiveFailures,
            'alert_state' => $this->alertState,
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
