#!/usr/bin/env bash
# Lint custom code with a given PHP version; keeps only deprecations/errors (compile-time ones).
#   bin/lint.sh <php-version e.g. 8.3|8.4|8.5> [out-file]
# Binary resolution, first hit wins: $PHP_BIN_<ver> (e.g. PHP_BIN_85=/usr/bin/php8.5), php<ver> on PATH (ondrej
# packages install /usr/bin/php8.5 next to 8.3), $PHP_BIN (must BE that version), else docker image php:<ver>-cli.
# One php process per file (a compile fatal must not hide the rest), run in parallel. Symlinks are followed at any depth
# (a CUSTOM_PATHS entry like vendor/acme whose packages are composer path-repository links); with docker, the targets
# outside MAGENTO_ROOT of an entry that is a link and of the directory links below the entries are mounted at the same path.
set -euo pipefail
source "$(dirname "$0")/../kit.env"
VER="${1:?php version}"; OUT="${2:-$REPORT_DIR/lint-$VER.txt}"
mkdir -p "$(dirname "$OUT")"
cd "$MAGENTO_ROOT"

# shellcheck disable=SC2016
SCRIPT='find -L "$@" -type f \( -name "*.php" -o -name "*.phtml" \) -not -path "*/Test/*" -not -path "*/tests/*" -print0 2>/dev/null \
  | xargs -0 -n1 -P"$(nproc 2>/dev/null || sysctl -n hw.ncpu)" sh -c '"'"'o=$("$PHPX" -d error_reporting=E_ALL -d display_errors=stderr -d log_errors=0 -l "$1" 2>&1); printf "%s\n" "$o"'"'"' _ \
  | grep -E "^(PHP )?(Deprecated|Fatal error|Parse error|Warning):" | sed -E "s/^PHP //" || true'

EXISTING=(); for p in $CUSTOM_PATHS; do if [[ -e $p ]]; then EXISTING+=("$p"); fi; done
# never empty below: bash 3.2 + set -u rejects "${EXISTING[@]}" of an empty array, and find without a path lints "."
[[ ${#EXISTING[@]} -gt 0 ]] || { echo "nothing to lint: none of CUSTOM_PATHS ($CUSTOM_PATHS) exists under $MAGENTO_ROOT" >&2; exit 1; }
vervar="PHP_BIN_${VER//./}"
BIN="${!vervar:-}"
[[ -z "$BIN" ]] && BIN="$(command -v "php$VER" 2>/dev/null || true)"
[[ -z "$BIN" && -n "${PHP_BIN:-}" ]] && BIN="$PHP_BIN"
if [[ -n "$BIN" ]]; then
  "$BIN" -r 'exit(str_starts_with(PHP_VERSION, $argv[1]) ? 0 : 1);' "$VER" || { echo "$BIN is not PHP $VER" >&2; exit 1; }
  PHPX="$BIN" bash -c "$SCRIPT" _ "${EXISTING[@]}"
else
  command -v docker >/dev/null || { echo "no PHP $VER to lint with: install php$VER (ondrej PPA: php$VER-cli) or set PHP_BIN_${VER//./}; docker is not available here either" >&2; exit 3; }
  # same paths inside the container, so symlinks and the file names in the report resolve as on the host
  MOUNTS=(-v "$PWD:$PWD:ro"); seen=$'\n'
  while IFS= read -r -d '' l; do
    real="$(cd -P "$l" 2>/dev/null && pwd)" || continue
    case "$real/" in "$PWD"/*) continue ;; esac
    case "$seen" in *$'\n'"$real"$'\n'*) continue ;; esac
    seen="$seen$real"$'\n'; MOUNTS+=(-v "$real:$real:ro")
  done < <(for p in "${EXISTING[@]}"; do if [[ -L $p ]]; then printf '%s\0' "$p"; fi; done; find -H "${EXISTING[@]}" -type l -print0 2>/dev/null || true)
  docker run --rm "${MOUNTS[@]}" -w "$PWD" -e PHPX=php "php:${VER}-cli" bash -c "$SCRIPT" _ "${EXISTING[@]}"
fi | sort -u > "$OUT"

echo "PHP $VER lint: $(grep -c . "$OUT" || true) issues -> $OUT" >&2
# summary by message type (class/method/file stripped)
sed -E 's/^(Deprecated|Fatal error|Parse error|Warning): +([^ ]+\(\): )?/\1: /; s/\$[A-Za-z_0-9]+/$x/g; s/ in [^ ]+ on line [0-9]+$//' "$OUT" | cut -c1-110 | sort | uniq -c | sort -rn >&2 || true
