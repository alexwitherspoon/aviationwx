<?php
/**
 * Regression tests for docker/nginx-prod-http.conf, the production
 * http-context fragment: Cloudflare real_ip trust and the Public API CORS
 * allowlist.
 *
 * The fragment is mounted as conf.d/00-prod-http.conf and included inside the
 * http context of docker/nginx-main.conf. Ensures set_real_ip_from is present
 * for all Cloudflare CIDR ranges and real_ip_header is set to CF-Connecting-IP,
 * so nginx rewrites its $remote_addr variable to the real client IP before
 * proxying to Apache. (PHP's REMOTE_ADDR is set by Apache from its own TCP peer
 * and is unaffected by this change.)
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class NginxProdHttpConfigTest extends TestCase
{
    private static function prodHttpConfPath(): string
    {
        return dirname(__DIR__, 2) . '/docker/nginx-prod-http.conf';
    }

    private function readProdHttpConfig(): string
    {
        $path = self::prodHttpConfPath();
        $this->assertFileExists($path, 'docker/nginx-prod-http.conf must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);
        return $content;
    }

    /**
     * Find the matching closing brace for the http block, skipping single-quoted
     * strings and # comments so the log_format JSON braces are not miscounted.
     */
    private function findHttpBlockEnd(string $content, int $httpOpen): ?int
    {
        $depth = 0;
        $length = strlen($content);
        $inSingleQuote = false;
        $inComment = false;

        for ($i = $httpOpen; $i < $length; $i++) {
            $char = $content[$i];

            if ($inComment) {
                if ($char === "\n") {
                    $inComment = false;
                }
                continue;
            }
            if ($inSingleQuote) {
                if ($char === "'") {
                    $inSingleQuote = false;
                }
                continue;
            }
            if ($char === '#') {
                $inComment = true;
            } elseif ($char === "'") {
                $inSingleQuote = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * real_ip_header must trust Cloudflare's CF-Connecting-IP header.
     */
    public function testNginxProdHttpConf_RealIpHeader_UsesCloudflareHeader(): void
    {
        $content = $this->readProdHttpConfig();
        $this->assertStringContainsString(
            'real_ip_header CF-Connecting-IP',
            $content,
            'docker/nginx-prod-http.conf must set real_ip_header to CF-Connecting-IP'
        );
    }

    /**
     * Every Cloudflare IPv4 range must be listed as a trusted proxy.
     */
    public function testNginxProdHttpConf_HasAllCloudflareIPv4Ranges_AllRangesPresent(): void
    {
        $content = $this->readProdHttpConfig();
        $requiredRanges = [
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
        ];
        foreach ($requiredRanges as $range) {
            $this->assertMatchesRegularExpression(
                '/^\s*set_real_ip_from\s+' . preg_quote($range, '/') . '\s*;/m',
                $content,
                "docker/nginx-prod-http.conf must trust CF IPv4 range: {$range}"
            );
        }
    }

    /**
     * Every Cloudflare IPv6 range must be listed as a trusted proxy.
     */
    public function testNginxProdHttpConf_HasAllCloudflareIPv6Ranges_AllRangesPresent(): void
    {
        $content = $this->readProdHttpConfig();
        $requiredRanges = [
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
        ];
        foreach ($requiredRanges as $range) {
            $this->assertMatchesRegularExpression(
                '/^\s*set_real_ip_from\s+' . preg_quote($range, '/') . '\s*;/m',
                $content,
                "docker/nginx-prod-http.conf must trust CF IPv6 range: {$range}"
            );
        }
    }

    /**
     * The fragment holds http-context-only directives (set_real_ip_from, map),
     * which are legal only because nginx-main.conf includes conf.d/*.conf
     * inside its http block. If that include moves or disappears, the
     * fragment fails nginx -t.
     */
    public function testNginxMainConf_HttpBlockIncludesConfD_FragmentLoadsInHttpContext(): void
    {
        $path = dirname(__DIR__, 2) . '/docker/nginx-main.conf';
        $this->assertFileExists($path, 'docker/nginx-main.conf must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);

        $httpOpen = strpos($content, 'http {');
        $this->assertNotFalse($httpOpen, 'http block must be present');
        $httpEnd = $this->findHttpBlockEnd($content, $httpOpen);
        $this->assertNotNull($httpEnd, 'http block must be closed');

        $includePos = strpos($content, 'include /etc/nginx/conf.d/*.conf;');
        $this->assertNotFalse($includePos, 'conf.d include must be present');
        $this->assertGreaterThan($httpOpen, $includePos, 'conf.d include must be inside the http block');
        $this->assertLessThan($httpEnd, $includePos, 'conf.d include must be inside the http block');
    }

    /**
     * The split is one-directional: real_ip trust and the CORS allowlist live
     * in nginx-prod-http.conf, and the shared nginx-main.conf stays free of
     * them. Re-adding either here duplicates prod config; a duplicated map
     * fails nginx -t, but duplicated bare set_real_ip_from lines are legal and
     * silent, so the negative check keeps the shared file honest.
     */
    public function testNginxMainConf_SharedContext_StaysFreeOfProdHttpDirectives(): void
    {
        $path = dirname(__DIR__, 2) . '/docker/nginx-main.conf';
        $this->assertFileExists($path, 'docker/nginx-main.conf must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);

        // Ignore line-leading comments; only real directive lines count, so a
        // prose note about the split doesn't trip the guard.
        $code = preg_replace('/^[ \t]*#.*$/m', '', $content);

        foreach (['set_real_ip_from', '$cors_allow_origin'] as $directive) {
            $this->assertStringNotContainsString(
                $directive,
                $code,
                "docker/nginx-main.conf must not contain {$directive}; it belongs in docker/nginx-prod-http.conf"
            );
        }
    }
}
