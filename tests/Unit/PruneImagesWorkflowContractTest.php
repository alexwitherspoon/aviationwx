<?php
/**
 * Contract guards for the GHCR image prune workflow (.github/workflows/
 * prune-images.yml). The publish workflow (build-image.yml, #389) adds one
 * version per build and GHCR never garbage-collects them, so pruning is the
 * only thing that keeps the package bounded.
 *
 * These guards protect the deletion rule, because a pruning bug deletes
 * images self-hosters pull by tag:
 *
 *   1. Deletion is whitelist-shaped: only versions whose every tag is a
 *      full sha- tag are candidates. edge, latest, v* releases, unknown
 *      tag shapes, and untagged versions are never deleted. Untagged is
 *      deliberate: provenance attestations publish as untagged children of
 *      the tagged image index, and deleting a child breaks pulls for the
 *      tag that still references it (the multi-platform version of this
 *      trap is actions/delete-package-versions#162).
 *   2. The job only ever holds packages: write. Nothing else in the repo
 *      or the registry is in scope.
 *   3. Every failure path is loud: set -euo pipefail, a failed DELETE
 *      aborts the job, and a partial prune never shows a green check.
 *   4. Runs serialize against each other, so two overlapping runs cannot
 *      race on the same version list.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class PruneImagesWorkflowContractTest extends TestCase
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
     * The prune must run on a schedule and on demand. A schedule-only
     * workflow cannot be exercised against a live package without waiting
     * a week; a dispatch-only workflow rots the moment someone forgets to
     * run it.
     */
    public function testWorkflow_TriggersOnScheduleAndDispatch(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/prune-images.yml');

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
     * The job lists and deletes package versions and touches nothing
     * else. Any extra scope is attack surface: a workflow that can also
     * write contents or open pull requests is a worse place for a bug to
     * land.
     */
    public function testWorkflow_PermissionsArePackagesWriteOnly(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/prune-images.yml');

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
        $this->assertSame(['packages'], $keys);
        $this->assertMatchesRegularExpression(
            '/^[ \t]+packages:[ \t]+write\b/m',
            $block[1]
        );
    }

    /**
     * The runner does not export GITHUB_TOKEN into the step environment,
     * and gh refuses to run in a workflow without GH_TOKEN or
     * GITHUB_TOKEN. This workflow shipped without the wiring, and its
     * first two scheduled runs (12-21 and 12-28) died with gh's "set the
     * GH_TOKEN environment variable" error before listing a single
     * version. The wiring is explicit, the shape the sibling workflows
     * (prune-merged-branches, release) have always used.
     *
     * The scope side needs nothing extra: the repo is automatically
     * admin over the packages its own workflows publish (build-image.yml
     * pushes this one), and the job's packages: write is the scope that
     * lets the token exercise that admin over the REST API.
     */
    public function testWorkflow_ExplicitlyWiresTheGhToken(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/prune-images.yml');

        // The gh call is the workflow's only API surface.
        $this->assertMatchesRegularExpression('/gh api --paginate/', $workflow);

        // Anchor on the env-line shape, not a bare token mention: the
        // workflow's old comment named GITHUB_TOKEN while the step wired
        // nothing, and a substring check would have passed on the comment.
        $this->assertMatchesRegularExpression(
            '/^[ \t]+GH_TOKEN:[ \t]+\$\{\{ secrets\.GITHUB_TOKEN \}\}[ \t]*$/m',
            $workflow
        );
    }

    /**
     * A prune bug must not end in a green check. The script runs under
     * set -euo pipefail, walks the whole version list with --paginate
     * (the API caps each page), reads tags from metadata.container.tags
     * (.name is the manifest digest, not a tag), and deletes with
     * -X DELETE, which exits non-zero on any failure.
     */
    public function testWorkflow_FailsLoudlyOverTheWholeList(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/prune-images.yml');

        $this->assertMatchesRegularExpression('/set -euo pipefail/', $workflow);
        // Anchor on the call, not the bare flag: the header comment also
        // names --paginate, so a substring check would pass on a listing
        // that silently dropped the flag and reads only the first page.
        $this->assertMatchesRegularExpression('/gh api --paginate/', $workflow);
        $this->assertMatchesRegularExpression(
            '/metadata\.container\.tags/',
            $workflow
        );
        $this->assertMatchesRegularExpression('/ -X DELETE /', $workflow);
    }

    /**
     * The deletion whitelist: a version is only a candidate when every one
     * of its tags matches the full sha tag shape the publish workflow
     * emits. The strict shape is the guard, not an optimization: anything
     * the workflow does not recognize (a release tag, a tag from a future
     * workflow, an uppercase variant) falls out of the candidate set and
     * stays protected.
     *
     * Untagged versions need the explicit empty-tags branch: with no tags
     * the per-tag loop never runs, and without the branch they would
     * become candidates. See the docblock for why untagged is protected.
     *
     * The loop itself is pinned shape, not just the strict regex: a
     * first-tag-only check passes a bare regex assertion but deletes a
     * version tagged both sha-<x> and a protected tag. The dedupe map is
     * pinned too: a version pushed between --paginate fetches can appear
     * on two pages, and classifying it twice either double-DELETEs (the
     * second call 404s under set -e) or eats a retention slot.
     */
    public function testWorkflow_PrunesOnlyStrictShaTags(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/prune-images.yml');

        // The publish workflow tags builds sha-<full sha>; the whitelist
        // must match that exact shape.
        $this->assertMatchesRegularExpression(
            '/sha-\[0-9a-f\]\{40\}/',
            $workflow
        );

        // Untagged versions are protected, not candidates.
        $this->assertMatchesRegularExpression(
            '/\[ -z "\$tags" \]; then\n[ \t]+candidate=0/',
            $workflow
        );

        // Every tag is checked, not just the first: the loop splits the
        // tag list, iterates it, and bails on the first tag that is not a
        // full sha- tag.
        $this->assertMatchesRegularExpression(
            '/IFS=\x27,\x27 read -ra version_tags <<< "\$tags"\n'
            . '[ \t]+for tag in "\$\{version_tags\[@\]\}"; do\n'
            . '[ \t]+if \[\[ ! "\$tag" =~ \^sha-\[0-9a-f\]\{40\}\$ \]\]; then\n'
            . '[ \t]+candidate=0\n'
            . '[ \t]+break/',
            $workflow
        );

        // Dedupe by version id: each version is classified once, no
        // matter how many pages list it.
        $this->assertMatchesRegularExpression('/declare -A seen/', $workflow);
        $this->assertMatchesRegularExpression(
            '/if \[ -n "\$\{seen\[\$id\]:-\}" \]; then\n'
            . '[ \t]+continue\n'
            . '[ \t]+fi\n'
            . '[ \t]+seen\[\$id\]=1/',
            $workflow
        );

        // The retention count is a positive integer, set in env and
        // re-validated in the script before any API call.
        $this->assertMatchesRegularExpression(
            "/^[ \t]+KEEP_SHA:[ \t]+'?[1-9][0-9]*'?[ \t]*$/m",
            $workflow
        );
        $this->assertMatchesRegularExpression(
            '/\$KEEP_SHA" =~ \^\[1-9\]\[0-9\]\*\$/',
            $workflow
        );
    }

    /**
     * Two overlapping prune runs would race on the same version list: the
     * loser's DELETE lands on an already-deleted version and fails. A
     * serialized queue makes the second run re-list state after the first
     * finishes, so it simply finds less to delete.
     */
    public function testWorkflow_SerializesRuns(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/prune-images.yml');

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
     * Pruning the wrong package is worse than not pruning. Both workflows
     * derive the image the same way, from the registry constant and
     * github.repository, so the two can never drift apart.
     */
    public function testWorkflow_TargetsThePublishedImage(): void
    {
        $prune = $this->readRepoFile('.github/workflows/prune-images.yml');
        $build = $this->readRepoFile('.github/workflows/build-image.yml');

        foreach ([$prune, $build] as $workflow) {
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