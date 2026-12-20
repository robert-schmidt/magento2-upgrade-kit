FROM ubuntu:24.04
ARG PHP_VERSION=8.3
RUN apt-get update && apt-get install -yq php8.3 php8.3-dev php8.3-opcache php8.3-intl php8.3-fpm php8.3-mysql \
    && update-alternatives --set php /usr/bin/php8.3 \
    && update-alternatives --set phpize /usr/bin/phpize8.3 \
    && update-alternatives --set php-config /usr/bin/php-config8.3
RUN apt-get install -yq --no-install-recommends \
    php8.3-cli \
    php8.3-opcache \
    php8.3-xml
RUN apt-get install -yq \
    php8.3-bcmath \
    php8.3-opcache
RUN pecl channel-update pecl.php.net && \
    pecl -d php_suffix=8.3 install ds && \
    pecl install apcu-5.1.24 && \
    phpenmod -v 8.3 ds apcu
RUN phpquery -v 8.3 -s cli -m apcu
RUN cd /tmp && git clone https://github.com/example/php-ext-acme.git && cd php-ext-acme \
    && phpize8.3 && ./configure --with-php-config=/usr/bin/php-config8.3 && make && make install
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin/ --filename=composer --version=2.7.9
COPY .docker/config/php-fpm.conf /etc/php/8.3/fpm/php-fpm.conf
COPY .docker/config/opcache.ini /etc/php/8.3/fpm/conf.d/10-opcache.ini
COPY .docker/config/supervisord.conf.tpl /etc/supervisor/supervisord.conf.tpl
COPY .docker/crontab /etc/cron.d/magento
RUN phpenmod -v 8.3 -s cli xdebug
RUN install -d -o www-data /run/php && ln -sf /dev/stderr /var/log/php8.3-fpm.log
CMD ["/usr/sbin/php-fpm8.3", "-F"]
