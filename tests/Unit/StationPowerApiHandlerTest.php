<?php
/**
 * Unit tests for station power JSON API handler (no HTTP; no rate limit).
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/config.php';
require_once __DIR__ . '/../../lib/cache-paths.php';
require_once __DIR__ . '/../../lib/station-power/station-power-api-handler.php';

final class StationPowerApiHandlerTest extends TestCase
{
    private ?string $cacheFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('apcu_clear_cache')) {
            @apcu_clear_cache();
        }
        clearConfigCache();
        loadConfig(false);
    }

    protected function tearDown(): void
    {
        if ($this->cacheFile !== null && is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
            $this->cacheFile = null;
        }
        parent::tearDown();
    }

    public function testBuildResponse_MissingAirport_Returns400(): void
    {
        [$code, $body] = stationPowerApiBuildResponse('');
        $this->assertSame(400, $code);
        $this->assertFalse($body['success']);
    }

    public function testBuildResponse_Kspb_NotConfigured_Returns404(): void
    {
        [$code, $body] = stationPowerApiBuildResponse('kspb');
        $this->assertSame(404, $code);
        $this->assertFalse($body['success']);
    }

    public function testBuildResponse_Spfx_WithDisplayableCache_Returns200(): void
    {
        if (!is_dir(CACHE_STATION_POWER_DIR)) {
            @mkdir(CACHE_STATION_POWER_DIR, 0755, true);
        }
        $this->cacheFile = getStationPowerCachePath('spfx');
        $now = time();
        $payload = [
            'provider' => 'vrm',
            'fetched_at' => $now,
            'sample_time_ms' => $now * 1000,
            'battery_soc_percent' => 50.0,
            'load_watts' => 100,
            'solar_total_watts' => 200,
        ];
        $this->assertNotFalse(file_put_contents($this->cacheFile, json_encode($payload)));

        [$code, $body] = stationPowerApiBuildResponse('spfx');
        $this->assertSame(200, $code);
        $this->assertTrue($body['success']);
        $this->assertTrue($body['displayable']);
        $this->assertTrue($body['current'], 'a fresh fetch is current');
        $this->assertIsArray($body['station_power']);
        $this->assertSame(200, $body['station_power']['solar_total_watts'] ?? null);
        $this->assertArrayHasKey('poll_interval_seconds', $body);
        $this->assertGreaterThanOrEqual(60, (int) $body['poll_interval_seconds']);
    }

    /**
     * A cache row fetched beyond the currency window still displays (within
     * the 30-day retention) but is no longer current: the endpoint reports
     * displayable true and current false, so the dashboard suppresses the
     * time-to-go while keeping the diagnostic trail.
     */
    public function testBuildResponse_Spfx_StaleFetch_DisplayableButNotCurrent(): void
    {
        if (!is_dir(CACHE_STATION_POWER_DIR)) {
            @mkdir(CACHE_STATION_POWER_DIR, 0755, true);
        }
        $this->cacheFile = getStationPowerCachePath('spfx');
        $now = time();
        $payload = [
            'provider' => 'vrm',
            'fetched_at' => $now - STATION_POWER_CURRENCY_WINDOW_SECONDS - 60,
            'sample_time_ms' => ($now - STATION_POWER_CURRENCY_WINDOW_SECONDS - 60) * 1000,
            'battery_soc_percent' => 12.5,
            'load_watts' => 30,
            'time_to_go_display' => '9',
        ];
        $this->assertNotFalse(file_put_contents($this->cacheFile, json_encode($payload)));

        [$code, $body] = stationPowerApiBuildResponse('spfx');
        $this->assertSame(200, $code);
        $this->assertTrue($body['displayable'], 'within the 30-day retention the row still displays');
        $this->assertFalse($body['current'], 'fetched past the currency window is not current');
        $this->assertIsArray($body['station_power']);
    }

    public function testBuildResponse_Spfx_StripsRawReportedSoc(): void
    {
        if (!is_dir(CACHE_STATION_POWER_DIR)) {
            @mkdir(CACHE_STATION_POWER_DIR, 0755, true);
        }
        $this->cacheFile = getStationPowerCachePath('spfx');
        $now = time();
        $payload = [
            'provider' => 'vrm',
            'fetched_at' => $now,
            'sample_time_ms' => $now * 1000,
            'battery_soc_percent' => 35.8,
            'battery_soc_reported_percent' => 99.9,
            'load_watts' => 250,
            'solar_total_watts' => 200,
        ];
        $this->assertNotFalse(file_put_contents($this->cacheFile, json_encode($payload)));

        [$code, $body] = stationPowerApiBuildResponse('spfx');
        $this->assertSame(200, $code);
        $this->assertTrue($body['displayable']);
        $this->assertArrayHasKey('battery_soc_percent', $body['station_power']);
        $this->assertEqualsWithDelta(35.8, $body['station_power']['battery_soc_percent'], 0.01);
        $this->assertArrayNotHasKey(
            'battery_soc_reported_percent',
            $body['station_power'],
            'raw reported SOC must not reach the endpoint'
        );

        $stored = json_decode((string) file_get_contents($this->cacheFile), true);
        $this->assertSame(99.9, $stored['battery_soc_reported_percent'], 'cache file keeps the raw field');
    }

    /**
     * The raw field can be present but null: VRM reported no bs, or a
     * non-finite one, and the provider writes the key unconditionally.
     * isset() is false for a null value, so the strip has to key on
     * presence, not truthiness, or the null leaks into the payload.
     */
    public function testBuildResponse_Spfx_StripsNullRawReportedSoc(): void
    {
        if (!is_dir(CACHE_STATION_POWER_DIR)) {
            @mkdir(CACHE_STATION_POWER_DIR, 0755, true);
        }
        $this->cacheFile = getStationPowerCachePath('spfx');
        $now = time();
        $payload = [
            'provider' => 'vrm',
            'fetched_at' => $now,
            'sample_time_ms' => $now * 1000,
            'battery_soc_percent' => null,
            'battery_soc_reported_percent' => null,
            'load_watts' => 250,
            'solar_total_watts' => 200,
        ];
        $this->assertNotFalse(file_put_contents($this->cacheFile, json_encode($payload)));

        [$code, $body] = stationPowerApiBuildResponse('spfx');
        $this->assertSame(200, $code);
        $this->assertTrue($body['displayable']);
        $this->assertArrayHasKey('battery_soc_percent', $body['station_power']);
        $this->assertArrayNotHasKey(
            'battery_soc_reported_percent',
            $body['station_power'],
            'a null raw field must not reach the endpoint either'
        );
    }

    public function testBuildResponse_Spfx_NoCache_DisplayableFalse(): void
    {
        $path = getStationPowerCachePath('spfx');
        if (is_file($path)) {
            @unlink($path);
        }

        [$code, $body] = stationPowerApiBuildResponse('spfx');
        $this->assertSame(200, $code);
        $this->assertTrue($body['success']);
        $this->assertFalse($body['displayable']);
        $this->assertFalse($body['current']);
        $this->assertNull($body['station_power']);
    }

    public function testEncodeJson_RoundTrip(): void
    {
        $json = stationPowerApiEncodeJson(['success' => true, 'x' => 1]);
        $this->assertIsString($json);
        $this->assertStringContainsString('"success":true', $json);
    }
}
