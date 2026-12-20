<?php
// Adobe Commerce 2.4.8 -> 2.4.9 breaking changes. Sources: 2.4.9 release notes, BIC reference 2-4-8-to-2-4-9,
// symfony/console 7.4 Command.php (execute(): int, isEnabled(): bool; untyped in 6.4).

// The file's class provably extends Symfony's Command directly: FQCN, or a `use` import (optionally aliased).
$sfCommand = '\bextends\s+\\\\?Symfony\\\\Component\\\\Console\\\\Command\\\\Command\b'
    . '|\buse\s+\\\\?Symfony\\\\Component\\\\Console\\\\Command\\\\Command(?:\s+as\s+(\w+))?\s*;[\s\S]*?\bclass\s+\w+\s+extends\s+(?(1)\1|Command)\b';
// isEnabled(): bool must stay safe on 8.3 / Symfony 6.4, where Application::add() calls isEnabled() for every command
// on every bin/magento run: a non-bool return (or running off the end: null) would then be a TypeError. So the body
// (no comments, closures, yield) must end in a top-level return (one directly after ; { or }, so not the brace-less
// body of an if/else/loop), and each return must be true/false, or !/(bool) applied to one
// variable/constant/call/property chain.
$boolBody = function (string $body): bool {
    if (preg_match('~//|/\*|#|\bfunction\b|\bfn\b|\byield\b~i', $body)) return false;
    $body = preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', "''", $body);
    if (!preg_match('/[;{}]\s*return\b[^;]*;\s*\}\s*$/i', $body) || !preg_match_all('/\breturn\b([^;]*);/i', $body, $r)) return false;
    foreach ($r[1] as $e) {
        $e = trim($e);
        if (preg_match('/^(?:true|false)$/i', $e)) continue;
        if (!preg_match('/^(?:\(\s*bool\s*\)|!)\s*(.+)$/is', $e, $op)) return false;
        $op = $op[1];
        do { $op = preg_replace('/\([^()]*\)|\[[^\[\]]*\]/', '@', $op, -1, $n); } while ($n); // (args), [dim] -> @
        if (!preg_match('/^\\\\?\$?\w+(?:\\\\\w+)*(?:@|(?:\??->|::)\$?\w+)*$/', $op)) return false;
    }
    return true;
};
// 2.4.9 GA cache backend aliases (SymfonyAdapterProvider::$adapterTypeMap + Factory's symfony_l2 names). Any other
// value, a class name included, silently becomes a per-instance filesystem cache (magento/magento2#41213).
$cacheAliases = 'file|redis|valkey|database|memcached|libmemcached|apc|apcu|two_levels|twolevel|symfony_l2|l2_symfony|symfony_l2_cache';
$backendKeys = 'backend|slow_backend|fast_backend|remote_backend|local_backend';

return [
    // --- Symfony 6.4 -> 7.4. Fixes below are also valid on 6.4, so they can ship before the upgrade.
    ['id' => 'm249.symfony.execute-int', 'level' => 'fatal',
     'find' => '/(protected|public)(\s+function\s+execute\s*\(\s*(?:\\\\?Symfony\\\\Component\\\\Console\\\\Input\\\\)?InputInterface\s+\$\w+\s*,\s*(?:\\\\?Symfony\\\\Component\\\\Console\\\\Output\\\\)?OutputInterface\s+\$\w+\s*\))(?!\s*:)/',
     'note' => 'Symfony 7: Command::execute() must declare : int (make sure every path returns an int, e.g. Command::SUCCESS)',
     'fix' => '$1$2: int'],
    ['id' => 'm249.symfony.isEnabled-bool', 'level' => 'fatal',
     'find' => '/(public\s+function\s+isEnabled\s*\(\s*\))(?!\s*:)(\s*\{(?:[^{}\'"]++|\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+"|(?2))*+\})?/',
     'when' => '/' . $sfCommand . '/',
     'note' => 'Symfony 7: Command::isEnabled(): bool. Autofixed only when the body ends in a return and every return is true/false or !/(bool) of one operand; otherwise add : bool by hand and make each return a bool',
     'fix' => fn($m) => isset($m[2]) && $boolBody($m[2]) ? $m[1] . ': bool' . $m[2] : $m[0]],
    ['id' => 'm249.symfony.isEnabled-indirect', 'level' => 'fatal',
     'find' => '/public\s+function\s+isEnabled\s*\(\s*\)(?!\s*:)/',
     'when' => '/\A(?![\s\S]*?(?:' . $sfCommand . '))[\s\S]*?(?:\bextends\s+\\\\?[\w\\\\]*Command\b|Symfony\\\\Component\\\\Console\\\\)/',
     'note' => 'Symfony 7: isEnabled(): bool, in a class whose parent the kit cannot prove (e.g. an abstract base command). If it is a console command: add : bool here and in its parents, every return a bool'],
    ['id' => 'm249.symfony.defaultName', 'level' => 'fatal',
     'find' => '/protected\s+static\s+\$default(Name|Description)\b/',
     'note' => 'Symfony 7 removed Command::$defaultName/$defaultDescription -> #[AsCommand] or setName() in configure()'],
    ['id' => 'm249.symfony.extends', 'level' => 'review',
     'find' => '/extends\s+\\\\?Symfony\\\\(?!Component\\\\Console\\\\Command\\\\Command\b)\S+/',
     'note' => 'Custom class extending a Symfony class: re-check signatures against 7.4'],

    // --- Zend_Cache -> symfony/cache. Report-only; the cache/redis rules also scan env.php generators (*.sh) and di.xml.
    // EAV attribute definitions use 'backend' => '<class>' too, so the env rules only apply to files that contain both
    // 'cache' and 'frontend' keys, and getBackend() only counts on a receiver named *cache*/*frontend*.
    ['id' => 'm249.zend-cache', 'level' => 'review', 'files' => '/(?<!\/env)\.(php|phtml)$|\/di\.xml$/',
     'find' => '/\b(?:Zend_Cache\w*|Cm_Cache_Backend_\w+|Credis_\w+)\b/',
     'note' => 'zend-cache, cache-backend-redis and credis are still in the 2.4.9 lock, so this loads, but 2.4.9 GA cache frontends no longer use Zend/Cm backends (symfony/cache). Code building or reaching into them misses the real cache; credis still serves sessions'],
    ['id' => 'm249.cache-backend', 'level' => 'review', 'files' => '/\.(php|phtml)$|\/di\.xml$/',
     'find' => '/->\s*getLowLevelFrontend\s*\(|\b\w*(?:cache|frontend)\w*(?:\([^()]*\))?(?:\s*->\s*\w+(?:\([^()]*\))?)*?\s*->\s*getBackend\s*\(\s*\)|Magento\\\\Framework\\\\Cache\\\\Backend\\\\/i',
     'note' => '2.4.9: cache getBackend()/getLowLevelFrontend() return Symfony-backed wrappers (a new BackendWrapper per call), not Zend backends; Magento\Framework\Cache\Backend\* classes are bypassed by the GA factory'],
    ['id' => 'm249.cache-backend-class', 'level' => 'behavior', 'files' => '/\.(php|sh)$|\/di\.xml$/', 'skipComments' => false,
     'find' => '/([\'"])(?:' . $backendKeys . ')\1\s*=>\s*(?:([\'"])(?!(?:' . $cacheAliases . ')\2)(?!\\\\?\$)[^\'"\s]+\2|\\\\?[A-Za-z_][\w\\\\]*::class\b)'
         . '|<item\s+name="(?:' . $backendKeys . ')"[^>]*>\s*(?!(?:' . $cacheAliases . ')\s*<)[^<\s]+\s*<\/item>/i',
     'when' => '/\A(?:(?=[\s\S]*?[\'"]cache[\'"])(?=[\s\S]*?[\'"]frontend[\'"])|(?=[\s\S]*?<config\b)(?=[\s\S]*?Cache\\\\Frontend\\\\Pool))/',
     'note' => '2.4.9 GA: a backend that is not a known alias (class names too) silently becomes a per-instance FILE cache (#41213); setup:upgrade (patch MigrateRedisBackendConfig) rewrites ...\Backend\Redis to \'redis\', whose DSN is always redis:// (no TLS). Class names work again only in the 2.4.10 line (AC-17867)'],

    // --- Redis usage that breaks on single-database / clustered / shared managed Redis or Valkey
    ['id' => 'm249.redis-database', 'level' => 'behavior', 'files' => '/\.(php|sh)$|\/di\.xml$/', 'skipComments' => false,
     'find' => '/([\'"])(?:database|db)\1\s*=>\s*(?:([\'"]?)[1-9]\d*\b\2|([\'"])\\\\?\$\{?[A-Za-z_]\w*\}?\3)|--(?:cache-backend|page-cache|session-save)-(?:redis|valkey)-db[= ]+[\'"]?(?:[1-9]|\$)|->\s*select\s*\(\s*[1-9]'
         . '|<item\s+name="(?:database|db)"[^>]*>\s*[1-9]/',
     'when' => '/redis|valkey/i',
     'note' => 'Redis database > 0 (or from a variable): single-database services (e.g. a managed Redis in cluster mode) only have db 0; SELECT n fails and Magento silently falls back to file cache/sessions. Use 0 + separate instances or id_prefix'],
    // skipComments off: a .sh file with a <?php heredoc would be tokenized as PHP, and a glob like var/cache/* there
    // opens a "comment" that hides the rest of the script.
    ['id' => 'm249.redis-flush-keys', 'level' => 'behavior', 'files' => '/\.(php|phtml|sh)$/', 'skipComments' => false,
     'find' => '/->\s*flush(?:db|all)\s*\(|(?-i:\bFLUSH(?:DB|ALL)\b)|redis-cli\b[^\n]*\b(?:flush(?:db|all)|keys)\b|\$[a-z_>-]*(?:redis|client|conn)[a-z_]*\s*->\s*keys\s*\(|\bredis\.call\(\s*[\'"]keys[\'"]/i',
     'note' => 'FLUSHDB/FLUSHALL wipe the whole database/instance (sessions and other environments too on a shared or single-db Redis); KEYS blocks the server and fans out to every shard. Use SCAN + UNLINK on your own prefix, or cache clean() by tag'],

    // --- PHP 8.5 (R3): Pdo\Mysql::ATTR_* from 1004 up shifted down by one (DIRECT_QUERY left the pdo_mysql enum)
    ['id' => 'm249.pdo-attr-int', 'level' => 'behavior', 'files' => '/\.(php|sh)$/', 'skipComments' => false,
     'find' => '/(?<![\w.$\\\\])10(?:0\d|1[0-5])\s*=>/',
     'when' => '/driver_options|\bnew\s+\\\\?PDO\b/i',
     'note' => 'Raw PDO MySQL attribute key: on PHP 8.5 1009 = SSL_CAPATH (not SSL_CA), 1014 = LOCAL_INFILE_DIRECTORY (not SSL_VERIFY_SERVER_CERT). Use constants: defined(\'Pdo\Mysql::ATTR_SSL_CA\') ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA'],

    // --- Laminas MVC -> native MVC, laminas-db/magento-zf-db -> php-db/phpdb, oauth lib removed
    ['id' => 'm249.laminas', 'level' => 'review',
     'find' => '/\b(Laminas|Zend)\\\\\w+/',
     'note' => '2.4.9 dropped laminas-mvc / magento-zf-mvc / magento-zf-db. Each Laminas\* class used must still exist in vendor after composer update (setup:di:compile + lint of project-only vendor dirs will show it)'],
    ['id' => 'm249.oauth-lib', 'level' => 'fatal',
     'find' => '/\bOAuth\\\\(Common|OAuth1|OAuth2)\\\\/', 'note' => 'carlos-mg89/oauth (lusitanian fork) removed in 2.4.9'],
    ['id' => 'm249.jose', 'level' => 'review',
     'find' => '/\bJose\\\\/', 'note' => 'web-token/jwt-framework ^3 -> ^4'],
    ['id' => 'm249.emogrifier', 'level' => 'review',
     'find' => '/\bPelago\\\\Emogrifier/', 'note' => 'pelago/emogrifier ^7 -> ^8'],

    // --- BIC reference 2.4.8 -> 2.4.9
    ['id' => 'm249.sig.return-typed', 'level' => 'review',
     'find' => '/function\s+(escapeHtml|createBlock|addBlock|getBlockSingleton|doRun|_loadPrimaryConfig|setCache|getCache)\s*\(/',
     'note' => 'Return/param typing changed in 2.4.9 (Escaper/AbstractBlock::escapeHtml, BlockFactory/Layout createBlock, Cli::doRun, CurrencyInterface cache)'],
    ['id' => 'm249.removed-methods', 'level' => 'review',
     'find' => '/Magento\\\\Backend\\\\Block\\\\Widget\\\\Breadcrumbs|Adminhtml\\\\Order\\\\Create\\\\Newsletter/',
     'note' => 'Breadcrumbs::_beforeToHtml and Order\Create\Newsletter::_toHtml removed'],
    ['id' => 'm249.user-validation-rules', 'level' => 'review',
     'find' => '/UserValidationRules/', 'note' => 'Magento\User\Model\UserValidationRules got a constructor (admin min password length)'],
    ['id' => 'm249.removed-config', 'level' => 'review', 'files' => '/\.(php|xml)$/', 'skipComments' => false,
     'find' => '/catalog\/rule\/share_|graphql_share_all_customer_groups|share_segments_list|promo\/graphql\/share_/',
     'note' => 'system config fields removed in 2.4.9'],
];
