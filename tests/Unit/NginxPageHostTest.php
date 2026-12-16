<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/nginx-server-block-extract.php';

class NginxPageHostTest extends TestCase
{
    /**
     * Both the production vhosts and the self-host template serve pages
     * through a proxy hop, so the generic PHP location must forward the
     * public Host and scheme. Otherwise page scripts behind nginx see the
     * wrong canonical identity (links, redirects, cache keys).
     *
     * X-Forwarded-For differs by edge. Production sits behind Cloudflare and
     * appends to the incoming chain. The self-host template is a direct
     * edge, so it replaces the chain with the observed peer: clients must
     * not be able to pick the identity the Public API rate limiter keys on.
     */
    public function testGenericPhpLocation_BehindProxy_ForwardsPublicHostAndScheme(): void
    {
        $cases = [
            ['docker/nginx-prod.conf', '$proxy_add_x_forwarded_for'],
            ['docker/nginx.conf', '$remote_addr'],
        ];
        foreach ($cases as [$rel, $xff]) {
            $path = __DIR__ . '/../../' . $rel;
            $this->assertFileExists($path, "{$rel} must exist");
            $config = file_get_contents($path);
            $this->assertIsString($config);
            $block = nginx_extract_location_block($config, 'location ~* \.php$');
            $this->assertNotSame('', $block, "Generic PHP location not found in {$rel}");
            $this->assertStringContainsString('proxy_set_header Host $host;', $block, $rel);
            $this->assertStringContainsString('proxy_set_header X-Real-IP $remote_addr;', $block, $rel);
            $this->assertStringContainsString("proxy_set_header X-Forwarded-For {$xff};", $block, $rel);
            $this->assertStringContainsString('proxy_set_header X-Forwarded-Proto $scheme;', $block, $rel);
        }
    }
}
