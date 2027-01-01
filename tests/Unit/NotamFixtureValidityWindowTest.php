<?php

declare(strict_types=1);

/**
 * Invariants for the clock-independent NOTAM fixture helpers: the active-now
 * time generator and the AIXM validity-window rebase that keep fixture-backed
 * map-layer tests from expiring on the calendar.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Helpers/TestHelper.php';

final class NotamFixtureValidityWindowTest extends TestCase
{
    public function testNotamTestTimesActiveNowUtc_AnyRunTime_StraddlesCurrentTime(): void
    {
        $tz = new DateTimeZone('UTC');
        $nowBefore = new DateTimeImmutable('now', $tz);
        $t = notamTestTimesActiveNowUtc();
        $nowAfter = new DateTimeImmutable('now', $tz);

        $start = new DateTimeImmutable($t['start_time_utc'], $tz);
        $end = new DateTimeImmutable($t['end_time_utc'], $tz);

        $this->assertTrue(
            $start->getTimestamp() < $end->getTimestamp(),
            'start must be before end'
        );
        $this->assertTrue(
            $start->getTimestamp() <= $nowAfter->getTimestamp(),
            'window must already be open (start at or before now)'
        );
        $this->assertTrue(
            $end->getTimestamp() >= $nowBefore->getTimestamp(),
            'window must not be closed (end at or after now)'
        );
    }

    public function testNotamAixmFixtureWithActiveValidityWindow_RawXml_RebasesGmlWindow(): void
    {
        $xml = '<AIXMBasicMessage>'
            . '<gml:validTime><gml:TimePeriod>'
            . '<gml:beginPosition>2020-01-01T00:00:00.000Z</gml:beginPosition>'
            . '<gml:endPosition>2020-01-02T00:00:00.000Z</gml:endPosition>'
            . '</gml:TimePeriod></gml:validTime>'
            . '</AIXMBasicMessage>';

        $out = notamAixmFixtureWithActiveValidityWindow($xml);

        $this->assertStringNotContainsString('2020-01-01', $out, 'stale start must be replaced');
        $this->assertStringNotContainsString('2020-01-02', $out, 'stale end must be replaced');

        $this->assertSame(
            1,
            preg_match('/<gml:beginPosition>([^<]*)<\/gml:beginPosition>/', $out, $b),
            'begin tag must survive the rebase'
        );
        $this->assertSame(
            1,
            preg_match('/<gml:endPosition>([^<]*)<\/gml:endPosition>/', $out, $e),
            'end tag must survive the rebase'
        );

        $this->assertActiveNowWindow($b[1], $e[1]);
    }

    public function testNotamAixmFixtureWithActiveValidityWindow_JsonEnvelope_RebasesAndStaysValidJson(): void
    {
        $xml = '<AIXMBasicMessage>'
            . '<gml:validTime><gml:TimePeriod>'
            . '<gml:beginPosition>2020-01-01T00:00:00.000Z</gml:beginPosition>'
            . '<gml:endPosition>2020-01-02T00:00:00.000Z</gml:endPosition>'
            . '</gml:TimePeriod></gml:validTime>'
            . '</AIXMBasicMessage>';
        $json = json_encode(['status' => 'Success', 'data' => ['aixm' => [$xml]]], JSON_THROW_ON_ERROR);

        $out = notamAixmFixtureWithActiveValidityWindow($json);
        $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('Success', $decoded['status'], 'JSON envelope must stay valid');
        $aixm = $decoded['data']['aixm'][0];
        $this->assertStringNotContainsString('2020-01-01', $aixm, 'stale start must be replaced');

        preg_match('/<gml:beginPosition>([^<]*)<\/gml:beginPosition>/', $aixm, $b);
        preg_match('/<gml:endPosition>([^<]*)<\/gml:endPosition>/', $aixm, $e);
        $this->assertActiveNowWindow($b[1], $e[1]);
    }

    private function assertActiveNowWindow(string $startUtc, string $endUtc): void
    {
        $tz = new DateTimeZone('UTC');
        $start = new DateTimeImmutable($startUtc, $tz);
        $end = new DateTimeImmutable($endUtc, $tz);
        $now = new DateTimeImmutable('now', $tz);

        $this->assertTrue(
            $start->getTimestamp() <= $now->getTimestamp(),
            'rebased window must already be open'
        );
        $this->assertTrue(
            $end->getTimestamp() >= $now->getTimestamp(),
            'rebased window must not be closed'
        );
    }
}