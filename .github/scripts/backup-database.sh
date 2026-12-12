#!/usr/bin/env bash
set -euo pipefail
umask 077
app="$HOME/apps/shopee-aff-web"
ops="$(cd "$(dirname "$0")" && pwd)"
release="${1:-$app/current}"
label="${2:-manual}"
[[ "$label" =~ ^[a-zA-Z0-9_-]+$ ]]
test -f "$release/vendor/autoload.php"
recipient="$app/backup-recipient.asc"
test -s "$recipient" || { printf 'Backup recipient key is missing\n' >&2; exit 1; }
mkdir -p "$app/backups"
chmod 700 "$app/backups"
exec 8>"$app/.backup.lock"
flock -w 30 8

defaults="$(mktemp "$app/.db-client.XXXXXX")"
partial="$(mktemp -d "$app/backups/.partial.XXXXXX")"
trap 'rm -f -- "$defaults"; rm -rf -- "$partial"' EXIT
mkdir -m 700 "$partial/keyring"
encrypt=(gpg --batch --no-options --homedir "$partial/keyring" --encrypt --recipient-file "$recipient")
database="$(php "$ops/backup-config.php" "$release" "$defaults")"
[[ "$database" =~ ^[a-zA-Z0-9_-]+$ ]]
name="$(date -u +%Y%m%dT%H%M%SZ)-$label"
mariadb-dump --defaults-file="$defaults" --single-transaction --quick \
    --skip-lock-tables --no-tablespaces --databases "$database" \
    | gzip -c | "${encrypt[@]}" --output "$partial/$name.sql.gz.gpg"
php "$ops/backup-config.php" "$release" --keys \
    | "${encrypt[@]}" --output "$partial/$name.app-keys.gpg"
test -s "$partial/$name.sql.gz.gpg"
test -s "$partial/$name.app-keys.gpg"
( cd "$partial"; sha256sum "$name.sql.gz.gpg" "$name.app-keys.gpg" > "$name.gpg.sha256"; sha256sum -c "$name.gpg.sha256" )
mv -- "$partial/$name.sql.gz.gpg" "$partial/$name.app-keys.gpg" "$app/backups/"
mv -- "$partial/$name.gpg.sha256" "$app/backups/"
printf 'Encrypted backup and ciphertext checksums verified: %s\n' "$name"
find "$app/backups" -maxdepth 1 -type f \( -name '*-*.sql.gz.gpg' -o -name '*-*.app-keys.gpg' -o -name '*-*.gpg.sha256' \) -mtime +30 -delete
