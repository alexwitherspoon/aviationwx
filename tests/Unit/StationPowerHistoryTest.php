<?php
/**
 * Unit Tests for Station Power History Storage
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/history.php';

class StationPowerHistoryTest extends TestCase
{
    private $originalConfigPath;
    private $testConfigDir;
    private $testConfigFile;
    private $testAirportId;

    protected function setUp(): void
    {
        parent::setUp();

        // Save original config path
        $this->originalConfigPath = getenv('CONFIG_PATH');

        // Create test config directory and file
        $this->testConfigDir = sys_get_temp_dir() . '/aviationwx_test_' . uniqid();
        mkdir($this->testConfigDir, 0755, true);
        $this->testConfigFile = $this->testConfigDir . '/airports.json';

        // Generate unique airport ID for each test
        $this->testAirportId = 'test' . substr(uniqid(), -4);

        // Create config with default retention
        $this->createTestConfig([
            'config' => [
                'public_api' => [
                    'enabled' => true,
                    'station_power_history_retention_hours' => 24
                ]
            ],
            'airports' => []
        ]);
    }

    protected function tearDown(): void
    {
        // Restore original config path
        if ($this->originalConfigPath !== false) {
            putenv('CONFIG_PATH=' . $this->originalConfigPath);
        } else {
            putenv('CONFIG_PATH');
        }

        // Clean up test config files
        if (file_exists($this->testConfigFile)) {
            @unlink($this->testConfigFile);
        }
        if (is_dir($this->testConfigDir)) {
            @rmdir($this->testConfigDir);
        }

        // Clean up station power history cache files
        $historyFile = getStationPowerHistoryCachePath($this->testAirportId);
        if (file_exists($historyFile)) {
            @unlink($historyFile);
        }

        // Clear APCu cache
        if (function_exists('apcu_clear_cache')) {
            @apcu_clear_cache();
        }

        parent::tearDown();
    }

    /**
     * Helper to create a test config file
     */
    private function createTestConfig(array $config): void
    {
        file_put_contents($this->testConfigFile, json_encode($config));
        putenv('CONFIG_PATH=' . $this->testConfigFile);

        // Clear config cache
        if (function_exists('apcu_clear_cache')) {
            @apcu_clear_cache();
        }
    }

    /**
     * Build a provider-normalized bucket record.
     */
    private function makeBucket(int $ts, ?array $bv = null): array
    {
        return [
            'ts' => $ts,
            'bv' => $bv ?? ['avg' => 26.9, 'min' => 26.8, 'max' => 27.0],
            'bs' => null,
            'bp' => ['avg' => 12.4, 'min' => null, 'max' => null],
            'pvp' => null,
            'pc' => null,
            'pb' => null,
            'consumption' => null,
            'solar_yield' => null,
            'relay' => null,
        ];
    }

    /**
     * Loading a missing ring file returns the default shape.
     */
    public function testLoadStationPowerHistory_MissingFile_ReturnsDefault(): void
    {
        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertSame($this->testAirportId, $history['airport_id']);
        $this->assertNull($history['provider']);
        $this->assertNull($history['installation_id']);
        $this->assertNull($history['updated_at']);
        $this->assertSame(24, $history['retention_hours']);
        $this->assertSame([], $history['buckets']);
    }

    /**
     * A corrupt ring file falls back to the default shape instead of failing.
     */
    public function testLoadStationPowerHistory_CorruptFile_ReturnsDefault(): void
    {
        $file = getStationPowerHistoryCachePath($this->testAirportId);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($file, '{not valid json');

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertSame($this->testAirportId, $history['airport_id']);
        $this->assertSame([], $history['buckets']);
    }

    /**
     * Upserting creates the ring file with provider, timestamps, and buckets.
     */
    public function testUpsertStationPowerHistory_CreatesFile(): void
    {
        $now = time();
        $grid = (int) (floor($now / 900) * 900);

        $result = upsertStationPowerHistory($this->testAirportId, 'vrm', [
            $this->makeBucket($grid - 900),
            $this->makeBucket($grid),
        ]);

        $this->assertTrue($result, 'Upsert should succeed');

        $file = getStationPowerHistoryCachePath($this->testAirportId);
        $this->assertFileExists($file, 'Ring file should be created');

        $history = loadStationPowerHistory($this->testAirportId);
        $this->assertSame('vrm', $history['provider']);
        $this->assertIsInt($history['updated_at']);
        $this->assertSame(24, $history['retention_hours']);
        $this->assertCount(2, $history['buckets']);
        $this->assertArrayHasKey((string) ($grid - 900), $history['buckets']);
        $this->assertArrayHasKey((string) $grid, $history['buckets']);
    }

    /**
     * The ring path lowercases the airport ID, matching the snapshot cache path.
     */
    public function testUpsertStationPowerHistory_MixedCaseAirportId_LowercasesPath(): void
    {
        $mixedId = 'Test' . strtoupper(substr(uniqid(), -4));
        $grid = (int) (floor(time() / 900) * 900);

        $result = upsertStationPowerHistory($mixedId, 'vrm', [$this->makeBucket($grid)]);
        $this->assertTrue($result);

        $this->assertFileExists(getStationPowerHistoryCachePath(strtolower($mixedId)));

        @unlink(getStationPowerHistoryCachePath(strtolower($mixedId)));
    }

    /**
     * Re-upserting the same period refreshes values in place (idempotent).
     */
    public function testUpsertStationPowerHistory_SameBucketTwice_RefreshesInPlace(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        upsertStationPowerHistory($this->testAirportId, 'vrm', [
            $this->makeBucket($grid, ['avg' => 26.9, 'min' => 26.8, 'max' => 27.0]),
        ]);
        upsertStationPowerHistory($this->testAirportId, 'vrm', [
            $this->makeBucket($grid, ['avg' => 27.1, 'min' => 27.0, 'max' => 27.2]),
        ]);

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertCount(1, $history['buckets'], 'Same period must not duplicate');
        $this->assertSame(27.1, $history['buckets'][(string) $grid]['bv']['avg'], 'Latest values must win');
    }

    /**
     * Buckets older than the retention cutoff are pruned on write.
     */
    public function testUpsertStationPowerHistory_OlderThanRetention_Pruned(): void
    {
        $now = time();
        $grid = (int) (floor($now / 900) * 900);
        $stale = $grid - 90000; // ~25 hours back at 24h retention

        upsertStationPowerHistory($this->testAirportId, 'vrm', [
            $this->makeBucket($stale),
            $this->makeBucket($grid),
        ]);

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertArrayNotHasKey((string) $stale, $history['buckets'], 'Stale bucket must be pruned');
        $this->assertArrayHasKey((string) $grid, $history['buckets'], 'Fresh bucket must survive');
    }

    /**
     * Retention is read from config, not hardcoded.
     */
    public function testUpsertStationPowerHistory_ConfiguredRetention_OneHour(): void
    {
        $this->createTestConfig([
            'config' => [
                'public_api' => [
                    'enabled' => true,
                    'station_power_history_retention_hours' => 1
                ]
            ],
            'airports' => []
        ]);

        $now = time();
        $grid = (int) (floor($now / 900) * 900);
        $twoHoursAgo = $grid - 7200;

        upsertStationPowerHistory($this->testAirportId, 'vrm', [
            $this->makeBucket($twoHoursAgo),
            $this->makeBucket($grid),
        ]);

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertSame(1, $history['retention_hours']);
        $this->assertArrayNotHasKey((string) $twoHoursAgo, $history['buckets'], 'Bucket outside 1h retention must be pruned');
        $this->assertArrayHasKey((string) $grid, $history['buckets']);
    }

    /**
     * Null attribute fields stay null; gaps are never zero-filled.
     */
    public function testUpsertStationPowerHistory_NullFields_PreservedAsNull(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        upsertStationPowerHistory($this->testAirportId, 'vrm', [
            $this->makeBucket($grid),
        ]);

        $history = loadStationPowerHistory($this->testAirportId);
        $bucket = $history['buckets'][(string) $grid];

        $this->assertNull($bucket['bs'], 'Null field must stay null');
        $this->assertNull($bucket['pvp']);
        $this->assertNull($bucket['relay']);
    }

    /**
     * Buckets without a valid numeric ts are skipped; valid ones still store.
     */
    public function testUpsertStationPowerHistory_InvalidBuckets_Skipped(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        $result = upsertStationPowerHistory($this->testAirportId, 'vrm', [
            'not-an-array',
            ['bv' => ['avg' => 26.9]],          // missing ts
            ['ts' => 0],                         // zero ts
            ['ts' => 'abc'],                     // non-numeric ts
            $this->makeBucket($grid),            // valid
        ]);

        $this->assertTrue($result, 'Valid buckets must still save');

        $history = loadStationPowerHistory($this->testAirportId);
        $this->assertCount(1, $history['buckets'], 'Only the valid bucket must store');
        $this->assertArrayHasKey((string) $grid, $history['buckets']);
    }

    /**
     * The safety cap keeps the newest 1500 buckets when given more.
     */
    public function testUpsertStationPowerHistory_ExceedsCap_KeepsNewest(): void
    {
        // Retention must outlive the bucket span or pruning empties the ring
        // before the cap applies: 1501 buckets at 900s span ~15.6 days.
        $this->createTestConfig([
            'config' => [
                'public_api' => [
                    'enabled' => true,
                    'station_power_history_retention_hours' => 400
                ]
            ],
            'airports' => []
        ]);

        $grid = (int) (floor(time() / 900) * 900);
        $buckets = [];
        $oldest = $grid - (1500 * 900);
        for ($i = 0; $i <= 1500; $i++) {
            $buckets[] = $this->makeBucket($grid - ($i * 900));
        }
        // $buckets holds 1501 entries: $grid (newest) down to $oldest.

        $result = upsertStationPowerHistory($this->testAirportId, 'vrm', $buckets);
        $this->assertTrue($result);

        $history = loadStationPowerHistory($this->testAirportId);
        $this->assertCount(STATION_POWER_HISTORY_MAX_BUCKETS, $history['buckets'], 'Cap must trim to 1500');
        $this->assertArrayHasKey((string) $grid, $history['buckets'], 'Newest bucket must survive');
        $this->assertArrayNotHasKey((string) $oldest, $history['buckets'], 'Oldest bucket must be dropped');
    }

    /**
     * Atomic writes leave no temp files behind.
     */
    public function testUpsertStationPowerHistory_SuccessfulWrite_NoTmpLeftovers(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid)]);

        $leftovers = glob(getStationPowerHistoryCachePath($this->testAirportId) . '.tmp.*');
        $this->assertSame([], $leftovers, 'No temp files may remain after a successful write');
    }

    /**
     * Buckets serialize as a JSON object keyed by timestamp, not an array.
     */
    public function testUpsertStationPowerHistory_BucketsSerializeAsObject(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        upsertStationPowerHistory($this->testAirportId, 'vrm', [
            $this->makeBucket($grid - 900),
            $this->makeBucket($grid),
        ]);

        $raw = file_get_contents(getStationPowerHistoryCachePath($this->testAirportId));
        $decoded = json_decode($raw);

        $this->assertIsObject($decoded->buckets, 'buckets must be a JSON object on disk');
        $this->assertObjectHasProperty((string) $grid, $decoded->buckets);
    }

    /**
     * Overlapping windows heal in place: a shifted later window (simulating a
     * late run) refreshes the overlapping ts keys, earlier-window-only buckets
     * survive, no duplicates, no holes. This is the missed-run self-heal the
     * 48h provider window exists for.
     */
    public function testUpsertStationPowerHistory_OverlappingWindows_RefreshInPlace(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        // First window: 9 buckets, ts grid-8*900 .. grid.
        $windowA = [];
        for ($i = 8; $i >= 0; $i--) {
            $windowA[] = $this->makeBucket($grid - $i * 900);
        }

        // Later run, shifted: 3 buckets with different values.
        $windowB = [];
        foreach ([4, 3, 2] as $i) {
            $bucket = $this->makeBucket($grid - $i * 900);
            $bucket['bv'] = ['avg' => 27.5, 'min' => null, 'max' => null];
            $windowB[] = $bucket;
        }

        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', $windowA));
        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', $windowB));

        $history = loadStationPowerHistory($this->testAirportId);

        // 9 unique ts keys: the union of both windows, no duplicates.
        $this->assertCount(9, $history['buckets']);
        $keys = array_keys($history['buckets']);
        $this->assertSame($keys, array_values(array_unique($keys)));

        // Overlapping keys refreshed with the later window's values.
        $this->assertSame(27.5, $history['buckets'][(string) ($grid - 4 * 900)]['bv']['avg']);

        // Earlier-window-only bucket survives untouched.
        $this->assertSame(26.9, $history['buckets'][(string) ($grid - 8 * 900)]['bv']['avg']);
    }

    /**
     * A known installation replacing a different known installation drops the
     * stored buckets: the ring never carries two installations' data merged.
     */
    public function testUpsertStationPowerHistory_InstallationChanged_DropsPriorBuckets(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid)], 1111));
        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid - 900)], 2222));

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertSame(2222, $history['installation_id']);
        $this->assertArrayNotHasKey((string) $grid, $history['buckets'], 'Predecessor installation bucket must be dropped');
        $this->assertArrayHasKey((string) ($grid - 900), $history['buckets'], 'New installation bucket must be stored');
    }

    /**
     * Unknown provenance never drops data: a write whose installation id is
     * unknown keeps the stored buckets and records null.
     */
    public function testUpsertStationPowerHistory_UnknownInstallation_KeepsStoredBuckets(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid)], 1111));
        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid - 900)], null));

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertNull($history['installation_id']);
        $this->assertArrayHasKey((string) $grid, $history['buckets'], 'Known-id buckets must survive an unknown-id write');
        $this->assertArrayHasKey((string) ($grid - 900), $history['buckets']);
    }

    /**
     * The mirror of the mismatch reset: the same known installation merging
     * into its own ring must not drop anything.
     */
    public function testUpsertStationPowerHistory_SameInstallation_MergesWithoutReset(): void
    {
        $grid = (int) (floor(time() / 900) * 900);

        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid)], 1111));
        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid - 900)], 1111));

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertSame(1111, $history['installation_id']);
        $this->assertArrayHasKey((string) $grid, $history['buckets']);
        $this->assertArrayHasKey((string) ($grid - 900), $history['buckets']);
    }

    /**
     * A ring written before installation ids existed (no installation_id key)
     * adopts the incoming id without dropping its buckets: provenance was
     * unknown, not contradictory.
     */
    public function testUpsertStationPowerHistory_LegacyRingWithoutInstallationId_AdoptsSilently(): void
    {
        $grid = (int) (floor(time() / 900) * 900);
        $file = getStationPowerHistoryCachePath($this->testAirportId);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($file, json_encode([
            'airport_id' => $this->testAirportId,
            'provider' => 'vrm',
            'updated_at' => time(),
            'retention_hours' => 24,
            'buckets' => [(string) $grid => $this->makeBucket($grid)],
        ]));

        $this->assertTrue(upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket($grid - 900)], 1111));

        $history = loadStationPowerHistory($this->testAirportId);

        $this->assertSame(1111, $history['installation_id']);
        $this->assertArrayHasKey((string) $grid, $history['buckets'], 'Legacy buckets must survive adoption');
        $this->assertArrayHasKey((string) ($grid - 900), $history['buckets']);
    }

    /**
     * A ring that cannot be saved must report failure, never a silent success.
     * A directory placed at the ring file path makes the atomic rename fail.
     */
    public function testUpsertStationPowerHistory_UnwritableTarget_ReturnsFalse(): void
    {
        $file = getStationPowerHistoryCachePath($this->testAirportId);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $this->assertTrue(mkdir($file, 0755), 'Test setup: ring path must be blocked by a directory');

        $this->assertFalse(
            upsertStationPowerHistory($this->testAirportId, 'vrm', [$this->makeBucket((int) (floor(time() / 900) * 900))]),
            'Write failure must surface so the worker can fail the run'
        );

        rmdir($file);
    }
}