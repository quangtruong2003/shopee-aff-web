#!/usr/bin/env bash
set -euo pipefail
base="${1:-https://hoantienshopee.online}"
for path in /up /login /; do
    code="$(curl --silent --show-error --max-time 15 --retry 2 --output /dev/null --write-out '%{http_code}' "$base$path")"
    [[ "$code" == 200 ]] || { printf 'Smoke test failed: %s (%s)\n' "$path" "$code" >&2; exit 1; }
done
for secret_path in /.htaccess /.env /build/manifest.json /build/fonts-manifest.json; do
    code="$(curl --silent --show-error --max-time 15 --retry 2 --output /dev/null --write-out '%{http_code}' "$base$secret_path")"
    [[ "$code" == 404 ]] || { printf 'Exposure guard failed: %s (%s)\n' "$secret_path" "$code" >&2; exit 1; }
done
html="$(curl --fail --silent --show-error --max-time 15 -H 'Cache-Control: no-cache' "$base/login")"
mapfile -t assets < <(printf '%s' "$html" | grep -oE '/build/assets/[^" ]+\.(css|js)' | sort -u)
(( ${#assets[@]} > 0 ))
for asset in "${assets[@]}"; do
    type="$(curl --fail --silent --show-error --max-time 15 --output /dev/null --write-out '%{content_type}' "$base$asset")"
    [[ "$type" == *css* || "$type" == *javascript* ]] || { printf 'Unexpected asset content type: %s\n' "$type" >&2; exit 1; }
done
printf 'Smoke tests passed: %s (%s assets)\n' "$base" "${#assets[@]}"
