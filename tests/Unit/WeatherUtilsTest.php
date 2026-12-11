<?php
/**
 * Unit Tests for Weather Utility Functions
 * 
 * Tests utility functions for weather-related operations, including sentinel value helpers
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/weather/utils.php';
require_once __DIR__ . '/../../lib/constants.php';

class WeatherUtilsTest extends TestCase
{
    /**
     * Test isUnlimitedVisibility with sentinel value
     */
    public function testIsUnlimitedVisibility_WithSentinelValue_ReturnsTrue()
    {
        $result = isUnlimitedVisibility(UNLIMITED_VISIBILITY_SM);
        $this->assertTrue($result, 'Sentinel value should return true');
    }
    
    /**
     * Test isUnlimitedVisibility with normal value
     */
    public function testIsUnlimitedVisibility_WithNormalValue_ReturnsFalse()
    {
        $result = isUnlimitedVisibility(10.0);
        $this->assertFalse($result, 'Normal visibility value should return false');
    }
    
    /**
     * Test isUnlimitedVisibility with null
     */
    public function testIsUnlimitedVisibility_WithNull_ReturnsFalse()
    {
        $result = isUnlimitedVisibility(null);
        $this->assertFalse($result, 'Null should return false (null = failed, not unlimited)');
    }
    
    /**
     * Test isUnlimitedVisibility with zero
     */
    public function testIsUnlimitedVisibility_WithZero_ReturnsFalse()
    {
        $result = isUnlimitedVisibility(0.0);
        $this->assertFalse($result, 'Zero should return false');
    }
    
    /**
     * Test isUnlimitedCeiling with sentinel value
     */
    public function testIsUnlimitedCeiling_WithSentinelValue_ReturnsTrue()
    {
        $result = isUnlimitedCeiling(UNLIMITED_CEILING_FT);
        $this->assertTrue($result, 'Sentinel value should return true');
    }
    
    /**
     * Test isUnlimitedCeiling with normal value
     */
    public function testIsUnlimitedCeiling_WithNormalValue_ReturnsFalse()
    {
        $result = isUnlimitedCeiling(5000);
        $this->assertFalse($result, 'Normal ceiling value should return false');
    }
    
    /**
     * Test isUnlimitedCeiling with null
     */
    public function testIsUnlimitedCeiling_WithNull_ReturnsFalse()
    {
        $result = isUnlimitedCeiling(null);
        $this->assertFalse($result, 'Null should return false (null = failed, not unlimited)');
    }
    
    /**
     * Test isUnlimitedCeiling with zero
     */
    public function testIsUnlimitedCeiling_WithZero_ReturnsFalse()
    {
        $result = isUnlimitedCeiling(0);
        $this->assertFalse($result, 'Zero should return false');
    }
    
    /**
     * Test that sentinel values are distinct from normal values
     */
    public function testSentinelValues_AreDistinctFromNormalValues()
    {
        // Test visibility
        $normalVisibility = 10.0;
        $this->assertNotEquals(UNLIMITED_VISIBILITY_SM, $normalVisibility, 'Sentinel visibility should be distinct from normal values');
        $this->assertTrue(isUnlimitedVisibility(UNLIMITED_VISIBILITY_SM), 'Sentinel should be recognized as unlimited');
        $this->assertFalse(isUnlimitedVisibility($normalVisibility), 'Normal value should not be recognized as unlimited');
        
        // Test ceiling
        $normalCeiling = 5000;
        $this->assertNotEquals(UNLIMITED_CEILING_FT, $normalCeiling, 'Sentinel ceiling should be distinct from normal values');
        $this->assertTrue(isUnlimitedCeiling(UNLIMITED_CEILING_FT), 'Sentinel should be recognized as unlimited');
        $this->assertFalse(isUnlimitedCeiling($normalCeiling), 'Normal value should not be recognized as unlimited');
    }

    /**
     * getWeatherSourceDisplayName without stationId returns base name
     */
    public function testGetWeatherSourceDisplayName_WithoutStationId_ReturnsBaseName(): void
    {
        $this->assertEquals('NOAA Aviation Weather', getWeatherSourceDisplayName('metar'));
        $this->assertEquals('Tempest Weather', getWeatherSourceDisplayName('tempest'));
        $this->assertEquals('Nav Canada Weather', getWeatherSourceDisplayName('swob_auto'));
    }

    /**
     * getWeatherSourceDisplayName with stationId returns "Source Name (ICAO)" format
     */
    public function testGetWeatherSourceDisplayName_WithStationId_ReturnsIcaoFormat(): void
    {
        $this->assertEquals('NOAA Aviation Weather (KSPB)', getWeatherSourceDisplayName('metar', 'KSPB'));
        $this->assertEquals('NOAA Aviation Weather (CYYZ)', getWeatherSourceDisplayName('metar', 'cyyz'));
        $this->assertEquals('Nav Canada Weather (CYAV)', getWeatherSourceDisplayName('swob_auto', 'CYAV'));
        $this->assertEquals('NWS ASOS (KSPB)', getWeatherSourceDisplayName('nws', 'KSPB'));
    }

    /**
     * getWeatherSourceDisplayName with empty stationId returns base name
     */
    public function testGetWeatherSourceDisplayName_WithEmptyStationId_ReturnsBaseName(): void
    {
        $this->assertEquals('NOAA Aviation Weather', getWeatherSourceDisplayName('metar', ''));
        $this->assertEquals('NOAA Aviation Weather', getWeatherSourceDisplayName('metar', null));
    }

    /**
     * getWeatherSourceInfo returns Nav Canada for swob sources
     */
    public function testGetWeatherSourceInfo_SwobSources_ReturnsNavCanada(): void
    {
        $swobAuto = getWeatherSourceInfo('swob_auto');
        $this->assertNotNull($swobAuto);
        $this->assertEquals('Nav Canada Weather', $swobAuto['name']);
        $this->assertEquals('https://www.navcanada.ca/', $swobAuto['url']);

        $swobMan = getWeatherSourceInfo('swob_man');
        $this->assertNotNull($swobMan);
        $this->assertEquals('Nav Canada Weather', $swobMan['name']);
    }

    /**
     * getWeatherSourceInfo returns bridge display info for cache-backed bridge types
     */
    public function testGetWeatherSourceInfo_TempestUdp_ReturnsBridgeDisplayInfo(): void
    {
        $info = getWeatherSourceInfo('tempest_udp');
        $this->assertNotNull($info);
        $this->assertEquals('WeatherFlow Tempest (Bridge)', $info['name']);
        $this->assertEquals('https://tempestwx.com', $info['url']);
    }

    public function testGetWeatherSourceInfo_DavisWeatherlinkIp_ReturnsBridgeDisplayInfo(): void
    {
        $info = getWeatherSourceInfo('davis_weatherlink_ip');
        $this->assertNotNull($info);
        $this->assertEquals('Davis WeatherLinkIP (Bridge)', $info['name']);
        $this->assertEquals('https://weatherlink.com', $info['url']);
    }

    public function testGetWeatherSourceInfo_Mqtt_ReturnsBridgeDisplayInfo(): void
    {
        $info = getWeatherSourceInfo('mqtt');
        $this->assertNotNull($info);
        $this->assertEquals('MQTT (Bridge)', $info['name']);
        $this->assertNull($info['url']);
    }

    public function testAirportIsMetarOnly_TempestAndMetar_ReturnsFalse(): void
    {
        $airport = [
            'weather_sources' => [
                ['type' => 'tempest', 'station_id' => '123'],
                ['type' => 'metar', 'station_id' => 'KUAO'],
            ],
        ];

        $this->assertFalse(airportIsMetarOnly($airport));
    }

    public function testAirportIsMetarOnly_MetarSourcesOnly_ReturnsTrue(): void
    {
        $airport = [
            'weather_sources' => [
                ['type' => 'metar', 'station_id' => 'KUAO'],
            ],
        ];

        $this->assertTrue(airportIsMetarOnly($airport));
    }

    public function testAirportIsMetarOnly_EmptySources_ReturnsFalse(): void
    {
        $airport = ['weather_sources' => []];

        $this->assertFalse(airportIsMetarOnly($airport));
    }

    public function testAirportIsMetarOnly_MalformedSourceType_ReturnsFalse(): void
    {
        $airport = [
            'weather_sources' => [
                ['type' => 'metar', 'station_id' => 'KUAO'],
                ['type' => ''],
            ],
        ];

        $this->assertFalse(airportIsMetarOnly($airport));
    }

    public function testAirportIsMetarOnly_MissingSourceType_ReturnsFalse(): void
    {
        $airport = [
            'weather_sources' => [
                ['type' => 'metar', 'station_id' => 'KUAO'],
                ['station_id' => 'orphan'],
            ],
        ];

        $this->assertFalse(airportIsMetarOnly($airport));
    }
}

