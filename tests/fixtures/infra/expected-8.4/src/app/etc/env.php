<?php
return [
    'db' => [
        'connection' => [
            'default' => [
                'host' => 'db',
                'dbname' => 'shop',
                'initStatements' => 'SET NAMES utf8mb4 COLLATE utf8mb4_general_ci /*!80400 , SESSION restrict_fk_on_non_standard_key=OFF */;',
                'driver_options' => [
                    \PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/db-ca.pem',
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                    1000 => true,
                ],
            ],
        ],
    ],
    'cache' => [
        'frontend' => [
            'default' => [
                'id_prefix' => 'acme_',
                'backend' => 'Magento\\Framework\\Cache\\Backend\\Redis',
                'backend_options' => ['server' => 'redis.internal', 'port' => '6379', 'database' => '0'],
            ],
            'page_cache' => [
                'id_prefix' => 'acme_fpc_',
                'backend' => 'Cm_Cache_Backend_Redis',
                'backend_options' => ['server' => '10.0.0.5', 'port' => '6379', 'database' => '1'],
            ],
            'acme_reports' => [
                'backend' => 'database',
            ],
        ],
    ],
    'session' => ['save' => 'redis', 'redis' => ['host' => 'tls://sessions.example.com', 'port' => '6380']],
];
