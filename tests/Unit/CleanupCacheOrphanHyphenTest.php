<?php
/**
 * Regression test: station-power orphan cleanup must cover hyphenated ids.
 *
 * validateAirportId's grammar allows hyphens, so an id like "ksea-1" is a
 * legitimate airport. The station-power orphan patterns in cleanup-cache.php
 * originally matched [a-z0-9]+ only, so files left behind by a removed
 * hyphenated airport were never reclaimed.
 *
 * cleanup-cache.php is an unconditional script (no include guard), so the
 * test runs the real script as a subprocess against a disposable cache via
 * the TEST_CACHE_DIR / TEST_LOG_DIR seams the script honors, with
 * CONFIG_PATH pointed at the test fixture that lists configured airports.
 *
 * @covers scripts/cleanup-cache.php
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CleanupCacheOrphanHyphenTest extends TestCase
{
    private ?string $baseDir = null;
    private string $cacheDir = '';
    private string $logDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = sys_get_temp_dir() . '/spw-cleanup-hyphen-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->cacheDir = $this->baseDir . '/cache';
        $this->logDir = $this->baseDir . '/logs';
        mkdir($this->cacheDir . '/station-power', 0755, true);
        mkdir($this->cacheDir . '/station-power-history', 0755, true);
        mkdir($this->logDir, 0755, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->baseDir !== null) {
            $this->removeTree($this->baseDir);
            $this->baseDir = null;
        }
    }

    public function testOrphanCleanupRemovesHyphenatedStationPowerFiles(): void
    {
        $script = dirname(__DIR__, 2) . '/scripts/cleanup-cache.php';
        $this->assertFileExists($script, 'cleanup-cache.php must exist');

        // CLEANUP_ORPHAN_AGE is 30 days; seed everything older than that so
        // the age gate is satisfied and deletion hinges on the id patterns.
        $stale = time() - (40 * 86400);

        $orphans = [
            $this->cacheDir . '/station-power/ksea-1.json',
            $this->cacheDir . '/station-power/ksea-1.json.tmp.4242',
            $this->cacheDir . '/station-power/oldair.json',
            $this->cacheDir . '/station-power-history/pdx-2.json',
            $this->cacheDir . '/station-power-history/pdx-2.lock',
            $this->cacheDir . '/station-power-history/wcfx-4.json.tmp.99',
        ];
        $configured = [
            $this->cacheDir . '/station-power/kspb.json',
            $this->cacheDir . '/station-power-history/gic.json',
        ];

        foreach (array_merge($orphans, $configured) as $file) {
            $this->assertNotFalse(file_put_contents($file, '{}'), 'Seed file must be writable: ' . $file);
            $this->assertTrue(touch($file, $stale), 'Seed mtime must be settable: ' . $file);
        }

        [$exitCode, $output] = $this->runCleanup($script);

        $this->assertSame(0, $exitCode, 'cleanup-cache must exit 0 on a clean pass: ' . $output);

        foreach ($orphans as $file) {
            $this->assertFileDoesNotExist(
                $file,
                'Orphaned station-power debris must be reclaimed (hyphenated ids included)'
            );
        }

        foreach ($configured as $file) {
            $this->assertFileExists(
                $file,
                'Files for configured airports must survive orphan cleanup, however old'
            );
        }
    }

    /**
     * Run cleanup-cache.php as a subprocess against the disposable cache.
     *
     * @return array{0: int, 1: string} exit code, combined output
     */
    private function runCleanup(string $script): array
    {
        $configPath = dirname(__DIR__) . '/Fixtures/airports.json.test';
        $this->assertFileExists($configPath, 'Test config fixture must exist');

        // Explicit env: no TEST_CACHE_DIR may leak from the parent suite (the
        // bootstrap redirects the parent's own cache, which would defeat the
        // disposable-cache assertion below).
        $env = [
            'PATH' => getenv('PATH') !== false ? (string) getenv('PATH') : '/usr/local/bin:/usr/bin:/bin',
            'HOME' => getenv('HOME') !== false ? (string) getenv('HOME') : '/tmp',
            'APP_ENV' => 'testing',
            'TEST_CACHE_DIR' => $this->cacheDir,
            'TEST_LOG_DIR' => $this->logDir,
            'CONFIG_PATH' => $configPath,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $proc = proc_open([PHP_BINARY, $script, '--force'], $descriptors, $pipes, null, $env);
        $this->assertIsResource($proc, 'cleanup-cache subprocess must start');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return [$exitCode, $stdout . $stderr];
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
            if (is_dir($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        rmdir($dir);
    }
}
