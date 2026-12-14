#!/usr/bin/env bash
# Builds the scaled database of each variant and times the table query on it.
# Needs a copy of the live database (docker compose cp app:/app/var/data/dev.db /tmp/najam-live.db) and a scratch
# checkout of the app with the branches proto-base, proto-A, proto-B, proto-C and proto-D (variants/*.patch).
# Usage: run.sh <scratch app dir> <live copy>
set -euo pipefail
app=$1 live=$2 here=$(cd "$(dirname "$0")" && pwd) out=/tmp/effective
mkdir -p $out
cd "$app"
console() { DATABASE_URL="sqlite:///$1" php bin/console "${@:2}"; }

git switch -q proto-base
cp "$live" $out/base.db
console $out/base.db doctrine:migrations:migrate -n -q
php "$here/scale.php" $out/base.db

for v in A B C D; do cp $out/base.db $out/$v.db; done
sqlite3 $out/base.db 'DELETE FROM listing_detail'
git switch -q proto-A && console $out/A.db doctrine:migrations:migrate -n -q
git switch -q proto-B && console $out/B.db doctrine:migrations:migrate -n -q
start=$(date +%s%N)
console $out/B.db app:listings:merge
echo "B: app:listings:merge took $(( ($(date +%s%N) - start) / 1000000 )) ms"
git switch -q proto-D
sqlite3 $out/D.db "CREATE TABLE ld_copy AS SELECT * FROM listing_detail; DROP TABLE listing_detail; DELETE FROM doctrine_migration_versions WHERE version LIKE '%20261214202754'"
console $out/D.db doctrine:migrations:migrate -n -q
sqlite3 $out/D.db "UPDATE listing SET (detail_rooms, detail_floor, detail_floor_to, detail_lat, detail_lon, detail_location_precision, detail_published_at, detail_response_id) = (SELECT rooms, floor, floor_to, lat, lon, location_precision, published_at, response_id FROM ld_copy WHERE ld_copy.listing_id = listing.id); DROP TABLE ld_copy"

for round in 1 2 3; do
    for v in base A B C D; do
        git switch -q proto-$v
        echo "== round $round, $v"
        php "$here/bench.php" "$app" $out/$v.db $v
    done
done
git switch -q proto-base
