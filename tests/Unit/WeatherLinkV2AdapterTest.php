<?php
/**
 * WeatherLink v2 adapter tests (safety-critical path, issue #455).
 *
 * Covers the sensor/logger split: an ISS current-condition row with outdoor
 * measurements marks the sensor alive, partial ISS rows (gust-only,
 * dewpoint-only) still prove the sensor, while health, barometer, and AirLink
 * rows prove only the logger half. Also covers the legacy wire shape that omits
 * data_structure_type.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/weather/adapter/weatherlink-v2-api.php';

class WeatherLinkV2AdapterTest extends TestCase
{
    private function issPayload(array $fields, bool $withStructureType = true, int $structureType = 10): string
    {
        $sensor = ['lsid' => 5271270, 'data' => [[
            'ts' => 1796073300,
            'data' => $fields,
        ]]];
        if ($withStructureType) {
            $sensor['data_structure_type'] = $structureType;
        }
        return json_encode(['station_id' => 374964, 'sensors' => [$sensor]], JSON_THROW_ON_ERROR);
    }

    public function testParseToSnapshot_FullIssPayload_SensorAndLoggerAlive(): void
    {
        $snap = WeatherLinkV2Adapter::parseToSnapshot($this->issPayload([
            'temp' => 42.8,
            'hum' => 93,
            'wind_speed_last' => 5.0,
            'wind_dir_last' => 89,
            'wind_speed_hi_last_2_min' => 7.0,
            'rainfall_daily_in' => 0.47,
        ]));
        $this->assertNotNull($snap);
        $this->assertTrue($snap->isValid);
        $this->assertSame('weatherlink_v2', $snap->source);
        $this->assertTrue($snap->sourceHealth['sensor_alive']);
        $this->assertTrue($snap->sourceHealth['logger_alive']);
        $this->assertSame('', $snap->sourceHealth['reason']);
    }

    public function testParseToSnapshot_HealthAndBarometerOnly_SensorSilent(): void
    {
        $response = json_encode([
            'station_id' => 374964,
            'sensors' => [
                [
                    'lsid' => 546849,
                    'sensor_type' => 504,
                    'data_structure_type' => 15, // WeatherLink Live health
                    'data' => [['ts' => 1796073300, 'data' => ['battery_voltage' => 4540, 'uptime' => 86400]]],
                ],
                [
                    'lsid' => 546850,
                    'sensor_type' => 242,
                    'data_structure_type' => 12, // non-ISS current (barometer)
                    'data' => [['ts' => 1796073310, 'data' => ['bar_sea_level' => 30.08]]],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $snap = WeatherLinkV2Adapter::parseToSnapshot($response);
        $this->assertNotNull($snap);
        $this->assertTrue($snap->isValid);
        $this->assertFalse($snap->sourceHealth['sensor_alive']);
        $this->assertTrue($snap->sourceHealth['logger_alive']);
        $this->assertSame('sensor_silent', $snap->sourceHealth['reason']);
    }

    public function testParseToSnapshot_AirLinkTempDoesNotCountAsSensor(): void
    {
        $response = json_encode([
            'station_id' => 374964,
            'sensors' => [
                // AirLink current conditions carries its own temp/hum; it is not the ISS.
                [
                    'lsid' => 546856,
                    'sensor_type' => 323,
                    'data_structure_type' => 16,
                    'data' => [['ts' => 1796073300, 'data' => ['temp' => 70.0, 'hum' => 50.0, 'pm_2p5' => 3.1]]],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $snap = WeatherLinkV2Adapter::parseToSnapshot($response);
        $this->assertNotNull($snap);
        $this->assertTrue($snap->isValid);
        $this->assertFalse($snap->sourceHealth['sensor_alive']);
        $this->assertTrue($snap->sourceHealth['logger_alive']);
        $this->assertSame('sensor_silent', $snap->sourceHealth['reason']);
    }

    public function testParseToSnapshot_LegacyWireShapeWithoutStructureType_FieldPresenceDecides(): void
    {
        $snap = WeatherLinkV2Adapter::parseToSnapshot($this->issPayload([
            'temp' => 42.8,
            'hum' => 93,
            'wind_speed_last' => 5.0,
            'wind_dir_last' => 89,
        ], false));
        $this->assertNotNull($snap);
        $this->assertTrue($snap->sourceHealth['sensor_alive']);
        $this->assertTrue($snap->sourceHealth['logger_alive']);
    }

    public function testParseToSnapshot_ConsoleIssStructure23_SensorAlive(): void
    {
        $snap = WeatherLinkV2Adapter::parseToSnapshot($this->issPayload([
            'temp' => 40.0,
            'wind_speed_last' => 3.0,
            'wind_dir_last' => 180,
        ], true, 23));
        $this->assertTrue($snap->sourceHealth['sensor_alive']);
        $this->assertSame('', $snap->sourceHealth['reason']);
    }

    public function testParseResponse_IssStructure10_ReturnsHealthFlags(): void
    {
        $parsed = WeatherLinkV2Adapter::parseResponse($this->issPayload([
            'temp' => 42.8,
            'hum' => 93,
        ]));
        $this->assertTrue($parsed['_sensor_alive']);
        $this->assertTrue($parsed['_logger_alive']);
    }

    public function testParseToSnapshot_NoTimestampRows_StationSilent(): void
    {
        $response = json_encode([
            'station_id' => 374964,
            'sensors' => [
                [
                    'lsid' => 546849,
                    'sensor_type' => 504,
                    'data_structure_type' => 15,
                    'data' => [['data' => ['battery_voltage' => 4540]]],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $snap = WeatherLinkV2Adapter::parseToSnapshot($response);
        $this->assertNotNull($snap);
        $this->assertFalse($snap->sourceHealth['sensor_alive']);
        $this->assertFalse($snap->sourceHealth['logger_alive']);
        $this->assertSame('station_silent', $snap->sourceHealth['reason']);
    }

    public function testParseToSnapshot_FlatWlipStructure2_SensorAlive(): void
    {
        // WLIP/Vantage Connect wire shape: fields directly in data[0], no nested data.
        $response = json_encode([
            'station_id' => 374964,
            'sensors' => [[
                'lsid' => 12345,
                'data_structure_type' => 2,
                'data' => [[
                    'ts' => 1796073300,
                    'temp_out' => 40.0,
                    'hum_out' => 60.0,
                    'wind_speed' => 5.0,
                    'wind_dir' => 180,
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $snap = WeatherLinkV2Adapter::parseToSnapshot($response);
        $this->assertNotNull($snap);
        $this->assertTrue($snap->isValid);
        $this->assertTrue($snap->sourceHealth['sensor_alive']);
        $this->assertTrue($snap->sourceHealth['logger_alive']);
        $this->assertSame('', $snap->sourceHealth['reason']);
    }

    public function testParseToSnapshot_WindOnlyIssRow_SensorAlive(): void
    {
        $snap = WeatherLinkV2Adapter::parseToSnapshot($this->issPayload([
            'wind_speed_last' => 5.0,
            'wind_dir_last' => 89,
        ]));
        $this->assertTrue($snap->sourceHealth['sensor_alive']);
        $this->assertSame('', $snap->sourceHealth['reason']);
    }

    public function testParseToSnapshot_GustOnlyIssRow_SensorAlive(): void
    {
        $snap = WeatherLinkV2Adapter::parseToSnapshot($this->issPayload([
            'wind_speed_hi_last_2_min' => 7.0,
        ]));
        $this->assertTrue($snap->sourceHealth['sensor_alive']);
        $this->assertSame('', $snap->sourceHealth['reason']);
    }

    public function testParseToSnapshot_DewpointOnlyIssRow_SensorAlive(): void
    {
        $snap = WeatherLinkV2Adapter::parseToSnapshot($this->issPayload([
            'dew_point' => 40.3,
        ]));
        $this->assertTrue($snap->sourceHealth['sensor_alive']);
        $this->assertSame('', $snap->sourceHealth['reason']);
    }
}
