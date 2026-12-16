# Changelog

All notable changes to NIBWOZ Cache are documented in this file. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project uses [Semantic Versioning](https://semver.org/).

## [1.3.10] - 2026-12-16

### Added
- GitHub releases are published automatically from the version tag, with this version's changelog and the installation package.

### Changed
- The installation package is built from the tagged source with git archive, so it has the same files as the package attached to the release.

## [1.3.9] - 2026-12-16

### Added
- SECURITY.md with the private vulnerability reporting policy.
- CHANGELOG.md in the Keep a Changelog format.

### Changed
- Tested up to WordPress 7.2.
- LICENSE now holds the unmodified text of the GNU General Public License, version 2.
- The installation package no longer includes README.md. The repository files (README.md, CHANGELOG.md, SECURITY.md) are kept in the GitHub repository only.

## [1.3.8] - 2026-12-06

### Changed
- License back to GPLv2 or later, the same license as WordPress. The full license text is in the LICENSE file.

## [1.3.7] - 2026-12-06

### Changed
- The installation package and the public repository contain only the plugin files. Internal notes and tests are no longer shipped.

## [1.3.6] - 2026-12-06

### Added
- Repository files for GitHub: README, LICENSE, .gitignore and .gitattributes.

## [1.3.5] - 2026-12-01

### Removed
- The NWZ Cache item in the admin toolbar. Clearing the cache is still available on the plugin screen.

### Fixed
- About: the restore button no longer touches the confirmation field and fits the card at every screen width.

## [1.3.4] - 2026-11-30

### Changed
- Admin interface updated to NIBWOZ UI 1.4.0. The About section shows development, support and documentation, about NIBWOZ, and storage and connections.
- The uninstall preference and the restore of default settings moved from Diagnostics to About. They save the same data as before.

## [1.3.3] - 2026-11-30

### Changed
- Admin interface updated to NIBWOZ UI 1.3.0: text, number, address and selection fields keep the same size, border, font and focus even when the theme, other plugins or the server environment add their own CSS. Field focus shows only a blue border.
- The sitemap help text follows the standard field help layout and is announced by screen readers with the list.

## [1.3.2] - 2026-11-30

### Changed
- Plugin header with the author name and links in the Plugins list.

## [1.3.1] - 2026-11-23

### Changed
- Admin interface updated to NIBWOZ UI 1.2.0: confirmations appear as a temporary message in the center of the screen, and action buttons show a spinning update icon while working.

## [1.3.0] - 2026-11-22

### Added
- Bundled Brazilian Portuguese (pt_BR) translation; the interface source strings are in English.
- Preload automatic repetition: every 6 hours, 12 hours, day or week.

### Changed
- WordPress filesystem functions where WordPress is loaded, with documented exceptions for atomic writes and for the drop-in, which runs before WordPress.

## [1.2.0] - 2026-11-22

### Added
- Preload on/off switch (off means on-demand cache only).
- Choice of the detected sitemaps used for preloading.

## [1.1.0] - 2026-11-22

### Changed
- New admin interface based on the NIBWOZ UI kit.

## [1.0.3] - 2026-11-22

### Fixed
- Critical CSS generation verifies the HTTPS certificate of the home page and validates the stylesheet media attribute.

## [1.0.2] - 2026-11-22

### Fixed
- Button icons follow the text color with Elementor active.

## [1.0.1] - 2026-11-22

### Changed
- New defaults (24 hours, 1024 MB, 4096 KB per page), single save button and live preload progress.

## [1.0.0] - 2026-11-21

### Added
- First release.
