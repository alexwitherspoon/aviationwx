<?php
/**
 * Read / write canonical station power JSON cache.
 */

declare(strict_types=1);

require_once __DIR__ . '/../cache-paths.php';
require_once __DIR__ . '/../constants.php';

/**
 * Load decoded station power cache for an airport, or null if missing/invalid.
 *
 * @return array<string,mixed>|null
 */
function loadStationPowerCache(string $airportId): ?array
{
    $path = getStationPowerCachePath($airportId);
    if (!is_readable($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/**
 * Whether cached data is fresh enough to render: fetched_at within product
 * retention and a usable observation time present. A reading that cannot be
 * dated is the raw value nobody can check, so the row is not displayable.
 *
 * @param array<string,mixed> $cache Canonical cache
 */
function stationPowerCacheIsDisplayable(array $cache): bool
{
    if (!isset($cache['fetched_at']) || !is_numeric($cache['fetched_at'])) {
        return false;
    }
    $fetched = (int) $cache['fetched_at'];
    if ($fetched <= 0) {
        return false;
    }
    if (!isset($cache['sample_time_ms']) || !is_numeric($cache['sample_time_ms'])) {
        return false;
    }
    if ((int) $cache['sample_time_ms'] <= 0) {
        return false;
    }
    return (time() - $fetched) <= STATION_POWER_CACHE_MAX_DISPLAY_AGE_SECONDS;
}

/**
 * Whether the cached row is recent enough to keep publishing a time-to-go.
 *
 * Anchors on fetched_at, not sample_time_ms: a failed fetch does not rewrite
 * the cache, so fetched_at freezes at the last successful fetch, while
 * sample_time_ms oscillates with the provider's ring bucketing and would
 * false-positive a healthy site. Past the window the row is a last-known
 * trail, not current, so the dashboard keeps voltage/SOC visible but drops the
 * time-to-go.
 *
 * @param array<string,mixed> $cache Canonical cache
 */
function stationPowerCacheIsCurrent(array $cache): bool
{
    if (!isset($cache['fetched_at']) || !is_numeric($cache['fetched_at'])) {
        return false;
    }
    $fetched = (int) $cache['fetched_at'];
    if ($fetched <= 0) {
        return false;
    }
    return (time() - $fetched) <= STATION_POWER_CURRENCY_WINDOW_SECONDS;
}

/**
 * Atomically write canonical station power JSON.
 *
 * @param array<string,mixed> $canonical
 */
function saveStationPowerCache(string $airportId, array $canonical): bool
{
    $path = getStationPowerCachePath($airportId);
    $dir = dirname($path);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
    }
    $json = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    $tmp = $path . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}
