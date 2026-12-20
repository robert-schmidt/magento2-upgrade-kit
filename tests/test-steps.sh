#!/usr/bin/env bash
# Regression checks for steps/*.sh, steps/_lib.sh, kit.env and bin/tools.sh.
# No network, no docker: composer, rector, phpcs and the lint PHP binaries are stubs (PATH / TOOLS_DIR / PHP_BIN_xx);
# the kit's own PHP scripts run with the php on PATH.
#   bash tests/test-steps.sh     exit 0 = all passed
set -uo pipefail
KIT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/kit-steps.XXXXXX")"
trap 'rm -rf "$T"' EXIT
FAILS=0
ok() { echo "ok   $1"; }
bad() { echo "FAIL $1"; if [[ -n ${2:-} ]]; then printf '%s\n' "$2" | tail -25 | sed 's/^/     /'; fi; FAILS=$((FAILS + 1)); }
expect() { if [[ $2 == 1 ]]; then ok "$1"; else bad "$1" "${3:-}"; fi; }   # <name> <1|0> [output]
yes_if() { "$@" && echo 1 || echo 0; }

# --- syntax
for f in "$KIT"/steps/*.sh "$KIT"/bin/*.sh "$KIT/kit.env"; do
  if out="$(bash -n "$f" 2>&1)"; then ok "bash -n ${f#"$KIT"/}"; else bad "bash -n ${f#"$KIT"/}" "$out"; fi
done

# --- F21: environment wins over KIT_ENV_FILE, also for per-call overrides in sub-scripts
cat > "$T/env-file" <<'EOF'
CUSTOM_PATHS="from file"
MAGENTO_ROOT=/from/file
export M249_VERSION=9.9.9
EOF
CLEAN=(env -i PATH="$PATH" HOME="${HOME:-$T}")
out="$("${CLEAN[@]}" CUSTOM_PATHS="from env" KIT_ENV_FILE="$T/env-file" bash -c 'set -eu; source "$0/kit.env"; echo "$CUSTOM_PATHS|$MAGENTO_ROOT|$M249_VERSION|$M248_VERSION"' "$KIT" 2>&1)"
expect "kit.env: caller's variable wins, the file fills in the rest" "$(yes_if [ "$out" == "from env|/from/file|9.9.9|2.4.8-p5" ])" "$out"
out="$("${CLEAN[@]}" KIT_ENV_FILE="$T/env-file" bash -c 'set -eu; source "$0/kit.env"; export CUSTOM_PATHS; echo "$CUSTOM_PATHS"
  CUSTOM_PATHS="per call" bash -c "set -eu; source \"\$0/kit.env\"; echo \"\$CUSTOM_PATHS\"" "$0"' "$KIT" 2>&1)"
expect "kit.env: per-call override in a sub-script is not clobbered by the file" "$(yes_if [ "$out" == $'from file\nper call' ])" "$out"

# --- fixture Magento root + stubs
ROOT="$T/root"; STUBS="$T/stubs"; LOG="$T/stub.log"
mkdir -p "$ROOT/app/code/Acme/Shop" "$ROOT/vendor/magento/framework" "$ROOT/vendor/composer" "$STUBS" \
  "$T/tools/rector/vendor/bin" "$T/tools/phpcompat/vendor/bin"
printf '<?php\nnamespace Acme\\Shop;\n\nclass Foo\n{\n}\n' > "$ROOT/app/code/Acme/Shop/Foo.php"
root_json() { printf '{\n    "name": "acme/shop",\n    "require": {\n        "magento/product-community-edition": "%s",\n        "acme/loose": "*"\n    }\n}\n' "$1" > "$ROOT/composer.json"; }
lock() { printf '{"packages": [{"name": "magento/product-community-edition", "version": "%s"}, {"name": "acme/loose", "version": "%s"}], "packages-dev": []}\n' "$2" "$3" > "$1"; }
installed() { printf '{"packages": [{"name": "magento/product-community-edition", "version": "%s"}]}\n' "$1" > "$ROOT/vendor/composer/installed.json"; }

cat > "$STUBS/composer" <<'EOF'
#!/usr/bin/env bash
echo "composer $*" >> "$STUB_LOG"
case "${1:-}" in
  --version) echo "Composer version ${STUB_VERSION:-2.11.4} 2026-12-09 12:00:00" ;;
  show)
    case ${STUB_SHOW:-ok} in
      ok) echo "name     : $4" ;;
      deadrepo) printf '%s\n' "Failed to execute git clone --mirror -- 'https://git.example.com/acme/gone.git'" \
                  "remote: Repository not found." "fatal: repository 'https://git.example.com/acme/gone.git/' not found"; exit 1 ;;
      *) echo "Package \"$4\" not found."; exit 1 ;;
    esac ;;
  update)
    echo "update env COMPOSER_EXIT_ON_PATCH_FAILURE=${COMPOSER_EXIT_ON_PATCH_FAILURE:-}" >> "$STUB_LOG"
    if [[ -n ${STUB_UPDATE_OUT:-} ]]; then cat "$STUB_UPDATE_OUT"; else echo "Lock file operations: 0 installs"; fi
    if [[ -n ${STUB_NEW_LOCK:-} ]]; then cp "$STUB_NEW_LOCK" composer.lock; fi
    exit "${STUB_UPDATE_RC:-0}" ;;
  why-not) echo "why-not stub output" ;;
  config) if [[ -n ${STUB_CONFIG_CLEARS:-} ]]; then : > "$STUB_CONFIG_CLEARS"; fi ;;
esac
exit 0
EOF
cat > "$T/tools/rector/vendor/bin/rector" <<'EOF'
#!/usr/bin/env bash
[[ ${1:-} == --version ]] && { echo "Rector stub"; exit 0; }
echo "rector $*" >> "$STUB_LOG"
[[ ${STUB_RECTOR_RC:-0} == 0 ]] || echo "[ERROR] rector stub failure"
exit "${STUB_RECTOR_RC:-0}"
EOF
printf '#!/usr/bin/env bash\n[[ ${1:-} == --version ]] && echo "PHP_CodeSniffer stub"\nexit 0\n' > "$T/tools/phpcompat/vendor/bin/phpcs"
# lint "php" for bin/lint.sh: passes its version check, reports one deprecation per file when its version is in STUB_LINT_DIRTY
for v in 8.3 8.4 8.5; do
  cat > "$STUBS/lint-$v" <<'EOF'
#!/usr/bin/env bash
[[ ${1:-} == -r ]] && exit 0
v="${0##*-}"; for a; do f="$a"; done
case " ${STUB_LINT_DIRTY:-} " in *" $v "*) echo "Deprecated: stub deprecation in $f on line 1" ;; esac
exit 0
EOF
done
chmod +x "$STUBS"/* "$T/tools/rector/vendor/bin/rector" "$T/tools/phpcompat/vendor/bin/phpcs"

# lib <snippet> [VAR=value ...]: run a snippet with steps/_lib.sh loaded in the fixture root (stdout+stderr)
lib() {
  local s="$1"; shift
  env MAGENTO_ROOT="$ROOT" REPORT_DIR="$T/reports" TOOLS_DIR="$T/tools" PATH="$STUBS:$PATH" STUB_LOG="$LOG" CUSTOM_PATHS=app/code "$@" \
    bash -c 'source "$0/steps/_lib.sh"; eval "$1"' "$KIT" "$s" 2>&1
}

# --- F22: composer version gate
root_json 2.4.7-p10
out="$(lib need_composer STUB_VERSION=2.8.6)"; rc=$?
expect "F22 composer 2.8.6 is refused" "$([[ $rc != 0 && $out == *"too old"* ]] && echo 1 || echo 0)" "$out"
for v in 2.9.3 2.11.4; do
  out="$(lib 'need_composer; echo "have $COMPOSER_VERSION"' STUB_VERSION=$v)"; rc=$?
  expect "F22 composer $v is accepted" "$([[ $rc == 0 && $out == *"have $v"* ]] && echo 1 || echo 0)" "$out"
done

# --- F10: version gates and resume
root_json 2.4.7-p10
out="$(lib 'step_prepare 2.4.7 2.4.8-p5; echo "R=$RESUME B=$BASE"')"
expect "step 20 gate accepts 2.4.7-p10" "$([[ $out == *"R=0 B=2.4.7-p10"* ]] && echo 1 || echo 0)" "$out"
root_json 2.4.6-p3
out="$(lib 'step_prepare 2.4.7 2.4.8-p5; echo reached')"; rc=$?
expect "step 20 gate refuses 2.4.6-p3" "$([[ $rc != 0 && $out != *reached* ]] && echo 1 || echo 0)" "$out"
root_json 2.4.8-p5
out="$(lib 'step_prepare 2.4.8 2.4.9; echo "R=$RESUME B=$BASE"')"
expect "step 30 gate accepts 2.4.8-p5" "$([[ $out == *"R=0 B=2.4.8-p5"* ]] && echo 1 || echo 0)" "$out"
out="$(lib 'step_prepare 2.4.7 2.4.8-p5; echo reached')"; rc=$?
expect "composer.json already at the target without a snapshot: refused" "$([[ $rc != 0 && $out == *"nothing to resume"* ]] && echo 1 || echo 0)" "$out"
mkdir -p "$ROOT/vendor_orig" && echo 2.4.7-p10 > "$ROOT/vendor_orig/.kit-base"
out="$(lib 'step_prepare 2.4.7 2.4.8-p5; echo "R=$RESUME B=$BASE"')"
expect "composer.json at the target + snapshot of a 2.4.7 base: resume" "$([[ $out == *"R=1 B=2.4.7-p10"* ]] && echo 1 || echo 0)" "$out"
rm -rf "$ROOT/vendor_orig"

# --- F10: the vendor snapshot is taken once per base, never from an updated vendor
root_json 2.4.7-p10; installed 2.4.7-p10; lock "$ROOT/composer.lock" 2.4.7-p10 1.4.0
out="$(lib 'snapshot_vendor 2.4.7-p10')"; rc=$?
expect "first snapshot: vendor_orig + base marker + base composer files" \
  "$([[ $rc == 0 && $(cat "$ROOT/vendor_orig/.kit-base" 2>/dev/null) == 2.4.7-p10 && -d $ROOT/vendor_orig/magento/framework && -f $ROOT/vendor_orig/.kit-base-composer.lock && -f $ROOT/vendor_orig/.kit-base-composer.json ]] && echo 1 || echo 0)" "$out"
if grep -q -e '--snapshot' "$KIT/bin/core-forks.php"; then
  expect "core-forks --snapshot taken before the update (vendor_orig/.kit-forks-pre)" "$([[ -f $ROOT/vendor_orig/.kit-forks-pre/manifest.json ]] && echo 1 || echo 0)" "$out"
fi
installed 2.4.8-p5; touch "$ROOT/vendor/updated-marker"
out="$(lib 'snapshot_vendor 2.4.7-p10')"; rc=$?
expect "re-run after the update: vendor_orig kept, not replaced by the new vendor" "$([[ $rc == 0 && $out == *kept* && ! -e $ROOT/vendor_orig/updated-marker ]] && echo 1 || echo 0)" "$out"
rm -rf "$ROOT/vendor_orig"
out="$(lib 'snapshot_vendor 2.4.7-p10')"; rc=$?
expect "no snapshot and vendor/ already updated: refused" "$([[ $rc != 0 && ! -e $ROOT/vendor_orig ]] && echo 1 || echo 0)" "$out"
installed 2.4.7-p10; rm -f "$ROOT/vendor/updated-marker"
lib 'snapshot_vendor 2.4.7-p10' >/dev/null

# --- F6/F9 + preflights: composer_update
root_json 2.4.8-p5                                   # as composer-sync leaves it
lock "$ROOT/composer.lock" 2.4.7-p10 1.4.0
lock "$T/lock-new.json" 2.4.8-p5 2.0.1
: > "$LOG"
out="$(lib 'composer_update 2.4.8-p5; echo reached' STUB_NEW_LOCK="$T/lock-new.json")"; rc=$?
expect "update ok: step continues" "$([[ $rc == 0 && $out == *reached* ]] && echo 1 || echo 0)" "$out"
expect "F9 major jump of a loose project package is a WARN (not an abort)" \
  "$([[ $out == *"new MAJOR version"* && $out == *"acme/loose: 1.4.0 -> 2.0.1"* && -s $T/reports/composer-major-2.4.8-p5.txt ]] && echo 1 || echo 0)" "$out"
expect "show preflight runs before update" \
  "$([[ $(grep -n '^composer show -a' "$LOG" | cut -d: -f1) -lt $(grep -n '^composer update' "$LOG" | cut -d: -f1) ]] && echo 1 || echo 0)" "$(cat "$LOG")"

lock "$ROOT/composer.lock" 2.4.7-p10 1.4.0
echo '   Could not apply patch! Skipping. The error was: Cannot apply patch patches/gone.patch' > "$T/patch-out.txt"
out="$(lib 'composer_update 2.4.8-p5; echo reached' STUB_NEW_LOCK="$T/lock-new.json" STUB_UPDATE_OUT="$T/patch-out.txt")"; rc=$?
expect "a patch that composer skipped (exit 0) stops the step and is named" "$([[ $rc != 0 && $out != *reached* && $out == *"patches/gone.patch"* ]] && echo 1 || echo 0)" "$out"

# DROP_APPLIED_PATCHES=1: a failing patch that is already in the new code leaves extra.patches and the update runs again
mkdir -p "$ROOT/patches" "$ROOT/vendor/acme/pkg"; echo new > "$ROOT/vendor/acme/pkg/a.txt"
printf -- '--- a/a.txt\n+++ b/a.txt\n@@ -1 +1 @@\n-old\n+new\n' > "$ROOT/patches/in.patch"
printf '{"name": "acme/shop", "require": {"magento/product-community-edition": "2.4.8-p5"}, "extra": {"patches": {"acme/pkg": {"fix": "patches/in.patch"}}}}\n' > "$ROOT/composer.json"
for drop in 0 1; do
  lock "$ROOT/composer.lock" 2.4.7-p10 1.4.0; : > "$LOG"
  echo '   Could not apply patch! Skipping. The error was: Cannot apply patch patches/in.patch' > "$T/patch-out.txt"
  out="$(lib 'composer_update 2.4.8-p5; echo reached' STUB_NEW_LOCK="$T/lock-new.json" STUB_UPDATE_OUT="$T/patch-out.txt" STUB_CONFIG_CLEARS="$T/patch-out.txt" DROP_APPLIED_PATCHES=$drop)"; rc=$?
  if [[ $drop == 0 ]]; then
    expect "a patch already in the new code: named with that verdict, step stops, composer.json untouched" \
      "$([[ $rc != 0 && $out == *"already in the new code"* && $out != *reached* ]] && ! grep -q '^composer config' "$LOG" && echo 1 || echo 0)" "$out"
  else
    expect "DROP_APPLIED_PATCHES=1: its entry is removed with composer config and the update runs a second time" \
      "$([[ $rc == 0 && $out == *reached* && $(grep -c '^composer update' "$LOG") == 2 ]] && grep -q '^composer config --no-interaction --unset extra.patches.acme/pkg' "$LOG" && echo 1 || echo 0)" "$out
$(cat "$LOG")"
  fi
done
root_json 2.4.8-p5

lock "$ROOT/composer.lock" 2.4.7-p10 1.4.0
out="$(lib 'composer_update 2.4.8-p5; echo reached' STUB_NEW_LOCK="$T/lock-new.json" STUB_UPDATE_RC=2)"; rc=$?
expect "F6 composer exit 2 after writing the lock stops the step" "$([[ $rc != 0 && $out != *reached* && $out == *"failed (exit 2)"* ]] && echo 1 || echo 0)" "$out"

lock "$ROOT/composer.lock" 2.4.7-p10 1.4.0; : > "$LOG"
out="$(lib 'composer_update 2.4.8-p5; echo reached' STUB_UPDATE_RC=2)"; rc=$?
expect "F6 resolver failure: why-not + resume/restore hint, step stops" \
  "$([[ $rc != 0 && $out != *reached* && $out == *"why-not stub output"* && $out == *"kit-base-composer.json"* ]] && echo 1 || echo 0)" "$out"

: > "$LOG"
out="$(lib 'composer_update 2.4.8-p5; echo reached' STUB_SHOW=missing)"; rc=$?
expect "preflight: target metapackage not visible -> one clear message, no update" \
  "$([[ $rc != 0 && $out == *"not available from your composer repositories"* ]] && ! grep -q '^composer update' "$LOG" && echo 1 || echo 0)" "$out"
: > "$LOG"
out="$(lib 'composer_update 2.4.8-p5; echo reached' STUB_SHOW=deadrepo)"; rc=$?
expect "preflight: git 'repository not found' of a dead VCS repo is a repository error, not a missing entitlement" \
  "$([[ $rc != 0 && $out == *"repository error): see "*"composer-show-2.4.8-p5.log"* && $out != *"not available from"* && $out != *entitlement* ]] && ! grep -q '^composer update' "$LOG" && echo 1 || echo 0)" "$out"

cat > "$T/advisories.log" <<'EOF'
Your requirements could not be resolved to an installable set of packages.

  Problem 1
    - Root composer.json requires web-token/jwt-framework ^3.4, found web-token/jwt-framework[3.4.0, ..., 3.4.8] but these were not loaded, because they are affected by security advisories ("PKSA-nw7t-jkd4-nbqj", "PKSA-v91r-5yvq-6fb3"). Go to https://packagist.org/security-advisories/ to find advisory details. To ignore the advisories, add their IDs to the "policy.advisories.ignore-id" config or add the package to "policy.advisories.ignore". To turn the feature off entirely, you can set "policy.advisories.block" to false.
  Problem 2
    - firebase/php-jwt[v6.0.0, ..., v6.11.1] match the requirements and are not excluded by the conflicts above, but were not loaded, because they are affected by security advisories ("CVE-2025-45769"). To turn the feature off entirely, you can set "policy.advisories.block" to false.
EOF
out="$(lib 'need_composer; composer_update 2.4.8-p5' STUB_UPDATE_OUT="$T/advisories.log" STUB_UPDATE_RC=2)"
expect "advisory block (composer 2.11): packages, IDs and the policy.advisories.ignore-id snippet" \
  "$([[ $out == *"web-token/jwt-framework: PKSA-nw7t-jkd4-nbqj, PKSA-v91r-5yvq-6fb3"* && $out == *"firebase/php-jwt: CVE-2025-45769"* && $out == *'"ignore-id"'* && $out == *'"on-audit": false'* && $out == *"COMPOSER_FLAGS=--no-blocking "* && $out != *'"apply"'* ]] && echo 1 || echo 0)" "$out"
out="$(lib 'need_composer; composer_update 2.4.8-p5' STUB_UPDATE_OUT="$T/advisories.log" STUB_UPDATE_RC=2 STUB_VERSION=2.9.5)"
expect "advisory block (composer 2.9.x): audit.ignore with apply=block, --no-security-blocking" \
  "$([[ $out == *'"apply": "block"'* && $out == *"--no-security-blocking"* && $out != *'"ignore-id"'* ]] && echo 1 || echo 0)" "$out"
# a project with config.audit.ignore: config.policy.advisories would switch those ignores off (composer 2.10+)
cp "$ROOT/composer.json" "$T/composer.json.keep"
printf '{\n    "require": {"magento/product-community-edition": "2.4.8-p5"},\n    "config": {"audit": {"ignore": {"CVE-2024-0001": "accepted"}}}\n}\n' > "$ROOT/composer.json"
out="$(lib 'need_composer; composer_update 2.4.8-p5' STUB_UPDATE_OUT="$T/advisories.log" STUB_UPDATE_RC=2)"
expect "advisory block (composer 2.11, existing config.audit.ignore): audit.ignore snippet, no policy.advisories" \
  "$([[ $out == *'"apply": "block"'* && $out == *"existing config.audit"* && $out == *"ignores every config.audit advisory key"* && $out != *'"ignore-id"'* ]] && echo 1 || echo 0)" "$out"
cp "$T/composer.json.keep" "$ROOT/composer.json"

# --- F19: step 00 runs to the end when the composer dry run has nothing to grep for
root_json 2.4.7-p10; lock "$ROOT/composer.lock" 2.4.7-p10 1.4.0
out="$(env MAGENTO_ROOT="$ROOT" REPO_ROOT="$ROOT" REPORT_DIR="$T/reports00" TOOLS_DIR="$T/tools" PATH="$STUBS:$PATH" STUB_LOG="$LOG" \
  CUSTOM_PATHS=app/code PHP_BIN_84="$STUBS/lint-8.4" PHP_BIN_85="$STUBS/lint-8.5" bash "$KIT/steps/00-report.sh" 2>&1)"; rc=$?
expect "F19 00-report.sh completes (no grep match, no PHPCompatibility report)" "$([[ $rc == 0 && $out == *"infra changes"* && $out == *"Reports in"* ]] && echo 1 || echo 0)" "$out"

# --- F20: step 10 fails (after writing every report) on a Rector error or a non-empty 8.3 lint
run10() {
  env MAGENTO_ROOT="$ROOT" REPORT_DIR="$T/reports10" TOOLS_DIR="$T/tools" PATH="$STUBS:$PATH" STUB_LOG="$LOG" CUSTOM_PATHS=app/code \
    PHP_BIN_83="$STUBS/lint-8.3" PHP_BIN_85="$STUBS/lint-8.5" "$@" bash "$KIT/steps/10-php-safe-fixes.sh" 2>&1
}
out="$(run10)"; rc=$?
expect "F20 step 10 clean run exits 0" "$(yes_if [ $rc == 0 ])" "$out"
out="$(run10 STUB_LINT_DIRTY=8.3)"; rc=$?
expect "F20 step 10 exits non-zero when 10-lint-8.3-after.txt is not empty" \
  "$([[ $rc != 0 && -s $T/reports10/10-lint-8.3-after.txt && $out == *"would break on PHP 8.3"* && $out == *"Review:"* ]] && echo 1 || echo 0)" "$out"
out="$(run10 STUB_RECTOR_RC=1)"; rc=$?
expect "F20 step 10: Rector failure is logged, later reports still written, exit non-zero" \
  "$([[ $rc != 0 && $out == *"rector (safe) exited 1"* ]] && grep -q 'rector stub failure' "$T/reports10/10-rector.log" && [[ -f $T/reports10/10-lint-8.3-after.txt ]] && echo 1 || echo 0)" "$out"

# --- F22: tools.sh installs with COMPOSER_BIN
: > "$LOG"
env TOOLS_DIR="$T/tools-empty" COMPOSER_BIN="$STUBS/composer" STUB_LOG="$LOG" bash "$KIT/bin/tools.sh" >/dev/null 2>&1
expect "tools.sh uses COMPOSER_BIN" "$(yes_if grep -q 'require rector/rector' "$LOG")" "$(cat "$LOG")"

# --- opt-in actions: DELETE_ORPHANS (steps 20/30) and UPGRADE_COMMAND (step 10)
mkdir -p "$T/forks" "$ROOT/setup/src/Old"
printf '<?php\n' > "$ROOT/setup/src/Old/Left.php"; printf '<?php\n' > "$ROOT/setup/src/Old/Mine.php"
printf 'setup/src/Old/Left.php\n' > "$T/forks/orphans.txt"; printf 'setup/src/Old/Left.php\nsetup/src/Old/Mine.php\n' > "$T/forks/unshipped-php.txt"
out="$(lib "delete_orphans '$T/forks'")"
expect "DELETE_ORPHANS unset: nothing deleted" "$([[ -z $out && -f $ROOT/setup/src/Old/Left.php ]] && echo 1 || echo 0)" "$out"
out="$(lib "delete_orphans '$T/forks'" DELETE_ORPHANS=1)"
expect "DELETE_ORPHANS=1: the listed file is deleted, the lint list no longer names it, other files stay" \
  "$([[ $out == *"1 leftover core file(s) deleted"* && ! -e $ROOT/setup/src/Old/Left.php && -f $ROOT/setup/src/Old/Mine.php && $(cat "$T/forks/unshipped-php.txt") == setup/src/Old/Mine.php ]] && echo 1 || echo 0)" "$out"
expect "step 10 installs the command only when UPGRADE_COMMAND is set" \
  "$(yes_if grep -q 'if \[\[ -n "${UPGRADE_COMMAND:-}" \]\]; then' "$KIT/steps/10-php-safe-fixes.sh")"

echo
if [[ $FAILS == 0 ]]; then echo "all step checks passed"; else echo "$FAILS check(s) failed"; exit 1; fi
