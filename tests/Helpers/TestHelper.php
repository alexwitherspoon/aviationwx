<?php
/**
 * Test Helper Functions
 */

/**
 * Create a test airport configuration
 */
function createTestAirport($overrides = []) {
    return array_merge([
        'name' => 'Test Airport',
        'icao' => 'TEST',
        'address' => 'Test City, State',
        'lat' => 45.0,
        'lon' => -122.0,
        'elevation_ft' => 100,
        'timezone' => 'America/Los_Angeles',
        'weather_sources' => [
            [
                'type' => 'tempest',
                'station_id' => '12345',
                'api_key' => 'test_key'
            ],
            [
                'type' => 'metar',
                'station_id' => 'KSPB'
            ]
        ],
        'webcams' => []
    ], $overrides);
}

/**
 * Create test weather data
 */
function createTestWeatherData($overrides = []) {
    return array_merge([
        'temperature' => 15.0,
        'temperature_f' => 59,
        'dewpoint' => 10.0,
        'dewpoint_f' => 50,
        'humidity' => 70,
        'pressure' => 30.12,
        'wind_speed' => 8,
        'wind_direction' => 230,
        'gust_speed' => 12,
        'gust_factor' => 4,
        'visibility' => 10.0,
        'ceiling' => null,
        'cloud_cover' => 'SCT',
        'precip_accum' => 0.0,
        'flight_category' => 'VFR',
        'density_altitude' => 1000,
        'pressure_altitude' => 500,
        'dewpoint_spread' => 5.0,
        'last_updated' => time(),
        'last_updated_iso' => date('c')
    ], $overrides);
}

/**
 * Assert weather API response structure
 */
function assertWeatherResponse($response) {
    PHPUnit\Framework\Assert::assertIsArray($response);
    PHPUnit\Framework\Assert::assertArrayHasKey('success', $response);
    
    if ($response['success']) {
        PHPUnit\Framework\Assert::assertArrayHasKey('weather', $response);
        $weather = $response['weather'];
        
        // Check required fields
        $requiredFields = ['temperature', 'wind_speed', 'flight_category'];
        foreach ($requiredFields as $field) {
            PHPUnit\Framework\Assert::assertArrayHasKey($field, $weather, "Missing required field: $field");
        }
        
        // Validate flight category
        if (isset($weather['flight_category'])) {
            PHPUnit\Framework\Assert::assertContains(
                $weather['flight_category'],
                ['VFR', 'MVFR', 'IFR', 'LIFR', null],
                'Invalid flight category'
            );
        }
    } else {
        PHPUnit\Framework\Assert::assertArrayHasKey('error', $response);
    }
}

/**
 * NOTAM start/end UTC strings on the current UTC calendar day, after `now` when a later instant exists.
 *
 * Used by NOTAM unit tests so "upcoming_today" is stable (avoids midnight rollover and avoids
 * fixed clock times that become "expired" later in the day). Slot paths use future times; the
 * integer-timestamp fallback clamps to 23:59:59 UTC today. If the clock is already at the last
 * second of the UTC day, both times may equal 23:59:59 UTC (no remaining future second that day).
 *
 * @return array{start_time_utc: string, end_time_utc: string}
 */
function notamTestTimesUpcomingLaterTodayUtc(): array
{
    $tz = new DateTimeZone('UTC');
    $now = new DateTimeImmutable('now', $tz);
    $todayEnd = $now->setTime(23, 59, 59);

    $slots = [
        [14, 0, 14, 30],
        [18, 0, 18, 30],
        [21, 0, 21, 30],
        [23, 0, 23, 30],
        [23, 40, 23, 58],
    ];

    foreach ($slots as [$sh, $sm, $eh, $em]) {
        $start = $now->setTime($sh, $sm, 0);
        $end = $now->setTime($eh, $em, 0);
        if ($start > $now && $end > $start && $end <= $todayEnd) {
            return [
                'start_time_utc' => gmdate('Y-m-d\TH:i:s\Z', $start->getTimestamp()),
                'end_time_utc' => gmdate('Y-m-d\TH:i:s\Z', $end->getTimestamp()),
            ];
        }
    }

    // Fallback: clamp with integer timestamps so +N seconds never rolls into the next UTC day
    $nowTs = $now->getTimestamp();
    $todayEndTs = $todayEnd->getTimestamp();
    $startTs = min($nowTs + 3, $todayEndTs);
    $endTs = min(max($startTs + 1, $nowTs + 12), $todayEndTs);
    if ($endTs <= $startTs) {
        $endTs = $startTs;
    }
    if ($startTs <= $nowTs) {
        $startTs = $todayEndTs;
        $endTs = $todayEndTs;
    }

    return [
        'start_time_utc' => gmdate('Y-m-d\TH:i:s\Z', $startTs),
        'end_time_utc' => gmdate('Y-m-d\TH:i:s\Z', $endTs),
    ];
}

/**
 * NOTAM start/end UTC strings for a restriction active right now: starts one
 * hour before now, ends two hours after. Companion to
 * notamTestTimesUpcomingLaterTodayUtc() for tests that serve or classify a
 * record and need the window open at any run time, so a fixture window cannot
 * expire on the calendar.
 *
 * @return array{start_time_utc: string, end_time_utc: string}
 */
function notamTestTimesActiveNowUtc(): array
{
    $now = time();
    return [
        'start_time_utc' => gmdate('Y-m-d\TH:i:s\Z', $now - 3600),
        'end_time_utc' => gmdate('Y-m-d\TH:i:s\Z', $now + 7200),
    ];
}

/**
 * Rebase the GML validity window in AIXM NOTAM content onto the current time,
 * so a fixture with fixed start/end dates cannot expire during a test run.
 *
 * Replaces the gml:beginPosition and gml:endPosition values with the
 * active-now window from notamTestTimesActiveNowUtc(). Works on raw AIXM XML
 * and on the JSON envelope that embeds AIXM XML strings.
 *
 * @param string $content Raw AIXM XML or a JSON envelope embedding it
 * @return string Content with the validity window rebased onto now
 */
function notamAixmFixtureWithActiveValidityWindow(string $content): string
{
    $times = notamTestTimesActiveNowUtc();

    // Stop at the next "<" so the rebase survives JSON-escaped closing tags
    // (json_encode default emits <\/); the closing tag is left untouched.
    $rewritten = preg_replace(
        '/<gml:beginPosition>[^<]*/',
        '<gml:beginPosition>' . $times['start_time_utc'],
        $content
    ) ?? $content;

    return preg_replace(
        '/<gml:endPosition>[^<]*/',
        '<gml:endPosition>' . $times['end_time_utc'],
        $rewritten
    ) ?? $rewritten;
}

