<?php
/**
 * Unified Weather Fetcher
 * 
 * Clean, simple weather data fetching that:
 * 1. Fetches from all configured sources in the `weather_sources` array in parallel
 * 2. Parses responses into WeatherSnapshots
 * 3. Aggregates using the WeatherAggregator (freshest data wins)
 * 4. Returns the aggregated result
 * 
 * Sources with `backup: true` are only used when other sources fail or are stale.
 * 
 * No side effects. No cache reading. Pure data fetching and aggregation.
 * 
 * @package AviationWX\Weather
 */

require_once __DIR__ . '/data/WeatherReading.php';
require_once __DIR__ . '/data/WindGroup.php';
require_once __DIR__ . '/data/WeatherSnapshot.php';
require_once __DIR__ . '/AggregationPolicy.php';
require_once __DIR__ . '/aggregate-timestamps.php';
require_once __DIR__ . '/WeatherAggregator.php';
require_once __DIR__ . '/weather-locality.php';
require_once __DIR__ . '/adapter/tempest-v1.php';
require_once __DIR__ . '/adapter/ambient-v1.php';
require_once __DIR__ . '/adapter/synopticdata-v1.php';
require_once __DIR__ . '/adapter/weatherlink-v2-api.php';
require_once __DIR__ . '/adapter/weatherlink-v1-api.php';
require_once __DIR__ . '/adapter/pwsweather-v1.php';
require_once __DIR__ . '/adapter/metar-v1.php';
require_once __DIR__ . '/adapter/nws-api-v1.php';
require_once __DIR__ . '/adapter/aviationwx-api-v1.php';
require_once __DIR__ . '/adapter/awosnet-v1.php';
require_once __DIR__ . '/adapter/swob-helper.php';
require_once __DIR__ . '/adapter/swob-auto-v1.php';
require_once __DIR__ . '/adapter/swob-man-v1.php';
require_once __DIR__ . '/adapter/dyaconlive-v1.php';
require_once __DIR__ . '/adapter/davis-weatherlink-live-bridge.php';
require_once __DIR__ . '/adapter/tempest-udp-bridge.php';
require_once __DIR__ . '/adapter/davis-weatherlink-ip-bridge.php';
require_once __DIR__ . '/adapter/mqtt-bridge.php';
require_once __DIR__ . '/adapter/wifilogger.php';
require_once __DIR__ . '/adapter/madis-hfmetar-v1.php';
require_once __DIR__ . '/dyaconlive-state.php';
require_once __DIR__ . '/dyaconlive-fetch.php';
require_once __DIR__ . '/wind-normalizer.php';
require_once __DIR__ . '/metar-completeness-aggregate.php';
require_once __DIR__ . '/calculator.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/../constants.php';
require_once __DIR__ . '/../circuit-breaker.php';
require_once __DIR__ . '/../upstream-rate-limit.php';
require_once __DIR__ . '/../logger.php';
require_once __DIR__ . '/../weather-health.php';

use AviationWX\Weather\Data\WeatherSnapshot;
use AviationWX\Weather\WeatherAggregator;
use AviationWX\Weather\Adapter\AviationWXAPIAdapter;

/**
 * Fetch weather from all configured sources and aggregate
 * 
 * @param array $airport Airport configuration
 * @param string $airportId Airport identifier
 * @return array Aggregated weather data
 */
function fetchWeatherUnified(array $airport, string $airportId): array {
    $fetchStart = microtime(true);
    
    // Build list of sources to fetch
    $sources = buildSourceList($airport);
    if (empty($sources)) {
        return emptyWeatherResult($airportId);
    }
    
    // Fetch all sources in parallel using curl_multi
    $fetchResult = fetchAllSources($sources, $airportId, $airport);
    $responses = $fetchResult['responses'];
    $skippedSnapshots = $fetchResult['skipped_snapshots'];
    
    // Parse responses into snapshots
    $snapshots = [];
    
    foreach ($sources as $sourceKey => $source) {
        if (isset($skippedSnapshots[$sourceKey])) {
            $snapshot = $skippedSnapshots[$sourceKey];
            if ($snapshot->isValid) {
                $sourceType = $source['type'] ?? '';
                $snapshot = normalizeWindToTrueNorth($snapshot, $airport, $sourceType);
                $snapshots[] = $snapshot;
            }
            continue;
        }

        if (!isset($responses[$sourceKey]) || $responses[$sourceKey] === null) {
            continue;
        }
        
        $snapshot = parseSourceResponse($source, $responses[$sourceKey], $airport);
        if ($snapshot !== null && $snapshot->isValid) {
            $sourceType = $source['type'] ?? '';
            if ($sourceType === 'dyaconlive') {
                $sourceForParse = $source;
                $sourceForParse['timezone'] = dyaconliveResolveTimezone($source, $airport);
                $lastBucketIso = DyaconLiveAdapter::extractLastBucketIso(
                    $responses[$sourceKey],
                    $sourceForParse
                );
                if ($lastBucketIso !== null) {
                    dyaconlivePersistSourceStateAfterParse(
                        $airportId,
                        $source,
                        $airport,
                        extractWeatherSourceIndexFromKey($sourceKey),
                        $snapshot,
                        $lastBucketIso
                    );
                }
            }
            $snapshot = normalizeWindToTrueNorth($snapshot, $airport, $sourceType);
            $snapshots[] = $snapshot;
        }
    }
    
    // Aggregate using the new aggregator
    // Aggregator now uses failclosed threshold (3 hours) for all sources
    // Staleness indicators (warning/error) are applied later during display
    // localAirportIcao enables local vs neighboring METAR: local measurements override neighboring
    $localAirportIcao = $airport['icao'] ?? null;
    if (is_string($localAirportIcao)) {
        $localAirportIcao = strtoupper(trim($localAirportIcao));
    } else {
        $localAirportIcao = null;
    }
    $aggregator = new WeatherAggregator();
    $hasOnFieldInfrastructure = airportHasOnFieldInfrastructure($airport);
    $result = $aggregator->aggregate($snapshots, null, $localAirportIcao, $hasOnFieldInfrastructure);

    // METAR ICAO completeness flags: copy from the METAR snapshot that contributed each field
    applyMetarCompletenessFlagsFromAggregation($result, $snapshots);

    // Validate and fix pressure if it's clearly in wrong units
    // Normal pressure range is 28-32 inHg. Values > 100 indicate unit conversion issues.
    // Common issues:
    // - Value in hundredths of inHg (e.g., 3038.93 = 30.3893 inHg) - divide by 100
    // - Value from Pa->inHg conversion when API returned Pa instead of hPa - divide by 100
    if (isset($result['pressure']) && is_numeric($result['pressure'])) {
        $pressure = (float)$result['pressure'];
        if ($pressure > 100) {
            // Pressure is ~100x too high, likely in wrong units - divide by 100
            $result['pressure'] = $pressure / 100.0;
        }
    }
    
    // Validate all weather fields against climate bounds
    // This catches unit conversion errors, API format changes, and sensor malfunctions
    $result = validateWeatherData($result, $airportId);

    applyDyaconLivePeakGustFromResponses($result, $sources, $responses, $airport);

    // Add calculated fields
    $result = addCalculatedFields($result, $airport);
    
    
    // Add metadata
    $result['airport_id'] = $airportId;
    $result['_fetch_duration_ms'] = round((microtime(true) - $fetchStart) * 1000);
    $result['_sources_attempted'] = count($sources);
    $result['_sources_succeeded'] = count($snapshots);
    
    return $result;
}

/**
 * Set peak_gust_historical from the Dyacon wind_gust series for the local calendar day.
 *
 * @param array<string, mixed> $result Aggregated weather (mutated)
 * @param array<string, array<string, mixed>> $sources Source list from buildSourceList()
 * @param array<string, string|null> $responses Raw HTTP bodies by source key
 * @param array<string, mixed> $airport Airport configuration
 */
function applyDyaconLivePeakGustFromResponses(
    array &$result,
    array $sources,
    array $responses,
    array $airport
): void {
    foreach ($sources as $sourceKey => $source) {
        if (($source['type'] ?? '') !== 'dyaconlive') {
            continue;
        }

        $body = $responses[$sourceKey] ?? null;
        if (!is_string($body) || $body === '') {
            continue;
        }

        $timezone = dyaconliveResolveTimezone($source, $airport);
        $peak = dyaconlivePeakGustTodayFromResponse($body, $timezone);
        if ($peak === null || !isset($peak['value'], $peak['obs_time']) || (float) $peak['value'] <= 0) {
            continue;
        }

        $peakValue = (float) $peak['value'];
        $validation = validateWeatherField('peak_gust', $peakValue, null, [
            'wind_speed' => $result['wind_speed'] ?? null,
        ]);
        if (!($validation['valid'] ?? false)) {
            continue;
        }

        $result['peak_gust_historical'] = $peakValue;
        $result['peak_gust_historical_obs_time'] = (int) $peak['obs_time'];
        return;
    }
}

/**
 * Build list of sources to fetch
 * 
 * All sources are configured in a unified `weather_sources` array.
 * Sources with `backup: true` are only used when other sources fail or are stale.
 * 
 * @param array $airport Airport configuration
 * @return array Source configurations keyed by identifier
 */
function buildSourceList(array $airport): array {
    $sources = [];
    
    if (isset($airport['weather_sources']) && is_array($airport['weather_sources'])) {
        foreach ($airport['weather_sources'] as $index => $source) {
            if (!empty($source['type'])) {
                // Use backup_ prefix for backup sources, source_ for regular sources
                $isBackup = !empty($source['backup']);
                $key = $isBackup ? "backup_{$index}" : "source_{$index}";
                $sources[$key] = $source;
            }
        }
    }
    
    return $sources;
}

/**
 * Fetch from all sources in parallel
 * 
 * @param array $sources Source configurations
 * @param string $airportId Airport ID for logging
 * @param array $airport Airport configuration (timezone for dyaconlive)
 * @return array{responses: array<string, string|null>, skipped_snapshots: array<string, WeatherSnapshot>}
 */
function fetchAllSources(array $sources, string $airportId, array $airport = []): array {
    $mh = curl_multi_init();
    $handles = [];
    $responseHeadersByKey = [];
    $responses = [];
    $skippedSnapshots = [];

    foreach ($sources as $sourceKey => $source) {
        $sourceType = $source['type'];

        // Local-cache push sources: no upstream HTTP
        if ($sourceType === 'davis_weatherlink_live') {
            $snap = davisWeatherlinkLiveResolveSnapshot($airportId, $source, $airport);
            if ($snap !== null && $snap->isValid) {
                $skippedSnapshots[$sourceKey] = $snap;
                recordWeatherSuccess($airportId, $sourceType, $source);
                weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
            } else {
                weatherHealthTrackFetch($airportId, $sourceType, false, null);
            }
            continue;
        }

        if ($sourceType === 'tempest_udp') {
            $snap = tempestUDPResolveSnapshot($airportId, $source, $airport);
            if ($snap !== null && $snap->isValid) {
                $skippedSnapshots[$sourceKey] = $snap;
                recordWeatherSuccess($airportId, $sourceType, $source);
                weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
            } else {
                weatherHealthTrackFetch($airportId, $sourceType, false, null);
            }
            continue;
        }

        if ($sourceType === 'davis_weatherlink_ip') {
            $snap = davisWeatherlinkIPResolveSnapshot($airportId, $source, $airport);
            if ($snap !== null && $snap->isValid) {
                $skippedSnapshots[$sourceKey] = $snap;
                recordWeatherSuccess($airportId, $sourceType, $source);
                weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
            } else {
                weatherHealthTrackFetch($airportId, $sourceType, false, null);
            }
            continue;
        }

        if ($sourceType === 'mqtt') {
            $snap = mqttResolveSnapshot($airportId, $source, $airport);
            if ($snap !== null && $snap->isValid) {
                $skippedSnapshots[$sourceKey] = $snap;
                recordWeatherSuccess($airportId, $sourceType, $source);
                weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
            } else {
                weatherHealthTrackFetch($airportId, $sourceType, false, null);
            }
            continue;
        }

        if ($sourceType === 'wifilogger') {
            $snap = wifiloggerResolveSnapshot($airportId, $source, $airport);
            if ($snap !== null && $snap->isValid) {
                $skippedSnapshots[$sourceKey] = $snap;
                recordWeatherSuccess($airportId, $sourceType, $source);
                weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
            } else {
                weatherHealthTrackFetch($airportId, $sourceType, false, null);
            }
            continue;
        }

        if ($sourceType === 'dyaconlive') {
            $skipped = dyaconliveResolveSkippedSnapshot(
                $airportId,
                $source,
                $airport,
                extractWeatherSourceIndexFromKey($sourceKey)
            );
            if ($skipped !== null && $skipped->isValid) {
                $skippedSnapshots[$sourceKey] = $skipped;
                continue;
            }

            $breakerResult = checkWeatherCircuitBreaker($airportId, $sourceType, $source);
            if (is_array($breakerResult) && ($breakerResult['skip'] ?? false)) {
                weatherHealthTrackCircuitOpen($airportId, $sourceType);
                continue;
            }

            $rateLimit = upstreamRateLimitConsumeForSource($source);
            if (!$rateLimit['allowed']) {
                aviationwx_log('info', 'upstream rate limit skip', [
                    'airport_id' => $airportId,
                    'provider' => $sourceType,
                    'fingerprint_prefix' => $rateLimit['fingerprint_prefix'],
                ], 'app');
                weatherHealthTrackUpstreamThrottleSkip($airportId, $sourceType);
                continue;
            }

            $fetch = dyaconliveFetchDataResponse($source, $airport);
            $httpCode = $fetch['http_code'];
            if (is_int($httpCode) && $httpCode >= 200 && $httpCode < 300 && is_string($fetch['body'])) {
                $responses[$sourceKey] = $fetch['body'];
                recordWeatherSuccess($airportId, $sourceType, $source);
                weatherHealthTrackFetch($airportId, $sourceType, true, $httpCode);
            } else {
                $responses[$sourceKey] = null;
                recordWeatherFailure(
                    $airportId,
                    $sourceType,
                    $httpCode === 401 ? 'permanent' : 'transient',
                    $httpCode,
                    $httpCode === 401 ? 'DyaconLive authentication failed (HTTP 401)' : null,
                    $source,
                    $fetch['response_headers']
                );
                weatherHealthTrackFetch($airportId, $sourceType, false, $httpCode);
            }
            continue;
        }

        // METAR: mock/bulk/HTTP via metarResolveStationResponse (no curl_multi; bulk before HTTP circuit)
        if ($sourceType === 'metar') {
            $stationId = $source['station_id'] ?? '';
            if (!is_string($stationId) || trim($stationId) === '') {
                continue;
            }
            $resolved = metarResolveStationResponse(strtoupper(trim($stationId)), $airportId);
            switch ($resolved['outcome']) {
                case METAR_RESOLVE_OK:
                    if (is_string($resolved['body'])) {
                        $responses[$sourceKey] = $resolved['body'];
                        recordWeatherSuccess($airportId, $sourceType, $source);
                        weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
                    }
                    break;
                case METAR_RESOLVE_THROTTLED:
                    weatherHealthTrackUpstreamThrottleSkip($airportId, $sourceType);
                    break;
                case METAR_RESOLVE_CIRCUIT_OPEN:
                    weatherHealthTrackCircuitOpen($airportId, $sourceType);
                    break;
                case METAR_RESOLVE_HTTP_FAILED:
                case METAR_RESOLVE_INVALID_STATION:
                    $responses[$sourceKey] = null;
                    $metarHttpCode = isset($resolved['http_code']) ? (int) $resolved['http_code'] : null;
                    $metarHeaders = $resolved['response_headers'] ?? null;
                    recordWeatherFailure(
                        $airportId,
                        $sourceType,
                        'transient',
                        $metarHttpCode,
                        null,
                        $source,
                        is_array($metarHeaders) ? $metarHeaders : null
                    );
                    weatherHealthTrackFetch($airportId, $sourceType, false, $metarHttpCode);
                    break;
            }
            continue;
        }

        // MADIS HFMETAR: mock/bulk/HTTP via madisHfmetarResolveStationResponse (bulk before HTTP circuit)
        if ($sourceType === 'madis_hfmetar') {
            $stationId = $source['station_id'] ?? '';
            if (!is_string($stationId) || trim($stationId) === '') {
                continue;
            }
            $resolved = madisHfmetarResolveStationResponse(strtoupper(trim($stationId)), $airportId);
            switch ($resolved['outcome']) {
                case MADIS_HFMETAR_RESOLVE_OK:
                    if (is_string($resolved['body'])) {
                        $responses[$sourceKey] = $resolved['body'];
                        // A slice-cache hit served no upstream request, so it
                        // clears only the per-airport breaker, never the shared
                        // upstream backoff that a 429/503 opened.
                        $successSource = !empty($resolved['from_slice']) ? null : $source;
                        recordWeatherSuccess($airportId, $sourceType, $successSource);
                        weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
                    }
                    break;
                case MADIS_HFMETAR_RESOLVE_THROTTLED:
                    weatherHealthTrackUpstreamThrottleSkip($airportId, $sourceType);
                    break;
                case MADIS_HFMETAR_RESOLVE_CIRCUIT_OPEN:
                    weatherHealthTrackCircuitOpen($airportId, $sourceType);
                    break;
                case MADIS_HFMETAR_RESOLVE_HTTP_FAILED:
                case MADIS_HFMETAR_RESOLVE_INVALID_STATION:
                    $responses[$sourceKey] = null;
                    $madisHttpCode = isset($resolved['http_code']) ? (int) $resolved['http_code'] : null;
                    $madisHeaders = $resolved['response_headers'] ?? null;
                    // A 404 on the current-hour URL is the file not being
                    // published yet, expected near the top of the hour. It is
                    // no-data, not a failure: skip the breaker and health
                    // failure so the staleness model ages it instead.
                    if (!empty($resolved['not_published'])) {
                        aviationwx_log('info', 'madis_hfmetar: current-hour file not published yet', [
                            'airport_id' => $airportId,
                            'http_code' => $madisHttpCode,
                        ], 'app');
                        break;
                    }
                    recordWeatherFailure(
                        $airportId,
                        $sourceType,
                        'transient',
                        $madisHttpCode,
                        null,
                        $source,
                        is_array($madisHeaders) ? $madisHeaders : null
                    );
                    weatherHealthTrackFetch($airportId, $sourceType, false, $madisHttpCode);
                    break;
            }
            continue;
        }

        // Check circuit breaker (non-METAR sources)
        $breakerResult = checkWeatherCircuitBreaker($airportId, $sourceType, $source);
        if (is_array($breakerResult) && ($breakerResult['skip'] ?? false)) {
            weatherHealthTrackCircuitOpen($airportId, $sourceType);
            continue;
        }

        // Build URL
        $url = buildSourceUrl($source, $airport);
        if ($url === null) {
            continue;
        }

        // Per-credential budget (file-backed token bucket); skip this cycle when exhausted
        $rateLimit = upstreamRateLimitConsumeForSource($source);
        if (!$rateLimit['allowed']) {
            aviationwx_log('info', 'upstream rate limit skip', [
                'airport_id' => $airportId,
                'provider' => $sourceType,
                'fingerprint_prefix' => $rateLimit['fingerprint_prefix'],
            ], 'app');
            weatherHealthTrackUpstreamThrottleSkip($airportId, $sourceType);
            continue;
        }
        
        // Get headers for this source
        $headers = buildSourceHeaders($source);

        if (function_exists('isTestMode') && isTestMode() && function_exists('getMockHttpResponse')) {
            $mockBody = getMockHttpResponse($url);
            if (is_string($mockBody) && $mockBody !== '') {
                $responses[$sourceKey] = $mockBody;
                recordWeatherSuccess($airportId, $sourceType, $source);
                weatherHealthTrackFetch($airportId, $sourceType, true, HTTP_STATUS_OK);
                continue;
            }
        }
        
        $responseHeadersByKey[$sourceKey] = [];
        $headerCollector = function ($ch, string $line) use (&$responseHeadersByKey, $sourceKey): int {
            return circuitBreakerCollectCurlHeaderLine($responseHeadersByKey[$sourceKey], $line);
        };

        // Create curl handle
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => defined('CURL_TIMEOUT') ? CURL_TIMEOUT : 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'AviationWX/2.0',
            CURLOPT_FAILONERROR => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => $headerCollector,
        ]);
        
        curl_multi_add_handle($mh, $ch);
        $handles[$sourceKey] = $ch;
    }
    
    // Execute all requests in parallel
    $running = null;
    $startTime = microtime(true);
    $maxTime = defined('CURL_TIMEOUT') ? CURL_TIMEOUT + 5 : 35;
    
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 0.1);
        }
        
        // Prevent infinite loop
        if ((microtime(true) - $startTime) > $maxTime) {
            break;
        }
    } while ($running > 0);
    
    // Collect responses from curl_multi (METAR responses already in $responses)
    $swobAuto404Retries = [];
    foreach ($handles as $sourceKey => $ch) {
        $response = curl_multi_getcontent($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $sourceType = $sources[$sourceKey]['type'];
        
        // swob_auto 404: minute feed not available - retry with standard URL before failing
        if ($sourceType === 'swob_auto' && $httpCode === 404) {
            $swobAuto404Retries[$sourceKey] = $sources[$sourceKey];
            $responses[$sourceKey] = null;
            curl_multi_remove_handle($mh, $ch);
            continue;
        }
        
        // Circuit breaker should only open on API/auth failures (HTTP errors, network issues)
        // Valid responses (2xx) should always pass through, even if data is null/empty
        // The aggregator and staleness system will handle missing/old weather data
        if ($httpCode >= 200 && $httpCode < 300) {
            // Success: API returned valid response (even if weather data is null/empty)
            // Tempest: avoid losing primary data when federation returns empty `obs` but ST still reports (tempest-v1.php).
            if ($sourceType === 'tempest' && is_string($response)) {
                $response = tempestApplyDeviceFallbackIfNeeded($response, $sources[$sourceKey], $airportId);
            }
            $responses[$sourceKey] = $response; // Pass through even if empty - aggregator will handle it
            recordWeatherSuccess($airportId, $sourceType, $sources[$sourceKey]);
            weatherHealthTrackFetch($airportId, $sourceType, true, $httpCode);
        } else {
            // Failure: HTTP error or network issue - trigger circuit breaker
            $responses[$sourceKey] = null;
            recordWeatherFailure(
                $airportId,
                $sourceType,
                'transient',
                $httpCode,
                null,
                $sources[$sourceKey],
                $responseHeadersByKey[$sourceKey] ?? null
            );
            weatherHealthTrackFetch($airportId, $sourceType, false, $httpCode);
        }
        
        curl_multi_remove_handle($mh, $ch);
    }
    
    curl_multi_close($mh);
    
    // Fallback: swob_auto 404 -> try standard (hourly) URL
    foreach ($swobAuto404Retries as $sourceKey => $source) {
        $fallbackUrl = SwobAutoAdapter::buildStandardUrl($source);
        if ($fallbackUrl === null) {
            recordWeatherFailure($airportId, 'swob_auto', 'transient', 404, null, $source);
            weatherHealthTrackFetch($airportId, 'swob_auto', false, 404);
            continue;
        }
        $rateLimit = upstreamRateLimitConsumeForSource($source);
        if (!$rateLimit['allowed']) {
            aviationwx_log('info', 'upstream rate limit skip', [
                'airport_id' => $airportId,
                'provider' => 'swob_auto',
                'fingerprint_prefix' => $rateLimit['fingerprint_prefix'],
                'context' => 'swob_auto_standard_fallback',
            ], 'app');
            weatherHealthTrackUpstreamThrottleSkip($airportId, 'swob_auto');
            continue;
        }
        $fallbackHeaders = [];
        $fallbackHeaderCollector = function ($ch, string $line) use (&$fallbackHeaders): int {
            return circuitBreakerCollectCurlHeaderLine($fallbackHeaders, $line);
        };
        $ch = curl_init($fallbackUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => defined('CURL_TIMEOUT') ? CURL_TIMEOUT : 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'AviationWX/2.0',
            CURLOPT_FAILONERROR => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => buildSourceHeaders($source),
            CURLOPT_HEADERFUNCTION => $fallbackHeaderCollector,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($httpCode >= 200 && $httpCode < 300) {
            $responses[$sourceKey] = $response;
            recordWeatherSuccess($airportId, 'swob_auto', $source);
            weatherHealthTrackFetch($airportId, 'swob_auto', true, $httpCode);
        } else {
            recordWeatherFailure($airportId, 'swob_auto', 'transient', $httpCode, null, $source, $fallbackHeaders);
            weatherHealthTrackFetch($airportId, 'swob_auto', false, $httpCode);
        }
    }
    
    return [
        'responses' => $responses,
        'skipped_snapshots' => $skippedSnapshots,
    ];
}

/**
 * Extract weather_sources array index from fetcher source key (source_0, backup_1, ...).
 */
function extractWeatherSourceIndexFromKey(string $sourceKey): int
{
    if (preg_match('/_(\d+)$/', $sourceKey, $matches)) {
        return (int) $matches[1];
    }

    return 0;
}

/**
 * Build URL for a source
 * 
 * @param array $source Source configuration
 * @param array $airport Airport configuration
 * @return string|null URL or null if invalid
 */
function buildSourceUrl(array $source, array $airport = []): ?string {
    $type = $source['type'] ?? null;
    
    return match($type) {
        'tempest' => TempestAdapter::buildUrl($source),
        'ambient' => AmbientAdapter::buildUrl($source),
        'synopticdata' => SynopticDataAdapter::buildUrl($source),
        'weatherlink_v2' => WeatherLinkV2Adapter::buildUrl($source),
        'weatherlink_v1' => WeatherLinkV1Adapter::buildUrl($source),
        'pwsweather' => PWSWeatherAdapter::buildUrl($source),
        'metar' => MetarAdapter::buildUrl($source),
        'nws' => NwsApiAdapter::buildUrl($source),
        'aviationwx_api' => AviationWXAPIAdapter::buildUrl($source),
        'awosnet' => AwosnetAdapter::buildUrl($source),
        'swob_auto' => SwobAutoAdapter::buildUrl($source),
        'swob_man' => SwobManAdapter::buildUrl($source),
        'dyaconlive' => DyaconLiveAdapter::buildUrl($source, dyaconliveResolveTimezone($source, $airport)),
        'davis_weatherlink_live' => null,
        'wifilogger' => null,
        default => null,
    };
}

/**
 * Build HTTP headers for a source
 * 
 * @param array $source Source configuration
 * @return array HTTP headers array
 */
function buildSourceHeaders(array $source): array {
    $type = $source['type'] ?? null;
    
    return match($type) {
        'weatherlink_v2' => WeatherLinkV2Adapter::getHeaders($source),
        'weatherlink_v1' => WeatherLinkV1Adapter::getHeaders($source),
        'nws' => NwsApiAdapter::getHeaders(),
        'awosnet' => AwosnetAdapter::getHeaders($source),
        default => ['Accept: application/json'],
    };
}

/**
 * Parse response into a WeatherSnapshot
 * 
 * @param array $source Source configuration
 * @param string $response Raw API response
 * @param array $airport Airport configuration
 * @return WeatherSnapshot|null
 */
function parseSourceResponse(array $source, string $response, array $airport): ?WeatherSnapshot {
    $type = $source['type'] ?? null;
    
    return match($type) {
        'tempest' => TempestAdapter::parseToSnapshot($response, $source),
        'ambient' => AmbientAdapter::parseToSnapshot($response, $source),
        'synopticdata' => SynopticDataAdapter::parseToSnapshot($response, $source),
        'weatherlink_v2' => WeatherLinkV2Adapter::parseToSnapshot($response, $source),
        'weatherlink_v1' => WeatherLinkV1Adapter::parseToSnapshot($response, $source),
        'pwsweather' => PWSWeatherAdapter::parseToSnapshot($response, $source),
        'metar' => MetarAdapter::parseToSnapshot($response, $airport, $source),
        'nws' => NwsApiAdapter::parseToSnapshot($response, $source),
        'aviationwx_api' => AviationWXAPIAdapter::parseResponse($response, $source),
        'awosnet' => AwosnetAdapter::parseToSnapshot($response, $source),
        'swob_auto' => SwobAutoAdapter::parseToSnapshot($response, $source),
        'swob_man' => SwobManAdapter::parseToSnapshot($response, $source),
        'dyaconlive' => DyaconLiveAdapter::parseToSnapshot($response, array_merge($source, [
            'timezone' => dyaconliveResolveTimezone($source, $airport),
            'elevation_ft' => $airport['elevation_ft'] ?? null,
        ])),
        'madis_hfmetar' => MadisHfmetarAdapter::parseResponse($response, $source),
        default => null,
    };
}

/**
 * Add calculated fields to weather data (Magnus dewpoint/humidity, flight category, altitudes, solar, timestamps).
 *
 * Delegates to lib/weather/calculator.php and related helpers. Normalizes `last_updated` and `last_updated_iso` so stale
 * or zero aggregate timestamps cannot hide fresher primary or METAR metadata (see normalizeAggregateLastUpdatedTimes).
 *
 * @param array<string, mixed> $data Weather data
 * @param array<string, mixed> $airport Airport configuration
 * @return array<string, mixed> Weather data with calculated fields and normalized display timestamps
 */
function addCalculatedFields(array $data, array $airport): array {
    $dewpointDerivedFromRh = false;

    // Dewpoint from RH when sources omit Td but report humidity (e.g. some PWS JSON paths)
    if (($data['dewpoint'] ?? null) === null &&
        ($data['temperature'] ?? null) !== null &&
        ($data['humidity'] ?? null) !== null) {
        $computedDewpoint = calculateDewpoint($data['temperature'], $data['humidity']);
        if ($computedDewpoint !== null) {
            $data['dewpoint'] = $computedDewpoint;
            $dewpointDerivedFromRh = true;
        }
    }
    
    // RH from dewpoint when humidity is omitted but Td is present
    if (($data['humidity'] ?? null) === null && 
        ($data['temperature'] ?? null) !== null && 
        ($data['dewpoint'] ?? null) !== null) {
        $data['humidity'] = calculateHumidityFromDewpoint($data['temperature'], $data['dewpoint']);
    }
    
    // Temperature conversions (Celsius to Fahrenheit)
    if (($data['temperature'] ?? null) !== null) {
        $data['temperature_f'] = round($data['temperature'] * 9 / 5 + 32, 1);
    } else {
        $data['temperature_f'] = null;
    }
    
    if (($data['dewpoint'] ?? null) !== null) {
        $data['dewpoint_f'] = round($data['dewpoint'] * 9 / 5 + 32, 1);
    } else {
        $data['dewpoint_f'] = null;
    }
    
    // Dewpoint spread
    if (($data['temperature'] ?? null) !== null && ($data['dewpoint'] ?? null) !== null) {
        $data['dewpoint_spread'] = round($data['temperature'] - $data['dewpoint'], 1);
    } else {
        $data['dewpoint_spread'] = null;
    }
    
    // Flight category - use existing calculator
    $data['flight_category'] = calculateFlightCategory($data);
    $data['flight_category_class'] = getFlightCategoryClass($data['flight_category']);
    
    // Pressure/density altitude - use existing calculators
    $data['pressure_altitude'] = calculatePressureAltitude($data, $airport);
    $data['density_altitude'] = calculateDensityAltitude($data, $airport);
    
    // Sunrise/sunset times
    $data['sunrise'] = getSunriseTime($airport);
    $data['sunset'] = getSunsetTime($airport);

    assignCalculatedDewpointObsTime($data, $dewpointDerivedFromRh);

    // Same aggregate last_updated policy as WeatherAggregator; airport UI uses pickObservationUnixTimestamp (JS) for display.
    normalizeAggregateLastUpdatedTimes($data, time());

    return $data;
}

/**
 * Stalest input wins: derived dewpoint is only as fresh as the older of temp and humidity.
 *
 * @param array<string, mixed> $data Weather payload (mutated)
 * @param bool $dewpointDerivedFromRh True when dewpoint was just computed from T/RH
 */
function assignCalculatedDewpointObsTime(array &$data, bool $dewpointDerivedFromRh): void
{
    if (!$dewpointDerivedFromRh || ($data['dewpoint'] ?? null) === null) {
        return;
    }

    $obsMap = $data['_field_obs_time_map'] ?? null;
    if (!is_array($obsMap) || isset($obsMap['dewpoint'])) {
        return;
    }

    $tempObs = $obsMap['temperature'] ?? null;
    $humObs = $obsMap['humidity'] ?? null;
    if (!is_numeric($tempObs) || !is_numeric($humObs)) {
        return;
    }

    $tempObs = (int) $tempObs;
    $humObs = (int) $humObs;
    if ($tempObs <= 0 || $humObs <= 0) {
        return;
    }

    $data['_field_obs_time_map']['dewpoint'] = min($tempObs, $humObs);
}

/**
 * Get CSS class for flight category
 * 
 * @param string|null $category Flight category (VFR, MVFR, IFR, LIFR)
 * @return string CSS class name
 */
function getFlightCategoryClass(?string $category): string {
    if ($category === null) {
        return '';
    }
    return 'status-' . strtolower($category);
}

/**
 * Generate empty weather result
 * 
 * @param string $airportId Airport identifier
 * @return array Empty weather data structure
 */
function emptyWeatherResult(string $airportId): array {
    return [
        'airport_id' => $airportId,
        'temperature' => null,
        'temperature_f' => null,
        'dewpoint' => null,
        'dewpoint_f' => null,
        'dewpoint_spread' => null,
        'humidity' => null,
        'pressure' => null,
        'pressure_altitude' => null,
        'density_altitude' => null,
        'wind_speed' => null,
        'wind_direction' => null,
        'gust_speed' => null,
        'gust_factor' => null,
        'visibility' => null,
        'visibility_greater_than' => false,
        'ceiling' => null,
        'cloud_cover' => null,
        'flight_category' => null,
        'precip_accum' => null,
        'last_updated' => time(),
        'last_updated_iso' => date('c'),
        '_field_obs_time_map' => [],
        '_field_source_map' => [],
        '_field_station_map' => [],
        '_sources_attempted' => 0,
        '_sources_succeeded' => 0,
    ];
}

