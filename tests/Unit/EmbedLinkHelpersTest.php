<?php
/**
 * Unit Tests for embed link helper functions
 *
 * Tests buildHistoryPlayerUrl and buildEmbedLinkAttrs used for per-webcam
 * links (history player) and dashboard links in embed widgets.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/embed-templates/shared.php';

class EmbedLinkHelpersTest extends TestCase
{
    /**
     * buildHistoryPlayerUrl returns dashboard URL with ?cam= param
     */
    public function testBuildHistoryPlayerUrl_ValidInput_ReturnsUrlWithCamParam(): void
    {
        $url = buildHistoryPlayerUrl('https://khio.aviationwx.org', 0);
        $this->assertSame('https://khio.aviationwx.org?cam=0', $url);

        $url = buildHistoryPlayerUrl('https://kspb.aviationwx.org', 1);
        $this->assertSame('https://kspb.aviationwx.org?cam=1', $url);
    }

    /**
     * buildHistoryPlayerUrl handles multiple camera indices
     */
    public function testBuildHistoryPlayerUrl_MultipleCamIndices_ReturnsCorrectUrls(): void
    {
        $base = 'https://khio.aviationwx.org';
        $this->assertSame($base . '?cam=0', buildHistoryPlayerUrl($base, 0));
        $this->assertSame($base . '?cam=1', buildHistoryPlayerUrl($base, 1));
        $this->assertSame($base . '?cam=3', buildHistoryPlayerUrl($base, 3));
    }

    /**
     * buildEmbedLinkAttrs with _blank includes rel="noopener"
     */
    public function testBuildEmbedLinkAttrs_BlankTarget_IncludesNoopener(): void
    {
        $attrs = buildEmbedLinkAttrs('_blank');
        $this->assertStringContainsString('target="_blank"', $attrs);
        $this->assertStringContainsString('rel="noopener"', $attrs);
    }

    /**
     * buildEmbedLinkAttrs with null defaults to _blank
     */
    public function testBuildEmbedLinkAttrs_NullTarget_DefaultsToBlankWithNoopener(): void
    {
        $attrs = buildEmbedLinkAttrs(null);
        $this->assertStringContainsString('target="_blank"', $attrs);
        $this->assertStringContainsString('rel="noopener"', $attrs);
    }

    /**
     * buildEmbedLinkAttrs with _self omits rel="noopener"
     */
    public function testBuildEmbedLinkAttrs_SelfTarget_NoNoopener(): void
    {
        $attrs = buildEmbedLinkAttrs('_self');
        $this->assertStringContainsString('target="_self"', $attrs);
        $this->assertStringNotContainsString('rel="noopener"', $attrs);
    }

    /**
     * buildEmbedLinkAttrs escapes target value to prevent XSS (quotes become &quot;)
     */
    public function testBuildEmbedLinkAttrs_MaliciousTarget_EscapesQuotes(): void
    {
        $attrs = buildEmbedLinkAttrs('_blank" onclick="alert(1)');
        $this->assertStringContainsString('&quot;', $attrs, 'Quotes should be HTML-escaped');
        $this->assertStringNotContainsString('" onclick="', $attrs, 'Unescaped quotes would allow attribute injection');
    }

    /**
     * buildEmbedWebcamUrl points at the Public API, never the dashboard
     * subdomain webcam endpoint.
     */
    public function testBuildEmbedWebcamUrl_ReturnsPublicApiImageUrl(): void
    {
        $url = buildEmbedWebcamUrl('kspb', 0);

        $this->assertSame(embedApiBaseUrl() . '/airports/kspb/webcams/0/image', $url);
        $this->assertStringNotContainsString('webcam.php', $url);
        $this->assertMatchesRegularExpression('#^https?://[^/]+(/api)?/v1$#', embedApiBaseUrl());
    }

    /**
     * buildEmbedWebcamUrl encodes query params for sized variants.
     */
    public function testBuildEmbedWebcamUrl_WithQuery_EncodesParams(): void
    {
        $url = buildEmbedWebcamUrl('kspb', 1, ['size' => 720, 'fmt' => 'webp']);

        $this->assertStringEndsWith('/airports/kspb/webcams/1/image?size=720&fmt=webp', $url);
    }

    /**
     * buildEmbedWebcamHistoryUrl points at the v1 history manifest.
     */
    public function testBuildEmbedWebcamHistoryUrl_ReturnsHistoryEndpoint(): void
    {
        $url = buildEmbedWebcamHistoryUrl('kspb', 0);

        $this->assertSame(embedApiBaseUrl() . '/airports/kspb/webcams/0/history', $url);
    }

    /**
     * embedApiUrlPrefix resolves the manifest's root-relative frame URLs.
     * In the CLI test context (non-prod, no HTTP_HOST) the dev router
     * serves v1 under /api, so the prefix carries /api but not /v1.
     */
    public function testEmbedApiUrlPrefix_NonProdPointsAtApiPrefix(): void
    {
        $this->assertMatchesRegularExpression('#^https?://[^/]+/api$#', embedApiUrlPrefix());
    }

    /**
     * buildEmbedWebcamPicture escapes alt text before inserting into HTML attributes
     * and points the no-manifest fallback img at the Public API.
     */
    public function testBuildEmbedWebcamPicture_AltTextWithSpecialChars_EscapesForAttribute(): void
    {
        $alt = 'Smith & Jones "North" Field Webcam';
        $html = buildEmbedWebcamPicture(
            'no-manifest-test-airport',
            0,
            1.777,
            $alt,
            'webcam-image'
        );

        $this->assertStringContainsString(
            'alt="Smith &amp; Jones &quot;North&quot; Field Webcam"',
            $html
        );
        $this->assertStringNotContainsString('alt="Smith & Jones', $html);
        $this->assertStringContainsString(
            'src="' . embedApiBaseUrl() . '/airports/no-manifest-test-airport/webcams/0/image"',
            $html
        );
        $this->assertStringNotContainsString('webcam.php', $html);
    }

    /**
     * embedWebcamAltLabel with custom-only airport name is escaped when rendered to HTML.
     */
    public function testEmbedWebcamAltLabel_CustomAirportName_EscapedInWebcamPicture(): void
    {
        $alt = embedWebcamAltLabel(null, 'Ola & Sons Airstrip');
        $html = buildEmbedWebcamPicture(
            'no-manifest-test-airport',
            0,
            1.777,
            $alt,
            'webcam-image'
        );

        $this->assertStringContainsString('alt="Ola &amp; Sons Airstrip Webcam"', $html);
    }

    /**
     * resolveEmbedFormalIdentifier normalizes caller-provided primaryIdentifier values.
     */
    public function testResolveEmbedFormalIdentifier_LowercaseOption_ReturnsUppercase(): void
    {
        $airport = ['name' => 'Test'];
        $this->assertSame(
            'KPDX',
            resolveEmbedFormalIdentifier(['primaryIdentifier' => 'kpdx'], $airport)
        );
    }

    /**
     * Whitespace-only primaryIdentifier is treated as absent.
     */
    public function testResolveEmbedFormalIdentifier_WhitespaceOnly_ReturnsNull(): void
    {
        $airport = ['icao' => 'KPDX', 'name' => 'Test'];
        $this->assertNull(
            resolveEmbedFormalIdentifier(['primaryIdentifier' => '   '], $airport)
        );
    }

    /**
     * Padded primaryIdentifier is trimmed before display.
     */
    public function testResolveEmbedFormalIdentifier_PaddedOption_ReturnsTrimmedUppercase(): void
    {
        $airport = ['name' => 'Test'];
        $this->assertSame(
            'KPDX',
            resolveEmbedFormalIdentifier(['primaryIdentifier' => '  kpdx  '], $airport)
        );
    }
}
