#!/usr/bin/env bash
# Generates a resource in a throwaway copy of the application, then holds the
# generated code to the same gate as ours: Pint, Larastan and its own tests.
# A defect in a stub is otherwise found by the first fork that runs the generator.
# Runs inside the API container, from the application root.
set -euo pipefail

copy="$(mktemp -d)"
trap 'rm -rf "$copy"' EXIT

# A full copy, vendor included: Composer's autoloader resolves App\ relative to
# its own vendor directory, so a symlinked vendor would load the original app/.
tar --exclude='./storage/logs/*' --exclude='./.git' -cf - . | tar -xf - -C "$copy"
cd "$copy"

php artisan app:generate-resource SmokeWidget --no-interaction
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress --memory-limit=1G
php artisan test --filter='SmokeWidget'
