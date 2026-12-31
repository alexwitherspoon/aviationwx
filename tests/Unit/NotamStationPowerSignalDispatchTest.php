<?php

/**
 * Wiring test for issue #573: the NOTAM and station-power pool workers that
 * are mid-fetch when a cancel signal lands exit 143 promptly, instead of
 * riding out the response or the grace-period SIGKILL.
 *
 * The exec helper's own contract (body, http code, error) is pinned in
 * CurlExecSignalDispatchTest, and the webcam acquisition wiring is pinned in
 * WebcamAcquisitionSignalDispatchTest. This test pins the three transfer
 * sites this change routes through the helper: notamPerformNmsHttpGet()
 * behind scripts/fetch-notam.php, getNotamBearerToken() behind the same
 * worker, and VrmStationPowerProvider::performVrmHttpGet() behind
 * scripts/fetch-station-power.php.
 *
 * The VRM method is private and its API base is a hardcoded const, so the
 * child reaches it through reflection. The NOTAM functions are public; the
 * NMS GET takes the URL directly, and the bearer-token fetch reads its
 * endpoint from config. All three children run the real transfer against a
 * holding server, so the wiring is under test, not just the wrapper.
 */

use PHPUnit\Framework\TestCase;

class NotamStationPowerSignalDispatchTest extends TestCase
{
    /**
     * Start a local server whose single endpoint holds its response body
     * for $holdSeconds before sending it.
     *
     * @return array{0: resource, 1: array<int, resource>, 2: string, 3: string}
     *   [server proc, pipes, base url, doc root]
     */
    private function startHoldingServer(int $holdSeconds): array
    {
        $docRoot = sys_get_temp_dir() . '/nsp_' . bin2hex(random_bytes(4));
        mkdir($docRoot, 0777, true);
        // The endpoint writes the ?marker= file before its sleep, so a test
        // can synchronize on request acceptance instead of on the worker's
        // readiness marker (which prints before the request is sent).
        $serverScript = '<?php' . "\n"
            . '$marker = isset($_GET["marker"]) ? (string) $_GET["marker"] : "";' . "\n"
            . 'if ($marker !== "") {' . "\n"
            . '    @file_put_contents($marker, "1");' . "\n"
            . '}' . "\n"
            . 'sleep(' . $holdSeconds . ');' . "\n"
            . 'echo "late";';
        file_put_contents($docRoot . '/hold.php', $serverScript);

        $serverPipes = [];
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', '-t', $docRoot], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $serverPipes);
        if (!is_resource($server)) {
            $this->markTestSkipped('built-in server should start');
        }

        // The server announces its assigned port on its first stderr line.
        stream_set_blocking($serverPipes[2], false);
        $announce = '';
        $deadline = microtime(true) + 10;
        while (strpos($announce, "\n") === false && microtime(true) < $deadline) {
            $chunk = fread($serverPipes[2], 4096);
            if ($chunk === false || $chunk === '') {
                usleep(50000);
                continue;
            }
            $announce .= $chunk;
        }
        if (!preg_match('/http:\/\/127\.0\.0\.1:\d+/', $announce, $matches)) {
            $this->markTestSkipped('server should announce its URL');
        }

        return [$server, $serverPipes, $matches[0], $docRoot];
    }

    /**
     * Recursively remove a directory tree created by the test.
     */
    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * A real NOTAM fetch carries the cancel signal: the pool worker's NMS
     * GET runs through the signal-dispatching exec helper, so SIGTERM
     * mid-fetch exits 143 instead of waiting out the response.
     */
    public function testSigtermDuringNotamFetchExits143Promptly(): void
    {
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('pcntl/posix not available');
        }
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl not available');
        }

        [$server, $serverPipes, $baseUrl, $docRoot] = $this->startHoldingServer(5);
        $marker = sys_get_temp_dir() . '/nsp_notam_marker_' . bin2hex(random_bytes(4));

        // The child's environment carries only PATH, a marker-free
        // CONFIG_PATH, and a temp cache root, so it does not pick up the
        // suite's test config. The transfer's URL points at the local
        // holding server, which is what keeps it off the real network.
        $configFile = sys_get_temp_dir() . '/nsp_notam_config_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($configFile, '{"airports": []}');

        // CACHE_BASE_DIR is defined before the child's first require, so any
        // cache writes land in a temp tree, not the repo's cache.
        $cacheDir = sys_get_temp_dir() . '/nsp_notam_cache_' . bin2hex(random_bytes(4));

        $libDir = dirname(__DIR__, 2) . '/lib';
        $worker = sys_get_temp_dir() . '/nsp_notam_worker_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($worker, '<?php
define("CACHE_BASE_DIR", getenv("WX_TEST_CACHE"));
require_once ' . var_export($libDir . '/worker-timeout.php', true) . ';
require_once ' . var_export($libDir . '/notam/http.php', true) . ';
initWorkerTimeout(30, null);
echo "ready\n";
fflush(STDOUT);
notamPerformNmsHttpGet($argv[1], "test-token");
exit(1);
');

        $pipes = [];
        $proc = proc_open([PHP_BINARY, $worker, $baseUrl . '/hold.php?marker=' . rawurlencode($marker)], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'CONFIG_PATH' => $configFile,
            'WX_TEST_CACHE' => $cacheDir,
        ]);
        $this->assertIsResource($proc, 'worker process should start');

        try {
            // Wait for the handlers to be installed and the transfer to
            // start. A fixed delay can race a loaded runner; the readiness
            // marker cannot.
            stream_set_blocking($pipes[1], false);
            $startup = '';
            $deadline = microtime(true) + 10;
            while (strpos($startup, "ready\n") === false && microtime(true) < $deadline) {
                $chunk = fread($pipes[1], 1024);
                if ($chunk === false || $chunk === '') {
                    if (feof($pipes[1])) {
                        break;
                    }
                    usleep(50000);
                    continue;
                }
                $startup .= $chunk;
            }
            $this->assertStringContainsString('ready', $startup, 'worker should install its handlers before the transfer starts');

            // The marker only appears once the holding endpoint accepts the
            // request, which proves the URL went out to the network. Egress
            // alone does not prove the helper, since a bare curl_exec writes
            // the same marker; the exit-time assertion below is what pins it.
            $acceptedBy = microtime(true) + 10;
            while (!file_exists($marker) && microtime(true) < $acceptedBy) {
                usleep(20000);
            }
            $this->assertFileExists($marker, 'held endpoint should accept the request before the signal');

            // 0.5s after acceptance, roughly 4.5s of the hold remain, so a
            // worker that waits out the response cannot exit within the
            // assertion below.
            usleep(500000);

            $pid = proc_get_status($proc)['pid'] ?? 0;
            $this->assertGreaterThan(0, $pid);

            $start = microtime(true);
            $this->assertTrue(posix_kill($pid, SIGTERM));
            while (proc_get_status($proc)['running'] && (microtime(true) - $start) < 5) {
                usleep(100000);
            }
            $elapsed = microtime(true) - $start;

            $status = proc_get_status($proc);
            $this->assertFalse($status['running'], 'worker should exit after SIGTERM');
            $this->assertSame(143, $status['exitcode'], 'trapped SIGTERM should exit 143 mid-fetch');
            $this->assertLessThan(1.0, $elapsed, 'trap should fire mid-fetch, not after the remaining hold completes');
        } finally {
            if (is_resource($proc)) {
                proc_close($proc);
            }
            if (is_resource($server)) {
                @proc_terminate($server);
                proc_close($server);
            }
            @unlink($worker);
            @unlink($marker);
            @unlink($configFile);
            @unlink($docRoot . '/hold.php');
            @rmdir($docRoot);
            $this->removeTree($cacheDir);
        }
    }

    /**
     * The NOTAM worker's bearer-token fetch carries the cancel signal: the
     * auth call runs through the signal-dispatching exec helper, so SIGTERM
     * mid-fetch exits 143 instead of waiting out the response.
     */
    public function testSigtermDuringNotamAuthTokenFetchExits143Promptly(): void
    {
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('pcntl/posix not available');
        }
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl not available');
        }

        [$server, $serverPipes, $baseUrl, $docRoot] = $this->startHoldingServer(5);
        $marker = sys_get_temp_dir() . '/nsp_auth_marker_' . bin2hex(random_bytes(4));

        // The child's environment carries only PATH, a CONFIG_PATH pointing at
        // a temp config, and a temp cache root, so it does not pick up the
        // suite's test config. The config's NOTAM base URL points the token
        // fetch at the local holding server, which is what keeps it off the
        // real network. The base URL ends in a dummy query parameter, so the
        // /v1/auth/token suffix the fetch appends lands inside that parameter
        // and the request still hits the holding endpoint.
        $configFile = sys_get_temp_dir() . '/nsp_auth_config_' . bin2hex(random_bytes(4)) . '.json';
        $baseUrlWithMarker = $baseUrl . '/hold.php?marker=' . rawurlencode($marker) . '&x=';
        file_put_contents($configFile, json_encode([
            'airports' => [],
            'config' => [
                'notam_api_client_id' => 'dispatch-test-client',
                'notam_api_client_secret' => 'dispatch-test-secret',
                'notam_api_base_url' => $baseUrlWithMarker,
            ],
        ], JSON_THROW_ON_ERROR));

        // CACHE_BASE_DIR is defined before the child's first require, so any
        // cache writes land in a temp tree, not the repo's cache.
        $cacheDir = sys_get_temp_dir() . '/nsp_auth_cache_' . bin2hex(random_bytes(4));

        $libDir = dirname(__DIR__, 2) . '/lib';
        $worker = sys_get_temp_dir() . '/nsp_auth_worker_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($worker, '<?php
define("CACHE_BASE_DIR", getenv("WX_TEST_CACHE"));
require_once ' . var_export($libDir . '/worker-timeout.php', true) . ';
require_once ' . var_export($libDir . '/notam/auth.php', true) . ';
initWorkerTimeout(30, null);
echo "ready\n";
fflush(STDOUT);
$token = getNotamBearerToken();
echo "token:" . ($token === null ? "null" : "string") . "\n";
exit(1);
');

        $pipes = [];
        $proc = proc_open([PHP_BINARY, $worker], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'CONFIG_PATH' => $configFile,
            'WX_TEST_CACHE' => $cacheDir,
        ]);
        $this->assertIsResource($proc, 'worker process should start');

        try {
            // Wait for the handlers to be installed and the transfer to
            // start. A fixed delay can race a loaded runner; the readiness
            // marker cannot.
            stream_set_blocking($pipes[1], false);
            $startup = '';
            $deadline = microtime(true) + 10;
            while (strpos($startup, "ready\n") === false && microtime(true) < $deadline) {
                $chunk = fread($pipes[1], 1024);
                if ($chunk === false || $chunk === '') {
                    if (feof($pipes[1])) {
                        break;
                    }
                    usleep(50000);
                    continue;
                }
                $startup .= $chunk;
            }
            $this->assertStringContainsString('ready', $startup, 'worker should install its handlers before the transfer starts');

            // The marker only appears once the holding endpoint accepts the
            // request, which proves the token URL went out to the network.
            // Egress alone does not prove the helper, since a bare curl_exec
            // writes the same marker; the exit-time assertion below is what
            // pins it.
            $acceptedBy = microtime(true) + 10;
            while (!file_exists($marker) && microtime(true) < $acceptedBy) {
                usleep(20000);
            }
            $this->assertFileExists($marker, 'held endpoint should accept the request before the signal');

            // 0.5s after acceptance, roughly 4.5s of the hold remain, so a
            // worker that waits out the response cannot exit within the
            // assertion below.
            usleep(500000);

            $pid = proc_get_status($proc)['pid'] ?? 0;
            $this->assertGreaterThan(0, $pid);

            $start = microtime(true);
            $this->assertTrue(posix_kill($pid, SIGTERM));
            while (proc_get_status($proc)['running'] && (microtime(true) - $start) < 5) {
                usleep(100000);
            }
            $elapsed = microtime(true) - $start;

            $status = proc_get_status($proc);
            $this->assertFalse($status['running'], 'worker should exit after SIGTERM');
            $this->assertSame(143, $status['exitcode'], 'trapped SIGTERM should exit 143 mid-fetch');
            $this->assertLessThan(1.0, $elapsed, 'trap should fire mid-fetch, not after the remaining hold completes');
        } finally {
            if (is_resource($proc)) {
                proc_close($proc);
            }
            if (is_resource($server)) {
                @proc_terminate($server);
                proc_close($server);
            }
            @unlink($worker);
            @unlink($marker);
            @unlink($configFile);
            @unlink($docRoot . '/hold.php');
            @rmdir($docRoot);
            $this->removeTree($cacheDir);
        }
    }

    /**
     * A real station-power fetch carries the cancel signal: the VRM provider
     * routes its transfer through the signal-dispatching exec helper, so
     * SIGTERM mid-fetch exits 143 instead of waiting out the response.
     */
    public function testSigtermDuringVrmFetchExits143Promptly(): void
    {
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('pcntl/posix not available');
        }
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl not available');
        }

        [$server, $serverPipes, $baseUrl, $docRoot] = $this->startHoldingServer(5);
        $marker = sys_get_temp_dir() . '/nsp_vrm_marker_' . bin2hex(random_bytes(4));

        // The child's environment carries only PATH, a marker-free
        // CONFIG_PATH, and a temp cache root, so it does not pick up the
        // suite's test config. The transfer's URL points at the local
        // holding server, which is what keeps it off the real network.
        $configFile = sys_get_temp_dir() . '/nsp_vrm_config_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($configFile, '{"airports": []}');

        // CACHE_BASE_DIR is defined before the child's first require, so any
        // cache writes land in a temp tree, not the repo's cache.
        $cacheDir = sys_get_temp_dir() . '/nsp_vrm_cache_' . bin2hex(random_bytes(4));

        $libDir = dirname(__DIR__, 2) . '/lib';
        $worker = sys_get_temp_dir() . '/nsp_vrm_worker_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($worker, '<?php
define("CACHE_BASE_DIR", getenv("WX_TEST_CACHE"));
require_once ' . var_export($libDir . '/worker-timeout.php', true) . ';
require_once ' . var_export($libDir . '/station-power/provider/VrmStationPowerProvider.php', true) . ';
initWorkerTimeout(30, null);
echo "ready\n";
fflush(STDOUT);
$method = new ReflectionMethod(VrmStationPowerProvider::class, "performVrmHttpGet");
$method->setAccessible(true);
$method->invoke(null, $argv[1], "test-token");
exit(1);
');

        $pipes = [];
        $proc = proc_open([PHP_BINARY, $worker, $baseUrl . '/hold.php?marker=' . rawurlencode($marker)], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'CONFIG_PATH' => $configFile,
            'WX_TEST_CACHE' => $cacheDir,
        ]);
        $this->assertIsResource($proc, 'worker process should start');

        try {
            // Wait for the handlers to be installed and the transfer to
            // start. A fixed delay can race a loaded runner; the readiness
            // marker cannot.
            stream_set_blocking($pipes[1], false);
            $startup = '';
            $deadline = microtime(true) + 10;
            while (strpos($startup, "ready\n") === false && microtime(true) < $deadline) {
                $chunk = fread($pipes[1], 1024);
                if ($chunk === false || $chunk === '') {
                    if (feof($pipes[1])) {
                        break;
                    }
                    usleep(50000);
                    continue;
                }
                $startup .= $chunk;
            }
            $this->assertStringContainsString('ready', $startup, 'worker should install its handlers before the transfer starts');

            // The marker only appears once the holding endpoint accepts the
            // request, which proves the URL went out to the network. Egress
            // alone does not prove the helper, since a bare curl_exec writes
            // the same marker; the exit-time assertion below is what pins it.
            $acceptedBy = microtime(true) + 10;
            while (!file_exists($marker) && microtime(true) < $acceptedBy) {
                usleep(20000);
            }
            $this->assertFileExists($marker, 'held endpoint should accept the request before the signal');

            // 0.5s after acceptance, roughly 4.5s of the hold remain, so a
            // worker that waits out the response cannot exit within the
            // assertion below.
            usleep(500000);

            $pid = proc_get_status($proc)['pid'] ?? 0;
            $this->assertGreaterThan(0, $pid);

            $start = microtime(true);
            $this->assertTrue(posix_kill($pid, SIGTERM));
            while (proc_get_status($proc)['running'] && (microtime(true) - $start) < 5) {
                usleep(100000);
            }
            $elapsed = microtime(true) - $start;

            $status = proc_get_status($proc);
            $this->assertFalse($status['running'], 'worker should exit after SIGTERM');
            $this->assertSame(143, $status['exitcode'], 'trapped SIGTERM should exit 143 mid-fetch');
            $this->assertLessThan(1.0, $elapsed, 'trap should fire mid-fetch, not after the remaining hold completes');
        } finally {
            if (is_resource($proc)) {
                proc_close($proc);
            }
            if (is_resource($server)) {
                @proc_terminate($server);
                proc_close($server);
            }
            @unlink($worker);
            @unlink($marker);
            @unlink($configFile);
            @unlink($docRoot . '/hold.php');
            @rmdir($docRoot);
            $this->removeTree($cacheDir);
        }
    }
}
