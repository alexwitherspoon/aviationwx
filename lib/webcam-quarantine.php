<?php
/**
 * Webcam Image Quarantine System
 * 
 * Preserves rejected images with metadata for debugging
 */

require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/logger.php';

/**
 * Move rejected image to quarantine with metadata log
 * 
 * @param string $sourceFile Path to rejected image file
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index (0-based)
 * @param string $reason Rejection reason (e.g., 'no_exif', 'invalid_dimensions', 'too_old')
 * @param array $context Additional context for debugging
 * @return bool True if quarantined successfully, false otherwise. A failed
 * metadata log write does not change the return: the image is already out of
 * the serving path, and the missing record is logged as an error.
 */
function quarantineImage(string $sourceFile, string $airportId, int $camIndex, string $reason, array $context = []): bool {
    require_once __DIR__ . '/cache-paths.php';
    $quarantineDir = getWebcamQuarantineDir($airportId, $camIndex);
    
    if (!is_dir($quarantineDir)) {
        if (!@mkdir($quarantineDir, 0755, true)) {
            aviationwx_log('error', 'quarantine: failed to create directory', [
                'dir' => $quarantineDir
            ], 'app');
            return false;
        }
    }
    
    $timestamp = time();
    $basename = basename($sourceFile);
    $quarantinePath = $quarantineDir . '/' . $timestamp . '_' . $basename;
    $logPath = $quarantinePath . '.log';
    
    // Move image to quarantine
    if (!@rename($sourceFile, $quarantinePath)) {
        if (@copy($sourceFile, $quarantinePath)) {
            @unlink($sourceFile);
        } else {
            return false;
        }
    }
    
    // Write metadata log
    $logData = [
        'timestamp' => $timestamp,
        'timestamp_iso' => gmdate('Y-m-d\TH:i:s\Z', $timestamp),
        'airport' => $airportId,
        'cam' => $camIndex,
        'original_file' => $sourceFile,
        'reason' => $reason,
        'context' => $context,
        'file_size' => file_exists($quarantinePath) ? filesize($quarantinePath) : 0,
        'file_mtime' => file_exists($quarantinePath) ? filemtime($quarantinePath) : 0
    ];
    
    // The image move above already succeeded: even if this write fails, the
    // frame is out of every serving scan, so quarantine still counts as done
    // and the return value stays true. But a missing metadata record is a
    // loud error, not a silent info line: whoever pulls the file back out of
    // quarantine later has nothing telling them why it was rejected.
    //
    // Logged at the default non-internal rate, like the other webcam write
    // failures (quarantine dir creation, manifest write). The frame is already
    // off the serving path, so a missing metadata record is a debug-trail gap,
    // not a serving failure. It stays out of the internal error count so it
    // cannot drive the health status or alert threshold on its own.
    $encoded = json_encode($logData, JSON_PRETTY_PRINT);
    $encodeFailed = ($encoded === false);
    $encodeError = $encodeFailed ? json_last_error_msg() : null;
    $writeOk = $encodeFailed ? false : @file_put_contents($logPath, $encoded);

    if ($encodeFailed || $writeOk === false) {
        // Sanitize the fields that can carry invalid UTF-8 so this entry
        // always encodes. A dirty basename (invalid UTF-8 in the quarantined
        // filename) would otherwise make json_encode fail inside
        // aviationwx_log and degrade the whole line to a bare newline: the
        // loud error going silent in exactly the case this branch exists to
        // catch.
        $errorContext = [
            'airport' => quarantineLogSafeString($airportId),
            'cam' => $camIndex,
            'file' => quarantineLogSafeString(basename($quarantinePath)),
            'log_path' => quarantineLogSafeString($logPath),
            'reason' => quarantineLogSafeString($reason),
            'note' => 'image quarantined but no metadata record exists'
        ];
        if ($encodeFailed) {
            // Name the encoder failure so an operator does not chase disk or
            // permissions when the payload itself was unencodable.
            $errorContext['encode_error'] = $encodeError;
        }
        aviationwx_log('error', 'quarantine: metadata log write failed', $errorContext, 'app');
    } else {
        aviationwx_log('info', 'quarantine: image quarantined', [
            'airport' => $airportId,
            'cam' => $camIndex,
            'file' => basename($quarantinePath),
            'reason' => $reason
        ], 'app');
    }

    return true;
}

/**
 * Return a version of $value that json_encode() will always accept.
 *
 * A quarantined filename can carry invalid UTF-8, and that basename lands
 * in the error entry's file/log_path fields. aviationwx_log() json_encodes
 * the whole entry, so one bad byte would turn the line into a bare newline
 * and lose the error. Invalid bytes become U+FFFD: visible, not silent.
 *
 * @param string $value Raw string; may carry invalid UTF-8
 * @return string Encodable string. Invalid bytes become U+FFFD, or '' if
 *         the value cannot be encoded at all.
 */
function quarantineLogSafeString(string $value): string {
    $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded === false) {
        return '';
    }
    $decoded = json_decode($encoded, true);
    return is_string($decoded) ? $decoded : '';
}

/**
 * Get quarantine statistics for a camera
 * 
 * @param string $airportId Airport identifier
 * @param int $camIndex Camera index
 * @return array Statistics: ['total' => int, 'by_reason' => array]
 */
function getQuarantineStats(string $airportId, int $camIndex): array {
    require_once __DIR__ . '/cache-paths.php';
    $quarantineDir = getWebcamQuarantineDir($airportId, $camIndex);
    
    if (!is_dir($quarantineDir)) {
        return ['total' => 0, 'by_reason' => []];
    }
    
    $files = glob($quarantineDir . '/*.log');
    $stats = ['total' => count($files), 'by_reason' => []];
    
    foreach ($files as $logFile) {
        $data = json_decode(file_get_contents($logFile), true);
        $reason = $data['reason'] ?? 'unknown';
        $stats['by_reason'][$reason] = ($stats['by_reason'][$reason] ?? 0) + 1;
    }
    
    return $stats;
}

/**
 * Clean up old quarantined files
 * 
 * @param int $maxAgeDays Maximum age in days (default: 7)
 * @return array Cleanup summary: ['deleted' => int, 'errors' => int]
 */
function cleanupQuarantine(int $maxAgeDays = 7): array {
    require_once __DIR__ . '/cache-paths.php';
    $quarantineBaseDir = CACHE_WEBCAMS_DIR . '/quarantine';
    $maxAge = time() - ($maxAgeDays * 86400);
    $deleted = 0;
    $errors = 0;
    
    if (!is_dir($quarantineBaseDir)) {
        return ['deleted' => 0, 'errors' => 0];
    }
    
    // Find all files (images + logs) older than maxAge
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($quarantineBaseDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getMTime() < $maxAge) {
            if (@unlink($file->getPathname())) {
                $deleted++;
            } else {
                $errors++;
            }
        }
    }
    
    // Clean up empty directories
    foreach ($iterator as $dir) {
        if ($dir->isDir()) {
            @rmdir($dir->getPathname()); // Will only succeed if empty
        }
    }
    
    aviationwx_log('info', 'quarantine: cleanup complete', [
        'max_age_days' => $maxAgeDays,
        'deleted' => $deleted,
        'errors' => $errors
    ], 'app');
    
    return ['deleted' => $deleted, 'errors' => $errors];
}
