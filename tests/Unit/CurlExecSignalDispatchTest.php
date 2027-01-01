<?php

/**
 * Unit tests for the generic curl exec helper in lib/curl-exec.php,
 * including mid-transfer signal dispatch for pool workers (issue #454).
 *
 * A pool worker that routes its transfer through this helper gets the
 * cancel signal mid-transfer instead of after the response. The weather
 * refresh caller (scripts/fetch-weather.php), the webcam acquisition
 * paths (lib/webcam-acquisition.php), the NOTAM NMS GET
 * (lib/notam/http.php), and the VRM station-power GET
 * (lib/station-power/provider/VrmStationPowerProvider.php) all use it;
 * the acquisition-side wiring has its own test in
 * WebcamAcquisitionSignalDispatchTest, and the NOTAM and station-power
 * wiring in NotamStationPowerSignalDispatchTest.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/worker-timeout.php';
require_once __DIR__ . '/../../lib/curl-exec.php';

class CurlExecSignalDispatchTest extends TestCase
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
        $docRoot = sys_get_temp_dir() . '/curexec_' . bin2hex(random_bytes(4));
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
     * A plain handle with the options every helper caller relies on:
     * RETURNTRANSFER so the body comes back from the multi loop, and
     * timeouts so a dead endpoint cannot stall a worker forever.
     */
    private function plainHandle(string $url): \CurlHandle
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        return $ch;
    }

    /**
     * A completed transfer returns its body and keeps the HTTP code readable,
     * the same contract as the curl_exec it replaces.
     */
    public function testCompletedTransferReturnsBodyAndStatus(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl not available');
        }

        [$server, $serverPipes, $baseUrl, $docRoot] = $this->startHoldingServer(0);

        try {
            $ch = $this->plainHandle($baseUrl . '/hold.php');
            $result = curlExecWithSignalDispatch($ch);
            curl_close($ch);

            $this->assertSame('late', $result['body']);
            $this->assertSame(200, $result['http_code']);
            $this->assertSame('', $result['error']);
        } finally {
            if (is_resource($server)) {
                @proc_terminate($server);
                proc_close($server);
            }
            @unlink($docRoot . '/hold.php');
            @rmdir($docRoot);
        }
    }

    /**
     * A failed transfer returns body=false with the transport error text,
     * so the caller's failure log keeps its diagnostics.
     */
    public function testFailedTransferReturnsFalseWithError(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl not available');
        }

        $ch = $this->plainHandle('http://127.0.0.1:1/hold.php');
        $result = curlExecWithSignalDispatch($ch);
        curl_close($ch);

        $this->assertFalse($result['body']);
        $this->assertSame(0, $result['http_code']);
        $this->assertIsString($result['error']);
        $this->assertNotSame('', $result['error']);
    }

    /**
     * A SIGTERM that lands mid-transfer is dispatched by the poll loop: the
     * worker exits 143 before the held response would have completed, instead
     * of waiting out the transfer.
     */
    public function testSigtermDuringStalledTransferExits143Promptly(): void
    {
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('pcntl/posix not available');
        }
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('curl not available');
        }

        [$server, $serverPipes, $baseUrl, $docRoot] = $this->startHoldingServer(5);
        $marker = sys_get_temp_dir() . '/curexec_marker_' . bin2hex(random_bytes(4));

        $libDir = dirname(__DIR__, 2) . '/lib';
        $worker = sys_get_temp_dir() . '/curexec_worker_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($worker, '<?php
require_once ' . var_export($libDir . '/worker-timeout.php', true) . ';
require_once ' . var_export($libDir . '/curl-exec.php', true) . ';
initWorkerTimeout(30, null);
echo "ready\n";
fflush(STDOUT);
$ch = curl_init($argv[1]);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
]);
$result = curlExecWithSignalDispatch($ch);
curl_close($ch);
exit(1);
');

        $pipes = [];
        $proc = proc_open([PHP_BINARY, $worker, $baseUrl . '/hold.php?marker=' . rawurlencode($marker)], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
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

            // Synchronize on request acceptance, not on ready: the held
            // endpoint writes the marker before its sleep, so the hold's
            // clock starts when the marker appears.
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
            $this->assertSame(143, $status['exitcode'], 'trapped SIGTERM should exit 143 mid-transfer');
            $this->assertLessThan(1.0, $elapsed, 'trap should fire mid-transfer, not after the remaining hold completes');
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
            @unlink($docRoot . '/hold.php');
            @rmdir($docRoot);
        }
    }
}
