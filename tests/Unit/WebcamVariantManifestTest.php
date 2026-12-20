<?php
/**
 * Unit tests for webcam variant manifest helpers (availability counts).
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../lib/webcam-variant-manifest.php';

class WebcamVariantManifestTest extends TestCase
{
    private string $airportId = 'cvtst_manifest';

    protected function tearDown(): void
    {
        $base = CACHE_WEBCAMS_DIR . '/' . strtolower($this->airportId);
        if (is_dir($base)) {
            $this->deleteTreeRecursive($base);
        }
        parent::tearDown();
    }

    private function deleteTreeRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->deleteTreeRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Resolved timestamp <= 0 must yield null (invalid frame), not 0% coverage from bogus paths.
     */
    public function testGetVariantAvailabilityCounts_ReturnsNullWhenActualTimestampNotPositive(): void
    {
        $camIndex = 0;
        $ts = 0;
        $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
        ensureCacheDir($framesDir);
        $manifestPath = $framesDir . '/' . $ts . '_manifest.json';
        file_put_contents($manifestPath, json_encode([
            'total_files' => 1,
            'timestamp' => 0,
            'original' => ['exists' => false],
        ]));

        $this->assertNull(getVariantAvailabilityCounts($this->airportId, $camIndex, $ts));
    }

    /**
     * Corrupt manifest with non-array variants must not emit foreach warnings; treat as invalid.
     */
    public function testGetVariantAvailabilityCounts_ReturnsNullWhenVariantsNotArray(): void
    {
        $camIndex = 0;
        $ts = 1704067200;
        $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
        ensureCacheDir($framesDir);
        $manifestPath = $framesDir . '/' . $ts . '_manifest.json';
        file_put_contents($manifestPath, json_encode([
            'total_files' => 2,
            'timestamp' => $ts,
            'variants' => 'not-an-array',
            'original' => ['exists' => false],
        ]));

        $this->assertNull(getVariantAvailabilityCounts($this->airportId, $camIndex, $ts));
    }

    /**
     * Missing variants key is valid (treated as no height variants); only original/expected totals apply.
     */
    public function testGetVariantAvailabilityCounts_MissingVariantsKey_ReturnsCounts(): void
    {
        $camIndex = 0;
        $ts = 1704153600;
        $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
        ensureCacheDir($framesDir);
        $manifestPath = $framesDir . '/' . $ts . '_manifest.json';
        file_put_contents($manifestPath, json_encode([
            'total_files' => 1,
            'timestamp' => $ts,
            'original' => ['exists' => false],
        ]));

        $counts = getVariantAvailabilityCounts($this->airportId, $camIndex, $ts);
        $this->assertIsArray($counts);
        $this->assertSame(1, $counts['total']);
        $this->assertSame(0, $counts['available']);
    }

    /**
     * The disk-scan fallback caches its result briefly: the CLI-written
     * latest pointer is invisible to FPM, so request paths rely on this
     * cache to avoid a directory scan per call. A second call must return
     * the cached manifest even when the file on disk changed.
     */
    public function testGetLatestVariantManifest_ScanResultCachedWithinTtl(): void
    {
        if (!function_exists('apcu_store')) {
            $this->markTestSkipped('APCu not available to observe the scan cache');
        }

        $camIndex = 0;
        $ts = 1704240000;
        $scanKey = 'webcam_variant_manifest_scan:' . $this->airportId . ':' . $camIndex;
        $frameKey = 'webcam_variant_manifest:' . $this->airportId . ':' . $camIndex . ':' . $ts;
        @apcu_delete($scanKey);
        @apcu_delete($frameKey);

        $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
        ensureCacheDir($framesDir);
        // A frame file makes the timestamp discoverable by the directory scan
        file_put_contents($framesDir . '/' . $ts . '_original.jpg', 'x');
        $manifestPath = $framesDir . '/' . $ts . '_manifest.json';
        $manifestA = [
            'timestamp' => $ts,
            'source_dimensions' => ['width' => 1920, 'height' => 1080],
            'original' => ['format' => 'jpg', 'exists' => true],
            'variants' => [720 => ['jpg']],
            'total_files' => 2,
        ];
        file_put_contents($manifestPath, json_encode($manifestA));

        try {
            $first = getLatestVariantManifest($this->airportId, $camIndex);
            $this->assertIsArray($first);
            $this->assertArrayHasKey(720, $first['variants']);

            // Overwrite on disk; the cached scan result must still win
            $manifestB = $manifestA;
            $manifestB['variants'] = [360 => ['jpg']];
            file_put_contents($manifestPath, json_encode($manifestB));

            $second = getLatestVariantManifest($this->airportId, $camIndex);
            $this->assertIsArray($second);
            $this->assertArrayHasKey(720, $second['variants']);
            $this->assertArrayNotHasKey(360, $second['variants']);
        } finally {
            @apcu_delete($scanKey);
            @apcu_delete($frameKey);
        }
    }

    /**
     * A successful store leaves the complete manifest on disk and no temp
     * leftovers. The atomicity itself (a reader never observing a partial
     * file) comes from rename and cannot be observed from a unit test;
     * this is the leftovers-and-integrity guard around the temp+rename
     * write.
     */
    public function testStoreVariantManifest_TempFileRenameLeavesNoLeftovers(): void
    {
        if (!function_exists('apcu_store')) {
            $this->markTestSkipped('APCu not available to inject manifest state');
        }

        $camIndex = 0;
        $ts = 1704326400;
        $frameKey = 'webcam_variant_manifest:' . $this->airportId . ':' . $camIndex . ':' . $ts;
        $latestKey = 'webcam_variant_manifest_latest:' . $this->airportId . ':' . $camIndex;
        @apcu_delete($frameKey);
        @apcu_delete($latestKey);

        $variantResult = [
            'metadata' => ['width' => 1920, 'height' => 1080, 'format' => 'jpg'],
            'original' => '/cache/originals/' . $ts . '_original.jpg',
            'variants' => [
                720 => ['jpg' => '/cache/variants/' . $ts . '_720.jpg'],
            ],
        ];

        try {
            $this->assertTrue(storeVariantManifest($this->airportId, $camIndex, $ts, $variantResult));

            $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
            $manifestPath = $framesDir . '/' . $ts . '_manifest.json';
            $this->assertFileExists($manifestPath);

            $decoded = json_decode((string)file_get_contents($manifestPath), true);
            $this->assertIsArray($decoded);
            $this->assertSame($ts, $decoded['timestamp']);
            $this->assertArrayHasKey(720, $decoded['variants']);
            $this->assertContains('jpg', $decoded['variants'][720]);

            $leftovers = glob($framesDir . '/' . $ts . '_manifest.json.*.tmp');
            $this->assertEmpty($leftovers);
        } finally {
            @apcu_delete($frameKey);
            @apcu_delete($latestKey);
        }
    }

    /**
     * Crash orphans: storeVariantManifest's temp+rename write can leave
     * {ts}_manifest.json.*.tmp behind when the process dies between the
     * two steps. The sweep deletes temps older than the threshold and
     * leaves newer temps, real manifests, and non-manifest files alone.
     */
    public function testCleanupOrphanedManifestTempFiles_RemovesOnlyStaleTempFiles(): void
    {
        $camIndex = 0;
        $ts = 1704326400;
        $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
        ensureCacheDir($framesDir);

        $stale = $framesDir . '/' . $ts . '_manifest.json.6581234512abc.tmp';
        $fresh = $framesDir . '/' . $ts . '_manifest.json.6581234599def.tmp';
        $manifest = $framesDir . '/' . $ts . '_manifest.json';
        file_put_contents($stale, '{}');
        file_put_contents($fresh, '{}');
        file_put_contents($manifest, '{}');
        touch($stale, time() - 7200);

        $deleted = cleanupOrphanedManifestTempFiles($framesDir);

        $this->assertSame(1, $deleted);
        $this->assertFileDoesNotExist($stale);
        $this->assertFileExists($fresh);
        $this->assertFileExists($manifest);
    }

    /**
     * The sweep runs under cleanup-cache.php --dry-run, where it must
     * count stale temps without unlinking anything: the script's dry-run
     * contract is "show what would be deleted".
     */
    public function testCleanupOrphanedManifestTempFiles_DryRun_CountsWithoutDeleting(): void
    {
        $camIndex = 0;
        $ts = 1704326400;
        $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
        ensureCacheDir($framesDir);

        $stale = $framesDir . '/' . $ts . '_manifest.json.6581234512abc.tmp';
        $fresh = $framesDir . '/' . $ts . '_manifest.json.6581234599def.tmp';
        file_put_contents($stale, '{}');
        file_put_contents($fresh, '{}');
        touch($stale, time() - 7200);

        $wouldDelete = cleanupOrphanedManifestTempFiles($framesDir, 3600, true);

        $this->assertSame(1, $wouldDelete);
        $this->assertFileExists($stale);
        $this->assertFileExists($fresh);
    }

    /**
     * A missing or empty hour directory is a no-op, not an error.
     */
    public function testCleanupOrphanedManifestTempFiles_MissingDir_ReturnsZero(): void
    {
        $this->assertSame(
            0,
            cleanupOrphanedManifestTempFiles(CACHE_WEBCAMS_DIR . '/cvtst-nope/2026-01-01/00')
        );
    }

    /**
     * A scan that comes up empty stores the frame timestamps on the cache
     * entry, so the social card fallback reuses them instead of running a
     * second directory scan in the same request.
     */
    public function testGetLatestVariantScanTimestamps_NullManifestEntry_CarriesTimestamps(): void
    {
        if (!function_exists('apcu_store')) {
            $this->markTestSkipped('APCu not available to observe the scan cache');
        }

        $camIndex = 0;
        $ts = 1704240000;
        $scanKey = 'webcam_variant_manifest_scan:' . $this->airportId . ':' . $camIndex;
        @apcu_delete($scanKey);

        try {
            $this->assertNull(getLatestVariantScanTimestamps($this->airportId, $camIndex));

            $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
            ensureCacheDir($framesDir);
            // A frame file makes the timestamp discoverable by the scan
            file_put_contents($framesDir . '/' . $ts . '_original.jpg', 'x');

            $this->assertNull(getLatestVariantManifest($this->airportId, $camIndex));
            $this->assertSame([$ts], getLatestVariantScanTimestamps($this->airportId, $camIndex));
        } finally {
            @apcu_delete($scanKey);
        }
    }

    /**
     * A scan that finds a manifest stores no timestamps: the fallback only
     * runs on the null path, and carrying the list would inflate every
     * manifest-path scan entry.
     */
    public function testGetLatestVariantScanTimestamps_NonNullManifestEntry_NoTimestamps(): void
    {
        if (!function_exists('apcu_store')) {
            $this->markTestSkipped('APCu not available to observe the scan cache');
        }

        $camIndex = 0;
        $ts = 1704240000;
        $scanKey = 'webcam_variant_manifest_scan:' . $this->airportId . ':' . $camIndex;
        $frameKey = 'webcam_variant_manifest:' . $this->airportId . ':' . $camIndex . ':' . $ts;
        @apcu_delete($scanKey);
        @apcu_delete($frameKey);

        try {
            $framesDir = getWebcamFramesDir($this->airportId, $camIndex, $ts);
            ensureCacheDir($framesDir);
            file_put_contents($framesDir . '/' . $ts . '_original.jpg', 'x');
            file_put_contents($framesDir . '/' . $ts . '_manifest.json', json_encode([
                'timestamp' => $ts,
                'source_dimensions' => ['width' => 1920, 'height' => 1080],
                'original' => ['format' => 'jpg', 'exists' => true],
                'variants' => [720 => ['jpg']],
                'total_files' => 2,
            ]));

            $manifest = getLatestVariantManifest($this->airportId, $camIndex);
            $this->assertIsArray($manifest);
            $this->assertNull(getLatestVariantScanTimestamps($this->airportId, $camIndex));
        } finally {
            @apcu_delete($scanKey);
            @apcu_delete($frameKey);
        }
    }
}
