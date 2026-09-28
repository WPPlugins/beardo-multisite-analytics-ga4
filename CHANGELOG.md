# Changelog

All notable changes to the Beardo Multisite Analytics for GA4 plugin will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.8.2] - 2026-09-28

### Changed
- Instructions tab: the Google Auth Platform step now covers everything Google needs before you can connect. Fill in Branding (application home page, privacy policy link, and the site's domain under Authorized domains, which is shown on the tab), then publish the app from the Audience page. Before this, the tab only said to add yourself as a test user. That left the app in Testing mode, where every account not on the test-user list gets "Error 403: access_denied" and sign-ins expire after 7 days.
- Instructions tab: the connect step and two new troubleshooting entries explain the "Google hasn't verified this app" screen (click Advanced, then "Go to … (unsafe)") and what to do when Google asks for an app domain or privacy policy before publishing. The "Access blocked" entry and the failed-authentication notice now recommend publishing over test users.
- `SETUP_GUIDE.md` and `README.md` follow the current Google Auth Platform flow, list both required APIs, and use the correct redirect URI (`action=beardo_ga4_oauth_callback`).

## [1.8.1] - 2026-09-28

### Security
- A site can only use a GA4 property that has a web stream for the site's own domain. Before this, a multisite site admin could pick another subsite's (or another client's) property from the network account and read its analytics. The domain match ignores `www.`, scheme, port and path.
- The check runs when the property is saved (the subsite settings page and `options.php`) and again on every report, so properties saved before this release must match too.
- Development tool `tools/lint.php` now exits unless it is run from the command line.

### Changed
- The property list only shows properties whose web stream matches the site, on single-site installs as well as multisite. If none match, a notice explains how to add the site's domain in Google Analytics (or to Re-sync on single site).
- New filters: `beardo_ga4_require_domain_match` (turn the check off, e.g. on staging), `beardo_ga4_site_hosts` (add mapped or staging domains) and `beardo_ga4_property_allowed_for_site`.
- On single site, web-stream domains that have not been looked up yet are fetched in batches when the settings page loads. The property dropdown and Save Property button are disabled until the lookup finishes, and if a lookup fails the page says so and suggests Re-sync instead of waiting for a refresh that never comes.
- The network Properties tab looks up web-stream domains for every property that has never been looked up, not just the table page on screen, so subsites can pick their property without the network admin opening every page. A status line shows progress ("Looking up web stream domains: 40 of 169…") and says when it has finished, or how many properties could not be checked.

### Fixed
- Looking up web-stream domains in batches skipped properties when the account had more than 10, because each batch counted its offset from a list that got shorter as domains were found. On single site, this could leave the site's own property out of the dropdown after a Re-sync.
- On single site the domain lookup never ran, and the property list stayed empty, when an admin customizer hid notices (such as WP Admin Pro Customizer's "hide notifications" option). Those tools delete every WordPress notice from the page, including the one holding the property IDs to look up. The lookup status and the property box messages now use the plugin's own styling instead of notices.
- The network Subsites tab (and its CSV export) showed a subsite's saved property as if it were connected even when the domain match blocks it, for example a property saved before this release that belongs to another site. Such rows now say "Not connected" with the reason, or "Not checked yet" when the property's domains have not been looked up. The saved value is kept, not cleared.
- The subsite settings page no longer shows "No GA4 properties found" beside the domain-match notice when the account has properties but none for this site.

## [1.8.0] - 2026-09-25

### Added
- Print / PDF export for the analytics page. A Print Report button (or Ctrl+P / Cmd+P) produces a branded, light-theme report ready to print or save as PDF, with the site logo, name and tagline, the active date range and the generation date. Admin menus, controls and floating widgets from other plugins (such as chat buttons) are hidden. Fits on one page for the default 30-day view, on paper as well as PDF.
- Charts are repainted at print size in the light theme when printing, even when the admin is in dark mode, and restored afterwards.
- `beardo_ga4_report_footer` filter to change or remove the attribution line at the bottom of the printed report.

### Changed
- The site logo lookup is now a shared helper (`Beardo_GA4_Error_Handler_Utils::get_site_logo_url()`) used by the printed report and error notification emails. It falls back to the site icon when the custom logo image has been deleted.

### Fixed
- The Traffic Sources chart gave its 7th source the same color as the 1st. It now uses all 7 palette colors.
- Error notification emails for network-level errors no longer look up the site logo from a nonexistent site.

## [1.6.0] - 2026-06-05

### Security
- Security hardening audit performed by Get Shield Security.
- Hardened nonce verification, capability checks, and output escaping across AJAX handlers and settings pages.
- Improved sanitization of all user-supplied inputs at system boundaries.
- Restricted uninstall cleanup to network administrators only.
- Reviewed OAuth callback and token handling for injection and SSRF risks.

## [1.5.2] - 2026-05-29

### Changed
- Bumped plugin version to 1.5.2.

## [1.5.1] - 2026-05-28

### Changed
- Bumped plugin version to 1.5.1.

## [1.5.0] - 2026-03-28

### Added
- Release packaging workflow with `create-dist.ps1`, versioned ZIP output, and a mirrored `dist-live/ga4-multisite-dashboard/` folder for fast local deploys
- Composer shortcuts for release packaging (`composer run dist`) and live-only syncs without ZIP creation (`composer run dist:live`)
- Expanded PHPUnit coverage for OAuth token exchange, token refresh, and property-domain fetch branches

### Changed
- SonarQube scan workflow now regenerates coverage before analysis and imports Clover coverage consistently
- Coverage generation now forces PCOV to target this plugin directory so local coverage reports reflect real execution data
- Distribution builds now include only release-safe plugin files while preserving bundled runtime assets such as Chart.js

### Fixed
- Resolved SonarQube new-code issues and restored quality-gate compliance
- Improved new-code coverage to exceed the SonarQube threshold
- Corrected distribution filtering so development files are excluded without stripping required frontend runtime assets

## [1.4.1] - 2026-01-05

### Fixed
- Dashboard widget: Backfill device/OS datasets when core metrics are cached, preventing “Active Users by Device/OS” charts from disappearing due to partial cache expiry

## [1.4.0] - 2026-01-05

### Added
- Network settings (Subsites tab): New "Login" column linking to each site's wp-admin

### Changed
- Network settings (Subsites tab): Converted to a WP_List_Table for consistent search, sorting, and pagination (matches Properties tab)
- Network settings (Subsites tab): Domain display no longer includes trailing slashes

### Fixed
- Tabler icon sprite now loads correctly on the Network Settings submenu screen

## [1.1.0] - 2025-12-27

### Added
- Single-site support (non-multisite installs)
- Global option wrapper to store settings in network options (multisite) or normal options (single-site) without changing option keys
- Actionable OAuth error notices on settings pages (e.g. access denied, invalid client, expired auth attempt)

### Changed
- Settings location is now automatic:
	- Multisite: Network Admin → Settings → GA4 Analytics
	- Single-site: Settings → GA4 Analytics
- OAuth callback failures now redirect back to settings with helpful guidance (instead of fatal error screens)

### Security
- Improved request hardening (unslashing before sanitization, safer redirects)
- Safer email header handling for error notifications
- Allowlisted dashboard widget date range input

### Removed
- Legacy direct-file OAuth callback endpoint (admin-post is the only supported OAuth callback route)

## [1.2.0] - 2025-12-31

### Added
- Chart type selectors for supported charts (where available)
- New dashboard widgets for active users by device and by OS

### Changed
- Minimum PHP version increased to 8.0
- Dashboard icon sprite output moved to a safe admin head hook

### Fixed
- Tabler icon rendering in dashboard overview cards (SVG allowlisting)
- WordPress Coding Standards: i18n translator comments and safer output handling
- Cache maintenance operations refactored to avoid direct database queries flagged by plugin checkers

### Security
- Additional request hardening for AJAX endpoints (strict input validation, rate limiting)

## [1.3.0] - 2026-01-01

### Added
- Versioned AEAD encryption envelope for stored secrets (Sodium preferred, OpenSSL-GCM fallback)
- Automatic migration of legacy stored values on successful read
- Actionable “How to fix” steps in error notification emails
- Persistent network admin notices on the GA4 network settings page

### Changed
- OAuth Client ID and Client Secret are stored encrypted (and decrypted for display in settings)
- Error notifications are network-only (recipients must be configured in Network Admin → Settings → GA4 Analytics)
- Error notification emails are throttled to once per refresh window per condition (uses Cache Duration)

### Security
- Stored OAuth secrets now use authenticated encryption when available (reduces risk of undetected tampering)

## [1.3.1] - 2026-01-01

### Added
- Network settings: Export GA4 properties to CSV
- Network settings: Export subsites/property assignments to CSV
- Network settings: Domain column for GA4 properties (from GA Admin API web streams)
- Network settings: Last properties sync timestamp (with timezone label)
- Settings/Instructions: Copy Redirect URI button
- Plugins screen: "Settings" link in plugin meta row

### Changed
- Network settings: Hide the WP admin footer bar on the GA4 settings screen
- Network settings: Right-justified Re-sync/Export buttons

### Fixed
- CSV export endpoint now uses the correct admin-post route
- Network settings: Subsites table now reliably lists sites

### Security
- CSV export hardening (capability checks, nonces, CSV injection mitigation)

## [1.3.2] - 2026-01-02

### Added
- Network settings: New Properties/Subsites tabs (shown only after authentication)
- Network settings: Paginated/searchable Properties table (better for large networks)

### Changed
- Network settings: After OAuth, default landing tab is Properties
- CSV exports now respect current view state (properties search/sort; subsites filter)

### Fixed
- Properties table: Domain column is now sortable (ASC/DESC)

## [1.0.0] - 2025-12-17

### Added
- Initial plugin release
- Network-level OAuth 2.0 authentication with Google Analytics
- Per-subsite GA4 property selection
- Dashboard widget with real-time analytics display
- Overview metrics cards (Users, Sessions, Pageviews, Avg. Duration)
- Interactive traffic trend line chart (Chart.js)
- Top 5 pages table with view counts
- Traffic sources pie chart
- Date range selector (7, 30, 90 days)
- Smart caching system (12-24 hour configurable TTL)
- HTML email notifications with site logo
- Optional API request logging with auto-rotation
- Error banner display for administrators
- AJAX-powered data refresh
- Mobile responsive design
- WCAG 2.1 AA accessibility compliance
- WordPress Coding Standards compliant code
- Comprehensive inline documentation
- Translation-ready with POT file
- Encryption of OAuth tokens using WordPress salts
- Network admin settings page
- Subsite admin settings page
- Automatic log cleanup (30-day retention)
- Connection status indicators
- Cache statistics display
- Manual cache clearing
- Properties list re-sync functionality
- Test connection feature
- OAuth disconnect functionality

### Security
- Input sanitization on all user inputs
- Output escaping for XSS prevention
- Nonce verification on all AJAX requests
- Capability checks on all admin actions
- Encrypted storage of OAuth tokens (AES-256-CBC)
- SQL injection prevention using $wpdb->prepare()
- Protected log directory with .htaccess

### Performance
- Transient-based caching for API responses
- Conditional asset loading (only on dashboard)
- Local vendor Chart.js library
- Optimized database queries
- Lazy loading of dashboard widget
- Batched API requests where possible

### Accessibility
- ARIA labels on interactive elements
- Keyboard navigation support
- High contrast mode support
- Screen reader text for icons
- Focus indicators on all interactive elements
- Semantic HTML structure
- Alternative text for all images

### Internationalization
- All strings wrapped in translation functions
- Text domain: `ga4-multisite-dashboard`
- POT file generated for translators
- RTL language support ready

### Documentation
- Comprehensive README.md with setup instructions
- SETUP_GUIDE.md for quick start
- Inline PHPDoc comments on all functions
- JavaScript JSDoc comments
- Code examples for common customizations
- Troubleshooting guide
- FAQ section

---

## [Unreleased]

### Planned Features
- Custom date range picker
- Export analytics data to CSV/PDF
- Monthly overview HTML email reports (per-subsite email list configuration)
- Scheduled email reports
- Tabbed analytics interface with multiple pages/sections
- Widget customization options
- Multiple property comparison
- Goals and conversion tracking
- Real-time visitor counter
- Enhanced mobile app support
- Integration with other analytics platforms
- Custom dashboard templates
- Role-based widget visibility
- Advanced filtering options

### Under Consideration
- Gutenberg block for displaying analytics
- Shortcode support for frontend display
- REST API endpoints for external access
- WP-CLI commands for management
- Multisite network-wide analytics dashboard
- Custom metric calculations
- Data retention settings
- GDPR compliance features
- IP anonymization options

---

## Version History

### Version Numbering

- **Major version (X.0.0)**: Breaking changes, major features
- **Minor version (1.X.0)**: New features, backwards compatible
- **Patch version (1.0.X)**: Bug fixes, minor improvements

### Support Policy

- **Current version**: Full support and updates
- **Previous major version**: Security updates only
- **Older versions**: No longer supported

---

## Upgrade Instructions

### From Future Versions

Instructions will be added here when updates are released.

### Notes for 1.0.0

This is the initial release. No upgrade path needed.

---

## Breaking Changes

None in version 1.0.0 (initial release).

---

## Deprecation Notices

None in version 1.0.0 (initial release).

---

## Contributors

- [Your Name] - Initial development and release

---

## Links

- [GitHub Repository](https://github.com/mbiolsi/multisite-analytics-ga4)
- [WordPress Plugin Directory](https://wordpress.org/plugins/multisite-analytics-ga4)
- [Issue Tracker](https://github.com/mbiolsi/multisite-analytics-ga4/issues)
- [Documentation](https://github.com/mbiolsi/multisite-analytics-ga4/wiki)

---

*For detailed commit history, see [GitHub Commits](https://github.com/mbiolsi/multisite-analytics-ga4/commits)*
