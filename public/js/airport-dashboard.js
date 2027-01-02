/**
 * Airport dashboard application code.
 *
 * Page-specific data (AIRPORT_DATA, INITIAL_WEATHER_DATA, staleness
 * thresholds, webcam seeds, etc.) is declared in an inline bootstrap
 * script emitted by pages/airport.php before this file loads. Top-level
 * const/let bindings from that classic script share the global lexical
 * environment, so they are visible here without any wiring.
 *
 * This file must stay free of PHP: it is served statically with a
 * build-hash query (?v=) and cached by the browser across visits.
 */

// Production logging removed - only log errors in console

// NOTE: the page previously declared isMobileDevice twice; the simpler
// width/touch variant (defined later in this file, near the theme code)
// always won under function hoisting. The shadowed UA-based duplicate was
// removed when this code moved out of airport.php so the file declares one
// isMobileDevice with the behavior the page has always had.

// =============================================================================
// Timer Worker System
// Uses a Web Worker for reliable timer management that isn't throttled in
// background tabs. Falls back to setInterval if Workers aren't available.
// =============================================================================

// Timer worker configuration
const TIMER_IS_MOBILE = isMobileDevice();
const TIMER_TICK_MS = TIMER_IS_MOBILE ? 10000 : 1000; // 10s mobile, 1s desktop

// Timer callback registry - maps timer IDs to callback functions
const timerCallbacks = new Map();

// Create the timer worker (inline via Blob URL for performance)
let aviationwxTimerWorker = null;
let usingFallbackTimer = false;

try {
    if (typeof Worker !== 'undefined') {
        const workerCode = `
            const TICK_MS = ${TIMER_TICK_MS};
            const timers = new Map();
            let paused = false;
            
            // Master tick loop
            setInterval(() => {
                if (paused) return;
                const now = Date.now();
                for (const [id, t] of timers) {
                    if (now - t.lastFired >= t.interval) {
                        self.postMessage({ type: 'tick', id: id, timestamp: now });
                        t.lastFired = now;
                    }
                }
            }, TICK_MS);
            
            // Handle messages from main thread
            self.onmessage = function(e) {
                const { action, id, interval } = e.data;
                
                if (action === 'register') {
                    timers.set(id, { interval: interval, lastFired: Date.now() });
                    self.postMessage({ type: 'registered', id: id });
                } else if (action === 'unregister') {
                    timers.delete(id);
                } else if (action === 'pause') {
                    paused = true;
                    self.postMessage({ type: 'paused' });
                } else if (action === 'resume') {
                    paused = false;
                    // Reset all lastFired to prevent burst of ticks
                    const now = Date.now();
                    for (const t of timers.values()) {
                        t.lastFired = now;
                    }
                    self.postMessage({ type: 'resumed' });
                } else if (action === 'ping') {
                    self.postMessage({ type: 'pong' });
                }
            };
        `;
        
        const blob = new Blob([workerCode], { type: 'application/javascript' });
        const workerUrl = URL.createObjectURL(blob);
        aviationwxTimerWorker = new Worker(workerUrl);
        
        // Handle messages from worker
        aviationwxTimerWorker.onmessage = function(e) {
            if (e.data.type === 'tick') {
                // Record tick for health monitoring
                if (typeof window.recordWorkerTick === 'function') {
                    window.recordWorkerTick();
                }
                
                // Call the registered callback
                const callback = timerCallbacks.get(e.data.id);
                if (callback) {
                    callback();
                }
            }
        };
        
        aviationwxTimerWorker.onerror = function(e) {
            console.error('[TimerWorker] Error:', e.message);
            // Activate fallback when worker fails to load (CSP, etc.)
            if (!usingFallbackTimer) {
                usingFallbackTimer = true;
                aviationwxTimerWorker = null;
                window.aviationwxTimerWorker = null;
                // Re-register any existing callbacks with fallback system
                if (typeof window.createFallbackTimerSystem === 'function' && timerCallbacks.size > 0) {
                    const fallback = window.createFallbackTimerSystem();
                    window.aviationwxFallbackTimer = fallback;
                    for (const [id, callback] of timerCallbacks) {
                        // Default to 60s interval for re-registered timers
                        fallback.register(id, 60000, callback);
                    }
                }
            }
        };
        
        // Make worker available globally for timer-lifecycle.js
        window.aviationwxTimerWorker = aviationwxTimerWorker;
        
        console.log('[TimerWorker] Initialized with', TIMER_TICK_MS + 'ms tick (' + (TIMER_IS_MOBILE ? 'mobile' : 'desktop') + ')');
    } else {
        throw new Error('Workers not supported');
    }
} catch (e) {
    console.warn('[TimerWorker] Failed to create worker, using fallback:', e.message);
    usingFallbackTimer = true;
}

/**
 * Register a timer with the worker
 * @param {string} id Unique timer identifier
 * @param {number} intervalMs Interval in milliseconds
 * @param {Function} callback Function to call on each tick
 */
function registerTimer(id, intervalMs, callback) {
    timerCallbacks.set(id, callback);
    
    if (aviationwxTimerWorker && !usingFallbackTimer) {
        aviationwxTimerWorker.postMessage({ action: 'register', id: id, interval: intervalMs });
    } else if (typeof window.createFallbackTimerSystem === 'function') {
        // Use fallback system from timer-lifecycle.js
        const fallback = window.aviationwxFallbackTimer || window.createFallbackTimerSystem();
        window.aviationwxFallbackTimer = fallback;
        fallback.register(id, intervalMs, callback);
    } else {
        // Direct setInterval fallback
        const intervalId = setInterval(callback, intervalMs);
        window.fallbackIntervals = window.fallbackIntervals || new Map();
        window.fallbackIntervals.set(id, intervalId);
    }
}

/**
 * Force refresh all registered timers
 * Called when tab becomes visible to catch up
 */
window.forceRefreshAllTimers = function() {
    for (const [id, callback] of timerCallbacks) {
        try {
            callback();
        } catch (e) {
            console.error('[TimerWorker] Error in timer callback:', id, e);
        }
    }
};

// =============================================================================
// Wake/Reconnect Recovery System
// Handles: tab visibility change, network reconnection, window focus
// Triggers immediate refresh when data is stale after sleep/disconnect
// =============================================================================

/**
 * Check if data is stale and needs refresh
 * Uses the warning threshold from the 3-tier staleness model
 * Data older than warning threshold triggers refresh on wake/reconnect
 * 
 * @returns {Object} { isStale: boolean, weatherAge: number, webcamAge: number, threshold: number }
 */
function checkDataStaleness() {
    const now = Date.now();
    
    // Weather staleness check
    let weatherAge = 0;
    if (typeof weatherLastUpdated !== 'undefined' && weatherLastUpdated !== null) {
        weatherAge = now - weatherLastUpdated.getTime();
    } else {
        // No weather data yet - consider stale to trigger initial load
        weatherAge = Infinity;
    }
    
    // Webcam staleness check - find oldest webcam
    let webcamAge = 0;
    if (typeof CAM_LAST_FETCH !== 'undefined' && CAM_LAST_FETCH) {
        const fetchTimes = Object.values(CAM_LAST_FETCH);
        if (fetchTimes.length > 0) {
            const oldestFetch = Math.min(...fetchTimes);
            webcamAge = now - oldestFetch;
        } else {
            webcamAge = Infinity; // No webcam data yet
        }
    }
    
    // Use warning threshold from 3-tier staleness model (configurable via airports.json)
    // Data older than warning threshold triggers refresh on wake/reconnect
    // Convert seconds to milliseconds for comparison with Date.now() values
    const thresholdMs = STALE_WARNING_SECONDS * 1000;
    const isStale = weatherAge > thresholdMs || webcamAge > thresholdMs;
    
    return { isStale, weatherAge, webcamAge, threshold: thresholdMs };
}

/**
 * Handle wake from sleep, network reconnection, or focus return
 * Only refreshes if data is actually stale to avoid unnecessary requests
 * @param {string} reason - Why this was triggered (visibility, network, focus)
 */
function handleWakeOrReconnect(reason) {
    const staleness = checkDataStaleness();
    
    if (staleness.isStale) {
        const weatherSec = Math.round(staleness.weatherAge / 1000);
        const webcamSec = Math.round(staleness.webcamAge / 1000);
        console.log(`[Recovery] Data stale after ${reason} - weather: ${weatherSec}s, webcam: ${webcamSec}s (threshold: ${staleness.threshold / 1000}s) - forcing refresh`);
        
        // Small delay to let network stabilize after wake/reconnect
        setTimeout(() => {
            if (typeof window.forceRefreshAllTimers === 'function') {
                window.forceRefreshAllTimers();
            }
        }, 500);
    } else {
        console.log(`[Recovery] Data still fresh after ${reason} - no refresh needed`);
    }
}

// Debounce wake/reconnect events to avoid multiple rapid refreshes
let wakeDebounceTimer = null;
const pageLoadTime = Date.now();
const RECOVERY_GRACE_PERIOD = 10000; // Don't trigger recovery in first 10 seconds after page load

function debouncedWakeHandler(reason) {
    const timeSinceLoad = Date.now() - pageLoadTime;
    
    // During grace period, only skip if we already have weather data
    // If no data loaded yet (blank fields), allow recovery to trigger refresh
    if (timeSinceLoad < RECOVERY_GRACE_PERIOD) {
        // Check if we have weather data - use typeof check to handle undefined
        const hasWeatherData = typeof currentWeatherData !== 'undefined' && 
                               currentWeatherData !== null &&
                               typeof weatherLastUpdated !== 'undefined' && 
                               weatherLastUpdated !== null;
        
        if (hasWeatherData) {
            console.log(`[Recovery] Skipping ${reason} event - within ${RECOVERY_GRACE_PERIOD/1000}s grace period and data already loaded`);
            return;
        } else {
            // No data yet - allow recovery to proceed (will check staleness and refresh)
            console.log(`[Recovery] Processing ${reason} event during grace period - no weather data loaded yet`);
        }
    }
    
    if (wakeDebounceTimer) {
        clearTimeout(wakeDebounceTimer);
    }
    wakeDebounceTimer = setTimeout(() => {
        handleWakeOrReconnect(reason);
        wakeDebounceTimer = null;
    }, 200);
}

// Setup wake/reconnect event listeners
// Defer to next tick so weatherLastUpdated, CAM_LAST_FETCH, etc. are initialized (avoids TDZ)
(function setupWakeRecovery() {
    const init = () => {
    // Visibility change - tab becomes visible
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            debouncedWakeHandler('visibility');
        }
    });
    
    // Network reconnection - comes back online after being offline
    window.addEventListener('online', () => {
        console.log('[Recovery] Network back online');
        debouncedWakeHandler('network');
    });
    
    // Window focus - user clicks back into browser window
    window.addEventListener('focus', () => {
        debouncedWakeHandler('focus');
    });

    console.log('[Recovery] Wake/reconnect handlers initialized');
    };
    setTimeout(init, 0);
})();

/**
 * Detect if browser is Safari (desktop or mobile)
 * Safari doesn't handle geo: URIs, so we need to use Apple Maps URLs instead
 * @returns {boolean} True if browser is Safari
 */
function isSafari() {
    const userAgent = navigator.userAgent || '';
    // Safari detection: Safari has "Safari" in UA but not "Chrome" or "Chromium"
    // Also check for Safari-specific properties
    const hasSafariUA = /safari/i.test(userAgent) && !/chrome|chromium|crios|fxios/i.test(userAgent);
    const hasSafariProperty = typeof window.safari !== 'undefined';
    return hasSafariUA || hasSafariProperty;
}

// Fix address links for Safari - replace geo: URI with Apple Maps URL
(function() {
    function fixAddressLinksForSafari() {
        if (!isSafari()) {
            return; // Not Safari, geo: URI will work
        }
        
        const addressLinks = document.querySelectorAll('.address-link[data-apple-maps]');
        addressLinks.forEach(link => {
            const appleMapsUrl = link.getAttribute('data-apple-maps');
            if (!appleMapsUrl) {
                return;
            }
            // Defense in depth: the server only emits https://maps.apple.com
            // URLs in this attribute. Re-validate before assigning to href so
            // a tampered attribute can never become a javascript: link; on any
            // mismatch keep the server-rendered geo: href.
            let parsed = null;
            try {
                parsed = new URL(appleMapsUrl, window.location.href);
            } catch (e) {
                parsed = null;
            }
            if (parsed && parsed.protocol === 'https:' && parsed.hostname === 'maps.apple.com') {
                link.href = parsed.href;
            }
        });
    }
    
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', fixAddressLinksForSafari);
    } else {
        fixAddressLinksForSafari();
    }
})();

// Show ForeFlight link only on mobile devices
(function() {
    function showForeFlightLink() {
        const foreflightLink = document.querySelector('.foreflight-link');
        if (foreflightLink && isMobileDevice()) {
            foreflightLink.style.display = 'inline-block';
        }
    }
    
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', showForeFlightLink);
    } else {
        showForeFlightLink();
    }
})();

/**
 * Get current UTC offset in hours for airport timezone (client-side)
 * Used to detect DST boundary: if offset differs from server, show offset-only.
 */
function getCurrentOffsetHours() {
    const now = new Date();
    const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || (typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC');
    const utcTimeStr = now.toLocaleTimeString('en-US', { timeZone: 'UTC', hour12: false, hour: '2-digit', minute: '2-digit', second: '2-digit' });
    const localTimeStr = now.toLocaleTimeString('en-US', { timeZone: timezone, hour12: false, hour: '2-digit', minute: '2-digit', second: '2-digit' });
    const parseTime = (s) => { const p = s.split(':').map(Number); return p[0] * 3600 + p[1] * 60 + p[2]; };
    let offsetSeconds = parseTime(localTimeStr) - parseTime(utcTimeStr);
    if (offsetSeconds > 12 * 3600) offsetSeconds -= 24 * 3600;
    else if (offsetSeconds < -12 * 3600) offsetSeconds += 24 * 3600;
    return Math.round(offsetSeconds / 3600);
}

/**
 * Get timezone abbreviation for the airport's timezone
 * When timezone is passed (e.g. NOTAM formatting): uses Intl with that date/timezone.
 * When timezone is null (clock display): uses server INITIAL_TIMEZONE_DISPLAY (reliable IANA data).
 * @param {Date} date - Optional date to use (defaults to now)
 * @param {string|null} timezone - Optional timezone; when passed, uses Intl for that date
 * @returns {string} Timezone abbreviation (e.g., "MST", "PDT") or "" on DST boundary / "--" on error
 */
function getTimezoneAbbreviation(date = null, timezone = null) {
    const now = date || new Date();
    const tz = timezone || (AIRPORT_DATA && AIRPORT_DATA.timezone) || (typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC');

    if (timezone === null && typeof INITIAL_TIMEZONE_DISPLAY !== 'undefined' && INITIAL_TIMEZONE_DISPLAY && INITIAL_TIMEZONE_DISPLAY.abbreviation) {
        const currentOffset = getCurrentOffsetHours();
        if (currentOffset === INITIAL_TIMEZONE_DISPLAY.offset_hours) {
            return INITIAL_TIMEZONE_DISPLAY.abbreviation;
        }
    }

    try {
        const formatter = new Intl.DateTimeFormat('en-US', { timeZone: tz, timeZoneName: 'short' });
        const parts = formatter.formatToParts(now);
        const tzPart = parts.find(p => p.type === 'timeZoneName');
        return tzPart ? tzPart.value : '--';
    } catch (error) {
        console.error('[Timezone] Error getting timezone abbreviation:', error);
        return '--';
    }
}

// Update clocks
function updateClocks() {
    const now = new Date();
    const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || (typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC');

    const timeFormat = getTimeFormat();
    const localTime = now.toLocaleTimeString('en-US', {
        timeZone: timezone,
        hour12: timeFormat === '12hr',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit'
    });
    document.getElementById('localTime').textContent = localTime;

    try {
        let labelText;
        if (typeof INITIAL_TIMEZONE_DISPLAY !== 'undefined' && INITIAL_TIMEZONE_DISPLAY) {
            const currentOffset = getCurrentOffsetHours();
            const serverOffset = INITIAL_TIMEZONE_DISPLAY.offset_hours;
            if (currentOffset !== serverOffset) {
                labelText = INITIAL_TIMEZONE_DISPLAY.offset_display;
            } else {
                labelText = INITIAL_TIMEZONE_DISPLAY.abbreviation + ' ' + INITIAL_TIMEZONE_DISPLAY.offset_display;
            }
        } else {
            const abbr = getTimezoneAbbreviation(now);
            const offset = getCurrentOffsetHours();
            const sign = offset >= 0 ? '+' : '';
            labelText = abbr ? `${abbr} (UTC${sign}${offset})` : `(UTC${sign}${offset})`;
        }
        document.getElementById('localTimezone').textContent = labelText;
    } catch (error) {
        console.error('[Time] Error updating timezone display:', error);
        document.getElementById('localTimezone').textContent = '--';
    }

    const zuluTime = now.toISOString().substr(11, 8);
    document.getElementById('zuluTime').textContent = zuluTime;
}
updateClocks();
setInterval(updateClocks, 1000);

// Store weather update time
let weatherLastUpdated = null;

/**
 * Best-effort Date for "last updated" from a weather payload (see public/js/weather-timestamp-utils.js).
 * Uses lastUpdatedDateFromWeather when available (observation time, not fetch time when obs metadata exists).
 *
 * @param {object} weather Weather from embedded cache or API
 * @returns {Date|null}
 */
function resolveWeatherLastUpdatedDate(weather) {
    const wt = window.AviationWX && window.AviationWX.weatherTimestamp;
    if (!wt) {
        return null;
    }
    if (typeof wt.lastUpdatedDateFromWeather === 'function') {
        return wt.lastUpdatedDateFromWeather(weather);
    }
    if (typeof wt.pickObservationUnixTimestamp === 'function') {
        const sec = wt.pickObservationUnixTimestamp(weather);
        if (sec === null || !Number.isFinite(sec) || sec <= 0) {
            return null;
        }
        const d = new Date(sec * 1000);
        return Number.isFinite(d.getTime()) ? d : null;
    }
    if (typeof wt.pickWeatherUnixTimestamp === 'function') {
        const sec = wt.pickWeatherUnixTimestamp(weather);
        if (sec === null || !Number.isFinite(sec) || sec <= 0) {
            return null;
        }
        const d = new Date(sec * 1000);
        return Number.isFinite(d.getTime()) ? d : null;
    }
    return null;
}

// Format relative time (weather "Last updated" and webcams). Must always be defined: airports without
// webcams omit the webcam-only script block where this used to live, which caused ReferenceError.
function formatRelativeTime(seconds) {
    if (isNaN(seconds) || seconds < 0) {
        return '--';
    }

    if (seconds < 60) {
        return seconds + (seconds === 1 ? ' second' : ' seconds') + ' ago';
    }

    if (seconds < 3600) {
        const minutes = Math.floor(seconds / 60);
        return minutes + (minutes === 1 ? ' minute' : ' minutes') + ' ago';
    }

    if (seconds < 86400) {
        const hours = Math.floor(seconds / 3600);
        const remainingMinutes = Math.floor((seconds % 3600) / 60);

        if (remainingMinutes === 0) {
            return hours + (hours === 1 ? ' hour' : ' hours') + ' ago';
        }
        return hours + (hours === 1 ? ' hour' : ' hours') + ' ' +
               remainingMinutes + (remainingMinutes === 1 ? ' minute' : ' minutes') + ' ago';
    }

    const days = Math.floor(seconds / 86400);
    const remainingHours = Math.floor((seconds % 86400) / 3600);

    if (remainingHours === 0) {
        return days + (days === 1 ? ' day' : ' days') + ' ago';
    }
    return days + (days === 1 ? ' day' : ' days') + ' ' +
           remainingHours + (remainingHours === 1 ? ' hour' : ' hours') + ' ago';
}

// Store current weather data globally for toggle re-rendering
let currentWeatherData = null;

// Cookie helper functions for cross-subdomain preference sharing
// Hybrid approach: cookies (source of truth, cross-subdomain) + localStorage (fast cache)

// localStorage/sessionStorage throw SecurityError in iOS Private Browsing, disabled storage
function safeStorageGet(key) {
    try { return localStorage.getItem(key); } catch (e) { return null; }
}
function safeStorageSet(key, value) {
    try { localStorage.setItem(key, value); } catch (e) { /* unavailable */ }
}
function safeSessionStorageGet(key) {
    try { return sessionStorage.getItem(key); } catch (e) { return null; }
}

/**
 * Get cookie value by name
 * @param {string} name - Cookie name
 * @returns {string|null} Cookie value or null if not found
 */
function getCookie(name) {
    const value = `; ${document.cookie}`;
    const parts = value.split(`; ${name}=`);
    if (parts.length === 2) {
        return decodeURIComponent(parts.pop().split(';').shift());
    }
    return null;
}

/**
 * Set cookie with cross-subdomain support
 * @param {string} name - Cookie name
 * @param {string} value - Cookie value
 * @param {number} days - Expiration in days (default: 365)
 */
function setCookie(name, value, days = 365) {
    const expires = new Date();
    expires.setTime(expires.getTime() + (days * 24 * 60 * 60 * 1000));
    
    // Extract base domain (e.g., "aviationwx.org" from "kspb.aviationwx.org")
    const hostname = window.location.hostname;
    const domain = hostname.includes('.') 
        ? '.' + hostname.split('.').slice(-2).join('.')  // .aviationwx.org
        : hostname;  // localhost fallback
    
    // Build cookie string with cross-subdomain support
    let cookieString = `${name}=${encodeURIComponent(value)}; expires=${expires.toUTCString()}; path=/`;
    
    // Only set domain if not localhost (cookies don't work with localhost domain)
    if (!hostname.includes('localhost') && !hostname.includes('127.0.0.1')) {
        cookieString += `; domain=${domain}`;
    }
    
    // Add Secure flag in production (HTTPS only)
    if (window.location.protocol === 'https:') {
        cookieString += '; Secure';
    }
    
    // SameSite=Lax for CSRF protection while allowing cross-site navigation
    cookieString += '; SameSite=Lax';
    
    document.cookie = cookieString;
    safeStorageSet(name, value);
}

/**
 * Sync preferences from cookies to localStorage on page load
 * Also migrates existing localStorage to cookies for backward compatibility
 */
function syncPreferencesFromCookies() {
    const preferences = [
        'aviationwx_time_format',
        'aviationwx_temp_unit',
        'aviationwx_distance_unit',
        'aviationwx_wind_speed_unit'
    ];
    
    preferences.forEach(pref => {
        const cookieValue = getCookie(pref);
        const localValue = safeStorageGet(pref);

        if (cookieValue) {
            safeStorageSet(pref, cookieValue);
        } else if (localValue) {
            // No cookie but localStorage exists - migrate to cookie
            setCookie(pref, localValue);
        }
    });
}

// Sync preferences on page load
syncPreferencesFromCookies();

// Time format preference (user cookie -> airport config -> global config -> hardcoded default)
function getTimeFormat() {
    const format = getCookie('aviationwx_time_format')
        || safeStorageGet('aviationwx_time_format')
        || (typeof DEFAULT_PREFERENCES !== 'undefined' && DEFAULT_PREFERENCES.time_format)
        || '12hr';
    return format;
}

function setTimeFormat(format) {
    setCookie('aviationwx_time_format', format);
    safeStorageSet('aviationwx_time_format', format);
}

// Format time string (HH:MM or HH:MM:SS) based on preference
// Input: "07:15" or "07:15:30" (24-hour format)
// Output: "7:15 AM" or "07:15" based on preference
function formatTime(timeStr) {
    if (!timeStr || timeStr === '--') return timeStr;
    
    const format = getTimeFormat();
    if (format === '24hr') {
        return timeStr; // Already in 24-hour format
    }
    
    // Convert 24-hour to 12-hour format
    const parts = timeStr.split(':');
    if (parts.length < 2) return timeStr;
    
    let hours = parseInt(parts[0], 10);
    const minutes = parts[1];
    const seconds = parts[2] || '';
    
    const ampm = hours >= 12 ? 'PM' : 'AM';
    hours = hours % 12;
    hours = hours === 0 ? 12 : hours; // 0 should be 12
    
    if (seconds) {
        return `${hours}:${minutes}:${seconds} ${ampm}`;
    } else {
        return `${hours}:${minutes} ${ampm}`;
    }
}

// Temperature unit preference (user cookie -> airport config -> global config -> hardcoded default)
function getTempUnit() {
    const unit = getCookie('aviationwx_temp_unit')
        || safeStorageGet('aviationwx_temp_unit')
        || (typeof DEFAULT_PREFERENCES !== 'undefined' && DEFAULT_PREFERENCES.temp_unit)
        || 'F';
    return unit;
}

function setTempUnit(unit) {
    // Set cookie (source of truth, cross-subdomain)
    setCookie('aviationwx_temp_unit', unit);
    // localStorage is updated by setCookie, but ensure it's set
    safeStorageSet('aviationwx_temp_unit', unit);
}

// Convert Celsius to Fahrenheit
function cToF(c) {
    return (c * 9/5) + 32;
}

// Convert Fahrenheit to Celsius
function fToC(f) {
    return (f - 32) * 5/9;
}

// Format temperature based on current unit preference
function formatTemp(tempC) {
    if (tempC === null || tempC === undefined) return '--';
    // Validate that tempC is a valid number
    const numTemp = Number(tempC);
    if (isNaN(numTemp) || !isFinite(numTemp)) return '--';
    const unit = getTempUnit();
    if (unit === 'C') {
        return numTemp.toFixed(1);
    } else {
        return cToF(numTemp).toFixed(1);
    }
}

// Format temperature spread (allows decimals) based on current unit preference
function formatTempSpread(spreadC) {
    if (spreadC === null || spreadC === undefined) return '--';
    const unit = getTempUnit();
    if (unit === 'C') {
        return spreadC.toFixed(1);
    } else {
        // Convert spread from Celsius to Fahrenheit (spread conversion is same as temp: multiply by 9/5)
        return (spreadC * 9/5).toFixed(1);
    }
}

// Format timestamp as "at h:m:am/pm" or "at HH:MM" using airport's timezone
// Returns HTML with styling matching weather-unit class
function formatTempTimestamp(timestamp) {
    if (timestamp === null || timestamp === undefined) return '';
    
    try {
        // Get airport timezone, default to 'America/Los_Angeles' if not available
        const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || 'America/Los_Angeles';
        
        // Create date from timestamp (assumes UTC seconds)
        const date = new Date(timestamp * 1000);
        
        // Format in airport's local timezone based on user preference
        const timeFormat = getTimeFormat();
        const options = {
            timeZone: timezone,
            hour: 'numeric',
            minute: '2-digit',
            hour12: timeFormat === '12hr'
        };
        
        const formatted = date.toLocaleTimeString('en-US', options);
        
        // Return formatted time with "at" prefix and same styling as weather-unit
        return ` <span style="font-size: 0.9rem; color: #555;">at ${formatted}</span>`;
    } catch (error) {
        console.error('[TempTimestamp] Error formatting timestamp:', error);
        return '';
    }
}

// Distance/altitude unit preference (user cookie -> airport config -> global config -> hardcoded default)
function getDistanceUnit() {
    const unit = getCookie('aviationwx_distance_unit')
        || safeStorageGet('aviationwx_distance_unit')
        || (typeof DEFAULT_PREFERENCES !== 'undefined' && DEFAULT_PREFERENCES.distance_unit)
        || 'ft';
    return unit;
}

function setDistanceUnit(unit) {
    // Set cookie (source of truth, cross-subdomain)
    setCookie('aviationwx_distance_unit', unit);
    // localStorage is updated by setCookie, but ensure it's set
    safeStorageSet('aviationwx_distance_unit', unit);
}

// Convert feet to meters
function ftToM(ft) {
    return Math.round(ft * 0.3048);
}

// Convert meters to feet
function mToFt(m) {
    return Math.round(m / 0.3048);
}

// Convert inches to centimeters
function inToCm(inches) {
    return (inches * 2.54).toFixed(2);
}

// Format altitude (feet) based on current unit preference
function formatAltitude(ft) {
    if (ft === null || ft === undefined || ft === '--') return '--';
    const unit = getDistanceUnit();
    return unit === 'm' ? ftToM(ft) : Math.round(ft);
}

function daPerformanceTier(performance) {
    return performance && performance.tier ? String(performance.tier) : 'normal';
}

function daPerformanceOperationalEndLabel(performance) {
    if (!performance || !performance.best_end || typeof performance.best_end !== 'object') {
        return '';
    }
    const endId = performance.best_end.end_id ? String(performance.best_end.end_id).trim() : '';
    if (endId === '') {
        return '';
    }
    const rwyId = performance.best_end.rwy_id ? String(performance.best_end.rwy_id).trim() : '';
    if (rwyId !== '' && rwyId !== 'config') {
        return `RWY ${endId} (${rwyId})`;
    }
    return `RWY ${endId}`;
}

function daPerformanceSelectionBasisNote(performance) {
    if (!performance || !performance.selection_basis) {
        return '';
    }
    const endLabel = daPerformanceOperationalEndLabel(performance);
    if (endLabel === '') {
        return ' Based on the best runway at this airport.';
    }
    return ` Based on ${endLabel}, the best runway at this airport.`;
}

function daPerformanceTooltip(tier, performance) {
    if (performance && performance.fallback) {
        return 'Runway data unavailable. Indicator based on density altitude relative to field elevation only. Verify all performance calculations using your AFM.';
    }
    const basisNote = daPerformanceSelectionBasisNote(performance);
    if (tier === 'warning') {
        return 'Density altitude is dangerously high for average GA aircraft. Verify performance numbers before flight.' + basisNote;
    }
    if (tier === 'caution') {
        return 'Density altitude is higher than normal. Verify performance numbers before flight.' + basisNote;
    }
    return '';
}

function daPerformanceAriaLabel(densityAltitudeFt, tier, performance, distUnit) {
    if (densityAltitudeFt === null || densityAltitudeFt === undefined) {
        return 'Density altitude unavailable';
    }
    const ariaValue = distUnit === 'm'
        ? Math.round(Number(densityAltitudeFt) * 0.3048)
        : Math.round(Number(densityAltitudeFt));
    const unitLabel = distUnit === 'm' ? 'meters' : 'feet';
    const base = `Density altitude ${ariaValue.toLocaleString()} ${unitLabel}`;
    if (performance && performance.fallback) {
        return `${base}. Runway data unavailable; indicator based on density altitude relative to field elevation only. Verify all performance calculations using your AFM.`;
    }
    if (tier === 'warning') {
        return `${base}. Warning: dangerously high for average GA aircraft; verify performance numbers before flight.${daPerformanceSelectionBasisNote(performance)}`;
    }
    if (tier === 'caution') {
        return `${base}. Caution: higher than normal; verify performance numbers before flight.${daPerformanceSelectionBasisNote(performance)}`;
    }
    return base;
}

function formatDensityAltitudePerformanceDisplay(densityAltitudeFt, performance) {
    const da = window.AviationWX && window.AviationWX.densityAltitudePerformance;
    const distUnit = getDistanceUnit();
    if (!da) {
        const value = formatAltitude(densityAltitudeFt);
        const tier = daPerformanceTier(performance);
        const isElevated = tier === 'caution' || tier === 'warning';
        const tierEmoji = isElevated ? (tier === 'warning' ? '🚩' : '⚠️') : '';
        return {
            value,
            emoji: tierEmoji,
            className: isElevated ? 'density-altitude-warning' : '',
            title: daPerformanceTooltip(tier, performance),
            ariaLabel: daPerformanceAriaLabel(densityAltitudeFt, tier, performance, distUnit),
        };
    }
    return da.formatDashboardDisplay(densityAltitudeFt, performance, {
        distUnit: getDistanceUnit(),
        formatValue: (ft) => formatAltitude(ft),
    });
}

// Format rainfall (inches) based on current unit preference
function formatRainfall(inches) {
    if (inches === null || inches === undefined) return '--';
    const unit = getDistanceUnit();
    if (unit === 'm') {
        return inToCm(inches);
    } else {
        return inches.toFixed(2);
    }
}

// Barometer unit preference (user cookie -> airport config -> global config -> hardcoded default)
function getBaroUnit() {
    const unit = getCookie('aviationwx_baro_unit')
        || safeStorageGet('aviationwx_baro_unit')
        || (typeof DEFAULT_PREFERENCES !== 'undefined' && DEFAULT_PREFERENCES.baro_unit)
        || 'inHg';
    return unit;
}

function setBaroUnit(unit) {
    // Set cookie (source of truth, cross-subdomain)
    setCookie('aviationwx_baro_unit', unit);
    // localStorage is updated by setCookie, but ensure it's set
    safeStorageSet('aviationwx_baro_unit', unit);
}

// Convert inHg to hPa (hectopascals/millibars)
function inHgToHPa(inHg) {
    return (inHg * 33.8639).toFixed(1);
}

// Convert inHg to mmHg (millimeters of mercury)
function inHgToMmHg(inHg) {
    return (inHg * 25.4).toFixed(1);
}

// Format pressure based on current unit preference
function formatPressure(inHg) {
    if (inHg === null || inHg === undefined) return '--';
    const unit = getBaroUnit();
    switch (unit) {
        case 'hPa':
            return inHgToHPa(inHg);
        case 'mmHg':
            return inHgToMmHg(inHg);
        default:
            return inHg.toFixed(2);
    }
}

// Get pressure unit label
function getPressureUnit() {
    return getBaroUnit();
}

// Convert statute miles to kilometers
function smToKm(sm) {
    return sm * 1.609344;
}

// Format visibility (statute miles) based on current unit preference
function formatVisibility(sm) {
    if (sm === null || sm === undefined) return '--';  // Failed state
    // Sentinel value 999.0 represents unlimited visibility
    if (sm === 999.0) return 'UNL';
    const unit = getDistanceUnit();
    if (unit === 'm') {
        return smToKm(sm).toFixed(1);
    } else {
        return sm.toFixed(1);
    }
}

// Format ceiling (feet) based on current unit preference
function formatCeiling(ft) {
    if (ft === null || ft === undefined) return null;  // Failed state (shows as '--' in template)
    // Sentinel value 99999 represents unlimited ceiling
    if (ft === 99999) return 'UNL';
    const unit = getDistanceUnit();
    return unit === 'm' ? ftToM(ft) : Math.round(ft);
}

// Wind speed unit preference (user cookie -> airport config -> global config -> hardcoded default)
function getWindSpeedUnit() {
    const unit = getCookie('aviationwx_wind_speed_unit')
        || safeStorageGet('aviationwx_wind_speed_unit')
        || (typeof DEFAULT_PREFERENCES !== 'undefined' && DEFAULT_PREFERENCES.wind_speed_unit)
        || 'kts';
    return unit;
}

function setWindSpeedUnit(unit) {
    // Set cookie (source of truth, cross-subdomain)
    setCookie('aviationwx_wind_speed_unit', unit);
    // localStorage is updated by setCookie, but ensure it's set
    safeStorageSet('aviationwx_wind_speed_unit', unit);
}

// Convert knots to miles per hour
function ktsToMph(kts) {
    return Math.round(kts * 1.15078);
}

// Convert knots to kilometers per hour
function ktsToKmh(kts) {
    return Math.round(kts * 1.852);
}

// Format wind speed based on current unit preference
function formatWindSpeed(kts) {
    if (kts === null || kts === undefined || kts === 0) return '0';
    const unit = getWindSpeedUnit();
    switch (unit) {
        case 'mph':
            return ktsToMph(kts);
        case 'km/h':
            return ktsToKmh(kts);
        default: // 'kts'
            return Math.round(kts);
    }
}

// Get wind speed unit label
function getWindSpeedUnitLabel() {
    const unit = getWindSpeedUnit();
    switch (unit) {
        case 'mph':
            return 'mph';
        case 'km/h':
            return 'km/h';
        default: // 'kts'
            return 'kts';
    }
}

// Temperature unit toggle handler
function initTempUnitToggle() {
    const toggle = document.getElementById('temp-unit-toggle');
    const display = document.getElementById('temp-unit-display');
    if (!toggle || !display) return;

    function updateToggle() {
        const unit = getTempUnit();
        display.textContent = unit === 'C' ? '°C' : '°F';
        toggle.title = `Switch to ${unit === 'C' ? 'Fahrenheit' : 'Celsius'}`;
    }
    
    toggle.addEventListener('click', () => {
        const currentUnit = getTempUnit();
        const newUnit = currentUnit === 'F' ? 'C' : 'F';
        setTempUnit(newUnit);
        updateToggle();
        // Re-render weather data with new unit if we have weather data
        if (currentWeatherData) {
            displayWeather(currentWeatherData);
        }
    });
    
    updateToggle();
}

// Distance unit toggle handler
function initDistanceUnitToggle() {
    const toggle = document.getElementById('distance-unit-toggle');
    const display = document.getElementById('distance-unit-display');
    if (!toggle || !display) return;

    function updateToggle() {
        const unit = getDistanceUnit();
        display.textContent = unit === 'm' ? 'm' : 'ft';
        toggle.title = `Switch to ${unit === 'm' ? 'feet' : 'meters'}`;
    }
    
    toggle.addEventListener('click', () => {
        const currentUnit = getDistanceUnit();
        const newUnit = currentUnit === 'ft' ? 'm' : 'ft';
        setDistanceUnit(newUnit);
        updateToggle();
        // Re-render weather data with new unit if we have weather data
        if (currentWeatherData) {
            displayWeather(currentWeatherData);
        }
    });
    
    updateToggle();
}

// Barometer unit toggle handler
function initBaroUnitToggle() {
    const toggle = document.getElementById('baro-unit-toggle');
    const display = document.getElementById('baro-unit-display');
    
    if (!toggle || !display) return;
    
    function updateToggle() {
        const unit = getBaroUnit();
        display.textContent = unit;
        const nextUnit = unit === 'inHg' ? 'hPa' : (unit === 'hPa' ? 'mmHg' : 'inHg');
        toggle.title = `Switch to ${nextUnit}`;
    }
    
    toggle.addEventListener('click', () => {
        const currentUnit = getBaroUnit();
        // Cycle through: inHg -> hPa -> mmHg -> inHg
        let newUnit;
        switch (currentUnit) {
            case 'inHg':
                newUnit = 'hPa';
                break;
            case 'hPa':
                newUnit = 'mmHg';
                break;
            default:
                newUnit = 'inHg';
        }
        setBaroUnit(newUnit);
        updateToggle();
        // Re-render weather data with new unit if we have weather data
        if (currentWeatherData) {
            displayWeather(currentWeatherData);
        }
    });
    
    updateToggle();
}

// Time format toggle handler
function initTimeFormatToggle() {
    const toggle = document.getElementById('time-format-toggle');
    const display = document.getElementById('time-format-display');
    if (!toggle || !display) return;

    function updateToggle() {
        const format = getTimeFormat();
        display.textContent = format === '24hr' ? '24hr' : '12hr';
        toggle.title = `Switch to ${format === '24hr' ? '12-hour' : '24-hour'} format`;
    }
    
    toggle.addEventListener('click', () => {
        const currentFormat = getTimeFormat();
        const newFormat = currentFormat === '12hr' ? '24hr' : '12hr';
        setTimeFormat(newFormat);
        updateToggle();
        // Update clocks immediately
        updateClocks();
        // Re-render weather data with new format if we have weather data
        if (currentWeatherData) {
            displayWeather(currentWeatherData);
        }
        // Update webcam timestamps to reflect new time format
        if (typeof updateWebcamTimestamps === 'function') {
            updateWebcamTimestamps();
        }
    });
    
    updateToggle();
}

// Initialize temperature unit toggle
// Try multiple initialization methods to ensure it works
function initTempToggle() {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initTempUnitToggle);
    } else {
        // DOM already loaded
        initTempUnitToggle();
    }
}

// Also try immediate initialization in case script is at end of body
if (document.getElementById('temp-unit-toggle')) {
    initTempUnitToggle();
} else {
    initTempToggle();
}

// Initialize distance unit toggle
if (document.getElementById('distance-unit-toggle')) {
    initDistanceUnitToggle();
} else {
    function initDistToggle() {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initDistanceUnitToggle);
        } else {
            initDistanceUnitToggle();
        }
    }
    initDistToggle();
}

// Initialize barometer unit toggle
if (document.getElementById('baro-unit-toggle')) {
    initBaroUnitToggle();
} else {
    function initBaroToggle() {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initBaroUnitToggle);
        } else {
            initBaroUnitToggle();
        }
    }
    initBaroToggle();
}

// Initialize time format toggle
if (document.getElementById('time-format-toggle')) {
    initTimeFormatToggle();
} else {
    function initTimeFormatToggleWrapper() {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initTimeFormatToggle);
        } else {
            initTimeFormatToggle();
        }
    }
    initTimeFormatToggleWrapper();
}

// Theme mode toggle handler
// Four modes: auto (default, follows browser), day, dark (classic dark theme), night (red night vision)
// Night vision red mode protects pilot night vision (scotopic vision)
// On mobile: auto-activates night mode after evening civil twilight until morning civil twilight (unless manually overridden)
// On desktop: manual toggle only
// Manual toggle disables auto mode until the next day
// NIGHT_MODE_DATA (civil twilight times) is declared in the page bootstrap

// Theme modes: 'auto' (default, follows browser), 'day', 'dark' (night is time-based, not stored)
function getThemePreference() {
    var pref = getCookie('aviationwx_theme') || safeStorageGet('aviationwx_theme');
    // Valid stored preferences: auto/day/dark/night
    // Night mode can now be stored when manually selected by user
    if (pref === 'auto' || pref === 'day' || pref === 'dark' || pref === 'night') {
        return pref;
    }
    return 'auto'; // Default to auto (follows browser preference)
}

function setThemePreference(value) {
    setCookie('aviationwx_theme', value);
    safeStorageSet('aviationwx_theme', value);
}

function setThemeManualOverride() {
    var today = NIGHT_MODE_DATA && NIGHT_MODE_DATA.todayDate ? NIGHT_MODE_DATA.todayDate : new Date().toISOString().split('T')[0];
    setCookie('aviationwx_theme_override', today);
    safeStorageSet('aviationwx_theme_override', today);
}

function getCurrentTheme() {
    if (document.body.classList.contains('night-mode')) return 'night';
    if (document.body.classList.contains('dark-mode')) return 'dark';
    if (document.body.classList.contains('light-mode')) return 'day';
    // No class = auto mode (follows browser preference)
    return 'auto';
}

function isNightModeActive() {
    return document.documentElement.classList.contains('night-mode') || 
           document.body.classList.contains('night-mode');
}

function isDarkModeActive() {
    return document.documentElement.classList.contains('dark-mode') || 
           document.body.classList.contains('dark-mode');
}

function applyTheme(theme) {
    // Remove all theme classes
    document.documentElement.classList.remove('night-mode', 'dark-mode', 'light-mode');
    document.body.classList.remove('night-mode', 'dark-mode', 'light-mode');
    
    // Apply the selected theme
    if (theme === 'night') {
        document.documentElement.classList.add('night-mode');
        document.body.classList.add('night-mode');
    } else if (theme === 'dark') {
        document.documentElement.classList.add('dark-mode');
        document.body.classList.add('dark-mode');
    } else if (theme === 'day') {
        document.documentElement.classList.add('light-mode');
        document.body.classList.add('light-mode');
    }
    // auto mode = no class (allows @media prefers-color-scheme to apply)

    if (typeof updatePartnerLogoTiles === 'function') {
        updatePartnerLogoTiles();
    }
}

/**
 * Whether the partner card background is light in the current theme.
 * Mirrors CSS: light-mode and default auto light use the pale tile.
 */
function isPartnerTileBackgroundLight() {
    if (document.body.classList.contains('light-mode')) {
        return true;
    }
    if (document.body.classList.contains('dark-mode') || document.body.classList.contains('night-mode')) {
        return false;
    }
    if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
        return false;
    }
    return true;
}

/**
 * Apply contrast-aware tile classes from server-provided logo luminance.
 * Light logos on light tiles get a dark plaque; dark logos on dark tiles
 * get a light plaque. Thresholds come from the page bootstrap constants.
 */
function updatePartnerLogoTiles() {
    var links = document.querySelectorAll('.partner-link[data-logo-lum]');
    if (!links.length) {
        return;
    }

    var lightTile = isPartnerTileBackgroundLight();
    var lumLight = typeof PARTNER_LOGO_LUM_LIGHT === 'number' ? PARTNER_LOGO_LUM_LIGHT : 0.65;
    var lumDark = typeof PARTNER_LOGO_LUM_DARK === 'number' ? PARTNER_LOGO_LUM_DARK : 0.35;

    for (var i = 0; i < links.length; i++) {
        var link = links[i];
        var lum = parseFloat(link.getAttribute('data-logo-lum'));
        link.classList.remove('partner-link--dark-tile', 'partner-link--light-tile');
        if (!Number.isFinite(lum)) {
            continue;
        }
        if (lightTile && lum > lumLight) {
            link.classList.add('partner-link--dark-tile');
        } else if (!lightTile && lum < lumDark) {
            link.classList.add('partner-link--light-tile');
        }
    }
}

function initPartnerLogoContrastTiles() {
    updatePartnerLogoTiles();
    if (!window.matchMedia) {
        return;
    }
    var darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
    if (typeof darkQuery.addEventListener === 'function') {
        darkQuery.addEventListener('change', updatePartnerLogoTiles);
    } else if (typeof darkQuery.addListener === 'function') {
        darkQuery.addListener(updatePartnerLogoTiles);
    }
}

// Legacy compatibility
function applyNightMode(active) {
    applyTheme(active ? 'night' : 'day');
}

function isMobileDevice() {
    return window.innerWidth <= 768 || ('ontouchstart' in window);
}

function isNightTimeAtAirport() {
    if (!NIGHT_MODE_DATA || !NIGHT_MODE_DATA.timezone) return false;
    if (NIGHT_MODE_DATA.polarNight) return true;
    if (NIGHT_MODE_DATA.nightStartHour === undefined || NIGHT_MODE_DATA.nightEndHour === undefined) return false;

    try {
        var now = new Date();
        var formatter = new Intl.DateTimeFormat('en-US', {
            timeZone: NIGHT_MODE_DATA.timezone,
            hour: 'numeric',
            minute: 'numeric',
            hour12: false
        });
        var parts = formatter.formatToParts(now);
        var hour = 0, minute = 0;
        parts.forEach(function(p) {
            if (p.type === 'hour') hour = parseInt(p.value, 10);
            if (p.type === 'minute') minute = parseInt(p.value, 10);
        });

        var currentMins = hour * 60 + minute;
        var nightStartMins = NIGHT_MODE_DATA.nightStartHour * 60 + NIGHT_MODE_DATA.nightStartMin;
        var nightEndMins = NIGHT_MODE_DATA.nightEndHour * 60 + NIGHT_MODE_DATA.nightEndMin;

        return currentMins >= nightStartMins || currentMins < nightEndMins;
    } catch (e) {
        return false;
    }
}

function getTodayInAirportTimezone() {
    if (!NIGHT_MODE_DATA || !NIGHT_MODE_DATA.timezone) {
        return new Date().toISOString().split('T')[0];
    }
    try {
        var now = new Date();
        var formatter = new Intl.DateTimeFormat('en-CA', {
            timeZone: NIGHT_MODE_DATA.timezone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit'
        });
        return formatter.format(now); // Returns YYYY-MM-DD format
    } catch (e) {
        return new Date().toISOString().split('T')[0];
    }
}

function hasManualOverrideToday() {
    // Check both old and new cookie names for backwards compatibility
    var override = getCookie('aviationwx_theme_override')
        || safeStorageGet('aviationwx_theme_override')
        || getCookie('aviationwx_night_override')
        || safeStorageGet('aviationwx_night_override');
    if (!override) return false;
    var today = getTodayInAirportTimezone();
    return override === today;
}

function initThemeToggle() {
    var toggle = document.getElementById('night-mode-toggle');
    var icon = document.getElementById('night-mode-icon');
    if (!toggle || !icon) return;
    
    // Track current preference mode (auto/day/dark/night-visual)
    // This is separate from the visual theme applied to the page
    var currentPreference = getThemePreference(); // Returns 'auto', 'day', or 'dark'
    
    // Check if we're in mobile night mode (visual night, not a preference)
    var visualTheme = getCurrentTheme();
    var isInMobileNightMode = (visualTheme === 'night');
    
    function updateToggle() {
        var visualTheme = getCurrentTheme();
        
        // If in night mode (mobile auto-night or manual), show night icon
        if (visualTheme === 'night' || currentPreference === 'night') {
            icon.textContent = '🌙';
            toggle.title = 'Night vision mode - click to switch to auto mode';
        } else if (visualTheme === 'auto' || currentPreference === 'auto') {
            // Auto mode - show auto icon regardless of visual appearance
            icon.textContent = '🔄';
            toggle.title = 'Auto mode (follows browser preference) - click to switch to day mode';
        } else if (currentPreference === 'dark') {
            icon.textContent = '🌑';
            toggle.title = 'Dark mode - click to switch to night vision mode';
        } else {
            // day mode
            icon.textContent = '☀️';
            toggle.title = 'Day mode - click to switch to dark mode';
        }
    }
    
    toggle.addEventListener('click', function() {
        var visualTheme = getCurrentTheme();
        var newPreference;
        var newVisualTheme;
        
        // Cycle: auto -> day -> dark -> night -> auto
        // Note: 'night' in this context means the user explicitly chose night vision mode
        if (visualTheme === 'night') {
            // From night (visual) -> auto
            newPreference = 'auto';
            newVisualTheme = 'auto';
        } else if (currentPreference === 'auto') {
            // From auto -> day
            newPreference = 'day';
            newVisualTheme = 'day';
        } else if (currentPreference === 'day') {
            // From day -> dark
            newPreference = 'dark';
            newVisualTheme = 'dark';
        } else if (currentPreference === 'dark') {
            // From dark -> night (manually selected by user)
            newPreference = 'night'; // Saved to cookie so it persists
            newVisualTheme = 'night';
        } else {
            // Fallback: go to auto
            newPreference = 'auto';
            newVisualTheme = 'auto';
        }
        
        // Apply the visual theme
        applyTheme(newVisualTheme);
        
        // Update tracked preference
        currentPreference = newPreference;
        
        // Save preference to cookie (auto/day/dark/night)
        // Night mode IS saved when manually selected by user
        if (newPreference === 'auto' || newPreference === 'day' || newPreference === 'dark' || newPreference === 'night') {
            setThemePreference(newPreference);
        }
        
        // Set manual override for today (disables mobile auto-night until tomorrow)
        setThemeManualOverride();
        
        // Update button display
        updateToggle();
        
        // Defer canvas redraw so DOM/classes are fully applied before we read theme
        if (typeof updateWindVisual === 'function' && currentWeatherData) {
            requestAnimationFrame(function() {
                updateWindVisual(currentWeatherData);
            });
        }
    });
    
    // Sync with initial state (might have been set by inline script in head)
    // This must happen BEFORE updateToggle() so it reads the correct theme
    if (document.documentElement.classList.contains('night-mode')) {
        document.body.classList.add('night-mode');
    } else if (document.documentElement.classList.contains('dark-mode')) {
        document.body.classList.add('dark-mode');
    } else if (document.documentElement.classList.contains('light-mode')) {
        document.body.classList.add('light-mode');
    }
    // Note: No classes = auto mode (CSS @media handles styling)
    
    // Initial update (after sync)
    updateToggle();
    
    // Listen for browser preference changes when in auto mode
    if (window.matchMedia) {
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function(e) {
            // Only react if we're in auto mode and not in mobile night mode
            if (currentPreference === 'auto' && getCurrentTheme() !== 'night') {
                applyTheme('auto'); // Reapply auto mode (removes all classes)
                if (typeof updateWindVisual === 'function' && currentWeatherData) {
                    requestAnimationFrame(function() { updateWindVisual(currentWeatherData); });
                }
            }
        });
    }
}

// Legacy alias
function initNightModeToggle() {
    initThemeToggle();
}

// Check browser/OS dark mode preference
function browserPrefersDark() {
    return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
}

// Auto-detect night mode on mobile (runs periodically)
function checkNightModeAuto() {
    // Only auto-switch on mobile
    if (!isMobileDevice()) return;
    
    // Don't auto-switch if user manually toggled today
    if (hasManualOverrideToday()) return;
    
    var shouldBeNight = isNightTimeAtAirport();
    var currentTheme = getCurrentTheme();
    var savedPref = getThemePreference();
    var isCurrentlyNight = (currentTheme === 'night');
    
    // If user has manually saved night mode, respect it
    if (savedPref === 'night') {
        // User wants night mode - keep it unless it's daytime and they haven't overridden
        if (!shouldBeNight && !hasManualOverrideToday()) {
            // It's daytime, exit night mode, return to auto
            applyTheme('auto');
            setThemePreference('auto');
            updateThemeToggleDisplay();
            if (typeof updateWindVisual === 'function' && currentWeatherData) {
                updateWindVisual(currentWeatherData);
            }
        }
        return; // Otherwise stay in night mode
    }
    
    if (shouldBeNight !== isCurrentlyNight) {
        // Determine target theme
        var targetTheme;
        if (shouldBeNight) {
            targetTheme = 'night';
        } else {
            // Transitioning from night to daytime at sunrise
            // Use saved preference: day/dark are explicit, auto removes classes
            if (savedPref === 'day' || savedPref === 'dark') {
                targetTheme = savedPref;
            } else {
                // Auto mode: remove all classes, let CSS handle it
                targetTheme = 'auto';
            }
        }
        
        applyTheme(targetTheme);
        
        // Update toggle display
        updateThemeToggleDisplay();
        
        // Update wind canvas if needed
        if (typeof updateWindVisual === 'function' && currentWeatherData) {
            updateWindVisual(currentWeatherData);
        }
    }
}

// Initialize night mode toggle
if (document.getElementById('night-mode-toggle')) {
    initNightModeToggle();
} else {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initNightModeToggle);
    } else {
        initNightModeToggle();
    }
}

if (document.querySelector('.partner-link[data-logo-lum]')) {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPartnerLogoContrastTiles);
    } else {
        initPartnerLogoContrastTiles();
    }
}

// Check for night mode auto-switch every minute (on mobile)
setInterval(checkNightModeAuto, 60000);

// Also check immediately after page load (in case of timezone edge cases)
setTimeout(checkNightModeAuto, 1000);

// Listen for browser/OS theme preference changes
// This allows real-time updates when user changes system dark mode
// But only if user hasn't set a manual preference
if (window.matchMedia) {
    var darkModeQuery = window.matchMedia('(prefers-color-scheme: dark)');
    
    function handleBrowserThemeChange(e) {
        // Don't switch if user manually toggled today
        // This respects their choice for the current session
        if (hasManualOverrideToday()) return;
        
        // Don't switch if mobile and it's nighttime (night mode takes priority)
        if (isMobileDevice() && isNightTimeAtAirport()) return;
        
        // Only switch if we're in auto mode
        var pref = getThemePreference();
        if (pref !== 'auto') return;
        
        var currentTheme = getCurrentTheme();
        
        // If in auto mode and not in night mode, reapply auto (CSS will handle the visual change)
        if (currentTheme !== 'night') {
            applyTheme('auto'); // This removes all classes, letting CSS handle it
            updateThemeToggleDisplay();
            
            // Update wind canvas colors
            if (typeof updateWindVisual === 'function' && currentWeatherData) {
                updateWindVisual(currentWeatherData);
            }
        }
    }
    
    // Modern browsers
    if (darkModeQuery.addEventListener) {
        darkModeQuery.addEventListener('change', handleBrowserThemeChange);
    } else if (darkModeQuery.addListener) {
        // Older browsers (Safari < 14)
        darkModeQuery.addListener(handleBrowserThemeChange);
    }
}

// Helper to update toggle display from outside initThemeToggle
function updateThemeToggleDisplay() {
    var toggle = document.getElementById('night-mode-toggle');
    var icon = document.getElementById('night-mode-icon');
    if (!toggle || !icon) return;
    
    var visualTheme = getCurrentTheme();
    var preference = getThemePreference();
    
    // If in night mode (visual or saved preference), show night icon
    if (visualTheme === 'night' || preference === 'night') {
        icon.textContent = '🌙';
        toggle.title = 'Night vision mode - click to switch to auto mode';
    } else if (visualTheme === 'auto' || preference === 'auto') {
        // Auto mode - show auto icon regardless of visual appearance
        icon.textContent = '🔄';
        toggle.title = 'Auto mode (follows browser preference) - click to switch to day mode';
    } else if (preference === 'dark') {
        icon.textContent = '🌑';
        toggle.title = 'Dark mode - click to switch to night vision mode';
    } else {
        // day mode
        icon.textContent = '☀️';
        toggle.title = 'Day mode - click to switch to dark mode';
    }
}

// Wind speed unit toggle handler
function initWindSpeedUnitToggle() {
    const toggle = document.getElementById('wind-speed-unit-toggle');
    const display = document.getElementById('wind-speed-unit-display');
    if (!toggle || !display) return;

    function updateToggle() {
        const unit = getWindSpeedUnit();
        display.textContent = getWindSpeedUnitLabel();
        
        // Determine next unit for tooltip
        let nextUnit = 'mph';
        if (unit === 'kts') nextUnit = 'mph';
        else if (unit === 'mph') nextUnit = 'km/h';
        else nextUnit = 'kts';
        
        toggle.title = `Switch to ${nextUnit === 'mph' ? 'miles per hour' : nextUnit === 'km/h' ? 'kilometers per hour' : 'knots'}`;
    }
    
    toggle.addEventListener('click', () => {
        const currentUnit = getWindSpeedUnit();
        // Cycle: kts -> mph -> km/h -> kts
        let newUnit = 'kts';
        if (currentUnit === 'kts') newUnit = 'mph';
        else if (currentUnit === 'mph') newUnit = 'km/h';
        else newUnit = 'kts';
        
        setWindSpeedUnit(newUnit);
        updateToggle();
        // Re-render wind data with new unit if we have weather data
        if (currentWeatherData) {
            updateWindVisual(currentWeatherData);
            if (window.AviationWX && typeof window.AviationWX.renderRunwayDisplay === 'function') {
                const refreshIntervalSeconds = (AIRPORT_DATA && AIRPORT_DATA.weather_refresh_seconds)
                    ? AIRPORT_DATA.weather_refresh_seconds
                    : 60;
                window.AviationWX.renderRunwayDisplay(
                    sanitizeWeatherDataForDisplay(currentWeatherData, refreshIntervalSeconds)
                );
            }
        }
    });
    
    updateToggle();
}

// Initialize wind speed unit toggle
if (document.getElementById('wind-speed-unit-toggle')) {
    initWindSpeedUnitToggle();
} else {
    function initWindToggle() {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initWindSpeedUnitToggle);
        } else {
            initWindSpeedUnitToggle();
        }
    }
    initWindToggle();
}

// Set weather last updated time to relative
function updateWeatherTimestamp() {
    try {
        const weatherEl = document.getElementById('weather-last-updated');
        const windEl = document.getElementById('wind-last-updated');
        if (!weatherEl && !windEl) {
            console.warn('[Weather] Timestamp elements not found');
            return;
        }
        const setBoth = function (text) {
            if (weatherEl) {
                weatherEl.textContent = text;
            }
            if (windEl) {
                windEl.textContent = text;
            }
        };
        if (weatherLastUpdated === null) {
            setBoth('--');
            return;
        }
        if (!Number.isFinite(weatherLastUpdated.getTime())) {
            setBoth('--');
            return;
        }

    // When clock skew detected: show absolute observation time only (no relative - client time unreliable)
    if (clientClockSkewDetected) {
        const timeStr = formatObservationTimeForClockSkew(Math.floor(weatherLastUpdated.getTime() / 1000));
        setBoth(timeStr);
        // Hide staleness warnings - we cannot compute them reliably when client clock is wrong
        const weatherWarningEl = document.getElementById('weather-timestamp-warning');
        const windWarningEl = document.getElementById('wind-timestamp-warning');
        if (weatherWarningEl) weatherWarningEl.style.display = 'none';
        if (windWarningEl) windWarningEl.style.display = 'none';
        return;
    }
    
    const now = new Date();
    const diffSeconds = Math.floor((now - weatherLastUpdated) / 1000);
    
    // Determine if using METAR-only source (all sources are METAR type)
    const isMetarOnly = airportIsMetarOnlyClient();
    
    // Get weather refresh interval (default to 60 seconds if not configured)
    // Ensure minimum value to prevent invalid thresholds
    const weatherRefreshSeconds = Math.max(1, (AIRPORT_DATA && AIRPORT_DATA.weather_refresh_seconds) 
        ? AIRPORT_DATA.weather_refresh_seconds 
        : 60);
    
    // Use METAR-specific thresholds when using METAR-only source
    // METARs are published hourly, so thresholds are based on hours, not minutes
    // For non-METAR sources, use multiplier-based thresholds (similar to webcams)
    // Use 3-tier staleness model (warning, error, failclosed)
    // METAR has its own thresholds since it's only published hourly
    let warningThreshold, errorThreshold;
    if (isMetarOnly) {
        warningThreshold = METAR_STALE_WARNING_SECONDS;
        errorThreshold = METAR_STALE_ERROR_SECONDS;
    } else {
        warningThreshold = STALE_WARNING_SECONDS;
        errorThreshold = STALE_ERROR_SECONDS;
    }
    
    const isStale = diffSeconds >= warningThreshold;
    const isVeryStale = diffSeconds >= errorThreshold;
    
    // Show/hide warning elements based on staleness
    const weatherWarningEl = document.getElementById('weather-timestamp-warning');
    const windWarningEl = document.getElementById('wind-timestamp-warning');
    if (weatherWarningEl) {
        weatherWarningEl.style.display = (isStale || isVeryStale) ? 'inline' : 'none';
    }
    if (windWarningEl) {
        windWarningEl.style.display = (isStale || isVeryStale) ? 'inline' : 'none';
    }
    
    // Format timestamp: show actual time with relative time in parentheses if >= 1 hour, otherwise relative time only
    let timeStr;
    if (diffSeconds < 0) {
        timeStr = 'just now';
    } else if (diffSeconds >= 3600) {
        // Show actual time with relative time in parentheses (>= 1 hour)
        try {
            const defaultTimezone = typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC';
            const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || defaultTimezone;
            const timeFormat = getTimeFormat();
            
            const timeOptions = {
                timeZone: timezone,
                hour: 'numeric',
                minute: '2-digit',
                second: '2-digit',
                hour12: timeFormat === '12hr'
            };
            
            const actualTime = weatherLastUpdated.toLocaleTimeString('en-US', timeOptions);
            const relativeTime = formatRelativeTime(diffSeconds);
            
            // Zero-width space before parenthesis allows responsive wrapping
            timeStr = `${actualTime}\u200B (${relativeTime})`;
        } catch (error) {
            console.error('[WeatherTimestamp] Error formatting timestamp:', error);
            timeStr = formatRelativeTime(diffSeconds);
        }
    } else {
        // Show only relative time for recent updates (< 1 hour)
        timeStr = formatRelativeTime(diffSeconds);
    }
    
        setBoth(timeStr);
        
        // Apply visual styling based on staleness
        [weatherEl, windEl].filter(Boolean).forEach(el => {
            if (isVeryStale) {
                el.style.color = '#c00'; // Red for very stale
                el.style.fontWeight = 'bold';
            } else if (isStale) {
                el.style.color = '#f80'; // Orange for stale
                el.style.fontWeight = '500';
            } else {
                el.style.color = '#666'; // Gray for fresh
                el.style.fontWeight = 'normal';
            }
        });
    } catch (error) {
        console.error('[Weather] Error updating weather timestamp:', error);
        // Silently fail - don't break weather display
    }
}

/**
 * Sync status banners (maintenance, outage) to match state
 * Maintenance suppresses outage banner. Call updateOutageBannerTimestamp after when outage banner added.
 *
 * @param {Object} state Banner state
 * @param {boolean} state.maintenance Whether airport is in maintenance mode
 * @param {boolean} state.in_outage Whether all data sources are stale
 * @param {boolean} state.limited_availability Whether airport has limited availability (off-grid/solar/battery)
 * @param {number} state.newest_timestamp Unix timestamp of newest stale data (0 when not in outage)
 */
function syncBannerState(state) {
    const container = document.getElementById('status-banners');
    if (!container) {
        return;
    }
    container.innerHTML = '';
    let addedOutageBanner = false;
    if (state.maintenance) {
        const maintenanceBanner = document.createElement('div');
        maintenanceBanner.className = 'maintenance-banner';
        maintenanceBanner.textContent = '\u26A0\uFE0F This airport is currently under maintenance. Data may be missing or unreliable.';
        container.appendChild(maintenanceBanner);
    }
    if (state.in_outage && !state.maintenance && state.newest_timestamp > 0) {
        const outageBanner = document.createElement('div');
        outageBanner.id = 'data-outage-banner';
        outageBanner.className = 'data-outage-banner' + (state.limited_availability ? ' data-outage-banner-limited-availability' : '');
        outageBanner.dataset.newestTimestamp = state.newest_timestamp.toString();
        const isLimited = state.limited_availability;
        outageBanner.innerHTML = (isLimited ? '\uD83E\uDEAB Data unavailable. This site often powers down at night or when the battery is low. It will recover and come back online when conditions allow.<br>Latest data: ' : '\u26A0\uFE0F Data Outage Detected: All local data sources are currently offline due to a local outage.<br>The latest information shown is from ') +
            '<span id="outage-newest-time">--</span>' +
            (isLimited ? '.' : ' and may not reflect current conditions.<br>Data will automatically update once the local site is back online.');
        container.appendChild(outageBanner);
        addedOutageBanner = true;
    }
    if (addedOutageBanner) {
        updateOutageBannerTimestamp();
    }
}

/**
 * Apply outage banner and supplemental fail-closed weather display on one path.
 *
 * @param {Object} state Banner and outage state (same shape as syncBannerState)
 * @returns {void}
 */
function syncOutageDisplayState(state) {
    const apply = window.AviationWX && window.AviationWX.applyOutageDisplayState;
    if (typeof apply === 'function') {
        apply(state, {
            syncBannerState: syncBannerState,
            hideSupplementalRemoteFieldsIfOutage: hideSupplementalRemoteFieldsIfOutage,
        });
        return;
    }
    syncBannerState(state);
    hideSupplementalRemoteFieldsIfOutage(!!state.in_outage);
}

/**
 * Fetch outage status from server and sync banners
 * Called periodically to sync with server state
 */
async function fetchOutageStatus() {
    if (!AIRPORT_ID) {
        return;
    }
    try {
        const baseUrl = window.location.protocol + '//' + window.location.host;
        const url = `${baseUrl}/api/outage-status.php?airport=${encodeURIComponent(AIRPORT_ID)}`;
        const response = await fetch(url, {
            method: 'GET',
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        });
        if (!response.ok) {
            console.warn('[OutageBanner] Failed to fetch outage status:', response.status);
            return;
        }
        const data = await response.json();
        if (!data.success) {
            console.warn('[OutageBanner] Server returned error:', data.error);
            return;
        }
        syncOutageDisplayState({
            maintenance: data.maintenance || false,
            in_outage: data.in_outage || false,
            limited_availability: data.limited_availability || false,
            newest_timestamp: data.newest_timestamp || 0
        });
    } catch (error) {
        console.warn('[OutageBanner] Error fetching outage status:', error);
    }
}

/**
 * True when configured METAR is supplemental remote (does not count for site health).
 */
function isSupplementalMetarForOutageClient() {
    const hasRuntimeAttribution = currentWeatherData
        && currentWeatherData._field_station_map
        && typeof currentWeatherData._field_station_map === 'object'
        && Object.keys(currentWeatherData._field_station_map).length > 0;
    if (!hasRuntimeAttribution
        && typeof SUPPLEMENTAL_OUTAGE_CONFIG !== 'undefined'
        && SUPPLEMENTAL_OUTAGE_CONFIG
        && typeof SUPPLEMENTAL_OUTAGE_CONFIG.is_supplemental_metar === 'boolean') {
        return SUPPLEMENTAL_OUTAGE_CONFIG.is_supplemental_metar;
    }
    const hasSources = AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.length > 0;
    const hasPrimarySource = hasSources && !AIRPORT_DATA.weather_sources.every(s => s.type === 'metar');
    const hasWebcams = AIRPORT_DATA?.webcams?.length > 0;
    const hasOnFieldInfrastructure = hasPrimarySource || hasWebcams;
    if (!hasOnFieldInfrastructure) {
        return false;
    }
    const hasMetar = hasSources && AIRPORT_DATA.weather_sources.some(s => s.type === 'metar');
    if (!hasMetar) {
        return false;
    }
    const airportIcao = AIRPORT_DATA?.icao ? String(AIRPORT_DATA.icao).toUpperCase() : '';
    const stationMap = currentWeatherData?._field_station_map || {};
    const stationFields = ['visibility', 'ceiling', 'cloud_cover', 'wind_speed', 'temperature'];
    let activeStation = null;
    for (const field of stationFields) {
        if (stationMap[field]) {
            activeStation = stationMap[field];
            break;
        }
    }
    if (!activeStation) {
        const metarSource = AIRPORT_DATA.weather_sources.find(s => s.type === 'metar');
        activeStation = metarSource?.station_id || null;
    }
    if (activeStation) {
        activeStation = String(activeStation).toUpperCase();
    }
    if (airportIcao && activeStation && activeStation === airportIcao) {
        return false;
    }
    return true;
}

/**
 * Fallback when SUPPLEMENTAL_OUTAGE_CONFIG is missing (stale HTML shell).
 * Keep aligned with AggregationPolicy::supplementalOutageHiddenFields().
 */
const SUPPLEMENTAL_OUTAGE_HIDDEN_FIELDS_FALLBACK = [
    'temperature',
    'dewpoint',
    'humidity',
    'pressure',
    'precip_accum',
    'wind_speed',
    'wind_direction',
    'gust_speed',
    'visibility',
    'ceiling',
    'cloud_cover',
    'temperature_f',
    'dewpoint_f',
    'dewpoint_spread',
    'gust_factor',
    'pressure_altitude',
    'density_altitude',
    'flight_category',
    'flight_category_class',
    'wind_direction_magnetic',
    'peak_gust_today',
    'peak_gust_time',
    'temp_high_today',
    'temp_low_today',
    'temp_high_ts',
    'temp_low_ts',
    'raw_metar',
    'metar_visibility_reported',
    'metar_ceiling_reported',
];

/**
 * @returns {string[]}
 */
function getSupplementalOutageHiddenFields() {
    if (typeof SUPPLEMENTAL_OUTAGE_CONFIG !== 'undefined'
        && SUPPLEMENTAL_OUTAGE_CONFIG
        && Array.isArray(SUPPLEMENTAL_OUTAGE_CONFIG.hidden_fields)) {
        return SUPPLEMENTAL_OUTAGE_CONFIG.hidden_fields;
    }
    return SUPPLEMENTAL_OUTAGE_HIDDEN_FIELDS_FALLBACK;
}

/**
 * @returns {boolean}
 */
function airportIsMetarOnlyClient() {
    if (typeof SUPPLEMENTAL_OUTAGE_CONFIG !== 'undefined'
        && SUPPLEMENTAL_OUTAGE_CONFIG
        && typeof SUPPLEMENTAL_OUTAGE_CONFIG.is_metar_only === 'boolean') {
        return SUPPLEMENTAL_OUTAGE_CONFIG.is_metar_only;
    }
    if (!AIRPORT_DATA || !AIRPORT_DATA.weather_sources || !Array.isArray(AIRPORT_DATA.weather_sources)) {
        return false;
    }
    if (AIRPORT_DATA.weather_sources.length === 0) {
        return false;
    }
    return AIRPORT_DATA.weather_sources.every(s => s.type === 'metar');
}

/**
 * Anchor display timestamps to on-field infrastructure during supplemental outage fail-closed.
 *
 * @param {object} weather Weather payload (modified in place)
 * @returns {void}
 */
function anchorSupplementalOutageDisplayTimestampsClient(weather) {
    const wt = window.AviationWX && window.AviationWX.weatherTimestamp;
    if (!wt || typeof wt.stripSupplementalMetarTimestampMetadata !== 'function') {
        return;
    }
    wt.stripSupplementalMetarTimestampMetadata(weather);
    const onFieldTs = typeof wt.pickOnFieldObservationUnixTimestamp === 'function'
        ? wt.pickOnFieldObservationUnixTimestamp(weather)
        : null;
    if (onFieldTs === null) {
        weather.last_updated = null;
        weather.last_updated_iso = null;
        return;
    }
    weather.last_updated = onFieldTs;
    weather.last_updated_iso = new Date(onFieldTs * 1000).toISOString();
}

/**
 * Refresh wind/weather "Last updated" from currentWeatherData after supplemental fail-closed.
 */
function refreshWeatherLastUpdatedFromCurrentData() {
    if (!currentWeatherData) {
        return;
    }
    weatherLastUpdated = resolveWeatherLastUpdatedDate(currentWeatherData);
    updateWeatherTimestamp();
}

/**
 * Hide all supplemental remote weather fields when on-field infrastructure is in outage.
 */
function hideSupplementalRemoteFieldsIfOutage(inOutage) {
    if (!inOutage || !currentWeatherData || !isSupplementalMetarForOutageClient()) {
        updateWeatherSourceAttributionVisibility(false);
        return;
    }
    for (const field of getSupplementalOutageHiddenFields()) {
        if (Object.prototype.hasOwnProperty.call(currentWeatherData, field)) {
            currentWeatherData[field] = null;
        }
    }
    currentWeatherData.visibility_greater_than = false;
    currentWeatherData.flight_category_class = '';
    anchorSupplementalOutageDisplayTimestampsClient(currentWeatherData);
    if (typeof displayWeather === 'function') {
        displayWeather(currentWeatherData);
    }
    if (typeof updateWindVisual === 'function') {
        try {
            updateWindVisual(currentWeatherData);
        } catch (e) {
            console.error('[Weather] updateWindVisual failed (supplemental fail-closed):', e);
        }
    }
    updateWeatherSourceAttributionVisibility(true);
    refreshWeatherLastUpdatedFromCurrentData();
}

/**
 * Hide weather source attribution when supplemental remote data is fail-closed hidden.
 *
 * @param {boolean} hide When true, hide attribution block
 */
function updateWeatherSourceAttributionVisibility(hide) {
    const el = document.getElementById('weather-source-attribution');
    if (!el) {
        return;
    }
    el.style.display = hide ? 'none' : '';
}

/**
 * Check if all configured data sources are stale and sync banner state
 * Called after weather data updates and webcam updates
 * Uses client-side data for immediate feedback
 */
function checkAndUpdateOutageBanner() {
    try {
        const maintenance = AIRPORT_DATA && AIRPORT_DATA.maintenance === true;
        const limitedAvailability = AIRPORT_DATA && AIRPORT_DATA.limited_availability === true;
        const outageThresholdSeconds = OUTAGE_BANNER_THRESHOLD_SECONDS;
        const now = Math.floor(Date.now() / 1000);
        const sources = [];
        let newestTimestamp = 0;
        const hasSources = AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.length > 0;
        const hasPrimarySource = hasSources && !AIRPORT_DATA.weather_sources.every(s => s.type === 'metar');
        if (hasPrimarySource) {
            // obs_time_primary only - last_updated includes METAR and would mask local station outage
            if (currentWeatherData) {
                const primaryTimestamp = (currentWeatherData.obs_time_primary && currentWeatherData.obs_time_primary > 0)
                    ? currentWeatherData.obs_time_primary
                    : 0;
                if (primaryTimestamp > 0) {
                    const age = now - primaryTimestamp;
                    const isStale = age >= outageThresholdSeconds;
                    sources.push({ name: 'primary', timestamp: primaryTimestamp, age, stale: isStale });
                    if (primaryTimestamp > newestTimestamp) {
                        newestTimestamp = primaryTimestamp;
                    }
                } else {
                    sources.push({ name: 'primary', timestamp: 0, age: Infinity, stale: true });
                }
            } else {
                sources.push({ name: 'primary', timestamp: 0, age: Infinity, stale: true });
            }
        }
        const hasMetar = hasSources && AIRPORT_DATA.weather_sources.some(s => s.type === 'metar');
        if (hasMetar) {
            if (currentWeatherData) {
                let metarTimestamp = (currentWeatherData.obs_time_metar && currentWeatherData.obs_time_metar > 0)
                    ? currentWeatherData.obs_time_metar
                    : (currentWeatherData.last_updated_metar && currentWeatherData.last_updated_metar > 0)
                        ? currentWeatherData.last_updated_metar : 0;
                if (metarTimestamp > 0) {
                    const age = now - metarTimestamp;
                    sources.push({ name: 'metar', timestamp: metarTimestamp, age, stale: age >= outageThresholdSeconds });
                    if (metarTimestamp > newestTimestamp) {
                        newestTimestamp = metarTimestamp;
                    }
                } else {
                    sources.push({ name: 'metar', timestamp: 0, age: Infinity, stale: true });
                }
            } else {
                sources.push({ name: 'metar', timestamp: 0, age: Infinity, stale: true });
            }
        }
        let webcamNewestTimestamp = 0;
        if (AIRPORT_DATA && AIRPORT_DATA.webcams && Array.isArray(AIRPORT_DATA.webcams) && AIRPORT_DATA.webcams.length > 0) {
            let webcamStaleCount = 0;
            AIRPORT_DATA.webcams.forEach((cam, index) => {
                const timestamp = CAM_TS[index] || 0;
                if (timestamp > 0) {
                    const age = now - timestamp;
                    if (age >= outageThresholdSeconds) {
                        webcamStaleCount++;
                    }
                    if (timestamp > webcamNewestTimestamp) {
                        webcamNewestTimestamp = timestamp;
                    }
                } else {
                    webcamStaleCount++;
                }
            });
            const allWebcamsStale = (webcamStaleCount === AIRPORT_DATA.webcams.length);
            sources.push({ name: 'webcams', stale: allWebcamsStale, total: AIRPORT_DATA.webcams.length, stale_count: webcamStaleCount, newestTimestamp: webcamNewestTimestamp });
            if (allWebcamsStale && webcamNewestTimestamp > 0 && webcamNewestTimestamp > newestTimestamp) {
                newestTimestamp = webcamNewestTimestamp;
            }
        }
        // Supplemental remote METAR must not clear outage when on-field infrastructure is down
        const excludeSupplementalMetar = hasMetar && isSupplementalMetarForOutageClient();
        const sourcesToCheck = excludeSupplementalMetar
            ? sources.filter(s => s.name !== 'metar')
            : sources;
        let allStale = sourcesToCheck.length > 0 && sourcesToCheck.every(s => s.stale);
        if (sources.length === 0) {
            syncOutageDisplayState({ maintenance, in_outage: false, limited_availability: false, newest_timestamp: 0 });
            return;
        }
        let tsForBanner = newestTimestamp;
        if (excludeSupplementalMetar && allStale) {
            tsForBanner = 0;
            const primarySrc = sources.find(s => s.name === 'primary');
            if (primarySrc && primarySrc.timestamp) {
                tsForBanner = Math.max(tsForBanner, primarySrc.timestamp);
            }
            const webcamSrc = sources.find(s => s.name === 'webcams');
            if (webcamSrc && webcamSrc.newestTimestamp) {
                tsForBanner = Math.max(tsForBanner, webcamSrc.newestTimestamp);
            }
            if (tsForBanner === 0) {
                tsForBanner = now;
            }
        }
        const inOutage = !maintenance && allStale && tsForBanner > 0;
        syncOutageDisplayState({
            maintenance,
            in_outage: inOutage,
            limited_availability: inOutage && limitedAvailability,
            newest_timestamp: inOutage ? tsForBanner : 0
        });
    } catch (error) {
        console.error('[Weather] Error in checkAndUpdateOutageBanner:', error);
    }
}

/**
 * Update the timestamp display in the outage banner
 */
function updateOutageBannerTimestamp() {
    const banner = document.getElementById('data-outage-banner');
    if (!banner) {
        return;
    }
    
    const timestampElem = document.getElementById('outage-newest-time');
    if (!timestampElem) {
        return;
    }
    
    const newestTimestamp = parseInt(banner.dataset.newestTimestamp || '0');
    if (!newestTimestamp || newestTimestamp <= 0) {
        timestampElem.textContent = 'unknown time';
        return;
    }
    
    // Format timestamp similar to other timestamp displays on the page
    try {
        const timestampDate = new Date(newestTimestamp * 1000);
        const now = new Date();
        const diffSeconds = Math.floor((now - timestampDate) / 1000);
        
        // Get airport timezone
        const defaultTimezone = typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC';
        const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || defaultTimezone;
        
        // Format: "December 19, 2024 at 2:30 PM PST" or relative if < 24 hours
        let formattedTime;
        if (diffSeconds < 86400) {
            // Less than 24 hours: show relative time
            const hours = Math.floor(diffSeconds / 3600);
            const minutes = Math.floor((diffSeconds % 3600) / 60);
            
            if (hours === 0) {
                formattedTime = minutes + (minutes === 1 ? ' minute' : ' minutes') + ' ago';
            } else {
                const minStr = minutes > 0 ? ' ' + minutes + (minutes === 1 ? ' minute' : ' minutes') : '';
                formattedTime = hours + (hours === 1 ? ' hour' : ' hours') + minStr + ' ago';
            }
        } else {
            // 24 hours or more: show absolute time with timezone
            const formatter = new Intl.DateTimeFormat('en-US', {
                timeZone: timezone,
                month: 'long',
                day: 'numeric',
                year: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
                hour12: true
            });
            
            const tzAbbr = getTimezoneAbbreviation(timestampDate);
            formattedTime = formatter.format(timestampDate) + ' ' + tzAbbr;
        }
        
        timestampElem.textContent = formattedTime;
    } catch (error) {
        console.error('[OutageBanner] Error formatting timestamp:', error);
        timestampElem.textContent = 'unknown time';
    }
}

// Track fetching state for visual indicators
let isFetchingWeather = false;

// Fetch weather data
// Parameters:
//   forceRefresh: if true, bypass cache to force a fresh fetch
async function fetchWeather(forceRefresh = false) {
    // Prevent concurrent fetches
    if (isFetchingWeather && !forceRefresh) {
        console.log('[Weather] Fetch already in progress, skipping...');
        return;
    }
    
    try {
        isFetchingWeather = true;
        
        // Check if existing data is stale (older than 2x refresh interval)
        // Calculate force refresh threshold based on weather refresh interval
        const weatherRefreshMs = (AIRPORT_DATA && AIRPORT_DATA.weather_refresh_seconds) 
            ? AIRPORT_DATA.weather_refresh_seconds * 1000 
            : 60000; // Default 60 seconds
        // Force refresh if data is older than 2x the refresh interval
        const forceRefreshThreshold = weatherRefreshMs * 2;
        const shouldForceRefresh = forceRefresh || (weatherLastUpdated !== null && (Date.now() - weatherLastUpdated.getTime()) > forceRefreshThreshold);
        
        // Use absolute path to ensure it works from subdomains
        const baseUrl = window.location.protocol + '//' + window.location.host;
        let url = `${baseUrl}/api/weather.php?airport=${AIRPORT_ID}`;
        
        // Build fetch options
        const fetchOptions = {
            method: 'GET',
            headers: {
                'Accept': 'application/json',
            },
            credentials: 'same-origin'
        };
        
        // If data is stale or we're forcing refresh, bypass cache using multiple strategies
        if (shouldForceRefresh) {
            // Strategy 1: Add cache-busting query parameter (unique URL defeats any cache keyed on it)
            url += `&_cb=${Date.now()}`;
            // Strategy 2: Use cache: 'reload' to bypass browser cache
            fetchOptions.cache = 'reload';
            // Strategy 3: Add Cache-Control header so intermediaries revalidate
            fetchOptions.headers['Cache-Control'] = 'no-cache';
            // Only log in development/debug mode to reduce production log noise
            if (window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1') {
                console.log('[Weather] Forcing refresh - bypassing cache due to stale data');
            }
        }
        
        const response = await fetch(url, fetchOptions);
        
        if (!response.ok) {
            const text = await response.text();
            console.error('[Weather] Error response body:', text);
            throw new Error(`HTTP ${response.status}: ${response.statusText}`);
        }
        
        // Get response as text first to check if it's valid JSON
        const responseText = await response.text();
        
        let data;
        try {
            data = JSON.parse(responseText);
        } catch (parseError) {
            console.error('[Weather] JSON parse error:', parseError);
            console.error('[Weather] Full response text length:', responseText.length);
            console.error('[Weather] Full response text:', responseText);
            throw new Error(`Invalid JSON response from server. See console for details.`);
        }
        
        if (data.success) {
            // Validate weather data structure
            if (!data.weather || typeof data.weather !== 'object') {
                console.error('[Weather] Invalid weather data structure:', data);
                displayEmptyWeather();
                return;
            }
            
            const isStale = data.stale === true || false;
            const serverTimestamp = resolveWeatherLastUpdatedDate(data.weather);
            
            // Solution C: Detect if server data is older than client data (indicates stale cache was served)
            // But don't force immediate refresh if we already have a stale refresh scheduled
            // This prevents rapid-fire requests that interrupt server's background refresh
            const serverDataIsStale = serverTimestamp && weatherLastUpdated && 
                serverTimestamp.getTime() < weatherLastUpdated.getTime();
            
            if (serverDataIsStale) {
                const hasStaleRefreshScheduled = window.staleRefreshTimer !== null && window.staleRefreshTimer !== undefined;
                
                if (!hasStaleRefreshScheduled) {
                    // Only force immediate refresh if no stale refresh is already scheduled
                    // Give server time to complete background refresh (wait 5 seconds)
                    console.warn('[Weather] Server data is older than client data - stale cache detected, scheduling refresh in 5 seconds to allow server background refresh');
                    window.staleRefreshTimer = setTimeout(() => {
                        fetchWeather(true);
                        window.staleRefreshTimer = null;
                    }, 5000); // Wait 5 seconds for server background refresh to complete
                    return; // Don't update UI with stale data
                } else {
                    // Stale refresh already scheduled, just log and return
                    console.warn('[Weather] Server data is older than client data, but stale refresh already scheduled - waiting for scheduled refresh');
                    return; // Don't update UI with stale data
                }
            }
            
            currentWeatherData = data.weather; // Store globally for toggle re-rendering
            displayWeather(data.weather);
            try {
                updateWindVisual(data.weather);
            } catch (e) {
                console.error('[Weather] updateWindVisual failed (fetch):', e);
            }
            weatherLastUpdated = serverTimestamp || new Date();
            updateWeatherTimestamp(); // Update the timestamp
            checkAndUpdateOutageBanner(); // Check if outage banner should be shown/hidden
            
            // Log successful weather update
            console.log('[Weather] Updated - ' + (serverTimestamp ? serverTimestamp.toLocaleTimeString() : 'now') + (isStale ? ' (stale)' : ' (fresh)'));
            
            // If server indicates data is stale, schedule a fresh fetch soon (30 seconds)
            // This gives the server's background refresh time to complete
            if (isStale) {
                console.log('[Weather] Stale data - scheduling refresh in 30 seconds');
                // Clear any existing stale refresh timer
                if (window.staleRefreshTimer) {
                    clearTimeout(window.staleRefreshTimer);
                }
                // Schedule a refresh with cache bypass
                // Use half of weather refresh interval, minimum 30 seconds
                // This delay allows server's background refresh to complete
                const weatherRefreshMs = (AIRPORT_DATA && AIRPORT_DATA.weather_refresh_seconds) 
                    ? AIRPORT_DATA.weather_refresh_seconds * 1000 
                    : 60000; // Default 60 seconds
                const staleRefreshDelay = Math.max(30000, weatherRefreshMs / 2);
                window.staleRefreshTimer = setTimeout(() => {
                    fetchWeather(true); // Force refresh
                    window.staleRefreshTimer = null;
                }, staleRefreshDelay);
            } else {
                // Clear stale refresh timer if we got fresh data
                if (window.staleRefreshTimer) {
                    clearTimeout(window.staleRefreshTimer);
                    window.staleRefreshTimer = null;
                }
            }
        } else {
            console.error('[Weather] API returned error:', data.error);
            // Check if existing data is still within display threshold before clearing
            if (!shouldPreserveExistingWeatherData('API error')) {
                displayEmptyWeather();
            }
        }
    } catch (error) {
        console.error('[Weather] Fetch error:', error);
        console.error('[Weather] Error stack:', error.stack);
        // Check if existing data is still within display threshold before clearing
        if (!shouldPreserveExistingWeatherData('fetch error')) {
            displayEmptyWeather();
        }
    } finally {
        isFetchingWeather = false;
    }
}

/**
 * Check if existing weather data should be preserved on fetch failure
 * 
 * Uses the 3-tier staleness model: data within the failclosed threshold
 * can still be displayed with appropriate warnings. This prevents blank
 * fields when a fetch fails but we have recent-enough data to show.
 * 
 * @param {string} reason - Reason for the check (for logging)
 * @returns {boolean} True if existing data should be preserved
 */
function shouldPreserveExistingWeatherData(reason) {
    // Check if we have existing data and a timestamp
    if (!currentWeatherData || !weatherLastUpdated) {
        console.log(`[Weather] No existing data to preserve after ${reason}`);
        return false;
    }
    
    // Calculate age of existing data
    const ageMs = Date.now() - weatherLastUpdated.getTime();
    const ageSeconds = Math.floor(ageMs / 1000);
    
    // Determine failclosed threshold based on source type
    // METAR-only sources use METAR threshold, others use general threshold
    const hasSources = AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.length > 0;
    const isMetarOnly = airportIsMetarOnlyClient();
    const failclosedThreshold = isMetarOnly ? METAR_STALE_FAILCLOSED_SECONDS : STALE_FAILCLOSED_SECONDS;
    
    if (ageSeconds < failclosedThreshold) {
        // Data is still within displayable window - preserve it
        console.log(`[Weather] Preserving existing data after ${reason} - age ${ageSeconds}s < failclosed threshold ${failclosedThreshold}s`);
        // Update timestamp display to reflect current staleness (will show warning colors)
        updateWeatherTimestamp();
        return true;
    }
    
    // Data exceeds failclosed threshold - should not be displayed
    console.log(`[Weather] Existing data exceeds failclosed threshold after ${reason} - age ${ageSeconds}s >= ${failclosedThreshold}s - clearing display`);
    return false;
}

/**
 * Check if a weather field is stale and should be hidden
 * Uses per-field observation time from _field_obs_time_map
 * Fail-closed: if no obs_time entry, consider stale
 * 
 * @param {string} fieldName - Field name to check
 * @param {object} weatherData - Weather data object with _field_obs_time_map
 * @param {number} refreshIntervalSeconds - Refresh interval for multiplier calculation
 * @param {boolean} isMetarField - True if METAR field (uses hour-based threshold)
 * @returns {boolean} True if field should be hidden
 */
function isFieldStale(fieldName, weatherData, refreshIntervalSeconds, isMetarField) {
    const fieldObsTimeMap = weatherData._field_obs_time_map || {};
    const obsTime = fieldObsTimeMap[fieldName];
    
    // Fail-closed: no obs_time entry = stale
    if (!obsTime || obsTime <= 0) {
        return true;
    }
    
    const now = Math.floor(Date.now() / 1000);
    const age = now - obsTime;
    
    // Use failclosed threshold to determine if field should be hidden
    // METAR fields use METAR-specific thresholds
    const staleThreshold = isMetarField ? METAR_STALE_FAILCLOSED_SECONDS : STALE_FAILCLOSED_SECONDS;
    return age >= staleThreshold;
}

/**
 * Check if calculated field should be shown based on source field validity
 */
function shouldShowGustFactor(weather) {
    return weather.wind_speed !== null && weather.gust_speed !== null;
}

function shouldShowDewpointSpread(weather) {
    return weather.temperature !== null && weather.dewpoint !== null;
}

function shouldShowPressureAltitude(weather) {
    return weather.pressure !== null;
}

function shouldShowDensityAltitude(weather) {
    return weather.temperature !== null && weather.pressure !== null;
}

/**
 * Create sanitized weather data with stale fields nulled
 * This provides client-side validation for offline scenarios
 * 
 * @param {object} weather - Weather data from API
 * @param {number} refreshIntervalSeconds - Refresh interval for staleness calculation
 * @returns {object} Sanitized weather data with stale fields set to null
 */
function sanitizeWeatherDataForDisplay(weather, refreshIntervalSeconds) {
    const sanitized = { ...weather };
    
    // Determine if this is a METAR-only source (all configured sources are METAR)
    const hasSources = AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.length > 0;
    const isMetarOnly = airportIsMetarOnlyClient();
    
    // METAR fields (use hour-based threshold)
    const metarFields = ['visibility', 'ceiling', 'cloud_cover'];
    metarFields.forEach(field => {
        if (isFieldStale(field, weather, refreshIntervalSeconds, true)) {
            sanitized[field] = null;
        }
    });
    
    // Non-METAR fields (use multiplier-based threshold)
    // BUT: For METAR-only sources, ALL fields come from METAR, so use METAR threshold
    const nonMetarFields = [
        'temperature', 'dewpoint', 'humidity', 'wind_speed', 
        'wind_direction', 'gust_speed', 'pressure', 'precip_accum'
    ];
    nonMetarFields.forEach(field => {
        // For METAR-only sources, treat all fields as METAR fields (use METAR threshold)
        if (isFieldStale(field, weather, refreshIntervalSeconds, isMetarOnly)) {
            sanitized[field] = null;
        }
    });

    if (sanitized.wind_direction === null || sanitized.wind_direction === undefined) {
        sanitized.wind_direction_magnetic = null;
        sanitized.wind_direction_text = null;
    }
    
    // Calculated fields: null if source fields are invalid
    sanitized.gust_factor = shouldShowGustFactor(sanitized) ? sanitized.gust_factor : null;
    sanitized.dewpoint_spread = shouldShowDewpointSpread(sanitized) ? sanitized.dewpoint_spread : null;
    sanitized.pressure_altitude = shouldShowPressureAltitude(sanitized) ? sanitized.pressure_altitude : null;
    sanitized.density_altitude = shouldShowDensityAltitude(sanitized) ? sanitized.density_altitude : null;
    if (sanitized.density_altitude === null || sanitized.density_altitude === undefined) {
        sanitized.density_altitude_performance = null;
    }
    
    return sanitized;
}

function displayWeather(weather) {
    // Sanitize weather data - null out stale fields for fail-closed behavior
    const refreshIntervalSeconds = (AIRPORT_DATA && AIRPORT_DATA.weather_refresh_seconds) 
        ? AIRPORT_DATA.weather_refresh_seconds 
        : 60;
    const sanitizedWeather = sanitizeWeatherDataForDisplay(weather, refreshIntervalSeconds);
    
    // Determine weather emojis based on abnormal conditions only
    function getWeatherEmojis(weather) {
        const emojis = [];
        const tempF = weather.temperature_f;
        const precip = weather.precip_accum || 0;
        const windSpeed = weather.wind_speed || 0;
        
        // Precipitation emoji (always show if present - abnormal condition)
        if (precip > 0.01) {
            if (tempF !== null && tempF < 32) {
                emojis.push('❄️'); // Snow
            } else {
                emojis.push('🌧️'); // Rain
            }
        }
        
        // High wind emoji (only show if concerning - abnormal condition)
        if (windSpeed > 25) {
            emojis.push('💨'); // Strong wind (>25 kts)
        } else if (windSpeed > 15) {
            emojis.push('🌬️'); // Moderate wind (15-25 kts)
        }
        // No emoji for ≤ 15 kts (normal wind)
        
        // Low ceiling/poor visibility emoji (only show if concerning - abnormal condition)
        if (weather.ceiling !== null) {
            if (weather.ceiling < 1000) {
                emojis.push('☁️'); // Low ceiling (<1000 ft AGL - IFR/LIFR)
            } else if (weather.ceiling < 3000) {
                emojis.push('🌥️'); // Marginal ceiling (1000-3000 ft AGL - MVFR)
            }
            // No emoji for ≥ 3000 ft (normal VFR ceiling)
        } else if (weather.cloud_cover) {
            // Fallback to cloud cover if ceiling not available
            switch (weather.cloud_cover) {
                case 'OVC':
                case 'OVX':
                    emojis.push('☁️'); // Overcast (typically low ceiling)
                    break;
                case 'BKN':
                    emojis.push('🌥️'); // Broken (marginal conditions)
                    break;
                // No emoji for SCT or FEW (normal VFR conditions)
            }
        }
        
        // Poor visibility (if available and concerning)
        if (weather.visibility !== null && weather.visibility < 3) {
            emojis.push('🌫️'); // Poor visibility (< 3 SM)
        }
        
        // Extreme temperatures (only show if extreme - abnormal condition)
        if (tempF !== null) {
            if (tempF > 90) {
                emojis.push('🥵'); // Extreme heat (>90°F)
            } else if (tempF < 20) {
                emojis.push('❄️'); // Extreme cold (<20°F)
            }
            // No emoji for 20°F to 90°F (normal temperature range)
        }
        
        // Return emojis if any, otherwise empty string (no emojis for normal conditions)
        return emojis.length > 0 ? emojis.join(' ') : '';
    }
    
    const weatherEmojis = getWeatherEmojis(sanitizedWeather);
    const densityAltitudeDisplay = formatDensityAltitudePerformanceDisplay(
        sanitizedWeather.density_altitude,
        sanitizedWeather.density_altitude_performance
    );
    
    const container = document.getElementById('weather-data');
    if (!container) {
        console.error('[Weather] Container element not found: weather-data');
        return;
    }
    
    container.innerHTML = `
        <!-- Aviation Conditions (METAR-required data) -->
        ${(AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.some(s => s.type === 'metar')) ? `<div class="weather-group">
            ${(() => {
                // Check if METAR data is actually available (has METAR timestamp)
                const hasMetarData = (sanitizedWeather.obs_time_metar && sanitizedWeather.obs_time_metar > 0) || (sanitizedWeather.last_updated_metar && sanitizedWeather.last_updated_metar > 0);
                if (!hasMetarData) {
                    // METAR is unavailable - show all fields as '--'
                    return `
                    <div class="weather-item" data-mobile-priority="1"><span class="label">Condition</span><span class="weather-value">--</span></div>
                    <div class="weather-item" data-mobile-priority="5"><span class="label">Visibility</span><span class="weather-value">--</span></div>
                    <div class="weather-item" data-mobile-priority="6"><span class="label">Ceiling</span><span class="weather-value">--</span></div>
                    `;
                }
                // METAR data is available - show values (using sanitized data)
                return `
                <div class="weather-item" data-mobile-priority="1"><span class="label">Condition</span><span class="weather-value ${sanitizedWeather.flight_category_class || ''}">${sanitizedWeather.flight_category || '--'} ${sanitizedWeather.flight_category ? weatherEmojis : ''}</span></div>
                <div class="weather-item" data-mobile-priority="5"><span class="label">Visibility</span><span class="weather-value">${formatVisibility(sanitizedWeather.visibility)}</span><span class="weather-unit">${sanitizedWeather.visibility !== null && sanitizedWeather.visibility !== undefined ? (getDistanceUnit() === 'm' ? 'km' : 'SM') : ''}</span>${sanitizedWeather.visibility !== null && sanitizedWeather.visibility !== undefined ? formatTempTimestamp(sanitizedWeather.obs_time_metar || sanitizedWeather.last_updated_metar) : ''}</div>
                <div class="weather-item" data-mobile-priority="6"><span class="label">Ceiling</span><span class="weather-value">${(() => { const c = sanitizedWeather.ceiling; if (c !== null && c !== undefined) return formatCeiling(c); if (sanitizedWeather.metar_ceiling_reported === false) return '--'; if (sanitizedWeather.visibility !== null && sanitizedWeather.visibility !== undefined) return 'UNL'; return '--'; })()}</span><span class="weather-unit">${sanitizedWeather.ceiling !== null && sanitizedWeather.ceiling !== undefined ? (getDistanceUnit() === 'm' ? 'm AGL' : 'ft AGL') : ''}</span>${(sanitizedWeather.ceiling !== null && sanitizedWeather.ceiling !== undefined || (sanitizedWeather.visibility !== null && sanitizedWeather.visibility !== undefined && sanitizedWeather.metar_ceiling_reported !== false)) ? formatTempTimestamp(sanitizedWeather.obs_time_metar || sanitizedWeather.last_updated_metar) : ''}</div>
                `;
            })()}
        </div>
        ` : ''}
        
        <!-- Temperature -->
        <div class="weather-group">
            <div class="weather-item" data-mobile-priority="2"><span class="label">Current Temperature</span><span class="weather-value">${formatTemp(sanitizedWeather.temperature)}</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
            <div class="weather-item" data-mobile-priority="13"><span class="label">Today's High</span><span class="weather-value">${formatTemp(sanitizedWeather.temp_high_today)}</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span>${formatTempTimestamp(sanitizedWeather.temp_high_ts)}</div>
            <div class="weather-item" data-mobile-priority="14"><span class="label">Today's Low</span><span class="weather-value">${formatTemp(sanitizedWeather.temp_low_today)}</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span>${formatTempTimestamp(sanitizedWeather.temp_low_ts)}</div>
        </div>
        
        <!-- Pressure & Altitude -->
        <div class="weather-group">
            <div class="weather-item${densityAltitudeDisplay.className ? ` ${densityAltitudeDisplay.className}` : ''}" data-mobile-priority="3"${densityAltitudeDisplay.title ? ` title="${densityAltitudeDisplay.title}"` : ''} aria-label="${densityAltitudeDisplay.ariaLabel}"><span class="label">Density Altitude</span><span class="weather-value">${densityAltitudeDisplay.value}</span><span class="weather-unit">${getDistanceUnit() === 'm' ? 'm' : 'ft'}</span>${densityAltitudeDisplay.emoji ? ` ${densityAltitudeDisplay.emoji}` : ''}</div>
            <div class="weather-item" data-mobile-priority="4"><span class="label">Pressure</span><span class="weather-value">${formatPressure(sanitizedWeather.pressure)}</span><span class="weather-unit">${getPressureUnit()}</span></div>
            <div class="weather-item" data-mobile-priority="12"><span class="label">Pressure Altitude</span><span class="weather-value">${formatAltitude(sanitizedWeather.pressure_altitude)}</span><span class="weather-unit">${getDistanceUnit() === 'm' ? 'm' : 'ft'}</span></div>
        </div>
        
        <!-- Moisture -->
        <div class="weather-group">
            <div class="weather-item" data-mobile-priority="9"><span class="label">Humidity</span><span class="weather-value">${sanitizedWeather.humidity !== null && sanitizedWeather.humidity !== undefined ? Math.round(sanitizedWeather.humidity) : '--'}</span><span class="weather-unit">${sanitizedWeather.humidity !== null && sanitizedWeather.humidity !== undefined ? '%' : ''}</span></div>
            <div class="weather-item" data-mobile-priority="7"><span class="label">Dewpoint</span><span class="weather-value">${formatTemp(sanitizedWeather.dewpoint)}</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
            <div class="weather-item" data-mobile-priority="8"><span class="label">Dewpoint Spread</span><span class="weather-value">${formatTempSpread(sanitizedWeather.dewpoint_spread)}</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
        </div>
        
        <!-- Precipitation & Daylight -->
        <div class="weather-group">
            <div class="weather-item" data-mobile-priority="15"><span class="label">Rainfall Today</span><span class="weather-value">${formatRainfall(sanitizedWeather.precip_accum)}</span><span class="weather-unit">${getDistanceUnit() === 'm' ? 'cm' : 'in'}</span></div>
            <div class="weather-item sunrise-sunset" data-mobile-priority="10">
                <span style="display: flex; align-items: center; gap: 0.5rem;">
                    <span style="font-size: 1.2rem;">🌅</span>
                    <span class="label">Sunrise</span>
                </span>
                <span class="weather-value">${formatTime(sanitizedWeather.sunrise || '--')} <span style="font-size: 0.75rem; color: #555;">${getTimezoneAbbreviation()}</span></span>
            </div>
            <div class="weather-item sunrise-sunset" data-mobile-priority="11">
                <span style="display: flex; align-items: center; gap: 0.5rem;">
                    <span style="font-size: 1.2rem;">🌇</span>
                    <span class="label">Sunset</span>
                </span>
                <span class="weather-value">${formatTime(sanitizedWeather.sunset || '--')} <span style="font-size: 0.75rem; color: #555;">${getTimezoneAbbreviation()}</span></span>
            </div>
        </div>
        
    `;

    if (window.AviationWX && typeof window.AviationWX.renderRunwayDisplay === 'function') {
        window.AviationWX.renderRunwayDisplay(sanitizedWeather);
    }
}

/**
 * Display empty weather fields when data is unavailable or invalid
 * Shows all fields as "--" instead of error messages for better UX
 */
function displayEmptyWeather() {
    const container = document.getElementById('weather-data');
    if (!container) return;
    
    // Display all weather fields as empty ("--") to match the structure of displayWeather()
    container.innerHTML = `
        <!-- Aviation Conditions (METAR-required data) -->
        ${(AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.some(s => s.type === 'metar')) ? `<div class="weather-group">
            <div class="weather-item" data-mobile-priority="1"><span class="label">Condition</span><span class="weather-value">--</span></div>
            <div class="weather-item" data-mobile-priority="5"><span class="label">Visibility</span><span class="weather-value">--</span></div>
            <div class="weather-item" data-mobile-priority="6"><span class="label">Ceiling</span><span class="weather-value">--</span></div>
        </div>
        ` : ''}
        
        <!-- Temperature -->
        <div class="weather-group">
            <div class="weather-item" data-mobile-priority="2"><span class="label">Current Temperature</span><span class="weather-value">--</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
            <div class="weather-item" data-mobile-priority="13"><span class="label">Today's High</span><span class="weather-value">--</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
            <div class="weather-item" data-mobile-priority="14"><span class="label">Today's Low</span><span class="weather-value">--</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
        </div>
        
        <!-- Pressure & Altitude -->
        <div class="weather-group">
            <div class="weather-item" data-mobile-priority="3"><span class="label">Density Altitude</span><span class="weather-value">--</span><span class="weather-unit">${getDistanceUnit() === 'm' ? 'm' : 'ft'}</span></div>
            <div class="weather-item" data-mobile-priority="4"><span class="label">Pressure</span><span class="weather-value">--</span><span class="weather-unit">${getPressureUnit()}</span></div>
            <div class="weather-item" data-mobile-priority="12"><span class="label">Pressure Altitude</span><span class="weather-value">--</span><span class="weather-unit">${getDistanceUnit() === 'm' ? 'm' : 'ft'}</span></div>
        </div>
        
        <!-- Moisture -->
        <div class="weather-group">
            <div class="weather-item" data-mobile-priority="9"><span class="label">Humidity</span><span class="weather-value">--</span><span class="weather-unit"></span></div>
            <div class="weather-item" data-mobile-priority="7"><span class="label">Dewpoint</span><span class="weather-value">--</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
            <div class="weather-item" data-mobile-priority="8"><span class="label">Dewpoint Spread</span><span class="weather-value">--</span><span class="weather-unit">${getTempUnit() === 'C' ? '°C' : '°F'}</span></div>
        </div>
        
        <!-- Precipitation & Daylight -->
        <div class="weather-group">
            <div class="weather-item" data-mobile-priority="15"><span class="label">Rainfall Today</span><span class="weather-value">--</span><span class="weather-unit">${getDistanceUnit() === 'm' ? 'cm' : 'in'}</span></div>
            <div class="weather-item sunrise-sunset" data-mobile-priority="10">
                <span style="display: flex; align-items: center; gap: 0.5rem;">
                    <span style="font-size: 1.2rem;">🌅</span>
                    <span class="label">Sunrise</span>
                </span>
                <span class="weather-value">-- <span style="font-size: 0.75rem; color: #555;">${getTimezoneAbbreviation()}</span></span>
            </div>
            <div class="weather-item sunrise-sunset" data-mobile-priority="11">
                <span style="display: flex; align-items: center; gap: 0.5rem;">
                    <span style="font-size: 1.2rem;">🌇</span>
                    <span class="label">Sunset</span>
                </span>
                <span class="weather-value">-- <span style="font-size: 0.75rem; color: #555;">${getTimezoneAbbreviation()}</span></span>
            </div>
        </div>
        
    `;
}

function displayError(msg) {
    // Log weather errors for diagnostics while preserving a stable empty-field UI
    console.error('[Weather] Error (showing empty fields):', msg);
    displayEmptyWeather();
}


let windAnimationFrame = null;
let windDirection = 0;
let windSpeed = 0;

function updateWindVisual(weather) {
    const canvas = document.getElementById('windCanvas');
    if (!canvas) {
        console.warn('[Weather] Wind canvas element not found: windCanvas');
        return;
    }
    // Detect effective theme: check both html and body (body may not be synced yet on initial load),
    // and auto mode with system dark (no explicit class, but prefers-color-scheme: dark)
    const hasNight = document.documentElement.classList.contains('night-mode') || document.body.classList.contains('night-mode');
    const hasDark = document.documentElement.classList.contains('dark-mode') || document.body.classList.contains('dark-mode');
    const hasLight = document.documentElement.classList.contains('light-mode') || document.body.classList.contains('light-mode');
    const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    const isAutoDark = !hasNight && !hasDark && !hasLight && prefersDark;
    const isNightMode = hasNight;
    const isDarkMode = hasDark || isAutoDark;

    // Palette for the legend below. Guard the shared module so a failed
    // wind-visual.js load degrades to a usable legend instead of throwing and
    // taking out the whole wind section (the canvas draw is guarded separately).
    const colors = (window.AviationWX && typeof window.AviationWX.getWindCompassColors === 'function')
        ? window.AviationWX.getWindCompassColors({ isDark: isDarkMode, night: isNightMode })
        : { trueNorth: '#4a7', runway: '#0066cc', windArrow: '#dc3545', windRosePetal: 'rgba(220, 53, 69, 0.5)', windRosePetalStroke: 'rgba(220, 53, 69, 0.4)', chevron: 'rgba(220, 53, 69, 0.75)' };

    // Wind fields (computed for the detail panel and passed to the shared renderer)
    const CALM_WIND_THRESHOLD = 3;
    const refreshIntervalSeconds = (AIRPORT_DATA && AIRPORT_DATA.weather_refresh_seconds) 
        ? AIRPORT_DATA.weather_refresh_seconds 
        : 60;
    const sourcesConfigured = AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.length > 0;
    const isMetarOnly = sourcesConfigured && airportIsMetarOnlyClient();
    const windStale = isFieldStale('wind_speed', weather, refreshIntervalSeconds, isMetarOnly) ||
                      isFieldStale('wind_direction', weather, refreshIntervalSeconds, isMetarOnly);
    const windSpeedStale = isFieldStale('wind_speed', weather, refreshIntervalSeconds, isMetarOnly);
    const windDirectionStale = isFieldStale('wind_direction', weather, refreshIntervalSeconds, isMetarOnly);
    const gustSpeedStale = isFieldStale('gust_speed', weather, refreshIntervalSeconds, isMetarOnly);
    const wdObj = weather.wind_direction;
    const wdMag = (wdObj && typeof wdObj === 'object') ? wdObj.magnetic_north : weather.wind_direction_magnetic;
    const wd = windDirectionStale ? null : (wdMag ?? null);
    const isVariableWind = (wdObj && typeof wdObj === 'object') ? !!wdObj.variable : (wd === 'VRB' || wd === 'vrb' || (weather.wind_direction_text || '') === 'VRB');
    const windDirNumeric = typeof wd === 'number' && wd >= 0 && wd <= 360 ? wd : null;
    const ws = windSpeedStale ? null : (weather.wind_speed ?? null);
    const lhwRaw = weather.last_hour_wind;
    const lastHourWind = (lhwRaw && typeof lhwRaw === 'object' && !Array.isArray(lhwRaw) && lhwRaw.sectors) ? lhwRaw.sectors : lhwRaw;
    const lhwPeriodLabel = (lhwRaw && typeof lhwRaw === 'object' && !Array.isArray(lhwRaw) && lhwRaw.period_label) ? lhwRaw.period_label : 'last hour';

    // Draw the compass on the canvas via the shared renderer (single source of truth
    // with the embeds). The detail panel below is dashboard-specific and stays here.
    if (window.AviationWX && typeof window.AviationWX.drawWindCompass === 'function') {
        const drawDashboardCompass = function() {
            window.AviationWX.drawWindCompass(canvas, {
                windSpeed: ws,
                windDirection: windDirNumeric,
                isVRB: isVariableWind,
                isDark: isDarkMode,
                night: isNightMode,
                size: 'full',
                fullMode: {
                    runwaySegments: (typeof RUNWAY_SEGMENTS !== 'undefined' && RUNWAY_SEGMENTS) ? RUNWAY_SEGMENTS : [],
                    lastHourWind: lastHourWind,
                    periodLabel: lhwPeriodLabel,
                    windDirectionMagnetic: windDirNumeric,
                    magneticDeclination: MAGNETIC_DECLINATION || 0,
                    fieldObsTimeMap: weather._field_obs_time_map || {},
                    staleFailclosedSeconds: STALE_FAILCLOSED_SECONDS,
                    metarStaleFailclosedSeconds: METAR_STALE_FAILCLOSED_SECONDS,
                    isMetarOnly: isMetarOnly
                }
            });
        };

        if (window.AviationWX.observeWindCompassCanvas) {
            window.AviationWX.observeWindCompassCanvas(canvas, drawDashboardCompass, 300);
        } else {
            drawDashboardCompass();
        }
    }

    // Get today's peak gust from server (daily tracking, never stale)
    const todaysPeakGust = weather.peak_gust_today || 0;
    
    // Populate wind details section
    const windDetails = document.getElementById('wind-details');
    // Gust factor is calculated field - only show if source fields are valid
    const gustFactor = (!windSpeedStale && !gustSpeedStale && weather.wind_speed !== null && weather.gust_speed !== null) 
        ? (weather.gust_factor ?? null) 
        : null;
    
    // Get gust speed/peak gust value (null if stale)
    const gustSpeed = gustSpeedStale ? null : (weather.gust_speed || weather.peak_gust || null);

    const windUnitLabel = getWindSpeedUnitLabel();
    windDetails.innerHTML = `
        <div style="display: flex; justify-content: space-between; padding: 0.5rem 0; border-bottom: 1px solid #e0e0e0;">
            <span style="color: #555;">Wind Speed:</span>
            <span style="font-weight: bold;">${ws === null || ws === undefined ? '--' : (ws < CALM_WIND_THRESHOLD ? 'Calm' : formatWindSpeed(ws) + ' ' + windUnitLabel)}</span>
        </div>
        <div style="padding: 0.5rem 0; border-bottom: 1px solid #e0e0e0;">
            <div style="display: flex; justify-content: space-between; margin-bottom: 0.25rem;">
                <span style="color: #555;">Wind Direction:</span>
                <span style="font-weight: bold;">${(ws === null || ws === undefined || ws < CALM_WIND_THRESHOLD) ? '---' : (isVariableWind ? 'VRB' : (windDirNumeric !== null && windDirNumeric !== undefined ? windDirNumeric + '\u00B0' : '---'))}</span>
            </div>
            <div style="text-align: right; font-size: 0.9rem; color: #555; padding-left: 0.5rem;">Magnetic</div>
        </div>
        <div style="display: flex; justify-content: space-between; padding: 0.5rem 0; border-bottom: 1px solid #e0e0e0;">
            <span style="color: #555;">Gusting:</span>
            <span style="font-weight: bold;">${gustSpeed !== null && gustSpeed !== undefined ? (gustSpeed > 0 ? formatWindSpeed(gustSpeed) + ' ' + windUnitLabel : '--') : '--'}</span>
        </div>
        <div style="display: flex; justify-content: space-between; padding: 0.5rem 0; border-bottom: 1px solid #e0e0e0;">
            <span style="color: #555;">Gust Factor:</span>
            <span style="font-weight: bold;">${gustFactor === null || gustFactor === undefined ? '--' : (gustFactor > 0 ? formatWindSpeed(gustFactor) + ' ' + windUnitLabel : '0')}</span>
        </div>
        <div style="padding: 0.5rem 0;">
            <div style="display: flex; justify-content: space-between; margin-bottom: 0.25rem;">
                <span style="color: #555;">Today's Peak Gust:</span>
                <span style="font-weight: bold;">${todaysPeakGust > 0 ? formatWindSpeed(todaysPeakGust) + ' ' + windUnitLabel : '--'}</span>
            </div>
            ${weather.peak_gust_time ? (() => {
                const timeFormat = getTimeFormat();
                const date = new Date(weather.peak_gust_time * 1000);
                const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || 'America/Los_Angeles';
                const formatted = date.toLocaleTimeString('en-US', {
                    timeZone: timezone,
                    hour: 'numeric',
                    minute: '2-digit',
                    hour12: timeFormat === '12hr'
                });
                return `<div style="text-align: right; font-size: 0.9rem; color: #555; padding-left: 0.5rem;">at ${formatted}</div>`;
            })() : ''}
        </div>
        ${(() => {
            const magDecl = MAGNETIC_DECLINATION || 0;
            const magVarLabel = magDecl !== 0 ? Math.round(Math.abs(magDecl)) + '\u00B0' + (magDecl > 0 ? 'E' : 'W') : null;
            const trueNorthColor = colors.trueNorth;
            const runwayColor = colors.runway;
            const windArrowColor = colors.windArrow;
            const hasPetals = Array.isArray(lastHourWind) && lastHourWind.length === 16;
            const hasActivePetals = hasPetals && lastHourWind.some(s => (s || 0) > 0);
            const lhwObj = (lhwRaw && typeof lhwRaw === 'object' && !Array.isArray(lhwRaw)) ? lhwRaw : null;
            const periodLabelRaw = (lhwObj && lhwObj.period_label) ? lhwObj.period_label : 'last hour';
            const escapeHtml = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] || c);
            const periodLabel = escapeHtml(periodLabelRaw);
            const petalLegendItem = hasActivePetals ? `<span style="display: inline-flex; align-items: center; gap: 0;"><svg width="28" height="14" viewBox="4 4 9 5" style="display: block; flex-shrink: 0;"><g transform="rotate(180 8.5 6.5)"><path d="M4 6 L11.85 4.44 A8 8 0 0 1 11.85 7.56 Z" fill="${colors.windRosePetal}" stroke="${colors.windRosePetalStroke}" stroke-width="1"/><polyline points="10.5,4.87 9.5,6 10.5,7.13" fill="none" stroke="${colors.chevron}" stroke-width="0.8" stroke-linecap="round" stroke-linejoin="round"/><polyline points="9,5.15 8,6 9,6.85" fill="none" stroke="${colors.chevron}" stroke-width="0.8" stroke-linecap="round" stroke-linejoin="round"/></g></svg><span style="margin-left: 0.15rem;">wind rose petal (${periodLabel})</span></span>` : '';
            return `
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 1rem; padding: 0.5rem 0; border-top: 1px solid #e0e0e0; font-size: 0.85rem;" title="Symbols on the wind compass">
            <span style="display: inline-flex; align-items: center; gap: 0.25rem;"><span class="legend-true-north-star" style="color: ${trueNorthColor}; font-size: 1rem;">\u2605</span> True N${magVarLabel ? ' (' + magVarLabel + ')' : ''}</span>
            <span style="display: inline-flex; align-items: center; gap: 0.25rem;"><svg width="18" height="10" viewBox="0 0 18 10" style="vertical-align: middle;"><line x1="0" y1="5" x2="6" y2="5" stroke="${windArrowColor}" stroke-width="2" stroke-linecap="butt"/><path d="M16 5 L6 0 L6 10 Z" fill="${windArrowColor}"/></svg> current wind</span>
            <span style="display: inline-flex; align-items: center; gap: 0.25rem;"><svg width="14" height="3" viewBox="0 0 14 3" style="vertical-align: middle;"><line x1="0" y1="1.5" x2="14" y2="1.5" stroke="${runwayColor}" stroke-width="2.5" stroke-linecap="round"/></svg> runways</span>
            ${petalLegendItem}
        </div>
        `;
        })()}
    `;
    
}

function openLiveStream(url) { window.open(url, '_blank'); }

// Webcam History Player
const WebcamPlayer = {
    active: false,
    frames: [],           // Full manifest frames
    periodFrames: [],     // Frames within selected period
    currentIndex: 0,
    playing: false,
    playInterval: null,
    preloadedImages: {},
    // Keys: airport|cam|timestamp (see public/js/webcam-player-utils.js)
    loadingFrames: new Set(),
    /** @type {number} Monotonic token so stale image onload handlers never update the display */
    _displayLoadSeq: 0,
    /** @type {number} Invalidates preloadPeriodFrames when play/period changes */
    _preloadPeriodSession: 0,
    timezone: 'UTC',
    // State for URL sync and UI control
    airportId: null,
    camIndex: null,
    camName: null,
    controlsVisible: true,
    hideTimeout: null,
    hideUIMode: false,  // Kiosk/signage mode
    enabledFormats: ['jpg'],  // Server-enabled formats
    preferredFormat: 'jpg',   // Browser's preferred format (detected once)
    preferredVariant: 1080,  // Preferred size variant for viewport (height in pixels)
    variantHeights: [],  // Variant heights for selection (from API)
    // Rolling window refresh
    refreshInterval: 60,  // Refresh interval in seconds (from API)
    refreshTimer: null,  // Interval timer for refreshing frames
    isRefreshing: false,  // Guard against overlapping refresh calls
    savedScrollY: 0,  // Store scroll position when opening player (for mobile viewport fix)
    // Period selection for history UI
    configuredPresets: [1, 3, 6, 24],  // From API history_ui config
    configuredDefault: 1,              // From API history_ui config
    availablePresets: [],              // Filtered based on actual data
    selectedPeriod: null,              // Currently selected period in hours (null = all)
    actualSpanHours: 0,                // Actual time span of available frames
    PRELOAD_RADIUS: 10,                // Frames to preload around current position
    _updateURLThrottle: null,         // Throttle: avoid history.replaceState rate limit (100/10s)

    // Update URL to reflect current state (for sharing)
    // Throttled to avoid SecurityError when scrubbing timeline rapidly
    // force=true bypasses throttle (e.g. when closing - URL must clear immediately)
    updateURL(force = false) {
        const now = Date.now();
        if (!force && this._updateURLThrottle !== null && now - this._updateURLThrottle < 500) {
            return;
        }
        this._updateURLThrottle = now;

        const params = new URLSearchParams(window.location.search);
        
        if (this.active && this.camIndex !== null && this.camIndex !== undefined) {
            // Explicitly convert to string to handle camIndex=0 correctly
            params.set('cam', String(this.camIndex));
            if (this.playing) {
                params.set('autoplay', '1');
            } else {
                params.delete('autoplay');
            }
            if (this.hideUIMode) {
                params.set('hideui', '1');
            } else {
                params.delete('hideui');
            }
            // Period parameter
            if (this.selectedPeriod === null) {
                params.set('period', 'all');
            } else {
                params.set('period', `${this.selectedPeriod}h`);
            }
        } else {
            params.delete('cam');
            params.delete('autoplay');
            params.delete('hideui');
            params.delete('period');
        }
        
        // Build clean URL (convert autoplay=1 to just autoplay, etc.)
        // Only apply to boolean parameters, not numeric ones like 'cam'
        let paramStr = params.toString();
        paramStr = paramStr.replace(/(autoplay|hideui)=1(&|$)/g, '$1$2').replace(/&$/, '');
        
        const newURL = paramStr 
            ? `${window.location.pathname}?${paramStr}`
            : window.location.pathname;
        
        history.replaceState({ webcamPlayer: this.active }, '', newURL);
    },

    // Show controls (header, timestamp, buttons)
    // In hideUI mode, controls will still auto-hide after 3 seconds
    showControls() {
        const player = document.getElementById('webcam-player');
        player.classList.remove('controls-hidden');
        this.controlsVisible = true;
        this.resetHideTimer();
    },

    // Hide controls
    hideControls() {
        const player = document.getElementById('webcam-player');
        player.classList.add('controls-hidden');
        this.controlsVisible = false;
        this.clearHideTimer();
    },

    // Toggle controls visibility
    toggleControls() {
        if (this.controlsVisible) {
            this.hideControls();
        } else {
            this.showControls();
        }
    },

    // Set up auto-hide timer
    resetHideTimer() {
        this.clearHideTimer();
        // Auto-hide after 3 seconds while playing (or in hideUI mode)
        if (this.playing || this.hideUIMode) {
            this.hideTimeout = setTimeout(() => {
                if (this.playing || this.hideUIMode) {
                    this.hideControls();
                    // Ensure URL reflects current state after auto-hide
                    this.updateURL();
                }
            }, 3000);
        }
    },

    clearHideTimer() {
        if (this.hideTimeout) {
            clearTimeout(this.hideTimeout);
            this.hideTimeout = null;
        }
    },

    /** Reset play preload progress bar (avoids stale width if preload is aborted). */
    resetPreloadLoadingBar() {
        const bar = document.getElementById('webcam-player-loading-bar');
        if (bar) {
            bar.style.width = '0%';
        }
    },

    /** Composite preload key; matches public/js/webcam-player-utils.js when available. */
    makePreloadCacheKey(timestamp) {
        const u = window.AviationWX && window.AviationWX.webcamPlayerUtils;
        if (u && typeof u.makeWebcamPreloadKey === 'function') {
            return u.makeWebcamPreloadKey(this.airportId, this.camIndex, timestamp);
        }
        return String(this.airportId) + '|' + String(this.camIndex) + '|' + String(timestamp);
    },

    // Toggle autoplay and update button state
    toggleAutoplay() {
        if (this.playing) {
            this.stop();
        } else {
            this.play();
        }
        this.updateAutoplayButton();
    },

    // Update autoplay button visual state
    updateAutoplayButton() {
        const btn = document.getElementById('webcam-player-autoplay-btn');
        if (btn) {
            btn.classList.toggle('active', this.playing);
            btn.title = this.playing ? 'Stop autoplay' : 'Start autoplay';
        }
    },
    
    // Download current frame's original image (the one displayed, not latest)
    downloadCurrent() {
        if (!this.active || this.periodFrames.length === 0) {
            return;
        }

        const currentFrame = this.periodFrames[this.currentIndex];
        if (!currentFrame) {
            return;
        }

        const protocol = (window.location.protocol === 'https:') ? 'https:' : 'http:';
        const host = window.location.host;
        const tsParam = currentFrame.timestamp ? `&ts=${currentFrame.timestamp}` : '';
        const downloadUrl = `${protocol}//${host}/api/webcam.php?id=${AIRPORT_ID}&cam=${this.camIndex}&size=original&download=1${tsParam}`;

        const link = document.createElement('a');
        link.href = downloadUrl;
        link.download = '';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);

        console.log(`[Webcam Player] Downloading frame at ${currentFrame.timestamp || 'latest'} for ${AIRPORT_ID} cam ${this.camIndex}`);
    },

    toggleHideUI() {
        this.hideUIMode = !this.hideUIMode;
        this.updateHideUIButton();
        
        if (this.hideUIMode) {
            this.hideControls();
            this.requestMobileLandscape();
        } else {
            this.showControls();
            this.exitMobileLandscape();
        }
        this.updateURL();
    },

    requestMobileLandscape() {
        if (window.innerWidth >= 768) return;
        
        const player = document.getElementById('webcam-player');
        if (!player) return;
        
        // Fullscreen required before orientation lock works on most browsers
        const requestFullscreen = player.requestFullscreen || player.webkitRequestFullscreen || player.mozRequestFullScreen || player.msRequestFullscreen;
        if (requestFullscreen) {
            requestFullscreen.call(player).then(() => {
                if (screen.orientation && screen.orientation.lock) {
                    screen.orientation.lock('landscape').catch(() => {});
                }
            }).catch(() => {});
        }
    },

    exitMobileLandscape() {
        if (screen.orientation && screen.orientation.unlock) {
            try { screen.orientation.unlock(); } catch (e) {}
        }
        
        if (document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement || document.msFullscreenElement) {
            const exitFullscreen = document.exitFullscreen || document.webkitExitFullscreen || document.mozCancelFullScreen || document.msExitFullscreen;
            if (exitFullscreen) {
                exitFullscreen.call(document).catch(() => {});
            }
        }
    },

    // Update hide UI button visual state
    updateHideUIButton() {
        const btn = document.getElementById('webcam-player-hideui-btn');
        if (btn) {
            btn.classList.toggle('active', this.hideUIMode);
            btn.title = this.hideUIMode ? 'Show controls' : 'Hide controls';
        }
    },

    // Enable kiosk/signage mode (URL param: hideui)
    setHideUIMode(enabled) {
        this.hideUIMode = enabled;
        this.updateHideUIButton();
        if (enabled) {
            this.hideControls();
        } else {
            this.showControls();
        }
        this.updateURL();
    },

    // Build URL for a frame using the browser's preferred format and variant
    buildImageUrl(frame) {
        const format = window.AviationWX.webcamPlayerUtils.selectWebcamHistoryFormat(
            frame.formats,
            this.preferredFormat
        );
        
        // Get available heights from variant manifest
        const availableHeights = frame.variants ? Object.keys(frame.variants)
            .filter(v => v !== 'original' && !isNaN(parseInt(v)))
            .map(v => parseInt(v))
            .sort((a, b) => b - a) : [];
        
        // Choose variant height - use preferred if available, otherwise find best match
        let size = this.preferredVariant;
        if (typeof size === 'number') {
            // Convert to string for object key lookup (variants object has string keys)
            const sizeKey = String(size);
            // Check if preferred height is available for this frame
            if (!frame.variants || !frame.variants[sizeKey] || !frame.variants[sizeKey].includes(format)) {
                // Find best available height
                const availableForFormat = availableHeights.filter(h => {
                    const hKey = String(h);
                    return frame.variants[hKey] && frame.variants[hKey].includes(format);
                });
                if (availableForFormat.length > 0) {
                    // Use largest available height <= preferred
                    size = availableForFormat.find(h => h <= size) || availableForFormat[availableForFormat.length - 1];
                } else if (frame.variants && frame.variants.original && frame.variants.original.includes(format)) {
                    size = 'original';
                } else {
                    // Fallback to any available variant
                    size = availableHeights.length > 0 ? availableHeights[availableHeights.length - 1] : 'original';
                }
            }
        } else if (size === 'original') {
            // Check if original is available
            if (!frame.variants || !frame.variants.original || !frame.variants.original.includes(format)) {
                // Fallback to largest available height
                const availableForFormat = availableHeights.filter(h => {
                    const hKey = String(h);
                    return frame.variants[hKey] && frame.variants[hKey].includes(format);
                });
                size = availableForFormat.length > 0 ? availableForFormat[0] : 'original';
            }
        }
        
        return `${frame.url}&fmt=${format}&size=${size}`;
    },

    async open(airportId, camIndex, camName, currentImageSrc, options = {}) {
        const player = document.getElementById('webcam-player');
        const img = document.getElementById('webcam-player-image');
        const title = document.getElementById('webcam-player-title');

        // Store state for URL sync
        this.airportId = airportId;
        this.camIndex = camIndex;
        this.camName = camName;

        // Show player immediately with current image
        img.src = currentImageSrc;
        title.textContent = camName;
        player.classList.add('active');
        player.classList.remove('controls-hidden');
        this.active = true;
        this.controlsVisible = true;
        this._displayLoadSeq = 0;
        this._preloadPeriodSession = 0;

        // Handle hideui mode
        this.hideUIMode = options.hideui || false;
        this.updateHideUIButton();
        if (this.hideUIMode) {
            this.hideControls();
        }

        // Prevent body scroll - delegated to webcam-player-scroll-lock.js (contract-tested)
        const scrollLock = window.AviationWX && window.AviationWX.webcamPlayerScrollLock;
        if (scrollLock && typeof scrollLock.apply === 'function') {
            this.savedScrollY = scrollLock.apply();
        } else {
            this.savedScrollY = window.scrollY || window.pageYOffset || document.documentElement.scrollTop || 0;
        }

        // Update URL (don't push state, use replaceState for clean back behavior)
        this.updateURL();

        // Fetch history manifest
        try {
            const response = await fetch(`/api/webcam-history.php?id=${encodeURIComponent(airportId)}&cam=${camIndex}`);
            const data = await response.json();

            // Check if history is enabled and available
            if (data.enabled && data.available && data.frames && data.frames.length > 0) {
                // Full history player mode
                this.frames = data.frames;
                this.timezone = data.timezone || 'UTC';
                this.refreshInterval = data.refresh_interval || 60;
                
                // Store enabled formats and detect browser's preferred format once
                this.enabledFormats = data.enabledFormats || ['jpg'];
                this.preferredFormat = getPreferredFormat(this.enabledFormats);
                this.variantHeights = data.variantHeights || [1080, 720, 360];
                // Get preferred variant height based on display size
                this.preferredVariant = getPreferredVariant('player', this.variantHeights);
                
                // Log browser format and variant selection
                const variantStr = this.preferredVariant === 'original' ? 'original' : String(this.preferredVariant);
                console.log(`[Webcam Player ${camIndex}] Browser selected format: ${this.preferredFormat}, variant: ${variantStr}`);
                
                // Handle history UI period configuration
                const historyUI = data.history_ui || {};
                this.configuredPresets = historyUI.preset_hours || [1, 3, 6, 24];
                this.configuredDefault = historyUI.default_hours || 1;
                
                // Calculate actual time span and available presets
                this.calculateAvailablePresets();
                
                // Determine initial period from URL or default
                this.selectedPeriod = this.getInitialPeriod(options.period);
                
                // Filter frames to selected period
                this.updatePeriodFrames();
                
                // Initialize period selector UI
                this.initPeriodSelector();
                
                // Set current index to end of period (most recent)
                this.currentIndex = this.periodFrames.length > 0 ? this.periodFrames.length - 1 : 0;
                
                this.initTimeline();
                // Display the current frame immediately so navigation works right away
                this.goToFrame(this.currentIndex);
                // Don't preload all frames - lazy load on play/scrub
                document.querySelector('.webcam-player-controls').style.display = '';
                
                // Start periodic refresh for rolling window
                this.startRefreshTimer();
                
                // Auto-play if requested (this will trigger preloading)
                if (options.autoplay && this.periodFrames.length > 1) {
                    this.play();
                }
            } else if (data.enabled && !data.available) {
                // History is configured but not enough frames yet
                this.frames = [];
                document.querySelector('.webcam-player-controls').style.display = 'none';
                document.getElementById('webcam-player-timestamp').textContent = 
                    data.message || 'History not available for this camera, come back later.';
            } else {
                // History is not configured for this airport
                this.frames = [];
                document.querySelector('.webcam-player-controls').style.display = 'none';
                document.getElementById('webcam-player-timestamp').textContent = 'History not available';
            }
        } catch (error) {
            console.error('Failed to load webcam history:', error);
            this.frames = [];
            document.querySelector('.webcam-player-controls').style.display = 'none';
        }

        this.setupGestures();
        this.setupTapToToggle();
    },

    close() {
        if (!this.active) return;

        this.stop();
        this.stopRefreshTimer();
        this.clearHideTimer();
        this.resetPreloadLoadingBar();
        this.active = false;
        this.hideUIMode = false;

        const player = document.getElementById('webcam-player');
        player.classList.remove('active');
        player.classList.remove('controls-hidden');

        // Exit fullscreen / orientation lock if hide-UI mode was used (before restoring layout)
        this.exitMobileLandscape();

        // Blur focused controls (e.g. range slider) so iOS does not keep zoom/focus state
        const ae = document.activeElement;
        if (ae && player.contains(ae) && typeof ae.blur === 'function') {
            ae.blur();
        }

        const scrollLockRel = window.AviationWX && window.AviationWX.webcamPlayerScrollLock;
        if (scrollLockRel && typeof scrollLockRel.release === 'function') {
            scrollLockRel.release();
        } else {
            document.documentElement.style.overflow = '';
            document.body.style.overflow = '';
            document.body.style.position = '';
            document.body.style.left = '';
            document.body.style.right = '';
            document.body.style.width = '';
            document.body.style.top = '';
        }

        const y = this.savedScrollY;
        this.savedScrollY = 0;
        // Double rAF + microtask helps Safari apply cleared styles before scroll restoration
        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                window.scrollTo(0, y);
            });
        });

        // Clear URL params so back returns to clean dashboard URL
        this.updateURL(true);

        // Clean up
        this.preloadedImages = {};
        this.loadingFrames.clear();
        this._displayLoadSeq = 0;
        this._preloadPeriodSession = 0;
        this.frames = [];
        this.periodFrames = [];
        this.airportId = null;
        this.camIndex = null;
        this.camName = null;
        this.selectedPeriod = null;
        this.availablePresets = [];

        // Reset UI for next time
        document.querySelector('.webcam-player-controls').style.display = '';
        document.getElementById('webcam-player-timestamp').textContent = '--';
        document.getElementById('webcam-player-period-selector-mobile').classList.remove('visible');
        document.getElementById('webcam-player-period-selector-desktop').classList.remove('visible');
        this.updateHideUIButton();
        this.updateAutoplayButton();
    },

    // Calculate available presets based on actual frame data
    calculateAvailablePresets() {
        if (this.frames.length < 2) {
            this.availablePresets = [];
            this.actualSpanHours = 0;
            return;
        }
        
        const oldestTimestamp = this.frames[0].timestamp;
        const newestTimestamp = this.frames[this.frames.length - 1].timestamp;
        this.actualSpanHours = (newestTimestamp - oldestTimestamp) / 3600;
        
        // Filter presets to those with actual data coverage (90% threshold)
        this.availablePresets = this.configuredPresets.filter(hours => 
            this.actualSpanHours >= hours * 0.9
        );
        
        console.log(`[Webcam Player] Actual span: ${this.actualSpanHours.toFixed(1)}h, Available presets: ${this.availablePresets.join(', ')}h`);
    },

    // Get initial period from URL param or default
    getInitialPeriod(urlPeriod) {
        // Parse URL period param if provided (format: '3h', '6h', 'all')
        if (urlPeriod) {
            if (urlPeriod === 'all') return null;
            // Remove 'h' suffix if present
            const hoursStr = urlPeriod.replace(/h$/i, '');
            const hours = parseInt(hoursStr);
            if (!isNaN(hours) && this.availablePresets.includes(hours)) {
                return hours;
            }
        }
        
        // Use configured default if available
        if (this.availablePresets.includes(this.configuredDefault)) {
            return this.configuredDefault;
        }
        
        // Fall back to largest available preset, or all
        if (this.availablePresets.length > 0) {
            return Math.max(...this.availablePresets);
        }
        
        return null; // All
    },

    // Update periodFrames based on selected period
    updatePeriodFrames() {
        if (this.selectedPeriod === null || this.frames.length === 0) {
            // "All" selected - use full manifest
            this.periodFrames = [...this.frames];
            return;
        }
        
        const newestTimestamp = this.frames[this.frames.length - 1].timestamp;
        const cutoff = newestTimestamp - (this.selectedPeriod * 3600);
        
        this.periodFrames = this.frames.filter(f => f.timestamp >= cutoff);
        
        console.log(`[Webcam Player] Period ${this.selectedPeriod}h: ${this.periodFrames.length} frames (of ${this.frames.length} total)`);
    },

    // Initialize period selector UI (both mobile and desktop versions)
    initPeriodSelector() {
        const mobileSelector = document.getElementById('webcam-player-period-selector-mobile');
        const desktopSelector = document.getElementById('webcam-player-period-selector-desktop');
        const mobileButtons = document.getElementById('webcam-player-period-buttons-mobile');
        const desktopButtons = document.getElementById('webcam-player-period-buttons-desktop');
        
        // Hide if not enough data for any presets
        if (this.availablePresets.length === 0 && this.frames.length < 2) {
            mobileSelector.classList.remove('visible');
            desktopSelector.classList.remove('visible');
            return;
        }
        
        // Build buttons HTML
        let buttonsHTML = '';
        
        // Add available preset buttons
        for (const hours of this.availablePresets) {
            const isActive = this.selectedPeriod === hours ? 'active' : '';
            buttonsHTML += `<button class="period-btn ${isActive}" data-hours="${hours}" onclick="WebcamPlayer.selectPeriod(${hours})">${hours}h</button>`;
        }
        
        // Add "All" button - just show "All" to keep it concise
        const allActive = this.selectedPeriod === null ? 'active' : '';
        buttonsHTML += `<button class="period-btn ${allActive}" data-hours="all" onclick="WebcamPlayer.selectPeriod(null)">All</button>`;
        
        // Update both mobile and desktop button containers
        mobileButtons.innerHTML = buttonsHTML;
        desktopButtons.innerHTML = buttonsHTML;
        
        // Show both (CSS will hide the inappropriate one based on viewport)
        mobileSelector.classList.add('visible');
        desktopSelector.classList.add('visible');
    },

    // Format duration for display
    formatDuration(hours) {
        if (hours >= 24) {
            const days = Math.floor(hours / 24);
            const remainingHours = Math.round(hours % 24);
            if (remainingHours === 0) return `${days}d`;
            return `${days}d ${remainingHours}h`;
        }
        if (hours >= 1) {
            return `${Math.round(hours)}h`;
        }
        return `${Math.round(hours * 60)}m`;
    },

    // User selects a different period
    selectPeriod(hours) {
        if (this.selectedPeriod === hours) return; // No change
        
        const wasPlaying = this.playing;
        if (wasPlaying) this.stop();
        // Abort any in-flight preloadPeriodFrames from a prior play()
        this._preloadPeriodSession++;
        this.resetPreloadLoadingBar();

        this.selectedPeriod = hours;
        this.updatePeriodFrames();

        // Drop preload state only for this camera/period; keep other cameras cached
        const wpUtils = window.AviationWX && window.AviationWX.webcamPlayerUtils;
        if (this.airportId !== null && this.camIndex !== null && wpUtils) {
            const validTs = new Set(this.periodFrames.map((f) => f.timestamp));
            wpUtils.pruneWebcamPreloadForCameraPeriod(
                this.preloadedImages,
                this.loadingFrames,
                this.airportId,
                this.camIndex,
                validTs
            );
        }
        
        // Update button states (both mobile and desktop)
        const allButtons = document.querySelectorAll('.webcam-player-period-selector .period-btn');
        allButtons.forEach(btn => {
            const btnHours = btn.dataset.hours === 'all' ? null : parseInt(btn.dataset.hours);
            btn.classList.toggle('active', btnHours === hours);
        });
        
        // Reset to end of new period (most recent)
        this.currentIndex = this.periodFrames.length > 0 ? this.periodFrames.length - 1 : 0;
        
        // Reinitialize timeline with new period
        this.initTimeline();
        this.goToFrame(this.currentIndex);
        
        // Update URL
        this.updateURL();
        
        console.log(`[Webcam Player] Selected period: ${hours === null ? 'All' : hours + 'h'}`);
    },

    initTimeline() {
        const timeline = document.getElementById('webcam-player-timeline');
        const startEl = document.getElementById('webcam-player-time-start');
        const endEl = document.getElementById('webcam-player-time-end');
        const playBtn = document.getElementById('webcam-player-play-btn');
        const prevBtn = document.getElementById('webcam-player-prev-btn');
        const nextBtn = document.getElementById('webcam-player-next-btn');

        // Use periodFrames for timeline (selected period)
        const frames = this.periodFrames;
        
        timeline.min = 0;
        timeline.max = frames.length - 1;
        timeline.value = this.currentIndex;

        if (frames.length > 0) {
            startEl.textContent = this.formatTime(frames[0].timestamp);
            endEl.textContent = this.formatTime(frames[frames.length - 1].timestamp);
        }

        // Disable controls if only 1 frame (nothing to play/navigate)
        const hasMultipleFrames = frames.length > 1;
        playBtn.disabled = !hasMultipleFrames;
        prevBtn.disabled = !hasMultipleFrames;
        nextBtn.disabled = !hasMultipleFrames;
        timeline.disabled = !hasMultipleFrames;
        
        if (!hasMultipleFrames) {
            playBtn.style.opacity = '0.4';
            prevBtn.style.opacity = '0.4';
            nextBtn.style.opacity = '0.4';
        } else {
            playBtn.style.opacity = '';
            prevBtn.style.opacity = '';
            nextBtn.style.opacity = '';
        }

        // Remove old listener if any
        const newTimeline = timeline.cloneNode(true);
        timeline.parentNode.replaceChild(newTimeline, timeline);
        newTimeline.addEventListener('input', (e) => {
            this.goToFrame(parseInt(e.target.value));
        });

        this.updateTimestampDisplay();
    },

    formatTime(timestamp) {
        const date = new Date(timestamp * 1000);
        try {
            return date.toLocaleTimeString('en-US', {
                hour: 'numeric',
                minute: '2-digit',
                timeZone: this.timezone
            });
        } catch {
            return date.toLocaleTimeString('en-US', {
                hour: 'numeric',
                minute: '2-digit'
            });
        }
    },

    updateTimestampDisplay() {
        const el = document.getElementById('webcam-player-timestamp');
        const frames = this.periodFrames;
        if (frames.length > 0 && frames[this.currentIndex]) {
            const ts = frames[this.currentIndex].timestamp;
            const date = new Date(ts * 1000);
            try {
                el.textContent = date.toLocaleString('en-US', {
                    weekday: 'short',
                    hour: 'numeric',
                    minute: '2-digit',
                    second: '2-digit',
                    timeZone: this.timezone
                });
            } catch {
                el.textContent = date.toLocaleString('en-US', {
                    weekday: 'short',
                    hour: 'numeric',
                    minute: '2-digit',
                    second: '2-digit'
                });
            }
        }
    },

    goToFrame(index) {
        // Use periodFrames for navigation
        const frames = this.periodFrames;
        
        // If no frames available, return early
        if (frames.length === 0) return;
        
        // Handle out of bounds - clamp to valid range
        if (index < 0) {
            index = 0;
        } else if (index >= frames.length) {
            index = frames.length - 1;
        }

        this.currentIndex = index;
        const frame = frames[index];
        const img = document.getElementById('webcam-player-image');
        const timeline = document.getElementById('webcam-player-timeline');

        timeline.value = index;

        // Invalidate slower onload/onerror handlers from previous scrubs (same camera)
        const loadId = ++this._displayLoadSeq;
        const cacheKey = this.makePreloadCacheKey(frame.timestamp);

        // Use preloaded image URL if available
        if (this.preloadedImages[cacheKey]) {
            img.src = this.preloadedImages[cacheKey];
            img.classList.remove('loading');
            // Extract format and variant from cached URL for logging
            const urlMatch = this.preloadedImages[cacheKey].match(/[&?]fmt=([^&]+)/);
            const sizeMatch = this.preloadedImages[cacheKey].match(/[&?]size=([^&]+)/);
            const format = urlMatch ? urlMatch[1] : 'unknown';
            const variant = sizeMatch ? sizeMatch[1] : 'unknown';
            const timeStr = new Date(frame.timestamp * 1000).toLocaleTimeString();
            console.log(`[Webcam Player ${this.camIndex}] Displaying cached image at ${timeStr} (format: ${format}, variant: ${variant})`);
        } else {
            // Load directly using preferred format
            img.classList.add('loading');
            const imageUrl = this.buildImageUrl(frame);
            
            // Extract format and variant from URL for logging
            const urlMatch = imageUrl.match(/[&?]fmt=([^&]+)/);
            const sizeMatch = imageUrl.match(/[&?]size=([^&]+)/);
            const format = urlMatch ? urlMatch[1] : 'unknown';
            const variant = sizeMatch ? sizeMatch[1] : 'unknown';
            const timeStr = new Date(frame.timestamp * 1000).toLocaleTimeString();
            console.log(`[Webcam Player ${this.camIndex}] Requesting image at ${timeStr} - format: ${format}, variant: ${variant}`);
            
            const preloadImg = new Image();
            preloadImg.src = imageUrl;
            
            preloadImg.onload = () => {
                // Cache URL even if this load is stale (user scrubbed again); avoids re-fetch when scrubbing back
                this.preloadedImages[cacheKey] = imageUrl;
                if (loadId !== this._displayLoadSeq) {
                    return;
                }
                img.src = imageUrl;
                img.classList.remove('loading');
                console.log(`[Webcam Player ${this.camIndex}] Image loaded successfully at ${timeStr} - format: ${format}, variant: ${variant}`);
            };
            preloadImg.onerror = () => {
                if (loadId !== this._displayLoadSeq) {
                    return;
                }
                img.classList.remove('loading');
                console.error(`[Webcam Player ${this.camIndex}] Image load failed at ${timeStr} - format: ${format}, variant: ${variant}`);
            };
        }

        this.updateTimestampDisplay();
        
        // Lazy preload nearby frames in background
        this.preloadNearbyFrames(index);
    },
    
    // Preload frames around current position (lazy loading)
    preloadNearbyFrames(centerIndex) {
        const frames = this.periodFrames;
        const start = Math.max(0, centerIndex - this.PRELOAD_RADIUS);
        const end = Math.min(frames.length - 1, centerIndex + this.PRELOAD_RADIUS);
        
        for (let i = start; i <= end; i++) {
            const frame = frames[i];
            const cacheKey = this.makePreloadCacheKey(frame.timestamp);
            
            // Skip if already loaded or currently loading
            if (this.preloadedImages[cacheKey] || this.loadingFrames.has(cacheKey)) {
                continue;
            }
            
            // Mark as loading
            this.loadingFrames.add(cacheKey);
            
            const imageUrl = this.buildImageUrl(frame);
            const preloadImg = new Image();
            preloadImg.src = imageUrl;
            
            preloadImg.onload = () => {
                this.preloadedImages[cacheKey] = imageUrl;
                this.loadingFrames.delete(cacheKey);
            };
            preloadImg.onerror = () => {
                this.loadingFrames.delete(cacheKey);
            };
        }
    },

    // Preload all frames in the selected period (called on play)
    async preloadPeriodFrames() {
        const bar = document.getElementById('webcam-player-loading-bar');
        const frames = this.periodFrames;
        let loaded = 0;
        const sessionId = ++this._preloadPeriodSession;

        console.log(`[Webcam Player ${this.camIndex}] Preloading ${frames.length} frames in period`);

        for (const frame of frames) {
            if (!this.active || sessionId !== this._preloadPeriodSession) {
                this.resetPreloadLoadingBar();
                break;
            }

            const cacheKey = this.makePreloadCacheKey(frame.timestamp);
            
            // Skip if already preloaded
            if (this.preloadedImages[cacheKey]) {
                loaded++;
                bar.style.width = `${(loaded / frames.length) * 100}%`;
                continue;
            }

            // Preload single format directly (no <picture> element needed)
            const imageUrl = this.buildImageUrl(frame);
            
            // Extract format and variant from URL for logging (only log first few to avoid spam)
            if (loaded < 3 || loaded % 10 === 0) {
                const urlMatch = imageUrl.match(/[&?]fmt=([^&]+)/);
                const sizeMatch = imageUrl.match(/[&?]size=([^&]+)/);
                const format = urlMatch ? urlMatch[1] : 'unknown';
                const variant = sizeMatch ? sizeMatch[1] : 'unknown';
                console.log(`[Webcam Player ${this.camIndex}] Preloading frame ${loaded + 1}/${frames.length} - format: ${format}, variant: ${variant}`);
            }
            
            const img = new Image();
            img.src = imageUrl;
            
            await new Promise((resolve) => {
                img.onload = () => {
                    if (sessionId !== this._preloadPeriodSession) {
                        resolve();
                        return;
                    }
                    this.preloadedImages[cacheKey] = imageUrl;
                    loaded++;
                    bar.style.width = `${(loaded / frames.length) * 100}%`;
                    resolve();
                };
                img.onerror = () => {
                    if (sessionId !== this._preloadPeriodSession) {
                        resolve();
                        return;
                    }
                    loaded++;
                    bar.style.width = `${(loaded / frames.length) * 100}%`;
                    resolve();
                };
            });
        }

        if (sessionId === this._preloadPeriodSession) {
            setTimeout(() => { this.resetPreloadLoadingBar(); }, 500);
        } else {
            this.resetPreloadLoadingBar();
        }
        // False if period changed mid-preload or player closed (session bumped or inactive)
        return this.active && sessionId === this._preloadPeriodSession;
    },
    
    // Legacy alias for backward compatibility
    async preloadFrames() {
        return this.preloadPeriodFrames();
    },

    togglePlay() {
        if (this.playing) {
            this.stop();
        } else {
            this.play();
        }
    },

    async play() {
        const frames = this.periodFrames;
        if (frames.length < 2) return;

        // Preload period frames before starting playback
        const preloadFinished = await this.preloadPeriodFrames();
        // Do not start playback if player closed or period/session changed during preload
        if (!this.active || !preloadFinished) {
            return;
        }

        this.playing = true;
        document.getElementById('webcam-player-play-btn').textContent = '⏸';
        this.updateAutoplayButton();

        this.playInterval = setInterval(() => {
            const currentFrames = this.periodFrames;
            if (this.currentIndex >= currentFrames.length - 1) {
                this.currentIndex = 0;
            } else {
                this.currentIndex++;
            }
            const frame = currentFrames[this.currentIndex];
            const timeStr = new Date(frame.timestamp * 1000).toLocaleTimeString();
            console.log(`[Webcam Player ${this.camIndex}] Updating - new frame at ${timeStr}`);
            this.goToFrame(this.currentIndex);
        }, 500);  // 500ms = 2 FPS for deliberate time-lapse viewing
        
        // Update URL to reflect playing state
        this.updateURL();
        // Start auto-hide timer
        this.resetHideTimer();
    },

    stop() {
        this.playing = false;
        document.getElementById('webcam-player-play-btn').textContent = '▶';
        this.updateAutoplayButton();
        if (this.playInterval) {
            clearInterval(this.playInterval);
            this.playInterval = null;
        }
        // Update URL to reflect stopped state
        this.updateURL();
        // Show controls when stopped
        if (!this.hideUIMode) {
            this.showControls();
        }
    },

    // Start periodic refresh timer for rolling window
    // Refreshes regardless of playing/paused state
    startRefreshTimer() {
        this.stopRefreshTimer(); // Clear any existing timer
        
        if (!this.active || this.refreshInterval < 60) return;
        
        const intervalMs = this.refreshInterval * 1000;
        this.refreshTimer = setInterval(() => {
            if (this.active) {
                this.refreshFrames();
            }
        }, intervalMs);
    },

    // Stop refresh timer
    stopRefreshTimer() {
        if (this.refreshTimer) {
            clearInterval(this.refreshTimer);
            this.refreshTimer = null;
        }
    },

    // Refresh frames from API and merge with existing frames
    // Always refreshes (regardless of playing/paused state)
    // Maintains rolling window (max_frames limit)
    async refreshFrames() {
        if (!this.active || !this.airportId || this.camIndex === null) return;
        
        // Guard against overlapping refresh calls
        if (this.isRefreshing) return;
        this.isRefreshing = true;

        try {
            const response = await fetch(`/api/webcam-history.php?id=${encodeURIComponent(this.airportId)}&cam=${this.camIndex}`);
            
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}: ${response.statusText}`);
            }
            
            const data = await response.json();

            if (!data.enabled || !data.frames || data.frames.length === 0) {
                return; // No frames available, keep existing frames
            }

            // Snapshot timeline state (currentIndex indexes periodFrames, not full manifest)
            const oldPeriodLength = this.periodFrames.length;
            const currentFrame = this.periodFrames[this.currentIndex];
            const currentTimestamp = currentFrame ? currentFrame.timestamp : null;
            const wasAtEnd = oldPeriodLength > 0 && this.currentIndex === oldPeriodLength - 1;
            const wasPlaying = this.playing;

            // Apply rolling window: always cap at max_frames (most recent N frames)
            const maxFrames = data.max_frames || 12;
            const framesToKeep = data.frames.slice(-maxFrames);
            
            // Edge case: no frames to keep
            if (framesToKeep.length === 0) {
                return;
            }
            
            // Check if frames changed (new frames added or old ones removed)
            const existingTimestamps = new Set(this.frames.map(f => f.timestamp));
            const newTimestamps = new Set(framesToKeep.map(f => f.timestamp));
            const hasChanges = this.frames.length !== framesToKeep.length || 
                              ![...existingTimestamps].every(ts => newTimestamps.has(ts));

            if (hasChanges) {
                // Update frames to rolling window
                this.frames = framesToKeep;
                
                // Recalculate available presets and update period frames
                this.calculateAvailablePresets();
                this.updatePeriodFrames();

                // Update current index based on current frame position (in periodFrames)
                if (currentTimestamp !== null) {
                    // Find the frame with the same timestamp, or next available if removed
                    let newIndex = this.periodFrames.findIndex(f => f.timestamp === currentTimestamp);
                    
                    if (newIndex >= 0) {
                        // Current frame still exists - keep position
                        this.currentIndex = newIndex;
                    } else {
                        // Current frame was removed - find next available frame
                        // Look for the first frame at or after the current timestamp
                        newIndex = this.periodFrames.findIndex(f => f.timestamp >= currentTimestamp);
                        
                        if (newIndex >= 0) {
                            // Found a frame at or after current timestamp
                            this.currentIndex = newIndex;
                        } else {
                            // All frames are older than current (shouldn't happen with rolling window)
                            // Jump to newest frame
                            this.currentIndex = Math.max(0, this.periodFrames.length - 1);
                        }
                    }
                } else {
                    // No current frame, go to newest
                    this.currentIndex = Math.max(0, this.periodFrames.length - 1);
                }

                // Special handling for playback at end when new frames arrive
                if (wasAtEnd && wasPlaying && this.periodFrames.length > oldPeriodLength) {
                    // We were at the end and playing, new frames were added
                    // Stay at the old end position so playback continues naturally into new frames
                    const oldEndIndex = Math.max(0, oldPeriodLength - 1);
                    if (oldEndIndex < this.periodFrames.length - 1) {
                        // Only adjust if we're not already at the new end
                        this.currentIndex = oldEndIndex;
                    }
                }

                // Update timeline
                this.initTimeline();
                
                // Preload nearby frames in background (lazy loading)
                this.preloadNearbyFrames(this.currentIndex);
                
                // Update display if current frame changed or user is paused/scrubbing
                const frameChanged = currentTimestamp === null || 
                                    this.periodFrames[this.currentIndex]?.timestamp !== currentTimestamp;
                
                if (frameChanged || !wasPlaying) {
                    // Current frame was removed/changed or user is scrubbing/paused
                    // Update display to show current/next available frame
                    this.goToFrame(this.currentIndex);
                }
                // If playing and frame didn't change, play interval will continue naturally
            }
        } catch (error) {
            console.error('Failed to refresh webcam history:', error);
            // Silently fail - keep existing frames
        } finally {
            this.isRefreshing = false;
        }
    },

    prev() {
        if (this.periodFrames.length === 0) return;
        this.stop();
        this.goToFrame(Math.max(0, this.currentIndex - 1));
    },

    next() {
        if (this.periodFrames.length === 0) return;
        this.stop();
        this.goToFrame(Math.min(this.periodFrames.length - 1, this.currentIndex + 1));
    },

    setupGestures() {
        const swipeArea = document.getElementById('webcam-player-swipe-area');
        if (!swipeArea || swipeArea._gesturesSetup) return;
        swipeArea._gesturesSetup = true;

        let startX = 0, startY = 0, currentY = 0;
        // Track if touch event handled the interaction (prevents double-toggle on Android)
        let touchHandled = false;

        swipeArea.addEventListener('touchstart', (e) => {
            touchHandled = false; // Reset on new touch
            startX = e.touches[0].clientX;
            startY = e.touches[0].clientY;
            currentY = startY;
            // Reset hide timer on any touch
            this.resetHideTimer();
        }, { passive: true });

        swipeArea.addEventListener('touchmove', (e) => {
            currentY = e.touches[0].clientY;
            const deltaY = currentY - startY;

            if (deltaY > 0) {
                const player = document.getElementById('webcam-player');
                player.style.transform = `translateY(${Math.min(deltaY, 150)}px)`;
                player.style.opacity = Math.max(0.5, 1 - deltaY / 300);
            }
        }, { passive: true });

        swipeArea.addEventListener('touchend', (e) => {
            const deltaX = e.changedTouches[0].clientX - startX;
            const deltaY = currentY - startY;
            const player = document.getElementById('webcam-player');

            player.style.transform = '';
            player.style.opacity = '';

            // Swipe down to dismiss
            if (deltaY > 100 && Math.abs(deltaX) < 50) {
                touchHandled = true;
                this.close();
                return;
            }

            // Horizontal swipe to navigate
            if (Math.abs(deltaX) > 50 && Math.abs(deltaY) < 50) {
                touchHandled = true;
                if (deltaX > 0) {
                    this.prev();
                } else {
                    this.next();
                }
                return;
            }
            
            // Small movement = tap to toggle controls
            if (Math.abs(deltaX) < 10 && Math.abs(deltaY) < 10) {
                touchHandled = true;
                this.toggleControls();
            }
        });

        // Click handler for desktop (mouse) - won't double-fire after touch events
        // This replaces the previous onclick attribute on the swipe area
        swipeArea.addEventListener('click', (e) => {
            // If touch already handled this interaction, skip click
            if (touchHandled) {
                touchHandled = false; // Reset for next interaction
                return;
            }
            // Don't toggle if clicking on controls or header (they have their own handlers)
            if (e.target.closest('.webcam-player-controls') || 
                e.target.closest('.webcam-player-header')) {
                return;
            }
            // Desktop click - toggle controls
            this.toggleControls();
        });
    },

    setupTapToToggle() {
        const player = document.getElementById('webcam-player');
        if (!player || player._tapSetup) return;
        player._tapSetup = true;

        // Reset hide timer on any mouse movement in the player (desktop)
        // Also show controls temporarily on mouse move
        player.addEventListener('mousemove', () => {
            if (!this.controlsVisible) {
                this.showControls();
            }
            this.resetHideTimer();
        });

        // Also reset timer when interacting with controls
        const controls = document.querySelector('.webcam-player-controls');
        const header = document.querySelector('.webcam-player-header');
        
        [controls, header].forEach(el => {
            if (el) {
                el.addEventListener('click', () => this.resetHideTimer());
                el.addEventListener('touchstart', () => this.resetHideTimer(), { passive: true });
            }
        });
    }
};

// Global function for onclick handler - with fallback for disabled history
function openWebcamPlayer(airportId, camIndex, camName, currentSrc, options = {}) {
    if (!window.AIRPORT_NAV_DATA?.webcamHistoryEnabled) {
        openLiveStream(currentSrc);
        return;
    }
    WebcamPlayer.open(airportId, camIndex, camName, currentSrc, options);
}

function closeWebcamPlayer() { WebcamPlayer.close(); }
function webcamPlayerTogglePlay() { WebcamPlayer.togglePlay(); }
function webcamPlayerPrev() { WebcamPlayer.prev(); }
function webcamPlayerNext() { WebcamPlayer.next(); }
function webcamPlayerToggleAutoplay() { WebcamPlayer.toggleAutoplay(); }
function webcamPlayerDownload() { WebcamPlayer.downloadCurrent(); }
function webcamPlayerToggleHideUI() { WebcamPlayer.toggleHideUI(); }
function webcamPlayerToggleControls(event) {
    // Don't toggle if clicking on controls or header
    if (event && event.target && (event.target.closest('.webcam-player-controls') || event.target.closest('.webcam-player-header'))) {
        return;
    }
    WebcamPlayer.toggleControls();
}

// Handle back button / navigation
window.addEventListener('popstate', () => {
    // Check if we should open or close based on URL
    const params = new URLSearchParams(window.location.search);
    const camParam = params.get('cam');
    
    if (camParam !== null && !WebcamPlayer.active) {
        // URL has cam param but player not open - this shouldn't happen normally
        // but handle it gracefully
    } else if (camParam === null && WebcamPlayer.active) {
        // URL no longer has cam param - close the player
        WebcamPlayer.close();
    }
});

// Sync hideUI state when user exits fullscreen via browser UI (Escape key or native button)
document.addEventListener('fullscreenchange', () => {
    if (!document.fullscreenElement && WebcamPlayer.active && WebcamPlayer.hideUIMode) {
        WebcamPlayer.hideUIMode = false;
        WebcamPlayer.updateHideUIButton();
        WebcamPlayer.showControls();
        WebcamPlayer.updateURL();
    }
});
document.addEventListener('webkitfullscreenchange', () => {
    if (!document.webkitFullscreenElement && WebcamPlayer.active && WebcamPlayer.hideUIMode) {
        WebcamPlayer.hideUIMode = false;
        WebcamPlayer.updateHideUIButton();
        WebcamPlayer.showControls();
        WebcamPlayer.updateURL();
    }
});

// Keyboard navigation for player
window.addEventListener('keydown', (e) => {
    if (!WebcamPlayer.active) return;
    
    switch (e.key) {
        case 'Escape':
            WebcamPlayer.close();
            break;
        case 'ArrowLeft':
            WebcamPlayer.prev();
            break;
        case 'ArrowRight':
            WebcamPlayer.next();
            break;
        case ' ': // Space bar
            e.preventDefault();
            WebcamPlayer.togglePlay();
            break;
        case 'Home':
            WebcamPlayer.goToFrame(0);
            break;
        case 'End':
            WebcamPlayer.goToFrame(WebcamPlayer.frames.length - 1);
            break;
        case 'h':
        case 'H':
            // Toggle hide UI mode
            WebcamPlayer.setHideUIMode(!WebcamPlayer.hideUIMode);
            break;
        case 'c':
        case 'C':
            // Toggle controls visibility (without changing hideUI mode)
            if (!WebcamPlayer.hideUIMode) {
                WebcamPlayer.toggleControls();
            }
            break;
    }
});

// Format webcam timestamp for overlay/banner display - always uses airport timezone
function formatWebcamTimestampForDisplay(timestamp, includeRelative) {
    const ts = parseInt(timestamp, 10);
    if (isNaN(ts) || ts <= 0) return '--';
    const date = new Date(ts * 1000);
    const now = new Date();
    const diffSeconds = Math.floor((now - date) / 1000);
    const relativeTime = typeof formatRelativeTime === 'function' ? formatRelativeTime(diffSeconds) : (diffSeconds + 's ago');
    const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || (typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC');
    const timeFormat = typeof getTimeFormat === 'function' ? getTimeFormat() : '12hr';
    const timeOptions = {
        timeZone: timezone,
        hour: 'numeric',
        minute: '2-digit',
        second: '2-digit',
        hour12: timeFormat === '12hr'
    };
    try {
        const actualTime = date.toLocaleTimeString('en-US', timeOptions);
        return includeRelative !== false ? actualTime + ' (' + relativeTime + ')' : actualTime;
    } catch (e) {
        return relativeTime;
    }
}

// Format observation time for display when clock skew detected (no relative time - client clock unreliable)
// Always uses local/airport timezone; respects 12hr/24hr format preference
function formatObservationTimeForClockSkew(timestamp) {
    const ts = parseInt(timestamp, 10);
    if (isNaN(ts) || ts <= 0) return '--';
    const date = new Date(ts * 1000);
    const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || (typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC');
    const timeFormat = getTimeFormat();
    const tzAbbr = getTimezoneAbbreviation(date, timezone);
    const timeOptions = {
        timeZone: timezone,
        hour: 'numeric',
        minute: '2-digit',
        second: '2-digit',
        hour12: timeFormat === '12hr'
    };
    try {
        const timeStr = date.toLocaleTimeString('en-US', timeOptions);
        return tzAbbr ? timeStr + ' ' + tzAbbr : timeStr;
    } catch (e) {
        return '--';
    }
}

// Show/hide clock skew indicators next to "Last updated" when client clock differs from server by >5 min
function updateClockSkewIndicators() {
    document.querySelectorAll('.timestamp-clock-skew').forEach(el => {
        el.style.display = clientClockSkewDetected ? 'inline' : 'none';
    });
}

// Re-check clock skew using server time (called periodically)
function checkClockSkewFromServerTime(serverTimeUtc) {
    const clientUtc = Math.floor(Date.now() / 1000);
    const wasDetected = clientClockSkewDetected;
    clientClockSkewDetected = Math.abs(clientUtc - serverTimeUtc) > CLIENT_CLOCK_SKEW_SECONDS;
    if (wasDetected !== clientClockSkewDetected) {
        updateClockSkewIndicators();
        // Refresh timestamp displays (switch between relative and absolute time)
        if (typeof updateWebcamTimestamps === 'function')         updateWebcamTimestamps();
        updateWeatherTimestamp();
        updateStationPowerTimestamp();
    }
}

// Fetch server time and re-check clock skew (allows detection over time, not just on load)
async function fetchServerTimeAndCheckSkew() {
    try {
        const response = await fetch('/api/time.php?_=' + Date.now(), { cache: 'no-store' });
        if (response.ok) {
            const data = await response.json();
            const serverTime = data?.time;
            // Sanity check: Unix timestamp should be in reasonable range (2020-2035)
            if (typeof serverTime === 'number' && serverTime >= 1577836800 && serverTime <= 2040000000) {
                checkClockSkewFromServerTime(serverTime);
            }
        }
    } catch (e) {
        // Silently ignore - network errors shouldn't affect UX; next interval will retry
    }
}

// Check URL params on page load and open player if needed
document.addEventListener('DOMContentLoaded', () => {
    updateClockSkewIndicators();
    // Re-check clock skew every 10 min (client clock may drift or be corrected)
    const clockSkewCheckMs = 600000;
    setInterval(fetchServerTimeAndCheckSkew, clockSkewCheckMs);
    const params = new URLSearchParams(window.location.search);
    const camParam = params.get('cam');
    
    if (camParam !== null && window.AIRPORT_NAV_DATA?.webcamHistoryEnabled) {
        const camIndex = parseInt(camParam, 10);
        const webcams = (AIRPORT_DATA && Array.isArray(AIRPORT_DATA.webcams)) ? AIRPORT_DATA.webcams : [];
        
        if (!isNaN(camIndex) && webcams && webcams[camIndex]) {
            const cam = webcams[camIndex];
            const airportId = window.AIRPORT_NAV_DATA.currentAirportId;
            
            // Get the current image src from the page
            const imgEl = document.getElementById(`webcam-${camIndex}`);
            const currentSrc = imgEl ? imgEl.src : '';
            
            // Check for autoplay, hideui, and period params
            const options = {
                autoplay: params.has('autoplay') || params.get('autoplay') === '1',
                hideui: params.has('hideui') || params.get('hideui') === '1',
                period: params.get('period') || null  // e.g., '3h', '6h', 'all'
            };
            
            // Small delay to ensure page is fully loaded
            setTimeout(() => {
                openWebcamPlayer(airportId, camIndex, cam.name, currentSrc, options);
            }, 100);
        }
    }
});

// Update webcam timestamps (called periodically to refresh relative time display)
function updateWebcamTimestamps() {
    for (let camIndex = 0; camIndex < WEBCAM_INITIAL_TIMESTAMPS.length; camIndex++) {
        // Update webcam timestamp in label
        const timestampElem = document.getElementById('webcam-timestamp-' + camIndex);
        if (timestampElem) {
            // Try to get timestamp from data attribute first, then from CAM_TS
            const timestampFromAttr = timestampElem.dataset.timestamp;
            const timestampFromCamTs = CAM_TS[camIndex];
            // Parse timestamps to numbers for comparison
            const attrTimestamp = timestampFromAttr ? parseInt(timestampFromAttr) : 0;
            const camTsTimestamp = timestampFromCamTs ? parseInt(timestampFromCamTs) : 0;
            const timestamp = attrTimestamp > 0 ? attrTimestamp : (camTsTimestamp > 0 ? camTsTimestamp : null);

            if (timestamp && timestamp > 0) {
                updateTimestampDisplay(timestampElem, timestamp);
            } else {
                if (!timestampElem.textContent || timestampElem.textContent === '--') {
                    timestampElem.textContent = '--';
                }
            }
        }
    }

    // Check outage banner after webcam timestamp updates
    checkAndUpdateOutageBanner();
}

// Function to reload webcam images with cache busting
function reloadWebcamImages() {
    for (let camIndex = 0; camIndex < WEBCAM_INITIAL_TIMESTAMPS.length; camIndex++) {
        safeSwapCameraImage(camIndex);
    }
}

function lastCamIndexForElem(elem) {
    if (!elem || !elem.id) return undefined;
    // Match both old update-* and new webcam-timestamp-* patterns
    const m = elem.id.match(/^(?:update|webcam-timestamp)-(\d+)$/);
    return m ? parseInt(m[1]) : undefined;
}

// Helper to update timestamp display
function updateTimestampDisplay(elem, timestamp) {
    if (!timestamp || !elem) return;
    
    const timestampNum = parseInt(timestamp);
    if (isNaN(timestampNum) || timestampNum <= 0) {
        if (elem) {
            elem.textContent = '--';
        }
        return;
    }
    
    // When clock skew detected: show absolute observation time only (no relative - client time unreliable)
    if (clientClockSkewDetected) {
        elem.textContent = formatObservationTimeForClockSkew(timestampNum);
        elem.dataset.timestamp = timestampNum.toString();
        const camIndex = lastCamIndexForElem(elem);
        if (camIndex !== undefined) {
            CAM_TS[camIndex] = timestampNum;
            // Hide staleness warning - we cannot compute it reliably when client clock is wrong
            const warningElem = document.getElementById(`webcam-timestamp-warning-${camIndex}`);
            if (warningElem) warningElem.style.display = 'none';
        }
        return;
    }
    
    const updateDate = new Date(timestampNum * 1000);
    const now = new Date();
    const diffSeconds = Math.floor((now - updateDate) / 1000);
    
    // Handle future timestamps (clock skew)
    if (diffSeconds < 0) {
        elem.textContent = 'just now';
        elem.dataset.timestamp = timestampNum.toString();
        return;
    }
    
    // Format relative time
    const relativeTime = formatRelativeTime(diffSeconds);
    
    // Check if webcam is stale (exceeds failclosed threshold) and show warning emoji
    const isStale = diffSeconds >= STALE_FAILCLOSED_SECONDS;
    
    // Get camera index once and reuse it
    const camIndex = lastCamIndexForElem(elem);
    if (camIndex !== undefined) {
        // Show/hide warning emoji for webcam timestamps
        const warningElem = document.getElementById(`webcam-timestamp-warning-${camIndex}`);
        if (warningElem) {
            warningElem.style.display = isStale ? 'inline' : 'none';
        }
        // Update CAM_TS with timestamp
        CAM_TS[camIndex] = timestampNum;
    }
    
    // Only show actual time if relative time is >= 1 hour
    if (diffSeconds >= 3600) {
        // Format actual time in airport's timezone
        try {
            // Get airport timezone, default to UTC if not available
            const defaultTimezone = typeof DEFAULT_TIMEZONE !== 'undefined' ? DEFAULT_TIMEZONE : 'UTC';
            const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || defaultTimezone;
            const timeFormat = getTimeFormat();
            
            // Format time with seconds for precision (matches image timestamp format)
            const timeOptions = {
                timeZone: timezone,
                hour: 'numeric',
                minute: '2-digit',
                second: '2-digit',
                hour12: timeFormat === '12hr'
            };
            
            const actualTime = updateDate.toLocaleTimeString('en-US', timeOptions);
            
            // Zero-width space before parenthesis allows responsive wrapping when space is limited
            elem.textContent = `${actualTime}\u200B (${relativeTime})`;
        } catch (error) {
            // Fallback to relative time only if formatting fails
            console.error('[WebcamTimestamp] Error formatting timestamp:', error);
            elem.textContent = relativeTime;
        }
    } else {
        // Show only relative time for recent updates (< 1 hour)
        elem.textContent = relativeTime;
    }
    
    elem.dataset.timestamp = timestampNum.toString();
}

/** Refreshes station power last-updated text; delegates formatting to updateTimestampDisplay. */
function updateStationPowerTimestamp() {
    const el = document.getElementById('station-power-last-updated');
    if (!el) {
        return;
    }
    const raw = el.dataset.timestamp;
    const ts = raw ? parseInt(raw, 10) : 0;
    if (!ts || ts <= 0) {
        el.textContent = '--';
        const w = document.getElementById('station-power-timestamp-warning');
        if (w) {
            w.style.display = 'none';
        }
        return;
    }
    updateTimestampDisplay(el, ts);
    const warningElem = document.getElementById('station-power-timestamp-warning');
    if (warningElem) {
        // Currency staleness: the server reports whether the cache was fetched
        // within the currency window via data-current. Past it, flag the row as
        // last-known so stale voltage/SOC are not read as live. The threshold
        // lives server-side only; this just mirrors the flag.
        warningElem.style.display = el.dataset.current === '0' ? 'inline' : 'none';
    }
}

let isFetchingStationPower = false;

/**
 * Format station power time-to-go for display (matches PHP dashboard rules).
 * @param {string|null|undefined} s Raw display string from cache
 * @returns {string}
 */
function formatStationPowerTtg(s) {
    if (s === null || s === undefined) {
        return '---';
    }
    const t = String(s).trim();
    if (t === '') {
        return '---';
    }
    if (/^\d+$/.test(t)) {
        const n = parseInt(t, 10);
        const unit = n === 1 ? 'hr' : 'hrs';

        return `${n} ${unit}`;
    }
    const hm = t.match(/^(\d+)\s*h$/i);
    if (hm) {
        const n = parseInt(hm[1], 10);
        const unit = n === 1 ? 'hr' : 'hrs';

        return `${n} ${unit}`;
    }
    return t;
}

/**
 * Update station power metric DOM nodes from a canonical `station_power` object (client refresh).
 * Mirrors `stationPowerDashboardFormatCells` / `formatStationPowerTtg` rules on the server.
 *
 * @param {object} sp Station power payload from `/api/station-power.php`
 * @param {boolean} current Whether the server reports the row as fetched within the currency window; when false the time-to-go is withheld rather than shown from a stale load
 */
function displayStationPower(sp, current) {
    let solarTotal = null;
    if (sp.solar_total_watts !== null && sp.solar_total_watts !== undefined && !Number.isNaN(Number(sp.solar_total_watts))) {
        solarTotal = Number(sp.solar_total_watts);
    } else {
        const pc = sp.solar_pc_watts;
        const pb = sp.solar_pb_watts;
        const pcN = pc !== null && pc !== undefined && !Number.isNaN(Number(pc)) ? Number(pc) : null;
        const pbN = pb !== null && pb !== undefined && !Number.isNaN(Number(pb)) ? Number(pb) : null;
        if (pcN !== null || pbN !== null) {
            solarTotal = (pcN || 0) + (pbN || 0);
        }
    }

    const elSolarNow = document.getElementById('station-power-value-solar-now');
    if (elSolarNow) {
        if (solarTotal === null || Number.isNaN(solarTotal)) {
            elSolarNow.textContent = '---';
        } else {
            elSolarNow.textContent = `${Math.round(solarTotal)} W`;
        }
    }

    let solarTodayWh = null;
    let solarTitle = 'Cumulative solar energy from local midnight to now (hourly buckets, airport timezone).';
    if (sp.solar_daily_wh_local !== null && sp.solar_daily_wh_local !== undefined && !Number.isNaN(Number(sp.solar_daily_wh_local))) {
        solarTodayWh = Number(sp.solar_daily_wh_local);
    } else if (sp.solar_daily_wh_utc !== null && sp.solar_daily_wh_utc !== undefined && !Number.isNaN(Number(sp.solar_daily_wh_utc))) {
        solarTodayWh = Number(sp.solar_daily_wh_utc);
        solarTitle = 'Cumulative solar energy for the UTC calendar day (local-day hourly data unavailable).';
    }
    const lblSolar = document.getElementById('station-power-label-solar-today');
    if (lblSolar) {
        lblSolar.setAttribute('title', solarTitle);
    }
    const elSolarToday = document.getElementById('station-power-value-solar-today');
    if (elSolarToday) {
        if (solarTodayWh === null || Number.isNaN(solarTodayWh)) {
            elSolarToday.textContent = '---';
        } else {
            elSolarToday.textContent = `${Math.round(solarTodayWh)} Wh`;
        }
    }

    const elLoadNow = document.getElementById('station-power-value-dc-load-now');
    if (elLoadNow) {
        const lw = sp.load_watts;
        if (lw === null || lw === undefined || Number.isNaN(Number(lw))) {
            elLoadNow.textContent = '---';
        } else {
            elLoadNow.textContent = `${Math.round(Number(lw))} W`;
        }
    }

    let loadTodayWh = null;
    let loadTitle = 'Cumulative DC energy from local midnight to now (hourly buckets, airport timezone).';
    if (sp.load_daily_wh_local !== null && sp.load_daily_wh_local !== undefined && !Number.isNaN(Number(sp.load_daily_wh_local))) {
        loadTodayWh = Number(sp.load_daily_wh_local);
    } else if (sp.load_daily_wh_utc !== null && sp.load_daily_wh_utc !== undefined && !Number.isNaN(Number(sp.load_daily_wh_utc))) {
        loadTodayWh = Number(sp.load_daily_wh_utc);
        loadTitle = 'Cumulative DC energy for the UTC calendar day (local-day hourly data unavailable).';
    }
    const lblLoad = document.getElementById('station-power-label-load-today');
    if (lblLoad) {
        lblLoad.setAttribute('title', loadTitle);
    }
    const elLoadToday = document.getElementById('station-power-value-load-today');
    if (elLoadToday) {
        if (loadTodayWh === null || Number.isNaN(loadTodayWh)) {
            elLoadToday.textContent = '---';
        } else {
            elLoadToday.textContent = `${Math.round(loadTodayWh)} Wh`;
        }
    }

    const elV = document.getElementById('station-power-value-battery-volts');
    if (elV) {
        const v = sp.battery_volts;
        if (v === null || v === undefined || Number.isNaN(Number(v))) {
            elV.textContent = '---';
        } else {
            elV.textContent = `${Number(v).toFixed(1)}v`;
        }
    }

    const elTtg = document.getElementById('station-power-value-ttg');
    if (elTtg) {
        // Withhold the time-to-go unless the row is current. A missing flag is
        // treated as not current (fail closed): showing a stale estimate as live
        // is the exact failure this guard exists to prevent.
        elTtg.textContent = current ? formatStationPowerTtg(sp.time_to_go_display) : '---';
    }

    const socRaw = sp.battery_soc_percent;
    let socVal = null;
    if (socRaw !== null && socRaw !== undefined && !Number.isNaN(Number(socRaw))) {
        socVal = Math.max(0, Math.min(100, Number(socRaw)));
    }
    const socText = document.getElementById('station-power-soc-text');
    const meter = document.getElementById('station-power-soc-meter');
    const fallback = document.getElementById('station-power-soc-fallback');
    if (socText && meter && fallback) {
        if (socVal === null) {
            socText.textContent = '---';
            meter.style.display = 'none';
            fallback.style.display = 'block';
            fallback.textContent = '---';
        } else {
            socText.textContent = `${socVal.toFixed(1)}%`;
            meter.style.display = 'inline-block';
            fallback.style.display = 'none';
            meter.value = String(socVal);
            meter.textContent = `${socVal.toFixed(1)} percent`;
            let mc = 'station-power-meter';
            if (socVal < 40) {
                mc += ' station-power-meter--low';
            } else if (socVal < 60) {
                mc += ' station-power-meter--medium';
            }
            meter.setAttribute('class', mc);
        }
    }
}

/**
 * Toggle empty vs data panel and refresh metrics when the API reports a displayable cache row.
 *
 * @param {boolean} displayable Whether `fetched_at` is within the station power retention window
 * @param {object|null} sp Canonical `station_power` object, or null when not displayable
 * @param {boolean} current Whether the server reports the row as fetched within the currency window
 */
function applyStationPowerView(displayable, sp, current) {
    const emptyEl = document.getElementById('station-power-empty-state');
    const dataEl = document.getElementById('station-power-data');
    const row = document.getElementById('station-power-last-updated-row');
    if (!emptyEl || !dataEl) {
        return;
    }
    if (!displayable || !sp) {
        emptyEl.style.display = 'block';
        dataEl.style.display = 'none';
        if (row) {
            row.style.display = 'none';
        }
        return;
    }
    emptyEl.style.display = 'none';
    dataEl.style.display = 'block';
    if (row) {
        row.style.display = 'block';
    }
    displayStationPower(sp, current);
    const sampleMs = sp.sample_time_ms;
    const tsSec = sampleMs > 0 ? Math.floor(sampleMs / 1000) : 0;
    const lu = document.getElementById('station-power-last-updated');
    if (lu) {
        // Mirror the server currency flag so the timer-driven timestamp refresh
        // keeps the stale warning in step with the latest poll.
        lu.dataset.current = current ? '1' : '0';
        if (tsSec > 0) {
            lu.dataset.timestamp = String(tsSec);
        } else {
            delete lu.dataset.timestamp;
        }
        updateStationPowerTimestamp();
    }
}

/**
 * GET `/api/station-power.php` (same-origin JSON). On HTTP or parse errors, leaves the last successful render.
 *
 * @returns {void}
 */
function fetchStationPower() {
    if (!HAS_STATION_POWER_UI || isFetchingStationPower) {
        return;
    }
    isFetchingStationPower = true;
    const url = `/api/station-power.php?airport=${encodeURIComponent(AIRPORT_ID)}&_=${Date.now()}`;
    fetch(url, { credentials: 'same-origin', cache: 'no-store' })
        .then((res) => {
            if (!res.ok) {
                throw new Error('station_power_http_' + res.status);
            }
            const ct = res.headers.get('Content-Type') || '';
            if (!ct.includes('application/json')) {
                throw new Error('station_power_non_json');
            }
            return res.json();
        })
        .then((data) => {
            if (!data || data.success !== true) {
                return;
            }
            const raw = data.station_power;
            const stationPowerPayload = (raw !== null && typeof raw === 'object' && !Array.isArray(raw))
                ? raw
                : null;
            applyStationPowerView(!!data.displayable, stationPowerPayload, !!data.current);
        })
        .catch(() => {
            /* keep last good render */
        })
        .finally(() => {
            isFetchingStationPower = false;
        });
}

let stationPowerFocusDebounce = null;

/**
 * Debounced refresh after tab focus or visibility return (avoids bursts with the timer poll).
 *
 * @returns {void}
 */
function scheduleStationPowerFetchOnResume() {
    if (!HAS_STATION_POWER_UI) {
        return;
    }
    if (stationPowerFocusDebounce) {
        clearTimeout(stationPowerFocusDebounce);
    }
    stationPowerFocusDebounce = setTimeout(() => {
        stationPowerFocusDebounce = null;
        fetchStationPower();
    }, 400);
}

// Debounce timestamps per camera to avoid multiple fetches when all formats load
const timestampCheckPending = {};
const timestampCheckRetries = {}; // Track retry attempts
const CAM_TS = {}; // In-memory timestamps per camera (no UI field)
const CAM_LAST_FETCH = {}; // Track when each webcam was last successfully fetched (client time ms)
const CAM_VARIANT_HEIGHTS = {}; // Store available variant heights per camera from API (avoid fallback on first load)
let webcamVisibilityDebounceTimer = null; // Debounce visibility/focus events

// Initialize CAM_TS with server-side capture timestamps from the page
// bootstrap (EXIF capture time when available, file mtime otherwise)
for (let camIndex = 0; camIndex < WEBCAM_INITIAL_TIMESTAMPS.length; camIndex++) {
    CAM_TS[camIndex] = WEBCAM_INITIAL_TIMESTAMPS[camIndex];
}

// Initialize timestamp displays after DOM is ready
function initializeWebcamTimestamps() {
    for (let camIndex = 0; camIndex < WEBCAM_INITIAL_TIMESTAMPS.length; camIndex++) {
        if (WEBCAM_INITIAL_TIMESTAMPS[camIndex] > 0) {
            const timestampElem = document.getElementById('webcam-timestamp-' + camIndex);
            if (timestampElem) {
                updateTimestampDisplay(timestampElem, WEBCAM_INITIAL_TIMESTAMPS[camIndex]);
            }
        }
    }
}

// Initialize when DOM is ready
function initializeWebcamTimestampsAndStartUpdates() {
    initializeWebcamTimestamps();
    // Update relative timestamps - 1 second on desktop for smooth counting, 10 seconds on mobile to save battery
    updateWebcamTimestamps();
    const webcamTimestampRefreshMs = TIMER_IS_MOBILE ? 10000 : 1000;
    registerTimer('webcam-timestamp-refresh', webcamTimestampRefreshMs, updateWebcamTimestamps);
    
    // Check outage banner after webcam timestamp updates
    if (typeof checkAndUpdateOutageBanner === 'function') {
        checkAndUpdateOutageBanner();
    }
}

// No-webcam airports skip timestamp display setup and its refresh timer
if (WEBCAM_INITIAL_TIMESTAMPS.length > 0) {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeWebcamTimestampsAndStartUpdates);
    } else {
        // DOM already loaded
        initializeWebcamTimestampsAndStartUpdates();
    }
}

// Function to update timestamp when image loads
function updateWebcamTimestampOnLoad(camIndex, retryCount = 0) {
    // Debounce: if a check is already pending for this camera, skip
    if (timestampCheckPending[camIndex]) {
        return;
    }
    
    timestampCheckPending[camIndex] = true;
    
    // Build absolute URL (works with subdomains)
    const protocol = (window.location.protocol === 'https:') ? 'https:' : 'http:';
    const host = window.location.host;
    const timestampUrl = `${protocol}//${host}/webcam.php?id=${AIRPORT_ID}&cam=${camIndex}&mtime=1&_=${Date.now()}`;
    
    // Create abort controller for timeout
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), 5000); // 5 second timeout
    
    fetch(timestampUrl, {
        signal: controller.signal,
        cache: 'no-store', // Prevent browser caching
        credentials: 'same-origin'
    })
        .then(response => {
            clearTimeout(timeoutId);
            
            // Check response status
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            
            return response.json();
        })
        .then(data => {
            if (data && data.success && data.timestamp) {
                const elem = document.getElementById(`update-${camIndex}`); // may be null (UI removed)
                const timestampElem = document.getElementById(`webcam-timestamp-${camIndex}`);
                const newTimestamp = parseInt(data.timestamp);
                const currentTimestamp = CAM_TS[camIndex] ? parseInt(CAM_TS[camIndex]) : (timestampElem ? parseInt(timestampElem.dataset.timestamp || '0') : 0);
                // Only update if timestamp is newer
                if (newTimestamp > currentTimestamp || retryCount > 0) {
                    updateTimestampDisplay(elem, newTimestamp);
                    // Update webcam timestamp label
                    if (timestampElem) {
                        updateTimestampDisplay(timestampElem, newTimestamp);
                    }
                    CAM_TS[camIndex] = newTimestamp;
                    
                    // Store variant heights from API for use in safeSwapCameraImage
                    if (data.variantHeights && Array.isArray(data.variantHeights)) {
                        CAM_VARIANT_HEIGHTS[camIndex] = data.variantHeights;
                    } else if (data.variants) {
                        // Extract from variants object
                        const heights = Object.keys(data.variants)
                            .filter(v => v !== 'original' && !isNaN(parseInt(v)))
                            .map(v => parseInt(v))
                            .sort((a, b) => b - a);
                        if (heights.length > 0) {
                            CAM_VARIANT_HEIGHTS[camIndex] = heights;
                        }
                    }
                    
                    // Reset retry count on success
                    timestampCheckRetries[camIndex] = 0;
                }
            } else {
                throw new Error('Invalid response data');
            }
        })
        .catch(err => {
            clearTimeout(timeoutId);
            
            // Retry logic: up to 2 retries with exponential backoff
            if (retryCount < 2 && err.name !== 'AbortError') {
                timestampCheckRetries[camIndex] = (timestampCheckRetries[camIndex] || 0) + 1;
                const backoff = Math.min(500 * Math.pow(2, retryCount), 2000); // 500ms, 1000ms, 2000ms max
                
                setTimeout(() => {
                    timestampCheckPending[camIndex] = false;
                    updateWebcamTimestampOnLoad(camIndex, retryCount + 1);
                }, backoff);
                return; // Don't clear pending flag yet
            }
            
            // Failed after retries - silently fail (don't spam console)
            // Only log on first failure to avoid noise
            if (retryCount === 0 && err.name !== 'AbortError') {
                // Could optionally log here for debugging: console.debug('Timestamp check failed:', err);
            }
        })
        .finally(() => {
            // Clear pending flag after debounce window (only if not retrying)
            if (timestampCheckRetries[camIndex] === 0 || retryCount >= 2) {
                setTimeout(() => {
                    timestampCheckPending[camIndex] = false;
                }, 1000);
            }
        });
}

// Reload webcam images using per-camera intervals
(function() {
    for (let camIndex = 0; camIndex < WEBCAM_INITIAL_TIMESTAMPS.length; camIndex++) {
        (function(idx) {
            const imgEl = document.getElementById('webcam-' + idx);
            if (imgEl) {
                // Check timestamp on initial load (images may already be cached)
                // For first webcam (LCP element), delay timestamp check to avoid competing with LCP load
                const timestampDelay = idx === 0 ? 500 : 100;
                if (imgEl.complete && imgEl.naturalHeight !== 0) {
                    // Image already loaded, observe format immediately and check timestamp after delay
                    if (typeof observeWebcamFormat === 'function') {
                        observeWebcamFormat(idx, imgEl);
                    }
                    setTimeout(() => updateWebcamTimestampOnLoad(idx), timestampDelay);
                } else {
                    // Image not loaded yet, wait for load event, then delay timestamp check
                    imgEl.addEventListener('load', () => {
                        setTimeout(() => updateWebcamTimestampOnLoad(idx), timestampDelay);
                    }, { once: false }); // Allow multiple calls as images refresh
                }

                // Also listen for error events - show placeholder if image failed
                imgEl.addEventListener('error', function() {
                    handleWebcamError(idx, this);
                });
            }
        })(camIndex);

        // Periodic refresh of timestamp (every 30 seconds) even if image doesn't reload
        // Debounced: batched across all cameras to reduce requests
        // Interval floor of 60s is applied server-side in WEBCAM_REFRESH_SECONDS
        setupWebcamRefresh(camIndex, WEBCAM_REFRESH_SECONDS[camIndex]);
    }

    // Visibility change handling is now managed by timer-lifecycle.js
    // which pauses the timer worker on mobile when tab is hidden, and
    // calls forceRefreshAllTimers when tab becomes visible again
})();

updateWeatherTimestamp();
updateStationPowerTimestamp();
// Update weather timestamp - 1 second on desktop for smooth counting, 10 seconds on mobile to save battery
const weatherTimestampRefreshMs = TIMER_IS_MOBILE ? 10000 : 1000;
registerTimer('weather-timestamp-refresh', weatherTimestampRefreshMs, updateWeatherTimestamp);
if (document.getElementById('station-power-last-updated')) {
    registerTimer('station-power-timestamp-refresh', weatherTimestampRefreshMs, updateStationPowerTimestamp);
}

if (typeof HAS_STATION_POWER_UI !== 'undefined' && HAS_STATION_POWER_UI && STATION_POWER_POLL_MS > 0) {
    registerTimer('station-power-poll', STATION_POWER_POLL_MS, fetchStationPower);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            scheduleStationPowerFetchOnResume();
        }
    });
    window.addEventListener('focus', scheduleStationPowerFetchOnResume);
}

// Initialize and update outage banner
function initializeOutageBanner() {
    if (!AIRPORT_ID) return;
    syncBannerState(typeof INITIAL_BANNER_STATE !== 'undefined' ? INITIAL_BANNER_STATE : { maintenance: false, in_outage: false, limited_availability: false, newest_timestamp: 0 });
    setInterval(updateOutageBannerTimestamp, 60000);
    setInterval(checkAndUpdateOutageBanner, 30000);
    fetchOutageStatus();
    setInterval(fetchOutageStatus, 150000);
}

// Initialize when DOM is ready
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeOutageBanner);
} else {
    // DOM already loaded
    initializeOutageBanner();
}

// NOTAM Banner Management
let notamRefreshInterval = null;

/**
 * Format NOTAM time for display
 * 
 * @param {string} timeUtc ISO 8601 UTC time string
 * @param {string} timeLocal Local time string (from API)
 * @return {string} Formatted time string
 */
function formatNotamTime(timeUtc, timeLocal) {
    if (!timeUtc && !timeLocal) return '';
    
    // Use local time if available, otherwise parse UTC
    if (timeLocal) {
        try {
            const timeFormat = getTimeFormat();
            const dt = new Date(timeLocal);
            if (isNaN(dt.getTime())) {
                // Fallback to parsing UTC
                const dtUtc = new Date(timeUtc);
                const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || DEFAULT_TIMEZONE;
                return dtUtc.toLocaleString('en-US', {
                    timeZone: timezone,
                    hour: 'numeric',
                    minute: '2-digit',
                    hour12: timeFormat === '12hr'
                }) + ' ' + getTimezoneAbbreviation(dtUtc, timezone);
            }
            return dt.toLocaleString('en-US', {
                hour: 'numeric',
                minute: '2-digit',
                hour12: timeFormat === '12hr'
            }) + ' ' + (timeLocal.match(/\s([A-Z]{3,4})$/)?.[1] || '');
        } catch (e) {
            return timeLocal;
        }
    }
    
    // Parse UTC and convert to local
    try {
        const dt = new Date(timeUtc);
        const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || DEFAULT_TIMEZONE;
        const timeFormat = getTimeFormat();
        return dt.toLocaleString('en-US', {
            timeZone: timezone,
            hour: 'numeric',
            minute: '2-digit',
            hour12: timeFormat === '12hr'
        }) + ' ' + getTimezoneAbbreviation(dt, timezone);
    } catch (e) {
        return timeUtc;
    }
}

/**
 * Format NOTAM end (or similar) as local time plus calendar date for the airport timezone.
 * Prefers UTC ISO for correct instant when both API fields are present.
 *
 * @param {string} timeUtc ISO 8601 UTC
 * @param {string} timeLocal Local time string from API (fallback)
 * @return {string} e.g. "10:00 PM PDT, May 16, 2026"
 */
function formatNotamDateTimeForAirport(timeUtc, timeLocal) {
    const timezone = (AIRPORT_DATA && AIRPORT_DATA.timezone) || DEFAULT_TIMEZONE;
    const timeFormat = getTimeFormat();
    if (!timeUtc && !timeLocal) {
        return '';
    }
    const dt = timeUtc ? new Date(timeUtc) : new Date(timeLocal);
    if (isNaN(dt.getTime())) {
        return '';
    }
    const timePart = dt.toLocaleString('en-US', {
        timeZone: timezone,
        hour: 'numeric',
        minute: '2-digit',
        hour12: timeFormat === '12hr'
    }) + ' ' + getTimezoneAbbreviation(dt, timezone);
    const datePart = dt.toLocaleString('en-US', {
        timeZone: timezone,
        month: 'short',
        day: 'numeric',
        year: 'numeric'
    });
    return timePart + ', ' + datePart;
}

/**
 * Fetch NOTAM data and update banner
 */
async function fetchAndUpdateNotamBanner() {
    if (!AIRPORT_ID) return;
    
    try {
        const baseUrl = window.location.protocol + '//' + window.location.host;
        const url = `${baseUrl}/api/notam.php?airport=${AIRPORT_ID}`;
        
        const response = await fetch(url, {
            method: 'GET',
            headers: {
                'Accept': 'application/json'
            },
            credentials: 'same-origin'
        });
        
        if (!response.ok) {
            console.warn('[NotamBanner] Failed to fetch NOTAMs:', response.status);
            return;
        }
        
        const data = await response.json();
        
        if (data.status !== 'success') {
            console.warn('[NotamBanner] Server returned error:', data.error);
            return;
        }
        
        updateNotamBanner(data.notams || []);
        
    } catch (error) {
        console.warn('[NotamBanner] Error fetching NOTAMs:', error);
    }
}

/**
 * Update NOTAM banner display
 * 
 * @param {Array} notams Array of NOTAM objects
 */
function updateNotamBanner(notams) {
    const container = document.getElementById('notam-banner-container');
    if (!container) return;
    
    const activeNotams = notams.filter(n => n.status === 'active');
    const scheduledNotams = notams.filter(n => n.status === 'inactive_scheduled');
    const upcomingNotams = notams.filter(n => n.status === 'upcoming_today' || n.status === 'upcoming_future');
    
    container.innerHTML = '';
    
    if (activeNotams.length > 0) {
        container.appendChild(createNotamBanner('active', activeNotams));
    }
    if (scheduledNotams.length > 0) {
        container.appendChild(createNotamBanner('scheduled', scheduledNotams));
    }
    if (upcomingNotams.length > 0) {
        container.appendChild(createNotamBanner('upcoming', upcomingNotams));
    }
}

/**
 * Format NOTAM time range for display
 *
 * @param {Object} notam NOTAM object from API
 * @param {string} mode 'active' | 'scheduled' | 'upcoming'
 * @return {string} Short human-readable time summary
 */
function formatNotamTimeRange(notam, mode) {
    if (mode === 'active') {
        const curEndUtc = notam.current_restriction_end_time_utc;
        const curEndLoc = notam.current_restriction_end_time_local;
        if (curEndUtc || curEndLoc) {
            const when = formatNotamDateTimeForAirport(curEndUtc, curEndLoc);
            return when ? `Active until ${when}` : 'Active until further notice';
        }
        const whenEnv = notam.end_time_utc
            ? formatNotamDateTimeForAirport(notam.end_time_utc, notam.end_time_local)
            : '';
        return whenEnv ? `Active until ${whenEnv}` : 'Active until further notice';
    }
    if (mode === 'scheduled') {
        const nxtUtc = notam.next_restriction_start_time_utc;
        const nxtLoc = notam.next_restriction_start_time_local;
        if (nxtUtc || nxtLoc) {
            const when = formatNotamDateTimeForAirport(nxtUtc, nxtLoc);
            return when ? `not active now - next window ${when}` : 'not active now - see NOTAM for schedule';
        }
        return 'not active now - see NOTAM for schedule';
    }
    const startWhen = formatNotamDateTimeForAirport(notam.start_time_utc, notam.start_time_local);
    const endWhen = notam.end_time_utc
        ? formatNotamDateTimeForAirport(notam.end_time_utc, notam.end_time_local)
        : '';
    if (endWhen) {
        return startWhen
            ? `effective ${startWhen} to ${endWhen}`
            : `effective through ${endWhen}`;
    }
    return startWhen
        ? `effective ${startWhen} until further notice`
        : 'effective see NOTAM for schedule';
}

/**
 * Create a single NOTAM line element.
 *
 * @param {Object} notam NOTAM object from API
 * @param {string} mode 'active' | 'scheduled' | 'upcoming'
 * @return {string} HTML fragment
 */
function createNotamLine(notam, mode) {
    let icon = '⚠️';
    let statusText = 'UPCOMING NOTAM';
    if (mode === 'active') {
        icon = '🚨';
        statusText = 'ACTIVE NOTAM';
    } else if (mode === 'scheduled') {
        icon = '⏸️';
        statusText = 'SCHEDULED BREAK';
    }
    const notamId = notam.id ? `[${escapeHtml(notam.id)}]` : '';
    const headline = notam.banner_headline
        ? escapeHtml(notam.banner_headline)
        : escapeHtml(notam.message || '');
    const scheduleLine = notam.banner_schedule_line
        ? escapeHtml(notam.banner_schedule_line)
        : escapeHtml(formatNotamTimeRange(notam, mode));
    const fullText = escapeHtml(notam.message || '');
    
    return `
        <div class="notam-line">
            <div class="notam-headline-row">
                <span class="notam-icon">${icon}</span>
                <span class="notam-status">${statusText}</span>
                <span class="notam-id">${notamId}</span>
                <span class="notam-headline">${headline}</span>
                <span class="notam-time-range">${scheduleLine}</span>
            </div>
            <div class="notam-full-text">${fullText}</div>
        </div>
    `;
}

/**
 * Create NOTAM banner element
 * 
 * @param {string} type 'active', 'scheduled', or 'upcoming'
 * @param {Array} notams Array of NOTAM objects
 * @return {HTMLElement} Banner element
 */
function createNotamBanner(type, notams) {
    const banner = document.createElement('div');
    banner.className = `notam-banner-${type}`;
    
    const mode = type === 'scheduled' ? 'scheduled' : (type === 'active' ? 'active' : 'upcoming');
    
    // Create a line for each NOTAM - no expand/collapse, just show all
    const notamLines = notams.map(notam => createNotamLine(notam, mode)).join('');
    
    banner.innerHTML = notamLines;
    
    return banner;
}

/**
 * Escape HTML to prevent XSS
 * 
 * @param {string} text Text to escape
 * @return {string} Escaped text
 */
function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

/**
 * Initialize NOTAM banner
 */
function initializeNotamBanner() {
    // Initial fetch
    fetchAndUpdateNotamBanner();
    
    // Refresh every 3 minutes
    notamRefreshInterval = setInterval(fetchAndUpdateNotamBanner, 180000);
}

// Initialize NOTAM banner
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeNotamBanner);
} else {
    initializeNotamBanner();
}

// Batched timestamp refresh for all webcams (debounced to reduce requests)
let timestampBatchPending = false;
function batchRefreshAllTimestamps() {
    if (timestampBatchPending) return;
    timestampBatchPending = true;
    for (let camIndex = 0; camIndex < WEBCAM_INITIAL_TIMESTAMPS.length; camIndex++) {
        const img = document.getElementById('webcam-' + camIndex);
        if (img && img.complete && img.naturalHeight !== 0) {
            updateWebcamTimestampOnLoad(camIndex);
        }
    }
    setTimeout(() => { timestampBatchPending = false; }, 1000);
}
// Refresh all timestamps every 30 seconds (batched)
// Delay initial call to ensure DOM is ready
if (WEBCAM_INITIAL_TIMESTAMPS.length > 0) {
    setTimeout(() => {
        setInterval(batchRefreshAllTimestamps, 30000);
    }, 1000);
}

// Fetch weather data using airport's configured refresh interval
// Fetch if any sources are configured in the sources array
const hasWeatherSources = AIRPORT_DATA && AIRPORT_DATA.weather_sources && AIRPORT_DATA.weather_sources.length > 0;
if (hasWeatherSources) {
    // Calculate weather refresh interval from airport config
    const weatherRefreshMs = (AIRPORT_DATA && AIRPORT_DATA.weather_refresh_seconds) 
        ? AIRPORT_DATA.weather_refresh_seconds * 1000 
        : 60000; // Default 60 seconds

    // Display initial weather data immediately if available (from cache)
    if (typeof INITIAL_WEATHER_DATA !== 'undefined' && INITIAL_WEATHER_DATA !== null) {
        currentWeatherData = INITIAL_WEATHER_DATA;

        // Timestamp before wind canvas: if updateWindVisual throws, we still show recency and fetchWeather still runs
        const initialDate = resolveWeatherLastUpdatedDate(INITIAL_WEATHER_DATA);
        if (initialDate !== null) {
            weatherLastUpdated = initialDate;
            updateWeatherTimestamp();
        }

        displayWeather(INITIAL_WEATHER_DATA);
        try {
            updateWindVisual(INITIAL_WEATHER_DATA);
        } catch (e) {
            console.error('[Weather] updateWindVisual failed (initial cache):', e);
        }

        console.log('[Weather] Initial data displayed from cache');
        checkAndUpdateOutageBanner();
    } else {
        // No initial weather data available - show empty fields
        displayEmptyWeather();
    }
    
    // First fetch: the weather API serves the same server-side cache the page
    // just embedded, so when the embedded observation is provably fresher than
    // the refresh interval, schedule the first fetch for when it ages out
    // instead of re-requesting identical data. Fail closed: any doubt (no
    // resolvable timestamp, client clock skew, future-dated observation, or
    // age past the interval) fetches immediately.
    let initialFetchDelayMs = 0;
    if (weatherLastUpdated !== null && !clientClockSkewDetected) {
        const dataAgeMs = Date.now() - weatherLastUpdated.getTime();
        if (dataAgeMs >= 0 && dataAgeMs < weatherRefreshMs) {
            initialFetchDelayMs = weatherRefreshMs - dataAgeMs;
        }
    }

    // The recurring timer starts alongside the first fetch so refreshes stay
    // one full interval apart (registering it earlier would let its first
    // tick race a deferred first fetch). Wake recovery is unaffected during
    // the deferred window: it drives refreshes through checkDataStaleness(),
    // and the embedded data is by definition fresher than the interval.
    function startWeatherRefresh() {
        fetchWeather();
        registerTimer('weather', weatherRefreshMs, function() {
            fetchWeather();
        });
        console.log('[Weather] Registered timer, interval:', (weatherRefreshMs / 1000) + 's');
    }
    if (initialFetchDelayMs > 0) {
        console.log('[Weather] Embedded data is fresh, first refresh in ' + Math.round(initialFetchDelayMs / 1000) + 's');
        setTimeout(startWeatherRefresh, initialFetchDelayMs);
    } else {
        startWeatherRefresh();
    }
}

// Track which images have already been handled to prevent infinite loops
const webcamErrorHandled = new Set();

/**
 * Set webcam placeholder image, properly clearing picture sources
 * 
 * When an img is inside a <picture> element, we need to clear all <source>
 * srcsets to ensure the browser uses the img's src instead.
 * 
 * @param {HTMLImageElement} img - The webcam image element
 * @param {number} camIndex - Camera index (for logging)
 */
function setWebcamPlaceholder(img, camIndex) {
    const protocol = (window.location.protocol === 'https:') ? 'https:' : 'http:';
    const host = window.location.host;
    const placeholderUrl = `${protocol}//${host}/webcam.php?id=${encodeURIComponent(AIRPORT_ID)}&cam=999`;
    
    // Clear srcset to prevent browser from using cached/stale sources
    img.srcset = '';
    img.src = placeholderUrl;
    
    // Also clear <source> elements in parent <picture> if present
    const picture = img.closest('picture');
    if (picture) {
        picture.querySelectorAll('source').forEach(source => {
            source.srcset = '';
        });
    }
}

/**
 * Check if a webcam image is stale and should show placeholder
 * Uses failclosed threshold - data too old to display
 * 
 * @param {number} camIndex - Camera index
 * @returns {boolean} True if webcam should show placeholder
 */
function isWebcamStale(camIndex) {
    const timestamp = CAM_TS[camIndex] || 0;
    if (timestamp <= 0) {
        return true; // No timestamp = stale
    }
    
    const now = Math.floor(Date.now() / 1000);
    const age = now - timestamp;
    
    return age >= STALE_FAILCLOSED_SECONDS;
}

/**
 * Check if we have a real webcam image (not placeholder)
 * Used to decide: show stale overlay vs try history vs placeholder
 */
function hasRealWebcamImage(camIndex) {
    const img = document.getElementById(`webcam-${camIndex}`);
    if (!img) return false;
    if (img.src && img.src.includes('cam=999')) return false;
    return img.complete && img.naturalHeight > 0;
}

/**
 * Show stale overlay on webcam - keep image, dim it, add message
 * Call when image exists but exceeds fail-closed threshold
 */
function showStaleWebcamOverlay(camIndex, timestamp) {
    const container = document.querySelector(`#webcam-${camIndex}`)?.closest('.webcam-container');
    if (!container) return;
    let overlay = container.querySelector('.webcam-stale-overlay');
    if (!overlay) {
        overlay = document.createElement('div');
        overlay.className = 'webcam-stale-overlay';
        overlay.setAttribute('role', 'status');
        overlay.setAttribute('aria-live', 'polite');
        container.appendChild(overlay);
    }
    const timeStr = timestamp
        ? (typeof clientClockSkewDetected !== 'undefined' && clientClockSkewDetected && typeof formatObservationTimeForClockSkew === 'function'
            ? formatObservationTimeForClockSkew(timestamp)
            : (typeof formatWebcamTimestampForDisplay === 'function' ? formatWebcamTimestampForDisplay(timestamp) : '--'))
        : '';
    overlay.innerHTML = '<span class="stale-message">Live image unavailable. Tap for time-lapse history.</span>' +
        (timeStr ? '<span class="stale-timestamp">Last Updated: ' + timeStr + '</span>' : '');
    overlay.style.display = 'flex';
    container.classList.add('webcam-stale-dimmed');
    const timestampElem = document.getElementById(`webcam-timestamp-${camIndex}`);
    if (timestampElem && timestamp) updateTimestampDisplay(timestampElem, timestamp);
}

/**
 * Hide stale overlay when image becomes fresh again
 */
function hideStaleWebcamOverlay(camIndex) {
    const container = document.querySelector(`#webcam-${camIndex}`)?.closest('.webcam-container');
    if (container) {
        container.classList.remove('webcam-stale-dimmed');
        const overlay = container.querySelector('.webcam-stale-overlay');
        if (overlay) overlay.style.display = 'none';
    }
}

/**
 * Fetch latest frame from history API when main webcam is stale
 * Phase 2: First-load or refresh when already stale - get image from history
 * @param {number} camIndex Camera index
 * @param {number} timestamp Latest timestamp (from mtime, may be stale)
 * @param {HTMLImageElement|null} imgEl Image element to update
 */
function tryFetchStaleFromHistory(camIndex, timestamp, imgEl) {
    const protocol = (window.location.protocol === 'https:') ? 'https:' : 'http:';
    const host = window.location.host;
    const historyUrl = `${protocol}//${host}/api/webcam-history.php?id=${encodeURIComponent(AIRPORT_ID)}&cam=${camIndex}`;
    fetch(historyUrl, { cache: 'no-store', credentials: 'same-origin' })
        .then(r => r.ok ? r.json() : null)
        .then(json => {
            if (!json || !json.enabled || !json.available || !Array.isArray(json.frames) || json.frames.length === 0) {
                if (imgEl) {
                    imgEl.onerror = null;
                    setWebcamPlaceholder(imgEl, camIndex);
                }
                console.warn('[Webcam ' + camIndex + '] Stale, no history - showing placeholder');
                return;
            }
            const latest = json.frames[json.frames.length - 1];
            const relUrl = latest.url || `/api/webcam-history.php?id=${encodeURIComponent(AIRPORT_ID)}&cam=${camIndex}&ts=${latest.timestamp}`;
            const frameUrl = relUrl.startsWith('http') ? relUrl : `${protocol}//${host}${relUrl}`;
            const skeleton = document.getElementById(`webcam-skeleton-${camIndex}`);
            if (skeleton) skeleton.style.display = 'none';
            const img = imgEl || document.getElementById(`webcam-${camIndex}`);
            if (!img) return;
            img.onerror = () => {
                if (img) {
                    img.onerror = null;
                    setWebcamPlaceholder(img, camIndex);
                }
            };
            img.src = frameUrl;
            img.srcset = '';
            const picture = img.closest('picture');
            if (picture) picture.querySelectorAll('source').forEach(s => { s.srcset = ''; });
            CAM_TS[camIndex] = latest.timestamp;
            img.dataset.initialTimestamp = String(latest.timestamp);
            img.setAttribute('data-ts', String(latest.timestamp));
            img.onload = () => {
                const tsEl = document.getElementById(`webcam-timestamp-${camIndex}`);
                if (tsEl) updateTimestampDisplay(tsEl, latest.timestamp);
                showStaleWebcamOverlay(camIndex, latest.timestamp);
            };
            console.warn('[Webcam ' + camIndex + '] Stale - loaded from history, showing overlay');
        })
        .catch(() => {
            if (imgEl) {
                imgEl.onerror = null;
                setWebcamPlaceholder(imgEl, camIndex);
            }
            console.warn('[Webcam ' + camIndex + '] Stale, history fetch failed - showing placeholder');
        });
}

// Handle webcam image load errors - try history first (seamless initial load when stale), then placeholder
// Expose on window for inline onerror handlers (ensures availability before script fully executes)
function handleWebcamError(camIndex, img) {
    // Prevent infinite loops - if we've already handled this error or it's a placeholder URL, stop
    const errorKey = `${camIndex}-${img.src}`;
    if (webcamErrorHandled.has(errorKey) || img.src.includes('cam=999')) {
        return; // Already handled or is placeholder - prevent infinite loop
    }
    // If failed URL is from history API, we already tried history - go straight to placeholder
    if (img.src.includes('webcam-history.php')) {
        webcamErrorHandled.add(errorKey);
        showPlaceholderAfterError(camIndex, img);
        return;
    }
    
    webcamErrorHandled.add(errorKey);
    
    // Extract format and variant from image URL for logging
    const formatMatch = img.src.match(/[&?]fmt=([^&]+)/);
    const variantMatch = img.src.match(/[&?]size=([^&]+)/);
    const format = formatMatch ? formatMatch[1] : 'unknown';
    const variant = variantMatch ? variantMatch[1] : 'unknown';
    
    console.error(`[Webcam ${camIndex}] Image failed to load - format: ${format}, variant: ${variant}, URL: ${img.src}`);
    const skeleton = document.getElementById(`webcam-skeleton-${camIndex}`);
    if (skeleton) skeleton.style.display = 'none';
    
    // Option 1: Try history first for seamless initial load when main webcam returns 503 (stale)
    tryFetchStaleFromHistory(camIndex, null, img);
}

/**
 * Show placeholder after error - used when history already tried or not applicable
 */
function showPlaceholderAfterError(camIndex, img) {
    const skeleton = document.getElementById(`webcam-skeleton-${camIndex}`);
    if (skeleton) skeleton.style.display = 'none';
    const protocol = (window.location.protocol === 'https:') ? 'https:' : 'http:';
    const host = window.location.host;
    const airportId = AIRPORT_ID || '';
    const placeholderUrl = `${protocol}//${host}/webcam.php?id=${encodeURIComponent(airportId)}&cam=999`;
    img.onerror = null;
    const newImg = img.cloneNode(false);
    if (img.id) newImg.id = img.id;
    if (img.className) newImg.className = img.className;
    if (img.dataset) {
        Object.keys(img.dataset).forEach(key => {
            newImg.dataset[key] = img.dataset[key];
        });
    }
    if (img.parentNode) {
        img.parentNode.replaceChild(newImg, img);
        newImg.src = placeholderUrl;
        webcamErrorHandled.add(`${camIndex}-${placeholderUrl}`);
    }
}
window.handleWebcamError = handleWebcamError;

/**
 * Setup webcam refresh using the timer worker
 * 
 * Uses the centralized timer worker for reliable refresh that isn't
 * throttled in background tabs on desktop. Mobile devices pause when
 * the tab is hidden to conserve battery.
 * 
 * @param {number} camIndex Camera index
 * @param {number} baseInterval Refresh interval in seconds (minimum 60, typically 60-900)
 */
function setupWebcamRefresh(camIndex, baseInterval) {
    // Initialize last fetch tracking
    CAM_LAST_FETCH[camIndex] = Date.now();
    
    // First refresh: Delay by 100ms to allow API response to arrive with variant heights
    // This prevents 404s on first load due to fallback variant heights ([1080, 720, 360])
    setTimeout(() => {
        safeSwapCameraImage(camIndex);
    }, 100);
    
    // Register with timer worker
    const timerId = 'webcam-' + camIndex;
    const intervalMs = baseInterval * 1000;
    
    registerTimer(timerId, intervalMs, function() {
        CAM_LAST_FETCH[camIndex] = Date.now();
        safeSwapCameraImage(camIndex);
    });
    
    console.log('[Webcam] Registered timer for cam', camIndex, 'interval:', baseInterval + 's');
}

/**
 * Observe format and variant from picture element and store in localStorage
 * 
 * Extracts format and size from currentSrc URL and stores browser preferences.
 * Called on image load events to detect which format and variant browser selected.
 * 
 * @param {number} camIndex Camera index
 * @param {HTMLImageElement} img Image element
 */
function observeWebcamFormat(camIndex, img) {
    const currentSrc = img.currentSrc || img.src;
    const formatMatch = currentSrc.match(/[&?]fmt=([^&]+)/);
    const sizeMatch = currentSrc.match(/[&?]size=([^&]+)/);
    
    let detectedFormat = null;
    let detectedVariant = null;
    
    if (formatMatch) {
        const format = formatMatch[1].toLowerCase();
        if (['webp', 'jpg', 'jpeg'].includes(format)) {
            detectedFormat = format === 'jpeg' ? 'jpg' : format;
        }
    }
    
    if (sizeMatch) {
        const size = sizeMatch[1].toLowerCase();
        // Support 'original' and height-based variants (e.g., 720, 360)
        if (size === 'original') {
            detectedVariant = 'original';
        } else if (!isNaN(parseInt(size))) {
            detectedVariant = parseInt(size);
        }
        // Note: Old named variants (thumb, small, etc.) are no longer supported
    }
    
    // Log detected format and variant for debugging
    if (detectedFormat || detectedVariant) {
        const formatStr = detectedFormat || 'unknown';
        const variantStr = detectedVariant || 'unknown';
        console.log(`[Webcam ${camIndex}] Browser selected format: ${formatStr}, variant: ${variantStr}`);
    }
}

/**
 * Get preferred format for live webcam polling
 * 
 * Returns the best available modern format from server-enabled formats.
 * Priority: WebP > JPEG
 * 
 * Note: This is used for live webcam polling. The history player and initial
 * webcam display use native <picture> elements for browser-based format selection.
 * 
 * @param {Array<string>} serverFormats Server-enabled formats (from mtime response)
 * @returns {string} Preferred format: 'webp' or 'jpg'
 */
function getPreferredFormat(serverFormats) {
    // Return best available format
    if (serverFormats && serverFormats.includes('webp')) {
        return 'webp';
    }
    return 'jpg';
}

/**
 * Get preferred variant height based on actual element display size
 * 
 * Uses the actual rendered height of the webcam element to choose the appropriate
 * image size variant. Returns a height in pixels that should be used.
 * 
 * Dashboard Strategy: Always uses sized variants (never 'original') to ensure
 * WebP format availability. Original images only have JPG format, while sized
 * variants have both JPG and WebP, enabling modern browsers to use efficient WebP.
 * 
 * @param {string} context - Optional context: 'player' for history player, 
 *                           or defaults to grid view
 * @param {Array<number>} availableHeights - Optional array of available heights to choose from
 * @returns {number} Preferred height in pixels (never returns 'original' for dashboard)
 */
function getPreferredVariant(context, availableHeights = null) {
    const dpr = window.devicePixelRatio || 1;
    let displayHeight = 0;
    
    // Try to get actual element height based on context
    if (context === 'player') {
        // Webcam history player - use the player container
        const playerContainer = document.querySelector('.webcam-player-image-container');
        if (playerContainer && playerContainer.clientHeight > 0) {
            displayHeight = playerContainer.clientHeight;
        }
    } else {
        // Grid view - use the first webcam container as reference
        // All webcam cards are the same size in the grid
        const webcamContainer = document.querySelector('.webcam-container');
        if (webcamContainer && webcamContainer.clientHeight > 0) {
            displayHeight = webcamContainer.clientHeight;
        }
    }
    
    // Fallback to viewport height if element not found or not rendered yet
    if (displayHeight === 0) {
        // Estimate height from viewport (assume 16:9 aspect ratio for estimation)
        const viewportWidth = window.innerWidth || document.documentElement.clientWidth;
        displayHeight = Math.round(viewportWidth * 9 / 16);
    }
    
    // Effective height accounts for device pixel ratio (retina displays)
    // This ensures sharp images on high-DPI screens
    const effectiveHeight = displayHeight * dpr;
    
    // If available heights provided, choose closest match
    if (availableHeights && Array.isArray(availableHeights) && availableHeights.length > 0) {
        // Sort heights descending
        const sortedHeights = [...availableHeights].sort((a, b) => b - a);
        
        // Find smallest height that's >= effective height (with 1.25x headroom)
        // Reduced from 1.5x to be less conservative and prefer sized variants
        const targetHeight = effectiveHeight * 1.25;
        for (const height of sortedHeights) {
            if (height >= targetHeight) {
                return height;
            }
        }
        
        // No variant is large enough - return largest available variant
        // This ensures WebP format availability (original only has JPG)
        return sortedHeights[0];
    }
    
    // Default heights if not provided - fallback to 1080p
    const defaultHeights = [1080, 720, 360];
    const targetHeight = effectiveHeight * 1.25;
    
    for (const height of defaultHeights) {
        if (height >= targetHeight) {
            return height;
        }
    }
    
    // Very large display - return largest default variant (not 'original')
    // This ensures WebP format is available for modern browsers
    return 1080;
}

/**
 * Check if image is already rendered on page
 * 
 * @param {number} camIndex Camera index
 * @returns {boolean} True if image is loaded and visible
 */
function hasExistingImage(camIndex) {
    const img = document.getElementById(`webcam-${camIndex}`);
    if (!img) return false;
    
    // Image is loaded and visible
    if (img.complete && img.naturalHeight > 0) {
        return true;
    }
    
    // We have a timestamp (image was loaded before)
    if (CAM_TS[camIndex] && CAM_TS[camIndex] > 0) {
        return true;
    }
    
    return false;
}

/**
 * Calculate image hash for cache busting
 * 
 * @param {string} airportId Airport ID
 * @param {number} camIndex Camera index
 * @param {string} format Format: 'jpg' or 'webp'
 * @param {number} timestamp Image timestamp
 * @param {number} size Image size
 * @returns {string} 8-character hex hash
 */
function calculateImageHash(airportId, camIndex, format, timestamp, size) {
    const hashInput = `${airportId}_${camIndex}_${format}_${timestamp}_${size || 0}`;
    let hash = 0;
    for (let i = 0; i < hashInput.length; i++) {
        const char = hashInput.charCodeAt(i);
        hash = ((hash << 5) - hash) + char;
        hash = hash & hash; // Convert to 32-bit integer
    }
    // Convert to hex string and take first 8 chars
    return Math.abs(hash).toString(16).padStart(8, '0').substring(0, 8);
}

/**
 * Update image silently (no user alerts)
 * 
 * @param {number} camIndex Camera index
 * @param {string} blobUrl Blob URL of image
 * @param {number} timestamp Image timestamp
 */
function updateImageSilently(camIndex, blobUrl, timestamp) {
    const img = document.getElementById(`webcam-${camIndex}`);
    if (img) {
        const oldSrc = img.src;
        
        // Clear ALL srcset attributes so browser uses our blob URL
        // The browser prefers srcset over src, so we must clear:
        // 1. <source srcset> elements in the parent <picture>
        // 2. The <img srcset> attribute itself
        const picture = img.closest('picture');
        if (picture) {
            const sources = picture.querySelectorAll('source');
            sources.forEach(source => {
                source.srcset = '';
            });
        }
        
        // Clear img srcset - this is critical! Browser prefers srcset over src
        if (img.srcset) {
            img.srcset = '';
        }
        
        img.src = blobUrl;
        
        if (timestamp) {
            img.dataset.initialTimestamp = timestamp.toString();
            img.setAttribute('data-ts', timestamp.toString()); // Set data-ts for timestamp comparison
            CAM_TS[camIndex] = timestamp;
        }
        
        // Cleanup old blob URL if it was a blob (after a delay to ensure new image loads)
        if (oldSrc.startsWith('blob:')) {
            setTimeout(() => {
                URL.revokeObjectURL(oldSrc);
            }, 100);
        }
        
        // Update timestamp display silently
        const timestampElem = document.getElementById(`webcam-timestamp-${camIndex}`);
        if (timestampElem && timestamp) {
            updateTimestampDisplay(timestampElem, timestamp);
        }
        
        // Hide skeleton
        const skeleton = document.getElementById(`webcam-skeleton-${camIndex}`);
        if (skeleton) skeleton.style.display = 'none';
    }
}

/**
 * Verify blob EXIF and display image if valid
 * 
 * For aviation safety: Only displays image if EXIF timestamp is verified.
 * If verification fails, keeps current image and logs warning.
 * 
 * @param {Blob} blob - Image blob to verify and display
 * @param {number} camIndex - Camera index
 * @param {number} expectedTimestamp - Expected Unix timestamp (seconds)
 * @param {string} context - Context string for logging (e.g., "format retry", "initial load")
 * @returns {Promise<boolean>} True if image was verified and displayed, false otherwise
 */
async function verifyAndDisplayImage(blob, camIndex, expectedTimestamp, context = '') {
    // Skip verification if no expected timestamp (shouldn't happen with our backend)
    if (!expectedTimestamp || expectedTimestamp <= 0) {
        console.warn(`[Webcam ${camIndex}] No expected timestamp for verification - rejecting image`);
        return false;
    }
    
    // Verify EXIF timestamp
    const verification = await verifyWebcamImageTimestamp(blob, expectedTimestamp, camIndex);
    
    if (!verification.verified) {
        // Verification failed - keep current image
        console.warn(`[Webcam ${camIndex}] Image verification FAILED (${verification.reason})${context ? ' during ' + context : ''} - keeping current image`);
        if (verification.exifTimestamp) {
            console.warn(`[Webcam ${camIndex}] Expected: ${new Date(expectedTimestamp * 1000).toISOString()}, EXIF: ${new Date(verification.exifTimestamp * 1000).toISOString()}`);
        }
        return false;
    }
    
    // Verification passed - safe to display
    const blobUrl = URL.createObjectURL(blob);
    console.log(`[Webcam ${camIndex}] Image VERIFIED${context ? ' (' + context + ')' : ''} - EXIF: ${new Date(verification.exifTimestamp * 1000).toISOString()}`);
    updateImageSilently(camIndex, blobUrl, expectedTimestamp);
    return true;
}

/**
 * Load image from URL with EXIF verification
 * 
 * @param {string} url Image URL
 * @param {number} camIndex Camera index
 * @param {number} timestamp Expected image timestamp
 */
async function loadImageFromUrl(url, camIndex, timestamp) {
    try {
        // Add cache-busting parameter to bypass stale-while-revalidate caching
        // This ensures we always get fresh images, not stale cached versions
        const separator = url.includes('?') ? '&' : '?';
        const cacheBust = Date.now() + Math.random().toString(36).substring(7);
        const urlWithCacheBust = `${url}${separator}_cb=${cacheBust}`;
        
        const response = await fetch(urlWithCacheBust, {
            cache: 'no-store',
            credentials: 'same-origin'
        });
        
        if (response.status === 200) {
            const blob = await response.blob();
            await verifyAndDisplayImage(blob, camIndex, timestamp, 'direct load');
        }
    } catch (error) {
        // Silent error - user already has image or placeholder
    }
}


/**
 * Handle JPEG generating (aggressive backoff)
 * 
 * @param {number} camIndex Camera index
 * @param {boolean} hasExisting Whether image is already rendered
 * @param {object} data 202 response data
 * @param {number} expectedTimestamp Expected EXIF timestamp for verification
 */
async function handleJpegGenerating(camIndex, hasExisting, data, expectedTimestamp) {
    const { fallback_url } = data;
    
    if (!hasExisting) {
        // Initial load: wait briefly (0.2s, 0.5s, 1s) then show placeholder
        const backoffs = [200, 500, 1000];
        let attempt = 0;
        let isComplete = false; // Guard to prevent multiple completions
        
        const tryLoad = async () => {
            // Check if we've exceeded attempts or already completed
            if (isComplete || attempt >= backoffs.length) {
                if (!isComplete) {
                    isComplete = true;
                    // Show placeholder via webcam.php endpoint
                    const img = document.getElementById(`webcam-${camIndex}`);
                    if (img) {
                        setWebcamPlaceholder(img, camIndex);
                    }
                }
                return;
            }
            
            await new Promise(resolve => setTimeout(resolve, backoffs[attempt]));
            attempt++;
            
            try {
                const response = await fetch(fallback_url, {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                
                if (response.status === 200) {
                    isComplete = true;
                    const blob = await response.blob();
                    // Verify EXIF before displaying
                    const verified = await verifyAndDisplayImage(blob, camIndex, expectedTimestamp, 'JPEG generating');
                    if (!verified) {
                        // Verification failed but we got a 200 - show placeholder
                        const img = document.getElementById(`webcam-${camIndex}`);
                        if (img) {
                            setWebcamPlaceholder(img, camIndex);
                        }
                    }
                    return;
                }
                
                if (response.status === 202) {
                    // Still generating - retry only if we haven't exceeded attempts
                    if (attempt < backoffs.length) {
                        tryLoad();
                    } else {
                        isComplete = true;
                        // Show placeholder
                        const img = document.getElementById(`webcam-${camIndex}`);
                        if (img) {
                            setWebcamPlaceholder(img, camIndex);
                        }
                    }
                    return;
                }
            } catch (error) {
                // Retry only if we haven't exceeded attempts
                if (attempt < backoffs.length) {
                    tryLoad();
                } else {
                    isComplete = true;
                    // Show placeholder after all attempts failed
                    const img = document.getElementById(`webcam-${camIndex}`);
                    if (img) {
                        setWebcamPlaceholder(img, camIndex);
                    }
                }
            }
        };
        
        tryLoad();
    } else {
        // Refresh: wait briefly (0.5s, 1s, 2s) then show last known image
        const backoffs = [500, 1000, 2000];
        let attempt = 0;
        let isComplete = false; // Guard to prevent multiple completions
        
        const tryLoad = async () => {
            // Check if we've exceeded attempts or already completed
            if (isComplete || attempt >= backoffs.length) {
                // Keep existing image (already rendered)
                return;
            }
            
            await new Promise(resolve => setTimeout(resolve, backoffs[attempt]));
            attempt++;
            
            try {
                const response = await fetch(fallback_url, {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                
                if (response.status === 200) {
                    isComplete = true;
                    const blob = await response.blob();
                    // Verify EXIF before displaying
                    await verifyAndDisplayImage(blob, camIndex, expectedTimestamp, 'JPEG generating refresh');
                    // If verification fails, keep existing image (silent failure)
                    return;
                }
                
                if (response.status === 202) {
                    // Still generating - retry only if we haven't exceeded attempts
                    if (attempt < backoffs.length) {
                        tryLoad();
                    }
                    return;
                }
            } catch (error) {
                // Retry only if we haven't exceeded attempts
                if (attempt < backoffs.length) {
                    tryLoad();
                }
                // If all attempts failed, keep existing image (silent failure)
            }
        };
        
        tryLoad();
    }
}

/**
 * Cancel format retry for camera
 * 
 * @param {number} camIndex Camera index
 */
function cancelFormatRetry(camIndex) {
    if (!window.formatRetries) return;
    
    const retry = window.formatRetries.get(camIndex);
    if (retry) {
        if (retry.abortController) {
            retry.abortController.abort();
        }
        if (retry.timeoutId) {
            clearTimeout(retry.timeoutId);
        }
        window.formatRetries.delete(camIndex);
    }
}

/**
 * Start format retry with lightweight checks
 * 
 * Uses mtime endpoint to check format availability before requesting image.
 * Reduces unnecessary image requests.
 * 
 * @param {number} camIndex Camera index
 * @param {object} data 202 response data
 */
function startFormatRetry(camIndex, data) {
    // Cancel any existing retry for this camera
    cancelFormatRetry(camIndex);
    
    const { preferred_url, format, jpeg_timestamp, estimated_ready_seconds } = data;
    const variantMatch = preferred_url ? preferred_url.match(/[&?]size=([^&]+)/) : null;
    const variant = variantMatch ? variantMatch[1] : 'original';
    
    console.log(`[Webcam ${camIndex}] Starting format retry - format: ${format}, variant: ${variant}, estimated: ${estimated_ready_seconds || 'unknown'}s`);
    
    const abortController = new AbortController();
    const maxWait = 10000; // 10 seconds max
    const startTime = Date.now();
    let retryCount = 0;
    
    if (!window.formatRetries) {
        window.formatRetries = new Map();
    }
    window.formatRetries.set(camIndex, { abortController, jpegTimestamp: jpeg_timestamp });
    
    const attemptRetry = async () => {
        // Check timeout
        if (Date.now() - startTime > maxWait) {
            window.formatRetries.delete(camIndex);
            return; // Silent timeout - user already has fallback
        }
        
        // Check if new cycle started (timestamp changed)
        try {
            const protocol = (window.location.protocol === 'https:') ? 'https:' : 'http:';
            const host = window.location.host;
            const mtimeResponse = await fetch(
                `${protocol}//${host}/webcam.php?id=${AIRPORT_ID}&cam=${camIndex}&mtime=1&_=${Date.now()}`,
                { 
                    signal: abortController.signal,
                    cache: 'no-store',
                    credentials: 'same-origin'
                }
            );
            
            if (!mtimeResponse.ok) {
                throw new Error('mtime check failed');
            }
            
            const mtimeData = await mtimeResponse.json();
            
            // New cycle started - cancel this retry
            if (mtimeData.timestamp && mtimeData.timestamp !== jpeg_timestamp) {
                window.formatRetries.delete(camIndex);
                return; // Silent cancellation
            }
            
            // Check if format is now available (lightweight check)
            if (mtimeData.formatReady && mtimeData.formatReady[format]) {
                // Format ready! Request the image
                const variantMatch = preferred_url.match(/[&?]size=([^&]+)/);
                const variant = variantMatch ? variantMatch[1] : 'original';
                console.log(`[Webcam ${camIndex}] Format ready after retry - format: ${format}, variant: ${variant}`);
                
                try {
                    const imageResponse = await fetch(preferred_url, {
                        signal: abortController.signal,
                        cache: 'no-store',
                        credentials: 'same-origin'
                    });
                    
                    if (imageResponse.status === 200) {
                        // Success - verify EXIF before upgrading image
                        const blob = await imageResponse.blob();
                        const verified = await verifyAndDisplayImage(blob, camIndex, mtimeData.timestamp, 'format upgrade');
                        if (verified) {
                            console.log(`[Webcam ${camIndex}] Upgraded to preferred format - format: ${format}, variant: ${variant}`);
                        }
                        // Whether verified or not, we're done with this retry cycle
                        window.formatRetries.delete(camIndex);
                        return;
                    }
                } catch (error) {
                    if (error.name !== 'AbortError') {
                        // Network error - retry with backoff
                        console.warn(`[Webcam ${camIndex}] Retry failed - format: ${format}, variant: ${variant}, error: ${error.message}`);
                        scheduleNextRetry();
                    }
                    return;
                }
            }
            
            // Format not ready yet - schedule next check
            retryCount++;
            const variantMatch = preferred_url.match(/[&?]size=([^&]+)/);
            const variant = variantMatch ? variantMatch[1] : 'original';
            console.log(`[Webcam ${camIndex}] Format not ready (retry ${retryCount}) - format: ${format}, variant: ${variant}`);
            scheduleNextRetry();
            
        } catch (error) {
            if (error.name === 'AbortError') {
                return; // Cancelled
            }
            // Error checking mtime - retry with backoff
            scheduleNextRetry();
        }
        
        function scheduleNextRetry() {
            // Fixed 5 second backoff
            const backoff = 5000;
            retryCount++;
            
            // Check if we'd exceed max wait
            if (Date.now() - startTime + backoff > maxWait) {
                window.formatRetries.delete(camIndex);
                return; // Silent timeout
            }
            
            const timeoutId = setTimeout(attemptRetry, backoff);
            const retry = window.formatRetries.get(camIndex);
            if (retry) {
                retry.timeoutId = timeoutId;
            }
        }
    };
    
    // Start first check after initial delay (5 seconds)
    const initialDelay = 5000;
    const timeoutId = setTimeout(attemptRetry, initialDelay);
    const retry = window.formatRetries.get(camIndex);
    if (retry) {
        retry.timeoutId = timeoutId;
    }
}

/**
 * Handle HTTP 202 response (format generating)
 * 
 * @param {number} camIndex Camera index
 * @param {object} data 202 response data
 * @param {boolean} hasExisting Whether image is already rendered
 * @param {number} jpegTimestamp JPEG timestamp
 */
async function handle202Response(camIndex, data, hasExisting, jpegTimestamp) {
    const { format, fallback_url, preferred_url, estimated_ready_seconds } = data;
    
    // Extract variant from URLs for logging
    const variantMatch = preferred_url ? preferred_url.match(/[&?]size=([^&]+)/) : null;
    const variant = variantMatch ? variantMatch[1] : 'original';
    
    // Special case: JPEG is generating (our fallback)
    if (format === 'jpg') {
        console.warn(`[Webcam ${camIndex}] JPEG generating (fallback) - variant: ${variant}, estimated: ${estimated_ready_seconds || 'unknown'}s`);
        await handleJpegGenerating(camIndex, hasExisting, data, jpegTimestamp);
        return;
    }
    
    // Preferred format (WebP) is generating
    console.log(`[Webcam ${camIndex}] ${format.toUpperCase()} generating - variant: ${variant}, estimated: ${estimated_ready_seconds || 'unknown'}s, using fallback`);
    if (!hasExisting) {
        // Initial load: use fallback immediately, no waiting
        await loadImageFromUrl(fallback_url, camIndex, jpegTimestamp);
        return;
    }
    
    // Refresh: load fallback immediately, retry preferred format in background
    await loadImageFromUrl(fallback_url, camIndex, jpegTimestamp);
    startFormatRetry(camIndex, data);
}

/**
 * Load webcam image with 202 handling
 * 
 * @param {number} camIndex Camera index
 * @param {string} url Image URL (with explicit fmt= parameter)
 * @param {string} preferredFormat Preferred format
 * @param {boolean} hasExisting Whether image is already rendered
 * @param {number} jpegTimestamp JPEG timestamp from mtime endpoint
 */
async function loadWebcamImage(camIndex, url, preferredFormat, hasExisting, jpegTimestamp) {
    // Extract variant from URL for logging
    const variantMatch = url.match(/[&?]size=([^&]+)/);
    const requestedVariant = variantMatch ? variantMatch[1] : 'original';
    
    console.log(`[Webcam ${camIndex}] Requesting image - format: ${preferredFormat}, variant: ${requestedVariant}`);
    
    try {
        const response = await fetch(url, {
            cache: 'no-store',
            credentials: 'same-origin'
        });
        
        if (response.status === 200) {
            // Format ready - verify EXIF timestamp before displaying
            const blob = await response.blob();
            
            // Safety verification: Confirm image EXIF timestamp matches expected timestamp
            // This ensures we're displaying the correct image, not a stale cached version
            // Our backend enforces EXIF on all images, so missing EXIF = reject
            const verification = await verifyWebcamImageTimestamp(blob, jpegTimestamp, camIndex);
            
            if (!verification.verified) {
                // Verification failed - keep current image, will retry on next poll
                console.warn(`[Webcam ${camIndex}] Image verification FAILED (${verification.reason}) - keeping current image`);
                if (verification.exifTimestamp) {
                    console.warn(`[Webcam ${camIndex}] Expected timestamp: ${new Date(jpegTimestamp * 1000).toISOString()}, EXIF timestamp: ${new Date(verification.exifTimestamp * 1000).toISOString()}`);
                }
                // Don't update display - keep showing last verified image
                CAM_LAST_FETCH[camIndex] = Date.now(); // Still mark that we attempted
                return;
            }
            
            // Verification passed - safe to display
            const blobUrl = URL.createObjectURL(blob);
            console.log(`[Webcam ${camIndex}] Image VERIFIED and loaded - format: ${preferredFormat}, variant: ${requestedVariant}, EXIF: ${new Date(verification.exifTimestamp * 1000).toISOString()}`);
            updateImageSilently(camIndex, blobUrl, jpegTimestamp);
            CAM_LAST_FETCH[camIndex] = Date.now();
            return;
        }
        
        if (response.status === 202) {
            // Format generating
            const data = await response.json();
            console.log(`[Webcam ${camIndex}] Format generating (202) - format: ${preferredFormat}, variant: ${requestedVariant}, estimated: ${data.estimated_ready_seconds || 'unknown'}s`);
            await handle202Response(camIndex, data, hasExisting, jpegTimestamp);
            return;
        }
        
        throw new Error(`Unexpected status: ${response.status}`);
        
    } catch (error) {
        // Network error - use fallback
        console.error(`[Webcam ${camIndex}] Request failed - format: ${preferredFormat}, variant: ${requestedVariant}, error: ${error.message}`);
        handleRequestError(error, camIndex, hasExisting);
    }
}

/**
 * Verify webcam image EXIF timestamp matches expected timestamp
 * 
 * For aviation safety: Ensures the displayed image is actually from the
 * timestamp we expect, preventing display of stale cached images.
 * 
 * @param {Blob} blob - Image blob to verify
 * @param {number} expectedTimestamp - Expected Unix timestamp (seconds)
 * @param {number} camIndex - Camera index for logging
 * @returns {Promise<{verified: boolean, reason: string, exifTimestamp: number|null}>}
 */
async function verifyWebcamImageTimestamp(blob, expectedTimestamp, camIndex) {
    // Tolerance for clock drift between server and EXIF timestamp
    // Our pipeline should have near-zero drift, but allow 5 seconds for safety
    const TOLERANCE_SECONDS = 5;
    
    // Check if ExifTimestamp library is loaded
    if (typeof ExifTimestamp === 'undefined' || typeof ExifTimestamp.verify !== 'function') {
        console.error(`[Webcam ${camIndex}] ExifTimestamp library not loaded - cannot verify image`);
        return { verified: false, reason: 'library_not_loaded', exifTimestamp: null };
    }
    
    try {
        const result = await ExifTimestamp.verify(blob, expectedTimestamp, TOLERANCE_SECONDS);
        return result;
    } catch (e) {
        console.error(`[Webcam ${camIndex}] EXIF verification error:`, e.message);
        return { verified: false, reason: 'verification_error', exifTimestamp: null, error: e.message };
    }
}

/**
 * Handle request error
 * 
 * @param {Error} error Error object
 * @param {number} camIndex Camera index
 * @param {boolean} hasExisting Whether image is already rendered
 */
function handleRequestError(error, camIndex, hasExisting) {
    // Silent error handling - user already has image or placeholder
    if (!hasExisting) {
        // Initial load failed - show placeholder via webcam.php endpoint
        const img = document.getElementById(`webcam-${camIndex}`);
        if (img) {
            setWebcamPlaceholder(img, camIndex);
        }
    }
    // If has existing image, keep it (silent failure)
}

/**
 * Safely swap camera image only when the backend has a newer image and the new image is loaded
 * 
 * @param {number} camIndex Camera index
 * @param {boolean} forceRefresh If true, bypass timestamp check and force image reload (useful after visibility change)
 */
function safeSwapCameraImage(camIndex, forceRefresh = false) {
    // Get current timestamp from CAM_TS, fallback to image data attribute, then 0
    // Note: We don't check staleness here - we fetch the new timestamp first,
    // then check staleness after we have the actual current timestamp from the API
    
    const imgEl = document.getElementById('webcam-' + camIndex);
    const imgDataTs = imgEl ? parseInt(imgEl.getAttribute('data-ts') || '0', 10) : 0;
    const currentTs = CAM_TS[camIndex] || imgDataTs || 0;

    const protocol = (window.location.protocol === 'https:') ? 'https:' : 'http:';
    const host = window.location.host;
    const mtimeUrl = `${protocol}//${host}/webcam.php?id=${AIRPORT_ID}&cam=${camIndex}&mtime=1&_=${Date.now()}`;
    
    fetch(mtimeUrl, { cache: 'no-store', credentials: 'same-origin' })
        .then(r => {
            if (!r.ok) {
                return Promise.reject(new Error(`HTTP ${r.status}`));
            }
            return r.json();
        })
        .then(json => {
            if (!json) return; // Invalid response
            
            // Parse new timestamp from API response
            // API returns 'timestamp' field (Unix epoch seconds)
            const newTs = parseInt(json.timestamp || json.mtime || '0', 10);
            
            // Check if we have a valid timestamp (even if success is false, we might have a timestamp)
            if (isNaN(newTs) || newTs === 0) {
                // No cache available - don't try to update
                console.log('[Webcam ' + camIndex + '] No image available (no timestamp)');
                return;
            }
            
            // Update CAM_TS with new timestamp for staleness check
            CAM_TS[camIndex] = newTs;
            
            // Check staleness FIRST - even if timestamp unchanged
            if (isWebcamStale(camIndex)) {
                CAM_LAST_FETCH[camIndex] = Date.now();
                if (hasRealWebcamImage(camIndex)) {
                    // Phase 1: Keep image, show stale overlay (dim + message)
                    showStaleWebcamOverlay(camIndex, newTs);
                    console.warn('[Webcam ' + camIndex + '] Stale image - showing overlay');
                } else {
                    // Phase 2: No image yet - try history API for latest frame
                    tryFetchStaleFromHistory(camIndex, newTs, imgEl);
                }
                return;
            }
            // Image is fresh - hide overlay if it was shown
            hideStaleWebcamOverlay(camIndex);
            
            // Only update image if timestamp is newer (strictly greater) OR if force refresh is requested
            // Force refresh is used when returning from background to verify image is displaying correctly
            if (newTs <= currentTs && !forceRefresh) {
                // Timestamp hasn't changed - backend hasn't updated yet, will retry on next interval
                // Still update last fetch time to show interval is working
                CAM_LAST_FETCH[camIndex] = Date.now();
                console.log('[Webcam ' + camIndex + '] No update - timestamp unchanged (' + new Date(newTs * 1000).toLocaleTimeString() + ')');
                return;
            }

            const ready = json.formatReady || {};
            const hasExisting = hasExistingImage(camIndex);
            
            const serverFormats = (json.enabledFormats && Array.isArray(json.enabledFormats)) 
                ? json.enabledFormats 
                : ['jpg'];
            
            const preferredFormat = getPreferredFormat(serverFormats);
            // Get available variant heights from API response or extract from variants
            // Priority: 1) API variantHeights, 2) Extract from variants object, 3) Use cached, 4) Global fallback
            const variantHeights = json.variantHeights && Array.isArray(json.variantHeights) 
                ? json.variantHeights 
                : (json.variants ? Object.keys(json.variants)
                    .filter(v => v !== 'original' && !isNaN(parseInt(v)))
                    .map(v => parseInt(v))
                    .sort((a, b) => b - a) 
                : (CAM_VARIANT_HEIGHTS[camIndex] || [1080, 720, 360])); // Use cached or fallback
            
            // Always update cache with latest variant heights (handles camera upgrades/downgrades)
            // Only updates if we got valid data from API (not fallback)
            if (json.variantHeights || json.variants) {
                CAM_VARIANT_HEIGHTS[camIndex] = variantHeights;
            }
            
            const preferredVariant = getPreferredVariant(null, variantHeights);
            
            // Build image URL with timestamp and variant parameters (immutable cache busting)
            // Format: /webcam.php?id={airport}&cam={index}&ts={timestamp}&fmt={format}&size={height|original}&_cb={random}
            // The ts parameter provides timestamp-based caching, while _cb provides cache-busting
            // for stale-while-revalidate scenarios where browser may serve stale cached content
            const cacheBust = Date.now() + Math.random().toString(36).substring(7);
            const imageUrl = `${protocol}//${host}/webcam.php?id=${AIRPORT_ID}&cam=${camIndex}&ts=${newTs}&fmt=${preferredFormat}&size=${preferredVariant}&_cb=${cacheBust}`;

            // Log successful update
            console.log('[Webcam ' + camIndex + '] Updating - new image at ' + new Date(newTs * 1000).toLocaleTimeString() + ' (format: ' + preferredFormat + ', variant: ' + preferredVariant + ')');
            
            // Request preferred format (explicit fmt= triggers 202 if generating)
            loadWebcamImage(camIndex, imageUrl, preferredFormat, hasExisting, newTs);
        })
        .catch((err) => {
            // Enhanced error logging for diagnosis
            console.error('[Webcam ' + camIndex + '] Refresh failed:', err.name, '-', err.message);
            
            // If this was a force refresh (on visibility change), schedule a retry
            if (forceRefresh) {
                console.log('[Webcam ' + camIndex + '] Scheduling retry after force refresh failure...');
                setTimeout(() => {
                    safeSwapCameraImage(camIndex, true);
                }, 2000); // Retry after 2 seconds
            }
        });
}

// Cleanup on page unload
window.addEventListener('beforeunload', () => {
    // Cancel all format retries
    if (window.formatRetries) {
        for (const camIndex of window.formatRetries.keys()) {
            cancelFormatRetry(camIndex);
        }
    }
    
    // Clear webcam refresh intervals
    if (window.webcamRefreshIntervals) {
        for (const intervalId of window.webcamRefreshIntervals.values()) {
            clearInterval(intervalId);
        }
    }
});

// Airport Navigation Menu Functionality
(function() {
    'use strict';
    
    // Track which mode we're in: 'search' or 'nearby'
    let currentMode = null;
    let selectedIndex = -1;
    let searchTimeout = null;
    
    // Wait for DOM to be ready and AIRPORT_NAV_DATA to be available
    function initAirportNavigation() {
        // Only initialize if airport nav data is available
        if (!window.AIRPORT_NAV_DATA) {
            return;
        }

        const navData = window.AIRPORT_NAV_DATA;
        const searchInput = document.getElementById('airport-search');
        const nearbyBtn = document.getElementById('nearby-airports-btn');
        const airportDropdown = document.getElementById('airport-dropdown');
        
        // In single-airport mode, search and nearby dropdowns don't exist
        if (navData.isSingleAirportMode) {
            // Only hamburger menu functionality needed (handled separately below)
            return;
        }

        if (!searchInput || !nearbyBtn || !airportDropdown) {
            return;
        }
        
        // Format distance based on user's distance unit preference
        function formatDistance(miles) {
            // Defensive check - ensure getDistanceUnit is available
            if (typeof getDistanceUnit !== 'function') {
                // Fallback to miles if getDistanceUnit isn't available yet
                return miles.toFixed(1) + ' mi';
            }
            const unit = getDistanceUnit();
            if (unit === 'm') {
                // Convert miles to kilometers
                const km = miles * 1.609344;
                return km.toFixed(1) + ' km';
            } else {
                return miles.toFixed(1) + ' mi';
            }
        }
        
        // Update distance displays when unit changes
        function updateDistanceDisplays() {
            const distanceElements = document.querySelectorAll('.airport-distance[data-distance-miles]');
            distanceElements.forEach(el => {
                const miles = parseFloat(el.dataset.distanceMiles);
                if (!isNaN(miles)) {
                    el.textContent = formatDistance(miles);
                }
            });
        }
        
        // Navigate to airport subdomain
        function navigateToAirport(airportId) {
            const protocol = window.location.protocol;
            const baseDomain = navData.baseDomain;
            const newUrl = `${protocol}//${airportId.toLowerCase()}.${baseDomain}`;
            window.location.href = newUrl;
        }
        
        // Unified function to populate dropdown with results from any source
        // Accepts an array of airport objects with: id, name, identifier, distance_miles (optional)
        function populateDropdown(items, mode) {
            currentMode = mode;
            airportDropdown.innerHTML = '';
            
            if (items.length === 0) {
                const noResults = document.createElement('div');
                noResults.className = 'nearby-airport-item no-results';
                noResults.textContent = mode === 'search' ? 'No airports found' : 'No airports within 200 miles';
                airportDropdown.appendChild(noResults);
            } else {
                items.forEach((item, index) => {
                const airportItem = document.createElement('a');
                airportItem.href = '#';
                airportItem.className = 'nearby-airport-item';
                airportItem.dataset.airportId = item.id || item.airportId;
                airportItem.dataset.index = index;
                
                const name = document.createElement('span');
                name.className = 'airport-name';
                name.textContent = item.name;
                
                const identifier = document.createElement('span');
                identifier.className = 'airport-identifier';
                identifier.textContent = item.identifier;
                
                airportItem.appendChild(name);
                airportItem.appendChild(identifier);
                
                // Add distance if available (works for both nearby airports and search results)
                if (item.distance_miles !== null && item.distance_miles !== undefined) {
                    const distance = document.createElement('span');
                    distance.className = 'airport-distance';
                    distance.dataset.distanceMiles = item.distance_miles;
                    distance.textContent = formatDistance(item.distance_miles);
                    airportItem.appendChild(distance);
                }
                
                airportItem.addEventListener('click', (e) => {
                    e.preventDefault();
                    const airportId = airportItem.dataset.airportId;
                    if (airportId) {
                        navigateToAirport(airportId);
                    }
                });
                
                airportItem.addEventListener('mouseenter', () => {
                    selectedIndex = index;
                    updateSelection();
                });
                
                    airportDropdown.appendChild(airportItem);
                });
            }
            
            airportDropdown.classList.add('show');
            selectedIndex = -1;
        }
        
        // Prepare data from nearby airports source
        function getNearbyAirportsData() {
            return navData.nearbyAirports.map(airport => ({
                id: airport.id,
                name: airport.name,
                identifier: airport.identifier,
                distance_miles: airport.distance_miles
            }));
        }
        
        // Prepare data from search source
        function getSearchResultsData(query) {
        if (!query || query.length < 2) {
            return [];
        }
        
        const queryLower = query.toLowerCase().trim();
        const results = [];
        
        for (const airport of navData.allAirports) {
            const nameMatch = airport.name.toLowerCase().includes(queryLower);
            const icaoMatch = airport.icao && airport.icao.toLowerCase().includes(queryLower);
            const iataMatch = airport.iata && airport.iata.toLowerCase().includes(queryLower);
            const faaMatch = airport.faa && airport.faa.toLowerCase().includes(queryLower);
            const identifierMatch = airport.identifier.toLowerCase().includes(queryLower);
            
            if (nameMatch || icaoMatch || iataMatch || faaMatch || identifierMatch) {
                results.push({
                    id: airport.id,
                    name: airport.name,
                    identifier: airport.identifier,
                    distance_miles: airport.distance_miles || null,
                    icao: airport.icao || null,
                    iata: airport.iata || null
                });
            }
        }
        
        // Sort: exact matches first, then by distance (if available), then by name
        results.sort((a, b) => {
            const aExact = a.identifier.toLowerCase() === queryLower || 
                          (a.icao && a.icao.toLowerCase() === queryLower) ||
                          (a.iata && a.iata.toLowerCase() === queryLower);
            const bExact = b.identifier.toLowerCase() === queryLower || 
                          (b.icao && b.icao.toLowerCase() === queryLower) ||
                          (b.iata && b.iata.toLowerCase() === queryLower);
            
            if (aExact && !bExact) return -1;
            if (!aExact && bExact) return 1;
            
            // If both have distances, sort by distance
            if (a.distance_miles !== null && a.distance_miles !== undefined &&
                b.distance_miles !== null && b.distance_miles !== undefined) {
                return a.distance_miles - b.distance_miles;
            }
            
            // Otherwise sort by name
            return a.name.localeCompare(b.name);
        });
        
            return results.slice(0, 10);
        }
        
        // Search functionality - uses unified data preparation and display
        function performSearch(query) {
            if (!query || query.length < 2) {
                airportDropdown.classList.remove('show');
                currentMode = null;
                return;
            }
            
            const results = getSearchResultsData(query);
            populateDropdown(results, 'search');
        }
        
        function updateSelection() {
            const items = airportDropdown.querySelectorAll('.nearby-airport-item');
            items.forEach((item, index) => {
                if (index === selectedIndex) {
                    item.style.background = '#3a3a3a';
                } else {
                    item.style.background = '';
                }
            });
        }
        
        // Display nearby airports - uses unified data preparation and display
        function displayNearbyAirports() {
            const nearby = getNearbyAirportsData();
            populateDropdown(nearby, 'nearby');
        }
        
        // Search input event handlers
    searchInput.addEventListener('input', (e) => {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => {
            performSearch(e.target.value);
        }, 200);
    });
    
    searchInput.addEventListener('focus', () => {
        // If there's a search query, show results
        if (searchInput.value.length >= 2) {
            performSearch(searchInput.value);
            
            // Close hamburger menu when search dropdown opens
            if (hamburgerBtn && hamburgerDropdown) {
                hamburgerBtn.classList.remove('active');
                hamburgerDropdown.classList.remove('show');
            }
            
            // Close navigation dropdowns
            if (window.aviationwxNav && window.aviationwxNav.closeAllNavDropdowns) {
                window.aviationwxNav.closeAllNavDropdowns();
            }
        }
    });
    
    searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            const items = airportDropdown.querySelectorAll('.nearby-airport-item');
            if (items.length > 0) {
                selectedIndex = Math.min(selectedIndex + 1, items.length - 1);
                updateSelection();
                items[selectedIndex].scrollIntoView({ block: 'nearest' });
            }
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            const items = airportDropdown.querySelectorAll('.nearby-airport-item');
            if (items.length > 0) {
                selectedIndex = Math.max(selectedIndex - 1, 0);
                updateSelection();
                items[selectedIndex].scrollIntoView({ block: 'nearest' });
            }
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const items = airportDropdown.querySelectorAll('.nearby-airport-item');
            if (selectedIndex >= 0 && selectedIndex < items.length) {
                const airportId = items[selectedIndex].dataset.airportId;
                if (airportId) {
                    navigateToAirport(airportId);
                }
            } else if (items.length === 1) {
                const airportId = items[0].dataset.airportId;
                if (airportId) {
                    navigateToAirport(airportId);
                }
            }
        } else if (e.key === 'Escape') {
            airportDropdown.classList.remove('show');
            searchInput.blur();
        }
    });
    
    // Nearby airports button functionality
    nearbyBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        const isActive = nearbyBtn.classList.contains('active');
        
        if (isActive) {
            nearbyBtn.classList.remove('active');
            airportDropdown.classList.remove('show');
            currentMode = null;
        } else {
            nearbyBtn.classList.add('active');
            displayNearbyAirports();
            // Update distances in case unit changed
            updateDistanceDisplays();
            
            // Close hamburger menu when airport dropdown opens
            if (hamburgerBtn && hamburgerDropdown) {
                hamburgerBtn.classList.remove('active');
                hamburgerDropdown.classList.remove('show');
            }
            
            // Close navigation dropdowns
            if (window.aviationwxNav && window.aviationwxNav.closeAllNavDropdowns) {
                window.aviationwxNav.closeAllNavDropdowns();
            }
        }
    });
    
    // Hamburger menu functionality
    const hamburgerBtn = document.getElementById('nav-hamburger-btn');
    const hamburgerDropdown = document.getElementById('nav-hamburger-dropdown');
    
    if (hamburgerBtn && hamburgerDropdown) {
        hamburgerBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const isActive = hamburgerBtn.classList.contains('active');
            
            if (isActive) {
                hamburgerBtn.classList.remove('active');
                hamburgerDropdown.classList.remove('show');
            } else {
                hamburgerBtn.classList.add('active');
                hamburgerDropdown.classList.add('show');
                
                // Close airport dropdown when hamburger opens
                airportDropdown.classList.remove('show');
                nearbyBtn.classList.remove('active');
                currentMode = null;
                
                // Close navigation dropdowns
                if (window.aviationwxNav && window.aviationwxNav.closeAllNavDropdowns) {
                    window.aviationwxNav.closeAllNavDropdowns();
                }
            }
        });
        
        // Close hamburger dropdown when clicking outside
        document.addEventListener('click', (e) => {
            if (!hamburgerBtn.contains(e.target) && 
                !hamburgerDropdown.contains(e.target)) {
                hamburgerDropdown.classList.remove('show');
                hamburgerBtn.classList.remove('active');
            }
        });
        
        // Close hamburger on ESC key
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && hamburgerDropdown.classList.contains('show')) {
                hamburgerDropdown.classList.remove('show');
                hamburgerBtn.classList.remove('active');
            }
        });
    }
    
    // Close airport dropdown when clicking outside
    document.addEventListener('click', (e) => {
        if (!searchInput.contains(e.target) && 
            !nearbyBtn.contains(e.target) && 
            !airportDropdown.contains(e.target)) {
            airportDropdown.classList.remove('show');
            nearbyBtn.classList.remove('active');
            currentMode = null;
        }
    });
    
    // Update distances on page load
    updateDistanceDisplays();
    
    // Listen for distance unit changes (if the toggle exists)
    const distanceUnitToggle = document.getElementById('distance-unit-toggle');
    if (distanceUnitToggle) {
        // Use MutationObserver to detect when the toggle updates the display
        const observer = new MutationObserver(() => {
            updateDistanceDisplays();
        });
        
        const distanceUnitDisplay = document.getElementById('distance-unit-display');
        if (distanceUnitDisplay) {
            observer.observe(distanceUnitDisplay, { childList: true, characterData: true });
        }
        
        // Also listen for click events on the toggle
        distanceUnitToggle.addEventListener('click', () => {
            // Small delay to allow the unit to update
            setTimeout(updateDistanceDisplays, 100);
        });
    }
    }
    
    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAirportNavigation);
    } else {
        // DOM is already ready
        initAirportNavigation();
    }
})();
