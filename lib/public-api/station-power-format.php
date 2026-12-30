<?php
/**
 * Public API Station Power Formatting
 *
 * Shapes the rolling station-power history ring (lib/station-power/history.php)
 * into public API observations. The ring stores buckets keyed by grid-aligned
 * timestamp; each bucket holds one stat block ({avg, min, max} or null) per
 * field. These helpers decide what crosses the public boundary.
 *
 * Rules encoded here:
 * - The ring's internal `count` key is never emitted; only avg/min/max are.
 * - state_of_charge publishes the resolved SOC block when the ring carries
 *   one (a configured site's `soc` key), and falls back to the raw `bs`
 *   series otherwise. The internal `soc_source` decision never crosses.
 * - Non-finite stat values become null; gaps stay gaps, never zero-filled.
 * - Vendor-specific extras (VRM's pc/pb/relay) overflow into a per-bucket
 *   `vendor.vrm` sub-object; the standard field set stays provider-neutral.
 * - The window filter is inclusive at both ends: with the default end of
 *   floor(now, 900), the current partial bucket carries that same timestamp
 *   and must survive the cut.
 */

/** Bucket grid the ring is aligned to (15 minutes), in seconds. */
const STATION_POWER_BUCKET_GRID_SECONDS = 900;

/**
 * Ring keys that belong to a provider's vendor overflow rather than the
 * standard public field set. Mirrors VrmStationPowerProvider's history
 * field map. Unknown or null providers expose standard fields only.
 */
const STATION_POWER_VENDOR_FIELDS = [
    'vrm' => ['pc', 'pb', 'relay'],
];

/**
 * Whether a stat value is a usable finite number
 *
 * Numeric strings count; NaN, INF, null, and everything else do not.
 *
 * @param mixed $value Raw value from the ring
 * @return bool
 */
function stationPowerStatIsFinite(mixed $value): bool
{
    return is_numeric($value) && is_finite((float) $value);
}

/**
 * Format one ring stat block ({avg, min, max}) for the public API
 *
 * Emits avg/min/max only: the ring's internal `count` never crosses the
 * boundary. Non-finite values become null. A missing or non-array block
 * (corrupt ring entry) yields all-null fields, never zeros.
 *
 * @param mixed $stat Ring stat block for one field
 * @return array{avg: float|int|null, min: float|int|null, max: float|int|null}
 */
function formatStationPowerStatForApi(mixed $stat): array
{
    $block = is_array($stat) ? $stat : [];

    return [
        'avg' => stationPowerStatIsFinite($block['avg'] ?? null) ? $block['avg'] + 0 : null,
        'min' => stationPowerStatIsFinite($block['min'] ?? null) ? $block['min'] + 0 : null,
        'max' => stationPowerStatIsFinite($block['max'] ?? null) ? $block['max'] + 0 : null,
    ];
}

/**
 * Format one ring bucket for the public API
 *
 * Maps ring field keys to standard public field names and moves the
 * provider's vendor extras into `vendor.<provider>`. The `vendor` key
 * appears on a bucket only when at least one vendor ring field holds a
 * real stat block; when it appears it carries all vendor fields (null when
 * that field had no data), same all-or-nothing-at-field-level treatment as
 * the standard fields.
 *
 * @param array $bucket Ring bucket record (has a numeric 'ts')
 * @param string|null $provider Ring provider name (e.g. 'vrm'), null when unknown
 * @return array<string, mixed>
 */
function formatStationPowerBucketForApi(array $bucket, ?string $provider): array
{
    $vendorKeys = ($provider !== null && isset(STATION_POWER_VENDOR_FIELDS[$provider]))
        ? STATION_POWER_VENDOR_FIELDS[$provider]
        : [];

    $vendorStats = [];
    $hasVendorStats = false;
    foreach ($vendorKeys as $key) {
        $stats = $bucket[$key] ?? null;
        if (is_array($stats)) {
            $hasVendorStats = true;
        }
        $vendorStats[$key] = formatStationPowerStatForApi($stats);
    }

    // state_of_charge publishes the resolved SOC block when the ring carries
    // one. Configured sites always write a soc key, even when a bucket fails
    // closed (soc null), so the presence of the key, not its value, marks a
    // resolved bucket. Unconfigured sites write no soc key and keep the raw bs
    // series, the pre-resolution behavior.
    $socBlock = array_key_exists('soc', $bucket) ? $bucket['soc'] : ($bucket['bs'] ?? null);

    $formatted = [
        'ts' => (int) ($bucket['ts'] ?? 0),
        'voltage' => formatStationPowerStatForApi($bucket['bv'] ?? null),
        'state_of_charge' => formatStationPowerStatForApi($socBlock),
        'battery_power' => formatStationPowerStatForApi($bucket['bp'] ?? null),
        'solar_power' => formatStationPowerStatForApi($bucket['pvp'] ?? null),
        'solar_generation' => formatStationPowerStatForApi($bucket['solar_yield'] ?? null),
        'load_power' => formatStationPowerStatForApi($bucket['consumption'] ?? null),
    ];

    if ($hasVendorStats && $provider !== null) {
        $formatted['vendor'] = [$provider => $vendorStats];
    }

    return $formatted;
}

/**
 * Format a ring's buckets for the public API over a window
 *
 * Returns only buckets that exist in the ring (no zero-fill, no
 * interpolation), ascending by ts. Buckets with a missing or
 * non-numeric 'ts' fall back to their map key. Malformed bucket records
 * (non-array values) are skipped.
 *
 * @param array $ring Loaded ring from loadStationPowerHistory()
 * @param int $start Inclusive window start (unix seconds)
 * @param int $end Inclusive window end (unix seconds)
 * @return array Formatted observations
 */
function formatStationPowerObservationsForApi(array $ring, int $start, int $end): array
{
    $provider = isset($ring['provider']) && is_string($ring['provider'])
        ? $ring['provider']
        : null;

    $observations = [];
    foreach ($ring['buckets'] ?? [] as $key => $bucket) {
        if (!is_array($bucket)) {
            continue;
        }
        if (!isset($bucket['ts']) || !is_numeric($bucket['ts'])) {
            $bucket['ts'] = $key;
        }

        $ts = (int) $bucket['ts'];
        if ($ts < $start || $ts > $end) {
            continue;
        }

        $observations[] = formatStationPowerBucketForApi($bucket, $provider);
    }

    usort($observations, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

    return $observations;
}

/**
 * Resolve and validate a station-power history window
 *
 * Defaults: end at the current 15-minute bucket start, start one retention
 * period back. Explicit bounds are aligned to the bucket grid (start
 * floored, end ceiled). Both bounds are compared before alignment, so a
 * window that only crosses after alignment is rejected.
 *
 * No range cap: retention bounds the data, and the ring itself is pruned
 * to the retention window on write.
 *
 * @param int|string|null $startRaw Raw start query parameter (null or '' = default)
 * @param int|string|null $endRaw Raw end query parameter (null or '' = default)
 * @param int $retentionHours Retention window in hours for the default start
 * @param int $now Current unix timestamp
 * @return array{ok: true, start: int, end: int}|array{ok: false, error: string}
 */
function resolveStationPowerWindow($startRaw, $endRaw, int $retentionHours, int $now): array
{
    $grid = STATION_POWER_BUCKET_GRID_SECONDS;

    // Omitted means null or empty string; anything else must be a positive
    // integer. Floats, exponents, and signed values are rejected rather than
    // silently truncated: '1e3' as (int) is 1, not 1000.
    $isPositiveIntegerInput = static function ($raw): bool {
        if (is_int($raw)) {
            return $raw > 0;
        }
        return is_string($raw) && preg_match('/^\d+$/', $raw) === 1 && (int) $raw > 0;
    };

    $hasStart = $startRaw !== null && $startRaw !== '';
    $hasEnd = $endRaw !== null && $endRaw !== '';

    if ($hasStart && !$isPositiveIntegerInput($startRaw)) {
        return ['ok' => false, 'error' => 'start must be a positive integer timestamp'];
    }
    if ($hasEnd && !$isPositiveIntegerInput($endRaw)) {
        return ['ok' => false, 'error' => 'end must be a positive integer timestamp'];
    }

    // Resolve defaults before comparing, so a one-sided window compares
    // against the derived bound instead of a null.
    $resolvedEnd = $hasEnd ? (int) $endRaw : (int) floor($now / $grid) * $grid;
    $resolvedStart = $hasStart ? (int) $startRaw : $resolvedEnd - ($retentionHours * 3600);

    if ($resolvedEnd <= $resolvedStart) {
        return ['ok' => false, 'error' => 'end must be after start'];
    }

    $start = (int) floor($resolvedStart / $grid) * $grid;
    $end = (int) ceil($resolvedEnd / $grid) * $grid;

    return ['ok' => true, 'start' => $start, 'end' => $end];
}
