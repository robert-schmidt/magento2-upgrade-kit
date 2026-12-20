#!/usr/bin/env bash
# Generates a cweagans/composer-patches patch that applies the kit's PHP 8.4/8.5-safe fixes
# (explicit nullable, CSV escape, casts, *_close(), ...) to a THIRD-PARTY vendor package you can't upgrade
# (typically abandoned packages). Under Magento even vendor deprecations throw, so this is sometimes the only way.
#
#   bin/vendor-patch.sh <vendor/package> [<vendor/package> ...]
# Writes $PATCH_DIR/<vendor>-<package>-php8x.patch and prints the composer.json "extra.patches" entries.
set -euo pipefail
source "$(dirname "$0")/../kit.env"
# git is optional: without it the patch is written with diff -ruN (diffutils, also on macOS)
if command -v git >/dev/null 2>&1; then DIFF=git
elif command -v diff >/dev/null 2>&1; then DIFF=diff
else echo "vendor-patch.sh needs git or diff (diffutils) on PATH to write the patch; neither was found" >&2; exit 1; fi
cd "$MAGENTO_ROOT"
PATCH_DIR="${PATCH_DIR:-patches/composer}"
"$KIT_DIR/bin/tools.sh" >/dev/null
mkdir -p "$PATCH_DIR"
entries=()
for pkg in "$@"; do
  [[ -d "vendor/$pkg" ]] || { echo "vendor/$pkg not installed" >&2; exit 1; }
  tmp="$(mktemp -d)"
  cp -a "vendor/$pkg" "$tmp/a"; cp -a "vendor/$pkg" "$tmp/b"
  KIT_RECTOR_STAGE=safe "$TOOLS_DIR/rector/vendor/bin/rector" process "$tmp/b" --config "$KIT_DIR/tools/rector.php" --no-progress-bar >/dev/null
  php "$KIT_DIR/bin/scan.php" --fix "$KIT_DIR/rules/php.php" "$tmp/b" >/dev/null || true
  MAGENTO_ROOT="$tmp" CUSTOM_PATHS=b "$KIT_DIR/bin/lint.sh" "${LINT_PHP:-8.5}" "$tmp/lint.txt" 2>/dev/null
  php "$KIT_DIR/bin/lint-fix.php" "$tmp/lint.txt" "$tmp" >/dev/null || echo "$pkg: the manual: lines above are not in the patch: fix them by hand" >&2
  rm -f "$tmp/lint.txt"
  out="$PATCH_DIR/$(echo "$pkg" | tr '/' '-')-php8x.patch"
  rc=0
  if [[ $DIFF == git ]]; then
    # git names the files a/a/... and b/b/...: strip one level so the patch applies with -p1 from the package root
    (cd "$tmp" && git diff --no-index --no-prefix --src-prefix=a/ --dst-prefix=b/ a b) > "$tmp/git.diff" || rc=$?
    sed -E 's#^(---|\+\+\+) (a|b)/(a|b)/#\1 \2/#; s#^diff --git a/a/(.*) b/b/(.*)#diff --git a/\1 b/\2#' "$tmp/git.diff" > "$out"
  else
    (cd "$tmp" && diff -ruN a b) > "$out" || rc=$?
  fi
  rm -rf "$tmp"
  # exit 1 = files differ; anything above is an error, not "nothing to fix"
  ((rc <= 1)) || { rm -f "$out"; echo "$pkg: $DIFF diff failed (exit $rc)" >&2; exit 1; }
  if [[ -s "$out" ]]; then
    echo "$pkg: $(grep -c '^+++ ' "$out") files -> $out"
    entries+=("        \"$pkg\": { \"PHP 8.4/8.5 deprecation fixes (upgrade-kit)\": \"$out\" }")
  else
    rm -f "$out"; echo "$pkg: nothing to fix"
  fi
done
if ((${#entries[@]})); then
  echo; echo "Add to composer.json (requires cweagans/composer-patches; set \"composer-exit-on-patch-failure\": true):"
  echo '    "extra": { "patches": {'
  for i in "${!entries[@]}"; do printf '%s%s\n' "${entries[$i]}" "$([[ $i -lt $((${#entries[@]} - 1)) ]] && echo ,)"; done
  echo '    } }'
fi
