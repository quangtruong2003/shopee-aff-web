#!/usr/bin/env bash
set -euo pipefail
umask 077
app="$HOME/apps/shopee-aff-web"
ops="$(cd "$(dirname "$0")" && pwd)"
release="${1:-$app/current}"
label="${2:-manual}"
[[ "$label" =~ ^[a-zA-Z0-9_-]+$ ]]
test -f "$release/vendor/autoload.php"
mkdir -p "$app/backups"
chmod 700 "$app/backups"
exec 8>"$app/.backup.lock"
flock -w 30 8

defaults="$(mktemp "$app/.db-client.XXXXXX")"
partial="$(mktemp "$app/backups/.partial.XXXXXX")"
trap 'rm -f -- "$defaults" "$partial"' EXIT
database="$(php "$ops/backup-config.php" "$release" "$defaults")"
[[ "$database" =~ ^[a-zA-Z0-9_-]+$ ]]
name="$(date -u +%Y%m%dT%H%M%SZ)-$label.sql.gz"
mariadb-dump --defaults-file="$defaults" --single-transaction --quick \
    --skip-lock-tables --no-tablespaces --databases "$database" | gzip -c > "$partial"
test -s "$partial"
gzip -t "$partial"
mv -- "$partial" "$app/backups/$name"
( cd "$app/backups"; sha256sum "$name" > "$name.sha256"; sha256sum -c "$name.sha256" )
printf 'Verified database backup: %s\n' "$name"
find "$app/backups" -maxdepth 1 -type f -name '*-*.sql.gz' -mtime +30 -delete
find "$app/backups" -maxdepth 1 -type f -name '*-*.sql.gz.sha256' -mtime +30 -delete
