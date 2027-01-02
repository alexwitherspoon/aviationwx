<?php
/**
 * Contract guards for the container runtime environment: the APP_ENV default
 * and the APACHE_LISTEN_ADDR bind knob (docker/docker-entrypoint.sh,
 * docker/Dockerfile, and the compose files).
 *
 * Invariants that must survive well-meaning edits:
 *   1. APP_ENV defaults to production and is exported, so the app sees it.
 *      The image ships a real site; self-hosters and local stacks override
 *      explicitly (docker-compose.local.yml pins development).
 *   2. The APP_ENV default is set before anything reads it: the bind config
 *      and the exec at the bottom of the entrypoint come after it.
 *   3. The Apache bind comes from APACHE_LISTEN_ADDR, never from APP_ENV.
 *      Keying the bind off APP_ENV re-couples the socket to the app
 *      environment and strands self-hosters behind a loopback bind they
 *      never asked for.
 *   4. The unset-knob default reproduces the image's built-in config
 *      exactly: Listen 80 + <VirtualHost *:80>. A literal "Listen 0.0.0.0:80"
 *      would drop IPv6 and stop matching the way the *:80 vhost does.
 *   5. A malformed knob value fails loudly at startup instead of silently
 *      falling back to a bind nobody chose.
 *   6. Every health check probes the port the entrypoint records in
 *      /var/run/aviationwx-http-port, so a non-default APACHE_LISTEN_ADDR
 *      does not leave a container reporting unhealthy forever.
 *   7. The compose stacks state their APP_ENV intent explicitly: the root
 *      stack defaults to production, the local dev stack to development.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class ContainerEnvContractTest extends TestCase
{
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function readRepoFile(string $relative): string
    {
        $path = self::repoRoot() . '/' . $relative;
        $this->assertFileExists($path, "{$relative} must exist");
        $content = file_get_contents($path);
        $this->assertIsString($content);
        return $content;
    }

    public function testEntrypoint_DefaultsAppEnvToProductionAndExportsIt(): void
    {
        $entrypoint = $this->readRepoFile('docker/docker-entrypoint.sh');

        $this->assertStringContainsString('APP_ENV="${APP_ENV:-production}"', $entrypoint);
        $this->assertStringContainsString('export APP_ENV', $entrypoint);
    }

    public function testEntrypoint_AppEnvDefaultComesBeforeTheBindConfig(): void
    {
        $entrypoint = $this->readRepoFile('docker/docker-entrypoint.sh');

        $defaultPos = strpos($entrypoint, 'APP_ENV="${APP_ENV:-production}"');
        $knobPos = strpos($entrypoint, 'APACHE_LISTEN_ADDR="${APACHE_LISTEN_ADDR:-}"');
        $this->assertNotFalse($defaultPos, 'entrypoint must default APP_ENV');
        $this->assertNotFalse($knobPos, 'entrypoint must reference APACHE_LISTEN_ADDR');
        $this->assertLessThan($knobPos, $defaultPos, 'APP_ENV default must be exported before the bind config reads the environment');
    }

    public function testEntrypoint_BindIsDrivenByTheKnobNotByAppEnv(): void
    {
        $entrypoint = $this->readRepoFile('docker/docker-entrypoint.sh');

        // The old APP_ENV-keyed bind gate must stay gone.
        $this->assertStringNotContainsString('"${APP_ENV:-}" = "production"', $entrypoint);
        $this->assertStringContainsString('APACHE_LISTEN_ADDR="${APACHE_LISTEN_ADDR:-}"', $entrypoint);
        // addr:port splits on the last colon so IPv6 forms like [::]:8080 parse.
        $this->assertStringContainsString('${APACHE_LISTEN_ADDR%:*}', $entrypoint);
        $this->assertStringContainsString('${APACHE_LISTEN_ADDR##*:}', $entrypoint);
        // The vhost is built from host:port, so a bare port becomes *:port
        // ("<VirtualHost 9090>" parses 9090 as an address and fails configtest).
        $this->assertStringContainsString('VHOST_LINE="<VirtualHost ${LISTEN_HOST}:${LISTEN_PORT}>"', $entrypoint);
    }

    public function testEntrypoint_UnsetKnobReproducesTheBuiltInListen80Vhost80(): void
    {
        $entrypoint = $this->readRepoFile('docker/docker-entrypoint.sh');

        $this->assertStringContainsString('LISTEN_LINE="Listen 80"', $entrypoint);
        $this->assertStringContainsString('VHOST_LINE="<VirtualHost *:80>"', $entrypoint);
        // The rewritten directives land in the image's real config files.
        $this->assertStringContainsString('/etc/apache2/ports.conf', $entrypoint);
        $this->assertStringContainsString('/etc/apache2/sites-available/000-default.conf', $entrypoint);
    }

    public function testEntrypoint_MalformedKnobFailsLoudly(): void
    {
        $entrypoint = $this->readRepoFile('docker/docker-entrypoint.sh');

        // The raw value gets a whitelist-regex charset gate before parsing:
        // sed metacharacters (| & \), spaces, quotes, and newlines must
        // never reach a sed replacement or an Apache config line.
        $this->assertStringContainsString('APACHE_LISTEN_ADDR_RE=', $entrypoint);
        $this->assertStringContainsString('[[ ! "${APACHE_LISTEN_ADDR}" =~ ${APACHE_LISTEN_ADDR_RE} ]]', $entrypoint);
        $this->assertStringContainsString('is not a valid bare port or addr:port', $entrypoint);

        // Non-numeric port and missing-address cases must both name the
        // variable and exit non-zero; a silent fallback to a default bind
        // would hide an operator typo.
        $this->assertMatchesRegularExpression(
            '/APACHE_LISTEN_ADDR=\'\$\{APACHE_LISTEN_ADDR\}\' is not a valid addr:port.*exit 1/s',
            $entrypoint
        );
        $this->assertMatchesRegularExpression(
            '/has no address before the port.*exit 1/s',
            $entrypoint
        );
    }

    public function testEntrypoint_RecordsTheEffectivePortForHealthChecks(): void
    {
        $entrypoint = $this->readRepoFile('docker/docker-entrypoint.sh');

        $this->assertStringContainsString('/var/run/aviationwx-http-port', $entrypoint);
        $this->assertStringContainsString('echo "${LISTEN_PORT}" > /var/run/aviationwx-http-port', $entrypoint);
        // The default branch must define LISTEN_PORT so the file is never empty.
        $this->assertStringContainsString('LISTEN_PORT="80"', $entrypoint);
    }

    public function testDockerfile_KeepsListen80FallbackAndDefersToTheKnob(): void
    {
        $dockerfile = $this->readRepoFile('docker/Dockerfile');

        // The image still guarantees a Listen directive; the entrypoint
        // rewrites it from the knob at startup.
        $this->assertStringContainsString('echo "Listen 80" >> /etc/apache2/ports.conf', $dockerfile);
        // The old comments claimed production reconfigures via APP_ENV.
        $this->assertStringNotContainsString('based on APP_ENV', $dockerfile);
        $this->assertStringNotContainsString('Production will reconfigure', $dockerfile);
        $this->assertStringContainsString('APACHE_LISTEN_ADDR', $dockerfile);
    }

    public function testHealthChecksProbeTheRecordedPort(): void
    {
        $dockerfile = $this->readRepoFile('docker/Dockerfile');
        $this->assertStringContainsString('aviationwx-http-port', $dockerfile);

        foreach (['docker-compose.yml', 'docker/docker-compose.local.yml'] as $compose) {
            $contents = $this->readRepoFile($compose);
            $this->assertStringContainsString(
                'aviationwx-http-port',
                $contents,
                "{$compose} healthcheck must probe the recorded port, not a hardcoded 80"
            );
        }
    }

    public function testComposeStacks_StateTheirAppEnvIntent(): void
    {
        $root = $this->readRepoFile('docker-compose.yml');
        $this->assertStringContainsString('APP_ENV=${APP_ENV:-production}', $root);

        $local = $this->readRepoFile('docker/docker-compose.local.yml');
        $this->assertStringContainsString('APP_ENV=${APP_ENV:-development}', $local);
    }
}