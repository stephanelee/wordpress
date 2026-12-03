# Orchard Page Cache changelog

## 1.2.11

- Pages that render WordPress’s built-in Page List refresh when a listed page is published, hidden, deleted, renamed, moved, or reordered. Editing only the listed page’s body keeps a separate directory page warm.
- Classic menus refresh after item edits and menu membership changes. Links to posts refresh when their destination URL, publication status, or inherited title changes. A fixed menu label stays cached on title-only edits.
- Publishing a post refreshes its public listings as soon as WordPress saves the post, including when a later REST field update fails.
- The upgrade starts a fresh cache generation so existing entries can record their Page List dependencies.

## 1.2.10

- Refreshed old and new public URLs after changes to posts, taxonomy relationships, and attachment pages.
- Standard and early delivery respect the response’s cache lifetime and visitor-specific response headers.
