# WordPress plugins

Both plugin projects live in [plugins/](plugins/). Each contains its WordPress plugin files in `src/` and its installable ZIP in `releases/`.

## Orchard Page Cache

Orchard stores public WordPress pages on disk and refreshes affected pages when content changes. It supports lazy loading of images and videos. Signed-in visitors and pages containing WordPress security tokens bypass the shared page cache.

We recommend Cloudflare CDN with Orchard Page Cache to serve public assets and eligible public pages near visitors. [Cloudflare setup and API token instructions](plugins/orchard-page-cache/install.md)

### Install

Requires single-site WordPress 6.9+ and PHP 7.4+.

1. [Download Orchard Page Cache 1.2.26 (ZIP)](plugins/orchard-page-cache/releases/orchard-page-cache-1.2.26.zip).
2. Before activation, disable other full-page cache plugins and [configure private cache storage](plugins/orchard-page-cache/src/orchard-page-cache/docs/operations.md#storage-and-invalidation). In WordPress, open **Plugins → Add Plugin → Upload Plugin**, select the ZIP, click **Install Now**, then **Activate Plugin**.
3. Open **Settings → Orchard Page Cache** for the settings and operations guides. New installations use a one-day disk lifetime. If you enable Cloudflare HTML caching, select **Check Cloudflare now** to verify the homepage.

WordPress creates the plugin folder during installation. Version 1.2.23 stores pages under `wp-content/orchard-page-cache/<site>/disk_cache/`. The current source uses `wp-content/cache/orchard-page-cache/<site>/disk_cache/`. PHP needs write access to the cache location. Update server access rules for the new location before upgrading.

### Verify page caching

Request the same public page twice directly from the origin, using a normal GET with no cookies or query string. Check the `X-Orchard-Cache` response header. For a cold, cacheable page, the first request returns `MISS` when Orchard stores it. The second returns `HIT` (or `EARLY-HIT` if early delivery is enabled). If Cloudflare serves the page, `CF-Cache-Status: HIT` confirms an edge hit and the accompanying Orchard header reflects the request that filled Cloudflare’s cache.

[Operations guide](plugins/orchard-page-cache/src/orchard-page-cache/docs/operations.md) · [Plugin source](plugins/orchard-page-cache/src/orchard-page-cache/)

## Orchard Object Cache

Orchard Object Cache stores WordPress objects in Redis between requests. It supports URL-aware prefetching, optional compression, and hourly performance metrics and site-wide Redis memory usage in Settings.

Requires WordPress 6.9+, PHP 8.0+, PhpRedis 5.3+, and a standalone Redis 6.0+ server. Orchard Object Cache connects to `127.0.0.1:6379`, database `0`, by default. Set `ORCHARD_REDIS` if your host uses different connection details.

[Download Orchard Object Cache 1.3.21 (ZIP)](plugins/orchard-object-cache/releases/orchard-object-cache-1.3.21.zip) · [Installation and settings guide](plugins/orchard-object-cache/src/orchard-object-cache/docs/operations.md)

## Automated checks

Pull requests to `main` and pushes to `main` run the **Orchard plugin checks** workflow. The **Orchard CI** check passes when all jobs succeed.

The workflow tests both plugins on disposable WordPress 7.1.5 sites with MariaDB and PHP 8.3 and 8.6. On WordPress 6.9 it tests Orchard Page Cache with PHP 7.4 and Orchard Object Cache with PHP 8.0. The PHP 8.3 jobs also run the official WordPress Plugin Check directory checks. The Object Cache suite uses dedicated Redis 6.2 and 7.4 servers to test failure and recovery. The Page Cache suite uses PHP CGI for delivery tests and simulates Cloudflare responses.

Run `composer install` and `composer lint` from the repository root to use the same WordPress coding rules locally. To run the standalone Lua checks, run `lua5.1 tests/lua.lua` from `plugins/orchard-object-cache`.

## Plugin releases

Merge ordinary PRs to `main` without bumping plugin versions. When a plugin is ready to ship, prepare a release PR, test its installable ZIP on staging, and merge to publish that same ZIP to GitHub Releases. [Release workflow and staging checklist](RELEASING.md)
