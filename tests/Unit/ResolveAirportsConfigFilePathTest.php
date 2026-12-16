<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/config.php';

/**
 * Ensures resolveAirportsConfigFilePath() matches loadConfig() / getConfigFilePath() contract.
 */
final class ResolveAirportsConfigFilePathTest extends TestCase
{
    public function testResolve_MatchesGetConfigFilePath(): void
    {
        $a = resolveAirportsConfigFilePath();
        $b = getConfigFilePath();
        $this->assertSame($a, $b);
    }

    public function testResolve_WithPhpunitConfigPath_ReturnsReadableFile(): void
    {
        $resolved = resolveAirportsConfigFilePath();
        $this->assertNotNull($resolved);
        $this->assertFileExists($resolved);
        $this->assertTrue(is_readable($resolved));
    }

    public function testResolve_LoadConfigUsesSameFile(): void
    {
        $resolved = resolveAirportsConfigFilePath();
        $this->assertNotNull($resolved);
        $config = loadConfig(false);
        $this->assertNotNull($config);
        $this->assertSame($resolved, $GLOBALS['AVIATIONWX_CONFIG_FILE_PATH'] ?? null);
    }

    public function testResolve_AirportsConfigDir_WinsWhenNoEarlierCandidate(): void
    {
        $this->skipIfEarlierCandidateExists();
        $dir = $this->makeConfigDir();
        // Trailing slash on the env value must normalize to one separator.
        $env = $this->enterConfigDirEnv($dir . '/');
        try {
            $this->assertSame($dir . '/airports.json', resolveAirportsConfigFilePath());
        } finally {
            $this->leaveConfigDirEnv($env, $dir);
        }
    }

    public function testResolve_AirportsConfigDir_WithoutFileFallsThrough(): void
    {
        $this->skipIfEarlierCandidateExists();
        $dir = $this->makeConfigDir(false);
        $env = $this->enterConfigDirEnv($dir);
        try {
            // The directory exists but holds no airports.json: fall through to
            // whatever comes after candidate 4, never into the directory.
            $resolved = resolveAirportsConfigFilePath();
            $this->assertTrue($resolved === null || $resolved === '/var/www/html/airports.json');
        } finally {
            $this->leaveConfigDirEnv($env, $dir);
        }
    }

    public function testResolve_AirportsConfigDir_IgnoredInProduction(): void
    {
        $this->skipIfEarlierCandidateExists();
        $dir = $this->makeConfigDir();
        $env = $this->enterConfigDirEnv($dir, 'production');
        try {
            $resolved = resolveAirportsConfigFilePath();
            $this->assertTrue($resolved === null || $resolved === '/var/www/html/airports.json');
        } finally {
            $this->leaveConfigDirEnv($env, $dir);
        }
    }

    public function testResolve_WithConfigPathAndAirportsConfigDir_PrefersConfigPath(): void
    {
        $dir = $this->makeConfigDir();
        $configFile = tempnam(sys_get_temp_dir(), 'aviationwx-configpath-');
        file_put_contents($configFile, '{"config":{},"airports":[]}');
        // enterConfigDirEnv() clears CONFIG_PATH so candidate 4 can match in
        // the other tests. This test sets it back: candidate 1 is checked
        // first, so CONFIG_PATH wins over the ACD directory regardless of
        // what candidates 2 and 3 hold, and no skip guard is needed.
        $env = $this->enterConfigDirEnv($dir);
        putenv('CONFIG_PATH=' . $configFile);
        try {
            $this->assertSame($configFile, resolveAirportsConfigFilePath());
        } finally {
            unlink($configFile);
            $this->leaveConfigDirEnv($env, $dir);
        }
    }

    /**
     * Candidate 4 sits behind candidates 2 and 3, so the tests above only
     * hold when neither is a regular file (matching the resolver's own
     * predicate). Candidate 1 is unset by enterConfigDirEnv()
     * before the resolver runs, and candidate 5 comes after candidate 4, so
     * neither can preempt here. CI has neither file (config/airports.json is
     * gitignored; the Unit suite does not mount /var/www/html/secrets), but a
     * local 'make config-example' creates candidate 3 and the isolated test
     * stack (docker-compose.test.yml) mounts candidate 2. Skip rather than lie.
     */
    private function skipIfEarlierCandidateExists(): void
    {
        $earlier = [
            '/var/www/html/secrets/airports.json',
            __DIR__ . '/../../config/airports.json',
        ];
        foreach ($earlier as $path) {
            if (is_file($path)) {
                $this->markTestSkipped('Earlier candidate exists: ' . $path);
            }
        }
    }

    /**
     * Point the resolver at $dirValue with no CONFIG_PATH and $appEnv, so
     * candidate 4 is the first candidate that can match. Returns the saved
     * env values for leaveConfigDirEnv().
     */
    private function enterConfigDirEnv(string $dirValue, string $appEnv = 'development'): array
    {
        $saved = [
            'CONFIG_PATH' => getenv('CONFIG_PATH'),
            'APP_ENV' => getenv('APP_ENV'),
            'AIRPORTS_CONFIG_DIR' => getenv('AIRPORTS_CONFIG_DIR'),
        ];
        putenv('CONFIG_PATH');
        putenv('APP_ENV=' . $appEnv);
        putenv('AIRPORTS_CONFIG_DIR=' . $dirValue);
        return $saved;
    }

    private function leaveConfigDirEnv(array $saved, string $dir): void
    {
        $this->restoreVar('AIRPORTS_CONFIG_DIR', $saved['AIRPORTS_CONFIG_DIR']);
        $this->restoreVar('CONFIG_PATH', $saved['CONFIG_PATH']);
        $this->restoreVar('APP_ENV', $saved['APP_ENV']);
        if (file_exists($dir . '/airports.json')) {
            unlink($dir . '/airports.json');
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }

    private function restoreVar(string $name, string|false $value): void
    {
        if (is_string($value)) {
            putenv($name . '=' . $value);
        } else {
            putenv($name);
        }
    }

    private function makeConfigDir(bool $withConfigFile = true): string
    {
        $dir = sys_get_temp_dir() . '/aviationwx-configdir-' . getmypid() . '-' . uniqid();
        mkdir($dir);
        if ($withConfigFile) {
            file_put_contents($dir . '/airports.json', '{"config":{},"airports":[]}');
        }
        return $dir;
    }
}
