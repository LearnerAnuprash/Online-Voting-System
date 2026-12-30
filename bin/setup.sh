#!/usr/bin/env bash
# Build, start and configure the portal. Safe to run again.
#   bin/setup.sh          empty portal
#   bin/setup.sh --demo   also add a fictional election and voter roll
set -euo pipefail
cd "$(dirname "$0")/.."

if [ ! -f .env ]; then
  umask 077
  sed -e "s|^MATDAN_KEY=.*|MATDAN_KEY=$(openssl rand -base64 32)|" \
      -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 24)|" \
      -e "s|^FACE_SERVICE_TOKEN=.*|FACE_SERVICE_TOKEN=$(openssl rand -hex 24)|" .env.example > .env
  echo "Created .env. Back up MATDAN_KEY separately from the database."
fi
SITE_URL=$(sed -n 's/^SITE_URL=//p' .env)

docker compose up -d --build --wait db face
docker compose up -d web mail
wp() { docker compose exec -T -u www-data web wp "$@"; }

for _ in $(seq 60); do wp config path >/dev/null 2>&1 && break; sleep 1; done
if ! wp core is-installed 2>/dev/null; then
  PASS=$(openssl rand -base64 18)
  wp core install --url="$SITE_URL" --title="Online Voting Portal" --admin_user=election_admin \
     --admin_password="$PASS" --admin_email=admin@matdan.example --skip-email
  wp option update timezone_string Asia/Kathmandu
  wp option update blog_public 0
  wp option update default_comment_status closed
  wp option update users_can_register 0
  wp rewrite structure '/%postname%/' --hard
  wp post delete 1 2 3 --force || true
  wp theme activate matdan-portal
  wp plugin activate matdan
  FRONT=$(wp post create --post_type=page --post_status=publish --post_title=Home --porcelain)
  wp option update show_on_front page
  wp option update page_on_front "$FRONT"
  echo; echo "Admin user: election_admin"; echo "Admin password (shown once): $PASS"
fi
if [ "${1:-}" = "--demo" ]; then wp matdan demo; fi
echo "Portal: $SITE_URL   Admin: $SITE_URL/wp-admin   Dev inbox: http://localhost:$(sed -n 's/^MAIL_PORT=//p' .env)"
