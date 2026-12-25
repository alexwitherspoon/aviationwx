<?php
/**
 * AviationWX API Federation Adapter
 *
 * Shapes the public API request URL for another AviationWX instance and
 * parses its weather JSON into a WeatherSnapshot. UnifiedFetcher performs
 * the HTTP request itself. Enables federated architecture where
 * single-airport installations can become part of the larger AviationWX.org
 * network.
 *
 * The peer instance serves weather at GET /api/v1/airports/{id}/weather
 * inside a {"success": true, "meta": {...}, "weather": {...}} envelope.
 * Units follow the public API contract (getPublicApiWeatherUnits):
 * temperature celsius, wind knots, pressure inHg, visibility statute
 * miles, ceiling feet AGL, precipitation inches.
 *
 * Configuration example:
 * {
 *   "type": "aviationwx_api",
 *   "base_url": "https://weather.myairport.com",
 *   "airport_id": "KSPB"
 * }
 *
 * @package AviationWX\Weather\Adapter
 */

namespace AviationWX\Weather\Adapter;

use AviationWX\Weather\Data\WeatherReading;
use AviationWX\Weather\Data\WeatherSnapshot;
use AviationWX\Weather\Data\WindGroup;

require_once __DIR__ . '/../../constants.php';
require_once __DIR__ . '/../../logger.php';
require_once __DIR__ . '/../data/WeatherReading.php';
require_once __DIR__ . '/../data/WindGroup.php';
require_once __DIR__ . '/../data/WeatherSnapshot.php';

class AviationWXAPIAdapter {
    
    /** Fields the federated weather payload actually provides. */
    public const FIELDS_PROVIDED = [
        'temperature',
        'dewpoint',
        'humidity',
        'pressure',
        'wind_speed',
        'wind_direction',
        'gust_speed',
        'visibility',
        'ceiling',
        'cloud_cover',
        'precip_accum',
    ];
    
    /** Federated sources update as often as their own sources, typically 60s. */
    public const UPDATE_FREQUENCY = 60;
    
    /** Federated data older than this is stale; the peer may lag or be down. */
    public const MAX_ACCEPTABLE_AGE = 600;
    
    public const SOURCE_TYPE = 'aviationwx_api';
    
    /**
     * Get the fields this adapter can provide
     *
     * Only fields the peer's weather payload actually carries. The public
     * API has no AQI, UV, solar, feels-like, or raw METAR fields.
     */
    public static function getFieldsProvided(): array {
        return self::FIELDS_PROVIDED;
    }
    
    /**
     * Get typical update frequency
     *
     * Federated sources update as often as their underlying sources,
     * typically 60 seconds for real-time weather stations.
     */
    public static function getTypicalUpdateFrequency(): int {
        return self::UPDATE_FREQUENCY;
    }
    
    /**
     * Get maximum acceptable age
     *
     * Allow up to 10 minutes for federated data before considering stale.
     */
    public static function getMaxAcceptableAge(): int {
        return self::MAX_ACCEPTABLE_AGE;
    }
    
    /**
     * Get the source type identifier
     */
    public static function getSourceType(): string {
        return self::SOURCE_TYPE;
    }
    
    /**
     * Check if this source provides a specific field
     */
    public static function providesField(string $fieldName): bool {
        return in_array($fieldName, self::FIELDS_PROVIDED, true);
    }
    
    /**
     * Build the fetch URL for a federated airport's weather
     *
     * Route contract: api/v1/router.php serves
     * GET /airports/{id}/weather behind the /api/v1 prefix.
     *
     * @param array $config Source config with base_url and airport_id
     * @return string|null URL, or null when config cannot produce one
     */
    public static function buildUrl(array $config): ?string {
        $baseUrl = $config['base_url'] ?? null;
        if (!is_string($baseUrl) || $baseUrl === '') {
            \aviationwx_log('error', 'AviationWXAPIAdapter: Missing base_url in config');
            return null;
        }
        
        $airportId = $config['airport_id'] ?? null;
        if (!is_string($airportId) || $airportId === '') {
            \aviationwx_log('error', 'AviationWXAPIAdapter: Missing airport_id in config');
            return null;
        }
        
        // The route charset is [a-zA-Z0-9-]+; anything else builds a URL
        // that matches no route on the peer instance. The /D modifier pins
        // $ to the absolute end so a trailing newline cannot slip through.
        if (!preg_match('/^[a-zA-Z0-9-]+$/D', $airportId)) {
            \aviationwx_log('error', 'AviationWXAPIAdapter: Invalid airport_id format', [
                'airport_id' => $airportId,
                'expected' => 'alphanumeric and hyphen only',
            ]);
            return null;
        }
        
        $url = rtrim($baseUrl, '/') . "/api/v1/airports/{$airportId}/weather";

        // base_url can be a stub like "///" that trims away to nothing,
        // leaving a path-only URL with no host to fetch. Fail closed.
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            \aviationwx_log('error', 'AviationWXAPIAdapter: base_url has no host', [
                'base_url' => $baseUrl,
            ]);
            return null;
        }

        return $url;
    }
    
    /**
     * Parse the peer's public API response into a WeatherSnapshot
     *
     * Expected envelope: {"success": true, "meta": {...}, "weather": {...}}
     * as emitted by formatWeatherResponse() on the peer. Returns null on
     * anything unusable. Never throws: UnifiedFetcher has no try/catch and
     * an uncaught Error kills the fetch worker.
     */
    public static function parseResponse(string $response, array $config = []): ?WeatherSnapshot {
        $data = json_decode($response, true);
        
        if (!is_array($data) || ($data['success'] ?? null) !== true) {
            \aviationwx_log('error', 'AviationWXAPIAdapter: Invalid API response structure');
            return null;
        }
        
        if (!isset($data['weather']) || !is_array($data['weather'])) {
            \aviationwx_log('error', 'AviationWXAPIAdapter: Missing weather data in API response');
            return null;
        }
        
        $weather = $data['weather'];
        
        // Observation time drives the staleness guard. The peer emits it as
        // ISO 8601 (gmdate('c')); missing or unparseable means fail closed
        // rather than treat the data as fresh.
        $obsTimeRaw = $weather['observation_time'] ?? null;
        $obsTime = is_string($obsTimeRaw) ? strtotime($obsTimeRaw) : false;
        if ($obsTime === false) {
            \aviationwx_log('error', 'AviationWXAPIAdapter: Missing or invalid observation_time', [
                'observation_time' => $obsTimeRaw,
            ]);
            return null;
        }
        
        $age = time() - $obsTime;
        if ($age > self::MAX_ACCEPTABLE_AGE) {
            \aviationwx_log('warning', 'AviationWXAPIAdapter: Data too old', [
                'age_seconds' => $age,
                'max_age' => self::MAX_ACCEPTABLE_AGE,
            ]);
            return null;
        }
        
        $source = self::SOURCE_TYPE;
        
        $temperature = self::numericOrNull($weather['temperature'] ?? null);
        $dewpoint = self::numericOrNull($weather['dewpoint'] ?? null);
        $humidity = self::numericOrNull($weather['humidity'] ?? null);
        $pressure = self::numericOrNull($weather['pressure'] ?? null);
        $precipAccum = self::numericOrNull($weather['precip_accum'] ?? null);
        $visibility = self::numericOrNull($weather['visibility'] ?? null);
        $ceiling = self::numericOrNull($weather['ceiling'] ?? null);
        
        $windSpeed = self::numericOrNull($weather['wind_speed'] ?? null);
        $gustSpeed = self::numericOrNull($weather['gust_speed'] ?? null);
        
        // Wind direction: the internal standard is true north. The API
        // sends {true_north, magnetic_north, variable}; VRB nulls both
        // headings and sets variable=true.
        $windDirectionRaw = $weather['wind_direction'] ?? null;
        $windDirection = null;
        if (is_array($windDirectionRaw) && ($windDirectionRaw['variable'] ?? false) !== true) {
            $candidate = $windDirectionRaw['true_north'] ?? null;
            if (is_numeric($candidate) && $candidate >= 0 && $candidate <= 360) {
                $windDirection = $candidate;
            }
        }
        
        // Nothing core to aggregate: fail closed rather than report a
        // healthy source that carries no temperature and no wind.
        if ($temperature === null && $windSpeed === null && $windDirection === null) {
            \aviationwx_log('warning', 'AviationWXAPIAdapter: Weather payload has no temperature or wind');
            return null;
        }
        
        $cloudCoverRaw = $weather['cloud_cover'] ?? null;
        
        return new WeatherSnapshot(
            source: $source,
            fetchTime: time(),
            temperature: WeatherReading::celsius($temperature, $source, $obsTime),
            dewpoint: WeatherReading::celsius($dewpoint, $source, $obsTime),
            humidity: WeatherReading::percent($humidity, $source, $obsTime),
            pressure: WeatherReading::inHg($pressure, $source, $obsTime),
            precipAccum: WeatherReading::inches($precipAccum, $source, $obsTime),
            wind: WindGroup::from($windSpeed, $windDirection, $gustSpeed, $source, $obsTime),
            visibility: WeatherReading::statuteMiles(
                $visibility,
                $source,
                $obsTime,
                (bool) ($weather['visibility_greater_than'] ?? false)
            ),
            ceiling: WeatherReading::feet($ceiling, $source, $obsTime),
            cloudCover: WeatherReading::text(
                is_string($cloudCoverRaw) && $cloudCoverRaw !== '' ? $cloudCoverRaw : null,
                $source,
                $obsTime
            ),
            rawMetar: null,
            isValid: true,
            metarStationId: null,
            stationId: isset($config['airport_id']) && is_string($config['airport_id'])
                ? strtoupper(trim($config['airport_id']))
                : null,
            metarFieldCompleteness: null
        );
    }
    
    /**
     * Numeric fields arrive as JSON numbers, or as numeric strings when
     * the peer's serializer quotes them. Accept those and reject
     * everything else, including non-finite values like INF, which would
     * poison downstream math instead of reading as missing data.
     *
     * @param mixed $value
     * @return float|null
     */
    private static function numericOrNull($value) {
        if (!is_numeric($value)) {
            return null;
        }

        $number = (float) $value;
        return is_finite($number) ? $number : null;
    }
    
}
