<?php
/**
 * Unit tests: VRM provider normalization to rolling ring history buckets.
 *
 * Pure-function tests only, same shape as StationPowerVrmNormalizeTest: no HTTP.
 * Row shapes come from live VRM probes (2026-12-18): four-element rows are
 * [ts_ms, avg, min, max] and two-element rows are [ts_ms, value].
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/constants.php';
require_once __DIR__ . '/../../lib/station-power/provider/VrmStationPowerProvider.php';

final class StationPowerVrmHistoryTest extends TestCase
{
    /** All ring attribute fields, in bucket field order. */
    private const FIELDS = ['bv', 'bs', 'bp', 'pvp', 'pc', 'pb', 'consumption', 'solar_yield', 'relay'];

    /** A grid-aligned bucket ts (1700000100 / 900 = 1888889). */
    private const BASE_TS = 1700000100;

    /**
     * Query window handed to normalizeHistoryBuckets. Mirrors the provider's
     * 48h STATS_WINDOW_SECONDS around BASE_TS; every row ts used in this file
     * falls inside it.
     */
    private const WINDOW_START = self::BASE_TS - 172800;
    private const WINDOW_END = self::BASE_TS + 172800;

    public function testAlignToBucketGridFloorsUnalignedTimestamps(): void
    {
        $this->assertSame(1700000100, VrmStationPowerProvider::alignToBucketGrid(1700000123));
        $this->assertSame(1795599000, VrmStationPowerProvider::alignToBucketGrid(1795599608));
        foreach ([1700000001, 1700000899, 1795599999] as $ts) {
            $aligned = VrmStationPowerProvider::alignToBucketGrid($ts);
            $this->assertSame(0, $aligned % 900, 'Aligned ts must be a multiple of the grid');
            $this->assertLessThanOrEqual($ts, $aligned);
        }
    }

    public function testAlignToBucketGridKeepsAlignedTimestamps(): void
    {
        $this->assertSame(self::BASE_TS, VrmStationPowerProvider::alignToBucketGrid(self::BASE_TS));
    }

    public function testStatsWindowSpanKeepsStartAligned(): void
    {
        // The provider queries end - STATS_WINDOW_SECONDS (172800). The span must
        // be a multiple of the 900s grid, otherwise a grid-aligned end produces an
        // unaligned start. Pin the arithmetic; the constant itself is private.
        $this->assertSame(0, 172800 % 900);
    }

    public function testFourElementRowsMapEmpiricalAvgMinMaxOrder(): void
    {
        // Sag bucket from live data: only [ts, avg, min, max] satisfies min <= avg <= max.
        $records = ['bv' => [[1700000100000, 24.50375, 9.81, 26.63]]];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $bucket = $buckets[0];
        $this->assertSame(self::BASE_TS, $bucket['ts']);
        $this->assertSame(['avg' => 24.50375, 'min' => 9.81, 'max' => 26.63], $bucket['bv']);
        foreach (self::FIELDS as $field) {
            if ($field === 'bv') {
                continue;
            }
            $this->assertNull($bucket[$field], "Absent series must leave {$field} null");
        }
    }

    public function testTwoElementRowsMapValueToAvgOnly(): void
    {
        $records = ['bp' => [[1700000100000, -12.4]]];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        // bp arrives in watts; no conversion. Single sample: no fabricated min/max.
        $this->assertSame(['avg' => -12.4, 'min' => null, 'max' => null], $buckets[0]['bp']);
    }

    public function testFalseSeriesLeaveFieldsNull(): void
    {
        $records = [
            'bs' => [[1700000100000, 85.0, 84.0, 86.0]],
            'Pc' => false,
            'cRelay1' => false,
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertSame(['avg' => 85.0, 'min' => 84.0, 'max' => 86.0], $buckets[0]['bs']);
        // Sites without the hardware report false, never zero.
        $this->assertNull($buckets[0]['pc']);
        $this->assertNull($buckets[0]['relay']);
    }

    public function testRowWithNoNumericValuesLeavesFieldNull(): void
    {
        $records = [
            'bp' => [[1700000100000, false, false, false]],
            'bs' => [[1700000100000, 50.0, 49.0, 51.0]],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        // A row that reported nothing numeric is no data, same as an absent series.
        $this->assertNull($buckets[0]['bp']);
        $this->assertNotNull($buckets[0]['bs']);
    }

    public function testNonFiniteValuesTreatedAsNoData(): void
    {
        // A stats value of 1e400 json_decodes to float INF. INF passes
        // is_numeric but json_encode cannot encode it, which would fail the
        // whole ring write for every bucket, not just the bad row. Non-finite
        // values are no data, same as false or null.
        $records = json_decode(
            '{"bs": [[1700000100000, 1e400, 1e400, 1e400]],'
            . ' "bv": [[1700000100000, 26.0, 25.0, 27.0]]}',
            true
        );

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertNull($buckets[0]['bs'], 'INF values must become no data, not a failed ring write');
        $this->assertSame(['avg' => 26.0, 'min' => 25.0, 'max' => 27.0], $buckets[0]['bv']);
        // The surviving bucket set must stay json_encode-able.
        $this->assertNotFalse(json_encode($buckets));
    }

    public function testKwMultiplyOverflowBecomesNoData(): void
    {
        // 1.8e305 is finite, but 1.8e305 * 1000 overflows to INF. The guard
        // runs after the kW multiply, matching solarKwToWatts in the canonical
        // path: the derived value is checked, not just the input.
        $records = ['Pc' => [[1700000100000, 1.0, 1.8e305, 1.8e305]]];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertSame(['avg' => 1000.0, 'min' => null, 'max' => null], $buckets[0]['pc']);
        $this->assertNotFalse(json_encode($buckets));
    }

    public function testDuplicateRowAvgOverflowBecomesNull(): void
    {
        // Duplicate rows for one bucket: 1.7e308 + 1.7e308 overflows to INF
        // before the /2, so the averaged sample is no data. min and max pick
        // instead of add, so they survive.
        $t0 = 1700000100000;
        $records = [
            'bs' => [
                [$t0, 1.7e308, 1.7e308, 1.7e308],
                [$t0, 1.7e308, 1.7e308, 1.7e308],
            ],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertSame(['avg' => null, 'min' => 1.7e308, 'max' => 1.7e308], $buckets[0]['bs']);
        $this->assertNotFalse(json_encode($buckets));
    }

    public function testDuplicateRowsWeightedMeanNotSequentialAverage(): void
    {
        // Three duplicate rows for one bucket, each contributing one avg sample.
        // The merged avg is the true mean of every sample, not a running mean of
        // means: (10 + 20) / 2 = 15 then (15 + 30) / 2 = 22.5 is wrong, while
        // (10 + 20 + 30) / 3 = 20 is right. A sequential average would report 22.5.
        $t0 = 1700000100000;
        $records = [
            'bs' => [
                [$t0, 10.0, 9.0, 11.0],
                [$t0, 20.0, 19.0, 21.0],
                [$t0, 30.0, 29.0, 31.0],
            ],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertSame(['avg' => 20.0, 'min' => 9.0, 'max' => 31.0], $buckets[0]['bs']);
        $this->assertNotFalse(json_encode($buckets));
    }

    public function testKwAttributesConvertAndWattAttributesPassThrough(): void
    {
        $records = [
            'Pc' => [[1700000100000, 0.45, 0.44, 0.46]],
            'Pb' => [[1700000100000, 0.12, 0.11, 0.13]],
            'bp' => [[1700000100000, -8.2, -8.3, -8.1]],
            'PVP' => [[1700000100000, 67.0, 66.0, 68.0]],
            'consumption' => [[1700000100000, 123.0, 120.0, 125.0]],
            'solar_yield' => [[1700000100000, 5678.0, 5600.0, 5700.0]],
            'bv' => [[1700000100000, 26.97, 26.9, 27.02]],
            'cRelay1' => [[1700000100000, 1]],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $bucket = $buckets[0];
        // Pc and Pb arrive in kW; the ring stores watts like the canonical snapshot.
        $this->assertSame(['avg' => 450.0, 'min' => 440.0, 'max' => 460.0], $bucket['pc']);
        $this->assertSame(['avg' => 120.0, 'min' => 110.0, 'max' => 130.0], $bucket['pb']);
        // bp, PVP, consumption, solar_yield, bv, relay are already watts or unitless.
        $this->assertSame(['avg' => -8.2, 'min' => -8.3, 'max' => -8.1], $bucket['bp']);
        $this->assertSame(['avg' => 67.0, 'min' => 66.0, 'max' => 68.0], $bucket['pvp']);
        $this->assertSame(['avg' => 123.0, 'min' => 120.0, 'max' => 125.0], $bucket['consumption']);
        $this->assertSame(['avg' => 5678.0, 'min' => 5600.0, 'max' => 5700.0], $bucket['solar_yield']);
        $this->assertSame(['avg' => 26.97, 'min' => 26.9, 'max' => 27.02], $bucket['bv']);
        $this->assertSame(['avg' => 1.0, 'min' => null, 'max' => null], $bucket['relay']);
    }

    public function testBucketCountVarianceAcrossAttributesTolerated(): void
    {
        $t0 = 1700000100000;
        $t1 = 1700001000000;
        $t2 = 1700001900000;
        $records = [
            'bs' => [
                [$t0, 85.0, 84.0, 86.0],
                [$t1, 84.0, 83.0, 85.0],
                [$t2, 83.0, 82.0, 84.0],
            ],
            'consumption' => [
                [$t0, 120.0, 119.0, 121.0],
                [$t1, 118.0, 117.0, 119.0],
            ],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(3, $buckets);
        $this->assertSame(1700000100, $buckets[0]['ts']);
        $this->assertSame(1700001000, $buckets[1]['ts']);
        $this->assertSame(1700001900, $buckets[2]['ts']);
        // Shorter series leave a visible hole, never a zero fill.
        $this->assertNotNull($buckets[0]['consumption']);
        $this->assertNotNull($buckets[2]['bs']);
        $this->assertNull($buckets[2]['consumption']);
    }

    public function testMalformedRowsSkipped(): void
    {
        $records = [
            'bv' => [
                'garbage',
                [1700000100000],
                ['not-a-number', 26.0, 25.0, 27.0],
            ],
            'bs' => [[1700000100000, 85.0, 84.0, 86.0]],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertNull($buckets[0]['bv']);
        $this->assertNotNull($buckets[0]['bs']);
    }

    public function testUnexpectedRowLengthTreatedAsSingleValue(): void
    {
        // Three-element rows are not observed in the wild; treat as single value
        // rather than guess which column is missing.
        $records = ['bp' => [[1700000100000, -8.2, 99.0]]];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertSame(['avg' => -8.2, 'min' => null, 'max' => null], $buckets[0]['bp']);
    }

    public function testFiveElementRowCarriesNoMinMax(): void
    {
        // Only the documented four-element shape carries min/max at positions 2
        // and 3. A five-element row must not have its extra columns mistaken for
        // min/max; the primary value at index 1 is all that survives.
        $records = ['bp' => [[1700000100000, 10.0, 20.0, 30.0, 40.0]]];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertCount(1, $buckets);
        $this->assertSame(['avg' => 10.0, 'min' => null, 'max' => null], $buckets[0]['bp']);
    }

    public function testUnalignedRowTimestampsFloorToGridAndMerge(): void
    {
        $base = self::BASE_TS;
        $records = [
            'bv' => [
                [($base + 608) * 1000, 24.0, 20.0, 26.0],
                [$base * 1000, 22.0, 21.0, 23.0],
            ],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        // Both rows land in the same grid bucket: min takes the lower, max the
        // higher, avg averages the samples. One bucket, not two.
        $this->assertCount(1, $buckets);
        $this->assertSame($base, $buckets[0]['ts']);
        $this->assertSame(
            ['avg' => 23.0, 'min' => 20.0, 'max' => 26.0],
            $buckets[0]['bv']
        );
    }

    public function testBucketsSortedByTsAscending(): void
    {
        $records = [
            'bs' => [
                [1700001900000, 83.0, 82.0, 84.0],
                [1700000100000, 85.0, 84.0, 86.0],
                [1700001000000, 84.0, 83.0, 85.0],
            ],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertSame(
            [1700000100, 1700001000, 1700001900],
            array_column($buckets, 'ts')
        );
    }

    public function testEmptyRecordsYieldNoBuckets(): void
    {
        $this->assertSame([], VrmStationPowerProvider::normalizeHistoryBuckets([], self::WINDOW_START, self::WINDOW_END));
        $this->assertSame([], VrmStationPowerProvider::normalizeHistoryBuckets(['Pc' => false, 'Pb' => false], self::WINDOW_START, self::WINDOW_END));
    }

    public function testRowsOutsideTheQueryWindowAreRejectedBeforeCasting(): void
    {
        // 1e21 ms is is_numeric and parses to a float, but lands a bucket
        // eons past any query window. A pre-cast window check must reject it.
        // "1e999999" also passes is_numeric but casts to INF; is_finite must
        // catch it. Both would otherwise slip past a post-cast check, since
        // (int) saturates to PHP_INT_MAX and reads as "after the window" only
        // if the window check runs after the cast, which it does not.
        $records = [
            'Pc' => [
                [self::BASE_TS * 1000, 10.0, 10.0, 10.0],       // in window, kept
                [self::WINDOW_START * 1000, 11.0, 11.0, 11.0],  // exactly start, kept
                [self::WINDOW_END * 1000, 12.0, 12.0, 12.0],    // exactly end, kept
                [self::WINDOW_START * 1000 - 1000, 13.0, 13.0, 13.0], // 1s before, rejected
                [self::WINDOW_END * 1000 + 1000, 14.0, 14.0, 14.0],   // 1s after, rejected
                [1e21, 15.0, 15.0, 15.0],                       // huge float ms, rejected
                ['1e999999', 16.0, 16.0, 16.0],                 // casts to INF, rejected
            ],
        ];

        $buckets = VrmStationPowerProvider::normalizeHistoryBuckets($records, self::WINDOW_START, self::WINDOW_END);

        $this->assertSame(
            [self::WINDOW_START, self::BASE_TS, self::WINDOW_END],
            array_column($buckets, 'ts')
        );
    }

    public function testStatsUrlRequestsAllNineAttributes(): void
    {
        $method = new ReflectionMethod(VrmStationPowerProvider::class, 'buildStatsUrl');
        $method->setAccessible(true);
        $url = $method->invoke(null, 12345, 1700000100 - 172800, 1700000100, '15mins');

        $expected = ['bv', 'bs', 'bp', 'PVP', 'Pc', 'Pb', 'cRelay1', 'consumption', 'solar_yield'];
        foreach ($expected as $code) {
            $this->assertStringContainsString('attributeCodes%5B%5D=' . $code, $url);
        }
        // One stats call, nine attributes, no extra requests.
        $this->assertSame(9, substr_count($url, 'attributeCodes%5B%5D='));
    }
}