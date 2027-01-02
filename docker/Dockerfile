# AviationWX - Docker Container
# Syntax: dockerfile:1.4 (for BuildKit cache mounts)
#syntax=docker/dockerfile:1.4
FROM php:8.4.27-apache

# Install dependencies and PHP extensions
# Use BuildKit cache mounts to speed up apt package installation
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,target=/var/lib/apt,sharing=locked \
    apt-get update && apt-get install -y \
    util-linux \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libwebp-dev \
    libzip-dev \
    curl \
    git \
    unzip \
    ffmpeg \
    fonts-dejavu-core \
    cron \
    proftpd-core \
    proftpd-mod-crypto \
    openssh-server \
    certbot \
    openssl \
    logrotate \
    rsyslog \
    net-tools \
    fail2ban \
    iptables \
    jq \
    python3 \
    tini \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd zip pcntl \
    && pecl channel-update pecl.php.net \
    && pecl install apcu-5.1.27 \
    && docker-php-ext-enable apcu \
    && rm -rf /var/lib/apt/lists/*

# Enable Apache mod_rewrite
RUN a2enmod rewrite

# Set working directory
WORKDIR /var/www/html

# Copy composer files first (for better layer caching)
# These change less frequently than application code
COPY composer.json composer.lock* ./

# Install Composer and dependencies
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer \
    && composer install --no-dev --optimize-autoloader --no-interaction \
    && rm -rf /root/.composer/cache

# Copy configuration files (rarely change)
COPY config/crontab /etc/cron.d/aviationwx-cron
COPY docker/docker-entrypoint.sh /usr/local/bin/
# ProFTPD dual-stack configuration (single instance handles both IPv4 and IPv6)
COPY docker/proftpd.conf /etc/proftpd/proftpd.conf
COPY docker/sshd_config /etc/ssh/sshd_config
COPY docker/logrotate-proftpd /etc/logrotate.d/proftpd
COPY docker/logrotate-sshd /etc/logrotate.d/sshd
COPY docker/logrotate-aviationwx /etc/logrotate.d/aviationwx
COPY docker/fail2ban-jail.conf /etc/fail2ban/jail.d/aviationwx.conf
COPY docker/fail2ban-proftpd.conf /etc/fail2ban/filter.d/proftpd.conf
COPY docker/fail2ban-sshd.conf /etc/fail2ban/filter.d/sshd-sftp.conf

# Copy scripts (change less frequently than application code)
COPY scripts/service-watchdog.sh /usr/local/bin/
COPY scripts/setup-letsencrypt.sh /usr/local/bin/
COPY scripts/configure-proftpd.sh /usr/local/bin/
COPY scripts/enable-upload-ftps.sh /usr/local/bin/
COPY scripts/create-sftp-user.sh /usr/local/bin/
COPY scripts/resolve-upload-ip.sh /usr/local/bin/

# Set permissions for copied files
RUN chmod 0644 /etc/cron.d/aviationwx-cron \
    && chown root:root /etc/cron.d/aviationwx-cron \
    && chmod +x /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/service-watchdog.sh \
    && chmod +x /usr/local/bin/setup-letsencrypt.sh \
    && chmod +x /usr/local/bin/configure-proftpd.sh \
    && chmod +x /usr/local/bin/enable-upload-ftps.sh \
    && chmod +x /usr/local/bin/create-sftp-user.sh \
    && chmod +x /usr/local/bin/resolve-upload-ip.sh \
    && chmod 644 /etc/proftpd/proftpd.conf \
    && chmod 644 /etc/ssh/sshd_config \
    && chmod 644 /etc/logrotate.d/proftpd /etc/logrotate.d/sshd /etc/logrotate.d/aviationwx \
    && chmod 644 /etc/fail2ban/jail.d/aviationwx.conf \
    && chmod 644 /etc/fail2ban/filter.d/proftpd.conf \
    && chmod 644 /etc/fail2ban/filter.d/sshd-sftp.conf

# Root cron and entrypoint use copies under /usr/local/libexec/aviationwx (root-owned) before the
# www-data app tree is copied, so privileged jobs do not execute only paths under /var/www/html/scripts.
RUN mkdir -p /usr/local/libexec/aviationwx \
    && chown root:root /usr/local/libexec/aviationwx \
    && chmod 755 /usr/local/libexec/aviationwx
COPY scripts/maybe-run-refresh-upload-endpoints.sh scripts/refresh-upload-endpoints.php scripts/set-cache-permissions.sh scripts/repair-sftp-chroot-permissions.sh scripts/repair-ftp-upload-permissions.sh scripts/upload-daemon-common.sh scripts/upload-probe.sh scripts/upload-probe-runner.sh scripts/validate-upload-daemon.sh scripts/pasv-probe.py scripts/ftp-isolation-probe.py /usr/local/libexec/aviationwx/
RUN chmod 755 /usr/local/libexec/aviationwx/maybe-run-refresh-upload-endpoints.sh \
    /usr/local/libexec/aviationwx/refresh-upload-endpoints.php \
    /usr/local/libexec/aviationwx/set-cache-permissions.sh \
    /usr/local/libexec/aviationwx/repair-sftp-chroot-permissions.sh \
    /usr/local/libexec/aviationwx/repair-ftp-upload-permissions.sh \
    /usr/local/libexec/aviationwx/upload-daemon-common.sh \
    /usr/local/libexec/aviationwx/upload-probe.sh \
    /usr/local/libexec/aviationwx/upload-probe-runner.sh \
    /usr/local/libexec/aviationwx/validate-upload-daemon.sh \
    /usr/local/libexec/aviationwx/pasv-probe.py \
    /usr/local/libexec/aviationwx/ftp-isolation-probe.py \
    && chown root:root /usr/local/libexec/aviationwx/maybe-run-refresh-upload-endpoints.sh \
    /usr/local/libexec/aviationwx/refresh-upload-endpoints.php \
    /usr/local/libexec/aviationwx/set-cache-permissions.sh \
    /usr/local/libexec/aviationwx/repair-sftp-chroot-permissions.sh \
    /usr/local/libexec/aviationwx/repair-ftp-upload-permissions.sh \
    /usr/local/libexec/aviationwx/upload-daemon-common.sh \
    /usr/local/libexec/aviationwx/upload-probe.sh \
    /usr/local/libexec/aviationwx/upload-probe-runner.sh \
    /usr/local/libexec/aviationwx/validate-upload-daemon.sh \
    /usr/local/libexec/aviationwx/pasv-probe.py \
    /usr/local/libexec/aviationwx/ftp-isolation-probe.py

# Copy application files LAST (changes most frequently)
# This ensures code changes don't invalidate earlier layers
COPY --chown=www-data:www-data . /var/www/html/

# Build minified CSS so the dashboard serves the smaller cacheable file.
# The dashboard falls back to styles.css when the min file is absent
# (e.g. local dev with the repo bind-mounted over the image).
RUN sh scripts/minify-css.sh \
    && sh scripts/inline-css-tokens.sh public/css/styles.css \
    && sh scripts/inline-css-tokens.sh public/css/embed-widgets.css \
    && chown www-data:www-data public/css/styles.css public/css/styles.min.css public/css/embed-widgets.css

# Create cache directory
RUN mkdir -p /var/www/html/cache/webcams \
    && chown -R www-data:www-data /var/www/html/cache \
    && mkdir -p /var/lib/aviationwx \
    && chown root:www-data /var/lib/aviationwx \
    && chmod 750 /var/lib/aviationwx \
    && touch /var/lib/aviationwx/upload-endpoints-refresh.log \
    && chown root:root /var/lib/aviationwx/upload-endpoints-refresh.log \
    && chmod 600 /var/lib/aviationwx/upload-endpoints-refresh.log \
    && touch /var/lib/aviationwx/set-cache-permissions.log \
    && chown root:root /var/lib/aviationwx/set-cache-permissions.log \
    && chmod 600 /var/lib/aviationwx/set-cache-permissions.log

# Create directories for FTP/SFTP uploads
# Uses cache/uploads/ to match ProFTPD per-user homedir configuration
# Parent directories must be root-owned for SFTP chroot to work
RUN mkdir -p /var/www/html/cache/uploads \
    && mkdir -p /etc/proftpd/conf.d \
    && mkdir -p /var/backups/aviationwx \
    && chown root:root /var/www/html/cache/uploads \
    && chmod 755 /var/www/html/cache/uploads
# Note: getent is provided by glibc (already in base image)
# dnsutils provides dig as fallback, but getent should be sufficient

# Create webcam_users group
RUN groupadd -f webcam_users

# Add ftp user to www-data group for push webcam uploads
# This allows ProFTPD (ftp uid in AuthUserFile) to write to www-data owned directories
# and allows www-data (PHP processor) to read/write files created by ftp
RUN usermod -aG www-data ftp

# Create fail2ban configuration directories
RUN mkdir -p /etc/fail2ban/jail.d \
    && mkdir -p /var/log/fail2ban \
    && mkdir -p /var/run/fail2ban

RUN touch /var/log/proftpd.log /var/log/auth.log \
    && chmod 644 /var/log/proftpd.log /var/log/auth.log

# ProFTPD virtual users auth file (sync-push-config.php maintains entries)
RUN mkdir -p /etc/proftpd && touch /etc/proftpd/ftpd.passwd && chmod 600 /etc/proftpd/ftpd.passwd

# PHP configuration
RUN echo "memory_limit = 256M" >> /usr/local/etc/php/conf.d/custom.ini \
    && echo "upload_max_filesize = 100M" >> /usr/local/etc/php/conf.d/custom.ini \
    && echo "post_max_size = 100M" >> /usr/local/etc/php/conf.d/custom.ini \
    && echo "max_execution_time = 60" >> /usr/local/etc/php/conf.d/custom.ini \
    && echo "apc.enabled = 1" >> /usr/local/etc/php/conf.d/custom.ini \
    && echo "apc.enable_cli = 1" >> /usr/local/etc/php/conf.d/custom.ini \
    && echo "apc.shm_size = 64M" >> /usr/local/etc/php/conf.d/custom.ini \
    && echo "expose_php = Off" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "display_errors = Off" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "log_errors = On" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "error_log = /var/log/aviationwx/php-error.log" >> /usr/local/etc/php/conf.d/security.ini

# Ensure the default Listen directive exists. The entrypoint rewrites it at
# startup from APACHE_LISTEN_ADDR (unset by default: all interfaces, port 80,
# which is what bridge networking and the port mapping expect). Deployments
# behind a proxy or on host networking point the bind somewhere else, e.g.
# APACHE_LISTEN_ADDR=127.0.0.1:8080.
RUN if ! grep -q "^Listen 80" /etc/apache2/ports.conf 2>/dev/null; then \
        echo "Listen 80" >> /etc/apache2/ports.conf; \
    fi

# Configure Apache for file-based logging
# Logs are written to /var/log/aviationwx/ with rotation handled by logrotate
# (7 days retention, 100MB max per file)
RUN echo "LogFormat \"[apache_access] %h %l %u %t \\\"%r\\\" %>s %O \\\"%{Referer}i\\\" \\\"%{User-Agent}i\\\"\" combined" >> /etc/apache2/apache2.conf \
    && echo "# File-based logging with logrotate" >> /etc/apache2/apache2.conf \
    && echo "ErrorLog /var/log/aviationwx/apache-error.log" >> /etc/apache2/apache2.conf \
    && echo "CustomLog /var/log/aviationwx/apache-access.log combined" >> /etc/apache2/apache2.conf

# Use custom entrypoint
# Use tini as PID 1 to properly reap zombie processes
# This is critical for containers that spawn multiple background processes
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/docker-entrypoint.sh"]

# Expose port 80, the default where Apache listens inside the container
# (APACHE_LISTEN_ADDR can move it; EXPOSE is metadata, not a restriction).
# The compose file maps a host port to it (APP_PORT, default 8080).
EXPOSE 80

# Health check
# Note: start-period is 15s to allow time for all services to initialize
# (cron, ProFTPD, sshd, fail2ban, then Apache). The entrypoint records the
# effective HTTP port in /var/run/aviationwx-http-port (80 unless
# APACHE_LISTEN_ADDR says otherwise), so a non-default bind is still probed
# on the right port. Falls back to 80 if the file is not there yet.
HEALTHCHECK --interval=30s --timeout=3s --start-period=15s --retries=3 \
    CMD curl -f "http://localhost:$(cat /var/run/aviationwx-http-port 2>/dev/null || echo 80)/" || exit 1

