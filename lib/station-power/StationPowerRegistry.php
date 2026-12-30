<?php
/**
 * Resolves station_power.provider to a fetch implementation.
 */

declare(strict_types=1);

require_once __DIR__ . '/provider/VrmStationPowerProvider.php';

final class StationPowerRegistry
{
    public const PROVIDER_VRM = 'vrm';

    /**
     * Fetch canonical station power snapshot for the given airport config block.
     *
     * Snapshot-only view; fetchWithHistory returns the same snapshot plus ring
     * history buckets without changing this contract.
     *
     * @param array<string,mixed> $stationPower Airport `station_power` object (provider + config + battery)
     * @param string|null $airportTimezone PHP timezone id (e.g. from airport `timezone`) for local-day energy
     * @return array<string,mixed>|null
     * @throws StationPowerVrmThrottledException propagates from the provider on a local rate-limit throttle
     */
    public static function fetchCanonical(array $stationPower, ?string $airportTimezone = null): ?array
    {
        $provider = isset($stationPower['provider']) && is_string($stationPower['provider'])
            ? $stationPower['provider']
            : '';
        $config = isset($stationPower['config']) && is_array($stationPower['config'])
            ? $stationPower['config']
            : [];
        $battery = isset($stationPower['battery']) && is_array($stationPower['battery'])
            ? $stationPower['battery']
            : null;

        if ($provider === self::PROVIDER_VRM) {
            return VrmStationPowerProvider::fetchCanonical($config, $airportTimezone, $battery);
        }

        return null;
    }

    /**
     * Fetch canonical station power snapshot plus rolling ring history buckets.
     *
     * Returns null when no provider matches or the upstream fetch fails hard;
     * callers retain prior cache and prior ring in that case. A provider-local
     * rate-limit throttle is not a hard failure: it propagates as
     * StationPowerVrmThrottledException so the worker can skip (exit 2) instead
     * of counting the fetch as failed.
     *
     * @param array<string,mixed> $stationPower Airport `station_power` object (provider + config + battery)
     * @param string|null $airportTimezone PHP timezone id (e.g. from airport `timezone`) for local-day energy
     * @return array{provider: string, canonical: array<string,mixed>, history_buckets: array<int,array<string,mixed>>, installation_id: int}|null
     * @throws StationPowerVrmThrottledException
     */
    public static function fetchWithHistory(array $stationPower, ?string $airportTimezone = null): ?array
    {
        $provider = isset($stationPower['provider']) && is_string($stationPower['provider'])
            ? $stationPower['provider']
            : '';
        $config = isset($stationPower['config']) && is_array($stationPower['config'])
            ? $stationPower['config']
            : [];
        $battery = isset($stationPower['battery']) && is_array($stationPower['battery'])
            ? $stationPower['battery']
            : null;

        if ($provider === self::PROVIDER_VRM) {
            $result = VrmStationPowerProvider::fetchWithHistory($config, $airportTimezone, $battery);
            if ($result === null) {
                return null;
            }

            return [
                'provider' => $provider,
                'canonical' => $result['canonical'],
                'history_buckets' => $result['history_buckets'],
                'installation_id' => $result['installation_id'],
            ];
        }

        return null;
    }

    /**
     * Whether the shared credential breaker for this station_power block is
     * open. Only VRM coordinates on a credential today; other providers and
     * missing credentials report closed so the fetch proceeds (or fails on
     * its own config validation).
     *
     * @param array<string,mixed> $stationPower Airport `station_power` object (provider + config)
     */
    public static function credentialBreakerOpen(array $stationPower): bool
    {
        $provider = isset($stationPower['provider']) && is_string($stationPower['provider'])
            ? $stationPower['provider']
            : '';
        if ($provider !== self::PROVIDER_VRM) {
            return false;
        }

        $config = isset($stationPower['config']) && is_array($stationPower['config'])
            ? $stationPower['config']
            : [];
        $token = isset($config['access_token']) && is_string($config['access_token'])
            ? $config['access_token']
            : '';
        if ($token === '') {
            return false;
        }

        return VrmStationPowerProvider::isCredentialBreakerOpen($token);
    }
}
