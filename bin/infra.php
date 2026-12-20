<?php
/**
 * Rewrites build/runtime files for a target PHP / Magento:
 * Dockerfiles, docker/, CI configs, shell scripts, templates, cron files, docker-compose, and app/etc/env.php.
 *   INFRA_PATHS="Dockerfile .docker ..." MAGENTO_ROOT=... php infra.php <repo-root> <8.4|8.5> <2.4.8|2.4.9> [--dry-run]
 * INFRA_PATHS are relative to <repo-root> (defaults in kit.env). Prints every change; review with git diff.
 * WARN/REPORT lines are never applied: they need a decision (DB server, cache TLS, connection charset, pinning).
 */
[$_, $repo, $php, $mage] = $argv + [null, null, null, null];
$dry = in_array('--dry-run', $argv, true);
if (!$repo || !preg_match('/^8\.[1-9]$/', (string)$php) || !in_array($mage, ['2.4.8', '2.4.9'], true)) {
    fwrite(STDERR, "usage: php infra.php <repo-root> <8.4|8.5> <2.4.8|2.4.9> [--dry-run]\n"); exit(2);
}
$repo = rtrim($repo, '/');
$minor = (int)substr($php, 2);
$old = '8\.[0-' . ($minor - 1) . ']';   // any older 8.x: running twice, or 8.4 then 8.5, never rewrites the target itself
$oldA = '8[0-' . ($minor - 1) . ']';    // Alpine style: php83, php-fpm83
$api = ['20200930', '20210902', '20220829', '20230831', '20240924', '20250925']; // PHP extension API number of 8.0 ... 8.5

// PDO MySQL attribute integers as PHP 8.3/8.4 (mysqlnd) number them. PHP 8.5 dropped DIRECT_QUERY from the enum,
// so 1005+ shift down by one (SSL_CA 1009 -> 1008, VERIFY_SERVER_CERT 1014 -> 1013, 1014 = LOCAL_INFILE_DIRECTORY).
$pdoAttr = [1000 => 'USE_BUFFERED_QUERY', 'LOCAL_INFILE', 'INIT_COMMAND', 'COMPRESS', 'DIRECT_QUERY', 'FOUND_ROWS',
    'IGNORE_SPACE', 'SSL_KEY', 'SSL_CERT', 'SSL_CA', 'SSL_CAPATH', 'SSL_CIPHER', 'SERVER_PUBLIC_KEY', 'MULTI_STATEMENTS',
    'SSL_VERIFY_SERVER_CERT', 'LOCAL_INFILE_DIRECTORY'];
// Same value on 8.3, 8.4 and 8.5, no deprecation on 8.5 (the PDO:: branch is never evaluated there), and free of
// quotes and '$', so it survives unchanged inside a bash heredoc, a "..." or a '...' string that generates env.php.
// Only \P and \M follow a backslash: no escape for bash, dash/xpg echo or printf (\c would stop their output there).
$pdoExpr = fn(string $a) => "(class_exists(\\Pdo\\Mysql::class, false) ? \\Pdo\\Mysql::ATTR_$a : \\PDO::MYSQL_ATTR_$a)";
// matches the expression with any backslash run (also '\class_exists', written by earlier versions of this script)
$pdoGuard = '\(\\\\{0,4}class_exists\(\\\\{0,4}Pdo\\\\{1,4}Mysql::class, false\) \? \\\\{0,4}Pdo\\\\{1,4}Mysql::ATTR_\w+ : \\\\{0,4}PDO::MYSQL_ATTR_\w+\)';
// 1-4 backslashes: env.php itself, or a heredoc/"..." generator that escapes them once more
$redisClass = '\\\\{0,4}(?:Magento\\\\{1,4}Framework\\\\{1,4}Cache\\\\{1,4}Backend\\\\{1,4}Redis|Cm_Cache_Backend_Redis)';
// 2.4.9 GA builds redis://host:port/db from 'server': only a bare host name/IP works there (no scheme, socket or variable)
$plainServers = function (string $src): bool {
    preg_match_all('/[\'"]server[\'"]\s*=>\s*([^,\n\])]+)/', $src, $m);
    return $m[1] && !array_filter($m[1], fn($v) => !preg_match('/^([\'"])[A-Za-z0-9][A-Za-z0-9.-]*\1$/', trim($v)));
};

$rules = [
    // php8.3 / php-fpm8.3 / php8.3-fpm.sock|.pid|.log / /usr/bin/php8.3 / phpize8.3 / php-config8.3 / php-cgi8.3 / phpdbg8.3 / libphp8.3.so
    ['php version refs', "/\\b((?:lib)?php(?:-fpm|-cgi|-config|dbg|ize)?)$old\\b(?!\\.\\d)/", fn($m) => $m[1] . $php, '*'],
    // php83 / php83-fpm / /etc/php83 / php-fpm83, not package names such as symfony/polyfill-php83
    ['php version refs (alpine)', "/(?<![\\w-])(php(?:-fpm)?)$oldA\\b/", fn($m) => $m[1] . '8' . $minor, '*'],
    // phpenmod/phpdismod/phpquery -v 8.3, pecl -d php_suffix=8.3
    ['php version (tool flags)', "/(\\bphp(?:enmod|dismod|query)\\b[^\\n]*?\\s-v\\s*|\\bphp_suffix\\s*=\\s*)$old\\b(?!\\.\\d)/", fn($m) => $m[1] . $php, '*'],
    // CI/env/images: php-version: '8.3' / PHP_VERSION=8.3 / ENV PHP_VERSION 8.3 / image: "php:8.3-fpm" / FROM php:8.3-cli / COPY --from=php:8.3-cli (also --mount=...,from=)
    ['php version (CI/env/image)', "/\\b(php[-_]?version\\s*[:=]\\s*['\"]?|ENV\\s+PHP_VERSION\\s+['\"]?|(?:image:\\s*['\"]?|from=|FROM\\s+(?:--platform=\\S+\\s+)?)[\\w.\\/-]*php:)$old\\b(?!\\.\\d)/i", fn($m) => $m[1] . $php, '*'],
    ['php etc path', "#(/php/)$old\\b(?!\\.\\d)#", fn($m) => $m[1] . $php, '*'],
    // extension dir of the official images: zend_extension=/usr/local/lib/php/extensions/no-debug-non-zts-20230831/xdebug.so
    ['php extension API dir', '/(\b(?:no-)?debug-(?:non-)?zts-)(' . implode('|', array_slice($api, 0, $minor)) . ')\b/', fn($m) => $m[1] . ($api[$minor] ?? $m[2]), '*'],
    // composer pinned to an old 2.x -> latest 2.x (2.4.8 needs >=2.9.3, 2.4.9 lists 2.10)
    ['composer version', '/(composer-setup\.php|installer \| php --[^\n]*?)--version=2\.\d+\.\d+/', fn($m) => $m[1] . '--2', 'Dockerfile'],
    ['composer version', '/--filename=composer --version=2\.\d+\.\d+/', fn() => '--filename=composer --2', 'Dockerfile'],
    ['composer version', '/(--from=composer:)2\.\d+(?:\.\d+)?\b/', fn($m) => $m[1] . '2', 'Dockerfile'],
    ['composer version', '/(\bcomposer(?:\.phar)?\s+self-update\s+(?:-\S+\s+)*)2\.\d+\.\d+\b/', fn($m) => $m[1] . '--2', '*'],
];
if ($minor >= 5) {
    // opcache is always built in since 8.5: there is no php8.5-opcache package, and loading it warns.
    // Removed only where the result stays valid: inside a whitespace-separated package list (not after '- ', ',', '[', '{'
    // or a 'key:', not before ',' or ']'), or a whole continuation line. Anything else is left to the WARN below.
    $pkg = 'php' . preg_quote($php, '/') . '-opcache';
    $rules[] = ["no php$php-opcache package", "/(?<=[^\\s\\\\,\\[{:-])[ \\t]+{$pkg}(?=[\\s\\\\;\"']|$)/", fn() => '', '*'];
    $rules[] = ["no php$php-opcache package", "/^[ \\t]*{$pkg}[ \\t]*\\\\[ \\t]*\\n/m", fn() => '', '*'];
    $rules[] = ["no php$php-opcache package", "/[ \\t]*\\\\[ \\t]*\\n[ \\t]*{$pkg}[ \\t]*$/m", fn() => '', '*'];
    $rules[] = ["no zend_extension=opcache on $php", '/^([ \t]*)(zend_extension\s*=\s*\S*opcache\S*)/m', fn($m) => $m[1] . '; ' . $m[2] . ' ; built in since PHP 8.5', 'ini'];
    // driver_options keys: raw PDO MySQL integers and deprecated PDO::MYSQL_ATTR_* names -> version-proof expression
    $rules[] = ['env.php PDO attrs', '/([\'"]driver_options[\'"]\s*=>\s*(?:array\s*)?)(?<b>[\[(](?:[^\[\]()\'"]++|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|(?&b))*+[\])])/',
        // the whole backslash run before PDO is replaced: a generator may escape it once more (\\PDO in a heredoc)
        fn($m) => $m[1] . preg_replace_callback("/$pdoGuard|(?<![\\w.'\"\$\\\\])(10(?:0\\d|1[0-5]))(?=\\s*=>)|\\\\{0,4}\\bPDO::MYSQL_ATTR_(\\w+)/",
            fn($x) => isset($x[2]) && $x[2] !== '' ? $pdoExpr($x[2]) : (isset($x[1]) && $x[1] !== '' ? $pdoExpr($pdoAttr[(int)$x[1]]) : $x[0]), $m['b']), 'env'];
}
if ($mage === '2.4.9') {
    // 2.4.9 GA (symfony/cache) silently falls back to var/cache/symfony files for class-name backends (magento/magento2#41213).
    // The 'redis' alias builds a plain redis:// DSN, so rewrite only when every 'server' in the file is a bare host.
    $rules[] = ['2.4.9 cache backend alias', "/(['\"]backend['\"]\\s*=>\\s*)['\"]{$redisClass}['\"]/", fn($m, $src) => $plainServers($src) ? $m[1] . "'redis'" : $m[0], 'env'];
}

$files = $unread = [];
$envPhp = getenv('MAGENTO_ENV_PHP') ?: rtrim(getenv('MAGENTO_ROOT') ?: $repo, '/') . '/app/etc/env.php';
$infraPaths = preg_split('/\s+/', trim(getenv('INFRA_PATHS') ?: 'Dockerfile docker .docker pipelines .github .gitlab-ci.yml bitbucket-pipelines.yml azure-pipelines.yml bin docker-compose.yml docker-compose.override.yml docker-compose.dev.yml compose.yml compose.yaml'));
foreach (array_merge(array_map(fn($p) => "$repo/$p", $infraPaths), [$envPhp]) as $abs) {
    if (is_file($abs)) $files[] = $abs;
    elseif (is_dir($abs) && !is_readable($abs)) $unread[] = $abs;
    // CATCH_GET_CHILD: an unreadable subdirectory (a bind-mounted MySQL datadir, non-root user) is skipped, not fatal
    elseif (is_dir($abs)) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD) as $f) {
        if ($f->isDir()) { if (!$f->isReadable()) $unread[] = $f->getPathname(); continue; }
        // extension-less files (crontab, bin/start), templates and env.php copies are included; binaries are skipped below
        if ($f->isFile() && $f->getSize() < 1048576 && !preg_match('#/(\.git|node_modules)/#', $f->getPathname())
            && preg_match('/(\.(sh|bash|ya?ml|conf|cnf|ini|env|tpl|tmpl|j2|template|cron)|Dockerfile[^\/]*|^[^.]+|(?:^|\.)env\.php[^\/]*)$/', $f->getFilename())) $files[] = $f->getPathname();
    }
}
foreach (['Dockerfile*', 'docker-compose*.y*ml', 'compose.y*ml'] as $g) foreach (glob("$repo/$g") ?: [] as $f) $files[] = $f;
$files = array_values(array_filter(array_unique($files), function ($f) use (&$unread) {
    if (!is_readable($f)) { $unread[] = $f; return false; }
    return !str_contains((string)file_get_contents($f, false, null, 0, 8192), "\0");
}));

$kind = fn(string $f) => match (true) {
    str_contains(basename($f), 'Dockerfile') => 'Dockerfile',
    str_ends_with($f, '.ini') => 'ini',
    $f === $envPhp || (bool)preg_match('#(^|[/.])env\.php[^/]*$|(env|config)[^/]*\.(sh|bash|tpl|tmpl|j2|template)$#', $f) => 'env', // env.php and scripts that generate it
    default => 'other',
};
// env.php content in a file of any name or kind (docker-entrypoint.sh, start.sh, a Dockerfile RUN echo, ...):
// the env.php rules and checks apply to it as well
$isEnv = fn(string $f, string $code) => $kind($f) === 'env' || (bool)preg_match('/[\'"](?:driver_options|initStatements|backend_options)[\'"]\s*=>/', $code);
$rel = fn(string $f) => str_starts_with($f, "$repo/") ? substr($f, strlen($repo) + 1) : $f;
$lineOf = fn(string $code, int $off) => substr_count($code, "\n", 0, $off) + 1;
$changed = 0; $after = [];
foreach ($files as $f) {
    $code = file_get_contents($f); $orig = $code;
    foreach ($rules as [$name, $re, $fn, $scope]) {
        if ($scope !== '*' && $scope !== $kind($f) && !($scope === 'env' && $isEnv($f, $orig))) continue;
        $code = preg_replace_callback($re, function ($m) use ($fn, $name, $f, $rel, $orig) {
            $new = $fn($m, $orig);
            if ($new !== $m[0]) printf("%-34s %s\n    - %s\n    + %s\n", $name, $rel($f), trim($m[0]), trim($new));
            return $new;
        }, $code);
    }
    $after[$f] = $code;
    if ($code !== $orig) { $changed++; if (!$dry) file_put_contents($f, $code); }
}

// ---- report-only items: printed for every target, never applied ----
$notes = 0;
$say = function (string $s) use (&$notes) { $notes++; echo $s, "\n"; };
$mysql = $dbInit = $cacheHelp = false;
echo "\n";
foreach ($after as $f => $code) {
    $k = $kind($f);
    // MySQL server image/flags: switching an 8.0 datadir to 8.4 is one-way and drops native-password logins
    if (preg_match_all('/(?<![\w.-])(?:[\w.-]+\/)*(?:mysql|mysql-server|percona|percona-server):8\.0\b[\w.-]*|(?<![\w-])(?:--)?default[-_]authentication[-_]plugin\b[^\s"\']*/i', $code, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[0] as [$hit, $off]) $say(sprintf('REPORT MySQL 8.0 server setting in %s:%d: %s', $rel($f), $lineOf($code, $off), $hit));
        $mysql = true;
    }
    // unpinned extension builds pick up new majors at the next image build
    $logical = preg_replace('/\\\\\r?\n/', ' ', $code);
    if (preg_match_all('/\bpecl\b[^&;|\n]*?\binstall\b([^&;|\n]*)/', $logical, $mm)) foreach ($mm[1] as $args) {
        $loose = array_filter(preg_split('/\s+/', trim($args)), fn($t) => preg_match('/^(?:channel:\/\/[\w.\/]+\/)?[A-Za-z][\w]*$/', $t));
        if ($loose) $say(sprintf('REPORT unpinned PECL build in %s: pecl install %s -> %s install whatever is newest when the image is built%s. Pin a version (pecl install <name>-<version>) or use a distro package.', $rel($f), trim($args), implode(', ', $loose),
            in_array('ds', $loose, true) ? ' (ds 2.0 removed Vector/Deque/Stack/Queue/PriorityQueue; ds-1.8.0 supports PHP 8.2-8.5)' : ''));
    }
    if (str_contains($code, 'phpize') && preg_match_all('/\bgit\s+clone\b([^&;|\n]*)/', $logical, $mm, PREG_OFFSET_CAPTURE)) foreach ($mm[1] as [$args, $off]) {
        if (!preg_match('/(?:^|\s)(?:-b|--branch)[\s=]\S+/', $args) && !preg_match('/\bgit\s+(?:-C\s+\S+\s+)?checkout\b/', substr($logical, $off, 400))) {
            $say(sprintf('REPORT unpinned git build in %s: git clone%s -> builds the default branch as it is at image build time. Pin a tag or commit (git clone --branch <tag> ...).', $rel($f), rtrim($args)));
        }
    }
    if ($minor >= 5) {
        if (preg_match('/\bphp' . preg_quote($php, '/') . '-opcache\b/', $code)) $say("WARN php$php-opcache is still listed in {$rel($f)}: there is no such package (opcache is built in since 8.5). Remove it by hand.");
        if ($k !== 'ini' && preg_match('/^[^;#\n]*zend_extension\s*=\s*\S*opcache/m', $code)) $say("WARN zend_extension=opcache in {$rel($f)}: opcache is built in since 8.5 and loading it warns. Remove it by hand.");
    }
    // older PHP versions the rules above do not rewrite: a pinned patch tag (php:8.3.12-cli), php@8.3, php-8.3
    if (preg_match_all("/\\bphp[\\w.:@\\/-]{0,30}?(?<![\\d.])$old(?!\\d)[\\w.-]*/i", $code, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[0] as [$hit, $off]) $say(sprintf('WARN PHP version older than %s left in %s:%d: %s (not rewritten here: set it by hand).', $php, $rel($f), $lineOf($code, $off), $hit));
    }
    if (!$isEnv($f, $code)) continue;
    if ($minor >= 5 && preg_match('/[\'"]driver_options[\'"]/', $code)
        && preg_match('/(?<![\w.\'"$\\\\])10(?:0\d|1[0-5])\s*=>|\bPDO::MYSQL_ATTR_\w+/', preg_replace("/$pdoGuard/", '', $code))) {
        $say("WARN PDO MySQL attribute integer or PDO::MYSQL_ATTR_* name left in {$rel($f)}: on PHP 8.5 the integers mean other attributes (1009 = SSL_CAPATH, 1014 = LOCAL_INFILE_DIRECTORY) and the names are deprecated. Use " . $pdoExpr('SSL_CA') . '.');
    }
    // connection init statements (connection charset, MySQL 8.4 FK restriction)
    if (preg_match_all('/SET\s+NAMES\s+[\'"]?utf8(?!mb4)\b[^;\'"]*/i', $code, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[0] as [$hit, $off]) $say(sprintf("REPORT initStatements '%s' (utf8mb3) in %s:%d: 2.4.8-p5+/2.4.9 setup:upgrade strips 'SET NAMES utf8;' from env.php and then connects with utf8mb4 (2.4.8 moves tables to utf8mb4); a script that rewrites env.php at every start puts it back. Not changed here (connection charset).", trim($hit), $rel($f), $lineOf($code, $off)));
        $dbInit = true;
    }
    $noVersionComment = preg_replace('/\/\*!\d{5,6}\s.*?\*\//s', '', $code);
    if (preg_match_all('/restrict_fk_on_non_standard_key/', $noVersionComment, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[0] as [$hit, $off]) $say(sprintf('WARN restrict_fk_on_non_standard_key outside a /*!80400 */ version comment in %s:%d: the variable exists only on MySQL >= 8.4, so on 8.0 every connection fails (ERROR 1193 unknown system variable). Gate it on the server version or use the statement below.', $rel($f), $lineOf($noVersionComment, $off)));
        $dbInit = true;
    }
    // cache backends
    if (!preg_match_all('/[\'"]backend[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]/', $code, $mm)) continue;
    $tls = (bool)preg_match('/[\'"]server[\'"]\s*=>\s*[\'"](?:tls|ssl|rediss|tlsv[\d.]+):\/\//i', $code);
    foreach (array_unique($mm[1]) as $b) {
        $alias = strtolower(ltrim(preg_replace('/\\\\+/', '\\', $b), '\\'));
        if ($mage === '2.4.8') {
            if (in_array($alias, ['redis', 'valkey'], true)) $say("WARN 2.4.8 cache backend '$b' in {$rel($f)}: 2.4.8 has no '$alias' alias, so it silently becomes a file cache (var/cache). Keep the class name (Magento\\Framework\\Cache\\Backend\\Redis) until the code runs 2.4.9.");
            continue;
        }
        if (in_array($alias, ['redis', 'valkey'], true) && $tls) {
            $say("WARN 2.4.9 cache backend '$b' in {$rel($f)} with a tls:// server: 2.4.9 GA builds a plain redis:// DSN for the alias, the connection fails and every instance silently uses its own file cache.");
            $cacheHelp = true;
        } elseif (preg_match("/^$redisClass$/i", $b)) {
            $say("WARN 2.4.9 cache backend '$b' in {$rel($f)} left as is: its 'server' values are missing or not all a bare host (tls://, socket, variable, ...), so the 'redis' alias cannot be proven to work. On 2.4.9 GA the class name silently becomes a per-instance file cache (var/cache/symfony).");
            $cacheHelp = true;
        } elseif (!in_array($alias, ['redis', 'valkey', 'memcached', 'libmemcached', 'file', 'database', 'apc', 'apcu', 'two_levels', 'twolevel',
            'symfony_l2', 'l2_symfony', 'symfony_l2_cache', 'magento\framework\cache\backend\symfonyl2cache'], true)) {
            $say("WARN 2.4.9 cache backend '$b' in {$rel($f)}: not a known 2.4.9 alias -> silently falls back to var/cache/symfony files (magento/magento2#41213). Port it to a SymfonyAdapterProvider preference, or back-port the legacy path (see below).");
            $cacheHelp = true;
        }
    }
}
if ($mysql) echo <<<TXT
    MySQL 8.0 -> 8.4 is its own release step (code first, DB later): nothing above was changed. When you do it, by hand:
      image: mysql:8.4 (or the 8.4 tag of your image)
      drop --default-authentication-plugin (removed in 8.4: mysqld does not start with it)
      add --mysql-native-password=ON while accounts still use mysql_native_password (off by default in 8.4: ERROR 1524),
        or first: ALTER USER '<user>'@'%' IDENTIFIED WITH caching_sha2_password BY '<password>';
      set restrict_fk_on_non_standard_key the way production will; a local-only OFF hides the ERROR 6125/1553 production would hit.
    The first 8.4 start on an 8.0 data directory upgrades it in place and cannot be undone: dump it or copy the volume first.

TXT;
if ($dbInit) echo <<<'TXT'
    Recommended initStatements (both 'default' and 'indexer' connections):
      'initStatements' => 'SET NAMES utf8mb4 COLLATE utf8mb4_general_ci;'
    or, while the server is 8.0 or 8.4 and restrict_fk_on_non_standard_key cannot be set OFF on the server, one statement:
      'initStatements' => 'SET NAMES utf8mb4 COLLATE utf8mb4_general_ci /*!80400 , SESSION restrict_fk_on_non_standard_key=OFF */;'
    8.0 skips the /*!80400 */ part, 8.4 runs it. Checked through PDO on MySQL 8.0 and 8.4 (MariaDB 11.8 ignores it);
    lab-test it against your own server or managed service before it ships.

TXT;
if ($cacheHelp) echo <<<'TXT'
    2.4.9 GA cache ways out (the alias path has no TLS, no cluster and falls back to files on any connection error):
      1. back-port the legacy class-name path (Adobe quality patch AC-17867, also in 2.4.10) and keep the class name;
      2. a TLS-aware preference for Magento\Framework\Cache\Frontend\Adapter\SymfonyAdapterProvider (public
         createAdapter()/createTagAdapter(), rediss:// DSN), then backend 'redis';
      3. a non-TLS endpoint inside a private network, then backend 'redis' with a bare host.
    Trap: the 2.4.9 GA data patch Magento\Backend\Setup\Patch\Data\MigrateRedisBackendConfig rewrites
    'Magento\Framework\Cache\Backend\Redis' to 'redis' (and ...\Valkey to 'valkey') in env.php at the first 2.4.9
    setup:upgrade. With way 1 apply AC-17867 (it deletes the patch) before that run, or use a class name outside that map.

TXT;
if ($unread) echo 'Not read (no permission, skipped): ' . implode(', ', array_map($rel, array_slice($unread, 0, 5))) . (count($unread) > 5 ? ' and ' . (count($unread) - 5) . ' more' : '') . "\n";
echo ($dry ? 'files that would change' : 'files changed') . ": $changed\n";
echo "WARN/REPORT items: $notes (not applied: each needs a decision)\n";
echo "Not automated (check by hand): managed DB server parameters, CI config outside this repo, and every WARN/REPORT above.\n";
