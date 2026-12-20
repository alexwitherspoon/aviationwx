<?php
/**
 * Webcam Variant Manifest
 * 
 * Tracks what variants were actually generated for each image.
 * This allows the status page to accurately report variant coverage based on
 * what was actually generated (dynamic based on source image dimensions),
 * rather than assuming global config defaults.
 * 
 * Uses APCu cache with fallback to JSON files for persistence.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/cache-paths.php';
require_once __DIR__ . '/webcam-metadata.php';

/**
 * Store variant manifest for an image
 * 
 * Called by the processing pipeline after generating variants.
 * Stores the manifest in APCu with a long TTL and also writes to disk
 * through a temp file and rename, so readers never observe a partial file.
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param int $timestamp Image timestamp
 * @param array $variantResult Result from generateVariantsFromOriginal()
 * @return bool True on success, false on failure
 */
function storeVariantManifest(string $airportId, int $camIndex, int $timestamp, array $variantResult): bool {
    // Build manifest structure
    $manifest = [
        'timestamp' => $timestamp,
        'generated_at' => time(),
        'source_dimensions' => [
            'width' => $variantResult['metadata']['width'] ?? null,
            'height' => $variantResult['metadata']['height'] ?? null,
        ],
        'original' => [
            'format' => $variantResult['metadata']['format'] ?? 'jpg',
            'exists' => !empty($variantResult['original'])
        ],
        'variants' => []
    ];
    
    // Count variants by height × format
    $totalVariants = 1; // Original counts as 1
    foreach ($variantResult['variants'] as $height => $formats) {
        foreach ($formats as $format => $path) {
            if (!isset($manifest['variants'][$height])) {
                $manifest['variants'][$height] = [];
            }
            $manifest['variants'][$height][] = $format;
            $totalVariants++;
        }
    }
    
    $manifest['total_files'] = $totalVariants;
    
    // Store in APCu with 24 hour TTL (updated on each new image)
    $cacheKey = "webcam_variant_manifest:{$airportId}:{$camIndex}:{$timestamp}";
    if (function_exists('apcu_store')) {
        apcu_store($cacheKey, $manifest, 86400);
    }
    
    // Also store "latest" pointer for quick lookup
    $latestKey = "webcam_variant_manifest_latest:{$airportId}:{$camIndex}";
    if (function_exists('apcu_store')) {
        apcu_store($latestKey, [
            'timestamp' => $timestamp,
            'manifest' => $manifest
        ], 86400);
    }
    
    $framesDir = getWebcamFramesDir($airportId, $camIndex, $timestamp);
    if (!is_dir($framesDir)) {
        ensureCacheDir($framesDir);
    }
    
    $manifestFile = $framesDir . '/' . $timestamp . '_manifest.json';
    $jsonData = json_encode($manifest, JSON_PRETTY_PRINT);
    if ($jsonData === false) {
        return false;
    }
    
    // Write through a temp file and rename: a reader on a request path must
    // never observe a truncated manifest mid-write. The .tmp suffix keeps an
    // interrupted write from being mistaken for a manifest; the retention
    // sweeps reclaim any crash leftovers.
    $tmpFile = $manifestFile . '.' . uniqid() . '.tmp';
    if (@file_put_contents($tmpFile, $jsonData) === false) {
        @unlink($tmpFile);
        return false;
    }
    if (!@rename($tmpFile, $manifestFile)) {
        @unlink($tmpFile);
        return false;
    }
    
    return true;
}

/**
 * Delete orphaned manifest temp files from one camera hour directory
 * 
 * storeVariantManifest() writes through {ts}_manifest.json.{uniqid}.tmp
 * and renames into place. A crash between the two leaves the temp file
 * behind, and nothing else reclaims it: every retention sweep either
 * targets exact manifest paths or image extensions only. Any temp file
 * older than the threshold is orphaned by definition, since writes
 * complete in milliseconds.
 * 
 * @param string $hourDir Camera hour directory (cache/webcams/{id}/{cam}/{date}/{hour})
 * @param int $maxAgeSeconds Only delete files strictly older than this
 * @param bool $dryRun Count stale temps without deleting them
 * @return int Number of files deleted, or that would be deleted under $dryRun
 */
function cleanupOrphanedManifestTempFiles(string $hourDir, int $maxAgeSeconds = 3600, bool $dryRun = false): int {
    $tmpFiles = @glob($hourDir . '/*_manifest.json.*.tmp');
    if ($tmpFiles === false) {
        return 0;
    }

    $now = time();
    $deleted = 0;
    foreach ($tmpFiles as $tmpFile) {
        $mtime = @filemtime($tmpFile);
        if ($mtime === false || ($now - $mtime) <= $maxAgeSeconds) {
            continue;
        }
        if ($dryRun) {
            $deleted++;
            continue;
        }
        if (@unlink($tmpFile)) {
            $deleted++;
        }
    }

    return $deleted;
}

/**
 * Get variant manifest for an image
 * 
 * First checks APCu cache, then falls back to disk JSON file.
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param int $timestamp Image timestamp
 * @return array|null Manifest array or null if not found
 */
function getVariantManifest(string $airportId, int $camIndex, int $timestamp): ?array {
    // Try APCu first
    $cacheKey = "webcam_variant_manifest:{$airportId}:{$camIndex}:{$timestamp}";
    if (function_exists('apcu_fetch')) {
        $manifest = apcu_fetch($cacheKey, $success);
        if ($success) {
            return $manifest;
        }
    }
    
    $manifestFile = getWebcamFramesDir($airportId, $camIndex, $timestamp) . '/' . $timestamp . '_manifest.json';
    if (!file_exists($manifestFile)) {
        return null;
    }
    
    $jsonData = @file_get_contents($manifestFile);
    if ($jsonData === false) {
        return null;
    }
    
    $manifest = json_decode($jsonData, true);
    if ($manifest === null) {
        return null;
    }
    
    // Store in APCu for next time
    if (function_exists('apcu_store')) {
        apcu_store($cacheKey, $manifest, 86400);
    }
    
    return $manifest;
}

/** APCu TTL for cached latest-manifest directory scans (limits glob scans on request paths). */
if (!defined('WEBCAM_MANIFEST_SCAN_APCU_TTL_SECONDS')) {
    define('WEBCAM_MANIFEST_SCAN_APCU_TTL_SECONDS', 45);
}

/**
 * Get latest variant manifest for a camera
 * 
 * Returns the manifest for the most recent image. Three lookups, cheapest
 * first: the APCu "latest" pointer, a short-lived scan cache, then a full
 * directory scan. A scan that comes up empty also stores the frame
 * timestamps on the cache entry, so the social card fallback reuses them
 * instead of scanning again (see getLatestVariantScanTimestamps()).
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return array|null Manifest array or null if not found
 */
function getLatestVariantManifest(string $airportId, int $camIndex): ?array {
    // Try APCu "latest" pointer first
    $latestKey = "webcam_variant_manifest_latest:{$airportId}:{$camIndex}";
    if (function_exists('apcu_fetch')) {
        $latest = apcu_fetch($latestKey, $success);
        if ($success && is_array($latest) && isset($latest['manifest'])) {
            return $latest['manifest'];
        }
    }

    // The latest pointer is written by the CLI pipeline and is not visible
    // to FPM workers (CLI/FPM APCu isolation), so request paths normally
    // land here and pay a full directory scan. Cache the scan result
    // briefly so repeated calls on the same request, or rapid revisits,
    // do not rescan. A manifest up to TTL old is fine: variant sets change
    // at most once per frame.
    $scanKey = "webcam_variant_manifest_scan:{$airportId}:{$camIndex}";
    if (function_exists('apcu_fetch')) {
        $cached = @apcu_fetch($scanKey, $success);
        if ($success && is_array($cached) && array_key_exists('manifest', $cached)) {
            return $cached['manifest'];
        }
    }

    // Fall back to finding latest timestamp from disk. One scan serves
    // both the manifest lookup and, when the manifest comes up empty,
    // the social card fallback: a null entry also carries the frame
    // timestamps so that path does not scan the directory twice.
    $timestamps = collectWebcamFrameTimestampsFromFiles($airportId, $camIndex);
    $manifest = null;
    if (!empty($timestamps)) {
        $manifest = getVariantManifest($airportId, $camIndex, $timestamps[0]);
    }

    if (function_exists('apcu_store')) {
        $scanPayload = ['manifest' => $manifest];
        if ($manifest === null) {
            $scanPayload['timestamps'] = $timestamps;
        }
        @apcu_store($scanKey, $scanPayload, WEBCAM_MANIFEST_SCAN_APCU_TTL_SECONDS);
    }

    return $manifest;
}

/**
 * Frame timestamps captured by the latest-manifest scan cache
 * 
 * The scan path stores the timestamp list alongside a null manifest, so
 * the social card fallback can reuse it instead of running a second
 * directory scan in the same request.
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @return array|null Descending timestamp list, or null when the cache is
 * cold, APCu is unavailable, or the entry carries no timestamps
 */
function getLatestVariantScanTimestamps(string $airportId, int $camIndex): ?array {
    if (!function_exists('apcu_fetch')) {
        return null;
    }
    $scanKey = "webcam_variant_manifest_scan:{$airportId}:{$camIndex}";
    $cached = @apcu_fetch($scanKey, $success);
    if ($success && is_array($cached) && isset($cached['timestamps']) && is_array($cached['timestamps'])) {
        return $cached['timestamps'];
    }
    return null;
}

/**
 * Count variant files present on disk vs expected for a frame (from manifest).
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param int|null $timestamp Frame timestamp, or null to use latest manifest
 * @return array{available: int, total: int}|null Null when no manifest, invalid totals, bad shape, or unusable timestamp
 */
function getVariantAvailabilityCounts(string $airportId, int $camIndex, ?int $timestamp = null): ?array {
    if ($timestamp === null) {
        $manifest = getLatestVariantManifest($airportId, $camIndex);
    } else {
        $manifest = getVariantManifest($airportId, $camIndex, $timestamp);
    }

    if ($manifest === null) {
        return null;
    }

    $expected = (int) ($manifest['total_files'] ?? 0);
    if ($expected <= 0) {
        return null;
    }

    $actualTimestamp = $timestamp ?? (int) ($manifest['timestamp'] ?? 0);
    if ($actualTimestamp <= 0) {
        return null;
    }

    if (array_key_exists('variants', $manifest) && !is_array($manifest['variants'])) {
        return null;
    }

    $available = 0;

    $originalBlock = $manifest['original'] ?? null;
    if (is_array($originalBlock) && ($originalBlock['exists'] ?? false)) {
        $originalFormat = $originalBlock['format'] ?? 'jpg';
        $originalPath = getWebcamOriginalTimestampedPath($airportId, $camIndex, $actualTimestamp, $originalFormat);
        if (file_exists($originalPath)) {
            $available++;
        }
    }

    $variants = $manifest['variants'] ?? [];
    foreach ($variants as $height => $formats) {
        if (!is_array($formats)) {
            continue;
        }
        foreach ($formats as $format) {
            $variantPath = getWebcamVariantPath($airportId, $camIndex, $actualTimestamp, (int) $height, $format);
            if (file_exists($variantPath)) {
                $available++;
            }
        }
    }

    return ['available' => $available, 'total' => $expected];
}

/**
 * Calculate variant coverage percentage
 *
 * Returns the actual variant coverage based on what was generated,
 * not based on global config assumptions.
 *
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param int|null $timestamp Specific timestamp, or null for latest
 * @return float Coverage percentage (0.0 to 1.0), or 0.0 if no manifest found
 */
function getVariantCoverage(string $airportId, int $camIndex, ?int $timestamp = null): float {
    $counts = getVariantAvailabilityCounts($airportId, $camIndex, $timestamp);
    if ($counts === null || $counts['total'] <= 0) {
        return 0.0;
    }

    return $counts['available'] / $counts['total'];
}
