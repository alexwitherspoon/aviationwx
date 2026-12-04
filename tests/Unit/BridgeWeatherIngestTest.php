<?php
/**
 * Unit tests for bridge weather ingest (raw-only wire) and enable gate.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/bridge/weather-store.php';
require_once __DIR__ . '/../../lib/bridge/config.php';
require_once __DIR__ . '/../../lib/weather/adapter/davis-weatherlink-live-bridge.php';
require_once __DIR__ . '/../../lib/cache-paths.php';

class BridgeWeatherIngestTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/aviationwx_bridge_wx_' . uniqid('', true);
        mkdir($this->tmpRoot, 0755, true);
        $GLOBALS['bridgeTestCacheRoot'] = $this->tmpRoot;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['bridgeTestCacheRoot']);
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Minimal Davis-shaped observation matching the bridge wire contract.
     *
     * @return array<string, mixed>
     */
    private function rawObservation(
        string $sourceId = 'station-scappoose-davis',
        int $ts = 1531754005
    ): array {
        return [
            'observed_at' => gmdate('c', $ts),
            'source_id' => $sourceId,
            'provider' => 'davis_weatherlink_live',
            'provider_meta' => [
                'api' => 'weatherlink_live_local_v1',
                'path' => '/v1/current_conditions',
                'txid' => 1,
                'did' => '001D0A700002',
                'raw' => [
                    'did' => '001D0A700002',
                    'ts' => $ts,
                    'conditions' => [
                        [
                            'lsid' => 318687,
                            'data_structure_type' => 1,
                            'txid' => 1,
                            'temp' => 64.9,
                            'hum' => 48.8,
                            'wind_speed_last' => 5.0,
                            'wind_dir_last' => 270,
                        ],
                        [
                            'lsid' => 318686,
                            'data_structure_type' => 3,
                            'bar_sea_level' => 30.082,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Tempest UDP wire item: a full obs_st datagram whose device epoch
     * (obs[0][0]) may differ from observed_at. The bridge stamps observed_at
     * from that epoch, so a mismatch means a direct push or an old bridge.
     *
     * @return array<string, mixed>
     */
    private function tempestItem(int $epoch, int $observedTs, float $temp = 18.5, float $humidity = 61.0): array
    {
        return [
            'source_id' => 'station-tempest',
            'provider' => 'tempest_udp',
            'provider_meta' => [
                'api' => 'weatherflow_tempest_udp_v1',
                'raw' => [
                    'type' => 'obs_st',
                    'obs' => [[$epoch, 1.0, 5.0, 9.0, 220, 6, 1017.57, $temp, $humidity, 250, 0.1, 7, 0.4, 0, 0, 0, 2.4, 1]],
                ],
            ],
            'observed_at' => gmdate('c', $observedTs),
        ];
    }

    /**
     * Minimal Davis WeatherLinkIP-shaped observation matching the bridge wire contract.
     *
     * observed_at is the console clock from GETTIME: a naive wall clock with no
     * timezone, labeled UTC on the wire. East of UTC it reads ahead of true
     * UTC. Ingest frames the naive value in the site timezone before the
     * future gate, rewrites observed_at to the normalized UTC instant, and
     * stamps the record clock_normalized so the read path checks age instead
     * of re-framing. Unmarked legacy records still frame at read time. raw
     * carries the LOOP1 packet; there is no ts, so the raw.ts gate does not
     * apply.
     *
     * @return array<string, mixed>
     */
    private function weatherLinkIPObservation(
        string $sourceId = 'station-weatherlinkip-1',
        int $ts = 1753800000
    ): array {
        return [
            'observed_at' => gmdate('c', $ts),
            'source_id' => $sourceId,
            'provider' => 'davis_weatherlink_ip',
            'provider_meta' => [
                'api' => 'vantage_serial_v1',
                'port' => 22222,
                'raw' => [
                    'loop_base64' => base64_encode(str_repeat("\x00", 99)),
                    'loop_hex' => str_repeat('00', 99),
                ],
            ],
        ];
    }

    /**
     * Minimal mqtt-shaped observation matching the bridge wire contract.
     *
     * observed_at is the bridge's message arrival time (the MQTT push
     * exception). raw is the operator's publish payload, forwarded verbatim;
     * any ts in it is operator-supplied and ignored by the adapter, which
     * reads observed_at.
     *
     * @return array<string, mixed>
     */
    private function mqttObservation(
        string $sourceId = 'station-mqtt-1',
        int $ts = 1753800000
    ): array {
        return [
            'observed_at' => gmdate('c', $ts),
            'source_id' => $sourceId,
            'provider' => 'mqtt',
            'provider_meta' => [
                'api' => 'mqtt_v1',
                'topic' => 'weather/station/mqtt',
                'raw' => [
                    'temperature_c' => 21.5,
                    'humidity' => 55,
                    'pressure_inhg' => 30.01,
                    'wind_kt' => 12,
                    'gust_kt' => 18,
                    'wind_dir_deg' => 270,
                    'precip_in' => 0.03,
                ],
            ],
        ];
    }


    /**
     * @return list<array<string, mixed>>
     */
    private function sampleRing(string $airportId, string $bridgeId, string $sourceId): array
    {
        $path = getBridgeWeatherSamplesCachePath($airportId, $bridgeId, $sourceId);
        $this->assertNotSame('', $path);
        $this->assertFileExists($path);
        $raw = file_get_contents($path);
        $this->assertNotFalse($raw);
        $lines = array_values(array_filter(explode("\n", trim($raw))));
        $decoded = [];
        foreach ($lines as $line) {
            $row = json_decode($line, true);
            $this->assertIsArray($row);
            $decoded[] = $row;
        }
        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDiagnosticFixture(): array
    {
        $path = __DIR__ . '/../Fixtures/bridge/weather_post_davis_wll_missing_station_time.example.json';
        $this->assertFileExists($path);
        $json = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($json);
        return $json;
    }

    public function testNormalize_RequiresProviderMetaRaw(): void
    {
        $ok = bridgeNormalizeWeatherItem($this->rawObservation());
        $this->assertTrue($ok['ok']);
        $this->assertSame('davis_weatherlink_live', $ok['record']['provider']);
        $this->assertArrayHasKey('raw', $ok['record']['provider_meta']);
        $this->assertArrayNotHasKey('sample', $ok['record']);
        $this->assertSame(64.9, $ok['record']['provider_meta']['raw']['conditions'][0]['temp']);
    }

    public function testNormalize_RejectsMissingRaw(): void
    {
        $item = $this->rawObservation();
        unset($item['provider_meta']['raw']);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('provider_meta.raw', $n['error']);
    }

    public function testNormalize_RejectsEmptyRaw(): void
    {
        $item = $this->rawObservation();
        $item['provider_meta']['raw'] = [];
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
    }

    public function testNormalize_RejectsMissingProvider(): void
    {
        $item = $this->rawObservation();
        unset($item['provider']);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('provider', $n['error']);
    }

    public function testNormalize_IgnoresLegacySampleKey(): void
    {
        $item = $this->rawObservation();
        $item['sample'] = ['temp_c' => 18.3];
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok']);
        $this->assertArrayNotHasKey('sample', $n['record']);
    }

    public function testNormalize_RejectsFarFutureObservedAt(): void
    {
        $ts = time() + 120;
        $item = $this->rawObservation('station-a', $ts);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('future', $n['error']);
    }

    public function testNormalize_AcceptsObservedAtWithinSixtySecondSkew(): void
    {
        $ts = time() + 30;
        $item = $this->rawObservation('station-a', $ts);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
    }

    public function testNormalize_RejectsRawTsFarInFuture(): void
    {
        $item = $this->rawObservation('station-a', time());
        $item['provider_meta']['raw']['ts'] = time() + 120;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('raw.ts', $n['error'] ?? '');
    }

    public function testNormalize_RejectsObservedAtRawTsSkew(): void
    {
        $item = $this->rawObservation('station-a', time());
        $item['provider_meta']['raw']['ts'] = time() - 120;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('disagree', $n['error'] ?? '');
    }

    public function testNormalize_TempestAcceptsDeviceEpochMatchingObservedAt(): void
    {
        // The bridge stamps observed_at from obs[0][0], so an agreeing epoch is
        // the normal wire shape and must pass.
        $ts = time() - 30;
        $n = bridgeNormalizeWeatherItem($this->tempestItem($ts, $ts));
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertSame($ts, (int) $n['record']['observed_unix']);
    }

    public function testNormalize_TempestRejectsMissingDeviceEpoch(): void
    {
        $ts = time() - 30;
        $item = $this->tempestItem(0, $ts);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertSame('INVALID_REQUEST', $n['code']);
        $this->assertStringContainsString('obs[0][0]', $n['error'] ?? '');
    }

    public function testNormalize_TempestRejectsNonNumericDeviceEpoch(): void
    {
        $ts = time() - 30;
        $item = $this->tempestItem(0, $ts);
        $item['provider_meta']['raw']['obs'][0][0] = null;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertSame('INVALID_REQUEST', $n['code']);
        $this->assertStringContainsString('obs[0][0]', $n['error'] ?? '');
    }

    public function testNormalize_TempestRejectsFutureDeviceEpoch(): void
    {
        $item = $this->tempestItem(time() + 3600, time());
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertSame('INVALID_REQUEST', $n['code']);
        $this->assertStringContainsString('future', $n['error'] ?? '');
    }

    public function testNormalize_TempestRejectsObservedAtEpochSkew(): void
    {
        // observed_at is fresh but the device epoch is an hour behind: a bad
        // console clock or a replayed datagram.
        $item = $this->tempestItem(time() - 3600, time());
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertSame('INVALID_REQUEST', $n['code']);
        $this->assertStringContainsString('disagree', $n['error'] ?? '');
    }

    public function testStore_TempestBadEpochCannotDisplaceValidLatest(): void
    {
        // The store ranks latest.json on observed_unix alone, so a record with
        // a fresh observed_at but a stale device epoch would replace latest and
        // leave the adapter a row it rejects at read time, darkening the site
        // until the next valid report. The epoch check must reject it before
        // any cache write.
        $validEpoch = time() - 60;
        $valid = $this->tempestItem($validEpoch, $validEpoch, 18.5, 61.0);
        $nValid = bridgeNormalizeWeatherItem($valid);
        $this->assertTrue($nValid['ok'], $nValid['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-spb', $nValid['record']));

        // Stale device epoch, fresh observed_at: newer by the store's ranking.
        $bad = $this->tempestItem(time() - 3600, time(), 19.0, 55.0);
        $nBad = bridgeNormalizeWeatherItem($bad);
        $this->assertFalse($nBad['ok']);
        $this->assertSame('INVALID_REQUEST', $nBad['code']);

        // A real ingest request carrying it is rejected before any write.
        $prepared = bridgePrepareWeatherIngestBatch([$bad], 'bridge-spb', null);
        $this->assertFalse($prepared['ok']);
        $this->assertSame('INVALID_REQUEST', $prepared['code']);

        // Future device epoch, fresh observed_at: same displacement threat.
        $future = $this->tempestItem(time() + 3600, time(), 19.0, 55.0);
        $nFuture = bridgeNormalizeWeatherItem($future);
        $this->assertFalse($nFuture['ok']);

        // latest.json still holds the valid report, unchanged.
        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-spb', 'station-tempest');
        $this->assertNotNull($latest);
        $this->assertSame($validEpoch, (int) $latest['observed_unix']);
        $this->assertSame(18.5, (float) $latest['provider_meta']['raw']['obs'][0][7]);
        $this->assertSame(61.0, (float) $latest['provider_meta']['raw']['obs'][0][8]);

        // And a newer valid report still wins, so the guard does not freeze the feed.
        $refreshEpoch = time() - 10;
        $refresh = $this->tempestItem($refreshEpoch, $refreshEpoch, 19.1, 58.0);
        $nRefresh = bridgeNormalizeWeatherItem($refresh);
        $this->assertTrue($nRefresh['ok'], $nRefresh['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-spb', $nRefresh['record']));
        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-spb', 'station-tempest');
        $this->assertSame($refreshEpoch, (int) $latest['observed_unix']);
    }

    public function testNormalize_WeatherLinkIPEastOfUtcConsoleClockAccepted(): void
    {
        // A console east of UTC (say Kolkata, +5:30) reports its local wall
        // clock through GETTIME. Labeled UTC on the wire, that is ~5.5 hours
        // ahead of true UTC and the observed_at future gate would 400 every
        // post. Ingest frames the naive clock in the site timezone before the
        // gate and stores the corrected UTC instant, marked clock_normalized
        // so the read path checks age instead of re-framing.
        $naive = time() + 5 * 3600 + 1800;
        $item = $this->weatherLinkIPObservation('station-weatherlinkip-1', $naive);
        $n = bridgeNormalizeWeatherItem($item, 'Asia/Kolkata');
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertSame('davis_weatherlink_ip', $n['record']['provider']);
        $this->assertSame($naive - 19800, (int) $n['record']['observed_unix']);
        $this->assertTrue((bool) ($n['record']['clock_normalized'] ?? false));
        // The raw console clock is preserved separately so the correction
        // is auditable: observed_unix is UTC, console_time is what the
        // console reported.
        $this->assertSame($naive, (int) $n['record']['console_time']);
    }

    public function testNormalize_WeatherLinkIPFarFutureRejectedAtIngest(): void
    {
        // A genuinely broken console clock (+12 hours) matches neither the UTC
        // frame nor any site-local frame, so ingest fails closed instead of
        // letting an inflated observed_unix pin latest for a day.
        $item = $this->weatherLinkIPObservation('station-weatherlinkip-1', time() + 12 * 3600);
        $n = bridgeNormalizeWeatherItem($item, 'Asia/Kolkata');
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('observed_at clock matches no site frame', $n['error'] ?? '');
    }

    public function testNormalize_WeatherLinkIPStillRequiresRaw(): void
    {
        // raw is still required on usable rows. A fresh clock frames cleanly,
        // so the rejection comes from the raw check, not the clock.
        $item = $this->weatherLinkIPObservation('station-weatherlinkip-1', time() - 60);
        unset($item['provider_meta']['raw']);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('provider_meta.raw', $n['error'] ?? '');
    }

    public function testStore_WeatherLinkIPIngestRoundTrip(): void
    {
        // Full ingest path for an east-of-UTC console: prepare-batch (the API
        // entry point) then store, with observed_at ahead of UTC by the site
        // offset. Ingest frames the naive clock in the site timezone, so the
        // stored observed_unix is the corrected UTC instant and the record is
        // marked clock_normalized for the read path.
        $airport = [
            'weather_sources' => [
                [
                    'type' => 'davis_weatherlink_ip',
                    'bridge_id' => 'bridge-1',
                    'bridge_source_id' => 'station-weatherlinkip-1',
                    'station_id' => 'wx-spb-bridge-weatherlinkip',
                    'txid' => 1,
                ],
            ],
            'timezone' => 'Asia/Kolkata',
        ];
        $observedTs = time() + 5 * 3600 + 1800; // Kolkata console wall clock
        $item = $this->weatherLinkIPObservation('station-weatherlinkip-1', $observedTs);
        $prepared = bridgePrepareWeatherIngestBatch([$item], 'bridge-1', $airport);
        $this->assertTrue($prepared['ok'], $prepared['error'] ?? '');
        $this->assertCount(1, $prepared['pending']);
        $this->assertTrue($prepared['pending'][0]['enabled']);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $prepared['pending'][0]['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-weatherlinkip-1');
        $this->assertNotNull($latest);
        $this->assertSame('davis_weatherlink_ip', $latest['provider']);
        $this->assertSame($observedTs - 19800, (int) $latest['observed_unix']);
        $this->assertTrue((bool) ($latest['clock_normalized'] ?? false));
        $this->assertSame($observedTs, (int) $latest['console_time']);
        $this->assertSame('vantage_serial_v1', $latest['provider_meta']['api']);
        $this->assertArrayHasKey('loop_base64', $latest['provider_meta']['raw']);
    }

    public function testNormalize_MqttExemptFromRawTsGate_MillisecondEpoch(): void
    {
        // Operator publishes a 13-digit ms epoch. As a seconds epoch it is
        // absurdly future and disagrees with observed_at by ~1000x, so the
        // raw.ts gate would 400 it. The adapter never reads raw.ts for mqtt,
        // so it must be accepted.
        $observedTs = time();
        $item = $this->mqttObservation('station-mqtt-1', $observedTs);
        $item['provider_meta']['raw']['ts'] = $observedTs * 1000;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertSame('mqtt', $n['record']['provider']);
    }

    public function testNormalize_MqttExemptFromRawTsGate_LaggingTs(): void
    {
        // Station ts lags bridge arrival by 5 minutes (slow publish). The raw.ts
        // skew check would reject it; mqtt ignores raw.ts, so accept.
        $observedTs = time();
        $item = $this->mqttObservation('station-mqtt-1', $observedTs);
        $item['provider_meta']['raw']['ts'] = $observedTs - 300;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
    }

    public function testNormalize_MqttStillValidatesFutureObservedAt(): void
    {
        // The observed_at future gate applies to every provider, including mqtt.
        $item = $this->mqttObservation('station-mqtt-1', time() + 120);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('future', $n['error'] ?? '');
    }

    public function testNormalize_MqttStillRequiresRaw(): void
    {
        // raw is still required on usable mqtt rows; only the ts gate is exempt.
        $item = $this->mqttObservation('station-mqtt-1', time());
        unset($item['provider_meta']['raw']);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('provider_meta.raw', $n['error'] ?? '');
    }

    public function testStore_MqttIngestRoundTrip(): void
    {
        // Full ingest path for an mqtt post: prepare-batch (the API entry point)
        // then store. MqttBridgeTest seeds the cache directly, bypassing
        // normalize, so this is the ingest fixture for the mqtt provider.
        $airport = [
            'weather_sources' => [
                [
                    'type' => 'mqtt',
                    'bridge_id' => 'bridge-1',
                    'bridge_source_id' => 'station-mqtt-1',
                    'station_id' => 'wx-spb-bridge-mqtt',
                    'txid' => 1,
                ],
            ],
        ];
        $observedTs = time() - 10;
        $item = $this->mqttObservation('station-mqtt-1', $observedTs);
        $item['provider_meta']['raw']['ts'] = $observedTs - 300; // lagging, ignored
        $prepared = bridgePrepareWeatherIngestBatch([$item], 'bridge-1', $airport);
        $this->assertTrue($prepared['ok'], $prepared['error'] ?? '');
        $this->assertCount(1, $prepared['pending']);
        $this->assertTrue($prepared['pending'][0]['enabled']);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $prepared['pending'][0]['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-mqtt-1');
        $this->assertNotNull($latest);
        $this->assertSame('mqtt', $latest['provider']);
        $this->assertSame($observedTs, (int) $latest['observed_unix']);
        $this->assertSame(21.5, (float) $latest['provider_meta']['raw']['temperature_c']);
        $this->assertSame('mqtt_v1', $latest['provider_meta']['api']);
    }


    public function testStore_KeepsNewerLatestOnOutOfOrderPost(): void
    {
        $newer = $this->rawObservation('station-a', strtotime('2026-07-29T23:01:00Z'));
        $nNew = bridgeNormalizeWeatherItem($newer);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $nNew['record']));

        $older = $this->rawObservation('station-a', strtotime('2026-07-29T23:00:00Z'));
        $nOld = bridgeNormalizeWeatherItem($older);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $nOld['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($latest);
        $this->assertSame(strtotime('2026-07-29T23:01:00Z'), (int) $latest['observed_unix']);
    }

    public function testStore_KeepsFirstAtEqualObservedUnix(): void
    {
        $ts = strtotime('2026-07-29T23:00:00Z');
        $first = $this->rawObservation('station-a', $ts);
        $first['provider_meta']['raw']['conditions'][0]['temp'] = 60.0;
        $n1 = bridgeNormalizeWeatherItem($first);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n1['record']));

        $second = $this->rawObservation('station-a', $ts);
        $second['provider_meta']['raw']['conditions'][0]['temp'] = 99.0;
        $n2 = bridgeNormalizeWeatherItem($second);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n2['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($latest);
        $this->assertSame(60.0, (float) $latest['provider_meta']['raw']['conditions'][0]['temp']);
    }

    public function testStore_PersistsRawAndCountBuckets(): void
    {
        $n1 = bridgeNormalizeWeatherItem($this->rawObservation('station-a', strtotime('2026-07-29T23:00:15Z')));
        $this->assertTrue($n1['ok']);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n1['record']));

        $item2 = $this->rawObservation('station-a', strtotime('2026-07-29T23:00:45Z'));
        $n2 = bridgeNormalizeWeatherItem($item2);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n2['record']));

        $item3 = $this->rawObservation('station-a', strtotime('2026-07-29T23:01:10Z'));
        $n3 = bridgeNormalizeWeatherItem($item3);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n3['record']));

        $buckets = bridgeLoadWeatherBuckets('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($buckets);
        $this->assertCount(2, $buckets['buckets']);

        $firstKey = (string) bridgeWeatherBucketStartUnix(strtotime('2026-07-29T23:00:15Z'));
        $this->assertArrayHasKey($firstKey, $buckets['buckets']);
        $this->assertSame(2, $buckets['buckets'][$firstKey]['count']);
        $this->assertSame('davis_weatherlink_live', $buckets['buckets'][$firstKey]['last_provider']);
        $this->assertArrayNotHasKey('temp_c', $buckets['buckets'][$firstKey]);

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($latest);
        $this->assertSame('davis_weatherlink_live', $latest['provider']);
        $this->assertArrayHasKey('conditions', $latest['provider_meta']['raw']);
        $this->assertArrayNotHasKey('sample', $latest);
    }

    public function testEnableGate_ResolveNullWhenNotInWeatherSources(): void
    {
        $n = bridgeNormalizeWeatherItem($this->rawObservation());
        bridgeStoreWeatherObservation('kspb', 'bridge-spb-1', $n['record']);

        $airport = [
            'weather_sources' => [
                ['type' => 'tempest', 'station_id' => '1', 'api_key' => 'x'],
            ],
        ];
        $snap = davisWeatherlinkLiveResolveSnapshot('kspb', [
            'type' => 'davis_weatherlink_live',
            'bridge_id' => 'bridge-spb-1',
            'bridge_source_id' => 'station-scappoose-davis',
        ], $airport);
        $this->assertNull($snap);
    }

    public function testEnableGate_DavisResolveWhenEnabled(): void
    {
        $n = bridgeNormalizeWeatherItem($this->rawObservation('station-scappoose-davis', time() - 30));
        bridgeStoreWeatherObservation('kspb', 'bridge-spb-1', $n['record']);

        $source = [
            'type' => 'davis_weatherlink_live',
            'bridge_id' => 'bridge-spb-1',
            'bridge_source_id' => 'station-scappoose-davis',
            'station_id' => 'wx-spb-bridge-davis',
            'txid' => 1,
        ];
        $airport = ['weather_sources' => [$source]];
        $this->assertTrue(isBridgeWeatherSourceEnabled($airport, 'bridge-spb-1', 'station-scappoose-davis'));
        $snap = davisWeatherlinkLiveResolveSnapshot('kspb', $source, $airport);
        $this->assertNotNull($snap);
        $this->assertTrue($snap->isValid);
        $this->assertSame('davis_weatherlink_live', $snap->source);
    }

    public function testBatchExtract(): void
    {
        $body = [
            'bridge_id' => 'bridge-1',
            'source_id' => 'station-a',
            'provider' => 'davis_weatherlink_live',
            'samples' => [
                [
                    'observed_at' => '2026-07-29T23:00:00Z',
                    'provider_meta' => ['raw' => ['ts' => strtotime('2026-07-29T23:00:00Z'), 'conditions' => []]],
                ],
                [
                    'observed_at' => '2026-07-29T23:00:01Z',
                    'provider_meta' => ['raw' => ['ts' => strtotime('2026-07-29T23:00:01Z'), 'conditions' => []]],
                ],
            ],
        ];
        $extracted = bridgeExtractWeatherItems($body);
        $this->assertTrue($extracted['ok']);
        $this->assertCount(2, $extracted['items']);
        $this->assertSame('station-a', $extracted['items'][0]['source_id']);
        $this->assertSame('davis_weatherlink_live', $extracted['items'][0]['provider']);

        $n = bridgeNormalizeWeatherItem($extracted['items'][0]);
        // Empty conditions array is fine; raw itself is non-empty
        $this->assertTrue($n['ok'], $n['error'] ?? '');
    }

    public function testEnabledType_ReturnsNullWhenNotEnabled(): void
    {
        $airport = [
            'weather_sources' => [
                ['type' => 'tempest', 'station_id' => '1'],
            ],
        ];
        $this->assertNull(getBridgeEnabledWeatherSourceType($airport, 'bridge-1', 'station-a'));
        $this->assertFalse(isBridgeWeatherSourceEnabled($airport, 'bridge-1', 'station-a'));
    }

    public function testEnabledType_ReturnsDavisWhenEnabled(): void
    {
        $airport = [
            'weather_sources' => [
                [
                    'type' => 'davis_weatherlink_live',
                    'bridge_id' => 'bridge-1',
                    'bridge_source_id' => 'station-a',
                ],
            ],
        ];
        $this->assertSame(
            'davis_weatherlink_live',
            getBridgeEnabledWeatherSourceType($airport, 'bridge-1', 'station-a')
        );
    }

    public function testProviderMismatch_EnabledSourceTypeDiffersFromPost(): void
    {
        $airport = [
            'weather_sources' => [
                [
                    'type' => 'davis_weatherlink_live',
                    'bridge_id' => 'bridge-1',
                    'bridge_source_id' => 'station-a',
                ],
            ],
        ];
        $enabled = getBridgeEnabledWeatherSourceType($airport, 'bridge-1', 'station-a');
        $this->assertTrue(bridgeWeatherProviderMatchesEnable($enabled, 'davis_weatherlink_live'));
        $this->assertFalse(bridgeWeatherProviderMatchesEnable($enabled, 'other_provider'));
        $this->assertTrue(bridgeWeatherProviderMatchesEnable(null, 'other_provider'));
    }

    public function testPrepareBatch_ProviderMismatchOnEnabledFixtureSource(): void
    {
        $airport = [
            'weather_sources' => [
                [
                    'type' => 'davis_weatherlink_live',
                    'bridge_id' => 'bridge-spb-test-1',
                    'bridge_source_id' => 'station-davis-wll',
                    'station_id' => 'wx-spb-bridge-davis',
                    'txid' => 1,
                ],
            ],
        ];
        $item = $this->rawObservation('station-davis-wll', time() - 10);
        $item['provider'] = 'other_provider';
        $prepared = bridgePrepareWeatherIngestBatch([$item], 'bridge-spb-test-1', $airport);
        $this->assertFalse($prepared['ok']);
        $this->assertSame('PROVIDER_MISMATCH', $prepared['code'] ?? null);
        $this->assertStringContainsString('station-davis-wll', $prepared['error'] ?? '');
    }

    public function testPrepareBatch_AcceptsMatchingEnabledDavisProvider(): void
    {
        $airport = [
            'weather_sources' => [
                [
                    'type' => 'davis_weatherlink_live',
                    'bridge_id' => 'bridge-spb-test-1',
                    'bridge_source_id' => 'station-davis-wll',
                    'station_id' => 'wx-spb-bridge-davis',
                    'txid' => 1,
                ],
            ],
        ];
        $item = $this->rawObservation('station-davis-wll', time() - 10);
        $prepared = bridgePrepareWeatherIngestBatch([$item], 'bridge-spb-test-1', $airport);
        $this->assertTrue($prepared['ok'], $prepared['error'] ?? '');
        $this->assertCount(1, $prepared['pending']);
        $this->assertTrue($prepared['pending'][0]['enabled']);
        $this->assertSame('davis_weatherlink_live', $prepared['pending'][0]['record']['provider']);
    }

    public function testPrepareBatch_AllowsUnenabledMismatchedProvider(): void
    {
        $airport = [
            'weather_sources' => [
                [
                    'type' => 'tempest',
                    'station_id' => '1',
                ],
            ],
        ];
        $item = $this->rawObservation('station-unenabled', time() - 10);
        $item['provider'] = 'other_provider';
        $prepared = bridgePrepareWeatherIngestBatch([$item], 'bridge-spb-test-1', $airport);
        $this->assertTrue($prepared['ok'], $prepared['error'] ?? '');
        $this->assertFalse($prepared['pending'][0]['enabled']);
    }

    public function testStore_AppendsSamplesJsonl(): void
    {
        $n1 = bridgeNormalizeWeatherItem($this->rawObservation('station-a', strtotime('2026-07-29T23:00:00Z')));
        $n2 = bridgeNormalizeWeatherItem($this->rawObservation('station-a', strtotime('2026-07-29T23:00:01Z')));
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n1['record']));
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n2['record']));

        $path = getBridgeWeatherSamplesCachePath('kspb', 'bridge-1', 'station-a');
        $this->assertNotSame('', $path);
        $raw = file_get_contents($path);
        $this->assertNotFalse($raw);
        $lines = array_values(array_filter(explode("\n", trim($raw))));
        $this->assertCount(2, $lines);
    }

    public function testNormalize_RejectsUsableRowRawTsZero(): void
    {
        $item = $this->rawObservation('station-a', time() - 10);
        $item['provider_meta']['raw']['ts'] = 0;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertSame('INVALID_REQUEST', $n['code'] ?? null);
        $this->assertStringContainsString('raw.ts', $n['error'] ?? '');
    }

    public function testNormalize_RejectsUsableRowRawTsNegative(): void
    {
        $item = $this->rawObservation('station-a', time() - 10);
        $item['provider_meta']['raw']['ts'] = -1;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('raw.ts', $n['error'] ?? '');
    }

    public function testStore_DiagnosticMissingStationTimeTsZero_RingOnlyLatestUnchanged(): void
    {
        $usableTs = time() - 20;
        $usable = $this->rawObservation('station-a', $usableTs);
        $nUsable = bridgeNormalizeWeatherItem($usable);
        $this->assertTrue($nUsable['ok'], $nUsable['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $nUsable['record']));

        $item = $this->loadDiagnosticFixture();
        $item['source_id'] = 'station-a';
        $item['observed_at'] = gmdate('c');
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertSame(0, (int) $n['record']['provider_meta']['raw']['ts']);
        $this->assertSame('missing_station_time', $n['record']['provider_meta']['error']);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($latest);
        $this->assertSame($usableTs, (int) $latest['observed_unix']);
        $this->assertArrayNotHasKey('error', $latest['provider_meta']);
        $this->assertSame(64.9, (float) $latest['provider_meta']['raw']['conditions'][0]['temp']);

        $ring = $this->sampleRing('kspb', 'bridge-1', 'station-a');
        $this->assertCount(2, $ring);
        $this->assertSame('missing_station_time', $ring[1]['provider_meta']['error'] ?? null);
        $this->assertSame(0, (int) $ring[1]['provider_meta']['raw']['ts']);

        $buckets = bridgeLoadWeatherBuckets('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($buckets);
        $usableKey = (string) bridgeWeatherBucketStartUnix($usableTs);
        $this->assertSame(1, $buckets['buckets'][$usableKey]['count'] ?? null);
        $bucketCount = 0;
        foreach ($buckets['buckets'] as $bucket) {
            $bucketCount += (int) ($bucket['count'] ?? 0);
        }
        $this->assertSame(1, $bucketCount);

        $source = [
            'type' => 'davis_weatherlink_live',
            'bridge_id' => 'bridge-1',
            'bridge_source_id' => 'station-a',
            'txid' => 1,
        ];
        $airport = ['weather_sources' => [$source]];
        $snap = davisWeatherlinkLiveResolveSnapshot('kspb', $source, $airport);
        $this->assertNotNull($snap);
        $this->assertNull(DavisWeatherlinkLiveBridgeAdapter::snapshotFromLatestRecord($n['record'], ['txid' => 1]));
    }

    public function testStore_InterceptorMissingStationTime_AcceptedNoSnapshot(): void
    {
        $item = [
            'observed_at' => gmdate('c'),
            'source_id' => 'station-interceptor',
            'provider' => 'http_interceptor',
            'provider_meta' => [
                'api' => 'http_interceptor_wunderground_v1',
                'path' => '/weatherstation/updateweatherstation.php',
                'dialect' => 'wunderground',
                'error' => 'missing_station_time',
                'raw' => [
                    'dateutc' => 'now',
                    'tempf' => '62.7',
                    'humidity' => '55',
                    'windspeedmph' => '10',
                ],
            ],
        ];
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n['record']));

        $this->assertNull(bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-interceptor'));
        $ring = $this->sampleRing('kspb', 'bridge-1', 'station-interceptor');
        $this->assertCount(1, $ring);
        $this->assertSame('now', $ring[0]['provider_meta']['raw']['dateutc'] ?? null);
        $this->assertTrue(bridgeWeatherRecordIsDiagnostic($n['record']));
        $this->assertNull(bridgeLoadWeatherBuckets('kspb', 'bridge-1', 'station-interceptor'));
    }

    public function testStore_IdentityUnmatchedFullRaw_AcceptedNoSnapshot(): void
    {
        $usableTs = time() - 15;
        $usable = $this->rawObservation('station-a', $usableTs);
        $nUsable = bridgeNormalizeWeatherItem($usable);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $nUsable['record']));

        $item = $this->rawObservation('station-a', $usableTs);
        $item['observed_at'] = gmdate('c');
        $item['provider_meta']['raw']['ts'] = 1531754005;
        $item['provider_meta']['error'] = 'identity_unmatched';
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertSame('identity_unmatched', $n['record']['provider_meta']['error']);
        $this->assertSame(1531754005, (int) $n['record']['provider_meta']['raw']['ts']);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($latest);
        $this->assertArrayNotHasKey('error', $latest['provider_meta']);
        $this->assertNull(DavisWeatherlinkLiveBridgeAdapter::snapshotFromLatestRecord($n['record'], ['txid' => 1]));
    }

    public function testStore_UsableRowReplacesDiagnosticLatest(): void
    {
        $diagTs = time();
        $diag = $this->rawObservation('station-a', $diagTs);
        $diag['provider_meta']['error'] = 'missing_station_time';
        $diag['provider_meta']['raw']['ts'] = 0;
        $nDiag = bridgeNormalizeWeatherItem($diag);
        $this->assertTrue($nDiag['ok'], $nDiag['error'] ?? '');

        $path = getBridgeWeatherLatestCachePath('kspb', 'bridge-1', 'station-a');
        $this->assertNotSame('', $path);
        $planted = $nDiag['record'];
        $planted['observed_unix'] = $diagTs;
        $this->assertTrue(bridgeWriteJsonFile($path, $planted));

        $usableTs = $diagTs - 30;
        $usable = $this->rawObservation('station-a', $usableTs);
        $nUsable = bridgeNormalizeWeatherItem($usable);
        $this->assertTrue($nUsable['ok'], $nUsable['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $nUsable['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a');
        $this->assertNotNull($latest);
        $this->assertArrayNotHasKey('error', $latest['provider_meta']);
        $this->assertSame($usableTs, (int) $latest['observed_unix']);
    }

    public function testNormalize_RejectsFutureObservedAtOnDiagnosticRow(): void
    {
        $item = $this->loadDiagnosticFixture();
        $item['observed_at'] = gmdate('c', time() + 120);
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('future', $n['error'] ?? '');
    }

    public function testNormalize_DiagnosticDecodeFailedMayOmitRaw(): void
    {
        $item = [
            'observed_at' => gmdate('c'),
            'source_id' => 'station-a',
            'provider' => 'davis_weatherlink_live',
            'provider_meta' => [
                'api' => 'weatherlink_live_local_v1',
                'error' => 'decode_failed',
            ],
        ];
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertSame('decode_failed', $n['record']['provider_meta']['error']);
        $this->assertArrayNotHasKey('raw', $n['record']['provider_meta']);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n['record']));
        $this->assertNull(bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a'));
        $this->assertNull(DavisWeatherlinkLiveBridgeAdapter::snapshotFromLatestRecord($n['record'], ['txid' => 1]));
    }

    public function testNormalize_DiagnosticMissingStationTime_RejectsEmptyRaw(): void
    {
        $item = $this->loadDiagnosticFixture();
        $item['observed_at'] = gmdate('c');
        $item['provider_meta']['raw'] = [];
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertStringContainsString('provider_meta.raw', $n['error'] ?? '');
    }

    public function testNormalize_UnknownErrorString_TreatedAsDiagnostic(): void
    {
        $item = $this->rawObservation('station-a', time() - 10);
        $item['observed_at'] = gmdate('c');
        $item['provider_meta']['error'] = 'firmware_skew_example';
        $item['provider_meta']['raw']['ts'] = 0;
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertSame('firmware_skew_example', $n['record']['provider_meta']['error']);
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-1', $n['record']));
        $this->assertNull(bridgeLoadWeatherLatest('kspb', 'bridge-1', 'station-a'));
        $this->assertNull(DavisWeatherlinkLiveBridgeAdapter::snapshotFromLatestRecord($n['record'], ['txid' => 1]));
    }
}
