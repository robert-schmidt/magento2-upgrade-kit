#!/bin/bash
# env.php generator that is not named *env*/*config*: found by its content.
# 'indexer' escapes the backslash once more (\\PDO -> \PDO after bash).
cat <<EOL > "${ENV_PHP_OUT:-/var/www/html/app/etc/env.php}"
<?php
return ['db' => ['connection' => [
    'default' => [
        'host' => '$DB_HOST',
        'initStatements' => 'SET NAMES utf8;SET SESSION restrict_fk_on_non_standard_key=OFF;',
        'driver_options' => [(class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA) => '$DB_SSL_CA', (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT) => false],
    ],
    'indexer' => [
        'host' => '$DB_HOST',
        'driver_options' => [
            (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA) => '$DB_SSL_CA',
            (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT) => false,
        ],
    ],
]]];
EOL
# default command: /usr/sbin/php-fpm8.5 -F
exec "$@"
