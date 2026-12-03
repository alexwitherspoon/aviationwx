<?php
/**
 * Process Pool Manager
 * Manages worker processes for parallel execution with timeout and duplicate prevention
 */

require_once __DIR__ . '/logger.php';

/**
 * Process Pool Manager
 * 
 * Manages a pool of worker processes for parallel execution of tasks.
 * Features:
 * - Configurable maximum concurrent workers
 * - Per-worker timeout handling
 * - Duplicate job prevention
 * - Automatic cleanup of finished/timed-out workers
 * - Thread-safe job tracking
 * 
 * Used by the scheduler daemon and CLI scripts (for example fetch-weather.php,
 * unified-webcam-worker.php) for parallel worker execution.
 */
class ProcessPool {
    /**
     * Interpreter used to spawn workers. Pinned to the image's CLI binary
     * because a pool can be created from a web request (fetch-weather.php's
     * main path), where PHP_BINARY is the FPM binary and cannot run workers.
     */
    public const WORKER_PHP = '/usr/local/bin/php';

    private $maxWorkers;
    private $timeout;
    private $workers = [];
    private $activeJobs = []; // Track active jobs by key to prevent duplicates
    private $scriptName;
    private $invocationId;

    /**
     * Whether the worker interpreter is present in this environment.
     *
     * @return bool
     */
    public static function workerPhpAvailable(): bool {
        return is_executable(self::WORKER_PHP);
    }

    /**
     * @param int $maxWorkers Maximum number of concurrent workers
     * @param int $timeout Timeout in seconds for each worker
     * @param string $scriptName Name of the script (for logging)
     * @param string $invocationId Invocation ID for logging correlation
     */
    public function __construct($maxWorkers, $timeout, $scriptName, $invocationId) {
        $this->maxWorkers = max(1, (int)$maxWorkers);
        $this->timeout = max(1, (int)$timeout);
        $this->scriptName = $scriptName;
        $this->invocationId = $invocationId;
    }
    
    /**
     * Generate job key from arguments to identify duplicates
     * 
     * Creates a unique key from job arguments to prevent duplicate jobs.
     * Examples: Weather job "kspb" -> "kspb", Webcam job ["kspb", 0] -> "kspb_0"
     * 
     * @param array $args Job arguments
     * @return string Job key (underscore-separated arguments)
     */
    private function getJobKey(array $args) {
        return implode('_', $args);
    }
    
    /**
     * Check if job is already running (cleans up finished workers first)
     * 
     * Checks if a job with the given key is currently active.
     * Automatically cleans up finished workers before checking.
     * 
     * @param string $jobKey Job key to check
     * @return bool True if job is running, false otherwise
     */
    private function isJobRunning($jobKey) {
        $dummyStats = ['completed' => 0, 'timed_out' => 0, 'failed' => 0, 'skipped' => 0, 'canceled' => 0];
        $this->cleanupFinished($dummyStats);
        return isset($this->activeJobs[$jobKey]);
    }
    
    /**
     * Add job to pool (skips duplicates, waits for slot if full)
     * 
     * Adds a new job to the worker pool. Skips if duplicate job is already running.
     * Waits for available slot if pool is full (max 5 minutes timeout).
     * 
     * @param array $args Job arguments (e.g., ['kspb'] for weather, ['kspb', 0] for webcam)
     * @return bool True if added successfully, false if duplicate or spawn failed
     */
    public function addJob(array $args) {
        $jobKey = $this->getJobKey($args);
        
        if ($this->isJobRunning($jobKey)) {
            aviationwx_log('info', 'process pool: job skipped - already running', [
                'invocation_id' => $this->invocationId,
                'script' => $this->scriptName,
                'args' => $args,
                'job_key' => $jobKey
            ], 'app');
            return false;
        }
        
        $this->waitForSlot();
        
        $worker = $this->spawnWorker($args);
        if ($worker !== null) {
            $this->workers[] = $worker;
            $this->activeJobs[$jobKey] = true;
            return true;
        }
        
        return false;
    }
    
    /**
     * Wait for all workers to complete
     * 
     * Blocks until all workers in the pool have finished (completed, timed out, failed, or skipped).
     * Periodically checks worker status and cleans up finished workers.
     * 
     * @return array {
     *   'completed' => int,   // Number of successfully completed jobs
     *   'timed_out' => int,   // Number of jobs that exceeded timeout
     *   'failed' => int,      // Number of jobs that failed (exit code 1)
     *   'skipped' => int,     // Number of jobs that were skipped (exit code 2 - circuit breaker, etc.)
     *   'canceled' => int     // Number of jobs killed from outside by signal (container stop, drain, manual kill)
     * }
     */
    public function waitForAll() {
        $stats = ['completed' => 0, 'timed_out' => 0, 'failed' => 0, 'skipped' => 0, 'canceled' => 0];
        
        while (!empty($this->workers)) {
            $this->cleanupFinished($stats);
            usleep(100000);
        }
        
        return $stats;
    }
    
    /**
     * Get current number of active workers
     * 
     * Returns the count of currently running workers. Automatically cleans up
     * finished workers before counting.
     * 
     * @return int Number of active workers (0 to maxWorkers)
     */
    public function getActiveCount() {
        $dummyStats = ['completed' => 0, 'timed_out' => 0, 'failed' => 0, 'skipped' => 0, 'canceled' => 0];
        $this->cleanupFinished($dummyStats);
        return count($this->workers);
    }

    /**
     * Per-worker timeout in seconds (pool hard kill / timeout(1) wrapper).
     *
     * @return int
     */
    public function getTimeout(): int
    {
        return (int) $this->timeout;
    }
    
    /**
     * Check if system timeout command is available
     * 
     * @return bool True if timeout command exists
     */
    private static function isTimeoutAvailable(): bool {
        static $available = null;
        if ($available === null) {
            // Check if timeout command exists (GNU coreutils)
            $output = [];
            $returnCode = 0;
            @exec('command -v timeout 2>/dev/null', $output, $returnCode);
            $available = ($returnCode === 0 && !empty($output));
        }
        return $available;
    }
    
    /**
     * Spawn a worker subprocess (`php ... --worker ...`) via proc_open() using an argv array.
     *
     * argv form avoids `/bin/sh -c`, so long-lived parents (scheduler) do not accumulate defunct shells.
     * When timeout(1) exists, wraps the worker for pool timeout + 10s with --kill-after=5 so stuck I/O
     * cannot block shutdown indefinitely; internal worker timeouts can still exit first.
     *
     * @param array<int|string> $args Arguments appended after `--worker` on the worker CLI
     * @return array<string, mixed>|null Worker record (`proc`, `pipes`, `started`, `args`, `pid`) or null on spawn failure
     */
    private function spawnWorker(array $args) {
        $scriptPath = __DIR__ . '/../scripts/' . basename($this->scriptName);
        
        // Workers run at nice 5 (lower priority than user requests at 0, higher than scheduler at 10)
        $workerNice = 5;
        
        $workerArgv = [];
        
        if (self::isTimeoutAvailable()) {
            $systemTimeout = $this->timeout + 10;
            $workerArgv[] = 'timeout';
            $workerArgv[] = '--kill-after=5';
            $workerArgv[] = (string)$systemTimeout . 's';
        }
        
        $workerArgv[] = 'nice';
        $workerArgv[] = '-n';
        $workerArgv[] = (string)$workerNice;
        $workerArgv[] = self::WORKER_PHP;
        $workerArgv[] = $scriptPath;
        $workerArgv[] = '--worker';
        
        foreach ($args as $arg) {
            $workerArgv[] = (string)$arg;
        }
        
        $pipes = [];
        $process = @proc_open($workerArgv, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ], $pipes);
        
        if (!is_resource($process)) {
            aviationwx_log('error', 'process pool: failed to spawn worker', [
                'invocation_id' => $this->invocationId,
                'script' => $this->scriptName,
                'args' => $args
            ], 'app', true);
            return null;
        }
        
        fclose($pipes[0]); // Workers don't need stdin
        
        $worker = [
            'proc' => $process,
            'pipes' => $pipes,
            'started' => time(),
            'args' => $args,
            'pid' => proc_get_status($process)['pid'] ?? null
        ];
        
        aviationwx_log('info', 'process pool: worker spawned', [
            'invocation_id' => $this->invocationId,
            'script' => $this->scriptName,
            'args' => $args,
            'pid' => $worker['pid'],
            'active_workers' => count($this->workers) + 1,
            'max_workers' => $this->maxWorkers
        ], 'app');
        
        return $worker;
    }
    
    /**
     * Clean up finished or timed-out workers
     * 
     * Checks all workers and removes those that have finished or exceeded timeout.
     * Updates statistics array with counts of completed, timed-out, failed, and skipped jobs.
     * Terminates timed-out workers with SIGTERM, then SIGKILL if needed.
     * 
     * Public method to support continuous operation patterns (e.g., scheduler daemon).
     * Can be called periodically to clean up finished workers without blocking.
     * 
     * @param array &$stats Statistics array to update (passed by reference)
     *   - 'completed' => int (incremented for successful jobs)
     *   - 'timed_out' => int (incremented for timed-out jobs)
     *   - 'failed' => int (incremented for failed jobs, exit code 1)
     *   - 'skipped' => int (incremented for skipped jobs, exit code 2)
     *   - 'canceled' => int (incremented for jobs killed from outside by signal)
     * @return void
     */
    public function cleanupFinished(array &$stats) {
        $now = time();
        
        foreach ($this->workers as $key => $worker) {
            $status = @proc_get_status($worker['proc']);
            if (!$status) {
                // Still call proc_close() to reap the child process and prevent zombies
                @proc_close($worker['proc']);
                $this->closePipes($worker['pipes']);
                $jobKey = $this->getJobKey($worker['args']);
                unset($this->activeJobs[$jobKey]);
                unset($this->workers[$key]);
                $stats['failed']++;
                continue;
            }
            
            $elapsed = $now - $worker['started'];
            if ($status['running'] && $elapsed > $this->timeout) {
                aviationwx_log('warning', 'process pool: worker timeout, terminating', [
                    'invocation_id' => $this->invocationId,
                    'script' => $this->scriptName,
                    'args' => $worker['args'],
                    'pid' => $worker['pid'],
                    'elapsed' => $elapsed,
                    'timeout' => $this->timeout
                ], 'app');
                
                @proc_terminate($worker['proc'], SIGTERM);
                usleep(100000);
                
                $status = @proc_get_status($worker['proc']);
                if ($status && $status['running']) {
                    @proc_terminate($worker['proc'], SIGKILL);
                }
                
                @proc_close($worker['proc']);
                $this->closePipes($worker['pipes']);
                $jobKey = $this->getJobKey($worker['args']);
                unset($this->activeJobs[$jobKey]);
                
                unset($this->workers[$key]);
                $stats['timed_out']++;
                continue;
            }
            
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                $elapsed = $now - $worker['started'];
                
                // Read worker output before closing pipes to capture any errors
                $stdout = '';
                $stderr = '';
                if (isset($worker['pipes'][1]) && is_resource($worker['pipes'][1])) {
                    stream_set_blocking($worker['pipes'][1], false);
                    while (!feof($worker['pipes'][1])) {
                        $stdout .= fread($worker['pipes'][1], 8192);
                    }
                }
                if (isset($worker['pipes'][2]) && is_resource($worker['pipes'][2])) {
                    stream_set_blocking($worker['pipes'][2], false);
                    while (!feof($worker['pipes'][2])) {
                        $stderr .= fread($worker['pipes'][2], 8192);
                    }
                }
                
                @proc_close($worker['proc']);
                $this->closePipes($worker['pipes']);
                $jobKey = $this->getJobKey($worker['args']);
                unset($this->activeJobs[$jobKey]);
                
                if ($exitCode === 0) {
                    $stats['completed']++;
                } elseif ($exitCode === 2) {
                    // Exit code 2 = skip (circuit breaker, fresh cache, etc.) - not a failure
                    $stats['skipped']++;
                } elseif ($exitCode === 124) {
                    // Exit code 124 = a timeout: the worker's SIGALRM self-timeout
                    // or the timeout wrapper's own expiry. The pool's timeout
                    // branch reaps most of these first; this catches the rest.
                    $stats['timed_out']++;
                    aviationwx_log('warning', 'process pool: worker timed out', [
                        'invocation_id' => $this->invocationId,
                        'script' => $this->scriptName,
                        'args' => $worker['args'],
                        'pid' => $worker['pid'],
                        'exit_code' => $exitCode,
                        'elapsed' => $elapsed
                    ], 'app');
                } elseif ($this->deathIsStopSignal($exitCode, $status)) {
                    // Killed by a container-stop signal, not a worker fault.
                    // 143/137 are the 128+signum encodings of SIGTERM/SIGKILL
                    // that survive the timeout/nice wrappers; a negative exit
                    // code with termsig 15 or 9 means the wrapper itself was
                    // signaled (PHP reports signaled children as -1). A worker
                    // that crashes (SIGSEGV 139, SIGABRT 134, ...) falls into
                    // the failure branch below so its output is logged.
                    $stats['canceled']++;
                    aviationwx_log('info', 'process pool: worker canceled by signal', [
                        'invocation_id' => $this->invocationId,
                        'script' => $this->scriptName,
                        'args' => $worker['args'],
                        'pid' => $worker['pid'],
                        'exit_code' => $exitCode,
                        'elapsed' => $elapsed
                    ], 'app');
                } else {
                    $stats['failed']++;
                    // Include worker output in log for debugging
                    $outputPreview = trim($stdout . $stderr);
                    if (strlen($outputPreview) > 500) {
                        $outputPreview = substr($outputPreview, 0, 500) . '... (truncated)';
                    }
                    aviationwx_log('warning', 'process pool: worker failed', [
                        'invocation_id' => $this->invocationId,
                        'script' => $this->scriptName,
                        'args' => $worker['args'],
                        'pid' => $worker['pid'],
                        'exit_code' => $exitCode,
                        'elapsed' => $elapsed,
                        'output' => $outputPreview ?: null
                    ], 'app');
                }
                
                unset($this->workers[$key]);
            }
        }
    }

    /**
     * True when the death came from a container-stop signal (SIGTERM/SIGKILL),
     * not from a worker fault.
     *
     * Encoded form: 143 (128+SIGTERM) or 137 (128+SIGKILL), what the
     * timeout/nice wrappers report when the worker dies by a stop signal.
     * Raw form: the wrapper itself was signaled; PHP reports that as a
     * negative exit code with the signum in termsig. Any other signal stays
     * a failure.
     *
     * @param int $exitCode Exit code from proc_get_status()
     * @param array $status proc_get_status() result for the child
     * @return bool
     */
    private function deathIsStopSignal($exitCode, array $status) {
        if ($exitCode === 143 || $exitCode === 137) {
            return true;
        }
        return $exitCode < 0
            && !empty($status['signaled'])
            && ($status['termsig'] === SIGTERM || $status['termsig'] === SIGKILL);
    }

    /**
     * Close all pipes for a worker
     * 
     * Closes all pipe resources (stdin, stdout, stderr) for a worker process.
     * Prevents resource leaks when workers are cleaned up.
     * 
     * @param array $pipes Array of pipe resources to close
     * @return void
     */
    private function closePipes(array $pipes) {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
    }
    
    /**
     * Wait for available slot in pool (max 5 minutes)
     * 
     * Blocks until a slot becomes available in the worker pool.
     * Periodically checks for finished workers and cleans them up.
     * Times out after 5 minutes to prevent indefinite blocking.
     * 
     * @return void
     */
    private function waitForSlot() {
        $maxWait = 300;
        $waited = 0;
        
        while (count($this->workers) >= $this->maxWorkers && $waited < $maxWait) {
            $dummyStats = ['completed' => 0, 'timed_out' => 0, 'failed' => 0, 'skipped' => 0, 'canceled' => 0];
            $this->cleanupFinished($dummyStats);
            
            if (count($this->workers) < $this->maxWorkers) {
                break;
            }
            
            usleep(100000);
            $waited += 0.1;
        }
        
        if ($waited >= $maxWait) {
            aviationwx_log('error', 'process pool: timeout waiting for slot', [
                'invocation_id' => $this->invocationId,
                'script' => $this->scriptName,
                'max_workers' => $this->maxWorkers,
                'active_workers' => count($this->workers)
            ], 'app', true);
        }
    }
    
    /**
     * Cleanup: terminate all remaining workers (call on script exit)
     * 
     * Terminates all active workers and cleans up resources.
     * Should be called on script exit (via register_shutdown_function).
     * Attempts graceful termination (SIGTERM) first, then force kill (SIGKILL).
     * 
     * @return void
     */
    public function cleanup() {
        foreach ($this->workers as $worker) {
            $status = @proc_get_status($worker['proc']);
            if ($status && $status['running']) {
                @proc_terminate($worker['proc'], SIGTERM);
                usleep(100000);
                $status = @proc_get_status($worker['proc']);
                if ($status && $status['running']) {
                    @proc_terminate($worker['proc'], SIGKILL);
                }
            }
            @proc_close($worker['proc']);
            $this->closePipes($worker['pipes']);
        }
        $this->workers = [];
        $this->activeJobs = [];
    }
}

