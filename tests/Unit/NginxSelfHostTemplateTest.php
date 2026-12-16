<?php
/**
 * Regression tests for docker/nginx.conf, the self-host nginx template.
 *
 * The template ships in the public repo and must stay generic: no production
 * domains or CDN specifics, and it must proxy to the compose web service
 * (web:80) so 'docker compose up' serves immediately on a plain domain.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class NginxSelfHostTemplateTest extends TestCase
{
    private static function templatePath(): string
    {
        return dirname(__DIR__, 2) . '/docker/nginx.conf';
    }

    private function readTemplate(): string
    {
        $path = self::templatePath();
        $this->assertFileExists($path, 'docker/nginx.conf must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);
        return $content;
    }

    /**
     * No production deployment literals: the template is copied and edited by
     * self-hosters, so aviationwx.org vhosts, the production upstream, and
     * Cloudflare specifics would be wrong (and leaky) defaults.
     */
    public function testTemplate_NoProductionDomainLiterals(): void
    {
        $content = $this->readTemplate();
        $forbidden = [
            'aviationwx.org',
            'localhost:8080',
            'cloudflareinsights',
            'CF-Connecting-IP',
        ];
        foreach ($forbidden as $literal) {
            $this->assertStringNotContainsString(
                $literal,
                $content,
                "docker/nginx.conf must not contain production literal: {$literal}"
            );
        }
    }

    /**
     * Proxy target is the compose web service by DNS name, not a hardcoded
     * production upstream.
     */
    public function testTemplate_ProxyTarget_UsesComposeWebService(): void
    {
        $content = $this->readTemplate();
        $this->assertStringContainsString(
            'proxy_pass http://web:80;',
            $content,
            'docker/nginx.conf must proxy to the compose web service'
        );
    }

    /**
     * The default server answers on port 80 with server_name _, so the
     * template serves immediately after 'docker compose up' before a domain
     * is assigned.
     */
    public function testTemplate_DefaultServer_ListensOnPort80CatchAll(): void
    {
        $content = $this->readTemplate();
        $this->assertMatchesRegularExpression('/listen\s+80\s+default_server\s*;/', $content);
        $this->assertMatchesRegularExpression('/server_name\s+_;\s*$|^server_name\s+_;/m', $content);
    }

    /**
     * Exploit-pattern blocks run at server level, ahead of every location
     * including the PHP handler.
     */
    public function testTemplate_ExploitBlocks_BeforePhpLocation(): void
    {
        $content = $this->readTemplate();
        $phpPos = strpos($content, 'location ~* \.php$');
        $this->assertNotFalse($phpPos, 'Generic PHP location not found');

        $shellshockPos = strpos($content, '\(\)\s*\{\s*:\s*;\s*\};');
        $exploitPos = strpos($content, '(bash|wget|curl).*sh');
        $this->assertNotFalse($shellshockPos, 'Shellshock block not found');
        $this->assertNotFalse($exploitPos, 'Exploit pattern block not found');

        $this->assertLessThan($phpPos, $shellshockPos);
        $this->assertLessThan($phpPos, $exploitPos);
    }

    /**
     * Framing stays same-origin by default and relaxes for any request
     * carrying render=1, via the $frame_ancestors map. The embed widget
     * URL adds embed and airport on top of that.
     */
    public function testTemplate_FramingMap_PerRequestFrameAncestors(): void
    {
        $content = $this->readTemplate();
        $this->assertStringContainsString('map $arg_render $frame_ancestors', $content);
        $this->assertStringContainsString('frame-ancestors $frame_ancestors', $content);
    }
}
