#!/usr/bin/env bash
set -euo pipefail
umask 077
app="$HOME/apps/shopee-aff-web"
ops="$(cd "$(dirname "$0")" && pwd)"
target="$1"
[[ "$target" =~ ^[0-9]+-[0-9]+-[a-f0-9]{40}$ ]]
release="$app/releases/$target"
test -s "$release/public/build/manifest.json"
test -f "$release/vendor/autoload.php"
test -L "$release/.env"
test -L "$release/storage"
current="$app/current"
previous="$(readlink "$current" || true)"
workers=("$PREFIX/var/service/shopee-queue" "$PREFIX/var/service/shopee-scheduler")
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
        if [[ -n "$previous" ]]; then
            activate "$previous"
            sv -w 30 restart "${workers[@]}" || printf 'Rollback worker restart failed\n' >&2
            bash "$ops/smoke-test.sh" http://127.0.0.1:8080 || printf 'Rollback origin health check failed\n' >&2
            bash "$ops/smoke-test.sh" https://hoantienshopee.online || printf 'Rollback public health check failed\n' >&2
        else
            rm -f -- "$current"
        fi
    fi
    exit "$status"
}
trap recover EXIT
activate "$release"
# Caddy resolves the document-root symlink for PHP-FPM.
bash "$ops/smoke-test.sh" http://127.0.0.1:8080
sv -w 30 restart "${workers[@]}"
bash "$ops/smoke-test.sh" https://hoantienshopee.online
trap - EXIT
printf 'Active release: %s\n' "$target"
