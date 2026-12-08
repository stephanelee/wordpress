# Orchard Object Cache

Orchard Object Cache persists WordPress objects in standalone Redis through PhpRedis. It caches repeated reads within each PHP request, batches Redis operations in groups of up to 256 keys, and exposes operational checks in Site Health and WP-CLI.

## Install

Requires WordPress 6.9+, PHP 8.0+, PhpRedis 5.3+ and standalone Redis 6.0+. Enable the PHP extension for both the web server and WP-CLI.

1. If another object cache is active, use its own disable control to remove its object-cache.php drop-in, then deactivate that plugin. WordPress loads one object cache per installation.
2. Use the unauthenticated default at `127.0.0.1:6379`, database `0`, only when every process with Redis access is trusted. On shared hosts, restrict access with Redis credentials and configure a long random `signing_key` unique to this site. Supply the same secret to every WordPress worker and WP-CLI. Use TLS for remote Redis. For other connection details, define `ORCHARD_REDIS` in `wp-config.php` before WordPress loads. Include only the settings your host requires. The default timeout is 0.5 seconds.
3. Upload the Orchard Object Cache ZIP under **Plugins → Add Plugin → Upload Plugin** and activate it. Use network activation on multisite. Keep the folder name orchard-object-cache. Activation verifies a Redis write, read and delete, clears the Orchard Object Cache namespace and installs the loader in wp-content. The default installer needs write permission and hard-link support in that directory. An existing foreign drop-in stops installation.
4. Open **Tools → Site Health → Status** or run `wp orchard-cache health`. A fresh WordPress request must pass the persistent write/read/delete check.

For a managed read-only webroot, deploy the plugin directory and copy its drop-in.php to wp-content/object-cache.php as part of the release, after removing the previous owner's loader. Activate the plugin, run the health check, then run `wp cache flush` before reopening traffic if this namespace has been used before. To remove Orchard Object Cache, deactivate it. For managed deployments remove the deployed loader as part of rollback.

### TLS example

```php
define('ORCHARD_REDIS', [
    'host'     => 'redis.internal.example',
    'port'     => 6380,
    'tls'      => true,
    'cafile'   => '/etc/ssl/certs/redis-ca.pem',
    'username' => 'wordpress',
    'password' => getenv('ORCHARD_REDIS_PASSWORD'),
    'signing_key' => getenv('ORCHARD_REDIS_SIGNING_KEY'),
    'prefix'   => 'example-production',
    'timeout'  => 0.5,
    'log'      => true,
]);
```

Use the DNS name on the server certificate. TLS verifies the chain and hostname and uses the system trust store if cafile and capath are omitted. For mutual TLS, set local_cert, local_pk and, if needed, passphrase. The database option selects a logical Redis database. Supply the password and signing key in the PHP-FPM and CLI environments when using the example.

### Redis namespace on a new website

Orchard Object Cache creates a random installation ID in the primary WordPress options table and shares it across workers and multisite blogs. The automatic namespace also includes the saved site URL, configured site URLs and environment, database and installation settings, and a digest of the configured authentication key. Changing any of these starts a cold cache. Upgrading to 1.3.16 also starts a cold cache for automatic namespaces.

An explicit `prefix` keeps its existing Redis namespace. When cloning a site with identical database contents and configuration, set a different prefix on the clone before connecting it to the same Redis database. For example, use `example-production` and `example-staging`. Every worker serving the same site should use the same configuration.

Multisite global groups share values across blogs. Other groups have separate blog scopes.

Allow EVALSHA, EVAL, GET, GETRANGE, MGET, SET, SCAN, HSCAN, HGET, HMGET, HSET, HDEL, HGETALL, HINCRBY, HLEN, HKEYS, HSTRLEN, PTTL, TIME, EXISTS, UNLINK, EXPIRE, LRANGE, RPUSH and LREM on the Orchard Object Cache namespace. Flushes, recovery after an outage and the hourly cleanup queue use LRANGE, RPUSH and LREM. Without them, a flush fails, and after an outage Redis stays bypassed until the permissions are fixed. MEMORY is optional: without MEMORY USAGE, hash read-ahead serves only the requested field and **Measure size** is unavailable. PEXPIREAT lets Redis versions before 7.4 keep a batch in one shared-expiry hash. With a restricted ACL Orchard Object Cache can store those entries as expiring strings. Redis 7.4+ also uses HEXISTS, HEXPIRE, HPEXPIRETIME and HPEXPIREAT. Allow AUTH and SELECT as required by the connection. Restrict Redis write access to trusted applications because WordPress cache values can contain serialized PHP objects.

Deactivation removes the owned loader. Uninstall unlinks the recorded generation directory in Redis in one operation. Retired keys expire according to their existing TTLs. To remove them sooner, use `wp orchard-cache remove-namespace` from an installation pointing at the former Redis database with a different active namespace. If the target changed, uninstall leaves the old namespace in place and reports its recorded key in WP-CLI or the PHP error log when available. When upgrading to 1.3.17, deploy the PHP files and Lua script together on every worker.

### Upgrading

For a WP-CLI upgrade, run `wp plugin install /path/to/orchard-object-cache.zip --force`, then run `wp plugin activate orchard-object-cache` in a fresh command if needed. The fresh process loads the updated activation code.

Deploy the same plugin version to all PHP workers together. Full flushes need `HSCAN`, and operations on expiring entries can use `TIME`. Keep the PHP and Redis clocks synchronized. If you ran 1.3.10, a group using its combined legacy layout keeps the original hash and rebuilds its string entries on demand. The old format could mix abandoned migration fragments with successful writes. Drain work that relies on cache locks in those groups before switching workers. If an earlier migration already served stale values, flush the namespace during the upgrade. Before rolling back to an earlier reader, flush with the current version while traffic is paused.

Version 1.3 reads existing cache entries. URL-aware prefetch is enabled by default. Compression is off by default for low-latency local Redis. To enable fast zlib compression, add `'compression' => true` to the existing `ORCHARD_REDIS` array in wp-config.php. All PHP workers must have zlib. Values from 1 KiB through 8 MiB are compressed at level 1 only when the result is smaller. Smaller entries use the original format. Disabling compression stops new compressed writes and keeps existing values readable. Flush the installation’s object cache before rolling back to an older reader if compression was enabled.

Version 1.2 reads cache entries created by 1.0 and 1.1. When upgrading an installation with the older loader through the dashboard, deactivate Orchard Object Cache before replacing the plugin and reactivate it afterward. This refreshes `wp-content/object-cache.php`. On a managed installation, deploy the new `drop-in.php` to that path alongside the plugin files. Deploy 1.2 to all workers together. Older versions do not understand the shared-expiry hash layout on Redis versions before 7.4. If rolling back, flush the Orchard Object Cache namespace while switching workers. Flushing an existing large hash group lets the next bulk population select its layout immediately.

## Prefetching

Orchard Object Cache learns individual and bulk object reads during the main WordPress query and theme rendering on anonymous pages. When a path is revisited, the plugin fetches the groups in its saved plan in one Redis request and decodes each value when WordPress uses it. The plan stores key names and a path digest for up to one day. Each installation has at most 4,096 plan slots with up to four paths per slot. A plan tracks up to 64 keys across posts, post metadata, terms, term metadata, options, post and term query results, and the built-in category, tag and post-format relationships. A route with at least three distinct observed keys can batch them across groups. Speculative reads share a 64 KiB wire budget with ordinary read-ahead.

Requests with cookies, authentication, or query strings are skipped. The optimizer checks eligibility at `pre_get_posts` for the main query and again at `template_include`. It saves a plan only when the request reaches an eligible theme template. Disable it with `'url_prefetch' => false`, or use the `orchard_object_cache_prefetch_url` filter (boolean, request path) to enable it for specific hot paths.

After a successful cold lookup, the next ordinary cold read in the same group can fetch nearby values. Hash read-ahead uses `MEMORY USAGE` to check the size before fetching names. Eligible small hashes supply up to 128 fields and 32 KiB. When this optional command is unavailable, Orchard Object Cache serves the requested field on its own. Bulk sets in string-backed groups record up to 256 key names. Successful adds can record up to 32 names for values of 8 KiB or less. The shared WordPress translation directory group also records names on individual sets and can prime on its first ordinary lookup. Redis reads their current values when priming, subject to a 64 KiB request budget. The plugin decodes prefetched entries on first use. A runtime flush clears the prefetched values and forced reads go to Redis. Set `'read_ahead' => false` in ORCHARD_REDIS to disable automatic prefetching. Single-key reads use the primary PhpRedis connection. Set `'read_connection' => true` in ORCHARD_REDIS to let a request open a second, dedicated read connection after its eighth single-key read in a string-backed group. That connection needs its own AUTH, SELECT and TLS handshake, and roughly doubles the client connections Redis sees under PHP-FPM, so check `maxclients` first. When Redis is shared with other applications or reachable over the network, add `'signing_key' => '<long random secret>'` to ORCHARD_REDIS. Each value is then stored with an HMAC-SHA256 signature over the installation namespace, cache group, key and payload. A value without a valid signature for the entry being read is discarded instead of unserialized, so a party that can write to Redis can't plant PHP objects or move a signed value to another key. Signed zero-expiry writes embed the seven-day retention ceiling as the envelope deadline, and signed entries lacking a positive finite deadline (including legacy zero-expiry entries written before this change) read as misses and are discarded. The signed deadline bounds the maximum age of a replayed entry, but does not authenticate freshness following an update, deletion, or flush while the entry remains unexpired. If `signing_key` is present but isn't a non-empty string, for example because a secret lookup returned `false`, Orchard Object Cache reports a configuration error and doesn't use Redis. Set the same key on every worker at the same time. Turning signing on, off or changing the key makes existing values read as misses.

WordPress automatically uses the bulk API when core or a plugin calls wp_cache_get_multiple(). For keys that a route will need later, register a prefetch plan before init priority 1. Use the same group and keys that the consuming code will read. For example, on a site that regularly reads these non-autoloaded options on the front end:

```php
add_filter('orchard_object_cache_prefetch', static function (array $groups): array {
    if (!is_admin()) {
        $groups['options'] = ['orchard_catalog_settings', 'orchard_delivery_zones'];
    }
    return $groups;
});
```

Use wp_cache_get_multiple() directly when the keys become known later in the request. Prefetch loads existing Redis values into request memory. The caller still computes or queries missing values as usual.

## Health, analytics and debugging

In **Settings → Orchard Object Cache**, select **Measure size** to estimate Redis memory used by this installation’s namespace, including key overhead, analytics and entries awaiting expiry. On multisite the estimate covers the whole installation. Each click scans up to eight Redis cursor pages. Select **Continue measuring** to add the next batch to a partial estimate. Reloading the page clears the measurement. The estimate requires JavaScript and Redis permission for `SCAN` and `MEMORY USAGE`. Concurrent writes and Redis sampling can affect the result.

Settings shows a 24-hour UTC table with hit rates, Redis calls and milliseconds per request, requests spending at least 20 ms on cache I/O, URL-prefetched values used versus fetched, and payload bytes saved during encoding. The current-hour totals also break out request count and Redis time for frontend, admin, AJAX, REST, cron and CLI traffic. Timing covers cache operations in WordPress. The combined hit rate includes PHP memory and Redis. Encoded bytes saved is cumulative write activity, not a measurement of allocated Redis memory. Analytics adds counters to the existing shutdown update. URL learning works independently when analytics is disabled.

- **Dashboard → Home** shows the connection status to administrators. **Plugins → Installed Plugins → Orchard Object Cache → Settings** opens connection diagnostics and hourly metrics. Administrators can toggle analytics here when the deployment has no explicit analytics override.
- **Settings → Orchard Object Cache → Flush object cache** invalidates WordPress objects in this installation’s Redis namespace. On multisite this applies to all sites and requires network settings privileges. The flush also removes keys retired by earlier versions. Hourly analytics remain available.
- **Site Health → Status** tests a short-lived write, a forced read and a delete. The CLI equivalent is `wp orchard-cache health`, which exits nonzero when the check fails.
- **Site Health → Info → Orchard Object Cache** displays totals for the current UTC hour. Run `wp orchard-cache stats` for the same fields as JSON. requests counts completed requests, local_hits and redis_hits identify the cache layer, misses counts unsuccessful lookups, and prefetched counts objects loaded by explicit prefetch plans. read_ahead_hits counts lookup results served from the automatically fetched fields and is included in redis_hits. redis_calls counts Redis data round trips, including native read pipelines, and redis_us measures cumulative client-side Redis time in microseconds. Prefetch lookups are included in hits and misses.
- Analytics uses one aggregate update at shutdown. Hourly counters expire after 25 hours. Set analytics to false in ORCHARD_REDIS to stop recording. Sites sharing a multisite installation see aggregate traffic for the installation.
- Set log to true for one diagnostic per failed request in the configured PHP error log. Errors identify connection, TLS, authentication, database or command problems using fixed messages. Cache values and credentials are excluded.
- If the optional read connection fails, Orchard Object Cache retries that read on its primary PhpRedis connection. An error on the primary connection disables further Redis calls for that request. WordPress can continue using unexpired request-local objects, including prefetched values, when a forced single or bulk refresh loses its Redis connection. A confirmed Redis miss clears the request-local copy. Add, replace, increment, decrement and delete return false for persistent groups when Redis cannot confirm the operation. An unconfirmed add still keeps a new value in request memory, so WordPress does not reload the same options, posts or metadata from the database on every read during an outage. Explicitly nonpersistent groups keep their request-local behavior. An unconfirmed persistent set, replacement, delete or flush records a recovery token in the primary WordPress options table. A fresh connection checks this token before serving cached data and invalidates the affected Redis namespace. This requires a writable WordPress database. If the database could not record recovery, run `wp cache flush` once both services are available.

## Cache behavior

- Handles the single and multiple WordPress cache operations, forced reads, cached false and null, cloned objects, suspended additions, runtime and group flushes, non-persistent groups and blog switching. Core's salted-cache compatibility functions can use the same API.
- Atomic conditional writes implement add and replace. Counters use compare-and-set with up to 32 attempts and preserve the original TTL. Redis checks the embedded deadline before accepting an expiring counter update. An expired or missing entry, or an exhausted retry, returns false.
- A fresh batch of 2–128 objects with at most 256 KiB in encoded values and field names can share a hash. Redis 7.4+ sets individual field deadlines. Earlier Redis versions use one deadline for the batch.
- When a shared deadline needs to split, or a Redis 7.4 hash grows beyond 128 fields and receives another set, Orchard Object Cache leaves the original fields and their deadlines in place. It writes replacements to strings under a fresh generation ID. This transition never enumerates the hash. Once the original hash expires or empties, the strings use the ordinary native read path.
- A read that encounters an expired or unreadable entry removes it only if Redis still holds the same bytes. WordPress can then refill it with `wp_cache_add()` or `wp_cache_add_multiple()`.
- Native read pipelines check the current group generation. Sustained single-key reads can use an additional binary-safe Redis connection with the same endpoint, credentials, database and TLS settings. Writes resolve the current generation and store the value in a single Redis script.
- A full flush immediately invalidates the installation’s generation map and returns. The cleanup of retired object keys, group hashes and sample directories is queued and runs in an hourly WP-Cron event, for up to 20 seconds per run, so `wp_cache_flush()` during updates or activation no longer scans Redis inside that request. Cleanup scans the keyspace twice in small batches. Between scans it reads the current group directory in pages to protect concurrent writes. A temporary hash tracks candidate generations and expires after a day if cleanup doesn't run. Cleanup time depends on the size of the selected Redis database. Each run saves its phase and scan cursor after every batch and checks the time limit there, so a cleanup that is interrupted or runs out of time resumes where it stopped on the next run. A job leaves the queue only after its final batch. A recovery after an outage queues the same cleanup for the keys it retired. Run `wp orchard-cache sweep` to run queued cleanup now. After a domain change, salt rotation or upgrade starts a new namespace, run `wp orchard-cache remove-namespace orchard:v1:<64 hex digits>` with the old namespace key to remove it from Redis right away. The current namespace can't be removed this way.
- A group flush removes its directory entry right away. Unlinking its hash or that generation’s individual object keys is queued for the same hourly cleanup. A runtime flush clears only request-local values. Other requests can retain already-loaded values until they end or force a Redis read.
- Redis memory eviction on the hash layout can evict a whole group. For new writes, a positive TTL starts when WordPress begins the cache write. Request memory and Redis use the same deadline, including time spent serializing a batch. Entries requested with zero expiry use a seven-day Redis retention period.
- Orchard Object Cache connects to a standalone writable Redis endpoint through PhpRedis.
- Redis Cluster and proxies that require every key to be declared to a script, such as some managed Redis gateways, are not supported. The cache script derives key names from the installation root while it runs, so those endpoints reject it with cross-slot or undeclared-key errors. Site Health and `wp orchard-cache health` then report that the endpoint is a Redis Cluster or a key-checking proxy.


On multisite, installation-wide connection details, measurements and traffic totals are available under **Network Admin → Settings → Orchard Object Cache**. Site administrators can change their site’s analytics preference under Settings.
