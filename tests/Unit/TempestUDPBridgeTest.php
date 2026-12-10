<?php
/**
 * Unit tests for the WeatherFlow Tempest UDP bridge cache adapter.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/bridge/weather-store.php';
require_once __DIR__ . '/../../lib/bridge/config.php';
require_once __DIR__ . '/../../lib/weather/adapter/tempest-udp-bridge.php';
require_once __DIR__ . '/../../lib/cache-paths.php';

class TempestUDPBridgeTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/aviationwx_tempest_udp_' . uniqid('', true);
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
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function storeRecord(string $airport, string $bridge, string $sourceId, array $record): void
    {
        $record['source_id'] = $sourceId;
        $this->assertTrue(
            bridgeStoreWeatherObservation($airport, $bridge, $record, time()),
            'store failed'
        );
    }

    /**
     * Wire item as the bridge POSTs it: provider, source, and the raw
     * datagram under provider_meta.raw.
     */
    private function tempestIngestItem(string $type, int $epoch, array $obsRows): array
    {
        $raw = ['type' => $type];
        if ($obsRows !== []) {
            $raw['obs'] = $obsRows;
        }
        return [
            'source_id' => 'station-tempest',
            'provider' => 'tempest_udp',
            'provider_meta' => [
                'api' => 'weatherflow_tempest_udp_v1',
                'raw' => $raw,
            ],
            'observed_at' => gmdate('c', $epoch),
        ];
    }

    /** A fresh full obs_st datagram (epoch at index 0, temp at 7, humidity at 8). */
    private function fullObsRows(int $epoch, float $temp, float $humidity): array
    {
        return [[$epoch, 1.0, 5.0, 9.0, 220, 6, 1017.57, $temp, $humidity, 250, 0.1, 7, 0.4, 0, 0, 0, 2.4, 1]];
    }

    public function testParse_ObsStConvertsUnits(): void
    {
        // WeatherFlow v171 fixture: obs_st with wind + temp + humidity + pressure.
        $raw = [
            'type' => 'obs_st',
            'obs' => [[1588948614, 0.18, 0.22, 0.27, 144, 6, 1017.57, 22.37, 50.26, 328, 0.03, 3, 0.0, 0, 0, 0, 2.410, 1]],
        ];
        $parsed = TempestUDPBridgeAdapter::parseRawData($raw, [], [], [
            'elevation_ft' => 100,
        ]);
        $this->assertNotNull($parsed);
        // 22.37 C stays C
        $this->assertEqualsWithDelta(22.37, $parsed['temperature'], 0.01);
        $this->assertEqualsWithDelta(50.26, $parsed['humidity'], 0.01);
        // 0.22 m/s -> kt (0.22 * 1.94384)
        $this->assertEqualsWithDelta(0.22 * 1.943844, $parsed['wind_speed'], 0.0001);
        $this->assertEqualsWithDelta(0.27 * 1.943844, $parsed['gust_speed'], 0.0001);
        $this->assertEqualsWithDelta(144.0, $parsed['wind_direction'], 0.001);
        // 1017.57 MB station pressure -> altimeter at 100 ft elevation
        $this->assertNotNull($parsed['pressure']);
        $this->assertGreaterThan(30.0, $parsed['pressure']);
        $this->assertLessThan(30.5, $parsed['pressure']);
        $this->assertSame(1588948614, $parsed['obs_time']);
    }

    // Partial sensor datagrams are not publishable observations: the store
    // keeps one latest record per source, so publishing one would drop
    // temperature, humidity, and pressure from the snapshot until the next
    // full report. The bridge does not forward them; this rejects the case
    // where one lands in the store anyway.
    public function testParse_PartialDatagramsRejected(): void
    {
        $partials = [
            'obs_air' => [
                'type' => 'obs_air',
                'obs' => [[1493164835, 835.0, 10.0, 45, 0, 0, 3.46, 1]],
            ],
            'obs_sky' => [
                'type' => 'obs_sky',
                'obs' => [[1493321340, 9000, 10, 0.0, 2.6, 4.6, 7.4, 187, 3.12, 1, 130, null, 0, 3]],
            ],
            'rapid_wind' => ['type' => 'rapid_wind', 'ob' => [1493322445, 2.3, 128]],
        ];
        foreach ($partials as $name => $raw) {
            $this->assertNull(TempestUDPBridgeAdapter::parseRawData($raw, [], [], []), $name);
        }
    }

    public function testParse_InvalidEpochRejected(): void
    {
        $raw = [
            'type' => 'obs_st',
            'obs' => [[0, 0.18, 0.22, 0.27, 144, 6, 1017.57, 22.37, 50.26]],
        ];
        $this->assertNull(TempestUDPBridgeAdapter::parseRawData($raw, [], [], []));
    }

    public function testParse_FutureEpochRejected(): void
    {
        $raw = [
            'type' => 'obs_st',
            'obs' => [[time() + 99999, 0.18, 0.22, 0.27, 144, 6, 1017.57, 22.37, 50.26]],
        ];
        $this->assertNull(TempestUDPBridgeAdapter::parseRawData($raw, [], [], []));
    }

    public function testParse_StatusDatagramRejected(): void
    {
        $raw = [
            'type' => 'device_status',
            'serial_number' => 'AR-00004049',
            'hub_sn' => 'HB-00000001',
            'timestamp' => 1510855923,
        ];
        $this->assertNull(TempestUDPBridgeAdapter::parseRawData($raw, [], [], []));
    }

    public function testParse_MissingPressureWhenNoElevation(): void
    {
        $raw = [
            'type' => 'obs_st',
            'obs' => [[1588948614, 0.18, 0.22, 0.27, 144, 6, 1017.57, 22.37, 50.26, 328, 0.03, 3, 0.0, 0, 0, 0, 2.410, 1]],
        ];
        $parsed = TempestUDPBridgeAdapter::parseRawData($raw, [], [], []);
        $this->assertNotNull($parsed);
        $this->assertNull($parsed['pressure']);
        $this->assertEqualsWithDelta(22.37, $parsed['temperature'], 0.01);
    }

    public function testParse_AbsurdWindRejected(): void
    {
        $raw = [
            'type' => 'obs_st',
            'obs' => [[1493322445, 0.18, 500.0, 0.27, 128, 6, 1017.57, 22.37, 50.26]],
        ];
        $parsed = TempestUDPBridgeAdapter::parseRawData($raw, [], [], []);
        $this->assertNotNull($parsed);
        $this->assertNull($parsed['wind_speed']);
    }

    public function testSnapshot_StoredPartialRecordNotPublished(): void
    {
        // The reviewer's shape: a wind-only datagram sits in latest.json
        // (older bridge, or a direct push). It must not publish a
        // wind-only snapshot; the site waits for the next full report.
        $now = time() - 30;
        $record = [
            'observed_at' => gmdate('c', $now),
            'observed_unix' => $now,
            'provider' => 'tempest_udp',
            'provider_meta' => [
                'api' => 'weatherflow_tempest_udp_v1',
                'raw' => ['type' => 'rapid_wind', 'ob' => [$now, 2.3, 128]],
            ],
        ];
        $this->storeRecord('kspb', 'bridge-spb', 'station-tempest', $record);

        $source = [
            'type' => 'tempest_udp',
            'bridge_id' => 'bridge-spb',
            'bridge_source_id' => 'station-tempest',
        ];
        $this->assertNull(tempestUDPResolveSnapshot('kspb', $source, [
            'bridges' => [],
            'elevation_ft' => 100,
            'weather_sources' => [$source],
        ]));
    }

    public function testIngest_PartialDatagramRejectedAtIngest(): void
    {
        // The bridge only forwards obs_st, so a partial on the wire means an
        // older bridge or a direct push. Ingest rejects it before anything
        // touches latest.json.
        $now = time() - 30;
        $partials = [
            'rapid_wind' => ['type' => 'rapid_wind', 'ob' => [$now, 2.3, 128]],
            'obs_air' => ['type' => 'obs_air', 'obs' => [[$now, 835.0, 10.0, 45, 0, 0, 3.46, 1]]],
            'obs_sky' => ['type' => 'obs_sky', 'obs' => [[$now, 9000, 10, 0.0, 2.6, 4.6, 7.4, 187, 3.12, 1, 130, null, 0, 3]]],
            'evt_hail' => ['type' => 'evt_hail', 'obs' => [[$now, 0.0, 1]]],
        ];
        foreach ($partials as $name => $raw) {
            $item = $this->tempestIngestItem('unused', $now, []);
            $item['provider_meta']['raw'] = $raw;
            $n = bridgeNormalizeWeatherItem($item);
            $this->assertFalse($n['ok'], $name);
            $this->assertSame('INVALID_REQUEST', $n['code'], $name);
            $this->assertStringContainsString('obs_st', $n['error'] ?? '', $name);
        }

        // A usable tempest_udp row with no datagram type at all is rejected too.
        $item = $this->tempestIngestItem('unused', $now, []);
        $item['provider_meta']['raw'] = ['serial' => 'ST-00000512'];
        $n = bridgeNormalizeWeatherItem($item);
        $this->assertFalse($n['ok']);
        $this->assertSame('INVALID_REQUEST', $n['code']);
        $this->assertStringContainsString('raw.type is required', $n['error'] ?? '');
    }

    public function testIngest_PartialCannotDisplaceFullLatest(): void
    {
        // F4 regression: a newer partial datagram must not displace the full
        // report in latest.json. The old path was whole-record replace keyed
        // only on observed_unix, so a newer rapid_wind dropped temperature,
        // humidity, and pressure from the snapshot until the next obs_st.
        $fullEpoch = time() - 60;
        $full = $this->tempestIngestItem('obs_st', $fullEpoch, $this->fullObsRows($fullEpoch, 18.5, 61.0));
        $nFull = bridgeNormalizeWeatherItem($full);
        $this->assertTrue($nFull['ok'], $nFull['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-spb', $nFull['record']));

        $partialEpoch = time() - 30; // newer than the full report
        $partial = $this->tempestIngestItem('unused', $partialEpoch, []);
        $partial['provider_meta']['raw'] = ['type' => 'rapid_wind', 'ob' => [$partialEpoch, 2.3, 128]];
        $nPartial = bridgeNormalizeWeatherItem($partial);
        $this->assertFalse($nPartial['ok']);
        $this->assertSame('INVALID_REQUEST', $nPartial['code']);

        // A real ingest request carrying the partial is rejected before any write.
        $prepared = bridgePrepareWeatherIngestBatch([$partial], 'bridge-spb', null);
        $this->assertFalse($prepared['ok']);
        $this->assertSame('INVALID_REQUEST', $prepared['code']);

        // latest.json still holds the full report, unchanged.
        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-spb', 'station-tempest');
        $this->assertNotNull($latest);
        $this->assertSame($fullEpoch, (int) $latest['observed_unix']);
        $this->assertSame('obs_st', $latest['provider_meta']['raw']['type']);
        $this->assertSame(18.5, (float) $latest['provider_meta']['raw']['obs'][0][7]);
        $this->assertSame(61.0, (float) $latest['provider_meta']['raw']['obs'][0][8]);

        // And the site still resolves a full snapshot from it.
        $source = [
            'type' => 'tempest_udp',
            'bridge_id' => 'bridge-spb',
            'bridge_source_id' => 'station-tempest',
        ];
        $snap = tempestUDPResolveSnapshot('kspb', $source, [
            'bridges' => [],
            'elevation_ft' => 100,
            'weather_sources' => [$source],
        ]);
        $this->assertNotNull($snap);
        $this->assertTrue($snap->isValid);
        $this->assertEqualsWithDelta(18.5, $snap->temperature->getValue(), 0.01);
        $this->assertEqualsWithDelta(61.0, $snap->humidity->getValue(), 0.01);
        $this->assertNotNull($snap->pressure);

        // A newer full report still wins, so the guard does not freeze the feed.
        $refreshEpoch = time() - 10;
        $refresh = $this->tempestIngestItem('obs_st', $refreshEpoch, $this->fullObsRows($refreshEpoch, 19.1, 58.0));
        $nRefresh = bridgeNormalizeWeatherItem($refresh);
        $this->assertTrue($nRefresh['ok'], $nRefresh['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-spb', $nRefresh['record']));
        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-spb', 'station-tempest');
        $this->assertSame($refreshEpoch, (int) $latest['observed_unix']);
        $this->assertSame(19.1, (float) $latest['provider_meta']['raw']['obs'][0][7]);
    }

    public function testIngest_DiagnosticTempestRowSkipsTypeGate(): void
    {
        // Diagnostic rows (provider_meta.error set) never touch latest.json,
        // so the obs_st-only gate does not apply to them. A decode_failed
        // partial still lands in the observation ring.
        $fullEpoch = time() - 60;
        $full = $this->tempestIngestItem('obs_st', $fullEpoch, $this->fullObsRows($fullEpoch, 18.5, 61.0));
        $nFull = bridgeNormalizeWeatherItem($full);
        $this->assertTrue($nFull['ok'], $nFull['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-spb', $nFull['record']));

        $partialEpoch = time() - 30;
        $diagnostic = $this->tempestIngestItem('unused', $partialEpoch, []);
        $diagnostic['provider_meta']['raw'] = ['type' => 'rapid_wind', 'ob' => [$partialEpoch, 2.3, 128]];
        $diagnostic['provider_meta']['error'] = 'decode_failed';
        $n = bridgeNormalizeWeatherItem($diagnostic);
        $this->assertTrue($n['ok'], $n['error'] ?? '');
        $this->assertTrue(bridgeStoreWeatherObservation('kspb', 'bridge-spb', $n['record']));

        $latest = bridgeLoadWeatherLatest('kspb', 'bridge-spb', 'station-tempest');
        $this->assertNotNull($latest);
        $this->assertSame($fullEpoch, (int) $latest['observed_unix']);
        $this->assertSame('obs_st', $latest['provider_meta']['raw']['type']);
        $this->assertArrayNotHasKey('error', $latest['provider_meta']);
    }

    public function testSnapshot_FromStoredRecord(): void
    {
        $now = time() - 30;
        $record = [
            'observed_at' => gmdate('c', $now),
            'observed_unix' => $now,
            'provider' => 'tempest_udp',
            'provider_meta' => [
                'api' => 'weatherflow_tempest_udp_v1',
                'raw' => [
                    'type' => 'obs_st',
                    'obs' => [[$now, 1.0, 5.0, 9.0, 220, 6, 1017.57, 18.5, 61.0, 250, 0.1, 7, 0.4, 0, 0, 0, 2.4, 1]],
                ],
            ],
        ];
        $this->storeRecord('kspb', 'bridge-spb', 'station-tempest', $record);

        $source = [
            'type' => 'tempest_udp',
            'bridge_id' => 'bridge-spb',
            'bridge_source_id' => 'station-tempest',
            'station_id' => 'wx-spb-tempest',
        ];
        $snap = tempestUDPResolveSnapshot('kspb', $source, [
            'bridges' => [],
            'elevation_ft' => 100,
            'weather_sources' => [$source],
        ]);
        $this->assertNotNull($snap);
        $this->assertTrue($snap->isValid);
        $this->assertEqualsWithDelta(18.5, $snap->temperature->getValue(), 0.01);
        $this->assertEqualsWithDelta(61.0, $snap->humidity->getValue(), 0.01);
        $this->assertNotNull($snap->pressure);
        $this->assertNotNull($snap->wind->speed->getValue());
        $this->assertSame('wx-spb-tempest', $snap->getStationIdForAttribution());
    }

    public function testSnapshot_RejectsWrongProvider(): void
    {
        $record = [
            'observed_at' => '2020-05-08T13:36:54Z',
            'provider' => 'some_other_provider',
            'provider_meta' => [
                'raw' => ['type' => 'obs_st', 'obs' => [[1588948614, 1.0, 5.0, 9.0, 220, 6, 1017.57, 18.5, 61.0, 0, 0, 0, 0, 0, 0, 0, 2.4, 1]]],
            ],
        ];
        $this->assertNull(
            TempestUDPBridgeAdapter::snapshotFromLatestRecord($record, [], [])
        );
    }

    public function testSnapshot_NoUsableFieldsRejected(): void
    {
        $record = [
            'observed_at' => '2020-05-08T13:36:54Z',
            'provider' => 'tempest_udp',
            'provider_meta' => [
                'raw' => ['type' => 'device_status', 'serial_number' => 'ST-00000512'],
            ],
        ];
        $this->assertNull(
            TempestUDPBridgeAdapter::snapshotFromLatestRecord($record, [], [])
        );
    }

    public function testSnapshot_RejectsStaleDeviceClock(): void
    {
        $now = time() - 30 * 60; // 30 minutes stale
        $record = [
            'observed_at' => gmdate('c', $now),
            'observed_unix' => $now,
            'provider' => 'tempest_udp',
            'provider_meta' => [
                'api' => 'weatherflow_tempest_udp_v1',
                'raw' => [
                    'type' => 'obs_st',
                    'obs' => [[$now, 1.0, 5.0, 9.0, 220, 6, 1017.57, 18.5, 61.0, 250, 0.1, 7, 0.4, 0, 0, 0, 2.4, 1]],
                ],
            ],
        ];
        $this->storeRecord('kspb', 'bridge-spb', 'station-tempest', $record);

        $source = [
            'type' => 'tempest_udp',
            'bridge_id' => 'bridge-spb',
            'bridge_source_id' => 'station-tempest',
        ];
        $this->assertNull(tempestUDPResolveSnapshot('kspb', $source, [
            'bridges' => [],
            'elevation_ft' => 100,
            'weather_sources' => [$source],
        ]));
    }
}
