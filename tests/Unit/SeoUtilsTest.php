<?php
/**
 * Unit Tests for SEO Utilities
 * Tests structured data generation, meta tags, canonical URLs, and SEO functions
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/seo.php';

class SeoUtilsTest extends TestCase
{
    protected function setUp(): void
    {
        // Set up test environment variables
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        $_SERVER['REQUEST_URI'] = '/';
    }

    protected function tearDown(): void
    {
        // Clean up
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI']);
    }

    /**
     * Test getBaseUrl() - HTTPS
     */
    public function testGetBaseUrl_Https()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        $url = getBaseUrl();
        $this->assertEquals('https://aviationwx.org', $url);
    }

    /**
     * Test getBaseUrl() - Always returns HTTPS regardless of $_SERVER['HTTPS']
     * 
     * The site enforces HTTPS via nginx redirect, so getBaseUrl() always returns https://
     */
    public function testGetBaseUrl_AlwaysHttps_WhenHttpsOff()
    {
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        $url = getBaseUrl();
        // Always HTTPS - HTTP redirects to HTTPS via nginx (301)
        $this->assertEquals('https://aviationwx.org', $url);
    }

    /**
     * Test getBaseUrl() - Always returns HTTPS even when HTTPS not set
     */
    public function testGetBaseUrl_AlwaysHttps_WhenHttpsMissing()
    {
        unset($_SERVER['HTTPS']);
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        $url = getBaseUrl();
        // Always HTTPS - HTTP redirects to HTTPS via nginx (301)
        $this->assertEquals('https://aviationwx.org', $url);
    }

    /**
     * Test getCanonicalUrl() - Homepage
     */
    public function testGetCanonicalUrl_Homepage()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        $_SERVER['REQUEST_URI'] = '/';
        $url = getCanonicalUrl();
        $this->assertEquals('https://aviationwx.org/', $url);
    }

    /**
     * Test getCanonicalUrl() - With Airport ID
     */
    public function testGetCanonicalUrl_WithAirportId()
    {
        $_SERVER['HTTPS'] = 'on';
        $url = getCanonicalUrl('kspb');
        $this->assertEquals('https://kspb.aviationwx.org', $url);
    }

    /**
     * Test getCanonicalUrl() - Removes Query Parameters
     */
    public function testGetCanonicalUrl_RemovesQueryParams()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        $_SERVER['REQUEST_URI'] = '/?page=2&test=1';
        $url = getCanonicalUrl();
        // Canonical URLs should not include query parameters
        $this->assertEquals('https://aviationwx.org/', $url);
    }

    /**
     * Test generateOrganizationSchema() - Structure
     */
    public function testGenerateOrganizationSchema_Structure()
    {
        $schema = generateOrganizationSchema();
        
        $this->assertIsArray($schema);
        $this->assertEquals('https://schema.org', $schema['@context']);
        $this->assertEquals('Organization', $schema['@type']);
        $this->assertEquals('AviationWX.org', $schema['name']);
        $this->assertArrayHasKey('url', $schema);
        $this->assertArrayHasKey('description', $schema);
        $this->assertArrayHasKey('logo', $schema);
        $this->assertArrayHasKey('contactPoint', $schema);
    }

    /**
     * Test generateOrganizationSchema() - Valid JSON
     */
    public function testGenerateOrganizationSchema_ValidJson()
    {
        $schema = generateOrganizationSchema();
        $json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertNotFalse($json);
        $this->assertEquals(JSON_ERROR_NONE, json_last_error());
    }

    /**
     * GPS-style address strings must not appear as PostalAddress; geo is authoritative.
     */
    public function testGenerateAirportSchema_GpsAddress_OmitsPostalAddress_UsesGeo()
    {
        $airport = [
            'name' => 'Backcountry Strip',
            'icao' => 'TEST',
            'address' => '44.20856° N, 114.93453° W',
            'lat' => 44.208556,
            'lon' => -114.934528,
        ];

        $schema = generateAirportSchema($airport, 'test');

        $this->assertArrayNotHasKey('address', $schema);
        $this->assertArrayHasKey('geo', $schema);
        $this->assertEquals(44.208556, $schema['geo']['latitude']);
        $this->assertEquals(-114.934528, $schema['geo']['longitude']);
    }

    /**
     * Decimal-degree-only address line should also omit PostalAddress when recognized as GPS.
     */
    public function testGenerateAirportSchema_DecimalGpsAddress_OmitsPostalAddress()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => '44.20856, -114.93453',
            'lat' => 44.20856,
            'lon' => -114.93453,
        ];

        $schema = generateAirportSchema($airport, 'test');

        $this->assertArrayNotHasKey('address', $schema);
        $this->assertArrayHasKey('geo', $schema);
    }

    /**
     * Test generateAirportSchema() - Basic Structure
     */
    public function testGenerateAirportSchema_BasicStructure()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State',
            'lat' => 45.0,
            'lon' => -122.0
        ];
        
        $schema = generateAirportSchema($airport, 'test');
        
        $this->assertIsArray($schema);
        $this->assertEquals('https://schema.org', $schema['@context']);
        $this->assertEquals('Airport', $schema['@type']); // Changed from LocalBusiness to Airport
        $this->assertEquals('Test Airport', $schema['name']); // Name doesn't include identifier
        $this->assertStringContainsString('Live webcams', $schema['description']);
        $this->assertArrayHasKey('url', $schema);
        $this->assertArrayHasKey('address', $schema);
        $this->assertArrayHasKey('geo', $schema);
    }

    /**
     * Custom-only airports omit schema identifier and AirNav sameAs links.
     */
    public function testGenerateAirportSchema_CustomOnly_OmitsIdentifierAndSameAs()
    {
        $airport = [
            'name' => 'River Ranch Airstrip',
            'address' => 'Test City, State',
            'lat' => 45.0,
            'lon' => -122.0,
        ];

        $schema = generateAirportSchema($airport, 'river-ranch');

        $this->assertArrayNotHasKey('identifier', $schema);
        $this->assertArrayNotHasKey('sameAs', $schema);
        $this->assertStringNotContainsString('(river-ranch)', $schema['description']);
        $this->assertStringContainsString('River Ranch Airstrip', $schema['description']);
    }

    /**
     * Test generateAirportSchema() - With Webcams
     */
    public function testGenerateAirportSchema_WithWebcams()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State',
            'lat' => 45.0,
            'lon' => -122.0,
            'webcams' => [
                ['name' => 'Camera 1', 'url' => 'https://example.com/cam1.jpg'],
                ['name' => 'Camera 2', 'url' => 'https://example.com/cam2.jpg']
            ]
        ];
        
        $schema = generateAirportSchema($airport, 'test');
        
        $this->assertArrayHasKey('image', $schema);
        $this->assertIsArray($schema['image']);
        $this->assertCount(2, $schema['image']);
        $this->assertStringContainsString('2 camera', $schema['description']);
        $this->assertArrayHasKey('hasOfferCatalog', $schema);
    }

    /**
     * Test generateAirportSchema() - Without Webcams
     */
    public function testGenerateAirportSchema_WithoutWebcams()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State',
            'lat' => 45.0,
            'lon' => -122.0
        ];
        
        $schema = generateAirportSchema($airport, 'test');
        
        $this->assertArrayNotHasKey('image', $schema);
        $this->assertStringContainsString('Live webcams', $schema['description']);
    }

    /**
     * Test generateAirportSchema() - Valid JSON
     */
    public function testGenerateAirportSchema_ValidJson()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State',
            'lat' => 45.0,
            'lon' => -122.0,
            'webcams' => [
                ['name' => 'Camera 1', 'url' => 'https://example.com/cam1.jpg']
            ]
        ];
        
        $schema = generateAirportSchema($airport, 'test');
        $json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertNotFalse($json);
        $this->assertEquals(JSON_ERROR_NONE, json_last_error());
    }

    /**
     * Test generateAirportSchema() - Service Catalog
     */
    public function testGenerateAirportSchema_ServiceCatalog()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State'
        ];
        
        $schema = generateAirportSchema($airport, 'test');
        
        $this->assertArrayHasKey('hasOfferCatalog', $schema);
        $catalog = $schema['hasOfferCatalog'];
        $this->assertEquals('OfferCatalog', $catalog['@type']);
        $this->assertEquals('Aviation Services', $catalog['name']);
        $this->assertArrayHasKey('itemListElement', $catalog);
        $this->assertCount(3, $catalog['itemListElement']); // Live Webcams, Runway Conditions, Weather Data
        
        // Check that services include webcams and runway conditions
        $serviceNames = array_map(function($item) {
            return $item['itemOffered']['name'];
        }, $catalog['itemListElement']);
        
        $this->assertContains('Live Airport Webcams', $serviceNames);
        $this->assertContains('Real-time Runway Conditions', $serviceNames);
        $this->assertContains('Aviation Weather Data', $serviceNames);
    }

    /**
     * Test generateSocialMetaTags() - Open Graph Tags
     */
    public function testGenerateSocialMetaTags_OpenGraph()
    {
        $tags = generateSocialMetaTags('Test Title', 'Test Description', 'https://example.com', 'https://example.com/image.jpg');
        
        $this->assertStringContainsString('og:title', $tags);
        $this->assertStringContainsString('og:description', $tags);
        $this->assertStringContainsString('og:url', $tags);
        $this->assertStringContainsString('og:type', $tags);
        $this->assertStringContainsString('og:image', $tags);
        $this->assertStringContainsString('og:site_name', $tags);
        $this->assertStringContainsString('og:locale', $tags);
    }

    /**
     * Test generateSocialMetaTags() - Twitter Card Tags
     */
    public function testGenerateSocialMetaTags_TwitterCard()
    {
        $tags = generateSocialMetaTags('Test Title', 'Test Description', 'https://example.com', 'https://example.com/image.jpg');
        
        $this->assertStringContainsString('twitter:card', $tags);
        $this->assertStringContainsString('twitter:title', $tags);
        $this->assertStringContainsString('twitter:description', $tags);
        $this->assertStringContainsString('twitter:image', $tags);
    }

    /**
     * Test generateSocialMetaTags() - Default Image
     */
    public function testGenerateSocialMetaTags_DefaultImage()
    {
        $tags = generateSocialMetaTags('Test Title', 'Test Description', 'https://example.com');
        
        $this->assertStringContainsString('og:image', $tags);
        $this->assertStringContainsString('logo.png', $tags);
    }

    /**
     * Test generateSocialMetaTags() - HTML Escaping
     */
    public function testGenerateSocialMetaTags_HtmlEscaping()
    {
        $title = 'Test & <script>alert("XSS")</script>';
        $description = 'Test "quotes" & <tags>';
        
        $tags = generateSocialMetaTags($title, $description, 'https://example.com');
        
        // Should escape HTML entities
        $this->assertStringNotContainsString('<script>', $tags);
        $this->assertStringContainsString('&lt;script&gt;', $tags);
        $this->assertStringContainsString('&amp;', $tags);
    }

    /**
     * Test generateEnhancedMetaTags() - All Tags
     */
    public function testGenerateEnhancedMetaTags_AllTags()
    {
        $tags = generateEnhancedMetaTags('Test description', 'test, keywords', 'Test Author');
        
        $this->assertStringContainsString('name="description"', $tags);
        $this->assertStringContainsString('name="keywords"', $tags);
        $this->assertStringContainsString('name="author"', $tags);
        $this->assertStringContainsString('name="robots"', $tags);
        $this->assertStringContainsString('content-language', $tags);
    }

    /**
     * Test generateEnhancedMetaTags() - Empty Keywords
     */
    public function testGenerateEnhancedMetaTags_EmptyKeywords()
    {
        $tags = generateEnhancedMetaTags('Test description', '');
        
        $this->assertStringContainsString('name="description"', $tags);
        $this->assertStringNotContainsString('name="keywords"', $tags);
    }

    /**
     * Test generateEnhancedMetaTags() - HTML Escaping
     */
    public function testGenerateEnhancedMetaTags_HtmlEscaping()
    {
        $description = 'Test & <script>alert("XSS")</script>';
        $keywords = 'test, keywords & <tags>';
        
        $tags = generateEnhancedMetaTags($description, $keywords);
        
        $this->assertStringNotContainsString('<script>', $tags);
        $this->assertStringContainsString('&lt;script&gt;', $tags);
        $this->assertStringContainsString('&amp;', $tags);
    }

    /**
     * Test generateCanonicalTag() - Basic
     */
    public function testGenerateCanonicalTag_Basic()
    {
        $tag = generateCanonicalTag('https://example.com');
        
        $this->assertStringContainsString('rel="canonical"', $tag);
        $this->assertStringContainsString('href="https://example.com"', $tag);
    }

    /**
     * Test generateCanonicalTag() - HTML Escaping
     */
    public function testGenerateCanonicalTag_HtmlEscaping()
    {
        $url = 'https://example.com?test="quotes"&amp=<tags>';
        $tag = generateCanonicalTag($url);
        
        $this->assertStringContainsString('&quot;', $tag);
        $this->assertStringNotContainsString('<tags>', $tag);
    }

    /**
     * Test generateStructuredDataScript() - Structure
     */
    public function testGenerateStructuredDataScript_Structure()
    {
        $schema = ['@context' => 'https://schema.org', '@type' => 'Organization'];
        $script = generateStructuredDataScript($schema);
        
        $this->assertStringContainsString('<script type="application/ld+json">', $script);
        $this->assertStringContainsString('</script>', $script);
        // Function uses JSON_PRETTY_PRINT, so JSON has spaces
        $this->assertStringContainsString('"@context"', $script);
        $this->assertStringContainsString('https://schema.org', $script);
    }

    /**
     * Test generateStructuredDataScript() - Valid JSON
     */
    public function testGenerateStructuredDataScript_ValidJson()
    {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => 'Test'
        ];
        
        $script = generateStructuredDataScript($schema);
        
        // Extract JSON from script tag
        preg_match('/<script[^>]*>(.*?)<\/script>/s', $script, $matches);
        $this->assertNotEmpty($matches[1]);
        
        $json = json_decode($matches[1], true);
        $this->assertNotFalse($json);
        $this->assertEquals(JSON_ERROR_NONE, json_last_error());
        $this->assertEquals('Organization', $json['@type']);
    }

    /**
     * Test generateStructuredDataScript() - Pretty Print
     */
    public function testGenerateStructuredDataScript_PrettyPrint()
    {
        $schema = ['@context' => 'https://schema.org', '@type' => 'Organization'];
        $script = generateStructuredDataScript($schema);
        
        // Should contain newlines (pretty print)
        $this->assertStringContainsString("\n", $script);
    }

    /**
     * Test generateAirportSchema() - Webcam Count in Description
     */
    public function testGenerateAirportSchema_WebcamCountInDescription()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State',
            'webcams' => [
                ['name' => 'Camera 1', 'url' => 'https://example.com/cam1.jpg'],
                ['name' => 'Camera 2', 'url' => 'https://example.com/cam2.jpg'],
                ['name' => 'Camera 3', 'url' => 'https://example.com/cam3.jpg']
            ]
        ];
        
        $schema = generateAirportSchema($airport, 'test');
        
        // Should mention 3 cameras
        $this->assertStringContainsString('3 camera', $schema['description']);
    }

    /**
     * Test generateAirportSchema() - Single Webcam
     */
    public function testGenerateAirportSchema_SingleWebcam()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State',
            'webcams' => [
                ['name' => 'Camera 1', 'url' => 'https://example.com/cam1.jpg']
            ]
        ];
        
        $schema = generateAirportSchema($airport, 'test');
        
        // Should mention 1 camera (singular)
        $this->assertStringContainsString('1 camera', $schema['description']);
        // Image should be a string, not array, for single image
        $this->assertIsString($schema['image']);
    }

    /**
     * Test generateAirportSchema() - Webcam URLs
     */
    public function testGenerateAirportSchema_WebcamUrls()
    {
        $airport = [
            'name' => 'Test Airport',
            'icao' => 'TEST',
            'address' => 'Test City, State',
            'webcams' => [
                ['name' => 'Camera 1', 'url' => 'https://example.com/cam1.jpg'],
                ['name' => 'Camera 2', 'url' => 'https://example.com/cam2.jpg']
            ]
        ];

        // Private airport id: a shared id could carry webcam state
        // seeded by another test in the suite. Seed two 1920x1080
        // cameras with their real variant files on disk and no
        // manifests: the 1080 candidate renders 1920 wide, over the cap,
        // and 720 renders 1280 wide and wins.
        $this->seedFrameWithVariants('seoog_schema', 1920, 1080, null, 0);
        $this->seedFrameWithVariants('seoog_schema', 1920, 1080, null, 1);

        try {
            $schema = generateAirportSchema($airport, 'seoog_schema');

            $this->assertIsArray($schema['image']);
            $this->assertCount(2, $schema['image']);

            // JSON-LD image URLs point at the Public API precomputed
            // variants, never the dashboard subdomain webcam endpoint and
            // never an on-the-fly custom-size transform.
            $this->assertSame(
                publicApiV1Url('/airports/seoog_schema/webcams/0/image', true, ['size' => 720]),
                $schema['image'][0]
            );
            $this->assertSame(
                publicApiV1Url('/airports/seoog_schema/webcams/1/image', true, ['size' => 720]),
                $schema['image'][1]
            );
            foreach ($schema['image'] as $imageUrl) {
                $this->assertStringNotContainsString('webcam.php', $imageUrl);
                $this->assertStringNotContainsString('width=', $imageUrl);
            }
        } finally {
            $this->cleanupSeededWebcamFixture('seoog_schema');
        }
    }

    /**
     * Test buildSocialCardImageUrl() - fixture airport resolves a precomputed variant
     */
    public function testBuildSocialCardImageUrl_FixtureAirport()
    {
        // Private airport id: a shared id could carry webcam state seeded
        // by another test in the suite. Seed a 1920x1080 original with its
        // variant files on disk and no manifest: the 1080 candidate renders
        // 1920 wide, over the cap, and 720 renders 1280 wide and wins.
        $airportId = 'seoog_fixture';
        $this->seedFrameWithVariants($airportId, 1920, 1080);

        try {
            $url = buildSocialCardImageUrl($airportId, 0);
            $this->assertIsString($url);
            $this->assertStringContainsString('/airports/' . $airportId . '/webcams/0/image', $url);
            $this->assertStringContainsString('size=720', $url);
            $this->assertStringNotContainsString('width=', $url);
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Remove a seeded private camera fixture and its cache keys.
     */
    private function cleanupSeededWebcamFixture(string $airportId): void
    {
        $base = CACHE_WEBCAMS_DIR . '/' . $airportId;
        if (is_dir($base)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $path = $file->getPathname();
                if (is_link($path) || !$file->isDir()) {
                    @unlink($path);
                } else {
                    @rmdir($path);
                }
            }
            @rmdir($base);
        }
        @apcu_delete("webcam_meta_{$airportId}_0");
        @apcu_delete("webcam_variant_manifest_scan:{$airportId}:0");
    }

    /**
     * Seed a servable frame with the variant files the generator would write
     * for it: the original plus a jpg at each configured height at or below
     * the source, each normalized to the height it is written at. No manifest
     * is written, so buildSocialCardImageUrl() takes the predict path. This
     * models a fully-promoted frame minus its manifest, which is the state
     * the predict path is trusted to handle.
     */
    private function seedFrameWithVariants(string $airportId, int $width, int $height, ?int $timestamp = null, int $camIndex = 0): void
    {
        require_once __DIR__ . '/../../lib/cache-paths.php';
        require_once __DIR__ . '/../../lib/mock-webcam.php';
        require_once __DIR__ . '/../../lib/webcam-metadata.php';

        $timestamp = $timestamp ?? time();
        $camDir = getWebcamCameraDir($airportId, $camIndex);
        ensureCacheDir($camDir);
        $framesDir = getWebcamFramesDir($airportId, $camIndex, $timestamp);
        ensureCacheDir($framesDir);
        $subdir = getWebcamFramesSubdir($timestamp);

        $imageData = generateMockWebcamImage($airportId, $camIndex, $width, $height);
        $originalBasename = $timestamp . '_original.jpg';
        file_put_contents($framesDir . '/' . $originalBasename, $imageData);

        // Write the variants the generator produces for this source: the
        // configured heights at or below the source, each renamed under the
        // width cap. Same rules the predict path applies, so the files line
        // up with what buildSocialCardImageUrl() checks for.
        $configured = getVariantHeights($airportId, $camIndex);
        foreach (filterGeneratableVariantHeights($configured, $height) as $configuredHeight) {
            $asWritten = generatorVariantHeightAsWritten($configuredHeight, $width, $height);
            file_put_contents($framesDir . '/' . $timestamp . '_' . $asWritten . '.jpg', $imageData);
        }

        $symlink = $camDir . '/original.jpg';
        if (is_link($symlink)) {
            @unlink($symlink);
        }
        symlink($subdir . '/' . $originalBasename, $symlink);

        $statePath = $camDir . '/state.json';
        file_put_contents($statePath, json_encode([
            'last_processed' => $timestamp,
            'last_filename' => $originalBasename,
            'source' => 'test_fixture',
        ], JSON_PRETTY_PRINT));
    }

    /**
     * Test buildSocialCardImageUrl() - no manifest filters configured
     * heights to what the generator could produce for this source
     */
    public function testBuildSocialCardImageUrl_NoManifest_FiltersHeightsAboveSource()
    {
        // Seed a private camera with a 640x480 original, its 360 variant on
        // disk, and no variant manifest. The generator only writes variants
        // at or below the source height, so 1080 and 720 are not eligible
        // and 360 is the only pick: the URL must point at size=360, never a
        // dead size. Private airport id on purpose: other tests in the suite
        // mutate the shared cache tree, and this fixture must not depend on
        // bootstrap-seeded state surviving to this point.
        $airportId = 'seoog_unit';
        $this->seedFrameWithVariants($airportId, 640, 480);

        try {
            $url = buildSocialCardImageUrl($airportId, 0);
            $this->assertIsString($url);
            $this->assertStringContainsString('/airports/' . $airportId . '/webcams/0/image', $url);
            $this->assertStringContainsString('size=360', $url);
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - no manifest normalizes ultrawide
     * candidates to the generator's renamed height
     */
    public function testBuildSocialCardImageUrl_NoManifest_UltrawideSource()
    {
        // 6000x500 source (12:1): the generator renames the 360 variant to
        // 320 (360 * 12 = 4320 wide, over the 3840 cap), so the URL must
        // name size=320, the height the file is actually written at. A
        // size=360 URL would 400 at the endpoint.
        $airportId = 'seoog_ultrawide';
        $this->seedFrameWithVariants($airportId, 6000, 500);

        try {
            $url = buildSocialCardImageUrl($airportId, 0);
            $this->assertIsString($url);
            $this->assertStringContainsString('/airports/' . $airportId . '/webcams/0/image', $url);
            $this->assertStringContainsString('size=320', $url);
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - no manifest predicts from the frame
     * the endpoint actually serves
     */
    public function testBuildSocialCardImageUrl_NoManifest_PredictsFromServedFrame()
    {
        // Two frames, no manifests, each with its real variant files on
        // disk. The seed points original.jpg at the newer frame, so that is
        // the one the endpoint serves, and the promotion order (variants
        // renamed before the symlink moves) means its variants are already
        // on disk. The pick must come from the served 1200x800 frame: 1080
        // is above its source height and stays dropped, 720 renders 1080
        // wide under the cap and wins.
        $airportId = 'seoog_frames';
        $olderTs = time() - 3600;
        $newerTs = time();
        $this->seedFrameWithVariants($airportId, 640, 480, $olderTs);
        $this->seedFrameWithVariants($airportId, 1200, 800, $newerTs);

        try {
            $url = buildSocialCardImageUrl($airportId, 0);
            $this->assertIsString($url);
            $this->assertStringContainsString('/airports/' . $airportId . '/webcams/0/image', $url);
            $this->assertStringContainsString('size=720', $url);
            $this->assertStringNotContainsString('size=1080', $url);
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - a stale "latest" manifest describing
     * an older frame must not name sizes the served frame cannot return
     */
    public function testBuildSocialCardImageUrl_StaleManifest_ServesServedFrameSize()
    {
        if (!function_exists('apcu_store')) {
            $this->markTestSkipped('APCu not available to seed stale manifest cache');
        }

        // The older 1920x1080 frame is fully promoted, its variant files on
        // disk, and the stale latest pointer and scan cache describe it with
        // 1080/720/360 jpg variants. The newer 640x480 frame is the one the
        // symlink now points at, but the pointer is CLI-written and
        // invisible to FPM, so request paths ride the 45s scan cache.
        // The endpoint serves the newer frame, whose 720 and 1080 variants
        // were never generated (both above its 480 source height), so a
        // size=720 card would 400. The pick must predict from the served
        // frame instead: 360 is the only eligible height.
        $airportId = 'seoog_stale';
        $olderTs = time() - 7200;
        $newerTs = time();
        $this->seedFrameWithVariants($airportId, 1920, 1080, $olderTs);
        $this->seedFrameWithVariants($airportId, 640, 480, $newerTs);

        $staleManifest = [
            'timestamp' => $olderTs,
            'source_dimensions' => ['width' => 1920, 'height' => 1080],
            'original' => ['format' => 'jpg', 'exists' => true],
            'variants' => [
                1080 => ['jpg'],
                720 => ['jpg'],
                360 => ['jpg'],
            ],
        ];
        $latestKey = "webcam_variant_manifest_latest:{$airportId}:0";
        $scanKey = "webcam_variant_manifest_scan:{$airportId}:0";
        apcu_store($latestKey, ['timestamp' => $olderTs, 'manifest' => $staleManifest], 45);
        apcu_store($scanKey, ['manifest' => $staleManifest], 45);

        try {
            $url = buildSocialCardImageUrl($airportId, 0);
            $this->assertIsString($url);
            $this->assertStringContainsString('/airports/' . $airportId . '/webcams/0/image', $url);
            $this->assertStringContainsString('size=360', $url);
            $this->assertStringNotContainsString('size=720', $url);
            $this->assertStringNotContainsString('size=1080', $url);
        } finally {
            @apcu_delete($latestKey);
            @apcu_delete($scanKey);
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - an unreadable newer original falls
     * back to the older servable frame, matching the endpoint's ground
     * truth rather than failing closed
     */
    public function testBuildSocialCardImageUrl_CorruptNewFrame_ServesOlderFrame()
    {
        // The newer original exists but is no longer a servable image, and
        // the symlink points at it. The endpoint skips it and serves the
        // older 640x480 frame, so the card must follow: 360 is the only
        // eligible height there, and its variant file is on disk.
        $airportId = 'seoog_corrupt';
        $olderTs = time() - 3600;
        $newerTs = time();
        $this->seedFrameWithVariants($airportId, 640, 480, $olderTs);

        // A newer frame whose original got corrupted: not a servable image.
        $newerFramesDir = getWebcamFramesDir($airportId, 0, $newerTs);
        ensureCacheDir($newerFramesDir);
        file_put_contents($newerFramesDir . '/' . $newerTs . '_original.jpg', 'not an image');
        $symlink = getWebcamCameraDir($airportId, 0) . '/original.jpg';
        if (is_link($symlink)) {
            @unlink($symlink);
        }
        symlink(getWebcamFramesSubdir($newerTs) . '/' . $newerTs . '_original.jpg', $symlink);

        try {
            $url = buildSocialCardImageUrl($airportId, 0);
            $this->assertIsString($url);
            $this->assertStringContainsString('/airports/' . $airportId . '/webcams/0/image', $url);
            $this->assertStringContainsString('size=360', $url);
            $this->assertStringNotContainsString('size=720', $url);
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - a served frame whose variant files
     * are not on disk fails closed instead of naming a dead size
     */
    public function testBuildSocialCardImageUrl_NoManifest_VariantsNotOnDisk_ReturnsNull()
    {
        // Mid-generation, or a camera half-cleaned by hand: the original is
        // on disk and the endpoint serves it, but no sized variant file
        // exists for any configured height. The image endpoint gates a size=
        // response on file_exists (getImagePathForSize), so a guessed height
        // with no backing file 400s. The predict path must not emit that dead
        // URL: it fails closed to the brand image.
        $airportId = 'seoog_novar';
        $camDir = getWebcamCameraDir($airportId, 0);
        ensureCacheDir($camDir);
        $timestamp = time();
        $framesDir = getWebcamFramesDir($airportId, 0, $timestamp);
        ensureCacheDir($framesDir);
        $subdir = getWebcamFramesSubdir($timestamp);

        $imageData = generateMockWebcamImage($airportId, 0, 640, 480);
        file_put_contents($framesDir . '/' . $timestamp . '_original.jpg', $imageData);
        // Deliberately no variant files and no manifest.

        $symlink = $camDir . '/original.jpg';
        if (is_link($symlink)) {
            @unlink($symlink);
        }
        symlink($subdir . '/' . $timestamp . '_original.jpg', $symlink);

        try {
            $this->assertNull(buildSocialCardImageUrl($airportId, 0));
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - a dangling original.jpg symlink with
     * no frames on disk returns null
     */
    public function testBuildSocialCardImageUrl_DanglingSymlink_ReturnsNull()
    {
        // A half-deleted camera: the symlink survives, its target does not.
        // Nothing is servable, so every size= URL is a dead end and the
        // caller must fall back to the brand image.
        $airportId = 'seoog_dangling';
        $camDir = getWebcamCameraDir($airportId, 0);
        ensureCacheDir($camDir);
        $symlink = $camDir . '/original.jpg';
        if (is_link($symlink)) {
            @unlink($symlink);
        }
        @symlink('2099-01-01/00/4102444800_original.jpg', $symlink);

        try {
            $this->assertNull(buildSocialCardImageUrl($airportId, 0));
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - a camera with no readable frame on
     * disk returns null so the caller falls back to the brand image
     */
    public function testBuildSocialCardImageUrl_NoFramesOnDisk_ReturnsNull()
    {
        // A configured camera whose frames have all aged out, or that has
        // never captured, has no manifest and no readable original. The
        // endpoint cannot serve a size= URL from nothing, so the fallback
        // must not guess a configured height: null sends the caller to the
        // brand image. Private id with nothing seeded on purpose.
        $airportId = 'seoog_noframes';

        try {
            $this->assertNull(buildSocialCardImageUrl($airportId, 0));
        } finally {
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - the served frame's manifest drives
     * selection when it exists
     */
    public function testBuildSocialCardImageUrl_WithManifest()
    {
        // A real 1920x1080 frame with its promotion manifest on disk. The
        // manifest is authoritative for what was written: the 1080 variant
        // renders 1920 wide, over the cap, and 720 (1280 wide) is the
        // largest that fits.
        $airportId = 'seoog_manifest';
        $ts = 1700000001;
        seedMockWebcamData([$airportId], 1, 1920, 1080, $ts);

        $manifest = [
            'timestamp' => $ts,
            'source_dimensions' => ['width' => 1920, 'height' => 1080],
            'original' => ['format' => 'jpg', 'exists' => true],
            'variants' => [
                1080 => ['jpg'],
                720 => ['jpg'],
            ],
            'total_files' => 3,
        ];
        $framesDir = getWebcamFramesDir($airportId, 0, $ts);
        file_put_contents($framesDir . '/' . $ts . '_manifest.json', json_encode($manifest));

        try {
            $this->assertSame(
                publicApiV1Url('/airports/' . $airportId . '/webcams/0/image', true, ['size' => 720]),
                buildSocialCardImageUrl($airportId, 0)
            );
        } finally {
            @apcu_delete("webcam_variant_manifest:{$airportId}:0:{$ts}");
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - empty manifest resolves to null
     */
    public function testBuildSocialCardImageUrl_EmptyManifest()
    {
        // The shape storeVariantManifest() writes when every generation
        // fails: a manifest exists for the served frame but lists no
        // variant files. The manifest is authoritative, guessing a
        // configured height would produce a size= URL that 400s, so
        // resolve to null and let the caller fall back to the brand image.
        $airportId = 'seoog_empty';
        $ts = 1700000002;
        seedMockWebcamData([$airportId], 1, 1920, 1080, $ts);

        $manifest = [
            'timestamp' => $ts,
            'source_dimensions' => ['width' => 1920, 'height' => 1080],
            'original' => ['format' => 'jpg', 'exists' => true],
            'variants' => [],
            'total_files' => 1,
        ];
        $framesDir = getWebcamFramesDir($airportId, 0, $ts);
        file_put_contents($framesDir . '/' . $ts . '_manifest.json', json_encode($manifest));

        try {
            $this->assertNull(buildSocialCardImageUrl($airportId, 0));
        } finally {
            @apcu_delete("webcam_variant_manifest:{$airportId}:0:{$ts}");
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test buildSocialCardImageUrl() - heights without a jpg variant are skipped
     */
    public function testBuildSocialCardImageUrl_SkipsNonJpgVariants()
    {
        // Square 1080x1080 source with its manifest on disk: the webp-only
        // 1080 would fit under the cap and win without the jpg filter. The
        // endpoint defaults to fmt=jpg and would 400 on size=1080, so only
        // the 720 jpg is a candidate.
        $airportId = 'seoog_nonjpg';
        $ts = 1700000003;
        seedMockWebcamData([$airportId], 1, 1080, 1080, $ts);

        $manifest = [
            'timestamp' => $ts,
            'source_dimensions' => ['width' => 1080, 'height' => 1080],
            'original' => ['format' => 'jpg', 'exists' => true],
            'variants' => [
                1080 => ['webp'],
                720 => ['jpg', 'webp'],
            ],
            'total_files' => 3,
        ];
        $framesDir = getWebcamFramesDir($airportId, 0, $ts);
        file_put_contents($framesDir . '/' . $ts . '_manifest.json', json_encode($manifest));

        try {
            $this->assertSame(
                publicApiV1Url('/airports/' . $airportId . '/webcams/0/image', true, ['size' => 720]),
                buildSocialCardImageUrl($airportId, 0)
            );
        } finally {
            @apcu_delete("webcam_variant_manifest:{$airportId}:0:{$ts}");
            $this->cleanupSeededWebcamFixture($airportId);
        }
    }

    /**
     * Test pickSocialCardVariantHeight() - landscape source, cap excludes the largest
     */
    public function testPickSocialCardVariantHeight_LandscapeSource()
    {
        // 1920x1080: the 1080 variant renders 1920 wide (over cap),
        // 720 renders 1280 (under), so 720 is the pick
        $this->assertSame(720, pickSocialCardVariantHeight([1080, 720, 360], 1920, 1080, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - portrait source keeps the largest
     */
    public function testPickSocialCardVariantHeight_PortraitSource()
    {
        // 1080x1920: even the 1080 variant stays 1080 on its long edge
        $this->assertSame(1080, pickSocialCardVariantHeight([1080, 720, 360], 1080, 1920, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - upscaling past the cap is rejected
     */
    public function testPickSocialCardVariantHeight_UpscaleOverCap()
    {
        // 1280x720 source: a 1080 variant would upscale to 1920 wide
        // (over cap), 720 renders 1280 (under)
        $this->assertSame(720, pickSocialCardVariantHeight([1080, 720, 360], 1280, 720, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - ultrawide source falls to the smallest fitting variant
     */
    public function testPickSocialCardVariantHeight_UltrawideSource()
    {
        // 4000x1000: 1080 renders 4320 wide, 720 renders 2880, both over
        // cap; 360 renders 1440 and fits
        $this->assertSame(360, pickSocialCardVariantHeight([1080, 720, 360], 4000, 1000, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - nothing fits, smallest variant wins
     */
    public function testPickSocialCardVariantHeight_NothingFits()
    {
        // 8000x1000: even 360 renders 2880 wide; fall back to the smallest
        $this->assertSame(360, pickSocialCardVariantHeight([1080, 720, 360], 8000, 1000, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - a variant rendering exactly at the cap is excluded
     */
    public function testPickSocialCardVariantHeight_ExactCapExcluded()
    {
        // 1600x900 source: a 900 variant renders 1600 wide, exactly at the
        // cap, so the strict comparison excludes it and 720 (1280 wide) wins.
        $this->assertSame(720, pickSocialCardVariantHeight([900, 720, 360], 1600, 900, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - unknown dimensions take the largest candidate
     */
    public function testPickSocialCardVariantHeight_UnknownDimensions()
    {
        $this->assertSame(1080, pickSocialCardVariantHeight([1080, 720, 360], null, null, 1600));
        // A zero dimension counts as unknown
        $this->assertSame(720, pickSocialCardVariantHeight([360, 720], 1920, 0, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - unsorted and duplicate candidates
     */
    public function testPickSocialCardVariantHeight_UnsortedDuplicates()
    {
        $this->assertSame(720, pickSocialCardVariantHeight([360, 1080, 720, 720], 1920, 1080, 1600));
    }

    /**
     * Test pickSocialCardVariantHeight() - no usable candidates
     */
    public function testPickSocialCardVariantHeight_NoCandidates()
    {
        $this->assertNull(pickSocialCardVariantHeight([], 1920, 1080, 1600));
        $this->assertNull(pickSocialCardVariantHeight(['abc', 0, -5], 1920, 1080, 1600));
    }

    /**
     * Test filterGeneratableVariantHeights() - drops heights above the source
     */
    public function testFilterGeneratableVariantHeights_DropsHeightsAboveSource()
    {
        // The generator rule: a 480p source only ever yields the 360 variant
        $this->assertSame([360], filterGeneratableVariantHeights([1080, 720, 360], 480));
    }

    /**
     * Test filterGeneratableVariantHeights() - boundary height is kept
     */
    public function testFilterGeneratableVariantHeights_KeepsBoundaryHeight()
    {
        // Mirrors the generator's <= comparison: exact matches stay eligible
        $this->assertSame([360], filterGeneratableVariantHeights([1080, 720, 360], 360));
    }

    /**
     * Test filterGeneratableVariantHeights() - tall source keeps everything
     */
    public function testFilterGeneratableVariantHeights_TallSourceKeepsAll()
    {
        $this->assertSame([1080, 720, 360], filterGeneratableVariantHeights([1080, 720, 360], 1080));
    }

    /**
     * Test filterGeneratableVariantHeights() - unknown source keeps candidates
     */
    public function testFilterGeneratableVariantHeights_UnknownSourceKeepsAll()
    {
        $this->assertSame([1080, 720, 360], filterGeneratableVariantHeights([1080, 720, 360], null));
    }

    /**
     * Test filterGeneratableVariantHeights() - nothing eligible yields empty
     */
    public function testFilterGeneratableVariantHeights_NothingEligible()
    {
        $this->assertSame([], filterGeneratableVariantHeights([1080, 720, 360], 200));
    }

    /**
     * Test generatorVariantHeightAsWritten() - ultrawide rename
     */
    public function testGeneratorVariantHeightAsWritten_UltrawideRename()
    {
        // 6000x500 source (12:1): the 360 variant renders 4320 wide, over
        // the generator's 3840 cap, so it is written at 320 instead
        $this->assertSame(320, generatorVariantHeightAsWritten(360, 6000, 500));
    }

    /**
     * Test generatorVariantHeightAsWritten() - under the cap passes through
     */
    public function testGeneratorVariantHeightAsWritten_UnderCapPassesThrough()
    {
        // 3200x720 source (4.44:1): the 720 variant renders 3200 wide,
        // under the cap, so it is written as configured
        $this->assertSame(720, generatorVariantHeightAsWritten(720, 3200, 720));
    }

    /**
     * Test generatorVariantHeightAsWritten() - width exactly at the cap stays
     */
    public function testGeneratorVariantHeightAsWritten_CapBoundary()
    {
        // 5000x1000 source (5:1): 768 renders exactly 3840 wide and lands
        // at 768. 769 renders 3845 and renames to 768. The rename is
        // idempotent at the boundary, so both inputs converge on 768.
        $this->assertSame(768, generatorVariantHeightAsWritten(768, 5000, 1000));
        $this->assertSame(768, generatorVariantHeightAsWritten(769, 5000, 1000));
    }

    /**
     * Test generatorVariantHeightAsWritten() - unknown dimensions pass through
     */
    public function testGeneratorVariantHeightAsWritten_UnknownDimensions()
    {
        $this->assertSame(360, generatorVariantHeightAsWritten(360, null, null));
        $this->assertSame(360, generatorVariantHeightAsWritten(360, 0, 480));
    }

    /**
     * Test generateFaviconTags() - Basic Structure
     */
    public function testGenerateFaviconTags_BasicStructure()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $tags = generateFaviconTags();
        
        // Should contain standard favicon
        $this->assertStringContainsString('rel="icon"', $tags);
        $this->assertStringContainsString('favicon.ico', $tags);
        
        // Should contain manifest (now site.webmanifest)
        $this->assertStringContainsString('rel="manifest"', $tags);
        $this->assertStringContainsString('site.webmanifest', $tags);
        
        // Should contain theme color
        $this->assertStringContainsString('theme-color', $tags);
        $this->assertStringContainsString('#3b82f6', $tags);
    }

    /**
     * Test generateFaviconTags() - All Favicon Sizes
     */
    public function testGenerateFaviconTags_AllFaviconSizes()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $tags = generateFaviconTags();
        
        // Standard favicon sizes (16x16, 32x32)
        $faviconSizes = [16, 32];
        foreach ($faviconSizes as $size) {
            $this->assertStringContainsString('favicon-' . $size . 'x' . $size . '.png', $tags);
            $this->assertStringContainsString('sizes="' . $size . 'x' . $size . '"', $tags);
        }
        
        // Android Chrome icons (192x192, 512x512)
        $this->assertStringContainsString('android-chrome-192x192.png', $tags);
        $this->assertStringContainsString('android-chrome-512x512.png', $tags);
    }

    /**
     * Test generateFaviconTags() - Apple Touch Icons
     */
    public function testGenerateFaviconTags_AppleTouchIcons()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $tags = generateFaviconTags();
        
        // Single apple-touch-icon.png file (no sizes attribute)
        $this->assertStringContainsString('rel="apple-touch-icon"', $tags);
        $this->assertStringContainsString('apple-touch-icon.png', $tags);
    }

    /**
     * Test generateFaviconTags() - Uses Root-Relative URLs
     * 
     * Favicons use root-relative paths (not absolute URLs) so they work
     * in all environments (production, local dev, etc.)
     */
    public function testGenerateFaviconTags_UsesRootRelativeUrls()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $tags = generateFaviconTags();
        
        // Should use root-relative path (works in all environments)
        $this->assertStringContainsString('/public/favicons', $tags);
        // Should NOT contain absolute URL (would break local dev)
        $this->assertStringNotContainsString('https://aviationwx.org/public/favicons', $tags);
        $this->assertStringNotContainsString('aviationwx_favicons', $tags);
    }

    /**
     * Test generateFaviconTags() - Works Without Server Variables
     * 
     * Root-relative paths don't depend on HTTP_HOST or HTTPS
     */
    public function testGenerateFaviconTags_WorksWithoutServerVars()
    {
        // Clear server variables
        unset($_SERVER['HTTPS']);
        unset($_SERVER['HTTP_HOST']);
        
        $tags = generateFaviconTags();
        
        // Should still work with root-relative paths
        $this->assertStringContainsString('/public/favicons', $tags);
        $this->assertStringContainsString('favicon.ico', $tags);
    }

    /**
     * Test getLogoUrl() - Returns Horizontal Logo
     */
    public function testGetLogoUrl_ReturnsHorizontalLogo()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $logoUrl = getLogoUrl();
        
        // Should return a URL
        $this->assertIsString($logoUrl);
        $this->assertStringStartsWith('https://', $logoUrl);
        
        // Should resolve to the horizontal brand logo in the images directory
        $this->assertStringContainsString('/public/images/logo.', $logoUrl);
    }

    /**
     * Test getLogoUrl() - Returns Correct Base URL
     */
    public function testGetLogoUrl_ReturnsCorrectBaseUrl()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $logoUrl = getLogoUrl();
        
        // Should use HTTPS base URL
        $this->assertStringStartsWith('https://aviationwx.org', $logoUrl);
    }

    /**
     * Test getLogoUrl() - Always uses HTTPS Base URL
     * 
     * Site enforces HTTPS via nginx redirect, so all URLs use https://
     */
    public function testGetLogoUrl_AlwaysHttpsBaseUrl()
    {
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $logoUrl = getLogoUrl();
        
        // Always HTTPS - HTTP redirects to HTTPS via nginx (301)
        $this->assertStringStartsWith('https://aviationwx.org', $logoUrl);
    }

    /**
     * Test generateOrganizationSchema() - Uses getLogoUrl()
     */
    public function testGenerateOrganizationSchema_UsesGetLogoUrl()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $schema = generateOrganizationSchema();
        
        // Should have logo key
        $this->assertArrayHasKey('logo', $schema);
        
        // Logo should be a string URL
        $this->assertIsString($schema['logo']);
        
        // Logo should contain base URL
        $this->assertStringContainsString('aviationwx.org', $schema['logo']);
    }

    /**
     * Test generateFaviconTags() - HTML Structure
     */
    public function testGenerateFaviconTags_HtmlStructure()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $tags = generateFaviconTags();
        
        // Should contain proper link tags
        $this->assertStringContainsString('<link', $tags);
        $this->assertStringContainsString('href=', $tags);
        
        // Should contain proper meta tag for theme color
        $this->assertStringContainsString('<meta', $tags);
        $this->assertStringContainsString('name="theme-color"', $tags);
    }

    /**
     * Test generateFaviconTags() - All Required Elements
     */
    public function testGenerateFaviconTags_AllRequiredElements()
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'aviationwx.org';
        
        $tags = generateFaviconTags();
        
        // Count expected elements
        // 1 favicon.ico + 2 favicon sizes (16, 32) + 2 android-chrome icons (192, 512) + 1 apple-touch-icon + 1 manifest + 1 theme color = 8
        $expectedCount = 8;
        
        // Count link and meta tags
        $linkCount = substr_count($tags, '<link');
        $metaCount = substr_count($tags, '<meta');
        
        $this->assertGreaterThanOrEqual($expectedCount, $linkCount + $metaCount);
    }
}

