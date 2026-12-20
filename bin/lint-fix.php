<?php
/**
 * Applies deterministic fixes driven by `php -l` output (bin/lint.sh writes it).
 *   php lint-fix.php <lint-output.txt> <project-root>
 *
 * Handles:
 *  - "Optional parameter $x declared before required parameter $y is implicitly treated as a required parameter"
 *    -> drop the "= null" default (param was already effectively required; ?Type keeps null allowed). PHP 8.5 reports
 *    the parameter's line, 8.3/8.4 the line where the signature starts: the search runs from there to the first `{`/`;`.
 *  - "A method with return type must return a value" (PHP 8.3: "A function ..."; bare `return;` in execute() after the
 *    Symfony `: int` fix) -> `return 1;` (before, Symfony threw TypeError on the null anyway). Printed for review.
 *    Only when the function whose body encloses the return (by brace nesting: a closure or nested function is its own
 *    scope) is `execute(...): int`; anything else is left for you ("manual:").
 *  - "Implicitly marking parameter $x as nullable is deprecated" (8.4+; under Magento a deprecation is an exception, so
 *    one such signature stops setup:di:compile) -> `Type $x = null` becomes `?Type $x = null`, `A|B $x = null` becomes
 *    `A|B|null $x = null`: the same type PHP already used. Not in vendor/ (composer writes those files: use
 *    vendor-patch.sh or a newer release); an intersection or DNF type and a union wrapped over lines are left for you.
 *    Only the parameter of that exact name, the first one from the reported line on (8.4 reports a closure with
 *    use(...) on its `use` line: the search starts at the closure's first line, which its name holds).
 * Each edit is kept only when `php -l` of the running PHP then shows no parse error, no fatal error (but a further bare
 * return that compiling now reaches) and not the message it fixed; else the file is put back and the message printed
 * as "manual:". What that lint shows after an edit is handled in the same run (`?Type $x = null` before a required
 * parameter, after the nullable fix, becomes `?Type $x`).
 */
[$_, $lintFile, $root] = $argv + [null, null, null];
if (!$lintFile || !$root) { fwrite(STDERR, "usage: php lint-fix.php <lint.txt> <root>\n"); exit(2); }

/** index of the first bare `return;` token on $line when its enclosing function is `execute(...): int`, else null */
function bareReturnInExecuteInt(array $toks, int $line): ?int
{
    $text = fn($t) => is_array($t) ? $t[1] : $t;
    $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $stack = [];  // per open brace: [T_FUNCTION index, body brace index] of the function it opens, or null
    $fn = null;   // T_FUNCTION whose body brace is not reached yet
    $parens = 0;  // parentheses open since that T_FUNCTION
    foreach ($toks as $i => $t) {
        $id = is_array($t) ? $t[0] : $t;
        if ($id === T_FUNCTION) {
            [$fn, $parens] = [$i, 0];
        } elseif ($id === '(' || $id === ')') {
            $parens += $id === '(' ? 1 : -1;
        } elseif ($id === ';' && $fn !== null && $parens === 0) {
            $fn = null; // abstract/interface method, `use function`
        } elseif ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $stack[] = $id === '{' && $fn !== null && $parens === 0 ? [$fn, $i] : null;
            $fn = $id === '{' && $parens === 0 ? null : $fn;
        } elseif ($id === '}') {
            array_pop($stack);
        } elseif ($id === T_RETURN && $t[2] === $line) {
            for ($j = $i + 1; isset($toks[$j]) && is_array($toks[$j]) && in_array($toks[$j][0], $skip, true); $j++);
            if (($toks[$j] ?? null) !== ';') {
                continue;
            }
            $open = array_values(array_filter($stack));
            if (!$open) {
                return null;
            }
            [$f, $body] = end($open);
            $sig = '';
            for ($k = $f; $k < $body; $k++) {
                $sig .= is_array($toks[$k]) && in_array($toks[$k][0], $skip, true) ? '' : $text($toks[$k]);
            }
            return preg_match('/^function&?execute\(.*\):int$/is', $sig) ? $i : null;
        }
    }
    return null;
}

/** Writes $new over $file and keeps it when the running PHP lints it as the header says; else puts $old back.
 *  What that lint shows now (lint.sh's format), or null. */
function relint(string $file, string $old, string $new, string $msg): ?array
{
    file_put_contents($file, $new);
    exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=stderr -d log_errors=0 -l ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
    $out = array_values(preg_replace('/^PHP /', '', preg_grep('/^(PHP )?(Deprecated|Fatal error|Parse error|Warning):/', $out)));
    if (in_array($msg, $out, true) || preg_grep('/^(Parse|Fatal) error:(?! A (?:method|function) with return type must return a value in)/', $out)
        || ($rc !== 0 && !preg_grep('/^Fatal error:/', $out))) {
        file_put_contents($file, $old);
        return null;
    }
    return $out;
}

$fixed = 0;
$left = 0; // manual:/missing: lines: exit 1, so that the step that needs the fix fails
$seen = [];
$now = [];  // per edited file: what its lint showed after our last edit there
$queue = file($lintFile, FILE_IGNORE_NEW_LINES);
// a closure's message after that of the function around it (lint.sh's sort -u under en_US.UTF-8 puts "{closure:" first):
// on a shared line the search edits the first parameter of that name, the outer one
usort($queue, fn($a, $b) => substr_count($a, '{closure:') <=> substr_count($b, '{closure:'));
for ($q = 0, $given = count($queue); isset($queue[$q]); $q++) {
    if (!preg_match('/^(.*?) in (.+) on line (\d+)$/', rtrim($queue[$q]), $m)) continue;
    [, $what, $file, $line] = $m;
    $inVendor = preg_match('#(^|/)vendor/#', $file);
    if ($q < $given && !str_starts_with($file, '/')) $file = rtrim($root, '/') . '/' . $file;
    $l = "$what in $file on line $line";
    // past $given: queued by a lint after an edit, skipped when a later edit of that file has dealt with it already
    if (isset($seen[$l]) || ($q >= $given && !in_array($l, $now[$file] ?? [], true))) continue;
    $seen[$l] = 1;
    if (preg_match('/A (?:method|function) with return type must return a value$/', $what)) {
        if (!is_file($file)) { $left++; fwrite(STDERR, "missing: $file\n"); continue; }
        $toks = token_get_all($old = (string)file_get_contents($file));
        $at = bareReturnInExecuteInt($toks, (int)$line);
        if ($at === null) { $left++; fwrite(STDERR, "manual: $file:$line must return a value\n"); continue; }
        $toks[$at][1] .= ' 1';
        $new = implode('', array_map(fn($t) => is_array($t) ? $t[1] : $t, $toks));
        $label = 'must return a value';
    } elseif (preg_match('/(Implicitly marking|Optional) parameter \$(\w+) (?:as nullable is deprecated|declared before required)/', $what, $p)) {
        [, $kind, $param] = $p;
        if ($kind !== 'Optional' && $inVendor) { $vendor = ($vendor ?? 0) + 1; continue; }
        if (!is_file($file)) { $left++; fwrite(STDERR, "missing: $file\n"); continue; }
        $lines = file($file);
        $old = implode('', $lines);
        $from = preg_match('/\{closure:.*:(\d+)\}\(\): /', $what, $c) ? min((int)$c[1], (int)$line) : (int)$line;
        // the signature may span lines: up to the first parameter of that name (case matters), or its `{` or `;`
        for ($i = $from - 1, $n = 0; isset($lines[$i]); $i++) {
            $new = $kind === 'Optional' ? preg_replace('/(\$(?-i:' . $param . '))\s*=\s*null\b/i', '$1', $lines[$i], 1, $n)
                // not a type with null/mixed (already nullable), nor one after | & ? ) across blanks and lines (DNF, wrapped union)
                : preg_replace_callback('/(?<![?|&\\\\\w])(?!(?:\\\\?\w+(?:\\\\\w+)*\s*[|&]\s*)*(?:null|mixed)\b)((?:\\\\?\w+)(?:\\\\\w+)*(?:\s*[|&]\s*(?:\\\\?\w+)(?:\\\\\w+)*)*)(\s+&?\s*\$(?-i:' . $param . ')\s*=\s*null\b)/i',
                    fn($x) => str_contains($x[1][0], '&') || preg_match('/[|&?)]\s*\z/', implode('', array_slice($lines, 0, $i)) . substr($lines[$i], 0, $x[1][1]))
                        ? $x[0][0] : (str_contains($x[1][0], '|') ? "{$x[1][0]}|null" : "?{$x[1][0]}") . $x[2][0], $lines[$i], 1, $n, PREG_OFFSET_CAPTURE);
            if ($n || preg_match('/[{;]/', $lines[$i])) break;
        }
        if (!$n || $new === $lines[$i]) {
            $left++; fwrite(STDERR, "manual: $file:$line \$$param (" . ($kind === 'Optional' ? 'default is not null' : 'implicit nullable: type not found on the signature, or an intersection/DNF type or a union over lines') . ")\n");
            continue;
        }
        $lines[$i] = $new;
        $new = implode('', $lines);
        $label = "\$$param";
    } else {
        continue;
    }
    if (($out = relint($file, $old, $new, $l)) === null) {
        $left++; fwrite(STDERR, "manual: $file:$line $label (after the edit PHP " . PHP_VERSION . " did not lint the file clean: left as it was)\n");
        continue;
    }
    $fixed++;
    if ($label === 'must return a value') echo "review: $file:$line bare return -> return 1;\n";
    array_push($queue, ...($now[$file] = $out));
}
if (!empty($vendor)) echo "implicit-nullable deprecations in vendor/ left alone: $vendor (a newer release, or bin/vendor-patch.sh for an abandoned package)\n";
echo "lint-driven fixes applied: $fixed\n";
exit($left ? 1 : 0);
