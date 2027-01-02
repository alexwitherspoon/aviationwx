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
     * TTG from, and VRM's display is built on the SOC we just rejected, so it
     * is cleared rather than published next to the resolved SOC.
     */
    public function testOverrideWithoutCapacityClearsTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(99.9, 25.9, 250.0, '240'),
            ['chemistry' => 'lifepo4', 'nominal_voltage' => 24]
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01);
        $this->assertNull($out['time_to_go_display'], 'TTG on the rejected SOC must not survive the override');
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
     * TTG recompute, so VRM's display would pass through, but the plausibility
     * gate clears it: 240h cannot be supported by this bank at 250W.
     */
    public function testNonFiniteReportedSocIsTreatedAsMissing(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(NAN, 25.9, 250.0, '240'),
            self::LIFOPO4_24_100
        );

        $this->assertEqualsWithDelta(35.833, $out['battery_soc_percent'], 0.01);
        $this->assertNull($out['battery_soc_reported_percent']);
        $this->assertNull(
            $out['time_to_go_display'],
            'the plausibility gate clears 240h: this bank lasts 9.6h at 250W'
        );
    }

    /**
     * The plausibility gate runs at the tail of resolution, so a time-to-go
     * the bank cannot support never reaches the cache even when the SOC
     * decision passes VRM's row through untouched. A healthy 85% site (no
     * override) carrying VRM's bogus 240h at a 30W load is cleared; the SOC
     * stands.
     */
    public function testImplausiblePassthroughTtgIsCleared(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(85.0, 26.6, 30.0, '240'),
            self::LIFOPO4_24_100
        );

        $this->assertSame(85.0, $out['battery_soc_percent'], 'the gate does not touch the SOC');
        $this->assertNull($out['time_to_go_display'], '2400Wh at 30W is an 80h ceiling, not 240h');
    }

    /**
     * The load floor: a plausible-looking time-to-go is still cleared when the
     * load is below a realistic minimum, because there is no operating load to
     * sanity-check it against.
     */
    public function testLowLoadClearsPassthroughTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(85.0, 26.6, 3.0, '12'),
            self::LIFOPO4_24_100
        );

        $this->assertSame(85.0, $out['battery_soc_percent']);
        $this->assertNull($out['time_to_go_display'], '3W is below the load floor, so the TTG is unverifiable');
    }

    /**
     * The 4d2 shape at the resolution layer: a null load leaves nothing to
     * check the time-to-go against, so the hours figure is cleared.
     */
    public function testNullLoadClearsPassthroughTtg(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(1.5, 20.6, null, '240'),
            self::LIFOPO4_24_100
        );

        $this->assertNull($out['time_to_go_display'], 'null load means the TTG cannot be vouched for');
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

    /**
     * The provider passes battery power through to the estimator, so the
     * charging gate works at this layer: a lead bank charging at 14.4V with a
     * valid 80% keeps its raw reading even though the curve reads the charging
     * voltage as ~100%. This is CodeRabbit's finding, pinned at the pipeline.
     */
    public function testChargingCurrentKeepsValidReportedSoc(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(80.0, 14.4, 100.0, '12'),
            ['chemistry' => 'lead', 'nominal_voltage' => 12, 'capacity_ah' => 100],
            100.0
        );

        $this->assertSame(80.0, $out['battery_soc_percent'], 'charging voltage must not override a valid 80%');
        $this->assertSame(80.0, $out['battery_soc_reported_percent']);
    }

    /**
     * Alex's ruling at the provider layer: no reported SOC and current known to
     * be flowing means the voltage is a terminal voltage and the estimate is
     * biased with nothing to verify it against, so the snapshot fails closed.
     */
    public function testReportedNullWithCurrentFlowingFailsClosedAtProviderLayer(): void
    {
        $out = VrmStationPowerProvider::applyBatterySocResolution(
            $this->canonicalRow(null, 25.9, 250.0, null),
            self::LIFOPO4_24_100,
            150.0
        );

        $this->assertNull($out['battery_soc_percent'], 'current flowing with no raw must publish nothing');
        $this->assertNull($out['battery_soc_reported_percent']);
    }

    // ------------------------------------------------------------------
    // Pure per-bucket resolution: resolveBatterySocInBuckets
    // ------------------------------------------------------------------

    /**
     * Minimal ring bucket in the shape normalizeHistoryBuckets produces.
     * Only bv and bs matter to SOC resolution; the rest ride through
     * untouched.
     *
     * @param array{avg: float|null, min: float|null, max: float|null}|null $bv
     * @param array{avg: float|null, min: float|null, max: float|null}|null $bs
     */
    private function ringBucket(?array $bv, ?array $bs, ?array $bp = null): array
    {
        return [
            'ts' => 1700000100,
            'bv' => $bv,
            'bs' => $bs,
            'bp' => $bp,
            'pvp' => null,
            'pc' => null,
            'pb' => null,
            'consumption' => null,
            'solar_yield' => null,
            'relay' => null,
        ];
    }

    /**
     * Gross mismatch in the ring: 25.9V reporting 99.9% overrides to the
     * voltage estimate, and each of the bucket's three voltages maps through
     * the curve independently. The raw bs series is untouched.
     */
    public function testMismatchedBucketPublishesEstimateBlock(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 25.9, 'min' => 25.5, 'max' => 26.2],
            ['avg' => 99.9, 'min' => 99.9, 'max' => 99.9]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertCount(1, $out);
        $this->assertSame('estimate', $out[0]['soc_source']);
        $this->assertEqualsWithDelta(35.833, $out[0]['soc']['avg'], 0.01, 'estimate at 3.24V/cell');
        $this->assertEqualsWithDelta(19.375, $out[0]['soc']['min'], 0.01, 'min voltage maps independently');
        $this->assertEqualsWithDelta(61.667, $out[0]['soc']['max'], 0.01, 'max voltage maps independently');
        $this->assertSame(99.9, $out[0]['bs']['avg'], 'raw bs must be untouched');
    }

    /**
     * A healthy bucket keeps the reported values: 26.6V with 85% sits inside
     * the range the voltage supports, so raw wins and the soc block is the
     * raw block.
     */
    public function testHealthyBucketKeepsRawBlock(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 26.6, 'min' => 26.4, 'max' => 26.8],
            ['avg' => 85.0, 'min' => 84.0, 'max' => 86.0]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertSame('raw', $out[0]['soc_source']);
        $this->assertSame(85.0, $out[0]['soc']['avg']);
        $this->assertSame(84.0, $out[0]['soc']['min']);
        $this->assertSame(86.0, $out[0]['soc']['max']);
    }

    /**
     * Fail-closed per bucket: a configured bucket with no usable average
     * voltage publishes nothing, even though raw bs is present. Gaps stay
     * gaps; the raw bs series is untouched.
     */
    public function testConfiguredBucketWithoutVoltageFailsClosed(): void
    {
        $buckets = [$this->ringBucket(
            null,
            ['avg' => 45.0, 'min' => 45.0, 'max' => 45.0]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertSame('none', $out[0]['soc_source']);
        $this->assertNull($out[0]['soc']);
        $this->assertSame(45.0, $out[0]['bs']['avg'], 'raw bs must be untouched');
    }

    /**
     * A bucket with voltage but a null average voltage still fails closed:
     * the decision is made from the average pair, and there is no average.
     */
    public function testBucketWithNullAverageVoltageFailsClosed(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => null, 'min' => 25.5, 'max' => 26.2],
            ['avg' => 99.9, 'min' => 99.9, 'max' => 99.9]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertSame('none', $out[0]['soc_source']);
        $this->assertNull($out[0]['soc']);
    }

    /**
     * Configured bucket with no reported SOC but usable voltage: the estimate
     * stands on its own, same as the snapshot.
     */
    public function testConfiguredBucketWithoutReportedSocPublishesEstimate(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 25.9, 'min' => 25.9, 'max' => 25.9],
            null
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertSame('estimate', $out[0]['soc_source']);
        $this->assertEqualsWithDelta(35.833, $out[0]['soc']['avg'], 0.01);
        $this->assertNull($out[0]['bs'], 'no raw series to preserve');
    }

    /**
     * Unconfigured sites get no soc keys at all, so the public API keeps
     * falling back to the raw bs series. Buckets pass through unchanged.
     */
    public function testUnconfiguredBucketsGetNoSocKeys(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 25.9, 'min' => 25.9, 'max' => 25.9],
            ['avg' => 99.9, 'min' => 99.9, 'max' => 99.9]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, null);

        $this->assertArrayNotHasKey('soc', $out[0]);
        $this->assertArrayNotHasKey('soc_source', $out[0]);
        $this->assertSame($buckets[0], $out[0], 'unconfigured buckets must pass through unchanged');
    }

    /** An incomplete battery block degrades to unconfigured: no soc keys. */
    public function testIncompleteBatteryBlockLeavesBucketsUnchanged(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 25.9, 'min' => 25.9, 'max' => 25.9],
            ['avg' => 99.9, 'min' => 99.9, 'max' => 99.9]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, ['chemistry' => 'lifepo4']);

        $this->assertArrayNotHasKey('soc', $out[0]);
        $this->assertSame($buckets[0], $out[0]);
    }

    /**
     * Lead chemistry maps through its own curve: 23.6V (1.97V/cell) with a
     * reported 99.9% overrides to ~18.3%.
     */
    public function testLeadBucketOverrideUsesLeadCurve(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 23.6, 'min' => 23.6, 'max' => 23.6],
            ['avg' => 99.9, 'min' => 99.9, 'max' => 99.9]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets(
            $buckets,
            ['chemistry' => 'lead', 'nominal_voltage' => 24]
        );

        $this->assertSame('estimate', $out[0]['soc_source']);
        $this->assertEqualsWithDelta(18.333, $out[0]['soc']['avg'], 0.01);
    }

    /**
     * A NAN average voltage is no reading: the bucket fails closed rather
     * than sailing the non-finite value through the curve.
     */
    public function testBucketWithNanVoltageFailsClosed(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => NAN, 'min' => 25.5, 'max' => 26.2],
            ['avg' => 99.9, 'min' => 99.9, 'max' => 99.9]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertSame('none', $out[0]['soc_source']);
        $this->assertNull($out[0]['soc']);
    }

    /**
     * The ring path is current-aware too: a bucket whose average voltage reads
     * high while the shunt reports charging current keeps its raw bs block
     * instead of overriding up on the charger's voltage.
     */
    public function testChargingBucketKeepsRawBlock(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 27.0, 'min' => 26.8, 'max' => 27.2],
            ['avg' => 70.0, 'min' => 70.0, 'max' => 70.0],
            ['avg' => 150.0, 'min' => 140.0, 'max' => 160.0]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertSame('raw-gated', $out[0]['soc_source'], 'charging bucket must not override up');
        $this->assertSame(70.0, $out[0]['soc']['avg'], 'soc block is the raw bs block');
    }

    /**
     * Fail-closed per bucket with no reported SOC and current flowing: same
     * rule as the snapshot. The bucket publishes nothing.
     */
    public function testBucketWithoutReportedSocAndCurrentFlowingFailsClosed(): void
    {
        $buckets = [$this->ringBucket(
            ['avg' => 25.9, 'min' => 25.9, 'max' => 25.9],
            null,
            ['avg' => 150.0, 'min' => 150.0, 'max' => 150.0]
        )];

        $out = VrmStationPowerProvider::resolveBatterySocInBuckets($buckets, self::LIFOPO4_24_100);

        $this->assertSame('none', $out[0]['soc_source'], 'no raw + current flowing must publish nothing');
        $this->assertNull($out[0]['soc']);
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
                // Grid-align 30 minutes into the past: it always lands inside
                // the fetch window (which floors to the current time), so the
                // row actually forms a ring bucket. A raw time()*1000 would be
                // past the floor-aligned window end and get rejected. The bv
                // series only feeds the ring buckets; canonical voltage comes
                // from the BatterySummary widget below.
                $ts = VrmStationPowerProvider::alignToBucketGrid(time() - 1800) * 1000;
                $body = json_encode([
                    'success' => true,
                    'records' => [
                        'bv' => [[$ts, 25.9, 25.9, 25.9]],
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

    /**
     * A configured site attaches a resolved soc block to every ring bucket.
     * The mock's bv series (25.9V) and bs (99.9%) disagree grossly, so the
     * bucket resolves to the voltage estimate; raw bs is untouched. Pins the
     * wiring: fetchWithHistory attaches the resolved block to the buckets it
     * returns, not just to the snapshot.
     */
    public function testFetchWithHistoryAttachesResolvedSocToConfiguredBuckets(): void
    {
        $this->mockVrmResponses();

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN],
            null,
            self::LIFOPO4_24_100
        );

        $this->assertNotNull($result);
        $buckets = $result['history_buckets'];
        $this->assertNotEmpty($buckets, 'grid-aligned mock rows must form a bucket');
        $this->assertSame('estimate', $buckets[0]['soc_source']);
        $this->assertEqualsWithDelta(35.833, $buckets[0]['soc']['avg'], 0.01);
        $this->assertSame(99.9, $buckets[0]['bs']['avg'], 'raw bs must be untouched');
    }

    /**
     * An unconfigured site gets no soc keys at all, so the public API reads
     * their absence as "fall back to the raw bs series".
     */
    public function testFetchWithHistoryLeavesUnconfiguredBucketsWithoutSocKeys(): void
    {
        $this->mockVrmResponses();

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN],
            null
        );

        $this->assertNotNull($result);
        $buckets = $result['history_buckets'];
        $this->assertNotEmpty($buckets, 'grid-aligned mock rows must form a bucket');
        $this->assertArrayNotHasKey('soc', $buckets[0]);
        $this->assertArrayNotHasKey('soc_source', $buckets[0]);
        $this->assertSame(99.9, $buckets[0]['bs']['avg']);
    }

    /**
     * End to end: battery power rides the stats response and reaches the
     * snapshot decision. The widget reports a high 27.0V, the monitor reports a
     * valid 70%, and the shunt reports charging current, so the upward override
     * is gated and the raw 70% is published. Pins the bp extraction from the
     * stats records, not just the estimator's use of it.
     */
    public function testFetchWithHistoryChargingGateKeepsRawSoc(): void
    {
        $this->httpCalls = 0;
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token): array {
            $this->httpCalls++;

            if (str_contains($url, '/stats')) {
                $ts = VrmStationPowerProvider::alignToBucketGrid(time() - 1800) * 1000;
                $body = json_encode([
                    'success' => true,
                    'records' => [
                        'bv' => [[$ts, 27.0, 27.0, 27.0]],
                        'bs' => [[$ts, 70.0, 70.0, 70.0]],
                        'bp' => [[$ts, 150.0, 150.0, 150.0]],
                        'consumption' => [[$ts, 100.0, 90.0, 110.0]],
                    ],
                ]);

                return ['http_code' => 200, 'body' => $body, 'headers' => []];
            }

            if (str_contains($url, 'BatterySummary')) {
                $body = json_encode([
                    'success' => true,
                    'records' => [
                        'data' => [
                            '47' => ['value' => 27.0, 'formattedValue' => '27.00 V'],
                            '52' => ['value' => 36000, 'formattedValue' => '10.00 hrs'],
                        ],
                    ],
                ]);

                return ['http_code' => 200, 'body' => $body, 'headers' => []];
            }

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN],
            null,
            self::LIFOPO4_24_100
        );

        $this->assertNotNull($result);
        $this->assertSame(70.0, $result['canonical']['battery_soc_percent'], 'charging gate keeps the valid raw 70%');
        $this->assertSame(70.0, $result['canonical']['battery_soc_reported_percent']);
    }
}