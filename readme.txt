=== NIBWOZ Cache ===
Contributors: brinsleyparagao
Tags: cache, page cache, performance, minify, preload
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.3.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Page cache with early delivery, optional sitemap preloading and HTML, CSS and JavaScript optimizations. Conservative defaults, no external calls.

== Description ==

NIBWOZ Cache stores the final HTML of public pages on disk and serves it to logged-out visitors, either before WordPress loads (through the `advanced-cache.php` drop-in) or through the plugin's own PHP layer.

It is built to be safe by default: everything that can change how a page looks starts turned off, every state is shown as it really is, and nothing is cached unless the page is proven to be public.

= Page cache =

* Stores only GET requests from logged-out visitors, with HTTP 200, HTML content type, no session cookies, no `Set-Cookie`, no private `Cache-Control` and no CSP nonce.
* Never caches the admin, login, REST API, AJAX, cron, previews, password-protected posts, search, 404, feeds, cart, checkout or account pages.
* Only the canonical address of each page is stored, so case or accent variants never serve another page's content.
* Optional early delivery through `advanced-cache.php`, with a one-click, backed-up and reversible `WP_CACHE` change in `wp-config.php`.
* Smart purging: editing a post clears the post, the home page, its archives and related pages; global changes (menus, theme, widgets, plugins) clear everything instantly.
* Configurable page lifetime, storage limit, maximum page size, excluded paths and cookies.

= Preloading (optional, off by default) =

* Off: on-demand cache. Each page enters the cache when the first visitor opens it, and nothing is visited in the background.
* On: warms the pages of the sitemaps you choose, with the Start button or automatically every 6 hours, 12 hours, day or week.
* Detects the sitemaps of your site (robots.txt, WordPress core, SEO plugins) and lets you pick which ones to use when there is more than one.
* Runs in small slices through WP-Cron with a configurable rate, and only ever visits URLs of your own site.

= Optimizations (all off by default) =

* HTML minification and comment removal.
* CSS and JavaScript minification and combining, with exclusions.
* Selective `defer` and selective delay until the first interaction.
* Preload of priority fonts and images, extra lazy loading.
* Critical CSS for the home page, generated on your server without external services.

= Diagnostics =

Shows the delivery layer, the `WP_CACHE` state, the drop-in status, the cache folder, other performance plugins, the server environment and an optional Redis connection test.

== Privacy and external requests ==

NIBWOZ Cache does not contact any external service, does not collect data and does not track users.

* Preloading and critical CSS generation request pages of your own site only (the site's own host). Addresses outside the site are refused.
* The optional Redis test connects only to the host defined in your own `wp-config.php` constants, and only when you click "Test connection".
* The admin interface fonts (Manrope and Changa) are bundled with the plugin; no font or script is loaded from a CDN.

== Installation ==

1. Upload the plugin through Plugins → Add New → Upload Plugin, or install it from the plugin directory, and activate it.
2. Go to Tools → NWZ Cache. The page cache starts working through the plugin's PHP layer right away.
3. Optional: in Cache, install the early delivery drop-in and set `WP_CACHE` (a protected backup of `wp-config.php` is created first).
4. Optional: in Preload, turn preloading on, choose the sitemaps and click Start.
5. Optional: in Optimization, turn on one feature at a time and check the site as a logged-out visitor.

== Frequently Asked Questions ==

= Does it work with Cloudflare or another CDN? =

Yes. NIBWOZ Cache sends `Cache-Control: no-cache` for HTML, so the CDN keeps checking the origin. If your CDN is configured to store HTML itself, purge it separately: there is no CDN API integration.

= Do logged-in users get cached pages? =

No. Logged-in users, and visitors with login, post password, comment or cart cookies, always get a fresh page.

= Does it change wp-config.php? =

Only if you click "Set WP_CACHE in wp-config.php". The plugin creates a protected backup first, changes only that line, verifies the result and restores the original if anything goes wrong. On uninstall, the line it added is removed and an original `false` value is restored.

= Is preloading required? =

No. It is off by default. Without it, each page is cached on its first visit.

= Is multisite supported? =

Not yet. NIBWOZ Cache supports single sites only.

= What is removed on uninstall? =

Cache files, the plugin's own drop-in and the managed `WP_CACHE` line are always removed. Settings and the preload queue table are removed only if "Delete all data on uninstall" (About → Uninstall) is turned on. Site content and third-party files are never touched.

= Where is the source code? =

The plugin ships its full, readable source. Nothing is minified or obfuscated. The code is also published on GitHub.

== Changelog ==

= 1.3.10 =
* Added: GitHub releases are published automatically from the version tag, with this version's changelog and the installation package.
* Changed: The installation package is built from the tagged source with git archive, so it has the same files as the package attached to the release.

= 1.3.9 =
* Added: SECURITY.md with the private vulnerability reporting policy.
* Added: CHANGELOG.md in the Keep a Changelog format.
* Changed: Tested up to WordPress 7.2.
* Changed: LICENSE now holds the unmodified text of the GNU General Public License, version 2.
* Changed: The installation package no longer includes README.md. The repository files (README.md, CHANGELOG.md, SECURITY.md) are kept in the GitHub repository only.

= 1.3.8 =
* License back to GPLv2 or later, the same license as WordPress. The full license text is in the LICENSE file.

= 1.3.7 =
* The installation package and the public repository now contain only the plugin files. Internal notes and tests are no longer shipped.

= 1.3.6 =
* Repository ready for GitHub: README, LICENSE, .gitignore and .gitattributes.

= 1.3.5 =
* Removed the NWZ Cache item from the admin toolbar. Clearing the cache is still available on the plugin screen.
* About: the restore button no longer touches the confirmation field and fits the card at every screen width.

= 1.3.4 =
* Admin interface updated to NIBWOZ UI 1.4.0. The About section now follows the standard of all NIBWOZ plugins: development, support and documentation, about NIBWOZ, and storage and connections.
* The uninstall preference and the restore of default settings moved from Diagnostics to About. They save the same data as before.

= 1.3.3 =
* Admin interface updated to NIBWOZ UI 1.3.0: text, number, address and selection fields keep the same size, border, font and focus even when the theme, other plugins or the server environment add their own CSS. Field focus shows only a blue border.
* The sitemap help text now follows the standard field help layout and is announced by screen readers with the list.

= 1.3.2 =
* Plugin header aligned with the other NIBWOZ plugins: author name with link and plugin site link in the Plugins list.

= 1.3.1 =
* Admin interface updated to NIBWOZ UI 1.2.0: confirmations appear as a temporary message in the center of the screen, and action buttons show a spinning update icon while working.

= 1.3.0 =
* Plugin interface in English, with a bundled Brazilian Portuguese (pt_BR) translation.
* Preload automatic repetition: every 6 hours, 12 hours, day or week.
* WordPress.org readiness: readme.txt, WordPress filesystem functions where WordPress is loaded, documented exceptions for atomic writes and for the drop-in, which runs before WordPress.

= 1.2.0 =
* Preload on/off switch (off means on-demand cache only).
* Choice of the detected sitemaps used for preloading.

= 1.1.0 =
* New admin interface based on the NIBWOZ UI kit.

= 1.0.3 =
* Critical CSS generation verifies the HTTPS certificate of the home page and validates the stylesheet media attribute.

= 1.0.2 =
* Button icons follow the text color with Elementor active.

= 1.0.1 =
* New defaults (24 hours, 1024 MB, 4096 KB per page), single save button, live preload progress.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.3.10 =
Release and packaging only, no change to the plugin code. Data and settings are kept.

= 1.3.9 =
Documentation and packaging only, tested with WordPress 7.2. Data and settings are kept.

= 1.3.8 =
License notice only. Existing settings are kept.

= 1.3.7 =
Packaging only. Existing settings are kept.

= 1.3.6 =
License and documentation only. Existing settings are kept.

= 1.3.5 =
Interface refinements only. Existing settings are kept.

= 1.3.4 =
Interface refinements only. Existing settings are kept.

= 1.3.3 =
Interface refinements only. Existing settings are kept.

= 1.3.2 =
Plugin header details only. Existing settings are kept.

= 1.3.1 =
Interface refinements only. Existing settings are kept.

== Credits ==

* Admin interface fonts: Manrope and Changa, SIL Open Font License 1.1 (licenses in `assets/nibwoz-ui/fonts/`).
* NIBWOZ wordmark drawn with Changa and converted to outlines.
