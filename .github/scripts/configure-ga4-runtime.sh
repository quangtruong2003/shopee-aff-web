#!/usr/bin/env bash
set -euo pipefail
umask 077

enabled="$1"
measurement_id="$2"
doh="$3"
[[ "$enabled" == true ]]
[[ "$measurement_id" =~ ^G-[A-Z0-9]{4,20}$ ]]
[[ "$doh" =~ ^(true|false)$ ]]

app="$HOME/apps/shopee-aff-web"
test -s "$app/.env"
exec 9>"$app/.deploy.lock"
flock -w 60 9
tmp="$(mktemp "$app/.ga4-config.XXXXXX")"
trap 'rm -f -- "$tmp"' EXIT
awk '!/^(GA4_ENABLED|GA4_MEASUREMENT_ID|GA4_DNS_OVER_HTTPS)=/' "$app/.env" > "$tmp"
printf '\nGA4_ENABLED=%s\nGA4_MEASUREMENT_ID=%s\nGA4_DNS_OVER_HTTPS=%s\n' "$enabled" "$measurement_id" "$doh" >> "$tmp"
chmod 600 "$tmp"
mv -f -- "$tmp" "$app/.env"
printf 'GA4 runtime settings configured.\n'
