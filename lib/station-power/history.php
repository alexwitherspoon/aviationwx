<?php
/**
 * Station Power History Storage
 *
 * Maintains a rolling short-term history of DC power buckets per airport for
 * off-grid sites. Buckets live in an object map keyed by grid-aligned bucket
 * timestamp (string, epoch seconds) so upserts for the same period refresh
 * values in place instead of duplicating them.
 *
 * The writer trusts provider-normalized bucket shapes (normalization lives in
 * the provider) and only enforces the ring invariants: valid ts keys, retention
 * pruning, a safety cap, and atomic saves. Gaps stay gaps: a bucket with null
 * fields is a visible hole, never interpolated or zero-filled.
 */

declare(strict_types=1);

require_once __DIR__ . '/../cache-paths.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../logger.php';
require_once __DIR__ . '/../public-api/config.php';

// Maximum buckets to store (safety limit). Retention pruning bounds the ring
// at normal resolutions; this caps pathological windows the same way
// WEATHER_HISTORY_MAX_OBSERVATIONS caps weather history.
define('STATION_POWER_HISTORY_MAX_BUCKETS', 1500);

/**
 * Load the station power history ring for an airport.
 *
 * Returns the default shape when the file is missing, unreadable, or corrupt,
 * so callers never have to special-case a cold ring.
 *
 * @param string $airportId Airport ID
 * @return array Ring with keys: airport_id, provider, updated_at, retention_hours, buckets
 */
function loadStationPowerHistory(string $airportId): array
{
    $file = getStationPowerHistoryCachePath($airportId);

    $default = [
        'airport_id' => $airportId,
        'provider' => null,
        'updated_at' => null,
        'retention_hours' => getPublicApiStationPowerHistoryRetentionHours(),
        'buckets' => [],
    ];

    if (!file_exists($file)) {
        return $default;
    }

    // @ suppresses the read warning; corrupt or unreadable content falls back
    // to the default shape below, which callers handle identically to missing.
    $content = @file_get_contents($file);
    if ($content === false) {
        return $default;
    }

    $data = json_decode($content, true);
    if (!is_array($data)) {
        return $default;
    }

    return array_merge($default, $data);
}

/**
 * Save the station power history ring atomically.
 *
 * Writes a pid-suffixed temp file with LOCK_EX, then renames it into place,
 * mirroring saveStationPowerCache: readers see either the old or the new
 * file, never a partial. ProcessPool dedup keeps one scheduled writer per
 * site, but a manual refresh can overlap it. The read-modify-write is not
 * locked, so a racing writer can drop buckets; the next run refetches them
 * from the 48h window.
 *
 * @param string $airportId Airport ID
 * @param array $history Ring data to save
 * @return bool True on success
 */
function saveStationPowerHistory(string $airportId, array $history): bool
{
    $file = getStationPowerHistoryCachePath($airportId);
    $dir = dirname($file);

    if (!is_dir($dir)) {
        // @ suppresses the mkdir warning; the is_dir recheck below is the
        // real race guard (another worker may have created it first).
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            aviationwx_log('error', 'station power history: failed to create cache dir', [
                'dir' => $dir,
            ], 'app');
            return false;
        }
    }

    $json = json_encode($history, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        aviationwx_log('error', 'station power history: failed to encode history', [
            'airport' => $airportId,
        ], 'app');
        return false;
    }

    $tmp = $file . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        aviationwx_log('error', 'station power history: failed to write file', [
            'file' => $file,
            'airport' => $airportId,
        ], 'app');
        return false;
    }

    // @ suppresses the rename warning; the unlink cleanup below only runs on
    // failure, and the logged error is the signal the worker acts on.
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        aviationwx_log('error', 'station power history: failed to replace file', [
            'file' => $file,
            'airport' => $airportId,
        ], 'app');
        return false;
    }

    return true;
}

/**
 * Merge provider-normalized buckets into the airport ring and save.
 *
 * Buckets are keyed by grid-aligned timestamp; re-upserting the same period
 * refreshes values in place (idempotent). Buckets without a valid numeric ts
 * are skipped. Pruning runs on every write: buckets older than the retention
 * cutoff are dropped, then the safety cap keeps the newest buckets if the
 * count still exceeds it.
 *
 * The provider fetches a window wider than retention, so a missed worker run
 * self-heals from the next run's window. Do not narrow the provider window to
 * retention: that turns a single missed cycle into a permanent ring hole.
 *
 * @param string $airportId Airport ID
 * @param string $provider Provider identifier recorded on the ring file (e.g. 'vrm')
 * @param array $buckets Provider-normalized bucket records, each with a numeric 'ts'
 * @return bool True if the ring was saved
 */
function upsertStationPowerHistory(string $airportId, string $provider, array $buckets): bool
{
    $history = loadStationPowerHistory($airportId);

    if (!isset($history['buckets']) || !is_array($history['buckets'])) {
        $history['buckets'] = [];
    }

    foreach ($buckets as $bucket) {
        if (!is_array($bucket) || !isset($bucket['ts']) || !is_numeric($bucket['ts'])) {
            continue;
        }
        $ts = (int) $bucket['ts'];
        if ($ts <= 0) {
            continue;
        }
        $history['buckets'][(string) $ts] = $bucket;
    }

    $history['provider'] = $provider;
    $history['updated_at'] = time();

    // Keep the effective retention in the file so the ring always reflects the
    // config that pruned it.
    $retentionHours = getPublicApiStationPowerHistoryRetentionHours();
    $history['retention_hours'] = $retentionHours;
    $cutoffTime = time() - ($retentionHours * 3600);

    // Prune on write, same cutoff rule as weather history (ts >= cutoff is
    // kept). Malformed rows from older file versions are dropped here too.
    foreach ($history['buckets'] as $key => $bucket) {
        if (!is_array($bucket)
            || !isset($bucket['ts'])
            || !is_numeric($bucket['ts'])
            || (int) $bucket['ts'] < $cutoffTime
        ) {
            unset($history['buckets'][$key]);
        }
    }

    // Safety cap: keep the newest buckets. krsort puts newest first, slice
    // keeps them, ksort restores chronological order for stable file bytes.
    if (count($history['buckets']) > STATION_POWER_HISTORY_MAX_BUCKETS) {
        krsort($history['buckets'], SORT_NUMERIC);
        $history['buckets'] = array_slice($history['buckets'], 0, STATION_POWER_HISTORY_MAX_BUCKETS, true);
    }
    ksort($history['buckets'], SORT_NUMERIC);

    return saveStationPowerHistory($airportId, $history);
}