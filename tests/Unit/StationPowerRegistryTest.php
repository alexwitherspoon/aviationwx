<?php
/**
 * Unit tests: station power provider dispatch seam.
 *
 * No-network paths only: unknown providers and missing credentials must fail
 * cleanly so the worker retains prior cache and prior ring.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/StationPowerRegistry.php';

final class StationPowerRegistryTest extends TestCase
{
    public function testFetchCanonicalUnknownProviderReturnsNull(): void
    {
        $this->assertNull(StationPowerRegistry::fetchCanonical(['provider' => 'nope', 'config' => []]));
    }

    public function testFetchWithHistoryUnknownProviderReturnsNull(): void
    {
        $this->assertNull(StationPowerRegistry::fetchWithHistory(['provider' => 'nope', 'config' => []]));
    }

    public function testFetchCanonicalVrmWithoutCredentialsReturnsNull(): void
    {
        $this->assertNull(StationPowerRegistry::fetchCanonical([
            'provider' => StationPowerRegistry::PROVIDER_VRM,
            'config' => [],
        ]));
    }

    public function testFetchWithHistoryVrmWithoutCredentialsReturnsNull(): void
    {
        // The provider checks installation_id and token before any HTTP call.
        $this->assertNull(StationPowerRegistry::fetchWithHistory([
            'provider' => StationPowerRegistry::PROVIDER_VRM,
            'config' => [],
        ]));
    }
}