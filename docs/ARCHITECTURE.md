# Architecture Overview

This document provides an overview of the AviationWX.org codebase structure and architecture.

## Project Structure

```
aviationwx.org/
├── index.php                 # Main router - handles subdomain/query routing
├── pages/
│   ├── airport.php           # Airport page template with weather display
│   ├── homepage.php          # Homepage with airport list
│   ├── status.php            # Status page
│   ├── error-404.php         # 404 error page
│   └── error-404-airport.php # Airport-specific 404 page
├── api/
│   ├── weather.php           # Weather API endpoint
│   ├── webcam.php            # Webcam image server endpoint
│   ├── sitemap.php           # Dynamic XML sitemap generator
│   ├── outage-status.php     # Data outage status API
│   ├── partner-logo.php      # Partner logo caching endpoint
│   └── v1/                   # Versioned public API
│       └── version.php       # Deployment version info for client checking
├── lib/
│   ├── config.php            # Configuration loading and utilities
│   ├── heading-conversion.php # SAFETY-CRITICAL: true↔magnetic heading conversion
│   ├── rate-limit.php        # Rate limiting utilities
│   ├── logger.php            # Logging utilities
│   ├── seo.php               # SEO utilities (structured data, meta tags)
│   ├── constants.php         # Application constants
│   ├── scheduler-daemon-lock.php # Exclusive flock helper for scheduler.php (no path unlink)
│   ├── deploy-drain.php      # Deploy drain markers and pause/force/abandon decisions
│   ├── scheduler-work-registry.php # Registered ProcessPools + enqueue ticks for drain gating
│   ├── circuit-breaker.php   # Circuit breaker for API failures
│   ├── weather-health.php    # Upstream fetch health counters (weather_health.json)
│   ├── notam-health.php      # NMS NOTAM fetch health counters (notam_health.json)
│   ├── upstream-rate-limit.php # Per-credential upstream token bucket (flock)
│   ├── metar-bulk.php        # AWC national METAR bulk ingest and per-station slices
│   ├── nws-points-cache.php  # NWS /points grid lookup TTL cache
│   ├── nws-points-refresh.php # Scheduler-driven /points cache warmup
│   ├── weather-backoff-headers.php # Retry-After / rate-limit header parsing for backoff
│   ├── cache-paths.php       # Shared cache directory path helpers
│   ├── airport-identifiers.php # Airport code validation
│   ├── address-formatter.php # Address formatting utilities
│   ├── partner-logo-cache.php # Partner logo caching
│   ├── partner-logo-luminance.php # Partner logo contrast hints (opaque-pixel luminance)
│   ├── push-webcam-validator.php # Push webcam validation
│   ├── webcam-error-detector.php # Webcam image validation (error frames, uniform color, truncation pads)
│   ├── webcam-format-generation.php # Shared format generation (WebP, JPEG)
│   ├── exif-utils.php        # EXIF timestamp reading, writing, and validation
│   ├── sun/
│   │   └── SunCalculator.php # NOAA-aligned sunrise/sunset/twilight (civil twilight for night mode)
│   ├── notam/
│   │   ├── auth.php          # NMS API authentication (OAuth bearer token)
│   │   ├── fetcher.php       # NOTAM fetching (location + geospatial queries)
│   │   ├── parser.php        # AIXM XML parsing
│   │   ├── filter.php        # Relevance filtering (closures, TFR circle and polygon geometry)
│   │   ├── map-aggregate-cache.php # Unified national airspace store I/O
│   │   └── airspace/         # Normalized airspace ingest platform
│   │       ├── UnifiedNotamFetcher.php # Adapter dispatch entry
│   │       ├── AirspaceAggregator.php  # Record-level merge + field_sources
│   │       └── adapter/      # NMS AIXM, FAA TFR WFS, future providers
│   └── weather/
│       ├── UnifiedFetcher.php # Unified weather fetch pipeline
│       ├── WeatherAggregator.php # Multi-source aggregation logic
│       ├── AggregationPolicy.php # Aggregation rules and preferences
│       ├── calculator.php    # Aviation calculations
│       ├── daily-tracking.php # Daily high/low tracking
│       ├── cache-utils.php   # Cache staleness utilities
│       ├── wind-normalizer.php # Magnetic→true conversion at ingest (PWS sources)
│       ├── source-timestamps.php # Timestamp extraction
│       ├── utils.php         # Weather utilities (timezone, sunrise/sunset, daylight phases)
│       ├── data/             # Data classes
│       │   ├── WeatherSnapshot.php # Complete weather state from source
│       │   ├── WeatherReading.php  # Single field measurement
│       │   └── WindGroup.php       # Grouped wind fields
│       └── adapter/          # Weather API adapters
├── scripts/
│   ├── scheduler.php         # Combined scheduler daemon (weather, webcam, NOTAM); entrypoint starts at boot
│   ├── scheduler-health-check.php # Cron watchdog: recover if daemon missing or unhealthy (not initial start)
│   ├── diagnose-scheduler-duplicates.php # Read-only CLI: list scheduler PIDs and lock summary
│   ├── deploy-drain.php      # CLI: request/wait/status/clear deploy drain markers on cache volume
│   ├── deploy-drain-workers.sh # Host CD wrapper: runs drain CLI inside the live web container before recreate
│   ├── unified-webcam-worker.php # Unified webcam worker (handles both pull and push cameras)
│   ├── fetch-weather.php     # Weather fetcher (worker mode for scheduler)
│   ├── fetch-notam.php       # NOTAM fetcher (worker mode for scheduler)
│   ├── fetch-faa-tfr-wfs.php # National FAA TFR WFS → unified airspace store
│   ├── refresh-metar-bulk.php # AWC national METAR bulk gzip refresh (background)
│   └── refresh-nws-points.php # NWS /points cache warmup (background)
├── health/
│   ├── health.php            # Health check endpoint
│   └── ready.php             # Readiness check endpoint
├── config/
│   ├── airports.json.example # Configuration template
│   ├── version.json          # Deploy version info (generated, gitignored)
│   └── crontab               # Cron job definitions
├── public/
│   ├── css/styles.css        # Application styles
│   ├── js/
│   │   └── timer-lifecycle.js # Timer lifecycle management (deferred)
│   └── favicons/             # Favicon files
├── docker/                   # Docker configuration files
└── tests/                    # Test files
```

## Core Components

### HTTP edge (operator-managed)

The container's Apache serves the dashboard, Public API, and embed pages on a single origin: port 80 inside the container, published through `APP_PORT` by the root compose. TLS termination, hostnames, and any CORS or framing policy live at the operator's edge; see [DEPLOYMENT.md](DEPLOYMENT.md#running-behind-your-own-edge). The app sets no `X-Frame-Options` or Content-Security-Policy headers of its own, so embeds are framable by default; aviationwx.org's production edge adds its own policy per host, and that configuration lives outside this repository.

Self-hosters get same-origin embeds for free: `widget.js` fetches `/api/v1/airports/{id}/embed` on the page's own origin, so `fetch()` from embedded contexts needs no CORS. Operators who split the embed generator and the API across hosts must serve `/api/v1/...` on the embed origin so the widget's fetches stay same-origin.

Bridge appliances authenticate to Public API `/v1/bridge/*` with required `awxb_` keys (`lib/bridge/`). Partner `ak_*` keys remain optional for other v1 routes. Fleet ops cache lives under `cache/bridges/`; weather publish requires an explicit cache-backed `weather_sources` row such as `davis_weatherlink_live` (see [CONFIGURATION.md](CONFIGURATION.md) and [DATA_FLOW.md](DATA_FLOW.md#aviationwx-bridge-push)).

### Routing System (`index.php`)

- **Purpose**: Routes requests to appropriate pages
- **Logic**: 
  - Extracts airport ID from subdomain or query parameter
  - Validates airport exists in configuration
  - Loads airport-specific template
  - Shows homepage if no airport specified

### Weather System (`api/weather.php`)

Part of the **Internal API** (see [API.md](API.md)): JSON for the web dashboard; distinct from the versioned Public API on `api.aviationwx.org`.

- **Purpose**: Fetches and serves weather data as JSON for first-party consumers
- **Key Features**:
  - Supports multiple weather sources (Tempest, Ambient, WeatherLink, PWSWeather, SynopticData, METAR, Nav Canada Weather for Canadian airports, AviationWX Bridge push)
  - **Unified Fetcher** (default): Clean aggregation pipeline with predictable behavior
  - Parallel fetching via `curl_multi` for most sources (`davis_weatherlink_live` / bridge cache and DyaconLive use local-cache / dedicated paths)
  - Field-level source tracking and observation times
  - Per-source staleness checking (3-hour threshold for sensors, METAR has own threshold)
  - Caching with stale-while-revalidate
  - Rate limiting
  - Debug endpoint (`?debug=1`) for troubleshooting
  - Optional backward-compatible response shape (`?legacy=1` query flag; not related to "legacy API" terminology)

**Wind direction**: All internal values use true north. Display layers use `wind_direction_magnetic`; fail closed (`---`) when missing. See [Wind Direction: True North](SAFETY_CRITICAL_CALCULATIONS.md#wind-direction-true-north) and [Wind Direction Conventions by Source](DATA_FLOW.md#wind-direction-conventions-by-source). Conversion in `lib/heading-conversion.php` (safety-critical).

**Data Flow** (Unified Fetcher):
1. Request validation (airport ID, rate limiting)
2. Cache check (fresh/stale/expired)
3. Build source list (primary + backup + METAR)
4. Fetch sources (parallel `curl_multi` for HTTP providers; local-cache resolve for `davis_weatherlink_live` / bridge cache; dedicated paths for DyaconLive / METAR as documented in DATA_FLOW)
5. Parse responses into `WeatherSnapshot` objects
6. Aggregate using `WeatherAggregator` with freshness-based selection:
   - Wind fields must come from single source (complete group)
   - Freshest valid data wins for each field
   - METAR typically provides ceiling and cloud_cover (other sources do not)
7. Add calculated fields (flight category, altitudes, dewpoint spread)
8. Daily tracking (temp extremes, peak gust)
9. Cache and serve response

**Observation vs fetch for "Last updated"**: Aggregate weather JSON includes both observation timestamps (`obs_time_*`, `_field_obs_time_map`) and fetch timestamps (`last_updated_*`). The airport UI must label **observation** time for the human "Last updated" line; see [Airport "Last updated": observation time vs fetch time](DATA_FLOW.md#airport-last-updated-observation-time-vs-fetch-time).

### Scheduler System

**Design**: The scheduler is a dispatcher, not a worker. Its job is to decide *when* refresh is due and to start separate processes that do the work. Fetching, parsing, image processing, and similar I/O stay out of the daemon process so the main loop stays non-blocking and light (short ticks, low memory, one stuck upstream call cannot stall the whole schedule).

**`scripts/scheduler.php`**: Combined scheduler daemon for data refresh
- Runs continuously as a background process: **Docker entrypoint** starts one instance after cache setup; **`scheduler-health-check.php`** (cron, every minute) confirms lock/PID/health and starts a replacement only when recovery is needed
- Dispatches weather, webcam, NOTAM, station power, reference-data / status prewarm, and metrics housekeeping on configurable intervals (minimum 5 seconds, 1-second granularity)
- Starts work via **ProcessPool** workers (concurrency-limited, waited on for deploy drain) or fire-and-forget CLI scripts (background `exec`; not waited on)
- **Live pools** (weather, webcam, NOTAM, station power) use the short deploy-drain force window (`DEPLOY_WORKER_DRAIN_MAX_SECONDS`)
- **Reference pools** (OurAirports probe/bulk, runways merge, NASR APT/FRQ, country resolution) are size-1 ProcessPools with job-specific timeouts; drain waits up to `DEPLOY_WORKER_DRAIN_REFERENCE_MAX_SECONDS` before force-terminate so mid-cycle FAA catalog work is not cut at the live window
- Main loop: due checks, enqueue or spawn, pool cleanup, config reload, deploy-drain evaluation - registered ticks must not block on upstream I/O, image pipelines, geometry builds, or metrics aggregation (fire-and-forget CLI or ProcessPool only)
- Automatically reloads configuration changes without restart

**Work registry (`lib/scheduler-work-registry.php`)**: Drain-aware registration of scheduler work
- ProcessPools register with `setPool` (weather, webcam, NOTAM, station power, plus each reference job). Replacing a pool that still has active children keeps the prior pool in a retiring set until idle or force-terminate, so drain counts stay accurate across config-driven recreation. Reference pools pass class `reference` so drain force timing can differ from live pools.
- Enqueue and background-start logic registers with `registerEnqueueTick` (named ticks such as weather, webcam, reference data, status prewarm, map card, metrics spill/daily/weekly/cleanup/health, variant and upstream health flush). The `reference_data` tick uses `referenceDataEnqueueDueJobs()` for dependency-aware size-1 pool enqueue (not fire-and-forget `exec`).
- Each loop: cleanup finished pool workers, evaluate deploy drain, then run registered enqueue ticks only when new work is allowed
- Active worker counts and force-terminate iterate registered pools only
- New gated work is added by registering a pool and/or tick; ungated paths stay outside the registry (stuck-worker heartbeat cleanup remains in-process control-plane work)

**Deploy worker drain (`lib/deploy-drain.php`)**: Pause new registered work before container recreate
- A deploy process (or an operator) writes `cache/deploy-drain.flag` on the shared cache volume (via `scripts/deploy-drain-workers.sh` running `deploy-drain.php` inside the live web container; the host has no PHP) while Apache continues serving clients
- The scheduler stops running registered enqueue ticks; in-flight ProcessPool workers may finish
- When pools are idle, the scheduler writes `cache/deploy-drain.done` so CD can proceed
- After `DEPLOY_WORKER_DRAIN_MAX_SECONDS`, remaining **live** pool workers are force-terminated (`ProcessPool::cleanup`: SIGTERM, brief wait, then SIGKILL); **reference** pools may continue until idle or `DEPLOY_WORKER_DRAIN_REFERENCE_MAX_SECONDS`, then remaining pools are force-terminated the same way and `.done` is written
- After the active force window + `DEPLOY_WORKER_DRAIN_ABANDON_SECONDS` from drain start (or for an orphan `.done` without a flag), markers are cleared and registered work resumes so a failed recreate cannot leave refresh paused indefinitely
- While drain is active inside that TTL, `scheduler-health-check.php` does not spawn a second daemon when a live scheduler is already present; if the daemon has died, the watchdog may start a replacement (the new process continues under the same drain markers)
- Container entrypoint clears both markers before starting the scheduler
- Registered CLI background ticks are not started during drain; in-flight fire-and-forget CLI processes (metrics, airspace helpers) are not waited on; airport reference catalogs are ProcessPool-owned and are waited on
- Slight data staleness during the drain window is preferred over killing mid-flight webcam or weather pool workers

### Webcam System

**`api/webcam.php`** (Internal API): Serves cached webcam images
- Handles image requests with cache headers
- Returns placeholder if image missing
- Supports multiple formats (WebP, JPEG) with content negotiation
- Format priority: explicit fmt parameter → WebP → JPEG
- **Background refresh**: Serves stale cache immediately, refreshes in background (similar to weather)

**`scripts/unified-webcam-worker.php`**: Unified webcam worker (handles both pull and push cameras)
- Called by scheduler in `--worker` mode for individual airport/camera updates
- Replaces the previous separate `fetch-webcam.php` (pull) and `process-push-webcams.php` (push) workers
- **Architecture**: Uses Strategy Pattern with three main components:
  - `AcquisitionStrategy` interface with `PullAcquisitionStrategy` and `PushAcquisitionStrategy` implementations
  - `ProcessingPipeline` class for standardized image validation, variant generation, and promotion
  - `WebcamWorker` class that orchestrates acquisition and processing
- **Pull cameras**: Supports Static images, MJPEG streams, RTSP/RTSPS (via ffmpeg), federated API
  - **HTTP conditional + checksum** (static URL, federated): Sends `If-None-Match` when ETag cached; on 304 skips download/processing. On 200, compares SHA-256 checksum to cached; skips processing when unchanged. Prevents misrepresenting image age when source has not updated.
- **Push cameras**: Processes FTP/SFTP uploads with adaptive stability detection and batch processing
  - Batch processing: Processes up to 30 files per run to clear backlogs efficiently
  - Processing order: Newest first (pilot safety), then oldest-to-newest (prevent aging out)
  - Extended timeout: 5 minutes when ≥10 files pending
- Generates multiple formats per image (JPEG, WebP) and variants (original, 1080p, 720p, 360p)
- Single image load through pipeline (loads GD resource once, passes through all validation steps)
- Mtime automatically synced to match source image's capture time
- **Reliability features**:
  - Hybrid lock strategy: ProcessPool primary, `flock()` file locks for crash resilience
  - Orphaned staging file cleanup (removes incomplete files from crashed workers)
  - Circuit breaker with exponential backoff
  - Atomic file writes (prevents cache corruption)
  - Push timestamp drift validation (rejects images from cameras with misconfigured clocks)
  - State file validation with graceful recovery from corruption

### NOTAM System

**`api/notam.php`**: Serves NOTAM data to frontend
- Returns filtered NOTAMs as JSON for airport dashboards
- **Re-validates status at serve time** (catches NOTAMs that expired since caching)
- **Failclosed after 1 hour** (returns empty array if cache too old)
- Formats times in airport local timezone
- Includes official FAA NOTAM links

**`api/notam-map.php`**: Internal GeoJSON for the **airports directory map** only (aggregated TFR layer). **Not** a general integration surface: production enforces browser-oriented access (`lib/notam/map-api-access.php`); your edge can add the usual hardening, e.g. returning 403 when `Sec-Fetch-Site` is `cross-site`. Non-production and test mode stay open for local and CI. The map uses a **tap or click popup** for restriction copy (no hover tooltip) so touch UIs avoid duplicate overlays. Serve builds a **map-ready display projection** from the unified airspace store: overlapping circles and polygons that share vertical limits may collapse into one draw feature while the store retains every source record. The directory map signals airspace to research; it is not an authoritative airspace product.

**`lib/notam/`**: NOTAM processing library
- **`auth.php`**: NMS API OAuth authentication (bearer token with auto-refresh)
- **`fetcher.php`**: Dual query strategy (location + geospatial)
- **`parser.php`**: AIXM 5.1.1 XML parsing to structured data
- **`filter.php`**: Relevance filtering (aerodrome closures, TFR text classification, circle and polygon geographic rules)
- **`map-display-projection.php`**: Map-only GeoJSON projection (shared vertical limits + overlap → single footprint)

**`scripts/fetch-notam.php`**: NOTAM fetcher worker
- Called by scheduler for periodic NOTAM updates
- Fetches, parses, filters, and caches NOTAMs per airport

### Station Power (facility metrics)

Optional **station power** telemetry on airport pages for `limited_availability` sites: **`lib/station-power/`** with a **provider** abstraction (canonical JSON cache under `cache/station-power/`, plus a rolling 24h history ring under `cache/station-power-history/` at 15-minute buckets, retention via `station_power_history_retention_hours`). **`scripts/fetch-station-power.php`** runs from the scheduler (or manually with the same `--worker <airport_id>` invocation for an on-demand refresh); **v1** implements the **vrm** provider (upstream HTTP isolated in **`provider/VrmStationPowerProvider.php`**). Fetches are **not** suppressed when the airport is in **maintenance** mode (maintenance is UI-only; **`shouldFetchStationPowerForAirport()`** in **`lib/config.php`**). Staleness and display rules are **separate** from flight-weather data; the UI uses neutral labels only.

**Key Features**:
- **Dual Query Strategy**: 
  - Location query by ICAO, IATA, or FAA identifier (for airport-specific NOTAMs, including FAA-only fields)
  - Geospatial query by coordinates with NMS `feature=AIRSPACE` (TFR-focused); XML pre-filter in `geo-prefilter.php` skips non-TFR payloads before parse (aerodrome closures still come from the location query)
- **Cancellation Filtering**:
  - **Excludes** type='C' (Cancel), NOTAMC, and "CANCELED/CANCELLED" NOTAMs
  - These indicate restrictions are **lifted** (good news, not warnings)
- **Filtering Logic**:
  - **Aerodrome Closures**: QMR*/QFA* Q-codes, FAA scenario 86 / AIXM runway events, or text fallback for DOM closures; plus CLSD/CLOSED text and location match (hazard-only NOTAMs excluded; see [DATA_FLOW.md](DATA_FLOW.md#notam-data-processing))
  - **TFRs**: Text containing "TFR", "TEMPORARY FLIGHT RESTRICTION", or "RESTRICTED AIRSPACE"
- **Geographic relevance** (TFRs only, when identifier and name rules do not already match):
  - Parses coordinate pairs from NOTAM text (`DDMMSSN/DDDMMSSW`)
  - **Circle path** (parsed NM radius in text): first pair is center; haversine distance from airport must be ≤ parsed radius (no additional NM buffer beyond the published circle)
  - **Polygon path** (no parsed radius, ≥3 vertices, closed ring): point-in-polygon in a local NM plane; if outside the ring, distance to nearest edge must be ≤ `TFR_RELEVANCE_BUFFER_NM`; closed ring requires repeated first vertex or **POINT OF ORIGIN** phrase; degenerate area below `TFR_POLYGON_MIN_ABS_DOUBLE_AREA_NM2` is excluded
  - **Legacy path** (no parsed radius, fewer than three vertices): first pair as center with `TFR_DEFAULT_RADIUS_NM` (30 NM) via haversine, with no NM buffer beyond that default disk
  - Uses NOTAM `location` and `airport_name` for non-geographic matches when those fields align with the airport
- **Status Classification**: active, upcoming_today, expired, upcoming_future

### Configuration System (`lib/config.php`)

- **Purpose**: Loads and validates airport configuration
- **Features**:
  - Caching via APCu
  - Automatic cache invalidation on file change
  - Validation functions
  - Airport ID extraction from requests
  - Environment-aware config resolution
  - Mock mode detection for development

**Configuration Resolution Order** (single implementation: `resolveAirportsConfigFilePath()` in `lib/config.php`; used by `loadConfig()`, `getConfigFilePath()`, and status checks):

1. `CONFIG_PATH` when set and the path exists as a regular file (PHPUnit/bootstrap sets this to `tests/Fixtures/airports.json.test`)
2. `/var/www/html/secrets/airports.json` (in-container mount)
3. `config/airports.json` (repository default)
4. Non-production only: `AIRPORTS_CONFIG_DIR/airports.json` (local dev override)
5. `/var/www/html/airports.json` (host mount last resort)

See [CONFIGURATION.md](CONFIGURATION.md) for the same list in the operator guide.

**Key Functions**:
- `resolveAirportsConfigFilePath()`: Locates `airports.json` without loading JSON
- `loadConfig()`: Main entry point, returns validated config
- `isTestMode()`: True when `APP_ENV=testing`
- `isProduction()`: True in production environment
- `shouldMockExternalServices()`: True when APIs should be mocked
- `getConfigFilePath()`: Alias of `resolveAirportsConfigFilePath()` (stable name for callers)

**Country resolution (geometry aggregate)**:
- `scripts/refresh-airport-country-resolution.php` builds `cache/airport_country_resolution.json` from airport coordinates and bundled Admin-0 polygons (`data/geo/ne_110m_admin_0_countries.geojson`, Natural Earth).
- The scheduler evaluates refresh at most hourly (`COUNTRY_RESOLUTION_SCHEDULER_CHECK_INTERVAL`), with an immediate check on the first eligible loop iteration. It runs the script when the aggregate is missing, unreadable, invalid, the schema version mismatches, the embedded `config_sha256` differs from the current `airports.json`, or the aggregate file age exceeds `COUNTRY_RESOLUTION_AGGREGATE_MAX_AGE_SECONDS` (30 days, geometry refresh policy).
- `loadConfig()` merges the aggregate into each airport as `_country_resolution_geo_iso` only when SHA matches (strict; no merge on mismatch). If the file is missing, invalid, or mismatched, merged geometry keys are cleared so APCu-backed config does not retain stale auto-geometry. Effective ISO comes from `getEffectiveIso3166Alpha2ForAirport()` in `lib/config.php` (ICAO letter-scheme fallback uses `inferIso3166Alpha2FromIcaoPrefix()` when `iso_country` is absent); built-in external links are resolved from `lib/aviation-region-links.php` using `aviationLinkRegionFromIso()` and region profiles.

**Mock Mode Detection**:
Mock mode activates automatically when:
- `LOCAL_DEV_MOCK=1` environment variable is set, OR
- `APP_ENV=testing`, OR
- Config contains test API keys (`test_*` or `demo_*` prefix), OR
- Webcam URLs point to `example.com`

See [TESTING.md](TESTING.md) for detailed testing documentation.

### Mock Infrastructure

**`lib/test-mocks.php`**: HTTP response mocking for weather APIs
- Intercepts `curl` and `file_get_contents` calls in test mode
- Returns consistent mock responses for all weather providers
- Enables deterministic testing without real API keys

**`lib/mock-webcam.php`**: Placeholder webcam image generation
- Generates identifiable placeholders with airport ID
- Used when real webcams are unavailable
- Includes timestamp for debugging refresh cycles

**`tests/mock-weather-responses.php`**: Weather API mock data
- Provides consistent values across all weather sources
- Covers Tempest, Ambient, WeatherLink, METAR, etc.

### SEO System (`lib/seo.php`, `api/sitemap.php`)

- **Purpose**: Search engine optimization and indexing
- **Features**:
  - Dynamic XML sitemap generation (`/sitemap.xml`)
  - Structured data (JSON-LD) for search engines
    - Organization schema for homepage
    - LocalBusiness schema for airport pages
  - Open Graph and Twitter Card tags for social sharing
  - Canonical URLs to prevent duplicate content
  - Enhanced meta tags (keywords, author, description)
- **Sitemap**: Automatically includes homepage, status page, embed generator, and all airport subdomains

### Frontend (`pages/airport.php`)

- **Structure**: Single-page template with embedded JavaScript
- **Features**:
  - Dynamic weather data display
  - Unit toggles (temperature, distance, wind speed)
  - Theme toggle (Auto/Day/Dark/Night modes)
  - Wind visualization (Canvas-based)
  - Service worker for offline support
  - Responsive design

**Theme System**:
- **Four Modes**: Auto (default, follows browser), Day (light), Dark (classic dark), Night (red night vision)
- **Night Vision Mode**: Red-tinted display to preserve scotopic vision for pilots
- **Auto-Detection**: Mobile devices automatically switch to Night mode after evening civil twilight (based on airport local time). See [Data Flow: Sun Calculations](DATA_FLOW.md#sun-calculations) for NOAA-aligned calculations.
- **Browser Preference**: Auto mode respects `prefers-color-scheme: dark` and updates in real-time
- **Persistence**: Theme preference saved via cookie (`aviationwx_theme`)
- **Priority**: Mobile auto-night → Saved preference (auto/day/dark) → Default to auto

**Key JavaScript Functions**:
- `fetchWeather()`: Fetches weather data
- `displayWeather()`: Renders weather data
- `updateWindVisual()`: Updates wind visualization with parallel runway support
- `parseRunwayName()`: Extracts L/C/R designations from runway names
- `groupParallelRunways()`: Groups parallel runways by similar headings
- `calculateRunwayOffset()`: Calculates horizontal offset for parallel runways
- `initThemeToggle()`: Initializes theme toggle with auto-detection logic
- `checkThemeAuto()`: Checks time-based and browser theme preferences
- Unit conversion functions
- Timestamp formatting

**Version Management**:
- **Version Checking**: Clients poll `/api/v1/version.php` (on load and periodically) and compare the server build to their own:
  - Newer server build: soft reload at a quiet moment picks up current code (no-cache HTML + versioned assets)
  - Client more than `dead_man_switch_days` behind, or no confirmed check in that window: full cleanup (caches, storage, service workers)
- **Version File**: `config/version.json` generated during deploy with git hash and timestamp
  - Configuration values sourced from `airports.json` config section
- **Version Cookie** (`aviationwx_v`): Cross-subdomain cookie set on every response containing hash.timestamp
  - Server detects stuck clients by missing/stale cookie
  - Cleanup injected when `stuck_client_cleanup: true` in config
- **No service worker**: pages are served live (no-cache HTML, versioned static assets); no service worker controls the page, and the dashboard unregisters any registration scoped to `/public/js/` so a stale worker cannot take over
- See [Operations Guide](OPERATIONS.md#client-version-management) for cleanup procedures

**Timer Worker System**:
- **Web Worker** (inline Blob URL): Provides reliable timer management not throttled in background tabs
- **Timer Lifecycle** (`public/js/timer-lifecycle.js`): Deferred script handling visibility, health monitoring, and cleanup
- **Platform-Aware**:
  - Desktop: 1-second tick resolution, continues in background tabs
  - Mobile: 10-second tick resolution, pauses when tab is hidden
- **Used For**:
  - Webcam refresh (per-camera intervals, typically 60-900 seconds)
  - Weather refresh (configurable, default 60 seconds)
- **Fallback**: Graceful degradation to setInterval if Workers unavailable

### Discover Kiosk (`pages/discover.php`)

A self-running booth surface for demos, reachable at `/discover` (menu) and
`discover.aviationwx.org` in production. The dashboard tour wraps the real
airport pages, so the dashboards and map it shows are the same ones a pilot
would open directly; the weathercam tour builds its own map and overlays from
the internal APIs.

- **Menu** (`pages/discover-menu.php`): Landing page that builds a configured
  URL. Choices are carried as query params, so a display can be pointed at one
  exact flow. Mode is chosen from two cards. Scope and dwell apply to both
  tours; units are the weathercam tour's parameters.
- **Dashboard tour** (`mode=dashboard`): Rotates through the current
  operational-and-degraded network: it flies the network map to an airport,
  then cross-fades to that airport's real dashboard. The shell scrolls the
  dashboard section by section (webcam, wind, current conditions, airport
  info, tail) rather than panning the whole page, and prefers dark mode via the
  shared `aviationwx_theme` cookie. Scope pins or filters the network; the
  dwell param sets how long a dashboard stays up.
- **Weathercam tour** (`mode=weathercam`, `pages/discover-weathercam.php`):
  Flies a Leaflet map (OSM + RainViewer radar) to each airport, dwells, then
  plays that airport's webcam history fullscreen with the wind rose and current
  conditions overlaid. Reuses the shared wind compass (`AviationWX.drawWindCompass`)
  in full mode, so runway segments, magnetic offset, and wind-rose petals match
  the dashboards. Scope, dwell, and unit params (`temp`, `dist`, `wind`,
  `baro`) apply; unit names follow the embed generator.
- **Deck selection** (`lib/discover.php`): The deck is listed airports only,
  kept to operational or degraded status (a down airport, with no healthy
  sources, is excluded). Health is scanned once and cached briefly; each
  airport is re-checked just before it is revealed. The weathercam specific
  pin (in `discover-weathercam.php`) shows a chosen airport even when degraded
  or down, as long as it is listed and has a webcam.

## Data Flow

### Weather Data Flow

```
Request → index.php/router
  ↓
weather.php endpoint
  ↓
Cache Check (fresh/stale/expired)
  ↓
[If stale] Serve stale + trigger background refresh
  ↓
Fetch Primary Source (Tempest/Ambient/WeatherLink) + METAR (parallel when possible)
  ↓
Parse and merge data
  ↓
Calculate aviation metrics (density altitude, flight category)
  ↓
Daily tracking (high/low temps, peak gust)
  ↓
Staleness check (per-source)
  ↓
Response (JSON) + Cache
```

### Webcam Data Flow

```
Scheduler Daemon (runs every 1 second)
  ↓
SchedulerWorkRegistry (registered pools + enqueue ticks)
  ↓
[If deploy drain allows new work] webcam enqueue tick
  ↓
WebcamScheduleQueue (priority queue using min-heap)
  ↓
Check which cameras are due based on refresh_seconds
  ↓
For each due camera → ProcessPool → unified-webcam-worker.php --worker {airport} {cam}
  ↓
WebcamWorker orchestrates:
  ↓
1. Acquire lock (flock for crash resilience)
  ↓
2. Check circuit breaker
  ↓
3. Clean up orphaned staging files
  ↓
4. AcquisitionStrategy.acquire() - Pull or Push based on config
   - Pull: HTTP/MJPEG/RTSP/Federated API
   - Push: Scan upload directory, stability checks, validation
  ↓
5. ProcessingPipeline.process()
   - Load image once as GD resource
   - Error frame detection: phase-aware uniform color (near-black accepted in true night); format-specific truncation pads (caller format or magic-byte detect; unresolved format rejected); Blue Iris borders
   - EXIF validation and normalization to UTC
   - Variant generation (original, 1080p, 720p, 360p)
   - Format generation (JPEG, WebP)
   - Atomic promotion with symlinks
  ↓
6. Release lock

User Request → webcam.php
  ↓
Check cache for requested image
  ↓
[If fresh] Serve with cache headers (HIT)
  ↓
[If stale] Serve stale cache (scheduler handles refresh)
  ↓
[If too stale (>3 hours)] Return 503 Service Unavailable (fail-closed safety)
```

### Deploy worker drain flow

```
CD (before web container recreate)
  ↓
Write cache/deploy-drain.flag (shared cache volume)
  ↓
Scheduler: stop registered enqueue ticks; Apache keeps serving
  ↓
Wait for registered ProcessPool workers (or DEPLOY_WORKER_DRAIN_MAX_SECONDS then SIGTERM)
  ↓
Write cache/deploy-drain.done
  ↓
CD recreates web container
  ↓
Entrypoint clears drain markers, starts scheduler

[If recreate never happens]
  After MAX + DEPLOY_WORKER_DRAIN_ABANDON_SECONDS: clear markers and resume registered work
```

### NOTAM Data Flow

```
Scheduler Daemon (runs per notam_refresh_seconds, default 600s; staggered enqueue)
  ↓
fetch-notam.php --worker {airport}
  ↓
Query NMS API (location + geospatial queries)
  ↓
Parse AIXM XML responses
  ↓
Deduplicate by NOTAM ID
  ↓
Filter for relevance (closures by scope rules, TFRs by circle, polygon, or legacy geometry)
  ↓
Determine status (active, inactive_scheduled, upcoming_today, upcoming_future)
  ↓
Cache to file (cache/notam/{airport}.json)

User Request → notam.php
  ↓
Load cached data + format times to local timezone
  ↓
Response (JSON)
```

See [DATA_FLOW.md](DATA_FLOW.md#notam-data-fetching) for detailed NOTAM processing logic.

## Key Design Decisions

### 1. Per-Source Staleness Checking

- **Why**: Preserves valid data from one source when another is stale
- **Implementation**: Separate timestamps for `last_updated_primary` and `last_updated_metar`
- **Benefit**: Maximum data visibility even with partial failures

### 2. Stale-While-Revalidate Caching

- **Why**: Fast responses while keeping data fresh
- **Implementation**: Serve stale cache immediately, refresh in background
- **Benefit**: Low latency with eventual consistency
- **Applied to**: Weather data and webcam images (both use background refresh)

### 3. Daily Tracking Values Never Stale

- **Why**: Historical data for the day is always valid
- **Implementation**: Excluded from staleness checks
- **Benefit**: Useful context even with stale current readings

### 4. Parallel Data Fetching

- **Why**: Reduce latency when fetching from multiple sources
- **Implementation**: `curl_multi` for parallel HTTP requests
- **Benefit**: Faster responses, better user experience

### 5. Multi-Source Aggregation (Unified Fetcher)

- **Why**: Combine data from multiple sources for best coverage and accuracy
- **Implementation**: `WeatherAggregator` applies freshness-based selection
- **Key Rules**:
  - Wind fields (speed, direction, gust) must come from single source as a group
  - Freshest valid data wins for each field
  - METAR typically provides ceiling and cloud_cover (other sources do not)
  - Stale data (beyond max acceptable age) is excluded from aggregation
- **Benefit**: Most current data from all sources, clear field-level attribution

### 6. Explicit Unit Tracking

- **Why**: Prevent dangerous unit conversion errors in safety-critical aviation data
- **Implementation**: `WeatherReading` object carries unit explicitly with factory methods
- **Key Components**:
  - Factory methods: `celsius()`, `inHg()`, `knots()`, `statuteMiles()`, `feet()`, etc.
  - `convertTo()` method for safe unit conversion using centralized libraries
  - PHP library: `lib/units.php` with verified conversion constants
  - JavaScript library: `public/js/units.js` (identical factors for client-side)
- **Internal Standard Units**:
  - Temperature: Celsius (°C)
  - Pressure: inHg
  - Wind Speed: Knots (kt)
  - Visibility: Statute miles (SM)
  - Altitude: Feet (ft)
  - Precipitation: Inches (in)
- **TDD Verification**: 70+ tests in `SafetyCriticalReferenceTest.php` and `unit-conversion.test.js`
- **Benefit**: Runtime validation, self-documenting code, prevents unit mixups

### 7. Multiple Image Formats

- **Why**: Browser compatibility and performance
- **Implementation**: Generate JPEG and WebP formats, serve via content negotiation
- **Format Priority**: WebP (good compression) → JPEG (fallback)
- **Generation**: Fully async (non-blocking) using `exec() &`
- **Mtime Sync**: Automatically synced to match source image's capture time
- **Benefit**: Best format per browser, smaller file sizes, better quality

### 8. TFR Geographic Relevance Filtering

- **Why**: The NMS API can return TFRs for a wide FIR or ARTCC footprint relative to a single airport. Geographic rules in `lib/notam/filter.php` align banners with published circle or polygon text and with configured airport coordinates.
- **Circle TFRs**: Haversine distance from airport to the first stated coordinate pair must be ≤ the parsed NM radius (published circle only; no extra NM buffer).
- **Polygon TFRs**: Closed-ring validation (duplicate first vertex or **POINT OF ORIGIN**), point-in-polygon in a local NM projection, boundary buffer `TFR_RELEVANCE_BUFFER_NM` for airports just outside the edge, and exclusion of degenerate rings via `TFR_POLYGON_MIN_ABS_DOUBLE_AREA_NM2`.
- **Legacy point**: When fewer than three coordinate pairs exist and no radius is parsed, `TFR_DEFAULT_RADIUS_NM` around the first pair with the same strict disk rule (no buffer beyond that default radius).
- **Non-geographic matches**: NOTAM `location` / `airport_name` / text still gate relevance when they match airport identifiers or names before geometry runs.
- **Safety posture**: Unparsed coordinates, unclosed polygon text, degenerate projected area, or missing airport lat/lon skip geographic relevance so the UI does not imply a footprint that cannot be verified from the NOTAM body.

### 9. Airport "Last updated" Uses Observation Time Before Fetch Time

- **Why**: Pilots need recency of **conditions**, not recency of **our HTTP fetch**. Using max(fetch, obs) for the label can overstate how fresh the observation is.
- **Implementation**: `pickObservationUnixTimestamp` / `lastUpdatedDateFromWeather` in `public/js/weather-timestamp-utils.js`; PHP aggregate `last_updated` remains max-of-candidates for metadata staleness (different purpose).
- **Regression tests**: `tests/js/weather-timestamp-utils.test.js`
- **Detail**: [DATA_FLOW.md (Airport "Last updated")](DATA_FLOW.md#airport-last-updated-observation-time-vs-fetch-time)

### 10. Partner Logo Contrast Tiles

- **Why**: White or very light marks on transparent PNGs disappear on the default light partner card; dark marks can vanish on dark/night tiles.
- **Implementation**: `lib/partner-logo-luminance.php` samples pixels on a coarse grid (GD) on airport page render; mean luminance of opaque pixels and opaque coverage are cached in writable `cache/partners/lum/` keyed by absolute image path and invalidated by file mtime (works with read-only `/partner-logos/` deploy mounts). `pages/airport.php` embeds `data-logo-lum` only when opaque coverage is below `PARTNER_LOGO_OPAQUE_COVERAGE_THRESHOLD` (transparent logos); JPEG and other baked-background logos keep the default tile. `public/js/airport-dashboard.js` applies `partner-link--dark-tile` or `partner-link--light-tile` per theme without inverting the image (night-mode logo filters unchanged).
- **Remote logos**: Luminance is available only after `lib/partner-logo-cache.php` has a cached image file.
- **Regression tests**: `tests/Unit/PartnerLogoLuminanceTest.php`, `tests/Integration/PartnerLogoContrastTest.php`

## Security Considerations

- **Input Validation**: All user input validated and sanitized
- **Rate limiting**: Prevents abuse; internal weather/webcam caps are `RATE_LIMIT_WEATHER_*` / `RATE_LIMIT_WEBCAM_*` in [`lib/constants.php`](lib/constants.php). Public API tiers use [`lib/public-api/config.php`](lib/public-api/config.php) and `config.public_api.rate_limits`.
- **Credential Protection**: API keys never exposed to frontend
- **File Permissions**: Sensitive files properly protected
- **Error Messages**: Sanitized to prevent information leakage

See [SECURITY.md](docs/SECURITY.md) for detailed security information.

## Caching Strategy

- **Configuration**: APCu memory cache (invalidates on file change)
- **Weather Data**: File-based cache with stale-while-revalidate
- **Webcam Images**: File-based cache with stale-while-revalidate (refreshed via cron inside container + background refresh)
  - Atomic writes to prevent corruption (write to `.tmp` then atomic `rename()`)
  - File locking for concurrent access safety
- **HTTP Headers**: Appropriate cache-control headers with stale-while-revalidate

## Reliability Features

### File Locking
- Backoff state (`backoff.json`) uses file locking (`flock()`) to prevent race conditions
- Read-modify-write operations are atomic when locking is available
- Graceful fallback to `file_put_contents()` with `LOCK_EX` if file handles unavailable

### Atomic File Writes
- Cache files (webcam images) are written atomically:
  1. Write to temporary file (`.tmp` suffix)
  2. Atomic `rename()` to final location
- Prevents serving corrupted images if process is interrupted
- Applied to: JPEG cache files, PNG-to-JPEG conversions, MJPEG stream captures, RTSP frame captures

### Circuit Breaker
- Exponential backoff prevents hammering failing sources
- Separate backoff state per camera
- Severity-based scaling (permanent errors get longer backoff)
- Automatic reset on successful fetch

## Deployment

- **Docker-based**: Containerized for consistent deployment
- **GitHub Actions**: Automated CI/CD pipeline
- **Production**: Docker Compose on the production host (VPS or dedicated server)
- **DNS**: Wildcard subdomain support

See [DEPLOYMENT.md](DEPLOYMENT.md) for deployment details.

## Extending the System

### Adding a New Weather Source

1. Create new adapter class extending the adapter pattern (see existing adapters in `lib/weather/adapter/`)
2. Implement required methods:
   - `parseResponse()`: Parse API response into standardized format
   - `getMaxAcceptableAge()`: Return max age in seconds before data is stale
   - `buildUrl()`: Construct API URL from config
3. Add adapter to `buildSourceList()` in `lib/weather/UnifiedFetcher.php`
4. Add source type to `parseSourceResponse()` switch statement
5. Update configuration documentation in `CONFIGURATION.md`

### Adding a New Airspace / NOTAM Source

1. Implement `NotamSourceAdapter` in `lib/notam/airspace/adapter/` (see `FaaTfrWfsAdapter`, `NmsAixmAdapter`, and the fixture-backed `ExampleInternationalAirspaceAdapter`)
2. Register built-in sources in `UnifiedNotamFetcher::adapterMap()`, or register plugins at runtime via `$GLOBALS['aviationwxAirspaceAdapterPlugins']` (source type => FQCN)
3. Emit AirspaceRecord rows with `record_sources`, `field_sources`, accurate capability flags, and optional `authority` / `official_search_url` for non-FAA links
4. Use `notamAirspaceRestrictionKindFromHints()` for classification when provider metadata is available (do not rely only on US `isTfr()` keywords)
5. Extend `AirspaceAggregator` merge rules only when the new source can correlate with existing buckets (`norm_number`)
6. Document coverage expectations in `DATA_FLOW.md` (map vs banner vs runway gates). International sources must keep `coverage_scope` honest (`multi_authority_partial` when non-US sources contribute)

### Adding a New Airport

1. Add entry to `airports.json`
2. Configure weather source and webcams
3. Set up DNS for subdomain
4. No code changes required (fully dynamic)

### Adding New Weather Metrics

1. Add calculation function in `api/weather.php`
2. Update `$weatherData` array with new field
3. Update `pages/airport.php` to display new metric
4. Document in README.md

## Testing

- **Manual Testing**: `dev/router.php` for local development
- **Endpoint Testing**: Direct API endpoint testing
- **Diagnostics**: System health via `/health.php`

See [LOCAL_SETUP.md](docs/LOCAL_SETUP.md) for testing instructions.

## Performance Considerations

- **Caching**: Multiple cache layers (APCu, file cache, HTTP cache)
- **Parallel Requests**: Async fetching when possible
- **Image Optimization**: Multiple formats, efficient generation
- **Rate Limiting**: Prevents resource exhaustion
- **Background Processing**: Stale-while-revalidate reduces blocking

## Data Classification and Observability

AviationWX ingests many external catalogs and live feeds. New sources (NASR tables, OurAirports CSVs, computed slices) land in predictable places for **health checks**, the **status page**, and **safety review**.

Organize by **what breaks for whom**, not by vendor, filename, or fetch script. Expandable status-page groups are views over this vocabulary; consumer slugs stay stable when groups merge or split.

### Planes (top level)

| Plane | Question | Typical cadence | Primary observability |
|-------|----------|-----------------|------------------------|
| **Platform** | Is the node healthy enough to work? | Continuous | System Status (flat rows: config, cache, scheduler, logging, ...) |
| **Live observations** | Is fresh operational data arriving? | Seconds to hours | System Status (expandable providers) and **Site Status** per airport |
| **Reference catalogs** | Is slow-changing airfield context still trustworthy? | Days to weeks | System Status under **Reference data** (expandable consumer features) |
| **Derived context** | Are computed joins and config slices still valid? | Varies | Report under the catalog or feature they serve |

**Site Status** (per configured airport) is a separate dimension: live observation health only. Do not mix bulk-catalog age into per-airport cards.

### Consumer features (reference catalogs)

These map to product and safety domains. UI groups are views over this list; groups may merge or split without renaming consumers.

| Consumer | Serves | Example sources |
|----------|--------|-----------------|
| `runway_geometry` | Wind compass, map runway labels | FAA NGDA, OurAirports `runways.csv` |
| `runway_performance` | Density-altitude runway model | NASR APT, OurAirports runway fields, `airports.json` overrides; **uses** NOTAM cache for active closures |
| `runway_display` | Runway list and wind diagram | Runway fusion inventory (computed from config, NASR APT, OurAirports runways); **uses** NOTAM cache for active closures |
| `airport_identity` | Validation, joins, slugs | OurAirports `airports.csv`, config |
| `airport_comms` | Dashboard and API frequencies | NASR FRQ, OurAirports `airport-frequencies.csv`, config |
| `airport_location` | Country and region context | Country-resolution aggregate (computed) |
| `geomagnetism` | Magnetic wind direction | WMM (bundled with deploy) |

Runway geometry and runway performance may share fetch jobs but are **distinct consumers**: they fail independently and follow different precedence (see [SAFETY_CRITICAL_CALCULATIONS.md](SAFETY_CRITICAL_CALCULATIONS.md) and [DATA_FLOW.md](DATA_FLOW.md)).

Live observations use the same leaf pattern under their plane, for example `weather_obs` (METAR HTTP, METAR bulk, PWS, ...), `restrictions` (NOTAM), and `imagery` (webcams, variants).

### Source leaves (grows freely)

Each cache artifact or ingest path is one **leaf** with metadata in a consistent shape:

| Field | Purpose |
|-------|---------|
| `consumer` | Slug from the tables above (for example `runway_geometry`, `airport_comms`) |
| `source` | Human label and upstream URL |
| `kind` | `bulk`, `computed`, `bundled`, or `config` |
| `cadence` | Probe interval, fetch interval, hard max age |
| `dependencies` | Other leaves this consumer reads (links only, not duplicate health rows) |

**Kind** sets ops expectations:

- **bulk** - external dump; conditional HTTP probes (ETag / `Last-Modified`) apply when supported
- **computed** - rebuilt from config and catalogs (country resolution, runway fusion inventory)
- **bundled** - ships with deploy (WMM)
- **config** - operator truth in `airports.json` (overrides, manual runways, frequencies)

### Dependencies (edges, not duplicate rows)

Record consumption once; reference elsewhere in copy:

- Runway geometry **uses** `airports.csv` for centers and FAA→ICAO mapping
- Runway performance **uses** NOTAM cache for active runway and aerodrome closures
- Runway display **uses** the runway fusion inventory (config, NASR configured slice, runways merge cache) and the NOTAM cache for active closures
- NASR configured slices **use** full NASR cache plus config SHA
- Density-altitude performance **uses** runway performance and weather (weather stays in the live plane)

On the status page, show dependencies as a short note under the consumer (for example "NOTAM: see Live observations"), not a second health row under Reference data.

### Rollup and health-check rules

Regardless of how many expandable blocks the status page renders:

1. **Parent status = worst child** in that subtree
2. **Auto-expand** when degraded or down
3. **One health check per cache artifact** - shared files (for example `airports.csv`) appear once under `airport_identity`, referenced from other consumers
4. **Staleness is explicit** per leaf: local cache age, upstream probe result, hard max age

Health checks in `lib/status-checks.php` use this model (`sources[]` under consumer features, parallel to weather `providers[]`). See [OPERATIONS.md](OPERATIONS.md#status-page) for operator interpretation.

### Where new work goes

| When adding... | Ontology action |
|--------------|-----------------|
| OurAirports or NASR bulk ingest | New or updated leaf under the matching consumer; `kind: bulk` |
| New NASR table for runway performance | Same `runway_performance` consumer, richer leaf details |
| New OurAirports CSV for a new product surface | New consumer only if it is a first-class feature; otherwise extend an existing consumer |
| Computed aggregate | `kind: computed` under the consumer it serves |
| Live feed | Live plane, existing provider pattern |

Pipeline specifics (merge order, staleness nulling, DA precedence) remain in [DATA_FLOW.md](DATA_FLOW.md) and [SAFETY_CRITICAL_CALCULATIONS.md](SAFETY_CRITICAL_CALCULATIONS.md). This section is the **map**; those documents are the **rules** for each pipeline.

## Monitoring

Reference-catalog classification, status-page grouping, and health-check rollup rules are in [Data Classification and Observability](#data-classification-and-observability) above. Platform endpoints and logs:

- **Logging**: Comprehensive file-based logging via `lib/logger.php` (writes to `/var/log/aviationwx/` inside the container; the directory is not a mounted volume, so file logs do not survive container recreation)
- **Log Rotation**: Logrotate runs daily, keeps 1 rotated file, and compresses it; there is no per-file size cap
- **Metrics**: Application metrics via operator console and status page
- **Health Checks**: `/health.php` for uptime monitoring
- **Status Page**: `/status.php` for system and reference-catalog health (see [OPERATIONS.md](OPERATIONS.md#status-page))

## Future Improvements

Potential areas for enhancement:

- **Unit Tests**: Comprehensive test suite
- **API Documentation**: OpenAPI/Swagger spec
- **GraphQL API**: More flexible data queries
- **Real-time Updates**: WebSocket support
- **Mobile App**: Native mobile applications
- **Historical Data**: Data archive and trends

