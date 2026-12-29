<?php
/**
 * Internal API -- Weather JSON endpoint for the dashboard and site UI.
 *
 * Documented as the Internal API in docs/API.md (paths under api/ on the main host).
 * Distinct from the versioned Public API at api.aviationwx.org.
 *
 * Fetches weather data from configured sources for the specified airport.
 */

require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/cache-paths.php';
require_once __DIR__ . '/../lib/rate-limit.php';
require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../lib/constants.php';
require_once __DIR__ . '/../lib/circuit-breaker.php';
require_once __DIR__ . '/../lib/metrics.php';

// Weather pipeline
require_once __DIR__ . '/../lib/weather/utils.php';
require_once __DIR__ . '/../lib/weather/calculator.php';
require_once __DIR__ . '/../lib/weather/daily-tracking.php';
require_once __DIR__ . '/../lib/weather/UnifiedFetcher.php';
require_once __DIR__ . '/../lib/weather/cache-utils.php';
require_once __DIR__ . '/../lib/weather/history.php';
require_once __DIR__ . '/../lib/cache-headers.php';
require_once __DIR__ . '/../lib/cors.php';
require_once __DIR__ . '/../lib/heading-conversion.php';
require_once __DIR__ . '/../lib/http-integrity.php';
require_once __DIR__ . '/../lib/public-api/weather-format.php';
require_once __DIR__ . '/../lib/weather/density-altitude-performance.php';
require_once __DIR__ . '/../lib/runway-display.php';

// parseAmbientResponse() is now in lib/weather/adapter/ambient-v1.php

/**
 * Format weather for Internal API response
 *
 * Normalizes integer fields per OpenAPI spec (wind_speed, gust_speed, ceiling, etc.).
 *
 * @param array $weather Raw weather from cache
 * @param array|null $airport Airport config for density_altitude_performance enrichment
 * @param string|null $airportId Config airport id for weather history lookup
 * @return array Weather with wind_direction object and last_hour_wind object (sectors, reference, unit, period_label)
 */
function formatInternalApiWeatherResponse(array $weather, ?array $airport = null, ?string $airportId = null): array
{
    $out = $weather;
    unset($out['wind_direction_magnetic'], $out['wind_direction_text']);
    $out['wind_direction'] = formatWindDirectionForApi($weather);
    $lhw = $weather['last_hour_wind'] ?? null;
    $out['last_hour_wind'] = formatWindRoseForApi(is_array($lhw) ? $lhw : null);

    $out['wind_speed'] = toApiInteger($weather['wind_speed'] ?? null);
    $out['gust_speed'] = toApiInteger($weather['gust_speed'] ?? null);
    $out['ceiling'] = toApiInteger($weather['ceiling'] ?? null);
    $out['density_altitude'] = toApiInteger($weather['density_altitude'] ?? null);
    $out['pressure_altitude'] = toApiInteger($weather['pressure_altitude'] ?? null);
    if (array_key_exists('peak_gust_today', $out)) {
        $out['peak_gust_today'] = toApiInteger($weather['peak_gust_today'] ?? null);
    }

    if ($airport !== null) {
        $out = attachDensityAltitudePerformance($out, $airport, $airportId);
        $out = attachRunwayDisplay($out, $airport, $airportId);
    }

    return $out;
}

/**
 * Add wind_direction_magnetic for compass display (true north → magnetic)
 * When wind_direction is VRB (variable), sets wind_direction_text for display.
 *
 * @param array $weather Weather data (modified in place)
 * @param array $airport Airport config for declination
 */
function addWindDirectionMagneticToWeather(array &$weather, array $airport): void
{
    $wd = $weather['wind_direction'] ?? null;

    unset($weather['wind_direction_magnetic'], $weather['wind_direction_text']);

    if (is_string($wd) && strtoupper($wd) === 'VRB') {
        $weather['wind_direction_text'] = 'VRB';
        return;
    }

    if (is_numeric($wd) && $wd >= 0 && $wd <= 360) {
        $decl = getMagneticDeclination($airport);
        $weather['wind_direction_magnetic'] = (int) round(convertTrueToMagnetic((float) $wd, $decl));
    }
}

/**
 * Generate mock weather data for local testing
 * 
 * Generates consistent but varied mock weather data based on airport ID.
 * Uses airport ID as seed to ensure each airport has different but stable weather.
 * Returns realistic values for all weather fields.
 * 
 * @param string $airportId Airport ID (used as seed for consistency)
 * @param array $airport Airport configuration array
 * @return array Mock weather data array with all standard fields
 */
function generateMockWeatherData($airportId, $airport) {
    // Generate consistent but varied mock data based on airport ID
    // This ensures each airport has different but stable weather
    $seed = crc32($airportId);
    mt_srand($seed);
    
    // Base values that vary by airport
    $baseTemp = 15 + (mt_rand() % 20); // 15-35°C (59-95°F)
    $baseWindSpeed = 5 + (mt_rand() % 15); // 5-20 knots
    $baseWindDir = mt_rand() % 360; // 0-359 degrees
    $basePressure = 29.8 + (mt_rand() % 10) / 10; // 29.8-30.7 inHg
    $baseHumidity = 50 + (mt_rand() % 40); // 50-90%
    $baseVisibility = 8 + (mt_rand() % 5); // 8-13 SM
    
    // Reset random seed for consistent values
    mt_srand($seed);
    
    $now = time();
    $tempC = $baseTemp;
    $tempF = ($tempC * 9/5) + 32;
    $dewpointC = $tempC - 5 - (mt_rand() % 10); // 5-15°C below temp
    $dewpointF = ($dewpointC * 9/5) + 32;

    // Field attribution so the dashboard "Weather data at this airport from"
    // section renders here the way it does in production. Credit the first
    // known on-field source with the current-conditions fields and METAR with
    // visibility/cloud cover. ceiling is null (VFR) in the mock, so it drops
    // out of attribution naturally.
    $primarySourceType = null;
    $primaryStationId = null;
    $metarStationId = null;
    $hasMetarSource = false;
    foreach (($airport['weather_sources'] ?? []) as $source) {
        $type = $source['type'] ?? '';
        if ($type === 'metar') {
            $hasMetarSource = true;
            if ($metarStationId === null) {
                $metarStationId = $source['station_id'] ?? null;
            }
            continue;
        }
        if ($primarySourceType === null && $type !== '' && getWeatherSourceInfo($type) !== null) {
            $primarySourceType = $type;
            $primaryStationId = $source['station_id'] ?? null;
        }
    }

    $fieldSourceMap = [];
    $fieldStationMap = [];
    if ($primarySourceType !== null) {
        foreach (['temperature', 'dewpoint', 'humidity', 'wind_speed', 'wind_direction', 'gust_speed', 'pressure'] as $field) {
            $fieldSourceMap[$field] = $primarySourceType;
            if ($primaryStationId !== null) {
                $fieldStationMap[$field] = $primaryStationId;
            }
        }
    }
    if ($hasMetarSource) {
        foreach (['visibility', 'cloud_cover'] as $field) {
            $fieldSourceMap[$field] = 'metar';
            if ($metarStationId !== null) {
                $fieldStationMap[$field] = $metarStationId;
            }
        }
    }

    return [
        'temperature' => $tempC,
        'temperature_f' => $tempF,
        'dewpoint' => $dewpointC,
        'dewpoint_f' => $dewpointF,
        'dewpoint_spread' => $tempC - $dewpointC,
        'humidity' => $baseHumidity,
        'wind_speed' => $baseWindSpeed,
        'wind_direction' => $baseWindDir,
        'gust_speed' => $baseWindSpeed + 3 + (mt_rand() % 5), // 3-8 knots above wind speed
        'gust_factor' => 3 + (mt_rand() % 5),
        'pressure' => $basePressure,
        'visibility' => $baseVisibility,
        'ceiling' => null, // VFR conditions
        'cloud_cover' => 'SCT',
        'precip_accum' => 0.0,
        'flight_category' => 'VFR',
        'flight_category_class' => 'status-vfr',
        'last_updated' => $now,
        'last_updated_iso' => date('c', $now),
        'last_updated_primary' => $now,
        'last_updated_metar' => $now,
        'obs_time_primary' => $now,
        '_field_source_map' => $fieldSourceMap,
        '_field_station_map' => $fieldStationMap,
    ];
}

/**
 * Log sensor/logger health transitions (issue #455).
 *
 * Compares the prior health map, read from the last cache, against the
 * current aggregate and logs a warning when a source degrades from healthy
 * to silent. A transition needs a prior state to compare against: the
 * first fetch, a cleared cache, and consecutive silent refreshes all stay
 * quiet, so a source that has been silent for hours does not warn every
 * cycle.
 *
 * @param array $priorHealth Prior _source_health map; empty when unknown
 * @param array $newHealth Current _source_health map from the aggregate
 * @param string $airportId Airport id for the log context
 * @return void
 */
function logSensorHealthTransitions(array $priorHealth, array $newHealth, string $airportId): void {
    foreach ($newHealth as $sourceType => $health) {
        if (!is_array($health) || (($health['sensor_alive'] ?? true) === true)) {
            continue;
        }
        // Only log when the prior source was explicitly healthy. A missing or
        // non-array prior means the source was never observed healthy here,
        // so stay quiet rather than warn on a first sighting.
        $priorSource = $priorHealth[$sourceType] ?? null;
        if (!is_array($priorSource) || (($priorSource['sensor_alive'] ?? null) !== true)) {
            continue;
        }
        // station_silent means both halves are down, so the sensor-half
        // wording would misdescribe it. The reason also rides in the context.
        $reason = is_string($health['reason'] ?? null) ? $health['reason'] : 'sensor_silent';
        $message = $reason === 'station_silent'
            ? 'weather source stopped reporting: no sensor or logger data'
            : 'weather source sensor half stopped reporting';
        aviationwx_log('warning', $message, [
            'airport' => $airportId,
            'source' => $sourceType,
            'reason' => $reason,
        ], 'app');
    }
}

// parseMETARResponse() is in lib/weather/adapter/metar-v1.php
// nullStaleFieldsBySource() is in lib/weather/cache-utils.php

// Only execute endpoint logic when called as a web request (not when included for testing)
    if (php_sapi_name() !== 'cli' && !empty($_SERVER['REQUEST_METHOD'])) {
    // CORS for embed widget (allows cross-origin fetch from third-party sites)
    if (handleEmbedCorsPreflight()) {
        exit;
    }
    sendEmbedCorsHeaders();

    // Start output buffering to catch any stray output (errors, warnings, whitespace)
    ob_start();

    // Set JSON header
    header('Content-Type: application/json');
    // Correlate
    header('X-Request-ID: ' . aviationwx_get_request_id());
    aviationwx_log('info', 'weather request start', [
    'airport' => $_GET['airport'] ?? null,
    'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
    'ua' => $_SERVER['HTTP_USER_AGENT'] ?? null
    ], 'user');

    // Rate limiting (skip for disabled airport test to avoid 429)
    // Check if this is a test request for disabled airport
    $isDisabledAirportTest = isset($_GET['airport']) && $_GET['airport'] === 'ksea';
    if (!$isDisabledAirportTest && !checkRateLimit('weather_api', RATE_LIMIT_WEATHER_MAX, RATE_LIMIT_WEATHER_WINDOW)) {
    http_response_code(429);
        header('Retry-After: ' . RATE_LIMIT_WEATHER_WINDOW);
    ob_clean();
    aviationwx_log('warning', 'weather rate limited', [], 'app');
    echo json_encode(['success' => false, 'error' => 'Too many requests. Please try again later.']);
    exit;
    }

    // Get and validate airport identifier (supports ICAO, IATA, FAA, or airport ID)
    $rawIdentifier = $_GET['airport'] ?? '';
    if (empty($rawIdentifier)) {
    http_response_code(400);
    ob_clean();
    aviationwx_log('error', 'missing airport identifier', [], 'user');
    echo json_encode(['success' => false, 'error' => 'Airport identifier required']);
    exit;
    }

    // Basic format validation: identifiers should be 3-50 alphanumeric characters (with hyphens allowed)
    // (ICAO: 4 chars, IATA: 3 chars, FAA: 3-4 chars, airport ID: 3-50 chars with hyphens)
    // Use the same validation as validateAirportId() for consistency
    $trimmed = trim($rawIdentifier);
    if (empty($trimmed) || !validateAirportId($trimmed)) {
    http_response_code(400);
    ob_clean();
    aviationwx_log('error', 'invalid airport identifier format', ['identifier' => $rawIdentifier], 'user');
    echo json_encode(['success' => false, 'error' => 'Invalid airport identifier format']);
    exit;
    }

    // Find airport by any identifier type
    $result = findAirportByIdentifier($rawIdentifier);
    if ($result === null || !isset($result['airport']) || !isset($result['airportId'])) {
        http_response_code(HTTP_STATUS_NOT_FOUND);
    ob_clean();
    aviationwx_log('error', 'airport not found', ['identifier' => $rawIdentifier], 'user');
    echo json_encode(['success' => false, 'error' => 'Airport not found']);
    exit;
    }

    $airport = $result['airport'];
    $airportId = $result['airportId'];
    
    // Track weather request metric
    metrics_track_weather_request($airportId);
    
    // Debug mode: collect pipeline information for diagnostics
    // Usage: ?airport=kspb&debug=1 (requires force=1 or cron user agent for fresh fetch)
    $debugMode = isset($_GET['debug']) && $_GET['debug'] === '1';
    $debugInfo = [];
    if ($debugMode) {
        $debugInfo['request'] = [
            'timestamp' => time(),
            'timestamp_iso' => date('c'),
            'airport_id' => $airportId,
            'raw_identifier' => $rawIdentifier,
            'force' => isset($_GET['force']) && $_GET['force'] === '1',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ];
        $debugInfo['config'] = [
            'sources_count' => isset($airport['weather_sources']) ? count($airport['weather_sources']) : 0,
            'primary_source_type' => getPrimaryWeatherSourceType($airport),
            'has_metar' => isMetarEnabled($airport),
            'refresh_interval' => $airport['weather_refresh_seconds'] ?? getDefaultWeatherRefresh(),
        ];
    }
    
    // Check if airport is enabled (opt-in model: must have enabled: true)
    if (!isAirportEnabled($airport)) {
        http_response_code(HTTP_STATUS_NOT_FOUND);
        ob_clean();
        aviationwx_log('error', 'airport not enabled', ['identifier' => $rawIdentifier, 'airport_id' => $airportId], 'user');
        echo json_encode(['success' => false, 'error' => 'Airport not found']);
        exit;
    }

    // Check if we should use mock weather data
    // Mock when: resolved config filename is airports.json.test, APP_ENV=testing, MOCK_WEATHER=true,
    // or shouldMockExternalServices() (test keys / example.com URLs in config).
    $resolvedPath = getConfigFilePath();
    $isTestConfig = ($resolvedPath !== null && strpos($resolvedPath, 'airports.json.test') !== false);
    $isTestEnvironment = (getenv('APP_ENV') === 'testing');
    $useMockWeather = $isTestConfig || $isTestEnvironment || (getenv('MOCK_WEATHER') === 'true')
        || (function_exists('shouldMockExternalServices') && shouldMockExternalServices());
    
    if ($useMockWeather) {
        // Generate mock weather data for local testing
        $mockWeather = generateMockWeatherData($airportId, $airport);
        
        // Calculate additional aviation-specific metrics
        $mockWeather['density_altitude'] = calculateDensityAltitude($mockWeather, $airport);
        $mockWeather['pressure_altitude'] = calculatePressureAltitude($mockWeather, $airport);
        $mockWeather['sunrise'] = getSunriseTime($airport);
        $mockWeather['sunset'] = getSunsetTime($airport);
        
        // Track peak gust and temps for today
        $obsTimestamp = time();
        updatePeakGust($airportId, $mockWeather['gust_speed'] ?? 0, $airport, $obsTimestamp);
        $peakGustInfo = getPeakGust($airportId, $mockWeather['gust_speed'] ?? 0, $airport);
        if (is_array($peakGustInfo)) {
            $mockWeather['peak_gust_today'] = $peakGustInfo['value'] ?? $mockWeather['gust_speed'] ?? 0;
            $mockWeather['peak_gust_time'] = $peakGustInfo['ts'] ?? null;
        } else {
            $mockWeather['peak_gust_today'] = $peakGustInfo;
            $mockWeather['peak_gust_time'] = null;
        }
        
        if ($mockWeather['temperature'] !== null) {
            $currentTemp = $mockWeather['temperature'];
            updateTempExtremes($airportId, $currentTemp, $airport, $obsTimestamp);
            $tempInfo = getTempExtremes($airportId, $currentTemp, $airport);
            $mockWeather['temp_high_today'] = $tempInfo['high'] ?? $currentTemp;
            $mockWeather['temp_low_today'] = $tempInfo['low'] ?? $currentTemp;
            $mockWeather['temp_high_ts'] = $tempInfo['high_ts'] ?? null;
            $mockWeather['temp_low_ts'] = $tempInfo['low_ts'] ?? null;
        }
        
        // Ensure _field_obs_time_map is present (for frontend fail-closed staleness validation)
        if (!isset($mockWeather['_field_obs_time_map']) || !is_array($mockWeather['_field_obs_time_map'])) {
            $mockWeather['_field_obs_time_map'] = [];
        }
        addWindDirectionMagneticToWeather($mockWeather, $airport);

        // Format and build response
        $payload = ['success' => true, 'weather' => formatInternalApiWeatherResponse($mockWeather, $airport, $airportId)];
        $body = json_encode($payload);
        $etag = 'W/"' . sha1($body) . '"';
        
        // Write mock data to cache so v1 API and dashboard can read it
        ensureCacheDir(CACHE_WEATHER_DIR);
        $weatherCacheFile = getWeatherCachePath($airportId);
        @file_put_contents($weatherCacheFile, json_encode($mockWeather));
        
        // Set cache headers (use config default for consistency)
        $defaultWeatherRefresh = getDefaultWeatherRefresh();
        $headers = generateCacheHeaders($defaultWeatherRefresh, $defaultWeatherRefresh);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        header('ETag: ' . $etag);
        header('Content-Digest: ' . computeContentDigestFromString($body));
        header('Content-MD5: ' . computeContentMd5FromString($body));
        header('Vary: Accept');
        header('X-Cache-Status: MOCK');
        
        ob_clean();
        aviationwx_log('info', 'weather mock data served', ['airport' => $airportId], 'user');
        echo $body;
        exit;
    }

    // Weather refresh interval (per-airport, with global config default)
    $defaultWeatherRefresh = getDefaultWeatherRefresh();
    $airportWeatherRefresh = isset($airport['weather_refresh_seconds']) ? intval($airport['weather_refresh_seconds']) : $defaultWeatherRefresh;

    // Cached weather path - use centralized cache paths
    ensureCacheDir(CACHE_WEATHER_DIR);
    $weatherCacheFile = getWeatherCachePath($airportId);

    // nullStaleFieldsBySource is defined in lib/weather/staleness.php (required at top of file)
    // No need to redefine it here - use the existing function

    // Check if this is a cron job request (force refresh regardless of cache freshness)
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $isCronRequest = (strpos($userAgent, 'AviationWX Weather Cron Bot') !== false);
    $forceRefresh = $isCronRequest || isset($_GET['force_refresh']);
    
    if ($isCronRequest) {
        aviationwx_log('info', 'cron request detected - forcing weather refresh', [
            'airport' => $airportId,
            'user_agent' => $userAgent
        ], 'app');
    }

    // Stale-while-revalidate: Serve stale cache immediately, refresh in background
    $hasStaleCache = false;
    $staleData = null;

    if (file_exists($weatherCacheFile) && !$forceRefresh) {
    $age = time() - filemtime($weatherCacheFile);
    
    // If cache is fresh, serve it normally
    if ($age < $airportWeatherRefresh) {
        $cached = json_decode(file_get_contents($weatherCacheFile), true);
        if (is_array($cached)) {
            // Safety check: Apply failclosed staleness (hide data too old to display)
            $isMetarOnly = airportIsMetarOnly($airport);
            applyFailclosedStaleness($cached, $airport, $isMetarOnly, $airportId);
            
            // Set cache headers for cached responses
            // Browser cache uses remaining time until refresh, CDN uses half of refresh interval
            $remainingTime = $airportWeatherRefresh - $age;
            $cdnMaxAge = max(5, min($remainingTime, intval($airportWeatherRefresh / 2)));
            $cacheControl = 'public, max-age=' . $remainingTime . ', s-maxage=' . $cdnMaxAge . ', stale-while-revalidate=' . STALE_WHILE_REVALIDATE_SECONDS;
            header('Cache-Control: ' . $cacheControl);
            header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $remainingTime) . ' GMT');
            header('Vary: Accept');
            header('X-Cache-Status: HIT');
            
            // Ensure _field_obs_time_map is present (for frontend fail-closed staleness validation)
            // Old cache files might not have this field
            if (!isset($cached['_field_obs_time_map']) || !is_array($cached['_field_obs_time_map'])) {
                $cached['_field_obs_time_map'] = [];
            }
            addWindDirectionMagneticToWeather($cached, $airport);

            $payload = ['success' => true, 'weather' => formatInternalApiWeatherResponse($cached, $airport, $airportId)];
            
            // Add debug info if debug mode is enabled
            if ($debugMode) {
                $now = time();
                $debugInfo['cache'] = [
                    'status' => 'fresh',
                    'age_seconds' => $age,
                    'cache_file' => basename($weatherCacheFile),
                ];
                $debugInfo['result'] = [
                    'temperature' => $cached['temperature'] ?? null,
                    'pressure' => $cached['pressure'] ?? null,
                    'wind_speed' => $cached['wind_speed'] ?? null,
                    'obs_time_primary' => $cached['obs_time_primary'] ?? null,
                    'obs_time_primary_age_seconds' => isset($cached['obs_time_primary']) ? ($now - $cached['obs_time_primary']) : null,
                    'last_updated' => $cached['last_updated'] ?? null,
                ];
                $debugInfo['field_obs_times'] = $cached['_field_obs_time_map'] ?? [];
                $debugInfo['field_obs_times_ages'] = [];
                foreach (($cached['_field_obs_time_map'] ?? []) as $field => $obsTime) {
                    $debugInfo['field_obs_times_ages'][$field] = $now - $obsTime;
                }
                $payload['debug'] = $debugInfo;
            }
            
            ob_clean();
            $body = json_encode($payload, $debugMode ? JSON_PRETTY_PRINT : 0);
            header('Content-Digest: ' . computeContentDigestFromString($body));
            header('Content-MD5: ' . computeContentMd5FromString($body));
            echo $body;
            exit;
        }
    } elseif (file_exists($weatherCacheFile) && !$forceRefresh) {
        // Cache is stale but exists - check per-source staleness
        $age = time() - filemtime($weatherCacheFile);
        $staleData = json_decode(file_get_contents($weatherCacheFile), true);
        if (is_array($staleData)) {
            // Safety check: Apply failclosed staleness (hide data too old to display)
            $isMetarOnlyStale = airportIsMetarOnly($airport);
            applyFailclosedStaleness($staleData, $airport, $isMetarOnlyStale, $airportId);
            
            $hasStaleCache = true;
            
            // Set stale-while-revalidate headers (serve stale, but allow background refresh)
            // CDN cache expires at half refresh interval (min 5s) to support fast refreshes
            $headers = generateCacheHeaders($airportWeatherRefresh, $airportWeatherRefresh);
            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
            header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $airportWeatherRefresh) . ' GMT');
            header('Vary: Accept');
            header('X-Cache-Status: STALE');
            
            // Ensure _field_obs_time_map is present (for frontend fail-closed staleness validation)
            // Old cache files might not have this field
            if (!isset($staleData['_field_obs_time_map']) || !is_array($staleData['_field_obs_time_map'])) {
                $staleData['_field_obs_time_map'] = [];
            }
            addWindDirectionMagneticToWeather($staleData, $airport);

            $payload = ['success' => true, 'weather' => formatInternalApiWeatherResponse($staleData, $airport, $airportId), 'stale' => true];
            
            // Add debug info if debug mode is enabled
            if ($debugMode) {
                $now = time();
                $debugInfo['cache'] = [
                    'status' => 'stale',
                    'age_seconds' => $age,
                    'cache_file' => basename($weatherCacheFile),
                    'triggering_background_refresh' => true,
                ];
                $debugInfo['result'] = [
                    'temperature' => $staleData['temperature'] ?? null,
                    'pressure' => $staleData['pressure'] ?? null,
                    'wind_speed' => $staleData['wind_speed'] ?? null,
                    'obs_time_primary' => $staleData['obs_time_primary'] ?? null,
                    'obs_time_primary_age_seconds' => isset($staleData['obs_time_primary']) ? ($now - $staleData['obs_time_primary']) : null,
                    'last_updated' => $staleData['last_updated'] ?? null,
                ];
                $debugInfo['field_obs_times'] = $staleData['_field_obs_time_map'] ?? [];
                $debugInfo['field_obs_times_ages'] = [];
                foreach (($staleData['_field_obs_time_map'] ?? []) as $field => $obsTime) {
                    $debugInfo['field_obs_times_ages'][$field] = $now - $obsTime;
                }
                $payload['debug'] = $debugInfo;
            }
            
            // Serve stale data immediately with flush
            ob_clean();
            $body = json_encode($payload, $debugMode ? JSON_PRETTY_PRINT : 0);
            header('Content-Digest: ' . computeContentDigestFromString($body));
            header('Content-MD5: ' . computeContentMd5FromString($body));
            echo $body;
            
            // Flush output to client immediately
            if (function_exists('fastcgi_finish_request')) {
                // FastCGI - finish request but keep script running
                fastcgi_finish_request();
            } else {
                // Regular PHP - flush output and continue in background
                if (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
            }
            
            // Use file-based locking to prevent concurrent refreshes from multiple clients
            $lockFile = dirname($weatherCacheFile) . '/refresh_' . $airportId . '.lock';
            
            // Clean up stale locks (older than 5 minutes) - use atomic check-and-delete
            if (file_exists($lockFile)) {
                $lockMtime = @filemtime($lockFile);
                if ($lockMtime !== false && (time() - $lockMtime) > FILE_LOCK_STALE_SECONDS) {
                    // Try to delete only if still old (race condition protection)
                    $currentMtime = @filemtime($lockFile);
                    if ($currentMtime !== false && (time() - $currentMtime) > FILE_LOCK_STALE_SECONDS) {
                        @unlink($lockFile);
                    }
                }
            }
            
            $lockFp = @fopen($lockFile, 'c+');
            $lockAcquired = false;
            $lockCleanedUp = false; // Track if lock has been cleaned up to prevent double cleanup
            
            if ($lockFp !== false) {
                // Try to acquire exclusive lock (non-blocking)
                if (@flock($lockFp, LOCK_EX | LOCK_NB)) {
                    $lockAcquired = true;
                    // Write PID and timestamp to lock file for debugging
                    @fwrite($lockFp, json_encode([
                        'pid' => getmypid(),
                        'started' => time(),
                        'airport' => $airportId
                    ]));
                    @fflush($lockFp);
                    
                    // Register shutdown function to clean up lock on script exit
                    register_shutdown_function(function() use ($lockFp, $lockFile, &$lockCleanedUp) {
                        if ($lockCleanedUp) {
                            return; // Already cleaned up
                        }
                        if (is_resource($lockFp)) {
                            @flock($lockFp, LOCK_UN);
                            @fclose($lockFp);
                        }
                        if (file_exists($lockFile)) {
                            @unlink($lockFile);
                        }
                        $lockCleanedUp = true;
                    });
                } else {
                    // Another refresh is already in progress
                    @fclose($lockFp);
                    aviationwx_log('info', 'weather background refresh skipped - already in progress', [
                        'airport' => $airportId
                    ], 'app');
                    exit; // Exit silently - another process is handling the refresh
                }
            } else {
                // Couldn't create lock file, but continue anyway (non-critical)
                aviationwx_log('warning', 'weather background refresh lock file creation failed', [
                    'airport' => $airportId
                ], 'app');
            }
            
            // Only continue with background refresh if we acquired the lock
            if ($lockAcquired) {
                // Set time limit for background refresh (increased to handle slow APIs)
                set_time_limit(45);
                aviationwx_log('info', 'background refresh started', [
                    'airport' => $airportId,
                    'cache_age' => $age,
                    'refresh_interval' => $airportWeatherRefresh
                ], 'app');
                
                // Continue to refresh in background (don't exit here)
            } else {
                // Lock not acquired, exit silently
                exit;
            }
        }
    }
    // If forceRefresh is true or no cache file exists, continue to fetch fresh weather
    }
    
    // Check if airport has any weather sources configured
    if (!hasWeatherSources($airport)) {
        http_response_code(HTTP_STATUS_SERVICE_UNAVAILABLE);
        aviationwx_log('info', 'no weather source configured', ['airport' => $airportId], 'app');
        ob_clean();
        echo json_encode(['success' => false, 'error' => WEATHER_INTERNAL_API_ERROR_SOURCE_NOT_CONFIGURED]);
        exit;
    }
    
    // Fetch weather using unified fetcher
    $weatherData = null;
    $weatherError = null;
    
    try {
        $fetchStartTime = microtime(true);
        $weatherData = fetchWeatherUnified($airport, $airportId);
        if ($debugMode) {
            $debugInfo['fetch'] = [
                'method' => 'unified',
                'duration_ms' => round((microtime(true) - $fetchStartTime) * 1000, 2),
                'sources_attempted' => $weatherData['_sources_attempted'] ?? 0,
                'sources_succeeded' => $weatherData['_sources_succeeded'] ?? 0,
            ];
        }
    } catch (Throwable $e) {
        $weatherError = 'Error fetching weather: ' . $e->getMessage();
        aviationwx_log('error', 'weather fetch error', [
            'airport' => $airportId,
            'err' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ], 'app');
    }

    if ($weatherError !== null) {
        // If we already served stale cache, don't send another response (background refresh failed)
        if ($hasStaleCache) {
            // Request already finished with stale cache response, just log the error
            aviationwx_log('warning', 'weather api background refresh error, stale cache was served', [
                'airport' => $airportId,
                'err' => $weatherError
            ], 'app');
            exit; // Don't send another response, request already finished
        }
        
        http_response_code(HTTP_STATUS_SERVICE_UNAVAILABLE);
        aviationwx_log('error', 'weather api error', ['airport' => $airportId, 'err' => $weatherError], 'app');
        ob_clean();
        echo json_encode(['success' => false, 'error' => 'Unable to fetch weather data']);
        exit;
    }

    if ($weatherData === null) {
    // If we already served stale cache, just exit silently (background refresh failed)
    if ($hasStaleCache) {
        // Request already finished with stale cache response, just update cache in background
        aviationwx_log('warning', 'weather api refresh failed, stale cache was served', [
            'airport' => $airportId,
            'weather_error' => $weatherError ?? 'unknown error'
        ], 'app');
        exit; // Don't send another response, request already finished
    }
    
    // No stale cache available - send error response
    http_response_code(HTTP_STATUS_SERVICE_UNAVAILABLE);
    aviationwx_log('error', 'weather api no data', ['airport' => $airportId], 'app');
    ob_clean();
    echo json_encode(['success' => false, 'error' => 'Weather data unavailable']);
    exit;
    }

    // Daily tracking (side effects - updates cache files)
    // Track and update today's peak gust (store value and timestamp)
    $currentGust = $weatherData['peak_gust'] ?? $weatherData['gust_speed'] ?? 0;
    $obsTimestamp = $weatherData['obs_time_primary'] ?? $weatherData['last_updated_primary'] ?? time();

    if (is_numeric($currentGust) && (float) $currentGust > 0) {
        updatePeakGust($airportId, (float) $currentGust, $airport, $obsTimestamp);
    }

    $historicalPeak = $weatherData['peak_gust_historical'] ?? null;
    if (is_numeric($historicalPeak) && (float) $historicalPeak > 0) {
        $historicalObs = isset($weatherData['peak_gust_historical_obs_time'])
            && is_numeric($weatherData['peak_gust_historical_obs_time'])
            ? (int) $weatherData['peak_gust_historical_obs_time']
            : $obsTimestamp;
        updatePeakGust($airportId, (float) $historicalPeak, $airport, $historicalObs);
    }

    $trackingSeed = max(
        is_numeric($currentGust) ? (float) $currentGust : 0.0,
        is_numeric($historicalPeak) ? (float) $historicalPeak : 0.0
    );
    $peakGustInfo = getPeakGust($airportId, $trackingSeed, $airport);
    if (is_array($peakGustInfo)) {
        $weatherData['peak_gust_today'] = $peakGustInfo['value'] ?? $trackingSeed;
        $weatherData['peak_gust_time'] = $peakGustInfo['ts'] ?? null; // UNIX timestamp (UTC)
    } else {
        // Backward compatibility with older scalar cache files
        $weatherData['peak_gust_today'] = $peakGustInfo;
        $weatherData['peak_gust_time'] = null;
    }

    // Track and update today's high and low temperatures
    // Always retrieve today's extremes from cache (even if current temp is null)
    // This prevents the merge function from preserving yesterday's values
    $currentTemp = $weatherData['temperature'] ?? null;
    // Pass null instead of 0 when no temperature - getTempExtremes handles null properly
    $tempExtremes = getTempExtremes($airportId, $currentTemp, $airport);
    $weatherData['temp_high_today'] = $tempExtremes['high'];
    $weatherData['temp_low_today'] = $tempExtremes['low'];
    $weatherData['temp_high_ts'] = $tempExtremes['high_ts'] ?? null;
    $weatherData['temp_low_ts'] = $tempExtremes['low_ts'] ?? null;
    
    // Update the cache with current temperature if available
    if ($currentTemp !== null) {
        // Use explicit observation time from primary source (when weather was actually observed)
        // This is critical for pilot safety - must show accurate observation times
        // Prefer obs_time_primary (explicit observation time from API), fall back to last_updated_primary (fetch time), then current time
        $obsTimestamp = $weatherData['obs_time_primary'] ?? $weatherData['last_updated_primary'] ?? time();
        updateTempExtremes($airportId, $currentTemp, $airport, $obsTimestamp);
        // Re-fetch after update to get the latest values
        $tempExtremes = getTempExtremes($airportId, $currentTemp, $airport);
        $weatherData['temp_high_today'] = $tempExtremes['high'];
        $weatherData['temp_low_today'] = $tempExtremes['low'];
        $weatherData['temp_high_ts'] = $tempExtremes['high_ts'] ?? null;
        $weatherData['temp_low_ts'] = $tempExtremes['low_ts'] ?? null;
    }

    // Unified fetcher already provides all calculated fields and _field_obs_time_map
    // Just need to finalize the response

    // Ensure _field_obs_time_map is present for frontend validation
    if (!isset($weatherData['_field_obs_time_map']) || !is_array($weatherData['_field_obs_time_map'])) {
        $weatherData['_field_obs_time_map'] = [];
    }

    // Wind rose for petal visualization (16 sectors: N, NNE, NE, ENE, E, ESE, SE, SSE, S, SSW, SW, WSW, W, WNW, NW, NNW)
    $windRose = computeWindRose($airportId, $airport);
    if ($windRose !== null) {
        $weatherData['last_hour_wind'] = $windRose;
    }

    addWindDirectionMagneticToWeather($weatherData, $airport);

    // Determine backup status from field source map
    $backupStatus = 'standby';
    $fieldSourceMap = $weatherData['_field_source_map'] ?? [];
    if (!empty($fieldSourceMap)) {
        foreach ($fieldSourceMap as $field => $source) {
            if ($source === 'backup') {
                $backupStatus = 'active';
                break;
            }
        }
    }
    $weatherData['backup_status'] = $backupStatus;
    
    // Set recovery cycles (legacy field, keep for compatibility)
    $weatherData['primary_recovery_cycles'] = 0;
    
    // Capture field source map for history before removing it
    $historySourceMap = $fieldSourceMap;
    
    // Remove internal fields before caching and sending response
    // Keep _field_source_map for frontend attribution display
    // Strip other internal fields before API response
    // Keep _field_obs_time_map for frontend fail-closed staleness validation
    // Frontend uses per-field observation times to hide stale data when offline
    // Ensure _field_obs_time_map is always present (even if empty) for frontend validation
    if (!isset($weatherData['_field_obs_time_map']) || !is_array($weatherData['_field_obs_time_map'])) {
        $weatherData['_field_obs_time_map'] = [];
    }
    unset($weatherData['_quality_metadata']);

    // Sensor/logger health transitions (issue #455): log when a source degrades
    // from healthy to sensor-silent. The prior cache holds the last health map,
    // so compare before overwriting.
    $priorHealth = [];
    if (file_exists($weatherCacheFile)) {
        $priorCache = @json_decode(@file_get_contents($weatherCacheFile), true);
        if (is_array($priorCache) && is_array($priorCache['_source_health'] ?? null)) {
            $priorHealth = $priorCache['_source_health'];
        }
    }
    $newHealth = $weatherData['_source_health'] ?? [];
    logSensorHealthTransitions($priorHealth, is_array($newHealth) ? $newHealth : [], $airportId);

    $cacheWriteResult = @file_put_contents($weatherCacheFile, json_encode($weatherData), LOCK_EX);

    if ($cacheWriteResult !== false) {
        require_once __DIR__ . '/../lib/embed-diff.php';
        updateEmbedDiffCache($airportId, $weatherData, $airport);
    }

    if ($cacheWriteResult === false) {
        aviationwx_log('error', 'failed to write weather cache file', [
            'airport' => $airportId,
            'file' => $weatherCacheFile
        ], 'app');
    } else {
        aviationwx_log('info', 'weather cache updated', [
            'airport' => $airportId,
            'cache_size' => $cacheWriteResult,
            'last_updated' => $weatherData['last_updated'] ?? null
        ], 'app');
        
        // Append to weather history with source attribution
        appendWeatherHistory($airportId, $weatherData, $historySourceMap);
    }

    // If we served stale data, we're in background refresh mode
    // Don't send headers or output again (already sent to client)
    // History was already appended above after cache write
    if ($hasStaleCache) {
        // Just update the cache silently in background
        aviationwx_log('info', 'background refresh completed successfully', ['airport' => $airportId], 'app');
        exit;
    }

    $responseWeather = formatInternalApiWeatherResponse($weatherData, $airport, $airportId);

    // Build ETag for response based on content
    $payload = ['success' => true, 'weather' => $responseWeather];
    
    // Add debug info if debug mode is enabled
    if ($debugMode) {
        $now = time();
        $debugInfo['result'] = [
            'temperature' => $weatherData['temperature'] ?? null,
            'pressure' => $weatherData['pressure'] ?? null,
            'wind_speed' => $weatherData['wind_speed'] ?? null,
            'obs_time_primary' => $weatherData['obs_time_primary'] ?? null,
            'obs_time_primary_age_seconds' => isset($weatherData['obs_time_primary']) ? ($now - $weatherData['obs_time_primary']) : null,
            'obs_time_backup' => $weatherData['obs_time_backup'] ?? null,
            'obs_time_metar' => $weatherData['obs_time_metar'] ?? null,
            'last_updated' => $weatherData['last_updated'] ?? null,
            'last_updated_primary' => $weatherData['last_updated_primary'] ?? null,
            'primary_recovery_cycles' => $weatherData['primary_recovery_cycles'] ?? null,
            'backup_status' => $weatherData['backup_status'] ?? null,
        ];
        $debugInfo['field_obs_times'] = $weatherData['_field_obs_time_map'] ?? [];
        $debugInfo['field_obs_times_ages'] = [];
        foreach (($weatherData['_field_obs_time_map'] ?? []) as $field => $obsTime) {
            $debugInfo['field_obs_times_ages'][$field] = $now - $obsTime;
        }
        $debugInfo['staleness_thresholds'] = [
            'warning_seconds' => getStaleWarningSeconds($airport),
            'error_seconds' => getStaleErrorSeconds($airport),
            'failclosed_seconds' => getStaleFailclosedSeconds($airport),
        ];
        $payload['debug'] = $debugInfo;
    }
    
    $body = json_encode($payload, JSON_PRETTY_PRINT);
    $etag = 'W/"' . sha1($body) . '"';

    // Conditional requests support
    $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
    if ($ifNoneMatch === $etag) {
    // 304 Not Modified: use same cache headers as fresh response
    $headers = generateCacheHeaders($airportWeatherRefresh, $airportWeatherRefresh);
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    header('ETag: ' . $etag);
    header('Vary: Accept');
    header('X-Cache-Status: MISS');
    http_response_code(304);
    exit;
    }

    // Set cache headers for fresh data
    $headers = generateCacheHeaders($airportWeatherRefresh, $airportWeatherRefresh);
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    header('ETag: ' . $etag);
    header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $airportWeatherRefresh) . ' GMT');
    header('Vary: Accept');
    header('X-Cache-Status: MISS');
    header('Content-Digest: ' . computeContentDigestFromString($body));
    header('Content-MD5: ' . computeContentMd5FromString($body));

    ob_clean();
    aviationwx_log('info', 'weather request success', ['airport' => $airportId], 'user');
    aviationwx_maybe_log_alert();
    echo $body;
}

// All adapter functions (parseTempestResponse, fetchTempestWeather, parseAmbientResponse, fetchAmbientWeather,
// parseWeatherLinkResponse, fetchWeatherLinkWeather, parseMETARResponse, fetchMETARFromStation, fetchMETAR)
// are now in lib/weather/adapter/ directory


// All calculation functions (calculateDewpoint, calculateHumidityFromDewpoint, calculatePressureAltitude,
// calculateDensityAltitude, calculateFlightCategory) are now in lib/weather/calculator.php

// All utility functions (getAirportTimezone, getAirportDateKey, getSunriseTime, getSunsetTime)
// are now in lib/weather/utils.php

// All daily tracking functions (updatePeakGust, getPeakGust, updateTempExtremes, getTempExtremes)
// are now in lib/weather/daily-tracking.php

