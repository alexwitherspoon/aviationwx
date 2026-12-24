<?php

/**
 * Runway Geometry Loading and Processing
 *
 * Loads runway data from FAA (US) and OurAirports (worldwide), preferring FAA when both exist.
 * Transforms lat/lon endpoints to normalized segments for wind visualization.
 * Active runways only; combines both sources in APCu cache.
 */

require_once __DIR__ . '/airport-ourairports.php';
require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/cache-paths.php';
require_once __DIR__ . '/heading-conversion.php';
require_once __DIR__ . '/runway-end-ident.php';

/** APCu key prefix for runway segments per airport */
const RUNWAYS_APCU_PREFIX = 'aviationwx_runways_';

/** APCu key for runways cache file mtime (invalidates per-airport cache when file updates) */
const RUNWAYS_APCU_MTIME_KEY = 'aviationwx_runways_file_mtime';

/**
 * Check if runway segments are in true north (geographic) vs magnetic north
 *
 * Lat/lon runways (manual or FAA/OurAirports) use geographic bearing = true north.
 * Heading-based runways (heading_1/heading_2) use runway numbers = magnetic north.
 * Declination is only applied to convert true → magnetic for display.
 *
 * @param array $airport Airport config with runways (optional)
 * @return bool True if segments are in true north (need declination conversion)
 */
function runwaysSegmentsAreInTrueNorth(array $airport): bool {
    if (empty($airport['runways']) || !is_array($airport['runways'])) {
        return true; // Programmatic/FAA/OurAirports from lat/lon = true north
    }
    return isManualRunwaysLatLonFormat($airport['runways']);
}

/**
 * Rotate runway segments from true north to magnetic north for display
 *
 * Segments flagged `magnetic` are already in the magnetic frame and skip
 * rotation; rotating them would apply declination twice and skew the line.
 *
 * @param array $segments Segments with start/end [x,y]
 * @param float $declination Declination (positive=East)
 * @return array Rotated segments
 */
function rotateRunwaySegmentsToMagnetic(array $segments, float $declination): array {
    if ($declination === 0.0) {
        return $segments;
    }
    $rotated = [];
    foreach ($segments as $seg) {
        if (!empty($seg['magnetic'])) {
            $rotated[] = $seg;
            continue;
        }
        $s = $seg['start'] ?? [0, 0];
        $e = $seg['end'] ?? [0, 0];
        $rs = rotatePointTrueToMagnetic((float) $s[0], (float) $s[1], $declination);
        $re = rotatePointTrueToMagnetic((float) $e[0], (float) $e[1], $declination);
        $out = array_merge($seg, [
            'start' => [$rs['x'], $rs['y']],
            'end' => [$re['x'], $re['y']],
        ]);
        if (isset($seg['curve_points']) && is_array($seg['curve_points'])) {
            $curve = [];
            foreach ($seg['curve_points'] as $point) {
                $rotatedPoint = rotatePointTrueToMagnetic(
                    (float) $point[0],
                    (float) $point[1],
                    $declination
                );
                $curve[] = [$rotatedPoint['x'], $rotatedPoint['y']];
            }
            $out['curve_points'] = $curve;
        }
        $rotated[] = $out;
    }
    return $rotated;
}

/**
 * Get runway segments for an airport (unified format for frontend)
 *
 * Returns array of segments: [{ start: [x,y], end: [x,y], le_ident, he_ident, source, magnetic?, synthesized? }, ...]
 * Coordinates are normalized -1..1, centered on the runway endpoint centroid, North = +y.
 * Segments in true north are rotated to magnetic for display (compass alignment).
 *
 * @param string $airportId Airport identifier (e.g. kspb, cyav)
 * @param array $airport Airport config with lat, lon, runways (optional manual override)
 * @return array<string, mixed>|null Segments array or null if none available
 */
function getRunwaySegmentsForAirport(string $airportId, array $airport): ?array {
    $airportId = strtolower($airportId);

    // Manual override: use config runways, convert to segments
    if (!empty($airport['runways']) && is_array($airport['runways'])) {
        if (isManualRunwaysLatLonFormat($airport['runways'])) {
            $segments = manualRunwaysLatLonToSegments($airport['runways'], $airport);
        } else {
            $segments = manualRunwaysToSegments($airport['runways']);
        }
        return rotateSegmentsIfTrueNorth(centerRunwaySegments($segments), $airport);
    }

    // Fused derived segments (water strips, off-grid pairs) join the geometry
    // segments when the artifact is fresh. A stale or missing artifact leaves
    // this path exactly as before, and the manual override above it is
    // untouched either way.
    require_once __DIR__ . '/runway-fusion.php';
    // The embed and widget pages can render the compass without having loaded
    // config. Ensure the parsed-digest global exists so the freshness gate
    // can digest-check; otherwise a same-mtime config change would go unseen.
    // A successful loadConfig() sets the digest, so later renders short-circuit
    // on the first condition. When no config exists the digest never lands, so
    // a separate flag caps this at one attempt per request instead of one per
    // compass render (#467).
    if (($GLOBALS['AVIATIONWX_CONFIG_PARSED_SHA'] ?? null) === null
        && empty($GLOBALS['AVIATIONWX_RUNWAYS_CONFIG_LOAD_ATTEMPTED'])) {
        $GLOBALS['AVIATIONWX_RUNWAYS_CONFIG_LOAD_ATTEMPTED'] = true;
        require_once __DIR__ . '/config.php';
        loadConfig();
    }
    $fusedEntry = runwayFusionEntryForAirport($airportId, $GLOBALS['AVIATIONWX_CONFIG_PARSED_SHA'] ?? null);
    $fusedSegments = (is_array($fusedEntry) && is_array($fusedEntry['segments'] ?? null) && $fusedEntry['segments'] !== [])
        ? $fusedEntry['segments']
        : null;

    // Programmatic: check APCu, then file cache (invalidate APCu when file is newer)
    $apcuKey = RUNWAYS_APCU_PREFIX . $airportId;
    $cachePath = CACHE_RUNWAYS_DATA_FILE;
    $fileMtime = file_exists($cachePath) ? filemtime($cachePath) : 0;

    // The APCu entry is geometry-only; serve it only when no fused derived
    // segment needs merging in (its freshness is tracked separately).
    if ($fusedSegments === null && function_exists('apcu_fetch')) {
        $storedMtime = @apcu_fetch(RUNWAYS_APCU_MTIME_KEY, $mtimeSuccess);
        if ($mtimeSuccess && $fileMtime > 0 && (int) $storedMtime === (int) $fileMtime) {
            $cached = @apcu_fetch($apcuKey, $success);
            if ($success && $cached !== false && is_array($cached)) {
                return rotateSegmentsIfTrueNorth(centerRunwaySegments($cached), $airport);
            }
        }
    }

    $fromCache = true;
    $segments = loadRunwaySegmentsFromFileCache($airportId, $airport);
    if ($segments === null) {
        $fromCache = false;
        if ($fusedSegments !== null) {
            // Fresh fused inventory replaces the closed-world display fallback:
            // it already derives segments for every pair without geometry.
            $segments = $fusedSegments;
        } else {
            $segments = loadRunwaySegmentsFromDisplay($airport, $airportId);
        }
    } elseif ($fusedSegments !== null) {
        $segments = runwayFusionMergeDerivedSegments($segments, $fusedSegments);
    }
    if ($segments === []) {
        return null;
    }

    // Warm APCu when available. The display fallback and the fused merge are
    // not cached here because their sources (NASR, fusion artifact) have
    // freshness the runways-file mtime key does not track.
    if ($fromCache && $fusedSegments === null && function_exists('apcu_store')) {
        @apcu_store($apcuKey, $segments, RUNWAYS_APCU_TTL);
        if ($fileMtime > 0) {
            @apcu_store(RUNWAYS_APCU_MTIME_KEY, $fileMtime, RUNWAYS_APCU_TTL);
        }
    }

    // Merged path: the geometry here is always true north. The manual override
    // above returns early whenever $airport['runways'] is a non-empty array,
    // the only state in which runwaysSegmentsAreInTrueNorth() can report
    // false, so there is nothing left to check and the rotation is
    // unconditional. The fused derived segments are already magnetic. Rotate
    // the geometry into the magnetic frame BEFORE centering so the endpoint
    // centroid is computed in a single frame; centering a mixed-frame array
    // would shift the compass center by the declination and the distance
    // between the geometry and the derived segments.
    // rotateRunwaySegmentsToMagnetic skips magnetic-flagged segments and does
    // not flag the ones it rotates, so the derived segments are left alone,
    // and skipping the final rotation here prevents rotating the merged array
    // twice.
    if ($fusedSegments !== null) {
        require_once __DIR__ . '/config.php';
        $declination = getMagneticDeclination($airport);
        $segments = rotateRunwaySegmentsToMagnetic($segments, $declination);
        return centerRunwaySegments($segments);
    }

    return rotateSegmentsIfTrueNorth(centerRunwaySegments($segments), $airport);
}

/**
 * Rotate segments to magnetic if they are in true north
 *
 * @param array $segments Segments array
 * @param array $airport Airport config for declination
 * @return array Segments (rotated when in true north)
 */
function rotateSegmentsIfTrueNorth(array $segments, array $airport): array {
    if (!runwaysSegmentsAreInTrueNorth($airport)) {
        return $segments;
    }
    require_once __DIR__ . '/config.php';
    $declination = getMagneticDeclination($airport);
    return rotateRunwaySegmentsToMagnetic($segments, $declination);
}

/**
 * Center a runway segment set on the centroid of its endpoints.
 *
 * Segments are projected against the airport reference point upstream, which
 * can sit well off the runway. The compass is centered on the airport, so an
 * off-center runway reads as a broken diagram. Shifting by the endpoint
 * centroid centers the runway system while preserving the relative geometry of
 * multiple runways. The rescale caps the farthest endpoint at the drawing
 * radius; it never scales up, so a runway far from the reference point draws
 * smaller rather than being stretched.
 *
 * @param array<int, array<string, mixed>> $segments Segments with start/end [x,y]
 * @return array<int, array<string, mixed>> Centered segments
 */
function centerRunwaySegments(array $segments): array {
    if ($segments === []) {
        return $segments;
    }

    $sumX = 0.0;
    $sumY = 0.0;
    $count = 0;
    $pointLists = [];
    foreach ($segments as $index => $segment) {
        $points = [];
        foreach (['start', 'end'] as $key) {
            if (isset($segment[$key][0], $segment[$key][1])) {
                $points[] = [$segment[$key][0], $segment[$key][1]];
            }
        }
        if (isset($segment['curve_points']) && is_array($segment['curve_points'])) {
            foreach ($segment['curve_points'] as $curvePoint) {
                if (isset($curvePoint[0], $curvePoint[1])) {
                    $points[] = [$curvePoint[0], $curvePoint[1]];
                }
            }
        }
        $pointLists[$index] = $points;
        foreach ($points as $point) {
            $sumX += (float) $point[0];
            $sumY += (float) $point[1];
            $count++;
        }
    }
    if ($count === 0) {
        return $segments;
    }

    $centerX = $sumX / $count;
    $centerY = $sumY / $count;

    $maxDistance = 0.0;
    foreach ($pointLists as $points) {
        foreach ($points as $point) {
            $x = (float) $point[0] - $centerX;
            $y = (float) $point[1] - $centerY;
            $maxDistance = max($maxDistance, sqrt($x * $x + $y * $y));
        }
    }

    // Cap at the builder's 0.9 radius; centering never scales up.
    $scale = $maxDistance > 0.9 ? 0.9 / $maxDistance : 1.0;

    $centered = [];
    foreach ($segments as $index => $segment) {
        foreach (['start', 'end'] as $key) {
            if (!isset($segment[$key][0], $segment[$key][1])) {
                continue;
            }
            $segment[$key] = [
                ((float) $segment[$key][0] - $centerX) * $scale,
                ((float) $segment[$key][1] - $centerY) * $scale,
            ];
        }
        if (isset($segment['curve_points']) && is_array($segment['curve_points'])) {
            $curve = [];
            foreach ($segment['curve_points'] as $curvePoint) {
                if (!isset($curvePoint[0], $curvePoint[1])) {
                    continue;
                }
                $curve[] = [
                    ((float) $curvePoint[0] - $centerX) * $scale,
                    ((float) $curvePoint[1] - $centerY) * $scale,
                ];
            }
            if ($curve !== []) {
                $segment['curve_points'] = $curve;
            } else {
                unset($segment['curve_points']);
            }
        }
        $centered[$index] = $segment;
    }

    return $centered;
}

/**
 * Build through-center segments from display runways.
 *
 * Some small airports have runway ends in the display data (NASR, OurAirports,
 * or config) but no geometry in the runways cache. A runway line only needs
 * orientation, so draw each pair through the center at its first end's heading.
 * Magnetic headings are flagged so the true-to-magnetic rotation is skipped.
 *
 * @param array<int, array<string, mixed>> $displayRunways Display runways
 * @param string $source Source label for the segment
 * @return array<int, array<string, mixed>> Segments
 */
function synthesizeRunwaySegmentsFromDisplay(array $displayRunways, string $source = 'display'): array
{
    $segments = [];
    foreach ($displayRunways as $runway) {
        if (!is_array($runway) || !empty($runway['is_helipad']) || !empty($runway['closed'])) {
            continue;
        }
        $ends = $runway['ends'] ?? null;
        if (!is_array($ends) || count($ends) < 2) {
            continue;
        }
        $first = is_array($ends[0]) ? $ends[0] : [];
        $second = is_array($ends[1]) ? $ends[1] : [];
        $firstId = trim((string) ($first['end_id'] ?? ''));
        $secondId = trim((string) ($second['end_id'] ?? ''));
        if ($firstId === '' || $secondId === '') {
            continue;
        }

        $magnetic = true;
        if (isset($first['heading_mag']) && is_numeric($first['heading_mag'])) {
            $heading = (float) $first['heading_mag'];
        } elseif (isset($first['true_alignment']) && is_numeric($first['true_alignment'])) {
            // Raw rows can carry true alignment; the display formatter normally
            // converts it to heading_mag before this helper sees it.
            $heading = (float) $first['true_alignment'];
            $magnetic = false;
        } else {
            $parsed = parseRunwayEndIdentMagneticHeading($firstId);
            if ($parsed === null) {
                continue;
            }
            $heading = $parsed;
        }

        $angle = $heading * M_PI / 180;
        $length = 0.9;
        $segment = [
            'start' => [sin($angle) * $length, cos($angle) * $length],
            'end' => [-sin($angle) * $length, -cos($angle) * $length],
            'le_ident' => $firstId,
            'he_ident' => $secondId,
            'ident_at_start' => $secondId,
            'ident_at_end' => $firstId,
            'source' => $source,
            'synthesized' => true,
        ];
        if (!empty($runway['is_water'])) {
            $segment['water'] = true;
        }
        if ($magnetic) {
            $segment['magnetic'] = true;
        }
        $segments[] = $segment;
    }

    return $segments;
}

/**
 * Synthesize segments from display runways when the cache has no geometry.
 *
 * @param array $airport Airport config
 * @param string $airportId Airport identifier
 * @return array<int, array<string, mixed>> Segments, empty when none
 */
function loadRunwaySegmentsFromDisplay(array $airport, string $airportId): array
{
    // Lazy require: runway-display.php requires this file.
    require_once __DIR__ . '/runway-display.php';

    $display = getRunwayDisplayForAirport($airport, $airportId, ['include_notam_closures' => false]);
    if (!is_array($display)) {
        return [];
    }

    $source = is_string($display['runway_source'] ?? null) ? $display['runway_source'] : 'display';

    return synthesizeRunwaySegmentsFromDisplay($display['runways'] ?? [], $source);
}

/**
 * Detect if runways use lat/lon schema (ident-keyed endpoints) vs heading schema
 *
 * @param array $runways Runways array
 * @return bool True if lat/lon format
 */
function isManualRunwaysLatLonFormat(array $runways): bool {
    $first = $runways[0] ?? [];
    if (isset($first['heading_1'], $first['heading_2'])) {
        return false;
    }
    foreach ($first as $key => $val) {
        if ($key === 'name') {
            continue;
        }
        if (is_array($val) && isset($val['lat'], $val['lon'])) {
            return true;
        }
    }
    return false;
}

/**
 * Extract magnetic heading (degrees) from runway ident
 *
 * Runway 35 → 350°, 28L → 280°. Strips L/C/R suffix.
 *
 * @param string $ident Runway end ident (e.g. "35", "28L", "10R")
 * @return int Heading 1-360
 */
function parseIdentHeading(string $ident): int {
    $num = (int) preg_replace('/[LCR]$/i', '', trim($ident));
    if ($num < 1 || $num > 36) {
        return 360;
    }
    return (int) ($num * 10);
}

/**
 * Compute bearing from center to point (degrees 0-360, North=0)
 *
 * @param array $center { lat, lon }
 * @param array $point { lat, lon }
 * @return float Bearing in degrees
 */
function computeBearing(array $center, array $point): float {
    $lat1 = deg2rad((float) ($center['lat'] ?? 0));
    $lon1 = deg2rad((float) ($center['lon'] ?? 0));
    $lat2 = deg2rad((float) ($point['lat'] ?? 0));
    $lon2 = deg2rad((float) ($point['lon'] ?? 0));
    $dLon = $lon2 - $lon1;
    $y = sin($dLon) * cos($lat2);
    $x = cos($lat1) * sin($lat2) - sin($lat1) * cos($lat2) * cos($dLon);
    $bearing = rad2deg(atan2($y, $x));
    $normalized = fmod($bearing + 360, 360);
    return $normalized < 0 ? $normalized + 360 : $normalized;
}

/**
 * Convert manual runway config (lat/lon schema) to segments
 *
 * Uses bearing-based label assignment: each ident placed on the endpoint
 * whose bearing from airport center is closest to that ident's heading.
 * Ensures 35 is always on north end, 17 on south end regardless of schema order.
 *
 * @param array $runways Array of { name, "ident": { lat, lon }, ... }
 * @param array $airport { lat, lon } airport center
 * @return array Array of segments
 */
function manualRunwaysLatLonToSegments(array $runways, array $airport): array {
    $center = [
        'lat' => (float) ($airport['lat'] ?? 0),
        'lon' => (float) ($airport['lon'] ?? 0),
    ];
    $segments = [];
    foreach ($runways as $rw) {
        $endpoints = [];
        foreach ($rw as $key => $val) {
            if ($key === 'name' || !is_array($val)) {
                continue;
            }
            $lat = $val['lat'] ?? null;
            $lon = $val['lon'] ?? null;
            if ($lat !== null && $lon !== null) {
                $endpoints[$key] = ['lat' => (float) $lat, 'lon' => (float) $lon];
            }
        }
        if (count($endpoints) !== 2) {
            continue;
        }
        $idents = array_keys($endpoints);
        $points = array_values($endpoints);
        $bearing0 = computeBearing($center, $points[0]);
        $bearing1 = computeBearing($center, $points[1]);
        $heading0 = parseIdentHeading($idents[0]);
        $heading1 = parseIdentHeading($idents[1]);
        $diff0 = min(abs($bearing0 - $heading0), 360 - abs($bearing0 - $heading0));
        $diff1 = min(abs($bearing0 - $heading1), 360 - abs($bearing0 - $heading1));
        if ($diff0 < $diff1) {
            $identAt0 = $idents[0];
            $identAt1 = $idents[1];
        } else {
            $identAt0 = $idents[1];
            $identAt1 = $idents[0];
        }
        $p0 = $identAt0 === $idents[0] ? $points[0] : $points[1];
        $p1 = $identAt0 === $idents[0] ? $points[1] : $points[0];
        $seg = normalizeLatLonToSegment($center, $p0, $p1, $identAt0, $identAt1);
        $segments[] = $seg;
    }
    return $segments;
}

/**
 * Normalize lat/lon endpoints to -1..1 segment
 *
 * @param array $center Airport center
 * @param array $p0 First endpoint
 * @param array $p1 Second endpoint
 * @param string $ident0 Ident at p0
 * @param string $ident1 Ident at p1
 * @return array Segment { start, end, le_ident, he_ident, source }
 */
function normalizeLatLonToSegment(array $center, array $p0, array $p1, string $ident0, string $ident1): array {
    $latC = (float) ($center['lat'] ?? 0);
    $lonC = (float) ($center['lon'] ?? 0);
    $x0 = (float) ($p0['lon'] ?? 0) - $lonC;
    $y0 = (float) ($p0['lat'] ?? 0) - $latC;
    $x1 = (float) ($p1['lon'] ?? 0) - $lonC;
    $y1 = (float) ($p1['lat'] ?? 0) - $latC;
    // Use Euclidean distance so diagonal runways get same buffer as N-S/E-W
    $d0 = sqrt($x0 * $x0 + $y0 * $y0);
    $d1 = sqrt($x1 * $x1 + $y1 * $y1);
    $max = max($d0, $d1, 0.001);
    $scale = 0.9 / $max;
    return [
        'start' => [$x0 * $scale, $y0 * $scale],
        'end' => [$x1 * $scale, $y1 * $scale],
        'le_ident' => $ident0,
        'he_ident' => $ident1,
        'source' => 'manual',
    ];
}

/**
 * Convert manual runway config (heading-based) to segment format
 *
 * The segment shape mirrors cardinalRunwayToSegment() in
 * scripts/fetch-runways.php; keep the two in sync.
 *
 * @param array $runways Array of { name, heading_1, heading_2 }
 * @return array Array of segments (lines through center)
 */
function manualRunwaysToSegments(array $runways): array {
    $segments = [];
    foreach ($runways as $rw) {
        $h1 = $rw['heading_1'] ?? null;
        $h2 = $rw['heading_2'] ?? null;
        $name = $rw['name'] ?? '';

        if ($h1 === null || $h2 === null) {
            continue;
        }

        $h1 = (int) $h1;
        $h2 = (int) $h2;

        $parts = explode('/', $name);
        $leIdent = $parts[0] ?? '';
        $heIdent = $parts[1] ?? '';

        $angle = ($h1 * M_PI) / 180;
        $length = 0.9;
        // Aviation: 0°=N (+y), 90°=E (+x). start = heading_1 end (e.g. 80°=east), end = heading_2 end (260°=west).
        // Runway numbers are at approach end: 8 at west (end), 26 at east (start).
        $segments[] = [
            'start' => [sin($angle) * $length, cos($angle) * $length],
            'end' => [-sin($angle) * $length, -cos($angle) * $length],
            'le_ident' => trim($leIdent),
            'he_ident' => trim($heIdent),
            'ident_at_start' => trim($heIdent),
            'ident_at_end' => trim($leIdent),
            'source' => 'manual',
        ];
    }
    return $segments;
}

/**
 * Extract runway segments for an airport from parsed cache data
 *
 * @param array $data Parsed runways cache (must have 'airports' key)
 * @param string $airportId Airport identifier
 * @param array $airport Airport config with icao, faa (optional)
 * @return array|null Segments or null if not found
 */
function getRunwaySegmentsFromParsedCache(array $data, string $airportId, array $airport): ?array {
    if (!isset($data['airports']) || !is_array($data['airports'])) {
        return null;
    }
    $airports = $data['airports'];
    $identsToTry = array_filter([
        strtoupper($airportId),
        isset($airport['icao']) ? strtoupper((string) $airport['icao']) : null,
        isset($airport['faa']) ? strtoupper((string) $airport['faa']) : null,
    ]);
    foreach ($identsToTry as $ident) {
        if (isset($airports[$ident]) && !empty($airports[$ident]['segments'])) {
            return $airports[$ident]['segments'];
        }
    }
    return null;
}

/**
 * Load parsed runway cache JSON from disk (live cache or test fixture).
 *
 * @return array<string, mixed>|null
 */
function loadRunwaysCacheDataFromDisk(): ?array
{
    static $memoized = null;
    static $resolved = false;

    if ($resolved) {
        return $memoized;
    }

    $resolved = true;
    $cachePath = CACHE_RUNWAYS_DATA_FILE;
    $fixturePath = dirname(__DIR__) . '/tests/Fixtures/runways_data.json';

    if ((getenv('APP_ENV') === 'testing' || (defined('APP_ENV') && APP_ENV === 'testing'))
        && file_exists($fixturePath)) {
        $cachePath = $fixturePath;
    } elseif (!file_exists($cachePath)) {
        return null;
    }

    $content = @file_get_contents($cachePath);
    if ($content === false) {
        return null;
    }

    $data = json_decode($content, true);
    if (!is_array($data) || !isset($data['airports'])) {
        return null;
    }

    $memoized = $data;

    return $memoized;
}

/**
 * Load runway segments from file cache for an airport
 *
 * @param string $airportId Airport identifier
 * @param array $airport Airport config with lat, lon
 * @return array|null Segments or null if not found
 */
function loadRunwaySegmentsFromFileCache(string $airportId, array $airport): ?array {
    $data = loadRunwaysCacheDataFromDisk();
    if ($data === null) {
        return null;
    }

    return getRunwaySegmentsFromParsedCache($data, $airportId, $airport);
}

/**
 * Warm APCu cache for configured airports
 *
 * Loads the runway cache file once and parses once to avoid memory exhaustion
 * when many airports are configured.
 *
 * @param array $airports Config airports array
 * @return int Number of airports warmed
 */
function warmRunwaysApcuCache(array $airports): int {
    $data = loadRunwaysCacheDataFromDisk();
    if ($data === null) {
        return 0;
    }

    $warmed = 0;
    foreach ($airports as $airportId => $airport) {
        if (!is_array($airport)) {
            continue;
        }
        if (!empty($airport['runways'])) {
            continue;
        }
        $segments = getRunwaySegmentsFromParsedCache($data, strtolower($airportId), $airport);
        if ($segments !== null && function_exists('apcu_store')) {
            $key = RUNWAYS_APCU_PREFIX . strtolower($airportId);
            @apcu_store($key, $segments, RUNWAYS_APCU_TTL);
            $warmed++;
        }
    }
    return $warmed;
}

// Refresh policy (runwaysCacheNeedsRefresh, runwaysMergeWorkerShouldRun) lives in ourairports/refresh.php.
require_once __DIR__ . '/ourairports/refresh.php';

/**
 * Whether an OurAirports surface code represents water (excluded from DA runway selection).
 */
function ourAirportsIsWaterSurface(string $surface): bool
{
    return str_contains(strtoupper(trim($surface)), 'WATER');
}

/**
 * Whether an OurAirports surface code is non-paved for POH grass correction.
 */
function ourAirportsIsNonPavedSurface(string $surface): bool
{
    $surface = strtoupper(trim($surface));
    if ($surface === '') {
        return false;
    }

    foreach (['TURF', 'GRS', 'GRE', 'GVL', 'GRASS', 'GRAVEL', 'GRVL', 'DIRT', 'SOD', 'CLAY', 'EARTH'] as $code) {
        if (str_contains($surface, $code)) {
            return true;
        }
    }

    return false;
}

/**
 * Normalize OurAirports surface text to NASR-style codes for POH lookup.
 */
function ourAirportsNormalizeSurfaceCode(string $surface): string
{
    $surface = strtoupper(trim($surface));
    if ($surface === '' || ourAirportsIsWaterSurface($surface)) {
        return $surface;
    }
    if (ourAirportsIsNonPavedSurface($surface)) {
        return 'TURF';
    }

    return 'ASPH';
}

/**
 * Build a runway id from OurAirports low/high end idents.
 */
function ourAirportsRunwayIdFromIdents(string $leIdent, string $heIdent): string
{
    $leIdent = trim($leIdent);
    $heIdent = trim($heIdent);
    if ($leIdent !== '' && $heIdent !== '') {
        return $leIdent . '/' . $heIdent;
    }
    if ($leIdent !== '') {
        return $leIdent;
    }
    if ($heIdent !== '') {
        return $heIdent;
    }

    return 'unknown';
}

/**
 * Whether an OurAirports runway row is eligible for DA performance scoring.
 *
 * Closed rows are filtered here; ingest retains them for dashboard display.
 * Water surfaces are excluded.
 *
 * @param array $runway Parsed runway with length_ft and surface
 */
function ourAirportsRunwayIsSelectable(array $runway): bool
{
    if (!empty($runway['closed'])) {
        return false;
    }

    $lengthFt = (int) ($runway['length_ft'] ?? 0);
    if ($lengthFt <= 0) {
        return false;
    }

    $surface = (string) ($runway['surface'] ?? '');
    if ($surface !== '' && ourAirportsIsWaterSurface($surface)) {
        return false;
    }

    return true;
}

/**
 * Resolve OurAirports parsed runway rows for a cache airport ident.
 *
 * Tries the ident directly, then a mapped ICAO when FAA LID aliases are known.
 *
 * @param array<string, list<array>> $ourairports Runways keyed by airport ident
 * @param array<string, string> $faaToIcao FAA LID to ICAO mapping
 * @return list<array>|null Parsed OurAirports rows or null when unavailable
 */
function resolveOurAirportsRunwaysForCacheIdent(string $ident, array $ourairports, array $faaToIcao = []): ?array
{
    $candidates = [strtoupper($ident)];
    $icao = $faaToIcao[$candidates[0]] ?? null;
    if (is_string($icao) && $icao !== '' && strtoupper($icao) !== $candidates[0]) {
        $candidates[] = strtoupper($icao);
    }

    foreach ($candidates as $candidate) {
        if (isset($ourairports[$candidate]) && !empty($ourairports[$candidate])) {
            return $ourairports[$candidate];
        }
    }

    return null;
}

function ourAirportsRunwayIsDisplayable(array $runway): bool
{
    $lengthFt = (int) ($runway['length_ft'] ?? 0);
    if ($lengthFt <= 0) {
        return false;
    }

    return true;
}

/**
 * Build display runway records from OurAirports parse rows (includes closed strips).
 *
 * @param list<array> $runways Parsed OurAirports runway rows
 * @return list<array>
 */
function buildOurAirportsDisplayRunways(array $runways): array
{
    $display = [];
    foreach ($runways as $runway) {
        if (!is_array($runway) || !ourAirportsRunwayIsDisplayable($runway)) {
            continue;
        }

        $leIdent = (string) ($runway['le_ident'] ?? '');
        $heIdent = (string) ($runway['he_ident'] ?? '');
        $ends = [];
        if ($leIdent !== '') {
            $leEnd = ['end_id' => $leIdent];
            if (isset($runway['le_heading_degT']) && is_numeric($runway['le_heading_degT'])) {
                $leEnd['true_alignment'] = (int) round((float) $runway['le_heading_degT']);
            }
            $ends[] = $leEnd;
        }
        if ($heIdent !== '') {
            $heEnd = ['end_id' => $heIdent];
            if (isset($runway['he_heading_degT']) && is_numeric($runway['he_heading_degT'])) {
                $heEnd['true_alignment'] = (int) round((float) $runway['he_heading_degT']);
            }
            $ends[] = $heEnd;
        }

        $display[] = [
            'rwy_id' => ourAirportsRunwayIdFromIdents($leIdent, $heIdent),
            'length_ft' => (int) $runway['length_ft'],
            'width_ft' => isset($runway['width_ft']) && is_numeric($runway['width_ft'])
                ? (int) $runway['width_ft']
                : null,
            'surface' => ourAirportsNormalizeSurfaceCode((string) ($runway['surface'] ?? '')),
            'lighted' => !empty($runway['lighted']),
            'closed' => !empty($runway['closed']),
            'ends' => $ends,
            'le_displaced_threshold_ft' => isset($runway['le_displaced_threshold_ft'])
                ? (int) $runway['le_displaced_threshold_ft']
                : 0,
            'he_displaced_threshold_ft' => isset($runway['he_displaced_threshold_ft'])
                ? (int) $runway['he_displaced_threshold_ft']
                : 0,
        ];
    }

    return $display;
}

/**
 * Build NASR-shaped performance runway records from OurAirports parse rows.
 *
 * @param list<array> $runways Parsed OurAirports runway rows
 * @return list<array>
 */
function buildOurAirportsPerformanceRunways(array $runways): array
{
    $performance = [];
    foreach ($runways as $runway) {
        if (!is_array($runway) || !ourAirportsRunwayIsSelectable($runway)) {
            continue;
        }

        $performance[] = [
            'rwy_id' => ourAirportsRunwayIdFromIdents(
                (string) ($runway['le_ident'] ?? ''),
                (string) ($runway['he_ident'] ?? '')
            ),
            'length_ft' => (int) $runway['length_ft'],
            'surface' => ourAirportsNormalizeSurfaceCode((string) ($runway['surface'] ?? '')),
            'ends' => [],
            'le_displaced_threshold_ft' => isset($runway['le_displaced_threshold_ft'])
                ? (int) $runway['le_displaced_threshold_ft']
                : 0,
            'he_displaced_threshold_ft' => isset($runway['he_displaced_threshold_ft'])
                ? (int) $runway['he_displaced_threshold_ft']
                : 0,
        ];
    }

    return $performance;
}

/**
 * Select the longest selectable OurAirports performance runway.
 *
 * @param list<array> $runways Performance runway records
 * @return array|null Selected runway or null when none qualify
 */
function ourAirportsSelectLongestActiveLandRunway(array $runways): ?array
{
    $selected = ourAirportsSelectActiveLandRunwaysForPerformance($runways);
    if ($selected === []) {
        return null;
    }

    return $selected[0];
}

/**
 * Active OurAirports performance runways for DA scoring (longest first).
 *
 * @param list<array> $runways Performance runway records
 * @return list<array> Runways sorted by length descending
 */
function ourAirportsSelectActiveLandRunwaysForPerformance(array $runways): array
{
    $selectable = [];
    foreach ($runways as $runway) {
        if (!is_array($runway) || !ourAirportsRunwayIsSelectable($runway)) {
            continue;
        }
        $selectable[] = $runway;
    }

    if ($selectable === []) {
        return [];
    }

    usort(
        $selectable,
        static fn (array $a, array $b): int => (int) ($b['length_ft'] ?? 0) <=> (int) ($a['length_ft'] ?? 0)
    );

    return $selectable;
}

/**
 * Extract display runways for an airport from parsed runway cache data.
 *
 * @param array $data Parsed runways cache (must have 'airports' key)
 * @param string $airportId Airport identifier
 * @param array $airport Airport config with optional ourairports_ident, icao, faa
 * @return list<array>|null
 */
function getOurAirportsDisplayRunwaysFromParsedCache(array $data, string $airportId, array $airport = []): ?array
{
    if (!isset($data['airports']) || !is_array($data['airports'])) {
        return null;
    }
    $airports = $data['airports'];
    $identsToTry = ourAirportsCacheLookupIdentsForAirport($airportId, $airport);
    foreach ($identsToTry as $ident) {
        if (!isset($airports[$ident]) || !is_array($airports[$ident])) {
            continue;
        }
        $display = $airports[$ident]['display_runways'] ?? null;
        if (is_array($display) && $display !== []) {
            return $display;
        }
        $runways = $airports[$ident]['performance_runways'] ?? null;
        if (is_array($runways) && $runways !== []) {
            return $runways;
        }
    }

    return null;
}

/**
 * Load OurAirports display runways from file cache for an airport.
 *
 * @return list<array>|null
 */
function loadOurAirportsDisplayRunwaysFromFileCache(string $airportId, array $airport): ?array
{
    $data = loadRunwaysCacheDataFromDisk();
    if ($data === null) {
        return null;
    }

    return getOurAirportsDisplayRunwaysFromParsedCache($data, $airportId, $airport);
}

/**
 * Extract performance runways for an airport from parsed runway cache data.
 *
 * @param array $data Parsed runways cache (must have 'airports' key)
 * @param string $airportId Airport identifier
 * @param array $airport Airport config with optional ourairports_ident, icao, faa
 * @return list<array>|null Performance runways or null when not found
 */
function getOurAirportsPerformanceRunwaysFromParsedCache(array $data, string $airportId, array $airport): ?array
{
    if (!isset($data['airports']) || !is_array($data['airports'])) {
        return null;
    }
    $airports = $data['airports'];
    $identsToTry = ourAirportsCacheLookupIdentsForAirport($airportId, $airport);
    foreach ($identsToTry as $ident) {
        if (!isset($airports[$ident]) || !is_array($airports[$ident])) {
            continue;
        }
        $runways = $airports[$ident]['performance_runways'] ?? null;
        if (is_array($runways) && $runways !== []) {
            return $runways;
        }
    }

    return null;
}

/**
 * Load OurAirports performance runways from file cache for an airport.
 *
 * @param string $airportId Airport identifier
 * @param array $airport Airport config
 * @return list<array>|null Performance runways or null when not found
 */
function loadOurAirportsPerformanceRunwaysFromFileCache(string $airportId, array $airport): ?array
{
    $data = loadRunwaysCacheDataFromDisk();
    if ($data === null) {
        return null;
    }

    return getOurAirportsPerformanceRunwaysFromParsedCache($data, $airportId, $airport);
}

/**
 * Active OurAirports performance runways for density altitude scoring.
 *
 * @param string $airportId Airport identifier (config key or ICAO)
 * @param array $airport Airport configuration
 * @return list<array> Runways with per-end displaced thresholds, longest first
 */
function getOurAirportsPerformanceRunwaysForAirport(string $airportId, array $airport): array
{
    $runways = loadOurAirportsPerformanceRunwaysFromFileCache($airportId, $airport);
    if ($runways === null) {
        return [];
    }

    $selected = ourAirportsSelectActiveLandRunwaysForPerformance($runways);
    if ($selected === []) {
        return [];
    }

    return array_map(
        static fn (array $runway): array => ourAirportsPerformanceRunwayForEvaluation($runway),
        $selected
    );
}

/**
 * Build a runway record for POH evaluation from a cached OurAirports performance row.
 *
 * @param array $selected Performance runway from cache
 * @return array Runway with ends for displaced-threshold roll limits
 */
function ourAirportsPerformanceRunwayForEvaluation(array $selected): array
{
    $rwyId = (string) ($selected['rwy_id'] ?? 'ourairports');
    $idents = explode('/', $rwyId, 2);
    $leIdent = $idents[0] ?? '';
    $heIdent = $idents[1] ?? $leIdent;
    $leDisplaced = isset($selected['le_displaced_threshold_ft'])
        ? (int) $selected['le_displaced_threshold_ft']
        : 0;
    $heDisplaced = isset($selected['he_displaced_threshold_ft'])
        ? (int) $selected['he_displaced_threshold_ft']
        : 0;

    $ends = [];
    if ($leIdent !== '') {
        $ends[] = [
            'end_id' => $leIdent,
            'displaced_thr_len' => $leDisplaced,
            'obstruction' => [],
        ];
    }
    if ($heIdent !== '' && $heIdent !== $leIdent) {
        $ends[] = [
            'end_id' => $heIdent,
            'displaced_thr_len' => $heDisplaced,
            'obstruction' => [],
        ];
    }

    return [
        'rwy_id' => $rwyId,
        'length_ft' => (int) ($selected['length_ft'] ?? 0),
        'surface' => (string) ($selected['surface'] ?? 'ASPH'),
        'ends' => $ends,
    ];
}
