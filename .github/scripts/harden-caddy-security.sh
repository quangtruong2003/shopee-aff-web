#!/usr/bin/env bash
set -euo pipefail
umask 077
config="$HOME/.config/shopee-vps/Caddyfile"
test -s "$config"
verify_edge() {
    local code
    curl -fsS --max-time 10 -o /dev/null -H 'Host: hoantienshopee.online' http://127.0.0.1:8080/ || return 1
    curl -fsS --max-time 10 -o /dev/null -H 'Host: hoantienshopee.online' http://127.0.0.1:8080/login || return 1
    for blocked in /.htaccess /.env /build/manifest.json /build/fonts-manifest.json; do
        code="$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' -H 'Host: hoantienshopee.online' "http://127.0.0.1:8080${blocked}")"
        [[ "$code" == 404 ]] || return 1
    done
}
if grep -q '^    # BEGIN SECURITY HARDENING$' "$config"; then verify_edge; exit 0; fi
tmp="$(mktemp "$config.security.XXXXXX")"
backup="$(mktemp "$config.backup.XXXXXX")"
trap 'rm -f "$tmp" "$backup"' EXIT
cp -- "$config" "$backup"
CONFIG_PATH="$config" OUTPUT_PATH="$tmp" php <<'PHP'
<?php
$source = getenv('CONFIG_PATH');
$output = getenv('OUTPUT_PATH');
$text = file_get_contents($source);
if ($text === false) {
    fwrite(STDERR, "Unable to read Caddyfile\n");
    exit(1);
}
$normalized = str_replace(["\r\n", "\r"], "\n", $text);
if (preg_match_all('/^:8080 \{[ \t]*$/m', $normalized) !== 1) {
    fwrite(STDERR, "Expected exactly one :8080 site block\n");
    exit(1);
}
$block = <<<'BLOCK'
    # BEGIN SECURITY HARDENING
    @security_dotfiles {
        path_regexp /\.
        not path /.well-known /.well-known/*
    }
    respond @security_dotfiles 404
    @security_vite_manifest path_regexp ^/build/[^/]+[.]json$
    respond @security_vite_manifest 404
    @security_vite_hot path /build/hot
    respond @security_vite_hot 404
    # END SECURITY HARDENING

BLOCK;
$patched = preg_replace_callback(
    '/^:8080 \{[ \t]*$/m',
    static fn (): string => ":8080 {\n".$block,
    $normalized,
    1,
);
if ($patched === null || file_put_contents($output, $patched) === false) {
    fwrite(STDERR, "Unable to write patched Caddyfile\n");
    exit(1);
}
PHP
caddy validate --config "$tmp" --adapter caddyfile
mv "$tmp" "$config"
if ! sv -w 20 restart "$PREFIX/var/service/caddy" || ! verify_edge; then
    cp -- "$backup" "$config"
    sv -w 20 restart "$PREFIX/var/service/caddy"
    exit 1
fi
