#!/bin/bash
set -e
/usr/local/bin/render-env.sh
echo "* * * * * /usr/bin/php8.3 /var/www/html/bin/magento cron:run >> /var/log/magento.cron.log 2>&1
*/5 * * * * /usr/bin/php8.3 /var/www/html/bin/magento queue:consumers:start async.operations.all --max-messages=100" | crontab -u www-data -
printf '%s\n' "${PHP_INI_EXTRA}" >> /etc/php/8.3/fpm/conf.d/zz-extra.ini
exec /usr/sbin/php-fpm8.3 -F
