<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/config.php';

/**
 * Test that webcam refresh JavaScript is properly initialized
 *
 * The dashboard JavaScript was moved out of inline <script> tags into
 * versioned external files (public/js/airport-dashboard.js and
 * public/js/timer-lifecycle.js). The page now seeds per-camera capture
 * timestamps and refresh intervals as WEBCAM_INITIAL_TIMESTAMPS /
 * WEBCAM_REFRESH_SECONDS, and airport-dashboard.js turns those seeds into
 * CAM_TS and the swap/stale-overlay/timer machinery. These tests verify the
 * PHP-side seeding and that the referenced external JS ships the functions
 * the page depends on.
 */
class WebcamRefreshInitializationTest extends TestCase
{
    private $baseUrl;
    private $airport = 'kspb';
    private $scriptCache = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Match isolated stack (TEST_API_URL=:9080) then TEST_BASE_URL then dev default.
        $this->baseUrl = getenv('TEST_API_URL')
            ?: getenv('TEST_BASE_URL')
            ?: 'http://localhost:8080';
    }

    /**
     * Find the <script src="..."> for a named JS asset in the page HTML, fetch
     * it over HTTP, and return its contents. Cached per asset name.
     *
     * A missing <script src> reference is a regression in what the page ships,
     * so it fails here instead of returning null. A referenced asset that
     * comes back non-200 or empty is a regression too (renamed, deleted, or
     * stopped being served while the tag stayed), so it fails with the status
     * code. Only a fully unreachable server (HTTP 0) returns null, which
     * callers treat as a transient skip; when the server is down, every other
     * HTTP test skips anyway.
     */
    private function getExternalScriptContent(string $html, string $fileName): ?string
    {
        if (array_key_exists($fileName, $this->scriptCache)) {
            return $this->scriptCache[$fileName];
        }

        $pattern = '/<script[^>]+src=["\'][^"\']*' . preg_quote($fileName, '/') . '[^"\']*["\']/i';
        if (!preg_match($pattern, $html, $tagMatch)) {
            $this->fail("Airport page no longer references {$fileName} via a <script src> tag");
        }
        if (!preg_match('/src=["\']([^"\']+)["\']/', $tagMatch[0], $srcMatch)) {
            $this->fail("Could not extract a src attribute from the {$fileName} <script> tag");
        }

        // src is root-relative (e.g. /public/js/airport-dashboard.js?v=...);
        // makeRequest prepends the base URL.
        $response = $this->makeRequest($srcMatch[1]);
        if ($response['http_code'] == 0) {
            // Unreachable server is transient; callers skip on null.
            $this->scriptCache[$fileName] = null;
            return null;
        }
        if ($response['http_code'] != 200 || $response['body'] === '') {
            $this->fail(sprintf(
                'Referenced asset %s came back HTTP %d%s',
                $srcMatch[1],
                $response['http_code'],
                $response['http_code'] == 200 ? ' with an empty body' : ''
            ));
        }

        $this->scriptCache[$fileName] = $response['body'];
        return $response['body'];
    }

    /**
     * Test that the airport page seeds webcam timestamps for the dashboard JS.
     *
     * The page emits WEBCAM_INITIAL_TIMESTAMPS (and WEBCAM_REFRESH_SECONDS);
     * airport-dashboard.js initializes CAM_TS from that seed. This verifies
     * both halves of the wiring: the page emits the seed and the referenced
     * dashboard JS declares CAM_TS and reads the seed.
     */
    public function testAirportPage_WebcamTimestampSeedsForDashboardJs()
    {
        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        // Page-side seed: const WEBCAM_INITIAL_TIMESTAMPS = [..]; at least one
        // timestamp, so an empty seed array fails instead of passing vacuously.
        $hasSeed = preg_match('/const\s+WEBCAM_INITIAL_TIMESTAMPS\s*=\s*\[\s*\d[\d,\s]*\]/', $html);
        $this->assertTrue((bool)$hasSeed, 'Page should emit a WEBCAM_INITIAL_TIMESTAMPS seed array with timestamps');

        $dashboardJs = $this->getExternalScriptContent($html, 'airport-dashboard.js');
        if ($dashboardJs === null) {
            $this->markTestSkipped('airport-dashboard.js referenced by the page is not reachable');
            return;
        }

        // Dashboard JS declares CAM_TS and initializes it from the page seed.
        $this->assertMatchesRegularExpression(
            '/(?:const|let|var)\s+CAM_TS\s*=\s*\{\s*\}/',
            $dashboardJs,
            'airport-dashboard.js should declare CAM_TS'
        );
        $this->assertStringContainsString(
            'WEBCAM_INITIAL_TIMESTAMPS',
            $dashboardJs,
            'airport-dashboard.js should initialize CAM_TS from WEBCAM_INITIAL_TIMESTAMPS'
        );
    }

    /**
     * Test that webcam images have data-initial-timestamp attribute
     */
    public function testAirportPage_WebcamImagesHaveDataInitialTimestamp()
    {
        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        // Find all webcam images
        preg_match_all('/<img[^>]*id=["\']webcam-\d+["\'][^>]*>/i', $html, $matches);

        if (empty($matches[0])) {
            $this->markTestSkipped('No webcam images found on page');
            return;
        }

        // Check each webcam image has data-initial-timestamp or data-timestamp
        // Accept either attribute name for flexibility
        foreach ($matches[0] as $imgTag) {
            $hasAttribute = preg_match('/data-initial-timestamp=["\']\d+["\']/', $imgTag) ||
                           preg_match('/data-timestamp=["\']\d+["\']/', $imgTag);
            $this->assertTrue(
                $hasAttribute,
                "Webcam image should have data-initial-timestamp or data-timestamp attribute: " . substr($imgTag, 0, 100)
            );

            // Extract and validate timestamp value
            if (preg_match('/data-initial-timestamp=["\'](\d+)["\']/', $imgTag, $tsMatch)) {
                $timestamp = (int)$tsMatch[1];
                // Timestamp=0 is valid for push webcams without data yet
                // Only validate if there's actual webcam data
                if ($timestamp > 0) {
                    $this->assertGreaterThan(1000000000, $timestamp, 'Timestamp should be a valid Unix timestamp');
                }
            }
        }

        // Count how many webcams have valid timestamps
        $validTimestamps = 0;
        foreach ($matches[0] as $imgTag) {
            if (preg_match('/data-initial-timestamp=["\'](\d+)["\']/', $imgTag, $tsMatch)) {
                if ((int)$tsMatch[1] > 0) {
                    $validTimestamps++;
                }
            }
        }

        // Skip if no webcam has data (valid for push webcam test environments)
        if ($validTimestamps === 0) {
            $this->markTestSkipped(
                'No webcam data available (timestamp=0 for all cameras). ' .
                'This is expected for push webcam airports in test environments without seeded data.'
            );
        }
    }

    /**
     * Test that safeSwapCameraImage is defined in the dashboard JS
     */
    public function testAirportPage_DefinesSafeSwapCameraImage()
    {
        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        $dashboardJs = $this->getExternalScriptContent($html, 'airport-dashboard.js');
        if ($dashboardJs === null) {
            $this->markTestSkipped('airport-dashboard.js referenced by the page is not reachable');
            return;
        }

        // Check that safeSwapCameraImage function is defined in the dashboard JS
        // Accept function declaration or arrow function
        $hasFunction = preg_match('/function\s+safeSwapCameraImage\s*\(/', $dashboardJs) ||
                       preg_match('/const\s+safeSwapCameraImage\s*=\s*function/', $dashboardJs) ||
                       preg_match('/const\s+safeSwapCameraImage\s*=\s*\(/', $dashboardJs) ||
                       preg_match('/safeSwapCameraImage\s*[:=]\s*function/', $dashboardJs);
        $this->assertTrue((bool)$hasFunction, 'airport-dashboard.js should define safeSwapCameraImage');
    }

    /**
     * Test that airport page includes webcam stale overlay wiring when webcams
     * are configured. The overlay is created by the dashboard JS when an image
     * goes stale; this verifies the page has the webcam-container structure and
     * the referenced dashboard JS defines the overlay functions.
     */
    public function testAirportPage_WhenWebcamsConfigured_IncludesStaleOverlayStructure(): void
    {
        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        if (!preg_match('/class=["\'][^"\']*webcam-container[^"\']*["\']/', $html)) {
            $this->markTestSkipped('No webcam-container found - airport may not have webcams');
            return;
        }

        $dashboardJs = $this->getExternalScriptContent($html, 'airport-dashboard.js');
        if ($dashboardJs === null) {
            $this->markTestSkipped('airport-dashboard.js referenced by the page is not reachable');
            return;
        }

        $this->assertStringContainsString('showStaleWebcamOverlay', $dashboardJs,
            'airport-dashboard.js should define showStaleWebcamOverlay for stale overlay display');
        $this->assertStringContainsString('tryFetchStaleFromHistory', $dashboardJs,
            'airport-dashboard.js should define tryFetchStaleFromHistory for history fallback');
        $this->assertStringContainsString('webcam-stale-overlay', $dashboardJs,
            'airport-dashboard.js should reference webcam-stale-overlay class');
    }

    /**
     * Test that the timer worker machinery for webcam refresh is shipped.
     *
     * The timer worker system uses registerTimer() instead of setInterval() for
     * reliable refresh that isn't throttled in background tabs. The worker,
     * registerTimer, and safeSwapCameraImage live in airport-dashboard.js;
     * timer-lifecycle.js schedules the periodic version checks.
     */
    public function testAirportPage_SetsWebcamRefreshTimer()
    {
        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        $hasWebcams = preg_match('/id=["\']webcam-\d+["\']/', $html);
        if (!$hasWebcams) {
            $this->markTestSkipped('No webcams found - timer registration may not be needed');
            return;
        }

        $dashboardJs = $this->getExternalScriptContent($html, 'airport-dashboard.js');
        $timerJs = $this->getExternalScriptContent($html, 'timer-lifecycle.js');
        if ($dashboardJs === null || $timerJs === null) {
            $this->markTestSkipped('airport-dashboard.js / timer-lifecycle.js referenced by the page are not reachable');
            return;
        }

        // Timer worker, registerTimer, and safeSwapCameraImage live in the dashboard JS
        $this->assertStringContainsString('aviationwxTimerWorker', $dashboardJs,
            'airport-dashboard.js should create aviationwxTimerWorker');
        $this->assertStringContainsString('registerTimer', $dashboardJs,
            'airport-dashboard.js should define registerTimer');
        $this->assertStringContainsString('safeSwapCameraImage', $dashboardJs,
            'airport-dashboard.js should reference safeSwapCameraImage');

        // timer-lifecycle.js coordinates with the worker
        $this->assertStringContainsString('aviationwxTimerWorker', $timerJs,
            'timer-lifecycle.js should coordinate with aviationwxTimerWorker');
    }

    /**
     * Test that timer-lifecycle.js is included
     */
    public function testAirportPage_IncludesTimerLifecycleScript()
    {
        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        // Check that timer-lifecycle.js is included with defer
        // Hash can be hex (7 chars) - check for script tag with v= parameter and defer attribute
        $hasScript = preg_match('/timer-lifecycle\.js\?v=[a-f0-9]{7}.*defer/i', $html) ||
                     preg_match('/timer-lifecycle\.js[^"\']*defer/i', $html);
        $this->assertTrue((bool)$hasScript, 'timer-lifecycle.js should be included with cache-bust and defer');
    }

    /**
     * Test that the webcam timestamp seed uses correct cache file timestamps
     */
    public function testAirportPage_CamTsUsesCorrectTimestamps()
    {
        require_once __DIR__ . '/../../lib/webcam-format-generation.php';

        // Check both possible cache files (page uses first one found)
        $cacheFiles = [];
        foreach (['jpg', 'webp'] as $format) {
            $filePath = getCacheFile($this->airport, 0, $format, 'original');
            if (file_exists($filePath)) {
                $cacheFiles[] = $filePath;
            }
        }

        if (empty($cacheFiles)) {
            $this->markTestSkipped('Cache file not found for timestamp validation');
            return;
        }

        // Clear stat cache before reading mtime
        clearstatcache(true);

        // Get mtime of the first file (matching page logic)
        $expectedMtime = filemtime($cacheFiles[0]);

        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        // Extract the first WEBCAM_INITIAL_TIMESTAMPS value from HTML
        if (preg_match('/WEBCAM_INITIAL_TIMESTAMPS\s*=\s*\[\s*(\d+)/', $html, $matches)) {
            $actualMtime = (int)$matches[1];

            // 0 means no webcam data (valid for push webcams in test environments)
            if ($actualMtime === 0) {
                $this->markTestSkipped(
                    'Server returned WEBCAM_INITIAL_TIMESTAMPS[0]=0 (no webcam data). ' .
                    'This is expected for push webcam airports in Docker/test environments without seeded data.'
                );
                return;
            }

            // Allow larger difference (within 600 seconds / 10 minutes) due to timing and potential cache refresh
            // The cache file may have been refreshed between when we checked mtime and when the page was generated
            // Also, the page may be using a different cache file (webp vs jpg) if both exist
            $diff = abs($actualMtime - $expectedMtime);

            // If diff is large, check if actualMtime matches any of the cache files (file may have been refreshed)
            if ($diff > 600) {
                clearstatcache(true);
                $anyMatch = false;
                foreach ($cacheFiles as $file) {
                    $fileMtime = filemtime($file);
                    if (abs($actualMtime - $fileMtime) < 60) {
                        $anyMatch = true;
                        break;
                    }
                }
                if ($anyMatch) {
                    // File was refreshed, which is acceptable
                    $this->assertTrue(true, 'WEBCAM_INITIAL_TIMESTAMPS[0] matches refreshed cache file mtime');
                    return;
                }
            }

            $this->assertLessThan(
                600,
                $diff,
                "WEBCAM_INITIAL_TIMESTAMPS[0] should match cache file mtime (expected: {$expectedMtime}, got: {$actualMtime}, diff: {$diff})"
            );
        } else {
            $this->fail('Could not find WEBCAM_INITIAL_TIMESTAMPS seed in HTML');
        }
    }

    /**
     * Test that data-initial-timestamp matches the webcam timestamp seed
     */
    public function testAirportPage_DataAttributeMatchesCamTs()
    {
        $response = $this->makeRequest("?airport={$this->airport}");

        if ($response['http_code'] == 0 || $response['http_code'] != 200) {
            $this->markTestSkipped("Airport page not available (HTTP {$response['http_code']})");
            return;
        }

        $html = $response['body'];

        // Extract the first WEBCAM_INITIAL_TIMESTAMPS value (server-side seed)
        $camTsValue = null;
        if (preg_match('/WEBCAM_INITIAL_TIMESTAMPS\s*=\s*\[\s*(\d+)/', $html, $matches)) {
            $camTsValue = (int)$matches[1];
        }

        // Extract data-initial-timestamp from webcam-0 image
        $dataTimestamp = null;
        if (preg_match('/id=["\']webcam-0["\'][^>]*data-initial-timestamp=["\'](\d+)["\']/', $html, $matches)) {
            $dataTimestamp = (int)$matches[1];
        }

        if ($camTsValue === null || $dataTimestamp === null) {
            $this->markTestSkipped('Could not extract WEBCAM_INITIAL_TIMESTAMPS or data-initial-timestamp values');
            return;
        }

        // They should match (or be very close due to timing)
        $diff = abs($camTsValue - $dataTimestamp);
        $this->assertLessThan(
            5,
            $diff,
            "data-initial-timestamp should match WEBCAM_INITIAL_TIMESTAMPS[0] (seed: {$camTsValue}, data: {$dataTimestamp}, diff: {$diff})"
        );
    }

    private function makeRequest(string $path): array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, getenv('CI') ? 15 : 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, getenv('CI') ? 10 : 5);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        return ['http_code' => $httpCode, 'body' => $body, 'error' => $err];
    }
}
