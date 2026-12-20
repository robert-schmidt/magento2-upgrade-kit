<?php
$env = ['cache' => ['frontend' => ['default' => [
    'backend' => \Acme\Cache\Backend\Cluster::class,
    'backend_options' => ['server' => 'tls://cache.example.com', 'database' => 0],
]]]];
file_put_contents('app/etc/env.php', "<?php\nreturn " . var_export($env, true) . ";\n");
