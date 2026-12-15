<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Reservation;

use DateTimeImmutable;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillment;
use OceanViewFlats\Domain\Fulfillment\BookingFulfillmentInterface;
use OceanViewFlats\Domain\Fulfillment\CancellationEmailRenderer;
use OceanViewFlats\Domain\Fulfillment\CancellationEmailRendererInterface;
use OceanViewFlats\Domain\Fulfillment\DirectHoldEmailRendererInterface;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\PhpMailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Payment\MercadoPagoPaymentGateway;
use OceanViewFlats\Domain\Payment\PaymentGatewayInterface;
use OceanViewFlats\Domain\Payment\PendingPaymentEmailRendererInterface;
use OceanViewFlats\Domain\Quote\QuoteEngine;
use OceanViewFlats\Domain\Quote\QuoteEngineInterface;
use OceanViewFlats\Domain\Reservation\MaintenanceBlockSourceInterface;
use OceanViewFlats\Domain\Reservation\Port\AuditPort;
use OceanViewFlats\Domain\Reservation\Port\LifecycleEventPublisherPort;
use OceanViewFlats\Domain\Reservation\Port\ReservationPersistencePort;
use OceanViewFlats\Domain\Reservation\ReservationLedger;
use OceanViewFlats\Domain\Reservation\ReservationLedgerInterface;
use OceanViewFlats\Domain\Reservation\ReservationLifecycleEngine;
use OceanViewFlats\Domain\Reservation\ReservationLifecycleEngineInterface;
use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;
use OceanViewFlats\Domain\Support\PublicUrlBuilder;
use OceanViewFlats\Infrastructure\Reservation\InMemory\InMemoryAuditAdapter;
use OceanViewFlats\Infrastructure\Reservation\InMemory\InMemoryReservationPersistenceAdapter;
use PDO;

/**
 * Infrastructure factory for composing ReservationLifecycleEngine with production
 * or in-memory adapters, preserving strict downward Hexagonal dependencies.
 */
final class ReservationLifecycleEngineFactory
{
    /**
     * Instantiates engine with standard infrastructure adapters and PDO connection.
     *
     * @param ?PDO $pdo
     * @param array<string, mixed> $options
     */
    public static function create(?PDO $pdo = null, array $options = []): ReservationLifecycleEngineInterface
    {
        $repository = isset($options['repository']) && $options['repository'] instanceof ReservationRepositoryInterface
            ? $options['repository']
            : null;

        $persistence = isset($options['persistencePort']) && $options['persistencePort'] instanceof ReservationPersistencePort
            ? $options['persistencePort']
            : ($pdo !== null
                ? new PdoReservationPersistenceAdapter($pdo, $repository)
                : new InMemoryReservationPersistenceAdapter([], $repository));

        $paymentGateway = null;
        if (isset($options['paymentGateway']) && $options['paymentGateway'] instanceof PaymentGatewayInterface) {
            $paymentGateway = $options['paymentGateway'];
        } elseif (isset($options['gateway']) && $options['gateway'] instanceof PaymentGatewayInterface) {
            $paymentGateway = $options['gateway'];
        }

        if ($paymentGateway === null) {
            $accessToken = isset($options['mpAccessToken']) && is_string($options['mpAccessToken'])
                ? $options['mpAccessToken']
                : self::resolveMercadoPagoAccessToken();
            $paymentGateway = new MercadoPagoPaymentGateway($accessToken);
        }

        $audit = isset($options['auditPort']) && $options['auditPort'] instanceof AuditPort
            ? $options['auditPort']
            : ($pdo !== null
                ? new PdoAuditAdapter($pdo)
                : new InMemoryAuditAdapter());

        $publicSiteUrl = isset($options['publicSiteUrl']) && is_string($options['publicSiteUrl'])
            ? $options['publicSiteUrl']
            : self::resolvePublicSiteUrl();

        $hostNotificationEmail = isset($options['hostNotificationEmail']) && is_string($options['hostNotificationEmail'])
            ? $options['hostNotificationEmail']
            : null;

        $emailSender = null;
        if (isset($options['emailSender']) && $options['emailSender'] instanceof EmailSenderInterface) {
            $emailSender = $options['emailSender'];
        } elseif (isset($options['email_sender']) && $options['email_sender'] instanceof EmailSenderInterface) {
            $emailSender = $options['email_sender'];
        }

        $effectiveEmailSender = $emailSender ?? new PhpMailSender();

        $notificationsNow = isset($options['notificationsNow']) && $options['notificationsNow'] instanceof DateTimeImmutable
            ? $options['notificationsNow']
            : (isset($options['notifications_now']) && $options['notifications_now'] instanceof DateTimeImmutable
                ? $options['notifications_now']
                : null);

        $adminNotificationService = null;
        if (array_key_exists('adminNotificationService', $options)) {
            $adminNotificationService = $options['adminNotificationService'] instanceof AdminNotificationServiceInterface
                ? $options['adminNotificationService']
                : null;
        } elseif (array_key_exists('admin_notification_service', $options)) {
            $adminNotificationService = $options['admin_notification_service'] instanceof AdminNotificationServiceInterface
                ? $options['admin_notification_service']
                : null;
        } elseif ($pdo !== null) {
            $adminNotificationService = AdminNotificationDispatcher::createDefault(
                pdo: $pdo,
                emailSender: $effectiveEmailSender,
                fallbackEmail: $hostNotificationEmail,
                now: $notificationsNow
            );
        }

        $bookingFulfillment = isset($options['bookingFulfillment']) && $options['bookingFulfillment'] instanceof BookingFulfillmentInterface
            ? $options['bookingFulfillment']
            : BookingFulfillment::createDefault(
                hostEmail: $hostNotificationEmail,
                emailSender: $effectiveEmailSender,
                notificationService: $adminNotificationService
            );

        $cancellationRenderer = isset($options['cancellationRenderer']) && $options['cancellationRenderer'] instanceof CancellationEmailRendererInterface
            ? $options['cancellationRenderer']
            : new CancellationEmailRenderer($publicSiteUrl);

        $directHoldRenderer = isset($options['directHoldRenderer']) && $options['directHoldRenderer'] instanceof DirectHoldEmailRendererInterface
            ? $options['directHoldRenderer']
            : null;

        $pendingPaymentRenderer = isset($options['pendingPaymentRenderer']) && $options['pendingPaymentRenderer'] instanceof PendingPaymentEmailRendererInterface
            ? $options['pendingPaymentRenderer']
            : null;

        /** @var array<string, array<string, mixed>>|null $translations */
        $translations = isset($options['translations']) && is_array($options['translations'])
            ? $options['translations']
            : null;

        $eventPublisher = isset($options['eventPublisherPort']) && $options['eventPublisherPort'] instanceof LifecycleEventPublisherPort
            ? $options['eventPublisherPort']
            : new TransactionalLifecycleEventPublisherAdapter(
                cancellationRenderer: $cancellationRenderer,
                emailSender: $effectiveEmailSender,
                bookingFulfillment: $bookingFulfillment,
                auditPort: $audit,
                directHoldRenderer: $directHoldRenderer,
                pendingPaymentRenderer: $pendingPaymentRenderer,
                hostNotificationEmail: $hostNotificationEmail,
                translations: $translations,
                notificationService: $adminNotificationService,
                now: $notificationsNow
            );

        $cacheDir = isset($options['cacheDir']) && is_string($options['cacheDir']) ? $options['cacheDir'] : null;
        $maintenanceSource = isset($options['maintenanceBlockSource']) && $options['maintenanceBlockSource'] instanceof MaintenanceBlockSourceInterface
            ? $options['maintenanceBlockSource']
            : null;

        $ledger = isset($options['ledger']) && $options['ledger'] instanceof ReservationLedgerInterface
            ? $options['ledger']
            : ReservationLedger::createDefault(
                pdo: $pdo,
                cacheDir: $cacheDir,
                maintenanceBlockSource: $maintenanceSource,
                repository: $repository
            );

        $quoteEngine = isset($options['quoteEngine']) && $options['quoteEngine'] instanceof QuoteEngineInterface
            ? $options['quoteEngine']
            : QuoteEngine::createDefault(
                csvPath: isset($options['csvPath']) && is_string($options['csvPath']) ? $options['csvPath'] : null,
                pdo: $pdo
            );

        return new ReservationLifecycleEngine(
            persistencePort: $persistence,
            paymentGateway: $paymentGateway,
            eventPublisherPort: $eventPublisher,
            auditPort: $audit,
            ledger: $ledger,
            quoteEngine: $quoteEngine,
            publicSiteUrl: $publicSiteUrl,
            translations: $translations,
            notificationService: $adminNotificationService,
            now: $notificationsNow
        );
    }

    private static function resolveMercadoPagoAccessToken(): string
    {
        $raw = $_ENV['MERCADOPAGO_ACCESS_TOKEN']
            ?? $_SERVER['MERCADOPAGO_ACCESS_TOKEN']
            ?? getenv('MERCADOPAGO_ACCESS_TOKEN')
            ?: '';

        return is_string($raw) ? trim($raw) : '';
    }

    private static function resolvePublicSiteUrl(): string
    {
        $raw = $_ENV['PUBLIC_SITE_URL']
            ?? $_SERVER['PUBLIC_SITE_URL']
            ?? getenv('PUBLIC_SITE_URL')
            ?: '';

        if (is_string($raw) && trim($raw) !== '') {
            return rtrim(trim($raw), '/');
        }

        return PublicUrlBuilder::DEFAULT_PUBLIC_SITE_URL;
    }
}
