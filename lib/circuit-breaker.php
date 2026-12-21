<?php
/**
 * Circuit Breaker Utility
 * Shared circuit breaker logic for weather and webcam sources
 * Implements exponential backoff with severity-based scaling
 */

require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/cache-paths.php';
require_once __DIR__ . '/weather-backoff-headers.php';

/**
 * Read the backoff file with a shared lock.
 *
 * Writers hold LOCK_EX across the whole read-modify-write cycle (truncate,
 * rewrite), so an unlocked file_get_contents racing that cycle can catch the
 * file mid-write. Empty or partial content decodes to null, which reads as
 * "no state" and silently closes a breaker that should be open. LOCK_SH
 * blocks until the in-flight writer finishes, so the read sees the old
 * contents or the new ones, never a fragment.
 *
 * @param string $backoffFile Path to backoff.json file
 * @return array<string, mixed>|null Decoded state map, or null when the file
 *   is missing, unreadable, or undecodable (callers treat null as "no state")
 */
function readCircuitBreakerBackoffFileLocked($backoffFile): ?array
{
    $fp = @fopen($backoffFile, 'rb');
    if ($fp === false) {
        // Fall back to the plain read: if the file cannot be opened at all
        // there is nothing left to try, and file_get_contents fails the same
        // way, but keep the fallback path identical to the pre-lock reader.
        $content = @file_get_contents($backoffFile);
        if ($content === false || $content === '') {
            return null;
        }
        $data = @json_decode($content, true);

        return is_array($data) ? $data : null;
    }

    // If the shared lock cannot be taken, read anyway: that degrades to the
    // pre-lock behavior instead of losing the read entirely.
    $locked = @flock($fp, LOCK_SH);
    $content = @stream_get_contents($fp);
    if ($locked) {
        @flock($fp, LOCK_UN);
    }
    @fclose($fp);

    if ($content === false || $content === '') {
        return null;
    }

    $data = @json_decode($content, true);

    return is_array($data) ? $data : null;
}

/**
 * Base circuit breaker check
 * 
 * Checks if a resource should be skipped due to circuit breaker backoff.
 * Returns skip status, remaining backoff time, and failure count.
 * 
 * @param string $key Unique identifier (e.g., 'kspb_weather_primary' or 'kspb_0')
 * @param string $backoffFile Path to backoff.json file
 * @return array {
 *   'skip' => bool,              // True if should skip (circuit open)
 *   'reason' => string,          // Reason for skip ('circuit_open' or '')
 *   'backoff_remaining' => int,  // Seconds remaining in backoff period
 *   'failures' => int,           // Number of consecutive failures
 *   'failure_generation' => int, // Monotonic failure counter; survives success resets
 *   'last_failure_reason' => string|null  // Reason for last failure (if available)
 * }
 */
function checkCircuitBreakerBase($key, $backoffFile) {
    if (!file_exists($backoffFile)) {
        return ['skip' => false, 'reason' => '', 'backoff_remaining' => 0, 'failures' => 0, 'failure_generation' => 0, 'last_failure_reason' => null];
    }
    
    // Clear stat cache to ensure we read the latest file contents
    clearstatcache(true, $backoffFile);
    // Locked read: a writer rewrites this file under LOCK_EX, so an unlocked
    // read can catch it mid-cycle, decode empty content to null, and treat a
    // live breaker as "no state".
    $backoffData = readCircuitBreakerBackoffFileLocked($backoffFile) ?? [];
    
    // Capture the clock only after the locked read: that read blocks behind an
    // in-flight writer, so a timestamp taken before it can be stale by the
    // time the state lands. Judging next_allowed_time against a pre-block
    // timestamp reports an already-expired backoff as still open.
    $now = time();
    
    if (!isset($backoffData[$key])) {
        return ['skip' => false, 'reason' => '', 'backoff_remaining' => 0, 'failures' => 0, 'failure_generation' => 0, 'last_failure_reason' => null];
    }
    
    $state = $backoffData[$key];
    $failures = (int)($state['failures'] ?? 0);
    $failureGeneration = (int)($state['failure_generation'] ?? 0);
    $nextAllowed = (int)($state['next_allowed_time'] ?? 0);
    
    // Only open circuit if we've reached the failure threshold
    // This prevents opening on a single failure
    if ($failures < CIRCUIT_BREAKER_FAILURE_THRESHOLD) {
        // Not enough failures yet - allow request
        return ['skip' => false, 'reason' => '', 'backoff_remaining' => 0, 'failures' => $failures, 'failure_generation' => $failureGeneration, 'last_failure_reason' => null];
    }
    
    // If nextAllowed <= now, backoff has expired
    if ($nextAllowed > $now) {
        $remaining = $nextAllowed - $now;
        $failureReason = $state['last_failure_reason'] ?? null;
        return [
            'skip' => true,
            'reason' => 'circuit_open',
            'backoff_remaining' => $remaining,
            'failures' => $failures,
            'failure_generation' => $failureGeneration,
            'last_failure_reason' => $failureReason
        ];
    }
    
    // Backoff expired - entry will be cleaned up lazily on next write. Report
    // the stored count, not 0: a guarded success reset takes this as its
    // baseline, and a 0 baseline would make it refuse to clear the entry.
    return ['skip' => false, 'reason' => '', 'backoff_remaining' => 0, 'failures' => $failures, 'failure_generation' => $failureGeneration, 'last_failure_reason' => null];
}

/**
 * Base failure recording with file locking
 * 
 * Records a failure and updates exponential backoff state.
 * Uses file locking to prevent race conditions in concurrent environments.
 * Implements error-type-specific backoff strategies:
 *   - 429 (Rate Limit): Short backoff (2s base), minimal growth; Retry-After / X-RateLimit-Reset
 *     on 429/503 can extend the wait up to BACKOFF_MAX_RETRY_AFTER_SECONDS (15 min)
 *   - Transient errors (5xx, network): Moderate backoff (10s base), exponential growth, capped at 10 min
 *   - Permanent errors (4xx auth/config): Long backoff (2x multiplier), capped at 30 min
 * 
 * Circuit breaker only opens after CIRCUIT_BREAKER_FAILURE_THRESHOLD consecutive failures.
 * 
 * @param string $key Unique identifier
 * @param string $backoffFile Path to backoff.json file
 * @param string $severity 'transient' or 'permanent' (default: 'transient')
 *   - transient: Normal backoff scaling
 *   - permanent: 2x multiplier (for auth errors, config issues, etc.)
 * @param int|null $httpCode HTTP status code (4xx/5xx) if available, null otherwise
 * @param string|null $failureReason Human-readable reason for the failure (e.g., 'EXIF validation failed', 'HTTP 503')
 * @param array<string, string>|null $responseHeaders Lowercase upstream headers (Retry-After, X-RateLimit-*)
 * @return void
 */
function recordCircuitBreakerFailureBase(
    $key,
    $backoffFile,
    $severity = 'transient',
    $httpCode = null,
    $failureReason = null,
    ?array $responseHeaders = null
) {
    $cacheDir = dirname($backoffFile);
    if (!file_exists($cacheDir)) {
        if (!@mkdir($cacheDir, 0755, true)) {
            error_log("Failed to create cache directory: {$cacheDir}");
            return;
        }
    }
    
    $now = time();
    
    // Use file locking to prevent race conditions
    $fp = @fopen($backoffFile, 'c+'); // c+ = read/write, create if not exists
    if ($fp === false) {
        // Can't open, fall back to non-locked write (non-critical)
        $backoffData = [];
        if (file_exists($backoffFile)) {
            $backoffData = @json_decode(@file_get_contents($backoffFile), true) ?: [];
        }
        
    if (!isset($backoffData[$key])) {
        $backoffData[$key] = ['failures' => 0, 'next_allowed_time' => 0, 'last_attempt' => 0, 'backoff_seconds' => 0];
    }
    
    $state = &$backoffData[$key];
    $state['failures'] = ((int)($state['failures'] ?? 0)) + 1;
    // Monotonic counter; a success reset never lowers it. Guarded resets
    // compare generations, so a newer failure survives even when an
    // intervening success reset the raw count back below the baseline.
    $state['failure_generation'] = (int)($state['failure_generation'] ?? 0) + 1;
    $state['last_attempt'] = $now;
    
    // Store HTTP code if provided and is 4xx/5xx
    if ($httpCode !== null && $httpCode >= 400 && $httpCode < 600) {
        $state['last_http_code'] = (int)$httpCode;
        $state['last_error_time'] = $now;
    }
    
    // Store failure reason (always store if provided, even if HTTP code is not 4xx/5xx)
    if ($failureReason !== null && $failureReason !== '') {
        $state['last_failure_reason'] = $failureReason;
    } elseif ($httpCode !== null && $httpCode >= 400 && $httpCode < 600) {
        // If no explicit reason provided but we have an HTTP error code, generate a reason
        $state['last_failure_reason'] = "HTTP {$httpCode}";
    } elseif (!isset($state['last_failure_reason'])) {
        // Preserve existing reason if no new one provided
        $state['last_failure_reason'] = 'unknown';
    }
    
    $failures = $state['failures'];
    $backoffSeconds = circuitBreakerComputeBackoffSeconds(
        $failures,
        $severity,
        $httpCode,
        $responseHeaders,
        $now
    );

    $state['backoff_seconds'] = $backoffSeconds;
    // Never shrink an open cooldown: keep the later of the stored and computed deadlines.
    $state['next_allowed_time'] = max((int)($state['next_allowed_time'] ?? 0), $now + $backoffSeconds);
        
        @file_put_contents($backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
        return;
    }
    
    // Lock file for exclusive access
    if (@flock($fp, LOCK_EX)) {
        // Read with lock held
        $content = @stream_get_contents($fp);
        if ($content === false || $content === '') {
            $backoffData = [];
        } else {
            rewind($fp);
            $backoffData = @json_decode($content, true) ?: [];
        }
    } else {
        // Lock failed, fall back to non-locked read
        @fclose($fp);
        $backoffData = [];
        if (file_exists($backoffFile)) {
            $backoffData = @json_decode(@file_get_contents($backoffFile), true) ?: [];
        }
        @file_put_contents($backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
        return;
    }
    
    if (!isset($backoffData[$key])) {
        $backoffData[$key] = ['failures' => 0, 'next_allowed_time' => 0, 'last_attempt' => 0, 'backoff_seconds' => 0];
    }
    
    $state = &$backoffData[$key];
    $state['failures'] = ((int)($state['failures'] ?? 0)) + 1;
    // Monotonic counter; a success reset never lowers it. Guarded resets
    // compare generations, so a newer failure survives even when an
    // intervening success reset the raw count back below the baseline.
    $state['failure_generation'] = (int)($state['failure_generation'] ?? 0) + 1;
    $state['last_attempt'] = $now;
    
    // Store HTTP code if provided and is 4xx/5xx
    if ($httpCode !== null && $httpCode >= 400 && $httpCode < 600) {
        $state['last_http_code'] = (int)$httpCode;
        $state['last_error_time'] = $now;
    }
    
    // Store failure reason (always store if provided, even if HTTP code is not 4xx/5xx)
    if ($failureReason !== null && $failureReason !== '') {
        $state['last_failure_reason'] = $failureReason;
    } elseif ($httpCode !== null && $httpCode >= 400 && $httpCode < 600) {
        // If no explicit reason provided but we have an HTTP error code, generate a reason
        $state['last_failure_reason'] = "HTTP {$httpCode}";
    } elseif (!isset($state['last_failure_reason'])) {
        // Preserve existing reason if no new one provided
        $state['last_failure_reason'] = 'unknown';
    }
    
    $failures = $state['failures'];
    $backoffSeconds = circuitBreakerComputeBackoffSeconds(
        $failures,
        $severity,
        $httpCode,
        $responseHeaders,
        $now
    );

    $state['backoff_seconds'] = $backoffSeconds;
    // Never shrink an open cooldown: keep the later of the stored and computed deadlines.
    $state['next_allowed_time'] = max((int)($state['next_allowed_time'] ?? 0), $now + $backoffSeconds);
    
    // Write with lock held
    @ftruncate($fp, 0);
    @rewind($fp);
    @fwrite($fp, json_encode($backoffData, JSON_PRETTY_PRINT));
    @fflush($fp);
    @flock($fp, LOCK_UN);
    @fclose($fp);
}

/**
 * Base success recording with file locking
 * 
 * Records a successful operation and resets circuit breaker state.
 * Clears failure count and backoff period. Uses file locking for thread safety.
 * 
 * @param string $key Unique identifier
 * @param string $backoffFile Path to backoff.json file
 * @param int|null $maxFailureGeneration Optional guard: the failure generation
 *   the caller last observed for this key. When set and the generation under
 *   the lock is higher, a failure newer than that observation was recorded
 *   while the caller was working (a different worker's failure), so the
 *   backoff is left intact instead of cleared. The generation only moves
 *   forward, so this stays true even after an intervening success reset the
 *   raw failure count. When null, the reset is unconditional.
 * @return void
 */
function recordCircuitBreakerSuccessBase($key, $backoffFile, $maxFailureGeneration = null) {
    $cacheDir = dirname($backoffFile);
    if (!file_exists($cacheDir)) {
        if (!@mkdir($cacheDir, 0755, true)) {
            error_log("Failed to create cache directory: {$cacheDir}");
            return;
        }
    }
    
    $now = time();
    
    // Use file locking to prevent race conditions
    $lockHeld = false;
    $fp = @fopen($backoffFile, 'c+'); // c+ = read/write, create if not exists
    if ($fp === false) {
        // No handle, no lock. Guarded resets bail at the lock check below;
        // unguarded callers keep the best-effort write.
        $backoffData = [];
        if (file_exists($backoffFile)) {
            $backoffData = @json_decode(@file_get_contents($backoffFile), true) ?: [];
        }
    } else {
        // Lock file for exclusive access
        if (@flock($fp, LOCK_EX)) {
            $lockHeld = true;
            // Read with lock held
            $content = @stream_get_contents($fp);
            if ($content === false || $content === '') {
                $backoffData = [];
            } else {
                rewind($fp);
                $backoffData = @json_decode($content, true) ?: [];
            }
        } else {
            // Lock failed, fall back to non-locked read
            $backoffData = [];
            if (file_exists($backoffFile)) {
                $backoffData = @json_decode(@file_get_contents($backoffFile), true) ?: [];
            }
        }
    }
    
    if (!isset($backoffData[$key])) {
        if (isset($fp) && $fp !== false) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
        return; // No previous state to reset
    }

    // A guarded reset needs the lock across its whole read-check-write. The
    // degraded paths above read without the lock, so their guard snapshot is
    // stale and a failure landing between read and write would be clobbered.
    // Leave the entry alone instead: the backoff expires on its own and the
    // next probe re-evaluates. Unguarded callers keep the best-effort write.
    if ($maxFailureGeneration !== null && !$lockHeld) {
        if (isset($fp) && $fp !== false) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
        return;
    }

    // Guarded reset: a higher failure generation than the caller last observed
    // means another worker recorded a failure while this caller was in flight.
    // That backoff is newer than anything this success can vouch for, so leave
    // it alone. Generations, not the raw count: an intervening success can
    // reset the count back below the baseline, hiding a newer failure that the
    // generation still exposes. For a guarded caller this check and the reset
    // below run under the same lock; the no-lock degraded path returned above.
    if ($maxFailureGeneration !== null
        && (int) ($backoffData[$key]['failure_generation'] ?? 0) > (int) $maxFailureGeneration) {
        if (isset($fp) && $fp !== false) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
        return;
    }

    // Reset on success - clear HTTP code and failure reason tracking. The
    // failure generation is kept: it only moves forward, so a later guarded
    // reset can still tell its baseline apart from a newer failure.
    $backoffData[$key] = [
        'failures' => 0,
        'failure_generation' => (int) ($backoffData[$key]['failure_generation'] ?? 0),
        'next_allowed_time' => 0,
        'last_attempt' => $now,
        'backoff_seconds' => 0
    ];
    // Explicitly remove HTTP error and failure reason tracking on success
    unset($backoffData[$key]['last_http_code']);
    unset($backoffData[$key]['last_error_time']);
    unset($backoffData[$key]['last_failure_reason']);
    
    if (isset($fp) && $fp !== false) {
        if (@flock($fp, LOCK_EX)) {
            // Write with lock held
            @ftruncate($fp, 0);
            @rewind($fp);
            @fwrite($fp, json_encode($backoffData, JSON_PRETTY_PRINT));
            @fflush($fp);
            @flock($fp, LOCK_UN);
            @fclose($fp);
        } else {
            // Lock failed, close and fall back
            @fclose($fp);
            @file_put_contents($backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
        }
    } else {
        // File handle not available, fall back to file_put_contents with lock
        @file_put_contents($backoffFile, json_encode($backoffData, JSON_PRETTY_PRINT), LOCK_EX);
    }
}

/**
 * Tombstone stale entries in backoff.json.
 *
 * An entry is stale when its last attempt is older than $maxAge and its
 * cooldown has already expired. Stale entries are reset in place instead of
 * deleted: failures, deadline, and backoff go to zero while
 * failure_generation is kept. Deleting the entry would restart the
 * generation at 1 on the next failure, and a success that captured an older
 * generation before this cleanup ran would then pass the guard in
 * recordCircuitBreakerSuccessBase and clear failures recorded after it.
 *
 * The read-modify-write holds LOCK_EX, the same exclusive lock the failure
 * and success writers hold, so cleanup cannot overwrite a concurrent
 * failure's write with a snapshot taken before the failure landed. If the
 * lock cannot be taken the file is left alone: a skipped cleanup run is
 * cheaper than clobbering live breaker state.
 *
 * The write path reports what it cannot do. A short or failed tombstone
 * write restores the original contents and logs the outcome; if the
 * restore also fails, that is logged too. A file that cannot be encoded
 * (INF/NAN from an already-corrupt value) is left untouched. The summary
 * counts a reset only when the rewrite's fwrite reports a full write.
 *
 * @param string $file Path to backoff.json
 * @param int $maxAge Seconds an entry must be idle before it counts as stale
 * @param array &$stats Unused, kept for parity with the other cleanup helpers
 * @param bool $dryRun Count stale entries without writing
 * @param bool $verbose Print one line per tombstoned entry
 * @return void
 */
function cleanupBackoffEntries(
    string $file,
    int $maxAge,
    array &$stats,
    bool $dryRun,
    bool $verbose
): void {
    if (!file_exists($file)) {
        if ($verbose) {
            echo "  Backoff entries: File not found\n";
        }
        return;
    }

    $fp = @fopen($file, 'r+');
    if ($fp === false) {
        return;
    }

    if (!@flock($fp, LOCK_EX)) {
        @fclose($fp);
        return;
    }

    $content = @stream_get_contents($fp);
    if ($content === false || $content === '') {
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return;
    }

    $data = @json_decode($content, true);
    if (!is_array($data)) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return;
    }

    $now = time();
    $removed = 0;
    $modified = false;
    $deferredVerboseLines = [];

    foreach ($data as $key => $entry) {
        if (!is_array($entry)) {
            continue;
        }

        // Check last_attempt timestamp
        $lastAttempt = $entry['last_attempt'] ?? 0;
        $nextAllowed = $entry['next_allowed_time'] ?? 0;

        // Reset if both are old and the circuit is not open
        if ($lastAttempt > 0 && ($now - $lastAttempt) > $maxAge && $nextAllowed <= $now) {
            // Tombstone, not delete: keep failure_generation so the guard in
            // recordCircuitBreakerSuccessBase still catches failures recorded
            // after a success captured its baseline. The shape matches the
            // success reset; replacing the whole entry also drops the optional
            // last_http_code / last_error_time / last_failure_reason fields.
            $data[$key] = [
                'failures' => 0,
                'failure_generation' => (int) ($entry['failure_generation'] ?? 0),
                'next_allowed_time' => 0,
                'last_attempt' => $now,
                'backoff_seconds' => 0
            ];
            $removed++;
            $modified = true;
            if ($verbose) {
                $idleDays = (int) floor(($now - $lastAttempt) / 86400);
                $deferredVerboseLines[] = "  ♻️  Backoff entry: {$key} (idle {$idleDays}d; reset, generation kept)\n";
            }
        }
    }

    $rewritten = false;
    if ($modified && !$dryRun) {
        $json = json_encode($data, JSON_PRETTY_PRINT);
        if ($json === false) {
            // INF/NAN values in an already-corrupt file cannot be encoded.
            // Leave the file untouched and log it; the summary below must not
            // claim a reset that never hit disk.
            error_log("cleanupBackoffEntries: could not encode backoff rewrite for {$file}; file left untouched");
        } else {
            @ftruncate($fp, 0);
            @rewind($fp);
            $written = @fwrite($fp, $json);
            @fflush($fp);
            if ($written !== strlen($json)) {
                // Tombstone write failed or short-wrote (ENOSPC, quota). A
                // truncated file decodes as "no state" and closes every
                // breaker, so put the original contents back. The restore can
                // fail the same way; report whichever outcome actually
                // happened instead of asserting restoration unconditionally.
                @ftruncate($fp, 0);
                @rewind($fp);
                $restored = @fwrite($fp, $content);
                @fflush($fp);
                if ($restored !== strlen($content)) {
                    error_log("cleanupBackoffEntries: backoff rewrite incomplete for {$file} and restore also failed; file may be truncated or empty");
                } else {
                    error_log("cleanupBackoffEntries: backoff rewrite incomplete for {$file}; restored prior contents");
                }
            } else {
                $rewritten = true;
            }
        }
    }

    @flock($fp, LOCK_UN);
    @fclose($fp);

    // Per-entry reset lines wait for the write verdict. If the rewrite did
    // not land, the summary reports the miss and a per-entry "reset" claim
    // would contradict it in the same run. Dry runs still print them; there
    // is no write verdict to wait for.
    if ($verbose && ($dryRun || $rewritten)) {
        foreach ($deferredVerboseLines as $line) {
            echo $line;
        }
    }

    if ($removed > 0 || $verbose) {
        if (!$dryRun && $modified && !$rewritten) {
            // The tombstone did not land: either the rewrite could not be
            // encoded, or the write failed and the file was restored. Report
            // the miss instead of a reset count.
            echo "  Backoff entries (backup): nothing written, {$removed} stale entries not reset\n";
        } else {
            $action = $dryRun ? 'Would reset' : 'Reset';
            echo "  Backoff entries (backup): {$action} {$removed} stale entries\n";
        }
    }
}

/**
 * Whether HTTP status should update the shared global breaker for this credential.
 */
function weatherGlobalCircuitBreakerShouldCoordinate(?int $httpCode): bool
{
    return $httpCode === 429 || $httpCode === HTTP_STATUS_SERVICE_UNAVAILABLE;
}

/**
 * Backoff key shared by all airports using the same provider credential fingerprint.
 *
 * @param array<string, mixed> $sourceConfig weather_sources entry (must include type)
 */
function weatherGlobalCircuitBreakerKey(string $provider, array $sourceConfig): string
{
    require_once __DIR__ . '/upstream-rate-limit.php';

    return 'global_weather_' . $provider . '_' . upstreamRateGlobalCredentialFingerprint($provider, $sourceConfig);
}

/**
 * Check if weather API should be skipped due to backoff
 *
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param string $sourceType Weather source type (tempest, metar, etc.)
 * @param array<string, mixed>|null $sourceConfig When set, also checks global_weather_* for this credential
 * @return array {
 *   'skip' => bool,
 *   'reason' => string,
 *   'backoff_remaining' => int,
 *   'failures' => int,
 *   'last_failure_reason' => string|null
 * }
 */
function checkWeatherCircuitBreaker($airportId, $sourceType, ?array $sourceConfig = null) {
    if (!ensureCacheDir(CACHE_BASE_DIR)) {
        error_log("Failed to create cache directory: " . CACHE_BASE_DIR);
        return ['skip' => false, 'reason' => '', 'backoff_remaining' => 0, 'failures' => 0, 'last_failure_reason' => null];
    }
    $key = $airportId . '_weather_' . $sourceType;
    $result = checkCircuitBreakerBase($key, CACHE_BACKOFF_FILE);
    if ($result['skip']) {
        return $result;
    }

    if ($sourceConfig === null || ($sourceConfig['type'] ?? '') !== $sourceType) {
        return $result;
    }

    $globalKey = weatherGlobalCircuitBreakerKey($sourceType, $sourceConfig);
    $globalResult = checkCircuitBreakerBase($globalKey, CACHE_BACKOFF_FILE);
    if ($globalResult['skip']) {
        $globalResult['reason'] = 'global_circuit_open';

        return $globalResult;
    }

    return $result;
}

/**
 * Record a weather API failure and update backoff state
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param string $sourceType Weather source type (tempest, metar, etc.)
 * @param string $severity 'transient' or 'permanent' (default: 'transient')
 * @param int|null $httpCode HTTP status code (4xx/5xx) if available, null otherwise
 * @param string|null $failureReason Human-readable reason for the failure (e.g., 'API rate limit exceeded', 'HTTP 503')
 * @param array<string, mixed>|null $sourceConfig When set, 429/503 also update global_weather_* for this credential
 * @param array<string, string>|null $responseHeaders Lowercase upstream headers from the failed response
 * @return void
 */
function recordWeatherFailure(
    $airportId,
    $sourceType,
    $severity = 'transient',
    $httpCode = null,
    $failureReason = null,
    ?array $sourceConfig = null,
    ?array $responseHeaders = null
) {
    if (!ensureCacheDir(CACHE_BASE_DIR)) {
        error_log("Failed to create cache directory: " . CACHE_BASE_DIR);
        return;
    }
    $key = $airportId . '_weather_' . $sourceType;
    recordCircuitBreakerFailureBase($key, CACHE_BACKOFF_FILE, $severity, $httpCode, $failureReason, $responseHeaders);

    if ($sourceConfig !== null
        && ($sourceConfig['type'] ?? '') === $sourceType
        && weatherGlobalCircuitBreakerShouldCoordinate($httpCode)
    ) {
        $globalKey = weatherGlobalCircuitBreakerKey($sourceType, $sourceConfig);
        recordCircuitBreakerFailureBase($globalKey, CACHE_BACKOFF_FILE, $severity, $httpCode, $failureReason, $responseHeaders);
    }
}

/**
 * Record a weather API success and reset backoff state
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param string $sourceType Weather source type (tempest, metar, etc.)
 * @param array<string, mixed>|null $sourceConfig When set, also clears global_weather_* for this credential
 * @return void
 */
function recordWeatherSuccess($airportId, $sourceType, ?array $sourceConfig = null) {
    $key = $airportId . '_weather_' . $sourceType;
    recordCircuitBreakerSuccessBase($key, CACHE_BACKOFF_FILE);

    if ($sourceConfig !== null && ($sourceConfig['type'] ?? '') === $sourceType) {
        $globalKey = weatherGlobalCircuitBreakerKey($sourceType, $sourceConfig);
        recordCircuitBreakerSuccessBase($globalKey, CACHE_BACKOFF_FILE);
    }
}

/**
 * Check if webcam should be skipped due to backoff
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param int $camIndex Camera index (0-based)
 * @return array {
 *   'skip' => bool,              // True if should skip (circuit open)
 *   'reason' => string,          // Reason for skip ('circuit_open' or '')
 *   'backoff_remaining' => int,  // Seconds remaining in backoff period
 *   'failures' => int,           // Number of consecutive failures
 *   'last_failure_reason' => string|null  // Reason for last failure (if available)
 * }
 */
function checkWebcamCircuitBreaker($airportId, $camIndex) {
    if (!ensureCacheDir(CACHE_BASE_DIR)) {
        error_log("Failed to create cache directory: " . CACHE_BASE_DIR);
        return ['skip' => false, 'reason' => '', 'backoff_remaining' => 0, 'failures' => 0, 'last_failure_reason' => null];
    }
    $key = $airportId . '_' . $camIndex;
    return checkCircuitBreakerBase($key, CACHE_BACKOFF_FILE);
}

/**
 * Record a webcam failure and update backoff state
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param int $camIndex Camera index (0-based)
 * @param string $severity 'transient' or 'permanent' (default: 'transient')
 * @param int|null $httpCode HTTP status code (4xx/5xx) if available, null otherwise
 * @param string|null $failureReason Human-readable reason for the failure (e.g., 'EXIF validation failed', 'HTTP 503')
 * @return void
 */
function recordWebcamFailure($airportId, $camIndex, $severity = 'transient', $httpCode = null, $failureReason = null) {
    if (!ensureCacheDir(CACHE_BASE_DIR)) {
        error_log("Failed to create cache directory: " . CACHE_BASE_DIR);
        return;
    }
    $key = $airportId . '_' . $camIndex;
    recordCircuitBreakerFailureBase($key, CACHE_BACKOFF_FILE, $severity, $httpCode, $failureReason);
}

/**
 * Record a webcam success and reset backoff state
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param int $camIndex Camera index (0-based)
 * @return void
 */
function recordWebcamSuccess($airportId, $camIndex) {
    $key = $airportId . '_' . $camIndex;
    recordCircuitBreakerSuccessBase($key, CACHE_BACKOFF_FILE);
}

