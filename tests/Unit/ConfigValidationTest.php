<?php
/**
 * Unit Tests for Configuration Validation
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/config.php';
require_once __DIR__ . '/../../lib/webcam-source-validation.php';
require_once __DIR__ . '/../../lib/push-webcam-validator.php';

class ConfigValidationTest extends TestCase
{
    /**
     * Test validateAirportId - Valid IDs
     */
    public function testValidateAirportId_Valid3Character()
    {
        $this->assertTrue(validateAirportId('ksp'));
    }

    public function testValidateAirportId_Valid4Character()
    {
        $this->assertTrue(validateAirportId('kspb'));
    }

    public function testValidateAirportId_ValidUpperCase()
    {
        $this->assertTrue(validateAirportId('KSPB'));  // Should be lowercased
    }

    public function testValidateAirportId_ValidWithNumbers()
    {
        $this->assertTrue(validateAirportId('k12'));
        $this->assertTrue(validateAirportId('kx12'));
    }

    /**
     * Test validateAirportId - Invalid IDs
     */
    public function testValidateAirportId_Empty()
    {
        $this->assertFalse(validateAirportId(''));
        $this->assertFalse(validateAirportId(null));
    }

    public function testValidateAirportId_TooShort()
    {
        $this->assertFalse(validateAirportId('ab'));   // 2 chars
        $this->assertFalse(validateAirportId('a'));     // 1 char
    }

    public function testValidateAirportId_TooLong()
    {
        // 51 characters - exceeds maximum
        $tooLong = str_repeat('a', 51);
        $this->assertFalse(validateAirportId($tooLong));
    }

    public function testValidateAirportId_ValidWithHyphens()
    {
        // Valid longer IDs with hyphens
        $this->assertTrue(validateAirportId('private-strip-1'));
        $this->assertTrue(validateAirportId('helipad-downtown'));
        $this->assertTrue(validateAirportId('test-airport'));
        $this->assertTrue(validateAirportId('a-b-c'));
        $this->assertTrue(validateAirportId('custom-id-123'));
    }

    public function testValidateAirportId_ValidLongerIds()
    {
        // Valid IDs longer than 4 characters (up to 50)
        $this->assertTrue(validateAirportId('airport123'));
        $this->assertTrue(validateAirportId('test12345'));
        // Exactly 50 characters
        $fiftyChars = str_repeat('a', 50);
        $this->assertTrue(validateAirportId($fiftyChars));
    }

    public function testValidateAirportId_InvalidHyphenPlacement()
    {
        // Leading hyphen
        $this->assertFalse(validateAirportId('-airport'));
        // Trailing hyphen
        $this->assertFalse(validateAirportId('airport-'));
        // Consecutive hyphens
        $this->assertFalse(validateAirportId('air--port'));
        $this->assertFalse(validateAirportId('test---airport'));
    }

    public function testValidateAirportId_SpecialCharacters()
    {
        $this->assertFalse(validateAirportId('ks_pb'));   // Underscore
        $this->assertFalse(validateAirportId('ks.pb'));   // Period
        $this->assertFalse(validateAirportId('kspb!'));   // Exclamation
        $this->assertFalse(validateAirportId('ks@pb'));   // At sign
        $this->assertFalse(validateAirportId('ks#pb'));   // Hash
    }

    public function testValidateAirportId_Whitespace()
    {
        $this->assertFalse(validateAirportId(' kspb'));   // Leading space
        $this->assertFalse(validateAirportId('kspb '));   // Trailing space
        $this->assertFalse(validateAirportId('ks pb'));   // Space in middle
    }

    /**
     * Test partners array validation - Valid configurations
     */
    public function testPartnersArray_ValidWithLogo()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => 'Test Partner',
                            'url' => 'https://example.com/partner',
                            'logo' => 'https://example.com/logo.png',
                            'description' => 'Test description'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid partners array with logo should pass validation');
    }

    public function testPartnersArray_ValidWithLocalPathLogo()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => 'Test Partner',
                            'url' => 'https://example.com/partner',
                            'logo' => '/partner-logos/test-logo.jpg',
                            'description' => 'Test description'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid partners array with local path logo should pass validation');
    }

    public function testPartnersArray_ValidWithoutLogo()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => 'Test Partner',
                            'url' => 'https://example.com/partner'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid partners array without logo should pass validation');
    }

    public function testPartnersArray_EmptyArray()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => []
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Empty partners array should be valid');
    }

    public function testPartnersArray_MissingName()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'url' => 'https://example.com/partner'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Partner missing name should fail validation');
        $this->assertStringContainsString('name', implode(' ', $result['errors']));
    }

    public function testPartnersArray_EmptyName()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => '',
                            'url' => 'https://example.com/partner'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Partner with empty name should fail validation');
        $this->assertStringContainsString('name', implode(' ', $result['errors']));
    }

    public function testPartnersArray_MissingUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => 'Test Partner'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Partner missing url should fail validation');
        $this->assertStringContainsString('url', implode(' ', $result['errors']));
    }

    public function testPartnersArray_InvalidUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => 'Test Partner',
                            'url' => 'not-a-valid-url'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Partner with invalid url should fail validation');
        $this->assertStringContainsString('url', implode(' ', $result['errors']));
    }

    public function testPartnersArray_InvalidLogoUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => 'Test Partner',
                            'url' => 'https://example.com/partner',
                            'logo' => 'not-a-valid-url'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Partner with invalid logo url should fail validation');
        $this->assertStringContainsString('logo', implode(' ', $result['errors']));
    }

    public function testPartnersArray_NotAnArray()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => 'not-an-array'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Partners that is not an array should fail validation');
        $this->assertStringContainsString('partners must be an array', implode(' ', $result['errors']));
    }

    public function testPartnersArray_InvalidDescription()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'partners' => [
                        [
                            'name' => 'Test Partner',
                            'url' => 'https://example.com/partner',
                            'description' => 123  // Should be string
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Partner with non-string description should fail validation');
        $this->assertStringContainsString('description', implode(' ', $result['errors']));
    }

    /**
     * Test services validation - Valid configurations
     */
    public function testServices_ValidWithFuelAndRepairs()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'fuel' => '100LL, Jet-A',
                        'repairs_available' => true
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid services with fuel string and repairs boolean should pass validation');
    }

    public function testServices_ValidWithFuelOnly()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'fuel' => '100LL'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid services with fuel only should pass validation');
    }

    public function testServices_ValidWithRepairsOnly()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'repairs_available' => false
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid services with repairs only should pass validation');
    }

    public function testServices_RejectsUnknownFields()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'fuel' => '100LL',
                        'repairs_available' => true,
                        'future_service' => 'some value'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Services with unknown fields should fail validation');
        $this->assertStringContainsString("unknown field 'future_service'", implode(' ', $result['errors']));
    }

    public function testServices_RejectsFuelAvailable()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'fuel' => '100LL, Jet-A',
                        'fuel_available' => true
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Services with fuel_available should fail validation');
        $this->assertStringContainsString("unknown field 'fuel_available'", implode(' ', $result['errors']));
    }

    public function testServices_Rejects100ll()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'fuel' => '100LL',
                        '100ll' => true
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Services with 100ll should fail validation');
        $this->assertStringContainsString("unknown field '100ll'", implode(' ', $result['errors']));
    }

    public function testServices_RejectsJetA()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'fuel' => 'Jet-A',
                        'jet_a' => true
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Services with jet_a should fail validation');
        $this->assertStringContainsString("unknown field 'jet_a'", implode(' ', $result['errors']));
    }

    public function testServices_EmptyObject()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => []
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Empty services object should be valid');
    }

    /**
     * Test services validation - Invalid configurations
     */
    public function testServices_InvalidFuelType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'fuel' => true  // Should be string
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Services with non-string fuel should fail validation');
        $this->assertStringContainsString("service 'fuel' must be a string", implode(' ', $result['errors']));
    }

    public function testServices_InvalidRepairsType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => [
                        'repairs_available' => 'yes'  // Should be boolean
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Services with non-boolean repairs_available should fail validation');
        $this->assertStringContainsString("service 'repairs_available' must be a boolean", implode(' ', $result['errors']));
    }

    public function testServices_NotAnObject()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'services' => 'not-an-object'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Services that is not an object should fail validation');
        $this->assertStringContainsString('services must be an object', implode(' ', $result['errors']));
    }

    /**
     * Test webcam validation - Reject unknown fields for pull cameras
     */
    public function testWebcam_RejectsPositionForPullCamera()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'position' => 'north'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Pull camera with position field should fail validation');
        $this->assertStringContainsString("unknown field 'position'", implode(' ', $result['errors']));
    }

    public function testWebcam_RejectsUsernameForPullCamera()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'username' => 'admin'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Pull camera with username field should fail validation');
        $this->assertStringContainsString("unknown field 'username'", implode(' ', $result['errors']));
    }

    public function testWebcam_RejectsPasswordForPullCamera()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'password' => 'secret'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Pull camera with password field should fail validation');
        $this->assertStringContainsString("unknown field 'password'", implode(' ', $result['errors']));
    }

    /**
     * Test airport structure validation - Root level
     */
    public function testAirportStructure_MissingAirportsKey()
    {
        $config = [
            'config' => [
                'default_timezone' => 'UTC'
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Config missing airports key should fail validation');
        $this->assertStringContainsString("Missing 'airports' key", implode(' ', $result['errors']));
    }

    public function testAirportStructure_AirportsNotAnArray()
    {
        $config = [
            'airports' => 'not-an-array'
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airports that is not an array should fail validation');
        $this->assertStringContainsString("'airports' must be an object", implode(' ', $result['errors']));
    }

    /**
     * Test airport structure validation - Required fields
     */
    public function testAirportStructure_MissingName()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'lat' => 45.0,
                    'lon' => -122.0
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport missing name should fail validation');
        $this->assertStringContainsString("missing required field: 'name'", implode(' ', $result['errors']));
    }

    public function testAirportStructure_MissingLat()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lon' => -122.0
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport missing lat should fail validation');
        $this->assertStringContainsString("missing required field: 'lat'", implode(' ', $result['errors']));
    }

    public function testAirportStructure_MissingLon()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport missing lon should fail validation');
        $this->assertStringContainsString("missing required field: 'lon'", implode(' ', $result['errors']));
    }

    public function testAirportStructure_MissingAccessType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'tower_status' => 'non_towered'
                    // Missing access_type - this is what we're testing
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport missing access_type should fail validation');
        $this->assertStringContainsString("missing required field: 'access_type'", implode(' ', $result['errors']));
    }

    public function testAirportStructure_MissingTowerStatus()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport missing tower_status should fail validation');
        $this->assertStringContainsString("missing required field: 'tower_status'", implode(' ', $result['errors']));
    }

    public function testAirportStructure_UppercaseKeyRejected()
    {
        $config = [
            'airports' => [
                'KSPB' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport key with uppercase letters should fail validation');
        $this->assertStringContainsString("contains uppercase letters", implode(' ', $result['errors']));
    }

    public function testAirportStructure_MixedCaseKeyRejected()
    {
        $config = [
            'airports' => [
                'Kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport key with mixed case should fail validation');
        $this->assertStringContainsString("contains uppercase letters", implode(' ', $result['errors']));
    }

    public function testAirportStructure_LowercaseKeyAccepted()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Airport key with lowercase letters should pass validation');
    }

    public function testAirportStructure_InvalidAccessType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'invalid',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport with invalid access_type should fail validation');
        $this->assertStringContainsString("invalid access_type", implode(' ', $result['errors']));
    }

    public function testAirportStructure_InvalidTowerStatus()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'invalid'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport with invalid tower_status should fail validation');
        $this->assertStringContainsString("invalid tower_status", implode(' ', $result['errors']));
    }

    public function testAirportStructure_PrivateMissingPermissionRequired()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'private',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Private airport missing permission_required should fail validation');
        $this->assertStringContainsString("permission_required field set", implode(' ', $result['errors']));
    }

    public function testAirportStructure_PermissionRequiredWithPublicAccess()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'permission_required' => true
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Public airport with permission_required should fail validation');
        $this->assertStringContainsString("permission_required set but access_type is not 'private'", implode(' ', $result['errors']));
    }

    public function testAirportStructure_ValidPublicNonTowered()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid public non-towered airport should pass validation');
    }

    public function testAirportStructure_ValidPrivateWithPermission()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'private',
                    'permission_required' => true,
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid private airport with permission required should pass validation');
    }

    public function testAirportStructure_ValidPrivateWithoutPermission()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'private',
                    'permission_required' => false,
                    'tower_status' => 'towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid private airport without permission required should pass validation');
    }

    public function testAirportStructure_ValidUnlistedAirport()
    {
        $config = [
            'airports' => [
                'test' => [
                    'name' => 'Unlisted Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'enabled' => true,
                    'unlisted' => true
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Airport with unlisted: true should pass validation');
    }

    public function testAirportStructure_ValidListedAirport()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Listed Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'enabled' => true,
                    'unlisted' => false
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Airport with unlisted: false should pass validation');
    }

    public function testAirportStructure_ValidAirportWithoutUnlistedField()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Airport Without Unlisted Field',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'enabled' => true
                    // Note: 'unlisted' field is intentionally omitted (defaults to false)
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Airport without unlisted field should pass validation (defaults to false)');
    }

    public function testAirportStructure_LimitedAvailability_ValidBoolean()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Limited Availability Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'enabled' => true,
                    'limited_availability' => true
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Airport with limited_availability: true (boolean) should pass');
    }

    public function testAirportStructure_LimitedAvailability_InvalidString()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'enabled' => true,
                    'limited_availability' => 'true'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport with limited_availability: "true" (string) should fail');
        $this->assertStringContainsString('limited_availability', implode(' ', $result['errors']));
    }

    public function testAirportStructure_LimitedAvailabilityOutageSeconds_Valid()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'enabled' => true,
                    'limited_availability' => true,
                    'limited_availability_outage_seconds' => 1800
                ]
            ]
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Airport with valid limited_availability_outage_seconds should pass');
    }

    public function testAirportStructure_LimitedAvailabilityOutageSeconds_BelowMinimum()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'enabled' => true,
                    'limited_availability' => true,
                    'limited_availability_outage_seconds' => 100
                ]
            ]
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'limited_availability_outage_seconds below minimum should fail');
        $this->assertStringContainsString('limited_availability_outage_seconds', implode(' ', $result['errors']));
    }

    public function testAirportStructure_InvalidLatitude()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 91.0,
                    'lon' => -122.0
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport with invalid latitude should fail validation');
        $this->assertStringContainsString('invalid latitude', implode(' ', $result['errors']));
    }

    public function testAirportStructure_InvalidLongitude()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => 181.0
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport with invalid longitude should fail validation');
        $this->assertStringContainsString('invalid longitude', implode(' ', $result['errors']));
    }

    public function testAirportStructure_InvalidLatitudeType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 'not-a-number',
                    'lon' => -122.0
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Airport with non-numeric latitude should fail validation');
        $this->assertStringContainsString('invalid latitude', implode(' ', $result['errors']));
    }

    /**
     * Test webcam validation - Valid configurations
     */
    public function testWebcam_ValidPullCamera()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid pull camera should pass validation');
    }

    public function testWebcam_ValidPullCameraWithType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'type' => 'mjpeg',
                            'refresh_seconds' => 60
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid pull camera with type should pass validation');
    }

    public function testWebcam_ValidRtspCamera()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'RTSP Camera',
                            'type' => 'rtsp',
                            'url' => 'rtsp://camera.example.com:554/stream',
                            'rtsp_transport' => 'tcp',
                            'refresh_seconds' => 60
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid RTSP camera should pass validation');
    }

    public function testWebcam_ValidPushCamera()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'refresh_seconds' => 60,
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid push camera should pass validation');
    }

    /**
     * Reserved webcam slots may use enabled:false without URL or push_config (UI placeholder).
     */
    public function testWebcam_DisabledReservedSlotPassesWithoutAcquisitionFields(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Reserved camera slot',
                            'enabled' => false,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Disabled placeholder webcam should pass without url or push_config');
    }

    /**
     * Disabled placeholders still reject unknown top-level keys (strict field vocabulary).
     */
    public function testWebcam_DisabledPlaceholderRejectsUnknownField(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Reserved camera slot',
                            'enabled' => false,
                            'refesh_seconds' => 60,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('unknown field', implode(' ', $result['errors']));
        $this->assertStringContainsString('refesh_seconds', implode(' ', $result['errors']));
    }

    /**
     * Federated pull webcam uses base_url instead of url (matches PullAcquisitionStrategy).
     */
    public function testWebcam_ValidAviationwxApiCamera(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Federated runway cam',
                            'type' => 'aviationwx_api',
                            'base_url' => 'https://weather.example.com',
                            'api_key' => 'ak_test_partner_key',
                            'timeout_seconds' => 15,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'aviationwx_api webcam should validate with base_url');
    }

    /**
     * The federated webcam index is the array position of the entry in the
     * webcams list. camera_index was validated but never read by acquisition,
     * so keeping it would advertise a selector the code never honored. A
     * config still carrying the field must fail validation loudly.
     */
    public function testWebcam_AviationwxApiCameraRejectsCameraIndex(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Federated runway cam',
                            'type' => 'aviationwx_api',
                            'base_url' => 'https://weather.example.com',
                            'api_key' => 'ak_test_partner_key',
                            'camera_index' => 0,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'camera_index must be rejected');
        $errors = implode(' ', $result['errors']);
        $this->assertStringContainsString('camera_index', $errors);
        $this->assertStringContainsString('unknown field', $errors);
    }

    /**
     * Test webcam validation - Invalid configurations
     */
    public function testWebcam_MissingUrlForPullCamera()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Pull camera missing url should fail validation');
        $this->assertStringContainsString("missing required 'url' field", implode(' ', $result['errors']));
    }

    public function testWebcam_InvalidUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'not-a-valid-url'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Webcam with invalid url should fail validation');
        $this->assertStringContainsString('invalid url', implode(' ', $result['errors']));
    }

    public function testWebcam_InvalidRefreshSeconds()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'refresh_seconds' => -1
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Webcam with invalid refresh_seconds should fail validation');
        $this->assertStringContainsString('refresh_seconds must be positive integer', implode(' ', $result['errors']));
    }

    // Drift D (#565): rtsp_transport is optional. Production never required
    // the key: webcam-acquisition.php defaults it to tcp when absent, and the
    // runtime load gate treats it as optional. The offline validator agrees:
    // missing transport passes, and a value outside tcp/udp fails when
    // present (see testRtspTransportOptionalAndValueCheckedParity).
    public function testWebcam_RtspTransportOptionalOffline()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'RTSP Camera',
                            'type' => 'rtsp',
                            'url' => 'rtsp://camera.example.com:554/stream'
                        ]
                    ]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $result['valid'],
            'rtsp_transport is optional offline too: ' . implode(' ', $result['errors'])
        );
    }

    public function testWebcam_RtspMissingUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'RTSP Camera',
                            'type' => 'rtsp',
                            'rtsp_transport' => 'tcp'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'RTSP camera missing url should fail validation');
        $this->assertStringContainsString("missing 'url' field", implode(' ', $result['errors']));
    }

    public function testWebcam_RtspRejectsUnknownFields()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'RTSP Camera',
                            'type' => 'rtsp',
                            'url' => 'rtsp://camera.example.com:554/stream',
                            'rtsp_transport' => 'tcp',
                            'unknown_field' => 'value'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'RTSP camera with unknown field should fail validation');
        $this->assertStringContainsString("unknown field 'unknown_field'", implode(' ', $result['errors']));
    }

    public function testWebcam_PushMissingConfig()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push camera missing push_config should fail validation');
        $this->assertStringContainsString("missing 'push_config'", implode(' ', $result['errors']));
    }

    public function testWebcam_PushRejectsUnknownFields()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ],
                            'unknown_field' => 'value'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push camera with unknown field should fail validation');
        $this->assertStringContainsString("unknown field 'unknown_field'", implode(' ', $result['errors']));
    }

    public function testWebcam_NotAnArray()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => 'not-an-array'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Webcams that is not an array should fail validation');
        $this->assertStringContainsString('webcams must be an array', implode(' ', $result['errors']));
    }

    /**
     * approximate_heading is required on enabled, non-maintenance airports.
     */
    public function testWebcam_ApproximateHeading_RequiredOnEnabledAirport(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString("missing required 'approximate_heading'", implode(' ', $result['errors']));
    }

    public function testWebcam_ApproximateHeading_ValidOnEnabledAirport(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'approximate_heading' => 90,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(' ', $result['errors'] ?? []));
    }

    public function testWebcam_ApproximateHeading_OptionalOnMaintenanceAirport(): void
    {
        $config = [
            'airports' => [
                'pdx' => [
                    'name' => 'Maintenance Airport',
                    'enabled' => true,
                    'maintenance' => true,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(' ', $result['errors'] ?? []));
    }

    public function testWebcam_ApproximateHeading_OptionalOnDisabledAirport(): void
    {
        $config = [
            'airports' => [
                'ksea' => [
                    'name' => 'Disabled Airport',
                    'enabled' => false,
                    'lat' => 47.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(' ', $result['errors'] ?? []));
    }

    public function testWebcam_ApproximateHeading_RejectsExplicitNullOnMaintenanceAirport(): void
    {
        $config = [
            'airports' => [
                'pdx' => [
                    'name' => 'Maintenance Airport',
                    'enabled' => true,
                    'maintenance' => true,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'approximate_heading' => null,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('invalid approximate_heading', implode(' ', $result['errors']));
    }

    public function testWebcam_ApproximateHeading_InvalidRange(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'approximate_heading' => 361,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('invalid approximate_heading', implode(' ', $result['errors']));
    }

    public function testWebcam_ApproximateHeading_RejectsStringValue(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'approximate_heading' => '180',
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('invalid approximate_heading', implode(' ', $result['errors']));
    }

    public function testWebcam_ApproximateHeading_RequiredOnDisabledPlaceholderSlot(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Reserved slot',
                            'enabled' => false,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString("missing required 'approximate_heading'", implode(' ', $result['errors']));
    }

    public function testWebcam_ApproximateHeading_ValidOnDisabledPlaceholderSlotWhenSet(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Reserved slot',
                            'enabled' => false,
                            'approximate_heading' => 270,
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(' ', $result['errors'] ?? []));
    }

    public function testWebcam_Operator_ExplicitSlugValid(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'approximate_heading' => 90,
                            'operator' => 'wsdot',
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(' ', $result['errors'] ?? []));
    }

    public function testWebcam_Operator_RejectsUppercaseSlug(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'approximate_heading' => 90,
                            'operator' => 'WSDOT',
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('invalid operator', implode(' ', $result['errors']));
        $this->assertStringContainsString((string) OPERATOR_MAX_LENGTH, implode(' ', $result['errors']));
        $this->assertStringContainsString('lowercase', implode(' ', $result['errors']));
    }

    public function testWebcam_Operator_RejectsOverlongSlug(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'enabled' => true,
                    'maintenance' => false,
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Test Camera',
                            'url' => 'https://example.com/cam.jpg',
                            'approximate_heading' => 90,
                            'operator' => str_repeat('a', OPERATOR_MAX_LENGTH + 1),
                        ],
                    ],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('invalid operator', implode(' ', $result['errors']));
        $this->assertStringContainsString((string) OPERATOR_MAX_LENGTH, implode(' ', $result['errors']));
    }

    public function testWeatherSource_Operator_RejectsUppercaseSlug(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'metar',
                        'station_id' => 'KSPB',
                        'operator' => 'FAA',
                    ]],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('invalid operator', implode(' ', $result['errors']));
    }

    public function testWeatherSource_Operator_ExplicitSlugValid(): void
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'metar',
                        'station_id' => 'KSPB',
                        'operator' => 'aviationwx',
                    ]],
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(' ', $result['errors'] ?? []));
    }

    /**
     * Test weather source validation - Valid configurations
     */
    public function testWeatherSource_ValidTempest()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'tempest',
                        'station_id' => '149918',
                        'api_key' => 'test-api-key'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid tempest weather source should pass validation');
    }

    public function testWeatherSource_ValidTempestUdp()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'bridges' => [[
                        'id' => 'bridge-spb-1',
                        'api_key' => 'awxb_' . str_repeat('a', 48)
                    ]],
                    'weather_sources' => [[
                        'type' => 'tempest_udp',
                        'bridge_id' => 'bridge-spb-1',
                        'bridge_source_id' => 'station-scappoose-tempest'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid tempest_udp weather source should pass validation');
    }

    public function testWeatherSource_ValidDavisWeatherlinkIp()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'bridges' => [[
                        'id' => 'bridge-spb-1',
                        'api_key' => 'awxb_' . str_repeat('a', 48)
                    ]],
                    'weather_sources' => [[
                        'type' => 'davis_weatherlink_ip',
                        'bridge_id' => 'bridge-spb-1',
                        'bridge_source_id' => 'station-scappoose-weatherlinkip'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid davis_weatherlink_ip weather source should pass validation');
    }

    public function testWeatherSource_ValidMqtt()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'bridges' => [[
                        'id' => 'bridge-spb-1',
                        'api_key' => 'awxb_' . str_repeat('a', 48)
                    ]],
                    'weather_sources' => [[
                        'type' => 'mqtt',
                        'bridge_id' => 'bridge-spb-1',
                        'bridge_source_id' => 'station-scappoose-mqtt'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid mqtt weather source should pass validation');
    }

    public function testWeatherSource_ValidAmbient()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'ambient',
                        'api_key' => 'test-api-key',
                        'application_key' => 'test-app-key'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid ambient weather source should pass validation');
    }

    public function testWeatherSource_ValidAmbientWithMacAddress()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'ambient',
                        'api_key' => 'test-api-key',
                        'application_key' => 'test-app-key',
                        'mac_address' => 'AA:BB:CC:DD:EE:FF'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid ambient weather source with mac_address should pass validation');
    }

    public function testWeatherSource_ValidWeatherlink()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'weatherlink_v2',
                        'api_key' => 'test-api-key',
                        'api_secret' => 'test-api-secret',
                        'station_id' => '123456'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid weatherlink weather source should pass validation');
    }

    public function testWeatherSource_ValidPwsweather()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'pwsweather',
                        'station_id' => 'KORSCAPP1',
                        'client_id' => 'test-client-id',
                        'client_secret' => 'test-client-secret'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid pwsweather weather source should pass validation');
    }

    public function testWeatherSource_ValidDyaconlive()
    {
        $config = [
            'airports' => [
                'kaoc' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'dyaconlive',
                        'station_id' => 130114,
                        'username' => 'user@example.com',
                        'password' => 'secret',
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid dyaconlive weather source should pass validation');
    }

    public function testWeatherSource_DyaconliveMissingPassword_Invalid()
    {
        $config = [
            'airports' => [
                'kaoc' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'dyaconlive',
                        'station_id' => 130114,
                        'username' => 'user@example.com',
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString("dyaconlive) missing 'password'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_DyaconliveInvalidStationId_Invalid()
    {
        $config = [
            'airports' => [
                'kaoc' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'dyaconlive',
                        'station_id' => 'not-numeric',
                        'username' => 'user@example.com',
                        'password' => 'secret',
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('invalid \'station_id\'', implode(' ', $result['errors']));
    }

    public function testWeatherSource_DyaconliveMissingElevationFt_WarnsButRemainsValid()
    {
        $config = [
            'airports' => [
                'kaoc' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'dyaconlive',
                        'station_id' => 130114,
                        'username' => 'user@example.com',
                        'password' => 'secret',
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid']);
        $this->assertNotEmpty($result['warnings'] ?? []);
        $this->assertStringContainsString('elevation_ft', implode(' ', $result['warnings']));
    }

    public function testWeatherSource_ValidMetar()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'metar'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid metar weather source should pass validation');
    }

    public function testWeatherSource_ValidSynopticdata()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'synopticdata',
                        'station_id' => 'AT297',
                        'api_token' => 'test-api-token'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid synopticdata weather source should pass validation');
    }

    /**
     * Test weather source validation - Invalid configurations
     */
    public function testWeatherSource_InvalidType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'invalid-type'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Weather source with invalid type should fail validation');
        $this->assertStringContainsString('invalid type', implode(' ', $result['errors']));
    }

    public function testWeatherSource_MissingType()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'station_id' => '149918'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Weather source missing type should fail validation');
        $this->assertStringContainsString("missing 'type' field", implode(' ', $result['errors']));
    }

    public function testWeatherSource_TempestMissingStationId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'tempest',
                        'api_key' => 'test-api-key'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Tempest missing station_id should fail validation');
        $this->assertStringContainsString("missing 'station_id'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_TempestMissingApiKey()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'tempest',
                        'station_id' => '149918'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Tempest missing api_key should fail validation');
        $this->assertStringContainsString("missing 'api_key'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_AmbientMissingApiKey()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'ambient',
                        'application_key' => 'test-app-key'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Ambient missing api_key should fail validation');
        $this->assertStringContainsString("missing 'api_key'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_AmbientMissingApplicationKey()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'ambient',
                        'api_key' => 'test-api-key'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Ambient missing application_key should fail validation');
        $this->assertStringContainsString("missing 'application_key'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_WeatherlinkMissingApiKey()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'weatherlink_v2',
                        'api_secret' => 'test-secret',
                        'station_id' => '123456'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Weatherlink missing api_key should fail validation');
        $this->assertStringContainsString("missing 'api_key'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_WeatherlinkMissingApiSecret()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'weatherlink_v2',
                        'api_key' => 'test-api-key',
                        'station_id' => '123456'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Weatherlink missing api_secret should fail validation');
        $this->assertStringContainsString("missing 'api_secret'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_WeatherlinkMissingStationId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'weatherlink_v2',
                        'api_key' => 'test-api-key',
                        'api_secret' => 'test-secret'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Weatherlink missing station_id should fail validation');
        $this->assertStringContainsString("missing 'station_id'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_PwsweatherMissingStationId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'pwsweather',
                        'client_id' => 'test-client-id',
                        'client_secret' => 'test-client-secret'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Pwsweather missing station_id should fail validation');
        $this->assertStringContainsString("missing 'station_id'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_PwsweatherMissingClientId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'pwsweather',
                        'station_id' => 'KORSCAPP1',
                        'client_secret' => 'test-client-secret'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Pwsweather missing client_id should fail validation');
        $this->assertStringContainsString("missing 'client_id'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_PwsweatherMissingClientSecret()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'pwsweather',
                        'station_id' => 'KORSCAPP1',
                        'client_id' => 'test-client-id'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Pwsweather missing client_secret should fail validation');
        $this->assertStringContainsString("missing 'client_secret'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_SynopticdataMissingStationId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'synopticdata',
                        'api_token' => 'test-api-token'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Synopticdata missing station_id should fail validation');
        $this->assertStringContainsString("missing 'station_id'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_SynopticdataMissingApiToken()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'synopticdata',
                        'station_id' => 'AT297'
                    ]]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Synopticdata missing api_token should fail validation');
        $this->assertStringContainsString("missing 'api_token'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_NotAnObject()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => 'not-an-array'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Weather sources that is not an array should fail validation');
        $this->assertStringContainsString('weather_sources must be an array', implode(' ', $result['errors']));
    }

    /**
     * Test aviationwx_api weather source validation.
     *
     * airport_id selects the peer route (/api/v1/airports/{id}/weather).
     * AviationWXAPIAdapter::buildUrl() fails closed on a missing or malformed
     * value, so the source would silently never fetch. The config validation
     * pass (scripts/validate-airports-json.php) gives the operator an error
     * before the config reaches production, instead of a quiet no-op.
     */
    public function testWeatherSource_ValidAviationwxApi()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 'https://peer.example.com',
                        'airport_id' => 'K0S9'
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid aviationwx_api weather source should pass validation');
    }

    // Pins the sibling is_string guard: a non-string base_url (0, an array)
    // must report missing at validation time, not slip through to fetch time
    // where the adapter fails closed and the source never fetches.
    public function testWeatherSource_AviationwxApiNonStringBaseUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 0,
                        'airport_id' => 'K0S9'
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api with a non-string base_url should fail validation');
        $this->assertStringContainsString("missing 'base_url'", implode(' ', $result['errors']));
    }

    // Pins the whitespace guard: a whitespace-only base_url passes the
    // empty check but buildUrl() finds no host, and a base_url with an
    // embedded space builds a URL that fails or misbehaves at fetch time.
    // Both must fail validation instead of reaching the fetch path.
    public function testWeatherSource_AviationwxApiWhitespaceOnlyBaseUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => '   ',
                        'airport_id' => 'K0S9'
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api with a whitespace-only base_url should fail validation');
        $this->assertStringContainsString("missing 'base_url'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_AviationwxApiBaseUrlWithEmbeddedWhitespace()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 'https://peer.example.com /api/v1',
                        'airport_id' => 'K0S9'
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api with whitespace inside base_url should fail validation');
        $this->assertStringContainsString("invalid 'base_url'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_AviationwxApiMissingAirportId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 'https://peer.example.com'
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api without airport_id should fail validation');
        $this->assertStringContainsString("missing 'airport_id'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_AviationwxApiEmptyAirportId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 'https://peer.example.com',
                        'airport_id' => ''
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api with empty airport_id should fail validation');
        $this->assertStringContainsString("missing 'airport_id'", implode(' ', $result['errors']));
    }

    public function testWeatherSource_AviationwxApiInvalidAirportIdCharset()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 'https://peer.example.com',
                        'airport_id' => 'K0S9/../../etc'
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api with a bad airport_id charset should fail validation');
        $this->assertStringContainsString("invalid 'airport_id' format", implode(' ', $result['errors']));
    }

    // Pins the is_string guard: a non-string airport_id must report missing,
    // not reach preg_match and throw.
    public function testWeatherSource_AviationwxApiNonStringAirportId()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 'https://peer.example.com',
                        'airport_id' => ['K0S9']
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api with a non-string airport_id should fail validation');
        $this->assertStringContainsString("missing 'airport_id'", implode(' ', $result['errors']));
    }

    // Pins the /D modifier: a trailing newline must not sneak past the charset
    // check, the same way it would not pass buildUrl().
    public function testWeatherSource_AviationwxApiAirportIdTrailingNewline()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'weather_sources' => [[
                        'type' => 'aviationwx_api',
                        'base_url' => 'https://peer.example.com',
                        'airport_id' => "K0S9\n"
                    ]]
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'aviationwx_api with a trailing-newline airport_id should fail validation');
        $this->assertStringContainsString("invalid 'airport_id' format", implode(' ', $result['errors']));
    }

    /**
     * Test push config validation - Valid configurations
     */
    public function testPushConfig_ValidSftp()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid SFTP push config should pass validation');
    }

    public function testPushConfig_ValidWithPort()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'port' => 2121,
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid push config with port should pass validation');
    }

    /**
     * Test push config validation - Protocol is now optional (deprecated)
     */
    public function testPushConfig_ProtocolIsOptional()
    {
        // Protocol is deprecated - both FTP and SFTP are always enabled
        // Config without protocol should be valid
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Push config without protocol should pass validation (protocol is deprecated)');
    }

    public function testPushConfig_MissingUsername()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'password' => 'SecurePass1234',
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push config missing username should fail validation');
        $this->assertStringContainsString("missing 'username'", implode(' ', $result['errors']));
    }

    public function testPushConfig_MissingPassword()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push config missing password should fail validation');
        $this->assertStringContainsString("missing 'password'", implode(' ', $result['errors']));
    }

    public function testPushConfig_InvalidPort()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'port' => 70000,
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push config with invalid port should fail validation');
        $this->assertStringContainsString('port must be 1-65535', implode(' ', $result['errors']));
    }

    public function testPushConfig_InvalidMaxFileSize()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'max_file_size_mb' => 0,
                                'allowed_extensions' => ['jpg', 'jpeg']
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push config with invalid max_file_size_mb should fail validation');
        $this->assertStringContainsString('max_file_size_mb must be between 1 and 25', implode(' ', $result['errors']));
    }

    public function testPushConfig_InvalidAllowedExtensions()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => [
                                'username' => 'kspbCam0Push01',
                                'password' => 'SecurePass1234',
                                'allowed_extensions' => 'not-an-array'
                            ]
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push config with invalid allowed_extensions should fail validation');
        $this->assertStringContainsString('allowed_extensions must be an array', implode(' ', $result['errors']));
    }

    public function testPushConfig_NotAnObject()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcams' => [
                        [
                            'name' => 'Push Camera',
                            'type' => 'push',
                            'push_config' => 'not-an-object'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Push config that is not an object should fail validation');
        $this->assertStringContainsString('push_config must be an object', implode(' ', $result['errors']));
    }


    /**
     * Test runways validation - Valid configurations
     */
    public function testRunways_ValidConfiguration()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'runways' => [
                        [
                            'name' => '15/33',
                            'heading_1' => 152,
                            'heading_2' => 332
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid runway configuration should pass validation');
    }

    public function testRunways_InvalidHeading1()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'runways' => [
                        [
                            'name' => '15/33',
                            'heading_1' => 361,
                            'heading_2' => 332
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Runway with invalid heading_1 should fail validation');
        $this->assertStringContainsString('invalid heading_1', implode(' ', $result['errors']));
    }

    public function testRunways_MissingName()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'runways' => [
                        [
                            'heading_1' => 152,
                            'heading_2' => 332
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Runway missing name should fail validation');
        $this->assertStringContainsString("missing or invalid 'name' field", implode(' ', $result['errors']));
    }

    public function testRunways_NotAnArray()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'runways' => 'not-an-array'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Runways that is not an array should fail validation');
        $this->assertStringContainsString('runways must be an array', implode(' ', $result['errors']));
    }

    public function testRunways_InvalidHeading2()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'runways' => [
                        [
                            'name' => '15/33',
                            'heading_1' => 152,
                            'heading_2' => 361
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Runway with invalid heading_2 should fail validation');
        $this->assertStringContainsString('invalid heading_2', implode(' ', $result['errors']));
    }

    public function testRunways_NegativeHeading()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'runways' => [
                        [
                            'name' => '15/33',
                            'heading_1' => -1,
                            'heading_2' => 332
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Runway with negative heading should fail validation');
        $this->assertStringContainsString('invalid heading_1', implode(' ', $result['errors']));
    }

    /**
     * Test frequencies validation - Valid configurations
     */
    public function testFrequencies_ValidConfiguration()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'frequencies' => [
                        'ctaf' => '122.8',
                        'asos' => '135.875'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid frequency configuration should pass validation');
    }

    public function testFrequencies_InvalidFrequency()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'frequencies' => [
                        'ctaf' => '100.0'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Frequency out of range should fail validation');
        $this->assertStringContainsString('invalid value', implode(' ', $result['errors']));
    }

    public function testFrequencies_NotAnObject()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'frequencies' => 'not-an-object'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Frequencies that is not an object should fail validation');
        $this->assertStringContainsString('frequencies must be an object', implode(' ', $result['errors']));
    }

    public function testFrequencies_TooHigh()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'frequencies' => [
                        'ctaf' => '137.0'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Frequency too high should fail validation');
        $this->assertStringContainsString('invalid value', implode(' ', $result['errors']));
    }

    public function testFrequencies_TooLow()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'frequencies' => [
                        'ctaf' => '117.0'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Frequency too low should fail validation');
        $this->assertStringContainsString('invalid value', implode(' ', $result['errors']));
    }

    /**
     * Test links validation - Valid configurations
     */
    public function testLinks_ValidConfiguration()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'links' => [
                        [
                            'label' => 'Airport Website',
                            'url' => 'https://example.com/airport'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid links configuration should pass validation');
    }

    public function testLinks_InvalidUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'links' => [
                        [
                            'label' => 'Airport Website',
                            'url' => 'not-a-valid-url'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Link with invalid url should fail validation');
        $this->assertStringContainsString('invalid url', implode(' ', $result['errors']));
    }

    public function testLinks_NotAnArray()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'links' => 'not-an-array'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Links that is not an array should fail validation');
        $this->assertStringContainsString('links must be an array', implode(' ', $result['errors']));
    }

    public function testLinks_MissingLabel()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'links' => [
                        [
                            'url' => 'https://example.com/airport'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Link missing label should fail validation');
        $this->assertStringContainsString("missing or invalid 'label' field", implode(' ', $result['errors']));
    }

    public function testLinks_MissingUrl()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'links' => [
                        [
                            'label' => 'Airport Website'
                        ]
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Link missing url should fail validation');
        $this->assertStringContainsString("missing 'url' field", implode(' ', $result['errors']));
    }

    /**
     * Test global config validation - Valid configurations
     */
    public function testGlobalConfig_ValidConfiguration()
    {
        $config = [
            'config' => [
                'default_timezone' => 'UTC',
                'base_domain' => 'aviationwx.org',
                'dead_man_switch_days' => 7,
                'stuck_client_cleanup' => false,
                'stale_warning_seconds' => 600,
                'stale_error_seconds' => 3600,
                'stale_failclosed_seconds' => 10800,
                'webcam_refresh_default' => 60,
                'weather_refresh_default' => 60
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid global config should pass validation');
    }

    /**
     * Test that legacy max_stale_hours field is ignored (replaced by 3-tier staleness model)
     * The validator should NOT fail on unknown fields - they're simply ignored.
     */
    public function testGlobalConfig_LegacyMaxStaleHoursIgnored()
    {
        $config = [
            'config' => [
                'max_stale_hours' => -1  // Invalid value, but should be ignored
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        // Legacy field is ignored, not validated - config should pass
        $this->assertTrue($result['valid'], 'Legacy max_stale_hours should be ignored (replaced by 3-tier staleness model)');
    }

    public function testGlobalConfig_InvalidBaseDomain()
    {
        $config = [
            'config' => [
                'base_domain' => 'not-a-domain'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with invalid base_domain should fail validation');
        $this->assertStringContainsString('base_domain must be a valid domain string', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_ValidPublicIP()
    {
        $config = [
            'config' => [
                'public_ip' => '178.128.130.116'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with valid public_ip should pass validation');
    }

    public function testGlobalConfig_InvalidPublicIP()
    {
        $config = [
            'config' => [
                'public_ip' => 'not-an-ip-address'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with invalid public_ip should fail validation');
        $this->assertStringContainsString('public_ip must be a valid IPv4 address', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_ValidPublicIPv6()
    {
        $config = [
            'config' => [
                'public_ipv6' => '2604:a880:2:d1::e88b:3001'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with valid public_ipv6 should pass validation');
    }

    public function testGlobalConfig_InvalidPublicIPv6()
    {
        $config = [
            'config' => [
                'public_ipv6' => 'not-an-ipv6'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with invalid public_ipv6 should fail validation');
        $this->assertStringContainsString('public_ipv6 must be a valid IPv6 address', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_ValidUploadHostname()
    {
        $config = [
            'config' => [
                'upload_hostname' => 'upload.aviationwx.org'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with valid upload_hostname should pass validation');
    }

    public function testGlobalConfig_InvalidUploadHostname()
    {
        $config = [
            'config' => [
                'upload_hostname' => ''
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with empty upload_hostname should fail validation');
        $this->assertStringContainsString('upload_hostname must be a non-empty string', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_ValidNetworkPorts()
    {
        $config = [
            'config' => [
                'network_ports' => [
                    'http' => 80,
                    'https' => 443,
                    'ftp_control' => 2121,
                    'ftps_explicit_tls' => 2122,
                    'sftp' => 2222,
                    'ftp_passive_min' => 50000,
                    'ftp_passive_max' => 51000,
                    'ssh' => 22,
                    'ftps_alt' => 8021,
                ],
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid network_ports should pass validation');
    }

    public function testGlobalConfig_NetworkPortsJsonArrayRejected()
    {
        $config = [
            'config' => [
                'network_ports' => [80, 443, 2121],
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'network_ports as JSON array must be rejected');
        $this->assertStringContainsString('config.network_ports must be an object', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_NetworkPortsStringPortRejected()
    {
        $config = [
            'config' => [
                'network_ports' => [
                    'http' => '80',
                    'https' => 443,
                ],
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'String-typed port values must be rejected');
        $this->assertStringContainsString('network_ports.http', implode(' ', $result['errors']));
        $this->assertStringContainsString('integer', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_HostFirewallKeyRejected()
    {
        $config = [
            'config' => [
                'host_firewall' => [
                    'http' => 80,
                    'https' => 443,
                    'ftp_control' => 2121,
                    'ftps_explicit_tls' => 2122,
                    'sftp' => 2222,
                    'ftp_passive_min' => 50000,
                    'ftp_passive_max' => 51000,
                    'ssh' => 22,
                    'ftps_alt' => 8021,
                ],
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'config.host_firewall must be rejected');
        $this->assertStringContainsString('config.host_firewall is not a valid key', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_HostFirewallNullKeyRejected()
    {
        $config = [
            'config' => [
                'host_firewall' => null,
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'config.host_firewall key must be rejected even when null');
        $this->assertStringContainsString('config.host_firewall is not a valid key', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_NetworkPortsPassiveRangeInvalid()
    {
        $config = [
            'config' => [
                'network_ports' => [
                    'ftp_passive_min' => 51000,
                    'ftp_passive_max' => 50000,
                ],
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'ftp_passive_min >= max should fail');
        $this->assertStringContainsString('ftp_passive_min', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_CompleteNetworkConfig()
    {
        $config = [
            'config' => [
                'base_domain' => 'aviationwx.org',
                'public_ip' => '178.128.130.116',
                'public_ipv6' => '2604:a880:2:d1::e88b:3001',
                'upload_hostname' => 'upload.aviationwx.org'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with complete network configuration should pass');
    }

    public function testGlobalConfig_ValidDynamicDnsRefreshSeconds()
    {
        $config = [
            'config' => [
                'dynamic_dns_refresh_seconds' => 300
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with valid dynamic_dns_refresh_seconds should pass');
    }

    public function testGlobalConfig_DynamicDnsRefreshSecondsDisabled()
    {
        $config = [
            'config' => [
                'dynamic_dns_refresh_seconds' => 0
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with dynamic_dns_refresh_seconds=0 (disabled) should pass');
    }

    public function testGlobalConfig_InvalidDynamicDnsRefreshSecondsTooLow()
    {
        $config = [
            'config' => [
                'dynamic_dns_refresh_seconds' => 30
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with dynamic_dns_refresh_seconds < 60 should fail');
        $this->assertStringContainsString('dynamic_dns_refresh_seconds must be >= 60', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_InvalidDynamicDnsRefreshSecondsNegative()
    {
        $config = [
            'config' => [
                'dynamic_dns_refresh_seconds' => -1
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with negative dynamic_dns_refresh_seconds should fail');
        $this->assertStringContainsString('dynamic_dns_refresh_seconds must be >= 0', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_InvalidDynamicDnsRefreshSecondsType()
    {
        $config = [
            'config' => [
                'dynamic_dns_refresh_seconds' => 'not-an-integer'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with non-integer dynamic_dns_refresh_seconds should fail');
        $this->assertStringContainsString('dynamic_dns_refresh_seconds must be an integer', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_ValidDynamicDnsAcceleratedRefreshSeconds()
    {
        $config = [
            'config' => [
                'dynamic_dns_accelerated_refresh_seconds' => 120
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with valid dynamic_dns_accelerated_refresh_seconds should pass');
    }

    public function testGlobalConfig_InvalidDynamicDnsAcceleratedRefreshSecondsTooLow()
    {
        $config = [
            'config' => [
                'dynamic_dns_accelerated_refresh_seconds' => 30
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with dynamic_dns_accelerated_refresh_seconds < 60 should fail');
        $this->assertStringContainsString('dynamic_dns_accelerated_refresh_seconds must be >= 60', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_ValidUploadCapabilities()
    {
        $config = [
            'config' => [
                'upload_capabilities' => [
                    'plain_ftp' => false,
                    'ftps' => true,
                    'sftp' => true,
                    'ipv4' => true,
                    'ipv6' => false
                ]
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Global config with valid upload_capabilities should pass');
    }

    public function testGlobalConfig_InvalidUploadCapabilitiesUnknownKey()
    {
        $config = [
            'config' => [
                'upload_capabilities' => [
                    'plain_ftp' => true,
                    'unknown_cap' => true
                ]
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with unknown upload_capabilities key should fail');
        $this->assertStringContainsString("upload_capabilities: unknown key 'unknown_cap'", implode(' ', $result['errors']));
    }

    public function testGlobalConfig_InvalidWebcamRefreshDefault()
    {
        $config = [
            'config' => [
                'webcam_refresh_default' => 0
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with invalid webcam_refresh_default should fail validation');
        $this->assertStringContainsString('webcam_refresh_default must be a positive integer', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_InvalidCacheFileMaxSizeMb()
    {
        $config = [
            'config' => [
                'cache_file_max_size_mb' => 0
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with invalid cache_file_max_size_mb should fail validation');
        $this->assertStringContainsString('cache_file_max_size_mb must be an integer between 1 and 100', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_ValidCacheFileMaxSizeMb()
    {
        $config = [
            'config' => [
                'cache_file_max_size_mb' => 50
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid cache_file_max_size_mb should pass validation');
    }

    public function testGlobalConfig_InvalidCleanupPushUploadDebrisMaxAgeSeconds_NotInteger(): void
    {
        $config = [
            'config' => [
                'cleanup_push_upload_debris_max_age_seconds' => '10800',
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString(
            'config.cleanup_push_upload_debris_max_age_seconds must be an integer',
            implode(' ', $result['errors'])
        );
    }

    public function testGlobalConfig_InvalidCleanupPushUploadDebrisMaxAgeSeconds_OutOfRange(): void
    {
        $config = [
            'config' => [
                'cleanup_push_upload_debris_max_age_seconds' => 300,
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString(
            'config.cleanup_push_upload_debris_max_age_seconds must be between',
            implode(' ', $result['errors'])
        );
    }

    public function testGlobalConfig_ValidCleanupPushUploadDebrisMaxAgeSeconds(): void
    {
        $config = [
            'config' => [
                'cleanup_push_upload_debris_max_age_seconds' => 21600,
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                ],
            ],
        ];

        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid']);
    }

    public function testGlobalConfig_InvalidWeatherRefreshDefault()
    {
        $config = [
            'config' => [
                'weather_refresh_default' => -1
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with invalid weather_refresh_default should fail validation');
        $this->assertStringContainsString('weather_refresh_default must be a positive integer', implode(' ', $result['errors']));
    }

    /**
     * Test format generation flags validation - Valid booleans
     */
    public function testGlobalConfig_FormatFlags_ValidBooleans()
    {
        $config = [
            'config' => [
                'webcam_generate_webp' => true
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid boolean flags should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test format generation flags validation - Invalid types
     */
    public function testGlobalConfig_FormatFlags_InvalidTypes()
    {
        $config = [
            'config' => [
                'webcam_generate_webp' => 'true'  // String, not boolean
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Invalid type flags should fail validation');
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('webcam_generate_webp must be a boolean', implode(' ', $result['errors']));
    }

    /**
     * Test format generation flags validation - Optional (can be omitted)
     */
    public function testGlobalConfig_FormatFlags_Optional()
    {
        $config = [
            'config' => [
                // Format flags omitted - should default to false
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Omitted format flags should pass validation (defaults to false)');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test format generation flags validation - WebP true
     */
    public function testGlobalConfig_FormatFlags_WebpTrue()
    {
        $config = [
            'config' => [
                'webcam_generate_webp' => true
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'WebP flag true should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test format generation flags validation - WebP false
     */
    public function testGlobalConfig_FormatFlags_WebpFalse()
    {
        $config = [
            'config' => [
                'webcam_generate_webp' => false
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'WebP flag false should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test webcam history config validation - Valid settings
     * 
     * Note: webcam_history_enabled is deprecated. History is enabled when max_frames >= 2.
     */
    public function testGlobalConfig_WebcamHistory_ValidSettings()
    {
        $config = [
            'config' => [
                'webcam_history_max_frames' => 24  // >= 2 enables history
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid webcam history settings should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test webcam history config validation - Invalid types
     */
    public function testGlobalConfig_WebcamHistory_InvalidTypes()
    {
        $config = [
            'config' => [
                'webcam_history_max_frames' => '12'  // String, not integer
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Invalid type webcam history settings should fail validation');
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('webcam_history_max_frames must be a positive integer', implode(' ', $result['errors']));
    }

    /**
     * Test webcam history config validation - Invalid max_frames (zero or negative)
     */
    public function testGlobalConfig_WebcamHistory_InvalidMaxFrames()
    {
        $config = [
            'config' => [
                'webcam_history_max_frames' => 0  // Must be positive
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Zero max_frames should fail validation');
        $this->assertStringContainsString('webcam_history_max_frames must be a positive integer', implode(' ', $result['errors']));
    }

    /**
     * Test per-airport webcam history settings - Valid overrides
     * 
     * Note: webcam_history_enabled is deprecated. Use max_frames >= 2 to enable.
     */
    public function testAirport_WebcamHistory_ValidOverrides()
    {
        $config = [
            'config' => [
                'webcam_history_max_frames' => 12  // Global default
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcam_history_max_frames' => 48  // Per-airport override
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid per-airport webcam history overrides should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test per-airport webcam history settings - Invalid types
     */
    public function testAirport_WebcamHistory_InvalidTypes()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'webcam_history_max_frames' => -5  // Negative
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Invalid per-airport webcam history settings should fail validation');
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('webcam_history_max_frames', implode(' ', $result['errors']));
    }

    public function testGlobalConfig_InvalidDefaultTimezone()
    {
        $config = [
            'config' => [
                'default_timezone' => 123
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Global config with invalid default_timezone should fail validation');
        $this->assertStringContainsString('default_timezone must be a string', implode(' ', $result['errors']));
    }

    /**
     * Test metar_station validation - Valid ICAO codes
     * 
     * METAR stations must be 4-character ICAO codes:
     * - Standard ICAO: 4 uppercase letters (e.g., KSEA, EGLL)
     * - US pseudo-ICAO: K + 3 alphanumeric (e.g., K56S for small US airports)
     */
    public function testMetarStation_ValidStandardIcao()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'KSEA'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Standard 4-letter ICAO code should pass validation');
    }

    public function testMetarStation_ValidInternationalIcao()
    {
        $config = [
            'airports' => [
                'egll' => [
                    'name' => 'London Heathrow',
                    'lat' => 51.47,
                    'lon' => -0.46,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'EGLL'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'International 4-letter ICAO code should pass validation');
    }

    public function testMetarStation_ValidUsPseudoIcao()
    {
        $config = [
            'airports' => [
                'k56s' => [
                    'name' => 'Seaside Municipal Airport',
                    'lat' => 46.0,
                    'lon' => -123.9,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'K56S'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'US pseudo-ICAO code (K + alphanumeric) should pass validation');
    }

    public function testMetarStation_ValidUsPseudoIcaoStartingWithNumber()
    {
        $config = [
            'airports' => [
                'k03s' => [
                    'name' => 'Small Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'K03S'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'US pseudo-ICAO code starting with number should pass validation');
    }

    /**
     * Test metar_station validation - Invalid codes
     */
    public function testMetarStation_InvalidFaaIdentifier()
    {
        $config = [
            'airports' => [
                'test' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => '56S'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'FAA identifier without K prefix should fail validation');
        $this->assertStringContainsString('FAA identifier', implode(' ', $result['errors']));
        $this->assertStringContainsString('K56S', implode(' ', $result['errors']));
    }

    public function testMetarStation_InvalidIataCode()
    {
        $config = [
            'airports' => [
                'test' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'SEA'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'IATA code (3 letters) should fail validation');
        $this->assertStringContainsString('IATA code', implode(' ', $result['errors']));
    }

    public function testMetarStation_InvalidTooShort()
    {
        $config = [
            'airports' => [
                'test' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'KS'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], '2-character code should fail validation');
        $this->assertStringContainsString('not a valid ICAO code', implode(' ', $result['errors']));
    }

    public function testMetarStation_InvalidTooLong()
    {
        $config = [
            'airports' => [
                'test' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'KSEAA'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], '5-character code should fail validation');
        $this->assertStringContainsString('not a valid ICAO code', implode(' ', $result['errors']));
    }

    public function testMetarStation_InvalidNonKPrefixWithNumbers()
    {
        $config = [
            'airports' => [
                'test' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'A1B2'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Non-K prefix with numbers should fail validation');
        $this->assertStringContainsString('not a valid ICAO code', implode(' ', $result['errors']));
    }

    public function testMetarStation_InvalidAllNumbers()
    {
        $config = [
            'airports' => [
                'test' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => '1234'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'All-numeric code should fail validation');
        $this->assertStringContainsString('not a valid ICAO code', implode(' ', $result['errors']));
    }

    public function testMetarStation_ValidLowerCaseConverted()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'metar_station' => 'ksea'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Lowercase ICAO code should be accepted (converted to uppercase)');
    }

    public function testMetarStation_NotSet()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Airport without metar_station should pass validation');
    }

    /**
     * Test global default_preferences validation - Valid settings
     */
    public function testGlobalConfig_DefaultPreferences_ValidSettings()
    {
        $config = [
            'config' => [
                'default_preferences' => [
                    'time_format' => '24hr',
                    'temp_unit' => 'C',
                    'distance_unit' => 'm',
                    'baro_unit' => 'hPa',
                    'wind_speed_unit' => 'km/h'
                ]
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid global default_preferences should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test global default_preferences validation - Partial settings
     */
    public function testGlobalConfig_DefaultPreferences_PartialSettings()
    {
        $config = [
            'config' => [
                'default_preferences' => [
                    'temp_unit' => 'C',
                    'baro_unit' => 'hPa'
                ]
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Partial default_preferences should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test global default_preferences validation - Invalid values
     */
    public function testGlobalConfig_DefaultPreferences_InvalidValues()
    {
        $config = [
            'config' => [
                'default_preferences' => [
                    'time_format' => 'invalid',
                    'temp_unit' => 'K'
                ]
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Invalid default_preferences values should fail validation');
        $this->assertCount(2, $result['errors']);
        $this->assertStringContainsString('time_format', implode(' ', $result['errors']));
        $this->assertStringContainsString('temp_unit', implode(' ', $result['errors']));
    }

    /**
     * Test global default_preferences validation - Unknown fields
     */
    public function testGlobalConfig_DefaultPreferences_UnknownFields()
    {
        $config = [
            'config' => [
                'default_preferences' => [
                    'temp_unit' => 'C',
                    'unknown_field' => 'value'
                ]
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Unknown fields in default_preferences should fail validation');
        $this->assertStringContainsString('unknown_field', implode(' ', $result['errors']));
    }

    /**
     * Test global default_preferences validation - Invalid type (not object)
     */
    public function testGlobalConfig_DefaultPreferences_InvalidType()
    {
        $config = [
            'config' => [
                'default_preferences' => 'not_an_object'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'default_preferences as string should fail validation');
        $this->assertStringContainsString('must be an object', implode(' ', $result['errors']));
    }

    /**
     * Test per-airport default_preferences validation - Valid overrides
     */
    public function testAirport_DefaultPreferences_ValidOverrides()
    {
        $config = [
            'config' => [
                'default_preferences' => [
                    'temp_unit' => 'F',
                    'baro_unit' => 'inHg'
                ]
            ],
            'airports' => [
                'egll' => [
                    'name' => 'London Heathrow',
                    'lat' => 51.47,
                    'lon' => -0.46,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'default_preferences' => [
                        'temp_unit' => 'C',
                        'baro_unit' => 'hPa'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid per-airport default_preferences overrides should pass validation');
        $this->assertEmpty($result['errors']);
    }

    /**
     * Test per-airport default_preferences validation - Invalid values
     */
    public function testAirport_DefaultPreferences_InvalidValues()
    {
        $config = [
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered',
                    'default_preferences' => [
                        'wind_speed_unit' => 'invalid'
                    ]
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Invalid per-airport default_preferences values should fail validation');
        $this->assertStringContainsString('wind_speed_unit', implode(' ', $result['errors']));
    }

    /**
     * Test validateDefaultPreferences function - Valid preferences
     */
    public function testValidateDefaultPreferences_Valid()
    {
        $prefs = [
            'time_format' => '12hr',
            'temp_unit' => 'F',
            'distance_unit' => 'ft',
            'baro_unit' => 'inHg',
            'wind_speed_unit' => 'kts'
        ];
        
        $errors = validateDefaultPreferences($prefs, 'test');
        $this->assertEmpty($errors, 'Valid preferences should return no errors');
    }

    /**
     * Test validateDefaultPreferences function - All valid option values
     */
    public function testValidateDefaultPreferences_AllValidOptions()
    {
        // Time format options
        $this->assertEmpty(validateDefaultPreferences(['time_format' => '12hr'], 'test'));
        $this->assertEmpty(validateDefaultPreferences(['time_format' => '24hr'], 'test'));
        
        // Temperature unit options
        $this->assertEmpty(validateDefaultPreferences(['temp_unit' => 'F'], 'test'));
        $this->assertEmpty(validateDefaultPreferences(['temp_unit' => 'C'], 'test'));
        
        // Distance unit options
        $this->assertEmpty(validateDefaultPreferences(['distance_unit' => 'ft'], 'test'));
        $this->assertEmpty(validateDefaultPreferences(['distance_unit' => 'm'], 'test'));
        
        // Barometer unit options
        $this->assertEmpty(validateDefaultPreferences(['baro_unit' => 'inHg'], 'test'));
        $this->assertEmpty(validateDefaultPreferences(['baro_unit' => 'hPa'], 'test'));
        $this->assertEmpty(validateDefaultPreferences(['baro_unit' => 'mmHg'], 'test'));
        
        // Wind speed unit options
        $this->assertEmpty(validateDefaultPreferences(['wind_speed_unit' => 'kts'], 'test'));
        $this->assertEmpty(validateDefaultPreferences(['wind_speed_unit' => 'mph'], 'test'));
        $this->assertEmpty(validateDefaultPreferences(['wind_speed_unit' => 'km/h'], 'test'));
    }

    /**
     * Test getDefaultPreferencesForAirport function - Merges correctly
     */
    public function testGetDefaultPreferencesForAirport_MergesCorrectly()
    {
        // This test requires a mock config, but we can at least verify
        // the function returns an array and handles missing config gracefully
        $result = getDefaultPreferencesForAirport('nonexistent');
        $this->assertIsArray($result, 'Should return an array even for nonexistent airport');
    }

    // =========================================================================
    // Client Version Management Settings Validation
    // =========================================================================

    /**
     * Test dead_man_switch_days validation - Valid values
     */
    public function testDeadManSwitchDays_Valid()
    {
        // Valid: 0 (disabled)
        $config = $this->createMinimalConfig();
        $config['config']['dead_man_switch_days'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'dead_man_switch_days = 0 should be valid');

        // Valid: positive integer
        $config['config']['dead_man_switch_days'] = 7;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'dead_man_switch_days = 7 should be valid');

        // Valid: large positive integer
        $config['config']['dead_man_switch_days'] = 365;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'dead_man_switch_days = 365 should be valid');
    }

    /**
     * Test dead_man_switch_days validation - Invalid values
     */
    public function testDeadManSwitchDays_Invalid()
    {
        // Invalid: negative
        $config = $this->createMinimalConfig();
        $config['config']['dead_man_switch_days'] = -1;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Negative dead_man_switch_days should be invalid');
        $this->assertStringContainsString('dead_man_switch_days', implode(' ', $result['errors']));

        // Invalid: string
        $config['config']['dead_man_switch_days'] = '7';
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'String dead_man_switch_days should be invalid');

        // Invalid: float
        $config['config']['dead_man_switch_days'] = 7.5;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Float dead_man_switch_days should be invalid');
    }

    /**
     * Test stuck_client_cleanup validation - Valid values
     */
    public function testStuckClientCleanup_Valid()
    {
        $config = $this->createMinimalConfig();
        
        // Valid: true
        $config['config']['stuck_client_cleanup'] = true;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'stuck_client_cleanup = true should be valid');

        // Valid: false
        $config['config']['stuck_client_cleanup'] = false;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'stuck_client_cleanup = false should be valid');
    }

    /**
     * Test stuck_client_cleanup validation - Invalid values
     */
    public function testStuckClientCleanup_Invalid()
    {
        $config = $this->createMinimalConfig();

        // Invalid: integer
        $config['config']['stuck_client_cleanup'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Integer stuck_client_cleanup should be invalid');
        $this->assertStringContainsString('stuck_client_cleanup', implode(' ', $result['errors']));

        // Invalid: string
        $config['config']['stuck_client_cleanup'] = 'false';
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'String stuck_client_cleanup should be invalid');
    }

    // =========================================================================
    // Worker Pool Settings Validation
    // =========================================================================

    /**
     * Test weather_worker_pool_size validation
     */
    public function testWeatherWorkerPoolSize_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['weather_worker_pool_size'] = 5;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'weather_worker_pool_size = 5 should be valid');

        $config['config']['weather_worker_pool_size'] = 1;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'weather_worker_pool_size = 1 should be valid');
    }

    public function testWeatherWorkerPoolSize_Invalid()
    {
        $config = $this->createMinimalConfig();
        
        // Invalid: zero
        $config['config']['weather_worker_pool_size'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'weather_worker_pool_size = 0 should be invalid');
        $this->assertStringContainsString('weather_worker_pool_size', implode(' ', $result['errors']));

        // Invalid: negative
        $config['config']['weather_worker_pool_size'] = -1;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Negative weather_worker_pool_size should be invalid');

        // Invalid: string
        $config['config']['weather_worker_pool_size'] = '5';
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'String weather_worker_pool_size should be invalid');
    }

    /**
     * Test webcam_worker_pool_size validation
     */
    public function testWebcamWorkerPoolSize_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['webcam_worker_pool_size'] = 5;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'webcam_worker_pool_size = 5 should be valid');
    }

    public function testWebcamWorkerPoolSize_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['webcam_worker_pool_size'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'webcam_worker_pool_size = 0 should be invalid');
        $this->assertStringContainsString('webcam_worker_pool_size', implode(' ', $result['errors']));
    }

    /**
     * Test worker_timeout_seconds validation
     */
    public function testWorkerTimeoutSeconds_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['worker_timeout_seconds'] = 90;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'worker_timeout_seconds = 90 should be valid');
    }

    public function testWorkerTimeoutSeconds_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['worker_timeout_seconds'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'worker_timeout_seconds = 0 should be invalid');
        $this->assertStringContainsString('worker_timeout_seconds', implode(' ', $result['errors']));
    }

    // =========================================================================
    // Scheduler Settings Validation
    // =========================================================================

    /**
     * Test minimum_refresh_seconds validation
     */
    public function testMinimumRefreshSeconds_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['minimum_refresh_seconds'] = 5;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'minimum_refresh_seconds = 5 should be valid');
    }

    public function testMinimumRefreshSeconds_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['minimum_refresh_seconds'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'minimum_refresh_seconds = 0 should be invalid');
        $this->assertStringContainsString('minimum_refresh_seconds', implode(' ', $result['errors']));
    }

    /**
     * Test scheduler_config_reload_seconds validation
     */
    public function testSchedulerConfigReloadSeconds_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['scheduler_config_reload_seconds'] = 60;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'scheduler_config_reload_seconds = 60 should be valid');
    }

    public function testSchedulerConfigReloadSeconds_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['scheduler_config_reload_seconds'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'scheduler_config_reload_seconds = 0 should be invalid');
        $this->assertStringContainsString('scheduler_config_reload_seconds', implode(' ', $result['errors']));
    }

    // =========================================================================
    // NOTAM Settings Validation
    // =========================================================================

    /**
     * Test notam_refresh_seconds validation
     */
    public function testNotamRefreshSeconds_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_refresh_seconds'] = 600;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'notam_refresh_seconds = 600 should be valid');

        $config['config']['notam_refresh_seconds'] = 60;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'notam_refresh_seconds = 60 (minimum) should be valid');
    }

    public function testNotamRefreshSeconds_Invalid()
    {
        $config = $this->createMinimalConfig();
        
        // Invalid: below minimum (60)
        $config['config']['notam_refresh_seconds'] = 30;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'notam_refresh_seconds = 30 should be invalid');
        $this->assertStringContainsString('notam_refresh_seconds', implode(' ', $result['errors']));

        // Invalid: zero
        $config['config']['notam_refresh_seconds'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'notam_refresh_seconds = 0 should be invalid');
    }

    /**
     * Test notam_cache_ttl_seconds validation
     */
    public function testNotamCacheTtlSeconds_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_cache_ttl_seconds'] = 3600;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'notam_cache_ttl_seconds = 3600 should be valid');
    }

    public function testNotamCacheTtlSeconds_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_cache_ttl_seconds'] = 30;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'notam_cache_ttl_seconds = 30 should be invalid');
        $this->assertStringContainsString('notam_cache_ttl_seconds', implode(' ', $result['errors']));
    }

    /**
     * Test notam_worker_pool_size validation
     */
    public function testNotamWorkerPoolSize_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_worker_pool_size'] = 1;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'notam_worker_pool_size = 1 should be valid');
    }

    public function testNotamWorkerPoolSize_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_worker_pool_size'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'notam_worker_pool_size = 0 should be invalid');
        $this->assertStringContainsString('notam_worker_pool_size', implode(' ', $result['errors']));
    }

    public function testNotamWorkerPoolSize_GreaterThanOne_WarnsButRemainsValid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_worker_pool_size'] = 3;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'notam_worker_pool_size = 3 should remain valid');
        $this->assertNotEmpty($result['warnings'] ?? []);
        $this->assertStringContainsString(
            'notam_worker_pool_size > 1',
            implode(' ', $result['warnings'])
        );
    }

    /**
     * Test notam_api_client_id validation
     */
    public function testNotamApiClientId_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_api_client_id'] = 'some-client-id-123';
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'String notam_api_client_id should be valid');

        // Empty string is valid (means not configured)
        $config['config']['notam_api_client_id'] = '';
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Empty notam_api_client_id should be valid');
    }

    public function testNotamApiClientId_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_api_client_id'] = 12345;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Integer notam_api_client_id should be invalid');
        $this->assertStringContainsString('notam_api_client_id', implode(' ', $result['errors']));
    }

    /**
     * Test notam_api_client_secret validation
     */
    public function testNotamApiClientSecret_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_api_client_secret'] = 'secret-key-xyz';
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'String notam_api_client_secret should be valid');
    }

    public function testNotamApiClientSecret_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['notam_api_client_secret'] = 12345;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Integer notam_api_client_secret should be invalid');
        $this->assertStringContainsString('notam_api_client_secret', implode(' ', $result['errors']));
    }

    /**
     * Test notam_api_base_url validation
     */
    public function testNotamApiBaseUrl_Valid()
    {
        $config = $this->createMinimalConfig();
        
        // Valid HTTPS URL
        $config['config']['notam_api_base_url'] = 'https://api.example.com';
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'HTTPS notam_api_base_url should be valid');

        // Valid HTTP URL (for dev environments)
        $config['config']['notam_api_base_url'] = 'http://localhost:8080';
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'HTTP notam_api_base_url should be valid');
    }

    public function testNotamApiBaseUrl_Invalid()
    {
        $config = $this->createMinimalConfig();

        // Invalid: no protocol
        $config['config']['notam_api_base_url'] = 'api.example.com';
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'notam_api_base_url without protocol should be invalid');
        $this->assertStringContainsString('notam_api_base_url', implode(' ', $result['errors']));

        // Invalid: ftp protocol
        $config['config']['notam_api_base_url'] = 'ftp://example.com';
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'FTP notam_api_base_url should be invalid');
    }

    // =========================================================================
    // Public API Settings Validation
    // =========================================================================

    /**
     * Test public_api section - Valid complete config
     */
    public function testPublicApi_ValidComplete()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'enabled' => true,
            'version' => '1',
            'rate_limits' => [
                'anonymous' => [
                    'requests_per_minute' => 20,
                    'requests_per_hour' => 200,
                    'requests_per_day' => 2000
                ],
                'partner' => [
                    'requests_per_minute' => 120,
                    'requests_per_hour' => 5000,
                    'requests_per_day' => 50000
                ]
            ],
            'bulk_max_airports' => 10,
            'weather_history_enabled' => true,
            'weather_history_retention_hours' => 24,
            'station_power_history_retention_hours' => 24,
            'attribution_text' => 'Data from AviationWX.org',
            'partner_keys' => [
                'ak_live_example1234567890abcd' => [
                    'name' => 'Example Partner',
                    'contact' => 'developer@example.com',
                    'enabled' => true,
                    'created' => '2024-01-01',
                    'notes' => 'Example partner API key'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid complete public_api config should pass: ' . implode(', ', $result['errors']));
    }

    /**
     * Test public_api.enabled validation
     */
    public function testPublicApiEnabled_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['enabled' => 'yes'];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'String public_api.enabled should be invalid');
        $this->assertStringContainsString('public_api.enabled', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.version validation
     */
    public function testPublicApiVersion_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['version' => 1];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Integer public_api.version should be invalid');
        $this->assertStringContainsString('public_api.version', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.bulk_max_airports validation
     */
    public function testPublicApiBulkMaxAirports_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['bulk_max_airports' => 0];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Zero bulk_max_airports should be invalid');
        $this->assertStringContainsString('bulk_max_airports', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.rate_limits validation
     */
    public function testPublicApiRateLimits_Invalid()
    {
        $config = $this->createMinimalConfig();
        
        // Invalid: rate_limits must be object
        $config['config']['public_api'] = ['rate_limits' => 'invalid'];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'String rate_limits should be invalid');
        $this->assertStringContainsString('rate_limits', implode(' ', $result['errors']));

        // Invalid: nested rate_limit value not positive
        $config['config']['public_api'] = [
            'rate_limits' => [
                'anonymous' => ['requests_per_minute' => 0]
            ]
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Zero requests_per_minute should be invalid');
        $this->assertStringContainsString('requests_per_minute', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.partner_keys validation - Invalid key format
     */
    public function testPublicApiPartnerKeys_InvalidKeyFormat()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'partner_keys' => [
                'invalid_key_format' => [
                    'name' => 'Test Partner'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Invalid partner key format should fail');
        $this->assertStringContainsString('ak_live_', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.partner_keys validation - Missing required name
     */
    public function testPublicApiPartnerKeys_MissingName()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'partner_keys' => [
                'ak_live_valid123' => [
                    'contact' => 'test@example.com'
                    // Missing 'name'
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Missing partner key name should fail');
        $this->assertStringContainsString('name', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.partner_keys validation - Valid test key prefix
     */
    public function testPublicApiPartnerKeys_ValidTestKey()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'partner_keys' => [
                'ak_test_devkey123' => [
                    'name' => 'Development Key',
                    'enabled' => false
                ]
            ]
        ];
        
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid ak_test_ key should pass: ' . implode(', ', $result['errors']));
    }

    /**
     * Test public_api.wind_rose_window_hours validation - Invalid (zero)
     */
    public function testPublicApiWindRoseWindowHours_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['wind_rose_window_hours' => 0];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Zero wind_rose_window_hours should be invalid');
        $this->assertStringContainsString('wind_rose_window_hours', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.wind_rose_window_hours validation - Valid
     */
    public function testPublicApiWindRoseWindowHours_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['wind_rose_window_hours' => 3];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid wind_rose_window_hours should pass: ' . implode(', ', $result['errors']));
    }

    /**
     * Test public_api.wind_rose_period_label validation - Invalid (non-string)
     */
    public function testPublicApiWindRosePeriodLabel_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['wind_rose_period_label' => 123];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Non-string wind_rose_period_label should be invalid');
        $this->assertStringContainsString('wind_rose_period_label', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.wind_rose_period_label validation - Valid
     */
    public function testPublicApiWindRosePeriodLabel_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['wind_rose_period_label' => 'last 3 hours'];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid wind_rose_period_label should pass: ' . implode(', ', $result['errors']));
    }

    /**
     * Test public_api.station_power_history_retention_hours validation - Invalid (zero)
     */
    public function testPublicApiStationPowerHistoryRetentionHours_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['station_power_history_retention_hours' => 0];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Zero station_power_history_retention_hours should be invalid');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));

        // Invalid: non-integer
        $config['config']['public_api'] = ['station_power_history_retention_hours' => '24'];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'String station_power_history_retention_hours should be invalid');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.station_power_history_retention_hours validation - Valid
     */
    public function testPublicApiStationPowerHistoryRetentionHours_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['station_power_history_retention_hours' => 48];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid station_power_history_retention_hours should pass: ' . implode(', ', $result['errors']));
    }

    /**
     * Runtime loading (the path loadConfig actually takes) also rejects a zero
     * or non-integer station_power_history_retention_hours, not just the
     * offline validator. A 0 would make the prune cutoff "now" and wipe the
     * whole ring on the next history write.
     */
    public function testPublicApiStationPowerHistoryRetentionHours_RuntimeValidation_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['station_power_history_retention_hours' => 0];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'Zero station_power_history_retention_hours should fail runtime validation');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));

        $config['config']['public_api'] = ['station_power_history_retention_hours' => '24'];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'String station_power_history_retention_hours should fail runtime validation');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));
    }

    /**
     * Runtime loading accepts a positive integer retention window
     */
    public function testPublicApiStationPowerHistoryRetentionHours_RuntimeValidation_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['station_power_history_retention_hours' => 48];
        $result = validateRuntimeConfigSchema($config);
        $this->assertStringNotContainsString(
            'station_power_history_retention_hours',
            implode(' ', $result['errors']),
            'Valid station_power_history_retention_hours should pass runtime validation: ' . implode(', ', $result['errors'])
        );
    }

    /**
     * An explicit null retention is rejected instead of treated as absent.
     * isset() let null slip through as "unset", and a null retention then hit
     * the ring writer as if it were a real value. array_key_exists makes the
     * type check catch it on both the offline and runtime paths. Omitting the
     * key entirely stays valid.
     */
    public function testPublicApiStationPowerHistoryRetentionHours_NullRejectedOmissionValid()
    {
        // Offline validator: explicit null is invalid
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['station_power_history_retention_hours' => null];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Null station_power_history_retention_hours should be invalid');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));

        // Runtime validator: explicit null is invalid
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'Null station_power_history_retention_hours should fail runtime validation');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));

        // Omission stays valid on both paths
        $config = $this->createMinimalConfig();
        $result = validateAirportsJsonStructure($config);
        $this->assertStringNotContainsString(
            'station_power_history_retention_hours',
            implode(' ', $result['errors']),
            'Omitted station_power_history_retention_hours should be valid offline: ' . implode(', ', $result['errors'])
        );

        $result = validateRuntimeConfigSchema($config);
        $this->assertStringNotContainsString(
            'station_power_history_retention_hours',
            implode(' ', $result['errors']),
            'Omitted station_power_history_retention_hours should pass runtime validation: ' . implode(', ', $result['errors'])
        );
    }

    /**
     * Retention above the provider's 48h stats fetch window is rejected on
     * both the offline and runtime paths. The worker re-fetches only 48h each
     * run, so a retention above the window leaves old ring buckets that are
     * never re-fetched: they keep their pre-resolution shape while newer
     * buckets carry resolved SOC, splitting the public series in two.
     */
    public function testPublicApiStationPowerHistoryRetentionHours_AboveFetchWindow_Invalid()
    {
        // Offline validator: one hour over the window, and the old 400h value
        // a large retention might have used, are both invalid.
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = ['station_power_history_retention_hours' => 49];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Retention 49h (above the 48h window) should be invalid');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));

        $config['config']['public_api'] = ['station_power_history_retention_hours' => 400];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Retention 400h should be invalid');

        // Runtime validator: same two values rejected.
        $config['config']['public_api'] = ['station_power_history_retention_hours' => 49];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'Retention 49h should fail runtime validation');
        $this->assertStringContainsString('station_power_history_retention_hours', implode(' ', $result['errors']));

        $config['config']['public_api'] = ['station_power_history_retention_hours' => 400];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'Retention 400h should fail runtime validation');

        // 48 (the window width itself) stays valid: the window is not narrowed,
        // and a retention equal to it still re-fetches every retained bucket.
        $config['config']['public_api'] = ['station_power_history_retention_hours' => 48];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Retention 48h (equal to the window) should stay valid: ' . implode(', ', $result['errors']));
    }

    /**
     * Test public_api.canonical_base_url validation - Valid HTTPS URL
     */
    public function testPublicApiCanonicalBaseUrl_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://api.example.com/v1',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Valid canonical_base_url should pass: ' . implode(', ', $result['errors']));
    }

    /**
     * Test public_api.canonical_base_url validation - Invalid (not a URL prefix)
     */
    public function testPublicApiCanonicalBaseUrl_InvalidScheme()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'ftp://example.com/v1',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'ftp canonical_base_url should be invalid');
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.canonical_base_url validation - Invalid (empty when set)
     */
    public function testPublicApiCanonicalBaseUrl_InvalidEmpty()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => '   ',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Whitespace-only canonical_base_url should be invalid');
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    /**
     * Test public_api.canonical_base_url validation - explicit null must fail (not silently ignored)
     */
    public function testPublicApiCanonicalBaseUrl_InvalidNull()
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => null,
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'Null canonical_base_url should be invalid');
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_ValidLocalhostWithPort(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'http://localhost:9080/v1',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(', ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_InvalidHostWithSpace(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://exa mple.com/v1',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_InvalidMissingHost(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_InvalidQuery(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://example.com/v1?tenant=a',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_InvalidFragment(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://example.com/v1#docs',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_InvalidUserinfo(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://user:pass@example.com/v1',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_ValidTrailingSlash(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://api.example.com/v1/',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode(', ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_InvalidMissingV1Path(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://example.com',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    public function testPublicApiCanonicalBaseUrl_InvalidNonV1Path(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['public_api'] = [
            'canonical_base_url' => 'https://example.com/api',
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('canonical_base_url', implode(' ', $result['errors']));
    }

    // =========================================================================
    // Existing Config Fields - Ensure Still Validated
    // =========================================================================

    /**
     * Test webcam_refresh_default validation
     */
    public function testWebcamRefreshDefault_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['webcam_refresh_default'] = 60;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'webcam_refresh_default = 60 should be valid');
    }

    public function testWebcamRefreshDefault_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['webcam_refresh_default'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'webcam_refresh_default = 0 should be invalid');
        $this->assertStringContainsString('webcam_refresh_default', implode(' ', $result['errors']));
    }

    /**
     * Test weather_refresh_default validation
     */
    public function testWeatherRefreshDefault_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['weather_refresh_default'] = 60;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'weather_refresh_default = 60 should be valid');
    }

    public function testWeatherRefreshDefault_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['weather_refresh_default'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'weather_refresh_default = 0 should be invalid');
        $this->assertStringContainsString('weather_refresh_default', implode(' ', $result['errors']));
    }

    /**
     * Test metar_refresh_seconds validation
     */
    public function testMetarRefreshSeconds_Valid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['metar_refresh_seconds'] = 60;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'metar_refresh_seconds = 60 should be valid');
    }

    public function testMetarRefreshSeconds_Invalid()
    {
        $config = $this->createMinimalConfig();
        $config['config']['metar_refresh_seconds'] = 30;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid'], 'metar_refresh_seconds = 30 should be invalid');
        $this->assertStringContainsString('metar_refresh_seconds', implode(' ', $result['errors']));
    }

    public function testStationPowerValidWithLimitedAvailability(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 12345,
                'access_token' => 'test_token_for_validation_only',
            ],
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
    }

    public function testStationPowerRequiresLimitedAvailability(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 1,
                'access_token' => 'x',
            ],
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('limited_availability', implode(' ', $result['errors']));
    }

    public function testStationPowerProviderMustBeVrm(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'other',
            'config' => [
                'installation_id' => 1,
                'access_token' => 'x',
            ],
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString("station_power.provider must be 'vrm'", implode(' ', $result['errors']));
    }

    public function testStationPowerVrmRequiresInstallationId(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'access_token' => 'x',
            ],
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('installation_id', implode(' ', $result['errors']));
    }

    // station_power credential validation with maintenance branching.
    // The runtime validator is the gate production loadConfig() uses, so a
    // bad block here means the airport never loads; maintenance downgrades
    // it to a warning so one bad airport cannot take down the whole config.

    public function testRuntimeSchemaRejectsBadStationPowerForLiveAirport(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 1,
                // access_token intentionally missing
            ],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'Bad station_power on a live airport must fail the load: ' . implode('; ', $result['errors']));
        $this->assertStringContainsString('access_token', implode(' ', $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testRuntimeSchemaWarnsOnBadStationPowerForMaintenanceAirport(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['maintenance'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 1,
                // access_token intentionally missing
            ],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertTrue($result['valid'], 'Maintenance airport with bad station_power must still load: ' . implode('; ', $result['errors']));
        $this->assertSame([], $result['errors']);
        $this->assertStringContainsString('access_token', implode(' ', $result['warnings']));
    }

    public function testRuntimeSchemaMaintenanceMustBeStrictlyTrue(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['maintenance'] = false;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 1,
                // access_token intentionally missing
            ],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'maintenance: false must not downgrade to a warning');
        $this->assertStringContainsString('access_token', implode(' ', $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testRuntimeSchemaAcceptsValidStationPowerBlock(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 12345,
                'access_token' => 'test_token_for_validation_only',
            ],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testOfflineStructureWarnsOnBadStationPowerForMaintenanceAirport(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['maintenance'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 1,
                // access_token intentionally missing
            ],
        ];
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], 'Offline validator must match production: maintenance airport must still validate: ' . implode('; ', $result['errors']));
        $this->assertSame([], $result['errors']);
        $this->assertStringContainsString('access_token', implode(' ', $result['warnings']));
    }

    public function testBothValidatorsAgreeOnStationPowerMessages(): void
    {
        // Drift guard: the same bad block must produce identical error text
        // from both validators, or CI and production will diverge.
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'other',
        ];
        $offline = validateAirportsJsonStructure($config);
        $runtime = validateRuntimeConfigSchema($config);
        $this->assertFalse($offline['valid']);
        $this->assertFalse($runtime['valid']);
        $this->assertSame($offline['errors'], $runtime['errors']);
    }

    // station_power.battery: optional battery physics for the SOC estimator.
    // Both the offline CI gate and the runtime loadConfig() gate route through
    // the same helper, so the two cannot drift on battery rules. Unknown keys
    // warn instead of failing: a typo silently disables the correction, and a
    // warning is the only signal that would ever surface it.

    private function stationPowerWithBattery($battery): array
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['limited_availability'] = true;
        $config['airports']['kspb']['station_power'] = [
            'provider' => 'vrm',
            'config' => [
                'installation_id' => 12345,
                'access_token' => 'test_token_for_validation_only',
            ],
            'battery' => $battery,
        ];
        return $config;
    }

    public function testStationPowerBatteryValidFullBlock(): void
    {
        $config = $this->stationPowerWithBattery([
            'chemistry' => 'lifepo4',
            'nominal_voltage' => 24,
            'capacity_ah' => 100,
        ]);
        $result = validateRuntimeConfigSchema($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testStationPowerBatteryValidLeadBlock(): void
    {
        $config = $this->stationPowerWithBattery([
            'chemistry' => 'lead',
            'nominal_voltage' => 12,
            'capacity_ah' => 200,
        ]);
        $result = validateRuntimeConfigSchema($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testStationPowerBatteryMustBeAnObject(): void
    {
        $config = $this->stationPowerWithBattery('lifepo4');
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('battery must be an object', implode(' ', $result['errors']));
    }

    public function testStationPowerBatteryChemistryMustBeLifepo4OrLead(): void
    {
        $config = $this->stationPowerWithBattery(['chemistry' => 'ternary']);
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('chemistry', implode(' ', $result['errors']));
    }

    public function testStationPowerBatteryChemistryMustBeString(): void
    {
        $config = $this->stationPowerWithBattery(['chemistry' => 42]);
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('chemistry', implode(' ', $result['errors']));
    }

    public function testStationPowerBatteryNominalVoltageMustBeMappedSize(): void
    {
        $config = $this->stationPowerWithBattery([
            'chemistry' => 'lifepo4',
            'nominal_voltage' => 26,
        ]);
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('nominal_voltage', implode(' ', $result['errors']));
    }

    public function testStationPowerBatteryNominalVoltageMustBeInteger(): void
    {
        // A quoted "24" is a config mistake, not a pack size. The estimator's
        // cell math wants an exact integer; is_numeric would let this through.
        $config = $this->stationPowerWithBattery([
            'chemistry' => 'lifepo4',
            'nominal_voltage' => '24',
        ]);
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('nominal_voltage', implode(' ', $result['errors']));
    }

    public function testStationPowerBatteryCapacityAhMustBePositiveNumeric(): void
    {
        // INF and NAN are in the list because is_numeric() accepts both and a
        // JSON overflow literal (1e400) decodes to INF with no JSON error, so
        // the guard has to reject non-finite explicitly.
        foreach ([0, -100, 'abc', INF, NAN] as $bad) {
            $config = $this->stationPowerWithBattery([
                'chemistry' => 'lifepo4',
                'capacity_ah' => $bad,
            ]);
            $result = validateRuntimeConfigSchema($config);
            $this->assertFalse($result['valid'], 'capacity_ah ' . var_export($bad, true) . ' must be invalid');
            $this->assertStringContainsString('capacity_ah', implode(' ', $result['errors']));
        }
    }

    public function testStationPowerBatteryPartialConfigsValid(): void
    {
        // Incomplete is not broken: SOC estimation needs chemistry +
        // nominal_voltage; the runtime recompute also needs capacity_ah. A
        // partial block is valid and the estimator degrades to what it can do.
        $socOnly = $this->stationPowerWithBattery([
            'chemistry' => 'lifepo4',
            'nominal_voltage' => 24,
        ]);
        $result = validateRuntimeConfigSchema($socOnly);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame([], $result['warnings']);

        $noChemistry = $this->stationPowerWithBattery([
            'nominal_voltage' => 24,
            'capacity_ah' => 100,
        ]);
        $result = validateRuntimeConfigSchema($noChemistry);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame([], $result['warnings']);
    }

    public function testStationPowerBatteryMustDeclareAtLeastOneKnownKey(): void
    {
        // An empty block, one whose only keys are null, or one whose only keys
        // are unknown declares nothing the estimator can use; that is a
        // mistake, not a passthrough.
        foreach ([[], ['chemistry' => null], ['chemistryy' => 'lead']] as $battery) {
            $config = $this->stationPowerWithBattery($battery);
            $result = validateRuntimeConfigSchema($config);
            $this->assertFalse($result['valid'], 'battery ' . json_encode($battery) . ' must be invalid');
            $this->assertStringContainsString('at least one', implode(' ', $result['errors']));
        }
    }

    public function testStationPowerBatteryUnknownKeyIsWarning(): void
    {
        // A typo'd key (chemistryy) silently disables the correction. The
        // warning surfaces it without failing the load, attributed to the
        // airport so a multi-airport config can tell which site carries it.
        $config = $this->stationPowerWithBattery([
            'chemistry' => 'lifepo4',
            'nominal_voltage' => 24,
            'capacity_ah' => 100,
            'chemistryy' => 'lead',
        ]);
        $result = validateRuntimeConfigSchema($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame([], $result['errors']);
        $this->assertStringContainsString(
            "Airport 'kspb' station_power.battery has unknown field 'chemistryy'. Allowed fields: chemistry, nominal_voltage, capacity_ah",
            implode(' ', $result['warnings'])
        );
    }

    public function testStationPowerBatteryUnknownKeyWarningNamesItsAirport(): void
    {
        // Two airports carrying the same typo'd key must produce two
        // distinguishable warnings. loadConfig() logs warnings as a flat list,
        // so an unattributed warning is unactionable.
        $config = $this->stationPowerWithBattery(['chemistry' => 'lifepo4', 'chemistryy' => 'lead']);
        $second = $config['airports']['kspb'];
        $second['name'] = 'Second Airport';
        $config['airports']['kdca'] = $second;
        $result = validateRuntimeConfigSchema($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertCount(2, $result['warnings']);
        $warnings = implode(' ', $result['warnings']);
        $this->assertStringContainsString("Airport 'kspb' station_power.battery", $warnings);
        $this->assertStringContainsString("Airport 'kdca' station_power.battery", $warnings);
    }

    public function testStationPowerBatteryMaintenanceDowngradesToWarning(): void
    {
        $config = $this->stationPowerWithBattery(['chemistry' => 'ternary']);
        $config['airports']['kspb']['maintenance'] = true;
        $result = validateRuntimeConfigSchema($config);
        $this->assertTrue($result['valid'], 'Maintenance airport with bad battery must still load: ' . implode('; ', $result['errors']));
        $this->assertSame([], $result['errors']);
        $this->assertStringContainsString('chemistry', implode(' ', $result['warnings']));
    }

    public function testBothValidatorsAgreeOnBatteryMessages(): void
    {
        $config = $this->stationPowerWithBattery(['chemistry' => 'ternary']);
        $offline = validateAirportsJsonStructure($config);
        $runtime = validateRuntimeConfigSchema($config);
        $this->assertFalse($offline['valid']);
        $this->assertFalse($runtime['valid']);
        $this->assertSame($offline['errors'], $runtime['errors']);
    }

    // Runtime schema webcam branch (issue #565): the load-time gate must agree
    // with the offline validator and the acquisition gate on aviationwx_api
    // entries. Federated cameras carry base_url, not name+url, and the type
    // belongs on the allow-list. The runtime branch used to reject every one
    // of them, so a well-formed federated config failed to load.
    //
    // Reading B (#565): an enabled federated camera must also carry a name,
    // because the airport page renders $cam['name'] for every webcam. A
    // name-less enabled entry fails both gates; a disabled placeholder stays
    // exempt.

    public function testRuntimeSchemaRejectsFederatedWebcamWithoutName(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            [
                'type' => 'aviationwx_api',
                'base_url' => 'https://weather.example.com',
            ],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse(
            $result['valid'],
            'An enabled aviationwx_api webcam without a name must fail the load'
        );
        $this->assertStringContainsString('name', implode('; ', $result['errors']));
    }

    public function testRuntimeSchemaRejectsFederatedWebcamWithMissingBaseUrl(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Federated runway cam',
                'type' => 'aviationwx_api',
            ],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'aviationwx_api without base_url must fail the load');
        $this->assertStringContainsString(
            'webcam index 0 missing required field (base_url)',
            implode('; ', $result['errors'])
        );
    }

    public function testRuntimeSchemaRejectsFederatedWebcamWithBlankOrNonStringBaseUrl(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            ['name' => 'Federated runway cam', 'type' => 'aviationwx_api', 'base_url' => '   '],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'Blank base_url must fail the load');
        $this->assertStringContainsString('base_url', implode('; ', $result['errors']));

        $config['airports']['kspb']['webcams'] = [
            ['name' => 'Federated runway cam', 'type' => 'aviationwx_api', 'base_url' => 12345],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'Non-string base_url must fail the load');
        $this->assertStringContainsString('base_url', implode('; ', $result['errors']));
    }

    public function testRuntimeSchemaPullWebcamContractUnchanged(): void
    {
        // Pull cameras still require name+url, and an unknown type is still
        // rejected. The aviationwx_api branch must not disturb either.
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            ['type' => 'mjpeg', 'name' => 'Runway cam'],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'A pull camera without url must still fail');
        $this->assertStringContainsString('missing required fields (name,url)', implode('; ', $result['errors']));

        $config['airports']['kspb']['webcams'] = [
            ['name' => 'Runway cam', 'type' => 'foobar', 'url' => 'https://example.com/cam.jpg'],
        ];
        $result = validateRuntimeConfigSchema($config);
        $this->assertFalse($result['valid'], 'An unknown webcam type must still fail');
        $this->assertStringContainsString("invalid type 'foobar'", implode('; ', $result['errors']));
    }

    public function testAllWebcamGatesAgreeOnFederatedWebcamVerdict(): void
    {
        // Drift guard: the runtime schema, the offline validator, and the
        // acquisition gate must agree on whether a federated camera is
        // configured (has a non-empty base_url). Issue #565 lived in exactly
        // this agreement gap: the offline validator and the gate accepted
        // federated entries while the runtime load gate rejected every one of
        // them. They deliberately differ on URL validity, which is the
        // offline validator's job alone; see
        // testRuntimeSchemaAllowsSchemelessBaseUrl.
        $webcam = [
            'name' => 'Federated runway cam',
            'type' => 'aviationwx_api',
            'base_url' => 'https://weather.example.com',
        ];

        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [$webcam];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'Runtime schema must accept a well-formed federated entry: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'Offline validator must accept a well-formed federated entry: ' . implode('; ', $offline['errors'])
        );
        $this->assertTrue(
            hasWebcamAcquisitionConfigured($webcam),
            'Acquisition gate must see a well-formed federated entry as configured'
        );

        // The same three gates must reject the same malformed entry.
        $config['airports']['kspb']['webcams'] = [['type' => 'aviationwx_api']];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($runtime['valid'], 'Runtime schema must reject a federated entry without base_url');
        $this->assertFalse($offline['valid'], 'Offline validator must reject a federated entry without base_url');
        $this->assertFalse(
            hasWebcamAcquisitionConfigured(['type' => 'aviationwx_api']),
            'Acquisition gate must not see a base_url-less entry as configured'
        );
    }

    /**
     * A scheme-less base_url is runtime-valid but offline-invalid by design.
     *
     * The runtime load gate is a minimum existence check: it confirms base_url
     * is set, a string, and non-empty. The offline validator enforces the full
     * URL contract and rejects a value without a scheme. The asymmetry is
     * intentional: a typo'd base_url loads, fails loudly at acquisition, and
     * degrades that one camera instead of taking the site down. Deploy-time
     * validation catches the typo before it ships.
     */
    public function testRuntimeSchemaAllowsSchemelessBaseUrl(): void
    {
        $webcam = [
            'name' => 'Federated runway cam',
            'type' => 'aviationwx_api',
            'base_url' => 'weather.example.com',
        ];

        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [$webcam];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'Runtime load gate is a minimum existence check and must accept a scheme-less base_url: ' . implode('; ', $runtime['errors'])
        );
        $this->assertFalse(
            $offline['valid'],
            'Offline validator enforces the full URL contract and must reject a scheme-less base_url'
        );
        $this->assertTrue(
            hasWebcamAcquisitionConfigured($webcam),
            'Acquisition gate only checks base_url is present, so it sees this as configured'
        );
    }

    /**
     * Config gates do not normalize type; the acquisition gate does.
     *
     * The runtime schema and offline validator match type exactly, so a
     * mistyped " AviationWX_API " is never silently corrected into a working
     * federated camera. Both gates reject the case-variant fixture, each
     * through its own unrecognized-type path: the runtime load gate falls
     * through to the pull contract (name+url required, and this fixture has
     * no url), while the offline validator routes it to the pull branch,
     * which does not know base_url. The acquisition gate normalizes with
     * strtolower(trim()) as a dispatch safety net, but it never runs for a
     * config that failed to load, so the leniency is unreachable in
     * production. The split is intentional and pinned here so neither gate
     * gets "fixed" the other way.
     */
    public function testConfigGatesRejectCaseVariantWebcamType(): void
    {
        $webcam = [
            'name' => 'Federated runway cam',
            'type' => ' AviationWX_API ',
            'base_url' => 'https://weather.example.com',
        ];

        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [$webcam];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse(
            $runtime['valid'],
            'Runtime schema does not normalize type: the case-variant fixture misroutes to the pull contract (no url) and must be rejected'
        );
        $this->assertFalse(
            $offline['valid'],
            'Offline validator does not normalize type and must reject a case-variant type'
        );
        $this->assertTrue(
            hasWebcamAcquisitionConfigured($webcam),
            'Acquisition gate normalizes type and still sees it as configured'
        );
    }

    /**
     * Reserved UI slots (enabled:false) must pass the runtime load gate.
     *
     * CONFIGURATION.md documents that acquisition fields (url, push_config,
     * base_url) are not required when enabled is false, and the offline
     * validator and scheduler already honor that. The runtime load gate used
     * to reject the placeholder, so loadConfig() returned null and one
     * reserved slot took down the config for every airport (the #565 blast
     * radius). All three gates must agree: the slot is valid config and the
     * scheduler correctly skips it.
     */
    public function testRuntimeSchemaAcceptsDisabledFederatedWebcamPlaceholder(): void
    {
        $webcam = [
            'name' => 'Reserved camera slot',
            'type' => 'aviationwx_api',
            'enabled' => false,
        ];

        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [$webcam];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'A disabled placeholder must pass the runtime load gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'Offline validator must accept a disabled placeholder: ' . implode('; ', $offline['errors'])
        );
        $this->assertFalse(
            hasWebcamAcquisitionConfigured($webcam),
            'Acquisition gate must not schedule a disabled placeholder'
        );
    }

    /**
     * A disabled push placeholder must pass the runtime load gate.
     *
     * CONFIGURATION.md documents that push_config is not required when
     * enabled is false. The runtime load gate used to run
     * validatePushWebcamConfig() before honoring the enabled:false skip, so
     * a reserved push slot with no push_config failed the load and took down
     * config for every airport (the #565 blast radius, push variant). All
     * three gates must agree: the slot is valid config and the scheduler
     * correctly skips it.
     */
    public function testRuntimeSchemaAcceptsDisabledPushWebcamPlaceholder(): void
    {
        $webcam = [
            'name' => 'Reserved push slot',
            'type' => 'push',
            'enabled' => false,
        ];

        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [$webcam];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'A disabled push placeholder must pass the runtime load gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'Offline validator must accept a disabled push placeholder: ' . implode('; ', $offline['errors'])
        );
        $this->assertFalse(
            hasWebcamAcquisitionConfigured($webcam),
            'Acquisition gate must not schedule a disabled push placeholder'
        );
    }

    /**
     * A disabled slot with an unrecognized type must pass the runtime load gate.
     *
     * enabled:false exempts the slot from acquisition validation, which
     * includes the type allow-list and the rtsp_transport check, not just the
     * base_url / name+url existence check. The offline validator's disabled
     * branch checks field vocabulary only and never runs the type allow-list,
     * so the runtime gate has to match or a reserved slot with a placeholder
     * type fails the load. The skip is keyed on enabled === false, so
     * re-enabling the slot re-validates on the next loadConfig.
     */
    public function testRuntimeSchemaAcceptsDisabledWebcamWithUnknownType(): void
    {
        $webcam = [
            'name' => 'Reserved camera slot',
            'type' => 'foobar',
            'enabled' => false,
        ];

        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [$webcam];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'A disabled slot with an unknown type must pass the runtime load gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'Offline validator must accept a disabled slot with an unknown type: ' . implode('; ', $offline['errors'])
        );
        $this->assertFalse(
            hasWebcamAcquisitionConfigured($webcam),
            'Acquisition gate must not schedule a disabled slot'
        );

        // Safety net: re-enabling the slot re-validates. A pull-shaped entry
        // with the same unknown type fails on the type allow-list once
        // enabled, so the skip never outlives the placeholder.
        $config['airports']['kspb']['webcams'] = [[
            'name' => 'Runway cam',
            'type' => 'foobar',
            'url' => 'https://example.com/cam.jpg',
            'enabled' => true,
        ]];
        $runtime = validateRuntimeConfigSchema($config);
        $this->assertFalse(
            $runtime['valid'],
            'Re-enabling a slot with an unknown type must fail the type allow-list again'
        );
        $this->assertStringContainsString("invalid type 'foobar'", implode('; ', $runtime['errors']));
    }

    /**
     * Both gates must route a push_config entry to the push pipeline even
     * when type is omitted. Drift A: the offline validator keyed routing on
     * type === 'push', so a push camera without a type fell into the pull
     * branch and failed on a missing url. The runtime gate already treats
     * push_config as the routing signal, and production agrees: push cameras
     * are driven by push_config, not by the type string.
     */
    public function testPushRoutingParityWhenTypeOmitted(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Ramp push cam',
                'push_config' => [
                    'username' => 'aB3xK9mP2qR7vN',
                    'password' => 'mK8pL3nQ6rT9vW',
                ],
            ],
        ];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'A push_config entry without type must pass the runtime gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'A push_config entry without type must route to the push branch offline: ' . implode(' ', $offline['errors'])
        );
    }

    /**
     * allowed_extensions is optional in push_config. Drift B: the offline
     * validator listed it among the required push_config fields, so a push
     * camera that inherited the master extension list still failed offline.
     * The shared push validator treats it as optional and production fills in
     * the default, so both gates must agree it is optional.
     */
    public function testPushAllowedExtensionsOptionalParity(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Ramp push cam',
                'type' => 'push',
                'push_config' => [
                    'username' => 'aB3xK9mP2qR7vN',
                    'password' => 'mK8pL3nQ6rT9vW',
                ],
            ],
        ];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'A push_config without allowed_extensions must pass the runtime gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'allowed_extensions must be optional offline too: ' . implode(' ', $offline['errors'])
        );
    }

    /**
     * Both gates must reject an unknown webcam type. Drift C: the runtime
     * gate enforces the six-value allow-list, but the offline validator had
     * none, so a typo'd type that still carried a url passed offline and only
     * failed at acquisition. Production auto-detects only a missing type; an
     * explicit wrong type is a config error. Both gates reject it.
     */
    public function testUnknownWebcamTypeRejectedByBothGates(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Runway cam',
                'type' => 'foobar',
                'url' => 'https://example.com/cam.jpg',
            ],
        ];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($runtime['valid'], 'An unknown type must fail the runtime gate');
        $this->assertStringContainsString("invalid type 'foobar'", implode('; ', $runtime['errors']));
        $this->assertFalse($offline['valid'], 'An unknown type must fail the offline gate too');
        $this->assertStringContainsString('foobar', implode(' ', $offline['errors']));
    }

    /**
     * rtsp_transport is optional in production and value-checked when
     * present. Drift D: the offline validator required the key, but
     * webcam-acquisition.php defaults it to tcp when absent and the runtime
     * gate treats it as optional. A missing transport must pass both gates; a
     * value outside tcp/udp must fail both.
     */
    public function testRtspTransportOptionalAndValueCheckedParity(): void
    {
        $config = $this->createMinimalConfig();

        // Missing transport: production defaults to tcp, so this is valid.
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'RTSP cam',
                'type' => 'rtsp',
                'url' => 'rtsp://camera.example.com:554/stream',
            ],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'An rtsp camera without rtsp_transport must pass the runtime gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'rtsp_transport must be optional offline too: ' . implode(' ', $offline['errors'])
        );

        // Present but not tcp/udp: both gates reject it.
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'RTSP cam',
                'type' => 'rtsp',
                'url' => 'rtsp://camera.example.com:554/stream',
                'rtsp_transport' => 'sctp',
            ],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($runtime['valid'], 'An invalid rtsp_transport must fail the runtime gate');
        $this->assertFalse($offline['valid'], 'An invalid rtsp_transport must fail the offline gate too');

        // Case-insensitive: TCP is accepted, matching the lowercase value.
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'RTSP cam',
                'type' => 'rtsp',
                'url' => 'rtsp://camera.example.com:554/stream',
                'rtsp_transport' => 'TCP',
            ],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'An uppercase rtsp_transport must pass the runtime gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'An uppercase rtsp_transport must pass the offline gate too: ' . implode(' ', $offline['errors'])
        );

        // Non-string transport: rejected cleanly by both gates, never a fatal.
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'RTSP cam',
                'type' => 'rtsp',
                'url' => 'rtsp://camera.example.com:554/stream',
                'rtsp_transport' => ['tcp'],
            ],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($runtime['valid'], 'A non-string rtsp_transport must fail the runtime gate');
        $this->assertFalse($offline['valid'], 'A non-string rtsp_transport must fail the offline gate too');
    }

    /**
     * Reading B (#565): an enabled federated camera must carry a name
     * alongside base_url. The airport page renders $cam['name'] for every
     * webcam, so a name-less entry renders as a blank heading. Both gates
     * enforce it through the shared helper.
     */
    public function testEnabledFederatedWebcamRequiresNameBothGates(): void
    {
        $config = $this->createMinimalConfig();

        // Enabled, base_url present, no name: both gates reject.
        $config['airports']['kspb']['webcams'] = [
            [
                'type' => 'aviationwx_api',
                'base_url' => 'https://weather.example.com',
            ],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse(
            $runtime['valid'],
            'An enabled federated camera without a name must fail the runtime gate'
        );
        $this->assertFalse(
            $offline['valid'],
            'An enabled federated camera without a name must fail the offline gate too'
        );

        // With a name: both gates accept.
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Federated runway cam',
                'type' => 'aviationwx_api',
                'base_url' => 'https://weather.example.com',
            ],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'A named federated camera must pass the runtime gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'A named federated camera must pass the offline gate: ' . implode(' ', $offline['errors'])
        );
    }

    /**
     * A disabled federated placeholder is exempt from the Reading B name
     * requirement. It carries neither name nor base_url and still passes both
     * gates, because enabled:false means the slot is not acquiring.
     */
    public function testDisabledFederatedPlaceholderExemptFromNameRequirement(): void
    {
        $webcam = [
            'type' => 'aviationwx_api',
            'enabled' => false,
        ];

        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [$webcam];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'A disabled placeholder without a name must pass the runtime gate: ' . implode('; ', $runtime['errors'])
        );
        $this->assertTrue(
            $offline['valid'],
            'A disabled placeholder without a name must pass the offline gate: ' . implode(' ', $offline['errors'])
        );
        $this->assertFalse(
            hasWebcamAcquisitionConfigured($webcam),
            'Acquisition gate must not schedule a disabled placeholder'
        );
    }

    /**
     * E11 pin: a federated camera with a stray url is runtime-valid but
     * offline-invalid, by design. The runtime load gate is a minimum
     * existence check and ignores unknown fields; the offline validator
     * enforces the full field vocabulary and rejects url on an
     * aviationwx_api entry. The asymmetry is intentional: a stray field loads
     * and degrades that one camera, and deploy-time validation catches it
     * before it ships.
     */
    public function testFederatedWebcamWithStrayUrlIsRuntimeValidOfflineInvalid(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Federated runway cam',
                'type' => 'aviationwx_api',
                'base_url' => 'https://weather.example.com',
                'url' => 'https://example.com/cam.jpg',
            ],
        ];

        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertTrue(
            $runtime['valid'],
            'The runtime load gate ignores unknown fields: ' . implode('; ', $runtime['errors'])
        );
        $this->assertFalse(
            $offline['valid'],
            'The offline validator enforces the field vocabulary and must reject a stray url'
        );
        $this->assertStringContainsString('url', implode(' ', $offline['errors']));
    }

    /**
     * The reserved-slot skip must not outlive the placeholder. A disabled
     * push slot passes both gates, but re-enabling it re-runs push_config
     * validation, so a slot missing a password fails again on both gates.
     */
    public function testDisabledPushPlaceholderReenablesToPushValidation(): void
    {
        $config = $this->createMinimalConfig();

        $config['airports']['kspb']['webcams'] = [
            ['name' => 'Reserved push slot', 'type' => 'push', 'enabled' => false],
        ];
        $this->assertTrue(
            validateRuntimeConfigSchema($config)['valid'],
            'A disabled push placeholder must pass the runtime gate'
        );
        $this->assertTrue(
            validateAirportsJsonStructure($config)['valid'],
            'A disabled push placeholder must pass the offline gate'
        );

        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Ramp push cam',
                'type' => 'push',
                'enabled' => true,
                'push_config' => [
                    'username' => 'aB3xK9mP2qR7vN',
                    'password' => 'mK8pL3nQ6rT9vW',
                    'allowed_extensions' => ['jpg', 'jpeg'],
                ],
            ],
        ];
        $this->assertTrue(
            validateRuntimeConfigSchema($config)['valid'],
            'A re-enabled push slot with valid credentials must pass the runtime gate'
        );
        $this->assertTrue(
            validateAirportsJsonStructure($config)['valid'],
            'A re-enabled push slot with valid credentials must pass the offline gate'
        );

        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Ramp push cam',
                'type' => 'push',
                'enabled' => true,
                'push_config' => ['username' => 'aB3xK9mP2qR7vN'],
            ],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($runtime['valid'], 'Re-enabling a push slot must re-validate push_config');
        $this->assertStringContainsString('password', implode('; ', $runtime['errors']));
        $this->assertFalse($offline['valid'], 'Re-enabling a push slot must re-validate offline');
        $this->assertStringContainsString('password', implode(' ', $offline['errors']));
    }

    /**
     * The reserved-slot skip must not outlive the placeholder. A disabled
     * federated slot passes both gates even with neither name nor base_url,
     * but re-enabling it re-runs the federated contract, so a slot missing
     * base_url or a name fails again on both gates.
     */
    public function testDisabledFederatedPlaceholderReenablesToFedValidation(): void
    {
        $config = $this->createMinimalConfig();

        $config['airports']['kspb']['webcams'] = [
            ['name' => 'Reserved camera slot', 'type' => 'aviationwx_api', 'enabled' => false],
        ];
        $this->assertTrue(
            validateRuntimeConfigSchema($config)['valid'],
            'A disabled federated placeholder must pass the runtime gate'
        );
        $this->assertTrue(
            validateAirportsJsonStructure($config)['valid'],
            'A disabled federated placeholder must pass the offline gate'
        );

        $config['airports']['kspb']['webcams'] = [
            [
                'name' => 'Federated runway cam',
                'type' => 'aviationwx_api',
                'enabled' => true,
                'base_url' => 'https://weather.example.com',
            ],
        ];
        $this->assertTrue(
            validateRuntimeConfigSchema($config)['valid'],
            'A re-enabled federated slot with name and base_url must pass the runtime gate'
        );
        $this->assertTrue(
            validateAirportsJsonStructure($config)['valid'],
            'A re-enabled federated slot with name and base_url must pass the offline gate'
        );

        // Missing base_url fails both gates again.
        $config['airports']['kspb']['webcams'] = [
            ['name' => 'Federated cam', 'type' => 'aviationwx_api', 'enabled' => true],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($runtime['valid'], 'Re-enabling a federated slot must re-validate base_url');
        $this->assertStringContainsString('base_url', implode('; ', $runtime['errors']));
        $this->assertFalse($offline['valid'], 'Re-enabling a federated slot must re-validate offline');
        $this->assertStringContainsString('base_url', implode(' ', $offline['errors']));

        // Reading B: base_url present but no name fails both gates.
        $config['airports']['kspb']['webcams'] = [
            ['type' => 'aviationwx_api', 'enabled' => true, 'base_url' => 'https://weather.example.com'],
        ];
        $runtime = validateRuntimeConfigSchema($config);
        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($runtime['valid'], 'Re-enabling a federated slot must require a name');
        $this->assertStringContainsString('name', implode('; ', $runtime['errors']));
        $this->assertFalse($offline['valid'], 'Re-enabling a federated slot must require a name offline');
        $this->assertStringContainsString('name', implode(' ', $offline['errors']));
    }

    /**
     * A webcams entry that is a string, int, float, bool, or null is valid
     * JSON but a malformed camera. Both gates must report it as a validation
     * error, never fatal: the shared predicates type their argument as
     * array, so an unguarded entry throws a TypeError inside loadConfig().
     * The username pass runs unconditionally and must skip what it cannot
     * scan.
     */
    public function testNonArrayWebcamEntryFailsBothGatesWithoutFatal(): void
    {
        $shapes = [
            'string' => 'just-a-string',
            'int' => 42,
            'float' => 1.5,
            'bool' => true,
            'null' => null,
        ];

        foreach ($shapes as $label => $entry) {
            $config = $this->createMinimalConfig();
            $config['airports']['kspb']['webcams'] = [$entry];

            $runtime = validateRuntimeConfigSchema($config);
            $this->assertFalse($runtime['valid'], "A {$label} webcam entry must fail the runtime gate");
            $this->assertStringContainsString('must be an object', implode('; ', $runtime['errors']));

            $offline = validateAirportsJsonStructure($config);
            $this->assertFalse($offline['valid'], "A {$label} webcam entry must fail the offline gate");
            $this->assertStringContainsString('must be an object', implode(' ', $offline['errors']));

            $usernames = validateUniquePushUsernames($config);
            $this->assertTrue($usernames['valid'], "A {$label} webcam entry must not crash the username pass");
        }
    }

    /**
     * The type allow-list compares strictly. Loose in_array() let
     * true == 'mjpeg' pass in PHP 8, so a boolean type sailed through both
     * gates with no error.
     */
    public function testBooleanWebcamTypeFailsBothGates(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['webcams'] = [
            ['name' => 'Bad type cam', 'url' => 'https://example.com/cam.jpg', 'type' => true],
        ];

        $runtime = validateRuntimeConfigSchema($config);
        $this->assertFalse($runtime['valid'], 'A boolean webcam type must fail the runtime gate');
        $this->assertStringContainsString('invalid type', implode('; ', $runtime['errors']));

        $offline = validateAirportsJsonStructure($config);
        $this->assertFalse($offline['valid'], 'A boolean webcam type must fail the offline gate');
        $this->assertStringContainsString('invalid type', implode(' ', $offline['errors']));
    }

    /**
     * Test station_power_worker_pool_size validation (global config)
     */
    public function testStationPowerWorkerPoolSize_Valid(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['station_power_worker_pool_size'] = 2;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
    }

    public function testStationPowerWorkerPoolSize_Invalid(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['station_power_worker_pool_size'] = 0;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('station_power_worker_pool_size', implode(' ', $result['errors']));
    }

    public function testStationPowerRefreshSeconds_GlobalValid(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['station_power_refresh_seconds'] = 900;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
    }

    public function testStationPowerRefreshSeconds_GlobalInvalid(): void
    {
        $config = $this->createMinimalConfig();
        $config['config']['station_power_refresh_seconds'] = 10;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('station_power_refresh_seconds', implode(' ', $result['errors']));
    }

    public function testStationPowerRefreshSeconds_AirportValid(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['station_power_refresh_seconds'] = 120;
        $result = validateAirportsJsonStructure($config);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
    }

    public function testStationPowerRefreshSeconds_AirportInvalid(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['station_power_refresh_seconds'] = 30;
        $result = validateAirportsJsonStructure($config);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('station_power_refresh_seconds', implode(' ', $result['errors']));
    }

    public function testGetStationPowerRefreshSeconds_UsesAirportOverride(): void
    {
        $airport = ['station_power_refresh_seconds' => 600];
        $this->assertSame(600, getStationPowerRefreshSeconds($airport));
    }

    public function testGetStationPowerRefreshSeconds_FallsBackWhenAirportValueTooSmall(): void
    {
        $airport = ['station_power_refresh_seconds' => 30];
        $sec = getStationPowerRefreshSeconds($airport);
        $this->assertGreaterThanOrEqual(60, $sec);
    }

    public function testValidateAirportsJsonStructure_AcceptsOurAirportsIdentFields(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['45ranch'] = [
            'name' => '45 Ranch Airport',
            'lat' => 42.17,
            'lon' => -116.87,
            'access_type' => 'public',
            'tower_status' => 'non_towered',
            'ourairports_ident' => 'US-4027',
            'ourairports_id' => 344311,
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertTrue($result['valid'], implode(' ', $result['errors']));
    }

    public function testValidateAirportsJsonStructure_RejectsInvalidOurAirportsIdent(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['bad'] = [
            'name' => 'Bad Strip',
            'lat' => 42.0,
            'lon' => -116.0,
            'access_type' => 'public',
            'tower_status' => 'non_towered',
            'ourairports_ident' => 'not valid',
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('ourairports_ident', implode(' ', $result['errors']));
    }

    public function testValidateAirportsJsonStructure_RejectsEmptyOurAirportsIdent(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['bad'] = [
            'name' => 'Bad Strip',
            'lat' => 42.0,
            'lon' => -116.0,
            'access_type' => 'public',
            'tower_status' => 'non_towered',
            'ourairports_ident' => '',
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('ourairports_ident must not be empty', implode(' ', $result['errors']));
    }

    public function testValidateAirportsJsonStructure_RejectsBooleanOurAirportsId(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['bad'] = [
            'name' => 'Bad Strip',
            'lat' => 42.0,
            'lon' => -116.0,
            'access_type' => 'public',
            'tower_status' => 'non_towered',
            'ourairports_ident' => 'US-4027',
            'ourairports_id' => true,
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('ourairports_id must be a positive integer', implode(' ', $result['errors']));
    }

    public function testValidateAirportsJsonStructure_RejectsOurAirportsIdWithoutIdent(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['bad'] = [
            'name' => 'Bad Strip',
            'lat' => 42.0,
            'lon' => -116.0,
            'access_type' => 'public',
            'tower_status' => 'non_towered',
            'ourairports_id' => 344311,
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('ourairports_id requires ourairports_ident', implode(' ', $result['errors']));
    }

    public function testRunwayEndsRequiresRunwayLengthFt(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '09'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('runway_ends requires runway_length_ft', implode(' ', $result['errors']));
    }

    public function testRunwayEndsAcceptsValidPrivateStripShape(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_surface'] = 'TURF';
        $config['airports']['kspb']['runway_ends'] = [
            [
                'end_id' => '17',
                'tkof_dist_avbl' => 2600,
                'obstruction' => ['hgt_ft' => 200, 'dist_ft' => 2500, 'slope' => 20],
            ],
            ['end_id' => '35'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertTrue($result['valid'], implode(' ', $result['errors']));
    }

    public function testRunwayEndsRejectsDuplicateEndId(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '17'],
            ['end_id' => '17'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString("duplicates end_id '17'", implode(' ', $result['errors']));
    }

    public function testRunwaySurfaceWithoutLengthFtEmitsWarning(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_surface'] = 'TURF';

        $result = validateAirportsJsonStructure($config);

        $this->assertTrue($result['valid'], implode(' ', $result['errors']));
        $this->assertStringContainsString(
            "runway_surface is set without runway_length_ft",
            implode(' ', $result['warnings'])
        );
    }

    public function testRunwayEndsWithInvalidLengthFtDoesNotEmitRequiresError(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = -1;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '09'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $errors = implode(' ', $result['errors']);
        $this->assertStringContainsString('runway_length_ft must be greater than zero', $errors);
        $this->assertStringNotContainsString('runway_ends requires runway_length_ft', $errors);
    }

    public function testRunwayEndsRejectsDisplacedThresholdNotLessThanLength(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '09', 'displaced_thr_len' => 2700],
            ['end_id' => '27'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('displaced_thr_len must be less than runway_length_ft', implode(' ', $result['errors']));
    }

    public function testRunwayEndsRejectsEquivalentEndIdSpellings(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '9'],
            ['end_id' => '09'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString("duplicates end_id '09'", implode(' ', $result['errors']));
    }

    public function testRunwayEndsRejectsPartialObstructionBlock(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            [
                'end_id' => '17',
                'obstruction' => ['hgt_ft' => 200],
            ],
            ['end_id' => '35'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('must both be set when either is provided', implode(' ', $result['errors']));
    }

    public function testRunwayEndsRejectsMoreThanTwoEntries(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '09'],
            ['end_id' => '18'],
            ['end_id' => '27'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('must contain at most two entries', implode(' ', $result['errors']));
    }

    public function testRunwayEndsRejectsSingleBareEnd(): void
    {
        // #465: one end without obstruction data is still an incomplete
        // description. The fused path replaces the lower source's ends with
        // the config's, so a one-end override would silently drop the other
        // end from the display.
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '17'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('must define both ends', implode(' ', $result['errors']));
    }

    public function testRunwayEndsObstructionRequiresTwoEnds(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            [
                'end_id' => '17',
                'obstruction' => ['hgt_ft' => 200, 'dist_ft' => 2500],
            ],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('obstruction requires two ends', implode(' ', $result['errors']));
    }

    public function testRunwayEndsRejectsNonReciprocalPair(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '09'],
            ['end_id' => '18'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('must be reciprocal runway ends', implode(' ', $result['errors']));
    }

    public function testRunwayEndsRejectsInvalidEndId(): void
    {
        $config = $this->createMinimalConfig();
        $config['airports']['kspb']['runway_length_ft'] = 2700;
        $config['airports']['kspb']['runway_ends'] = [
            ['end_id' => '99'],
        ];

        $result = validateAirportsJsonStructure($config);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString("invalid end_id '99'", implode(' ', $result['errors']));
    }

    // =========================================================================
    // Helper Methods
    // =========================================================================

    /**
     * Create a minimal valid config for testing
     */
    private function createMinimalConfig(): array
    {
        return [
            'config' => [
                'default_timezone' => 'UTC',
                'base_domain' => 'aviationwx.org'
            ],
            'airports' => [
                'kspb' => [
                    'name' => 'Test Airport',
                    'lat' => 45.0,
                    'lon' => -122.0,
                    'access_type' => 'public',
                    'tower_status' => 'non_towered'
                ]
            ]
        ];
    }
}

