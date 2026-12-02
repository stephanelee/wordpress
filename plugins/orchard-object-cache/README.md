# Orchard Object Cache

Persistent WordPress object caching with PhpRedis, scoped group flushing, URL-aware prefetching, optional compression, hourly performance metrics and TLS.

We recommend Cloudflare CDN for public assets alongside Orchard Object Cache. For public HTML caching and automatic Cloudflare purges, pair it with Orchard Page Cache. [Cloudflare setup and API token instructions](install.md)

Requires WordPress 6.1+, PHP 8.0+, PhpRedis 5.3+, and access to standalone Redis 6.0+. A host offering only a shared database should give each independent site a distinct cache prefix. A dedicated database works with Orchard’s automatic namespace.

1. [Download Orchard Object Cache 1.3.9 (ZIP)](releases/orchard-object-cache-1.3.9.zip).
2. In WordPress, disable any existing persistent object-cache drop-in using its owning plugin. Configure the Redis endpoint, then upload and activate the ZIP under **Plugins → Add Plugin → Upload Plugin**.
3. Open **Dashboard → Home** to check the connection, or select **Settings** beneath **Orchard Object Cache** on the Installed Plugins page to view this installation’s estimated Redis cache size.

[Installation and settings guide](src/orchard-object-cache/README.md) · [Plugin source](src/orchard-object-cache/)
