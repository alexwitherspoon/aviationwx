<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SponsorApplicationApiTest extends TestCase
{
    private string $exchangeRoot;
    private string $cacheRoot;

    protected function setUp(): void
    {
        $this->exchangeRoot = sys_get_temp_dir() . '/aviationwx-sponsor-api-' . bin2hex(random_bytes(4));
        mkdir($this->exchangeRoot . '/in/sponsor-applications', 0750, true);
        // Isolated cache root handed to each request subprocess so rate-limit
        // counters land here instead of the repo-default cache/ fallback.
        $this->cacheRoot = sys_get_temp_dir() . '/aviationwx-sponsor-cache-' . bin2hex(random_bytes(4));
        mkdir($this->cacheRoot, 0750, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->exchangeRoot);
        $this->removeTree($this->cacheRoot);
    }

    public function testEndpoint_Returns404WhenContributionsDisabled(): void
    {
        $result = $this->runEndpoint([
            'REQUEST_METHOD' => 'POST',
            'body' => $this->validBody(),
        ], dirname(__DIR__, 2) . '/tests/Fixtures/airports.json.test');

        self::assertSame(404, $result['status']);
    }

    public function testEndpoint_GetReturns405(): void
    {
        $result = $this->runEndpoint([
            'REQUEST_METHOD' => 'GET',
        ], $this->contributionsConfigPath());

        self::assertSame(405, $result['status']);
        self::assertStringContainsString('Method not allowed', $result['body']);
    }

    public function testEndpoint_GetReturnsAllowHeaderWhenHttpAvailable(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('cURL not available');
        }

        $baseUrl = getenv('TEST_API_URL') ?: getenv('TEST_BASE_URL') ?: 'http://localhost:8080';
        $url = rtrim($baseUrl, '/') . '/api/sponsor-application';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false || $status === 0) {
            self::markTestSkipped('Sponsor application endpoint not reachable');
        }

        if ($status === 404) {
            self::markTestSkipped('Contributions disabled on target server');
        }

        self::assertSame(405, $status);
        self::assertIsString($raw);
        self::assertMatchesRegularExpression('/\r\nAllow:\s*POST\r\n/i', $raw);
    }

    public function testEndpoint_HoneypotRejectsZeroString(): void
    {
        $body = $this->validBody();
        $body['website'] = '0';
        $result = $this->runEndpoint([
            'REQUEST_METHOD' => 'POST',
            'body' => $body,
        ], $this->contributionsConfigPath());

        self::assertSame(400, $result['status']);
    }

    public function testEndpoint_HoneypotReturns400(): void
    {
        $body = $this->validBody();
        $body['website'] = 'https://spam.test';
        $result = $this->runEndpoint([
            'REQUEST_METHOD' => 'POST',
            'body' => $body,
        ], $this->contributionsConfigPath());

        self::assertSame(400, $result['status']);
    }

    public function testEndpoint_ValidationFailureReturns400(): void
    {
        $body = $this->validBody();
        unset($body['org_name']);
        $result = $this->runEndpoint([
            'REQUEST_METHOD' => 'POST',
            'body' => $body,
        ], $this->contributionsConfigPath());

        self::assertSame(400, $result['status']);
        self::assertStringContainsString('Validation failed', $result['body']);
    }

    public function testEndpoint_ValidPostReturns202AndWritesSpool(): void
    {
        $result = $this->runEndpoint([
            'REQUEST_METHOD' => 'POST',
            'body' => $this->validBody(),
            'remote_addr' => $this->uniqueTestIp(),
        ], $this->contributionsConfigPath());

        self::assertSame(202, $result['status']);
        self::assertStringContainsString('"ok":true', $result['body']);
        self::assertNotEmpty(glob($this->exchangeRoot . '/in/sponsor-applications/*.json'));
    }

    public function testEndpoint_FourthPostFromSameIpReturns429WithRetryAfter(): void
    {
        $ip = $this->uniqueTestIp();
        $config = $this->contributionsConfigPath();

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $body = $this->validBody();
            $body['contact_email'] = 'sponsor' . $attempt . '@example.com';
            $result = $this->runEndpoint([
                'REQUEST_METHOD' => 'POST',
                'body' => $body,
                'remote_addr' => $ip,
            ], $config);
            self::assertSame(202, $result['status'], 'attempt ' . ($attempt + 1));
        }

        $body = $this->validBody();
        $body['contact_email'] = 'sponsor4@example.com';
        $result = $this->runEndpoint([
            'REQUEST_METHOD' => 'POST',
            'body' => $body,
            'remote_addr' => $ip,
        ], $config);

        self::assertSame(429, $result['status']);
        self::assertStringContainsString('Too many requests', $result['body']);
        self::assertSame('3600', $result['headers']['retry-after'] ?? '');
    }

    public function testEndpoint_RateLimitCounterWritesToIsolatedCacheRoot(): void
    {
        // The subprocess's rate-limit counter is its only cache write, and the
        // handler writes it before any body validation, so a single well-formed
        // POST is enough to prove where it lands. Without the cache root passed
        // through, the counter falls back to the repo-default cache/ instead.
        $this->runEndpoint([
            'REQUEST_METHOD' => 'POST',
            'body' => $this->validBody(),
            'remote_addr' => $this->uniqueTestIp(),
        ], $this->contributionsConfigPath());

        $counters = glob($this->cacheRoot . '/rate_limits/*/*.json') ?: [];
        self::assertNotEmpty(
            $counters,
            'rate-limit counters must be written under the cache root handed to '
            . 'the subprocess, not the repo-default cache/ fallback'
        );
    }

    /**
     * @param array{REQUEST_METHOD?: string, body?: array<string, mixed>, remote_addr?: string} $options
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function runEndpoint(array $options, string $configPath): array
    {
        return $this->runEndpointViaStdin($options, $configPath, dirname(__DIR__, 2));
    }

    private function uniqueTestIp(): string
    {
        $octets = unpack('C4', random_bytes(4));

        return sprintf(
            '10.%d.%d.%d',
            $octets[1],
            $octets[2],
            max(1, $octets[3] % 254),
        );
    }

    /**
     * @param array{REQUEST_METHOD?: string, body?: array<string, mixed>, remote_addr?: string} $options
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function runEndpointViaStdin(array $options, string $configPath, string $root): array
    {
        $method = $options['REQUEST_METHOD'] ?? 'POST';
        $payload = isset($options['body']) ? json_encode($options['body'], JSON_THROW_ON_ERROR) : '';
        $tmp = sys_get_temp_dir() . '/aviationwx_sponsor_api_' . bin2hex(random_bytes(8)) . '.php';
        $script = <<<'PHP'
<?php
putenv('APP_ENV=testing');
putenv('CONFIG_PATH=' . getenv('SPONSOR_API_CONFIG_PATH'));
putenv('EXCHANGE_PATH=' . getenv('SPONSOR_API_EXCHANGE_PATH'));
$_ENV['APP_ENV'] = 'testing';
$_ENV['CONFIG_PATH'] = getenv('SPONSOR_API_CONFIG_PATH');
if (!defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', sys_get_temp_dir() . '/aviationwx_sponsor_api_logs');
}
@mkdir(AVIATIONWX_LOG_DIR, 0755, true);
@touch(AVIATIONWX_LOG_DIR . '/app.log');
// The child does not load tests/bootstrap.php, which is what maps
// TEST_CACHE_DIR onto CACHE_BASE_DIR in the parent. Without this the rate
// limiter falls back to the repo-default cache/ (cache-paths.php) and either
// fails open when that dir is not writable or leaks counters into the shared
// cache. Pin it to the per-test isolated root before the handler loads
// cache-paths.php.
$testCacheDir = getenv('TEST_CACHE_DIR');
if (is_string($testCacheDir) && $testCacheDir !== '' && !defined('CACHE_BASE_DIR')) {
    define('CACHE_BASE_DIR', rtrim($testCacheDir, '/'));
}
define('AVIATIONWX_SPONSOR_APPLICATION_TEST_MODE', true);
$GLOBALS['AVIATIONWX_SPONSOR_APPLICATION_CAPTURED_HEADERS'] = [];
$_SERVER['REQUEST_METHOD'] = getenv('SPONSOR_API_METHOD');
$remoteAddr = getenv('SPONSOR_API_REMOTE_ADDR');
if (is_string($remoteAddr) && $remoteAddr !== '') {
    $_SERVER['REMOTE_ADDR'] = $remoteAddr;
}
ob_start();
try {
    require getenv('SPONSOR_API_ROOT') . '/api/sponsor-application.php';
} catch (SponsorApplicationHandlerStopped) {
}
$out = ob_get_clean();
$captured = $GLOBALS['AVIATIONWX_SPONSOR_APPLICATION_CAPTURED_HEADERS'] ?? [];
echo json_encode([
    'status' => http_response_code(),
    'headers' => is_array($captured) ? $captured : [],
    'body' => $out,
], JSON_THROW_ON_ERROR);

PHP;
        file_put_contents($tmp, $script);

        $env = [
            'SPONSOR_API_ROOT' => $root,
            'SPONSOR_API_CONFIG_PATH' => $configPath,
            'SPONSOR_API_EXCHANGE_PATH' => $this->exchangeRoot,
            'SPONSOR_API_METHOD' => $method,
            'SPONSOR_APPLICATION_TEST_INPUT' => $payload,
            'SPONSOR_API_REMOTE_ADDR' => $options['remote_addr'] ?? $this->uniqueTestIp(),
            'TEST_CACHE_DIR' => $this->cacheRoot,
        ];
        $descriptor = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, $tmp], $descriptor, $pipes, null, $env);
        self::assertIsResource($proc);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($tmp);

        $decoded = json_decode(trim($output), true);
        self::assertIsArray($decoded, 'subprocess output: ' . $output);

        return [
            'status' => (int) ($decoded['status'] ?? 0),
            'body' => (string) ($decoded['body'] ?? ''),
            'headers' => is_array($decoded['headers'] ?? null) ? $decoded['headers'] : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validBody(): array
    {
        return [
            'airport_id' => 'kspb',
            'org_name' => 'Test FBO',
            'contact_name' => 'Jane Doe',
            'contact_email' => 'sponsor@example.com',
            'org_type' => 'on_airport_business',
        ];
    }

    private function contributionsConfigPath(): string
    {
        $fixture = dirname(__DIR__, 2) . '/tests/Fixtures/airports.json.test';
        $config = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
        $config['config']['contributions'] = ['enabled' => true];
        $path = $this->exchangeRoot . '/contrib-config.json';
        file_put_contents($path, json_encode($config, JSON_THROW_ON_ERROR));

        return $path;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
