#!/usr/bin/env bash
set -euo pipefail
if [[ ${1:-} != --container ]]; then
    cd -- "$(dirname -- "$0")/.."
    mode=${1:-check}
    [[ $mode == check || $mode == demo || $mode == coverage || $mode == benchmark || $mode == catalog || $mode == audit ]]
    CUID=${CUID:-$(id -u)}
    CGID=${CGID:-$(id -g)}
    INTEGRATION_RUN="$(date -u +%s)-$$-${RANDOM}"
    COMPOSE_PROJECT_NAME="gamelobby-integration-${INTEGRATION_RUN}"
    export CUID CGID INTEGRATION_RUN COMPOSE_PROJECT_NAME
    trap 'docker compose down --remove-orphans >/dev/null 2>&1 || true' EXIT
    docker compose up -d --wait postgres
    container="${COMPOSE_PROJECT_NAME}-php-run"
    status=0
    docker compose run --name "$container" --no-deps -T php \
        /bin/bash /sources/gameLobby/integration/scripts/check.sh --container "$mode" || status=$?
    if [[ $mode == coverage ]]; then
        mkdir -p coverage
        report=$(mktemp -d "$PWD/coverage/run-XXXXXXXX")
        docker cp "$container:/tmp/game-integration-coverage/." "$report/" || status=1
        printf 'Coverage report: %s/html/index.html\n' "$report"
    fi
    exit "$status"
fi
: "${PUID:?Missing UID}" "${PGID:?Missing GID}" "${INTEGRATION_RUN:?Missing isolated run identity}"
if [[ $EUID == 0 || $(id -u) != "$PUID" || $(id -g) != "$PGID" ]]; then
    echo 'Expected the non-root isolated PHP user.' >&2
    exit 1
fi
workspace=$(mktemp -d)
mkdir -p "$workspace/Work/bonus-manager/packages/p5ych0/carddeck"
for package in gameLobby gamePlayer cardgames; do
    mkdir -p "$workspace/Work/$package"
    tar -C "/sources/$package" --exclude=.git --exclude=vendor --exclude=coverage --exclude=.phpunit.cache -cf - . |
        tar -C "$workspace/Work/$package" -xf -
done
tar -C /sources/carddeck --exclude=.git --exclude=vendor --exclude=coverage --exclude=.phpunit.cache -cf - . |
    tar -C "$workspace/Work/bonus-manager/packages/p5ych0/carddeck" -xf -
cd "$workspace/Work/gameLobby/integration"
composer validate --strict
composer install --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
php scripts/initialize.php
if [[ ${2:-check} == demo ]]; then
    php examples/demo.php
elif [[ ${2:-check} == catalog ]]; then
    php scripts/catalog.php
elif [[ ${2:-check} == audit ]]; then
    php -d memory_limit=1536M scripts/audit-benchmark.php
elif [[ ${2:-check} == benchmark ]]; then
    php -d memory_limit=1536M scripts/benchmark.php
elif [[ ${2:-check} == coverage ]]; then
    php --ri pcov
    # Full PostgreSQL runs on CI can exceed the default five-minute Composer timeout.
    COMPOSER_PROCESS_TIMEOUT=900 composer check:coverage
else
    COMPOSER_PROCESS_TIMEOUT=900 composer check
fi
