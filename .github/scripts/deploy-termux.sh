#!/usr/bin/env bash
set -euo pipefail
umask 077

release_id="$1"
[[ "$release_id" =~ ^[0-9]+-[0-9]+-[a-f0-9]{40}$ ]]
app="$HOME/apps/shopee-aff-web"
release="$app/releases/$release_id"
exec 9>"$app/.deploy.lock"
flock -n 9
test -s "$app/.env"
test -s "$release/public/build/manifest.json"
mkdir -p "$app"/storage/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,logs}
cd "$release"
ln -sfnT "$app/.env" .env
ln -sfnT "$app/storage" storage

composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
composer check-platform-reqs --no-dev
php artisan storage:link --no-interaction
if [[ -L "$app/current" ]]; then
    bash "$release/ops/backup-database.sh" "$app/current" "$release_id"
else
    bash "$release/ops/backup-database.sh" "$release" "$release_id"
fi
previous="$(readlink "$app/current" || true)"
# An existing active release is eligible for code rollback.
if [[ -n "$previous" ]]; then touch "$previous/.deployed"; fi
# Keep a stable copy for maintenance even after rolling back to a legacy release.
mkdir -p "$app/ops"
cp "$release/ops/"* "$app/ops/"
chmod 600 "$app/ops/"*
bank_migration="database/migrations/2026_12_12_232048_encrypt_bank_details_and_track_changes.php"
if [[ -f "$release/$bank_migration" && ( -z "$previous" || ! -f "$previous/$bank_migration" ) ]]; then
    ( cd "$app"; sha256sum --check --status backup-restore-recipient.sha256 ) || {
        printf 'A restore drill is required for the configured backup recipient before bank encryption\n' >&2
        exit 1
    }
    services=("$PREFIX/var/service/php-fpm" "$PREFIX/var/service/shopee-queue" "$PREFIX/var/service/shopee-scheduler")
    if ! sv -w 60 down "${services[@]}" || ! bash "$release/ops/backup-database.sh" "${previous:-$release}" "$release_id-quiesced"; then
        if [[ -n "$previous" && ! -f "$app/.encrypted-bank-release-required" ]]; then
            sv -w 60 up "${services[@]}"
        fi
        exit 1
    fi
    touch "$app/.encrypted-bank-release-required"
fi
telegram_marker="database/migrations/2026_12_15_050000_create_telegram_operations_tables.php"
if [[ -f "$release/$telegram_marker" && ! -f "$app/.telegram-first-release-required" ]]; then
    ( cd "$app"; sha256sum --check --status backup-restore-recipient.sha256 ) || {
        printf 'Telegram First requires a verified backup restore recipient before activation\n' >&2
        exit 1
    }
    # Checks are read-only and run before migration or changing the active release.
    php artisan telegram:readiness --strict --no-interaction
fi
php artisan migrate --force --no-interaction
php artisan db:seed --class=ArticleSeeder --force --no-interaction
php artisan optimize --no-interaction
php artisan seo:send-conversions --validate --no-interaction

bash "$release/ops/activate-release.sh" "$release_id"
# Mark Telegram First irreversible only AFTER activation succeeds so a failed
# initial deploy can still auto-rollback cleanly to the previous release.
if [[ -f "$release/$telegram_marker" ]]; then
    touch "$app/.telegram-first-release-required"
fi

# Atomically update Termux queue worker priority lanes only AFTER activation succeeds.
queue_run="${PREFIX:-}/var/service/shopee-queue/run"
if [[ -n "${PREFIX:-}" && -f "$queue_run" ]]; then
    queue_tmp="$(mktemp "$app/.shopee-queue-run.XXXXXX")"
    cat > "$queue_tmp" <<EOF
#!/data/data/com.termux/files/usr/bin/sh
exec 2>&1
until [ -f "$app/current/artisan" ]; do sleep 3; done
cd "$app/current" || exit 1
exec "${PREFIX}/bin/php" artisan queue:work database --queue=critical,interactions,notifications,bulk,default --sleep=1 --tries=3 --max-time=3600 --memory=128
EOF
    chmod 700 "$queue_tmp"
    mv -f -- "$queue_tmp" "$queue_run"
    if command -v sv >/dev/null 2>&1; then
        sv restart shopee-queue >/dev/null 2>&1 || true
    fi
fi

touch "$release/.deployed"

# Reinstall only on hosts where the LG companion was provisioned. Existing site
# activation must not depend on Shopee login or a third-party session.
if [[ -s "$app/storage/app/private/lg-browser-worker/token" && -f "$release/worker/lg-worker.mjs" ]]; then
    bash "$release/ops/install-lg-browser-worker.sh" "$release/worker" && bash "$release/ops/install-lg-console-proxy.sh" || printf 'Warning: LG worker update failed; verified fallback remains available\n' >&2
fi

# Keep the active release and the four newest other completed releases.
mapfile -t releases < <(find "$app/releases" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %f\n' | sort -nr | cut -d' ' -f2-)
kept=0
for old in "${releases[@]}"; do
    [[ "$old" =~ ^[0-9]+-[0-9]+-[a-f0-9]{40}$ ]] || continue
    [[ "$old" == "$release_id" ]] && continue
    [[ -f "$app/releases/$old/.deployed" ]] || continue
    if (( kept < 4 )); then
        kept=$((kept + 1))
    else
        rm -rf -- "$app/releases/$old"
    fi
done
printf 'Deployed %s\n' "$release_id"
