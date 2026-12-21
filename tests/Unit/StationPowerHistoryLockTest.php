<?php
/**
 * Unit tests: station power history ring locking.
 *
 * Complements StationPowerVrmHistoryTest (pure functions, no I/O): these tests
 * exercise the file-level write path. upsertStationPowerHistory is a
 * read-modify-write, so it holds a per-airport flock across the cycle. These
 * tests prove the ring round-trips, the lock file exists next to it, and the
 * lock is released when the write finishes so a second writer is not stuck.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/history.php';

final class StationPowerHistoryLockTest extends TestCase
{
    private const AIRPORT = 'spw-lock-test';

    protected function tearDown(): void
    {
        foreach ([
            getStationPowerHistoryCachePath(self::AIRPORT),
            stationPowerHistoryLockPath(self::AIRPORT),
        ] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        foreach (glob(dirname(getStationPowerHistoryCachePath(self::AIRPORT)) . '/' . self::AIRPORT . '.json.tmp.*') ?: [] as $tmp) {
            @unlink($tmp);
        }
    }

    /**
     * A single upsert writes the ring, leaves the lock file behind, and
     * releases the lock so the next writer can acquire it immediately.
     */
    public function testUpsertWritesRingAndReleasesLock(): void
    {
        $now = time();
        $bucket = ['ts' => $now, 'pvp' => 123.5];

        $this->assertTrue(upsertStationPowerHistory(self::AIRPORT, 'vrm', [$bucket]));

        $history = loadStationPowerHistory(self::AIRPORT);
        $this->assertSame('vrm', $history['provider']);
        $this->assertArrayHasKey((string) $now, $history['buckets']);
        $this->assertSame(123.5, $history['buckets'][(string) $now]['pvp']);

        $lockFile = stationPowerHistoryLockPath(self::AIRPORT);
        $this->assertFileExists($lockFile, 'upsert must acquire the per-airport history lock');

        // The lock is released when the write finishes: a fresh non-blocking
        // acquire succeeds. A leaked lock would make this fail.
        $fp = @fopen($lockFile, 'c');
        $this->assertIsResource($fp);
        $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB), 'history lock must be released after upsert');
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /**
     * Sequential upserts both land in the ring: the second writer reads the
     * first writer's saved state instead of clobbering it.
     */
    public function testSequentialUpsertsPreserveBothBuckets(): void
    {
        $now = time();
        $bucketA = ['ts' => $now, 'pvp' => 100.0];
        $bucketB = ['ts' => $now - 3600, 'pvp' => 200.0];

        $this->assertTrue(upsertStationPowerHistory(self::AIRPORT, 'vrm', [$bucketA]));
        $this->assertTrue(upsertStationPowerHistory(self::AIRPORT, 'vrm', [$bucketB]));

        $history = loadStationPowerHistory(self::AIRPORT);
        $this->assertCount(2, $history['buckets']);
        $this->assertArrayHasKey((string) $now, $history['buckets']);
        $this->assertArrayHasKey((string) ($now - 3600), $history['buckets']);
    }

    /**
     * Buckets without a usable ts are skipped and never create ring entries.
     */
    public function testMalformedBucketsSkipped(): void
    {
        $now = time();
        $buckets = [
            ['ts' => $now, 'pvp' => 100.0],
            ['pvp' => 50.0],
            ['ts' => 'not-a-number', 'pvp' => 60.0],
            ['ts' => -5, 'pvp' => 70.0],
            'not-an-array',
        ];

        $this->assertTrue(upsertStationPowerHistory(self::AIRPORT, 'vrm', $buckets));

        $history = loadStationPowerHistory(self::AIRPORT);
        $this->assertCount(1, $history['buckets']);
        $this->assertArrayHasKey((string) $now, $history['buckets']);
    }

    /**
     * Two writers on the same ring must serialize, not clobber.
     *
     * Writer A holds the per-airport lock across its read-modify-write, the
     * same shape upsertStationPowerHistory uses, and waits for a release
     * signal. Writer B runs the real upsert in a second process and must block
     * until A lets go. If the lock were missing or narrowed, B would finish
     * while A still holds the lock, the two saves would race, and one writer's
     * buckets would be dropped. The test fails at the "B is still blocked"
     * assertion in that case, deterministically, before any bucket check.
     */
    public function testConcurrentWritersSerializeOnPerAirportLock(): void
    {
        $tmp = sys_get_temp_dir() . '/spw-lock-concurrent-' . getmypid() . '-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($tmp, 0755, true), 'Could not create the marker directory');

        $historyPhp = dirname(__DIR__, 2) . '/lib/station-power/history.php';
        $now = time();
        $tsA = $now;
        $tsB = $now - 60;
        $pvpA = 111.5;
        $pvpB = 222.5;

        $procs = [];
        try {
            $procA = $this->spawnLockHolderChild($historyPhp, $tmp, self::AIRPORT, $tsA, $pvpA);
            $procs['a'] = $procA;
            $this->waitForMarker($tmp . '/a-holds-lock', 5000, 'Writer A must acquire the lock');

            $procB = $this->spawnUpsertChild($historyPhp, $tmp, self::AIRPORT, $tsB, $pvpB);
            $procs['b'] = $procB;
            $this->waitForMarker($tmp . '/b-attempted', 5000, 'Writer B must start');

            // Give B time to reach the lock. It has to still be blocked here:
            // A holds the lock until the test signals it below, so a completed
            // B means the upsert did not wait.
            usleep(500000);
            $this->assertFileDoesNotExist(
                $tmp . '/b-completed',
                'Writer B must block while writer A holds the per-airport lock'
            );

            // Release A. B's upsert can now finish.
            file_put_contents($tmp . '/a-release-signal', (string) microtime(true));

            $this->waitForMarker($tmp . '/b-completed', 5000, 'Writer B must finish once A releases');
            $this->waitForMarker($tmp . '/a-done', 5000, 'Writer A must finish once released');

            $statusB = proc_close($procB);
            unset($procs['b']);
            $statusA = proc_close($procA);
            unset($procs['a']);
            $this->assertSame(0, $statusA, 'Writer A must exit cleanly');
            $this->assertSame(0, $statusB, 'Writer B must exit cleanly');

            // Neither writer clobbered the other: both buckets are in the ring.
            $history = loadStationPowerHistory(self::AIRPORT);
            $this->assertArrayHasKey((string) $tsA, $history['buckets'], 'Writer A bucket must survive');
            $this->assertArrayHasKey((string) $tsB, $history['buckets'], 'Writer B bucket must survive');
        } finally {
            // An assertion above can fail with a child still running. Writer A
            // parks on the release signal, so send it (if the test has not
            // already) and let A unwind instead of sitting on the lock. Then
            // stop and reap every child that has not finished cleanly, so no
            // process is still writing into the marker directory when it goes.
            if (!file_exists($tmp . '/a-release-signal')) {
                @file_put_contents($tmp . '/a-release-signal', (string) microtime(true));
            }
            foreach ($procs as $proc) {
                $status = proc_get_status($proc);
                if ($status !== false && $status['running']) {
                    proc_terminate($proc);
                }
                proc_close($proc);
            }
            $this->removeTree($tmp);
        }
    }

    /**
     * Spawn a child that takes the per-airport lock, holds it across a
     * read-modify-write, and waits for the test to signal release.
     *
     * @return resource
     */
    private function spawnLockHolderChild(string $historyPhp, string $tmp, string $airport, int $ts, float $pvp)
    {
        $script = $tmp . '/child-a.php';
        file_put_contents($script, <<<'PHP'
<?php
$cacheDir = getenv('TEST_CACHE_DIR');
if (is_string($cacheDir) && $cacheDir !== '' && !defined('CACHE_BASE_DIR')) {
    define('CACHE_BASE_DIR', rtrim($cacheDir, '/'));
}
if (!defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', sys_get_temp_dir() . '/aviationwx_test_logs');
}
require_once $argv[1];

$airport = $argv[2];
$tmp = $argv[3];
$ts = (int) $argv[4];
$pvp = (float) $argv[5];

$lock = lockStationPowerHistory($airport);
if ($lock === false) {
    fwrite(STDERR, "A: could not acquire lock\n");
    exit(1);
}

try {
    file_put_contents($tmp . '/a-holds-lock', (string) microtime(true));

    // Hold the lock until the test confirms writer B is blocked.
    $deadline = microtime(true) + 10;
    while (!file_exists($tmp . '/a-release-signal')) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "A: timed out waiting for the release signal\n");
            exit(1);
        }
        usleep(20000);
    }

    $history = loadStationPowerHistory($airport);
    if (!isset($history['buckets']) || !is_array($history['buckets'])) {
        $history['buckets'] = [];
    }
    $history['buckets'][(string) $ts] = ['ts' => $ts, 'pvp' => $pvp];
    $history['provider'] = 'vrm';
    $history['updated_at'] = time();
    if (!saveStationPowerHistory($airport, $history)) {
        fwrite(STDERR, "A: save failed\n");
        exit(1);
    }
} finally {
    unlockStationPowerHistory($lock);
    file_put_contents($tmp . '/a-done', (string) microtime(true));
}
exit(0);
PHP);
        return $this->spawnChild($script, $tmp, 'child-a', [$historyPhp, $airport, $tmp, (string) $ts, (string) $pvp]);
    }

    /**
     * Spawn a child that runs the real upsertStationPowerHistory once.
     *
     * @return resource
     */
    private function spawnUpsertChild(string $historyPhp, string $tmp, string $airport, int $ts, float $pvp)
    {
        $script = $tmp . '/child-b.php';
        file_put_contents($script, <<<'PHP'
<?php
$cacheDir = getenv('TEST_CACHE_DIR');
if (is_string($cacheDir) && $cacheDir !== '' && !defined('CACHE_BASE_DIR')) {
    define('CACHE_BASE_DIR', rtrim($cacheDir, '/'));
}
if (!defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', sys_get_temp_dir() . '/aviationwx_test_logs');
}
require_once $argv[1];

$airport = $argv[2];
$tmp = $argv[3];
$ts = (int) $argv[4];
$pvp = (float) $argv[5];

file_put_contents($tmp . '/b-attempted', (string) microtime(true));
$ok = upsertStationPowerHistory($airport, 'vrm', [['ts' => $ts, 'pvp' => $pvp]]);
file_put_contents($tmp . '/b-completed', $ok ? '1' : '0');
exit($ok ? 0 : 1);
PHP);
        return $this->spawnChild($script, $tmp, 'child-b', [$historyPhp, $airport, $tmp, (string) $ts, (string) $pvp]);
    }

    /**
     * @param string[] $args
     * @return resource
     */
    private function spawnChild(string $script, string $tmp, string $label, array $args)
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }

        // Same cache-base handoff the worker subprocess uses: the children do
        // not load tests/bootstrap.php, so they resolve CACHE_BASE_DIR from
        // TEST_CACHE_DIR. Passing the parent's resolved constant keeps both on
        // the same history file whether or not the suite uses a disposable cache.
        $env = [
            'PATH' => getenv('PATH') !== false ? (string) getenv('PATH') : '/usr/local/bin:/usr/bin:/bin',
            'HOME' => getenv('HOME') !== false ? (string) getenv('HOME') : '/tmp',
            'APP_ENV' => 'testing',
            'TEST_CACHE_DIR' => CACHE_BASE_DIR,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $tmp . '/' . $label . '.out', 'w'],
            2 => ['file', $tmp . '/' . $label . '.err', 'w'],
        ];
        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
        $this->assertIsResource($proc, "Child {$label} must start");
        fclose($pipes[0]);
        return $proc;
    }

    private function waitForMarker(string $path, int $timeoutMs, string $message): void
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        while (!file_exists($path)) {
            if (microtime(true) > $deadline) {
                $this->fail($message . " (marker never appeared: {$path})");
            }
            usleep(20000);
        }
        $this->assertFileExists($path, $message);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
