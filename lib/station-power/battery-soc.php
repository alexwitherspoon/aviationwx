<?php
/**
 * Battery SOC estimation from pack voltage.
 *
 * Off-grid sites report state of charge two ways: the inverter's own SOC
 * (VRM calls it bs) and the raw pack voltage that rides along with it. In
 * the field the two have disagreed badly: a 24V LiFePO4 bank reported 99.9%
 * at 25.9V, another reported 100% at 20.59V. Voltages like those cannot
 * support those percentages.
 *
 * This module maps measured pack voltage to a plausible SOC using coarse
 * per-chemistry OCV curves, then decides between the reported value and the
 * estimate: when the measured voltage can support the reported value, the
 * reported value stays; when the two are grossly inconsistent, the estimate
 * wins. A configured site with no usable voltage fails closed and publishes
 * nothing, because a raw value nobody can check is worse than "---".
 * Deliberately coarse: reasonable, not precise. Voltage alone cannot
 * tell you LiFePO4 SOC to the percent, and pretending otherwise is how you
 * get confident wrong numbers.
 *
 * Pure and stateless: no config reads, no I/O, no storage. Callers decide
 * what to persist. Raw readings come back untouched in every result for
 * diagnostics; nothing here overwrites them.
 */

declare(strict_types=1);

/**
 * Resolves, estimates, and recomputes battery state of charge.
 *
 * Estimation interpolates linearly between curve points and extrapolates
 * along the end-segment slopes past the table ends, clamped to 0-100, so
 * the estimate is continuous rather than snapped to table steps.
 */
final class BatterySocEstimator
{
    /**
     * Rest OCV curves in volts per cell, ascending by voltage. Coarse on
     * purpose: the LiFePO4 plateau stays flat because that is the chemistry,
     * and the lead curve is approximate. Anchors are published rest-OCV
     * tables for 3.2V/cell LiFePO4 and 2.0V/cell AGM/gel lead.
     */
    private const OCV_CURVES = [
        'lifepo4' => [
            ['v' => 2.50, 'soc' => 0.0],   // discharge cutoff
            ['v' => 3.00, 'soc' => 10.0],
            ['v' => 3.20, 'soc' => 20.0],
            ['v' => 3.22, 'soc' => 30.0],
            ['v' => 3.25, 'soc' => 40.0],
            ['v' => 3.26, 'soc' => 50.0],
            ['v' => 3.27, 'soc' => 60.0],
            ['v' => 3.30, 'soc' => 70.0],
            ['v' => 3.32, 'soc' => 80.0],
            ['v' => 3.35, 'soc' => 90.0],
            ['v' => 3.40, 'soc' => 100.0], // rest, fully charged
        ],
        'lead' => [
            ['v' => 1.94, 'soc' => 0.0],   // cutoff
            ['v' => 1.95, 'soc' => 10.0],
            ['v' => 1.97, 'soc' => 20.0],
            ['v' => 1.99, 'soc' => 30.0],
            ['v' => 2.02, 'soc' => 40.0],
            ['v' => 2.04, 'soc' => 50.0],
            ['v' => 2.07, 'soc' => 60.0],
            ['v' => 2.09, 'soc' => 70.0],
            ['v' => 2.11, 'soc' => 80.0],
            ['v' => 2.13, 'soc' => 90.0],
            ['v' => 2.15, 'soc' => 100.0], // rest, fully charged
        ],
    ];

    /**
     * Series cell counts per chemistry and nominal pack voltage. Explicit
     * rather than computed: the arithmetic is ambiguous at the edges (48V
     * LiFePO4 is sold as both 15S and 16S). Unknown chemistry or voltage
     * means no estimate; we never guess.
     */
    private const CELL_COUNTS = [
        'lifepo4' => [12 => 4, 24 => 8, 48 => 16],
        'lead' => [12 => 6, 24 => 12, 48 => 24],
    ];

    /**
     * Voltage uncertainty per cell, in volts. Coarse on purpose: this band
     * has to absorb load sag, temperature drift, cell imbalance, and the
     * coarseness of the curve itself. On the flat LiFePO4 plateau the band
     * maps to a wide SOC range, which is what keeps healthy sites from
     * being false-flagged.
     */
    private const VOLTAGE_TOLERANCE_PER_CELL = 0.05;

    /**
     * Resolve the SOC to publish.
     *
     * Trusts the reported value when the measured voltage can support it,
     * and overrides with the voltage-based estimate on gross mismatch. A
     * configured site with no usable voltage fails closed: 'resolved' comes
     * back null (the display layer renders it as "---") rather than a raw
     * value that cannot be checked against physics.
     *
     * 'source' is 'raw' when the reported value is published, 'estimate'
     * when the voltage-based estimate is published, and 'none' when nothing
     * is published. The reported value comes back untouched in 'reported'
     * for diagnostics; nothing here writes anywhere.
     *
     * $capacityAh rides along with the config bundle but the cross-check
     * does not use it; recomputeTtgHours() is the consumer.
     *
     * @param string|null $chemistry      'lifepo4' or 'lead'; null means passthrough
     * @param int|null    $nominalVoltage Nominal pack voltage (12, 24, 48)
     * @param float|null  $capacityAh     Bank capacity in amp-hours
     * @param float|null  $reportedPercent Provider-reported SOC, raw
     * @param float|null  $packVolts      Measured pack voltage
     * @return array{overridden: bool, source: string, reported: float|null, resolved: float|null, estimated: float|null}
     */
    public static function resolve(
        ?string $chemistry,
        ?int $nominalVoltage,
        ?float $capacityAh,
        ?float $reportedPercent,
        ?float $packVolts
    ): array {
        // A non-finite reported value is garbage, not a reading. Treat it as
        // missing so the estimate branch handles it; NAN comparisons are all
        // false, so it would otherwise sail through the mismatch test and be
        // served as the resolved value.
        if ($reportedPercent !== null && !is_finite($reportedPercent)) {
            $reportedPercent = null;
        }

        // Configured site, missing or unusable voltage: fail closed. There
        // is nothing to check the reported value against, and a number we
        // cannot vouch for is worse than no number. Raw still rides back in
        // 'reported' for diagnostics.
        if (self::hasUsableConfig($chemistry, $nominalVoltage)
            && !self::hasUsableVoltage($packVolts)) {
            return [
                'overridden' => false,
                'source' => 'none',
                'reported' => $reportedPercent,
                'resolved' => null,
                'estimated' => null,
            ];
        }

        $estimated = self::estimateSocFromVolts($chemistry, $nominalVoltage, $packVolts);

        // Nothing reported to compare: the estimate stands on its own if the
        // config allows one, otherwise there is no data.
        if ($reportedPercent === null) {
            return [
                'overridden' => false,
                'source' => $estimated !== null ? 'estimate' : 'none',
                'reported' => null,
                'resolved' => $estimated,
                'estimated' => $estimated,
            ];
        }

        // No config: raw passthrough, never a guess. estimateSocFromVolts
        // only returns null here when the config is missing or unmapped; a
        // configured site without usable voltage was handled above.
        if ($estimated === null) {
            return [
                'overridden' => false,
                'source' => 'raw',
                'reported' => $reportedPercent,
                'resolved' => $reportedPercent,
                'estimated' => null,
            ];
        }

        // Gross mismatch test: is the reported value inside the SOC range
        // the measured voltage (plus tolerance) can actually support?
        [$low, $high] = self::supportedSocRange($chemistry, $nominalVoltage, $packVolts);
        $overridden = $reportedPercent < $low || $reportedPercent > $high;

        return [
            'overridden' => $overridden,
            'source' => $overridden ? 'estimate' : 'raw',
            'reported' => $reportedPercent,
            'resolved' => $overridden ? $estimated : $reportedPercent,
            'estimated' => $estimated,
        ];
    }

    /**
     * Whether the config describes a battery the estimator knows how to
     * handle: a known chemistry with a cell count for the nominal voltage.
     *
     * Public so pipeline callers can tell the fail-closed case (usable
     * config, unusable voltage) apart from the other nothing-to-publish case.
     *
     * @param string|null $chemistry      Chemistry name as configured
     * @param int|null    $nominalVoltage Nominal pack voltage in volts
     */
    public static function hasUsableConfig(?string $chemistry, ?int $nominalVoltage): bool
    {
        return $chemistry !== null
            && $nominalVoltage !== null
            && isset(self::OCV_CURVES[$chemistry])
            && isset(self::CELL_COUNTS[$chemistry][$nominalVoltage]);
    }

    /**
     * Whether a measured pack voltage is usable: finite and positive.
     * NAN comparisons are all false, so non-finite values have to be
     * rejected explicitly or they slip past every guard.
     *
     * Public for the same reason as hasUsableConfig(): pipeline callers
     * compose the two to detect the fail-closed case.
     *
     * @param float|null $packVolts Measured pack voltage in volts
     */
    public static function hasUsableVoltage(?float $packVolts): bool
    {
        return $packVolts !== null && is_finite($packVolts) && $packVolts > 0.0;
    }

    /**
     * Estimate SOC from pack voltage, or null when the config is missing or
     * unusable. Fine-grained: linear interpolation between curve points,
     * extrapolation along the end-segment slopes past the table ends,
     * clamped to 0-100.
     *
     * @param string|null $chemistry      'lifepo4' or 'lead'; anything else means no estimate
     * @param int|null    $nominalVoltage Nominal pack voltage; unmapped sizes mean no estimate
     * @param float|null  $packVolts      Measured pack voltage in volts; must be finite and positive
     * @return float|null Estimated SOC in percent
     */
    public static function estimateSocFromVolts(
        ?string $chemistry,
        ?int $nominalVoltage,
        ?float $packVolts
    ): ?float {
        if (!self::hasUsableConfig($chemistry, $nominalVoltage)
            || !self::hasUsableVoltage($packVolts)) {
            return null;
        }

        $cells = self::CELL_COUNTS[$chemistry][$nominalVoltage];
        $curve = self::OCV_CURVES[$chemistry];

        return self::socForCellVoltage($curve, $packVolts / $cells);
    }

    /**
     * Recompute time-to-go from a resolved SOC and a steady load:
     * capacity_Wh * SOC / load. VRM's own TTG is built on its SOC, so when
     * the SOC gets overridden this is the number to publish instead.
     *
     * NAN is a number as far as PHP is concerned (is_numeric(NAN) is
     * true), so every input is rejected explicitly: a NAN load slips past
     * the zero check, and a NAN SOC would silently clamp to a full bank.
     *
     * @param float $socPercent     Resolved SOC in percent, clamped to 0-100
     * @param int   $nominalVoltage Nominal pack voltage in volts
     * @param float $capacityAh     Bank capacity in amp-hours
     * @param float|null $loadWatts Steady load in watts
     * @return float|null Hours, or null when the inputs are unusable, the load
     *                    is unknown or near zero, or the computed hours exceed
     *                    the range the display cast can represent (null renders
     *                    as "---")
     */
    public static function recomputeTtgHours(
        float $socPercent,
        int $nominalVoltage,
        float $capacityAh,
        ?float $loadWatts
    ): ?float {
        if ($loadWatts === null || !is_finite($loadWatts) || $loadWatts <= 0.0) {
            return null;
        }
        if (!is_finite($socPercent) || !is_finite($capacityAh)) {
            return null;
        }
        if ($nominalVoltage <= 0 || $capacityAh <= 0.0) {
            return null;
        }

        $soc = max(0.0, min(100.0, $socPercent));
        $remainingWh = $nominalVoltage * $capacityAh * ($soc / 100.0);

        $hours = $remainingWh / $loadWatts;

        // Guard the result, not just the inputs. A near-float-max capacity_ah
        // overflows the product to INF, and a finite-but-huge one can exceed
        // the display layer's (int) round() cast, which publishes "0" or a
        // wrapped negative instead of the "---" that null renders. The bound
        // is strict: PHP_INT_MAX widens to 2^63 as a float, so a result
        // landing exactly on 2^63 already wraps the cast.
        return (is_finite($hours) && $hours < PHP_INT_MAX) ? $hours : null;
    }

    /**
     * The SOC range the measured voltage can support, given the tolerance
     * band: the low and high edges of the band, mapped through the curve.
     *
     * Precondition: resolve() only reaches this after estimateSocFromVolts()
     * has verified the config and voltage, so the lookups below are safe.
     *
     * @param string $chemistry      Known chemistry
     * @param int    $nominalVoltage Nominal pack voltage in volts
     * @param float  $packVolts      Measured pack voltage in volts
     * @return array{0: float, 1: float} [low, high] percent
     */
    private static function supportedSocRange(
        string $chemistry,
        int $nominalVoltage,
        float $packVolts
    ): array {
        $cells = self::CELL_COUNTS[$chemistry][$nominalVoltage];
        $curve = self::OCV_CURVES[$chemistry];
        $tolerance = self::VOLTAGE_TOLERANCE_PER_CELL * $cells;

        return [
            self::socForCellVoltage($curve, ($packVolts - $tolerance) / $cells),
            self::socForCellVoltage($curve, ($packVolts + $tolerance) / $cells),
        ];
    }

    /**
     * SOC for one cell's voltage: linear interpolation between curve
     * points, linear extrapolation along the end segments, clamped to
     * 0-100. Expects an ascending curve.
     *
     * @param array $curve  Ascending OCV curve of ['v' => volts, 'soc' => percent]
     * @param float $perCell This cell's voltage in volts
     */
    private static function socForCellVoltage(array $curve, float $perCell): float
    {
        $count = count($curve);
        $floor = $curve[0];
        $ceiling = $curve[$count - 1];

        if ($perCell <= $floor['v']) {
            $slope = ($curve[1]['soc'] - $floor['soc']) / ($curve[1]['v'] - $floor['v']);
            $soc = $floor['soc'] + ($perCell - $floor['v']) * $slope;
            return max(0.0, min(100.0, $soc));
        }

        if ($perCell >= $ceiling['v']) {
            $penult = $curve[$count - 2];
            $slope = ($ceiling['soc'] - $penult['soc']) / ($ceiling['v'] - $penult['v']);
            $soc = $ceiling['soc'] + ($perCell - $ceiling['v']) * $slope;
            return max(0.0, min(100.0, $soc));
        }

        for ($i = 0; $i < $count - 1; $i++) {
            $lo = $curve[$i];
            $hi = $curve[$i + 1];
            if ($perCell >= $lo['v'] && $perCell <= $hi['v']) {
                $fraction = ($perCell - $lo['v']) / ($hi['v'] - $lo['v']);
                return $lo['soc'] + $fraction * ($hi['soc'] - $lo['soc']);
            }
        }

        // Unreachable for an ascending curve; defensive fallback.
        return $ceiling['soc'];
    }
}