<?php
/**
 * Regression tests for embed routing in the self-host nginx template
 * (docker/nginx.conf), where embeds are served on the main domain.
 *
 * Ensures Public API paths on the embed surface are not served via off-host
 * 301, which breaks cross-origin fetch() from third-party iframe origins
 * (CORS).
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/nginx-embed-vhost-verify.php';
require_once dirname(__DIR__, 2) . '/lib/nginx-server-block-extract.php';

class NginxEmbedVhostConfigTest extends TestCase
{
    /**
     * The self-host template serves embeds on the main domain, so it must
     * carry on-host Public API v1 routing (rewrite + location /v1/, no
     * off-host 301).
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
     * Scoped to the notam-map location.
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