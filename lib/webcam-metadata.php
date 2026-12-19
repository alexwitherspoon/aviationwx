<?php
/**
 * Webcam Metadata Cache
 * 
 * Stores webcam image metadata in APCu (24h TTL).
 * Falls back to file read if APCu unavailable.
 */

require_once __DIR__ . '/cache-paths.php';
require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/webcam-format-generation.php';
require_once __DIR__ . '/exif-utils.php';
require_once __DIR__ . '/config.php';

// APCu TTL: 24 hours
if (!defined('WEBCAM_METADATA_TTL')) {
    define('WEBCAM_METADATA_TTL', 86400); // 24 hours
}

/**
 * Get webcam metadata from APCu or file
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return array|null Metadata array or null if unavailable
 */
function getWebcamMetadata(string $airportId, int $camIndex): ?array {
    $key = "webcam_meta_{$airportId}_{$camIndex}";
    
    if (function_exists('apcu_fetch')) {
        $meta = @apcu_fetch($key);
        if ($meta !== false && is_array($meta)) {
            // Validate that cached timestamp matches latest file timestamp
            // This handles CLI/FPM APCu isolation (CLI scheduler writes don't affect FPM cache)
            $latestTimestamp = getLatestImageTimestamp($airportId, $camIndex);
            if ($latestTimestamp > 0 && isset($meta['timestamp']) && $meta['timestamp'] === $latestTimestamp) {
                return $meta;
            }
            // Cache is stale - fall through to rebuild
        }
    }
    
    $originalFile = getWebcamOriginalPath($airportId, $camIndex);
    if ($originalFile === null || !file_exists($originalFile)) {
        return null;
    }
    
    $meta = buildWebcamMetadataFromFile($originalFile, $airportId, $camIndex);
    if ($meta === null) {
        return null;
    }
    
    if (function_exists('apcu_store')) {
        @apcu_store($key, $meta, WEBCAM_METADATA_TTL);
    }
    
    return $meta;
}

/**
 * Clear all webcam metadata cache entries from APCu
 * 
 * Used when config changes to ensure webcam names and other config-dependent
 * metadata are refreshed from the updated config.
 * 
 * @return void
 */
function clearWebcamMetadataCache(): void {
    if (!function_exists('apcu_delete')) {
        return;
    }
    
    // Get all APCu cache entries and delete webcam metadata keys
    $info = @apcu_cache_info(false);
    if (!is_array($info) || !isset($info['cache_list'])) {
        return;
    }
    
    foreach ($info['cache_list'] as $entry) {
        $key = $entry['info'] ?? $entry['key'] ?? null;
        if ($key !== null && strpos($key, 'webcam_meta_') === 0) {
            @apcu_delete($key);
        }
    }
}

/**
 * Update webcam metadata in APCu
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param string $originalFile Path to original image file
 * @return bool True on success
 */
function updateWebcamMetadata(string $airportId, int $camIndex, string $originalFile): bool {
    if (!file_exists($originalFile)) {
        return false;
    }
    
    $meta = buildWebcamMetadataFromFile($originalFile, $airportId, $camIndex);
    if ($meta === null) {
        return false;
    }
    
    $key = "webcam_meta_{$airportId}_{$camIndex}";
    
    if (function_exists('apcu_store')) {
        @apcu_store($key, $meta, WEBCAM_METADATA_TTL);
        return true;
    }
    
    return false;
}

/**
 * Build metadata array from image file
 * 
 * @param string $filePath Path to image file
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return array|null Metadata array or null on failure
 */
function buildWebcamMetadataFromFile(string $filePath, string $airportId, int $camIndex): ?array {
    $dims = getImageDimensions($filePath);
    if ($dims === null) {
        return null;
    }
    
    $width = $dims['width'];
    $height = $dims['height'];
    $aspectRatio = $width / $height;
    
    $format = detectImageFormat($filePath);
    if ($format === null) {
        $format = 'jpg';
    }
    
    $timestamp = getSourceCaptureTime($filePath);
    if ($timestamp <= 0) {
        $timestamp = filemtime($filePath) ?: time();
    }
    
    $config = loadConfig();
    $camName = null;
    if ($config !== null && isset($config['airports'][$airportId]['webcams'][$camIndex])) {
        $camName = $config['airports'][$airportId]['webcams'][$camIndex]['name'] ?? null;
    }
    
    $variantHeights = getVariantHeights($airportId, $camIndex);
    
    $exifData = null;
    if (function_exists('exif_read_data') && ($format === 'jpg' || $format === 'jpeg')) {
        $exif = @exif_read_data($filePath, 'EXIF', true);
        if ($exif !== false) {
            $exifData = [
                'datetime_original' => $exif['EXIF']['DateTimeOriginal'] ?? $exif['DateTimeOriginal'] ?? null,
                'make' => $exif['IFD0']['Make'] ?? null,
                'model' => $exif['IFD0']['Model'] ?? null,
            ];
        }
    }
    
    return [
        'width' => $width,
        'height' => $height,
        'aspect_ratio' => round($aspectRatio, 6),
        'format' => $format,
        'timestamp' => $timestamp,
        'name' => $camName,
        'variant_heights' => $variantHeights,
        'exif' => $exifData,
        'last_updated' => time(),
    ];
}

/**
 * Get variant heights for a camera
 * 
 * Priority: camera-level → airport-level → global → default [1080, 720, 360]
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param array|null $config Already-loaded configuration, or null to load it
 * @return array Array of heights (integers)
 */
function getVariantHeights(string $airportId, int $camIndex, ?array $config = null): array {
    $config ??= loadConfig();
    if ($config === null) {
        return [1080, 720, 360];
    }
    
    if (isset($config['airports'][$airportId]['webcams'][$camIndex]['variant_heights'])) {
        $heights = $config['airports'][$airportId]['webcams'][$camIndex]['variant_heights'];
        if (is_array($heights) && !empty($heights)) {
            return validateVariantHeights($heights);
        }
    }
    
    if (isset($config['airports'][$airportId]['webcam_variant_heights'])) {
        $heights = $config['airports'][$airportId]['webcam_variant_heights'];
        if (is_array($heights) && !empty($heights)) {
            return validateVariantHeights($heights);
        }
    }
    
    if (isset($config['config']['webcam_variant_heights'])) {
        $heights = $config['config']['webcam_variant_heights'];
        if (is_array($heights) && !empty($heights)) {
            return validateVariantHeights($heights);
        }
    }
    
    return [1080, 720, 360];
}

/**
 * Validate and sanitize variant heights
 * 
 * @param array $heights Array of height values
 * @return array Validated array of heights (integers, 1-5000, sorted descending)
 */
function validateVariantHeights(array $heights): array {
    $validated = [];
    
    foreach ($heights as $height) {
        $height = (int)$height;
        if ($height >= 1 && $height <= 5000) {
            $validated[] = $height;
        }
    }
    
    $validated = array_unique($validated);
    rsort($validated);
    
    return $validated;
}

/**
 * Get path to the newest servable original image
 *
 * Prefers original.{format} symlinks. Falls back to a directory scan when none
 * are valid. Unservable files are skipped so a leftover JPEG cannot hide PNG.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return string|null Path to original file or null if not found
 */
function getWebcamOriginalPath(string $airportId, int $camIndex): ?string {
    $bestPath = null;
    $bestRank = -1;
    foreach (getSupportedWebcamSourceFormats() as $format) {
        $symlink = getWebcamOriginalSymlinkPath($airportId, $camIndex, $format);
        if (!is_link($symlink)) {
            continue;
        }
        $realPath = readlink($symlink);
        if ($realPath === false) {
            continue;
        }
        $fullPath = dirname($symlink) . '/' . $realPath;
        $rank = webcamServableOriginalCaptureRank($fullPath);
        if ($rank === null || $rank <= $bestRank) {
            continue;
        }
        $bestRank = $rank;
        $bestPath = $fullPath;
    }
    if ($bestPath !== null) {
        return $bestPath;
    }

    // No valid symlink: fall back to a directory scan and prefer the newest
    // manifest-complete frame so a fresh original whose variants are still
    // generating never becomes current. When no frame has a manifest, serve
    // the newest servable original instead.
    $completePath = null;
    $completeRank = -1;
    $anyPath = null;
    $anyRank = -1;
    foreach (getWebcamImageFiles($airportId, $camIndex, '*_original.' . webcamSupportedOriginalGlobBrace()) as $file) {
        if (is_link($file)) {
            continue;
        }
        $rank = webcamServableOriginalCaptureRank($file);
        if ($rank === null) {
            continue;
        }
        if ($rank > $anyRank) {
            $anyRank = $rank;
            $anyPath = $file;
        }

        // The complete-frame check needs a real capture timestamp, because the
        // manifest lives in the frames dir derived from that timestamp. A rank
        // from the mtime fallback (a non-timestamped basename) has no manifest,
        // so only files named {timestamp}_original.* qualify.
        if (preg_match('/^(\d+)_original\./', basename($file), $matches) === 1) {
            $timestamp = (int) $matches[1];
            if ($timestamp > $completeRank && isWebcamFramePromotionComplete($airportId, $camIndex, $timestamp)) {
                $completeRank = $timestamp;
                $completePath = $file;
            }
        }
    }

    return $completePath ?? $anyPath;
}

/**
 * Whether a frame has finished promoting, marked by its variant manifest.
 *
 * The pipeline writes {timestamp}_manifest.json after the original and all
 * sized variants are generated, so its presence distinguishes a complete frame
 * from one whose variants are still being written. Reads the disk file directly
 * because APCu cache is per-SAPI: the web (FPM) process cannot see the worker's
 * (CLI) cache.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param int $timestamp Frame capture timestamp
 * @return bool True when the frame's manifest file exists
 */
function isWebcamFramePromotionComplete(string $airportId, int $camIndex, int $timestamp): bool {
    $manifestFile = getWebcamFramesDir($airportId, $camIndex, $timestamp)
        . '/' . $timestamp . '_manifest.json';

    return is_file($manifestFile);
}

/**
 * Get the current servable original and its capture identity.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return array{path: string, format: string, timestamp: int}|null
 */
function getCurrentServableWebcamOriginal(string $airportId, int $camIndex): ?array
{
    $path = getWebcamOriginalPath($airportId, $camIndex);
    if ($path === null) {
        return null;
    }

    $format = detectServableWebcamImageFormat($path);
    $timestamp = webcamServableOriginalCaptureRank($path);
    if ($format === null || $timestamp === null || $timestamp <= 0) {
        return null;
    }

    return ['path' => $path, 'format' => $format, 'timestamp' => $timestamp];
}

/**
 * Get staging file path for a variant
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index
 * @param string|int $size Size: "original" or numeric height
 * @param string $format Format: 'jpg' or 'webp'
 * @return string Staging file path
 */
function getStagingPathForVariant(string $airportId, int $camIndex, $size, string $format): string {
    $cacheDir = getWebcamCameraDir($airportId, $camIndex);
    
    if ($size === 'original') {
        return $cacheDir . '/staging_original.' . $format . '.tmp';
    } else {
        return $cacheDir . '/staging_' . (int)$size . '_' . $format . '.tmp';
    }
}

/**
 * Get image file path for requested size and format
 *
 * Falls back to staging files if promotion is in progress, waiting up to 100ms.
 * That fallback is for live current-image serving. Historical lookups must use
 * timestamped files only so an old immutable URL cannot return the live staging frame.
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index
 * @param int $timestamp Image timestamp
 * @param string|int $size Size: "original" or numeric height
 * @param string $format Format: 'jpg' or 'webp'
 * @return string|null File path or null if not found
 */
function getImagePathForSize(string $airportId, int $camIndex, int $timestamp, $size, string $format): ?string {
    require_once __DIR__ . '/logger.php';
    
    if ($size === 'original') {
        $path = getWebcamOriginalTimestampedPath($airportId, $camIndex, $timestamp, $format);
    } else {
        $path = getWebcamVariantPath($airportId, $camIndex, $timestamp, (int)$size, $format);
    }
    
    if (file_exists($path)) {
        return $path;
    }
    
    // Fallback to staging file (promotion in progress)
    $stagingPath = getStagingPathForVariant($airportId, $camIndex, $size, $format);
    if (file_exists($stagingPath)) {
        $maxWait = 100; // milliseconds
        $waited = 0;
        $waitInterval = 10;
        
        while ($waited < $maxWait && !file_exists($path)) {
            usleep($waitInterval * 1000);
            $waited += $waitInterval;
        }
        
        if (file_exists($path)) {
            return $path;
        }
        
        // Serve staging file directly (rename is atomic, file is complete)
        if (file_exists($stagingPath) && filesize($stagingPath) > 0) {
            aviationwx_log('debug', 'webcam serving from staging file', [
                'airport' => $airportId,
                'cam' => $camIndex,
                'timestamp' => $timestamp,
                'size' => $size,
                'format' => $format
            ], 'app');
            return $stagingPath;
        }
    }
    
    return null;
}

/**
 * Native original for a timestamp: path plus format from file headers.
 *
 * Skips unreadable candidates so a leftover corrupt jpg cannot hide a valid png.
 * Returns unknown only when at least one original file exists and none are a
 * supported type.
 *
 * @param string $airportId Airport ID
 * @param int $camIndex Camera index (0-based)
 * @param int $timestamp Frame timestamp
 * @return array{ok: true, path: string, format: string}|array{ok: false, error: 'missing'|'unknown'}
 */
function resolveWebcamOriginalAtTimestamp(string $airportId, int $camIndex, int $timestamp): array
{
    if ($timestamp <= 0) {
        return ['ok' => false, 'error' => 'missing'];
    }

    $sawFile = false;
    foreach (getSupportedWebcamSourceFormats() as $format) {
        foreach (webcamSourceFormatFileExtensions($format) as $ext) {
            $path = getWebcamOriginalTimestampedPath($airportId, $camIndex, $timestamp, $ext);
            if (!file_exists($path)) {
                continue;
            }

            $sawFile = true;
            $detected = detectServableWebcamImageFormat($path);
            if ($detected === null) {
                continue;
            }

            return ['ok' => true, 'path' => $path, 'format' => $detected];
        }
    }

    return ['ok' => false, 'error' => $sawFile ? 'unknown' : 'missing'];
}

/**
 * Get available variants for an image
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index
 * @param int $timestamp Image timestamp
 * @param array|null $config Already-loaded configuration, or null to load it
 * @return array<int|string, list<string>> Map of variant key ('original' as a string, or numeric height) to available formats
 */
function getAvailableVariants(string $airportId, int $camIndex, int $timestamp, ?array $config = null): array {
    $cacheDir = getWebcamCameraDir($airportId, $camIndex);
    if (!is_dir($cacheDir)) {
        return [];
    }
    
    $enabledFormats = getEnabledWebcamFormats($config);
    
    $variants = [];
    
    foreach (getSupportedWebcamSourceFormats() as $format) {
        foreach (webcamSourceFormatFileExtensions($format) as $ext) {
            $path = getWebcamOriginalTimestampedPath($airportId, $camIndex, $timestamp, $ext);
            if (!file_exists($path)) {
                continue;
            }
            $detected = detectServableWebcamImageFormat($path);
            if ($detected === null) {
                continue;
            }
            if (!isset($variants['original'])) {
                $variants['original'] = [];
            }
            if (!in_array($detected, $variants['original'], true)) {
                $variants['original'][] = $detected;
            }
        }
    }
    
    // Build pattern for enabled formats only
    $formatExtensions = [];
    foreach ($enabledFormats as $format) {
        if ($format === 'jpg') {
            $formatExtensions[] = 'jpg';
            $formatExtensions[] = 'jpeg';
        } else {
            $formatExtensions[] = $format;
        }
    }
    
    if (empty($formatExtensions)) {
        return $variants;
    }
    
    // Check variant files in date/hour subdir (matches getWebcamFramesDir structure)
    $framesDir = getWebcamFramesDir($airportId, $camIndex, $timestamp);
    $pattern = $framesDir . '/' . $timestamp . '_*.{' . implode(',', $formatExtensions) . '}';
    $files = glob($pattern, GLOB_BRACE);
    
    foreach ($files as $file) {
        if (is_link($file)) {
            continue;
        }
        
        $basename = basename($file);
        // Match: {timestamp}_{height}.{format}
        if (preg_match('/^' . $timestamp . '_(\d+)\.(jpg|jpeg|webp)$/', $basename, $matches)) {
            $height = (int)$matches[1];
            $format = $matches[2] === 'jpeg' ? 'jpg' : $matches[2];
            
            // Only include if format is enabled
            if (!in_array($format, $enabledFormats)) {
                continue;
            }
            if (detectServableWebcamImageFormat($file) !== $format) {
                continue;
            }
            
            if (!isset($variants[$height])) {
                $variants[$height] = [];
            }
            $variants[$height][] = $format;
        }
    }
    
    return $variants;
}

/**
 * Collect unique Unix timestamps from timestamped frame files in the camera cache directory.
 *
 * Skips symlinks. Matches `{timestamp}_original.{ext}` and `{timestamp}_{height}.{ext}`.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return int[] Unique timestamps, newest first (descending)
 */
function collectWebcamFrameTimestampsFromFiles(string $airportId, int $camIndex): array {
    $files = getWebcamImageFiles($airportId, $camIndex, '*_*.' . webcamSupportedOriginalGlobBrace());
    if (empty($files)) {
        return [];
    }

    $seen = [];
    $extPattern = webcamSupportedOriginalExtensionPattern();
    foreach ($files as $file) {
        if (is_link($file)) {
            continue;
        }

        $basename = basename($file);
        if (preg_match('/^(\d+)_(original|\d+)\.(' . $extPattern . ')$/', $basename, $matches)) {
            $seen[(int)$matches[1]] = true;
        }
    }

    if (empty($seen)) {
        return [];
    }

    $unique = array_keys($seen);
    rsort($unique, SORT_NUMERIC);

    return $unique;
}

/**
 * Get latest image timestamp for a camera
 *
 * Scans the camera directory for timestamped files and returns the most recent timestamp.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return int Unix timestamp, or 0 if no images found
 */
function getLatestImageTimestamp(string $airportId, int $camIndex): int {
    $unique = collectWebcamFrameTimestampsFromFiles($airportId, $camIndex);
    if (empty($unique)) {
        return 0;
    }

    return $unique[0];
}

/**
 * Get last completed image timestamp for a camera
 *
 * When two or more unique timestamps exist, normally returns the second-newest so that the latest
 * directory may still be mid-variant-generation. If the gap between newest and second-newest exceeds
 * WEBCAM_LAST_COMPLETED_PAIR_MAX_GAP_SECONDS, those captures are independent (e.g. sparse camera);
 * the newest timestamp is used so health and API do not report stale age while current.jpg is fresh.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return int Unix timestamp, or 0 if no completed images found
 */
function getLastCompletedImageTimestamp(string $airportId, int $camIndex): int {
    $uniqueTimestamps = collectWebcamFrameTimestampsFromFiles($airportId, $camIndex);
    if (empty($uniqueTimestamps)) {
        return 0;
    }

    if (count($uniqueTimestamps) === 1) {
        return $uniqueTimestamps[0];
    }

    $newest = $uniqueTimestamps[0];
    $second = $uniqueTimestamps[1];
    $pairGap = $newest - $second;

    if ($pairGap <= WEBCAM_LAST_COMPLETED_PAIR_MAX_GAP_SECONDS) {
        return $second;
    }

    return $newest;
}

/** APCu TTL for cached last-completed webcam timestamps (limits glob scans on outage polling). */
if (!defined('WEBCAM_FRESHNESS_APCU_TTL_SECONDS')) {
    define('WEBCAM_FRESHNESS_APCU_TTL_SECONDS', 45);
}

/**
 * Last-completed frame time for staleness (same source as API after promotion; see getLastCompletedImageTimestamp).
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return int Unix timestamp, or 0 if no completed frame files
 */
function webcam_get_last_completed_timestamp_for_freshness(string $airportId, int $camIndex): int {
    $cacheKey = 'webcam_fresh_ts_v2_' . strtolower($airportId) . '_' . $camIndex;

    if (function_exists('apcu_fetch')) {
        $cached = @apcu_fetch($cacheKey, $success);
        if ($success && is_int($cached)) {
            return max(0, $cached);
        }
    }

    $ts = getLastCompletedImageTimestamp($airportId, $camIndex);

    if (function_exists('apcu_store')) {
        @apcu_store($cacheKey, $ts, WEBCAM_FRESHNESS_APCU_TTL_SECONDS);
    }

    return $ts;
}


