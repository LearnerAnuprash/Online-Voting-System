#!/usr/bin/env bash
# End-to-end test on a throwaway stack (own project name, ports and volumes).
# FIXTURES must hold test photos of two people, A and B:
#   f_{A,B}_{center,left,right,closer}.jpg   camera frames
#   card_{A,B}.jpg                           a specimen document showing that face
set -euo pipefail
cd "$(dirname "$0")/.."
: "${FIXTURES:?set FIXTURES to the folder with test photos}"
export WEB_PORT=${E2E_PORT:-18090}
export MAIL_PORT=$((WEB_PORT + 1000)) E2E_PROJECT=matdan-e2e-$WEB_PORT
export MATDAN_KEY DB_PASSWORD FACE_SERVICE_TOKEN
MATDAN_KEY=$(openssl rand -base64 32) DB_PASSWORD=$(openssl rand -hex 16) FACE_SERVICE_TOKEN=$(openssl rand -hex 16)
dc() { docker compose -p "$E2E_PROJECT" "$@"; }
trap 'dc down -v >/dev/null 2>&1' EXIT
dc up -d --build --wait db face web >/dev/null 2>&1; dc up -d mail >/dev/null 2>&1
wp() { dc exec -T -u www-data web wp "$@"; }
for _ in $(seq 60); do wp config path >/dev/null 2>&1 && break; sleep 1; done
wp core install --url=http://localhost:$WEB_PORT --title=Test --admin_user=boss --admin_password=boss-pass-123 --admin_email=boss@example.test --skip-email >/dev/null
wp option update timezone_string Asia/Kathmandu >/dev/null
wp rewrite structure '/%postname%/' >/dev/null
wp theme activate matdan-portal >/dev/null; wp plugin activate matdan >/dev/null
wp matdan demo >/dev/null
wp matdan demo-voter 90000000001 'Named Demo' --email=named@matdan.example --password='Short@12' >/dev/null
node "${TEST_SCRIPT:-tests/e2e.mjs}"
