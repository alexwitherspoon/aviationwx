<?php
/**
 * Contract test for the nginx service in docker/docker-compose.prod.yml.
 *
 * The three prod nginx files reach the container as bind mounts by path. Every
 * other nginx test reads the repo files directly, so dropping or renaming a
 * mount line passes CI and only fails on the production server, where nginx
 * -t rejects the container after the deploy rsync has already landed. This
 * pins the source-to-target pairs so a broken mount is caught in PR CI.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class NginxProdComposeTest extends TestCase
{
    private static function prodComposePath(): string
    {
        return dirname(__DIR__, 2) . '/docker/docker-compose.prod.yml';
    }

    private function readProdCompose(): string
    {
        $path = self::prodComposePath();
        $this->assertFileExists($path, 'docker/docker-compose.prod.yml must exist');
        $content = file_get_contents($path);
        $this->assertIsString($content);
        return $content;
    }

    /**
     * Each prod nginx file must be mounted at the path nginx actually loads.
     * Targets matter as much as sources: conf.d/*.conf parses in alphabetical
     * order, so 00-prod-http.conf keeps its 00- prefix to define
     * $cors_allow_origin before default.conf references it.
     */
    public function testNginxServiceVolumes_ProdNginxFiles_MountedAtLoadPaths(): void
    {
        $content = $this->readProdCompose();
        $expectedMounts = [
            '../docker/nginx-main.conf:/etc/nginx/nginx.conf:ro',
            '../docker/nginx-prod-http.conf:/etc/nginx/conf.d/00-prod-http.conf:ro',
            '../docker/nginx-prod.conf:/etc/nginx/conf.d/default.conf:ro',
        ];
        foreach ($expectedMounts as $mount) {
            $this->assertMatchesRegularExpression(
                '/^\s*-\s*' . preg_quote($mount, '/') . '\s*$/m',
                $content,
                "docker/docker-compose.prod.yml must mount: {$mount}"
            );
        }
    }
}
