#!/usr/bin/env bash
# STEP 20 - 2.4.7-p10 -> 2.4.8-pN, PHP 8.3 -> 8.4. The MySQL 8.0 -> 8.4 move is its own change (README), not this step.
# Precondition: step 10 released; `composer install` done on the current lock; clean git tree.
# Changes composer.json/lock, config.php, custom code (safe autofixes), Dockerfile/.docker. Commit after review.
# Re-runnable: after a failed composer update, fix composer.json and run it again (see step_prepare in _lib.sh).
source "$(dirname "$0")/_lib.sh"
step_prepare 2.4.7 "$M248_VERSION"
P=$(paths)
"$KIT/bin/tools.sh" >/dev/null

snapshot_vendor "$BASE"

say "composer.json -> $M248_VERSION / PHP ~8.4.0"
if [[ $RESUME == 1 ]]; then
  echo "composer.json already requires $M248_VERSION: composer-sync skipped (its output from the first run: $REPORT_DIR/20-composer-sync.txt)"
else
  php "$KIT/bin/composer-sync.php" composer.json "$M248_VERSION" "~8.4.0" | tee "$REPORT_DIR/20-composer-sync.txt"
fi
composer_update "$M248_VERSION"

say "app/etc/config.php"
php "$KIT/bin/config-php.php" .

say "infra: PHP 8.4"
php "$KIT/bin/infra.php" "$REPO_ROOT" 8.4 2.4.8 | tee "$REPORT_DIR/20-infra.txt" | tail -3

say "code: Rector php84 set (runtime is 8.4 from now on) + 2.4.8 autofixes"
run_rector php84 20-rector.log $P
php "$KIT/bin/scan.php" --fix "$KIT/rules/m248.php" $P > "$REPORT_DIR/20-scan-m248.txt" || true
php "$KIT/bin/scan.php" --fix "$KIT/rules/php.php" $P > "$REPORT_DIR/20-scan-php.txt" || true
sed -n '/==== summary/,$p' "$REPORT_DIR/20-scan-m248.txt"

say "core forks + customized core files vs new vendor"
core_forks "$REPORT_DIR/20-forks"
delete_orphans "$REPORT_DIR/20-forks"

say "di.xml preferences/plugins on core classes vs new vendor"
CUSTOM_PATHS="$P" php "$KIT/bin/preferences.php" . "$REPORT_DIR/20-preferences" || true

say "classes your code uses that the new vendor no longer has"
CUSTOM_PATHS="$P" DROP_DEAD_PLUGINS="${DROP_DEAD_PLUGINS:-0}" php "$KIT/bin/missing-classes.php" . "$REPORT_DIR/20-missing-classes.txt" \
  || step_fail "missing-classes.php exited $?: see the lines above it (FAILED = a plugin it could not drop, nothing changed for it)"

say "lint on PHP 8.4 (custom code + project-only vendor packages)"
# plus the PHP files in core directories (setup/src, ...) that no package ships: yours, or leftovers of older versions
CUSTOM_PATHS="$P $(project_vendor_dirs) $(tr '\n' ' ' < "$REPORT_DIR/20-forks/unshipped-php.txt" 2>/dev/null || true)" "$KIT/bin/lint.sh" 8.4 "$REPORT_DIR/20-lint-8.4.txt"
php "$KIT/bin/lint-fix.php" "$REPORT_DIR/20-lint-8.4.txt" "$MAGENTO_ROOT" || step_fail "lint-fix.php left signatures for you (its manual:/missing: lines above): setup:di:compile stops at each"

run_uph_hint 248

cat <<EOF

NEXT (manual, in this order):
 1. Review: git diff ; $REPORT_DIR/20-*.txt  (fatal = breaks for sure, review = check by hand)
    - 20-missing-classes.txt: classes your code uses that the new vendor no longer has (the compile stops at each)
    - 20-forks/SUMMARY.txt: copy reviewed *.merged over the fork files; an ORPHAN row = leftover core files of an older
      version in your repository (20-forks/orphans.txt): delete them, one deprecated signature there stops the compile
    - Monolog: m248.monolog.record-write items need \$record = \$record->with(...), not \$record['x'] = ...
 2. In a PHP 8.4 container with the new vendor. First empty the cache without Magento: it still holds the old version's
    DI configuration, and in developer mode bin/magento then stops with "Cannot instantiate interface ...":
      php $KIT/bin/cache-drop.php . && rm -rf generated/code generated/metadata
      bin/magento setup:di:compile            # signature mismatches vs new core show up here
      bin/magento setup:upgrade --keep-generated  (against a copy of production, on the MySQL version production
                                                   will have at this release, with the DB gate around it:)
      php $KIT/bin/db-snapshot.php snap . before.json --hash     # before
      php $KIT/bin/db-snapshot.php snap . after.json --hash      # after
      php $KIT/bin/db-snapshot.php diff before.json after.json   # must end with FAIL 0
    or all of it in one go, the way a container start script should run it:  bin/guarded-upgrade.php (README)
 3. Commit app/etc/config.php complete (new modules are written explicitly) before the image is built.
    If your repository tracks files that composer deploys (setup/src, bin/magento, pub/*.php, ...): the update adds new
    ones there too. They show as untracked in git status (e.g. setup/src/Magento/Setup/Console/CommandLoader.php): add them.
 4. Paste back any error you get; rules get extended.
EOF
finish_step
