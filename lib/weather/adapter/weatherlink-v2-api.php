<?php
/**
 * WeatherLink v2 API Adapter
 * 
 * Handles fetching and parsing weather data from WeatherLink v2 API.
 * Supports: WeatherLink Live, WeatherLink Console, EnviroMonitor, WeatherLinkIP,
 *           Vantage Connect, and other Davis devices using the v2 sensor catalog
 *           data structures.
 * 
 * API documentation: https://weatherlink.github.io/v2-api/
 * 
 * Authentication: API Key (query param) + API Secret (HMAC signature)
 * Required config: api_key, api_secret, station_id
 */

require_once __DIR__ . '/../../constants.php';
require_once __DIR__ . '/../../test-mocks.php';
require_once __DIR__ . '/../../logger.php';
require_once __DIR__ . '/../../units.php';
require_once __DIR__ . '/../data/WeatherReading.php';
require_once __DIR__ . '/../data/WindGroup.php';
require_once __DIR__ . '/../data/WeatherSnapshot.php';

use AviationWX\Weather\Data\WeatherReading;
use AviationWX\Weather\Data\WindGroup;
use AviationWX\Weather\Data\WeatherSnapshot;

/**
 * WeatherLink v2 API Adapter Class
 * 
 * Davis Instruments WeatherLink stations provide real-time weather data.
 * The v2 API supports all modern Davis devices connected to WeatherLink.com.
 * 
 * Supports two wire shapes in the v2 API:
 * - Nested field object (WeatherLink Live): fields in data[0].data, like temp, hum, wind_speed_last
 * - Flat field object (WeatherLinkIP/Vantage Connect): fields directly in data[0], like temp_out, hum_out, wind_speed
 */
class WeatherLinkV2Adapter {
    
    /** Fields this adapter can provide */
    public const FIELDS_PROVIDED = [
        'temperature',
        'dewpoint',
        'humidity',
        'pressure',
        'wind_speed',
        'wind_direction',
        'gust_speed',
        'precip_accum',
    ];

    /**
     * Data structure types that carry Integrated Sensor Suite current conditions.
     * From the WeatherLink v2 data structure types table: 1/2 WeatherLinkIP and
     * Vantage Connect current, 6 EnviroMonitor ISS current, 10 WeatherLink Live
     * ISS current, 23 WeatherLink Console ISS current. Health (14/15/18/27),
     * barometer (12), and AirLink (16) rows are not sensor measurements.
     */
    public const ISS_CURRENT_STRUCTURES = [1, 2, 6, 10, 23];
    
    /** Typical update frequency in seconds */
    public const UPDATE_FREQUENCY = 60;
    
    /** Max acceptable age before data is stale (5 minutes) */
    public const MAX_ACCEPTABLE_AGE = 300;
    
    /** Source type identifier */
    public const SOURCE_TYPE = 'weatherlink_v2';
    
    /**
     * Get fields this adapter can provide
     */
    public static function getFieldsProvided(): array {
        return self::FIELDS_PROVIDED;
    }
    
    /**
     * Get typical update frequency in seconds
     */
    public static function getTypicalUpdateFrequency(): int {
        return self::UPDATE_FREQUENCY;
    }
    
    /**
     * Get maximum acceptable age before data is stale
     */
    public static function getMaxAcceptableAge(): int {
        return self::MAX_ACCEPTABLE_AGE;
    }
    
    /**
     * Get source type identifier
     */
    public static function getSourceType(): string {
        return self::SOURCE_TYPE;
    }
    
    /**
     * Check if this adapter provides a specific field
     */
    public static function providesField(string $fieldName): bool {
        return in_array($fieldName, self::FIELDS_PROVIDED, true);
    }
    
    /**
     * Build the API URL for fetching data
     * 
     * WeatherLink v2 API uses HMAC-SHA256 signature for authentication.
     * Signature is computed over: api-key{key}station-id{id}t{timestamp}
     * 
     * @param array $config Source configuration (api_key, api_secret, station_id)
     * @return string|null API URL or null if config is invalid
     */
    public static function buildUrl(array $config): ?string {
        if (!isset($config['api_key']) || !isset($config['api_secret']) || !isset($config['station_id'])) {
            return null;
        }
        $timestamp = time();
        $stationId = $config['station_id'];
        
        // Signature string must include station-id for /current endpoint
        $signatureString = "api-key{$config['api_key']}station-id{$stationId}t{$timestamp}";
        $signature = hash_hmac('sha256', $signatureString, $config['api_secret']);
        
        return "https://api.weatherlink.com/v2/current/{$stationId}?api-key={$config['api_key']}&t={$timestamp}&api-signature={$signature}";
    }
    
    /**
     * Get headers required for API request
     * 
     * @param array $config Source configuration
     * @return array Headers array
     */
    public static function getHeaders(array $config): array {
        return [
            'Accept: application/json',
        ];
    }
    
    /**
     * Parse API response into a WeatherSnapshot
     * 
     * Units returned:
     * - Temperature/Dewpoint: Celsius (converted from F)
     * - Humidity: Percent
     * - Pressure: inHg
     * - Precipitation: inches
     * - Wind: knots (converted from mph)
     */
    public static function parseToSnapshot(string $response, array $config = []): ?WeatherSnapshot {
        $parsed = self::parseResponse($response);
        if ($parsed === null) {
            return WeatherSnapshot::empty(self::SOURCE_TYPE);
        }
        
        $obsTime = $parsed['obs_time'] ?? time();
        $source = self::SOURCE_TYPE;
        
        $hasCompleteWind = $parsed['wind_speed'] !== null && $parsed['wind_direction'] !== null;
        
        // Sensor/logger split (issue #455): a gateway health row or an indoor
        // barometer row proves the logger half uploaded, but only ISS outdoor
        // measurements prove the sensor half is alive. The snapshot stays valid
        // either way; the shared surfacing PR renders the degraded state.
        $sensorAlive = $parsed['_sensor_alive'] ?? false;
        $loggerAlive = $parsed['_logger_alive'] ?? false;
        $sourceHealth = [
            'sensor_alive' => $sensorAlive,
            'logger_alive' => $loggerAlive,
            'reason' => $sensorAlive ? '' : ($loggerAlive ? 'sensor_silent' : 'station_silent'),
        ];

        return new WeatherSnapshot(
            source: $source,
            fetchTime: time(),
            temperature: WeatherReading::celsius($parsed['temperature'], $source, $obsTime),
            dewpoint: WeatherReading::celsius($parsed['dewpoint'], $source, $obsTime),
            humidity: WeatherReading::percent($parsed['humidity'], $source, $obsTime),
            pressure: WeatherReading::inHg($parsed['pressure'], $source, $obsTime),
            precipAccum: WeatherReading::inches($parsed['precip_accum'], $source, $obsTime),
            wind: $hasCompleteWind
                ? WindGroup::from(
                    $parsed['wind_speed'],
                    $parsed['wind_direction'],
                    $parsed['gust_speed'],
                    $source,
                    $obsTime
                )
                : WindGroup::empty(),
            visibility: WeatherReading::null($source),
            ceiling: WeatherReading::null($source),
            cloudCover: WeatherReading::null($source),
            isValid: true,
            sourceHealth: $sourceHealth
        );
    }
    
    /**
     * Parse WeatherLink v2 API response
     * 
     * Handles the two wire shapes the v2 API returns:
     * - Nested data object (WeatherLink Live): fields in data[0].data, like temp, hum, wind_speed_last
     * - Flat structure (WeatherLinkIP/Vantage Connect): fields directly in data[0], like temp_out, hum_out, wind_speed
     * 
     * @param string|null $response JSON response from WeatherLink v2 API
     * @return array|null Weather data array with standard keys, or null on parse error
     */
    public static function parseResponse(?string $response): ?array {
        if ($response === null || $response === '') {
            return null;
        }
        $data = json_decode($response, true);
        
        if ($data === null || !is_array($data)) {
            return null;
        }
        
        if (!isset($data['sensors']) || !is_array($data['sensors'])) {
            return null;
        }
        
        $result = [
            'temperature' => null,
            'humidity' => null,
            'pressure' => null,
            'wind_speed' => null,
            'wind_direction' => null,
            'gust_speed' => null,
            'precip_accum' => null,
            'dewpoint' => null,
            'visibility' => null,
            'ceiling' => null,
            'temp_high' => null,
            'temp_low' => null,
            'peak_gust' => null,
            'obs_time' => null,
        ];
        
        $latestTimestamp = null;
        $sensorAlive = false;
        $loggerAlive = false;
        
        foreach ($data['sensors'] as $sensor) {
            if (!isset($sensor['data']) || !is_array($sensor['data']) || empty($sensor['data'])) {
                continue;
            }
            
            $sensorData = $sensor['data'][0];
            
            // WLL shape: fields nested under data[0].data; WLIP shape: fields directly in data[0]
            $dataFields = isset($sensorData['data']) && is_array($sensorData['data']) 
                ? $sensorData['data'] 
                : $sensorData;
            
            // Extract timestamp
            if (isset($sensorData['ts']) && is_numeric($sensorData['ts'])) {
                $timestamp = (int)$sensorData['ts'];
                if ($latestTimestamp === null || $timestamp > $latestTimestamp) {
                    $latestTimestamp = $timestamp;
                }
                // Any row with a timestamp proves the logger half uploaded.
                $loggerAlive = true;
            }
            
            // Sensor/logger split (issue #455): only ISS current-condition rows with
            // outdoor measurements prove the sensor half is alive. AirLink,
            // barometer, and health rows must not stand in for the ISS. When the
            // API omits data_structure_type (legacy shapes), let field presence
            // on the row decide instead of assuming a non-ISS sensor.
            $structureType = $sensor['data_structure_type'] ?? null;
            $issCandidate = $structureType === null
                || in_array((int) $structureType, self::ISS_CURRENT_STRUCTURES, true);

            // Temperature (Fahrenheit → Celsius)
            // WLL shape: temp; WLIP shape: temp_out
            $tempF = self::getFirstNumeric($dataFields, ['temp', 'temp_out']);
            if ($tempF !== null) {
                $result['temperature'] = round(fahrenheitToCelsius($tempF), 1);
                if ($issCandidate) {
                    $sensorAlive = true;
                }
            }
            
            // Humidity (percentage)
            // WLL shape: hum; WLIP shape: hum_out
            $humidity = self::getFirstNumeric($dataFields, ['hum', 'hum_out']);
            if ($humidity !== null) {
                $result['humidity'] = $humidity;
                if ($issCandidate) {
                    $sensorAlive = true;
                }
            }
            
            // Dewpoint (Fahrenheit → Celsius)
            // Outdoor dewpoint on an ISS row proves the sensor half,
            // like temp and humidity.
            $dewpointF = self::getFirstNumeric($dataFields, ['dew_point', 'dewpoint']);
            if ($dewpointF !== null) {
                $result['dewpoint'] = round(fahrenheitToCelsius($dewpointF), 1);
                if ($issCandidate) {
                    $sensorAlive = true;
                }
            }
            
            // Pressure (inHg)
            // Not a sensor signal: on some stations the barometer lives in
            // the console, so a pressure reading cannot prove the outdoor
            // sensor is reporting. Same exclusion as Ambient baromrelin.
            $pressure = self::getFirstNumeric($dataFields, ['bar_sea_level', 'bar']);
            if ($pressure !== null) {
                $result['pressure'] = $pressure;
            }
            
            // Wind speed (mph → knots)
            // WLL shape: wind_speed_last, wind_speed_avg_last_1_min, wind_speed_avg_last_10_min
            // WLIP shape: wind_speed, wind_speed_10_min_avg
            $windMph = self::getFirstNumeric($dataFields, [
                'wind_speed_last',
                'wind_speed_avg_last_1_min', 
                'wind_speed_avg_last_10_min',
                'wind_speed',
                'wind_speed_10_min_avg'
            ]);
            if ($windMph !== null) {
                $result['wind_speed'] = (int)round(mphToKnots($windMph));
                if ($issCandidate) {
                    $sensorAlive = true;
                }
            }
            
            // Wind direction (degrees)
            // WLL shape: wind_dir_last, wind_dir_scalar_avg_last_1_min, wind_dir_scalar_avg_last_10_min
            // WLIP shape: wind_dir
            $windDir = self::getFirstNumeric($dataFields, [
                'wind_dir_last',
                'wind_dir_scalar_avg_last_1_min',
                'wind_dir_scalar_avg_last_10_min',
                'wind_dir'
            ]);
            if ($windDir !== null) {
                $result['wind_direction'] = (int)round($windDir);
                if ($issCandidate) {
                    $sensorAlive = true;
                }
            }
            
            // Wind gust (mph → knots)
            // WLL shape: wind_speed_hi_last_2_min, wind_speed_hi_last_10_min
            // WLIP shape: wind_gust_10_min
            $gustMph = self::getFirstNumeric($dataFields, [
                'wind_speed_hi_last_2_min',
                'wind_speed_hi_last_10_min',
                'wind_gust_10_min'
            ]);
            if ($gustMph !== null) {
                $gustKts = (int)round(mphToKnots($gustMph));
                $result['gust_speed'] = $gustKts;
                $result['peak_gust'] = $gustKts;
                if ($issCandidate) {
                    // Gust comes from the anemometer, the same array as
                    // wind speed, so an ISS gust proves the sensor half.
                    $sensorAlive = true;
                }
            }
            
            // Precipitation (inches)
            // WLL shape: rainfall_daily_in, rainfall_daily_mm (convert)
            // WLIP shape: rain_day_in, rain_day_mm (convert)
            $precipIn = self::getFirstNumeric($dataFields, ['rainfall_daily_in', 'rain_day_in']);
            if ($precipIn !== null) {
                $result['precip_accum'] = $precipIn;
                if ($issCandidate) {
                    $sensorAlive = true;
                }
            } else {
                $precipMm = self::getFirstNumeric($dataFields, ['rainfall_daily_mm', 'rain_day_mm']);
                if ($precipMm !== null) {
                    $result['precip_accum'] = mmToInches((float) $precipMm);
                    if ($issCandidate) {
                        $sensorAlive = true;
                    }
                }
            }
        }
        
        if ($latestTimestamp !== null) {
            $result['obs_time'] = $latestTimestamp;
        }
        
        // Default precip to 0 if sensor didn't report (0 = no precip, null = sensor failure)
        if ($result['precip_accum'] === null) {
            $result['precip_accum'] = 0;
        }
        
        $result['_sensor_alive'] = $sensorAlive;
        $result['_logger_alive'] = $loggerAlive;

        return $result;
    }
    
    /**
     * Get first numeric value from dataFields matching any of the given keys
     * 
     * @param array $dataFields Data fields from API response
     * @param array $keys Field names to check in priority order
     * @return float|null First found numeric value, or null if none found
     */
    private static function getFirstNumeric(array $dataFields, array $keys): ?float {
        foreach ($keys as $key) {
            if (isset($dataFields[$key]) && is_numeric($dataFields[$key])) {
                return (float)$dataFields[$key];
            }
        }
        return null;
    }
}

// =============================================================================
// LEGACY FUNCTION ALIASES (for backward compatibility)
// =============================================================================

if (!class_exists('WeatherLinkAdapter')) {
    class_alias('WeatherLinkV2Adapter', 'WeatherLinkAdapter');
}

/**
 * Legacy function: Parse WeatherLink v2 API response
 * @deprecated Use WeatherLinkV2Adapter::parseResponse() instead
 */
function parseWeatherLinkResponse(?string $response): ?array {
    return WeatherLinkV2Adapter::parseResponse($response);
}

/**
 * Legacy function: Fetch weather from WeatherLink v2 API
 * @deprecated Use WeatherLinkV2Adapter with UnifiedFetcher instead
 */
function fetchWeatherLinkWeather($source): ?array {
    if (!is_array($source) || !isset($source['api_key']) || !isset($source['api_secret']) || !isset($source['station_id'])) {
        return null;
    }
    
    $url = WeatherLinkV2Adapter::buildUrl($source);
    if ($url === null) {
        return null;
    }
    
    // Check for mock response in test mode
    $mockResponse = getMockHttpResponse($url);
    if ($mockResponse !== null) {
        return WeatherLinkV2Adapter::parseResponse($mockResponse);
    }
    
    // Use curl for proper header support
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => CURL_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => CURL_TIMEOUT,
        CURLOPT_HTTPHEADER => WeatherLinkV2Adapter::getHeaders($source),
        CURLOPT_USERAGENT => 'AviationWX/1.0',
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    
    if ($response === false || !empty($error) || $httpCode !== 200) {
        aviationwx_log('warning', 'WeatherLink v2 API fetch failed', [
            'http_code' => $httpCode,
            'error' => $error,
            'response_length' => $response ? strlen($response) : 0
        ], 'app');
        return null;
    }
    
    return WeatherLinkV2Adapter::parseResponse($response);
}

