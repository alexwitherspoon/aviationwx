<?php
/**
 * Unit tests for the AviationWX API federation adapter surface.
 *
 * Pins what remains after the dead fetch() removal (#519): the metadata
 * helpers, buildUrl, and the parseResponse validation paths that do not
 * depend on the WeatherSnapshot rewrite tracked in #520.
 */

use PHPUnit\Framework\TestCase;
use AviationWX\Weather\Adapter\AviationWXAPIAdapter;

class AviationWXAPIAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../lib/weather/adapter/aviationwx-api-v1.php';
    }

    public function testFetch_DeadCodeCleanup_IsAbsent(): void
    {
        $this->assertFalse(
            method_exists(AviationWXAPIAdapter::class, 'fetch'),
            'fetch() was dead code calling three undefined functions; #519 removed it'
        );
    }

    public function testBuildHeaders_DeadCodeCleanup_IsAbsent(): void
    {
        $this->assertFalse(
            method_exists(AviationWXAPIAdapter::class, 'buildHeaders'),
            'buildHeaders() only existed for fetch() and is gone with it'
        );
    }

    public function testBuildUrlReturnsFederatedWeatherEndpoint(): void
    {
        $url = AviationWXAPIAdapter::buildUrl([
            'base_url' => 'https://weather.example.com/',
            'airport_id' => 'KABC',
        ]);

        // The path below does not match any router route today; the mismatch
        // and the rest of the broken parse path are tracked in #520. This
        // test pins current behavior, not the target behavior.
        $this->assertSame('https://weather.example.com/api/v1/weather/KABC', $url);
    }

    public function testBuildUrlRejectsMissingBaseUrl(): void
    {
        $this->assertNull(AviationWXAPIAdapter::buildUrl(['airport_id' => 'KABC']));
    }

    public function testBuildUrlRejectsMissingAirportId(): void
    {
        $this->assertNull(AviationWXAPIAdapter::buildUrl(['base_url' => 'https://weather.example.com']));
    }

    public function testParseResponseRejectsMalformedJson(): void
    {
        $this->assertNull(AviationWXAPIAdapter::parseResponse('not json'));
    }

    public function testParseResponseRejectsUnsuccessfulEnvelope(): void
    {
        $payload = json_encode(['success' => false, 'error' => 'nope']);
        $this->assertNull(AviationWXAPIAdapter::parseResponse($payload));
    }

    public function testMetadataHelpers_Defaults_ReturnExpectedValues(): void
    {
        $this->assertSame('aviationwx_api', AviationWXAPIAdapter::getSourceType());
        $this->assertSame(60, AviationWXAPIAdapter::getTypicalUpdateFrequency());
        $this->assertSame(600, AviationWXAPIAdapter::getMaxAcceptableAge());
        $this->assertContains('temperature', AviationWXAPIAdapter::getFieldsProvided());
        $this->assertTrue(AviationWXAPIAdapter::providesField('temperature'));
        $this->assertFalse(AviationWXAPIAdapter::providesField('not_a_field'));
    }
}
