<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Support;

use RuntimeException;

/**
 * Shared test harness for isolating PHP error_log output and APP_ENV state
 * across Admin Console HTTP 500 error-boundary tests.
 */
final class ErrorHandlingTestHelper
{
    /**
     * Executes a callback with PHP's error_log redirected to an isolated temp file,
     * restoring the previous error_log setting and deleting the temp file in finally.
     *
     * @template T
     * @param callable(): T $callback
     * @return array{result: T, log: string}
     */
    public static function withCapturedErrorLog(callable $callback): array
    {
        $prevErrorLog = (string) ini_get('error_log');
        $tempLog = tempnam(sys_get_temp_dir(), 'ovf_err_log_');
        if ($tempLog === false) {
            throw new RuntimeException('Failed to create temporary error_log file for test capture.');
        }

        ini_set('error_log', $tempLog);

        try {
            $result = $callback();
            $logContents = (string) file_get_contents($tempLog);

            return [
                'result' => $result,
                'log' => $logContents,
            ];
        } finally {
            ini_set('error_log', $prevErrorLog);
            @unlink($tempLog);
        }
    }

    /**
     * Executes a callback with controlled APP_ENV ($_ENV, $_SERVER, putenv) and
     * redirected PHP error_log, restoring all environment state cleanly in finally.
     *
     * @template T
     * @param ?string $appEnv Explicit APP_ENV value, or null to unset across all sources
     * @param callable(): T $callback
     * @return array{result: T, log: string}
     */
    public static function withAppEnvAndCapturedErrorLog(?string $appEnv, callable $callback): array
    {
        $hadEnv = array_key_exists('APP_ENV', $_ENV);
        $prevEnv = $_ENV['APP_ENV'] ?? null;
        $hadServer = array_key_exists('APP_ENV', $_SERVER);
        $prevServer = $_SERVER['APP_ENV'] ?? null;
        $prevGetenv = getenv('APP_ENV');

        if ($appEnv === null) {
            unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
            putenv('APP_ENV');
        } else {
            $_ENV['APP_ENV'] = $appEnv;
            $_SERVER['APP_ENV'] = $appEnv;
            putenv('APP_ENV=' . $appEnv);
        }

        try {
            return self::withCapturedErrorLog($callback);
        } finally {
            if ($hadEnv) {
                $_ENV['APP_ENV'] = $prevEnv;
            } else {
                unset($_ENV['APP_ENV']);
            }

            if ($hadServer) {
                $_SERVER['APP_ENV'] = $prevServer;
            } else {
                unset($_SERVER['APP_ENV']);
            }

            if ($prevGetenv !== false) {
                putenv('APP_ENV=' . $prevGetenv);
            } else {
                putenv('APP_ENV');
            }
        }
    }
}
