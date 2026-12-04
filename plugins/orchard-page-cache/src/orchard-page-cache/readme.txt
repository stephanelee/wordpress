=== Orchard Page Cache ===
Tags: page cache, performance, cdn
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.16
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Cache public HTML on disk, refresh affected pages after edits, and optionally serve anonymous visitors through Cloudflare.

== Description ==

Orchard Page Cache stores HTML for eligible public requests on single-site WordPress installations. WordPress resolves the request before a standard cache hit skips theme rendering. An optional early reader serves administrator-selected uniform paths. Content edits invalidate affected pages and archives.

Cache warming requests public pages on your own site. The recent-visit feature stores public page URLs locally to help choose which pages to warm. Administrators can disable it in Settings > Orchard Page Cache.

= External services =

Cloudflare HTML caching is optional and disabled by default. To enable it, configure a zone ID and scoped API token and enable the integration in settings. Orchard sends the token as an authorization header to api.cloudflare.com. Changes can send public URLs for targeted purges or request a purge of the entire zone. If rule management is enabled, Orchard reads and updates rules using the site's hostname, paths, campaign parameter names and configured exclusions. Deactivation or disabling the integration can contact Cloudflare to remove owned rules and complete purges. Its CDN health check makes anonymous requests to the site's homepage. A Cloudflare-proxied site sends visitor traffic through Cloudflare under the operator's account.

[Cloudflare terms](https://www.cloudflare.com/terms/) | [Cloudflare privacy policy](https://www.cloudflare.com/privacypolicy/)

== Installation ==

1. Disable other full-page cache plugins.
2. Activate Orchard Page Cache. On servers that ignore .htaccess, deny HTTP access to the cache directory or set ORCHARD_CACHE_DIR to a private path outside the web root. See the included docs/operations.md for configuration and verification.
3. Open Settings > Orchard Page Cache to configure warming, exclusions and optional integrations.

== Changelog ==

= 1.2.16 =
* Move the operations guide to docs/operations.md.

= 1.2.15 =
* Translate plugin screens and guest forms, and remove plugin-owned options on uninstall.

= 1.2.14 =
* Add directory metadata, licensing and service disclosures.

= 1.2.13 =
* Add support for additional Matomo and Mailchimp campaign parameters.
