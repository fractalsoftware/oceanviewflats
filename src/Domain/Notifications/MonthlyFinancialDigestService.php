<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Finance\FinancialMetricComparison;
use OceanViewFlats\Domain\Finance\FinancialReportEngineInterface;
use OceanViewFlats\Domain\Finance\FinancialReportFilter;
use OceanViewFlats\Domain\Finance\FinancialReportViewData;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;

/**
 * Orchestrates evaluation, per-Property MoM delta computation, FONTUR Parafiscal
 * compliance evaluation, and privileged dispatch for the Monthly Financial Digest (ADR 0017).
 *
 * Depends strictly on domain ports (FinancialReportEngineInterface) with zero coupling
 * to OceanViewFlats\Admin\*.
 */
final class MonthlyFinancialDigestService
{
    public const EVENT_TYPE = 'monthly_financial_digest';
    public const EVENT_TYPE_TEST = 'monthly_financial_digest_test';
    public const DEDUPE_KEY_PREFIX = 'monthly_financial:';

    private readonly MonthlyFinancialDigestEmailRenderer $renderer;

    public function __construct(
        private readonly FinancialReportEngineInterface $financialReportEngine,
        private readonly AdminNotificationServiceInterface $notificationService,
        ?MonthlyFinancialDigestEmailRenderer $renderer = null
    ) {
        $this->renderer = $renderer ?? new MonthlyFinancialDigestEmailRenderer();
    }

    /**
     * Resolves the closed previous calendar month period key (`YYYY-MM`) in America/Bogota.
     */
    public function resolveClosedMonthPeriodKey(?DateTimeImmutable $now = null): string
    {
        $effectiveNow = $this->normalizeNow($now);
        $filter = new FinancialReportFilter(
            propertyId: 'all',
            period: 'last_month',
            compare: 'prev_period'
        );
        [$periodStart] = $filter->resolveDateWindow($effectiveNow);

        return substr($periodStart, 0, 7);
    }

    /**
     * Evaluates and dispatches the scheduled Monthly Financial Digest to all eligible
     * privileged Admin Users (`superadmin` and `admin` with `financial_parafiscal_reports` enabled).
     *
     * Idempotency key: `monthly_financial:YYYY-MM` (closed previous calendar month in America/Bogota),
     * bypassed only when $force = true.
     */
    public function dispatch(
        bool $force = false,
        bool $dryRun = false,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult {
        $effectiveNow = $this->normalizeNow($now);
        $periodKey = $this->resolveClosedMonthPeriodKey($effectiveNow);
        $dedupeKey = self::DEDUPE_KEY_PREFIX . $periodKey;

        /**
         * Lazily computed once per dispatch run so duplicate-skipped runs avoid redundant report queries.
         *
         * @var ?array{
         *     portfolio: FinancialReportViewData,
         *     deltas_1606: array<string, FinancialMetricComparison>,
         *     deltas_1707: array<string, FinancialMetricComparison>,
         *     parafiscal: list<ParafiscalPeriod>
         * } $snapshot
         */
        $snapshot = null;

        return $this->notificationService->dispatchPerRecipient(
            category: NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS,
            eventType: self::EVENT_TYPE,
            dedupeKey: $dedupeKey,
            messageBuilder: function (AdminNotificationRecipient $recipient) use ($effectiveNow, &$snapshot): AdminNotificationMessage {
                if ($snapshot === null) {
                    $snapshot = $this->computeSnapshot($effectiveNow);
                }

                $payload = $this->assemblePayload(
                    snapshot: $snapshot,
                    recipient: $recipient,
                    effectiveNow: $effectiveNow,
                    isTestPreview: false
                );

                return $this->renderer->renderMessage($payload);
            },
            force: $force,
            dryRun: $dryRun,
            recordSuppressed: false,
            now: $effectiveNow
        );
    }

    /**
     * Builds the evaluated MonthlyFinancialDigestPayload for a single recipient.
     */
    public function buildPayloadForRecipient(
        AdminNotificationRecipient $recipient,
        ?DateTimeImmutable $now = null,
        bool $isTestPreview = false
    ): MonthlyFinancialDigestPayload {
        $effectiveNow = $this->normalizeNow($now);
        $snapshot = $this->computeSnapshot($effectiveNow);

        return $this->assemblePayload(
            snapshot: $snapshot,
            recipient: $recipient,
            effectiveNow: $effectiveNow,
            isTestPreview: $isTestPreview
        );
    }

    /**
     * Builds the rendered AdminNotificationMessage for a single recipient.
     */
    public function buildMessageForRecipient(
        AdminNotificationRecipient $recipient,
        ?DateTimeImmutable $now = null,
        bool $isTestPreview = false
    ): AdminNotificationMessage {
        $payload = $this->buildPayloadForRecipient(
            recipient: $recipient,
            now: $now,
            isTestPreview: $isTestPreview
        );

        return $this->renderer->renderMessage($payload);
    }

    /**
     * Dispatches a manual test / preview Monthly Financial Digest directly to a single recipient
     * (used by Admin Console POST /notifications/test) using a distinct `test_monthly_financial:<YmdHis>-<hex>`
     * key so scheduled `monthly_financial:YYYY-MM` idempotency is never touched.
     */
    public function sendTestToRecipient(
        AdminNotificationRecipient $recipient,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult {
        $effectiveNow = $this->normalizeNow($now);
        $message = $this->buildMessageForRecipient(
            recipient: $recipient,
            now: $effectiveNow,
            isTestPreview: true
        );

        $testDedupeKey = sprintf(
            'test_monthly_financial:%s-%s',
            $effectiveNow->format('YmdHis'),
            bin2hex(random_bytes(3))
        );

        return $this->notificationService->dispatchToRecipient(
            recipient: $recipient,
            category: NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS,
            eventType: self::EVENT_TYPE_TEST,
            dedupeKey: $testDedupeKey,
            subject: $message->subject,
            htmlBody: $message->htmlBody,
            headers: $message->headers,
            ledgerSubject: $message->effectiveLedgerSubject(),
            force: false,
            dryRun: false,
            now: $effectiveNow
        );
    }

    /**
     * Computes the closed previous calendar month (`last_month`) Financial Report for
     * Portfolio + Property 1606 + Property 1707 (with `prev_period` MoM deltas) and
     * evaluates all quarterly FONTUR Parafiscal Periods.
     *
     * @return array{
     *     portfolio: FinancialReportViewData,
     *     deltas_1606: array<string, FinancialMetricComparison>,
     *     deltas_1707: array<string, FinancialMetricComparison>,
     *     parafiscal: list<ParafiscalPeriod>
     * }
     */
    private function computeSnapshot(DateTimeImmutable $effectiveNow): array
    {
        $portfolioReport = $this->financialReportEngine->generate(
            new FinancialReportFilter(
                propertyId: 'all',
                period: 'last_month',
                compare: 'prev_period'
            ),
            $effectiveNow
        );

        $report1606 = $this->financialReportEngine->generate(
            new FinancialReportFilter(
                propertyId: '1606',
                period: 'last_month',
                compare: 'prev_period'
            ),
            $effectiveNow
        );

        $report1707 = $this->financialReportEngine->generate(
            new FinancialReportFilter(
                propertyId: '1707',
                period: 'last_month',
                compare: 'prev_period'
            ),
            $effectiveNow
        );

        $parafiscalPeriods = $this->financialReportEngine->evaluateParafiscalPeriods('all', $effectiveNow);

        return [
            'portfolio' => $portfolioReport,
            'deltas_1606' => $report1606->deltas,
            'deltas_1707' => $report1707->deltas,
            'parafiscal' => $parafiscalPeriods,
        ];
    }

    /**
     * @param array{
     *     portfolio: FinancialReportViewData,
     *     deltas_1606: array<string, FinancialMetricComparison>,
     *     deltas_1707: array<string, FinancialMetricComparison>,
     *     parafiscal: list<ParafiscalPeriod>
     * } $snapshot
     */
    private function assemblePayload(
        array $snapshot,
        AdminNotificationRecipient $recipient,
        DateTimeImmutable $effectiveNow,
        bool $isTestPreview
    ): MonthlyFinancialDigestPayload {
        $portfolio = $snapshot['portfolio'];
        $periodKey = substr($portfolio->periodStart, 0, 7);

        return new MonthlyFinancialDigestPayload(
            periodKey: $periodKey,
            periodLabel: $portfolio->periodLabel,
            periodStart: $portfolio->periodStart,
            periodEnd: $portfolio->periodEnd,
            comparisonStart: $portfolio->comparisonStart,
            comparisonEnd: $portfolio->comparisonEnd,
            comparisonLabel: $portfolio->comparisonLabel,
            digestDate: $effectiveNow->format('Y-m-d'),
            recipientName: $recipient->name,
            recipientRole: $recipient->role,
            portfolioSlice: $portfolio->portfolioSlice,
            property1606Slice: $portfolio->property1606Slice,
            property1707Slice: $portfolio->property1707Slice,
            portfolioDeltas: $portfolio->deltas,
            property1606Deltas: $snapshot['deltas_1606'],
            property1707Deltas: $snapshot['deltas_1707'],
            parafiscalPeriods: $snapshot['parafiscal'],
            isTestPreview: $isTestPreview
        );
    }

    private function normalizeNow(?DateTimeImmutable $now): DateTimeImmutable
    {
        $tz = new DateTimeZone('America/Bogota');

        return ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
    }
}
