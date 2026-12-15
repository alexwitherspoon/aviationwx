#!/bin/bash
# Let's Encrypt certificate setup for the upload cluster (webroot mode).
#
# Usage:
#   LETSENCRYPT_DOMAIN=upload.example.com LETSENCRYPT_EMAIL=you@example.com \
#     scripts/setup-letsencrypt.sh
#
# LETSENCRYPT_DOMAIN is required; the script fails closed without it.

set -e

# Domains never contain whitespace. A whitespace-only value reads as unset
# below and fails closed; embedded whitespace is a typo, so it gets rejected
# rather than silently joined into a different domain name.
DOMAIN="${LETSENCRYPT_DOMAIN//[[:space:]]/}"
EMAIL="${LETSENCRYPT_EMAIL:-admin@aviationwx.org}"
CERT_DIR="/etc/letsencrypt/live/$DOMAIN"
WEBROOT="/var/www/html"

log_message() {
    local message="$@"
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $message"
}

if [ -z "$DOMAIN" ]; then
    log_message "ERROR: LETSENCRYPT_DOMAIN is not set or blank"
    log_message "Usage: LETSENCRYPT_DOMAIN=<domain> [LETSENCRYPT_EMAIL=<email>] $0"
    exit 1
fi

if [ "$LETSENCRYPT_DOMAIN" != "$DOMAIN" ]; then
    log_message "ERROR: LETSENCRYPT_DOMAIN contains whitespace"
    log_message "Usage: LETSENCRYPT_DOMAIN=<domain> [LETSENCRYPT_EMAIL=<email>] $0"
    exit 1
fi

log_message "Domain: $DOMAIN"
log_message "Email: $EMAIL"

# Check if certbot is installed
if ! command -v certbot &> /dev/null; then
    log_message "ERROR: certbot is not installed"
    exit 1
fi

# Check if certificate already exists
if [ -d "$CERT_DIR" ] && [ -f "$CERT_DIR/fullchain.pem" ] && [ -f "$CERT_DIR/privkey.pem" ]; then
    log_message "Certificate already exists for $DOMAIN"
    
    # Check certificate expiry
    if certbot certificates 2>/dev/null | grep -q "$DOMAIN"; then
        log_message "Certificate found, checking expiry..."
        certbot certificates 2>/dev/null | grep -A 5 "$DOMAIN"
    fi
    
    log_message "To renew, run: certbot renew"
    exit 0
fi

# Create webroot directory if it doesn't exist
mkdir -p "$WEBROOT/.well-known/acme-challenge"

# Request certificate
log_message "Requesting Let's Encrypt certificate for $DOMAIN..."

certbot certonly \
    --webroot \
    --webroot-path="$WEBROOT" \
    --email "$EMAIL" \
    --agree-tos \
    --no-eff-email \
    --non-interactive \
    --domains "$DOMAIN" \
    --disable-hook-validation \
    --cert-path "/etc/letsencrypt/live/$DOMAIN/cert.pem" \
    --key-path "/etc/letsencrypt/live/$DOMAIN/privkey.pem" \
    --fullchain-path "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" \
    --chain-path "/etc/letsencrypt/live/$DOMAIN/chain.pem"

log_message "Certificate obtained successfully for $DOMAIN"
log_message "Certificate location: $CERT_DIR"

# Set proper permissions
chmod 644 "$CERT_DIR/fullchain.pem"
chmod 600 "$CERT_DIR/privkey.pem"

log_message "Certificate setup complete"

# Enable TLS in ProFTPD if the script exists
if [ -f "/usr/local/bin/enable-upload-ftps.sh" ]; then
    log_message "Enabling TLS in ProFTPD..."
    /usr/local/bin/enable-upload-ftps.sh || {
        log_message "Warning: Failed to enable TLS in ProFTPD, but certificate is installed"
        log_message "You can manually enable TLS by running: /usr/local/bin/enable-upload-ftps.sh"
    }
fi

