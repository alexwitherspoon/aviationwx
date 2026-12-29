<?php
/**
 * Integration Tests for Embed Endpoints
 * Tests embed configurator and embed renderer endpoints
 */

use PHPUnit\Framework\TestCase;

class EmbedEndpointTest extends TestCase
{
    private string $baseUrl;
    
    protected function setUp(): void
    {
        parent::setUp();
        $this->baseUrl = getenv('TEST_API_URL')
            ?: getenv('TEST_BASE_URL')
            ?: 'http://localhost:8080';
        
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('cURL not available');
        }
    }
    
    /**
     * Test embed configurator page is accessible
     */
    public function testEmbedConfigurator_IsAccessible(): void
    {
        $response = $this->makeRequest('?embed');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available at {$this->baseUrl}");
            return;
        }
        
        $this->assertEquals(
            200,
            $response['http_code'],
            "Embed configurator should return 200 (got: {$response['http_code']})"
        );
        
        // Should be HTML
        $this->assertStringContainsString(
            '<html',
            strtolower($response['body']),
            "Embed configurator should return HTML"
        );
        
        // Should contain configurator elements
        $this->assertStringContainsString(
            'Embed Generator',
            $response['body'],
            "Page should contain 'Embed Generator' title"
        );
    }
    
    /**
     * Test embed configurator contains required UI elements
     */
    public function testEmbedConfigurator_HasRequiredElements(): void
    {
        $response = $this->makeRequest('?embed');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        // Check for widget style options (actual labels from embed-configurator.php)
        $this->assertStringContainsString(
            'Weather Card',
            $response['body'],
            "Should have Weather Card style option"
        );
        
        $this->assertStringContainsString(
            'Webcam Only Single',
            $response['body'],
            "Should have Webcam Only Single style option"
        );
        
        $this->assertStringContainsString(
            'Webcam Only Dual',
            $response['body'],
            "Should have Webcam Only Dual style option"
        );
        
        $this->assertStringContainsString(
            'Webcam Only Quad',
            $response['body'],
            "Should have Webcam Only Quad style option"
        );
        
        $this->assertStringContainsString(
            'Full Single',
            $response['body'],
            "Should have Full Single style option"
        );
        
        // Check for theme options
        $this->assertStringContainsString(
            'Theme',
            $response['body'],
            "Should have Theme section"
        );
        
        // Check for embed code section
        $this->assertStringContainsString(
            'iframe',
            $response['body'],
            "Should have iframe embed option"
        );
    }
    
    /**
     * Test embed renderer with card style
     */
    public function testEmbedRenderer_CardStyle(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=card&theme=light&render=1');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        // Allow 200 (success) or 404 (airport not found in test env)
        $this->assertContains(
            $response['http_code'],
            [200, 404],
            "Embed renderer should return 200 or 404 (got: {$response['http_code']})"
        );
        
        if ($response['http_code'] == 200) {
            // Should contain card styling
            $this->assertStringContainsString(
                'style-card',
                $response['body'],
                "Should render card style embed"
            );
            
            // Should contain weather data elements
            $this->assertStringContainsString(
                'Wind',
                $response['body'],
                "Should display wind data"
            );
        }
    }
    
    /**
     * Test embed renderer with webcam-only single style
     */
    public function testEmbedRenderer_WebcamOnlySingleStyle(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=webcam-only&theme=light&webcam=0&render=1');

        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }

        $this->assertContains(
            $response['http_code'],
            [200, 404],
            "Embed renderer should return 200 or 404"
        );

        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'style-webcam-only',
                $response['body'],
                "Should render webcam-only style embed"
            );
            $this->assertStringContainsString(
                'embed-footer',
                $response['body'],
                "Should include footer"
            );
            $this->assertStringNotContainsString(
                'webcam-metrics',
                $response['body'],
                "Webcam-only should not include weather metrics"
            );
        }
    }

    /**
     * Test embed renderer with multi webcam-only style
     */
    public function testEmbedRenderer_MultiOnlyStyle(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=multi-only&theme=light&cams=0,1,2,3&render=1');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        $this->assertContains(
            $response['http_code'],
            [200, 404],
            "Embed renderer should return 200 or 404"
        );
        
        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'style-multi-only',
                $response['body'],
                "Should render multi webcam-only style embed"
            );
        }
    }
    
    /**
     * Test embed renderer with full widget style
     */
    public function testEmbedRenderer_FullStyle(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=full&theme=light&webcam=0&render=1');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        $this->assertContains(
            $response['http_code'],
            [200, 404],
            "Embed renderer should return 200 or 404"
        );
        
        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'style-full',
                $response['body'],
                "Should render full widget style embed"
            );
        }
    }
    
    /**
     * Test embed renderer with dark theme
     */
    public function testEmbedRenderer_DarkTheme(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=card&theme=dark&render=1');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        $this->assertContains(
            $response['http_code'],
            [200, 404],
            "Embed renderer should return 200 or 404"
        );
        
        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'theme-dark',
                $response['body'],
                "Should apply dark theme"
            );
        }
    }
    
    /**
     * Test embed renderer with unit parameters
     */
    public function testEmbedRenderer_WithUnitParameters(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=card&theme=light&temp=C&dist=m&wind=kmh&baro=hPa&render=1');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        $this->assertContains(
            $response['http_code'],
            [200, 404],
            "Embed renderer should accept unit parameters"
        );
    }
    
    /**
     * Test embed renderer with invalid airport
     */
    public function testEmbedRenderer_InvalidAirport(): void
    {
        $response = $this->makeRequest('?embed&airport=invalid_airport_xyz&style=card&theme=light&render=1');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        // Should return 404 for invalid airport
        $this->assertEquals(
            404,
            $response['http_code'],
            "Should return 404 for invalid airport"
        );
    }
    
    /**
     * Test embed renderer without required parameters
     */
    public function testEmbedRenderer_MissingParameters(): void
    {
        $response = $this->makeRequest('?embed&airport=');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        // Should return configurator page when airport is missing/empty
        $this->assertEquals(
            200,
            $response['http_code'],
            "Should return configurator when airport missing"
        );
        
        $this->assertStringContainsString(
            'Embed Generator',
            $response['body'],
            "Should show configurator when airport missing"
        );
    }
    
    /**
     * Test embed card style contains dashboard link
     */
    public function testEmbedRenderer_CardStyle_ContainsDashboardLink(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=card&theme=light&render=1');

        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }

        $this->assertEmbedHttpSuccessOrNotFound($response, 'Embed renderer');

        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'embed-dashboard-link',
                $response['body'],
                "Card style should contain embed-dashboard-link class"
            );
        }
    }

    /**
     * Test embed webcam-only style includes data attributes for stale webcam fallback
     */
    public function testEmbedRenderer_WebcamOnlyStyle_IncludesStaleFallbackDataAttributes(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=webcam-only&theme=light&webcam=0&render=1');

        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }

        $this->assertEmbedHttpSuccessOrNotFound($response, 'Embed renderer');

        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'data-dashboard-url',
                $response['body'],
                "Embed should include data-dashboard-url for stale fallback"
            );
            $this->assertStringContainsString(
                'data-airport-id',
                $response['body'],
                "Embed should include data-airport-id for stale fallback"
            );
            $this->assertStringContainsString(
                'data-cam-index',
                $response['body'],
                "Webcam images should include data-cam-index for stale fallback"
            );
        }
    }

    /**
     * Test embed webcam-only style contains per-webcam link to history player
     */
    public function testEmbedRenderer_WebcamOnlyStyle_ContainsHistoryPlayerLink(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=webcam-only&theme=light&webcam=0&render=1');

        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }

        $this->assertEmbedHttpSuccessOrNotFound($response, 'Embed renderer');

        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'embed-webcam-link',
                $response['body'],
                "Webcam-only style should contain embed-webcam-link for history player"
            );
            $this->assertStringContainsString(
                '?cam=0',
                $response['body'],
                "Webcam-only with webcam=0 should link to ?cam=0 (history player)"
            );
            $this->assertStringContainsString(
                'embed-dashboard-link',
                $response['body'],
                "Webcam-only footer should contain embed-dashboard-link"
            );
        }
    }

    /**
     * Test embed API returns per-webcam links for multi-cam styles
     */
    public function testEmbedApi_MultiOnlyStyle_ContainsPerWebcamLinks(): void
    {
        $response = $this->makeRequest('/api/embed-widget.php?airport=kspb&style=multi-only&theme=light&cams=0,1,2,3');

        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }

        $this->assertEmbedHttpSuccessOrNotFound($response, 'Embed API');

        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'embed-webcam-link',
                $response['body'],
                "Multi-only style should contain embed-webcam-link for each webcam"
            );
            $this->assertStringContainsString(
                '?cam=0',
                $response['body'],
                "Should contain history player link for camera 0"
            );
        }
    }

    /**
     * Test embed has proper footer with attribution
     */
    public function testEmbedRenderer_HasProperAttribution(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=card&theme=light&render=1');
        
        if ($response['http_code'] == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }

        $this->assertEmbedHttpSuccessOrNotFound($response, 'Embed renderer');
        
        if ($response['http_code'] == 200) {
            $this->assertStringContainsString(
                'AviationWX',
                $response['body'],
                "Should contain AviationWX attribution"
            );
            
            $this->assertStringContainsString(
                'View Dashboard',
                $response['body'],
                "Should contain link to full dashboard"
            );
        }
    }
    
    /**
     * Test embed API endpoints return CORS headers for cross-origin embedding
     */
    public function testEmbedApiEndpoints_ReturnCorsHeaders(): void
    {
        $endpoints = [
            '/api/embed-widget.php?airport=kspb&style=card',
            '/api/weather.php?airport=kspb',
        ];
        
        foreach ($endpoints as $path) {
            $response = $this->makeRequest($path);
            
            if ($response['http_code'] == 0) {
                $this->markTestSkipped("Endpoint not available");
                return;
            }
            
            $this->assertArrayHasKey(
                'access-control-allow-origin',
                $response['headers'],
                "Embed API endpoint {$path} should include CORS Access-Control-Allow-Origin header"
            );
            $this->assertEquals(
                '*',
                $response['headers']['access-control-allow-origin'],
                "CORS should allow all origins for embed widget"
            );
        }
    }
    
    /**
     * Test OPTIONS preflight returns CORS headers
     */
    public function testEmbedApi_OptionsPreflight_ReturnsCorsHeaders(): void
    {
        $url = rtrim($this->baseUrl, '/') . '/api/embed-widget.php?airport=kspb';
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'OPTIONS');
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        
        $headers = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($ch, $header) use (&$headers) {
            $parts = explode(':', $header, 2);
            if (count($parts) == 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($header);
        });
        
        curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        if ($httpCode == 0) {
            $this->markTestSkipped("Endpoint not available");
            return;
        }
        
        $this->assertEquals(204, $httpCode, "OPTIONS preflight should return 204");
        $this->assertArrayHasKey('access-control-allow-origin', $headers, "OPTIONS should include CORS header");
    }
    
    /**
     * Assert 200 or 404 so a broken stack surfaces as failure, not a risky test.
     *
     * @param array{http_code:int} $response
     */
    private function assertEmbedHttpSuccessOrNotFound(array $response, string $role): void
    {
        $this->assertContains(
            $response['http_code'],
            [200, 404],
            "{$role} should return 200 or 404 (got: {$response['http_code']})"
        );
    }

    /**
     * Helper method to make HTTP request
     */
    /**
     * The inline stale-fallback script must match the v1 history manifest
     * contract: {success, frames} sorted newest-first. The old internal
     * contract (enabled/available, last-element selection) is what made the
     * fallback silently dead.
     */
    public function testEmbedRenderer_HistoryFallbackMatchesV1ManifestContract(): void
    {
        $response = $this->makeRequest('?embed&airport=kspb&style=webcam-only&theme=light&render=1');
        if ($response['http_code'] === 0) {
            $this->markTestSkipped("Endpoint not available at {$this->baseUrl}");
        }
        $this->assertSame(200, $response['http_code']);
        $this->assertStringContainsString(
            'json.success === true',
            $response['body'],
            "Fallback script should validate the v1 manifest's success field"
        );
        $this->assertStringContainsString(
            'var latest = frames[0];',
            $response['body'],
            "Fallback script should take the newest frame (v1 sorts newest-first)"
        );
        $this->assertStringNotContainsString(
            '!json.enabled',
            $response['body'],
            "Fallback script must not gate on the internal endpoint's enabled field"
        );
    }

    /**
     * A capture older than the fail-closed threshold is marked stale in the
     * rendered embed so the page script shows the stale presentation
     * immediately; the Public API serves over-age frames with 200, so
     * without the marker an hours-old frame would display as live.
     *
     * Uses the wcfx camera so the test cannot be masked by APCu manifest
     * pointers for kspb, which other suites write.
     */
    public function testEmbedRenderer_StaleCapture_MarkedForStalePresentation(): void
    {
        require_once __DIR__ . '/../../lib/webcam-format-generation.php';
        $airport = 'wcfx';
        // The stale phase renders cam 0, which warms the scan-cache key
        // webcam_variant_manifest_scan:wcfx:0 inside Apache. The test CLI does
        // not share that APCu store, so it cannot clear the entry. The fresh
        // capture therefore renders on wcfx's second camera, whose scan-cache
        // key is guaranteed cold and forces a full rescan.
        $staleCam = 0;
        $freshCam = 1;
        $placeholder = __DIR__ . '/../../public/images/placeholder.jpg';

        // Fixture fail-closed threshold is 10800s; 20000s ago is stale,
        // 60s ago is fresh.
        $staleTs = time() - 20000;
        $freshTs = time() - 60;
        $embedQuery = '?embed&airport=' . $airport . '&style=webcam-only&theme=light&render=1';
        $staleDir = getWebcamFramesDir($airport, $staleCam, $staleTs);
        $freshDir = getWebcamFramesDir($airport, $freshCam, $freshTs);
        $staleFile = $staleDir . "/{$staleTs}_original.jpg";
        $freshFile = $freshDir . "/{$freshTs}_original.jpg";

        $seed = function (int $ts, string $dir, string $file) use ($placeholder) {
            @mkdir($dir, 0755, true);
            @copy($placeholder, $file);
            @touch($file, $ts);
            $manifest = [
                'timestamp' => $ts,
                'generated_at' => time(),
                'source_dimensions' => ['width' => 640, 'height' => 480],
                'original' => ['format' => 'jpg', 'exists' => true],
                'variants' => [],
                'total_files' => 1,
            ];
            @file_put_contents($dir . "/{$ts}_manifest.json", json_encode($manifest));
        };
        $cleanup = function () use ($staleFile, $freshFile, $staleDir, $freshDir, $staleTs, $freshTs) {
            @unlink($staleFile);
            @unlink($freshFile);
            @unlink($staleDir . "/{$staleTs}_manifest.json");
            @unlink($freshDir . "/{$freshTs}_manifest.json");
            @rmdir($staleDir);
            @rmdir($freshDir);
        };

        try {
            $seed($staleTs, $staleDir, $staleFile);

            $response = $this->makeRequest($embedQuery);
            if ($response['http_code'] === 0) {
                $this->markTestSkipped("Endpoint not available at {$this->baseUrl}");
            }
            $this->assertSame(200, $response['http_code']);
            $this->assertStringContainsString(
                'data-webcam-stale="true"',
                $response['body'],
                "Stale capture should be marked for the stale presentation"
            );

            @unlink($staleFile);
            @unlink($staleDir . "/{$staleTs}_manifest.json");
            $seed($freshTs, $freshDir, $freshFile);

            // The stale request above cached cam 0's directory scan in APCu
            // for WEBCAM_MANIFEST_SCAN_APCU_TTL_SECONDS, and the test CLI
            // cannot clear Apache's entry. Render the fresh capture on cam 1
            // instead: its scan-cache key is cold, so the embed rescans and
            // picks up the fresh manifest.
            $freshQuery = $embedQuery . '&webcam=' . $freshCam;
            $response = $this->makeRequest($freshQuery);
            $this->assertSame(200, $response['http_code']);
            // Positive control: the selected camera actually rendered, so the
            // absence of the stale marker below is not a vacuous pass.
            $this->assertStringContainsString(
                'data-cam-index="' . $freshCam . '"',
                $response['body'],
                "Fresh capture should render the selected camera"
            );
            $this->assertStringNotContainsString(
                'data-webcam-stale',
                $response['body'],
                "Fresh capture should not be marked stale"
            );
        } finally {
            $cleanup();
        }
    }

    private function makeRequest(string $path): array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        
        $headers = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($ch, $header) use (&$headers) {
            $len = strlen($header);
            $header = explode(':', $header, 2);
            if (count($header) == 2) {
                $headers[strtolower(trim($header[0]))] = trim($header[1]);
            }
            return $len;
        });
        
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        
        return [
            'http_code' => $httpCode,
            'body' => $body,
            'headers' => $headers,
            'error' => $error
        ];
    }
}

