# Orchard Page Cache settings

Open **Settings → Orchard Page Cache** in WordPress. On a new installation, public pages are cached on disk and refreshed when their content changes. Cloudflare, early delivery and Apache rules are optional. The defaults below are for a fresh installation. The **Apply recommended cache profile** button changes several of them.

## Page lifetimes

A page can have three cached copies. The disk copy lets WordPress serve a page without rendering the theme again. The browser copy lets a returning visitor reuse a page. The Cloudflare copy can serve many visitors without contacting your server.

| Setting | Default | What it controls |
| --- | --- | --- |
| Disk lifetime in seconds (0 keeps the page until purge) | 86,400 (1 day) | How long a disk copy can be served without a relevant edit. Range 0–86,400. The limit refreshes pages that show changes the plugin can't detect, such as theme option panels. Use 0 to keep copies until a relevant edit or cache clear. A positive value also caps browser and Cloudflare freshness at the remaining disk lifetime. |
| Public HTML browser lifetime in seconds (0 requests no-store) | 60 | How long a visitor’s browser can reuse eligible HTML. Range 0–31,536,000. Use 0 to request no browser storage. A site purge cannot recall a fresh copy already in a visitor’s browser. |
| Cloudflare HTML lifetime in seconds | 31,536,000 (1 year) | How long Cloudflare can reuse eligible HTML when the Cloudflare integration is enabled. Range 1–31,536,000. A successful purge can remove a copy sooner. |

## Cache warming

Warming means the plugin requests a public URL to fill its cache before the next visitor arrives. Scheduled batches use WP-Cron.

| Setting | Default | What it controls |
| --- | --- | --- |
| Warm affected URLs after public changes | On | Queue eligible pages for warming after edits. Turning this off still invalidates the old page. The next eligible visitor can fill the cache. |
| Include recently visited public URLs when warming | On | Record eligible public visits locally and include up to 24 URLs from the previous day when recent pages are queued. |
| Maximum warm requests per run | 3 | Fetch 1–8 URLs per batch. A smaller batch reduces the burst of requests to your origin. Remaining work stays queued. |

## Paths, cookies and campaign links

Enter one value per line in each list. Use paths beginning with `/`, including the installation directory if WordPress lives in a subdirectory.

| Setting | Default | What to enter or enable |
| --- | --- | --- |
| Excluded path prefixes | Empty | Add sections that must stay dynamic. For example, `/members` excludes both `/members` and `/members/profile`. A single `/` excludes the whole site. Built-in exclusions already cover common account, cart and checkout paths. |
| Verified non-personalizing cookie names (exact) | Empty | By default, a request with a cookie bypasses the shared page. Enter an exact name such as `_ga` only after confirming that the cookie never changes the HTML on your site. Every cookie on the request must qualify. This allowlist applies to normal disk delivery. Early delivery and the managed Cloudflare rule require cookie-free requests. |
| Additional private cookie names or prefixes ending in * | Empty | Force a bypass for an exact cookie such as `display_mode` or a family such as `store_pref_*`. Private-cookie rules take priority over the allowlist. Login, session and cart cookies already have built-in protection. |
| Share the clean page cache for recognized campaign parameters | On | Allow a link such as `/guide/?utm_source=newsletter` to reuse the cached `/guide/` page. An unrecognized parameter makes the request dynamic. Only a clean request can create the shared copy. |
| Campaign tags to keep at the origin (one recognized name per line) | Empty | Enter a recognized tag such as `utm_campaign` if PHP reads it for attribution or changes the page. Any request containing that tag bypasses shared HTML caching and the managed Cloudflare campaign rewrite. [Recognized campaign tags](operations.md#campaign-links) |
| Public guest token actions (orchard_public_* names) | Empty | For a guest form you control, enter its exact action, such as `orchard_public_survey`, and use the plugin’s form helper or shortcode. The browser fetches a fresh token after loading the page. Any guest can obtain the same token for that action. Enforce permissions, submission validation and abuse limits in the form handler. Leave this empty for ordinary WordPress forms. [Guest form example](operations.md#explicit-public-guest-token-refresh) |

## Media loading

| Setting | Default | What it controls |
| --- | --- | --- |
| Optimize media on eligible pages | On | Master switch for the image, video, iframe and background options below. Turn it off to let the theme and WordPress handle media loading. |
| Lazy-load eligible images | On | Defer eligible images using the selected method. Explicitly eager and high-priority images keep their loading behavior. |
| Image loading method | Automatic viewport detection | **Native browser loading** keeps image URLs in the markup and lets the browser schedule them. **Automatic viewport detection** uses native lazy loading and checks the first screen on each visit. The fixed-skip setting keeps the first eligible images without a loading hint discoverable before layout. Images already marked lazy still qualify for detection. **JavaScript source deferral with noscript fallback** restores image sources near the viewport and supplies the original markup when scripting is disabled. |
| Keep the first N eligible images eager | On | Skip plugin deferral at the start of the page so above-the-fold images can load promptly. This leaves their original markup in control. |
| Image count for fixed-skip mode | 2 | Number of initial images to skip when the preceding switch is on. Range 0–50. For example, 2 can leave room for a logo and a lead image. |
| Load video metadata near the viewport | On | Delay eligible videos’ metadata downloads until they approach the viewport. Autoplay videos and videos with an explicit auto or none preload keep their behavior. |
| Lazy-load eligible iframes | Off | Add native lazy loading to eligible iframe embeds, such as a map farther down an article. |
| Defer marked background images | Off | Defer backgrounds explicitly marked in your theme, for example with `data-orchard-background="/images/feature.webp"`. Keep the normal CSS background and element dimensions in the theme. [Media markup](operations.md#media) |

## Cloudflare and early delivery

| Setting | Default | What it controls |
| --- | --- | --- |
| Enable Cloudflare HTML headers and purge on changes | Off | Send Cloudflare caching headers for eligible pages and queue purges when content changes. Configure the zone ID and API token before enabling this. A full clear purges the **entire Cloudflare zone**, including other hostnames and static assets. [Cloudflare setup](../readme.txt) |
| Manage Orchard Cloudflare cache and campaign rules | On for a fresh installation | With the Cloudflare integration enabled, let Orchard Page Cache maintain its HTML Cache Rule and, when campaign sharing is on, its campaign rewrite rule. Turn this off if you manage those rules yourself. |
| Apply the rule to eligible public pages across this site | On for a fresh installation | Let the managed rule cover eligible pages across this site. Turn it off to restrict coverage to the exact paths below. Path exclusions still apply. |
| Public HTML paths when site-wide eligibility is off (exact) | Empty | Enter each public path for the restricted Cloudflare rule, for example `/` and `/about/` on separate lines. An entry covers that path only. |
| Install the Orchard early-delivery drop-in | Off | Install the optional `wp-content/advanced-cache.php` reader and set `WP_CACHE` to true yourself in `wp-config.php` to enable it. Eligible hits on reviewed paths can skip ordinary plugins and the theme. Reviewed paths covered by a synchronized Orchard-managed Cloudflare rule can also use early delivery after a verified render. Manual Cloudflare rules use normal delivery. |
| Reviewed uniform public paths for early delivery (exact or a section such as /news/*) | Empty | Add an exact path such as `/about/`, or `/news/*` after checking the whole section. Every visitor must be able to receive the same public HTML without runtime access checks or redirects. Keep paywalls, member pages and personalized routes out of this list. [Early delivery requirements](operations.md#early-disk-delivery) |

## Browser caching for static files

| Setting | Default | What it controls |
| --- | --- | --- |
| Show Apache browser-cache rules for public static assets | Off | Preview rules and asset directories for manual server configuration. The server must honor those rules. They set a browser cache header where one is absent. [Directories and server requirements](operations.md#optional-public-static-headers) |
| Public CSS and JavaScript browser lifetime in seconds | 2,592,000 (30 days) | Browser freshness for matching stylesheets and scripts under the Apache rules. Range 0–31,536,000. Use versioned asset URLs so visitors can pick up edits promptly. |
| Public images, video, audio and fonts browser lifetime in seconds | 31,536,000 (1 year) | Browser freshness for supported media and font files under the same rules. Range 0–31,536,000. For both static lifetimes, 0 sets `max-age=0`, allowing storage but requiring revalidation before reuse. |

## Buttons and status

| Button | What happens |
| --- | --- |
| Save settings | Apply the form values. Changing saved settings invalidates the page cache and reconciles affected integrations. If Cloudflare edge caching was on or is being enabled, the change requests a full zone purge. |
| Check Cloudflare now | With edge caching enabled, request the public homepage without cookies up to twice. **Working** means the check saw an HTML cache hit at Cloudflare. The panel also shows the check time, credential status and pending purges. |
| Clear all cached pages | Invalidate all disk pages. With Cloudflare edge caching enabled, also request a full zone purge. Use this after editing a theme template directly. |
| Warm public pages now | Queue the homepage, up to 15 recent public posts and applicable recently visited URLs. Start a batch and let WP-Cron continue the queue, even when automatic warming is off. |
| Reconcile configured integrations | Retry the saved early-delivery, Apache and Cloudflare rule configurations. Use after correcting file permissions or Cloudflare credentials, then check **Status** for the result. |
| Apply recommended cache profile | Apply a preset immediately. It sets the lifetimes shown above, enables campaign sharing and warming, and selects automatic viewport detection. It turns off video, iframe and background deferral, clears the guest token action list and adds private-cookie exclusions. It keeps your path lists and infrastructure switches. [Full profile](operations.md#recommended-cache-profile) |

A warning on the Plugins and Orchard settings screens identifies storage setup failures. **Status** shows the number of queued warm requests, the latest warming result, and the state of Cloudflare rules, early delivery and each configured Apache directory. To verify disk caching, request the same public page twice at the origin without cookies and check for `X-Orchard-Cache: HIT` or `EARLY-HIT` on the second request. [Verification steps](operations.md#verify-the-cache)
