<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/status-checks.php';
require_once __DIR__ . '/../../lib/runway-fusion.php';
require_once __DIR__ . '/../Helpers/HidesFileAsideTrait.php';

/**
 * Unit tests for checkRunwayFusionHealth() and its non-test cached path
 * (status page inventory sanity).
 *
 * The test environment's cache dir may hold a leftover runways merge cache
 * (gitignored); tests that pin "input absent" semantics move it aside.
 */
final class StatusChecksRunwayFusionHealthTest extends TestCase
{
    use HidesFileAsideTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $base = dirname(CACHE_RUNWAY_FUSION_FILE);
        if (!is_dir($base)) {
            @mkdir($base, 0755, true);
        }
        if (is_file(CACHE_RUNWAY_FUSION_FILE)) {
            @unlink(CACHE_RUNWAY_FUSION_FILE);
        }
    }

    protected function tearDown(): void
    {
        if (is_file(CACHE_RUNWAY_FUSION_FILE)) {
            @unlink(CACHE_RUNWAY_FUSION_FILE);
        }
        parent::tearDown();
    }

    public function testHealth_MissingFile_ReturnsDegraded(): void
    {
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('not present', $h['message']);
    }

    public function testHealth_InvalidJson_ReturnsDegraded(): void
    {
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, '{not json');
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('valid JSON', $h['message']);
    }

    public function testHealth_JsonScalarRoot_ReturnsDegraded(): void
    {
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, '"not-an-object"');
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('not an object', $h['message']);
    }

    public function testHealth_SchemaMismatch_ReturnsDegraded(): void
    {
        $this->writeArtifact(['schema_version' => 99]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('schema version', $h['message']);
    }

    public function testHealth_MissingAirportsMap_ReturnsDegraded(): void
    {
        file_put_contents(
            CACHE_RUNWAY_FUSION_FILE,
            json_encode(['schema_version' => RUNWAY_FUSION_SCHEMA_VERSION])
        );
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('airports map', $h['message']);
    }

    public function testHealth_MissingBuiltAt_ReturnsDegraded(): void
    {
        file_put_contents(
            CACHE_RUNWAY_FUSION_FILE,
            json_encode([
                'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
                'airports' => [],
            ])
        );
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('built_at', $h['message']);
    }

    public function testHealth_FreshArtifact_ReturnsOperational(): void
    {
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - 60,
            'inputs' => $this->truthStamps(),
            'nasr_effective_date' => '2026-10-01',
            'airports' => ['42b' => ['rows' => [], 'segments' => [], 'calm_wind' => null]],
        ]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('operational', $h['status']);
        $this->assertStringContainsString('1 airports fused', $h['message']);
        $this->assertStringContainsString('2026-10-01', $h['message']);
        $this->assertSame('2026-10-01', $h['details']['effective_date']);
        $this->assertSame(1, $h['details']['airport_count']);
        // The reference-data health consumer reads local_age_seconds; keep
        // age_seconds for existing consumers.
        $this->assertSame($h['details']['age_seconds'], $h['details']['local_age_seconds']);
        $this->assertGreaterThanOrEqual(60, $h['details']['local_age_seconds']);
    }

    public function testHealth_ExpiredArtifact_ReturnsDegraded(): void
    {
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - RUNWAY_FUSION_MAX_AGE - 60,
            'inputs' => $this->truthStamps(),
            'airports' => [],
        ]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('rebuild pending', $h['message']);
    }

    public function testHealth_LastChanged_ReportsBuiltAtOnOperational(): void
    {
        // lastChanged is the content age, not the file mtime: a touched or
        // copied artifact keeps its built_at stamp. Mirrors the runways cache
        // check, which reports fetched_at, so the status page shows the same
        // meaning for both rows.
        $builtAt = time() - 3600;
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => $builtAt,
            'inputs' => $this->truthStamps(),
            'airports' => ['42b' => ['rows' => [], 'segments' => [], 'calm_wind' => null]],
        ]);
        // A touched file pushes mtime to now, well past built_at; lastChanged
        // must still report built_at.
        $this->assertTrue(touch(CACHE_RUNWAY_FUSION_FILE), 'could not touch the artifact');
        clearstatcache();
        $mtime = (int) filemtime(CACHE_RUNWAY_FUSION_FILE);
        $this->assertGreaterThan($builtAt, $mtime, 'fixture: mtime must differ from built_at');

        $h = checkRunwayFusionHealth();
        $this->assertSame('operational', $h['status']);
        $this->assertSame($builtAt, $h['lastChanged']);
        $this->assertNotSame($mtime, $h['lastChanged']);
    }

    public function testHealth_LastChanged_ReportsBuiltAtOnDegradedAge(): void
    {
        // A post-validation degraded branch (age over the max) reports the
        // same built_at stamp, not the file mtime.
        $builtAt = time() - RUNWAY_FUSION_MAX_AGE - 60;
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => $builtAt,
            'inputs' => $this->truthStamps(),
            'airports' => [],
        ]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('rebuild pending', $h['message']);
        $this->assertSame($builtAt, $h['lastChanged']);
    }

    public function testHealth_NasrFileNewerThanStamp_ReturnsDegraded(): void
    {
        // Preserve a developer's existing NASR cache; the fixture moves the
        // mtime, so only a file the test created may be deleted. The hide
        // sits inside the try; the unlink is guarded on it having completed,
        // so a failed hide leaves the developer's original file untouched
        // (it was never moved aside, and we must not delete it).
        $hiddenNasr = null;
        $fixtureIsOurs = false;
        try {
            $hiddenNasr = $this->hideFileIfPresent(CACHE_NASR_APT_DATA_FILE);
            // Hide completed (or nothing to hide): any file at the cache
            // path from here on is the test's fixture, whether the original
            // was moved aside or was absent to begin with.
            $fixtureIsOurs = true;
            $nasrDir = CACHE_NASR_DIR;
            if (!is_dir($nasrDir)) {
                @mkdir($nasrDir, 0755, true);
            }
            touch(CACHE_NASR_APT_DATA_FILE);
            $inputs = $this->truthStamps();
            $inputs['nasr_apt_mtime'] = 1000;
            $builtAt = time() - 60;
            $this->writeArtifact([
                'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
                'built_at' => $builtAt,
                'inputs' => $inputs,
                'airports' => [],
            ]);
            $h = checkRunwayFusionHealth();
            $this->assertSame('degraded', $h['status']);
            $this->assertStringContainsString('NASR cache newer', $h['message']);
            $this->assertSame($builtAt, $h['lastChanged']);
        } finally {
            if ($fixtureIsOurs && is_file(CACHE_NASR_APT_DATA_FILE)) {
                @unlink(CACHE_NASR_APT_DATA_FILE);
            }
            $this->restoreHiddenFile($hiddenNasr);
        }
    }

    public function testHealth_ConfigNewerThanStamp_ReturnsDegraded(): void
    {
        $inputs = $this->truthStamps();
        $inputs['config_mtime'] = 1000;
        $builtAt = time() - 60;
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => $builtAt,
            'inputs' => $inputs,
            'airports' => [],
        ]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('config newer', $h['message']);
        $this->assertSame($builtAt, $h['lastChanged']);
    }

    public function testHealth_ConfigShaMismatch_ReturnsDegraded(): void
    {
        // The read-path gate withholds the artifact when the config digest
        // on disk differs from the one recorded at build time (a same-mtime
        // content change the mtime checks miss). The status page must reach
        // the same verdict, so a mismatched digest degrades.
        $this->resolvedAirportsConfigPathForShaTests();
        $inputs = $this->truthStamps();
        $inputs['config_sha'] = str_repeat('a', 64);
        $builtAt = time() - 60;
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => $builtAt,
            'inputs' => $inputs,
            'airports' => [],
        ]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('digest differs', $h['message']);
        $this->assertSame(false, $h['details']['config_sha_matches']);
        $this->assertSame($builtAt, $h['lastChanged']);
    }

    public function testHealth_ConfigShaMatches_ReturnsOperational(): void
    {
        // A digest that matches the config on disk stays servable; the
        // mismatch path must not over-degrade a healthy inventory.
        $cfgPath = $this->resolvedAirportsConfigPathForShaTests();
        $raw = file_get_contents($cfgPath);
        $this->assertNotFalse($raw);
        $inputs = $this->truthStamps();
        $inputs['config_sha'] = hash('sha256', $raw);
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - 60,
            'inputs' => $inputs,
            'airports' => [],
        ]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('operational', $h['status']);
        $this->assertSame(true, $h['details']['config_sha_matches']);
    }

    public function testHealth_ConfigShaRecordedEmpty_ReturnsDegraded(): void
    {
        // A recorded digest that is present but empty (a corrupted artifact)
        // must degrade, matching the read path, which withholds on any
        // recorded digest that differs from the caller's.
        $this->resolvedAirportsConfigPathForShaTests();
        $inputs = $this->truthStamps();
        $inputs['config_sha'] = '';
        $builtAt = time() - 60;
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => $builtAt,
            'inputs' => $inputs,
            'airports' => [],
        ]);
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('digest differs', $h['message']);
        $this->assertSame(false, $h['details']['config_sha_matches']);
        $this->assertSame($builtAt, $h['lastChanged']);
    }

    public function testHealth_ZeroByteConfig_ReturnsDegraded(): void
    {
        // A 0-byte airports.json is invalid, but loadConfig hashes the empty
        // bytes and publishes that digest before the JSON parse fails, and
        // the read path withholds the artifact on that digest. The status
        // page must hash the same empty bytes and reach the same verdict,
        // not skip the check because the file reads as ''.
        $prior = getenv('CONFIG_PATH');
        $zero = tempnam(sys_get_temp_dir(), 'airports-zero-') . '.test';
        file_put_contents($zero, '');
        try {
            putenv('CONFIG_PATH=' . $zero);
            $inputs = $this->truthStamps();
            // The 0-byte file is newer than the fixture it replaced, so lift
            // the mtime gate and let the digest check decide. A real recorded
            // digest from a valid build; the empty-bytes digest on disk
            // differs, so the artifact must not read as servable.
            $inputs['config_mtime'] = PHP_INT_MAX;
            $inputs['config_sha'] = str_repeat('a', 64);
            $builtAt = time() - 60;
            $this->writeArtifact([
                'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
                'built_at' => $builtAt,
                'inputs' => $inputs,
                'airports' => [],
            ]);
            $h = checkRunwayFusionHealth();
            $this->assertSame('degraded', $h['status']);
            $this->assertStringContainsString('digest differs', $h['message']);
            $this->assertSame(false, $h['details']['config_sha_matches']);
            $this->assertSame($builtAt, $h['lastChanged']);
        } finally {
            if ($prior === false) {
                putenv('CONFIG_PATH');
            } else {
                putenv('CONFIG_PATH=' . $prior);
            }
            @unlink($zero);
        }
    }

    public function testHealth_ConfigShaMismatchExplicitArg_ReturnsDegraded(): void
    {
        // The status-page caller hands over the sha it already computed, so
        // a mismatch must also degrade when the digest arrives as an
        // argument rather than from a file read.
        $this->resolvedAirportsConfigPathForShaTests();
        $inputs = $this->truthStamps();
        $inputs['config_sha'] = str_repeat('a', 64);
        $builtAt = time() - 60;
        $this->writeArtifact([
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => $builtAt,
            'inputs' => $inputs,
            'airports' => [],
        ]);
        $h = checkRunwayFusionHealth(str_repeat('b', 64));
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('digest differs', $h['message']);
        $this->assertSame(false, $h['details']['config_sha_matches']);
        $this->assertSame($builtAt, $h['lastChanged']);
    }

    public function testHealth_ConfigUnresolvable_ReturnsDegraded(): void
    {
        // The read-path gate falls back to the live resolver when the config
        // path cannot be resolved, so the status page must not claim the
        // inventory is servable either. The premise is "no config anywhere":
        // CONFIG_PATH names a missing file, so the resolver walks its candidate
        // list. A dev machine that ran `make config-example` carries the repo
        // default config/airports.json (candidate 3) and a dev shell may carry
        // AIRPORTS_CONFIG_DIR (candidate 4); either resolves and flips the
        // verdict to operational. Hide the repo default and drop the override
        // so the premise holds, the same hide/restore convention the cache
        // tests use. The hide runs before any env change: if the rename fails
        // there is nothing to restore yet.
        $hiddenConfig = $this->hideFileIfPresent(__DIR__ . '/../../config/airports.json');
        $priorConfigPath = getenv('CONFIG_PATH');
        $priorConfigDir = getenv('AIRPORTS_CONFIG_DIR');
        putenv('CONFIG_PATH=/nonexistent/airports.json');
        putenv('AIRPORTS_CONFIG_DIR');
        try {
            $builtAt = time() - 60;
            $this->writeArtifact([
                'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
                'built_at' => $builtAt,
                'inputs' => $this->truthStamps(),
                'airports' => [],
            ]);
            $h = checkRunwayFusionHealth();
            $this->assertSame('degraded', $h['status']);
            $this->assertStringContainsString('unresolvable', $h['message']);
            $this->assertSame($builtAt, $h['lastChanged']);
        } finally {
            // Restore the env first: putenv cannot fail, so the hidden-config
            // restore is the only step that can trip, and it runs last.
            if ($priorConfigPath === false) {
                putenv('CONFIG_PATH');
            } else {
                putenv('CONFIG_PATH=' . $priorConfigPath);
            }
            if ($priorConfigDir === false) {
                putenv('AIRPORTS_CONFIG_DIR');
            } else {
                putenv('AIRPORTS_CONFIG_DIR=' . $priorConfigDir);
            }
            $this->restoreHiddenFile($hiddenConfig);
        }
    }

    public function testHealth_RunwaysCacheBuiltInThenGone_ReturnsDegraded(): void
    {
        // The merge retention gate deletes runways_data.json on failed
        // fetches; an inventory that assumed its geometry must show it.
        // The NASR cache goes inside the try so a failed hide still runs
        // the finally and restores the runways cache.
        $hidden = $this->hideFileIfPresent(CACHE_RUNWAYS_DATA_FILE);
        $hiddenNasr = null;
        try {
            $hiddenNasr = $this->hideFileIfPresent(CACHE_NASR_APT_DATA_FILE);
            $builtAt = time() - 60;
            $this->writeArtifact([
                'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
                'built_at' => $builtAt,
                'inputs' => ['nasr_apt_mtime' => 0, 'runways_cache_mtime' => 1000, 'config_mtime' => PHP_INT_MAX],
                'airports' => [],
            ]);
            $h = checkRunwayFusionHealth();
            $this->assertSame('degraded', $h['status']);
            $this->assertStringContainsString('removed since build', $h['message']);
            $this->assertSame($builtAt, $h['lastChanged']);
        } finally {
            // Nest the restores so a failure on either still attempts both.
            try {
                $this->restoreHiddenFile($hidden);
            } finally {
                $this->restoreHiddenFile($hiddenNasr);
            }
        }
    }

    public function testHealth_NasrBuiltOutAndStillGone_ReturnsOperational(): void
    {
        // Built without a NASR cache (stamp 0) and it is still gone: the
        // inventory holds every row the sources had, so it stays servable.
        // Same try placement as the sibling test: a failed hide must not
        // leave the runways cache hidden.
        $hiddenRunways = $this->hideFileIfPresent(CACHE_RUNWAYS_DATA_FILE);
        $hiddenNasr = null;
        try {
            $hiddenNasr = $this->hideFileIfPresent(CACHE_NASR_APT_DATA_FILE);
            $this->writeArtifact([
                'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
                'built_at' => time() - 60,
                'inputs' => ['nasr_apt_mtime' => 0, 'runways_cache_mtime' => 0, 'config_mtime' => PHP_INT_MAX],
                'airports' => [],
            ]);
            $h = checkRunwayFusionHealth();
            $this->assertSame('operational', $h['status']);
        } finally {
            // Nest the restores so a failure on either still attempts both.
            try {
                $this->restoreHiddenFile($hiddenRunways);
            } finally {
                $this->restoreHiddenFile($hiddenNasr);
            }
        }
    }

    public function testHealth_PathIsDirectory_ReturnsDegraded(): void
    {
        // A directory at the artifact path satisfies file_exists() but not
        // is_file(): the health check reports it as not a regular file
        // instead of trying to read it. The finally rmdir removes the
        // directory again, but only when this test created it.
        $created = false;
        if (!is_dir(CACHE_RUNWAY_FUSION_FILE)) {
            if (!@mkdir(CACHE_RUNWAY_FUSION_FILE, 0755, true)) {
                $this->fail('could not create a directory at ' . CACHE_RUNWAY_FUSION_FILE);
            }
            $created = true;
        }
        try {
            $h = checkRunwayFusionHealth();
            $this->assertSame('degraded', $h['status']);
            $this->assertStringContainsString('not a regular file', $h['message']);
        } finally {
            if ($created) {
                @rmdir(CACHE_RUNWAY_FUSION_FILE);
            }
        }
    }

    public function testHealth_UnreadableArtifact_ReturnsDegraded(): void
    {
        // chmod 000 removes the read bit even for the owner: the health
        // check reports degraded rather than deriving a verdict from bytes
        // it cannot read.
        // Skip when running as root: chmod 000 is bypassed for root, so
        // is_readable() stays true and the branch cannot be exercised.
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('Running as root; chmod 000 does not prevent reads.');
        }
        $this->writeArtifact([]);
        chmod(CACHE_RUNWAY_FUSION_FILE, 0000);
        $this->assertFalse(is_readable(CACHE_RUNWAY_FUSION_FILE), 'Precondition: artifact must be unreadable');
        try {
            $h = checkRunwayFusionHealth();
            $this->assertSame('degraded', $h['status']);
            $this->assertStringContainsString('not readable', $h['message']);
        } finally {
            // Restore the mode so the artifact does not linger unreadable.
            chmod(CACHE_RUNWAY_FUSION_FILE, 0644);
        }
    }

    public function testHealth_EmptyArtifact_ReturnsDegraded(): void
    {
        // A zero-byte artifact (truncated write, failed publish) has no
        // content to parse: the health check reports the empty file
        // instead of degrading on a JSON error.
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, '');
        $h = checkRunwayFusionHealth();
        $this->assertSame('degraded', $h['status']);
        $this->assertStringContainsString('empty or unreadable', $h['message']);
    }

    public function testCacheKey_ChangesWhenAnyInputMtimeChanges(): void
    {
        // The cached (non-test-mode) path keys the health verdict on the
        // artifact plus the three input mtimes, so a change to any of them has
        // to produce a different key and drop the cached verdict. Under
        // PHPUnit isTestMode() short-circuits checkRunwayFusionHealth() before
        // the cache path runs, so drive the key derivation directly.
        $base = runwayFusionHealthCacheKey(1000, 2000, 3000, 4000);
        $this->assertSame(
            $base,
            runwayFusionHealthCacheKey(1000, 2000, 3000, 4000),
            'identical mtimes must produce the same key'
        );
        $this->assertNotSame($base, runwayFusionHealthCacheKey(1001, 2000, 3000, 4000), 'artifact mtime must change the key');
        $this->assertNotSame($base, runwayFusionHealthCacheKey(1000, 2001, 3000, 4000), 'NASR mtime must change the key');
        $this->assertNotSame($base, runwayFusionHealthCacheKey(1000, 2000, 3001, 4000), 'runways mtime must change the key');
        $this->assertNotSame($base, runwayFusionHealthCacheKey(1000, 2000, 3000, 4001), 'config mtime must change the key');
    }

    public function testCachedVerdict_MatchesCompute_StoresUnderDerivedKey(): void
    {
        if (!function_exists('apcu_fetch') || !function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->markTestSkipped('APCu not available; the cached path cannot run here');
        }

        $this->writeArtifact([]);
        clearstatcache();
        // getCachedData prefixes the key with 'cached_' on both the read and
        // the store path; drop any leftover entry so this test owns the key.
        $apcuKey = 'cached_' . $this->currentHealthCacheKey();
        @apcu_delete($apcuKey);

        try {
            $expected = computeRunwayFusionHealth();
            $cached = runwayFusionHealthCachedVerdict();

            // The cached path wraps computeRunwayFusionHealth(), so the two
            // must agree. details[] carries age_seconds, which can straddle a
            // second boundary between the two calls, so compare the stable
            // fields only.
            $this->assertSame($expected['status'], $cached['status']);
            $this->assertSame($expected['message'], $cached['message']);
            $this->assertSame($expected['lastChanged'], $cached['lastChanged']);

            // Wiring check: the verdict must be stored under the key the four
            // on-disk mtimes derive. A mis-wired call site (wrong file, or an
            // argument dropped or duplicated) stores elsewhere and this fetch
            // misses.
            $this->assertIsArray(apcu_fetch($apcuKey));
        } finally {
            @apcu_delete($apcuKey);
        }
    }

    public function testCachedVerdict_InputMtimeChange_BustsStaleVerdict(): void
    {
        if (!function_exists('apcu_fetch') || !function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->markTestSkipped('APCu not available; the cached path cannot run here');
        }

        // Lever: a NASR cache newer than the artifact's recorded stamp flips
        // the freshness verdict, so the cache key must flip too. The test
        // starts with the NASR file hidden, which makes truthStamps() record
        // mtime 0; creating the file then trips the "NASR cache newer than
        // inventory" gate. If the key dropped the NASR mtime, the second call
        // would serve the stale operational verdict under the same key.
        $nasrPath = CACHE_NASR_APT_DATA_FILE;
        $hiddenNasr = $this->hideFileIfPresent($nasrPath);

        $this->writeArtifact([]);
        clearstatcache();
        $key1 = $this->currentHealthCacheKey();
        $apcuKey1 = 'cached_' . $key1;
        @apcu_delete($apcuKey1);

        try {
            $verdict1 = runwayFusionHealthCachedVerdict();
            $this->assertSame('operational', $verdict1['status']);
            $this->assertIsArray(apcu_fetch($apcuKey1));

            $this->assertNotFalse(touch($nasrPath), "cannot create the NASR cache file {$nasrPath}");
            clearstatcache();
            $key2 = $this->currentHealthCacheKey();
            $apcuKey2 = 'cached_' . $key2;

            $this->assertNotSame($key1, $key2, 'a new NASR mtime must change the cache key');

            $verdict2 = runwayFusionHealthCachedVerdict();
            $this->assertSame('degraded', $verdict2['status']);
            $this->assertStringContainsString('NASR cache newer', $verdict2['message']);
        } finally {
            if (is_file($nasrPath)) {
                @unlink($nasrPath);
            }
            $this->restoreHiddenFile($hiddenNasr);
            @apcu_delete($apcuKey1);
            if (isset($apcuKey2)) {
                @apcu_delete($apcuKey2);
            }
        }
    }

    public function testCheckRunwayFusionHealth_OutsideTestMode_DelegatesToCachedVerdict(): void
    {
        if (!function_exists('apcu_fetch') || !function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->markTestSkipped('APCu not available; the cached path cannot run here');
        }

        // The production caller branches on isTestMode(): test mode computes
        // directly, everything else delegates to the cached verdict. Under
        // PHPUnit the bootstrap pins CONFIG_PATH to the .test fixture, so the
        // delegation line never runs unless the markers are lifted here. Lift
        // all of them: on CI the CI/GITHUB_ACTIONS branch re-checks the
        // default config's contents, and the workflow fills it with test
        // fixtures that would flip isTestMode() back on.
        $markers = ['CONFIG_PATH', 'APP_ENV', 'CI', 'GITHUB_ACTIONS'];
        $prior = [];
        foreach ($markers as $name) {
            $prior[$name] = getenv($name);
        }

        $apcuKey = null;
        $tmpConfig = null;
        try {
            foreach ($markers as $name) {
                putenv($name);
            }
            // Point CONFIG_PATH at a real temp file so the config resolves
            // everywhere, and record a sentinel digest in the artifact below.
            // A delegation that drops the caller's sha then falls back to
            // hashing the temp file, mismatches the sentinel, and degrades:
            // the verdict comparison catches it. Without a resolvable config
            // both shas would hit the 'unresolvable' gate identically and the
            // comparison would pass no matter what.
            $tmpConfig = tempnam(sys_get_temp_dir(), 'rf-deleg-');
            $this->assertNotFalse($tmpConfig, 'could not create the temp config');
            file_put_contents($tmpConfig, '{"airports":{}}');
            putenv('CONFIG_PATH=' . $tmpConfig);

            $this->assertFalse(isTestMode(), 'markers lifted; the delegation branch must run');

            // Write the artifact and derive the expected key inside the
            // lifted window: the key derivation and the production call both
            // resolve the config through the same (now lifted) path, so the
            // keys match whatever this environment resolves to.
            $configSha = str_repeat('b', 64);
            $this->writeArtifact([
                'inputs' => array_merge($this->truthStamps(), ['config_sha' => $configSha]),
            ]);
            clearstatcache();
            $apcuKey = 'cached_' . $this->currentHealthCacheKey();
            @apcu_delete($apcuKey);

            $h = checkRunwayFusionHealth($configSha);
            $expected = computeRunwayFusionHealth($configSha);

            // The verdict must have come through the cached path: stored
            // under the key the four mtimes derive. A caller that computed
            // directly would store nothing here.
            $this->assertIsArray(apcu_fetch($apcuKey));
            // And the delegation must pass the caller's arguments through:
            // same verdict the direct compute produces for that digest. The
            // operational anchor keeps a shared environmental degrade from
            // passing the comparison vacuously.
            $this->assertSame('operational', $h['status']);
            $this->assertSame($expected['status'], $h['status']);
            $this->assertSame($expected['message'], $h['message']);
            $this->assertSame($expected['lastChanged'], $h['lastChanged']);
        } finally {
            foreach ($markers as $name) {
                if ($prior[$name] === false) {
                    putenv($name);
                } else {
                    putenv($name . '=' . $prior[$name]);
                }
            }
            if (is_string($tmpConfig) && is_file($tmpConfig)) {
                @unlink($tmpConfig);
            }
            if ($apcuKey !== null) {
                @apcu_delete($apcuKey);
            }
        }
    }

    public function testHideFileIfPresent_LeftoverHiddenFile_FailsLoudly(): void
    {
        // Container PHP runs as PID 1 on every run, so an interrupted run
        // always orphans to the same <path>.hidden.<pid> name. Without this
        // guard the next run renames over that leftover and silently
        // destroys it (#534). The failure has to name the file and the
        // recovery step, because the developer cannot tell an orphan from
        // real state.
        $dir = sys_get_temp_dir() . '/hidden-collision-' . getmypid();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $source = $dir . '/source.json';
        $hidden = $source . '.hidden.' . getmypid();
        file_put_contents($source, '{"fresh":true}');
        file_put_contents($hidden, '{"orphan":true}');

        $method = new ReflectionMethod(self::class, 'hideFileIfPresent');
        $method->setAccessible(true);
        $message = '';

        try {
            try {
                $method->invoke($this, $source);
            } catch (AssertionFailedError $e) {
                $message = $e->getMessage();
            }

            $this->assertStringContainsString('leftover hidden file', $message);
            $this->assertStringContainsString($hidden, $message);
            $this->assertStringContainsString('mv ' . $hidden . ' ' . $source, $message);
            // The guard must not touch either file: the orphan survives intact
            // and the source is still where it was.
            $this->assertSame('{"orphan":true}', file_get_contents($hidden));
            $this->assertSame('{"fresh":true}', file_get_contents($source));
        } finally {
            @unlink($source);
            @unlink($hidden);
            @rmdir($dir);
        }
    }

    // --- Fixtures and helpers ------------------------------------------------

    /**
     * The cache key the non-test path derives from the current on-disk mtimes.
     *
     * The four mtime reads are recomputed here independently of the lib, so
     * the tests pin the wiring: which file feeds which argument, and whether
     * the verdict lands under the key those files derive. The derivation
     * itself reuses the lib's key function, so the hash formula is pinned by
     * testCacheKey_ChangesWhenAnyInputMtimeChanges instead.
     *
     * @return string
     */
    private function currentHealthCacheKey(): string
    {
        clearstatcache();

        $artifactMtime = is_file(CACHE_RUNWAY_FUSION_FILE) ? (int) filemtime(CACHE_RUNWAY_FUSION_FILE) : 0;
        $nasrMtime = is_file(CACHE_NASR_APT_DATA_FILE) ? (int) filemtime(CACHE_NASR_APT_DATA_FILE) : 0;
        $runwaysMtime = is_file(CACHE_RUNWAYS_DATA_FILE) ? (int) filemtime(CACHE_RUNWAYS_DATA_FILE) : 0;
        $cfgPath = getConfigFilePath();
        $cfgMtime = is_string($cfgPath) && $cfgPath !== '' && is_file($cfgPath) ? (int) filemtime($cfgPath) : 0;

        return runwayFusionHealthCacheKey($artifactMtime, $nasrMtime, $runwaysMtime, $cfgMtime);
    }

    /**
     * @param array<string, mixed> $overrides Payload overrides
     */
    private function writeArtifact(array $overrides): void
    {
        $payload = [
            'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
            'built_at' => time() - 60,
            'inputs' => $this->truthStamps(),
            'airports' => [],
        ];
        foreach ($overrides as $key => $value) {
            $payload[$key] = $value;
        }
        file_put_contents(CACHE_RUNWAY_FUSION_FILE, json_encode($payload));
    }

    /**
     * Stamps that tell the truth about on-disk inputs, so a fresh artifact
     * passes the gate no matter which leftovers the cache dir holds.
     *
     * @return array<string, int>
     */
    private function truthStamps(): array
    {
        clearstatcache();

        $configPath = getConfigFilePath();

        return [
            'nasr_apt_mtime' => is_readable(CACHE_NASR_APT_DATA_FILE) ? (int) filemtime(CACHE_NASR_APT_DATA_FILE) : 0,
            'runways_cache_mtime' => is_readable(CACHE_RUNWAYS_DATA_FILE) ? (int) filemtime(CACHE_RUNWAYS_DATA_FILE) : 0,
            'config_mtime' => is_string($configPath) && $configPath !== '' && is_file($configPath)
                ? (int) filemtime($configPath)
                : 0,
        ];
    }

    /**
     * SHA-based tests need a readable resolved airports.json; skip if the
     * resolver returns null/empty (the digest would be non-comparable).
     */
    private function resolvedAirportsConfigPathForShaTests(): string
    {
        $cfgPath = getConfigFilePath();
        if (!is_string($cfgPath) || $cfgPath === '' || !is_file($cfgPath)) {
            self::markTestSkipped('No resolved airports.json path for this environment');
        }

        return $cfgPath;
    }
}
