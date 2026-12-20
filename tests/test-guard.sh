#!/usr/bin/env bash
# the guard classifier (dry-run SQL -> destructive / charset / rebuild / additive)
php "$(dirname "$0")/../bin/guarded-upgrade.php" selftest
