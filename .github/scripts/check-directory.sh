#!/usr/bin/env bash
set -euo pipefail

wp=(wp --path="${WP_SITE:?}" --no-color)
"${wp[@]}" plugin install plugin-check --version=2.2.0 --activate
checker="$WP_SITE/wp-content/plugins/plugin-check/cli.php"
# Plugin Check exits successfully even when the scan reports findings.
result=$("${wp[@]}" --require="$checker" plugin check "$PLUGIN" --categories=plugin_repo --format=strict-json)
if [[ "$result" == 'Success: Checks complete. No errors found.' ]]; then
    echo "$result"
else
    # Map the checker’s plugin-relative filenames to source lines in the pull request.
    jq -r --arg base "plugins/$PLUGIN/src/$PLUGIN/" '
        def escape: tostring | gsub("%"; "%25") | gsub("\r"; "%0D") | gsub("\n"; "%0A");
        def property: escape | gsub(","; "%2C") | gsub(":"; "%3A");
        .[] | "::error file=\(($base + .file) | property),line=\(.line // 1)::\(.message | escape)"
    ' <<< "$result"
    exit 1
fi
"${wp[@]}" plugin deactivate plugin-check
