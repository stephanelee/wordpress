#!/usr/bin/env bash
set -euo pipefail

wp=(wp --path="${WP_SITE:?}" --no-color)
"${wp[@]}" plugin install plugin-check --activate
checker="$WP_SITE/wp-content/plugins/plugin-check/cli.php"
# Plugin Check exits successfully even when the scan reports findings.
result=$("${wp[@]}" --require="$checker" plugin check "$PLUGIN" --categories=plugin_repo --format=strict-json)
if [[ "$result" == 'Success: Checks complete. No errors found.' ]]; then
    echo "$result"
else
    echo "$result"
    exit 1
fi
"${wp[@]}" plugin deactivate plugin-check
