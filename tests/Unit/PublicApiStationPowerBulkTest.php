<?php
/**
 * Unit tests for GET /v1/station-power/bulk selection and payload construction.
 *
 * Covers the all-airports mode (off-grid filter, listed only), the explicit
 * mode's indistinguishable 404-style errors, the maintenance default, the
 * airports parse and cap, the null-when-missing payload convention, and the
 * leak rule: a seeded ring's installation_id never reaches the payload.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../api/v1/station-power-bulk.php';

class PublicApiStationPowerBulkTest extends TestCase
{
    private function fixtureConfig(): array
    {
        return json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/airports.json.test'),
            true
        );
    }

    private function seedStationPowerRing(string $airportId, array $ring): void
    {
        $path = getStationPowerHistoryCachePath($airportId);
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode($ring));
    }

    private function removeStationPowerRing(string $airportId): void
    {
        @unlink(getStationPowerHistoryCachePath($airportId));
    }

    /**
     * A ring record in the shape the VRM provider writes, with a fake
     * installation_id that must never leak into a public payload.
     *
     * Stat values avoid whole-number floats: PHP's json_encode writes 24.0
     * as "24", so a ring round trip can hand the formatter ints. The
     * formatter passes numbers through as they come, and the tests pin the
     * exact types that survive the round trip.
     */
    private function seededRing(int $bucketTs): array
    {
        return [
            'airport_id' => 'spfx',
            'provider' => 'vrm',
            'installation_id' => 99901,
            'updated_at' => $bucketTs + 60,
            'retention_hours' => 24,
            'buckets' => [
                (string) $bucketTs => [
                    'ts' => $bucketTs,
                    'bv' => ['avg' => 25.5, 'min' => 24.5, 'max' => 26.5],
                    'bs' => ['avg' => 80.5, 'min' => 70.5, 'max' => 90.5],
                    'bp' => null,
                    'pvp' => ['avg' => 300.5, 'min' => 0.5, 'max' => 600.5],
                    'pc' => ['avg' => 150.5, 'min' => 0.5, 'max' => 300.5],
                    'pb' => null,
                    'consumption' => ['avg' => 120.5, 'min' => 100.5, 'max' => 150.5],
                    'solar_yield' => ['avg' => 280.5, 'min' => 0.5, 'max' => 550.5],
                    'relay' => ['avg' => 1.0, 'min' => 0.0, 'max' => 1.0],
                ],
            ],
        ];
    }

    public function testResolveStationPowerBulkCandidates_AllMode_OnlyOffGridListedAirports(): void
    {
        $errors = [];
        $candidates = resolveStationPowerBulkCandidates($this->fixtureConfig(), false, null, $errors);

        // spfx is the fixture's only airport with limited availability and a
        // configured station power provider.
        $this->assertSame(['spfx'], array_keys($candidates));
        $this->assertSame([], $errors, 'Non-qualifying airports are silently skipped, not errors');
    }

    public function testResolveStationPowerBulkCandidates_AllMode_ExcludesUnlistedDisabledAndOnGrid(): void
    {
        $errors = [];
        $candidates = resolveStationPowerBulkCandidates($this->fixtureConfig(), false, null, $errors);

        foreach (['kspb', 'kaoc', 'cyav', '03s', 'gic'] as $onGrid) {
            $this->assertArrayNotHasKey($onGrid, $candidates, "$onGrid is on-grid: no station power");
        }
        $this->assertArrayNotHasKey('test', $candidates, 'Unlisted airports stay out of the all mode');
        $this->assertArrayNotHasKey('wcfx', $candidates, 'Unlisted airports stay out of the all mode');
        $this->assertArrayNotHasKey('ksea', $candidates, 'Disabled airports stay out');
        $this->assertArrayNotHasKey('pdx', $candidates, 'Maintenance airports are excluded by default');
    }

    public function testResolveStationPowerBulkCandidates_AllMode_MaintenanceOptInDoesNotPullOnGrid(): void
    {
        $config = $this->fixtureConfig();
        // The fixture's maintenance airport (pdx) is on-grid, so maintenance
        // opt-in must not resurrect it. Drive the maintenance gate with a
        // qualifying airport cloned into maintenance instead.
        $config['airports']['spfx']['maintenance'] = true;

        $errors = [];
        $without = resolveStationPowerBulkCandidates($config, false, null, $errors);
        $this->assertSame([], $without, 'A qualifying maintenance airport is excluded by default');

        $errors2 = [];
        $with = resolveStationPowerBulkCandidates($config, true, null, $errors2);
        $this->assertArrayHasKey('spfx', $with, 'maintenance=true includes a qualifying airport');
        $this->assertArrayNotHasKey('pdx', $with, 'Opt-in does not pull in on-grid airports');
    }

    public function testResolveStationPowerBulkCandidates_Explicit_ValidatesAndDedupes(): void
    {
        $errors = [];
        $candidates = resolveStationPowerBulkCandidates(
            $this->fixtureConfig(),
            false,
            ['spfx', 'SPFX', 'nope', 'bad!'],
            $errors
        );

        $this->assertArrayHasKey('spfx', $candidates);
        $this->assertCount(1, $candidates, 'Duplicate and case-variant ids resolve to one candidate');
        $this->assertArrayHasKey('nope', $errors, 'Unknown but well-formed id is reported as not found');
        $this->assertArrayHasKey('bad!', $errors, 'Malformed id is reported as invalid');
        $this->assertSame('Invalid airport ID format', $errors['bad!']);
    }

    public function testResolveStationPowerBulkCandidates_Explicit_OffGridErrorsAreIndistinguishable(): void
    {
        // On-grid, disabled, unlisted, and maintenance-excluded ids all get
        // the same 'Airport not found' message: errors must not reveal which
        // sites run station power.
        $errors = [];
        resolveStationPowerBulkCandidates($this->fixtureConfig(), false, ['kspb', 'ksea', 'test', 'pdx'], $errors);

        foreach (['kspb', 'ksea', 'test', 'pdx'] as $id) {
            $this->assertArrayHasKey($id, $errors, "$id should be reported");
            $this->assertSame('Airport not found', $errors[$id]);
        }

        // Maintenance opt-in does not change the message for an on-grid id.
        $errors2 = [];
        resolveStationPowerBulkCandidates($this->fixtureConfig(), true, ['pdx'], $errors2);
        $this->assertSame('Airport not found', $errors2['pdx']);
    }

    public function testParseStationPowerBulkAirportList_OmittedIsEmptyAllMode(): void
    {
        foreach ([null, '', '   ', ['array']] as $input) {
            $result = parseStationPowerBulkAirportList($input, 10);
            $this->assertTrue($result['ok'], var_export($input, true));
            $this->assertNull($result['ids'], var_export($input, true));
        }
    }

    public function testParseStationPowerBulkAirportList_TrimsAndDropsEmpties(): void
    {
        $result = parseStationPowerBulkAirportList('spfx, 03s ,, kspb', 10);

        $this->assertTrue($result['ok']);
        $this->assertSame(['spfx', '03s', 'kspb'], $result['ids']);
    }

    public function testParseStationPowerBulkAirportList_AllEmptiesRejected(): void
    {
        $result = parseStationPowerBulkAirportList(',,,', 10);

        $this->assertFalse($result['ok']);
        $this->assertSame('No valid airport IDs provided', $result['error']);
    }

    public function testParseStationPowerBulkAirportList_CapIsEnforced(): void
    {
        $atCap = parseStationPowerBulkAirportList('a,b', 2);
        $this->assertTrue($atCap['ok']);
        $this->assertCount(2, $atCap['ids']);

        $overCap = parseStationPowerBulkAirportList('a,b,c', 2);
        $this->assertFalse($overCap['ok']);
        $this->assertSame('Too many airports requested. Maximum is 2', $overCap['error']);
    }

    public function testBuildStationPowerBulkPayload_AbsentRingFileIsNull(): void
    {
        $errors = [];
        $candidates = resolveStationPowerBulkCandidates($this->fixtureConfig(), false, null, $errors);
        $this->removeStationPowerRing('spfx');

        try {
            [$data, $returned] = buildStationPowerBulkPayload($candidates, 0, time());

            $this->assertNull($data['spfx'], 'No ring file is a null row, not an omission');
            $this->assertSame(0, $returned);
        } finally {
            $this->removeStationPowerRing('spfx');
        }
    }

    public function testBuildStationPowerBulkPayload_SeededRingShapesEntryWithoutLeakingInstallationId(): void
    {
        $bucketTs = 1734999300; // grid-aligned
        $this->seedStationPowerRing('spfx', $this->seededRing($bucketTs));

        try {
            [$data, $returned] = buildStationPowerBulkPayload(['spfx' => ['enabled' => true]], $bucketTs, $bucketTs);

            $entry = $data['spfx'];
            $this->assertIsArray($entry);
            $this->assertSame(1, $returned);
            $this->assertSame('vrm', $entry['provider']);
            $this->assertSame(1, $entry['observation_count']);
            $this->assertSame(gmdate('c', $bucketTs), $entry['start_time']);
            $this->assertSame(gmdate('c', $bucketTs), $entry['end_time']);

            $observation = $entry['observations'][0];
            $this->assertSame($bucketTs, $observation['timestamp']);
            $this->assertSame(['avg' => 25.5, 'min' => 24.5, 'max' => 26.5], $observation['voltage']);
            $this->assertSame(['avg' => 300.5, 'min' => 0.5, 'max' => 600.5], $observation['solar_power']);
            $this->assertSame(['avg' => 150.5, 'min' => 0.5, 'max' => 300.5], $observation['vendor']['vrm']['pc']);
            $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $observation['vendor']['vrm']['pb']);

            // The seeded ring carries a fake installation_id. It must not
            // reach the serialized payload in any form.
            $json = (string) json_encode($data);
            $this->assertStringNotContainsString('99901', $json);
            $this->assertStringNotContainsString('installation_id', $json);
        } finally {
            $this->removeStationPowerRing('spfx');
        }
    }

    public function testBuildStationPowerBulkPayload_WindowExcludingBucketsYieldsZeroCount(): void
    {
        $bucketTs = 1734999300;
        $this->seedStationPowerRing('spfx', $this->seededRing($bucketTs));

        try {
            // Window after the only bucket: the ring file exists, so the
            // entry is present with observation_count 0, never null.
            [$data, $returned] = buildStationPowerBulkPayload(['spfx' => ['enabled' => true]], $bucketTs + 900, $bucketTs + 1800);

            $this->assertIsArray($data['spfx']);
            $this->assertSame(1, $returned);
            $this->assertSame(0, $data['spfx']['observation_count']);
            $this->assertSame([], $data['spfx']['observations']);
        } finally {
            $this->removeStationPowerRing('spfx');
        }
    }

    public function testBuildStationPowerBulkPayload_CorruptRingFileDegradesToEmptyEntry(): void
    {
        $path = getStationPowerHistoryCachePath('spfx');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'not-json{');

        try {
            [$data, $returned] = buildStationPowerBulkPayload(['spfx' => ['enabled' => true]], 0, time());

            // A corrupt file degrades through loadStationPowerHistory()'s
            // default shape: present entry, null provider, no buckets.
            $this->assertIsArray($data['spfx']);
            $this->assertSame(1, $returned);
            $this->assertNull($data['spfx']['provider']);
            $this->assertSame(0, $data['spfx']['observation_count']);
        } finally {
            $this->removeStationPowerRing('spfx');
        }
    }

    public function testOpenApiStationPowerBulk_IsCatalogPathWithoutOperator(): void
    {
        $spec = json_decode(
            (string) file_get_contents(__DIR__ . '/../../api/docs/openapi.json'),
            true
        );
        $this->assertIsArray($spec);

        $path = $spec['paths']['/station-power/bulk']['get'] ?? null;
        $this->assertIsArray($path);
        $this->assertSame(['Station Power'], $path['tags']);

        $names = [];
        foreach ($path['parameters'] ?? [] as $param) {
            if (isset($param['name'])) {
                $names[] = $param['name'];
            }
            if (isset($param['$ref'])) {
                $this->assertNotSame(
                    '#/components/parameters/Operator',
                    $param['$ref'],
                    'Station power bulk has no operator filter'
                );
            }
        }
        $this->assertSame(['airports', 'maintenance', 'start', 'end'], $names);

        $single = $spec['paths']['/airports/{id}/station-power/history']['get'] ?? null;
        $this->assertIsArray($single, 'Single-site path is present too');
        $this->assertSame(['Station Power'], $single['tags']);

        $observation = $spec['components']['schemas']['StationPowerObservation']['properties'] ?? [];
        foreach (['voltage', 'state_of_charge', 'battery_power', 'solar_power', 'solar_generation', 'load_power', 'vendor'] as $field) {
            $this->assertArrayHasKey($field, $observation);
        }
    }

    public function testRouterRoutesStationPowerPathsToTheRightHandlers(): void
    {
        // Source-reading check: the route table's first-match order must send
        // the station power paths to the new handlers without shadowing the
        // weather routes.
        $source = (string) file_get_contents(__DIR__ . '/../../api/v1/router.php');
        // The caret is escaped: an unescaped ^ is a PCRE anchor wherever it
        // sits in the pattern, and every route literal contains #^.
        preg_match_all(
            "/'#\^(.*?)\\$#'\s*=>\s*\['file'\s*=>\s*'([^']+)',\s*'handler'\s*=>\s*'([^']+)'\]/",
            $source,
            $matches,
            PREG_SET_ORDER
        );

        $routes = [];
        foreach ($matches as $match) {
            $routes[] = ['#^' . $match[1] . '$#', $match[2], $match[3]];
        }
        $this->assertNotEmpty($routes);

        $dispatch = static function (array $routes, string $path): ?array {
            foreach ($routes as [$pattern, $file, $handler]) {
                if (preg_match($pattern, $path)) {
                    return [$file, $handler];
                }
            }
            return null;
        };

        $this->assertSame(
            ['station-power-history.php', 'handleGetStationPowerHistory'],
            $dispatch($routes, '/airports/spfx/station-power/history')
        );
        $this->assertSame(
            ['station-power-bulk.php', 'handleGetStationPowerBulk'],
            $dispatch($routes, '/station-power/bulk')
        );
        $this->assertSame(
            ['weather-history.php', 'handleGetWeatherHistory'],
            $dispatch($routes, '/airports/spfx/weather/history'),
            'Weather history must not be shadowed'
        );
        $this->assertSame(
            ['weather-bulk.php', 'handleGetWeatherBulk'],
            $dispatch($routes, '/weather/bulk'),
            'Weather bulk must not be shadowed'
        );
    }
}