<?php
/**
 * PHPUnit Bootstrap
 * Sets up test environment and includes required files
 */

// Set default timezone to UTC for deterministic test timestamps
// Tests use gmdate() and mktime() which rely on this timezone
date_default_timezone_set('UTC');

// Define the test log directory before lib/logger.php is loaded. logger.php
// defaults AVIATIONWX_LOG_DIR to the production /var/log/aviationwx when
// nothing is defined yet, and CI runners are not root and cannot create that
// directory, so a locked production default silently drops every log write
// and log assertions read an empty file. The PHPUnit binary loads
// vendor/autoload.php before this bootstrap runs, so anything listed in
// composer autoload.files wins this race. That is why lib/logger.php (and
// lib/rate-limit.php, which requires it) stay out of autoload.files.
if (!defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', sys_get_temp_dir() . '/aviationwx_test_logs');
}
if (!defined('AVIATIONWX_LOG_FILE')) {
    define('AVIATIONWX_LOG_FILE', AVIATIONWX_LOG_DIR . '/app.log');
}

// Ensure Composer autoloader is available (required for PHPUnit)
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
} else {
    echo 'Please run "composer install" to install dependencies.' . PHP_EOL;
    exit(1);
}

// Stateful HTTP fixtures require an explicitly shared, disposable cache path.
$testCacheDir = getenv('TEST_CACHE_DIR');
if (is_string($testCacheDir) && $testCacheDir !== '' && !defined('CACHE_BASE_DIR')) {
    define('CACHE_BASE_DIR', rtrim($testCacheDir, '/'));
}

// Override metrics cache directories for testing (must be before cache-paths.php is loaded)
// This prevents tests from writing to production cache directories
if (!defined('CACHE_METRICS_DIR')) {
    define('CACHE_METRICS_DIR', sys_get_temp_dir() . '/aviationwx_test_metrics');
}
if (!defined('CACHE_METRICS_HOURLY_DIR')) {
    define('CACHE_METRICS_HOURLY_DIR', CACHE_METRICS_DIR . '/hourly');
}
if (!defined('CACHE_METRICS_DAILY_DIR')) {
    define('CACHE_METRICS_DAILY_DIR', CACHE_METRICS_DIR . '/daily');
}
if (!defined('CACHE_METRICS_WEEKLY_DIR')) {
    define('CACHE_METRICS_WEEKLY_DIR', CACHE_METRICS_DIR . '/weekly');
}

// Create test log directory and log files
@mkdir(AVIATIONWX_LOG_DIR, 0755, true);
@touch(AVIATIONWX_LOG_DIR . '/user.log');
@touch(AVIATIONWX_LOG_DIR . '/app.log');

// Create test metrics directories
@mkdir(CACHE_METRICS_HOURLY_DIR, 0755, true);
@mkdir(CACHE_METRICS_DAILY_DIR, 0755, true);
@mkdir(CACHE_METRICS_WEEKLY_DIR, 0755, true);

// Include core application files for testing (only those that don't have endpoint logic)
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/cache-paths.php';
@mkdir(CACHE_METRICS_SPILL_DIR, 0755, true);
require_once __DIR__ . '/../lib/rate-limit.php';
require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../lib/operations-snapshot.php';
require_once __DIR__ . '/../api/weather.php'; // api/weather.php now has a conditional to prevent endpoint execution
require_once __DIR__ . '/../lib/seo.php'; // SEO utilities for testing

// Load test helpers (must be loaded before test files that use them)
if (file_exists(__DIR__ . '/Helpers/TestHelper.php')) {
    require_once __DIR__ . '/Helpers/TestHelper.php';
}

// Ensure the test airports.json is used if CONFIG_PATH is not set
// Note: airports.json is NOT in repository - only exists on production host
// CI (GitHub Actions) never has access to airports.json, so tests use fixtures
if (!getenv('CONFIG_PATH') && file_exists(__DIR__ . '/Fixtures/airports.json.test')) {
    putenv('CONFIG_PATH=' . __DIR__ . '/Fixtures/airports.json.test');
}

/**
 * Check if we're running in CI (GitHub Actions)
 * 
 * @return bool True if running in CI, false otherwise
 */
function isRunningInCI(): bool {
    return getenv('CI') === 'true' || getenv('GITHUB_ACTIONS') === 'true';
}

/**
 * Clean test-affected cache files
 * 
 * Removes all cache files that tests create or modify:
 * - Circuit breaker state (backoff.json)
 * - Weather cache files (weather_*.json)
 * - Webcam images (webcams/*.jpg, *.webp)
 * - METAR bulk station JSON under cache/metar-bulk/stations/
 * - Partner logo cache files (partners/* under CACHE_PARTNERS_DIR)
 * - Partner logo luminance metadata (partners/lum/{prefix}/{hash}.json)
 * - Daily tracking files (peak_gusts.json, temp_extremes.json)
 * - Outage detection files (outage_*.json)
 * - Rate limit files (rate_limits/{prefix}/*.json)
 * - Test backup files (*.backup)
 * 
 * Preserves reference data files (mappings, ourairports data, push_webcams)
 */
function cleanTestCache(): void {
    $cacheDir = CACHE_BASE_DIR;
    if (!is_dir($cacheDir)) {
        return;
    }
    
    // Files to clean (test-affected)
    $filesToClean = [
        CACHE_BACKOFF_FILE,
        CACHE_PEAK_GUSTS_FILE,
        CACHE_TEMP_EXTREMES_FILE,
        CACHE_AIRPORT_COUNTRY_RESOLUTION_FILE,
        CACHE_RUNWAY_FUSION_FILE,
        CACHE_OPERATIONS_SNAPSHOT_FILE,
    ];
    
    // Patterns to clean (weather in CACHE_WEATHER_DIR, outage in CACHE_BASE_DIR)
    $weatherPatterns = [
        CACHE_WEATHER_DIR . '/*.json',
        $cacheDir . '/outage_*.json',
    ];
    
    $rateLimitPatterns = [
        CACHE_RATE_LIMITS_DIR . '/*/*.json',
    ];
    
    // Patterns to clean in base cache directory
    $basePatterns = [
        $cacheDir . '/*.backup',
    ];
    
    // Clean specific files
    foreach ($filesToClean as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    
    // Clean files matching weather patterns
    foreach ($weatherPatterns as $pattern) {
        $files = glob($pattern);
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
    
    // Clean files matching rate limit patterns
    foreach ($rateLimitPatterns as $pattern) {
        $files = glob($pattern);
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    // Partner logo cache files (flat hash.ext under CACHE_PARTNERS_DIR)
    $partnerPattern = CACHE_PARTNERS_DIR . '/*';
    $partnerFiles = glob($partnerPattern);
    if ($partnerFiles !== false) {
        foreach ($partnerFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    $partnerLumPattern = CACHE_PARTNERS_LUM_DIR . '/*/*.json';
    $partnerLumFiles = glob($partnerLumPattern);
    if ($partnerLumFiles !== false) {
        foreach ($partnerLumFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    // METAR bulk slices under cache/metar-bulk/ (tests may create these)
    $metarBulkPatterns = [
        CACHE_METAR_BULK_DIR . '/stations/*.json',
        CACHE_METAR_BULK_DIR . '/tmp/*',
    ];
    foreach ($metarBulkPatterns as $pattern) {
        $files = glob($pattern);
        if ($files !== false) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }
    if (is_file(CACHE_METAR_BULK_DIR . '/refresh.lock')) {
        @unlink(CACHE_METAR_BULK_DIR . '/refresh.lock');
    }

    // Clean files matching base patterns
    foreach ($basePatterns as $pattern) {
        $files = glob($pattern);
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
    
    // Clean webcams directory (date/hour structure: airport/cam/YYYY-MM-DD/HH/*.{jpg,webp,tmp})
    $webcamsDir = CACHE_WEBCAMS_DIR;
    if (is_dir($webcamsDir)) {
        $webcamPatterns = [
            $webcamsDir . '/*/*/*/*/*.jpg',
            $webcamsDir . '/*/*/*/*/*.jpeg',
            $webcamsDir . '/*/*/*/*/*.webp',
            $webcamsDir . '/*/*/*.tmp',
        ];
        foreach ($webcamPatterns as $pattern) {
            $files = glob($pattern);
            if ($files !== false) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
        }
    }
    
    // Clean .DS_Store files (macOS system files)
    $dsStore = $cacheDir . '/.DS_Store';
    if (is_file($dsStore)) {
        @unlink($dsStore);
    }
}

/**
 * Clean test result files (local dev only, not in CI)
 * 
 * Removes all test result files generated by PHPUnit and Playwright:
 * - PHPUnit coverage reports (coverage/, *.coverage.xml)
 * - PHPUnit JUnit results (*-results.xml)
 * - PHPUnit cache (.phpunit.cache/, .phpunit.result.cache)
 * - Playwright reports (playwright-report/, playwright-results.json, test-results/)
 * 
 * Does NOT clean in CI - CI needs these files for artifact uploads
 */
function cleanTestResultFiles(): void {
    // Don't clean in CI - CI needs these files for artifact uploads
    if (isRunningInCI()) {
        return;
    }
    
    $baseDir = __DIR__ . '/..';
    
    // PHPUnit coverage and cache directories
    $phpunitDirs = [
        $baseDir . '/coverage',
        $baseDir . '/.phpunit.cache',
    ];
    
    foreach ($phpunitDirs as $dir) {
        if (is_dir($dir)) {
            // Recursively delete directory
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getRealPath());
                } else {
                    @unlink($file->getRealPath());
                }
            }
            @rmdir($dir);
        }
    }
    
    // PHPUnit cache file
    $phpunitCacheFile = $baseDir . '/.phpunit.result.cache';
    if (is_file($phpunitCacheFile)) {
        @unlink($phpunitCacheFile);
    }
    
    // PHPUnit XML result files
    $xmlPatterns = [
        $baseDir . '/*-results.xml',
        $baseDir . '/*-coverage.xml',
        $baseDir . '/coverage.xml',
    ];
    
    foreach ($xmlPatterns as $pattern) {
        $files = glob($pattern);
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
    
    // Playwright test results
    $playwrightFiles = [
        $baseDir . '/tests/Browser/playwright-report',
        $baseDir . '/tests/Browser/playwright-results.json',
        $baseDir . '/tests/Browser/test-results',
    ];
    
    foreach ($playwrightFiles as $path) {
        if (is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            // Recursively delete directory
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getRealPath());
                } else {
                    @unlink($file->getRealPath());
                }
            }
            @rmdir($path);
        }
    }
}

/**
 * Clean temporary test files in system temp directory
 * 
 * Removes temporary files and directories created by tests:
 * - aviationwx_test_* directories
 * - webcam_*_test_* files
 * - test_webcam_fetch_* files
 * - aviationwx_test_logs directory
 */
function cleanTestTempFiles(): void {
    $tempDir = sys_get_temp_dir();
    
    // Clean test log directory
    $testLogDir = $tempDir . '/aviationwx_test_logs';
    if (is_dir($testLogDir)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testLogDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getRealPath());
            } else {
                @unlink($file->getRealPath());
            }
        }
        @rmdir($testLogDir);
    }
    
    // Clean test metrics directory
    $testMetricsDir = $tempDir . '/aviationwx_test_metrics';
    if (is_dir($testMetricsDir)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testMetricsDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getRealPath());
            } else {
                @unlink($file->getRealPath());
            }
        }
        @rmdir($testMetricsDir);
    }
    
    // Clean test temporary directories (aviationwx_test_*)
    $testDirs = glob($tempDir . '/aviationwx_test_*', GLOB_ONLYDIR);
    foreach ($testDirs as $dir) {
        if (is_dir($dir)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getRealPath());
                } else {
                    @unlink($file->getRealPath());
                }
            }
            @rmdir($dir);
        }
    }
    
    // Clean webcam test files
    $webcamPatterns = [
        $tempDir . '/webcam_*_test_*',
        $tempDir . '/test_webcam_fetch_*',
    ];
    
    foreach ($webcamPatterns as $pattern) {
        $files = glob($pattern);
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}

/**
 * Seed mock webcam data for integration tests
 * 
 * Creates mock webcam images in the cache directory so integration tests
 * that hit a live server have data to work with. Essential for:
 * - Push webcam airports (no automatic image fetching)
 * - Test environments without external webcam access
 * 
 * Creates the full file structure expected by getWebcamMetadata():
 * - {YYYY-MM-DD}/{HH}/{timestamp}_original.jpg (original image in date/hour subdir)
 * - {YYYY-MM-DD}/{HH}/{timestamp}_{height}.jpg (variant)
 * - original.jpg symlink -> {date}/{hour}/{timestamp}_original.jpg
 * - current.jpg symlink -> {date}/{hour}/{timestamp}_{height}.jpg
 * - state.json (push webcam state)
 * 
 * @param array $airports List of airport IDs to seed (default: ['kspb'])
 * @param int $webcamsPerAirport Number of webcams to seed per airport
 * @param int $width Source image width in pixels (default: 640)
 * @param int $height Source image height in pixels (default: 480)
 * @param int|null $timestamp Frame timestamp, defaults to now
 */
function seedMockWebcamData(array $airports = ['kspb'], int $webcamsPerAirport = 2, int $width = 640, int $height = 480, ?int $timestamp = null): void {
    require_once __DIR__ . '/../lib/mock-webcam.php';
    require_once __DIR__ . '/../lib/cache-paths.php';
    
    $timestamp = $timestamp ?? time();
    
    foreach ($airports as $airportId) {
        for ($camIndex = 0; $camIndex < $webcamsPerAirport; $camIndex++) {
            $camDir = getWebcamCameraDir($airportId, $camIndex);
            if (!is_dir($camDir)) {
                @mkdir($camDir, 0755, true);
            }
            
            $imageData = generateMockWebcamImage($airportId, $camIndex, $width, $height);
            $framesDir = getWebcamFramesDir($airportId, $camIndex, $timestamp);
            if (!is_dir($framesDir)) {
                @mkdir($framesDir, 0755, true);
            }
            $subdir = getWebcamFramesSubdir($timestamp);
            $originalBasename = $timestamp . '_original.jpg';
            $variantBasename = $timestamp . '_' . $height . '.jpg';
            
            @file_put_contents($framesDir . '/' . $originalBasename, $imageData);
            @file_put_contents($framesDir . '/' . $variantBasename, $imageData);
            
            $originalSymlink = $camDir . '/original.jpg';
            if (is_link($originalSymlink)) {
                @unlink($originalSymlink);
            }
            @symlink($subdir . '/' . $originalBasename, $originalSymlink);
            $currentPath = $camDir . '/current.jpg';
            if (is_link($currentPath)) {
                @unlink($currentPath);
            }
            @symlink($subdir . '/' . $variantBasename, $currentPath);
            $statePath = $camDir . '/state.json';
            $stateData = json_encode([
                'last_processed' => $timestamp,
                'last_filename' => $timestamp . '_original.jpg',
                'source' => 'mock_test_data'
            ], JSON_PRETTY_PRINT);
            @file_put_contents($statePath, $stateData);
        }
    }
}

/**
 * Seed mock weather cache data for integration tests
 *
 * cleanTestCache() removes weather cache files at startup, and the scheduler
 * that normally repopulates them runs on its own refresh interval. Tests that
 * fetch the airport dashboard over HTTP in that window render an empty
 * "Weather data at this airport from" section, because the page reads the
 * cache directly. This mirrors the app's mock path: generateMockWeatherData()
 * derives _field_source_map / _field_station_map from the airport's
 * weather_sources, and we write the result where the dashboard reads it so
 * attribution renders deterministically.
 *
 * @param array $airportIds List of airport IDs to seed (default: ['kspb'])
 */
function seedMockWeatherData(array $airportIds = ['kspb']): void {
    foreach ($airportIds as $airportId) {
        $result = findAirportByIdentifier($airportId);
        if ($result === null || !isset($result['airport']) || !isset($result['airportId'])) {
            continue;
        }

        $airport = $result['airport'];
        $resolvedAirportId = $result['airportId'];

        $weather = generateMockWeatherData($resolvedAirportId, $airport);
        // Both staleness layers read this key. Server-side, an empty per-field map
        // falls back to source-level timestamps, keeping the mock's fresh fields
        // intact in rendered HTML. The frontend treats a missing entry as stale
        // (browser-only; these tests assert server HTML). Seed the key so the
        // shape is present.
        $weather['_field_obs_time_map'] = [];

        ensureCacheDir(CACHE_WEATHER_DIR);
        @file_put_contents(getWeatherCachePath($resolvedAirportId), json_encode($weather));
    }
}

/**
 * Pre-warm the derived system-health cache for integration tests
 *
 * The status page reads CACHE_SYSTEM_HEALTH_FILE through
 * getCachedDataBackgroundFirst(). In the web process (apache2handler) synchronous
 * compute is disabled, so a cold cache, or the zero-count envelope the scheduler
 * snapshots from an empty cache at container start, renders an empty component list
 * and the status-page assertions fail. The scheduler re-warms the file on a 120s
 * cycle, but that is a race against test start. Recompute here, after the
 * webcam/weather seeding, so the envelope reflects the seeded cache state from the
 * first ?status=1 request. Mirrors the system-health write path of
 * scripts/fetch-status-health.php, the scheduler's pre-warm worker (that worker
 * also seeds the public API and airport health caches; out of scope here).
 */
function seedStatusHealthCache(): void {
    require_once __DIR__ . '/../lib/status-checks.php';
    require_once __DIR__ . '/../lib/cached-data-loader.php';

    $systemHealth = checkSystemHealth();
    persistCachedDataEnvelope('status_system_health', CACHE_SYSTEM_HEALTH_FILE, $systemHealth, STATUS_HEALTH_CACHE_TTL);
}

/**
 * Seed the OurAirports identity cache for integration tests
 *
 * The airport 404 page renders the "real airport, not in network" section, with
 * its email CTAs, only when isValidRealAirport() recognizes the code. XXXX (North
 * Pole Santa Airport) is recognized solely through the OurAirports identity JSON,
 * which scripts/fetch-ourairports-bulk.php builds from airports.csv. The scheduler
 * runs that bulk fetch asynchronously after container start, so on a cold stack the
 * identity JSON is not there yet. Without it, neither the legacy ICAO list fallback
 * nor the METAR fallback (consulted only when the ICAO list is unavailable)
 * recognizes XXXX, so the first ?airport=xxxx request renders "Did You Mean"
 * with no mailto. Seed a minimal CSV carrying the real XXXX row and run the
 * production ingest so identity data is present from the first request. Skipped when
 * the identity JSON already exists, so a warm stack keeps the scheduler's data.
 * The seeded row is the upstream airports.csv row for 613725, trimmed to the
 * columns the identity parser reads; it resolves fields by header name, so
 * the dropped tail does not matter. The scheduler's bulk fetch may replace
 * the seeded file mid-suite; because the row is a real upstream row, the
 * re-ingest keeps recognizing XXXX either way.
 */
function seedOurAirportsIdentityCache(): void {
    require_once __DIR__ . '/../lib/ourairports/ingest-airports.php';

    if (is_readable(CACHE_OURAIRPORTS_FILE)) {
        return;
    }

    if (!is_readable(CACHE_OURAIRPORTS_AIRPORTS_CSV)) {
        ensureCacheDir(CACHE_OURAIRPORTS_DIR);
        $csv = 'id,ident,type,name,latitude_deg,longitude_deg,elevation_ft,continent,iso_country,iso_region,municipality,scheduled_service,icao_code,iata_code,gps_code,local_code' . "\n"
            . '613725,"GL-0021","large_airport","North Pole Santa Airport",90,0,,"NA","GL","GL-U-A","North Pole","yes","XXXX","XXX",,' . "\n";
        if (@file_put_contents(CACHE_OURAIRPORTS_AIRPORTS_CSV, $csv) === false) {
            fwrite(STDERR, "seedOurAirportsIdentityCache: could not write the seeded airports.csv; the XXXX 404 tests will not recognize the code\n");
        }
    }

    if (!ingestOurAirportsIdentityFromDisk()) {
        fwrite(STDERR, "seedOurAirportsIdentityCache: identity ingest failed; the XXXX 404 tests will not recognize the code\n");
    }
}

// Clean before tests start (ensures clean, repeatable test state)
if (getenv('APP_ENV') === 'testing') {
    cleanTestCache();
    cleanTestResultFiles();
    cleanTestTempFiles();
    
    // Seed mock webcam data for integration tests
    // This ensures push webcam airports have data available
    seedMockWebcamData(['kspb'], 2);
    
    // Seed mock weather cache so the dashboard's data-source attribution
    // renders for tests that fetch the airport page over HTTP
    seedMockWeatherData(['kspb']);

    // Seed the OurAirports identity JSON so the airport 404 page recognizes XXXX
    // (North Pole Santa Airport) as a real airport from the first request, instead
    // of racing the scheduler's async bulk fetch that normally populates it
    seedOurAirportsIdentityCache();

    // Recompute the derived system-health cache against the seeded webcam/weather
    // data. The scheduler pre-warms this file on a 120s cycle, but the web process
    // never computes synchronously, so a cold or zero-count envelope renders an
    // empty component list. Warming here makes ?status=1 deterministic from the
    // first request instead of waiting on the scheduler.
    seedStatusHealthCache();
}

// Register cleanup after tests (allows normal operation to resume)
register_shutdown_function(function() {
    if (getenv('APP_ENV') === 'testing') {
        cleanTestCache();
        cleanTestResultFiles();
        cleanTestTempFiles();
    }
});

