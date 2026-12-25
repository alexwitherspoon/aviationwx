<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/nasr/cache.php';
require_once __DIR__ . '/../../lib/runway-fusion.php';
require_once __DIR__ . '/../../lib/runways.php';

/**
 * report-runway-fusion-diff.php maintainer script: per-airport diff output,
 * the list add/remove/change classes, the text rendering, the diagram
 * additions rule for manual compass airports, the removed-pair label for
 * config renames, and the read-only guarantee.
 */
class RunwayFusionReportDiffTest extends TestCase
{
    private string $root;
    private string $tmpDir = '';
    private array $nasr = [];
    private array $runways = [];
    private array $airports = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->tmpDir = sys_get_temp_dir() . '/aviationwx_fusion_report_' . getmypid() . '_' . mt_rand();
        $this->assertDirectoryDoesNotExist($this->tmpDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    public function testManualCompassAirport_ReportsNoDiagramAdditions(): void
    {
        $cacheDir = $this->seedReportInputs();

        [$exitCode, $stdout, $stderr] = $this->runReport($cacheDir);
        $this->assertSame(0, $exitCode, "report failed:\n{$stdout}\n{$stderr}");

        $out = json_decode(trim($stdout), true);
        $this->assertIsArray($out);

        $byAirport = [];
        foreach ($out['diffs'] as $diff) {
            $byAirport[$diff['airport']] = $diff;
        }

        // Precondition: the fused inventory derives a segment for 42b's
        // geometry-less 14/32 NASR pair. Without the manual-compass guard the
        // report would list that as a diagram addition, even though the live
        // compass for a manual airport draws only the manual runways.
        $manualCompass = $this->airports['42b'];
        $fused = runwayFusionBuildAirportEntry('42b', $manualCompass, $this->nasr, $this->runways);
        $this->assertIsArray($fused);
        $derived = [];
        foreach ($fused['segments'] as $seg) {
            $derived[] = trim((string) $seg['le_ident']) . '/' . trim((string) $seg['he_ident']);
        }
        $this->assertContains('14/32', $derived);

        // The guard means 42b reports no diff at all, diagram included.
        $this->assertArrayNotHasKey('42b', $byAirport);

        // Non-manual airport, same cache: the water pair without geometry is
        // still reported as a derived addition next to the cached 14/32 line.
        $this->assertArrayHasKey('42c', $byAirport);
        $pairs = [];
        foreach ($byAirport['42c']['diagram_added'] ?? [] as $seg) {
            $pairs[$seg['pair']] = $seg;
        }
        $this->assertArrayHasKey('16W/34W', $pairs);
        $this->assertTrue($pairs['16W/34W']['water']);
    }

    public function testRenamedPair_RemovedLabelStatesExpectedRename(): void
    {
        // NASR carries 18L/36R; the config's manual runway renames the same
        // strip to 18/36, and the length override makes it a named source in
        // fusion. The fused row keys as 18/36, so the live 18L/36R row is
        // reported removed. The label must say that is expected, not an
        // anomaly: the + line above already shows the renamed pair.
        $cacheDir = $this->seedRenameInputs();

        [$exitCode, $stdout, $stderr] = $this->runReport($cacheDir, []);
        $this->assertSame(0, $exitCode, "report failed:\n{$stdout}\n{$stderr}");

        $this->assertStringContainsString('42d (Renamed Pair Field)', $stdout);
        $this->assertStringContainsString('+ list 18/36 [config]', $stdout);
        $this->assertStringContainsString(
            '- list 18L/36R (absent from fused output; expected when a lettered parallel drops it or a named config row wins it)',
            $stdout
        );
        $this->assertStringNotContainsString('anomaly', $stdout);

        // The JSON side keeps the raw pair lists: softening the label is
        // display-only, consumers still see exactly which pairs moved.
        [$jsonExit, $jsonOut, $jsonErr] = $this->runReport($cacheDir);
        $this->assertSame(0, $jsonExit, "report failed:\n{$jsonOut}\n{$jsonErr}");
        $out = json_decode(trim($jsonOut), true);
        $this->assertIsArray($out);
        $found = false;
        foreach ($out['diffs'] as $diff) {
            if ($diff['airport'] === '42d') {
                $found = true;
                $this->assertSame(['18L/36R'], $diff['list_removed']);
                $addedPairs = array_column($diff['list_added'], 'pair');
                $this->assertSame(['18/36'], $addedPairs);
            }
        }
        $this->assertTrue($found, '42d must appear in the JSON diffs');
    }

    public function testListDiffScenario_ReportsAddedRemovedAndChangedPairs(): void
    {
        $cacheDir = $this->seedListDiffScenario();

        // Precondition: the union behaves as the scenario expects, so a
        // missing or wrong report entry localizes to the report, not the seed.
        $fused44a = runwayFusionBuildAirportEntry('44a', $this->airports['44a'], $this->nasr, $this->runways);
        $this->assertIsArray($fused44a);
        $this->assertSame(['14/32', '16W/34W'], array_column($fused44a['rows'], 'key'));

        $fused45b = runwayFusionBuildAirportEntry('45b', $this->airports['45b'], $this->nasr, $this->runways);
        $this->assertIsArray($fused45b);
        $this->assertCount(1, $fused45b['rows']);
        $this->assertSame('09/27', $fused45b['rows'][0]['key']);
        $this->assertSame('09L/27R', $fused45b['rows'][0]['oa']['rwy_id']);

        $fused46c = runwayFusionBuildAirportEntry('46c', $this->airports['46c'], $this->nasr, $this->runways);
        $this->assertIsArray($fused46c);
        $this->assertCount(1, $fused46c['rows']);
        $this->assertSame('config', $fused46c['rows'][0]['source']);
        $this->assertSame(3000, $fused46c['rows'][0]['config']['length_ft']);

        [$exitCode, $stdout, $stderr] = $this->runReport($cacheDir);
        $this->assertSame(0, $exitCode, "report failed:\n{$stdout}\n{$stderr}");

        $out = json_decode(trim($stdout), true);
        $this->assertIsArray($out);
        $this->assertSame(5, $out['airports_configured']);
        $this->assertSame(3, $out['airports_affected']);

        $byAirport = [];
        foreach ($out['diffs'] as $diff) {
            $byAirport[$diff['airport']] = $diff;
        }

        // 44a: NASR 14/32 serves live; the union adds OurAirports' water pair.
        $this->assertSame('nasr', $byAirport['44a']['list_source_live']);
        $this->assertSame([
            ['pair' => '16W/34W', 'source' => 'ourairports', 'is_water' => true],
        ], $byAirport['44a']['list_added']);
        $this->assertSame([], $byAirport['44a']['list_removed']);
        $this->assertSame([], $byAirport['44a']['list_changed']);
        $this->assertSame([], $byAirport['44a']['diagram_added']);

        // 45b: lettering drift collapses two live OA rows into one fused
        // pair; the bare live row loses its counterpart and is removed.
        $this->assertSame('ourairports', $byAirport['45b']['list_source_live']);
        $this->assertSame([], $byAirport['45b']['list_added']);
        $this->assertSame(['09/27'], $byAirport['45b']['list_removed']);
        $this->assertSame([], $byAirport['45b']['list_changed']);
        $this->assertSame([], $byAirport['45b']['diagram_added']);

        // 46c: the named config runway wins the fused pair over the NASR row,
        // changing the displayed length. Only length moves: the effective row
        // layers the config fields onto the NASR base.
        $this->assertSame('nasr', $byAirport['46c']['list_source_live']);
        $this->assertSame([], $byAirport['46c']['list_added']);
        $this->assertSame([], $byAirport['46c']['list_removed']);
        $this->assertSame([
            [
                'pair' => '14/32',
                'live_source' => 'nasr',
                'fused_source' => 'config',
                'fields' => ['length_ft' => ['live' => 5000, 'fused' => 3000]],
            ],
        ], $byAirport['46c']['list_changed']);
        $this->assertSame([], $byAirport['46c']['diagram_added']);

        // 47p and 48p fuse to the same pairs they list: no diff at all.
        $this->assertArrayNotHasKey('47p', $byAirport);
        $this->assertArrayNotHasKey('48p', $byAirport);
    }

    public function testTextReport_PrintsExactListDiffLines(): void
    {
        $cacheDir = $this->seedListDiffScenario();

        [$exitCode, $stdout, $stderr] = $this->runReport($cacheDir, []);
        $this->assertSame(0, $exitCode, "report failed:\n{$stdout}\n{$stderr}");

        $this->assertStringStartsWith(
            "Runway fusion behavior diff: 5 airport(s) configured, 3 with a display change\n\n",
            $stdout
        );
        $this->assertStringContainsString(
            "44a (Union Added Field)\n  list source: nasr -> fused (union)\n  + list 16W/34W [ourairports] water\n",
            $stdout
        );
        $this->assertStringContainsString(
            "45b (Lettering Drift Field)\n  list source: ourairports -> fused (union)\n"
            . "  - list 09/27 (absent from fused output; expected when a lettered parallel drops it or a named config row wins it)\n",
            $stdout
        );
        $this->assertStringContainsString(
            "46c (Config Override Field)\n  list source: nasr -> fused (union)\n"
            . "  ~ list 14/32: length_ft: 5000 -> 3000\n",
            $stdout
        );
    }

    public function testReport_RunLeavesCacheTreeUntouched(): void
    {
        $cacheDir = $this->seedListDiffScenario();

        // A published artifact the report must never touch: the report reads
        // inputs and writes nothing, so even a rebuild that rewrote this file
        // would show up as a tree change.
        $sentinel = $cacheDir . '/runways/runway_fusion.json';
        file_put_contents($sentinel, json_encode(['airports' => []]));

        $before = $this->snapshotCacheTree($cacheDir);

        [$exitCode, $stdout, $stderr] = $this->runReport($cacheDir);
        $this->assertSame(0, $exitCode, "report failed:\n{$stdout}\n{$stderr}");

        $this->assertSame($before, $this->snapshotCacheTree($cacheDir));
    }

    // --- Helpers ------------------------------------------------------------

    /**
     * Seed a temp cache with a configured NASR slice and a runways merge
     * cache, and a config with one manual-compass airport (42b) and one
     * geometry-backed airport (42c). Returns the cache directory.
     */
    private function seedReportInputs(): string
    {
        $cacheDir = $this->tmpDir . '/cache';
        @mkdir($cacheDir . '/nasr', 0755, true);
        @mkdir($cacheDir . '/runways', 0755, true);

        $this->nasr = [
            'schema_version' => NASR_APT_SCHEMA_VERSION,
            'airports' => [
                '42B' => [
                    'arpt_id' => '42B',
                    'lat' => 41.44565444,
                    'lon' => -72.4556425,
                    'runways' => [
                        [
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
                    ],
                ],
                '42C' => [
                    'arpt_id' => '42C',
                    'lat' => 42.0,
                    'lon' => -72.0,
                    'runways' => [
                        [
                            'rwy_id' => '14/32',
                            'length_ft' => 5000,
                            'width_ft' => 100,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => 'FULL',
                            'ends' => [
                                ['end_id' => '14', 'true_alignment' => null],
                                ['end_id' => '32', 'true_alignment' => null],
                            ],
                        ],
                        [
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
                    ],
                ],
            ],
        ];
        file_put_contents($cacheDir . '/nasr/nasr_apt_configured.json', json_encode($this->nasr));

        $this->runways = [
            'airports' => [
                '42C' => [
                    'segments' => [
                        [
                            'start' => [0.9, -0.035],
                            'end' => [-0.9, 0.035],
                            'le_ident' => '14',
                            'he_ident' => '32',
                            'ident_at_start' => '32',
                            'ident_at_end' => '14',
                            'source' => 'faa',
                        ],
                    ],
                ],
            ],
        ];
        file_put_contents($cacheDir . '/runways/runways_data.json', json_encode($this->runways));

        $this->airports = [
            '42b' => [
                'name' => 'Manual Compass Field',
                'enabled' => true,
                'faa' => '42B',
                'lat' => 41.44565444,
                'lon' => -72.4556425,
                'magnetic_declination' => -14.0,
                'runways' => [
                    ['name' => '16W/34W', 'heading_1' => 160, 'heading_2' => 340],
                ],
            ],
            '42c' => [
                'name' => 'Cached Geometry Field',
                'enabled' => true,
                'faa' => '42C',
                'lat' => 42.0,
                'lon' => -72.0,
                'magnetic_declination' => -14.0,
            ],
        ];
        $this->writeConfig($this->airports);

        return $cacheDir;
    }

    /**
     * Seed a single-airport slice where the config renames a NASR strip:
     * NASR carries 18L/36R, and the config's manual runway is named 18/36
     * with a length override, which is what makes the config row a named
     * source in fusion. Returns the cache directory.
     */
    private function seedRenameInputs(): string
    {
        $cacheDir = $this->tmpDir . '/cache';
        @mkdir($cacheDir . '/nasr', 0755, true);
        @mkdir($cacheDir . '/runways', 0755, true);

        $this->nasr = [
            'schema_version' => NASR_APT_SCHEMA_VERSION,
            'airports' => [
                '42D' => [
                    'arpt_id' => '42D',
                    'lat' => 43.0,
                    'lon' => -73.0,
                    'runways' => [
                        [
                            'rwy_id' => '18L/36R',
                            'length_ft' => 3200,
                            'width_ft' => 75,
                            'surface' => 'ASPH',
                            'condition' => 'GOOD',
                            'lights_code' => 'LOW',
                            'ends' => [
                                ['end_id' => '18L', 'true_alignment' => null],
                                ['end_id' => '36R', 'true_alignment' => null],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        file_put_contents($cacheDir . '/nasr/nasr_apt_configured.json', json_encode($this->nasr));

        $this->runways = ['airports' => []];
        file_put_contents($cacheDir . '/runways/runways_data.json', json_encode($this->runways));

        $this->airports = [
            '42d' => [
                'name' => 'Renamed Pair Field',
                'enabled' => true,
                'faa' => '42D',
                'lat' => 43.0,
                'lon' => -73.0,
                'magnetic_declination' => -13.5,
                'runway_length_ft' => 3000,
                'runways' => [
                    ['name' => '18/36', 'heading_1' => 180, 'heading_2' => 360],
                ],
            ],
        ];
        $this->writeConfig($this->airports);

        return $cacheDir;
    }

    /**
     * Seed the list-diff scenario: five configured airports covering the
     * three list diff classes plus two phantom negatives that must stay out
     * of the report.
     *
     * 44a: NASR 14/32 serves live; OurAirports adds the water pair 16W/34W
     *      (list_added).
     * 45b: no NASR; OurAirports lettering drift 09L/27R + 09/27 collapses to
     *      one fused pair, so the live bare row disappears (list_removed).
     * 46c: NASR 14/32 at 5000 ft serves live; a named config runway with
     *      runway_length_ft 3000 wins the fused pair (list_changed).
     * 47p/48p: single-strip lettering and true parallels fuse to the same
     *      pairs they list; neither may appear in the report.
     *
     * Every airport carries geometry for all its pairs, so derived-segment
     * diagram additions cannot pollute the list assertions.
     *
     * @return string The cache directory.
     */
    private function seedListDiffScenario(): string
    {
        $cacheDir = $this->tmpDir . '/cache';
        @mkdir($cacheDir . '/nasr', 0755, true);
        @mkdir($cacheDir . '/runways', 0755, true);

        $this->nasr = [
            'schema_version' => NASR_APT_SCHEMA_VERSION,
            'airports' => [
                '44A' => $this->nasrAirport('44A'),
                '46C' => $this->nasrAirport('46C'),
            ],
        ];
        file_put_contents($cacheDir . '/nasr/nasr_apt_configured.json', json_encode($this->nasr));

        $this->runways = [
            'airports' => [
                '44A' => [
                    'segments' => [
                        $this->segment('14', '32'),
                        $this->segment('16W', '34W'),
                    ],
                    'display_runways' => [
                        $this->oaRunway('16W/34W', 4500, 'WATER'),
                    ],
                ],
                '45B' => [
                    'segments' => [
                        $this->segment('09L', '27R'),
                        $this->segment('09', '27'),
                    ],
                    'display_runways' => [
                        $this->oaRunway('09L/27R', 5000),
                        $this->oaRunway('09/27', 4800),
                    ],
                ],
                '47P' => [
                    'segments' => [
                        $this->segment('09L', '27R'),
                    ],
                    'display_runways' => [
                        $this->oaRunway('09L/27R', 5000),
                    ],
                ],
                '48P' => [
                    'segments' => [
                        $this->segment('09L', '27R'),
                        $this->segment('09R', '27L'),
                    ],
                    'display_runways' => [
                        $this->oaRunway('09L/27R', 5000),
                        $this->oaRunway('09R/27L', 4500),
                    ],
                ],
            ],
        ];
        file_put_contents($cacheDir . '/runways/runways_data.json', json_encode($this->runways));

        $declination = -14.0;
        $this->airports = [
            '44a' => [
                'name' => 'Union Added Field',
                'enabled' => true,
                'faa' => '44A',
                'lat' => 44.0,
                'lon' => -72.0,
                'magnetic_declination' => $declination,
            ],
            '45b' => [
                'name' => 'Lettering Drift Field',
                'enabled' => true,
                'faa' => '45B',
                'lat' => 45.0,
                'lon' => -72.0,
                'magnetic_declination' => $declination,
            ],
            '46c' => [
                'name' => 'Config Override Field',
                'enabled' => true,
                'faa' => '46C',
                'lat' => 46.0,
                'lon' => -72.0,
                'magnetic_declination' => $declination,
                'runway_length_ft' => 3000,
                'runways' => [
                    ['name' => '14/32'],
                ],
            ],
            '47p' => [
                'name' => 'Single Strip Lettered Field',
                'enabled' => true,
                'faa' => '47P',
                'lat' => 47.0,
                'lon' => -72.0,
                'magnetic_declination' => $declination,
            ],
            '48p' => [
                'name' => 'True Parallel Field',
                'enabled' => true,
                'faa' => '48P',
                'lat' => 48.0,
                'lon' => -72.0,
                'magnetic_declination' => $declination,
            ],
        ];
        $this->writeConfig($this->airports);

        return $cacheDir;
    }

    /**
     * @return array<string, mixed> NASR record with one 5000 ft 14/32 row
     */
    private function nasrAirport(string $arptId): array
    {
        return [
            'arpt_id' => $arptId,
            'lat' => 42.0,
            'lon' => -72.0,
            'runways' => [
                [
                    'rwy_id' => '14/32',
                    'length_ft' => 5000,
                    'width_ft' => 100,
                    'surface' => 'ASPH',
                    'condition' => 'GOOD',
                    'lights_code' => 'FULL',
                    'ends' => [
                        ['end_id' => '14', 'true_alignment' => null],
                        ['end_id' => '32', 'true_alignment' => null],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed> OurAirports display runway row
     */
    private function oaRunway(string $rwyId, int $lengthFt, string $surface = 'ASPH'): array
    {
        $ends = [];
        foreach (explode('/', $rwyId) as $end) {
            $ends[] = ['end_id' => $end];
        }

        return [
            'rwy_id' => $rwyId,
            'length_ft' => $lengthFt,
            'width_ft' => 100,
            'surface' => $surface,
            'lighted' => false,
            'closed' => false,
            'ends' => $ends,
        ];
    }

    /**
     * @return array<string, mixed> Merge-cache geometry segment
     */
    private function segment(string $leIdent, string $heIdent): array
    {
        return [
            'start' => [0.9, -0.035],
            'end' => [-0.9, 0.035],
            'le_ident' => $leIdent,
            'he_ident' => $heIdent,
            'ident_at_start' => $heIdent,
            'ident_at_end' => $leIdent,
            'source' => 'faa',
        ];
    }

    /**
     * Snapshot a cache tree: every file with its mtime and contents,
     * directories by name only, so a report run that writes, rewrites,
     * renames, or unlinks any file shows up as a difference.
     *
     * @return array<string, string>
     */
    private function snapshotCacheTree(string $dir): array
    {
        $tree = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $rel = substr($file->getPathname(), strlen($dir) + 1);
            if ($file->isDir()) {
                $tree[$rel . '/'] = 'dir';
            } else {
                $tree[$rel] = $file->isFile() ? filemtime($file->getPathname()) . ':' . (string) file_get_contents($file->getPathname()) : 'other';
            }
        }
        ksort($tree);

        return $tree;
    }

    /**
     * Write a temp airports.json from the repo test fixture (valid config
     * block) with the given airports. Returns the config path.
     */
    private function writeConfig(array $airports): string
    {
        $baseRaw = (string) file_get_contents($this->root . '/tests/Fixtures/airports.json.test');
        $base = json_decode($baseRaw, true);
        $this->assertIsArray($base, 'airports.json.test fixture must decode');
        $base['airports'] = $airports;

        $configPath = $this->tmpDir . '/airports.json';
        if (!is_dir($this->tmpDir)) {
            @mkdir($this->tmpDir, 0755, true);
        }
        file_put_contents($configPath, json_encode($base, JSON_PRETTY_PRINT));

        return $configPath;
    }

    /**
     * @param list<string> $args Script arguments; default JSON mode
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runReport(string $cacheDir, array $args = ['--json']): array
    {
        $configPath = $this->tmpDir . '/airports.json';

        $php = PHP_BINARY !== '' && PHP_BINARY !== false ? PHP_BINARY : 'php';
        $cmd = trim(sprintf(
            '%s %s %s',
            escapeshellarg($php),
            escapeshellarg($this->root . '/scripts/report-runway-fusion-diff.php'),
            implode(' ', array_map('escapeshellarg', $args))
        ));

        $env = array_merge($_ENV, [
            'TEST_CACHE_DIR' => $cacheDir,
            'CONFIG_PATH' => $configPath,
            'APP_ENV' => '',
        ]);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->root, $env);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $stdout, $stderr];
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}