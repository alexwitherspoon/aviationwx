<?php
/**
 * Contract guards for the GHCR image publish workflow (.github/workflows/
 * build-image.yml, #389).
 *
 * Invariants that must survive well-meaning edits:
 *   1. The published image stays secret-free. .dockerignore is the only thing
 *      between the repo tree and the build context (a Dockerfile-specific
 *      ignore file would silently replace it), so the operator config and
 *      partner logos must stay excluded as active rules, and the file
 *      carries no negation rule at all.
 *   2. The workflow never moves the 'latest' tag. latest tracks releases
 *      (weekly workflow, #390); this workflow publishes only the immutable
 *      sha- tags and the 'edge' dev tip.
 *   3. 'edge' only moves on a build of main, so a manual dispatch from
 *      another branch can never re-point edge at unreviewed code.
 *   4. The image is built from the same Dockerfile and root context the
 *      deploy and QA jobs use and the production compose file builds
 *      from, or self-hosters pull a different image than production runs.
 *   5. Builds queue rather than cancel, so every push to main yields a
 *      pullable image even in bursts.
 *   6. The build job holds only contents: read and packages: write, the
 *      minimum scope for building and publishing an image.
 *   7. The buildx cleanup removes half-created builders and only runs when
 *      the first Buildx attempt failed. QA's copy of the same loop was the
 *      #502 silent no-op, so the loop shape and the failure gate are pinned
 *      here too.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class BuildImageWorkflowContractTest extends TestCase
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
     * config/airports.json and partner-logos/ carry operator data, not app
     * code, and the root compose file is operator-facing. They must stay
     * excluded as active rules. A commented-out line (#config/airports.json)
     * still satisfies a naive substring check but bakes the data into the
     * public image, so the exclusions are line-anchored. Docker accepts
     * /path and path, and trailing slashes on directories, as equivalent
     * exclusions, so the patterns allow optional slashes.
     *
     * Negations are banned outright, not pattern-matched. Docker's
     * last-match-wins semantics mean the last rule naming a path wins, and
     * the pattern language is unbounded: no regex can prove a negation
     * safe. A broad glob, like config/*.json or a globstar pattern naming
     * no guarded family at all, re-includes operator data while a
     * per-family guard stays green, verified against real docker builds.
     * The current file needs no negation, so the invariant is "no ! lines,
     * period". Docker trims leading whitespace, so the ban anchors on the
     * first non-blank character. If a future exclusion ever needs a
     * negation, update this test in the same commit and re-derive exactly
     * what it re-includes.
     */
    public function testDockerIgnore_ExcludesOperatorData(): void
    {
        $ignore = $this->readRepoFile('.dockerignore');

        $exclusions = [
            'config/airports.json' => '/^\/?config\/airports\.json[ \t]*$/m',
            'partner-logos/'       => '/^\/?partner-logos\/?[ \t]*$/m',
            'docker-compose*.yml'  => '/^\/?docker-compose\*\.yml[ \t]*$/m',
        ];
        foreach ($exclusions as $label => $pattern) {
            $this->assertMatchesRegularExpression(
                $pattern,
                $ignore,
                ".dockerignore must exclude {$label} as an active rule"
            );
        }

        // Blanket ban: any negation line re-includes whatever it matches,
        // and a broad glob can name operator data without naming a guarded
        // family, so per-family negation checks are unsound. No negation is
        // needed today, so none is allowed. Comment lines start with # and
        // never match.
        $this->assertDoesNotMatchRegularExpression(
            '/^[ \t]*!/m',
            $ignore,
            '.dockerignore must not contain negation rules: last-match-wins '
            . 'plus unbounded globs mean one can silently re-include '
            . 'operator data into the published image'
        );
    }

    /**
     * Under BuildKit, a Dockerfile-specific ignore file (docker/
     * Dockerfile.dockerignore) replaces the root .dockerignore entirely.
     * Invariant 1 rests on .dockerignore being the only gate, so the
     * override must not exist.
     */
    public function testNoDockerfileSpecificIgnoreOverride(): void
    {
        $this->assertFileDoesNotExist(
            self::repoRoot() . '/docker/Dockerfile.dockerignore',
            'docker/Dockerfile.dockerignore would override .dockerignore under BuildKit'
        );
    }

    /**
     * Every build is tagged with its immutable sha, and 'edge' is emitted only
     * inside the main-ref guard. 'latest' is reserved for releases (#390) and
     * must never appear as a tag.
     */
    public function testWorkflow_PublishesShaAndEdgeWithoutLatest(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/build-image.yml');

        // The immutable sha tag is always emitted: an active echo of it sits
        // in the workflow. A substring check would also pass on a
        // commented-out echo line.
        $this->assertMatchesRegularExpression(
            '/^[ \t]*echo[^\n]*sha-\$\{GITHUB_SHA\}/m',
            $workflow
        );

        // edge is gated on the build running against main: the guard tests
        // GITHUB_REF for equality with refs/heads/main (= or ==, either
        // quote style; != fails), and the edge echo sits inside that
        // then/fi block.
        $this->assertMatchesRegularExpression(
            '/if \[ ["\x27]\$\{GITHUB_REF\}["\x27] ={1,2} ["\x27]refs\/heads\/main["\x27] \]; then\n\s*echo[^\n]*:edge[^\n]*\n\s*fi/',
            $workflow
        );

        // The string ":latest" must appear nowhere in the file, comments
        // included. Stricter than strictly needed and deliberate: rewording
        // a comment is cheap, missing a tag is expensive. A bare "latest"
        // (the release workflow owns it, #390) is fine.
        $this->assertDoesNotMatchRegularExpression('/:latest\b/i', $workflow);

        // The publish step is wired to the computed tags and actually
        // pushes. A hardcoded tags input would decouple the sha/edge
        // computation above from whatever lands in the registry, and
        // push: false would build an image nobody can pull. Both are
        // line-anchored, so a commented-out pair cannot stand in for the
        // real step.
        $this->assertMatchesRegularExpression(
            '/^[ \t]+push:[ \t]+true[ \t]*$/m',
            $workflow
        );
        $this->assertMatchesRegularExpression(
            '/^[ \t]+tags:[ \t]+\$\{\{ steps\.tags\.outputs\.tags \}\}[ \t]*$/m',
            $workflow
        );
    }

    /**
     * Every push to main must yield a pullable image, bursts included. The
     * default queue setting holds one pending run and cancels it when a
     * newer run arrives, so a third rapid push silently drops the middle
     * push's sha- tag. queue: max holds up to 100 pending runs, FIFO.
     */
    public function testWorkflow_QueuesBuildsWithoutCancelling(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/build-image.yml');

        $this->assertMatchesRegularExpression(
            '/^\s*cancel-in-progress:\s*false\s*$/m',
            $workflow
        );
        $this->assertMatchesRegularExpression(
            '/^\s*queue:\s*max\s*$/m',
            $workflow
        );
    }

    /**
     * The build job holds the minimum scope for publishing: read the repo,
     * write the package. 'actions' is deliberately absent, cache access
     * rides the runner's trigger trust rather than the actions scope. Any
     * extra scope is attack surface for a workflow whose only job is to
     * build and push an image. Comment lines in the block (the rationale
     * for the missing 'actions') are not keys and do not count.
     */
    public function testWorkflow_PermissionsAreBuildAndPublishOnly(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/build-image.yml');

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
            '/^[ \t]+contents:[ \t]+read\b/m',
            $block[1]
        );
        $this->assertMatchesRegularExpression(
            '/^[ \t]+packages:[ \t]+write\b/m',
            $block[1]
        );
    }

    /**
     * The published image must be built from the same Dockerfile and root
     * context the deploy and QA jobs use, and the same ones the production
     * compose file builds from. Each check pins the exact Dockerfile path,
     * so a suffixed path (e.g. Dockerfile.selfhost) fails instead of
     * passing on a prefix match, and the context is asserted on all four
     * files, not just the build workflow's. The prod compose build block
     * is the path self-hosters actually run, so drift there ships a
     * different image than production.
     */
    public function testWorkflow_BuildsSameDockerfileAsDeployQaAndProd(): void
    {
        $build = $this->readRepoFile('.github/workflows/build-image.yml');
        $qa = $this->readRepoFile('.github/workflows/quality-assurance-tests.yml');
        $deploy = $this->readRepoFile('.github/workflows/deploy-docker.yml');
        $prodCompose = $this->readRepoFile('docker/docker-compose.prod.yml');

        $this->assertMatchesRegularExpression('/^\s*context:\s*\.\s*$/m', $build);
        $this->assertMatchesRegularExpression(
            '/^\s*file:\s*\.\/docker\/Dockerfile\s*$/m',
            $build
        );
        $this->assertMatchesRegularExpression(
            '/^\s*file:\s*\.\/docker\/Dockerfile\s*$/m',
            $qa
        );
        // QA's context is asserted too: a subdirectory context there would
        // test a different tree than the published image builds from.
        $this->assertMatchesRegularExpression('/^\s*context:\s*\.\s*$/m', $qa);
        // Deploy's pre-deploy check must build from the root context, not
        // just reference the same Dockerfile. The line-start anchor rejects
        // a commented-out check, and the lookahead rejects a suffixed path
        // (docker/Dockerfile.selfhost) the way the file: guards above
        // reject it.
        $this->assertMatchesRegularExpression(
            '/^[ \t]*docker build -f docker\/Dockerfile(?![\w.\/-])[^\n]*\s\.\s*$/m',
            $deploy
        );
        // The prod compose build block is the fourth build path: the
        // Dockerfile and the root context (.. relative to docker/) must
        // match the published image's. Line-anchored, so a commented-out
        // block does not satisfy it.
        $this->assertMatchesRegularExpression(
            '/^[ \t]+dockerfile:[ \t]+docker\/Dockerfile[ \t]*$/m',
            $prodCompose
        );
        $this->assertMatchesRegularExpression(
            '/^[ \t]+context:[ \t]+\.\.[ \t]*$/m',
            $prodCompose
        );
    }

    /**
     * The build job cleans up half-created builders before its one retry,
     * with the same loop QA runs. QA's copy of that loop was the #502
     * silent no-op: an invalid flag, the error swallowed by 2>/dev/null, and
     * a loop that removed nothing. This file carries a byte-identical loop,
     * so the whole shape is pinned here too, not just the flag. The cleanup
     * is gated on the first attempt failing; without the gate it could rm a
     * builder setup-buildx created successfully. The retry step carries the
     * identical if:, so the gate is pinned on this step's block, not as a
     * bare string.
     */
    public function testWorkflow_BuildxCleanupRemovesFailedBuilders(): void
    {
        $workflow = $this->readRepoFile('.github/workflows/build-image.yml');

        // Analyze code only: comment lines are stripped so a commented-out
        // loop, which would itself be a regression, cannot satisfy the pin.
        $code = preg_replace('/^[ \t]*#.*$/m', '', $workflow);
        $this->assertIsString($code);

        $this->assertDoesNotMatchRegularExpression(
            '/buildx ls[ \t]+-q\b/',
            $code,
            'docker buildx ls -q is invalid (#502): the flag errors, '
            . '2>/dev/null swallows it, and the cleanup loop silently does nothing'
        );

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

        $cleanupBlock = '/^[ \t]*- name: Clean up failed Buildx builder[ \t]*\n(.*?)(?=^[ \t]*- name:|\z)/ms';
        $count = preg_match_all($cleanupBlock, $workflow, $cm);
        $this->assertSame(1, $count, 'the cleanup step must exist exactly once');
        $this->assertMatchesRegularExpression(
            '/^[ \t]+if: steps\.setup-buildx\.outcome == \'failure\'[ \t]*$/m',
            $cm[1][0],
            'the cleanup step must be gated on steps.setup-buildx.outcome == '
            . 'failure; without the gate a builder setup-buildx created '
            . 'successfully could be removed'
        );
    }
}
