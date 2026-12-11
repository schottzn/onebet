#!/bin/sh
set -e
cd /var/www/html
echo "Warte auf WordPress-Dateien und Datenbank ..."
until [ -f wp-config.php ] && wp db check --quiet >/dev/null 2>&1; do sleep 3; done

if ! wp core is-installed 2>/dev/null; then
  wp core install --url="$SITE_URL" --title="onebet" \
    --admin_user="$ADMIN_USER" --admin_password="$ADMIN_PASSWORD" \
    --admin_email="$ADMIN_EMAIL" --skip-email
  wp language core install de_DE --activate || true
  wp option update users_can_register 1
  wp option update default_role subscriber
  wp option update blogdescription "Die Tipprunde"
  wp rewrite structure '/%postname%/' --hard || wp rewrite structure '/%postname%/'
fi

wp theme activate onebet-theme
wp plugin activate onebet
echo "onebet ist eingerichtet: $SITE_URL"
