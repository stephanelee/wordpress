=== Orchard Page Cache ===
Contributors: orchardp
Tags: page cache, performance, cdn
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.36
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Cache public HTML on disk, refresh affected pages after edits, and optionally serve anonymous visitors through Cloudflare.

== Description ==

Orchard Page Cache stores HTML for eligible public requests on single-site WordPress installations. WordPress resolves the request before a standard cache hit skips theme rendering. An optional early reader serves administrator-selected uniform paths. Content edits invalidate affected pages and archives.

Automatic viewport detection prioritizes eligible images visible on the first screen. Sites without a saved image loading method use this default, including existing installations. Orchard keeps the first eligible unmarked images discoverable before layout.

Cache warming requests public pages on your own site. The recent-visit feature stores public page URLs locally to help choose which pages to warm. Administrators can disable it in Settings > Orchard Page Cache.

= External services =

Cloudflare HTML caching is optional and disabled by default. To enable it, configure a zone ID and scoped API token and enable the integration in settings. Orchard sends the token as an authorization header to api.cloudflare.com. Changes can send public URLs for targeted purges or request a purge of the entire zone. If rule management is enabled, Orchard reads and updates rules using the site's hostname, paths, campaign parameter names and configured exclusions. Deactivation or disabling the integration can contact Cloudflare to remove owned rules and complete purges. Its CDN health check makes anonymous requests to the site's homepage. A Cloudflare-proxied site sends visitor traffic through Cloudflare under the operator's account.

[Cloudflare terms](https://www.cloudflare.com/terms/) | [Cloudflare privacy policy](https://www.cloudflare.com/privacypolicy/)

== Installation ==

For production sites, we recommend a currently supported PHP release, preferably PHP 8.4 or newer.

1. Disable other full-page cache plugins.
2. On servers that ignore .htaccess, deny HTTP access to the cache directory or set ORCHARD_CACHE_DIR to a private path outside the web root before activation. See the included docs/operations.md for configuration and verification.
3. Activate Orchard Page Cache.
4. Open Settings > Orchard Page Cache and select **Orchard Page Cache settings guide** for the defaults, examples and effects of each control. The guide opens inside WordPress and is also included as `docs/settings.md`.

= How do I connect Cloudflare? =

Disk caching works without a token. For Cloudflare HTML caching, the site's web hostname must be proxied through Cloudflare (orange cloud in DNS).

1. In the Cloudflare dashboard, select the domain that serves this WordPress site. On its Overview page, find the API section and copy the Zone ID. Orchard uses this ID for every rule and purge, even if the token can access other domains. [Find your Zone ID](https://developers.cloudflare.com/fundamentals/account/find-account-and-zone-ids/)
2. Open [My Profile > API Tokens](https://dash.cloudflare.com/profile/api-tokens), select Create Token, and choose the custom token option. Give the token a site-specific name. Under Zone Resources, select Include > Specific zone and choose the same domain.
3. Grant Zone > Cache Purge > Purge. This is sufficient if you configure the HTML cache rule yourself and leave Orchard's rule management off.
4. For Orchard-managed HTML rules, add Zone > Cache Rules > Edit. Cloudflare's Cache Rules guide also lists Account Rulesets > Edit and Account Filter Lists > Edit. Limit account permissions to the account that owns this site. For managed campaign URL rewrites, also add Zone > Transform Rules > Edit. [Cache Rules API permissions](https://developers.cloudflare.com/cache/how-to/cache-rules/create-api/)
5. Select Continue to summary, review the scope, then select Create Token. Copy the token immediately. Cloudflare shows the secret once. [Cloudflare token guide](https://developers.cloudflare.com/fundamentals/api/get-started/create-token/)

Open the site's private `wp-config.php`. Paste these two lines inside its existing PHP block, above the “That's all, stop editing!” comment and before WordPress loads `wp-settings.php`. Replace each placeholder with the value you copied. Keep the token out of source control.

    define( 'ORCHARD_CF_ZONE_ID', 'YOUR_ZONE_ID' );
    define( 'ORCHARD_CF_API_TOKEN', 'YOUR_API_TOKEN' );

In WordPress, open Settings > Orchard Page Cache. Enable **Enable Cloudflare HTML headers and purge on changes**. Select **Manage Orchard Cloudflare cache and campaign rules** only if the token has the rule permissions above. Save the settings. Under Cloudflare CDN, select **Check Cloudflare now**. A `CF-Cache-Status: HIT` confirms that Cloudflare served the public homepage from cache.

== Changelog ==

= 1.2.36 =
* Refresh cached pages and edge purges more reliably after edits, including pages that display excluded source content, taxonomy listings after count changes, and edits made while a page is rendering.
* Fall back to a full invalidation when dependency lookups, edge purge queue writes or revision metadata writes fail.

= 1.2.35 =
* Prioritize visible images while preserving early discovery for the first eligible unmarked images, responsive auto sizing and explicit priority hints. Sites without a saved image loading method use automatic viewport detection.

= 1.2.34 =
Process deferred pictures in one pass. Reduce duplicate work during cache invalidation, mobile detection, cache warming, and Cloudflare status checks.

= 1.2.33 =
* Speed up opted-in early cache hits by checking the cached HTML before a single freshness query. Normal disk hits also recheck page visibility and freshness before serving.
* Recover from out-of-order cache writes without extending the page lifetime, and invalidate the full cache if a URL revision cannot be saved.

= 1.2.32 =
* Add optional faster delivery for reviewed public pages with ORCHARD_PAGE_CACHE_FAST_BOOTSTRAP. The reader checks the current database revision and post visibility before serving cached HTML.
* Preserve normal WordPress startup for custom cache loaders and incompatible hooks, including cron, AJAX, database and shutdown callbacks.

= 1.2.31 =
* Allow early delivery on reviewed public pages covered by synchronized Orchard-managed Cloudflare rules.
* Recheck page visibility, locale, revisions and pending purges before sharing early responses. Limit Cloudflare caching to the remaining disk lifetime.

= 1.2.30 =
* Allow early delivery on reviewed public paths outside the managed Cloudflare HTML rule.
* Fix early delivery for anonymous requests when Apache supplies an empty authorization variable.
* Reduce database queries on disk cache hits when recent-page warming is enabled.

= 1.2.29 =
Refresh adjacent-post navigation when its links or category relationships change, trim redundant Cloudflare rule conditions, and accept explicit default ports on same-origin guest token requests.

= 1.2.28 =
* Refresh cached previous and next post links, Recent Posts widgets, and Recent Comments widgets and blocks when their displayed content or links change.
* Limit purges after page body edits to affected URLs and skip unrelated purges for Yoast dashboard notifications.
* Retry Cloudflare purges after DNS or connection failures and allow more time for slow connections.
* Tested with WordPress 7.2.

= 1.2.27 =
Adds bundled French (France) translations for settings, Cloudflare checks, cache operations and guest form messages.

= 1.2.26 =
* Resolve the WordPress Plugin Check warning for the deferred background image script while preserving its header placement.

= 1.2.25 =
* Restores page caching for eligible HTTPS requests through Cloudflare by reading the visitor scheme correctly after WordPress processes request headers.

= 1.2.24 =
* Requires WordPress 6.9 or later. Stores finalized WordPress template output and enqueues media assets through WordPress.
* Moves the default disk cache to wp-content/cache/orchard-page-cache. On servers that ignore .htaccess, deny web access to that directory before upgrading. Install optional Apache static-asset rules manually.
* Improves post and metadata invalidation, warming retries, mobile-layout detection, and Cloudflare exclusions for protected paths. Improves early-cache checks and Cloudflare purge handling.

= 1.2.23 =
* Honor DNT and Sec-GPC across page caching, browser variation and managed Cloudflare rules.
* Clean old page files on WordPress home URL changes, warn about unavailable storage, and find fresh variants past expired entries.

= 1.2.22 =
* New installations and the recommended profile now use a one-day page lifetime.
* Read the bundled settings and operations guides inside WordPress.
* Refresh pages that depend on changed metadata while avoiding unnecessary refreshes of unrelated pages.
* Recognize phone numbers and timestamps in named fields while continuing to bypass caching for pages containing nonce-like values.

= 1.2.21 =
* Open the bundled settings guide from Settings > Orchard Page Cache for defaults, examples and an explanation of each control.

= 1.2.20 =
* Refresh cached pages after a site-wide post metadata key deletion. Refresh term listings when a new term is created, even before it has any posts.
* Refresh pages that use term, comment or user metadata. Themes can register options that affect public pages.
* Preserve Cloudflare rule ownership on uninstall when remote cleanup is incomplete. Queue frontend purges for WP-Cron.
* Improve cache hits for browser reloads, diagnostic response headers and structured telephone numbers and timestamps. Support URL-based locales and batch dependency indexing.

= 1.2.19 =
* Move revisions, dependencies and purge jobs into a dedicated indexed table. Reduce cache-hit queries and support reviewed early-delivery sections.
* Track metadata dependencies and purge affected author URLs in batches. Allow deactivation when Cloudflare rule cleanup fails.
* Preserve non-HTML endpoint headers, reduce false token detections, and report token bypasses.
* Keep the first two images out of source deferral in the recommended profile.
* Keep public pages warm on customer-only profile edits and view-counter writes. Refresh affected pages when public author details change.
* Refresh cached pages containing Query Loop or Latest Posts blocks when public content changes.
* Respect the WordPress file-modification policy for the optional drop-in and Apache rules. Report incomplete cleanup and retain ownership records for retry.

= 1.2.18 =
* Include Cloudflare token setup instructions and contributor credit in the directory listing.

= 1.2.17 =
* Consolidate the release history in readme.txt.

= 1.2.16 =

* Move the operations guide to docs/operations.md.

= 1.2.15 =

* Make plugin screens, guest form messages and operational statuses translatable.
* Delete Page Cache options and metadata on uninstall.

= 1.2.14 =

* Add directory metadata, the distribution license and Cloudflare service disclosures.

= 1.2.13 =

* Recognize 12 Matomo campaign parameters and Mailchimp’s `mc_cid` in standard delivery, early delivery, and managed Cloudflare rules.
* Sites can exclude individual campaign tags in settings to preserve origin-side attribution or content selection.

= 1.2.12 =

* Orchard now creates and maintains a Cloudflare campaign URL Rewrite Rule when managed HTML caching and campaign sharing are enabled. Tagged visits can reuse the clean page’s edge entry.
* The rewrite follows the configured public paths, exclusions and campaign parameter names. Turning campaign sharing off removes the installation’s rewrite. Reconciliation retries rule creation or cleanup after an API error.

= 1.2.11 =

* Pages that render WordPress’s built-in Page List refresh when a listed page is published, hidden, deleted, renamed, moved, or reordered. Editing only the listed page’s body keeps a separate directory page warm.
* Classic menus refresh after item edits and menu membership changes. Links to posts refresh when their destination URL, publication status, or inherited title changes. A fixed menu label stays cached on title-only edits.
* Publishing a post refreshes its public listings as soon as WordPress saves the post, including when a later REST field update fails.
* The upgrade starts a fresh cache generation so existing entries can record their Page List dependencies.

= 1.2.10 =

* Refreshed old and new public URLs after changes to posts, taxonomy relationships, and attachment pages.
* Standard and early delivery respect the response’s cache lifetime and visitor-specific response headers.
