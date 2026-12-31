<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/runway-fusion.php';
require_once __DIR__ . '/../../lib/runway-display.php';
require_once __DIR__ . '/../Helpers/LoadsNasrAptFixtureCacheTrait.php';
require_once __DIR__ . '/../Helpers/HidesFileAsideTrait.php';

/**
 * Read-path consumption of the fused artifact: list and compass go
 * fused-first with a staleness gate that falls back to the live resolver.
 *
 * The artifact is written to the real (gitignored) cache path with input
 * stamps matched to the on-disk fixtures; the gate itself is stat-only.
 */
class RunwayFusionReadPathTest extends TestCase
{
    use LoadsNasrAptFixtureCacheTrait;
    use HidesFileAsideTrait;

    protected bool $createdNasrDir = false;

    protected ?string $hiddenNasrFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadNasrAptFixtureCache();
        resetRunwayFusionArtifactMemo();
        $this->removeArtifact();
        // Preserve a developer's existing NASR cache: some tests touch the
        // file to move its mtime, and teardown deletes only what the test
        // created.
        $this->hiddenNasrFile = $this->hideFileIfPresent(CACHE_NASR_APT_DATA_FILE);
    }

    protected function tearDown(): void
    {
        $this->removeArtifact();
        resetRunwayFusionArtifactMemo();
        $this->removeNasrFileIfCreated();
        $this->restoreHiddenFile($this->hiddenNasrFile);
        $this->hiddenNasrFile = null;
        $this->tearDownNasrAptFixtureCache();
        parent::tearDown();
    }

    public function testList_FreshArtifact_UnionsInventoryWithNasrSourceLine(): void
    {
        $this->writeArtifact([
            '42b' => $this->goodspeedFusedEntry(),
        ]);

        $display = getRunwayDisplayForAirport($this->goodspeedAirport(), '42b');

        $this->assertIsArray($display);
        $this->assertSame('nasr', $display['runway_source']);
        $this->assertSame('FAA NASR', $display['source_reference']);
        $this->assertSame('2026-10-01', $display['effective_date']);

        $byId = [];
        foreach ($display['runways'] as $row) {
            $byId[$row['rwy_id']] = $row;
        }
        $this->assertCount(2, $byId);
        $this->assertFalse($byId['14/32']['is_water']);
        $this->assertTrue($byId['16W/34W']['is_water']);
        $this->assertFalse($byId['16W/34W']['closed']);
    }

    public function testList_FreshArtifact_IncludesOaOnlyPairThatLiveNasrLacks(): void
    {
        // Live NASR for 03S has one strip; the fused artifact adds an
        // OurAirports-only pair. Fresh artifact: both rows. Expired artifact:
        // the live resolver's closed-world inventory (one row).
        setNasrAptCacheForTesting($this->stripFieldNasrPayload());

        $this->writeArtifact([
            '03s' => $this->stripFieldFusedEntry(),
        ]);
        $fresh = getRunwayDisplayForAirport($this->stripFieldAirport(), '03s');
        $this->assertIsArray($fresh);
        $this->assertCount(2, $fresh['runways']);
        // Airport-level line stays the official source; the row-level
        // provenance marks the OA-only pair.
        $this->assertSame('nasr', $fresh['runway_source']);
        $rowSource = [];
        foreach ($fresh['runways'] as $row) {
            $rowSource[$row['rwy_id']] = $row['row_source'];
        }
        $this->assertSame('nasr', $rowSource['16/34']);
        $this->assertSame('ourairports', $rowSource['17W/35W']);

        // Expire the artifact: the gate fails, the live resolver takes over.
        $artifact = $this->readArtifact();
        $artifact['built_at'] = time() - RUNWAY_FUSION_MAX_AGE - 10;
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, json_encode($artifact));
        resetRunwayFusionArtifactMemo();

        $stale = getRunwayDisplayForAirport($this->stripFieldAirport(), '03s');
        $this->assertIsArray($stale);
        $this->assertCount(1, $stale['runways']);
    }

    public function testList_MissingArtifact_UsesLiveResolver(): void
    {
        setNasrAptCacheForTesting($this->stripFieldNasrPayload());

        $display = getRunwayDisplayForAirport($this->stripFieldAirport(), '03s');

        $this->assertIsArray($display);
        $this->assertSame('nasr', $display['runway_source']);
        $this->assertCount(1, $display['runways']);
    }

    public function testList_FreshArtifact_OaOnlyInventory_ReadsAsOurAirports(): void
    {
        // No official rows for this airport: the union is the OurAirports
        // pair alone, and the payload carries the community source line.
        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '16W/34W',
                        'source' => 'ourairports',
                        'effective_date' => null,
                        'is_water' => true,
                        'closed' => false,
                        'field_sources' => ['length_ft' => 'ourairports'],
                        'nasr' => null,
                        'oa' => [
                            'rwy_id' => '16W/34W',
                            'length_ft' => 4500,
                            'width_ft' => 1000,
                            'surface' => 'WATER',
                            'lighted' => false,
                            'closed' => false,
                            'ends' => [
                                ['end_id' => '16W'],
                                ['end_id' => '34W'],
                            ],
                        ],
                        'config' => null,
                    ],
                ],
                'segments' => [],
                'calm_wind' => null,
            ],
        ]);

        $display = getRunwayDisplayForAirport($this->goodspeedAirport(), '42b');

        $this->assertIsArray($display);
        $this->assertSame('ourairports', $display['runway_source']);
        $this->assertSame('OurAirports', $display['source_reference']);
        $this->assertNull($display['effective_date']);
        $this->assertCount(1, $display['runways']);
        $this->assertTrue($display['runways'][0]['is_water']);
        $this->assertSame('ourairports', $display['runways'][0]['row_source']);
    }

    public function testList_FreshArtifact_NotamClosureStillApplies(): void
    {
        $this->writeArtifact([
            '42b' => $this->goodspeedFusedEntry(),
        ]);

        $display = getRunwayDisplayForAirport($this->goodspeedAirport(), '42b', [
            'notam_closures' => [
                'aerodrome_closed' => false,
                'closed_pair_designators' => ['14/32'],
                'closed_end_idents' => [],
            ],
        ]);

        $this->assertIsArray($display);
        $byId = [];
        foreach ($display['runways'] as $row) {
            $byId[$row['rwy_id']] = $row;
        }
        $this->assertTrue($byId['14/32']['closed']);
        $this->assertFalse($byId['16W/34W']['closed']);
    }

    public function testList_ConfigRowWinsWaterPair_KeepsNasrWidthSurfaceAndWater(): void
    {
        // Operator length override on a water strip: the config row wins the
        // pair, but its default ASPH surface and missing width must not mask
        // the NASR water row.
        $airport = $this->goodspeedAirport();
        $airport['runway_length_ft'] = 4400;
        $airport['runways'] = [
            ['name' => '16W/34W', 'heading_1' => 160, 'heading_2' => 340],
        ];

        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '16W/34W',
                        'source' => 'config',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => [
                            'length_ft' => 'config',
                            'width_ft' => 'nasr',
                            'surface' => 'nasr',
                        ],
                        'nasr' => [
                            'rwy_id' => '16W/34W',
                            'length_ft' => 4500,
                            'width_ft' => 1000,
                            'surface' => 'WATER',
                            'condition' => 'GOOD',
                            'lights_code' => null,
                            'ends' => [
                                ['end_id' => '16W', 'true_alignment' => null],
                                ['end_id' => '34W', 'true_alignment' => null],
                            ],
                        ],
                        'oa' => null,
                        'config' => [
                            'rwy_id' => '16W/34W',
                            'length_ft' => 4400,
                            'surface' => 'ASPH',
                            'ends' => [],
                        ],
                    ],
                ],
                'segments' => [],
                'calm_wind' => null,
            ],
        ]);

        $display = getRunwayDisplayForAirport($airport, '42b');

        $this->assertIsArray($display);
        $this->assertCount(1, $display['runways']);
        $row = $display['runways'][0];
        $this->assertSame('16W/34W', $row['rwy_id']);
        $this->assertSame(4400, $row['length_ft']);
        $this->assertSame(1000, $row['width_ft']);
        $this->assertSame('Water', $row['surface']);
        $this->assertTrue($row['is_water']);
        $this->assertFalse($row['closed']);
        // The artifact's per-field provenance rides through the formatter.
        $this->assertSame('config', $row['field_sources']['length_ft']);
        $this->assertSame('nasr', $row['field_sources']['width_ft']);
        $this->assertSame('nasr', $row['field_sources']['surface']);
    }

    public function testList_ConfigRowWinsClosedNasrPair_StaysClosed(): void
    {
        // NASR closure survives an operator length override: the config row
        // carries no condition, so the effective row keeps NASR's.
        $airport = $this->goodspeedAirport();
        $airport['runway_length_ft'] = 2200;
        $airport['runways'] = [
            ['name' => '14/32', 'heading_1' => 140, 'heading_2' => 320],
        ];

        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '14/32',
                        'source' => 'config',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => ['length_ft' => 'config'],
                        'nasr' => [
                            'rwy_id' => '14/32',
                            'length_ft' => 2120,
                            'width_ft' => 50,
                            'surface' => 'ASPH',
                            'condition' => 'CLOSED',
                            'lights_code' => 'LOW',
                            'ends' => [
                                ['end_id' => '14', 'true_alignment' => null],
                                ['end_id' => '32', 'true_alignment' => null],
                            ],
                        ],
                        'oa' => null,
                        'config' => [
                            'rwy_id' => '14/32',
                            'length_ft' => 2200,
                            'surface' => 'ASPH',
                            'ends' => [],
                        ],
                    ],
                ],
                'segments' => [],
                'calm_wind' => null,
            ],
        ]);

        $display = getRunwayDisplayForAirport($airport, '42b');

        $this->assertIsArray($display);
        $row = $display['runways'][0];
        $this->assertSame(2200, $row['length_ft']);
        $this->assertSame(50, $row['width_ft']);
        $this->assertTrue($row['closed']);
    }

    public function testList_ConfigRowRenamesPair_NotamPairClosureClosesThroughSourceAlias(): void
    {
        // The NOTAM references the published lettered designator (18L/36R),
        // but the operator's config row renamed the pair to 18/36. The fused
        // list must close the row the way the live NASR path does.
        $airport = $this->goodspeedAirport();
        $airport['runway_length_ft'] = 5000;
        $airport['runways'] = [
            ['name' => '18/36', 'heading_1' => 180, 'heading_2' => 360],
        ];

        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '18/36',
                        'source' => 'config',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => ['length_ft' => 'config'],
                        'nasr' => [
                            'rwy_id' => '18L/36R',
                            'length_ft' => 4800,
                            'width_ft' => 100,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => 'LOW',
                            'ends' => [
                                ['end_id' => '18L', 'true_alignment' => null],
                                ['end_id' => '36R', 'true_alignment' => null],
                            ],
                        ],
                        'oa' => null,
                        'config' => [
                            'rwy_id' => '18/36',
                            'length_ft' => 5000,
                            'surface' => 'ASPH',
                            'ends' => [],
                        ],
                    ],
                ],
                'segments' => [],
                'calm_wind' => null,
            ],
        ]);

        $display = getRunwayDisplayForAirport($airport, '42b', [
            'notam_closures' => [
                'aerodrome_closed' => false,
                'closed_pair_designators' => ['18L/36R'],
                'closed_end_idents' => [],
            ],
        ]);

        $this->assertIsArray($display);
        $this->assertCount(1, $display['runways']);
        $row = $display['runways'][0];
        $this->assertSame('18/36', $row['rwy_id']);
        $this->assertTrue($row['closed']);
    }

    public function testList_ConfigRowSuppliesBareEnds_SingleEndClosuresCloseThroughSourceAlias(): void
    {
        // The operator supplied bare ends (18/36) for a published 18L/36R
        // pair, and two single-end NOTAM closures reference the published
        // idents. Every published end is closed, so the fused row must
        // close the way the live NASR path does.
        $airport = $this->goodspeedAirport();
        $airport['runway_length_ft'] = 5000;
        $airport['runways'] = [
            ['name' => '18/36', 'heading_1' => 180, 'heading_2' => 360],
        ];

        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '18/36',
                        'source' => 'config',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => ['length_ft' => 'config'],
                        'nasr' => [
                            'rwy_id' => '18L/36R',
                            'length_ft' => 4800,
                            'width_ft' => 100,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => 'LOW',
                            'ends' => [
                                ['end_id' => '18L', 'true_alignment' => null],
                                ['end_id' => '36R', 'true_alignment' => null],
                            ],
                        ],
                        'oa' => null,
                        'config' => [
                            'rwy_id' => '18/36',
                            'length_ft' => 5000,
                            'surface' => 'ASPH',
                            'ends' => [
                                ['end_id' => '18', 'displaced_thr_len' => 100],
                                ['end_id' => '36', 'tkof_dist_avbl' => 200],
                            ],
                        ],
                    ],
                ],
                'segments' => [],
                'calm_wind' => null,
            ],
        ]);

        $display = getRunwayDisplayForAirport($airport, '42b', [
            'notam_closures' => [
                'aerodrome_closed' => false,
                'closed_pair_designators' => [],
                'closed_end_idents' => ['18L', '36R'],
            ],
        ]);

        $this->assertIsArray($display);
        $this->assertCount(1, $display['runways']);
        $row = $display['runways'][0];
        $this->assertSame('18/36', $row['rwy_id']);
        $this->assertTrue($row['closed']);
    }

    public function testList_ConfigRowWinsPair_ExplicitSurfaceOverrideBeatsNasr(): void
    {
        $airport = $this->goodspeedAirport();
        $airport['runway_length_ft'] = 2200;
        $airport['runway_surface'] = 'GRASS';
        $airport['runways'] = [
            ['name' => '14/32', 'heading_1' => 140, 'heading_2' => 320],
        ];

        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '14/32',
                        'source' => 'config',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => ['length_ft' => 'config', 'surface' => 'config'],
                        'nasr' => [
                            'rwy_id' => '14/32',
                            'length_ft' => 2120,
                            'width_ft' => 50,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => 'LOW',
                            'ends' => [
                                ['end_id' => '14', 'true_alignment' => null],
                                ['end_id' => '32', 'true_alignment' => null],
                            ],
                        ],
                        'oa' => null,
                        'config' => [
                            'rwy_id' => '14/32',
                            'length_ft' => 2200,
                            'surface' => 'GRASS',
                            'ends' => [],
                        ],
                    ],
                ],
                'segments' => [],
                'calm_wind' => null,
            ],
        ]);

        $display = getRunwayDisplayForAirport($airport, '42b');

        $this->assertIsArray($display);
        $row = $display['runways'][0];
        $this->assertSame('Turf', $row['surface']);
        $this->assertSame(50, $row['width_ft']);
    }

    public function testList_ExpiredArtifact_LivePathHonorsSurfaceOverrideOnConfigPair(): void
    {
        // #465 parity: the config change that sets runway_surface also makes
        // the artifact stale, so the live resolver is what serves right after
        // an operator files the override. The config-covered pair shows the
        // override; NASR-only pairs keep their source surface.
        $airport = $this->goodspeedAirport();
        $airport['runway_length_ft'] = 2200;
        $airport['runway_surface'] = 'GRASS';
        $airport['runways'] = [
            ['name' => '14/32', 'heading_1' => 140, 'heading_2' => 320],
        ];

        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '14/32',
                        'source' => 'config',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => ['length_ft' => 'config', 'surface' => 'config'],
                        'nasr' => [
                            'rwy_id' => '14/32',
                            'length_ft' => 2120,
                            'width_ft' => 50,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => 'LOW',
                            'ends' => [
                                ['end_id' => '14', 'true_alignment' => null],
                                ['end_id' => '32', 'true_alignment' => null],
                            ],
                        ],
                        'oa' => null,
                        'config' => [
                            'rwy_id' => '14/32',
                            'length_ft' => 2200,
                            'surface' => 'GRASS',
                            'ends' => [],
                        ],
                    ],
                ],
                'segments' => [],
                'calm_wind' => null,
            ],
        ]);

        $fresh = getRunwayDisplayForAirport($airport, '42b');
        $this->assertIsArray($fresh);
        $this->assertSame('GRASS', $this->surfaceCodeForPair($fresh, '14/32'));

        // Expire the artifact: the gate fails, the live resolver takes over.
        $artifact = $this->readArtifact();
        $artifact['built_at'] = time() - RUNWAY_FUSION_MAX_AGE - 10;
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, json_encode($artifact));
        resetRunwayFusionArtifactMemo();

        $stale = getRunwayDisplayForAirport($airport, '42b');
        $this->assertIsArray($stale);
        $this->assertSame('GRASS', $this->surfaceCodeForPair($stale, '14/32'));
        // The override scopes to the config-covered pair only.
        $this->assertSame('WATER', $this->surfaceCodeForPair($stale, '16W/34W'));
    }

    public function testList_MissingArtifact_RunwayFactsSurfaceBeatsTopLevelOverride(): void
    {
        // #465 parity precedence: a per-pair runway_facts correction is more
        // specific than the airport-level runway_surface and wins on the live
        // path, matching the fused path where the formatter resolves facts
        // before the effective row's surface.
        $airport = $this->goodspeedAirport();
        $airport['runway_length_ft'] = 2200;
        $airport['runway_surface'] = 'GRASS';
        $airport['runways'] = [
            ['name' => '14/32'],
        ];
        $airport['runway_facts'] = [
            ['rwy_id' => '14/32', 'surface' => 'ASPH'],
        ];

        $display = getRunwayDisplayForAirport($airport, '42b');

        $this->assertIsArray($display);
        $this->assertSame('ASPH', $this->surfaceCodeForPair($display, '14/32'));
    }

    public function testArtifactIsFresh_ConfigShaMismatch_ReturnsFalse(): void
    {
        $realSha = getConfigFileSha256();
        $this->assertIsString($realSha, 'CONFIG_PATH fixture must resolve and hash');
        $this->writeArtifact([]);
        // The request's parsed config digest differs from the artifact's
        // recorded sha: a same-mtime config flip that no mtime check can
        // see. The gate falls back to the live resolver instead of serving
        // rows built from the previous config.
        $this->assertFalse(runwayFusionArtifactIsFresh('other-sha'));
        $this->assertTrue(runwayFusionArtifactIsFresh($realSha));
        // No digest available this request: the gate stays stat-only.
        $this->assertTrue(runwayFusionArtifactIsFresh(null));
    }

    public function testList_ConfigShaFromRequest_DrivesTheGate(): void
    {
        // Matching digest: the request loads config (the NASR slice sha
        // path), so the parsed digest equals the artifact's recorded sha and
        // the fused inventory serves.
        $this->writeArtifact(['42b' => $this->goodspeedFusedEntry()]);
        $display = getRunwayDisplayForAirport($this->goodspeedAirport(), '42b');
        $this->assertIsArray($display);
        $this->assertSame('nasr', $display['runway_source']);
        $this->assertSame('2026-10-01', $display['effective_date']);

        // Artifact built from an older config generation: the request's
        // parsed digest differs, so the gate falls back to the live
        // resolver (no effective date on the fixture's NASR record).
        $this->writeArtifact(['42b' => $this->goodspeedFusedEntry()], ['config_sha' => 'old-sha']);
        $display = getRunwayDisplayForAirport($this->goodspeedAirport(), '42b');
        $this->assertIsArray($display);
        $this->assertNull($display['effective_date']);
    }

    public function testArtifactIsFresh_ValidCurrent_ReturnsTrue(): void
    {
        $this->writeArtifact([]);
        $this->assertTrue(runwayFusionArtifactIsFresh());
    }

    public function testArtifactIsFresh_NasrFileNewerThanRecordedStamp_ReturnsFalse(): void
    {
        $dir = CACHE_NASR_DIR;
        if (!is_dir($dir)) {
            $this->createdNasrDir = @mkdir($dir, 0755, true) && true;
        }
        touch(CACHE_NASR_APT_DATA_FILE);

        $this->writeArtifact([], ['nasr_apt_mtime' => 1000]);
        $this->assertFalse(runwayFusionArtifactIsFresh());
    }

    public function testArtifactIsFresh_Expired_ReturnsFalse(): void
    {
        $this->writeArtifact([], null, time() - RUNWAY_FUSION_MAX_AGE - 10);
        $this->assertFalse(runwayFusionArtifactIsFresh());
    }

    public function testArtifactIsFresh_ConfigNewerThanRecordedStamp_ReturnsFalse(): void
    {
        $this->writeArtifact([], ['config_mtime' => 1000]);
        $this->assertFalse(runwayFusionArtifactIsFresh());
    }

    public function testArtifactIsFresh_ConfigUnresolvable_ReturnsNull(): void
    {
        // CONFIG_PATH points at a missing file and no fallback candidate
        // resolves: the gate cannot compare the config mtime or digest, so
        // it reports "cannot verify fresh" instead of guessing. Callers
        // fall back to the live resolver, which serves the current config.
        // The health check pins the same condition on its side; this pins
        // the gate.
        $this->writeArtifact([]);
        $prior = getenv('CONFIG_PATH');
        putenv('CONFIG_PATH=/nonexistent/airports.json');
        try {
            $this->assertNull(runwayFusionArtifactIsFresh());
            // A supplied digest does not change the answer: the digest
            // comparison never runs because the config check comes first.
            $this->assertNull(runwayFusionArtifactIsFresh('some-sha'));
        } finally {
            if ($prior === false) {
                putenv('CONFIG_PATH');
            } else {
                putenv('CONFIG_PATH=' . $prior);
            }
        }
    }

    public function testArtifactIsFresh_RunwaysCacheBuiltInThenGone_ReturnsFalse(): void
    {
        // The merge retention gate deletes runways_data.json on failed
        // fetches; an artifact that assumed its geometry must not be served.
        $hidden = $this->hideFileIfPresent(CACHE_RUNWAYS_DATA_FILE);
        try {
            $this->writeArtifact([], ['runways_cache_mtime' => 1000]);
            $this->assertFalse(runwayFusionArtifactIsFresh());
        } finally {
            $this->restoreHiddenFile($hidden);
        }
    }

    public function testArtifactIsFresh_RunwaysCacheNewerThanRecordedStamp_ReturnsFalse(): void
    {
        // A merge rebuild replaced runways_data.json after the artifact was
        // built: the geometry the artifact's segment coverage assumes is
        // stale, so the gate withholds it and callers fall back to the live
        // resolver. The gate only stats the cache; its contents are
        // irrelevant to this branch, so a stub is enough.
        $hidden = $this->hideFileIfPresent(CACHE_RUNWAYS_DATA_FILE);
        try {
            $dir = dirname(CACHE_RUNWAYS_DATA_FILE);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            file_put_contents(CACHE_RUNWAYS_DATA_FILE, '{"runways":{}}');
            // Recorded stamp far in the past: the cache on disk is newer.
            $this->writeArtifact([], ['runways_cache_mtime' => 1000]);
            $this->assertFalse(runwayFusionArtifactIsFresh());
        } finally {
            // Drop the stub first so the restore lands on the real path.
            if (is_file(CACHE_RUNWAYS_DATA_FILE)) {
                @unlink(CACHE_RUNWAYS_DATA_FILE);
            }
            $this->restoreHiddenFile($hidden);
        }
    }

    public function testArtifactIsFresh_NasrBuiltOutAndStillGone_ReturnsTrue(): void
    {
        // Built without a NASR cache (stamp 0) and it is still gone: the
        // artifact holds every row the sources had, so it stays servable.
        $hiddenNasr = $this->hideFileIfPresent(CACHE_NASR_APT_DATA_FILE);
        $hiddenRunways = $this->hideFileIfPresent(CACHE_RUNWAYS_DATA_FILE);
        try {
            $this->writeArtifact([], ['nasr_apt_mtime' => 0, 'runways_cache_mtime' => 0]);
            $this->assertTrue(runwayFusionArtifactIsFresh());
        } finally {
            $this->restoreHiddenFile($hiddenNasr);
            $this->restoreHiddenFile($hiddenRunways);
        }
    }

    public function testLoadArtifact_CorruptJson_ReturnsNull(): void
    {
        // The loader is the gate's only source of artifact bytes: garbage
        // json_decode cannot parse must surface as null, not a
        // half-valid array, so the gate memoizes the null and callers fall
        // back to the live resolver instead of serving nothing.
        $dir = dirname(CACHE_RUNWAY_FUSION_FILE);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, '{not json at all');
        // Precondition: a failed write would make both nulls pass for the
        // wrong reason (missing file), so pin that the bytes landed.
        $this->assertFileExists(CACHE_RUNWAY_FUSION_FILE);
        $this->assertNull(runwayFusionLoadArtifact());
        // Same input through the gate: "cannot verify fresh", not false.
        $this->assertNull(runwayFusionArtifactIsFresh());
    }

    public function testLoadArtifact_MissingAirportsMap_ReturnsNull(): void
    {
        // A payload without an airports array is not servable even when
        // the schema version matches: entry lookups index the airports map
        // per airport, so a missing or non-array map leaves them nothing
        // to resolve.
        $dir = dirname(CACHE_RUNWAY_FUSION_FILE);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $payload = [
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - 60,
            'inputs' => [],
            // No airports key at all.
        ];
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, json_encode($payload));
        $this->assertFileExists(CACHE_RUNWAY_FUSION_FILE);
        $this->assertNull(runwayFusionLoadArtifact());
        $this->assertNull(runwayFusionArtifactIsFresh());

        // Same branch, second disjunct: airports present, not an array.
        $payload['airports'] = 'not-an-array';
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, json_encode($payload));
        $this->assertFileExists(CACHE_RUNWAY_FUSION_FILE);
        $this->assertNull(runwayFusionLoadArtifact());
    }

    public function testLoadArtifact_ValidPayload_ReturnsArray(): void
    {
        // Control for the two nulls above: the same write path loads a
        // valid payload, so those nulls pin the shape check rather than a
        // broken fixture.
        $this->writeArtifact(['42b' => $this->goodspeedFusedEntry()]);
        $artifact = runwayFusionLoadArtifact();
        $this->assertIsArray($artifact);
        $this->assertSame(RUNWAY_FUSION_SCHEMA_VERSION, $artifact['schema_version']);
        $this->assertArrayHasKey('42b', $artifact['airports']);
    }

    public function testEntryForAirport_FreshReturnsEntryStaleReturnsNull(): void
    {
        $this->writeArtifact([
            '42b' => $this->goodspeedFusedEntry(),
        ]);
        $entry = runwayFusionEntryForAirport('42b');
        $this->assertIsArray($entry);
        $this->assertCount(2, $entry['rows']);
        $this->assertNull(runwayFusionEntryForAirport('no-such-airport'));

        $artifact = $this->readArtifact();
        $artifact['schema_version'] = 99;
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, json_encode($artifact));
        resetRunwayFusionArtifactMemo();
        $this->assertNull(runwayFusionEntryForAirport('42b'));
    }

    public function testCompass_FreshArtifact_MergesDerivedSegmentWithGeometry(): void
    {
        // The test fixture cache has FAA geometry for 03S (34/16) and no
        // display rows; the fused entry adds the water strip 17W/35W.
        $this->writeArtifact([
            '03s' => [
                'rows' => [
                    [
                        'key' => '16/34',
                        'source' => 'nasr',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => [],
                        'nasr' => [
                            'rwy_id' => '16/34',
                            'length_ft' => 3000,
                            'width_ft' => 45,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => null,
                            'ends' => [['end_id' => '16'], ['end_id' => '34']],
                        ],
                        'oa' => null,
                        'config' => null,
                    ],
                ],
                'segments' => [
                    [
                        'start' => [sin(170 * M_PI / 180) * 0.9, cos(170 * M_PI / 180) * 0.9],
                        'end' => [-sin(170 * M_PI / 180) * 0.9, -cos(170 * M_PI / 180) * 0.9],
                        'le_ident' => '17W',
                        'he_ident' => '35W',
                        'ident_at_start' => '35W',
                        'ident_at_end' => '17W',
                        'source' => 'fusion',
                        'synthesized' => true,
                        'water' => true,
                        'magnetic' => true,
                    ],
                ],
                'calm_wind' => null,
            ],
        ]);

        $segments = getRunwaySegmentsForAirport('03s', $this->stripFieldAirport());

        $this->assertIsArray($segments);
        $this->assertCount(2, $segments);

        $byLe = [];
        foreach ($segments as $seg) {
            $byLe[$seg['le_ident']] = $seg;
        }
        // The fixture geometry pair survives the merge...
        $this->assertArrayHasKey('34', $byLe);
        // ...and the water strip is added, flagged, in the magnetic frame.
        $this->assertArrayHasKey('17W', $byLe);
        $this->assertTrue($byLe['17W']['water']);
        $this->assertTrue($byLe['17W']['magnetic']);
        $this->assertSame('fusion', $byLe['17W']['source']);
        // The centering pass rescales the set (farthest endpoint capped at
        // 0.9), so assert the frame, not raw coordinates: the 17W end must
        // sit at its 170-degree bearing, not rotated by the airport's -8
        // declination (which would read 162 or 178).
        $start = $byLe['17W']['start'];
        $bearing = fmod(rad2deg(atan2($start[0], $start[1])) + 360.0, 360.0);
        $this->assertEqualsWithDelta(
            170.0,
            $bearing,
            0.1,
            'magnetic segments must not be rotated again'
        );
        $this->assertLessThanOrEqual(0.9001, sqrt($start[0] ** 2 + $start[1] ** 2));
    }

    public function testCompass_FreshArtifact_RotatesTrueNorthGeometryToMagnetic(): void
    {
        // #467: the fused branch used to wrap its rotation in a
        // runwaysSegmentsAreInTrueNorth() check that is always true there
        // (the manual-override early return above only leaves when
        // $airport['runways'] is empty or not an array, which is exactly the
        // state that function reports as true). The check is gone; the
        // rotation stays. Pin it so a future cleanup cannot drop the rotation
        // along with the dead condition. The 03S fixture geometry (34/16) is
        // true north, and with the strip field's -8 declination its start
        // bearing must come out 8 degrees clockwise of the raw fixture
        // bearing (magnetic = true - declination), not the raw bearing.
        $this->writeArtifact([
            '03s' => [
                'rows' => [
                    [
                        'key' => '16/34',
                        'source' => 'nasr',
                        'effective_date' => '2026-10-01',
                        'is_water' => false,
                        'closed' => false,
                        'field_sources' => [],
                        'nasr' => [
                            'rwy_id' => '16/34',
                            'length_ft' => 3000,
                            'width_ft' => 45,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => null,
                            'ends' => [['end_id' => '16'], ['end_id' => '34']],
                        ],
                        'oa' => null,
                        'config' => null,
                    ],
                ],
                'segments' => [
                    [
                        'start' => [sin(170 * M_PI / 180) * 0.9, cos(170 * M_PI / 180) * 0.9],
                        'end' => [-sin(170 * M_PI / 180) * 0.9, -cos(170 * M_PI / 180) * 0.9],
                        'le_ident' => '17W',
                        'he_ident' => '35W',
                        'ident_at_start' => '35W',
                        'ident_at_end' => '17W',
                        'source' => 'fusion',
                        'synthesized' => true,
                        'water' => true,
                        'magnetic' => true,
                    ],
                ],
                'calm_wind' => null,
            ],
        ]);

        $airport = $this->stripFieldAirport();
        $segments = getRunwaySegmentsForAirport('03s', $airport);

        $this->assertIsArray($segments);
        $byLe = [];
        foreach ($segments as $seg) {
            $byLe[$seg['le_ident']] = $seg;
        }
        $this->assertArrayHasKey('34', $byLe);

        $cache = loadRunwaysCacheDataFromDisk();
        $this->assertIsArray($cache);
        $rawStart = $cache['airports']['03S']['segments'][0]['start'];
        $this->assertIsArray($rawStart);

        $rawBearing = fmod(rad2deg(atan2($rawStart[0], $rawStart[1])) + 360.0, 360.0);
        $start = $byLe['34']['start'];
        $bearing = fmod(rad2deg(atan2($start[0], $start[1])) + 360.0, 360.0);
        $expected = fmod($rawBearing - getMagneticDeclination($airport) + 360.0, 360.0);
        $this->assertEqualsWithDelta(
            $expected,
            $bearing,
            0.1,
            'true-north geometry must be rotated into the magnetic frame on the fused branch'
        );
    }

    public function testCompass_LetteringDrift_SingleStripDrawsNoDuplicateLine(): void
    {
        // CYAV fixture: the geometry publishes 36/18L, OurAirports publishes
        // 18/36 (one strip, lettering drift). The builder's contextual keys
        // merge the pair and the geometry covers it, so no derived segment
        // is built; the compass merge (strict keys) therefore has nothing to
        // duplicate. End to end: exactly the three geometry lines, and no
        // unlettered 18 line.
        $airport = [
            'id' => 'cyav',
            'name' => 'Winnipeg/St. Andrews Airport',
            'icao' => 'CYAV',
            'lat' => 50.0564,
            'lon' => -97.0325,
            'elevation_ft' => 759,
            'enabled' => true,
            'magnetic_declination' => -15.0,
        ];
        $entry = runwayFusionBuildAirportEntry('cyav', $airport, null, loadRunwaysCacheDataFromDisk());
        $this->assertIsArray($entry);
        $this->assertCount(3, $entry['rows']);
        $this->assertSame([], $entry['segments']);

        $this->writeArtifact(['cyav' => $entry]);

        $segments = getRunwaySegmentsForAirport('cyav', $airport);
        $this->assertIsArray($segments);
        $this->assertCount(3, $segments);
        $leIdents = [];
        foreach ($segments as $seg) {
            $leIdents[] = $seg['le_ident'];
        }
        $this->assertNotContains('18', $leIdents);
    }

    public function testCompass_FreshArtifact_NoFileCacheEntry_DerivedSegmentsCarryTheCompass(): void
    {
        // 42b has no geometry in the fixture merge cache; a fresh artifact's
        // derived segment replaces the closed-world display fallback.
        $this->writeArtifact([
            '42b' => [
                'rows' => [
                    [
                        'key' => '16W/34W',
                        'source' => 'nasr',
                        'effective_date' => '2026-10-01',
                        'is_water' => true,
                        'closed' => false,
                        'field_sources' => ['length_ft' => 'nasr'],
                        'nasr' => [
                            'rwy_id' => '16W/34W',
                            'length_ft' => 4500,
                            'width_ft' => 1000,
                            'surface' => 'WATER',
                            'condition' => 'GOOD',
                            'lights_code' => null,
                            'ends' => [
                                ['end_id' => '16W', 'true_alignment' => null],
                                ['end_id' => '34W', 'true_alignment' => null],
                            ],
                        ],
                        'oa' => null,
                        'config' => null,
                    ],
                ],
                'segments' => [[
                    'start' => [sin(160 * M_PI / 180) * 0.9, cos(160 * M_PI / 180) * 0.9],
                    'end' => [-sin(160 * M_PI / 180) * 0.9, -cos(160 * M_PI / 180) * 0.9],
                    'le_ident' => '16W',
                    'he_ident' => '34W',
                    'source' => 'fusion',
                    'synthesized' => true,
                    'water' => true,
                    'magnetic' => true,
                ]],
                'calm_wind' => null,
            ],
        ]);

        $segments = getRunwaySegmentsForAirport('42b', $this->goodspeedAirport());

        $this->assertIsArray($segments);
        $this->assertCount(1, $segments);
        $this->assertSame('16W', $segments[0]['le_ident']);
        $this->assertSame('fusion', $segments[0]['source']);
        $this->assertTrue($segments[0]['water']);
        $this->assertTrue($segments[0]['magnetic']);
    }

    public function testCompass_StaleArtifact_UsesCacheSegmentsOnly(): void
    {
        $this->writeArtifact(
            [
                '03s' => [
                    'rows' => [],
                    'segments' => [[
                        'start' => [0.1, 0.1],
                        'end' => [-0.1, -0.1],
                        'le_ident' => '17W',
                        'he_ident' => '35W',
                        'source' => 'fusion',
                        'water' => true,
                        'magnetic' => true,
                    ]],
                    'calm_wind' => null,
                ],
            ],
            null,
            time() - RUNWAY_FUSION_MAX_AGE - 10
        );

        $segments = getRunwaySegmentsForAirport('03s', $this->stripFieldAirport());

        $this->assertIsArray($segments);
        $this->assertCount(1, $segments);
        $this->assertSame('34', $segments[0]['le_ident']);
    }

    public function testCompass_ManualRunways_StillOverrideWithFreshArtifact(): void
    {
        $this->writeArtifact([
            '03s' => [
                'rows' => [],
                'segments' => [[
                    'start' => [0.1, 0.1],
                    'end' => [-0.1, -0.1],
                    'le_ident' => '17W',
                    'he_ident' => '35W',
                    'source' => 'fusion',
                    'water' => true,
                    'magnetic' => true,
                ]],
                'calm_wind' => null,
            ],
        ]);

        $airport = $this->stripFieldAirport();
        $airport['runways'] = [
            ['name' => '09/27', 'heading_1' => 90, 'heading_2' => 270],
        ];

        $segments = getRunwaySegmentsForAirport('03s', $airport);

        $this->assertIsArray($segments);
        $this->assertCount(1, $segments);
        $this->assertSame('09', $segments[0]['le_ident']);
    }

    public function testMergeDerivedSegments_DedupesByNormalizedPairKey(): void
    {
        $geometry = [
            [
                'start' => [0.9, 0.0],
                'end' => [-0.9, 0.0],
                'le_ident' => '34',
                'he_ident' => '16',
                'source' => 'faa',
            ],
            [
                'start' => [0.0, 0.9],
                'end' => [0.0, -0.9],
                'le_ident' => '12',
                'he_ident' => '30',
                'source' => 'faa',
            ],
        ];
        $fused = [
            [
                'start' => [0.1, 0.1],
                'end' => [-0.1, -0.1],
                'le_ident' => '16',
                'he_ident' => '34',
                'source' => 'fusion',
                'synthesized' => true,
            ],
            [
                'start' => [0.2, 0.2],
                'end' => [-0.2, -0.2],
                'le_ident' => '17W',
                'he_ident' => '35W',
                'source' => 'fusion',
                'synthesized' => true,
                'water' => true,
                'magnetic' => true,
            ],
        ];

        $merged = runwayFusionMergeDerivedSegments($geometry, $fused);

        $this->assertCount(3, $merged);
        $byLe = [];
        foreach ($merged as $seg) {
            $byLe[$seg['le_ident']] = $seg;
        }
        // The duplicated 34/16 keeps the geometry segment, not the derived one.
        $this->assertSame('faa', $byLe['34']['source']);
        $this->assertSame('fusion', $byLe['17W']['source']);
        $this->assertSame('faa', $byLe['12']['source']);
    }

    // --- Fixtures and helpers ------------------------------------------------

    /**
     * The formatted surface code for one displayed pair, or null when the
     * display carries no such row.
     */
    private function surfaceCodeForPair(array $display, string $rwyId): ?string
    {
        foreach ($display['runways'] as $row) {
            if (is_array($row) && ($row['rwy_id'] ?? null) === $rwyId) {
                return $row['surface_code'] ?? null;
            }
        }

        return null;
    }

    private function goodspeedAirport(): array
    {
        return [
            'id' => '42B',
            'name' => 'Goodspeed Airport',
            'faa' => '42B',
            'ourairports_ident' => '42B',
            'lat' => 41.44565444,
            'lon' => -72.4556425,
            'elevation_ft' => 9,
            'enabled' => true,
            'magnetic_declination' => -14.0,
        ];
    }

    private function goodspeedFusedEntry(): array
    {
        return [
            'rows' => [
                [
                    'key' => '14/32',
                    'source' => 'nasr',
                    'effective_date' => '2026-10-01',
                    'is_water' => false,
                    'closed' => false,
                    'field_sources' => ['length_ft' => 'nasr'],
                    'nasr' => [
                        'rwy_id' => '14/32',
                        'length_ft' => 2120,
                        'width_ft' => 50,
                        'surface' => 'ASPH',
                        'condition' => 'GOOD',
                        'lights_code' => 'LOW',
                        'ends' => [
                            ['end_id' => '14', 'true_alignment' => null],
                            ['end_id' => '32', 'true_alignment' => null],
                        ],
                    ],
                    'oa' => null,
                    'config' => null,
                ],
                [
                    'key' => '16W/34W',
                    'source' => 'nasr',
                    'effective_date' => '2026-10-01',
                    'is_water' => true,
                    'closed' => false,
                    'field_sources' => ['length_ft' => 'nasr'],
                    'nasr' => [
                        'rwy_id' => '16W/34W',
                        'length_ft' => 4500,
                        'width_ft' => 1000,
                        'surface' => 'WATER',
                        'condition' => 'GOOD',
                        'lights_code' => null,
                        'ends' => [
                            ['end_id' => '16W', 'true_alignment' => null],
                            ['end_id' => '34W', 'true_alignment' => null],
                        ],
                    ],
                    'oa' => null,
                    'config' => null,
                ],
            ],
            'segments' => [],
            'calm_wind' => null,
        ];
    }

    /**
     * Live NASR payload for the 03S-shaped test field: one land strip.
     */
    private function stripFieldNasrPayload(): array
    {
        return [
            'schema_version' => 1,
            'airports' => [
                '03S' => [
                    'arpt_id' => '03S',
                    'icao_id' => null,
                    'notam_id' => '03S',
                    'elev_ft' => 200,
                    'lat' => 33.0,
                    'lon' => -116.0,
                    'mag_declination_deg' => -8.0,
                    'mag_declination_year' => 2020,
                    'runways' => [
                        [
                            'rwy_id' => '16/34',
                            'length_ft' => 3000,
                            'width_ft' => 45,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => null,
                            'ends' => [
                                ['end_id' => '16', 'true_alignment' => null],
                                ['end_id' => '34', 'true_alignment' => null],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function stripFieldAirport(): array
    {
        return [
            'id' => '03s',
            'name' => 'Strip Field',
            'faa' => '03S',
            'ourairports_ident' => '03S',
            'lat' => 33.0,
            'lon' => -116.0,
            'elevation_ft' => 200,
            'enabled' => true,
            'magnetic_declination' => -8.0,
        ];
    }

    /**
     * Fused entry for the 03S-shaped field: the NASR land strip plus an
     * OurAirports-only water pair, with the water pair's derived segment.
     */
    private function stripFieldFusedEntry(): array
    {
        return [
            'rows' => [
                [
                    'key' => '16/34',
                    'source' => 'nasr',
                    'effective_date' => '2026-10-01',
                    'is_water' => false,
                    'closed' => false,
                    'field_sources' => ['length_ft' => 'nasr'],
                    'nasr' => [
                        'rwy_id' => '16/34',
                        'length_ft' => 3000,
                        'width_ft' => 45,
                        'surface' => 'ASPH',
                        'condition' => 'GOOD',
                        'lights_code' => null,
                        'ends' => [
                            ['end_id' => '16', 'true_alignment' => null],
                            ['end_id' => '34', 'true_alignment' => null],
                        ],
                    ],
                    'oa' => null,
                    'config' => null,
                ],
                [
                    'key' => '17W/35W',
                    'source' => 'ourairports',
                    'effective_date' => null,
                    'is_water' => true,
                    'closed' => false,
                    'field_sources' => ['length_ft' => 'ourairports'],
                    'nasr' => null,
                    'oa' => [
                        'rwy_id' => '17W/35W',
                        'length_ft' => 1200,
                        'width_ft' => 300,
                        'surface' => 'WATER',
                        'lighted' => false,
                        'closed' => false,
                        'ends' => [
                            ['end_id' => '17W'],
                            ['end_id' => '35W'],
                        ],
                    ],
                    'config' => null,
                ],
            ],
            'segments' => [],
            'calm_wind' => null,
        ];
    }

    /**
     * Write the artifact to the real cache path. Stamps are truthful about
     * whatever on-disk inputs the cache dir happens to hold (CI checkouts
     * have none; local dirs may carry gitignored leftovers), so the gate
     * passes on the stamps alone. config_mtime matches the real fixture
     * config.
     *
     * @param array<string, mixed> $airports
     * @param array<string, mixed>|null $stampOverrides
     */
    private function writeArtifact(array $airports, ?array $stampOverrides = null, ?int $builtAt = null): void
    {
        $configPath = getConfigFilePath();
        clearstatcache();
        $stamps = [
            'nasr_apt_mtime' => is_readable(CACHE_NASR_APT_DATA_FILE) ? (int) filemtime(CACHE_NASR_APT_DATA_FILE) : 0,
            'runways_cache_mtime' => is_readable(CACHE_RUNWAYS_DATA_FILE) ? (int) filemtime(CACHE_RUNWAYS_DATA_FILE) : 0,
            'config_sha' => getConfigFileSha256() ?? 'test-sha',
            'config_mtime' => is_string($configPath) && $configPath !== '' && is_file($configPath)
                ? (int) filemtime($configPath)
                : 0,
        ];
        foreach ((array) $stampOverrides as $key => $value) {
            $stamps[$key] = $value;
        }

        $payload = [
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => $builtAt ?? time() - 60,
            'inputs' => $stamps,
            'nasr_effective_date' => '2026-10-01',
            'airports' => $airports,
        ];

        $dir = dirname(CACHE_RUNWAY_FUSION_FILE);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, json_encode($payload));
        resetRunwayFusionArtifactMemo();
    }

    /**
     * @return array<string, mixed>
     */
    private function readArtifact(): array
    {
        $data = json_decode((string) file_get_contents(CACHE_RUNWAY_FUSION_FILE), true);
        $this->assertIsArray($data);
        return $data;
    }

    private function removeArtifact(): void
    {
        if (is_file(CACHE_RUNWAY_FUSION_FILE)) {
            @unlink(CACHE_RUNWAY_FUSION_FILE);
        }
    }

    private function removeNasrFileIfCreated(): void
    {
        if (is_file(CACHE_NASR_APT_DATA_FILE)) {
            @unlink(CACHE_NASR_APT_DATA_FILE);
        }
        if ($this->createdNasrDir && is_dir(CACHE_NASR_DIR)) {
            @rmdir(CACHE_NASR_DIR);
        }
    }
}
