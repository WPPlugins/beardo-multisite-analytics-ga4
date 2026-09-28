# Beardo Multisite Analytics for GA4

Display Google Analytics 4 data in each subsite's dashboard with network-level authentication.

Tested up to: 6.8
Stable tag: 1.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

## Description

Beardo Multisite Analytics for GA4 integrates Google Analytics 4 data directly into the WordPress dashboard.

- **Multisite**: authenticate once in Network Admin, then each subsite selects its own GA4 property.
- **Single-site**: authenticate in the main site admin and select the GA4 property on the same settings page.

## Features

- **Network-Level Authentication**: Single OAuth2 authentication for the entire network
- **Per-Subsite Configuration**: Each subsite selects its own GA4 property
- **Dashboard Widget**: Beautiful, responsive analytics widget with:
  - Overview cards (Users, Sessions, Pageviews, Avg. Duration)
  - Traffic trend line chart
  - Top 5 pages table
  - Traffic sources pie chart
- **Smart Caching**: Configurable 12-24 hour cache to respect API limits
- **Error Handling**: HTML email notifications with site logo
- **API Logging**: Optional request logging with auto-rotation
- **Accessibility**: WCAG 2.1 AA compliant
- **Mobile Responsive**: Works great on all devices

## Requirements

- WordPress 6.0 or higher
- PHP 8.0 or higher
- Google Cloud project with Analytics API enabled
- OAuth 2.0 credentials

## Installation

### 1. Upload Plugin

1. Download or clone this repository
2. Upload the `multisite-analytics-ga4` folder to `/wp-content/plugins/`
3. Activate the plugin:
   - **Multisite**: Network Activate through Network Admin → Plugins
   - **Single-site**: Activate through Plugins

### 2. Google Cloud Setup

1. Go to [Google Cloud Console](https://console.cloud.google.com/)
2. Create a new project or select an existing one
3. Enable the required APIs
   - Navigate to "APIs & Services" → "Library"
   - Enable **Google Analytics Data API**
   - Enable **Google Analytics Admin API** (required for property listing)
4. Configure [Google Auth Platform](https://console.cloud.google.com/auth/overview) (formerly "OAuth consent screen")
   - New project: click "Get started" and complete the wizard (App information, Audience: "Internal" or "External", Contact information)
   - **Branding**: fill in "Application home page" (your site URL) and "Application privacy policy link", add your site's domain (e.g. `example.com`) under "Authorized domains", and click Save
   - **Audience** (External apps): click **"Publish app"** and confirm. Apps left in "Testing" mode block every account that isn't a listed test user (*Error 403: access_denied*) and their sign-ins expire after 7 days. Publishing does not require Google's verification unless more than 100 outside users will sign in.
5. Create an OAuth client under [Google Auth Platform → Clients](https://console.cloud.google.com/auth/clients)
   - Click "Create client"
   - Application type: "Web application"
   - Name: "Beardo Multisite Analytics for GA4"
   - Authorized redirect URIs: Add this callback URL (must match exactly, including http/https), or copy it from the plugin's Instructions tab:
     ```
     https://yoursite.com/wp-admin/admin-post.php?action=beardo_ga4_oauth_callback
     ```
   - Click "Create"
   - Copy the Client ID and Client Secret immediately (Google shows the secret only once)

### 3. Network Configuration

1. Open the plugin settings page:
   - **Multisite**: **Network Admin → Settings → GA4 Analytics**
   - **Single-site**: **Settings → GA4 Analytics**
2. Paste your OAuth Client ID and Client Secret
3. Click **"Authenticate with Google"**
4. Sign in with a Google account that has access to your GA4 properties. If Google shows "Google hasn't verified this app", click "Advanced", then "Go to … (unsafe)"
5. Grant the requested permissions
6. You'll be redirected back to the settings page
7. Configure optional settings:
   - **Cache Duration**: Choose 12 or 24 hours (default: 12)
   - **Error Notification Emails**: Comma-separated email addresses
   - **API Logging**: Enable/disable request logging

### 4. Subsite Configuration

**Multisite only**:

1. Switch to any subsite
2. Go to **Dashboard → Settings → GA4 Analytics**
3. Select your GA4 property from the dropdown
4. Click **"Save Property"**
5. The dashboard widget will appear on the main Dashboard

**Single-site**:

- On **Settings → GA4 Analytics**, select your GA4 property and save.

## Usage

### Viewing Analytics

The GA4 Analytics widget appears on each subsite's main dashboard (wp-admin). All logged-in users can view it (requires `read` capability).

**Widget Features**:
- **Date Range Selector**: Choose from Last 7, 30, or 90 days
- **Overview Cards**: Quick metrics at a glance
- **Traffic Trend Chart**: Daily session data visualization
- **Top Pages**: See which content performs best
- **Traffic Sources**: Understand where visitors come from

### Managing Cache

**Network Level**:
- Set cache duration in Network Settings (12 or 24 hours)
- Cache applies to all subsites

**Subsite Level**:
- View last sync time in Settings → GA4 Analytics
- Click "Clear Cache" to force refresh

### Error Notifications

Administrators receive HTML emails when:
- OAuth token refresh fails
- API requests fail (401, 403, 429 errors)
- Connection is lost

**Email includes**:
- Site logo (from theme)
- Error details with timestamp
- Direct link to settings page

### API Logging

Enable logging in Network Settings to troubleshoot issues:

**Log Location**: `/wp-content/uploads/ga4-logs/`

**Log Format**:
```
[2025-12-17 10:30:45] [ERROR] [BLOG_ID:2] API request failed for property 123456789: Invalid credentials (HTTP 401)
```

**Automatic Cleanup**: Logs older than 30 days are deleted automatically

## Troubleshooting

### "Not Connected" Status

**Cause**: OAuth credentials missing or expired

**Solution**:
1. Go to Network Admin → Settings → GA4 Analytics
2. Click "Test Connection"
3. If failed, click "Disconnect" and re-authenticate

### Widget Not Showing

**Possible Causes**:
- Subsite hasn't selected a GA4 property
- User doesn't have `read` capability
- Network authentication is missing

**Solution**:
1. Verify property is selected in subsite settings
2. Check Network Admin connection status
3. Re-authenticate if needed

### "No Data Available"

**Causes**:
- Property has no data for selected date range
- API quota exceeded
- Property was deleted in GA4

**Solution**:
1. Check property in Google Analytics directly
2. Try a different date range
3. Enable logging to see detailed errors

### Email Notifications Not Sending

**Check**:
- Email addresses are correct in Network Settings
- WordPress `wp_mail()` is working (test with another plugin)
- Check spam folder

### API Rate Limits

GA4 has quota limits. If exceeded:
- Widget shows cached data
- Error logged (if enabled)
- Email sent to admins

**Mitigation**:
- Increase cache duration to 24 hours
- Reduce number of subsites polling simultaneously
- Contact Google to request quota increase

## API Quotas

**Google Analytics Data API v1 Limits** (as of Dec 2025):
- **Requests per day**: 50,000 (standard)
- **Requests per 100 seconds**: 2,000
- **Concurrent requests**: 10

**Plugin's Cache Strategy**:
- Each widget loads 4 API calls (overview, trend, pages, sources)
- With 12-hour cache: ~8 requests/day per subsite
- 50 subsites = ~400 requests/day (well within limits)

## Frequently Asked Questions

### Can I use this on a single-site WordPress install?

No, this plugin requires WordPress Multisite. For single-site installations, consider using other GA4 plugins.

### Does each subsite need its own GA4 property?

Yes, each subsite should have its own GA4 property for accurate data. Multiple subsites can share one property, but data will be combined.

### Can subsite admins change the OAuth credentials?

No, only Network Super Admins can manage OAuth credentials. Subsite admins can only select from available properties.

### Is historical data imported?

No, the plugin displays data from GA4's API based on the selected date range. It doesn't store historical data.

### What happens if I deactivate the plugin?

- OAuth tokens are kept (stored in database)
- Cache is cleared on next activation
- No data is deleted

### Can I customize the dashboard widget?

The plugin currently exposes a small set of actions (see “Hooks & Filters” below). If you need deeper customization (e.g., role-based widget visibility), you’ll need to add a small custom plugin/mu-plugin change or extend this plugin.

### Does this work with WordPress VIP or Enterprise setups?

Yes, the plugin follows WordPress VIP coding standards and can be used in enterprise environments. Consider:
- Using object caching (Redis/Memcached) for better performance
- Increasing API quotas through Google Cloud
- Custom logging solutions if needed

## Hooks & Filters

### Actions

```php
// After plugin initialization
do_action( 'ga4_multisite_dashboard_init' );

// On plugin activation
do_action( 'ga4_multisite_dashboard_activate' );

// On plugin deactivation
do_action( 'ga4_multisite_dashboard_deactivate' );

// After logging an error
do_action( 'ga4_after_log_error', $message, $level, $blog_id );
```

### Filters

```php
// Filter cache duration (in seconds)
apply_filters( 'ga4_cache_duration', $duration_seconds );

// Filter widget data before rendering
apply_filters( 'ga4_widget_data', $data, $blog_id, $date_range );

// Filter error email recipients
apply_filters( 'ga4_error_email_recipients', $emails, $blog_id );
```

## Security

### Data Encryption

- OAuth tokens encrypted using WordPress `AUTH_SALT`
- AES-256-CBC encryption method
- Tokens never exposed in browser/logs

### Capability Checks

- **Network Settings**: `manage_network`
- **Subsite Settings**: `manage_options`
- **Widget View**: `read` (all logged-in users)
- **Error Display**: `manage_options` or `manage_network`

### Input Sanitization

All inputs sanitized using WordPress functions:
- `sanitize_text_field()`
- `sanitize_textarea_field()`
- `sanitize_email()`
- `esc_html()`, `esc_attr()`, `esc_url()`

### AJAX Security

All AJAX requests protected with:
- Nonce verification
- Capability checks
- Input validation

## Performance

### Optimization Tips

1. **Use Object Caching**: Install Redis or Memcached
2. **Increase Cache Duration**: Set to 24 hours for large networks
3. **Limit Widget Users**: Requires code customization (no built-in filter in this version)
4. **Chart.js Delivery**: Chart.js is bundled locally in the plugin

### Resource Usage

- **Database Queries**: 2-4 per page load (cached)
- **API Calls**: 4 calls per cache refresh per subsite
- **Memory**: ~5MB per subsite instance
- **Disk Space**: ~100KB per subsite (cached data)

## Support

For issues, questions, or feature requests:

1. Check this README thoroughly
2. Enable API logging to see detailed errors
3. Search existing GitHub issues
4. Create a new issue with:
   - WordPress version
   - PHP version
   - Error logs (sanitize sensitive data)
   - Steps to reproduce

## Contributing

Contributions are welcome! Please:

1. Fork the repository
2. Create a feature branch
3. Follow WordPress Coding Standards
4. Add PHPDoc comments
5. Test thoroughly
6. Submit a pull request

## Changelog

### 1.1.0 - 2025-12-27

- Added single-site support (settings live in main admin on non-multisite)
- Improved OAuth error notices with actionable guidance
- Minor security hardening and legacy callback removal

### 1.0.0 - 2025-12-17

**Initial Release**

- Network-level OAuth authentication
- Per-subsite property selection
- Dashboard widget with charts
- Smart caching system
- HTML email notifications
- Optional API logging
- WCAG 2.1 AA accessibility
- Mobile responsive design

## Credits

**Developed by**: [Your Name]

**Libraries Used**:
- [Chart.js](https://www.chartjs.org/) - MIT License
- [Tabler Icons](https://tabler.io/icons) - MIT License (see `assets/icons/tabler/LICENSE`)

**Inspired by**: Google Analytics plugins for WordPress

## License

This plugin is licensed under the GPL v2 or later.

```
Copyright (C) 2025 [Your Name]

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 2 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
GNU General Public License for more details.
```

## Privacy Policy

This plugin:
- **Does NOT collect** user data beyond what WordPress/GA4 already track
- **Does NOT send** data to third parties (except Google Analytics API)
- **Stores** OAuth tokens encrypted in WordPress database
- **Sends** error notifications via email only to configured addresses
- **Logs** API requests only if enabled (stored locally)

Site owners should update their privacy policy to mention:
- Google Analytics 4 tracking
- OAuth authentication with Google
- Potential API logging

---

**Made for WordPress (single-site + multisite)**
