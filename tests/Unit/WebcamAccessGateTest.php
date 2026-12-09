<?php
/**
 * Unit Tests for the internal webcam endpoint access gate
 *
 * Tests the pure decision functions in lib/webcam-access-gate.php:
 * bucketing, the full mode/bucket decision matrix, the User-Agent class
 * sniff, and the fail-loud-to-monitor config normalization.
 *
 * @package AviationWX\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/webcam-access-gate.php';

class WebcamAccessGateTest extends TestCase
{
    // =========================================================================
    // Bucketing
    // =========================================================================

    public function testWebcamGateBucket_KnownValuesPassThroughLowercased(): void
    {
        $this->assertSame('same-origin', webcamGateBucket('same-origin'));
        $this->assertSame('same-site', webcamGateBucket('Same-Site'));
        $this->assertSame('none', webcamGateBucket('  none  '));
        $this->assertSame('cross-site', webcamGateBucket('CROSS-SITE'));
    }

    public function testWebcamGateBucket_UnknownAndMissingValuesBucketAsMissing(): void
    {
        $this->assertSame('missing', webcamGateBucket(null));
        $this->assertSame('missing', webcamGateBucket(''));
        $this->assertSame('missing', webcamGateBucket('   '));
        $this->assertSame('missing', webcamGateBucket('weird-value'));
        $this->assertSame('missing', webcamGateBucket('sameorigin'));
        $this->assertSame('missing', webcamGateBucket('crosssite'));
    }

    // =========================================================================
    // Decision matrix: monitor mode
    // =========================================================================

    public function testWebcamGateDecision_Monitor_AllowsFirstPartyBucketsSilently(): void
    {
        foreach (['same-origin', 'same-site', 'none'] as $bucket) {
            $decision = webcamGateDecision($bucket, 'monitor', false);
            $this->assertSame('allow', $decision['decision'], "bucket {$bucket}");
            $this->assertSame($bucket, $decision['bucket'], "bucket {$bucket}");
            $this->assertFalse($decision['warn'], "bucket {$bucket}");
            $this->assertFalse($decision['log'], "bucket {$bucket}");
            $this->assertFalse($decision['rate_limit'], "bucket {$bucket}");
        }
    }

    public function testWebcamGateDecision_Monitor_CrossSiteAllowsWithDeprecationWarning(): void
    {
        $decision = webcamGateDecision('cross-site', 'monitor', false);
        $this->assertSame('allow', $decision['decision']);
        $this->assertTrue($decision['warn']);
        $this->assertTrue($decision['log']);
        $this->assertFalse($decision['rate_limit']);
    }

    public function testWebcamGateDecision_Monitor_MissingAllowsAndLogs(): void
    {
        foreach ([null, ''] as $value) {
            $decision = webcamGateDecision($value, 'monitor', false);
            $this->assertSame('missing', $decision['bucket']);
            $this->assertSame('allow', $decision['decision']);
            $this->assertFalse($decision['warn']);
            $this->assertTrue($decision['log']);
            $this->assertFalse($decision['rate_limit'], 'monitor mode never rate limits');
        }
    }

    // =========================================================================
    // Decision matrix: enforce mode, block_missing off (shipped default)
    // =========================================================================

    public function testWebcamGateDecision_Enforce_AllowsFirstPartyBuckets(): void
    {
        foreach (['same-origin', 'same-site', 'none'] as $bucket) {
            $decision = webcamGateDecision($bucket, 'enforce', false);
            $this->assertSame('allow', $decision['decision'], "bucket {$bucket}");
            $this->assertFalse($decision['warn'], "bucket {$bucket}");
            $this->assertFalse($decision['log'], "bucket {$bucket}");
            $this->assertFalse($decision['rate_limit'], "bucket {$bucket}");
        }
    }

    public function testWebcamGateDecision_Enforce_CrossSiteDenies(): void
    {
        $decision = webcamGateDecision('cross-site', 'enforce', false);
        $this->assertSame('deny', $decision['decision']);
        $this->assertSame('cross-site', $decision['bucket']);
        $this->assertTrue($decision['log']);
        $this->assertFalse($decision['warn'], 'a deny does not also warn');
        $this->assertFalse($decision['rate_limit']);
    }

    public function testWebcamGateDecision_Enforce_MissingAllowsWithReducedCeiling(): void
    {
        $decision = webcamGateDecision(null, 'enforce', false);
        $this->assertSame('allow', $decision['decision']);
        $this->assertSame('missing', $decision['bucket']);
        $this->assertTrue($decision['log']);
        $this->assertTrue($decision['rate_limit']);
    }

    // =========================================================================
    // Decision matrix: enforce mode, block_missing on (opt-in flip)
    // =========================================================================

    public function testWebcamGateDecision_EnforceBlockMissing_DeniesMissingBucket(): void
    {
        $decision = webcamGateDecision(null, 'enforce', true);
        $this->assertSame('deny', $decision['decision']);
        $this->assertSame('missing', $decision['bucket']);
        $this->assertTrue($decision['log']);
        $this->assertFalse($decision['rate_limit'], 'a deny does not also rate limit');
    }

    public function testWebcamGateDecision_EnforceBlockMissing_StillAllowsFirstPartyBuckets(): void
    {
        foreach (['same-origin', 'same-site', 'none'] as $bucket) {
            $decision = webcamGateDecision($bucket, 'enforce', true);
            $this->assertSame('allow', $decision['decision'], "bucket {$bucket}");
            $this->assertFalse($decision['rate_limit'], "bucket {$bucket}");
        }
    }

    public function testWebcamGateDecision_UnknownHeaderValueBehavesAsMissing(): void
    {
        $monitor = webcamGateDecision('bogus-value', 'monitor', false);
        $this->assertSame('allow', $monitor['decision']);
        $this->assertTrue($monitor['log'], 'fail open but logged');

        $enforce = webcamGateDecision('bogus-value', 'enforce', true);
        $this->assertSame('deny', $enforce['decision']);
    }

    // =========================================================================
    // User-Agent class
    // =========================================================================

    public function testWebcamGateUserAgentClass_BrowserLikeAgents(): void
    {
        $this->assertSame('browser', webcamGateUserAgentClass('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36'));
        $this->assertSame('browser', webcamGateUserAgentClass('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('browser', webcamGateUserAgentClass('Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0'));
        $this->assertSame('browser', webcamGateUserAgentClass('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36'));
        $this->assertSame('browser', webcamGateUserAgentClass('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));
    }

    public function testWebcamGateUserAgentClass_ScriptsAndEmptyAgents(): void
    {
        $this->assertSame('other', webcamGateUserAgentClass(null));
        $this->assertSame('other', webcamGateUserAgentClass(''));
        $this->assertSame('other', webcamGateUserAgentClass('curl/8.5.0'));
        $this->assertSame('other', webcamGateUserAgentClass('Wget/1.21'));
        $this->assertSame('other', webcamGateUserAgentClass('python-requests/2.31.0'));
    }

    // =========================================================================
    // Config normalization (fail-loud-to-monitor)
    // =========================================================================

    public function testWebcamGateNormalizeConfig_AbsentBlockDefaultsToMonitor(): void
    {
        // JSON null decodes to PHP null, same as an absent key: a fresh
        // deployment is behavior-neutral monitor mode with no error flag.
        $result = webcamGateNormalizeConfig(null);
        $this->assertSame('monitor', $result['mode']);
        $this->assertFalse($result['block_missing']);
        $this->assertSame(WEBCAM_GATE_DEFAULT_MISSING_RPM, $result['missing_rpm']);
        $this->assertFalse($result['config_error']);
    }

    public function testWebcamGateNormalizeConfig_FullBlock(): void
    {
        $result = webcamGateNormalizeConfig([
            'mode' => 'enforce',
            'block_missing' => true,
            'missing_requests_per_minute' => 30,
        ]);
        $this->assertSame('enforce', $result['mode']);
        $this->assertTrue($result['block_missing']);
        $this->assertSame(30, $result['missing_rpm']);
        $this->assertFalse($result['config_error']);
    }

    public function testWebcamGateNormalizeConfig_PartialBlockFillsDefaults(): void
    {
        $result = webcamGateNormalizeConfig(['mode' => 'enforce']);
        $this->assertSame('enforce', $result['mode']);
        $this->assertFalse($result['block_missing']);
        $this->assertSame(WEBCAM_GATE_DEFAULT_MISSING_RPM, $result['missing_rpm']);
        $this->assertFalse($result['config_error']);
    }

    public function testWebcamGateNormalizeConfig_UnknownExtraKeysIgnored(): void
    {
        $result = webcamGateNormalizeConfig(['mode' => 'enforce', 'someday' => 'x']);
        $this->assertFalse($result['config_error']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideInvalidGateConfigs')]
    public function testWebcamGateNormalizeConfig_InvalidShapesFailOpenToMonitor(mixed $raw, string $why): void
    {
        $result = webcamGateNormalizeConfig($raw);
        $this->assertTrue($result['config_error'], $why);
        $this->assertSame('monitor', $result['mode'], $why . ': must fail open to monitor');
        $this->assertFalse($result['block_missing'], $why . ': must fail open to block_missing off');
    }

    public static function provideInvalidGateConfigs(): array
    {
        return [
            'string' => ['enforce', 'non-array block'],
            'number' => [42, 'non-array block'],
            'unknown mode' => [['mode' => 'enforcing'], 'unknown mode'],
            'non-string mode' => [['mode' => 1], 'non-string mode'],
            'non-bool block_missing' => [['mode' => 'enforce', 'block_missing' => 'yes'], 'string block_missing'],
            'zero rpm' => [['mode' => 'enforce', 'missing_requests_per_minute' => 0], 'zero ceiling'],
            'negative rpm' => [['mode' => 'enforce', 'missing_requests_per_minute' => -5], 'negative ceiling'],
            'float rpm' => [['mode' => 'enforce', 'missing_requests_per_minute' => 2.5], 'float ceiling'],
            'string rpm' => [['mode' => 'enforce', 'missing_requests_per_minute' => '20'], 'string ceiling'],
        ];
    }

    // =========================================================================
    // I/O wrapper
    // =========================================================================

    public function testWebcamGateConfig_TestFixtureWithoutGateKeyDefaultsToMonitor(): void
    {
        // tests/bootstrap.php points CONFIG_PATH at the test fixture, which
        // ships no webcam_internal_gate key. The compiled-in default must
        // be monitor so a fresh deployment is behavior-neutral.
        $result = webcamGateConfig();
        $this->assertSame('monitor', $result['mode']);
        $this->assertFalse($result['block_missing']);
        $this->assertFalse($result['config_error']);
    }
}
