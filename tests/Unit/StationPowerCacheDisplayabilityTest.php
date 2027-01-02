<?php
/**
 * Unit tests: the station power cache displayability gate.
 *
 * stationPowerCacheIsDisplayable() decides whether a cached row renders at
 * all. It keys on fetched_at for the retention ceiling and requires a usable
 * observation time (sample_time_ms): a reading that cannot be dated is the
 * raw value nobody can check, so it publishes nothing.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/station-power-cache.php';

final class StationPowerCacheDisplayabilityTest extends TestCase
{
    /**
     * A canonical cache row with a fresh fetch and a valid observation time.
     * Tests override fields to probe the gate.
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function cacheRow(array $overrides = []): array
    {
        return array_merge([
            'fetched_at' => time(),
            'sample_time_ms' => 1700000000000,
        ], $overrides);
    }

    public function testFreshFetchWithSampleTimeIsDisplayable(): void
    {
        $this->assertTrue(stationPowerCacheIsDisplayable($this->cacheRow()));
    }

    /**
     * The 4d2 shape: a cached row carrying voltage, SOC, and a TTG but no
     * observation time. A reading that cannot be dated cannot be shown.
     */
    public function testMissingSampleTimeIsNotDisplayable(): void
    {
        $row = $this->cacheRow();
        unset($row['sample_time_ms']);
        $this->assertFalse(stationPowerCacheIsDisplayable($row));
    }

    public function testNullSampleTimeIsNotDisplayable(): void
    {
        $this->assertFalse(stationPowerCacheIsDisplayable($this->cacheRow(['sample_time_ms' => null])));
    }

    public function testZeroSampleTimeIsNotDisplayable(): void
    {
        $this->assertFalse(stationPowerCacheIsDisplayable($this->cacheRow(['sample_time_ms' => 0])));
    }

    public function testNegativeSampleTimeIsNotDisplayable(): void
    {
        $this->assertFalse(stationPowerCacheIsDisplayable($this->cacheRow(['sample_time_ms' => -1000])));
    }

    public function testNonNumericSampleTimeIsNotDisplayable(): void
    {
        $this->assertFalse(stationPowerCacheIsDisplayable($this->cacheRow(['sample_time_ms' => 'not-a-timestamp'])));
    }

    /** Existing retention ceiling: beyond 30 days nothing displays, sample time or not. */
    public function testStaleFetchIsNotDisplayable(): void
    {
        $row = $this->cacheRow(['fetched_at' => time() - STATION_POWER_CACHE_MAX_DISPLAY_AGE_SECONDS - 1]);
        $this->assertFalse(stationPowerCacheIsDisplayable($row));
    }

    public function testMissingFetchedAtIsNotDisplayable(): void
    {
        $row = $this->cacheRow();
        unset($row['fetched_at']);
        $this->assertFalse(stationPowerCacheIsDisplayable($row));
    }
}