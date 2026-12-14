#!/usr/bin/env bash
# Makes the scratch checkout that run.sh and tooling.sh use: one branch per variant, from the patches in variants/.
# The patches apply to commit 0db09b7. Usage: setup.sh <repository> <scratch dir>
set -euo pipefail
repo=$1 app=$2 here=$(cd "$(dirname "$0")" && pwd)
git clone -q --shared "$repo" "$app"
git -C "$app" switch -q --detach 0db09b7
cp -a "$repo/vendor" "$app/"
cp -a "$repo/assets/vendor" "$app/assets/"
mkdir -p "$app/var/data"
cd "$app"
branch() { git switch -q -c "$1" "$2" && git apply --index "$here/variants/$3.patch" && git commit -qm "$1"; }
branch proto-base HEAD base
branch proto-A proto-base A
branch proto-B proto-base B
branch proto-Bnaive proto-B B-naive
branch proto-C proto-base C
branch proto-D 0db09b7 D
git switch -q proto-base
