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
}
