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
 *      the proven reference. The loop is pinned whole, not just the flag:
 *      #502 was a loop that ran but removed nothing, so the wiring matters as
 *      much as the flag. The default guard keeps the loop from trying to
 *      remove the fallback builder, rather than relying on buildx to refuse
 *      the removal. It runs only when the first Buildx attempt failed, and
 *      that gate is pinned on the step itself: the retry step carries the
 *      identical if:, so a bare string match would prove nothing.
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
     * The cleanup must list builders with a valid flag, read each name into
     * the loop variable, and leave the default builder alone. `docker buildx
     * ls -q` was the #502 no-op: invalid flag, error swallowed by
     * 2>/dev/null, empty loop. The -q shape must never come back. The loop is
     * pinned whole, not just the flag: a loop that lists names but removes
     * nothing (a renamed read variable, an echo where the rm belongs) is the
     * same silent no-op wearing a valid flag, so the wiring is part of the
     * contract. The step is gated on the first attempt's failure, pinned on
     * this step's block: the retry step carries the identical if:, so a bare
     * string match would not prove this step has one.
     */
    public function testBuildxCleanup_ListsWithFormatAndKeepsDefaultBuilder(): void
    {
        $qa = $this->readRepoFile('.github/workflows/quality-assurance-tests.yml');

        // Analyze code only. Comment lines are stripped so prose about the bug
        // cannot trip the -q ban, and a commented-out loop (which would itself
        // be a regression) cannot satisfy the block pin below.
        $code = preg_replace('/^[ \t]*#.*$/m', '', $qa);
        $this->assertIsString($code);

        $this->assertDoesNotMatchRegularExpression(
            '/buildx ls[ \t]+-q\b/',
            $code,
            'docker buildx ls -q is invalid (#502): the flag errors, '
            . '2>/dev/null swallows it, and the cleanup loop silently does nothing'
        );

        // Pin the loop shape: list with --format, read each name into
        // $builder, rm -f every non-default builder. Redirect noise
        // (2>/dev/null, || true) is tolerated; the wiring is not.
        $this->assertMatchesRegularExpression(
            '/docker buildx ls --format \'\{\{\.Name\}\}\'[^\n]*\|[ \t]*while read -r builder; do\n'
            . '[ \t]+if \[ "\$builder" != "default" \]; then\n'
            . '[ \t]+docker buildx rm -f "\$builder"[^\n]*\n'
            . '[ \t]+fi\n'
            . '[ \t]+done/',
            $code,
            'the cleanup loop must list builders with --format {{.Name}}, read '
            . 'each name into $builder, and rm -f every non-default builder; '
            . '#502 was a loop that removed nothing, so the whole shape is '
            . 'pinned, not just the flag'
        );

        // The cleanup only runs when the first Buildx attempt failed. Pin the
        // gate on this step specifically: the retry step carries the identical
        // if:, so a bare string match would not prove this step has one, and
        // without the gate a builder setup-buildx just created successfully
        // could be removed.
        $cleanupBlock = '/^[ \t]*- name: Clean up failed Buildx builder[ \t]*\n(.*?)(?=^[ \t]*- name:|\z)/ms';
        $count = preg_match_all($cleanupBlock, $qa, $cm);
        $this->assertSame(1, $count, 'the cleanup step must exist exactly once');
        $this->assertMatchesRegularExpression(
            '/^[ \t]+if: steps\.setup-buildx\.outcome == \'failure\'[ \t]*$/m',
            $cm[1][0],
            'the cleanup step must be gated on steps.setup-buildx.outcome == '
            . 'failure; without the gate a builder setup-buildx created '
            . 'successfully could be removed'
        );
    }

    /**
     * The retry step must be fatal. The Verify step's if/else is only correct
     * because a retry failure fails the job before Verify runs. Adding
     * continue-on-error to the retry step would let both attempts fail and
     * still reach Verify, which would print "Buildx ready (retry)" and exit 0.
     * Exactly one retry step is pinned: a second copy could carry
     * continue-on-error and hide the fact that the retry is non-fatal.
     */
    public function testBuildxRetry_IsFatal(): void
    {
        $qa = $this->readRepoFile('.github/workflows/quality-assurance-tests.yml');

        // Capture every retry step's block up to the next step. The comment
        // above Verify mentions continue-on-error in prose; only the YAML key
        // counts, so the check below is anchored on the key, not the word.
        $block = '/^[ \t]*- name: Set up Docker Buildx \(retry\)[ \t]*\n'
            . '(.*?)(?=^[ \t]*- name:|\z)/ms';
        $count = preg_match_all($block, $qa, $m);
        $this->assertSame(
            1,
            $count,
            'the Buildx retry step must exist exactly once; a duplicate could '
            . 'carry continue-on-error and mask a non-fatal retry'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/^[ \t]+continue-on-error[ \t]*:/m',
            $m[1][0],
            'the retry step must not have continue-on-error: Verify relies on a '
            . 'retry failure ending the job, or both failures would still print '
            . '"Buildx ready" and exit 0'
        );
    }
}
