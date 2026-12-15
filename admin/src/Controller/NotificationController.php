<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\Audit\AuditLogger;
use OceanViewFlats\Admin\Auth\AdminRole;
use OceanViewFlats\Admin\Auth\AdminSessionUser;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Http\Router;
use OceanViewFlats\Admin\Views\AdminNavigationPresenter;
use OceanViewFlats\Admin\Views\ViewRenderer;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRecord;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationPreferenceRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipient;
use OceanViewFlats\Domain\Notifications\AdminNotificationRecipientResolverInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationServiceInterface;
use OceanViewFlats\Domain\Notifications\MonthlyFinancialDigestService;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\OperationalDigestService;

/**
 * Administrative controller for Admin Notification preferences and privileged oversight (/notifications).
 *
 * - Self-service (`GET /notifications`, `POST /notifications/preferences`): enforces per-category
 *   RBAC role ceilings fail-closed on both render and mutation.
 * - Privileged oversight (`admin`/`superadmin` only): Team Recipients management
 *   (`POST /notifications/team/{userId}/preferences`), PII-free Recent Delivery Log (last 50 rows,
 *   filterable by category and status), and Send Test / Preview (`POST /notifications/test`).
 * - Every preference mutation and manual test dispatch is recorded in `admin_audit_logs` (ADR 0017).
 */
final class NotificationController
{
    public const AUDIT_ACTION_PREFERENCES_UPDATED = 'notification_preferences_updated';
    public const AUDIT_ACTION_TEST_DISPATCHED = 'notification_test_dispatched';
    public const AUDIT_ENTITY_PREFERENCE = 'notification_preference';
    public const AUDIT_ENTITY_NOTIFICATION = 'admin_notification';
    public const RECENT_DELIVERY_LOG_LIMIT = 50;
    public const TEST_TYPE_OPERATIONAL_DIGEST = 'operational_digest';
    public const TEST_TYPE_MONTHLY_FINANCIAL = 'monthly_financial';

    /** @var list<string> */
    private const ALLOWED_DELIVERY_STATUSES = [
        AdminNotificationDeliveryRepositoryInterface::STATUS_SENT,
        AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED,
        AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED,
    ];

    public function __construct(
        private readonly AdminNotificationPreferenceRepositoryInterface $preferenceRepository,
        private readonly ViewRenderer $viewRenderer,
        private readonly AuditLogger $auditLogger,
        private readonly ?AdminNotificationDeliveryRepositoryInterface $deliveryRepository = null,
        private readonly ?AdminNotificationServiceInterface $notificationService = null,
        private readonly ?DateTimeImmutable $now = null,
        private readonly ?AdminNotificationRecipientResolverInterface $recipientResolver = null,
        private readonly ?OperationalDigestService $operationalDigestService = null,
        private readonly ?MonthlyFinancialDigestService $monthlyFinancialDigestService = null
    ) {
    }

    /**
     * GET /notifications: Renders the authenticated Admin User's self-service Notification Preferences
     * plus (exclusively for active admin/superadmin operators) Team Recipients, Recent Delivery Log,
     * and Send Test / Preview panels.
     *
     * @param array<string, mixed> $session
     */
    public function index(Request $request, array &$session): Response
    {
        $currentUser = AdminSessionUser::fromSession($session);
        $csrfToken = (string) ($session['csrf_token'] ?? '');
        $viewState = $this->buildSelfServiceViewState($currentUser, $session);
        $isPrivilegedOperator = $this->isPrivilegedViewState($viewState);

        $deliveryFilters = $this->extractDeliveryFilters($request);

        // HTMX partial refresh for Recent Delivery Log filtering (privileged-only, fail-closed)
        $isDeliveryLogPartialRequest = $request->isHtmx()
            && ($request->getQuery('partial') === 'delivery_log'
                || $request->getHeader('HX-Target') === 'delivery-log-container');

        if ($isDeliveryLogPartialRequest) {
            if (!$isPrivilegedOperator) {
                return $this->forbiddenPreferenceResponse(
                    $request,
                    $currentUser,
                    $session,
                    'Privileged role (Admin or Superadmin) is required to view the Recent Delivery Log.'
                );
            }

            $deliveryLogHtml = $this->renderDeliveryLogPartial(
                $deliveryFilters['category'],
                $deliveryFilters['status']
            );

            return Response::html($deliveryLogHtml, 200);
        }

        $flashSuccess = null;
        if (isset($session['flash_success']) && is_string($session['flash_success'])) {
            $flashSuccess = $session['flash_success'];
            unset($session['flash_success']);
        }

        $flashError = null;
        if (isset($session['flash_error']) && is_string($session['flash_error'])) {
            $flashError = $session['flash_error'];
            unset($session['flash_error']);
        }

        $html = $this->renderIndexPage(
            request: $request,
            currentUser: $currentUser,
            csrfToken: $csrfToken,
            viewState: $viewState,
            deliveryCategory: $deliveryFilters['category'],
            deliveryStatus: $deliveryFilters['status'],
            flashSuccess: $flashSuccess,
            flashError: $flashError
        );

        return Response::html($html, 200);
    }

    /**
     * POST /notifications/preferences: Updates the authenticated Admin User's own role-permitted
     * Notification Preferences (CSRF-protected, fail-closed on out-of-ceiling categories).
     *
     * @param array<string, mixed> $session
     */
    public function updatePreferences(Request $request, array &$session): Response
    {
        $currentUser = AdminSessionUser::fromSession($session);
        $csrfToken = (string) ($session['csrf_token'] ?? '');
        $userId = $currentUser['id'];

        if ($userId === null || $userId <= 0) {
            return $this->forbiddenPreferenceResponse(
                $request,
                $currentUser,
                $session,
                'Authenticated Admin User identity is required to update notification preferences.'
            );
        }

        $dbUser = $this->preferenceRepository->findAdminUserById($userId);
        if ($dbUser === null || !$dbUser['is_active']) {
            return $this->forbiddenPreferenceResponse(
                $request,
                $currentUser,
                $session,
                'Inactive or unknown Admin User accounts cannot modify notification preferences.'
            );
        }

        $sessionRole = AdminRole::fromSession($session)->value;
        $dbRole = AdminRole::fromRaw($dbUser['role'])->value;

        // Collect submitted category toggles from either `preferences[cat]` or top-level category keys
        $post = $request->getAllPost();
        $submitted = $this->extractSubmittedPreferences($post);

        if ($submitted['unknown_categories'] !== []) {
            $errorMsg = 'Unknown notification category: ' . implode(', ', $submitted['unknown_categories']) . '.';
            return $this->unprocessablePreferenceResponse($request, $currentUser, $session, $csrfToken, $errorMsg);
        }

        // Fail-closed check: reject ANY out-of-ceiling category before mutating state
        $outOfCeiling = [];
        /** @var array<string, bool> $validUpdates */
        $validUpdates = [];

        foreach ($submitted['categories'] as $categoryValue => $enabled) {
            $category = NotificationCategory::from($categoryValue);
            $isPermitted = $category->isRoleEligible($sessionRole) && $category->isRoleEligible($dbRole);

            if (!$isPermitted) {
                $outOfCeiling[] = $category->label();
                continue;
            }

            $validUpdates[$category->value] = $enabled;
        }

        if ($outOfCeiling !== []) {
            $errorMsg = 'Your current role ceiling does not permit modifying: ' . implode(', ', $outOfCeiling) . '.';
            return $this->forbiddenPreferenceResponse($request, $currentUser, $session, $errorMsg);
        }

        // Fail-closed for viewer or accounts with zero permitted categories
        $eligibleCategories = array_filter(
            NotificationCategory::cases(),
            static fn (NotificationCategory $cat): bool => $cat->isRoleEligible($sessionRole) && $cat->isRoleEligible($dbRole)
        );
        if ($eligibleCategories === []) {
            return $this->forbiddenPreferenceResponse(
                $request,
                $currentUser,
                $session,
                'Your current role does not permit receiving or configuring Admin Notifications.'
            );
        }

        if ($validUpdates === []) {
            return $this->unprocessablePreferenceResponse(
                $request,
                $currentUser,
                $session,
                $csrfToken,
                'No valid notification preference values were submitted.'
            );
        }

        // Snapshot before state (using effective role-bounded preferences)
        $effectiveRole = $this->resolveMoreRestrictiveRole($sessionRole, $dbRole);
        $before = $this->preferenceRepository->getEffectivePreferencesForUser($userId, $effectiveRole, true);

        $this->preferenceRepository->saveUserPreferences(
            adminUserId: $userId,
            preferences: $validUpdates,
            updatedBy: $userId,
            now: $this->now
        );

        $after = $this->preferenceRepository->getEffectivePreferencesForUser($userId, $effectiveRole, true);

        $this->auditLogger->record(
            action: self::AUDIT_ACTION_PREFERENCES_UPDATED,
            entityType: self::AUDIT_ENTITY_PREFERENCE,
            entityId: 'user:' . $userId,
            before: [
                'target_user_id' => $userId,
                'target_role' => $effectiveRole,
                'preferences' => $before,
            ],
            after: [
                'target_user_id' => $userId,
                'target_role' => $effectiveRole,
                'preferences' => $after,
            ],
            adminUserId: $userId,
            ipAddress: $request->getClientIp(),
            userAgent: $request->getHeader('User-Agent')
        );

        $successMsg = 'Your notification preferences have been saved.';

        if ($request->isHtmx()) {
            $viewState = $this->buildSelfServiceViewState($currentUser, $session);
            $html = $this->viewRenderer->renderPartial('notifications/_preferences_form.php', [
                'categoryRows' => $viewState['categoryRows'],
                'hasEditableCategories' => $viewState['hasEditableCategories'],
                'effectiveRole' => $viewState['effectiveRole'],
                'isActive' => $viewState['isActive'],
                'csrfToken' => $csrfToken,
                'inlineSuccess' => $successMsg,
                'inlineError' => null,
            ]);

            return Response::html($html, 200);
        }

        $session['flash_success'] = $successMsg;

        return Response::redirect('/notifications');
    }

    /**
     * POST /notifications/team/{userId}/preferences: Updates another Admin User's role-permitted
     * Notification Preferences (PRIVILEGED + CSRF, enforcing the target user's role ceiling
     * fail-closed and recording before/after diffs in admin_audit_logs).
     *
     * @param array<string, mixed> $session
     */
    public function updateTeamPreferences(Request $request, array &$session): Response
    {
        $currentUser = AdminSessionUser::fromSession($session);
        $csrfToken = (string) ($session['csrf_token'] ?? '');

        $actor = $this->resolvePrivilegedActor($currentUser, $session);
        if ($actor === null) {
            return $this->forbiddenPreferenceResponse(
                $request,
                $currentUser,
                $session,
                'Active Admin or Superadmin privileges are required to manage team notification preferences.'
            );
        }

        $rawTargetId = (string) $request->getAttribute('userId', '');
        if (!preg_match('/^[1-9][0-9]*$/', $rawTargetId)) {
            return $this->notFoundResponse($request, $currentUser, $session, 'Target Admin User was not found.');
        }

        $targetUserId = (int) $rawTargetId;
        $targetUser = $this->preferenceRepository->findAdminUserById($targetUserId);
        if ($targetUser === null) {
            return $this->notFoundResponse($request, $currentUser, $session, 'Target Admin User was not found.');
        }

        $submitted = $this->extractSubmittedPreferences($request->getAllPost());
        if ($submitted['unknown_categories'] !== []) {
            $errorMsg = 'Unknown notification category: ' . implode(', ', $submitted['unknown_categories']) . '.';
            return $this->unprocessableTeamPreferenceResponse(
                $request,
                $currentUser,
                $session,
                $csrfToken,
                $targetUser,
                $errorMsg
            );
        }

        $targetRole = AdminRole::fromRaw($targetUser['role'])->value;

        // Fail-closed check against TARGET user's role ceiling before mutating state
        $outOfCeiling = [];
        /** @var array<string, bool> $validUpdates */
        $validUpdates = [];

        foreach ($submitted['categories'] as $categoryValue => $enabled) {
            $category = NotificationCategory::from($categoryValue);
            if (!$category->isRoleEligible($targetRole)) {
                $outOfCeiling[] = $category->label();
                continue;
            }

            $validUpdates[$category->value] = $enabled;
        }

        if ($outOfCeiling !== []) {
            $errorMsg = sprintf(
                "Target user's role ceiling (%s) does not permit modifying: %s.",
                $targetRole,
                implode(', ', $outOfCeiling)
            );
            return $this->forbiddenPreferenceResponse($request, $currentUser, $session, $errorMsg);
        }

        $targetEligibleCategories = NotificationCategory::eligibleForRole($targetRole);
        if ($targetEligibleCategories === []) {
            return $this->forbiddenPreferenceResponse(
                $request,
                $currentUser,
                $session,
                sprintf(
                    "Target user's role (%s) does not permit receiving or configuring Admin Notifications.",
                    $targetRole
                )
            );
        }

        if (!$targetUser['is_active']) {
            return $this->unprocessableTeamPreferenceResponse(
                $request,
                $currentUser,
                $session,
                $csrfToken,
                $targetUser,
                'Inactive Admin User accounts cannot receive or configure notification preferences.'
            );
        }

        if ($validUpdates === []) {
            return $this->unprocessableTeamPreferenceResponse(
                $request,
                $currentUser,
                $session,
                $csrfToken,
                $targetUser,
                'No valid notification preference values were submitted.'
            );
        }

        $before = $this->preferenceRepository->getEffectivePreferencesForUser($targetUserId, $targetRole, true);

        $this->preferenceRepository->saveUserPreferences(
            adminUserId: $targetUserId,
            preferences: $validUpdates,
            updatedBy: $actor['id'],
            now: $this->now
        );

        $after = $this->preferenceRepository->getEffectivePreferencesForUser($targetUserId, $targetRole, true);

        $this->auditLogger->record(
            action: self::AUDIT_ACTION_PREFERENCES_UPDATED,
            entityType: self::AUDIT_ENTITY_PREFERENCE,
            entityId: 'user:' . $targetUserId,
            before: [
                'target_user_id' => $targetUserId,
                'target_role' => $targetRole,
                'scope' => 'team_admin',
                'preferences' => $before,
            ],
            after: [
                'target_user_id' => $targetUserId,
                'target_role' => $targetRole,
                'scope' => 'team_admin',
                'preferences' => $after,
            ],
            adminUserId: $actor['id'],
            ipAddress: $request->getClientIp(),
            userAgent: $request->getHeader('User-Agent')
        );

        $displayName = $targetUser['name'] !== '' ? $targetUser['name'] : ('Admin #' . $targetUserId);
        $successMsg = sprintf('Updated notification preferences for %s.', $displayName);

        if ($request->isHtmx()) {
            $rawPrefs = $this->preferenceRepository->getRawPreferencesForUser($targetUserId);
            $memberViewModel = $this->buildTeamMemberViewModel($targetUser, $rawPrefs, $actor['id']);
            $html = $this->viewRenderer->renderPartial('notifications/_team_recipient_row.php', [
                'member' => $memberViewModel,
                'csrfToken' => $csrfToken,
                'inlineSuccess' => $successMsg,
                'inlineError' => null,
            ]);

            return Response::html($html, 200);
        }

        $session['flash_success'] = $successMsg;

        return Response::redirect('/notifications');
    }

    /**
     * POST /notifications/test: Dispatches a live [TEST] Operational Digest or Monthly Financial
     * Digest strictly to the acting privileged Admin User using distinct test dedupe keys,
     * leaving scheduled cron idempotency keys untouched.
     *
     * @param array<string, mixed> $session
     */
    public function sendTest(Request $request, array &$session): Response
    {
        $currentUser = AdminSessionUser::fromSession($session);
        $csrfToken = (string) ($session['csrf_token'] ?? '');

        $actor = $this->resolvePrivilegedActor($currentUser, $session);
        if ($actor === null) {
            return $this->forbiddenPreferenceResponse(
                $request,
                $currentUser,
                $session,
                'Active Admin or Superadmin privileges are required to dispatch test notifications.'
            );
        }

        $rawType = strtolower(trim((string) $request->getPost('digest_type', '')));
        $digestType = str_replace('-', '_', $rawType);

        if (!in_array($digestType, [self::TEST_TYPE_OPERATIONAL_DIGEST, self::TEST_TYPE_MONTHLY_FINANCIAL], true)) {
            return $this->unprocessableTestDispatchResponse(
                $request,
                $currentUser,
                $session,
                $csrfToken,
                'Invalid test digest type. Select Operational Digest or Monthly Financial Digest.'
            );
        }

        $recipient = $this->resolveDirectActorRecipient($actor);
        if ($recipient === null) {
            return $this->unprocessableTestDispatchResponse(
                $request,
                $currentUser,
                $session,
                $csrfToken,
                'Your Admin User account does not have a valid email address configured for test delivery.'
            );
        }

        if ($digestType === self::TEST_TYPE_OPERATIONAL_DIGEST) {
            if ($this->operationalDigestService === null) {
                return $this->unprocessableTestDispatchResponse(
                    $request,
                    $currentUser,
                    $session,
                    $csrfToken,
                    'Operational Digest service is not configured in this environment.'
                );
            }

            $result = $this->operationalDigestService->sendTestToRecipient($recipient, $this->now);
            $digestLabel = 'Operational Digest';
        } else {
            if ($this->monthlyFinancialDigestService === null) {
                return $this->unprocessableTestDispatchResponse(
                    $request,
                    $currentUser,
                    $session,
                    $csrfToken,
                    'Monthly Financial Digest service is not configured in this environment.'
                );
            }

            $result = $this->monthlyFinancialDigestService->sendTestToRecipient($recipient, $this->now);
            $digestLabel = 'Monthly Financial Digest';
        }

        $deliveryStatus = $result->sentCount > 0
            ? AdminNotificationDeliveryRepositoryInterface::STATUS_SENT
            : AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED;

        $this->auditLogger->record(
            action: self::AUDIT_ACTION_TEST_DISPATCHED,
            entityType: self::AUDIT_ENTITY_NOTIFICATION,
            entityId: $result->dedupeKey,
            before: null,
            after: [
                'digest_type' => $digestType,
                'category' => $result->category->value,
                'event_type' => $result->eventType,
                'dedupe_key' => $result->dedupeKey,
                'recipient_user_id' => $recipient->userId,
                'recipient_email_masked' => $recipient->maskedEmail(),
                'status' => $deliveryStatus,
                'sent_count' => $result->sentCount,
                'failed_count' => $result->failedCount,
            ],
            adminUserId: $actor['id'],
            ipAddress: $request->getClientIp(),
            userAgent: $request->getHeader('User-Agent')
        );

        if ($result->sentCount > 0) {
            $inlineSuccess = sprintf(
                'Test %s sent to your email address (%s). Scheduled cron idempotency keys were not modified.',
                $digestLabel,
                $recipient->maskedEmail()
            );
            $inlineError = null;
        } else {
            $inlineSuccess = null;
            $inlineError = sprintf(
                'Test %s dispatch failed for %s. Check the Recent Delivery Log for details.',
                $digestLabel,
                $recipient->maskedEmail()
            );
        }

        if ($request->isHtmx()) {
            $panelHtml = $this->renderTestPreviewPanel($currentUser, $csrfToken, $inlineSuccess, $inlineError);
            $updatedLogHtml = $this->renderDeliveryLogPartial('all', 'all');
            $oobHtml = '<div id="delivery-log-container" hx-swap-oob="innerHTML">' . $updatedLogHtml . '</div>';

            return Response::html($panelHtml . $oobHtml, 200);
        }

        if ($inlineSuccess !== null) {
            $session['flash_success'] = $inlineSuccess;
        } else {
            $session['flash_error'] = $inlineError;
        }

        return Response::redirect('/notifications');
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array{
     *     categoryRows: list<array{
     *         value: string,
     *         label: string,
     *         description: string,
     *         cadence: string,
     *         eligible_roles_label: string,
     *         privileged_only: bool,
     *         eligible: bool,
     *         enabled: bool
     *     }>,
     *     hasEditableCategories: bool,
     *     effectiveRole: string,
     *     isActive: bool
     * } $viewState
     */
    private function renderIndexPage(
        Request $request,
        array $currentUser,
        string $csrfToken,
        array $viewState,
        string $deliveryCategory,
        string $deliveryStatus,
        ?string $flashSuccess,
        ?string $flashError,
        ?string $preferencesFormHtmlOverride = null,
        ?string $testPreviewHtmlOverride = null
    ): string {
        $isPrivilegedOperator = $this->isPrivilegedViewState($viewState);

        $preferencesFormHtml = $preferencesFormHtmlOverride ?? $this->viewRenderer->renderPartial('notifications/_preferences_form.php', [
            'categoryRows' => $viewState['categoryRows'],
            'hasEditableCategories' => $viewState['hasEditableCategories'],
            'effectiveRole' => $viewState['effectiveRole'],
            'isActive' => $viewState['isActive'],
            'csrfToken' => $csrfToken,
            'inlineSuccess' => null,
            'inlineError' => null,
        ]);

        $teamRecipientsHtml = null;
        $deliveryLogHtml = null;
        $testPreviewHtml = null;

        if ($isPrivilegedOperator) {
            $teamRecipientsHtml = $this->renderTeamRecipientsPanel($csrfToken, $currentUser['id']);
            $deliveryLogHtml = $this->renderDeliveryLogPartial($deliveryCategory, $deliveryStatus);
            $testPreviewHtml = $testPreviewHtmlOverride ?? $this->renderTestPreviewPanel($currentUser, $csrfToken, null, null);
        }

        $deliveryCategoryOptions = [];
        foreach (NotificationCategory::cases() as $category) {
            $deliveryCategoryOptions[] = [
                'value' => $category->value,
                'label' => $category->label(),
            ];
        }

        return $this->viewRenderer->render('notifications/index.php', [
            'currentUser' => $currentUser,
            'csrfToken' => $csrfToken,
            'currentRoute' => Router::normalizePath($request->getUri()),
            'title' => 'Notifications - Ocean View Flats Admin',
            'flashSuccess' => $flashSuccess,
            'flashError' => $flashError,
            'preferencesFormHtml' => $preferencesFormHtml,
            'effectiveRole' => $viewState['effectiveRole'],
            'hasEditableCategories' => $viewState['hasEditableCategories'],
            'isActive' => $viewState['isActive'],
            'isPrivilegedOperator' => $isPrivilegedOperator,
            'teamRecipientsHtml' => $teamRecipientsHtml,
            'deliveryLogHtml' => $deliveryLogHtml,
            'testPreviewHtml' => $testPreviewHtml,
            'selectedDeliveryCategory' => $deliveryCategory,
            'selectedDeliveryStatus' => $deliveryStatus,
            'deliveryCategoryOptions' => $deliveryCategoryOptions,
            'deliveryRepositoryAvailable' => $this->deliveryRepository !== null,
            'notificationServiceAvailable' => $this->notificationService !== null,
        ]);
    }

    private function renderTeamRecipientsPanel(string $csrfToken, ?int $currentUserId): string
    {
        $allUsers = $this->preferenceRepository->listAllAdminUsers();
        $userIds = array_map(static fn (array $u): int => $u['id'], $allUsers);
        $rawPrefsByUser = $this->preferenceRepository->getRawPreferencesForUsers($userIds);

        $rowHtmlList = [];
        $activeCount = 0;
        $inactiveCount = 0;

        foreach ($allUsers as $user) {
            if ($user['is_active']) {
                $activeCount++;
            } else {
                $inactiveCount++;
            }

            $memberModel = $this->buildTeamMemberViewModel(
                $user,
                $rawPrefsByUser[$user['id']] ?? [],
                $currentUserId
            );

            $rowHtmlList[] = $this->viewRenderer->renderPartial('notifications/_team_recipient_row.php', [
                'member' => $memberModel,
                'csrfToken' => $csrfToken,
                'inlineSuccess' => null,
                'inlineError' => null,
            ]);
        }

        return $this->viewRenderer->renderPartial('notifications/_team_recipients_panel.php', [
            'memberRowHtmlList' => $rowHtmlList,
            'totalMembers' => count($allUsers),
            'activeMembers' => $activeCount,
            'inactiveMembers' => $inactiveCount,
        ]);
    }

    /**
     * @param array{id: int, email: string, name: string, role: string, is_active: bool} $user
     * @param array<string, bool> $rawPrefs
     * @return array{
     *     id: int,
     *     name: string,
     *     email: string,
     *     role: string,
     *     role_badge_classes: string,
     *     is_active: bool,
     *     is_current_user: bool,
     *     has_editable_categories: bool,
     *     categories: list<array{
     *         value: string,
     *         label: string,
     *         short_label: string,
     *         eligible: bool,
     *         enabled: bool
     *     }>
     * }
     */
    private function buildTeamMemberViewModel(array $user, array $rawPrefs, ?int $currentUserId): array
    {
        $roleEnum = AdminRole::fromRaw($user['role']);
        $roleValue = $roleEnum->value;
        $isActive = $user['is_active'];

        $categories = [];
        $hasEditable = false;

        foreach (NotificationCategory::cases() as $category) {
            $eligible = $isActive && $category->isRoleEligible($roleValue);
            if ($eligible) {
                $hasEditable = true;
            }

            $categories[] = [
                'value' => $category->value,
                'label' => $category->label(),
                'short_label' => $this->shortCategoryLabel($category),
                'eligible' => $eligible,
                'enabled' => $eligible ? ($rawPrefs[$category->value] ?? true) : false,
            ];
        }

        return [
            'id' => $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $roleValue,
            'role_badge_classes' => AdminNavigationPresenter::resolveRoleBadgeClasses($roleEnum),
            'is_active' => $isActive,
            'is_current_user' => $currentUserId !== null && $currentUserId === $user['id'],
            'has_editable_categories' => $hasEditable,
            'categories' => $categories,
        ];
    }

    private function shortCategoryLabel(NotificationCategory $category): string
    {
        return match ($category) {
            NotificationCategory::OPERATIONAL_DIGEST => 'Operational Digest',
            NotificationCategory::IMMEDIATE_OPERATIONAL_ALERTS => 'Immediate Alerts',
            NotificationCategory::TRANSACTIONAL_HOST_NOTICES => 'Host Notices',
            NotificationCategory::FINANCIAL_PARAFISCAL_REPORTS => 'Financial & Parafiscal',
            NotificationCategory::PAYMENT_SECURITY_ANOMALIES => 'Payment & Security',
        };
    }

    private function renderDeliveryLogPartial(string $selectedCategory, string $selectedStatus): string
    {
        $records = [];
        if ($this->deliveryRepository !== null) {
            $records = $this->deliveryRepository->listRecent(
                limit: self::RECENT_DELIVERY_LOG_LIMIT,
                category: $selectedCategory !== 'all' ? $selectedCategory : null,
                status: $selectedStatus !== 'all' ? $selectedStatus : null
            );
        }

        $deliveries = array_map(
            static function (AdminNotificationDeliveryRecord $record): array {
                $categoryEnum = NotificationCategory::tryFrom($record->category);

                return [
                    'id' => $record->id,
                    'created_at' => $record->createdAt,
                    'category' => $record->category,
                    'category_label' => $categoryEnum !== null ? $categoryEnum->label() : $record->category,
                    'event_type' => $record->eventType,
                    'is_test' => str_ends_with($record->eventType, '_test') || str_starts_with($record->dedupeKey, 'test_'),
                    'recipient_email_masked' => $record->recipientEmailMasked,
                    'is_fallback' => $record->recipientScope === 'fallback',
                    'subject' => $record->subject,
                    'status' => $record->status,
                    'error_message' => $record->errorMessage,
                ];
            },
            $records
        );

        return $this->viewRenderer->renderPartial('notifications/_delivery_log.php', [
            'deliveries' => $deliveries,
            'selectedCategory' => $selectedCategory,
            'selectedStatus' => $selectedStatus,
            'limit' => self::RECENT_DELIVERY_LOG_LIMIT,
        ]);
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     */
    private function renderTestPreviewPanel(
        array $currentUser,
        string $csrfToken,
        ?string $inlineSuccess,
        ?string $inlineError
    ): string {
        $effectiveNow = $this->effectiveNow();
        $operationalDigestDate = $effectiveNow->format('Y-m-d');
        $monthlyFinancialPeriodKey = $this->monthlyFinancialDigestService !== null
            ? $this->monthlyFinancialDigestService->resolveClosedMonthPeriodKey($effectiveNow)
            : $effectiveNow->modify('first day of last month')->format('Y-m');

        $recipientEmail = $currentUser['email'] !== '' ? $currentUser['email'] : 'your account email';

        return $this->viewRenderer->renderPartial('notifications/_test_preview_panel.php', [
            'recipientEmail' => $recipientEmail,
            'csrfToken' => $csrfToken,
            'operationalDigestDate' => $operationalDigestDate,
            'monthlyFinancialPeriodKey' => $monthlyFinancialPeriodKey,
            'canSendOperationalTest' => $this->operationalDigestService !== null,
            'canSendFinancialTest' => $this->monthlyFinancialDigestService !== null,
            'inlineSuccess' => $inlineSuccess,
            'inlineError' => $inlineError,
        ]);
    }

    /**
     * @return array{category: string, status: string}
     */
    private function extractDeliveryFilters(Request $request): array
    {
        $rawCategory = $request->getQuery('delivery_category') ?? $request->getQuery('category') ?? 'all';
        $category = trim((string) $rawCategory);
        if ($category !== 'all' && !in_array($category, NotificationCategory::values(), true)) {
            $category = 'all';
        }

        $rawStatus = $request->getQuery('delivery_status') ?? $request->getQuery('status') ?? 'all';
        $status = strtolower(trim((string) $rawStatus));
        if ($status !== 'all' && !in_array($status, self::ALLOWED_DELIVERY_STATUSES, true)) {
            $status = 'all';
        }

        return [
            'category' => $category,
            'status' => $status,
        ];
    }

    /**
     * Verifies the acting user is authenticated, active in DB, and holds a privileged role
     * in BOTH session and database (fail-closed against stale sessions after demotion/deactivation).
     *
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array<string, mixed> $session
     * @return array{id: int, email: string, name: string, role: string, is_active: bool}|null
     */
    private function resolvePrivilegedActor(array $currentUser, array $session): ?array
    {
        $actorId = $currentUser['id'];
        if ($actorId === null || $actorId <= 0) {
            return null;
        }

        if (!AdminRole::fromSession($session)->isPrivileged()) {
            return null;
        }

        $dbUser = $this->preferenceRepository->findAdminUserById($actorId);
        if ($dbUser === null || !$dbUser['is_active']) {
            return null;
        }

        if (!AdminRole::fromRaw($dbUser['role'])->isPrivileged()) {
            return null;
        }

        return $dbUser;
    }

    /**
     * @param array{id: int, email: string, name: string, role: string, is_active: bool} $actor
     */
    private function resolveDirectActorRecipient(array $actor): ?AdminNotificationRecipient
    {
        if ($this->recipientResolver !== null) {
            return $this->recipientResolver->resolveDirectRecipient($actor['id']);
        }

        if (!$actor['is_active'] || $actor['email'] === '' || filter_var($actor['email'], FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return new AdminNotificationRecipient(
            userId: $actor['id'],
            email: $actor['email'],
            name: $actor['name'] !== '' ? $actor['name'] : 'Admin',
            role: $actor['role'],
            isFallback: false
        );
    }

    /**
     * @param array{
     *     categoryRows: list<array{
     *         value: string,
     *         label: string,
     *         description: string,
     *         cadence: string,
     *         eligible_roles_label: string,
     *         privileged_only: bool,
     *         eligible: bool,
     *         enabled: bool
     *     }>,
     *     hasEditableCategories: bool,
     *     effectiveRole: string,
     *     isActive: bool
     * } $viewState
     */
    private function isPrivilegedViewState(array $viewState): bool
    {
        return $viewState['isActive'] && AdminRole::fromRaw($viewState['effectiveRole'])->isPrivileged();
    }

    private function effectiveNow(): DateTimeImmutable
    {
        $tz = new DateTimeZone('America/Bogota');

        return ($this->now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array<string, mixed> $session
     * @return array{
     *     categoryRows: list<array{
     *         value: string,
     *         label: string,
     *         description: string,
     *         cadence: string,
     *         eligible_roles_label: string,
     *         privileged_only: bool,
     *         eligible: bool,
     *         enabled: bool
     *     }>,
     *     hasEditableCategories: bool,
     *     effectiveRole: string,
     *     isActive: bool
     * }
     */
    private function buildSelfServiceViewState(array $currentUser, array $session): array
    {
        $userId = $currentUser['id'];
        $dbUser = $userId !== null && $userId > 0
            ? $this->preferenceRepository->findAdminUserById($userId)
            : null;

        $sessionRole = AdminRole::fromSession($session)->value;
        // Fail closed when the authenticated user no longer exists in admin_users
        // (e.g., deleted while holding a live session), matching resolvePrivilegedActor().
        $dbRole = $dbUser !== null ? AdminRole::fromRaw($dbUser['role'])->value : AdminRole::VIEWER->value;
        $isActive = $dbUser !== null && $dbUser['is_active'];
        $effectiveRole = $this->resolveMoreRestrictiveRole($sessionRole, $dbRole);

        $rawPrefs = ($userId !== null && $userId > 0 && $isActive)
            ? $this->preferenceRepository->getRawPreferencesForUser($userId)
            : [];

        $rows = [];
        $hasEditable = false;

        foreach (NotificationCategory::cases() as $category) {
            $eligible = $isActive
                && $category->isRoleEligible($sessionRole)
                && $category->isRoleEligible($dbRole);

            if ($eligible) {
                $hasEditable = true;
            }

            $enabled = $eligible ? ($rawPrefs[$category->value] ?? true) : false;

            $rows[] = [
                'value' => $category->value,
                'label' => $category->label(),
                'description' => $category->description(),
                'cadence' => $category->cadenceLabel(),
                'eligible_roles_label' => $category->eligibleRolesLabel(),
                'privileged_only' => $category->isPrivilegedOnly(),
                'eligible' => $eligible,
                'enabled' => $enabled,
            ];
        }

        return [
            'categoryRows' => $rows,
            'hasEditableCategories' => $hasEditable,
            'effectiveRole' => $effectiveRole,
            'isActive' => $isActive,
        ];
    }

    /**
     * Extracts submitted category toggles from POST payload while catching unknown keys
     * and top-level category tampering.
     *
     * @param array<string, mixed> $post
     * @return array{categories: array<string, bool>, unknown_categories: list<string>}
     */
    private function extractSubmittedPreferences(array $post): array
    {
        $categories = [];
        $unknown = [];

        if (isset($post['preferences']) && is_array($post['preferences'])) {
            foreach ($post['preferences'] as $rawKey => $rawVal) {
                $key = trim((string) $rawKey);
                $cat = NotificationCategory::tryFrom($key);
                if ($cat === null) {
                    $unknown[] = $key;
                    continue;
                }
                $categories[$cat->value] = $this->parseBooleanFlag($rawVal);
            }
        }

        // Also inspect top-level keys for any canonical NotificationCategory value (catches tampering or flat submissions)
        foreach ($post as $rawKey => $rawVal) {
            $key = trim((string) $rawKey);
            if ($key === 'csrf_token' || $key === 'preferences') {
                continue;
            }
            $cat = NotificationCategory::tryFrom($key);
            if ($cat !== null) {
                $categories[$cat->value] = $this->parseBooleanFlag($rawVal);
            }
        }

        return [
            'categories' => $categories,
            'unknown_categories' => $unknown,
        ];
    }

    private function parseBooleanFlag(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw)) {
            return $raw === 1;
        }
        if (is_string($raw) || is_float($raw)) {
            return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'on', 'yes'], true);
        }

        return false;
    }

    private function resolveMoreRestrictiveRole(string $roleA, string $roleB): string
    {
        $rank = [
            'viewer' => 0,
            'manager' => 1,
            'admin' => 2,
            'superadmin' => 3,
        ];

        $rankA = $rank[$roleA] ?? 0;
        $rankB = $rank[$roleB] ?? 0;

        return $rankA <= $rankB ? $roleA : $roleB;
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array<string, mixed> $session
     */
    private function forbiddenPreferenceResponse(
        Request $request,
        array $currentUser,
        array $session,
        string $reason
    ): Response {
        if ($request->isHtmx()) {
            $html = '<div class="p-4 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-sm" role="alert">'
                . '<p class="font-semibold">Permission Denied</p>'
                . '<p class="text-xs mt-1">' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '</p>'
                . '</div>';

            return Response::html($html, 403);
        }

        $html = $this->viewRenderer->render('errors/403.php', [
            'currentUser' => $currentUser,
            'csrfToken' => (string) ($session['csrf_token'] ?? ''),
            'currentRoute' => Router::normalizePath($request->getUri()),
            'title' => '403 Forbidden - Ocean View Flats Admin',
            'flashError' => $reason,
        ]);

        return Response::html($html, 403);
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array<string, mixed> $session
     */
    private function notFoundResponse(
        Request $request,
        array $currentUser,
        array $session,
        string $reason
    ): Response {
        if ($request->isHtmx()) {
            $html = '<div class="p-4 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-sm" role="alert">'
                . '<p class="font-semibold">Not Found</p>'
                . '<p class="text-xs mt-1">' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '</p>'
                . '</div>';

            return Response::html($html, 404);
        }

        $csrfToken = (string) ($session['csrf_token'] ?? '');
        $viewState = $this->buildSelfServiceViewState($currentUser, $session);
        $html = $this->renderIndexPage(
            request: $request,
            currentUser: $currentUser,
            csrfToken: $csrfToken,
            viewState: $viewState,
            deliveryCategory: 'all',
            deliveryStatus: 'all',
            flashSuccess: null,
            flashError: $reason
        );

        return Response::html($html, 404);
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array<string, mixed> $session
     */
    private function unprocessablePreferenceResponse(
        Request $request,
        array $currentUser,
        array $session,
        string $csrfToken,
        string $errorMsg
    ): Response {
        $viewState = $this->buildSelfServiceViewState($currentUser, $session);
        $formHtml = $this->viewRenderer->renderPartial('notifications/_preferences_form.php', [
            'categoryRows' => $viewState['categoryRows'],
            'hasEditableCategories' => $viewState['hasEditableCategories'],
            'effectiveRole' => $viewState['effectiveRole'],
            'isActive' => $viewState['isActive'],
            'csrfToken' => $csrfToken,
            'inlineSuccess' => null,
            'inlineError' => $errorMsg,
        ]);

        if ($request->isHtmx()) {
            return Response::html($formHtml, 422);
        }

        $fullHtml = $this->renderIndexPage(
            request: $request,
            currentUser: $currentUser,
            csrfToken: $csrfToken,
            viewState: $viewState,
            deliveryCategory: 'all',
            deliveryStatus: 'all',
            flashSuccess: null,
            flashError: $errorMsg,
            preferencesFormHtmlOverride: $formHtml
        );

        return Response::html($fullHtml, 422);
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array<string, mixed> $session
     * @param array{id: int, email: string, name: string, role: string, is_active: bool} $targetUser
     */
    private function unprocessableTeamPreferenceResponse(
        Request $request,
        array $currentUser,
        array $session,
        string $csrfToken,
        array $targetUser,
        string $errorMsg
    ): Response {
        if ($request->isHtmx()) {
            $rawPrefs = $this->preferenceRepository->getRawPreferencesForUser($targetUser['id']);
            $memberModel = $this->buildTeamMemberViewModel($targetUser, $rawPrefs, $currentUser['id']);
            $html = $this->viewRenderer->renderPartial('notifications/_team_recipient_row.php', [
                'member' => $memberModel,
                'csrfToken' => $csrfToken,
                'inlineSuccess' => null,
                'inlineError' => $errorMsg,
            ]);

            return Response::html($html, 422);
        }

        $viewState = $this->buildSelfServiceViewState($currentUser, $session);
        $fullHtml = $this->renderIndexPage(
            request: $request,
            currentUser: $currentUser,
            csrfToken: $csrfToken,
            viewState: $viewState,
            deliveryCategory: 'all',
            deliveryStatus: 'all',
            flashSuccess: null,
            flashError: $errorMsg
        );

        return Response::html($fullHtml, 422);
    }

    /**
     * @param array{id: int|null, name: string, email: string, role: string} $currentUser
     * @param array<string, mixed> $session
     */
    private function unprocessableTestDispatchResponse(
        Request $request,
        array $currentUser,
        array $session,
        string $csrfToken,
        string $errorMsg
    ): Response {
        $panelHtml = $this->renderTestPreviewPanel($currentUser, $csrfToken, null, $errorMsg);

        if ($request->isHtmx()) {
            return Response::html($panelHtml, 422);
        }

        $viewState = $this->buildSelfServiceViewState($currentUser, $session);
        $fullHtml = $this->renderIndexPage(
            request: $request,
            currentUser: $currentUser,
            csrfToken: $csrfToken,
            viewState: $viewState,
            deliveryCategory: 'all',
            deliveryStatus: 'all',
            flashSuccess: null,
            flashError: $errorMsg,
            testPreviewHtmlOverride: $panelHtml
        );

        return Response::html($fullHtml, 422);
    }
}
