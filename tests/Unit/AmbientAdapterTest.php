<?php
/**
 * Ambient Weather adapter tests (safety-critical path, issue #455).
 *
 * Covers the sensor/logger split: a full payload reports both halves alive, a
 * logger-only payload (outdoor array silent) reports the sensor dead while the
 * snapshot stays valid, indoor/barometer fields do not count as outdoor
 * measurements, and the reason code keeps rendering copy out of the data layer.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/weather/adapter/ambient-v1.php';

class AmbientAdapterTest extends TestCase
{
    private function payload(array $lastData): string
    {
        return json_encode([['macAddress' => 'AA:BB:CC:DD:EE:FF', 'lastData' => $lastData]]);
    }

    public function testParseToSnapshot_FullPayload_SensorAndLoggerAlive(): void
    {
        $snapshot = AmbientAdapter::parseToSnapshot($this->payload([
            'dateutc' => 1793967300000,
            'tempf' => 60.0,
            'humidity' => 80,
            'baromrelin' => 29.9,
            'windspeedmph' => 5,
            'winddir' => 90,
            'tempinf' => 62.0,
            'humidityin' => 55,
            'dailyrainin' => 0.1,
        ]));
        $this->assertNotNull($snapshot);
        $this->assertTrue($snapshot->isValid);
        $this->assertNotNull($snapshot->sourceHealth);
        $this->assertTrue($snapshot->sourceHealth['sensor_alive']);
        $this->assertTrue($snapshot->sourceHealth['logger_alive']);
        $this->assertSame('', $snapshot->sourceHealth['reason']);
    }

    public function testParseToSnapshot_LoggerOnlyPayload_SensorDeadButSnapshotValid(): void
    {
        $snapshot = AmbientAdapter::parseToSnapshot($this->payload([
            'dateutc' => 1793967300000,
            'tempinf' => 52.9,
            'humidityin' => 99,
            'baromrelin' => 29.24,
            // No outdoor fields: OR81 after the outdoor array went silent.
        ]));
        $this->assertNotNull($snapshot);
        $this->assertTrue($snapshot->isValid);
        $this->assertSame('ambient', $snapshot->source);
        $this->assertFalse($snapshot->sourceHealth['sensor_alive']);
        $this->assertTrue($snapshot->sourceHealth['logger_alive']);
        $this->assertSame('sensor_silent', $snapshot->sourceHealth['reason']);
    }

    public function testParseToSnapshot_WindOnlyPayload_SensorAlive(): void
    {
        $snapshot = AmbientAdapter::parseToSnapshot($this->payload([
            'dateutc' => 1793967300000,
            'winddir' => 90,
            'windspeedmph' => 5,
            'windgustmph' => 7,
            'tempinf' => 62.0,
        ]));
        $this->assertTrue($snapshot->sourceHealth['sensor_alive']);
        $this->assertSame('', $snapshot->sourceHealth['reason']);
    }

    public function testParseToSnapshot_DewpointOnlyPayload_SensorAlive(): void
    {
        $snapshot = AmbientAdapter::parseToSnapshot($this->payload([
            'dateutc' => 1793967300000,
            'dewPoint' => 41.0,
            'tempinf' => 62.0,
        ]));
        $this->assertTrue($snapshot->sourceHealth['sensor_alive']);
        $this->assertTrue($snapshot->sourceHealth['logger_alive']);
        $this->assertSame('', $snapshot->sourceHealth['reason']);
    }

    public function testParseToSnapshot_CalmStationTempPresent_SensorAlive(): void
    {
        $snapshot = AmbientAdapter::parseToSnapshot($this->payload([
            'dateutc' => 1793967300000,
            'tempf' => 50.0,
            'humidity' => 0,
            'windspeedmph' => 0,
            'windgustmph' => 0,
            'tempinf' => 55.0,
        ]));
        $this->assertTrue($snapshot->sourceHealth['sensor_alive']);
        $this->assertSame('', $snapshot->sourceHealth['reason']);
    }

    public function testParseToSnapshot_RainPositivePayload_SensorAlive(): void
    {
        $snapshot = AmbientAdapter::parseToSnapshot($this->payload([
            'dateutc' => 1793967300000,
            'dailyrainin' => 0.12,
            'tempinf' => 62.0,
        ]));
        $this->assertTrue($snapshot->sourceHealth['sensor_alive']);
        $this->assertSame('', $snapshot->sourceHealth['reason']);
    }

    public function testParseToSnapshot_BothSilent_RainOnlyPayload_ReasonStationSilent(): void
    {
        $snapshot = AmbientAdapter::parseToSnapshot($this->payload([
            'dateutc' => 1793967300000,
            'dailyrainin' => 0,
            'monthlyrainin' => 0.02,
        ]));
        $this->assertNotNull($snapshot);
        $this->assertTrue($snapshot->isValid);
        $this->assertFalse($snapshot->sourceHealth['sensor_alive']);
        $this->assertFalse($snapshot->sourceHealth['logger_alive']);
        $this->assertSame('station_silent', $snapshot->sourceHealth['reason']);
    }

    public function testParseResponse_LoggerOnly_PreservesIndoorPressureOnly(): void
    {
        $parsed = parseAmbientResponse($this->payload([
            'dateutc' => 1793967300000,
            'tempinf' => 52.9,
            'humidityin' => 99,
            'baromrelin' => 29.24,
        ]));
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['temperature']);
        $this->assertSame(29.24, $parsed['pressure']);
        $this->assertFalse($parsed['_sensor_alive']);
        $this->assertTrue($parsed['_logger_alive']);
    }

    public function testParseResponse_BarometerAlone_DoesNotCountAsLogger(): void
    {
        $parsed = parseAmbientResponse($this->payload([
            'dateutc' => 1793967300000,
            'baromrelin' => 29.24,
            'baromabsin' => 30.06,
        ]));
        $this->assertFalse($parsed['_sensor_alive']);
        $this->assertFalse($parsed['_logger_alive']);
    }

    public function testParseResponse_RepeatingTailConversions_RoundsToOneDecimal(): void
    {
        // 72.35F -> 22.4166...C and 41.3F -> 5.1666...C, the /9 tails #524 is
        // about. The adapter rounds temperature and dewpoint to one decimal at
        // the boundary; without the rounding these assertions fail at 1e-9.
        $parsed = parseAmbientResponse($this->payload([
            'dateutc' => 1793967300000,
            'tempf' => 72.35,
            'dewPoint' => 41.3,
        ]));
        $this->assertIsArray($parsed);
        $this->assertEqualsWithDelta(22.4, $parsed['temperature'], 1e-9);
        $this->assertEqualsWithDelta(5.2, $parsed['dewpoint'], 1e-9);
    }
}
