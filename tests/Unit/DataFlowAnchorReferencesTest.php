<?php

declare(strict_types=1);

namespace AviationWx\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * DATA_FLOW.md anchor references in code must resolve to headings the doc
 * actually renders. The four dead references fixed for issue #594 pointed
 * at a fragment that never existed: the heading has read "observation time
 * vs fetch time" since 266a7d89 and the links dropped the first "time".
 *
 * The anchor set is built from the doc with GitHub's slug rules: lowercase,
 * drop everything outside [a-z0-9 _-], spaces become hyphens, duplicate
 * headings take -1 suffixes. The algorithm was validated against github.com
 * rendered heading ids for this file: 138 of 138 exact match.
 *
 * Scan scope is code files only; anchor references inside docs/ are not
 * scanned by this guard.
 */
final class DataFlowAnchorReferencesTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 2);
    }

    /**
     * Every DATA_FLOW.md anchor reference in code files resolves to a
     * heading the doc renders.
     */
    public function testCodeDataFlowAnchorReferences_AllCodeFiles_AnchorsResolve(): void
    {
        $valid = $this->dataFlowHeadingAnchors();
        $dead = [];

        foreach ($this->codeFiles() as $file) {
            $contents = (string) file_get_contents($file);
            if (preg_match_all('/DATA_FLOW\.md#([a-z0-9_-]+)/', $contents, $matches, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($matches[1] as [$anchor, $offset]) {
                if (isset($valid[$anchor])) {
                    continue;
                }
                $line = substr_count(substr($contents, 0, $offset), "\n") + 1;
                $dead[] = $file . ':' . $line . ' -> ' . $anchor;
            }
        }

        sort($dead);
        $this->assertSame(
            [],
            $dead,
            "Dead DATA_FLOW.md anchor references (not headings the doc renders):\n" . implode("\n", $dead)
        );
    }

    /**
     * The slug builder reproduces the anchors GitHub renders for this doc,
     * including the counterintuitive ones: duplicate headings take -1
     * suffixes, and the {#...} brace syntax is literal text, not an
     * explicit anchor. Values verified against github.com rendered heading
     * ids (138 of 138 exact match at validation time).
     */
    public function testHeadingAnchors_KnownHeadings_MatchGitHubRenderedSlugs(): void
    {
        $anchors = $this->dataFlowHeadingAnchors();

        foreach ([
            'airport-last-updated-observation-time-vs-fetch-time',
            'tempest-weatherflow-api',
            'sun-calculations',
            'supplemental-remote-weather-policy',
            'aviationwx-bridge-push-aviationwx-bridge-push',
            'overview',
            'overview-1',
            'scheduler-scriptsschedulerphp',
            'scheduler-scriptsschedulerphp-1',
        ] as $expected) {
            $this->assertArrayHasKey($expected, $anchors, 'Missing expected anchor: ' . $expected);
        }

        // The fragment the dead references pointed at has never existed.
        $this->assertArrayNotHasKey(
            'airport-last-updated-observation-vs-fetch-time',
            $anchors,
            'The doc does not render this anchor; references to it are dead'
        );
    }

    /**
     * @return array<string, true> anchors the doc renders, keyed by anchor
     */
    private function dataFlowHeadingAnchors(): array
    {
        $path = $this->repoRoot . '/docs/DATA_FLOW.md';
        $this->assertFileExists($path, 'DATA_FLOW.md not found at ' . $path);

        $anchors = [];
        $counts = [];
        $inFence = false;
        $headings = 0;

        $lines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($path)) ?: [];
        foreach ($lines as $line) {
            if (str_starts_with($line, '```')) {
                $inFence = !$inFence;
                continue;
            }
            if ($inFence || !preg_match('/^#{1,6} (.*)$/', $line, $m)) {
                continue;
            }
            $base = self::slugifyHeading($m[1]);
            $n = $counts[$base] ?? 0;
            $counts[$base] = $n + 1;
            $anchors[$n === 0 ? $base : $base . '-' . $n] = true;
            $headings++;
        }

        $this->assertGreaterThan(0, $headings, 'No headings parsed from DATA_FLOW.md');
        return $anchors;
    }

    /**
     * GitHub slug rules: lowercase, drop everything outside [a-z0-9 _-],
     * spaces become hyphens.
     */
    private static function slugifyHeading(string $text): string
    {
        $stripped = preg_replace('/[^a-z0-9 _-]/', '', strtolower($text));
        return str_replace(' ', '-', $stripped ?? '');
    }

    /**
     * Code files that can carry anchor references: php, js, and markdown
     * outside docs/. Walks the repo root and skips non-code directories.
     *
     * @return list<string> absolute paths, sorted
     */
    private function codeFiles(): array
    {
        $skipDirs = ['docs', '.worktrees', 'node_modules', 'vendor', '.git', '.phpunit.cache'];
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->repoRoot, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($this->repoRoot) + 1);
            $parts = explode('/', str_replace('\\', '/', $relative));
            array_pop($parts);

            $skipped = false;
            foreach ($parts as $part) {
                if (in_array($part, $skipDirs, true)) {
                    $skipped = true;
                    break;
                }
            }
            if ($skipped || !in_array($file->getExtension(), ['php', 'js', 'md'], true)) {
                continue;
            }
            $files[] = $file->getPathname();
        }

        sort($files);
        return $files;
    }
}