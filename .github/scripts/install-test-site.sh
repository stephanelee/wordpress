#!/usr/bin/env bash
set -euo pipefail

mode=${1:-fresh}
db_prefix=wp_
if [[ $mode == upgrade ]]; then db_prefix=orchard_upgrade_; fi
site=$(mktemp -d "${RUNNER_TEMP:?}/orchard-wordpress.XXXXXXXX")
wp core download --version="${WP_VERSION:-7.1.5}" --path="$site"
wp config create --path="$site" --dbname=wordpress --dbprefix="$db_prefix" --dbuser=orchard --dbpass=disposable \
    --dbhost="127.0.0.1:${DB_PORT:?}" --skip-salts --extra-php <<'PHP'
define( 'DISABLE_WP_CRON', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
PHP
wp core install --path="$site" --url=https://orchard.invalid --title=Orchard \
    --admin_user=fixture --admin_password=disposable --admin_email=fixture@example.test --skip-email
if [[ ${WP_VERSION:-} == 6.9 ]]; then
    wp config set WP_DEBUG true --raw --path="$site"
    wp config set WP_DEBUG_LOG true --raw --path="$site"
    wp config set WP_DEBUG_DISPLAY false --raw --path="$site"
fi
if [[ ${RELEASE_BRANCH:-} == "release/$PLUGIN/"* ]]; then
    version=${RELEASE_BRANCH#"release/$PLUGIN/"}
    releases="plugins/$PLUGIN/releases"
    zip="$PWD/$releases/$PLUGIN-$version.zip"
    if [[ $mode == upgrade ]]; then
        previous=$(git show "$RELEASE_BASE:plugins/$PLUGIN/src/$PLUGIN/readme.txt" | sed -n 's/^Stable tag: //p')
        previous_zip="$releases/$PLUGIN-$previous.zip"
        # Install the actual previous release from the base commit.
        git show "$RELEASE_BASE:$previous_zip" > "$RUNNER_TEMP/previous.zip"
        wp --path="$site" plugin install "$RUNNER_TEMP/previous.zip" --activate
        if [[ $PLUGIN == orchard-page-cache ]]; then
            wp --path="$site" eval '$s=orchard_page_cache_settings(); $s["warm_batch"]=6; update_option("orchard_page_cache_settings",$s);'
        else
            wp --path="$site" option update orchard_object_cache_analytics 0
        fi
        wp --path="$site" plugin install "$zip" --force
        wp --path="$site" plugin is-active "$PLUGIN"
        if [[ $PLUGIN == orchard-page-cache ]]; then
            wp --path="$site" eval 'if (orchard_page_cache_settings()["warm_batch"] !== 6 || get_option("orchard_pc_release") !== ORCHARD_CACHE_RELEASE) WP_CLI::error("Page Cache upgrade failed");'
        else
            test "$(wp --path="$site" option get orchard_object_cache_analytics)" = 0
            wp --path="$site" orchard-cache health
        fi
    else
        wp --path="$site" plugin install "$zip" --activate
    fi
    test "$(wp --path="$site" plugin get "$PLUGIN" --field=version)" = "$version"
else
    cp -R "plugins/$PLUGIN/src/$PLUGIN" "$site/wp-content/plugins/"
    wp --path="$site" plugin activate "$PLUGIN"
fi
if [[ ${WP_VERSION:-} == 6.9 ]]; then
    if [[ $PLUGIN == orchard-page-cache ]]; then
        wp --path="$site" eval 'if (!WP_DEBUG || !function_exists("wp_start_template_enhancement_output_buffer") || !get_option("orchard_pc_index_version")) WP_CLI::error("Activation did not initialize the cache index.");'
    else
        wp --path="$site" orchard-cache health
    fi
    if [[ -s "$site/wp-content/debug.log" ]]; then
        cat "$site/wp-content/debug.log" >&2
        exit 1
    fi
fi
echo "WP_SITE=$site" >> "${GITHUB_ENV:?}"
