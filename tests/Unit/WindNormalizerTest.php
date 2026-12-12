<?php
/**
 * Unit tests for normalizeWindToTrueNorth (lib/weather/wind-normalizer.php)
 *
 * The normalizer rebuilds the snapshot for magnetic-wind sources. The rebuild
 * must be lossless: the per-source sensor/logger health atom (issue #455)
 * survives the conversion, and true-north sources pass through untouched.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// Include the classes
require_once __DIR__ . '/../../lib/weather/data/WeatherReading.php';
require_once __DIR__ . '/../../lib/weather/data/WindGroup.php';
require_once __DIR__ . '/../../lib/weather/data/WeatherSnapshot.php';
require_once __DIR__ . '/../../lib/weather/wind-normalizer.php';

// Import namespaced classes
use AviationWX\Weather\Data\WeatherReading;
use AviationWX\Weather\Data\WindGroup;
use AviationWX\Weather\Data\WeatherSnapshot;

class WindNormalizerTest extends TestCase
{
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
    }

    /**
     * Build a snapshot with wind and the remaining readings null
     *
     * @param string $source Source type (e.g., 'pwsweather')
     * @param float $windSpeed Wind speed (kt)
     * @param float $windDirection Wind direction (degrees)
     * @param array|null $sourceHealth Per-source sensor/logger health atom
     */
    private function createSnapshot(
        string $source,
        float $windSpeed,
        float $windDirection,
        ?array $sourceHealth
    ): WeatherSnapshot
    {
        return new WeatherSnapshot(
            source: $source,
            fetchTime: $this->now,
            temperature: WeatherReading::null($source),
            dewpoint: WeatherReading::null($source),
            humidity: WeatherReading::null($source),
            pressure: WeatherReading::null($source),
            precipAccum: WeatherReading::null($source),
            wind: WindGroup::from($windSpeed, $windDirection, null, $source, $this->now),
            visibility: WeatherReading::null($source),
            ceiling: WeatherReading::null($source),
            cloudCover: WeatherReading::null($source),
            isValid: true,
            sourceHealth: $sourceHealth
        );
    }

    public function testMagneticSourceConversion_PreservesSourceHealthAtom(): void
    {
        $atom = ['sensor_alive' => false, 'logger_alive' => true, 'reason' => 'sensor_silent'];
        $snapshot = $this->createSnapshot('pwsweather', 12.0, 230.0, $atom);
        $airport = ['magnetic_declination' => 14.0];

        $normalized = normalizeWindToTrueNorth($snapshot, $airport, 'pwsweather');

        $this->assertNotNull($normalized);
        // The conversion ran (230 magnetic + 14 east declination = 244 true)
        $this->assertSame(244.0, (float) $normalized->wind->direction->value);
        $this->assertSame($atom, $normalized->sourceHealth);
    }

    public function testMagneticSourceConversion_WithoutAtom_LeavesSourceHealthNull(): void
    {
        $snapshot = $this->createSnapshot('pwsweather', 12.0, 230.0, null);
        $airport = ['magnetic_declination' => 14.0];

        $normalized = normalizeWindToTrueNorth($snapshot, $airport, 'pwsweather');

        $this->assertNotNull($normalized);
        $this->assertSame(244.0, (float) $normalized->wind->direction->value);
        $this->assertNull($normalized->sourceHealth);
    }

    public function testTrueNorthSource_ReturnsSnapshotUnchanged(): void
    {
        $atom = ['sensor_alive' => true, 'logger_alive' => true, 'reason' => ''];
        $snapshot = $this->createSnapshot('ambient', 12.0, 230.0, $atom);
        $airport = ['magnetic_declination' => 14.0];

        $normalized = normalizeWindToTrueNorth($snapshot, $airport, 'ambient');

        $this->assertSame($snapshot, $normalized);
    }
}
