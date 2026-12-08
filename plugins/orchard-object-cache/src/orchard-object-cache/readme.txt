=== Orchard Object Cache ===
Contributors: orchardp
Tags: object cache, redis, performance
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 1.3.23
Requires PHP: 8.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Keep WordPress objects in Redis across requests, flush individual cache groups, and inspect cache health from the dashboard or WP-CLI.

== Description ==

Orchard Object Cache uses the WordPress object-cache API to store reusable objects in a standalone Redis instance that you operate or select. It supports multisite, expiring objects, bulk reads and writes, and optional TLS. Authorized administrators can view cache usage, check the Redis connection, and flush this installation's cache from Settings.

= Data and privacy =

Activation tests the configured Redis connection, clears this installation's cache namespace, and installs a loader at wp-content/object-cache.php. By default Redis is on the same machine at 127.0.0.1:6379. If you configure a hosted endpoint, WordPress cache keys and values go to that provider. They may include personal or private site data supplied by WordPress, themes, or plugins. Restrict access to trusted applications and use TLS for remote connections. Your provider's terms and retention policies apply.

Orchard Object Cache sends no telemetry to its developers. Aggregate cache metrics are stored in your Redis instance for 25 hours. Turn them off under Settings → Orchard Object Cache. URL prefetch stores a digest of an eligible public request path and the cache key names used by the page for up to one day. Requests with cookies, authentication, or query strings are excluded. Set `url_prefetch` to false in ORCHARD_REDIS to turn off this feature.

== Installation ==

Your host needs a writable standalone Redis server (6.0 or later) and the PhpRedis extension (5.3 or later) enabled for WordPress. If you use WP-CLI, enable PhpRedis for command-line PHP too.

1. Check your Redis connection details. Use the unauthenticated localhost default only when every process with Redis access is trusted. On shared hosts, restrict Redis access with credentials and set a site-specific `signing_key` in `ORCHARD_REDIS`. For a different host, port, database, or security setting, define `ORCHARD_REDIS` in `wp-config.php` before WordPress loads.
2. If another persistent object cache is active, use that plugin to remove its `object-cache.php` drop-in.
3. Install and activate Orchard Object Cache from **Plugins**. On multisite, choose **Network Activate**.
4. Open **Tools → Site Health → Status** to verify the Redis connection, or run `wp orchard-cache health`.

Orchard Object Cache assigns each installation its own automatic namespace. If you clone both the database and configuration and share Redis, set a different `prefix` on the clone before activation. For connection examples or hosts that restrict writing or creating hard links in `wp-content`, see the bundled `docs/operations.md`.

== Frequently Asked Questions ==

= What happens if Redis is unavailable? =

The current request can still read unexpired values it already holds. Persistent conditional writes and counter operations report failure when Redis cannot confirm them. When a persistent write, deletion or flush is unconfirmed, Orchard Object Cache records the failure in WordPress and invalidates the namespace before a fresh connection serves cached data.

= Does it work with Redis Cluster? =

No. Orchard Object Cache needs a standalone Redis server. Redis Cluster and proxies that require scripts to declare every key reject its cache script, and the Redis connection check reports that.

= Is this a full-page cache? =

Orchard Object Cache stores values requested through the WordPress object-cache API. It can be used alongside a separate full-page cache.

== Changelog ==

= 1.3.23 =
Reset the decompression budget when the runtime cache is flushed so batch workers can keep reading compressed values, and accept positive numeric strings for Redis timeouts.

= 1.3.22 =
* Fix Redis connections without TLS on PhpRedis 5.3.
* During Redis outages, keep new cache entries in request memory and preserve live prefetched values. Unconfirmed adds still return false for callers that use them as locks.
* Document the Redis permissions needed for flushes, outage recovery, and cleanup, and the optional permission for memory measurements.
* Tested with WordPress 7.2.

= 1.3.21 =
Adds bundled French (France) translations for the settings, Redis status and size measurement controls, including on multisite.

= 1.3.20 =
* Requires WordPress 6.9 or later. Activation and deactivation now require a verified checksum to recognize the Orchard drop-in.
* Limits decompression per request, bounds signed zero-expiry entries to seven days, and treats older signed entries without a deadline as misses.
* Improves Redis hash size limits, background cleanup, IPv6 connections, fallback writes, and multisite scheduling. Authenticated routes skip prefetching.

= 1.3.19 =
* Clarify Redis access controls and site-specific signing keys for shared hosts in the installation guides and TLS example.

= 1.3.18 =
* Maintenance update. Clarified Redis cache internals and preserved the seven-day retention period for entries without an explicit expiry.

= 1.3.17 =
* Measure cache size on demand, retire the generation directory on uninstall, and combine pending full flushes.
* Reduce URL prefetch plan churn and restrict installation-wide metrics to network administrators on multisite.

= 1.3.16 =
* Check the install folder before activation and remove the recorded Redis namespace at uninstall.
* Use core revision queries and version the admin script from its contents.
* Recover from missed Redis invalidations and isolate automatic namespaces with an installation ID. Automatic namespaces start cold on upgrade.
* Removed the Redis contents browser from Settings.
* Detect disabled PHP hard links before clearing the Redis namespace and show the managed-install instructions.

= 1.3.15 =
* Clarified when Redis connection settings are needed during installation.

= 1.3.14 =
* Made the admin screens, diagnostics, and cache-size display translatable. Added privacy policy guide text and removal of the analytics preference on uninstall.
* Updated request validation and the save-time revision lookup.

= 1.3.13 =
* Added directory metadata and Redis privacy documentation. Updated admin input handling, direct-access checks, and drop-in installation.

= 1.3.12 =
* Improved forced reads during Redis outages and aligned WordPress and Redis expiration deadlines.

= 1.3.11 =
* Improved Redis outage handling, group migration, and cleanup of retired cache generations.

== Upgrade Notice ==

= 1.3.14 =
Adds translation support and privacy policy guide text. The Redis configuration and cache format are unchanged.

= 1.3.13 =
This version respects the WordPress file-modification policy when installing or removing the object-cache drop-in. On managed sites, use your deployment process to manage the loader.
