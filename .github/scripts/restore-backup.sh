#!/usr/bin/env bash
set -euo pipefail
umask 077
ops_dir="$(cd "$(dirname "$0")" && pwd)"

usage() {
    cat <<'EOF'
Usage: restore-backup.sh [--verify-only] [--secrets] --confirm <backup-prefix>

Restore a GPG-encrypted Shopee Aff Web backup created by backup-database.sh.
  <backup-prefix>     Path prefix, e.g. ~/apps/shopee-aff-web/backups/20261228T194300Z-daily
                      (a bare file name is resolved inside ~/apps/shopee-aff-web/backups).
  --verify-only       Verify checksums, decrypt/decompress the database dump, validate the
                      secrets archive and decrypt/validate the APP_KEY payload without
                      touching the database or .env.
  --secrets           Also restore .env and private credential files. Current files are
                      archived first under backups/pre-restore-<timestamp>/.
  --confirm           Required for destructive database/secrets restore.
Environment:
  APP_DIR             Application root (default: ~/apps/shopee-aff-web).
  BACKUP_GPG_HOMEDIR  GPG home containing the private recipient key
                      (default: $GNUPGHOME or ~/.gnupg).
EOF
}

verify_only=false
restore_secrets=false
confirm=false
prefix=""
while (($# > 0)); do
    case "$1" in
        --verify-only) verify_only=true ;;
        --secrets) restore_secrets=true ;;
        --confirm) confirm=true ;;
        -h|--help) usage; exit 0 ;;
        -*) printf 'Unknown option: %s\n' "$1" >&2; usage >&2; exit 2 ;;
        *)
            if [[ -n "$prefix" ]]; then
                usage >&2
                exit 2
            fi
            prefix="$1"
            ;;
    esac
    shift
done

app="${APP_DIR:-$HOME/apps/shopee-aff-web}"
if [[ -z "$prefix" ]]; then
    usage >&2
    exit 2
fi
if [[ "$prefix" != */* ]]; then
    prefix="$app/backups/$prefix"
fi
if [[ "$verify_only" != true && "$confirm" != true ]]; then
    printf 'Refusing destructive restore without --confirm.\n' >&2
    exit 1
fi
for suffix in .sql.gz.gpg .app-keys.gpg .secrets.tar.gz.gpg .gpg.sha256; do
    if [[ ! -s "${prefix}${suffix}" ]]; then
        printf 'Missing backup file: %s%s\n' "$prefix" "$suffix" >&2
        exit 1
    fi
done
backup_dir="$(dirname "$prefix")"
base="$(basename "$prefix")"
if [[ ! "$base" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9_-]+$ ]]; then
    printf 'Invalid backup name: %s\n' "$base" >&2
    exit 1
fi
( cd "$backup_dir" && sha256sum --check --status "${base}.gpg.sha256" ) || {
    printf 'Backup checksum verification failed.\n' >&2
    exit 1
}

gpg_home="${BACKUP_GPG_HOMEDIR:-${GNUPGHOME:-$HOME/.gnupg}}"
if [[ -z "$(gpg --batch --no-options --homedir "$gpg_home" --list-secret-keys 2>/dev/null || true)" ]]; then
    printf 'GPG private key not available in %s (set BACKUP_GPG_HOMEDIR).\n' "$gpg_home" >&2
    exit 1
fi
gpg_cmd=(gpg --batch --no-options --homedir "$gpg_home" --decrypt)
allowed_paths=(
    .env
    storage/app/private/google-service-account.json
    storage/app/private/ga4-api-secret
    storage/app/private/cloudflare-admin-access.json
    storage/app/private/lg-browser-worker/token
)

partial="$(mktemp -d)"
trap 'rm -rf -- "$partial"' EXIT

validate_app_keys() {
    local file="$1"
    if command -v php >/dev/null 2>&1; then
        php -r '
            $data = json_decode((string) stream_get_contents(STDIN), true);
            if (! is_array($data)
                || ! isset($data["key"], $data["cipher"])
                || ! is_string($data["key"]) || trim($data["key"]) === ""
                || ! is_string($data["cipher"]) || trim($data["cipher"]) === ""
                || ! array_key_exists("previous_keys", $data) || ! is_array($data["previous_keys"])) {
                fwrite(STDERR, "Invalid app-keys backup: expected key, cipher and previous_keys.\n");
                exit(1);
            }
        ' < "$file"
    elif command -v python3 >/dev/null 2>&1; then
        python3 - "$file" <<'PY'
import json
import sys

try:
    with open(sys.argv[1], encoding='utf-8') as handle:
        data = json.load(handle)
except (OSError, ValueError) as exc:
    sys.stderr.write(f"Invalid app-keys backup: {exc}\n")
    raise SystemExit(1)

if (
    not isinstance(data, dict)
    or not isinstance(data.get('key'), str)
    or not data['key'].strip()
    or not isinstance(data.get('cipher'), str)
    or not data['cipher'].strip()
    or not isinstance(data.get('previous_keys'), list)
):
    sys.stderr.write("Invalid app-keys backup: expected key, cipher and previous_keys.\n")
    raise SystemExit(1)
PY
    else
        printf 'Neither php nor python3 is available to validate app-keys.\n' >&2
        exit 1
    fi
}

# Decrypting proves the private key matches the backup recipient; gzip -t verifies the whole dump.
"${gpg_cmd[@]}" "${prefix}.sql.gz.gpg" | gzip -t
if ! "${gpg_cmd[@]}" "${prefix}.app-keys.gpg" > "$partial/app-keys.json"; then
    printf 'Unable to decrypt APP_KEY backup.\n' >&2
    exit 1
fi
validate_app_keys "$partial/app-keys.json"
"${gpg_cmd[@]}" "${prefix}.secrets.tar.gz.gpg" > "$partial/secrets.tar.gz"
entries="$(tar -tzf "$partial/secrets.tar.gz")"
has_env=false
while IFS= read -r entry; do
    [[ -n "$entry" ]] || continue
    entry="${entry#./}"
    allowed=false
    for allowed_path in "${allowed_paths[@]}"; do
        if [[ "$entry" == "$allowed_path" ]]; then
            allowed=true
        fi
    done
    if [[ "$allowed" != true ]]; then
        printf 'Unexpected path in secrets archive: %s\n' "$entry" >&2
        exit 1
    fi
    if [[ "$entry" == .env ]]; then
        has_env=true
    fi
done <<< "$entries"
if [[ "$has_env" != true ]]; then
    printf 'Secrets archive is missing .env\n' >&2
    exit 1
fi
if [[ "$verify_only" == true ]]; then
    printf 'Restore drill verification PASSED: checksums, database dump, APP_KEY payload and secrets archive are valid.\n'
    exit 0
fi

printf 'WARNING: stop php-fpm, queue and scheduler before restoring. Existing database contents will be replaced.\n' >&2
release="$app/current"
test -f "$release/vendor/autoload.php" || { printf 'Release autoloader not found at %s\n' "$release" >&2; exit 1; }
defaults="$(mktemp "$app/.db-client.XXXXXX")"
trap 'rm -f -- "$defaults"; rm -rf -- "$partial"' EXIT
database="$(php "$ops_dir/backup-config.php" "$release" "$defaults")"
if [[ ! "$database" =~ ^[a-zA-Z0-9_-]+$ ]]; then
    printf 'Unexpected database name: %s\n' "$database" >&2
    exit 1
fi
printf 'Restoring database %s from %s ...\n' "$database" "$base"
"${gpg_cmd[@]}" "${prefix}.sql.gz.gpg" | gzip -dc | mariadb --defaults-file="$defaults"

if [[ "$restore_secrets" == true ]]; then
    safety="$app/backups/pre-restore-$(date -u +%Y%m%dT%H%M%SZ)"
    mkdir -p "$safety"
    chmod 700 "$safety"
    for path in "${allowed_paths[@]}"; do
        if [[ -f "$app/$path" ]]; then
            target_dir="$safety/$(dirname "$path")"
            mkdir -p "$target_dir"
            chmod 700 "$target_dir"
            cp -- "$app/$path" "$safety/$path"
            chmod 600 "$safety/$path"
        fi
    done
    mkdir -p "$partial/extracted"
    tar -xzf "$partial/secrets.tar.gz" -C "$partial/extracted"
    for path in "${allowed_paths[@]}"; do
        if [[ -f "$partial/extracted/$path" ]]; then
            dest="$app/$path"
            mkdir -p "$(dirname "$dest")"
            tmp="$dest.restore.$$"
            cp -- "$partial/extracted/$path" "$tmp"
            chmod 600 "$tmp"
            mv -f -- "$tmp" "$dest"
            printf 'Restored secret file: %s\n' "$path"
        fi
    done
    printf 'Previous secret files archived at %s\n' "$safety"
fi

printf 'Restore finished. Run "php artisan optimize:clear", verify the application, then restart services.\n'
