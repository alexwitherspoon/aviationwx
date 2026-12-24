<?php
/**
 * Unit Tests for Public API Key Handling
 *
 * Covers the two shapes that broke request handling and log hygiene:
 * a non-string api_key query parameter (fatal instead of 401, #515)
 * and partner keys persisting in the request log (#517).
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/cache-paths.php';
require_once __DIR__ . '/../../lib/public-api/middleware.php';

class PublicApiKeyHandlingTest extends TestCase
{
    private $originalGet;
    private $originalServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalGet = $_GET;
        $this->originalServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_GET = $this->originalGet;
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testGetPublicApiKeyFromRequest_ArrayQueryParameterDoesNotReturnArray(): void
    {
        $_GET = ['api_key' => ['x']];
        unset($_SERVER['HTTP_X_API_KEY']);

        $key = getPublicApiKeyFromRequest();

        $this->assertIsString($key);
        // Empty string makes validatePublicApiKey() reject it: same 401
        // as an invalid string key instead of a TypeError fatal.
        $this->assertSame('', $key);
    }

    public function testGetPublicApiKeyFromRequest_HeaderAndStringQueryStillWork(): void
    {
        $_GET = ['api_key' => 'query-key'];
        $_SERVER['HTTP_X_API_KEY'] = 'header-key';
        $this->assertSame('header-key', getPublicApiKeyFromRequest());

        unset($_SERVER['HTTP_X_API_KEY']);
        $this->assertSame('query-key', getPublicApiKeyFromRequest());

        $_GET = [];
        $this->assertNull(getPublicApiKeyFromRequest());
    }

    public function testRedactPublicApiRequestUri_RedactsQueryKeyValues(): void
    {
        $this->assertSame(
            '/api/v1/weather/bulk?api_key=[redacted]&airports=kspb',
            redactPublicApiRequestUri('/api/v1/weather/bulk?api_key=SECRET&airports=kspb')
        );
    }

    public function testRedactPublicApiRequestUri_RedactsArrayForms(): void
    {
        // The shape that produced the #515 fatal, percent-encoded
        $this->assertSame(
            '/api/v1/weather/bulk?api_key%5B%5D=[redacted]',
            redactPublicApiRequestUri('/api/v1/weather/bulk?api_key%5B%5D=SECRET')
        );
        // PHP decodes percent-encoding case-insensitively, so lowercase
        // hex is the same array parameter and must be redacted too
        $this->assertSame(
            '/api/v1/weather/bulk?api_key%5b%5d=[redacted]',
            redactPublicApiRequestUri('/api/v1/weather/bulk?api_key%5b%5d=SECRET')
        );
        // Raw array form some clients send
        $this->assertSame(
            '/api/v1/weather/bulk?api_key[]=[redacted]',
            redactPublicApiRequestUri('/api/v1/weather/bulk?api_key[]=SECRET')
        );
        // Indexed array form: still 401s at the app guard, but the raw value
        // must not reach the nginx access log either.
        $this->assertSame(
            '/api/v1/weather/bulk?api_key[0]=[redacted]',
            redactPublicApiRequestUri('/api/v1/weather/bulk?api_key[0]=SECRET')
        );
        $this->assertSame(
            '/api/v1/weather/bulk?api_key%5B0%5D=[redacted]',
            redactPublicApiRequestUri('/api/v1/weather/bulk?api_key%5B0%5D=SECRET')
        );
    }

    public function testRedactPublicApiRequestUri_RedactsSeparatorVariants(): void
    {
        // PHP folds a query-string key into $_GET by percent-decoding it, then
        // turning "." and spaces into "_". Each of these spellings therefore
        // authenticates as api_key and carries the secret in plaintext, so a
        // regex matching only the literal api_key would leak a live partner
        // key into both logs.
        foreach (['api%5Fkey', 'api%5fkey', 'api%2Ekey', 'api%2ekey', 'api.key', 'api+key', 'api%20key'] as $name) {
            $this->assertSame(
                "/x?$name=[redacted]",
                redactPublicApiRequestUri("/x?$name=SECRET"),
                $name
            );
        }
        // A separator may combine with an array suffix.
        $this->assertSame(
            '/x?api%5Fkey%5B%5D=[redacted]',
            redactPublicApiRequestUri('/x?api%5Fkey%5B%5D=SECRET')
        );
        // PHP truncates a decoded name at a NUL byte, so api_key%00 folds to
        // api_key and authenticates. Pin the truncation: if it were dropped or
        // reordered, the name would stop folding and a live key would reach
        // the app log with the suite still green.
        foreach (['api_key%00', 'api.key%00'] as $name) {
            $this->assertSame(
                "/x?$name=[redacted]",
                redactPublicApiRequestUri("/x?$name=SECRET"),
                $name
            );
        }
        // A NUL can also sit mid-name with a "?" between it and the "=":
        // api_key%00?=SECRET. PHP truncates the name at the NUL, so it folds to
        // api_key and authenticates, but the "?" is part of the raw name. If the
        // regex name class stops at "?", this shape never matches and the secret
        // reaches the log. Widening the name class lets it through to the fold,
        // which is the single gatekeeper for which names authenticate.
        foreach (['api_key%00?', 'api.key%00?'] as $name) {
            $this->assertSame(
                "/x?$name=[redacted]",
                redactPublicApiRequestUri("/x?$name=SECRET"),
                $name
            );
        }
    }

    public function testRedactPublicApiRequestUri_RedactsEncodedLetterSpellings(): void
    {
        // Percent-encoded letters inside the name still fold into api_key,
        // because PHP urldecodes the whole name before comparing it. Each of
        // these authenticates as a string api_key and carries the secret in
        // plaintext, so matching only a literal "api" or "key" would leak a
        // live partner key into the log.
        foreach ([
            '%61pi_key',
            'ap%69_key',
            'api_ke%79',
            'api%5F%6bey',
            '%61%70%69%5F%6B%65%79',
        ] as $name) {
            $this->assertSame(
                "/x?$name=[redacted]",
                redactPublicApiRequestUri("/x?$name=SECRET"),
                $name
            );
        }
    }

    public function testRedactPublicApiRequestUri_RedactsNestedAndMixedBrackets(): void
    {
        // Bracket suffixes nest and mix raw with percent-encoded brackets.
        // None of these produces a usable string api_key (the #515 guard
        // returns 401 for the array shapes), but a client sending one is
        // attempting to pass a key and the value must not reach either log.
        foreach ([
            'api_key[0][1]',
            'api_key[a][b]',
            'api_key[]RAW',
            'api_key[%5D',
            'api_key%5B]',
            'api_key[0%5D',
            'api_key%5B0]',
            // A "?" after the bracket suffix is still part of the name. PHP
            // parses api_key[0]? as the api_key array, so the guard 401s it,
            // but the value must not reach the log either.
            'api_key[0]?',
        ] as $name) {
            $this->assertSame(
                "/x?$name=[redacted]",
                redactPublicApiRequestUri("/x?$name=SECRET"),
                $name
            );
        }
    }

    public function testRedactPublicApiRequestUri_RedactsRepeatedApiKeyParameters(): void
    {
        // A URL that repeats api_key must have every occurrence redacted, not
        // just the last one. PHP reads each occurrence, and a single pass over
        // the whole URI catches them all.
        $this->assertSame(
            '/x?api_key=[redacted]&airports=kspb&api_key=[redacted]',
            redactPublicApiRequestUri('/x?api_key=SECRET1&airports=kspb&api_key=SECRET2')
        );
    }

    public function testRedactPublicApiRequestUri_LeavesOtherParametersAlone(): void
    {
        $uri = '/api/v1/airports?airports=kspb,pdx&page=2';
        $this->assertSame($uri, redactPublicApiRequestUri($uri));
        // api_key must be a parameter name, not part of another value
        $this->assertSame(
            '/x?foo=api_key=notakey',
            redactPublicApiRequestUri('/x?foo=api_key=notakey')
        );
        // An encoded "+" (%2B) decodes to a literal "+", not a separator PHP
        // folds into "_", so it never authenticates as api_key.
        $this->assertSame(
            '/x?api%2Bkey=notakey',
            redactPublicApiRequestUri('/x?api%2Bkey=notakey')
        );
        // Parameter names are case-sensitive in PHP, so these never normalize
        // into api_key and never authenticate.
        $this->assertSame(
            '/x?API_KEY=notakey',
            redactPublicApiRequestUri('/x?API_KEY=notakey')
        );
        $this->assertSame(
            '/x?Api_key=notakey',
            redactPublicApiRequestUri('/x?Api_key=notakey')
        );
        // A longer parameter name that merely starts with api_key is a
        // different key and is left alone.
        $this->assertSame(
            '/x?api_keyfoo=notakey',
            redactPublicApiRequestUri('/x?api_keyfoo=notakey')
        );
    }

    public function testLogPublicApiRequest_RedactsApiKeyFromLogPayload(): void
    {
        // Run in a subprocess: AVIATIONWX_LOG_DIR is a constant fixed by
        // whichever file loads logger.php first, so the log path cannot be
        // redirected in-process (same reason LoggerExchangeForwardTest
        // uses a subprocess for log-file assertions).
        $root = dirname(__DIR__, 2);
        $logDir = sys_get_temp_dir() . '/aviationwx_pukh_logs_' . bin2hex(random_bytes(4));
        $configPath = $root . '/tests/Fixtures/airports.json.test';
        $tmp = sys_get_temp_dir() . '/aviationwx_pukh_test_' . bin2hex(random_bytes(8)) . '.php';
        $script = <<<'PHP'
<?php
putenv('APP_ENV=testing');
putenv('CONFIG_PATH=' . getenv('PUKH_TEST_CONFIG_PATH'));
$_ENV['APP_ENV'] = 'testing';
$_ENV['CONFIG_PATH'] = getenv('PUKH_TEST_CONFIG_PATH');
define('AVIATIONWX_LOG_DIR', getenv('PUKH_TEST_LOG_DIR'));
@mkdir(AVIATIONWX_LOG_DIR, 0755, true);
@touch(AVIATIONWX_LOG_DIR . '/app.log');
require getenv('PUKH_TEST_ROOT') . '/lib/public-api/middleware.php';
$_SERVER['REQUEST_URI'] = '/api/v1/weather/bulk?api_key=SECRET_QUERY&airports=kspb';
logPublicApiRequest('203.0.113.7', null, 'anonymous');
PHP;
        file_put_contents($tmp, $script);

        try {
            $cmd = sprintf(
                '%s %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($tmp)
            );
            $env = [
                'PUKH_TEST_ROOT' => $root,
                'PUKH_TEST_CONFIG_PATH' => $configPath,
                'PUKH_TEST_LOG_DIR' => $logDir,
            ];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);

            $this->assertSame(0, $exit, $out);
            $contents = @file_get_contents($logDir . '/app.log');
            $this->assertNotFalse($contents, $out);
            $this->assertStringNotContainsString('SECRET_QUERY', $contents);
            $this->assertStringContainsString('/api/v1/weather/bulk?api_key=[redacted]', $contents);
        } finally {
            @unlink($tmp);
            // logPublicApiRequest() boots the logger, which creates both
            // app.log and user.log. Clear every file, then the dir; unlink()
            // will not remove a directory, so rmdir() is what actually clears
            // the temp dir this test creates.
            foreach (glob($logDir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($logDir);
        }
    }
}
