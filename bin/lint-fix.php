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
 *    vendor-patch.sh or a newer release), and an intersection type is left for you.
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

$fixed = 0;
$seen = [];
foreach (file($lintFile) as $l) {
    if (preg_match('/A (?:method|function) with return type must return a value in (.+) on line (\d+)/', $l, $m)) {
        [, $file, $line] = $m;
        if (isset($seen["$file:$line"])) continue;
        $seen["$file:$line"] = 1;
        if (!str_starts_with($file, '/')) $file = rtrim($root, '/') . '/' . $file;
        if (!is_file($file)) { fwrite(STDERR, "missing: $file\n"); continue; }
        $toks = token_get_all((string)file_get_contents($file));
        $at = bareReturnInExecuteInt($toks, (int)$line);
        if ($at === null) { fwrite(STDERR, "manual: $file:$line must return a value\n"); continue; }
        $toks[$at][1] .= ' 1';
        file_put_contents($file, implode('', array_map(fn($t) => is_array($t) ? $t[1] : $t, $toks)));
        $fixed++;
        echo "review: $file:$line bare return -> return 1;\n";
        continue;
    }
    if (preg_match('/Implicitly marking parameter \$(\w+) as nullable is deprecated.* in (.+) on line (\d+)/', $l, $m)) {
        [, $param, $file, $line] = $m;
        if (isset($seen["$file:$line:?$param"])) continue;
        $seen["$file:$line:?$param"] = 1;
        if (preg_match('#(^|/)vendor/#', $file)) { $vendor = ($vendor ?? 0) + 1; continue; }
        if (!str_starts_with($file, '/')) $file = rtrim($root, '/') . '/' . $file;
        if (!is_file($file)) { fwrite(STDERR, "missing: $file\n"); continue; }
        $lines = file($file);
        for ($i = (int)$line - 1, $n = 0; isset($lines[$i]); $i++) {  // the signature may span lines: up to its `{` or `;`
            $new = preg_replace_callback('/(?<![?|&\\\\\w])((?:\\\\?\w+)(?:\\\\\w+)*(?:\s*[|&]\s*(?:\\\\?\w+)(?:\\\\\w+)*)*)(\s+&?\s*\$' . $param . '\s*=\s*null\b)/i',
                fn($x) => str_contains($x[1], '&') ? $x[0] : (str_contains($x[1], '|') ? "$x[1]|null" : "?$x[1]") . $x[2], $lines[$i], 1, $n);
            if (($n && $new !== $lines[$i]) || preg_match('/[{;]/', $lines[$i])) break;
            $n = 0;
        }
        if ($n && isset($lines[$i]) && $new !== $lines[$i]) { $lines[$i] = $new; file_put_contents($file, implode('', $lines)); $fixed++; }
        else fwrite(STDERR, "manual: $file:$line \$$param (implicit nullable: type not found on the signature, or an intersection type)\n");
        continue;
    }
    if (!preg_match('/Optional parameter \$(\w+) declared before required parameter .* in (.+) on line (\d+)/', $l, $m)) continue;
    [, $param, $file, $line] = $m;
    if (isset($seen["$file:$line:$param"])) continue;
    $seen["$file:$line:$param"] = 1;
    if (!str_starts_with($file, '/')) $file = rtrim($root, '/') . '/' . $file;
    if (!is_file($file)) { fwrite(STDERR, "missing: $file\n"); continue; }
    $lines = file($file);
    for ($i = (int)$line - 1, $n = 0; isset($lines[$i]); $i++) {
        $new = preg_replace('/(\$' . $param . ')\s*=\s*null\b/i', '$1', $lines[$i], 1, $n);
        if ($n || preg_match('/[{;]/', $lines[$i])) break;
    }
    if ($n) { $lines[$i] = $new; file_put_contents($file, implode('', $lines)); $fixed++; }
    else fwrite(STDERR, "manual: $file:$line \$$param (default is not null)\n");
}
if (!empty($vendor)) echo "implicit-nullable deprecations in vendor/ left alone: $vendor (a newer release, or bin/vendor-patch.sh for an abandoned package)\n";
echo "lint-driven fixes applied: $fixed\n";
