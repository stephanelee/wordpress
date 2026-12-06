# Orchard Object Cache

Persistent WordPress object caching with PhpRedis, scoped group flushing, URL-aware prefetching, optional compression, hourly performance metrics and TLS.

Requires WordPress 6.1+, PHP 8.0+, PhpRedis 5.3+, and access to standalone Redis 6.0+. Redis Cluster and proxies that require scripts to declare every key are not supported. A host offering only a shared database should give each independent site a distinct cache prefix. A dedicated database works with Orchard Object Cache’s automatic namespace.

1. [Download Orchard Object Cache 1.3.18 (ZIP)](releases/orchard-object-cache-1.3.18.zip).
2. In WordPress, disable any existing persistent object-cache drop-in using its owning plugin. If Redis uses a different host, port, database, credentials, or TLS, set `ORCHARD_REDIS` in `wp-config.php` first. Use the unauthenticated default at `127.0.0.1:6379`, database `0`, only on an isolated host where every process with Redis access is trusted. On shared hosts, restrict Redis access with credentials and set a site-specific `signing_key` in `ORCHARD_REDIS`. Upload and activate the ZIP under **Plugins → Add Plugin → Upload Plugin**.
3. Open **Dashboard → Home** to check the connection, or select **Settings** beneath **Orchard Object Cache** on the Installed Plugins page and click **Measure size** to estimate this installation’s Redis cache size.

[Installation and settings guide](src/orchard-object-cache/docs/operations.md) · [Changelog](src/orchard-object-cache/readme.txt) · [Plugin source](src/orchard-object-cache/)

The WordPress.org directory icons in `assets/` depict three golden cubes topped with a mint leaf. They were created with OpenAI ImageGen for this project and are distributed under the plugin’s GPL-3.0-or-later license.
