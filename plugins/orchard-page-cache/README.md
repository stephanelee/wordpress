# Orchard Page Cache

Full-page disk caching, Cloudflare integration, nonce-safe delivery and lazy media loading for single-site WordPress 6.9+ and PHP 7.4+.

New installations keep eligible pages on disk for up to one day. Relevant WordPress edits invalidate affected pages earlier. Cloudflare HTML caching is optional and disabled by default.

- [Settings guide](src/orchard-page-cache/docs/settings.md)
- [Operations guide](src/orchard-page-cache/docs/operations.md)
- [Cloudflare CDN and API token setup](install.md)
- [Release history in readme.txt](src/orchard-page-cache/readme.txt)
- [Plugin source](src/orchard-page-cache/)

1. [Download Orchard Page Cache 1.2.29 (ZIP)](releases/orchard-page-cache-1.2.29.zip).
2. Disable other full-page cache plugins. If your web server ignores Apache access rules, block HTTP access to the cache directory or set `ORCHARD_CACHE_DIR` to a private path outside the web root before activation. [Cache directory configuration](src/orchard-page-cache/docs/operations.md#storage-and-invalidation)
3. In WordPress, open **Plugins → Add Plugin → Upload Plugin**, select the ZIP, click **Install Now**, then **Activate Plugin**.

After activation, open **Settings → Orchard Page Cache**. The settings and operations guides are available there.

For a manual installation, copy `src/orchard-page-cache/` into `wp-content/plugins/`, then activate **Orchard Page Cache** under **Plugins → Installed Plugins**.
