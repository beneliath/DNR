FROM composer:2@sha256:d8f6343d3fae98107426bc49163ccad46ef85aabd4a27d80a74401fab4aba332 AS dependencies

WORKDIR /app
COPY composer.json composer.lock ./
COPY resources/pdf-fonts/ resources/pdf-fonts/
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --ignore-platform-req=ext-gd \
    --ignore-platform-req=ext-mysqli \
    --ignore-platform-req=ext-zip \
    --classmap-authoritative

FROM dependencies AS audience-geoip

# DB-IP removes older monthly downloads. The archive serves the same pinned bytes.
RUN edition=dbip-city-lite-2026-11.mmdb.gz \
    && (curl -fsSL --retry 2 --max-time 180 "https://download.db-ip.com/free/$edition" -o /tmp/city.mmdb.gz \
        || curl -fsSL --retry 2 --max-time 180 "https://dbip.mirror.framasoft.org/files/$edition" -o /tmp/city.mmdb.gz) \
    && echo 'b69c625515f636ac92112b71df26bb92a5748f648c79bad124ecd9ba1c97bf4a  /tmp/city.mmdb.gz' | sha256sum -c - \
    && gzip -dc /tmp/city.mmdb.gz > /tmp/dbip-city-lite.mmdb

FROM php:8.6.1-apache@sha256:e3165d36189834070b41574d388dbd831cc5ecfefe0e925e2bcc49dfdf42fca5

# PHP 8.5 includes OPcache in the binary; do not build it as a shared extension.
# Install the extensions used by the database and PDF export dependencies,
# then retain only libraries referenced by the compiled modules.
RUN dnr_saved_apt_mark="$(apt-mark showmanual)" \
    && apt-get update \
    && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends \
        libcurl4-openssl-dev libfreetype6-dev libjpeg62-turbo-dev libonig-dev libpng-dev libwebp-dev libzip-dev zlib1g-dev openssh-client util-linux poppler-utils qpdf \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" curl gd mbstring mysqli zip \
    && a2enmod headers proxy proxy_http deflate expires rewrite \
    && a2disconf other-vhosts-access-log \
    && sed -ri '/^[[:space:]]*CustomLog[[:space:]]/s/^/# /' /etc/apache2/sites-available/*.conf \
    && apt-mark auto '.*' >/dev/null \
    && apt-mark manual $dnr_saved_apt_mark \
    && apt-mark manual openssh-client util-linux poppler-utils qpdf \
    && apt-mark auto $PHPIZE_DEPS \
    && find /usr/local/lib/php/extensions -type f -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { library = $(NF - 1); if (index(library, "/usr/local/") == 1) next; sub("^/(usr/)?", "", library); print library }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | cut -d: -f1 \
        | sort -u \
        | xargs -r apt-mark manual \
    && apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

# The optional coach tunnel uses this same qualified release image.
RUN groupadd --gid 10001 coach && useradd --uid 10001 --gid coach --no-create-home coach
COPY --chmod=0755 docker/ai-coach-tunnel.sh /usr/local/bin/ai-coach-tunnel

COPY docker/apache-security.conf /etc/apache2/conf-available/zz-dnr-security.conf
COPY docker/apache-php-capacity.conf /etc/apache2/conf-available/zz-dnr-capacity.conf
COPY docker/apache-short-links.conf /etc/apache2/conf-available/zz-dnr-short-links.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/dnr-production.ini
RUN a2enconf zz-dnr-security zz-dnr-capacity zz-dnr-short-links \
    && apachectl configtest

# Keep dependencies outside Apache's document root so the development source
# bind mount cannot hide or expose them.
COPY --from=dependencies /app/vendor/ /opt/dnr/vendor/
# The web worker and CLI must see the same release even with a private build umask.
COPY --chmod=0644 VERSION /opt/dnr/VERSION
RUN install -d -m 0755 /opt/dnr/bin /opt/dnr/backup-public /opt/dnr/geoip \
    && install -d -o www-data -g www-data -m 0700 /var/lib/dnr/passkeys /var/lib/dnr/files /var/lib/dnr/backups /var/lib/dnr/backup-work /var/lib/dnr/audience-exports
COPY --from=audience-geoip --chmod=0444 /tmp/dbip-city-lite.mmdb /opt/dnr/geoip/dbip-city-lite.mmdb
COPY docker/dbip-city-NOTICE /opt/dnr/geoip/NOTICE
COPY --chmod=0644 scripts/compile_device_detector_yaml.php /opt/dnr/bin/compile_device_detector_yaml.php
RUN php /opt/dnr/bin/compile_device_detector_yaml.php
COPY --chmod=0644 scripts/create_admin.php /opt/dnr/bin/create_admin.php
COPY --chmod=0644 scripts/set_password.php /opt/dnr/bin/set_password.php
COPY --chmod=0644 scripts/cli_input.php /opt/dnr/bin/cli_input.php
COPY --chmod=0755 scripts/password_cli_entrypoint.sh /usr/local/bin/dnr-password-cli
RUN ln -s /usr/local/bin/dnr-password-cli /usr/local/bin/dnr-create-admin \
    && ln -s /usr/local/bin/dnr-password-cli /usr/local/bin/dnr-set-password
COPY --chmod=0644 scripts/migrate_passwords.php /opt/dnr/bin/migrate_passwords.php
COPY --chmod=0644 scripts/check_worker_health.php /opt/dnr/bin/check_worker_health.php
COPY --chmod=0644 scripts/rotate_application_key.php /opt/dnr/bin/rotate_application_key.php
COPY --chmod=0644 scripts/process_receipt_previews.php /opt/dnr/bin/process_receipt_previews.php
COPY --chmod=0644 scripts/process_document_scans.php /opt/dnr/bin/process_document_scans.php
COPY --chmod=0644 scripts/process_data_maintenance.php /opt/dnr/bin/process_data_maintenance.php
COPY --chmod=0644 scripts/process_audience_jobs.php /opt/dnr/bin/process_audience_jobs.php
COPY --chmod=0644 scripts/report_queue_health.php /opt/dnr/bin/report_queue_health.php
COPY --chmod=0644 scripts/maintain_file_storage.php /opt/dnr/bin/maintain_file_storage.php
COPY --chmod=0644 scripts/check_schema.php /opt/dnr/bin/check_schema.php
COPY --chmod=0644 scripts/check_config.php /opt/dnr/bin/check_config.php
COPY --chmod=0644 scripts/process_geocode_queue.php /opt/dnr/bin/process_geocode_queue.php
COPY --chmod=0644 scripts/process_notes_cache_purges.php /opt/dnr/bin/process_notes_cache_purges.php
COPY --chmod=0644 scripts/process_inbound_mail.php /opt/dnr/bin/process_inbound_mail.php
COPY --chmod=0644 scripts/reconcile_inbound_mail.php /opt/dnr/bin/reconcile_inbound_mail.php
COPY --chmod=0644 scripts/process_email_outbox.php /opt/dnr/bin/process_email_outbox.php
COPY --chmod=0644 scripts/native_backup_crypto.php /opt/dnr/bin/native_backup_crypto.php
COPY --chmod=0755 docker/backup-entrypoint.sh /usr/local/bin/dnr-backup-entrypoint
COPY --chmod=0644 scripts/check_database_backup_health.php /opt/dnr/bin/check_database_backup_health.php
COPY --chmod=0644 scripts/process_database_backups.php /opt/dnr/bin/process_database_backups.php
COPY --chmod=0644 scripts/backup_endpoint.php /opt/dnr/backup-public/export.php
COPY --chmod=0644 scripts/migrate_persistent_files.php /opt/dnr/bin/migrate_persistent_files.php
COPY --chmod=0644 scripts/restore_database.php /opt/dnr/bin/restore_database.php
COPY --chmod=0644 scripts/restore_security.php /opt/dnr/bin/restore_security.php
COPY --chmod=0644 scripts/prune_audit_log.php /opt/dnr/bin/prune_audit_log.php
COPY --chmod=0644 scripts/seed_standard_tasks.php /opt/dnr/bin/seed_standard_tasks.php
COPY --chmod=0644 scripts/initial_speaker_seed.php /opt/dnr/bin/initial_speaker_seed.php
COPY --chmod=0644 scripts/backfill_short_link_qr.php /opt/dnr/bin/backfill_short_link_qr.php
COPY --chmod=0644 scripts/optimize_existing_photos.php /opt/dnr/bin/optimize_existing_photos.php
COPY --chmod=0755 docker/mattermost-secret-entrypoint.sh /usr/local/bin/dnr-mattermost-secret-entrypoint
COPY migrations/ /opt/dnr/migrations/
RUN install -d -m 0755 /opt/dnr/config
COPY --chmod=0644 deployments/moed/application.yaml /opt/dnr/config/application.yaml

# Copy the PHP source code into Apache’s document root
COPY src/ /var/www/html/
# Local checkouts can contain owner-only files. Normalize only differing modes
# so Apache can read the code without duplicating the whole asset tree.
RUN find /var/www/html -type f ! -perm 0644 -exec chmod 0644 {} +
# Verify and freeze walkthroughs in the same immutable layer as the manual.
# Development's source bind mount replaces this file along with its inputs.
RUN php -r 'require "/var/www/html/ai_coach_helpers.php"; echo "<?php return ",var_export(aiCoachWalkthroughPayload(),true),";";' \
    > /var/www/html/data/ai-coach-walkthroughs.php

# Add immutable source metadata last so changing only the commit does not
# invalidate the expensive dependency and PHP-extension build layers.
ARG DNR_BUILD_COMMIT=""
ARG DNR_BUILD_TIMESTAMP=""
ENV DNR_BUILD_COMMIT=${DNR_BUILD_COMMIT} \
    DNR_BUILD_TIMESTAMP=${DNR_BUILD_TIMESTAMP}
