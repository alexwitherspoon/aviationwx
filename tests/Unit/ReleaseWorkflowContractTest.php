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
 *   5. The job holds actions: read, contents: write, and packages: write,
 *      the minimum scope for reading the workflow runs the CI gate
 *      evaluates, pushing a git tag, cutting a Release, and re-tagging an
 *      image.
 *   6. Every mutating step is idempotent, so a rerun after a partial failure
 *      finishes the release instead of stranding it or fighting the API over
 *      a duplicate. The git tag and Release are created through the API, not
 *      local git, so they never depend on the working tree. The one checkout
 *      reads the notes collector and guidelines at the resolved release sha
 *      and commits nothing.
 *   7. The notes pipeline is deterministic first. A cleanup pass always
 *      produces shippable notes, and an optional LLM pass polishes them. Any
 *      LLM failure ships the deterministic output, so a release never dies
 *      over notes.
 *   8. The release cuts only from a commit whose push-to-main CI is green.
 *      The gate step lists the workflow runs for the resolved sha and fails
 *      unless test.yml, quality-assurance-tests.yml, and codeql.yml each
 *      have their newest run concluded success. quality-assurance-tests is
 *      the evidence floor: it runs on every push with no path filters, so a
 *      sha with no QA run has no evidence and fails, while test.yml's
 *      absence is legitimate for a markdown-only push. Any open run is not
 *      ready and fails the release; nothing waits. Operational workflows
 *      attach runs to commits too, and the gate selects by workflow path,
 *      so none of them can block. build-image.yml is proven by the artifact
 *      check, not run metadata.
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
     * The job pushes a git tag, cuts a Release, re-tags an image, and reads
     * the workflow runs the CI gate evaluates, and it touches nothing else.
     * contents: write covers the git tag and the Release; packages: write
     * covers the re-tag; actions: read covers listing runs. Any extra scope
     * is attack surface. Comment lines in the block are not keys and do not
     * count.
     */
    public function testWorkflow_PermissionsAreTheMinimumSetForReleaseAndGate(): void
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
        $this->assertSame(['actions', 'contents', 'packages'], $keys);
        $this->assertMatchesRegularExpression(
            '/^[ \t]+actions:[ \t]+read\b/m',
            $block[1]
        );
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
     * The release cuts only from a commit whose push-to-main CI is green.
     * The gate lists the workflow runs for the resolved sha and fails the
     * release unless test.yml, quality-assurance-tests.yml, and codeql.yml
     * each concluded success on their newest run. Operational workflows
     * (prunes, link checks, dependabot) attach runs to commits too; the
     * gate selects by workflow path, so none of them can block. Not-ready
     * fails like red: a queued or in-progress run blocks, and nothing
     * waits, because a release needs green CI, not CI that might turn
     * green. A blocked week self-heals on the next schedule, or a manual
     * dispatch cuts once CI is green; both go through this gate.
     */
    public function testWorkflow_GatesOnPushMainCiBeforeAnyTagMoves(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // The gate reads the runs for the resolved main sha, never
        // GITHUB_SHA or github.sha, which a dispatch from another branch
        // would set to that branch's tip.
        $this->assertMatchesRegularExpression(
            '/gh api[^\n]*actions\/runs\?head_sha=\$\{\{ steps\.plan\.outputs\.sha \}\}/',
            $workflow,
            'the gate must list workflow runs for the resolved main sha'
        );

        // The required set is named by workflow path. The same selection
        // excludes the operational workflows: only these three paths can
        // block a release.
        foreach ([
            '.github/workflows/test.yml',
            '.github/workflows/quality-assurance-tests.yml',
            '.github/workflows/codeql.yml',
        ] as $required) {
            $this->assertStringContainsString(
                '"' . $required . '"',
                $workflow,
                "the gate must require {$required}"
            );
        }

        // Not-ready fails the release: an open run blocks before any
        // conclusion is read.
        $this->assertMatchesRegularExpression(
            '/select\(\.status != "completed"\)/',
            $workflow,
            'the gate must treat a queued or in-progress run as not ready'
        );

        // QA is the evidence floor: it runs on every push with no path
        // filters, so a sha with no QA run has no evidence and fails,
        // including the case where CI never registered. test.yml skips
        // markdown-only pushes, so its absence must not fail the gate.
        $this->assertMatchesRegularExpression(
            '/\(\$qa \| length\) == 0 then/',
            $workflow,
            'the gate must fail when quality-assurance-tests.yml has no run'
        );
        $this->assertMatchesRegularExpression(
            '/\(\$test \| length\) > 0 and/',
            $workflow,
            'a missing test.yml run (a markdown-only push) must not fail the gate'
        );

        // Newest run wins among completed ones: a green rerun heals a red
        // attempt instead of blocking the sha forever.
        $this->assertMatchesRegularExpression(
            '/run_attempt/',
            $workflow,
            'the gate must order runs by attempt so a rerun heals a red attempt'
        );

        // A blocked release fails loudly: ::error:: and exit 1.
        $this->assertMatchesRegularExpression(
            '/::error::release gate/',
            $workflow,
            'the gate must annotate its failure as ::error::'
        );
        $this->assertMatchesRegularExpression(
            '/exit 1/',
            $workflow,
            'the gate must exit nonzero when the CI is not green'
        );

        // Step order: the gate runs after the sha is resolved and before
        // the image check, so a red commit fails before any retry waits on
        // GHCR.
        $planAt = strpos($workflow, 'name: Resolve main and compute the release tag');
        $gateAt = strpos($workflow, 'name: Gate on push-to-main CI');
        $verifyAt = strpos($workflow, 'name: Verify the sha- image exists');
        $this->assertNotFalse($planAt, 'the plan step must exist');
        $this->assertNotFalse($gateAt, 'the gate step must exist');
        $this->assertNotFalse($verifyAt, 'the verify step must exist');
        $this->assertLessThan($gateAt, $planAt, 'the gate must run after the sha is resolved');
        $this->assertLessThan($verifyAt, $gateAt, 'the gate must run before the image check');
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
     * through the API rather than local git, so a rerun is clean.
     *
     * The job does check out the release commit, read-only, to read the
     * notes collector and guidelines. The checkout must pin to the resolved
     * release sha, never github.sha or GITHUB_SHA, so the notes always
     * describe the commit being released and a dispatch from another branch
     * cannot read that branch's tree.
     */
    public function testWorkflow_IsIdempotentAndChecksOutTheReleaseCommit(): void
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
        // (type=commit) plus a ref. No local git for the tag itself.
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

        // The one checkout reads the notes inputs from disk. It must be the
        // sha-pinned actions/checkout at the resolved release sha, so the
        // notes always describe the commit being released.
        $this->assertMatchesRegularExpression(
            '/uses: actions\/checkout@/',
            $workflow,
            'the release job checks out the tree to read its notes inputs'
        );
        $this->assertMatchesRegularExpression(
            '/^[ \t]+ref: \$\{\{ steps\.plan\.outputs\.sha \}\}$/m',
            $workflow,
            'the checkout must pin to the resolved release sha'
        );

        // The checkout ref is never the branch tip. github.sha and GITHUB_SHA
        // are the triggering commit, which a manual dispatch sets to the
        // branch head rather than main; reading notes from there could
        // describe unreviewed code.
        $this->assertDoesNotMatchRegularExpression(
            '/ref: \$\{\{ github\.sha \}\}/',
            $workflow,
            'the checkout must not read the branch tip'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/ref: \$\{GITHUB_SHA\}/',
            $workflow,
            'the checkout must not read the branch tip'
        );

        // The checkout runs before the Release step, which reads the collector
        // and guidelines from the working tree. Checking out after the Release
        // would ship notes gathered from an empty tree.
        $checkoutAt = strpos($workflow, 'name: Check out the release commit');
        $releaseAt = strpos($workflow, 'name: Create the GitHub Release');
        $this->assertNotFalse($checkoutAt, 'the checkout step must exist');
        $this->assertNotFalse($releaseAt, 'the Release step must exist');
        $this->assertLessThan(
            $releaseAt,
            $checkoutAt,
            'the checkout must run before the Release step reads its notes inputs'
        );
    }

    /**
     * The notes pipeline is deterministic first, and an optional LLM pass
     * polishes it. The contract that keeps a release alive over notes:
     *
     *   1. A deterministic cleanup pass always runs and always produces
     *      shippable notes. The LLM is optional and only polishes.
     *   2. The LLM pass runs only when the API key is present (it rides in
     *      env, not a step if, because the secrets context is unavailable
     *      there) and the deterministic pass has content.
     *   3. Every LLM failure path ships the deterministic output: a missing
     *      key, an empty response, a non-completed status, empty text, or an
     *      integrity violation. The release never dies over notes.
     *   4. The Image and Commit footer is appended deterministically after
     *      the LLM pass, never through it, so the model cannot drop or alter
     *      it.
     *
     * Vendor parameters (the auto-router plugin id, the cost tier) are
     * deliberately not pinned here: they are OpenRouter internals that drift,
     * and the fail-open wrapper covers the drift. The repo-side guards below
     * are what keep the release safe.
     */
    public function testWorkflow_NotesPipelineIsDeterministicFirstAndFailOpen(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // The OpenRouter key rides in the Release step's env, gated so the LLM
        // pass runs only when the key exists. The secrets context is not
        // available in a step if, so the gate is a shell test on the env var.
        $this->assertMatchesRegularExpression(
            '/^[ \t]+OPENROUTER_API_KEY: \$\{\{ secrets\.OPENROUTER_API_KEY \}\}$/m',
            $workflow,
            'the OpenRouter key must be carried into the Release step env'
        );
        $this->assertMatchesRegularExpression(
            '/if \[ -n "\$\{OPENROUTER_API_KEY:-\}" \]; then/',
            $workflow,
            'the LLM pass must be gated on the key being present'
        );

        // The deterministic pass is the floor. When cleanup yields nothing (a
        // quiet week, a fresh repo, a collector that ran but found no
        // entries), the template is the notes. This is a content gate, not an
        // exit-code gate: a quiet week returns a 200 with only a Full
        // Changelog line, and cleanup legitimately empties that.
        $this->assertMatchesRegularExpression(
            '/if \[ -z "\$collected" \]; then/',
            $workflow,
            'an empty deterministic pass must fall back to the template floor'
        );
        $this->assertMatchesRegularExpression(
            '/Weekly CalVer release cut from main\./',
            $workflow,
            'the template floor must be a shippable notes body'
        );

        // The LLM pass runs only when the deterministic pass has content, and
        // it starts from that output, so an LLM that does nothing still ships
        // pass 1.
        $this->assertMatchesRegularExpression(
            '/polished="\$collected"/',
            $workflow,
            'the LLM pass must start from the deterministic output'
        );

        // The footer is appended after the LLM pass, built from the polished
        // output, so the model cannot drop or alter the Image and Commit
        // markers. It is deterministic printf, never model output.
        $this->assertMatchesRegularExpression(
            '/printf[^\n]*"\$polished"/',
            $workflow,
            'the Image and Commit footer must be appended from the polished output'
        );

        // The OpenRouter call is fail-open. A network blip, an API error, or a
        // non-200 must not kill the release: the response capture is wrapped
        // so a failure ships pass 1, and pipefail is never relaxed around it.
        // The request body rides in a file, never in argv: jq --arg and
        // curl -d pass the payload through execve, and a long changelog can
        // exceed the argument size limit and kill the step instead of
        // shipping pass 1. jq --rawfile reads the prompt into the request and
        // curl -d @file sends it; a failed setup skips the LLM pass through
        // the llm_request_ok gate.
        $this->assertMatchesRegularExpression(
            '/curl -fsS[\s\S]*?-d @\"\$request_file\" 2>\/dev\/null \|\| true\)/',
            $workflow,
            'the OpenRouter call must be wrapped so a failure ships pass 1'
        );
        $this->assertMatchesRegularExpression(
            '/--rawfile input \"\$prompt_file\"/',
            $workflow,
            'the prompt must be read into the request body with jq --rawfile'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/--arg input\b/',
            $workflow,
            'the prompt must never ride in a jq argv variable'
        );
        $this->assertMatchesRegularExpression(
            '/if \[ "\$llm_request_ok" -eq 1 \]; then/',
            $workflow,
            'a failed request setup must skip the LLM pass, not run it half-built'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/set \+e\b|set \+o pipefail/',
            $workflow,
            'the workflow must never relax errexit or pipefail'
        );

        // The LLM output is adopted only when the call completed and has text,
        // and only after the integrity check. A non-completed status, empty
        // text, or a violated integrity check ships pass 1.
        $this->assertMatchesRegularExpression(
            '/if \[ "\$llm_status" = "completed" \] && \[ -n "\$llm_text" \]; then/',
            $workflow,
            'the LLM output must be adopted only when completed and non-empty'
        );
        $this->assertMatchesRegularExpression(
            '/if \[ "\$integrity_ok" -eq 1 \]; then/',
            $workflow,
            'the LLM output must be adopted only when the integrity check passes'
        );

        // The link-set comparison cannot see a URL that renders differently
        // or raw HTML that swallows content, so shape guards sit inside the
        // integrity block and fail closed: a URL running straight into a
        // quote or angle bracket (GFM accepts both inside a bare link
        // destination), a raw HTML opener including an unclosed comment, and
        // an unclosed code fence. Each must exist; the battery below proves
        // each is load-bearing.
        $this->assertMatchesRegularExpression(
            '/grep -qE \'https\?:\/\/\[\^\[:space:\]"<>\)\]\+\["<>\]/',
            $workflow,
            'the quote/angle-terminated URL shape guard must exist'
        );
        $this->assertMatchesRegularExpression(
            '/grep -qE \'<\[A-Za-z\/!\?\]\'/',
            $workflow,
            'the raw HTML opener shape guard must exist'
        );
        $this->assertMatchesRegularExpression(
            '/\[ \$\(\( \$\{fence_count:-0\} % 2 \)\) -ne 0 \]/',
            $workflow,
            'the unclosed code fence guard must exist'
        );

        // The previous release tag resolves from the full, paginated release
        // list, filtered with local jq on the merged document. gh's own --jq
        // would filter each page separately, missing a stable release hidden
        // behind a page of drafts or prereleases, so the listing must be
        // paginated and the filter local.
        $this->assertMatchesRegularExpression(
            '/gh api --paginate "repos\/\$\{GITHUB_REPOSITORY\}\/releases/',
            $workflow,
            'the release listing must be paginated so previous_tag sees past the first page'
        );
        // jq must emit a raw string: without -r a tag arrives quoted and an
        // empty result becomes a literal "" that slips past the non-empty check.
        $this->assertMatchesRegularExpression(
            '/jq \\-r \'\\[\\.\\[\\]/',
            $workflow,
            'previous_tag must be extracted with jq -r so the tag is not quoted'
        );
    }

    /**
     * A guard is load-bearing only if breaking it is detectable. This battery
     * breaks each notes-pipeline guard in the workflow text, in memory, and
     * asserts the contract regex that guards it reacts: a positive pin stops
     * matching, a negative guard starts matching. A mutation that silently
     * no-ops (the target string is missing, or the replacement equals it)
     * fails the battery instead of passing vacuously.
     */
    public function testWorkflow_NotesPipelineGuardsAreLoadBearing(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        // Each case: the mutation target and its replacement, the contract
        // regex involved, and whether that regex must match the real workflow
        // (before) and the mutated workflow (after). For a positive pin the
        // mutation makes it stop matching; for a negative guard the mutation
        // makes the forbidden pattern appear.
        $cases = [
            [
                'label' => 'checkout must not read the branch tip',
                'target' => 'ref: ${{ steps.plan.outputs.sha }}',
                'replacement' => 'ref: ${{ github.sha }}',
                'regex' => '/ref: \$\{\{ github\.sha \}\}/',
                'mustMatchBefore' => false,
                'mustMatchAfter' => true,
            ],
            [
                'label' => 'LLM pass must be gated on the key',
                'target' => 'if [ -n "${OPENROUTER_API_KEY:-}" ]; then',
                'replacement' => 'if [ -n "always" ]; then',
                'regex' => '/if \[ -n "\$\{OPENROUTER_API_KEY:-\}" \]; then/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'empty deterministic pass must fall back to the template',
                'target' => 'if [ -z "$collected" ]; then',
                'replacement' => 'if [ -z "never" ]; then',
                'regex' => '/if \[ -z "\$collected" \]; then/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'footer must be built from the polished output',
                'target' => '"$polished" "$REGISTRY"',
                'replacement' => '"$llm_text" "$REGISTRY"',
                'regex' => '/printf[^\n]*"\$polished"/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'the OpenRouter call must be wrapped fail-open',
                'target' => '-d @"$request_file" 2>/dev/null || true',
                'replacement' => '-d @"$request_file" 2>/dev/null',
                'regex' => '/curl -fsS[\s\S]*?-d @\"\$request_file\" 2>\/dev\/null \|\| true\)/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'LLM output must be adopted only when completed and non-empty',
                'target' => 'if [ "$llm_status" = "completed" ] && [ -n "$llm_text" ]; then',
                'replacement' => 'if [ "$llm_status" = "completed" ]; then',
                'regex' => '/if \[ "\$llm_status" = "completed" \] && \[ -n "\$llm_text" \]; then/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'LLM output must be adopted only when integrity passes',
                'target' => 'if [ "$integrity_ok" -eq 1 ]; then',
                'replacement' => 'if [ "$integrity_ok" -eq 0 ]; then',
                'regex' => '/if \[ "\$integrity_ok" -eq 1 \]; then/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'the quote/angle-terminated URL guard must exist',
                'target' => 'grep -qE \'https?://[^[:space:]"<>)]+["<>]\' <<<"$llm_text"',
                'replacement' => 'grep -qE \'https?://impossible\' <<<"$llm_text"',
                'regex' => '/grep -qE \'https\?:\/\/\[\^\[:space:\]"<>\)\]\+\["<>\]/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'the raw HTML opener guard must exist',
                'target' => 'grep -qE \'<[A-Za-z/!?]\' <<<"$llm_text"',
                'replacement' => 'grep -qE \'<impossible\' <<<"$llm_text"',
                'regex' => '/grep -qE \'<\[A-Za-z\/!\?\]\'/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'the unclosed code fence guard must exist',
                'target' => '[ $(( ${fence_count:-0} % 2 )) -ne 0 ]',
                'replacement' => '[ 0 -eq 0 ]',
                'regex' => '/\[ \$\(\( \$\{fence_count:-0\} % 2 \)\) -ne 0 \]/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
            [
                'label' => 'the prompt must stay out of jq argv',
                'target' => '--rawfile input "$prompt_file"',
                'replacement' => '--arg input "$prompt"',
                'regex' => '/--arg input\b/',
                'mustMatchBefore' => false,
                'mustMatchAfter' => true,
            ],
            [
                'label' => 'the release listing must be paginated',
                'target' => 'gh api --paginate "repos/${GITHUB_REPOSITORY}/releases?per_page=100"',
                'replacement' => 'gh api "repos/${GITHUB_REPOSITORY}/releases?per_page=100"',
                'regex' => '/gh api --paginate "repos\/\$\{GITHUB_REPOSITORY\}\/releases/',
                'mustMatchBefore' => true,
                'mustMatchAfter' => false,
            ],
        ];

        foreach ($cases as $case) {
            $this->assertStringContainsString(
                $case['target'],
                $workflow,
                $case['label'] . ': mutation target must exist in the workflow'
            );
            $mutated = str_replace($case['target'], $case['replacement'], $workflow);
            $this->assertNotSame(
                $workflow,
                $mutated,
                $case['label'] . ': mutation must change the workflow'
            );

            if ($case['mustMatchBefore']) {
                $this->assertMatchesRegularExpression(
                    $case['regex'],
                    $workflow,
                    $case['label'] . ': guard must match the real workflow'
                );
            } else {
                $this->assertDoesNotMatchRegularExpression(
                    $case['regex'],
                    $workflow,
                    $case['label'] . ': guard must not match the real workflow'
                );
            }

            if ($case['mustMatchAfter']) {
                $this->assertMatchesRegularExpression(
                    $case['regex'],
                    $mutated,
                    $case['label'] . ': the contract must catch this mutation'
                );
            } else {
                $this->assertDoesNotMatchRegularExpression(
                    $case['regex'],
                    $mutated,
                    $case['label'] . ': the contract must catch this mutation'
                );
            }
        }
    }

    /**
     * The battery above pins the guards as text and proves the pins react to
     * mutations. What a self-hoster actually sees is the verdict. A URL
     * running straight into a quote can render a different destination than
     * the extractor sees, and an unclosed HTML opener swallows the footer.
     * This test pulls the workflow's own patterns out of the workflow text,
     * wraps them in a bash mirror of the integrity decision, and runs real
     * shapes through it: a quoted URL ships pass 1, clean output is adopted,
     * a dropped link ships pass 1, and an unclosed <? opener ships pass 1.
     */
    public function testWorkflow_IntegrityDecisionFailsClosedOnBadShapes(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');
        $driver = $this->writeIntegrityDecisionDriver($workflow);

        try {
            $collected = implode("\n", [
                '## Fixed',
                '',
                '- Reject malformed METAR remarks instead of crashing the parser '
                . '([#701](https://github.com/aviationwx/aviationwx/pull/701))',
            ]);

            // A URL running straight into a quote. GFM can render a
            // destination with the quote in it, so the link sets match
            // while the rendered output does not. Fail closed.
            $quoted = implode("\n", [
                '## Fixed',
                '',
                '- Reject malformed METAR remarks instead of crashing the parser '
                . '([#701](https://github.com/aviationwx/aviationwx/pull/701"suffix))',
            ]);

            // The control: same link set, no odd shape, adopted.
            $clean = $collected;

            // A dropped link fails the set comparison.
            $dropped = implode("\n", [
                '## Fixed',
                '',
                '- Reject malformed METAR remarks instead of crashing the parser',
            ]);

            // An unclosed <? opener swallows the footer at render time.
            $pi = $collected . "\n" . '  <?example';

            $this->assertSame('FALLBACK', $this->runIntegrityDecision($driver, $quoted, $collected));
            $this->assertSame('ADOPT', $this->runIntegrityDecision($driver, $clean, $collected));
            $this->assertSame('FALLBACK', $this->runIntegrityDecision($driver, $dropped, $collected));
            $this->assertSame('FALLBACK', $this->runIntegrityDecision($driver, $pi, $collected));
        } finally {
            @unlink($driver);
        }
    }

    /**
     * Pull the link-extraction and shape-guard patterns out of the workflow
     * text and wrap them in a bash mirror of the integrity decision. The
     * driver is rebuilt from the workflow on every run, so editing a
     * pattern in the workflow changes what this test exercises. The
     * decision shape itself (set comparison, three guards, adoption
     * branch) is pinned by the contract assertions elsewhere in this file.
     */
    private function writeIntegrityDecisionDriver(string $workflow): string
    {
        $link = [];
        preg_match_all("/grep -oE '([^']+)'/", $workflow, $link);
        $this->assertNotEmpty($link[1] ?? [], 'the link-extraction pattern must exist in the workflow');

        $guards = [];
        preg_match_all("/grep -qE '([^']+)'/", $workflow, $guards);
        $quoteGuard = null;
        $htmlGuard = null;
        foreach ($guards[1] ?? [] as $guard) {
            if (str_contains($guard, '["<>]')) {
                $quoteGuard = $guard;
            }
            if (str_contains($guard, '<[A-Za-z')) {
                $htmlGuard = $guard;
            }
        }
        $this->assertNotNull($quoteGuard, 'the quote-suffix guard pattern must exist in the workflow');
        $this->assertNotNull($htmlGuard, 'the HTML-opener guard pattern must exist in the workflow');

        $fenceMatches = preg_match("/grep -cE '([^']+)'/", $workflow, $fence);
        $this->assertSame(1, $fenceMatches, 'the fence-count pattern must exist exactly once in the workflow');

        foreach ([$link[1][0], (string) $quoteGuard, (string) $htmlGuard, $fence[1]] as $pattern) {
            $this->assertStringNotContainsString(
                "'",
                $pattern,
                'guard patterns cannot contain a single quote, the driver quotes them'
            );
        }

        $driver = <<<'BASH'
#!/usr/bin/env bash
# Mirror of the release workflow's notes-integrity decision. The patterns
# are pulled from the workflow text at test time. Never run in production.
set -u
llm_text="$(cat "$1")"
collected="$(cat "$2")"
integrity_ok=1
pass1_links="$({ grep -oE '__LINK__' <<<"$collected" || true; } | sort -u)"
llm_links="$({ grep -oE '__LINK__' <<<"$llm_text" || true; } | sort -u)"
if [ "$pass1_links" != "$llm_links" ]; then
  integrity_ok=0
fi
fence_count="$(grep -cE '__FENCE__' <<<"$llm_text" || true)"
if grep -qE '__QUOTE__' <<<"$llm_text" \
  || grep -qE '__HTML__' <<<"$llm_text" \
  || [ $(( ${fence_count:-0} % 2 )) -ne 0 ]; then
  integrity_ok=0
fi
if [ "$integrity_ok" -eq 1 ]; then
  echo ADOPT
else
  echo FALLBACK
fi

BASH;
        $driver = str_replace(
            ['__LINK__', '__QUOTE__', '__HTML__', '__FENCE__'],
            [$link[1][0], (string) $quoteGuard, (string) $htmlGuard, $fence[1]],
            $driver
        );

        $path = tempnam(sys_get_temp_dir(), 'rn-integrity-driver-');
        $this->assertIsString($path);
        $written = file_put_contents($path, $driver);
        $this->assertNotFalse($written, 'the driver script must be writable');

        return $path;
    }

    /**
     * Run the driver once with a sample pair and return its verdict.
     * Mirrors the collector tests: temp files, real exec, real cleanup.
     */
    private function runIntegrityDecision(string $driver, string $llmText, string $collected): string
    {
        $llmPath = tempnam(sys_get_temp_dir(), 'rn-llm-text-');
        $collectedPath = tempnam(sys_get_temp_dir(), 'rn-collected-');
        $this->assertIsString($llmPath);
        $this->assertIsString($collectedPath);
        $this->assertNotFalse(file_put_contents($llmPath, $llmText));
        $this->assertNotFalse(file_put_contents($collectedPath, $collected));

        $command = 'bash ' . escapeshellarg($driver)
            . ' ' . escapeshellarg($llmPath)
            . ' ' . escapeshellarg($collectedPath);
        $out = [];
        $rc = 0;
        exec($command, $out, $rc);

        @unlink($llmPath);
        @unlink($collectedPath);

        $this->assertSame(0, $rc, 'the integrity driver must exit 0, output: ' . implode("\n", $out));
        $this->assertCount(1, $out, 'the integrity driver must print exactly one verdict line');

        return trim($out[0]);
    }

    /**
     * The previous_tag lookup has two failure shapes a text pin cannot see:
     * a tag that comes back quoted, and an empty list that comes back as a
     * literal "" slipping past the non-empty check. This test runs the
     * workflow's own jq filter, pulled from the workflow text, against a
     * stable release hiding behind drafts and prereleases, and against an
     * empty list. The first must come back raw and unquoted, the second
     * must come back truly empty so the workflow routes the week to the
     * template floor.
     */
    public function testWorkflow_PreviousTagFilterReturnsRawTagAndEmptyString(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/release.yml');

        $filters = [];
        preg_match_all("/jq -r '([^']+)'/", $workflow, $filters);
        $filter = null;
        foreach ($filters[1] ?? [] as $candidate) {
            if (str_contains($candidate, 'tag_name')) {
                $filter = $candidate;
            }
        }
        $this->assertNotNull($filter, 'the previous_tag jq filter must exist in the workflow');
        $this->assertStringNotContainsString(
            "'",
            $filter,
            'the filter cannot contain a single quote, the test shell-quotes it'
        );

        // A stable release behind a draft and a prerelease. The filter must
        // skip both and emit the tag raw, unquoted.
        $releases = json_encode([
            ['tag_name' => 'v2026.12.18-6078599', 'draft' => false, 'prerelease' => false, 'created_at' => '2026-12-18T20:30:00Z'],
            ['tag_name' => 'v2026.12.17-deadbee', 'draft' => true, 'prerelease' => false, 'created_at' => '2026-12-17T20:30:00Z'],
            ['tag_name' => 'v2026.12.16-abc1234', 'draft' => false, 'prerelease' => true, 'created_at' => '2026-12-16T20:30:00Z'],
            ['tag_name' => 'v2026.12.11-1111111', 'draft' => false, 'prerelease' => false, 'created_at' => '2026-12-11T20:30:00Z'],
        ]);
        $this->assertIsString($releases);

        $this->assertSame(
            'v2026.12.18-6078599',
            $this->runPreviousTagFilter($filter, $releases)
        );

        // No stable release at all: a truly empty string, so the workflow's
        // non-empty check routes the week to the template floor.
        $this->assertSame('', $this->runPreviousTagFilter($filter, '[]'));
    }

    /**
     * Run the workflow's own jq filter against one releases document and
     * return its stdout. Mirrors the collector tests: temp file, real exec,
     * real cleanup.
     */
    private function runPreviousTagFilter(string $filter, string $releases): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rn-releases-');
        $this->assertIsString($path);
        $this->assertNotFalse(file_put_contents($path, $releases));

        $command = 'jq -r ' . escapeshellarg($filter) . ' < ' . escapeshellarg($path);
        $out = [];
        $rc = 0;
        exec($command, $out, $rc);

        @unlink($path);

        $this->assertSame(0, $rc, 'the previous_tag filter must exit 0, output: ' . implode("\n", $out));

        return trim(implode("\n", $out));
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