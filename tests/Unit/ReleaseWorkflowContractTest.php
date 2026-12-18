<?php
/**
 * Contract guards for the weekly CalVer release workflow (.github/workflows/
 * release.yml, #390).
 *
 * The release does not build anything. build-image.yml (#389) already
 * published sha-<full-sha> for every main commit, so this workflow only
 * re-points tags at that image and marks it with a git tag and a GitHub
 * Release. That makes the guards about not moving the wrong tag and not
 * cutting from the wrong commit, because a bad release is what self-hosters
 * actually pull:
 *
 *   1. latest moves here and only here. build-image.yml reserves latest for
 *      releases and must never emit it (guarded there); this workflow is the
 *      one that moves it, alongside the v<date>-<sha> tag. edge and stable
 *      are never touched: edge is the dev tip owned by build-image.yml, and
 *      stable is reserved and not in use.
 *   2. The release cuts from main HEAD resolved through the API, not the
 *      trigger ref, so a manual dispatch from another branch cannot release
 *      unreviewed code. The source image is the sha- identity build-image.yml
 *      published for that exact commit.
 *   3. The sha- image is checked to exist before any tag moves. If the build
 *      failed or has not finished, the release fails loudly instead of
 *      moving latest at some other image.
 *   4. Nothing is rebuilt. The only registry mutation is imagetools create,
 *      which copies the manifest the build already pushed, so the released
 *      image is byte-identical to the QA-tested one.
 *   5. The job holds contents: write and packages: write, the minimum scope
 *      for pushing a git tag, cutting a Release, and re-tagging an image.
 *   6. Every mutating step is idempotent, so a rerun after a partial failure
 *      finishes the release instead of stranding it or fighting the API over
 *      a duplicate. The git tag and Release are created through the API, so
 *      the job needs no checkout.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class ReleaseWorkflowContractTest extends TestCase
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
     * The release must run on a schedule and on demand. A schedule-only
     * workflow cannot be exercised without waiting a week; a dispatch-only
     * workflow rots the moment someone forgets to run it.
     */
    public function testWorkflow_TriggersOnScheduleAndDispatch(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        $this->assertMatchesRegularExpression(
            '/^[ \t]+schedule:[ \t]*$/m',
            $workflow
        );
        $this->assertMatchesRegularExpression(
            "/^[ \t]+-[ \t]+cron: '[^']+'$/m",
            $workflow
        );
        $this->assertMatchesRegularExpression(
            '/^[ \t]+workflow_dispatch: \{\}$/m',
            $workflow
        );
    }

    /**
     * The job pushes a git tag, cuts a Release, and re-tags an image, and it
     * touches nothing else. contents: write covers the git tag and the
     * Release; packages: write covers the re-tag. Any extra scope is attack
     * surface. Comment lines in the block are not keys and do not count.
     */
    public function testWorkflow_PermissionsAreContentsAndPackagesWrite(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        $this->assertMatchesRegularExpression(
            '/^permissions:[ \t]*$/m',
            $workflow
        );
        $this->assertSame(
            1,
            preg_match(
                '/^permissions:[ \t]*\n((?:(?:[ \t]+\S[^\n]*\n|[ \t]*\n])+))/m',
                $workflow,
                $block
            ),
            'permissions block must be present'
        );

        $keys = [];
        foreach (preg_split('/\r?\n/', $block[1]) as $line) {
            if (preg_match('/^[ \t]+([A-Za-z_][A-Za-z_-]*):/', $line, $keyMatch)) {
                $keys[] = $keyMatch[1];
            }
        }
        $this->assertSame(['contents', 'packages'], $keys);
        $this->assertMatchesRegularExpression(
            '/^[ \t]+contents:[ \t]+write\b/m',
            $block[1]
        );
        $this->assertMatchesRegularExpression(
            '/^[ \t]+packages:[ \t]+write\b/m',
            $block[1]
        );
    }

    /**
     * The tag model is the product. latest tracks the newest tagged release
     * and moves here and only here; the v<date>-<sha> tag names this
     * release. edge is the dev tip owned by build-image.yml, and stable is
     * reserved and not in use, so a release that re-pointed either would
     * corrupt a tag another path owns or may come to own. The guards anchor
     * on the -t targets, not the bare tag names, because the header comment
     * names edge and stable while explaining that they are untouched.
     */
    public function testWorkflow_MovesLatestAndCalVerNeverEdgeOrStable(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // latest is re-pointed by this workflow: the retag carries a :latest
        // target on an active line. build-image.yml's contract test asserts it
        // never does. The line-start anchor rejects a commented-out target,
        // which would move nothing while a bare substring check still passed.
        $this->assertMatchesRegularExpression(
            '/^[ \t]+-t[^\n]*:latest\b/m',
            $workflow,
            'the release workflow must move the latest tag'
        );

        // The v<date>-<sha> tag is emitted alongside latest, on an active line.
        $this->assertMatchesRegularExpression(
            '/^[ \t]+-t[^\n]*steps\.plan\.outputs\.tag/m',
            $workflow,
            'the release workflow must emit its CalVer image tag'
        );

        // edge and stable are never re-pointed here. Anchored on -t so the
        // header comment ("edge and stable are untouched") does not count.
        $this->assertDoesNotMatchRegularExpression(
            '/-t[^\n]*:edge\b/',
            $workflow,
            'the release workflow must never move edge; build-image.yml owns it'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/-t[^\n]*:stable\b/',
            $workflow,
            'the release workflow must never move stable; stable is reserved'
        );
    }

    /**
     * The release must cut from main HEAD, resolved through the API, not the
     * trigger ref. A scheduled run lands on the default branch anyway, but a
     * manual dispatch runs on whatever branch triggered it, and releasing
     * that branch's HEAD would ship unreviewed code. The source image is the
     * sha- identity build-image.yml published for the resolved commit, never
     * GITHUB_SHA or github.sha, which a dispatch would set to the branch tip.
     */
    public function testWorkflow_CutsFromMainHeadResolvedViaTheApi(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // main HEAD comes from the API, not the event context.
        $this->assertMatchesRegularExpression(
            '/gh api[^\n]*git\/ref\/heads\/main/',
            $workflow,
            'the release must resolve main HEAD through the API'
        );

        // The source image is pinned to the resolved sha output.
        $this->assertMatchesRegularExpression(
            '/sha-\$\{\{ steps\.plan\.outputs\.sha \}\}/',
            $workflow,
            'the re-tag source must be the sha- image of the resolved commit'
        );

        // Not the branch tip: a dispatch from another branch must not leak in.
        $this->assertDoesNotMatchRegularExpression(
            '/sha-\$\{GITHUB_SHA\}/',
            $workflow,
            'the source must not be GITHUB_SHA, which a dispatch sets to the branch tip'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/sha-\$\{\{ github\.sha \}\}/',
            $workflow,
            'the source must not be github.sha, which a dispatch sets to the branch tip'
        );
    }

    /**
     * The release re-points tags at an image build-image.yml already pushed.
     * If that image is missing the build failed or has not finished, and
     * moving latest at that point would strand self-hosters on a tag whose
     * image does not exist. The guard inspects the sha- image first and
     * fails the job loudly.
     */
    public function testWorkflow_FailsLoudlyIfTheBuiltImageIsMissing(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // The guard inspects the sha- source image, the exact thing the
        // release copies. Pin both ends: the source is defined as the sha- of
        // the resolved commit, and the inspect targets that source. Pointing
        // the check at :latest, or at any tag that is not the sha- image,
        // would pass even when the image being released is missing.
        $this->assertMatchesRegularExpression(
            '/source_image="\$\{REGISTRY\}\/\$\{IMAGE_NAME\}:sha-\$\{\{ steps\.plan\.outputs\.sha \}\}"/',
            $workflow,
            'the existence guard source must be the sha- image of the resolved commit'
        );
        $this->assertMatchesRegularExpression(
            '/until docker buildx imagetools inspect "\$source_image"/',
            $workflow,
            'the existence guard must inspect the sha- source it defined'
        );

        // A transient GHCR blip must not lose the week, so the check retries.
        // But the retry is bounded: a genuinely missing image has to fail the
        // release, not loop forever. Pin an attempt bound and a wait between
        // tries.
        $this->assertMatchesRegularExpression(
            '/\[ "\$attempt" -ge \d+ \]/',
            $workflow,
            'the existence-guard retry must be bounded by an attempt count'
        );
        $this->assertMatchesRegularExpression(
            '/sleep \d+/',
            $workflow,
            'the existence-guard retry must wait between attempts'
        );

        // Giving up still fails loudly: an ::error:: and exit 1.
        $this->assertMatchesRegularExpression(
            '/echo "::error::could not verify[^\n]*\n[ \t]+exit 1/',
            $workflow,
            'a missing sha- image must fail the release loudly after retries'
        );

        // The verify step runs before the re-tag step. Verifying after the
        // copy would move latest at an image whose existence was never
        // confirmed, which is the exact failure this guard exists to prevent.
        $verifyAt = strpos($workflow, 'name: Verify the sha- image exists');
        $retagAt = strpos($workflow, 'name: Re-tag the image');
        $this->assertNotFalse($verifyAt, 'the verify step must exist');
        $this->assertNotFalse($retagAt, 'the re-tag step must exist');
        $this->assertLessThan(
            $retagAt,
            $verifyAt,
            'the existence guard must run before the re-tag step'
        );
    }

    /**
     * The release re-tags, it does not rebuild. imagetools create copies the
     * manifest list the build already pushed, so the released image is
     * byte-identical to the one QA tested. A build step here would produce a
     * different image than the sha- tag the git tag points at, and would
     * couple the release to a second, untested build path.
     */
    public function testWorkflow_ReTagsWithoutRebuilding(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // The only registry mutation is imagetools create, on an active line.
        // A commented-out create would orphan the -t targets and move nothing
        // while a bare substring check still passed on the comment.
        $this->assertMatchesRegularExpression(
            '/^[ \t]+docker buildx imagetools create/m',
            $workflow,
            'the release must re-tag via imagetools create on an active line'
        );

        // No build action, and no docker build command. The build-push
        // action is the rebuild mechanism; "docker build" followed by
        // whitespace is the CLI form. Neither matches "docker buildx",
        // which is the retag tooling this workflow does use.
        $this->assertDoesNotMatchRegularExpression(
            '/docker\/build-push-action/',
            $workflow,
            'the release must not build a new image'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/docker build[ \t]/',
            $workflow,
            'the release must not run docker build'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/buildx build\b/',
            $workflow,
            'the release must not run buildx build'
        );
    }

    /**
     * The release tag is CalVer: v<YYYY.MM.DD>-<short sha>. The date comes
     * from UTC so the tag does not drift across midnight, and the short form
     * is 7 characters, the collision risk at weekly cadence is negligible
     * while keeping the tag readable. The image tag and the git tag share
     * this one value, so they can never disagree about which commit the
     * release marks.
     */
    public function testWorkflow_TagsWithShortShaCalVer(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // UTC date, zero-padded, for the CalVer prefix.
        $this->assertMatchesRegularExpression(
            '/date -u \+%Y\\.%m\\.%d/',
            $workflow,
            'the CalVer tag must use a UTC date'
        );

        // The short sha is the first 7 characters of the resolved commit.
        $this->assertMatchesRegularExpression(
            "/cut -c1-7/",
            $workflow,
            'the release tag must use a 7-character short sha'
        );

        // The tag joins the CalVer date and the short sha under a v prefix.
        $this->assertMatchesRegularExpression(
            '/tag="v\$\{calver\}-\$\{short\}"/',
            $workflow,
            'the release tag must be v<date>-<short sha>'
        );
    }

    /**
     * A release is cut in three mutations: re-tag the image, push the git
     * tag, create the GitHub Release. If one fails after an earlier one
     * succeeded, a plain rerun must finish the release, not duplicate what
     * already landed or strand the rest. The git tag and the Release are
     * each checked for existence before creation, and both are created
     * through the API, so the job needs no checkout and a rerun is clean.
     */
    public function testWorkflow_IsIdempotentAndNeedsNoCheckout(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // The git tag is skipped when the ref already exists. The existence
        // probe must be the if condition itself, not a standalone probe the
        // creation runs past: a collapsed guard (probe || true, then if
        // false) always tries to create and fights the API over a duplicate.
        // Pin the "if <probe>; then" shape.
        $this->assertMatchesRegularExpression(
            '/if gh api "repos\/\$\{GITHUB_REPOSITORY\}\/git\/ref\/tags\/\$\{tag\}"[^\n]*; then/',
            $workflow,
            'the git tag step must guard creation with the ref-exists probe'
        );

        // The Release is skipped when it already exists, guarded the same way.
        $this->assertMatchesRegularExpression(
            '/if gh api "repos\/\$\{GITHUB_REPOSITORY\}\/releases\/tags\/\$\{tag\}"[^\n]*; then/',
            $workflow,
            'the Release step must guard creation with the release-exists probe'
        );

        // The Release is created through the releases API. gh release create
        // shells out to git while resolving the tag, and a job with no
        // checkout cannot satisfy it. Pin the API field so a revert to the
        // CLI fails here instead of on a runner.
        $this->assertMatchesRegularExpression(
            '/tag_name="\$\{tag\}"/',
            $workflow,
            'the Release must be created through the releases API, not gh release create'
        );

        // The notes body carries the image and commit markers into the
        // Release. A create that drops the field still succeeds, with empty
        // notes, so it gets its own pin.
        $this->assertMatchesRegularExpression(
            '/body="\$\{notes\}"/',
            $workflow,
            'the Release must carry its notes body through the API'
        );

        // The git tag is annotated, created through the API as a tag object
        // (type=commit) plus a ref. No local git, no checkout.
        $this->assertMatchesRegularExpression(
            '/-f type=commit/',
            $workflow,
            'the git tag must be an annotated tag object'
        );
        $this->assertMatchesRegularExpression(
            '/gh api[^\n]*git\/tags/',
            $workflow,
            'the git tag object must be created through the API'
        );
        $this->assertMatchesRegularExpression(
            '/gh api[^\n]*git\/refs/',
            $workflow,
            'the git ref must be created through the API'
        );

        // No checkout: the job works entirely against API refs.
        $this->assertDoesNotMatchRegularExpression(
            '/actions\/checkout/',
            $workflow,
            'the release job must not need a checkout'
        );
    }

    /**
     * Two overlapping release runs would race on the same tag and Release.
     * Runs serialize, and a run is never cancelled mid-flight: a half-cut
     * release is worse than a queued one.
     */
    public function testWorkflow_SerializesRuns(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        $this->assertMatchesRegularExpression(
            '/^concurrency:[ \t]*$/m',
            $workflow
        );
        $this->assertMatchesRegularExpression(
            '/^[ \t]+cancel-in-progress: false$/m',
            $workflow
        );
    }

    /**
     * Every run block opens with set -euo pipefail. A release step that
     * forgets it can half-succeed: a failing command mid-block would not stop
     * the script, and the job would end green with a partial release. The
     * guard is per block, not per file, so one stray block cannot ride on the
     * pipefail the rest of the file happens to set.
     */
    public function testEveryRunBlockOpensWithPipefail(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');
        $lines = preg_split('/\r?\n/', $workflow);
        $this->assertIsArray($lines);

        $blocks = 0;
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (!preg_match('/^([ \t]*)run: [|>]/', $lines[$i], $m)) {
                continue;
            }
            $blocks++;
            $runIndent = strlen($m[1]);

            // The first non-blank line of the block must be the guard. Blank
            // lines inside the block are skipped; the first line dedented out
            // of the block ends it.
            $firstCode = null;
            for ($j = $i + 1; $j < $count; $j++) {
                $line = $lines[$j];
                if (trim($line) === '') {
                    continue;
                }
                $indent = strlen($line) - strlen(ltrim($line, " \t"));
                if ($indent <= $runIndent) {
                    break;
                }
                $firstCode = trim($line);
                break;
            }

            $this->assertSame(
                'set -euo pipefail',
                $firstCode,
                'run block at line ' . ($i + 1) . ' must open with set -euo pipefail'
            );
        }

        $this->assertGreaterThan(
            0,
            $blocks,
            'the workflow must have at least one run block to guard'
        );
    }

    /**
     * The release re-tags the image build-image.yml published. If release.yml's
     * REGISTRY or IMAGE_NAME drifts from build-image.yml's, it re-points tags
     * at a different package than the one the build pushed: the release would
     * move latest at an image that was never built. Both workflows derive the
     * image the same way, from the registry constant and github.repository, so
     * the two can never drift apart.
     */
    public function testWorkflow_TargetsThePublishedImage(): void
    {
        $release = $this->readRepoFile('.github/workflows/release.yml');
        $build = $this->readRepoFile('.github/workflows/build-image.yml');

        foreach ([$release, $build] as $workflow) {
            $this->assertMatchesRegularExpression(
                '/^[ \t]+REGISTRY: ghcr\.io$/m',
                $workflow
            );
            $this->assertMatchesRegularExpression(
                '/^[ \t]+IMAGE_NAME: \$\{\{ github\.repository \}\}$/m',
                $workflow
            );
        }
    }
}