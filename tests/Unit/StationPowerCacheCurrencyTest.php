<?php
/**
 * Unit tests: the station power cache currency window.
 *
 * stationPowerCacheIsCurrent() decides whether a cached row is current enough
 * to keep showing a time-to-go. It anchors on fetched_at, not sample_time_ms:
 * a failed fetch does not rewrite the cache, so fetched_at freezes at the last
 * successful fetch, while sample_time_ms oscillates with the provider's ring
 * bucketing and would false-positive a healthy site.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/station-power-cache.php';

final class StationPowerCacheCurrencyTest extends TestCase
{
    /**
     * A canonical cache row with a fresh fetch. Tests override fields to probe
     * the window.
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

    public function testFreshFetchIsCurrent(): void
    {
        $this->assertTrue(stationPowerCacheIsCurrent($this->cacheRow()));
    }

    /**
     * Just inside the window still counts as current. The 30-second margin
     * keeps the assertion stable across a second boundary during the run.
     */
    public function testFetchJustInsideWindowIsCurrent(): void
    {
        $row = $this->cacheRow(['fetched_at' => time() - STATION_POWER_CURRENCY_WINDOW_SECONDS + 30]);
        $this->assertTrue(stationPowerCacheIsCurrent($row));
    }

    /**
     * Past the window the data is a last-known trail, not current: the
     * time-to-go suppresses even though the row still displays.
     */
    public function testFetchOlderThanWindowIsNotCurrent(): void
    {
        $row = $this->cacheRow(['fetched_at' => time() - STATION_POWER_CURRENCY_WINDOW_SECONDS - 30]);
        $this->assertFalse(stationPowerCacheIsCurrent($row));
    }

    public function testMissingFetchedAtIsNotCurrent(): void
    {
        $row = $this->cacheRow();
        unset($row['fetched_at']);
        $this->assertFalse(stationPowerCacheIsCurrent($row));
    }

    public function testNonNumericFetchedAtIsNotCurrent(): void
    {
        $this->assertFalse(stationPowerCacheIsCurrent($this->cacheRow(['fetched_at' => 'not-a-timestamp'])));
    }

    public function testZeroFetchedAtIsNotCurrent(): void
    {
        $this->assertFalse(stationPowerCacheIsCurrent($this->cacheRow(['fetched_at' => 0])));
    }

    public function testNegativeFetchedAtIsNotCurrent(): void
    {
        $this->assertFalse(stationPowerCacheIsCurrent($this->cacheRow(['fetched_at' => -100])));
    }
}