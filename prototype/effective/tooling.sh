#!/usr/bin/env bash
# What the schema tool, doctrine:migrations:diff, doctrine:schema:validate and the Foundry reset of the tests do with
# each variant, and the replay test of ReplayTest.php. Usage: tooling.sh <scratch app dir>
set -uo pipefail
app=$1 here=$(cd "$(dirname "$0")" && pwd)
cd "$app"
fresh() { rm -f var/data/dev.db* var/data/test.db*; php bin/console doctrine:migrations:migrate -n -q; }
diff_says() { php bin/console doctrine:migrations:diff -n 2>&1 | grep -oE 'No changes detected|Generated new migration class' | head -1; git clean -qf src/Migrations; }
validate_says() { php bin/console doctrine:schema:validate 2>&1 | grep -oE 'database schema is (not )?in sync' | head -1; }
tests_say() { php bin/phpunit --colors=never "$@" 2>&1 | grep -E '^(OK|Tests:)' | tail -1; }
replay_says() { mkdir -p tests/Replay && cp "$here/ReplayTest.php" tests/Replay/ && tests_say tests/Replay; rm -r tests/Replay; }

for v in A B B-naive C D; do
    git switch -q "proto-${v/-naive/naive}"
    fresh
    echo "== $v"
    echo "  migrations:diff after migrate: $(diff_says)"
    echo "  schema:validate:               $(validate_says)"
    echo "  phpunit, all tests:            $(tests_say)"
    echo "  ReplayTest:                    $(replay_says)"
done

git switch -q proto-A
echo "== A without schema_ignore_classes"
sed -i '/schema_ignore_classes/,+1d' config/packages/doctrine.yaml
echo "  schema:validate: $(validate_says)"
php bin/console doctrine:schema:update --dump-sql 2>&1 | grep -o '^CREATE TABLE listing_effective' | sed 's/^/  schema:update wants: /'
git checkout -q config/packages/doctrine.yaml

echo "== A without creating the view in the Foundry reset"
git show proto-base:tests/Doctrine/ForeignKeysOffDuringReset.php > tests/Doctrine/ForeignKeysOffDuringReset.php
rm -f var/data/test.db*
echo "  tests/Controller: $(tests_say tests/Controller)"
git checkout -q tests/Doctrine/ForeignKeysOffDuringReset.php

echo "== A: a later migration drops listing.photo_url, which the view selects"
fresh
sed -i '/public private(set) ?string \$photoUrl;/d; /\$this->photoUrl = \$data->photoUrl;/d' src/Entity/Listing.php
perl -0pi -e 's/    #\[ORM\\Column\(type: Types::TEXT, nullable: true\)\]\n\n//' src/Entity/Listing.php
php bin/console doctrine:migrations:diff -n -q
echo "  migrate: $(php bin/console doctrine:migrations:migrate -n 2>&1 | grep -oE '\[OK\] Successfully migrated|\[ERROR\].*' | head -1)"
echo "  read the view: $(sqlite3 var/data/dev.db 'SELECT COUNT(*) FROM listing_effective' 2>&1)"
git checkout -q src/Entity/Listing.php && git clean -qf src/Migrations
git switch -q proto-base
