# AviationWX Docker Management
# Quick commands for local development and testing
#
# SETUP OPTIONS:
#   With real API keys:  Configure docker-compose.override.yml to mount your airports.json
#   With mock data:      make config-example
#                        Mock mode auto-activates for development
#
# See docs/LOCAL_SETUP.md and docs/TESTING.md for complete documentation.

# docker-compose.override.yml is gitignored: it holds per-developer tweaks
# (source mounts, config paths) and does not exist on a fresh clone. Include
# it only when present, so `make up` works out of the box. Copy
# docker/docker-compose.override.yml.example to it to customize.
COMPOSE_OVERRIDE := $(if $(wildcard docker/docker-compose.override.yml),-f docker/docker-compose.override.yml,)

.PHONY: help init build build-force build-test-image up down down-prod restart logs shell test test-unit test-integration test-external-apis test-browser test-local test-error-detector metrics-test smoke clean config config-check config-example dev update-leaflet test-up test-down test-shell test-logs test-e2e test-clean test-docker test-docker-http test-docker-shell smoke-test station-power-fetch check-builtin-aviation-links verify-wmm-coefficients update-wmm-coefficients

help: ## Show this help message
	@echo ''
	@echo '\033[1mAviationWX Docker Management\033[0m'
	@echo '============================'
	@echo ''
	@echo '\033[1;33mDevelopment:\033[0m'
	@grep -E '^(dev|up|down|down-prod|restart|logs|shell|station-power-fetch):.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-22s\033[0m %s\n", $$1, $$2}'
	@echo ''
	@echo '\033[1;33mTesting:\033[0m'
	@grep -E '^(test|test-ci|test-unit|test-integration|test-external-apis|test-e2e|test-browser|test-local|test-docker|test-docker-http|test-docker-shell|metrics-test|smoke|smoke-test|check-builtin-aviation-links|verify-wmm-coefficients|update-wmm-coefficients):.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'
	@echo ''
	@echo '\033[1;33mTest Environment (Isolated):\033[0m'
	@grep -E '^(test-up|test-down|test-shell|test-logs|test-clean):.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'
	@echo ''
	@echo '\033[1;33mConfiguration:\033[0m'
	@grep -E '^(init|config|config-check|config-example|runways-cache-reset):.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'
	@echo ''
	@echo '\033[1;33mBuild & Cleanup:\033[0m'
	@grep -E '^(build|build-force|build-test-image|clean|update-leaflet):.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'
	@echo ''
	@echo 'See docs/LOCAL_SETUP.md for complete setup guide'
	@echo ''

init: ## Initialize environment (copy env.example to .env)
	@if [ ! -f .env ]; then \
		echo "Creating .env from config/env.example..."; \
		cp config/env.example .env; \
		echo "✓ Created .env - please edit with your settings"; \
	else \
		echo "✓ .env already exists"; \
	fi
	@chmod +x config/docker-config.sh

config: ## Generate configuration from .env
	@bash config/docker-config.sh

runways-cache-reset: ## Reset runway cache (delete and regenerate)
	@echo "Resetting runway cache..."
	@rm -f cache/runways/runways_data.json
	@rm -f /tmp/aviationwx-cache/runways/runways_data.json
	@echo "Regenerating runway cache (requires network)..."
	@php scripts/fetch-runways.php
	@echo "✓ Runway cache reset complete"

config-check: ## Validate current configuration and show mock mode status
	@php scripts/config-check.php

config-example: ## Create config/airports.json from the example (mock mode, fresh bridge api_key)
	@if [ -d config/airports.json ]; then \
		echo "❌ ERROR: config/airports.json is a directory, not a file."; \
		echo "   This happens when 'docker compose up' ran before the file"; \
		echo "   existed: Docker created the mount source as a directory."; \
		echo "   Fix: sudo rm -rf config/airports.json (Docker creates it"; \
		echo "   root-owned), then re-run 'make config-example'."; \
		exit 1; \
	elif [ -f config/airports.json ]; then \
		echo "⚠️  config/airports.json already exists"; \
		echo "   Remove it first if you want to reset: rm config/airports.json"; \
	else \
		if ! command -v php >/dev/null 2>&1; then \
			echo "❌ ERROR: php not found on PATH; generating the bridge api_key needs the PHP CLI."; \
			echo "   Install it: sudo apt install php-cli (Debian/Ubuntu) or brew install php (macOS)."; \
			echo "   No PHP? Manual fallback: cp config/airports.json.example config/airports.json"; \
			echo "   (mock mode works with the example placeholder key). Details: docs/LOCAL_SETUP.md"; \
			exit 1; \
		fi; \
		cp config/airports.json.example config/airports.json || { rm -f config/airports.json; echo "❌ ERROR: could not copy config/airports.json.example"; exit 1; }; \
		KEY=$$(php scripts/generate-bridge-api-key.php) || { echo "❌ ERROR: bridge api_key generation failed"; rm -f config/airports.json; exit 1; }; \
		if [ -z "$$KEY" ]; then \
			echo "❌ ERROR: bridge api_key generation returned an empty key"; \
			rm -f config/airports.json; \
			exit 1; \
		fi; \
		php -r '$$path=$$argv[1]; $$key=$$argv[2]; $$placeholder="awxb_EXAMPLEDONOTUSE000000000000000000000000000000000"; require "./lib/bridge/keys.php"; $$raw=file_get_contents($$path); if ($$raw===false || strpos($$raw, $$placeholder)===false) { fwrite(STDERR, "ERROR: example bridge api_key placeholder missing\n"); exit(1);} if (substr_count($$raw, $$placeholder)!==1) { fwrite(STDERR, "ERROR: expected exactly one example placeholder, found ".substr_count($$raw, $$placeholder)."\n"); exit(1);} if (strpos($$raw, "\"".$$placeholder."\"")===false) { fwrite(STDERR, "ERROR: example placeholder is not a complete JSON string value\n"); exit(1);} if (!isValidBridgeApiKeyShape($$key)) { fwrite(STDERR, "ERROR: generated bridge api_key failed shape validation\n"); exit(1);} $$new=str_replace($$placeholder, $$key, $$raw); if (strpos($$new, $$placeholder)!==false) { fwrite(STDERR, "ERROR: placeholder survived substitution\n"); exit(1);} $$cfg=json_decode($$new, true); if (json_last_error()!==JSON_ERROR_NONE || !is_array($$cfg)) { fwrite(STDERR, "ERROR: substituted config is not valid JSON\n"); exit(1);} require "./lib/config.php"; $$v=validateRuntimeConfigSchema($$cfg); if (empty($$v["valid"])) { fwrite(STDERR, "ERROR: generated config failed schema validation: ".implode("; ", $$v["errors"])."\n"); exit(1);} if (file_put_contents($$path, $$new)===false) { fwrite(STDERR, "ERROR: could not write the substituted config\n"); exit(1);}' config/airports.json "$$KEY" || { echo "❌ ERROR: could not substitute the bridge api_key placeholder"; rm -f config/airports.json; exit 1; }; \
		echo "✓ Created config/airports.json from example"; \
		echo "  Generated a fresh bridges[].api_key (do not commit it)"; \
		echo "  Mock mode will auto-activate (test API keys detected)"; \
		echo "  Run 'make dev' to start development server"; \
	fi

build: ## Build Docker containers (local development)
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) build

build-force: ## Force rebuild Docker containers (no cache)
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) build --no-cache

up: build ## Start containers (local development)
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) up -d

down: ## Stop local development containers
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) down

down-prod: ## Stop production containers
	@docker compose -f docker/docker-compose.prod.yml down

restart: ## Restart containers (quick restart, doesn't pick up env var changes)
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) restart

restart-env: ## Restart containers and recreate to pick up environment variable changes
	@echo "Recreating containers to pick up environment variable changes..."
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) up -d --force-recreate
	@echo "✓ Containers recreated - environment variables updated"

logs: ## View container logs
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) logs -f

shell: ## Open shell in web container
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) exec web bash

validate-upload: ## PASV/EPSV probe gate for ProFTPD (requires running web container + sync-push-config)
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) exec -T web \
		bash /var/www/html/scripts/validate-upload-daemon.sh

refresh-upload-endpoints: ## Refresh upload endpoint cache (DNS, PASV masquerade, capabilities)
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) exec -T web \
		php /var/www/html/scripts/refresh-upload-endpoints.php

# Manual refresh of station power cache (same as scheduler worker; needs containers: make up)
# Runs as www-data, not root: the worker writes the shared token bucket and
# circuit breaker state files under cache/, and the scheduler runs as
# www-data (see docker/docker-entrypoint.sh). State files created by root
# here would leave the scheduler unable to update them, and the limiter
# fails open: it allows requests without recording a token.
station-power-fetch: ## Refresh station power for one airport (usage: make station-power-fetch AIRPORT=2u7)
	@if [ -z "$(AIRPORT)" ]; then \
		echo "Usage: make station-power-fetch AIRPORT=<airport_id>"; \
		echo "Example: make station-power-fetch AIRPORT=2u7"; \
		exit 2; \
	fi
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) exec -u www-data -T web php /var/www/html/scripts/fetch-station-power.php --worker "$(AIRPORT)"

test: ## Run all PHPUnit tests (unit + integration)
	@echo "Running all tests..."
	@APP_ENV=testing vendor/bin/phpunit --testdox

test-ci: ## Run all tests that GitHub CI runs (comprehensive)
	@echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
	@echo "Running CI Test Suite (matches GitHub Actions)"
	@echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
	@echo ""
	@echo "1️⃣  Validating PHP syntax..."
	@bash -c 'errors=$$(find . -name "*.php" -not -path "./vendor/*" -exec php -l {} \; 2>&1 | grep -v "No syntax errors" | grep -v "Deprecated:" | grep -v "PHP Deprecated:" || true); \
	if [ ! -z "$$errors" ]; then echo "❌ PHP syntax errors found:"; echo "$$errors"; exit 1; else echo "✓ All PHP files have valid syntax"; fi'
	@echo ""
	@echo "1b️⃣  Validating shell scripts (upstream probes, SFTP chroot repair)..."
	@bash -n scripts/run-upstream-api-probes-with-retries.sh && echo "✓ Upstream probe retry script syntax OK" || { echo "❌ bash -n failed for scripts/run-upstream-api-probes-with-retries.sh"; exit 1; }
	@bash -n scripts/repair-sftp-chroot-permissions.sh && bash -n scripts/set-cache-permissions.sh && echo "✓ SFTP/cache permission scripts syntax OK" || { echo "❌ bash -n failed for permission scripts"; exit 1; }
	@echo ""
	@echo "2️⃣  Running Unit Tests..."
	@APP_ENV=testing vendor/bin/phpunit --testsuite Unit --testdox --log-junit unit-results.xml --no-coverage; \
	exit_code=$$?; \
	if [ "$$exit_code" -ne 0 ]; then echo "❌ Unit tests failed (exit $$exit_code)"; exit 1; else echo "✓ Unit tests passed"; fi
	@echo ""
	@echo "3️⃣  Running Integration Tests..."
	@TEST_API_URL="$${TEST_API_URL:-http://127.0.0.1:9}" \
		APP_ENV=testing vendor/bin/phpunit --testsuite Integration --testdox --log-junit integration-results.xml --no-coverage; \
	exit_code=$$?; \
	if [ "$$exit_code" -ne 0 ]; then echo "❌ Integration tests failed (exit $$exit_code)"; exit 1; else echo "✓ Integration tests passed"; fi
	@echo ""
	@echo "3b️⃣ Running Native HTTP Integration Tests..."
	@set -eu; \
	cleanup() { $(MAKE) test-down; }; \
	trap cleanup EXIT; \
	$(MAKE) test-up; \
	TEST_CACHE_DIR="/tmp/aviationwx-cache-test" APP_ENV=testing TEST_API_URL="http://127.0.0.1:9080" \
		vendor/bin/phpunit tests/Integration/PublicApiWebcamTest.php tests/Integration/PublicApiWifiLoggerUploadTest.php \
		tests/Integration/NotamApiServeStateTest.php --testdox --no-coverage; \
	echo "✓ Native HTTP integration tests passed"
	@echo ""
	@echo "4️⃣  Running Critical Safety Tests..."
	@APP_ENV=testing vendor/bin/phpunit tests/Unit/WeatherCalculationsTest.php --testdox --stop-on-failure --no-coverage; \
	exit_code=$$?; if [ "$$exit_code" -ne 0 ]; then echo "❌ WeatherCalculationsTest failed"; exit 1; fi
	@APP_ENV=testing vendor/bin/phpunit tests/Unit/ErrorHandlingTest.php --testdox --stop-on-failure --no-coverage; \
	exit_code=$$?; if [ "$$exit_code" -ne 0 ]; then echo "❌ ErrorHandlingTest failed"; exit 1; fi
	@APP_ENV=testing vendor/bin/phpunit tests/Unit/WeatherAggregatorTest.php --testdox --stop-on-failure --no-coverage; \
	exit_code=$$?; if [ "$$exit_code" -ne 0 ]; then echo "❌ WeatherAggregatorTest failed"; exit 1; fi
	@APP_ENV=testing vendor/bin/phpunit tests/Unit/MagneticDeclinationSafetyTest.php --testdox --stop-on-failure --no-coverage; \
	exit_code=$$?; if [ "$$exit_code" -ne 0 ]; then echo "❌ MagneticDeclinationSafetyTest failed"; exit 1; fi
	@APP_ENV=testing vendor/bin/phpunit tests/Unit/WindRoseSafetyTest.php --testdox --stop-on-failure --no-coverage; \
	exit_code=$$?; if [ "$$exit_code" -ne 0 ]; then echo "❌ WindRoseSafetyTest failed"; exit 1; fi
	@echo "✓ Critical safety tests passed"
	@echo ""
	@echo "5️⃣  Validating JavaScript..."
	@php scripts/validate-javascript.php
	@echo ""
	@echo "5n️⃣  npm install (JS unit test dependencies: jsdom, eslint, …)..."
	@npm install
	@echo ""
	@echo "5a️⃣  Wind Rose Safety Tests (JS)..."
	@node tests/js/wind-rose.test.js || { echo "❌ Wind rose JS tests failed"; exit 1; }
	@echo ""
	@echo "5a0c️⃣  Density Altitude Performance Display Tests (JS)..."
	@node tests/js/density-altitude-performance-display.test.js || { echo "❌ DA performance display JS tests failed"; exit 1; }
	@echo ""
	@echo "5a0️⃣  Wind Calm Policy Tests (JS)..."
	@node tests/js/wind-calm-policy.test.js || { echo "❌ Wind calm policy JS tests failed"; exit 1; }
	@echo ""
	@echo "5a0d️⃣  Runway Display Wind Tests (JS)..."
	@node tests/js/runway-display-wind.test.js || { echo "❌ Runway display wind JS tests failed"; exit 1; }
	@echo ""
	@echo "5a0d1️⃣  Runway Display Wind Arrow Tests (JS)..."
	@node tests/js/runway-display-wind-arrows.test.js || { echo "❌ Runway display wind arrow JS tests failed"; exit 1; }
	@echo ""
	@echo "5a0e️⃣  Runway Display Render Tests (JS)..."
	@node tests/js/runway-display-render.test.js || { echo "❌ Runway display render JS tests failed"; exit 1; }
	@echo ""
	@echo "5a0e1️⃣  Runway Compass Curve Tests (JS)..."
	@node tests/js/wind-runway-curve.test.js || { echo "❌ Runway compass curve JS tests failed"; exit 1; }
	@echo ""
	@echo "5a0b️⃣  Outage Display Sync Tests (JS)..."
	@node tests/js/outage-display-sync.test.js || { echo "❌ Outage display sync JS tests failed"; exit 1; }
	@echo ""
	@echo "5a1️⃣  Weather Timestamp Utilities Tests (JS)..."
	@node tests/js/weather-timestamp-utils.test.js || { echo "❌ Weather timestamp JS tests failed"; exit 1; }
	@echo ""
	@echo "5a1b️⃣  Runway Label Layout Tests (JS)..."
	@node tests/js/runway-label-layout.test.js || { echo "❌ Runway label layout JS tests failed"; exit 1; }
	@echo ""
	@echo "5a1b2️⃣  Wind Compass Resize Tests (JS)..."
	@node tests/js/wind-compass-resize.test.js || { echo "❌ Wind compass resize JS tests failed"; exit 1; }
	@echo ""
	@echo "5a1b3️⃣  Water Runway Compass Tests (JS)..."
	@node tests/js/wind-water-runway.test.js || { echo "❌ Water runway compass JS tests failed"; exit 1; }
	@echo ""
	@echo "5a1c️⃣  Status local calendar Tests (JS)..."
	@node tests/js/status-local-calendar.test.js || { echo "❌ Status local calendar JS tests failed"; exit 1; }
	@echo ""
	@echo "5a2️⃣  Webcam Player Cache Tests (JS)..."
	@node tests/js/webcam-player-cache.test.js || { echo "❌ Webcam player cache JS tests failed"; exit 1; }
	@echo ""
	@echo "5a3️⃣  Webcam Player Scroll Lock Tests (JS)..."
	@node tests/js/webcam-player-scroll-lock.test.js || { echo "❌ Webcam player scroll lock JS tests failed"; exit 1; }
	@echo ""
	@echo "5b️⃣  ESLint JavaScript Linting..."
	@if [ -f package.json ]; then \
		npm install && npm run lint:js || { \
			echo ""; \
			echo "❌ ESLint found JavaScript errors. Please fix them."; \
			echo "Parsing errors in PHP-embedded script blocks are often ESLint false positives; fix real rule violations."; \
			exit 1; \
		}; \
	else \
		echo "⚠️  package.json not found, skipping ESLint"; \
	fi
	@echo ""
	@echo "6️⃣  Checking for required files..."
	@bash -c 'required_files=("index.php" "api/weather.php" "api/webcam.php" "lib/config.php" "lib/rate-limit.php" "lib/constants.php" "lib/circuit-breaker.php" "scripts/unified-webcam-worker.php" "lib/push-webcam-validator.php" "scripts/sync-push-config.php" "scripts/repair-sftp-chroot-permissions.sh" "scripts/set-cache-permissions.sh" "pages/status.php"); \
	for file in "$${required_files[@]}"; do if [ ! -f "$$file" ]; then echo "❌ Required file missing: $$file"; exit 1; fi; done; \
	echo "✓ All required files present"'
	@echo ""
	@echo "7️⃣  Validating JSON files..."
	@bash -c 'if [ -f "config/airports.json.example" ]; then \
	php -r "json_decode(file_get_contents(\"config/airports.json.example\"), true); if (json_last_error() !== JSON_ERROR_NONE) { echo \"Invalid JSON: \" . json_last_error_msg() . PHP_EOL; exit(1); }"; \
	echo "✓ config/airports.json.example is valid JSON"; fi'
	@echo ""
	@echo "8️⃣  Testing config utilities..."
	@php scripts/ci-test-config.php
	@echo ""
	@echo "9️⃣  Testing rate limiting functions..."
	@php scripts/ci-test-rate-limit.php
	@echo ""
	@echo "🔟  Testing circuit breaker functions..."
	@php scripts/ci-test-circuit-breaker.php
	@echo ""
	@echo "✅ All CI tests passed!"
	@echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

check-builtin-aviation-links: ## HEAD-probe built-in aviation HTTPS URLs (networked; same as scheduled CI)
	@php scripts/check-builtin-aviation-links.php

verify-wmm-coefficients: ## Compare vendored WMM.COF to NOAA coefficient zip (networked; same as weekly CI)
	@php scripts/verify-wmm-coefficients.php

update-wmm-coefficients: ## Maintainer: refresh WMM.COF, manifest, and golden fixtures from NOAA (networked)
	@php scripts/update-wmm-coefficients.php

# Optional: PHPUNIT_ARGS='--filter NotamScheduleTest' (do not use `make test-unit -- --filter ...`; Make treats --filter as a target)
test-unit: ## Run unit tests only (fast; optional PHPUNIT_ARGS for PHPUnit)
	@echo "Running unit tests..."
	@APP_ENV=testing vendor/bin/phpunit --testsuite Unit --testdox $(PHPUNIT_ARGS)

test-integration: ## Run integration tests (optional PHPUNIT_ARGS for PHPUnit)
	@echo "Running integration tests..."
	@APP_ENV=testing vendor/bin/phpunit --testsuite Integration --testdox $(PHPUNIT_ARGS)

# Live HTTPS to RainViewer, aviationweather.gov, OWM (if API key in the chosen config). Not part of test-ci.
# Honors CONFIG_PATH from the environment or `make CONFIG_PATH=/path/to/airports.json`; defaults to config/airports.json.example.
# Single attempt by default; CI sets UPSTREAM_PROBE_MAX_ATTEMPTS and backoff via the retry script.
test-external-apis: ## Run upstream API probe tests (network; uses phpunit.external-apis.xml)
	@echo "Running upstream API probe tests (live HTTPS)..."
	@export CONFIG_PATH="$${CONFIG_PATH:-$(CURDIR)/config/airports.json.example}"; \
	bash scripts/run-upstream-api-probes-with-retries.sh "$$CONFIG_PATH"

test-browser: test-up ## Run Playwright browser tests (uses isolated test container)
	@echo "Running browser tests against isolated test environment (port 9080)..."
	@cd tests/Browser && npm install && TEST_API_URL=http://localhost:9080 npx playwright test
	@$(MAKE) test-down

test-local: test-up ## Run PHPUnit tests against isolated test container
	@echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
	@echo "Running tests against isolated test environment (port 9080)"
	@echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
	@echo ""
	@echo "Running PHPUnit tests..."
	@TEST_CACHE_DIR=/tmp/aviationwx-cache-test TEST_API_URL=http://localhost:9080 APP_ENV=testing vendor/bin/phpunit --testdox || (echo ""; echo "⚠️  Some tests failed. Check output above."; $(MAKE) test-down; exit 1)
	@$(MAKE) test-down

test-error-detector: ## Test webcam error frame detector (requires running containers)
	@echo "Testing webcam error frame detector..."
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) exec -T web php /var/www/html/scripts/test-error-detector.php || (echo ""; echo "⚠️  Error detector test failed. Check output above."; exit 1)

metrics-test: ## Generate test metrics data for status page visualization
	@echo "Generating test metrics..."
	@php scripts/generate-test-metrics.php
	@echo "✓ Test metrics generated. View at: http://localhost:8080/pages/status.php"

smoke: ## Smoke test main endpoints (requires running containers)
	@echo "Smoke testing..."
	@echo "- Homepage" && curl -sf http://127.0.0.1:8080 >/dev/null && echo " ✓"
	@echo "- Weather (kspb)" && curl -sf "http://127.0.0.1:8080/api/weather.php?airport=kspb" | grep -q '"success":true' && echo " ✓" || echo " ✗"
	@echo "- Webcam fetch script (PHP present)" && docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) exec -T web php -v >/dev/null && echo " ✓ (PHP OK)"

clean: ## Remove containers and volumes
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) down -v
	@docker system prune -f

# Production commands
deploy-prod: ## Deploy to production
	@echo "Deploying to production..."
	@docker compose -f docker/docker-compose.prod.yml up -d --build

logs-prod: ## View production logs
	@docker compose -f docker/docker-compose.prod.yml logs -f

# Quick development workflow
dev: init up logs ## Start development environment

# Testing workflow
test-rebuild: test-local ## Rebuild containers before testing (alias for test-local)

# Minification (CSS minification, also run during Docker image build)
minify: ## Minify CSS (requires perl)
	@sh scripts/minify-css.sh

# Configuration update
update-config: ## Update configuration and restart (recreates containers to pick up env var changes)
	@bash config/docker-config.sh
	@docker compose -f docker/docker-compose.local.yml $(COMPOSE_OVERRIDE) up -d --force-recreate

# Guides validation
validate-guides: ## Validate guides markdown files
	@echo "Validating guides..."
	@php scripts/validate-guides.php

# Guides testing (requires running containers)
test-guides: ## Test guides pages (requires running containers)
	@echo "Testing guides pages..."
	@echo "- Guides index" && curl -sf http://127.0.0.1:8080 -H "Host: guides.localhost" >/dev/null && echo " ✓" || echo " ✗"
	@echo "- Guides 404" && curl -sf http://127.0.0.1:8080/nonexistent -H "Host: guides.localhost" | grep -q "404" && echo " ✓" || echo " ✗"

# Leaflet library management (Leaflet + Leaflet.markercluster)
update-leaflet: ## Update Leaflet and MarkerCluster (install npm packages and copy to public/)
	@echo "Updating Leaflet and Leaflet.markercluster..."
	@npm install
	@npm run build:leaflet
	@echo "✓ Leaflet and Leaflet.markercluster updated successfully"

# =============================================================================
# ISOLATED TEST ENVIRONMENT
# =============================================================================
# These targets manage a separate Docker environment for testing that:
# - Uses port 9080 (not 8080)
# - Has its own cache volume (/tmp/aviationwx-cache-test)
# - Uses test fixtures (tests/Fixtures/airports.json.test)
# - Runs with APP_ENV=testing (full mock mode)
#
# This allows tests to run without disrupting development using production data.

test-up: ## Start isolated test container (port 9080, test fixtures)
	@echo "Starting isolated test environment..."
	# Stop any running stack first. Wiping the cache under a live container
	# orphans its bind mount: the container keeps the deleted inode while the
	# host gets a fresh, disconnected directory, and up -d no-ops on an
	# unchanged config instead of re-binding.
	@docker compose -f docker/docker-compose.test.yml down
	@echo "Cleaning test cache for fresh state..."
	# The container entrypoint chowns this bind mount to www-data (uid 33),
	# so after the first run the host user cannot rm it. Fall back to a root
	# container; if even that fails, print the manual fix instead of reusing
	# a stale cache. Mount /tmp, not the cache dir itself: rm on a bind mount
	# exits 1 (the mount point can't be removed), which trips this chain's own
	# error path. Mount the parent, rm the subdir.
	@rm -rf /tmp/aviationwx-cache-test 2>/dev/null || \
		docker run --rm -v /tmp:/host-tmp alpine:3.25.1 rm -rf /host-tmp/aviationwx-cache-test || \
		{ echo "❌ Cannot clean /tmp/aviationwx-cache-test (www-data-owned from a previous container run)."; \
		  echo "   Fix: sudo rm -rf /tmp/aviationwx-cache-test" >&2; \
		  echo "   Rootless docker? Container root maps to your host user, which cannot delete these files; retry the fallback with -u 33:33." >&2; \
		  exit 1; }
	@mkdir -p /tmp/aviationwx-cache-test
	@test -f vendor/bin/phpunit || (echo "❌ vendor/bin/phpunit missing; run 'composer install' first" >&2; exit 1)
	@docker compose -f docker/docker-compose.test.yml build
	@docker compose -f docker/docker-compose.test.yml up -d
	@echo "Waiting for test container to be healthy..."
	@bash -c 'timeout=60; while [ $$timeout -gt 0 ]; do \
		if docker compose -f docker/docker-compose.test.yml exec -T web curl -sf --max-time 5 http://localhost/ >/dev/null 2>&1; then \
			break; \
		fi; \
		sleep 1; \
		timeout=$$((timeout - 1)); \
	done; \
	if [ $$timeout -le 0 ]; then \
		echo "❌ Test container failed to become healthy"; \
		docker compose -f docker/docker-compose.test.yml logs; \
		exit 1; \
	fi'; \
	# Both curl probes above use --max-time 5, proving mod_php actually
	# serves HTTP responses before PHPUnit hits the server. This prevents
	# the race condition where Apache accepts connections but PHP modules
	# are not yet initialized when test runs begin.
	@bash -c 'ready=false; for i in 1 2 3 4 5; do \
		if docker compose -f docker/docker-compose.test.yml exec -T web curl -sf --max-time 5 http://localhost/ >/dev/null 2>&1; then \
			ready=true; break; fi; sleep 1; done; \
		if [ "$$ready" = "false" ]; then echo "Web server not responding after stabilization window"; exit 1; fi; \
		echo "✓ Test environment ready at http://localhost:9080"'
	# Host-run make targets (test-ci, test-local, test-e2e) still write webcam
	# frames from the host into this bind-mounted cache, so keep the webcams tree
	# writable by both users (#298). CI's native-HTTP step no longer depends on
	# this and runs in-container instead. The NOTAM serve-state test seeds a
	# stale cache file as www-data, so its directory needs the same treatment.
	# Keep the SFTP chroot (/var/sftp) untouched.
	@docker compose -f docker/docker-compose.test.yml exec -T web \
		sh -c 'mkdir -p /var/www/html/cache/webcams /var/www/html/cache/notam && chmod -R a+rwX /var/www/html/cache/webcams /var/www/html/cache/notam'

test-down: ## Stop isolated test container
	@echo "Stopping isolated test environment..."
	@docker compose -f docker/docker-compose.test.yml down
	@echo "✓ Test environment stopped"

test-shell: ## Open shell in test container
	@docker compose -f docker/docker-compose.test.yml exec web bash

test-logs: ## View test container logs
	@docker compose -f docker/docker-compose.test.yml logs -f

test-clean: ## Remove test containers, volumes, and cache
	@echo "Cleaning up test environment..."
	@docker compose -f docker/docker-compose.test.yml down -v
	# Same www-data-owned cache problem test-up handles: the entrypoint
	# chowns it to uid 33, so the host rm can fail. Same fallback chain.
	@rm -rf /tmp/aviationwx-cache-test 2>/dev/null || \
		docker run --rm -v /tmp:/host-tmp alpine:3.25.1 rm -rf /host-tmp/aviationwx-cache-test || \
		{ echo "❌ Cannot clean /tmp/aviationwx-cache-test (www-data-owned from a previous container run)."; \
		  echo "   Fix: sudo rm -rf /tmp/aviationwx-cache-test" >&2; \
		  echo "   Rootless docker? Container root maps to your host user, which cannot delete these files; retry the fallback with -u 33:33." >&2; \
		  exit 1; }
	@echo "✓ Test environment cleaned"

# Layered test image: a thin layer on the local production build (same PHP,
# same extensions, same tools) plus phpunit baked in. No host-side composer
# or vendor/ needed. See docker/Dockerfile.test for the full rationale.
PROD_BASE_IMAGE := aviationwx-prod:local
TEST_IMAGE := aviationwx-test:layered

build-test-image: ## Build local prod base + layered test image (docker/Dockerfile.test)
	docker build -f docker/Dockerfile -t $(PROD_BASE_IMAGE) .
	@h=$$(sha256sum composer.lock 2>/dev/null | cut -d' ' -f1); \
	if [ -z "$$h" ]; then \
		echo "❌ cannot hash composer.lock; the test image would get an empty" >&2; \
		echo "   label and fail test-docker. Check that composer.lock exists." >&2; \
		exit 1; \
	fi; \
	docker build -f docker/Dockerfile.test \
		--build-arg BASE_IMAGE=$(PROD_BASE_IMAGE) \
		--build-arg COMPOSER_LOCK_SHA256=$$h \
		-t $(TEST_IMAGE) .

# test-docker runs the Unit suite only: the image has no server, so the
# server-backed tests would skip by design. They run against the isolated
# compose stack instead (test-docker-http), the same pattern CI uses.
test-docker: ## Run the Unit suite in the layered test image (no server; HTTP tests: test-docker-http)
	@docker image inspect $(TEST_IMAGE) >/dev/null 2>&1 || { \
		echo "❌ $(TEST_IMAGE) not built; run 'make build-test-image' first" >&2; \
		exit 1; \
	}
	# The image bakes vendor/ from composer.lock at build time. If the lock
	# changed since, the baked vendor is stale and the suite would test the
	# wrong dependency set. Fail instead of silently running against it.
	@host_lock=$$(sha256sum composer.lock 2>/dev/null | cut -d' ' -f1); \
	if [ -z "$$host_lock" ]; then \
		echo "❌ composer.lock missing or unreadable; cannot verify the baked vendor." >&2; \
		exit 1; \
	fi; \
	image_lock=$$(docker image inspect $(TEST_IMAGE) \
		--format '{{index .Config.Labels "aviationwx.composer-lock-sha256"}}' 2>/dev/null); \
	if [ "$$host_lock" != "$$image_lock" ]; then \
		echo "❌ The vendor baked into $(TEST_IMAGE) does not match composer.lock." >&2; \
		echo "   The lock changed since the image was built (or the image predates" >&2; \
		echo "   this check). Run 'make build-test-image' to refresh it." >&2; \
		exit 1; \
	fi
	docker run --rm \
		-v "$(CURDIR)":/var/www/html \
		-v /var/www/html/vendor \
		-u $(shell id -u):$(shell id -g) \
		-e APP_ENV=testing \
		-e HOME=/tmp \
		$(TEST_IMAGE) \
		php vendor/bin/phpunit --testsuite Unit --no-coverage $(PHPUNIT_ARGS)

test-docker-shell: ## Open a shell in the layered test image with the repo mounted
	@docker image inspect $(TEST_IMAGE) >/dev/null 2>&1 || { \
		echo "❌ $(TEST_IMAGE) not built; run 'make build-test-image' first" >&2; \
		exit 1; \
	}
	docker run --rm -it \
		-v "$(CURDIR)":/var/www/html \
		-v /var/www/html/vendor \
		-u $(shell id -u):$(shell id -g) \
		-e APP_ENV=testing \
		-e HOME=/tmp \
		$(TEST_IMAGE) \
		bash

# Server-backed tests: the layered image has no HTTP server, so these run
# against the isolated compose stack, in-container as www-data. That is the
# same pattern CI's native-HTTP step uses: www-data owns the cache,
# 127.0.0.1 passes the internal-endpoint local-access checks, and the cache
# path ends in /cache as the path assertions expect. The file set mirrors
# CI's step exactly; widening it (rate-limit budget under full-suite load,
# fixture-dependent page assertions) is tracked in #556. Like the
# other stack targets, this needs the host vendor/ (test-up checks for it).
test-docker-http: test-up ## Run CI's server-backed tests in the stack (in-container www-data, like CI)
	@echo "Running server-backed tests in the isolated stack..."
	@docker compose -f docker/docker-compose.test.yml exec -u www-data -T web \
		env TEST_CACHE_DIR=/var/www/html/cache TEST_API_URL=http://127.0.0.1 APP_ENV=testing \
		php vendor/bin/phpunit \
		tests/Integration/PublicApiWebcamTest.php \
		tests/Integration/PublicApiWifiLoggerUploadTest.php \
		tests/Integration/SubdomainRoutingTest.php \
		tests/Integration/NotamApiServeStateTest.php \
		--testdox --no-coverage $(PHPUNIT_ARGS) \
		|| (echo ""; echo "⚠️  Some server-backed tests failed. Check output above."; $(MAKE) test-down; exit 1)
	@$(MAKE) test-down

test-e2e: ## Run E2E tests with ephemeral test container (starts, tests, stops)
	@echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
	@echo "Running E2E tests with isolated test environment"
	@echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
	@$(MAKE) test-up
	@echo ""
	@echo "Running E2E test suite..."
	@TEST_API_URL=http://localhost:9080 APP_ENV=testing vendor/bin/phpunit --testsuite E2E --testdox || (echo ""; echo "⚠️  E2E tests failed."; $(MAKE) test-down; exit 1)
	@$(MAKE) test-down
	@echo ""
	@echo "✅ E2E tests completed successfully"

smoke-test: ## Smoke test against isolated test environment (port 9080)
	@echo "Smoke testing isolated test environment..."
	@echo "- Homepage" && curl -sf http://127.0.0.1:9080 >/dev/null && echo " ✓"
	@echo "- Weather (kspb)" && curl -sf "http://127.0.0.1:9080/api/weather.php?airport=kspb" | grep -q '"success":true' && echo " ✓" || echo " ✗"
	@echo "- Config check" && docker compose -f docker/docker-compose.test.yml exec -T web php -r "require '/var/www/html/lib/config.php'; echo 'APP_ENV: ' . getenv('APP_ENV') . PHP_EOL; echo 'Mock mode: ' . (shouldMockExternalServices() ? 'YES' : 'NO') . PHP_EOL;" && echo " ✓"

