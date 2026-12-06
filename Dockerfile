# syntax=docker/dockerfile:1
FROM php:8.3-apache

# pdo_mysql: DB access. fileinfo (mime_content_type) is built into the image.
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql \
    && a2dismod -f status >/dev/null 2>&1 || true

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /var/www/html
COPY --chown=www-data:www-data . /var/www/html

# Upload dir must exist and be writable by Apache (www-data).
# Docker seeds a new named volume with this ownership on first mount.
RUN mkdir -p /var/www/html/uploads/products \
    && chown -R www-data:www-data /var/www/html/uploads \
    && chmod -R 775 /var/www/html/uploads

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
  CMD php -r 'exit(@fsockopen("127.0.0.1",80) ? 0 : 1);'
