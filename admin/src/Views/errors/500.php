<div class="min-h-[60vh] flex flex-col items-center justify-center text-center px-4">
    <div class="w-16 h-16 bg-rose-100 text-rose-600 rounded-full flex items-center justify-center mb-4 shadow-sm">
        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
        </svg>
    </div>
    <h1 class="text-2xl font-bold text-gray-900 tracking-tight">500 - Server Error</h1>
    <p class="text-sm text-gray-600 mt-2 max-w-lg">
        <?= htmlspecialchars((string) ($errorMessage ?? 'An unexpected server error occurred. Please try again or contact the administrator.'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
    </p>
    <p class="text-xs text-gray-500 mt-3">
        Error Reference: <span class="font-mono text-gray-700 bg-gray-100 border border-gray-200 px-2 py-0.5 rounded font-semibold"><?= htmlspecialchars((string) ($errorRef ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
    </p>
    <div class="mt-6 flex items-center space-x-3">
        <a href="/" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-lg text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition">
            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
            </svg>
            Return to Dashboard
        </a>
    </div>
</div>
