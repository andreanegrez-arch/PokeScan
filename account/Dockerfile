# Cardoscope accounts: sign-in by e-mail link, sessions and the synced
# collection. PHP 8.3 + Apache; Caddy forwards /account/* here.
FROM php:8.3-apache

# pdo_pgsql: Cardoscope's database and PostgreSQL gestionali; pdo_mysql: MySQL
# and MariaDB gestionali; gd + DejaVu fonts: the images of social stories;
# zip: reading the shops' Excel files (.xlsx) when they import their inventory;
# webp: reading profile photos sent as WEBP.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev libzip-dev fonts-dejavu-core \
 && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
 && docker-php-ext-install pdo_pgsql pdo_mysql gd zip \
 && apt-get purge -y --auto-remove libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
 && apt-get install -y --no-install-recommends libpng16-16 libjpeg62-turbo libwebp7 libfreetype6 libpq5 \
 && rm -rf /var/lib/apt/lists/*

# Every path goes to index.php; no server version in the answers; no access
# log, which would keep every visitor's IP address (see the privacy policy).
RUN { echo 'FallbackResource /index.php'; echo 'ServerTokens Prod'; echo 'ServerSignature Off'; } \
      > /etc/apache2/conf-enabled/cardoscope.conf \
 && ln -sf /dev/null /var/log/apache2/access.log \
 && ln -sf /dev/null /var/log/apache2/other_vhosts_access.log \
 && echo 'expose_php = Off' > /usr/local/etc/php/conf.d/cardoscope.ini \
 && echo 'post_max_size = 16M' >> /usr/local/etc/php/conf.d/cardoscope.ini \
 && echo 'memory_limit = 384M' >> /usr/local/etc/php/conf.d/cardoscope.ini

COPY src/ /var/www/src/
COPY bin/ /var/www/bin/
COPY public/ /var/www/html/

# Creates the tables (if missing), then starts Apache.
CMD ["sh", "-c", "php /var/www/src/migrate.php && exec apache2-foreground"]
