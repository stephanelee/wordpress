# Use Cloudflare CDN with Orchard Page Cache

We recommend Cloudflare CDN with Orchard Page Cache. Cloudflare can serve static assets and eligible public HTML near visitors. Orchard can purge cached pages when WordPress content changes.

## Enable the CDN for public assets

With your domain active on Cloudflare, open **DNS → Records** and set the site's web hostname to **Proxied** (orange cloud). Static asset delivery works without an API token. [Cloudflare proxy status](https://developers.cloudflare.com/dns/proxy-status/)

## Create a token for Orchard Page Cache

If you also want Cloudflare to cache public HTML and purge it when WordPress content changes, install and activate Orchard Page Cache. Its integration uses a Cloudflare zone ID and API token. [Orchard Page Cache installation guide](README.md)

1. In Cloudflare, select your website. On **Overview**, scroll to **API** and copy the **Zone ID**. [Find your zone ID](https://developers.cloudflare.com/fundamentals/account/find-account-and-zone-ids/)
2. Open **My Profile → API Tokens → Create Token**. Choose the custom token option and name it for the site, for example `Orchard Page Cache – example.com`. [Open API Tokens](https://dash.cloudflare.com/profile/api-tokens)
3. Add the **Zone → Cache Purge → Purge** permission. Under **Zone Resources**, choose **Include → Specific zone** and select your website. This is sufficient when you manage the HTML cache rule yourself. [Cloudflare purge API](https://developers.cloudflare.com/api/resources/cache/methods/purge/)
4. If Orchard will manage the cache rule, also grant **Zone → Cache Rules → Edit**. Cloudflare’s Cache Rules setup guide also lists **Account Rulesets → Edit** and **Account Filter Lists → Edit**. For Orchard to manage campaign rewrites, grant the token **Zone → Transform Rules → Edit** for this site. Scope account permissions to the account that owns the site. [Cloudflare Cache Rules setup](https://developers.cloudflare.com/cache/how-to/cache-rules/create-api/)
5. Select **Continue to summary**, review the permissions and resources, then select **Create Token**. Copy the secret while it is visible and store it in your password manager or hosting secret store. [Cloudflare token creation guide](https://developers.cloudflare.com/fundamentals/api/get-started/create-token/)

## Connect WordPress and verify a hit

Set the following constants in your site's private `wp-config.php` before WordPress loads. Replace the placeholders with the values from Cloudflare. Keep the token out of Git.

```php
define( 'ORCHARD_CF_ZONE_ID', 'YOUR_ZONE_ID' );
define( 'ORCHARD_CF_API_TOKEN', 'YOUR_API_TOKEN' );
```

1. Open **Settings → Orchard Page Cache**. Add any site-specific private or personalized routes to **Excluded paths**.
2. Select **Enable Cloudflare HTML headers and purge on changes**. Select **Manage Orchard Cloudflare cache and campaign rules** if you granted rule-management permissions. For a purge-only token, configure the rule manually and leave that option off. Save the settings. A full clear purges the entire Cloudflare zone. [HTML cache rule and exclusion details](src/orchard-page-cache/docs/operations.md#optional-cloudflare-html-caching)
3. Under **Cloudflare CDN**, select **Check Cloudflare now**. A `CF-Cache-Status: HIT` on an anonymous request to a public page confirms Cloudflare served the cached HTML.

## Share campaign links at the edge

Enable **Share the clean page cache for recognized campaign parameters**, **Enable Cloudflare HTML headers and purge on changes**, and **Manage Orchard Cloudflare cache and campaign rules**. Saving the settings creates the campaign URL Rewrite Rule. Its Cloudflare description begins with **Orchard Page Cache | campaign URLs**. On upgrade, an installation with rule management enabled schedules reconciliation through WP-Cron. Select **Reconcile configured integrations** to apply it immediately or retry after changing permissions.

The rewrite covers the same hostname, public paths and anonymous HTML requests as the HTML Cache Rule. It removes Orchard’s recognized campaign parameters when they are the only query parameters. Visitors retain their original URL for browser analytics. Mixed queries such as a search with a campaign tag retain their parameters. Disabling campaign sharing removes the Orchard-owned rewrite. Sites that manage rules manually can configure the rewrite in Cloudflare’s dashboard. [Cloudflare URL Rewrite Rules](https://developers.cloudflare.com/rules/transform/url-rewrite/create-api/)

To verify, warm the clean page, then visit it with two different campaign values from the same Cloudflare location. Look for HTTP 200 and `CF-Cache-Status: HIT` on the first visit to each new value. A functional query such as `?s=example&utm_source=newsletter` should bypass HTML caching.
