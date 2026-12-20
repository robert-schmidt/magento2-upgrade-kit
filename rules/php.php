<?php
// PHP 8.3 -> 8.4 -> 8.5 patterns that neither lint (compile-time) nor Rector's safe stage cover.
// Every 'fix' here produces code that also runs on PHP 8.3, so it is safe to apply before the upgrade.
// REMEMBER: Magento\Framework\App\ErrorHandler throws on E_DEPRECATED (bootstrap sets E_ALL),
// so every runtime deprecation below is an exception in production, not a log line.
// Sources: php.net migration84/85, php-src UPGRADING (PHP-8.4, PHP-8.5), RFC deprecations_php_8_4 / _8_5.
// Fixes are token-checked by bin/scan.php (class At): a match a fix cannot prove safe returns null and stays reported.

// For the setAccessible proof (on masked code): a balanced (...).
$par = '(\((?:[^()]++|(?-1))*+\))';

return [
    // ---------- auto-fixable, 8.3-compatible
    ['id' => 'php85.cast', 'level' => 'deprecated',
     'find' => '/\(\s*(integer|boolean|double|binary)\s*\)/i',
     'note' => '8.5: non-canonical casts deprecated',
     'fix' => fn($m, $at) => $at->spans([T_INT_CAST, T_BOOL_CAST, T_DOUBLE_CAST, T_STRING_CAST])
         ? '(' . ['integer' => 'int', 'boolean' => 'bool', 'double' => 'float', 'binary' => 'string'][strtolower($m[1])] . ')' : null],
    ['id' => 'php85.close-funcs', 'level' => 'deprecated',
     // context in lookbehinds, so "a($x); a($y);" gives two matches
     'find' => '/(?:^|(?<=[;{})])|(?<=[^:?]:)|(?<=\belse)|(?<=\bdo)|(?<=<\?php))[ \t]*\K@?\\\\?\b(curl_close|curl_share_close|finfo_close|imagedestroy|xml_parser_free)\s*\([^;]*\)\s*;/m',
     'note' => '8.5: no-op since 8.0, now deprecated. Statement removed (handle is freed when it goes out of scope); a brace-less if/else/loop body becomes ";". Left for review: argument with a call/assignment, ternary, label',
     'fix' => fn($m, $at) => $at->dropStatement()],
    ['id' => 'php85.close-funcs-expr', 'level' => 'deprecated',
     'find' => '/(?:[=(,!&|?]|(?<!:):|return)\s*\K\\\\?\b(curl_close|curl_share_close|finfo_close|imagedestroy|xml_parser_free)\s*\(/',
     'note' => '8.5: used inside an expression (not a standalone statement): remove by hand'],
    ['id' => 'php85.setAccessible', 'level' => 'deprecated',
     'find' => '/^[ \t]*\K(\$[\w>-]+)->setAccessible\s*\(\s*(?:true|false)?\s*\)\s*;/m',
     'note' => '8.5: Reflection*::setAccessible() is a no-op since 8.1, now deprecated. Statement removed only where the local receiver is provably PHP\'s own ReflectionProperty/ReflectionMethod at that point: set by "$v = new \Reflection{Property,Method}(...);" or "$v = R->get{Property,Method}(...);" in the statement right before (optionally behind "if ($v)"), or the foreach variable of R->get{Properties,Methods}() (directly, or through a local list written once from it and used only there) at the start of the loop body. R is "(new \ReflectionClass(...))" (or Object, Enum) or a local whose only write in the function is "$r = new \ReflectionClass(...);" and that is otherwise only used as "$r->". A bare class name counts only with "use ReflectionClass;". Anything else (a parameter, a property, a static or other getter) stays for review: on other objects it can be a real method or a magic setter',
     // nothing runs between that write and the call, so no other write (a branch, loop, reference) can come between
     'fix' => function (array $m, $at) use ($par): ?string {
         if (!preg_match('/^\$\w+$/', $m[1]) || $m[1] === '$this' || ($scope = $at->scope()) === '') return null;  // $this->p: any call can reset it
         $body = explode('{', $scope, 2)[1] ?? '';
         $fn = preg_match('/\G[^{]*(\{(?:[^{}]++|(?1))*+\})/', $at->mask, $f, 0, $at->start - strlen($scope)) ? $f[0] : '';  // whole function
         // "new X(...)" of PHP's own class X: \X, or X imported with "use X;" (in a namespace a bare X can be the project's)
         preg_match_all('/\buse\s+\\\\?(Reflection\w+)\s*;/', $at->mask, $u);
         $new = fn(string ...$c) => 'new\s+(?:\\\\(?:' . implode('|', $c) . ')' . (($i = array_intersect($c, $u[1])) ? '|' . implode('|', $i) : '') . ')\s*' . $par;
         $rc = $new('ReflectionClass', 'ReflectionObject', 'ReflectionEnum');
         // the groups of "$x = <expr>;" when that is the only write of local $x in the function and $x is named elsewhere only as
         // "$x->", $n - 1 reads aside: no by-reference argument, destructuring, foreach/catch target, global/static, use(), later write
         $once = fn(string $x, string $expr, int $n = 1) => !preg_match('/\$\$|\$\{|\b(?:extract|eval|include|require)(?:_once)?\b/i', $fn)
             && preg_match_all('/' . preg_quote($x, '/') . '\b(?!\s*\??->)/', $fn) === $n
             && preg_match('/[;{}]\s*' . preg_quote($x, '/') . '\s*=(?![=>])\s*' . $expr . '\s*;/', $fn, $w) ? $w : null;
         $get = '(?<r>\(\s*' . $rc . '\s*\)|\$\w+)\s*->\s*get';        // R->get: R is (new \ReflectionClass(...)) or such a local
         $isRc = fn(string $r) => $r[0] === '(' || $once($r, $rc);
         $v = preg_quote($m[1], '/');
         $proved = (preg_match('/(?:\A|[;{}])\s*' . $v . '\s*=(?![=>])\s*(?:' . $new('ReflectionProperty', 'ReflectionMethod')
                 . '|' . $get . '(?:Property|Method)\s*(?=\(\s*[^\s)])' . $par . ')\s*;\s*(?:if\s*\(\s*' . $v . '\s*\)\s*[{:]?\s*)?\z/', $body, $g)
                 && (($g['r'] ?? '') === '' || $isRc($g['r'])))
             || (preg_match('/\bforeach\s*\(\s*' . $get . '(?:Properties|Methods)\s*' . $par . '\s*as\s+(?:\$\w+\s*=>\s*)?' . $v . '\s*\)\s*[{:]?\s*\z/', $body, $g)
                 && $isRc($g['r']))
             // foreach ($list as $v): $list written once from R->getMethods()/getProperties(), named only there and in this foreach
             || (preg_match('/\bforeach\s*\(\s*(\$\w+)\s+as\s+(?:\$\w+\s*=>\s*)?' . $v . '\s*\)\s*[{:]?\s*\z/', $body, $f)
                 && ($w = $once($f[1], $get . '(?:Properties|Methods)\s*' . $par, 2)) && $isRc($w['r']));
         return $proved ? $at->dropStatement() : null;
     }],
    ['id' => 'php85.setAccessible-expr', 'level' => 'deprecated',
     'find' => '/^(?![ \t]*\$[\w>-]+->setAccessible\s*\(\s*(true|false)?\s*\)\s*;)[^\n]*\K->setAccessible\s*\(/m', 'note' => '8.5: setAccessible() in an expression/chain: remove by hand'],
    ['id' => 'php85.socket_set_timeout', 'level' => 'deprecated',
     'find' => '/\bsocket_set_timeout\s*\(/', 'note' => '8.5: alias deprecated',
     'fix' => fn($m, $at) => $at->isCall() && $at->resolvesGlobal('stream_set_timeout') ? 'stream_set_timeout(' : null],
    ['id' => 'php85.mysqli_execute', 'level' => 'deprecated',
     'find' => '/\bmysqli_execute\s*\(/', 'note' => '8.5: alias deprecated',
     'fix' => fn($m, $at) => $at->isCall() && $at->resolvesGlobal('mysqli_stmt_execute') ? 'mysqli_stmt_execute(' : null],
    ['id' => 'php82.utf8_encode', 'level' => 'deprecated',
     'find' => '/\butf8_encode\s*(\((?:[^()]++|(?1))*\))/',
     'note' => '8.2+: deprecated (already throws under Magento if executed). Exact equivalent: mb_convert_encoding(x, UTF-8, ISO-8859-1)',
     'fix' => fn($m, $at) => ($a = $at->arg()) === null || !$at->resolvesGlobal('mb_convert_encoding') ? null : "mb_convert_encoding($a[0], 'UTF-8', 'ISO-8859-1'$a[1])"],
    ['id' => 'php82.utf8_decode', 'level' => 'deprecated',
     'find' => '/\butf8_decode\s*(\((?:[^()]++|(?1))*\))/',
     'note' => '8.2+: deprecated. Exact equivalent: mb_convert_encoding(x, ISO-8859-1, UTF-8)',
     'fix' => fn($m, $at) => ($a = $at->arg()) === null || !$at->resolvesGlobal('mb_convert_encoding') ? null : "mb_convert_encoding($a[0], 'ISO-8859-1', 'UTF-8'$a[1])"],

    // ---------- review: runtime deprecations / errors
    ['id' => 'php84.E_USER_ERROR', 'level' => 'deprecated',
     'find' => '/\b(trigger_error|user_error)\s*\([^;]*E_USER_ERROR/',
     'note' => '8.4: trigger_error(E_USER_ERROR) deprecated -> throw an exception'],
    ['id' => 'php84.E_STRICT', 'level' => 'deprecated',
     'find' => '/\bE_STRICT\b/', 'note' => '8.4: E_STRICT constant deprecated -> remove from masks'],
    ['id' => 'php84.csv-escape', 'level' => 'deprecated',
     'find' => '/\b(fgetcsv|fputcsv|str_getcsv)\s*\(|->(fgetcsv|fputcsv|setCsvControl)\s*\(/',
     'note' => '8.4: relying on default $escape deprecated. Rector safe stage adds escape: "\\\\"; remaining hits need manual check'],
    ['id' => 'php84.lcg_value', 'level' => 'deprecated',
     'find' => '/\blcg_value\s*\(/', 'note' => '8.4: -> (new \Random\Randomizer())->getFloat()'],
    ['id' => 'php84.mysqli', 'level' => 'deprecated',
     'find' => '/\bmysqli_(ping|kill|refresh)\s*\(|\bMYSQLI_REFRESH_\w+|\bMYSQLI_(SET_CHARSET_DIR|STMT_ATTR_PREFETCH_ROWS|CURSOR_TYPE_FOR_UPDATE|CURSOR_TYPE_SCROLLABLE|TYPE_INTERVAL)\b/',
     'note' => '8.4: mysqli ping/kill/refresh deprecated; some MYSQLI_* constants removed (fatal)'],
    ['id' => 'php84.xml_set_object', 'level' => 'deprecated',
     'find' => '/\bxml_set_object\s*\(/', 'note' => '8.4: deprecated -> pass [$obj, "method"] callables to xml_set_*_handler'],
    ['id' => 'php84.session-ini', 'level' => 'deprecated', 'files' => '/\.(php|phtml|ini|xml|sh)$/', 'skipComments' => false,
     'find' => '/session\.(sid_length|sid_bits_per_character|use_only_cookies|use_trans_sid|trans_sid_tags|trans_sid_hosts|referer_check)/',
     'note' => '8.4: changing these session ini settings is deprecated'],
    ['id' => 'php84.imap-oci-pspell', 'level' => 'fatal',
     'find' => '/\b(imap_|oci_|pspell_)\w+\s*\(/', 'note' => '8.4: extension moved to PECL (install php8.x-imap or drop)'],
    ['id' => 'php84.round-mode', 'level' => 'behavior',
     'find' => '/\bround\s*\([^;()]*(\([^;()]*\)[^;()]*)*,[^;]*,/',
     'note' => '8.4: invalid round() mode throws ValueError; rounding algorithm changed (pre-rounding removed). Check money math'],
    ['id' => 'php84.mysql-gone-away-code', 'level' => 'behavior',
     'find' => '/\b2006\b/',
     'note' => '8.4 mysqlnd: "server has gone away" on wait_timeout now error 4031, not 2006. Reconnect logic must accept both'],
    ['id' => 'php84.exit-arg', 'level' => 'behavior',
     'find' => '/\b(exit|die)\s*\(\s*(true|false|null|\[)/i', 'note' => '8.4: exit()/die() is a function: bool/null args coerced, arrays TypeError'],
    ['id' => 'php84.dom-getFeature', 'level' => 'fatal',
     'find' => '/->getFeature\s*\(|clone\s+\$\w*[xX][pP]ath\b/', 'note' => '8.4: DOMImplementation::getFeature removed; cloning DOMXPath throws'],
    ['id' => 'php84.password-cost', 'level' => 'behavior',
     'find' => '/\bpassword_(hash|needs_rehash)\s*\(/', 'note' => '8.4: bcrypt default cost 10 -> 12 (slower; needs_rehash true for old hashes)'],
    ['id' => 'php85.http_response_header', 'level' => 'deprecated',
     'find' => '/\$http_response_header\b/', 'note' => '8.5: deprecated -> http_get_last_response_headers() (8.4+)'],
    ['id' => 'php85.pdo-driver-const', 'level' => 'deprecated', 'files' => '/\.(php|phtml|sh)$/', 'skipComments' => false,
     'find' => '/\bPDO::(MYSQL|PGSQL|SQLITE|DBLIB|FB|ODBC)_\w+/',
     'note' => '8.5: driver constants deprecated -> \Pdo\Mysql::ATTR_* (class exists only on 8.4+, so apply at the 8.4/8.5 stage: Rector php85 does it). Check generated env.php too'],
    ['id' => 'php85.null-offset', 'level' => 'deprecated',
     'find' => '/(?<=[\w\])}])\s*\K\[\s*null\s*\]|\barray_key_exists\s*\(\s*null(?=\s*,)/i',
     'note' => '8.5: null as array offset deprecated (runtime nulls too!). Literal null -> \'\' (what PHP already used for arrays) where the container is declared array; an ArrayAccess object gets null passed through (ArrayObject: $o[null] = $x appends), so other hits stay for review',
     'fix' => function (array $m, $at): ?string {
         if ($m[0][0] !== '[') return $at->isCall() ? substr($m[0], 0, -4) . "''" : null;  // array_key_exists(null, ...)
         $base = $at->dimBase();
         $arr = '(?<![\w|\\\\])\??array\s+';                                                // "array $x", not a union type
         if ($base === null) return null;
         if (!preg_match('/^\$\w+$/', $base)) {                                             // $this->p / self::$p: typed property
             // declared in the class/trait/enum around the match (method bodies and nested classes cut out), and
             // for static::$p not private (a subclass can declare its own $p of any type)
             $decl = preg_replace('/\{(?:[^{}]++|(?R))*+\}/', '{}', substr($at->classBody(), 1, -1));
             return preg_match('/\b(?:public|protected|private|var|readonly|static)\b[^;={}()]*' . $arr . '\$'
                 . preg_replace('/^.*[>$]/', '', $base) . '\b/', (string)$decl, $d)
                 && !(str_starts_with($base, 'static::') && str_contains($d[0], 'private')) ? "['']" : null;
         }
         // local: parameter "array $v" (not by reference) of the enclosing function, used before the match only as
         // $v[...] - in the whole body if the match can be inside a loop, as a later write then comes round again -
         // and no extract(), $$x, eval or include that could set it
         $scope = $at->scope();
         [$head, $body] = explode('{', $scope, 2) + ['', ''];
         $v = preg_quote($base, '/');
         if (!preg_match("/$arr$v\\b/", $head)
             || !preg_match('/\G[^{]*(\{(?:[^{}]++|(?1))*+\})/', $at->mask, $fn, PREG_OFFSET_CAPTURE, $at->start - strlen($scope))
             || preg_match('/\$\$|\$\{|\b(?:extract|eval)\s*\(|\b(?:include|require)(?:_once)?\b/i', $fn[1][0])) return null;
         if (preg_match('/\b(?:for|foreach|while|do)\b/', $body) || preg_match('/\bgoto\b/', $fn[1][0])) {
             $body .= substr($at->mask, $at->start, $fn[1][1] + strlen($fn[1][0]) - $at->start);
         }
         return !preg_match("/$v\\b(?!\\s*(?:\\[|$))/", $body) ? "['']" : null;
     }],
    ['id' => 'php85.datetime-wakeup', 'level' => 'deprecated',
     'find' => '/extends\s+\\\\?(DateTime|DateTimeImmutable|DateTimeZone|DateInterval|DatePeriod)\b[\s\S]*?__wakeup/',
     'note' => '8.5: __wakeup on Date* classes deprecated'],
    ['id' => 'php85.sleep-wakeup', 'level' => 'review',
     'find' => '/function\s+__(sleep|wakeup)\s*\(/', 'note' => '8.5: soft-deprecated only (no notice). Leave unless touching serialization'],
    ['id' => 'php85.splobjectstorage', 'level' => 'deprecated',
     'find' => '/SplObjectStorage/', 'note' => '8.5: attach/detach/contains deprecated -> offsetSet/offsetUnset/offsetExists (Rector php85 is type-aware)'],
    ['id' => 'php85.directory', 'level' => 'fatal',
     'find' => '/new\s+\\\\?Directory\s*\(|extends\s+\\\\?Directory\b/', 'note' => '8.5: Directory is final, new Directory() throws -> dir()'],
    ['id' => 'php85.attribute-target', 'level' => 'fatal',
     'find' => '/#\[\\\\?Attribute\b[^\]]*\]\s*(#\[[^\]]*\]\s*)*(abstract\s+class|interface|trait|enum)\b/',
     'note' => '8.5: #[Attribute] on abstract class/interface/trait/enum is a compile error'],
    ['id' => 'php85.soap-doRequest', 'level' => 'fatal',
     'find' => '/function\s+__doRequest\s*\(/', 'note' => '8.5: SoapClient::__doRequest() signature changed (new $uriParserClass param)'],
    ['id' => 'php85.dl', 'level' => 'deprecated',
     'find' => '/\bdl\s*\(/', 'note' => 'dl(): unavailable under FPM; flagged deprecated by PHPCompatibility for 8.5. Load the extension via ini instead'],
    ['id' => 'php81.filter-sanitize-string', 'level' => 'deprecated',
     'find' => '/FILTER_SANITIZE_STRING|FILTER_SANITIZE_STRIPPED/', 'note' => '8.1+: deprecated (already throws under Magento if executed) -> strip_tags()/htmlspecialchars()'],

    // ---------- name collisions with new core functions/classes (only in non-namespaced files)
    ['id' => 'php84-85.fn-collision', 'level' => 'fatal',
     'find' => '/^\s*function\s+(array_(find|find_key|any|all|first|last)|mb_(trim|ltrim|rtrim|ucfirst|lcfirst)|fpow|bc(ceil|floor|round|divmod)|http_(get|clear)_last_response_headers|request_parse_body|get_(error|exception)_handler)\s*\(/m',
     'when' => '/^(?![\s\S]*^\s*namespace\s)/m',
     'note' => 'new core function in 8.4/8.5: global user function with same name = "Cannot redeclare" (wrap in function_exists)'],
];
