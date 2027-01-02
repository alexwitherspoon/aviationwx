<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/sitemap.php';

/**
 * The sitemap host gate decides which HTTP hosts get the XML sitemap. It must be
 * domain-agnostic: the authoritative host is the configured base_domain, never a
 * hardcoded value, so a self-hosted deployment serves its own sitemap instead of
 * aviationwx.org's. These cases pass an explicit base_domain to prove the
 * decision follows config rather than a literal domain.
 */
class SitemapHostGateTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function hostGateProvider(): array
    {
        $base = 'example.com';

        return [
            // Apex and www of the configured base domain are authoritative.
            'apex of base domain' => ['example.com', $base, true],
            'www of base domain' => ['www.example.com', $base, true],
            'apex uppercase' => ['EXAMPLE.COM', $base, true],

            // Everything else is not, to keep a single authoritative sitemap.
            'airport subdomain' => ['kspb.example.com', $base, false],
            'feature subdomain' => ['guides.example.com', $base, false],
            'foreign domain' => ['other.test', $base, false],
            'aviationwx.org is foreign here' => ['aviationwx.org', $base, false],
            'empty host' => ['', $base, false],

            // Normalization matches the airport-subdomain resolver: a trailing
            // port and a trailing FQDN dot are dropped before the comparison.
            'apex with port' => ['example.com:8080', $base, true],
            'apex with trailing dot' => ['example.com.', $base, true],
            'apex with dot and port' => ['example.com.:8080', $base, true],
            'subdomain with port stays false' => ['kspb.example.com:8080', $base, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostGateProvider')]
    public function testShouldServeSitemapForHost_FollowsBaseDomain(
        string $host,
        string $baseDomain,
        bool $expected
    ): void {
        $this->assertSame(
            $expected,
            shouldServeSitemapForHost($host, $baseDomain),
            "host={$host} base={$baseDomain} expected=" . var_export($expected, true)
        );
    }

    /**
     * The aviationwx.org deployment behaves exactly as before: its own apex and
     * www are authoritative, subdomains are not.
     */
    public function testShouldServeSitemapForHost_AviationwxOrgUnchanged(): void
    {
        $this->assertTrue(shouldServeSitemapForHost('aviationwx.org', 'aviationwx.org'));
        $this->assertTrue(shouldServeSitemapForHost('www.aviationwx.org', 'aviationwx.org'));
        $this->assertFalse(shouldServeSitemapForHost('kspb.aviationwx.org', 'aviationwx.org'));
    }

    /**
     * URL generation is wired to getBaseDomain(), not a literal domain. In the
     * test environment base_domain is aviationwx.org, so the homepage loc must
     * equal https://{base_domain}/ and every generated page loc must live on the
     * apex or a subdomain of the configured base domain.
     */
    public function testGetSitemapUrls_BuiltFromConfiguredBaseDomain(): void
    {
        $baseDomain = getBaseDomain();
        $urls = getSitemapUrls();

        $this->assertNotEmpty($urls['main'], 'sitemap main category should be populated');
        $this->assertSame(
            'https://' . $baseDomain . '/',
            $urls['main'][0]['loc'],
            'homepage loc must be built from the configured base_domain'
        );

        foreach (['main', 'airports', 'guides', 'tools', 'legal'] as $category) {
            foreach ($urls[$category] as $url) {
                $host = parse_url($url['loc'], PHP_URL_HOST);
                $this->assertIsString($host, "loc {$url['loc']} has no host");
                $this->assertTrue(
                    $host === $baseDomain || str_ends_with($host, '.' . $baseDomain),
                    "loc host {$host} is not the apex or a subdomain of {$baseDomain}"
                );
            }
        }
    }
}