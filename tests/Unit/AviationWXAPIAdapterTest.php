<?php
/**
 * Unit tests for the AviationWX API federation adapter.
 *
 * Covers buildUrl (must target the route the peer's router actually
 * serves), parseResponse (public API envelope into a WeatherSnapshot),
 * and the metadata helpers. These pin the #520 fix: the adapter used to
 * build a URL that matched no router route, read the wrong envelope key,
 * and crash on construction.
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

        // The public API serves weather at /api/v1/airports/{id}/weather
        // (see api/v1/router.php). A trailing slash on base_url must not
        // produce a double slash.
        $this->assertSame('https://weather.example.com/api/v1/airports/KABC/weather', $url);
    }

    public function testBuildUrlPathMatchesRouterWeatherRoute(): void
    {
        $routerSource = (string) file_get_contents(__DIR__ . '/../../api/v1/router.php');

        // Read the route out of the router itself so this test tracks the
        // real routing table instead of a hardcoded copy. The #520 bug was
        // a URL that matched no route on the peer instance.
        $this->assertStringContainsString(
            "'#^/airports/([a-zA-Z0-9-]+)/weather$#'",
            $routerSource,
            'api/v1/router.php no longer defines the /airports/{id}/weather route'
        );

        $url = AviationWXAPIAdapter::buildUrl([
            'base_url' => 'https://weather.example.com',
            'airport_id' => 'KABC',
        ]);
        $this->assertNotNull($url);

        // The router strips a leading /api/v1 prefix before matching.
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->assertMatchesRegularExpression(
            '#^/api/v1/airports/[a-zA-Z0-9-]+/weather$#',
            $path,
            'built URL path no longer matches the weather route shape'
        );
    }

    public function testBuildUrlRejectsMissingBaseUrl(): void
    {
        $this->assertNull(AviationWXAPIAdapter::buildUrl(['airport_id' => 'KABC']));
    }

    public function testBuildUrlRejectsMissingAirportId(): void
    {
        $this->assertNull(AviationWXAPIAdapter::buildUrl(['base_url' => 'https://weather.example.com']));
    }

    public function testBuildUrlRejectsBaseUrlWithoutHost(): void
    {
        // "///" trims away to nothing and leaves a path-only URL. There
        // is no host to fetch, so fail closed instead of handing
        // UnifiedFetcher a relative URL it cannot request.
        $this->assertNull(AviationWXAPIAdapter::buildUrl([
            'base_url' => '///',
            'airport_id' => 'KABC',
        ]));
    }

    public function testBuildUrlRejectsAirportIdWithInvalidCharacters(): void
    {
        // The route charset is [a-zA-Z0-9-]+; anything else builds a URL
        // that matches no route on the peer instance.
        $this->assertNull(AviationWXAPIAdapter::buildUrl([
            'base_url' => 'https://weather.example.com',
            'airport_id' => 'KABC/../admin',
        ]));
    }

    public function testBuildUrlRejectsAirportIdWithTrailingNewline(): void
    {
        // PHP's $ matches just before a trailing newline, so a config
        // value of "KABC\n" would slip through as "KABC". The /D modifier
        // pins $ to the absolute end of the string.
        $this->assertNull(AviationWXAPIAdapter::buildUrl([
            'base_url' => 'https://weather.example.com',
            'airport_id' => "KABC\n",
        ]));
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

    public function testParseResponseRejectsEnvelopeWithoutWeatherKey(): void
    {
        // The public API promotes the weather object to the top level of a
        // successful envelope; an envelope without it carries nothing.
        $payload = json_encode(['success' => true, 'meta' => ['api_version' => 'v1']]);
        $this->assertNull(AviationWXAPIAdapter::parseResponse($payload));
    }

    public function testParseResponseBuildsSnapshotFromFederatedEnvelope(): void
    {
        $envelope = $this->federatedWeatherEnvelope();
        $expectedObsTime = $this->envelopeObsTime($envelope);

        $snapshot = AviationWXAPIAdapter::parseResponse($envelope, [
            'base_url' => 'https://weather.example.com',
            'airport_id' => 'kabc',
        ]);

        $this->assertNotNull($snapshot, 'a valid fresh envelope must parse');
        $this->assertTrue($snapshot->isValid);
        $this->assertSame('aviationwx_api', $snapshot->source);

        // Units follow the public API contract (getPublicApiWeatherUnits):
        // celsius, knots, inHg, statute miles, feet AGL, inches. The
        // WeatherReading factories carry the units explicitly.
        $this->assertSame(15.5, $snapshot->temperature->value);
        $this->assertSame('C', $snapshot->temperature->unit);
        $this->assertSame($expectedObsTime, $snapshot->temperature->observationTime);

        $this->assertSame(8.2, $snapshot->dewpoint->value);
        $this->assertSame('C', $snapshot->dewpoint->unit);

        $this->assertSame(62.0, $snapshot->humidity->value);
        $this->assertSame('%', $snapshot->humidity->unit);

        $this->assertSame(29.92, $snapshot->pressure->value);
        $this->assertSame('inHg', $snapshot->pressure->unit);

        $this->assertSame(0.02, $snapshot->precipAccum->value);
        $this->assertSame('in', $snapshot->precipAccum->unit);

        // Wind: speed and gust in knots, direction in true-north degrees.
        // WindGroup::from casts speed/gust to float; degrees() keeps ints.
        $this->assertSame(12.0, $snapshot->wind->speed->value);
        $this->assertSame('kt', $snapshot->wind->speed->unit);
        $this->assertSame(270, $snapshot->wind->direction->value);
        $this->assertSame('deg', $snapshot->wind->direction->unit);
        $this->assertSame(18.0, $snapshot->wind->gust->value);
        $this->assertSame('kt', $snapshot->wind->gust->unit);
        $this->assertTrue($snapshot->hasCompleteWind());

        $this->assertSame(10.0, $snapshot->visibility->value);
        $this->assertSame('SM', $snapshot->visibility->unit);
        $this->assertTrue($snapshot->visibility->greaterThan);

        $this->assertSame(2500.0, $snapshot->ceiling->value);
        $this->assertSame('ft', $snapshot->ceiling->unit);

        $this->assertSame('BKN', $snapshot->cloudCover->value);
        $this->assertSame('text', $snapshot->cloudCover->unit);

        // The federated payload carries no raw METAR; completeness flags
        // are METAR-pipeline-only and stay null for this source.
        $this->assertNull($snapshot->rawMetar);
        $this->assertNull($snapshot->metarFieldCompleteness);

        // Attribution uses the configured airport id, uppercased.
        $this->assertSame('KABC', $snapshot->stationId);
    }

    public function testParseResponseRejectsStaleObservation(): void
    {
        // getMaxAcceptableAge() is 600s; 601s old must be rejected rather
        // than served as fresh federated data.
        $envelope = $this->federatedWeatherEnvelope([
            'observation_time' => gmdate('c', time() - 601),
        ]);
        $this->assertNull(AviationWXAPIAdapter::parseResponse($envelope));
    }

    public function testParseResponseRejectsWeatherWithNoCoreData(): void
    {
        // Envelope is valid but carries neither temperature nor wind:
        // nothing for the aggregator to merge, so fail closed rather than
        // mark the source healthy on empty data.
        $envelope = $this->federatedWeatherEnvelope([
            'temperature' => null,
            'wind_speed' => null,
            'wind_direction' => ['true_north' => null, 'magnetic_north' => null, 'variable' => false],
            'gust_speed' => null,
        ]);
        $this->assertNull(AviationWXAPIAdapter::parseResponse($envelope));
    }

    public function testParseResponseHandlesVariableWindDirection(): void
    {
        // VRB: the API nulls both heading fields and sets variable=true.
        // Speed is still useful; direction must stay null.
        $envelope = $this->federatedWeatherEnvelope([
            'wind_direction' => ['true_north' => null, 'magnetic_north' => null, 'variable' => true],
        ]);
        $snapshot = AviationWXAPIAdapter::parseResponse($envelope);

        $this->assertNotNull($snapshot);
        $this->assertTrue($snapshot->temperature->hasValue());
        $this->assertTrue($snapshot->wind->speed->hasValue());
        $this->assertFalse($snapshot->wind->direction->hasValue());
    }

    public function testParseResponseNeverThrowsOnUnexpectedShapes(): void
    {
        // UnifiedFetcher has no try/catch; a thrown Error kills the worker.
        // Every malformed shape below must come back as null or a partial
        // snapshot, never an exception.

        // weather is a string, not an object.
        $this->assertNull(AviationWXAPIAdapter::parseResponse(
            json_encode(['success' => true, 'weather' => 'not-an-object'])
        ));

        // observation_time unparseable or missing: fail closed instead of
        // treating the data as fresh.
        $this->assertNull(AviationWXAPIAdapter::parseResponse(
            $this->federatedWeatherEnvelope(['observation_time' => 'not-a-date'])
        ));
        $this->assertNull(AviationWXAPIAdapter::parseResponse(
            $this->federatedWeatherEnvelope(['observation_time' => null])
        ));

        // wind_direction is a scalar where an object is expected: the
        // direction drops out, the rest of the snapshot still parses.
        $snapshot = AviationWXAPIAdapter::parseResponse(
            $this->federatedWeatherEnvelope(['wind_direction' => 'VRB'])
        );
        $this->assertNotNull($snapshot);
        $this->assertFalse($snapshot->wind->direction->hasValue());
        $this->assertTrue($snapshot->wind->speed->hasValue());
    }

    public function testParseResponseRejectsNonFiniteNumericValues(): void
    {
        // json_encode cannot emit INF, so the payload carries the 1e999
        // literal that json_decode parses to INF. The is_finite guard in
        // numericOrNull rejects it; wind still carries the snapshot.
        $envelope = str_replace(
            '"temperature":15.5',
            '"temperature":1e999',
            $this->federatedWeatherEnvelope()
        );
        $snapshot = AviationWXAPIAdapter::parseResponse($envelope);

        $this->assertNotNull($snapshot, 'a non-finite temperature must not sink the whole snapshot');
        $this->assertFalse($snapshot->temperature->hasValue());
        $this->assertTrue($snapshot->wind->speed->hasValue());
    }

    public function testParseResponseAcceptsNumericStrings(): void
    {
        // Some peers serialize numbers as strings. is_numeric accepts
        // them and the WeatherReading factories take ?float, so "15.5"
        // has to land as a float reading instead of being dropped.
        $envelope = str_replace(
            '"temperature":15.5',
            '"temperature":"15.5"',
            $this->federatedWeatherEnvelope()
        );
        $snapshot = AviationWXAPIAdapter::parseResponse($envelope);

        $this->assertNotNull($snapshot);
        $this->assertTrue($snapshot->temperature->hasValue());
        $this->assertSame(15.5, $snapshot->temperature->value);
    }

    public function testMetadataHelpers_Defaults_ReturnExpectedValues(): void
    {
        $this->assertSame('aviationwx_api', AviationWXAPIAdapter::getSourceType());
        $this->assertSame(60, AviationWXAPIAdapter::getTypicalUpdateFrequency());
        $this->assertSame(600, AviationWXAPIAdapter::getMaxAcceptableAge());
        $this->assertContains('temperature', AviationWXAPIAdapter::getFieldsProvided());
        $this->assertTrue(AviationWXAPIAdapter::providesField('temperature'));
        $this->assertFalse(AviationWXAPIAdapter::providesField('not_a_field'));

        // The federated payload has no AQI, UV, solar, or raw METAR; the
        // list must only promise fields parseResponse actually maps.
        $this->assertNotContains('aqi', AviationWXAPIAdapter::getFieldsProvided());
        $this->assertNotContains('metar_raw', AviationWXAPIAdapter::getFieldsProvided());
    }

    /**
     * A public API weather envelope shaped like formatWeatherResponse()
     * emits on aviationwx.org: success/meta envelope, weather object with
     * the units the public API documents (celsius, knots, inHg, statute
     * miles, feet AGL, inches).
     *
     * @param array $weatherOverrides Keys to replace in the weather object
     */
    private function federatedWeatherEnvelope(array $weatherOverrides = []): string
    {
        $now = time();
        $weather = array_merge([
            'flight_category' => 'VFR',
            'temperature' => 15.5,
            'temperature_f' => 59.9,
            'dewpoint' => 8.2,
            'dewpoint_f' => 46.8,
            'dewpoint_spread' => 7.3,
            'humidity' => 62,
            'wind_speed' => 12,
            'wind_direction' => ['true_north' => 270, 'magnetic_north' => 265, 'variable' => false],
            'gust_speed' => 18,
            'gust_factor' => 6,
            'pressure' => 29.92,
            'visibility' => 10,
            'visibility_greater_than' => true,
            'ceiling' => 2500,
            'cloud_cover' => 'BKN',
            'precip_accum' => 0.02,
            'density_altitude' => 1200,
            'pressure_altitude' => 1150,
            'sunrise' => '11:42',
            'sunset' => '22:15',
            'daily' => [],
            'observation_time' => gmdate('c', $now - 120),
            'last_updated' => gmdate('c', $now - 60),
            'last_hour_wind' => null,
            '_field_obs_time_map' => [],
            'metar_visibility_reported' => null,
            'metar_ceiling_reported' => null,
        ], $weatherOverrides);

        return json_encode([
            'success' => true,
            'meta' => ['api_version' => 'v1', 'request_time' => gmdate('c')],
            'weather' => $weather,
        ]);
    }

    /**
     * The observation timestamp the envelope carries, as a unix ts, so
     * assertions track the payload instead of a hardcoded value.
     */
    private function envelopeObsTime(string $envelope): int
    {
        $decoded = json_decode($envelope, true);
        return (int) strtotime((string) $decoded['weather']['observation_time']);
    }
}
