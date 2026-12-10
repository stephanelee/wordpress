# Orchard Page Cache operations guide

[Settings guide](settings.md) · [Installation](../readme.txt)

## Verify the cache

Request the same public permalink twice through the origin, with a regular GET, no cookies and no request cache-control headers. Look at `X-Orchard-Cache`. A successful write reports `MISS`, then the second visit reports `HIT`. A request with a cookie should report `BYPASS`. A forced reload that sends `Cache-Control: max-age=0` or `no-cache` is still served from the cache.

Orchard uses the template enhancement buffer introduced in WordPress 6.9 to store a newly rendered page. If the site disables that buffer for streaming, a cold request renders normally and leaves the page uncached.

For example, set `page_url` to a public page on your installation and run:

```sh
ua='Orchard-Cache-Check/1.0'
page_url='https://www.example.com/about/'
curl -sS -A "$ua" -D - -o /dev/null "$page_url"
curl -sS -A "$ua" -D - -o /dev/null "$page_url"
curl -sS -A "$ua" -D - -o /dev/null -H 'Cookie: test=1' "$page_url"
```

## Storage and invalidation

The default disk lifetime of **86,400** seconds (1 day) refreshes pages at least daily, even when a change happens somewhere the plugin can't see. A lifetime of **0** keeps valid pages until a relevant change or manual purge. Upgrades preserve the configured lifetime, and **Apply recommended cache profile** sets it to 1 day. Use **Clear all cached pages** after editing template files directly. Media optimization is enabled by default.

Orchard prepares `WP_CONTENT_DIR/cache/orchard-page-cache/<site>/disk_cache/` on activation and again when a cache write needs it. For a site whose home URL is `https://www.example.com/`, the directory is `wp-content/cache/orchard-page-cache/www.example.com/disk_cache/`. The site name comes from the configured home URL. A nonstandard port adds `@<port>`, and a home URL in a subdirectory adds `+` and the first 24 hexadecimal characters of the directory path's SHA-256 digest. IPv6 addresses and very long site names use filesystem-safe identifiers.

Before upgrading from 1.2.23 or earlier, apply the server access restriction below to the new location. The upgrade removes recognized cache files from the old default directory for the current site and rebuilds them on demand.

Changing the WordPress home URL through Settings or the Options API cleans the current cache directory before the address changes. For migrations performed by editing configuration or importing a database, deactivate Orchard before the move to clear its page files. If a previous migration left files behind, verify that the old directory belongs exclusively to the retired site before removing it.

Disk usage depends on the number and size of cached pages. Orchard limits each page to 2 MiB and has no total disk quota. Check the active directory with `du -sh /path/to/disk_cache` and the filesystem’s available space with `df -h /path/to/disk_cache`. Hourly maintenance removes expired and obsolete entries. With a disk lifetime of 0, current entries have no time-based expiry. If request-triggered WP-Cron is disabled, schedule `wp cron event run --due-now` for the site.

Each 64-character `.html` filename is the SHA-256 checksum of its complete HTML response. The file contains the exact response bytes, including whitespace. A separate JSON manifest records the body checksum, content type and time for a particular request key. Orchard publishes the body with a same-directory rename, then atomically replaces the manifest. A missing, expired, damaged or incomplete entry renders normally. The site also renders normally when storage preparation or a write fails.

**Web server access.** Keep the cache tree inaccessible through HTTP. The initializer installs a complete Apache deny rule at `wp-content/cache/orchard-page-cache/.htaccess` before publishing pages. Apache must honor authorization directives in that directory. Existing custom configuration is preserved. Orchard declines storage if a different `.htaccess` at the cache root, site or leaf could change access, or if a generated directory is a symbolic link or writable by group/other users. Set up the web server's equivalent denial for servers that ignore `.htaccess`. For Nginx, put this location in the site's server block, adapt the URL prefix if the public content directory differs, and reload the checked configuration:

```nginx
location ^~ /wp-content/cache/orchard-page-cache/ {
    deny all;
}
```

Verify the denial by requesting a **known existing** cached HTML filename via its public URL. Expect a denial such as 403 or a deliberately configured 404. If your hosting configuration cannot block direct access, define `ORCHARD_CACHE_DIR` in `wp-config.php` as an absolute PHP-writable parent outside all served paths, such as `define( 'ORCHARD_CACHE_DIR', '/srv/private/wordpress-cache' );`. An explicit parent is a trusted administrator choice. Orchard resolves that parent to its real filesystem location, then uses its private per-installation `orchard-<digest>/disk_cache/` child. Its Apache guard is inside that installation directory.

**Prepare storage independently.** With WordPress bootstrapped, load only the plugin's `storage.php` and call `orchard_page_cache_prepare_directory()`. It returns the absolute fallback directory on success and `false` on failure. This entry point registers no hooks and does not activate Orchard. For a conventional installation, run this command as the site's PHP service user from the WordPress root:

```sh
wp eval 'require_once WP_PLUGIN_DIR . "/orchard-page-cache/storage.php"; $path = orchard_page_cache_prepare_directory(); if ($path === false) { WP_CLI::error("Storage preparation failed."); } WP_CLI::line($path);'
```

On upgrade from 1.0.0, normal requests build fresh HTML entries. The previous `.page` files in the installation's old private directory become eligible for cleanup after their retention period. Existing `ORCHARD_CACHE_DIR` values keep their configured parent and per-installation child. On multiple origin hosts use consistent site settings, salts and an object cache that propagates option changes to every host. Each host may keep its own page files.

## Targeted purging and warming

Publishing, editing, moving, hiding, or removing a public post invalidates its old and new permalinks, the home and posts indexes, its public post-type archive, applicable author/date archives, and taxonomy archives including ancestor terms. Orchard indexes split article sections such as `/article/2/`, archive pages, and comment pages by their parent URL before caching them. Edits invalidate and queue purges for those exact child URLs. An approved comment or a change to its visibility refreshes the associated post and listing URLs. A private draft edit leaves unrelated pages and the Cloudflare zone intact. For custom listing blocks that depend on a post, append their URLs using the `orchard_page_cache_related_urls` filter.

A body or excerpt edit to an existing public WordPress page refreshes its permalink, split sections and cached URLs that read its content, excerpt, or modification date or time through WordPress. This includes reads on the `wp` hook before the template runs. Page listings that filter or sort by modification time refresh when that timestamp changes. Keyword listings refresh when a published page’s body or excerpt changes and WordPress uses that field to match or rank results, even within the same second. A navigation link alone does not create a content dependency. A new brief published as a post still refreshes the home and archive listings and their cached pagination. Templates that embed raw page fields can register the source during rendering with `do_action( 'orchard_page_cache_read_page_content', $page_id )`.

Each affected URL gets a new revision. Updates purge the previous public URLs when WordPress commits the post fields, including when a later REST field update fails. Changes to password-protected posts refresh public listings. Category additions and removals refresh former and current permalinks. Sites with attachment pages enabled also refresh affected attachment URLs when the parent changes. Unrelated pages keep their disk entries. Editing or deleting a public taxonomy term changes the site-wide revision because articles, menus and listings can display it. Published Site Editor templates, template parts, global styles, navigation and synced patterns trigger a site-wide refresh. Renaming, moving or deleting a hierarchical parent with children also refreshes the site because descendant permalinks can change. Menus, themes, widgets, common presentation settings and the manual clear also use a site-wide revision. Full clears also purge the **entire Cloudflare zone**, including other hostnames and static assets, if edge caching is enabled. A custom integration can call `orchard_page_cache_invalidate_urls( $affected_urls, $public_urls_to_warm )` with canonical absolute URLs after a write, or `orchard_page_cache_invalidate()` for a site-wide change.

New publications refresh their public listings as soon as WordPress commits the post, including when a later REST field fails. Published classic menu items can appear anywhere on the site, so editing an item or changing its menu membership triggers a site-wide refresh. A linked post also triggers that refresh when its permalink or publication status changes, or when the item inherits a changed post title. A fixed menu label keeps its cached pages on title-only edits when the link stays the same.

Customer-only profile edits and standalone view-counter updates keep cached pages warm. For public authors, byline and biography edits refresh their archive, published posts and related listings. Author slug changes also refresh former author and post URLs. Large author archives are processed in batches of 50 posts. Deleting and reassigning a published author can trigger a full refresh.

The `orchard_page_cache_meta_invalidates` filter receives the default decision, meta key, and post ID. Return false for a counter that does not affect your public pages. Return true for `post_views_count` if a page displays or sorts by that counter. Yoast dashboard notification updates also skip public cache invalidation by default. Sites that display those notices publicly can return true for the blog-prefixed `yoast_notifications` user key. Price, stock, featured image and other post metadata refresh the post itself and any cached pages that read the changed field or query posts by that key. A query using pattern matching on meta keys is refreshed on any relevant meta edit. Menu configuration has a site-wide effect. Integrations that read metadata through custom SQL can call the targeted URL invalidation function for their additional routes.

Orchard Page Cache also tracks term, comment and user metadata read through WordPress during rendering. A category image or sort-order edit refreshes that term’s archive and affected listings. An approved comment’s rating edit refreshes its post. Custom user fields such as avatar IDs refresh pages that read them.

Themes and plugins can append their presentation option names to the `orchard_page_cache_invalidating_options` filter. Creating, updating or deleting a registered option refreshes the site. For example, a theme that stores its settings in `astra-settings` can register it with this filter.

```php
add_filter( 'orchard_page_cache_invalidating_options', static function ( $options ) {
	$options[] = 'astra-settings';
	return $options;
} );
```

Pages that render the built-in Query Loop or Latest Posts block, or the classic Recent Posts widget, refresh after public content changes, including when a post first enters a listing or is withdrawn. Pages that render previous or next post links refresh on the same public content changes, including when a link appears for the first time. Pages with the Latest Comments block or the classic Recent Comments widget refresh when an approved comment changes, or when a post with approved comments is published, unpublished, renamed, password-protected or given a new permalink, including a permalink that changes because the post moved to another category.

Orchard records URLs that query the WordPress page list during rendering. Publishing, hiding, deleting, renaming, moving or reordering a listed page refreshes those URLs in both delivery modes. A body-only edit keeps a separate page with the built-in Page List block warm.

Normal WordPress delivery keeps up to 16 response-header and locale variants per URL revision. Orchard checks the full fingerprint before serving a variant. When all slots are occupied, additional variants render dynamically. Early delivery and shared CDN caching still require uniform routes. Early entries are keyed by the request's `Accept-Language` header as well as the URL revision, so a visitor whose browser asks for another language never receives an early copy rendered for a different one. Each URL revision publishes early copies for at most four distinct `Accept-Language` values. Requests with any other value use normal delivery. A Cloudflare edge cache keys only by URL. When a plugin chooses the language per visitor on the same URL, declare those routes so Orchard never marks them for edge caching, even before a visitor in another language has reached the origin:

```php
add_filter( 'orchard_page_cache_negotiated_locale', function ( $negotiated, $path ) {
	return $negotiated || '/' === $path || 0 === strpos( $path, '/shop/' );
}, 10, 2 );
```

Orchard also stops edge caching and early publishing for a URL once it renders that URL in a locale other than the site language.

URL revisions, dependencies and warm and purge jobs live in the indexed `orchard_pc_index` table under the site table prefix. Upgrade copies outstanding jobs before switching reads to the new table. Hourly maintenance removes obsolete index records and legacy options in batches of 250. It also removes expired or superseded manifests and unreferenced bodies after an hour of write-race protection. A current manifest with disk TTL 0 survives cleanup regardless of age. Deactivation removes recognized entries and scheduled hooks, and retains the protected directory.

Automatic warming queues affected public URLs and optionally recent public visits (up to 24 URLs from the previous day). The queue holds up to 100 URLs. Workers send three cookie-free GETs per run by default, configurable from one to eight. They wait for outstanding Cloudflare purges, follow no redirects, and retry temporary failures up to three times. **Warm public pages now** seeds the homepage, recent posts and applicable recent visits, and continues in bounded cron batches even with automatic warming off. The settings screen shows queue counts and the latest result. A fetched dynamic page can remain uncached. Set up a system runner for WordPress cron if normal WP-Cron is disabled.

## Recommended cache profile

In **Settings → Orchard Page Cache**, click **Apply recommended cache profile** to apply the following values to an existing or fresh installation.

| Setting | Profile |
| --- | --- |
| Disk page lifetime | 86,400 seconds (1 day) |
| Cloudflare HTML / browser HTML | 31,536,000 / 60 seconds |
| Public CSS and JS / media | 2,592,000 / 31,536,000 seconds |
| Warming | Affected pages and recent public URLs |
| Images | Use automatic viewport detection on eligible images. |
| Video, iframe and background deferral | Off |
| Guest token refresh | Off |
| Stale-while-revalidate and minification | Off. Orchard serves fresh entries and preserves the source markup outside its media/form features. |

The profile retains your URL exclusions, approved cookie names, early route list, current Cloudflare edge switch, credentials, manually configured or managed Cloudflare rules and static-server/early-delivery opt-ins. It adds the observed private cookie families to any existing exclusion list. On a fresh installation, configure the Cloudflare and static-server sections separately to enable those parts of the profile.

## Pages that stay dynamic

Orchard accepts cookie-free anonymous GET requests to public canonical host/scheme paths. It caches complete 200 HTML documents up to 2 MiB. Unrecognized or mixed query strings, encoded or dotted paths, conditional and range requests, logins, admin, REST, previews, feeds, search, carts, checkout, password-protected posts and common account routes stay dynamic. Redirects, streams, late or private response headers, cookies, unsupported Vary headers, and WordPress's `DONOTCACHEPAGE` flag also cause a bypass. All bypasses that reach the template handler request private, no-store delivery.

Pages that generate guest nonces stay dynamic even when a script encodes the token. Core prepares some nonce-bearing scripts on every page. Orchard allows their registration, then checks the rendered HTML for nonce fields, scripts and token values. A token bypass sends `X-Orchard-Bypass: token`. Plain ten-digit numbers in visible text, structured telephone and timestamp fields, and matching file timestamps on local assets can be cached. Ambiguous nonce-shaped attribute or script values still bypass.

Add private paths or paths that vary by visitor to **Excluded paths**, one per line. For example, `/members` excludes both `/members` and `/members/profile`. Use the full URL path for subdirectory installs. A line containing `/` excludes the entire site. Exclude pages that rely on IP, language headers, custom request headers, server-side sessions, random tokens or device-specific output. Exclude each such route at the edge as well.

For conditional exclusions, use a small site plugin or a theme hook that runs before template rendering:

```php
add_filter( 'orchard_page_cache_bypass', function ( $bypass, $path ) {
    return $bypass || is_page_template( 'regional-offers.php' );
}, 10, 2 );
```

**Selective cookies.** Cookie-bearing requests bypass by default. The exact-name allowlist applies only to cookies you verified cannot change page content. Every incoming cookie must match the list and a simple scalar format. Built-in login, session, authorization, cart, customer, comment and token names retain their bypass. You can add exact exclusions or a trailing `*` for a prefix. The recommended cache profile adds `comment_*`, `woocommerce_*`, `wordpress*`, `xf_*`, `edd_*`, `jetpack*`, `yith_wcwl_session_*`, `yith_wrvp_*`, `wpsc_*`, `ecwid*`, `ec_*` and `bookly*`. The managed edge rules and early reader require cookie-free HTML requests. Public static assets use separate rules and can be cached when a visitor sends cookies.

## Early disk delivery

Enable **Install the Orchard early-delivery drop-in** and enter reviewed public paths, including the subdirectory on a subdirectory installation. To cover a whole uniform section, use a trailing wildcard such as `/news/*`. Enable `define( 'WP_CACHE', true );` in `wp-config.php` before WordPress loads. The administrator controls this setting. The installer preserves foreign or modified `wp-content/advanced-cache.php` files. Check the Early delivery status after saving.

Only list paths that are uniform for every visitor and can be served without ordinary plugins' runtime access checks, redirects, personalization or device/language negotiation. Leave membership, paywall, experiment, location-based and conditionally protected routes on the ordinary WordPress path. After a normal verified render, Orchard can serve a subsequent eligible request at `muplugins_loaded`, before ordinary plugins, the main query and theme rendering. The early reader checks the canonical host/scheme, exact path, request headers, cookies, opt-outs, plugin activation, current database revisions, singular visibility, stored headers, expiry and checksum. Request headers must come from a fixed list: ordinary browser navigation headers, standard proxy and CDN headers (`X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Port`, `X-Real-IP`, `True-Client-IP`, `Via`, `CDN-Loop`, `X-Request-ID`, `CF-Connecting-IP`, `CF-Ray`, `CF-Visitor`) and prefetch signals (`Sec-Purpose`, `Purpose`). `X-Forwarded-Proto` and `CF-Visitor` must name the same scheme that WordPress sees on the origin connection. `X-Forwarded-Port` must equal the public port of the site address, 443 or 80 when the address names none. A conflicting forwarded scheme or port, or an unrecognized request header, sends the request through normal delivery. Requests carrying `DNT` or `Sec-GPC` bypass both early and normal disk caching so the theme and plugins can render the visitor’s consent-dependent content. Orchard can publish up to four distinct Accept-Language header values per URL revision. Additional values use normal delivery. A successful early read reports `EARLY-HIT`. An existing custom `orchard_page_cache_bypass` filter prevents publishing early entries.

For an earlier read on a single-site installation, you can also set `define( 'ORCHARD_PAGE_CACHE_FAST_BOOTSTRAP', true );` in `wp-config.php` before WordPress loads. This opt-in requires the Orchard early-delivery drop-in and the same reviewed paths. Use it only when those pages can be served before object-cache initialization. Remove the constant to return to the usual early reader.

With the constant set, Orchard first tries to serve the request inside `advanced-cache.php`, before WordPress loads its database class. It locates a manifest by URL and `Accept-Language`, validates the cache directory and verifies the HTML checksum. It then opens a short-lived database connection and checks activation, settings, directory, epoch, URL revision, singular visibility and purge state in one query. A visibility change committed during the file read prevents replay. If a delayed writer replaced the manifest with an older revision, the database-stage reader can recover the current entry and repair the manifest with its original expiration.

The drop-in reader serves only installations in the default cache location with a canonical home URL at the domain root and no explicit port. Requests with a query string, a mixed-case host or an unrecognized header continue through WordPress, as do installations with `ORCHARD_CACHE_DIR`, must-use plugins, a `db.php` drop-in, `MYSQL_CLIENT_FLAGS`, custom home or site URL constants, or any WordPress hook registered in `wp-config.php`. Sites with a PHP shutdown callback that requires a fully initialized WordPress installation should leave fast bootstrap disabled. With an external object cache, it recognizes only reviewed Orchard Object Cache loaders and the matching 1.3.23 runtime. Orchard verifies their checksums when it publishes the copy and records their file signatures, so the reader only compares signatures. A signature mismatch sends the request through the existing readers, which check the runtime files before repairing the manifest.

The database-stage reader runs after WordPress connects to the database. It reads the active plugins, settings and page revision together, then checks freshness and post visibility again after verifying the cached HTML. The earlier stage requires a canonical home URL at the domain root with no explicit port. Requests with a query string continue through WordPress, as do installations with must-use plugins, custom object caches, custom home or site URL constants, or conflicting startup hooks. With an external object cache, the earlier stage recognizes only reviewed Orchard Object Cache loaders and the matching 1.3.23 runtime. Changing those PHP files, updating to an unrecognized runtime or registering a WordPress shutdown action restores the usual startup sequence. A successful read at any stage reports `EARLY-HIT`.

Cloudflare coverage alone does not enable early delivery. Add each uniform public path to the reviewed list. For a path covered by Orchard’s managed HTML rule, check that the Cloudflare credentials are configured and the rule status is **Synchronized.** A full WordPress render must first produce a verified, uniform page in the site language. If the path previously had an origin-only copy, purge that URL to trigger a new render.

On a cookie-free, query-free request, the early reader checks the current database epoch, URL revision, locale and purge state before allowing Cloudflare to store the response. A pending URL or zone purge sends the request through normal delivery with CDN caching withheld. An eligible `EARLY-HIT` uses the configured Cloudflare lifetime, capped at the remaining disk lifetime when the entry expires. Browser caching stays private.

Reviewed paths outside the managed rule, including paths with a `contact` segment such as `/en/contact/`, can return `EARLY-HIT` with `Cloudflare-CDN-Cache-Control: no-store`. Sites with manual Cloudflare rules continue to use normal delivery.

## Media

**Automatic viewport detection** keeps responsive image URLs in the HTML and uses native lazy loading. Once the browser lays out the page, Orchard promotes eligible images intersecting the first viewport to eager loading. Images and pictures using responsive auto sizes keep native lazy loading so the browser can select the correct source. Orchard requests high priority for the largest visible eligible image with automatic priority when the page has no image with explicit high priority. With fixed-skip enabled, the first N eligible images without a loading hint keep their original loading behavior in the HTML. Images already marked lazy remain eligible for promotion and do not consume the allowance. Detection runs once per visit and uses no stored visitor measurements. With JavaScript unavailable the browser handles loading. Orchard applies this mode on activation when no image loading method has been saved. It respects existing image priorities supplied by WordPress or the theme.

The other image loading methods are **Native browser loading** and **JavaScript source deferral**. Source deferral moves the real image URLs and responsive picture sources into data attributes, preserves sizes and dimensions, and restores sources near the viewport. The original image or picture is included for browsers with scripting disabled. Browsers without IntersectionObserver restore image sources immediately. Native mode keeps image URLs in place. Optional fixed-skip holds back the first N images from deferral. Explicit eager/high-priority images, common hero/logo/banner classes and `data-orchard-keep` are respected.

Video optimization changes the default preload or `preload="metadata"` to `none` until the video is near the viewport. URLs, native controls and tracks remain available for playback with JavaScript disabled. Autoplay, explicit eager, high-priority and explicit auto/none preloads are preserved. The iframe option adds native lazy loading to unmarked iframes.

For an optional deferred CSS background, put `data-orchard-background="/images/example.webp"` on the target and supply its normal CSS background for uncached pages. Use a root-relative local raster image path. Orchard applies a class that suppresses the background until intersection only when the observer is available. Preserve layout with the element's ordinary dimensions.

## Explicit public guest token refresh

Ordinary nonce-generating forms stay dynamic. For a public guest-only form you control, enter its exact dedicated action under **Public guest token actions** and replace the form's nonce field with the following helper or shortcode:

```php
echo orchard_page_cache_guest_nonce_field( 'orchard_public_survey', 'survey_key' );
```

```text
[orchard_guest_nonce action="orchard_public_survey" name="survey_key"]
```

The namespace is reserved for public guest actions. Keep authorization and submission validation in the form handler. A script fills the field via a same-origin POST without credentials, refreshes periodically, and refreshes after history restoration. The endpoint checks the exact allowlist, rejects authenticated/session requests, privileged action names and customized guest nonce identities, and emits no-store. The placeholder contains a live-form link for failed or disabled JavaScript. Removing an action restores dynamic rendering. Core REST/admin nonces and arbitrary script tokens cannot be fetched by this endpoint.

## Optional public static headers

WordPress file-modification policy applies to the optional early-delivery drop-in and removal of legacy Apache rules. If removal fails during deactivation or deletion, the plugin lists the affected paths and keeps their ownership records. Restore permissions or have your deployment administrator remove the verified plugin-owned files, then retry.

Enable **Show Apache browser-cache rules for public static assets** to preview rules using your configured lifetimes. Review the listed WordPress theme, plugin and upload directories. Apply the rules through your server configuration only where the matched files are public. On upgrade Orchard removes legacy rules it can verify by their saved hash. Administrator-edited files are preserved. Apache 2.4 with `mod_headers` and a compatible `AllowOverride` policy is required. The rules use `setifempty` on physical files so an existing Cache-Control value takes precedence. Verify a real static asset and private/excluded paths after installation. File contents and URLs are unchanged; use versioned static asset URLs when using long browser lifetimes.

For Nginx, configure equivalent locations in the site's server block, adapted to your actual public paths and any pre-existing access restrictions. Keep private uploads outside the listed locations. The separate deny rule for Orchard's page-cache directory still applies.

```nginx
location ~* ^/wp-content/(?:themes|plugins|uploads)/.+\.(?:css|js|mjs)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=2592000";
}
location ~* ^/wp-content/(?:themes|plugins|uploads)/.+\.(?:avif|gif|jpe?g|png|svg|webp|ico|mp4|webm|ogg|mp3|woff2?)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=31536000";
}
```

## Campaign links

**Share the clean page cache for recognized campaign parameters** is enabled by default. Anonymous visitors keep the full URL for browser analytics. A URL containing only the following exact parameter names can read the clean page’s cached HTML.

`utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `utm_id`, `utm_source_platform`, `utm_creative_format`, `utm_marketing_tactic`, `fbclid`, `gclid`, `msclkid`, `gbraid`, `wbraid`, `gad_source`.

Supported Matomo campaign tags include `mtm_source`, `mtm_medium`, `mtm_campaign`, `mtm_keyword`, `mtm_cid`, `mtm_content`, and their six `pk_` equivalents. Mailchimp campaign links can use `mc_cid`.

Use **Campaign tags to keep at the origin** for tags your site uses to record attribution in PHP or change the rendered page. Any URL containing one of those tags bypasses Orchard’s shared HTML cache and managed campaign rewrite, including when it also contains an enabled tag.

For example, `/article/?utm_source=newsletter` can hit the entry for `/article/`. Adding `&preview=true` bypasses the shared cache. If a tagged request reaches WordPress before the clean entry exists, Orchard serves that request privately and queues the clean URL when warming is enabled. Only a clean render can populate the shared entry. Exclude landing pages that use campaign parameters to change server-rendered content or record attribution in PHP.

With Cloudflare rule management and campaign sharing enabled, Orchard creates a URL Rewrite Rule for eligible anonymous campaign-only requests. The rule removes the campaign query before the Cache Rule looks up the clean edge entry. Orchard checks the original parameter names as well as the rewritten URL. A tagged request that reaches WordPress can still hit disk. [Cloudflare setup](https://github.com/stephanelee/wordpress/blob/main/plugins/orchard-page-cache/install.md#share-campaign-links-at-the-edge)

## Optional Cloudflare HTML caching

Content edits use Cloudflare URL purges in batches of up to 30 files. Full clears and broad site changes clear the whole zone. By default, adding a new URL when 500 distinct purges are queued also requests a full zone purge, including other hostnames and static assets in that zone. The `orchard_page_cache_purge_limit` filter adjusts the threshold (minimum 30). Configure request-time rules first because a warmed edge can respond without contacting WordPress.

1. Set `ORCHARD_CF_ZONE_ID` and `ORCHARD_CF_API_TOKEN` in `wp-config.php`. For purges, scope the token to the zone with **Cache Purge** permission. For optional rule management, Cloudflare's setup guide also lists **Zone → Cache Rules → Edit**, **Account Rulesets → Edit** and **Account Filter Lists → Edit**. Managed campaign rewrites also require **Zone → Transform Rules → Edit**. Limit resources to the intended account and zone. Keep a purge-only token when you manage rules manually. [Cloudflare's Cache Rules API requirements](https://developers.cloudflare.com/cache/how-to/cache-rules/create-api/).
2. For a new site, leave **Manage Orchard Cloudflare cache and campaign rules** and **Apply the rule to eligible public pages across this site** selected. Enable Cloudflare HTML caching and save. Orchard creates the HTML Cache Rule and, when campaign sharing is enabled, the campaign URL Rewrite Rule for the site’s hostname and installation path. To restrict coverage to an exact list, turn off site-wide eligibility and enter the reviewed public paths.
3. Add custom private routes to **Excluded paths**. Requests carrying cookies, credentials, `DNT`, `Sec-GPC`, or functional query strings, WordPress administration, contact and account routes are excluded from the public HTML rule. Public assets use Cloudflare's normal static caching. Cloudflare must respect the origin's cache policy. Review any Workers, APO and Page Rules that can independently cache HTML.
4. In **Cloudflare CDN**, select **Check Cloudflare now**. Confirm a public page returns `CF-Cache-Status: HIT` and a cookie-bearing request to that same page bypasses the edge.

```php
define( 'ORCHARD_CF_ZONE_ID', 'your-32-character-zone-id' );
define( 'ORCHARD_CF_API_TOKEN', 'your-zone-scoped-token' );
```

Anonymous GET requests can send a browser HTML Accept header or the exact wildcard `Accept: */*` used by curl. To apply the updated rule on an existing installation, select **Reconcile configured integrations** in Orchard settings.

The manager reuses its public rule on subsequent saves. On reconciliation, it updates the earlier managed public rule before retiring its legacy bypass rule. It reports a conflict if another active Cache Rule also enables eligibility. Sites with externally managed rules can keep automatic management disabled. Existing saved settings retain their management and path preferences. For manually managed HTML and campaign rules, exclude requests carrying either `DNT` or `Sec-GPC` before cache lookup or URL rewriting.

**Origin policy and failures.** Verified public pages request `Cache-Control: private, max-age=60` by default. This permits a short browser copy and directs general shared proxies to keep the HTML private. Bypasses request no-store. Browser-cacheable HTML varies by `Cookie`, `Authorization`, `DNT` and `Sec-GPC` so a change in session or privacy preference prompts a fresh lookup. A purge cannot recall an already delivered browser copy. All intermediary caches must respect these directives and preserve cookie and authorization headers. With edge mode enabled it emits `Cloudflare-CDN-Cache-Control: public, max-age=N` only after qualifying and successfully storing a page, or when serving a valid entry. Cloudflare gets its configured HTML TTL (31,536,000 seconds by default), capped at the remaining disk lifetime. With the default 1-day disk TTL, edge copies last at most a day. A disk TTL of 0 leaves the configured HTML TTL in place. All other pages default to edge no-store. Cloudflare consumes its dedicated header before sending the response downstream. [Cloudflare header precedence](https://developers.cloudflare.com/cache/concepts/cdn-cache-control/).

Invalidation records a pending purge before the network call. After an edit the plugin sends one purge batch at request shutdown. Each request has a 15-second timeout. If cURL reports a DNS failure or a failure to connect, Orchard retries the batch once immediately. Orchard checks both the HTTP status and Cloudflare's success flag before removing queued work. WP-Cron retries with increasing delays up to one hour. While a purge is pending, new origin responses request edge no-store. Already-cached public pages can remain at the edge until the purge succeeds or their TTL expires. Configure a system runner for WordPress cron if normal WP-Cron is disabled. After fixing credentials, check **Settings → Orchard Page Cache** for the pending status and last error. [Cloudflare purge API](https://developers.cloudflare.com/api/resources/cache/methods/purge/).

To turn the integration off, disable the eligible HTML rule, uncheck the setting, and keep credentials available until the final purge succeeds. Deactivating the plugin stops its cron runner. If the last purge failed, clear the zone in the Cloudflare dashboard before re-enabling a rule for the affected paths.

**Rule ownership and shutdown.** The manager records installation-specific rule references. It reconciles the public HTML and campaign URL rules by reference in their respective zone rulesets. Other rules retain their definitions and relative ordering. Use **Reconcile configured integrations** after fixing permissions or an API error. To retire manually installed rules, remove them yourself. For Orchard-managed rules, turn management off with credentials available. During deactivation, the plugin attempts to remove its rules and purge cached HTML before its origin protections stop. If Cloudflare cleanup fails, WordPress still deactivates the plugin. The Plugins screen or WP-CLI reports the failure. If you uninstall before cleanup succeeds, the database retains the installation’s rule reference and the flags for outstanding rules. After reinstalling, restore the credentials for the same zone and use **Reconcile configured integrations** to retry. For manual cleanup, remove the owned rules in Cloudflare and purge cached HTML. If an administrator has independently verified removal of all owned rules in Cloudflare, delete the ownership flags with `wp option delete orchard_pc_remote_rules` and `wp option delete orchard_pc_remote_campaign` to clear the stale local ownership records. Reactivation restores enabled integration settings and reports individual failures. Use Cloudflare Trace and a warmed-URL cookie test to verify the zone after deployment.

The managed Cloudflare rule checks only cookie-free requests. Allowlisted analytics cookies can use the origin disk cache. Public frontend edits queue edge purges for WP-Cron. On sites with WP-Cron disabled, run due events with your external scheduler. For multilingual sites whose URL determines the language, the `orchard_page_cache_url_locale` filter receives the default empty string and URL path. Return the exact WordPress locale for that path. Leave it empty for negotiated languages.
