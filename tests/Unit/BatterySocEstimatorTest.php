<?php
/**
 * Unit tests: battery SOC estimation from pack voltage.
 *
 * Pins the real-world failure modes that motivated this work (c53 and 4d2
 * reporting ~100% at voltages that cannot support it), a healthy site that
 * must not be touched, and the interpolation/extrapolation behavior of the
 * chemistry curves.
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/battery-soc.php';

final class BatterySocEstimatorTest extends TestCase
{
    // ------------------------------------------------------------------
    // Must-override: raw is grossly inconsistent with what voltage supports
    // ------------------------------------------------------------------

    /**
     * c53 live failure: 24V LiFePO4 100Ah bank reading 25.9V (~3.24V/cell)
     * while VRM's bs reports 99.9%. The voltage can only support roughly
     * 20-65%, so 99.9% is a gross mismatch and the estimate wins.
     */
    public function testC53GrossMismatchOverridesRaw(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 99.9, 25.9);

        $this->assertTrue($result['overridden'], 'c53 raw 99.9% at 25.9V must override');
        $this->assertSame('estimate', $result['source']);
        $this->assertSame(99.9, $result['reported'], 'raw must be preserved for diagnostics');
        $this->assertEqualsWithDelta(35.8, $result['resolved'], 1.0, 'estimate at 3.24V/cell is ~36%');
        $this->assertEqualsWithDelta(35.8, $result['estimated'], 1.0);
    }

    /**
     * 4d2 live failure: 24V LiFePO4 bank at 20.59V (~2.57V/cell, at/below the
     * discharge cutoff) while VRM's bs reports 100%. Deep discharge must not
     * read as full.
     */
    public function testFourD2DeepDischargeOverridesRaw(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 100.0, 20.59);

        $this->assertTrue($result['overridden'], '4d2 raw 100% at 20.59V must override');
        $this->assertSame('estimate', $result['source']);
        $this->assertSame(100.0, $result['reported']);
        $this->assertEqualsWithDelta(1.5, $result['resolved'], 1.0, '2.57V/cell is essentially empty');
    }

    // ------------------------------------------------------------------
    // Must-not-touch: raw is consistent with the voltage, keep it
    // ------------------------------------------------------------------

    /**
     * A healthy site: 26.6V (~3.33V/cell, ~82% by the curve) with a reported
     * 85% sits inside the voltage-supported range. Overriding here would be a
     * false positive; raw is the better source, so it stays.
     */
    public function testHealthySiteKeepsRaw(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 85.0, 26.6);

        $this->assertFalse($result['overridden'], 'healthy site must not be overridden');
        $this->assertSame('raw', $result['source']);
        $this->assertSame(85.0, $result['resolved']);
        $this->assertEqualsWithDelta(81.7, $result['estimated'], 1.0, 'estimate is still computed for the trendline');
    }

    // ------------------------------------------------------------------
    // Fail closed: configured site, but no usable voltage to check against
    // ------------------------------------------------------------------

    /**
     * A configured site with no usable voltage publishes nothing: resolved
     * comes back null (the display layer renders it as "---") rather than a
     * raw value that cannot be checked against physics. NAN, INF, zero, and
     * negative voltages are all unusable; NAN comparisons are all false, so
     * they have to be rejected explicitly. Raw still rides back in
     * 'reported' for diagnostics.
     */
    #[DataProvider('unusableVoltageProvider')]
    public function testConfiguredSiteWithoutUsableVoltageFailsClosed(?float $packVolts): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 85.0, $packVolts);

        $this->assertFalse($result['overridden']);
        $this->assertSame('none', $result['source']);
        $this->assertSame(85.0, $result['reported'], 'raw is preserved even when nothing is published');
        $this->assertNull($result['resolved'], 'missing voltage must fail closed, not pass raw through');
        $this->assertNull($result['estimated']);
    }

    public static function unusableVoltageProvider(): array
    {
        return [
            'missing' => [null],
            'zero' => [0.0],
            'negative' => [-1.0],
            'nan' => [NAN],
            'infinite' => [INF],
        ];
    }

    /**
     * Reported null and no usable voltage: nothing to publish either way.
     */
    public function testReportedNullWithoutVoltageFailsClosed(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, null, null);

        $this->assertSame('none', $result['source']);
        $this->assertNull($result['resolved']);
        $this->assertNull($result['reported']);
    }

    // ------------------------------------------------------------------
    // Fine-grained interpolation along the curve
    // ------------------------------------------------------------------

    /**
     * The estimate must be continuous, not a snapped table step. 25.92V on an
     * 8S pack is 3.24V/cell, between the 30% (3.22V) and 40% (3.25V) points,
     * so it reads ~36.7%.
     */
    public function testInterpolationIsFineGrained(): void
    {
        $est = BatterySocEstimator::estimateSocFromVolts('lifepo4', 24, 25.92);

        $this->assertNotNull($est);
        $this->assertEqualsWithDelta(36.7, $est, 0.5);
        $this->assertNotSame(30.0, $est, 'must not snap to the lower bracket');
        $this->assertNotSame(40.0, $est, 'must not snap to the upper bracket');
    }

    /**
     * Below the table floor the estimate extrapolates along the bottom segment
     * slope and clamps to 0. 19.0V on 8S is 2.375V/cell, under the 2.50V floor.
     */
    public function testExtrapolatesBelowFloorClampsToZero(): void
    {
        $est = BatterySocEstimator::estimateSocFromVolts('lifepo4', 24, 19.0);

        $this->assertNotNull($est);
        $this->assertEqualsWithDelta(0.0, $est, 0.5);
    }

    /**
     * Above the table ceiling (charging/absorption) the estimate extrapolates
     * along the top segment slope and clamps to 100. 29.2V on 8S is 3.65V/cell,
     * the absorption endpoint.
     */
    public function testExtrapolatesAboveCeilingClampsToHundred(): void
    {
        $est = BatterySocEstimator::estimateSocFromVolts('lifepo4', 24, 29.2);

        $this->assertNotNull($est);
        $this->assertEqualsWithDelta(100.0, $est, 0.5);
    }

    // ------------------------------------------------------------------
    // Lead chemistry support
    // ------------------------------------------------------------------

    /**
     * Lead-acid has a sloped curve (more diagnostic than LiFePO4's plateau).
     * 24V lead is 12S; 24.6V is 2.05V/cell, between 50% (2.04V) and 60% (2.07V).
     */
    public function testLeadChemistryEstimates(): void
    {
        $est = BatterySocEstimator::estimateSocFromVolts('lead', 24, 24.6);

        $this->assertNotNull($est);
        $this->assertEqualsWithDelta(53.3, $est, 1.0);
    }

    // ------------------------------------------------------------------
    // No config means raw passthrough, never a guess
    // ------------------------------------------------------------------

    /**
     * A config gap is not the same as missing voltage: an unknown chemistry,
     * an unmapped nominal voltage, or a missing nominal voltage means "no
     * estimate, ever", so raw passes through even when the voltage is fine.
     * These never hit the fail-closed branch, which requires usable config.
     * 36V is a real 12S LiFePO4 size the module deliberately refuses.
     */
    #[DataProvider('unusableConfigProvider')]
    public function testUnusableConfigPassesRawThrough(?string $chemistry, ?int $nominalVoltage): void
    {
        $result = BatterySocEstimator::resolve($chemistry, $nominalVoltage, 100.0, 85.0, 26.6);

        $this->assertFalse($result['overridden']);
        $this->assertSame('raw', $result['source']);
        $this->assertSame(85.0, $result['resolved']);
        $this->assertNull($result['estimated']);
    }

    public static function unusableConfigProvider(): array
    {
        return [
            'unknown chemistry' => ['ternary', 24],
            'unmapped nominal voltage' => ['lifepo4', 36],
            'missing nominal voltage' => ['lifepo4', null],
        ];
    }

    public function testMissingChemistryPassesRawThrough(): void
    {
        $result = BatterySocEstimator::resolve(null, null, null, 85.0, 26.6);

        $this->assertFalse($result['overridden']);
        $this->assertSame('raw', $result['source']);
        $this->assertSame(85.0, $result['resolved']);
        $this->assertNull($result['estimated']);
    }

    // ------------------------------------------------------------------
    // Missing reported value
    // ------------------------------------------------------------------

    /**
     * VRM does not always emit bs. When the reported value is missing but the
     * config and voltage are usable, the estimate stands on its own.
     */
    public function testReportedNullUsesEstimateAlone(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, null, 26.6);

        $this->assertFalse($result['overridden']);
        $this->assertSame('estimate', $result['source']);
        $this->assertNull($result['reported']);
        $this->assertEqualsWithDelta(81.7, $result['resolved'], 1.0);
        $this->assertEqualsWithDelta(81.7, $result['estimated'], 1.0);
    }

    /**
     * No reported value and no usable config: there is nothing to publish, so
     * the source is 'none', not a misleading 'raw' with nothing raw.
     */
    public function testReportedNullWithoutConfigResolvesToNone(): void
    {
        $result = BatterySocEstimator::resolve(null, null, null, null, 26.6);

        $this->assertFalse($result['overridden']);
        $this->assertSame('none', $result['source']);
        $this->assertNull($result['resolved']);
        $this->assertNull($result['reported']);
        $this->assertNull($result['estimated']);
    }

    /**
     * A reported value outside 0-100 is garbage and sits outside any
     * voltage-supported range, so the estimate overrides it.
     */
    public function testOutOfRangeReportedIsOverridden(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 150.0, 26.6);

        $this->assertTrue($result['overridden']);
        $this->assertSame('estimate', $result['source']);
        $this->assertSame(150.0, $result['reported'], 'garbage raw is still preserved');
        $this->assertEqualsWithDelta(81.7, $result['resolved'], 1.0);
    }

    // ------------------------------------------------------------------
    // Current-aware gate: the override is direction- and current-aware
    //
    // The harm is asymmetric. A downward override (raw too high, voltage low)
    // catches a false full, and its failure mode (a bank sagging under load
    // reads lower than it is) is a safe false empty, so it always fires. An
    // upward override (raw too low, voltage high) can manufacture a false full
    // when the high voltage is the charger pushing the bank, not the state of
    // charge, so it is gated on whether current is known to be flowing.
    // ------------------------------------------------------------------

    /**
     * CodeRabbit's finding, pinned: a lead bank in bulk/absorption charge sits
     * at 14.4V (2.4V/cell), which the curve reads as ~100%. The monitor's 80%
     * is valid. Current is flowing into the bank, so the high voltage is the
     * charger, not the state of charge. The upward override must not fire;
     * raw stays. This is the regression the gate exists to prevent.
     */
    public function testChargingVoltageDoesNotOverrideValidReportedSoc(): void
    {
        $result = BatterySocEstimator::resolve('lead', 12, 100.0, 80.0, 14.4, 100.0);

        $this->assertFalse($result['overridden'], 'charging voltage must not override a valid 80%');
        $this->assertSame('raw-gated', $result['source'], 'the gate blocked it, which is not the same decision as a valid agreement');
        $this->assertSame(80.0, $result['resolved']);
        $this->assertSame(80.0, $result['reported']);
        $this->assertEqualsWithDelta(100.0, $result['estimated'], 0.5, 'estimate still computed for the trendline');
    }

    /**
     * Alex's ruling: with no reported SOC to cross-check and current known to
     * be flowing, the voltage is a terminal voltage, not OCV. The estimate is
     * biased and cannot be verified, so publish nothing rather than a number
     * that could be a false full. The estimate is still computed (it rides
     * back in 'estimated' for diagnostics) but not published.
     */
    public function testReportedNullWithCurrentFlowingFailsClosed(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, null, 26.6, 150.0);

        $this->assertSame('none', $result['source']);
        $this->assertNull($result['resolved']);
        $this->assertNull($result['reported']);
        $this->assertEqualsWithDelta(81.7, $result['estimated'], 1.0, 'estimate is computed but suppressed');
    }

    /**
     * 24V/100Ah C/20 threshold is 120W. 121W is flowing, so the upward
     * override is blocked and raw stays. Boundary just above the threshold.
     */
    public function testUpwardOverrideBlockedJustAboveFlowThreshold(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 50.0, 26.6, 121.0);

        $this->assertFalse($result['overridden']);
        $this->assertSame('raw-gated', $result['source']);
        $this->assertSame(50.0, $result['resolved']);
    }

    /**
     * The other side of the threshold. 12V/100Ah puts C/20 at 60W, so +50W
     * is below it: the gate treats the reading as resting and the upward
     * correction fires. This is the charge-tail and float regime, where a
     * drifted-low monitor near full is exactly what the correction is for.
     * A small charger sitting in absorption below full reads as full at
     * this boundary; the coarseness is deliberate. The paired test pins
     * the side that blocks.
     */
    public function testChargeBelowFlowThresholdIsTreatedAsResting(): void
    {
        $result = BatterySocEstimator::resolve('lead', 12, 100.0, 80.0, 14.4, 50.0);

        $this->assertTrue($result['overridden'], 'below C/20 the gate treats the bank as resting, so the upward correction fires');
        $this->assertSame('estimate', $result['source']);
        $this->assertEqualsWithDelta(100.0, $result['resolved'], 0.5);
        $this->assertSame(80.0, $result['reported']);
    }

    /**
     * No capacity_ah: the gate falls back to a coarse fixed watt threshold.
     * 50W is above it, so current counts as flowing and the upward override is
     * blocked even without a C-rate to scale by. The estimator keeps working
     * on fewer inputs; it just loses the scaled threshold.
     */
    public function testFlowGateUsesFixedFallbackWhenCapacityUnknown(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, null, 50.0, 26.6, 50.0);

        $this->assertFalse($result['overridden']);
        $this->assertSame('raw-gated', $result['source']);
        $this->assertSame(50.0, $result['resolved']);
    }

    /**
     * Exactly at the 120W threshold is not "flowing" (the test is strictly
     * greater). The bank is at rest or trickling, so the upward override is
     * allowed. Boundary just at the threshold.
     */
    public function testUpwardOverrideAllowedAtFlowThreshold(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 50.0, 26.6, 120.0);

        $this->assertTrue($result['overridden']);
        $this->assertSame('estimate', $result['source']);
        $this->assertEqualsWithDelta(81.7, $result['resolved'], 1.0);
    }

    /**
     * A drifted-low monitor at rest: bp ~0, so the high voltage is genuine
     * OCV and the upward override correctly lifts the drifted reading. The
     * gate must not break the correction it is meant to refine.
     */
    public function testUpwardOverrideFiresAtRest(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 50.0, 26.6, 0.0);

        $this->assertTrue($result['overridden']);
        $this->assertSame('estimate', $result['source']);
        $this->assertEqualsWithDelta(81.7, $result['resolved'], 1.0);
    }

    /**
     * Alex's ruling: no current signal means we cannot tell rest from charge.
     * We accept the charge-inaccuracy and allow the upward override, because a
     * coarse correction beats an uncorrected drifted-low monitor. A site that
     * is actually charging almost always reports some current or charge
     * status, so no-signal-plus-actually-charging is the rare case.
     */
    public function testUpwardOverrideWithoutCurrentSignalIsAllowed(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 50.0, 26.6, null);

        $this->assertTrue($result['overridden']);
        $this->assertSame('estimate', $result['source']);
        $this->assertEqualsWithDelta(81.7, $result['resolved'], 1.0);
    }

    /**
     * The lie-catcher under load: raw 99.5% at 21.04V while the bank is
     * discharging hard. The downward override catches the false full, and the
     * flowing current (discharging) must NOT block it. Even if sag makes the
     * estimate read low, the resulting false empty is the safe error.
     */
    public function testDownwardOverrideFiresUnderLoad(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, 99.5, 21.04, -150.0);

        $this->assertTrue($result['overridden']);
        $this->assertSame('estimate', $result['source']);
        $this->assertSame(99.5, $result['reported']);
        $this->assertEqualsWithDelta(2.6, $result['resolved'], 1.0);
    }

    /**
     * No reported SOC and no current (at rest): the voltage is OCV, the
     * estimate is valid, publish it. This is the floor assertion, the coarse
     * number that stands in for a monitor that is not reporting.
     */
    public function testReportedNullAtRestPublishesEstimate(): void
    {
        $result = BatterySocEstimator::resolve('lifepo4', 24, 100.0, null, 26.6, 0.0);

        $this->assertSame('estimate', $result['source']);
        $this->assertNull($result['reported']);
        $this->assertEqualsWithDelta(81.7, $result['resolved'], 1.0);
    }

    // ------------------------------------------------------------------
    // Time-to-go recompute (needed because VRM's TTG is built on broken SOC)
    // ------------------------------------------------------------------

    /**
     * 2400Wh bank at 36% has 864Wh remaining; at 34W that is ~25.4 hours.
     */
    public function testTtgRecompute(): void
    {
        $ttg = BatterySocEstimator::recomputeTtgHours(36.0, 24, 100.0, 34.0);

        $this->assertNotNull($ttg);
        $this->assertEqualsWithDelta(25.4, $ttg, 0.5);
    }

    /**
     * Near-zero or unknown load makes time-to-go meaningless: null, which the
     * display layer renders as "---".
     */
    public function testNearZeroLoadTtgIsNull(): void
    {
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 24, 100.0, 0.0));
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 24, 100.0, null));
    }

    /**
     * NAN is a number as far as PHP is concerned (is_numeric(NAN) is true), so
     * the "---" display guard would let it through. Every non-finite input must
     * be rejected explicitly: a NAN load slips past the zero check, and a NAN
     * SOC would silently clamp to a full bank.
     */
    public function testTtgRejectsNonFiniteInputs(): void
    {
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(NAN, 24, 100.0, 34.0), 'NAN soc');
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 24, NAN, 34.0), 'NAN capacity');
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 24, 100.0, NAN), 'NAN load');
    }

    /**
     * Nonsensical capacity, nominal voltage, or a negative load make
     * time-to-go meaningless: null, not a fabricated runtime.
     */
    public function testTtgRejectsNonsensicalInputs(): void
    {
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 24, 0.0, 34.0), 'zero capacity');
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 24, -100.0, 34.0), 'negative capacity');
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 0, 100.0, 34.0), 'zero nominal');
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, -24, 100.0, 34.0), 'negative nominal');
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(36.0, 24, 100.0, -5.0), 'negative load');
    }

    /**
     * The recompute guards its inputs, but the product can still overflow. A
     * near-float-max capacity_ah sends remainingWh to INF, and a finite-but-huge
     * one can exceed PHP_INT_MAX where the display's (int) round() cast wraps to
     * a negative or zero. Both must land on null ("---"), never a confident
     * wrong number like "0 hrs" for a full bank.
     */
    public function testTtgRejectsOverflowedResult(): void
    {
        // 48 * 1e307 Ah overflows to INF even though every input is finite.
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(100.0, 48, 1.0e307, 100.0), 'INF overflow');
        // Finite but beyond PHP_INT_MAX: the (int) cast would wrap, not overflow.
        $this->assertNull(BatterySocEstimator::recomputeTtgHours(100.0, 48, 1.0e19, 1.0), 'PHP_INT_MAX wrap');
    }

    /**
     * The guard bound is strict. PHP_INT_MAX widens to 2^63 as a float, so a
     * result landing exactly on 2^63 passes a <= comparison and then wraps the
     * display (int) cast to a negative. This is the one double in the bad
     * range; everything above it is already null.
     */
    public function testTtgRejectsExactIntMaxBoundary(): void
    {
        // 12V * 2^60 Ah at 100%, drained at 1.5W: remainingWh / load lands
        // exactly on 2^63.
        $boundaryAh = (float) (2 ** 60);
        $this->assertNull(
            BatterySocEstimator::recomputeTtgHours(100.0, 12, $boundaryAh, 1.5),
            'exact 2^63 result must not reach the display cast'
        );
    }

    // ------------------------------------------------------------------
    // Public predicates: pipeline callers compose these to tell the
    // fail-closed case (usable config, unusable voltage) apart from the
    // other nothing-to-publish cases.
    // ------------------------------------------------------------------

    public function testHasUsableConfigCoversKnownChemistriesAndVoltages(): void
    {
        $this->assertTrue(BatterySocEstimator::hasUsableConfig('lifepo4', 24));
        $this->assertTrue(BatterySocEstimator::hasUsableConfig('lifepo4', 48));
        $this->assertTrue(BatterySocEstimator::hasUsableConfig('lead', 12));
        $this->assertTrue(BatterySocEstimator::hasUsableConfig('lead', 48));

        $this->assertFalse(BatterySocEstimator::hasUsableConfig(null, 24), 'no chemistry');
        $this->assertFalse(BatterySocEstimator::hasUsableConfig('lifepo4', null), 'no nominal voltage');
        $this->assertFalse(BatterySocEstimator::hasUsableConfig('ni mh', 24), 'unknown chemistry');
        $this->assertFalse(BatterySocEstimator::hasUsableConfig('lifepo4', 36), 'unmapped voltage');
        $this->assertFalse(BatterySocEstimator::hasUsableConfig(null, null));
    }

    public function testHasUsableVoltageRejectsMissingAndNonFinite(): void
    {
        $this->assertTrue(BatterySocEstimator::hasUsableVoltage(25.9));
        $this->assertTrue(BatterySocEstimator::hasUsableVoltage(0.1), 'a small but real reading is still a reading');

        $this->assertFalse(BatterySocEstimator::hasUsableVoltage(null), 'no voltage');
        $this->assertFalse(BatterySocEstimator::hasUsableVoltage(0.0), 'zero is no reading');
        $this->assertFalse(BatterySocEstimator::hasUsableVoltage(-25.9), 'negative is no reading');
        $this->assertFalse(BatterySocEstimator::hasUsableVoltage(NAN), 'NAN is no reading');
        $this->assertFalse(BatterySocEstimator::hasUsableVoltage(INF), 'INF is no reading');
    }

    // ------------------------------------------------------------------
    // Time-to-go plausibility gate: an hours figure physics cannot support
    // never reaches the cache. The ceiling is the same recompute at a full
    // bank (capacity_Wh / load); the load floor rejects readings below a
    // realistic minimum.
    // ------------------------------------------------------------------

    /**
     * 24V/100Ah at 30W is an 80h full-bank ceiling. A 40h time-to-go is
     * inside it and stands.
     */
    public function testTtgUnderCeilingIsPlausible(): void
    {
        $this->assertTrue(BatterySocEstimator::isTtgPlausible(40.0, 30.0, 24, 100.0));
    }

    /**
     * The 4d2 shape: VRM's raw 240h on a bank whose full charge only lasts
     * 80h at that load. Physics cannot support it.
     */
    public function testTtgAboveCeilingIsNotPlausible(): void
    {
        $this->assertFalse(BatterySocEstimator::isTtgPlausible(240.0, 30.0, 24, 100.0));
    }

    /**
     * The boundary: a time-to-go exactly at the full-bank ceiling is a full
     * bank at that load, which is real. Honest recomputes at SOC <= 100 can
     * reach it but never exceed it.
     */
    public function testTtgAtCeilingIsPlausible(): void
    {
        $this->assertTrue(BatterySocEstimator::isTtgPlausible(80.0, 30.0, 24, 100.0));
    }

    /**
     * The display rounds time-to-go to whole hours, so an honest high-SOC
     * recompute can land up to half an hour above the exact ceiling. 24V/100Ah
     * at 250W has a 9.6h ceiling; a near-full bank recomputes to ~9.5h and
     * displays "10". That rounding slack must not false-positive.
     */
    public function testTtgRoundingSlackAboveCeilingIsPlausible(): void
    {
        $this->assertTrue(BatterySocEstimator::isTtgPlausible(10.0, 250.0, 24, 100.0));
    }

    /**
     * The load floor: below about one camera (5W) the load reading is idle
     * draw or a broken sensor, not an operating load, so no time-to-go against
     * it is trustworthy even when the hours look modest.
     */
    public function testLoadBelowFloorIsNotPlausible(): void
    {
        $this->assertFalse(BatterySocEstimator::isTtgPlausible(10.0, 3.0, 24, 100.0));
    }

    /**
     * No usable load means nothing to sanity-check the time-to-go against, so
     * it fails closed. This is the 4d2 shape, where the cached load is null.
     */
    public function testNullLoadIsNotPlausible(): void
    {
        $this->assertFalse(BatterySocEstimator::isTtgPlausible(240.0, null, 24, 100.0));
    }

    /**
     * A site with no battery config has no capacity_Wh to build a ceiling
     * from, so the ceiling is skipped. The load floor still applies.
     */
    public function testMissingBatteryConfigSkipsCeilingButKeepsLoadFloor(): void
    {
        $this->assertTrue(
            BatterySocEstimator::isTtgPlausible(240.0, 30.0, null, null),
            'no config with a real load: ceiling skipped, TTG stands'
        );
        $this->assertFalse(
            BatterySocEstimator::isTtgPlausible(10.0, 3.0, null, null),
            'no config with a sub-floor load: load floor still rejects'
        );
    }

    /**
     * An absent, zero, negative, or non-finite time-to-go is not a reading.
     */
    public function testInvalidTtgIsNotPlausible(): void
    {
        $this->assertFalse(BatterySocEstimator::isTtgPlausible(null, 30.0, 24, 100.0), 'null TTG');
        $this->assertFalse(BatterySocEstimator::isTtgPlausible(0.0, 30.0, 24, 100.0), 'zero TTG');
        $this->assertFalse(BatterySocEstimator::isTtgPlausible(-5.0, 30.0, 24, 100.0), 'negative TTG');
        $this->assertFalse(BatterySocEstimator::isTtgPlausible(NAN, 30.0, 24, 100.0), 'NAN TTG');
    }
}