#!/usr/bin/env bash
# Runs every check of this folder and says which passed. Output of each is kept in var/. Run: ./verify.sh
cd "$(dirname "$0")" || exit 1
vendor=/home/alen/najam-stanova/vendor/bin
failed=0
run() { # name, command...
    local name=$1; shift
    if "$@" > "var/$name.out" 2>&1; then echo "ok    $name"; else echo "FAIL  $name (var/$name.out)"; failed=1; fi
}
run prove php prove.php
run later php later.php
run cities php cities.php
run check php check.php
run rebuild php rebuild.php
run series php series.php
run phpstan php "$vendor/phpstan" analyse -c phpstan.neon --no-progress
run doc php doc.php --check
run cs-fixer php "$vendor/php-cs-fixer" check --config=.php-cs-fixer.php
rm -rf var/phpstan var/.php-cs-fixer.cache
exit $failed
