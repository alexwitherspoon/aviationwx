# Testing Guide

This guide covers testing strategies, environment configuration, and how to run tests locally and in CI.

## Overview

AviationWX uses a unified testing strategy based on `APP_ENV`:

| Environment | `APP_ENV` | Config Source | External Services | Port |
|-------------|-----------|---------------|-------------------|------|
| Production | `production` | config/airports.json (host bind mount) | Real APIs | 80/443 |
| Local Dev (real keys) | `development` | mounted config via CONFIG_PATH | Real APIs | 8080 |
| Local Dev (contributors) | `development` | config/airports.json | Auto-mocked | 8080 |
| Testing (Isolated Docker) | `testing` | tests/Fixtures/airports.json.test | Fully mocked | 9080 |
| CI | `testing` | tests/Fixtures/airports.json.test | Fully mocked | 9080 |

## API terminology (Internal vs Public)

| Term | Meaning |
|------|---------|
| **Internal API** | First-party JSON and binary endpoints on the main site host (`api/weather.php`, `api/webcam.php`, `api/notam.php`, ...). Documented in [`docs/API.md`](API.md). Used by the dashboard and site UI; not versioned. |
| **Public API** | Versioned JSON under `https://api.aviationwx.org/v1/...` for integrations, OpenAPI, and embed JSON contracts. |

Reserve **legacy** for older response formats, optional query flags such as `?legacy=1`, vendor hardware lines (e.g. Davis WeatherLink legacy devices), or unrelated features - not for the Internal API weather/webcam routes.

## Quick Start

**⚠️ IMPORTANT: Always run `make test-ci` before committing or pushing code.**

### Pre-Commit Validation (REQUIRED)

```bash
# ✅ REQUIRED before commit/push - matches GitHub Actions exactly
make test-ci
```

**Why `make test-ci` and not `make test`?**

| Command | What It Does | When To Use |
|---------|-------------|-------------|
| `make test-ci` | Full CI validation (syntax check + all tests) | **Before every commit/push** |
| `make test` | PHPUnit only (unit + integration) | Quick iteration during development |
| `make test-unit` | Unit tests only | Fast feedback loop |

**Key Difference**: `make test` only runs PHPUnit, which **only checks syntax of files it loads**. CLI scripts and other files without unit tests won't be validated. `make test-ci` runs explicit PHP syntax checking on **all files**, matching GitHub Actions.

**Real Example**: A syntax error (unmatched brace) in `process-push-webcams.php` passed `make test` locally because no tests load that script, but failed in GitHub CI which runs syntax validation on all files.

**No PHP or composer on the host?** The [Layered Test Image](#layered-test-image-phpunit-suite) runs the PHPUnit Unit suite in Docker on the production image's exact toolchain, with phpunit baked in.

## Scheduled link checks (GitHub Actions)

These jobs use the network and are **not** part of `make test-ci` (unit tests stay deterministic).

| Workflow | What it checks |
|----------|----------------|
| [`.github/workflows/weekly-link-check.yml`](../.github/workflows/weekly-link-check.yml) | Live dashboard URLs (`scripts/link-check.php`), then built-in aviation HTTPS targets (`scripts/check-builtin-aviation-links.php`, URL list from `lib/aviation-region-links.php`). |
| [`.github/workflows/builtin-aviation-links.yml`](../.github/workflows/builtin-aviation-links.yml) | Same built-in probe on PRs and pushes to `main` when `lib/aviation-region-links.php`, the script, or this workflow file changes. |
| [`.github/workflows/production-health-check.yml`](../.github/workflows/production-health-check.yml) | Daily HTTPS probes against production (`scripts/production-health-check.php`; ~1 rps pacing, one `/v1/airports` fetch, three random airports for `/weather` and `/webcams` only, JSON shape checks via `lib/production-health-check-evaluators.php`), then `check-builtin-aviation-links.php`. Requires outbound network; not part of `make test-ci`. |
| [`.github/workflows/weekly-upstream-api-probes.yml`](../.github/workflows/weekly-upstream-api-probes.yml) | Weekly live probes (RainViewer, aviationweather.gov, optional OpenWeatherMap tiles via [`UpstreamApiProbeTest.php`](../tests/Integration/UpstreamApiProbeTest.php)). Uses [`scripts/run-upstream-api-probes-with-retries.sh`](../scripts/run-upstream-api-probes-with-retries.sh) with exponential backoff (5 attempts). Set repository secret `OPENWEATHERMAP_API_KEY` to exercise the tile request; otherwise that test skips. Not part of `make test-ci`. |

Link-check and built-in URL failures usually mean a third party moved or blocked a URL; confirm in a browser, then update the static `url` in profiles or the probe script (for example user-agent or HEAD vs GET behavior), and re-run the failed workflow or `make check-builtin-aviation-links`.

Local manual runs (need outbound HTTPS):

```bash
make production-health-check
php scripts/check-builtin-aviation-links.php
```

### Upstream API probes (RainViewer, METAR, map tiles)

These live in [`tests/Integration/UpstreamApiProbeTest.php`](../tests/Integration/UpstreamApiProbeTest.php). They are **excluded** from the default Integration suite in `phpunit.xml` so `make test-ci` does not depend on third-party uptime or burn API quota.

To run them locally (outbound HTTPS required):

```bash
make test-external-apis
```

That uses [`phpunit.external-apis.xml`](../phpunit.external-apis.xml): `APP_ENV=development`, `RUN_EXTERNAL_UPSTREAM_TESTS=1`, and `CONFIG_PATH` from the environment or `make CONFIG_PATH=/path/to/airports.json test-external-apis` when set; otherwise the Makefile defaults to `config/airports.json.example` before invoking the retry script (PHPUnit reads `CONFIG_PATH`; it is not `force="true"`). The OpenWeatherMap tile test **skips** unless that JSON includes a real `openweathermap_api_key` (for example point it at a config file with real API keys when running manually).

**Scheduled CI:** [`.github/workflows/weekly-upstream-api-probes.yml`](../.github/workflows/weekly-upstream-api-probes.yml) builds `/tmp/upstream-probe-airports.json` from `config/airports.json.example` plus optional repository secret `OPENWEATHERMAP_API_KEY`, then runs `scripts/run-upstream-api-probes-with-retries.sh` with **5 attempts** and exponential backoff (30s, 60s, 120s, 240s, capped at 300s between attempts). Tune with `UPSTREAM_PROBE_MAX_ATTEMPTS`, `UPSTREAM_PROBE_INITIAL_BACKOFF_SEC`, and `UPSTREAM_PROBE_MAX_BACKOFF_SEC` in the workflow file. The probe gate uses `RUN_EXTERNAL_UPSTREAM_TESTS=1` and refuses `CONFIG_PATH` paths containing `airports.json.test` (not `isTestMode()`), so the job still runs when the workspace `config/airports.json` contains test markers.

### NASR schema drift probes

[`tests/Integration/NasrSchemaDriftIntegrationTest.php`](../tests/Integration/NasrSchemaDriftIntegrationTest.php) downloads the current NASR cycle's APT and FRQ zips and asserts their layout and CSV header prefixes still match what the parsers expect (`NASR_CSV_HEADER_PREFIX` in [`lib/nasr/csv-validation.php`](../lib/nasr/csv-validation.php)). It runs in the same `UpstreamApiProbes` suite, so `make test-external-apis` and the weekly job cover it.

A failure here means FAA changed a subscription URL or CSV column before the scheduled refresh could fail. Fix by:

1. Comparing the failing header against the upstream file (download the current cycle zip from the FAA NASR subscription page).
2. Updating the matching prefix in `NASR_CSV_HEADER_PREFIX`, then the parser in [`lib/nasr/parse.php`](../lib/nasr/parse.php) (APT) or [`lib/nasr/frequencies-parse.php`](../lib/nasr/frequencies-parse.php) (FRQ).
3. Regenerating the fixtures under `tests/Fixtures/nasr/` so unit tests track the new shape.

## Isolated Test Environment

The test environment runs in a separate Docker container that is completely isolated from development:

| Aspect | Development | Test |
|--------|-------------|------|
| Port | 8080 | 9080 |
| Cache | `/tmp/aviationwx-cache` | `/tmp/aviationwx-cache-test` |
| Config | Real config (your keys) | Test fixtures |
| Container | `aviationwx-web-local` | `aviationwx-web-test` |

This allows you to run tests without disrupting your development environment or vice versa.

### Test Environment Commands

```bash
# Start isolated test container (automatically cleans cache for fresh state)
make test-up

# Stop test container
make test-down

# View test container logs
make test-logs

# Open shell in test container
make test-shell

# Clean up test environment (removes volumes and cache)
make test-clean
```

**Note:** `make test-up` automatically clears `/tmp/aviationwx-cache-test` before starting, ensuring each test run begins with a clean cache. This guarantees reproducible tests without leftover state from previous runs.

### Running Tests with Isolation

All test commands that use the isolated environment automatically clean the cache before starting, ensuring deterministic test results.

```bash
# E2E tests - cleans cache, starts container, runs tests, stops container
make test-e2e

# Browser tests - uses isolated test environment on port 9080
make test-browser

# Local tests - uses isolated test environment
make test-local

# Smoke test the isolated environment
make smoke-test
```

### Layered Test Image (PHPUnit Suite)

For the PHPUnit suite, the test image is a thin layer on the local production build (`docker/Dockerfile.test` on top of `docker/Dockerfile`). Same PHP, same extensions, same tools as production, plus phpunit baked into the image. No host-side composer or `vendor/` directory needed. The repo is bind-mounted at run time, so tests always run against the code in front of you.

This keeps the test environment honest: a tool missing from the test image cannot hide a production failure, and a tool present only in the test image cannot invent one. The test image deliberately does not have the `exif` PHP extension, and neither does production: the pipeline uses the native reader in `lib/exif-utils.php`, so tests exercise the implementation that ships.

```bash
# Build the prod base + test layer (rebuild after Dockerfile or composer.lock changes)
make build-test-image

# Run the Unit suite in the layered image
make test-docker

# Run a subset
make test-docker PHPUNIT_ARGS='--filter ProcessPoolTest'

# Shell inside the image with the repo mounted
make test-docker-shell

# Run the server-backed tests against the isolated stack
make test-docker-http
```

The Makefile targets pass `-v /var/www/html/vendor` on the `docker run` line. That matters: the repo bind mount hides the image's `vendor/`, and a fresh worktree has none. The anonymous volume re-exposes the dev vendor baked into the image, and `docker run --rm` discards it afterwards, so nothing accumulates. If composer.lock changes, the baked vendor is stale until the next `make build-test-image`. `make test-docker` catches that: the image carries the lock's hash as a label set at build time, and a mismatch fails the run with a rebuild hint instead of testing a stale dependency set.

The image has no HTTP server, so `make test-docker` runs the Unit suite. The server-backed tests run via `make test-docker-http`: it brings up the isolated stack and runs the full Integration suite in-container as www-data, the same pattern CI's native-HTTP step uses (www-data owns the cache, `127.0.0.1` passes the internal-endpoint local-access checks, and the cache path ends in `/cache` as the assertions expect). CI's native-HTTP step runs a four-file subset; this target runs everything. That target needs the host `vendor/`, like every other stack target. The full Integration suite runs green against a fresh stack: the rate-limit budget under full-suite load and the fixture-dependent page assertions that used to fail it are fixed (#556).

A handful of Unit tests still skip in the image, and every one is environmental: root-only chroot-repair checks, deploy artifacts (the version file), external network lookups, date-window and APCu-config guards, and one HTTP-dependent test that lives in tests/Unit. They pass wherever the prerequisite exists. The SSH key tests need a passwd entry for the run uid, so the image bakes one in for uid 1000; hosts on other uids still skip there, with no regression.

This complements the isolated test container above, it does not replace it: the E2E tests still need a server to hit (`make test-e2e`).

### Running Both Environments Simultaneously

You can run both development and test environments at the same time:

```bash
# Terminal 1: Start development (port 8080)
make dev

# Terminal 2: Run tests in isolated environment (port 9080)
make test-e2e
```

### Run All Tests

```bash
# Run unit + integration tests (FAST, but doesn't catch all issues)
make test

# Run only unit tests (fast)
make test-unit

# Run only integration tests
make test-integration

# Run browser tests (uses isolated test container on port 9080)
make test-browser
```

### Run Specific Test

```bash
# Single test file
vendor/bin/phpunit tests/Unit/ConfigValidationTest.php

# Single test method
vendor/bin/phpunit --filter testValidAirportId tests/Unit/ConfigValidationTest.php

# Test suite
vendor/bin/phpunit --testsuite Unit
```

## Test Suites

### Unit Tests (`tests/Unit/`)

Fast, isolated tests that don't require running containers.

```bash
vendor/bin/phpunit --testsuite Unit
```

**What they test:**
- Configuration validation
- **Operator identity:** `tests/Unit/OperatorConfigTest.php` covers weathercam and weather-source defaults, airports.json matching (not live fused weather), and `GET` `operator` query parsing. Config slug validation is in `tests/Unit/ConfigValidationTest.php`. Camera metadata includes `operator` in `tests/Unit/PublicApiWebcamMetadataTest.php`. `GET /v1/weathercam/bulk` catalog composition, config-SHA cache, and absolute image URLs are in `tests/Unit/PublicApiWeathercamBulkTest.php`.
- Weather calculations
- Data parsing and formatting
- Utility functions
- **Tempest / WeatherFlow:** `tests/Unit/TempestAdapterTest.php` locks in federated parsing, **`obs_st` device row normalization**, ST device discovery from `/stations` JSON, device fallback when federated `obs` is empty, URL builders, and rejection of malformed `obs[0]` list payloads (safety). Related error-path coverage: `tests/Unit/ErrorHandlingTest.php` (Tempest malformed `obs`). Mock routing for `swd.weatherflow.com` is **path-specific** in `lib/test-mocks.php` (station vs `/rest/stations/` vs `/observations/device/`).

### Integration Tests (`tests/Integration/`)

Tests that verify component interactions.

```bash
vendor/bin/phpunit --testsuite Integration
```

**What they test:**
- API endpoint responses
- **Public API `operator` query:** `tests/Integration/PublicApiOperatorTest.php` (running stack, typically `TEST_API_URL=http://localhost:9080`). Airport list membership and `webcam_count` use airports.json. Optional `has_webcams` / `has_weather` filter the list and are not operator-sliced; `webcam_count` still counts matching weathercams when `operator` is set. `GET /v1/weathercam/bulk` is weathercam-only, omits airports with no matching cam, and returns absolute image URLs. Webcam list keeps original indexes. Weather ignores `operator`. Cases skip when no server is listening.
- Cache behavior
- HTML output validation
- Webcam refresh initialization

**`MetricsInternalHealthEndpointsIntegrationTest` (`tests/Integration/MetricsInternalHealthEndpointsIntegrationTest.php`):** Exercises `health/variant-health-flush.php`, `health/status-bundle-mirror-refresh.php`, and the matching `*_via_http()` helpers in `lib/metrics.php`. Endpoints only allow `REMOTE_ADDR` loopback; curling from the host to a published Docker port often yields **403**, so the tests **skip** with an explanation. Run from **inside** the web container (see the file docblock) or point `TEST_API_URL` at a stack where the HTTP client is seen as localhost. If nothing is listening, cases **skip** (`http_code` 0), consistent with other Integration HTTP tests.

**Partner logo HTTP checks (`tests/Integration/PartnerLogoApiTest.php`):** Base URL is **`TEST_API_URL`**, then **`TEST_BASE_URL`**, then **`http://localhost:8080`**. `make test-local` / `make test-e2e` set `TEST_API_URL=http://localhost:9080`, so these tests hit the isolated stack when it is running. **`WeatherEndpointTest`** uses **`TEST_API_URL`** only (same default fallback). **`SmokeTest`** uses **`TEST_PROD_URL`**, then **`TEST_API_URL`**, then **`http://localhost:8080`** (optional production smoke via `TEST_PROD_URL`). If nothing is listening, every case **marks itself skipped**, so GitHub Actions jobs without a web server and plain `make test-unit` do not hit the live HTTP path. **Regression coverage without a web server** lives in `tests/Unit/PartnerLogoCachePathsTest.php` (subprocess runs `lib/partner-logo-cache.php` and `api/partner-logo.php` with `CONFIG_PATH` pointed at the fixture config).

**`make test-ci` and integration:** The Makefile treats PHPUnit integration exit code `1` as **warnings** (only exit codes `> 1` fail the target). Treat red integration output seriously even when `make test-ci` prints a green-style summary for that step.

### Node.js unit tests (`tests/js/`)

Small **Node** test runners (no Jest) for shared frontend utilities. Run via `make test-ci` (or `node tests/js/<file>.test.js`).

**Safety-critical**: `tests/js/weather-timestamp-utils.test.js` locks in **observation time vs server fetch time** for the airport "Last updated" line (`pickObservationUnixTimestamp`, `lastUpdatedDateFromWeather`). See [DATA_FLOW.md](DATA_FLOW.md#airport-last-updated-observation-time-vs-fetch-time).

### Browser Tests (`tests/Browser/`)

Playwright-based tests for frontend functionality. These run against the isolated test environment (port 9080).

```bash
# Recommended: Use make target (handles container lifecycle)
make test-browser

# Manual: Run with test container already started
make test-up
cd tests/Browser && npm install && npx playwright test
make test-down

# Override URL (e.g., to test against dev environment)
TEST_API_URL=http://localhost:8080 npx playwright test
```

**What they test:**
- JavaScript functionality
- UI interactions
- API endpoint validation
- Performance optimizations

### E2E Tests

Full end-to-end tests run against the isolated test Docker container (port 9080).

```bash
# Recommended: Ephemeral test run (starts container, tests, stops)
make test-e2e

# Manual: Start test container separately
make test-up
TEST_API_URL=http://localhost:9080 vendor/bin/phpunit --testsuite E2E
make test-down
```

## Configuration System

### How Config Loading Works

```
┌─────────────────────────────────────────────────────────────┐
│                    Config Resolution                         │
├─────────────────────────────────────────────────────────────┤
│ Single function: resolveAirportsConfigFilePath() (config.php)│
│ Used by loadConfig(), getConfigFilePath(), status checks.    │
│                                                              │
│ 1. CONFIG_PATH when the path exists (phpunit.xml / bootstrap) │
│ 2. /var/www/html/secrets/airports.json (Docker)             │
│ 3. config/airports.json                                      │
│ 4. Non-production: AIRPORTS_CONFIG_DIR/airports.json         │
│ 5. /var/www/html/airports.json (last resort)                 │
│                                                              │
│ See docs/CONFIGURATION.md for full detail.                   │
└─────────────────────────────────────────────────────────────┘
```

### Mock Mode Detection

Mock mode activates automatically when:
- `LOCAL_DEV_MOCK=1` environment variable is set, OR
- Config contains test API keys (prefixed with `test_` or `demo_`), OR
- Webcam URLs point to `example.com`

See `lib/config.php:shouldMockExternalServices()` for implementation.

### Test Fixtures

**`tests/Fixtures/airports.json.test`**
- Used by tests via `CONFIG_PATH` (see `phpunit.xml` / `tests/bootstrap.php`) and `resolveAirportsConfigFilePath()`
- Contains airports with test API keys
- Webcam URLs point to `example.com`
- Designed for deterministic, reproducible tests

**`tests/mock-weather-responses.php`**
- Provides mock responses for weather APIs
- Returns consistent, known values for testing
- Covers Tempest, Ambient, WeatherLink, METAR, etc.

**`lib/test-mocks.php`**
- HTTP request interception for test mode
- Routes API calls to mock responses
- Returns placeholder images for webcams

## Environment Variables

| Variable | Values | Default | Description |
|----------|--------|---------|-------------|
| `APP_ENV` | `production`, `development`, `testing` | `production` | Controls environment behavior |
| `CONFIG_PATH` | file path | auto-detected | Explicit config file override |
| `LOCAL_DEV_MOCK` | `1`, `0`, `auto` | `auto` | Force mock mode on/off |
| `TEST_API_URL` | URL | `http://localhost:9080` | Base URL for E2E/browser tests (isolated test environment) |
| `TEST_BASE_URL` | URL | `http://localhost:9080` | Alias for TEST_API_URL (Playwright compatibility) |

### Setting Environment for Tests

**PHPUnit** (automatic via `phpunit.xml`):
```xml
<php>
    <env name="APP_ENV" value="testing" force="true"/>
    <env name="CONFIG_PATH" value="tests/Fixtures/airports.json.test" force="true"/>
</php>
```

**Command line**:
```bash
APP_ENV=testing vendor/bin/phpunit
```

**Docker**:
```bash
docker compose exec -e APP_ENV=testing web vendor/bin/phpunit
```

## Writing Tests

### Test File Location

```
tests/
├── Unit/                    # Fast, isolated tests
│   ├── ConfigValidationTest.php
│   ├── WeatherCalculationsTest.php
│   └── ...
├── Integration/             # Component interaction tests
│   ├── WeatherEndpointTest.php
│   ├── SmokeTest.php
│   └── ...
├── Performance/             # Performance benchmarks
│   └── PerformanceTest.php
├── Browser/                 # Playwright browser tests
│   ├── tests/
│   │   ├── aviationwx.spec.js
│   │   └── ...
│   └── playwright.config.js
├── Fixtures/                # Test data
│   └── airports.json.test
├── Helpers/                 # Test utilities
│   └── TestHelper.php
├── bootstrap.php            # Test bootstrap
└── mock-weather-responses.php
```

### Test Helper Functions

```php
// Create test airport config
$airport = createTestAirport([
    'name' => 'My Test Airport',
    'weather_source' => ['type' => 'tempest']
]);

// Create test weather data
$weather = createTestWeatherData([
    'temperature' => 20.0,
    'wind_speed' => 10
]);

// Assert weather response structure
assertWeatherResponse($response);
```

### Testing Config-Dependent Code

```php
// Test with specific config
public function testWithCustomConfig(): void
{
    // The test environment automatically uses airports.json.test
    $config = loadConfig();
    
    $this->assertArrayHasKey('airports', $config);
    $this->assertArrayHasKey('kspb', $config['airports']);
}
```

### Testing with Mocked HTTP

```php
// In test mode, HTTP calls are automatically mocked
public function testWeatherFetch(): void
{
    // This will use mock responses from mock-weather-responses.php
    $weather = fetchWeather('kspb');
    
    $this->assertArrayHasKey('temperature', $weather);
}
```

## CI Pipeline

### Workflow Structure

The CI runs on every push and pull request:

1. **PHP Syntax Validation** - `php -l` on ALL files (catches syntax errors in untested scripts)
2. **Unit Tests** - Fast, isolated tests
3. **Integration Tests** - Component tests
4. **Critical Safety Tests** - Weather calculations, error handling
5. **JavaScript Validation** - Syntax check on JS files
6. **JSON Validation** - Config file syntax
7. **Config Utilities Tests** - Verify config parsing
8. **Docker Build** - Build and cache image
9. **E2E Tests** - Full system tests with Docker
10. **Browser Tests** - Playwright tests (parallel matrix)

### Running CI Tests Locally

**Always run before committing:**
```bash
make test-ci
```

This runs the **exact same** validation as GitHub Actions, including:
- PHP syntax check on all `.php` files (not just those with tests)
- All PHPUnit test suites
- JavaScript syntax validation
- JSON validation
- Config utilities tests

**Why this matters**: PHPUnit only validates files it loads. CLI scripts, utility scripts, and other standalone files won't be checked unless you run `make test-ci`.

### CI Environment

- PHP 8.4 with extensions: apcu, gd, zip, curl
- Composer dependencies cached
- Docker images cached via GitHub Actions cache
- Test fixtures used (no production secrets)

### Test Results

Test results are uploaded as artifacts:
- `unit-results.xml` - Unit test JUnit report
- `integration-results.xml` - Integration test JUnit report
- `playwright-report/` - Browser test HTML report

## Troubleshooting

### Tests Fail Locally but Pass in CI

1. **Check APP_ENV**: Ensure `APP_ENV=testing` is set
2. **Check config**: Verify using test fixtures, not production config
3. **Clear cache**: Run `cleanTestCache()` or delete cache files

### Mock Mode Not Activating

1. **Check config contents**: API keys should start with `test_` or `demo_`
2. **Check LOCAL_DEV_MOCK**: Set explicitly if auto-detection fails
3. **Check APP_ENV**: `testing` mode always enables mocks

### Browser Tests Failing

1. **Install dependencies**: `cd tests/Browser && npm install`
2. **Install browsers**: `npx playwright install chromium`
3. **Check test container**: Ensure test container is running (`make test-up`)
4. **Check port**: Tests default to port 9080 (isolated test environment)

### Test vs Dev Environment Conflicts

If tests are hitting your dev environment or vice versa:

1. **Check port**: Dev uses 8080, tests use 9080
2. **Check containers**: `docker ps` should show separate containers
3. **Check cache**: Dev uses `/tmp/aviationwx-cache`, tests use `/tmp/aviationwx-cache-test`
4. **Clean start**: `make test-clean` removes test volumes and cache

### Cache Conflicts

```bash
# Clean test cache (PHPUnit tests on host)
php -r "require 'tests/bootstrap.php'; cleanTestCache();"

# Clean isolated test environment cache
make test-clean

# Or manually for host cache
rm -rf cache/weather_*.json cache/webcams/ cache/backoff.json

# Manually for Docker test cache
rm -rf /tmp/aviationwx-cache-test
```

## Best Practices

### 1. Use Test Fixtures

Don't create production config files for testing. Use the test fixtures:

```php
// ✅ Good: Uses test fixtures
putenv('CONFIG_PATH=tests/Fixtures/airports.json.test');

// ❌ Bad: Creates production-like files
file_put_contents('config/airports.json', $testConfig);
```

### 2. Isolate Tests

Each test should be independent:

```php
protected function setUp(): void
{
    parent::setUp();
    cleanTestCache(); // Start fresh
}

protected function tearDown(): void
{
    cleanTestCache(); // Clean up
    parent::tearDown();
}
```

### 3. Use Meaningful Assertions

```php
// ✅ Good: Clear, specific assertion
$this->assertEquals('VFR', $weather['flight_category'], 
    'Expected VFR flight category for clear conditions');

// ❌ Bad: Vague assertion
$this->assertTrue(isset($weather['flight_category']));
```

### 4. Test Edge Cases

```php
public function testHandlesEmptyResponse(): void { ... }
public function testHandlesMalformedData(): void { ... }
public function testHandlesTimeout(): void { ... }
```

## Safety-Critical Weather Tests

Aviation weather is safety-critical. The following tests ensure data integrity:

### Weather Data Validation Tests (`tests/Unit/WeatherDataValidationTest.php`)

Tests that verify weather data is within physically possible ranges. These catch:
- **Unit conversion errors**: API returning pressure in wrong units (e.g., hundredths of inHg)
- **API format changes**: New API versions returning data in different formats
- **Data corruption**: Invalid values that would produce dangerous flight calculations

**Key tests:**
- Pressure bounds (28-35 inHg is valid; 3000+ is obviously wrong)
- Temperature bounds (-90°C to +60°C)
- Pressure altitude bounds (-5000 to +50000 ft)
- Humidity bounds (0-100%)

### Weather Adapter Unit Conversion Tests (`tests/Unit/WeatherAdapterUnitConversionTest.php`)

Tests each weather adapter's unit conversion logic with edge cases:
- **SynopticData**: Handles altimeter in hundredths of inHg (actual production bug)
- **METAR**: Converts hPa to inHg correctly
- **Tempest**: Converts mb to inHg correctly
- **Bad API responses**: Simulates API returning values in wrong units

**Example - Test that catches the production bug:**
```php
public function testSynopticData_AltimeterInHundredths_CorrectedTo30InHg()
{
    // Simulate API returning altimeter as 3038.93 (hundredths) instead of 30.3893
    $response = json_encode([
        'STATION' => [[
            'OBSERVATIONS' => [
                'altimeter_value_1' => ['value' => 3038.93]  // Bug scenario
            ]
        ]]
    ]);
    
    $parsed = parseSynopticDataResponse($response);
    
    // The fix should correct 3038.93 to 30.3893
    $this->assertEqualsWithDelta(30.3893, $parsed['pressure'], 0.01);
}
```

### Why These Tests Matter

A 2025 production incident showed that SynopticData returned pressure as `3038.93` inHg (instead of `30.3893`), causing:
- **Pressure altitude**: -3,005,848 ft (should have been ~-261 ft)
- **Density altitude**: -1,647 ft (affected by the bad pressure input)

This could have led pilots to incorrect performance calculations. The fix adds:
1. **Universal pressure correction** in `UnifiedFetcher.php` (divides by 100 if > 100)
2. **Bounds validation tests** that would catch similar issues early
3. **Adapter smoke tests** that verify final values are within physical limits

## Upload daemon validation (ProFTPD)

Push webcam FTP uploads run ProFTPD inside the web container. After `make up` (or `make dev`), provision camera users and run the PASV/EPSV gate:

```bash
# Real-key config with push webcam credentials (see LOCAL_SETUP.md)
make up
docker compose -f docker/docker-compose.local.yml -f docker/docker-compose.override.yml exec -T web \
  php /var/www/html/scripts/sync-push-config.php

make validate-upload
```

`make validate-upload` runs `scripts/validate-upload-daemon.sh` in the running container. It checks:

| Check | Purpose |
|-------|---------|
| ProFTPD process | Daemon is running |
| PASV / EPSV | Passive address is not `0.0.0.0` (dual-stack MasqueradeAddress) |
| STOR | Upload path accepts a test file |
| SIGHUP reload | Auth/runtime reload without restart |

Credentials come from `config.upload_health_probe.ftps` when set; otherwise the script uses the first provisioned push webcam user from config. TLS is probed only when `tls.conf` has `TLSEngine on` (production FTPS via `scripts/enable-upload-ftps.sh`).

The gate also checks PASV IPv4 against `/var/lib/aviationwx/upload-endpoints.json` when present. Run `php scripts/refresh-upload-endpoints.php` after `sync-push-config.php` if the cache is missing.

Unit tests: `tests/Unit/ProftpdAuthTest.php`, `tests/Unit/ProftpdConfigTest.php` (syntax check runs unprivileged; skips when `proftpd` is not installed).

## Related Documentation

- [Development Setup](LOCAL_SETUP.md) - Local environment setup
- [Architecture](ARCHITECTURE.md) - System design
- [Configuration](CONFIGURATION.md) - Config options
- [Code Style](../CODE_STYLE.md) - Coding standards







