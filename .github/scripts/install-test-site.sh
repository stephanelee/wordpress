#!/usr/bin/env bash
set -euo pipefail

site=$(mktemp -d "${RUNNER_TEMP:?}/orchard-wordpress.XXXXXXXX")
wp core download --version="${WP_VERSION:-7.1.5}" --path="$site"
wp config create --path="$site" --dbname=wordpress --dbuser=orchard --dbpass=disposable \
    --dbhost="127.0.0.1:${DB_PORT:?}" --skip-salts --extra-php <<'PHP'
define( 'DISABLE_WP_CRON', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
PHP
wp core install --path="$site" --url=https://orchard.invalid --title=Orchard \
    --admin_user=fixture --admin_password=disposable --admin_email=fixture@example.test --skip-email
cp -R "plugins/$PLUGIN/src/$PLUGIN" "$site/wp-content/plugins/"
wp --path="$site" plugin activate "$PLUGIN"
echo "WP_SITE=$site" >> "${GITHUB_ENV:?}"
