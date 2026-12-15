<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * PDO-backed repository for the PII-free admin_notification_deliveries ledger (ADR 0017).
 *
 * All queries strictly avoid duplicate named parameters for MySQL native prepared statements
 * and StrictMysqlPdo compatibility.
 */
final class PdoAdminNotificationDeliveryRepository implements AdminNotificationDeliveryRepositoryInterface
{
    private const MAX_DEDUPE_KEY_LEN = 191;
    private const MAX_RECIPIENT_SCOPE_LEN = 64;
    private const MAX_CATEGORY_LEN = 64;
    private const MAX_EVENT_TYPE_LEN = 64;
    private const MAX_MASKED_EMAIL_LEN = 120;
    private const MAX_SUBJECT_LEN = 255;
    private const MAX_ERROR_LEN = 1000;

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    public function findByDedupeKeyAndScope(string $dedupeKey, string $recipientScope): ?AdminNotificationDeliveryRecord
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, dedupe_key, recipient_scope, category, event_type, recipient_user_id, '
            . 'recipient_email_masked, subject, status, error_message, created_at '
            . 'FROM admin_notification_deliveries '
            . 'WHERE dedupe_key = :dedupe_key AND recipient_scope = :recipient_scope '
            . 'LIMIT 1'
        );
        $stmt->execute([
            ':dedupe_key' => $this->truncate($dedupeKey, self::MAX_DEDUPE_KEY_LEN),
            ':recipient_scope' => $this->truncate($recipientScope, self::MAX_RECIPIENT_SCOPE_LEN),
        ]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return AdminNotificationDeliveryRecord::fromRow($row);
    }

    /**
     * @param list<string>|null $statuses
     */
    public function hasDelivery(string $dedupeKey, string $recipientScope, ?array $statuses = null): bool
    {
        $conditions = [
            'dedupe_key = :dedupe_key',
            'recipient_scope = :recipient_scope',
        ];
        $params = [
            ':dedupe_key' => $this->truncate($dedupeKey, self::MAX_DEDUPE_KEY_LEN),
            ':recipient_scope' => $this->truncate($recipientScope, self::MAX_RECIPIENT_SCOPE_LEN),
        ];

        $this->appendStatusFilter($conditions, $params, $statuses);

        $sql = 'SELECT 1 FROM admin_notification_deliveries WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param list<string>|null $statuses
     */
    public function hasDedupeKey(string $dedupeKey, ?array $statuses = null): bool
    {
        $conditions = ['dedupe_key = :dedupe_key'];
        $params = [':dedupe_key' => $this->truncate($dedupeKey, self::MAX_DEDUPE_KEY_LEN)];

        $this->appendStatusFilter($conditions, $params, $statuses);

        $sql = 'SELECT 1 FROM admin_notification_deliveries WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param list<string> $statuses
     */
    public function hasRecentDelivery(
        string $eventType,
        DateTimeImmutable $since,
        ?string $dedupeKeyPrefix = null,
        ?string $recipientScope = null,
        array $statuses = [self::STATUS_SENT]
    ): bool {
        $conditions = [
            'event_type = :event_type',
            'created_at >= :since',
        ];
        $params = [
            ':event_type' => $this->truncate($eventType, self::MAX_EVENT_TYPE_LEN),
            ':since' => $since->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s'),
        ];

        if ($dedupeKeyPrefix !== null && $dedupeKeyPrefix !== '') {
            $conditions[] = "dedupe_key LIKE :dedupe_prefix ESCAPE '!'";
            $params[':dedupe_prefix'] = $this->escapeLikePrefix($dedupeKeyPrefix) . '%';
        }

        if ($recipientScope !== null && $recipientScope !== '') {
            $conditions[] = 'recipient_scope = :recipient_scope';
            $params[':recipient_scope'] = $this->truncate($recipientScope, self::MAX_RECIPIENT_SCOPE_LEN);
        }

        $this->appendStatusFilter($conditions, $params, $statuses);

        $sql = 'SELECT 1 FROM admin_notification_deliveries WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param list<string>|null $statuses
     */
    public function countRecentDeliveries(
        string $eventType,
        DateTimeImmutable $since,
        ?string $dedupeKeyPrefix = null,
        ?array $statuses = null
    ): int {
        $conditions = [
            'event_type = :event_type',
            'created_at >= :since',
        ];
        $params = [
            ':event_type' => $this->truncate($eventType, self::MAX_EVENT_TYPE_LEN),
            ':since' => $since->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s'),
        ];

        if ($dedupeKeyPrefix !== null && $dedupeKeyPrefix !== '') {
            $conditions[] = "dedupe_key LIKE :dedupe_prefix ESCAPE '!'";
            $params[':dedupe_prefix'] = $this->escapeLikePrefix($dedupeKeyPrefix) . '%';
        }

        $this->appendStatusFilter($conditions, $params, $statuses);

        $sql = 'SELECT COUNT(*) FROM admin_notification_deliveries WHERE ' . implode(' AND ', $conditions);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param list<string>|null $statuses
     */
    public function findLatestByDedupeKeyPrefix(
        string $dedupeKeyPrefix,
        ?string $recipientScope = null,
        ?array $statuses = null
    ): ?AdminNotificationDeliveryRecord {
        $conditions = ["dedupe_key LIKE :dedupe_prefix ESCAPE '!'"];
        $params = [':dedupe_prefix' => $this->escapeLikePrefix($dedupeKeyPrefix) . '%'];

        if ($recipientScope !== null && $recipientScope !== '') {
            $conditions[] = 'recipient_scope = :recipient_scope';
            $params[':recipient_scope'] = $this->truncate($recipientScope, self::MAX_RECIPIENT_SCOPE_LEN);
        }

        $this->appendStatusFilter($conditions, $params, $statuses);

        $sql = 'SELECT id, dedupe_key, recipient_scope, category, event_type, recipient_user_id, '
            . 'recipient_email_masked, subject, status, error_message, created_at '
            . 'FROM admin_notification_deliveries '
            . 'WHERE ' . implode(' AND ', $conditions) . ' '
            . 'ORDER BY created_at DESC, id DESC '
            . 'LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return AdminNotificationDeliveryRecord::fromRow($row);
    }

    public function record(
        string $dedupeKey,
        string $recipientScope,
        NotificationCategory $category,
        string $eventType,
        ?int $recipientUserId,
        string $recipientEmailMasked,
        string $subject,
        string $status,
        ?string $errorMessage = null,
        ?DateTimeImmutable $createdAt = null
    ): AdminNotificationDeliveryRecord {
        $cleanDedupeKey = $this->truncate($dedupeKey, self::MAX_DEDUPE_KEY_LEN);
        $cleanScope = $this->truncate($recipientScope, self::MAX_RECIPIENT_SCOPE_LEN);
        $cleanCategory = $this->truncate($category->value, self::MAX_CATEGORY_LEN);
        $cleanEventType = $this->truncate($eventType, self::MAX_EVENT_TYPE_LEN);
        $cleanMaskedEmail = $this->truncate($recipientEmailMasked !== '' ? $recipientEmailMasked : '****', self::MAX_MASKED_EMAIL_LEN);
        $cleanSubject = $this->truncate($this->sanitizeSingleLine($subject), self::MAX_SUBJECT_LEN);
        $cleanStatus = in_array($status, [self::STATUS_SENT, self::STATUS_FAILED, self::STATUS_SUPPRESSED], true)
            ? $status
            : self::STATUS_FAILED;
        $cleanError = $errorMessage !== null && trim($errorMessage) !== ''
            ? $this->truncate($this->sanitizeSingleLine($errorMessage), self::MAX_ERROR_LEN)
            : null;
        $timestamp = ($createdAt ?? new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))
            ->setTimezone(new DateTimeZone('America/Bogota'))
            ->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO admin_notification_deliveries (
                dedupe_key,
                recipient_scope,
                category,
                event_type,
                recipient_user_id,
                recipient_email_masked,
                subject,
                status,
                error_message,
                created_at
            ) VALUES (
                :dedupe_key,
                :recipient_scope,
                :category,
                :event_type,
                :recipient_user_id,
                :recipient_email_masked,
                :subject,
                :status,
                :error_message,
                :created_at
            )'
        );

        $stmt->execute([
            ':dedupe_key' => $cleanDedupeKey,
            ':recipient_scope' => $cleanScope,
            ':category' => $cleanCategory,
            ':event_type' => $cleanEventType,
            ':recipient_user_id' => $recipientUserId,
            ':recipient_email_masked' => $cleanMaskedEmail,
            ':subject' => $cleanSubject,
            ':status' => $cleanStatus,
            ':error_message' => $cleanError,
            ':created_at' => $timestamp,
        ]);

        $id = (int) $this->pdo->lastInsertId();

        return new AdminNotificationDeliveryRecord(
            id: $id > 0 ? $id : null,
            dedupeKey: $cleanDedupeKey,
            recipientScope: $cleanScope,
            category: $cleanCategory,
            eventType: $cleanEventType,
            recipientUserId: $recipientUserId,
            recipientEmailMasked: $cleanMaskedEmail,
            subject: $cleanSubject,
            status: $cleanStatus,
            errorMessage: $cleanError,
            createdAt: $timestamp
        );
    }

    /**
     * @return list<AdminNotificationDeliveryRecord>
     */
    public function listRecent(
        int $limit = 50,
        ?string $category = null,
        ?string $status = null
    ): array {
        $boundedLimit = max(1, min(200, $limit));
        $conditions = ['event_type <> :internal_alert_state'];
        $params = [':internal_alert_state' => self::EVENT_TYPE_ALERT_STATE];

        if ($category !== null && $category !== '' && $category !== 'all') {
            $conditions[] = 'category = :category';
            $params[':category'] = $this->truncate($category, self::MAX_CATEGORY_LEN);
        }

        if ($status !== null && $status !== '' && $status !== 'all') {
            $conditions[] = 'status = :status';
            $params[':status'] = $status;
        }

        $where = 'WHERE ' . implode(' AND ', $conditions) . ' ';
        $sql = 'SELECT id, dedupe_key, recipient_scope, category, event_type, recipient_user_id, '
            . 'recipient_email_masked, subject, status, error_message, created_at '
            . 'FROM admin_notification_deliveries '
            . $where
            . 'ORDER BY created_at DESC, id DESC '
            . 'LIMIT :limit';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $boundedLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): AdminNotificationDeliveryRecord => AdminNotificationDeliveryRecord::fromRow($row),
            $rows
        );
    }

    /**
     * @param list<string> $conditions
     * @param array<string, mixed> $params
     * @param list<string>|null $statuses
     */
    private function appendStatusFilter(array &$conditions, array &$params, ?array $statuses): void
    {
        if ($statuses === null || $statuses === []) {
            return;
        }

        $placeholders = [];
        foreach ($statuses as $idx => $status) {
            $key = ':status_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $status;
        }

        $conditions[] = 'status IN (' . implode(', ', $placeholders) . ')';
    }

    private function escapeLikePrefix(string $prefix): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix);
    }

    private function sanitizeSingleLine(string $value): string
    {
        $sanitized = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', ' ', $value);

        return trim($sanitized ?? $value);
    }

    private function truncate(string $value, int $maxLength): string
    {
        if (function_exists('mb_substr') && mb_strlen($value, 'UTF-8') > $maxLength) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }

        if (strlen($value) > $maxLength) {
            return substr($value, 0, $maxLength);
        }

        return $value;
    }
}
