<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Audit;

use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\Port\AuditPort;

/**
 * Bridges Admin Console AuditLogger to Domain AuditPort so audit_logger overrides
 * and transactional PDO failure propagation remain intact.
 */
final class AuditLoggerPortAdapter implements AuditPort
{
    public function __construct(
        private readonly AuditLogger $auditLogger
    ) {
    }

    public function record(
        string $action,
        string $entityType,
        string $entityId,
        ?array $payloadBefore = null,
        ?array $payloadAfter = null,
        ?ActorContext $actor = null
    ): ?int {
        $id = $this->auditLogger->record(
            action: $action,
            entityType: $entityType,
            entityId: $entityId,
            before: $payloadBefore,
            after: $payloadAfter,
            adminUserId: $actor?->adminUserId,
            ipAddress: $actor->ipAddress ?? '',
            userAgent: $actor?->userAgent
        );

        return $id > 0 ? $id : null;
    }
}
