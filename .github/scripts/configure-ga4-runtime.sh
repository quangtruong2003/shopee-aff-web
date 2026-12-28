#!/usr/bin/env bash
set -euo pipefail
umask 077

enabled="$1"
measurement_id="${2:-}"
doh="${3:-false}"
product_sync="${4:-false}"
[[ "$enabled" =~ ^(true|false)$ ]]
[[ "$doh" =~ ^(true|false)$ ]]
[[ "$product_sync" =~ ^(true|false)$ ]]
if [[ "$enabled" == true ]]; then
    [[ "$measurement_id" =~ ^G-[A-Z0-9]{4,20}$ ]]
else
    measurement_id=""
fi

app="$HOME/apps/shopee-aff-web"
test -s "$app/.env"
exec 9>"$app/.deploy.lock"
flock -w 60 9
tmp="$(mktemp "$app/.ga4-config.XXXXXX")"
trap 'rm -f -- "$tmp"' EXIT
awk '!/^(GA4_ENABLED|GA4_MEASUREMENT_ID|GA4_DNS_OVER_HTTPS|SEO_PRODUCT_SYNC_ENABLED)=/' "$app/.env" > "$tmp"
printf '\nGA4_ENABLED=%s\nGA4_MEASUREMENT_ID=%s\nGA4_DNS_OVER_HTTPS=%s\nSEO_PRODUCT_SYNC_ENABLED=%s\n' "$enabled" "$measurement_id" "$doh" "$product_sync" >> "$tmp"
chmod 600 "$tmp"
mv -f -- "$tmp" "$app/.env"
printf 'GA4 and SEO runtime settings configured.\n'
