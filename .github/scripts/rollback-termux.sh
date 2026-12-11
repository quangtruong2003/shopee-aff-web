#!/usr/bin/env bash
set -euo pipefail
umask 077
app="$HOME/apps/shopee-aff-web"
ops="$(cd "$(dirname "$0")" && pwd)"
target="$1"
[[ "$target" =~ ^[0-9]+-[0-9]+-[a-f0-9]{40}$ ]]
exec 9>"$app/.deploy.lock"
flock -n 9
test -f "$app/releases/$target/vendor/autoload.php"
test -f "$app/releases/$target/.deployed"
# Never automatically rewind financial data or migrations.
bash "$ops/backup-database.sh" "$app/current" "before-rollback"
bash "$ops/activate-release.sh" "$target"
