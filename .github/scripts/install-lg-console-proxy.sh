#!/usr/bin/env bash
set -euo pipefail
umask 077
config="$HOME/.config/shopee-vps/Caddyfile"
test -s "$config"
verify_proxy() {
    local code websocket_key
    websocket_key="$(openssl rand -base64 16)"
    code="$(curl -sS --max-time 8 -o /dev/null -w '%{http_code}' -H 'Host: hoantienshopee.online' -H 'Origin: https://hoantienshopee.online' -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' -H "Sec-WebSocket-Key: $websocket_key" -H 'X-Shopee-Console-Grant: invalid' http://127.0.0.1:8080/admin/shopee-worker-console/socket)"
    [[ "$code" == 302 || "$code" == 401 || "$code" == 403 ]]
}
if grep -q 'BEGIN SHOPEE LG CONSOLE' "$config"; then verify_proxy; exit 0; fi
# Only patch the known loopback site block. Never overwrite an unknown layout.
[[ "$(grep -cx ':8080 {' "$config")" == 1 ]]
tmp="$(mktemp "$config.console.XXXXXX")"
backup="$(mktemp "$config.backup.XXXXXX")"
trap 'rm -f "$tmp" "$backup"' EXIT
cp "$config" "$backup"
python - "$config" "$tmp" <<'PY'
import sys
from pathlib import Path
p, out = map(Path, sys.argv[1:])
s = p.read_text()
block = """
    # BEGIN SHOPEE LG CONSOLE
    route /admin/shopee-worker-console/socket {
        request_header -X-Shopee-Console-Grant
        forward_auth 127.0.0.1:8080 {
            uri /admin/shopee-worker-console/authorize
            copy_headers X-Shopee-Console-Grant
        }
        reverse_proxy 127.0.0.1:8767 {
            header_up -Cookie
            header_up -Authorization
        }
    }
    # END SHOPEE LG CONSOLE
"""
out.write_text(s.replace(":8080 {\n", ":8080 {\n"+block, 1))
PY
caddy validate --config "$tmp" --adapter caddyfile
mv "$tmp" "$config"
if ! sv -w 20 restart "$PREFIX/var/service/caddy" || ! curl -fsS --max-time 10 -o /dev/null -H 'Host: hoantienshopee.online' http://127.0.0.1:8080/ || ! verify_proxy; then
    cp "$backup" "$config"
    sv -w 20 restart "$PREFIX/var/service/caddy"
    exit 1
fi
