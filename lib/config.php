<?php
// Prevent double inclusion
if (defined('AVIATIONWX_CONFIG_LOADED')) {
    return;
}
define('AVIATIONWX_CONFIG_LOADED', true);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/operator.php';
require_once __DIR__ . '/airport-identifiers.php';
require_once __DIR__ . '/airport-ourairports.php';
require_once __DIR__ . '/config-runway.php';
require_once __DIR__ . '/country-resolution.php';
require_once __DIR__ . '/aviation-region-links.php';
require_once __DIR__ . '/webcam-schema.php';

/**
 * Shared Configuration Utilities
 * Provides centralized config loading, caching, and validation
 */

/**
 * Detect duplicate keys in raw JSON content
 * 
 * PHP's json_decode silently uses the last value for duplicate keys, which can
 * lead to subtle configuration bugs (e.g., two "weather_source" keys in an airport
 * where the second overwrites the first).
 * 
 * This function parses the raw JSON to detect such duplicates.
 * 
 * @param string $jsonContent Raw JSON string to check
 * @return array Array of duplicate key paths found (e.g., ["airports.kspb.weather_source"])
 */
function detectDuplicateJsonKeys(string $jsonContent): array {
    $duplicates = [];
    
    // Use a simple regex-based approach to find potential duplicate keys
    // This won't catch all edge cases but handles the common case of duplicate
    // object keys at the same nesting level
    
    // We'll track keys at each nesting level using a stack approach
    // For simplicity, we look for patterns like "key": appearing multiple times
    // within the same object context
    
    $lines = explode("\n", $jsonContent);
    $keyStack = []; // Track keys at current nesting level
    $pathStack = []; // Track path for error reporting
    $braceDepth = 0;
    $bracketDepth = 0;
    
    foreach ($lines as $lineNum => $line) {
        $trimmed = trim($line);
        
        // Track brace depth
        $openBraces = substr_count($trimmed, '{');
        $closeBraces = substr_count($trimmed, '}');
        $openBrackets = substr_count($trimmed, '[');
        $closeBrackets = substr_count($trimmed, ']');
        
        // When entering a new object, push new key tracker
        for ($i = 0; $i < $openBraces; $i++) {
            $keyStack[] = [];
            $braceDepth++;
        }
        
        // Check for key definitions: "key": 
        if (preg_match('/^\s*"([^"]+)"\s*:/', $trimmed, $matches)) {
            $key = $matches[1];
            
            // Check if this key was already seen at current level
            if (!empty($keyStack)) {
                $currentLevelKeys = &$keyStack[count($keyStack) - 1];
                if (isset($currentLevelKeys[$key])) {
                    // Duplicate found!
                    $path = implode('.', array_merge($pathStack, [$key]));
                    $duplicates[] = [
                        'key' => $key,
                        'path' => $path,
                        'first_line' => $currentLevelKeys[$key],
                        'duplicate_line' => $lineNum + 1
                    ];
                } else {
                    $currentLevelKeys[$key] = $lineNum + 1;
                }
                
                // Update path stack if this opens a new object
                if (strpos($trimmed, '{') !== false) {
                    $pathStack[] = $key;
                }
            }
        }
        
        // When leaving objects, pop key tracker
        for ($i = 0; $i < $closeBraces; $i++) {
            if (!empty($keyStack)) {
                array_pop($keyStack);
            }
            if (!empty($pathStack)) {
                array_pop($pathStack);
            }
            $braceDepth--;
        }
        
        $bracketDepth += $openBrackets - $closeBrackets;
    }
    
    return $duplicates;
}

/**
 * Validate airport ID format
 * 
 * Supports both standard ICAO/FAA codes (3-4 characters) and custom identifiers
 * (3-50 characters with hyphens) for airports without standard codes.
 * 
 * Rules:
 * - Length: 3-50 characters (matches subdomain regex)
 * - Characters: Lowercase alphanumeric + hyphens (filesystem-safe)
 * - Format: Must start and end with alphanumeric (no leading/trailing hyphens)
 * - No consecutive hyphens (prevents "--")
 * - No whitespace or special characters
 * 
 * @param string|null $id Airport ID to validate
 * @return bool True if valid, false otherwise
 */
function validateAirportId(?string $id): bool {
    if ($id === null || empty($id)) {
        return false;
    }
    // Check for whitespace BEFORE trimming (reject IDs with whitespace)
    // This prevents "k spb" from becoming "kspb" after trim
    if (preg_match('/\s/', $id)) {
        return false;
    }
    $normalized = strtolower(trim($id));
    
    // Length check: bounds shared with the Public API and embed lookup
    $length = strlen($normalized);
    if ($length < AIRPORT_ID_MIN_LENGTH || $length > AIRPORT_ID_MAX_LENGTH) {
        return false;
    }
    
    // Must start and end with alphanumeric (no leading/trailing hyphens)
    // Allow lowercase alphanumeric + hyphens (filesystem-safe)
    // No consecutive hyphens (prevents "--")
    return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $normalized) === 1
        && strpos($normalized, '--') === false;
}

/**
 * Check if we're in a production environment
 * 
 * Determines production status by checking:
 * 1. APP_ENV environment variable
 * 2. ENVIRONMENT environment variable
 * 3. HTTP_HOST domain (checks for production TLDs, excludes test/staging)
 * 
 * @return bool True if production, false otherwise
 */
function isProduction(): bool {
    // Check APP_ENV environment variable
    $appEnv = getenv('APP_ENV');
    if ($appEnv === 'production') {
        return true;
    }
    if ($appEnv === 'testing' || $appEnv === 'development' || $appEnv === 'local') {
        return false;
    }
    
    // Check ENVIRONMENT variable
    $env = getenv('ENVIRONMENT');
    if ($env === 'production' || $env === 'prod') {
        return true;
    }
    
    // Check domain - if not localhost/local domain, assume production
    $host = isset($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
    if (!empty($host)) {
        // Production domains
        if (strpos($host, 'aviationwx.org') !== false || 
            strpos($host, '.com') !== false || 
            strpos($host, '.net') !== false ||
            strpos($host, '.io') !== false) {
            // But exclude obvious test/staging domains
            if (strpos($host, 'test') === false && 
                strpos($host, 'staging') === false && 
                strpos($host, 'dev') === false &&
                strpos($host, 'localhost') === false &&
                strpos($host, '127.0.0.1') === false) {
                return true;
            }
        }
    }
    
    return false;
}

/**
 * Whether Stripe-backed contributions / sponsorship UX is enabled for this deployment.
 *
 * Master gate for all sponsor OSS code paths. Default false when key absent (fork-safe).
 * Strict boolean check on enabled prevents accidental activation via truthy JSON values.
 *
 * @param array<string, mixed>|null $config Loaded config from loadConfig(); loaded when null
 * @return bool True only when config.contributions.enabled is explicitly true
 */
function isContributionsEnabled(?array $config = null): bool
{
    if ($config === null) {
        $config = loadConfig();
    }
    if ($config === null || !isset($config['config']['contributions'])) {
        return false;
    }
    $block = $config['config']['contributions'];
    if (!is_array($block)) {
        return false;
    }

    return isset($block['enabled']) && $block['enabled'] === true;
}

/**
 * Returns whether the HTTP host is the main site (apex or www), not a feature or airport subdomain.
 *
 * Compares case-insensitively against getBaseDomain() so config casing does not affect routing.
 *
 * @param string $hostWithoutPort Host from HTTP_HOST with port removed
 * @param string $baseDomain Value from getBaseDomain()
 * @return bool True for apex or www only
 */
function isPrimarySiteHost(string $hostWithoutPort, string $baseDomain): bool {
    $host = strtolower($hostWithoutPort);
    $base = strtolower($baseDomain);
    return $host === $base || $host === 'www.' . $base;
}

/**
 * Resolve the airport identifier a request host refers to, or null when the
 * host is not an airport request: the site itself (apex or www alias of
 * base_domain), a host too short to parse, a first label on the non-airport
 * exclusion list, or a local development host outside production.
 *
 * Subdomains of base_domain ({id}.{base_domain}) resolve to the first label,
 * www excepted. Feature subdomains (guides, terms, status, ...) are routed by
 * the caller before this runs; on base_domain a feature label resolves like
 * any other subdomain here. The 3+ part fallback covers host shapes the
 * pattern does not model. The configured base_domain and its www alias are
 * the site itself, never an airport: with a three-label base_domain on a
 * production TLD the local-dev short-circuit below does not run, and without
 * this guard the apex would fall into the fallback and 404.
 *
 * @param string $host Raw HTTP_HOST; case, surrounding whitespace, and a
 * trailing FQDN dot ignored
 * @param string $baseDomain Value from getBaseDomain()
 * @param bool $isProduction Value from isProduction(); local development
 * hosts only skip parsing outside production
 * @return string|null The airport identifier, or null when the host is not
 * an airport request
 */
function resolveAirportIdentifierFromHost(string $host, string $baseDomain, bool $isProduction): ?string {
    $host = strtolower(trim($host));
    // Remove port from host if present
    $hostWithoutPort = preg_replace('/:\d+$/', '', $host);
    // A Host written as a FQDN with a trailing dot (some resolvers and
    // proxies pass it through) must compare the same as the dot-less form.
    // Strip it after the port so "kspb.aviationwx.org.:8080" normalizes too.
    $hostWithoutPort = rtrim($hostWithoutPort, '.');
    
    // In non-production environments, skip subdomain parsing for local development hosts
    // This allows localhost, 127.0.0.1, IP addresses, and other non-DNS hosts to work
    $isLocalDevHost = !$isProduction && (
        $hostWithoutPort === 'localhost' ||
        $hostWithoutPort === '127.0.0.1' ||
        preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $hostWithoutPort) || // Any IPv4
        preg_match('/^\[?[a-f0-9:]+\]?$/', $hostWithoutPort) || // IPv6
        $hostWithoutPort === $baseDomain // Bare domain without subdomain
    );
    
    if ($isLocalDevHost) {
        return null;
    }
    
    // Match subdomain pattern (e.g., kspb.aviationwx.org or 03s.aviationwx.org)
    $pattern = '/^([a-z0-9-]{3,50})\.' . preg_quote($baseDomain, '/') . '$/';
    // www is an nginx-level redirect in production, never an airport id
    if (preg_match($pattern, $hostWithoutPort, $matches) && $matches[1] !== 'www') {
        return $matches[1];
    }
    
    // Fallback: check if host has 3+ parts (handles other TLDs and custom domains)
    $hostParts = explode('.', $hostWithoutPort);
    if (count($hostParts) >= 3) {
        // The configured base_domain (and its www alias) is the site
        // itself, never an airport.
        if (isPrimarySiteHost($hostWithoutPort, $baseDomain)) {
            return null;
        }
        $potentialId = $hostParts[0];
        // Exclude known non-airport subdomains
        if (!in_array($potentialId, ['www', 'status', 'aviationwx', 'guides', 'api', 'terms', 'embed', 'airports', 'discover'])) {
            return $potentialId;
        }
    }
    
    return null;
}

/**
 * In production only, redirect apex/www requests to the canonical feature subdomain (301).
 *
 * Production is determined by isProduction() (APP_ENV, ENVIRONMENT, host heuristics). Deployments
 * typically set APP_ENV=production via production .env or container environment.
 *
 * @param string $subdomainLabel Single DNS label (e.g. airports, guides, terms, embed)
 * @param string $pathAndQuery Path on the target host including query string; must start with / or be empty
 * @param string $hostWithoutPort Host from HTTP_HOST with port removed, lowercased
 * @param string $baseDomain Value from getBaseDomain()
 * @return void Returns when no redirect; otherwise does not return (301 Location and exit)
 */
function redirectProductionApexToCanonicalSubdomain(
    string $subdomainLabel,
    string $pathAndQuery,
    string $hostWithoutPort,
    string $baseDomain
): void {
    if (!isProduction() || !isPrimarySiteHost($hostWithoutPort, $baseDomain)) {
        return;
    }
    if (!preg_match('/^[a-z][a-z0-9-]{0,62}$/', $subdomainLabel)) {
        error_log('redirectProductionApexToCanonicalSubdomain: invalid subdomain label');
        return;
    }
    if ($pathAndQuery === '') {
        $pathAndQuery = '/';
    }
    if ($pathAndQuery[0] !== '/') {
        $pathAndQuery = '/' . $pathAndQuery;
    }
    $url = 'https://' . $subdomainLabel . '.' . strtolower($baseDomain) . $pathAndQuery;
    http_response_code(301);
    header('Location: ' . $url);
    exit;
}

/**
 * Check if application is running in test mode
 * 
 * Test mode is active when:
 * - CONFIG_PATH environment variable points to airports.json.test
 * - APP_ENV is set to 'testing' or 'test'
 * - Running in CI (GITHUB_ACTIONS or CI env var) and using test config
 * 
 * @return bool True if in test mode, false otherwise
 */
function isTestMode(): bool {
    // Check CONFIG_PATH environment variable
    $envConfigPath = getenv('CONFIG_PATH');
    if ($envConfigPath && strpos($envConfigPath, 'airports.json.test') !== false) {
        return true;
    }
    
    // Check APP_ENV
    $appEnv = getenv('APP_ENV');
    if ($appEnv === 'testing' || $appEnv === 'test') {
        return true;
    }
    
    // Check if running in CI
    if (getenv('CI') === 'true' || getenv('GITHUB_ACTIONS') === 'true') {
        // In CI, check if we're using test config
        $envConfigPath = getenv('CONFIG_PATH');
        if ($envConfigPath && strpos($envConfigPath, 'airports.json.test') !== false) {
            return true;
        }
        // Also check if default config path contains test markers
        // In CI, we copy test fixture to config/airports.json, so check content for test markers
        $defaultConfigPath = __DIR__ . '/../config/airports.json';
        if (file_exists($defaultConfigPath)) {
            // Use @ to suppress errors for non-critical file operations
            // We handle failures explicitly with null checks below
            $configContent = @file_get_contents($defaultConfigPath);
            if ($configContent && (
                strpos($configContent, '"test_api_key_') !== false ||
                strpos($configContent, 'example.com') !== false
            )) {
                return true;
            }
        }
    }
    
    return false;
}

/**
 * Check if external services should be mocked
 * 
 * Mock mode is designed for development without real API keys.
 * When active:
 * - Weather API calls return simulated data (via lib/test-mocks.php)
 * - Webcam fetches return placeholder images (via lib/mock-webcam.php)
 * - All features remain functional for UI development
 * 
 * Mock mode activates when:
 * - LOCAL_DEV_MOCK=1 environment variable is set, OR
 * - APP_ENV=testing (always mocks in test mode), OR
 * - Config contains test API keys (prefixed with test_ or demo_), OR
 * - Webcam URLs point to example.com
 * 
 * ## Usage
 * Developers without real API keys can start with mock mode:
 * ```bash
 * make config-example  # Create config from the example, fresh bridge api_key
 * make dev  # Mock mode auto-activates from the example's test keys
 * ```
 * 
 * ## Related Files
 * - lib/test-mocks.php: HTTP response mocking for weather APIs
 * - lib/mock-webcam.php: Placeholder webcam image generation
 * - tests/mock-weather-responses.php: Weather API mock responses
 * 
 * @return bool True if external services should be mocked
 */
function shouldMockExternalServices(): bool {
    // Always mock in test mode
    if (isTestMode()) {
        return true;
    }
    
    // Explicit mock mode via environment variable
    $mockEnv = getenv('LOCAL_DEV_MOCK');
    if ($mockEnv === '1' || $mockEnv === 'true') {
        return true;
    }
    if ($mockEnv === '0' || $mockEnv === 'false') {
        return false;
    }
    
    // Auto-detect: check if config contains test markers
    // Use loadConfigRaw to avoid circular dependency with loadConfig()
    $configFile = getConfigFilePath();
    if ($configFile && file_exists($configFile)) {
        $content = @file_get_contents($configFile);
        if ($content) {
            // Check for test API keys
            if (preg_match('/"api_key"\s*:\s*"(test_|demo_)/', $content)) {
                return true;
            }
            // Check for example.com webcam URLs
            if (strpos($content, 'example.com') !== false) {
                return true;
            }
        }
    }
    
    return false;
}

/**
 * Resolve the airports.json path used by loadConfig(), getConfigFilePath(), and status checks.
 *
 * One ordered list of candidates so every caller uses the same file for parse, SHA, and mtime.
 * When multiple candidates exist, the first match in the list below is returned.
 *
 * Order:
 * 1. CONFIG_PATH when set and points at an existing regular file
 * 2. /var/www/html/secrets/airports.json (in-container mount)
 * 3. Repository default config/airports.json
 * 4. Non-production only: AIRPORTS_CONFIG_DIR/airports.json (local dev override)
 * 5. /var/www/html/airports.json (host mount last resort)
 *
 * @return string|null Path to an existing regular file, or null if none match
 */
function resolveAirportsConfigFilePath(): ?string {
    $envConfigPath = getenv('CONFIG_PATH');
    if (is_string($envConfigPath) && $envConfigPath !== '' && file_exists($envConfigPath) && is_file($envConfigPath)) {
        return $envConfigPath;
    }

    $dockerSecrets = '/var/www/html/secrets/airports.json';
    if (file_exists($dockerSecrets) && is_file($dockerSecrets)) {
        return $dockerSecrets;
    }

    $defaultPath = __DIR__ . '/../config/airports.json';
    if (file_exists($defaultPath) && is_file($defaultPath)) {
        return $defaultPath;
    }

    if (!isProduction()) {
        // Local dev convenience: AIRPORTS_CONFIG_DIR names a directory that
        // holds airports.json, kept outside the repo. An explicit override
        // for any environment is CONFIG_PATH above.
        $configDir = getenv('AIRPORTS_CONFIG_DIR');
        if (is_string($configDir) && $configDir !== '') {
            $override = rtrim($configDir, '/') . '/airports.json';
            if (file_exists($override) && is_file($override)) {
                return $override;
            }
        }
    }

    $hostMount = '/var/www/html/airports.json';
    if (file_exists($hostMount) && is_file($hostMount)) {
        return $hostMount;
    }

    return null;
}

/**
 * Get the resolved airports.json path without loading or parsing it.
 *
 * {@see resolveAirportsConfigFilePath()}
 *
 * @return string|null Path to an existing regular file, or null if none match
 */
function getConfigFilePath(): ?string {
    return resolveAirportsConfigFilePath();
}

/**
 * Get global configuration value with fallback to default
 * @param string $key Configuration key
 * @param mixed $default Default value if not set
 * @return mixed Configuration value or default
 */
function getGlobalConfig(string $key, mixed $default = null): mixed {
    $config = loadConfig();
    if ($config === null) {
        return $default;
    }
    
    if (isset($config['config']) && is_array($config['config']) && isset($config['config'][$key])) {
        return $config['config'][$key];
    }
    
    return $default;
}

/**
 * Normalize global cache file max size to a whole MiB value (1--100).
 *
 * @param mixed $raw Value from config (typically int)
 * @return int Megabytes clamped to 1--100
 */
function normalizeCacheFileMaxSizeMb(mixed $raw): int
{
    if (!is_numeric($raw)) {
        return 25;
    }
    $mb = (int) $raw;
    if ($mb < 1) {
        return 1;
    }
    if ($mb > 100) {
        return 100;
    }

    return $mb;
}

/**
 * Effective global cache file max in MiB from a loaded airports.json root array (for validation).
 *
 * @param array<string, mixed> $rootConfig Full config with optional `config` section
 * @return int Megabytes 1--100
 */
function getCacheFileMaxSizeMbFromRootConfig(array $rootConfig): int
{
    $raw = $rootConfig['config']['cache_file_max_size_mb'] ?? 25;

    return normalizeCacheFileMaxSizeMb($raw);
}

/**
 * Max file size in bytes for webcam pipeline loading, HTTP/MJPEG pull downloads, and partner logo fetches.
 *
 * Reads `config.cache_file_max_size_mb` (1--100 MB). When the key is missing or unusable, uses
 * {@see CACHE_FILE_MAX_SIZE} so behavior matches the compiled default without requiring config.
 *
 * @return int Positive byte limit
 */
function getCacheFileMaxSizeBytes(): int
{
    $raw = getGlobalConfig('cache_file_max_size_mb', 25);
    if (!is_numeric($raw)) {
        return CACHE_FILE_MAX_SIZE;
    }

    return normalizeCacheFileMaxSizeMb($raw) * 1024 * 1024;
}

/**
 * Get default timezone from global config
 * @return string Timezone identifier (default: UTC)
 */
function getDefaultTimezone(): string {
    return getGlobalConfig('default_timezone', 'UTC');
}

/**
 * Get base domain from global config
 * @return string Base domain (default: aviationwx.org)
 */
function getBaseDomain(): string {
    return getGlobalConfig('base_domain', 'aviationwx.org');
}

/**
 * Determine the request protocol (https or http).
 *
 * X-Forwarded-Proto is set by nginx for proxied requests; the HTTPS server
 * variable covers direct and local requests. Falls back to http when neither
 * indicates TLS.
 *
 * @return string 'https' or 'http'
 */
function getRequestProtocol(): string {
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        return strtolower(trim($_SERVER['HTTP_X_FORWARDED_PROTO'])) === 'https' ? 'https' : 'http';
    }
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return 'https';
    }
    return 'http';
}

/**
 * Get public IPv4 address from global config
 * 
 * Used for FTP passive mode (MasqueradeAddress) and other services that need
 * to advertise the server's public IP address.
 * 
 * @return string|null Public IPv4 address, or null if not configured
 */
function getPublicIP(): ?string {
    $ip = getGlobalConfig('public_ip');
    if ($ip === null || !is_string($ip)) {
        return null;
    }
    // Validate IPv4 format
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return null;
    }
    return $ip;
}

/**
 * Get public IPv6 address from global config
 * 
 * @return string|null Public IPv6 address, or null if not configured
 */
function getPublicIPv6(): ?string {
    $ip = getGlobalConfig('public_ipv6');
    if ($ip === null || !is_string($ip)) {
        return null;
    }
    // Validate IPv6 format
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return null;
    }
    return $ip;
}

/**
 * Get upload hostname from global config
 * 
 * Used for FTP/SFTP upload services. Falls back to "upload.{base_domain}"
 * if not explicitly configured.
 * 
 * @return string Upload hostname (e.g., "upload.aviationwx.org")
 */
function getUploadHostname(): string {
    $hostname = getGlobalConfig('upload_hostname');
    if ($hostname !== null && is_string($hostname) && !empty($hostname)) {
        return $hostname;
    }
    // Default to upload.{base_domain}
    return 'upload.' . getBaseDomain();
}

/**
 * SFTP listener port from config.network_ports.sftp (container sshd).
 *
 * @return int TCP port (default 2222)
 */
function getSftpPort(): int {
    $networkPorts = getGlobalConfig('network_ports');
    if (is_array($networkPorts) && isset($networkPorts['sftp']) && is_int($networkPorts['sftp'])) {
        return $networkPorts['sftp'];
    }

    return 2222;
}

/**
 * Stale threshold for upload probe heartbeat (watchdog): 2x interval plus grace.
 */
function getUploadHealthProbeStaleSeconds(?int $intervalSec = null): int
{
    $interval = $intervalSec ?? UPLOAD_HEALTH_PROBE_INTERVAL_DEFAULT_SEC;
    $interval = max(
        UPLOAD_HEALTH_PROBE_INTERVAL_MIN_SEC,
        min(UPLOAD_HEALTH_PROBE_INTERVAL_MAX_SEC, $interval)
    );

    return ($interval * 2) + UPLOAD_HEALTH_PROBE_STALE_GRACE_SEC;
}

/**
 * Host used for FTPS/SFTP probe connections (may differ from upload_hostname for NAT/hairpin).
 */
function getUploadHealthProbeConnectHost(): string
{
    $raw = getGlobalConfig('upload_health_probe');
    if (is_array($raw) && isset($raw['probe_connect_host'])) {
        $host = $raw['probe_connect_host'];
        if (is_string($host) && $host !== '') {
            return $host;
        }
    }

    return getUploadHostname();
}

/**
 * Whether a single webcam definition is a push camera (uploads via FTP/SFTP).
 *
 * Shared by the webcam workers and the config-level scans that classify a
 * camera. A few script-level call sites still inline the same check and should
 * migrate here over time.
 *
 * @param mixed $cam Webcam definition
 * @return bool True when the camera pushes via FTP/SFTP
 */
function isPushCameraConfig($cam): bool
{
    if (!is_array($cam)) {
        return false;
    }

    return ($cam['type'] ?? null) === 'push' || isset($cam['push_config']);
}

/**
 * Whether any configured webcam is a push camera (uploads via FTP/SFTP).
 *
 * Used to gate the upload cluster so a pull-only site never opens upload
 * doors.
 *
 * @param array<string, mixed>|null $config Loaded config; loaded when null
 * @return bool True when at least one configured camera is a push camera
 */
function hasPushCamerasConfigured(?array $config = null): bool
{
    $config = $config ?? loadConfig();

    foreach ($config['airports'] ?? [] as $airport) {
        if (!is_array($airport)) {
            continue;
        }
        foreach ($airport['webcams'] ?? [] as $cam) {
            if (isPushCameraConfig($cam)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Collect usernames from all push webcam push_config entries (lowercase keys).
 *
 * @return array<string, true>
 */
function getPushWebcamUsernameIndex(?array $config = null): array
{
    $config = $config ?? loadConfig();
    $index = [];
    foreach ($config['airports'] ?? [] as $airport) {
        if (!isset($airport['webcams']) || !is_array($airport['webcams'])) {
            continue;
        }
        foreach ($airport['webcams'] as $cam) {
            if (!is_array($cam)) {
                continue;
            }
            $isPush = isPushCameraConfig($cam);
            if (!$isPush || !isset($cam['push_config']['username'])) {
                continue;
            }
            $user = $cam['push_config']['username'];
            if (is_string($user) && $user !== '') {
                $index[strtolower($user)] = true;
            }
        }
    }

    return $index;
}

/**
 * Upload health probe settings for FTPS/SFTP functional checks (production watchdog).
 *
 * When disabled or not production, probe writes a skipped heartbeat and watchdog does not
 * restart daemons based on probe results. Credentials live in config.upload_health_probe only.
 *
 * @return array{
 *   enabled: bool,
 *   interval_sec: int,
 *   stale_sec: int,
 *   connect_host: string,
 *   upload_hostname: string,
 *   ftp_port: int,
 *   sftp_port: int,
 *   ftps: ?array{username: string, password: string},
 *   sftp: ?array{username: string, password: string}
 * }
 */
function getUploadHealthProbeSettings(): array {
    $networkPorts = getGlobalConfig('network_ports');
    $ftpPort = 2121;
    $sftpPort = 2222;
    if (is_array($networkPorts)) {
        if (isset($networkPorts['ftp_control']) && is_int($networkPorts['ftp_control'])) {
            $ftpPort = $networkPorts['ftp_control'];
        }
        if (isset($networkPorts['sftp']) && is_int($networkPorts['sftp'])) {
            $sftpPort = $networkPorts['sftp'];
        }
    }

    $interval = UPLOAD_HEALTH_PROBE_INTERVAL_DEFAULT_SEC;
    $defaults = [
        'enabled' => false,
        'interval_sec' => $interval,
        'stale_sec' => getUploadHealthProbeStaleSeconds($interval),
        'connect_host' => getUploadHostname(),
        'upload_hostname' => getUploadHostname(),
        'ftp_port' => $ftpPort,
        'sftp_port' => $sftpPort,
        'ftps' => null,
        'sftp' => null,
    ];

    if (!isProduction()) {
        return $defaults;
    }

    $raw = getGlobalConfig('upload_health_probe');
    if (!is_array($raw) || ($raw['enabled'] ?? false) !== true) {
        return $defaults;
    }

    $interval = isset($raw['interval_sec']) && is_int($raw['interval_sec'])
        ? max(UPLOAD_HEALTH_PROBE_INTERVAL_MIN_SEC, min(UPLOAD_HEALTH_PROBE_INTERVAL_MAX_SEC, $raw['interval_sec']))
        : UPLOAD_HEALTH_PROBE_INTERVAL_DEFAULT_SEC;

    $ftps = null;
    if (isset($raw['ftps']) && is_array($raw['ftps'])) {
        $user = $raw['ftps']['username'] ?? null;
        $pass = $raw['ftps']['password'] ?? null;
        if (is_string($user) && $user !== '' && is_string($pass) && $pass !== '') {
            $ftps = ['username' => $user, 'password' => $pass];
        }
    }

    $sftp = null;
    if (isset($raw['sftp']) && is_array($raw['sftp'])) {
        $user = $raw['sftp']['username'] ?? null;
        $pass = $raw['sftp']['password'] ?? null;
        if (is_string($user) && $user !== '' && is_string($pass) && $pass !== '') {
            $sftp = ['username' => $user, 'password' => $pass];
        }
    }

    if ($ftps === null && $sftp === null) {
        return $defaults;
    }

    return [
        'enabled' => true,
        'interval_sec' => $interval,
        'stale_sec' => getUploadHealthProbeStaleSeconds($interval),
        'connect_host' => getUploadHealthProbeConnectHost(),
        'upload_hostname' => getUploadHostname(),
        'ftp_port' => $ftpPort,
        'sftp_port' => $sftpPort,
        'ftps' => $ftps,
        'sftp' => $sftp,
    ];
}

/**
 * Validate config.upload_health_probe structure (global section).
 *
 * @return array<int, string>
 */
function validateUploadHealthProbeConfig(array $config): array
{
    require_once __DIR__ . '/push-webcam-validator.php';

    $errors = [];
    $cfg = $config['config'] ?? null;
    if (!is_array($cfg) || !isset($cfg['upload_health_probe'])) {
        return $errors;
    }

    $probe = $cfg['upload_health_probe'];
    if (!is_array($probe)) {
        $errors[] = 'config.upload_health_probe must be an object';

        return $errors;
    }

    $allowedProbeKeys = ['enabled', 'interval_sec', 'probe_connect_host', 'ftps', 'sftp'];
    foreach ($probe as $key => $value) {
        if (!in_array($key, $allowedProbeKeys, true)) {
            $errors[] = "config.upload_health_probe has unknown field '{$key}'. Allowed fields: "
                . implode(', ', $allowedProbeKeys);
        }
    }

    if (isset($probe['enabled']) && !is_bool($probe['enabled'])) {
        $errors[] = 'config.upload_health_probe.enabled must be a boolean';
    }

    if (isset($probe['interval_sec'])) {
        if (!is_int($probe['interval_sec'])) {
            $errors[] = 'config.upload_health_probe.interval_sec must be an integer';
        } elseif ($probe['interval_sec'] < UPLOAD_HEALTH_PROBE_INTERVAL_MIN_SEC
            || $probe['interval_sec'] > UPLOAD_HEALTH_PROBE_INTERVAL_MAX_SEC) {
            $errors[] = 'config.upload_health_probe.interval_sec must be between '
                . UPLOAD_HEALTH_PROBE_INTERVAL_MIN_SEC . ' and ' . UPLOAD_HEALTH_PROBE_INTERVAL_MAX_SEC;
        }
    }

    if (isset($probe['probe_connect_host'])) {
        if (!is_string($probe['probe_connect_host'])) {
            $errors[] = 'config.upload_health_probe.probe_connect_host must be a string';
        } elseif ($probe['probe_connect_host'] !== ''
            && !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*[a-zA-Z0-9]$/', $probe['probe_connect_host'])
            && !filter_var($probe['probe_connect_host'], FILTER_VALIDATE_IP)) {
            $errors[] = 'config.upload_health_probe.probe_connect_host must be a valid hostname or IP (or empty to use upload_hostname)';
        }
    }

    $enabled = ($probe['enabled'] ?? false) === true;
    $hasFtps = false;
    $hasSftp = false;

    foreach (['ftps', 'sftp'] as $protocol) {
        if (!isset($probe[$protocol])) {
            continue;
        }
        if (!is_array($probe[$protocol])) {
            $errors[] = "config.upload_health_probe.{$protocol} must be an object";
            continue;
        }

        $block = $probe[$protocol];
        $allowedCredentialKeys = ['username', 'password'];
        foreach ($block as $key => $value) {
            if (!in_array($key, $allowedCredentialKeys, true)) {
                $errors[] = "config.upload_health_probe.{$protocol} has unknown field '{$key}'. Allowed fields: "
                    . implode(', ', $allowedCredentialKeys);
            }
        }

        $contextLabel = "config.upload_health_probe.{$protocol}";
        $username = '';
        $password = '';
        if (isset($block['username'])) {
            if (!is_string($block['username'])) {
                $errors[] = "{$contextLabel}: username must be a string";
            } else {
                $username = $block['username'];
            }
        }
        if (isset($block['password'])) {
            if (!is_string($block['password'])) {
                $errors[] = "{$contextLabel}: password must be a string";
            } else {
                $password = $block['password'];
            }
        }

        $hasUsername = $username !== '';
        $hasPassword = $password !== '';

        if ($hasUsername xor $hasPassword) {
            $errors[] = "{$contextLabel}: username and password must both be set";
        }

        if ($hasUsername) {
            $errors = array_merge($errors, validatePushUploadUsername($username, $contextLabel));
        } elseif ($enabled) {
            $errors[] = "{$contextLabel}: username is required when upload_health_probe.enabled is true";
        }

        if ($hasPassword) {
            $errors = array_merge($errors, validatePushUploadPassword($password, $contextLabel));
        } elseif ($enabled && $hasUsername) {
            $errors[] = "{$contextLabel}: password is required when upload_health_probe.enabled is true";
        }

        if ($hasUsername && $hasPassword) {
            if ($protocol === 'ftps') {
                $hasFtps = true;
            } else {
                $hasSftp = true;
            }
        }
    }

    if ($enabled && !$hasFtps && !$hasSftp) {
        $errors[] = 'config.upload_health_probe: when enabled is true, set valid ftps and/or sftp credentials';
    }

    if ($hasFtps || $hasSftp) {
        $pushUsernames = getPushWebcamUsernameIndex($config);
        foreach (['ftps', 'sftp'] as $protocol) {
            if (!isset($probe[$protocol]['username']) || !is_string($probe[$protocol]['username'])) {
                continue;
            }
            $user = $probe[$protocol]['username'];
            if ($user !== '' && isset($pushUsernames[strtolower($user)])) {
                $errors[] = "config.upload_health_probe.{$protocol}.username must not match a push camera username ('{$user}')";
            }
        }
    }

    return $errors;
}

/**
 * Max mtime age in seconds before non-allowlisted push FTP/SFTP inbox files are deleted.
 *
 * Uses `config.cleanup_push_upload_debris_max_age_seconds` when it is an integer
 * (clamped to min/max). Otherwise {@see CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS}.
 * Used by `scripts/cleanup-push-upload-debris.php` (hourly) and `scripts/cleanup-cache.php` (daily).
 *
 * @return int Effective threshold in seconds
 */
function getCleanupPushUploadDebrisMaxAgeSeconds(): int {
    $raw = getGlobalConfig('cleanup_push_upload_debris_max_age_seconds');
    if ($raw === null || !is_int($raw)) {
        return (int) CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS;
    }

    return min(
        MAX_CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS,
        max(MIN_CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS, $raw)
    );
}

// =============================================================================
// STALENESS THRESHOLD HELPERS (3-Tier Model)
// =============================================================================
// Cascade: airport → global config → built-in default
// METAR and NOTAM: global config → built-in default (no airport override)

/**
 * Get stale warning threshold in seconds
 * Cascade: airport → global config → built-in default
 * 
 * @param array|null $airport Airport config (for airport-level override)
 * @return int Threshold in seconds (enforces minimum)
 */
function getStaleWarningSeconds(?array $airport = null): int {
    // Airport-level override
    if ($airport !== null && isset($airport['stale_warning_seconds'])) {
        return max(MIN_STALE_WARNING_SECONDS, intval($airport['stale_warning_seconds']));
    }
    
    // Global config
    $global = getGlobalConfig('stale_warning_seconds');
    if ($global !== null) {
        return max(MIN_STALE_WARNING_SECONDS, intval($global));
    }
    
    // Built-in default
    return DEFAULT_STALE_WARNING_SECONDS;
}

/**
 * Get stale error threshold in seconds
 * Cascade: airport → global config → built-in default
 * 
 * @param array|null $airport Airport config (for airport-level override)
 * @return int Threshold in seconds (enforces minimum)
 */
function getStaleErrorSeconds(?array $airport = null): int {
    // Airport-level override
    if ($airport !== null && isset($airport['stale_error_seconds'])) {
        return max(MIN_STALE_ERROR_SECONDS, intval($airport['stale_error_seconds']));
    }
    
    // Global config
    $global = getGlobalConfig('stale_error_seconds');
    if ($global !== null) {
        return max(MIN_STALE_ERROR_SECONDS, intval($global));
    }
    
    return DEFAULT_STALE_ERROR_SECONDS;
}

/**
 * Get stale failclosed threshold in seconds
 * This is the "stop showing data" threshold
 * Cascade: airport → global config → built-in default
 * 
 * @param array|null $airport Airport config (for airport-level override)
 * @return int Threshold in seconds (enforces minimum)
 */
function getStaleFailclosedSeconds(?array $airport = null): int {
    // Airport-level override
    if ($airport !== null && isset($airport['stale_failclosed_seconds'])) {
        return max(MIN_STALE_FAILCLOSED_SECONDS, intval($airport['stale_failclosed_seconds']));
    }
    
    // Global config
    $global = getGlobalConfig('stale_failclosed_seconds');
    if ($global !== null) {
        return max(MIN_STALE_FAILCLOSED_SECONDS, intval($global));
    }
    
    return DEFAULT_STALE_FAILCLOSED_SECONDS;
}

/**
 * Effective fail-closed staleness threshold for a webcam, honoring camera ->
 * airport -> global -> default precedence (same as api/webcam.php).
 *
 * @param array|null $webcam Webcam config (camera-level override)
 * @param array|null $airport Airport config (airport-level override)
 * @param array|null $config Already-loaded root config, or null to load it.
 *        api/webcam.php already has $config in scope; pass it to avoid a
 *        redundant loadConfig() (and its file read + SHA) per request.
 * @return int Fail-closed threshold in seconds
 */
function getWebcamStaleFailclosedSeconds(?array $webcam, ?array $airport, ?array $config = null): int {
    $value = null;
    if ($webcam !== null && isset($webcam['stale_failclosed_seconds'])) {
        $value = $webcam['stale_failclosed_seconds'];
    } elseif ($airport !== null && isset($airport['stale_failclosed_seconds'])) {
        $value = $airport['stale_failclosed_seconds'];
    } elseif ($config !== null) {
        $value = $config['config']['stale_failclosed_seconds'] ?? DEFAULT_STALE_FAILCLOSED_SECONDS;
    } else {
        $value = getGlobalConfig('stale_failclosed_seconds') ?? DEFAULT_STALE_FAILCLOSED_SECONDS;
    }
    return max(MIN_STALE_FAILCLOSED_SECONDS, (int)$value);
}

/**
 * Get outage banner threshold in seconds
 * For limited_availability airports: when to show "local data unavailable" banner (default 30 min)
 * For others: uses stale_failclosed_seconds (default 3 hours)
 * Cascade for limited_availability: airport limited_availability_outage_seconds → global → built-in default
 *
 * @param array|null $airport Airport config (for airport-level override)
 * @return int Threshold in seconds (enforces minimum)
 */
function getOutageBannerThresholdSeconds(?array $airport = null): int {
    if ($airport !== null && isAirportLimitedAvailability($airport)) {
        if (isset($airport['limited_availability_outage_seconds'])) {
            return max(MIN_LIMITED_AVAILABILITY_OUTAGE_SECONDS, intval($airport['limited_availability_outage_seconds']));
        }
        $global = getGlobalConfig('limited_availability_outage_seconds');
        if ($global !== null) {
            return max(MIN_LIMITED_AVAILABILITY_OUTAGE_SECONDS, intval($global));
        }
        return DEFAULT_LIMITED_AVAILABILITY_OUTAGE_SECONDS;
    }
    return getStaleFailclosedSeconds($airport);
}

/**
 * Get all staleness thresholds as an array
 * Useful for passing to JavaScript or APIs
 * 
 * @param array|null $airport Airport config (for airport-level override)
 * @return array ['warning_seconds' => int, 'error_seconds' => int, 'failclosed_seconds' => int]
 */
function getStalenessThresholds(?array $airport = null): array {
    return [
        'warning_seconds' => getStaleWarningSeconds($airport),
        'error_seconds' => getStaleErrorSeconds($airport),
        'failclosed_seconds' => getStaleFailclosedSeconds($airport),
    ];
}

/**
 * Get magnetic declination for runway wind diagram (degrees)
 *
 * Safety-critical: Aligns runway wind diagram with magnetic north.
 * Positive = East (magnetic north is East of true north), negative = West.
 * Cascade: airport override → global override → offline WMM → 0.
 * Values clamped to -180..180 (invalid override or computed data must not mislead).
 *
 * @param array|null $airport Airport config (with lat, lon for WMM lookup)
 * @return float Declination in degrees (-180 to 180)
 */
function getMagneticDeclination(?array $airport = null): float
{
    return getMagneticDeclinationWithSource($airport)['declination_deg'];
}

/**
 * Magnetic declination with cascade source label for bridge bootstrap and diagnostics.
 *
 * Cascade: airport override → global override → WMM → 0 (source "none").
 *
 * @param array|null $airport Airport config
 * @return array{declination_deg: float, declination_source: string}
 */
function getMagneticDeclinationWithSource(?array $airport = null): array
{
    $decl = 0.0;
    $source = 'none';

    if ($airport !== null && isset($airport['magnetic_declination']) && is_numeric($airport['magnetic_declination'])) {
        $decl = (float) $airport['magnetic_declination'];
        $source = 'override';
    } elseif (($global = getGlobalConfig('magnetic_declination')) !== null && is_numeric($global)) {
        $decl = (float) $global;
        $source = 'global';
    } elseif ($airport !== null) {
        if (
            isset($airport['lat'], $airport['lon'])
            && is_numeric($airport['lat'])
            && is_numeric($airport['lon'])
        ) {
            $lat = (float) $airport['lat'];
            $lon = (float) $airport['lon'];
            require_once __DIR__ . '/magnetic-declination.php';
            $wmmDecl = fetchMagneticDeclinationFromWmm($lat, $lon);
            if ($wmmDecl !== null) {
                $decl = $wmmDecl;
                $source = 'wmm';
            }
        }
    }

    $decl = max(-180.0, min(180.0, $decl));
    return [
        'declination_deg' => $decl,
        'declination_source' => $source,
    ];
}

/**
 * Get METAR stale warning threshold in seconds (global only)
 * @return int Threshold in seconds
 */
function getMetarStaleWarningSeconds(): int {
    $global = getGlobalConfig('metar_stale_warning_seconds');
    if ($global !== null) {
        return max(MIN_STALE_WARNING_SECONDS, intval($global));
    }
    return DEFAULT_METAR_STALE_WARNING_SECONDS;
}

/**
 * Get METAR stale error threshold in seconds (global only)
 * @return int Threshold in seconds
 */
function getMetarStaleErrorSeconds(): int {
    $global = getGlobalConfig('metar_stale_error_seconds');
    if ($global !== null) {
        return max(MIN_STALE_ERROR_SECONDS, intval($global));
    }
    return DEFAULT_METAR_STALE_ERROR_SECONDS;
}

/**
 * Get METAR stale failclosed threshold in seconds (global only)
 * @return int Threshold in seconds
 */
function getMetarStaleFailclosedSeconds(): int {
    $global = getGlobalConfig('metar_stale_failclosed_seconds');
    if ($global !== null) {
        return max(MIN_STALE_FAILCLOSED_SECONDS, intval($global));
    }
    return DEFAULT_METAR_STALE_FAILCLOSED_SECONDS;
}

/**
 * Get all METAR staleness thresholds as an array (global only)
 * @return array ['warning_seconds' => int, 'error_seconds' => int, 'failclosed_seconds' => int]
 */
function getMetarStalenessThresholds(): array {
    return [
        'warning_seconds' => getMetarStaleWarningSeconds(),
        'error_seconds' => getMetarStaleErrorSeconds(),
        'failclosed_seconds' => getMetarStaleFailclosedSeconds(),
    ];
}

/**
 * Get NOTAM stale warning threshold in seconds (global only)
 * @return int Threshold in seconds
 */
function getNotamStaleWarningSeconds(): int {
    $global = getGlobalConfig('notam_stale_warning_seconds');
    if ($global !== null) {
        return max(MIN_STALE_WARNING_SECONDS, intval($global));
    }
    return DEFAULT_NOTAM_STALE_WARNING_SECONDS;
}

/**
 * Get NOTAM stale error threshold in seconds (global only)
 * @return int Threshold in seconds
 */
function getNotamStaleErrorSeconds(): int {
    $global = getGlobalConfig('notam_stale_error_seconds');
    if ($global !== null) {
        return max(MIN_STALE_ERROR_SECONDS, intval($global));
    }
    return DEFAULT_NOTAM_STALE_ERROR_SECONDS;
}

/**
 * Get NOTAM stale failclosed threshold in seconds (global only)
 * @return int Threshold in seconds
 */
function getNotamStaleFailclosedSeconds(): int {
    $global = getGlobalConfig('notam_stale_failclosed_seconds');
    if ($global !== null) {
        return max(MIN_STALE_FAILCLOSED_SECONDS, intval($global));
    }
    return DEFAULT_NOTAM_STALE_FAILCLOSED_SECONDS;
}

/**
 * Get all NOTAM staleness thresholds as an array (global only)
 * @return array ['warning_seconds' => int, 'error_seconds' => int, 'failclosed_seconds' => int]
 */
function getNotamStalenessThresholds(): array {
    return [
        'warning_seconds' => getNotamStaleWarningSeconds(),
        'error_seconds' => getNotamStaleErrorSeconds(),
        'failclosed_seconds' => getNotamStaleFailclosedSeconds(),
    ];
}

/**
 * Determine staleness tier for a given age
 * 
 * @param int $ageSeconds Age of data in seconds
 * @param array $thresholds ['warning_seconds' => int, 'error_seconds' => int, 'failclosed_seconds' => int]
 * @return string 'fresh' | 'warning' | 'error' | 'failclosed'
 */
function getStaleTier(int $ageSeconds, array $thresholds): string {
    if ($ageSeconds >= $thresholds['failclosed_seconds']) {
        return 'failclosed';
    }
    if ($ageSeconds >= $thresholds['error_seconds']) {
        return 'error';
    }
    if ($ageSeconds >= $thresholds['warning_seconds']) {
        return 'warning';
    }
    return 'fresh';
}

// =============================================================================
// END STALENESS THRESHOLD HELPERS
// =============================================================================

/**
 * Get default webcam refresh interval from global config
 * @return int Default webcam refresh in seconds (default: 60)
 */
function getDefaultWebcamRefresh(): int {
    return (int)getGlobalConfig('webcam_refresh_default', 60);
}

/**
 * Get default weather refresh interval from global config
 * @return int Default weather refresh in seconds (default: 60)
 */
function getDefaultWeatherRefresh(): int {
    return (int)getGlobalConfig('weather_refresh_default', 60);
}

/**
 * Get weather worker pool size from global config
 * @return int Number of concurrent workers (default: 5)
 */
function getWeatherWorkerPoolSize(): int {
    return (int)getGlobalConfig('weather_worker_pool_size', 5);
}

/**
 * Get webcam worker pool size from global config
 * @return int Number of concurrent workers (default: 5)
 */
function getWebcamWorkerPoolSize(): int {
    return (int)getGlobalConfig('webcam_worker_pool_size', 5);
}

/**
 * Get worker timeout from global config
 * @return int Timeout in seconds (default: 90)
 */
function getWorkerTimeout(): int {
    return (int)getGlobalConfig('worker_timeout_seconds', 90);
}

/**
 * Get NOTAM refresh interval from global config
 * @return int Refresh interval in seconds (default: 600 = 10 minutes)
 */
function getNotamRefreshSeconds(): int {
    return (int)getGlobalConfig('notam_refresh_seconds', NOTAM_REFRESH_DEFAULT);
}

/**
 * Get NOTAM cache TTL from global config
 * @return int Cache TTL in seconds (default: 3600 = 1 hour)
 */
function getNotamCacheTtlSeconds(): int {
    return (int)getGlobalConfig('notam_cache_ttl_seconds', 3600);
}

/**
 * Get NOTAM worker pool size from global config
 * @return int Number of concurrent workers (default: 1)
 */
function getNotamWorkerPoolSize(): int {
    return (int)getGlobalConfig('notam_worker_pool_size', 1);
}

/**
 * Station power worker pool size (global config, default 1).
 *
 * @return int Concurrent workers for fetch-station-power.php
 */
function getStationPowerWorkerPoolSize(): int {
    return (int) getGlobalConfig('station_power_worker_pool_size', 1);
}

/**
 * Dashboard poll interval for station power JSON (`/api/station-power.php`).
 * Global default `config.station_power_refresh_seconds`, overridden per airport with `station_power_refresh_seconds`.
 *
 * @param array<string,mixed> $airport Airport config row
 * @return int Seconds between client polls (minimum 60)
 */
function getStationPowerRefreshSeconds(array $airport): int
{
    if (isset($airport['station_power_refresh_seconds'])) {
        $v = (int) $airport['station_power_refresh_seconds'];
        if ($v >= 60) {
            return $v;
        }
    }
    $global = getGlobalConfig('station_power_refresh_seconds', STATION_POWER_DEFAULT_REFRESH_SECONDS);

    return max(60, (int) $global);
}

/**
 * Whether the airport has a supported station_power block (provider + config).
 *
 * @param array<string,mixed> $airport Airport config row
 * @return bool True when a supported provider and config are present
 */
function isAirportStationPowerConfigured(array $airport): bool {
    if (!isset($airport['station_power']) || !is_array($airport['station_power'])) {
        return false;
    }
    $provider = $airport['station_power']['provider'] ?? '';
    if (!is_string($provider) || $provider === '') {
        return false;
    }
    return $provider === 'vrm';
}

/**
 * Whether the station power worker should fetch for this airport.
 *
 * Facility telemetry continues when the airport is in maintenance mode (maintenance is a UI banner only).
 * Disabled airports are skipped.
 *
 * @param array<string,mixed> $airport Airport config row
 * @return bool True when the worker may run fetches for this airport
 */
function shouldFetchStationPowerForAirport(array $airport): bool
{
    if (!isAirportEnabled($airport)) {
        return false;
    }
    return isAirportLimitedAvailability($airport) && isAirportStationPowerConfigured($airport);
}

/**
 * Get NOTAM API client ID from global config
 * @return string Client ID or empty string if not configured
 */
function getNotamApiClientId(): string {
    return (string)getGlobalConfig('notam_api_client_id', '');
}

/**
 * Get NOTAM API client secret from global config
 * @return string Client secret or empty string if not configured
 */
function getNotamApiClientSecret(): string {
    return (string)getGlobalConfig('notam_api_client_secret', '');
}

/**
 * Get NOTAM API base URL from global config
 * @return string Base URL (default: staging URL)
 */
function getNotamApiBaseUrl(): string {
    return (string)getGlobalConfig('notam_api_base_url', 'https://api-staging.cgifederal-aim.com');
}

/**
 * Validate refresh interval
 * 
 * Validates that a refresh interval meets minimum requirements.
 * Refresh intervals must be integers >= minimum (default: 5 seconds).
 * 
 * @param mixed $interval Refresh interval to validate
 * @param int $minimum Minimum allowed interval in seconds (default: 5)
 * @return bool True if valid, false otherwise
 */
function validateRefreshInterval($interval, int $minimum = 5): bool {
    if (!is_int($interval) && !is_numeric($interval)) {
        return false;
    }
    $interval = (int)$interval;
    return $interval >= $minimum;
}

/**
 * Get minimum refresh interval from global config
 * 
 * Returns the minimum allowed refresh interval for any data source.
 * This is a safety limit to prevent excessive update frequency.
 * 
 * @return int Minimum refresh interval in seconds (default: 5)
 */
function getMinimumRefreshInterval(): int {
    return (int)getGlobalConfig('minimum_refresh_seconds', 5);
}

/**
 * Get scheduler config reload interval from global config
 * 
 * Returns how often the scheduler should check for config changes.
 * 
 * @return int Config reload check interval in seconds (default: 60)
 */
function getSchedulerConfigReloadInterval(): int {
    return (int)getGlobalConfig('scheduler_config_reload_seconds', 60);
}

/**
 * Get METAR refresh interval from config
 * 
 * Returns the global METAR refresh interval from config section.
 * METAR data is updated hourly, so this should always be >= 60 seconds.
 * 
 * @param array|null $config Config array (if already loaded, pass to avoid reload)
 * @return int METAR refresh interval in seconds (default: 60, minimum: 60)
 */
function getMetarRefreshInterval(?array $config = null): int {
    if ($config === null) {
        $config = loadConfig();
    }
    
    if ($config === null || !isset($config['config'])) {
        return 60;
    }
    
    $interval = isset($config['config']['metar_refresh_seconds'])
        ? intval($config['config']['metar_refresh_seconds'])
        : 60;
    
    // Enforce minimum of 60 seconds (METAR updates are hourly)
    return max(60, $interval);
}

/**
 * Check if WebP generation is enabled globally
 * 
 * @return bool True if WebP generation enabled, false otherwise
 */
function isWebpGenerationEnabled(): bool {
    return (bool)getGlobalConfig('webcam_generate_webp', false);
}

/**
 * Get list of enabled formats for webcam generation
 * 
 * @param array|null $config Already-loaded configuration, or null to load it
 * @return array Array of enabled format strings: ['jpg', 'webp']
 */
function getEnabledWebcamFormats(?array $config = null): array {
    $formats = ['jpg']; // Always enabled

    $webpEnabled = $config === null
        ? isWebpGenerationEnabled()
        : (bool)($config['config']['webcam_generate_webp'] ?? false);
    if ($webpEnabled) {
        $formats[] = 'webp';
    }
    
    return $formats;
}

/**
 * Get WebP quality setting
 * 
 * Returns configured WebP quality (0-100 scale, higher = better).
 * Can be overridden in airports.json config.webcam_webp_quality
 * 
 * @return int WebP quality value (default: 80)
 */
function getWebcamWebpQuality(): int {
    return (int)getGlobalConfig('webcam_webp_quality', WEBCAM_WEBP_QUALITY);
}

/**
 * Get JPEG quality setting
 * 
 * Returns configured JPEG quality (1-31 scale for ffmpeg, lower = better).
 * Can be overridden in airports.json config.webcam_jpeg_quality
 * 
 * @return int JPEG quality value (default: 2)
 */
function getWebcamJpegQuality(): int {
    return (int)getGlobalConfig('webcam_jpeg_quality', WEBCAM_JPEG_QUALITY);
}

/**
 * Get FAA crop margins for a webcam
 * 
 * Resolves crop margins using the config hierarchy:
 * 1. Per-webcam crop_margins (highest priority)
 * 2. Global faa_crop_margins
 * 3. Built-in defaults
 * 
 * Margins are percentages (0-50) applied to source image edges
 * to exclude timestamps and watermarks before FAA 4:3 cropping.
 * 
 * @param array|null $webcam Webcam configuration array (optional)
 * @return array{top: float, bottom: float, left: float, right: float} Margin percentages
 */
function getFaaCropMargins(?array $webcam = null): array {
    // Built-in defaults
    $defaults = [
        'top' => 7,
        'bottom' => 4,
        'left' => 0,
        'right' => 4,
    ];
    
    // Get global config (overrides built-in defaults)
    $globalMargins = getGlobalConfig('faa_crop_margins', []);
    if (is_array($globalMargins)) {
        $defaults = array_merge($defaults, $globalMargins);
    }
    
    // Get per-webcam config (overrides global)
    if ($webcam !== null && isset($webcam['crop_margins']) && is_array($webcam['crop_margins'])) {
        $defaults = array_merge($defaults, $webcam['crop_margins']);
    }
    
    // Ensure all values are numeric and within valid range
    return [
        'top' => max(0, min(50, (float)($defaults['top'] ?? 0))),
        'bottom' => max(0, min(50, (float)($defaults['bottom'] ?? 0))),
        'left' => max(0, min(50, (float)($defaults['left'] ?? 0))),
        'right' => max(0, min(50, (float)($defaults['right'] ?? 0))),
    ];
}

// =============================================================================
// WEBCAM HISTORY CONFIGURATION
// =============================================================================

/** Default retention period in hours */
const WEBCAM_HISTORY_RETENTION_HOURS_DEFAULT = 24;

/** Default period to show in UI (hours) */
const WEBCAM_HISTORY_DEFAULT_HOURS_DEFAULT = 1;

/** Default period presets for UI */
const WEBCAM_HISTORY_PRESET_HOURS_DEFAULT = [1, 3, 6, 24];

/** Safety multiplier for implicit max frames calculation */
const WEBCAM_HISTORY_FRAME_SAFETY_MULTIPLIER = 2.0;

/**
 * Check if webcam history is enabled for an airport
 * 
 * History is considered enabled when retention > 0 and would result in >= 2 frames.
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param array|null $config Already-loaded configuration, or null to load it
 * @return bool True if webcam history enabled for this airport
 */
function isWebcamHistoryEnabledForAirport(string $airportId, ?array $config = null): bool {
    $retentionHours = getWebcamHistoryRetentionHours($airportId, $config);
    return $retentionHours > 0;
}

/**
 * Get webcam history retention period in hours
 * 
 * Checks airport-specific setting first, falls back to global default.
 * Supports both new time-based config and legacy frame-based config.
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @param array|null $config Already-loaded configuration, or null to load it
 * @return float Retention period in hours
 */
function getWebcamHistoryRetentionHours(string $airportId, ?array $config = null): float {
    $config ??= loadConfig();
    if ($config === null) {
        return WEBCAM_HISTORY_RETENTION_HOURS_DEFAULT;
    }
    
    $airport = $config['airports'][$airportId] ?? [];
    $globalConfig = $config['config'] ?? [];
    
    // New config: webcam_history_retention_hours (takes precedence)
    if (isset($airport['webcam_history_retention_hours'])) {
        return (float)$airport['webcam_history_retention_hours'];
    }
    
    // Check global new config (config.webcam_history_retention_hours)
    if (isset($globalConfig['webcam_history_retention_hours'])) {
        return (float) $globalConfig['webcam_history_retention_hours'];
    }
    
    // Legacy config: webcam_history_max_frames (convert to hours)
    // Assume 60-second refresh for conversion if not specified
    if (isset($airport['webcam_history_max_frames'])) {
        aviationwx_log('warning', 'Deprecated config: webcam_history_max_frames - use webcam_history_retention_hours instead', [
            'airport' => $airportId
        ]);
        $maxFrames = (int)$airport['webcam_history_max_frames'];
        $refreshSeconds = getWebcamRefreshSecondsForAirport($airportId);
        return ($maxFrames * $refreshSeconds) / 3600;
    }
    
    // Check global legacy config (config.webcam_history_max_frames)
    if (isset($globalConfig['webcam_history_max_frames'])) {
        aviationwx_log('warning', 'Deprecated config: webcam_history_max_frames - use webcam_history_retention_hours instead');
        $maxFrames = (int) $globalConfig['webcam_history_max_frames'];
        $refreshSeconds = getWebcamRefreshSecondsForAirport($airportId);
        return ($maxFrames * $refreshSeconds) / 3600;
    }
    
    return WEBCAM_HISTORY_RETENTION_HOURS_DEFAULT;
}

/**
 * Get default period to show in history player UI (hours)
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @return int Default period in hours
 */
function getWebcamHistoryDefaultHours(string $airportId): int {
    $config = loadConfig();
    if ($config === null) {
        return WEBCAM_HISTORY_DEFAULT_HOURS_DEFAULT;
    }
    
    $airport = $config['airports'][$airportId] ?? [];
    $globalConfig = $config['config'] ?? [];
    
    // Airport-specific
    if (isset($airport['webcam_history_default_hours'])) {
        return (int)$airport['webcam_history_default_hours'];
    }
    
    // Global (config.webcam_history_default_hours)
    if (isset($globalConfig['webcam_history_default_hours'])) {
        return (int) $globalConfig['webcam_history_default_hours'];
    }
    
    return WEBCAM_HISTORY_DEFAULT_HOURS_DEFAULT;
}

/**
 * Get preset periods for history player UI (hours)
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @return array Array of preset hours [1, 3, 6, 24]
 */
function getWebcamHistoryPresetHours(string $airportId): array {
    $config = loadConfig();
    if ($config === null) {
        return WEBCAM_HISTORY_PRESET_HOURS_DEFAULT;
    }
    
    $airport = $config['airports'][$airportId] ?? [];
    $globalConfig = $config['config'] ?? [];
    
    // Airport-specific
    if (isset($airport['webcam_history_preset_hours']) && is_array($airport['webcam_history_preset_hours'])) {
        $presets = array_map('intval', $airport['webcam_history_preset_hours']);
        sort($presets);
        return $presets;
    }
    
    // Global (config.webcam_history_preset_hours)
    if (isset($globalConfig['webcam_history_preset_hours']) && is_array($globalConfig['webcam_history_preset_hours'])) {
        $presets = array_map('intval', $globalConfig['webcam_history_preset_hours']);
        sort($presets);
        return $presets;
    }
    
    return WEBCAM_HISTORY_PRESET_HOURS_DEFAULT;
}

/**
 * Get full history UI configuration for an airport
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @return array Configuration array with preset_hours and default_hours
 */
function getWebcamHistoryUIConfig(string $airportId): array {
    return [
        'preset_hours' => getWebcamHistoryPresetHours($airportId),
        'default_hours' => getWebcamHistoryDefaultHours($airportId)
    ];
}

/**
 * Normalize and validate an extension against the push master allowlist.
 *
 * @param mixed             $ext        Extension string (may include leading dot)
 * @param array<string,int> $masterFlip flip(push_upload_master_image_extensions())
 */
function push_upload_filter_extension_to_master($ext, array $masterFlip): ?string
{
    if (!is_string($ext) && !is_int($ext)) {
        return null;
    }
    $e = strtolower(ltrim(trim((string) $ext), '.'));
    if ($e === '' || !isset($masterFlip[$e])) {
        return null;
    }

    return $e;
}

/**
 * Sorted unique list for stable comparisons and logging.
 *
 * @param array<int, string> $exts
 * @return array<int, string>
 */
function push_upload_sorted_unique_extensions_list(array $exts): array
{
    $exts = array_unique(array_map(static function ($x): string {
        return strtolower((string) $x);
    }, $exts));
    sort($exts);

    return array_values($exts);
}

/**
 * Effective allowlist of push inbox image extensions for FTP/SFTP debris cleanup.
 *
 * Merges optional global `config.push_upload_allowed_extensions` with every push camera's
 * `push_config.allowed_extensions`. Values are intersected with {@see push_upload_master_image_extensions()}.
 *
 * When nothing is configured (no global key and no push cameras contribute extensions), returns
 * the full master list (jpg, jpeg, png, webp).
 *
 * @return array<int, string>
 */
function getPushUploadAllowedExtensionsForCleanup(): array
{
    $master = push_upload_master_image_extensions();
    $masterFlip = array_flip($master);

    $merged = [];

    $config = loadConfig();
    if ($config === null) {
        return push_upload_sorted_unique_extensions_list($master);
    }

    $cfgBlock = $config['config'] ?? [];
    if (isset($cfgBlock['push_upload_allowed_extensions'])
        && is_array($cfgBlock['push_upload_allowed_extensions'])
        && $cfgBlock['push_upload_allowed_extensions'] !== []) {
        foreach ($cfgBlock['push_upload_allowed_extensions'] as $ext) {
            $e = push_upload_filter_extension_to_master($ext, $masterFlip);
            if ($e !== null) {
                $merged[$e] = true;
            }
        }
    }

    if (isset($config['airports']) && is_array($config['airports'])) {
        foreach ($config['airports'] as $airport) {
            $webcams = $airport['webcams'] ?? [];
            foreach ($webcams as $cam) {
                $pc = $cam['push_config'] ?? null;
                if (!is_array($pc)) {
                    continue;
                }
                $ae = $pc['allowed_extensions'] ?? null;
                if (!is_array($ae)) {
                    continue;
                }
                foreach ($ae as $ext) {
                    $e = push_upload_filter_extension_to_master($ext, $masterFlip);
                    if ($e !== null) {
                        $merged[$e] = true;
                    }
                }
            }
        }
    }

    if ($merged === []) {
        return push_upload_sorted_unique_extensions_list($master);
    }

    return push_upload_sorted_unique_extensions_list(array_keys($merged));
}

/**
 * Get HTTP integrity digest cache TTL in seconds
 *
 * Matches the oldest content we cache digests for: webcam history images
 * (webcam_history_retention_hours) and weather data (weather_history_retention_hours).
 * Uses the maximum across all airports and global config.
 *
 * Supports explicit override via config.http_integrity_digest_cache_ttl_seconds.
 *
 * @return int TTL in seconds (minimum 3600)
 */
function getHttpIntegrityDigestTtlSeconds(): int {
    $config = loadConfig();
    if ($config === null) {
        return 86400; // 24h default when config unavailable
    }

    $cfg = $config['config'] ?? [];
    if (isset($cfg['http_integrity_digest_cache_ttl_seconds'])) {
        $override = (int)$cfg['http_integrity_digest_cache_ttl_seconds'];
        return max(3600, $override);
    }

    $maxHours = 24.0;

    // Global webcam history retention
    if (isset($cfg['webcam_history_retention_hours'])) {
        $maxHours = max($maxHours, (float)$cfg['webcam_history_retention_hours']);
    }

    // Weather history retention (public API)
    $publicApi = $cfg['public_api'] ?? [];
    if (isset($publicApi['weather_history_retention_hours'])) {
        $maxHours = max($maxHours, (float)$publicApi['weather_history_retention_hours']);
    }

    // Per-airport webcam retention overrides (may exceed global)
    foreach ($config['airports'] ?? [] as $airport) {
        if (isset($airport['webcam_history_retention_hours'])) {
            $maxHours = max($maxHours, (float)$airport['webcam_history_retention_hours']);
        }
    }

    return (int)max(3600, ceil($maxHours * 3600));
}

/**
 * Get typical refresh rate for an airport's webcams (for legacy conversion)
 * 
 * @param string $airportId Airport ID
 * @return int Refresh seconds (default 60)
 */
function getWebcamRefreshSecondsForAirport(string $airportId): int {
    $config = loadConfig();
    if ($config === null) {
        return 60;
    }
    
    $airport = $config['airports'][$airportId] ?? [];
    $webcams = $airport['webcams'] ?? [];
    
    // Use first webcam's refresh rate, or default
    if (!empty($webcams) && isset($webcams[0]['refresh_seconds'])) {
        return (int)$webcams[0]['refresh_seconds'];
    }
    
    return 60;
}

/**
 * Calculate implicit max frames for a camera (safety limit)
 * 
 * Uses retention hours and refresh rate to calculate expected frames,
 * then applies 2x safety multiplier.
 * 
 * @param float $retentionHours Retention period in hours
 * @param int $refreshSeconds Refresh interval in seconds
 * @return int Maximum frames to keep (safety limit)
 */
function calculateImplicitMaxFrames(float $retentionHours, int $refreshSeconds): int {
    $expectedFrames = $retentionHours * (3600 / max(1, $refreshSeconds));
    return (int)ceil($expectedFrames * WEBCAM_HISTORY_FRAME_SAFETY_MULTIPLIER);
}

/**
 * Get max history frames for an airport
 * 
 * @deprecated Use getWebcamHistoryRetentionHours() instead
 * 
 * Checks airport-specific setting first, falls back to global default.
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @return int Max frames to retain per camera
 */
function getWebcamHistoryMaxFrames(string $airportId): int {
    // For backward compatibility, calculate from retention hours
    $retentionHours = getWebcamHistoryRetentionHours($airportId);
    $refreshSeconds = getWebcamRefreshSecondsForAirport($airportId);
    
    // Return expected frames (not safety limit) for compatibility
    return (int)ceil($retentionHours * (3600 / max(1, $refreshSeconds)));
}

/**
 * Valid values for each preference type
 */
define('VALID_PREFERENCE_VALUES', [
    'time_format' => ['12hr', '24hr'],
    'temp_unit' => ['F', 'C'],
    'distance_unit' => ['ft', 'm'],
    'baro_unit' => ['inHg', 'hPa', 'mmHg'],
    'wind_speed_unit' => ['kts', 'mph', 'km/h'],
]);

/**
 * Default preference values (hardcoded fallbacks)
 */
define('DEFAULT_PREFERENCE_VALUES', [
    'time_format' => '12hr',
    'temp_unit' => 'F',
    'distance_unit' => 'ft',
    'baro_unit' => 'inHg',
    'wind_speed_unit' => 'kts',
]);

/**
 * Validate default_preferences object
 * 
 * Validates that all preference values are valid options.
 * 
 * @param mixed $preferences The default_preferences value to validate
 * @param string $context Context for error messages (e.g., "config" or "Airport 'kspb'")
 * @return array Array of error messages (empty if valid)
 */
function validateDefaultPreferences(mixed $preferences, string $context): array {
    $errors = [];
    
    if (!is_array($preferences)) {
        $errors[] = "{$context}.default_preferences must be an object";
        return $errors;
    }
    
    $allowedKeys = array_keys(VALID_PREFERENCE_VALUES);
    
    foreach ($preferences as $key => $value) {
        if (!in_array($key, $allowedKeys, true)) {
            $errors[] = "{$context}.default_preferences has unknown field '{$key}'. Allowed: " . implode(', ', $allowedKeys);
            continue;
        }
        
        if (!is_string($value)) {
            $errors[] = "{$context}.default_preferences.{$key} must be a string";
            continue;
        }
        
        $validValues = VALID_PREFERENCE_VALUES[$key];
        if (!in_array($value, $validValues, true)) {
            $errors[] = "{$context}.default_preferences.{$key} has invalid value '{$value}'. Allowed: " . implode(', ', $validValues);
        }
    }
    
    return $errors;
}

/**
 * Validate crop_margins structure
 * 
 * Validates that crop_margins is an object with valid percentage values
 * for top, bottom, left, and right edges.
 * 
 * @param mixed $margins The crop_margins value to validate
 * @param string $context Context for error messages (e.g., "config.faa_crop_margins")
 * @return array Array of error messages (empty if valid)
 */
function validateCropMargins(mixed $margins, string $context): array {
    $errors = [];
    
    if (!is_array($margins)) {
        $errors[] = "{$context} must be an object";
        return $errors;
    }
    
    $allowedKeys = ['top', 'bottom', 'left', 'right'];
    
    foreach ($margins as $key => $value) {
        if (!in_array($key, $allowedKeys, true)) {
            $errors[] = "{$context} has unknown field '{$key}'. Allowed: " . implode(', ', $allowedKeys);
            continue;
        }
        
        if (!is_numeric($value)) {
            $errors[] = "{$context}.{$key} must be a number (percentage)";
            continue;
        }
        
        $numValue = (float)$value;
        if ($numValue < 0 || $numValue > 50) {
            $errors[] = "{$context}.{$key} must be between 0 and 50 (percentage), got: {$numValue}";
        }
    }
    
    return $errors;
}

/**
 * True when a Public API canonical base is safe to concatenate with /airports/... paths.
 *
 * The path after the origin must be `/v1` (trailing slashes allowed) because
 * `publicApiV1Url()` appends `/airports/...` onto this value.
 *
 * @param string $url Trimmed candidate URL
 * @return bool
 */
function isValidCanonicalPublicApiBaseUrl(string $url): bool
{
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }

    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return false;
    }

    $host = $parts['host'] ?? '';
    if (!is_string($host) || $host === '') {
        return false;
    }

    if (isset($parts['query']) || isset($parts['fragment'])
        || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }

    return rtrim((string) ($parts['path'] ?? ''), '/') === '/v1';
}

/**
 * Validate public_api configuration section
 * 
 * Validates the nested public_api configuration including:
 * - enabled flag
 * - version string
 * - rate_limits (anonymous and partner)
 * - bulk_max_airports
 * - weather_history settings
 * - station_power_history settings
 * - partner_keys
 * - canonical_base_url (optional; absolute http(s) URL ending in /v1, with host, no query/fragment/userinfo)
 * 
 * @param mixed $publicApi The public_api config value to validate
 * @return array Array of error messages (empty if valid)
 */
function validatePublicApiConfig(mixed $publicApi): array {
    $errors = [];
    
    if (!is_array($publicApi)) {
        $errors[] = "config.public_api must be an object";
        return $errors;
    }
    
    // enabled: boolean
    if (isset($publicApi['enabled'])) {
        if (!is_bool($publicApi['enabled'])) {
            $errors[] = "config.public_api.enabled must be a boolean (true or false)";
        }
    }
    
    // version: string
    if (isset($publicApi['version'])) {
        if (!is_string($publicApi['version'])) {
            $errors[] = "config.public_api.version must be a string";
        }
    }
    
    // bulk_max_airports: positive integer
    if (isset($publicApi['bulk_max_airports'])) {
        if (!is_int($publicApi['bulk_max_airports']) || $publicApi['bulk_max_airports'] < 1) {
            $errors[] = "config.public_api.bulk_max_airports must be a positive integer";
        }
    }
    
    // weather_history_enabled: boolean
    if (isset($publicApi['weather_history_enabled'])) {
        if (!is_bool($publicApi['weather_history_enabled'])) {
            $errors[] = "config.public_api.weather_history_enabled must be a boolean";
        }
    }
    
    // weather_history_retention_hours: positive integer
    if (isset($publicApi['weather_history_retention_hours'])) {
        if (!is_int($publicApi['weather_history_retention_hours']) || $publicApi['weather_history_retention_hours'] < 1) {
            $errors[] = "config.public_api.weather_history_retention_hours must be a positive integer";
        }
    }
    
    // station_power_history_retention_hours: positive integer up to the
    // provider's 48h stats fetch window; array_key_exists rejects an explicit
    // null instead of treating it as absent. The ceiling matters: the worker
    // re-fetches only 48h each run (the VRM provider's STATS_WINDOW_SECONDS),
    // so a retention above the window leaves old ring buckets that are never
    // re-fetched, splitting the public series between resolved and raw SOC.
    if (array_key_exists('station_power_history_retention_hours', $publicApi)) {
        if (!is_int($publicApi['station_power_history_retention_hours'])
            || $publicApi['station_power_history_retention_hours'] < 1
            || $publicApi['station_power_history_retention_hours'] > 48
        ) {
            $errors[] = "config.public_api.station_power_history_retention_hours must be a positive integer no greater than 48";
        }
    }
    
    // wind_rose_window_hours: positive number (min 1); fractional values truncated by getPublicApiWindRoseWindowHours
    if (isset($publicApi['wind_rose_window_hours'])) {
        $val = $publicApi['wind_rose_window_hours'];
        if ((!is_int($val) && !is_float($val)) || $val < 1) {
            $errors[] = "config.public_api.wind_rose_window_hours must be a positive number (min 1)";
        }
    }
    
    // wind_rose_period_label: string (optional override)
    if (isset($publicApi['wind_rose_period_label'])) {
        if (!is_string($publicApi['wind_rose_period_label'])) {
            $errors[] = "config.public_api.wind_rose_period_label must be a string";
        }
    }
    
    // attribution_text: string
    if (isset($publicApi['attribution_text'])) {
        if (!is_string($publicApi['attribution_text'])) {
            $errors[] = "config.public_api.attribution_text must be a string";
        }
    }
    
    // canonical_base_url: optional absolute URL; array_key_exists rejects explicit null
    if (array_key_exists('canonical_base_url', $publicApi)) {
        if (!is_string($publicApi['canonical_base_url'])) {
            $errors[] = "config.public_api.canonical_base_url must be a string";
        } else {
            $trimmed = trim($publicApi['canonical_base_url']);
            if ($trimmed === '') {
                $errors[] = "config.public_api.canonical_base_url must be a non-empty string when set";
            } elseif (!isValidCanonicalPublicApiBaseUrl($trimmed)) {
                $errors[] = "config.public_api.canonical_base_url must be an absolute http:// or https:// URL ending in /v1, with a host and no query, fragment, or userinfo";
            }
        }
    }
    
    // rate_limits: object with anonymous and partner sub-objects
    if (isset($publicApi['rate_limits'])) {
        if (!is_array($publicApi['rate_limits'])) {
            $errors[] = "config.public_api.rate_limits must be an object";
        } else {
            $rateLimitTypes = ['anonymous', 'partner'];
            $rateLimitFields = ['requests_per_minute', 'requests_per_hour', 'requests_per_day'];
            
            foreach ($rateLimitTypes as $type) {
                if (isset($publicApi['rate_limits'][$type])) {
                    if (!is_array($publicApi['rate_limits'][$type])) {
                        $errors[] = "config.public_api.rate_limits.{$type} must be an object";
                    } else {
                        foreach ($rateLimitFields as $field) {
                            if (isset($publicApi['rate_limits'][$type][$field])) {
                                $val = $publicApi['rate_limits'][$type][$field];
                                if (!is_int($val) || $val < 1) {
                                    $errors[] = "config.public_api.rate_limits.{$type}.{$field} must be a positive integer";
                                }
                            }
                        }
                    }
                }
            }
        }
    }
    
    // partner_keys: object with API key entries
    if (isset($publicApi['partner_keys'])) {
        if (!is_array($publicApi['partner_keys'])) {
            $errors[] = "config.public_api.partner_keys must be an object";
        } else {
            foreach ($publicApi['partner_keys'] as $apiKey => $keyConfig) {
                // Validate API key format: ak_live_ or ak_test_ prefix
                if (!is_string($apiKey) || !preg_match('/^ak_(live|test)_[a-zA-Z0-9]+$/', $apiKey)) {
                    $errors[] = "config.public_api.partner_keys key '{$apiKey}' must match format ak_live_* or ak_test_*";
                }
                
                if (!is_array($keyConfig)) {
                    $errors[] = "config.public_api.partner_keys.{$apiKey} must be an object";
                    continue;
                }
                
                // Required: name
                if (!isset($keyConfig['name']) || !is_string($keyConfig['name']) || empty($keyConfig['name'])) {
                    $errors[] = "config.public_api.partner_keys.{$apiKey}.name is required and must be a non-empty string";
                }
                
                // Optional: contact (string)
                if (isset($keyConfig['contact']) && !is_string($keyConfig['contact'])) {
                    $errors[] = "config.public_api.partner_keys.{$apiKey}.contact must be a string";
                }
                
                // Optional: enabled (boolean)
                if (isset($keyConfig['enabled']) && !is_bool($keyConfig['enabled'])) {
                    $errors[] = "config.public_api.partner_keys.{$apiKey}.enabled must be a boolean";
                }
                
                // Optional: created (string, ideally date format)
                if (isset($keyConfig['created']) && !is_string($keyConfig['created'])) {
                    $errors[] = "config.public_api.partner_keys.{$apiKey}.created must be a string";
                }
                
                // Optional: notes (string)
                if (isset($keyConfig['notes']) && !is_string($keyConfig['notes'])) {
                    $errors[] = "config.public_api.partner_keys.{$apiKey}.notes must be a string";
                }
            }
        }
    }
    
    return $errors;
}

/**
 * Get default preferences for an airport
 * 
 * Merges preferences in order: hardcoded defaults → global config → airport override.
 * Returns only the preferences that differ from hardcoded defaults.
 * 
 * @param string $airportId Airport ID (e.g., 'kspb')
 * @return array Merged default preferences
 */
function getDefaultPreferencesForAirport(string $airportId): array {
    $config = loadConfig();
    if ($config === null) {
        return [];
    }
    
    // Start with empty (JS will use its own hardcoded defaults as final fallback)
    $defaults = [];
    
    // Layer 1: Global config defaults
    if (isset($config['config']['default_preferences']) && is_array($config['config']['default_preferences'])) {
        foreach ($config['config']['default_preferences'] as $key => $value) {
            if (isset(VALID_PREFERENCE_VALUES[$key]) && in_array($value, VALID_PREFERENCE_VALUES[$key], true)) {
                $defaults[$key] = $value;
            }
        }
    }
    
    // Layer 2: Airport-specific overrides
    if (isset($config['airports'][$airportId]['default_preferences']) && is_array($config['airports'][$airportId]['default_preferences'])) {
        foreach ($config['airports'][$airportId]['default_preferences'] as $key => $value) {
            if (isset(VALID_PREFERENCE_VALUES[$key]) && in_array($value, VALID_PREFERENCE_VALUES[$key], true)) {
                $defaults[$key] = $value;
            }
        }
    }
    
    return $defaults;
}

/**
 * Validate an airport's optional station_power block.
 *
 * A malformed block fails the load for a live airport but downgrades to a
 * warning for one in maintenance, so a single maintenance airport's bad
 * station_power cannot take down config for every airport. Both the runtime
 * and offline validators call this so the two cannot drift.
 *
 * @param array $airport Airport config row
 * @param string $airportCode Airport identifier for messages
 * @return array{errors: list<string>, warnings: list<string>}
 */
function validateStationPowerBlock(array $airport, string $airportCode): array {
    $errors = [];
    $warnings = [];
    if (!isset($airport['station_power'])) {
        return ['errors' => $errors, 'warnings' => $warnings];
    }

    $problems = [];
    $sp = $airport['station_power'];
    if (!is_array($sp)) {
        $problems[] = 'station_power must be an object';
    } else {
        if (!isset($sp['provider']) || !is_string($sp['provider']) || $sp['provider'] === '') {
            $problems[] = 'station_power.provider is required';
        } elseif ($sp['provider'] !== 'vrm') {
            $problems[] = "station_power.provider must be 'vrm' (only supported provider)";
        } else {
            if (!isset($sp['config']) || !is_array($sp['config'])) {
                $problems[] = 'station_power.config is required for provider vrm';
            } else {
                $vc = $sp['config'];
                if (!isset($vc['installation_id']) || !is_numeric($vc['installation_id']) || (int) $vc['installation_id'] <= 0) {
                    $problems[] = 'station_power.config.installation_id must be a positive integer';
                }
                if (!isset($vc['access_token']) || !is_string($vc['access_token']) || trim($vc['access_token']) === '') {
                    $problems[] = 'station_power.config.access_token must be a non-empty string';
                }
            }
        }
        if (array_key_exists('battery', $sp)) {
            $batteryValidation = validateStationPowerBatteryBlock($sp['battery']);
            $problems = array_merge($problems, $batteryValidation['problems']);
            // Attribute warnings to the airport like problems get below, so a
            // multi-airport config can tell which site carries the typo.
            foreach ($batteryValidation['warnings'] as $batteryWarning) {
                $warnings[] = "Airport '{$airportCode}' {$batteryWarning}";
            }
        }
        if (!isset($airport['limited_availability']) || $airport['limited_availability'] !== true) {
            $problems[] = 'station_power requires limited_availability true';
        }
    }

    $inMaintenance = isAirportInMaintenance($airport);
    foreach ($problems as $problem) {
        $message = "Airport '{$airportCode}' {$problem}";
        if ($inMaintenance) {
            $warnings[] = $message;
        } else {
            $errors[] = $message;
        }
    }

    return ['errors' => $errors, 'warnings' => $warnings];
}

/**
 * Validate the optional station_power.battery block.
 *
 * Provider-agnostic battery physics (chemistry, nominal voltage, capacity)
 * for the SOC estimator. Optional: absent means the site publishes the
 * provider's raw SOC untouched. Present keys must carry values the estimator
 * knows, or a typo silently disables the correction instead of failing loudly.
 * Partial blocks are valid: SOC estimation needs chemistry + nominal_voltage;
 * the runtime TTG recompute also needs capacity_ah. A block whose known keys
 * are all null declares nothing, which is a mistake, not a passthrough.
 * Unknown keys warn but do not fail the load.
 *
 * @param mixed $battery Value of station_power.battery
 * @return array{problems: list<string>, warnings: list<string>}
 */
function validateStationPowerBatteryBlock($battery): array {
    $problems = [];
    $warnings = [];
    if (!is_array($battery)) {
        $problems[] = 'station_power.battery must be an object';
        return ['problems' => $problems, 'warnings' => $warnings];
    }

    $knownChemistries = ['lifepo4', 'lead'];
    $knownVoltages = [12, 24, 48];
    $knownKeys = ['chemistry', 'nominal_voltage', 'capacity_ah'];

    if (array_key_exists('chemistry', $battery)) {
        $chemistry = $battery['chemistry'];
        if (!is_string($chemistry) || !in_array($chemistry, $knownChemistries, true)) {
            $problems[] = "station_power.battery.chemistry must be 'lifepo4' or 'lead'";
        }
    }
    if (array_key_exists('nominal_voltage', $battery)) {
        $nominalVoltage = $battery['nominal_voltage'];
        if (!is_int($nominalVoltage) || !in_array($nominalVoltage, $knownVoltages, true)) {
            $problems[] = 'station_power.battery.nominal_voltage must be 12, 24, or 48';
        }
    }
    if (array_key_exists('capacity_ah', $battery)) {
        $capacityAh = $battery['capacity_ah'];
        // is_numeric() is true for NAN and INF, and neither comparison catches
        // them: every NAN comparison is false, and INF is not <= 0. An
        // overflowing JSON literal (1e400) decodes to INF with no JSON error,
        // so this has to reject non-finite explicitly or the estimator computes
        // INF watt-hours from a config that passed both gates.
        if (!is_numeric($capacityAh) || !is_finite((float) $capacityAh) || (float) $capacityAh <= 0) {
            $problems[] = 'station_power.battery.capacity_ah must be a positive number';
        }
    }

    $declared = false;
    foreach ($knownKeys as $key) {
        if (array_key_exists($key, $battery) && $battery[$key] !== null) {
            $declared = true;
            break;
        }
    }
    if (!$declared) {
        $problems[] = 'station_power.battery must declare at least one of: chemistry, nominal_voltage, capacity_ah';
    }

    foreach ($battery as $key => $value) {
        if (!in_array($key, $knownKeys, true)) {
            $warnings[] = "station_power.battery has unknown field '{$key}'. Allowed fields: " . implode(', ', $knownKeys);
        }
    }

    return ['problems' => $problems, 'warnings' => $warnings];
}

/**
 * Validate config against the same rules loadConfig() enforces after JSON decode.
 * Use in CI and local scripts so push webcam / airport-key errors fail before deploy.
 *
 * @param array $config Decoded root object (must contain airports per schema)
 * @return array{valid: bool, errors: list<string>, warnings: list<string>}
 */
function validateRuntimeConfigSchema(array $config): array {
    $errors = [];
    $warnings = [];

    if (isset($config['config']) && !is_array($config['config'])) {
        $errors[] = 'Root.config must be an object';
    }

    if (!isset($config['airports']) || !is_array($config['airports'])) {
        $errors[] = 'Root.airports must be an object';
    } else {
        if (isset($config['push_webcam_settings'])) {
            require_once __DIR__ . '/push-webcam-validator.php';
            $settingsValidation = validatePushWebcamSettings($config['push_webcam_settings']);
            if (!$settingsValidation['valid']) {
                $errors = array_merge($errors, $settingsValidation['errors']);
            }
        }

        foreach ($config['airports'] as $aid => $ap) {
            if (!is_array($ap)) {
                $errors[] = "Airport '{$aid}' must be an object";
                continue;
            }
            if (preg_match('/[A-Z]/', $aid)) {
                $errors[] = "Airport key '{$aid}' contains uppercase letters (must be lowercase)";
            } elseif (!validateAirportId($aid)) {
                $errors[] = "Airport key '{$aid}' is invalid (must be 3-50 lowercase alphanumeric characters, hyphens allowed)";
            }

            // MADIS co-location is a safety guarantee, so runtime loading must
            // reject an off-field station_id just like the offline validator.
            // This runs before the webcams guard, which skips airports without
            // cameras.
            if (isset($ap['weather_sources']) && is_array($ap['weather_sources'])) {
                foreach ($ap['weather_sources'] as $wsIdx => $ws) {
                    if (!is_array($ws) || ($ws['type'] ?? '') !== 'madis_hfmetar') {
                        continue;
                    }
                    $apIcao = isset($ap['icao']) ? strtoupper(trim((string) $ap['icao'])) : '';
                    if ($apIcao === '') {
                        $errors[] = "Airport '{$aid}' weather_sources[{$wsIdx}] (madis_hfmetar) requires airport 'icao' (co-located ASOS only)";
                    } elseif (!isset($ws['station_id']) || !is_string($ws['station_id'])
                        || strtoupper(trim($ws['station_id'])) !== $apIcao) {
                        $errors[] = "Airport '{$aid}' weather_sources[{$wsIdx}] (madis_hfmetar) station_id must match airport icao (co-located ASOS only)";
                    }
                }
            }

            // Same shared helper the offline validator uses, so the two agree.
            // Runs before the webcams guard: a station_power airport may have
            // no cameras. Maintenance airports downgrade to warnings so one
            // bad block cannot take down config for every airport.
            $stationPowerValidation = validateStationPowerBlock($ap, (string) $aid);
            $errors = array_merge($errors, $stationPowerValidation['errors']);
            $warnings = array_merge($warnings, $stationPowerValidation['warnings']);

            if (!isset($ap['webcams']) || !is_array($ap['webcams'])) {
                continue;
            }
            foreach ($ap['webcams'] as $idx => $cam) {
                // A string, int, null, bool, or float entry is valid JSON
                // but not a camera. The shared predicates below require an
                // array; report the shape instead of throwing.
                if (!is_array($cam)) {
                    $errors[] = "Airport '{$aid}' webcam index {$idx} must be an object";
                    continue;
                }

                // Reserved UI slots: enabled:false means the slot is
                // intentionally not acquiring, so acquisition fields
                // (base_url / name+url / push_config) are not required and
                // the type allow-list does not run. Mirrors the offline
                // validator's skipAcquisitionValidation and the scheduler's
                // hasWebcamAcquisitionConfigured() skip, so a documented
                // placeholder cannot take the whole site down.
                // CONFIGURATION.md: acquisition fields are not required when
                // enabled is false. Re-enabling the slot re-validates on the
                // next loadConfig.
                $skipAcquisitionValidation = webcamIsDisabledPlaceholder($cam);

                $isPush = webcamIsPush($cam);

                if ($isPush) {
                    if (!$skipAcquisitionValidation) {
                        require_once __DIR__ . '/push-webcam-validator.php';
                        $pushValidation = validatePushWebcamConfig(
                            $cam,
                            $aid,
                            $idx,
                            getCacheFileMaxSizeMbFromRootConfig($config)
                        );
                        if (!$pushValidation['valid']) {
                            $errors = array_merge($errors, $pushValidation['errors']);
                        }
                    }
                } else {
                    // Federated cameras carry base_url, not name+url. The
                    // offline validator and hasWebcamAcquisitionConfigured()
                    // gate on base_url, so the runtime load gate has to agree
                    // or a well-formed federated config never loads. The full
                    // per-type field and URL contract stays offline; this
                    // branch is the minimum existence check.
                    if (!$skipAcquisitionValidation) {
                        if (isset($cam['type']) && $cam['type'] === 'aviationwx_api') {
                            // Reading B (#565): an enabled federated camera must
                            // carry a name alongside base_url. The airport page
                            // renders $cam['name'] for every webcam, so a
                            // name-less enabled entry renders as a blank heading.
                            if (!webcamHasName($cam)) {
                                $errors[] = "Airport '{$aid}' webcam index {$idx} missing required field (name)";
                                continue;
                            }
                            if (!isset($cam['base_url']) || !is_string($cam['base_url']) || trim($cam['base_url']) === '') {
                                $errors[] = "Airport '{$aid}' webcam index {$idx} missing required field (base_url)";
                                continue;
                            }
                        } elseif (!isset($cam['name']) || !isset($cam['url'])) {
                            $errors[] = "Airport '{$aid}' webcam index {$idx} missing required fields (name,url)";
                            continue;
                        }

                        if (!webcamTypeIsAllowed($cam)) {
                            $errors[] = "Airport '{$aid}' webcam index {$idx} has invalid type '{$cam['type']}'";
                        }
                        if (!webcamIsRtspTransportValid($cam)) {
                            $errors[] = "Airport '{$aid}' webcam index {$idx} has invalid rtsp_transport";
                        }
                    }
                }
            }

            if (array_key_exists('iso_country', $ap) && $ap['iso_country'] !== null) {
                if (!is_string($ap['iso_country'])) {
                    $errors[] = "Airport '{$aid}' iso_country must be a string (ISO 3166-1 alpha-2)";
                } elseif (trim($ap['iso_country']) === '' || !countryResolutionIsValidIso3166Alpha2($ap['iso_country'])) {
                    $errors[] = "Airport '{$aid}' iso_country must be a valid ISO 3166-1 alpha-2 code (two letters)";
                }
            }
        }

        require_once __DIR__ . '/push-webcam-validator.php';
        $usernameValidation = validateUniquePushUsernames($config);
        if (!$usernameValidation['valid']) {
            $errors = array_merge($errors, $usernameValidation['errors']);
        }

    }

    $probeErrors = validateUploadHealthProbeConfig($config);
    if ($probeErrors !== []) {
        $errors = array_merge($errors, $probeErrors);
    }

    require_once __DIR__ . '/bridge/config.php';
    $bridgeResult = validateBridgeConfig($config);
    if ($bridgeResult['errors'] !== []) {
        $errors = array_merge($errors, $bridgeResult['errors']);
    }

    require_once __DIR__ . '/upload/config.php';
    $uploadResult = validateUploadConfig($config);
    if ($uploadResult['errors'] !== []) {
        $errors = array_merge($errors, $uploadResult['errors']);
    }

    // config.public_api.station_power_history_retention_hours is consumed on
    // every history write: a 0 makes the prune cutoff "now" and wipes the
    // ring on the next save. validatePublicApiConfig covers this offline, but
    // runtime loading is the path that actually serves traffic, so it must
    // reject bad values too. Fail fast here; never silently wipe the ring.
    // The 48h ceiling matches the provider's stats fetch window, so a
    // retention above it cannot strand old buckets outside the window.
    // array_key_exists, not isset: an explicit null must fail the type check
    // below instead of slipping through as "absent".
    if (isset($config['config']['public_api']) && is_array($config['config']['public_api'])) {
        $publicApiSection = $config['config']['public_api'];
        if (array_key_exists('station_power_history_retention_hours', $publicApiSection)) {
            $retentionHours = $publicApiSection['station_power_history_retention_hours'];
            if (!is_int($retentionHours) || $retentionHours < 1 || $retentionHours > 48) {
                $errors[] = 'config.public_api.station_power_history_retention_hours must be a positive integer no greater than 48';
            }
        }
    }

    return [
        'valid' => $errors === [],
        'errors' => $errors,
        'warnings' => $warnings,
    ];
}

/**
 * Load airport configuration with caching
 * 
 * Uses APCu cache if available, falls back to static variable for request lifetime.
 * Automatically invalidates cache when file modification time changes.
 * 
 * IMPORTANT: airports.json is NOT in the repository - it only exists on the production host.
 * - CI (GitHub Actions): Never has access - runs in GitHub's cloud, uses test fixtures
 * - CD (Deployment): Has access - runs on production host where file exists at /home/aviationwx/airports.json
 * 
 * SECURITY: Prevents test data (airports.json.test) from being used in production.
 * 
 * @param bool $useCache Whether to use APCu caching (default: true)
 * @return array|null Configuration array with 'airports' and optional 'config' keys, or null on error
 */
function loadConfig(bool $useCache = true): ?array {
    static $cachedConfig = null;

    $envConfigPath = getenv('CONFIG_PATH');
    $configFile = resolveAirportsConfigFilePath();

    if ($configFile === null) {
        if (!isProduction()) {
            aviationwx_log('info', 'config file not found (no candidate airports.json)', [], 'app');
        } else {
            aviationwx_log('error', 'config file not found - PRODUCTION FAILURE', [], 'app', true);
            error_log('CRITICAL: airports.json not found in production (resolveAirportsConfigFilePath returned null)');
        }
        return null;
    }

    // SECURITY: Prevent test data from being used in production
    $isProduction = isProduction();
    if ($isProduction) {
        // Check if config file path contains test file
        if (strpos($configFile, 'airports.json.test') !== false || 
            strpos($configFile, 'json.test') !== false ||
            basename($configFile) === 'airports.json.test') {
            aviationwx_log('error', 'test config file blocked in production', [
                'path' => $configFile,
                'env_config_path' => $envConfigPath
            ], 'app');
            error_log('SECURITY: Attempted to use test config file in production: ' . $configFile);
            return null;
        }
        
        // Ensure we're using the production airports.json, not test file
        if (basename($configFile) !== 'airports.json') {
            aviationwx_log('warning', 'non-standard config file in production', [
                'path' => $configFile,
                'basename' => basename($configFile)
            ], 'app');
        }
    }
    
    // Validate path still usable (race: file removed after resolve)
    if (!file_exists($configFile) || !is_file($configFile)) {
        if (!isProduction()) {
            aviationwx_log('info', 'config file not found (using defaults)', ['path' => $configFile], 'app');
        } else {
            aviationwx_log('error', 'config file not found - PRODUCTION FAILURE', ['path' => $configFile], 'app', true);
            error_log('CRITICAL: airports.json not found in production at: ' . $configFile);
        }
        return null;
    }
    
    // Read file content to compute SHA hash (needed for change detection)
    $jsonContent = @file_get_contents($configFile);
    if ($jsonContent === false) {
        aviationwx_log('error', 'config read failed', ['path' => $configFile], 'app', true);
        return null;
    }
    
    // Compute SHA-256 hash of file content for reliable change detection
    // This detects ANY content change, not just structural changes
    $fileSha = hash('sha256', $jsonContent);
    // Expose the digest of the bytes this call parsed. Workers that build
    // from this config compare their input stamp against it, so a change
    // during the build (including one that reverts before the stamp read)
    // cannot pair rows with a different generation's stamp.
    $GLOBALS['AVIATIONWX_CONFIG_PARSED_SHA'] = $fileSha;
    $cacheKey = 'aviationwx_config';
    $cacheShaKey = 'aviationwx_config_sha';
    $GLOBALS['AVIATIONWX_CONFIG_FILE_PATH'] = $configFile;

    // Try APCu cache first (if available)
    if ($useCache && function_exists('apcu_fetch')) {
        // Check if cached SHA hash matches current file SHA
        // SHA is more reliable than mtime (catches all content changes)
        $cachedSha = apcu_fetch($cacheShaKey);
        if ($cachedSha !== false && $cachedSha === $fileSha) {
            // File content hasn't changed, return cached config
            $cached = apcu_fetch($cacheKey);
            if ($cached !== false) {
                // Also update static cache
                $cachedConfig = $cached;
                require_once __DIR__ . '/airport-country-resolution-merge.php';
                countryResolutionMergeAggregateFileIntoConfig($cachedConfig, $fileSha);
                return $cachedConfig;
            }
        } else {
            // File changed or cache expired, clear old cache
            apcu_delete($cacheKey);
            apcu_delete($cacheShaKey);
        }
    }
    
    // Use static cache for request lifetime (but check file hasn't changed)
    // We also store file SHA hash and path in static variables to detect changes
    static $cachedConfigSha = null;
    static $cachedConfigPath = null;
    
    // Check if cache is valid: same file path AND same SHA hash
    if ($cachedConfig !== null && 
        $cachedConfigPath === $configFile && 
        $cachedConfigSha === $fileSha) {
        // File hasn't changed in this request, return cached config
        require_once __DIR__ . '/airport-country-resolution-merge.php';
        countryResolutionMergeAggregateFileIntoConfig($cachedConfig, $fileSha);
        return $cachedConfig;
    }
    
    // File changed, path changed, or no cache - clear static cache
    $cachedConfig = null;
    $cachedConfigSha = null;
    $cachedConfigPath = null;
    
    // Validate JSON (content already read above)
    
    $config = json_decode($jsonContent, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($config)) {
        aviationwx_log('error', 'config invalid json', ['error' => json_last_error_msg(), 'path' => $configFile], 'app', true);
        return null;
    }
    
    // Check for duplicate keys in JSON (PHP silently uses last value for duplicates)
    $duplicateKeys = detectDuplicateJsonKeys($jsonContent);
    if (!empty($duplicateKeys)) {
        aviationwx_log('error', 'config has duplicate JSON keys', [
            'path' => $configFile,
            'duplicate_keys' => $duplicateKeys
        ], 'app', true);
        // Don't fail - just warn. The config is still valid JSON, just has overwrites.
        // This helps catch config errors like having two "weather_source" keys in an airport.
    }

    $schemaResult = validateRuntimeConfigSchema($config);

    // Surface warnings before the validity check so a config that fails to
    // load for another reason still shows its maintenance-downgraded
    // station_power problems. Never silently swallow them.
    if (!empty($schemaResult['warnings'])) {
        aviationwx_log('warning', 'config schema warnings', ['warnings' => $schemaResult['warnings']], 'app');
    }

    if (!$schemaResult['valid']) {
        aviationwx_log('error', 'config schema errors', ['errors' => $schemaResult['errors']], 'app', true);
        return null;
    }

    require_once __DIR__ . '/airport-country-resolution-merge.php';
    countryResolutionMergeAggregateFileIntoConfig($config, $fileSha);

    aviationwx_log('info', 'config loaded', ['path' => $configFile, 'sha' => substr($fileSha, 0, 8)], 'app');
    
    // Cache in static variable (with SHA hash and path)
    $cachedConfig = $config;
    $cachedConfigSha = $fileSha;
    $cachedConfigPath = $configFile;
    
    // Cache in APCu if available (1 hour TTL, but invalidated on file change)
    if ($useCache && function_exists('apcu_store')) {
        apcu_store($cacheKey, $config, CONFIG_CACHE_TTL);
        apcu_store($cacheShaKey, $fileSha, CONFIG_CACHE_TTL);
    }
    
    return $config;
}

/**
 * SHA-256 of airports.json content (reuses loadConfig APCu SHA when warm).
 */
function getConfigFileSha256(): ?string
{
    loadConfig();

    if (function_exists('apcu_fetch')) {
        $cachedSha = apcu_fetch('aviationwx_config_sha');
        if (is_string($cachedSha) && $cachedSha !== '') {
            return $cachedSha;
        }
    }

    $configFile = getConfigFilePath();
    if ($configFile === null || !is_readable($configFile)) {
        return null;
    }

    $content = @file_get_contents($configFile);
    if ($content === false) {
        return null;
    }

    return hash('sha256', $content);
}

/**
 * Clear configuration cache
 * 
 * Removes the config data and SHA hash from APCu.
 * This forces the next loadConfig() call to reload from disk.
 * 
 * @return void
 */
function clearConfigCache(): void {
    $GLOBALS['_aviationwx_weathercam_bulk_sha'] = null;
    $GLOBALS['_aviationwx_weathercam_bulk_airports'] = null;
    if (function_exists('apcu_delete')) {
        apcu_delete('aviationwx_config');
        apcu_delete('aviationwx_config_sha');
        apcu_delete('aviationwx_weathercam_bulk');
    }
    require_once __DIR__ . '/airport-country-resolution-merge.php';
    countryResolutionResetMergeFingerprint();
}

/**
 * Get sanitized airport ID from request
 * 
 * Checks both query parameter and subdomain, validating format before returning.
 * Supports both ?airport=kspb and kspb.aviationwx.org patterns.
 * 
 * @return string Validated airport ID (3-50 lowercase alphanumeric, hyphens allowed) or empty string
 */
function getAirportIdFromRequest(): string {
    $identifier = '';
    
    // First, try query parameter
    if (isset($_GET['airport']) && !empty($_GET['airport'])) {
        $identifier = trim($_GET['airport']);
    } else {
        // Try extracting from subdomain. Delegate to the shared host resolver
        // so this path carries the same apex, www, and known-label guards as
        // the router instead of a drifted copy (issue #500).
        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        $identifier = resolveAirportIdentifierFromHost($host, getBaseDomain(), isProduction()) ?? '';
    }
    
    if (empty($identifier)) {
        return '';
    }
    
    // Try to find airport by identifier (supports ICAO, IATA, FAA, or airport ID)
    $result = findAirportByIdentifier($identifier);
    if ($result !== null && isset($result['airportId'])) {
        return $result['airportId'];
    }
    
    // Fallback: if identifier matches airport ID format, return as-is (backward compatibility)
    if (validateAirportId($identifier)) {
        return strtolower($identifier);
    }
    
    return '';
}

/**
 * Find airport by any identifier type (ICAO, IATA, FAA, or airport ID)
 * 
 * Searches for an airport using priority:
 * 1. Direct key lookup (primary identifier)
 * 2. ICAO code (preferred)
 * 3. IATA code
 * 4. FAA identifier
 * 
 * @param string $identifier The identifier to search for (case-insensitive)
 * @param array|null $config Optional config array (if already loaded)
 * @return array|null Airport configuration array with 'airport' and 'airportId' keys, or null if not found
 *                    Returns ['airport' => array, 'airportId' => string] on success
 */
function findAirportByIdentifier(string $identifier, ?array $config = null): ?array {
    if ($config === null) {
        $config = loadConfig();
    }
    if (!$config || !isset($config['airports'])) {
        return null;
    }
    
    $identifier = trim($identifier);
    if (empty($identifier)) {
        return null;
    }
    
    $identifierUpper = strtoupper($identifier);
    $identifierLower = strtolower($identifier);
    
    // 1. Direct key lookup (primary identifier - backward compatibility)
    if (isset($config['airports'][$identifierUpper])) {
        return ['airport' => $config['airports'][$identifierUpper], 'airportId' => $identifierUpper];
    }
    if (isset($config['airports'][$identifierLower])) {
        return ['airport' => $config['airports'][$identifierLower], 'airportId' => $identifierLower];
    }
    if (isset($config['airports'][$identifier])) {
        return ['airport' => $config['airports'][$identifier], 'airportId' => $identifier];
    }
    
    // 2. Search by identifier type (priority: ICAO > IATA > FAA)
    foreach ($config['airports'] as $airportId => $airport) {
        // Check ICAO (preferred) - guard against null/empty to prevent PHP 8.1+ deprecation
        if (isset($airport['icao']) && !empty($airport['icao']) && strtoupper(trim($airport['icao'])) === $identifierUpper) {
            return ['airport' => $airport, 'airportId' => $airportId];
        }
        // Check IATA - guard against null/empty
        if (isset($airport['iata']) && !empty($airport['iata']) && strtoupper(trim($airport['iata'])) === $identifierUpper) {
            return ['airport' => $airport, 'airportId' => $airportId];
        }
        // Check FAA - guard against null/empty
        if (isset($airport['faa']) && !empty($airport['faa']) && strtoupper(trim($airport['faa'])) === $identifierUpper) {
            return ['airport' => $airport, 'airportId' => $airportId];
        }
    }
    
    // 3. Fallback: Check cached mapping files (IATA->ICAO, FAA->ICAO) for airports not in airports.json
    // IMPORTANT: This creates an unconfigured airport lookup ONLY for redirect purposes.
    // Unconfigured airports are valid airport lookups but are NOT the same as airports in airports.json.
    // They will show 404, not a dashboard. This allows redirects (e.g., pdx -> kpdx) to work even if the airport isn't configured yet.
    $icaoFromMapping = getIcaoFromIdentifier($identifierUpper);
    
    // If we found an ICAO code from the mapping, create an unconfigured airport lookup
    // This lookup only has ICAO/IATA/FAA codes - no name or other required fields from airports.json.
    // The calling code must check if it's unconfigured and show 404 instead of a dashboard.
    if ($icaoFromMapping !== null) {
        $icaoLower = strtolower($icaoFromMapping);
        // Use ICAO code as airport ID (lowercase)
        $airportId = $icaoLower;
        
        // Create unconfigured airport lookup with just identifier codes
        // This allows redirect logic to work, but the airport will show 404 (not a dashboard)
        $unconfiguredAirport = [
            'icao' => $icaoFromMapping,
        ];
        
        // Add the original identifier if it's IATA or FAA
        $identifierType = detectIdentifierType($identifierUpper);
        if ($identifierType === 'iata') {
            $unconfiguredAirport['iata'] = $identifierUpper;
        } elseif ($identifierType === 'faa') {
            $unconfiguredAirport['faa'] = $identifierUpper;
        }
        
        return ['airport' => $unconfiguredAirport, 'airportId' => $airportId];
    }
    
    return null;
}

/**
 * Get the primary identifier for an airport based on priority
 * 
 * Priority: ICAO > IATA > FAA > Custom (airport ID)
 * 
 * @param string $airportId The airport ID (config key)
 * @param array|null $airport Optional airport config (if already loaded)
 * @return string The primary identifier to use
 */
function getPrimaryIdentifier(string $airportId, ?array $airport = null): string {
    if ($airport === null) {
        $config = loadConfig();
        if ($config && isset($config['airports'][$airportId])) {
            $airport = $config['airports'][$airportId];
        } else {
            return $airportId; // Fallback to airport ID
        }
    }
    
    // Priority: ICAO > IATA > FAA > Airport ID
    if (isset($airport['icao']) && !empty($airport['icao'])) {
        return strtoupper(trim($airport['icao']));
    }
    if (isset($airport['iata']) && !empty($airport['iata'])) {
        return strtoupper(trim($airport['iata']));
    }
    if (isset($airport['faa']) && !empty($airport['faa'])) {
        return strtoupper(trim($airport['faa']));
    }
    
    // Fallback to airport ID (may be custom identifier)
    return $airportId;
}

/**
 * Get the best available identifier for external links
 * 
 * Returns the best identifier (ICAO > IATA > FAA) that can be used for external links.
 * Unlike getPrimaryIdentifier(), this returns null if no standard identifier is available,
 * since external services won't accept arbitrary airport IDs.
 * 
 * Priority: ICAO > IATA > FAA
 * 
 * @param array $airport Airport configuration array
 * @return string|null The best identifier available, or null if none found
 */
function getBestIdentifierForLinks(array $airport): ?string {
    // Priority: ICAO > IATA > FAA
    if (isset($airport['icao']) && !empty($airport['icao'])) {
        return strtoupper(trim($airport['icao']));
    }
    if (isset($airport['iata']) && !empty($airport['iata'])) {
        return strtoupper(trim($airport['iata']));
    }
    if (isset($airport['faa']) && !empty($airport['faa'])) {
        return strtoupper(trim($airport['faa']));
    }
    
    // No standard identifier available
    return null;
}

/**
 * Formal ICAO/IATA/FAA for user-facing labels, or null for custom-only airports.
 *
 * @param array $airport Airport configuration array
 * @return string|null Uppercase identifier, or null when only a site slug exists
 */
function getFormalIdentifierForDisplay(array $airport): ?string
{
    return getBestIdentifierForLinks($airport);
}

/**
 * Airport name with optional (IDENT) when a formal identifier is configured.
 *
 * @param string $name Display name from config
 * @param array $airport Airport configuration array
 * @return string e.g. "Portland International (KPDX)" or "Ola Airstrip"
 */
function formatAirportNameWithIdentifier(string $name, array $airport): string
{
    $identifier = getFormalIdentifierForDisplay($airport);
    if ($identifier === null) {
        return $name;
    }

    return $name . ' (' . $identifier . ')';
}

/**
 * Meta keywords for airport dashboard pages (comma-separated, not HTML-escaped).
 *
 * @param array $airport Airport configuration array
 * @return string
 */
function buildAirportPageKeywords(array $airport): string
{
    $identifier = getFormalIdentifierForDisplay($airport);
    $parts = [];
    if ($identifier !== null) {
        $parts[] = $identifier;
    }
    $parts[] = $airport['name'];
    $parts[] = 'live airport weathercam';
    $parts[] = 'runway conditions';
    if ($identifier !== null) {
        $parts[] = $identifier . ' weather';
    }
    $parts[] = 'airport weathercam';
    $parts[] = 'pilot weather';
    $parts[] = 'aviation weather';

    return implode(', ', $parts);
}

/**
 * Infer ISO 3166-1 alpha-2 from ICAO letter scheme only (K, C, Y, and US Pacific prefixes).
 *
 * Used only inside {@see getEffectiveIso3166Alpha2ForAirport()} when `iso_country` is missing or invalid.
 * Link rows and bundles use {@see getAviationRegionFromAirport()} after the full ISO pipeline, not this helper.
 *
 * @param string|null $icao ICAO code (e.g., KSPB, CYAV, EGLL)
 * @return string|null Uppercase `US`, `CA`, or `AU` when the prefix convention matches; otherwise null
 */
function inferIso3166Alpha2FromIcaoPrefix(?string $icao): ?string
{
    if ($icao === null || trim($icao) === '') {
        return null;
    }
    $icao = strtoupper(trim($icao));
    $first = $icao[0] ?? '';
    $prefix2 = substr($icao, 0, 2);

    if ($first === 'K') {
        return 'US';
    }
    if (in_array($prefix2, ['PA', 'PH', 'PG', 'PM', 'PW'], true)) {
        return 'US';
    }
    if ($first === 'C') {
        return 'CA';
    }
    if ($first === 'Y') {
        return 'AU';
    }

    return null;
}

/**
 * Effective ISO 3166-1 alpha-2 country for an airport (operator override through geometry and address).
 *
 * Precedence: optional `iso_country` in config → ICAO prefix inference ({@see inferIso3166Alpha2FromIcaoPrefix()}) → FAA (US) →
 * scheduler geometry aggregate (`_country_resolution_geo_iso`) → US/CA from address → null.
 *
 * @param array<string, mixed> $airport Airport configuration (may include merged `_country_resolution_geo_iso`)
 * @return string|null Uppercase alpha-2 or null when unknown
 */
function getEffectiveIso3166Alpha2ForAirport(array $airport): ?string {
    if (isset($airport['iso_country']) && is_string($airport['iso_country'])) {
        $raw = strtoupper(trim($airport['iso_country']));
        if ($raw !== '' && countryResolutionIsValidIso3166Alpha2($raw)) {
            return $raw;
        }
    }

    $fromIcaoPrefix = inferIso3166Alpha2FromIcaoPrefix($airport['icao'] ?? null);
    if ($fromIcaoPrefix !== null) {
        return $fromIcaoPrefix;
    }

    if (!empty($airport['faa']) && is_string($airport['faa'])) {
        return 'US';
    }

    if (array_key_exists('_country_resolution_geo_iso', $airport)) {
        $g = $airport['_country_resolution_geo_iso'];
        if ($g === null) {
            // explicit unknown from aggregate
        } elseif (is_string($g)) {
            $g = strtoupper(trim($g));
            if ($g !== '' && countryResolutionIsValidIso3166Alpha2($g)) {
                return $g;
            }
        }
    }

    $address = $airport['address'] ?? '';
    if (is_string($address) && $address !== '') {
        $usStates = 'AL|AK|AZ|AR|CA|CO|CT|DE|FL|GA|HI|ID|IL|IN|IA|KS|KY|LA|ME|MD|MA|MI|MN|MS|MO|MT|NE|NV|NH|NJ|NM|NY|NC|ND|OH|OK|OR|PA|RI|SC|SD|TN|TX|UT|VT|VA|WA|WV|WI|WY|DC|PR|VI|GU';
        if (preg_match('/,\s*(' . $usStates . ')\s*(?:,|\d|$)/i', $address)) {
            return 'US';
        }
        $caProvinces = 'AB|BC|MB|NB|NL|NS|NT|NU|ON|PE|QC|SK|YT';
        if (preg_match('/,\s*(' . $caProvinces . ')\s*(?:,|\d|$)/i', $address)) {
            return 'CA';
        }
    }

    return null;
}

/**
 * Resolve the ISO 3166-2 admin-1 region for an airport via OurAirports data.
 *
 * Matches the airport's candidate codes (ourairports_ident, icao, faa, config
 * id) against the OurAirports airports.csv identifiers and returns that row's
 * iso_region. Null when no Admin-1 match exists.
 *
 * @param string $airportId Airport config key
 * @param array<string, mixed> $airport Airport configuration
 * @return string|null Uppercase ISO 3166-2 region, or null when unknown
 */
function getEffectiveIso3166RegionForAirport(string $airportId, array $airport): ?string
{
    require_once __DIR__ . '/ourairports/ingest-airports.php';
    require_once __DIR__ . '/airport-ourairports.php';

    $regionByCode = ourAirportsLoadIsoRegionByCode();
    if ($regionByCode === []) {
        return null;
    }

    $country = getEffectiveIso3166Alpha2ForAirport($airport);

    foreach (ourAirportsCacheLookupIdentsForAirport($airportId, $airport) as $candidate) {
        if (!isset($regionByCode[$candidate])) {
            continue;
        }
        $region = $regionByCode[$candidate];
        // Guard against identifier collisions: a code shared with another
        // country's airport must not leak that country's admin-1 region.
        if ($country !== null && !str_starts_with($region, $country . '-')) {
            continue;
        }
        return $region;
    }

    return null;
}

/**
 * Infer aviation link region from full airport config (effective ISO maps to a link bundle id).
 *
 * Uses getEffectiveIso3166Alpha2ForAirport() then {@see aviationLinkRegionFromIso()} (e.g. us, ca, eu, unknown).
 *
 * @param array<string, mixed> $airport Airport config with icao, faa, lat, lon, address, optional iso_country and merged geometry ISO
 * @return string Region id such as us, ca, au, eu, or AVIATION_LINK_REGION_UNKNOWN
 */
function getAviationRegionFromAirport(array $airport): string
{
    return aviationLinkRegionFromIso(getEffectiveIso3166Alpha2ForAirport($airport));
}

/**
 * Get regional weather link for airport dashboard.
 *
 * Returns the primary built-in regional authority URL for the link row, or a manual override.
 *
 * @param array<string, mixed> $airport Airport config with optional regional_weather_url, regional_weather_label
 * @return array{url: string, label: string}|null Link data or null if no regional link applies
 */
function getRegionalWeatherLinkForAirport(array $airport): ?array
{
    if (!empty($airport['regional_weather_url']) && is_string($airport['regional_weather_url'])) {
        return [
            'url' => $airport['regional_weather_url'],
            'label' => aviationRegionRegionalWeatherOverrideLabel($airport),
        ];
    }
    $iso = getEffectiveIso3166Alpha2ForAirport($airport);

    return aviationRegionBuiltInRegionalWeatherSlot(aviationLinkRegionFromIso($iso));
}

/**
 * Built-in external links for dashboard and Public API (data-driven by link region).
 *
 * When the region is unknown, only explicit URL overrides apply. Custom `links` are separate.
 *
 * @param array<string, mixed> $airport Airport configuration
 * @return list<array{label: string, url: string}>
 */
function airportExternalLinksBuildResolvedList(array $airport): array
{
    $linkIdentifier = getBestIdentifierForLinks($airport);
    $iso = getEffectiveIso3166Alpha2ForAirport($airport);
    $regionId = aviationLinkRegionFromIso($iso);

    return aviationRegionResolveBuiltinExternalLinks($airport, $regionId, $linkIdentifier);
}

/**
 * Check if an airport is enabled
 * 
 * Airports are opt-in: they must have `enabled: true` to be active.
 * Defaults to false if the field is missing or not explicitly true.
 * Uses strict boolean check to prevent accidental enabling via truthy values.
 * 
 * @param array $airport Airport configuration array
 * @return bool True if airport is enabled, false otherwise
 */
function isAirportEnabled(array $airport): bool {
    return isset($airport['enabled']) && $airport['enabled'] === true;
}

/**
 * Check if an airport is in maintenance mode
 * 
 * Returns true only if `maintenance` is explicitly set to true.
 * Defaults to false if the field is missing or not explicitly true.
 * Uses strict boolean check to prevent accidental enabling via truthy values.
 * 
 * @param array $airport Airport configuration array
 * @return bool True if airport is in maintenance mode, false otherwise
 */
function isAirportInMaintenance(array $airport): bool {
    return isset($airport['maintenance']) && $airport['maintenance'] === true;
}

/**
 * Validate approximate_heading on a webcam when present or required by airport state.
 *
 * Required when the airport is enabled and not in maintenance. Optional on disabled or
 * maintenance airports; when present, range and type are still validated.
 *
 * @param array $webcam Webcam configuration
 * @param array $airport Parent airport configuration
 * @param string $airportCode Airport identifier for error messages
 * @param int $idx Webcam index for error messages
 * @return array Validation error strings
 */
function validateWebcamApproximateHeading(
    array $webcam,
    array $airport,
    string $airportCode,
    int $idx
): array {
    $errors = [];
    $requiresHeading = isAirportEnabled($airport) && !isAirportInMaintenance($airport);
    $label = "Airport '{$airportCode}' webcam[{$idx}]";

    if ($requiresHeading) {
        if (!array_key_exists('approximate_heading', $webcam)) {
            $errors[] = "{$label} missing required 'approximate_heading' (airport is enabled and not in maintenance)";
            return $errors;
        }
    } elseif (!array_key_exists('approximate_heading', $webcam)) {
        return $errors;
    }

    $heading = $webcam['approximate_heading'];
    if (!is_int($heading) || $heading < 0 || $heading > 360) {
        $errors[] = "{$label} has invalid approximate_heading: must be integer 0-360";
    }

    return $errors;
}

/**
 * Check if an airport is unlisted (hidden from discovery)
 * 
 * Returns true only if `unlisted` is explicitly set to true.
 * Unlisted airports are enabled and process data, but are hidden from:
 * - Airport directory/map
 * - Navigation search
 * - Sitemaps (XML and HTML)
 * - Public API listings
 * 
 * Unlisted airports remain accessible via direct URL.
 * Useful for test sites and new airports being commissioned.
 * 
 * @param array $airport Airport configuration array
 * @return bool True if airport is unlisted, false otherwise
 */
function isAirportUnlisted(array $airport): bool {
    return isset($airport['unlisted']) && $airport['unlisted'] === true;
}

/**
 * Check if an airport has limited availability (off-grid, solar, battery, wind)
 *
 * Returns true only if `limited_availability` is explicitly set to true.
 * When true, shows informational banner instead of outage banner when all data is stale.
 *
 * @param array $airport Airport configuration array
 * @return bool True if airport has limited availability, false otherwise
 */
function isAirportLimitedAvailability(array $airport): bool {
    return isset($airport['limited_availability']) && $airport['limited_availability'] === true;
}

/**
 * Get only enabled airports from configuration
 * 
 * Filters the airports array to return only airports with `enabled: true`.
 * Preserves airport structure and keys.
 * 
 * @param array $config Configuration array with 'airports' key
 * @return array Filtered airports array containing only enabled airports
 */
function getEnabledAirports(array $config): array {
    if (!isset($config['airports']) || !is_array($config['airports'])) {
        return [];
    }
    
    $enabledAirports = [];
    foreach ($config['airports'] as $airportId => $airport) {
        if (isAirportEnabled($airport)) {
            $enabledAirports[$airportId] = $airport;
        }
    }
    
    return $enabledAirports;
}

/**
 * Get only listed (publicly discoverable) airports from configuration
 * 
 * Filters the airports array to return only airports that are:
 * - enabled (enabled: true)
 * - NOT unlisted (unlisted: false or missing)
 * 
 * Use this for public discovery channels: airport directory, map, search,
 * sitemaps, public API listings, and the public counts (homepage stat block,
 * API docs stat). Counts follow the browse set so they cannot drift from it
 * (issue #473).
 *
 * For data processing or direct URL access, use getEnabledAirports() instead.
 * 
 * @param array $config Configuration array with 'airports' key
 * @return array Filtered airports array containing only listed airports
 */
function getListedAirports(array $config): array {
    $enabledAirports = getEnabledAirports($config);
    
    return array_filter($enabledAirports, function ($airport) {
        return !isAirportUnlisted($airport);
    });
}

/**
 * Build a browser-safe subset of an airport config for embedding in page JavaScript.
 *
 * The full airports.json entry contains credentials (push_config.username/password,
 * weather_sources.api_key, bridges.api_key, openweathermap_api_key). This
 * allowlist selects only the fields that airport-dashboard.js actually reads
 * from AIRPORT_DATA. New fields must be added here explicitly; the raw $airport
 * is never serialized.
 *
 * Mirrors the allowlist pattern used by formatAirportDetails() in api/v1/airport.php.
 *
 * @param array $airport Full airport config entry (from airports.json)
 * @return array Browser-safe subset with no credential-shaped fields
 */
function getAirportPageConfig(array $airport): array
{
    $result = [
        'id' => $airport['id'] ?? null,
        'name' => $airport['name'] ?? '',
        'icao' => $airport['icao'] ?? null,
        'iata' => $airport['iata'] ?? null,
        'faa' => $airport['faa'] ?? null,
        'iso_country' => $airport['iso_country'] ?? ($airport['country'] ?? null),
        'lat' => $airport['lat'] ?? null,
        'lon' => $airport['lon'] ?? null,
        'elevation_ft' => $airport['elevation_ft'] ?? null,
        'timezone' => $airport['timezone'] ?? 'UTC',
        'timezone_abbreviation' => $airport['timezone_abbreviation'] ?? null,
        'timezone_offset_hours' => $airport['timezone_offset_hours'] ?? null,
        'weather_refresh_seconds' => isset($airport['weather_refresh_seconds']) ? (int) $airport['weather_refresh_seconds'] : null,
        'webcam_refresh_seconds' => isset($airport['webcam_refresh_seconds']) ? (int) $airport['webcam_refresh_seconds'] : null,
        'maintenance' => !empty($airport['maintenance']),
        'limited_availability' => !empty($airport['limited_availability']),
    ];

    if (in_array($airport['access_type'] ?? null, ['public', 'private'], true)) {
        $result['access_type'] = $airport['access_type'];
        $result['permission_required'] = !empty($airport['permission_required']);
    }

    if (isset($airport['tower_status']) && in_array($airport['tower_status'], ['towered', 'non_towered'], true)) {
        $result['tower_status'] = $airport['tower_status'];
    }

    if (isset($airport['address']) && is_string($airport['address'])) {
        $result['address'] = $airport['address'];
    }

    if (isset($airport['links']) && is_array($airport['links'])) {
        $result['links'] = array_values(array_filter(array_map(function ($link) {
            if (!is_array($link) || empty($link['label']) || empty($link['url'])) {
                return null;
            }
            return [
                'label' => $link['label'],
                'url' => $link['url'],
            ];
        }, $airport['links'])));
    }

    if (isset($airport['runways']) && is_array($airport['runways'])) {
        $result['runways'] = array_values(array_map(function ($runway) {
            return [
                'name' => $runway['name'] ?? '',
                'heading_1' => $runway['heading_1'] ?? null,
                'heading_2' => $runway['heading_2'] ?? null,
            ];
        }, $airport['runways']));
    }

    if (isset($airport['weather_sources']) && is_array($airport['weather_sources'])) {
        $result['weather_sources'] = array_values(array_map(function ($source) {
            // Only METAR station_id is read by dashboard JS; provider-specific
            // IDs for other sources are internal and omitted.
            $type = $source['type'] ?? null;
            $entry = ['type' => $type];
            if ($type === 'metar') {
                $entry['station_id'] = $source['station_id'] ?? null;
            }
            return $entry;
        }, $airport['weather_sources']));
    } else {
        $result['weather_sources'] = [];
    }

    if (isset($airport['webcams']) && is_array($airport['webcams'])) {
        $result['webcams'] = array_values(array_map(function ($cam) {
            return [
                'name' => $cam['name'] ?? '',
                'refresh_seconds' => isset($cam['refresh_seconds']) ? (int) $cam['refresh_seconds'] : null,
                'enabled' => !isset($cam['enabled']) || $cam['enabled'] !== false,
            ];
        }, $airport['webcams']));
    } else {
        $result['webcams'] = [];
    }

    return $result;
}

/**
 * Check if the system is running in single-airport mode
 * 
 * Single-airport mode is triggered when exactly 1 airport is enabled.
 * This simplifies the UI by hiding multi-airport navigation elements.
 * 
 * @return bool True if only 1 airport is enabled, false otherwise
 */
function isSingleAirportMode(): bool {
    static $cachedResult = null;
    
    // Use static cache to avoid repeated config loads in same request
    if ($cachedResult !== null) {
        return $cachedResult;
    }
    
    $config = loadConfig();
    if (!$config) {
        $cachedResult = false;
        return false;
    }
    
    $enabledAirports = getEnabledAirports($config);
    $cachedResult = (count($enabledAirports) === 1);
    
    return $cachedResult;
}

/**
 * Get the single airport ID when in single-airport mode
 * 
 * @return string|null Airport ID if in single-airport mode, null otherwise
 */
function getSingleAirportId(): ?string {
    static $cachedId = null;
    static $cached = false;
    
    if ($cached) {
        return $cachedId;
    }
    
    if (!isSingleAirportMode()) {
        $cached = true;
        $cachedId = null;
        return null;
    }
    
    $config = loadConfig();
    if (!$config) {
        $cached = true;
        $cachedId = null;
        return null;
    }
    
    $enabledAirports = getEnabledAirports($config);
    $cachedId = array_key_first($enabledAirports);
    $cached = true;
    
    return $cachedId;
}

/**
 * Normalize a raw Git SHA to the short (7 character) form used in footers and map tokens.
 *
 * @param string $raw Raw SHA from env, file, or git output
 * @return string Seven-character SHA, or empty string if unusable
 */
function normalizeGitShaShort(string $raw): string {
    $sha = trim($raw);
    if ($sha === '') {
        return '';
    }

    $newlinePos = strpos($sha, "\n");
    if ($newlinePos !== false) {
        $sha = trim(substr($sha, 0, $newlinePos));
    }

    if (strlen($sha) >= 7) {
        return substr($sha, 0, 7);
    }

    return '';
}

/**
 * Path to the deploy SHA file written at container start.
 *
 * Override with AVIATIONWX_DEPLOY_GIT_SHA_FILE for tests.
 *
 * @return string Absolute path under the cache mount (or test override)
 */
function getDeployGitShaFilePath(): string {
    $override = getenv('AVIATIONWX_DEPLOY_GIT_SHA_FILE');
    if (is_string($override) && $override !== '') {
        return $override;
    }

    require_once __DIR__ . '/cache-paths.php';

    return CACHE_DEPLOY_GIT_SHA_FILE;
}

/**
 * Read short deploy SHA from the entrypoint-persisted cache file.
 *
 * @return string Seven-character SHA, or empty string if missing/invalid
 */
function readDeployGitShaFile(): string {
    $path = getDeployGitShaFilePath();
    if (!is_file($path) || !is_readable($path)) {
        return '';
    }

    $raw = @file_get_contents($path);
    if ($raw === false) {
        return '';
    }

    return normalizeGitShaShort($raw);
}

/**
 * Get the current Git commit SHA (short version)
 *
 * Resolution order: GIT_SHA env, cache/.deploy-git-sha (entrypoint), .git/HEAD, git CLI.
 * The cache file keeps CLI/cron workers aligned with Apache when crontab omits GIT_SHA.
 *
 * @return string Short SHA (7 characters) or empty string if unavailable
 */
function getGitSha(): string {
    $fromEnv = normalizeGitShaShort((string) (getenv('GIT_SHA') ?: ''));
    if ($fromEnv !== '') {
        return $fromEnv;
    }

    $fromFile = readDeployGitShaFile();
    if ($fromFile !== '') {
        return $fromFile;
    }

    $gitHead = __DIR__ . '/.git/HEAD';
    if (file_exists($gitHead)) {
        $headContent = @file_get_contents($gitHead);
        if ($headContent) {
            // Handle ref: refs/heads/main format
            if (preg_match('/^ref: (.+)$/', trim($headContent), $matches)) {
                $refFile = __DIR__ . '/.git/' . trim($matches[1]);
                if (file_exists($refFile)) {
                    $sha = trim(@file_get_contents($refFile));
                    if ($sha && strlen($sha) >= 7) {
                        return substr($sha, 0, 7);
                    }
                }
            } else {
                // Direct SHA in HEAD (detached HEAD state)
                $sha = trim($headContent);
                if ($sha && strlen($sha) >= 7) {
                    return substr($sha, 0, 7);
                }
            }
        }
    }

    // Use --short=7 to match GitHub's short SHA display
    if (function_exists('shell_exec')) {
        $sha = @shell_exec('cd ' . escapeshellarg(__DIR__) . ' && git rev-parse --short=7 HEAD 2>/dev/null');
        if ($sha) {
            $sha = trim($sha);
            if (strlen($sha) >= 7) {
                return substr($sha, 0, 7);
            } elseif (strlen($sha) > 0) {
                // @ suppresses non-critical git failures; null-checked below
                $fullSha = @shell_exec('cd ' . escapeshellarg(__DIR__) . ' && git rev-parse HEAD 2>/dev/null');
                if ($fullSha) {
                    $fullSha = trim($fullSha);
                    if (strlen($fullSha) >= 7) {
                        return substr($fullSha, 0, 7);
                    }
                }
            }
        }
    }

    return '';
}

/**
 * Find similar airports to a given airport code
 * 
 * Uses fuzzy matching to find airports that might be what the user was looking for.
 * Returns airports sorted by similarity (best matches first).
 * 
 * @param string $searchCode The airport code the user searched for
 * @param array $config The airport configuration array
 * @param int $maxResults Maximum number of suggestions to return (default: 5)
 * @return array Array of airport suggestions with 'id', 'icao', 'name', 'address', and 'similarity_score'
 */
function findSimilarAirports(string $searchCode, array $config, int $maxResults = 5): array {
    if (empty($searchCode) || !isset($config['airports']) || !is_array($config['airports'])) {
        return [];
    }
    
    $searchCode = strtoupper(trim($searchCode));
    $suggestions = [];
    
    foreach ($config['airports'] as $airportId => $airport) {
        // Guard against null to prevent PHP 8.1+ deprecation warning
        $icao = (isset($airport['icao']) && !empty($airport['icao'])) ? strtoupper(trim((string)$airport['icao'])) : '';
        if (empty($icao)) {
            continue;
        }
        
        $score = 0;
        
        // Exact match (case-insensitive)
        if ($icao === $searchCode) {
            $score = 1000; // Highest priority
        } 
        // Check if search code is contained in ICAO or vice versa
        elseif (stripos($icao, $searchCode) !== false || stripos($searchCode, $icao) !== false) {
            $score = 500;
        }
        // Calculate Levenshtein distance for similarity
        else {
            $distance = levenshtein($searchCode, $icao);
            $maxLength = max(strlen($searchCode), strlen($icao));
            if ($maxLength > 0) {
                // Convert distance to similarity score (0-100, higher is better)
                $similarity = (1 - ($distance / $maxLength)) * 100;
                $score = max(0, $similarity);
            }
        }
        
        // Bonus points for same length
        if (strlen($icao) === strlen($searchCode)) {
            $score += 10;
        }
        
        // Bonus points if both start with same letter (common for US airports starting with K)
        if (strlen($searchCode) > 0 && strlen($icao) > 0 && 
            strtoupper($searchCode[0]) === strtoupper($icao[0])) {
            $score += 5;
        }
        
        // Only include if there's some similarity
        if ($score > 0) {
            $suggestions[] = [
                'id' => $airportId,
                'icao' => $icao,
                'name' => $airport['name'] ?? 'Unknown Airport',
                'address' => $airport['address'] ?? '',
                'similarity_score' => $score
            ];
        }
    }
    
    // Sort by similarity score (descending)
    usort($suggestions, function($a, $b) {
        return $b['similarity_score'] <=> $a['similarity_score'];
    });
    
    // Return top results
    return array_slice($suggestions, 0, $maxResults);
}

/**
 * Download and cache OurAirports data (ICAO, IATA, FAA codes)
 *
 * Identity JSON is built by scripts/fetch-ourairports-bulk.php from raw airports.csv on disk.
 * This reader never performs HTTP requests.
 *
 * @param bool $forceRefresh Re-read identity JSON from disk airports.csv when available
 * @return array|null Array with 'icao', 'iata', and 'faa' keys, each containing arrays of codes, or null on error
 */
function getOurAirportsData(bool $forceRefresh = false): ?array {
    if (!defined('CACHE_OURAIRPORTS_FILE')) {
        require_once __DIR__ . '/cache-paths.php';
    }
    require_once __DIR__ . '/ourairports/ingest-airports.php';

    $cacheFile = CACHE_OURAIRPORTS_FILE;

    if ($forceRefresh || ourAirportsIdentityCacheIsStale()) {
        if (is_readable(CACHE_OURAIRPORTS_AIRPORTS_CSV)) {
            ingestOurAirportsIdentityFromDisk();
        }
    }

    if (!is_readable($cacheFile)) {
        return null;
    }

    $cacheAge = time() - filemtime($cacheFile);
    $cached = @json_decode((string) @file_get_contents($cacheFile), true);
    if (!is_array($cached) || !isset($cached['icao'], $cached['iata'], $cached['faa'])) {
        return null;
    }

    if ($cacheAge >= OURAIRPORTS_BULK_HARD_MAX_AGE) {
        aviationwx_log('warning', 'OurAirports identity cache exceeds hard max age', [
            'age_seconds' => $cacheAge,
            'max_age_seconds' => OURAIRPORTS_BULK_HARD_MAX_AGE,
        ], 'app');
    }

    return $cached;
}

/**
 * Download and cache ICAO airport codes list from GitHub
 * 
 * Downloads from lxndrblz/Airports repository (CC-BY-SA-4.0 license)
 * Source: https://github.com/lxndrblz/Airports
 * Caches the list locally to avoid repeated downloads
 * 
 * NOTE: This function is deprecated in favor of getOurAirportsData() which provides
 * more comprehensive data. Kept for backward compatibility.
 * 
 * @param bool $forceRefresh Force refresh even if cache exists
 * @return array|null Array of ICAO codes (uppercase) or null on error
 * @deprecated Use getOurAirportsData() instead for better coverage
 */
function getIcaoAirportList(bool $forceRefresh = false): ?array {
    $cacheFile = __DIR__ . '/../cache/icao_airports.json';
    $cacheMaxAge = 30 * 24 * 3600; // 30 days
    
    // Check cache first (unless forcing refresh)
    if (!$forceRefresh && file_exists($cacheFile)) {
        $cacheAge = time() - filemtime($cacheFile);
        if ($cacheAge < $cacheMaxAge) {
            // Use @ to suppress errors for non-critical cache file operations
            // We handle failures explicitly with null checks and fallbacks below
            $cached = @json_decode(@file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }
    }
    
    // Download from GitHub
    try {
        // GitHub raw URL for the airports CSV
        $csvUrl = 'https://raw.githubusercontent.com/lxndrblz/Airports/main/airports.csv';
        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'method' => 'GET',
                'header' => 'User-Agent: AviationWX/1.0',
                'ignore_errors' => true
            ]
        ]);
        
        $csvContent = @file_get_contents($csvUrl, false, $context);
        if ($csvContent === false) {
            aviationwx_log('warning', 'failed to download ICAO list', [], 'app');
            // Return cached version if available, even if stale
            if (file_exists($cacheFile)) {
                // Use @ to suppress errors for non-critical cache file operations
            // We handle failures explicitly with null checks and fallbacks below
            $cached = @json_decode(@file_get_contents($cacheFile), true);
                if (is_array($cached)) {
                    return $cached;
                }
            }
            return null;
        }
        
        // Parse CSV and extract ICAO codes
        $icaoCodes = [];
        $lines = explode("\n", $csvContent);
        $headerSkipped = false;
        
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) {
                continue;
            }
            
            // Skip header line
            if (!$headerSkipped) {
                $headerSkipped = true;
                continue;
            }
            
            // Parse CSV line (handle quoted fields)
            $fields = str_getcsv($line);
            if (count($fields) >= 2) {
                // ICAO code is typically in the second column (index 1)
                // Format: IATA,ICAO,Name,...
                $icao = strtoupper(trim($fields[1] ?? ''));
                if (!empty($icao) && preg_match('/^[A-Z0-9]{3,4}$/', $icao)) {
                    $icaoCodes[$icao] = true; // Use as associative array for fast lookup
                }
            }
        }
        
        // Convert to simple array of codes
        $icaoCodes = array_keys($icaoCodes);
        
        // Save to cache
        $cacheDir = dirname($cacheFile);
        if (!is_dir($cacheDir)) {
            // Use @ to suppress errors for non-critical directory creation
            // We handle failures explicitly with error checks below
            @mkdir($cacheDir, 0755, true);
        }
        @file_put_contents($cacheFile, json_encode($icaoCodes, JSON_PRETTY_PRINT));
        
        aviationwx_log('info', 'ICAO airport list downloaded and cached', ['count' => count($icaoCodes)], 'app');
        return $icaoCodes;
        
    } catch (Exception $e) {
        aviationwx_log('error', 'error downloading ICAO list', ['error' => $e->getMessage()], 'app');
        // Return cached version if available
        if (file_exists($cacheFile)) {
            // Use @ to suppress errors for non-critical cache file operations
            // We handle failures explicitly with null checks and fallbacks below
            $cached = @json_decode(@file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        return null;
    }
}

/**
 * Check if an ICAO code is a valid, real airport
 * 
 * Validates against:
 * 1. Our own airport config (fastest, most reliable)
 * 2. Cached OurAirports data (comprehensive, 40,000+ airports)
 * 3. Cached lookup results (APCu)
 * 4. Legacy ICAO airport list from GitHub (fallback)
 * 5. METAR data availability (fallback, only if lists unavailable)
 * 
 * @param string $icaoCode The ICAO code to validate (e.g., "KSPB")
 * @param array|null $config Optional config array (if already loaded, pass it to avoid reloading)
 * @return bool True if the ICAO code is a real airport, false otherwise
 */
function isValidRealAirport(string $icaoCode, ?array $config = null): bool {
    if (empty($icaoCode)) {
        return false;
    }
    
    $icaoCode = strtoupper(trim($icaoCode));
    
    // First, check our own config (fastest and most reliable)
    if ($config === null) {
        $config = loadConfig();
    }
    
    if ($config !== null && isset($config['airports'])) {
        foreach ($config['airports'] as $airportId => $airport) {
            // Guard against null to prevent PHP 8.1+ deprecation warning
            $airportIcao = (isset($airport['icao']) && !empty($airport['icao'])) ? strtoupper(trim((string)$airport['icao'])) : '';
            if ($airportIcao === $icaoCode) {
                return true; // Found in our config - definitely a real airport
            }
        }
    }
    
    // Check APCu cache for previous lookups
    $cacheKey = 'icao_valid_' . $icaoCode;
    if (function_exists('apcu_fetch')) {
        $cached = apcu_fetch($cacheKey);
        if ($cached !== false) {
            return (bool)$cached;
        }
    }
    
    // Check against OurAirports data (preferred, more comprehensive)
    $ourairportsData = getOurAirportsData();
    if ($ourairportsData !== null && isset($ourairportsData['icao']) && is_array($ourairportsData['icao'])) {
        $isValid = in_array($icaoCode, $ourairportsData['icao'], true);
        
        // Cache the result for 30 days (airports don't change often)
        if (function_exists('apcu_store')) {
            apcu_store($cacheKey, $isValid, 2592000); // 30 day cache
        }
        
        return $isValid;
    }
    
    // Fallback to legacy ICAO list (for backward compatibility)
    $icaoList = getIcaoAirportList();
    if ($icaoList !== null && is_array($icaoList)) {
        $isValid = in_array($icaoCode, $icaoList, true);
        
        // Cache the result for 30 days (airports don't change often)
        if (function_exists('apcu_store')) {
            apcu_store($cacheKey, $isValid, 2592000); // 30 day cache
        }
        
        return $isValid;
    }
    
    // Fallback: Try to validate by checking if METAR data exists for this airport
    // Only use this if the ICAO list is unavailable
    $isValid = false;
    
    try {
        // Use Aviation Weather Center's METAR endpoint (free, public)
        // This is a lightweight check - we just verify the airport has weather reporting
        $context = stream_context_create([
            'http' => [
                'timeout' => 3, // 3 second timeout
                'method' => 'GET',
                'header' => 'User-Agent: AviationWX/1.0',
                'ignore_errors' => true
            ]
        ]);
        
        // Try to fetch METAR data for this airport
        // Aviation Weather Center METAR endpoint
        $metarUrl = 'https://aviationweather.gov/api/data/metar?ids=' . urlencode($icaoCode) . '&format=json';
        $response = @file_get_contents($metarUrl, false, $context);
        
        if ($response !== false) {
            $data = json_decode($response, true);
            // If we get valid data back (not empty, not error), it's a real airport
            if (is_array($data) && !empty($data)) {
                $isValid = true;
            }
        }
        
    } catch (Exception $e) {
        // If lookup fails, we can't verify - default to false
        // This is conservative: we only say it's valid if we can confirm it
        $isValid = false;
    }
    
    // Cache the result for 7 days (airports don't change often)
    if (function_exists('apcu_store')) {
        apcu_store($cacheKey, $isValid, 604800); // 7 day cache
    }
    
    return $isValid;
}

/**
 * Check if an ICAO code format is valid (syntactic validation only)
 * 
 * This checks format only, not whether the airport actually exists.
 * Use isValidRealAirport() to check if it's a real airport.
 * 
 * ICAO codes are 3-4 alphanumeric characters, typically uppercase letters.
 * 
 * @param string $icaoCode The ICAO code to validate
 * @return bool True if valid format (3-4 alphanumeric characters), false otherwise
 * @deprecated Use isValidIdentifierFormat($code, 'icao') from airport-identifiers.php instead
 */
function isValidIcaoFormat(string $icaoCode): bool {
    return isValidIdentifierFormat($icaoCode, 'icao');
}

/**
 * Check if an IATA code format is valid (syntactic validation only)
 * 
 * IATA codes are exactly 3 uppercase letters, used primarily for commercial aviation.
 * 
 * @param string $iataCode The IATA code to validate
 * @return bool True if valid format (exactly 3 uppercase letters), false otherwise
 * @deprecated Use isValidIdentifierFormat($code, 'iata') from airport-identifiers.php instead
 */
function isValidIataFormat(string $iataCode): bool {
    return isValidIdentifierFormat($iataCode, 'iata');
}

/**
 * Check if an FAA identifier format is valid (syntactic validation only)
 * 
 * FAA identifiers are 3-4 alphanumeric characters and can start with numbers.
 * Used for US airports, including small private fields.
 * 
 * Examples: "03S", "KSPB", "PDX"
 * 
 * @param string $faaId The FAA identifier to validate
 * @return bool True if valid format (3-4 alphanumeric characters), false otherwise
 * @deprecated Use isValidIdentifierFormat($code, 'faa') from airport-identifiers.php instead
 */
function isValidFaaFormat(string $faaId): bool {
    return isValidIdentifierFormat($faaId, 'faa');
}

/**
 * Check if an IATA code is a valid, real airport code
 * 
 * Validates against OurAirports data (comprehensive, 40,000+ airports).
 * 
 * @param string $iataCode The IATA code to validate (e.g., "PDX")
 * @return bool True if the IATA code is a real airport code, false otherwise
 */
function isValidRealIataCode(string $iataCode): bool {
    if (empty($iataCode)) {
        return false;
    }
    
    $iataCode = strtoupper(trim($iataCode));
    
    // Check format first
    if (!isValidIataFormat($iataCode)) {
        return false;
    }
    
    // Check APCu cache for previous lookups
    $cacheKey = 'iata_valid_' . $iataCode;
    if (function_exists('apcu_fetch')) {
        $cached = apcu_fetch($cacheKey);
        if ($cached !== false) {
            return (bool)$cached;
        }
    }
    
    // Check against OurAirports data
    $ourairportsData = getOurAirportsData();
    if ($ourairportsData !== null && isset($ourairportsData['iata']) && is_array($ourairportsData['iata'])) {
        $isValid = in_array($iataCode, $ourairportsData['iata'], true);
        
        // Cache the result for 30 days
        if (function_exists('apcu_store')) {
            apcu_store($cacheKey, $isValid, 2592000); // 30 day cache
        }
        
        return $isValid;
    }
    
    return false;
}

/**
 * Check if an FAA identifier is a valid, real airport code
 * 
 * Validates against OurAirports data (comprehensive, 40,000+ airports).
 * FAA identifiers are stored in the gps_code field in OurAirports.
 * 
 * @param string $faaCode The FAA identifier to validate (e.g., "03S", "KSPB")
 * @return bool True if the FAA identifier is a real airport code, false otherwise
 */
function isValidRealFaaCode(string $faaCode): bool {
    if (empty($faaCode)) {
        return false;
    }
    
    $faaCode = strtoupper(trim($faaCode));
    
    // Check format first
    if (!isValidFaaFormat($faaCode)) {
        return false;
    }
    
    // Check APCu cache for previous lookups
    $cacheKey = 'faa_valid_' . $faaCode;
    if (function_exists('apcu_fetch')) {
        $cached = apcu_fetch($cacheKey);
        if ($cached !== false) {
            return (bool)$cached;
        }
    }
    
    // Check against OurAirports data
    $ourairportsData = getOurAirportsData();
    if ($ourairportsData !== null && isset($ourairportsData['faa']) && is_array($ourairportsData['faa'])) {
        $isValid = in_array($faaCode, $ourairportsData['faa'], true);
        
        // Cache the result for 30 days
        if (function_exists('apcu_store')) {
            apcu_store($cacheKey, $isValid, 2592000); // 30 day cache
        }
        
        return $isValid;
    }
    
    return false;
}

/**
 * Get ICAO code from IATA code using OurAirports data
 * 
 * NOTE: This function is now defined in airport-identifiers.php (required at top of this file).
 * The implementation has been moved there to centralize airport identifier logic.
 * 
 * @param string $iataCode The IATA code to look up (e.g., "PDX")
 * @return string|null The corresponding ICAO code (e.g., "KPDX") or null if not found
 */
// Function implementation moved to lib/airport-identifiers.php

/**
 * Get ICAO code from FAA identifier using OurAirports data
 * 
 * NOTE: This function is now defined in airport-identifiers.php (required at top of this file).
 * The implementation has been moved there to centralize airport identifier logic.
 * 
 * @param string $faaCode The FAA identifier to look up (e.g., "PDX")
 * @return string|null The corresponding ICAO code (e.g., "KPDX") or null if not found
 */
// Function implementation moved to lib/airport-identifiers.php

/**
 * Check if a custom identifier format is valid (syntactic validation only)
 * 
 * Custom identifiers are used for informal airports without official codes.
 * Format: lowercase alphanumeric with hyphens, 3-50 characters.
 * 
 * Examples: "sandy-river", "private-strip-1"
 * 
 * @param string $customId The custom identifier to validate
 * @return bool True if valid format, false otherwise
 */
function isValidCustomIdentifierFormat(string $customId): bool {
    if (empty($customId)) {
        return false;
    }
    $customId = strtolower(trim($customId));
    // Must start and end with alphanumeric, can contain hyphens in middle
    return preg_match('/^[a-z0-9]([a-z0-9-]{1,48}[a-z0-9])?$/', $customId) === 1 && 
           strlen($customId) >= 3 && 
           strlen($customId) <= 50;
}

/**
 * Comprehensive structure validation for airports.json
 * 
 * Validates the entire structure of airports.json including:
 * - Config section
 * - Required fields
 * - Field types and ranges
 * - Coordinates
 * - Runways
 * - Frequencies
 * - Services
 * - Weather sources
 * - Webcams (including push config)
 * - Links
 * 
 * @param array $config The configuration array to validate
 * @return array Array with 'valid' (bool), 'errors' (array), and optional 'warnings' (array)
 */
function validateAirportsJsonStructure(array $config): array {
    $errors = [];
    $warnings = [];
    
    // Validate global config section if present
    if (isset($config['config'])) {
        if (!is_array($config['config'])) {
            $errors[] = "'config' must be an object/dictionary";
        } else {
            $cfg = $config['config'];
            
            if (isset($cfg['default_timezone']) && !is_string($cfg['default_timezone'])) {
                $errors[] = "config.default_timezone must be a string";
            }
            
            if (isset($cfg['base_domain'])) {
                if (!is_string($cfg['base_domain']) || strpos($cfg['base_domain'], '.') === false) {
                    $errors[] = "config.base_domain must be a valid domain string";
                }
            }
            
            // Validate public IP addresses
            if (isset($cfg['public_ip'])) {
                if (!is_string($cfg['public_ip']) || !filter_var($cfg['public_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $errors[] = "config.public_ip must be a valid IPv4 address";
                }
            }
            
            if (isset($cfg['public_ipv6'])) {
                if (!is_string($cfg['public_ipv6']) || !filter_var($cfg['public_ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $errors[] = "config.public_ipv6 must be a valid IPv6 address";
                }
            }
            
            // Validate upload hostname
            if (isset($cfg['upload_hostname'])) {
                if (!is_string($cfg['upload_hostname']) || empty($cfg['upload_hostname'])) {
                    $errors[] = "config.upload_hostname must be a non-empty string";
                } elseif (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*[a-zA-Z0-9]$/', $cfg['upload_hostname'])) {
                    $errors[] = "config.upload_hostname must be a valid hostname";
                }
            }

            // Optional TCP port map: config.network_ports (UFW/deploy scripts, ProFTPD, sshd SFTP, fail2ban).
            if (array_key_exists('host_firewall', $cfg)) {
                $errors[] = 'config.host_firewall is not a valid key; TCP ports are configured in config.network_ports';
            }
            if (isset($cfg['network_ports'])) {
                // JSON objects decode to associative arrays; JSON arrays decode to list arrays - reject lists.
                if (!is_array($cfg['network_ports']) || array_is_list($cfg['network_ports'])) {
                    $errors[] = 'config.network_ports must be an object';
                } else {
                    $np = $cfg['network_ports'];
                    $prefix = 'config.network_ports';
                    $npIntKeys = [
                        'http', 'https', 'ftp_control', 'ftps_explicit_tls', 'sftp',
                        'ftp_passive_min', 'ftp_passive_max', 'ssh', 'ftps_alt',
                    ];
                    foreach ($npIntKeys as $hk) {
                        if (!array_key_exists($hk, $np)) {
                            continue;
                        }
                        $hv = $np[$hk];
                        if ($hv === null) {
                            continue;
                        }
                        if (!is_int($hv)) {
                            $errors[] = "{$prefix}.{$hk} must be an integer (or null)";
                        } elseif ($hv < 1 || $hv > 65535) {
                            $errors[] = "{$prefix}.{$hk} must be between 1 and 65535";
                        }
                    }
                    $pmin = $np['ftp_passive_min'] ?? null;
                    $pmax = $np['ftp_passive_max'] ?? null;
                    if ($pmin !== null && $pmax !== null && is_int($pmin) && is_int($pmax) && $pmin >= $pmax) {
                        $errors[] = "{$prefix}.ftp_passive_min must be less than ftp_passive_max";
                    }
                    $fc = $np['ftp_control'] ?? null;
                    $fa = $np['ftps_alt'] ?? null;
                    if ($fc !== null && $fa !== null && is_int($fc) && is_int($fa) && $fc === $fa) {
                        $errors[] = "{$prefix}.ftps_alt must differ from ftp_control";
                    }
                }
            }
            
            // Validate dynamic DNS refresh interval
            if (isset($cfg['dynamic_dns_refresh_seconds'])) {
                if (!is_int($cfg['dynamic_dns_refresh_seconds'])) {
                    $errors[] = "config.dynamic_dns_refresh_seconds must be an integer";
                } elseif ($cfg['dynamic_dns_refresh_seconds'] < 0) {
                    $errors[] = "config.dynamic_dns_refresh_seconds must be >= 0 (0 = disabled)";
                } elseif ($cfg['dynamic_dns_refresh_seconds'] > 0 && $cfg['dynamic_dns_refresh_seconds'] < 60) {
                    $errors[] = "config.dynamic_dns_refresh_seconds must be >= 60 seconds when enabled (or 0 to disable)";
                }
            }

            if (isset($cfg['dynamic_dns_accelerated_refresh_seconds'])) {
                if (!is_int($cfg['dynamic_dns_accelerated_refresh_seconds'])) {
                    $errors[] = 'config.dynamic_dns_accelerated_refresh_seconds must be an integer';
                } elseif ($cfg['dynamic_dns_accelerated_refresh_seconds'] < 0) {
                    $errors[] = 'config.dynamic_dns_accelerated_refresh_seconds must be >= 0';
                } elseif ($cfg['dynamic_dns_accelerated_refresh_seconds'] > 0
                    && $cfg['dynamic_dns_accelerated_refresh_seconds'] < 60) {
                    $errors[] = 'config.dynamic_dns_accelerated_refresh_seconds must be >= 60 when enabled';
                }
            }

            $errors = array_merge($errors, validateUploadCapabilitiesConfig($cfg));

            // Optional global allowlist for push FTP/SFTP inbox debris cleanup (union with per-push-camera allowed_extensions)
            if (isset($cfg['push_upload_allowed_extensions'])) {
                if (!is_array($cfg['push_upload_allowed_extensions'])) {
                    $errors[] = 'config.push_upload_allowed_extensions must be an array';
                } elseif ($cfg['push_upload_allowed_extensions'] === []) {
                    $errors[] = 'config.push_upload_allowed_extensions must be non-empty when set (omit the key to use defaults)';
                } else {
                    $master = push_upload_master_image_extensions();
                    $masterList = implode(', ', $master);
                    foreach ($cfg['push_upload_allowed_extensions'] as $ext) {
                        if (!is_string($ext)) {
                            $errors[] = 'config.push_upload_allowed_extensions entries must be strings';
                            break;
                        }
                        $e = strtolower(ltrim(trim((string) $ext), '.'));
                        if (!in_array($e, $master, true)) {
                            $errors[] = "config.push_upload_allowed_extensions: invalid extension '{$ext}' (allowed: {$masterList})";
                        }
                    }
                }
            }

            if (isset($cfg['cleanup_push_upload_debris_max_age_seconds'])) {
                $v = $cfg['cleanup_push_upload_debris_max_age_seconds'];
                if (!is_int($v)) {
                    $errors[] = 'config.cleanup_push_upload_debris_max_age_seconds must be an integer';
                } elseif (
                    $v < MIN_CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS
                    || $v > MAX_CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS
                ) {
                    $errors[] = sprintf(
                        'config.cleanup_push_upload_debris_max_age_seconds must be between %d and %d seconds',
                        MIN_CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS,
                        MAX_CLEANUP_PUSH_UPLOAD_DEBRIS_MAX_AGE_SECONDS
                    );
                }
            }
            
            // Validate staleness thresholds (3-tier model)
            $stalenessKeys = [
                'stale_warning_seconds' => MIN_STALE_WARNING_SECONDS,
                'stale_error_seconds' => MIN_STALE_ERROR_SECONDS,
                'stale_failclosed_seconds' => MIN_STALE_FAILCLOSED_SECONDS,
                'limited_availability_outage_seconds' => MIN_LIMITED_AVAILABILITY_OUTAGE_SECONDS,
                'metar_stale_warning_seconds' => MIN_STALE_WARNING_SECONDS,
                'metar_stale_error_seconds' => MIN_STALE_ERROR_SECONDS,
                'metar_stale_failclosed_seconds' => MIN_STALE_FAILCLOSED_SECONDS,
                'notam_stale_warning_seconds' => MIN_STALE_WARNING_SECONDS,
                'notam_stale_error_seconds' => MIN_STALE_ERROR_SECONDS,
                'notam_stale_failclosed_seconds' => MIN_STALE_FAILCLOSED_SECONDS,
            ];
            
            foreach ($stalenessKeys as $key => $minValue) {
                if (isset($cfg[$key])) {
                    if (!is_int($cfg[$key]) || $cfg[$key] < $minValue) {
                        $errors[] = "config.{$key} must be an integer >= {$minValue} seconds";
                    }
                }
            }
            
            // Validate staleness ordering (warning < error < failclosed) for each category
            $stalenessCategories = [
                '' => ['stale_warning_seconds', 'stale_error_seconds', 'stale_failclosed_seconds'],
                'metar_' => ['metar_stale_warning_seconds', 'metar_stale_error_seconds', 'metar_stale_failclosed_seconds'],
                'notam_' => ['notam_stale_warning_seconds', 'notam_stale_error_seconds', 'notam_stale_failclosed_seconds'],
            ];
            
            foreach ($stalenessCategories as $prefix => $keys) {
                $warning = $cfg[$keys[0]] ?? null;
                $error = $cfg[$keys[1]] ?? null;
                $failclosed = $cfg[$keys[2]] ?? null;
                
                if ($warning !== null && $error !== null && $warning >= $error) {
                    $errors[] = "config.{$keys[0]} must be less than {$keys[1]}";
                }
                if ($error !== null && $failclosed !== null && $error >= $failclosed) {
                    $errors[] = "config.{$keys[1]} must be less than {$keys[2]}";
                }
            }
            
            if (isset($cfg['webcam_refresh_default'])) {
                if (!is_int($cfg['webcam_refresh_default']) || $cfg['webcam_refresh_default'] < 1) {
                    $errors[] = "config.webcam_refresh_default must be a positive integer";
                }
            }

            if (isset($cfg['cache_file_max_size_mb'])) {
                if (!is_int($cfg['cache_file_max_size_mb'])
                    || $cfg['cache_file_max_size_mb'] < 1
                    || $cfg['cache_file_max_size_mb'] > 100) {
                    $errors[] = 'config.cache_file_max_size_mb must be an integer between 1 and 100';
                }
            }
            
            if (isset($cfg['weather_refresh_default'])) {
                if (!is_int($cfg['weather_refresh_default']) || $cfg['weather_refresh_default'] < 1) {
                    $errors[] = "config.weather_refresh_default must be a positive integer";
                }
            }
            
            if (isset($cfg['metar_refresh_seconds'])) {
                if (!is_int($cfg['metar_refresh_seconds']) || $cfg['metar_refresh_seconds'] < 60) {
                    $errors[] = "config.metar_refresh_seconds must be an integer >= 60 (METAR updates are hourly)";
                }
            }
            
            // Validate format generation flags
            if (isset($cfg['webcam_generate_webp'])) {
                if (!is_bool($cfg['webcam_generate_webp'])) {
                    $errors[] = "config.webcam_generate_webp must be a boolean (true or false)";
                }
            }
            
            // Validate webcam history settings
            // New time-based settings (preferred)
            if (isset($cfg['webcam_history_retention_hours'])) {
                if (!is_numeric($cfg['webcam_history_retention_hours']) || $cfg['webcam_history_retention_hours'] < 0) {
                    $errors[] = "config.webcam_history_retention_hours must be a non-negative number";
                }
            }
            
            if (isset($cfg['webcam_history_default_hours'])) {
                if (!is_int($cfg['webcam_history_default_hours']) || $cfg['webcam_history_default_hours'] < 1) {
                    $errors[] = "config.webcam_history_default_hours must be a positive integer";
                }
            }
            
            if (isset($cfg['webcam_history_preset_hours'])) {
                if (!is_array($cfg['webcam_history_preset_hours'])) {
                    $errors[] = "config.webcam_history_preset_hours must be an array";
                } else {
                    foreach ($cfg['webcam_history_preset_hours'] as $preset) {
                        if (!is_int($preset) || $preset < 1) {
                            $errors[] = "config.webcam_history_preset_hours must contain only positive integers";
                            break;
                        }
                    }
                }
            }
            
            // Legacy setting (deprecated but still supported)
            if (isset($cfg['webcam_history_max_frames'])) {
                if (!is_int($cfg['webcam_history_max_frames']) || $cfg['webcam_history_max_frames'] < 1) {
                    $errors[] = "config.webcam_history_max_frames must be a positive integer";
                }
            }
            
            // Validate webcam_variant_heights (global default)
            if (isset($cfg['webcam_variant_heights'])) {
                if (!is_array($cfg['webcam_variant_heights'])) {
                    $errors[] = "config.webcam_variant_heights must be an array";
                } else {
                    foreach ($cfg['webcam_variant_heights'] as $height) {
                        $height = (int)$height;
                        if ($height < 1 || $height > 5000) {
                            $errors[] = "config.webcam_variant_heights must contain integers between 1 and 5000";
                            break;
                        }
                    }
                }
            }
            
            // Validate faa_crop_margins (global default for FAA profile)
            if (isset($cfg['faa_crop_margins'])) {
                $marginErrors = validateCropMargins($cfg['faa_crop_margins'], 'config.faa_crop_margins');
                $errors = array_merge($errors, $marginErrors);
            }
            
            // Validate default_preferences
            if (isset($cfg['default_preferences'])) {
                $prefErrors = validateDefaultPreferences($cfg['default_preferences'], 'config');
                $errors = array_merge($errors, $prefErrors);
            }
            
            // =========================================================================
            // Client Version Management Settings
            // =========================================================================
            
            // dead_man_switch_days: Days without update before cleanup triggers (0 = disabled)
            if (isset($cfg['dead_man_switch_days'])) {
                if (!is_int($cfg['dead_man_switch_days']) || $cfg['dead_man_switch_days'] < 0) {
                    $errors[] = "config.dead_man_switch_days must be a non-negative integer (0 = disabled)";
                }
            }
            
            // stuck_client_cleanup: Inject cleanup for clients stuck on old code
            if (isset($cfg['stuck_client_cleanup'])) {
                if (!is_bool($cfg['stuck_client_cleanup'])) {
                    $errors[] = "config.stuck_client_cleanup must be a boolean (true or false)";
                }
            }
            
            // =========================================================================
            // Worker Pool Settings
            // =========================================================================
            
            // weather_worker_pool_size: Number of concurrent weather fetch workers
            if (isset($cfg['weather_worker_pool_size'])) {
                if (!is_int($cfg['weather_worker_pool_size']) || $cfg['weather_worker_pool_size'] < 1) {
                    $errors[] = "config.weather_worker_pool_size must be a positive integer";
                }
            }
            
            // webcam_worker_pool_size: Number of concurrent webcam fetch workers
            if (isset($cfg['webcam_worker_pool_size'])) {
                if (!is_int($cfg['webcam_worker_pool_size']) || $cfg['webcam_worker_pool_size'] < 1) {
                    $errors[] = "config.webcam_worker_pool_size must be a positive integer";
                }
            }
            
            // worker_timeout_seconds: Maximum time for a single worker task
            if (isset($cfg['worker_timeout_seconds'])) {
                if (!is_int($cfg['worker_timeout_seconds']) || $cfg['worker_timeout_seconds'] < 1) {
                    $errors[] = "config.worker_timeout_seconds must be a positive integer";
                }
            }
            
            // =========================================================================
            // Scheduler Settings
            // =========================================================================
            
            // minimum_refresh_seconds: Minimum allowed refresh interval
            if (isset($cfg['minimum_refresh_seconds'])) {
                if (!is_int($cfg['minimum_refresh_seconds']) || $cfg['minimum_refresh_seconds'] < 1) {
                    $errors[] = "config.minimum_refresh_seconds must be a positive integer";
                }
            }
            
            // scheduler_config_reload_seconds: How often scheduler reloads config
            if (isset($cfg['scheduler_config_reload_seconds'])) {
                if (!is_int($cfg['scheduler_config_reload_seconds']) || $cfg['scheduler_config_reload_seconds'] < 1) {
                    $errors[] = "config.scheduler_config_reload_seconds must be a positive integer";
                }
            }
            
            // =========================================================================
            // NOTAM Settings
            // =========================================================================
            
            // notam_refresh_seconds: How often to refresh NOTAM data
            if (isset($cfg['notam_refresh_seconds'])) {
                if (!is_int($cfg['notam_refresh_seconds']) || $cfg['notam_refresh_seconds'] < 60) {
                    $errors[] = "config.notam_refresh_seconds must be an integer >= 60";
                }
            }
            
            // notam_cache_ttl_seconds: How long to cache NOTAM data
            if (isset($cfg['notam_cache_ttl_seconds'])) {
                if (!is_int($cfg['notam_cache_ttl_seconds']) || $cfg['notam_cache_ttl_seconds'] < 60) {
                    $errors[] = "config.notam_cache_ttl_seconds must be an integer >= 60";
                }
            }
            
            // notam_worker_pool_size: Number of concurrent NOTAM fetch workers
            if (isset($cfg['notam_worker_pool_size'])) {
                if (!is_int($cfg['notam_worker_pool_size']) || $cfg['notam_worker_pool_size'] < 1) {
                    $errors[] = "config.notam_worker_pool_size must be a positive integer";
                } elseif ($cfg['notam_worker_pool_size'] > 1) {
                    $warnings[] = 'config.notam_worker_pool_size > 1 rarely improves NOTAM refresh: NMS allows 1 req/s, '
                        . 'and the scheduler enqueues at most NOTAM_SCHEDULER_MAX_ENQUEUE_PER_LOOP (1) new worker '
                        . 'per tick. Extra pool slots only overlap parse/cache work with in-flight workers. '
                        . 'Keep at 1 unless profiling shows a benefit.';
                }
            }

            // station_power_worker_pool_size: concurrent station power fetch workers
            if (isset($cfg['station_power_worker_pool_size'])) {
                if (!is_int($cfg['station_power_worker_pool_size']) || $cfg['station_power_worker_pool_size'] < 1) {
                    $errors[] = "config.station_power_worker_pool_size must be a positive integer";
                }
            }

            // station_power_refresh_seconds: dashboard poll interval for /api/station-power.php (default in constants)
            if (isset($cfg['station_power_refresh_seconds'])) {
                if (!is_int($cfg['station_power_refresh_seconds']) || $cfg['station_power_refresh_seconds'] < 60) {
                    $errors[] = "config.station_power_refresh_seconds must be an integer >= 60";
                }
            }
            
            // notam_api_client_id: FAA NOTAM API client ID (string)
            if (isset($cfg['notam_api_client_id'])) {
                if (!is_string($cfg['notam_api_client_id'])) {
                    $errors[] = "config.notam_api_client_id must be a string";
                }
            }
            
            // notam_api_client_secret: FAA NOTAM API client secret (string)
            if (isset($cfg['notam_api_client_secret'])) {
                if (!is_string($cfg['notam_api_client_secret'])) {
                    $errors[] = "config.notam_api_client_secret must be a string";
                }
            }
            
            // notam_api_base_url: FAA NOTAM API base URL
            if (isset($cfg['notam_api_base_url'])) {
                if (!is_string($cfg['notam_api_base_url']) || 
                    (strpos($cfg['notam_api_base_url'], 'http://') !== 0 && 
                     strpos($cfg['notam_api_base_url'], 'https://') !== 0)) {
                    $errors[] = "config.notam_api_base_url must be a valid HTTP/HTTPS URL";
                }
            }
            
            // =========================================================================
            // Public API Settings
            // =========================================================================
            if (isset($cfg['public_api'])) {
                $apiErrors = validatePublicApiConfig($cfg['public_api']);
                $errors = array_merge($errors, $apiErrors);
            }

            $probeErrors = validateUploadHealthProbeConfig($config);
            if ($probeErrors !== []) {
                $errors = array_merge($errors, $probeErrors);
            }
        }
    }
    
    // Check root structure
    if (!isset($config['airports'])) {
        $errors[] = "Missing 'airports' key at root level";
        return ['valid' => false, 'errors' => $errors, 'warnings' => $warnings];
    }
    
    if (!is_array($config['airports'])) {
        $errors[] = "'airports' must be an object/dictionary";
        return ['valid' => false, 'errors' => $errors, 'warnings' => $warnings];
    }
    
    if (empty($config['airports'])) {
        $warnings[] = "No airports configured";
    }
    
    // Helper functions
    $validateFrequency = function($freq) {
        if (!is_string($freq)) {
            return false;
        }
        $f = floatval($freq);
        return $f >= 118.0 && $f <= 136.975;
    };
    
    $validateUrl = function($url) {
        if (!is_string($url) || empty($url)) {
            return false;
        }
        return strpos($url, 'http://') === 0 || 
               strpos($url, 'https://') === 0 || 
               strpos($url, 'rtsp://') === 0 || 
               strpos($url, 'rtsps://') === 0;
    };
    
    // Helper to validate logo URLs - accepts full URLs or local paths
    // Local paths must start with / and have a valid image extension
    $validateLogoUrl = function($url) use ($validateUrl) {
        if (!is_string($url) || empty($url)) {
            return false;
        }
        // Accept full URLs
        if ($validateUrl($url)) {
            return true;
        }
        // Accept local paths starting with / (e.g., /partner-logos/logo.jpg)
        if (strpos($url, '/') === 0) {
            // Validate it has a reasonable image extension
            $ext = strtolower(pathinfo($url, PATHINFO_EXTENSION));
            return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg']);
        }
        return false;
    };
    
    // Helper to validate METAR station - must be a valid ICAO code
    // Valid formats:
    //   - Standard ICAO: 4 uppercase letters (e.g., KSEA, EGLL, CYYZ)
    //   - US pseudo-ICAO: K + 3 alphanumeric (e.g., K56S, K03S) for small US airports
    $validateMetarStation = function($station, $airportCode) use (&$errors) {
        if (!is_string($station) || empty($station)) {
            return false;
        }
        
        $station = strtoupper(trim($station));
        
        // Standard ICAO: exactly 4 uppercase letters
        $isStandardIcao = preg_match('/^[A-Z]{4}$/', $station) === 1;
        // US pseudo-ICAO: K prefix + 3 alphanumeric (for small US airports like K56S)
        $isUsPseudoIcao = preg_match('/^K[A-Z0-9]{3}$/', $station) === 1;
        
        if (!$isStandardIcao && !$isUsPseudoIcao) {
            $detectedType = detectIdentifierType($station);
            
            if ($detectedType === 'iata') {
                $errors[] = "Airport '{$airportCode}' has invalid metar_station: '{$station}' is an IATA code (3 letters). METAR stations require ICAO codes (e.g., KSEA)";
            } elseif (strlen($station) === 3 && preg_match('/^[A-Z0-9]{3}$/', $station)) {
                $errors[] = "Airport '{$airportCode}' has invalid metar_station: '{$station}' appears to be an FAA identifier. Use the ICAO equivalent (e.g., K{$station} for US airports)";
            } else {
                $errors[] = "Airport '{$airportCode}' has invalid metar_station: '{$station}' is not a valid ICAO code (must be 4 letters, or K + 3 alphanumeric for US)";
            }
            return false;
        }
        
        return true;
    };
    
    // Track identifiers for uniqueness checks (case-insensitive)
    $nameMap = []; // name => [airportIds]
    $icaoMap = []; // icao => [airportIds]
    $iataMap = []; // iata => [airportIds]
    $faaMap = [];  // faa => [airportIds]
    
    // Validate each airport
    foreach ($config['airports'] as $airportCode => $airport) {
        if (!is_array($airport)) {
            $errors[] = "Airport '{$airportCode}' must be an object";
            continue;
        }
        
        // Reject uppercase letters to prevent case sensitivity bugs in file paths
        if (preg_match('/[A-Z]/', $airportCode)) {
            $errors[] = "Airport key '{$airportCode}' contains uppercase letters (must be lowercase)";
        }
        
        // Required fields
        $requiredFields = ['name', 'lat', 'lon', 'access_type', 'tower_status'];
        foreach ($requiredFields as $field) {
            if (!isset($airport[$field])) {
                $errors[] = "Airport '{$airportCode}' missing required field: '{$field}'";
            }
        }
        
        // Validate access_type
        if (isset($airport['access_type'])) {
            $accessType = $airport['access_type'];
            if (!in_array($accessType, ['public', 'private'], true)) {
                $errors[] = "Airport '{$airportCode}' has invalid access_type: '{$accessType}' (must be 'public' or 'private')";
            }
            
            // If private, permission_required must be set
            if ($accessType === 'private' && !isset($airport['permission_required'])) {
                $errors[] = "Airport '{$airportCode}' with access_type 'private' must have permission_required field set";
            }
        }
        
        // Validate permission_required (only relevant for private airports)
        if (isset($airport['permission_required'])) {
            $permissionRequired = $airport['permission_required'];
            if (!is_bool($permissionRequired)) {
                $errors[] = "Airport '{$airportCode}' permission_required must be a boolean (true or false)";
            }
            // Warn if permission_required is set but access_type is not private
            if (isset($airport['access_type']) && $airport['access_type'] !== 'private') {
                $errors[] = "Airport '{$airportCode}' has permission_required set but access_type is not 'private'";
            }
        }
        
        // Validate tower_status
        if (isset($airport['tower_status'])) {
            $towerStatus = $airport['tower_status'];
            if (!in_array($towerStatus, ['towered', 'non_towered'], true)) {
                $errors[] = "Airport '{$airportCode}' has invalid tower_status: '{$towerStatus}' (must be 'towered' or 'non_towered')";
            }
        }
        
        // Validate limited_availability when present (optional; must be boolean if set)
        if (isset($airport['limited_availability']) && !is_bool($airport['limited_availability'])) {
            $errors[] = "Airport '{$airportCode}' has invalid limited_availability: must be boolean (true or false)";
        }
        if (isset($airport['limited_availability_outage_seconds'])) {
            $val = $airport['limited_availability_outage_seconds'];
            if (!is_numeric($val) || (int)$val < MIN_LIMITED_AVAILABILITY_OUTAGE_SECONDS) {
                $errors[] = "Airport '{$airportCode}' limited_availability_outage_seconds must be integer >= " . MIN_LIMITED_AVAILABILITY_OUTAGE_SECONDS;
            }
        }

        // station_power (optional): facility power telemetry; requires limited_availability
        // Same shared helper the runtime validator calls, so the two cannot
        // drift. A maintenance airport's bad block downgrades to a warning
        // instead of failing the whole structure validation.
        $stationPowerValidation = validateStationPowerBlock($airport, $airportCode);
        $errors = array_merge($errors, $stationPowerValidation['errors']);
        $warnings = array_merge($warnings, $stationPowerValidation['warnings']);
        
        // Track airport name for uniqueness (case-insensitive)
        if (isset($airport['name']) && is_string($airport['name'])) {
            $nameKey = strtolower(trim($airport['name']));
            if (!isset($nameMap[$nameKey])) {
                $nameMap[$nameKey] = [];
            }
            $nameMap[$nameKey][] = $airportCode;
        }
        
        // Identifiers (icao, iata, faa) are optional - if not set, airport ID is used as identifier
        // No validation required - airport can have no identifiers and use airport ID only
        
        // Validate ICAO format (note: real airport validation is separate) and track for uniqueness
        if (isset($airport['icao'])) {
            if (!isValidIcaoFormat($airport['icao'])) {
                $errors[] = "Airport '{$airportCode}' has invalid ICAO code format: '{$airport['icao']}' (must be 3-4 alphanumeric characters)";
            } else {
                // Guard against null to prevent PHP 8.1+ deprecation warning
                $icaoKey = strtoupper(trim((string)$airport['icao']));
                if (!isset($icaoMap[$icaoKey])) {
                    $icaoMap[$icaoKey] = [];
                }
                $icaoMap[$icaoKey][] = $airportCode;
            }
        }
        
        // Validate IATA format (optional) and track for uniqueness
        if (isset($airport['iata']) && $airport['iata'] !== null && is_string($airport['iata'])) {
            if (!isValidIataFormat($airport['iata'])) {
                $errors[] = "Airport '{$airportCode}' has invalid IATA code format: '{$airport['iata']}' (must be exactly 3 uppercase letters)";
            } else {
                // Type check ensures $airport['iata'] is string, preventing PHP 8.1+ deprecation warnings
                $iataKey = strtoupper(trim($airport['iata']));
                if (!isset($iataMap[$iataKey])) {
                    $iataMap[$iataKey] = [];
                }
                $iataMap[$iataKey][] = $airportCode;
            }
        }
        
        // Validate FAA format (optional) and track for uniqueness
        if (isset($airport['faa']) && $airport['faa'] !== null && is_string($airport['faa'])) {
            if (!isValidFaaFormat($airport['faa'])) {
                $errors[] = "Airport '{$airportCode}' has invalid FAA identifier format: '{$airport['faa']}' (must be 3-4 alphanumeric characters)";
            } else {
                // Type check ensures $airport['faa'] is string, preventing PHP 8.1+ deprecation warnings
                $faaKey = strtoupper(trim($airport['faa']));
                if (!isset($faaMap[$faaKey])) {
                    $faaMap[$faaKey] = [];
                }
                $faaMap[$faaKey][] = $airportCode;
            }
        }

        if (array_key_exists('ourairports_ident', $airport)) {
            $oaIdent = $airport['ourairports_ident'];
            if ($oaIdent === null) {
                // Treat as unset
            } elseif (!is_string($oaIdent)) {
                $errors[] = "Airport '{$airportCode}' ourairports_ident must be a string";
            } elseif (trim($oaIdent) === '') {
                $errors[] = "Airport '{$airportCode}' ourairports_ident must not be empty when set";
            } elseif (!isValidOurAirportsIdentFormat($oaIdent)) {
                $errors[] = "Airport '{$airportCode}' has invalid ourairports_ident: '{$oaIdent}' "
                    . '(use OurAirports ident, e.g. US-4027, CYAV, ID35)';
            }
        }

        if (array_key_exists('ourairports_id', $airport)) {
            $oaId = $airport['ourairports_id'];
            if ($oaId === null) {
                // Treat as unset
            } elseif (is_bool($oaId)) {
                $errors[] = "Airport '{$airportCode}' ourairports_id must be a positive integer";
            } elseif (filter_var($oaId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $errors[] = "Airport '{$airportCode}' ourairports_id must be a positive integer";
            } else {
                $oaIdent = $airport['ourairports_ident'] ?? null;
                $hasValidIdent = is_string($oaIdent)
                    && trim($oaIdent) !== ''
                    && isValidOurAirportsIdentFormat($oaIdent);
                if (!$hasValidIdent) {
                    $errors[] = "Airport '{$airportCode}' ourairports_id requires ourairports_ident";
                }
            }
        }

        validateConfigRunwayFields($airportCode, $airport, $errors, $warnings);

        if (array_key_exists('iso_country', $airport) && $airport['iso_country'] !== null) {
            if (!is_string($airport['iso_country'])) {
                $errors[] = "Airport '{$airportCode}' iso_country must be a string (ISO 3166-1 alpha-2)";
            } elseif (trim($airport['iso_country']) === '' || !countryResolutionIsValidIso3166Alpha2($airport['iso_country'])) {
                $errors[] = "Airport '{$airportCode}' iso_country must be a valid ISO 3166-1 alpha-2 code (two letters)";
            }
        }
        
        // Validate coordinates
        if (isset($airport['lat'])) {
            $lat = $airport['lat'];
            if (!is_numeric($lat) || $lat < -90 || $lat > 90) {
                $errors[] = "Airport '{$airportCode}' has invalid latitude: {$lat}";
            }
        }
        
        if (isset($airport['lon'])) {
            $lon = $airport['lon'];
            if (!is_numeric($lon) || $lon < -180 || $lon > 180) {
                $errors[] = "Airport '{$airportCode}' has invalid longitude: {$lon}";
            }
        }
        
        // Validate numeric fields
        foreach (['elevation_ft'] as $field) {
            if (isset($airport[$field])) {
                $val = $airport[$field];
                if (!is_numeric($val) || $val < 0) {
                    $errors[] = "Airport '{$airportCode}' has invalid {$field}: {$val} (must be non-negative number)";
                }
            }
        }
        
        // Validate refresh intervals (must be integer >= 5 seconds)
        if (isset($airport['weather_refresh_seconds'])) {
            $val = $airport['weather_refresh_seconds'];
            if (!validateRefreshInterval($val, 5)) {
                $errors[] = "Airport '{$airportCode}' has invalid weather_refresh_seconds: {$val} (must be integer >= 5 seconds)";
            }
        }
        
        if (isset($airport['webcam_refresh_seconds'])) {
            $val = $airport['webcam_refresh_seconds'];
            if (!validateRefreshInterval($val, 5)) {
                $errors[] = "Airport '{$airportCode}' has invalid webcam_refresh_seconds: {$val} (must be integer >= 5 seconds)";
            }
        }

        if (isset($airport['station_power_refresh_seconds'])) {
            $val = $airport['station_power_refresh_seconds'];
            if (!is_int($val) || $val < 60) {
                $errors[] = "Airport '{$airportCode}' has invalid station_power_refresh_seconds: {$val} (must be integer >= 60 seconds)";
            }
        }
        
        // Validate airport-level staleness thresholds (3-tier model)
        $airportStalenessKeys = [
            'stale_warning_seconds' => MIN_STALE_WARNING_SECONDS,
            'stale_error_seconds' => MIN_STALE_ERROR_SECONDS,
            'stale_failclosed_seconds' => MIN_STALE_FAILCLOSED_SECONDS,
        ];
        
        foreach ($airportStalenessKeys as $key => $minValue) {
            if (isset($airport[$key])) {
                if (!is_int($airport[$key]) || $airport[$key] < $minValue) {
                    $errors[] = "Airport '{$airportCode}' has invalid {$key}: must be integer >= {$minValue} seconds";
                }
            }
        }
        
        // Validate staleness ordering at airport level
        $warning = $airport['stale_warning_seconds'] ?? null;
        $error = $airport['stale_error_seconds'] ?? null;
        $failclosed = $airport['stale_failclosed_seconds'] ?? null;
        
        if ($warning !== null && $error !== null && $warning >= $error) {
            $errors[] = "Airport '{$airportCode}': stale_warning_seconds must be less than stale_error_seconds";
        }
        if ($error !== null && $failclosed !== null && $error >= $failclosed) {
            $errors[] = "Airport '{$airportCode}': stale_error_seconds must be less than stale_failclosed_seconds";
        }
        
        // Validate webcam history settings (per-airport overrides)
        // New time-based settings (preferred)
        if (isset($airport['webcam_history_retention_hours'])) {
            if (!is_numeric($airport['webcam_history_retention_hours']) || $airport['webcam_history_retention_hours'] < 0) {
                $errors[] = "Airport '{$airportCode}' has invalid webcam_history_retention_hours: must be a non-negative number";
            }
        }
        
        if (isset($airport['webcam_history_default_hours'])) {
            if (!is_int($airport['webcam_history_default_hours']) || $airport['webcam_history_default_hours'] < 1) {
                $errors[] = "Airport '{$airportCode}' has invalid webcam_history_default_hours: must be a positive integer";
            }
        }
        
        if (isset($airport['webcam_history_preset_hours'])) {
            if (!is_array($airport['webcam_history_preset_hours'])) {
                $errors[] = "Airport '{$airportCode}' has invalid webcam_history_preset_hours: must be an array";
            } else {
                foreach ($airport['webcam_history_preset_hours'] as $preset) {
                    if (!is_int($preset) || $preset < 1) {
                        $errors[] = "Airport '{$airportCode}' has invalid webcam_history_preset_hours: must contain only positive integers";
                        break;
                    }
                }
            }
        }
        
        // Legacy setting (deprecated but still supported)
        if (isset($airport['webcam_history_max_frames'])) {
            if (!is_int($airport['webcam_history_max_frames']) || $airport['webcam_history_max_frames'] < 1) {
                $errors[] = "Airport '{$airportCode}' has invalid webcam_history_max_frames: must be a positive integer";
            }
        }
        
        // Validate webcam_variant_heights (per-airport override)
        if (isset($airport['webcam_variant_heights'])) {
            if (!is_array($airport['webcam_variant_heights'])) {
                $errors[] = "Airport '{$airportCode}' webcam_variant_heights must be an array";
            } else {
                foreach ($airport['webcam_variant_heights'] as $height) {
                    $height = (int)$height;
                    if ($height < 1 || $height > 5000) {
                        $errors[] = "Airport '{$airportCode}' webcam_variant_heights must contain integers between 1 and 5000";
                        break;
                    }
                }
            }
        }
        
        // Validate default_preferences (per-airport overrides)
        if (isset($airport['default_preferences'])) {
            $prefErrors = validateDefaultPreferences($airport['default_preferences'], "Airport '{$airportCode}'");
            $errors = array_merge($errors, $prefErrors);
        }
        
        // Validate timezone
        if (isset($airport['timezone'])) {
            if (!is_string($airport['timezone']) || empty($airport['timezone'])) {
                $errors[] = "Airport '{$airportCode}' has invalid timezone: must be non-empty string";
            }
        }
        
        // Validate URLs
        if (isset($airport['airnav_url']) && !$validateUrl($airport['airnav_url'])) {
            $errors[] = "Airport '{$airportCode}' has invalid airnav_url: must be a valid URL";
        }
        if (isset($airport['faa_weather_url']) && !$validateUrl($airport['faa_weather_url'])) {
            $errors[] = "Airport '{$airportCode}' has invalid faa_weather_url: must be a valid URL";
        }
        if (isset($airport['foreflight_url'])) {
            // ForeFlight uses deeplink scheme (foreflightmobile://maps/search?q=), validate separately
            // Accepts ICAO, IATA, or FAA codes
            $foreflightUrl = trim($airport['foreflight_url']);
            if (!preg_match('/^foreflightmobile:\/\/maps\/search\?q=[A-Z0-9]+$/', $foreflightUrl)) {
                $errors[] = "Airport '{$airportCode}' has invalid foreflight_url: must be in format 'foreflightmobile://maps/search?q={identifier}'";
            }
        }
        
        // Validate METAR station (must be valid ICAO code)
        if (isset($airport['metar_station'])) {
            $validateMetarStation($airport['metar_station'], $airportCode);
        }
        
        // Validate runways
        if (isset($airport['runways'])) {
            if (!is_array($airport['runways'])) {
                $errors[] = "Airport '{$airportCode}' runways must be an array";
            } else {
                foreach ($airport['runways'] as $idx => $runway) {
                    if (!is_array($runway)) {
                        $errors[] = "Airport '{$airportCode}' runway[{$idx}] must be an object";
                    } else {
                        if (!isset($runway['name']) || !is_string($runway['name'])) {
                            $errors[] = "Airport '{$airportCode}' runway[{$idx}] missing or invalid 'name' field";
                        }
                        if (isset($runway['heading_1'])) {
                            $h1 = $runway['heading_1'];
                            if (!is_int($h1) || $h1 < 0 || $h1 > 360) {
                                $errors[] = "Airport '{$airportCode}' runway[{$idx}] has invalid heading_1: {$h1} (must be 0-360)";
                            }
                        }
                        if (isset($runway['heading_2'])) {
                            $h2 = $runway['heading_2'];
                            if (!is_int($h2) || $h2 < 0 || $h2 > 360) {
                                $errors[] = "Airport '{$airportCode}' runway[{$idx}] has invalid heading_2: {$h2} (must be 0-360)";
                            }
                        }
                    }
                }
            }
        }
        
        // Validate frequencies
        if (isset($airport['frequencies'])) {
            if (!is_array($airport['frequencies'])) {
                $errors[] = "Airport '{$airportCode}' frequencies must be an object";
            } else {
                foreach ($airport['frequencies'] as $freqName => $freqValue) {
                    if (!$validateFrequency($freqValue)) {
                        $errors[] = "Airport '{$airportCode}' frequency '{$freqName}' has invalid value: '{$freqValue}' (must be 118.0-136.975)";
                    }
                }
            }
        }
        
        // Validate services
        if (isset($airport['services'])) {
            if (!is_array($airport['services'])) {
                $errors[] = "Airport '{$airportCode}' services must be an object";
            } else {
                // Define allowed service fields (strict validation)
                $allowedServiceFields = ['fuel', 'repairs_available'];
                
                // Check for unknown fields and reject them
                foreach ($airport['services'] as $key => $value) {
                    if (!in_array($key, $allowedServiceFields)) {
                        $errors[] = "Airport '{$airportCode}' services has unknown field '{$key}'. Allowed fields: " . implode(', ', $allowedServiceFields);
                    }
                }
                
                // Validate known fields
                if (isset($airport['services']['fuel'])) {
                    if (!is_string($airport['services']['fuel'])) {
                        $errors[] = "Airport '{$airportCode}' service 'fuel' must be a string, got: " . gettype($airport['services']['fuel']);
                    }
                }
                
                if (isset($airport['services']['repairs_available'])) {
                    if (!is_bool($airport['services']['repairs_available'])) {
                        $errors[] = "Airport '{$airportCode}' service 'repairs_available' must be a boolean, got: " . gettype($airport['services']['repairs_available']);
                    }
                }
            }
        }
        
        // Validate weather_sources array (current spec)
        if (isset($airport['weather_sources'])) {
            if (!is_array($airport['weather_sources'])) {
                $errors[] = "Airport '{$airportCode}' weather_sources must be an array";
            } else {
                $validTypes = ['tempest', 'ambient', 'weatherlink_v2', 'weatherlink_v1', 'pwsweather', 'synopticdata', 'metar', 'nws', 'aviationwx_api', 'awosnet', 'swob_auto', 'swob_man', 'dyaconlive', 'davis_weatherlink_live', 'tempest_udp', 'davis_weatherlink_ip', 'mqtt', 'wifilogger', 'madis_hfmetar'];
                foreach ($airport['weather_sources'] as $idx => $ws) {
                    $label = "weather_sources[{$idx}]";
                    if (!is_array($ws)) {
                        $errors[] = "Airport '{$airportCode}' {$label} must be an object";
                        continue;
                    }
                    if (!isset($ws['type'])) {
                        $errors[] = "Airport '{$airportCode}' {$label} missing 'type' field";
                        continue;
                    }
                    if (!in_array($ws['type'], $validTypes)) {
                        $errors[] = "Airport '{$airportCode}' {$label} has invalid type: '{$ws['type']}' (must be one of: " . implode(', ', $validTypes) . ")";
                        continue;
                    }
                    $wsType = $ws['type'];
                    if ($wsType === 'tempest') {
                        if (!isset($ws['station_id'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (tempest) missing 'station_id'";
                        }
                        if (!isset($ws['api_key'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (tempest) missing 'api_key'";
                        }
                    } elseif ($wsType === 'ambient') {
                        if (!isset($ws['api_key'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (ambient) missing 'api_key'";
                        }
                        if (!isset($ws['application_key'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (ambient) missing 'application_key'";
                        }
                    } elseif ($wsType === 'weatherlink_v2') {
                        if (!isset($ws['api_key'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (weatherlink_v2) missing 'api_key'";
                        }
                        if (!isset($ws['api_secret'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (weatherlink_v2) missing 'api_secret'";
                        }
                        if (!isset($ws['station_id'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (weatherlink_v2) missing 'station_id'";
                        }
                    } elseif ($wsType === 'weatherlink_v1') {
                        if (!isset($ws['device_id'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (weatherlink_v1) missing 'device_id'";
                        }
                        if (!isset($ws['api_token'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (weatherlink_v1) missing 'api_token'";
                        }
                    } elseif ($wsType === 'pwsweather') {
                        if (!isset($ws['station_id'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (pwsweather) missing 'station_id'";
                        }
                        if (!isset($ws['client_id'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (pwsweather) missing 'client_id'";
                        }
                        if (!isset($ws['client_secret'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (pwsweather) missing 'client_secret'";
                        }
                    } elseif ($wsType === 'synopticdata') {
                        if (!isset($ws['station_id'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (synopticdata) missing 'station_id'";
                        }
                        if (!isset($ws['api_token'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (synopticdata) missing 'api_token'";
                        }
                    } elseif ($wsType === 'nws') {
                        if (!isset($ws['station_id']) || $ws['station_id'] === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (nws) missing 'station_id'";
                        } elseif (!preg_match('/^[A-Za-z0-9]{3,4}$/', trim($ws['station_id']))) {
                            $errors[] = "Airport '{$airportCode}' {$label} (nws) invalid 'station_id' format (3-4 char ICAO)";
                        }
                    } elseif ($wsType === 'aviationwx_api') {
                        // A whitespace-only base_url passes the empty check
                        // but never fetches: buildUrl() finds no host, or
                        // builds a URL with a literal space in it. Treat
                        // trim-to-empty as missing and reject any value
                        // containing whitespace outright.
                        if (!isset($ws['base_url']) || !is_string($ws['base_url']) || trim($ws['base_url']) === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (aviationwx_api) missing 'base_url'";
                        } elseif (preg_match('/\s/', $ws['base_url'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (aviationwx_api) invalid 'base_url' (no whitespace allowed)";
                        }
                        // airport_id picks the peer route (/api/v1/airports/{id}/weather).
                        // AviationWXAPIAdapter::buildUrl() fails closed when it is missing or
                        // malformed, so the source would never fetch. The config
                        // validation pass (scripts/validate-airports-json.php) catches this
                        // before the config reaches production. Validate the raw value,
                        // untrimmed, with the same charset the adapter and the peer router accept.
                        if (!isset($ws['airport_id']) || !is_string($ws['airport_id']) || $ws['airport_id'] === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (aviationwx_api) missing 'airport_id'";
                        } elseif (!preg_match('/^[a-zA-Z0-9-]+$/D', $ws['airport_id'])) {
                            $errors[] = "Airport '{$airportCode}' {$label} (aviationwx_api) invalid 'airport_id' format (alphanumeric and hyphen only)";
                        }
                    } elseif ($wsType === 'awosnet') {
                        if (!isset($ws['station_id']) || $ws['station_id'] === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (awosnet) missing 'station_id'";
                        } elseif (!preg_match('/^[a-z0-9]{2,20}$/', strtolower(trim($ws['station_id'])))) {
                            $errors[] = "Airport '{$airportCode}' {$label} (awosnet) invalid 'station_id' format (lowercase alphanumeric, 2-20 chars)";
                        }
                    } elseif ($wsType === 'swob_auto' || $wsType === 'swob_man') {
                        if (!isset($ws['station_id']) || $ws['station_id'] === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} ({$wsType}) missing 'station_id'";
                        } elseif (!preg_match('/^[A-Za-z]{4}$/', trim($ws['station_id']))) {
                            $errors[] = "Airport '{$airportCode}' {$label} ({$wsType}) invalid 'station_id' format (4-letter ICAO code)";
                        }
                    } elseif ($wsType === 'dyaconlive') {
                        if (!isset($ws['station_id']) || $ws['station_id'] === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (dyaconlive) missing 'station_id'";
                        } else {
                            $stationId = $ws['station_id'];
                            $validStationId = (is_int($stationId) && $stationId > 0)
                                || (is_string($stationId) && ctype_digit(trim($stationId)) && (int) trim($stationId) > 0);
                            if (!$validStationId) {
                                $errors[] = "Airport '{$airportCode}' {$label} (dyaconlive) invalid 'station_id' (positive integer required)";
                            }
                        }
                        if (!isset($ws['username']) || !is_string($ws['username']) || trim($ws['username']) === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (dyaconlive) missing 'username'";
                        }
                        if (!isset($ws['password']) || !is_string($ws['password']) || $ws['password'] === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (dyaconlive) missing 'password'";
                        }
                        if (!isset($airport['elevation_ft']) || !is_numeric($airport['elevation_ft'])) {
                            $warnings[] = "Airport '{$airportCode}' {$label} (dyaconlive): missing airport elevation_ft; pressure will be omitted";
                        }
                    } elseif ($wsType === 'madis_hfmetar') {
                        // MADIS is only used when the ASOS is co-located with the field (operator policy).
                        $airportIcao = isset($airport['icao']) ? strtoupper(trim((string) $airport['icao'])) : '';
                        if ($airportIcao === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (madis_hfmetar) requires airport 'icao' (co-located ASOS only)";
                        }
                        if (!isset($ws['station_id']) || !is_string($ws['station_id']) || trim($ws['station_id']) === '') {
                            $errors[] = "Airport '{$airportCode}' {$label} (madis_hfmetar) missing 'station_id'";
                        } elseif ($airportIcao !== '' && strtoupper(trim($ws['station_id'])) !== $airportIcao) {
                            $errors[] = "Airport '{$airportCode}' {$label} (madis_hfmetar) station_id '{$ws['station_id']}' must match airport icao '{$airportIcao}' (co-located ASOS only)";
                        }
                    }
                    // Cache-backed bridge types: fields + bridges[].id binding in validateBridgeConfig()
                    // metar: station_id optional (nearby_stations can provide fallback)

                    $operatorErrors = validateConfigOperator(
                        $ws,
                        "Airport '{$airportCode}' {$label}"
                    );
                    $errors = array_merge($errors, $operatorErrors);
                }
            }
        }
        
        // Validate webcams
        if (isset($airport['webcams'])) {
            if (!is_array($airport['webcams'])) {
                $errors[] = "Airport '{$airportCode}' webcams must be an array";
            } else {
                foreach ($airport['webcams'] as $idx => $webcam) {
                    if (!is_array($webcam)) {
                        $errors[] = "Airport '{$airportCode}' webcam[{$idx}] must be an object";
                    } else {
                        if (isset($webcam['enabled']) && !is_bool($webcam['enabled'])) {
                            $errors[] = "Airport '{$airportCode}' webcam[{$idx}] enabled must be a boolean";
                        }

                        // Reserved UI slots: no pull URL / push_config required (matches scheduler skip)
                        $skipAcquisitionValidation = webcamIsDisabledPlaceholder($webcam);

                        // Still reject unknown top-level keys so typos cannot slip through (e.g. refesh_seconds)
                        if ($skipAcquisitionValidation) {
                            $allowedDisabledWebcamFields = [
                                'api_key', 'approximate_heading', 'base_url', 'crop_margins',
                                'enabled', 'name', 'operator', 'push_config', 'refresh_seconds', 'rtsp_fetch_timeout',
                                'rtsp_max_runtime', 'rtsp_transport', 'timeout_seconds', 'transcode_timeout',
                                'type', 'url', 'variant_heights',
                                'stale_failclosed_seconds',
                            ];
                            foreach ($webcam as $key => $_val) {
                                if (!in_array($key, $allowedDisabledWebcamFields, true)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (disabled placeholder) has unknown field '{$key}'. Allowed fields: "
                                        . implode(', ', $allowedDisabledWebcamFields);
                                }
                            }
                        }

                        if (!$skipAcquisitionValidation) {
                            $webcamType = $webcam['type'] ?? 'http';

                            // Drift parity with the runtime gate (#565): an
                            // explicit type outside the production allow-list
                            // is a typo, and rtsp_transport is optional but
                            // value-checked when present. Push cameras route
                            // on push_config and skip both, matching runtime.
                            if (!webcamIsPush($webcam)) {
                                if (!webcamTypeIsAllowed($webcam)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] has invalid type '{$webcam['type']}'";
                                }
                                if (!webcamIsRtspTransportValid($webcam)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] has invalid rtsp_transport: must be tcp or udp";
                                }
                            }

                        if (webcamIsPush($webcam)) {
                            // Define allowed fields for push cameras
                            $allowedPushWebcamFields = [
                                'name', 'type', 'push_config', 'refresh_seconds', 'variant_heights',
                                'crop_margins', 'enabled', 'approximate_heading', 'operator',
                                'stale_failclosed_seconds',
                            ];
                            
                            // Check for unknown fields in push webcam
                            foreach ($webcam as $key => $value) {
                                if (!in_array($key, $allowedPushWebcamFields)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (push type) has unknown field '{$key}'. Allowed fields: " . implode(', ', $allowedPushWebcamFields);
                                }
                            }
                            
                            if (!isset($webcam['push_config'])) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (push type) missing 'push_config'";
                            } else {
                                $pushConfig = $webcam['push_config'];
                                if (!is_array($pushConfig)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] push_config must be an object";
                                } else {
                                    // Note: 'protocol' is deprecated (both FTP and SFTP always enabled)
                                    // allowed_extensions is optional: omit it to inherit the master
                                    // image list (push_upload_master_image_extensions()), matching
                                    // the shared push validator the runtime gate uses.
                                    $requiredPushFields = ['username', 'password'];
                                    foreach ($requiredPushFields as $field) {
                                        if (!isset($pushConfig[$field])) {
                                            $errors[] = "Airport '{$airportCode}' webcam[{$idx}] push_config missing '{$field}'";
                                        }
                                    }
                                    if (isset($pushConfig['port'])) {
                                        $port = $pushConfig['port'];
                                        if (!is_int($port) || $port < 1 || $port > 65535) {
                                            $errors[] = "Airport '{$airportCode}' webcam[{$idx}] push_config.port must be 1-65535, got: {$port}";
                                        }
                                    }
                                    if (isset($pushConfig['max_file_size_mb'])) {
                                        $globalMb = getCacheFileMaxSizeMbFromRootConfig($config);
                                        $upper = min(100, $globalMb);
                                        $maxSize = intval($pushConfig['max_file_size_mb']);
                                        if ($maxSize < 1 || $maxSize > $upper) {
                                            $errors[] = "Airport '{$airportCode}' webcam index {$idx}: max_file_size_mb must be between 1 and {$upper} (global cache_file_max_size_mb is {$globalMb}; omit key to inherit)";
                                        }
                                    }
                                    if (isset($pushConfig['allowed_extensions'])) {
                                        if (!is_array($pushConfig['allowed_extensions'])) {
                                            $errors[] = "Airport '{$airportCode}' webcam[{$idx}] push_config.allowed_extensions must be an array";
                                        } else {
                                            $masterList = push_upload_master_image_extensions();
                                            foreach ($pushConfig['allowed_extensions'] as $pex) {
                                                if (!is_string($pex)) {
                                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] push_config.allowed_extensions entries must be strings";
                                                    break;
                                                }
                                                $e = strtolower(ltrim(trim((string) $pex), '.'));
                                                if (!in_array($e, $masterList, true)) {
                                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] push_config.allowed_extensions: invalid extension '{$pex}' (allowed: " . implode(', ', $masterList) . ')';
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                        } elseif ($webcamType === 'rtsp') {
                            // Define allowed fields for RTSP cameras
                            $allowedRtspWebcamFields = [
                                'name', 'type', 'url', 'rtsp_transport', 'refresh_seconds',
                                'rtsp_fetch_timeout', 'rtsp_max_runtime', 'transcode_timeout',
                                'variant_heights', 'crop_margins', 'enabled', 'approximate_heading',
                                'operator',
                                'stale_failclosed_seconds',
                            ];
                            
                            // Check for unknown fields in RTSP webcam
                            foreach ($webcam as $key => $value) {
                                if (!in_array($key, $allowedRtspWebcamFields)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (rtsp type) has unknown field '{$key}'. Allowed fields: " . implode(', ', $allowedRtspWebcamFields);
                                }
                            }
                            
                            // rtsp_transport is optional here: production
                            // defaults it to tcp, and the shared value check
                            // (webcamIsRtspTransportValid) runs before the
                            // branch split for every non-push camera, matching
                            // the runtime gate.
                            if (!isset($webcam['url'])) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (rtsp type) missing 'url' field";
                            }
                        } elseif ($webcamType === 'aviationwx_api') {
                            $allowedFederatedWebcamFields = [
                                'name', 'type', 'base_url', 'api_key', 'timeout_seconds',
                                'refresh_seconds', 'variant_heights', 'crop_margins',
                                'enabled', 'approximate_heading', 'operator',
                                'stale_failclosed_seconds',
                            ];
                            foreach ($webcam as $key => $value) {
                                if (!in_array($key, $allowedFederatedWebcamFields, true)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (aviationwx_api) has unknown field '{$key}'. Allowed fields: " . implode(', ', $allowedFederatedWebcamFields);
                                }
                            }
                            // Reading B (#565): an enabled federated camera
                            // must carry a name alongside base_url. Both gates
                            // enforce it through the shared predicate, so the
                            // verdicts cannot drift on what "has a name"
                            // means. Disabled placeholders never reach this
                            // branch: the skip guard above filters them out.
                            if (!webcamHasName($webcam)) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (aviationwx_api) missing 'name'";
                            }
                            if (!isset($webcam['base_url']) || trim((string) $webcam['base_url']) === '') {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (aviationwx_api) missing 'base_url'";
                            } elseif (!$validateUrl($webcam['base_url'])) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (aviationwx_api) has invalid base_url: must be a valid URL";
                            }
                            if (isset($webcam['timeout_seconds'])) {
                                $ts = $webcam['timeout_seconds'];
                                if (!is_int($ts) || $ts < 1 || $ts > 300) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (aviationwx_api) timeout_seconds must be integer 1-300";
                                }
                            }
                        } else {
                            // Define allowed fields for pull cameras (http/mjpeg/static_jpeg/static_png)
                            $allowedPullWebcamFields = [
                                'name', 'type', 'url', 'refresh_seconds', 'variant_heights',
                                'crop_margins', 'enabled', 'approximate_heading', 'operator',
                                'stale_failclosed_seconds',
                            ];
                            
                            // Check for unknown fields in pull webcam
                            foreach ($webcam as $key => $value) {
                                if (!in_array($key, $allowedPullWebcamFields)) {
                                    $errors[] = "Airport '{$airportCode}' webcam[{$idx}] (pull type) has unknown field '{$key}'. Allowed fields: " . implode(', ', $allowedPullWebcamFields);
                                }
                            }
                            
                            if (!isset($webcam['url'])) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] missing required 'url' field";
                            }
                        }
                        }

                        if (isset($webcam['url']) && !$validateUrl($webcam['url'])) {
                            $errors[] = "Airport '{$airportCode}' webcam[{$idx}] has invalid url: must be a valid URL";
                        }
                        
                        if (isset($webcam['stale_failclosed_seconds'])) {
                            $v = $webcam['stale_failclosed_seconds'];
                            if (!is_int($v) || $v < MIN_STALE_FAILCLOSED_SECONDS) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] stale_failclosed_seconds must be an integer >= " . MIN_STALE_FAILCLOSED_SECONDS;
                            }
                        }
                        
                        if (isset($webcam['refresh_seconds'])) {
                            $rs = $webcam['refresh_seconds'];
                            if (!is_int($rs) || $rs < 1) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] refresh_seconds must be positive integer";
                            }
                        }
                        
                        // Validate variant_heights
                        if (isset($webcam['variant_heights'])) {
                            if (!is_array($webcam['variant_heights'])) {
                                $errors[] = "Airport '{$airportCode}' webcam[{$idx}] variant_heights must be an array";
                            } else {
                                foreach ($webcam['variant_heights'] as $height) {
                                    $height = (int)$height;
                                    if ($height < 1 || $height > 5000) {
                                        $errors[] = "Airport '{$airportCode}' webcam[{$idx}] variant_heights must contain integers between 1 and 5000";
                                        break;
                                    }
                                }
                            }
                        }
                        
                        // Validate crop_margins (per-webcam override for FAA profile)
                        if (isset($webcam['crop_margins'])) {
                            $marginErrors = validateCropMargins(
                                $webcam['crop_margins'],
                                "Airport '{$airportCode}' webcam[{$idx}] crop_margins"
                            );
                            $errors = array_merge($errors, $marginErrors);
                        }

                        $headingErrors = validateWebcamApproximateHeading(
                            $webcam,
                            $airport,
                            $airportCode,
                            $idx
                        );
                        $errors = array_merge($errors, $headingErrors);

                        $operatorErrors = validateWeathercamOperator(
                            $webcam,
                            $airportCode,
                            $idx
                        );
                        $errors = array_merge($errors, $operatorErrors);
                    }
                }
            }
        }
        
        // Validate partners
        if (isset($airport['partners'])) {
            if (!is_array($airport['partners'])) {
                $errors[] = "Airport '{$airportCode}' partners must be an array";
            } else {
                foreach ($airport['partners'] as $idx => $partner) {
                    if (!is_array($partner)) {
                        $errors[] = "Airport '{$airportCode}' partner[{$idx}] must be an object";
                    } else {
                        if (!isset($partner['name']) || !is_string($partner['name']) || empty($partner['name'])) {
                            $errors[] = "Airport '{$airportCode}' partner[{$idx}] missing or invalid 'name' field";
                        }
                        if (!isset($partner['url'])) {
                            $errors[] = "Airport '{$airportCode}' partner[{$idx}] missing 'url' field";
                        } elseif (!$validateUrl($partner['url'])) {
                            $errors[] = "Airport '{$airportCode}' partner[{$idx}] has invalid url: must be a valid URL";
                        }
                        if (isset($partner['logo']) && !$validateLogoUrl($partner['logo'])) {
                            $errors[] = "Airport '{$airportCode}' partner[{$idx}] has invalid logo: must be a valid URL or local path";
                        }
                        if (isset($partner['description']) && !is_string($partner['description'])) {
                            $errors[] = "Airport '{$airportCode}' partner[{$idx}] description must be a string";
                        }
                    }
                }
            }
        }
        
        // Validate links
        if (isset($airport['links'])) {
            if (!is_array($airport['links'])) {
                $errors[] = "Airport '{$airportCode}' links must be an array";
            } else {
                foreach ($airport['links'] as $idx => $link) {
                    if (!is_array($link)) {
                        $errors[] = "Airport '{$airportCode}' link[{$idx}] must be an object";
                    } else {
                        if (!isset($link['label']) || !is_string($link['label']) || empty($link['label'])) {
                            $errors[] = "Airport '{$airportCode}' link[{$idx}] missing or invalid 'label' field";
                        }
                        if (!isset($link['url'])) {
                            $errors[] = "Airport '{$airportCode}' link[{$idx}] missing 'url' field";
                        } elseif (!$validateUrl($link['url'])) {
                            $errors[] = "Airport '{$airportCode}' link[{$idx}] has invalid url: must be a valid URL";
                        }
                    }
                }
            }
        }
    }
    
    // Check uniqueness of airport names
    foreach ($nameMap as $nameKey => $airportIds) {
        if (count($airportIds) > 1) {
            $errors[] = "Duplicate airport name found: '" . $nameKey . "' used by airports: " . implode(', ', $airportIds);
        }
    }
    
    // Check uniqueness of ICAO codes
    foreach ($icaoMap as $icaoKey => $airportIds) {
        if (count($airportIds) > 1) {
            $errors[] = "Duplicate ICAO code found: '" . $icaoKey . "' used by airports: " . implode(', ', $airportIds);
        }
    }
    
    // Check uniqueness of IATA codes
    foreach ($iataMap as $iataKey => $airportIds) {
        if (count($airportIds) > 1) {
            $errors[] = "Duplicate IATA code found: '" . $iataKey . "' used by airports: " . implode(', ', $airportIds);
        }
    }
    
    // Check uniqueness of FAA identifiers
    foreach ($faaMap as $faaKey => $airportIds) {
        if (count($airportIds) > 1) {
            $errors[] = "Duplicate FAA identifier found: '" . $faaKey . "' used by airports: " . implode(', ', $airportIds);
        }
    }

    require_once __DIR__ . '/bridge/config.php';
    $bridgeValidation = validateBridgeConfig($config);
    foreach ($bridgeValidation['errors'] as $bridgeError) {
        $errors[] = $bridgeError;
    }
    foreach ($bridgeValidation['warnings'] as $bridgeWarning) {
        $warnings[] = $bridgeWarning;
    }

    require_once __DIR__ . '/upload/config.php';
    $uploadValidation = validateUploadConfig($config);
    foreach ($uploadValidation['errors'] as $uploadError) {
        $errors[] = $uploadError;
    }
    foreach ($uploadValidation['warnings'] as $uploadWarning) {
        $warnings[] = $uploadWarning;
    }
    
    return [
        'valid' => empty($errors),
        'errors' => $errors,
        'warnings' => $warnings
    ];
}

/**
 * Validate airport identifiers (ICAO, IATA, FAA) in airports.json against real airport lists
 * 
 * Checks all identifier codes in the config against OurAirports data (comprehensive, 40,000+ airports).
 * 
 * @param array|null $config Optional config array (if already loaded)
 * @return array Array with 'valid' (bool), 'errors' (array), and optional 'warnings' (array)
 */
function validateAirportsIcaoCodes(?array $config = null): array {
    $errors = [];
    $warnings = [];
    
    if ($config === null) {
        $config = loadConfig();
    }
    
    if ($config === null) {
        return ['valid' => false, 'errors' => ['Could not load configuration']];
    }
    
    if (!isset($config['airports']) || !is_array($config['airports'])) {
        return ['valid' => false, 'errors' => ['No airports found in configuration']];
    }
    
    // Get OurAirports data (will download if needed)
    // If unavailable, we can still do format validation but skip cross-reference checks
    $ourairportsData = getOurAirportsData();
    $hasOurAirportsData = ($ourairportsData !== null);
    
    if (!$hasOurAirportsData) {
        $warnings[] = 'Could not download OurAirports data - skipping cross-reference validation';
    }
    
    // Build lookup arrays for fast access (only if data available)
    $icaoLookup = [];
    $iataLookup = [];
    $faaLookup = [];
    
    if ($hasOurAirportsData) {
        if (isset($ourairportsData['icao']) && is_array($ourairportsData['icao'])) {
            foreach ($ourairportsData['icao'] as $code) {
                $normalized = strtoupper(trim($code));
                if (!empty($normalized)) {
                    $icaoLookup[$normalized] = true;
                }
            }
        }
        
        if (isset($ourairportsData['iata']) && is_array($ourairportsData['iata'])) {
            foreach ($ourairportsData['iata'] as $code) {
                $normalized = strtoupper(trim($code));
                if (!empty($normalized)) {
                    $iataLookup[$normalized] = true;
                }
            }
        }
        
        if (isset($ourairportsData['faa']) && is_array($ourairportsData['faa'])) {
            foreach ($ourairportsData['faa'] as $code) {
                $normalized = strtoupper(trim($code));
                if (!empty($normalized)) {
                    $faaLookup[$normalized] = true;
                }
            }
        }
    }
    
    // Validate each airport's identifiers
    foreach ($config['airports'] as $airportId => $airport) {
        // Validate ICAO code if present
        if (isset($airport['icao']) && !empty($airport['icao'])) {
            $icao = strtoupper(trim((string)$airport['icao']));
            
            // Check format (always validate format)
            if (!isValidIcaoFormat($icao)) {
                $errors[] = "Airport '{$airportId}' has invalid ICAO format: '{$icao}'";
            } elseif ($hasOurAirportsData && !isset($icaoLookup[$icao])) {
                // Missing from OurAirports - warning only (data may be incomplete for very new/rare airports)
                $warnings[] = "Airport '{$airportId}' has ICAO code '{$icao}' which is not found in OurAirports data";
            }
        }
        
        // Validate IATA code if present
        if (isset($airport['iata']) && !empty($airport['iata']) && $airport['iata'] !== null) {
            $iata = strtoupper(trim((string)$airport['iata']));
            
            // Check format (always validate format)
            if (!isValidIataFormat($iata)) {
                $errors[] = "Airport '{$airportId}' has invalid IATA format: '{$iata}'";
            } elseif ($hasOurAirportsData && !isset($iataLookup[$iata])) {
                // Missing from OurAirports - warning only
                $warnings[] = "Airport '{$airportId}' has IATA code '{$iata}' which is not found in OurAirports data";
            }
        }
        
        // Validate FAA identifier if present
        if (isset($airport['faa']) && !empty($airport['faa']) && $airport['faa'] !== null) {
            $faa = strtoupper(trim((string)$airport['faa']));
            
            // Check format (always validate format)
            if (!isValidFaaFormat($faa)) {
                $errors[] = "Airport '{$airportId}' has invalid FAA identifier format: '{$faa}'";
            } elseif ($hasOurAirportsData && !isset($faaLookup[$faa])) {
                // Missing from OurAirports - warning only
                $warnings[] = "Airport '{$airportId}' has FAA identifier '{$faa}' which is not found in OurAirports data";
            }
        }
    }
    
    return [
        'valid' => empty($errors),
        'errors' => $errors,
        'warnings' => $warnings
    ];
}

require_once __DIR__ . '/upload-endpoints.php';
