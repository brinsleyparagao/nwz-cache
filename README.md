# NIBWOZ Cache

Page cache with early delivery, optional sitemap preloading and HTML, CSS and JavaScript optimizations. Conservative defaults, no external calls.

![Latest release](https://img.shields.io/github/v/release/brinsleyparagao/nwz-cache?label=release) ![WordPress 7.0+](https://img.shields.io/badge/WordPress-7.0%2B-21759b) ![Tested up to 7.2](https://img.shields.io/badge/tested%20up%20to-7.2-21759b) ![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4) ![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

## The problem

Every visit to a WordPress page runs PHP, loads plugins and the theme and queries the database, even when the page is the same for every visitor. On busy or modest hosting this makes pages slow and wastes server resources. Many cache plugins also change how pages look or work as soon as they are activated, and a broken page can go unnoticed.

## How it works

1. **Store**: when a logged-out visitor opens a public page, the final HTML is stored on disk. Only `GET` requests with HTTP 200, HTML content, no session cookies, no `Set-Cookie`, no private `Cache-Control` and no CSP nonce are stored, and only under the canonical address of the page.
2. **Deliver**: the next visitors receive the stored page. With the optional `advanced-cache.php` drop-in and `WP_CACHE` on, it is delivered before WordPress loads plugins and the theme; without them, through the plugin's own PHP layer.
3. **Purge**: editing a post clears the post, the home page, its archives and related pages. Menu, theme, widget and plugin changes clear everything. Expired pages are renewed after the validity period.
4. **Preload** (optional, off by default): pages of the chosen sitemaps are visited in small slices through WP-Cron, with a Start button or automatically every 6 hours, 12 hours, day or week.
5. **Optimize** (optional, all off by default): HTML minification, CSS and JavaScript minification and combining, selective `defer`, delay until the first interaction, preload of priority fonts and images, extra lazy loading and critical CSS for the home page.

The screens are under **Tools > NWZ Cache**.

## Security and privacy

- Never cached: logged-in users, the admin, login, REST API, AJAX, cron, previews, password-protected posts, search, 404, feeds, and the WooCommerce cart, checkout and account pages and session cookies.
- The cache folders are closed to direct access (`.htaccess` with deny rules) and the plugin only deletes files it created.
- `wp-config.php` changes only when you click **Set WP_CACHE in wp-config.php**, after a protected backup; uninstalling restores the original value.
- Every action checks the `manage_options` capability and a nonce.
- Data: settings in the `nwzc_settings` option and other `nwzc_` options, the preload queue in the `nwzc_queue` table, cached pages and optimized files in `wp-content/cache/nibwoz-cache`.
- External requests: none. Preloading and critical CSS request only pages of your own site, and the optional Redis test connects only to the host defined in your own `wp-config.php`. No telemetry, nothing is sent to NIBWOZ.
- Deactivating removes the drop-in and turns early delivery off; settings are kept. Uninstalling always removes the cache files, the plugin's own drop-in and the managed `WP_CACHE` line, and deletes the settings and the queue table only when **Delete all data on uninstall** is on (**Tools > NWZ Cache > About**).
- Source strings in English, with a bundled Brazilian Portuguese (pt_BR) translation and the POT file in `languages/`.
- Each release passes the WordPress Coding Standards security and i18n checks, PHPCompatibility and Plugin Check with no errors or warnings.
- To report a vulnerability, see [SECURITY.md](SECURITY.md).

## Requirements

| Requirement | Version |
|---|---|
| WordPress | 7.0 or later (tested up to 7.2) |
| PHP | 8.3 or later |
| Site type | Single site, multisite not supported |
| Latest release | 1.3.10 |

## Installation

1. Download `nibwoz-cache.zip` from the [latest release](../../releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the ZIP file and click **Install Now**, then **Activate**.
3. Open **Tools > NWZ Cache**. The cache works right away through the plugin's PHP layer; check the delivery state on **Home**.

Main features:
- **Early delivery**: install the drop-in and set `WP_CACHE` (**Tools > NWZ Cache > Cache**).
- **Clear the cache**: all pages or one address (**Tools > NWZ Cache > Cache**).
- **Preloading**: turn it on, choose the sitemaps and click **Start** or set the repetition (**Tools > NWZ Cache > Preload**).
- **Optimizations**: turn on one feature at a time and check the site as a logged-out visitor (**Tools > NWZ Cache > Optimization**).
- **Diagnostics**: delivery layer, `WP_CACHE`, drop-in, cache folder, other cache plugins, server environment and Redis test (**Tools > NWZ Cache > Diagnostics**).

## License

NIBWOZ Cache is free software: you can redistribute it and/or modify it under the terms of the [GNU General Public License](LICENSE) as published by the Free Software Foundation, either version 2 of the License, or (at your option) any later version (GPL-2.0-or-later). It is distributed in the hope that it will be useful, but without any warranty.

The bundled Manrope and Changa fonts are under the SIL Open Font License 1.1, compatible with the GPL; their license texts are in `assets/nibwoz-ui/fonts/`.

Copyright © 2026 Brinsley Aragão / NIBWOZ.

## Company

**NIBWOZ**: hosting, WordPress, domains, development and technical support.

- Website: [nibwoz.com](https://nibwoz.com/) · [About the company](https://nibwoz.com/sobre/)
- E-mail: [falecom@nibwoz.com](mailto:falecom@nibwoz.com)
- Support: [Knowledge base](https://central.nibwoz.com/knowledgebase) · [Open a ticket](https://central.nibwoz.com/submitticket.php?step=2&deptid=1)
- [Privacy policy](https://nibwoz.com/politica-de-privacidade/)

## Author

**Brinsley Aragão**, developer at NIBWOZ.

- GitHub: [@brinsleyparagao](https://github.com/brinsleyparagao)
