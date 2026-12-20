<?php
/**
 * Contract guards for the buildx resilience steps in the QA workflow
 * (.github/workflows/quality-assurance-tests.yml, #502).
 *
 * The QA build job sets up a docker-container builder, retries once if the
 * first attempt fails, and only then builds the test image. Issue #502 was a
 * silent failure in that cleanup: `docker buildx ls -q` is not a valid flag,
 * the error went to /dev/null, and the loop removed nothing, so a half-created
 * builder survived into the retry. These guards keep that class of silent
 * regression out, and protect the two invariants the fix leans on.
 *
 *   1. The cleanup lists builders with `--format '{{.Name}}'`, not the invalid
 *      `-q`, and it skips the default builder. This mirrors build-image.yml,
 *      the proven reference. Removing the default builder would take away the
 *      fallback the runner relies on, so the guard is not optional.
 *   2. The retry step is fatal: it carries no continue-on-error. The Verify
 *      step collapses its old elif/else to a plain if/else on that fact. If a
 *      retry failure ever stopped being fatal, Verify would report "Buildx
 *      ready (retry)" after both attempts failed and exit 0, which is the same
 *      silent success #502 was about.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class QualityAssuranceWorkflowContractTest extends TestCase
{
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function readRepoFile(string $relative): string
    {
        $path = self::repoRoot() . '/' . $relative;
        $this->assertFileExists($path, "{$relative} must exist");
        $content = file_get_contents($path);
        $this->assertIsString($content);
        return $content;
    }

    /**
     * The cleanup must list builders with a valid flag and leave the default
     * builder alone. `docker buildx ls -q` was the #502 no-op: invalid flag,
     * error swallowed by 2>/dev/null, empty loop. The -q shape must never come
     * back, and the loop must use --format '{{.Name}}' and skip "default".
     */
    public function testBuildxCleanup_ListsWithFormatAndKeepsDefaultBuilder(): void
    {
        $qa = $this->readRepoFile('.github/workflows/quality-assurance-tests.yml');

        $this->assertDoesNotMatchRegularExpression(
            '/buildx ls[ \t]+-q\b/',
            $qa,
            'docker buildx ls -q is invalid (#502): the flag errors, '
            . '2>/dev/null swallows it, and the cleanup loop silently does nothing'
        );

        $this->assertMatchesRegularExpression(
            '/docker buildx ls --format \'\{\{\.Name\}\}\'/',
            $qa,
            'the cleanup must list builders with --format {{.Name}}, one name per '
            . 'line, so the removal loop has names to act on'
        );

        $this->assertMatchesRegularExpression(
            '/if \[ "\$builder" != "default" \]/',
            $qa,
            'the removal loop must skip the default builder; rm -f on it would '
            . 'take away the fallback builder the runner relies on'
        );
    }

    /**
     * The retry step must be fatal. The Verify step's if/else is only correct
     * because a retry failure fails the job before Verify runs. Adding
     * continue-on-error to the retry step would let both attempts fail and
     * still reach Verify, which would print "Buildx ready (retry)" and exit 0.
     */
    public function testBuildxRetry_IsFatal(): void
    {
        $qa = $this->readRepoFile('.github/workflows/quality-assurance-tests.yml');

        // Capture the retry step's block up to the next step. The comment above
        // Verify mentions continue-on-error in prose; only the YAML key counts,
        // so the check below is anchored on the key, not the word.
        $block = '/^[ \t]*- name: Set up Docker Buildx \(retry\)[ \t]*\n'
            . '(.*?)(?=^[ \t]*- name:|\z)/ms';
        $this->assertSame(
            1,
            preg_match($block, $qa, $m),
            'the Buildx retry step (setup-buildx-retry) must exist'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/^[ \t]+continue-on-error[ \t]*:/m',
            $m[1],
            'the retry step must not have continue-on-error: Verify relies on a '
            . 'retry failure ending the job, or both failures would still print '
            . '"Buildx ready" and exit 0'
        );
    }
}
