<?php
return [
    'db' => [
        'connection' => [
            'default' => [
                'host' => 'db',
                'dbname' => 'shop',
                'initStatements' => 'SET NAMES utf8mb4 COLLATE utf8mb4_general_ci /*!80400 , SESSION restrict_fk_on_non_standard_key=OFF */;',
                'driver_options' => [
                    (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA) => '/etc/ssl/certs/db-ca.pem',
                    (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT) => true,
                    (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY) => true,
                ],
            ],
        ],
    ],
    'cache' => [
        'frontend' => [
            'default' => [
                'id_prefix' => 'acme_',
                'backend' => 'redis',
                'backend_options' => ['server' => 'redis.internal', 'port' => '6379', 'database' => '0'],
            ],
            'page_cache' => [
                'id_prefix' => 'acme_fpc_',
                'backend' => 'redis',
                'backend_options' => ['server' => '10.0.0.5', 'port' => '6379', 'database' => '1'],
            ],
            'acme_reports' => [
                'backend' => 'database',
            ],
        ],
    ],
    'session' => ['save' => 'redis', 'redis' => ['host' => 'tls://sessions.example.com', 'port' => '6380']],
];
