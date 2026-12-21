#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# CI check of the "https" profile. For the host name localhost, the proxy makes its
# own certificate, so this test needs no public DNS record. It then sets HTTP again.

set -euo pipefail
cd "$(dirname "$0")/../.."
# shellcheck source=/dev/null  # checked on its own (.github/ci/lib.sh)
. .github/ci/lib.sh

cp .env .env.http
sed -i -e 's|^APP_URL=.*|APP_URL=https://localhost|' \
    -e 's|^TRUSTED_PROXIES=.*|TRUSTED_PROXIES=*|' \
    -e 's|^COMPOSE_PROFILES=.*|COMPOSE_PROFILES=https|' .env
docker compose up -d --wait --wait-timeout 180

ca="$(mktemp)"
docker compose exec -T https cat /data/caddy/pki/authorities/local/root.crt >"$ca"

echo "1/5 HTTP goes to HTTPS"
location="$(curl -sS -o /dev/null -w '%{redirect_url}' http://localhost/login)"
[ "$location" = "https://localhost/login" ] || { echo "Redirect: $location"; exit 1; }

echo "2/5 Login page with a valid certificate"
page="$(curl -fsS --cacert "$ca" -D "$ca.headers" https://localhost/login)"
if grep -qF 'http://localhost' <<<"$page"; then echo "The page has HTTP links"; exit 1; fi

echo "3/5 The session cookie is for HTTPS only"
grep -i '^set-cookie:.*session=' "$ca.headers" | grep -qi '; secure' || { echo "No secure flag"; exit 1; }

echo "4/5 WebSocket upgrade on /app/* (expect 101)"
code="$(curl -s -o /dev/null -w '%{http_code}' --cacert "$ca" --http1.1 --max-time 5 \
    -H 'Connection: Upgrade' -H 'Upgrade: websocket' \
    -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: SXJvblRhYmxlQ0lUZXN0IQ==' \
    "https://localhost/app/$(env_value REVERB_APP_KEY)?protocol=7&client=js&version=8.4.0" || true)"
[ "$code" = "101" ] || { echo "HTTP status: $code"; exit 1; }

echo "5/5 The proxy removes a false client address"
token="$(sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' <<<"$page" | head -1)"
cookies="$(sed -n 's/^[Ss]et-[Cc]ookie: \([^;]*\);.*/\1/p' "$ca.headers" | paste -sd ';')"
curl -sS -o /dev/null --cacert "$ca" -H "Cookie: $cookies" -H 'X-Forwarded-For: 203.0.113.9' \
    --data-urlencode "_token=$token" -d 'email=ci-https@example.com' -d 'password=wrong' https://localhost/login
[ "$(psql_db "SELECT count(*) FROM audit_events WHERE action = 'login.failed'")" = "1" ]
[ "$(psql_db "SELECT count(*) FROM audit_events WHERE ip = '203.0.113.9'")" = "0" ]

echo "The user check script with HTTPS"
CA_FILE="$ca" ./scripts/check.sh

docker compose stop https
mv .env.http .env
docker compose up -d --wait --wait-timeout 180
echo "OK"
