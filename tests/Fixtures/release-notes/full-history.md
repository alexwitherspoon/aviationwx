## What's Changed
* Refactor: Add partnerships section with dedicated configuration by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/28
* Webcam Format Generation with HTTP 202 and Load Distribution by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/29
* feat: height-based variant system with original image preservation by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/30
* Refactor: Unified webcam worker + metrics fixes + UX improvements by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/31
* Observability & Metrics: Sentry Integration, Bug Fixes, and Comprehensive Test Coverage by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/42
* Observability and ops improvements by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/46
* Session work: AWOSnet, Sentry threshold, webcam metrics fixes by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/50
* Add HTTP conditional + checksum for pull webcam sources by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/51
* SunCalculator: NOAA-aligned sunrise/sunset, night mode uses civil twilight by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/55
* API consistency: explicit wind direction, last_hour_wind, runway_heading_reference by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/57
* Airport map clustering + MetricsCleanupTest fix by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/58
* Fix corrupt bottom detection for JPEG uploads with compression artifacts by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/59
* feat(config): centralize TCP ports in config.network_ports by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/60
* fix(ftps-nat): append *nat table when UFW before.rules is filter-only by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/61
* chore(vsftpd): longer timeouts for slow FTPS uploads by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/62
* Webcam history player: cache safety, scroll lock module, mobile viewport hardening by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/63
* METAR completeness: conservative visibility, ceiling, and flight category by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/64
* fix(status): webcam health uses last completed frame (matches API) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/65
* Add PWA Add to Home Screen help (map section + dashboard nav) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/66
* Status stability: health worker, routing, cache fixes; webcam/status UX by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/67
* fix: validate push_config.max_file_size_mb in validateAirportsJsonStructure by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/68
* tests: cover config.cache_file_max_size_mb via fixture and unit tests by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/69
* tests: omit redundant push_config.max_file_size_mb in ConfigValidationTest by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/70
* Merge cache max follow-ups and stacked PRs (#68–#70) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/71
* Metrics aggregates, cache dirs, flush diagnostics, and ops documentation by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/72
* Station power: Victron VRM integration and dashboard by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/73
* Canonical Public API v1 base URL, nginx 301 redirects, optional config override by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/74
* fix(weather): Tempest ST device fallback when federated station obs are empty or sensor-less by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/75
* Fix station power battery meter styling in night vision mode by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/76
* Reorder large-screen weather tile layout by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/77
* fix(notam): polygon TFR relevance with point-in-polygon and closed-ring checks by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/78
* Remove AOPA from airport dashboards and public API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/79
* Public API: rename airport detail links to custom_links by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/80
* Airport country resolution: effective ISO, geometry aggregate, scheduler by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/81
* Unify airports.json resolution and add country resolution status health by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/82
* fix: partner logo cache path collision and regression tests by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/83
* Rename status health label to Airport Location Service by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/84
* Fix embed host Public API v1 CORS, add production probes and CD nginx gates by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/85
* Metrics spill pipeline, split health endpoints, integration test hardening by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/86
* Push FTP/SFTP upload inbox debris cleanup (config allowlist, hourly cron) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/87
* Skip weather and webcam workers when not configured by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/88
* feat: Push FTP/SFTP inbox debris default retention 3 hours (configurable) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/89
* Status metrics bundle: hourly profile, local calendar views, centered header layout by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/90
* Status page: simplify airport view counts (drop UTC /d, local day as /d) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/91
* feat(public-api): density and pressure altitude on weather history by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/93
* Batch: upstream probes, CI workflows, RainViewer tiles, worker and weather fixes by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/92
* Public API: GET /v1/operations scheduler snapshot by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/94
* Add guide 15: weather sensor standards and maintenance by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/95
* Production health check: pacing, random samples, JSON validation by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/96
* NOTAM schedule, TFR directory map layer, and map-only notam-map API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/97
* Airports map: TFR details in popup only (no hover tooltip) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/98
* NOTAM TFR: match circle and legacy disks to published radius only by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/99
* Harden scheduler daemon lock and cron watchdog by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/100
* feat(metar): AWC bulk METAR cache ingest and read path by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/101
* feat(upstream): per-credential rate limiting (Phase 2) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/102
* feat(weather): global circuit breaker on 429/503 (Phase 3) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/103
* feat(weather): Retry-After and X-RateLimit-Reset backoff (Phase 4) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/104
* feat(nws): cache api.weather.gov /points metadata (Phase 5) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/105
* Upstream hygiene and observability (Phases 6-7) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/106
* docs(guides): recommend TempestOne commercial hardware by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/107
* Add FTPS/SFTP upload health probes and service watchdog by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/108
* Omit slug identifiers from custom airport display by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/110
* Add contributions.enabled master feature gate by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/109
* Fix DOM runway closure NOTAMs dropped by filter and dedup by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/112
* Preserve NOTAM cache on failed fetch and harden serve path by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/113
* Tune geospatial NOTAM fetch for TFR workload by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/114
* Chunk 5: Exchange spool writers (OSS) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/111
* fix(metrics): flush partial spill merge when per-run budget is hit by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/115
* feat(metrics): per-worker JSONL spill batching for scale by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/116
* Remove legacy per-request JSON spill shard merge path by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/117
* Fix NOTAM banner clipping effective dates on mobile by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/118
* Reduce upstream 429s and improve ops visibility for weather and NOTAM by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/119
* fix(notam): NMS empty payloads, global 429 backoff, and rate margin by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/120
* Remove dead third-party preconnects and expired kspb cleanup from dashboard by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/121
* Make dashboard CSS and JS cacheable static assets by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/122
* Lint inline PHP-page JavaScript in full by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/123
* Replace the force_cleanup kill switch with working version pickup by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/124
* Remove the inert service worker by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/125
* Add shared-cache headers to NOTAM and station power APIs by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/127
* Keep the airports directory map fresh by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/128
* Bucket rate limits by CF-Connecting-IP first by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/129
* Contrast-aware partner logo tiles from server luminance by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/130
* Skip contrast tiles for partner logos with opaque backgrounds by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/131
* Add webcam approximate_heading to config and Public API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/132
* Remove airport configuration generator page by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/133
* Fix optional webcam history fields on Public API list items by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/134
* Fix upload health probe provisioning after container restart by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/135
* NOTAM banner headlines with dedup and selection by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/136
* Prioritize active TFRs on airports directory map by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/137
* Harden NOTAM map layer cache for deploy safety and maintainability by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/138
* NOTAM map layer: combine deploy SHA and logic version in build token by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/145
* NOTAM map layer: use revalidateNotamStatus in geometry build path by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/146
* NOTAM map layer: rebuild when aggregate missing drawable source geometry by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/147
* NOTAM map layer: deduplicate locked and blocking flock rebuild paths by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/148
* NOTAM map layer: extract cache orchestration to map-layer-cache.php by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/149
* NOTAM map layer: add flock waiter and cold-start unit tests by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/150
* Remove service worker transition code after fleet migration by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/151
* WMM phase 1: vendored coefficients, calculator, and golden tests by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/156
* WMM phase 2: wire magnetic declination cascade to offline WMM by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/157
* WMM phase 3: remove geomag API and document manual overrides by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/158
* WMM phase 4: NOAA coefficient verify CI and maintainer update script by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/159
* Extract shared wind-visual.js compass module and wire embeds by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/161
* Render the dashboard wind compass via the shared wind-visual.js module by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/162
* Wind-forward embed card layout by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/163
* Extract shared wind section for full-* embeds by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/164
* Card conditions: availability-priority + grouped display by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/165
* Redesign full-* wind section for dashboard parity by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/166
* Document airport-website embed pattern in EMBED.md by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/171
* Extract shared embed/dashboard design tokens into one stylesheet by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/172
* Remove orphaned card CSS replaced by the wind-forward structure by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/173
* Give the full-* embed compass a larger, size-aware share by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/174
* Publish live SFTP SSH host key roster over HTTPS by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/175
* Fail closed: supplemental remote METAR must not mask on-field outage by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/179
* Fail closed: hide all supplemental remote weather during on-field outage by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/182
* Anchor Last updated to on-field sensors during supplemental outage by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/184
* Hide supplemental METAR source attribution during on-field outage by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/186
* Unify outage display sync for banner and supplemental fail-closed hide by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/188
* Embed supplemental outage config from AggregationPolicy by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/190
* Fail-closed airportIsMetarOnly for malformed weather source types by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/191
* Add ops.aviationwx.org nginx vhost (proxy to :8091) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/178
* Add DyaconLive weather source adapter by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/192
* Fix calculated dewpoint obs time for fail-closed display by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/193
* Treat DyaconLive zero gust as calm, not missing by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/194
* Derive DyaconLive today's peak gust from wind_gust series by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/195
* Density altitude performance attention indicator by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/197
* Non-US DA performance: OurAirports runway fallback and honest fallback UI by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/211
* Lock DA performance reference scenarios in CI by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/212
* DA performance: operational departure end selection by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/214
* Pilot guide: density altitude performance cue in guide 13 by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/216
* Playwright tests for DA performance tier display by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/215
* Map OurAirports ident for private-strip DA runway joins by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/218
* NASR cross-check warnings for airports.json elevation and magnetic declination by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/219
* Extend runway_length_ft override with optional runway_ends for DA performance by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/220
* Score DA performance across comparable runways by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/221
* Document reference-data classification and observability ontology by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/224
* Document OurAirports fallback data in airport guides by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/222
* Reference data observability: ingest, health, status UI, operations API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/229
* NASR ingest hardening: reject empty zip downloads by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/233
* Reference data: show all precedence sources per consumer by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/234
* Fix runways merge worker self-skip after lock acquire by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/235
* Close out NASR dynamic frequencies (#199) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/236
* Fix site nav overflow at mid-width viewports by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/238
* Display runway facts and per-end wind on airport dashboard by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/239
* Fix NASR APT_RMK ingest and calm wind remark parsing by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/240
* Fix runway per-end wind arrows (aircraft-relative display) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/241
* Fix taxiway NOTAMs falsely marking adjacent runways closed by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/242
* fix: hide per-end wind on helipad runway cards by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/243
* Recover TFR map geometry via NMS side-channel by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/251
* Align Runways section layout and night-mode wind styling by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/252
* Align embed wind compass visuals with dashboard by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/253
* Fix runway merge OOM with streamed cache writes by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/254
* Fix upload health probes for loopback FTPS and stuck SFTP files by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/255
* Stop FTPS probe WARN spam from curl false-fail on DELE by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/256
* Deploy worker drain with registry-gated scheduler and metrics workers by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/257
* Run deploy drain via web container (no host PHP) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/258
* Persist deploy GIT_SHA for CLI/cron getGitSha() fallback by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/259
* Fix deploy stdin drain bug and repair NOTAM map build tokens by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/260
* Replace vsftpd with ProFTPD for push camera uploads by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/261
* Fix deploy SSH heredoc truncation that skipped container rebuild by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/262
* Fix upload health probes broken after ProFTPD migration by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/263
* Align upload firewall and validation with production ProFTPD config by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/264
* Add FAA TFR WFS adapter and multi-source airspace merge by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/265
* Extract UnifiedNotamFetcher and NotamSourceAdapter platform by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/266
* Add NMS FDC airspace bulk ingest for US map completeness by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/267
* Add international airspace adapter plugin scaffolding by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/268
* Wire banner and runway consumers to unified airspace store by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/269
* Tolerate missing airport address on directory cards by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/272
* Fix undefined $sftpRunning in FTP/SFTP status message by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/273
* Map-ready TFR display projection (shared vertical unions) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/271
* Fix NASR cold-start discovery and pace FAA/NFDC HTTP by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/276
* Support optional WeatherLink v1 password for legacy stations by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/278
* Bridge push API: raw weather ingest and Davis Live adapter by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/277
* Treat bridge host maintenance as degraded in airport rollup by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/280
* Stabilize flaky NASR HTTP throttle PHPUnit assertion by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/282
* Fix webcam false rejects: consume inbox files and remove Laplacian hard-fail by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/283
* NASR missing-cache fast retry and hourly OurAirports bulk gate by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/284
* Airport reference data ProcessPools (supersedes #285) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/286
* Reject truncated webcam uploads (JPEG/PNG/WebP completeness + pad checks) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/287
* Accept diagnostic bridge weather POSTs without publishing them by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/288
* Add Public API operator filter for weathercams and weather sources by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/290
* Add Public API capability filters and weathercam catalog by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/294
* Serve webcam originals in native formats by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/292
* Harden Public API webcam query and streaming contracts by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/295
* Exclude maintenance sites from the weathercam bulk catalog by default by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/300
* Normalize isolated test cache permissions after test-up by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/304
* Let the web server write on-demand transform caches in the isolated suite by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/306
* Isolate CachedDataLoaderTest from shared APCu state by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/302
* Make FTP isolation probe test robust to runtime tooling by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/303
* Add bulk weathercam healthcheck to the status page by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/305
* Reinstate stale webcam metadata and stale image headers by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/301
* Resolve the global fail-closed threshold through the shared helper by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/310
* Throttle the stale webcam warning log per camera by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/313
* Use webcamRefreshInterval() in sendImageResponse() by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/312
* Read global stale error/warning thresholds from the nested config block by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/314
* Drop dead camera-level stale error/warning reads by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/318
* Summarize weathercams in one walk for the airports list by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/315
* Remove the embed-wind-compass.js compatibility shim by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/316
* Add opt-in NASR schema drift probes by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/319
* Widen the fail-closed boundary margin in FailClosedStalenessTest by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/320
* Rebase scenario86 closure window onto now in its filter test by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/324
* List only webcam variants that exist on disk by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/321
* Crown only manifest-complete frames as current in the fallback by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/322
* Return 400 for requested webcam sizes that were never generated by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/325
* feat: Copilot code-review agent skill by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/341
* fix: strip credentials from airport page AIRPORT_DATA and airports directory JS by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/340
* fix: prevent SSRF in partner logo downloader by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/342
* fix: remove .env from version control by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/343
* fix: remove admin endpoints to eliminate exposed /clear-cache.php by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/347
* fix: trust real client IP from Cloudflare via nginx set_real_ip_from by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/346
* fix: resolve request protocol behind nginx proxy by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/348
* fix: keep crawlers off internal API and JS asset URLs by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/352
* fix: canonicalize airport URLs to the primary identifier by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/349
* fix: canonicalize guide URLs to a single extensionless form by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/350
* fix: let guide layout shrink on narrow viewports by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/351
* ci: migrate to ubuntu-26.04 and pin workflow dependencies by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/357
* feat: refresh branding with higher-quality logo and icon assets by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/361
* ci: upgrade remaining GitHub Actions to latest majors by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/362
* docs: correct Reolink FTP menu paths and add Overwrite guidance (#363) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/365
* docs: add technical documentation footers to guides, fix broken docs links (#364) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/366
* chore: canonicalize secrets repo name to aviationwx-secrets by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/367
* chore(docs): point bridge links at aviationwx-bridge repo by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/368
* Support WiFiLogger direct upload for Davis stations by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/371
* fix: normalize VRM overallstats energy totals to Wh (#335) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/372
* test: fix ProftpdConfigTest self-include during syntax check (#336) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/373
* chore: drop redundant proftpd mod_ifsession LoadModule by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/374
* feat(seo): server-render airport identity and search-intent title (#327, #328, #329) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/375
* feat(seo): use raster brand logo as the default social-card image by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/376
* feat(seo): add Google Image sitemap entries for airport webcams (#333) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/378
* Fix deploy compose --pull flag by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/380
* Pin PHP base image to 8.4.27 (CVE-2026-109618, CVE-2026-109619) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/379
* Expose webcam capture timestamp (captured_at) in the Public API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/382
* Rewrite GitHub Actions setup guide to drop Bluehost/FTP references by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/383
* Publish llms.txt pointing at the vetted API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/384
* Gate the upload cluster on push-camera presence by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/392
* Round out llms.txt to cover airports, webcams, and the install guides by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/385
* Accept K-prefixed digit idents as NWS airport stations by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/394
* Document API endpoint parameters and endpoint purpose by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/395
* Align API reference with the spec and add explicit airport selection to the bulk endpoints by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/396
* fix(notam): anchor runway-closure test window to now by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/399
* Map card: render a daily region-zoomed social card by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/397
* Add CodeRabbit review configuration by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/403
* fix(ci): run native-HTTP integration tests inside the container by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/400
* Expose country and region on airport summaries by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/402
* fix(webcam): accept black frames at night by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/404
* Discover: autonomous booth tour of healthy airport dashboards by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/411
* Pin APCu so a new release cannot break the image build by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/412
* Distinguish a failed GPS read from an absent field by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/414
* Stabilize the webcam integration suite and unit-test the cache boundary by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/415
* fix(runway): resolve cardinal runway ends to heading and compass segment by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/416
* Always rebuild the image on deploy so app code actually ships by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/417
* Restore subdomain routing and make discover reachable by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/418
* fix(runway): handle coordinate-less runways with heading data by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/420
* Fix runway compass centering and missing display-only runways by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/421
* Fix tri-state EXIF read for transient failures by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/422
* fix(test): stabilize test-up readiness before PHPUnit by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/423
* fix(exif): remove all test-mode waivers and convert skip guards to assertions by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/424
* feat(discover): add the discover demo kiosk by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/425
* fix(runway): restore invisible runways and draw curved centerlines by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/426
* fix(webcam): stop the scheduler refreshing webcams under integration tests by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/427
* fix(webcam): require the genuine DateTimeOriginal tag in EXIF completeness by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/428
* fix(webcam): stamp the pull fetch time into embedded EXIF so times agree by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/429
* fix(webcam): align cleanup-cache push detection with isPushCameraConfig by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/430
* Replace ExifTool in the webcam EXIF path with an in-process PHP module by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/432
* Wire PHP ini overrides from the project .env through compose to the entrypoint by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/435
* Add MADIS HFMETAR as a weather source for co-located ASOS airports by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/434
* Reduce redundant MADIS fetches and bound the HTTP fallback by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/436
* Merge WiFiLogger upload guide into weather station config by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/437
* Rewrite guide 10 to match what the Bridge actually is by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/441
* Guide 09: add Bridge as a first-class Davis connectivity path by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/442
* feat(runway): render water runways on the wind compass by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/446
* fix(notam): serve no-data quietly when no cache file exists by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/450
* test(weather): make daily extremes fixtures wall-clock independent by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/451
* fix(nasr): stamp configured slice with the cycle it was actually read from by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/452
* Count signal-killed pool workers as canceled, not failed by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/453
* Runway list and wind diagram read one fused per-airport inventory by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/447
* fix(runway-fusion): isolate per-airport build failures in the worker by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/469
* fix(status): match runway fusion health to the read-path digest check by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/471
* deps: track the root composer.lock and package-lock.json by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/472
* feat(weather): cache-backed tempest_udp adapter (bridge #172) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/443
* feat(weather): cache-backed davis_weatherlink_ip adapter (bridge #175) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/444
* feat(weather): cache-backed mqtt adapter with canonical schema (bridge #154) by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/445
* Count listed airports in public stats by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/474
* ambient: classify the sensor and logger halves of a station by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/456
* tempest: classify the sensor and logger halves of a station by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/457
* weatherlink-v2: classify the sensor and logger halves of a station by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/458
* weather: surface per-source sensor/logger health on the status page by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/459
* Gate the subdomain webcam endpoints; embeds and SEO images use the Public API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/475
* fix(deploy): close stdin on heredoc-fed steps so health checks actually run by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/477
* fix(deploy): protect the rollback image from cleanup pruning by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/487
* fix(deploy): bound the three bare curl probes with --max-time by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/481
* fix(weatherlink): convert v2 readings through lib/units.php by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/482
* docs(runway-fusion): complete the docblocks #464 listed by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/484
* test(runway-fusion): cover the three untested safety paths by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/486
* fix(deploy): escape the disk-usage heredoc and keep cleanup best-effort by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/483
* Redact NOTAM staging credentials from airports.json.example by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/491
* Remove the deploy dedup skips that silently drop real deploys by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/492
* Gate rollback on run ownership via a run_id marker in rollback state by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/493
* Make the self-host entry point work on a fresh clone by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/494
* Fail loudly on unresolvable config and sync cron at boot by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/495
* Harden the self-host config tooling and fix the docs drift by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/496
* Remove aviationwx-secrets repo pattern from docs and config resolver by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/498
* Add the self-host nginx template and front-proxy stack by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/499
* Publish GHCR images on every push to main by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/501
* Cut a weekly CalVer release off main by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/503
* Move the weekly CalVer release to Tuesday 9am PST by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/504
* Turn off the QA-triggered production auto-deploy by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/505
* Move the weekly CalVer release to Monday 12:30 PM PST by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/506
* Create the GitHub Release through the API by @alexwitherspoon in https://github.com/alexwitherspoon/aviationwx/pull/507


**Full Changelog**: https://github.com/alexwitherspoon/aviationwx/commits/v2026.12.18-6078599
