<?php
/**
 * Fused runway inventory for configured airports (computed reference artifact).
 *
 * Builds cache/runways/runway_fusion.json from the NASR APT cache, the
 * worldwide runways merge cache, and the airport config. Per configured,
 * enabled airport the artifact stores a union of runway rows:
 *
 *   - manual config (the operator escape hatch), then
 *   - NASR (official US source), then
 *   - OurAirports (community source, first class)
 *
 * Per-pair precedence: manual config > NASR > OurAirports. Each row keeps the
 * winning source's native row shape, plus the other sources' rows for the
 * same pair, so the read paths can feed the existing display formatter
 * unchanged.
 * Pairs without geometry in the merge cache get a derived through-center
 * segment (ident bearing, water flag, magnetic frame) so the compass can read
 * one artifact.
 *
 * Provenance (source, field_sources, effective date) lives in the data layer
 * for operators and health checks; the UI keeps its existing display.
 *
 * Failure policy: per-slice fail-open (a missing NASR cache builds without
 * official rows), fail-closed publish (zero airport rows means no write,
 * enforced by the worker).
 */

declare(strict_types=1);

require_once __DIR__ . '/cache-paths.php';
require_once __DIR__ . '/config-runway.php';
require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/nasr/identifiers.php';
require_once __DIR__ . '/nasr/runway-selection.php';
require_once __DIR__ . '/runway-display.php';
require_once __DIR__ . '/runway-end-ident.php';
require_once __DIR__ . '/runways.php';
require_once __DIR__ . '/weather/da-performance-notam-closures.php';

/**
 * Input freshness stamps the artifact is validated against.
 *
 * @param string|null $configPath Resolved airports.json path, or null to omit the config stamp
 * @return array{nasr_apt_mtime: int|null, runways_cache_mtime: int|null, config_sha: string|null, config_mtime: int|null}
 */
function runwayFusionInputStamps(?string $configPath = null): array
{
    clearstatcache();

    $nasrMtime = is_readable(CACHE_NASR_APT_DATA_FILE) ? (int) filemtime(CACHE_NASR_APT_DATA_FILE) : null;
    $runwaysMtime = is_readable(CACHE_RUNWAYS_DATA_FILE) ? (int) filemtime(CACHE_RUNWAYS_DATA_FILE) : null;

    $configSha = null;
    $configMtime = null;
    if ($configPath !== null && $configPath !== '' && is_readable($configPath)) {
        $raw = @file_get_contents($configPath);
        if ($raw !== false) {
            $configSha = hash('sha256', $raw);
        }
        $configMtime = (int) filemtime($configPath);
    }

    return [
        'nasr_apt_mtime' => $nasrMtime,
        'runways_cache_mtime' => $runwaysMtime,
        'config_sha' => $configSha,
        // mtime rides along for the request-path freshness gate, which stats
        // instead of hashing (config changes also trip the sha at rebuild time).
        'config_mtime' => $configMtime,
    ];
}

/**
 * Whether an input stamp matches the config bytes loadConfig() parsed.
 *
 * The worker compares its config stamp against the digest loadConfig()
 * recorded, so a config that changes after the parse cannot publish rows
 * from one generation under another generation's stamp. This also covers
 * a change that reverts before the stamp is read: the recorded digest
 * still names the bytes the rows came from.
 *
 * @param string|null $parsedSha Digest recorded by loadConfig(), null when unavailable
 * @param array<string, int|string|null> $stamps Input stamps read after the parse
 * @return bool True when the recorded config stamp matches the parsed digest
 */
function runwayFusionConfigStampMatchesParsed(?string $parsedSha, array $stamps): bool
{
    return is_string($parsedSha) && $parsedSha !== '' && ($stamps['config_sha'] ?? null) === $parsedSha;
}

/**
 * Whether the worker may publish: no input drifted between the post-load
 * stamp read and the final gate, and the config still holds the bytes
 * loadConfig() parsed.
 *
 * @param array<string, int|string|null> $stamps Post-load input stamps
 * @param array<string, int|string|null> $finalStamps Stamps re-read immediately before publishing
 * @param string|null $parsedSha Digest of the config bytes loadConfig() parsed, null when unavailable
 * @return bool True when no input drifted and the config still matches the parsed bytes
 */
function runwayFusionPublishGatePasses(array $stamps, array $finalStamps, ?string $parsedSha): bool
{
    if (runwayFusionInputDriftKey($stamps, $finalStamps) !== null) {
        return false;
    }

    return runwayFusionConfigStampMatchesParsed($parsedSha, $finalStamps);
}

/**
 * The worker's publish step: re-check input stability and write the artifact.
 *
 * The airport build loop ran against in-memory payloads, so this re-reads
 * the input stamps before writing. An input that moved since the post-load
 * read, or a config that no longer holds the bytes loadConfig() parsed,
 * keeps the existing artifact and reports 1, so the worker exits 0 without
 * logging a write. The re-read and the write are called from one place so a
 * test can flip the config between the post-load read this function is
 * handed and its own final read, and assert the artifact is preserved.
 *
 * @param array<string, array<string, mixed>> $airportsOut Built entries keyed by airport id
 * @param array<string, int|string|null> $stamps Post-load input stamps
 * @param string $configPath Resolved airports.json path
 * @param string|null $parsedSha Digest of the config bytes loadConfig() parsed
 * @param string|null $nasrEffectiveDate Cycle date from the NASR payload
 * @return int 0 published, 1 kept (an input drifted or the config changed), 2 write failure
 */
function runwayFusionWorkerPublishIfStable(
    array $airportsOut,
    array $stamps,
    string $configPath,
    ?string $parsedSha,
    ?string $nasrEffectiveDate
): int
{
    $finalStamps = runwayFusionInputStamps($configPath);
    if (!runwayFusionPublishGatePasses($stamps, $finalStamps, $parsedSha)) {
        aviationwx_log('warning', 'runway_fusion: input changed while building; keeping existing artifact', [
            'changed' => runwayFusionInputDriftKey($stamps, $finalStamps),
            'parsed_sha' => $parsedSha,
            'stamp_sha' => $finalStamps['config_sha'] ?? null,
        ], 'app');
        return 1;
    }

    $payload = [
        'schema_version' => RUNWAY_FUSION_SCHEMA_VERSION,
        'built_at' => time(),
        'inputs' => $stamps,
        'nasr_effective_date' => $nasrEffectiveDate,
        'airports' => $airportsOut,
    ];

    return runwayFusionWriteArtifact($payload) ? 0 : 2;
}

/**
 * First input stamp that changed between two reads, or null when stable.
 *
 * The worker's rows come from a single pass over the config and cache
 * files; publishing stamps taken from a different pass would pair rows
 * from one input generation with the stamp of another, and the freshness
 * gate would serve the mismatch as current.
 *
 * @param array<string, int|string|null> $before Stamps read before the input pass
 * @param array<string, int|string|null> $after Stamps read after it
 * @return string|null Key of the first drifted stamp
 */
function runwayFusionInputDriftKey(array $before, array $after): ?string
{
    foreach (['config_sha', 'config_mtime', 'nasr_apt_mtime', 'runways_cache_mtime'] as $key) {
        if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
            return $key;
        }
    }

    return null;
}

/**
 * Collect every runway end ident observed at an airport across all sources:
 * NASR row ends, OurAirports row ends, merge-cache geometry segments, and
 * manual compass runway names.
 *
 * Used to decide which L/C/R suffixes are real (parallel strips) and which
 * are source-to-source lettering drift on a single strip.
 *
 * @param list<array<string, mixed>> $nasrRows NASR runway rows with rwy_id and ends
 * @param list<array<string, mixed>> $oaRows OurAirports display rows with rwy_id and ends
 * @param list<array<string, mixed>> $geometrySegments Segments with le_ident/he_ident
 * @param list<string> $manualNames Manual compass runway names (e.g. 09/27)
 * @return list<string> Canonical end idents (e.g. 18, 18L, 16W)
 */
function runwayFusionAirportEndIdents(array $nasrRows, array $oaRows, array $geometrySegments, array $manualNames): array
{
    $idends = [];

    $collectEnd = static function (string $ident) use (&$idends): void {
        $trimmed = trim($ident);
        if ($trimmed === '') {
            return;
        }
        $canonical = canonicalizeRunwayEndIdent($trimmed);
        $idends[] = $canonical ?? strtoupper(str_replace(' ', '', $trimmed));
    };

    // A pair designator (18/36) contributes its two ends.
    $collectPair = static function (string $designator) use ($collectEnd): void {
        if (str_contains($designator, '/')) {
            foreach (explode('/', $designator, 2) as $end) {
                $collectEnd($end);
            }
            return;
        }
        $collectEnd($designator);
    };

    foreach ($nasrRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $collectPair((string) ($row['rwy_id'] ?? ''));
        foreach (is_array($row['ends'] ?? null) ? $row['ends'] : [] as $end) {
            if (is_array($end)) {
                $collectEnd((string) ($end['end_id'] ?? ''));
            }
        }
    }
    foreach ($oaRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $collectPair((string) ($row['rwy_id'] ?? ''));
        foreach (is_array($row['ends'] ?? null) ? $row['ends'] : [] as $end) {
            if (is_array($end)) {
                $collectEnd((string) ($end['end_id'] ?? ''));
            }
        }
    }
    foreach ($geometrySegments as $seg) {
        if (!is_array($seg)) {
            continue;
        }
        $collectEnd((string) ($seg['le_ident'] ?? ''));
        $collectEnd((string) ($seg['he_ident'] ?? ''));
    }
    foreach ($manualNames as $name) {
        $collectPair((string) $name);
    }

    return $idends;
}

/**
 * Which canonical L/C/R end idents have their suffix stripped when matching
 * pair keys for this airport.
 *
 * L/C/R carry information only while the airport has parallel strips at the
 * numeric heading. When a heading has a single lettered end across all
 * sources, the suffix is lettering drift (one source says 18L, another 18),
 * so it is stripped and the pair keys match. W marks a water end, is never
 * stripped, and never counts toward parallel ambiguity.
 *
 * Known limitation: the ident set cannot tell lettering drift from a second
 * genuinely parallel strip when the sources together show exactly one
 * lettered end and one unlettered end at a heading. Those merge into one
 * pair (the merged row wins the display; the other strip is not drawn
 * separately). Real parallel fields are lettered by the FAA in every source,
 * so the trigger is a data error; a correction upstream is the fix. Pinned
 * in RunwayFusionTest::testBuildAirportEntry_MixedLetteringParallels_MergeIsLossy.
 *
 * @param list<string> $endIdents Canonical end idents from runwayFusionAirportEndIdents()
 * @return array<string, string> Canonical end ident mapped to the ident to match with
 */
function runwayFusionParallelStripMap(array $endIdents): array
{
    $letteredByNumber = [];
    foreach ($endIdents as $end) {
        if (preg_match('/^(\d{2})([LCR])$/', $end, $m) === 1) {
            $letteredByNumber[$m[1]][] = $end;
        }
    }

    $strip = [];
    foreach ($letteredByNumber as $number => $ends) {
        $unique = array_values(array_unique($ends));
        if (count($unique) === 1) {
            $strip[$unique[0]] = $number;
        }
    }

    return $strip;
}

/**
 * Context-aware pair key for one airport: order-insensitive, with L/C/R
 * suffixes stripped where runwayFusionParallelStripMap() deems them
 * lettering drift. W suffixes and parallel-strip letters are preserved, so
 * 09L/27R and 09R/27L stay distinct.
 *
 * @param array<string, string> $stripMap From runwayFusionParallelStripMap()
 * @param string $designator Pair designator (e.g. 18/36)
 * @return string Contextual pair key (e.g. 18/36, 09L/27R)
 */
function runwayFusionContextualPairKey(array $stripMap, string $designator): string
{
    $normalized = strtoupper(str_replace(' ', '', trim($designator)));
    if ($normalized === '' || !str_contains($normalized, '/')) {
        return $normalized;
    }

    [$endA, $endB] = explode('/', $normalized, 2);
    $canonicalA = canonicalizeRunwayEndIdent($endA) ?? $endA;
    $canonicalB = canonicalizeRunwayEndIdent($endB) ?? $endB;
    $ends = [
        $stripMap[$canonicalA] ?? $canonicalA,
        $stripMap[$canonicalB] ?? $canonicalB,
    ];
    sort($ends, SORT_STRING);

    return implode('/', $ends);
}

/**
 * Pick the config runway_facts row for one fused row.
 *
 * Fused row keys are contextual (L/C/R stripped where the airport has no
 * parallel strips), while runwayDisplayConfigFactsByRunwayId() indexes
 * operator entries by strict normalized keys. When the two diverge, the
 * winning source row's rwy_id carries the published form, so look it up too.
 *
 * @param array<string, array<string, mixed>> $factsByRunwayId Strict-key facts map
 * @param string $rowKey Fused row contextual pair key
 * @param array<string, mixed> $winner Winning source row (config > NASR > OA)
 * @param list<array<string, mixed>> $sourceRows Other source rows in the same pair, checked by strict key after the winner
 * @return array<string, mixed> The facts row, or [] when no override applies
 */
function runwayFusionConfigFactsForRow(array $factsByRunwayId, string $rowKey, array $winner, array $sourceRows = []): array
{
    if (isset($factsByRunwayId[$rowKey]) && is_array($factsByRunwayId[$rowKey])) {
        return $factsByRunwayId[$rowKey];
    }
    $strictKey = densityAltitudePerformanceNormalizeRunwayPairKey((string) ($winner['rwy_id'] ?? ''));
    if ($strictKey !== '' && isset($factsByRunwayId[$strictKey]) && is_array($factsByRunwayId[$strictKey])) {
        return $factsByRunwayId[$strictKey];
    }
    // The winner's designator may be bare while the pair's NASR or OurAirports
    // row carries lettered parallels, and the live resolver reads runway_facts
    // through that row's key. Honor it here too so a closed override or other
    // operator value is not dropped when a fresh artifact serves the pair.
    foreach ($sourceRows as $sourceRow) {
        if (!is_array($sourceRow)) {
            continue;
        }
        $sourceKey = densityAltitudePerformanceNormalizeRunwayPairKey((string) ($sourceRow['rwy_id'] ?? ''));
        if ($sourceKey !== '' && isset($factsByRunwayId[$sourceKey]) && is_array($factsByRunwayId[$sourceKey])) {
            return $factsByRunwayId[$sourceKey];
        }
    }

    return [];
}

/**
 * Display source row for a pair won by the operator's named config row.
 *
 * The config row (buildConfigRunwayForDensityAltitude) carries a default
 * surface and no width, ends, lights, or closure flag. Used raw, it masks
 * NASR and OurAirports values the live resolver would display. The
 * effective row keeps the lower source row as the base and layers on
 * only the fields the operator actually set: the designator name,
 * runway_length_ft, and an explicit runway_surface. Ends are the one
 * field that does not layer: config ends replace the lower source's ends
 * wholesale. Validation requires a runway_ends list to define exactly two
 * ends (#465), so the replacement describes a complete runway and cannot
 * drop a published end. The replaced ends lose the source per-end fields
 * the config parser does not carry; the heading block below reattaches
 * heading_mag from the top-level heading keys when they are set. A
 * config row with no lower source row (the closed-world fallback) is
 * returned unchanged.
 *
 * @param array<string, mixed> $configRow Winning config row
 * @param array<string, mixed> $lowerRow Next-lower source row (NASR or OurAirports), empty when absent
 * @param string|null $explicitSurface Operator's runway_surface, null when unset
 * @return array<string, mixed>
 */
function runwayFusionEffectiveSourceRow(array $configRow, array $lowerRow, ?string $explicitSurface): array
{
    if ($lowerRow === []) {
        return $configRow;
    }

    $effective = $lowerRow;
    $effective['rwy_id'] = (string) ($configRow['rwy_id'] ?? $lowerRow['rwy_id']);
    if (isset($configRow['length_ft']) && is_numeric($configRow['length_ft'])) {
        $effective['length_ft'] = $configRow['length_ft'];
    }
    if ($explicitSurface !== null) {
        $effective['surface'] = $explicitSurface;
    }
    if (!empty($configRow['ends']) && is_array($configRow['ends'])) {
        $effective['ends'] = $configRow['ends'];
    }
    foreach (['heading_1', 'heading_2'] as $headingKey) {
        if (isset($configRow[$headingKey])) {
            $effective[$headingKey] = $configRow[$headingKey];
        }
    }

    // The read path consumes the runways' ends, not the top-level heading
    // keys (those only feed the synthesized-ends fallback for a row with no
    // ends). When the operator set a heading, carry it onto the matching
    // designator end in whatever ends the effective row has, or it would be
    // silently dropped: the config parser puts no heading_mag in runway_ends
    // rows, so an operator row with ends plus headings would otherwise
    // display the end-ident number fallback.
    $heading1 = isset($configRow['heading_1']) && is_numeric($configRow['heading_1']) ? (float) $configRow['heading_1'] : null;
    $heading2 = isset($configRow['heading_2']) && is_numeric($configRow['heading_2']) ? (float) $configRow['heading_2'] : null;
    if (($heading1 !== null || $heading2 !== null) && is_array($effective['ends'])) {
        $tokens = explode('/', trim((string) ($configRow['rwy_id'] ?? $effective['rwy_id'] ?? '')));
        $targets = [];
        foreach ($tokens as $index => $token) {
            $m = [];
            if (preg_match('/^(\d{1,2})[LRWC]?$/i', trim($token), $m)) {
                $targets[$index] = (int) $m[1];
            }
        }
        if (isset($targets[0], $targets[1])) {
            $headings = [$heading1, $heading2];
            foreach ($effective['ends'] as $i => $end) {
                if (!is_array($end)) {
                    continue;
                }
                $endId = (string) ($end['end_id'] ?? '');
                $em = [];
                if (preg_match('/^(\d{1,2})[LRWC]?$/i', trim($endId), $em)) {
                    $endNum = (int) $em[1];
                    foreach ([0, 1] as $k) {
                        if ($targets[$k] === $endNum && $headings[$k] !== null) {
                            $effective['ends'][$i]['heading_mag'] = (int) round($headings[$k]);
                        }
                    }
                }
            }
        }
    }

    return $effective;
}

/**
 * Whether the fused artifact needs a rebuild.
 *
 * True when the artifact is missing or structurally invalid, its schema
 * version changed, its age exceeds RUNWAY_FUSION_MAX_AGE, or any input that
 * is present on disk is newer than the stamp recorded at build time. A
 * missing input does not force a rebuild: the existing artifact stays
 * better than a churned one that would drop the slice.
 *
 * @param array<string, mixed>|null $artifact Loaded artifact or null when absent
 * @param array{nasr_apt_mtime?: int|null, runways_cache_mtime?: int|null, config_sha?: string|null, config_mtime?: int|null} $stamps Current input stamps
 */
function runwayFusionShouldRebuild(?array $artifact, array $stamps): bool
{
    if ($artifact === null) {
        return true;
    }
    if (($artifact['schema_version'] ?? null) !== RUNWAY_FUSION_SCHEMA_VERSION) {
        return true;
    }
    if (!isset($artifact['built_at']) || !is_int($artifact['built_at'])) {
        return true;
    }
    if ((time() - $artifact['built_at']) > RUNWAY_FUSION_MAX_AGE) {
        return true;
    }

    $inputs = $artifact['inputs'] ?? null;
    if (!is_array($inputs)) {
        return true;
    }

    foreach (['nasr_apt_mtime', 'runways_cache_mtime'] as $key) {
        $current = $stamps[$key] ?? null;
        if (!is_int($current)) {
            continue;
        }
        $recorded = isset($inputs[$key]) && is_int($inputs[$key]) ? $inputs[$key] : 0;
        if ($current > $recorded) {
            return true;
        }
    }

    // The merge retention gate deletes the runways cache on failed fetches.
    // When it is gone after the build, the read-path gate withholds the
    // artifact (its geometry coverage no longer holds), so a skipped worker
    // would leave it unservable until the 24h max age. Rebuild instead: the
    // new stamps match reality, the artifact is servable again, and the next
    // successful merge fetch restores the full slice.
    $runwaysRecorded = isset($inputs['runways_cache_mtime']) && is_int($inputs['runways_cache_mtime']) ? $inputs['runways_cache_mtime'] : 0;
    if ($runwaysRecorded > 0 && ($stamps['runways_cache_mtime'] ?? null) === null) {
        return true;
    }

    $configSha = $stamps['config_sha'] ?? null;
    if (is_string($configSha) && $configSha !== '' && ($inputs['config_sha'] ?? null) !== $configSha) {
        return true;
    }

    // The read-path gate stats config mtime (no hashing on the request
    // path). A deploy that rewrites identical bytes moves the mtime and
    // withholds the artifact, so the rebuild trigger must see it too. An
    // unchanged mtime still skips.
    $configMtime = $stamps['config_mtime'] ?? null;
    if (is_int($configMtime)) {
        $configRecorded = isset($inputs['config_mtime']) && is_int($inputs['config_mtime']) ? $inputs['config_mtime'] : 0;
        if ($configMtime > $configRecorded) {
            return true;
        }
    }

    return false;
}

/**
 * Resolve the NASR airport record for a platform airport config row.
 *
 * Mirrors getNasrAirportForConfig() but reads an already-loaded payload so the
 * builder stays a pure function of its inputs (one cache read per worker run).
 *
 * @param array<string, mixed> $airport Airport configuration
 * @param array<string, mixed>|null $nasrPayload Parsed NASR APT cache payload
 * @return array<string, mixed>|null NASR airport record
 */
function runwayFusionNasrRecordForAirport(array $airport, ?array $nasrPayload): ?array
{
    if (!is_array($nasrPayload) || !isset($nasrPayload['airports']) || !is_array($nasrPayload['airports'])) {
        return null;
    }

    $airports = $nasrPayload['airports'];
    foreach (nasrCandidateArptIds($airport) as $candidate) {
        if (isset($airports[$candidate]) && is_array($airports[$candidate])) {
            return $airports[$candidate];
        }
    }

    return null;
}

/**
 * Build the fused entry for one configured airport.
 *
 * @param string $airportId Config key (e.g. '42B' or '45ranch')
 * @param array<string, mixed> $airport Airport configuration
 * @param array<string, mixed>|null $nasrPayload Parsed NASR APT cache payload (null = slice absent)
 * @param array<string, mixed>|null $runwaysData Parsed runways merge cache (null = slice absent)
 * @return array{rows: list<array<string, mixed>>, segments: list<array<string, mixed>>, calm_wind: array<string, mixed>|null}|null
 *         Entry, or null when no source provides a row
 */
function runwayFusionBuildAirportEntry(string $airportId, array $airport, ?array $nasrPayload, ?array $runwaysData): ?array
{
    $nasrRecord = runwayFusionNasrRecordForAirport($airport, $nasrPayload);
    $nasrRows = $nasrRecord !== null ? nasrSelectRunwaysForDisplay($nasrRecord) : [];
    // Cycle effective date: top level of the payload (full cache carries it;
    // the worker stamps it onto configured slices from NASR meta).
    $nasrEffectiveDate = null;
    if (is_array($nasrPayload) && is_string($nasrPayload['effective_date'] ?? null)) {
        $nasrEffectiveDate = $nasrPayload['effective_date'];
    }
    $oaRows = $runwaysData !== null
        ? getOurAirportsDisplayRunwaysFromParsedCache($runwaysData, $airportId, $airport)
        : null;
    $manualRow = buildConfigRunwayForDensityAltitude($airport);
    $factsByRunwayId = runwayDisplayConfigFactsByRunwayId($airport);

    // Context-aware pair keys: an L/C/R suffix is kept only while the airport
    // has parallel strips at the numeric heading across all of its sources
    // (runwayFusionParallelStripMap), so lettering drift between sources on a
    // single strip does not split the pair. W suffixes always stay.
    $geometry = $runwaysData !== null
        ? getRunwaySegmentsFromParsedCache($runwaysData, $airportId, $airport)
        : [];
    $manualNames = [];
    if (!empty($airport['runways']) && is_array($airport['runways'])) {
        foreach ($airport['runways'] as $manual) {
            if (is_array($manual) && !empty($manual['name'])) {
                $manualNames[] = (string) $manual['name'];
            }
        }
    }
    $stripMap = runwayFusionParallelStripMap(runwayFusionAirportEndIdents(
        $nasrRows,
        is_array($oaRows) ? $oaRows : [],
        is_array($geometry) ? $geometry : [],
        $manualNames
    ));
    $pairKey = static function (string $designator) use ($stripMap): string {
        return runwayFusionContextualPairKey($stripMap, $designator);
    };

    // Union by contextual pair key. First row wins when a source repeats a
    // pair; later rows for the same pair are ignored (sources don't repeat).
    $pairs = [];
    foreach ($nasrRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = $pairKey((string) ($row['rwy_id'] ?? ''));
        if ($key !== '' && !isset($pairs[$key]['nasr'])) {
            $pairs[$key]['nasr'] = $row;
        }
    }
    foreach (is_array($oaRows) ? $oaRows : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = $pairKey((string) ($row['rwy_id'] ?? ''));
        if ($key !== '' && !isset($pairs[$key]['oa'])) {
            $pairs[$key]['oa'] = $row;
        }
    }

    // A manual row with a name (runways[0].name) participates in the union
    // like any source. A nameless row (rwy_id 'config', runway_length_ft only)
    // is the DA escape hatch: it becomes a row only when no other source
    // provides one, matching today's closed-world fallback.
    if ($manualRow !== null) {
        $manualKey = $pairKey((string) ($manualRow['rwy_id'] ?? ''));
        $nameless = strtolower((string) ($manualRow['rwy_id'] ?? '')) === 'config';
        if ($manualKey !== '' && (!$nameless || $pairs === [])) {
            $pairs[$manualKey]['config'] = $manualRow;
        }
    }

    if ($pairs === []) {
        return null;
    }
    ksort($pairs);

    // A bare pair (pure numeric ends) at a bearing where the union holds
    // lettered parallels is a mislabel of one of them, not a third strip:
    // the FAA letters every parallel, so a bare designator at that bearing
    // is a source data error. Drop it while a higher-precedence source
    // holds the lettered parallels. A manual config row is never dropped,
    // and a bare row from the same or higher source than the lettered ones
    // stays visible for correction. Water pairs are never bare, so they
    // keep their own pair.
    $sourceRank = static function (array $sources): int {
        if (isset($sources['config'])) {
            return 3;
        }
        return isset($sources['nasr']) ? 2 : 1;
    };
    $letteredRankByNumber = [];
    foreach ($pairs as $key => $sources) {
        if (preg_match('/[LCR]/', $key) !== 1) {
            continue;
        }
        $rank = $sourceRank($sources);
        foreach (explode('/', $key, 2) as $end) {
            $number = substr($end, 0, 2);
            $letteredRankByNumber[$number] = max($letteredRankByNumber[$number] ?? 0, $rank);
        }
    }
    foreach (array_keys($pairs) as $key) {
        if (preg_match('/^(\d{2})\/(\d{2})$/', $key, $m) !== 1) {
            continue;
        }
        $rank = $sourceRank($pairs[$key]);
        $outranked = (isset($letteredRankByNumber[$m[1]]) && $letteredRankByNumber[$m[1]] > $rank)
            || (isset($letteredRankByNumber[$m[2]]) && $letteredRankByNumber[$m[2]] > $rank);
        if ($outranked) {
            unset($pairs[$key]);
        }
    }

    $calmWind = is_array($nasrRecord['calm_wind'] ?? null) ? $nasrRecord['calm_wind'] : [];
    $declination = runwayDisplayMagneticDeclinationDeg($airport);
    $explicitSurface = getConfigRunwaySurfaceOverride($airport);

    $rows = [];
    foreach ($pairs as $key => $sources) {
        $hasConfig = isset($sources['config']);
        $hasNasr = isset($sources['nasr']);
        $winner = $sources['config'] ?? $sources['nasr'] ?? $sources['oa'];
        $source = $hasConfig ? 'config' : ($hasNasr ? 'nasr' : 'ourairports');
        $factsRow = runwayFusionConfigFactsForRow(
            $factsByRunwayId,
            $key,
            $winner,
            array_values(array_filter([$sources['nasr'] ?? null, $sources['oa'] ?? null], 'is_array'))
        );
        $oaRow = $sources['oa'] ?? [];

        // The operator's named row contributes the fields they set: length
        // and explicit surface layer onto the lower row; per-end data, when
        // present, replaces the lower row's ends wholesale (validation
        // requires exactly two ends, #465). Width, lights, and closure fall
        // through to the lower source row, mirroring the live resolver's chain.
        $effective = $hasConfig
            ? runwayFusionEffectiveSourceRow($winner, $sources['nasr'] ?? $sources['oa'] ?? [], $explicitSurface)
            : $winner;

        // Per-field provenance mirrors the display formatter's resolution
        // chain: config facts > winning source row > OurAirports row.
        // Provenance labels the row a value came from, not the pair winner:
        // an effective config row's width, lights, and unset surface come
        // from the lower source row.
        $lowerSource = isset($sources['nasr']) ? 'nasr' : (isset($sources['oa']) ? 'ourairports' : null);
        $effectiveSource = ($hasConfig && $lowerSource !== null) ? $lowerSource : $source;
        $lengthPrimarySource = $hasConfig ? 'config' : $source;

        [, $lengthSource] = runwayDisplayResolveField(
            $factsRow,
            $effective['length_ft'] ?? null,
            $factsRow['length_ft'] ?? null,
            $lengthPrimarySource
        );
        [, $widthSource] = runwayDisplayResolveFieldWithFallback(
            $factsRow,
            $effective['width_ft'] ?? null,
            $oaRow['width_ft'] ?? null,
            $factsRow['width_ft'] ?? null,
            $effectiveSource
        );
        [$surfaceCode, $surfaceSource] = runwayDisplayResolveFieldWithFallback(
            $factsRow,
            $effective['surface'] ?? null,
            $oaRow['surface'] ?? null,
            $factsRow['surface'] ?? ($hasConfig ? $explicitSurface : null),
            $effectiveSource
        );
        $surfaceCode = is_string($surfaceCode) ? strtoupper(trim($surfaceCode)) : null;
        $nasrLights = nasrRunwayLightsLabel($effective['lights_code'] ?? null);
        $oaLights = runwayDisplayOurAirportsLightsLabel(
            isset($oaRow['lighted']) ? (bool) $oaRow['lighted'] : null
        );
        [, $lightsSource] = runwayDisplayResolveFieldWithFallback(
            $factsRow,
            $nasrLights,
            $oaLights,
            $factsRow['lights'] ?? null,
            $effectiveSource
        );

        // Source-level closure (NOTAM overlay stays live in the read path).
        $closed = nasrRunwayIsClosedInSource($effective) || !empty($oaRow['closed']);
        if (isset($factsRow['closed'])) {
            $closed = (bool) $factsRow['closed'];
        }

        $rows[] = [
            'key' => $key,
            'source' => $source,
            'effective_date' => $hasNasr ? $nasrEffectiveDate : null,
            'is_water' => $surfaceCode !== null && ourAirportsIsWaterSurface($surfaceCode),
            'closed' => $closed,
            'field_sources' => array_filter([
                'length_ft' => $lengthSource,
                'width_ft' => $widthSource,
                'surface' => $surfaceSource,
                'lights' => $lightsSource,
            ]),
            'nasr' => $sources['nasr'] ?? null,
            'oa' => $sources['oa'] ?? null,
            'config' => $sources['config'] ?? null,
        ];
    }

    $segments = runwayFusionDerivedSegments(
        $airport,
        $rows,
        $factsByRunwayId,
        $calmWind,
        $declination,
        is_array($geometry) ? $geometry : [],
        $stripMap
    );

    return [
        'rows' => $rows,
        'segments' => $segments,
        'calm_wind' => $calmWind !== [] ? $calmWind : null,
    ];
}

/**
 * Derived through-center segments for union pairs without geometry.
 *
 * A pair is covered (no derived segment) when the merge cache has geometry
 * for it or a manual compass runway provides it, compared with the
 * airport's contextual pair key: L/C/R suffixes count only while the
 * airport has parallel strips at the numeric heading, so a geometry line
 * published as 18L/36 covers an OurAirports row 18/36 on a single-strip
 * field. Remaining pairs are formatted through the display formatter (so
 * headings, water flags, and closed handling match the list exactly) and
 * synthesized.
 *
 * @param array<string, mixed> $airport Airport configuration
 * @param list<array<string, mixed>> $fusedRows Rows from runwayFusionBuildAirportEntry()
 * @param array<string, array<string, mixed>> $factsByRunwayId Config runway_facts indexed by pair key
 * @param array<string, mixed> $calmWind NASR calm wind (may be empty)
 * @param float|null $declination Magnetic declination in degrees
 * @param list<array<string, mixed>> $geometrySegments Merge-cache segments
 * @param array<string, string> $stripMap From runwayFusionParallelStripMap()
 * @return list<array<string, mixed>>
 */
function runwayFusionDerivedSegments(
    array $airport,
    array $fusedRows,
    array $factsByRunwayId,
    array $calmWind,
    ?float $declination,
    array $geometrySegments,
    array $stripMap
): array {
    $covered = [];
    foreach ($geometrySegments as $seg) {
        if (!is_array($seg)) {
            continue;
        }
        $le = trim((string) ($seg['le_ident'] ?? ''));
        $he = trim((string) ($seg['he_ident'] ?? ''));
        if ($le === '' || $he === '') {
            continue;
        }
        $covered[runwayFusionContextualPairKey($stripMap, $le . '/' . $he)] = true;
    }

    // Manual compass runways carry their own geometry (the read path keeps the
    // manual override), so their pairs never get a derived segment.
    if (!empty($airport['runways']) && is_array($airport['runways'])) {
        foreach ($airport['runways'] as $manual) {
            if (!is_array($manual) || empty($manual['name'])) {
                continue;
            }
            $key = runwayFusionContextualPairKey($stripMap, (string) $manual['name']);
            if ($key !== '') {
                $covered[$key] = true;
            }
        }
    }

    $notamClosures = [
        'aerodrome_closed' => false,
        'closed_pair_designators' => [],
        'closed_end_idents' => [],
    ];
    $explicitSurface = getConfigRunwaySurfaceOverride($airport);
    $formatted = [];
    foreach ($fusedRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowKey = (string) ($row['key'] ?? '');
        if (isset($covered[$rowKey])) {
            continue;
        }
        $winner = $row['config'] ?? $row['nasr'] ?? $row['oa'];
        if (!is_array($winner)) {
            continue;
        }
        $sourceRow = is_array($row['config'] ?? null)
            ? runwayFusionEffectiveSourceRow($winner, $row['nasr'] ?? $row['oa'] ?? [], $explicitSurface)
            : $winner;
        $formatted[] = runwayDisplayFormatRunwayRow(
            $sourceRow,
            runwayFusionConfigFactsForRow(
                $factsByRunwayId,
                $rowKey,
                $winner,
                array_values(array_filter([$row['nasr'] ?? null, $row['oa'] ?? null], 'is_array'))
            ),
            $calmWind,
            $row['oa'] ?? [],
            $notamClosures,
            (string) ($row['source'] ?? 'fusion'),
            $declination
        );
    }
    $formatted = array_filter($formatted, 'is_array');

    return synthesizeRunwaySegmentsFromDisplay($formatted, 'fusion');
}

/**
 * Load and validate the published fused artifact.
 *
 * @return array<string, mixed>|null Valid artifact or null when absent/invalid
 */
function runwayFusionLoadArtifact(): ?array
{
    if (!is_readable(CACHE_RUNWAY_FUSION_FILE)) {
        return null;
    }

    $raw = @file_get_contents(CACHE_RUNWAY_FUSION_FILE);
    if ($raw === false) {
        return null;
    }

    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['airports']) || !is_array($data['airports'])) {
        return null;
    }
    if (($data['schema_version'] ?? null) !== RUNWAY_FUSION_SCHEMA_VERSION) {
        return null;
    }

    return $data;
}

/**
 * Publish the fused artifact atomically (temp file + rename).
 *
 * @param array<string, mixed> $payload Artifact payload
 */
function runwayFusionWriteArtifact(array $payload): bool
{
    $target = CACHE_RUNWAY_FUSION_FILE;
    $dir = dirname($target);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
    }

    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }

    $tmp = $target . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        return false;
    }

    return true;
}

/**
 * Load the published artifact, memoized per request (the read path stats and
 * decodes it on every airport page and weather call).
 *
 * @return array<string, mixed>|null Valid artifact or null when absent/invalid
 */
function runwayFusionLoadArtifactMemoized(): ?array
{
    if (($GLOBALS['_runway_fusion_artifact_resolved'] ?? false) !== true) {
        $GLOBALS['_runway_fusion_artifact_resolved'] = true;
        $GLOBALS['_runway_fusion_artifact_memo'] = runwayFusionLoadArtifact();
    }

    return $GLOBALS['_runway_fusion_artifact_memo'] ?? null;
}

/**
 * Clear the per-request artifact memo (testing).
 */
function resetRunwayFusionArtifactMemo(): void
{
    $GLOBALS['_runway_fusion_artifact_resolved'] = false;
    $GLOBALS['_runway_fusion_artifact_memo'] = null;
}

/**
 * Request-path freshness gate for serving the artifact.
 *
 * True when the artifact is valid, within RUNWAY_FUSION_MAX_AGE, and no input
 * present on disk is newer than the stamps recorded at build time (mtime
 * comparisons). When the request supplies a nonempty config digest and the
 * artifact records a string one, the recorded SHA is compared against it too:
 * loadConfig() reads and hashes the config on the request path anyway, so a
 * same-mtime content change the mtime checks would miss still withholds the
 * artifact. Without a digest the gate stays mtime-only. Null means "cannot
 * verify fresh" (artifact missing/invalid, or the config path is
 * unresolvable) and callers fall back to the live resolver.
 */
function runwayFusionArtifactIsFresh(?string $parsedSha = null): ?bool
{
    $artifact = runwayFusionLoadArtifactMemoized();
    if ($artifact === null) {
        return null;
    }

    $builtAt = $artifact['built_at'] ?? null;
    if (!is_int($builtAt) || (time() - $builtAt) > RUNWAY_FUSION_MAX_AGE) {
        return false;
    }

    $inputs = $artifact['inputs'] ?? [];
    clearstatcache();

    // NASR: a missing cache keeps the artifact servable. Its rows were valid
    // at build time and runway definitions rarely change; a returned cycle
    // has a newer mtime and trips the freshness check below.
    $nasrRecorded = isset($inputs['nasr_apt_mtime']) && is_int($inputs['nasr_apt_mtime']) ? $inputs['nasr_apt_mtime'] : 0;
    if (is_readable(CACHE_NASR_APT_DATA_FILE) && (int) filemtime(CACHE_NASR_APT_DATA_FILE) > $nasrRecorded) {
        return false;
    }

    // Runways merge cache: if it existed at build time and is now gone (the
    // merge retention gate deletes it on failed fetches), the geometry the
    // artifact's segment coverage assumes is gone too. Do not serve it; the
    // live display fallback derives segments for every pair instead.
    $runwaysRecorded = isset($inputs['runways_cache_mtime']) && is_int($inputs['runways_cache_mtime']) ? $inputs['runways_cache_mtime'] : 0;
    if (!is_readable(CACHE_RUNWAYS_DATA_FILE)) {
        if ($runwaysRecorded > 0) {
            return false;
        }
    } elseif ((int) filemtime(CACHE_RUNWAYS_DATA_FILE) > $runwaysRecorded) {
        return false;
    }

    $configPath = getConfigFilePath();
    if (!is_string($configPath) || $configPath === '' || !is_file($configPath)) {
        return null;
    }
    $recordedConfig = isset($inputs['config_mtime']) && is_int($inputs['config_mtime']) ? $inputs['config_mtime'] : 0;
    if ((int) filemtime($configPath) > $recordedConfig) {
        return false;
    }

    // Digest check only when the request supplies a digest and the artifact
    // records one; otherwise the mtime checks above are the whole gate.
    // loadConfig() reads and hashes the config on every call, so the current
    // sha costs nothing here. A same-mtime config flip (different bytes,
    // restored timestamp) sails past the mtime check; rejecting on the sha
    // falls back to the live resolver, which serves the current config.
    if (is_string($parsedSha) && $parsedSha !== '') {
        $recordedSha = isset($inputs['config_sha']) && is_string($inputs['config_sha']) ? $inputs['config_sha'] : null;
        if ($recordedSha !== null && $recordedSha !== $parsedSha) {
            return false;
        }
    }

    return true;
}

/**
 * Fused entry for an airport when the artifact is fresh, else null.
 *
 * @param string $airportId Airport identifier (config key or ICAO/Faa, any case)
 * @param string|null $parsedSha Digest of the config bytes loadConfig() parsed this request; when empty the gate stays stat-only
 * @return array{rows: list<array<string, mixed>>, segments: list<array<string, mixed>>, calm_wind: array<string, mixed>|null}|null
 */
function runwayFusionEntryForAirport(string $airportId, ?string $parsedSha = null): ?array
{
    if (runwayFusionArtifactIsFresh($parsedSha) !== true) {
        return null;
    }

    $artifact = runwayFusionLoadArtifactMemoized();
    $entry = $artifact['airports'][strtolower($airportId)] ?? null;

    return is_array($entry) ? $entry : null;
}

/**
 * Join fused derived segments onto geometry segments, deduped by normalized
 * pair key. Geometry segments keep their coordinates; a derived segment for a
 * pair the geometry already covers is dropped.
 *
 * The dedupe here uses strict pair keys (the airport's contextual strip map
 * is not available at request time). That is a safety net, not the coverage
 * decision: runwayFusionDerivedSegments() already applies the contextual
 * keys at build time, so a derived segment for a geometry-covered pair never
 * reaches this merge. A strict-key match implies a contextual-key match for
 * the same ident pair, so the net can drop nothing real.
 *
 * @param list<array<string, mixed>> $geometrySegments Merge-cache segments
 * @param list<array<string, mixed>> $fusedSegments Derived segments from the artifact
 * @return list<array<string, mixed>>
 */
function runwayFusionMergeDerivedSegments(array $geometrySegments, array $fusedSegments): array
{
    $merged = [];
    $covered = [];

    foreach ($geometrySegments as $seg) {
        if (!is_array($seg)) {
            continue;
        }
        $merged[] = $seg;
        $key = runwayFusionSegmentPairKey($seg);
        if ($key !== '') {
            $covered[$key] = true;
        }
    }

    foreach ($fusedSegments as $seg) {
        if (!is_array($seg)) {
            continue;
        }
        $key = runwayFusionSegmentPairKey($seg);
        if ($key !== '' && isset($covered[$key])) {
            continue;
        }
        if ($key !== '') {
            $covered[$key] = true;
        }
        $merged[] = $seg;
    }

    return $merged;
}

/**
 * @param array<string, mixed> $seg Segment with le_ident/he_ident
 * @return string Sorted pair key (e.g. 14/32), empty when an end ident is missing
 */
function runwayFusionSegmentPairKey(array $seg): string
{
    $le = trim((string) ($seg['le_ident'] ?? ''));
    $he = trim((string) ($seg['he_ident'] ?? ''));
    if ($le === '' || $he === '') {
        return '';
    }

    return densityAltitudePerformanceNormalizeRunwayPairKey($le . '/' . $he);
}
