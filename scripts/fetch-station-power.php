<?php
/**
 * Station power fetcher (scheduler worker). Writes canonical cache and rolling
 * history ring per airport.
 *
 * The scheduler runs this with --worker; you can run the same command manually for an immediate
 * refresh instead of waiting for the next scheduler cycle.
 *
 * Usage:
 *   php fetch-station-power.php --worker <airport_id>
 *   php fetch-station-power.php --help
 *
 * Docker (from repo root, containers up):
 *   make station-power-fetch AIRPORT=2u7
 */

declare(strict_types=1);

// Test seam, mirrors tests/bootstrap.php: the PHPUnit bootstrap may redirect the
// cache base to a disposable directory via TEST_CACHE_DIR. A worker subprocess
// does not load that bootstrap, so it honors the same variable here, before
// cache-paths.php locks CACHE_BASE_DIR, and sees the cache the parent seeded.
// Production never sets TEST_CACHE_DIR, so this is a no-op outside tests.
$testCacheDir = getenv('TEST_CACHE_DIR');
if (is_string($testCacheDir) && $testCacheDir !== '' && !defined('CACHE_BASE_DIR')) {
    define('CACHE_BASE_DIR', rtrim($testCacheDir, '/'));
}

// Test seam, mirrors the log redirect tests/bootstrap.php sets up: the
// bootstrap points AVIATIONWX_LOG_DIR at a disposable directory, but a
// worker subprocess does not load that bootstrap. Honor TEST_LOG_DIR here,
// before lib/logger.php locks the production default. Production never
// sets TEST_LOG_DIR, so this is a no-op outside tests.
$testLogDir = getenv('TEST_LOG_DIR');
if (is_string($testLogDir) && $testLogDir !== '' && !defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', rtrim($testLogDir, '/'));
}

require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../lib/cache-paths.php';
require_once __DIR__ . '/../lib/station-power/StationPowerRegistry.php';
require_once __DIR__ . '/../lib/station-power/station-power-cache.php';
require_once __DIR__ . '/../lib/station-power/history.php';

$isWorkerMode = false;
$workerAirportId = null;

if (PHP_SAPI === 'cli' && isset($argv) && is_array($argv)) {
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        fwrite(STDOUT, "Usage: php fetch-station-power.php --worker <airport_id>\n\n");
        fwrite(STDOUT, "Fetches station power for one airport and writes cache/station-power/<airport_id>.json\n");
        fwrite(STDOUT, "plus the rolling history ring in cache/station-power-history/<airport_id>.json.\n");
        fwrite(STDOUT, "Same command the scheduler uses; run anytime for a manual refresh.\n");
        fwrite(STDOUT, "Requires station_power in config and limited_availability for that airport.\n");
        exit(0);
    }
    if (isset($argv[1]) && $argv[1] === '--worker' && isset($argv[2])) {
        $isWorkerMode = true;
        $workerAirportId = $argv[2];
    }
}

/**
 * Fetch station power for one airport and write cache on success.
 *
 * @return bool True on success or intentional skip
 * @throws StationPowerVrmThrottledException local skip decision: shared
 *   bucket empty within budget, or credential breaker open (entry check or
 *   the re-check after a token is taken)
 */
function processAirportStationPower(string $airportId, string $invocationId, bool $expectFailures = false): bool
{
    $config = loadConfig();
    if ($config === null || !isset($config['airports'][$airportId])) {
        aviationwx_log('error', 'station_power fetch: airport not found', [
            'invocation_id' => $invocationId,
            'airport' => $airportId,
        ], 'app');
        return false;
    }

    $airport = $config['airports'][$airportId];
    if (!is_array($airport)) {
        return false;
    }

    if (!shouldFetchStationPowerForAirport($airport)) {
        return true;
    }

    $stationPower = $airport['station_power'];
    if (!is_array($stationPower)) {
        return true;
    }

    $airportTz = isset($airport['timezone']) && is_string($airport['timezone']) ? $airport['timezone'] : null;
    $result = StationPowerRegistry::fetchWithHistory($stationPower, $airportTz);
    // A null here is a genuine failure: the provider's two skip signals (open
    // breaker, empty bucket) throw StationPowerVrmThrottledException instead,
    // which the catch below maps to exit 2. Stats failures, decode failures,
    // and missing config return null, and those are real failures.
    if ($result === null || !isset($result['canonical']) || !is_array($result['canonical'])) {
        $level = $expectFailures ? 'info' : 'warning';
        aviationwx_log($level, 'station_power fetch: upstream failed; retaining prior cache if any', [
            'invocation_id' => $invocationId,
            'airport' => $airportId,
        ], 'app');
        return false;
    }

    $canonical = $result['canonical'];

    if (!saveStationPowerCache($airportId, $canonical)) {
        $level = $expectFailures ? 'info' : 'error';
        aviationwx_log($level, 'station_power fetch: failed to write cache', [
            'invocation_id' => $invocationId,
            'airport' => $airportId,
        ], 'app');
        return false;
    }

    $historyBuckets = isset($result['history_buckets']) && is_array($result['history_buckets'])
        ? $result['history_buckets']
        : [];

    // An empty bucket list means the stats response carried nothing normalizable;
    // skip the write rather than bump updated_at with no data. The next run's
    // 48h window covers any gap.
    if ($historyBuckets !== []) {
        // Registry guarantees a non-empty provider ('vrm') when buckets come
        // back, plus the installation id those buckets belong to. The id lets
        // the ring drop a predecessor installation's buckets instead of
        // merging two provenances into one file.
        $provider = (string) ($result['provider'] ?? '');
        $installationId = isset($result['installation_id']) && is_numeric($result['installation_id'])
            ? (int) $result['installation_id']
            : null;
        if (!upsertStationPowerHistory($airportId, $provider, $historyBuckets, $installationId)) {
            $level = $expectFailures ? 'info' : 'error';
            aviationwx_log($level, 'station_power fetch: failed to write history ring', [
                'invocation_id' => $invocationId,
                'airport' => $airportId,
                'buckets' => count($historyBuckets),
            ], 'app');
            return false;
        }
    }

    aviationwx_log('info', 'station_power fetch: success', [
        'invocation_id' => $invocationId,
        'airport' => $airportId,
        'history_buckets' => count($historyBuckets),
    ], 'app');

    return true;
}

if ($isWorkerMode) {
    if ($workerAirportId === null || $workerAirportId === '' || !validateAirportId($workerAirportId)) {
        aviationwx_log('error', 'station_power fetch: invalid airport ID', [
            'airport' => $workerAirportId,
        ], 'app');
        exit(1);
    }

    $config = loadConfig(false);
    // Only unlisted airports make failures expected. Maintenance is deliberately
    // excluded: station power keeps fetching during maintenance (a UI banner
    // only), so a maintenance-window failure is still a real failure. fetch-weather
    // treats maintenance differently; the asymmetry is intentional.
    $expectFailures = false;
    if ($config && isset($config['airports'][$workerAirportId]) && is_array($config['airports'][$workerAirportId])) {
        $expectFailures = isAirportUnlisted($config['airports'][$workerAirportId]);
    }

    // Credential breaker pre-check: exit 2 (skip, non-failure for the pool)
    // before any HTTP call while the shared VRM token breaker is open. One
    // token serves every site on the account, so an open breaker pauses all
    // of them together.
    if ($config
        && isset($config['airports'][$workerAirportId])
        && is_array($config['airports'][$workerAirportId])
        && isset($config['airports'][$workerAirportId]['station_power'])
        && is_array($config['airports'][$workerAirportId]['station_power'])
        && StationPowerRegistry::credentialBreakerOpen($config['airports'][$workerAirportId]['station_power'])
    ) {
        aviationwx_log('info', 'station_power fetch: VRM credential breaker open; skipping', [
            'airport' => $workerAirportId,
        ], 'app');
        exit(2);
    }

    require_once __DIR__ . '/../lib/worker-timeout.php';
    initWorkerTimeout(null, "station_power_{$workerAirportId}");

    $invocationId = aviationwx_get_invocation_id();
    try {
        $success = processAirportStationPower($workerAirportId, $invocationId, $expectFailures);
    } catch (StationPowerVrmThrottledException $e) {
        // Local rate-limit skip decision, not an upstream failure: the shared
        // bucket stayed empty within budget, or the credential breaker opened
        // between the pre-check and the fetch. Exit 2 so the pool does not
        // count it as a failed fetch. The throw site already logged detail.
        aviationwx_log('info', 'station_power fetch: skipped, local rate-limit decision', [
            'airport' => $workerAirportId,
            'reason' => $e->getMessage(),
        ], 'app');
        exit(2);
    }
    exit($success ? 0 : ($expectFailures ? 2 : 1));
}

fwrite(STDERR, "Usage: php fetch-station-power.php --worker <airport_id>\n");
fwrite(STDERR, "Try --help for more. (Manual refresh uses the same --worker invocation as the scheduler.)\n");
// Usage errors are failures, not skips: exit 2 is reserved for the pool's skip
// classification (breaker open, throttle, expected failure). Matches the
// invalid-airport-ID path above.
exit(1);
