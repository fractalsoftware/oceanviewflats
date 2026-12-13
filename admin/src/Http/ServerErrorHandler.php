<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Http;

use OceanViewFlats\Admin\Auth\AdminRole;
use OceanViewFlats\Admin\Views\ViewRenderer;
use OceanViewFlats\Domain\Support\AppEnvironment;
use Throwable;

/**
 * Centralized HTTP 500 error boundary responder for the Admin Console kernel
 * and pre-kernel front-controller bootstrap failures.
 */
final class ServerErrorHandler
{
    public const SAFE_PRODUCTION_MESSAGE = 'An unexpected server error occurred. Please try again or contact the administrator.';

    private const NON_PRODUCTION_VALUES = ['development', 'local', 'testing', 'test'];

    public static function generateErrorRef(): string
    {
        return 'ERR-' . strtoupper(bin2hex(random_bytes(4)));
    }

    public static function isProduction(?Request $request = null): bool
    {
        if ($request !== null) {
            $requestAppEnv = $request->getServer('APP_ENV');
            if (is_string($requestAppEnv)) {
                $normalized = strtolower(trim($requestAppEnv));
                if ($normalized !== '') {
                    return !in_array($normalized, self::NON_PRODUCTION_VALUES, true);
                }
            }
        }

        return AppEnvironment::isProduction(null, allowPhpUnit: false);
    }

    public static function resolvePublicMessage(Throwable $e, bool $isProduction): string
    {
        if ($isProduction) {
            return self::SAFE_PRODUCTION_MESSAGE;
        }

        $message = trim($e->getMessage());
        return $message !== '' ? $message : self::SAFE_PRODUCTION_MESSAGE;
    }

    public static function logThrowable(string $errorRef, Throwable $e, string $context = 'Admin Kernel'): void
    {
        error_log(sprintf(
            '[%s 500] [%s] %s: %s in %s:%d' . "\n%s",
            $context,
            $errorRef,
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $e->getTraceAsString()
        ));
    }

    /**
     * Handles an uncaught Throwable inside the Admin Console application kernel,
     * selecting the appropriate HTTP 500 representation by request context.
     *
     * @param array<string, mixed> $session
     */
    public static function handleKernelException(
        Throwable $e,
        Request $request,
        array $session,
        ViewRenderer $viewRenderer
    ): Response {
        $renderAuthenticatedHtml = null;

        if (!empty($session['admin_user_id'])) {
            $renderAuthenticatedHtml = static function (string $message, string $errorRef) use ($request, $session, $viewRenderer): ?Response {
                try {
                    $html = $viewRenderer->render('errors/500.php', [
                        'currentUser' => [
                            'id' => (int) $session['admin_user_id'],
                            'name' => (string) ($session['admin_user_name'] ?? 'Admin'),
                            'email' => (string) ($session['admin_user_email'] ?? ($session['admin_email'] ?? 'admin@oceanviewflats.com')),
                            'role' => AdminRole::fromSession($session)->value,
                        ],
                        'csrfToken' => (string) ($session['csrf_token'] ?? ''),
                        'currentRoute' => Router::normalizePath($request->getUri()),
                        'title' => '500 Server Error - Ocean View Flats Admin',
                        'errorMessage' => $message,
                        'errorRef' => $errorRef,
                    ]);

                    return Response::html($html, 500, ['X-Error-Ref' => $errorRef]);
                } catch (Throwable $renderError) {
                    self::logThrowable($errorRef, $renderError, 'Admin Kernel 500 View Fallback');
                    return null;
                }
            };
        }

        return self::buildErrorResponse($e, $request, 'Admin Kernel', $renderAuthenticatedHtml);
    }

    /**
     * Handles a pre-kernel front-controller bootstrap failure (e.g., configuration or database connection error).
     */
    public static function handleBootstrapException(Throwable $e, ?Request $request = null): Response
    {
        return self::buildErrorResponse($e, $request, 'Admin Front-Controller');
    }

    /**
     * Shared HTTP 500 error boundary pipeline across kernel and front-controller bootstrap failures.
     *
     * @param (callable(string, string): ?Response)|null $renderAuthenticatedHtml
     */
    private static function buildErrorResponse(
        Throwable $e,
        ?Request $request,
        string $logContext,
        ?callable $renderAuthenticatedHtml = null
    ): Response {
        $errorRef = self::generateErrorRef();
        self::logThrowable($errorRef, $e, $logContext);

        $isProduction = self::isProduction($request);
        $message = self::resolvePublicMessage($e, $isProduction);

        // 1. HTMX partial request: preserve ADR 0005 no-swap contract with X-Error-Ref header
        if ($request !== null && $request->isHtmx()) {
            return self::createHtmxErrorResponse($message, $errorRef);
        }

        // 2. JSON-accepting request (Accept: application/json)
        if ($request !== null && self::acceptsJson($request)) {
            return self::createJsonErrorResponse($message, $errorRef);
        }

        // 3. Optional authenticated full-page browser navigation view
        if ($renderAuthenticatedHtml !== null) {
            $renderedResponse = $renderAuthenticatedHtml($message, $errorRef);
            if ($renderedResponse !== null) {
                return $renderedResponse;
            }
        }

        // 4. Unauthenticated browser request, bootstrap failure, or layout-rendering failure fallback
        return Response::html(
            self::renderStandaloneHtml($message, $errorRef),
            500,
            ['X-Error-Ref' => $errorRef]
        );
    }

    public static function acceptsJson(Request $request): bool
    {
        $accept = (string) $request->getHeader('Accept', '');
        return $accept !== '' && stripos($accept, 'application/json') !== false;
    }

    /**
     * Renders a self-contained, styled standalone HTML5 500 error document with zero external
     * assets, zero scripts, and strict CSP compliance (style-src 'self' 'unsafe-inline').
     */
    public static function renderStandaloneHtml(string $message, string $errorRef): string
    {
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeRef = htmlspecialchars($errorRef, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>500 Server Error - Ocean View Flats Admin</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background-color: #f9fafb;
            color: #111827;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .card {
            width: 100%;
            max-width: 28rem;
            background-color: #ffffff;
            border: 1px solid #fecdd3;
            border-radius: 0.75rem;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08), 0 1px 2px rgba(0, 0, 0, 0.04);
            padding: 2rem;
            text-align: center;
        }
        .icon-badge {
            width: 4rem;
            height: 4rem;
            margin: 0 auto 1rem;
            border-radius: 9999px;
            background-color: #ffe4e6;
            color: #e11d48;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .icon-badge svg { width: 2rem; height: 2rem; }
        h1 {
            margin: 0;
            font-size: 1.5rem;
            line-height: 2rem;
            font-weight: 700;
            letter-spacing: -0.025em;
            color: #111827;
        }
        .message {
            margin: 0.75rem 0 0;
            font-size: 0.875rem;
            line-height: 1.45;
            color: #4b5563;
            word-break: break-word;
        }
        .ref-row {
            margin: 1rem 0 0;
            font-size: 0.75rem;
            color: #6b7280;
        }
        .ref-code {
            display: inline-block;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-weight: 600;
            color: #374151;
            background-color: #f3f4f6;
            border: 1px solid #e5e7eb;
            border-radius: 0.25rem;
            padding: 0.125rem 0.5rem;
        }
        .actions { margin-top: 1.5rem; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.5rem 1rem;
            border-radius: 0.5rem;
            background-color: #4f46e5;
            color: #ffffff;
            text-decoration: none;
            font-size: 0.875rem;
            font-weight: 500;
            transition: background-color 150ms ease;
        }
        .btn:hover { background-color: #4338ca; }
        .btn svg { width: 1rem; height: 1rem; }
        .brand {
            margin-top: 1.5rem;
            padding-top: 1rem;
            border-top: 1px solid #f3f4f6;
            font-size: 0.75rem;
            color: #9ca3af;
        }
    </style>
</head>
<body>
    <main class="card" role="main">
        <div class="icon-badge" aria-hidden="true">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
            </svg>
        </div>
        <h1>500 - Server Error</h1>
        <p class="message">{$safeMessage}</p>
        <p class="ref-row">Error Reference: <span class="ref-code">{$safeRef}</span></p>
        <div class="actions">
            <a href="/" class="btn">
                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
                </svg>
                Return to Dashboard
            </a>
        </div>
        <div class="brand">Ocean View Flats &bull; Admin Console</div>
    </main>
</body>
</html>
HTML;
    }

    private static function createHtmxErrorResponse(string $message, string $errorRef): Response
    {
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeRef = htmlspecialchars($errorRef, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return Response::html(
            '<div class="p-4 text-xs text-rose-700" role="alert">' . $safeMessage . ' (Ref: ' . $safeRef . ')</div>',
            500,
            ['X-Error-Ref' => $errorRef]
        );
    }

    private static function createJsonErrorResponse(string $message, string $errorRef): Response
    {
        return Response::json(
            [
                'error' => $message,
                'reference' => $errorRef,
            ],
            500,
            ['X-Error-Ref' => $errorRef]
        );
    }
}
