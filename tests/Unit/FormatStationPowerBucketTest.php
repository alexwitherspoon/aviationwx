<?php
/**
 * Tests for the public API station-power formatting helpers: ring stat
 * blocks to API observations, vendor overflow, window filtering, and the
 * units contract.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/public-api/station-power-format.php';
require_once __DIR__ . '/../../lib/public-api/response.php';

final class FormatStationPowerBucketTest extends TestCase
{
    /**
     * A full ring stat block, the shape the VRM provider writes.
     */
    private function statBlock(?float $avg, ?float $min, ?float $max): array
    {
        return ['avg' => $avg, 'min' => $min, 'max' => $max];
    }

    /**
     * A ring bucket record in provider-written shape: field keys at the top
     * level, each field null or an {avg, min, max} block.
     */
    private function ringBucket(int $ts, array $overrides = []): array
    {
        return array_merge([
            'ts' => $ts,
            'bv' => $this->statBlock(25.5, 24.0, 26.0),
            'bs' => $this->statBlock(80.0, 70.0, 90.0),
            'bp' => $this->statBlock(-120.0, -300.0, -10.0),
            'pvp' => null,
            'pc' => null,
            'pb' => null,
            'consumption' => $this->statBlock(120.0, 100.0, 150.0),
            'solar_yield' => null,
            'relay' => null,
        ], $overrides);
    }

    public function testFormatStationPowerStatForApi_EmitsAvgMinMaxOnlyAndNeverCount(): void
    {
        $formatted = formatStationPowerStatForApi([
            'avg' => 1.5,
            'min' => 0.0,
            'max' => 3.0,
            'count' => 7,
        ]);

        $this->assertSame(['avg', 'min', 'max'], array_keys($formatted));
        $this->assertSame(1.5, $formatted['avg']);
        $this->assertSame(0.0, $formatted['min']);
        $this->assertSame(3.0, $formatted['max']);
        $this->assertStringNotContainsString('count', (string) json_encode($formatted));
    }

    public function testFormatStationPowerStatForApi_MissingOrNullBlockYieldsAllNulls(): void
    {
        foreach ([null, 'not-an-array', 5, [], ['avg' => null, 'min' => null, 'max' => null]] as $input) {
            $formatted = formatStationPowerStatForApi($input);
            $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $formatted);
        }
    }

    public function testFormatStationPowerStatForApi_NonFiniteValuesBecomeNull(): void
    {
        $formatted = formatStationPowerStatForApi([
            'avg' => INF,
            'min' => -INF,
            'max' => NAN,
        ]);
        $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $formatted);

        // Numeric strings that overflow to INF are non-finite too.
        $formatted = formatStationPowerStatForApi([
            'avg' => '1e400',
            'min' => 'NAN',
            'max' => 'INF',
        ]);
        $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $formatted);
    }

    public function testFormatStationPowerStatForApi_PreservesNumericTypes(): void
    {
        $formatted = formatStationPowerStatForApi([
            'avg' => 5,
            'min' => 5.5,
            'max' => '7',
        ]);

        $this->assertSame(5, $formatted['avg']);
        $this->assertSame(5.5, $formatted['min']);
        $this->assertSame(7, $formatted['max']);
        $this->assertIsInt($formatted['avg']);
        $this->assertIsFloat($formatted['min']);
    }

    public function testFormatStationPowerBucketForApi_MapsRingKeysToStandardFieldNames(): void
    {
        $bucket = $this->ringBucket(99900);
        $formatted = formatStationPowerBucketForApi($bucket, 'vrm');

        $this->assertSame(99900, $formatted['ts']);
        $this->assertSame(['avg' => 25.5, 'min' => 24.0, 'max' => 26.0], $formatted['voltage']);
        $this->assertSame(['avg' => 80.0, 'min' => 70.0, 'max' => 90.0], $formatted['state_of_charge']);
        $this->assertSame(['avg' => -120.0, 'min' => -300.0, 'max' => -10.0], $formatted['battery_power']);
        $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $formatted['solar_power']);
        $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $formatted['solar_generation']);
        $this->assertSame(['avg' => 120.0, 'min' => 100.0, 'max' => 150.0], $formatted['load_power']);
    }

    /**
     * A configured ring bucket carries a resolved soc block; state_of_charge
     * publishes it and ignores the raw bs series. The internal soc_source
     * decision stays inside the ring and never crosses the boundary.
     */
    public function testFormatStationPowerBucketForApi_PublishesResolvedSocOverRawBs(): void
    {
        $bucket = $this->ringBucket(99900, [
            'soc' => $this->statBlock(35.8, 19.4, 61.7),
            'soc_source' => 'estimate',
        ]);

        $formatted = formatStationPowerBucketForApi($bucket, 'vrm');
        $json = (string) json_encode($formatted);

        $this->assertSame(['avg' => 35.8, 'min' => 19.4, 'max' => 61.7], $formatted['state_of_charge']);
        $this->assertStringNotContainsString('soc_source', $json);
        $this->assertStringNotContainsString('estimate', $json);
    }

    /**
     * A configured bucket whose soc failed closed (soc null) publishes nulls,
     * not the raw bs series. The key's presence marks it resolved; array_key_exists
     * (not isset) is what keeps a null soc from falling back to raw bs.
     */
    public function testFormatStationPowerBucketForApi_FailClosedSocPublishesNullsNotRawBs(): void
    {
        $bucket = $this->ringBucket(99900, [
            'soc' => null,
            'soc_source' => 'none',
        ]);

        $formatted = formatStationPowerBucketForApi($bucket, 'vrm');

        $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $formatted['state_of_charge']);
    }

    /**
     * An unconfigured bucket has no soc key at all, so state_of_charge keeps
     * the pre-resolution behavior and publishes the raw bs series.
     */
    public function testFormatStationPowerBucketForApi_FallsBackToRawBsWhenNoSocKey(): void
    {
        $bucket = $this->ringBucket(99900);

        $formatted = formatStationPowerBucketForApi($bucket, 'vrm');

        $this->assertSame(['avg' => 80.0, 'min' => 70.0, 'max' => 90.0], $formatted['state_of_charge']);
    }

    public function testFormatStationPowerBucketForApi_StandardFieldsAlwaysPresentEvenForEmptyBucket(): void
    {
        $formatted = formatStationPowerBucketForApi(['ts' => 99900], 'vrm');

        foreach (['voltage', 'state_of_charge', 'battery_power', 'solar_power', 'solar_generation', 'load_power'] as $field) {
            $this->assertArrayHasKey($field, $formatted);
            $this->assertSame(['avg' => null, 'min' => null, 'max' => null], $formatted[$field]);
        }
        $this->assertArrayNotHasKey('vendor', $formatted);
    }

    public function testFormatStationPowerBucketForApi_VendorBlockAppearsOnlyWhenAVendorFieldHasStats(): void
    {
        // No vendor field carries a stat block: no vendor key at all.
        $plain = formatStationPowerBucketForApi($this->ringBucket(99900), 'vrm');
        $this->assertArrayNotHasKey('vendor', $plain);

        // One vendor field with stats: the block appears and carries all
        // three vendor fields, null where the ring had nothing.
        $withPc = formatStationPowerBucketForApi(
            $this->ringBucket(99900, ['pc' => $this->statBlock(300.0, 200.0, 400.0)]),
            'vrm'
        );
        $this->assertArrayHasKey('vendor', $withPc);
        $this->assertSame(['pc' => ['avg' => 300.0, 'min' => 200.0, 'max' => 400.0], 'pb' => ['avg' => null, 'min' => null, 'max' => null], 'relay' => ['avg' => null, 'min' => null, 'max' => null]], $withPc['vendor']['vrm']);

        // Relay-only bucket still carries the full vendor block.
        $withRelay = formatStationPowerBucketForApi(
            $this->ringBucket(99900, ['relay' => $this->statBlock(1.0, 0.0, 1.0)]),
            'vrm'
        );
        $this->assertSame(['pc' => ['avg' => null, 'min' => null, 'max' => null], 'pb' => ['avg' => null, 'min' => null, 'max' => null], 'relay' => ['avg' => 1.0, 'min' => 0.0, 'max' => 1.0]], $withRelay['vendor']['vrm']);
    }

    public function testFormatStationPowerBucketForApi_VendorBlockKeyedByRingProvider(): void
    {
        $bucket = $this->ringBucket(99900, ['pc' => $this->statBlock(300.0, 200.0, 400.0)]);

        // Unknown provider: vendor ring keys are not vendor extras for it.
        $unknown = formatStationPowerBucketForApi($bucket, 'sunlove');
        $this->assertArrayNotHasKey('vendor', $unknown);

        // Null provider: standard fields only.
        $nullProvider = formatStationPowerBucketForApi($bucket, null);
        $this->assertArrayNotHasKey('vendor', $nullProvider);
    }

    public function testFormatStationPowerBucketForApi_NeverLeaksUnknownRingKeys(): void
    {
        // Simulate a ring carrying sensitive or unknown keys next to the
        // standard fields; none of them may reach the public output.
        $bucket = $this->ringBucket(99900, [
            'installation_id' => 99901,
            'token' => 'fake-token-never-emit',
        ]);
        $formatted = formatStationPowerBucketForApi($bucket, 'vrm');
        $json = (string) json_encode($formatted);

        $this->assertStringNotContainsString('99901', $json);
        $this->assertStringNotContainsString('installation_id', $json);
        $this->assertStringNotContainsString('fake-token-never-emit', $json);
        $this->assertStringNotContainsString('token', $json);
    }

    public function testFormatStationPowerObservationsForApi_FiltersWindowInclusivelyAndSortsAscending(): void
    {
        $ring = [
            'provider' => 'vrm',
            'buckets' => [
                // Deliberately unordered: the formatter must sort, not trust
                // the map order.
                '100800' => $this->ringBucket(100800),
                '99900' => $this->ringBucket(99900),
                '101700' => $this->ringBucket(101700),
            ],
        ];

        $observations = formatStationPowerObservationsForApi($ring, 99900, 100800);
        $this->assertSame([99900, 100800], array_column($observations, 'ts'));

        // Both ends inclusive: a bucket exactly on a bound survives.
        $startOnly = formatStationPowerObservationsForApi($ring, 100800, 100800);
        $this->assertSame([100800], array_column($startOnly, 'ts'));

        // A gap in the ring stays a gap: no zero-fill between bounds.
        $gapped = formatStationPowerObservationsForApi($ring, 99900, 101700);
        $this->assertSame([99900, 100800, 101700], array_column($gapped, 'ts'));
        $this->assertCount(3, $gapped);
    }

    public function testFormatStationPowerObservationsForApi_SkipsMalformedBucketsAndFallsBackToMapKey(): void
    {
        $ring = [
            'provider' => null,
            'buckets' => [
                '99900' => 'not-an-array',
                '100800' => ['bv' => $this->statBlock(25.0, 25.0, 25.0)], // no ts: use map key
            ],
        ];

        $observations = formatStationPowerObservationsForApi($ring, 99900, 100800);
        $this->assertCount(1, $observations);
        $this->assertSame(100800, $observations[0]['ts']);
    }

    public function testFormatStationPowerObservationsForApi_TakesProviderFromTheRing(): void
    {
        $bucket = $this->ringBucket(99900, ['pc' => $this->statBlock(300.0, 200.0, 400.0)]);

        $withProvider = formatStationPowerObservationsForApi(
            ['provider' => 'vrm', 'buckets' => ['99900' => $bucket]],
            99900,
            99900
        );
        $this->assertArrayHasKey('vendor', $withProvider[0]);
        $this->assertArrayHasKey('vrm', $withProvider[0]['vendor']);

        $withoutProvider = formatStationPowerObservationsForApi(
            ['buckets' => ['99900' => $bucket]],
            99900,
            99900
        );
        $this->assertArrayNotHasKey('vendor', $withoutProvider[0]);
    }

    public function testGetPublicApiStationPowerUnits_CoversEveryStandardField(): void
    {
        $units = getPublicApiStationPowerUnits();
        $formatted = formatStationPowerBucketForApi($this->ringBucket(99900), 'vrm');

        $standardFields = ['voltage', 'state_of_charge', 'battery_power', 'solar_power', 'solar_generation', 'load_power'];
        $this->assertSame($standardFields, array_keys($units));

        foreach ($standardFields as $field) {
            $this->assertArrayHasKey($field, $formatted);
        }

        $this->assertSame('volts', $units['voltage']);
        $this->assertSame('percent', $units['state_of_charge']);
        foreach (['battery_power', 'solar_power', 'solar_generation', 'load_power'] as $field) {
            $this->assertSame('watts', $units[$field]);
        }
    }
}
