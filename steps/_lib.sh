# shellcheck shell=bash
# Shared helpers for steps/*.sh
set -euo pipefail
KIT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
source "$KIT/kit.env"
export MAGENTO_ROOT CUSTOM_PATHS INFRA_PATHS REPORT_DIR TOOLS_DIR M248_VERSION M249_VERSION
cd "$MAGENTO_ROOT"
MAGENTO_ROOT="$PWD"   # absolute from here on: sub-scripts get this path
# git is optional: inside a container /var/www/html is often a volume, not a checkout. Diffs are then reviewed
# on the host (bind-mounted dirs) and the clean-tree gate is skipped with a warning.
HAVE_GIT=0; git rev-parse --show-toplevel >/dev/null 2>&1 && HAVE_GIT=1
REPO_ROOT="${REPO_ROOT:-$([[ $HAVE_GIT == 1 ]] && git rev-parse --show-toplevel || dirname "$MAGENTO_ROOT")}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
COMPOSER_MIN=2.9.3   # needed by 2.4.8-p5 / 2.4.9 (Adobe lists 2.10)
COMPOSER_VERSION=""
mkdir -p "$REPORT_DIR"

say() { printf '\n\033[1m== %s\033[0m\n' "$*"; }
need_clean() {
  [[ $HAVE_GIT == 1 ]] || { echo "WARN: $MAGENTO_ROOT is not a git checkout; cannot verify a clean tree. Commit on the host before running a step." >&2; return 0; }
  git diff --quiet && git diff --cached --quiet || { echo "working tree not clean: commit first, each step must be one reviewable diff" >&2; exit 1; }
}
paths() { for p in $CUSTOM_PATHS; do if [[ -e $p ]]; then printf "%s " "$p"; fi; done; }
meta_version() { php -r '$c=json_decode(file_get_contents("composer.json"),true); echo $c["require"]["magento/product-enterprise-edition"] ?? $c["require"]["magento/product-community-edition"] ?? "";'; }
meta_name() { php -r '$c=json_decode(file_get_contents("composer.json"),true); echo isset($c["require"]["magento/product-enterprise-edition"]) ? "magento/product-enterprise-edition" : "magento/product-community-edition";'; }
# the metapackage version vendor/ actually has installed
installed_meta_version() {
  php -r '$j = json_decode((string)@file_get_contents("vendor/composer/installed.json"), true) ?: [];
    foreach ($j["packages"] ?? $j as $p) if (($p["name"] ?? "") === $argv[1]) { echo $p["version"]; break; }' "$(meta_name)"
}
# 2.4.7-p10 -> 2.4.7
release_line() { printf '%s' "${1%%-*}"; }
# ver_lt 2.8.6 2.9.3 -> true (numeric x.y.z)
ver_lt() {
  local IFS=. i a b
  a=($1); b=($2)
  for i in 0 1 2; do
    (( 10#${a[i]:-0} < 10#${b[i]:-0} )) && return 0
    (( 10#${a[i]:-0} > 10#${b[i]:-0} )) && return 1
  done
  return 1
}

# composer >= COMPOSER_MIN; checked before anything is changed
need_composer() {
  local out re='Composer (version )?([0-9]+\.[0-9]+\.[0-9]+)'
  out="$($COMPOSER_BIN --version --no-ansi 2>/dev/null || true)"
  if [[ ! $out =~ $re ]]; then
    echo "WARN: cannot read the version from '$COMPOSER_BIN --version'; composer >= $COMPOSER_MIN is required" >&2
    return 0
  fi
  COMPOSER_VERSION="${BASH_REMATCH[2]}"
  if ver_lt "$COMPOSER_VERSION" "$COMPOSER_MIN"; then
    echo "composer $COMPOSER_VERSION is too old: Magento 2.4.8-p5 / 2.4.9 need composer >= $COMPOSER_MIN (Adobe lists 2.10)." >&2
    echo "  Run '$COMPOSER_BIN self-update', or download a newer composer.phar and set COMPOSER_BIN='php /path/to/composer.phar'." >&2
    exit 1
  fi
}

# Start of steps 20/30: sets BASE (the version upgraded from) and RESUME.
# RESUME=1 means composer.json already requires the target because an earlier run of this step stopped half-way
# (e.g. composer update failed and the blockers are being fixed in composer.json). The snapshot of that run
# (vendor_orig/.kit-base) names the base; the clean-tree check and composer-sync are skipped, the rest runs again.
# The base is the release before, or an earlier patch level of the target's own release (2.4.9 -> 2.4.9-p1).
step_prepare() {  # <base release line, e.g. 2.4.7> <target tag>
  local line="$1" target="$2" cur own
  own="$(release_line "$target")"
  cur="$(meta_version)"
  RESUME=0
  if [[ "$cur" == "$target" ]]; then
    BASE="$(cat vendor_orig/.kit-base 2>/dev/null || true)"
    if [[ "$(release_line "$BASE")" != "$line" && ( "$(release_line "$BASE")" != "$own" || "$BASE" == "$target" ) ]]; then
      echo "composer.json already requires $target, but vendor_orig/.kit-base does not name a $line-x base from an earlier run of this step:" >&2
      echo "  nothing to resume. Put composer.json/composer.lock back to the $line-x versions, run '$COMPOSER_BIN install', then run this step." >&2
      exit 1
    fi
    RESUME=1
    say "resuming: composer.json already requires $target (base $BASE, from vendor_orig/.kit-base)"
    echo "the clean-tree check and composer-sync are skipped; composer update and everything after it run again"
  else
    need_clean
    if [[ "$(release_line "$cur")" != "$line" && "$(release_line "$cur")" != "$own" ]]; then
      echo "expected magento $line, $line-pN or another patch level of $own in composer.json, found '${cur:-none}'" >&2
      exit 1
    fi
    # the same release is a base only when it is OLDER than the target: anything else would replace the snapshot of
    # the real base (vendor_orig) with the newer level and then find nothing to update
    if [[ "$(release_line "$cur")" == "$own" ]] && ! php -r 'exit(version_compare($argv[1], $argv[2], "<") ? 0 : 1);' "$cur" "$target"; then
      echo "composer.json already requires $cur, not older than $target: nothing to update. To go back to the level before this step's last run ($(cat vendor_orig/.kit-base 2>/dev/null)): cp vendor_orig/.kit-base-composer.json composer.json && cp vendor_orig/.kit-base-composer.lock composer.lock && $COMPOSER_BIN install; run this step again only if that level is older than $target" >&2
      exit 1
    fi
    BASE="$cur"
  fi
  need_composer
}

# the magento2 git-root composer.json of a tag: the kit's data/, else the copy composer-sync.php downloaded into TOOLS_DIR
root_json() { local f="$KIT/data/magento2-root-$1.json"; [[ -f $f ]] || f="$TOOLS_DIR/magento2-root-$1.json"; printf %s "$f"; }

# vendor dirs of packages the project added on top of Magento (lint them too: their deprecations throw under Magento as well)
project_vendor_dirs() {
  php -r '
    $c = json_decode(file_get_contents("composer.json"), true);
    $root = json_decode(file_get_contents($argv[1]), true);
    foreach ($c["require"] as $p => $_) if (!isset($root["require"][$p]) && str_contains($p, "/") && !str_starts_with($p, "magento/") && is_dir("vendor/$p")) echo "vendor/$p ";
  ' "$(root_json "$(meta_version)")" 2>/dev/null || true
}

# keep vendor_orig out of git without touching .gitignore
exclude_vendor_orig() {
  [[ $HAVE_GIT == 1 ]] || return 0
  local ex; ex="$(git rev-parse --git-path info/exclude)"
  local rel; rel="$(git rev-parse --show-prefix)vendor_orig/"
  grep -qxF "/$rel" "$ex" 2>/dev/null || echo "/$rel" >> "$ex"
}

core_forks_has_snapshot() { grep -q -e '--snapshot' "$KIT/bin/core-forks.php"; }

# vendor_orig = the pre-upgrade vendor, plus .kit-* entries: the base composer.json/lock and the core-forks
# snapshot. vendor_orig/.kit-base names the base version and is written last, so it only exists for a complete
# snapshot. A snapshot of the same base is never replaced: after a failed composer update vendor/ is already
# (partly) the new version and must not become the "original".
snapshot_vendor() {  # <base version>
  local base="$1" have
  if [[ "$(cat vendor_orig/.kit-base 2>/dev/null || true)" == "$base" ]]; then
    say "vendor_orig already holds $base from an earlier run: kept (delete vendor_orig to take a new snapshot)"
    [[ -f vendor_orig/.kit-root-files ]] || echo "WARN: vendor_orig/.kit-root-files is missing (an older kit took this snapshot): missing-classes.php does not list a class the step deletes. Delete vendor_orig to take a new snapshot." >&2
    return 0
  fi
  [[ -d vendor/magento/framework ]] || { echo "vendor/ not installed: run '$COMPOSER_BIN install' on the current lock first" >&2; exit 1; }
  have="$(installed_meta_version)"
  if [[ "$have" != "$base" ]]; then
    echo "vendor/ has $(meta_name) '${have:-?}' installed but composer.json requires $base: run '$COMPOSER_BIN install' on the $base lock first (vendor_orig must be the pre-upgrade vendor)" >&2
    exit 1
  fi
  say "snapshot vendor -> vendor_orig (for core-forks, preferences + upgrade-patch-helper)"
  rm -rf vendor_orig && cp -a vendor vendor_orig
  cp composer.json vendor_orig/.kit-base-composer.json
  if [[ -f composer.lock ]]; then cp composer.lock vendor_orig/.kit-base-composer.lock; fi
  # the PHP files outside vendor/ now (app/code, setup/src, lib, ...): missing-classes.php counts a class of these that
  # is deleted later (DELETE_ORPHANS, DROP_DEAD_PLUGINS) as one the old tree had
  find . \( -path ./vendor -o -path ./vendor_orig -o -path ./generated -o -path ./var -o -path ./pub -o -path ./dev -o -name node_modules \) -prune \
    -o -type f -name '*.php' -print > vendor_orig/.kit-root-files 2>/dev/null \
    || echo "WARN: the list of PHP files outside vendor/ (vendor_orig/.kit-root-files) is incomplete: missing-classes.php may not list a class deleted after this point" >&2
  # files deployed from magento2-base (setup/, app/*.php, ...) that you customized get overwritten by composer
  # update: core-forks.php keeps a copy from before
  if core_forks_has_snapshot; then
    php "$KIT/bin/core-forks.php" --snapshot "$MAGENTO_ROOT" "$MAGENTO_ROOT/vendor_orig/.kit-forks-pre" \
      || echo "WARN: core-forks.php --snapshot failed: the forks report compares against the files as they are after the update" >&2
  fi
  echo "$base" > vendor_orig/.kit-base
  exclude_vendor_orig
}

# core-forks report, against the pre-update snapshot when snapshot_vendor took one
core_forks() {  # <out-dir>
  local pre="$MAGENTO_ROOT/vendor_orig/.kit-forks-pre" rc=0
  # a run that dies must not leave an earlier run's lists to delete_orphans and the lint
  rm -f "$1/orphans.txt" "$1/unshipped-php.txt" "$1/SUMMARY.txt"
  if core_forks_has_snapshot && [[ -f $pre/manifest.json ]]; then
    php "$KIT/bin/core-forks.php" . "$1" --pre="$pre" || rc=$?
  else
    php "$KIT/bin/core-forks.php" . "$1" || rc=$?
  fi
  if [[ $rc != 0 ]]; then
    rm -f "$1/orphans.txt"
    step_fail "core-forks.php exited $rc: the forks report in $1 is incomplete, no leftover file was deleted"
  fi
}

# DELETE_ORPHANS=1: delete the leftover core files core-forks.php listed in <out-dir>/orphans.txt (no installed package
# ships them, before or after the update, they sit in a namespace those packages use, carry core's copyright header and
# nothing of yours names them). Default: listed only. With git only a file git has as it is: the others are kept, one
# line each. Each deleted file is copied to <out-dir>/deleted/ first and named in <out-dir>/orphans-deleted.txt, which
# a re-run only appends to (orphans.txt of a re-run no longer has them).
delete_orphans() {  # <forks out-dir>
  [[ "${DELETE_ORPHANS:-0}" == 1 && -s "$1/orphans.txt" ]] || return 0
  local f n=0
  while IFS= read -r f; do
    [[ -n $f && -f $f ]] || continue
    if [[ $HAVE_GIT == 1 ]] && ! { git ls-files --error-unmatch -- "$f" >/dev/null 2>&1 && git diff --quiet HEAD -- "$f"; }; then
      echo "   kept (git does not have it as it is: untracked or changed): $f"; continue
    fi
    if mkdir -p "$1/deleted/$(dirname "$f")" && cp -p -- "$f" "$1/deleted/$f" && rm -f -- "$f"; then
      printf '%s\n' "$f" >> "$1/orphans-deleted.txt"; echo "   deleted: $f"; n=$((n + 1))
    else
      step_fail "leftover $f not deleted: copying it to $1/deleted/ or removing it failed"
    fi
  done < "$1/orphans.txt"
  # the lint that follows reads unshipped-php.txt: it must not name files that are gone
  if [[ -f "$1/unshipped-php.txt" ]]; then
    while IFS= read -r f; do if [[ -f $f ]]; then printf '%s\n' "$f"; fi; done < "$1/unshipped-php.txt" > "$1/unshipped-php.txt.kept"
    mv "$1/unshipped-php.txt.kept" "$1/unshipped-php.txt"
  fi
  echo "DELETE_ORPHANS=1: $n leftover core file(s) deleted (every deletion so far: $1/orphans-deleted.txt, copies in $1/deleted/)"
}

# Preflight: can composer see <package> <version> with the configured repositories and credentials?
# Otherwise a missing entitlement shows up as a resolver error that only names the locked version.
composer_can_see() {  # <package> <version>
  local log="$REPORT_DIR/composer-show-$2.log"
  if $COMPOSER_BIN show -a --no-interaction "$1" "$2" > "$log" 2>&1; then return 0; fi
  # composer's own message only: git says "repository '...' not found" for a dead VCS repository
  if grep -qF "Package \"$1\" not found" "$log"; then
    echo "!! $1 $2 is not available from your composer repositories with the current credentials." >&2
    echo "   Either $2 does not exist (yet), or the repo.magento.com keys in auth.json / COMPOSER_AUTH do not include" >&2
    echo "   this package or edition: keys without an Adobe Commerce entitlement get 'not found' for" >&2
    echo "   magento/product-enterprise-edition. Use the access keys of the licence owner, then check: $COMPOSER_BIN show -a $1 $2" >&2
  else
    echo "!! '$COMPOSER_BIN show -a $1 $2' failed (network, credentials or a repository error): see $log" >&2
  fi
  exit 1
}

# cweagans/composer-patches 1.x, after composer update. Returns 1, so the step fails, for every entry the log names as
# not applied, every package extra.patches names that the new composer.lock does not have (removed, replaced or provided
# by another package: nothing applies those entries and nothing says so), and every patched file vendor/ has at two
# strip levels with different content (cweagans keeps the first level `patch` exits 0 at: a new file the new version ships now lands in a stray
# b/ copy). An entry that did not apply is judged on its package as shipped: `patch` keeps the hunks and files that did
# apply, so the package is reinstalled without plugins (nothing patched) and its patches_applied forgotten, which makes
# the next composer update patch it again. Only a patch that applies in reverse there, whole and without fuzz, is
# "already in the new code". With DROP_APPLIED_PATCHES=1 those entries (package + description) are taken out of
# extra.patches (composer config; the patch files stay; each one appended to $REPORT_DIR/patches-dropped.txt): returns
# 2 when that covered every problem, and composer_update then runs once more. URLs are printed without user:pw@ and query.
# ponytail: reads the 1.x log lines and root extra.patches only; 2.x and patches-file stop at composer's own message
patch_hint() {  # <composer update log>
  local rc=0
  php -r '
    [$_, $log, $dropOn, $composer] = $argv;
    $mask = fn(string $u): string => preg_replace(["~(://)[^/?#\s]*@~", "~[?#].*$~s"], ["\\1***@", "?***"], $u);
    $all = json_decode((string)file_get_contents("composer.json"), true)["extra"]["patches"] ?? [];
    // cweagans logs "  - Applying patches for <pkg>", then "    <file> (<desc>)" right before the error of that one entry:
    // the same file can be listed twice, or for another package where it did apply, and those entries are not judged
    $failed = []; $pkg = $file = $desc = "?";
    foreach (file($log) ?: [] as $l) {
        $l = preg_replace("/\e\[[\d;]*m/", "", $l);
        if (preg_match("/^\s*- Applying patches for (\S+)/", $l, $x)) [$pkg, $file, $desc] = [$x[1], "?", "?"];
        elseif (preg_match("/^    (\S+) \((.*)\)\s*$/", $l, $x)) [$file, $desc] = [$x[1], $x[2]];
        elseif (str_contains($l, "Could not apply patch! Skipping.")) {
            $f = $file !== "?" ? $file : (preg_match("/Cannot apply patch (\S+)/", $l, $x) ? $x[1] : "?");
            $failed["$pkg $desc $f"] = [$pkg, $desc, $f];
        }
    }
    if ($failed) echo "\n!! composer patches that do not apply to the new versions:\n";
    $drop = []; $left = 0; $clean = [];
    foreach ($failed as [$pkg, $desc, $file]) {
        $upstream = false;
        $e = $all[$pkg][$desc] ?? null;   // the log has URLs masked
        $why = !is_string($e) || $mask($e) !== $mask($file) ? "not an entry of extra.patches in composer.json"
            : (!is_file($file) ? "not a local file" : (!is_dir("vendor/$pkg") ? "vendor/$pkg is missing" : ""));
        if (!$why && !isset($clean[$pkg])) {
            passthru("$composer reinstall --no-plugins --no-scripts --no-autoloader --no-interaction " . escapeshellarg($pkg) . " 2>&1", $rr);
            $j = $rr === 0 ? json_decode((string)file_get_contents("vendor/composer/installed.json")) : null;
            foreach ($j->packages ?? [] as $ip) if ($ip->name === $pkg && isset($ip->extra->patches_applied)) unset($ip->extra->patches_applied);
            $clean[$pkg] = $j && file_put_contents("vendor/composer/installed.json", json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            if ($clean[$pkg]) echo "   vendor/$pkg reinstalled as shipped (no patch applied): the next composer update patches it again\n";
        }
        if (!$why && !$clean[$pkg]) $why = "no clean copy, $composer reinstall --no-plugins $pkg failed";
        if (!$why) foreach ([1, 0, 2, 4] as $n) {  // the strip levels cweagans tries
            exec("patch -R --dry-run -f -s -F0 -p$n -d " . escapeshellarg("vendor/$pkg") . " -i " . escapeshellarg(realpath($file)) . " 2>&1", $o, $rc);
            if ($upstream = $rc === 0) break;
        }
        if ($upstream) $drop[$pkg][] = $desc; else $left++;
        echo "   $pkg: ", $mask($file), " ($desc)\n      ", $upstream
            ? "already in the new code (the whole patch applies in reverse on vendor/$pkg as shipped): delete this entry from extra.patches"
            : "does not apply" . ($why ? " (not checked against the new code: $why)" : " and is not in the new code") . ": rebase it on vendor/$pkg, or delete the entry if the bug is gone", "\n";
    }
    $lock = json_decode((string)@file_get_contents("composer.lock"), true) ?: [];
    foreach (array_diff(array_keys($all), array_column(array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []), "name")) as $p) {
        $left++;
        echo "!! $p: extra.patches has ", count((array)$all[$p]), " entry(ies) for it, but the new composer.lock does not have it (removed, replaced or provided by another package): nothing applies them. Port them to the package that ships that code now, or delete them.\n";
    }
    foreach ($all as $p => $ps) foreach ((array)$ps as $d => $f) {
        if (!is_string($f) || !is_file($f) || !is_dir("vendor/$p")) continue;
        preg_match_all("~^\+\+\+ (\S+)~m", (string)file_get_contents($f), $m);
        foreach (array_diff(array_unique($m[1]), ["/dev/null"]) as $t) {
            $seg = explode("/", $t); $hit = [];
            foreach ([0, 1, 2, 4] as $n) if (count($seg) > $n && is_file("vendor/$p/" . ($q = implode("/", array_slice($seg, $n))))) $hit[] = $q;
            // the copies cweagans leaves at the levels it tried before the one that applied are the same file: no harm
            if (count(array_unique(array_map(fn($q) => md5_file("vendor/$p/$q"), $hit))) < 2) continue;
            $left++;
            echo "!! $p: $f ($d) was applied at a wrong strip level: vendor/$p has ", implode(" and ", $hit), ". Fix the paths in the patch (or drop a file the new version ships now), then $composer reinstall $p\n";
        }
    }
    if ($dropOn === "1" && $drop) {
        foreach ($drop as $p => $descs) {
            $rest = array_diff_key((array)$all[$p], array_flip($descs));
            passthru("$composer config --no-interaction " . ($rest
                ? "--json " . escapeshellarg("extra.patches.$p") . " " . escapeshellarg(json_encode($rest, JSON_UNESCAPED_SLASHES))
                : "--unset " . escapeshellarg("extra.patches.$p")), $rc);
            // reported as removed only when composer.json now holds exactly the other entries of that package
            $ok = $rc === 0 && (json_decode((string)file_get_contents("composer.json"), true)["extra"]["patches"][$p] ?? []) == $rest;
            foreach ($ok ? $descs : [] as $d) file_put_contents(getenv("REPORT_DIR") . "/patches-dropped.txt", date("c") . " $p: $d -> " . $mask($all[$p][$d]) . "\n", FILE_APPEND);
            echo "   DROP_APPLIED_PATCHES=1: $p: ", implode(", ", $descs), $ok ? ": removed from extra.patches (the patch file stays; every entry removed so far: " . getenv("REPORT_DIR") . "/patches-dropped.txt)" : ": NOT removed (composer config failed, or composer.json still has it)", "\n";
            if (!$ok) $left++;
        }
        if (!$left) exit(2);
    }
    if (!$left && !$drop) exit(0);
    echo "   Fix composer.json, then re-run this step (it resumes).\n";
    exit(1);' "$1" "${DROP_APPLIED_PATCHES:-0}" "$COMPOSER_BIN" >&2 || rc=$?
  [[ $rc == 0 || $rc == 2 ]] && return $rc
  return 1
}

# composer >= 2.9 does not load versions with security advisories during update (policy.advisories.block,
# formerly audit.block-insecure, default true). Lists them and the narrowest way through.
advisory_hint() {  # <composer update log>
  grep -q 'affected by security advisories' "$1" || return 0
  php -r '
    [$_, $log, $cv] = $argv;
    $hits = [];
    foreach (file($log) as $l) {
        $l = preg_replace("~<href=[^>]*>|</>~", "", $l);
        if (!preg_match("/^(.*?)affected by security advisories \\(([^)]*)\\)/", $l, $m)) continue;
        preg_match_all("~([a-z0-9_.-]+/[a-z0-9_.-]+)\\[~i", $m[1], $n);
        $pkg = strtolower($n[1] ? end($n[1]) : (preg_match("~Package ([a-z0-9_.-]+/[a-z0-9_.-]+)~i", $m[1], $p) ? $p[1] : "?"));
        preg_match_all("/\"([^\"]+)\"/", $m[2], $ids);
        $hits[$pkg] = array_values(array_unique(array_merge($hits[$pkg] ?? [], $ids[1])));
    }
    if (!$hits) exit(0);
    echo "\n!! composer did not load these versions because of security advisories (composer >= 2.9 blocks them in update by default):\n";
    $all = [];
    foreach ($hits as $pkg => $ids) { echo "     $pkg: ", implode(", ", $ids), "\n"; $all = array_merge($all, $ids); }
    $all = array_values(array_unique($all));
    echo "   Best: raise the constraint (or the package that requires it) to a version with the fix.\n";
    echo "   Otherwise let only these advisories through the update block (composer audit still reports them), then re-run:\n";
    $old = $cv !== "" && version_compare($cv, "2.10.0", "<");
    $reason = "TODO: why this is acceptable for now";
    $show = fn(string $label, array $v) => print("   $label\n" . preg_replace("/^/m", "     ", json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n");
    // once config.policy.advisories is set, composer 2.10+ ignores every config.audit advisory key: a project that
    // already has some keeps using config.audit.ignore (read by 2.10+ as long as policy.advisories is absent)
    $c = json_decode((string)@file_get_contents("composer.json"), true) ?: [];
    $legacy = !isset($c["config"]["policy"]["advisories"]) && is_array($c["config"]["audit"] ?? null)
        && array_intersect_key($c["config"]["audit"], array_flip(["ignore", "ignore-severity", "block-insecure"]));
    if (!$old && !$legacy) $show("composer.json (composer 2.10+):", ["config" => ["policy" => ["advisories" => ["ignore-id" => array_fill_keys($all, ["on-audit" => false, "reason" => $reason])]]]]);
    if ($old || $legacy || $cv === "") $show($legacy ? "composer.json, merged into your existing config.audit (composer 2.9.x and 2.10+):" : "composer.json (composer 2.9.x):", ["config" => ["audit" => ["ignore" => array_fill_keys($all, ["apply" => "block", "reason" => $reason])]]]);
    if ($legacy) echo "   Not config.policy.advisories: once that is set, composer 2.10+ ignores every config.audit advisory key\n   (ignore, ignore-severity, block-insecure) your composer.json already has. Move them all together or none.\n";
    echo "   For one run only, without editing composer.json: COMPOSER_FLAGS=", $old ? "--no-security-blocking" : ($cv === "" ? "--no-blocking (2.9.x: --no-security-blocking)" : "--no-blocking"), " (turns off ALL blocking for that run).\n";
    echo "   Docs: https://getcomposer.org/doc/06-config.md#policy\n";
  ' "$1" "$COMPOSER_VERSION" >&2
}

# Project packages (not in the target magento2 git-root composer.json) whose locked MAJOR version changed:
# `update -W` moves loose constraints (*, @stable, >=) to new majors, an unrelated change inside an upgrade.
report_major_jumps() {  # <target> <pre-update composer.lock>
  local out="$REPORT_DIR/composer-major-$1.txt"
  [[ -f $2 ]] || { echo "(no pre-update composer.lock saved: major-version check skipped)"; return 0; }
  php -r '
    [$_, $old, $root] = $argv;
    $c = json_decode(file_get_contents("composer.json"), true);
    $r = is_file($root) ? json_decode(file_get_contents($root), true) : [];
    $ver = function (string $f): array {
        $l = json_decode(file_get_contents($f), true); $v = [];
        foreach (array_merge($l["packages"] ?? [], $l["packages-dev"] ?? []) as $p) $v[$p["name"]] = $p["version"];
        // a name the lock has only through provide/replace (a library provided by a fork) counts at the version provided
        foreach (array_merge($l["packages"] ?? [], $l["packages-dev"] ?? []) as $p) foreach (($p["provide"] ?? []) + ($p["replace"] ?? []) as $n => $pv) if (preg_match("/^v?\d+(\.\d+)+$/", (string)$pv)) $v[$n] ??= (string)$pv;
        return $v;
    };
    $a = $ver($old); $b = $ver("composer.lock");
    // 0.0.z: every z is a major of its own (composer reads ^0.0.5 as >=0.0.5 <0.0.6)
    $major = fn(string $v): string => preg_match("/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?/", $v, $m) ? ($m[1] === "0" ? "0." . ($m[2] ?? "0") . (($m[2] ?? "0") === "0" ? "." . ($m[3] ?? "0") : "") : $m[1]) : $v;
    foreach (["require", "require-dev"] as $s) foreach ($c[$s] ?? [] as $p => $want) {
        if (!str_contains($p, "/") || str_starts_with($p, "magento/") || isset($r["require"][$p]) || isset($r["require-dev"][$p])) continue;
        if (isset($a[$p], $b[$p]) && $major($a[$p]) !== $major($b[$p])) echo "  [$s] $p: {$a[$p]} -> {$b[$p]}  (constraint \"$want\")\n";
    }
  ' "$2" "$(root_json "$1")" > "$out"
  if [[ -s $out ]]; then
    printf '\n\033[1;33m!! WARN: project packages moved to a new MAJOR version in this update (not required by Magento %s):\033[0m\n' "$1"
    cat "$out"
    [[ -f "$(root_json "$1")" ]] || echo "   (the kit has no data/magento2-root-$1.json: this list also names packages that Magento $1 itself moved)"
    echo "   Pin each one to its old major in composer.json (e.g. \"^1.2\") and re-run this step, or read their changelogs. List: $out"
    echo "   A removed class in one of them stops setup:di:compile at the first use; a loose constraint (\"*\") is how they got here."
  fi
}

restore_hint() {
  [[ -f vendor_orig/.kit-base-composer.json ]] || return 0
  echo "  Re-running this step resumes (composer-sync is not applied twice). To start over instead:" >&2
  echo "    cp vendor_orig/.kit-base-composer.json composer.json && cp vendor_orig/.kit-base-composer.lock composer.lock && $COMPOSER_BIN install" >&2
}

composer_update() {  # <target tag> [again = second pass after DROP_APPLIED_PATCHES]
  local target="$1" meta log rc
  meta="$(meta_name)"; log="$REPORT_DIR/composer-update-$target.log"
  say "composer: is $meta $target available with your credentials?"
  composer_can_see "$meta" "$target"
  say "composer update (-W) for $target"
  # cweagans/composer-patches 1.x skips a patch that no longer applies. Left to skip on purpose: one run then names
  # every such patch, and patch_hint fails the step. (composer.json "composer-exit-on-patch-failure" still stops at the first.)
  export COMPOSER_EXIT_ON_PATCH_FAILURE=0
  # ext-* are ignored only for lock resolution on this machine; the build's composer install checks the real image.
  # cweagans prints every patch URL as it is: user:pw@ and the query (?private_token=) are masked before the log
  if $COMPOSER_BIN update -W --no-interaction --ignore-platform-req='ext-*' ${COMPOSER_FLAGS:-} 2>&1 \
    | sed -u -E 's~(://)[^/?#[:space:]]*@~\1***@~g; s~(://[^[:space:]?]*)[?][^[:space:]]*~\1?***~g' | tee "$log"; then rc=0; else rc=${PIPESTATUS[0]}; fi
  if [[ $rc != 0 ]]; then advisory_hint "$log"; fi
  # a resumed run finds the lock of the earlier attempt: the resolver's own message decides first
  if grep -q 'could not be resolved to an installable set' "$log" || ! php -r '$l=json_decode(file_get_contents("composer.lock"),true); foreach($l["packages"] as $p) if($p["name"]===$argv[2]) exit($p["version"]===$argv[1]?0:1); exit(1);' "$target" "$meta"; then
    $COMPOSER_BIN why-not "$meta" "$target" 2>&1 | tee "$REPORT_DIR/composer-why-not-$target.log" || true
    echo "Fix the blockers above (usually project packages or extensions pinning old laminas/monolog/symfony):" >&2
    echo "  bump them in composer.json, or add them to $KIT/data/overrides-$target.json, then re-run this step." >&2
    echo "  Tip: $COMPOSER_BIN why-not php <target-php e.g. 8.5.0> lists packages capping PHP" >&2
    restore_hint
    exit 1
  fi
  local prc=0; patch_hint "$log" || prc=$?
  if [[ $prc == 2 && ${2:-} != again ]]; then
    say "composer update again: the patches that are already in the new code are out of extra.patches"
    composer_update "$target" again; return
  fi
  [[ $prc == 0 ]] || { restore_hint; exit 1; }
  if [[ $rc != 0 ]]; then
    echo "composer update failed (exit $rc) after writing composer.lock: a download, plugin or patch step broke, so vendor/ is incomplete." >&2
    echo "  See $log, fix the cause, then re-run this step." >&2
    restore_hint
    exit 1
  fi
  report_major_jumps "$target" vendor_orig/.kit-base-composer.lock
}

# A failure that must not stop the remaining reports: recorded, and finish_step exits non-zero at the end.
STEP_FAILED=""
step_fail() { echo "!! $*" >&2; STEP_FAILED="$STEP_FAILED  - $*"$'\n'; }
finish_step() {
  [[ -z $STEP_FAILED ]] && return 0
  printf '\n\033[1;31m== step finished with errors:\033[0m\n%s' "$STEP_FAILED" >&2
  exit 1
}

# Rector with its full output in a log; a failure is reported and fails the step at the end instead of being hidden
run_rector() {  # <stage> <log file name> <paths...>
  local stage="$1" log="$REPORT_DIR/$2" rc try
  shift 2
  for try in 1 2; do
    if KIT_RECTOR_STAGE="$stage" "$TOOLS_DIR/rector/vendor/bin/rector" process "$@" --config "$KIT/tools/rector.php" --no-progress-bar > "$log" 2>&1; then rc=0; else rc=$?; fi
    # "Could not process <file>": Rector's analyzer read a file while Rector itself was rewriting it (seen as
    # "Failed to scan trailing parameter comment", different file each time). What the first run changed is on disk
    # and stays; a second run reads files that no longer move. An error of the code itself fails twice.
    [[ $rc != 0 && $try == 1 ]] && grep -q 'Could not process' "$log" || break
    cp "$log" "$log.first"
    echo "rector ($stage): $(grep -c 'Could not process' "$log") file(s) could not be processed while files were being rewritten; running it once more (first run: $log.first)"
  done
  tail -3 "$log"
  [[ $rc == 0 ]] || step_fail "rector ($stage) exited $rc and its changes may be partial: see $log"
}

run_uph_hint() {
  if [[ -d "$TOOLS_DIR/uph" ]]; then
    say "upgrade-patch-helper"
    diff -urN -x '.kit-*' vendor_orig/ vendor/ > "$REPORT_DIR/vendor-$1.patch" || true
    echo "vendor diff: $REPORT_DIR/vendor-$1.patch"
    echo "run on an instance with DB (theme resolution):  cp $REPORT_DIR/vendor-$1.patch vendor.patch && php $TOOLS_DIR/uph/bin/patch-helper.php analyse $MAGENTO_ROOT --sort-by-type"
  else
    echo "(optional) bin/tools.sh uph  -> installs convenient/upgrade-patch-helper to check preferences/plugins/template overrides against changed core files"
  fi
}
