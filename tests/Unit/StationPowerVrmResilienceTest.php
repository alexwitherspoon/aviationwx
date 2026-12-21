<?php
/**
 * Unit tests: resilience at the VRM credential boundary.
 *
 * One VRM access_token serves every site on the account, so the shared token
 * bucket, the credential breaker, and the 429 budget math all key on the
 * token fingerprint. HTTP is faked via $GLOBALS['stationPowerTestVrmHttpGetHandler'];
 * one fake clock ($GLOBALS['stationPowerTestNow']) drives both bucket refill
 * and budget deadlines, and the skip-sleep seam advances it so wait loops
 * terminate deterministically. Worker budget math is pinned by setting the
 * worker timeout globals directly.
 *
 * @covers VrmStationPowerProvider::fetchWithHistory
 * @covers VrmStationPowerProvider::isCredentialBreakerOpen
 * @covers VrmStationPowerProvider::vrm429RetryBudgetFits
 * @covers StationPowerRegistry::fetchWithHistory
 * @covers StationPowerRegistry::credentialBreakerOpen
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/station-power/StationPowerRegistry.php';

final class StationPowerVrmResilienceTest extends TestCase
{
    /** Obviously fake credential; the real one never reaches a test. */
    private const TOKEN = 'spw-test-token-never-real-0123456789';

    /** Pinned fake clock origin; skipped sleeps advance it. */
    private const PINNED_NOW = 1700000000.0;

    /** Provider-private fingerprint constants, mirrored here so the test
     *  fails loudly if the provider's coordination keys drift. */
    private const FINGERPRINT_PROVIDER = 'station_power';
    private const FINGERPRINT_SCOPE = 'vrm_access_token';
    private const BREAKER_KEY_PREFIX = 'global_station_power_vrm_';

    private ?string $testRoot = null;
    private ?string $backoffBackup = null;
    private string $fingerprint = '';
    private string $breakerKey = '';
    private int $httpCalls = 0;

    /**
     * Process globals this class mutates. setUp captures each one's presence
     * and value before touching them; tearDown restores that exact state.
     *
     * @var list<string>
     */
    private const MUTATED_GLOBALS = [
        'upstreamRateLimitTestRoot',
        'upstreamRateLimitTestForcePersistFailure',
        'stationPowerTestNow',
        'stationPowerTestSkipSleep',
        'stationPowerTestSleepAccumulatedSeconds',
        'stationPowerTestVrmHttpGetHandler',
        '_aviationwx_worker_start_time',
        '_aviationwx_worker_timeout',
    ];

    /**
     * Original presence and value of every mutated global, captured in setUp.
     *
     * @var array<string, array{exists: bool, value: mixed}>
     */
    private array $originalGlobals = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Capture the exact prior state of every global this class touches,
        // including keys that are not set at all. tearDown restores this, so
        // no test inherits this class's state and none of its state leaks.
        $this->originalGlobals = [];
        foreach (self::MUTATED_GLOBALS as $key) {
            $this->originalGlobals[$key] = [
                'exists' => array_key_exists($key, $GLOBALS),
                'value' => $GLOBALS[$key] ?? null,
            ];
        }

        $this->testRoot = sys_get_temp_dir() . '/spw-vrm-resilience-' . bin2hex(random_bytes(4));
        mkdir($this->testRoot, 0755, true);
        $GLOBALS['upstreamRateLimitTestRoot'] = $this->testRoot;

        $GLOBALS['stationPowerTestNow'] = self::PINNED_NOW;
        $GLOBALS['stationPowerTestSkipSleep'] = true;
        $GLOBALS['stationPowerTestSleepAccumulatedSeconds'] = 0;

        // Default handler: every URL answers 200 with an empty JSON object.
        // Tests that need different behavior overwrite this and keep counting.
        $this->httpCalls = 0;
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token): array {
            $this->httpCalls++;

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        // Worker timeout globals: unset means "no worker budget" (manual run).
        $GLOBALS['_aviationwx_worker_start_time'] = null;
        $GLOBALS['_aviationwx_worker_timeout'] = null;

        // Breaker state isolation: back up and clear the shared backoff file.
        if (is_file(CACHE_BACKOFF_FILE)) {
            $this->backoffBackup = (string) file_get_contents(CACHE_BACKOFF_FILE);
            @unlink(CACHE_BACKOFF_FILE);
        }

        $this->fingerprint = upstreamRateFingerprintForScope(
            self::FINGERPRINT_PROVIDER,
            self::FINGERPRINT_SCOPE,
            ['access_token' => self::TOKEN],
            ['access_token']
        );
        $this->breakerKey = self::BREAKER_KEY_PREFIX . $this->fingerprint;
    }

    protected function tearDown(): void
    {
        // Restore process globals before any file cleanup: even if the file
        // work below fails, no later test should inherit this class's state.
        foreach ($this->originalGlobals as $key => $original) {
            if ($original['exists']) {
                $GLOBALS[$key] = $original['value'];
            } else {
                unset($GLOBALS[$key]);
            }
        }
        $this->originalGlobals = [];

        try {
            if ($this->backoffBackup !== null) {
                file_put_contents(CACHE_BACKOFF_FILE, $this->backoffBackup);
                $this->backoffBackup = null;
            } elseif (is_file(CACHE_BACKOFF_FILE)) {
                @unlink(CACHE_BACKOFF_FILE);
            }

            if ($this->testRoot !== null && is_dir($this->testRoot)) {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->testRoot, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($files as $file) {
                    if ($file->isDir()) {
                        rmdir($file->getPathname());
                    } else {
                        unlink($file->getPathname());
                    }
                }
                rmdir($this->testRoot);
                $this->testRoot = null;
            }
        } finally {
            parent::tearDown();
        }
    }

    // ------------------------------------------------------------------
    // Credential breaker gating
    // ------------------------------------------------------------------

    public function testOpenCredentialBreakerBlocksFetchBeforeAnyHttpRequest(): void
    {
        // Two transient failures open the shared breaker (threshold 2).
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'test failure');
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'test failure');

        try {
            VrmStationPowerProvider::fetchWithHistory(
                ['installation_id' => 12345, 'access_token' => self::TOKEN]
            );
            $this->fail('Open breaker must throw StationPowerVrmThrottledException, not return null');
        } catch (StationPowerVrmThrottledException $e) {
            // Expected: the provider signals the open breaker by throwing, so
            // the worker exits 2 (skip) instead of counting a fetch failure.
        }

        $this->assertSame(0, $this->httpCalls, 'Open breaker must block before any HTTP call');
        $this->assertTrue(StationPowerRegistry::credentialBreakerOpen([
            'provider' => 'vrm',
            'config' => ['installation_id' => 12345, 'access_token' => self::TOKEN],
        ]));
    }

    public function testCredentialBreakerOpenSeamOnlyAppliesToConfiguredVrmCredentials(): void
    {
        $this->assertFalse(StationPowerRegistry::credentialBreakerOpen([
            'provider' => 'some_other_provider',
            'config' => ['access_token' => self::TOKEN],
        ]), 'Non-VRM providers do not coordinate on this breaker');

        $this->assertFalse(StationPowerRegistry::credentialBreakerOpen([
            'provider' => 'vrm',
            'config' => ['access_token' => ''],
        ]), 'Missing token reports closed; the fetch fails on its own validation');

        $this->assertFalse(StationPowerRegistry::credentialBreakerOpen([]), 'Missing station_power block reports closed');
    }

    public function testPerSiteStatsFailureDoesNotRecordCredentialBreakerFailure(): void
    {
        // A single site's 500 must not open the shared credential breaker for
        // every site on the account.
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token): array {
            $this->httpCalls++;
            if (strpos($url, '/stats') !== false) {
                return ['http_code' => 500, 'body' => 'oops', 'headers' => []];
            }

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN]
        );

        $this->assertNull($result);
        $this->assertSame(1, $this->httpCalls);
        $this->assertNull(
            $this->breakerState(),
            'Per-site failures must not touch the shared credential breaker'
        );
        $this->assertFalse(StationPowerRegistry::credentialBreakerOpen([
            'provider' => 'vrm',
            'config' => ['access_token' => self::TOKEN],
        ]));
    }

    public function testSuccessRecordsBreakerSuccessAndClearsState(): void
    {
        // One pre-existing failure (below threshold, breaker closed), then a
        // fully successful fetch: success recording must reset the entry.
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'prior blip');

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN]
        );

        $this->assertNotNull($result);
        $state = $this->breakerState();
        $this->assertNotNull($state);
        $this->assertSame(0, (int) ($state[$this->breakerKey]['failures'] ?? -1));
        $this->assertSame(0, (int) ($state[$this->breakerKey]['next_allowed_time'] ?? -1));
    }

    /**
     * A breaker another worker opens mid-fetch must stop the requests this
     * fetch has not sent yet.
     *
     * httpGetRateLimited used to send right after taking a shared token, with
     * no re-check of the credential breaker. A parallel worker's 429 can open
     * the shared breaker after a worker's entry check but before its next
     * send, and the token taken in that window still went out. Every send now
     * re-checks the breaker after the token is acquired, so a token taken
     * after the breaker opened never reaches the wire.
     *
     * The fake handler opens the shared breaker while handling the (successful)
     * stats response, the way a parallel worker's 429 would. Only stats goes
     * out; widget, overallstats, diagnostics, hourly, and daily are all stopped
     * by the post-token breaker re-check.
     */
    public function testBreakerOpenedMidFetchStopsRequestsNotYetSent(): void
    {
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token): array {
            $this->httpCalls++;

            // The first call out is stats. Open the shared credential breaker
            // while handling this response, the way another worker's 429 would.
            if ($this->httpCalls === 1) {
                recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', 429, 'parallel worker 429');
                recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', 429, 'parallel worker 429');
            }

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN]
        );

        // Only stats reached the wire; every later request was stopped before
        // any HTTP went out.
        $this->assertSame(1, $this->httpCalls, 'Requests after the breaker opened must not reach the wire');

        // The fetch still completes on the stats data it already holds.
        $this->assertIsArray($result);

        // The parallel worker's failures outlive the guarded success reset. The
        // reset only clears up to the generation captured at entry, so the
        // mid-flight failures and their cooldown survive.
        $this->assertTrue(
            VrmStationPowerProvider::isCredentialBreakerOpen(self::TOKEN),
            'A breaker opened mid-fetch must stay open'
        );
    }

    // ------------------------------------------------------------------
    // Installation id handoff
    // ------------------------------------------------------------------

    public function testFetchWithHistoryHandsInstallationIdToCaller(): void
    {
        // The ring needs to know which installation produced its buckets, so
        // a config swap to a different installation drops the predecessor's
        // buckets instead of merging two provenances. Both the provider
        // result and the registry envelope carry the id through to the worker.
        $result = VrmStationPowerProvider::fetchWithHistory([
            'installation_id' => 12345,
            'access_token' => self::TOKEN,
        ]);

        $this->assertIsArray($result);
        $this->assertSame(12345, $result['installation_id']);

        $registryResult = StationPowerRegistry::fetchWithHistory([
            'provider' => 'vrm',
            'config' => ['installation_id' => 12345, 'access_token' => self::TOKEN],
        ]);

        $this->assertIsArray($registryResult);
        $this->assertSame('vrm', $registryResult['provider']);
        $this->assertSame(12345, $registryResult['installation_id']);
    }

    // ------------------------------------------------------------------
    // 429 budget math
    // ------------------------------------------------------------------

    public function testVrm429RetryBudgetFitsPureMathBothWays(): void
    {
        // No worker timeout configured (manual run): capped at the retry maximum.
        $this->assertTrue(VrmStationPowerProvider::vrm429RetryBudgetFits(STATION_POWER_VRM_429_RETRY_MAX_WAIT_SECONDS, 0));
        $this->assertFalse(VrmStationPowerProvider::vrm429RetryBudgetFits(STATION_POWER_VRM_429_RETRY_MAX_WAIT_SECONDS + 1, 0));

        // Worker with ~100s left: reserve 5, then the retry call and 4
        // follow-on calls at CURL_TIMEOUT plus the 5s fail-open spacing
        // (15s each) leaves 20s for the retry wait. The wall clock can
        // tick a second between setup and the assertion, so pin both sides of
        // the boundary with one second of slack instead of the exact edge.
        $GLOBALS['_aviationwx_worker_start_time'] = time();
        $GLOBALS['_aviationwx_worker_timeout'] = 100;
        $this->assertTrue(VrmStationPowerProvider::vrm429RetryBudgetFits(19, 4), 'One second below the boundary must fit');
        $this->assertFalse(VrmStationPowerProvider::vrm429RetryBudgetFits(21, 4), 'Above the boundary must not fit');
        $this->assertTrue(VrmStationPowerProvider::vrm429RetryBudgetFits(1, 4));

        // Same worker, no calls left after the retry: budget grows by 60s.
        $this->assertTrue(VrmStationPowerProvider::vrm429RetryBudgetFits(79, 0));
        $this->assertFalse(VrmStationPowerProvider::vrm429RetryBudgetFits(81, 0));

        // Worker almost out of time: even a 1s retry overruns.
        $GLOBALS['_aviationwx_worker_timeout'] = 40;
        $this->assertFalse(VrmStationPowerProvider::vrm429RetryBudgetFits(1, 4));
    }

    public function testWaitAnd429BudgetsReserveFailOpenSpacingPerCall(): void
    {
        // Regression: both budget formulas reserved CURL_TIMEOUT per call but
        // not the fail-open spacing. When the state dir cannot be persisted
        // every take sleeps 5s before its request, so a retry that fits by
        // curl alone can still push the run past SIGALRM. 85s worker: reserve
        // 5, retry call and 4 follow-ons at 15s each leave 5s, so a 15s retry
        // wait cannot fit. Curl-only math leaves 30s and accepts it.
        $GLOBALS['_aviationwx_worker_start_time'] = time();
        $GLOBALS['_aviationwx_worker_timeout'] = 85;

        $this->assertFalse(
            VrmStationPowerProvider::vrm429RetryBudgetFits(15, 4),
            'Spacing reservation must reject the retry that curl-only math accepts'
        );

        // The wait budget is private; pin it through reflection, the same
        // convention the poll-sleep test uses. Same worker: 5s of wait now,
        // 30s under curl-only math. One second of wall-clock slack, same
        // convention as the boundary test above.
        $method = new ReflectionMethod(VrmStationPowerProvider::class, 'vrmWaitBudgetSeconds');
        $method->setAccessible(true);
        $budget = $method->invoke(null, 4);
        $this->assertLessThanOrEqual(6.0, $budget, 'Wait budget must reserve the spacing band');
        $this->assertGreaterThanOrEqual(4.0, $budget);
    }

    public function test429SkipsRetryWhenBudgetDoesNotFitAndRecordsOneFailure(): void
    {
        // 40s worker: remaining 40 - reserve 5 - retry call and 4 follow-on
        // calls at CURL_TIMEOUT plus spacing (15s each) = -40. A 3s retry wait
        // cannot fit, so the 429 is recorded and the fetch fails.
        $GLOBALS['_aviationwx_worker_start_time'] = time();
        $GLOBALS['_aviationwx_worker_timeout'] = 40;

        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token): array {
            $this->httpCalls++;

            return ['http_code' => 429, 'body' => 'slow down', 'headers' => ['retry-after' => '3']];
        };

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN]
        );

        $this->assertNull($result);
        $this->assertSame(1, $this->httpCalls, 'Budget-tight 429 must not retry');
        $this->assertSame(0, $GLOBALS['stationPowerTestSleepAccumulatedSeconds']);

        $state = $this->breakerState();
        $this->assertNotNull($state, '429 failure must be recorded against the credential breaker');
        $this->assertSame(1, (int) ($state[$this->breakerKey]['failures'] ?? 0));
    }

    public function test429RetriesWhenBudgetFitsAndSuccessClearsBreaker(): void
    {
        // No worker timeout: the 1s Retry-After fits the capped budget.
        $calls = 0;
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token) use (&$calls): array {
            $this->httpCalls++;
            $calls++;

            if ($calls === 1) {
                return ['http_code' => 429, 'body' => 'slow down', 'headers' => ['retry-after' => '1']];
            }

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        // Pre-existing failure keeps the breaker closed but present; success
        // recording must clear it.
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'prior blip');

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN]
        );

        $this->assertNotNull($result);
        // stats 429, stats retry 200, widget, overallstats, diagnostics, hourly.
        $this->assertSame(6, $this->httpCalls);
        // The 1s Retry-After wait happened, plus one 2s bucket refill poll.
        $this->assertGreaterThanOrEqual(3, $GLOBALS['stationPowerTestSleepAccumulatedSeconds']);

        $state = $this->breakerState();
        $this->assertNotNull($state);
        $this->assertSame(0, (int) ($state[$this->breakerKey]['failures'] ?? -1));
    }

    // ------------------------------------------------------------------
    // Shared token bucket
    // ------------------------------------------------------------------

    public function testEmptyBucketWithNoWaitBudgetThrowsThrottleInsteadOfNull(): void
    {
        // Drain the shared bucket at the pinned clock: burst 1 means the
        // first take succeeds and the second is refused.
        $this->assertTrue(
            upstreamRateTryTake($this->fingerprint, STATION_POWER_VRM_SHARED_RPM, STATION_POWER_VRM_SHARED_BURST, self::PINNED_NOW),
            'Fresh bucket must allow the burst token'
        );
        $this->assertFalse(
            upstreamRateTryTake($this->fingerprint, STATION_POWER_VRM_SHARED_RPM, STATION_POWER_VRM_SHARED_BURST, self::PINNED_NOW),
            'Bucket must be empty after the burst token'
        );

        // Worker almost out of time: the stats budget (40 - 5 - 75) cannot
        // wait for a refill, so the request is skipped locally.
        $GLOBALS['_aviationwx_worker_start_time'] = time();
        $GLOBALS['_aviationwx_worker_timeout'] = 40;

        $threw = false;
        try {
            VrmStationPowerProvider::fetchWithHistory(
                ['installation_id' => 12345, 'access_token' => self::TOKEN]
            );
        } catch (StationPowerVrmThrottledException $e) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Empty bucket with no wait budget must throw the throttle exception');
        $this->assertSame(0, $this->httpCalls, 'Empty bucket with no wait budget must not send a request');
        $this->assertSame(0, $GLOBALS['stationPowerTestSleepAccumulatedSeconds'], 'No wait budget means no polling');
        // A local throttle decision is not a credential failure: nothing recorded.
        $this->assertNull($this->breakerState());
        $this->assertFalse(StationPowerRegistry::credentialBreakerOpen([
            'provider' => 'vrm',
            'config' => ['access_token' => self::TOKEN],
        ]));
    }

    public function testFailOpenBucketKeepsCallsSpacedByFallbackGap(): void
    {
        // Force a state-write failure: every take fails open (allowed, not
        // consumed), so the bucket cannot pace anything. The provider must
        // keep the pre-bucket fixed spacing between calls instead of letting
        // them run back to back against the VRM API while storage is broken.
        $GLOBALS['upstreamRateLimitTestForcePersistFailure'] = true;

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN]
        );

        $this->assertNotNull($result, 'A fail-open take must still let the fetch proceed');
        $this->assertGreaterThan(0, $this->httpCalls, 'The request must actually go out');
        $this->assertGreaterThanOrEqual(
            STATION_POWER_VRM_FAIL_OPEN_SPACING_SECONDS,
            (int) $GLOBALS['stationPowerTestSleepAccumulatedSeconds'],
            'A fail-open take must sleep the fallback spacing instead of racing ahead'
        );
    }

    public function testFailOpenSpacingReservationSkipsRetryCurlOnlyMathWouldAccept(): void
    {
        // Integration consequence of the budget reservation: with the state
        // file unwriteable every take pays the 5s fail-open spacing, and the
        // budgets reserve CURL_TIMEOUT plus that spacing per call. 60s
        // worker, a 429 on the widget call with a 3s Retry-After: reserve 5,
        // then the retry call plus its 3 follow-ons at 15s each leaves -5s,
        // so the retry cannot fit and is skipped. Curl-only math leaves 15s
        // and would send it. The 429 is on a secondary call, so the fetch
        // still completes: five calls and 25s of spacing sleeps. Without the
        // reservation this fetch sends a sixth call and accumulates 33s.
        $GLOBALS['upstreamRateLimitTestForcePersistFailure'] = true;
        $GLOBALS['_aviationwx_worker_start_time'] = time();
        $GLOBALS['_aviationwx_worker_timeout'] = 60;

        $calls = 0;
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token) use (&$calls): array {
            $this->httpCalls++;
            $calls++;

            if ($calls === 2) {
                return ['http_code' => 429, 'body' => 'slow down', 'headers' => ['retry-after' => '3']];
            }

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        $result = VrmStationPowerProvider::fetchWithHistory(
            ['installation_id' => 12345, 'access_token' => self::TOKEN]
        );

        $this->assertNotNull($result, 'A secondary-call 429 must not abort the fetch');
        $this->assertSame(5, $this->httpCalls, 'Spacing reservation must reject the retry curl-only math accepts');
        $this->assertSame(
            25,
            (int) $GLOBALS['stationPowerTestSleepAccumulatedSeconds'],
            'Five takes, five spacing sleeps, no retry wait'
        );

        // The completed fetch's success record must leave the shared
        // credential breaker clean even though one call was rate limited.
        $state = $this->breakerState();
        $this->assertNotNull($state);
        $this->assertSame(0, (int) ($state[$this->breakerKey]['failures'] ?? -1));
    }

    public function testSixConcurrentWorkersCollectivelyRespectSharedBucket(): void
    {
        // Six workers, one token, one file-backed bucket at 30 rpm burst 1.
        // Each fetch makes five calls (stats, widget, overallstats,
        // diagnostics, hourly), 30 in total. Only the first can fire
        // instantly; the rest must wait for refills on the shared clock.
        // Without the shared bucket, all 30 would fire with zero wait.
        $results = [];
        for ($worker = 0; $worker < 6; $worker++) {
            $results[] = VrmStationPowerProvider::fetchWithHistory(
                ['installation_id' => 12345, 'access_token' => self::TOKEN]
            );
        }

        foreach ($results as $i => $result) {
            $this->assertNotNull($result, "Worker {$i} must complete within budget");
        }
        $this->assertSame(30, $this->httpCalls, 'All 30 calls eventually go out, none dropped');

        // 29 of 30 calls wait for a refill: 29 x 2s on the fake clock.
        $slept = (int) $GLOBALS['stationPowerTestSleepAccumulatedSeconds'];
        $this->assertGreaterThanOrEqual(56, $slept, 'Workers must wait for the shared bucket, not fire instantly');
        $this->assertLessThanOrEqual(60, $slept);
    }

    public function testTwoProcessesArbitrateTheSingleBurstTokenAcrossSharedBucket(): void
    {
        // The serial test above pins spacing inside one process. This pins
        // the cross-process half: two real PHP processes, the same credential,
        // different installation IDs, one shared bucket file, refill held
        // fixed by a pinned clock in both. Burst is 1 and neither worker may
        // wait for a refill, so flock arbitration must let exactly one process
        // take the initial token and finish its fetch, and must throttle the
        // other before any request. Whichever process wins, the result never
        // depends on the installation ID: the bucket keys on the credential.
        $bucketRoot = $this->testRoot . '/shared-bucket';
        mkdir($bucketRoot, 0755, true);
        mkdir($this->testRoot . '/isolated-cache', 0755, true);
        mkdir($this->testRoot . '/worker-logs', 0755, true);

        // The child logs through lib/logger.php, whose forwarding gate
        // calls isContributionsEnabled() and loads the airport config
        // through CONFIG_PATH. Point it at a fixture so the child never
        // reads the real config/airports.json. The fetch uses the explicit
        // installation id, so the airport list stays minimal.
        $raceConfig = $this->testRoot . '/airports-race.json';
        file_put_contents($raceConfig, json_encode([
            'airports' => [
                'vrmrace' => [
                    'name' => 'VRM Race Test Site',
                    'enabled' => true,
                    'limited_availability' => true,
                ],
            ],
        ]));

        $script = $this->writeBucketRaceWorkerScript();
        $env = [
            'PATH' => getenv('PATH') !== false ? (string) getenv('PATH') : '/usr/local/bin:/usr/bin:/bin',
            'HOME' => getenv('HOME') !== false ? (string) getenv('HOME') : '/tmp',
            'APP_ENV' => 'testing',
            // Isolated cache base: the fixture defines it as CACHE_BASE_DIR,
            // so breaker and log paths resolve there and the suite's real
            // cache stays untouched.
            'TEST_CACHE_DIR' => $this->testRoot . '/isolated-cache',
            // Sandbox redirects the child cannot pick up from the bootstrap:
            // fixture config and a disposable log dir.
            'CONFIG_PATH' => $raceConfig,
            'TEST_LOG_DIR' => $this->testRoot . '/worker-logs',
            'SPW_PROVIDER_SCRIPT' => dirname(__DIR__, 2) . '/lib/station-power/provider/VrmStationPowerProvider.php',
            'SPW_BUCKET_ROOT' => $bucketRoot,
            'SPW_PINNED_NOW' => (string) self::PINNED_NOW,
            'SPW_TOKEN' => self::TOKEN,
        ];

        // Start both processes before reading either output: the race is the
        // point.
        $procs = [];
        foreach ([424242, 434343] as $installationId) {
            $cmd = sprintf('%s %s', escapeshellarg(PHP_BINARY), escapeshellarg($script));
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $procEnv = $env;
            $procEnv['SPW_INSTALLATION_ID'] = (string) $installationId;
            $proc = proc_open($cmd, $descriptors, $pipes, null, $procEnv);
            $this->assertIsResource($proc, 'Bucket race subprocess must start');
            fclose($pipes[0]);
            $procs[] = ['proc' => $proc, 'pipes' => $pipes];
        }

        $exits = [];
        $outputs = [];
        foreach ($procs as $entry) {
            $stdout = stream_get_contents($entry['pipes'][1]);
            $stderr = stream_get_contents($entry['pipes'][2]);
            fclose($entry['pipes'][1]);
            fclose($entry['pipes'][2]);
            $exits[] = proc_close($entry['proc']);
            $outputs[] = sprintf(
                'exit %d: %s%s',
                $exits[count($exits) - 1],
                trim((string) $stdout),
                trim((string) $stderr) !== '' ? ' stderr: ' . trim((string) $stderr) : ''
            );
        }

        sort($exits);
        $this->assertSame(
            [0, 1],
            $exits,
            'Exactly one process may take the initial burst token. ' . implode(' | ', $outputs)
        );
    }

    public function testSharedTokenPollNeverSleepsPastTheDeadline(): void
    {
        // The wait loop truncates its sleep to whole seconds and stops on a
        // sub-second remainder. The old floor of 1 second meant a 0.4s
        // remainder slept a full second, carrying the wait past the deadline.
        // This pins the decision the loop makes every iteration.
        $method = new ReflectionMethod(VrmStationPowerProvider::class, 'sharedTokenPollSleepSeconds');
        $method->setAccessible(true);

        // Sub-second remainders stop instead of sleeping past the deadline.
        $this->assertSame(0, $method->invoke(null, 0.0));
        $this->assertSame(0, $method->invoke(null, 0.4));
        $this->assertSame(0, $method->invoke(null, 0.999));
        // Whole seconds never round up: 1.9s sleeps 1s and rechecks.
        $this->assertSame(1, $method->invoke(null, 1.0));
        $this->assertSame(1, $method->invoke(null, 1.9));
        // Poll interval caps any single sleep.
        $this->assertSame(2, $method->invoke(null, 2.0));
        $this->assertSame(2, $method->invoke(null, 59.5));
    }

    // ------------------------------------------------------------------
    // Query window alignment
    // ------------------------------------------------------------------

    public function testFifteenMinuteStatsRequestEmitsAlignedWindowBounds(): void
    {
        // Assert against the request the provider actually emits, not window
        // arithmetic computed inside the test. A standalone modulo check keeps
        // passing when the provider changes the window to 172801 seconds or
        // stops aligning its start, and a URL test with supplied bounds only
        // proves the builder, not the fetch. This captures the real 15-min
        // request through the HTTP seam.
        $urls = [];
        $GLOBALS['stationPowerTestVrmHttpGetHandler'] = function (string $url, string $token) use (&$urls): array {
            $urls[] = $url;

            return ['http_code' => 200, 'body' => '{}', 'headers' => []];
        };

        $before = time();
        VrmStationPowerProvider::fetchWithHistory([
            'installation_id' => 12345,
            'access_token' => self::TOKEN,
        ]);

        $stats = array_values(array_filter(
            $urls,
            static function (string $url): bool {
                return str_contains($url, '/installations/12345/stats?')
                    && str_contains($url, 'interval=15mins');
            }
        ));
        $this->assertCount(1, $stats, 'Fetch must send exactly one 15-min stats request');

        parse_str((string) parse_url($stats[0], PHP_URL_QUERY), $query);
        $start = (int) ($query['start'] ?? -1);
        $end = (int) ($query['end'] ?? -1);

        // The window stays 48h (the private STATS_WINDOW_SECONDS, mirrored
        // here like the fingerprint constants) and both bounds sit on the
        // 900s bucket grid. A one-second window change breaks the span check;
        // an unaligned end drags the start off the grid.
        $this->assertSame(172800, $end - $start, 'The emitted window must stay 48 hours');
        $this->assertSame(0, $end % 900, 'The emitted end must sit on the bucket grid');
        $this->assertSame(0, $start % 900, 'The emitted start must sit on the bucket grid');

        // The window ends at now, floored to the grid: not before the call
        // and no more than one grid step behind it.
        $this->assertLessThanOrEqual(time(), $end, 'The window end must not be in the future');
        $this->assertGreaterThan($before - 900, $end, 'The window end must track the current time');
    }

    // ------------------------------------------------------------------
    // Worker exit-2 seam (subprocess)
    // ------------------------------------------------------------------

    public function testWorkerExits2WhenCredentialBreakerOpenBeforeAnyFetch(): void
    {
        // Open the breaker for the fixture token.
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'test failure');
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'test failure');

        $configFile = $this->writeExit2FixtureConfig();

        // Breaker gating produces the exit 2: the worker pre-check fires before
        // any fetch (the provider's in-fetch entry check would throw the same
        // skip if it were ever reached). The airport is listed (expectFailures
        // false), so a real fetch failure would exit 1, and a missing airport
        // exits 1 too.
        $this->assertSame(2, $this->runStationPowerWorker('vrm9x', $configFile));

        // Control: an airport without station_power skips the fetch entirely
        // and exits 0, proving exit 2 above came from the breaker branch.
        $this->assertSame(0, $this->runStationPowerWorker('vrm9y', $configFile));
    }

    // ------------------------------------------------------------------
    // Secret hygiene
    // ------------------------------------------------------------------

    public function testRawTokenNeverAppearsInLogs(): void
    {
        // Never truncate the shared suite log: other tests append to it and
        // deleted records cannot come back. Capture the starting size instead
        // and inspect only records written after it, one window per scenario,
        // so the open-breaker records cannot satisfy the bucket-exhaustion
        // assertion.
        $logBeforeA = is_file(AVIATIONWX_LOG_FILE) ? (string) file_get_contents(AVIATIONWX_LOG_FILE) : '';
        $offsetA = strlen($logBeforeA);

        // Scenario A: open breaker skip (logs fingerprint prefix only). The
        // provider now throws on an open breaker; the log is what matters here.
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'test failure');
        recordCircuitBreakerFailureBase($this->breakerKey, CACHE_BACKOFF_FILE, 'transient', null, 'test failure');
        try {
            VrmStationPowerProvider::fetchWithHistory(
                ['installation_id' => 12345, 'access_token' => self::TOKEN]
            );
        } catch (StationPowerVrmThrottledException $e) {
            // Expected: the breaker path logs the fingerprint prefix.
        }

        $logA = substr((string) file_get_contents(AVIATIONWX_LOG_FILE), $offsetA);
        $this->assertStringNotContainsString(self::TOKEN, $logA, 'Raw token must never reach the log');
        $this->assertStringContainsString(substr($this->fingerprint, 0, 8), $logA, 'Open-breaker skip must log the fingerprint prefix');

        // Scenario B: bucket exhaustion skip. The fetch now throws the throttle
        // exception; the log is what matters here, not the return value.
        @unlink(CACHE_BACKOFF_FILE);
        upstreamRateTryTake($this->fingerprint, STATION_POWER_VRM_SHARED_RPM, STATION_POWER_VRM_SHARED_BURST, self::PINNED_NOW);
        upstreamRateTryTake($this->fingerprint, STATION_POWER_VRM_SHARED_RPM, STATION_POWER_VRM_SHARED_BURST, self::PINNED_NOW);
        $GLOBALS['_aviationwx_worker_start_time'] = time();
        $GLOBALS['_aviationwx_worker_timeout'] = 40;
        $offsetB = strlen((string) file_get_contents(AVIATIONWX_LOG_FILE));
        try {
            VrmStationPowerProvider::fetchWithHistory(
                ['installation_id' => 12345, 'access_token' => self::TOKEN]
            );
        } catch (StationPowerVrmThrottledException $e) {
            // Expected: the throttle path still logs the fingerprint prefix.
        }

        $logB = substr((string) file_get_contents(AVIATIONWX_LOG_FILE), $offsetB);
        $this->assertStringNotContainsString(self::TOKEN, $logB, 'Raw token must never reach the log');
        $this->assertStringContainsString(substr($this->fingerprint, 0, 8), $logB, 'Bucket-exhaustion skip must log the fingerprint prefix');

        // Whole-file check on top: no test in the suite may have leaked the
        // token into the shared log.
        $this->assertStringNotContainsString(
            self::TOKEN,
            (string) file_get_contents(AVIATIONWX_LOG_FILE),
            'Raw token must never reach the log'
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null Decoded backoff file, or null when absent
     */
    private function breakerState(): ?array
    {
        if (!is_file(CACHE_BACKOFF_FILE)) {
            return null;
        }
        clearstatcache(true, CACHE_BACKOFF_FILE);
        $decoded = json_decode((string) file_get_contents(CACHE_BACKOFF_FILE), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Minimal two-airport fixture for the worker exit-code test. vrm9x has a
     * VRM station_power block; vrm9y does not. Both are enabled and listed so
     * the only exit-2 path is breaker gating (worker pre-check; the provider's
     * in-fetch entry check throws the same skip if ever reached).
     */
    private function writeExit2FixtureConfig(): string
    {
        $config = [
            'airports' => [
                'vrm9x' => [
                    'name' => 'VRM Resilience Test Site',
                    'enabled' => true,
                    'limited_availability' => true,
                    'station_power' => [
                        'provider' => 'vrm',
                        'config' => [
                            'installation_id' => 999999,
                            'access_token' => self::TOKEN,
                        ],
                    ],
                ],
                'vrm9y' => [
                    'name' => 'VRM Resilience Control Site',
                    'enabled' => true,
                    'limited_availability' => true,
                ],
            ],
        ];

        $path = $this->testRoot . '/airports-exit2.json';
        file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT));

        return $path;
    }

    /**
     * Two-process bucket race fixture. Both processes share one bucket root
     * and one pinned clock; the worker budget is too small to wait for any
     * refill, so every bucket wait collapses to zero and the shared file
     * only ever sees takes, never refills. The single burst token is settled
     * by the first take under flock. Prints "allowed" and exits 0 when the
     * fetch completes, "denied" and exits 1 when throttled.
     */
    private function writeBucketRaceWorkerScript(): string
    {
        $script = <<<'PHP'
<?php
declare(strict_types=1);

// Same seam as scripts/fetch-station-power.php: pin the cache base to the
// isolated directory before cache-paths.php locks it in.
$testCacheDir = getenv('TEST_CACHE_DIR');
if (is_string($testCacheDir) && $testCacheDir !== '' && !defined('CACHE_BASE_DIR')) {
    define('CACHE_BASE_DIR', rtrim($testCacheDir, '/'));
}

// The child does not load tests/bootstrap.php, so it needs the sandbox
// redirects the bootstrap provides. Without AVIATIONWX_LOG_DIR, provider
// warnings land in the production /var/log/aviationwx default. The parent
// also points CONFIG_PATH at a fixture, so the logger's config-gated
// forwarding never reads the real config/airports.json.
$testLogDir = getenv('TEST_LOG_DIR');
if (is_string($testLogDir) && $testLogDir !== '' && !defined('AVIATIONWX_LOG_DIR')) {
    define('AVIATIONWX_LOG_DIR', rtrim($testLogDir, '/'));
}

require_once getenv('SPW_PROVIDER_SCRIPT');

$GLOBALS['upstreamRateLimitTestRoot'] = getenv('SPW_BUCKET_ROOT');
$GLOBALS['stationPowerTestNow'] = (float) getenv('SPW_PINNED_NOW');
$GLOBALS['stationPowerTestSkipSleep'] = true;
$GLOBALS['stationPowerTestSleepAccumulatedSeconds'] = 0;
$GLOBALS['stationPowerTestVrmHttpGetHandler'] = static function (string $url, string $token): array {
    return ['http_code' => 200, 'body' => '{}', 'headers' => []];
};
// A worker budget too small to wait for any refill: the loser's stats call
// throttles immediately instead of polling, so the outcome never depends on
// process start order.
$GLOBALS['_aviationwx_worker_start_time'] = time();
$GLOBALS['_aviationwx_worker_timeout'] = 10;

try {
    VrmStationPowerProvider::fetchWithHistory([
        'installation_id' => (int) getenv('SPW_INSTALLATION_ID'),
        'access_token' => (string) getenv('SPW_TOKEN'),
    ]);
    echo "allowed\n";
    exit(0);
} catch (StationPowerVrmThrottledException $e) {
    echo "denied\n";
    exit(1);
}
PHP;

        $path = $this->testRoot . '/bucket-race-worker.php';
        file_put_contents($path, $script);

        return $path;
    }

    /**
     * Run the station power worker as a subprocess against the fixture
     * config and return its exit code.
     */
    private function runStationPowerWorker(string $airportId, string $configFile): int
    {
        $script = dirname(__DIR__, 2) . '/scripts/fetch-station-power.php';
        $cmd = sprintf(
            '%s %s --worker %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($script),
            escapeshellarg($airportId)
        );

        // Pass the parent's resolved cache base so the worker subprocess reads the
        // same backoff file the test seeded. bootstrap.php may have redirected
        // CACHE_BASE_DIR via TEST_CACHE_DIR; the worker does not load that
        // bootstrap, so it honors TEST_CACHE_DIR itself (see the worker's seam).
        // Passing the resolved constant, not getenv('TEST_CACHE_DIR'), keeps the
        // two in step whether or not the suite runs with a disposable cache.
        // TEST_LOG_DIR does the same for the log dir: without it the worker
        // appends to the production /var/log/aviationwx default.
        $workerLogDir = $this->testRoot . '/worker-logs';
        if (!is_dir($workerLogDir)) {
            mkdir($workerLogDir, 0755, true);
        }
        $env = [
            'PATH' => getenv('PATH') !== false ? (string) getenv('PATH') : '/usr/local/bin:/usr/bin:/bin',
            'HOME' => getenv('HOME') !== false ? (string) getenv('HOME') : '/tmp',
            'CONFIG_PATH' => $configFile,
            'APP_ENV' => 'testing',
            'TEST_CACHE_DIR' => CACHE_BASE_DIR,
            'TEST_LOG_DIR' => $workerLogDir,
        ];

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
        $this->assertIsResource($proc, 'Worker subprocess must start');

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($proc);

        $this->assertIsString($stdout);
        $this->assertIsString($stderr);

        return $status;
    }
}