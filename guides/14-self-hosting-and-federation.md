# 14 - Self-Hosting & Federation (Advanced)

## Goal
Enable advanced users to self-host their own complete AviationWX installation while optionally participating in the larger AviationWX.org pilot network through federation for discovery. Self-hosting provides complete control over your data and infrastructure while federation allows pilots to discover your airport through the shared network for better visibility and safety.

**This is an advanced option.** Most airports should use [Guide 12 - Submit an Airport](12-submit-an-airport-to-aviationwx.md) to join the shared network directly.

**Who this is for:**
- Technical users comfortable with Docker, Git, and server administration
- Airports requiring complete control over their data and infrastructure
- Organizations with specific privacy, security, or compliance requirements
- Users wanting to experiment with the platform before committing

**Need help?** Email `contact@aviationwx.org`

---

## What is Self-Hosting?

Self-hosting means running your own complete copy of AviationWX on your own server/infrastructure:
- ✅ **Full control** - You own the hardware, data, and code
- ✅ **Privacy** - Data never leaves your server
- ✅ **Independence** - Works even if aviationwx.org is offline
- ✅ **Customization** - Modify the code for your needs

**Infrastructure Requirements:**
- ✅ **Server** - Linux server (physical or cloud VM)
- ✅ **Public IP** - Static public IP address (for external access)
- ✅ **Domain Name** - DNS name pointing to your server (e.g., myairport.com)
- ✅ **SSL Certificate** - HTTPS required for production (Let's Encrypt is free)
- ✅ **Bandwidth** - Sufficient for serving images and API requests
- ✅ **Security** - Firewall, updates, monitoring for public-facing services

**Technical Skills Required:**
- Linux server administration
- Docker & Docker Compose
- DNS configuration
- SSL/TLS certificate management
- Basic security hardening
- Log monitoring and troubleshooting

**Time Commitment:**
- Initial setup: 4-8 hours
- Ongoing maintenance: 1-4 hours/month
- Security updates: As needed (often automated)

---

## What is Federation?

Federation allows your self-hosted installation to optionally share data with the main AviationWX.org network:

```
Your Self-Hosted Install          AviationWX.org Network
┌─────────────────────┐          ┌───────────────────────┐
│ myairport.com       │          │  airports.aviation    │
│                     │◄────────►│      wx.org           │
│                     │          │                       │
│ - Your cameras      │ Optional │ - Aggregates data     │
│ - Your weather      │  Share   │ - Pilot discovery     │
│ - Your dashboard    │   API    │ - Consistent UI       │
│ - Full control      │          │ - Network effects     │
└─────────────────────┘          └───────────────────────┘
```

**Federation Benefits:**
- ✅ **Discovery** - Pilots find your airport on aviationwx.org
- ✅ **Redundancy** - If main site is down, yours still works
- ✅ **Recognition** - Listed as a federated contributor
- ✅ **No lock-in** - Stop sharing anytime, no impact on your install

**You control:**
- ✅ What data to share (weather, webcams, or both)
- ✅ Rate limits for API access
- ✅ When to enable/disable federation
- ✅ Who can access your API (via keys)

---

## Decision Tree: Should You Self-Host?

### ✅ Good Reasons to Self-Host:

1. **You need complete data control**
   - Government/military airport with security requirements
   - Privacy regulations require data stay on-premises
   - Compliance mandates (ITAR, etc.)

2. **You're technically capable and want independence**
   - Comfortable with Docker, Git, server admin
   - Want to customize the platform
   - Prefer controlling your own infrastructure

3. **You want to experiment first**
   - Test the platform before committing cameras/weather
   - Evaluate features with demo data
   - Learn how it works under the hood

### ❌ Better to Use Shared Network (Guide 12):

1. **You just want a working dashboard**
   - No server administration experience
   - Don't want to manage infrastructure
   - Prefer "it just works" reliability

2. **Budget-conscious**
   - Running a server costs $5-50/month
   - Shared network is free for airports

3. **You want maximum visibility**
   - Shared network gets more pilot traffic
   - Better SEO and discoverability
   - Part of established brand

> **Most airports should use the shared network.** Self-hosting is powerful but requires ongoing technical maintenance.

---

## Option 1: Self-Hosting Only (No Federation)

**Use case:** Complete independence, no connection to aviationwx.org

### Step 1: Server Setup

**Minimum requirements:**
- **CPU:** 2 cores (4+ recommended for high traffic)
- **RAM:** 2GB minimum (4GB+ for multiple airports or high traffic)
- **Storage:** 20GB minimum (more if storing webcam history)
- **OS:** Ubuntu 22.04 LTS (or similar Linux distribution)
- **Network:** Static public IP address
- **Bandwidth:** 
  - Download: 10 Mbps minimum (for fetching from cameras/weather)
  - Upload: 25+ Mbps (for serving images to pilots)
  - Monthly transfer: 100GB minimum (varies with traffic)

**Infrastructure considerations:**

**Option A: Cloud VPS (Recommended for beginners)**
- **Pros:** Public IP included, high bandwidth, managed infrastructure
- **Cons:** Monthly cost, external dependency
- **Providers:** Any VPS host (for example Linode, AWS, Hetzner, Vultr)
- **Static IP:** Automatically included
- **DNS:** Easy to configure (just point A record to IP)

**Option B: Home Server / Datacenter**
- **Pros:** One-time hardware cost, complete control
- **Cons:** Need static IP from ISP, port forwarding, higher complexity
- **Requirements:**
  - Static public IP (contact ISP, often $5-15/month extra)
  - Router with port forwarding (80/443)
  - UPS recommended (prevent corruption during power loss)
  - Reliable internet connection

**Option C: Raspberry Pi 5 (Supported, but with caveats)**

The platform was designed to run on Raspberry Pi 5, making it a viable low-cost option:

**Pros:**
- **Low cost:** ~$80 for 8GB model + accessories
- **Low power:** ~5-15W (vs 50-200W for servers)
- **Quiet operation:** Fanless or minimal fan
- **Compact:** Fits anywhere
- **Good for:** Single airport, low-moderate traffic

**Cons:**
- **Limited resources:** 8GB RAM maximum
- **SD card concerns:** Use high-quality SD or NVMe for reliability
- **ARM architecture:** Pre-built Docker images work, but less tested
- **Thermal throttling:** Can occur under heavy load (use case/heatsink)
- **Not for high traffic:** 100-500 pilots/day max

**Recommended Pi 5 specs:**
- **Model:** Raspberry Pi 5 8GB (4GB insufficient for production)
- **Storage:** NVMe SSD via M.2 HAT (preferred) OR high-endurance SD card
- **Cooling:** Active cooling case or fan
- **Power:** Official 27W USB-C power supply
- **Ethernet:** Use wired connection (not Wi-Fi) for reliability

**Setup notes:**
```bash
# Use Raspberry Pi OS (64-bit)
# Docker installation works the same
curl -fsSL https://get.docker.com -o get-docker.sh
sudo sh get-docker.sh

# May need to increase swap for image processing
sudo dphys-swapfile swapoff
sudo nano /etc/dphys-swapfile
# Set CONF_SWAPSIZE=2048
sudo dphys-swapfile setup
sudo dphys-swapfile swapon
```

**When to use Pi 5:**
- ✅ Single airport installation
- ✅ Budget-conscious deployment
- ✅ Low-moderate traffic (under 500 pilots/day)
- ✅ Power efficiency matters (remote sites, solar)
- ✅ Testing/development before committing to larger hardware

**When NOT to use Pi 5:**
- ❌ Multiple airports
- ❌ High traffic expectations (1000+ pilots/day)
- ❌ Storing extensive webcam history
- ❌ Mission-critical with no redundancy
- ❌ You need guaranteed performance under all conditions

> **Bottom line:** Pi 5 works well for single-airport installations with reasonable traffic. Use quality storage, ensure good cooling, and monitor performance. For high-traffic or multi-airport deployments, use a VPS or dedicated server.

⚠️ **Security Note:** Running a public-facing server requires ongoing security:
- Keep system updated (`unattended-upgrades` recommended)
- Configure firewall (ufw or iptables)
- Monitor logs for suspicious activity
- Use fail2ban to prevent brute force attacks
- Regular backups

Install Docker:
```bash
# Install Docker (Ubuntu example)
curl -fsSL https://get.docker.com -o get-docker.sh
sudo sh get-docker.sh
sudo usermod -aG docker $USER

# Verify
docker --version
docker compose version

# Enable automatic security updates (Ubuntu)
sudo apt install unattended-upgrades
sudo dpkg-reconfigure --priority=low unattended-upgrades
```

Configure firewall:
```bash
# Install and configure UFW (Uncomplicated Firewall)
sudo apt install ufw

# Allow SSH (adjust port if you changed it)
sudo ufw allow 22/tcp

# Allow HTTP/HTTPS
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp

# Enable firewall
sudo ufw enable
sudo ufw status
```

### Step 2: DNS & Domain Setup

**You need a domain name** for production use. Internal-only testing can use IP addresses, but production requires:
- ✅ Valid domain name (e.g., myairport.com)
- ✅ DNS A records pointing to your server's public IP
- ✅ SSL certificate (HTTPS required for API and security)

One rule governs the rest of this guide: `base_domain` must be the registrable
domain (`myairport.com`), never a subdomain of it (`weather.myairport.com`).
The app serves each airport at `{airportId}.{base_domain}` and uses the apex as
the homepage; in single-airport mode the apex redirects to your airport. A
three-label `base_domain` pushes every airport URL one level deeper, and on a
`.com`, `.net`, or `.io` host it used to make the apex itself 404 as a
nonexistent airport. The router excludes the site apex from airport parsing,
but the registrable domain keeps airport URLs and wildcard DNS simple.

**Option A: Use Your Airport's Existing Domain (Recommended)**
If your airport already has a domain (e.g., myairport.com), use it as
`base_domain` directly. For an airport with identifier `k0s9`, pilots reach the
dashboard at `k0s9.myairport.com`:
```
DNS A record: @    -> YOUR_SERVER_IP   (apex homepage)
DNS A record: k0s9 -> YOUR_SERVER_IP   (one per enabled airport)
```
Enabling many airports? A wildcard record (`*.myairport.com`) covers all of
them with one entry.

**Option B: Dedicated Domain**
Register a new domain ($10-15/year) and follow the same pattern:
```
Examples:
- k0s9weather.com
- weather-k0s9.org
- jeffersoncountyairportwx.com
```

**DNS Configuration:**
```
Type: A
Name: @
Value: YOUR_SERVER_PUBLIC_IP
TTL: 3600 (1 hour)

Type: A
Name: k0s9 (or * for a wildcard)
Value: YOUR_SERVER_PUBLIC_IP
TTL: 3600

Optional AAAA records for IPv6 (same names):
Type: AAAA
Name: @ and k0s9
Value: YOUR_SERVER_IPv6 (if available)
TTL: 3600
```

**Verify DNS propagation:**
```bash
# Check DNS resolution for the apex and the airport subdomain
nslookup myairport.com
nslookup k0s9.myairport.com

# Or use dig
dig myairport.com A
dig k0s9.myairport.com A

# Both should return your server's public IP
```

DNS propagation typically takes 5-60 minutes, but can take up to 24 hours globally.

### Step 3: Clone Repository

```bash
git clone https://github.com/alexwitherspoon/aviationwx.git
cd aviationwx
```

### Step 4: Configure Your Airport

Create your configuration:
```bash
cp config/airports.json.example config/airports.json
nano config/airports.json  # or vim, etc.
```

**Single-Airport Mode Auto-Activates** when you have exactly 1 enabled airport:
- Homepage redirects to your airport dashboard
- Navigation simplified (no airport search, no browse map)
- Cleaner UI focused on your airport
- API and status pages still accessible

Example single-airport config:
```json
{
  "config": {
    "base_domain": "myairport.com",
    "default_timezone": "America/Los_Angeles"
  },
  "airports": {
    "k0s9": {
      "name": "Jefferson County International",
      "enabled": true,
      "icao": "K0S9",
      "lat": 48.0538,
      "lon": -122.8106,
      "elevation_ft": 108,
      "timezone": "America/Los_Angeles",
      
      "weather_sources": [
        {
          "type": "tempest",
          "station_id": "YOUR_STATION_ID",
          "api_key": "YOUR_TEMPEST_API_KEY"
        }
      ],
      
      "webcams": [
        {
          "name": "Runway 27",
          "url": "rtsp://camera.local/stream1",
          "type": "rtsp",
          "refresh_seconds": 60,
          "approximate_heading": 270
        }
      ]
    }
  }
}
```

See [Guide 12](12-submit-an-airport-to-aviationwx.md) for details on weather source and camera configuration.

### Step 5: Start the Platform

The self-host stack puts nginx in front of the web container (Apache + PHP).
nginx serves `docker/nginx.conf`, proxies everything to the app at `web:80`,
and clears the web container's own port mapping so nothing bypasses the proxy.

```bash
cd docker
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml up -d --build
```

`--build` matters on the first run and after pulling new code; the build takes
a few minutes. After that, plain `up -d` is enough.

The stack serves plain HTTP on port 80. Once DNS points at your server, the
apex serves the homepage and redirects to your airport dashboard, e.g.
`http://k0s9.myairport.com`:

- **Single airport:** the apex redirects to your airport dashboard
- **API docs:** `http://myairport.com/api/docs`
- **Status:** `http://myairport.com/status.php`

**Embeds:** the iframe embed works as soon as the stack is up, e.g.
`/?embed&render=1&airport=kspb&style=card`. The web component (`widget.js`)
reads weather through the Public API, which ships disabled. To use it, set
`config.public_api.enabled` to `true` in `config/airports.json` and recreate
the web container (Option 2 Step 1 below has the commands). See
[docs/EMBED.md](https://github.com/alexwitherspoon/aviationwx/blob/main/docs/EMBED.md);
federation (Option 2 below) enables the same setting.

> `make up` and `make dev` start a local development stack
> (`docker/docker-compose.local.yml`) with no nginx and no airports.json
> mount. Use those for tinkering on a laptop; use the stack above for a real
> deployment.

⚠️ **Security Checklist Before Going Public:**
- [ ] Firewall configured (only ports 22, 80, 443 open)
- [ ] SSL certificate installed and working (Step 6)
- [ ] All default passwords changed
- [ ] Automatic security updates enabled
- [ ] Fail2ban installed (optional but recommended)
- [ ] Server logs monitoring set up
- [ ] Backup strategy in place

### Step 6: Enable HTTPS

Let's Encrypt is free and certbot ships in the web image. The nginx template
proxies `/.well-known/acme-challenge/` to the app, so webroot validation
works without downtime. HTTPS matters for production and is required for
federation.

**1. Mount the certificate directory and open port 443.** Certbot writes to
`/etc/letsencrypt` inside the container, and that path is ephemeral. In
`docker/docker-compose.selfhost.yml`, uncomment the two `/etc/letsencrypt`
volume lines (one under `web`, one under `nginx`) and the `443:443` port line
under `nginx`.

**2. Recreate the containers.** Editing the compose file does not touch the
running containers, and `exec` does not re-apply YAML. Recreate now so the
mounts and the 443 port are in place before certbot runs:

```bash
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml up -d
```

**3. Issue the certificate.** From the `docker/` directory:

```bash
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml exec web \
  certbot certonly --webroot -w /var/www/html \
  -d myairport.com -d k0s9.myairport.com \
  --email you@example.com --agree-tos --no-eff-email -n
```

One `-d` per hostname you serve: the apex plus every airport subdomain pilots
will visit. Certbot names the certificate directory after the first `-d`, so
this example lands in `/etc/letsencrypt/live/myairport.com/`.

**4. Turn on TLS in nginx.** Edit `docker/nginx.conf`:

- Set `server_name` on the port 80 block to your domain (it defaults to `_`).
- Uncomment the 443 server block at the bottom. It points at
  `/etc/letsencrypt/live/myairport.com/` and sets `server_name myairport.com
  *.myairport.com;`; adjust both to your domain.
- The 443 block is a stub: move the security headers, exploit blocks, API
  routing, and proxy locations from the 80 block into it.
- Strip the 80 block back to ACME plus a redirect. Remove every other
  location (API routing, `.php` pages, widget assets, the catch-all proxy) so
  nothing but validation and the redirect answers on plaintext HTTP:

```nginx
    location / {
        return 301 https://$host$request_uri;
    }
```

The API takes partner keys in an `X-API-Key` header, and that header must not
travel in the clear. Point API clients at `https://` URLs directly: the
redirect catches clients that hit HTTP, but a key already sent over HTTP is
exposed no matter what nginx answers after.

**5. Restart nginx.** Bind-mounted config edits are invisible to `up -d`;
it only recreates containers when the compose file itself changes. Restart
nginx so it loads the new config:

```bash
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml restart nginx
```

If nginx fails to start after a config edit, the container exits; check
`docker compose -f docker-compose.yml -f docker-compose.selfhost.yml logs
nginx` for the syntax error. The certificate mounts are already in place
from substeps 1 and 2 above.

**6. Renew.** Certificates last 90 days and renew well before that. Webroot
renewal needs nginx up, which it is, so a cron entry is enough:

```bash
crontab -e
```

Add (adjust the path; if cron cannot find docker, use `which docker` and the
full binary path):

```
17 3 * * * cd /path/to/aviationwx/docker && docker compose -f docker-compose.yml -f docker-compose.selfhost.yml exec -T web certbot renew --quiet --no-eff-email && docker compose -f docker-compose.yml -f docker-compose.selfhost.yml exec -T nginx nginx -s reload
```

`certbot renew` only swaps certificates on disk; nginx serves the old ones
from memory until reloaded, so the chain ends with `nginx -s reload`.
`--quiet` suppresses certbot's output, and cron mails a job only when it
produces output, so a healthy renewal stays silent. On a host with no MTA
nothing is mailed, so a failed renewal passes quietly until the cert
expires. Check renewal health with `docker compose -f docker-compose.yml
-f docker-compose.selfhost.yml exec web certbot certificates`, which reads
the durable `/etc/letsencrypt` mount. Certbot's log inside the web container
is not on a mounted volume and is lost on recreate, so don't rely on it.

### Step 7: Traffic & Performance Optimization

**Monitor traffic and performance:**
```bash
# Check current connections
netstat -an | grep :443 | wc -l

# Monitor bandwidth usage
sudo apt install vnstat
vnstat -l  # Live traffic

# Check Docker container resources
docker stats

# View access logs
docker compose logs web | grep "GET /api"
```

**Traffic estimation:**
- **Low traffic** (10-50 pilots/day): 1-5GB/month, 2GB RAM sufficient
- **Medium traffic** (100-500 pilots/day): 10-50GB/month, 4GB RAM recommended
- **High traffic** (1000+ pilots/day): 100-500GB/month, 8GB+ RAM, consider CDN

**Optimization for high traffic:**

1. **Enable CDN (CloudFlare free tier):**
   - Caches images globally
   - Reduces bandwidth costs
   - DDoS protection included
   - SSL included

2. **Optimize image sizes:**
   ```json
   {
     "webcam_variant_heights": [360, 720, 1080],
     "webcam_generate_webp": true  // 30% smaller than JPEG
   }
   ```

3. **Add Redis caching (optional):**
   ```yaml
   services:
     redis:
       image: redis:7-alpine
       restart: unless-stopped
   ```

4. **Rate limiting:**
   - Already built-in for API endpoints
   - Adjust in `config/airports.json` if needed

### Step 8: Production Setup & Hardening

**Additional security measures:**

```bash
# Install fail2ban (prevent brute force)
sudo apt install fail2ban
sudo systemctl enable fail2ban
sudo systemctl start fail2ban

# Configure SSH key-only authentication
sudo nano /etc/ssh/sshd_config
# Set: PasswordAuthentication no
# Set: PermitRootLogin no
sudo systemctl restart sshd

# Set up log monitoring
sudo apt install logwatch
sudo logwatch --detail Med --range today --mailto your@email.com
```

**Backup strategy:**
```bash
# Backup config and data
mkdir -p /backup
cp -r /path/to/aviationwx/config /backup/
cp -r /path/to/aviationwx/cache /backup/

# Automated daily backups (cron)
0 2 * * * rsync -av /path/to/aviationwx/config /backup/
```

**Monitoring recommendations:**
- **Uptime monitoring:** UptimeRobot (free), Pingdom, or StatusCake
- **Server monitoring:** Netdata, Prometheus + Grafana
- **Log aggregation:** Loki, or cloud provider's log service
- **Alerts:** Set up email/SMS for downtime or errors

See [docs/DEPLOYMENT.md](https://github.com/alexwitherspoon/aviationwx/blob/main/docs/DEPLOYMENT.md) for additional production deployment details.

---

## Option 2: Self-Hosting + Federation

**Use case:** Control your own infrastructure but share data with aviationwx.org for pilot discovery

### Prerequisites
- Self-hosting working (Option 1 above) ✅
- **Domain name pointing to your server** ✅
- **SSL certificate installed and working** ✅
- **Public API enabled** (see below)
- **Server accessible from internet** (ports 80/443 open)
- **Sufficient bandwidth** for API requests (see traffic estimates above)

### Step 1: Enable Public API

Update your `config/airports.json`:
```json
{
  "config": {
    "public_api": {
      "enabled": true,
      "version": "1",
      "rate_limits": {
        "partner": {
          "requests_per_minute": 500,
          "requests_per_hour": 5000,
          "requests_per_day": 50000
        }
      }
    }
  }
}
```

Recreate `web` so it re-reads the file (from the `docker/` directory). An
editor can replace `airports.json` with a new file, and the container's
single-file bind mount keeps the old inode until the container is
recreated; a plain `up -d` or `restart` will not do it. Restart nginx too:
it cached the old `web` address at startup and would serve 502s (see Common
Issues).
```bash
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml up -d --force-recreate web
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml restart nginx
```

### Step 2: Create Federation API Key

Add a partner API key for aviationwx.org:
```json
{
  "config": {
    "public_api": {
      "partner_keys": {
        "ak_live_federated_k0s9_UNIQUE123": {
          "name": "AviationWX.org Main Platform",
          "contact": "federated@aviationwx.org",
          "enabled": true,
          "tier": "partner",
          "created": "2026-01-09",
          "notes": "Federation with main platform"
        }
      }
    }
  }
}
```

**Generate a unique key:** Use a secure random generator, format: `ak_live_federated_{airport}_{random}`

### Step 3: Test Your API

Verify your API is accessible:
```bash
# Test weather endpoint
curl https://myairport.com/api/v1/airports/k0s9/weather

# Test with API key
curl -H "X-API-Key: ak_live_federated_k0s9_UNIQUE123" \
     https://myairport.com/api/v1/airports/k0s9/weather

# Test webcam endpoint (latest image for camera 0)
curl -H "X-API-Key: ak_live_federated_k0s9_UNIQUE123" \
     https://myairport.com/api/v1/airports/k0s9/webcams/0/image \
     > test.jpg
```

### Step 4: Request Federation

Email `contact@aviationwx.org` with:
- **Subject:** "Federation Request - [Your Airport]"
- **Airport identifier:** (ICAO/FAA/IATA)
- **Your API base URL:** `https://myairport.com`
- **Federation API key:** (the key you generated above)
- **What you want to share:** Weather only, webcams only, or both
- **Local steward contact:** (for technical issues)

Include confirmation that:
- ✅ Your API is publicly accessible with SSL (HTTPS)
- ✅ DNS resolves correctly to your server
- ✅ Firewall allows incoming traffic on ports 80/443
- ✅ You understand federated data will appear on aviationwx.org
- ✅ You can revoke the API key anytime to stop sharing
- ✅ You'll maintain reasonable uptime (>95% recommended)
- ✅ You have sufficient bandwidth for API requests
- ✅ Your server has security hardening in place

### Step 5: What Happens Next

After review, the main platform will add your airport as a federated source:

**On aviationwx.org:**
```json
{
  "airports": {
    "k0s9": {
      "name": "Jefferson County International",
      "federated": true,
      "federated_source": "https://myairport.com",
      
      "weather_sources": [
        {
          "type": "aviationwx_api",
          "base_url": "https://myairport.com",
          "airport_id": "K0S9"
        }
      ],
      
      "webcams": [{
        "name": "Runway 27",
        "type": "aviationwx_api",
        "base_url": "https://myairport.com",
        "api_key": "ak_live_federated_k0s9_UNIQUE123"
      }]
    }
  }
}
```

Your airport will appear on:
- `https://airports.aviationwx.org` (map view)
- `https://k0s9.aviationwx.org` (dashboard page)

**But your self-hosted install remains independent:**
- `https://myairport.com` still works
- You control when to share data
- Revoke API key anytime to stop federation

---

## Federation Architecture Details

### How It Works

1. **Your server processes data locally:**
   - Fetches from your cameras/weather stations
   - Processes images, calculates derived fields
   - Caches locally for fast access
   - Exposes via public API

2. **Main platform fetches periodically:**
   - Calls your API endpoints (respecting rate limits)
   - Validates data age and quality (weather observations older than 10 minutes are rejected)
   - Falls back to other sources if your server is offline
   - Uses circuit breaker to prevent repeated failures

3. **Data flow is one-way:**
   - Main platform pulls from you
   - No writes to your system
   - No persistent connections
   - API key authenticates requests

### Security & Privacy

**Infrastructure Security:**
- **Firewall:** Only ports 22 (SSH), 80 (HTTP), 443 (HTTPS) open
- **SSL/TLS:** HTTPS required for all production traffic
- **Updates:** Automatic security updates enabled
- **Fail2ban:** Prevents brute force attacks (recommended)
- **SSH:** Key-only authentication, no password login
- **Monitoring:** Log monitoring and alerts configured

**Authentication:**
- Partner API keys identify and authorize requests
- Rate limiting prevents abuse
- Keys can be revoked instantly
- No shared secrets exposed in URLs

**Data Validation:**
- Main platform validates all responses
- Rejects stale data (>10 min old for weather)
- Sanity checks on values
- Fails gracefully (shows "---" not bad data)

**Circuit Breaker:**
- If your API fails repeatedly, requests pause
- Prevents cascade failures
- Auto-resumes when service recovers

**What's Shared:**
- Only what you explicitly expose via API
- Weather observations (if you enable weather endpoint)
- Processed webcam images (if you enable webcam endpoint)
- No raw data, credentials, or config files

**What's NOT Shared:**
- Camera stream URLs or credentials
- Weather station API keys
- Server logs or metrics
- User preferences or tracking data

---

## Maintenance & Operations

### Monitoring Your Install

Check health over your public HTTPS hostname (after Step 6; on plain HTTP
port 80 these requests only reach the ACME location and the redirect):
```bash
# System status
curl https://myairport.com/status.php

# Weather data freshness (needs the Public API enabled, Option 2 Step 1)
curl https://myairport.com/api/v1/airports/k0s9/weather

# Recent logs (from the repo root)
docker compose -f docker/docker-compose.yml -f docker/docker-compose.selfhost.yml logs --tail=100
```

### Common Issues

Commands below run from the repo root.

**Problem:** 502 or 504 after an update or container restart
```bash
# nginx resolves "web" once at startup and caches that IP. If the web
# container was recreated onto a new IP, nginx keeps sending traffic to the
# dead one until it restarts.
docker compose -f docker/docker-compose.yml -f docker/docker-compose.selfhost.yml restart nginx
```

**Problem:** Webcams not updating
```bash
# Check fetch logs
docker compose -f docker/docker-compose.yml -f docker/docker-compose.selfhost.yml logs web | grep webcam

# Manual fetch test: one camera, by airport id and camera index.
# Exit 0 means fetched; 2 means skipped (fresh cache or circuit breaker),
# which is not a failure.
docker compose -f docker/docker-compose.yml -f docker/docker-compose.selfhost.yml exec web php scripts/unified-webcam-worker.php --single k0s9 0
```

**Problem:** Weather data stale
```bash
# Check weather logs
docker compose -f docker/docker-compose.yml -f docker/docker-compose.selfhost.yml logs web | grep weather

# Verify API key
curl "https://api.tempest.earth/...?token=YOUR_KEY"
```

**Problem:** High memory usage
```bash
# Restart the web container (from the `docker/` directory). `up -d` is a
# no-op when nothing changed; `restart` always cycles the process.
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml restart web

# Check image processing limits
# Edit config/airports.json: webcam_variant_heights
```

### Updates

```bash
# Pull latest code
git pull origin main

# Rebuild and restart (from the `docker/` directory)
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml up -d --build

# nginx caches the web container's IP at startup, so restart it too after
# web is recreated onto a new one, or it serves 502s (see Common Issues)
docker compose -f docker-compose.yml -f docker-compose.selfhost.yml restart nginx

# Check for breaking changes
cat CHANGELOG.md  # If we add one
```

### Stopping Federation

To stop sharing data with main platform:

**Option A - Disable API key:**
```json
{
  "config": {
    "public_api": {
      "partner_keys": {
        "ak_live_federated_k0s9_UNIQUE123": {
          "enabled": false
        }
      }
    }
  }
}
```

**Option B - Remove key entirely:**
Delete the key from config, then email `contact@aviationwx.org` to remove from main platform.

**Option C - Disable API:**
```json
{
  "config": {
    "public_api": {
      "enabled": false
    }
  }
}
```

Your local install continues working normally.

---

## Cost Estimates

### Self-Hosting Costs

**Monthly recurring:**
- **VPS/Cloud Server:** $5-50/month
  - Typical 2GB VPS: ~$12/month at many providers (pricing varies)
  - Linode Nanode: $5/month (1GB RAM, 1TB transfer, tight but works)
  - AWS t3.small: ~$15/month (2GB RAM, pay for bandwidth)
  - Hetzner CX21: €5.8/month (~$6.50, 3GB RAM, 20TB transfer)
  - Vultr: $6/month (1GB RAM, 1TB transfer)
  
- **Raspberry Pi 5 (one-time hardware, ongoing ISP):**
  - Pi 5 8GB: $80
  - Case with cooling: $15-25
  - NVMe HAT + SSD: $40-60 (or quality SD card: $20-30)
  - Power supply: $12
  - **Total hardware:** ~$150-180 one-time
  - **ISP static IP:** $5-15/month (if not included)
  - **Power:** ~$1-2/month (very low)
  
- **Domain:** $1-2/month ($12-24/year)
  - .com domains: ~$12-15/year
  - .org domains: ~$12-15/year
  - Subdomain of an existing domain: Free, but base_domain must be a registrable domain
  
- **Bandwidth:** 
  - Usually included in VPS (50GB-1TB+)
  - Overages: $0.01-0.10 per GB
  - CloudFlare CDN: Free (unlimited bandwidth)

- **Static IP:** Included with most VPS
  - Home ISP static IP: $5-15/month extra (if available)

**One-time:**
- Setup time: 4-8 hours (first time)
- SSL certificate: Free (Let's Encrypt)
- Initial hardware (if self-hosting at home): $200-1000

**Total: ~$10-60/month** depending on:
- Server choice (VPS vs Pi 5 + ISP)
- Traffic volume (CDN helps)
- Domain (new vs subdomain)
- Location (home vs cloud)

**Pi 5 total cost:** ~$150-180 hardware + $5-15/month ISP static IP + $1-2/month domain = **~$8-20/month** after initial hardware investment. Most cost-effective for long-term use (breaks even vs VPS in 3-4 months).

### Shared Network (Guide 12)

**Monthly recurring:**
- **Cost:** $0 (free for airports)
- **Maintenance:** None (handled by platform)

**One-time:**
- Submit airport info: 30-60 minutes
- Equipment already set up per previous guides

---

## Getting Help

**Self-hosting questions:**
- [docs/LOCAL_SETUP.md](https://github.com/alexwitherspoon/aviationwx/blob/main/docs/LOCAL_SETUP.md) - set up a local copy for development and testing
- [docs/DEPLOYMENT.md](https://github.com/alexwitherspoon/aviationwx/blob/main/docs/DEPLOYMENT.md) - deploy to a production server
- [docs/FEDERATION_ARCHITECTURE.md](https://github.com/alexwitherspoon/aviationwx/blob/main/docs/FEDERATION_ARCHITECTURE.md) - how self-hosted airports federate into the main platform
- GitHub Issues: https://github.com/alexwitherspoon/aviationwx/issues

**Federation questions:**
- Email: `contact@aviationwx.org`
- Include your airport ID and base URL
- Describe what's not working (with logs if possible)

**Contributing:**
- Found a bug? Open a GitHub issue
- Want a feature? Propose it on GitHub
- Fixed something? Submit a pull request

---

## Summary

**Self-Hosting:**
- ✅ Full control over data and infrastructure
- ✅ Works independently of main network
- ✅ Privacy and compliance control
- ⚠️ Requires technical skills (Linux, Docker, DNS, SSL)
- ⚠️ Server costs ($10-60/month typically)
- ⚠️ Ongoing maintenance responsibility
- ⚠️ Must handle security, backups, monitoring
- ⚠️ Need public IP, domain, bandwidth

**Federation:**
- ✅ Best of both worlds: control + discovery
- ✅ Participate in network without vendor lock-in
- ✅ Pilots find your airport on main platform
- ✅ Redundancy (both sites work independently)
- ⚠️ Requires public API and SSL setup
- ⚠️ Must maintain >95% uptime for good experience
- ⚠️ Additional security considerations (public-facing)

**Most airports:** Use [Guide 12](12-submit-an-airport-to-aviationwx.md) to join shared network directly.

**Advanced users:** Self-host for complete control, federate for pilot discovery.

**Infrastructure requirements matter:** If you don't have experience with public web hosting, DNS, SSL certificates, and server security, the shared network is a better choice.

**Need help deciding?** Email `contact@aviationwx.org` and we'll help you pick the best path for your airport.
