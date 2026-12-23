<?php
/**
 * Integration Tests for Public API Endpoints
 * 
 * These tests verify the API endpoints work end-to-end.
 * Requires a running server (via Docker or PHP dev server).
 */

use PHPUnit\Framework\TestCase;

class PublicApiIntegrationTest extends TestCase
{
    private static $apiBaseUrl;
    private static $apiEnabled;
    
    public static function setUpBeforeClass(): void
    {
        // Get base URL from environment or use default
        self::$apiBaseUrl = getenv('TEST_API_URL') ?: 'http://localhost:8080';
        
        // Check if API is accessible
        $ch = curl_init(self::$apiBaseUrl . '/api/v1/status');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-Health-Check: internal']);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        // API is enabled if we get 200 or 404 with API_NOT_ENABLED error
        // (404 with API_NOT_ENABLED means the router works but API is disabled)
        self::$apiEnabled = ($httpCode === 200);
        
        if (!self::$apiEnabled) {
            // Check if server is running at all
            $ch = curl_init(self::$apiBaseUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            $rootResponse = curl_exec($ch);
            $rootCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            
            if ($rootCode === 0) {
                self::markTestSkipped('Test server not running at ' . self::$apiBaseUrl);
            }
        }
    }
    
    /**
     * Skip test if API is not enabled
     */
    private function skipIfApiDisabled(): void
    {
        if (!self::$apiEnabled) {
            $this->markTestSkipped('Public API is not enabled in configuration');
        }
    }
    
    /**
     * Make an API request
     */
    private function apiRequest(string $endpoint, array $headers = []): array
    {
        $url = self::$apiBaseUrl . '/api/v1' . $endpoint;
        
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge([
            'Accept: application/json'
        ], $headers));
        curl_setopt($ch, CURLOPT_HEADER, true);
        
        $response = curl_exec($ch);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        $headerStr = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);
        
        // Parse headers
        $responseHeaders = [];
        foreach (explode("\r\n", $headerStr) as $line) {
            if (strpos($line, ':') !== false) {
                list($key, $value) = explode(':', $line, 2);
                $responseHeaders[trim($key)] = trim($value);
            }
        }
        
        return [
            'code' => $httpCode,
            'headers' => $responseHeaders,
            'body' => $body,
            'json' => json_decode($body, true)
        ];
    }
    
    /**
     * GET /v1/status should return API status
     */
    public function testStatusEndpoint_ReturnsStatus(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/status');
        
        $this->assertEquals(200, $response['code']);
        $this->assertNotNull($response['json']);
        $this->assertTrue($response['json']['success']);
        $this->assertArrayHasKey('status', $response['json']);
        $this->assertArrayHasKey('status', $response['json']['status']);
    }
    
    /**
     * GET /v1/airports should return list of airports
     */
    public function testListAirports_ReturnsArray(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/airports');
        
        $this->assertEquals(200, $response['code']);
        $this->assertNotNull($response['json']);
        $this->assertTrue($response['json']['success']);
        $this->assertArrayHasKey('airports', $response['json']);
        $this->assertIsArray($response['json']['airports']);
    }
    
    /**
     * API responses should include rate limit headers
     */
    public function testRateLimitHeaders_Present(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/status');
        
        $this->assertArrayHasKey('X-RateLimit-Limit', $response['headers']);
        $this->assertArrayHasKey('X-RateLimit-Remaining', $response['headers']);
        $this->assertArrayHasKey('X-RateLimit-Reset', $response['headers']);
    }
    
    /**
     * API responses should include CORS headers for *.aviationwx.org allowlist
     */
    public function testCorsHeaders_Present(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/status', ['Origin: https://aviationwx.org']);
        
        $this->assertArrayHasKey('Access-Control-Allow-Origin', $response['headers']);
        $this->assertEquals('https://aviationwx.org', $response['headers']['Access-Control-Allow-Origin']);
    }
    
    /**
     * API responses should include proper content type
     */
    public function testContentType_Json(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/status');
        
        $this->assertArrayHasKey('Content-Type', $response['headers']);
        $this->assertStringContainsString('application/json', $response['headers']['Content-Type']);
    }
    
    /**
     * GET /v1/operations returns operations snapshot envelope
     */
    public function testOperationsEndpoint_ReturnsSnapshot(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/operations');
        
        $this->assertEquals(200, $response['code']);
        $this->assertNotNull($response['json']);
        $this->assertTrue($response['json']['success']);
        $this->assertArrayHasKey('operations', $response['json']);
        $this->assertIsArray($response['json']['operations']);
        $this->assertArrayHasKey('snapshot_meta', $response['json']['operations']);
        $this->assertArrayHasKey('reference_catalogs', $response['json']['operations']);
        $referenceCatalogs = $response['json']['operations']['reference_catalogs'];
        $this->assertIsArray($referenceCatalogs);
        $this->assertArrayHasKey('consumers', $referenceCatalogs);
        $this->assertNotEmpty($referenceCatalogs['consumers']);
        $this->assertArrayHasKey('sources', $referenceCatalogs['consumers'][0]);
    }
    
    /**
     * Invalid airport should return 404
     */
    public function testGetAirport_NotFound(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/airports/notexist123');
        
        $this->assertEquals(404, $response['code']);
        $this->assertNotNull($response['json']);
        $this->assertFalse($response['json']['success']);
        $this->assertEquals('AIRPORT_NOT_FOUND', $response['json']['error']['code']);
    }

    /**
     * GET /v1/airports/{id} with runways includes runway_heading_reference
     */
    public function testGetAirport_IncludesRunwayHeadingReference(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/airports/kspb');
        
        if ($response['code'] !== 200) {
            $this->markTestSkipped('Airport kspb not available (got ' . $response['code'] . ')');
            return;
        }
        
        $airport = $response['json']['airport'] ?? null;
        $this->assertNotNull($airport, 'Response should include airport');

        $this->assertArrayHasKey(
            'runway_heading_reference',
            $airport,
            'Response should include runway_heading_reference for all airports'
        );

        if (empty($airport['runways'])) {
            $this->assertNull(
                $airport['runway_heading_reference'],
                'runway_heading_reference should be null when runways are empty'
            );
        } else {
            $this->assertContains(
                $airport['runway_heading_reference'],
                ['true_north', 'magnetic'],
                'runway_heading_reference should be true_north or magnetic when runways present'
            );
        }
    }

    /**
     * GET /v1/airports/{id} returns offline WMM magnetic declination when no override is set.
     */
    public function testGetAirport_MagneticDeclination_FromOfflineWmm(): void
    {
        $this->skipIfApiDisabled();

        $response = $this->apiRequest('/airports/kspb');

        if ($response['code'] !== 200) {
            $this->markTestSkipped('Airport kspb not available (got ' . $response['code'] . ')');
            return;
        }

        $airport = $response['json']['airport'] ?? null;
        $this->assertNotNull($airport, 'Response should include airport');
        $this->assertArrayHasKey('magnetic_declination', $airport);
        $this->assertTrue(is_numeric($airport['magnetic_declination']), 'magnetic_declination must be numeric degrees');
        $this->assertArrayHasKey('lat', $airport, 'Airport response must include lat for WMM validation');
        $this->assertArrayHasKey('lon', $airport, 'Airport response must include lon for WMM validation');
        $this->assertTrue(is_numeric($airport['lat']), 'lat must be numeric');
        $this->assertTrue(is_numeric($airport['lon']), 'lon must be numeric');

        require_once dirname(__DIR__, 2) . '/lib/wmm/WmmCoefficients.php';
        require_once dirname(__DIR__, 2) . '/lib/wmm/WmmCalculator.php';
        $lat = (float) $airport['lat'];
        $lon = (float) $airport['lon'];
        $expected = WmmCalculator::getDeclination(time(), $lat, $lon);
        $this->assertEqualsWithDelta($expected, $airport['magnetic_declination'], 0.05);
    }

    /**
     * GET /v1/airports/{id} exposes custom_links and external_links; legacy top-level links key is absent.
     */
    public function testGetAirport_CustomLinksAndExternalLinksKeys(): void
    {
        $this->skipIfApiDisabled();

        $response = $this->apiRequest('/airports/kspb');

        if ($response['code'] !== 200) {
            $this->markTestSkipped('Airport kspb not available (got ' . $response['code'] . ')');
            return;
        }

        $airport = $response['json']['airport'] ?? null;
        $this->assertNotNull($airport, 'Response should include airport');

        $this->assertArrayHasKey('custom_links', $airport);
        $this->assertArrayHasKey('external_links', $airport);
        $this->assertArrayHasKey('iso_country', $airport);
        $this->assertTrue(
            $airport['iso_country'] === null || is_string($airport['iso_country']),
            'iso_country must be null or string'
        );
        $this->assertIsArray($airport['custom_links']);
        $this->assertIsArray($airport['external_links']);
        $this->assertArrayNotHasKey('links', $airport, 'Response must not use legacy links key; use custom_links');
    }
    
    /**
     * Unknown endpoint should return 404
     */
    public function testUnknownEndpoint_Returns404(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/unknown/endpoint');
        
        $this->assertEquals(404, $response['code']);
        $this->assertNotNull($response['json']);
        $this->assertFalse($response['json']['success']);
    }
    
    /**
     * API should return attribution in meta
     */
    public function testAttribution_InMeta(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/airports');
        
        $this->assertArrayHasKey('meta', $response['json']);
        $this->assertArrayHasKey('attribution', $response['json']['meta']);
        $this->assertNotEmpty($response['json']['meta']['attribution']);
    }
    
    /**
     * Bulk weather with airports omitted returns all listed airports.
     * Documented in api/docs/openapi.json; the old 400 assertion here
     * encoded the wrong contract (#518).
     */
    public function testWeatherBulk_OmittedAirportsReturnsAllListedAirports(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/weather/bulk');
        
        $this->assertEquals(200, $response['code']);
        $this->assertNotNull($response['json']);
        $this->assertTrue($response['json']['success']);
        $this->assertIsArray($response['json']['weather']);
        $this->assertNotEmpty($response['json']['weather']);
        $this->assertGreaterThanOrEqual(1, $response['json']['meta']['requested']);
        
        // A cold weather cache (cleanTestCache() wipes it before the suite
        // under make test-local) leaves every entry null and meta.returned
        // at 0. The all-mode assertions above are cache-independent; the
        // data-flow assertion only holds when some airport has weather.
        $hasWeather = false;
        foreach ($response['json']['weather'] as $entry) {
            if ($entry !== null) {
                $hasWeather = true;
                break;
            }
        }
        if (!$hasWeather) {
            $this->markTestSkipped('No airport has cached weather in this environment');
            return;
        }
        $this->assertGreaterThanOrEqual(1, $response['json']['meta']['returned']);
    }
    
    /**
     * An empty airports value trims to nothing, so it falls into all mode
     * exactly like omitting the parameter. Not a 400.
     */
    public function testWeatherBulk_EmptyAirportsParamBehavesLikeOmitted(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/weather/bulk?airports=');
        
        $this->assertEquals(200, $response['code']);
        $this->assertTrue($response['json']['success']);
        $this->assertIsArray($response['json']['weather']);
        $this->assertNotEmpty($response['json']['weather']);
    }
    
    /**
     * A non-empty airports value with no valid ids is the real 400 case.
     */
    public function testWeatherBulk_AirportsWithNoValidIdsReturns400(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/weather/bulk?airports=,');
        
        $this->assertEquals(400, $response['code']);
        $this->assertNotNull($response['json']);
        $this->assertFalse($response['json']['success']);
        $this->assertEquals('INVALID_REQUEST', $response['json']['error']['code']);
    }

    /**
     * GET /v1/airports/{id}/weather includes runway_display when runway data resolves
     */
    public function testGetWeather_IncludesRunwayDisplay(): void
    {
        $this->skipIfApiDisabled();

        $response = $this->apiRequest('/airports/kspb/weather');

        if ($response['code'] !== 200) {
            $this->markTestSkipped('Weather for kspb not available (got ' . $response['code'] . ')');
            return;
        }

        $weather = $response['json']['weather'] ?? null;
        $this->assertNotNull($weather, 'Response should include weather');

        if (!isset($weather['runway_display'])) {
            $this->markTestSkipped('kspb has no resolved runway_display in this environment');
            return;
        }

        $display = $weather['runway_display'];
        $this->assertArrayHasKey('runway_source', $display);
        $this->assertArrayHasKey('runways', $display);
        $this->assertNotEmpty($display['runways']);
        $this->assertArrayHasKey('rwy_id', $display['runways'][0]);
        $this->assertArrayHasKey('length_ft', $display['runways'][0]);
    }

    /**
     * GET /v1/airports/{id} includes runway_facts when runway data resolves
     */
    public function testGetAirport_IncludesRunwayFactsWhenAvailable(): void
    {
        $this->skipIfApiDisabled();

        $response = $this->apiRequest('/airports/kspb');

        if ($response['code'] !== 200) {
            $this->markTestSkipped('Airport kspb not available (got ' . $response['code'] . ')');
            return;
        }

        $airport = $response['json']['airport'] ?? null;
        $this->assertNotNull($airport, 'Response should include airport');

        if (!isset($airport['runway_facts'])) {
            $this->markTestSkipped('kspb has no resolved runway_facts in this environment');
            return;
        }

        $facts = $airport['runway_facts'];
        $this->assertArrayHasKey('runway_source', $facts);
        $this->assertArrayHasKey('runways', $facts);
        $this->assertNotEmpty($facts['runways']);
        $row = $facts['runways'][0];
        $this->assertArrayHasKey('rwy_id', $row);
        $this->assertArrayHasKey('length_ft', $row);
        $this->assertArrayNotHasKey('traffic', $row);
        if (isset($row['ends'][0])) {
            $this->assertArrayNotHasKey('calm_wind_arrival', $row['ends'][0]);
        }
    }

    /**
     * GET /v1/airports/{id}/weather/history observations have wind_direction object
     */
    public function testWeatherHistory_ObservationsHaveWindDirectionObject(): void
    {
        $this->skipIfApiDisabled();
        
        $response = $this->apiRequest('/airports/kspb/weather/history');
        
        if ($response['code'] === 404) {
            $this->markTestSkipped('Weather history not enabled');
            return;
        }
        
        $this->assertEquals(200, $response['code']);
        $this->assertArrayHasKey('observations', $response['json']);
        $this->assertIsArray($response['json']['observations']);
        
        foreach ($response['json']['observations'] as $obs) {
            $this->assertArrayHasKey(
                'wind_direction',
                $obs,
                'Each observation should include wind_direction object'
            );
            $wd = $obs['wind_direction'];
            $this->assertIsArray($wd, 'wind_direction should be object');
            $this->assertArrayHasKey('true_north', $wd);
            $this->assertArrayHasKey('magnetic_north', $wd);
            $this->assertArrayHasKey('variable', $wd);
            $this->assertArrayHasKey('density_altitude', $obs);
            $this->assertArrayHasKey('pressure_altitude', $obs);
            $this->assertTrue(
                $obs['density_altitude'] === null || is_int($obs['density_altitude']),
                'density_altitude should be int or null'
            );
            $this->assertTrue(
                $obs['pressure_altitude'] === null || is_int($obs['pressure_altitude']),
                'pressure_altitude should be int or null'
            );
        }
    }
}

