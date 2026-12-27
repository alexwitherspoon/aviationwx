# 09 - Weather Station Configuration

## Goal
Set up a weather station so it provides **useful, trustworthy local observations** that can complement official sources.
This guide focuses on practical configuration and sanity checks, not vendor marketing.

For how **official** automated weather programs (AWOS / ASOS) compare with common volunteer hardware, standards, and maintenance concepts, see [15 - Weather sensor standards & maintenance](15-weather-sensor-standards-and-maintenance.md).

This guide assumes you have already decided:
- where the station will be mounted (Guides 02-03)
- how it will be powered and connected (Guides 05-06)

## What "good weather data" means (plain language)
A good install produces readings that are:
- **representative** of conditions at the airport (not a sheltered corner)
- **consistent** over time (no wild spikes from poor placement)
- **interpretable** by pilots (wind/temperature/pressure trends make sense)

You don't need perfection. You need "trustworthy enough" to support better decisions.

## The most important rule: wind exposure
**Wind sampling matters.** Whenever possible, mount the wind sensor with **unobstructed exposure**, ideally **at the top of an approved pole, building, or structure**.

Avoid:
- sheltered courtyards and behind-hangar corners
- rooftop turbulence zones and heat sources
- places where trees, buildings, or terrain block a large portion of the wind

If you can't get good wind exposure, it is usually better to:
- change location, or
- treat the wind reading as "low confidence" and emphasize other fields (temperature/pressure/rain), or
- use an official airport wind source if one exists nearby.

## Quick pick-your-path
- If you're installing **Tempest** → go to **Tempest setup**
- If you're installing **Davis Vantage Pro2** → go to **Davis setup**
- If you're installing **Ambient WS‑2902** → go to **Ambient setup**
- If you have a **Dyacon** station on DyaconLive → go to **DyaconLive setup**
- If you're integrating an existing station → go to **Existing station integration checklist**

---

## Universal setup checklist (do this for any station)
- ☐ Confirm written permission and approved location (Guide 01)
- ☐ Mount for representative readings (Guide 02)
- ☐ Confirm wind sensor has unobstructed exposure (top of approved structure when possible)
- ☐ Confirm the station is physically secure and serviceable
- ☐ Configure connectivity so it auto-recovers after power outages
- ☐ Run sanity checks after install (see below)
- ☐ Document ownership, maintenance, and how to verify health (Guide 11)

---

## Tempest setup (recommended default)

Hardware ordering: [07 - Equipment Recommendations](07-equipment-recommendations.md).

### Why Tempest works well for this project
- strong "community deployment" fit: relatively simple install and good usefulness for pilots
- good value per dollar

### Install checklist (Tempest)
- ☐ Mount with good wind exposure (top of approved pole/building/structure when possible)
- ☐ Avoid heat-soaked surfaces and sheltered corners
- ☐ Confirm the hub / gateway location has stable internet (LAN or reliable Wi‑Fi/LTE)
- ☐ Confirm the station is reporting and updates look consistent over 24-72 hours
- ☐ Record basic metadata (location description, mount height, nearby obstructions)

### What you need to do
- **Set up your station** following WeatherFlow's Tempest instructions
- **Provide AviationWX with API access** (see "Connecting Your Station to AviationWX" below)
- **That's it** - AviationWX handles polling automatically (every 60 seconds by default)

You don't need to configure update cadence or push settings. We pull data from your station's API centrally.

---

## Davis Vantage Pro2 setup (professional-grade alternative)

### Why Davis is a great fit
- durable, long-lived hardware when installed well
- widely used and well understood

### Install checklist (Davis)
- ☐ Mount for unobstructed wind exposure (top of approved structure preferred)
- ☐ Confirm the full sensor suite is installed correctly and level as required
- ☐ Confirm data is accessible through your chosen connectivity path
- ☐ Validate "looks reasonable" readings for 24-72 hours

### What you need to do

- **Set up your Davis station** with a WeatherLink Live hub
- **Pick one connectivity path** (below)
- **That's it** - AviationWX handles the rest

Davis installs tend to reward careful mounting and cable hygiene. If your airport or community is already familiar with Davis, lean into that expertise.

### Pick your connectivity path

Two paths work well, and they are mutually exclusive per station. Pick one.

**Path 1: WeatherLink cloud API (direct).** Your hub has a WeatherLink account. AviationWX polls the WeatherLink API with the keys you provide. No extra device. See "Davis WeatherLink - What We Need" below.

**Path 2: AviationWX Bridge (local, no WeatherLink account).** A Bridge on your LAN polls the hub's local API. No WeatherLink account, no cloud round trip. Point the Bridge at the hub's LAN address, run a test poll in the web console, and pick the transmitter. The AviationWX admin wires the station into the airport config on their end. See **Guide 10 - AviationWX Bridge** for the device side.

If you have both a WeatherLink account and a Bridge, use one path for the station, not both. The platform can ingest both, but one path per station is cleaner to operate.

### WiFiLogger direct upload (fallback path)

If neither WeatherLink nor a local Bridge works for your setup, a WiFiLogger with internet access can push conditions directly to aviationwx.org from its **Custom Export Setup** screen. For device-level steps, check the [WiFiLogger documentation](https://wifilogger.com/docs) for your specific hardware model.

The airport admin gives you one ready-to-paste URL; the rest is entering it and checking that data shows up.

#### Before you start

Three things:
- A WiFiLogger with internet access and its web UI reachable from a browser on the same network.
- The upload URL from your AviationWX contact. It looks like `https://api.aviationwx.org/v1/upload/weather/wifilogger/awxu_...`. Do not retype it by hand; copy and paste it.
- The station's MAC address. If the admin asks for it, it is on the WiFiLogger's **System** or **Network** page, in the form `aa:bb:cc:dd:ee:ff`.

The exact steps depend on your WiFiLogger firmware version and device model. Check the [WiFiLogger documentation](https://wifilogger.com/docs) for setup instructions specific to your hardware.

There is no username or password on the HTTP tab; the long token in the URL connects your station to the right airport. For the upload interval, 5 seconds works well for a local weather page.

#### Confirm it works

- After a refresh cycle, open your airport's AviationWX page and check that temperature, wind, and pressure update.
- The station also sends a one-time "registration" message with its model and firmware. You do not need to act on it; AviationWX uses it to confirm the station identity.

#### What the station sends

A WiFiLogger pushes weather data from whatever hardware it is attached to: temperature, humidity, dew point, barometer or altimeter, wind speed and direction, gusts, and rain. AviationWX prefers the altimeter for pressure, treats wind as true north, and discards any reading outside a sane range.

For Davis Vantage stations, the vane must be installed and aimed to true north; AviationWX does not apply a magnetic correction.

#### If it does not update

- **No data at all:** confirm the URL is pasted exactly, that Interval is set, and that the WiFiLogger has an internet connection. The WiFiLogger's own status page usually shows the last export attempt and any HTTP error.
- **Rejected (4xx):** the station MAC or the Davis station id does not match what the admin configured. Send the admin the MAC from the WiFiLogger's System page and the `wid` value if you know it.
- **Stale after a while:** the interval may be too long, or the station lost power or internet. Check the WiFiLogger status page.

Questions go to `contact@aviationwx.org`.

---

## DyaconLive setup (existing Dyacon stations)

Good for airports that already operate a [Dyacon](https://dyacon.com/) MS-100 series station on [DyaconLive](https://dyacon.com/dyaconlive/). For how advisory Dyacon hardware compares to certified AWOS/ASOS, see [Guide 15](15-weather-sensor-standards-and-maintenance.md).

### Why Dyacon fits some airports
- common at small airports and remote strips when Dyacon is already installed
- durable industrial sensors (wind, temperature, humidity, pressure; optional rain)
- DyaconLive portal included with cellular or Wi-Fi equipped models

### Install checklist (Dyacon)
- ☐ Mount for unobstructed wind exposure (top of approved structure preferred; see Dyacon's MS-100 quick-start guide for airport siting)
- ☐ Confirm the station reports consistently in DyaconLive
- ☐ Confirm airport field elevation is documented (`elevation_ft` in airport config)
- ☐ Validate "looks reasonable" readings for 24-72 hours

### What you need to do
- **Set up your station** following Dyacon's instructions and confirm DyaconLive+ with API access (`support@dyacon.net`)
- **Provide AviationWX with your DyaconLive login and station ID** (see "DyaconLive - What We Need" below)
- **That's it** - AviationWX handles polling automatically

Dyacon updates about every 10 minutes. Ceiling and visibility are not available from the API; pair with METAR or another aviation source if pilots need those fields.

---

## Ambient WS‑2902 setup (budget-friendly option)

### Why Ambient can be useful
- a common "prove value" station
- often the fastest path to getting basic local conditions online

### Install checklist (Ambient)
- ☐ Prioritize wind exposure and representative placement (same rules apply)
- ☐ Confirm the station can reliably publish readings to Ambient Weather Network
- ☐ Validate readings over 24-72 hours

### What you need to do
- **Set up your Ambient station** and confirm it's reporting to ambientweather.net
- **Provide AviationWX with API access** (see "Connecting Your Station to AviationWX" below)
- **That's it** - AviationWX handles polling automatically

---

## Existing station integration checklist
If an airport already has a station (official or unofficial), the best move may be to integrate rather than replace.

- ☐ Identify the data source and who owns it
- ☐ Confirm access is permitted and stable
- ☐ Confirm the station is sited appropriately (or note limitations)
- ☐ Confirm the update cadence is reasonable
- ☐ Confirm how outages and reboots are handled
- ☐ Document who to call when it breaks

---

## Sanity checks (simple, pilot-friendly)
Do these checks after install and then occasionally during maintenance.

### Wind
- Does wind direction make sense relative to known conditions?
- Is wind speed "plausible" (not constantly zero unless it's truly calm)?
- Do gusts and lulls look realistic, not like random spikes?

### Temperature
- Does temperature roughly match nearby official sources (if any), adjusted for microclimate?
- Is it obviously heat-soaked (too warm on sunny days compared to expectations)?

### Pressure
- Is the trend plausible over the day?
- Does it roughly match nearby official sources (if any)?

### Rain (if present)
- Does precipitation correlate with what you can see / local reports?
- Is it falsely triggered by sprinklers, roof runoff, or splashing?

If any of these are wildly off, fix siting first. Sensor "calibration" rarely beats good placement.

---

## Common failure modes (and what to do)
- **Wind reads low or wrong:** likely sheltered placement or obstruction. Move it higher / more exposed if possible.
- **Temperature reads too high:** likely heat soak. Move away from roofs/walls/metal surfaces.
- **Dropouts after outages:** improve connectivity and auto-reconnect; consider a UPS (Guide 05).
- **Rain false positives:** review placement and shielding; avoid drip lines and runoff.

---

## Troubleshooting data issues on AviationWX

AviationWX performs quality checks on incoming weather data. If we detect problems - missing fields, implausible values, or stale data - we **fail closed** and stop displaying that data rather than show pilots something potentially misleading.

If your station's data isn't appearing correctly on AviationWX:

### Step 1: Check the source directly
First, verify your station is working by checking its native app or website:
- **Tempest**: Check the Tempest app or [tempestwx.com](https://tempestwx.com)
- **Ambient**: Check [ambientweather.net](https://ambientweather.net)
- **Davis WeatherLink**: Check [weatherlink.com](https://www.weatherlink.com)
- **DyaconLive**: Check [dyacon.com/dyaconlive](https://dyacon.com/dyaconlive/)
- **PWSWeather**: Check [pwsweather.com](https://www.pwsweather.com)

If you can see valid, current data there, the station itself is working.

### Step 2: Common issues to check
- **Station offline**: Is the station connected to the internet? Check hub/gateway connectivity.
- **API access revoked**: Did you regenerate API keys? You'll need to provide the new ones.
- **Station moved to a new account**: Account changes may invalidate API credentials.

### Step 3: Contact AviationWX
If your station shows valid data in its native app but AviationWX isn't displaying it correctly, reach out to us. Include:
- Your airport identifier
- What you're seeing (missing data, stale readings, etc.)
- Confirmation that the station's native app shows current data

We can check our logs to see what's happening on our end.

---

## Document what you installed (this makes validation easy later)
- Station type/model:
- Mount type (pole/building/other):
- Approx height above ground:
- Nearby obstructions (describe):
- Connectivity method:
- Who maintains it:
- Install date:

---

## Connecting Your Station to AviationWX

Once your station is installed and producing good data, you need to connect it to AviationWX. This section explains **exactly what information we need** from each weather source type.

### Your Data Helps More Than Just Pilots

When you connect your station to AviationWX, your data doesn't just help pilots at your airport - **we publish quality-checked weather observations to NOAA** to support broader forecasting efforts. Your local weather station becomes part of the national observation network, contributing to better weather predictions for everyone.

### Supported Weather Sources

AviationWX supports the weather station platforms below, plus METAR-only configuration:

| Source | Best For | Update Speed | Cost |
|--------|----------|--------------|------|
| **Tempest** | New installs, community deployments | ~1 minute | Free API |
| **Ambient Weather** | Budget stations, existing installs | ~1 minute | Free API |
| **Davis WeatherLink** | Professional/long-term installs | 15 min (Basic/free), 5 min (Pro), ~1 min (Pro+) | Free API (Basic); paid for 5 min / 1 min |
| **Davis via Bridge** | Davis on a WeatherLink Live hub, no cloud account | Near-real-time (Bridge polls the hub locally) | Bridge device (Guide 10) |
| **DyaconLive** | Existing Dyacon stations at small airports | ~10 minutes | DyaconLive+ required for API |
| **PWSWeather** | Stations already uploading to PWSWeather.com | ~5 minutes | Free API via AerisWeather |
| **SynopticData** | Backup source, aggregated networks | 5-10 minutes | Free tier available |
| **AWOSnet** | Airports with AWOSnet-hosted AWOS | ~10 minutes | No API key needed |
| **Nav Canada Weather** | Canadian airports (CYAV, CYVR, etc.) | ~5 minutes | No API key needed |
| **METAR Only** | Official airport weather | Hourly | No API key needed |

Davis WeatherLink intervals depend on subscription; see [WeatherLink v2 Data Permissions](https://weatherlink.github.io/v2-api/data-permissions).

All weather sources for an airport live in one `weather_sources` array. The per-source examples below each show one source; the backup examples list several rows in one array.

---

## Tempest (WeatherFlow) - What We Need

### Required Information

| Field | Description | Where to Find It |
|-------|-------------|------------------|
| `station_id` | Your station's numeric ID | Tempest app or web dashboard |
| `api_key` | Personal API token | WeatherFlow developer portal |

### How to Get Your API Token

1. **Create a WeatherFlow account** (if you don't have one) at [tempestwx.com](https://tempestwx.com)
2. **Go to the developer portal**: [tempestwx.com/settings/tokens](https://tempestwx.com/settings/tokens)
3. **Create a new token** - give it a descriptive name like "AviationWX Integration"
4. **Copy the token** - this is your `api_key`

### How to Find Your Station ID

1. Open the Tempest app or go to [tempestwx.com](https://tempestwx.com)
2. Select your station
3. The station ID is in the URL: `tempestwx.com/station/XXXXX` - the number is your `station_id`

### Configuration Example

```json
"weather_sources": [
  {
    "type": "tempest",
    "station_id": "149918",
    "api_key": "your-api-token-here"
  }
]
```

### How AviationWX reads Tempest data

The integration always calls WeatherFlow's **federated station** observation endpoint first (the same URL pattern documented above). If that response is HTTP success but has **no observation row**, or a row with **no real sensor values** (for example only a timestamp while federation is stuck), AviationWX **automatically** loads station metadata, picks the first **Tempest sensor (`ST`)** device, and reads **`/observations/device/{id}`** so pilots still see current conditions when the sensor is online. You do **not** need a separate device ID in config for a normal hub + one Tempest setup.

### API Documentation

- [WeatherFlow Tempest API](https://weatherflow.github.io/Tempest/api/)

---

## Ambient Weather - What We Need

Good for existing Ambient Weather stations or budget-conscious installs.

### Required Information

| Field | Description | Where to Find It |
|-------|-------------|------------------|
| `api_key` | Your API key | Ambient Weather dashboard |
| `application_key` | Application-specific key | Ambient Weather dashboard |
| `mac_address` | Device MAC address | Which station to pull weather from |

### How to Get Your API Keys

1. **Log into your Ambient Weather account** at [ambientweather.net](https://ambientweather.net)
2. **Go to My Devices**: Click your profile → "My Devices"
3. **Access API Keys**: Click the settings icon next to your device, then "API Keys"
4. **Create keys**: 
   - Click "Create API Key" - this is your `api_key`
   - Click "Create Application Key" - this is your `application_key`

> **Note**: Ambient requires both keys for API access. The `api_key` is tied to your account, and the `application_key` is for rate limiting.

### How to Find Your MAC Address

The MAC address identifies which weather station to pull data from. To find it:

1. **Log into your Ambient Weather account** at [ambientweather.net](https://ambientweather.net)
2. **Go to My Devices**: Click your profile → "My Devices"
3. **Find the MAC address**: It's displayed below your device name (format: `AA:BB:CC:DD:EE:FF`)

Alternatively, the MAC address is printed on a label on your weather station's base unit or console.

### Configuration Example

```json
"weather_sources": [
  {
    "type": "ambient",
    "api_key": "your-api-key-here",
    "application_key": "your-application-key-here",
    "mac_address": "AA:BB:CC:DD:EE:FF"
  }
]
```

### API Documentation

- [Ambient Weather API](https://ambientweather.docs.apiary.io/)

---

## Davis WeatherLink - What We Need

This is **Path 1** from the Davis setup section above: direct polling through the WeatherLink cloud API. If you don't have a WeatherLink account and want to use the local hub instead, that's **Path 2** with the AviationWX Bridge (see **Guide 10**). If neither works, the [WiFiLogger direct upload](#wifilogger-direct-upload-fallback-path) path is the fallback.

Davis offers two API versions (v1 and v2) depending on your hardware.

### Which API Version Do I Need?

| Device Type | API Version | Type Value |
|-------------|-------------|------------|
| **WeatherLink Live** | v2 API | `weatherlink_v2` |
| **WeatherLink Console** | v2 API | `weatherlink_v2` |
| **EnviroMonitor** | v2 API | `weatherlink_v2` |
| **Vantage Connect** | v1 API | `weatherlink_v1` |
| **WeatherLinkIP** | v1 API | `weatherlink_v1` |
| **WeatherLink USB/Serial** | v1 API | `weatherlink_v1` |

> **Note:** If you're unsure which version you need, try v2 first. Most modern Davis setups use the v2 API.

---

### WeatherLink v2 API (Newer Devices)

For WeatherLink Live, WeatherLink Console, and EnviroMonitor systems.

#### What You'll Need to Provide

| Information | Description | How to Get It |
|-------------|-------------|---------------|
| **API Key** | Your v2 API key | WeatherLink account page |
| **API Secret** | Your v2 API secret | WeatherLink account page |
| **Station ID** | Numeric station identifier | We'll look this up for you! |

#### Step-by-Step: Getting Your v2 API Credentials

**Step 1: Log into WeatherLink**

1. Go to [weatherlink.com](https://www.weatherlink.com) and log in
2. Click your **username** in the top-right corner
3. Select **"Account"** from the dropdown menu

**Step 2: Generate Your API Key and Secret**

1. On your Account page, look for the **"API v2 Key"** section
2. If you don't have a key yet, click **"Generate v2 Key"**
3. Copy both values:
   - **API Key** - a long string of letters and numbers
   - **API Secret** - another long string (keep this private!)

> ⚠️ **Important:** The API Secret is only shown once when generated. Save it somewhere safe!

**Step 3: Finding Your Station ID**

The Station ID is a numeric value that identifies your specific station. Unlike the API credentials, the Station ID is not displayed in the WeatherLink web interface.

**Don't worry! We can look it up for you.** Just provide your API Key and API Secret when you submit your station, and we'll automatically discover your Station ID.

Alternatively, if you have multiple stations and need to identify a specific one:
1. Use the [WeatherLink API v2 Playground](https://api.weatherlink.com/v2/stations) (requires your API credentials)
2. Or ask our team and we'll help you find the correct Station ID

#### Example Configuration (v2)

Once you have all the information, your configuration will look like this:

```json
"weather_sources": [
  {
    "type": "weatherlink_v2",
    "station_id": "123456",
    "api_key": "abc123def456...",
    "api_secret": "xyz789..."
  }
]
```

---

### WeatherLink v1 API (Legacy Devices)

For older devices: Vantage Connect, WeatherLinkIP, and WeatherLink USB/Serial data loggers.

#### What You'll Need to Provide

| Information | Description | How to Get It |
|-------------|-------------|---------------|
| **Device ID (DID)** | 12-16 character code | Printed on your device |
| **API Token** | Authentication token | WeatherLink account page |
| **Password** (optional) | Account or device password used in the v1 `pass` query param | WeatherLink account credentials for the station. Some legacy stations require this; others accept an empty `pass`. |

#### Step-by-Step: Getting Your v1 Credentials

**Step 1: Find Your Device ID (DID)**

The Device ID is printed on a physical label on your hardware:

| Device | Where to Look |
|--------|---------------|
| **WeatherLinkIP** | Label on the side of the data logger module |
| **Vantage Connect** | Label inside the plastic cover, or on the manual's front cover |
| **USB/Serial Logger** | Label on the data logger hardware |

The DID looks like: `001D0A12345678` (12-16 alphanumeric characters)

> 💡 **Tip:** Take a photo of the label with your phone so you have it handy!

**Step 2: Get Your API Token**

1. Go to [weatherlink.com](https://www.weatherlink.com) and log in
2. Click your **username** in the top-right corner
3. Select **"Account"** from the dropdown menu
4. Look for the **"API Token"** section
5. Copy your API Token

**Step 3: Password (when required)**

Some legacy v1 stations reject requests with an empty `pass` parameter. If WeatherLink returns `Invalid Request!` without a password, set `password` to the station's WeatherLink account or device password. Leave it omitted when the station works with an empty `pass`.

#### Example Configuration (v1)

```json
"weather_sources": [
  {
    "type": "weatherlink_v1",
    "device_id": "001D0A12345678",
    "api_token": "ABCDEF123456...",
    "password": "optional-device-password"
  }
]
```

---

### API Documentation

- [WeatherLink v2 API Documentation](https://weatherlink.github.io/v2-api/)
- [WeatherLink v1 API Documentation (PDF)](https://www.weatherlink.com/static/docs/APIdocumentation.pdf)

---

## DyaconLive - What We Need

Good for airports with an existing [Dyacon](https://dyacon.com/) station on [DyaconLive](https://dyacon.com/dyaconlive/). Requires **DyaconLive+** and API access from Dyacon (`support@dyacon.net`).

### Required Information

| Field | Description | Where to Find It |
|-------|-------------|------------------|
| `station_id` | Numeric API station ID | `GET /stations` after token auth |
| `username` | DyaconLive login email | Your DyaconLive account |
| `password` | DyaconLive password | Your DyaconLive account |

### How to Get Your Credentials

1. **Confirm DyaconLive+ and API access** with Dyacon (`support@dyacon.net`) if you have not already
2. **Log into DyaconLive** at [dyacon.com/dyaconlive](https://dyacon.com/dyaconlive/)
3. **Use your DyaconLive email and password** - there is no separate API key in the portal

> **Note**: DyaconLive (included with many stations) covers the web portal. **DyaconLive+** is required for API access to AviationWX.

### How to Find Your Station ID

The numeric `station_id` for the API is not the public widget `pid` used in embed URLs.

1. Authenticate: `POST https://api.dyacon.net/token` with `username`, `password`, and `grant_type=password`
2. List stations: `GET https://api.dyacon.net/stations` with the bearer token
3. Note the numeric **`id`** for your station

**Don't worry! We can look it up for you.** Provide your DyaconLive login when you submit your airport and we can discover the station ID.

### Configuration Example

```json
"weather_sources": [
  {
    "type": "dyaconlive",
    "station_id": 130114,
    "username": "your-dyaconlive-email",
    "password": "your-dyaconlive-password"
  }
]
```

### How AviationWX reads DyaconLive data

AviationWX pulls sensor fields from the DyaconLive API: temperature, humidity, wind (10-minute averages), station pressure, and rain when equipped. Station pressure is converted to sea-level altimeter using airport `elevation_ft`. **Ceiling and visibility are not available** from Dyacon sensor data.

### DyaconLive Limitations

- Updates approximately every 10 minutes (not real-time like personal weather stations)
- Advisory station data - not FAA-certified AWOS; no ceiling or visibility from the API
- DyaconLive+ required for API access

### API Documentation

- [Dyacon aviation weather stations](https://dyacon.com/aviation-weather-station/)
- [DyaconLive API](https://api.dyacon.net/docs)

---

## PWSWeather (via AerisWeather) - What We Need

For stations that upload to PWSWeather.com. Data is accessed through the AerisWeather API.

### Required Information

| Field | Description | Where to Find It |
|-------|-------------|------------------|
| `station_id` | Your PWSWeather station ID | PWSWeather.com dashboard |
| `client_id` | AerisWeather client ID | AerisWeather developer account |
| `client_secret` | AerisWeather client secret | AerisWeather developer account |

### How to Get Your Credentials

**Step 1: Find your PWSWeather Station ID**
1. Log into [PWSWeather.com](https://www.pwsweather.com)
2. Your station ID is visible on your dashboard (e.g., `KMAHANOV10`)

**Step 2: Get AerisWeather API Access**

PWSWeather station owners get **free access** to the AerisWeather API for their station data:

1. **Register at Xweather** (formerly AerisWeather): [signup.xweather.com/pws-contributor](https://signup.xweather.com/pws-contributor)
   - Select the free tier for PWS access
2. **Create an application** in your dashboard
3. **Copy credentials**:
   - `client_id` (also called App ID)
   - `client_secret` (also called App Secret)

### Configuration Example

```json
"weather_sources": [
  {
    "type": "pwsweather",
    "station_id": "KMAHANOV10",
    "client_id": "your-aeris-client-id",
    "client_secret": "your-aeris-client-secret"
  }
]
```

### API Documentation

- [Xweather API Documentation](https://www.xweather.com/docs/weather-api/endpoints/observations)
- [PWSWeather.com](https://www.pwsweather.com)

---

## SynopticData - What We Need

Best used as a backup source or for accessing aggregated weather networks (170,000+ stations worldwide).

### Required Information

| What We Need | Description |
|--------------|-------------|
| `station_id` | SynopticData station ID (STID) |
| **Permission** | Your authorization for AviationWX to access your station's data |

> **Note**: AviationWX maintains a central API key with SynopticData. You don't need to create your own API token - just provide the station ID and permission.

### How to Find Your Station ID

1. **Use the Station Selector**: [viewer.synopticdata.com](https://viewer.synopticdata.com)
2. **Search by location** or browse the map
3. **Find your station** and note the **STID** (Station ID)

If you're not sure whether your station is in SynopticData's network, search by location - they aggregate data from many regional and national networks.

### What to Send Us

- Your station's **STID** (e.g., `AT297`)
- **Confirmation** that you own or are authorized to share data from this station
- Your **contact information** for coordination

We'll handle the API integration on our end.

### API Documentation

- [SynopticData Weather API](https://docs.synopticdata.com/services/weather-api)
- [Station Viewer](https://viewer.synopticdata.com)

---

## METAR Only - What We Need

If an airport has official METAR reporting, you can use that as the primary weather source. **No API key required.**

### Required Information

| Field | Description |
|-------|-------------|
| `station_id` | ICAO airport code of the METAR station (e.g., `KSPB`) |

### Configuration Example

METAR as the only weather source:

```json
"weather_sources": [
  { "type": "metar", "station_id": "KSPB" }
]
```

### METAR Limitations

- Updates hourly (not real-time like personal weather stations)
- Only available at airports with official weather reporting
- Good backup when local stations fail

### Using METAR as Backup

You can pair a local station with METAR so the airport keeps reporting when the local source is down. Add the METAR row to the same `weather_sources` array:

```json
"weather_sources": [
  {
    "type": "tempest",
    "station_id": "149918",
    "api_key": "your-key"
  },
  {
    "type": "metar",
    "station_id": "KSPB",
    "nearby_stations": ["KVUO", "KHIO"],
    "backup": true
  }
]
```

`nearby_stations` lists fallback METAR stations: when the METAR source's primary station is unavailable, the pipeline tries them in order. The `"backup": true` flag marks the row as a fallback source; see [Backup Weather Sources](#backup-weather-sources) below.

---

## AWOSnet - What We Need

If an airport has an AWOS station hosted on [awosnet.com](https://awosnet.com), you can use that as the weather source. **No API key required.**

### Required Information

| Field | Description |
|-------|-------------|
| `station_id` | AWOSnet station identifier (e.g., `ks40`) |

### How to Find Your Station ID

The station ID is the subdomain used on awosnet.com. For example, if your airport's AWOS page is `http://ks40.awosnet.com`, the station ID is `ks40`. Use lowercase.

1. Visit [awosnet.com](https://awosnet.com) or search for your airport's AWOSnet page
2. The URL format is `http://{station_id}.awosnet.com`
3. The station ID is typically the FAA or ICAO identifier in lowercase (e.g., `ks40`, `7s5`)

### Configuration Example

```json
"weather_sources": [
  {
    "type": "awosnet",
    "station_id": "ks40"
  }
]
```

### AWOSnet Limitations

- Updates approximately every 10 minutes (not real-time like personal weather stations)
- Only available at airports with AWOSnet-hosted AWOS
- Good option when METAR is hourly but you want more frequent updates

### Reference

- [AWOSnet](https://awosnet.com)

---

## Nav Canada Weather (Canadian Airports)

For Canadian airports, AviationWX can use Nav Canada weather data via the SWOB-ML feed. **No API key required.** This covers many Canadian airports that don't have METAR on aviationweather.gov, including Nav Canada AWOS and manned stations.

### Required Information

| Field | Description |
|-------|-------------|
| `station_id` | 4-letter ICAO code (e.g., `CYAV`, `CYVR`) |
| `type` | `swob_auto` for automated stations, `swob_man` for manned stations |

### Which Type to Use?

- **swob_auto** - Automated stations (e.g., CYAV Winnipeg/St. Andrews, CBBC Bella Bella)
- **swob_man** - Manned stations (e.g., CYVR Vancouver, CYYZ Toronto, CYOW Ottawa)

Most airports use one or the other. Check the [SWOB station list](https://dd.meteo.gc.ca/today/observations/doc/swob-xml_station_list.csv) or try the AUTO endpoint first; if it returns 404, try MAN.

### Configuration Example

```json
"weather_sources": [
  {
    "type": "swob_auto",
    "station_id": "CYAV"
  }
]
```

Or for a manned station:

```json
"weather_sources": [
  {
    "type": "swob_man",
    "station_id": "CYVR"
  }
]
```

### SWOB Limitations

- Only available for Canadian airports in the SWOB-ML feed
- Updates approximately every 5 minutes
- Good option when aviationweather.gov METAR doesn't cover your Canadian airport

### Reference

- [Nav Canada](https://www.navcanada.ca/)
- [SWOB-ML Documentation](https://eccc-msc.github.io/open-data/msc-data/obs_station/readme_obs_insitu_swobdatamart_en/)

---

## Backup Weather Sources

For reliability, add backup rows to the same `weather_sources` array and mark each one with `"backup": true`:

```json
"weather_sources": [
  {
    "type": "tempest",
    "station_id": "149918",
    "api_key": "your-primary-key"
  },
  {
    "type": "ambient",
    "api_key": "backup-key",
    "application_key": "backup-app-key",
    "backup": true
  }
]
```

Backup sources are only used when the primary sources fail or are stale. They are fetched on the same schedule as every other source, and the status page tracks backup activity separately.

---

## Submitting Your Station Information

Once you have gathered all the required information, send it to the AviationWX team via:

1. **Email**: [Contact info in Guide 12]
2. **Include**:
   - Airport identifier (ICAO, FAA, or IATA code)
   - Weather source type (Tempest, Ambient, DyaconLive, etc.)
   - All required credentials for your source type
   - Station location description and mount details
   - Your contact information for maintenance coordination

We'll validate the connection, verify data quality, and add your airport to the platform.

---

## Quick Reference: What Each Source Needs

| Source | Required Fields |
|--------|-----------------|
| **Tempest** | `station_id`, `api_key` |
| **Ambient** | `api_key`, `application_key`,  `mac_address` |
| **Davis WeatherLink** | `station_id`, `api_key`, `api_secret` |
| **Davis via Bridge** | Hub LAN address, transmitter ID (admin wires the rest; Guide 10) |
| **WiFiLogger Direct Upload** | upload URL (from AviationWX), MAC address |
| **DyaconLive** | `station_id`, `username`, `password` (DyaconLive+ required) |
| **PWSWeather** | `station_id`, `client_id`, `client_secret` |
| **SynopticData** | `station_id` + permission (we have a central API key) |
| **AWOSnet** | `station_id` (e.g., `ks40`) |
| **Nav Canada Weather** | `station_id` (4-letter ICAO, e.g., `CYAV`), `type` (`swob_auto` or `swob_man`) |
| **METAR Only** | `station_id` (ICAO code) |

---

## Have a Different Weather Station?

Don't see your weather station platform listed above? **We want to hear from you.**

AviationWX is actively expanding support for additional weather station types. If you have a station that uses a different platform or API, please reach out and let us know:

- **What station hardware** you're using (brand, model)
- **What platform or service** the data goes to (e.g., Weather Underground, WeatherCloud, Open Weather Map, etc.)
- **Whether an API is available** to access the data programmatically
- **Your airport location** and use case

We're especially interested in:
- Stations already deployed at airports that pilots rely on
- Platforms with public APIs that could benefit multiple airports
- Regional or specialized weather networks common in aviation

Even if we can't add support immediately, knowing what the community uses helps us prioritize future development.

**Contact us**: Open an issue on GitHub or reach out via the contact information in Guide 12.

---

## Next
Next guide covers **how to submit a new airport feed to AviationWX for review and inclusion**, including the validation process for image quality, data sanity, and operational expectations.

---

## Technical documentation

- [docs/CONFIGURATION.md](https://github.com/alexwitherspoon/aviationwx/blob/main/docs/CONFIGURATION.md) - configuration schema for airports, cameras, and weather sources
- [docs/DATA_FLOW.md](https://github.com/alexwitherspoon/aviationwx/blob/main/docs/DATA_FLOW.md) - how weather, webcam, and NOTAM data is fetched, calculated, and shown
