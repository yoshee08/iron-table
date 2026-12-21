#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# "test && ok || fail" is safe in this file: ok, warn and fail always succeed.
# shellcheck disable=SC2015
#
# Checks a running installation through its public address (APP_URL in .env).
# Run it after "docker compose up -d", on the server, from any folder.
# It only reads: it changes no data and no settings.
#
# FAIL = something does not work. WARN = it works, but check the setting.
# Exit code: 0 when there is no FAIL.

set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

fails=0
warns=0
ok()   { echo "  OK    $1"; }
fail() { echo "  FAIL  $1"; fails=$((fails + 1)); }
warn() { echo "  WARN  $1"; warns=$((warns + 1)); }

[ -f .env ] || { echo "No .env file. Run ./scripts/setup.sh first."; exit 1; }
# Value of KEY from .env, without quotes.
env_value() { grep "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"; }

url="$(env_value APP_URL)"
url="${url%/}"
scheme="${url%%://*}"
host="${url#*://}"
host="${host%%/*}"
# CI only: a certificate authority file for a test certificate.
curl_tls=()
[ -n "${CA_FILE:-}" ] && curl_tls=(--cacert "$CA_FILE")
get() { curl -sS --max-time 15 "${curl_tls[@]}" "$@"; }

echo "IRon Table check of $url ($(uname -m))"

echo "Services"
running="$(docker compose ps --status running --services 2>/dev/null)"
for service in db app reverb worker scheduler; do
    grep -qx "$service" <<<"$running" && ok "$service is running" || fail "$service is not running (docker compose ps)"
done
bad="$(docker compose ps --format '{{.Service}} {{.Health}}' 2>/dev/null | awk '$2 != "" && $2 != "healthy" {print $1 " (" $2 ")"}')"
[ -z "$bad" ] && ok "No service is unhealthy" || fail "Not healthy: $(paste -sd ' ' <<<"$bad")"

echo "Application"
code="$(get -o /dev/null -w '%{http_code}' "$url/up" 2>/dev/null)"
if [ "$code" = "200" ]; then
    ok "$url/up answers 200"
else
    fail "$url/up answers '$code'. Check APP_URL, DNS and the firewall."
fi

body="$(mktemp)"
headers="$(get -D - -o "$body" "$url/login" 2>/dev/null | tr -d '\r')"
page="$(cat "$body")"
rm -f "$body"
for h in "Content-Security-Policy: default-src 'self'" "X-Content-Type-Options: nosniff" "X-Frame-Options: DENY"; do
    grep -qiF "$h" <<<"$headers" && ok "Header ${h%%:*}" || fail "Missing header: ${h%%:*}"
done

key="$(env_value REVERB_APP_KEY)"
code="$(get -o /dev/null -w '%{http_code}' --http1.1 --max-time 5 \
    -H 'Connection: Upgrade' -H 'Upgrade: websocket' \
    -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: SXJvblRhYmxlQ2hlY2shIQ==' \
    "$url/app/$key?protocol=7&client=js&version=8.4.0" 2>/dev/null)"
# A working upgrade stays open until --max-time, so only the status counts.
[ "$code" = "101" ] && ok "Live updates (WebSocket on /app/*)" || fail "Live updates: WebSocket answers '$code', not 101"

echo "HTTPS"
if [ "$scheme" = "https" ]; then
    # curl checks the certificate against the trusted authorities of this computer.
    if get -o /dev/null "$url/up" 2>/dev/null; then
        ok "The certificate is valid for $host"
    else
        fail "The certificate is not valid: $(get -o /dev/null "$url/up" 2>&1 | head -1)"
    fi
    if command -v openssl >/dev/null; then
        cert="$(openssl s_client -connect "$host:443" -servername "${host%%:*}" </dev/null 2>/dev/null |
            openssl x509 -noout -issuer -enddate 2>/dev/null | paste -sd ' ')"
        [ -n "$cert" ] && echo "        $cert"
    fi
    if [ "$host" = "${host%%:*}" ]; then
        location="$(curl -sS --max-time 15 -o /dev/null -w '%{redirect_url}' "http://$host/login" 2>/dev/null)"
        [ "$location" = "$url/login" ] && ok "HTTP goes to HTTPS" || fail "http://$host/login goes to '$location', not $url/login"
    fi
    grep -i '^set-cookie:.*session=' <<<"$headers" | grep -qi '; secure' &&
        ok "The login cookie is for HTTPS only" || fail "The login cookie has no Secure flag"
    grep -qF "http://$host" <<<"$page" && fail "The login page has http:// links. Set TRUSTED_PROXIES." || ok "The login page has no http:// links"
    [ -n "$(env_value TRUSTED_PROXIES)" ] || warn "TRUSTED_PROXIES is empty. Audit events will show the address of the proxy."
    [ "$(env_value APP_BIND)" = "127.0.0.1" ] || warn "APP_BIND is not 127.0.0.1, so port $(env_value APP_PORT) is open without HTTPS."
else
    case "$host" in
        localhost* | 127.0.0.1*) ok "HTTP on this computer only" ;;
        *) warn "APP_URL is not HTTPS. Passwords cross the network in clear text (spec SEC-11)." ;;
    esac
fi

echo "Settings"
[ -z "$(env_value INITIAL_ADMIN_PASSWORD)" ] && ok "INITIAL_ADMIN_PASSWORD is removed from .env" ||
    warn "INITIAL_ADMIN_PASSWORD is still in .env. Remove it after the first login."
[ "$(env_value APP_DEBUG)" = "true" ] && fail "APP_DEBUG=true shows error details to users" || ok "APP_DEBUG is off"
ls backups/*.tar >/dev/null 2>&1 && ok "A backup exists in backups/" || warn "No backup in backups/. Run ./scripts/backup.sh."

echo ""
if [ "$fails" -eq 0 ]; then
    echo "OK: no failures, $warns warnings."
else
    echo "$fails failures, $warns warnings."
    exit 1
fi
