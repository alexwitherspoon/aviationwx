<?php
/**
 * Advanced Circuit Breaker Tests
 * 
 * Tests the enhanced circuit breaker features:
 * - Failure threshold (circuit opens after N failures, not immediately)
 * - Error-type-specific backoff strategies (429, transient, permanent)
 * - HTTP code passing and failure reason generation
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/cache-paths.php';
require_once __DIR__ . '/../../lib/circuit-breaker.php';
require_once __DIR__ . '/../../lib/constants.php';

class CircuitBreakerAdvancedTest extends TestCase
{
    private $backoffFile;
    private $testAirportId = 'test_airport';
    private $testSourceType = 'primary';
    private $cleanupBackoffTempFiles = [];
    
    protected function setUp(): void
    {
        parent::setUp();
        
        $this->backoffFile = CACHE_BACKOFF_FILE;
        
        // Ensure cache directory exists
        ensureCacheDir(dirname($this->backoffFile));
        
        // Clean up any existing backoff state for test airport
        $this->cleanupBackoffState();
    }
    
    protected function tearDown(): void
    {
        // Clean up after each test
        $this->cleanupBackoffState();
        foreach ($this->cleanupBackoffTempFiles as $file) {
            @unlink($file);
        }
        $this->cleanupBackoffTempFiles = [];
        parent::tearDown();
    }

    // Write a standalone backoff.json for cleanupBackoffEntries tests. Kept
    // separate from the shared CACHE_BACKOFF_FILE so cleanup runs never touch
    // state other tests rely on.
    private function writeCleanupBackoffFile(array $entries): string
    {
        $file = tempnam(sys_get_temp_dir(), 'cb-cleanup-');
        $this->assertIsString($file, 'tempnam must return a path');
        $this->cleanupBackoffTempFiles[] = $file;
        file_put_contents($file, json_encode($entries, JSON_PRETTY_PRINT), LOCK_EX);

        return $file;
    }

    // Write a backoff file carrying an unencodable value (INF via 1e999) in a
    // live entry alongside one stale entry. Raw JSON by hand: json_encode
    // cannot produce INF, so the corrupt value must be written directly.
    // Returns [file path, original contents] so tests can assert the file
    // was left untouched.
    private function writeUnencodableBackoffFile(): array
    {
        $stale = time() - (8 * 86400);
        $now = time();
        $file = tempnam(sys_get_temp_dir(), 'cb-cleanup-');
        $this->assertIsString($file, 'tempnam must return a path');
        $this->cleanupBackoffTempFiles[] = $file;

        $original = <<<JSON
{
    "stale_key": {
        "failures": 3,
        "failure_generation": 7,
        "next_allowed_time": 0,
        "last_attempt": {$stale},
        "backoff_seconds": 0
    },
    "live_key": {
        "failures": 1,
        "failure_generation": 1,
        "next_allowed_time": 0,
        "last_attempt": {$now},
        "backoff_seconds": 1e999
    }
}
JSON;
        file_put_contents($file, $original, LOCK_EX);

        return [$file, $original];
    }

    // Run cleanupBackoffEntries, capturing its CLI progress echo. Most tests
    // assert the file state only; tests where the summary line is the contract
    // use the returned output.
    private function runCleanupBackoffEntries(string $file, int $maxAge, bool $dryRun = false, bool $verbose = false): string
    {
        $stats = [];
        ob_start();
        try {
            cleanupBackoffEntries($file, $maxAge, $stats, $dryRun, $verbose);
        } finally {
            $output = ob_get_clean();
        }

        return is_string($output) ? $output : '';
    }

    // Run $fn with error_log redirected to a temp file and return what was
    // logged. error_log() writes to the error_log ini setting, so redirecting
    // it captures the code's log output without needing a real log file.
    private function captureErrorLog(callable $fn): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'cb-errlog-');
        $this->assertIsString($logFile, 'tempnam must return a path');
        $this->cleanupBackoffTempFiles[] = $logFile;

        $previous = ini_set('error_log', $logFile);
        try {
            $fn();
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        return (string) file_get_contents($logFile);
    }
    
    private function cleanupBackoffState()
    {
        $this->cleanupBackoffKey($this->testAirportId . '_weather_' . $this->testSourceType);
    }

    private function cleanupBackoffKey($key)
    {
        if (file_exists($this->backoffFile)) {
            $backoffData = json_decode(file_get_contents($this->backoffFile), true) ?: [];
            if (isset($backoffData[$key])) {
                unset($backoffData[$key]);
                file_put_contents($this->backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
            }
        }
    }

    // Move an at-threshold entry past its backoff window. The stored failure
    // count stays, which is the state a real expiry leaves behind.
    private function expireBackoff($key)
    {
        $backoffData = json_decode(file_get_contents($this->backoffFile), true) ?: [];
        $backoffData[$key]['next_allowed_time'] = time() - 1;
        file_put_contents($this->backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
    }

    private function readBackoffState($key)
    {
        $backoffData = json_decode(file_get_contents($this->backoffFile), true) ?: [];
        return $backoffData[$key] ?? [];
    }
    
    /**
     * Test failure threshold - circuit should NOT open on first failure
     */
    public function testFailureThreshold_FirstFailureDoesNotOpen()
    {
        // Record first failure
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        // Circuit should NOT be open after first failure (threshold is 2)
        $this->assertFalse($result['skip'], 'Circuit should not open after first failure');
        $this->assertEquals(1, $result['failures'], 'Should record 1 failure');
        
        // When circuit is not open (below threshold), failure reason is not returned
        // but the failure is still recorded. Verify by checking the backoff file directly
        $backoffData = json_decode(file_get_contents($this->backoffFile), true);
        $key = $this->testAirportId . '_weather_' . $this->testSourceType;
        $this->assertArrayHasKey($key, $backoffData, 'Backoff state should exist');
        $this->assertEquals('HTTP 503', $backoffData[$key]['last_failure_reason'] ?? null, 'Failure reason should be stored');
    }
    
    /**
     * Test failure threshold - circuit opens after threshold is reached
     */
    public function testFailureThreshold_OpensAfterThreshold()
    {
        // Record failures up to threshold
        for ($i = 0; $i < CIRCUIT_BREAKER_FAILURE_THRESHOLD; $i++) {
            recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        }
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        // Circuit should be open after threshold failures
        $this->assertTrue($result['skip'], 'Circuit should open after threshold failures');
        $this->assertEquals('circuit_open', $result['reason']);
        $this->assertEquals(CIRCUIT_BREAKER_FAILURE_THRESHOLD, $result['failures']);
        $this->assertGreaterThan(0, $result['backoff_remaining']);
    }
    
    /**
     * Test rate limit (429) backoff strategy - short backoff, minimal growth
     */
    public function testRateLimitBackoff_ShortBackoff()
    {
        // Record 429 rate limit errors
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 429);
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 429);
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        $this->assertTrue($result['skip'], 'Circuit should be open');
        
        // Check backoff is short (should be around 2-3 seconds for 2 failures)
        // Rate limit: base=2s, +1s per failure, capped at 10s
        $this->assertLessThanOrEqual(10, $result['backoff_remaining'], 'Rate limit backoff should be capped at 10s');
        $this->assertGreaterThanOrEqual(2, $result['backoff_remaining'], 'Rate limit backoff should be at least 2s');
    }
    
    /**
     * Test transient error backoff strategy - 10s base, exponential growth
     */
    public function testTransientErrorBackoff_ExponentialGrowth()
    {
        // Record transient errors (5xx)
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        $this->assertTrue($result['skip'], 'Circuit should be open');
        
        // Transient: 10s base, exponential growth, capped at 600s (10 min)
        // For 2 failures: 10s base
        $this->assertLessThanOrEqual(600, $result['backoff_remaining'], 'Transient backoff should be capped at 600s');
        $this->assertGreaterThanOrEqual(10, $result['backoff_remaining'], 'Transient backoff should be at least 10s');
    }
    
    /**
     * Test permanent error backoff strategy - 2x multiplier, 30 min cap
     */
    public function testPermanentErrorBackoff_LongBackoff()
    {
        // Record permanent errors
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'permanent', 401);
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'permanent', 401);
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        $this->assertTrue($result['skip'], 'Circuit should be open');
        
        // Permanent: 2x multiplier, capped at 1800s (30 min)
        $this->assertLessThanOrEqual(1800, $result['backoff_remaining'], 'Permanent backoff should be capped at 1800s');
        $this->assertGreaterThan(60, $result['backoff_remaining'], 'Permanent backoff should be longer than transient');
    }
    
    /**
     * Test HTTP code passing - should generate failure reason from HTTP code
     */
    public function testHttpCodePassing_GeneratesFailureReason()
    {
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        $this->assertEquals('HTTP 503', $result['last_failure_reason'], 'Should generate failure reason from HTTP code');
    }
    
    /**
     * Test explicit failure reason - should use provided reason over HTTP code
     */
    public function testExplicitFailureReason_PreferredOverHttpCode()
    {
        $explicitReason = 'API rate limit exceeded';
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 429, $explicitReason);
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 429, $explicitReason);
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        $this->assertEquals($explicitReason, $result['last_failure_reason'], 'Should use explicit failure reason');
    }
    
    /**
     * Test backoff growth - rate limit errors grow slowly
     */
    public function testRateLimitBackoff_GrowsSlowly()
    {
        // Record multiple 429 errors
        for ($i = 0; $i < 5; $i++) {
            recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 429);
        }
        
        // Manually expire backoff to allow more failures
        $backoffData = json_decode(file_get_contents($this->backoffFile), true);
        $key = $this->testAirportId . '_weather_' . $this->testSourceType;
        $backoffData[$key]['next_allowed_time'] = time() - 1;
        file_put_contents($this->backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
        
        // Record more failures
        for ($i = 0; $i < 2; $i++) {
            recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 429);
        }
        
        $result = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        
        // Rate limit backoff should be capped at 10s even with many failures
        $this->assertLessThanOrEqual(10, $result['backoff_remaining'], 'Rate limit backoff should cap at 10s');
    }

    /**
     * A later failure with a shorter computed backoff must not shorten an
     * open cooldown.
     *
     * recordCircuitBreakerFailureBase used to overwrite next_allowed_time
     * with the latest computed deadline. A 429 carrying Retry-After: 300
     * opens a long cooldown, but the next 429 without a header computes a
     * short backoff and, overwriting the deadline, pulled the cooldown back
     * down to it. The stored deadline is now the later of the two, so a
     * cooldown only ever grows.
     */
    public function testBackoffCooldown_NeverShrinksOnShorterBackoff()
    {
        $key = 'test_next_allowed_never_shrinks';
        $this->cleanupBackoffKey($key);

        try {
            // Failure 1: 429, no header. Short rate-limit backoff.
            recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 429, 'rate limited');
            $afterFirst = (int) ($this->readBackoffState($key)['next_allowed_time'] ?? 0);
            $this->assertGreaterThan(0, $afterFirst, 'First failure must set a cooldown');

            // Failure 2: 429 with Retry-After: 300. Long cooldown.
            recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 429, 'rate limited', ['retry-after' => '300']);
            $afterSecond = (int) ($this->readBackoffState($key)['next_allowed_time'] ?? 0);
            $this->assertGreaterThan($afterFirst, $afterSecond, 'The long header hint must extend the cooldown');

            // Failure 3: 429, no header again. Its computed backoff is short,
            // but it must not pull the cooldown back below the long one.
            recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 429, 'rate limited');
            $afterThird = (int) ($this->readBackoffState($key)['next_allowed_time'] ?? 0);

            $this->assertGreaterThanOrEqual(
                $afterSecond,
                $afterThird,
                'A shorter backoff must not shrink an open cooldown'
            );
        } finally {
            $this->cleanupBackoffKey($key);
        }
    }

    /**
     * Test backoff growth - transient errors grow exponentially
     */
    public function testTransientBackoff_GrowsExponentially()
    {
        // Record first set of failures
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        
        $result1 = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        $backoff1 = $result1['backoff_remaining'];
        
        // Expire backoff
        $backoffData = json_decode(file_get_contents($this->backoffFile), true);
        $key = $this->testAirportId . '_weather_' . $this->testSourceType;
        $backoffData[$key]['next_allowed_time'] = time() - 1;
        file_put_contents($this->backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
        
        // Record more failures (should increase backoff)
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        
        $result2 = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        $backoff2 = $result2['backoff_remaining'];
        
        // Backoff should increase with more failures (exponential growth)
        $this->assertGreaterThan($backoff1, $backoff2, 'Transient backoff should grow with more failures');
    }
    
    /**
     * Test success resets failure count below threshold
     */
    public function testSuccess_ResetsFailureCount()
    {
        // Record one failure (below threshold)
        recordWeatherFailure($this->testAirportId, $this->testSourceType, 'transient', 503);
        
        $resultBefore = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        $this->assertEquals(1, $resultBefore['failures'], 'Should have 1 failure');
        
        // Record success
        recordWeatherSuccess($this->testAirportId, $this->testSourceType);
        
        $resultAfter = checkWeatherCircuitBreaker($this->testAirportId, $this->testSourceType);
        $this->assertEquals(0, $resultAfter['failures'], 'Failures should be reset to 0');
        $this->assertFalse($resultAfter['skip'], 'Circuit should not be open');
    }

    /**
     * A guarded success reset must be able to close a breaker whose backoff has
     * already expired.
     *
     * Regression for the expired-path baseline. checkCircuitBreakerBase used to
     * report failures => 0 once the backoff expired while the stored count stayed
     * at N. A successful fetch captured that 0 as its baseline, so the guarded
     * reset compared N against 0 and refused to clear the entry forever. The next
     * single 429 then reopened a breaker that a clean fetch should have closed,
     * and the count ratcheted upward every cycle.
     */
    public function testGuardedReset_ClearsExpiredBreakerOnCleanSuccess()
    {
        $key = 'test_guarded_reset_expired';
        $this->cleanupBackoffKey($key);

        try {
            $threshold = CIRCUIT_BREAKER_FAILURE_THRESHOLD;
            for ($i = 0; $i < $threshold; $i++) {
                recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 503, "seed {$i}");
            }
            $this->expireBackoff($key);

            // The check must report the real stored count, not 0, so a caller can
            // use it as a reset baseline. This is the regression assertion.
            $check = checkCircuitBreakerBase($key, $this->backoffFile);
            $this->assertFalse($check['skip'], 'An expired breaker should not skip');
            $this->assertSame(
                $threshold,
                $check['failures'],
                'An expired check must report the stored failure count, not 0'
            );

            // A clean fetch with no own failures resets using the observed
            // baseline. The check must also report the stored generation:
            // threshold failures, generation threshold.
            $this->assertSame($threshold, (int) $check['failure_generation']);
            recordCircuitBreakerSuccessBase($key, $this->backoffFile, (int) $check['failure_generation']);

            $state = $this->readBackoffState($key);
            $this->assertSame(0, (int) ($state['failures'] ?? -1), 'A clean success after expiry must clear the count');
            $this->assertSame(0, (int) ($state['next_allowed_time'] ?? -1), 'A clean success after expiry must clear the backoff');
            $this->assertSame(
                $threshold,
                (int) ($state['failure_generation'] ?? -1),
                'A success reset must not lower the failure generation'
            );
        } finally {
            $this->cleanupBackoffKey($key);
        }
    }

    /**
     * The guarded reset only clears failures the caller has vouched for. A count
     * higher than the observed baseline means another worker recorded a failure
     * mid-flight, and that newer backoff must survive the reset.
     */
    public function testGuardedReset_PreservesNewerFailureRecordedMidFlight()
    {
        $key = 'test_guarded_reset_midflight';
        $this->cleanupBackoffKey($key);

        try {
            $threshold = CIRCUIT_BREAKER_FAILURE_THRESHOLD;
            for ($i = 0; $i < $threshold + 1; $i++) {
                recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 503, "seed {$i}");
            }
            $this->expireBackoff($key);

            // Baseline below the stored generation: a newer failure landed after
            // the observation, so the reset must leave the entry alone.
            recordCircuitBreakerSuccessBase($key, $this->backoffFile, $threshold - 1);
            $state = $this->readBackoffState($key);
            $this->assertSame(
                $threshold + 1,
                (int) ($state['failures'] ?? -1),
                'A newer failure must survive the guarded reset'
            );

            // Baseline equal to the stored generation vouches for all of it, so
            // the reset clears the entry.
            recordCircuitBreakerSuccessBase($key, $this->backoffFile, $threshold + 1);
            $state = $this->readBackoffState($key);
            $this->assertSame(0, (int) ($state['failures'] ?? -1), 'A reset at the observed count clears the entry');
        } finally {
            $this->cleanupBackoffKey($key);
        }
    }

    /**
     * The guarded reset compares generations, not the raw count. A success
     * mid-flight resets the count to zero, so later failures climb back toward
     * a stale baseline and the count alone cannot tell them apart. The
     * generation only moves forward, so it still exposes the newer failure.
     *
     * Regression for the exact sequence: observe, failure, unconditional
     * success reset, newer failure, stale-baseline success.
     */
    public function testGuardedReset_PreservesNewerFailureAfterMidFlightCountReset()
    {
        $key = 'test_guarded_reset_count_reset_gap';
        $this->cleanupBackoffKey($key);

        try {
            $threshold = CIRCUIT_BREAKER_FAILURE_THRESHOLD;
            for ($i = 0; $i < $threshold; $i++) {
                recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 503, "seed {$i}");
            }
            $this->expireBackoff($key);

            // Worker A observes the baseline: count and generation at threshold.
            $check = checkCircuitBreakerBase($key, $this->backoffFile);
            $this->assertSame($threshold, (int) $check['failures']);
            $baselineGeneration = (int) $check['failure_generation'];

            // A newer failure lands while A is in flight, then an unrelated
            // unconditional success resets the raw count to zero. The
            // generation must survive that reset.
            recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 429, 'mid-flight 429');
            recordCircuitBreakerSuccessBase($key, $this->backoffFile);

            $state = $this->readBackoffState($key);
            $this->assertSame(0, (int) ($state['failures'] ?? -1), 'The unconditional success clears the count');
            $this->assertSame(
                $threshold + 1,
                (int) ($state['failure_generation'] ?? -1),
                'The success reset must not lower the failure generation'
            );

            // A newer failure lands after the reset: the count climbs back
            // toward A's old baseline, but the generation is already past it.
            recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 429, 'newer 429');
            $newerFailureAt = time();

            // Worker A's success arrives with the stale baseline. On the raw
            // count, 1 > threshold is false and the newer backoff would be
            // cleared. On the generation, threshold + 2 > threshold holds.
            recordCircuitBreakerSuccessBase($key, $this->backoffFile, $baselineGeneration);

            $state = $this->readBackoffState($key);
            $this->assertSame(1, (int) ($state['failures'] ?? -1), 'The newer failure must survive the stale-baseline reset');
            $this->assertGreaterThan(
                $newerFailureAt,
                (int) ($state['next_allowed_time'] ?? 0),
                'The newer backoff must survive the stale-baseline reset'
            );
        } finally {
            $this->cleanupBackoffKey($key);
        }
    }

    /**
     * A reader racing a writer's truncate-and-rewrite must see a complete
     * state, not a half-written file.
     *
     * checkCircuitBreakerBase used to read the backoff file with an unlocked
     * file_get_contents while recordCircuitBreakerFailureBase rewrites it
     * under LOCK_EX. A reader catching the file mid-cycle decoded the empty
     * content to null and treated it as "no state", silently closing an open
     * breaker: the next HTTP call went out during cooldown. The check now
     * takes a shared lock, so it blocks until the writer finishes and reads
     * complete contents.
     *
     * The test simulates a writer mid-cycle: the parent holds LOCK_EX over a
     * truncated file while a child process runs the check. An unlocked reader
     * finishes immediately with skip=false (empty file reads as no state). A
     * locked reader blocks until the parent writes the new state and releases,
     * then reports the open circuit.
     */
    public function testCheckBlocksUntilMidCycleWriterFinishes()
    {
        $key = 'test_locked_read_midflight';
        $this->cleanupBackoffKey($key);

        $tmp = sys_get_temp_dir() . '/cb-locked-read-' . getmypid() . '-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($tmp, 0755, true), 'Could not create the marker directory');

        $proc = null;
        $lockFp = null;
        try {
            // Seed an open circuit: threshold failures, backoff still running.
            $threshold = CIRCUIT_BREAKER_FAILURE_THRESHOLD;
            for ($i = 0; $i < $threshold; $i++) {
                recordCircuitBreakerFailureBase($key, $this->backoffFile, 'transient', 503, "seed {$i}");
            }

            // Writer mid-cycle: truncate the file, then hold LOCK_EX across
            // the gap until the new state is written below.
            $lockFp = @fopen($this->backoffFile, 'r+');
            $this->assertIsResource($lockFp);
            $this->assertTrue(flock($lockFp, LOCK_EX), 'Test writer must hold the lock');
            $this->assertTrue(ftruncate($lockFp, 0), 'Test writer must be able to truncate');

            // Reader child process: runs the real check against the file.
            $proc = $this->spawnCheckChild($tmp, $key);
            $this->waitForMarker($tmp . '/reader-started', 5000, 'Reader must start');

            // Give the reader time to reach the file read. An unlocked reader
            // finishes here (empty file reads as no state, skip=false) and
            // leaves its result marker. A locked reader is still blocked on
            // the parent's LOCK_EX and must not have produced a result yet.
            usleep(500000);
            $this->assertFileDoesNotExist(
                $tmp . '/reader-result',
                'The check must block while a writer holds the backoff file mid-cycle'
            );

            // Writer completes its cycle: new state, then release.
            $newState = [$key => [
                'failures' => $threshold,
                'failure_generation' => $threshold,
                'next_allowed_time' => time() + 300,
                'last_attempt' => time(),
                'backoff_seconds' => 10,
                'last_failure_reason' => 'mid-cycle rewrite',
            ]];
            $this->assertNotFalse(fwrite($lockFp, json_encode($newState, JSON_PRETTY_PRINT)));
            $this->assertTrue(fflush($lockFp));
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            $lockFp = null;

            $this->waitForMarker($tmp . '/reader-result', 5000, 'Reader must finish once the writer releases');
            $result = json_decode((string) file_get_contents($tmp . '/reader-result'), true);
            $this->assertIsArray($result);
            $this->assertTrue(
                $result['skip'] ?? false,
                'A blocked reader must see the completed write, not the empty file'
            );
            $this->assertSame('circuit_open', $result['reason'] ?? '');
            $this->assertSame('mid-cycle rewrite', $result['last_failure_reason'] ?? null);

            $status = proc_close($proc);
            $proc = null;
            $this->assertSame(0, $status, 'Reader must exit cleanly');
        } finally {
            // An assertion above can fail with the writer lock still held and
            // the reader still blocked. Release and reap so no child is stuck
            // on the lock when the marker directory goes.
            if ($lockFp !== null) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
            if ($proc !== null) {
                $status = proc_get_status($proc);
                if ($status !== false && $status['running']) {
                    proc_terminate($proc);
                }
                proc_close($proc);
            }
            $this->removeTree($tmp);
            $this->cleanupBackoffKey($key);
        }
    }

    /**
     * A reader blocked behind a writer must judge the backoff deadline
     * against the time after the block, not the time it started.
     *
     * checkCircuitBreakerBase captures $now before the locked read. The read
     * blocks behind an in-flight writer; if the backoff expires while the
     * reader waits, the stale timestamp still compares next_allowed_time as
     * "in the future" and reports skip=true. The caller stays on cooldown
     * past the deadline the breaker actually set.
     *
     * The parent holds LOCK_EX past the deadline while a child runs the
     * check. A correct check captures the clock after the blocking read and
     * reports skip=false; the stale-clock version reports skip=true.
     */
    public function testCheckCapturesClockAfterBlockingLockedRead()
    {
        $key = 'test_stale_clock_after_block';
        $this->cleanupBackoffKey($key);

        $tmp = sys_get_temp_dir() . '/cb-stale-clock-' . getmypid() . '-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($tmp, 0755, true), 'Could not create the marker directory');

        $proc = null;
        $lockFp = null;
        try {
            // Seed an open circuit whose backoff expires a few seconds out.
            // Written whole, the way the mid-cycle writer test does: this
            // test owns the entry and asserts on the reader's verdict.
            $deadline = time() + 3;
            $state = [$key => [
                'failures' => CIRCUIT_BREAKER_FAILURE_THRESHOLD,
                'failure_generation' => CIRCUIT_BREAKER_FAILURE_THRESHOLD,
                'next_allowed_time' => $deadline,
                'last_attempt' => $deadline - 10,
                'backoff_seconds' => 10,
                'last_failure_reason' => 'stale-clock probe',
            ]];
            $this->assertNotFalse(
                file_put_contents($this->backoffFile, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX)
            );

            // Writer holds the lock past the deadline: the reader's locked
            // read blocks until we release below.
            $lockFp = @fopen($this->backoffFile, 'r+');
            $this->assertIsResource($lockFp);
            $this->assertTrue(flock($lockFp, LOCK_EX), 'Test writer must hold the lock');

            $proc = $this->spawnCheckChild($tmp, $key);
            $this->waitForMarker($tmp . '/reader-started', 5000, 'Reader must start');

            // The reader is inside the check and must be blocked on the lock:
            // no result marker yet.
            usleep(500000);
            $this->assertFileDoesNotExist(
                $tmp . '/reader-result',
                'The check must block while a writer holds the backoff file'
            );

            // Wait past the deadline while the lock is still held. The guard
            // fails on a hang instead of asserting every spin: a per-iteration
            // assertion made the suite's total assertion count depend on how
            // many times this loop happened to iterate (#580).
            $guard = microtime(true) + 15;
            while (time() < $deadline + 1) {
                if (microtime(true) > $guard) {
                    $this->fail('Test timed out waiting past the deadline');
                }
                usleep(50000);
            }

            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            $lockFp = null;

            $this->waitForMarker($tmp . '/reader-result', 5000, 'Reader must finish once the writer releases');
            $result = json_decode((string) file_get_contents($tmp . '/reader-result'), true);
            $this->assertIsArray($result);
            $this->assertFalse(
                $result['skip'] ?? true,
                'The backoff expired while the reader waited; the check must report skip=false, not judge the deadline with a pre-block timestamp'
            );

            $status = proc_close($proc);
            $proc = null;
            $this->assertSame(0, $status, 'Reader must exit cleanly');
        } finally {
            if ($lockFp !== null) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
            if ($proc !== null) {
                $status = proc_get_status($proc);
                if ($status !== false && $status['running']) {
                    proc_terminate($proc);
                }
                proc_close($proc);
            }
            $this->removeTree($tmp);
            $this->cleanupBackoffKey($key);
        }
    }

    /**
     * Spawn a child that runs checkCircuitBreakerBase once against the given
     * backoff file and writes the result to a marker.
     *
     * @return resource
     */
    private function spawnCheckChild(string $tmp, string $key)
    {
        $circuitBreakerPhp = dirname(__DIR__, 2) . '/lib/circuit-breaker.php';
        $script = $tmp . '/child-check.php';
        file_put_contents($script, <<<'PHP'
<?php
if (!defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', sys_get_temp_dir() . '/aviationwx_test_logs');
}
require_once $argv[1];

$key = $argv[2];
$backoffFile = $argv[3];
$markerDir = $argv[4];

file_put_contents($markerDir . '/reader-started', (string) microtime(true));
$result = checkCircuitBreakerBase($key, $backoffFile);
file_put_contents($markerDir . '/reader-result', json_encode($result));
exit(0);
PHP);

        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' ' . escapeshellarg($circuitBreakerPhp)
            . ' ' . escapeshellarg($key)
            . ' ' . escapeshellarg($this->backoffFile)
            . ' ' . escapeshellarg($tmp);

        $env = [
            'PATH' => getenv('PATH') !== false ? (string) getenv('PATH') : '/usr/local/bin:/usr/bin:/bin',
            'HOME' => getenv('HOME') !== false ? (string) getenv('HOME') : '/tmp',
            'APP_ENV' => 'testing',
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $tmp . '/reader.out', 'w'],
            2 => ['file', $tmp . '/reader.err', 'w'],
        ];
        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
        $this->assertIsResource($proc, 'Reader child must start');
        fclose($pipes[0]);

        return $proc;
    }

    private function waitForMarker(string $path, int $timeoutMs, string $message): void
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        while (!file_exists($path)) {
            if (microtime(true) > $deadline) {
                $this->fail($message . " (marker never appeared: {$path})");
            }
            usleep(20000);
        }
        $this->assertFileExists($path, $message);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * A stale entry is tombstoned, not deleted: failures and deadline reset,
     * failure_generation is kept, and the optional reason fields drop.
     */
    public function testCleanupBackoffEntries_StaleEntry_TombstonedWithGenerationKept()
    {
        $key = 'cleanup_test_stale';
        $stale = time() - (8 * 86400);
        $file = $this->writeCleanupBackoffFile([
            $key => [
                'failures' => 3,
                'failure_generation' => 7,
                'next_allowed_time' => time() - 100,
                'last_attempt' => $stale,
                'backoff_seconds' => 60,
                'last_failure_reason' => 'HTTP 503',
            ],
        ]);

        $this->runCleanupBackoffEntries($file, 604800);

        $data = json_decode(file_get_contents($file), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey($key, $data, 'Stale entry should be tombstoned, not deleted');
        $entry = $data[$key];
        $this->assertSame(0, $entry['failures'], 'Tombstone resets the failure count');
        $this->assertSame(7, $entry['failure_generation'], 'Tombstone keeps failure_generation');
        $this->assertSame(0, $entry['next_allowed_time'], 'Tombstone clears the deadline');
        $this->assertSame(0, $entry['backoff_seconds'], 'Tombstone clears backoff');
        $this->assertGreaterThan($stale, $entry['last_attempt'], 'Tombstone stamps last_attempt');
        $this->assertArrayNotHasKey('last_failure_reason', $entry, 'Tombstone drops the failure reason');
    }

    /**
     * A corrupt file carrying an unencodable value (INF via 1e999) makes the
     * tombstone rewrite's json_encode return false. The file must be left
     * untouched, the miss logged, and the summary must not claim a reset that
     * never hit disk.
     */
    public function testCleanupBackoffEntries_EncodeFailure_LeavesFileUntouchedAndLogs()
    {
        [$file, $original] = $this->writeUnencodableBackoffFile();

        $summary = '';
        $log = $this->captureErrorLog(function () use ($file, &$summary) {
            $summary = $this->runCleanupBackoffEntries($file, 604800);
        });

        $this->assertSame($original, file_get_contents($file), 'Encode failure must leave the file untouched');
        $this->assertStringContainsString('could not encode backoff rewrite', $log, 'Encode failure must be logged');
        $this->assertStringContainsString('nothing written', $summary, 'Summary must report the miss, not a reset');
        $this->assertStringNotContainsString('Reset 1 stale entries', $summary, 'Summary must not claim a reset that never happened');
    }

    /**
     * Verbose output on a successful rewrite still names each tombstoned
     * entry, so operators can see what the reset touched.
     */
    public function testCleanupBackoffEntries_VerboseSuccessfulRewrite_PrintsPerEntryLine()
    {
        $key = 'cleanup_verbose_ok';
        $file = $this->writeCleanupBackoffFile([
            $key => [
                'failures' => 3,
                'failure_generation' => 7,
                'next_allowed_time' => 0,
                'last_attempt' => time() - (8 * 86400),
                'backoff_seconds' => 60,
            ],
        ]);

        $output = $this->runCleanupBackoffEntries($file, 604800, false, true);

        $this->assertStringContainsString("Backoff entry: {$key}", $output, 'Verbose run should name each reset entry');
        $this->assertStringContainsString('Reset 1 stale entries', $output, 'Summary should count the written reset');
    }

    /**
     * When the rewrite could not be encoded, verbose per-entry "reset" lines
     * must not print: the summary already reports nothing written, and a
     * per-entry claim would contradict it in the same run.
     */
    public function testCleanupBackoffEntries_VerboseEncodeFailure_SuppressesPerEntryResetClaim()
    {
        [$file, $original] = $this->writeUnencodableBackoffFile();

        $output = $this->runCleanupBackoffEntries($file, 604800, false, true);

        $this->assertStringNotContainsString('Backoff entry:', $output, 'Per-entry reset lines must not print when nothing was written');
        $this->assertStringContainsString('nothing written', $output, 'Summary must report the miss');
        $this->assertSame($original, file_get_contents($file), 'Encode failure must leave the file untouched');
    }

    /**
     * Entries that are not stale are left exactly as they are: a fresh entry
     * and one whose cooldown is still open.
     */
    public function testCleanupBackoffEntries_FreshAndOpenEntriesUntouched()
    {
        $now = time();
        $file = $this->writeCleanupBackoffFile([
            'fresh' => [
                'failures' => 1,
                'failure_generation' => 2,
                'next_allowed_time' => 0,
                'last_attempt' => $now,
                'backoff_seconds' => 0,
            ],
            'open' => [
                'failures' => 3,
                'failure_generation' => 5,
                'next_allowed_time' => $now + 120,
                'last_attempt' => $now - (8 * 86400),
                'backoff_seconds' => 120,
            ],
        ]);

        $this->runCleanupBackoffEntries($file, 604800);

        $data = json_decode(file_get_contents($file), true);
        $this->assertIsArray($data);
        $this->assertSame(2, $data['fresh']['failure_generation'], 'Fresh entry untouched');
        $this->assertSame($now, $data['fresh']['last_attempt'], 'Fresh entry last_attempt untouched');
        $this->assertSame($now + 120, $data['open']['next_allowed_time'], 'Open circuit entry untouched');
        $this->assertSame(3, $data['open']['failures'], 'Open circuit entry failures untouched');
    }

    /**
     * The race cleanup-cache can hit: a fetch captures the generation, cleanup
     * tombstones the stale entry, two new failures open the breaker, then the
     * in-flight fetch records success with its stale baseline. The guard must
     * catch the newer failures and leave the breaker open.
     */
    public function testCleanupBackoffEntries_GuardedSuccessKeepsNewerFailures()
    {
        $key = 'cleanup_race';
        $file = $this->writeCleanupBackoffFile([
            $key => [
                'failures' => 5,
                'failure_generation' => 5,
                'next_allowed_time' => time() - 100,
                'last_attempt' => time() - (8 * 86400),
                'backoff_seconds' => 60,
            ],
        ]);

        // An in-flight fetch captures the generation before cleanup runs.
        $before = checkCircuitBreakerBase($key, $file);
        $baseline = $before['failure_generation'];
        $this->assertSame(5, $baseline);

        // Cleanup tombstones the stale entry.
        $this->runCleanupBackoffEntries($file, 604800);

        // Two new failures land while the fetch is still in flight. The breaker
        // reaches its threshold and opens.
        recordCircuitBreakerFailureBase($key, $file, 'transient', 503);
        recordCircuitBreakerFailureBase($key, $file, 'transient', 503);

        // The in-flight fetch finishes and records success with its stale baseline.
        recordCircuitBreakerSuccessBase($key, $file, $baseline);

        // The guard must catch the newer failures: breaker stays open.
        $after = checkCircuitBreakerBase($key, $file);
        $this->assertTrue($after['skip'], 'Breaker should stay open after a guarded success');
        $this->assertSame(7, $after['failure_generation'], 'Generation should have advanced to 7');
        $this->assertSame(2, $after['failures'], 'Newer failures should not be cleared');
    }

    /**
     * Dry run counts stale entries without touching the file.
     */
    public function testCleanupBackoffEntries_DryRunDoesNotWrite()
    {
        $file = $this->writeCleanupBackoffFile([
            'cleanup_dry' => [
                'failures' => 3,
                'failure_generation' => 7,
                'next_allowed_time' => time() - 100,
                'last_attempt' => time() - (8 * 86400),
                'backoff_seconds' => 60,
            ],
        ]);
        $before = file_get_contents($file);

        $this->runCleanupBackoffEntries($file, 604800, true);

        $this->assertSame($before, file_get_contents($file), 'Dry run must not write');
    }
}

