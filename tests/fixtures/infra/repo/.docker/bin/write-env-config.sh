#!/bin/sh
# POSIX sh generator: dash's echo (and bash's with xpg_echo) treat \c as "stop output".
echo "<?php
return ['db' => ['connection' => ['default' => [
    'host' => 'db',
    'driver_options' => [1009 => '/etc/ssl/ca.pem', 1014 => false],
]]]];" > "${ENV_PHP_OUT}"
