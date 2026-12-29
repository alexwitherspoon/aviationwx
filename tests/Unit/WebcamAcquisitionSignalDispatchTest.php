<?php

/**
 * Wiring test for issue #454: a PullAcquisitionStrategy worker that is
 * mid-fetch when a cancel signal lands exits 143 promptly, instead of
 * riding out the response or the grace-period SIGKILL.
 *
 * The exec helper's own contract (body, http code, error) is pinned in
 * CurlExecSignalDispatchTest. This test pins that the static_jpeg fetch
 * path routes its transfer through the helper: the child runs a real
 * acquire() against a holding server, so the wiring is under test, not
 * just the wrapper. The federated and MJPEG sites share the same call
 * shape but are not separately wired-tested here.
 */

use PHPUnit\Framework\TestCase;

class WebcamAcquisitionSignalDispatchTest extends TestCase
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
        $docRoot = sys_get_temp_dir() . '/wcam_' . bin2hex(random_bytes(4));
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
     * A real acquisition fetch carries the cancel signal: the strategy runs
     * its transfer through the signal-dispatching exec helper, so SIGTERM
     * mid-fetch exits 143 instead of waiting out the response.
     */
    public function testSigtermDuringAcquisitionFetchExits143Promptly(): void
    {
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('pcntl/posix not available');
        }
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl not available');
        }

        [$server, $serverPipes, $baseUrl, $docRoot] = $this->startHoldingServer(5);
        $marker = sys_get_temp_dir() . '/wcam_marker_' . bin2hex(random_bytes(4));

        // The child must not inherit the suite's test config: APP_ENV or a
        // CONFIG_PATH named airports.json.test flips shouldMockExternalServices()
        // on, and acquire() would never touch the network. A config file whose
        // name and content carry no test markers keeps the real path live.
        $configFile = sys_get_temp_dir() . '/wcam_config_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($configFile, '{"airports": []}');

        // CACHE_BASE_DIR is defined before the child's first require, so the
        // strategy's staging writes land in a temp tree, not the repo's cache.
        $cacheDir = sys_get_temp_dir() . '/wcam_cache_' . bin2hex(random_bytes(4));

        $libDir = dirname(__DIR__, 2) . '/lib';
        $worker = sys_get_temp_dir() . '/wcam_worker_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($worker, '<?php
define("CACHE_BASE_DIR", getenv("WX_TEST_CACHE"));
require_once ' . var_export($libDir . '/worker-timeout.php', true) . ';
require_once ' . var_export($libDir . '/webcam-acquisition.php', true) . ';
initWorkerTimeout(30, null);
echo "ready\n";
fflush(STDOUT);
$strategy = new PullAcquisitionStrategy("curl-cancel-wiring", 0, ["url" => $argv[1], "type" => "static_jpeg"], []);
$strategy->acquire();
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
            // request, which proves acquire() reached the network: the mock
            // gate stayed off and the URL went out. Egress alone does not
            // prove the helper, since a bare curl_exec writes the same
            // marker; the exit-time assertion below is what pins it.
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
