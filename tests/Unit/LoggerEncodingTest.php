<?php
/**
 * Unit tests for aviationwx_log() JSONL encoding (issue #552).
 *
 * When json_encode() returned false for any field, the whole entry was
 * dropped silently: false . "\n" is a bare newline, and nothing recorded
 * that a record was lost. Invalid UTF-8 (a dirty byte in a path, a
 * camera-supplied string) now substitutes as U+FFFD so the entry lands
 * with a visible replacement character. An entry that still cannot
 * encode (NAN/INF floats, cyclic structures) is written as a minimal
 * safe entry naming the encode error, so the drop is recorded instead
 * of vanishing. Either way the bare-newline path stays unreachable.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/logger.php';

final class LoggerEncodingTest extends TestCase
{
    public function testAviationwxLog_InvalidUtf8Message_LandsWithSubstitution(): void
    {
        $appended = $this->captureAppended(function () {
            aviationwx_log('error', "log-enc-utf8-msg camera path /var/tmp/ca\xB1mera/frame.jpg", ['level_note' => 'dirty bytes'], 'app', true);
        });

        self::assertCount(1, $appended['entries'], 'a dirty byte must not eat the entry');
        self::assertSame(0, $appended['blankLines'], 'no bare newline may reach the log');

        $decoded = $appended['entries'][0]['decoded'];
        self::assertStringContainsString("\u{FFFD}", $decoded['message'], 'invalid bytes become U+FFFD, visible not silent');
        self::assertStringContainsString('camera path', $decoded['message'], 'the clean part of the message survives');
        self::assertSame('error', $decoded['level']);
        self::assertArrayNotHasKey('encode_error', $decoded, 'substitution keeps the full entry; this must not fall through to the fallback');
    }

    public function testAviationwxLog_InvalidUtf8Context_LandsWithSubstitution(): void
    {
        $appended = $this->captureAppended(function () {
            aviationwx_log('info', 'log-enc-utf8-ctx clean message', ['file' => "/tmp/x\xFFy.log"], 'app');
        });

        self::assertCount(1, $appended['entries'], 'a dirty context byte must not eat the entry');
        self::assertSame(0, $appended['blankLines'], 'no bare newline may reach the log');

        $decoded = $appended['entries'][0]['decoded'];
        self::assertStringContainsString("\u{FFFD}", $decoded['context']['file']);
        self::assertSame('log-enc-utf8-ctx clean message', $decoded['message']);
        self::assertArrayNotHasKey('encode_error', $decoded, 'substitution keeps the full entry; this must not fall through to the fallback');
    }

    public function testAviationwxLog_UnencodableContext_FallsBackToSafeEntry(): void
    {
        $appended = $this->captureAppended(function () {
            aviationwx_log('warning', 'log-enc-nan-fallback', ['value' => NAN], 'app', true);
        });

        self::assertCount(1, $appended['entries'], 'an unencodable entry must still be recorded');
        self::assertSame(0, $appended['blankLines'], 'no bare newline may reach the log');

        $decoded = $appended['entries'][0]['decoded'];
        self::assertStringContainsString('NaN', $decoded['encode_error'], 'the fallback names why the entry could not encode');
        self::assertSame('log-enc-nan-fallback', $decoded['message'], 'the message survives the fallback');
        self::assertSame('warning', $decoded['level']);
        self::assertArrayNotHasKey('context', $decoded, 'the unencodable context is dropped, and the entry says so');
    }

    public function testAviationwxLog_UnencodableContextAndDirtyMessage_FallsBackWithSubstitution(): void
    {
        // The fallback entry re-encodes through the same substitute flag.
        // If that flag were dropped here, a dirty message would fail the
        // fallback encode and fall through to the hardcoded last resort,
        // losing level, ts, request_id, and encode_error for exactly the
        // entries that need them most.
        $appended = $this->captureAppended(function () {
            aviationwx_log('error', "log-enc-dirty-nan \xB1 tail", ['value' => NAN], 'app', true);
        });

        self::assertCount(1, $appended['entries'], 'the fallback entry must survive a dirty message');
        self::assertSame(0, $appended['blankLines'], 'no bare newline may reach the log');

        $decoded = $appended['entries'][0]['decoded'];
        self::assertStringContainsString('log-enc-dirty-nan', $decoded['message'], 'the message survives the fallback');
        self::assertStringContainsString("\u{FFFD}", $decoded['message'], 'the fallback encode substitutes dirty bytes rather than dropping to the last resort');
        self::assertStringContainsString('NaN', $decoded['encode_error'], 'the fallback names why the entry could not encode');
        self::assertSame('error', $decoded['level'], 'the fallback keeps the level that triggers error counting');
    }

    public function testAviationwxLog_CleanEntry_EncodesUnchanged(): void
    {
        $appended = $this->captureAppended(function () {
            aviationwx_log('info', 'log-enc-clean', ['url' => 'https://aviationwx.org/api?airport=kspb'], 'app');
        });

        self::assertCount(1, $appended['entries']);
        self::assertSame(0, $appended['blankLines']);

        $line = $appended['entries'][0]['raw'];
        $decoded = $appended['entries'][0]['decoded'];
        self::assertSame('log-enc-clean', $decoded['message']);
        self::assertSame('https://aviationwx.org/api?airport=kspb', $decoded['context']['url']);
        self::assertStringContainsString('https://', $line, 'slashes stay unescaped');
        self::assertArrayHasKey('ts', $decoded);
        self::assertArrayHasKey('request_id', $decoded);
        self::assertArrayHasKey('source', $decoded);
    }

    /**
     * The hardcoded last-resort line is unreachable in practice: the
     * fallback encode is a flat string array and cannot fail. If it ever
     * fires anyway, the line must still carry encode_error so the jq
     * selector documented in OPERATIONS.md catches every dropped-entry
     * shape.
     */
    public function testLastResortLineCarriesEncodeError(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/logger.php');
        self::assertStringContainsString(
            "\$jsonLine = '{\"encode_error\":\"encoding failed\"",
            $source,
            'the last-resort line must match the documented encode_error selector'
        );
    }

    /**
     * Run $action and return the app-log lines it appended, split into
     * decoded entries and blank lines. The offset capture plus a unique
     * message marker per test keeps each test's lines to itself, the
     * same discrimination approach as WebcamQuarantineTest.
     *
     * @return array{entries: list<array{raw: string, decoded: array}>, blankLines: int}
     */
    private function captureAppended(callable $action): array
    {
        $logFile = AVIATIONWX_APP_LOG_FILE;
        clearstatcache(true, $logFile);
        $before = file_exists($logFile) ? (int) filesize($logFile) : 0;
        $action();
        clearstatcache(true, $logFile);
        $appended = file_exists($logFile)
            ? (string) file_get_contents($logFile, false, null, $before)
            : '';

        // Every logged entry must land as one newline-terminated line.
        // A missing trailing newline concatenates the next entry onto this
        // one, corrupting both; without this assertion the split below
        // parses a newline-less write identically to a correct one.
        self::assertNotSame('', $appended, 'the logged entry must reach the app log');
        self::assertTrue(str_ends_with($appended, "\n"), 'the write must end with a newline');

        $entries = [];
        $blankLines = 0;
        $lines = preg_split('/\R/', $appended);
        // A well-formed write ends with exactly one newline, which
        // preg_split turns into a trailing empty element. Drop it so it
        // cannot masquerade as a blank line; a bare-newline write still
        // leaves one real blank line behind.
        if ($appended !== '' && str_ends_with($appended, "\n")) {
            array_pop($lines);
        }
        foreach ($lines as $line) {
            if (trim($line) === '') {
                $blankLines++;
                continue;
            }
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $marker = self::messageMarkerOf($line);
            if ($marker !== null && str_contains($decoded['message'] ?? '', $marker)) {
                $entries[] = ['raw' => $line, 'decoded' => $decoded];
            }
        }

        return ['entries' => $entries, 'blankLines' => $blankLines];
    }

    /**
     * Every captureAppended() caller logs a message carrying one of
     * these markers; the marker keeps the entry filter honest without
     * needing context (the fallback entry drops context entirely).
     */
    private static function messageMarkerOf(string $line): ?string
    {
        foreach (['log-enc-utf8-msg', 'log-enc-utf8-ctx', 'log-enc-nan-fallback', 'log-enc-dirty-nan', 'log-enc-clean'] as $marker) {
            if (str_contains($line, $marker)) {
                return $marker;
            }
        }
        return null;
    }
}
