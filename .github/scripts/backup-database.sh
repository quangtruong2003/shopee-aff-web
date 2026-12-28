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
test -s "$app/.env" || { printf 'Application .env is missing\n' >&2; exit 1; }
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
secret_paths=(.env)
for path in \
    storage/app/private/google-service-account.json \
    storage/app/private/ga4-api-secret \
    storage/app/private/cloudflare-admin-access.json \
    storage/app/private/lg-browser-worker/token; do
    if [ -s "$app/$path" ]; then
        secret_paths+=("$path")
    fi
done
tar -czf - -C "$app" "${secret_paths[@]}" \
    | "${encrypt[@]}" --output "$partial/$name.secrets.tar.gz.gpg"
test -s "$partial/$name.sql.gz.gpg"
test -s "$partial/$name.app-keys.gpg"
test -s "$partial/$name.secrets.tar.gz.gpg"
( cd "$partial"; sha256sum "$name.sql.gz.gpg" "$name.app-keys.gpg" "$name.secrets.tar.gz.gpg" > "$name.gpg.sha256"; sha256sum -c "$name.gpg.sha256" )
mv -- "$partial/$name.sql.gz.gpg" "$partial/$name.app-keys.gpg" "$partial/$name.secrets.tar.gz.gpg" "$app/backups/"
mv -- "$partial/$name.gpg.sha256" "$app/backups/"

# Optional offsite copy, e.g. `rclone` remote path in $app/backup-offsite.remote (r2:bucket/backups).
if [ -s "$app/backup-offsite.remote" ]; then
    remote="$(tr -d '[:space:]' < "$app/backup-offsite.remote")"
    [[ -n "$remote" && "$remote" != -* ]]
    command -v rclone >/dev/null 2>&1 || { printf 'Offsite backup remote is configured but rclone is not installed\n' >&2; exit 1; }
    rclone copy "$app/backups" "$remote" --include "$name.*"
    printf 'Copied encrypted backup offsite to %s\n' "$remote"
fi
printf 'Encrypted backup and ciphertext checksums verified: %s\n' "$name"
find "$app/backups" -maxdepth 1 -type f \( -name '*-*.sql.gz.gpg' -o -name '*-*.app-keys.gpg' -o -name '*-*.secrets.tar.gz.gpg' -o -name '*-*.gpg.sha256' \) -mtime +30 -delete
