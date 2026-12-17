#!/bin/sh
# LT-VRM container entrypoint: install or migrate the database, then start the command.
set -e

if [ "$1" = "apache2-foreground" ]; then
    # Uploads live on a volume; make sure Apache can write to it.
    chown -R www-data:www-data /var/www/html/uploads
    if [ "${VRM_AUTO_INSTALL:-1}" = "1" ]; then
        php /var/www/html/bin/install.php
    fi
fi

exec docker-php-entrypoint "$@"
