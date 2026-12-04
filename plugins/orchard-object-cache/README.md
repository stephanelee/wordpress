# Orchard Object Cache

Persistent WordPress object caching with PhpRedis, scoped group flushing, URL-aware prefetching, optional compression, hourly performance metrics and TLS.

Requires WordPress 6.1+, PHP 8.0+, PhpRedis 5.3+, and access to standalone Redis 6.0+. A host offering only a shared database should give each independent site a distinct cache prefix. A dedicated database works with Orchard’s automatic namespace.

1. [Download Orchard Object Cache 1.3.13 (ZIP)](releases/orchard-object-cache-1.3.13.zip).
2. In WordPress, disable any existing persistent object-cache drop-in using its owning plugin. Configure the Redis endpoint, then upload and activate the ZIP under **Plugins → Add Plugin → Upload Plugin**.
3. Open **Dashboard → Home** to check the connection, or select **Settings** beneath **Orchard Object Cache** on the Installed Plugins page to view this installation’s estimated Redis cache size.

[Installation and settings guide](src/orchard-object-cache/docs/operations.md) · [Changelog](src/orchard-object-cache/CHANGELOG.md) · [Plugin source](src/orchard-object-cache/)

The WordPress.org directory icons in `assets/` depict a golden pear in three cache layers. They were created with OpenAI ImageGen for this project and are distributed under the plugin’s GPL-3.0-or-later license.
