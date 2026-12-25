<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Integration/ExternalLinksTest.php';

/**
 * Pins the CI tolerance policy of ExternalLinksTest::isTransientInCi()
 * (#539): 5xx, 429, and 403 are tolerated when CI is set; every other
 * status >= 400 fails; nothing is tolerated locally. Backstory: the
 * ExternalLinksTest class docblock.
 *
 * This exercises the decision helper directly, so the policy is pinned
 * without network access. The weekly live-site link check is the durable
 * signal for a genuinely dead link.
 */
final class ExternalLinksCiToleranceTest extends TestCase
{
    private string|false $savedCi = false;

    protected function setUp(): void
    {
        $this->savedCi = getenv('CI');
    }

    protected function tearDown(): void
    {
        if ($this->savedCi === false) {
            putenv('CI');
        } else {
            putenv('CI=' . $this->savedCi);
        }
    }

    /**
     * @return array<string, array{int, string|null, bool}>
     */
    public static function transientStatusProvider(): array
    {
        return [
            '500 tolerated in CI' => [500, '1', true],
            '501 tolerated in CI' => [501, '1', true],
            '502 tolerated in CI' => [502, '1', true],
            '503 tolerated in CI' => [503, '1', true],
            '504 tolerated in CI' => [504, '1', true],
            '599 tolerated in CI' => [599, '1', true],
            '429 tolerated in CI' => [429, '1', true],
            '403 tolerated in CI' => [403, '1', true],
            '400 fails in CI' => [400, '1', false],
            '401 fails in CI' => [401, '1', false],
            '404 fails in CI' => [404, '1', false],
            '410 fails in CI' => [410, '1', false],
            '418 fails in CI' => [418, '1', false],
            '451 fails in CI' => [451, '1', false],
            '499 fails in CI' => [499, '1', false],
            '503 fails locally' => [503, null, false],
            '429 fails locally' => [429, null, false],
            '403 fails locally' => [403, null, false],
            '404 fails locally' => [404, null, false],
            'empty CI counts as unset' => [503, '', false],
        ];
    }

    #[DataProvider('transientStatusProvider')]
    public function testIsTransientInCi_StatusAndCiSetting_ReturnsExpectedTolerance(
        int $httpCode,
        string|null $ciValue,
        bool $expected
    ): void {
        if ($ciValue === null) {
            putenv('CI');
        } else {
            putenv('CI=' . $ciValue);
        }

        $test = (new ReflectionClass(ExternalLinksTest::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ExternalLinksTest::class, 'isTransientInCi');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($test, $httpCode));
    }
}