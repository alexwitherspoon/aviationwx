<?php
/**
 * Status Page Health Checks
 * 
 * All health check functions for the status page system.
 * Extracted from pages/status.php for reusability and maintainability.
 * 
 * These functions can be used by:
 * - Status page (pages/status.php)
 * - CLI monitoring tools
 * - External health check scripts
 * - Prometheus exporters
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/cache-paths.php';
require_once __DIR__ . '/cached-data-loader.php';
require_once __DIR__ . '/process-utils.php';
require_once __DIR__ . '/webcam-metadata.php';
require_once __DIR__ . '/webcam-variant-manifest.php';
require_once __DIR__ . '/webcam-image-metrics.php';
require_once __DIR__ . '/weather/utils.php';
require_once __DIR__ . '/circuit-breaker.php';
require_once __DIR__ . '/runways.php';
require_once __DIR__ . '/runway-fusion.php';
require_once __DIR__ . '/variant-health.php';
require_once __DIR__ . '/weather-health.php';
require_once __DIR__ . '/notam-health.php';
require_once __DIR__ . '/weather/outage-detection.php';

/**
 * Human-readable copy for a sensor/logger health reason code (issue #455).
 *
 * @param string $reason Reason code from a sourceHealth atom ('', 'sensor_silent', 'station_silent')
 * @return string Display message; empty when the source is healthy
 */
function getSourceHealthReasonMessage(string $reason): string {
    switch ($reason) {
        case 'sensor_silent':
            return 'Outdoor sensor not reporting';
        case 'station_silent':
            return 'No sensor or logger data';
        default:
            return '';
    }
}

/**
 * Check system health
 * 
 * @return array {
 *   'components' => array<string, array{
 *     'name' => string,
 *     'status' => 'operational'|'degraded'|'down',
 *     'message' => string,
 *     'lastChanged' => int,
 *     'services'?: array
 *   }>
 * }
 */
function checkSystemHealth(): array {
    $health = [
        'components' => []
    ];
    
    $resolvedConfigPath = resolveAirportsConfigFilePath();
    $configReadable = $resolvedConfigPath !== null && is_readable($resolvedConfigPath);
    $config = null;
    $configValid = false;
    if ($configReadable) {
        $config = loadConfig(false); // Don't use cache for status check
        $configValid = $config !== null;
    }

    $configSha256ForStatus = '';
    if ($resolvedConfigPath !== null && is_readable($resolvedConfigPath)) {
        // @ suppresses fopen warnings if the path flips unreadable between is_readable and read (TOCTOU).
        // A 0-byte file reads as '', not false, so hash it: loadConfig publishes
        // the empty-string digest before the JSON parse fails, and the read path
        // withholds on that digest. A 0-byte config is invalid, so degrading is
        // the right verdict.
        $rawCfgForSha = @file_get_contents($resolvedConfigPath);
        if ($rawCfgForSha !== false) {
            $configSha256ForStatus = hash('sha256', $rawCfgForSha);
        }
    }

    $configMtime = 0;
    if ($resolvedConfigPath !== null && file_exists($resolvedConfigPath) && is_file($resolvedConfigPath)) {
        $mt = @filemtime($resolvedConfigPath);
        $configMtime = ($mt !== false) ? (int) $mt : 0;
    }
    $health['components']['configuration'] = [
        'name' => 'Configuration',
        'status' => $configReadable && $configValid ? 'operational' : 'down',
        'message' => $configReadable && $configValid ? 'Configuration loaded successfully' : 'Configuration file missing or invalid',
        'lastChanged' => $configMtime
    ];
    
    $cacheDir = CACHE_BASE_DIR;
    $webcamCacheDir = CACHE_WEBCAMS_DIR;
    $cacheExists = is_dir($cacheDir);
    $cacheWritable = $cacheExists && is_writable($cacheDir);
    $webcamCacheExists = is_dir($webcamCacheDir);
    $webcamCacheWritable = $webcamCacheExists && is_writable($webcamCacheDir);
    
    $cacheStatus = ($cacheExists && $cacheWritable && $webcamCacheExists && $webcamCacheWritable) ? 'operational' : 'down';
    
    $latestCacheMtime = 0;
    $webcamImageCount = 0;
    $webcamSizeBytes = 0;
    $weatherCacheCount = 0;
    $weatherSizeBytes = 0;
    
    if ($cacheExists) {
        $latestCacheMtime = filemtime($cacheDir);
        
        // Count webcam images (date/hour structure: cache/webcams/{airport}/{cam}/{YYYY-MM-DD}/{HH}/*.jpg)
        if ($webcamCacheExists) {
            $webcamMtime = filemtime($webcamCacheDir);
            if ($webcamMtime > $latestCacheMtime) {
                $latestCacheMtime = $webcamMtime;
            }
            
            $airportDirs = glob($webcamCacheDir . '/*', GLOB_ONLYDIR);
            foreach ($airportDirs as $airportDir) {
                $camDirs = glob($airportDir . '/*', GLOB_ONLYDIR);
                foreach ($camDirs as $camDir) {
                    $dateDirs = glob($camDir . '/????-??-??', GLOB_ONLYDIR);
                    $files = [];
                    if ($dateDirs !== false) {
                        foreach ($dateDirs as $dateDir) {
                            $hourDirs = glob($dateDir . '/[0-2][0-9]', GLOB_ONLYDIR);
                            if ($hourDirs !== false) {
                                foreach ($hourDirs as $hourDir) {
                                    $files = array_merge($files, globWebcamHourDirImageFiles($hourDir));
                                }
                            }
                        }
                    }
                    if ($files) {
                        foreach ($files as $file) {
                            // Skip symlinks to avoid double-counting
                            if (!is_link($file) && file_exists($file)) {
                                $size = @filesize($file);
                                $mtime = @filemtime($file);
                                if ($size === false || $mtime === false) {
                                    continue;
                                }
                                $webcamImageCount++;
                                $webcamSizeBytes += $size;
                                if ($mtime > $latestCacheMtime) {
                                    $latestCacheMtime = $mtime;
                                }
                            }
                        }
                    }
                }
            }
        }
        
        // Count weather cache files
        $weatherFiles = glob(CACHE_WEATHER_DIR . '/*.json');
        if ($weatherFiles) {
            foreach ($weatherFiles as $file) {
                $weatherCacheCount++;
                $weatherSizeBytes += filesize($file);
                $mtime = filemtime($file);
                if ($mtime > $latestCacheMtime) {
                    $latestCacheMtime = $mtime;
                }
            }
        }
    }
    
    // Format sizes
    $webcamSizeMB = round($webcamSizeBytes / (1024 * 1024), 1);
    $weatherSizeKB = round($weatherSizeBytes / 1024, 1);
    $totalSizeMB = round(($webcamSizeBytes + $weatherSizeBytes) / (1024 * 1024), 1);
    
    // Build detailed message
    $cacheMessage = '';
    if ($cacheStatus === 'operational') {
        $parts = [];
        if ($webcamImageCount > 0) {
            $parts[] = "{$webcamImageCount} webcam images ({$webcamSizeMB} MB)";
        }
        if ($weatherCacheCount > 0) {
            $parts[] = "{$weatherCacheCount} weather files ({$weatherSizeKB} KB)";
        }
        
        if (!empty($parts)) {
            $cacheMessage = implode(' • ', $parts);
        } else {
            $cacheMessage = 'Cache directories accessible';
        }
    } else {
        $cacheMessage = 'Cache directories missing or not writable';
    }
    
    $health['components']['cache'] = [
        'name' => 'Cache System',
        'status' => $cacheStatus,
        'message' => $cacheMessage,
        'lastChanged' => $latestCacheMtime > 0 ? $latestCacheMtime : 0,
        'details' => [
            'webcam_images' => $webcamImageCount,
            'webcam_size_mb' => $webcamSizeMB,
            'weather_files' => $weatherCacheCount,
            'weather_size_kb' => $weatherSizeKB,
            'total_size_mb' => $totalSizeMB
        ]
    ];
    
    $apcuAvailable = function_exists('apcu_fetch');
    // APCu status doesn't change, so use 0 for lastChanged
    $health['components']['apcu'] = [
        'name' => 'APCu Cache',
        'status' => $apcuAvailable ? 'operational' : 'degraded',
        'message' => $apcuAvailable ? 'APCu available' : 'APCu not available (performance may be reduced)',
        'lastChanged' => 0
    ];
    
    $logFile = AVIATIONWX_APP_LOG_FILE;
    $logDir = dirname($logFile);
    $logMtime = file_exists($logFile) ? filemtime($logFile) : 0;
    $hasRecentLogs = false;
    if ($logMtime > 0) {
        $hasRecentLogs = (time() - $logMtime) < STATUS_RECENT_LOG_THRESHOLD_SECONDS;
    }
    
    $logDirWritable = is_dir($logDir) && is_writable($logDir);
    
    // Determine logging status:
    // - Operational if recent logs exist or log directory is writable
    // - Degraded if log file exists but no recent activity
    // - Degraded if log directory not writable
    $loggingStatus = 'operational';
    $loggingMessage = 'Logging operational';
    if ($hasRecentLogs) {
        $loggingStatus = 'operational';
        $loggingMessage = 'Logging operational';
    } elseif ($logDirWritable) {
        $loggingStatus = 'operational';
        $loggingMessage = 'Logging ready';
    } elseif (file_exists($logFile)) {
        $loggingStatus = 'degraded';
        $loggingMessage = 'Logging degraded';
    } else {
        $loggingStatus = 'degraded';
        $loggingMessage = 'Logging unavailable';
    }
    
    $health['components']['logging'] = [
        'name' => 'Logging',
        'status' => $loggingStatus,
        'message' => $loggingMessage,
        'lastChanged' => $logMtime > 0 ? $logMtime : (is_dir($logDir) ? filemtime($logDir) : 0)
    ];
    
    // Check internal error rate (excludes external data source failures)
    $errorRate = aviationwx_error_rate_last_hour();
    $errorRateStatus = $errorRate === 0 ? 'operational' : ($errorRate < ERROR_RATE_DEGRADED_THRESHOLD ? 'degraded' : 'down');
    
    // Get last error timestamp
    $lastErrorTime = 0;
    if (function_exists('apcu_fetch')) {
        $errorEvents = apcu_fetch('aviationwx_internal_error_events');
        if (is_array($errorEvents) && !empty($errorEvents)) {
            $lastErrorTime = max($errorEvents);
        }
    }
    
    $health['components']['error_rate'] = [
        'name' => 'System Error Rate',
        'status' => $errorRateStatus,
        'message' => $errorRate === 0 ? 'No internal system errors in the last hour' : "{$errorRate} internal system errors in the last hour",
        'lastChanged' => $lastErrorTime > 0 ? $lastErrorTime : ($errorRate === 0 ? time() : 0)
    ];
    
    $ftpSftpHealth = checkFtpSftpServices();
    $health['components']['ftp_sftp'] = $ftpSftpHealth;
    
    $schedulerStatus = getSchedulerStatus();
    $schedulerHealthStatus = 'operational';
    $schedulerMessage = 'Scheduler running and healthy';
    
    if (!$schedulerStatus['running']) {
        $schedulerHealthStatus = 'down';
        $schedulerMessage = $schedulerStatus['error'] ?? 'Scheduler not running';
    } elseif (!$schedulerStatus['healthy']) {
        $schedulerHealthStatus = 'degraded';
        $schedulerMessage = 'Scheduler running but unhealthy';
        if ($schedulerStatus['last_error']) {
            $schedulerMessage .= ': ' . $schedulerStatus['last_error'];
        }
    }
    
    $health['components']['scheduler'] = [
        'name' => 'Scheduler Daemon',
        'status' => $schedulerHealthStatus,
        'message' => $schedulerMessage,
        'lastChanged' => $schedulerStatus['started'] ?? 0,
        'details' => [
            'pid' => $schedulerStatus['pid'],
            'uptime_seconds' => $schedulerStatus['uptime'],
            'loop_count' => $schedulerStatus['loop_count'],
            'config_airports_count' => $schedulerStatus['config_airports_count'],
            'config_last_reload' => $schedulerStatus['config_last_reload']
        ]
    ];
    
    $variantHealth = checkVariantGenerationHealth();
    $health['components']['variant_generation'] = $variantHealth;
    
    // Uses cached data from weather-health.php
    $weatherCache = weatherHealthLoadCache();
    $weatherDataHealth = weatherHealthGetStatus($weatherCache);
    $weatherProviders = weatherHealthGetProviderBreakdown($weatherCache);
    if ($weatherProviders !== []) {
        $weatherDataHealth['providers'] = $weatherProviders;
    }

    $health['components']['weather_fetching'] = $weatherDataHealth;

    $notamCache = notamHealthLoadCache();
    $notamDataHealth = notamHealthGetStatus($notamCache);
    $notamProviders = notamHealthGetProviders($notamCache);
    if ($notamProviders !== []) {
        $notamDataHealth['providers'] = $notamProviders;
    }

    $health['components']['notam_fetching'] = $notamDataHealth;

    require_once __DIR__ . '/reference-data-health.php';
    $health['components']['reference_data'] = checkReferenceDataHealth(
        $config,
        $configSha256ForStatus !== '' ? $configSha256ForStatus : null
    );

    return $health;
}

/**
 * Check NASR APT cache health (runway performance fields for US airports).
 *
 * @return array Component health array
 */
function checkNasrAptCacheHealth(): array
{
    require_once __DIR__ . '/nasr/cache.php';

    $dataPath = CACHE_NASR_APT_DATA_FILE;
    $meta = loadNasrAptMeta();

    if (!is_readable($dataPath)) {
        return [
            'name' => 'NASR APT Cache',
            'status' => 'down',
            'message' => 'NASR APT cache missing (run fetch-nasr-apt.php)',
            'lastChanged' => 0,
        ];
    }

    $mtime = (int) filemtime($dataPath);
    $ageDays = (int) round((time() - $mtime) / 86400);
    $effectiveDate = is_array($meta) ? ($meta['effective_date'] ?? null) : null;
    $nextCycle = is_array($meta) ? ($meta['tracked_next_cycle_date'] ?? null) : null;
    $lastError = is_array($meta) ? ($meta['last_fetch_error'] ?? null) : null;
    $airportCount = is_array($meta) ? (int) ($meta['airport_count'] ?? 0) : 0;
    $needsRefresh = nasrAptCacheNeedsRefresh();

    $status = 'operational';
    $messages = [];

    if ($needsRefresh) {
        $status = 'degraded';
        $messages[] = 'Refresh recommended';
    }

    if (is_string($lastError) && $lastError !== '') {
        $status = 'degraded';
        $messages[] = 'Last fetch failed';
    }

    if (is_string($effectiveDate) && $effectiveDate !== '') {
        $effectiveTs = strtotime($effectiveDate . ' UTC');
        if ($effectiveTs !== false) {
            $effectiveAgeDays = (int) floor((time() - $effectiveTs) / 86400);
            if ($effectiveAgeDays > (int) round(NASR_CACHE_MAX_AGE / 86400)) {
                $status = 'degraded';
                $messages[] = 'Effective cycle date is stale';
            }
        }
    }

    $message = $airportCount > 0
        ? "{$airportCount} US airports in cache"
        : 'NASR APT cache present';
    if (is_string($effectiveDate) && $effectiveDate !== '') {
        $message .= " • Cycle {$effectiveDate}";
    }
    if ($messages !== []) {
        $message .= ' • ' . implode(' • ', $messages);
    } elseif (!$needsRefresh) {
        $message .= ' • Up to date';
    }

    return [
        'name' => 'NASR APT Cache',
        'status' => $status,
        'message' => $message,
        'lastChanged' => $mtime,
        'details' => [
            'effective_date' => $effectiveDate,
            'tracked_next_cycle_date' => $nextCycle,
            'age_days' => $ageDays,
            'needs_refresh' => $needsRefresh,
            'last_fetch_error' => $lastError,
        ],
    ];
}

/**
 * Check webcam variant generation health
 * 
 * Uses cached health data from lib/variant-health.php (written by scheduler).
 * No log parsing needed - health is tracked at source via APCu counters.
 * 
 * @return array {
 *   'name' => string,
 *   'status' => 'operational'|'degraded'|'down',
 *   'message' => string,
 *   'lastChanged' => int,
 *   'metrics' => array
 * }
 */
function checkVariantGenerationHealth(): array {
    return variant_health_get_status();
}

/**
 * Check runway cache health (FAA/OurAirports)
 *
 * @param array|null $config Full config (for airport count and missing list)
 * @return array Component health array
 */
function checkRunwayCacheHealth(?array $config): array {
    $path = CACHE_RUNWAYS_DATA_FILE;
    if (!file_exists($path)) {
        return [
            'name' => 'Runway Cache',
            'status' => 'down',
            'message' => 'Runway cache missing (run fetch-runways.php)',
            'lastChanged' => 0,
        ];
    }
    $mtime = filemtime($path);
    $age = time() - $mtime;
    $needsRefresh = runwaysCacheNeedsRefresh();
    $waitingReason = runwaysMergeWaitingReason();
    // @ suppresses json_decode warnings for malformed cache; we handle null below
    $data = @json_decode((string) file_get_contents($path), true);
    $airportCount = isset($data['airports']) && is_array($data['airports']) ? count($data['airports']) : 0;
    $fetchedAt = $data['fetched_at'] ?? $mtime;
    $status = $needsRefresh ? 'degraded' : 'operational';
    $message = "{$airportCount} airports in cache";
    if ($needsRefresh) {
        if ($waitingReason !== null) {
            $message .= ' • Refresh pending (' . $waitingReason . ')';
        } else {
            $message .= ' • Stale (refresh recommended)';
        }
    } else {
        $message .= ' • Up to date';
    }
    $details = ['airports_in_cache' => $airportCount, 'age_days' => (int) round($age / 86400)];
    $airports = ($config ?? [])['airports'] ?? [];
    if (!empty($airports)) {
        $missing = [];
        $identsToTry = static function ($airportId, $airport) {
            $id = strtoupper($airportId);
            $icao = isset($airport['icao']) ? strtoupper((string) $airport['icao']) : null;
            $faa = isset($airport['faa']) ? strtoupper((string) $airport['faa']) : null;
            return array_values(array_unique(array_filter([$icao, $faa, $id])));
        };
        $cacheAirports = $data['airports'] ?? [];
        foreach ($airports as $airportId => $airport) {
            if (!is_array($airport) || (!empty($airport['runways']) && is_array($airport['runways']))) {
                continue;
            }
            $idents = $identsToTry($airportId, $airport);
            $found = false;
            foreach ($idents as $ident) {
                if (isset($cacheAirports[$ident]['segments']) && !empty($cacheAirports[$ident]['segments'])) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $missing[] = $airportId;
            }
        }
        if (!empty($missing)) {
            $details['airports_missing_runways'] = $missing;
            $message .= ' • ' . count($missing) . ' configured airports without runway data';
        }
    }
    return [
        'name' => 'Runway Cache',
        'status' => $status,
        'message' => $message,
        'lastChanged' => $fetchedAt,
        'details' => $details,
    ];
}

/**
 * Compute airport country resolution health (uncached).
 *
 * @internal Use checkAirportCountryResolutionHealth() from product code.
 *
 * @param array<string, mixed>|null $config Loaded config (for airport count sanity only)
 * @param string|null $configSha256 SHA-256 hex of raw airports.json; when null or empty, SHA is taken from getConfigFilePath()
 * @return array{name: string, status: string, message: string, lastChanged: int, details?: array<string, mixed>}
 */
function computeAirportCountryResolutionHealth(?array $config, ?string $configSha256): array {
    $name = 'Airport Location Service';
    $path = CACHE_AIRPORT_COUNTRY_RESOLUTION_FILE;
    $basename = basename($path);

    if (!file_exists($path)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate not present yet (scheduler writes ' . $basename . ')',
            'lastChanged' => 0,
            'details' => ['file' => $basename],
        ];
    }

    if (!is_file($path)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate path exists but is not a regular file (' . $basename . ')',
            'lastChanged' => 0,
            'details' => ['file' => $basename],
        ];
    }

    // @ below: TOCTOU if aggregate is removed or swapped after is_file / is_readable (same rationale as checkSystemHealth).
    $mtime = @filemtime($path);
    if ($mtime === false) {
        $mtime = 0;
    }

    if (!is_readable($path)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate exists but is not readable',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate file is empty or unreadable',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate is not valid JSON',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    if (!is_array($data)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate JSON is not an object',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    if (($data['version'] ?? null) !== COUNTRY_RESOLUTION_AGGREGATE_SCHEMA_VERSION) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate schema version mismatch (worker should rewrite)',
            'lastChanged' => $mtime,
            'details' => [
                'file' => $basename,
                'version' => $data['version'] ?? null,
                'expected' => COUNTRY_RESOLUTION_AGGREGATE_SCHEMA_VERSION,
            ],
        ];
    }

    if (!isset($data['airports']) || !is_array($data['airports'])) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Aggregate missing airports map',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    $airportsMap = $data['airports'];
    $nAgg = count($airportsMap);

    $checked = 0;
    $structureOk = true;
    foreach ($airportsMap as $row) {
        if (!is_array($row) || !array_key_exists('iso_country', $row)) {
            $structureOk = false;
            break;
        }
        if (++$checked >= 5) {
            break;
        }
    }

    $currentSha = '';
    if ($configSha256 !== null && $configSha256 !== '') {
        $currentSha = $configSha256;
    } else {
        $cfgPath = getConfigFilePath();
        if (is_string($cfgPath) && $cfgPath !== '' && is_readable($cfgPath)) {
            // @: path can race unreadable between is_readable and read.
            $cfgRaw = @file_get_contents($cfgPath);
            if ($cfgRaw !== false && $cfgRaw !== '') {
                $currentSha = hash('sha256', $cfgRaw);
            }
        }
    }

    $aggSha = isset($data['config_sha256']) && is_string($data['config_sha256']) ? $data['config_sha256'] : '';
    $shaComparable = $currentSha !== '' && $aggSha !== '';
    $shaMatches = $shaComparable
        && strlen($currentSha) === strlen($aggSha)
        && hash_equals($currentSha, $aggSha);

    $generatedAt = $data['generated_at'] ?? null;
    $lastChanged = $mtime;
    if (is_string($generatedAt)) {
        $ts = strtotime($generatedAt);
        if ($ts !== false && $ts > 0) {
            $lastChanged = $ts;
        }
    }

    $ageSec = $mtime > 0 ? time() - $mtime : 0;
    $pastPolicyAge = $mtime > 0 && $ageSec >= COUNTRY_RESOLUTION_AGGREGATE_MAX_AGE_SECONDS;

    $configAirportCount = 0;
    if (is_array($config) && isset($config['airports']) && is_array($config['airports'])) {
        $configAirportCount = count($config['airports']);
    }

    $issues = [];
    if ($shaComparable && !$shaMatches) {
        $issues[] = 'aggregate predates current airports.json (merge skipped until worker runs)';
    }
    if ($pastPolicyAge) {
        $issues[] = 'file age past refresh policy (scheduler should rebuild)';
    }
    if (!$structureOk) {
        $issues[] = 'sample rows missing iso_country field';
    }
    if ($nAgg === 0 && $configAirportCount > 0) {
        $issues[] = 'aggregate empty while config lists airports';
    }

    $status = $issues === [] ? 'operational' : 'degraded';
    $parts = [];
    $parts[] = $nAgg . ' airports in aggregate';
    if ($shaComparable) {
        $parts[] = $shaMatches ? 'SHA matches current config' : 'SHA does not match current config';
    }
    if ($mtime > 0) {
        $parts[] = 'file mtime ' . $ageSec . 's ago';
    }
    if (is_string($generatedAt) && $generatedAt !== '') {
        $parts[] = 'generated_at ' . $generatedAt;
    }
    if ($issues !== []) {
        $parts[] = implode('; ', $issues);
    }

    return [
        'name' => $name,
        'status' => $status,
        'message' => implode(' • ', $parts),
        'lastChanged' => $lastChanged,
        'details' => [
            'file' => $basename,
            'airport_count' => $nAgg,
            'file_mtime' => $mtime,
            'generated_at' => is_string($generatedAt) ? $generatedAt : null,
            'config_sha_matches' => $shaComparable ? $shaMatches : null,
            'boundary_dataset' => $data['boundary_dataset'] ?? null,
        ],
    ];
}

/**
 * Read-only health for the scheduler-built airport country resolution aggregate file.
 *
 * Non-testing: result is cached in APCu (getCachedData, TTL STATUS_HEALTH_CACHE_TTL); cache key includes
 * aggregate and config mtimes. isTestMode() skips APCu for deterministic PHPUnit runs.
 *
 * @param array<string, mixed>|null $config Loaded config (for airport count sanity only)
 * @param string|null $configSha256 SHA-256 hex of raw airports.json when the caller already read the file (avoids a second read)
 * @return array{name: string, status: string, message: string, lastChanged: int, details?: array<string, mixed>}
 */
function checkAirportCountryResolutionHealth(?array $config, ?string $configSha256 = null): array {
    if (isTestMode()) {
        return computeAirportCountryResolutionHealth($config, $configSha256);
    }

    $aggPath = CACHE_AIRPORT_COUNTRY_RESOLUTION_FILE;
    $aggMtime = 0;
    if (file_exists($aggPath) && is_file($aggPath)) {
        $mt = @filemtime($aggPath);
        $aggMtime = ($mt !== false) ? (int) $mt : 0;
    }
    $cfgPath = getConfigFilePath();
    $cfgMtime = 0;
    if (is_string($cfgPath) && $cfgPath !== '' && file_exists($cfgPath) && is_file($cfgPath)) {
        $mt = @filemtime($cfgPath);
        $cfgMtime = ($mt !== false) ? (int) $mt : 0;
    }
    $cacheBasis = $aggMtime . "\x1e" . $cfgMtime;
    $cacheKey = 'status_acr_health_' . substr(hash('sha256', $cacheBasis), 0, 16);

    return getCachedData(
        static function () use ($config, $configSha256): array {
            return computeAirportCountryResolutionHealth($config, $configSha256);
        },
        $cacheKey,
        null,
        STATUS_HEALTH_CACHE_TTL
    );
}

/**
 * Build the APCu cache key for the runway-fusion health result.
 *
 * The key folds in the artifact's mtime plus the three input mtimes (NASR
 * cache, runways merge cache, airports.json): any of them changing flips the
 * freshness verdict, so a cached verdict must not survive the change. A
 * missing or unreadable file contributes mtime 0.
 *
 * @param int $artifactMtime Artifact file mtime, or 0 when absent/unreadable
 * @param int $nasrMtime NASR cache mtime, or 0 when absent/unreadable
 * @param int $runwaysMtime Runways merge cache mtime, or 0 when absent/unreadable
 * @param int $configMtime airports.json mtime, or 0 when absent/unreadable
 * @return string Cache key: prefix plus the first 16 hex chars of the basis sha256
 */
function runwayFusionHealthCacheKey(int $artifactMtime, int $nasrMtime, int $runwaysMtime, int $configMtime): string
{
    $cacheBasis = $artifactMtime . "\x1e" . $nasrMtime . "\x1e" . $runwaysMtime . "\x1e" . $configMtime;

    return 'status_rf_health_' . substr(hash('sha256', $cacheBasis), 0, 16);
}

/**
 * Cached health verdict for the non-test path (APCu-backed).
 *
 * Split out of checkRunwayFusionHealth() so tests can drive the non-test
 * branch directly: isTestMode() short-circuits that caller under PHPUnit,
 * and the markers that flip it are not reliable to invert from a test.
 * This function is the whole non-test path: the four mtime reads, the
 * derived cache key, and the getCachedData wiring.
 *
 * @param string|null $configSha256 SHA-256 hex of raw airports.json when the caller already read the file (avoids a second read)
 * @return array{name: string, status: string, message: string, lastChanged: int, details?: array<string, mixed>}
 */
function runwayFusionHealthCachedVerdict(?string $configSha256 = null): array
{
    $artifactMtime = 0;
    if (file_exists(CACHE_RUNWAY_FUSION_FILE) && is_file(CACHE_RUNWAY_FUSION_FILE)) {
        $mt = @filemtime(CACHE_RUNWAY_FUSION_FILE);
        $artifactMtime = ($mt !== false) ? (int) $mt : 0;
    }
    $nasrMtime = 0;
    if (file_exists(CACHE_NASR_APT_DATA_FILE) && is_file(CACHE_NASR_APT_DATA_FILE)) {
        $mt = @filemtime(CACHE_NASR_APT_DATA_FILE);
        $nasrMtime = ($mt !== false) ? (int) $mt : 0;
    }
    $runwaysMtime = 0;
    if (file_exists(CACHE_RUNWAYS_DATA_FILE) && is_file(CACHE_RUNWAYS_DATA_FILE)) {
        $mt = @filemtime(CACHE_RUNWAYS_DATA_FILE);
        $runwaysMtime = ($mt !== false) ? (int) $mt : 0;
    }
    $cfgPath = getConfigFilePath();
    $cfgMtime = 0;
    if (is_string($cfgPath) && $cfgPath !== '' && file_exists($cfgPath) && is_file($cfgPath)) {
        $mt = @filemtime($cfgPath);
        $cfgMtime = ($mt !== false) ? (int) $mt : 0;
    }
    $cacheKey = runwayFusionHealthCacheKey($artifactMtime, $nasrMtime, $runwaysMtime, $cfgMtime);

    return getCachedData(
        static function () use ($configSha256): array {
            return computeRunwayFusionHealth($configSha256);
        },
        $cacheKey,
        null,
        STATUS_HEALTH_CACHE_TTL
    );
}

/**
 * Read-only health for the scheduler-built fused runway inventory
 * (cache/runways/runway_fusion.json).
 *
 * Non-testing: result is cached in APCu (getCachedData, TTL STATUS_HEALTH_CACHE_TTL);
 * cache key includes the artifact and its input mtimes, since any of them
 * changing flips the freshness verdict. isTestMode() skips APCu for
 * deterministic PHPUnit runs; the cached branch lives in
 * runwayFusionHealthCachedVerdict(), which tests call directly.
 *
 * @param string|null $configSha256 SHA-256 hex of raw airports.json when the caller already read the file (avoids a second read)
 * @return array{name: string, status: string, message: string, lastChanged: int, details?: array<string, mixed>}
 */
function checkRunwayFusionHealth(?string $configSha256 = null): array {
    if (isTestMode()) {
        return computeRunwayFusionHealth($configSha256);
    }

    return runwayFusionHealthCachedVerdict($configSha256);
}

/**
 * Compute fused runway inventory health without caching.
 *
 * Mirrors the read-path freshness gate: the inventory is servable while it
 * is within RUNWAY_FUSION_MAX_AGE and no input on disk is newer than the
 * stamps recorded at build time. A missing NASR cache does not degrade the
 * inventory (its rows were valid at build time); a merge cache that existed
 * at build time and is now gone does (the geometry it assumed is gone).
 *
 * @param string|null $configSha256 SHA-256 hex of raw airports.json; when null or empty, SHA is taken from getConfigFilePath()
 * @return array{name: string, status: string, message: string, lastChanged: int, details?: array<string, mixed>}
 */
function computeRunwayFusionHealth(?string $configSha256 = null): array {
    $name = 'Runway Fusion Inventory';
    $path = CACHE_RUNWAY_FUSION_FILE;
    $basename = basename($path);

    if (!file_exists($path)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Fused runway inventory not present yet (scheduler writes ' . $basename . ')',
            'lastChanged' => 0,
            'details' => ['file' => $basename],
        ];
    }
    if (!is_file($path)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory path exists but is not a regular file (' . $basename . ')',
            'lastChanged' => 0,
            'details' => ['file' => $basename],
        ];
    }

    // @ below: TOCTOU if the artifact is removed or swapped after is_file / is_readable.
    $mtime = @filemtime($path);
    if ($mtime === false) {
        $mtime = 0;
    }
    if (!is_readable($path)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory exists but is not readable',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory file is empty or unreadable',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory is not valid JSON',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }
    if (!is_array($data)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory JSON is not an object',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }
    if (($data['schema_version'] ?? null) !== RUNWAY_FUSION_SCHEMA_VERSION) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory schema version mismatch (worker should rewrite)',
            'lastChanged' => $mtime,
            'details' => [
                'file' => $basename,
                'version' => $data['schema_version'] ?? null,
                'expected' => RUNWAY_FUSION_SCHEMA_VERSION,
            ],
        ];
    }
    if (!isset($data['airports']) || !is_array($data['airports'])) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory missing airports map',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }
    if (!isset($data['built_at']) || !is_int($data['built_at'])) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory missing built_at stamp (worker should rewrite)',
            'lastChanged' => $mtime,
            'details' => ['file' => $basename],
        ];
    }

    // From here lastChanged reports the artifact's built_at stamp (content age),
    // matching the runways-cache check. The degraded branches above lack a
    // validated content stamp, so they report the file mtime, or 0 when the
    // file is absent.
    $builtAt = $data['built_at'];
    $age = time() - $builtAt;
    $airportsMap = $data['airports'];
    $inputs = is_array($data['inputs'] ?? null) ? $data['inputs'] : [];
    $effectiveDate = is_string($data['nasr_effective_date'] ?? null) ? $data['nasr_effective_date'] : null;
    $details = [
        'file' => $basename,
        'built_at' => $builtAt,
        'age_seconds' => $age,
        // reference_data_source_from_component_health() reads the leaf age
        // under this key; keep age_seconds for existing consumers.
        'local_age_seconds' => $age,
        'airport_count' => count($airportsMap),
        'effective_date' => $effectiveDate,
        // Null until the digest check below can compare; the read-path gate
        // withholds the artifact on a mismatch, so the status must agree.
        'config_sha_matches' => null,
    ];

    if ($age > RUNWAY_FUSION_MAX_AGE) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Inventory ' . (int) floor($age / 3600) . 'h old (max ' . (int) floor(RUNWAY_FUSION_MAX_AGE / 3600) . 'h); rebuild pending',
            'lastChanged' => $builtAt,
            'details' => $details,
        ];
    }

    clearstatcache();

    $nasrRecorded = isset($inputs['nasr_apt_mtime']) && is_int($inputs['nasr_apt_mtime']) ? $inputs['nasr_apt_mtime'] : 0;
    if (is_readable(CACHE_NASR_APT_DATA_FILE) && (int) filemtime(CACHE_NASR_APT_DATA_FILE) > $nasrRecorded) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'NASR cache newer than inventory; rebuild pending',
            'lastChanged' => $builtAt,
            'details' => $details,
        ];
    }

    $runwaysRecorded = isset($inputs['runways_cache_mtime']) && is_int($inputs['runways_cache_mtime']) ? $inputs['runways_cache_mtime'] : 0;
    if (!is_readable(CACHE_RUNWAYS_DATA_FILE)) {
        if ($runwaysRecorded > 0) {
            return [
                'name' => $name,
                'status' => 'degraded',
                'message' => 'Runways merge cache removed since build; rebuild pending',
                'lastChanged' => $builtAt,
                'details' => $details,
            ];
        }
    } elseif ((int) filemtime(CACHE_RUNWAYS_DATA_FILE) > $runwaysRecorded) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Runways merge cache newer than inventory; rebuild pending',
            'lastChanged' => $builtAt,
            'details' => $details,
        ];
    }

    // The read-path gate returns "cannot verify" (and falls back to the live
    // resolver) when the config path is unresolvable, so the status page
    // must not claim the inventory is servable either.
    $configPath = getConfigFilePath();
    if (!is_string($configPath) || $configPath === '' || !is_file($configPath)) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Airport config path unresolvable; read paths serve the live resolver',
            'lastChanged' => $builtAt,
            'details' => $details,
        ];
    }
    $configRecorded = isset($inputs['config_mtime']) && is_int($inputs['config_mtime']) ? $inputs['config_mtime'] : 0;
    if ((int) filemtime($configPath) > $configRecorded) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Airport config newer than inventory; rebuild pending',
            'lastChanged' => $builtAt,
            'details' => $details,
        ];
    }

    // The read-path gate compares the artifact's recorded config digest
    // against the caller's sha when one is supplied (runway-fusion.php),
    // so a same-mtime content change withholds the artifact. The status
    // page must reach the same verdict: a config that changed after the
    // build is recorded under a different digest and must not read as
    // servable. The comparison mirrors the read path exactly, including
    // treating a present-but-empty recorded digest (a corrupted artifact)
    // as a mismatch. The config path is verified as a regular file above,
    // so the fallback read is safe.
    $currentSha = '';
    if (is_string($configSha256) && $configSha256 !== '') {
        $currentSha = $configSha256;
    } else {
        // Same rule as checkSystemHealth(): hash a 0-byte file as the
        // empty-string digest, because that is what loadConfig publishes
        // and what the read path withholds on.
        $cfgRaw = @file_get_contents($configPath);
        if ($cfgRaw !== false) {
            $currentSha = hash('sha256', $cfgRaw);
        }
    }
    $recordedSha = isset($inputs['config_sha']) && is_string($inputs['config_sha']) ? $inputs['config_sha'] : null;
    $shaComparable = $currentSha !== '' && $recordedSha !== null;
    $shaMatches = $shaComparable
        && strlen($currentSha) === strlen($recordedSha)
        && hash_equals($currentSha, $recordedSha);
    $details['config_sha_matches'] = $shaComparable ? $shaMatches : null;
    if ($shaComparable && !$shaMatches) {
        return [
            'name' => $name,
            'status' => 'degraded',
            'message' => 'Airport config digest differs from inventory; rebuild pending',
            'lastChanged' => $builtAt,
            'details' => $details,
        ];
    }

    $message = count($airportsMap) . ' airports fused';
    if ($effectiveDate !== null) {
        $message .= ' (NASR cycle ' . $effectiveDate . ')';
    }

    return [
        'name' => $name,
        'status' => 'operational',
        'message' => $message,
        'lastChanged' => $builtAt,
        'details' => $details,
    ];
}

/**
 * Check offline WMM magnetic declination health (bundled coefficients).
 *
 * @return array Component health array
 */
function checkMagneticDeclinationHealth(): array {
    require_once __DIR__ . '/magnetic-declination.php';

    $manifest = getWmmManifest();
    if ($manifest === null) {
        return [
            'name' => 'Magnetic Declination',
            'status' => 'down',
            'message' => 'WMM manifest unreadable',
            'lastChanged' => 0,
        ];
    }

    $model = isset($manifest['model']) && is_string($manifest['model']) ? $manifest['model'] : 'WMM';
    $details = [
        'model' => $model,
        'epoch' => $manifest['epoch'] ?? null,
        'valid_through_epoch' => $manifest['valid_through_epoch'] ?? null,
    ];

    if (!isWmmValidForTimestamp(time())) {
        return [
            'name' => 'Magnetic Declination',
            'status' => 'degraded',
            'message' => 'WMM coefficients outside validity window - update bundled model',
            'lastChanged' => 0,
            'details' => $details,
        ];
    }

    return [
        'name' => 'Magnetic Declination',
        'status' => 'operational',
        'message' => "Offline {$model} available",
        'lastChanged' => 0,
        'details' => $details,
    ];
}

/**
 * Get scheduler status
 * 
 * Reads scheduler lock file to determine if scheduler is running and healthy.
 * Uses /proc filesystem to check process existence (works across user boundaries).
 * 
 * @return array {
 *   'running' => bool,
 *   'healthy' => bool,
 *   'pid' => int|null,
 *   'started' => int|null,
 *   'uptime' => int,
 *   'loop_count' => int,
 *   'last_error' => string|null,
 *   'config_airports_count' => int,
 *   'config_last_reload' => int,
 *   'error' => string|null
 * }
 */
function getSchedulerStatus(): array {
    $lockFile = '/tmp/scheduler.lock';
    
    if (!file_exists($lockFile)) {
        return [
            'running' => false,
            'healthy' => false,
            'pid' => null,
            'started' => null,
            'uptime' => 0,
            'loop_count' => 0,
            'last_error' => null,
            'config_airports_count' => 0,
            'config_last_reload' => 0,
            'error' => 'Scheduler not running'
        ];
    }
    
    $lockContent = @file_get_contents($lockFile);
    if (!$lockContent) {
        return [
            'running' => false,
            'healthy' => false,
            'pid' => null,
            'started' => null,
            'uptime' => 0,
            'loop_count' => 0,
            'last_error' => null,
            'config_airports_count' => 0,
            'config_last_reload' => 0,
            'error' => 'Cannot read lock file'
        ];
    }
    
    $lockData = json_decode($lockContent, true);
    if (!$lockData) {
        return [
            'running' => false,
            'healthy' => false,
            'pid' => null,
            'started' => null,
            'uptime' => 0,
            'loop_count' => 0,
            'last_error' => null,
            'config_airports_count' => 0,
            'config_last_reload' => 0,
            'error' => 'Invalid lock file data'
        ];
    }
    
    $pid = $lockData['pid'] ?? null;
    $running = $pid && isProcessRunning((int)$pid);
    $healthy = $running && ($lockData['health'] ?? 'unknown') === 'healthy';
    
    return [
        'running' => $running,
        'healthy' => $healthy,
        'pid' => $pid,
        'started' => $lockData['started'] ?? null,
        'uptime' => isset($lockData['started']) ? (time() - $lockData['started']) : 0,
        'loop_count' => $lockData['loop_count'] ?? 0,
        'last_error' => $lockData['last_error'] ?? null,
        'config_airports_count' => $lockData['config_airports_count'] ?? 0,
        'config_last_reload' => $lockData['config_last_reload'] ?? 0,
        'error' => null
    ];
}

/**
 * Resolved listener ports for status display (defaults merged with config.network_ports).
 * List-shaped or invalid values are ignored (defaults) - same integer-only rule as validateAirportsJsonStructure.
 *
 * @return array{ftp_control:int,ftps_explicit_tls:int,sftp:int}
 */
function getNetworkPortsForStatusDisplay(): array
{
    $ports = [
        'ftp_control' => 2121,
        'ftps_explicit_tls' => 2122,
        'sftp' => 2222,
    ];
    $full = loadConfig();
    if ($full === null || !isset($full['config']['network_ports']) || !is_array($full['config']['network_ports'])) {
        return $ports;
    }
    $np = $full['config']['network_ports'];
    if (array_is_list($np)) {
        return $ports;
    }
    foreach ($ports as $key => $default) {
        if (!isset($np[$key]) || !is_int($np[$key])) {
            continue;
        }
        $p = $np[$key];
        if ($p >= 1 && $p <= 65535) {
            $ports[$key] = $p;
        }
    }

    return $ports;
}

/**
 * Check FTP/SFTP service health
 *
 * @return array {
 *   'name' => string,
 *   'status' => 'operational'|'degraded'|'down',
 *   'message' => string,
 *   'lastChanged' => int,
 *   'services' => array
 * }
 */
function checkFtpSftpServices(): array
{
    $np = getNetworkPortsForStatusDisplay();
    $ftpPorts = array_values(array_unique([$np['ftp_control'], $np['ftps_explicit_tls']]));
    $services = [
        'proftpd' => [
            'name' => 'FTP/FTPS Server',
            'running' => false,
            'ports' => $ftpPorts,
        ],
        'sshd' => [
            'name' => 'SFTP Server',
            'running' => false,
            'ports' => [$np['sftp']],
        ],
    ];
    
    // Use @ to suppress errors for non-critical process checks
    $ftpRunning = false;
    if (function_exists('exec')) {
        @exec('pgrep -x proftpd 2>/dev/null', $output, $code);
        $ftpRunning = ($code === 0 && !empty($output));
    }
    $services['proftpd']['running'] = $ftpRunning;
    
    $sshdRunning = false;
    if (function_exists('exec')) {
        @exec('pgrep -x sshd 2>/dev/null', $output, $code);
        $sshdRunning = ($code === 0 && !empty($output));
    }
    $services['sshd']['running'] = $sshdRunning;

    $endpoints = readUploadEndpointsCache();
    if (is_array($endpoints)) {
        $services['proftpd']['endpoints'] = [
            'hostname' => $endpoints['hostname'] ?? null,
            'ipv4' => $endpoints['ipv4'] ?? null,
            'ipv6' => $endpoints['ipv6'] ?? null,
            'resolved_at' => $endpoints['resolved_at'] ?? null,
        ];
    }

    // A pull-only site has no upload doors, so FTP/SFTP are not required even
    // when upload_capabilities defaults every flag on.
    $hasPushCameras = hasPushCamerasConfigured();
    $caps = getUploadCapabilities();
    $ftpRequired = $hasPushCameras && ($caps['plain_ftp'] || $caps['ftps']);
    $sftpRequired = $hasPushCameras && $caps['sftp'];

    $ftpOk = !$ftpRequired || $ftpRunning;
    $sftpOk = !$sftpRequired || $sshdRunning;

    $messageParts = [];
    if ($ftpRequired) {
        $messageParts[] = $ftpRunning ? 'FTP/FTPS running' : 'FTP/FTPS not running';
    } else {
        $messageParts[] = 'FTP/FTPS disabled';
    }
    if ($sftpRequired) {
        $messageParts[] = $sshdRunning ? 'SFTP running' : 'SFTP not running';
    } else {
        $messageParts[] = 'SFTP disabled';
    }
    $message = implode('; ', $messageParts);

    if ($ftpOk && $sftpOk) {
        $status = 'operational';
    } elseif ($ftpRequired && $sftpRequired && !$ftpRunning && !$sshdRunning) {
        $status = 'down';
    } else {
        $status = 'degraded';
    }
    
    return [
        'name' => 'FTP/SFTP Services',
        'status' => $status,
        'message' => $message,
        'lastChanged' => 0,
        'services' => $services
    ];
}

/**
 * Check airport health
 *
 * Overall status is down if any nested source/camera/host is down, else degraded
 * if any is degraded, failed (sources), or host/component maintenance, else
 * operational. Config `maintenance: true` then overrides overall status to
 * maintenance.
 *
 * @param string $airportId Airport identifier
 * @param array $airport Airport configuration array
 * @return array {
 *   'id' => string,
 *   'status' => 'operational'|'degraded'|'down'|'maintenance',
 *   'components' => array<string, array>,
 *   'limited_availability' => bool,
 *   'all_sources_down' => bool  True when every local source is down (for limited_availability display)
 * }
 */
function checkAirportHealth(string $airportId, array $airport): array {
    $health = [
        'id' => strtoupper($airportId),
        'status' => 'operational',
        'components' => []
    ];
    
    $sourceTimestamps = getSourceTimestamps($airportId, $airport);
    
    // Per-source sensor/logger health (issue #455). The weather cache carries a
    // sourceHealth atom per source; read it so a degraded station (logger alive,
    // sensor silent) does not render as fully healthy when the upload is fresh.
    $weatherCacheFile = getWeatherCachePath($airportId);
    $sourceHealthMap = [];
    if (file_exists($weatherCacheFile)) {
        $weatherCacheData = @json_decode(@file_get_contents($weatherCacheFile), true);
        if (is_array($weatherCacheData)) {
            $sourceHealthMap = $weatherCacheData['_source_health'] ?? [];
        }
    }

    $weatherRefresh = isset($airport['weather_refresh_seconds']) 
        ? intval($airport['weather_refresh_seconds']) 
        : getDefaultWeatherRefresh();
    
    // 3-tier staleness model: warning (operational), error (degraded), failclosed (down)
    // Prevents showing stale data to pilots while allowing graceful degradation
    $warningSeconds = getStaleWarningSeconds($airport);
    $errorSeconds = getStaleErrorSeconds($airport);
    $failclosedSeconds = getStaleFailclosedSeconds($airport);
    $metarFailclosedSeconds = getMetarStaleFailclosedSeconds();
    
    $weatherSources = [];
    
    // Helper function to get HTTP error code and failure reason from backoff state
    $getHttpErrorInfo = function($airportId, $sourceType) {
        $backoffData = getCachedBackoffData();
        if (empty($backoffData)) {
            return null;
        }
        
        $key = $airportId . '_weather_' . $sourceType;
        if (!isset($backoffData[$key])) {
            return null;
        }
        
        $state = $backoffData[$key];
        $httpCode = isset($state['last_http_code']) ? (int)$state['last_http_code'] : null;
        $errorTime = isset($state['last_error_time']) ? (int)$state['last_error_time'] : 0;
        $nextAllowed = isset($state['next_allowed_time']) ? (int)$state['next_allowed_time'] : 0;
        $failureReason = isset($state['last_failure_reason']) ? $state['last_failure_reason'] : null;
        
        // Return HTTP code only for recent errors or active backoff to avoid stale error display
        if ($httpCode !== null && $httpCode >= 400 && $httpCode < 600) {
            $now = time();
            $inBackoff = $nextAllowed > $now;
            $errorAge = $errorTime > 0 ? ($now - $errorTime) : 0;
            $oneHour = 3600;
            
            if ($inBackoff || $errorAge < $oneHour) {
                return [
                    'http_code' => $httpCode,
                    'error_time' => $errorTime,
                    'in_backoff' => $inBackoff,
                    'failure_reason' => $failureReason
                ];
            }
        }
        
        // Also return failure reason if in backoff, even without HTTP code
        $now = time();
        $inBackoff = $nextAllowed > $now;
        if ($inBackoff && $failureReason !== null) {
            return [
                'http_code' => null,
                'error_time' => $errorTime,
                'in_backoff' => true,
                'failure_reason' => $failureReason
            ];
        }
        
        return null;
    };
    
    // Check primary weather source (first non-backup source from sources array)
    $sourceType = getPrimaryWeatherSourceType($airport);
    $primaryIsMetar = $sourceType === 'metar';
    
    // Handle primary source - either METAR (using metar timestamps) or other source (using primary timestamps)
    $primaryTimestamps = $primaryIsMetar ? $sourceTimestamps['metar'] : $sourceTimestamps['primary'];
    if ($sourceType && $primaryTimestamps['available']) {
        $sourceName = getWeatherSourceDisplayName($sourceType);
        $primaryStatus = 'down';
        $primaryMessage = 'No data available';
        $primaryLastChanged = $primaryTimestamps['timestamp'];
        
        if ($primaryLastChanged > 0) {
            $primaryAge = $primaryTimestamps['age'];
            
            // Apply 3-tier staleness model: operational (fresh/warning) -> degraded (error) -> down (failclosed)
            if ($sourceType === 'metar') {
                $metarWarning = getMetarStaleWarningSeconds();
                $metarError = getMetarStaleErrorSeconds();
                $metarFailclosed = getMetarStaleFailclosedSeconds();
                
                if ($primaryAge < $metarWarning) {
                    $primaryStatus = 'operational';
                    $primaryMessage = 'Fresh';
                } elseif ($primaryAge < $metarError) {
                    $primaryStatus = 'operational';
                    $primaryMessage = 'Recent (warning)';
                } elseif ($primaryAge < $metarFailclosed) {
                    $primaryStatus = 'degraded';
                    $primaryMessage = 'Stale (error)';
                } else {
                    $primaryStatus = 'down';
                    $primaryMessage = 'Expired (failclosed)';
                }
            } else {
                if ($primaryAge < $warningSeconds) {
                    $primaryStatus = 'operational';
                    $primaryMessage = 'Operational';
                } elseif ($primaryAge < $errorSeconds) {
                    $primaryStatus = 'operational';
                    $primaryMessage = 'Recent (warning)';
                } elseif ($primaryAge < $failclosedSeconds) {
                    $primaryStatus = 'degraded';
                    $primaryMessage = 'Stale (error)';
                } else {
                    $primaryStatus = 'down';
                    $primaryMessage = 'Expired (failclosed)';
                }
            }
        } else {
            $primaryStatus = 'down';
            $primaryMessage = 'No timestamp available';
        }
        
        $httpErrorInfo = $getHttpErrorInfo($airportId, 'primary');
        if ($httpErrorInfo !== null && ($primaryStatus === 'down' || $primaryStatus === 'degraded' || $httpErrorInfo['in_backoff'])) {
            if ($httpErrorInfo['http_code'] !== null) {
                $primaryMessage .= ' - HTTP ' . $httpErrorInfo['http_code'];
            }
            if (isset($httpErrorInfo['failure_reason']) && $httpErrorInfo['failure_reason'] !== null) {
                $primaryMessage .= ' (' . $httpErrorInfo['failure_reason'] . ')';
            }
        }
        
        // Sensor/logger split (issue #455): a primary on-site station whose
        // logger uploads but whose sensor is silent is degrading even when the
        // upload is fresh. Surface it and drop the airport to degraded.
        $primaryHealth = $sourceHealthMap[$sourceType] ?? null;
        $primaryHealthComplete = is_array($primaryHealth)
            && array_key_exists('sensor_alive', $primaryHealth)
            && array_key_exists('logger_alive', $primaryHealth)
            && !empty($primaryHealth['sensor_alive']);
        if (!$primaryHealthComplete && is_array($primaryHealth)) {
            $sensorSilentMessage = getSourceHealthReasonMessage((string) ($primaryHealth['reason'] ?? ''));
            if ($sensorSilentMessage !== '') {
                if ($primaryMessage === '') {
                    $primaryMessage = $sensorSilentMessage;
                } else {
                    $primaryMessage .= ' - ' . $sensorSilentMessage;
                }
                if ($primaryStatus === 'operational') {
                    $primaryStatus = 'degraded';
                }
            }
        }

        $weatherSources[] = [
            'name' => $sourceName,
            'status' => $primaryStatus,
            'message' => $primaryMessage,
            'lastChanged' => $primaryLastChanged
        ];
    }
    
    $isMetarEnabled = isMetarEnabled($airport);
    $isMetarPrimary = $primaryIsMetar;
    
    // METAR shown separately if primary or configured as supplement
    if ($isMetarPrimary) {
        // Already added above
    } elseif ($isMetarEnabled && $sourceTimestamps['metar']['available']) {
        $metarStatus = 'down';
        $metarMessage = 'No data available';
        $metarLastChanged = $sourceTimestamps['metar']['timestamp'];
        
        if ($metarLastChanged > 0) {
            $metarAge = $sourceTimestamps['metar']['age'];
            
            $metarWarning = getMetarStaleWarningSeconds();
            $metarError = getMetarStaleErrorSeconds();
            $metarFailclosed = getMetarStaleFailclosedSeconds();
            
            if ($metarAge < $metarWarning) {
                $metarStatus = 'operational';
                $metarMessage = 'Fresh';
            } elseif ($metarAge < $metarError) {
                $metarStatus = 'operational';
                $metarMessage = 'Recent (warning)';
            } elseif ($metarAge < $metarFailclosed) {
                $metarStatus = 'degraded';
                $metarMessage = 'Stale (error)';
            } else {
                $metarStatus = 'down';
                $metarMessage = 'Expired';
            }
        } else {
            $metarStatus = 'down';
            $metarMessage = 'No timestamp available';
        }
        
        $httpErrorInfo = $getHttpErrorInfo($airportId, 'metar');
        if ($httpErrorInfo !== null && ($metarStatus === 'down' || $metarStatus === 'degraded' || $httpErrorInfo['in_backoff'])) {
            if ($httpErrorInfo['http_code'] !== null) {
                $metarMessage .= ' - HTTP ' . $httpErrorInfo['http_code'];
            }
            if (isset($httpErrorInfo['failure_reason']) && $httpErrorInfo['failure_reason'] !== null) {
                $metarMessage .= ' (' . $httpErrorInfo['failure_reason'] . ')';
            }
        }
        
        $weatherSources[] = [
            'name' => 'NOAA Aviation Weather',
            'status' => $metarStatus,
            'message' => $metarMessage,
            'lastChanged' => $metarLastChanged
        ];
    }
    
    // Check for backup sources (sources with backup: true)
    $backupSourceType = null;
    if (isset($airport['weather_sources']) && is_array($airport['weather_sources'])) {
        foreach ($airport['weather_sources'] as $source) {
            if (!empty($source['backup']) && !empty($source['type'])) {
                $backupSourceType = $source['type'];
                break;
            }
        }
    }
    if ($backupSourceType && $sourceTimestamps['backup']['available']) {
        $backupSourceName = getWeatherSourceDisplayName($backupSourceType) . ' (Backup)';
        $backupStatus = 'standby';
        $backupMessage = 'Standby';
        $backupLastChanged = $sourceTimestamps['backup']['timestamp'];
        
        // Determine if backup is actively providing data (vs standby)
        // Backup is active when it has fresh data and primary source is stale
        $backupActive = false;
        $weatherCacheFile = getWeatherCachePath($airportId);
        if (file_exists($weatherCacheFile)) {
            $weatherData = @json_decode(@file_get_contents($weatherCacheFile), true);
            if (is_array($weatherData)) {
                if (isset($weatherData['backup_status'])) {
                    $backupActive = ($weatherData['backup_status'] === 'active');
                } else {
                    // Fallback: calculate based on timestamps (for backward compatibility)
                    $backupAge = isset($weatherData['last_updated_backup']) && $weatherData['last_updated_backup'] > 0
                        ? time() - $weatherData['last_updated_backup']
                        : PHP_INT_MAX;
                    $primaryAge = isset($weatherData['last_updated_primary']) && $weatherData['last_updated_primary'] > 0
                        ? time() - $weatherData['last_updated_primary']
                        : PHP_INT_MAX;
                    $backupActive = ($backupAge < $warningSeconds) && ($primaryAge >= $warningSeconds);
                }
            }
        }
        
        if ($backupLastChanged > 0) {
            $backupAge = $sourceTimestamps['backup']['age'];
            
            $backupCircuit = checkWeatherCircuitBreaker($airportId, 'backup');
            
            if ($backupCircuit['skip']) {
                $backupStatus = 'failed';
                $failureReason = $backupCircuit['last_failure_reason'] ?? null;
                $backupMessage = $failureReason ? 'Circuit breaker open: ' . $failureReason : 'Circuit breaker open';
            } elseif ($backupActive) {
                if ($backupAge < $warningSeconds) {
                    $backupStatus = 'operational';
                    $backupMessage = 'Active';
                } elseif ($backupAge < $errorSeconds) {
                    $backupStatus = 'operational';
                    $backupMessage = 'Active (warning)';
                } elseif ($backupAge < $failclosedSeconds) {
                    $backupStatus = 'degraded';
                    $backupMessage = 'Active (error)';
                } else {
                    $backupStatus = 'down';
                    $backupMessage = 'Active (failclosed)';
                }
            } else {
                if ($backupAge < $warningSeconds) {
                    $backupStatus = 'operational';
                    $backupMessage = 'Standby (ready)';
                } elseif ($backupAge < $errorSeconds) {
                    $backupStatus = 'operational';
                    $backupMessage = 'Standby (warning)';
                } elseif ($backupAge < $failclosedSeconds) {
                    $backupStatus = 'degraded';
                    $backupMessage = 'Standby (error)';
                } else {
                    $backupStatus = 'down';
                    $backupMessage = 'Standby (failclosed)';
                }
            }
        } else {
            // Check circuit breaker even if no timestamp
            $backupCircuit = checkWeatherCircuitBreaker($airportId, 'backup');
            if ($backupCircuit['skip']) {
                $backupStatus = 'failed';
                $failureReason = $backupCircuit['last_failure_reason'] ?? null;
                $backupMessage = $failureReason ? 'Circuit breaker open: ' . $failureReason : 'Circuit breaker open';
            } else {
                $backupStatus = $backupActive ? 'operational' : 'standby';
                $backupMessage = $backupActive ? 'Active (no timestamp)' : 'Standby (no timestamp)';
            }
        }
        
        // Check for HTTP error code to append to message
        $httpErrorInfo = $getHttpErrorInfo($airportId, 'backup');
        if ($httpErrorInfo !== null && ($backupStatus === 'down' || $backupStatus === 'degraded' || $backupStatus === 'failed' || $httpErrorInfo['in_backoff'])) {
            if ($httpErrorInfo['http_code'] !== null) {
                $backupMessage .= ' - HTTP ' . $httpErrorInfo['http_code'];
            }
            if (isset($httpErrorInfo['failure_reason']) && $httpErrorInfo['failure_reason'] !== null) {
                $backupMessage .= ' (' . $httpErrorInfo['failure_reason'] . ')';
            }
        }
        
        $weatherSources[] = [
            'name' => $backupSourceName,
            'status' => $backupStatus,
            'message' => $backupMessage,
            'lastChanged' => $backupLastChanged
        ];
    }
    
    // Store weather sources (similar to webcam cameras) - only if we have sources
    if (!empty($weatherSources)) {
        $health['components']['weather'] = [
            'name' => 'Weather Sources',
            'sources' => $weatherSources
        ];
    }
    
    // Check webcam caches - per-camera status
    // Use shared helper for timestamps, but we still need per-camera status
    $webcamCacheDir = CACHE_WEBCAMS_DIR;
    $webcamCacheDirResolved = @realpath($webcamCacheDir) ?: $webcamCacheDir;
    $webcams = $airport['webcams'] ?? [];
    $webcamStatus = 'operational';
    $webcamIssues = [];
    $webcamComponents = [];
    $totalCams = 0;
    
    // Check if cache directory exists and is readable
    $webcamCacheDirExists = is_dir($webcamCacheDirResolved);
    $webcamCacheDirReadable = $webcamCacheDirExists && is_readable($webcamCacheDirResolved);
    
    if (empty($webcams)) {
        $webcamStatus = 'degraded';
        $webcamIssues[] = 'No webcams configured';
    } else {
        $healthyCams = 0;
        $totalCams = count($webcams);
        
        foreach ($webcams as $idx => $cam) {
            $isPush = (isset($cam['type']) && $cam['type'] === 'push')
                   || isset($cam['push_config']);
            $cameraType = $isPush ? 'Push' : 'Pull';
            $camName = $cam['name'] ?? "Webcam {$idx}";
            
            $cacheDir = getWebcamCameraDir($airportId, $idx);
            $cacheJpg = $cacheDir . '/current.jpg';
            
            // Staleness from last-completed frame (promoted), not current.jpg mtime; aligns with API
            $lastCompletedTimestamp = webcam_get_last_completed_timestamp_for_freshness($airportId, $idx);
            $variantCoverage = null;
            
            $availableVariants = null;
            $totalVariants = null;
            if ($lastCompletedTimestamp > 0) {
                $variantCounts = getVariantAvailabilityCounts($airportId, $idx, $lastCompletedTimestamp);
                if ($variantCounts !== null) {
                    $availableVariants = $variantCounts['available'];
                    $totalVariants = $variantCounts['total'];
                    $variantCoverage = $availableVariants / $totalVariants;
                }
            }
            
            $camStatus = 'operational';
            $camMessage = '';
            $camLastChanged = 0;
            
            $warningThreshold = getStaleWarningSeconds($airport);
            $errorThreshold = getStaleErrorSeconds($airport);
            $failclosedThreshold = getStaleFailclosedSeconds($airport);
            
            $errorFile = $cacheJpg . '.error.json';
            $hasError = !$isPush && file_exists($errorFile);
            
            $inBackoff = false;
            $failureReason = null;
            if (!$isPush) {
                $backoffData = getCachedBackoffData();
                $key = $airportId . '_' . $idx;
                if (isset($backoffData[$key])) {
                    $backoffUntil = $backoffData[$key]['next_allowed_time'] ?? 0;
                    $inBackoff = $backoffUntil > time();
                    if ($inBackoff) {
                        $failureReason = $backoffData[$key]['last_failure_reason'] ?? null;
                    }
                }
            }
            
            if ($hasError || $inBackoff) {
                $camStatus = 'degraded';
                if ($inBackoff && $failureReason) {
                    $camMessage = 'In backoff: ' . $failureReason;
                } else {
                    $camMessage = $hasError ? 'Has errors' : 'In backoff';
                }
            } elseif ($lastCompletedTimestamp > 0) {
                $cacheAge = time() - $lastCompletedTimestamp;
                $camLastChanged = $lastCompletedTimestamp;
                
                if ($cacheAge < $warningThreshold) {
                    $camStatus = 'operational';
                    $camMessage = '';
                    $healthyCams++;
                } elseif ($cacheAge < $errorThreshold) {
                    $camStatus = 'operational';
                    $camMessage = 'Stale (warning)';
                    $healthyCams++;
                } elseif ($cacheAge < $failclosedThreshold) {
                    $camStatus = 'degraded';
                    $camMessage = 'Stale (error)';
                } else {
                    $camStatus = 'down';
                    $camMessage = 'Stale (failclosed)';
                }
            } else {
                $camStatus = 'down';
                if (!$webcamCacheDirExists) {
                    $camMessage = 'Cache directory does not exist';
                } elseif (!$webcamCacheDirReadable) {
                    $camMessage = 'Cache directory not readable';
                } else {
                    $camMessage = 'No completed frame available';
                }
            }
            
            // Get image metrics for this camera
            $imageMetrics = getWebcamImageMetrics($airportId, $idx);
            $verified = $imageMetrics['verified'] ?? 0;
            $rejected = $imageMetrics['rejected'] ?? 0;
            
            // Build detailed message: [Status •] Verified/Rejected • Variants
            $messageParts = [];
            
            // Add status message only if there's an issue (not needed when healthy)
            if (!empty($camMessage)) {
                $messageParts[] = $camMessage;
            }
            
            // Add verification metrics for all cameras (24h rolling window)
            $messageParts[] = "Verified {$verified} / Rejected {$rejected} (24h)";
            
            // Add variant coverage
            if ($lastCompletedTimestamp > 0 && isset($variantCoverage)) {
                $coveragePercent = round($variantCoverage * 100);
                if ($variantCoverage >= 0.9) {
                    $messageParts[] = "{$coveragePercent}% variants available";
                } elseif ($variantCoverage >= 0.5) {
                    $messageParts[] = "{$coveragePercent}% variants (degraded)";
                    if ($camStatus === 'operational') {
                        $camStatus = 'degraded';
                    }
                } else {
                    $messageParts[] = "{$coveragePercent}% variants (low coverage)";
                    if ($camStatus === 'operational') {
                        $camStatus = 'degraded';
                    }
                }
            }
            
            $detailedMessage = implode(' • ', $messageParts);
            
            // Add per-camera component
            $webcamComponent = [
                'name' => "{$camName} ({$cameraType})",
                'status' => $camStatus,
                'message' => $detailedMessage,
                'lastChanged' => $camLastChanged,
                'variant_coverage' => isset($variantCoverage) ? round($variantCoverage * 100, 1) : null,
                'available_variants' => $availableVariants,
                'total_variants' => $totalVariants,
                'image_metrics' => $imageMetrics
            ];
            
            $webcamComponents[] = $webcamComponent;
            
            // Track issues for aggregate message
            if ($camStatus === 'down') {
                $webcamIssues[] = "{$camName}: {$camMessage}";
            } elseif ($camStatus === 'degraded') {
                if (empty($webcamIssues)) {
                    $webcamIssues[] = "{$camName}: {$camMessage}";
                }
            }
        }
        
        // Determine aggregate status: any down = down, any degraded = degraded, else operational
        $hasDown = false;
        $hasDegraded = false;
        foreach ($webcamComponents as $comp) {
            if ($comp['status'] === 'down') {
                $hasDown = true;
                break;
            } elseif ($comp['status'] === 'degraded') {
                $hasDegraded = true;
            }
        }
        
        if ($hasDown) {
            $webcamStatus = 'down';
        } elseif ($hasDegraded) {
            $webcamStatus = 'degraded';
        } else {
            $webcamStatus = 'operational';
        }
    }
    
    $webcamMessage = empty($webcamIssues) 
        ? ($totalCams > 0 ? "All {$totalCams} webcam(s) operational" : 'No webcams configured')
        : implode(', ', array_slice($webcamIssues, 0, 2)); // Show max 2 issues
    
    // Find most recent webcam cache file modification time
    $webcamLastChanged = 0;
    foreach ($webcamComponents as $comp) {
        if ($comp['lastChanged'] > $webcamLastChanged) {
            $webcamLastChanged = $comp['lastChanged'];
        }
    }
    
    // Calculate cache statistics for this airport
    $airportCacheStats = [
        'total_images' => 0,
        'total_size_bytes' => 0,
        'oldest_image_time' => 0,
        'newest_image_time' => 0,
        'images_verified' => 0,
        'images_rejected' => 0
    ];
    
    // Aggregate upload metrics from all cameras (24-hour accepted/rejected counts)
    foreach ($webcamComponents as $comp) {
        if (isset($comp['image_metrics'])) {
            $airportCacheStats['images_verified'] += $comp['image_metrics']['verified'] ?? 0;
            $airportCacheStats['images_rejected'] += $comp['image_metrics']['rejected'] ?? 0;
        }
    }
    
    if ($totalCams > 0) {
        $airportWebcamDir = CACHE_WEBCAMS_DIR . '/' . $airportId;
        if (is_dir($airportWebcamDir)) {
            $camDirs = glob($airportWebcamDir . '/*', GLOB_ONLYDIR);
            foreach ($camDirs as $camDir) {
                $dateDirs = glob($camDir . '/????-??-??', GLOB_ONLYDIR);
                $files = [];
                if ($dateDirs !== false) {
                    foreach ($dateDirs as $dateDir) {
                        $hourDirs = glob($dateDir . '/[0-2][0-9]', GLOB_ONLYDIR);
                        if ($hourDirs !== false) {
                            foreach ($hourDirs as $hourDir) {
                                $files = array_merge($files, globWebcamHourDirImageFiles($hourDir));
                            }
                        }
                    }
                }
                if ($files) {
                    foreach ($files as $file) {
                        // Skip symlinks to avoid double-counting; skip missing (staging files can be deleted mid-scan)
                        if (!is_link($file) && file_exists($file)) {
                            $size = @filesize($file);
                            $mtime = @filemtime($file);
                            if ($size === false || $mtime === false) {
                                continue;
                            }
                            $airportCacheStats['total_images']++;
                            $airportCacheStats['total_size_bytes'] += $size;
                            
                            if ($airportCacheStats['oldest_image_time'] === 0 || $mtime < $airportCacheStats['oldest_image_time']) {
                                $airportCacheStats['oldest_image_time'] = $mtime;
                            }
                            if ($mtime > $airportCacheStats['newest_image_time']) {
                                $airportCacheStats['newest_image_time'] = $mtime;
                            }
                        }
                    }
                }
            }
        }
    }
    
    // Format cache summary message
    $cacheSummary = '';
    if ($airportCacheStats['total_images'] > 0) {
        $sizeMB = round($airportCacheStats['total_size_bytes'] / (1024 * 1024), 1);
        $imagesPerCam = round($airportCacheStats['total_images'] / $totalCams);
        $cacheSummary = "{$airportCacheStats['total_images']} cached images ({$sizeMB} MB) • ~{$imagesPerCam} per camera";
    } else {
        $cacheSummary = 'No cached images';
    }
    
    // Store webcam cameras - only if we have cameras
    if (!empty($webcamComponents)) {
        $health['components']['webcams'] = [
            'name' => 'Webcams',
            'status' => $webcamStatus,
            'message' => $webcamMessage,
            'lastChanged' => $webcamLastChanged,
            'cameras' => $webcamComponents, // Per-camera details
            'cache_summary' => $cacheSummary,
            'cache_stats' => $airportCacheStats
        ];
    }

    require_once __DIR__ . '/bridge/status.php';
    $bridgeHostsComponent = buildAirportBridgeHostsComponent($airportId, $airport);
    if ($bridgeHostsComponent !== null) {
        $health['components']['bridge_hosts'] = $bridgeHostsComponent;
    }
    
    // Overall airport status: down > degraded (incl. host/component maintenance) > operational.
    // Host "maintenance" is not the same as config airport maintenance (applied below).
    $hasDown = false;
    $hasDegraded = false;
    foreach ($health['components'] as $comp) {
        if (isset($comp['sources']) && is_array($comp['sources'])) {
            foreach ($comp['sources'] as $source) {
                $srcStatus = $source['status'] ?? '';
                if ($srcStatus === 'down') {
                    $hasDown = true;
                    break 2; // Break out of both loops
                }
                if ($srcStatus === 'degraded' || $srcStatus === 'failed') {
                    $hasDegraded = true;
                }
            }
        }
        elseif (isset($comp['cameras']) && is_array($comp['cameras'])) {
            foreach ($comp['cameras'] as $camera) {
                if ($camera['status'] === 'down') {
                    $hasDown = true;
                    break 2; // Break out of both loops
                } elseif ($camera['status'] === 'degraded') {
                    $hasDegraded = true;
                }
            }
        }
        elseif (isset($comp['hosts']) && is_array($comp['hosts'])) {
            foreach ($comp['hosts'] as $hostRow) {
                $hostStatus = $hostRow['status'] ?? '';
                if ($hostStatus === 'down') {
                    $hasDown = true;
                    break 2;
                }
                if ($hostStatus === 'degraded' || $hostStatus === 'maintenance') {
                    $hasDegraded = true;
                }
            }
        }
        elseif (isset($comp['status'])) {
            if ($comp['status'] === 'down') {
                $hasDown = true;
                break;
            } elseif ($comp['status'] === 'degraded' || $comp['status'] === 'maintenance') {
                $hasDegraded = true;
            }
        }
    }
    
    $health['status'] = $hasDown ? 'down' : ($hasDegraded ? 'degraded' : 'operational');
    
    // Maintenance mode overrides all other statuses
    if (isAirportInMaintenance($airport)) {
        $health['status'] = 'maintenance';
    }
    
    $health['limited_availability'] = isAirportLimitedAvailability($airport);
    
    // limited_availability: show special banner only when all local sources down (one down = normal outage)
    $health['all_sources_down'] = false;
    if ($health['limited_availability'] && $hasDown) {
        $outageStatus = checkDataOutageStatus($airportId, $airport);
        $health['all_sources_down'] = ($outageStatus !== null);
    }
    
    return $health;
}

/**
 * Public API endpoints probed by the status page health check.
 *
 * Extracted so the endpoint set can be asserted without making real HTTP
 * calls. kspb is the probe airport because it is commonly available.
 *
 * @return array<string,string> Map of endpoint path to display name.
 */
function getPublicApiHealthEndpoints(): array {
    return [
        '/api/v1/status' => 'API Status',
        '/api/v1/airports' => 'List Airports',
        '/api/v1/airports/kspb' => 'Airport Details',
        '/api/v1/airports/kspb/weather' => 'Weather Data',
        '/api/v1/airports/kspb/webcams' => 'Webcam List',
        '/api/v1/airports/kspb/weather/history' => 'Weather History',
        '/api/v1/weather/bulk?airports=kspb' => 'Bulk Weather',
        '/api/v1/weathercam/bulk?operator=aviationwx' => 'Bulk Weathercams',
    ];
}

/**
 * Check Public API health
 * 
 * Performs lightweight health checks on public API endpoints.
 * Results are cached to avoid excessive internal requests.
 * 
 * @return array {
 *   'status' => 'operational'|'degraded'|'down',
 *   'endpoints' => array
 * }
 */
function checkPublicApiHealth(): array {
    $health = [
        'status' => 'operational',
        'endpoints' => []
    ];
    
    // Define endpoints to check
    // Use kspb as test airport since it's commonly available
    $endpoints = getPublicApiHealthEndpoints();
    
    $hasDown = false;
    $hasDegraded = false;
    
    foreach ($endpoints as $endpoint => $name) {
        $result = performPublicApiHealthCheck($endpoint);
        
        $health['endpoints'][] = [
            'name' => $name,
            'endpoint' => $endpoint,
            'status' => $result['status'],
            'message' => $result['message'],
            'response_time_ms' => $result['response_time_ms']
        ];
        
        if ($result['status'] === 'down') {
            $hasDown = true;
        } elseif ($result['status'] === 'degraded') {
            $hasDegraded = true;
        }
    }
    
    // Determine overall API health
    if ($hasDown) {
        $health['status'] = 'down';
    } elseif ($hasDegraded) {
        $health['status'] = 'degraded';
    } else {
        $health['status'] = 'operational';
    }
    
    return $health;
}

/**
 * Perform a health check on a single API endpoint
 * 
 * @param string $endpoint The endpoint path to check
 * @return array {status: string, message: string, response_time_ms: int}
 */
function performPublicApiHealthCheck(string $endpoint): array {
    $start = microtime(true);
    
    // Use internal request with health check header
    $context = stream_context_create([
        'http' => [
            'header' => "X-Health-Check: internal\r\n",
            'timeout' => 5,
            'ignore_errors' => true
        ]
    ]);
    
    // Use localhost to avoid going through the network
    $url = 'http://127.0.0.1' . $endpoint;
    $response = @file_get_contents($url, false, $context);
    $elapsed = (microtime(true) - $start) * 1000;
    
    // Check HTTP response code (use http_get_last_response_headers() on PHP 8.4+)
    $httpCode = 0;
    $headers = (function_exists('http_get_last_response_headers'))
        ? (http_get_last_response_headers() ?? [])
        : ($http_response_header ?? []);
    if (is_array($headers)) {
        foreach ($headers as $header) {
            if (preg_match('/HTTP\/\d\.\d\s+(\d+)/', $header, $matches)) {
                $httpCode = (int)$matches[1];
                break;
            }
        }
    }
    
    // Determine status
    if ($response === false || $httpCode === 0) {
        return [
            'status' => 'down',
            'message' => 'Endpoint unreachable',
            'response_time_ms' => round($elapsed)
        ];
    }
    
    if ($httpCode >= 500) {
        return [
            'status' => 'down',
            'message' => 'Server error (HTTP ' . $httpCode . ')',
            'response_time_ms' => round($elapsed)
        ];
    }
    
    if ($httpCode >= 400) {
        return [
            'status' => 'degraded',
            'message' => 'Client error (HTTP ' . $httpCode . ')',
            'response_time_ms' => round($elapsed)
        ];
    }
    
    // Check response time (slow = degraded)
    if ($elapsed > 2000) {
        return [
            'status' => 'degraded',
            'message' => 'Slow response (' . round($elapsed) . 'ms)',
            'response_time_ms' => round($elapsed)
        ];
    }
    
    return [
        'status' => 'operational',
        'message' => 'OK (' . round($elapsed) . 'ms)',
        'response_time_ms' => round($elapsed)
    ];
}

/**
 * Get cached backoff data
 * 
 * Uses static variable to cache backoff data within request lifecycle.
 * APCu not needed as backoff file is small and read-once per request.
 * 
 * @return array Backoff data array (empty if file doesn't exist)
 */
function getCachedBackoffData(): array {
    static $backoffData = null;
    
    if ($backoffData === null) {
        $backoffFile = __DIR__ . '/../cache/backoff.json';
        if (file_exists($backoffFile)) {
            $content = @file_get_contents($backoffFile);
            $backoffData = $content !== false ? (@json_decode($content, true) ?: []) : [];
        } else {
            $backoffData = [];
        }
    }
    
    return $backoffData;
}
