<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/nasr/cache.php';
require_once __DIR__ . '/../../lib/runway-fusion.php';
require_once __DIR__ . '/../../lib/logger.php';

/**
 * build-runway-fusion.php worker: end-to-end build, not-due skip, and
 * fail-closed publish against a disposable cache (TEST_CACHE_DIR seam).
 */
class RunwayFusionWorkerTest extends TestCase
{
    private string $root;
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->tmpDir = sys_get_temp_dir() . '/aviationwx_fusion_worker_' . getmypid() . '_' . mt_rand();
        $this->assertDirectoryDoesNotExist($this->tmpDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    public function testWorker_BuildsArtifactFromNasrAndMergeCache(): void
    {
        $cacheDir = $this->seedWorkerInputs();

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir);

        $this->assertSame(0, $exitCode, "worker failed:\n{$stdout}\n{$stderr}");

        $artifactPath = $cacheDir . '/runways/runway_fusion.json';
        $this->assertFileExists($artifactPath);

        $artifact = json_decode((string) file_get_contents($artifactPath), true);
        $this->assertIsArray($artifact);
        $this->assertSame(1, $artifact['schema_version']);
        $this->assertSame('2026-10-01', $artifact['nasr_effective_date']);
        $this->assertArrayHasKey('42b', $artifact['airports']);

        $entry = $artifact['airports']['42b'];
        $byKey = [];
        foreach ($entry['rows'] as $row) {
            $byKey[$row['key']] = $row;
        }
        $this->assertCount(2, $byKey);
        $this->assertSame('nasr', $byKey['14/32']['source']);
        $this->assertSame('2026-10-01', $byKey['14/32']['effective_date']);
        $this->assertTrue($byKey['16W/34W']['is_water']);

        // 14/32 has FAA geometry; only the water strip derives a segment.
        $this->assertCount(1, $entry['segments']);
        $this->assertSame('16W', $entry['segments'][0]['le_ident']);
        $this->assertTrue($entry['segments'][0]['water']);
    }

    public function testWorker_SkipsRebuildWhenArtifactCurrent(): void
    {
        $cacheDir = $this->seedWorkerInputs();

        [$exitCode] = $this->runWorker($cacheDir);
        $this->assertSame(0, $exitCode);

        $artifactPath = $cacheDir . '/runways/runway_fusion.json';
        $this->assertFileExists($artifactPath);

        // Age the file mtime (the policy keys off built_at and input stamps,
        // not the file mtime): a skip leaves it untouched, a rebuild rewrites.
        $agedMtime = time() - 100;
        $this->assertTrue(touch($artifactPath, $agedMtime, $agedMtime));

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir);
        $this->assertSame(0, $exitCode, "worker failed on second run:\n{$stdout}\n{$stderr}");

        $this->assertSame(
            $agedMtime,
            (int) filemtime($artifactPath),
            'second run must not rewrite a current artifact'
        );
    }

    public function testWorker_RebuildsOnSameMtimeConfigChange(): void
    {
        // A redeploy that rewrites airports.json and restores the mtime is
        // invisible to the every-mtime comparison, so the rebuild must fall
        // back to the config sha. This is the worker-side pair of the gate's
        // same-mtime semantic: build with A, flip to B at A's mtime, and the
        // next run must rebuild and land B's row.
        $cacheDir = $this->seedWorkerInputs();
        $configPath = $this->tmpDir . '/airports.json';

        [$exitCodeA, $stdoutA, $stderrA] = $this->runWorker($cacheDir);
        $this->assertSame(0, $exitCodeA, "worker failed on A:\n{$stdoutA}\n{$stderrA}");

        $artifactPath = $cacheDir . '/runways/runway_fusion.json';
        $artifactA = json_decode((string) file_get_contents($artifactPath), true);
        $this->assertIsArray($artifactA);
        $mtimeA = $artifactA['inputs']['config_mtime'];
        $this->assertIsInt($mtimeA);

        $config = json_decode((string) file_get_contents($configPath), true);
        $this->assertIsArray($config);
        $config['airports']['42b']['runway_length_ft'] = 2300;
        $config['airports']['42b']['runways'] = [
            ['name' => '14/32', 'heading_1' => 140, 'heading_2' => 320],
        ];
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT));
        $this->assertTrue(touch($configPath, $mtimeA));
        $this->assertSame($mtimeA, (int) filemtime($configPath));

        [$exitCodeB, $stdoutB, $stderrB] = $this->runWorker($cacheDir);
        $this->assertSame(0, $exitCodeB, "worker failed on B:\n{$stdoutB}\n{$stderrB}");

        $artifactB = json_decode((string) file_get_contents($artifactPath), true);
        $this->assertIsArray($artifactB);
        $this->assertNotSame($artifactA['inputs']['config_sha'], $artifactB['inputs']['config_sha']);
        $this->assertSame($mtimeA, $artifactB['inputs']['config_mtime'], 'same mtime must still rebuild via sha');

        $byKey = [];
        foreach ($artifactB['airports']['42b']['rows'] as $row) {
            $byKey[$row['key']] = $row;
        }
        $this->assertSame(2300, $byKey['14/32']['config']['length_ft']);
    }

    public function testWorkerPublish_SameMtimeFlipBetweenPostLoadAndFinalGate_KeepsExistingArtifact(): void
    {
        // The publish seam is the exact function the worker calls after the
        // build loop. Drive it with the post-load baseline, then flip the
        // config to a new generation at the same mtime (as if the deploy
        // landed while the loop ran) and re-check what happens on disk.
        $cacheDir = $this->seedWorkerInputs();
        $configPath = $this->tmpDir . '/airports.json';

        $configA = json_decode((string) file_get_contents($configPath), true);
        $this->assertIsArray($configA, 'worker config must decode');
        $stampsA = runwayFusionInputStamps($configPath);
        $parsedShaA = $stampsA['config_sha'] ?? null;
        $this->assertIsString($parsedShaA, 'config sha must be available');

        $artifactPath = CACHE_RUNWAY_FUSION_FILE;
        $dir = dirname($artifactPath);
        // Fail, not skip: a silent skip here reports green with zero
        // coverage, same rule as the write-failure tests below.
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->fail("cannot create {$dir}");
        }
        // A pre-existing artifact from generation A sits on disk.
        $this->assertTrue(runwayFusionWriteArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - 60,
            'inputs' => $stampsA,
            'nasr_effective_date' => '2026-10-01',
            'airports' => [],
        ]));
        $artifactBefore = (string) file_get_contents($artifactPath);

        try {
            // The config flips to B and its mtime is restored: the final gate
            // sees the same mtimes but different bytes.
            $configB = $configA;
            $configB['airports']['42b']['runway_length_ft'] = 2300;
            file_put_contents($configPath, json_encode($configB, JSON_PRETTY_PRINT));
            $this->assertTrue(touch($configPath, (int) $stampsA['config_mtime']));
            $this->assertSame((int) $stampsA['config_mtime'], (int) filemtime($configPath));

            $exit = runwayFusionWorkerPublishIfStable([], $stampsA, $configPath, $parsedShaA, '2026-10-01');
            $this->assertSame(1, $exit, 'a drifted build keeps the artifact and reports kept');
            $this->assertSame(
                $artifactBefore,
                (string) file_get_contents($artifactPath),
                'existing artifact must be preserved unchanged'
            );

            // Restore generation A: a stable publish replaces the artifact.
            file_put_contents($configPath, json_encode($configA, JSON_PRETTY_PRINT));
            $stampsStable = runwayFusionInputStamps($configPath);
            $this->assertSame(
                0,
                runwayFusionWorkerPublishIfStable([], $stampsStable, $configPath, $stampsStable['config_sha'], '2026-10-01')
            );
            $this->assertNotSame(
                $artifactBefore,
                (string) file_get_contents($artifactPath),
                'a stable publish must land a new artifact'
            );
        } finally {
            @unlink($artifactPath);
        }
    }

    public function testWorkerPublish_WriteFailure_Returns2AndKeepsExistingArtifact(): void
    {
        // The publish seam must report a failed artifact write as 2 and leave
        // the existing artifact untouched, so a transient disk problem cannot
        // clobber a good inventory. Force the disk-level failure by making the
        // artifact directory read-only: the atomic write's temp-file create
        // fails, runwayFusionWriteArtifact returns false, and the publish gate
        // has already passed (inputs are stable), so the write is the only
        // thing that can fail.
        $cacheDir = $this->seedWorkerInputs();
        $configPath = $this->tmpDir . '/airports.json';

        $stamps = runwayFusionInputStamps($configPath);
        $parsedSha = $stamps['config_sha'] ?? null;
        $this->assertIsString($parsedSha, 'config sha must be available');

        $artifactPath = CACHE_RUNWAY_FUSION_FILE;
        $dir = dirname($artifactPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            // Fail, not skip: a silent skip here reports green with zero
            // coverage of the write-failure path this test exists to pin.
            $this->fail("cannot create {$dir}");
        }
        // A pre-existing artifact from a previous successful build.
        $this->assertTrue(runwayFusionWriteArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - 60,
            'inputs' => $stamps,
            'nasr_effective_date' => '2026-10-01',
            'airports' => [],
        ]));
        $artifactBefore = (string) file_get_contents($artifactPath);

        // Read-only dir: the writer's temp-file create is the failure point.
        // Fail, not skip: if the fault injection cannot be applied the test
        // proves nothing, and CI must see that loudly instead of green.
        if (!@chmod($dir, 0555)) {
            $this->fail("cannot make {$dir} read-only; write-failure coverage would evaporate silently");
        }
        try {
            $status = runwayFusionWorkerPublishIfStable([], $stamps, $configPath, $parsedSha, '2026-10-01');
            $this->assertSame(2, $status, 'a failed artifact write must report 2');
            $this->assertSame(
                $artifactBefore,
                (string) file_get_contents($artifactPath),
                'a failed write must leave the existing artifact byte-identical'
            );
        } finally {
            @chmod($dir, 0755);
            @unlink($artifactPath);
        }
    }

    public function testWorker_WriteFailure_Exits1AndKeepsExistingArtifact(): void
    {
        // Worker-level counterpart of the in-process write-failure test: the
        // artifact directory goes read-only, runwayFusionWriteArtifact()'s
        // temp-file create fails, and the worker must surface the failure as
        // exit 1 with a stderr line while the previous artifact stays
        // byte-identical. The seed artifact is older than
        // RUNWAY_FUSION_MAX_AGE so the rebuild actually runs.
        $cacheDir = $this->seedWorkerInputs();

        $artifactPath = $cacheDir . '/runways/runway_fusion.json';
        // Seed directly: the worker resolves CACHE_RUNWAY_FUSION_FILE from
        // TEST_CACHE_DIR, not the in-process constant.
        $seedWritten = file_put_contents($artifactPath, json_encode([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - RUNWAY_FUSION_MAX_AGE - 3600,
            'inputs' => [],
            'nasr_effective_date' => '2026-10-01',
            'airports' => [],
        ]));
        $this->assertNotFalse($seedWritten, 'seed artifact write must succeed');
        $artifactBefore = (string) file_get_contents($artifactPath);

        $dir = dirname($artifactPath);
        // Same rule as the in-process test: an unappliable fault injection
        // must fail loudly, not skip to a green run.
        if (!@chmod($dir, 0555)) {
            $this->fail("cannot make {$dir} read-only; write-failure coverage would evaporate silently");
        }
        try {
            [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir);

            $this->assertSame(1, $exitCode, "worker must fail on a write error:\n{$stdout}\n{$stderr}");
            $this->assertStringContainsString('build-runway-fusion: failed to write artifact', $stderr);
            $this->assertSame(
                $artifactBefore,
                (string) file_get_contents($artifactPath),
                'a failed write must leave the existing artifact byte-identical'
            );
        } finally {
            @chmod($dir, 0755);
        }
    }

    public function testWorker_FailsClosedWhenNoAirportProducesRows(): void
    {
        $cacheDir = $this->tmpDir . '/cache';
        $configPath = $this->writeConfig(['emptyfield' => [
            'name' => 'Empty Field',
            'enabled' => true,
            'lat' => 35.0,
            'lon' => -100.0,
        ]]);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, $configPath);

        $this->assertSame(1, $exitCode, "worker must fail closed without rows:\n{$stdout}\n{$stderr}");
        $this->assertFileDoesNotExist($cacheDir . '/runways/runway_fusion.json');
    }

    public function testWorker_IsolatesPerAirportBuildFailure(): void
    {
        // A throw inside runwayFusionBuildAirportEntry() for one airport must
        // not take down the batch: the failing airport is skipped and logged,
        // the rest still publish, and the worker exits 0.
        //
        // zzz is listed first so the worker hits the failure before the good
        // airport. If the catch ever stopped iteration, 42b would be missing
        // and the assertion below would catch it.
        $cacheDir = $this->seedWorkerInputs();
        $configPath = $this->writeConfig([
            'zzz' => [
                'name' => 'Failing Field',
                'enabled' => true,
                'lat' => 35.0,
                'lon' => -100.0,
            ],
            '42b' => [
                'name' => 'Goodspeed Airport',
                'enabled' => true,
                'faa' => '42B',
                'ourairports_ident' => '42B',
                'lat' => 41.44565444,
                'lon' => -72.4556425,
                'elevation_ft' => 9,
                'magnetic_declination' => -14.0,
            ],
        ]);
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, $configPath, [
            'RUNWAY_FUSION_TEST_FAIL_AIRPORT' => 'zzz',
        ], $logDir);

        $this->assertSame(0, $exitCode, "worker must survive a per-airport failure:\n{$stdout}\n{$stderr}");

        $artifactPath = $cacheDir . '/runways/runway_fusion.json';
        $this->assertFileExists($artifactPath);
        $artifact = json_decode((string) file_get_contents($artifactPath), true);
        $this->assertIsArray($artifact);
        $this->assertArrayHasKey('42b', $artifact['airports']);
        $this->assertArrayNotHasKey('zzz', $artifact['airports']);

        $log = (string) file_get_contents($logDir . '/app.log');
        $entry = $this->findLogEntry($log, 'runway_fusion: airport build failed; continuing with remaining airports');
        $this->assertIsArray($entry, 'failure must be logged with the airport id and exception');
        $this->assertSame('error', $entry['level']);
        $this->assertSame('zzz', $entry['context']['airport']);
        $this->assertSame('simulated runway fusion failure', $entry['context']['error']);
    }

    public function testWorker_SkipsSourcelessAirportWithoutError(): void
    {
        // An airport no source can produce a row for (no NASR match, no merge
        // cache slice, no manual runways) makes runwayFusionBuildAirportEntry()
        // return null. The worker skips it silently: the good airport still
        // publishes, exit 0, and nothing is logged for the null airport. That
        // is the null path's contract; the throw path
        // (RUNWAY_FUSION_TEST_FAIL_AIRPORT) logs an error instead.
        //
        // emptyfield is listed first so the worker hits the null return before
        // the good airport.
        $cacheDir = $this->seedWorkerInputs();
        $configPath = $this->writeConfig([
            'emptyfield' => [
                'name' => 'Empty Field',
                'enabled' => true,
                'lat' => 35.0,
                'lon' => -100.0,
            ],
            '42b' => [
                'name' => 'Goodspeed Airport',
                'enabled' => true,
                'faa' => '42B',
                'ourairports_ident' => '42B',
                'lat' => 41.44565444,
                'lon' => -72.4556425,
                'elevation_ft' => 9,
                'magnetic_declination' => -14.0,
            ],
        ]);
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, $configPath, [], $logDir);

        $this->assertSame(0, $exitCode, "worker must skip a sourceless airport:\n{$stdout}\n{$stderr}");

        $artifactPath = $cacheDir . '/runways/runway_fusion.json';
        $this->assertFileExists($artifactPath);
        $artifact = json_decode((string) file_get_contents($artifactPath), true);
        $this->assertIsArray($artifact);
        $this->assertArrayHasKey('42b', $artifact['airports']);
        $this->assertArrayNotHasKey('emptyfield', $artifact['airports']);

        $logPath = $logDir . '/app.log';
        $this->assertFileExists($logPath, 'the worker must produce its structured log');
        $log = (string) file_get_contents($logPath);

        // Positive control first: the build published, so the worker logs
        // 'wrote artifact' with the airport count. Without this the negative
        // assertions below pass vacuously on a missing or empty log (a broken
        // AVIATIONWX_LOG_DIR would hide every entry). The count also proves
        // the sourceless airport was skipped: one of two configured airports.
        $built = $this->findLogEntry($log, 'runway_fusion: wrote artifact');
        $this->assertIsArray($built, 'the successful build must be logged');
        $this->assertSame('info', $built['level']);
        $this->assertSame(1, $built['context']['airport_count']);

        // The substring checks only forbid two literals: a log line for the
        // null airport that names neither would slip through. Pin the whole
        // message set instead. The success path legitimately logs the config
        // load (the publish seam re-reads the config to re-verify the bytes,
        // so it appears twice) plus the artifact write; any other message
        // means the null path started talking.
        $lines = array_values(array_filter(
            explode("\n", $log),
            static fn (string $line): bool => trim($line) !== ''
        ));
        $allowed = ['config loaded', 'runway_fusion: wrote artifact'];
        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            $this->assertIsArray($entry, "log line must be JSON: {$line}");
            $this->assertContains(
                $entry['message'] ?? null,
                $allowed,
                "unexpected log entry for the sourceless run: {$line}"
            );
        }

        $this->assertStringNotContainsString('airport build failed', $log);
        $this->assertStringNotContainsString('emptyfield', $log);
    }

    public function testWorker_FailsClosedWhenEveryAirportFails(): void
    {
        // If the seam takes every airport down, the batch is empty and the
        // publish guard must still fail closed: exit 1, no artifact.
        $cacheDir = $this->seedWorkerInputs();
        $configPath = $this->writeConfig([
            '42b' => [
                'name' => 'Goodspeed Airport',
                'enabled' => true,
                'faa' => '42B',
                'ourairports_ident' => '42B',
                'lat' => 41.44565444,
                'lon' => -72.4556425,
                'elevation_ft' => 9,
                'magnetic_declination' => -14.0,
            ],
            'zzz' => [
                'name' => 'Failing Field',
                'enabled' => true,
                'lat' => 35.0,
                'lon' => -100.0,
            ],
        ]);
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, $configPath, [
            'RUNWAY_FUSION_TEST_FAIL_AIRPORT' => '42b, zzz',
        ], $logDir);

        $this->assertSame(1, $exitCode, "worker must fail closed when no airport survives:\n{$stdout}\n{$stderr}");
        $this->assertFileDoesNotExist($cacheDir . '/runways/runway_fusion.json');

        $log = (string) file_get_contents($logDir . '/app.log');
        $this->assertStringContainsString(
            'runway_fusion: no configured airport produced rows; keeping existing artifact',
            $log
        );
    }

    // --- Helpers ------------------------------------------------------------

    /**
     * Seed the temp cache with a NASR full cache and a runways merge cache
     * for 42B, and a config with one enabled 42B airport. Returns the cache
     * directory.
     */
    private function seedWorkerInputs(): string
    {
        $cacheDir = $this->tmpDir . '/cache';
        @mkdir($cacheDir . '/nasr', 0755, true);
        @mkdir($cacheDir . '/runways', 0755, true);

        $nasr = [
            'schema_version' => NASR_APT_SCHEMA_VERSION,
            'effective_date' => '2026-10-01',
            'airports' => [
                '42B' => [
                    'arpt_id' => '42B',
                    'icao_id' => null,
                    'notam_id' => 'BDR',
                    'elev_ft' => 9,
                    'lat' => 41.44565444,
                    'lon' => -72.4556425,
                    'mag_declination_deg' => -14.0,
                    'mag_declination_year' => 1985,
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
        file_put_contents($cacheDir . '/nasr/nasr_apt.json', json_encode($nasr));

        // Meta as the fetch worker leaves it: the configured slice carries no
        // cycle date, so the fusion worker reads it from here.
        file_put_contents($cacheDir . '/nasr/nasr_meta.json', json_encode([
            'effective_date' => '2026-10-01',
        ]));

        $runways = [
            'airports' => [
                '42B' => [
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
                    'display_runways' => [
                        [
                            'rwy_id' => '14/32',
                            'length_ft' => 2120,
                            'width_ft' => 50,
                            'surface' => 'ASPH',
                            'lighted' => true,
                            'closed' => false,
                            'ends' => [['end_id' => '14'], ['end_id' => '32']],
                        ],
                        [
                            'rwy_id' => '16W/34W',
                            'length_ft' => 4500,
                            'width_ft' => 1000,
                            'surface' => 'WATER',
                            'lighted' => false,
                            'closed' => false,
                            'ends' => [['end_id' => '16W'], ['end_id' => '34W']],
                        ],
                    ],
                ],
            ],
        ];
        file_put_contents($cacheDir . '/runways/runways_data.json', json_encode($runways));

        $this->writeConfig(['42b' => [
            'name' => 'Goodspeed Airport',
            'enabled' => true,
            'faa' => '42B',
            'ourairports_ident' => '42B',
            'lat' => 41.44565444,
            'lon' => -72.4556425,
            'elevation_ft' => 9,
            'magnetic_declination' => -14.0,
        ]]);

        return $cacheDir;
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
     * @param array<string, string> $extraEnv Extra environment for the worker
     * @param string|null $logDir When set, a prelude defines AVIATIONWX_LOG_DIR
     *   so the worker's structured logs land in a temp file the test can read.
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runWorker(string $cacheDir, ?string $configPath = null, array $extraEnv = [], ?string $logDir = null): array
    {
        if ($configPath === null) {
            $configPath = $this->tmpDir . '/airports.json';
        }

        $php = PHP_BINARY !== '' && PHP_BINARY !== false ? PHP_BINARY : 'php';
        $script = escapeshellarg($this->root . '/scripts/build-runway-fusion.php');

        $prepend = null;
        if ($logDir !== null) {
            $prepend = $this->tmpDir . '/worker_prepend.php';
            $prependBody = '<?php' . PHP_EOL
                . 'define(\'AVIATIONWX_LOG_DIR\', ' . var_export($logDir, true) . ');' . PHP_EOL;
            file_put_contents($prepend, $prependBody);
            $cmd = escapeshellarg($php)
                . ' -d auto_prepend_file=' . escapeshellarg($prepend)
                . ' ' . $script;
        } else {
            $cmd = escapeshellarg($php) . ' ' . $script;
        }

        $env = array_merge($_ENV, [
            'TEST_CACHE_DIR' => $cacheDir,
            'CONFIG_PATH' => $configPath,
            'APP_ENV' => '',
        ], $extraEnv);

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
        $exitCode = proc_close($proc);

        if ($prepend !== null) {
            @unlink($prepend);
        }

        return [$exitCode, $stdout, $stderr];
    }

    /**
     * Decode the JSONL log and return the first entry whose message matches.
     */
    private function findLogEntry(string $log, string $message): ?array
    {
        foreach (explode("\n", $log) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $entry = json_decode($line, true);
            if (is_array($entry) && ($entry['message'] ?? null) === $message) {
                return $entry;
            }
        }
        return null;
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
