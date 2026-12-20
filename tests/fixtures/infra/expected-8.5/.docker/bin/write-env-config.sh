#!/bin/sh
# POSIX sh generator: dash's echo (and bash's with xpg_echo) treat \c as "stop output".
echo "<?php
return ['db' => ['connection' => ['default' => [
    'host' => 'db',
    'driver_options' => [(class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA) => '/etc/ssl/ca.pem', (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT) => false],
]]]];" > "${ENV_PHP_OUT}"
