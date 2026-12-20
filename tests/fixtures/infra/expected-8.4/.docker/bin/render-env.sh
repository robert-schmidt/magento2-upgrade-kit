#!/bin/bash
# Writes app/etc/env.php at every container start.
OUT="${ENV_PHP_OUT:-/var/www/html/app/etc/env.php}"
cat <<EOL > "$OUT"
<?php
return [
    'db' => [
        'connection' => [
            'default' => [
                'host' => '$DB_HOST',
                'dbname' => '$DB_NAME',
                'username' => '$DB_USER',
                'password' => '$DB_PASSWORD',
                'model' => 'mysql4',
                'engine' => 'innodb',
                'initStatements' => 'SET NAMES utf8;',
                'active' => '1',
                'driver_options' => [1009 => '$DB_SSL_CA', 1014 => 0]
            ],
            'indexer' => [
                'host' => '$DB_HOST',
                'dbname' => '$DB_NAME',
                'username' => '$DB_USER',
                'password' => '$DB_PASSWORD',
                'initStatements' => 'SET NAMES utf8;SET SESSION restrict_fk_on_non_standard_key=OFF;',
                'active' => '1',
                'driver_options' => [
                    1009 => '$DB_SSL_CA',
                    1014 => false,
                ]
            ]
        ]
    ],
    'cache' => [
        'frontend' => [
            'default' => [
                'id_prefix' => 'acme_',
                'backend' => 'Magento\\Framework\\Cache\\Backend\\Redis',
                'backend_options' => [
                    'server' => 'tls://$REDIS_HOST',
                    'port' => '6380',
                    'password' => '$REDIS_PASSWORD',
                    'database' => '0'
                ]
            ],
            'page_cache' => [
                'id_prefix' => 'acme_fpc_',
                'backend' => 'Acme\\\\Cache\\\\Backend\\\\ClusterRedis',
                'backend_options' => [
                    'server' => 'tls://$REDIS_HOST',
                    'port' => '6380'
                ]
            ]
        ]
    ],
    'MAGE_MODE' => 'production'
];
EOL
