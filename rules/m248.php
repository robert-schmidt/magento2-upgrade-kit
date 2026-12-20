<?php
// Adobe Commerce 2.4.7 -> 2.4.8 breaking changes (BIC reference + release notes). Review-only unless 'fix' set.
// Sources: developer.adobe.com/commerce/php/development/backward-incompatible-changes/ (2.4.7->2.4.8)

// The file's class provably extends a Monolog 2 handler that has write(array $record): the class declaration names the
// parent by FQCN, or by a `use` import (optionally aliased). 'when' sees comments too, hence the `class X extends`
// anchor. Monolog\Handler\*Handler minus those without write() (checked against monolog 2.10), or one of
// Magento\Framework\Logger\Handler\{Base,Debug,Exception,Syslog,System}.
$handler = '(?:Monolog\\\\Handler\\\\(?!(?:Abstract|Buffer|Deduplication|FallbackGroup|Filter|FingersCrossed|Group|Noop|Null|Overflow|Psr|Sampling|WhatFailureGroup)Handler\b)(?=\w+Handler\b)'
    . '|Magento\\\\Framework\\\\Logger\\\\Handler\\\\(?=(?:Base|Debug|Exception|Syslog|System)\b))';
$monologHandler = '/\bclass\s+\w+\s+extends\s+\\\\?' . $handler . '\w+'
    . '|\buse\s+\\\\?' . $handler . '(\w+)(?:\s+as\s+(\w+))?\s*;[\s\S]*?\bclass\s+\w+\s+extends\s+(?(2)\2|\1)\b/';
// Same proof, any handler: every Monolog/Magento handler inherits the typed properties of AbstractHandler and its traits.
$anyHandler = '(?:Monolog\\\\Handler\\\\|Magento\\\\Framework\\\\Logger\\\\Handler\\\\)';
$monologAnyHandler = '/\bclass\s+\w+\s+extends\s+\\\\?' . $anyHandler . '\w+'
    . '|\buse\s+\\\\?' . $anyHandler . '(\w+)(?:\s+as\s+(\w+))?\s*;[\s\S]*?\bclass\s+\w+\s+extends\s+(?(2)\2|\1)\b/';

return [
    // --- Monolog 2 -> 3 (^3.6)
    ['id' => 'm248.monolog.typed-property', 'level' => 'fatal',
     'find' => '/\b(protected|public)\s+\$(level|bubble|processors|formatter)\b\s*(?:=\s*([^;]+?)\s*)?;/',
     'when' => $monologAnyHandler,
     'note' => 'Monolog 3 types these handler properties (Level $level, bool $bubble, array $processors, ?FormatterInterface $formatter): an untyped redeclaration in a child is a compile error, the class cannot load. Fixed where the default maps 1:1, else add the type by hand',
     'fix' => function ($m) {
         $v = $m[3] ?? '';
         if ($m[2] === 'level') {
             $case = [100 => 'Debug', 200 => 'Info', 250 => 'Notice', 300 => 'Warning', 400 => 'Error', 500 => 'Critical', 550 => 'Alert', 600 => 'Emergency'][$v] ?? null;
             if (preg_match('/^[\\\\\w]+::(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY)$/', $v, $c)) $case = ucfirst(strtolower($c[1]));
             if (ctype_digit($v) && (int)$v < 100) $case = 'Debug'; // below the lowest level = everything = Debug
             return $case ? "$m[1] \\Monolog\\Level \$level = \\Monolog\\Level::$case;" : null;
         }
         if ($m[2] === 'bubble') return preg_match('/^(true|false)$/i', $v) ? "$m[1] bool \$bubble = $v;" : null;
         if ($m[2] === 'processors') return $v === '' || $v[0] === '[' ? "$m[1] array \$processors = " . ($v === '' ? '[]' : $v) . ';' : null;
         return null;
     }],
    ['id' => 'm248.monolog.write-array', 'level' => 'fatal',
     'find' => '/function\s+write\s*\(\s*array\s+\$\w+\s*\)/',
     'when' => $monologHandler,
     'note' => 'Monolog 3: write(array $record) -> write(\Monolog\LogRecord $record). Only where the parent is a Monolog/Magento handler named in the file; indirect handlers: see m248.monolog.array-record-param',
     'fix' => fn($m) => preg_replace('/array(\s+\$)/', '\Monolog\LogRecord$1', $m[0])],
    ['id' => 'm248.monolog.processor-invoke', 'level' => 'fatal',
     'find' => '/function\s+__invoke\s*\(\s*array\s+\$\w+\s*\)(\s*:\s*array\b)?/',
     'when' => '/\b(?:use|implements)\s[^;{]*\\\\?Monolog\\\\Processor\\\\ProcessorInterface\b/',
     'note' => 'Monolog 3: ProcessorInterface::__invoke(LogRecord $record) returns a LogRecord; __invoke(array $record) is a compile error, the class cannot load',
     'fix' => fn($m) => preg_replace(['/array(\s+\$)/', '/:\s*array\b/'], ['\Monolog\LogRecord$1', ': \Monolog\LogRecord'], $m[0])],
    ['id' => 'm248.monolog.plugin-record-param', 'level' => 'fatal',
     'find' => '/function\s+(?:before|around|after)(?:Write|Handle|IsHandling)\s*\(\s*\\\\?[\w\\\\]*(?:Handler|Logger)[\w\\\\]*\s+\$\w+\s*,[^)]*?\barray\s+\$record\b/',
     'note' => 'Monolog 3: a plugin on a log handler (subject type names a Handler/Logger) receives a LogRecord, array $record is a TypeError on the first log line',
     'fix' => fn($m) => preg_replace('/\barray(\s+\$record)$/', '\Monolog\LogRecord$1', $m[0])],
    // The next two only rewrite where the enclosing function declares "LogRecord $record" (the rules above write that).
    ['id' => 'm248.monolog.record-custom-key', 'level' => 'behavior', 'strings' => true,
     'when' => '/\bLogRecord\b|\bMonolog\\\\/', // $record is a common name for a row: only files that name Monolog
     'find' => '/\$record\[\s*[\'"](?!(?:message|context|level|level_name|channel|datetime|extra|formatted)[\'"])(\w+)[\'"]\s*\]/',
     'note' => 'Monolog 3: a LogRecord has no keys of your own: reading one gives null (isset() false), writing one throws. Custom data lives in $record->extra',
     'fix' => fn($m, $at) => preg_match('/LogRecord\s+\$record\b/', $at->scope()) ? "\$record->extra['$m[1]']" : null],
    ['id' => 'm248.monolog.record-write', 'level' => 'fatal', 'strings' => true,
     'find' => '/\$record\[\s*[\'"]((?!extra[\'"]|formatted[\'"])\w+)[\'"]\s*\]((?:\[[^\]]*\])*)\s*(=(?!=)|\.=|\?\?=)(?:\s*([^;]+);)?/',
     'note' => 'Monolog 3: LogRecord::offsetSet throws LogicException for anything but extra/formatted. Use $record = $record->with(channel: ...). Fixed for plain statements on message/context/channel/datetime',
     'fix' => function ($m, $at) {
         [, $key, $dims, $op] = $m;
         $rhs = trim($m[4] ?? '');
         // ponytail: the value ends at the first ";": refused when quotes or brackets do not balance up to there
         foreach (["'", '"'] as $q) if (substr_count($rhs, $q) % 2) return null;
         foreach (['()', '[]', '{}'] as $b) if (substr_count($rhs, $b[0]) !== substr_count($rhs, $b[1])) return null;
         if ($rhs === '' || !in_array($key, ['message', 'context', 'channel', 'datetime'], true)
             || !preg_match('/LogRecord\s+\$record\b/', $at->scope()) || !preg_match('/[;{}]\s*$/', $at->scope())) return null; // a statement of its own
         if ($dims === '' && $op === '=') return "\$record = \$record->with($key: $rhs);";
         if ($dims === '' && $op === '.=' && $key === 'message') return "\$record = \$record->with(message: \$record->message . ($rhs));";
         if ($key === 'context' && $op === '=' && preg_match('/^\[([^\[\]]+)\]$/', $dims, $d)) return "\$record = \$record->with(context: [$d[1] => $rhs] + \$record->context);";
         return null;
     }],
    ['id' => 'm248.monolog.record-array', 'level' => 'review',
     'find' => '/\$record\[\s*[\'"](message|context|level|level_name|channel|datetime|extra|formatted)[\'"]\s*\]/',
     'note' => 'Monolog 3: LogRecord is an object (ArrayAccess kept for reads, but writes to extra/formatted need ->with())'],
    ['id' => 'm248.monolog.array-record-param', 'level' => 'review',
     'find' => '/\(\s*array\s+\$record\b|,\s*array\s+\$record\b/',
     'note' => 'Monolog 3 passes LogRecord objects: handler/formatter/processor/helper params typed array $record -> TypeError'],
    ['id' => 'm248.monolog.level-const', 'level' => 'review',
     'find' => '/\b(?:Monolog\\\\)?Logger::(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY)\b/',
     'note' => 'Monolog 3: constants still exist but deprecated; $loggerType/$level typed int|Level. Works, verify handlers'],
    ['id' => 'm248.monolog.getLevelName', 'level' => 'fatal',
     'find' => '/Logger::(getLevelName|toMonologLevel|getLevels)\s*\(/',
     'note' => 'Monolog 3: static Logger::getLevelName()/getLevels() removed -> Monolog\Level enum'],

    // --- Laminas mail/mime/file/oauth removed (replaced by symfony/mailer, symfony/mime)
    ['id' => 'm248.laminas.removed-pkg', 'level' => 'fatal',
     'find' => '/\b(Laminas|Zend)\\\\(Mail|Mime|File|OAuth)\\\\/',
     'note' => 'laminas-mail/mime/file/oauth removed from 2.4.8 require. Port to Symfony\Component\Mime / Magento\Framework\Mail\EmailMessage, or add package to root composer.json'],
    ['id' => 'm248.laminas.db', 'level' => 'review',
     'find' => '/\b(Laminas|Zend)\\\\Db\\\\/',
     'note' => 'laminas-db replaced by magento/magento-zf-db (2.4.8) then php-db/phpdb (2.4.9). Check class availability'],
    ['id' => 'm248.mail.laminas-api', 'level' => 'review',
     'find' => '/->(setBodyHtml|setBodyText|getBodyText|createAttachment|addAttachment|setMessageType|getMessage\(\)->getBody\(\)->getParts|getZendMessage|getLaminasMessage)\s*\(/',
     'note' => 'Mail: EmailMessage now backed by Symfony Mime; custom TransportBuilder/attachment hacks usually break'],
    ['id' => 'm248.mail.classes', 'level' => 'review',
     'find' => '/\bMagento\\\\Framework\\\\Mail\\\\(Message|MimePart|MimeMessage|Transport|EmailMessage|Template\\\\TransportBuilder)\b/',
     'note' => 'Mail framework internals changed (Symfony Mime). Verify every extension/preference of these'],

    // --- Flysystem 2 -> 3, ES7 removal
    ['id' => 'm248.flysystem', 'level' => 'review',
     'find' => '/\bLeague\\\\Flysystem\\\\/', 'note' => 'league/flysystem ^2.4 -> ^3.0 (API changes: e.g. has() semantics, ListContents)'],
    ['id' => 'm248.elasticsearch7', 'level' => 'fatal',
     'find' => '/\bMagento\\\\Elasticsearch7\\\\|elasticsearch7_/', 'note' => 'Magento_Elasticsearch7 module removed'],

    // --- BIC reference: overridden methods whose signatures changed
    ['id' => 'm248.sig._forward', 'level' => 'review',
     'find' => '/function\s+_forward\s*\(/', 'note' => 'Action::_forward / Backend AbstractAction::_forward param typing changed'],
    ['id' => 'm248.sig.getItemById', 'level' => 'review',
     'find' => '/function\s+getItemById\s*\(/', 'note' => 'Data\Collection::getItemById return type changed'],
    ['id' => 'm248.sig.getAttributeDefaultValue', 'level' => 'review',
     'find' => '/function\s+getAttributeDefaultValue\s*\(/', 'note' => 'Catalog AbstractModel::getAttributeDefaultValue return type changed'],
    ['id' => 'm248.sig.mview-unsubscribe', 'level' => 'review',
     'find' => '/function\s+unsubscribe\s*\(/', 'note' => 'Mview\ViewInterface::unsubscribe: new optional param + return type'],
    ['id' => 'm248.sig.misc', 'level' => 'review',
     'find' => '/function\s+(_getRowCollection|applyAllRules|getRuleProductsStmt|_applyStoresFilterToSelect|_getAllowedContainers)\s*\(/',
     'note' => 'protected method typing changed in 2.4.8 (Grid Export / CatalogRule IndexBuilder / Review collection / AbstractCarrier)'],
    ['id' => 'm248.sig.resolver', 'level' => 'review',
     'find' => '/implements\s+[^{]*\bResolverInterface\b/',
     'note' => 'GraphQl ResolverInterface::resolve typing changed (explicit nullable). Match 2.4.8 signature'],
    ['id' => 'm248.sig.interfaces', 'level' => 'review',
     'find' => '/implements\s+[^{]*\b(CookieManagerInterface|SessionManagerInterface|DriverInterface|WriteInterface|SearchCriteriaInterface|SearchResultInterface|ImageProcessorInterface|MethodInterface|CommandManagerInterface|CartManagementInterface|SectionPoolInterface|CatalogPriceInterface|AbstractCarrierInterface|StoreConfigManagerInterface|AttributeLoaderInterface|NotifierInterface|SenderInterface|ViewInterface)\b/',
     'note' => 'Interface signature changed in 2.4.8 (~150 methods, mostly explicit-nullable). Compare with vendor after composer update'],
    ['id' => 'm248.removed.class', 'level' => 'fatal',
     'find' => '/Magento\\\\PageBuilder\\\\Block\\\\Adminhtml\\\\Stage\\\\Render\b|Magento\\\\Reports\\\\Block\\\\Adminhtml\\\\Grid\\\\Column\\\\Renderer\\\\Currency\b/',
     'note' => 'Class removed / constructor removed in 2.4.8'],
    ['id' => 'm248.giftmessage', 'level' => 'review',
     'find' => '/gift_message_available/', 'note' => 'GraphQL ProductInterface.gift_message_available String -> Boolean!'],
    ['id' => 'm248.braintree', 'level' => 'review',
     'find' => '/PayPal\\\\Braintree\\\\Block\\\\/', 'note' => 'Braintree blocks refactored in 2.4.8'],
    ['id' => 'm248.tinymce', 'level' => 'review', 'files' => '/\.(php|phtml|js|xml|html)$/', 'skipComments' => false,
     'find' => '/tiny_mce_[45]|tinymce[45]?Adapter|mage\/adminhtml\/wysiwyg\/tiny_mce|extjs\//i',
     'note' => 'TinyMCE 5 + lib/web/extjs removed; 2.4.8-p3+ uses HugeRTE'],
    ['id' => 'm248.2fa.otp_window', 'level' => 'review', 'files' => '/\.(php|xml)$/', 'skipComments' => false,
     'find' => '/twofactorauth\/google\/otp_window/', 'note' => 'replaced by twofactorauth/google/leeway'],

    // --- declarative schema, any version: costs the most on the big-table upgrade (2.4.8 rewrites every declared table)
    ['id' => 'db.schema.hash-index', 'level' => 'review', 'files' => '/etc\/db_schema\.xml$/', 'skipComments' => false,
     'find' => '/indexType="hash"/',
     'note' => 'InnoDB has no HASH indexes: the server stores BTREE, the declaration never matches, so EVERY setup:upgrade drops and re-creates this index (a rebuild on a big table) and setup:db:status never reports "up to date". Declaring btree changes nothing in the database: setup:upgrade --dry-run=1 must then list no statement for the table. Leave engine="memory" tables as they are'],
    // --- MySQL 8.4 reserved words (new since 8.0) used as unquoted aliases in SQL strings
    ['id' => 'db.mysql84.reserved-word', 'level' => 'review', 'skipComments' => true,
     'find' => '/\bAS\s+(?:manual|parallel|qualify|tablesample)\b(?![`\w])/i',
     'note' => 'MANUAL, PARALLEL, QUALIFY and TABLESAMPLE are reserved in MySQL 8.4: an unquoted alias or identifier with that name is a syntax error there. Quote it with backticks'],

    // --- 2.4.8-p3 (and 2.4.7-p8) REST constructor-param validation (CVE-2025-54236)
    ['id' => 'm248.webapi.service', 'level' => 'review', 'files' => '/etc\/webapi\.xml$/', 'skipComments' => false,
     'find' => '/<service\s+class="(?!Magento\\\\)[^"]+"/',
     'note' => 'Custom REST service: since p3 only scalars and *\Api\Data\*Interface types are hydrated from payloads (KB ka-27501). Check DTO ctor/setter types'],

    // --- 2.4.8-p5+ connection charset (DB\Helper\InitStatementsCleanup + utf8mb4 default init statement in Pdo\Mysql)
    // Also scans env.php generators (*.sh heredocs); comments are not skipped there because a shell file is not PHP.
    ['id' => 'm248.db.set-names-utf8', 'level' => 'behavior', 'files' => '/\.(php|sh)$/', 'skipComments' => false,
     'find' => '/\bSET\s+NAMES\s+[\'"]?utf8(?:mb3)?\b/i',
     'note' => '2.4.8-p5+/2.4.9: setup:upgrade strips \'SET NAMES utf8\' from env.php initStatements; without initStatements Magento connects as utf8mb4 (any initStatements disables that). Code/generators writing utf8(mb3) bring it back and mangle 4-byte chars: use utf8mb4 or nothing'],
];
