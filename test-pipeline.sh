#!/usr/bin/env bash
set -e
set -a

# CI starts from a fresh checkout. Locally, an existing .env (port overrides,
# APP_KEY) and existing Passport keys are kept, never overwritten.
if [ ! -f .env ]; then
    echo -e "\033[0m \033[1;35m Creating .env file \033[0m"
    cp .env.example .env
fi
source .env

echo -e "\033[0m \033[1;35m Starting services... \033[0m"
docker compose up -d app-api app-db-test

echo -e "\033[0m \033[1;35m Waiting for the containers to initialize \033[0m"
while ! docker exec ${SERVICE_NAME}-db-test pg_isready -U "$TEST_DB_USERNAME" -d "$TEST_DB_DATABASE" >/dev/null 2>&1; do
    sleep 1
done

commands="
    set -e
    chmod -R 777 storage
    chmod -R 777 bootstrap/cache
    composer install --prefer-dist --no-progress --no-interaction
    grep -q '^APP_KEY=..*' .env || php artisan key:generate
    [ -f storage/oauth-private.key ] || php artisan passport:keys
    vendor/bin/pint --test
    vendor/bin/phpstan analyse --no-progress --memory-limit=1G
    php artisan test --parallel
    .github/scripts/check-generated-resource.sh
"

docker exec ${SERVICE_NAME}-api bash -c "$commands"
