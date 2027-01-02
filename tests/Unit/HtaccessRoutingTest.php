<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Contract tests for the document-root .htaccess.
 *
 * The .htaccess is live routing inside the shipped container: the php:apache
 * base image enables AllowOverride on /var/www/, so a hardcoded host here is a
 * real bug for self-hosters, not a comment. These assertions pin the
 * generalization: no hardcoded domain, host-based routing delegated to PHP, and
 * the sitemap route present but not gated on a specific host.
 */
class HtaccessRoutingTest extends TestCase
{
    private string $htaccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->htaccess = dirname(__DIR__, 2) . '/.htaccess';
        $this->assertFileExists($this->htaccess);
    }

    private function contents(): string
    {
        $raw = file_get_contents($this->htaccess);
        $this->assertIsString($raw);

        return $raw;
    }

    /**
     * The point of the change: no host is hardcoded anywhere in the routing
     * file. Airport and feature subdomain resolution lives in PHP
     * (resolveAirportIdentifierFromHost + getBaseDomain), which is
     * domain-agnostic, so .htaccess must not name any specific domain.
     */
    public function testHtaccess_HasNoHardcodedDomain(): void
    {
        $this->assertStringNotContainsString(
            'aviationwx.org',
            $this->contents(),
            '.htaccess must not hardcode any host; routing is domain-agnostic'
        );
    }

    /**
     * No host-conditional rewrite remains. Every rewrite must be path-based so
     * behavior does not depend on which domain serves the request.
     */
    public function testHtaccess_HasNoHostConditionalRewrites(): void
    {
        $this->assertStringNotContainsString(
            'HTTP_HOST',
            $this->contents(),
            '.htaccess must not branch on the Host header; host routing is in PHP'
        );
    }

    /**
     * The sitemap route is present and unconditional. Combined with the
     * no-HTTP_HOST assertion above, this proves sitemap.xml is routed to the
     * generator on every host and the generator itself decides authority.
     */
    public function testHtaccess_RoutesSitemapToGenerator(): void
    {
        $contents = $this->contents();

        $this->assertStringContainsString(
            'RewriteRule ^sitemap',
            $contents,
            'sitemap.xml must route to the sitemap generator'
        );
        $this->assertStringContainsString(
            'api/sitemap.php',
            $contents,
            'the sitemap route must point at api/sitemap.php'
        );
    }

    /**
     * The old hardcoded airport-subdomain rewrite is gone. Airport resolution is
     * delegated to index.php, so .htaccess must not rewrite to index.php with an
     * airport parameter derived from the host.
     */
    public function testHtaccess_DelegatesAirportSubdomainsToPhp(): void
    {
        $this->assertStringNotContainsString(
            'index.php?airport=',
            $this->contents(),
            'airport subdomain rewrite must be delegated to PHP, not .htaccess'
        );
    }
}