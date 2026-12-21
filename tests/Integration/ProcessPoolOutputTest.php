<?php
/**
 * Integration Tests for Process Pool Output Format
 * Tests that output format is correct in both normal and worker modes
 */

use PHPUnit\Framework\TestCase;

class ProcessPoolOutputTest extends TestCase
{
    private $baseUrl;

    // Disposable log dir so weather worker subprocesses stay out of the
    // production app.log. Pool children inherit the parent env, so one
    // TEST_LOG_DIR prefix covers the whole tree.
    private string $logDir = '';
    
    protected function setUp(): void
    {
        parent::setUp();
        $this->baseUrl = getenv('TEST_API_URL') ?: 'http://localhost:8080';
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
    
    /**
     * Test that normal mode shows process pool header
     */
    public function testNormalModeShowsProcessPoolHeader()
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('cURL not available');
        }
        
        $script = __DIR__ . '/../../scripts/fetch-weather.php';
        if (!file_exists($script)) {
            $this->markTestSkipped('fetch-weather.php not found');
            return;
        }
        
        $cmd = sprintf('TEST_LOG_DIR=%s WEATHER_REFRESH_URL=%s php %s 2>&1', escapeshellarg($this->logDir), escapeshellarg($this->baseUrl), escapeshellarg($script));
        $output = [];
        exec($cmd, $output, $exitCode);
        $outputStr = implode("\n", $output);
        
        $this->assertStringContainsString('AviationWX Weather Fetcher', $outputStr, 'Should show header');
        $this->assertStringContainsString('Queueing', $outputStr, 'Should show queueing message');
        $this->assertStringContainsString('airports', $outputStr, 'Should mention airports');
        $this->assertStringContainsString('workers', $outputStr, 'Should mention workers');
    }
    
    /**
     * Test that normal mode shows completion stats
     */
    public function testNormalModeShowsStats()
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('cURL not available');
        }
        
        $script = __DIR__ . '/../../scripts/fetch-weather.php';
        if (!file_exists($script)) {
            $this->markTestSkipped('fetch-weather.php not found');
            return;
        }
        
        $cmd = sprintf('TEST_LOG_DIR=%s WEATHER_REFRESH_URL=%s php %s 2>&1', escapeshellarg($this->logDir), escapeshellarg($this->baseUrl), escapeshellarg($script));
        $output = [];
        exec($cmd, $output, $exitCode);
        $outputStr = implode("\n", $output);
        
        $this->assertStringContainsString('Done!', $outputStr, 'Should show done message');
        $this->assertMatchesRegularExpression('/Completed:\s*\d+/', $outputStr, 'Should show completed count');
        $this->assertMatchesRegularExpression('/Failed:\s*\d+/', $outputStr, 'Should show failed count');
        $this->assertMatchesRegularExpression('/Timed out:\s*\d+/', $outputStr, 'Should show timed out count');
    }
    
    /**
     * Test that worker mode doesn't show process pool output
     */
    public function testWorkerModeNoProcessPoolOutput()
    {
        $script = __DIR__ . '/../../scripts/fetch-weather.php';
        if (!file_exists($script)) {
            $this->markTestSkipped('fetch-weather.php not found');
            return;
        }
        
        $cmd = sprintf('TEST_LOG_DIR=%s php %s --worker invalid_airport 2>&1', escapeshellarg($this->logDir), escapeshellarg($script));
        $output = [];
        exec($cmd, $output, $exitCode);
        $outputStr = implode("\n", $output);
        
        $this->assertStringNotContainsString('Queueing', $outputStr, 'Worker mode should not show queueing message');
        $this->assertStringNotContainsString('workers', $outputStr, 'Worker mode should not mention workers');
        $this->assertStringNotContainsString('Done!', $outputStr, 'Worker mode should not show done message');
    }
    
    /**
     * Test that skipped count format is correct when shown
     */
    public function testSkippedCountFormat()
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('cURL not available');
        }
        
        $script = __DIR__ . '/../../scripts/fetch-weather.php';
        if (!file_exists($script)) {
            $this->markTestSkipped('fetch-weather.php not found');
            return;
        }
        
        $cmd = sprintf('TEST_LOG_DIR=%s WEATHER_REFRESH_URL=%s php %s 2>&1', escapeshellarg($this->logDir), escapeshellarg($this->baseUrl), escapeshellarg($script));
        $output = [];
        exec($cmd, $output, $exitCode);
        $outputStr = implode("\n", $output);
        
        if (strpos($outputStr, 'Skipped') !== false) {
            $this->assertMatchesRegularExpression('/Skipped.*\d+/', $outputStr, 'Should show skipped count if any');
        } else {
            $this->assertStringContainsString('Done!', $outputStr, 'Should show done message even if no skipped jobs');
        }
    }
    
    /**
     * Test that unified webcam worker requires worker mode
     * 
     * Note: The unified-webcam-worker.php is designed to be called by the scheduler
     * in --worker mode only. It doesn't have a standalone batch mode like fetch-weather.php.
     */
    public function testUnifiedWebcamWorkerRequiresWorkerMode()
    {
        $script = __DIR__ . '/../../scripts/unified-webcam-worker.php';
        if (!file_exists($script)) {
            $this->markTestSkipped('unified-webcam-worker.php not found');
            return;
        }
        
        // Running without --worker should error
        $cmd = sprintf('TEST_LOG_DIR=%s php %s 2>&1', escapeshellarg($this->logDir), escapeshellarg($script));
        $output = [];
        exec($cmd, $output, $exitCode);
        $outputStr = implode("\n", $output);
        
        // Should exit with error when not in worker mode
        $this->assertNotEquals(0, $exitCode, 'Should exit with error without --worker flag');
        $this->assertStringContainsString('worker mode', $outputStr, 'Should mention worker mode requirement');
    }
}
