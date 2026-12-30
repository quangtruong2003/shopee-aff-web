#!/usr/bin/env bash
set -euo pipefail
umask 077
app="$HOME/apps/shopee-aff-web"
root="$app/storage/app/private/lg-browser-worker"
source_dir="$1"
test -f "$source_dir/lg-worker.mjs"
mkdir -p "$root/runtime"
chmod 700 "$root" "$root/runtime"
# This token is created on LG only and never printed or sent to a third party.
if [[ ! -s "$root/token" ]]; then
    tmp="$(mktemp "$root/.token.XXXXXX")"
    openssl rand -hex 32 > "$tmp"
    chmod 600 "$tmp"
    mv "$tmp" "$root/token"
fi
changed=0
command -v Xvnc >/dev/null
for file in lg-worker.mjs lg-page.mjs auto-ui.mjs lg-console.mjs lg-conversions.mjs lg-portal-api.mjs; do
    if ! cmp -s "$source_dir/$file" "$root/runtime/$file"; then
        install -m 600 "$source_dir/$file" "$root/runtime/$file.new"
        mv "$root/runtime/$file.new" "$root/runtime/$file"
        changed=1
    fi
done
if ! cmp -s "$source_dir/lg-runtime/package-lock.json" "$root/runtime/package-lock.json" || [[ ! -f "$root/runtime/node_modules/puppeteer-core/package.json" ]]; then
    install -m 600 "$source_dir/lg-runtime/package.json" "$root/runtime/package.json"
    install -m 600 "$source_dir/lg-runtime/package-lock.json" "$root/runtime/package-lock.json"
    (cd "$root/runtime"; npm ci --ignore-scripts --no-audit --no-fund)
    changed=1
fi
service="$PREFIX/var/service/shopee-browser-lg"
mkdir -p "$service"
[[ -f "$service/run" ]] || changed=1
cat > "$service/run.new" <<EOF
#!$PREFIX/bin/sh
exec 2>&1
export SHOPEE_LG_ROOT="$root"
exec "$PREFIX/bin/node" "$root/runtime/lg-worker.mjs"
EOF
chmod 700 "$service/run.new"
mv "$service/run.new" "$service/run"
mkdir -p "$service/log"
cat > "$service/log/run.new" <<EOF
#!$PREFIX/bin/sh
mkdir -p "$root/log"
exec "$PREFIX/bin/svlogd" -tt "$root/log"
EOF
chmod 700 "$service/log/run.new"
mv "$service/log/run.new" "$service/log/run"
if [[ -f "$service/down" ]]; then
    echo 'LG worker service is explicitly disabled; retaining down state.'
else
    for i in 1 2 3 4 5 6 7 8 9 10; do
        [[ ! -p "$service/supervise/ok" ]] || break
        sleep 1
    done
    if [[ "$changed" == 1 ]]; then
        sv -w 15 restart "$service" || sv -w 15 up "$service"
    else
        sv -w 15 up "$service"
    fi
    for i in 1 2 3 4 5 6 7 8 9 10; do
        code="$(curl -s --max-time 2 -o /dev/null -w '%{http_code}' http://127.0.0.1:8767/health || true)"
        [[ "$code" != 401 ]] || { echo 'LG worker private listener ready'; exit 0; }
        sleep 1
    done
    echo 'LG worker private listener unavailable' >&2
    exit 1
fi
