#!/bin/bash
set -e

# APP_ENV defaults to production: this image ships a real site, not a demo.
# Override it (APP_ENV=development, APP_ENV=testing, ...) for local work; the
# compose files pin the value that fits their stack. APP_ENV only drives the
# application's production checks (isProduction() in lib/config.php). It does
# not decide where Apache binds; that is APACHE_LISTEN_ADDR, near the bottom.
APP_ENV="${APP_ENV:-production}"
export APP_ENV

# Ensure config directory exists (needed for other config files)
CONFIG_DIR="/var/www/html/config"
if [ ! -d "${CONFIG_DIR}" ]; then
    echo "Creating config directory: ${CONFIG_DIR}"
    mkdir -p "${CONFIG_DIR}"
    chown www-data:www-data "${CONFIG_DIR}" 2>/dev/null || true
fi

# Ensure secrets directory exists (needed for airports.json mount via CONFIG_PATH)
SECRETS_DIR="/var/www/html/secrets"
if [ ! -d "${SECRETS_DIR}" ]; then
    echo "Creating secrets directory: ${SECRETS_DIR}"
    mkdir -p "${SECRETS_DIR}"
    chown www-data:www-data "${SECRETS_DIR}" 2>/dev/null || true
fi

# Resolve the config path the same way the app does
# (resolveAirportsConfigFilePath in lib/config.php), so the cron sync below
# rewrites CONFIG_PATH to the file the web actually serves. The app checks
# CONFIG_PATH, then the secrets mount, then the repo default; mirror that
# order here. An explicitly set CONFIG_PATH is always honored: if it points
# at something broken, the checks below fail loudly on it instead of
# falling through to a different file the operator did not ask for.
CONFIG_FILE="${CONFIG_DIR}/airports.json"
if [ -n "${CONFIG_PATH:-}" ]; then
    CONFIG_FILE="${CONFIG_PATH}"
elif [ -f "${SECRETS_DIR}/airports.json" ]; then
    CONFIG_FILE="${SECRETS_DIR}/airports.json"
fi

# Handle airports.json fallback for local development
# Production: airports.json is mounted from /home/aviationwx/airports.json (must exist)
# Local: If airports.json doesn't exist, create it from fallback sources (example > test fixture)
if [ -d "${CONFIG_FILE}" ]; then
    # A bind mount whose host source does not exist gets created as a directory.
    # That directory can never become a config file from inside the container,
    # and every fallback copy below fails against it, so fail here with the fix.
    echo "❌ ERROR: ${CONFIG_FILE} is a directory, not a file" >&2
    echo "   This happens when a bind mount's host source did not exist at" >&2
    echo "   'docker compose up' time: Docker created a directory there." >&2
    echo "   Fix: remove the directory on the host first. For the default" >&2
    echo "   self-host mount that is: sudo rm -rf config/airports.json" >&2
    echo "   (Docker creates it root-owned, hence sudo). Then create the file:" >&2
    echo "   from the repo root run 'make config-example', or place your own" >&2
    echo "   airports.json at the mount source, and start the container again." >&2
    exit 1
fi

# A FIFO, socket, or device file at CONFIG_FILE passes neither check above:
# the fallback cp below would open the FIFO for writing and block forever,
# since nothing inside the container ever reads it. Fail here instead.
if [ -e "${CONFIG_FILE}" ] && [ ! -f "${CONFIG_FILE}" ]; then
    echo "❌ ERROR: ${CONFIG_FILE} exists but is not a regular file" >&2
    echo "   (FIFO, socket, or device). Replace it with a real" >&2
    echo "   airports.json at the mount source, then start the container again." >&2
    exit 1
fi

# A dangling symlink passes -e and -f (both follow the link and see nothing)
# and every fallback cp below fails with a confusing "not writing through
# dangling symlink" that the 2>/dev/null hides, leaving only the misleading
# "read-only mount?" warning. Name the actual shape.
if [ -L "${CONFIG_FILE}" ] && [ ! -e "${CONFIG_FILE}" ]; then
    echo "❌ ERROR: ${CONFIG_FILE} is a dangling symlink" >&2
    echo "   Its target does not exist. Point the mount at a real" >&2
    echo "   airports.json, or remove the link, then start the container" >&2
    echo "   again." >&2
    exit 1
fi

if [ ! -f "${CONFIG_FILE}" ]; then
    echo "airports.json not found in config directory, checking for fallback sources..."
    
    # Try to copy from example file (for local development)
    EXAMPLE_FILE="/var/www/html/config/airports.json.example"
    TEST_FILE="/var/www/html/tests/Fixtures/airports.json.test"
    
    if [ -f "${EXAMPLE_FILE}" ]; then
        echo "Copying airports.json from example file..."
        cp "${EXAMPLE_FILE}" "${CONFIG_FILE}" 2>/dev/null || {
            echo "⚠️  Warning: Could not write to ${CONFIG_FILE} (read-only mount?)"
            echo "  Falling back to test fixture..."
        }
    fi
    
    # If still doesn't exist (either example wasn't found or copy failed), try test fixture
    if [ ! -f "${CONFIG_FILE}" ] && [ -f "${TEST_FILE}" ]; then
        echo "Copying airports.json from test fixture..."
        cp "${TEST_FILE}" "${CONFIG_FILE}" 2>/dev/null || {
            echo "⚠️  Warning: Could not write to ${CONFIG_FILE} (read-only mount?)"
        }
    fi
    
    # Verify file was created
    if [ -f "${CONFIG_FILE}" ]; then
        chmod 640 "${CONFIG_FILE}" 2>/dev/null || true
        chown root:www-data "${CONFIG_FILE}" 2>/dev/null || true
        echo "✓ Created airports.json from fallback source"
    else
        echo "❌ ERROR: no usable airports.json configuration found" >&2
        echo "   Looked for: ${CONFIG_FILE}" >&2
        echo "   Fallback sources tried (neither could be copied into place):" >&2
        echo "     - ${EXAMPLE_FILE} (image example config)" >&2
        echo "     - ${TEST_FILE} (test fixture)" >&2
        echo "   Refusing to start a site with no airports." >&2
        echo "   Options:" >&2
        echo "     - From the repo root: make config-example (mock mode)" >&2
        echo "     - Or point CONFIG_PATH and the matching bind mount at" >&2
        echo "       your own airports.json. See docs/LOCAL_SETUP.md." >&2
        exit 1
    fi
fi

# Apply optional runtime PHP ini overrides. Compose files pass these through
# from the project .env (see docker-compose.yml); without this block the
# values would sit unused in the container env. Baked defaults live in
# custom.ini; later conf.d files win in the PHP scan, so this file overrides
# them. Written before the JSON gate below so the gate parses under the same
# limits the app will use: a config that fits the baked memory default but not
# a lowered override would pass the gate and then fail at request time.
PHP_INI_OVERRIDES=/usr/local/etc/php/conf.d/env-overrides.ini

# Normalize PHP ini size values (digits with optional K/M/G/T suffix, e.g.
# 100M or 2G) to bytes so upload and POST caps compare across units. Returns 0
# for values that do not parse; an unparseable value just skips the check.
php_size_to_bytes() {
    local v="$1"
    if ! [[ "$v" =~ ^[0-9]+[kKmMgGtT]?$ ]]; then
        echo 0
        return 0
    fi
    local num="${v%[kKmMgGtT]}"
    case "${v#"$num"}" in
        k|K) echo $((num * 1024)) ;;
        m|M) echo $((num * 1024 * 1024)) ;;
        g|G) echo $((num * 1024 * 1024 * 1024)) ;;
        t|T) echo $((num * 1024 * 1024 * 1024 * 1024)) ;;
        *) echo "$num" ;;
    esac
}

if [ -n "${PHP_MEMORY_LIMIT:-}" ] || [ -n "${PHP_MAX_EXECUTION_TIME:-}" ] \
    || [ -n "${PHP_UPLOAD_MAX_FILESIZE:-}" ] || [ -n "${PHP_POST_MAX_SIZE:-}" ]; then
    # upload_max_filesize caps a single file; post_max_size caps the whole
    # multipart body. A POST cap below the upload cap makes big pushes fail with
    # an empty $_FILES, so require POST >= upload using the baked 100M defaults
    # for values left unset.
    UPLOAD_MAX="${PHP_UPLOAD_MAX_FILESIZE:-100M}"
    POST_MAX="${PHP_POST_MAX_SIZE:-100M}"
    if [ "$(php_size_to_bytes "$UPLOAD_MAX")" -gt "$(php_size_to_bytes "$POST_MAX")" ]; then
        echo "❌ PHP_POST_MAX_SIZE (${POST_MAX}) must be >= PHP_UPLOAD_MAX_FILESIZE (${UPLOAD_MAX}); uploads above the POST cap fail with empty _FILES" >&2
        exit 1
    fi
    : > "${PHP_INI_OVERRIDES}"
    [ -n "${PHP_MEMORY_LIMIT:-}" ] && echo "memory_limit = ${PHP_MEMORY_LIMIT}" >> "${PHP_INI_OVERRIDES}"
    [ -n "${PHP_MAX_EXECUTION_TIME:-}" ] && echo "max_execution_time = ${PHP_MAX_EXECUTION_TIME}" >> "${PHP_INI_OVERRIDES}"
    [ -n "${PHP_UPLOAD_MAX_FILESIZE:-}" ] && echo "upload_max_filesize = ${PHP_UPLOAD_MAX_FILESIZE}" >> "${PHP_INI_OVERRIDES}"
    [ -n "${PHP_POST_MAX_SIZE:-}" ] && echo "post_max_size = ${PHP_POST_MAX_SIZE}" >> "${PHP_INI_OVERRIDES}"
fi

# The file exists and is a regular file; now make sure it parses to a JSON
# object. Use PHP's own parser (the same one the app runs in
# lib/config.php), not jq: jq accepts a BOM-prefixed document and several
# concatenated documents that PHP rejects, so a jq-only gate would pass a file
# that fails at runtime. json_decode with assoc=false returns a stdClass only
# for an object; arrays, scalars, and null come back as other types. The app
# requires an object root, so reject those here, naming the file and the
# reason, instead of letting them fail the load or a schema check later. The
# decode depth is left at the parser default, which the runtime call uses too;
# a hardcoded number here would be a second place to keep in sync.
parse_rc=0
parse_output=$(php -r '
$raw = @file_get_contents($argv[1]);
if ($raw === false) { exit(9); }
if (trim($raw) === "") { exit(3); }
try {
    $decoded = json_decode($raw, associative: false, flags: JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    fwrite(STDERR, "parse error: " . $e->getMessage());
    exit(1);
}
if (!($decoded instanceof stdClass)) { exit(2); }
exit(0);
' -- "${CONFIG_FILE}" 2>&1) || parse_rc=$?
if [ "${parse_rc}" -ne 0 ]; then
    case "${parse_rc}" in
        3) echo "❌ ERROR: ${CONFIG_FILE} is empty or contains only whitespace" >&2 ;;
        2) echo "❌ ERROR: ${CONFIG_FILE} is valid JSON, but not an object" >&2
           echo "   The config root must be an object; an array, scalar, or null" >&2
           echo "   cannot hold the airport config." >&2 ;;
        1) echo "❌ ERROR: ${CONFIG_FILE} is not valid JSON" >&2
           if [ -n "${parse_output}" ]; then
               echo "   ${parse_output}" >&2
           fi ;;
        *) echo "❌ ERROR: the JSON check on ${CONFIG_FILE} failed" >&2
           if [ -n "${parse_output}" ]; then
               echo "   ${parse_output}" >&2
           fi ;;
    esac
    echo "   Fix the file on the host, then start the container again." >&2
    exit 1
fi

# cron.d files do not inherit the container environment. Sync the crontab's
# CONFIG_PATH with the resolved config path so cron jobs read the same
# airports.json the web app does. The baked crontab carried a hardcoded
# secrets path that local and production mounts do not use.
CRON_FILE="/etc/cron.d/aviationwx-cron"
if [ -f "${CRON_FILE}" ]; then
    if grep -q "^CONFIG_PATH=" "${CRON_FILE}"; then
        # A failed sync leaves cron reading the baked placeholder while the web
        # app reads CONFIG_FILE: split-brain config with a success banner. Fail
        # loudly instead. (Under set -e a bare && chain would skip to the echo
        # whenever awk or mv failed, since only the last command of a chain is
        # checked.)
        # Pass the path through the environment, not awk -v: -v interprets
        # backslash escapes and would corrupt a config path containing them.
        if SYNC_CONFIG_PATH="${CONFIG_FILE}" awk '
            /^CONFIG_PATH=/ { print "CONFIG_PATH=" ENVIRON["SYNC_CONFIG_PATH"]; next }
            { print }
        ' "${CRON_FILE}" > "${CRON_FILE}.tmp" && mv "${CRON_FILE}.tmp" "${CRON_FILE}" && chmod 0644 "${CRON_FILE}"; then
            echo "✓ Crontab CONFIG_PATH synced to ${CONFIG_FILE}"
        else
            rm -f "${CRON_FILE}.tmp"
            echo "❌ ERROR: failed to sync CONFIG_PATH in ${CRON_FILE}" >&2
            echo "   Cron jobs may read a different config than the web app." >&2
            echo "   Refusing to start. Check that ${CRON_FILE} is writable." >&2
            exit 1
        fi
    else
        echo "⚠️  Warning: ${CRON_FILE} has no CONFIG_PATH= line to sync;" >&2
        echo "   cron jobs will not see the resolved config path" >&2
    fi
fi

# Secure airports.json permissions (prevents SFTP users from reading sensitive config)
# airports.json contains API keys, passwords, and other secrets
# Permissions: 640 (root read/write, www-data read, others none)
echo "Securing config file permissions..."
# Include resolved CONFIG_FILE first (CONFIG_PATH may point outside default paths)
SECURE_CONFIG_FILES=(
    "${CONFIG_FILE}"
    "/var/www/html/config/airports.json"
    "/var/www/html/secrets/airports.json"
    "/home/aviationwx/airports.json"
)
for config_file in "${SECURE_CONFIG_FILES[@]}"; do
    if [ -f "$config_file" ]; then
        chmod 640 "$config_file" 2>/dev/null || true
        chown root:www-data "$config_file" 2>/dev/null || true
    fi
done
echo "✓ Config files secured (640 root:www-data)"

# TCP port map: optional config.network_ports (defaults match deploy-configure-firewall.sh).
# Applies to ProFTPD, sshd (SFTP), and fail2ban inside this container.
HOST_HTTP_PORT=80
HOST_HTTPS_PORT=443
FTP_CONTROL_PORT=2121
FTPS_EXPLICIT_TLS_PORT=2122
SFTP_PORT=2222
FTP_PASSIVE_MIN=50000
FTP_PASSIVE_MAX=51000
SSH_PORT=22

validate_tcp_port() {
    local p="$1"
    local name="$2"
    if ! [[ "$p" =~ ^[0-9]+$ ]] || [ "$p" -lt 1 ] || [ "$p" -gt 65535 ]; then
        echo "⚠️  Warning: invalid $name ($p), must be 1-65535 - using default"
        return 1
    fi
    return 0
}

load_network_ports_from_config() {
    local config="$1"
    if [ ! -f "$config" ]; then
        echo "✓ Network ports: using defaults (config file missing: $config)"
        return 0
    fi
    if ! command -v jq >/dev/null 2>&1; then
        echo "⚠️  Warning: jq missing; network ports use stock Docker defaults"
        return 0
    fi
    if jq -e '(.config | has("host_firewall"))' "$config" >/dev/null 2>&1; then
        echo "❌ config.host_firewall is not a valid key; TCP ports are configured in config.network_ports" >&2
        exit 1
    fi
    if ! jq -e '(.config.network_ports != null)' "$config" >/dev/null 2>&1; then
        echo "✓ Network ports: not set - using defaults"
        return 0
    fi
    if ! jq -e '(.config.network_ports | type == "object")' "$config" >/dev/null 2>&1; then
        echo "❌ config.network_ports must be a JSON object" >&2
        exit 1
    fi
    if ! jq -e '(.config.network_ports | to_entries | map(select(.value != null and (.value | type != "number"))) | length == 0)' "$config" >/dev/null 2>&1; then
        echo "❌ config.network_ports must use JSON numbers for port fields (not strings)" >&2
        exit 1
    fi
    local merged='(.config.network_ports // {})'
    local http https fc ft sftp pmin pmax sshp
    http=$(jq -r "${merged} | .http // 80" "$config")
    https=$(jq -r "${merged} | .https // 443" "$config")
    fc=$(jq -r "${merged} | .ftp_control // 2121" "$config")
    ft=$(jq -r "${merged} | .ftps_explicit_tls // 2122" "$config")
    sftp=$(jq -r "${merged} | .sftp // 2222" "$config")
    pmin=$(jq -r "${merged} | .ftp_passive_min // 50000" "$config")
    pmax=$(jq -r "${merged} | .ftp_passive_max // 51000" "$config")
    sshp=$(jq -r "${merged} | .ssh // 22" "$config")

    if validate_tcp_port "$http" "network_ports.http"; then HOST_HTTP_PORT="$http"; fi
    if validate_tcp_port "$https" "network_ports.https"; then HOST_HTTPS_PORT="$https"; fi
    if validate_tcp_port "$fc" "network_ports.ftp_control"; then FTP_CONTROL_PORT="$fc"; fi
    if validate_tcp_port "$ft" "network_ports.ftps_explicit_tls"; then FTPS_EXPLICIT_TLS_PORT="$ft"; fi
    if validate_tcp_port "$sftp" "network_ports.sftp"; then SFTP_PORT="$sftp"; fi
    if validate_tcp_port "$pmin" "network_ports.ftp_passive_min"; then FTP_PASSIVE_MIN="$pmin"; fi
    if validate_tcp_port "$pmax" "network_ports.ftp_passive_max"; then FTP_PASSIVE_MAX="$pmax"; fi
    if validate_tcp_port "$sshp" "network_ports.ssh"; then SSH_PORT="$sshp"; fi

    if [ "$FTP_PASSIVE_MIN" -ge "$FTP_PASSIVE_MAX" ]; then
        echo "⚠️  Warning: network_ports passive range invalid (min >= max) - using 50000-51000"
        FTP_PASSIVE_MIN=50000
        FTP_PASSIVE_MAX=51000
    fi

    echo "✓ Network ports from config: http=${HOST_HTTP_PORT} https=${HOST_HTTPS_PORT} ftp_control=${FTP_CONTROL_PORT} ftps_explicit_tls=${FTPS_EXPLICIT_TLS_PORT} sftp=${SFTP_PORT} passive=${FTP_PASSIVE_MIN}-${FTP_PASSIVE_MAX} ssh=${SSH_PORT}"
    if [ "$FTP_CONTROL_PORT" -eq "$FTPS_EXPLICIT_TLS_PORT" ]; then
        echo "  (ftp_control equals ftps_explicit_tls: one ProFTPD control listener; fail2ban uses that port set)"
    else
        echo "  ⚠️  ftps_explicit_tls differs from ftp_control: ProFTPD listens on ftp_control only."
        echo "     UFW/fail2ban still track both values from network_ports; use NAT (e.g. ftps_alt) if clients need another inbound control port."
    fi
}

load_network_ports_from_config "$CONFIG_FILE"

# Start cron daemon in background
echo "Starting cron daemon..."
cron

# Reload cron configuration to ensure it picks up crontab files
# This is especially important on macOS Docker where cron may not auto-reload
sleep 2
if pgrep -x cron > /dev/null; then
    # Send SIGHUP to reload cron configuration
    pkill -HUP cron 2>/dev/null || true
    echo "✓ Cron daemon started and configuration reloaded"
else
    echo "⚠️  Warning: Cron daemon may not have started properly"
fi

# Initialize cache directory with correct permissions
# This is critical after reboots when /tmp is cleared and the mount point
# may be created with wrong ownership/permissions
echo "Initializing cache directory..."
# Subdirectories must match lib/cache-paths.php ensureAllCacheDirs() (except /var/sftp: chroot parent is set in libexec set-cache-permissions with cache/FTP).
CACHE_DIR="/var/www/html/cache"
WEBCAM_CACHE_DIR="${CACHE_DIR}/webcams"
WEATHER_CACHE_DIR="${CACHE_DIR}/weather"
FTP_CACHE_DIR="${CACHE_DIR}/ftp"
METRICS_DIR="${CACHE_DIR}/metrics"
METRICS_HOURLY_DIR="${METRICS_DIR}/hourly"
METRICS_DAILY_DIR="${METRICS_DIR}/daily"
METRICS_WEEKLY_DIR="${METRICS_DIR}/weekly"
METRICS_SPILL_DIR="${METRICS_DIR}/spill"
PEAK_GUSTS_DIR="${CACHE_DIR}/peak_gusts"
TEMP_EXTREMES_DIR="${CACHE_DIR}/temp_extremes"
RUNWAYS_DIR="${CACHE_DIR}/runways"
OURAIRPORTS_DIR="${CACHE_DIR}/ourairports"
NASR_DIR="${CACHE_DIR}/nasr"
NOTAM_DIR="${CACHE_DIR}/notam"
STATION_POWER_DIR="${CACHE_DIR}/station-power"
STATION_POWER_HISTORY_DIR="${CACHE_DIR}/station-power-history"
PARTNERS_DIR="${CACHE_DIR}/partners"
PARTNERS_LUM_DIR="${PARTNERS_DIR}/lum"
RATE_LIMITS_DIR="${CACHE_DIR}/rate_limits"
MAP_TILES_DIR="${CACHE_DIR}/map_tiles"
SOCIAL_DIR="${CACHE_DIR}/social"

# runuser (util-linux) is required: cache dirs and the scheduler must be created/run as
# www-data, never as root, so webcam cache permissions stay consistent with Apache.
if ! command -v runuser >/dev/null 2>&1; then
    echo "ERROR: runuser is required in this image (package util-linux) but was not found." >&2
    exit 1
fi

# Create cache dirs as www-data first. Production bind-mounts cache from the host
# (often owned by www-data). Under rootless Docker, container "root" maps to an
# unprivileged host UID and cannot mkdir inside that tree; www-data can.
# CI (docker-compose.yml) may bind-mount a host dir root-owned; container root can chown the mount
# root so www-data can mkdir. If that still fails, fall back to root mkdir once, then
# libexec set-cache-permissions fixes ownership.
ensure_cache_subdirs() {
    local dirs=(
        "${CACHE_DIR}"
        "${PEAK_GUSTS_DIR}"
        "${TEMP_EXTREMES_DIR}"
        "${RUNWAYS_DIR}"
        "${OURAIRPORTS_DIR}"
        "${NASR_DIR}"
        "${WEATHER_CACHE_DIR}"
        "${WEATHER_CACHE_DIR}/history"
        "${WEBCAM_CACHE_DIR}"
        "${FTP_CACHE_DIR}"
        "${NOTAM_DIR}"
        "${STATION_POWER_DIR}"
        "${STATION_POWER_HISTORY_DIR}"
        "${PARTNERS_DIR}"
        "${PARTNERS_LUM_DIR}"
        "${RATE_LIMITS_DIR}"
        "${METRICS_DIR}"
        "${METRICS_HOURLY_DIR}"
        "${METRICS_DAILY_DIR}"
        "${METRICS_WEEKLY_DIR}"
        "${METRICS_SPILL_DIR}"
        "${MAP_TILES_DIR}"
        "${SOCIAL_DIR}"
    )
    if [ -d "${CACHE_DIR}" ] && ! runuser -u www-data -- test -w "${CACHE_DIR}" 2>/dev/null; then
        chown www-data:www-data "${CACHE_DIR}" 2>/dev/null || true
        chmod 755 "${CACHE_DIR}" 2>/dev/null || true
    fi
    if runuser -u www-data -- mkdir -p "${dirs[@]}"; then
        return 0
    fi
    echo "Warning: www-data could not mkdir cache subdirs (bind mount ownership?). Using root once; set-cache-permissions.sh will align ownership." >&2
    mkdir -p "${dirs[@]}"
}

echo "Ensuring cache subdirectories exist..."
ensure_cache_subdirs

# Cache/webcams/FTP ownership plus SFTP chroot repair (set-cache-permissions.sh; same as 01:00 root cron).
if [ ! -x /usr/local/libexec/aviationwx/set-cache-permissions.sh ]; then
    echo "ERROR: /usr/local/libexec/aviationwx/set-cache-permissions.sh missing or not executable." >&2
    exit 1
fi
if ! /usr/local/libexec/aviationwx/set-cache-permissions.sh; then
    echo "ERROR: set-cache-permissions.sh failed (SFTP chroot repair or cache ownership)." >&2
    exit 1
fi

if [ -d "${CACHE_DIR}" ]; then
    echo "✓ Cache directory initialized"
    
    # Clear circuit breaker state on container startup
    # This ensures fresh circuit breaker state after code deployments
    # that may change circuit breaker logic
    echo "Clearing circuit breaker state..."
    if [ -f /var/www/html/scripts/deploy-clear-circuit-breakers.php ]; then
        if php /var/www/html/scripts/deploy-clear-circuit-breakers.php 2>&1; then
            echo "✓ Circuit breakers cleared successfully"
        else
            echo "⚠️  Warning: Circuit breaker clearing script returned non-zero exit code"
            echo "   Continuing startup anyway..."
        fi
    else
        # Fallback: manually clear the main backoff.json file
        if [ -f "${CACHE_DIR}/backoff.json" ]; then
            rm -f "${CACHE_DIR}/backoff.json" && echo "✓ Cleared circuit breaker state (fallback)"
        fi
    fi
else
    echo "⚠️  Warning: Cache directory does not exist and could not be created"
fi

# Stale drain markers on the shared cache volume would leave a new scheduler paused.
# Basenames must match DEPLOY_DRAIN_*_BASENAME in lib/constants.php.
if [ -d "${CACHE_DIR}" ]; then
    rm -f "${CACHE_DIR}/deploy-drain.flag" "${CACHE_DIR}/deploy-drain.done" 2>/dev/null || true
fi

# Persist deploy SHA for CLI/cron: health-check restarts inherit crontab env, not compose GIT_SHA.
# Refresh every start; remove when unset so a shared cache mount cannot keep a prior container SHA.
DEPLOY_GIT_SHA_FILE="${CACHE_DIR}/.deploy-git-sha"
if [ -d "${CACHE_DIR}" ]; then
    if [ -n "${GIT_SHA:-}" ]; then
        if printf '%s\n' "${GIT_SHA}" > "${DEPLOY_GIT_SHA_FILE}"; then
            chmod 644 "${DEPLOY_GIT_SHA_FILE}" 2>/dev/null || true
            echo "✓ Persisted deploy GIT_SHA to ${DEPLOY_GIT_SHA_FILE}"
            if runuser -u www-data -- /usr/local/bin/php /var/www/html/scripts/repair-notam-map-build-token.php; then
                :
            else
                echo "⚠️  NOTAM map build-token repair skipped or failed" >&2
            fi
        else
            echo "⚠️  Failed to persist deploy GIT_SHA to ${DEPLOY_GIT_SHA_FILE}" >&2
        fi
    else
        rm -f "${DEPLOY_GIT_SHA_FILE}" 2>/dev/null || true
        echo "⚠️  GIT_SHA unset - removed ${DEPLOY_GIT_SHA_FILE} if present"
    fi
fi

# Scheduler: initial start authority is this entrypoint (one daemon after cache is ready).
# Cron runs scripts/scheduler-health-check.php every minute as a watchdog only (confirm lock/PID,
# start a replacement when missing or unhealthy). It must not duplicate a healthy daemon.
# Scheduler runs as www-data so cache and worker subprocesses match Apache (see ProcessPool).
# Must start after cache permissions (including webcams setgid) are applied.
# Use POSIX sh (not bash -c): non-interactive sh exits right after backgrounding; avoids a lingering bash parent.
echo "Starting scheduler daemon..."
runuser -u www-data -- /bin/sh -c 'cd /var/www/html && nohup /usr/local/bin/php /var/www/html/scripts/scheduler.php >/dev/null 2>&1 &'
echo "✓ Scheduler started as www-data"

# Initialize log directory with correct permissions
# This directory stores file-based logs for cron jobs and Apache
echo "Initializing log directory..."
LOG_DIR="/var/log/aviationwx"

# Create log directory if it doesn't exist
if [ ! -d "${LOG_DIR}" ]; then
    echo "Creating log directory: ${LOG_DIR}"
    mkdir -p "${LOG_DIR}"
fi

# Set ownership to www-data:www-data for most logs
# Some cron jobs run as root, but we'll allow both to write
if [ -d "${LOG_DIR}" ]; then
    # Try to change ownership - may fail if not running as root, but that's OK
    chown -R www-data:www-data "${LOG_DIR}" 2>/dev/null || {
        echo "Warning: Could not change ownership of log directory (may already be correct)"
    }
    
    # Set permissions: 755 for directory, allow group write for cron (root) and www-data
    chmod 755 "${LOG_DIR}" 2>/dev/null || true
    
    # Create initial log files with proper permissions (align with config/crontab + Apache)
    touch "${LOG_DIR}/cron-heartbeat.log" \
          "${LOG_DIR}/scheduler-health-check.log" \
          "${LOG_DIR}/memory-sampler.log" \
          "${LOG_DIR}/cleanup-push-upload-debris.log" \
          "${LOG_DIR}/cleanup-cache.log" \
          "${LOG_DIR}/apache-access.log" \
          "${LOG_DIR}/apache-error.log" \
          "${LOG_DIR}/sshd.log" \
          "${LOG_DIR}/service-watchdog.log" \
          "${LOG_DIR}/upload-probe.log" \
          "${LOG_DIR}/app.log" \
          "${LOG_DIR}/user.log" 2>/dev/null || true
    
    # Set ownership: www-data for most logs, root for system logs
    # Use 775 permissions on directory to allow both www-data and root to write
    chmod 775 "${LOG_DIR}" 2>/dev/null || true
    chown www-data:www-data "${LOG_DIR}"/*.log 2>/dev/null || true
    chmod 644 "${LOG_DIR}"/*.log 2>/dev/null || true
    # System logs owned by root (nightly set-cache-permissions log lives under /var/lib/aviationwx; see config/crontab)
    chown root:root "${LOG_DIR}/sshd.log" "${LOG_DIR}/service-watchdog.log" "${LOG_DIR}/upload-probe.log" 2>/dev/null || true
    chmod 644 "${LOG_DIR}/sshd.log" "${LOG_DIR}/service-watchdog.log" "${LOG_DIR}/upload-probe.log" 2>/dev/null || true
    # Ensure heartbeat log is writable by both www-data and root
    chmod 666 "${LOG_DIR}/cron-heartbeat.log" 2>/dev/null || true
    
    echo "✓ Log directory initialized"
else
    echo "⚠️  Warning: Log directory does not exist and could not be created"
fi

# FTP/SFTP parent dirs: libexec set-cache-permissions (called with cache init above)

# The upload cluster (ProFTPD, sshd, fail2ban, rsyslog, upload probes) boots only
# when at least one configured camera is a push camera; a pull-only site has no
# upload doors to open. If detection cannot run, the cluster stays disabled
# (fail closed) so a broken boot can never reopen doors.
if [ -x /usr/local/bin/php ]; then
    APP_PHP=/usr/local/bin/php
else
    APP_PHP=php
fi
UPLOAD_IN_USE="0"
if DETECTED="$("$APP_PHP" -r 'require_once "/var/www/html/lib/config.php"; echo hasPushCamerasConfigured() ? "1" : "0";' 2>/dev/null)" && [ -n "$DETECTED" ]; then
    UPLOAD_IN_USE="$DETECTED"
else
    echo "⚠️  Warning: push-camera detection failed; upload cluster stays disabled" >&2
fi

# Configure and start ProFTPD (dual-stack; MasqueradeAddress + TLS in conf.d)
PROFTPD_PID=""
if [ "$UPLOAD_IN_USE" = "1" ]; then
    if [ -f /usr/local/bin/configure-proftpd.sh ]; then
        # shellcheck source=/dev/null
        source /usr/local/bin/configure-proftpd.sh
        CONFIG_FILE="$CONFIG_FILE" configure_and_start_proftpd || true
    elif [ -f /var/www/html/scripts/configure-proftpd.sh ]; then
        # shellcheck source=/dev/null
        source /var/www/html/scripts/configure-proftpd.sh
        CONFIG_FILE="$CONFIG_FILE" configure_and_start_proftpd || true
    else
        echo "⚠️  Warning: configure-proftpd.sh not found - FTP service will not be available"
    fi
else
    echo "✓ Upload cluster skipped: no push camera configured"
fi

sleep 1

# Configure and start rsyslog for sshd dedicated logging (upload cluster only)
if [ "$UPLOAD_IN_USE" = "1" ] && command -v rsyslogd >/dev/null 2>&1; then
    # Ensure rsyslog config directory exists
    mkdir -p /etc/rsyslog.d
    # Create rsyslog config for sshd if it doesn't exist
    if [ ! -f /etc/rsyslog.d/20-sshd.conf ]; then
        cat > /etc/rsyslog.d/20-sshd.conf << 'EOF'
# rsyslog configuration for sshd
# Routes sshd logs (LOCAL0 facility) to dedicated log file
if $programname == 'sshd' or $syslogfacility-text == 'local0' then /var/log/aviationwx/sshd.log
& stop
EOF
    fi
    # Ensure log directory exists for sshd logs (should already exist from earlier init)
    mkdir -p /var/log/aviationwx
    touch /var/log/aviationwx/sshd.log
    chown root:root /var/log/aviationwx/sshd.log
    chmod 644 /var/log/aviationwx/sshd.log
    # Start rsyslog in background (non-blocking)
    echo "Starting rsyslog for sshd logging..."
    rsyslogd -n &
    sleep 1
    if pgrep -x rsyslogd > /dev/null; then
        echo "✓ rsyslog started for sshd logging"
    else
        echo "⚠️  Warning: rsyslog failed to start, sshd will log to auth.log"
    fi
fi

# Set sshd Port to network_ports.sftp (container SFTP listener)
if [ -f /etc/ssh/sshd_config ]; then
    if grep -qE '^Port[[:space:]]' /etc/ssh/sshd_config; then
        sed -i "s/^Port .*/Port ${SFTP_PORT}/" /etc/ssh/sshd_config
    elif grep -qE '^#Port[[:space:]]' /etc/ssh/sshd_config; then
        sed -i "s/^#Port .*/Port ${SFTP_PORT}/" /etc/ssh/sshd_config
    else
        sed -i "/^Match /i Port ${SFTP_PORT}" /etc/ssh/sshd_config
    fi
    echo "✓ sshd Port=${SFTP_PORT}"
else
    echo "⚠️  Warning: /etc/ssh/sshd_config not found - SFTP port not applied"
fi

# Start sshd when a push camera is configured and SFTP uploads are enabled
SFTP_UPLOAD_ENABLED="$("$APP_PHP" -r 'require_once "/var/www/html/lib/config.php"; echo getUploadCapabilities()["sftp"] ? "1" : "0";' 2>/dev/null || echo 0)"
UPLOAD_IPV4_ENABLED="$("$APP_PHP" -r 'require_once "/var/www/html/lib/config.php"; echo getUploadCapabilities()["ipv4"] ? "1" : "0";' 2>/dev/null || echo 0)"
UPLOAD_IPV6_ENABLED="$("$APP_PHP" -r 'require_once "/var/www/html/lib/config.php"; echo getUploadCapabilities()["ipv6"] ? "1" : "0";' 2>/dev/null || echo 0)"

if [ -f /etc/ssh/sshd_config ] && { [ "$UPLOAD_IPV4_ENABLED" = "1" ] || [ "$UPLOAD_IPV6_ENABLED" = "1" ]; }; then
    sed -i '/^ListenAddress[[:space:]]/d' /etc/ssh/sshd_config
    # Insert before Match (Match extends to EOF; appending ListenAddress breaks sshd).
    if [ "$UPLOAD_IPV6_ENABLED" = "1" ]; then
        sed -i "/^Match /i ListenAddress ::" /etc/ssh/sshd_config
    fi
    if [ "$UPLOAD_IPV4_ENABLED" = "1" ]; then
        sed -i "/^Match /i ListenAddress 0.0.0.0" /etc/ssh/sshd_config
    fi
fi

if [ "$UPLOAD_IN_USE" = "1" ] && [ "$SFTP_UPLOAD_ENABLED" = "1" ] && { [ "$UPLOAD_IPV4_ENABLED" = "1" ] || [ "$UPLOAD_IPV6_ENABLED" = "1" ]; }; then
    echo "Starting sshd..."
    service ssh start || {
        echo "Error: sshd failed to start"
        exit 1
    }
elif [ "$UPLOAD_IN_USE" = "0" ]; then
    echo "sshd skipped: no push camera configured"
elif [ "$SFTP_UPLOAD_ENABLED" = "1" ]; then
    echo "SFTP uploads disabled via upload_capabilities (no address families enabled)"
else
    echo "SFTP uploads disabled via upload_capabilities.sftp"
fi

# Verify ProFTPD is running (non-fatal - web service is more critical)
if [ -n "${PROFTPD_PID:-}" ]; then
    if ! kill -0 "$PROFTPD_PID" 2>/dev/null; then
        echo "⚠️  Warning: ProFTPD is not running (non-fatal)"
        PROFTPD_PID=""
    fi
fi

if [ "$UPLOAD_IN_USE" = "1" ] && [ "$SFTP_UPLOAD_ENABLED" = "1" ] && { [ "$UPLOAD_IPV4_ENABLED" = "1" ] || [ "$UPLOAD_IPV6_ENABLED" = "1" ]; }; then
    if ! pgrep -x sshd > /dev/null; then
        echo "Error: sshd is not running"
        exit 1
    fi
fi

# Verify ports are listening (give services a moment to bind)
if [ "$UPLOAD_IN_USE" = "1" ]; then
    sleep 2
    if ! netstat -tuln 2>/dev/null | grep -qE ":${FTP_CONTROL_PORT}|:${SFTP_PORT}"; then
        echo "Warning: FTP/SFTP ports may not be listening yet (expect ${FTP_CONTROL_PORT}, ${SFTP_PORT})"
    fi
fi

echo "All services started successfully"

# Sync FTP/SFTP/FTPS configuration before upload probes (probe accounts live in /etc).
# Runs in background so Apache startup is not blocked; upload-probe-runner waits for completion.
if [ "$UPLOAD_IN_USE" = "1" ]; then
    echo "Syncing FTP/SFTP/FTPS configuration (background)..."
    : > /tmp/sync-push-config.log || echo "Warning: could not truncate /tmp/sync-push-config.log"
    (cd /var/www/html && timeout 30 /usr/local/bin/php scripts/sync-push-config.php >> /tmp/sync-push-config.log 2>&1 && \
        echo "✓ FTP/SFTP/FTPS configuration synced successfully" >> /tmp/sync-push-config.log || \
        echo "⚠️  Warning: FTP/SFTP/FTPS configuration sync failed or timed out (check /tmp/sync-push-config.log)" >> /tmp/sync-push-config.log) &
    SYNC_PID=$!

    # Start upload probe runner (30s) in background
    echo "Starting upload health probe runner..."
    /usr/local/libexec/aviationwx/upload-probe-runner.sh &
    PROBE_RUNNER_PID=$!
fi

echo "Starting service watchdog..."
UPLOAD_IN_USE="$UPLOAD_IN_USE" /usr/local/bin/service-watchdog.sh &
WATCHDOG_PID=$!

# Trap signals to clean up background monitors on exit
trap "kill $PROBE_RUNNER_PID $WATCHDOG_PID 2>/dev/null || true" EXIT

# Write fail2ban jail and sshd-sftp filter for the configured FTP/SFTP ports
if [ "$UPLOAD_IN_USE" = "1" ]; then
echo "Configuring fail2ban ports..."
FTP_FAIL2BAN_PORTS="${FTP_CONTROL_PORT}"
if [ "$FTP_CONTROL_PORT" -ne "$FTPS_EXPLICIT_TLS_PORT" ]; then
    FTP_FAIL2BAN_PORTS="${FTP_CONTROL_PORT},${FTPS_EXPLICIT_TLS_PORT}"
fi
cat > /etc/fail2ban/jail.d/aviationwx.conf << EOF
# Fail2ban jail for AviationWX camera uploads (ports from config.network_ports at container start)

[DEFAULT]
bantime = 3600
findtime = 3600
maxretry = 10
backend = auto
destemail = root@localhost
sendername = Fail2Ban
action = %(action_)s

[proftpd]
enabled = true
port = ${FTP_FAIL2BAN_PORTS}
filter = proftpd
logpath = /var/log/proftpd.log
maxretry = 10
findtime = 3600
bantime = 3600
action = iptables-multiport[name=PROFTPD, port="${FTP_FAIL2BAN_PORTS}", protocol=tcp]

[sshd-sftp]
enabled = true
port = ${SFTP_PORT}
filter = sshd-sftp
logpath = /var/log/auth.log
maxretry = 10
findtime = 3600
bantime = 3600
action = iptables-multiport[name=SSHD-SFTP, port="${SFTP_PORT}", protocol=tcp]
EOF
cat > /etc/fail2ban/filter.d/sshd-sftp.conf << EOF
# Fail2ban filter for sshd SFTP (jail listens on config.network_ports.sftp = ${SFTP_PORT}).
# auth.log "port N" is the client ephemeral port, not the server listen port; match any digits.

[Definition]
failregex = ^.*Failed password for .* from <HOST> port [0-9]+.*$
            ^.*Invalid user .* from <HOST> port [0-9]+.*$
            ^.*Connection closed by authenticating user .* <HOST> port [0-9]+.*$
            ^.*Connection reset by authenticating user .* <HOST> port [0-9]+.*$

ignoreregex =
EOF
echo "✓ fail2ban: proftpd ports=${FTP_FAIL2BAN_PORTS} sshd-sftp port=${SFTP_PORT}"

# Start fail2ban
echo "Starting fail2ban..."
# Ensure log files exist
touch /var/log/proftpd.log /var/log/auth.log
chmod 644 /var/log/proftpd.log /var/log/auth.log

# Start fail2ban server in background
# Use systemd service if available, otherwise start directly
if command -v systemctl >/dev/null 2>&1 && systemctl is-system-running >/dev/null 2>&1; then
    systemctl start fail2ban || fail2ban-server -x &
else
    # Start fail2ban server directly in background
    fail2ban-server -x &
fi
FAIL2BAN_PID=$!

# Wait a moment for fail2ban to start
sleep 3

# Verify fail2ban is running
if pgrep -x fail2ban-server > /dev/null || pgrep -f "fail2ban-server" > /dev/null; then
    echo "✓ fail2ban started successfully"
    # Wait a bit more for jails to initialize
    sleep 2
    # Show active jails
    fail2ban-client status 2>/dev/null | grep -A 10 "Jail list" || echo "  (jails initializing...)"
else
    echo "⚠️  Warning: fail2ban may not have started properly"
    echo "This is non-fatal - services will continue without fail2ban protection"
fi

# Trap signals to clean up fail2ban on exit
trap "kill $WATCHDOG_PID $FAIL2BAN_PID 2>/dev/null || true" EXIT
fi

# Configure where Apache binds, from APACHE_LISTEN_ADDR (addr:port form).
#
# Unset (the default): listen on all interfaces, port 80. This reproduces the
# image's built-in config (Listen 80 + <VirtualHost *:80>) and is what bridge
# networking and the published port mapping expect.
#
# Set it when something else owns the front door: a reverse proxy on the host,
# host networking, or a non-80 publish. Example for a loopback-only backend
# behind a proxy: APACHE_LISTEN_ADDR=127.0.0.1:8080. A bare port (APACHE_LISTEN_ADDR=8080)
# listens on all interfaces at that port.
#
# APP_ENV no longer influences the bind; it only sets the app's environment.
APACHE_LISTEN_ADDR="${APACHE_LISTEN_ADDR:-}"
if [ -z "${APACHE_LISTEN_ADDR}" ]; then
    LISTEN_PORT="80"
    LISTEN_LINE="Listen 80"
    VHOST_LINE="<VirtualHost *:80>"
else
    # Validate the raw value before parsing: it lands in sed replacements
    # (| is the delimiter, & and \ are special there) and in Apache config
    # lines, so a stray metacharacter must fail here with a clear message
    # instead of corrupting a command further down. Allowed: a bare port,
    # or an IPv4 address, hostname, IPv6 in brackets, or * followed by :port.
    APACHE_LISTEN_ADDR_RE='^([0-9]+|\[[0-9A-Fa-f:]+\]|[*A-Za-z0-9._-]+):[0-9]+$|^[0-9]+$'
    if [[ ! "${APACHE_LISTEN_ADDR}" =~ ${APACHE_LISTEN_ADDR_RE} ]]; then
        echo "ERROR: APACHE_LISTEN_ADDR='${APACHE_LISTEN_ADDR}' is not a valid bare port or addr:port (IPv4, hostname, [IPv6], or * allowed)" >&2
        exit 1
    fi
    case "${APACHE_LISTEN_ADDR}" in
        *:*)
            # Split on the last colon so IPv6 forms like [::]:8080 parse.
            LISTEN_HOST="${APACHE_LISTEN_ADDR%:*}"
            LISTEN_PORT="${APACHE_LISTEN_ADDR##*:}"
            ;;
        *)
            # Bare port: listen on all interfaces at that port.
            LISTEN_HOST="*"
            LISTEN_PORT="${APACHE_LISTEN_ADDR}"
            ;;
    esac
    case "${LISTEN_PORT}" in
        ''|*[!0-9]*)
            echo "ERROR: APACHE_LISTEN_ADDR='${APACHE_LISTEN_ADDR}' is not a valid addr:port (or port) value" >&2
            exit 1
            ;;
    esac
    if [ -z "${LISTEN_HOST}" ]; then
        echo "ERROR: APACHE_LISTEN_ADDR='${APACHE_LISTEN_ADDR}' has no address before the port" >&2
        exit 1
    fi
    LISTEN_LINE="Listen ${APACHE_LISTEN_ADDR}"
    # Bare ports listen on all interfaces, so the vhost needs the *:port form
    # ("<VirtualHost 9090>" would parse 9090 as an address and fail configtest).
    VHOST_LINE="<VirtualHost ${LISTEN_HOST}:${LISTEN_PORT}>"
fi

PORTS_CONF="/etc/apache2/ports.conf"
DEFAULT_VHOST="/etc/apache2/sites-available/000-default.conf"

# Point the first Listen directive at the chosen address (or add one).
if grep -q "^Listen " "${PORTS_CONF}" 2>/dev/null; then
    sed -i "0,/^Listen /s|^Listen .*|${LISTEN_LINE}|" "${PORTS_CONF}"
else
    echo "${LISTEN_LINE}" >> "${PORTS_CONF}"
fi

# Point the default VirtualHost at the same address so the vhost matches.
if grep -q "<VirtualHost " "${DEFAULT_VHOST}" 2>/dev/null; then
    sed -i "0,/<VirtualHost /s|<VirtualHost [^>]*>|${VHOST_LINE}|" "${DEFAULT_VHOST}"
fi

# Record the effective HTTP port so the health checks (image HEALTHCHECK and
# compose overrides) probe the right port when the knob is not 80.
echo "${LISTEN_PORT}" > /var/run/aviationwx-http-port

# Validate configuration
if apache2ctl configtest > /dev/null 2>&1; then
    echo "✓ Apache configured (${LISTEN_LINE})"
else
    echo "⚠️  Warning: Apache configuration test failed, but continuing..."
    apache2ctl configtest 2>&1 | head -5 || true
fi

# Execute Apache entrypoint (starts Apache in foreground)
# Use docker-php-entrypoint if available, otherwise call apache2-foreground directly
if command -v docker-php-entrypoint >/dev/null 2>&1; then
    exec docker-php-entrypoint apache2-foreground
else
    exec apache2-foreground
fi

