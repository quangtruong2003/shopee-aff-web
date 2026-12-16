#!/usr/bin/env bash
set -euo pipefail
umask 077
app="$HOME/apps/shopee-aff-web"
ops="$(cd "$(dirname "$0")" && pwd)"
target="$1"
[[ "$target" =~ ^[0-9]+-[0-9]+-[a-f0-9]{40}$ ]]
release="$app/releases/$target"
bank_migration="database/migrations/2026_12_12_232048_encrypt_bank_details_and_track_changes.php"
if [[ -f "$app/.encrypted-bank-release-required" && ! -f "$release/$bank_migration" ]]; then
    printf 'Release predates bank encryption and is incompatible with this database\n' >&2
    exit 1
fi
telegram_marker="app/Console/Commands/TelegramReadinessCommand.php"
if [[ -f "$app/.telegram-first-release-required" && ! -f "$release/$telegram_marker" ]]; then
    printf 'Release predates Telegram First financial safety policy; forward-compatible recovery required\n' >&2
    exit 1
fi
test -s "$release/public/build/manifest.json"
test -f "$release/vendor/autoload.php"
test -L "$release/.env"
test -L "$release/storage"
current="$app/current"
previous="$(readlink "$current" || true)"
workers=("$PREFIX/var/service/shopee-queue" "$PREFIX/var/service/shopee-scheduler")
php_fpm="$PREFIX/var/service/php-fpm"
next="$app/.current-$$"

activate() {
    rm -f -- "$next"
    ln -s "$1" "$next"
    mv -Tf "$next" "$current"
}
recover() {
    status=$?
    trap - EXIT
    rm -f -- "$next"
    if (( status != 0 )); then
        if [[ -n "$previous" && ( ! -f "$app/.encrypted-bank-release-required" || -f "$previous/$bank_migration" ) && ( ! -f "$app/.telegram-first-release-required" || -f "$previous/$telegram_marker" ) ]]; then
            activate "$previous"
            sv -w 30 restart "$PREFIX/var/service/shopee-queue" || printf 'Rollback queue restart failed\n' >&2
            sv -w 180 restart "$PREFIX/var/service/shopee-scheduler" || printf 'Rollback scheduler restart failed\n' >&2
            bash "$ops/smoke-test.sh" http://127.0.0.1:8080 || printf 'Rollback origin health check failed\n' >&2
            bash "$ops/smoke-test.sh" https://hoantienshopee.online || printf 'Rollback public health check failed\n' >&2
        else
            sv -w 30 down "$php_fpm" "${workers[@]}" || printf 'Unable to stop services after failed activation\n' >&2
            printf 'No compatible release is available for automatic rollback\n' >&2
        fi
    fi
    exit "$status"
}
trap recover EXIT
activate "$release"
# Caddy resolves the document-root symlink for PHP-FPM.
sv -w 30 up "$php_fpm"
bash "$ops/smoke-test.sh" http://127.0.0.1:8080
# The Termux scheduler can be mid schedule:run tick on TERM; give it a
# longer window than the queue worker before declaring activation failed.
sv -w 30 restart "$PREFIX/var/service/shopee-queue"
sv -w 180 restart "$PREFIX/var/service/shopee-scheduler"
bash "$ops/smoke-test.sh" https://hoantienshopee.online
trap - EXIT
printf 'Active release: %s\n' "$target"
