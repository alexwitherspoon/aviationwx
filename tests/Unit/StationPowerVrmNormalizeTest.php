<?php
/**
 * Unit tests: VRM provider normalization to canonical station-power JSON.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/constants.php';
require_once __DIR__ . '/../../lib/station-power/provider/VrmStationPowerProvider.php';

final class StationPowerVrmNormalizeTest extends TestCase
{
    public function testNormalizeFromStatsMapsLastRowAndKwToWatts(): void
    {
        $raw = json_decode(
            file_get_contents(__DIR__ . '/../Fixtures/station-power-vrm-stats-sample.json'),
            true
        );
        $this->assertIsArray($raw);

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse(
            $raw,
            null,
            1_700_000_100
        );

        $this->assertSame('vrm', $canonical['provider']);
        $this->assertSame(1_700_000_100, $canonical['fetched_at']);
        $this->assertSame(1700000000000, $canonical['sample_time_ms']);
        // bs row is [ts, avg, min, max]; the canonical current value is the avg
        $this->assertSame(85.5, $canonical['battery_soc_percent']);
        // consumption and solar_yield are watts; Pc/Pb are kW converted to watts
        $this->assertSame(120.0, $canonical['load_watts']);
        $this->assertSame(570.0, $canonical['solar_total_watts']);
        $this->assertSame(450.0, $canonical['solar_pc_watts']);
        $this->assertSame(120.0, $canonical['solar_pb_watts']);
        $this->assertNull($canonical['battery_volts']);
        $this->assertNull($canonical['time_to_go_display']);
        $this->assertSame('15mins', $canonical['stats_interval']);
        $this->assertNull($canonical['solar_daily_wh_utc']);
        $this->assertNull($canonical['load_daily_wh_utc']);
        $this->assertNull($canonical['solar_daily_wh_local']);
        $this->assertNull($canonical['load_daily_wh_local']);
    }

    /**
     * A non-finite last-row timestamp must not zero-fill sample_time_ms.
     * is_numeric admits INF and NAN, and (int) casts both to 0, so without the
     * guard a garbage timestamp reads as real data. INF/NAN/negative rows are
     * skipped; a valid sibling timestamp still wins.
     */
    public function testMaxSampleTimeMsIgnoresNonFiniteTimestamps(): void
    {
        // All rows INF: sample_time_ms must be null, never 0
        $stats = [
            'success' => true,
            'records' => [
                'bs' => [[INF, 85.0, 85.0, 85.0]],
                'consumption' => [[INF, 120.0, 120.0, 120.0]],
            ],
        ];
        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);
        $this->assertNull($canonical['sample_time_ms'], 'INF timestamps must not zero-fill sample_time_ms');

        // NAN and negative timestamps are also rejected
        $stats = [
            'success' => true,
            'records' => [
                'bs' => [[NAN, 85.0, 85.0, 85.0]],
                'consumption' => [[-5, 120.0, 120.0, 120.0]],
            ],
        ];
        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);
        $this->assertNull($canonical['sample_time_ms'], 'NAN and negative timestamps must not set sample_time_ms');

        // A valid sibling timestamp still wins when another row is INF
        $stats = [
            'success' => true,
            'records' => [
                'bs' => [[INF, 85.0, 85.0, 85.0]],
                'consumption' => [[1700000000000, 120.0, 120.0, 120.0]],
            ],
        ];
        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);
        $this->assertSame(1700000000000, $canonical['sample_time_ms'], 'A valid timestamp must still be picked');
    }

    public function testCanonicalCurrentValuesUseAvgNotMaxOnVariableRows(): void
    {
        // Live VRM four-element rows are [ts, avg, min, max] (probe-confirmed
        // 2026-12-19). When a bucket varies, the canonical current value must be
        // the average, not the max. The bs row below is a real sag bucket.
        $stats = [
            'success' => true,
            'records' => [
                'bs' => [[1700000000000, 24.50375, 9.81, 26.63]],
                'consumption' => [[1700000000000, 44.731, 40.0, 50.0]],
                'solar_yield' => [[1700000000000, 57.0, 55.0, 58.0]],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);

        $this->assertSame(24.50375, $canonical['battery_soc_percent']);
        $this->assertSame(44.731, $canonical['load_watts']);
        $this->assertSame(57.0, $canonical['solar_total_watts']);
    }

    public function testNormalizeWithBatterySummaryWidgetExtractsVoltsAndTtg(): void
    {
        $stats = ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]];
        $widget = [
            'success' => true,
            'records' => [
                'data' => [
                    '47' => ['value' => 52.1, 'formattedValue' => '52.10 V'],
                    '52' => ['value' => 3600, 'formattedValue' => '1h'],
                ],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, $widget, 1000);

        $this->assertSame(52.1, $canonical['battery_volts']);
        $this->assertSame('1h', $canonical['time_to_go_display']);
    }

    public function testNormalizePrefersSolarYieldOverPcPlusPb(): void
    {
        $stats = [
            'success' => true,
            'records' => [
                'bs' => [[1700000000000, 50.0, 50.0, 50.0]],
                'consumption' => [[1700000000000, 44.731, 44.0, 45.0]],
                'solar_yield' => [[1700000000000, 57.0, 55.0, 58.0]],
                'Pc' => [[1700000000000, 0.01, 0.01, 0.02]],
                'Pb' => [[1700000000000, 0.0, 0.0, 0.0]],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);

        $this->assertSame(57.0, $canonical['solar_total_watts']);
        $this->assertSame(10.0, $canonical['solar_pc_watts']);
        $this->assertSame(0.0, $canonical['solar_pb_watts']);
    }

    public function testNormalizeSolarYieldIsWattsNotKilowatts(): void
    {
        $stats = [
            'success' => true,
            'records' => [
                'bs' => [[1700000000000, 50.0, 50.0, 50.0]],
                'consumption' => [[1700000000000, 10.0, 10.0, 10.0]],
                'solar_yield' => [[1700000000000, 49.972, 48.0, 52.0]],
                'Pc' => [[1700000000000, 0.02, 0.02, 0.02]],
                'Pb' => [[1700000000000, 0.0, 0.0, 0.0]],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);

        $this->assertSame(49.972, $canonical['solar_total_watts']);
        $this->assertSame(20.0, $canonical['solar_pc_watts']);
    }

    public function testNormalizeConsumptionIsWattsNotKilowatts(): void
    {
        $stats = [
            'success' => true,
            'records' => [
                'bs' => [[1700000000000, 50.0, 50.0, 50.0]],
                'consumption' => [[1700000000000, 44.731, 40.0, 50.0]],
                'Pc' => [[1700000000000, 0.01, 0.01, 0.02]],
                'Pb' => [[1700000000000, 0.0, 0.0, 0.0]],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);

        $this->assertSame(44.731, $canonical['load_watts']);
        $this->assertSame(10.0, $canonical['solar_total_watts']);
        $this->assertSame(10.0, $canonical['solar_pc_watts']);
        $this->assertSame(0.0, $canonical['solar_pb_watts']);
    }

    public function testNonFiniteStatsValuesBecomeNullNotUnencodableCache(): void
    {
        // 1e400 json_decodes to float INF. INF passes is_numeric but is not
        // json_encode-able, so one bad reading would fail saveStationPowerCache
        // for the whole airport. Every canonical reader treats non-finite as
        // null, same as the ring guard: no data, never zero, never a broken
        // cache file.
        $stats = json_decode(
            '{"success": true, "records": {'
            . '"bs": [[1700000000000, 1e400, 1e400, 1e400]],'
            . '"consumption": [[1700000000000, 1e400, 1e400, 1e400]],'
            . '"solar_yield": [[1700000000000, 1e400, 1e400, 1e400]],'
            . '"Pc": [[1700000000000, 1e400, 1e400, 1e400]],'
            . '"Pb": [[1700000000000, 1e400, 1e400, 1e400]]'
            . '}}',
            true
        );

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, null, 1);

        $this->assertNull($canonical['battery_soc_percent']);
        $this->assertNull($canonical['load_watts']);
        $this->assertNull($canonical['solar_total_watts']);
        $this->assertNull($canonical['solar_pc_watts']);
        $this->assertNull($canonical['solar_pb_watts']);
        // The real proof: the canonical row must stay encodable, or the cache
        // write fails for every field at once.
        $this->assertIsString(json_encode($canonical));
    }

    public function testNonFiniteWidgetVoltageBecomesNull(): void
    {
        // Same INF defense on the widget voltage path: a 1e400 reading is no
        // data, not a failed cache write.
        $stats = ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]];
        $widget = json_decode(
            '{"success": true, "records": {"data": {"47": {"value": 1e400, "formattedValue": "52.10 V", "unit": "V"}}}}',
            true
        );

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, $widget, 1);

        $this->assertSame(90.0, $canonical['battery_soc_percent']);
        $this->assertNull($canonical['battery_volts']);
        $this->assertIsString(json_encode($canonical));
    }

    public function testNonFiniteTtgMetaValueBecomesNull(): void
    {
        // TTG meta 52 with a 1e400 value: (string) INF is "INF", not a display.
        // Non-finite TTG is no data here too, and the row must stay encodable.
        $stats = ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]];
        $widget = json_decode(
            '{"success": true, "records": {"data": {"52": {"value": 1e400}}}}',
            true
        );

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, $widget, 1);

        $this->assertNull($canonical['time_to_go_display']);
        $this->assertIsString(json_encode($canonical));
    }

    public function testNonFiniteTtgFallbackEntryBecomesNull(): void
    {
        // Same defense on the description-scan fallback: a TTG-shaped row with
        // 1e400 and no formattedValue must not stringify to "INF".
        $stats = ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]];
        $widget = json_decode(
            '{"success": true, "records": {"data": {"100": {"description": "Time to go", "value": 1e400}}}}',
            true
        );

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, $widget, 1);

        $this->assertNull($canonical['time_to_go_display']);
        $this->assertIsString(json_encode($canonical));
    }

    public function testNormalizeWithBatterySummaryWidgetFallbackMetaIds(): void
    {
        $stats = ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]];
        $widget = [
            'success' => true,
            'records' => [
                'data' => [
                    '99' => [
                        'description' => 'Battery voltage',
                        'value' => 52.1,
                        'formattedValue' => '52.10 V',
                        'unit' => 'V',
                    ],
                    '100' => [
                        'description' => 'Time to go',
                        'value' => 3600,
                        'formattedValue' => '1h',
                    ],
                ],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, $widget, 1000);

        $this->assertSame(52.1, $canonical['battery_volts']);
        $this->assertSame('1h', $canonical['time_to_go_display']);
    }

    public function testMergeOverallstatsUsesSolarYieldAndConsumption(): void
    {
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $overall = [
            'today' => [
                'totals' => [
                    'solar_yield' => 12.5,
                    'consumption' => 8.25,
                ],
            ],
        ];

        $merged = VrmStationPowerProvider::mergeOverallstatsIntoCanonical($base, $overall);

        $this->assertSame(12.5, $merged['solar_daily_wh_utc']);
        $this->assertSame(8.25, $merged['load_daily_wh_utc']);
    }

    public function testMergeOverallstatsFallbackPcPlusPbWhenNoSolarYield(): void
    {
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $overall = [
            'records' => [
                'today' => [
                    'totals' => [
                        'Pc' => 6.33,
                        'Pb' => 7.77,
                        'consumption' => 4.1,
                    ],
                ],
            ],
        ];

        $merged = VrmStationPowerProvider::mergeOverallstatsIntoCanonical($base, $overall);

        $this->assertSame(14100.0, $merged['solar_daily_wh_utc']);
        $this->assertSame(4.1, $merged['load_daily_wh_utc']);
    }

    public function testMergeOverallstatsNonFiniteSolarYieldFallsThroughToPcPb(): void
    {
        // A present-but-1e400 solar_yield must not mask the Pc/Pb fallback.
        // Before the is_finite branch guard, the INF yield won the branch, the
        // post-check nulled it, and the elseif never ran: real watts became
        // null. With the guard, the fall-through picks Pc + Pb like any missing
        // solar_yield.
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $overall = json_decode(
            '{"today": {"totals": {"solar_yield": 1e400, "Pc": 6.33, "Pb": 7.77, "consumption": 4.1}}}',
            true
        );

        $merged = VrmStationPowerProvider::mergeOverallstatsIntoCanonical($base, $overall);

        $this->assertSame(14100.0, $merged['solar_daily_wh_utc']);
        $this->assertSame(4.1, $merged['load_daily_wh_utc']);
    }

    public function testMergeLocalDailyWhFromHourlyStatsUsesLocalMidnightToNow(): void
    {
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $tsMs = strtotime('2024-01-15 12:00:00 UTC') * 1000;
        $hourly = [
            'success' => true,
            'records' => [
                // avg (100) differs from min (80) and max (120): this pins the
                // hourly selector to the average column, so reading min or max
                // instead would fail the assertion below.
                'solar_yield' => [[$tsMs, 100.0, 80.0, 120.0]],
                'consumption' => [[$tsMs, 50.0, 40.0, 60.0]],
            ],
        ];

        $merged = VrmStationPowerProvider::mergeLocalDailyWhFromStats(
            $base,
            $hourly,
            'UTC',
            strtotime('2024-01-15 14:00:00 UTC')
        );

        $this->assertSame(100.0, $merged['solar_daily_wh_local']);
        $this->assertSame(50.0, $merged['load_daily_wh_local']);
    }

    public function testMergeLocalDailyWhFromHourlyStatsPcPbFallbackKilowatts(): void
    {
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $tsMs = strtotime('2024-01-15 12:00:00 UTC') * 1000;
        $hourly = [
            'success' => true,
            'records' => [
                'Pc' => [[$tsMs, 0.1, 0.1, 0.1]],
                'Pb' => [[$tsMs, 0.02, 0.02, 0.02]],
                'consumption' => [[$tsMs, 30.0, 30.0, 30.0]],
            ],
        ];

        $merged = VrmStationPowerProvider::mergeLocalDailyWhFromStats(
            $base,
            $hourly,
            'UTC',
            strtotime('2024-01-15 14:00:00 UTC')
        );

        $this->assertSame(120.0, $merged['solar_daily_wh_local']);
        $this->assertSame(30.0, $merged['load_daily_wh_local']);
    }

    public function testMergeLocalDailyWhAccumulatedOverflowBecomesNull(): void
    {
        // Two near-max finite solar_yield rows: each passes the per-row guard,
        // but the running sum overflows to INF. The accumulate guard turns the
        // result back into no data instead of an unencodable value.
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $noon = strtotime('2024-01-15 12:00:00 UTC');
        $hourly = [
            'success' => true,
            'records' => [
                'solar_yield' => [
                    [$noon * 1000, 1.79e308, 1.79e308, 1.79e308],
                    [($noon + 3600) * 1000, 1.79e308, 1.79e308, 1.79e308],
                ],
            ],
        ];

        $merged = VrmStationPowerProvider::mergeLocalDailyWhFromStats(
            $base,
            $hourly,
            'UTC',
            $noon + 7200
        );

        $this->assertNull($merged['solar_daily_wh_local']);
        $this->assertIsString(json_encode($merged));
    }

    public function testMergeLocalDailyWhPcPbSumOverflowBecomesNull(): void
    {
        // Pc and Pb each integrate to a near-max finite Wh (one row, kW scaled);
        // the sumOptionalWatts add overflows to INF and must become no data
        // instead of failing the cache write.
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $noon = strtotime('2024-01-15 12:00:00 UTC');
        $hourly = [
            'success' => true,
            'records' => [
                'Pc' => [[$noon * 1000, 1.79e305, 1.79e305, 1.79e305]],
                'Pb' => [[$noon * 1000, 1.79e305, 1.79e305, 1.79e305]],
            ],
        ];

        $merged = VrmStationPowerProvider::mergeLocalDailyWhFromStats(
            $base,
            $hourly,
            'UTC',
            $noon + 7200
        );

        $this->assertNull($merged['solar_daily_wh_local']);
        $this->assertIsString(json_encode($merged));
    }

    public function testMergeDiagnosticsFillsNullBatteryVoltsAndTtg(): void
    {
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );
        $this->assertNull($base['battery_volts']);
        $this->assertNull($base['time_to_go_display']);

        $diag = json_decode(
            file_get_contents(__DIR__ . '/../Fixtures/station-power-vrm-diagnostics-sample.json'),
            true
        );
        $this->assertIsArray($diag);

        $merged = VrmStationPowerProvider::mergeDiagnosticsBatteryFields($base, $diag);

        $this->assertSame(26.29, $merged['battery_volts']);
        $this->assertSame('240h', $merged['time_to_go_display']);
    }

    public function testNormalizeTimeToGoDisplayRoundsHoursAndStripsDecimals(): void
    {
        $this->assertSame('240', VrmStationPowerProvider::normalizeTimeToGoDisplay('240.00 hrs'));
        $this->assertSame('240', VrmStationPowerProvider::normalizeTimeToGoDisplay('240h'));
        $this->assertSame('2', VrmStationPowerProvider::normalizeTimeToGoDisplay('1.5 hours'));
        $this->assertSame('1', VrmStationPowerProvider::normalizeTimeToGoDisplay('1h'));
        $this->assertNull(VrmStationPowerProvider::normalizeTimeToGoDisplay('0.00 hrs'));
        $this->assertNull(VrmStationPowerProvider::normalizeTimeToGoDisplay(null));
        $this->assertSame('about 2 days', VrmStationPowerProvider::normalizeTimeToGoDisplay('about 2 days'));
    }

    public function testNormalizeStripsUselessZeroTtgFromWidget(): void
    {
        $stats = ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]];
        $widget = [
            'success' => true,
            'records' => [
                'data' => [
                    '47' => ['value' => 52.1, 'formattedValue' => '52.10 V'],
                    '52' => ['value' => 0, 'formattedValue' => '0.00 hrs'],
                ],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse($stats, $widget, 1000);

        $this->assertSame(52.1, $canonical['battery_volts']);
        $this->assertNull($canonical['time_to_go_display']);
    }

    public function testMergeDiagnosticsFillsTtgWhenWidgetOnlySentZeroHours(): void
    {
        $stats = ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]];
        $widget = [
            'success' => true,
            'records' => [
                'data' => [
                    '47' => ['value' => 52.1, 'formattedValue' => '52.10 V'],
                    '52' => ['value' => 0, 'formattedValue' => '0.00 hrs'],
                ],
            ],
        ];
        $base = VrmStationPowerProvider::normalizeFromStatsResponse($stats, $widget, 1000);
        $this->assertNull($base['time_to_go_display']);

        $diag = json_decode(
            file_get_contents(__DIR__ . '/../Fixtures/station-power-vrm-diagnostics-sample.json'),
            true
        );
        $this->assertIsArray($diag);

        $merged = VrmStationPowerProvider::mergeDiagnosticsBatteryFields($base, $diag);

        $this->assertSame('240h', $merged['time_to_go_display']);
    }

    public function testDiagnosticsSkipsFirstUselessTtgRowWhenLaterRowIsValid(): void
    {
        $diag = [
            'success' => true,
            'records' => [
                [
                    'code' => 'ttg',
                    'name' => 'Time to go',
                    'formattedValue' => '0.00 hrs',
                ],
                [
                    'code' => 'ttg',
                    'name' => 'Time to go',
                    'formattedValue' => '240h',
                ],
            ],
        ];
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            null,
            1000
        );

        $merged = VrmStationPowerProvider::mergeDiagnosticsBatteryFields($base, $diag);

        $this->assertSame('240h', $merged['time_to_go_display']);
    }

    public function testMergeDiagnosticsDoesNotOverwriteExistingWidgetValues(): void
    {
        $widget = [
            'success' => true,
            'records' => [
                'data' => [
                    '47' => ['value' => 52.1, 'formattedValue' => '52.10 V'],
                    '52' => ['value' => 3600, 'formattedValue' => '1h'],
                ],
            ],
        ];
        $base = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            $widget,
            1000
        );
        $diag = json_decode(
            file_get_contents(__DIR__ . '/../Fixtures/station-power-vrm-diagnostics-sample.json'),
            true
        );
        $merged = VrmStationPowerProvider::mergeDiagnosticsBatteryFields($base, is_array($diag) ? $diag : null);

        $this->assertSame(52.1, $merged['battery_volts']);
        $this->assertSame('1h', $merged['time_to_go_display']);
    }

    public function testWidgetBatteryVoltageUsesMaxWhenCellAndBankPresent(): void
    {
        $widget = [
            'success' => true,
            'records' => [
                'data' => [
                    '47' => [
                        'description' => 'Cell voltage',
                        'unit' => 'V',
                        'value' => 4.2,
                        'formattedValue' => '4.20 V',
                    ],
                    '99' => [
                        'description' => 'Battery voltage',
                        'unit' => 'V',
                        'value' => 26.35,
                        'formattedValue' => '26.35 V',
                    ],
                    '52' => ['value' => 3600, 'formattedValue' => '240h'],
                ],
            ],
        ];

        $canonical = VrmStationPowerProvider::normalizeFromStatsResponse(
            ['success' => true, 'records' => ['bs' => [[1700000000000, 90.0, 90.0, 90.0]]]],
            $widget,
            1000
        );

        $this->assertSame(26.35, $canonical['battery_volts']);
        $this->assertSame('240h', $canonical['time_to_go_display']);
    }

    public function testMergeDiagnosticsReplacesSuspectLowVoltageWithBankReading(): void
    {
        $base = [
            'battery_volts' => 4.2,
            'time_to_go_display' => '240h',
        ];
        $diag = json_decode(
            file_get_contents(__DIR__ . '/../Fixtures/station-power-vrm-diagnostics-sample.json'),
            true
        );
        $this->assertIsArray($diag);
        $merged = VrmStationPowerProvider::mergeDiagnosticsBatteryFields($base, $diag);

        $this->assertSame(26.29, $merged['battery_volts']);
    }
}
