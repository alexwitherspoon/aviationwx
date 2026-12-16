# Security Considerations for AviationWX.org

## ⚠️ Important: Sensitive Data

This project handles sensitive data that **MUST NOT** be committed to a public repository.

## Sensitive Data in Configuration

The `airports.json` file contains:

1. **API Keys**
   - Tempest Weather API keys
   - Ambient Weather API keys
   - These provide access to paid/proprietary weather data services

2. **Webcam Credentials**
   - Usernames and passwords for authenticated webcam feeds
   - Potentially allows access to private camera networks

## What to Do Before Making Public

### ✅ What's Safe to Commit (Public Repo)
- All PHP source code (`pages/`, `api/`, `lib/`, `scripts/`)
- Configuration templates (`config/airports.json.example`, `config/env.example`)
- Static assets (`public/css/`, `public/js/`, `public/images/`)
- Documentation files (`docs/`, `README.md`, `CODE_STYLE.md`)
- Docker configuration (`docker/`)
- Test files (`tests/`)
- Build/CI files (`Makefile`, `.github/`, `phpunit.xml`)
- `.gitignore`

### ❌ NEVER Commit (Private or Local Only)
- `airports.json` (contains real API keys and passwords)
- `cache/` directory (may contain cached sensitive data)
- Any file with actual API keys or passwords

### 🔧 Recommended Setup

1. **Local Development**
   ```bash
   # Generate config/airports.json from the example. This also
   # generates a fresh bridges[].api_key; mock mode activates
   # automatically so no real credentials are needed.
   make config-example
   
   # Swap in your own credentials if you have them.
   # This file is in .gitignore and won't be committed
   ```

2. **Production (Docker on host / VPS)**
   - Store `airports.json` on the host and mount read-only into the container
   - Or set `CONFIG_PATH` env to point at a secure host path
   - Set proper file permissions (600 or 640) on the host
   - Never commit production credentials to any repository

3. **Separate Private Repo (Optional)**
   - If managing multiple environments, create a private repo
   - Store actual `airports.json` there
   - Update .gitignore to exclude it

## Security Best Practices

### For Contributors

1. **Never submit pull requests with real API keys or passwords**
2. **Use placeholder values** like `YOUR_API_KEY` in examples
3. **Review changes** before committing to ensure no secrets are included
4. **Rotate credentials** if accidentally exposed

### For Deployment

1. **File Permissions**
   ```bash
   chmod 600 airports.json  # Owner read/write only
   chmod 755 cache/          # Directory executable
   chmod 644 *.php           # Web files readable
   ```

2. **Server Security**
   - Keep PHP updated to latest stable version
   - Use HTTPS only (SSL certificate required)
   - Restrict `.json` file access via .htaccess if needed
   - Regularly rotate API keys and passwords
   - Enable fail2ban for brute force protection (see below)

3. **API Key Management**
   - Generate new API keys specifically for this project
   - Use minimum required permissions
   - Monitor API usage for unusual activity
   - Have a plan to revoke/reissue keys if compromised

### Detection and Prevention

- **Pre-commit Hooks**: Consider adding a pre-commit hook that scans for API keys
- **Git Secrets**: Use tools like `git-secrets` to detect secrets in commits
- **Code Scanning**: Enable GitHub's secret scanning alerts
- **Regular Audits**: Periodically review commits for exposed credentials

## What's Already Protected

✅ `airports.json` is in `.gitignore` - will not be committed
✅ `cache/` directory is in `.gitignore` - contains only generated files
✅ API calls use HTTPS
✅ Credentials are not exposed in frontend JavaScript
✅ Server-side only: sensitive logic runs in PHP, not client-side

## Fail2ban: Brute Force Protection

AviationWX uses a **dual fail2ban architecture** for defense in depth:

### Container Fail2ban (Forgiving - Camera Uploads)

**Purpose:** Protect FTP/SFTP camera upload services  
**Configuration:** `docker/fail2ban-jail.conf`  
**Policy:** Forgiving to allow camera configuration mistakes

```
Protected Services:
- ProFTPD: one control listener inside the container (`listen_port` = `ftp_control`; FTP and explicit FTPS/STARTTLS on that port). `ftps_explicit_tls` in `network_ports` is for host UFW/fail2ban when you expose a distinct inbound port for explicit-TLS clients; it is not a second ProFTPD bind (same instance as `ftp_control`; use `ftps_alt` NAT for extra inbound ports).
- sshd-sftp (SFTP) on `sftp` from `config.network_ports` (default 2222)

Ban Policy (Forgiving):
- 10 failures in 1 hour = 1 hour ban
- Quick recovery for legitimate cameras
- Still prevents brute force attacks
```

`config.network_ports.ftps_alt` adds another host TCP port that REDIRECTs to `ftp_control` (same ProFTPD instance; client source IP preserved for logging and bans). Defaults: `ftp_control` 2121, `ftps_alt` unset. See [FTPS alternate control port (NAT redirect)](OPERATIONS.md#ftps-alternate-control-port-nat-redirect).

**Rationale:** Cameras may have temporary misconfigurations, network issues, or power cycles. We don't want to permanently ban legitimate equipment during setup.

### Host Fail2ban (Strict - Server SSH)

**Purpose:** Protect server management SSH access  
**Configuration:** `config/host-fail2ban.d/aviationwx-sshd.conf`  
**Policy:** Strict protection for server access

```
Protected Services:
- sshd (SSH) on port 22 (host management only)

Ban Policy (Strict):
- 5 failures in 10 minutes = 7 day ban
- Aggressive protection for admin access
```

**Rationale:** Server SSH should only be accessed by trusted administrators. No legitimate use case for repeated failed logins.

### Why Two Separate Instances?

1. **Different threat models:**
   - Host SSH: Administrators only, zero tolerance
   - Camera FTP/SFTP: Equipment that may have temporary issues

2. **Different recovery needs:**
   - Host SSH ban: 7 days (severe deterrent)
   - Camera upload ban: 1 hour (quick recovery)

3. **Separation of concerns:**
   - Host fail2ban protects OS-level services
   - Container fail2ban protects application services
   - Independent configuration and management

4. **Defense in depth:**
   - Multiple layers of protection
   - Compromise of one doesn't affect the other

### Operational Commands

See [Operations Guide](OPERATIONS.md#fail2ban-management) for fail2ban management commands.

## Content Security Policy (CSP)

AviationWX implements a Content Security Policy to prevent XSS attacks and unauthorized resource loading.

### Current CSP Configuration

The CSP is configured in `docker/nginx-prod.conf` with different policies for different subdomains:

**Main Site & Airport Pages** (`aviationwx.org`, `*.aviationwx.org`):
```
default-src 'self';
img-src 'self' data: blob: https:;
script-src 'self' 'unsafe-inline' https://static.cloudflareinsights.com;
style-src 'self' 'unsafe-inline';
connect-src 'self' https://cloudflareinsights.com https://api.rainviewer.com https://tilecache.rainviewer.com https://tile.openweathermap.org;
worker-src 'self' blob:;
frame-ancestors 'self';
base-uri 'self';
form-action 'self';
```

**Embed Subdomain** (`embed.aviationwx.org`):
- Same as main site but with `frame-ancestors *` to allow embedding anywhere

### Cloudflare Integration

The CSP explicitly allows:
- ✅ **Cloudflare Web Analytics** (`static.cloudflareinsights.com`, `cloudflareinsights.com`)
- ✅ **Cloudflare Email Obfuscation** (via `/cdn-cgi/` paths covered by `'self'`)
- ✅ **Inline scripts** (via `'unsafe-inline'` - required for inline dashboard scripts)

### Weather Overlay Services

The CSP allows connections to external weather overlay services:
- ✅ **RainViewer API** (`api.rainviewer.com`, `tilecache.rainviewer.com`) - Precipitation radar
- ✅ **OpenWeatherMap** (`tile.openweathermap.org`) - Cloud cover tiles

### CSP-Report-Only Warnings

If you see **"[Report Only]"** CSP violations in browser console:

**These are NOT blocking any functionality** - they're just monitoring reports.

**Source**: Likely from Cloudflare's dashboard settings:
1. **Cloudflare Dashboard** → **Security** → **Page Rules**
2. Look for CSP-Report-Only headers in Transform Rules or WAF settings
3. This is used for testing stricter CSP policies without breaking the site

**Options**:
- **Keep as-is**: Report-Only mode is safe for monitoring
- **Disable in Cloudflare**: Remove any CSP-Report-Only rules if not needed
- **Tighten actual CSP**: Migrate to stricter policy based on reports

### Troubleshooting CSP Issues

**Symptom**: Scripts/styles not loading, console shows CSP errors

**Solutions**:
1. Check if errors are `[Report Only]` (safe) vs actual blocks
2. Verify `docker/nginx-prod.conf` CSP matches expected policy
3. Check Cloudflare Dashboard for additional CSP rules
4. Test with Cloudflare proxy disabled (DNS-only mode)

**Adding new external resources**:
1. Update `script-src` or `style-src` in `docker/nginx-prod.conf`
2. Apply to ALL server blocks (embed + main site)
3. Test thoroughly before deploying

### Operational Commands

See [Operations Guide](OPERATIONS.md#fail2ban-management) for fail2ban management commands.

## If You Accidentally Committed Secrets

1. **Immediately rotate all exposed credentials**
2. **Remove the sensitive file** from the repository:
   ```bash
   git rm airports.json
   # Add to .gitignore (already done)
   git commit -m "Remove sensitive configuration"
   ```
3. **Clean repository history** if sensitive data was in previous commits:
   - Consider using `git filter-repo` or `BFG Repo-Cleaner`
   - Or create a fresh repository and migrate code only
4. **Monitor** for any unauthorized usage of exposed credentials
5. **Update** all affected services with new credentials

## Questions?

If you have questions about security best practices for this project, please:
1. Open a GitHub issue (without exposing credentials)
2. Contact the project maintainer privately
3. Review existing security documentation

