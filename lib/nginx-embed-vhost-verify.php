<?php
/**
 * Validates that an nginx server block routes Public API v1 on-host.
 *
 * Guards against serving /api/v1 via an off-host redirect, which breaks
 * cross-origin fetch() from third-party iframe origins (CORS). Applied to
 * the self-host nginx template's server block.
 *
 * @package AviationWX
 */

declare(strict_types=1);

/**
 * Verify a server block routes Public API v1 on-host (rewrite + location /v1/), not via off-host 301.
 *
 * @param string $block Server block or nginx config content to verify
 * @return array<int, string> Human-readable errors; empty when valid
 */
function nginx_verify_embed_server_block_public_api_v1(string $block): array
{
    $errors = [];
    if ($block === '') {
        $errors[] = 'Could not extract embed.aviationwx.org server block';

        return $errors;
    }

    $bad = 'return 301 https://api.aviationwx.org/v1';
    if (str_contains($block, $bad)) {
        $errors[] = 'embed.aviationwx.org must not use off-host 301 for /api/v1 (use internal rewrite + location /v1/)';
    }
    if (!str_contains($block, 'location /v1/')) {
        $errors[] = 'embed server block should include location /v1/ for Public API routing';
    }
    if (!str_contains($block, '/api/v1/router.php')) {
        $errors[] = 'embed server block should rewrite /v1/ to api/v1/router.php';
    }

    return $errors;
}
