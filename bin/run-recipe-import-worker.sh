#!/usr/bin/env bash
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
lock_file="${TMPDIR:-/tmp}/sharedcart-recipe-import-worker.lock"

flock -n "$lock_file" /usr/bin/php "$script_dir/recipe-import-worker.php"
