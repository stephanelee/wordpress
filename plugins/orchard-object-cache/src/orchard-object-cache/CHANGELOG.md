# Orchard Object Cache changelog

## 1.3.14

- Made admin, dashboard, Site Health, CLI, and JavaScript messages translatable and included a translation template.
- Validated request paths and Redis viewer inputs at the point of use. Used WordPress post queries for the save-time revision comparison.
- Added Redis data-handling text to the Privacy Policy Guide and removed the per-site analytics preference on uninstall.

## 1.3.13

- Added the WordPress.org readme and documented Redis data handling.
- Hardened direct access checks, admin request handling, and the drop-in installer.

## 1.3.12

- Forced single and bulk reads can use unexpired, prefetched values when Redis becomes unavailable. A cached `false` retains its WordPress found flag. A confirmed Redis miss clears the local copy.
- When the optional read connection drops, Orchard refreshes the value through the primary connection. Failed conditional writes and counter updates preserve values already prefetched for the request.
- New entries with a positive TTL use one millisecond-precision deadline in PHP and Redis. Time spent serializing a batch counts toward the TTL, so an expired lock can be reacquired without a cleanup read. Existing entries retain their recorded deadlines.

## 1.3.11

- Improved Redis outage handling, group migration, and cleanup of retired cache generations.
- Protected counter updates against expiry and allowed unreadable cache entries to be rebuilt safely during concurrent writes.
