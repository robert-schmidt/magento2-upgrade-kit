#!/usr/bin/env bash
# STEP 30 - 2.4.8-pN -> 2.4.9, PHP 8.4 -> 8.5. Same shape as step 20.
# Precondition: step 20 deployed and stable; `composer install` done; clean git tree.
# Re-runnable: after a failed composer update, fix composer.json and run it again (see step_prepare in _lib.sh).
source "$(dirname "$0")/_lib.sh"
step_prepare 2.4.8 "$M249_VERSION"
P=$(paths)
"$KIT/bin/tools.sh" >/dev/null

snapshot_vendor "$BASE"

say "composer.json -> $M249_VERSION / PHP ~8.5.0"
if [[ $RESUME == 1 ]]; then
  echo "composer.json already requires $M249_VERSION: composer-sync skipped (its output from the first run: $REPORT_DIR/30-composer-sync.txt)"
else
  php "$KIT/bin/composer-sync.php" composer.json "$M249_VERSION" "~8.5.0" | tee "$REPORT_DIR/30-composer-sync.txt"
fi
composer_update "$M249_VERSION"

say "app/etc/config.php"
php "$KIT/bin/config-php.php" .

say "infra: PHP 8.5 + 2.4.9 (opcache pkg, PDO attr ints in env.php, cache backend alias)"
php "$KIT/bin/infra.php" "$REPO_ROOT" 8.5 2.4.9 | tee "$REPORT_DIR/30-infra.txt" | tail -3

say "code: Rector php85 set + 2.4.9 autofixes"
run_rector php85 30-rector.log $P
php "$KIT/bin/scan.php" --fix "$KIT/rules/m249.php" $P > "$REPORT_DIR/30-scan-m249.txt" || true
php "$KIT/bin/scan.php" --fix "$KIT/rules/php.php" $P > "$REPORT_DIR/30-scan-php.txt" || true
sed -n '/==== summary/,$p' "$REPORT_DIR/30-scan-m249.txt"

say "core forks + customized core files vs new vendor"
core_forks "$REPORT_DIR/30-forks"
delete_orphans "$REPORT_DIR/30-forks"

say "di.xml preferences/plugins on core classes vs new vendor"
CUSTOM_PATHS="$P" php "$KIT/bin/preferences.php" . "$REPORT_DIR/30-preferences" || true

say "classes your code uses that the new vendor no longer has"
CUSTOM_PATHS="$P" DROP_DEAD_PLUGINS="${DROP_DEAD_PLUGINS:-0}" php "$KIT/bin/missing-classes.php" . "$REPORT_DIR/30-missing-classes.txt" \
  || step_fail "missing-classes.php exited $?: see the lines above it (FAILED = a plugin it could not drop, nothing changed for it)"

say "lint on PHP 8.5 (custom code + project-only vendor packages)"
# plus the PHP files in core directories (setup/src, ...) that no package ships: yours, or leftovers of older versions
CUSTOM_PATHS="$P $(project_vendor_dirs) $(tr '\n' ' ' < "$REPORT_DIR/30-forks/unshipped-php.txt" 2>/dev/null || true)" "$KIT/bin/lint.sh" 8.5 "$REPORT_DIR/30-lint-8.5.txt"
php "$KIT/bin/lint-fix.php" "$REPORT_DIR/30-lint-8.5.txt" "$MAGENTO_ROOT" || step_fail "lint-fix.php left signatures for you (its manual:/missing: lines above): setup:di:compile stops at each"

run_uph_hint 249

cat <<EOF

NEXT (manual):
 1. Review git diff + $REPORT_DIR/30-*.txt. Laminas/Zend_Cache/oauth hits are fatal once vendor no longer ships them:
      grep the new vendor:  ls vendor/laminas ; ls vendor/magento/zend-cache 2>/dev/null
    30-missing-classes.txt lists every class your code uses that the new vendor no longer has (the compile stops at each).
 2. PHP 8.5 container: php $KIT/bin/cache-drop.php . && rm -rf generated/code generated/metadata   (the cache holds the old
    version's DI configuration), then bin/magento setup:di:compile && bin/magento setup:upgrade --keep-generated
 3. Before deploy: every WARN about a 2.4.9 cache backend in $REPORT_DIR/30-infra.txt needs a decision (a class-name
    backend silently becomes a per-container file cache on 2.4.9 GA, magento/magento2#41213). After deploy, on every
    instance: the cache is really in Redis (keys appear there, no files appearing under var/cache/symfony or var/cache/mage--*),
    DB SSL works (env.php driver_options), admin tax rate / design config / PDF print pages (known 8.5 null-offset bugs).
EOF
finish_step
