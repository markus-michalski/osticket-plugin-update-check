# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Nothing yet

### Changed
- Nothing yet

### Deprecated
- Nothing yet

### Removed
- Nothing yet

### Fixed
- Nothing yet

### Security
- Nothing yet

## [2.0.1] - 2026-12-23

### Fixed
- The GitHub token field no longer cuts off input after 30 characters and is no
  longer checked against the osTicket password policy. A token saved with an
  earlier version may be truncated and has to be entered again (#19)
- The check interval field is limited to 4 characters, as intended (#19)

## [2.0.0] - 2026-12-23

### Changed
- **Breaking:** PHP 8.2 or later is required. Update PHP before updating the plugin. On older PHP versions the plugin shows no update badges and logs a message when the plugin list is opened
- `LICENSE` contains the full GPL-2.0 text
- GitHub is checked by osTicket cron (external cron or staff auto-cron), no longer while the plugin list loads. Badges appear after the first cron run. An external CLI cron refreshes them only if it runs as the web server user and shares its temp directory (not with systemd `PrivateTmp`); the staff auto-cron always does
- A usable cache directory is required: without one no badges are shown
- The setting "Cache Duration" is now "Check Interval"

### Fixed
- Update badges show when the plugin list is opened through the admin navigation (PJAX)
- Update badges no longer appear on other admin lists, such as help topics
- A failing update check is logged and no longer breaks the plugin list
- Invalid metadata in one plugin no longer hides the update badges of all other plugins
- Plugins in repositories with a dot in their name are checked
- Only plain `github.com` repository URLs are accepted; look-alike hosts and URLs with a query string or fragment are skipped
- `1.0` and `1.0.0` count as the same version
- Only one plugin instance can be added

### Security
- CI actions are pinned to commit SHAs, and Dependabot checks for updates

## [1.0.1] - 2026-12-22

### Changed
- Update data is collected at the end of the request, for logged-in administrators
- The API cache uses a private directory per installation
- The GitHub token is stored encrypted. After updating, revoke the old token and enter a new one. The old value stays in the database until replaced. An empty field keeps the stored token

## [1.0.0] - 2026-02-09

### Added
- initial plugin implementation

### Changed
- add README, CHANGELOG and .releaseinclude

## 0.1.0 - 2026-02-09

### Added
- Initial release of Plugin Update Checker
- GitHub Releases API integration with cURL
- File-based caching with configurable TTL (default: 6 hours)
- Output buffer-based CSS/JS injection (same pattern as Priority Icons)
- Update badges in plugin list with version number and link to release
- JavaScript DOM manipulation with PJAX support
- XSS-safe URL validation (http/https only)
- Explicit SSL verification for API calls
- Crash-protected output buffer callback (try-catch)
- Optional GitHub Personal Access Token for higher rate limits
- Admin configuration for cache duration and token
- PHPUnit test suite (32 tests)

### Security
- URL protocol validation prevents javascript: and data: URI injection
- JSON encoding with `JSON_HEX_TAG` prevents script injection
- SSL certificate verification enforced on all API calls
- No database modifications

[Unreleased]: https://github.com/markus-michalski/osticket-plugin-update-check/compare/v2.0.1...HEAD
[1.0.1]: https://github.com/markus-michalski/osticket-plugin-update-check/releases/tag/v1.0.1
[1.0.0]: https://github.com/markus-michalski/osticket-plugin-update-check/releases/tag/v1.0.0
[2.0.0]: https://github.com/markus-michalski/osticket-plugin-update-check/releases/tag/v2.0.0
[2.0.1]: https://github.com/markus-michalski/osticket-plugin-update-check/releases/tag/v2.0.1
