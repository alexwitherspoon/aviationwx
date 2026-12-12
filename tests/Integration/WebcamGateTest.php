<?php
/**
 * Integration Tests for the internal webcam endpoint access gate
 *
 * Monitor mode is tested against the shared test container (the test fixture
 * ships no webcam_internal_gate key, so the compiled-in monitor default
 * runs). Enforce mode, the block_missing flip, and the missing-bucket
 * ceiling are tested against a self-spawned php -S server with a generated
 * config fixture, per the proc_open pattern in
 * FetchRunwaysMergeIntegrationTest.
 *
 * @package AviationWX\Tests\Integration
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/webcam-format-generation.php';

class WebcamGateTest extends TestCase
{
    private const AIRPORT = 'kspb';
    private const CAM = 0;
    private const CANONICAL_API = 'https://api.aviationwx.org/v1';

    private string $baseUrl;
    private array $serverProcs = [];
    private array $serverPipes = [];
    private array $tempFiles = [];
    private ?string $cacheJpg = null;
    private ?string $cacheJpgBackup = null;
    private bool $cacheJpgWritten = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseUrl = getenv('TEST_API_URL') ?: 'http://localhost:8080';
        $this->cacheJpg = getCacheSymlinkPath(self::AIRPORT, self::CAM, 'jpg');
        $placeholder = __DIR__ . '/../../public/images/placeholder.jpg';
        if ($this->cacheJpg !== null && file_exists($placeholder)) {
            // Back up any real cache entry so a populated dev-machine cache
            // survives the run; tearDown restores it.
            if (file_exists($this->cacheJpg)) {
                $this->cacheJpgBackup = tempnam(sys_get_temp_dir(), 'webcamgate');
                @copy($this->cacheJpg, $this->cacheJpgBackup);
            }
            @mkdir(dirname($this->cacheJpg), 0755, true);
            @copy($placeholder, $this->cacheJpg);
            @touch($this->cacheJpg);
            $this->cacheJpgWritten = true;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->serverProcs as $i => $proc) {
            if (is_resource($proc)) {
                proc_terminate($proc);
                proc_close($proc);
            }
            foreach ($this->serverPipes[$i] ?? [] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
        }
        $this->serverProcs = [];
        $this->serverPipes = [];
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
        if ($this->cacheJpgWritten && $this->cacheJpg !== null) {
            if ($this->cacheJpgBackup !== null) {
                @copy($this->cacheJpgBackup, $this->cacheJpg);
                @unlink($this->cacheJpgBackup);
                $this->cacheJpgBackup = null;
            } else {
                @unlink($this->cacheJpg);
            }
        }
        parent::tearDown();
    }

    // =========================================================================
    // Monitor mode (shared test container, compiled-in default)
    // =========================================================================

    public function testMonitor_CrossSiteImage_AllowsWithDeprecationHeaders(): void
    {
        $resp = $this->httpGet('/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&fmt=jpg', [
            'Sec-Fetch-Site: cross-site',
        ]);
        $this->assertServerAvailable($resp);
        $this->assertSame(200, $resp['http_code']);
        $this->assertStringContainsString('299', $resp['headers']['warning'] ?? '');
        $this->assertSame('true', $resp['headers']['deprecation'] ?? null);
    }

    public function testMonitor_CrossSiteMtimeJson_AllowsWithDeprecationHeaders(): void
    {
        $resp = $this->httpGet('/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&mtime=1', [
            'Sec-Fetch-Site: cross-site',
        ]);
        $this->assertServerAvailable($resp);
        $this->assertSame(200, $resp['http_code']);
        $this->assertSame('application/json', $this->contentType($resp));
        $this->assertStringContainsString('299', $resp['headers']['warning'] ?? '');
    }

    public function testMonitor_FirstPartyBuckets_AllowWithoutWarning(): void
    {
        foreach (['same-origin', 'same-site', 'none'] as $fetchSite) {
            $resp = $this->httpGet('/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&fmt=jpg', [
                'Sec-Fetch-Site: ' . $fetchSite,
            ]);
            $this->assertServerAvailable($resp);
            $this->assertSame(200, $resp['http_code'], "bucket {$fetchSite}");
            $this->assertArrayNotHasKey('warning', $resp['headers'], "bucket {$fetchSite}");
            $this->assertArrayNotHasKey('deprecation', $resp['headers'], "bucket {$fetchSite}");
        }
    }

    public function testMonitor_MissingHeader_AllowsWithoutWarning(): void
    {
        $resp = $this->httpGet('/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&fmt=jpg');
        $this->assertServerAvailable($resp);
        $this->assertSame(200, $resp['http_code']);
        $this->assertArrayNotHasKey('warning', $resp['headers']);
    }

    public function testMonitor_HistoryEndpoint_CrossSiteAllowsWithDeprecationHeaders(): void
    {
        $resp = $this->httpGet('/api/webcam-history.php?id=' . self::AIRPORT . '&cam=' . self::CAM, [
            'Sec-Fetch-Site: cross-site',
        ]);
        $this->assertServerAvailable($resp);
        $this->assertSame(200, $resp['http_code']);
        $this->assertSame('application/json', $this->contentType($resp));
        $this->assertStringContainsString('299', $resp['headers']['warning'] ?? '');
        $this->assertSame('true', $resp['headers']['deprecation'] ?? null);
    }

    public function testMonitor_HistoryEndpoint_SameOriginAllowsWithoutWarning(): void
    {
        $resp = $this->httpGet('/api/webcam-history.php?id=' . self::AIRPORT . '&cam=' . self::CAM, [
            'Sec-Fetch-Site: same-origin',
        ]);
        $this->assertServerAvailable($resp);
        $this->assertSame(200, $resp['http_code']);
        $this->assertArrayNotHasKey('warning', $resp['headers']);
    }

    // =========================================================================
    // Enforce mode (self-spawned server, generated config fixture)
    // =========================================================================

    public function testEnforce_CrossSiteImage_DeniesWithPublicApiPointer(): void
    {
        $base = $this->gateServerBaseUrl(['mode' => 'enforce']);
        $resp = $this->httpGet('/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&fmt=jpg', [
            'Sec-Fetch-Site: cross-site',
        ], $base);
        $this->assertServerAvailable($resp);
        $this->assertSame(403, $resp['http_code']);
        $this->assertSame('application/json', $this->contentType($resp));
        $this->assertSame('no-store', $resp['headers']['cache-control'] ?? null);

        $body = json_decode((string)$resp['body'], true);
        $this->assertIsArray($body);
        $this->assertSame('cross_site_access_denied', $body['error'] ?? null);
        $this->assertSame(
            self::CANONICAL_API . '/airports/' . self::AIRPORT . '/webcams/' . self::CAM . '/image',
            $body['use_instead'] ?? null
        );
        $this->assertArrayHasKey('docs', $body);
    }

    public function testEnforce_CrossSiteMtimeJson_DeniesWithJsonBody(): void
    {
        $base = $this->gateServerBaseUrl(['mode' => 'enforce']);
        $resp = $this->httpGet('/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&mtime=1', [
            'Sec-Fetch-Site: cross-site',
        ], $base);
        $this->assertServerAvailable($resp);
        $this->assertSame(403, $resp['http_code']);
        $body = json_decode((string)$resp['body'], true);
        $this->assertSame('cross_site_access_denied', $body['error'] ?? null, 'mtime=1 403 is JSON, not a placeholder image');
    }

    public function testEnforce_CrossSiteHistoryManifest_DeniesWithHistoryPointer(): void
    {
        $base = $this->gateServerBaseUrl(['mode' => 'enforce']);
        $resp = $this->httpGet('/api/webcam-history.php?id=' . self::AIRPORT . '&cam=' . self::CAM, [
            'Sec-Fetch-Site: cross-site',
        ], $base);
        $this->assertServerAvailable($resp);
        $this->assertSame(403, $resp['http_code']);
        $body = json_decode((string)$resp['body'], true);
        $this->assertSame('cross_site_access_denied', $body['error'] ?? null);
        $this->assertSame(
            self::CANONICAL_API . '/airports/' . self::AIRPORT . '/webcams/' . self::CAM . '/history',
            $body['use_instead'] ?? null
        );
    }

    public function testEnforce_FirstPartyAndMissingBuckets_Allow(): void
    {
        $base = $this->gateServerBaseUrl(['mode' => 'enforce']);
        $paths = [
            'image' => '/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&fmt=jpg',
            'history' => '/api/webcam-history.php?id=' . self::AIRPORT . '&cam=' . self::CAM,
        ];
        $buckets = [
            'same-origin' => ['Sec-Fetch-Site: same-origin'],
            'none' => ['Sec-Fetch-Site: none'],
            'missing' => [],
        ];
        foreach ($buckets as $label => $headers) {
            foreach ($paths as $which => $path) {
                $resp = $this->httpGet($path, $headers, $base);
                $this->assertServerAvailable($resp);
                $this->assertNotSame(403, $resp['http_code'], "{$label} {$which} must not be denied");
                $this->assertNotSame(429, $resp['http_code'], "{$label} {$which} must not hit the missing ceiling");
                $this->assertSame(200, $resp['http_code'], "{$label} {$which}");
            }
        }
    }

    public function testEnforceBlockMissing_MissingBucket_Denies(): void
    {
        $base = $this->gateServerBaseUrl(['mode' => 'enforce', 'block_missing' => true]);
        $resp = $this->httpGet('/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&fmt=jpg', [], $base);
        $this->assertServerAvailable($resp);
        $this->assertSame(403, $resp['http_code']);
        $body = json_decode((string)$resp['body'], true);
        $this->assertSame('unverifiable_request_denied', $body['error'] ?? null);
        $this->assertArrayHasKey('use_instead', $body);
    }

    public function testEnforce_MissingBucket_HitsReducedCeiling(): void
    {
        $base = $this->gateServerBaseUrl(['mode' => 'enforce', 'missing_requests_per_minute' => 2]);
        $path = '/webcam.php?id=' . self::AIRPORT . '&cam=' . self::CAM . '&fmt=jpg';

        // Two requests fit under the ceiling of two per minute
        for ($i = 1; $i <= 2; $i++) {
            $resp = $this->httpGet($path, [], $base);
            $this->assertServerAvailable($resp);
            $this->assertSame(200, $resp['http_code'], "request {$i} under the ceiling");
        }

        // The third request in the same window is over it
        $resp = $this->httpGet($path, [], $base);
        $this->assertServerAvailable($resp);
        $this->assertSame(429, $resp['http_code']);
        $this->assertSame('application/json', $this->contentType($resp));
        $body = json_decode((string)$resp['body'], true);
        $this->assertSame('rate_limited', $body['error'] ?? null);
        $this->assertSame(60, $body['retry_after'] ?? null);
        $this->assertArrayHasKey('use_instead', $body);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function assertServerAvailable(array $resp): void
    {
        if ($resp['http_code'] === 0) {
            $this->markTestSkipped('Server not available at ' . $this->baseUrl);
        }
    }

    private function contentType(array $resp): string
    {
        $ct = (string)($resp['headers']['content-type'] ?? '');
        return explode(';', $ct)[0];
    }

    /**
     * HTTP GET with arbitrary headers.
     *
     * @return array{http_code: int, body: string, headers: array<string,string>, error: string}
     */
    private function httpGet(string $path, array $headers = [], ?string $baseUrl = null): array
    {
        $url = rtrim($baseUrl ?? $this->baseUrl, '/') . '/' . ltrim($path, '/');
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, getenv('CI') ? 15 : 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, getenv('CI') ? 10 : 5);

        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $header) use (&$responseHeaders) {
            $len = strlen($header);
            $header = trim($header);
            if ($header === '') {
                return $len;
            }
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $len;
        });

        $body = (string)curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return ['http_code' => $httpCode, 'body' => $body, 'headers' => $responseHeaders, 'error' => $err];
    }

    /**
     * Write the test fixture with a webcam_internal_gate block injected and
     * return the temp file path.
     *
     * @param array<string, mixed> $gateConfig
     */
    private function writeGateFixture(array $gateConfig): string
    {
        $base = json_decode((string)file_get_contents(__DIR__ . '/../Fixtures/airports.json.test'), true);
        $this->assertIsArray($base);
        $base['config']['webcam_internal_gate'] = $gateConfig;
        $path = sys_get_temp_dir() . '/aviationwx_gate_' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($path, json_encode($base, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        $this->tempFiles[] = $path;
        return $path;
    }

    /**
     * Spawn a php -S server running the two internal endpoints against a
     * generated gate config fixture and wait until it accepts connections.
     *
     * @param array<string, mixed> $gateConfig
     * @return string Base URL (http://127.0.0.1:port)
     */
    private function gateServerBaseUrl(array $gateConfig): string
    {
        $fixture = $this->writeGateFixture($gateConfig);
        $root = dirname(__DIR__, 2);
        $router = $root . '/tests/Integration/webcam-gate-server.php';

        // Pick a free port
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($sock, "could not bind a free port: {$errstr}");
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int)substr((string)$name, strrpos((string)$name, ':') + 1);

        $env = getenv();
        $env['CONFIG_PATH'] = $fixture;
        $cmd = escapeshellarg(PHP_BINARY)
            . ' -d error_reporting=E_ERROR -d display_errors=0'
            . ' -S 127.0.0.1:' . $port
            . ' ' . escapeshellarg($router)
            . ' 2>/dev/null';
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes, $root, $env);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $this->serverProcs[] = $proc;
        $this->serverPipes[] = [$pipes[1], $pipes[2]];

        // Wait for the server to accept connections (max ~5s)
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $test = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($test !== false) {
                fclose($test);
                return "http://127.0.0.1:{$port}";
            }
            usleep(50000);
        }
        $this->fail("gate server did not start on port {$port}");
    }
}
