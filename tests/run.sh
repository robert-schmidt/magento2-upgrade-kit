#!/usr/bin/env bash
# Runs every tests/test-*.php (with php) and tests/test-*.sh (with bash) from the kit root, one PASS/FAIL line per
# file (a failing test's output is shown under its line). Exit code != 0 if any test failed or none was found.
#   bash tests/run.sh
cd "$(dirname "$0")/.." || exit 2
n=0
failed=0
for t in tests/test-*.php tests/test-*.sh; do
  [ -f "$t" ] || continue
  n=$((n + 1))
  case "$t" in
    *.php) run=php ;;
    *) run=bash ;;
  esac
  if out="$("$run" "$t" 2>&1)"; then
    echo "PASS $t"
  else
    echo "FAIL $t"
    printf '%s\n' "$out" | sed 's/^/    /'
    failed=$((failed + 1))
  fi
done
echo "$((n - failed))/$n passed"
[ "$n" -gt 0 ] && [ "$failed" -eq 0 ]
