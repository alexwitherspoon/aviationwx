<?php

declare(strict_types=1);

namespace AviationWx\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Deterministic release-notes collector (scripts/collect-release-notes.sh).
 *
 * The collector is the deterministic floor of the release-notes pipeline: it
 * always runs first and must produce shippable markdown, so a release never
 * ships placeholder notes just because a summarizer was unavailable. These
 * tests execute the real script against fixtures and assert the contract the
 * release workflow depends on:
 *
 *   - every input pull-request URL survives into the output exactly once
 *   - "by @author" attribution is stripped
 *   - sections appear in canonical order, and only when they have entries
 *   - empty or malformed input yields empty output, never an error
 *   - lines that reference a pull request but fail to parse are warned on
 *     stderr, so a drifted generate-notes shape is visible instead of silent
 *
 * The script is pure bash on purpose: the release job installs no toolchain,
 * so the collector cannot rely on PHP, composer, or a specific awk variant.
 */
final class ReleaseNotesCollectorTest extends TestCase
{
    private const SCRIPT = '/scripts/collect-release-notes.sh';
    private const FIXTURE_DIR = '/tests/Fixtures/release-notes/';

    /** Canonical section order, fixed by .github/release-notes-guidelines.md. */
    private const SECTIONS = [
        'Breaking Changes',
        'Security',
        'Added',
        'Fixed',
        'Changed',
        'Internal',
    ];

    public function testEveryFixture_ExitsZeroWithoutStderr(): void
    {
        foreach ($this->fixtureList() as $fixture) {
            $result = $this->runCollector($fixture);
            $this->assertSame(
                0,
                $result['rc'],
                "{$fixture}: collector must exit 0 (stderr: {$result['stderr']})"
            );
            $this->assertSame(
                '',
                trim($result['stderr']),
                "{$fixture}: collector must stay silent on stderr for valid input"
            );
        }
    }

    public function testQuietWeek_ProducesEmptyOutput(): void
    {
        $result = $this->runCollector('quiet-week.md');
        $this->assertSame(0, $result['rc']);
        $this->assertSame(
            '',
            $result['stdout'],
            'A quiet week must yield zero bytes so the workflow falls through to the template'
        );
    }

    public function testMalformed_ProducesEmptyOutput(): void
    {
        $result = $this->runCollector('malformed.md');
        $this->assertSame(0, $result['rc']);
        $this->assertSame('', $result['stdout'], 'Unparseable input must yield zero bytes, not junk');
    }

    public function testFullHistory_PreservesEveryPullRequest(): void
    {
        $root = dirname(__DIR__, 2);
        $input = (string) file_get_contents($root . self::FIXTURE_DIR . 'full-history.md');
        $output = $this->runCollector('full-history.md')['stdout'];

        $inputUrls = $this->uniquePullUrls($input);
        $outputUrls = $this->uniquePullUrls($output);

        // The collector regroups entries into sections, so compare the URL sets
        // rather than document order. Same set, nothing dropped, nothing added.
        sort($inputUrls);
        sort($outputUrls);
        $this->assertSame(
            $inputUrls,
            $outputUrls,
            'Every input pull-request URL must survive into the output'
        );
        $this->assertCount(
            count($inputUrls),
            $this->bullets($output),
            'One bullet per unique pull request; nothing dropped, nothing invented'
        );
        $this->assertNotContains(
            'Breaking Changes',
            $this->sectionOrder($output),
            'Real history has no breaking changes, so the section must not appear'
        );
    }

    public function testClassification_RoutesTitlesToExpectedSections(): void
    {
        $output = $this->runCollector('classification.md')['stdout'];

        $this->assertSame(
            self::SECTIONS,
            $this->sectionOrder($output),
            'All six sections present, in canonical order'
        );

        $this->assertCount(4, $this->bulletsInSection($output, 'Breaking Changes'));
        $breaking = implode("\n", $this->bulletsInSection($output, 'Breaking Changes'));
        $this->assertStringContainsString('feat!: drop legacy v1 endpoint', $breaking);
        $this->assertStringContainsString('fix(webcam)!: change thumbnail URL shape', $breaking);
        $this->assertStringContainsString('BREAKING CHANGE: rename config key network_ports', $breaking);
        $this->assertStringContainsString('Introduce a breaking change in the deploy hook', $breaking);

        $this->assertCount(5, $this->bulletsInSection($output, 'Security'));
        $security = implode("\n", $this->bulletsInSection($output, 'Security'));
        $this->assertStringContainsString('security: patch CVE-2026-109618', $security);
        $this->assertStringContainsString('sec(auth): fix session fixation', $security);
        $this->assertStringContainsString('Fix XSS in station name rendering', $security);
        $this->assertStringContainsString('Sanitize SQL injection vector', $security);
        $this->assertStringContainsString('request smuggling', $security);

        $this->assertCount(4, $this->bulletsInSection($output, 'Added'));

        $this->assertCount(4, $this->bulletsInSection($output, 'Fixed'));

        $this->assertCount(5, $this->bulletsInSection($output, 'Changed'));
        $changed = implode("\n", $this->bulletsInSection($output, 'Changed'));
        $this->assertStringContainsString('refactor: simplify cache layer', $changed);
        $this->assertStringContainsString('perf: reduce METAR cache miss latency', $changed);
        $this->assertStringContainsString('Remove deprecated legacy bridge flags', $changed);

        $this->assertCount(5, $this->bulletsInSection($output, 'Internal'));
        $internal = implode("\n", $this->bulletsInSection($output, 'Internal'));
        $this->assertStringContainsString('docs: update README installation steps', $internal);
        $this->assertStringContainsString('Document sensor maintenance schedule', $internal);
    }

    public function testDedupe_CollapsesDuplicatePullRequestUrls(): void
    {
        $output = $this->runCollector('dedupe.md')['stdout'];

        // Five input lines, three unique pull requests.
        $this->assertCount(3, $this->bullets($output));
        $this->assertSame(3, count($this->uniquePullUrls($output)));

        // First occurrence wins; later duplicates are dropped.
        $this->assertStringContainsString('feat: first feature', $output);
        $this->assertStringNotContainsString('feat: second feature', $output);
        $this->assertStringContainsString('fix: correct METAR parser', $output);
        $this->assertStringNotContainsString('docs: restate the parser fix', $output);

        foreach ([801, 802, 803] as $num) {
            $this->assertSame(
                1,
                preg_match_all('#/pull/' . $num . '\)#', $output),
                "PR {$num} must appear exactly once"
            );
        }
    }

    public function testQuoting_EscapesMarkdownMetacharactersInTitles(): void
    {
        $output = $this->runCollector('quoting.md')['stdout'];

        $this->assertCount(8, $this->bullets($output));

        // Markdown metacharacters in a PR title must render as literal text,
        // not markup: a raw [ can forge a link and a raw < can open an HTML
        // tag. The collector escapes backslash first, then [ ] < >, so the
        // escapes themselves are never re-escaped. Quotes, apostrophes,
        // backticks, parens, colons, percent, and ampersand are not GFM
        // metacharacters in this position and pass through untouched.
        $this->assertStringContainsString('feat: handle "quoted" title', $output);
        $this->assertStringContainsString("fix: it's an apostrophe", $output);
        $this->assertStringContainsString('fix: backslash \\\\ and back tick `', $output);
        $this->assertStringContainsString('feat: bracket \\[and\\] paren (and)', $output);
        $this->assertStringContainsString('fix: mention of by @someone in the title', $output);
        $this->assertStringContainsString('docs: colon: in the title', $output);
        $this->assertStringContainsString('fix: percent 100% and ampersand &', $output);
        $this->assertStringContainsString('fix: sanitize \\<user\\> input in station notes', $output);
    }

    public function testClassifierGuards_NegatedBreakingAndDependencyInjectionRouteCorrectly(): void
    {
        $output = $this->runCollector('classifier-guards.md')['stdout'];

        // Negated forms describe a change that is NOT breaking. The real
        // "feat!:" marker still lands in Breaking Changes, but "non-breaking"
        // and "no breaking" must not be dragged in by the phrase match.
        $breaking = implode("\n", $this->bulletsInSection($output, 'Breaking Changes'));
        $this->assertStringContainsString('feat!: drop the legacy v1 config block', $breaking);
        $this->assertStringNotContainsString('non-breaking tweak', $breaking);
        $this->assertStringNotContainsString('no breaking change', $breaking);

        // Dependency injection is everyday engineering, not a security fix.
        // Only known injection vectors (sql, command, shell, ldap, xxe) count.
        $security = implode("\n", $this->bulletsInSection($output, 'Security'));
        $this->assertStringContainsString('Sanitize SQL injection vector', $security);
        $this->assertStringContainsString('Block command injection', $security);
        $this->assertStringContainsString('LDAP injection guard', $security);
        $this->assertStringNotContainsString('dependency injection', $security);

        // The negated titles route to their conventional type bucket, and the
        // unmatched "Wire ..." title falls through to Changed.
        $this->assertStringContainsString(
            'feat: non-breaking tweak to the parser',
            implode("\n", $this->bulletsInSection($output, 'Added'))
        );
        $this->assertStringContainsString(
            'fix: no breaking change to the METAR path',
            implode("\n", $this->bulletsInSection($output, 'Fixed'))
        );
        $this->assertStringContainsString(
            'fix: dependency injection cleanup in the bridge',
            implode("\n", $this->bulletsInSection($output, 'Fixed'))
        );
        $this->assertStringContainsString(
            'Wire dependency injection through the cache layer',
            implode("\n", $this->bulletsInSection($output, 'Changed'))
        );

        // Every input URL survives.
        $this->assertCount(8, $this->uniquePullUrls($output));
    }

    public function testAttributionBotAuthorsAndEmptyTitle_AreNeverDropped(): void
    {
        $output = $this->runCollector('attribution.md')['stdout'];

        // Bot authors carry the "[bot]" suffix GitHub renders into attribution
        // (@dependabot[bot]), and a merged PR can have an empty title. Both are
        // real lines; neither may be dropped.
        $this->assertStringContainsString(
            'chore: bump the actions group with 2 updates ([#901]',
            $output
        );
        $this->assertStringContainsString(
            'https://github.com/alexwitherspoon/aviationwx/pull/902',
            $output,
            'The empty-title line must keep its pull-request link'
        );
        $this->assertStringContainsString(
            'fix: keep the normal line intact ([#903]',
            $output
        );
        $this->assertCount(3, $this->bullets($output));
    }

    public function testWidenedForms_ClassifyBreakingWithoutFalsePositives(): void
    {
        $output = $this->runCollector('widened-forms.md')['stdout'];

        // Digits, hyphens, and underscores in the type token (feat2!:) and a
        // scope after a space (feat (api)!:) are real breaking titles. The
        // near-miss controls must not be pulled into Breaking Changes.
        $this->assertCount(
            2,
            $this->bulletsInSection($output, 'Breaking Changes')
        );
        $breaking = implode("\n", $this->bulletsInSection($output, 'Breaking Changes'));
        $this->assertStringContainsString('feat2!: drop the legacy v1 config block', $breaking);
        $this->assertStringContainsString('feat (api)!: reshape the station response payload', $breaking);

        // Every input URL survives, including the near-miss controls.
        $this->assertCount(5, $this->uniquePullUrls($output));
    }

    public function testDriftedLineShape_WarnsOnStderr(): void
    {
        // This fixture intentionally emits stderr, so it stays out of
        // fixtureList(): the silence test covers valid input only.
        $result = $this->runCollector('drift.md');

        $this->assertSame(0, $result['rc']);
        $this->assertStringContainsString(
            'https://github.com/alexwitherspoon/aviationwx/pull/960',
            $result['stdout'],
            'The one line that parses must still ship'
        );
        $this->assertStringContainsString('did not parse', $result['stderr']);
        $this->assertStringContainsString('2 of 3', $result['stderr']);
    }

    public function testAttribution_IsStrippedFromEveryFixture(): void
    {
        foreach ($this->fixtureList() as $fixture) {
            $output = $this->runCollector($fixture)['stdout'];
            $this->assertSame(
                0,
                preg_match('/ by @[\w.-]+ in https:\/\//', $output),
                "{$fixture}: the \"by @author in <url>\" connector must be stripped"
            );
            $this->assertSame(
                0,
                preg_match('/^\* /m', $output),
                "{$fixture}: raw generate-notes bullets must be rewritten to '- '"
            );
        }
    }

    public function testSectionOrder_IsAlwaysCanonicalSubsequence(): void
    {
        foreach ($this->fixtureList() as $fixture) {
            $order = $this->sectionOrder($this->runCollector($fixture)['stdout']);
            $this->assertCanonicalOrder($order, $fixture);
        }
    }

    /**
     * Run the collector with a fixture on stdin.
     *
     * @return array{stdout: string, stderr: string, rc: int}
     */
    private function runCollector(string $fixture): array
    {
        $root = dirname(__DIR__, 2);
        $script = $root . self::SCRIPT;
        $fixturePath = $root . self::FIXTURE_DIR . $fixture;
        $this->assertFileExists($script, 'Collector script must exist');
        $this->assertFileExists($fixturePath, "Fixture missing: {$fixture}");

        $stderrPath = tempnam(sys_get_temp_dir(), 'rn-collector-');
        $this->assertIsString($stderrPath);

        $command = escapeshellarg('bash') . ' ' . escapeshellarg($script)
            . ' < ' . escapeshellarg($fixturePath)
            . ' 2> ' . escapeshellarg($stderrPath);

        $out = [];
        $rc = 0;
        exec($command, $out, $rc);

        $stderr = is_file($stderrPath) ? (string) file_get_contents($stderrPath) : '';
        if (is_file($stderrPath)) {
            @unlink($stderrPath);
        }

        return [
            'stdout' => implode("\n", $out),
            'stderr' => $stderr,
            'rc' => $rc,
        ];
    }

    /**
     * @return string[]
     */
    private function fixtureList(): array
    {
        return [
            'full-history.md',
            'quiet-week.md',
            'classification.md',
            'dedupe.md',
            'quoting.md',
            'classifier-guards.md',
            'malformed.md',
            'attribution.md',
            'widened-forms.md',
        ];
    }

    /**
     * Ordered list of "## Heading" section names in collector output.
     *
     * @return string[]
     */
    private function sectionOrder(string $output): array
    {
        preg_match_all('/^## (.+)$/m', $output, $matches);

        return $matches[1];
    }

    /**
     * Unique pull-request URLs in document order, normalized for comparison.
     *
     * @return string[]
     */
    private function uniquePullUrls(string $text): array
    {
        preg_match_all('#https://github\.com/[^\s)]+/pull/\d+#', $text, $matches);

        $seen = [];
        foreach ($matches[0] as $url) {
            $seen[$url] = true;
        }

        return array_keys($seen);
    }

    /**
     * Bullet lines ("- ...") in collector output.
     *
     * @return string[]
     */
    private function bullets(string $output): array
    {
        $lines = explode("\n", $output);

        return array_values(array_filter(
            $lines,
            static fn (string $line): bool => str_starts_with($line, '- ')
        ));
    }

    /**
     * Bullet lines under a specific section heading.
     *
     * @return string[]
     */
    private function bulletsInSection(string $output, string $section): array
    {
        $lines = explode("\n", $output);
        $bullets = [];
        $current = null;
        foreach ($lines as $line) {
            if (preg_match('/^## (.+)$/', $line, $m) === 1) {
                $current = $m[1];
                continue;
            }
            if ($current === $section && str_starts_with($line, '- ')) {
                $bullets[] = $line;
            }
        }

        return $bullets;
    }

    /**
     * @param string[] $order
     */
    private function assertCanonicalOrder(array $order, string $fixture): void
    {
        $canon = self::SECTIONS;
        $cursor = 0;
        foreach ($order as $section) {
            $found = false;
            while ($cursor < count($canon)) {
                if ($canon[$cursor] === $section) {
                    $cursor++;
                    $found = true;
                    break;
                }
                $cursor++;
            }
            $this->assertTrue(
                $found,
                "{$fixture}: section '{$section}' appears out of canonical order"
            );
        }
    }
}