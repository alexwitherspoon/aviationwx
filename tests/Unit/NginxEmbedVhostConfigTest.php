<?php
/**
 * Regression tests for embed routing in docker/nginx-prod.conf
 * (embed.aviationwx.org) and docker/nginx.conf (self-host template, where
 * embeds are served on the main domain).
 *
 * Ensures Public API paths on the embed surface are not served via off-host
 * 301, which breaks cross-origin fetch() from third-party iframe origins
 * (CORS).
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/nginx-embed-vhost-verify.php';

class NginxEmbedVhostConfigTest extends TestCase
{
    /**
     * Path to nginx config relative to repository root.
     *
     * @return string Absolute filesystem path
     */
    private static function nginxConfPath(): string
    {
        return dirname(__DIR__, 2) . '/docker/nginx-prod.conf';
    }

    /**
     * Embed vhost must proxy Public API v1 through router.php on-host (no off-host 301).
     */
    public function testEmbedVhostPublicApiV1Routing(): void
    {
        $path = self::nginxConfPath();
        $this->assertFileExists($path, 'docker/nginx-prod.conf must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $block = nginx_extract_embed_aviationwx_server_block($content);
        $errors = nginx_verify_embed_server_block_public_api_v1($block);
        $this->assertSame(
            [],
            $errors,
            $errors !== [] ? implode('; ', $errors) : ''
        );
    }

    /**
     * Production nginx should block cross-site fetches to the internal map layer before PHP.
     * Scoped to the notam-map location: the user-agent guards elsewhere in
     * the file also return 403 and would satisfy a whole-file assertion.
     */
    public function testMainSiteServerBlockIncludesNotamMapCrossSite403(): void
    {
        $path = self::nginxConfPath();
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $block = nginx_extract_location_block($content, 'location = /api/notam-map.php');
        $this->assertNotSame('', $block, 'notam-map location not found in docker/nginx-prod.conf');
        $this->assertStringContainsString('$http_sec_fetch_site', $block);
        $this->assertStringContainsString('cross-site', $block);
        $this->assertStringContainsString('return 403', $block);
    }

    /**
     * The self-host template serves embeds on the main domain, so it must
     * carry the same on-host Public API v1 routing (rewrite + location
     * /v1/, no off-host 301).
     */
    public function testSelfHostTemplate_PublicApiV1Routing_ServedOnHost(): void
    {
        $path = dirname(__DIR__, 2) . '/docker/nginx.conf';
        $this->assertFileExists($path, 'docker/nginx.conf must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $errors = nginx_verify_embed_server_block_public_api_v1($content);
        $this->assertSame(
            [],
            $errors,
            $errors !== [] ? implode('; ', $errors) : ''
        );
    }

    /**
     * The self-host template keeps the NOTAM map cross-site guard.
     * Scoped to the notam-map location (see the production sibling).
     */
    public function testSelfHostTemplate_NotamMapCrossSiteGuard_Returns403(): void
    {
        $path = dirname(__DIR__, 2) . '/docker/nginx.conf';
        $this->assertFileExists($path, 'docker/nginx.conf must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $block = nginx_extract_location_block($content, 'location = /api/notam-map.php');
        $this->assertNotSame('', $block, 'notam-map location not found in docker/nginx.conf');
        $this->assertStringContainsString('$http_sec_fetch_site', $block);
        $this->assertStringContainsString('cross-site', $block);
        $this->assertStringContainsString('return 403', $block);
    }
}
