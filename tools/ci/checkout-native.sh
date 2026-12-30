#!/usr/bin/env bash
set -euo pipefail

repo=https://github.com/lucasacoutinho/ext-clickhouse.git
ref="refs/tags/$EXT_CLICKHOUSE_REF"
# Allow the three repositories to pass branch CI before the first tag is pushed.
tag=$(git ls-remote --tags "$repo" "$ref")
if [[ -z "$tag" ]]; then
    ref=refs/heads/main
fi

git init -q ../ext-clickhouse
cd ../ext-clickhouse
git remote add origin "$repo"
git fetch --depth=1 origin "$ref"
git checkout --detach FETCH_HEAD
grep -Fx "#define PHP_CLICKHOUSE_VERSION \"${EXT_CLICKHOUSE_REF#v}\"" php_clickhouse.h

git submodule sync --recursive
for attempt in 1 2 3; do
    if git submodule update --init --force --depth=1 --recursive; then
        exit 0
    fi
    sleep $((attempt * 10))
done
git submodule update --init --force --depth=1 --recursive
