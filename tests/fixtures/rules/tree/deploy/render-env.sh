#!/usr/bin/env bash
# Writes app/etc/env.php from environment variables (unquoted heredoc: \\ becomes \ in the output).
set -euo pipefail
redis-cli -h "$REDIS_HOST" flushall

if [[ -n "${DB_SSL_CA:-}" ]]; then
cat > app/etc/env.php <<EOF
<?php
return [
    'db' => ['connection' => ['default' => [
        'host' => '${DB_HOST}',
        'initStatements' => 'SET NAMES utf8;',
        'driver_options' => [1009 => '${DB_SSL_CA}', 1014 => 0],
    ]]],
    'cache' => ['frontend' => [
        'default' => [
            'backend' => 'Magento\\\\Framework\\\\Cache\\\\Backend\\\\Redis',
            'backend_options' => ['server' => '${REDIS_HOST}', 'database' => '${REDIS_CACHE_DB}'],
        ],
        'page_cache' => ['backend' => '${CACHE_BACKEND}'],
    ]],
];
EOF
fi

rm -rf var/cache/* generated/code/*

cat > app/etc/env.php.l2 <<EOF
<?php
return ['cache' => ['frontend' => [
    'default' => [
        'backend' => 'remote_synchronized_cache',
        'backend_options' => ['remote_backend' => 'Acme\\\\Cache\\\\Backend\\\\Cluster', 'local_backend' => 'file', 'database' => '0'],
    ],
]]];
EOF

php bin/magento setup:config:set --session-save=redis --session-save-redis-db=2 -n
# after the var/cache/* glob above (which tokenizes as a PHP comment opener): must still be reported
redis-cli -h "$REDIS_HOST" -n 0 FLUSHDB
redis-cli -h "$REDIS_HOST" --raw keys 'acme:*' | xargs redis-cli del
