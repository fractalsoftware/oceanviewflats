<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use OceanViewFlats\Tests\Support\BuiltInHttpServer;
use PHPUnit\Framework\TestCase;

final class RateLimitEndpointTest extends TestCase
{
    private ?BuiltInHttpServer $server = null;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->trackTempFile('ovf_quote_rate_limits.json');
        $this->trackTempFile('ovf_api_abuse_strikes.json');
        @unlink(sys_get_temp_dir() . '/ovf_quote_rate_limits.json');
        @unlink(sys_get_temp_dir() . '/ovf_api_abuse_strikes.json');

        $rootDir = dirname(__DIR__, 3);
        $apiDir = var_export($rootDir . '/public/api', true);

        $routerCode = <<<PHP
<?php
declare(strict_types=1);

\$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (\$path === '/api/quote.php') {
    \$pdo = new PDO('sqlite::memory:');
    \$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    \$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    \$pdo->exec('CREATE TABLE property_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, property_id TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL, season_name TEXT NOT NULL, price_per_night REAL NOT NULL, min_stay INTEGER NOT NULL DEFAULT 2, cleaning_fee REAL NOT NULL DEFAULT 0.0, created_by INTEGER DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    \$GLOBALS['TEST_PDO'] = \$pdo;
    require {$apiDir} . '/quote.php';
    return true;
}

if (\$path === '/__probe/rate-limit') {
    require_once {$apiDir} . '/utils.php';

    \$file = is_string(\$_GET['file'] ?? null) ? basename(\$_GET['file']) : 'ovf_probe_rate_limits.json';
    \$max = isset(\$_GET['max']) && is_numeric(\$_GET['max']) ? (int) \$_GET['max'] : 5;
    \$window = isset(\$_GET['window']) && is_numeric(\$_GET['window']) ? (int) \$_GET['window'] : 600;
    \$cap = isset(\$_GET['cap']) && is_numeric(\$_GET['cap']) ? (int) \$_GET['cap'] : OVF_RATE_LIMIT_MAX_ENTRIES;
    \$err = is_string(\$_GET['err'] ?? null) ? \$_GET['err'] : 'Rate limit exceeded.';

    if (isset(\$_GET['ip']) && is_string(\$_GET['ip']) && \$_GET['ip'] !== '') {
        \$_SERVER['REMOTE_ADDR'] = \$_GET['ip'];
    }
    if (isset(\$_GET['now']) && is_numeric(\$_GET['now'])) {
        \$GLOBALS['TEST_NOW'] = (int) \$_GET['now'];
    }

    enforce_rate_limit(\$file, \$max, \$window, \$err, \$cap);
    send_json_response(true, 'ok');
}

http_response_code(404);
echo 'Not found';
return true;
PHP;

        $this->server = BuiltInHttpServer::start($routerCode, $rootDir);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        foreach ($this->tempFiles as $filename) {
            $path = sys_get_temp_dir() . '/' . $filename;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];

        parent::tearDown();
    }

    public function testQuoteEndpointReturns429WithRetryAfterHeaderAndJsonErrorWhenLimitExceeded(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $now = time();
        $ipHash = hash('sha256', '127.0.0.1');
        $quoteLimitPath = sys_get_temp_dir() . '/ovf_quote_rate_limits.json';

        // Seed 59 active hits (oldest 120s ago within the 600s quote window)
        $seededTimestamps = [$now - 120];
        for ($i = 0; $i < 58; $i++) {
            $seededTimestamps[] = $now - 10;
        }
        file_put_contents($quoteLimitPath, json_encode([$ipHash => $seededTimestamps]));

        $quoteUrl = '/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04';

        // 60th request reaches the exact quota and succeeds
        $allowed = $server->get($quoteUrl);
        $this->assertSame(200, $allowed['status'], $allowed['body']);
        $allowedJson = json_decode($allowed['body'], true);
        $this->assertIsArray($allowedJson);
        $this->assertTrue($allowedJson['success']);
        $this->assertArrayNotHasKey('retry-after', $allowed['headers']);

        // 61st request must be rejected with HTTP 429, Retry-After header, and JSON error payload
        $throttled = $server->get($quoteUrl);
        $this->assertSame(429, $throttled['status'], $throttled['body']);
        $this->assertArrayHasKey('retry-after', $throttled['headers'], 'HTTP 429 response must include Retry-After header.');
        $this->assertMatchesRegularExpression('/^\d+$/', $throttled['headers']['retry-after']);

        $retryAfter = (int) $throttled['headers']['retry-after'];
        $this->assertGreaterThanOrEqual(475, $retryAfter);
        $this->assertLessThanOrEqual(485, $retryAfter);

        $this->assertStringContainsString('application/json', $throttled['headers']['content-type'] ?? '');
        $throttledJson = json_decode($throttled['body'], true);
        $this->assertIsArray($throttledJson);
        $this->assertFalse($throttledJson['success']);
        $this->assertSame('Too many requests. Please wait a few minutes and try again.', $throttledJson['error']);
    }

    public function testRetryAfterComputesExactRemainingSecondsWithMinimumOneAndExpiresWindow(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $probeFile = 'ovf_test_retry_after_' . bin2hex(random_bytes(4)) . '.json';
        $this->trackTempFile($probeFile);
        $probePath = sys_get_temp_dir() . '/' . $probeFile;

        $baseNow = 1_800_000_000;
        $ip = '198.51.100.10';
        $ipHash = hash('sha256', $ip);

        // 3 active timestamps in a 600s window; oldest is 585s old -> Retry-After must be exactly 15s
        file_put_contents($probePath, json_encode([
            $ipHash => [$baseNow - 585, $baseNow - 100, $baseNow - 50],
        ]));

        $res15 = $server->get('/__probe/rate-limit?' . http_build_query([
            'file' => $probeFile,
            'max' => 3,
            'window' => 600,
            'ip' => $ip,
            'now' => $baseNow,
            'err' => 'Demasiadas solicitudes.',
        ]));
        $this->assertSame(429, $res15['status']);
        $this->assertSame('15', $res15['headers']['retry-after'] ?? null);
        $json15 = json_decode($res15['body'], true);
        $this->assertIsArray($json15);
        $this->assertFalse($json15['success']);
        $this->assertSame('Demasiadas solicitudes.', $json15['error']);

        // At baseNow + 14, oldest timestamp is 599s old -> Retry-After must be clamped to 1s
        $res1 = $server->get('/__probe/rate-limit?' . http_build_query([
            'file' => $probeFile,
            'max' => 3,
            'window' => 600,
            'ip' => $ip,
            'now' => $baseNow + 14,
        ]));
        $this->assertSame(429, $res1['status']);
        $this->assertSame('1', $res1['headers']['retry-after'] ?? null);

        // At baseNow + 15, oldest timestamp is 600s old (expired) -> request succeeds and old entry is pruned
        $resOk = $server->get('/__probe/rate-limit?' . http_build_query([
            'file' => $probeFile,
            'max' => 3,
            'window' => 600,
            'ip' => $ip,
            'now' => $baseNow + 15,
        ]));
        $this->assertSame(200, $resOk['status']);
        $this->assertArrayNotHasKey('retry-after', $resOk['headers']);

        $persisted = json_decode((string) file_get_contents($probePath), true);
        $this->assertIsArray($persisted);
        $this->assertSame(
            [$baseNow - 100, $baseNow - 50, $baseNow + 15],
            $persisted[$ipHash] ?? null
        );
    }

    public function testConcurrentBurstCannotExceedMaxSubmissionsOrCorruptJsonFile(): void
    {
        $burstFile = 'ovf_test_burst_' . bin2hex(random_bytes(4)) . '.json';
        $this->trackTempFile($burstFile);
        $burstPath = sys_get_temp_dir() . '/' . $burstFile;

        $utilsPath = dirname(__DIR__, 3) . '/public/api/utils.php';
        $maxSubmissions = 5;
        $totalWorkers = 20;
        $startAt = microtime(true) + 0.15;

        $workerScript = sprintf(
            'require_once %s; '
            . '$_SERVER["REMOTE_ADDR"] = "203.0.113.42"; '
            . 'register_shutdown_function(static function (): void { '
            . '    echo "\n__STATUS__:" . (http_response_code() ?: 200); '
            . '}); '
            . 'while (microtime(true) < %F) { usleep(1000); } '
            . 'enforce_rate_limit(%s, %d, 600, "Too many concurrent requests."); '
            . 'send_json_response(true, "allowed");',
            var_export($utilsPath, true),
            $startAt,
            var_export($burstFile, true),
            $maxSubmissions
        );

        $results = $this->runParallelPhpWorkers($workerScript, $totalWorkers);

        $allowedCount = 0;
        $throttledCount = 0;
        foreach ($results as $result) {
            $this->assertSame(0, $result['exitCode'], 'Worker failed with stderr: ' . $result['stderr']);
            $this->assertSame('', trim($result['stderr']), 'Expected zero PHP warnings/fatals during concurrent burst.');

            if (preg_match('/^(.*)\n__STATUS__:(\d+)$/s', trim($result['stdout']), $matches) !== 1) {
                $this->fail('Unexpected worker stdout format: ' . $result['stdout']);
            }

            $json = json_decode($matches[1], true);
            $status = (int) $matches[2];
            $this->assertIsArray($json);

            if ($status === 200) {
                $this->assertTrue($json['success']);
                $allowedCount++;
            } elseif ($status === 429) {
                $this->assertFalse($json['success']);
                $this->assertSame('Too many concurrent requests.', $json['error']);
                $throttledCount++;
            } else {
                $this->fail("Unexpected status code {$status}: {$result['stdout']}");
            }
        }

        $this->assertSame($maxSubmissions, $allowedCount, 'Concurrent burst must not exceed configured max submissions.');
        $this->assertSame($totalWorkers - $maxSubmissions, $throttledCount);

        $raw = (string) file_get_contents($burstPath);
        $decoded = json_decode($raw, true);
        $this->assertSame(JSON_ERROR_NONE, json_last_error(), 'Rate limit file must remain valid JSON after concurrent burst.');
        $this->assertIsArray($decoded);

        $ipHash = hash('sha256', '203.0.113.42');
        $this->assertArrayHasKey($ipHash, $decoded);
        $this->assertIsArray($decoded[$ipHash]);
        $this->assertCount($maxSubmissions, $decoded[$ipHash]);
    }

    public function testConcurrentBurstAgainstRealQuoteEndpointHonorsExactRemainingQuota(): void
    {
        $now = time();
        $ipHash = hash('sha256', '127.0.0.1');
        $quoteLimitPath = sys_get_temp_dir() . '/ovf_quote_rate_limits.json';

        // Pre-seed 55 hits out of quote.php's 60-request quota -> exactly 5 requests may succeed
        $seeded = array_fill(0, 55, $now - 5);
        file_put_contents($quoteLimitPath, json_encode([$ipHash => $seeded]));

        $quoteScriptPath = dirname(__DIR__, 3) . '/public/api/quote.php';
        $totalWorkers = 16;
        $startAt = microtime(true) + 0.15;

        $workerScript = sprintf(
            '$pdo = new PDO("sqlite::memory:"); '
            . '$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); '
            . '$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); '
            . '$pdo->exec("CREATE TABLE property_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, property_id TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL, season_name TEXT NOT NULL, price_per_night REAL NOT NULL, min_stay INTEGER NOT NULL DEFAULT 2, cleaning_fee REAL NOT NULL DEFAULT 0.0, created_by INTEGER DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)"); '
            . '$GLOBALS["TEST_PDO"] = $pdo; '
            . '$_SERVER["REQUEST_METHOD"] = "GET"; '
            . '$_SERVER["REMOTE_ADDR"] = "127.0.0.1"; '
            . '$_GET = ["property_id" => "1606", "check_in" => "2026-06-01", "check_out" => "2026-06-04"]; '
            . 'register_shutdown_function(static function (): void { '
            . '    echo "\n__STATUS__:" . (http_response_code() ?: 200); '
            . '}); '
            . 'while (microtime(true) < %F) { usleep(1000); } '
            . 'require %s;',
            $startAt,
            var_export($quoteScriptPath, true)
        );

        $results = $this->runParallelPhpWorkers($workerScript, $totalWorkers);

        $allowedCount = 0;
        $throttledCount = 0;
        foreach ($results as $result) {
            $this->assertSame(0, $result['exitCode'], $result['stderr']);
            $this->assertSame('', trim($result['stderr']));
            if (preg_match('/^(.*)\n__STATUS__:(\d+)$/s', trim($result['stdout']), $matches) !== 1) {
                $this->fail('Unexpected worker stdout format: ' . $result['stdout']);
            }

            $status = (int) $matches[2];
            $json = json_decode($matches[1], true);
            $this->assertIsArray($json);

            if ($status === 200) {
                $this->assertTrue($json['success']);
                $allowedCount++;
            } elseif ($status === 429) {
                $this->assertFalse($json['success']);
                $throttledCount++;
            } else {
                $this->fail("Unexpected status code {$status}: {$result['stdout']}");
            }
        }

        $this->assertSame(5, $allowedCount);
        $this->assertSame(11, $throttledCount);

        $decoded = json_decode((string) file_get_contents($quoteLimitPath), true);
        $this->assertSame(JSON_ERROR_NONE, json_last_error());
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded[$ipHash] ?? null);
        $this->assertCount(60, $decoded[$ipHash]);
    }

    public function testRateLimitFilePrunesExpiredEntriesAndEnforcesDefaultCapOnQuoteEndpoint(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $now = time();
        $quoteLimitPath = sys_get_temp_dir() . '/ovf_quote_rate_limits.json';

        /** @var array<string, list<int>> $seeded */
        $seeded = [];

        // 150 expired entries (older than 600s window)
        for ($i = 0; $i < 150; $i++) {
            $seeded[hash('sha256', "192.0.2.{$i}")] = [$now - 900];
        }

        // 1050 active entries with strictly increasing timestamps so eviction order is deterministic
        $oldestActiveHashes = [];
        $newestActiveHashes = [];
        for ($i = 0; $i < 1050; $i++) {
            $hash = hash('sha256', "198.18.0.{$i}");
            // Spread timestamps between ($now - 590) and ($now - 10)
            $ts = ($now - 590) + (int) floor(($i / 1050) * 580);
            $seeded[$hash] = [$ts];
            if ($i < 40) {
                $oldestActiveHashes[] = $hash;
            }
            if ($i >= 1010) {
                $newestActiveHashes[] = $hash;
            }
        }

        file_put_contents($quoteLimitPath, json_encode($seeded));

        $res = $server->get('/api/quote.php?property_id=1606&check_in=2026-06-01&check_out=2026-06-04');
        $this->assertSame(200, $res['status'], $res['body']);

        $persisted = json_decode((string) file_get_contents($quoteLimitPath), true);
        $this->assertSame(JSON_ERROR_NONE, json_last_error());
        $this->assertIsArray($persisted);
        $this->assertCount(1000, $persisted, 'Default max entry cap must bound /tmp rate-limit file to 1000 IP hashes.');

        // All expired hashes must be pruned
        for ($i = 0; $i < 150; $i++) {
            $this->assertArrayNotHasKey(hash('sha256', "192.0.2.{$i}"), $persisted);
        }

        // Oldest active entries must be evicted to make room for newer ones + active caller
        foreach ($oldestActiveHashes as $oldHash) {
            $this->assertArrayNotHasKey($oldHash, $persisted);
        }

        // Newest active entries and the active caller (127.0.0.1) must be preserved
        foreach ($newestActiveHashes as $newHash) {
            $this->assertArrayHasKey($newHash, $persisted);
        }
        $this->assertArrayHasKey(hash('sha256', '127.0.0.1'), $persisted);
    }

    public function testRotatingIpsRespectCustomEntryCapAndDoNotSelfEvictRateLimitedCaller(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        $probeFile = 'ovf_test_cap_' . bin2hex(random_bytes(4)) . '.json';
        $this->trackTempFile($probeFile);
        $probePath = sys_get_temp_dir() . '/' . $probeFile;

        $baseNow = 1_800_000_000;

        // Fire 12 distinct rotating IPs against a cap of 5
        for ($i = 1; $i <= 12; $i++) {
            $res = $server->get('/__probe/rate-limit?' . http_build_query([
                'file' => $probeFile,
                'max' => 3,
                'window' => 600,
                'cap' => 5,
                'ip' => "198.51.100.{$i}",
                'now' => $baseNow + $i,
            ]));
            $this->assertSame(200, $res['status']);
        }

        $persisted = json_decode((string) file_get_contents($probePath), true);
        $this->assertIsArray($persisted);
        $this->assertCount(5, $persisted);

        for ($i = 1; $i <= 7; $i++) {
            $this->assertArrayNotHasKey(hash('sha256', "198.51.100.{$i}"), $persisted);
        }
        for ($i = 8; $i <= 12; $i++) {
            $this->assertArrayHasKey(hash('sha256', "198.51.100.{$i}"), $persisted);
        }

        // Verify a rate-limited caller is NOT evicted even when its timestamps are older than other entries at cap
        $attackerIp = '203.0.113.99';
        $attackerHash = hash('sha256', $attackerIp);
        $seededAtCap = [
            $attackerHash => [$baseNow - 200, $baseNow - 190, $baseNow - 180],
        ];
        for ($i = 1; $i <= 5; $i++) {
            $seededAtCap[hash('sha256', "198.51.100.{$i}")] = [$baseNow - 50 + $i];
        }
        file_put_contents($probePath, json_encode($seededAtCap));

        $res429 = $server->get('/__probe/rate-limit?' . http_build_query([
            'file' => $probeFile,
            'max' => 3,
            'window' => 600,
            'cap' => 5,
            'ip' => $attackerIp,
            'now' => $baseNow,
        ]));
        $this->assertSame(429, $res429['status']);
        $this->assertSame('400', $res429['headers']['retry-after'] ?? null);

        $afterEviction = json_decode((string) file_get_contents($probePath), true);
        $this->assertIsArray($afterEviction);
        $this->assertCount(5, $afterEviction);
        $this->assertArrayHasKey($attackerHash, $afterEviction, 'Rate-limited caller must not be self-evicted.');
        $this->assertArrayNotHasKey(hash('sha256', '198.51.100.1'), $afterEviction, 'Oldest non-caller entry should be evicted.');
    }

    private function trackTempFile(string $filename): void
    {
        if (!in_array($filename, $this->tempFiles, true)) {
            $this->tempFiles[] = $filename;
        }
    }

    /**
     * Spawns N PHP CLI subprocesses simultaneously and collects their exit codes and output.
     *
     * @return list<array{exitCode: int, stdout: string, stderr: string}>
     */
    private function runParallelPhpWorkers(string $phpCode, int $count): array
    {
        /** @var list<array{process: resource, pipes: array<int, resource>}> $workers */
        $workers = [];

        for ($i = 0; $i < $count; $i++) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-r', $phpCode],
                [
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );

            if (!is_resource($process)) {
                $this->fail("Failed to spawn parallel PHP worker #{$i}.");
            }

            $workers[] = ['process' => $process, 'pipes' => $pipes];
        }

        $results = [];
        foreach ($workers as $worker) {
            $stdout = stream_get_contents($worker['pipes'][1]);
            fclose($worker['pipes'][1]);
            $stderr = stream_get_contents($worker['pipes'][2]);
            fclose($worker['pipes'][2]);
            $exitCode = proc_close($worker['process']);

            $results[] = [
                'exitCode' => $exitCode,
                'stdout' => is_string($stdout) ? $stdout : '',
                'stderr' => is_string($stderr) ? $stderr : '',
            ];
        }

        return $results;
    }
}
