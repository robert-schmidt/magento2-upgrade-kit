<?php
return [
    'db' => [
        'table_prefix' => '',
        'connection' => [
            'default' => [
                'host' => 'db.example.com',
                'dbname' => 'magento',
                'initStatements' => 'SET NAMES utf8;',
                'driver_options' => [
                    \Pdo\Mysql::ATTR_SSL_CA => '/etc/ssl/certs/ca.pem',
                    1014 => false,
                ],
            ],
        ],
    ],
    'cache' => [
        'frontend' => [
            'default' => [
                'id_prefix' => 'acme_',
                'backend' => 'Magento\\Framework\\Cache\\Backend\\Redis',
                'backend_options' => [
                    'server' => 'cache.example.com',
                    'database' => '0',
                    'port' => '6379',
                ],
            ],
            'page_cache' => [
                'id_prefix' => 'acmefpc_',
                'backend' => 'redis',
                'backend_options' => [
                    'server' => 'cache.example.com',
                    'database' => 1,
                    'local_backend' => 'Cm_Cache_Backend_File',
                ],
            ],
        ],
    ],
    'session' => [
        'save' => 'redis',
        'redis' => [
            'host' => 'sessions.example.com',
            'database' => '2',
        ],
    ],
];
