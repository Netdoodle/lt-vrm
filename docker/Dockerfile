# LT-VRM — production-style container image (PHP 8.3 + Apache)
FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql opcache \
 && a2enmod headers rewrite \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini       "$PHP_INI_DIR/conf.d/zz-lt-vrm.ini"
COPY docker/apache.conf   /etc/apache2/conf-available/zz-lt-vrm.conf
COPY docker/entrypoint.sh /usr/local/bin/lt-vrm-entrypoint
RUN a2enconf zz-lt-vrm && chmod 755 /usr/local/bin/lt-vrm-entrypoint

WORKDIR /var/www/html
COPY --chown=root:root . /var/www/html
RUN rm -rf /var/www/html/docker \
 && mkdir -p /var/www/html/uploads \
 && chown -R www-data:www-data /var/www/html/uploads

ENTRYPOINT ["lt-vrm-entrypoint"]
CMD ["apache2-foreground"]
