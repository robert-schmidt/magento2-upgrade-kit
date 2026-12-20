FROM ubuntu:24.04
ARG PHP_VERSION=8.5
RUN apt-get update && apt-get install -yq php8.5 php8.5-dev php8.5-intl php8.5-fpm php8.5-mysql \
    && update-alternatives --set php /usr/bin/php8.5 \
    && update-alternatives --set phpize /usr/bin/phpize8.5 \
    && update-alternatives --set php-config /usr/bin/php-config8.5
RUN apt-get install -yq --no-install-recommends \
    php8.5-cli \
    php8.5-xml
RUN apt-get install -yq \
    php8.5-bcmath
RUN pecl channel-update pecl.php.net && \
    pecl -d php_suffix=8.5 install ds && \
    pecl install apcu-5.1.24 && \
    phpenmod -v 8.5 ds apcu
RUN phpquery -v 8.5 -s cli -m apcu
RUN cd /tmp && git clone https://github.com/example/php-ext-acme.git && cd php-ext-acme \
    && phpize8.5 && ./configure --with-php-config=/usr/bin/php-config8.5 && make && make install
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin/ --filename=composer --2
COPY .docker/config/php-fpm.conf /etc/php/8.5/fpm/php-fpm.conf
COPY .docker/config/opcache.ini /etc/php/8.5/fpm/conf.d/10-opcache.ini
COPY .docker/config/supervisord.conf.tpl /etc/supervisor/supervisord.conf.tpl
COPY .docker/crontab /etc/cron.d/magento
RUN phpenmod -v 8.5 -s cli xdebug
RUN install -d -o www-data /run/php && ln -sf /dev/stderr /var/log/php8.5-fpm.log
CMD ["/usr/sbin/php-fpm8.5", "-F"]
