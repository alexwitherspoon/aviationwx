<?php

declare(strict_types=1);

namespace AviationWx\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/config.php';

/**
 * Unit tests for resolveAirportIdentifierFromHost() (lib/config.php).
 *
 * Issue #500: with a three-label base_domain on a production TLD host the
 * apex fell into the 3+ part fallback and resolved to the first label as
 * an airport id, 404ing the site. The configured base_domain and its www
 * alias must never resolve to an airport, while real airport subdomains
 * and the two-label production path stay intact.
 */
final class AirportHostResolutionTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('hostResolutionProvider')]
    public function testHostResolution(string $host, string $baseDomain, bool $isProduction, ?string $expected): void
    {
        $this->assertSame(
            $expected,
            resolveAirportIdentifierFromHost($host, $baseDomain, $isProduction),
            sprintf('Host %s with base_domain %s (production: %s)', $host, $baseDomain, $isProduction ? 'yes' : 'no')
        );
    }

    /**
     * Host, base_domain, production flag, expected airport id. Null means
     * the host is not an airport request.
     *
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string|null}>
     */
    public static function hostResolutionProvider(): array
    {
        return [
            // Issue #500: three-label base_domain on a production TLD host.
            'three_label_apex_is_the_site_not_an_airport' => ['weather.myairport.com', 'weather.myairport.com', true, null],
            'three_label_www_apex_is_the_site_not_an_airport' => ['www.weather.myairport.com', 'weather.myairport.com', true, null],
            'three_label_base_domain_airport_subdomain_resolves' => ['kspb.weather.myairport.com', 'weather.myairport.com', true, 'kspb'],

            // Two-label production path (aviationwx.org) stays intact.
            'two_label_apex_is_not_an_airport' => ['aviationwx.org', 'aviationwx.org', true, null],
            'two_label_www_is_not_an_airport' => ['www.aviationwx.org', 'aviationwx.org', true, null],
            'two_label_airport_subdomain_resolves' => ['kspb.aviationwx.org', 'aviationwx.org', true, 'kspb'],
            'deeper_host_falls_back_to_the_first_label' => ['foo.bar.aviationwx.org', 'aviationwx.org', true, 'foo'],
            'foreign_domain_falls_back_to_the_first_label' => ['kspb.other-domain.com', 'aviationwx.org', true, 'kspb'],
            'foreign_domain_non_airport_subdomain_is_excluded' => ['guides.other-domain.com', 'aviationwx.org', true, null],

            // The fallback only fires at 3+ parts. Two-part hosts, foreign
            // or not, are too short to parse and stay the homepage.
            'two_part_foreign_host_is_too_short_to_fall_back' => ['kspb.org', 'aviationwx.org', true, null],
            'two_part_generic_host_is_too_short_to_fall_back' => ['foo.com', 'aviationwx.org', true, null],

            // The exclusion list guards the 3+ part fallback only. On
            // base_domain a feature label matches the subdomain pattern and
            // resolves; index.php routes feature subdomains before the
            // helper is ever called with them.
            'feature_label_on_base_domain_resolves' => ['guides.aviationwx.org', 'aviationwx.org', true, 'guides'],

            // Host normalization: case, port, whitespace, trailing dot.
            'host_is_case_insensitive' => ['KSPB.AviationWx.ORG', 'aviationwx.org', true, 'kspb'],
            'port_is_stripped_before_parsing' => ['kspb.aviationwx.org:8080', 'aviationwx.org', true, 'kspb'],
            'surrounding_whitespace_is_ignored' => [' kspb.aviationwx.org ', 'aviationwx.org', true, 'kspb'],
            'trailing_dot_subdomain_resolves' => ['kspb.aviationwx.org.', 'aviationwx.org', true, 'kspb'],
            'trailing_dot_apex_is_the_site_not_an_airport' => ['weather.myairport.com.', 'weather.myairport.com', true, null],
            'trailing_dot_and_port_subdomain_resolves' => ['kspb.aviationwx.org.:8080', 'aviationwx.org', true, 'kspb'],
            'trailing_dot_and_port_apex_is_the_site_not_an_airport' => ['weather.myairport.com.:8080', 'weather.myairport.com', true, null],

            // Local development hosts only skip parsing outside production.
            'localhost_is_not_an_airport_outside_production' => ['localhost', 'aviationwx.org', false, null],
            'loopback_ipv4_is_not_an_airport_outside_production' => ['127.0.0.1', 'aviationwx.org', false, null],
            'lan_ipv4_is_not_an_airport_outside_production' => ['192.168.1.5', 'aviationwx.org', false, null],
            'ipv6_loopback_is_not_an_airport_outside_production' => ['[::1]', 'aviationwx.org', false, null],
            'bare_base_domain_is_not_an_airport_outside_production' => ['myairport.org', 'myairport.org', false, null],
        ];
    }
}
