<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Finance\ColombianStatutoryCalendar;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\FinancialReportEngine;
use OceanViewFlats\Domain\Finance\OperationalExpense;
use OceanViewFlats\Domain\Finance\ParafiscalSettlement;
use OceanViewFlats\Domain\Finance\PdoOperationalExpenseRepository;
use OceanViewFlats\Domain\Finance\PdoParafiscalSettlementRepository;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipientResolver;
use OceanViewFlats\Domain\Notifications\MonthlyFinancialDigestEmailRenderer;
use OceanViewFlats\Domain\Notifications\MonthlyFinancialDigestService;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Domain\Quote\PropertyRatesConfig;
use OceanViewFlats\Domain\Reservation\PdoMaintenanceBlockRepository;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;

final class MonthlyFinancialDigestServiceTest extends TestCase
{
    private PDO $pdo;
    private PdoAdminNotificationPreferenceRepository $preferenceRepo;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;
    private PdoReservationRepository $reservationRepo;
    private PdoOperationalExpenseRepository $expenseRepo;
    private PdoParafiscalSettlementRepository $parafiscalRepo;
    private FinancialReportEngine $financialEngine;
    private DateTimeZone $bogotaTz;

    protected function setUp(): void
    {
        $this->bogotaTz = new DateTimeZone('America/Bogota');
        $this->pdo = StrictMysqlPdo::sqliteMemory();
        MigrationRunner::run($this->pdo, 'memory_db');

        $this->preferenceRepo = new PdoAdminNotificationPreferenceRepository($this->pdo);
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);
        $this->reservationRepo = new PdoReservationRepository($this->pdo);
        $this->expenseRepo = new PdoOperationalExpenseRepository($this->pdo);
        $this->parafiscalRepo = new PdoParafiscalSettlementRepository($this->pdo);
        $this->financialEngine = new FinancialReportEngine(
            reservationRepository: $this->reservationRepo,
            maintenanceBlockSource: new PdoMaintenanceBlockRepository($this->pdo),
            expenseRepository: $this->expenseRepo,
            ratesConfig: PropertyRatesConfig::createDefault(),
            parafiscalRepository: $this->parafiscalRepo
        );

        $this->seedAdminTeam();
    }

    public function testQuarterCloseDigestRendersPortfolioAndPerPropertyKpisMomDeltasBreakdownsUnpricedAirbnbAndParafiscalCountdown(): void
    {
        // April 1st, 2026 at 08:00 COT -> closes March 2026 (2026-03) and Q1 2026 (2026-Q1)
        $now = new DateTimeImmutable('2026-04-01 08:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        // Prior period (February 2026) baseline stays so MoM deltas differ cleanly between 1606 & 1707
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-feb-1606',
            propertyId: '1606',
            guestName: 'Prior Guest 1606',
            guestEmail: 'prior1606@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-02-10',
            checkOut: '2026-02-14',
            totalPrice: 1200000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web',
            registryCompleted: true
        ));
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-feb-1707',
            propertyId: '1707',
            guestName: 'Prior Guest 1707',
            guestEmail: 'prior1707@example.com',
            guestPhone: '+573001112244',
            checkIn: '2026-02-18',
            checkOut: '2026-02-23',
            totalPrice: 3000000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'airbnb',
            registryCompleted: true
        ));

        // Closed month (March 2026) stays across all 3 commercial Booking Sources + 1 unpriced Airbnb stay
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-mar-1606-web',
            propertyId: '1606',
            guestName: 'Elena Vargas',
            guestEmail: 'elena.secret@example.com',
            guestPhone: '+573105559876',
            checkIn: '2026-03-05',
            checkOut: '2026-03-10',
            totalPrice: 2400000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web',
            registryCompleted: true,
            doorCode: '084921#'
        ));
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-mar-1707-manual',
            propertyId: '1707',
            guestName: 'Carlos Mendez',
            guestEmail: 'carlos.secret@example.com',
            guestPhone: '+573159998877',
            checkIn: '2026-03-12',
            checkOut: '2026-03-16',
            totalPrice: 1600000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'bank_transfer',
            registryCompleted: true
        ));
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-mar-1707-abnb-priced',
            propertyId: '1707',
            guestName: 'Priced OTA Guest',
            guestEmail: 'ota@example.com',
            guestPhone: '+573004445566',
            checkIn: '2026-03-20',
            checkOut: '2026-03-23',
            totalPrice: 1200000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'airbnb',
            externalConfirmationCode: 'HMPRICED01',
            registryCompleted: true
        ));
        // Unpriced Airbnb External Reservation (totalPrice = 0.0)
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-abnb-unpriced-mar',
            propertyId: '1606',
            guestName: 'Unpriced Airbnb Guest',
            guestEmail: 'unpriced@example.com',
            guestPhone: '+573007778899',
            checkIn: '2026-03-25',
            checkOut: '2026-03-28',
            totalPrice: 0.0,
            status: ReservationStatus::CONFIRMED,
            source: 'airbnb',
            externalConfirmationCode: 'HMZERO0001',
            registryCompleted: true
        ));

        // March 2026 Operational Expenses (direct + 50/50 shared)
        $this->expenseRepo->save(new OperationalExpense(
            propertyId: '1606',
            category: ExpenseCategory::CLEANING,
            title: 'Turnover cleaning 1606',
            amount: 200000.0,
            expenseDate: '2026-03-10'
        ));
        $this->expenseRepo->save(new OperationalExpense(
            propertyId: '1707',
            category: ExpenseCategory::UTILITIES,
            title: 'Electricity bill 1707',
            amount: 350000.0,
            expenseDate: '2026-03-18'
        ));
        $this->expenseRepo->save(new OperationalExpense(
            propertyId: 'shared',
            category: ExpenseCategory::HOA_ADMIN,
            title: 'Shared management fee',
            amount: 500000.0,
            expenseDate: '2026-03-01'
        ));

        $service = $this->createService($sender, $now);
        $result = $service->dispatch(now: $now);

        // Strictly privileged recipients only: superadmin + admin (never manager, viewer, or inactive)
        $this->assertSame('monthly_financial:2026-03', $result->dedupeKey);
        $this->assertSame(NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, $result->category);
        $this->assertSame(MonthlyFinancialDigestService::EVENT_TYPE, $result->eventType);
        $this->assertSame(2, $result->sentCount);
        $this->assertSame(0, $result->failedCount);
        $this->assertSame(0, $result->suppressedCount);
        $this->assertSame(2, $sender->count());

        $sent = $sender->getSentMessages();
        $recipients = array_map(static fn (array $m): string => $m['to'], $sent);
        $this->assertSame(['super@oceanviewflats.com', 'admin@oceanviewflats.com'], $recipients);

        $msg = $sent[0];
        $subject = $msg['subject'];
        $body = $msg['htmlBody'];
        $headers = $msg['headers'];

        // Zero CSV attachments; strict HTML Content-Type only
        $this->assertSame('text/html; charset=UTF-8', $headers['Content-Type'] ?? null);
        $this->assertArrayNotHasKey('Content-Disposition', $headers);
        $this->assertStringNotContainsString('multipart/mixed', $body);
        $this->assertStringContainsString('no attachments are included in this email', $body);

        // Strictly PII-free subject & zero leaked guest contact details or smart-lock PINs
        $this->assertStringContainsString('Monthly Financial Digest — March 2026', $subject);
        $this->assertStringContainsString('2026-03', $subject);
        $this->assertStringContainsString('2 Parafiscal Pending', $subject);
        $this->assertStringContainsString('1 Unpriced External Reservation (Airbnb)', $subject);
        $this->assertStringNotContainsString('elena.secret@example.com', $body);
        $this->assertStringNotContainsString('+573105559876', $body);
        $this->assertStringNotContainsString('084921#', $body);

        // Portfolio KPIs: Gross Revenue = 5,200,000 COP, Expenses = 1,050,000 COP, NOI = 4,150,000 COP
        $this->assertStringContainsString('$ 5.200.000 COP', $body);
        $this->assertStringContainsString('$ 1.050.000 COP', $body);
        $this->assertStringContainsString('$ 4.150.000 COP', $body);
        $this->assertStringContainsString('NOI Margin: 79.8%', $body);
        $this->assertStringContainsString('Average Daily Rate (ADR)', $body);
        $this->assertStringContainsString('RevPAR', $body);

        // Per-Property 1606 & 1707 matrix with independent MoM deltas
        // Prop 1606: Gross Revenue 2,400,000 vs 1,200,000 = +100.0% vs prior period
        // Prop 1707: Gross Revenue 2,800,000 vs 3,000,000 = -6.7% vs prior period
        $this->assertStringContainsString('Property 1606', $body);
        $this->assertStringContainsString('Property 1707', $body);
        $this->assertStringContainsString('$ 2.400.000 COP', $body);
        $this->assertStringContainsString('$ 2.800.000 COP', $body);
        $this->assertStringContainsString('+100.0% vs prior period', $body);
        $this->assertStringContainsString('-6.7% vs prior period', $body);

        // Expense Category & Booking Source breakdowns + 50/50 shared note
        $this->assertStringContainsString('Direct Online', $body);
        $this->assertStringContainsString('Direct Manual', $body);
        $this->assertStringContainsString('External OTA — Airbnb', $body);
        $this->assertStringContainsString('Condominium Administration (HOA)', $body);
        $this->assertStringContainsString('Utilities &amp; Telecom', $body);
        $this->assertStringContainsString('Cleaning &amp; Turnover', $body);
        $this->assertStringContainsString('allocated 50/50', $body);

        // Unpriced External Reservation warning with UID & authenticated reservation link
        $this->assertStringContainsString('1 Unpriced External Reservation Detected in 2026-03', $body);
        $this->assertStringContainsString('res-abnb-unpriced-mar', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/res-abnb-unpriced-mar', $body);

        // Quarter-close FONTUR Parafiscal 20-Colombian-business-day statutory due-date countdown
        $expectedDueDate = ColombianStatutoryCalendar::calculateQuarterDueDate('2026-Q1');
        $expectedDays = (int) (new DateTimeImmutable('2026-04-01', $this->bogotaTz))
            ->diff(new DateTimeImmutable($expectedDueDate, $this->bogotaTz))->days;
        $this->assertStringContainsString('2026-Q1', $body);
        $this->assertStringContainsString('PENDING SETTLEMENT', $body);
        $this->assertStringContainsString('RNT #270413', $body);
        $this->assertStringContainsString('RNT #268781', $body);
        $this->assertStringContainsString($expectedDueDate, $body);
        $this->assertStringContainsString("due in {$expectedDays} days", $body);
        // Current in-progress Q2 is also visible
        $this->assertStringContainsString('2026-Q2', $body);
        $this->assertStringContainsString('In Progress', $body);

        // Authenticated Admin Console deep links for 2026-03
        $this->assertStringContainsString('https://admin.oceanviewflats.com/financial-report?period=2026-03', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/financial-report?period=2026-03&amp;property_id=1606', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/financial-report?period=2026-03&amp;property_id=1707', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/financial-report?period=2026-03&amp;tab=legal#fontur-parafiscal-section', $body);
    }

    public function testSettledParafiscalRecalculationVarianceAndOverdueCountdownAreHighlighted(): void
    {
        // May 1st, 2026 at 08:00 COT -> Q1 2026 is past its April statutory due date!
        // Property 1606 was settled in April, then a retroactive Q1 booking drifted its live taxable base.
        // Property 1707 was left unsettled -> OVERDUE!
        $now = new DateTimeImmutable('2026-05-01 08:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-q1-1606-original',
            propertyId: '1606',
            guestName: 'Original Q1 Guest',
            guestEmail: 'orig@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-02-01',
            checkOut: '2026-02-05',
            totalPrice: 2080000.0, // minus 80k cleaning = 2,000,000 taxable base -> 5,000 COP (0.25%)
            status: ReservationStatus::CONFIRMED,
            source: 'web',
            registryCompleted: true
        ));
        // Retroactive Q1 Airbnb payout added after settlement -> adds 4,000,000 base (+10,000 COP contribution)
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-q1-1606-retro',
            propertyId: '1606',
            guestName: 'Retroactive OTA Guest',
            guestEmail: 'retro@example.com',
            guestPhone: '+573001112255',
            checkIn: '2026-03-10',
            checkOut: '2026-03-15',
            totalPrice: 4000000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'airbnb',
            registryCompleted: true
        ));
        // Property 1707 Q1 stay left unsettled -> overdue on May 1st
        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-q1-1707-unsettled',
            propertyId: '1707',
            guestName: 'Unsettled Q1 Guest',
            guestEmail: 'unsettled@example.com',
            guestPhone: '+573001112266',
            checkIn: '2026-03-01',
            checkOut: '2026-03-06',
            totalPrice: 2100000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web',
            registryCompleted: true
        ));

        // Record Q1 2026 settlement for Property 1606 at the old 5,000 COP snapshot
        $q1DueDate = ColombianStatutoryCalendar::calculateQuarterDueDate('2026-Q1');
        $this->parafiscalRepo->save(new ParafiscalSettlement(
            propertyId: '1606',
            periodKey: '2026-Q1',
            periodStart: '2026-01-01',
            periodEnd: '2026-04-01',
            dueDate: $q1DueDate,
            status: ParafiscalSettlement::STATUS_SETTLED,
            settledTaxableBase: 2000000.0,
            settledCalculatedAmount: 5000.0,
            settledAmount: 5000.0,
            paymentDate: '2026-04-15',
            referenceCode: 'FONTUR-2026Q1-1606'
        ));

        $service = $this->createService($sender, $now);
        $result = $service->dispatch(now: $now);

        $this->assertSame(2, $result->sentCount);
        $this->assertSame('monthly_financial:2026-04', $result->dedupeKey);

        $msg = $sender->getSentMessages()[0];
        $this->assertStringContainsString('1 Parafiscal Overdue', $msg['subject']);
        $this->assertStringContainsString('1 Parafiscal Variance', $msg['subject']);

        $body = $msg['htmlBody'];
        // Property 1707 overdue
        $this->assertStringContainsString('OVERDUE', $body);
        $this->assertStringContainsString('1 day overdue', $body);
        // Property 1606 recalculation variance
        $this->assertStringContainsString('Recalculation Variance', $body);
        $this->assertStringContainsString('Settled Snapshot Drift', $body);
        $this->assertStringContainsString('$ 5.000 COP', $body);
        $this->assertStringContainsString('$ 15.000 COP', $body);
        $this->assertStringContainsString('+$ 10.000 COP', $body);
        // No unpriced Airbnb warning rendered when all stays are priced
        $this->assertStringNotContainsString('Unpriced External', $body);
    }

    public function testCompliantAllSettledParafiscalStateDisplaysCompliantBanner(): void
    {
        $now = new DateTimeImmutable('2026-05-01 08:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        $this->reservationRepo->save(Reservation::create(
            reservationUid: 'res-q1-clean-1606',
            propertyId: '1606',
            guestName: 'Clean Guest',
            guestEmail: 'clean@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-02-01',
            checkOut: '2026-02-05',
            totalPrice: 2080000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web',
            registryCompleted: true
        ));

        $q1DueDate = ColombianStatutoryCalendar::calculateQuarterDueDate('2026-Q1');
        $this->parafiscalRepo->save(new ParafiscalSettlement(
            propertyId: '1606',
            periodKey: '2026-Q1',
            periodStart: '2026-01-01',
            periodEnd: '2026-04-01',
            dueDate: $q1DueDate,
            status: ParafiscalSettlement::STATUS_SETTLED,
            settledTaxableBase: 2000000.0,
            settledCalculatedAmount: 5000.0,
            settledAmount: 5000.0,
            paymentDate: '2026-04-12',
            referenceCode: 'FONTUR-1606'
        ));
        $this->parafiscalRepo->save(new ParafiscalSettlement(
            propertyId: '1707',
            periodKey: '2026-Q1',
            periodStart: '2026-01-01',
            periodEnd: '2026-04-01',
            dueDate: $q1DueDate,
            status: ParafiscalSettlement::STATUS_SETTLED,
            settledTaxableBase: 0.0,
            settledCalculatedAmount: 0.0,
            settledAmount: 0.0,
            paymentDate: '2026-04-12',
            referenceCode: 'FONTUR-1707-ZERO'
        ));

        $service = $this->createService($sender, $now);
        $service->dispatch(now: $now);

        $body = $sender->getSentMessages()[0]['htmlBody'];
        $this->assertStringContainsString('All Closed FONTUR Parafiscal Quarters Settled', $body);
        $this->assertStringContainsString('Zero Declaration ($ 0 COP)', $body);
        $this->assertStringNotContainsString('Recalculation Variance', $body);
        $this->assertStringNotContainsString('OVERDUE', $body);
    }

    public function testRbacExclusivityOptOutDemotionDeactivationAndIdempotencyWithForceAndTestPreview(): void
    {
        // Jan 1st, 2026 -> closes December 2025 (year boundary rollover: monthly_financial:2025-12)
        $now = new DateTimeImmutable('2026-01-01 08:00:00', $this->bogotaTz);
        $sender = new InMemoryEmailSender();

        // Admin (id=2) opts out of financial_parafiscal_reports
        $this->preferenceRepo->setUserPreference(2, NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS, false, 2);
        // Manager (id=3) even with a stale direct DB row MUST NEVER receive financial reports
        $this->pdo->exec("
            INSERT INTO admin_notification_preferences (admin_user_id, category, is_enabled)
            VALUES (3, 'financial_parafiscal_reports', 1), (4, 'financial_parafiscal_reports', 1);
        ");

        $service = $this->createService($sender, $now);

        // 1. Send a manual test preview to superadmin (id=1) BEFORE scheduled dispatch
        $resolver = new AdminNotificationRecipientResolver($this->preferenceRepo);
        $superRecipient = $resolver->resolveDirectRecipient(1);
        $this->assertNotNull($superRecipient);

        $testRes = $service->sendTestToRecipient($superRecipient, $now);
        $this->assertSame(1, $testRes->sentCount);
        $this->assertStringStartsWith('test_monthly_financial:', $testRes->dedupeKey);
        $this->assertSame(MonthlyFinancialDigestService::EVENT_TYPE_TEST, $testRes->eventType);
        $this->assertStringStartsWith('[TEST] [OceanViewFlats] Monthly Financial Digest', $sender->getSentMessages()[0]['subject']);
        $this->assertStringContainsString('Test Preview', $sender->getSentMessages()[0]['htmlBody']);

        // 2. Scheduled run MUST NOT be blocked by the test preview; only superadmin receives it
        $schedRes = $service->dispatch(now: $now);
        $this->assertSame('monthly_financial:2025-12', $schedRes->dedupeKey);
        $this->assertSame(1, $schedRes->sentCount);
        $this->assertSame(2, $sender->count());
        $this->assertSame('super@oceanviewflats.com', $sender->getSentMessages()[1]['to']);
        $this->assertStringContainsString('December 2025', $sender->getSentMessages()[1]['subject']);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/financial-report?period=2025-12', $sender->getSentMessages()[1]['htmlBody']);

        // 3. Duplicate scheduled run skips superadmin via monthly_financial:2025-12 idempotency
        $dupRes = $service->dispatch(now: $now);
        $this->assertSame(0, $dupRes->sentCount);
        $this->assertSame(1, $dupRes->skippedDuplicateCount);
        $this->assertSame(2, $sender->count());

        // 4. --force bypasses monthly_financial:2025-12 idempotency with distinct forced key
        $forceRes = $service->dispatch(force: true, now: $now);
        $this->assertSame(1, $forceRes->sentCount);
        $this->assertStringStartsWith('monthly_financial:2025-12:force:', $forceRes->dedupeKey);
        $this->assertSame(3, $sender->count());

        // 5. Demote superadmin (id=1) to manager -> zero eligible privileged users remain (no fallback set)
        $this->pdo->exec("UPDATE admin_users SET role = 'manager' WHERE id = 1");
        $demotedRes = $service->dispatch(force: true, now: $now);
        $this->assertSame(0, $demotedRes->sentCount);
        $this->assertSame(3, $sender->count());
    }

    public function testPerRecipientFailureIsolationDeliversToRemainingPrivilegedAdmin(): void
    {
        $now = new DateTimeImmutable('2026-04-01 08:00:00', $this->bogotaTz);

        $flakySender = new class() implements EmailSenderInterface {
            /** @var list<string> */
            public array $deliveredTo = [];

            public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
            {
                if ($to === 'super@oceanviewflats.com') {
                    return false;
                }
                $this->deliveredTo[] = $to;

                return true;
            }
        };

        $service = $this->createService($flakySender, $now);
        $result = $service->dispatch(now: $now);

        $this->assertSame(1, $result->sentCount);
        $this->assertSame(1, $result->failedCount);
        $this->assertSame(['admin@oceanviewflats.com'], $flakySender->deliveredTo);

        $ledger = $this->deliveryRepo->listRecent(20);
        $this->assertCount(2, $ledger);
        $statusesByUser = [];
        foreach ($ledger as $row) {
            $statusesByUser[$row->recipientScope] = $row->status;
        }
        $this->assertSame(AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED, $statusesByUser['user:1'] ?? null);
        $this->assertSame(AdminNotificationDeliveryRepositoryInterface::STATUS_SENT, $statusesByUser['user:2'] ?? null);
    }

    private function createService(EmailSenderInterface $sender, DateTimeImmutable $now): MonthlyFinancialDigestService
    {
        $resolver = new AdminNotificationRecipientResolver($this->preferenceRepo, null);
        $dispatcher = new AdminNotificationDispatcher(
            recipientResolver: $resolver,
            deliveryRepository: $this->deliveryRepo,
            emailSender: $sender,
            now: $now
        );

        return new MonthlyFinancialDigestService(
            financialReportEngine: $this->financialEngine,
            notificationService: $dispatcher,
            renderer: new MonthlyFinancialDigestEmailRenderer('https://admin.oceanviewflats.com')
        );
    }

    private function seedAdminTeam(): void
    {
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Super Admin', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Primary Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Ops Manager', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Readonly Viewer', 'viewer', 1),
                (5, 'inactive@oceanviewflats.com', 'hash', 'Inactive Admin', 'admin', 0);
        ");
    }
}
