FROM php:8.3-apache

# pdo_mysql: DB access. fileinfo (mime_content_type) is built into the image.
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/apache-app.conf /etc/apache2/conf-available/app.conf
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
COPY docker/preflight.php docker/selfcheck.php /opt/docker/
RUN a2enconf app \
    && sed -i 's/\r$//' /usr/local/bin/app-entrypoint \
    && chmod +x /usr/local/bin/app-entrypoint

WORKDIR /var/www/html
COPY --chown=www-data:www-data . /var/www/html

# Migrations live outside the web root; drop other build-only files from it.
RUN mv /var/www/html/db /opt/db \
    && rm -rf /var/www/html/docker /var/www/html/.env.example /var/www/html/Dockerfile /var/www/html/.gitattributes

# Upload dir must exist and be writable by Apache (www-data).
# Docker seeds a new named volume with this ownership on first mount.
RUN mkdir -p /var/www/html/uploads/products \
    && chown -R www-data:www-data /var/www/html/uploads \
    && chmod -R 775 /var/www/html/uploads

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
  CMD php -r 'exit(@fsockopen("127.0.0.1",80) ? 0 : 1);'

ENTRYPOINT ["/usr/local/bin/app-entrypoint"]
