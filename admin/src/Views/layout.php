<!DOCTYPE html>
<html lang="en" class="h-full bg-gray-50">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
    <title><?= htmlspecialchars($title ?? 'Admin Console - Ocean View Flats', ENT_QUOTES, 'UTF-8') ?></title>
    <!-- Favicons & Touch Icons -->
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=20260614">
    <link rel="icon" type="image/png" href="/favicon-96x96.png?v=20260614" sizes="96x96">
    <link rel="shortcut icon" href="/favicon.ico?v=20260614">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=20260614">
    <!-- PWA & Mobile Web App Metadata -->
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="OVF Admin">
    <meta name="theme-color" content="#c084fc">
    <link rel="manifest" href="/site.webmanifest?v=20260614">
    <!-- Local Compiled Tailwind CSS & Admin Styles -->
    <link rel="stylesheet" href="/assets/admin.css">
    <!-- HTMX Configuration: Allow 422 Unprocessable Entity responses to swap into targets; enforce strict CSP-compatible flags -->
    <meta name="htmx-config" content='{"allowEval": false, "allowScriptTags": false, "includeIndicatorStyles": false, "responseHandling": [{"code": "204", "swap": false}, {"code": "[23]..", "swap": true}, {"code": "422", "swap": true}, {"code": "[45]..", "swap": false, "error": true}, {"code": "...", "swap": false}]}'>
    <!-- Local Vendored HTMX -->
    <script src="/assets/htmx.min.js"></script>
    <?php $effectiveCsrfToken = (string) ($csrfToken ?? ($_SESSION['csrf_token'] ?? '')); ?>
    <meta name="csrf-token" content="<?= htmlspecialchars($effectiveCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
</head>
<body class="min-h-full flex flex-col font-sans text-gray-900 antialiased" hx-headers='{"HX-CSRF-Token": "<?= htmlspecialchars($effectiveCsrfToken, ENT_QUOTES, 'UTF-8') ?>"}'>

<div id="global-progress-bar" class="fixed top-0 left-0 w-full h-1 bg-indigo-600 z-50 pointer-events-none transition-all duration-300 ease-out opacity-0" style="width: 0%;" role="status" aria-live="polite" aria-label="Loading"></div>
<div id="global-alert-container" class="fixed top-4 right-4 z-50 pointer-events-none space-y-2" role="alert" aria-live="assertive" data-msg-error="Network or server error occurred. Please try again." data-msg-dismiss="Dismiss alert"></div>

<?php if (!empty($currentUser) && is_array($currentUser)): ?>
<?php $nav = \OceanViewFlats\Admin\Views\AdminNavigationPresenter::fromViewData($currentUser, (string) ($currentRoute ?? '')); ?>
<header class="bg-white border-b border-gray-200 sticky top-0 z-30 shadow-sm">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex items-center justify-between gap-4 h-16">
            <div class="flex items-center gap-4 xl:gap-6 min-w-0">
                <a href="/" class="flex items-center space-x-2.5 text-indigo-700 font-bold text-lg tracking-tight shrink-0 whitespace-nowrap">
                    <svg class="w-7 h-7 text-indigo-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path>
                    </svg>
                    <span class="whitespace-nowrap">Ocean View Flats <span class="text-xs bg-indigo-100 text-indigo-800 uppercase px-2 py-0.5 rounded font-semibold ml-1">Admin</span></span>
                </a>
                <nav class="hidden lg:flex items-center space-x-1" aria-label="Primary navigation">
                    <?php $renderedPrivilegedDivider = false; ?>
                    <?php foreach ($nav->navigationItems as $navItem): ?>
                        <?php if ($navItem['privileged'] && !$renderedPrivilegedDivider): ?>
                            <?php $renderedPrivilegedDivider = true; ?>
                            <span class="mx-1.5 h-5 w-px bg-gray-200 shrink-0" aria-hidden="true" data-nav-privileged-divider="true"></span>
                        <?php endif; ?>
                        <a href="<?= htmlspecialchars($navItem['href'], ENT_QUOTES, 'UTF-8') ?>"<?= $navItem['active'] ? ' aria-current="page"' : '' ?> class="shrink-0 whitespace-nowrap px-2.5 xl:px-3 py-2 rounded-md text-sm font-medium transition <?= $navItem['active'] ? 'bg-indigo-50 text-indigo-700 font-semibold' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-100' ?>">
                            <?= htmlspecialchars($navItem['label'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            </div>
            <div id="admin-user-menu-wrapper" class="hidden lg:flex items-center relative shrink-0">
                <button type="button"
                        id="admin-user-menu-button"<?= $nav->hasActiveUserMenuItem ? ' data-admin-user-menu-active="true"' : '' ?>
                        class="inline-flex items-center gap-2 rounded-full pl-1 pr-2 py-1 text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1 transition cursor-pointer <?= $nav->hasActiveUserMenuItem ? 'bg-indigo-50 text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-100' : 'text-gray-700 hover:bg-gray-100' ?>"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        aria-controls="admin-user-menu"
                        aria-label="<?= htmlspecialchars('Admin User menu for ' . $nav->userName, ENT_QUOTES, 'UTF-8') ?>">
                    <span class="relative inline-flex shrink-0">
                        <span data-admin-avatar-slot="desktop-trigger"
                              data-avatar-data="<?= htmlspecialchars($nav->userAvatarData, ENT_QUOTES, 'UTF-8') ?>"
                              class="inline-flex items-center justify-center h-8 w-8 rounded-full overflow-hidden bg-indigo-100 text-indigo-700 text-xs font-semibold border border-gray-200 select-none shrink-0"
                              aria-hidden="true"><?= htmlspecialchars($nav->userInitials, ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="absolute bottom-0 right-0 block h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-white" aria-hidden="true" data-admin-presence-indicator="true"></span>
                    </span>
                    <span class="hidden xl:inline-block max-w-36 truncate <?= $nav->hasActiveUserMenuItem ? 'font-semibold text-indigo-700' : 'font-medium text-gray-800' ?>" data-admin-trigger-name="true"><?= htmlspecialchars($nav->userName, ENT_QUOTES, 'UTF-8') ?></span>
                    <svg id="admin-user-menu-chevron" class="h-4 w-4 shrink-0 transition-transform duration-150 <?= $nav->hasActiveUserMenuItem ? 'text-indigo-600' : 'text-gray-500' ?>" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                    </svg>
                </button>
                <div id="admin-user-menu"
                     role="menu"
                     aria-labelledby="admin-user-menu-button"
                     class="hidden absolute right-0 top-full mt-2 w-64 origin-top-right rounded-lg bg-white shadow-lg ring-1 ring-black/5 border border-gray-200 py-1 z-40">
                    <div class="px-4 py-3 flex items-center gap-3">
                        <span data-admin-avatar-slot="desktop-menu"
                              data-avatar-data="<?= htmlspecialchars($nav->userAvatarData, ENT_QUOTES, 'UTF-8') ?>"
                              class="inline-flex items-center justify-center h-10 w-10 rounded-full overflow-hidden bg-indigo-100 text-indigo-700 text-sm font-semibold border border-gray-200 select-none shrink-0"
                              aria-hidden="true"><?= htmlspecialchars($nav->userInitials, ENT_QUOTES, 'UTF-8') ?></span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-gray-900 truncate" data-admin-user-name="true"><?= htmlspecialchars($nav->userName, ENT_QUOTES, 'UTF-8') ?></p>
                            <?php if ($nav->userEmail !== ''): ?>
                                <p class="text-xs text-gray-500 truncate mt-0.5" data-admin-user-email="true"><?= htmlspecialchars($nav->userEmail, ENT_QUOTES, 'UTF-8') ?></p>
                            <?php endif; ?>
                            <div class="mt-1.5">
                                <span data-admin-role-badge="true" class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?= $nav->roleBadgeClasses ?>"><?= htmlspecialchars($nav->userRole->value, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        </div>
                    </div>
                    <hr aria-hidden="true" class="my-1 border-gray-100">
                    <div class="px-1 py-1 space-y-0.5">
                        <?php foreach ($nav->userMenuItems as $menuItem): ?>
                            <a href="<?= htmlspecialchars($menuItem['href'], ENT_QUOTES, 'UTF-8') ?>"
                               role="menuitem"<?= $menuItem['active'] ? ' aria-current="page"' : '' ?>
                               class="w-full flex items-center gap-2 px-3 py-2 text-left text-sm rounded-md transition focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500 <?= $menuItem['active'] ? 'bg-indigo-50 text-indigo-700 font-semibold focus-visible:bg-indigo-100' : 'font-medium text-gray-700 hover:text-gray-900 hover:bg-gray-100 focus-visible:bg-gray-100 focus-visible:text-gray-900' ?>">
                                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                                </svg>
                                <span><?= htmlspecialchars($menuItem['label'], ENT_QUOTES, 'UTF-8') ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <hr aria-hidden="true" class="my-1 border-gray-100">
                    <form method="POST" action="/logout" class="px-1 py-1">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($effectiveCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit"
                                role="menuitem"
                                class="w-full flex items-center gap-2 px-3 py-2 text-left text-sm font-medium text-gray-700 hover:text-red-600 hover:bg-red-50 focus:outline-none focus-visible:bg-red-50 focus-visible:text-red-600 rounded-md transition cursor-pointer">
                            <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path>
                            </svg>
                            <span>Sign Out</span>
                        </button>
                    </form>
                </div>
            </div>
            <div class="flex items-center lg:hidden shrink-0">
                <button type="button"
                        id="mobile-menu-button"
                        class="inline-flex items-center justify-center p-2 rounded-md text-gray-600 hover:text-gray-900 hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-indigo-500 transition"
                        aria-controls="mobile-menu"
                        aria-expanded="false"
                        aria-label="Toggle navigation menu">
                    <svg id="mobile-menu-icon-open" class="block h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                    </svg>
                    <svg id="mobile-menu-icon-close" class="hidden h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
        </div>
    </div>
    <div id="mobile-menu" class="hidden lg:hidden border-t border-gray-200 bg-white">
        <nav class="px-4 pt-2 pb-3 space-y-1" aria-label="Mobile navigation">
            <?php foreach ($nav->navigationItems as $navItem): ?>
                <a href="<?= htmlspecialchars($navItem['href'], ENT_QUOTES, 'UTF-8') ?>"<?= $navItem['active'] ? ' aria-current="page"' : '' ?> class="block px-3 py-2 rounded-md text-base font-medium whitespace-nowrap <?= $navItem['active'] ? 'bg-indigo-50 text-indigo-700 font-semibold' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-100' ?>">
                    <?= htmlspecialchars($navItem['label'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="pt-3 pb-3 border-t border-gray-200 px-4 space-y-3" data-mobile-account-section="true">
            <div class="flex items-center gap-3 min-w-0">
                <span class="relative inline-flex shrink-0">
                    <span data-admin-avatar-slot="mobile-drawer"
                          data-avatar-data="<?= htmlspecialchars($nav->userAvatarData, ENT_QUOTES, 'UTF-8') ?>"
                          class="inline-flex items-center justify-center h-8 w-8 rounded-full overflow-hidden bg-indigo-100 text-indigo-700 text-xs font-semibold border border-gray-200 select-none shrink-0"
                          aria-hidden="true"><?= htmlspecialchars($nav->userInitials, ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="absolute bottom-0 right-0 block h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-white" aria-hidden="true" data-admin-presence-indicator="true"></span>
                </span>
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-sm font-medium text-gray-900 truncate" data-admin-user-name="true"><?= htmlspecialchars($nav->userName, ENT_QUOTES, 'UTF-8') ?></span>
                        <span data-admin-role-badge="true" class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?= $nav->roleBadgeClasses ?>"><?= htmlspecialchars($nav->userRole->value, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <?php if ($nav->userEmail !== ''): ?>
                        <p class="text-xs text-gray-500 truncate mt-0.5" data-admin-user-email="true"><?= htmlspecialchars($nav->userEmail, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="space-y-1">
                <?php foreach ($nav->userMenuItems as $menuItem): ?>
                    <a href="<?= htmlspecialchars($menuItem['href'], ENT_QUOTES, 'UTF-8') ?>"<?= $menuItem['active'] ? ' aria-current="page"' : '' ?> class="w-full flex items-center gap-2.5 px-3 py-2 rounded-md text-base whitespace-nowrap transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 <?= $menuItem['active'] ? 'bg-indigo-50 text-indigo-700 font-semibold' : 'font-medium text-gray-600 hover:text-gray-900 hover:bg-gray-100' ?>">
                        <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                        </svg>
                        <span><?= htmlspecialchars($menuItem['label'], ENT_QUOTES, 'UTF-8') ?></span>
                    </a>
                <?php endforeach; ?>
                <form method="POST" action="/logout" class="w-full">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($effectiveCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="w-full flex items-center gap-2.5 px-3 py-2 rounded-md text-left text-base font-medium text-gray-600 hover:text-red-600 hover:bg-red-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 transition cursor-pointer whitespace-nowrap">
                        <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path>
                        </svg>
                        <span>Sign Out</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</header>
<?php endif; ?>

<main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6">
    <?php if (!empty($flashSuccess)): ?>
        <div class="mb-6 p-4 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm flex items-center space-x-3">
            <svg class="w-5 h-5 text-emerald-500 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
            </svg>
            <span><?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    <?php endif; ?>

    <?php if (!empty($flashError)): ?>
        <div class="mb-6 p-4 rounded-md bg-rose-50 border border-rose-200 text-rose-800 text-sm flex items-center space-x-3">
            <svg class="w-5 h-5 text-rose-500 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"></path>
            </svg>
            <span><?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    <?php endif; ?>

    <?= $content ?? '' ?>
</main>

<footer class="bg-white border-t border-gray-200 mt-auto py-4">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex justify-between items-center text-xs text-gray-500">
        <span>&copy; <?= date('Y') ?> Ocean View Flats. Property Operations & Booking Engine.</span>
        <span>Isolated Subdomain Control &bull; PHP 8.3 &bull; HTMX 1.9</span>
    </div>
</footer>

    <script src="/assets/random-avatar-generator.js"></script>
    <script src="/assets/calendar-selection.js"></script>
    <script src="/assets/admin.js"></script>

</body>
</html>
