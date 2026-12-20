<?php
/**
 * Regression check for bin/infra.php and bin/config-php.php (no network, no docker; needs bash).
 *   php tests/test-infra.php        exit 0 = all good
 * Fixtures: tests/fixtures/infra/repo (input), expected-8.4 / expected-8.5 (reviewed results), magento (config.php).
 */
$kit = dirname(__DIR__);
$fx = __DIR__ . '/fixtures/infra';
$tmp = sys_get_temp_dir() . '/kit-test-infra-' . getmypid();
$fail = 0;
$ok = function (bool $c, string $what) use (&$fail) { echo ($c ? 'ok   ' : 'FAIL ') . $what . "\n"; $fail += $c ? 0 : 1; };

function copyTree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $dst = $to . substr($f->getPathname(), strlen($from));
        $f->isDir() ? @mkdir($dst, 0777, true) : copy($f->getPathname(), $dst);
    }
}
function tree(string $dir): array
{
    $t = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $t[substr($f->getPathname(), strlen($dir) + 1)] = file_get_contents($f->getPathname());
    }
    ksort($t);
    return $t;
}
function sameTree(string $a, string $b): string
{
    [$x, $y] = [tree($a), tree($b)];
    foreach (array_unique(array_merge(array_keys($x), array_keys($y))) as $k) {
        if (($x[$k] ?? null) !== ($y[$k] ?? null)) return $k;
    }
    return '';
}
function load(string $f): array
{
    if (function_exists('opcache_invalidate')) opcache_invalidate($f, true); // the file is rewritten within the same second
    return require $f;
}
function run(string $cmd, array $env = []): array
{
    $prefix = '';
    foreach ($env as $k => $v) $prefix .= "$k=" . escapeshellarg($v) . ' ';
    exec($prefix . $cmd . ' 2>&1', $out, $rc);
    return [implode("\n", $out), $rc];
}
$php = escapeshellarg(PHP_BINARY);
$infra = function (string $repo, string $ver, string $mage, bool $dry = false) use ($php, $kit) {
    return run("$php " . escapeshellarg("$kit/bin/infra.php") . ' ' . escapeshellarg($repo) . " $ver $mage" . ($dry ? ' --dry-run' : ''),
        ['INFRA_PATHS' => 'Dockerfile .docker .github docker-compose.yml', 'MAGENTO_ROOT' => "$repo/src", 'MAGENTO_ENV_PHP' => '']);
};

// ---- infra.php: two hops 8.3 -> 8.4/2.4.8 -> 8.5/2.4.9 ----
copyTree("$fx/repo", "$tmp/hop");
[$out, $rc] = $infra("$tmp/hop", '8.4', '2.4.8');
$ok($rc === 0, 'infra 8.4/2.4.8 exits 0');
$ok(($d = sameTree("$tmp/hop", "$fx/expected-8.4")) === '', "infra 8.4/2.4.8 result equals expected-8.4" . ($d ? " (differs: $d)" : ''));
$ok(!str_contains($out, 'cache backend alias') && !str_contains($out, 'PDO attrs') && !str_contains($out, 'opcache package'), '2.4.8/8.4: no backend, PDO or opcache rewrite');
$ok(str_contains($out, "REPORT MySQL 8.0 server setting in docker-compose.yml:7: mysql:8.0-debian"), 'MySQL image is report-only');
$ok(str_contains($out, "REPORT MySQL 8.0 server setting in docker-compose.yml:8: --default-authentication-plugin=mysql_native_password"), 'MySQL auth flag is report-only');
$ok(str_contains($out, "'initStatements' => 'SET NAMES utf8mb4 COLLATE utf8mb4_general_ci /*!80400 , SESSION restrict_fk_on_non_standard_key=OFF */;'"), 'version-comment init statement is advised');
$ok(str_contains($out, "REPORT initStatements 'SET NAMES utf8' (utf8mb3) in .docker/bin/render-env.sh:16"), 'SET NAMES utf8 reported');
$ok(str_contains($out, 'WARN restrict_fk_on_non_standard_key outside a /*!80400 */ version comment in .docker/bin/render-env.sh:25'), 'unconditional restrict_fk warned');
$ok(str_contains($out, 'REPORT unpinned PECL build in Dockerfile: pecl install ds -> ds ') && !str_contains($out, 'apcu-5.1.24 ->'), 'unpinned pecl reported, pinned one not');
$ok(str_contains($out, 'REPORT unpinned git build in Dockerfile: git clone https://github.com/example/php-ext-acme.git'), 'unpinned git build reported');
$ok(str_contains($out, 'files changed: 12'), '8.4: 12 files changed');
$ok(str_contains($out, '    + phpquery -v 8.4'), 'phpquery -v 8.3 rewritten');
$ok(str_contains($out, "REPORT initStatements 'SET NAMES utf8' (utf8mb3) in .docker/bin/docker-entrypoint.sh:9")
    && str_contains($out, 'WARN restrict_fk_on_non_standard_key outside a /*!80400 */ version comment in .docker/bin/docker-entrypoint.sh:9'), 'env.php generator found by content (docker-entrypoint.sh): init statements checked');
$ok(str_contains($out, 'WARN PHP version older than 8.4 left in docker-compose.yml:14: php:8.3.12-cli'), 'pinned patch image tag is warned, not rewritten');

[$out, $rc] = $infra("$tmp/hop", '8.5', '2.4.9');
$ok($rc === 0, 'infra 8.5/2.4.9 exits 0');
$ok(($d = sameTree("$tmp/hop", "$fx/expected-8.5")) === '', "infra 8.5/2.4.9 after 8.4 equals expected-8.5" . ($d ? " (differs: $d)" : ''));
$ok(str_contains($out, "WARN 2.4.9 cache backend 'Magento\\\\Framework\\\\Cache\\\\Backend\\\\Redis' in .docker/bin/render-env.sh left as is"), 'class-name backend with tls:// server left as is + WARN');
$ok(str_contains($out, "WARN 2.4.9 cache backend 'Acme\\\\\\\\Cache\\\\\\\\Backend\\\\\\\\ClusterRedis' in .docker/bin/render-env.sh: not a known 2.4.9 alias"), 'unknown class backend warned');
$ok(!str_contains($out, "cache backend 'database'"), "known alias 'database' not warned (F25)");
$ok(str_contains($out, 'AC-17867') && str_contains($out, 'SymfonyAdapterProvider') && str_contains($out, 'non-TLS endpoint') && str_contains($out, 'MigrateRedisBackendConfig'), 'cache WARN names the three ways out and the data-patch trap');
$ok(str_contains($out, 'WARN zend_extension=opcache in Dockerfile.cli'), 'zend_extension=opcache outside .ini warned');
$ok(str_contains($out, 'files changed: 17'), '8.5: 17 files changed');
$ok((bool)preg_match('#^env\.php PDO attrs +\.docker/bin/docker-entrypoint\.sh$#m', $out), 'env.php generator found by content (docker-entrypoint.sh): PDO attrs rewritten');
$ok((bool)preg_match('#^env\.php PDO attrs +\.docker/magento/env\.php\.dist$#m', $out), 'env.php copy in an INFRA_PATHS dir is collected and rewritten');
$ok(!str_contains($out, 'PDO MySQL attribute integer or PDO::MYSQL_ATTR_* name left'), 'no PDO attribute left behind');
$ok(str_contains($out, 'WARN php8.5-opcache is still listed in .docker/ansible/php.yml'), 'opcache in YAML flow lists / as a mapping value: WARN, not removed');
$yml = file_get_contents("$fx/expected-8.5/.docker/ansible/php.yml");
$ok(str_contains($yml, 'name: [php8.5-cli, php8.5-opcache, php8.5-intl]') && str_contains($yml, 'name: [ php8.5-opcache, php8.5-fpm ]')
    && str_contains($yml, "name: php8.5-opcache\n") && !preg_match('/,\s*,|\[\s*,/', $yml), 'YAML flow lists stay valid (no empty entries)');
$ok(str_contains($yml, "apt-get install -y php8.5-cli\n") && str_contains($yml, 'PKGS: "php8.5-xml"'), 'opcache removed from whitespace-separated lists');
$dep = file_get_contents("$fx/expected-8.5/.github/dependabot.yml");
$ok(str_contains($dep, 'symfony/polyfill-php80"') && str_contains($dep, 'symfony/polyfill-php81"'), 'symfony/polyfill-php8x package names untouched');
$ok(str_contains(file_get_contents("$fx/expected-8.5/docker-compose.yml"), 'image: "php:8.5-fpm"')
    && str_contains(file_get_contents("$fx/expected-8.5/Dockerfile.cli"), 'COPY --from=php:8.5-cli ')
    && str_contains(file_get_contents("$fx/expected-8.5/.docker/config/xdebug.ini"), '/no-debug-non-zts-20250925/xdebug.so')
    && str_contains(file_get_contents("$fx/expected-8.5/.docker/config/apache-php.conf"), '/libphp8.5.so'), 'quoted image, COPY --from, extension API dir and libphp rewritten');

[$out] = $infra("$tmp/hop", '8.5', '2.4.9');
$ok(str_contains($out, 'files changed: 0') && sameTree("$tmp/hop", "$fx/expected-8.5") === '', 'running 8.5/2.4.9 again changes nothing');
$ok(!preg_match('/^    - /m', $out), 'second run prints no change lines');

// ---- one hop 8.3 -> 8.5, and dry-run ----
copyTree("$fx/repo", "$tmp/direct");
$infra("$tmp/direct", '8.5', '2.4.9');
$ok(($d = sameTree("$tmp/direct", "$fx/expected-8.5")) === '', '8.5/2.4.9 straight on the 8.3 tree equals expected-8.5' . ($d ? " (differs: $d)" : ''));
copyTree("$fx/repo", "$tmp/dry");
[$out] = $infra("$tmp/dry", '8.5', '2.4.9', true);
$ok(sameTree("$tmp/dry", "$fx/repo") === '' && str_contains($out, 'files that would change: 17'), 'dry-run writes nothing');

// ---- generated PHP: the rewritten driver_options survive a bash heredoc and parse ----
$gen = file_get_contents("$fx/expected-8.5/.docker/bin/render-env.sh");
preg_match_all("/^.*'driver_options' => \\[.*\\]$/m", $gen, $m);
$ok(count($m[0]) === 1, 'one single-line driver_options in the generator');
$snippet = "<?php\nreturn [\n" . $m[0][0] . "\n];\n";
[$expanded, $rc] = run('bash -c ' . escapeshellarg("cat <<EOL\n" . substr($snippet, 0, -1) . "\nEOL"), ['DB_SSL_CA' => '/etc/ssl/ca.pem']);
file_put_contents("$tmp/snippet.php", $expanded . "\n");
[$lint, $rc] = run("$php -l " . escapeshellarg("$tmp/snippet.php"));
$ok($rc === 0 && str_contains($expanded, '(class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA) => \'/etc/ssl/ca.pem\''), 'driver_options snippet expanded by bash heredoc parses with php -l');
[, $rc] = run('bash ' . escapeshellarg("$fx/expected-8.5/.docker/bin/render-env.sh"),
    ['ENV_PHP_OUT' => "$tmp/env.php", 'DB_HOST' => 'db', 'DB_NAME' => 'shop', 'DB_USER' => 'u', 'DB_PASSWORD' => 'p$w', 'DB_SSL_CA' => '/ca.pem', 'REDIS_HOST' => 'cache.example.com', 'REDIS_PASSWORD' => 'x']);
[$lint, $rc2] = run("$php -l " . escapeshellarg("$tmp/env.php"));
$ok($rc === 0 && $rc2 === 0, 'whole generated env.php parses with php -l');
if (extension_loaded('pdo_mysql')) {
    $env = load("$tmp/env.php");
    $ca = class_exists('Pdo\Mysql', false) ? constant('Pdo\Mysql::ATTR_SSL_CA') : constant('PDO::MYSQL_ATTR_SSL_CA');
    $vf = class_exists('Pdo\Mysql', false) ? constant('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') : constant('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT');
    $ok(array_keys($env['db']['connection']['default']['driver_options']) === [$ca, $vf], 'driver_options keys are SSL_CA/VERIFY_SERVER_CERT on PHP ' . PHP_VERSION . " ($ca, $vf)");
} else {
    echo "skip driver_options key values (no pdo_mysql in this PHP)\n";
}
// docker-entrypoint.sh: ints in 'default', '\\PDO::MYSQL_ATTR_*' (escaped once more for the heredoc) in 'indexer'
[, $rc] = run('bash ' . escapeshellarg("$fx/expected-8.5/.docker/bin/docker-entrypoint.sh"), ['ENV_PHP_OUT' => "$tmp/env2.php", 'DB_HOST' => 'db', 'DB_SSL_CA' => '/ca.pem']);
[$lint, $rc2] = run("$php -l " . escapeshellarg("$tmp/env2.php"));
$ok($rc === 0 && $rc2 === 0, 'heredoc generator with \\\\PDO::MYSQL_ATTR_* parses with php -l after the rewrite' . ($rc2 ? ": $lint" : ''));
if (extension_loaded('pdo_mysql')) {
    $c = load("$tmp/env2.php")['db']['connection'];
    $ok(array_keys($c['default']['driver_options']) === [$ca, $vf] && array_keys($c['indexer']['driver_options']) === [$ca, $vf], 'docker-entrypoint.sh driver_options keys are SSL_CA/VERIFY_SERVER_CERT');
}
// POSIX sh generator: echo "..." through dash (and bash with xpg_echo) must not stop at a backslash escape
foreach (array_unique(array_filter(['sh', is_executable('/bin/dash') ? '/bin/dash' : ''])) as $sh) {
    @unlink("$tmp/env3.php");
    [, $rc] = run("$sh " . escapeshellarg("$fx/expected-8.5/.docker/bin/write-env-config.sh"), ['ENV_PHP_OUT' => "$tmp/env3.php"]);
    [$lint, $rc2] = run("$php -l " . escapeshellarg("$tmp/env3.php"));
    $ok($rc === 0 && $rc2 === 0 && str_contains((string)@file_get_contents("$tmp/env3.php"), 'ATTR_SSL_VERIFY_SERVER_CERT) => false],'), "echo generator run by $sh writes a complete env.php that parses" . ($rc2 ? ": $lint" : ''));
}
[$lint, $rc] = run("$php -l " . escapeshellarg("$fx/expected-8.5/.docker/magento/env.php.dist"));
$ok($rc === 0, 'rewritten env.php.dist parses');

// ---- unreadable directory/file under INFRA_PATHS (non-root user), and the older '(\class_exists(' form is not wrapped again ----
@mkdir("$tmp/perm/.docker/mysql/data", 0777, true);
@mkdir("$tmp/perm/.docker/php", 0777, true);
file_put_contents("$tmp/perm/.docker/php/www.conf", "listen = /run/php/php8.3-fpm.sock\n");
file_put_contents("$tmp/perm/.docker/db.env", "DB_HOST=db\n"); // unreadable: must not count as changed (read as false -> "")
file_put_contents("$tmp/perm/.docker/php/env.php", "<?php\nreturn ['db' => ['connection' => ['default' => ['driver_options' => [(\\class_exists(\\Pdo\\Mysql::class, false) ? \\Pdo\\Mysql::ATTR_SSL_CA : \\PDO::MYSQL_ATTR_SSL_CA) => '/ca.pem']]]]];\n");
chmod("$tmp/perm/.docker/mysql/data", 0);
chmod("$tmp/perm/.docker/db.env", 0);
[$out, $rc] = run("$php " . escapeshellarg("$kit/bin/infra.php") . ' ' . escapeshellarg("$tmp/perm") . ' 8.5 2.4.9 --dry-run', ['INFRA_PATHS' => '.docker', 'MAGENTO_ENV_PHP' => '', 'MAGENTO_ROOT' => "$tmp/perm/src"]);
$ok($rc === 0 && str_contains($out, 'files that would change: 1') && (bool)preg_match('#^php version refs +\.docker/php/www\.conf$#m', $out),'unreadable subdirectory does not abort the run' . ($rc ? ": $out" : ''));
if (!is_readable("$tmp/perm/.docker/mysql/data")) {
    $ok(str_contains($out, 'Not read (no permission, skipped): ') && str_contains($out, '.docker/mysql/data') && str_contains($out, '.docker/db.env'), 'unreadable directory and file are listed as not read');
} else {
    echo "skip not-read listing (running as root)\n";
}
$ok(!str_contains($out, 'PDO attrs') && !str_contains($out, 'PDO MySQL attribute integer'), 'older (\\class_exists( expression is recognised: not wrapped again, no WARN');
chmod("$tmp/perm/.docker/mysql/data", 0755);
chmod("$tmp/perm/.docker/db.env", 0644);

// ---- config-php.php ----
copyTree("$fx/magento", "$tmp/m");
$cfg = load("$tmp/m/app/etc/config.php");
for ($i = 0; $i < 100; $i++) { // the script refuses to run with < 100 modules (vendor/ missing)
    $n = sprintf('Filler%03d', $i);
    @mkdir("$tmp/m/vendor/acme/filler/$n", 0777, true);
    file_put_contents("$tmp/m/vendor/acme/filler/$n/registration.php", "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_$n', __DIR__);\n");
    $cfg['modules']["Acme_$n"] = 1;
}
file_put_contents("$tmp/m/app/etc/config.php", "<?php\nreturn " . var_export($cfg, true) . ";\n");
$before = file_get_contents("$tmp/m/app/etc/config.php");
$cp = "$php " . escapeshellarg("$kit/bin/config-php.php") . ' ' . escapeshellarg("$tmp/m");
[$out, $rc] = run("$cp --dry-run");
$ok($rc === 0 && file_get_contents("$tmp/m/app/etc/config.php") === $before, 'config-php dry-run writes nothing');
$expectLines = [
    'remove  Acme_Legacy (registered in vendor_orig/, gone after composer update)',
    'keep    Acme_Ghost (not found on disk, not proven gone; left as is)',
    'add     Acme_SearchNext => 0 (depends on disabled Acme_Search)',
    'add     Acme_Chain => 0 (depends on disabled Acme_SearchNext)',
    'add     Acme_Forked => 1 (new)',
    'add     Acme_NewB => 1 (new)',
    'add     Acme_NewA => 1 (new)',
    'add     Acme_Test => 1 (new)',
];
$ok(array_slice(explode("\n", $out), 0, count($expectLines)) === $expectLines, 'config-php plan: proven-gone removed, unknown kept, new modules explicit in dependency order');
$ok(str_contains($out, 'WARN    Acme_Search is disabled but has etc/db_schema_whitelist.json') && substr_count($out, 'WARN') === 1, 'disabled module with db_schema_whitelist.json is a DROP-candidate WARN');
$ok(!str_contains($out, 'Acme_TestFixture'), 'registration.php under Test/_files is ignored');
[$out, $rc] = run($cp);
$mods = load("$tmp/m/app/etc/config.php")['modules'];
$ok($rc === 0 && array_keys(array_filter($mods, fn($k) => !str_contains($k, 'Filler'), ARRAY_FILTER_USE_KEY)) === ['Acme_Base', 'Acme_Search', 'Acme_Ghost', 'Acme_Custom', 'Acme_Deep', 'Acme_SearchNext', 'Acme_Chain', 'Acme_Forked', 'Acme_NewB', 'Acme_NewA', 'Acme_Test'], 'config.php module order after write');
$ok($mods['Acme_SearchNext'] === 0 && $mods['Acme_Chain'] === 0 && $mods['Acme_NewA'] === 1 && $mods['Acme_Ghost'] === 0 && count($mods) === 111, 'config.php values after write');
$after = file_get_contents("$tmp/m/app/etc/config.php");
[$out] = run($cp);
$ok(str_contains($out, 'config.php unchanged') && file_get_contents("$tmp/m/app/etc/config.php") === $after, 'config-php second run changes nothing');
exec('rm -rf ' . escapeshellarg("$tmp/m/vendor_orig"));
[$out] = run("$cp --dry-run");
$ok(str_contains($out, 'keep    Acme_Ghost (not found on disk, not proven gone: no vendor_orig/ snapshot; left as is)'), 'without vendor_orig/ nothing is removed');

// a new module without a <sequence> whose composer.json requires a disabled module is written as 0
$reg = fn(string $m) => "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, '$m', __DIR__);\n";
foreach (['off' => [], 'needs-off' => ['acme/module-off' => '*', 'php' => '*'], 'needs-on' => ['acme/module-unknown' => '*']] as $d => $require) {
    @mkdir("$tmp/m/vendor/acme/module-$d", 0777, true);
    file_put_contents("$tmp/m/vendor/acme/module-$d/registration.php", $reg('Acme_' . str_replace(' ', '', ucwords(str_replace('-', ' ', $d)))));
    file_put_contents("$tmp/m/vendor/acme/module-$d/composer.json", json_encode(['name' => "acme/module-$d", 'require' => $require]));
}
$cfg = load("$tmp/m/app/etc/config.php");
$cfg['modules']['Acme_Off'] = 0;
file_put_contents("$tmp/m/app/etc/config.php", "<?php\nreturn " . var_export($cfg, true) . ";\n");
[$out] = run("$cp --dry-run");
$ok(str_contains($out, 'add     Acme_NeedsOff => 0 (depends on disabled Acme_Off)') && str_contains($out, 'add     Acme_NeedsOn => 1 (new)'),
    'a new module whose composer.json requires a disabled module is added as 0');

// bin/upgrade-command.php: the class under the module's namespace and name; the item goes INTO an existing command list
$uc = fn(string $mod) => run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$kit/bin/upgrade-command.php") . ' ' . escapeshellarg("$tmp/u") . " $mod acme:setup:upgrade");
foreach (['Store', 'Bare'] as $mod) {
    @mkdir("$tmp/u/app/code/Acme/$mod/etc", 0777, true);
    file_put_contents("$tmp/u/app/code/Acme/$mod/registration.php", '<?php');
}
file_put_contents("$tmp/u/app/code/Acme/Store/etc/di.xml", <<<'XML'
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
    <type name="Magento\Framework\Console\CommandListInterface">
        <arguments>
            <argument name="commands" xsi:type="array">
                <item name="other" xsi:type="object">Acme\Store\Console\Command\Other</item>
            </argument>
        </arguments>
    </type>
</config>
XML);
[$out, $rc] = $uc('Acme_Store');
$cls = (string)@file_get_contents("$tmp/u/app/code/Acme/Store/Console/Command/SetupUpgradeNoImport.php");
$di = (string)@file_get_contents("$tmp/u/app/code/Acme/Store/etc/di.xml");
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg("$tmp/u/app/code/Acme/Store/Console/Command/SetupUpgradeNoImport.php") . ' 2>&1', $lint, $lrc);
$ok($rc === 0 && $lrc === 0 && str_contains($cls, 'namespace Acme\Store\Console\Command;') && str_contains($cls, "NAME = 'acme:setup:upgrade'") && !str_contains($cls, 'vendor:setup'),
    'upgrade-command.php writes the class with the module namespace and the command name');
$ok(substr_count($di, '<type name="Magento\Framework\Console\CommandListInterface">') === 1 && substr_count($di, '<item ') === 2
    && str_contains($di, "                <item name=\"setupUpgradeNoImport\" xsi:type=\"object\">Acme\\Store\\Console\\Command\\SetupUpgradeNoImport</item>\n                <item name=\"other\""),
    'upgrade-command.php adds one item to the existing command list of that di.xml, same indentation');
[$out, $rc] = $uc('Acme_Store');
$ok($rc === 0 && substr_count($out, 'unchanged') === 2 && $di === file_get_contents("$tmp/u/app/code/Acme/Store/etc/di.xml"), 'upgrade-command.php twice: nothing changes');
[$out, $rc] = $uc('Acme_Bare');
$di = (string)@file_get_contents("$tmp/u/app/code/Acme/Bare/etc/di.xml");
$ok($rc === 0 && @simplexml_load_string($di) !== false && str_contains($di, 'Acme\Bare\Console\Command\SetupUpgradeNoImport</item>'), 'upgrade-command.php creates di.xml for a module without one');
[$out, $rc] = $uc('Acme_Nope');
$ok($rc === 1 && !is_dir("$tmp/u/app/code/Acme/Nope"), 'upgrade-command.php: unknown module = exit 1, nothing written');
// a class that differs from the template (an older kit) is written again, never reported as unchanged
file_put_contents("$tmp/u/app/code/Acme/Store/Console/Command/SetupUpgradeNoImport.php", "<?php // older\n");
[$out, $rc] = $uc('Acme_Store');
$ok($rc === 0 && str_contains($out, 'written   ' . "$tmp/u/app/code/Acme/Store/Console/Command/SetupUpgradeNoImport.php")
    && file_get_contents("$tmp/u/app/code/Acme/Store/Console/Command/SetupUpgradeNoImport.php") === $cls, 'upgrade-command.php writes a class that differs from the template again');
// a command list the string search does not recognise (an extra attribute: a second <type> would be appended) or a
// self-closing "commands" array (the item would land outside it): exit 1, di.xml untouched
foreach (['Attr' => '<type name="Magento\Framework\Console\CommandListInterface" shared="true"><arguments><argument name="commands" xsi:type="array"></argument></arguments></type>',
          'Closed' => '<type name="Magento\Framework\Console\CommandListInterface"><arguments><argument name="commands" xsi:type="array"/></arguments></type>'] as $mod => $type) {
    @mkdir("$tmp/u/app/code/Acme/$mod/etc", 0777, true);
    file_put_contents("$tmp/u/app/code/Acme/$mod/registration.php", '<?php');
    file_put_contents("$tmp/u/app/code/Acme/$mod/etc/di.xml", $before = "<?xml version=\"1.0\"?>\n<config xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\">\n    $type\n</config>\n");
    [$out, $rc] = $uc("Acme_$mod");
    $ok($rc === 1 && file_get_contents("$tmp/u/app/code/Acme/$mod/etc/di.xml") === $before && str_contains($out, 'add this line by hand'),
        "upgrade-command.php: command list it cannot place the item in ($mod) = exit 1, di.xml untouched");
}
// the generated command hands core every token but its own name, options given before the name too (Symfony finds the
// command name behind --dry-run=1). Stubs of the few Symfony/Magento classes it touches.
file_put_contents("$tmp/u/stubs.php", <<<'PHP'
<?php
namespace Symfony\Component\Console\Input { interface InputInterface {}
    class ArgvInput implements InputInterface { public function __construct(public array $argv) {} public function setInteractive(bool $i): void {} public function isInteractive(): bool { return false; } } }
namespace Symfony\Component\Console\Output { interface OutputInterface {} class Out implements OutputInterface { public function writeln(string $s): void { echo strip_tags($s), "\n"; } } }
namespace Symfony\Component\Console\Command { class Command {
    public const SUCCESS = 0; public const FAILURE = 1; private $app;
    public function __construct(private ?string $name = null) { $this->configure(); }
    protected function configure(): void {}
    public function setName(string $n): static { $this->name = $n; return $this; } public function getName(): ?string { return $this->name; }
    public function setDescription(string $d): static { return $this; } public function ignoreValidationErrors(): void {}
    public function setApplication($a): void { $this->app = $a; } public function getApplication() { return $this->app; }
    public function run($in, $out): int { return $this->execute($in, $out); } } }
// core's UpgradeCommand reaches the import by $this->getApplication()->find(ConfigImportCommand::COMMAND_NAME)
namespace Magento\Setup\Console\Command { class UpgradeCommand {} }
namespace {
    class App { private array $c = []; public function add($c): void { $c->setApplication($this); $this->c[$c->getName()] = $c; } public function find(string $n) { return $this->c[$n]; } }
    class CoreUpgrade extends Symfony\Component\Console\Command\Command { protected function execute($in, $out): int { echo json_encode($in->argv), "\n"; return 0; } }
    require $argv[1];
    $app = new App(); $app->add(new CoreUpgrade('setup:upgrade')); $app->add($cmd = new Acme\Store\Console\Command\SetupUpgradeNoImport());
    $_SERVER['argv'] = array_slice($argv, 2);
    exit($cmd->run(new Symfony\Component\Console\Input\ArgvInput([]), new Symfony\Component\Console\Output\Out()));
}
PHP);
$cli = fn(string $args) => run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tmp/u/stubs.php") . ' ' . escapeshellarg("$tmp/u/app/code/Acme/Store/Console/Command/SetupUpgradeNoImport.php") . " bin/magento $args");
[$out, $rc] = $cli('--dry-run=1 -n acme:setup:upgrade --keep-generated');
[$out2, $rc2] = $cli('acme:setup:upgrade --dry-run=1');
$ok($rc === 0 && str_contains($out, '["","setup:upgrade","--dry-run=1","-n","--keep-generated"]') && $rc2 === 0 && str_contains($out2, '["","setup:upgrade","--dry-run=1"]'),
    'the generated command passes core every option, also those given before its name');

// the command already in the module's list under an item name of its own (registered by hand): unchanged, exit 0
file_put_contents("$tmp/u/app/code/Acme/Store/etc/di.xml", $before = str_replace('name="setupUpgradeNoImport"', 'name="acmeSetupUpgrade"', (string)file_get_contents("$tmp/u/app/code/Acme/Store/etc/di.xml")));
[$out, $rc] = $uc('Acme_Store');
$ok($rc === 0 && str_contains($before, 'name="acmeSetupUpgrade"') && file_get_contents("$tmp/u/app/code/Acme/Store/etc/di.xml") === $before, 'upgrade-command.php: the command already listed under another item name = unchanged');
exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "\n$fail FAILED\n" : "\nall infra checks passed\n";
exit($fail ? 1 : 0);
