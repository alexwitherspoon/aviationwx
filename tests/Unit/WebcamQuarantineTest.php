<?php
/**
 * Unit Tests for the quarantine metadata log (issue #547).
 *
 * quarantineImage() moves the rejected image out of every serving scan
 * first, then writes a metadata log explaining the rejection. If the log
 * write fails the move has already happened, so the function still returns
 * true, but the missing record must be a loud error, not a silent info
 * line: whoever pulls the file back out of quarantine later has nothing
 * else telling them why it was rejected.
 */

namespace AviationWX\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/cache-paths.php';
require_once __DIR__ . '/../../lib/webcam-quarantine.php';

class WebcamQuarantineTest extends TestCase
{
    private string $sourceDir;
    private string $airport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sourceDir = sys_get_temp_dir() . '/quarantine_log_test_' . uniqid();
        @mkdir($this->sourceDir, 0755, true);
        $this->airport = 'quaranlog_' . uniqid();
    }

    protected function tearDown(): void
    {
        // getWebcamQuarantineDir() appends /<cam>, so removing only that
        // leaf orphans the airport-level directory. Remove the airport
        // directory itself so each run leaves no empty parent behind.
        $this->rmrf(dirname(getWebcamQuarantineDir($this->airport, 0)));
        $this->rmrf($this->sourceDir);
        parent::tearDown();
    }

    /**
     * A few bytes are enough: quarantineImage moves the file, it does not
     * inspect the image.
     */
    private function createSource(string $filename): string
    {
        $path = $this->sourceDir . '/' . $filename;
        file_put_contents($path, "\xFF\xD8\xFF\xD9" . str_repeat("\x00", 8));
        return $path;
    }

    /**
     * App-log entries appended during the wrapped call, filtered to this
     * test's airport. aviationwx_log can append unrelated lines around a
     * call, so the airport context is the discriminator, not the raw append
     * count.
     */
    private function captureLogEntries(callable $action, string $airportId): array
    {
        $logFile = AVIATIONWX_APP_LOG_FILE;
        clearstatcache(true, $logFile);
        $before = file_exists($logFile) ? (int) filesize($logFile) : 0;
        $action();
        clearstatcache(true, $logFile);
        $appended = file_exists($logFile)
            ? (string) file_get_contents($logFile, false, null, $before)
            : '';
        $entries = [];
        foreach (preg_split('/\R/', $appended) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded) && ($decoded['context']['airport'] ?? null) === $airportId) {
                $entries[] = $decoded;
            }
        }
        return $entries;
    }

    private function rmrf(string $path): void
    {
        if (!is_dir($path)) {
            if (is_link($path) || file_exists($path)) {
                @unlink($path);
            }
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->rmrf($path . '/' . $entry);
        }
        @rmdir($path);
    }

    /**
     * The metadata log path is {quarantineDir}/{timestamp}_{basename}.log
     * and the timestamp is taken inside quarantineImage(). Planting a
     * directory at every candidate timestamp around now makes the write hit
     * a directory and fail, whichever second the call lands on.
     */
    public function testQuarantineImage_LogWriteFails_StillQuarantinesAndLogsError(): void
    {
        ensureCacheDir(CACHE_WEBCAMS_DIR);
        $source = $this->createSource('rejected.jpg');
        $quarantineDir = getWebcamQuarantineDir($this->airport, 0);

        // A few seconds of slack past now covers a loaded runner stalling
        // before quarantineImage() reads its own time().
        $now = time();
        for ($t = $now - 1; $t <= $now + 8; $t++) {
            @mkdir($quarantineDir . '/' . $t . '_rejected.jpg.log', 0755, true);
        }

        $ok = null;
        $entries = $this->captureLogEntries(
            function () use ($source, &$ok) {
                $ok = quarantineImage($source, $this->airport, 0, 'no_exif', ['staged' => 'unit-test']);
            },
            $this->airport
        );

        $this->assertTrue($ok, 'the image moved out of the serving path, so quarantine succeeds');
        $this->assertFileDoesNotExist($source, 'the source file must leave its original location');

        $moved = glob($quarantineDir . '/*_rejected.jpg') ?: [];
        $this->assertCount(1, $moved, 'the rejected image is preserved in quarantine');
        $movedName = basename($moved[0]);

        $writtenLogs = array_values(array_filter(
            glob($quarantineDir . '/*.log') ?: [],
            'is_file'
        ));
        $this->assertSame([], $writtenLogs, 'no metadata log file was written');

        $this->assertCount(1, $entries, 'exactly one app-log entry for this airport');
        $entry = $entries[0];
        $this->assertSame('error', $entry['level']);
        $this->assertSame('quarantine: metadata log write failed', $entry['message']);
        $this->assertSame($this->airport, $entry['context']['airport'] ?? null);
        $this->assertSame(0, $entry['context']['cam'] ?? null);
        $this->assertSame($movedName, $entry['context']['file'] ?? null);
        $this->assertSame($quarantineDir . '/' . $movedName . '.log', $entry['context']['log_path'] ?? null);
        $this->assertSame('no_exif', $entry['context']['reason'] ?? null);
        $this->assertSame(
            'image quarantined but no metadata record exists',
            $entry['context']['note'] ?? null
        );
    }

    /**
     * json_encode fails on invalid UTF-8, which a filename in $context can
     * carry (basename() of a filesystem path). Same contract as a failed
     * write: quarantine succeeds, but the missing record is loud.
     */
    public function testQuarantineImage_UnencodableContext_StillQuarantinesAndLogsError(): void
    {
        ensureCacheDir(CACHE_WEBCAMS_DIR);
        $source = $this->createSource('unencodable.jpg');
        $quarantineDir = getWebcamQuarantineDir($this->airport, 0);

        $ok = null;
        $entries = $this->captureLogEntries(
            function () use ($source, &$ok) {
                $ok = quarantineImage($source, $this->airport, 0, 'no_exif', [
                    'path' => "\xFF\xFE not valid utf8"
                ]);
            },
            $this->airport
        );

        $this->assertTrue($ok);
        $this->assertFileDoesNotExist($source);

        $moved = glob($quarantineDir . '/*_unencodable.jpg') ?: [];
        $this->assertCount(1, $moved, 'the rejected image is preserved in quarantine');

        $writtenLogs = array_values(array_filter(
            glob($quarantineDir . '/*.log') ?: [],
            'is_file'
        ));
        $this->assertSame([], $writtenLogs, 'nothing was written when encoding failed');

        $this->assertCount(1, $entries);
        $this->assertSame('error', $entries[0]['level']);
        $this->assertSame('quarantine: metadata log write failed', $entries[0]['message']);
    }

    /**
     * The invalid UTF-8 can be in the filename itself, not just $context.
     * The basename then lands in the metadata payload and in the error
     * entry's file/log_path. The sanitizer keeps the entry encodable on
     * its own terms: the logger substitutes invalid bytes as U+FFFD
     * (#552), but the loud error must not depend on that flag.
     */
    public function testQuarantineImage_UnencodableFilename_StillQuarantinesAndLogsError(): void
    {
        ensureCacheDir(CACHE_WEBCAMS_DIR);
        $source = $this->createSource("webcam_\xFF\xFE.jpg");
        $quarantineDir = getWebcamQuarantineDir($this->airport, 0);

        $ok = null;
        $entries = $this->captureLogEntries(
            function () use ($source, &$ok) {
                $ok = quarantineImage($source, $this->airport, 0, 'no_exif', ['staged' => 'unit-test']);
            },
            $this->airport
        );

        $this->assertTrue($ok, 'the image moved out of the serving path, so quarantine succeeds');
        $this->assertFileDoesNotExist($source, 'the source file must leave its original location');

        $moved = glob($quarantineDir . '/*_webcam_*.jpg') ?: [];
        $this->assertCount(1, $moved, 'the rejected image is preserved in quarantine');

        $writtenLogs = array_values(array_filter(
            glob($quarantineDir . '/*.log') ?: [],
            'is_file'
        ));
        $this->assertSame([], $writtenLogs, 'nothing was written when encoding failed');

        // The error entry must survive: it is encodable (sanitized) and
        // carries the encoder diagnostic, not a bare newline.
        $this->assertCount(1, $entries, 'the error entry must not go silent with a dirty filename');
        $this->assertSame('error', $entries[0]['level']);
        $this->assertSame('quarantine: metadata log write failed', $entries[0]['message']);
        $this->assertStringContainsString('Malformed UTF-8', $entries[0]['context']['encode_error'] ?? '',
            'encode failure is named so an operator does not chase disk or permissions');
    }

    /**
     * A dirty $airportId is the one string field the error context did not
     * sanitize. An invalid byte there used to fail aviationwx_log's own
     * json_encode; the logger substitutes invalid bytes as U+FFFD (#552),
     * but the contract here stays local: the error entry always encodes on
     * its own terms. Airport ids come from operator-controlled config, not
     * remote input, but the sanitizer covers the field like the rest.
     */
    public function testQuarantineImage_UnencodableAirport_StillQuarantinesAndLogsError(): void
    {
        ensureCacheDir(CACHE_WEBCAMS_DIR);
        $dirtyAirport = 'qlog_' . uniqid() . "\xFF";
        $source = $this->createSource('rejected.jpg');
        $quarantineDir = getWebcamQuarantineDir($dirtyAirport, 0);

        $ok = null;
        // The logged airport is the sanitized one, so filter on that.
        $entries = $this->captureLogEntries(
            function () use ($source, $dirtyAirport, &$ok) {
                $ok = quarantineImage($source, $dirtyAirport, 0, 'no_exif', ['staged' => 'unit-test']);
            },
            quarantineLogSafeString($dirtyAirport)
        );

        // Remove the airport-level directory, not just the /<cam> leaf. The
        // orphaned parent would carry this test's raw invalid UTF-8 byte, and
        // a directory name the runner cannot lstat fails the post-step file
        // hash and the whole job.
        $this->rmrf(dirname($quarantineDir));

        $this->assertTrue($ok, 'the image moved out of the serving path, so quarantine succeeds');
        $this->assertFileDoesNotExist($source, 'the source file must leave its original location');
        $this->assertCount(1, $entries, 'the error entry survives a dirty airport id');
        $this->assertSame('error', $entries[0]['level']);
        $this->assertSame('quarantine: metadata log write failed', $entries[0]['message']);
    }

    /**
     * The happy path is unchanged: the metadata log lands next to the
     * quarantined image and the info line is logged.
     */
    public function testQuarantineImage_LogWriteSucceeds_WritesMetadataAndInfoEntry(): void
    {
        ensureCacheDir(CACHE_WEBCAMS_DIR);
        $source = $this->createSource('rejected.jpg');
        $quarantineDir = getWebcamQuarantineDir($this->airport, 0);

        $ok = null;
        $entries = $this->captureLogEntries(
            function () use ($source, &$ok) {
                $ok = quarantineImage($source, $this->airport, 0, 'no_exif', ['staged' => 'unit-test']);
            },
            $this->airport
        );

        $this->assertTrue($ok);
        $this->assertFileDoesNotExist($source);

        $writtenLogs = array_values(array_filter(
            glob($quarantineDir . '/*.log') ?: [],
            'is_file'
        ));
        $this->assertCount(1, $writtenLogs, 'exactly one metadata log was written');

        $logData = json_decode((string) file_get_contents($writtenLogs[0]), true);
        $this->assertSame('no_exif', $logData['reason'] ?? null);
        $this->assertSame($this->airport, $logData['airport'] ?? null);
        $this->assertSame($source, $logData['original_file'] ?? null);

        $this->assertCount(1, $entries);
        $this->assertSame('info', $entries[0]['level']);
        $this->assertSame('quarantine: image quarantined', $entries[0]['message']);
        $this->assertSame('no_exif', $entries[0]['context']['reason'] ?? null);
    }
}
