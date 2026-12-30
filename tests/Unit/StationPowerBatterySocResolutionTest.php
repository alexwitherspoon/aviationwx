<?php
/**
 * Unit tests: battery SOC resolution in the VRM provider pipeline.
 *
 * applyBatterySocResolution() is the pure decision step: published SOC
 * (raw vs estimate vs fail-closed), the reported-value passthrough, and the
 * TTG recompute. The end-to-end tests pin the wiring through fetchWithHistory
 * and the registry, including that resolution runs after every merge.
 *
 * @covers VrmStationPowerProvider::applyBatterySocResolution
 * @covers VrmStationPowerProvider::fetchWithHistory
 * @covers StationPowerRegistry::fetchWithHistory
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/StationPowerRegistry.php';

final class StationPowerBatterySocResolutionTest extends TestCase
{
    /** Obviously fake credential; the real one never reaches a test. */
    private const TOKEN = 'spw-battery-soc-test-token-0123456789';

    /** Pinned fake clock origin; skipped sleeps advance it. */
    private const PINNED_NOW = 1700000000.0;

    /** A configured 24V LiFePO4 100Ah bank: the fleet shape. */
    private const LIFOPO4_24_100 = [
        'chemistry' => 'lifepo4',
        'nominal_voltage' => 24,
        'capacity_ah' => 100,
    ];

    private ?string $testRoot = null;
    private ?string $backoffBackup = null;
    private int $httpCalls = 0;

    /**
     * Process globals this class mutates. setUp captures each one's presence
     * and value before touching them; tearDown restores that exact state.
     *
     * @var list<string>
     */
    private const MUTATED_GLOBALS = [
        'upstreamRateLimitTestRoot',
        'stationPowerTestNow',
        'stationPowerTestSkipSleep',
        'stationPowerTestSleepAccumulatedSeconds',
        'stationPowerTestVrmHttpGetHandler',
        '_aviationwx_worker_start_time',
        '_aviationwx_worker_timeout',
    ];

    /**
     * Original presence and value of every mutated global, captured in setUp.
     *
     * @var array<string, array{exists: bool, value: mixed}>
     */
    private array $originalGlobals = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalGlobals = [];
        foreach (self::MUTATED_GLOBALS as $key) {
            $this->originalGlobals[$key] = [
                'exists' => array_key_exists($key, $GLOBALS),
                'value' => $GLOBALS[$key] ?? null,
            ];
        }

        $this->testRoot = sys_get_temp_dir() . '/spw-battery-soc-' . bin2hex(random_bytes(4));
        mkdir($this->testRoot, 0755, true);
        $GLOBALS['upstreamRateLimitTestRoot'] = $this->testRoot;

        $GLOBALS['stationPowerTestNow'] = self::PINNED_NOW;
        $GLOBALS['stationPowerTestSkipSleep'] = true;
        $GLOBALS['stationPowerTestSleepAccumulatedSeconds'] = 0;

        $this->httpCalls = 0;
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token): array {
            $this->httpCalls++;

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        $GLOBALS['_aviationwx_worker_start_time'] = null;
        $GLOBALS['_aviationwx_worker_timeout'] = null;

        // Breaker state isolation: back up and clear the shared backoff file.
        if (is_file(CACHE_BACKOFF_FILE)) {
            $this->backoffBackup = (string) file_get_contents(CACHE_BACKOFF_FILE);
            @unlink(CACHE_BACKOFF_FILE);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalGlobals as $key => $original) {
            if ($original['exists']) {
                $GLOBALS[$key] = $original['value'];
            } else {
                unset($GLOBALS[$key]);
            }
        }
        $this->originalGlobals = [];

        try {
            if ($this->backoffBackup !== null) {
                file_put_contents(CACHE_BACKOFF_FILE, $this->backoffBackup);
                $this->backoffBackup = null;
            } elseif (is_file(CACHE_BACKOFF_FILE)) {
                @unlink(CACHE_BACKOFF_FILE);
            }

            if ($this->testRoot !== null && is_dir($this->testRoot)) {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->testRoot, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($files as $file) {
                    if ($file->isDir()) {
                        rmdir($file->getPathname());
                    } else {
                        unlink($file->getPathname());
                    }
                }
                rmdir($this->testRoot);
                $this->testRoot = null;
            }
        } finally {
            parent::tearDown();
        }
    }

    // ------------------------------------------------------------------
    // Pure decision step: applyBatterySocResolution
    // ------------------------------------------------------------------

    /**
     * Minimal canonical row with the fields the resolution step reads or
     * writes: reported SOC, pack voltage, load, and TTG display.
     */
    private function canonicalRow(?float $soc, ?float $volts, ?float $loadWatts, ?string $ttg): array
    {
        return [
            'provider' => 'vrm',
            'fetched_at' => 1700000000,
            'battery_soc_percent' => $soc,
            'battery_volts' => $volts,
            'load_watts' => $loadWatts,
            'time_to_go_display' => $ttg,
        ];
    }

    /**
     * c53 live failure shape: 24V LiFePO4 100Ah at 25.9V reporting 99.9%.
     * The voltage supports roughly 20-65%, so the estimate (~35.8%) wins,
     * the raw rides along in the reported field, and TTG recomputes from the
     * resolved SOC: 2400Wh * 0.358 / 250W ~ 3.4h -> "3".
     */
    public function testGrossMismatchPublishesEstimateAndRecomputesTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(99.9, 25.9, 250.0, '240'),
            self::LIFOPO4_24_100
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01, 'estimate at 3.24V/cell');
        $this->assertSame(99.9, $out['battery_soc_reported_percent'], 'raw must ride along for diagnostics');
        $this->assertSame('3', $out['time_to_go_display'], 'TTG must follow the resolved SOC');
    }

    /**
     * A healthy site: 26.6V (~3.33V/cell) with a reported 85% sits inside
     * the range the voltage supports, so raw stays and TTG stays.
     */
    public function testHealthySiteKeepsReportedSocAndTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(85.0, 26.6, 100.0, '12'),
            self::LIFOPO4_24_100
        );

        $this->assertSame(85.0, $out['battery_soc_percent']);
        $this->assertSame(85.0, $out['battery_soc_reported_percent']);
        $this->assertSame('12', $out['time_to_go_display']);
    }

    /**
     * Fail-closed: a configured site with no usable voltage publishes no
     * SOC, and VRM's TTG (built on the same SOC) is unpublished too. Raw
     * still rides along in the reported field.
     */
    public function testConfiguredSiteWithoutVoltageFailsClosed(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(45.0, null, 100.0, '12'),
            self::LIFOPO4_24_100
        );

        $this->assertNull($out['battery_soc_percent'], 'no usable voltage means no published SOC');
        $this->assertSame(45.0, $out['battery_soc_reported_percent']);
        $this->assertNull($out['time_to_go_display'], 'fail-closed TTG is null, not VRM\'s');
    }

    /** No battery block: raw passthrough, nothing recomputed. */
    public function testUnconfiguredSitePassesRawThrough(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(45.0, 25.9, 100.0, '12'),
            null
        );

        $this->assertSame(45.0, $out['battery_soc_percent']);
        $this->assertSame(45.0, $out['battery_soc_reported_percent']);
        $this->assertSame('12', $out['time_to_go_display']);
    }

    /** An empty battery block is the same as no block: passthrough. */
    public function testEmptyBatteryBlockPassesRawThrough(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(45.0, 25.9, 100.0, '12'),
            []
        );

        $this->assertSame(45.0, $out['battery_soc_percent']);
        $this->assertSame(45.0, $out['battery_soc_reported_percent']);
        $this->assertSame('12', $out['time_to_go_display']);
    }

    /** Unconfigured sites keep raw even without voltage: no fail-closed. */
    public function testUnconfiguredSiteWithoutVoltageAlsoPassesRawThrough(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(45.0, null, 100.0, '12'),
            null
        );

        $this->assertSame(45.0, $out['battery_soc_percent']);
        $this->assertSame(45.0, $out['battery_soc_reported_percent']);
        $this->assertSame('12', $out['time_to_go_display']);
    }

    /**
     * SOC overridden but capacity_ah missing: there is nothing to recompute
     * TTG from, so VRM's display stays.
     */
    public function testOverrideWithoutCapacityKeepsVrmTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(99.9, 25.9, 250.0, '240'),
            ['chemistry' => 'lifepo4', 'nominal_voltage' => 24]
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01);
        $this->assertSame('240', $out['time_to_go_display']);
    }

    /** Overridden SOC with unknown load: recomputed TTG is null ("---"). */
    public function testOverrideWithUnknownLoadPublishesNullTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(99.9, 25.9, null, '240'),
            self::LIFOPO4_24_100
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01);
        $this->assertNull($out['time_to_go_display']);
    }

    /** Overridden SOC with zero load: near-zero load means no usable TTG. */
    public function testOverrideWithZeroLoadPublishesNullTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(99.9, 25.9, 0.0, '240'),
            self::LIFOPO4_24_100
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01);
        $this->assertNull($out['time_to_go_display']);
    }

    /**
     * Lead chemistry runs through the same pipeline: 24V lead 200Ah at
     * 23.6V (~1.97V/cell) reporting 99.9% overrides to ~18.3%, and TTG
     * recomputes: 4800Wh * 0.183 / 100W ~ 8.8h -> "9".
     */
    public function testLeadChemistryOverrideAndRecompute(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(99.9, 23.6, 100.0, '240'),
            ['chemistry' => 'lead', 'nominal_voltage' => 24, 'capacity_ah' => 200]
        );

        $this->assertEqualsWithDelta(18.333, $out['battery_soc_percent'], 0.01);
        $this->assertSame(99.9, $out['battery_soc_reported_percent']);
        $this->assertSame('9', $out['time_to_go_display']);
    }

    /**
     * Configured site, no reported SOC, usable voltage: the estimate stands
     * on its own. Not an override, so VRM's TTG (already null here) stays.
     */
    public function testConfiguredSiteWithoutReportedSocPublishesEstimate(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(null, 25.9, 250.0, null),
            self::LIFOPO4_24_100
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01);
        $this->assertNull($out['battery_soc_reported_percent']);
        $this->assertNull($out['time_to_go_display']);
    }

    /**
     * A non-finite reported value is garbage, not a reading: treated as
     * missing, so the estimate branch handles it. Only overrides trigger a
     * TTG recompute, so VRM's display stays.
     */
    public function testNonFiniteReportedSocIsTreatedAsMissing(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(NAN, 25.9, 250.0, '240'),
            self::LIFOPO4_24_100
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01);
        $this->assertNull($out['battery_soc_reported_percent']);
        $this->assertSame('240', $out['time_to_go_display']);
    }

    /**
     * Unconfigured site with no data at all: both fields null, but the
     * reported key is present so consumers can rely on its existence.
     */
    public function testUnconfiguredSiteWithoutAnyDataPublishesNothing(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(null, null, null, null),
            null
        );

        $this->assertNull($out['battery_soc_percent']);
        $this->assertArrayHasKey('battery_soc_reported_percent', $out);
        $this->assertNull($out['battery_soc_reported_percent']);
    }

    // ------------------------------------------------------------------
    // End-to-end wiring: fetchWithHistory and the registry
    // ------------------------------------------------------------------

    /**
     * VRM responses for the end-to-end tests: a 99.9% bs reading under a
     * 250W load, 25.9V from the BatterySummary widget, and VRM's own (wrong)
     * 240-hour TTG. The stats URL also answers the hourly call; the
     * daily-energy merge ignores these rows.
     */
    private function mockVrmResponses(): void
    {
        $this->httpCalls = 0;
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token): array {
            $this->httpCalls++;

            if (str_contains($url, '/stats')) {
                $ts = (int) (time() * 1000);
                $body = json_encode([
                    'success' => true,
                    'records' => [
                        'bs' => [[$ts, 99.9, 99.9, 99.9]],
                        'consumption' => [[$ts, 250.0, 240.0, 260.0]],
                    ],
                ]);

                return ['http_code' => 200, 'body' => $body, 'headers' => []];
            }

            if (str_contains($url, 'BatterySummary')) {
                $body = json_encode([
                    'success' => true,
                    'records' => [
                        'data' => [
                            '47' => ['value' => 25.9, 'formattedValue' => '25.90 V'],
                            '52' => ['value' => 864000, 'formattedValue' => '240.00 hrs'],
                        ],
                    ],
                ]);

                return ['http_code' => 200, 'body' => $body, 'headers' => []];
            }

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };
    }

    public function testFetchWithHistoryResolvesSocEndToEnd(): void
    {
        $this->mockVrmResponses();

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN],
            null,
            self::LIFOPO4_24_100
        );

        $this->assertNotNull($result);
        $canonical = $result['canonical'];
        $this->assertEqualsWithDelta(35.833, $canonical['battery_soc_percent'], 0.01);
        $this->assertSame(99.9, $canonical['battery_soc_reported_percent']);
        $this->assertSame('3', $canonical['time_to_go_display']);
    }

    public function testFetchWithHistoryWithoutBatteryConfigPassesRawThrough(): void
    {
        $this->mockVrmResponses();

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN],
            null
        );

        $this->assertNotNull($result);
        $canonical = $result['canonical'];
        $this->assertSame(99.9, $canonical['battery_soc_percent']);
        $this->assertSame(99.9, $canonical['battery_soc_reported_percent']);
        $this->assertSame('240', $canonical['time_to_go_display']);
    }

    public function testRegistryPassesBatteryBlockThroughToProvider(): void
    {
        $this->mockVrmResponses();

        $result = StationPowerRegistry::fetchWithHistory([
            'provider' => 'vrm',
            'config' => ['installation_id' => 12345, 'access_token' => self::TOKEN],
            'battery' => self::LIFOPO4_24_100,
        ]);

        $this->assertNotNull($result);
        $this->assertSame('vrm', $result['provider']);
        $this->assertEqualsWithDelta(35.833, $result['canonical']['battery_soc_percent'], 0.01);
        $this->assertSame(99.9, $result['canonical']['battery_soc_reported_percent']);
        $this->assertSame('3', $result['canonical']['time_to_go_display']);
    }

    public function testRegistryWithoutBatteryBlockKeepsRaw(): void
    {
        $this->mockVrmResponses();

        $result = StationPowerRegistry::fetchWithHistory([
            'provider' => 'vrm',
            'config' => ['installation_id' => 12345, 'access_token' => self::TOKEN],
        ]);

        $this->assertNotNull($result);
        $this->assertSame(99.9, $result['canonical']['battery_soc_percent']);
        $this->assertSame(99.9, $result['canonical']['battery_soc_reported_percent']);
        $this->assertSame('240', $result['canonical']['time_to_go_display']);
    }
}