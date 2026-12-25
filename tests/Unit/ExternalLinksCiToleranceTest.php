<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Integration/ExternalLinksTest.php';

/**
 * Pins the CI tolerance policy of ExternalLinksTest (#539). Two decision
 * helpers are covered: isTransientInCi(), which tolerates 5xx, 429, and 403
 * when CI is set and fails every other status >= 400, and apexIsDownFromProbe(),
 * the AirNav preflight that skips the per-airport link checks when airnav.com
 * itself is unreachable. Nothing is tolerated locally. Backstory: the
 * ExternalLinksTest class docblock.
 *
 * These exercise the decision helpers directly, so the policy is pinned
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

    /**
     * @return array<string, array{int, string|null, string|null, bool}>
     */
    public static function apexDownProvider(): array
    {
        return [
            // CI unset: strict, never auto-skip, even on a transient status.
            '503 is not a skip locally' => [503, null, null, false],
            'connection error is not a skip locally' => [0, 'Could not resolve host', null, false],
            'empty CI counts as unset' => [503, null, '', false],
            // CI set: a transient status or a failed connect means the apex is
            // down, so the per-airport checks are skipped as a site outage.
            'connection error is down in CI' => [0, 'Could not resolve host', '1', true],
            'zero code is down in CI' => [0, null, '1', true],
            '503 is down in CI' => [503, null, '1', true],
            '599 is down in CI' => [599, null, '1', true],
            '429 is down in CI' => [429, null, '1', true],
            '403 is down in CI' => [403, null, '1', true],
            '302 with a redirect error is down in CI' => [302, 'Maximum (5) redirects followed', '1', true],
            // CI set: a healthy apex means evaluate the links as usual, and a
            // non-transient 4xx is the broken-link signal, not an outage.
            '200 is up in CI' => [200, null, '1', false],
            'empty curl error does not force a skip' => [200, '', '1', false],
            '301 is up in CI' => [301, null, '1', false],
            '404 is up in CI' => [404, null, '1', false],
            '400 is up in CI' => [400, null, '1', false],
        ];
    }

    #[DataProvider('apexDownProvider')]
    public function testApexIsDownFromProbe_StatusAndCiSetting_ReturnsExpectedDown(
        int $httpCode,
        string|null $curlError,
        string|null $ciValue,
        bool $expected
    ): void {
        if ($ciValue === null) {
            putenv('CI');
        } else {
            putenv('CI=' . $ciValue);
        }

        $test = (new ReflectionClass(ExternalLinksTest::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ExternalLinksTest::class, 'apexIsDownFromProbe');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($test, $httpCode, $curlError));
    }
}