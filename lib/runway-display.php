<?php
/**
 * Runway facts for the airport dashboard (display resolver).
 *
 * Precedence per field: airports.json → NASR → OurAirports.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/config-runway.php';
require_once __DIR__ . '/heading-conversion.php';
require_once __DIR__ . '/nasr/cache.php';
require_once __DIR__ . '/nasr/runway-remarks.php';
require_once __DIR__ . '/nasr/runway-selection.php';
require_once __DIR__ . '/runway-end-ident.php';
require_once __DIR__ . '/runways.php';
require_once __DIR__ . '/weather/da-performance-notam-closures.php';

/**
 * Pilot-facing surface label from a NASR or OurAirports surface code.
 */
function runwayDisplaySurfaceLabel(?string $code): ?string
{
    if ($code === null || trim($code) === '') {
        return null;
    }

    $code = strtoupper(trim($code));
    $labels = [
        'ASPH' => 'Asphalt',
        'ASP' => 'Asphalt',
        'CONC' => 'Concrete',
        'CON' => 'Concrete',
        'GRVL' => 'Gravel',
        'GRAVEL' => 'Gravel',
        'TURF' => 'Turf',
        'GRS' => 'Turf',
        'GRE' => 'Turf',
        'GRASS' => 'Turf',
        'DIRT' => 'Dirt',
        'SOD' => 'Turf',
        'CLAY' => 'Clay',
        'PEM' => 'Paved',
        'BIT' => 'Asphalt',
    ];

    if (isset($labels[$code])) {
        return $labels[$code];
    }

    foreach ($labels as $needle => $label) {
        if (str_contains($code, $needle)) {
            return $label;
        }
    }

    return ucfirst(strtolower($code));
}

/**
 * Lights label from OurAirports lighted flag.
 */
function runwayDisplayOurAirportsLightsLabel(?bool $lighted): ?string
{
    if ($lighted === null) {
        return null;
    }

    return $lighted ? 'Lighted' : 'None';
}

/**
 * Build a traffic pattern note for non-standard pattern ends.
 *
 * @param list<array<string, mixed>> $ends
 */
function runwayDisplayTrafficNote(array $ends): ?string
{
    $notes = [];
    foreach ($ends as $end) {
        if (!is_array($end) || empty($end['right_hand_traffic'])) {
            continue;
        }
        $endId = (string) ($end['end_id'] ?? '');
        if ($endId !== '') {
            $notes[] = 'RWY ' . $endId . ': Right traffic';
        }
    }

    return $notes === [] ? null : implode('; ', $notes);
}

/**
 * Index config runway_facts[] overrides by normalized rwy_id.
 *
 * @param array $airport Airport configuration
 * @return array<string, array<string, mixed>>
 */
function runwayDisplayConfigFactsByRunwayId(array $airport): array
{
    if (!isset($airport['runway_facts']) || !is_array($airport['runway_facts'])) {
        return [];
    }

    $indexed = [];
    foreach ($airport['runway_facts'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rwyId = isset($row['rwy_id']) ? trim((string) $row['rwy_id']) : '';
        if ($rwyId === '') {
            continue;
        }
        $indexed[densityAltitudePerformanceNormalizeRunwayPairKey($rwyId)] = $row;
    }

    return $indexed;
}

/**
 * Resolve one field with config → source precedence.
 *
 * @param array<string, mixed> $configRow
 * @param mixed $sourceValue
 * @param mixed $configValue
 * @return array{0: mixed, 1: ?string}
 */
function runwayDisplayResolveField(array $configRow, mixed $sourceValue, mixed $configValue, string $sourceName): array
{
    if ($configValue !== null && $configValue !== '') {
        return [$configValue, 'config'];
    }
    if ($sourceValue !== null && $sourceValue !== '') {
        return [$sourceValue, $sourceName];
    }

    return [null, null];
}

/**
 * Resolve one field with config precedence, then primary source, then OurAirports fallback.
 *
 * @param array<string, mixed> $configRow
 * @return array{0: mixed, 1: ?string}
 */
function runwayDisplayResolveFieldWithFallback(
    array $configRow,
    mixed $primaryValue,
    mixed $fallbackValue,
    mixed $configValue,
    string $primarySource,
    string $fallbackSource = 'ourairports'
): array {
    if ($configValue !== null && $configValue !== '') {
        return [$configValue, 'config'];
    }
    if ($primaryValue !== null && $primaryValue !== '') {
        return [$primaryValue, $primarySource];
    }
    if ($fallbackValue !== null && $fallbackValue !== '') {
        return [$fallbackValue, $fallbackSource];
    }

    return [null, null];
}

/**
 * Magnetic heading for a runway end.
 */
function runwayDisplayMagneticHeadingForEnd(array $end, ?float $declinationDeg): ?int
{
    if (isset($end['heading_mag']) && is_numeric($end['heading_mag'])) {
        return (int) round((float) $end['heading_mag']);
    }

    $trueAlignment = $end['true_alignment'] ?? null;
    if (!is_numeric($trueAlignment)) {
        $endId = (string) ($end['end_id'] ?? '');
        $parsed = $endId !== '' ? parseRunwayEndIdentMagneticHeading($endId) : null;
        if ($parsed !== null) {
            return $parsed;
        }

        return null;
    }

    if ($declinationDeg === null) {
        $endId = (string) ($end['end_id'] ?? '');
        $parsed = $endId !== '' ? parseRunwayEndIdentMagneticHeading($endId) : null;
        if ($parsed !== null) {
            return $parsed;
        }

        return (int) round((float) $trueAlignment);
    }

    return (int) round(convertTrueToMagnetic((float) $trueAlignment, $declinationDeg));
}

/**
 * Build display ends with magnetic headings and calm wind flags.
 *
 * @param list<array<string, mixed>> $sourceEnds
 * @param array<string, mixed> $configRow
 * @param array<string, mixed> $calmWind
 * @return list<array<string, mixed>>
 */
function runwayDisplayFormatEnds(
    array $sourceEnds,
    array $configRow,
    array $calmWind,
    ?float $declinationDeg
): array {
    $formatted = [];
    foreach ($sourceEnds as $end) {
        if (!is_array($end)) {
            continue;
        }
        $endId = (string) ($end['end_id'] ?? '');
        if ($endId === '') {
            continue;
        }
        $canonical = canonicalizeRunwayEndIdent($endId) ?? strtoupper($endId);
        $headingMag = runwayDisplayMagneticHeadingForEnd($end, $declinationDeg);

        $rightHand = $end['right_hand_traffic'] ?? null;
        if (isset($configRow['ends']) && is_array($configRow['ends'])) {
            foreach ($configRow['ends'] as $configEnd) {
                if (!is_array($configEnd)) {
                    continue;
                }
                $configEndId = canonicalizeRunwayEndIdent((string) ($configEnd['end_id'] ?? ''));
                if ($configEndId === $canonical) {
                    if (isset($configEnd['right_hand_traffic'])) {
                        $rightHand = (bool) $configEnd['right_hand_traffic'];
                    }
                    break;
                }
            }
        }

        $formatted[] = [
            'end_id' => $canonical,
            'heading_mag' => $headingMag,
            'right_hand_traffic' => $rightHand === true,
            'calm_wind_arrival' => ($calmWind['arrival'] ?? null) === $canonical,
            'calm_wind_departure' => ($calmWind['departure'] ?? null) === $canonical,
        ];
    }

    if ($formatted === [] && isset($configRow['ends']) && is_array($configRow['ends'])) {
        foreach ($configRow['ends'] as $configEnd) {
            if (!is_array($configEnd)) {
                continue;
            }
            $endId = canonicalizeRunwayEndIdent((string) ($configEnd['end_id'] ?? ''));
            if ($endId === null) {
                continue;
            }
            $formatted[] = [
                'end_id' => $endId,
                'heading_mag' => isset($configEnd['heading_mag']) && is_numeric($configEnd['heading_mag'])
                    ? (int) round((float) $configEnd['heading_mag'])
                    : parseRunwayEndIdentMagneticHeading($endId),
                'right_hand_traffic' => !empty($configEnd['right_hand_traffic']),
                'calm_wind_arrival' => ($calmWind['arrival'] ?? null) === $endId,
                'calm_wind_departure' => ($calmWind['departure'] ?? null) === $endId,
            ];
        }
    }

    return $formatted;
}

/**
 * Resolve calm wind designation for a runway pair.
 *
 * @param array<string, mixed> $configRow
 * @param array<string, mixed> $airportCalmWind NASR airport-level calm_wind
 * @param array<string, mixed> $oaRow OurAirports row calm_wind if any
 * @return array{arrival: ?string, departure: ?string}
 */
function runwayDisplayResolveCalmWind(array $configRow, array $airportCalmWind, array $oaRow): array
{
    $arrival = null;
    $departure = null;

    if (!empty($configRow['calm_wind_arrival'])) {
        $arrival = canonicalizeRunwayEndIdent((string) $configRow['calm_wind_arrival']);
    } elseif (!empty($airportCalmWind['arrival'])) {
        $arrival = canonicalizeRunwayEndIdent((string) $airportCalmWind['arrival']);
    } elseif (!empty($oaRow['calm_wind_arrival'])) {
        $arrival = canonicalizeRunwayEndIdent((string) $oaRow['calm_wind_arrival']);
    }

    if (!empty($configRow['calm_wind_departure'])) {
        $departure = canonicalizeRunwayEndIdent((string) $configRow['calm_wind_departure']);
    } elseif (!empty($airportCalmWind['departure'])) {
        $departure = canonicalizeRunwayEndIdent((string) $airportCalmWind['departure']);
    } elseif (!empty($oaRow['calm_wind_departure'])) {
        $departure = canonicalizeRunwayEndIdent((string) $oaRow['calm_wind_departure']);
    }

    return ['arrival' => $arrival, 'departure' => $departure];
}

/**
 * Whether a runway row is a helicopter landing pad (FAA NASR designator H1, H2, etc.).
 *
 * Helipads have no published runway heading; per-end headwind and crosswind are not
 * meaningful and must not be shown on dashboard cards.
 */
function runwayDisplayIsHelipad(string $rwyId): bool
{
    return (bool) preg_match('/^H\d+$/i', trim($rwyId));
}

/**
 * Whether a runway card should show closed from active NOTAM full closures.
 *
 * Matches density altitude performance NOTAM semantics: aerodrome closure,
 * full pair closure, or every published end closed by single-end NOTAMs.
 *
 * @param list<array<string, mixed>> $ends
 * @param array{aerodrome_closed: bool, closed_pair_designators: list<string>, closed_end_idents: list<string>} $notamClosures
 * @param list<array<string, mixed>> $sourceRows Retained source rows of the same fused pair (NASR/OurAirports), matched through their published designators and end idents
 */
function runwayDisplayRunwayClosedFromNotam(string $rwyId, array $ends, array $notamClosures, array $sourceRows = []): bool
{
    if ($notamClosures['aerodrome_closed'] ?? false) {
        return true;
    }

    // A config winner can rename the pair (18/36 for a published 18L/36R),
    // and NOTAM closures reference the published designators. Check the
    // retained source rows of the same fused pair so the row closes the way
    // the live source row does; unrelated parallels are other fused rows.
    $pairCandidates = [$rwyId];
    foreach ($sourceRows as $sourceRow) {
        if (is_array($sourceRow)
            && is_string($sourceRow['rwy_id'] ?? null)
            && $sourceRow['rwy_id'] !== ''
            && !in_array($sourceRow['rwy_id'], $pairCandidates, true)) {
            $pairCandidates[] = $sourceRow['rwy_id'];
        }
    }
    foreach ($notamClosures['closed_pair_designators'] ?? [] as $pair) {
        foreach ($pairCandidates as $candidate) {
            if (densityAltitudePerformanceRunwayPairMatchesDesignator($candidate, $pair)) {
                return true;
            }
        }
    }

    $closedEndIdents = $notamClosures['closed_end_idents'] ?? [];
    if ($closedEndIdents === []) {
        return false;
    }

    $hasEnd = false;
    $validEndCount = 0;
    $allEffectiveEndsClosed = true;
    foreach ($ends as $end) {
        if (!is_array($end)) {
            continue;
        }
        $endIdent = canonicalizeRunwayEndIdent((string) ($end['end_id'] ?? ''));
        if ($endIdent === null) {
            continue;
        }
        $hasEnd = true;
        $validEndCount++;
        if (!in_array($endIdent, $closedEndIdents, true)) {
            $allEffectiveEndsClosed = false;
        }
    }
    if ($hasEnd && $allEffectiveEndsClosed) {
        return true;
    }

    // Single-end closures reference the published end idents, which a config
    // winner can rename (18L/36R to 18/36 when the operator supplies bare
    // ends). When a retained source row of the pair publishes the same
    // number of ends and every one of them is closed, close the row the way
    // the live source path would; one closed end or an unrelated parallel
    // must not.
    foreach ($sourceRows as $sourceRow) {
        if (!is_array($sourceRow) || !is_array($sourceRow['ends'] ?? null)) {
            continue;
        }
        $sourceEndIdents = [];
        foreach ($sourceRow['ends'] as $end) {
            if (!is_array($end)) {
                continue;
            }
            $endIdent = canonicalizeRunwayEndIdent((string) ($end['end_id'] ?? ''));
            if ($endIdent !== null) {
                $sourceEndIdents[] = $endIdent;
            }
        }
        if ($sourceEndIdents === [] || count($sourceEndIdents) !== $validEndCount) {
            continue;
        }
        $allSourceEndsClosed = true;
        foreach ($sourceEndIdents as $endIdent) {
            if (!in_array($endIdent, $closedEndIdents, true)) {
                $allSourceEndsClosed = false;
                break;
            }
        }
        if ($allSourceEndsClosed) {
            return true;
        }
    }

    return false;
}

/**
 * Format one runway row for API/dashboard display.
 *
 * @param array<string, mixed> $sourceRow
 * @param array<string, mixed> $configRow
 * @param array<string, mixed> $airportCalmWind
 * @param array<string, mixed> $oaRow
 * @param array{aerodrome_closed: bool, closed_pair_designators: list<string>, closed_end_idents: list<string>} $notamClosures
 * @param array<string, string> $fieldSourcesOverride Per-field provenance from the fused artifact; overrides the computed labels
 * @param list<array<string, mixed>> $closureAliasRows Source rows of the fused pair, for NOTAM closure matching through published designators
 * @param string|null $explicitSurfaceOverride Operator's top-level runway_surface for this pair on the
 *   live path; the fused path bakes it into the source row instead. Resolved
 *   after the runway_facts surface and before the source row's surface, so
 *   both paths produce facts, then override, then source, then OurAirports.
 */
function runwayDisplayFormatRunwayRow(
    array $sourceRow,
    array $configRow,
    array $airportCalmWind,
    array $oaRow,
    array $notamClosures,
    string $sourceName,
    ?float $declinationDeg,
    array $fieldSourcesOverride = [],
    array $closureAliasRows = [],
    ?string $explicitSurfaceOverride = null
): ?array {
    $rwyId = (string) ($sourceRow['rwy_id'] ?? '');
    if ($rwyId === '') {
        return null;
    }

    [$lengthFt, $lengthSource] = runwayDisplayResolveField(
        $configRow,
        $sourceRow['length_ft'] ?? null,
        $configRow['length_ft'] ?? null,
        $sourceName
    );
    if (!is_numeric($lengthFt) || (int) $lengthFt <= 0) {
        return null;
    }
    $lengthFt = (int) $lengthFt;

    [$widthFt, $widthSource] = runwayDisplayResolveFieldWithFallback(
        $configRow,
        $sourceRow['width_ft'] ?? null,
        $oaRow['width_ft'] ?? null,
        $configRow['width_ft'] ?? null,
        $sourceName
    );
    $widthFt = is_numeric($widthFt) ? (int) $widthFt : null;

    // #465 parity: the live path hands the operator's top-level
    // runway_surface in as $explicitSurfaceOverride; the fused path bakes
    // it into the source row. Both resolve facts, then override, then
    // source row, then OurAirports, with the override labeled config.
    $surfaceConfigValue = $configRow['surface'] ?? null;
    if (($surfaceConfigValue === null || $surfaceConfigValue === '') && $explicitSurfaceOverride !== null) {
        $surfaceConfigValue = $explicitSurfaceOverride;
    }
    [$surfaceCode, $surfaceSource] = runwayDisplayResolveFieldWithFallback(
        $configRow,
        $sourceRow['surface'] ?? null,
        $oaRow['surface'] ?? null,
        $surfaceConfigValue,
        $sourceName
    );
    $surfaceCode = is_string($surfaceCode) ? strtoupper(trim($surfaceCode)) : null;
    $surfaceLabel = runwayDisplaySurfaceLabel($surfaceCode);

    $nasrLights = nasrRunwayLightsLabel($sourceRow['lights_code'] ?? null);
    $oaLights = runwayDisplayOurAirportsLightsLabel(
        isset($oaRow['lighted']) ? (bool) $oaRow['lighted'] : null
    );
    [$lights, $lightsSource] = runwayDisplayResolveFieldWithFallback(
        $configRow,
        $nasrLights,
        $oaLights,
        $configRow['lights'] ?? null,
        $sourceName
    );

    $sourceEnds = is_array($sourceRow['ends'] ?? null) ? $sourceRow['ends'] : [];
    if ($sourceEnds === [] && str_contains($rwyId, '/')) {
        [$le, $he] = explode('/', $rwyId, 2);
        if ($le !== '') {
            $sourceEnds[] = [
                'end_id' => trim($le),
                'heading_mag' => $sourceRow['heading_1'] ?? null,
            ];
        }
        if ($he !== '') {
            $sourceEnds[] = [
                'end_id' => trim($he),
                'heading_mag' => $sourceRow['heading_2'] ?? null,
            ];
        }
    }
    $calmWind = runwayDisplayResolveCalmWind($configRow, $airportCalmWind, $oaRow);
    $ends = runwayDisplayFormatEnds($sourceEnds, $configRow, $calmWind, $declinationDeg);

    $closed = nasrRunwayIsClosedInSource($sourceRow) || !empty($oaRow['closed']);
    if (isset($configRow['closed'])) {
        $closed = (bool) $configRow['closed'];
    }
    if (runwayDisplayRunwayClosedFromNotam($rwyId, $ends, $notamClosures, $closureAliasRows)) {
        $closed = true;
    }

    $traffic = $configRow['traffic'] ?? runwayDisplayTrafficNote($sourceEnds);
    if ($traffic === null && $ends !== []) {
        $traffic = runwayDisplayTrafficNote($ends);
    }

    $fieldSources = array_filter([
        'length_ft' => $lengthSource,
        'width_ft' => $widthSource,
        'surface' => $surfaceSource,
        'lights' => $lightsSource,
    ]);
    foreach (['length_ft', 'width_ft', 'surface', 'lights'] as $field) {
        $override = $fieldSourcesOverride[$field] ?? null;
        if (is_string($override) && $override !== '') {
            $fieldSources[$field] = $override;
        }
    }

    return [
        'rwy_id' => $rwyId,
        'length_ft' => $lengthFt,
        'width_ft' => $widthFt,
        'surface' => $surfaceLabel,
        'surface_code' => $surfaceCode,
        'is_water' => $surfaceCode !== null && ourAirportsIsWaterSurface($surfaceCode),
        'lights' => $lights,
        'traffic' => $traffic,
        'closed' => $closed,
        'is_helipad' => runwayDisplayIsHelipad($rwyId),
        'ends' => $ends,
        'field_sources' => $fieldSources,
        'row_source' => $sourceName,
    ];
}

/**
 * Magnetic declination for runway heading conversion when known.
 *
 * Returns null when no config/global override and no lat/lon for WMM, so
 * runwayDisplayMagneticHeadingForEnd() can prefer end-ident parsing over
 * treating true_alignment as magnetic with a zero default.
 */
function runwayDisplayMagneticDeclinationDeg(?array $airport): ?float
{
    if ($airport !== null && isset($airport['magnetic_declination']) && is_numeric($airport['magnetic_declination'])) {
        return (float) $airport['magnetic_declination'];
    }
    if (($global = getGlobalConfig('magnetic_declination')) !== null && is_numeric($global)) {
        return (float) $global;
    }
    if (
        $airport !== null
        && isset($airport['lat'], $airport['lon'])
        && is_numeric($airport['lat'])
        && is_numeric($airport['lon'])
    ) {
        return (float) getMagneticDeclination($airport);
    }

    return null;
}

/**
 * Assemble the runway display payload from a fresh fused artifact entry.
 *
 * Membership is the artifact's union (config, NASR, OurAirports); per-field
 * resolution, NOTAM overlay, and provenance run through the same formatter
 * as the live path, so rows render identically. The payload keeps the
 * source fields (runway_source, source_reference, effective_date) for API
 * consumers; the UI presents the inventory as AviationWX.org facts and does
 * not display them.
 *
 * @param array{rows: list<array<string, mixed>>, segments: list<array<string, mixed>>, calm_wind: array<string, mixed>|null} $fusedEntry
 * @param array<string, array<string, mixed>> $configFacts Config runway_facts indexed by pair key
 * @param array{aerodrome_closed: bool, closed_pair_designators: list<string>, closed_end_idents: list<string>} $notamClosures
 * @param string|null $explicitSurface Operator's runway_surface, null when unset
 * @return array{
 *   runway_source: ?string,
 *   source_reference: ?string,
 *   effective_date: ?string,
 *   runways: list<array<string, mixed>>
 * }|null
 */
function runwayDisplayBuildFromFusedEntry(array $fusedEntry, array $configFacts, array $notamClosures, ?float $declinationDeg, ?string $explicitSurface = null): ?array
{
    $rows = is_array($fusedEntry['rows'] ?? null) ? $fusedEntry['rows'] : [];
    if ($rows === []) {
        return null;
    }

    $calmWind = is_array($fusedEntry['calm_wind'] ?? null) ? $fusedEntry['calm_wind'] : [];

    // Airport-level source line: the highest-precedence source that
    // contributed a row. Operator rows are a correction layer, so an
    // officially sourced inventory still reads as the official source.
    $hasNasr = false;
    $hasOa = false;
    $hasConfig = false;
    $effectiveDate = null;
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (isset($row['nasr'])) {
            $hasNasr = true;
        }
        if (isset($row['oa'])) {
            $hasOa = true;
        }
        if (isset($row['config'])) {
            $hasConfig = true;
        }
        if ($effectiveDate === null && is_string($row['effective_date'] ?? null) && $row['effective_date'] !== '') {
            $effectiveDate = $row['effective_date'];
        }
    }

    if ($hasNasr) {
        $runwaySource = 'nasr';
        $sourceReference = 'FAA NASR';
    } elseif ($hasOa) {
        $runwaySource = 'ourairports';
        $sourceReference = 'OurAirports';
    } elseif ($hasConfig) {
        $runwaySource = 'config';
        $sourceReference = 'Operator configuration';
    } else {
        return null;
    }

    $formatted = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = (string) ($row['key'] ?? '');
        $winner = $row['config'] ?? $row['nasr'] ?? $row['oa'];
        if (!is_array($winner)) {
            continue;
        }
        // A config winner contributes only the fields the operator set;
        // the rest falls through to the lower source row, matching the
        // live resolver's chain.
        $sourceRow = is_array($row['config'] ?? null)
            ? runwayFusionEffectiveSourceRow($winner, $row['nasr'] ?? $row['oa'] ?? [], $explicitSurface)
            : $winner;
        // The fused row keeps each source row of the pair; their published
        // designators and end idents are the closure-matching aliases when a
        // config winner renamed the pair or its ends.
        $aliasRows = array_values(array_filter([$row['nasr'] ?? null, $row['oa'] ?? null], 'is_array'));
        $formatted[] = runwayDisplayFormatRunwayRow(
            $sourceRow,
            runwayFusionConfigFactsForRow(
                $configFacts,
                $key,
                $winner,
                $aliasRows
            ),
            $calmWind,
            $row['oa'] ?? [],
            $notamClosures,
            (string) ($row['source'] ?? 'unknown'),
            $declinationDeg,
            is_array($row['field_sources'] ?? null) ? $row['field_sources'] : [],
            $aliasRows
        );
    }
    $formatted = array_filter($formatted, 'is_array');

    if ($formatted === []) {
        return null;
    }

    return [
        'runway_source' => $runwaySource,
        'source_reference' => $sourceReference,
        'effective_date' => $effectiveDate,
        'runways' => array_values($formatted),
    ];
}

/**
 * Build runway display payload for an airport.
 *
 * @param array<string, mixed> $airport
 * @param array{include_notam_closures?: bool, notam_closures?: array{aerodrome_closed: bool, closed_pair_designators: list<string>, closed_end_idents: list<string>}} $options
 * @return array{
 *   runway_source: ?string,
 *   source_reference: ?string,
 *   effective_date: ?string,
 *   runways: list<array<string, mixed>>
 * }|null
 */
function getRunwayDisplayForAirport(array $airport, ?string $airportId = null, array $options = []): ?array
{
    $includeNotamClosures = ($options['include_notam_closures'] ?? true) === true;
    $resolvedAirportId = $airportId ?? (string) ($airport['id'] ?? $airport['icao'] ?? '');
    $configFacts = runwayDisplayConfigFactsByRunwayId($airport);
    $nasrRecord = getNasrAirportForConfig($airport);
    $declination = runwayDisplayMagneticDeclinationDeg($airport);

    $notamClosures = [
        'aerodrome_closed' => false,
        'closed_pair_designators' => [],
        'closed_end_idents' => [],
    ];
    if ($includeNotamClosures && $resolvedAirportId !== '') {
        if (isset($options['notam_closures']) && is_array($options['notam_closures'])) {
            $notamClosures = $options['notam_closures'];
        } else {
            $notamClosures = getActiveRunwayNotamClosuresForAirport($resolvedAirportId, $airport);
        }
    }

    // Fused inventory first: the union of config/NASR/OurAirports for this
    // airport, served only while the artifact is fresh. A stale or missing
    // artifact falls through to the live resolver below, so degradation is
    // exactly status quo. NOTAM closures stay a live overlay either way.
    $explicitSurface = getConfigRunwaySurfaceOverride($airport);
    if ($resolvedAirportId !== '') {
        require_once __DIR__ . '/runway-fusion.php';
        $fusedEntry = runwayFusionEntryForAirport($resolvedAirportId, $GLOBALS['AVIATIONWX_CONFIG_PARSED_SHA'] ?? null);
        if ($fusedEntry !== null) {
            $fusedDisplay = runwayDisplayBuildFromFusedEntry(
                $fusedEntry,
                $configFacts,
                $notamClosures,
                $declination,
                $explicitSurface
            );
            if ($fusedDisplay !== null) {
                return $fusedDisplay;
            }
        }
    }

    $sourceRunways = [];
    $runwaySource = null;
    $sourceReference = null;
    $effectiveDate = null;

    if ($nasrRecord !== null) {
        $sourceRunways = nasrSelectRunwaysForDisplay($nasrRecord);
        if ($sourceRunways !== []) {
            $runwaySource = 'nasr';
            $sourceReference = 'FAA NASR';
            $effectiveDate = $nasrRecord['effective_date'] ?? null;
        }
    }

    $oaDisplayRunways = null;
    if ($resolvedAirportId !== '') {
        $oaDisplayRunways = loadOurAirportsDisplayRunwaysFromFileCache($resolvedAirportId, $airport);
    }

    if ($sourceRunways === [] && $oaDisplayRunways !== null && $oaDisplayRunways !== []) {
        $sourceRunways = $oaDisplayRunways;
        $runwaySource = 'ourairports';
        $sourceReference = 'OurAirports';
    }

    $configRunway = buildConfigRunwayForDensityAltitude($airport);
    if ($sourceRunways === [] && $configRunway !== null) {
        $sourceRunways = [$configRunway];
        $runwaySource = 'config';
        $sourceReference = 'Operator configuration';
    }

    // #465 parity: the top-level runway_surface applies to the pair the
    // operator's config row covers, the same pair the fused path's config
    // winner carries it on. Strict key match, so a lettered-drift pair
    // (config bare, NASR lettered) keeps its source surface here; pairs
    // with no config row are never touched.
    $configPairKey = '';
    if ($configRunway !== null) {
        $configPairKey = densityAltitudePerformanceNormalizeRunwayPairKey((string) ($configRunway['rwy_id'] ?? ''));
    }

    if ($sourceRunways === []) {
        return null;
    }

    $oaById = [];
    if (is_array($oaDisplayRunways)) {
        foreach ($oaDisplayRunways as $oaRow) {
            if (!is_array($oaRow)) {
                continue;
            }
            $key = densityAltitudePerformanceNormalizeRunwayPairKey((string) ($oaRow['rwy_id'] ?? ''));
            if ($key !== '') {
                $oaById[$key] = $oaRow;
            }
        }
    }

    $airportCalmWind = is_array($nasrRecord) && is_array($nasrRecord['calm_wind'] ?? null)
        ? $nasrRecord['calm_wind']
        : [];
    $formatted = [];
    foreach ($sourceRunways as $sourceRow) {
        if (!is_array($sourceRow)) {
            continue;
        }
        $rwyKey = densityAltitudePerformanceNormalizeRunwayPairKey((string) ($sourceRow['rwy_id'] ?? ''));
        $configRow = $configFacts[$rwyKey] ?? [];
        $oaRow = $oaById[$rwyKey] ?? [];
        $rowSource = $runwaySource ?? 'unknown';
        $overrideForPair = ($configPairKey !== '' && $rwyKey === $configPairKey) ? $explicitSurface : null;

        $row = runwayDisplayFormatRunwayRow(
            $sourceRow,
            $configRow,
            $airportCalmWind,
            $oaRow,
            $notamClosures,
            $rowSource,
            $declination,
            [],
            [],
            $overrideForPair
        );
        if ($row !== null) {
            $formatted[] = $row;
        }
    }

    if ($formatted === []) {
        return null;
    }

    return [
        'runway_source' => $runwaySource,
        'source_reference' => $sourceReference,
        'effective_date' => $effectiveDate,
        'runways' => $formatted,
    ];
}

/**
 * Strip one resolved runway row to static airport-metadata facts (no wind or NOTAM context).
 *
 * @param array<string, mixed> $row Resolved row from runwayDisplayFormatRunwayRow()
 * @return array<string, mixed>
 */
function runwayDisplayFormatRunwayFactsRow(array $row): array
{
    $facts = [
        'rwy_id' => $row['rwy_id'],
        'length_ft' => $row['length_ft'],
        'surface' => $row['surface'],
        'surface_code' => $row['surface_code'],
        'is_water' => !empty($row['is_water']),
        'lights' => $row['lights'],
        'closed' => $row['closed'],
        'is_helipad' => !empty($row['is_helipad']),
        'field_sources' => $row['field_sources'] ?? [],
        'ends' => [],
    ];

    if (isset($row['width_ft']) && is_numeric($row['width_ft'])) {
        $facts['width_ft'] = (int) $row['width_ft'];
    }

    foreach ($row['ends'] ?? [] as $end) {
        if (!is_array($end)) {
            continue;
        }
        $endId = $end['end_id'] ?? null;
        if (!is_string($endId) || $endId === '') {
            continue;
        }
        $endFacts = ['end_id' => $endId];
        if (isset($end['heading_mag']) && is_numeric($end['heading_mag'])) {
            $endFacts['heading_mag'] = (int) $end['heading_mag'];
        }
        $facts['ends'][] = $endFacts;
    }

    return $facts;
}

/**
 * Resolved static runway inventory for Public API airport metadata.
 *
 * Omits calm-wind designation, traffic notes, and NOTAM-derived closure (metadata
 * is cached longer than live weather). Source-record closed flags remain.
 *
 * @param array<string, mixed> $airport
 * @return array{
 *   runway_source: ?string,
 *   source_reference: ?string,
 *   effective_date: ?string,
 *   runways: list<array<string, mixed>>
 * }|null
 */
function formatRunwayFactsForAirportApi(array $airport, ?string $airportId = null): ?array
{
    $display = getRunwayDisplayForAirport($airport, $airportId, ['include_notam_closures' => false]);
    if ($display === null) {
        return null;
    }

    $runways = [];
    foreach ($display['runways'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $runways[] = runwayDisplayFormatRunwayFactsRow($row);
    }

    if ($runways === []) {
        return null;
    }

    return [
        'runway_source' => $display['runway_source'],
        'source_reference' => $display['source_reference'],
        'effective_date' => $display['effective_date'],
        'runways' => $runways,
    ];
}

/**
 * Attach runway_display to a weather API payload.
 *
 * @param array<string, mixed> $weather
 * @param array<string, mixed> $airport
 */
function attachRunwayDisplay(array $weather, array $airport, ?string $airportId = null): array
{
    $resolvedAirportId = $airportId ?? (string) ($airport['id'] ?? $airport['icao'] ?? '');
    $options = [];
    if ($resolvedAirportId !== '') {
        $options['notam_closures'] = getActiveRunwayNotamClosuresForAirport($resolvedAirportId, $airport);
    }

    $display = getRunwayDisplayForAirport($airport, $airportId, $options);
    if ($display !== null) {
        $weather['runway_display'] = $display;
    }

    return $weather;
}
