<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/nasr/cache.php';
require_once __DIR__ . '/../../lib/runway-fusion.php';
require_once __DIR__ . '/../../lib/logger.php';

/**
 * build-runway-fusion.php worker: end-to-end build, not-due skip, and
 * fail-closed publish. Worker runs use the TEST_CACHE_DIR seam against a
 * disposable cache. The in-process publish-seam tests write the real
 * CACHE_RUNWAY_FUSION_FILE instead; the backup/restore helpers keep a
 * test stub from surviving there.
 */
class RunwayFusionWorkerTest extends TestCase
{
    private string $root;
    private string $tmpDir = '';
    /** Backup of the developer's real artifact while a seam test runs. */
    private ?string $backupRealArtifact = null;
    private bool $backedUpRealArtifact = false;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->tmpDir = sys_get_temp_dir() . '/aviationwx_fusion_worker_' . getmypid() . '_' . mt_rand();
        $this->assertDirectoryDoesNotExist($this->tmpDir);
        $this->backupRealArtifactFile();
    }

    protected function tearDown(): void
    {
        $this->restoreRealArtifactFile();
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    /**
     * The seam tests below write a stub artifact to CACHE_RUNWAY_FUSION_FILE,
     * and in the parent process that constant resolves to the developer's
     * real cache/runways/runway_fusion.json (bootstrap defines CACHE_BASE_DIR
     * from TEST_CACHE_DIR only when set, and phpunit.xml sets neither). The
     * bootstrap's cleanTestCache() already removes that file at startup under
     * APP_ENV=testing, so the backup branch is defensive; the unlink branch
     * is what keeps a test stub from surviving at the real path. Back the
     * real file up before touching it and put it back after, even when the
     * seed write fails mid-test.
     */
    private function backupRealArtifactFile(): void
    {
        if ($this->backedUpRealArtifact) {
            return;
        }

        $real = CACHE_RUNWAY_FUSION_FILE;
        if (is_file($real)) {
            $contents = @file_get_contents($real);
            if ($contents === false) {
                // Leave backedUpRealArtifact false: tearDown must not unlink a
                // real file it could not capture. Fail loudly instead.
                $this->fail("cannot read the real runway fusion artifact at {$real}; refusing to overwrite it");
            }
            $this->backupRealArtifact = $contents;
            $this->backedUpRealArtifact = true;
            return;
        }

        // No file: remember that, so tearDown removes whatever the test
        // leaves in its place instead of restoring one that never existed.
        $this->backupRealArtifact = null;
        $this->backedUpRealArtifact = true;
    }

    private function restoreRealArtifactFile(): void
    {
        if (!$this->backedUpRealArtifact) {
            return;
        }
        $this->backedUpRealArtifact = false;

        $real = CACHE_RUNWAY_FUSION_FILE;
        $dir = dirname($real);
        if (!is_dir($dir)) {
            // The seam test deleted the directory; recreate it so the
            // restore below has somewhere to land.
            if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $this->fail("cannot recreate cache directory {$dir} for artifact restore");
            }
        }

        if ($this->backupRealArtifact === null) {
            if (is_file($real) && !@unlink($real)) {
                $this->fail("cannot remove the test artifact at {$real}");
            }
            return;
        }

        if (file_put_contents($real, $this->backupRealArtifact) === false) {
            $this->fail("cannot restore the real runway fusion artifact at {$real}");
        }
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

        // The read path must accept what the worker wrote. The loader reads the
        // fixed CACHE_RUNWAY_FUSION_FILE, not a path argument, so copy the temp
        // artifact there and load it back. The decode above checks the bytes;
        // this checks the loader function itself accepts them, including its own
        // readability and schema validation. A future loader change that rejects
        // worker output fails here. The class-wide backup/restore in
        // setUp/tearDown puts the developer's real artifact back afterwards.
        $loaderPath = CACHE_RUNWAY_FUSION_FILE;
        $loaderDir = dirname($loaderPath);
        if (!is_dir($loaderDir) && !@mkdir($loaderDir, 0755, true) && !is_dir($loaderDir)) {
            $this->fail("cannot create {$loaderDir} for the loader read-through");
        }
        $this->assertTrue(
            copy($artifactPath, $loaderPath),
            'copying the worker artifact onto the loader path must succeed'
        );

        $loaded = runwayFusionLoadArtifact();
        $this->assertIsArray($loaded, 'runwayFusionLoadArtifact() must accept the worker output');
        $this->assertSame(RUNWAY_FUSION_SCHEMA_VERSION, $loaded['schema_version']);
        $this->assertArrayHasKey('42b', $loaded['airports']);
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

        // Build the rows a real worker pass would publish for this config, from
        // the same seeded cache files the worker reads. Passing real rows (not
        // []) lets the stable-side assertion below check the artifact content,
        // not just the built_at byte diff against the empty stub.
        $nasrPayload = json_decode((string) file_get_contents($cacheDir . '/nasr/nasr_apt.json'), true);
        $this->assertIsArray($nasrPayload, 'seeded NASR cache must decode');
        $runwaysData = json_decode((string) file_get_contents($cacheDir . '/runways/runways_data.json'), true);
        $this->assertIsArray($runwaysData, 'seeded runways cache must decode');
        $entryA = runwayFusionBuildAirportEntry('42b', $configA['airports']['42b'], $nasrPayload, $runwaysData);
        $this->assertIsArray($entryA, 'the fused 42b entry must build for the publish seam');
        $airportsOut = ['42b' => $entryA];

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

        // The config flips to B and its mtime is restored: the final gate
        // sees the same mtimes but different bytes. No try/finally cleanup here:
        // the class-wide tearDown restores the real artifact, so the stub this
        // test writes cannot survive it.
        $configB = $configA;
        $configB['airports']['42b']['runway_length_ft'] = 2300;
        file_put_contents($configPath, json_encode($configB, JSON_PRETTY_PRINT));
        $this->assertTrue(touch($configPath, (int) $stampsA['config_mtime']));
        $this->assertSame((int) $stampsA['config_mtime'], (int) filemtime($configPath));

        $exit = runwayFusionWorkerPublishIfStable($airportsOut, $stampsA, $configPath, $parsedShaA, '2026-10-01');
        $this->assertSame(1, $exit, 'a drifted build keeps the artifact and reports kept');
        $this->assertSame(
            $artifactBefore,
            (string) file_get_contents($artifactPath),
            'existing artifact must be preserved unchanged'
        );

        // Restore generation A: a stable publish replaces the artifact, and the
        // replacement must carry the fused rows, not the empty stub it replaced.
        file_put_contents($configPath, json_encode($configA, JSON_PRETTY_PRINT));
        $stampsStable = runwayFusionInputStamps($configPath);
        $this->assertSame(
            0,
            runwayFusionWorkerPublishIfStable($airportsOut, $stampsStable, $configPath, $stampsStable['config_sha'], '2026-10-01')
        );
        $published = json_decode((string) file_get_contents($artifactPath), true);
        $this->assertIsArray($published, 'the published artifact must decode');
        $this->assertArrayHasKey('42b', $published['airports']);
        $publishedKeys = [];
        foreach ($published['airports']['42b']['rows'] as $row) {
            $publishedKeys[] = $row['key'];
        }
        $this->assertContains('14/32', $publishedKeys);
        $this->assertContains('16W/34W', $publishedKeys);
        $this->assertNotSame(
            $artifactBefore,
            (string) file_get_contents($artifactPath),
            'a stable publish must land a new artifact'
        );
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
            // Restore write access before the class-wide tearDown writes the
            // real artifact back. The artifact itself is restored there, not
            // here, so the stub this test seeded cannot survive it.
            @chmod($dir, 0755);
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

    public function testWorker_ConfigChangedDuringLoad_KeepsExistingArtifact(): void
    {
        // The config changed between the loadConfig() parse and the stamp
        // read: the digest check must abort the build, log both digests, and
        // leave the existing artifact untouched. The mutation seam appends
        // to the config after the parse, which is what a deploy landing
        // mid-run looks like to the digest comparison.
        $cacheDir = $this->seedWorkerInputs();
        $artifactBefore = $this->seedStaleArtifact($cacheDir);
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, null, [
            'RUNWAY_FUSION_TEST_MUTATE_CONFIG' => '1',
        ], $logDir);

        $this->assertSame(0, $exitCode, "a drifted config must abort cleanly:\n{$stdout}\n{$stderr}");

        $log = (string) file_get_contents($logDir . '/app.log');
        $entry = $this->findLogEntry($log, 'runway_fusion: config changed during load; keeping existing artifact');
        $this->assertIsArray($entry, 'the abort must be logged with both digests');
        $this->assertSame('warning', $entry['level']);
        $this->assertIsString($entry['context']['parsed_sha']);
        $this->assertIsString($entry['context']['stamp_sha']);
        $this->assertNotSame(
            $entry['context']['parsed_sha'],
            $entry['context']['stamp_sha'],
            'the mutated config must differ from the bytes loadConfig() parsed'
        );
        $this->assertStringNotContainsString('runway_fusion: wrote artifact', $log);

        $this->assertSame(
            $artifactBefore,
            (string) file_get_contents($cacheDir . '/runways/runway_fusion.json'),
            'the aborted build must leave the existing artifact byte-identical'
        );
    }

    public function testWorker_InputDriftDuringBuild_KeepsExistingArtifact(): void
    {
        // An input moves between the post-load stamp read and the drift
        // re-read after the input pass: the worker must keep the existing
        // artifact and exit 0. The seam touches the NASR cache mid-run; the
        // mtime is aged out first so the touch definitely changes the stamp
        // (filemtime is whole seconds).
        $cacheDir = $this->seedWorkerInputs();
        $nasrPath = $cacheDir . '/nasr/nasr_apt.json';
        $this->assertTrue(touch($nasrPath, time() - 7200));
        clearstatcache(true, $nasrPath);
        $this->assertLessThan(
            time() - 3600,
            (int) filemtime($nasrPath),
            'the NASR mtime must age out before the run so the seam touch registers'
        );
        $artifactBefore = $this->seedStaleArtifact($cacheDir);
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, null, [
            'RUNWAY_FUSION_TEST_TOUCH_NASR' => '1',
        ], $logDir);

        $this->assertSame(0, $exitCode, "a drifted input must abort cleanly:\n{$stdout}\n{$stderr}");

        $log = (string) file_get_contents($logDir . '/app.log');
        $entry = $this->findLogEntry($log, 'runway_fusion: input changed during build; keeping existing artifact');
        $this->assertIsArray($entry, 'the drift must be logged with the changed stamp');
        $this->assertSame('warning', $entry['level']);
        $this->assertSame('nasr_apt_mtime', $entry['context']['changed']);
        $this->assertStringNotContainsString('runway_fusion: wrote artifact', $log);

        $this->assertSame(
            $artifactBefore,
            (string) file_get_contents($cacheDir . '/runways/runway_fusion.json'),
            'the drifted build must leave the existing artifact byte-identical'
        );
    }

    public function testWorker_BuildsWithoutOfficialRowsWhenNasrCacheMissing(): void
    {
        // A missing NASR APT cache fails open: the worker logs a warning and
        // builds from the merge cache alone. The rows carry the OurAirports
        // source and no official row survives.
        $cacheDir = $this->seedWorkerInputs();
        $this->assertTrue(unlink($cacheDir . '/nasr/nasr_apt.json'));
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, null, [], $logDir);

        $this->assertSame(0, $exitCode, "a missing NASR cache must fail open:\n{$stdout}\n{$stderr}");

        $log = (string) file_get_contents($logDir . '/app.log');
        $entry = $this->findLogEntry($log, 'runway_fusion: NASR APT cache missing; building without official rows');
        $this->assertIsArray($entry, 'the missing NASR cache must be logged');
        $this->assertSame('warning', $entry['level']);

        $artifact = json_decode((string) file_get_contents($cacheDir . '/runways/runway_fusion.json'), true);
        $this->assertIsArray($artifact);
        $this->assertArrayHasKey('42b', $artifact['airports']);
        $byKey = [];
        foreach ($artifact['airports']['42b']['rows'] as $row) {
            $byKey[$row['key']] = $row;
        }
        $this->assertCount(2, $byKey);
        $this->assertSame('ourairports', $byKey['14/32']['source']);
        $this->assertSame('ourairports', $byKey['16W/34W']['source']);
    }

    public function testWorker_BuildsWithoutOurAirportsRowsWhenMergeCacheMissing(): void
    {
        // A missing runways merge cache fails open too: the worker logs an
        // info line and builds from the NASR cache alone. The rows carry the
        // NASR source and no OurAirports row or geometry survives.
        $cacheDir = $this->seedWorkerInputs();
        $this->assertTrue(unlink($cacheDir . '/runways/runways_data.json'));
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, null, [], $logDir);

        $this->assertSame(0, $exitCode, "a missing merge cache must fail open:\n{$stdout}\n{$stderr}");

        $log = (string) file_get_contents($logDir . '/app.log');
        $entry = $this->findLogEntry($log, 'runway_fusion: runways merge cache missing; building without OurAirports rows or geometry');
        $this->assertIsArray($entry, 'the missing merge cache must be logged');
        $this->assertSame('info', $entry['level']);

        $artifact = json_decode((string) file_get_contents($cacheDir . '/runways/runway_fusion.json'), true);
        $this->assertIsArray($artifact);
        $this->assertArrayHasKey('42b', $artifact['airports']);
        $byKey = [];
        foreach ($artifact['airports']['42b']['rows'] as $row) {
            $byKey[$row['key']] = $row;
        }
        $this->assertCount(2, $byKey);
        $this->assertSame('nasr', $byKey['14/32']['source']);
        $this->assertSame('nasr', $byKey['16W/34W']['source']);
    }

    public function testWorker_StampsNasrEffectiveDateFromNasrMeta(): void
    {
        // The configured NASR slice carries no cycle date, so the worker
        // stamps the artifact from NASR meta. The meta date differs from the
        // full cache's, which pins meta as the source: a regression that
        // dropped the stamp, or that read the full cache's date, shows up
        // here.
        $cacheDir = $this->seedWorkerInputs();
        $written = file_put_contents($cacheDir . '/nasr/nasr_meta.json', json_encode([
            'effective_date' => '2026-11-15',
        ]));
        $this->assertNotFalse($written, 'meta rewrite must succeed');

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir);

        $this->assertSame(0, $exitCode, "worker failed:\n{$stdout}\n{$stderr}");
        $artifact = json_decode((string) file_get_contents($cacheDir . '/runways/runway_fusion.json'), true);
        $this->assertIsArray($artifact);
        $this->assertSame('2026-11-15', $artifact['nasr_effective_date']);
    }

    public function testWorker_NasrEffectiveDateStaysNullWhenMetaCarriesNone(): void
    {
        // No cycle date in NASR meta: the stamped date stays null and the
        // build still publishes. The date is informational; a missing one
        // must not fail the build or fall back to the full cache's date.
        $cacheDir = $this->seedWorkerInputs();
        $written = file_put_contents($cacheDir . '/nasr/nasr_meta.json', json_encode([
            'fetched_at' => '2026-11-15T00:00:00Z',
        ]));
        $this->assertNotFalse($written, 'meta rewrite must succeed');

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir);

        $this->assertSame(0, $exitCode, "worker failed:\n{$stdout}\n{$stderr}");
        $artifact = json_decode((string) file_get_contents($cacheDir . '/runways/runway_fusion.json'), true);
        $this->assertIsArray($artifact);
        $this->assertNull($artifact['nasr_effective_date']);
    }

    public function testWorker_FailsClosed_KeepsExistingArtifact(): void
    {
        // The fail-closed half of the guard: when no airport produces rows,
        // the worker must not just avoid a new write, it must leave the
        // existing artifact byte-identical. The seam takes the only airport
        // down; the pre-seeded stale artifact forces the rebuild decision to
        // run before the guard fires.
        $cacheDir = $this->seedWorkerInputs();
        $artifactBefore = $this->seedStaleArtifact($cacheDir);
        $logDir = $this->tmpDir . '/logs';
        @mkdir($logDir, 0755, true);

        [$exitCode, $stdout, $stderr] = $this->runWorker($cacheDir, null, [
            'RUNWAY_FUSION_TEST_FAIL_AIRPORT' => '42b',
        ], $logDir);

        $this->assertSame(1, $exitCode, "worker must fail closed:\n{$stdout}\n{$stderr}");

        $log = (string) file_get_contents($logDir . '/app.log');
        $entry = $this->findLogEntry($log, 'runway_fusion: no configured airport produced rows; keeping existing artifact');
        $this->assertIsArray($entry, 'the fail-closed guard must be logged');
        $this->assertSame('error', $entry['level']);
        $this->assertSame(1, $entry['context']['config_airport_count']);

        $this->assertSame(
            $artifactBefore,
            (string) file_get_contents($cacheDir . '/runways/runway_fusion.json'),
            'the failed build must leave the existing artifact byte-identical'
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
     * Seed a stale runway_fusion artifact (older than RUNWAY_FUSION_MAX_AGE
     * with empty input stamps) so the next worker run treats it as due for a
     * rebuild. Returns the exact bytes so a keep-path test can assert the
     * existing artifact was left byte-identical.
     */
    private function seedStaleArtifact(string $cacheDir): string
    {
        $artifactPath = $cacheDir . '/runways/runway_fusion.json';
        $seedWritten = file_put_contents($artifactPath, json_encode([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - RUNWAY_FUSION_MAX_AGE - 3600,
            'inputs' => [],
            'nasr_effective_date' => '2026-10-01',
            'airports' => [],
        ]));
        $this->assertNotFalse($seedWritten, 'seed artifact write must succeed');

        return (string) file_get_contents($artifactPath);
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
