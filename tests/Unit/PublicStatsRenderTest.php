<?php
/**
 * Unit tests: the public counts render the listed set (issue #473).
 *
 * The homepage stat block, the homepage meta description, and the API docs
 * stat must count the same set the directory renders (getListedAirports).
 * The shared fixture has 9 enabled airports and 7 listed (the unlisted
 * entries carry a webcam and a weather source between them), so a reversion
 * of either page to getEnabledAirports() renders 9/4/7 and fails these tests
 * while the predicate tests stay green.
 *
 * Pages render in subprocesses so the suite never carries page globals,
 * statics, or output buffers (same pattern as PartnerLogoCachePathsTest).
 */

use PHPUnit\Framework\TestCase;

class PublicStatsRenderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
    }

    /**
     * Render a page in a subprocess against the shared test fixture.
     *
     * The subprocess echoes the extracted values as KEY:value lines and
     * exits 1 when the expected markup is missing, so a render that dies
     * mid-page fails the assertion on the exit code.
     *
     * @return array{exit: int, output: string}
     */
    private function renderPageSubprocess(string $body): array
    {
        $fixture = $this->root . '/tests/Fixtures/airports.json.test';
        $id = bin2hex(random_bytes(8));
        $script = sys_get_temp_dir() . "/aviationwx_public_stats_{$id}.php";
        $cacheDir = sys_get_temp_dir() . "/aviationwx_public_stats_cache_{$id}";
        file_put_contents($script, $this->subprocessPreamble() . $body);

        $env = [
            'APP_ENV' => 'testing',
            'CONFIG_PATH' => $fixture,
            'PUBLIC_STATS_TEST_ROOT' => $this->root,
            'PUBLIC_STATS_TEST_CACHE_DIR' => $cacheDir,
        ];
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1';
        $pipes = [];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
        @unlink($script);

        return ['exit' => $exitCode, 'output' => $out . $err];
    }

    private function subprocessPreamble(): string
    {
        return <<<'PHP'
<?php
putenv('APP_ENV=testing');
putenv('CONFIG_PATH=' . getenv('CONFIG_PATH'));
$_ENV['APP_ENV'] = 'testing';
$_ENV['CONFIG_PATH'] = getenv('CONFIG_PATH');
if (!defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', sys_get_temp_dir() . '/aviationwx_public_stats_log');
}
@mkdir(AVIATIONWX_LOG_DIR, 0755, true);
@touch(AVIATIONWX_LOG_DIR . '/app.log');
@touch(AVIATIONWX_LOG_DIR . '/user.log');
if (!defined('CACHE_BASE_DIR')) {
    define('CACHE_BASE_DIR', getenv('PUBLIC_STATS_TEST_CACHE_DIR'));
}
@mkdir(CACHE_BASE_DIR, 0755, true);
$root = getenv('PUBLIC_STATS_TEST_ROOT');

PHP;
    }

    /**
     * @param array{exit: int, output: string} $render
     * @return array<string, string> Parsed KEY:value lines
     */
    private function parseSubprocessOutput(array $render): array
    {
        $values = [];
        foreach (preg_split('/\r\n|\r|\n/', $render['output']) as $line) {
            if (preg_match('/^([A-Z_][A-Za-z0-9_]*):(.*)$/', trim($line), $m)) {
                $values[$m[1]] = $m[2];
            }
        }
        return $values;
    }

    /**
     * The homepage hero block and meta description count the listed set:
     * 7 airports, 3 webcams (kspb 2 + pdx 1), 6 weather stations. The
     * listed+maintenance airport (pdx) stays counted; the unlisted
     * (wcfx, with a webcam) and disabled (ksea) entries do not.
     */
    public function testHomepageHeroStats_CountListedSet(): void
    {
        $body = <<<'PHP'
ob_start();
include $root . '/pages/homepage.php';
$html = (string) ob_get_clean();
if (!preg_match('/<meta name="description" content="([^"]*)"/', $html, $m)) {
    fwrite(STDERR, "meta description not found\n");
    exit(1);
}
echo "META:", $m[1], "\n";
$pattern = '/<span style="font-size: 1\.5rem; font-weight: bold; color: white;">([^<]*)<\/span>\s*<span style="display: block; font-size: 0\.85rem; opacity: 0\.9; margin-top: 0\.25rem;">([^<]*)<\/span>/s';
$stats = 0;
if (preg_match_all($pattern, $html, $hits, PREG_SET_ORDER)) {
    foreach ($hits as $hit) {
        echo "HERO_" . str_replace(' ', '_', $hit[2]) . ":", $hit[1], "\n";
        $stats++;
    }
}
if ($stats < 3) {
    fwrite(STDERR, "hero stats not found ({$stats})\n");
    exit(1);
}
PHP;

        $render = $this->renderPageSubprocess($body);
        $this->assertSame(0, $render['exit'], 'homepage render: ' . $render['output']);
        $v = $this->parseSubprocessOutput($render);

        $this->assertStringContainsString('7 airports, 3+ webcams', $v['META'] ?? '', 'meta description must count the listed set');
        $this->assertSame('7', $v['HERO_Airports'] ?? null, 'hero airport stat must count the listed set');
        $this->assertSame('3', $v['HERO_Live_Webcams'] ?? null, 'hero webcam stat must count the listed set');
        $this->assertSame('6', $v['HERO_Weather_Stations'] ?? null, 'hero station stat must count the listed set');
    }

    /**
     * The API docs stat matches the API default listing (the listed set):
     * 7, not the 9 enabled.
     */
    public function testApiDocsStat_CountsListedSet(): void
    {
        $body = <<<'PHP'
ob_start();
include $root . '/api/docs/index.php';
$html = (string) ob_get_clean();
if (!preg_match('/<div class="stat-value">(\d+)<\/div>\s*<div class="stat-label">Airports<\/div>/', $html, $m)) {
    fwrite(STDERR, "docs airport stat not found\n");
    exit(1);
}
echo "DOCS_AIRPORTS:", $m[1], "\n";
PHP;

        $render = $this->renderPageSubprocess($body);
        $this->assertSame(0, $render['exit'], 'api docs render: ' . $render['output']);
        $v = $this->parseSubprocessOutput($render);

        $this->assertSame('7', $v['DOCS_AIRPORTS'] ?? null, 'API docs stat must match the default listing');
    }

    /**
     * The directory count equals the directory rows, and both equal the
     * homepage stat. Count and list can never drift apart again.
     */
    public function testDirectory_CountMatchesRows(): void
    {
        $body = <<<'PHP'
ob_start();
include $root . '/pages/airports.php';
$html = (string) ob_get_clean();
if (!preg_match('/View all (\d+) airports in the AviationWX network/', $html, $m)) {
    fwrite(STDERR, "directory count not found\n");
    exit(1);
}
echo "DIR_META:", $m[1], "\n";
echo "DIR_CARDS:", substr_count($html, 'class="airport-card"'), "\n";
PHP;

        $render = $this->renderPageSubprocess($body);
        $this->assertSame(0, $render['exit'], 'directory render: ' . $render['output']);
        $v = $this->parseSubprocessOutput($render);

        $this->assertSame('7', $v['DIR_META'] ?? null, 'directory count must count the listed set');
        $this->assertSame('7', $v['DIR_CARDS'] ?? null, 'directory rows must equal the directory count');
    }
}
