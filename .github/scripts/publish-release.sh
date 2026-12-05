#!/usr/bin/env bash
set -euo pipefail

if [[ ! $BRANCH =~ ^release/(orchard-page-cache|orchard-object-cache)/([0-9]+\.[0-9]+\.[0-9]+)$ ]]; then
    echo "Invalid release branch: $BRANCH" >&2
    exit 1
fi
plugin=${BASH_REMATCH[1]}
version=${BASH_REMATCH[2]}
asset="plugins/$plugin/releases/$plugin-$version.zip"
tag="$plugin/v$version"
notes="$RUNNER_TEMP/release-notes.txt"
python3 .github/scripts/plugin-release.py verify "$plugin" "$version" --write-notes "$notes"
git fetch --no-tags --depth=1 origin "refs/pull/$PR/head"
test "$(git rev-parse FETCH_HEAD)" = "$HEAD_SHA"
test "$(git rev-parse "$HEAD_SHA:$asset")" = "$(git hash-object "$asset")"
gh pr checks "$PR" --json workflow,name,state |
    jq -e 'any(.[]; .workflow == "Orchard plugin checks" and .name == "Orchard CI" and .state == "SUCCESS")' >/dev/null

# Git rejects an existing tag that points at a different commit.
git push origin "$MERGE_SHA:refs/tags/$tag"
if ! gh release view "$tag" --json isDraft >/dev/null 2>&1; then
    gh release create "$tag" --verify-tag --draft --title "$plugin $version" --notes-file "$notes"
fi
name=${asset##*/}
if ! gh release view "$tag" --json assets | jq -e --arg name "$name" 'any(.assets[]; .name == $name)' >/dev/null; then
    gh release upload "$tag" "$asset"
fi
# A retry may find a partially completed draft. Verify the actual uploaded bytes.
download=$(mktemp -d)
gh release download "$tag" --pattern "$name" --dir "$download"
cmp "$asset" "$download/$name"
if [[ $(gh release view "$tag" --json isDraft --jq '.isDraft') == true ]]; then
    gh release edit "$tag" --draft=false --latest=false
fi
gh release view "$tag" --json url --jq '.url' >> "$GITHUB_STEP_SUMMARY"
