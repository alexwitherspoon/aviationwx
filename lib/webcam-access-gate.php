<?php
/**
 * Access gate for the dashboard subdomain's internal webcam endpoints
 * (GET /webcam.php and GET /api/webcam-history.php).
 *
 * Those endpoints exist to render the airport dashboard. A browser loading
 * them from a third-party page always sends Sec-Fetch-Site: cross-site, and
 * a page cannot set or spoof Sec-Fetch-* headers on its own subresource
 * requests. First-party traffic lands in same-origin (the dashboard),
 * same-site (aviationwx.org main), or none (address bar). The missing bucket
 * (curl, social crawlers, header-stripping extensions) is tolerated,
 * rate-limited, and logged in the shipped default so the C4 data window can
 * decide on the block_missing flip.
 *
 * Config (private airports.json, config section):
 *   "webcam_internal_gate": {
 *     "mode": "monitor",                  // "monitor" (default) | "enforce"
 *     "block_missing": false,             // also 403 the missing bucket
 *     "missing_requests_per_minute": 20   // missing-bucket ceiling in enforce
 *   }
 *
 * Fail-loud rule: an absent, malformed, or unknown-mode config block runs
 * the gate as monitor and logs an error. A config mistake must never turn a
 * working dashboard into a 403 dashboard.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/rate-limit.php';
require_once __DIR__ . '/metrics.php';
require_once __DIR__ . '/public-api/config.php';

/**
 * Bucket a Sec-Fetch-Site header value.
 *
 * Unknown values bucket as missing (fail open, logged) rather than denying:
 * a made-up value is no more trustworthy than an absent one.
 *
 * @param string|null $secFetchSite Raw header value (may be null)
 * @return string one of 'same-origin', 'same-site', 'none', 'cross-site', 'missing'
 */
function webcamGateBucket(?string $secFetchSite): string
{
    $value = strtolower(trim((string)$secFetchSite));
    if (in_array($value, ['same-origin', 'same-site', 'none', 'cross-site'], true)) {
        return $value;
    }
    return 'missing';
}

/**
 * Decide allow/deny for a Sec-Fetch-Site value under a gate mode.
 *
 * Pure function, table-driven, no I/O.
 *
 * @param string|null $secFetchSite Raw header value (may be null)
 * @param string $mode 'monitor' or 'enforce'
 * @param bool $blockMissing Enforce mode only: also deny the missing bucket
 * @return array{decision: 'allow'|'deny', bucket: string, warn: bool, log: bool, rate_limit: bool}
 *   warn: add deprecation headers (monitor + cross-site)
 *   log: record the decision in logs and metrics
 *   rate_limit: apply the reduced per-IP missing-bucket ceiling
 */
function webcamGateDecision(?string $secFetchSite, string $mode, bool $blockMissing): array
{
    $bucket = webcamGateBucket($secFetchSite);
    $enforce = $mode === 'enforce';

    switch ($bucket) {
        case 'same-origin':
        case 'same-site':
        case 'none':
            return ['decision' => 'allow', 'bucket' => $bucket, 'warn' => false, 'log' => false, 'rate_limit' => false];

        case 'cross-site':
            if ($enforce) {
                return ['decision' => 'deny', 'bucket' => $bucket, 'warn' => false, 'log' => true, 'rate_limit' => false];
            }
            return ['decision' => 'allow', 'bucket' => $bucket, 'warn' => true, 'log' => true, 'rate_limit' => false];

        case 'missing':
        default:
            if ($enforce && $blockMissing) {
                return ['decision' => 'deny', 'bucket' => $bucket, 'warn' => false, 'log' => true, 'rate_limit' => false];
            }
            return ['decision' => 'allow', 'bucket' => $bucket, 'warn' => false, 'log' => true, 'rate_limit' => $enforce];
    }
}

/**
 * Coarse User-Agent class for gate log lines: 'browser' or 'other'.
 *
 * Deliberately blunt: it splits dashboard users running header-stripping
 * extensions (browser-like, in the missing bucket) from scripts and crawlers.
 * Bot UAs that mimic Mozilla classify as 'browser'; the C4 analysis ranks by
 * host and referer as well, so the coarse class is a signal, not a verdict.
 *
 * @param string|null $userAgent Raw User-Agent header (may be null)
 * @return string 'browser' or 'other'
 */
function webcamGateUserAgentClass(?string $userAgent): string
{
    $ua = strtolower(trim((string)$userAgent));
    if ($ua === '') {
        return 'other';
    }
    $tokens = ['mozilla', 'chrome', 'safari', 'firefox', 'edge', 'edg/', 'opera', 'crios', 'fxios', 'msie', 'ucbrowser'];
    foreach ($tokens as $token) {
        if (strpos($ua, $token) !== false) {
            return 'browser';
        }
    }
    return 'other';
}

/**
 * Normalize the raw config.webcam_internal_gate block.
 *
 * Pure function so the fail-loud rule is testable without a config file.
 * Any invalid shape (wrong type, unknown mode, non-positive ceiling) runs the
 * gate as monitor with defaults and flags config_error.
 *
 * @param mixed $raw The stored block, may be anything
 * @return array{mode: string, block_missing: bool, missing_rpm: int, config_error: bool}
 */
function webcamGateNormalizeConfig(mixed $raw): array
{
    $defaults = [
        'mode' => WEBCAM_GATE_DEFAULT_MODE,
        'block_missing' => WEBCAM_GATE_DEFAULT_BLOCK_MISSING,
        'missing_rpm' => WEBCAM_GATE_DEFAULT_MISSING_RPM,
        'config_error' => false,
    ];
    if ($raw === null) {
        return $defaults;
    }
    if (!is_array($raw)) {
        $defaults['config_error'] = true;
        return $defaults;
    }

    $result = $defaults;
    if (array_key_exists('mode', $raw)
        && (!is_string($raw['mode']) || !in_array($raw['mode'], ['monitor', 'enforce'], true))) {
        $result['config_error'] = true;
        return $result;
    }
    if (array_key_exists('block_missing', $raw) && !is_bool($raw['block_missing'])) {
        $result['config_error'] = true;
        return $result;
    }
    if (array_key_exists('missing_requests_per_minute', $raw)
        && (!is_int($raw['missing_requests_per_minute']) || $raw['missing_requests_per_minute'] < 1)) {
        $result['config_error'] = true;
        return $result;
    }

    $result['mode'] = $raw['mode'] ?? $defaults['mode'];
    $result['block_missing'] = $raw['block_missing'] ?? $defaults['block_missing'];
    $result['missing_rpm'] = $raw['missing_requests_per_minute'] ?? $defaults['missing_rpm'];
    return $result;
}

/**
 * Read the gate config for this deployment.
 *
 * @return array{mode: string, block_missing: bool, missing_rpm: int, config_error: bool}
 */
function webcamGateConfig(): array
{
    $config = loadConfig();
    $raw = null;
    if (is_array($config) && isset($config['config']['webcam_internal_gate'])) {
        $raw = $config['config']['webcam_internal_gate'];
    }
    $result = webcamGateNormalizeConfig($raw);
    if ($result['config_error']) {
        aviationwx_log('error', 'webcam internal gate config invalid; running in monitor mode', [
            'raw' => is_scalar($raw) ? (string)$raw : (json_encode($raw) ?: 'unserializable'),
        ], 'app', true);
    }
    return $result;
}

/**
 * Gate one request to an internal webcam endpoint.
 *
 * Emits deprecation headers for cross-site requests in monitor mode, 403s in
 * enforce mode, and applies the reduced per-IP ceiling to the missing bucket
 * in enforce mode (429 above it). When the request is denied the JSON
 * response is emitted here.
 *
 * @param string $endpoint 'webcam' or 'webcam-history' (log context)
 * @param string $useInstead Absolute Public API URL for the 403/429 bodies
 * @return bool True when the request may proceed
 */
function webcamGateEnforce(string $endpoint, string $useInstead): bool
{
    $config = webcamGateConfig();
    $decision = webcamGateDecision(
        $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null,
        $config['mode'],
        $config['block_missing']
    );

    if ($decision['decision'] === 'deny' || $decision['log']) {
        $context = [
            'endpoint' => $endpoint,
            'mode' => $config['mode'],
            'bucket' => $decision['bucket'],
            'decision' => $decision['decision'],
            'host' => (string)($_SERVER['HTTP_HOST'] ?? ''),
            'referer' => substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 512),
            'ua_class' => webcamGateUserAgentClass($_SERVER['HTTP_USER_AGENT'] ?? null),
        ];
        if ($decision['decision'] === 'deny') {
            // Denied requests are expected external traffic (the 403 is the
            // product), not system errors: isInternal stays false so the
            // error_rate health check does not degrade while hotlinkers run.
            aviationwx_log('warning', 'webcam internal gate denied request', $context, 'app', false);
        } else {
            aviationwx_log('info', 'webcam internal gate flagged request', $context, 'app');
        }
        metrics_track_webcam_gate($decision['bucket'], $decision['decision']);
    }

    if ($decision['decision'] === 'deny') {
        $body = $decision['bucket'] === 'missing'
            ? [
                'error' => 'unverifiable_request_denied',
                'message' => 'This endpoint serves the airport dashboard only. Requests without a Sec-Fetch-Site header are blocked in this deployment.',
                'use_instead' => $useInstead,
                'docs' => 'https://api.aviationwx.org/docs',
            ]
            : [
                'error' => 'cross_site_access_denied',
                'message' => 'This endpoint serves the airport dashboard only.',
                'use_instead' => $useInstead,
                'docs' => 'https://api.aviationwx.org/docs',
            ];
        http_response_code(403);
        header('Content-Type: application/json', true);
        header('Cache-Control: no-store', true);
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        return false;
    }

    if ($decision['rate_limit'] && !checkRateLimit('webcam_gate_missing', $config['missing_rpm'], 60)) {
        $body = [
            'error' => 'rate_limited',
            'message' => 'Too many requests without a Sec-Fetch-Site header.',
            'use_instead' => $useInstead,
            'docs' => 'https://api.aviationwx.org/docs',
            'retry_after' => 60,
        ];
        http_response_code(429);
        header('Content-Type: application/json', true);
        header('Cache-Control: no-store', true);
        header('Retry-After: 60');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        return false;
    }

    if ($decision['warn']) {
        header('Warning: 299 - "cross-site access to this endpoint is deprecated; use the Public API"');
        header('Deprecation: true');
    }

    return true;
}
