# Orchard Page Cache changelog

## 1.2.16

- Move the operations guide to docs/operations.md.

## 1.2.15

- Make plugin screens, guest form messages and operational statuses translatable.
- Delete Page Cache options and metadata on uninstall.

## 1.2.14

- Add directory metadata, the distribution license and Cloudflare service disclosures.

## 1.2.13

- Recognize 12 Matomo campaign parameters and Mailchimp’s `mc_cid` in standard delivery, early delivery, and managed Cloudflare rules.
- Sites can exclude individual campaign tags in settings to preserve origin-side attribution or content selection.

## 1.2.12

- Orchard now creates and maintains a Cloudflare campaign URL Rewrite Rule when managed HTML caching and campaign sharing are enabled. Tagged visits can reuse the clean page’s edge entry.
- The rewrite follows the configured public paths, exclusions and campaign parameter names. Turning campaign sharing off removes the installation’s rewrite. Reconciliation retries rule creation or cleanup after an API error.

## 1.2.11

- Pages that render WordPress’s built-in Page List refresh when a listed page is published, hidden, deleted, renamed, moved, or reordered. Editing only the listed page’s body keeps a separate directory page warm.
- Classic menus refresh after item edits and menu membership changes. Links to posts refresh when their destination URL, publication status, or inherited title changes. A fixed menu label stays cached on title-only edits.
- Publishing a post refreshes its public listings as soon as WordPress saves the post, including when a later REST field update fails.
- The upgrade starts a fresh cache generation so existing entries can record their Page List dependencies.

## 1.2.10

- Refreshed old and new public URLs after changes to posts, taxonomy relationships, and attachment pages.
- Standard and early delivery respect the response’s cache lifetime and visitor-specific response headers.
