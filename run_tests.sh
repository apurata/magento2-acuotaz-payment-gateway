#!/usr/bin/env bash
# Runs the Apurata_Financing unit tests in Docker. Only Docker is needed on the host.
# Magento packages come from the public Mage-OS mirror, so no repo.magento.com keys are required.
# Usage: ./run_tests.sh [phpunit args], e.g. ./run_tests.sh --filter SuccessTest
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
IMAGE="composer:2"

docker run --rm \
    -v "$REPO_ROOT:/app" \
    -e COMPOSER_HOME=/app/dev/tests/.composer \
    -w /app/dev/tests \
    --user "$(id -u):$(id -g)" \
    "$IMAGE" \
    sh -c 'composer install --quiet --no-interaction --no-progress --ignore-platform-reqs --no-scripts && vendor/bin/phpunit "$@"' -- "$@"
