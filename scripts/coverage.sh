#!/usr/bin/env bash
set -euo pipefail

cd -- "$(dirname -- "$0")/.."
base_image=$(docker compose -f docker-compose.yml config --images)
image=${COVERAGE_IMAGE:-gamelobby-coverage:local}
container="gamelobby-coverage-$(date -u +%s)-$$"

docker build --build-arg "PHP_IMAGE=$base_image" -t "$image" -f docker/Dockerfile.coverage docker
mkdir -p coverage
report=$(mktemp -d "$PWD/coverage/run-XXXXXXXX")
trap 'docker rm -f "$container" >/dev/null 2>&1 || true' EXIT
CUID=${CUID:-$(id -u)}
CGID=${CGID:-$(id -g)}
PHP_IMAGE=$image
export CUID CGID PHP_IMAGE

if docker compose -f docker-compose.yml run --name "$container" --no-deps -T php \
    /bin/bash /source/scripts/check.sh --container --coverage; then
    status=0
else
    status=$?
fi

# Preserve reports from a failing test run before removing its container.
if docker cp "$container:/tmp/gamelobby-coverage/." "$report/"; then
    printf 'Coverage report: %s/html/index.html\n' "$report"
elif [[ $status == 0 ]]; then
    echo 'Checks passed but coverage reports could not be retrieved.' >&2
    exit 1
fi
exit "$status"
