<?php
/**
 * Unit tests for the federated webcam fetch URL.
 *
 * These pin the #545 fix: acquireFederated() used to build
 * {base}/api/v1/webcams/{id}/{cam}/latest, a path that matches no route
 * on the peer's router. The real route is
 * /api/v1/airports/{id}/webcams/{cam}/image. Every federated fetch 404'd,
 * was recorded as a transient failure, and tripped the circuit breaker.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/webcam-acquisition.php';

class FederatedWebcamUrlTest extends TestCase
{
    public function testBuildFederatedWebcamUrl_TargetsTheImageRoute(): void
    {
        $url = PullAcquisitionStrategy::buildFederatedWebcamUrl(
            'https://weather.example.com',
            'kspb',
            3
        );

        // The peer serves webcam images at
        // /api/v1/airports/{id}/webcams/{cam}/image
        // (see api/v1/router.php).
        $this->assertSame(
            'https://weather.example.com/api/v1/airports/kspb/webcams/3/image',
            $url
        );
    }

    public function testBuildFederatedWebcamUrl_TrimsTrailingSlash(): void
    {
        $url = PullAcquisitionStrategy::buildFederatedWebcamUrl(
            'https://weather.example.com/',
            'KABC',
            0
        );

        // A trailing slash on base_url must not produce a double slash.
        $this->assertSame(
            'https://weather.example.com/api/v1/airports/KABC/webcams/0/image',
            $url
        );
    }

    public function testBuildFederatedWebcamUrl_PathMatchesRouterImageRoute(): void
    {
        $routerPath = __DIR__ . '/../../api/v1/router.php';

        // The #545 bug was a URL that matched no route on the peer instance.
        // First pin: the route regex must still be live in the router.
        // PHP's tokenizer strips comments, so a route disabled by //, #, or
        // a /* */ block fails the test instead of hiding behind source text
        // that is still present.
        $activeSource = '';
        foreach (token_get_all((string) file_get_contents($routerPath)) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }
            $activeSource .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringContainsString(
            "'#^/airports/([a-zA-Z0-9-]+)/webcams/(\\d+)/image$#'",
            $activeSource,
            'api/v1/router.php no longer defines the /airports/{id}/webcams/{cam}/image route'
        );

        // Second pin: the built path still matches the route shape, with
        // the router's leading /api/v1 prefix included. This catches shape
        // drift in the URL builder itself.
        $url = PullAcquisitionStrategy::buildFederatedWebcamUrl(
            'https://weather.example.com',
            'kspb',
            1
        );
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->assertMatchesRegularExpression(
            '#^/api/v1/airports/[a-zA-Z0-9-]+/webcams/\d+/image$#',
            $path,
            'built URL path no longer matches the webcam image route shape'
        );
    }
}
