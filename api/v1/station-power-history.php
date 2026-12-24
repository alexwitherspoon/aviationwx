<?php
/**
 * Public API - Get Station Power History Endpoint
 *
 * GET /v1/airports/{id}/station-power/history
 *
 * Returns the rolling 15-minute DC power history for an off-grid airport,
 * from the same ring the station power worker maintains. Availability
 * follows the station power fetch gate (limited availability plus a
 * configured provider); there is no separate enablement flag.
 *
 * Query parameters:
 * - start: Window start, unix seconds on the 900-second bucket grid
 *   (optional; default is one retention period before the default end)
 * - end: Window end, unix seconds (optional; default is the current
 *   15-minute bucket start)
 */

require_once __DIR__ . '/../../lib/public-api/middleware.php';
require_once __DIR__ . '/../../lib/public-api/response.php';
require_once __DIR__ . '/../../lib/public-api/config.php';
require_once __DIR__ . '/../../lib/public-api/station-power-format.php';
require_once __DIR__ . '/../../lib/station-power/history.php';
require_once __DIR__ . '/../../lib/config.php';

/**
 * Handle GET /v1/airports/{id}/station-power/history request
 *
 * @param array $params Path parameters [0 => airport_id]
 * @param array $context Request context from middleware
 */
function handleGetStationPowerHistory(array $params, array $context): void
{
    $airportId = validatePublicApiAirportId($params[0] ?? '');

    if ($airportId === null) {
        sendPublicApiError(
            PUBLIC_API_ERROR_INVALID_REQUEST,
            'Invalid airport ID format',
            400
        );
        return;
    }

    $airport = getPublicApiAirport($airportId);

    // A missing airport and an airport that does not qualify for station
    // power share one 404, so neither response reveals which airports run
    // off-grid power.
    if ($airport === null || !shouldFetchStationPowerForAirport($airport)) {
        sendPublicApiError(
            PUBLIC_API_ERROR_AIRPORT_NOT_FOUND,
            'Airport not found',
            404
        );
        return;
    }

    // Array-valued query params (start[]=1) fail the resolver's integer
    // check; no separate scalar guard needed.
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

    $ring = loadStationPowerHistory($airportId);
    $observations = formatStationPowerObservationsForApi($ring, $window['start'], $window['end']);

    $meta = [
        'airport_id' => $airportId,
        'airport_name' => $airport['name'] ?? '',
        'start_time' => gmdate('c', $window['start']),
        'end_time' => gmdate('c', $window['end']),
        'observation_count' => count($observations),
        'provider' => isset($ring['provider']) && is_string($ring['provider'])
            ? $ring['provider']
            : null,
        'units' => getPublicApiStationPowerUnits(),
        'updated_at' => isset($ring['updated_at']) && is_numeric($ring['updated_at'])
            ? gmdate('c', (int) $ring['updated_at'])
            : null,
    ];

    // History changes as new buckets arrive: live cache headers, same as
    // weather history.
    sendPublicApiCacheHeaders('live');

    sendPublicApiSuccess(
        ['observations' => $observations],
        $meta
    );
}
