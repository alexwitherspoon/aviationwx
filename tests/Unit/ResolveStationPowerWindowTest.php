<?php
/**
 * Tests for resolveStationPowerWindow(): default window, bucket-grid
 * alignment, one-sided bounds, and input validation.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/public-api/station-power-format.php';

final class ResolveStationPowerWindowTest extends TestCase
{
    /** Grid-aligned reference timestamp (900 * 111). */
    private const ALIGNED = 99900;

    /** Now inside the bucket that starts at ALIGNED. */
    private const NOW = 100400;

    public function testResolveStationPowerWindow_DefaultsUseRetentionAndBucketGrid(): void
    {
        $result = resolveStationPowerWindow(null, null, 24, self::NOW);

        $this->assertTrue($result['ok']);
        // Default end is the current bucket start: floor(now, 900).
        $this->assertSame(self::ALIGNED, $result['end']);
        // Default start is one retention period back.
        $this->assertSame(self::ALIGNED - (24 * 3600), $result['start']);
    }

    public function testResolveStationPowerWindow_DefaultStartTracksTheRetentionKnob(): void
    {
        $result = resolveStationPowerWindow(null, null, 6, self::NOW);

        $this->assertTrue($result['ok']);
        $this->assertSame(self::ALIGNED - (6 * 3600), $result['start']);
        $this->assertSame(self::ALIGNED, $result['end']);
    }

    public function testResolveStationPowerWindow_EmptyStringsTakeDefaults(): void
    {
        $result = resolveStationPowerWindow('', '', 24, self::NOW);

        $this->assertTrue($result['ok']);
        $this->assertSame(self::ALIGNED - (24 * 3600), $result['start']);
        $this->assertSame(self::ALIGNED, $result['end']);
    }

    public function testResolveStationPowerWindow_AlignedNowIsItsOwnDefaultEnd(): void
    {
        // When now lands exactly on the grid, the default end is now.
        $result = resolveStationPowerWindow(null, null, 24, self::ALIGNED);

        $this->assertTrue($result['ok']);
        $this->assertSame(self::ALIGNED, $result['end']);
    }

    public function testResolveStationPowerWindow_ExplicitStartIsFlooredAndEndIsCeiled(): void
    {
        // start 99950 sits inside the ALIGNED bucket: floors to ALIGNED.
        // end 100000 sits past it: ceils to the next grid line, 100800.
        $result = resolveStationPowerWindow('99950', '100000', 24, self::NOW);

        $this->assertTrue($result['ok']);
        $this->assertSame(self::ALIGNED, $result['start']);
        $this->assertSame(100800, $result['end']);
    }

    public function testResolveStationPowerWindow_AlignedInputsPassThroughUnchanged(): void
    {
        $result = resolveStationPowerWindow('99900', '100800', 24, self::NOW);

        $this->assertTrue($result['ok']);
        $this->assertSame(99900, $result['start']);
        $this->assertSame(100800, $result['end']);
    }

    public function testResolveStationPowerWindow_IntegerInputsAreAccepted(): void
    {
        $result = resolveStationPowerWindow(99900, 100800, 24, self::NOW);

        $this->assertTrue($result['ok']);
        $this->assertSame(99900, $result['start']);
        $this->assertSame(100800, $result['end']);
    }

    public function testResolveStationPowerWindow_EndNotAfterStartIsRejected(): void
    {
        $result = resolveStationPowerWindow('100800', '99900', 24, self::NOW);
        $this->assertFalse($result['ok']);
        $this->assertSame('end must be after start', $result['error']);

        // Equal bounds are rejected too, raw, before alignment.
        $equal = resolveStationPowerWindow('99900', '99900', 24, self::NOW);
        $this->assertFalse($equal['ok']);
        $this->assertSame('end must be after start', $equal['error']);
    }

    public function testResolveStationPowerWindow_EndOnlyWindowDerivesStartFromRetention(): void
    {
        // Regression guard: a one-sided window must compare against the
        // derived bound, not against a null the other side.
        $result = resolveStationPowerWindow(null, '100800', 24, self::NOW);

        $this->assertTrue($result['ok']);
        $this->assertSame(100800 - (24 * 3600), $result['start']);
        $this->assertSame(100800, $result['end']);
    }

    public function testResolveStationPowerWindow_StartOnlyWindowUsesDefaultEnd(): void
    {
        $result = resolveStationPowerWindow('99000', null, 24, self::NOW);

        $this->assertTrue($result['ok']);
        // 99000 floors to 99000 (900 * 110); default end is floor(now, 900).
        $this->assertSame(99000, $result['start']);
        $this->assertSame(self::ALIGNED, $result['end']);
    }

    public function testResolveStationPowerWindow_StartAtCurrentBucketWithDefaultEndIsRejected(): void
    {
        // Start at the current bucket with the default end: raw end equals
        // raw start, so the window is empty and rejected.
        $result = resolveStationPowerWindow((string) self::ALIGNED, null, 24, self::NOW);
        $this->assertFalse($result['ok']);
        $this->assertSame('end must be after start', $result['error']);
    }

    public function testResolveStationPowerWindow_NonIntegerInputsAreRejected(): void
    {
        $bad = ['abc', '12.5', '1e3', '-5', '+5', ' 5', '5 ', '0', [], 1.5, true, false, INF];

        foreach ($bad as $value) {
            $start = resolveStationPowerWindow($value, null, 24, self::NOW);
            $this->assertFalse($start['ok'], var_export($value, true));
            $this->assertSame('start must be a positive integer timestamp', $start['error']);

            $end = resolveStationPowerWindow(null, $value, 24, self::NOW);
            $this->assertFalse($end['ok'], var_export($value, true));
            $this->assertSame('end must be a positive integer timestamp', $end['error']);
        }
    }

    public function testResolveStationPowerWindow_NoRangeCap(): void
    {
        // Retention bounds the data, the request does not: a window years
        // wide is accepted (the ring simply has nothing that far back).
        $far = self::ALIGNED + (365 * 24 * 3600 * 10);
        $result = resolveStationPowerWindow('900', (string) $far, 24, self::NOW);

        $this->assertTrue($result['ok']);
        $this->assertSame(900, $result['start']);
        $this->assertSame((int) ceil($far / 900) * 900, $result['end']);
    }
}
