# Cardoscope accounts: sign-in by e-mail link, sessions and the synced
# collection. PHP 8.3 + Apache; Caddy forwards /account/* here.
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql \
 && apt-get purge -y --auto-remove \
 && rm -rf /var/lib/apt/lists/*

# Every path goes to index.php; no server version in the answers; no access
# log, which would keep every visitor's IP address (see the privacy policy).
RUN { echo 'FallbackResource /index.php'; echo 'ServerTokens Prod'; echo 'ServerSignature Off'; } \
      > /etc/apache2/conf-enabled/cardoscope.conf \
 && ln -sf /dev/null /var/log/apache2/access.log \
 && ln -sf /dev/null /var/log/apache2/other_vhosts_access.log \
 && echo 'expose_php = Off' > /usr/local/etc/php/conf.d/cardoscope.ini \
 && echo 'post_max_size = 8M' >> /usr/local/etc/php/conf.d/cardoscope.ini

COPY src/ /var/www/src/
COPY public/ /var/www/html/

# Creates the tables (if missing), then starts Apache.
CMD ["sh", "-c", "php /var/www/src/migrate.php && exec apache2-foreground"]
