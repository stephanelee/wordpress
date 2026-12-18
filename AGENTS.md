# AGENTS.md

Instructions for agents working in the Orchard WordPress plugins repository.

## Repository layout

- `plugins/orchard-page-cache/` — disk-backed public page cache for single-site WordPress 6.9+ and PHP 7.4+. `src/orchard-page-cache/` is the shipped plugin source; `releases/` holds the current and previous installable ZIPs; `tests/` holds standalone and disposable-site checks.
- `plugins/orchard-object-cache/` — persistent Redis object cache using PhpRedis 5.3+ and Redis 6.0+; WordPress 6.9+, PHP 8.0+. Same `src/`, `releases/`, `tests/` layout. CI exercises Redis 6.2 on WordPress 6.9/PHP 8.0 (including a PhpRedis 5.3.7 job) and Redis 7.4 on the WordPress 7.2 matrix.
- `README.md` and `RELEASING.md` — installation summary and release runbook.
- `.github/workflows/plugin-checks.yml` — coding standards, JavaScript/Lua tests, and disposable WordPress integration suites.
- `.github/workflows/plugin-release.yml` and `.github/scripts/plugin-release.py` — release candidate preparation and publication.
- `phpcs.xml.dist` and `composer.json` — WordPress coding standards configuration.

## Ground rules

- Do not bump plugin versions, stable tags, changelogs, download links or `ORCHARD_CACHE_RELEASE` (Page Cache `request.php`) outside a release PR. The release script updates all of them together.
- Never hand-edit files in `plugins/*/releases/`. Candidate ZIPs are reproducible artefacts produced by `plugin-release.py` from tracked `src/` files. The prepare step keeps the previous release ZIP and removes older superseded ZIPs for the plugin being released; verification enforces this. If source changes are needed on a release branch, commit them there and run `python3 .github/scripts/plugin-release.py repack <plugin> <version>`.
- `src/` is the source of truth. The plugin folder installed by WordPress is the contents of `src/<slug>/`, not the repository `plugins/<slug>/` directory.
- Maintain compatibility with the plugin's minimum PHP version: Page Cache must remain PHP 7.4 compatible; Object Cache requires PHP 8.0+.
- Follow the WordPress coding and security rules enforced by `composer lint` (`phpcs.xml.dist`: Security, PreparedSQL, I18n and selected whitespace rules, not the full WPCS suite). Match the surrounding file's style, tabs and escaping/prepared-SQL conventions.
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

The full integration matrix runs in `Orchard plugin checks` on pull requests and pushes to `main` when changes touch `plugins/*/src/**`; documentation-only changes skip the heavy jobs while still reporting a successful **Orchard CI** check. Manual `workflow_dispatch` runs unconditional full checks. The required status check is **Orchard CI**. It tests both plugins on WordPress 7.2 with PHP 8.3 and 8.6, and tests Page Cache on WordPress 6.9/PHP 7.4 and Object Cache on WordPress 6.9/PHP 8.0. Object Cache also runs a PHP 8.0/PhpRedis 5.3.7 job against Redis 6.2, while the default matrix uses Redis 7.4. The PHP 8.3 jobs also run the WordPress.org Plugin Check directory checks.

Standalone PHP suites require the disposable-runner setup in `.github/scripts/install-test-site.sh`. Reproducing it locally requires:

- PHP CLI and `php-cgi` on `PATH` (the Python delivery/freshness suites invoke `php-cgi`), WP-CLI, Python 3 and Node.
- A MariaDB/MySQL server on `127.0.0.1:$DB_PORT` with database `wordpress`, user `orchard` and password `disposable`, as configured by `.github/scripts/install-test-site.sh`.
- `PLUGIN` (for example `orchard-page-cache`), `RUNNER_TEMP`, `GITHUB_ENV` (path to a writable file), `DB_PORT` and `ORCHARD_TEST_SITE=disposable`.
- `campaign-rules.php` refuses to run if `ORCHARD_CF_API_TOKEN` is defined in WordPress configuration; it defines its own offline fixture constants.

For example:

```sh
export ORCHARD_TEST_SITE=disposable
export PLUGIN=orchard-page-cache RUNNER_TEMP=/tmp GITHUB_ENV=/tmp/orchard-github-env DB_PORT=3306
: > "$GITHUB_ENV"
bash .github/scripts/install-test-site.sh
export WP_SITE="$(sed -n 's/^WP_SITE=//p' "$GITHUB_ENV")"
wp --path="$WP_SITE" eval-file plugins/orchard-page-cache/tests/review-regressions.php
wp --path="$WP_SITE" eval-file plugins/orchard-page-cache/tests/campaign-rules.php
python3 plugins/orchard-page-cache/tests/delivery-regressions.py "$WP_SITE"
python3 plugins/orchard-page-cache/tests/freshness.py "$WP_SITE"
```

## Page Cache implementation notes

- Key files (not exhaustive): entry point and settings in `orchard-page-cache.php`, `settings.php`, `maintenance.php`; delivery and output buffering in `delivery.php` (render observation, publication checks, media optimisation); invalidation hooks in `changes.php` (post/term/comment/user changes and meta serials) and `jobs.php` (dependency lookup, URL revision updates, purge/warm queues); early delivery in `drop-ins/advanced-cache.php`, `early.php`, `verified-early.php`, `fast-reader.php`, `bootstrap-reader.php`, `request.php`; storage in `disk-store.php`, `storage.php`, `metadata.php`; Cloudflare integration in `integrations.php`, `cloudflare-status.php`; supporting files `guest.php`, `guide.php`, `images.php`, `uninstall.php`.
- Invalidation and dependency hooks live in `changes.php`; dependency lookup, child prefixes and queues live in `jobs.php`.

When changing invalidation or dependency behaviour:

- Register and resolve dependency keys consistently with `orchard_page_cache_child_prefix()` in `jobs.php` and meta serial rotation in `changes.php`.
- Fence in-flight renders by rotating the `render` serial in `orchard_page_cache_invalidate_urls()`; every call site of `orchard_page_cache_rotate_meta_serial()` must fall back to `orchard_page_cache_invalidate()` when the write fails.
- Add a regression test to `tests/review-regressions.php` or `tests/freshness.py` covering the changed path (including excluded sources, term recounts and overlapping renders where relevant).
- Keep the fast/bootstrap reader's pinned Object Cache file hashes in `object-pins.php` current when changing the reviewed Orchard Object Cache loader or runtime files that Page Cache may execute early.

## Object Cache implementation notes

- Main files: `orchard-object-cache.php`, `plugin.php`, `cache.php`, `cache.lua`, `connection.php`, `storage.php`, `api.php`, `bootstrap.php`, `settings.php`, `drop-in.php`, `uninstall.php`.
- `cache.lua` is exercised by `tests/lua.lua`; the PHP integration suite is `tests/wordpress.php`, with `tests/network-admin.php` for multisite and `tests/drop-in-ownership.php` for drop-in checks.
- Keep Redis key namespacing, ACL rules documented in `plugins/orchard-object-cache/src/orchard-object-cache/docs/operations.md` and cache-size measurement (`cache-size.js` and tests) in sync when changing Redis access patterns.
- Page Cache's fast/bootstrap readers pin SHA-256 hashes of Object Cache's `drop-in.php` loader and `api.php`, `bootstrap.php`, `cache.php`, `storage.php` and `connection.php` runtime files in `plugins/orchard-page-cache/src/orchard-page-cache/object-pins.php`. Editing any of those Object Cache files requires updating those pins; no automated test currently enforces the pins.

## Release process

Follow `RELEASING.md`. In short:

1. Merge ordinary feature/fix PRs to `main` after CI passes; do not version-bump them.
2. To ship a release, run **Actions → Plugin release → Run workflow** on `main` for one plugin, a new `major.minor.patch` version and user-facing changelog notes (no `=` section headings).
3. The workflow creates branch `release/<plugin>/<version>` with the candidate ZIP, version bumps, changelog, readme/POT/README download links and the `ORCHARD_CACHE_RELEASE` update (Page Cache). Open a PR from that branch to `main`.
4. Wait for the release PR's **Orchard CI** check, which verifies the ZIP matches tracked source and tests an upgrade from the previous release. Download the candidate ZIP from the **Download the candidate ZIP** link in the release PR's checks summary, compare its SHA-256 with the value shown there, and test it on staging where credentials are available. If plugin source changes are needed, commit them on the release branch and run `python3 .github/scripts/plugin-release.py repack <plugin> <version>`, then commit the corrected ZIP and rerun CI.
5. Merge the release PR. The `publish` job verifies the tested ZIP against the merge commit and publishes the GitHub Release and tag (`<plugin>/v<version>`). Closing a release PR without merging cancels publication.

Use pull requests for repository changes. Do not push directly to `main` without explicit instruction. PR and commit titles on `main` are sentence-case summaries with the PR number appended on squash merge; release commits are generated as `Release <plugin> <version>` by the workflow.

## Production notes

- Production and staging sites are managed outside this repository. Do not alter them, purge Cloudflare caches, upload files or run WP-CLI writes unless the user explicitly asks.
- The Page Cache must never be tested for failure fallbacks on production sites with Cloudflare edge caching enabled: a forced full invalidation purges the entire Cloudflare zone. Use a disposable site or staging for failure-injection tests.
- Production files may be installed under `wp-content/plugins/<slug>/` with the contents of `src/<slug>/`; use the release ZIP or verified source files and record backups before any explicit deployment.
