# Operations Guide

Production operations for AviationWX.org: logging, monitoring, and troubleshooting.

## Quick Reference

### Essential Commands

```bash
# View logs
docker compose -f docker/docker-compose.prod.yml exec web tail -f /var/log/aviationwx/app.log

# Check container health
docker compose -f docker/docker-compose.prod.yml ps

# Restart application
docker compose -f docker/docker-compose.prod.yml restart

# Check scheduler status
docker compose -f docker/docker-compose.prod.yml exec web cat /tmp/scheduler.lock | jq

# Clear config cache (scheduler auto-clears on config changes)
# Restarting `web` reruns docker-entrypoint.sh, which restarts Apache,
# the scheduler, and flushes persisted circuit-breaker state (docker-entrypoint.sh:277-293).
# Reserve this for recovery, not routine cache clearing.
docker compose -f docker/docker-compose.prod.yml restart web
```

---

## Logging

### Log Files

All logs are in `/var/log/aviationwx/` inside the container (mounted from `/var/aviationwx/logs` on host, persists across reboots):

| File | Description |
|------|-------------|
| `app.log` | PHP application logs (JSONL) |
| `apache-access.log` | HTTP access logs |
| `apache-error.log` | HTTP error logs |
| `php-error.log` | PHP runtime errors |
| `cron-heartbeat.log` | Cron daemon status |
| `cleanup-push-upload-debris.log` | Hourly push FTP/SFTP inbox debris cleanup (stdout) |
| `cleanup-cache.log` | Daily full cache cleanup (stdout) |
| `scheduler-health-check.log` | Scheduler health checks |

Root-only cron logs under `/var/lib/aviationwx/` (not in the table above):

| File | Description |
|------|-------------|
| `set-cache-permissions.log` | Nightly cache/FTP/SFTP chroot permission repair (`set-cache-permissions.sh`, 01:00 UTC) |

**Log rotation**: 1 rotated file, 100MB max per file.

### Viewing Logs

```bash
# Live tail application logs
docker compose -f docker/docker-compose.prod.yml exec web tail -f /var/log/aviationwx/app.log

# View with JSON formatting
docker compose -f docker/docker-compose.prod.yml exec web cat /var/log/aviationwx/app.log | jq .

# Filter errors only
docker compose -f docker/docker-compose.prod.yml exec web cat /var/log/aviationwx/app.log | jq 'select(.level == "error")'

# Filter by airport
docker compose -f docker/docker-compose.prod.yml exec web cat /var/log/aviationwx/app.log | jq 'select(.context.airport == "kspb")'
```

### Log Format

Application logs use JSONL format:

```json
{"ts":"2024-01-01T12:00:00+00:00","level":"info","request_id":"abc123","message":"Weather data fetched","context":{"airport":"KSPB"},"source":"web"}
```

When an entry cannot be encoded (a NAN/INF float, a recursive structure, a depth limit), the logger writes a minimal fallback line instead of dropping the entry. The unencodable context is gone and there is no `context` key; the line names the encode error:

```json
{"ts":"2024-01-01T12:00:00+00:00","level":"info","request_id":"abc123","message":"Weather data fetched","log_type":"app","source":"web","encode_error":"Recursion detected"}
```

Spot them with `jq 'select(.encode_error != null)'`.

---

## Monitoring

### Status Page

**URL**: `https://status.aviationwx.org` or `/status.php`

Shows:
- System health (Config, Cache, APCu, Logging, Error Rate)
- Per-airport status (Weather API, Webcams)
- Usage metrics (Views, API requests, Map tiles served)

**Reference data:** System Status groups slow-changing catalogs under **Reference data**, with expandable **consumer features** (runway geometry, runway display, runway performance, airport identity, comms, and related sources). Each source row shows local cache age, upstream probe result when applicable, and hard max age. Vocabulary and rollup rules: [ARCHITECTURE.md - Data Classification and Observability](ARCHITECTURE.md#data-classification-and-observability).

**Interpreting signals**

- **Reference data** (system row): rollup of reference-catalog consumers. Expand (▶) for per-source rows (FAA NGDA, OurAirports CSVs, NASR APT, NASR FRQ, identifier cache, and related leaves). Parent status is the worst child; the section auto-expands when degraded or down.
- **Weather Data Fetching** (system row): aggregate **HTTP fetch success** for weather sources over the last hour. It is **not** a guarantee that every airport has fresh observations. Expand the row (▶) to see per-provider **HTTP 429** counts for the last hour (`cache/weather_health.json`).
- **NOTAM Data Fetching** (system row): aggregate NMS API success over the last hour. Expand the row to see per-endpoint 429 counts (location query, geo query, auth token) from `cache/notam_health.json`. Fleet-wide NMS pauses after upstream **429**/**503** are stored in `cache/backoff.json` (`global_notam_*` keys); deferred queries during a pause do not add HTTP 429 counts.
- **Per-airport weather**: based on observation timestamps in the weather cache (same family of values as the public API).
- **Per-airport webcams**: freshness uses **last completed frame** time on disk (aligned with the image pipeline and API), not the `current.jpg` symlink mtime alone.

**Schedulers and missing sensors**

When an airport has no `weather_sources` or a webcam slot has no acquisition settings, schedulers **skip those workers** on purpose. Cron noise goes down, but you should still watch **staleness on the dashboard** and **status page per-airport rows**. Silence from `fetch-weather.php` / unified webcam workers does not prove observations are fresh; it means nothing was queued for that slot.

### Runway fusion inventory

The runway list and the wind diagram read a computed artifact, `cache/runways/runway_fusion.json`, built by the scheduler's `runway_fusion` job (`scripts/build-runway-fusion.php`). For every configured, enabled airport it stores the union of runway rows from manual config, NASR (official US source), and OurAirports (community source), in that precedence. Pairs without geometry in the worldwide merge cache get a derived through-center segment so the diagram can draw them.

**Who serves it:** both read paths check a stat-only freshness gate on every request. Fresh artifact: serve the fused inventory. Stale, missing, or invalid artifact: fall through to the live resolver, which is exactly the pre-fusion behavior. So a failed or late build degrades to status quo, never to missing data.

**Rebuild triggers:** artifact older than 24h, an input on disk newer than the stamps recorded at build time (NASR cache mtime, merge cache mtime), a config content change (SHA-256) or a config mtime bump (the gate stats the file, so an identical-bytes redeploy still withholds the artifact), a schema mismatch, or a merge cache that existed at build time and is now gone (the merge retention gate deletes it on failed fetches). A missing NASR cache alone never forces a rebuild; a build-time merge cache that disappears does.

**Failure modes:** the worker fails open per input (NASR or merge cache missing: build without those rows, log a warning) and fails closed on publish (no configured airport produced rows: keep the existing artifact, log an error). If an input changes while the worker is loading it, the run aborts and keeps the existing artifact; the next loop retries with one consistent input generation. Watch `app.log` for `runway_fusion:` lines.

**Status page:** the **Runway display** consumer under **Reference data** reports the inventory's health (`runway_fusion` source): age, rebuild-pending reasons, airport count, and the NASR cycle the official rows come from.

**Data discrepancies.** The UI presents the inventory as AviationWX.org facts; it does not show per-field source attribution. Provenance lives in the artifact itself (`source` per pair, `field_sources` per field, `nasr_effective_date` for the cycle). When an operator spots a wrong value:

1. Find the pair in the artifact and read where each field came from:

   ```bash
   docker compose -f docker/docker-compose.prod.yml exec -T web \
     php -r '$d=json_decode(file_get_contents("/var/www/html/cache/runways/runway_fusion.json"),true); var_export($d["airports"]["42b"]??null);'
   ```

2. If the official source (NASR) is wrong, there is nothing to fix locally; the next cycle picks it up. If OurAirports is wrong, the config override below wins until upstream corrects it (an OurAirports data correction is the durable fix).
3. Correct or gap-fill in `airports.json`, which takes ultimate precedence:
   - `runway_facts`: per-pair field overrides. Each row is keyed by `rwy_id` (for example `16W/34W`) and may set `length_ft`, `width_ft`, `surface`, `lights`, `closed`, or `traffic`.
   - `runways`: named manual runways (`name`, `heading_1`/`heading_2`, or lat/lon endpoints). A named row wins membership for the pair, but it only contributes what you set: the designator, `runway_length_ft`, an explicit `runway_surface`, and any per-end or heading data. Width, lights, surface (when `runway_surface` is unset), closure, and ends you did not set fall through to NASR and then OurAirports, so a length override does not blank out the official water surface or width.
   - `runway_length_ft`: a nameless override that only takes effect when no other source provides a row for the airport (the density-altitude escape hatch).

   A config change is picked up on the next rebuild (the gate stats the config file), and the live read path applies the same config precedence immediately.

**Known edge case:** if the sources disagree on lettering for genuinely parallel pairs (one source letters a strip, another publishes it bare), the fusion can merge the two strips into one pair, because the combined end-ident set cannot tell lettering drift from a second strip. Real parallel fields are lettered in every FAA source, so the trigger is a data error and the fix is upstream: letter the second strip in the source. The diff report may show the merged pair as a field-level change (the OurAirports fill-in now crosses the lettering gap), and the row's `field_sources` records which source supplies each field. A local named `runways` entry can set the merged pair's display values but cannot re-split the pair cleanly (the bare source row stays its own pair, so the compass would draw three lines for two strips), so do not paper over this case locally.

**Bare designator at a parallel bearing:** a source listing a bare `16/34` while another source letters true parallels (`16L/34L`, `16R/34R`) carries a data error, not a third strip: the FAA letters every parallel. The fusion drops that bare pair while a higher-precedence source holds the lettered parallels. A manual config row is never dropped, and a bare row from the same or a higher source than the lettered parallels stays visible as the data error it is.

### Health Endpoints

| Endpoint | Purpose |
|----------|---------|
| `/health.php` | Health check (nginx rewrites to `/health/health.php`; returns JSON `{"ok":true,"time":...}`) |
| `/ready.php` | Readiness check (config readable, cache directories writable) |

### External probes (GitHub Actions)

Scheduled checks from GitHub Actions runners:

- **Weekly Link Check** (`weekly-link-check.yml`) - sitemap, airport dashboards, and external links (`scripts/link-check.php`). See [LINK_CHECK.md](LINK_CHECK.md).
- **Weekly upstream API probes** - third-party weather API reachability.
- **Built-in aviation links** - `scripts/check-builtin-aviation-links.php` (also in the weekly link workflow; **`make check-builtin-aviation-links`** locally).

Post-deploy verification runs **on the production host over SSH** (container health, `curl` to internal routes). That is the authoritative deploy gate, not runner-origin HTTPS probes.

### Scheduler Verification

**Startup model:** the `web` container **entrypoint** starts one `scripts/scheduler.php` process after cache permissions are ready. **Cron** runs `scripts/scheduler-health-check.php` every minute as a **watchdog**: it checks the lock file and `/proc`, and starts a replacement only when recovery is needed (for example missing PID, lock health not healthy, or stale lock with no live daemon). It is not meant to compete with the entrypoint for a routine second start when one healthy daemon is already running.

**Deploy worker drain:** CD pauses registered scheduler work before recreating the web container while Apache keeps serving. Behavior (registry gating, ProcessPool wait, force and abandon windows, entrypoint clear) is documented under [Scheduler System](ARCHITECTURE.md#scheduler-system). Operators inspect markers on the host cache mount:

```bash
# Check scheduler is running
docker compose -f docker/docker-compose.prod.yml exec web ps aux | grep scheduler

# Check lock file (shows PID and start time)
docker compose -f docker/docker-compose.prod.yml exec web cat /tmp/scheduler.lock | jq

# Inspect deploy drain markers (via web container PHP; host has no PHP)
docker compose -f docker/docker-compose.prod.yml exec -T web php scripts/deploy-drain.php status

# Or inspect files on the shared host cache mount
ls -la /tmp/aviationwx-cache/deploy-drain.* 2>/dev/null || echo 'no drain markers'

# Force restart scheduler (watchdog may restart within about 60s when drain is not active)
docker compose -f docker/docker-compose.prod.yml exec web pkill -f scheduler.php
```

**Duplicate daemons:** if `app.log` reports multiple scheduler processes, gather facts before sending signals (killing the wrong PID can leave the lock path pointing at the wrong inode). Read-only summary:

```bash
docker compose -f docker/docker-compose.prod.yml exec -T web php scripts/diagnose-scheduler-duplicates.php
```

After a code fix, prefer a single clean `web` container restart so only the entrypoint-started daemon remains.

### Metrics System

Live counters live in APCu (per PHP-FPM worker). Each worker appends one JSON line per request shutdown to a per-worker journal (`cache/metrics/spill/{YYYY-MM-DD-HH}/{pid}.jsonl`). The aggregator claims each journal via rename, merges lines into canonical hourly files, and deletes the claimed copy.

- **Hourly**: `cache/metrics/hourly/YYYY-MM-DD-HH.json`
- **Daily**: `cache/metrics/daily/YYYY-MM-DD.json`
- **Spill root**: `cache/metrics/spill/`
- **Aggregator telemetry**: `cache/metrics/aggregator_last_run.json`

Merge cadence is `METRICS_SPILL_MERGE_INTERVAL_SECONDS` (scheduler starts `scripts/aggregate-metrics-spills.php` as a fire-and-forget worker). When spills were merged, that worker calls `metrics_status_bundle_mirror_refresh_via_http()` so PHP-FPM rebuilds the status bundle from disk and repopulates the APCu mirror (`METRICS_STATUS_BUNDLE_MIRROR_TTL_SECONDS`). Web requests also warm the mirror on a cold read. Variant-health APCu counters are flushed by `scripts/flush-variant-health.php` on `METRICS_FLUSH_INTERVAL_SECONDS` because CLI cannot see FPM APCu. Daily/weekly aggregate, metrics cleanup, metrics health logging, and weather/NOTAM health flush are likewise background workers registered on the scheduler work registry (paused during deploy drain). Metrics disk health uses free-byte floors (`METRICS_DISK_CRITICAL_FREE_BYTES`, `METRICS_DISK_LOW_FREE_BYTES`) plus used-percent so large cache volumes with tens of gigabytes free are not marked critical on percent alone.

**Tracked metrics:** (unchanged) airport page views, weather requests, webcam serves, map tiles, browser format support, cache hit/miss, etc.

Manual variant-health flush (localhost only; same security model as before):

```bash
curl -sS -H 'X-Scheduler-Request: 1' 'http://127.0.0.1:8080/health/variant-health-flush.php'
```

Expect JSON with `"success":true` (boolean) and `"results":{"variant_health_flush":true}`. The scheduler uses `getInternalApacheBaseUrl()` (`WEATHER_REFRESH_URL`, typically `http://localhost:8080` in Docker). When `WEATHER_REFRESH_URL` is unset, the fallback is `http://localhost:` plus `APP_PORT`, then `PORT`, then `8080`.

#### Internal endpoint (`health/variant-health-flush.php`)

Security: only `127.0.0.1` and `::1` (`REMOTE_ADDR`; not `X-Forwarded-For`).

**Success (HTTP 200):**

| Field | Type | Notes |
|-------|------|--------|
| `success` | bool | `true` only if variant health flush succeeds. |
| `timestamp` | int | Unix time. |
| `results.variant_health_flush` | bool | |

**Uncaught exception:**

| Field | Type | Notes |
|-------|------|--------|
| `success` | bool | `false` |
| `timestamp` | int | |
| `results.error` | string | Exception message (duplicate of `flush_endpoint_error`). |
| `results.flush_endpoint_error` | string | PHP exception message before variant flush finished. |

Manual spill merge (operators; runs the same merge pass as the scheduler):

```bash
php scripts/aggregate-metrics-spills.php
```

Manual status-bundle mirror refresh (localhost only; invalidates APCu mirror, rebuilds from `cache/metrics/*`, re-stores APCu):

```bash
curl -sS -H 'X-Scheduler-Request: 1' 'http://127.0.0.1:8080/health/status-bundle-mirror-refresh.php'
```

Expect `"success":true`. Same `WEATHER_REFRESH_URL` / Apache requirement as other internal health HTTP calls. On failure (PHP exception during rebuild) the endpoint returns HTTP **500** with JSON `"success":false` and `"error"` carrying the exception message.

### Metrics spill merge failing (status page gaps, logs show aggregator issues)

1. **Permissions on the cache bind mount** (host): `cache/metrics`, `cache/metrics/spill`, and `cache/metrics/hourly` must be writable by `www-data`. Quick check inside the container: `ls -la /var/www/html/cache/metrics`.
2. **Internal URL (variant health and status bundle mirror refresh)**: `WEATHER_REFRESH_URL` must point at Apache in the same container (same as weather refresh). Wrong port or host means `variant_health_flush_via_http()` and `metrics_status_bundle_mirror_refresh_via_http()` never reach PHP-FPM.
3. **Aggregator lock**: only one merge process should hold `cache/metrics/aggregator.lock`. If merges stall, inspect `aggregator_last_run.json` and spill journal ages under `cache/metrics/spill/`.
4. **Application log**: `grep -E 'metrics|variant health|aggregator|status bundle mirror' /var/log/aviationwx/app.log` (paths may vary; see logging section above).

---

## Troubleshooting

### Container Issues

```bash
# Check container status
docker compose -f docker/docker-compose.prod.yml ps

# View startup logs
docker compose -f docker/docker-compose.prod.yml logs web

# Full restart
docker compose -f docker/docker-compose.prod.yml down && docker compose -f docker/docker-compose.prod.yml up -d
```

### Missing Webcam Images

```bash
# Check scheduler and cron
docker compose -f docker/docker-compose.prod.yml exec web ps aux | grep -E "(scheduler|cron)"

# Manually run unified webcam worker for single camera
docker compose -f docker/docker-compose.prod.yml exec -T web php scripts/unified-webcam-worker.php --worker kspb 0

# Check cache directory
docker compose -f docker/docker-compose.prod.yml exec web ls -la /var/www/html/cache/webcams/kspb/0/

# Check for orphaned staging files (indicates crashed workers)
docker compose -f docker/docker-compose.prod.yml exec web find /var/www/html/cache/webcams -name "staging_*.tmp" -ls

# Check worker lock files
docker compose -f docker/docker-compose.prod.yml exec web find /var/www/html/cache/webcams -name "worker.lock" -ls
```

### Stale Weather Data

```bash
# Check weather cache age
docker compose -f docker/docker-compose.prod.yml exec web ls -la /var/www/html/cache/weather/

# Force weather refresh
docker compose -f docker/docker-compose.prod.yml exec -T web php scripts/fetch-weather.php --worker kspb
```

### Configuration Issues

```bash
# Clear config cache (scheduler auto-clears on config changes)
# Restarting `web` reruns docker-entrypoint.sh, which restarts Apache,
# the scheduler, and flushes persisted circuit-breaker state (docker-entrypoint.sh:277-293).
# Reserve this for recovery, not routine cache clearing.
docker compose -f docker/docker-compose.prod.yml restart web

# Validate config (inside container)
docker compose -f docker/docker-compose.prod.yml exec web php -r "require 'lib/config.php'; var_dump(validateAirportsJsonStructure(loadAirportsConfig()));"
```

### High Error Rate

```bash
# Count errors by type
docker compose -f docker/docker-compose.prod.yml exec web cat /var/log/aviationwx/app.log | jq 'select(.level == "error") | .message' | sort | uniq -c | sort -rn

# Recent errors (last 20)
docker compose -f docker/docker-compose.prod.yml exec web tail -100 /var/log/aviationwx/app.log | jq 'select(.level == "error")' | tail -20
```

### FTPS alternate control port (NAT redirect)

Some client networks block non-standard FTP control ports. With host networking, ProFTPD binds `config.network_ports.ftp_control` on the host (default 2121). Add a second inbound TCP port that netfilter REDIRECTs to `ftp_control` before traffic reaches ProFTPD so logs and fail2ban keep the real client source IP (unlike a userspace forward to `127.0.0.1`).

Hostname, credentials, TLS, and passive data ports (`ftp_passive_min` / `ftp_passive_max`) stay as configured; the alternate inbound port is only for the control connection.

**Declarative setup:** On the production host, `~/airports.json` (same file as `CONFIG_PATH`) may include `config.network_ports` (see [Configuration](CONFIGURATION.md#network-configuration)). Set `ftps_alt` to the extra inbound control port; NAT targets `ftp_control`. Each deploy runs `scripts/deploy-configure-firewall.sh` after rsync to apply UFW/iptables and runs `production-ftps-alt-port-nat.sh ensure` with `FTP_CONTROL_PORT` equal to `ftp_control`. If `~/airports.json` is missing, deploy uses built-in port defaults and skips NAT reconciliation.

**Manual (host, not inside Docker):**

```bash
sudo ./scripts/production-ftps-alt-port-nat.sh install 8021   # one-time style; prefer ensure + config for CD
sudo ./scripts/production-ftps-alt-port-nat.sh ensure 8021      # idempotent
sudo ./scripts/production-ftps-alt-port-nat.sh status
sudo ./scripts/production-ftps-alt-port-nat.sh remove
```

The script inserts a marked block into `/etc/ufw/before.rules` and `/etc/ufw/before6.rules`, then runs `ufw reload`, so the rules persist across reloads.

If UFW’s `before.rules` has no `*nat` table (some minimal installs ship filter-only), the script appends a minimal `*nat` block so PREROUTING REDIRECT rules can load. If that still fails, ensure `/etc/ufw/before.rules` is writable and UFW is installed (`sudo ufw status`).

After REDIRECT, ProFTPD still listens on `ftp_control` inside the container. When `ftps_alt` is set, `deploy-configure-firewall.sh` adds `ufw allow` for that port so stale-rule cleanup does not drop it.

From another machine (substitute your hostname and port):

```bash
openssl s_client -connect upload.example.org:8021 -starttls ftp -servername upload.example.org </dev/null
```

---

## Client Version Management

Handles rare cases where browser clients get stuck on old cached versions.

### Version File

`config/version.json` is generated during deployment:

```json
{
  "hash": "abc1234",
  "hash_full": "abc1234567890abcdef1234567890abcdef123456",
  "timestamp": 1766678400,
  "deploy_date": "2025-12-25T16:00:00Z",
  "max_no_update_days": 7,
  "stuck_client_cleanup": false
}
```

### Client Version Pickup

Dashboard clients poll the version API and pick up new deploys
automatically: when the server build is newer, the page soft-reloads at
a quiet moment (hidden tab, or after a short delay when visible). The
no-cache HTML plus versioned static assets guarantee a reload always
loads current code. Clients that stay behind anyway escalate to a full
cleanup (caches, storage, service workers) via the dead man's switch.

### Configuration Options (in `airports.json`)

| Option | Default | Description |
|--------|---------|-------------|
| `dead_man_switch_days` | 7 | Days behind server or without a confirmed version check before full cleanup (0 = disabled) |
| `stuck_client_cleanup` | false | Inject cleanup for clients stuck on old code |

---

## Cloudflare Cache Rules

Cloudflare only auto-caches by file extension, so `.php` endpoints bypass
the edge unless a Cache Rule makes them eligible. Several internal API
endpoints publish CDN cache headers (`s-maxage`, `stale-while-revalidate`)
that take effect only when such a rule exists. These rules live in the
Cloudflare dashboard (Caching > Cache Rules), not in this repository, so
they are documented here.

Every rule must use the same settings: **Eligible for cache**, Edge TTL
**"Use cache-control header if present, bypass cache if not present"**,
and Browser TTL **"Respect origin TTL"**. Never use a TTL override: the
endpoints mix cacheable and `no-store` responses on the same path (for
example the webcam `mtime=1` poller), and only the respect-origin mode
keeps those uncached.

### Cache-eligible paths

| Path | Origin contract | Notes |
|------|-----------------|-------|
| `/webcam.php`, `/api/webcam.php` | `max-age` clamped to frame life; `ts=` busts per frame | `mtime=1` self-excludes via `no-store` |
| `/api/webcam-history.php` | `s-maxage=60` on frame lists; frames are timestamp-addressed | Player history |
| `/api/weather.php` | `s-maxage=30, stale-while-revalidate=300` | Highest-traffic endpoint; `_cb=` busts forced refreshes |
| `/api/notam.php` | `s-maxage=60, stale-while-revalidate=120` on success only | Errors carry no cache headers and bypass |
| `/api/station-power.php` | `s-maxage=60, stale-while-revalidate=300` on success only | Errors and rate limits stay `no-store` |
| `/api/map-tiles.php` | `public, max-age=900` (radar) or `max-age=3600` (clouds) on tiles | Airports map overlays; tile URLs are frame- and hour-addressed, errors carry no cache headers |
| `/api/rainviewer-weather-maps.php` | `public, max-age=300, stale-while-revalidate=600` | Radar frame manifest for the airports map |
| `api.aviationwx.org/*` (Public API) | Per-endpoint profiles from `lib/public-api/response.php`: weather `s-maxage=60`, airport metadata `s-maxage=3600`, timestamped webcam frames immutable | Same respect-origin rule; `version.php` and other `no-store` responses self-exclude. Cached hits never reach origin, so they do not consume a client's app-level rate limit; `X-RateLimit-*` headers on a cached hit reflect the request that filled the cache |

### Never cache

Dashboard, homepage, and airports directory HTML (live safety data,
`no-cache` by design), `/api/time.php` (clock skew reference, `no-store`),
`/api/v1/version.php` (deploy detection, `no-store`), and
`/api/notam-map.php` (TFR GeoJSON behind a same-origin guard, so the
response varies by request headers). None of these need an exclusion
rule as long as no rule makes them eligible or the rule covering them
respects origin headers.

Versioned static assets (`/public/**.css` and `.js` with `?v=`) need no
rule at all: Cloudflare caches those extensions by default and respects
the origin's immutable headers from the versioned-asset nginx rules.

### Verifying a rule

```bash
# First request misses, second within the TTL hits
curl -sI "https://kspb.aviationwx.org/api/weather.php?airport=kspb" | grep -i cf-cache-status

# no-store endpoints must stay DYNAMIC even when their path is rule-eligible
curl -sI "https://kspb.aviationwx.org/webcam.php?id=kspb&cam=0&mtime=1" | grep -i cf-cache-status
```

### Challenges and the Public API host

Programmatic clients (Java SDKs, curl, server-to-server integrations)
cannot solve a Cloudflare challenge: any challenge issued on
`api.aviationwx.org` is a hard failure for the caller, usually surfacing
as a 403 with challenge HTML. Challenges are reputation-driven (client
IP, TLS fingerprint), so a partner behind a VPN can be challenged while
the same request succeeds elsewhere - which makes the breakage look
intermittent.

Configuration for the API host (Cloudflare dashboard, not this repo):

- A WAF custom rule `(http.host eq "api.aviationwx.org")` with action
  **Skip**, covering Security Level, Browser Integrity Check, and bot
  protection products the plan allows skipping. Free-plan Bot Fight Mode
  cannot be skipped per-host; if Security Events attributes challenges
  to it, the choice is disabling it zone-wide or upgrading.
- Any rate limiting or abuse rule that targets the API host must use
  **Block** (429), never a challenge action. The app already enforces
  per-client rate limits with `X-RateLimit-*` headers and 429s, which
  API clients handle correctly.
- L3/4 and HTTP DDoS managed rulesets stay on regardless; they are
  independent of challenge settings and only engage under attack
  patterns.

To diagnose a partner report, ask for the `cf-ray` ID from a failing
response and look it up under Security > Events, which names the product
that issued the challenge.

---

## Fail2ban Management

AviationWX uses dual fail2ban instances for defense in depth. See [Security Guide](SECURITY.md#fail2ban-brute-force-protection) for architecture details.

### Host-Level Fail2ban (SSH Protection)

Protects server SSH on port 22 with strict policies (5 failures = 7 day ban).

```bash
# Check all jails status
sudo fail2ban-client status

# Check SSH jail specifically
sudo fail2ban-client status sshd

# View currently banned IPs
sudo fail2ban-client status sshd | grep "Banned IP"

# Unban an IP (if needed)
sudo fail2ban-client set sshd unbanip <IP_ADDRESS>

# View fail2ban logs
sudo tail -f /var/log/fail2ban.log

# Restart fail2ban service
sudo systemctl restart fail2ban

# Check fail2ban service status
sudo systemctl status fail2ban
```

### Container-Level Fail2ban (Camera Upload Protection)

Protects FTP/SFTP camera uploads with forgiving policies (10 failures in 1 hour = 1 hour ban).

```bash
# Check all container jails
docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client status

# Check proftpd jail (ports match config.network_ports.ftp_control / ftps_explicit_tls; defaults 2121/2122)
docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client status proftpd

# Check sshd-sftp jail (port matches config.network_ports.sftp; default 2222)
docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client status sshd-sftp

# View currently banned IPs for proftpd
docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client status proftpd | grep "Banned IP"

# Unban a camera IP from proftpd
docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client set proftpd unbanip <IP_ADDRESS>

# Unban a camera IP from sshd-sftp
docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client set sshd-sftp unbanip <IP_ADDRESS>

# View ProFTPD authentication log
docker compose -f docker/docker-compose.prod.yml exec web tail -100 /var/log/proftpd.log | grep -i "fail\|denied"
```

### Troubleshooting Camera Bans

If a legitimate camera is banned:

1. **Check if banned:**
   ```bash
   docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client status proftpd
   ```

2. **Unban the IP:**
   ```bash
   docker compose -f docker/docker-compose.prod.yml exec web fail2ban-client set proftpd unbanip <CAMERA_IP>
   ```

3. **Fix camera configuration:**
   - Verify FTP/SFTP credentials in `airports.json`
   - Check camera's upload settings
   - Confirm network connectivity

4. **Monitor logs:**
   ```bash
   docker compose -f docker/docker-compose.prod.yml exec web tail -f /var/log/proftpd.log
   ```

**Note:** With forgiving policies (10 failures/hour = 1 hour ban), most configuration issues self-heal quickly.

### Bridge / SFTP uploads fail (chroot permissions)

Symptoms on the AviationWX Bridge: `ssh: unexpected packet in response to channel open` after password auth. On the server, `/var/log/aviationwx/sshd.log` shows `Accepted password` followed by:

```text
fatal: bad ownership or modes for chroot directory "/var/sftp/{username}"
```

**Cause:** Each SFTP chroot directory (`/var/sftp/{username}/`) must be `root:root` mode `755`. Uploads go to `files/` (`ftp:www-data` `2775`). A recursive `chown` on the host cache tree (for example `chown -R www-data /tmp/aviationwx-cache`) also changes `sftp/{user}/` and breaks sshd chroot.

**Verify:**

```bash
docker exec aviationwx-web bash -lc 'namei -l /var/sftp/kspbcam1 /var/sftp/kspbcam1/files'
docker exec aviationwx-web bash -lc 'grep -i "bad ownership\|kspbcam" /var/log/aviationwx/sshd.log | tail -20'
```

**Repair (run as root in the web container):**

```bash
docker exec -u root aviationwx-web /usr/local/libexec/aviationwx/repair-sftp-chroot-permissions.sh
# or full push sync (also repairs chroots, then syncs users if config changed):
docker exec -u root aviationwx-web php /var/www/html/scripts/sync-push-config.php
```

**Prevention:** Deploy applies `www-data` ownership only to cache data directories, not `sftp/{user}/`. Nightly `set-cache-permissions.sh` and every `sync-push-config.php` run call the repair script; both exit non-zero if repair fails (check `set-cache-permissions.log` or deploy sync output). Do not run `chown -R www-data` on `/tmp/aviationwx-cache` on the host without re-running repair afterward.

### Upload health probe and service watchdog

Production can run functional FTPS/SFTP upload probes and restart wedged daemons automatically.

| Component | Interval | Role |
|-----------|----------|------|
| `upload-probe-runner.sh` | `config.upload_health_probe.interval_sec` (default 30s) | Passive upload test, writes heartbeat |
| `service-watchdog.sh` | 50s loop | Reads heartbeat, restarts ProFTPD or container sshd when unhealthy |

**Enable:** Set `config.upload_health_probe.enabled` to `true` in production `airports.json` with a **dedicated** probe user (must not match any `push_config.username`). See [Configuration](CONFIGURATION.md#upload-health-probe).

**State and logs:**

| Path | Purpose |
|------|---------|
| `/var/lib/aviationwx/upload-probe.json` | Last probe heartbeat (mode 600) |
| `/var/log/aviationwx/upload-probe.log` | Probe runner output |
| `/var/log/aviationwx/service-watchdog.log` | Watchdog and restart actions |
| `app.log` | Structured `upload health` events (failures, restarts, throttling) |

**Recovery policy:** Two consecutive failed or stale probe evaluations per protocol, then at most one restart per 30 minutes per daemon (ProFTPD and container sshd throttled separately). Process death uses the same per-daemon throttle. Missing `jq` or a corrupt heartbeat is treated as unhealthy (fail closed).

**Probe connect host:** Production Docker uses `network_mode: host`. Set `config.upload_health_probe.probe_connect_host` to `127.0.0.1` so on-box probes reach ProFTPD and sshd locally. Leave empty only if probes succeed via `upload_hostname` without hairpin NAT. External cameras still use `upload_hostname`. When the connect host is loopback or a bare IP, FTPS probes set `AVWX_FTPS_SKIP_HOSTNAME_VERIFY` so the public ProFTPD certificate hostname does not fail the on-box check.

**SFTP host key roster (HTTPS):** Bridge and other SFTP clients can fetch live sshd host key fingerprints from the upload hostname:

```bash
UPLOAD_HOST=$(jq -r '.config.upload_hostname // empty' ~/airports.json)
SFTP_PORT=$(jq -r '.config.network_ports.sftp // 2222' ~/airports.json)
curl -fsS "https://${UPLOAD_HOST}/.well-known/aviationwx-upload-ssh-host-keys.json" | jq .
ssh-keyscan -p "${SFTP_PORT}" "${UPLOAD_HOST}" | ssh-keygen -lf -
```

Every `SHA256:` from `ssh-keyscan` must appear in the JSON `sha256[]` array. Fingerprints are computed at request time from `/etc/ssh/ssh_host_*_key.pub` in the web container (same container that runs sshd). After an image rebuild, re-run the comparison to confirm the roster tracks new keys.

**Probe files:** Each run clears any prior on-disk `aviationwx-probe-healthcheck.txt` under the probe FTPS/SFTP upload directories, then uploads a fresh copy (no per-run timestamp filenames). Clearing first avoids permission-denied overwrites when a leftover file is owned by another uid. Probes do not require a remote FTP `DELE` for health: cleanup is local clear plus overwrite via `pasv-probe.py` (FTPS) or SFTP upload (same flow for both).

```bash
# Heartbeat and recent probe log
docker exec aviationwx-web cat /var/lib/aviationwx/upload-probe.json | jq .
docker exec aviationwx-web tail -50 /var/log/aviationwx/upload-probe.log

# Watchdog / restarts
docker exec aviationwx-web tail -50 /var/log/aviationwx/service-watchdog.log
sudo grep -i 'upload health\|upload probe' /var/aviationwx/logs/app.log | tail -20
```

---

## Maintainer tooling

### Config check and NASR cross-check

`make config-check` (or `php scripts/config-check.php`) prints environment flags and loads the resolved `airports.json`. When a local NASR APT cache is present (`cache/nasr/nasr_apt.json` or the configured slice for the current config SHA), it also compares per-airport `elevation_ft` and `magnetic_declination` against FAA NASR and prints **warnings only** (exit code 0). Missing NASR cache skips the cross-check gracefully; CI environments without the cache are the common case.

```bash
make config-check
CONFIG_PATH=/path/to/your/airports.json make config-check
```

`php scripts/validate-airports-json.php path/to/airports.json` runs the same NASR cross-check as step 4 when cache is available.

**Tolerances:** elevation ±2 ft (rounded integers); per-airport magnetic declination ±1.0°. Global `config.magnetic_declination` and WMM are not compared — only explicit per-airport overrides.

**Interpretation:** Per-airport values intentionally override NASR at runtime; warnings flag possible stale config, not deploy blockers. NASR `MAG_VARN_YEAR` may be years old; magnetic warnings are a sanity check, not a substitute for WMM. Refresh NASR with `php scripts/fetch-nasr-apt.php` after parser or cycle updates.

### Runway fusion diff report

`php scripts/report-runway-fusion-diff.php` (add `--json` for machine-readable output) compares the pre-fusion live runway selection against the fused inventory for every configured, enabled airport. It reads the same inputs as the fusion worker (NASR cache, runways merge cache, airports.json) and writes nothing. Use it to enumerate which airports will show a different runway list or wind diagram after a deploy that introduces the fused read paths, and to review the impact of a config or data change:

```bash
docker compose -f docker/docker-compose.prod.yml exec -T web php scripts/report-runway-fusion-diff.php
```

Per affected airport it lists added/changed/removed list pairs (with the fused source), field-level live-versus-fused values, and derived diagram segments. A removed pair is not automatically a loss. The fused inventory is a union, but the precedence rules can legitimately drop a pair the live list carried: a bare designator at a true-parallel bearing dropped by lettered parallels, or a pair now won by a named config row. The report labels removed pairs "expected when a lettered parallel drops it or a named config row wins it"; the label names both precedence exceptions, not a verdict. Any removed pair that matches neither precedence exception is a bug, not data.

---

## Related Documentation

- [Deployment Guide](DEPLOYMENT.md) - Production deployment
- [Architecture](ARCHITECTURE.md) - System design
- [Configuration](CONFIGURATION.md) - Airport configuration
- [Testing](TESTING.md) - Test strategy
