#!/usr/bin/env bash
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
runtime_dir="${RECIPE_IMPORT_RUNTIME_DIR:-/var/www/sharedcart-private/recipe-imports}"
mkdir -p "$runtime_dir"
chmod 700 "$runtime_dir"
lock_file="$runtime_dir/sharedcart-recipe-import-worker.lock"

flock -n "$lock_file" /usr/bin/php "$script_dir/recipe-import-worker.php"
