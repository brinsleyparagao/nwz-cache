# NIBWOZ Cache

Page cache for WordPress with early delivery, optional sitemap preloading and optional HTML, CSS and JavaScript optimizations. Conservative defaults, no external calls, no tracking.

- **Requires:** WordPress 7.0+ and PHP 8.3+ (tested with WordPress 7.1.5 and PHP 8.3)
- **Scope:** single site (multisite is not supported yet)
- **Admin screen:** Tools → NWZ Cache
- **Languages:** English, with a bundled Brazilian Portuguese (pt_BR) translation
- **License:** [GPLv2 or later](LICENSE)

## Features

**Page cache**
- Stores the final HTML of public pages on disk and serves it to logged-out visitors.
- Caches only `GET` requests with HTTP 200, HTML content, no session cookies, no `Set-Cookie`, no private `Cache-Control` and no CSP nonce.
- Never caches the admin, login, REST API, AJAX, cron, previews, password-protected posts, search, 404, feeds, cart, checkout or account pages.
- Stores only the canonical address of each page, so case or accent variants never serve another page's content.
- Optional early delivery through the `advanced-cache.php` drop-in, with a one-click, backed-up and reversible `WP_CACHE` change in `wp-config.php`.
- Smart purging: editing a post clears the post, the home page, its archives and related pages; menu, theme, widget and plugin changes clear everything.

**Preloading** (optional, off by default)
- Warms the pages of the sitemaps you choose, with a Start button or automatically every 6 hours, 12 hours, day or week.
- Detects sitemaps from robots.txt, WordPress core and SEO plugins.
- Runs in small slices through WP-Cron and only visits addresses of your own site.

**Optimizations** (all off by default)
- HTML minification, CSS and JavaScript minification and combining, selective `defer`, delay until the first interaction, preload of priority fonts and images, extra lazy loading.
- Critical CSS for the home page, generated on your own server.

**Diagnostics**
- Delivery layer, `WP_CACHE` state, drop-in status, cache folder, other performance plugins, server environment and an optional Redis connection test.

## Installation

1. Download `nibwoz-cache.zip` from the [releases](../../releases) page.
2. In WordPress, go to Plugins → Add New Plugin → Upload Plugin, choose the zip and activate it.
3. Open Tools → NWZ Cache. The cache works right away through the plugin's PHP layer.
4. Optional: in **Cache → Early delivery**, install the drop-in and set `WP_CACHE`.
5. Optional: in **Preload**, turn preloading on, choose the sitemaps and click **Start**.
6. Optional: in **Optimization**, turn on one feature at a time and check the site as a logged-out visitor.

## Check that it works

Open the site in a private window, or run:

```bash
curl -sI https://example.com/ | grep -i x-nwz-cache
```

The first request shows `MISS; stored=1`; the next ones show `HIT` (`layer=early` with the drop-in, `layer=plugin` without it).

## Privacy and external requests

NIBWOZ Cache does not contact any external service, does not collect data and does not track users.

- Preloading and critical CSS only request pages of your own site. Addresses outside the site are refused.
- The optional Redis test connects only to the host defined in your own `wp-config.php`, and only when you click it.
- The admin interface fonts are bundled with the plugin. Nothing is loaded from a CDN.

## Uninstall

Cache files, the plugin's own drop-in and the managed `WP_CACHE` line are always removed. Settings and the preload queue table are removed only if **About → Uninstall → Delete all data on uninstall** is turned on. Site content and third-party files are never touched.

## Repository layout

| Path | Contents |
|---|---|
| `nibwoz-cache.php` | Plugin header and bootstrap |
| `includes/` | Cache engine, drop-in, `wp-config.php` handling, preloading, optimizations, admin screens |
| `assets/` | Admin CSS and JavaScript; `assets/nibwoz-ui/` is the NIBWOZ UI admin kit (bundled, unchanged) |
| `languages/` | POT template and the pt_BR translation |
| `readme.txt` | WordPress.org readme, with the full changelog |

## Development

This repository holds the plugin exactly as it is installed. The test suites (unit, integration, browser and interface) and the internal technical notes are kept in the development source package and are not published here. Every release passes WordPress Coding Standards (security and i18n), PHPCompatibilityWP and [Plugin Check](https://wordpress.org/plugins/plugin-check/) with 0 errors and 0 warnings.

## Changelog

See the changelog in [readme.txt](readme.txt).

## Support

- Knowledge base: https://central.nibwoz.com/knowledgebase
- Open a ticket: https://central.nibwoz.com/submitticket.php?step=2&deptid=1
- Email: falecom@nibwoz.com

## License

NIBWOZ Cache is free software released under the [GNU General Public License, version 2 or later](LICENSE), the same license as WordPress. Copyright (C) 2026 Brinsley Aragão / NIBWOZ.

The bundled Manrope and Changa fonts are licensed under the SIL Open Font License 1.1 (see `assets/nibwoz-ui/fonts/`).

---

**Português:** plugin de cache de páginas para WordPress, com interface em inglês e tradução pt_BR incluída.
