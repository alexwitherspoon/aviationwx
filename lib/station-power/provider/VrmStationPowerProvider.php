<?php
/**
 * VRM API provider: fetches stats and BatterySummary, returns canonical station-power field arrays
 * plus rolling ring history buckets.
 *
 * Canonical energy fields are watt-hours. VRM /overallstats mixes Wh (solar_yield, consumption) with
 * kWh (Pc, Pb), so this provider normalizes everything to Wh on ingest.
 *
 * Airport page copy lives outside this module. Hour-based time-to-go strings parse to a whole-hour integer
 * string when the text includes an hours unit.
 *
 * Resilience: one VRM access_token is shared by every site on the account, so outbound calls
 * coordinate through a shared token bucket keyed on the token fingerprint and one credential
 * breaker (global_station_power_vrm_*). 429 responses get a single budget-aware in-flight
 * retry; the raw token never appears in logs, breaker keys, or bucket paths.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../constants.php';
require_once __DIR__ . '/../../logger.php';
require_once __DIR__ . '/../../cache-paths.php';
require_once __DIR__ . '/../../weather-backoff-headers.php';
require_once __DIR__ . '/../../circuit-breaker.php';
require_once __DIR__ . '/../../upstream-rate-limit.php';
require_once __DIR__ . '/../../worker-timeout.php';
require_once __DIR__ . '/../../curl-exec.php';
require_once __DIR__ . '/../battery-soc.php';

/**
 * Thrown when a local skip decision stops the stats fetch before any request
 * goes out: the shared VRM bucket stays empty within budget, or the credential
 * breaker is open at the provider's entry check.
 *
 * These are skip decisions, not upstream failures: no request went out and no
 * breaker failure is recorded. The worker catches this and exits 2 (skip)
 * instead of counting the fetch as failed.
 */
class StationPowerVrmThrottledException extends \RuntimeException
{
}

/**
 * VRM REST API (v2) integration for station power metrics.
 */
final class VrmStationPowerProvider
{
    /** @see https://vrmapi.victronenergy.com/v2 */
    private const API_BASE = 'https://vrmapi.victronenergy.com/v2';

    /** Instantaneous / recent averages (same wire format as Node-RED flows). */
    private const STATS_INTERVAL_15MIN = '15mins';

    /**
     * Hourly buckets for local-calendar-day energy integration (avg power x 1 h).
     * VRM accepts the same `interval` query style as 15-minute stats.
     */
    private const STATS_INTERVAL_HOURLY = 'hours';

    /**
     * Shared-bucket and breaker keys. One VRM access_token serves every site on
     * the account, so all coordination keys on the token fingerprint, never the
     * installation id. The scope prefix keeps bucket paths clear of weather
     * credential buckets. Raw token never appears in logs or file names.
     */
    private const RATE_LIMIT_FINGERPRINT_PROVIDER = 'station_power';
    private const RATE_LIMIT_FINGERPRINT_SCOPE = 'vrm_access_token';
    private const BREAKER_KEY_PREFIX = 'global_station_power_vrm_';

    /** Poll gap when waiting on an empty shared bucket (30 RPM refills 0.5/s). */
    private const SHARED_TOKEN_POLL_SECONDS = 2.0;

    /** Seconds held back from the worker deadline so SIGALRM cannot fire mid-wait. */
    private const SHARED_TOKEN_WAIT_RESERVE_SECONDS = 5;

    /** Stats query window must stay within API max for 15mins interval (31 days). */
    private const STATS_WINDOW_SECONDS = 172800; // 48 hours; enough for latest bucket and local day

    /**
     * Pc and Pb are in kW. consumption and solar_yield are in watts (VRM custom stats wire format).
     * Canonical cache always stores watts for all power fields.
     */
    private const KW_TO_W = 1000.0;

    /**
     * Stats bucket grid: 15 minutes. Query windows and ring buckets both align to
     * this boundary, so every bucket ts a worker run can produce is a multiple of
     * the grid regardless of when the run happens.
     */
    private const STATS_BUCKET_GRID_SECONDS = 900;

    /**
     * VRM attribute code to ring bucket field. One stats call collects all nine;
     * a series that is absent or `false` (site without that hardware, e.g. Pc, Pb,
     * or cRelay1) simply leaves its field null.
     *
     * Pc and Pb arrive in kW and convert to watts, same as the canonical snapshot.
     * bp and PVP already arrive in watts (probed 2026-12-18: bp equals
     * -consumption exactly at night; PVP tracks solar_yield during the day), so
     * they are stored as reported. consumption and solar_yield are stored as
     * reported too.
     */
    private const HISTORY_ATTRIBUTE_FIELDS = [
        'bv' => 'bv',
        'bs' => 'bs',
        'bp' => 'bp',
        'PVP' => 'pvp',
        'Pc' => 'pc',
        'Pb' => 'pb',
        'consumption' => 'consumption',
        'solar_yield' => 'solar_yield',
        'cRelay1' => 'relay',
    ];

    /** Default BatterySummary meta keys for voltage and TTG in widget `records.data`. */
    private const META_VOLTAGE = 47;

    private const META_TTG = 52;

    /**
     * Volts strictly below this value satisfy the suspect-bank-voltage branch that requests /diagnostics.
     */
    private const BATTERY_BANK_VOLTS_SUSPECT_MAX = 10.0;

    /**
     * Credential-breaker failures this fetch has recorded so far. Reset when a
     * fetch starts, read when it records success, so the success record can tell
     * its own 429s (safe to clear) from a different worker's failure recorded
     * mid-flight (must survive). One worker process handles one fetch, so a
     * static counter is fetch-scoped in practice; it is reset before any request
     * goes out and only ever read on the success path.
     */
    private static int $credentialFailuresThisFetch = 0;

    /**
     * Normalize decoded stats JSON (+ optional widget JSON) into canonical station-power fields.
     *
     * @param array<string,mixed>|null $statsJson Decoded /stats response
     * @param array<string,mixed>|null $widgetJson Decoded BatterySummary widget response
     * @param int $fetchedAt Unix time when HTTP completed successfully
     * @return array<string,mixed> Canonical cache row (includes solar_total_watts aggregate and per-path Pc/Pb)
     */
    public static function normalizeFromStatsResponse(?array $statsJson, ?array $widgetJson, int $fetchedAt): array
    {
        $records = is_array($statsJson) && isset($statsJson['records']) && is_array($statsJson['records'])
            ? $statsJson['records']
            : [];

        $soc = self::lastRowPrimaryValue($records['bs'] ?? null);
        $load = self::lastRowPrimaryValue($records['consumption'] ?? null);
        $solarYieldW = self::lastRowPrimaryValue($records['solar_yield'] ?? null);
        $pcKw = self::lastRowPrimaryValue($records['Pc'] ?? null);
        $pbKw = self::lastRowPrimaryValue($records['Pb'] ?? null);

        $pc = self::solarKwToWatts($pcKw);
        $pb = self::solarKwToWatts($pbKw);
        // solar_yield is watts (same as consumption), not kW like Pc/Pb.
        $solarFromYield = $solarYieldW;
        // Portal "Solar yield" uses attribute solar_yield when present; else Pc+Pb (kW converted above).
        $solarTotal = $solarFromYield !== null
            ? $solarFromYield
            : self::sumOptionalWatts($pc, $pb);

        $tsMs = self::maxSampleTimeMs($records);

        $volts = null;
        $ttg = null;
        if (is_array($widgetJson)) {
            [$volts, $ttg] = self::extractBatterySummaryVoltageAndTtg($widgetJson);
        }

        return [
            'provider' => 'vrm',
            'fetched_at' => $fetchedAt,
            'sample_time_ms' => $tsMs,
            'battery_soc_percent' => $soc,
            'load_watts' => $load,
            'solar_total_watts' => $solarTotal,
            'solar_pc_watts' => $pc,
            'solar_pb_watts' => $pb,
            'battery_volts' => $volts,
            'time_to_go_display' => $ttg,
            'stats_interval' => self::STATS_INTERVAL_15MIN,
            'solar_daily_wh_utc' => null,
            'load_daily_wh_utc' => null,
            'solar_daily_wh_local' => null,
            'load_daily_wh_local' => null,
        ];
    }

    /**
     * Fetch from VRM and return canonical array, or null on hard failure (caller retains prior cache).
     *
     * Snapshot-only view; delegates to fetchWithHistory and drops the ring buckets.
     *
     * @param array<string,mixed> $vrmConfig Keys: installation_id (int), access_token (string)
     * @param string|null $airportTimezone PHP timezone id for local-calendar-day energy (e.g. America/Boise); UTC if null/invalid
     * @param array<string,mixed>|null $batteryConfig station_power.battery block (chemistry, nominal_voltage, capacity_ah); null passes raw SOC through
     * @return array<string,mixed>|null
     * @throws StationPowerVrmThrottledException propagates from fetchWithHistory on a local rate-limit throttle
     */
    public static function fetchCanonical(
        array $vrmConfig,
        ?string $airportTimezone = null,
        ?array $batteryConfig = null
    ): ?array
    {
        $result = self::fetchWithHistory($vrmConfig, $airportTimezone, $batteryConfig);
        return $result === null ? null : $result['canonical'];
    }

    /**
     * Fetch from VRM and return the canonical snapshot plus rolling ring history buckets,
     * or null on hard failure (caller retains prior cache and prior ring).
     *
     * One stats call feeds both: the 15-minute response carries all nine ring attributes,
     * grid-aligned so every bucket ts is a multiple of STATS_BUCKET_GRID_SECONDS. The
     * 48h window is deliberately wider than retention: a missed worker run self-heals
     * from the next run's window. Do not narrow it.
     *
     * A local throttle decision is not a hard failure: when the shared bucket
     * stays empty within budget, or the credential breaker is open, the stats
     * call is skipped and this throws, so the worker can exit 2 (skip) instead
     * of logging an upstream failure.
     *
     * @param array<string,mixed> $vrmConfig Keys: installation_id (int), access_token (string)
     * @param string|null $airportTimezone PHP timezone id for local-calendar-day energy (e.g. America/Boise); UTC if null/invalid
     * @param array<string,mixed>|null $batteryConfig station_power.battery block (chemistry, nominal_voltage, capacity_ah); null passes raw SOC through
     * @return array{canonical: array<string,mixed>, history_buckets: array<int,array<string,mixed>>, installation_id: int}|null
     * @throws StationPowerVrmThrottledException when the credential breaker is open or the shared rate-limit bucket stays empty within budget
     */
    public static function fetchWithHistory(
        array $vrmConfig,
        ?string $airportTimezone = null,
        ?array $batteryConfig = null
    ): ?array
    {
        $id = isset($vrmConfig['installation_id']) ? (int) $vrmConfig['installation_id'] : 0;
        $token = isset($vrmConfig['access_token']) && is_string($vrmConfig['access_token'])
            ? $vrmConfig['access_token']
            : '';
        if ($id <= 0 || $token === '') {
            aviationwx_log('warning', 'station_power vrm: missing installation_id or access_token', [], 'app');
            return null;
        }

        $fingerprint = self::vrmCredentialFingerprint($token);

        // Credential breaker: a hot or failing token pauses every site on the
        // account together. Checked before any HTTP call. An open breaker is a
        // provider signal, so the provider says so by throwing instead of
        // returning null: the worker exits 2 (skip) rather than counting a
        // fetch failure. No request went out.
        $breaker = checkCircuitBreakerBase(self::vrmSharedBreakerKey($token), CACHE_BACKOFF_FILE);
        // Baseline for the guarded success reset at the end of the fetch: the
        // failure generation now, plus whatever this fetch records itself, is
        // the most a successful fetch may clear. A higher generation means
        // another worker's failure landed mid-flight and must survive. The
        // generation never resets, so it stays true even when an intervening
        // success clears the raw count back below this baseline.
        $startGeneration = (int) ($breaker['failure_generation'] ?? 0);
        self::$credentialFailuresThisFetch = 0;
        if ($breaker['skip']) {
            aviationwx_log('warning', 'station_power vrm: credential circuit open, skipping fetch', [
                'installation_id' => $id,
                'credential_fingerprint_prefix' => substr($fingerprint, 0, 8),
                'breaker_backoff_remaining' => (int) $breaker['backoff_remaining'],
            ], 'app');
            throw new StationPowerVrmThrottledException('VRM credential breaker open before stats fetch');
        }

        $end = self::alignToBucketGrid(time());
        $start = $end - self::STATS_WINDOW_SECONDS;
        $statsUrl = self::buildStatsUrl($id, $start, $end, self::STATS_INTERVAL_15MIN);

        // Stats hard-fails the fetch, so the 429 retry budget reserves all four
        // calls that can follow it (widget, overallstats, conditional
        // diagnostics, hourly).
        [$code, $body, , $attempted] = self::httpGetRateLimited($statsUrl, $token, 'stats', 4);
        if (!$attempted) {
            // No request went out and no breaker failure is recorded. Two
            // causes, both local throttle decisions: the shared bucket stayed
            // empty within budget, or another worker opened the credential
            // breaker after the token was taken. Either way the worker exits
            // 2 (skip), not an upstream failure. Only stats throws; secondary
            // calls degrade to null and let the fetch finish.
            throw new StationPowerVrmThrottledException('shared VRM throttle: rate-limit bucket empty or credential breaker open');
        }
        if ($code !== HTTP_STATUS_OK || $body === null || $body === '') {
            // 429 failures are already recorded against the credential breaker
            // inside httpGetRateLimited. Per-site failures (5xx, network, bad
            // iid) must not open the shared credential breaker, so they log only.
            aviationwx_log('warning', 'station_power vrm: stats request failed', [
                'http_code' => $code,
                'installation_id' => $id,
            ], 'app');
            return null;
        }
        $statsJson = json_decode($body, true);
        if (!is_array($statsJson)) {
            aviationwx_log('warning', 'station_power vrm: stats JSON decode failed', ['installation_id' => $id], 'app');
            return null;
        }

        $widgetUrl = self::API_BASE . '/installations/' . $id . '/widgets/BatterySummary';
        [$wCode, $wBody, , $wAttempted] = self::httpGetRateLimited($widgetUrl, $token, 'BatterySummary widget', 3);
        $widgetJson = null;
        if ($wAttempted && $wCode === HTTP_STATUS_OK && $wBody !== null && $wBody !== '') {
            $decoded = json_decode($wBody, true);
            if (is_array($decoded)) {
                $widgetJson = $decoded;
            } else {
                aviationwx_log('warning', 'station_power vrm: BatterySummary JSON decode failed', [
                    'installation_id' => $id,
                ], 'app');
            }
        } else {
            aviationwx_log('warning', 'station_power vrm: BatterySummary widget request failed', [
                'http_code' => $wAttempted ? $wCode : 'no-request',
                'installation_id' => $id,
            ], 'app');
        }

        $overallUrl = self::buildOverallstatsUrl($id);
        [$oCode, $oBody, , $oAttempted] = self::httpGetRateLimited($overallUrl, $token, 'overallstats', 2);
        $overallJson = null;
        if ($oAttempted && $oCode === HTTP_STATUS_OK && $oBody !== null && $oBody !== '') {
            $decodedOverall = json_decode($oBody, true);
            $overallJson = is_array($decodedOverall) ? $decodedOverall : null;
        }

        $fetchedAt = time();
        $canonical = self::normalizeFromStatsResponse($statsJson, $widgetJson, $fetchedAt);
        $canonical = self::mergeOverallstatsIntoCanonical($canonical, $overallJson);

        $bvCanon = $canonical['battery_volts'] ?? null;
        $suspectBankVolts = is_numeric($bvCanon) && (float) $bvCanon < self::BATTERY_BANK_VOLTS_SUSPECT_MAX;
        $ttgCanon = $canonical['time_to_go_display'] ?? null;
        $ttgMissingOrUseless = $ttgCanon === null || $ttgCanon === ''
            || self::isTtgDisplayUseless($ttgCanon);
        $needsDiagnostics = $ttgMissingOrUseless
            || $bvCanon === null || !is_numeric($bvCanon)
            || $suspectBankVolts;
        if ($needsDiagnostics) {
            // Diagnostics degrades gracefully; one call (hourly) remains after it.
            $diagUrl = self::buildDiagnosticsUrl($id);
            [$dCode, $dBody, , $dAttempted] = self::httpGetRateLimited($diagUrl, $token, 'diagnostics', 1);
            $diagJson = null;
            if ($dAttempted && $dCode === HTTP_STATUS_OK && $dBody !== null && $dBody !== '') {
                $decodedDiag = json_decode($dBody, true);
                if (is_array($decodedDiag)) {
                    $diagJson = $decodedDiag;
                } else {
                    aviationwx_log('warning', 'station_power vrm: diagnostics JSON decode failed', [
                        'installation_id' => $id,
                    ], 'app');
                }
            } else {
                aviationwx_log('warning', 'station_power vrm: diagnostics request failed', [
                    'http_code' => $dAttempted ? $dCode : 'no-request',
                    'installation_id' => $id,
                ], 'app');
            }
            $canonical = self::mergeDiagnosticsBatteryFields($canonical, $diagJson);
        }

        $hourlyUrl = self::buildStatsUrl($id, $start, $end, self::STATS_INTERVAL_HOURLY);
        [$hCode, $hBody, , $hAttempted] = self::httpGetRateLimited($hourlyUrl, $token, 'hourly stats', 0);
        $hourlyJson = null;
        if ($hAttempted && $hCode === HTTP_STATUS_OK && $hBody !== null && $hBody !== '') {
            $decodedHourly = json_decode($hBody, true);
            if (is_array($decodedHourly)) {
                $hourlyJson = $decodedHourly;
            } else {
                aviationwx_log('warning', 'station_power vrm: hourly stats JSON decode failed', [
                    'installation_id' => $id,
                ], 'app');
            }
        } else {
            aviationwx_log('warning', 'station_power vrm: hourly stats request failed', [
                'http_code' => $hAttempted ? $hCode : 'no-request',
                'installation_id' => $id,
            ], 'app');
        }

        $merged = self::mergeLocalDailyWhFromStats($canonical, $hourlyJson, $airportTimezone, null);
        if (isset($merged['time_to_go_display'])) {
            $ttgRaw = $merged['time_to_go_display'];
            $merged['time_to_go_display'] = is_string($ttgRaw)
                ? self::normalizeTimeToGoDisplay($ttgRaw)
                : null;
        }

        // SOC resolution runs last: every merge above (diagnostics, hourly,
        // daily energy, TTG normalization) can move the numbers it decides
        // on, and the caches must store the resolved values, not raw ones.
        // Battery power (VRM bp) rides the same stats response as the SOC and
        // voltage; the last row is the freshest shunt reading, and it gates the
        // current-aware override. A site without a shunt reports no bp, which
        // degrades to the coarse cross-check.
        $batteryPowerWatts = self::lastRowPrimaryValue(
            isset($statsJson['records']) && is_array($statsJson['records'])
                ? ($statsJson['records']['bp'] ?? null)
                : null
        );
        $merged = self::applyBatterySocResolution($merged, $batteryConfig, $batteryPowerWatts);

        $statsRecords = isset($statsJson['records']) && is_array($statsJson['records'])
            ? $statsJson['records']
            : [];

        self::recordVrmCredentialSuccess($token, $startGeneration);

        $historyBuckets = self::normalizeHistoryBuckets($statsRecords, $start, $end);

        return [
            'canonical' => $merged,
            'history_buckets' => self::resolveBatterySocInBuckets($historyBuckets, $batteryConfig),
            'installation_id' => $id,
        ];
    }

    // ------------------------------------------------------------------
    // Battery SOC resolution
    // ------------------------------------------------------------------

    /**
     * Resolve the SOC to publish and keep the raw reading for diagnostics.
     *
     * Runs at the tail of fetchWithHistory, after every merge, so the decision
     * sees the same numbers the caches will store. The reported value always
     * rides along in battery_soc_reported_percent; battery_soc_percent becomes
     * the resolved value every screen and the public API publish.
     *
     * TTG follows the SOC: VRM's time-to-go is built on its own SOC, so when
     * the SOC gets overridden this recomputes it from the resolved SOC and
     * the measured load (capacity_Wh * SOC / load, whole hours like
     * normalizeTimeToGoDisplay). It clears the display when the load is
     * unknown or there is no capacity_ah to recompute from, since VRM's
     * number is built on the SOC we just rejected. A configured site with no
     * usable voltage fails closed: no published SOC and no TTG, because
     * VRM's TTG rides on the same SOC.
     *
     * Pure: reads three canonical fields, the battery config, and the shunt's
     * battery power, then writes the two SOC fields and possibly the TTG
     * display.
     *
     * @param array<string,mixed> $canonical Canonical row after all merges
     * @param array<string,mixed>|null $batteryConfig station_power.battery block (chemistry, nominal_voltage, capacity_ah); null or empty passes raw through
     * @param float|null $batteryPowerWatts Battery power in watts from the shunt
     *                                       (VRM bp); null means no current signal. Gates the
     *                                       upward override and the no-reported fail-closed
     *                                       case inside the estimator.
     * @return array<string,mixed>
     */
    public static function applyBatterySocResolution(
        array $canonical,
        ?array $batteryConfig,
        ?float $batteryPowerWatts = null
    ): array {
        $config = self::coerceBatteryConfig($batteryConfig);
        $chemistry = $config['chemistry'];
        $nominalVoltage = $config['nominal_voltage'];
        $capacityAh = $config['capacity_ah'];

        $reported = self::finiteFloatOrNull($canonical['battery_soc_percent'] ?? null);
        $packVolts = self::finiteFloatOrNull($canonical['battery_volts'] ?? null);
        $loadWatts = self::finiteFloatOrNull($canonical['load_watts'] ?? null);

        $resolution = BatterySocEstimator::resolve(
            $chemistry,
            $nominalVoltage,
            $capacityAh,
            $reported,
            $packVolts,
            $batteryPowerWatts
        );

        // Raw always rides along, unconfigured or not, so drift diagnosis has
        // the number VRM actually reported even when the estimate wins.
        $canonical['battery_soc_reported_percent'] = $resolution['reported'];
        $canonical['battery_soc_percent'] = $resolution['resolved'];

        $failClosed = BatterySocEstimator::hasUsableConfig($chemistry, $nominalVoltage)
            && !BatterySocEstimator::hasUsableVoltage($packVolts);

        if ($resolution['overridden']) {
            $resolvedSoc = $resolution['resolved'];
            if (is_float($resolvedSoc) && $nominalVoltage !== null && $capacityAh !== null) {
                $hours = BatterySocEstimator::recomputeTtgHours($resolvedSoc, $nominalVoltage, $capacityAh, $loadWatts);
                $canonical['time_to_go_display'] = $hours === null ? null : (string) (int) round($hours);
            } else {
                // Override won but there is no capacity_ah to recompute TTG
                // from, and VRM's display is built on the SOC we just
                // rejected. "---" beats a confident wrong number.
                $canonical['time_to_go_display'] = null;
            }
        } elseif ($failClosed) {
            // Configured site, no usable voltage: the published SOC is null
            // and VRM's TTG is derived from the same SOC. "---" beats a
            // confident wrong number.
            $canonical['time_to_go_display'] = null;
        }

        // Plausibility gate: an hours figure physics cannot support never
        // reaches the cache, whether it is VRM's raw display passing through
        // or a recompute. The ceiling is the same recompute at a full bank, so
        // an honest number can never trip it; the load floor rejects readings
        // below a realistic minimum, and a missing load fails closed. Sites
        // with no battery config skip the ceiling but keep the load floor.
        $ttgDisplay = $canonical['time_to_go_display'] ?? null;
        if ($ttgDisplay !== null) {
            $ttgHours = is_numeric($ttgDisplay) ? (float) $ttgDisplay : null;
            if (!BatterySocEstimator::isTtgPlausible($ttgHours, $loadWatts, $nominalVoltage, $capacityAh)) {
                $canonical['time_to_go_display'] = null;
            }
        }

        return $canonical;
    }

    /**
     * Resolve each history bucket's SOC the same way the snapshot is resolved.
     *
     * Runs on the normalized ring buckets at the tail of fetchWithHistory. A
     * configured site carries a `soc` block {avg, min, max} plus an internal
     * `soc_source` decision ('raw', 'raw-gated', 'estimate', 'none') on every
     * bucket, so the public API can publish a resolved 24h trendline. The
     * decision is made from the bucket's average voltage/SOC pair and applied
     * to the whole block; in the estimate case each of the block's three
     * voltages maps through the curve independently. The raw bs series is
     * never touched.
     *
     * Unconfigured (or incomplete) sites get no soc keys at all, so the public
     * API keys off the presence of `soc` to publish the resolved block or fall
     * back to the raw bs series. A configured bucket with no usable average
     * voltage fails closed (soc_source 'none', soc null), matching the snapshot
     * rule. Gaps stay gaps.
     *
     * @param array<int,array<string,mixed>> $buckets Buckets from normalizeHistoryBuckets
     * @param array<string,mixed>|null $batteryConfig station_power.battery block (chemistry, nominal_voltage, capacity_ah)
     * @return array<int,array<string,mixed>> Buckets, with soc keys attached for configured sites
     */
    public static function resolveBatterySocInBuckets(array $buckets, ?array $batteryConfig): array
    {
        $config = self::coerceBatteryConfig($batteryConfig);
        $chemistry = $config['chemistry'];
        $nominalVoltage = $config['nominal_voltage'];

        // Unconfigured or incomplete config: no soc keys, buckets pass through
        // unchanged. The public API reads the absence of `soc` as "publish raw bs".
        if (!BatterySocEstimator::hasUsableConfig($chemistry, $nominalVoltage)) {
            return $buckets;
        }

        foreach ($buckets as $i => $bucket) {
            $bv = isset($bucket['bv']) && is_array($bucket['bv']) ? $bucket['bv'] : null;
            $bs = isset($bucket['bs']) && is_array($bucket['bs']) ? $bucket['bs'] : null;
            $bp = isset($bucket['bp']) && is_array($bucket['bp']) ? $bucket['bp'] : null;

            // The decision is made from the average pair, the same inputs the
            // snapshot resolution uses. finiteFloatOrNull keeps a NAN average
            // from sailing through the curve. The bucket's average battery
            // power gates the current-aware decision the same way the
            // snapshot's shunt reading does; a null bp is no current signal.
            $bvAvg = self::finiteFloatOrNull($bv['avg'] ?? null);
            $bsAvg = self::finiteFloatOrNull($bs['avg'] ?? null);
            $bpAvg = self::finiteFloatOrNull($bp['avg'] ?? null);

            $resolution = BatterySocEstimator::resolve(
                $chemistry,
                $nominalVoltage,
                $config['capacity_ah'],
                $bsAvg,
                $bvAvg,
                $bpAvg
            );

            $source = $resolution['source'];
            if ($source === 'estimate') {
                // Each of the three voltages maps through the curve on its own;
                // a null min/max (a two-element row) stays null.
                $bucket['soc'] = [
                    'avg' => BatterySocEstimator::estimateSocFromVolts($chemistry, $nominalVoltage, $bvAvg),
                    'min' => BatterySocEstimator::estimateSocFromVolts(
                        $chemistry,
                        $nominalVoltage,
                        self::finiteFloatOrNull($bv['min'] ?? null)
                    ),
                    'max' => BatterySocEstimator::estimateSocFromVolts(
                        $chemistry,
                        $nominalVoltage,
                        self::finiteFloatOrNull($bv['max'] ?? null)
                    ),
                ];
            } elseif ($source === 'raw' || $source === 'raw-gated') {
                // Raw wins, whether it agreed with the voltage ('raw') or the
                // current gate blocked an upward override ('raw-gated'): the
                // soc block is the reported bs block as-is.
                $bucket['soc'] = [
                    'avg' => $bsAvg,
                    'min' => self::finiteFloatOrNull($bs['min'] ?? null),
                    'max' => self::finiteFloatOrNull($bs['max'] ?? null),
                ];
            } else {
                // Fail-closed (configured, no usable average voltage): publish
                // nothing, but the soc key is still present so the public API
                // treats this as a configured bucket rather than falling back.
                $bucket['soc'] = null;
            }
            $bucket['soc_source'] = $source;
            $buckets[$i] = $bucket;
        }

        return $buckets;
    }

    /**
     * Coerce the station_power.battery block into the estimator's inputs.
     *
     * Mirrors validateStationPowerBatteryBlock() in lib/config.php: known
     * keys only, strict types. Anything unusable degrades to "missing", so an
     * incomplete or malformed block degrades to raw passthrough rather than a
     * guess. capacity_ah rides along for the TTG recompute but the SOC
     * cross-check does not use it.
     *
     * @param array<string,mixed>|null $batteryConfig
     * @return array{chemistry: string|null, nominal_voltage: int|null, capacity_ah: float|null}
     */
    private static function coerceBatteryConfig(?array $batteryConfig): array
    {
        $chemistry = isset($batteryConfig['chemistry']) && is_string($batteryConfig['chemistry'])
            ? $batteryConfig['chemistry']
            : null;
        $nominalVoltage = isset($batteryConfig['nominal_voltage']) && is_int($batteryConfig['nominal_voltage'])
            ? $batteryConfig['nominal_voltage']
            : null;
        $capacityAh = self::finiteFloatOrNull($batteryConfig['capacity_ah'] ?? null);
        if ($capacityAh !== null && $capacityAh <= 0.0) {
            $capacityAh = null;
        }

        return [
            'chemistry' => $chemistry,
            'nominal_voltage' => $nominalVoltage,
            'capacity_ah' => $capacityAh,
        ];
    }

    /**
     * Coerce a canonical or config field to a finite float, or null when it
     * is missing, non-numeric, or non-finite. NAN parses as numeric but casts
     * to a non-finite float; it is never a reading.
     *
     * @param mixed $value
     */
    private static function finiteFloatOrNull($value): ?float
    {
        if ($value === null || !is_numeric($value)) {
            return null;
        }
        $f = (float) $value;

        return is_finite($f) ? $f : null;
    }

    // ------------------------------------------------------------------
    // Resilience at the credential boundary
    //
    // One VRM access_token serves every site on the account, so all
    // coordination keys on the token fingerprint: a shared token bucket
    // (cross-process, file-backed) and one credential breaker. The raw
    // token never reaches logs, breaker keys, or bucket paths.
    // ------------------------------------------------------------------

    /**
     * Fingerprint for the shared VRM credential bucket and breaker.
     *
     * Scoped fingerprint under its own canonical prefix, so bucket paths
     * never collide with weather credential buckets.
     */
    private static function vrmCredentialFingerprint(string $token): string
    {
        return upstreamRateFingerprintForScope(
            self::RATE_LIMIT_FINGERPRINT_PROVIDER,
            self::RATE_LIMIT_FINGERPRINT_SCOPE,
            ['access_token' => $token],
            ['access_token']
        );
    }

    private static function vrmSharedBreakerKey(string $token): string
    {
        return self::BREAKER_KEY_PREFIX . self::vrmCredentialFingerprint($token);
    }

    /**
     * Whether the shared VRM credential breaker is open.
     *
     * Public so the worker script can exit 2 (skip) before any HTTP call;
     * fetchWithHistory checks the same state as defense in depth.
     */
    public static function isCredentialBreakerOpen(string $token): bool
    {
        $breaker = checkCircuitBreakerBase(self::vrmSharedBreakerKey($token), CACHE_BACKOFF_FILE);

        return !empty($breaker['skip']);
    }

    private static function recordVrmCredentialFailure(string $token, ?int $httpCode, array $headers, string $reason): void
    {
        // Counted so the guarded success reset at the end of the fetch knows
        // which failures are this fetch's own and may be cleared.
        self::$credentialFailuresThisFetch++;
        recordCircuitBreakerFailureBase(
            self::vrmSharedBreakerKey($token),
            CACHE_BACKOFF_FILE,
            'transient',
            $httpCode,
            $reason,
            $headers === [] ? null : $headers
        );
    }

    /**
     * Record credential success with a guarded reset.
     *
     * $startGeneration is the breaker failure generation captured when the
     * fetch began. The reset only clears failures up to $startGeneration plus
     * the ones this fetch recorded itself; a higher current generation means
     * another worker's failure landed mid-flight and must survive. The
     * generation never resets, so it stays true even when an intervening
     * success clears the raw count back below this baseline.
     */
    private static function recordVrmCredentialSuccess(string $token, int $startGeneration): void
    {
        recordCircuitBreakerSuccessBase(
            self::vrmSharedBreakerKey($token),
            CACHE_BACKOFF_FILE,
            $startGeneration + self::$credentialFailuresThisFetch
        );
    }

    /**
     * One rate-limited VRM GET with a budget-aware 429 retry.
     *
     * $callsRemaining is how many calls can still follow this one in the
     * worst case; the 429 retry only proceeds when the wait, the retry call
     * itself, the calls that can still follow, and the reserve all fit
     * inside the remaining worker budget.
     *
     * @return array{int, string|null, array<string, string>, bool} code, body,
     *   lowercase headers, attempted. attempted=false means no request went
     *   out: either the shared bucket stayed empty within budget, or the
     *   credential breaker was found open after the token was taken. No
     *   breaker failure is recorded either way; both are local throttle
     *   decisions.
     */
    private static function httpGetRateLimited(string $url, string $token, string $label, int $callsRemaining): array
    {
        if (!self::acquireSharedVrmToken($token, $label, $callsRemaining)) {
            return [0, null, [], false];
        }

        // The entry breaker check and this send are not atomic: a parallel
        // worker can open the shared credential breaker in between (a 429
        // from another site on the same token). Re-check before sending so a
        // token taken after the breaker opened does not slip past the
        // cooldown. No request goes out, so this stays a local throttle
        // decision (attempted=false, no failure recorded).
        if (self::isCredentialBreakerOpen($token)) {
            return [0, null, [], false];
        }

        [$code, $body, $headers] = self::performVrmHttpGet($url, $token);

        if ($code === HTTP_STATUS_TOO_MANY_REQUESTS) {
            $wait = self::vrm429RetryWaitSeconds($headers);
            // A null wait means the upstream hint exceeds the in-flight retry
            // cap; retrying sooner would just earn another 429.
            if ($wait !== null && self::vrm429RetryBudgetFits($wait, $callsRemaining)) {
                self::vrmSleep($wait);
                // The retry is a real outbound request; take another token so
                // it cannot sneak past the shared bucket, and re-check the
                // breaker: the wait is a window for another worker to open
                // it. Skip the retry send if it did; the 429 already taken is
                // still recorded below.
                if (self::acquireSharedVrmToken($token, $label . ' retry', $callsRemaining)
                    && !self::isCredentialBreakerOpen($token)) {
                    [$retryCode, $retryBody, $retryHeaders] = self::performVrmHttpGet($url, $token);
                    if ($retryCode !== HTTP_STATUS_TOO_MANY_REQUESTS) {
                        return [$retryCode, $retryBody, $retryHeaders, true];
                    }
                    $code = $retryCode;
                    $body = $retryBody;
                    $headers = $retryHeaders;
                }
            }
            // Retry skipped (hint over cap or budget, no budget fit, breaker
            // opened during the wait, or the retry was also rate limited):
            // record one credential failure. This only counts toward the
            // breaker when the fetch fails on this call; a secondary call lets
            // the fetch finish, and the success record at the end resets the
            // breaker, because a completed fetch means the token works.
            self::recordVrmCredentialFailure($token, $code, $headers, $label . ' rate limited');
        }

        return [$code, $body, $headers, true];
    }

    /**
     * One shared-bucket take, with fail-open pacing.
     *
     * When the bucket's state cannot be persisted the rate limiter fails
     * open: the take is allowed but no token is consumed, so nothing paces
     * calls. While that is broken, sleep the pre-bucket fixed spacing so
     * calls keep their gap instead of running back to back. The limiter has
     * already logged the fail-open; no second log here.
     */
    private static function takeSharedVrmToken(string $fingerprint): bool
    {
        $consumed = false;
        if (!upstreamRateTryTake(
            $fingerprint,
            STATION_POWER_VRM_SHARED_RPM,
            STATION_POWER_VRM_SHARED_BURST,
            self::vrmNow(),
            $consumed
        )) {
            return false;
        }

        if (!$consumed) {
            self::vrmSleep(STATION_POWER_VRM_FAIL_OPEN_SPACING_SECONDS);
        }

        return true;
    }

    /**
     * Acquire one token from the shared credential bucket, waiting only as
     * long as the worker budget allows. Returns false when the bucket stays
     * empty within budget; the caller must not send the request.
     */
    private static function acquireSharedVrmToken(string $token, string $label, int $callsRemaining): bool
    {
        $fingerprint = self::vrmCredentialFingerprint($token);

        if (self::takeSharedVrmToken($fingerprint)) {
            return true;
        }

        $budget = self::vrmWaitBudgetSeconds($callsRemaining);
        if ($budget <= 0.0) {
            aviationwx_log('warning', 'station_power vrm: shared token bucket empty, skipping request', [
                'label' => $label,
                'calls_remaining' => $callsRemaining,
                'credential_fingerprint_prefix' => substr($fingerprint, 0, 8),
            ], 'app');

            return false;
        }

        // Constant deadline per iteration is intentional: the budget comes
        // from the shared token bucket (vrmWaitBudgetSeconds), a fixed
        // quantity for this request. Retrying the same call uses the same
        // budget on every attempt.
        $deadline = self::vrmNow() + $budget;
        while (true) {
            $sleepSeconds = self::sharedTokenPollSleepSeconds($deadline - self::vrmNow());
            if ($sleepSeconds <= 0) {
                break;
            }
            self::vrmSleep($sleepSeconds);
            // Real sleeps can run a hair long. Recheck before taking so no
            // request is permitted past the wait deadline.
            if (self::vrmNow() >= $deadline) {
                break;
            }
            if (self::takeSharedVrmToken($fingerprint)) {
                return true;
            }
        }
        aviationwx_log('warning', 'station_power vrm: shared token bucket still empty after wait, skipping request', [
            'label' => $label,
            'waited_seconds' => $budget,
            'credential_fingerprint_prefix' => substr($fingerprint, 0, 8),
        ], 'app');

        return false;
    }

    /**
     * Whole seconds this poll may sleep, or 0 to stop waiting.
     *
     * Truncates to whole seconds, never rounds up, so a sleep always ends at
     * or before the deadline. A sub-second remainder stops instead: sleeping
     * a full second on a 0.4s remainder would carry the wait past the
     * deadline it is meant to respect. Whole seconds also keep the
     * skipped-sleep seam advancing the fake clock in whole seconds, so a
     * zero-length wait cannot stall a test loop.
     */
    private static function sharedTokenPollSleepSeconds(float $remaining): int
    {
        if ($remaining < 1.0) {
            return 0;
        }

        return (int) min(self::SHARED_TOKEN_POLL_SECONDS, $remaining);
    }

    /**
     * Seconds we may wait on an empty shared bucket.
     *
     * With a worker timeout: remaining time minus the reserve, and the worst
     * case for the call this budget gates plus the calls that can still
     * follow it (CURL_TIMEOUT plus the fail-open spacing each). Without one
     * (manual run, tests): the absolute cap.
     */
    private static function vrmWaitBudgetSeconds(int $callsRemaining): float
    {
        $remaining = getWorkerTimeRemaining();
        if ($remaining === PHP_INT_MAX) {
            return (float) STATION_POWER_VRM_TOKEN_WAIT_MAX_SECONDS;
        }

        // +1 covers the call this budget gates, on top of the calls that can
        // still follow it. Each may also pay the fail-open spacing: when the
        // limiter cannot persist, every take sleeps that gap before the
        // request goes out. Reserving it too keeps a degraded run inside the
        // worker timeout instead of dying on SIGALRM.
        $budget = (float) $remaining - self::SHARED_TOKEN_WAIT_RESERVE_SECONDS
            - ($callsRemaining + 1) * (CURL_TIMEOUT + STATION_POWER_VRM_FAIL_OPEN_SPACING_SECONDS);

        return max(0.0, $budget);
    }

    /**
     * 429 retry wait: upstream hint when present, breaker default otherwise.
     * A hint over the in-flight retry maximum returns null: retrying before the
     * upstream delay expires just earns another 429. The cap decides whether a
     * retry is allowed, not a shortened wait for it.
     *
     * @return int|null Seconds to wait, or null to skip the retry
     */
    private static function vrm429RetryWaitSeconds(array $headers): ?int
    {
        $hint = weatherBackoffOverrideSeconds(HTTP_STATUS_TOO_MANY_REQUESTS, $headers);
        if ($hint !== null) {
            if ($hint > STATION_POWER_VRM_429_RETRY_MAX_WAIT_SECONDS) {
                return null;
            }

            return $hint;
        }

        return BACKOFF_BASE_RATE_LIMIT;
    }

    /**
     * Whether a 429 in-flight retry fits the remaining worker budget:
     * wait plus the retry call itself plus the calls that can still follow it
     * (CURL_TIMEOUT plus the fail-open spacing each) plus the SIGALRM reserve
     * must fit inside getWorkerTimeRemaining(). Without a configured worker
     * timeout, the wait is capped at the retry maximum.
     *
     * Public pure function: the budget math is load bearing (a retry that
     * overruns the worker dies on SIGALRM mid-request), so tests pin it
     * directly by setting the worker timeout globals.
     */
    public static function vrm429RetryBudgetFits(int $waitSeconds, int $callsRemaining): bool
    {
        $remaining = getWorkerTimeRemaining();
        if ($remaining === PHP_INT_MAX) {
            return $waitSeconds <= STATION_POWER_VRM_429_RETRY_MAX_WAIT_SECONDS;
        }

        // +1 covers the retry call itself, on top of the calls that can
        // still follow it. Each may also pay the fail-open spacing while
        // the limiter cannot persist, so reserve that too.
        $budget = $remaining - self::SHARED_TOKEN_WAIT_RESERVE_SECONDS
            - ($callsRemaining + 1) * (CURL_TIMEOUT + STATION_POWER_VRM_FAIL_OPEN_SPACING_SECONDS);

        return $waitSeconds <= $budget;
    }

    /**
     * Monotonic clock for bucket waits. Tests pin $GLOBALS['stationPowerTestNow'];
     * with $GLOBALS['stationPowerTestSkipSleep'] the skipped sleep seconds keep
     * the clock advancing so wait loops terminate deterministically.
     */
    private static function vrmNow(): float
    {
        if (isset($GLOBALS['stationPowerTestNow']) && is_numeric($GLOBALS['stationPowerTestNow'])) {
            return (float) $GLOBALS['stationPowerTestNow'];
        }

        return microtime(true) + (float) ($GLOBALS['stationPowerTestSleepAccumulatedSeconds'] ?? 0);
    }

    private static function vrmSleep(int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if (!empty($GLOBALS['stationPowerTestSkipSleep'])) {
            $GLOBALS['stationPowerTestSleepAccumulatedSeconds'] = (int) ($GLOBALS['stationPowerTestSleepAccumulatedSeconds'] ?? 0) + $seconds;
            if (isset($GLOBALS['stationPowerTestNow'])) {
                $GLOBALS['stationPowerTestNow'] = (float) $GLOBALS['stationPowerTestNow'] + $seconds;
            }

            return;
        }

        sleep($seconds);
    }

    /**
     * One VRM GET with response header capture (HEADERFUNCTION collects into
     * lowercase-keyed headers for breaker backoff hints). Overridable in
     * tests via $GLOBALS['stationPowerTestVrmHttpGetHandler'].
     *
     * @return array{int, string|null, array<string, string>} code, body, headers
     */
    private static function performVrmHttpGet(string $url, string $token): array
    {
        if (isset($GLOBALS['stationPowerTestVrmHttpGetHandler']) && is_callable($GLOBALS['stationPowerTestVrmHttpGetHandler'])) {
            $result = ($GLOBALS['stationPowerTestVrmHttpGetHandler'])($url, $token);
            if (!is_array($result)) {
                return [0, null, []];
            }

            return [
                (int) ($result['http_code'] ?? 0),
                isset($result['body']) && $result['body'] !== false ? (string) $result['body'] : null,
                is_array($result['headers'] ?? null) ? $result['headers'] : [],
            ];
        }

        $headers = [];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => CURL_CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => CURL_TIMEOUT,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'X-Authorization: Token ' . $token,
            ],
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$headers): int {
                return circuitBreakerCollectCurlHeaderLine($headers, $line);
            },
        ]);
        // Signal-dispatched exec: a cancel lands mid-transfer, not after the response.
        $result = curlExecWithSignalDispatch($ch);
        $body = $result['body'];
        $code = $result['http_code'];
        if ($body === false) {
            $body = null;
        }
        curl_close($ch);

        return [$code, $body, $headers];
    }

    /**
     * Parses hour-based TTG text and returns the nearest whole hour as a decimal string (e.g. "240.00 hrs" -> "240").
     * Empty input, placeholders, and zero-duration displays yield null. Strings without an hours unit are returned unchanged.
     *
     * @param string|null $s VRM or diagnostics TTG field
     * @return string|null Whole-hour string, unchanged non-hour string, or null
     */
    public static function normalizeTimeToGoDisplay(?string $s): ?string
    {
        if ($s === null) {
            return null;
        }
        $t = trim($s);
        if ($t === '') {
            return null;
        }
        if (self::isTtgDisplayUseless($t)) {
            return null;
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:h|hr|hrs|hour|hours)\b/i', $t, $m)) {
            $hours = (int) round((float) $m[1]);
            if ($hours < 0) {
                $hours = 0;
            }

            return (string) $hours;
        }

        return $s;
    }

    /**
     * Merge UTC calendar-day energy totals from /overallstats (Wh; VRM "today" = UTC day).
     *
     * @param array<string,mixed> $canonical Row from normalizeFromStatsResponse
     * @param array<string,mixed>|null $overallJson Decoded overallstats response
     * @return array<string,mixed>
     */
    public static function mergeOverallstatsIntoCanonical(array $canonical, ?array $overallJson): array
    {
        [$solarWh, $loadWh] = self::extractTodayWhFromOverallstats($overallJson);
        $canonical['solar_daily_wh_utc'] = $solarWh;
        $canonical['load_daily_wh_utc'] = $loadWh;
        return $canonical;
    }

    /**
     * Merges `battery_volts` and `time_to_go_display` from decoded /diagnostics into the canonical row.
     * Voltage is max(widget, diagnostics). TTG from diagnostics replaces null, empty, or placeholder widget values;
     * placeholder TTG clears to null.
     *
     * @param array<string,mixed> $canonical Row after normalize + overallstats
     * @param array<string,mixed>|null $diagJson Decoded diagnostics response
     * @return array<string,mixed>
     */
    public static function mergeDiagnosticsBatteryFields(array $canonical, ?array $diagJson): array
    {
        if ($diagJson === null) {
            return $canonical;
        }
        [$v, $t] = self::extractDiagnosticsVoltageAndTtg($diagJson);
        if ($v !== null) {
            $cur = $canonical['battery_volts'] ?? null;
            if ($cur === null || !is_numeric($cur)) {
                $canonical['battery_volts'] = $v;
            } else {
                $canonical['battery_volts'] = max((float) $cur, $v);
            }
        }
        $existingTtg = $canonical['time_to_go_display'] ?? null;
        if ($t !== null && $t !== '' && !self::isTtgDisplayUseless($t)) {
            if ($existingTtg === null || $existingTtg === '' || self::isTtgDisplayUseless($existingTtg)) {
                $canonical['time_to_go_display'] = $t;
            }
        }
        $finalTtg = $canonical['time_to_go_display'] ?? null;
        if (self::isTtgDisplayUseless($finalTtg)) {
            $canonical['time_to_go_display'] = null;
        }
        return $canonical;
    }

    /**
     * Integrate hourly average power from /stats for local midnight-to-now (airport timezone).
     *
     * Uses one request with `interval=hours` so each bucket is one hour (avg W x 1 h = Wh).
     * Without decoded hourly stats, `solar_daily_wh_local` and `load_daily_wh_local` are not set; UTC Wh fields on the row are unchanged.
     *
     * @param array<string,mixed> $canonical Cache row
     * @param array<string,mixed>|null $hourlyStatsJson Decoded /stats response with hourly interval
     * @param string|null $airportTimezone PHP timezone id
     * @param int|null $clockOverride Unix timestamp for end of window (tests only; null = now)
     * @return array<string,mixed>
     */
    public static function mergeLocalDailyWhFromStats(
        array $canonical,
        ?array $hourlyStatsJson,
        ?string $airportTimezone,
        ?int $clockOverride = null
    ): array {
        if ($hourlyStatsJson === null) {
            return $canonical;
        }

        $tz = self::resolveAirportTimezone($airportTimezone);
        $endTs = $clockOverride ?? time();
        [$startMs, $endMs] = self::localDayWindowMs($tz, $endTs);

        $records = isset($hourlyStatsJson['records']) && is_array($hourlyStatsJson['records'])
            ? $hourlyStatsJson['records']
            : [];
        $bucketH = 1.0;

        $solarFromYield = self::integrateAveragePowerWhInWindow(
            $records['solar_yield'] ?? null,
            $startMs,
            $endMs,
            $bucketH,
            false
        );
        if ($solarFromYield !== null) {
            $canonical['solar_daily_wh_local'] = $solarFromYield;
        } else {
            $pcWh = self::integrateAveragePowerWhInWindow(
                $records['Pc'] ?? null,
                $startMs,
                $endMs,
                $bucketH,
                true
            );
            $pbWh = self::integrateAveragePowerWhInWindow(
                $records['Pb'] ?? null,
                $startMs,
                $endMs,
                $bucketH,
                true
            );
            $canonical['solar_daily_wh_local'] = self::sumOptionalWatts($pcWh, $pbWh);
        }

        $canonical['load_daily_wh_local'] = self::integrateAveragePowerWhInWindow(
            $records['consumption'] ?? null,
            $startMs,
            $endMs,
            $bucketH,
            false
        );

        return $canonical;
    }

    /**
     * @param string|null $airportTimezone PHP timezone identifier
     */
    private static function resolveAirportTimezone(?string $airportTimezone): \DateTimeZone
    {
        if ($airportTimezone !== null && $airportTimezone !== '') {
            try {
                return new \DateTimeZone($airportTimezone);
            } catch (\Exception $e) {
                aviationwx_log('warning', 'station_power vrm: invalid airport timezone, using UTC', [
                    'timezone' => $airportTimezone,
                ], 'app');
            }
        }
        return new \DateTimeZone('UTC');
    }

    /**
     * Local calendar day window [startMs, endMs] for the instant $endTs in $tz.
     *
     * @return array{0: int, 1: int}
     */
    private static function localDayWindowMs(\DateTimeZone $tz, int $endTs): array
    {
        $now = new \DateTime('@' . $endTs);
        $now->setTimezone($tz);
        $start = (clone $now)->setTime(0, 0, 0);
        $startMs = $start->getTimestamp() * 1000;
        $endMs = $endTs * 1000;
        return [$startMs, $endMs];
    }

    /**
     * Sum over in-window buckets: average power x bucket duration (Wh when bucketHours is in hours).
     *
     * @param array<int,mixed>|null $rows VRM stats series rows
     * @param float $bucketHours Duration of one bucket in hours (hourly integration uses 1.0)
     * @param bool $valuesAreKw When true, treat series values as kW (Pc, Pb) before integrating
     */
    private static function integrateAveragePowerWhInWindow(
        $rows,
        int $windowStartMs,
        int $windowEndMs,
        float $bucketHours,
        bool $valuesAreKw = false
    ): ?float {
        if (!is_array($rows) || $rows === []) {
            return null;
        }
        $sum = 0.0;
        $any = false;
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) < 2) {
                continue;
            }
            $ts = isset($row[0]) && is_numeric($row[0]) ? (int) $row[0] : 0;
            if ($ts < $windowStartMs || $ts > $windowEndMs) {
                continue;
            }
            // Primary (average) power is index 1 in both row shapes.
            $p = $row[1] ?? null;
            if (!is_numeric($p)) {
                continue;
            }
            $pW = (float) $p;
            if ($valuesAreKw) {
                $pW *= self::KW_TO_W;
            }
            // Skip non-finite rows: 1e400 parses numeric but casts to INF, and a
            // near-max value scaled by kW_TO_W can overflow. INF is not
            // json_encode-able and would fail the cache write, so it is no data.
            if (!is_finite($pW)) {
                continue;
            }
            $sum += $pW * $bucketHours;
            $any = true;
        }
        // The running sum can overflow to INF even when every row is finite.
        return $any && is_finite($sum) ? $sum : null;
    }

    /**
     * Read today.totals solar and consumption cumulative energy, normalized to Wh.
     * solar_yield and consumption arrive in Wh; Pc and Pb arrive in kWh and are scaled.
     *
     * @param array<string,mixed>|null $overallJson
     * @return array{0: float|null, 1: float|null} solar Wh, load Wh
     */
    private static function extractTodayWhFromOverallstats(?array $overallJson): array
    {
        if ($overallJson === null) {
            return [null, null];
        }
        $totals = null;
        if (isset($overallJson['today']['totals']) && is_array($overallJson['today']['totals'])) {
            $totals = $overallJson['today']['totals'];
        } elseif (isset($overallJson['records']['today']['totals']) && is_array($overallJson['records']['today']['totals'])) {
            $totals = $overallJson['records']['today']['totals'];
        }
        // Intentional: $overallJson is only set after a successful (HTTP 200)
        // overallstats decode, so a missing totals block here means a response
        // shape change, not a throttled or rate-limited call. The breaker only
        // records 429s; this path stays silent and yields no energy data.
        if ($totals === null) {
            return [null, null];
        }

        $solarWh = null;
        // A solar_yield that is present but non-finite (1e400 casts to INF) falls
        // through to the Pc/Pb sum instead of masking it. The sum below discards a
        // non-finite contribution rather than losing the whole reading.
        if (
            isset($totals['solar_yield'])
            && is_numeric($totals['solar_yield'])
            && is_finite((float) $totals['solar_yield'])
        ) {
            $solarWh = (float) $totals['solar_yield'];
        } elseif (
            (isset($totals['Pc']) && is_numeric($totals['Pc']))
            || (isset($totals['Pb']) && is_numeric($totals['Pb']))
        ) {
            // Convert Pc and Pb separately so a non-finite value in one is
            // discarded without taking the other's contribution down with it.
            $pcW = self::solarKwToWatts(
                isset($totals['Pc']) && is_numeric($totals['Pc']) ? (float) $totals['Pc'] : null
            );
            $pbW = self::solarKwToWatts(
                isset($totals['Pb']) && is_numeric($totals['Pb']) ? (float) $totals['Pb'] : null
            );
            $solarWh = self::sumOptionalWatts($pcW, $pbW);
        }

        $loadWh = null;
        if (isset($totals['consumption']) && is_numeric($totals['consumption'])) {
            $loadWh = (float) $totals['consumption'];
        }

        // Non-finite totals (1e400 parses numeric but casts to INF) are not
        // json_encode-able and would fail the cache write. Treat as no data.
        if ($solarWh !== null && !is_finite($solarWh)) {
            $solarWh = null;
        }
        if ($loadWh !== null && !is_finite($loadWh)) {
            $loadWh = null;
        }

        return [$solarWh, $loadWh];
    }

    /**
     * Primary value from the last bucket row. VRM stats four-element rows are
     * `[timestamp_ms, avg, min, max]` and two-element rows are `[timestamp_ms, value]`;
     * the primary (average) value is index 1 in both shapes. Confirmed against live
     * VRM data across all six sites (2026-12-19).
     *
     * @param array<int,mixed>|null $rows Series rows from VRM stats
     */
    private static function lastRowPrimaryValue($rows): ?float
    {
        if (!is_array($rows) || $rows === []) {
            return null;
        }
        $last = $rows[count($rows) - 1];
        if (!is_array($last) || count($last) < 2) {
            return null;
        }
        $v = $last[1] ?? null;
        if (!is_numeric($v)) {
            return null;
        }
        $f = (float) $v;
        // Same non-finite defense as the ring: a value like 1e400 parses as
        // numeric but casts to float INF, which is not json_encode-able and
        // would fail the whole cache write. Non-finite is no data.
        if (!is_finite($f)) {
            return null;
        }
        return $f;
    }

    /**
     * Floor a Unix timestamp to the stats bucket grid. Query windows use this so every
     * bucket ts a run can produce is grid-aligned regardless of when the worker runs.
     *
     * @param int $timestamp Unix seconds
     * @return int Aligned Unix seconds, less than or equal to the input
     */
    public static function alignToBucketGrid(int $timestamp): int
    {
        return (int) (floor($timestamp / self::STATS_BUCKET_GRID_SECONDS) * self::STATS_BUCKET_GRID_SECONDS);
    }

    /**
     * Normalize one 15-minute stats response's records into ring history buckets.
     *
     * Observed VRM row shapes: `[ts_ms, avg, min, max]` (four elements) and `[ts_ms, value]`
     * (two elements, value is avg, no min/max). The four-element order is empirical: real
     * rows satisfy min <= avg <= max only in this arrangement (e.g. a sag bucket reading
     * [ts, 24.50375, 9.81, 26.63]), confirmed against live data 2026-12-19.
     * Series may be `false` on sites without that hardware; those fields stay null.
     *
     * Bucket ts is floored to the stats grid, so rows from different attributes merge on
     * the same key. Attributes with fewer rows simply leave their field null; a bucket is
     * never zero-filled. Unexpected row lengths other than four are treated as
     * single-value rows; malformed rows are skipped.
     *
     * @param array<string,mixed> $records records.* from the 15-minute stats response
     * @param int $windowStart Unix seconds of the query start (inclusive)
     * @param int $windowEnd Unix seconds of the query end (inclusive)
     * @return array<int,array<string,mixed>> Buckets sorted by ts ascending, each with keys
     *         ts, bv, bs, bp, pvp, pc, pb, consumption, solar_yield, relay; every attribute
     *         field is {avg, min, max} (floats or nulls) or null when the attribute reported
     *         nothing in that window. Rows whose timestamp is non-finite or outside
     *         [$windowStart, $windowEnd] are rejected before casting and flooring.
     */
    public static function normalizeHistoryBuckets(array $records, int $windowStart, int $windowEnd): array
    {
        /** @var array<int,array<string,array{avg: float|null, min: float|null, max: float|null, count: int}>> $byTs */
        $byTs = [];

        foreach (self::HISTORY_ATTRIBUTE_FIELDS as $attr => $field) {
            $rows = $records[$attr] ?? null;
            if (!is_array($rows)) {
                // Absent or false series: field stays null everywhere.
                continue;
            }

            // Pc and Pb arrive in kW; the ring stores watts like the canonical snapshot.
            $convertKw = $field === 'pc' || $field === 'pb';

            foreach ($rows as $row) {
                if (!is_array($row) || count($row) < 2) {
                    continue;
                }
                if (!isset($row[0]) || !is_numeric($row[0])) {
                    continue;
                }

                $tsSeconds = (float) $row[0] / 1000;
                // A numeric timestamp can still be nonsense: 1e21 ms parses
                // fine but lands a bucket eons past the requested window, and
                // a value that overflows float becomes INF. Reject non-finite
                // or out-of-window rows before the cast and floor, so no
                // phantom bucket reaches the ring.
                if (!is_finite($tsSeconds) || $tsSeconds < $windowStart || $tsSeconds > $windowEnd) {
                    continue;
                }

                $ts = self::alignToBucketGrid((int) $tsSeconds);
                $avg = self::historyRowValue($row[1], $convertKw);
                // Only the documented four-element shape carries min/max at
                // positions 2 and 3. Every other length (two, three, five, ...)
                // is a single-value row: avg at index 1, no min/max.
                $min = count($row) === 4 ? self::historyRowValue($row[2], $convertKw) : null;
                $max = count($row) === 4 ? self::historyRowValue($row[3], $convertKw) : null;

                // A row that reported nothing numeric is no data for this field,
                // same as an absent series. Never fabricate or zero-fill.
                if ($avg === null && $min === null && $max === null) {
                    continue;
                }

                // count tracks how many avg samples are merged into this field so
                // duplicate rows weight their averages by sample count. A row with
                // a null avg contributes no sample to the average.
                $incoming = ['avg' => $avg, 'min' => $min, 'max' => $max, 'count' => $avg !== null ? 1 : 0];
                $byTs[$ts][$field] = self::mergeHistoryBucketStats(
                    $byTs[$ts][$field] ?? null,
                    $incoming
                );
            }
        }

        if ($byTs === []) {
            return [];
        }

        ksort($byTs, SORT_NUMERIC);

        $fieldOrder = array_values(self::HISTORY_ATTRIBUTE_FIELDS);
        $buckets = [];
        foreach ($byTs as $ts => $fields) {
            $bucket = ['ts' => $ts];
            foreach ($fieldOrder as $field) {
                $stats = $fields[$field] ?? null;
                // Strip the internal sample count; the ring stores {avg, min, max} only.
                $bucket[$field] = $stats === null ? null : [
                    'avg' => $stats['avg'],
                    'min' => $stats['min'],
                    'max' => $stats['max'],
                ];
            }
            $buckets[] = $bucket;
        }

        return $buckets;
    }

    /**
     * One numeric stat from a row element. JSON `false`, null, and non-numeric values are
     * null; kW values convert to watts when the attribute arrives in kW.
     *
     * @param mixed $v Raw row element
     * @param bool $convertKw True when the attribute arrives in kW and the ring stores watts
     * @return float|null
     */
    private static function historyRowValue($v, bool $convertKw): ?float
    {
        if ($v === false || $v === null || !is_numeric($v)) {
            return null;
        }
        $f = (float) $v;
        // A value like 1e400 parses as numeric but casts to float INF. INF is
        // not json_encode-able, so one malformed row would fail the whole ring
        // write. Treat non-finite as no data, never zero-fill.
        if (!is_finite($f)) {
            return null;
        }
        $w = $convertKw ? $f * self::KW_TO_W : $f;
        // The kW-to-W multiply can push a near-max finite input to INF.
        return is_finite($w) ? $w : null;
    }

    /**
     * Merge a new row's stats into an existing bucket field's stats.
     *
     * Grid-aligned queries return at most one row per bucket, so this merge only fires on
     * unexpected duplicate rows: min takes the lower value, max the higher, avg is the
     * sample-count-weighted mean so every sample counts equally. A merged average is never
     * allowed to double-weight an earlier collapse. Nulls never overwrite values.
     *
     * @param array{avg: float|null, min: float|null, max: float|null, count: int}|null $existing
     * @param array{avg: float|null, min: float|null, max: float|null, count: int} $incoming
     * @return array{avg: float|null, min: float|null, max: float|null, count: int}
     */
    private static function mergeHistoryBucketStats(?array $existing, array $incoming): array
    {
        if ($existing === null) {
            return $incoming;
        }

        $existingAvg = $existing['avg'];
        $existingCount = (int) $existing['count'];
        $incomingAvg = $incoming['avg'];
        $incomingCount = (int) $incoming['count'];

        if ($incomingAvg === null) {
            // This row reported no average; it still feeds min/max but adds no
            // average sample, so the existing average and count stand.
            $newAvg = $existingAvg;
            $newCount = $existingCount;
        } elseif ($existingAvg === null) {
            $newAvg = $incomingAvg;
            $newCount = $incomingCount;
        } else {
            // Weighted mean: each sample carries equal weight regardless of the
            // order rows arrived. (10 + 20) / 2 = 15 then (15 + 30) / 2 = 22.5 is
            // wrong; (10*1 + 20*1 + 30*1) / 3 = 20 is right.
            $totalCount = $existingCount + $incomingCount;
            $weighted = ($existingAvg * $existingCount + $incomingAvg * $incomingCount) / $totalCount;
            // Two near-max finite averages can overflow to INF; that is no data.
            $newAvg = is_finite($weighted) ? $weighted : null;
            $newCount = $newAvg === null ? 0 : $totalCount;
        }

        return [
            'avg' => $newAvg,
            'min' => self::lowerOptionalFloat($existing['min'], $incoming['min']),
            'max' => self::higherOptionalFloat($existing['max'], $incoming['max']),
            'count' => $newCount,
        ];
    }

    /**
     * Lower of the non-null inputs, or null when both are null.
     */
    private static function lowerOptionalFloat(?float $a, ?float $b): ?float
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }
        return min($a, $b);
    }

    /**
     * Higher of the non-null inputs, or null when both are null.
     */
    private static function higherOptionalFloat(?float $a, ?float $b): ?float
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }
        return max($a, $b);
    }

    /**
     * Convert solar power attributes (Pc, Pb) from kW to watts.
     *
     * @param float|null $kw Value from VRM stats for Pc or Pb (kW)
     * @return float|null Watts, or null when unknown
     */
    private static function solarKwToWatts(?float $kw): ?float
    {
        if ($kw === null) {
            return null;
        }
        $w = $kw * self::KW_TO_W;
        // The kW-to-W multiply can push a near-max finite input to INF. INF is
        // not json_encode-able and would fail the cache write, so it is no data.
        if (!is_finite($w)) {
            return null;
        }
        return $w;
    }

    /**
     * Sum of Pc and Pb in watts (or Wh after integration). Null inputs count as zero; the result is null when both inputs are null or the sum is non-finite.
     *
     * @param float|null $pcW Solar to loads (W), or integrated Pc contribution (Wh)
     * @param float|null $pbW Solar to battery (W), or integrated Pb contribution (Wh)
     * @return float|null Sum, or null when both inputs are unknown or the sum is non-finite
     */
    private static function sumOptionalWatts(?float $pcW, ?float $pbW): ?float
    {
        if ($pcW === null && $pbW === null) {
            return null;
        }
        $sum = (float) ($pcW ?? 0.0) + (float) ($pbW ?? 0.0);
        // Two near-max finite values can sum to INF, which is not json_encode-able.
        return is_finite($sum) ? $sum : null;
    }

    /**
     * @param array<string,mixed> $records records.* from stats
     */
    private static function maxSampleTimeMs(array $records): ?int
    {
        $max = null;
        foreach (['bs', 'consumption', 'solar_yield', 'Pc', 'Pb'] as $key) {
            if (!isset($records[$key]) || !is_array($records[$key])) {
                continue;
            }
            $rows = $records[$key];
            if ($rows === []) {
                continue;
            }
            $last = $rows[count($rows) - 1];
            if (!is_array($last) || !isset($last[0]) || !is_numeric($last[0])) {
                continue;
            }
            // is_numeric also admits INF and NAN, and PHP casts both to 0, so a
            // non-finite timestamp would zero-fill sample_time_ms and read as
            // real data. Reject non-finite and non-positive values up front, and
            // re-check after the cast so it can never land on a usable 0.
            $tsFloat = (float) $last[0];
            if (!is_finite($tsFloat) || $tsFloat <= 0) {
                continue;
            }
            $t = (int) $tsFloat;
            if ($t <= 0) {
                continue;
            }
            if ($max === null || $t > $max) {
                $max = $t;
            }
        }
        return $max;
    }

    /**
     * True for empty strings and zero-duration TTG displays (hours, minutes, or seconds as zero).
     *
     * @param string|null $s Widget or diagnostics TTG text
     */
    private static function isTtgDisplayUseless(?string $s): bool
    {
        if ($s === null) {
            return true;
        }
        $t = trim($s);
        if ($t === '') {
            return true;
        }
        if ($t === '0' || $t === '0.0') {
            return true;
        }
        if (preg_match('/^\s*0(?:\.0+)?\s*(?:h|hr|hrs|hour|hours)\b/i', $t)) {
            return true;
        }
        if (preg_match('/^\s*0(?:\.0+)?\s*(?:min|m|s|sec|secs|second|seconds)\b/i', $t)) {
            return true;
        }

        return false;
    }

    /**
     * First TTG candidate that is not a placeholder, or null if every candidate is a placeholder.
     *
     * @param array<int,string> $candidates
     */
    private static function pickFirstUsefulTtgDisplay(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (!self::isTtgDisplayUseless($c)) {
                return $c;
            }
        }

        return null;
    }

    /**
     * Voltage (V) and TTG string from BatterySummary `records.data` (meta keys 47/52 and TTG-shaped rows).
     *
     * @param array<string,mixed> $widgetJson Decoded widget response
     * @return array{0: float|null, 1: string|null}
     */
    private static function extractBatterySummaryVoltageAndTtg(array $widgetJson): array
    {
        $data = null;
        if (isset($widgetJson['records']) && is_array($widgetJson['records'])) {
            $rec = $widgetJson['records'];
            if (isset($rec['data']) && is_array($rec['data'])) {
                $data = $rec['data'];
            }
        }
        if ($data === null || $data === []) {
            return [null, null];
        }

        $volts = self::maxBankVoltsFromWidgetDataMap($data);
        $ttg = self::widgetFormattedValue($data, (string) self::META_TTG);
        if (self::isTtgDisplayUseless($ttg)) {
            $ttg = null;
        }

        if ($ttg === null) {
            foreach ($data as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $desc = strtolower((string) ($entry['description'] ?? ''));
                $codeName = strtolower((string) ($entry['codeName'] ?? ''));
                if (
                    str_contains($desc, 'ttg')
                    || str_contains($desc, 'time to go')
                    || str_contains($codeName, 'ttg')
                ) {
                    $cand = self::widgetEntryDisplayString($entry);
                    if ($cand !== null && !self::isTtgDisplayUseless($cand)) {
                        $ttg = $cand;
                        break;
                    }
                }
            }
        }

        if (self::isTtgDisplayUseless($ttg)) {
            $ttg = null;
        }

        return [$volts, $ttg];
    }

    /**
     * Maximum voltage among candidate widget rows (multiple voltage metas can appear in one BatterySummary).
     *
     * @param array<string,mixed> $data records.data map
     */
    private static function maxBankVoltsFromWidgetDataMap(array $data): ?float
    {
        $candidates = [];
        $metaV = (string) self::META_VOLTAGE;
        foreach ($data as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $desc = strtolower((string) ($entry['description'] ?? ''));
            $codeName = strtolower((string) ($entry['codeName'] ?? ''));
            if (
                str_contains($desc, 'time to go')
                || str_contains($desc, 'ttg')
                || str_contains($codeName, 'ttg')
            ) {
                continue;
            }
            $unit = strtolower((string) ($entry['unit'] ?? ''));
            $hay = $desc . ' ' . $codeName;
            $fvRaw = $entry['formattedValue'] ?? null;
            $fvStr = is_string($fvRaw) ? $fvRaw : '';
            $looksLikeVolts = $fvStr !== '' && preg_match('/\s*V\b/i', $fvStr);
            $isMetaVoltageKey = (string) $key === $metaV;
            if ($unit !== 'v' && !str_contains($hay, 'voltage') && !$looksLikeVolts && !$isMetaVoltageKey) {
                continue;
            }
            $v = $entry['value'] ?? null;
            if (is_numeric($v)) {
                $candidates[] = (float) $v;
                continue;
            }
            if ($fvStr !== '' && preg_match('/([\d.]+)\s*V\b/i', $fvStr, $m)) {
                $candidates[] = (float) $m[1];
            }
        }
        if ($candidates === []) {
            return null;
        }
        // Drop non-finite candidates: a malformed widget reading (1e400 casts to
        // INF) is not json_encode-able and would fail the cache write.
        $finite = array_filter($candidates, 'is_finite');
        return $finite === [] ? null : max($finite);
    }

    /**
     * Battery voltage and time-to-go from GET /installations/{id}/diagnostics (attribute `code`, e.g. bv).
     *
     * @param array<string,mixed> $diagJson Decoded diagnostics response
     * @return array{0: float|null, 1: string|null}
     */
    private static function extractDiagnosticsVoltageAndTtg(array $diagJson): array
    {
        $rows = self::diagnosticsRowsList($diagJson);
        $vCandidates = [];
        $ttgCandidates = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = strtolower((string) ($row['code'] ?? ''));
            $name = strtolower((string) ($row['name'] ?? $row['description'] ?? ''));

            if ($code === 'bv' || str_contains($name, 'battery voltage')) {
                $v = self::diagnosticsNumericFromRow($row);
                if ($v !== null) {
                    $vCandidates[] = $v;
                }
            }
            if (
                $code === 'ttg'
                || str_contains($code, 'ttg')
                || str_contains($name, 'time to go')
                || str_contains($name, 'time-to-go')
            ) {
                $parsed = self::diagnosticsDisplayFromRow($row);
                if ($parsed !== null && $parsed !== '') {
                    $ttgCandidates[] = $parsed;
                }
            }
        }
        $volts = $vCandidates === [] ? null : max($vCandidates);
        $ttg = self::pickFirstUsefulTtgDisplay($ttgCandidates);

        return [$volts, $ttg];
    }

    /**
     * Flatten diagnostics `records` into rows (list or `records.data` map/list).
     *
     * @param array<string,mixed> $diagJson
     * @return array<int,array<string,mixed>>
     */
    private static function diagnosticsRowsList(array $diagJson): array
    {
        if (!isset($diagJson['records']) || !is_array($diagJson['records'])) {
            return [];
        }
        $rec = $diagJson['records'];
        $data = isset($rec['data']) && is_array($rec['data']) ? $rec['data'] : $rec;
        $keys = array_keys($data);
        $isList = $keys === range(0, count($data) - 1);
        if ($isList) {
            $out = [];
            foreach ($data as $item) {
                if (is_array($item)) {
                    $out[] = $item;
                }
            }
            return $out;
        }
        $out = [];
        foreach ($data as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function diagnosticsNumericFromRow(array $row): ?float
    {
        foreach (['rawValue', 'value'] as $k) {
            if (isset($row[$k]) && is_numeric($row[$k])) {
                $f = (float) $row[$k];
                // Non-finite is no data: 1e400 parses numeric but casts to INF,
                // which is not json_encode-able and would fail the cache write.
                // A non-finite candidate does not end the search, though: a finite
                // sibling (value, then formattedValue) may still carry the reading.
                if (is_finite($f)) {
                    return $f;
                }
            }
        }
        $fv = $row['formattedValue'] ?? null;
        if (is_string($fv) && $fv !== '' && preg_match('/([\d.]+)/', $fv, $m)) {
            $f = (float) $m[1];
            return is_finite($f) ? $f : null;
        }
        return null;
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function diagnosticsDisplayFromRow(array $row): ?string
    {
        $fv = $row['formattedValue'] ?? null;
        if (is_string($fv) && $fv !== '') {
            return $fv;
        }
        $n = self::diagnosticsNumericFromRow($row);
        return $n !== null ? (string) $n : null;
    }

    /**
     * @param array<string,mixed> $entry Single widget data row
     */
    private static function widgetEntryDisplayString(array $entry): ?string
    {
        $fv = $entry['formattedValue'] ?? null;
        if (is_string($fv) && $fv !== '') {
            return $fv;
        }
        $v = $entry['value'] ?? null;
        if (is_numeric($v)) {
            // Non-finite is no data here too: 1e400 would stringify to "INF".
            return is_finite((float) $v) ? (string) $v : null;
        }
        return null;
    }

    /**
     * @param array<string,mixed> $data Widget records.data map
     */
    private static function widgetNumericValue(array $data, string $key): ?float
    {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return null;
        }
        $v = $data[$key]['value'] ?? null;
        if (!is_numeric($v)) {
            return null;
        }
        return (float) $v;
    }

    /**
     * @param array<string,mixed> $data Widget records.data map
     */
    private static function widgetFormattedValue(array $data, string $key): ?string
    {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return null;
        }
        $fv = $data[$key]['formattedValue'] ?? null;
        if (is_string($fv) && $fv !== '') {
            return $fv;
        }
        $v = $data[$key]['value'] ?? null;
        if (is_numeric($v)) {
            // Non-finite is no data here too: 1e400 would stringify to "INF".
            return is_finite((float) $v) ? (string) $v : null;
        }
        return null;
    }

    private static function buildStatsUrl(int $installationId, int $start, int $end, string $interval): string
    {
        $base = self::API_BASE . '/installations/' . $installationId . '/stats';
        $parts = [
            'type' => 'custom',
            'interval' => $interval,
            'start' => (string) $start,
            'end' => (string) $end,
        ];
        $q = http_build_query($parts, '', '&', PHP_QUERY_RFC3986);
        foreach (array_keys(self::HISTORY_ATTRIBUTE_FIELDS) as $code) {
            $q .= '&attributeCodes%5B%5D=' . rawurlencode($code);
        }
        return $base . '?' . $q;
    }

    /**
     * Daily aggregate energy totals for the UTC calendar day (units vary; normalized to Wh on extract).
     */
    private static function buildOverallstatsUrl(int $installationId): string
    {
        $base = self::API_BASE . '/installations/' . $installationId . '/overallstats';
        $q = http_build_query(['type' => 'custom'], '', '&', PHP_QUERY_RFC3986);
        foreach (['solar_yield', 'consumption', 'Pc', 'Pb'] as $code) {
            $q .= '&attributeCodes%5B%5D=' . rawurlencode($code);
        }
        return $base . '?' . $q;
    }

    /**
     * Installation diagnostics (attribute rows; battery voltage `bv`, time-to-go `ttg` when present).
     */
    private static function buildDiagnosticsUrl(int $installationId): string
    {
        $base = self::API_BASE . '/installations/' . $installationId . '/diagnostics';
        return $base . '?' . http_build_query(['count' => '500'], '', '&', PHP_QUERY_RFC3986);
    }
}
