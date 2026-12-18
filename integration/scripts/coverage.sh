#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "$0")/.."
image=${COVERAGE_IMAGE:-game-integration-coverage:local}
docker build --build-arg "PHP_IMAGE=${PHP_IMAGE:-p5ych0/php-cli:8.5.11-zts-alpine-20260930}" \
    -t "$image" -f docker/Dockerfile.coverage docker
export PHP_IMAGE=$image
exec bash scripts/check.sh coverage
