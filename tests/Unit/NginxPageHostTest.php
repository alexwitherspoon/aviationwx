<?php

use PHPUnit\Framework\TestCase;

class NginxPageHostTest extends TestCase
{
    /**
     * Both the production vhosts and the self-host template serve pages
     * through a proxy hop, so the generic PHP location must forward the
     * public Host and scheme. Otherwise page scripts behind nginx see the
     * wrong canonical identity (links, redirects, cache keys).
     */
    public function testGenericPhpLocation_BehindProxy_ForwardsPublicHostAndScheme(): void
    {
        foreach (['docker/nginx-prod.conf', 'docker/nginx.conf'] as $rel) {
            $path = __DIR__ . '/../../' . $rel;
            $this->assertFileExists($path, "{$rel} must exist");
            $config = file_get_contents($path);
            $this->assertIsString($config);
            $pos = strpos($config, 'location ~* \.php$');
            $this->assertNotFalse($pos, "Generic PHP location not found in {$rel}");
            $block = substr($config, $pos, 500);
            $this->assertStringContainsString('proxy_set_header Host $host;', $block, $rel);
            $this->assertStringContainsString('proxy_set_header X-Real-IP $remote_addr;', $block, $rel);
            $this->assertStringContainsString('proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;', $block, $rel);
            $this->assertStringContainsString('proxy_set_header X-Forwarded-Proto $scheme;', $block, $rel);
        }
    }
}
