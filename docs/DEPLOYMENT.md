# Deployment Guide

AviationWX runs as a single Docker container. It serves the airport dashboard, its subdomains, the API, and the embed widget for one airport, or a small group of airports, from a domain you control. This guide covers getting that container running: creating the config, starting it, and putting your own TLS edge in front of it.

The container speaks plain HTTP on port 80. It does not ship an nginx layer, TLS termination, or a deploy pipeline. You bring the DNS, a reverse proxy for HTTPS, and the `airports.json` holding your API keys.

## Table of Contents

1. [What you are deploying](#what-you-are-deploying)
2. [Prerequisites](#prerequisites)
3. [Quick start](#quick-start)
4. [Configuration](#configuration)
5. [Ports and networking](#ports-and-networking)
6. [Running behind your own edge](#running-behind-your-own-edge)
7. [Scheduler and cron](#scheduler-and-cron)
8. [Maintenance](#maintenance)
9. [Troubleshooting](#troubleshooting)
10. [Security notes](#security-notes)

## What you are deploying

One container (`aviationwx-web`) runs everything:

- The Apache + PHP app: dashboard, airport subdomains, status page, sitemap, and the internal and public APIs.
- The scheduler daemon: refreshes weather, webcam, and NOTAM data. It starts automatically when the container boots.
- Cron: runs the per-minute jobs (scheduler health, push-webcam processing, cache permission repair).
- Opt-in camera upload services (FTP/FTPS through ProFTPD, SFTP through sshd). These only start when a configured camera is a push camera.

Cache, logs, and the SFTP chroot live inside the container or on an ephemeral host mount. There is no host cron to install and no log directory to create.

## Prerequisites

- A Linux host. 1 GB RAM and 1 vCPU is a practical floor for a single airport.
- Docker Engine with the Compose v2 plugin (v2.20.0 or newer).
- A domain you control, with DNS access for the apex and a wildcard (`*.example.com`) so airport subdomains resolve.
- PHP CLI on the host, only for `make config-example` to generate the bridge API key. See [Quick start](#quick-start).
- Your `airports.json`: the airport list plus API keys for your weather sources. It is never committed.

## Quick start

```bash
# 1. Clone and enter the repository
git clone https://github.com/alexwitherspoon/aviationwx.git
cd aviationwx

# 2. Create the config file from the example
make config-example

# 3. Edit it: set base_domain to your domain, add your airports and API keys.
#    See the Configuration Guide for every field.
${EDITOR:-nano} config/airports.json

# 4. Build the image and start the container (the first build takes a few minutes)
docker compose up -d --build

# 5. Verify
docker compose ps                         # web should report "healthy"
curl -I  http://localhost:8080            # 200 (default APP_PORT)
curl    http://localhost:8080/health.php  # health endpoint
```

`make config-example` needs PHP CLI to generate a fresh `bridges[].api_key`. Without PHP, copy the example by hand; mock mode works with the placeholder key:

```bash
cp config/airports.json.example config/airports.json
```

If you run `docker compose up` before `config/airports.json` exists, Docker creates the mount source as an empty directory and the container refuses to start: the entrypoint exits 1 and prints the fix. Create the file first. `make config-example` detects that case and tells you how to clear it.

## Configuration

`config/airports.json` is the single source of truth. It is bind-mounted read-only into the container, and the app fails fast if it is missing. The fields that matter most for deployment:

- `base_domain`: your domain, for example `example.com`. Airport subdomains, the sitemap, and canonical URLs are all derived from it. Nothing is hardcoded to a particular domain.
- `airports`: the airport or airports you serve, each with its identifier and data sources.
- API keys for your weather sources, NOTAM provider, and any cloud layer.

The scheduler picks up `airports.json` changes automatically. Restart the container if you want to be sure:

```bash
docker compose restart web
```

Full field reference: [Configuration Guide](CONFIGURATION.md). For the self-hosting decision, hardware sizing, and federation, see [Guide 14](../guides/14-self-hosting-and-federation.md).

## Ports and networking

### Application port

The root compose publishes the app through `APP_PORT` (default `8080`), mapped to container port 80 where Apache listens by default:

```yaml
ports:
  - "${APP_PORT:-8080}:80"
```

Set `APP_PORT` in your environment or a `.env` file to change the host port. A reverse proxy on the same host forwards to the published port, `http://127.0.0.1:8080` by default.

By default the published port is reachable on every host interface. If you want the app reachable only through your reverse proxy, bind the published port to loopback in the compose mapping:

```yaml
ports:
  - "127.0.0.1:${APP_PORT:-8080}:80"
```

### Advanced: moving the Apache bind

`APACHE_LISTEN_ADDR` changes where Apache binds inside the container. Leave it unset for the common case above. It is an advanced knob for host-network deployments or binding a specific interface:

- Unset (default): all interfaces, port 80.
- `APACHE_LISTEN_ADDR=9090`: a bare port listens on all interfaces at 9090.
- `APACHE_LISTEN_ADDR=127.0.0.1:8080`: loopback only. This suits a container that shares a network namespace with your proxy, such as `network_mode: host`, where the proxy reaches `127.0.0.1:8080` directly.

If you move Apache off container port 80, update the container side of the compose mapping (the number after the colon) so it matches the new port. The container healthcheck probes whichever port the entrypoint recorded, so it stays accurate. Environment changes take effect on the next `docker compose up -d`, which recreates the container.

### Camera upload ports (optional)

If your cameras push uploads to this site, publish the upload ports. They are commented out in the root compose by default, so a dashboard-only deployment does not open them:

```yaml
# - "12121:2121"  # FTP / FTPS control
# - "12222:2222"  # SFTP
```

FTP passive mode needs its port range published as well. Set `config.network_ports.ftp_passive_min` and `ftp_passive_max` in `airports.json`, then map the same range here. Open these ports in your firewall only for the hosts that will upload. The in-container ProFTPD/SSHD cluster only starts when a configured camera is a push camera.

## Running behind your own edge

The container serves plain HTTP. Put a reverse proxy in front of it for TLS and public access, and point the proxy at the published app port (`http://127.0.0.1:8080` by default). The proxy should:

1. Terminate TLS for your apex and wildcard.
2. Forward the original `Host` so the app can resolve airport subdomains.
3. Forward `X-Forwarded-For` so the rate limiter sees the real client.

### TLS

Issue a certificate that covers `example.com` and `*.example.com`. A wildcard needs a DNS-01 challenge. Certbot with your DNS provider's plugin, or Caddy with a DNS challenge plugin, both work. The container does not manage certificates.

### Reverse proxy examples

nginx:

```nginx
server {
    listen 443 ssl;
    server_name example.com *.example.com;

    ssl_certificate     /etc/letsencrypt/live/example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;

    location / {
        proxy_pass http://127.0.0.1:8080;  # your APP_PORT if you changed it
        proxy_set_header Host              $host;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}

server {
    listen 80;
    server_name example.com *.example.com;
    return 301 https://$host$request_uri;
}
```

Caddy, which obtains and renews certificates automatically:

```
example.com, *.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

### Real client IP

The rate limiter reads `X-Forwarded-For`, so forwarding that header is what makes rate limiting correct behind a proxy.

Application logs record `REMOTE_ADDR`, which behind a proxy is the proxy's address, not the client's. If you need the real client IP in those logs, enable Apache's `mod_remoteip` so it rebuilds `REMOTE_ADDR` from the forwarded header. The image does not enable the module by default, so you add it through an Apache config in the container, for example a thin image derived from this one:

```apache
RemoteIPHeader X-Forwarded-For
RemoteIPInternalProxy <proxy-address>
```

Set `RemoteIPInternalProxy` to the address your proxy connects from: `127.0.0.1` when the proxy shares the container's network namespace, otherwise the Docker gateway or the proxy container's address on your network. Trust only your own proxy here, and make sure your edge sets the client address rather than passing a client-supplied `X-Forwarded-For` through unchanged, so a client cannot spoof it. See the Apache `mod_remoteip` documentation for the full directive set.

### Embeds and Content Security Policy

The embed widget is loaded in iframes on other sites. If your site, or a proxy in front of it, sets a Content Security Policy or framing headers, allow the origins that embed you. The directives and examples live in the [Embed Guide](EMBED.md#content-security-policy-csp).

## Scheduler and cron

The scheduler daemon starts automatically when the container boots; there is no host-side setup. It refreshes weather, webcam, and NOTAM data on the intervals you configure, reloads config changes without a restart, and the in-container cron keeps it running and processes push-webcam uploads.

To confirm it is running:

```bash
docker compose exec web ps aux | grep -i scheduler
curl http://localhost:8080/status.php
```

## Maintenance

### Updating

```bash
cd aviationwx
git pull
docker compose up -d --build
```

The rebuild picks up code changes. `config/airports.json` is not touched by an update.

### Logs

Logs live inside the container under `/var/log/aviationwx/` and rotate daily (one compressed rotated file kept, no size cap):

```bash
# Application log (JSON Lines)
docker compose exec web tail -f /var/log/aviationwx/app.log

# Apache access and error
docker compose exec web tail -f /var/log/aviationwx/apache-access.log
docker compose exec web tail -f /var/log/aviationwx/apache-error.log
```

Container stdout and stderr (Apache in the foreground, scheduler, cron) are captured by the compose `json-file` driver (10 MB x 10 files) and are available with:

```bash
docker compose logs -f web
```

These paths are inside the container. If you want logs to survive container removal or to ship them elsewhere, mount a volume over `/var/log/aviationwx` or collect stdout with your proxy or log stack. See the [Operations Guide](OPERATIONS.md) for monitoring detail.

### Backups

Back up `config/airports.json`. It holds your API keys and is the only stateful file you own:

```bash
cp config/airports.json ~/airports.json.backup
```

The cache (`/tmp/aviationwx-cache` by default) is ephemeral and rebuilds from your sources; you do not need to back it up.

### Disk cleanup

There is no bundled cleanup cron. Reclaim Docker disk manually when you need to:

```bash
docker system prune -f   # stopped containers, unused networks, dangling images
docker builder prune -f  # build cache
```

## Troubleshooting

### Container will not start

The most common cause is a missing or malformed `config/airports.json`. If Docker created the mount source as a directory (because the file was absent at the first `up`), the entrypoint exits 1 and prints the fix:

```bash
docker compose logs web
# Remove the directory Docker created, then recreate the file:
sudo rm -rf config/airports.json
make config-example
docker compose up -d
```

### Health and readiness

```bash
docker compose ps                       # HEALTH column
curl http://localhost:8080/health.php   # health check
curl http://localhost:8080/ready.php    # readiness: config and cache dirs
```

### DNS

Airport subdomains resolve through the wildcard record. Confirm the apex and a subdomain point at your host:

```bash
dig example.com +short
dig kspb.example.com +short
```

### Missing webcam images

```bash
# Cron is running inside the container
docker compose exec web ps aux | grep -i cron

# Webcam cache layout: webcams/{airport}/{cam}/{YYYY-MM-DD}/{HH}/*.jpg
docker compose exec web ls -R /var/www/html/cache/webcams
```

### Camera uploads not arriving

Uploads need the FTP/FTPS/SFTP ports published and open (see [Camera upload ports](#camera-upload-ports-optional)) and a configured push camera. Check the upload services inside the container and the SFTP chroot permissions covered in the [Operations Guide](OPERATIONS.md).

## Security notes

- `config/airports.json` holds API keys. Keep it out of version control, mount it read-only (the compose already does), and back it up securely.
- Publish upload ports only if you have push cameras, and firewall them to the uploading hosts.
- Keep the host and Docker updated, and rebuild the image regularly to pick up base-image patches.
- Terminate TLS at your edge and redirect HTTP to HTTPS there.

See the [Security Guide](SECURITY.md) for the full picture.

## Next Steps

- Add more airports and tune refresh intervals: [Configuration Guide](CONFIGURATION.md)
- Wire up monitoring and alerts: [Operations Guide](OPERATIONS.md)
- Embed a widget on your site: [Embed Guide](EMBED.md)
- Understand the self-hosting and federation trade-offs: [Guide 14](../guides/14-self-hosting-and-federation.md)
- Run a local development server: [Local Setup](LOCAL_SETUP.md)