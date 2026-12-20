<?php
/**
 * Public API custom-size partner gate predicate.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../api/v1/webcam-image.php';

class WebcamCustomSizeGateTest extends TestCase
{
    private const PARTNER = ['name' => 'Test Partner', 'enabled' => true];

    public function testErrorConstantWireValue(): void
    {
        $this->assertSame('PARTNER_KEY_REQUIRED', PUBLIC_API_ERROR_PARTNER_KEY_REQUIRED);
    }

    public function testAnonymousWidthRequiresPartnerKey(): void
    {
        $this->assertTrue(publicApiWebcamCustomSizeRequiresPartnerKey(null, 320, null));
    }

    public function testAnonymousHeightRequiresPartnerKey(): void
    {
        $this->assertTrue(publicApiWebcamCustomSizeRequiresPartnerKey(null, null, 240));
    }

    public function testAnonymousBothDimensionsRequiresPartnerKey(): void
    {
        $this->assertTrue(publicApiWebcamCustomSizeRequiresPartnerKey(null, 640, 480));
    }

    public function testAnonymousOriginalAndSizeRequestAllowed(): void
    {
        $this->assertFalse(publicApiWebcamCustomSizeRequiresPartnerKey(null, null, null));
    }

    public function testPartnerCustomSizeAllowed(): void
    {
        $this->assertFalse(publicApiWebcamCustomSizeRequiresPartnerKey(self::PARTNER, 640, 480));
        $this->assertFalse(publicApiWebcamCustomSizeRequiresPartnerKey(self::PARTNER, 320, null));
        $this->assertFalse(publicApiWebcamCustomSizeRequiresPartnerKey(self::PARTNER, null, 240));
    }

    public function testPartnerRequestWithoutDimensionsAllowed(): void
    {
        $this->assertFalse(publicApiWebcamCustomSizeRequiresPartnerKey(self::PARTNER, null, null));
    }
}
