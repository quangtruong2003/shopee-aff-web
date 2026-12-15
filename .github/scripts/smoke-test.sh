#!/usr/bin/env bash
set -euo pipefail
base="${1:-https://hoantienshopee.online}"
for path in /up /login / /telegram/mini-app; do
    code="$(curl --silent --show-error --max-time 15 --retry 2 --output /dev/null --write-out '%{http_code}' "$base$path")"
    [[ "$code" == 200 ]] || { printf 'Smoke test failed: %s (%s)\n' "$path" "$code" >&2; exit 1; }
done
webhook_code="$(curl --silent --show-error --max-time 15 --retry 2 -X POST -H 'Content-Type: application/json' -d '{}' --output /dev/null --write-out '%{http_code}' "$base/api/telegram/webhook")"
[[ "$webhook_code" == 403 ]] || { printf 'Smoke test failed: /api/telegram/webhook without secret returned %s (expected 403)\n' "$webhook_code" >&2; exit 1; }
mini_account_code="$(curl --silent --show-error --max-time 15 --retry 2 -H 'Accept: application/json' --output /dev/null --write-out '%{http_code}' "$base/api/telegram/mini-app/account")"
[[ "$mini_account_code" == 401 || "$mini_account_code" == 503 ]] || { printf 'Smoke test failed: /api/telegram/mini-app/account without token returned %s (expected 401/503)\n' "$mini_account_code" >&2; exit 1; }
html="$(curl --fail --silent --show-error --max-time 15 -H 'Cache-Control: no-cache' "$base/login")"
mapfile -t assets < <(printf '%s' "$html" | grep -oE '/build/assets/[^" ]+\.(css|js)' | sort -u)
(( ${#assets[@]} > 0 ))
for asset in "${assets[@]}"; do
    type="$(curl --fail --silent --show-error --max-time 15 --output /dev/null --write-out '%{content_type}' "$base$asset")"
    [[ "$type" == *css* || "$type" == *javascript* ]] || { printf 'Unexpected asset content type: %s\n' "$type" >&2; exit 1; }
done
printf 'Smoke tests passed: %s (%s assets)\n' "$base" "${#assets[@]}"
