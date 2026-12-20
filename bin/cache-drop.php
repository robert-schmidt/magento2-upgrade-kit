#!/usr/bin/env php
<?php
/**
 * Empties the Magento cache WITHOUT starting Magento.
 *   php cache-drop.php <magento-root>
 * After a composer update the config cache still holds the old version's DI configuration; in developer mode
 * bin/magento then cannot start ("Cannot instantiate interface ..."), so cache:flush cannot be used to get out of it.
 * Removes var/cache and var/page_cache, and sends FLUSHDB to the database of every Redis/Valkey cache frontend in
 * app/etc/env.php. A database that the sessions use as well loses its cache keys (zc:*) only. Other databases are not
 * touched. No PHP extension needed.
 */
$root = rtrim($argv[1] ?? '', '/');
$env = $root !== '' ? @include "$root/app/etc/env.php" : null;
if (!is_array($env)) {
    fwrite(STDERR, "usage: cache-drop.php <magento-root>   (no readable app/etc/env.php there)\n");
    exit(64);
}
foreach (['var/cache', 'var/page_cache'] as $d) {
    if (is_dir("$root/$d")) {
        exec('rm -rf ' . escapeshellarg("$root/$d"));
        echo "removed $d\n";
    }
}
$say = function ($s, string ...$a): string { // one command in the Redis protocol, first line of the reply
    fwrite($s, '*' . count($a) . "\r\n" . implode('', array_map(fn($x) => '$' . strlen($x) . "\r\n$x\r\n", $a)));
    return rtrim((string)fgets($s));
};
$rc = 0;
$done = [];
$host = fn ($v): string => strtolower((string)preg_replace('#^[a-z]+://#i', '', (string)$v));
$sess = ($env['session']['save'] ?? '') === 'redis' ? (array)($env['session']['redis'] ?? []) : [];
foreach ($env['cache']['frontend'] ?? [] as $name => $f) {
    $o = $f['backend_options'] ?? [];
    if (empty($o['server']) || !preg_match('/redis|valkey/i', (string)($f['backend'] ?? ''))) {
        continue; // ponytail: a two-level cache (remote_backend_options) is not followed; flush it by hand
    }
    $srv = (string)$o['server'];
    $url = $srv[0] === '/' ? "unix://$srv" : (str_contains($srv, '://') ? $srv : "tcp://$srv") . ':' . ($o['port'] ?? 6379);
    $db = (string)(int)($o['database'] ?? 0);
    if (isset($done["$url/$db"])) {
        continue;
    }
    $done["$url/$db"] = true;
    $shared = $sess && $host($sess['host'] ?? '') === $host($srv) && (int)($sess['port'] ?? 6379) === (int)($o['port'] ?? 6379) && (int)($sess['database'] ?? 0) === (int)$db;
    // an alias ('redis', 'valkey': the 2.4.9 adapters) keeps its keys under another layout: nothing here knows which
    // keys of a shared database are the cache's
    if ($shared && !str_contains((string)$f['backend'], '\\') && !str_contains((string)$f['backend'], '_')) {
        echo "cache frontend $name: database $db on $srv: NOT emptied (the sessions are in it too, and backend '{$f['backend']}' does not keep its keys under zc:*: remove its keys yourself)\n";
        $rc = 1;
        continue;
    }
    $s = @stream_socket_client($url, $errno, $err, 5);
    $r = '-no connection: ' . $err;
    if ($s) {
        stream_set_timeout($s, 60);
        $r = '+OK';
        if ((string)($o['password'] ?? '') !== '') {
            $r = empty($o['username']) ? $say($s, 'AUTH', (string)$o['password']) : $say($s, 'AUTH', (string)$o['username'], (string)$o['password']);
        }
        $r = $r === '+OK' ? $say($s, 'SELECT', $db) : $r;
        // ponytail: KEYS in one script blocks the server while it runs: fine for a dev database, not for a big shared one
        $r = $r !== '+OK' ? $r : (!$shared ? $say($s, 'FLUSHDB') : $say($s, 'EVAL', "for _, k in ipairs(redis.call('KEYS', 'zc:*')) do redis.call('UNLINK', k) end return redis.status_reply('OK')", '0'));
        fclose($s);
    }
    echo "cache frontend $name: database $db on $srv: " . ($r === '+OK' ? ($shared ? 'the sessions are in it too: cache keys (zc:*) removed' : 'emptied') : 'NOT emptied (' . ltrim($r, '-') . ')') . "\n";
    $rc |= (int)($r !== '+OK');
}
exit($rc);
