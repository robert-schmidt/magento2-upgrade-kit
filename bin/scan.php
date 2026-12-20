<?php
/**
 * Pattern scanner/fixer. Runs on any PHP >= 8.1 (host or container), no deps.
 *
 *   php scan.php [--fix] [--only=id1,id2] [--json=out.json] rules/a.php[,rules/b.php] <path> [<path>...]
 *
 * Rule file returns a list of:
 *   ['id'=>, 'level'=>'fatal|deprecated|behavior|review', 'files'=>'/\.php$/', 'find'=>PCRE,
 *    'note'=>'...', 'fix'=>replacement|callable (optional), 'skipComments'=>true,
 *    'strings'=>true: with a 'fix', the find also reads string literals (array keys); comments stay blanked (optional),
 *    'when'=>PCRE the whole file must match for the rule to apply (optional)]
 * 'fix' is applied only with --fix, and only for rules that define it.
 * Rules with a 'fix' only see PHP code. In .php/.phtml files their 'find' is matched (for --fix and for the report)
 * against a copy of the file in which comments read as spaces and strings, heredoc/nowdoc bodies and inline HTML/JS
 * are blanked out (same byte offsets); each replacement is computed from the original text and spliced in at the
 * match's offsets. A fix is applied again until the file stops changing (at most 5 passes, so a fix must not match
 * its own output), which also reaches matches nested in a fixed one. So after --fix, what an [autofix] rule still
 * reports is exactly what its fix refused.
 *   - a string 'fix' is a preg_replace() template ($1, ${1}, \1);
 *   - a callable 'fix' is called as fn(array $m, At $at): ?string. $m holds the groups (from the original text),
 *     $at gives token context (class At below). Returning null leaves that match alone: it stays in the report.
 * When a fix replaces a match with '' and nothing else is left on its line, the whole line is removed.
 * Exit code: 0 = no findings (after fixes), 1 = findings remain.
 */
$opts = ['fix' => false, 'only' => null, 'json' => null];
$args = array_slice($argv, 1);
while ($args && str_starts_with($args[0], '--')) {
    $a = array_shift($args);
    if ($a === '--fix') $opts['fix'] = true;
    elseif (str_starts_with($a, '--only=')) $opts['only'] = explode(',', substr($a, 7));
    elseif (str_starts_with($a, '--json=')) $opts['json'] = substr($a, 7);
}
if (count($args) < 2) {
    fwrite(STDERR, "usage: php scan.php [--fix] [--only=ids] [--json=file] rules.php[,rules2.php] <path>...\n");
    exit(2);
}
$rules = [];
foreach (explode(',', array_shift($args)) as $rf) {
    foreach (require $rf as $r) {
        $r += ['level' => 'review', 'files' => '/\.(php|phtml)$/', 'skipComments' => true, 'fix' => null, 'note' => '', 'strings' => false];
        $r['source'] = basename($rf);
        if (!$opts['only'] || in_array($r['id'], $opts['only'], true)) $rules[] = $r;
    }
}

// Blank out comments (keep offsets/newlines) so patterns don't hit docblocks.
function stripComments(string $code): string
{
    if (!str_contains($code, '<?')) return $code;
    $out = '';
    foreach (@token_get_all($code) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $out .= preg_replace('/[^\n]/', ' ', $t[1]);
        } else {
            $out .= is_array($t) ? $t[1] : $t;
        }
    }
    return $out;
}

// $code as only PHP code: comments -> spaces, strings (with their interpolations), heredoc/nowdoc, inline HTML -> \x01.
// Line breaks are kept, so offsets, ^/$ and \R behave as in the original.
// Delimiters and braces are matched by token id: PhpToken::is('"') compares the text, and a string part or inline HTML
// can be a lone " or ` (e.g. "... FROM `{$table}`", or the closing quote of attr="<?= $x ?\>" in a template).
function codeMask(array $toks): string
{
    $out = '';
    $stack = []; // open string delimiters ('"', '`', 'H' for heredoc) and '}' for {$...} inside them
    foreach ($toks as $t) {
        $in = (bool)$stack;
        if ($t->id === 34 || $t->id === 96) {                       // ord('"'), ord('`')
            if ($stack && end($stack) === $t->text) array_pop($stack); else $stack[] = $t->text;
            $in = true;
        } elseif ($t->is(T_START_HEREDOC)) {
            $stack[] = 'H';
            $in = true;
        } elseif ($t->is(T_END_HEREDOC)) {
            array_pop($stack);
        } elseif ($stack && ($t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) || ($t->id === 123 && end($stack) === '}'))) {
            $stack[] = '}';
        } elseif ($stack && $t->id === 125 && end($stack) === '}') {
            array_pop($stack);
        }
        if ($in || $t->is([T_CONSTANT_ENCAPSED_STRING, T_INLINE_HTML])) $out .= preg_replace('/[^\r\n]/', "\x01", $t->text);
        elseif ($t->is([T_COMMENT, T_DOC_COMMENT])) $out .= preg_replace('/[^\r\n]/', ' ', $t->text);
        else $out .= $t->text;
    }
    return $out;
}

// [PhpToken[], mask] of a file; non-PHP files get no tokens and their raw text.
function tokenContext(string $code, bool $isPhp): array
{
    if (!$isPhp) return [[], $code];
    $toks = @PhpToken::tokenize($code);
    return [$toks, codeMask($toks)];
}

// preg_replace() replacement-template semantics for string fixes: \n, $n, ${n}; \\ and \$ are literal.
function expandTemplate(string $tpl, array $m): string
{
    return preg_replace_callback('/\\\\([\\\\$])|[\\\\$](\d{1,2})|\$\{(\d{1,2})\}/', fn($x) => ($x[1] ?? '') !== ''
        ? $x[1] : ($m[(int)(($x[2] ?? '') !== '' ? $x[2] : $x[3])] ?? ''), $tpl);
}

// Apply one rule's fix to $code; matching happens on $mask (see codeMask), edits go into the original text.
function applyFix(array $r, string $code, array $toks, string $mask): string
{
    if (!preg_match_all($r['find'], $mask, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return $code;
    $edits = [];
    foreach ($all as $mm) {
        [$hit, $start] = $mm[0];
        $end = $start + strlen($hit);
        $m = [];
        foreach ($mm as $k => [$t, $o]) $m[$k] = $o < 0 ? '' : substr($code, $o, strlen($t));
        $rep = is_string($r['fix']) ? expandTemplate($r['fix'], $m) : ($r['fix'])($m, new At($code, $mask, $toks, $start, $end));
        if ($rep === null || $rep === $m[0]) continue;
        if ($rep === '') {
            // removal right after a removal ("a(); b();"): one span, so a line left empty goes as a whole
            if ($edits && end($edits)[2] === '' && end($edits)[1] >= $start) $start = array_pop($edits)[0];
            [$start, $end] = gapAround($code, $start, $end);
        }
        $start = max($start, $edits ? end($edits)[1] : 0);
        $edits[] = [$start, max($start, $end), $rep];
    }
    foreach (array_reverse($edits) as [$s, $e, $rep]) $code = substr_replace($code, $rep, $s, $e - $s);
    return $code;
}

// Span to delete for a removed match: plus the blanks after it; if nothing follows on the line, also the blanks
// before it, and the line break when the line is then empty.
function gapAround(string $code, int $s, int $e): array
{
    $len = strlen($code);
    while ($e < $len && ($code[$e] === ' ' || $code[$e] === "\t")) $e++;
    if ($e < $len && $code[$e] !== "\n" && $code[$e] !== "\r") return [$s, $e];
    while ($s > 0 && ($code[$s - 1] === ' ' || $code[$s - 1] === "\t")) $s--;
    if ($s > 0 && $code[$s - 1] !== "\n") return [$s, $e];
    return [$s, $e + (substr($code, $e, 2) === "\r\n" ? 2 : ($e < $len ? 1 : 0))];
}

/** Token context of one fix match, passed to a callable 'fix' as its second argument. */
final class At
{
    public function __construct(
        public readonly string $code,  // original file text
        public readonly string $mask,  // codeMask() of it
        public readonly array $toks,   // PhpToken[] of $code ([] for non-PHP files: every check below says no)
        public readonly int $start,    // match offsets
        public readonly int $end,
    ) {
    }

    /** The match is exactly one token of this kind, e.g. a cast token. */
    public function spans(int|string|array $kind): bool
    {
        $i = $this->at($this->start);
        return $i >= 0 && $this->toks[$i]->pos === $this->start && $this->toks[$i]->is($kind)
            && $this->start + strlen($this->toks[$i]->text) === $this->end;
    }

    /** The match starts at the name of a call to a global function: not a method, static, namespaced or declared name,
     *  and (unqualified) not a name this file imports with "use function" or declares as a function of its namespace. */
    public function isCall(): bool
    {
        $i = $this->at($this->start);
        if ($i < 0) return false;
        $t = $this->toks[$i];
        if (!($t->is(T_STRING) && $t->pos === $this->start) && !($t->is(T_NAME_FULLY_QUALIFIED) && substr_count($t->text, '\\') === 1)) return false;
        if (!$this->is($this->next($i), '(')) return false;
        $p = $this->prev($i);
        if ($this->is($p, '&')) $p = $this->prev($p);                  // function &name(
        if ($this->is($p, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST])) return false;
        return $t->is(T_NAME_FULLY_QUALIFIED) || $this->resolvesGlobal($t->text);
    }

    /** An unqualified call to function $name in this file reaches the global function, as far as this file shows: no
     *  "use function" imports another function under that name, and the file's namespace declares none of that name.
     *  A fix that writes an unqualified call to another function checks that name with this too. */
    public function resolvesGlobal(string $name): bool
    {
        $n = preg_quote($name, '/');
        if (preg_match('/\buse\s[^;]*\bfunction\b[^;]*\b' . $n . '\b/i', $this->mask)
            && !preg_match('/\buse\s+function\s+\\\\?' . $n . '\s*;/i', $this->mask)) return false;   // "use function name;" is the global one
        if (!preg_match('/\bnamespace\s+[^\s{;\\\\]/i', $this->mask) || !preg_match('/\bfunction\s+&?\s*' . $n . '\s*\(/i', $this->mask)) return true;
        foreach ($this->toks as $k => $f) {                             // a namespace function (not a method) of that name
            if (!$f->is(T_FUNCTION)) continue;
            $d = $this->next($k);
            if ($this->is($d, '&')) $d = $this->next($d);
            if ($this->is($d, T_STRING) && strcasecmp($this->toks[$d]->text, $name) === 0
                && $this->enclosing($k, [T_CLASS, T_TRAIT, T_ENUM, T_INTERFACE])[0] < 0) return false;
        }
        return true;
    }

    /** [argument, rest up to ')'] of the one plain argument of the call at the match start, when the match ends at the
     *  call's ')'; the rest is the blanks/comments after the argument, so text inserted between the two stays code.
     *  null for f(), f(...), f(...$a), f(name: $x), f($a, $b) and anything that is not a global function call. */
    public function arg(): ?array
    {
        if (!$this->isCall()) return null;
        $open = $this->next($this->at($this->start));
        $n = count($this->toks);
        for ($j = $open, $d = 0; $j < $n; $j++) {
            $x = $this->toks[$j]->text;
            if ($x === '(' || $x === '[' || $x === '{' || $x === '${') $d++;
            elseif ($x === ')' || $x === ']' || $x === '}') { if (--$d === 0) break; }
            elseif ($x === ',' && $d === 1) return null;
        }
        if ($j >= $n || $this->toks[$j]->pos + 1 !== $this->end) return null;
        $first = $this->next($open);
        if ($first === $j || $this->is($first, T_ELLIPSIS) || $this->is($this->next($first), ':')) return null;
        $s = $this->toks[$open]->pos + 1;
        $last = $this->toks[$this->prev($j)];
        $e = $last->pos + strlen($last->text);
        return [substr($this->code, $s, $e - $s), substr($this->code, $e, $this->toks[$j]->pos - $e)];
    }

    /** For a match starting at '[' right after "$v", "$this->p", "self::$p" or "static::$p": that text. null for
     *  array literals, nested $a[..][..], call results and anything else. */
    public function dimBase(): ?string
    {
        $i = $this->at($this->start);
        if ($i < 0 || $this->toks[$i]->pos !== $this->start || $this->toks[$i]->text !== '[') return null;
        $p = $this->prev($i);
        $q = $this->prev($p);
        $r = $this->prev($q);
        $text = fn(int $k): string => $k >= 0 ? $this->toks[$k]->text : '';
        if ($this->is($p, T_STRING)) return $this->is($q, T_OBJECT_OPERATOR) && $text($r) === '$this' ? '$this->' . $text($p) : null;
        if (!$this->is($p, T_VARIABLE)) return null;
        if ($this->is($q, T_DOUBLE_COLON)) return in_array(strtolower($text($r)), ['self', 'static'], true) ? $text($r) . '::' . $text($p) : null;
        return $this->is($q, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, '$']) ? null : $text($p);
    }

    /** Masked text from the 'function' keyword of the function whose body encloses the match up to the match;
     *  '' when the match is not inside a function body. */
    public function scope(): string
    {
        [$f] = $this->enclosing($this->at($this->start), [T_FUNCTION]);
        return $f < 0 ? '' : substr($this->mask, $this->toks[$f]->pos, $this->start - $this->toks[$f]->pos);
    }

    /** Masked text of the body "{...}" of the class, trait or enum (named or anonymous) that encloses the match;
     *  '' when there is none. */
    public function classBody(): string
    {
        [, $b] = $this->enclosing($this->at($this->start), [T_CLASS, T_TRAIT, T_ENUM, T_INTERFACE]);
        return $b >= 0 && preg_match('/\G(\{(?:[^{}]++|(?1))*+\})/', $this->mask, $mm, 0, $this->toks[$b]->pos) ? $mm[0] : '';
    }

    /** [keyword index, '{' index] of the innermost declaration of a $kinds keyword whose body encloses token $i,
     *  [-1, -1] if none. Braces are matched by token id, so a "}" inside a string part does not count. */
    private function enclosing(int $i, array $kinds): array
    {
        for ($d = 0; --$i >= 0;) {
            $id = $this->toks[$i]->id;
            if ($id === 125) $d++;                                                          // '}'
            elseif (($id === 123 || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) && $d-- === 0) {
                $d = 0;
                for ($j = $i - 1; $j >= 0 && !in_array($this->toks[$j]->id, [59, 123, 125], true); $j--) {   // ; { }
                    if ($this->toks[$j]->is($kinds) && !$this->is($this->prev($j), T_DOUBLE_COLON)) return [$j, $i];
                }
            }
        }
        return [-1, -1];
    }

    /** Replacement that drops a matched statement "call(args);": '' where it stands in a block or statement list,
     *  ';' where it is the brace-less body of if/elseif/else/for/foreach/while/do (control flow stays the same),
     *  null where it is anything else, or when an argument could have a side effect (calls, assignments, ...). */
    public function dropStatement(): ?string
    {
        $i = $this->at($this->start);
        if ($i < 0 || $this->toks[$i]->pos !== $this->start || $this->code[$this->end - 1] !== ';') return null;
        $count = ['(' => 0, ')' => 0, ';' => 0];
        for ($j = $i, $n = count($this->toks); $j < $n && $this->toks[$j]->pos < $this->end; $j++) {
            $t = $this->toks[$j];
            if (isset($count[$t->text])) $count[$t->text]++;
            elseif (!$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_VARIABLE, T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED,
                T_STATIC, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER,
                '[', ']', '@'])) return null;
        }
        if ($count !== ['(' => 1, ')' => 1, ';' => 1]) return null;
        $ctx = $this->statement($i);
        return $ctx === 'block' ? '' : ($ctx === 'body' ? ';' : null);
    }

    /** 'block' if a statement starting at token $i stands in a block/statement list, 'body' if it is the brace-less
     *  body of if/elseif/else/for/foreach/while/do, '' otherwise (expression, ternary, label, for(;;) header, ...). */
    private function statement(int $i): string
    {
        $p = $this->prev($i);
        if ($p < 0 || $this->is($p, [T_OPEN_TAG, ';', '{', '}'])) return $this->inParens($p) ? '' : 'block';
        if ($this->is($p, [T_ELSE, T_DO])) return 'body';
        if ($this->is($p, ')')) return $this->closesHeader($p) ? 'body' : '';
        if (!$this->is($p, ':')) return '';
        $q = $this->prev($p);                                           // else: / default: / if (...): / case ...:
        if ($this->is($q, [T_ELSE, T_DEFAULT]) || ($this->is($q, ')') && $this->closesHeader($q))) return 'block';
        for ($d = 0; $q >= 0; $q = $this->prev($q)) {
            $x = $this->toks[$q]->text;
            if ($x === ')' || $x === ']') $d++;
            elseif ($x === '(' || $x === '[') { if (--$d < 0) return ''; }
            elseif ($d === 0 && $this->is($q, T_CASE)) return 'block';
            elseif ($d === 0 && in_array($x, [';', '{', '}', '?'], true)) return '';     // ternary, label, ...
        }
        return '';
    }

    /** Token $i sits inside an unclosed '(' of its block: a for(;;) header or call arguments. */
    private function inParens(int $i): bool
    {
        for ($d = 0, $b = 0; $i >= 0; $i--) {
            $x = $this->toks[$i]->text;
            if ($x === ')') $d++;
            elseif ($x === '(' && $d-- === 0) return true;
            elseif ($x === '}') $b++;
            elseif (($x === '{' || $x === '${') && $b-- === 0) return false;
        }
        return false;
    }

    /** Token $i is the ')' that closes the header of if/elseif/while/for/foreach/switch/declare. */
    private function closesHeader(int $i): bool
    {
        for ($d = 0; $i >= 0; $i--) {
            $x = $this->toks[$i]->text;
            if ($x === ')') $d++;
            elseif ($x === '(' && --$d === 0) return $this->is($this->prev($i), [T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE]);
        }
        return false;
    }

    /** Index of the token that contains byte $off, -1 if none. */
    private function at(int $off): int
    {
        for ($lo = 0, $hi = count($this->toks) - 1, $i = -1; $lo <= $hi;) {
            $mid = ($lo + $hi) >> 1;
            if ($this->toks[$mid]->pos <= $off) { $i = $mid; $lo = $mid + 1; } else { $hi = $mid - 1; }
        }
        return $i;
    }

    private function prev(int $i): int
    {
        while (--$i >= 0 && $this->toks[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]));
        return $i;
    }

    private function next(int $i): int
    {
        $n = count($this->toks);
        while (++$i < $n && $this->toks[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]));
        return $i < $n ? $i : -1;
    }

    private function is(int $i, int|string|array $kind): bool
    {
        return $i >= 0 && $this->toks[$i]->is($kind);
    }
}

$findings = [];
$fixedFiles = 0;
foreach ($args as $root) {
    if (!file_exists($root)) { fwrite(STDERR, "skip missing path: $root\n"); continue; }
    $it = is_dir($root)
        ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS))
        : [new SplFileInfo($root)];
    foreach ($it as $f) {
        $path = $f->getPathname();
        // ponytail: tests skipped; drop this line to include them. Only below <path>, so a root under /tests/ still scans.
        if (preg_match('#/(Test|tests|\.git|node_modules)/#', substr($path, strlen(rtrim($root, '/'))))) continue;
        $applicable = array_filter($rules, fn($r) => preg_match($r['files'], $path));
        if (!$applicable) continue;
        $code = file_get_contents($path);
        $orig = $code;
        $isPhp = (bool)preg_match('/\.(php|phtml)$/i', $path);
        $ctx = $stripped = null; // [tokens, mask] and comment-stripped text of the current $code, built on demand
        foreach ($applicable as $r) {
            if (!empty($r['when']) && !preg_match($r['when'], $code)) continue;
            if ($r['fix'] !== null) { // a rule with a fix only sees PHP code, when fixing and when reporting
                $ctx ??= tokenContext($code, $isPhp);
                // until nothing changes: a match nested in another one (f(f($x))) is only seen on the next pass
                $seen = function () use ($r, $isPhp, &$code, &$ctx, &$stripped) { // by reference: all three change while fixing
                    return $r['strings'] && $isPhp ? ($stripped ??= stripComments($code)) : $ctx[1];
                };
                for ($pass = 0; $opts['fix'] && $pass < 5 && ($new = applyFix($r, $code, $ctx[0], $seen())) !== $code; $pass++) {
                    $code = $new;
                    $ctx = tokenContext($code, $isPhp);
                    $stripped = null;
                }
            }
            $hay = $r['fix'] !== null && $isPhp ? $seen() : ($r['skipComments'] ? ($stripped ??= stripComments($code)) : $code);
            if (!preg_match_all($r['find'], $hay, $m, PREG_OFFSET_CAPTURE)) continue;
            foreach ($m[0] as [$txt, $off]) {
                $line = substr_count($hay, "\n", 0, $off) + 1;
                $src = trim(explode("\n", $code)[$line - 1] ?? '');
                $findings[] = ['rule' => $r['id'], 'level' => $r['level'], 'file' => $path, 'line' => $line,
                    'code' => mb_strimwidth($src, 0, 160, '…'), 'note' => $r['note'], 'autofix' => $r['fix'] !== null];
            }
        }
        if ($code !== $orig) { file_put_contents($path, $code); $fixedFiles++; }
    }
}

$byRule = [];
foreach ($findings as $x) {
    printf("%-10s %-28s %s:%d  %s\n", $x['level'], $x['rule'], $x['file'], $x['line'], $x['code']);
    $byRule[$x['rule']] ??= [0, $x['level'], $x['note'], $x['autofix']];
    $byRule[$x['rule']][0]++;
}
echo "\n==== summary ====\n";
ksort($byRule);
foreach ($byRule as $id => [$n, $lvl, $note, $af]) printf("%5d  %-10s %-28s %s%s\n", $n, $lvl, $id, $af ? '[autofix] ' : '', $note);
if ($opts['fix']) echo "files modified: $fixedFiles\n";
if ($opts['json']) file_put_contents($opts['json'], json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
exit($findings ? 1 : 0);
