<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\Auth\AdminRole;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Views\ViewRenderer;
use OceanViewFlats\Domain\Finance\CsvExportDocument;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\ExpenseInput;
use OceanViewFlats\Domain\Finance\FinanceLedgerEngineInterface;
use OceanViewFlats\Domain\Finance\FinancialCsvDataset;
use OceanViewFlats\Domain\Finance\FinancialReportEngineInterface;
use OceanViewFlats\Domain\Finance\FinancialReportFilter;
use OceanViewFlats\Domain\Finance\OperationalExpense;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;
use OceanViewFlats\Domain\Finance\ParafiscalSettlementInput;
use OceanViewFlats\Domain\Finance\ParafiscalTarget;
use OceanViewFlats\Domain\Reservation\ActorContext;

/**
 * Thin HTTP / HTMX adapter for the Financial Report workspace, Operational Expense modals,
 * FONTUR Parafiscal Settlement compliance modals, and CSV exports.
 *
 * Domain validation, ADR 0013 bidirectional synchronization, atomic transactions,
 * and Audit Log recording live inside FinanceLedgerEngine and FinancialReportEngine.
 */
final class FinancialReportController
{
    public const AUTHORIZED_ROLES = ['admin', 'superadmin'];

    public function __construct(
        private readonly FinancialReportEngineInterface $reportEngine,
        private readonly FinanceLedgerEngineInterface $ledgerEngine,
        private readonly ViewRenderer $viewRenderer,
        private readonly ?DateTimeImmutable $now = null
    ) {
    }

    /**
     * GET /financial-report: Renders full page or HTMX report content partial.
     *
     * @param array<string, mixed> $session
     */
    public function index(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session, $currentUser);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $filters = $this->resolveFiltersFromRequest($request);
        $isHtmxPartial = $request->isHtmx() && $request->getHeader('HX-Target') !== 'body';
        $triggeredByFilterForm = ($request->getHeader('HX-Trigger') === 'financial-report-filter-form');
        $bundle = $this->renderReportBundle(
            filters: $filters,
            session: $session,
            contentOob: false,
            chromeOob: $isHtmxPartial
        );

        if ($isHtmxPartial) {
            $parts = [
                $bundle['reportContentHtml'],
                $bundle['tabNavHtml'],
                $bundle['headerActionsHtml'],
            ];
            if (!$triggeredByFilterForm) {
                $parts[] = $bundle['filterBarHtml'];
            } else {
                $parts[] = $bundle['tabInputOobHtml'];
            }
            return Response::html(implode("\n", $parts), 200);
        }

        $fullHtml = $this->viewRenderer->render('financial_report/index.php', [
            'filters' => $bundle['filters'],
            'headerActionsHtml' => $bundle['headerActionsHtml'],
            'tabNavHtml' => $bundle['tabNavHtml'],
            'filterBarHtml' => $bundle['filterBarHtml'],
            'reportContentHtml' => $bundle['reportContentHtml'],
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
            'currentUser' => $currentUser,
            'currentRoute' => '/financial-report',
            'title' => 'Financial Report - Ocean View Flats Admin',
        ]);

        return Response::html($fullHtml, 200);
    }

    /**
     * GET /financial-report/expenses/new: Renders creation modal (#modal-container).
     *
     * @param array<string, mixed> $session
     */
    public function newExpense(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $filters = $this->resolveFiltersFromRequest($request);
        $todayBogota = $this->todayInBogota();
        $defaultProperty = in_array($filters['property_id'], ['1606', '1707'], true)
            ? $filters['property_id']
            : '1606';

        $form = [
            'property_id' => $defaultProperty,
            'category' => ExpenseCategory::CLEANING->value,
            'title' => '',
            'amount' => '',
            'expense_date' => $todayBogota,
            'vendor_name' => '',
            'reference_code' => '',
            'reservation_uid' => '',
            'notes' => '',
        ];
        $isDuplicate = false;

        $duplicateFromRaw = trim((string) $request->getQuery('duplicate_from', ''));
        if ($duplicateFromRaw !== '') {
            $sourceExpense = $this->ledgerEngine->findExpense($duplicateFromRaw);
            if ($sourceExpense === null) {
                return Response::html(
                    '<div class="p-4 text-xs text-rose-600 font-semibold">Operational expense to duplicate was not found.</div>',
                    404
                );
            }

            $isDuplicate = true;
            $form = $this->expenseToFormArray($sourceExpense);
            $form['expense_date'] = $todayBogota;
            $form['reference_code'] = '';
            $form['reservation_uid'] = '';
        }

        $reservationUidQuery = trim((string) $request->getQuery('reservation_uid', ''));
        if ($reservationUidQuery !== '') {
            $form['reservation_uid'] = $reservationUidQuery;
            $resolvedProperty = $this->ledgerEngine->resolveReservationPropertyId($reservationUidQuery);
            if ($resolvedProperty !== null) {
                $form['property_id'] = $resolvedProperty;
            }
        }

        $modalHtml = $this->viewRenderer->renderPartial('financial_report/_expense_modal.php', [
            'isEdit' => false,
            'isDuplicate' => $isDuplicate,
            'expenseId' => null,
            'expenseUid' => null,
            'form' => $form,
            'errors' => [],
            'fieldErrors' => [],
            'filters' => $filters,
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
        ]);

        return Response::html($modalHtml, 200);
    }

    /**
     * POST /financial-report/expenses: Validates and persists a new Operational Expense.
     *
     * @param array<string, mixed> $session
     */
    public function createExpense(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session, $currentUser);
        if ($authResponse !== null) {
            return $authResponse;
        }

        if (!$this->verifyCsrf($request, $session)) {
            return Response::html('<div class="p-4 text-xs text-rose-600 font-semibold">Invalid or expired CSRF token.</div>', 403);
        }

        $input = $this->extractExpenseInput($request);
        $filters = $this->resolveFiltersFromMutationRequest($request);
        $actor = $this->buildActorContext($request, $session);
        $actorName = (string) ($currentUser['name'] ?? 'Admin');

        $result = $this->ledgerEngine->createExpense($input, $actor, $actorName);
        if (!$result->isSuccess()) {
            return $this->renderModalValidationError(
                isEdit: false,
                expenseId: null,
                expenseUid: null,
                form: $input->toFormArray(),
                errors: $result->errors,
                fieldErrors: $result->fieldErrors,
                filters: $filters,
                session: $session
            );
        }

        $saved = $result->expense;
        $flashMessage = sprintf(
            'Operational expense "%s" (%s) recorded successfully.',
            $saved->title,
            $saved->expenseUid
        );

        return $this->buildMutationSuccessResponse($request, $filters, $session, $flashMessage, 'expenseSaved');
    }

    /**
     * GET /financial-report/expenses/{id}/edit: Renders edit modal for an existing Operational Expense.
     *
     * @param array<string, mixed> $session
     */
    public function editExpense(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $rawId = (string) ($request->getAttribute('id') ?? '');
        $expense = $this->ledgerEngine->findExpense($rawId);
        if ($expense === null) {
            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Operational expense not found.</div>',
                404
            );
        }

        $filters = $this->resolveFiltersFromRequest($request);
        $modalHtml = $this->viewRenderer->renderPartial('financial_report/_expense_modal.php', [
            'isEdit' => true,
            'isDuplicate' => false,
            'expenseId' => $expense->id,
            'expenseUid' => $expense->expenseUid,
            'form' => $this->expenseToFormArray($expense),
            'errors' => [],
            'fieldErrors' => [],
            'filters' => $filters,
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
        ]);

        return Response::html($modalHtml, 200);
    }

    /**
     * POST /financial-report/expenses/{id}: Validates and updates an existing Operational Expense.
     *
     * @param array<string, mixed> $session
     */
    public function updateExpense(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session, $currentUser);
        if ($authResponse !== null) {
            return $authResponse;
        }

        if (!$this->verifyCsrf($request, $session)) {
            return Response::html('<div class="p-4 text-xs text-rose-600 font-semibold">Invalid or expired CSRF token.</div>', 403);
        }

        $rawId = (string) ($request->getAttribute('id') ?? '');
        $input = $this->extractExpenseInput($request);
        $filters = $this->resolveFiltersFromMutationRequest($request);
        $actor = $this->buildActorContext($request, $session);
        $actorName = (string) ($currentUser['name'] ?? 'Admin');

        $result = $this->ledgerEngine->updateExpense($rawId, $input, $actor, $actorName, $this->now);
        if ($result->isNotFound()) {
            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Operational expense not found.</div>',
                404
            );
        }

        if (!$result->isSuccess()) {
            $existing = $result->existingExpense;
            return $this->renderModalValidationError(
                isEdit: true,
                expenseId: $existing?->id,
                expenseUid: $existing?->expenseUid,
                form: $input->toFormArray(),
                errors: $result->errors,
                fieldErrors: $result->fieldErrors,
                filters: $filters,
                session: $session
            );
        }

        $saved = $result->expense;
        $flashMessage = sprintf(
            'Operational expense "%s" (%s) updated successfully.',
            $saved->title,
            $saved->expenseUid
        );

        return $this->buildMutationSuccessResponse($request, $filters, $session, $flashMessage, 'expenseSaved');
    }

    /**
     * DELETE /financial-report/expenses/{id} and POST /financial-report/expenses/{id}/delete:
     * Deletes an Operational Expense and synchronizes any linked Parafiscal Settlement.
     *
     * @param array<string, mixed> $session
     */
    public function deleteExpense(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session);
        if ($authResponse !== null) {
            return $authResponse;
        }

        if (!$this->verifyCsrf($request, $session)) {
            return Response::html('<div class="p-4 text-xs text-rose-600 font-semibold">Invalid or expired CSRF token.</div>', 403);
        }

        $rawId = (string) ($request->getAttribute('id') ?? '');
        $actor = $this->buildActorContext($request, $session);
        $result = $this->ledgerEngine->deleteExpense($rawId, $actor);

        if ($result->isNotFound()) {
            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Operational expense not found.</div>',
                404
            );
        }

        $deleted = $result->expense;
        $filters = $this->resolveFiltersFromMutationRequest($request);
        $flashMessage = sprintf(
            'Operational expense "%s" (%s) deleted.',
            $deleted->title,
            $deleted->expenseUid
        );

        $bundle = $this->renderReportBundle(
            filters: $filters,
            session: $session,
            contentOob: false,
            chromeOob: true,
            flashMessage: $flashMessage
        );

        if ($request->isHtmx()) {
            return new Response(
                statusCode: 200,
                headers: [
                    'Content-Type' => 'text/html; charset=UTF-8',
                    'HX-Trigger' => 'expenseDeleted',
                ],
                body: $bundle['reportContentHtml']
                    . "\n" . $bundle['tabNavHtml']
                    . "\n" . $bundle['tabInputOobHtml']
                    . "\n" . $bundle['headerActionsHtml']
            );
        }

        return Response::redirect('/financial-report?' . http_build_query($this->buildRedirectQueryParams($filters)));
    }

    /**
     * GET /financial-report/parafiscal/{periodKey}/{propertyId}/modal:
     * Renders the HTMX confirmation/edit modal (#modal-container) for a quarterly Parafiscal Period.
     *
     * @param array<string, mixed> $session
     */
    public function parafiscalModal(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $target = ParafiscalTarget::tryParse(
            (string) ($request->getAttribute('periodKey') ?? ''),
            (string) ($request->getAttribute('propertyId') ?? '')
        );
        if ($target === null) {
            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Invalid Parafiscal period or property identifier.</div>',
                422
            );
        }

        $parafiscalPeriod = $this->reportEngine->evaluateSingleParafiscalPeriod(
            $target->periodKey,
            $target->propertyId,
            $this->now
        );
        $settlement = $parafiscalPeriod->settlement;
        $isEdit = $settlement !== null && $settlement->isSettled();
        $todayBogota = $this->todayInBogota();

        $defaultSettledAmount = ($isEdit && $settlement->settledAmount !== null)
            ? $this->formatInputAmount(round($settlement->settledAmount, 0))
            : $this->formatInputAmount(round($parafiscalPeriod->calculatedContribution, 0));

        $defaultPaymentDate = ($isEdit && $settlement->paymentDate !== null && $settlement->paymentDate !== '')
            ? $settlement->paymentDate
            : $todayBogota;

        $filters = $this->resolveFiltersFromRequest($request);
        $modalHtml = $this->viewRenderer->renderPartial('financial_report/_parafiscal_modal.php', [
            'parafiscalPeriod' => $parafiscalPeriod,
            'isEdit' => $isEdit,
            'form' => [
                'settled_amount' => $defaultSettledAmount,
                'payment_date' => $defaultPaymentDate,
                'reference_code' => $settlement !== null ? (string) ($settlement->referenceCode ?? '') : '',
                'notes' => $settlement !== null ? (string) ($settlement->notes ?? '') : '',
            ],
            'errors' => [],
            'fieldErrors' => [],
            'filters' => $filters,
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
        ]);

        return Response::html($modalHtml, 200);
    }

    /**
     * POST /financial-report/parafiscal/{periodKey}/{propertyId}/settle:
     * Validates and settles/updates a quarterly FONTUR Parafiscal Contribution via FinanceLedgerEngine.
     *
     * @param array<string, mixed> $session
     */
    public function settleParafiscal(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session, $currentUser);
        if ($authResponse !== null) {
            return $authResponse;
        }

        if (!$this->verifyCsrf($request, $session)) {
            return Response::html('<div class="p-4 text-xs text-rose-600 font-semibold">Invalid or expired CSRF token.</div>', 403);
        }

        $periodKey = (string) ($request->getAttribute('periodKey') ?? '');
        $propertyId = (string) ($request->getAttribute('propertyId') ?? '');
        $input = $this->extractParafiscalInput($periodKey, $propertyId, $request);
        $filters = $this->resolveFiltersFromMutationRequest($request);
        $actor = $this->buildActorContext($request, $session);
        $actorName = (string) ($currentUser['name'] ?? 'Admin');

        $result = $this->ledgerEngine->settleParafiscal($input, $actor, $actorName, $this->now);
        if ($result->isInvalidIdentifier()) {
            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Invalid Parafiscal period or property identifier.</div>',
                422
            );
        }

        if (!$result->isSuccess()) {
            if ($result->hasValidationErrors()) {
                return $this->renderParafiscalModalValidationError(
                    parafiscalPeriod: $result->evaluatedPeriod,
                    isEdit: $result->isEdit,
                    form: $input->toFormArray(),
                    errors: $result->errors,
                    fieldErrors: $result->fieldErrors,
                    filters: $filters,
                    session: $session
                );
            }

            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Parafiscal settlement not found.</div>',
                404
            );
        }

        $settlement = $result->settlement;
        $flashMessage = !$result->isZeroDeclaration
            ? sprintf(
                'FONTUR Parafiscal settlement for %s (Property %s · RNT #%s) recorded ($ %s COP) and synchronized with Operational Expenses.',
                $settlement->periodKey,
                $settlement->propertyId,
                $settlement->rntNumber,
                number_format((float) $settlement->settledAmount, 0, ',', '.')
            )
            : sprintf(
                'FONTUR Parafiscal zero declaration (declaración en cero) for %s (Property %s · RNT #%s) recorded.',
                $settlement->periodKey,
                $settlement->propertyId,
                $settlement->rntNumber
            );

        return $this->buildMutationSuccessResponse($request, $filters, $session, $flashMessage, 'parafiscalSettled');
    }

    /**
     * POST /financial-report/parafiscal/{periodKey}/{propertyId}/revert:
     * Reverts a settled ParafiscalSettlement back to pending via FinanceLedgerEngine.
     *
     * @param array<string, mixed> $session
     */
    public function revertParafiscal(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session);
        if ($authResponse !== null) {
            return $authResponse;
        }

        if (!$this->verifyCsrf($request, $session)) {
            return Response::html('<div class="p-4 text-xs text-rose-600 font-semibold">Invalid or expired CSRF token.</div>', 403);
        }

        $periodKey = (string) ($request->getAttribute('periodKey') ?? '');
        $propertyId = (string) ($request->getAttribute('propertyId') ?? '');
        $actor = $this->buildActorContext($request, $session);

        $result = $this->ledgerEngine->revertParafiscal($periodKey, $propertyId, $actor);
        if ($result->isInvalidIdentifier()) {
            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Invalid Parafiscal period or property identifier.</div>',
                422
            );
        }

        if (!$result->isSuccess()) {
            return Response::html(
                '<div class="p-4 text-xs text-rose-600 font-semibold">Parafiscal settlement not found.</div>',
                404
            );
        }

        $settlement = $result->settlement;
        $filters = $this->resolveFiltersFromMutationRequest($request);
        $flashMessage = sprintf(
            'FONTUR Parafiscal settlement for %s (Property %s · RNT #%s) reverted to Pending.',
            $settlement->periodKey,
            $settlement->propertyId,
            $settlement->rntNumber
        );

        return $this->buildMutationSuccessResponse($request, $filters, $session, $flashMessage, 'parafiscalReverted');
    }

    /**
     * GET /financial-report/export/expenses.csv
     *
     * @param array<string, mixed> $session
     */
    public function exportExpensesCsv(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $filterModel = FinancialReportFilter::fromQuery($this->resolveFiltersFromRequest($request));
        $document = $this->reportEngine->exportCsv(
            $filterModel,
            FinancialCsvDataset::OPERATIONAL_EXPENSES,
            $this->now
        );

        return $this->toCsvDownloadResponse($document);
    }

    /**
     * GET /financial-report/export/reservations.csv
     *
     * @param array<string, mixed> $session
     */
    public function exportReservationsCsv(Request $request, array &$session): Response
    {
        $authResponse = $this->authorizeOrRespond($request, $session);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $filterModel = FinancialReportFilter::fromQuery($this->resolveFiltersFromRequest($request));
        $document = $this->reportEngine->exportCsv(
            $filterModel,
            FinancialCsvDataset::ATTRIBUTED_RESERVATIONS,
            $this->now
        );

        return $this->toCsvDownloadResponse($document);
    }

    private function toCsvDownloadResponse(CsvExportDocument $document): Response
    {
        return new Response(
            statusCode: 200,
            body: $document->content,
            headers: [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => sprintf('attachment; filename="%s"', $document->filename),
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]
        );
    }

    /**
     * @return array<string, string>
     */
    private function expenseToFormArray(OperationalExpense $expense): array
    {
        return [
            'property_id' => $expense->propertyId,
            'category' => $expense->category->value,
            'title' => $expense->title,
            'amount' => $this->formatInputAmount($expense->amount),
            'expense_date' => $expense->expenseDate,
            'vendor_name' => (string) ($expense->vendorName ?? ''),
            'reference_code' => (string) ($expense->referenceCode ?? ''),
            'reservation_uid' => (string) ($expense->reservationUid ?? ''),
            'notes' => (string) ($expense->notes ?? ''),
        ];
    }

    private function todayInBogota(): string
    {
        $tz = new DateTimeZone('America/Bogota');
        return ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz)->format('Y-m-d');
    }

    private function formatInputAmount(float $amount): string
    {
        if (floor($amount) === $amount) {
            return (string) (int) $amount;
        }
        return number_format($amount, 2, '.', '');
    }

    /**
     * @param array<string, string> $form
     * @param list<string> $errors
     * @param array<string, string> $fieldErrors
     * @param array<string, string> $filters
     * @param array<string, mixed> $session
     */
    private function renderParafiscalModalValidationError(
        ParafiscalPeriod $parafiscalPeriod,
        bool $isEdit,
        array $form,
        array $errors,
        array $fieldErrors,
        array $filters,
        array $session
    ): Response {
        $modalHtml = $this->viewRenderer->renderPartial('financial_report/_parafiscal_modal.php', [
            'parafiscalPeriod' => $parafiscalPeriod,
            'isEdit' => $isEdit,
            'form' => $form,
            'errors' => $errors,
            'fieldErrors' => $fieldErrors,
            'filters' => $filters,
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
        ]);

        return new Response(
            statusCode: 422,
            headers: [
                'Content-Type' => 'text/html; charset=UTF-8',
                'HX-Retarget' => '#modal-container',
                'HX-Reswap' => 'innerHTML',
            ],
            body: $modalHtml
        );
    }

    /**
     * @param array<string, string> $form
     * @param list<string> $errors
     * @param array<string, string> $fieldErrors
     * @param array<string, string> $filters
     * @param array<string, mixed> $session
     */
    private function renderModalValidationError(
        bool $isEdit,
        ?int $expenseId,
        ?string $expenseUid,
        array $form,
        array $errors,
        array $fieldErrors,
        array $filters,
        array $session
    ): Response {
        $modalHtml = $this->viewRenderer->renderPartial('financial_report/_expense_modal.php', [
            'isEdit' => $isEdit,
            'isDuplicate' => false,
            'expenseId' => $expenseId,
            'expenseUid' => $expenseUid,
            'form' => $form,
            'errors' => $errors,
            'fieldErrors' => $fieldErrors,
            'filters' => $filters,
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
        ]);

        return new Response(
            statusCode: 422,
            headers: [
                'Content-Type' => 'text/html; charset=UTF-8',
                'HX-Retarget' => '#modal-container',
                'HX-Reswap' => 'innerHTML',
            ],
            body: $modalHtml
        );
    }

    /**
     * @param array<string, string> $filters
     * @param array<string, mixed> $session
     */
    private function buildMutationSuccessResponse(
        Request $request,
        array $filters,
        array $session,
        string $flashMessage,
        string $triggerName
    ): Response {
        $bundle = $this->renderReportBundle(
            filters: $filters,
            session: $session,
            contentOob: true,
            chromeOob: true,
            flashMessage: $flashMessage
        );
        $clearModalHtml = '<div id="modal-container" hx-swap-oob="innerHTML"></div>';

        if ($request->isHtmx()) {
            return new Response(
                statusCode: 200,
                headers: [
                    'Content-Type' => 'text/html; charset=UTF-8',
                    'HX-Trigger' => $triggerName,
                ],
                body: $bundle['reportContentHtml']
                    . "\n" . $bundle['tabNavHtml']
                    . "\n" . $bundle['tabInputOobHtml']
                    . "\n" . $bundle['headerActionsHtml']
                    . "\n" . $clearModalHtml
            );
        }

        return Response::redirect('/financial-report?' . http_build_query($this->buildRedirectQueryParams($filters)));
    }

    /**
     * @param array<string, string> $filters
     * @return array<string, string>
     */
    private function buildRedirectQueryParams(array $filters): array
    {
        return [
            'property_id' => $filters['property_id'] ?? 'all',
            'period' => $filters['period'] ?? 'this_month',
            'date_from' => $filters['date_from'] ?? '',
            'date_to' => $filters['date_to'] ?? '',
            'compare' => $filters['compare'] ?? 'prev_period',
            'source' => $filters['source'] ?? 'all',
            'category' => $filters['category'] ?? 'all',
            'tab' => $filters['tab'] ?? FinancialReportFilter::DEFAULT_TAB,
            'search' => $filters['search'] ?? '',
        ];
    }

    /**
     * Generates the report read model once and renders the active tab body, top-level tab nav,
     * and header actions partials in lockstep.
     *
     * @param array<string, string> $filters
     * @param array<string, mixed> $session
     * @return array{
     *     filters: array<string, string>,
     *     tabNavHtml: string,
     *     filterBarHtml: string,
     *     tabInputOobHtml: string,
     *     reportContentHtml: string,
     *     headerActionsHtml: string
     * }
     */
    private function renderReportBundle(
        array $filters,
        array $session,
        bool $contentOob = false,
        bool $chromeOob = false,
        ?string $flashMessage = null
    ): array {
        $filterModel = FinancialReportFilter::fromArray($filters);
        $reportData = $this->reportEngine->generate($filterModel, $this->now);
        $currentSlice = $reportData->current;
        $resolvedFilters = $filterModel->toArray($this->now);
        $csrfToken = (string) ($session['csrf_token'] ?? '');

        $activeQueryParams = array_filter(
            $this->buildRedirectQueryParams($resolvedFilters),
            static fn (string $v): bool => $v !== ''
        );

        $unpricedAirbnbBannerHtml = $this->viewRenderer->renderPartial('financial_report/_unpriced_airbnb_banner.php', [
            'slice' => $currentSlice,
        ]);
        $channelNoticeBannerHtml = $this->viewRenderer->renderPartial('financial_report/_channel_notice_banner.php', [
            'report' => $reportData,
            'activeQueryParams' => $activeQueryParams,
        ]);

        $pendingParafiscalAlert = $reportData->getPendingParafiscalAlertSummary($filterModel->propertyId);

        $activeTabHtml = match ($filterModel->tab) {
            'expenses' => $this->viewRenderer->renderPartial('financial_report/_tab_expenses.php', [
                'slice' => $currentSlice,
                'filters' => $resolvedFilters,
                'activeQueryParams' => $activeQueryParams,
                'csrfToken' => $csrfToken,
            ]),
            'reservations' => $this->viewRenderer->renderPartial('financial_report/_tab_reservations.php', [
                'slice' => $currentSlice,
                'filters' => $resolvedFilters,
                'activeQueryParams' => $activeQueryParams,
                'canAdjustSettlement' => AdminRole::fromSession($session)->isPrivileged(),
                'unpricedAirbnbBannerHtml' => $unpricedAirbnbBannerHtml,
                'channelNoticeBannerHtml' => $channelNoticeBannerHtml,
            ]),
            'legal' => $this->viewRenderer->renderPartial('financial_report/_tab_legal.php', [
                'report' => $reportData,
                'slice' => $currentSlice,
                'filters' => $resolvedFilters,
                'activeQueryParams' => $activeQueryParams,
                'csrfToken' => $csrfToken,
                'unpricedAirbnbBannerHtml' => $unpricedAirbnbBannerHtml,
            ]),
            default => $this->viewRenderer->renderPartial('financial_report/_tab_overview.php', [
                'report' => $reportData,
                'slice' => $currentSlice,
                'filterModel' => $filterModel,
                'filters' => $resolvedFilters,
                'pendingParafiscalAlert' => $pendingParafiscalAlert,
                'unpricedAirbnbBannerHtml' => $unpricedAirbnbBannerHtml,
                'channelNoticeBannerHtml' => $channelNoticeBannerHtml,
            ]),
        };

        $reportContentHtml = $this->viewRenderer->renderPartial('financial_report/_report_content.php', [
            'activeTabHtml' => $activeTabHtml,
            'oob' => $contentOob,
            'flashMessage' => $flashMessage,
        ]);

        $tabNavHtml = $this->viewRenderer->renderPartial('financial_report/_tab_nav.php', [
            'filterModel' => $filterModel,
            'expensesCount' => count($currentSlice->allocatedExpenses),
            'reservationsCount' => count($currentSlice->attributedReservations),
            'pendingParafiscalAlert' => $pendingParafiscalAlert,
            'oob' => $chromeOob,
        ]);

        $filterBarHtml = $this->viewRenderer->renderPartial('financial_report/_filter_bar.php', [
            'filters' => $resolvedFilters,
            'oob' => $chromeOob,
        ]);

        $tabInputOobHtml = sprintf(
            '<input type="hidden" name="tab" id="financial-report-tab-input" value="%s" hx-swap-oob="outerHTML">',
            htmlspecialchars($filterModel->tab, ENT_QUOTES, 'UTF-8')
        );

        $headerActionsHtml = $this->viewRenderer->renderPartial('financial_report/_header_actions.php', [
            'filterModel' => $filterModel,
            'filters' => $resolvedFilters,
            'activeQueryParams' => $activeQueryParams,
            'oob' => $chromeOob,
        ]);

        return [
            'filters' => $resolvedFilters,
            'tabNavHtml' => $tabNavHtml,
            'filterBarHtml' => $filterBarHtml,
            'tabInputOobHtml' => $tabInputOobHtml,
            'reportContentHtml' => $reportContentHtml,
            'headerActionsHtml' => $headerActionsHtml,
        ];
    }

    private function extractExpenseInput(Request $request): ExpenseInput
    {
        return ExpenseInput::fromArray([
            'property_id' => (string) $request->getPost('property_id', ''),
            'category' => (string) $request->getPost('category', ''),
            'title' => (string) $request->getPost('title', ''),
            'amount' => (string) $request->getPost('amount', ''),
            'expense_date' => (string) $request->getPost('expense_date', ''),
            'vendor_name' => (string) $request->getPost('vendor_name', ''),
            'reference_code' => (string) $request->getPost('reference_code', ''),
            'reservation_uid' => (string) $request->getPost('reservation_uid', ''),
            'notes' => (string) $request->getPost('notes', ''),
        ]);
    }

    private function extractParafiscalInput(string $periodKey, string $propertyId, Request $request): ParafiscalSettlementInput
    {
        return ParafiscalSettlementInput::fromArray($periodKey, $propertyId, [
            'settled_amount' => (string) $request->getPost('settled_amount', ''),
            'payment_date' => (string) $request->getPost('payment_date', ''),
            'reference_code' => (string) $request->getPost('reference_code', ''),
            'notes' => (string) $request->getPost('notes', ''),
        ]);
    }

    /**
     * @param array<string, mixed> $session
     */
    private function buildActorContext(Request $request, array $session): ActorContext
    {
        return ActorContext::admin(
            adminUserId: (int) $session['admin_user_id'],
            ipAddress: $request->getClientIp(),
            userAgent: (string) $request->getHeader('User-Agent', '')
        );
    }

    /**
     * @return array<string, string>
     */
    private function resolveFiltersFromRequest(Request $request): array
    {
        $filterModel = FinancialReportFilter::fromQuery([
            'property_id' => (string) $request->getQuery('property_id', 'all'),
            'period' => (string) $request->getQuery('period', ''),
            'date_from' => (string) ($request->getQuery('date_from', $request->getQuery('start_date', ''))),
            'date_to' => (string) ($request->getQuery('date_to', $request->getQuery('end_date', ''))),
            'compare' => (string) $request->getQuery('compare', 'prev_period'),
            'source' => (string) $request->getQuery('source', 'all'),
            'category' => (string) $request->getQuery('category', 'all'),
            'tab' => (string) $request->getQuery('tab', FinancialReportFilter::DEFAULT_TAB),
            'search' => (string) $request->getQuery('search', ''),
        ]);

        return $filterModel->toArray($this->now);
    }

    /**
     * @return array<string, string>
     */
    private function resolveFiltersFromMutationRequest(Request $request): array
    {
        $filterModel = FinancialReportFilter::fromQuery([
            'property_id' => (string) $request->getPost('current_property_id', (string) $request->getQuery('property_id', 'all')),
            'period' => (string) $request->getPost('current_period', (string) $request->getQuery('period', '')),
            'date_from' => (string) $request->getPost('current_date_from', (string) $request->getQuery('date_from', '')),
            'date_to' => (string) $request->getPost('current_date_to', (string) $request->getQuery('date_to', '')),
            'compare' => (string) $request->getPost('current_compare', (string) $request->getQuery('compare', 'prev_period')),
            'source' => (string) $request->getPost('current_source', (string) $request->getQuery('source', 'all')),
            'category' => (string) $request->getPost('current_category', (string) $request->getQuery('category', 'all')),
            'tab' => (string) $request->getPost('current_tab', (string) $request->getQuery('tab', FinancialReportFilter::DEFAULT_TAB)),
            'search' => (string) $request->getPost('current_search', (string) $request->getQuery('search', '')),
        ]);

        return $filterModel->toArray($this->now);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed>|null $currentUser
     * @param-out array<string, mixed> $currentUser
     */
    private function authorizeOrRespond(Request $request, array $session, ?array &$currentUser = null): ?Response
    {
        $currentUser = $this->buildCurrentUser($session);

        if (empty($session['admin_user_id'])) {
            return $request->isHtmx()
                ? Response::htmxUnauthorized('/login')
                : Response::redirect('/login', 302);
        }

        if (!$this->isAuthorized($currentUser)) {
            return $this->forbiddenResponse($request, $currentUser, $session);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $session
     */
    private function verifyCsrf(Request $request, array $session): bool
    {
        $sessionToken = (string) ($session['csrf_token'] ?? '');
        if ($sessionToken === '') {
            return false;
        }

        $clientToken = (string) (
            $request->getHeader('HX-CSRF-TOKEN')
            ?? $request->getHeader('X-CSRF-TOKEN')
            ?? $request->getPost('csrf_token')
            ?? ''
        );

        return $clientToken !== '' && hash_equals($sessionToken, $clientToken);
    }

    /**
     * @param array<string, mixed> $currentUser
     */
    private function isAuthorized(array $currentUser): bool
    {
        $role = (string) ($currentUser['role'] ?? '');
        return in_array($role, self::AUTHORIZED_ROLES, true);
    }

    /**
     * @param array<string, mixed> $currentUser
     * @param array<string, mixed> $session
     */
    private function forbiddenResponse(Request $request, array $currentUser, array $session): Response
    {
        if ($request->isHtmx()) {
            $html = '
                <div class="p-6 text-center">
                    <div class="inline-flex items-center justify-center w-12 h-12 rounded-full bg-rose-100 text-rose-600 mb-3">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <p class="text-sm font-semibold text-rose-800">Access Restricted</p>
                    <p class="text-xs text-gray-500 mt-1">Financial reports and operational expenses require Administrator privileges.</p>
                </div>';
            return Response::html($html, 403);
        }

        $html = $this->viewRenderer->render('errors/403.php', [
            'currentUser' => $currentUser,
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
            'currentRoute' => '/financial-report',
            'title' => '403 Forbidden - Ocean View Flats Admin',
        ]);

        return Response::html($html, 403);
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function buildCurrentUser(array $session): array
    {
        return [
            'id' => isset($session['admin_user_id']) ? (int) $session['admin_user_id'] : null,
            'name' => $session['admin_user_name'] ?? 'Admin',
            'email' => $session['admin_user_email'] ?? ($session['admin_email'] ?? 'admin@oceanviewflats.com'),
            'role' => AdminRole::fromSession($session)->value,
        ];
    }
}
