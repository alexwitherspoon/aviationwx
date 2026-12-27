# Federation Architecture - Design Document

## Overview

Enable single-airport installations of AviationWX to become **federated data sources** for the main AviationWX.org platform. This creates a decentralized network where airport operators maintain full control over their infrastructure while optionally participating in the larger network.

## Vision

**Decentralized Aviation Weather Network:**
- Airport operators self-host their own AviationWX installation
- Full control over cameras, weather stations, and data
- Expose data via standard AviationWX public API
- Main platform can optionally fetch from federated sources
- Creates resilient, distributed architecture

## Upstream Data Partners

AviationWX publishes data to official aviation weather networks:

### FAA Weather Camera Program (WCPO)

AviationWX participates in the **FAA Weather Camera Program**, publishing webcam imagery to the FAA's official aviation weather camera network. This provides:

- **Wider Reach**: Camera images available through FAA weather resources
- **Official Integration**: Contributing to FAA safety infrastructure
- **Standardized Output**: API provides FAA-compliant image format via `?profile=faa` parameter
- **Automatic Compliance**: Images are cropped, formatted, and timestamped per FAA requirements

**Technical Details:**
- Images served at 4:3 aspect ratio (1280x960 or 640x480)
- Configurable crop margins to exclude camera OSD timestamps
- EXIF metadata includes UTC timestamps (GPS fields) and local time (DateTimeOriginal)
- Attribution metadata preserved for data provenance

See [Configuration Guide](CONFIGURATION.md#faa-profile-crop-margins) for FAA profile setup.

## Architecture

### Data Flow

```
┌─────────────────────────────────────────────────────────────┐
│ Local Airport Installation (weather.k0s9.org)              │
│                                                             │
│  ┌─────────────┐    ┌──────────────┐   ┌───────────────┐  │
│  │  Cameras    │───▶│  Processing  │──▶│  Public API   │  │
│  │  Weather    │    │  Pipeline    │   │  /api/v1/...  │  │
│  │  Stations   │    └──────────────┘   └───────┬───────┘  │
│  └─────────────┘                               │          │
└─────────────────────────────────────────────────┼──────────┘
                                                  │
                        HTTPS + API Key           │
                                                  │
┌─────────────────────────────────────────────────┼──────────┐
│ AviationWX.org Main Platform                    ▼          │
│                                                             │
│  ┌──────────────────────────────────────────────────────┐  │
│  │ Weather Source: aviationwx_api                      │  │
│  │ - Fetches from federated instance                   │  │
│  │ - Treats like any other weather source              │  │
│  │ - Falls back on failure                             │  │
│  └──────────────────────────────────────────────────────┘  │
│                                                             │
│  ┌──────────────────────────────────────────────────────┐  │
│  │ Unified Dashboard                                    │  │
│  │ - Shows all airports (local + federated)            │  │
│  │ - Consistent UI                                      │  │
│  └──────────────────────────────────────────────────────┘  │
└─────────────────────────────────────────────────────────────┘
```

## Implementation

### 1. Weather Source Adapter

**File:** `lib/weather/adapter/aviationwx-api-v1.php`

`AviationWXAPIAdapter` builds the request URL for a peer instance's weather
endpoint and parses the peer's public API JSON into a `WeatherSnapshot`.
`UnifiedFetcher` performs the HTTP request, applies the circuit breaker, and
handles retries and fallback. The adapter itself never fetches.

**Route contract.** The peer serves weather at
`GET /api/v1/airports/{id}/weather` (see `api/v1/router.php`). The adapter
joins `base_url` with that path and validates that `airport_id` matches the
route's charset, `[a-zA-Z0-9-]+`. A config with a missing or malformed
`airport_id` fails closed instead of producing a URL that matches no route on
the peer.

**Response contract.** The peer responds with a
`{"success": true, "meta": {...}, "weather": {...}}` envelope. Units follow
the public API weather contract: temperature Celsius, wind knots, pressure
inHg, visibility statute miles, ceiling feet AGL, precipitation inches. Wind
direction is true north. The adapter never throws. `UnifiedFetcher` has no
try/catch around parsing, so a malformed peer payload must come back as a
rejected snapshot instead of an exception. A payload with no temperature and
no wind is rejected rather than reported as a healthy source.

**Staleness.** The peer's `observation_time` is required and must parse. Data
older than ten minutes is rejected instead of served as fresh federated data.

**Source configuration.**

```json
{
  "type": "aviationwx_api",
  "base_url": "https://weather.myairport.com",
  "airport_id": "KSPB"
}
```

`airport_id` is the peer's airport identifier, the same one used in that
instance's public API URLs. Case is not significant; the peer normalizes it
when it looks the airport up. The weather endpoint is served on the anonymous
tier, so no `api_key` is required to federate weather.

### 2. Webcam Fetcher Integration

**File:** `lib/webcam-acquisition.php` (`PullAcquisitionStrategy::acquireFederated`)

The federated webcam fetcher pulls the current frame from a peer instance's
public API and feeds it through the same validation and EXIF pipeline as a
local camera. A federated camera is declared with `type: aviationwx_api` and
a `base_url`; the fetcher builds the request from `base_url`, the airport
identifier, and the camera index.

**Route contract.** The peer serves the current frame at
`GET /api/v1/airports/{id}/webcams/{cam}/image` (see `api/v1/router.php`).
The fetcher joins `base_url` with that path, trimming any trailing slash. A
missing `base_url` fails closed as `missing_base_url` instead of building a
URL that matches no route on the peer. The airport identifier is the local
airport's own key: federation assumes the peer hosts the same airport ID.

**Camera index.** The unified webcam worker walks the airport's `webcams`
list and passes each entry's array position as the camera index, so the index
is implicit: the first entry is camera 0, the second is camera 1. The camera
index is not a config field; an entry that carries `camera_index` fails
validation as an unknown field.

**Request contract.** The fetcher sends `Accept: image/jpeg`. A configured
`api_key` is sent as `X-API-Key` and moves the request to the peer's partner
rate-limit tier; without it, the route is served on the anonymous tier. The
configured `timeout_seconds` (integer 1-300, default 15) bounds the request.

**Conditional fetch.** The fetcher caches the peer's ETag and content
checksum. It sends `If-None-Match` with the cached ETag, and on 304 the
cached frame stands with no download. On 200, it compares the SHA-256
checksum against the cached copy; unchanged bytes skip processing, and the
response ETag is persisted so future requests can use 304.

**Capture time.** The source is a healthy AviationWX instance that ships a
complete EXIF payload: the UTC GPS time and the local `DateTimeOriginal`.
The fetcher adopts the GPS UTC time as the capture time. A missing,
unreasonable, or partial timestamp payload fails closed rather than falling
back to the fetch time, and the staged file is deleted so a partial or stale
payload is never served as fresh data. A frame that fails validation is never
promoted; the last known-good frame stands until it passes the stale
threshold.

**Failure handling.** HTTP errors and validation failures are recorded
against the camera's circuit breaker, and an open breaker skips the fetch.
A 304 or an unchanged checksum counts as success, so a quiet peer never
trips the breaker.

**Source configuration.**

```json
{
  "name": "Runway 26",
  "type": "aviationwx_api",
  "base_url": "https://weather.k0s9.org",
  "api_key": "ak_live_federated_k0s9_12345"
}
```

### 3. Configuration Examples

#### On Main Platform (aviationwx.org)

```json
{
  "airports": {
    "k0s9": {
      "name": "Jefferson County International",
      "enabled": true,
      "federated": true,
      "federated_source": "https://weather.k0s9.org",
      
      "weather_sources": [
        {
          "type": "aviationwx_api",
          "base_url": "https://weather.k0s9.org",
          "airport_id": "K0S9"
        },
        {
          "type": "metar",
          "station_id": "K0S9",
          "backup": true
        }
      ],
      
      "webcams": [
        {
          "name": "Runway 26",
          "type": "aviationwx_api",
          "base_url": "https://weather.k0s9.org",
          "api_key": "ak_live_federated_k0s9_12345"
        },
        {
          "name": "Runway 08",
          "type": "aviationwx_api",
          "base_url": "https://weather.k0s9.org",
          "api_key": "ak_live_federated_k0s9_12345"
        }
      ]
    }
  }
}
```

#### On Local Install (weather.k0s9.org)

```json
{
  "config": {
    "base_domain": "weather.k0s9.org",
    
    "public_api": {
      "enabled": true,
      "version": "1",
      "rate_limits": {
        "partner": {
          "requests_per_minute": 500,
          "requests_per_hour": 5000,
          "requests_per_day": 50000
        }
      },
      "partner_keys": {
        "ak_live_federated_k0s9_12345": {
          "name": "AviationWX.org Main Platform",
          "contact": "federated@aviationwx.org",
          "enabled": true,
          "tier": "partner",
          "created": "2026-01-09",
          "notes": "Federated data sharing with main platform"
        }
      }
    }
  },
  
  "airports": {
    "k0s9": {
      "name": "Jefferson County International",
      "enabled": true,
      
      "weather_sources": [
        {
          "type": "tempest",
          "station_id": "149918",
          "api_key": "local_tempest_api_key"
        }
      ],
      
      "webcams": [
        {
          "name": "Runway 26",
          "url": "rtsp://camera1.local:554/stream",
          "type": "rtsp"
        },
        {
          "name": "Runway 08",
          "url": "rtsp://camera2.local:554/stream",
          "type": "rtsp"
        }
      ]
    }
  }
}
```

## Benefits

### For Airport Operators
- ✅ **Full Control:** Own infrastructure, cameras, data
- ✅ **No Vendor Lock-In:** Can leave network anytime
- ✅ **Local Processing:** Data processed on-site (privacy, performance)
- ✅ **Optional Participation:** Choose to federate or stay standalone
- ✅ **Recognition:** Airport listed on main platform
- ✅ **Fallback:** If main platform is down, local site still works

### For AviationWX.org Platform
- ✅ **Scalability:** Expand coverage without infrastructure costs
- ✅ **Resilience:** Distributed architecture (no single point of failure)
- ✅ **Community Growth:** Empower airport operators
- ✅ **Graceful Degradation:** Falls back if federated source offline
- ✅ **Lower Bandwidth:** Only fetch API responses, not raw streams

### For Pilots/Users
- ✅ **More Coverage:** Access to more airports
- ✅ **Consistent Interface:** All via aviationwx.org
- ✅ **Direct Access:** Can also bookmark individual airport sites
- ✅ **Reliability:** Multiple data sources

## Security

### Authentication
- Partner API keys for federated sources
- Rate limiting per key (high limits for federation)
- Keys stored securely in config (not in repo)
- Keys can be revoked by either party

### Data Validation
- Validate airport ID matches
- Reject stale weather data (> 10 minutes old)
- Sanity checks on weather values
- Circuit breaker for failing sources

### Privacy
- Local installs control what data to expose
- Can restrict API access to specific IPs
- HTTPS required for federation
- No raw camera streams sent (only processed images)

### Failure Handling
- Circuit breaker prevents cascading failures
- Automatic fallback to backup sources
- Never silently fail (safety-critical)
- Log all federation issues

## Future Enhancements

### Phase 1 (Current): Basic Federation
- Manual configuration of federated sources
- One-way data flow (local → main)
- Partner API keys

### Phase 2: Auto-Discovery
- DNS TXT records for federation metadata
- Example: `_aviationwx.k0s9.org TXT "api=https://weather.k0s9.org,version=1"`
- Automatic detection of federated instances
- Self-registration workflow

### Phase 3: Health Monitoring
- Periodic health checks of federated sources
- Auto-disable if consistently down
- Email notifications to airport operators
- Status dashboard for federated sources

### Phase 4: Bidirectional Federation
- Large installs can federate with each other
- Create mesh network of weather data
- Distributed load balancing
- Geographic redundancy

### Phase 5: Contributor Dashboard
- Public recognition page on main site
- Show federated contributors
- Credit airport operators/sponsors
- Statistics (uptime, requests served)

## Testing Strategy

### Local Testing
1. Set up two local instances (port 8080 and 8081)
2. Configure port 8081 as federated source for 8080
3. Test weather fetching
4. Test webcam fetching
5. Test circuit breaker behavior

### Integration Tests
- Mock federated API responses
- Test timeout handling
- Test HTTP error codes
- Test invalid JSON
- Test stale data rejection

### Production Rollout
1. Start with one pilot airport (volunteer)
2. Monitor for 1 week
3. Fix any issues discovered
4. Expand to 2-3 more airports
5. Document best practices
6. Open to community

## Documentation Needs

### For Airport Operators
- `guides/14-self-hosting-and-federation.md` - Self-hosting, optional federation with the main network, and operational expectations
- `docs/CONFIGURATION.md` - Global config and per-airport `airports.json` (domains, weather sources, keys)
- `docs/DEPLOYMENT.md` - Production deployment, networking, and host setup
- API key generation process
- Security best practices
- Troubleshooting guide

### For Platform Maintainers
- `docs/FEDERATION_ARCHITECTURE.md` - This document
- How to add federated airports
- Monitoring and maintenance
- Circuit breaker tuning

### For Users
- Federated airports marked on map
- Link to local airport site
- Explain distributed nature

## Rollout Plan

Rollout status and gaps are tracked in GitHub issues and pull requests, not
here. The intended rollout approach:

### Pilot Program
- Find a volunteer airport operator
- Set up the first federated airport
- Monitor for issues
- Refine based on feedback

### Community Launch
- Announce the federation capability
- Create an onboarding workflow
- Build a contributor dashboard
- Marketing and outreach

## Success Metrics

- Number of federated airports
- Uptime of federated sources
- API response times
- Circuit breaker activations
- User feedback
- Community growth

## Conclusion

Federation transforms AviationWX from a centralized platform into a **decentralized network**. This empowers airport operators while expanding coverage for pilots. The architecture is secure and scales naturally with community growth.
