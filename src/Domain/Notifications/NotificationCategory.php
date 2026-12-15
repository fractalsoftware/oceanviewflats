<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

/**
 * Canonical Admin Notification categories and send-time RBAC role ceilings (ADR 0017).
 *
 * Independent of OceanViewFlats\Admin\* so core domain services remain decoupled
 * from the Admin Console HTTP layer.
 */
enum NotificationCategory: string
{
    case OPERATIONAL_DIGEST = 'operational_digest';
    case IMMEDIATE_OPERATIONAL_ALERTS = 'immediate_operational_alerts';
    case TRANSACTIONAL_HOST_NOTICES = 'transactional_host_notices';
    case FINANCIAL_PARAFISCAL_REPORTS = 'financial_parafiscal_reports';
    case PAYMENT_SECURITY_ANOMALIES = 'payment_security_anomalies';

    /**
     * Canonical role strings eligible to receive notifications in this category.
     *
     * @return list<string>
     */
    public function eligibleRoles(): array
    {
        return match ($this) {
            self::OPERATIONAL_DIGEST,
            self::IMMEDIATE_OPERATIONAL_ALERTS,
            self::TRANSACTIONAL_HOST_NOTICES => ['superadmin', 'admin', 'manager'],
            self::FINANCIAL_PARAFISCAL_REPORTS,
            self::PAYMENT_SECURITY_ANOMALIES => ['superadmin', 'admin'],
        };
    }

    /**
     * Evaluates send-time role ceiling eligibility (fail-closed for viewer/unknown roles).
     */
    public function isRoleEligible(string $role): bool
    {
        $normalized = strtolower(trim($role));

        return in_array($normalized, $this->eligibleRoles(), true);
    }

    /**
     * Returns true when this category is restricted exclusively to privileged roles (superadmin/admin).
     */
    public function isPrivilegedOnly(): bool
    {
        return match ($this) {
            self::FINANCIAL_PARAFISCAL_REPORTS,
            self::PAYMENT_SECURITY_ANOMALIES => true,
            default => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::OPERATIONAL_DIGEST => 'Operational Digest',
            self::IMMEDIATE_OPERATIONAL_ALERTS => 'Immediate Operational Alerts',
            self::TRANSACTIONAL_HOST_NOTICES => 'Transactional Host Notices',
            self::FINANCIAL_PARAFISCAL_REPORTS => 'Financial & Parafiscal Reports',
            self::PAYMENT_SECURITY_ANOMALIES => 'Payment & Security Anomalies',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::OPERATIONAL_DIGEST => 'Daily 07:00 COT briefing of 48h check-ins, check-outs, turnovers, maintenance blocks, and active operational alerts (silent on quiet days).',
            self::IMMEDIATE_OPERATIONAL_ALERTS => 'Real-time alerts for condominium clearance failures, channel sync outages and recoveries, and guest email fulfillment failures.',
            self::TRANSACTIONAL_HOST_NOTICES => 'Host notices for contact inquiries, pending holds, confirmed reservations, guest registry reports, and reservation cancellations.',
            self::FINANCIAL_PARAFISCAL_REPORTS => 'Monthly 1st-of-month executive financial digest covering KPI deltas, expense and source splits, unpriced External Reservations (Airbnb), and FONTUR parafiscal settlements.',
            self::PAYMENT_SECURITY_ANOMALIES => 'Immediate alerts for Resurrection Defense late-payment hits, external refunds, webhook security anomalies, and admin login lockouts.',
        };
    }

    public function cadenceLabel(): string
    {
        return match ($this) {
            self::OPERATIONAL_DIGEST => 'Daily 07:00 COT',
            self::IMMEDIATE_OPERATIONAL_ALERTS => 'Real-time',
            self::TRANSACTIONAL_HOST_NOTICES => 'Event-driven',
            self::FINANCIAL_PARAFISCAL_REPORTS => 'Monthly 08:00 COT',
            self::PAYMENT_SECURITY_ANOMALIES => 'Real-time (Privileged)',
        };
    }

    public function eligibleRolesLabel(): string
    {
        return $this->isPrivilegedOnly()
            ? 'Superadmin, Admin only'
            : 'Superadmin, Admin, Manager';
    }

    /**
     * Returns all categories permitted for the given role string.
     *
     * @return list<self>
     */
    public static function eligibleForRole(string $role): array
    {
        $eligible = [];
        foreach (self::cases() as $category) {
            if ($category->isRoleEligible($role)) {
                $eligible[] = $category;
            }
        }

        return $eligible;
    }

    /**
     * Returns all canonical string values.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $category): string => $category->value, self::cases());
    }
}
