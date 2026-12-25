<?php
/**
 * Public API - Bulk Station Power Endpoint
 *
 * GET /v1/station-power/bulk?airports=spfx,03s
 *
 * Returns rolling station power history for multiple off-grid airports in a
 * single request. When the airports parameter is omitted, every listed
 * airport that qualifies for station power is returned. There is no operator
 * filter: station power has no operator axis. maintenance controls whether
 * maintenance airports are included (excluded by default), matching
 * weather/bulk.
 *
 * Selection and payload construction are pure helpers so the endpoint logic
 * is unit-testable without an HTTP round trip.
 */

require_once __DIR__ . '/../../lib/public-api/middleware.php';
require_once __DIR__ . '/../../lib/public-api/response.php';
require_once __DIR__ . '/../../lib/public-api/config.php';
require_once __DIR__ . '/../../lib/public-api/station-power-format.php';
require_once __DIR__ . '/../../lib/station-power/history.php';
require_once __DIR__ . '/../../lib/config.php';
require_once __DIR__ . '/airports.php';

/**
 * Handle GET /v1/station-power/bulk request
 *
 * @param array $params Path parameters (empty for this endpoint)
 * @param array $context Request context from middleware
 */
function handleGetStationPowerBulk(array $params, array $context): void
{
    $maintenance = parsePublicApiOptionalBooleanQuery('maintenance') === true;

    $airportsParse = parseStationPowerBulkAirportList(
        $_GET['airports'] ?? null,
        getPublicApiBulkMaxAirports()
    );
    if (!$airportsParse['ok']) {
        sendPublicApiError(
            PUBLIC_API_ERROR_INVALID_REQUEST,
            $airportsParse['error'],
            400
        );
        return;
    }

    // Array-valued start/end fail the resolver's integer check; no separate
    // scalar guard needed.
    $window = resolveStationPowerWindow(
        $_GET['start'] ?? null,
        $_GET['end'] ?? null,
        getPublicApiStationPowerHistoryRetentionHours(),
        time()
    );
    if (!$window['ok']) {
        sendPublicApiError(
            PUBLIC_API_ERROR_INVALID_REQUEST,
            $window['error'],
            400
        );
        return;
    }

    $config = loadConfig();
    if ($config === null) {
        $config = ['airports' => []];
    }

    $errors = [];
    $candidates = resolveStationPowerBulkCandidates($config, $maintenance, $airportsParse['ids'], $errors);
    $requestedCount = count($candidates);

    [$stationPowerData, $returned] = buildStationPowerBulkPayload(
        $candidates,
        $window['start'],
        $window['end']
    );

    $meta = [
        'requested' => $requestedCount,
        'returned' => $returned,
        'units' => getPublicApiStationPowerUnits(),
    ];

    if (!empty($errors)) {
        $meta['errors'] = $errors;
    }

    // History changes as new buckets arrive: live cache headers, same as the
    // single-site endpoint and weather/bulk.
    sendPublicApiCacheHeaders('live');

    sendPublicApiSuccess(
        ['station_power' => $stationPowerData],
        $meta
    );
}

/**
 * Parse and cap the airports query parameter for a station power bulk request.
 *
 * Omitted or empty means all mode (null ids). Comma-separated ids are trimmed
 * and empties dropped. Messages match weather/bulk so clients see one
 * convention across bulk endpoints. Array input behaves as omitted, matching
 * weather/bulk.
 *
 * @param mixed $airportsParam Raw airports query value
 * @param int $maxAirports Maximum ids per request
 * @return array{ok: true, ids: list<string>|null}|array{ok: false, error: string}
 */
function parseStationPowerBulkAirportList($airportsParam, int $maxAirports): array
{
    if (!is_string($airportsParam) || trim($airportsParam) === '') {
        return ['ok' => true, 'ids' => null];
    }

    $requestedIds = [];
    foreach (explode(',', $airportsParam) as $rawId) {
        $trimmed = trim($rawId);
        if ($trimmed !== '') {
            $requestedIds[] = $trimmed;
        }
    }

    if (empty($requestedIds)) {
        return ['ok' => false, 'error' => 'No valid airport IDs provided'];
    }

    if (count($requestedIds) > $maxAirports) {
        return ['ok' => false, 'error' => 'Too many airports requested. Maximum is ' . $maxAirports];
    }

    return ['ok' => true, 'ids' => $requestedIds];
}

/**
 * Resolve the candidate airports for a station power bulk response.
 *
 * Explicit mode validates each requested id and reports id-level problems in
 * $errors. Missing, disabled, maintenance-excluded, and non-off-grid airports
 * all share the 'Airport not found' message, so errors cannot reveal which
 * sites run station power. All mode takes every enabled, listed airport that
 * qualifies for station power; non-qualifying airports are silently skipped,
 * not errors. Maintenance airports are excluded unless $includeMaintenance
 * is true, matching weather/bulk.
 *
 * @param array{airports?: array<string, mixed>} $config Loaded config
 * @param bool $includeMaintenance True when maintenance airports are allowed
 * @param list<string>|null $requestedIds Explicit airport ids, or null for all
 * @param array<string, string> $errors Populated with id-level error messages
 * @return array<string, array<string, mixed>> Airport id => config
 */
function resolveStationPowerBulkCandidates(array $config, bool $includeMaintenance, ?array $requestedIds, array &$errors): array
{
    $airports = $config['airports'] ?? [];

    if ($requestedIds !== null) {
        $candidates = [];
        $seen = [];
        foreach ($requestedIds as $rawId) {
            $airportId = validatePublicApiAirportId($rawId);
            if ($airportId === null) {
                $errors[$rawId] = 'Invalid airport ID format';
                continue;
            }
            if (isset($seen[$airportId])) {
                continue;
            }
            $seen[$airportId] = true;
            $airport = $airports[$airportId] ?? null;
            if (!is_array($airport) || !isAirportEnabled($airport)) {
                $errors[$rawId] = 'Airport not found';
                continue;
            }
            if (!$includeMaintenance && ($airport['maintenance'] ?? false) === true) {
                $errors[$rawId] = 'Airport not found';
                continue;
            }
            if (!shouldFetchStationPowerForAirport($airport)) {
                $errors[$rawId] = 'Airport not found';
                continue;
            }
            $candidates[$airportId] = $airport;
        }
        return $candidates;
    }

    $candidates = [];
    foreach ($airports as $airportId => $airport) {
        if (!is_string($airportId) || $airportId === '' || !is_array($airport) || !isAirportEnabled($airport)) {
            continue;
        }
        if (isAirportUnlisted($airport)) {
            continue;
        }
        if (!$includeMaintenance && ($airport['maintenance'] ?? false) === true) {
            continue;
        }
        if (!shouldFetchStationPowerForAirport($airport)) {
            continue;
        }
        $candidates[$airportId] = $airport;
    }

    return $candidates;
}

/**
 * Build the station power payload for the candidate airports.
 *
 * An airport whose ring file does not exist (never fetched) produces a null
 * entry rather than being dropped, matching weather/bulk's null-when-missing
 * convention. A ring file that exists but holds no buckets in the window
 * yields a payload with observation_count 0; a corrupt file degrades through
 * loadStationPowerHistory()'s default shape the same way. Entry timestamps
 * are the resolved window bounds, identical across entries.
 *
 * @param array<string, array<string, mixed>> $candidates Airport id => config
 * @param int $start Inclusive window start (unix seconds)
 * @param int $end Inclusive window end (unix seconds)
 * @return array{array<string, array<string, mixed>|null>, int}
 */
function buildStationPowerBulkPayload(array $candidates, int $start, int $end): array
{
    $stationPowerData = [];
    $returned = 0;

    foreach (array_keys($candidates) as $airportId) {
        if (!file_exists(getStationPowerHistoryCachePath($airportId))) {
            $stationPowerData[$airportId] = null;
            continue;
        }

        $ring = loadStationPowerHistory($airportId);
        $observations = formatStationPowerObservationsForApi($ring, $start, $end);

        $stationPowerData[$airportId] = [
            'provider' => isset($ring['provider']) && is_string($ring['provider'])
                ? $ring['provider']
                : null,
            'start_time' => gmdate('c', $start),
            'end_time' => gmdate('c', $end),
            'observation_count' => count($observations),
            'observations' => $observations,
        ];
        $returned++;
    }

    return [$stationPowerData, $returned];
}
