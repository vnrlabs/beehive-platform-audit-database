#!/bin/sh
set -eu

package_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
BEEHIVE_TEST_DEPENDENCIES=$(mktemp -d)
export BEEHIVE_TEST_DEPENDENCIES
trap 'rm -rf -- "$BEEHIVE_TEST_DEPENDENCIES"' EXIT

while read -r name commit; do
    target="$BEEHIVE_TEST_DEPENDENCIES/$name"
    git init -q "$target"
    git -C "$target" fetch -q --depth=1 "https://github.com/vnrlabs/beehive-$name.git" "$commit"
    git -C "$target" checkout -q --detach FETCH_HEAD
    test "$(git -C "$target" rev-parse HEAD)" = "$commit"
done <<'DEPENDENCIES'
platform-contracts 295a6744006efc81a95c3b33a3b107703f13efe9
DEPENDENCIES

composer --working-dir="$package_dir" test
