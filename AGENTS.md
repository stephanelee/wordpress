# AGENTS.md

Instructions for agents working in the Orchard WordPress plugins repository.

## Repository layout

- `plugins/orchard-page-cache/` — disk-backed public page cache for single-site WordPress 6.9+ and PHP 7.4+. `src/orchard-page-cache/` is the shipped plugin source; `releases/` holds the current and previous installable ZIPs; `tests/` holds standalone and disposable-site checks.
- `plugins/orchard-object-cache/` — persistent Redis object cache using PhpRedis 5.3+ and Redis 6.0+; WordPress 6.9+, PHP 8.0+. Same `src/`, `releases/`, `tests/` layout.
- `README.md` and `RELEASING.md` — installation summary and release runbook.
- `.github/workflows/plugin-checks.yml` — coding standards, JavaScript/Lua tests, and disposable WordPress integration suites.
- `.github/workflows/plugin-release.yml` and `.github/scripts/plugin-release.py` — release candidate preparation and publication.
- `phpcs.xml.dist` and `composer.json` — WordPress coding standards configuration.

## Ground rules

- Do not bump plugin versions, stable tags, changelogs, download links or `ORCHARD_CACHE_RELEASE` outside a release PR. The release script updates all of them together.
- Never hand-edit files in `plugins/*/releases/`. Candidate ZIPs are reproducible artefacts produced by `plugin-release.py` from tracked `src/` files. Keep the previous release ZIP and remove only superseded ZIPs for the plugin being released.
- `src/` is the source of truth. The plugin folder installed by WordPress is the contents of `src/<slug>/`, not the repository `plugins/<slug>/` directory.
- Maintain compatibility with the plugin's minimum PHP version: Page Cache must remain PHP 7.4 compatible; Object Cache requires PHP 8.0+.
- Follow WordPress coding standards as enforced by `composer lint` (`phpcs.xml.dist`). Match the surrounding file's style, tabs and escaping/prepared-SQL conventions.
- Use `$wpdb->prepare()` for variable SQL, escape output at the point of printing, and check capabilities, nonces and request methods on admin actions.
- Do not commit secrets, credentials, private paths, personal information or production data. Use placeholders in docs, fixtures and examples.
- Do not run destructive plugin test suites against production or shared staging sites. Tests such as `review-regressions.php`, `campaign-rules.php`, `delivery-regressions.py` and `freshness.py` create posts, terms, users and options and must run on a disposable WordPress site (`ORCHARD_TEST_SITE=disposable`).

## Checks before committing

Run the checks relevant to the files changed:

```sh
# PHP syntax
find plugins/orchard-page-cache/src plugins/orchard-object-cache/src -name '*.php' -print0 | xargs -0 -n 1 php -l

# Coding standards (needs Composer)
composer install
composer lint

# JavaScript
node --test plugins/orchard-object-cache/tests/cache-size.test.js plugins/orchard-object-cache/tests/acl-docs.test.js
node --test plugins/orchard-page-cache/tests/viewport.test.js

# Lua (Object Cache script)
cd plugins/orchard-object-cache && lua5.1 tests/lua.lua
```

The full integration matrix runs in `Orchard plugin checks` on pull requests and pushes to `main` when changes touch `plugins/*/src/**`; documentation-only changes skip the heavy jobs while still reporting a successful **Orchard CI** check. Manual `workflow_dispatch` runs unconditional full checks. The required status check is **Orchard CI**. It tests both plugins on WordPress 7.2 with PHP 8.3 and 8.6, and tests Page Cache on WordPress 6.9/PHP 7.4 and Object Cache on WordPress 6.9/PHP 8.0. The PHP 8.3 jobs also run the WordPress.org Plugin Check directory checks.

Standalone PHP suites can be run against a disposable WordPress install with WP-CLI, for example:

```sh
bash .github/scripts/install-test-site.sh
WP_SITE=/path/to/site
wp --path="$WP_SITE" eval-file plugins/orchard-page-cache/tests/review-regressions.php
wp --path="$WP_SITE" eval-file plugins/orchard-page-cache/tests/campaign-rules.php
python3 plugins/orchard-page-cache/tests/delivery-regressions.py "$WP_SITE"
python3 plugins/orchard-page-cache/tests/freshness.py "$WP_SITE"
```

## Page Cache implementation notes

- Entry point and settings: `orchard-page-cache.php`, `settings.php`, `maintenance.php`.
- Delivery and output buffering: `delivery.php` (render observation, publication checks, media optimisation).
- Invalidation hooks: `changes.php` (post/term/comment/user changes and meta serials) and `jobs.php` (dependency lookup, URL revision updates, purge/warm queues).
- Early delivery: `drop-ins/advanced-cache.php`, `early.php`, `verified-early.php`, `fast-reader.php`, `bootstrap-reader.php`, `request.php`.
- Storage: `disk-store.php`, `storage.php`, `metadata.php`.
- Cloudflare integration and rule ownership: `integrations.php`, `cloudflare-status.php`.

When changing invalidation or dependency behaviour:

- Register and resolve dependency keys consistently with `orchard_page_cache_child_prefix()` and meta serial rotation in `changes.php`.
- Fence in-flight renders by rotating the `render` serial in `orchard_page_cache_invalidate_urls()`; every call site of `orchard_page_cache_rotate_meta_serial()` must fall back to `orchard_page_cache_invalidate()` when the write fails.
- Add a regression test to `tests/review-regressions.php` or `tests/freshness.py` covering the changed path (including excluded sources, term recounts and overlapping renders where relevant).
- Keep the fast/bootstrap reader's pinned Object Cache file hashes in `object-pins.php` current when changing the reviewed Orchard Object Cache loader or runtime files that Page Cache may execute early.

## Object Cache implementation notes

- Main files: `orchard-object-cache.php`, `plugin.php`, `cache.php`, `cache.lua`, `connection.php`, `storage.php`, `settings.php`, `drop-in.php`, `uninstall.php`.
- `cache.lua` is exercised by `tests/lua.lua`; the PHP integration suite is `tests/wordpress.php`, with `tests/network-admin.php` for multisite and `tests/drop-in-ownership.php` for drop-in checks.
- Keep Redis key namespacing, ACL rules documented in `docs/operations.md` and cache-size measurement (`cache-size.js` and tests) in sync when changing Redis access patterns.

## Release process

Follow `RELEASING.md`. In short:

1. Merge ordinary feature/fix PRs to `main` after CI passes; do not version-bump them.
2. To ship a release, run **Actions → Plugin release → Run workflow** on `main` for one plugin, a new `major.minor.patch` version and user-facing changelog notes (no `=` section headings).
3. The workflow creates branch `release/<plugin>/<version>` with the candidate ZIP, version bumps, changelog, readme/POT/README download links and `ORCHARD_CACHE_RELEASE` update. Open a PR from that branch to `main`.
4. Wait for the release PR's **Orchard CI** check, which verifies the ZIP matches tracked source and tests an upgrade from the previous release. Download the candidate ZIP using the checksum from the workflow summary and test it on staging where credentials are available.
5. Merge the release PR. The `publish` job verifies the tested ZIP against the merge commit and publishes the GitHub Release and tag (`<plugin>/v<version>`). Do not close or repurpose a release PR after merging another plugin's changes; keep each release PR scoped to one plugin.

Use pull requests for repository changes. Do not push directly to `main` without explicit instruction. Commit messages follow `<area>: #<ticket>: <summary>` where a ticket exists, wrapped at 78 characters.

## Production notes

- Production and staging sites are managed outside this repository. Do not alter them, purge Cloudflare caches, upload files or run WP-CLI writes unless the user explicitly asks.
- The Page Cache must never be tested for failure fallbacks on production sites with Cloudflare edge caching enabled: a forced full invalidation purges the entire Cloudflare zone. Use a disposable site or staging for failure-injection tests.
- Production files may be installed under `wp-content/plugins/<slug>/` with the contents of `src/<slug>/`; use the release ZIP or verified source files and record backups before any explicit deployment.
