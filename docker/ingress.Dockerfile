FROM php:8.6.1-apache@sha256:e3165d36189834070b41574d388dbd831cc5ecfefe0e925e2bcc49dfdf42fca5

# The public edge contains the reverse proxy and a read-only deployment notice.
# It has no business routes, Composer dependencies, migrations, database clients,
# or application secrets.
RUN apt-get update \
    && apt-get upgrade -y \
    && apt-mark auto $PHPIZE_DEPS \
    && apt-get purge -y --auto-remove linux-libc-dev \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod headers proxy proxy_http deflate expires rewrite \
    && a2disconf other-vhosts-access-log \
    && sed -ri '/^[[:space:]]*CustomLog[[:space:]]/s/^/# /' /etc/apache2/sites-available/*.conf \
    && rm -rf /var/www/html/*

COPY docker/apache-security.conf /etc/apache2/conf-available/zz-dnr-security.conf
COPY docker/apache-ingress.conf /etc/apache2/conf-enabled/zz-dnr-ingress.conf
COPY --chmod=0755 docker/development-ingress-entrypoint.sh /usr/local/bin/dnr-development-ingress-entrypoint
COPY src/deployment_status.php src/deployment_notice_helpers.php src/maintenance.php src/maintenance_guard.php /var/www/html/
COPY src/assets/js/maintenance-timer.js /var/www/html/assets/js/maintenance-timer.js
# Account ingress serves its qualified static scripts itself. A compromised PHP
# container must not supply executable code under the shared browser origin.
COPY src/assets/ /opt/dnr/account-assets/

RUN find /var/www/html /opt/dnr/account-assets -type f ! -perm 0644 -exec chmod 0644 {} + \
    && a2enconf zz-dnr-security \
    && apachectl configtest
