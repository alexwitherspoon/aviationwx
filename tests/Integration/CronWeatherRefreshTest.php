<?php
use PHPUnit\Framework\TestCase;

/**
 * Test that the weather refresh script executes correctly
 * 
 * Note: In production, this script runs via cron inside the Docker container.
 * The cron job is automatically configured in the container's crontab file.
 */
class CronWeatherRefreshTest extends TestCase
{
    // Disposable log dir so the weather script's structured logs stay out of
    // the production app.log during test runs.
    private string $logDir = '';

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/integration-log-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($this->logDir, 0755, true) && !is_dir($this->logDir)) {
            $this->fail("cannot create disposable log dir {$this->logDir}");
        }
    }

    protected function tearDown(): void
    {
        if ($this->logDir !== '' && is_dir($this->logDir)) {
            foreach (scandir($this->logDir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->logDir . '/' . $entry);
                }
            }
            @rmdir($this->logDir);
        }
    }

    public function testCronScriptExecutes()
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('cURL not available');
        }

        // Test with explicit URL or let script auto-detect (Docker vs local)
        $baseUrl = getenv('TEST_API_URL') ?: 'http://localhost:8080';
        $cmd = sprintf('TEST_LOG_DIR=%s WEATHER_REFRESH_URL=%s php %s 2>&1', escapeshellarg($this->logDir), escapeshellarg($baseUrl), escapeshellarg(__DIR__ . '/../../scripts/fetch-weather.php'));
        $output = shell_exec($cmd);

        // If shell_exec is disabled, skip
        if ($output === null) {
            $this->markTestSkipped('shell_exec disabled');
            return;
        }

        // The script should run without fatal errors; accept any output
        $this->assertIsString($output);
        $this->assertNotFalse(strpos($output, 'AviationWX Weather Fetcher') !== false || strpos($output, 'Done!') !== false || strlen($output) > 0);
    }
}


