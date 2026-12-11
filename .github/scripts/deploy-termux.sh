#!/usr/bin/env bash
set -euo pipefail
umask 077

release_id="$1"
[[ "$release_id" =~ ^[0-9]+-[0-9]+-[a-f0-9]{40}$ ]]

app="$HOME/apps/shopee-aff-web"
release="$app/releases/$release_id"
current="$app/current"
next_link="$app/.current-$release_id"
service_dir="$PREFIX/var/service"
workers=("$service_dir/shopee-queue" "$service_dir/shopee-scheduler")

exec 9>"$app/.deploy.lock"
flock -n 9

test -s "$app/.env"
test -s "$release/public/build/manifest.json"
mkdir -p "$app"/storage/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,logs}
cd "$release"
ln -s "$app/.env" .env
ln -s "$app/storage" storage

composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
php artisan storage:link --no-interaction
php artisan migrate --force --no-interaction
php artisan optimize --no-interaction

activate() {
    ln -s "$1" "$next_link"
    mv -Tf "$next_link" "$current"
}

previous="$(readlink "$current" || true)"
activate "$release"

rollback() {
    status=$?
    if (( status == 0 )); then
        return
    fi

    if [[ -n "$previous" ]]; then
        activate "$previous"
        sv -w 30 restart "${workers[@]}" || true
    else
        rm -- "$current"
    fi
}
trap rollback EXIT

for path in up login; do
    curl --fail --silent --show-error --max-time 10 --retry 2 \
        --output /dev/null "http://127.0.0.1:8080/$path"
done
sv -w 30 restart "${workers[@]}"
trap - EXIT

# Keep the active release and its predecessor. Database and storage are shared.
for old_release in "$app"/releases/*; do
    if [[ "${old_release##*/}" =~ ^[0-9]+-[0-9]+-[a-f0-9]{40}$ && "$old_release" != "$release" && "$old_release" != "$previous" ]]; then
        rm -rf -- "$old_release"
    fi
done

printf 'Deployed %s\n' "$release_id"
