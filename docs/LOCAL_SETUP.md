# Local Development Setup

Complete guide for setting up AviationWX.org for local development and testing.

## Prerequisites

- **Docker Desktop** (Mac/Windows) or **Docker + Docker Compose** (Linux).
  Docker Compose v2.20.0 or newer: the root `docker-compose.yml` entry point
  uses `include:`. Check yours with `docker compose version`.
- **Git** installed
- **PHP CLI** for `make config-example` and `make config-check`
  (Debian/Ubuntu: `sudo apt install php-cli`, macOS: `brew install php`).
  The app itself runs inside the container; these two host-side scripts are
  what need PHP. `make config-example` prints a manual fallback if PHP is
  missing, but the fallback path cannot run `make config-check`.
- **Text editor** for configuration files

## Entry Points

Two Docker entry points, two different jobs:

- **Root compose** (`docker compose up` from the repo root): the quick
  self-host path. It includes `docker/docker-compose.yml`, builds the image,
  and mounts `config/airports.json` into the container. Create that file
  first with `make config-example`; if it is missing, Docker creates the
  mount source as an empty directory and the container refuses to start.
- **Makefile flows** (`make up`, `make dev`): the local development stack
  with its own project names (`aviationwx-local`). Live-reload source
  mounts come from the optional override file (Option B below); without
  it, the flows run the built image as-is.

Do not run the root compose on a host that already runs the production
stack: both share the `aviationwx` project, container, and image names, and
compose would treat the running prod container as part of this project.

## Quick Start

There are two setup paths, depending on whether you want mock data or real API keys:

### Option A: With Mock Data (Contributors)

For developers who want to work on the code without real API keys:

```bash
# 1. Clone the repository
git clone https://github.com/alexwitherspoon/aviationwx.git
cd aviationwx

# 2. Copy example config (mock mode auto-activates)
make config-example
# Or manually: cp config/airports.json.example config/airports.json

# 3. Build and start the app (serves on http://localhost:8080)
docker compose up
```

**Mock mode** automatically activates because the example config contains `test_` API keys and `example.com` URLs. In mock mode:
- Weather data returns simulated values
- Webcams display placeholder images with airport ID
- All UI features work for development
- No real API calls are made

The root compose runs the built image, so code changes need a rebuild. For
live reload while editing, see the Makefile flows under Entry Points above.

### Option B: With Real API Keys

For developers who have real API keys and want live data instead of mock:

```bash
# 1. Clone the repository
git clone https://github.com/alexwitherspoon/aviationwx.git
cd aviationwx

# 2. Copy and configure the override file
cp docker/docker-compose.override.yml.example docker/docker-compose.override.yml
```

Keep your real `airports.json` (and partner logos, if you have them) in a directory outside the repo, then edit `docker-compose.override.yml` to mount them:

```yaml
services:
  web:
    volumes:
      # ... (keep existing source mounts) ...
      # Add your config mounts:
      - /path/to/your/aviationwx-config/airports.json:/var/www/html/secrets/airports.json:ro
      - /path/to/your/aviationwx-config/partner-logos:/var/www/html/partner-logos:ro
    environment:
      - CONFIG_PATH=/var/www/html/secrets/airports.json
```

```bash
# 3. Start development server
make dev
```

This setup uses your real API keys, real webcam sources, and partner logos. Luminance metadata for contrast-aware partner tiles is written to the writable cache (`cache/partners/lum/`), not beside files on the read-only `partner-logos` mount.

### Verify Your Setup

```bash
# Check configuration status
make config-check

# Expected output for mock mode:
# Config file: /path/to/config/airports.json
# Test mode: NO
# Mock mode: YES (external services will be mocked)
# Production: NO
# Airports: 6 (kspb, kczk, kpfc, cust, 2id3...)
```

If your config includes push cameras, you can validate the ProFTPD upload daemon after containers are running:

```bash
make up
# The override file is optional (gitignored); include it only when present,
# the same way the Makefile's compose targets do.
OVERRIDE=""
[ -f docker/docker-compose.override.yml ] && OVERRIDE="-f docker/docker-compose.override.yml"
docker compose -f docker/docker-compose.local.yml $OVERRIDE exec -T web \
  php /var/www/html/scripts/sync-push-config.php
make validate-upload
```

See [Testing Guide](TESTING.md#upload-daemon-validation-proftpd) for what the gate checks.

## Access the Application

Visit in your browser:
- Homepage: http://localhost:8080
- Airport page: http://localhost:8080/?airport=kspb

## Available Commands

```bash
make help        # Show all available commands
make init        # Create .env from config/env.example
make config      # Generate config from .env
make build       # Build Docker images
make up          # Start containers
make down        # Stop containers
make restart     # Restart containers (quick restart)
make restart-env # Restart and recreate containers (picks up env var changes)
make logs        # View logs (Ctrl+C to exit)
make shell       # Open shell in container
make test        # Test the application
make test-docker # Unit suite in Docker, layered on the prod image (see TESTING.md)
make test-docker-http # Server-backed tests in the isolated stack (see TESTING.md)
make validate-upload  # ProFTPD PASV/EPSV gate (see TESTING.md)
make clean       # Remove containers and cleanup
```

## Configuration Files

| File | Purpose | Git Tracked? |
|------|---------|--------------|
| `.env` | Your local environment config | ❌ No (.gitignore) |
| `config/env.example` | Template environment configuration | ✅ Yes |
| `config/airports.json.example` | Template airport configuration | ✅ Yes |
| `config/airports.json` | Your airport config with API keys | ❌ No (.gitignore) |

## Development Workflow

### Starting Development

```bash
# First time setup
make init            # Create .env
make config          # Generate configs
make up              # Start Docker

# Daily development
make up              # Start containers
make logs            # Watch logs

# When done
make down            # Stop containers
```

### Testing Changes

```bash
# After making code changes
make restart              # Quick restart (for code changes)

# After changing environment variables in docker-compose.local.yml
make restart-env           # Recreate containers to pick up env var changes

# Or rebuild if Dockerfile changed
make build && make up

# View logs to debug
make logs
```

### Debugging

```bash
# Open shell in container
make shell

# Inside container:
cd /var/www/html
php -v
ls -la

# View logs (from the host, not inside the container)
make logs

# Exit shell
exit
```

## Port Configuration

Default port is `8080`. To change:

1. Edit `.env`:
   ```bash
   APP_PORT=3000
   ```

2. Restart:
   ```bash
   make restart-env  # Use restart-env for environment variable changes
   ```

3. Access: http://localhost:3000

## Adding New Airports

`config/airports.json` has to exist first. On a fresh clone it does not (it is gitignored); create it with `make config-example` before editing.

### Local Development

1. Edit `config/airports.json`:
   ```json
   {
     "airports": {
       "kspb": { ... },
       "kxxx": { ... }  // Add new airport
     }
   }
   ```

2. Restart container:
   ```bash
   make restart-env  # Recreate to pick up config changes
   ```

3. Test:
   - http://localhost:8080/?airport=kxxx

### Production (Future)

Same process, but edit `config/airports.json` on the server.

## Troubleshooting

### Container won't start

```bash
# Check logs
make logs

# Common issues:
# - Port 8080 already in use
# - Missing airports.json
# - .env not configured
```

### Fix port conflict

Edit `.env`:
```bash
APP_PORT=3000
```

Then restart:
```bash
make restart
```

### Missing airports.json

```bash
# Generate config/airports.json from the example
# (mock mode activates automatically; a fresh bridge api_key is generated)
make config-example

# Swap in your own credentials if you have them
nano config/airports.json

# Restart
make restart
```

### Clear cache

```bash
# Remove cache directory (location depends on deployment)
rm -rf cache/

# Restart
make restart
```

### Reset Everything

```bash
# WARNING: This removes all containers and volumes
make clean

# Start fresh
make init
make up
```

## Directory Structure

```
aviationwx.org/
├── .env                    # Your configuration (gitignored)
# Cache directory (location depends on deployment - see [Deployment Guide](DEPLOYMENT.md) for production paths)
├── docker-compose.yml      # Root entry point (includes docker/docker-compose.yml)
├── Makefile                # Convenient commands
├── config/
│   ├── airports.json       # Your API config (gitignored)
│   ├── airports.json.example
│   ├── env.example         # Template for .env (source for make init)
│   └── docker-config.sh
├── docker/
│   ├── Dockerfile
│   ├── docker-compose.yml          # Service definitions (included by the root compose)
│   ├── docker-compose.local.yml    # Local development stack (Makefile flows)
│   └── docker-compose.override.yml.example
└── [application files...]
```

## Testing Checklist

Once local setup is complete, verify:

- ✅ Homepage loads: http://localhost:8080
- ✅ Airport page loads: http://localhost:8080/?airport=kspb
- ✅ Weather data displays correctly
- ✅ Unit toggles work (temperature, distance, wind speed)
- ✅ Webcam images display (if configured)
- ✅ Wind visualization works
- ✅ All features functioning

## Next Steps

1. **Continue Development**:
   - Make code changes
   - Test locally
   - Commit changes
   - Push to GitHub

2. **Ready for Production?**
   - See [DEPLOYMENT.md](DEPLOYMENT.md) for complete production deployment guide

3. **Contributing**:
   - See [CONTRIBUTING.md](../CONTRIBUTING.md) for contribution guidelines
   - Follow coding standards
   - Submit Pull Requests

## Environment Variables Explained

The `.env` file is **only for Docker/infrastructure configuration**, not application settings.

See `config/env.example` for full list. Key Docker/infrastructure variables:

- `DOMAIN`: Your domain name (aviationwx.org)
- `APP_PORT`: Local port to use (default: 8080)
- `PHP_MEMORY_LIMIT`: PHP memory (default: 256M)
- `COMPOSE_PROJECT_NAME`: Docker Compose project name
- `SSL_ENABLED`: Enable SSL for local dev (default: false)

**Note:** Application defaults (timezone, refresh intervals, etc.) are configured in the `config` section of `airports.json`, not in `.env`. See [CONFIGURATION.md](CONFIGURATION.md) for details.

**Magnetic declination:** Runway wind diagram alignment uses bundled offline WMM when airports have lat/lon. Optional per-airport or global `magnetic_declination` overrides apply first. See [CONFIGURATION.md](CONFIGURATION.md#magnetic-declination).

