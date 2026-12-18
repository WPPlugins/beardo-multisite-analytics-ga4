<?php
/**
 * GA4 Admin class.
 *
 * Handles admin interfaces for network and subsite settings.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GA4 Admin class.
 *
 * @since 1.0.0
 */
class Beardo_GA4_Admin {

	/**
	 * Why the last property save was refused, if it was.
	 *
	 * @since 1.8.1
	 * @var string
	 */
	private $property_selection_error = '';
	/**
	 * Admin stylesheet path relative to assets.
	 *
	 * @var string
	 */
	private const ADMIN_CSS_PATH = 'css/admin.css';

	/**
	 * Hardcoded Google console page for enabling the Analytics Admin API.
	 *
	 * Deliberately static — never taken from an API response body.
	 *
	 * @var string
	 */
	private const ADMIN_API_LIBRARY_URL = 'https://console.cloud.google.com/apis/library/analyticsadmin.googleapis.com';

	/**
	 * Menu slug of the full analytics page under the Dashboard menu.
	 *
	 * @since 1.8.3
	 * @var string
	 */
	public const DASHBOARD_ANALYTICS_SLUG = 'beardo-ga4-dashboard-analytics';

	/**
	 * Capability the Dashboard analytics page is registered with.
	 *
	 * @since 1.8.3
	 * @var string
	 */
	private const DASHBOARD_ANALYTICS_CAPABILITY = 'read';

	/**
	 * Parent file of the Dashboard menu.
	 *
	 * @since 1.8.3
	 * @var string
	 */
	private const DASHBOARD_PARENT_FILE = 'index.php';

	/**
	 * API instance.
	 *
	 * @var Beardo_GA4_API
	 */
	private $api;

	/**
	 * Cache instance.
	 *
	 * @var Beardo_GA4_Cache
	 */
	private $cache;

	/**
	 * Error handler instance.
	 *
	 * @var Beardo_GA4_Error_Handler
	 */
	private $error_handler;

	/**
	 * Page hooks returned by add_*_page() at menu registration time.
	 *
	 * Consumed by the shared admin screen gate (security headers, icon
	 * sprite) so it compares against the exact hooks core handed back
	 * instead of hardcoded generated screen IDs.
	 *
	 * @since 1.7.3
	 * @var string[]
	 */
	private $page_hooks = array();

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Beardo_GA4_API           $api           API instance.
	 * @param Beardo_GA4_Cache         $cache         Cache instance.
	 * @param Beardo_GA4_Error_Handler $error_handler Error handler instance.
	 */
	public function __construct( $api, $cache, $error_handler ) {
		$this->api           = $api;
		$this->cache         = $cache;
		$this->error_handler = $error_handler;

		// Network admin hooks (multisite only).
		if ( is_multisite() && is_network_admin() ) {
			add_action( 'network_admin_menu', array( $this, 'add_network_admin_menu' ) );
		}

		// Settings save handler (network on multisite, normal admin on single-site).
		add_action( 'admin_init', array( $this, 'handle_network_settings' ) );

		// Per-screen UI tweaks.
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_hide_wp_admin_footer' ) );

		// Subsite admin hooks.
		if ( is_admin() && ! is_network_admin() ) {
			add_action( 'admin_menu', array( $this, 'add_subsite_admin_menu' ) );
			add_action( 'admin_menu', array( $this, 'ensure_dashboard_analytics_page_access' ), PHP_INT_MAX );
			add_action( 'admin_init', array( $this, 'register_subsite_settings' ) );
		}

		// AJAX handlers.
		add_action( 'wp_ajax_beardo_ga4_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_beardo_ga4_resync_properties', array( $this, 'ajax_resync_properties' ) );
		add_action( 'wp_ajax_beardo_ga4_fetch_property_domains_batch', array( $this, 'ajax_fetch_property_domains_batch' ) );
		add_action( 'wp_ajax_beardo_ga4_clear_cache', array( $this, 'ajax_clear_cache' ) );
		add_action( 'wp_ajax_beardo_ga4_disconnect', array( $this, 'ajax_disconnect' ) );

		// OAuth callback handler using admin-post.php (standard WordPress routing).
		add_action( 'admin_post_nopriv_beardo_ga4_oauth_callback', array( $this, 'handle_oauth_callback_post' ) );
		add_action( 'admin_post_beardo_ga4_oauth_callback', array( $this, 'handle_oauth_callback_post' ) );

		// Export handler (CSV download).
		add_action( 'admin_post_beardo_ga4_export_properties_csv', array( $this, 'handle_export_properties_csv' ) );
		add_action( 'admin_post_beardo_ga4_export_sites_csv', array( $this, 'handle_export_sites_csv' ) );
	}

	/**
	 * Get the DateTimeZone and label to use for network-level timestamps.
	 *
	 * In multisite, timestamps shown in Network Admin should follow the network main site
	 * timezone (network->site_id). This avoids surprises when subsites use different timezones.
	 *
	 * @since 1.3.1
	 * @return array{tz:DateTimeZone,label:string}
	 */
	private function get_network_timezone_info() {
		$tz    = wp_timezone();
		$label = wp_timezone_string();

		if ( is_multisite() ) {
			$network = function_exists( 'get_network' ) ? get_network() : null;
			$site_id = $network && isset( $network->site_id ) ? (int) $network->site_id : 0;

			if ( $site_id > 0 ) {
				switch_to_blog( $site_id );
				$tz    = wp_timezone();
				$label = wp_timezone_string();
				restore_current_blog();
			}
		}

		if ( '' === (string) $label ) {
			$label = $tz instanceof DateTimeZone ? $tz->getName() : 'UTC';
		}

		return array(
			'tz'    => $tz,
			'label' => (string) $label,
		);
	}

	/**
	 * Determine if the current request is the network GA4 settings page.
	 *
	 * @since 1.3.1
	 * @return bool
	 */
	private function is_network_settings_page_request() {
		if ( ! is_multisite() || ! is_network_admin() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing parameter.
		if ( ! isset( $_GET['page'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing parameter.
		$page = sanitize_key( wp_unslash( $_GET['page'] ) );
		return 'beardo-ga4-network-settings' === $page;
	}

	/**
	 * Hide the WP admin footer bar on the network settings page.
	 *
	 * @since 1.3.1
	 */
	public function maybe_hide_wp_admin_footer() {
		if ( ! $this->is_network_settings_page_request() ) {
			return;
		}

		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			return;
		}

		wp_enqueue_style( 'beardo-ga4-admin', BEARDO_GA4_ASSETS_URL . self::ADMIN_CSS_PATH, array(), BEARDO_GA4_VERSION );
		wp_add_inline_style(
			'beardo-ga4-admin',
			'#wpfooter { display: none !important; } #wpbody-content { padding-bottom: 0 !important; }'
		);
	}

	/**
	 * Get the capability required to manage global GA4 settings.
	 *
	 * @since 1.0.1
	 * @return string Capability.
	 */
	private function get_global_manage_capability() {
		return is_multisite() ? 'manage_network' : 'manage_options';
	}

	/**
	 * Build a redirect URL to the global settings screen.
	 *
	 * @since 1.3.2
	 * @param array<string,string> $query_args Query args.
	 * @return string
	 */
	private function get_global_settings_redirect_url( $query_args ) {
		if ( is_multisite() ) {
			$defaults = array( 'page' => 'beardo-ga4-network-settings' );
			return add_query_arg( array_merge( $defaults, $query_args ), network_admin_url( 'settings.php' ) );
		}

		$defaults = array(
			'page' => 'beardo-ga4-settings',
			'tab'  => 'settings',
		);

		return add_query_arg( array_merge( $defaults, $query_args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * Redirect to the global settings screen and terminate execution.
	 *
	 * @since 1.3.2
	 * @param array<string,string> $query_args Query args.
	 */
	private function redirect_to_global_settings( $query_args ) {
		wp_safe_redirect( $this->get_global_settings_redirect_url( $query_args ) );
		exit;
	}

	/**
	 * Map an OAuth/settings error code to a user-friendly notice.
	 *
	 * @since 1.0.1
	 * @param string $error_code Error code from query string.
	 * @return array{type:string,title:string,message:string,steps:string[]}
	 */
	private function get_settings_error_notice( $error_code ) {
		$error_code = (string) $error_code;
		$type       = 'error';
		$title      = __( 'GA4 authentication problem', 'beardo-multisite-analytics-ga4' );
		$message    = __( 'Authentication did not complete successfully.', 'beardo-multisite-analytics-ga4' );
		$steps      = array(
			__( 'Confirm your OAuth Client ID and Client Secret are saved.', 'beardo-multisite-analytics-ga4' ),
			__( 'Confirm your Authorized redirect URI matches exactly the URL shown in the Instructions tab.', 'beardo-multisite-analytics-ga4' ),
			__( 'Make sure the Google Analytics Data API and Admin API are enabled in your Google Cloud project.', 'beardo-multisite-analytics-ga4' ),
			__( 'Click “Authenticate with Google” again and approve the consent prompt.', 'beardo-multisite-analytics-ga4' ),
		);

		// Errors emitted by our code.
		switch ( $error_code ) {
			case 'oauth_failed':
				$title   = __( 'GA4 authentication failed', 'beardo-multisite-analytics-ga4' );
				$message = __( 'Google returned an error while exchanging the authorization code for tokens.', 'beardo-multisite-analytics-ga4' );
				$steps[] = __( 'If this is a new setup, verify the app is configured under Google Auth Platform and published (Audience → Publish app), or that your account is added as a test user.', 'beardo-multisite-analytics-ga4' );
				break;
			case 'oauth_missing_code':
				$title   = __( 'GA4 authentication incomplete', 'beardo-multisite-analytics-ga4' );
				$message = __( 'Google did not return an authorization code. This can happen if the consent flow was cancelled or blocked.', 'beardo-multisite-analytics-ga4' );
				$steps   = array(
					__( 'Go back to the Settings tab and click “Authenticate with Google” again.', 'beardo-multisite-analytics-ga4' ),
					__( 'Ensure your browser is not blocking redirects or third-party cookies for the consent flow.', 'beardo-multisite-analytics-ga4' ),
				);
				break;
			case 'oauth_state_invalid':
				$title   = __( 'GA4 authentication expired', 'beardo-multisite-analytics-ga4' );
				$message = __( 'The authentication attempt expired or did not match your current session.', 'beardo-multisite-analytics-ga4' );
				$steps   = array(
					__( 'Return to the Settings tab and start authentication again.', 'beardo-multisite-analytics-ga4' ),
					__( 'If you have multiple admin tabs open, try using only one tab during authentication.', 'beardo-multisite-analytics-ga4' ),
				);
				break;
			default:
				break;
		}

		// Errors emitted by Google are passed as oauth_{error}.
		if ( 0 === strpos( $error_code, 'oauth_' ) && ! in_array( $error_code, array( 'oauth_failed', 'oauth_missing_code', 'oauth_state_invalid' ), true ) ) {
			$google_error = substr( $error_code, 5 );
			switch ( $google_error ) {
				case 'access_denied':
					$type    = 'warning';
					$title   = __( 'GA4 access was denied', 'beardo-multisite-analytics-ga4' );
					$message = __( 'You cancelled the consent screen or did not grant access.', 'beardo-multisite-analytics-ga4' );
					$steps   = array(
						__( 'Click “Authenticate with Google” again and approve the consent prompt.', 'beardo-multisite-analytics-ga4' ),
						__( 'Make sure you are signing into the correct Google account that has access to your GA4 properties.', 'beardo-multisite-analytics-ga4' ),
					);
					break;
				case 'invalid_client':
				case 'unauthorized_client':
					$title   = __( 'OAuth client configuration is invalid', 'beardo-multisite-analytics-ga4' );
					$message = __( 'Google rejected the client credentials for this site.', 'beardo-multisite-analytics-ga4' );
					$steps   = array(
						__( 'Verify the Client ID and Client Secret were copied from the correct Google Cloud project.', 'beardo-multisite-analytics-ga4' ),
						__( 'Ensure the OAuth client type is “Web application”.', 'beardo-multisite-analytics-ga4' ),
						__( 'Confirm the Authorized redirect URI matches exactly the one shown in the Instructions tab.', 'beardo-multisite-analytics-ga4' ),
					);
					break;
				default:
					// Keep generic message/steps, but tailor title.
					$title   = __( 'GA4 authentication error', 'beardo-multisite-analytics-ga4' );
					$message = sprintf(
						/* translators: %s: error code */
						__( 'Google returned an authentication error: %s.', 'beardo-multisite-analytics-ga4' ),
						esc_html( $google_error )
					);
					break;
			}
		}

		return array(
			'type'    => $type,
			'title'   => $title,
			'message' => $message,
			'steps'   => $steps,
		);
	}

	/**
	 * Render an error notice based on the current request query param `error`.
	 *
	 * @since 1.0.1
	 */
	private function render_settings_error_notice_if_present() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status parameter.
		if ( ! isset( $_GET['error'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status parameter.
		$error_code = sanitize_text_field( wp_unslash( $_GET['error'] ) );
		if ( '' === $error_code ) {
			return;
		}

		$notice = $this->get_settings_error_notice( $error_code );
		$classes = 'notice notice-' . ( 'warning' === $notice['type'] ? 'warning' : 'error' ) . ' is-dismissible';
		?>
		<div class="<?php echo esc_attr( $classes ); ?>">
			<p><strong><?php echo esc_html( $notice['title'] ); ?></strong></p>
			<p><?php echo esc_html( $notice['message'] ); ?></p>
			<?php if ( ! empty( $notice['steps'] ) ) : ?>
				<p><strong><?php echo esc_html__( 'How to fix', 'beardo-multisite-analytics-ga4' ); ?>:</strong></p>
				<ul style="margin-left: 1.2em; list-style: disc;">
					<?php foreach ( $notice['steps'] as $step ) : ?>
						<li><?php echo esc_html( $step ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Add network admin menu.
	 *
	 * @since 1.0.0
	 */
	public function add_network_admin_menu() {
		$this->remember_page_hook(
			add_submenu_page(
				'settings.php',
				__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ),
				__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ),
				'manage_network',
				'beardo-ga4-network-settings',
				array( $this, 'render_network_settings_page' )
			)
		);
	}

	/**
	 * Add subsite admin menu.
	 *
	 * @since 1.0.0
	 */
	public function add_subsite_admin_menu() {
		$this->remember_page_hook(
			add_options_page(
				__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ),
				__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ),
				'manage_options',
				'beardo-ga4-settings',
				array( $this, 'render_subsite_settings_page' )
			)
		);

		$entry = $this->get_dashboard_analytics_submenu_entry();

		$this->remember_page_hook(
			add_dashboard_page(
				$entry[3],
				$entry[0],
				$entry[1],
				$entry[2],
				array( $this, 'render_dashboard_analytics_page' )
			)
		);
	}

	/**
	 * Build the Dashboard submenu entry for the analytics page.
	 *
	 * Uses core's $submenu row layout: menu title, capability, slug, page title.
	 *
	 * @since 1.8.3
	 * @return array{0: string, 1: string, 2: string, 3: string}
	 */
	private function get_dashboard_analytics_submenu_entry() {
		return array(
			__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ),
			self::DASHBOARD_ANALYTICS_CAPABILITY,
			self::DASHBOARD_ANALYTICS_SLUG,
			__( 'GA4 Analytics Dashboard', 'beardo-multisite-analytics-ga4' ),
		);
	}

	/**
	 * Keep the analytics page reachable after a menu editor rebuilds the admin menu.
	 *
	 * Core's user_can_access_admin_page() finds the requested page by scanning
	 * the global $submenu tree. Menu editors such as WP Admin Pro Customizer
	 * empty that tree and rebuild it from a per-role configuration, so a role
	 * whose configuration omits this entry is refused with "Sorry, you are not
	 * allowed to access this page" even though the page only needs `read`.
	 *
	 * Runs last on admin_menu, only on a request for this page, and only when
	 * the entry is missing. The Dashboard parent is placed first so core
	 * resolves the page's parent (and hook name) the way it was registered.
	 *
	 * @since 1.8.3
	 * @return void
	 */
	public function ensure_dashboard_analytics_page_access() {
		global $submenu;

		if ( ! $this->is_dashboard_analytics_page_request() || ! current_user_can( self::DASHBOARD_ANALYTICS_CAPABILITY ) ) {
			return;
		}

		$submenu = is_array( $submenu ) ? $submenu : array();
		$entries = isset( $submenu[ self::DASHBOARD_PARENT_FILE ] ) && is_array( $submenu[ self::DASHBOARD_PARENT_FILE ] )
			? $submenu[ self::DASHBOARD_PARENT_FILE ]
			: array();

		foreach ( $entries as $entry ) {
			if ( isset( $entry[2] ) && self::DASHBOARD_ANALYTICS_SLUG === $entry[2] ) {
				return;
			}
		}

		$entries[] = $this->get_dashboard_analytics_submenu_entry();
		$submenu   = array( self::DASHBOARD_PARENT_FILE => $entries ) + $submenu;
	}

	/**
	 * Whether the current admin request is for the Dashboard analytics page.
	 *
	 * @since 1.8.3
	 * @return bool
	 */
	private function is_dashboard_analytics_page_request() {
		$pagenow     = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		$plugin_page = isset( $GLOBALS['plugin_page'] ) ? (string) $GLOBALS['plugin_page'] : '';

		return self::DASHBOARD_PARENT_FILE === $pagenow && self::DASHBOARD_ANALYTICS_SLUG === $plugin_page;
	}

	/**
	 * Record a page hook returned by an add_*_page() registration.
	 *
	 * Core returns false when the current user lacks the page capability;
	 * those registrations are skipped, matching the screens that can render.
	 *
	 * @since 1.7.3
	 * @param string|false $page_hook Page hook, or false when not registered.
	 * @return void
	 */
	private function remember_page_hook( $page_hook ) {
		if ( is_string( $page_hook ) && '' !== $page_hook ) {
			$this->page_hooks[] = $page_hook;
		}
	}

	/**
	 * Get the page hooks captured at menu registration time.
	 *
	 * @since 1.7.3
	 * @return string[]
	 */
	public function get_page_hooks() {
		return $this->page_hooks;
	}

	/**
	 * Render GA4 analytics full page under the Dashboard menu.
	 *
	 * @since 1.5.2
	 */
	public function render_dashboard_analytics_page() {
		if ( ! current_user_can( self::DASHBOARD_ANALYTICS_CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'beardo-multisite-analytics-ga4' ) );
		}

		$plugin = Beardo_GA4_Multisite_Dashboard::instance();

		if ( isset( $plugin->analytics_view ) && $plugin->analytics_view instanceof Beardo_GA4_Analytics_View ) {
			$plugin->analytics_view->render_full_page();
			return;
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ) . '</h1>';
		echo '<p>' . esc_html__( 'Analytics dashboard is not available right now.', 'beardo-multisite-analytics-ga4' ) . '</p></div>';
	}

	/**
	 * Handle network settings save.
	 *
	 * @since 1.0.0
	 */
	public function handle_network_settings() {
		// Only handle global settings saves in the right admin context.
		if ( ( is_multisite() && ! is_network_admin() ) || ( ! is_multisite() && is_network_admin() ) ) {
			return;
		}

		// Check if form submitted.
		if ( ! isset( $_POST['beardo_ga4_network_settings_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['beardo_ga4_network_settings_nonce'] ) );

		// Verify nonce and permissions.
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'beardo_ga4_network_settings' ) || ! current_user_can( $this->get_global_manage_capability() ) ) {
			return;
		}

		// Save OAuth credentials.
		if ( isset( $_POST['beardo_ga4_client_id'] ) ) {
			$client_id = sanitize_text_field( wp_unslash( $_POST['beardo_ga4_client_id'] ) );
			Beardo_GA4_Options::update_global( 'beardo_ga4_network_client_id', Beardo_GA4_Crypto::encrypt( $client_id, 'beardo_ga4_network_client_id' ) );
		}

		if ( isset( $_POST['beardo_ga4_client_secret'] ) ) {
			$client_secret = sanitize_text_field( wp_unslash( $_POST['beardo_ga4_client_secret'] ) );
			Beardo_GA4_Options::update_global( 'beardo_ga4_network_client_secret', Beardo_GA4_Crypto::encrypt( $client_secret, 'beardo_ga4_network_client_secret' ) );
		}

		// Save cache duration.
		if ( isset( $_POST['beardo_ga4_cache_duration'] ) ) {
			$duration = intval( wp_unslash( $_POST['beardo_ga4_cache_duration'] ) );
			Beardo_GA4_Options::update_global( 'beardo_ga4_cache_duration', $duration );
		}

		// Save error notification emails.
		if ( isset( $_POST['beardo_ga4_error_emails'] ) ) {
			Beardo_GA4_Options::update_global( 'beardo_ga4_network_error_emails', sanitize_textarea_field( wp_unslash( $_POST['beardo_ga4_error_emails'] ) ) );
		}

		// Save logging setting.
		if ( isset( $_POST['beardo_ga4_enable_logging'] ) ) {
			$enable_logging = sanitize_text_field( wp_unslash( $_POST['beardo_ga4_enable_logging'] ) );
			Beardo_GA4_Options::update_global( 'beardo_ga4_enable_logging', in_array( strtolower( $enable_logging ), array( '1', 'true', 'on', 'yes' ), true ) );
		} else {
			Beardo_GA4_Options::update_global( 'beardo_ga4_enable_logging', false );
		}

		Beardo_GA4_Options::update_global( 'beardo_ga4_keep_data_on_uninstall', isset( $_POST['beardo_ga4_keep_data_on_uninstall'] ) );

		// Redirect with success message.
		if ( is_multisite() ) {
			$redirect_url = add_query_arg(
				array(
					'page'    => 'beardo-ga4-network-settings',
					'updated' => 'true',
				),
				network_admin_url( 'settings.php' )
			);
		} else {
			$redirect_url = add_query_arg(
				array(
					'page'    => 'beardo-ga4-settings',
					'tab'     => 'settings',
					'updated' => 'true',
				),
				admin_url( 'options-general.php' )
			);
		}

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Handle OAuth callback via admin-post.php (standard WordPress routing).
	 *
	 * @since 1.0.0
	 */
	public function handle_oauth_callback_post() {
		// If the callback is hit while logged out, send user to login and back here.
		if ( ! is_user_logged_in() ) {
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			// Build the return URL from the site URL to avoid trusting Host headers.
			$current_url = esc_url_raw( home_url( $request_uri ) );

			wp_safe_redirect( wp_login_url( $current_url ) );
			exit;
		}

		// Check permissions.
		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) );
		}

		// Get authorization code and state.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth callback values come from Google redirect.
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth callback values come from Google redirect.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth callback values come from Google redirect.
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';

		// Handle OAuth errors from Google.
		if ( ! empty( $error ) ) {
			$this->redirect_to_global_settings(
				array(
					'error' => 'oauth_' . $error,
				)
			);
		}

		if ( empty( $code ) ) {
			// Redirect back with an actionable error (better UX than a fatal screen).
			$this->redirect_to_global_settings(
				array(
					'error' => 'oauth_missing_code',
				)
			);
		}

		// Verify and consume state token.
		if ( empty( $state ) || ! $this->api->validate_and_consume_oauth_state( $state, get_current_user_id() ) ) {
			$this->redirect_to_global_settings(
				array(
					'error' => 'oauth_state_invalid',
				)
			);
		}

		// Exchange code for token.
		$result = $this->api->exchange_code_for_token( $code );

		// Redirect back to settings with auth status.
		if ( is_wp_error( $result ) ) {
			$this->redirect_to_global_settings(
				array(
					'error' => 'oauth_failed',
				)
			);
		} else {
			$success_args = array( 'updated' => 'authenticated' );
			if ( is_multisite() ) {
				$success_args['tab'] = 'properties';
			}
			$this->redirect_to_global_settings( $success_args );
		}
	}

	/**
	 * Read a text field from POST.
	 *
	 * @since 1.3.2
	 * @param string $key Field key.
	 * @param string $default Default value.
	 * @return string
	 */
	private function get_post_text( $key, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by each calling export handler.
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by each calling export handler.
		return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
	}

	/**
	 * Read and normalize order direction from POST.
	 *
	 * @since 1.3.2
	 * @param string $default Default direction.
	 * @return string
	 */
	private function get_post_order_direction( $default = 'ASC' ) {
		$order = strtoupper( sanitize_key( $this->get_post_text( 'order', $default ) ) );
		return 'DESC' === $order ? 'DESC' : 'ASC';
	}

	/**
	 * Start a CSV download response and return writable output stream.
	 *
	 * @since 1.3.2
	 * @param string   $filename Download filename.
	 * @param string[] $header_row CSV header row.
	 * @return resource
	 */
	private function start_csv_response( $filename, $header_row ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		header( 'X-Content-Type-Options: nosniff' );

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			wp_die(
				esc_html__( 'Unable to generate export.', 'beardo-multisite-analytics-ga4' ),
				esc_html__( 'Server error', 'beardo-multisite-analytics-ga4' ),
				array( 'response' => 500 )
			);
		}

		fputcsv( $output, $header_row );
		return $output;
	}

	/**
	 * Finalize CSV response.
	 *
	 * @since 1.3.2
	 * @param resource $output Output stream.
	 */
	private function finish_csv_response( $output ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing local php://output stream handle.
		fclose( $output );
		exit;
	}

	/**
	 * Build property rows used by properties CSV export.
	 *
	 * @since 1.3.2
	 * @param array $properties Properties list.
	 * @param array $property_domains Domains mapped by property ID.
	 * @return array<int,array{id:string,name:string,domain:string,account_name:string}>
	 */
	private function get_properties_export_rows( $properties, $property_domains ) {
		$rows = array();

		foreach ( $properties as $property ) {
			if ( ! is_array( $property ) ) {
				continue;
			}

			$id         = isset( $property['id'] ) ? (string) $property['id'] : '';
			$domains    = ( '' !== $id && isset( $property_domains[ $id ] ) && is_array( $property_domains[ $id ] ) ) ? $property_domains[ $id ] : array();
			$domain_text = ! empty( $domains ) ? implode( ', ', array_map( 'strval', $domains ) ) : '';

			$rows[] = array(
				'id'           => $id,
				'name'         => isset( $property['name'] ) ? (string) $property['name'] : '',
				'domain'       => $domain_text,
				'account_name' => isset( $property['account_name'] ) ? (string) $property['account_name'] : '',
			);
		}

		return $rows;
	}

	/**
	 * Apply search term filtering to properties export rows.
	 *
	 * @since 1.3.2
	 * @param array<int,array{id:string,name:string,domain:string,account_name:string}> $rows Rows.
	 * @param string $search Search term.
	 * @return array<int,array{id:string,name:string,domain:string,account_name:string}>
	 */
	private function filter_properties_export_rows( $rows, $search ) {
		if ( '' === $search ) {
			return $rows;
		}

		$needle = strtolower( $search );
		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $needle ) {
					return false !== strpos( strtolower( (string) $row['name'] ), $needle )
						|| false !== strpos( strtolower( (string) $row['id'] ), $needle )
						|| false !== strpos( strtolower( (string) $row['account_name'] ), $needle );
				}
			)
		);
	}

	/**
	 * Sort properties export rows.
	 *
	 * @since 1.3.2
	 * @param array<int,array{id:string,name:string,domain:string,account_name:string}> $rows Rows.
	 * @param string $orderby Order by key.
	 * @param string $order Direction.
	 * @return array<int,array{id:string,name:string,domain:string,account_name:string}>
	 */
	private function sort_properties_export_rows( $rows, $orderby, $order ) {
		$valid_orderby = array( 'name', 'domain', 'property_id', 'account_name' );
		if ( ! in_array( $orderby, $valid_orderby, true ) ) {
			$orderby = 'name';
		}

		usort(
			$rows,
			static function ( $a, $b ) use ( $orderby, $order ) {
				if ( 'property_id' === $orderby ) {
					$va = (string) $a['id'];
					$vb = (string) $b['id'];
				} else {
					$va = (string) $a[ $orderby ];
					$vb = (string) $b[ $orderby ];
				}

				$cmp = strnatcasecmp( $va, $vb );
				return ( 'DESC' === $order ) ? ( 0 - $cmp ) : $cmp;
			}
		);

		return $rows;
	}

	/**
	 * Apply search filter to subsite export rows.
	 *
	 * @since 1.3.2
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @param string $search Search term.
	 * @return array<int,array<string,mixed>>
	 */
	private function filter_sites_export_rows( $rows, $search ) {
		if ( '' === $search ) {
			return $rows;
		}

		$needle = strtolower( $search );
		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $needle ) {
					$site_name      = isset( $row['site_name'] ) ? strtolower( (string) $row['site_name'] ) : '';
					$domain         = isset( $row['domain'] ) ? strtolower( (string) $row['domain'] ) : '';
					$property_label = isset( $row['property_label'] ) ? strtolower( (string) $row['property_label'] ) : '';

					return false !== strpos( $site_name, $needle )
						|| false !== strpos( $domain, $needle )
						|| false !== strpos( $property_label, $needle );
				}
			)
		);
	}

	/**
	 * Sort subsite export rows.
	 *
	 * @since 1.3.2
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @param string $orderby Order by key.
	 * @param string $order Direction.
	 * @return array<int,array<string,mixed>>
	 */
	private function sort_sites_export_rows( $rows, $orderby, $order ) {
		$valid_orderby = array( 'site_name', 'domain', 'property_label' );
		if ( ! in_array( $orderby, $valid_orderby, true ) ) {
			$orderby = 'site_name';
		}

		usort(
			$rows,
			static function ( $a, $b ) use ( $orderby, $order ) {
				$va = isset( $a[ $orderby ] ) ? (string) $a[ $orderby ] : '';
				$vb = isset( $b[ $orderby ] ) ? (string) $b[ $orderby ] : '';
				$cmp = strnatcasecmp( $va, $vb );

				return ( 'DESC' === $order ) ? ( 0 - $cmp ) : $cmp;
			}
		);

		return $rows;
	}

	/**
	 * Register subsite settings.
	 *
	 * @since 1.0.0
	 */
	public function register_subsite_settings() {
		register_setting(
			'beardo_ga4_settings',
			'beardo_ga4_property_id',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_property_id_setting' ),
			)
		);
	}

	/**
	 * Validate the submitted property ID before WordPress saves it.
	 *
	 * The property name is not submitted by the settings form. When the ID is
	 * valid, store the matching name from the approved property list. Invalid
	 * IDs leave the existing ID and name unchanged, and submitted names are
	 * never accepted.
	 *
	 * @since 1.5.2
	 * @param mixed $value Submitted property ID.
	 * @return string
	 */
	public function sanitize_property_id_setting( $value ) {
		$properties = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );
		if ( ! is_array( $properties ) ) {
			$properties = array();
		}

		$selection   = $this->validate_property_selection( $value, $properties );
		$property_id = (string) get_option( 'beardo_ga4_property_id', '' );

		if ( $selection['valid'] ) {
			$this->clear_property_cache_if_selection_changed( $selection['id'] );
			update_option( 'beardo_ga4_property_name', $selection['name'] );
			$property_id = $selection['id'];
		} else {
			add_settings_error(
				'beardo_ga4_property_id',
				'invalid_property_id',
				'' !== $selection['error'] ? $selection['error'] : __( 'Invalid GA4 property selected.', 'beardo-multisite-analytics-ga4' )
			);
		}

		return $property_id;
	}

	/**
	 * Validate a submitted property selection against the approved property list.
	 * Empty input clears the selection; non-empty input must be canonical digits
	 * and match a property in the approved list.
	 *
	 * @since 1.5.2
	 * @param mixed                         $submitted_id Submitted property ID.
	 * @param array<int,array<string,mixed>> $properties   Approved properties.
	 * @return array{valid:bool,id:string,name:string}
	 */
	private function validate_property_selection( $submitted_id, $properties ) {
		$selection = array(
			'valid' => false,
			'id'    => '',
			'name'  => '',
			'error' => '',
		);

		if ( is_scalar( $submitted_id ) ) {
			$submitted_id = trim( (string) $submitted_id );
			if ( '' === $submitted_id ) {
				$selection['valid'] = true;
			} elseif ( preg_match( '/^\d+$/', $submitted_id ) && is_array( $properties ) ) {
				foreach ( $properties as $property ) {
					$allowed_id = $this->get_known_property_id_from_property( $property );

					if ( '' !== $allowed_id && $submitted_id === $allowed_id ) {
						$allowed_name = ( isset( $property['name'] ) && is_scalar( $property['name'] ) ) ? (string) $property['name'] : '';
						$selection = $this->apply_domain_match(
							array(
								'valid' => true,
								'id'    => $allowed_id,
								'name'  => $allowed_name,
								'error' => '',
							)
						);
						break;
					}
				}
			}
		}

		return $selection;
	}

	/**
	 * Reject a property whose web streams don't include this site's domain.
	 *
	 * On multisite the approved list holds every property the network's Google
	 * account can see, including other subsites' properties, so being on that
	 * list is not enough.
	 *
	 * @since 1.8.1
	 * @param array{valid:bool,id:string,name:string,error:string} $selection Valid selection.
	 * @return array{valid:bool,id:string,name:string,error:string}
	 */
	private function apply_domain_match( $selection ) {
		if ( ! Beardo_GA4_Domain_Match::is_enforced() ) {
			return $selection;
		}

		if ( ! Beardo_GA4_Domain_Match::has_known_domains( $selection['id'] ) && is_object( $this->api ) && method_exists( $this->api, 'ensure_property_domains_cached' ) ) {
			$this->api->ensure_property_domains_cached( $selection['id'] );
		}

		if ( ! Beardo_GA4_Domain_Match::property_matches_site( $selection['id'] ) ) {
			$selection = array(
				'valid' => false,
				'id'    => '',
				'name'  => '',
				'error' => Beardo_GA4_Domain_Match::mismatch_message(),
			);
		}

		return $selection;
	}

	/**
	 * Properties this site may choose from (all of them when not enforced).
	 *
	 * @since 1.8.1
	 * @param mixed $properties Approved properties.
	 * @return array<int,array<string,mixed>>
	 */
	private function filter_properties_for_site( $properties ) {
		$properties = is_array( $properties ) ? $properties : array();
		if ( ! Beardo_GA4_Domain_Match::is_enforced() ) {
			return $properties;
		}

		return array_values(
			array_filter(
				$properties,
				function ( $property ) {
					$property_id = $this->get_known_property_id_from_property( $property );
					return '' !== $property_id && Beardo_GA4_Domain_Match::property_matches_site( $property_id );
				}
			)
		);
	}

	/**
	 * Get a canonical property ID from a cached property row.
	 *
	 * @since 1.5.2
	 * @param mixed $property Cached property row.
	 * @return string
	 */
	private function get_known_property_id_from_property( $property ) {
		$property_id = '';

		if ( is_array( $property ) && isset( $property['id'] ) && is_scalar( $property['id'] ) ) {
			$property_id = trim( (string) $property['id'] );
		}

		if ( '' !== $property_id && ! preg_match( '/^\d+$/', $property_id ) ) {
			$property_id = '';
		}

		return $property_id;
	}

	/**
	 * Store a validated property selection and clear stale analytics if it changed.
	 *
	 * @since 1.5.2
	 * @param string $property_id   Validated property ID.
	 * @param string $property_name Allowlist-derived property name.
	 * @return void
	 */
	private function save_valid_property_selection( $property_id, $property_name ) {
		$this->clear_property_cache_if_selection_changed( $property_id );
		update_option( 'beardo_ga4_property_id', $property_id );
		update_option( 'beardo_ga4_property_name', $property_name );
	}

	/**
	 * Clear this site's analytics transients when the selected property changes.
	 *
	 * @since 1.5.2
	 * @param string $property_id Validated property ID about to be stored.
	 * @return void
	 */
	private function clear_property_cache_if_selection_changed( $property_id ) {
		$stored_property_id  = get_option( 'beardo_ga4_property_id', '' );
		$current_property_id = is_scalar( $stored_property_id ) ? trim( (string) $stored_property_id ) : '';

		if ( $current_property_id !== $property_id ) {
			$this->cache->delete_blog_cache( get_current_blog_id() );
		}
	}

	/**
	 * Render network settings page.
	 *
	 * @since 1.0.0
	 */
	public function render_network_settings_page() {
		if ( ! current_user_can( 'manage_network' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'beardo-multisite-analytics-ga4' ) );
		}

		$is_authenticated = $this->api->is_authenticated();

		// Get current tab (default depends on auth state).
		$active_tab = $this->get_default_network_settings_tab( $is_authenticated );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		if ( isset( $_GET['tab'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
			$active_tab = sanitize_text_field( wp_unslash( $_GET['tab'] ) );
		}

		$view_data = $this->get_network_settings_view_data();

		// If not authenticated, force users back to Settings tab.
		if ( ! $is_authenticated && in_array( $active_tab, array( 'properties', 'subsites' ), true ) ) {
			$active_tab = 'settings';
		}

		// Enqueue admin styles.
		wp_enqueue_style( 'beardo-ga4-admin', BEARDO_GA4_ASSETS_URL . self::ADMIN_CSS_PATH, array(), BEARDO_GA4_VERSION );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ); ?></h1>

			<h2 class="nav-tab-wrapper">
				<?php if ( $is_authenticated ) : ?>
					<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'beardo-ga4-network-settings', 'tab' => 'properties' ), network_admin_url( 'settings.php' ) ) ); ?>" class="nav-tab <?php echo $active_tab === 'properties' ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html__( 'Properties', 'beardo-multisite-analytics-ga4' ); ?>
					</a>
					<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'beardo-ga4-network-settings', 'tab' => 'subsites' ), network_admin_url( 'settings.php' ) ) ); ?>" class="nav-tab <?php echo $active_tab === 'subsites' ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html__( 'Subsites', 'beardo-multisite-analytics-ga4' ); ?>
					</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'beardo-ga4-network-settings', 'tab' => 'settings' ), network_admin_url( 'settings.php' ) ) ); ?>" class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html__( 'Settings', 'beardo-multisite-analytics-ga4' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'beardo-ga4-network-settings', 'tab' => 'instructions' ), network_admin_url( 'settings.php' ) ) ); ?>" class="nav-tab <?php echo $active_tab === 'instructions' ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html__( 'Instructions', 'beardo-multisite-analytics-ga4' ); ?>
				</a>
			</h2>

			<?php
			$this->render_network_settings_update_notice();

			$this->render_settings_error_notice_if_present();
			$this->render_network_admin_notices_if_present();

			$this->render_network_settings_content( $active_tab, $is_authenticated, $view_data );

			// Enqueue settings page script (handlers no-op if elements missing).
			$this->enqueue_admin_settings_assets();
			?>
		</div>
		<?php
	}

	/**
	 * Get the default network settings tab.
	 *
	 * @since 1.3.2
	 * @param bool $is_authenticated Whether the user is authenticated.
	 * @return string
	 */
	private function get_default_network_settings_tab( $is_authenticated ) {
		return $is_authenticated ? 'properties' : 'settings';
	}

	/**
	 * Gather data needed for the network settings view.
	 *
	 * @since 1.3.2
	 * @return array<string,mixed>
	 */
	private function get_network_settings_view_data() {
		$client_id_stored     = (string) Beardo_GA4_Options::get_global( 'beardo_ga4_network_client_id', '' );
		$client_secret_stored = (string) Beardo_GA4_Options::get_global( 'beardo_ga4_network_client_secret', '' );

		return array(
			'client_id'       => Beardo_GA4_Crypto::decrypt( $client_id_stored, 'beardo_ga4_network_client_id', true ),
			'client_secret'   => Beardo_GA4_Crypto::decrypt( $client_secret_stored, 'beardo_ga4_network_client_secret', true ),
			'cache_duration'  => Beardo_GA4_Options::get_global( 'beardo_ga4_cache_duration', 12 ),
			'error_emails'    => Beardo_GA4_Options::get_global( 'beardo_ga4_network_error_emails', '' ),
			'logging_enabled' => Beardo_GA4_Options::get_global( 'beardo_ga4_enable_logging', false ),
			'keep_data_on_uninstall' => Beardo_GA4_Options::get_global( 'beardo_ga4_keep_data_on_uninstall', true ),
			'properties'      => Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() ),
		);
	}

	/**
	 * Render a success notice for the network settings page when applicable.
	 *
	 * @since 1.3.2
	 * @return void
	 */
	private function render_network_settings_update_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status parameter.
		if ( ! isset( $_GET['updated'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status parameter.
		$updated = sanitize_text_field( wp_unslash( $_GET['updated'] ) );
		$message = '';

		if ( 'authenticated' === $updated ) {
			$message = __( 'Successfully authenticated with Google Analytics!', 'beardo-multisite-analytics-ga4' );
		} elseif ( 'true' === $updated ) {
			$message = __( 'Settings saved successfully!', 'beardo-multisite-analytics-ga4' );
		}

		if ( '' === $message ) {
			return;
		}
		?>
		<div class="notice notice-success is-dismissible">
			<p><?php echo esc_html( $message ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the active tab content on the network settings page.
	 *
	 * @since 1.3.2
	 * @param string $active_tab Active tab key.
	 * @param bool   $is_authenticated Whether the user is authenticated.
	 * @param array  $view_data Settings page view data.
	 * @return void
	 */
	private function render_network_settings_content( $active_tab, $is_authenticated, $view_data ) {
		if ( 'instructions' === $active_tab ) {
			$this->render_instructions_tab();
			return;
		}

		if ( 'properties' === $active_tab ) {
			$this->render_properties_tab( $is_authenticated, $view_data['properties'] );
			return;
		}

		if ( 'subsites' === $active_tab ) {
			$this->render_subsites_tab( $is_authenticated, $view_data['properties'] );
			return;
		}

		$this->render_settings_tab(
			$view_data['client_id'],
			$view_data['client_secret'],
			$view_data['cache_duration'],
			$view_data['error_emails'],
			$view_data['logging_enabled'],
			$is_authenticated,
			$view_data['properties']
		);
	}

	/**
	 * Render Properties tab content.
	 *
	 * @since 1.3.2
	 * @param bool  $is_authenticated Is authenticated.
	 * @param array $properties Cached properties list.
	 */
	private function render_properties_tab( $is_authenticated, $properties ) {
		if ( ! $is_authenticated ) {
			?>
			<div class="notice notice-warning">
				<p><?php echo esc_html__( 'Authenticate first to load available GA4 properties.', 'beardo-multisite-analytics-ga4' ); ?></p>
			</div>
			<?php
			return;
		}

		$properties_last_sync_ts = (int) Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties_last_sync', 0 );
		$network_tz_info         = $this->get_network_timezone_info();
		$property_domains        = Beardo_GA4_Options::get_global( 'beardo_ga4_property_web_domains', array() );
		if ( ! is_array( $property_domains ) ) {
			$property_domains = array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters.
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters.
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';

		?>
		<div class="ga4-settings-container">
			<div class="ga4-properties-box">
				<h2 style="display:flex; align-items:center; justify-content:space-between; gap: 10px;">
					<span><?php echo esc_html__( 'Available GA4 Properties', 'beardo-multisite-analytics-ga4' ); ?></span>
					<span style="display:inline-flex; align-items:center; gap: 6px;">
						<?php $this->render_resync_button(); ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block; margin: 0;">
							<?php wp_nonce_field( 'beardo_ga4_export_properties_csv' ); ?>
							<input type="hidden" name="action" value="beardo_ga4_export_properties_csv">
							<input type="hidden" name="s" value="<?php echo esc_attr( $search ); ?>">
							<input type="hidden" name="orderby" value="<?php echo esc_attr( $orderby ); ?>">
							<input type="hidden" name="order" value="<?php echo esc_attr( $order ); ?>">
							<button type="submit" class="button button-small">
								<span class="dashicons dashicons-download"></span>
								<?php echo esc_html__( 'Export CSV', 'beardo-multisite-analytics-ga4' ); ?>
							</button>
						</form>
					</span>
				</h2>

				<p class="description" style="margin-top: 6px;">
					<?php
					if ( $properties_last_sync_ts > 0 ) {
						$formatted_sync = wp_date(
							get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
							$properties_last_sync_ts,
							$network_tz_info['tz']
						);
						printf(
							/* translators: 1: formatted date/time, 2: timezone label */
							esc_html__( 'Last synced: %1$s (%2$s)', 'beardo-multisite-analytics-ga4' ),
							esc_html( $formatted_sync ),
							esc_html( $network_tz_info['label'] )
						);
					} else {
						echo esc_html__( 'Last synced: Not yet synced.', 'beardo-multisite-analytics-ga4' );
					}
					?>
				</p>

				<?php $this->render_properties_error_notice(); ?>

				<?php
				// admin-settings.js looks up every property never looked up (all
				// table pages: subsites can only pick properties with known
				// domains) and reports progress here.
				?>
				<div id="ga4-domains-progress" class="ga4-inline-status" aria-live="polite" hidden
					data-total="<?php echo esc_attr( (string) count( $this->get_cached_network_property_ids() ) ); ?>"
					data-pending-count="<?php echo esc_attr( (string) $this->count_properties_without_domains( $properties, $property_domains ) ); ?>"><p></p></div>

				<?php
				$table = new Beardo_GA4_Properties_List_Table( $properties, $property_domains );
				$table->prepare_items();
				?>
				<form method="get">
					<input type="hidden" name="page" value="beardo-ga4-network-settings" />
					<input type="hidden" name="tab" value="properties" />
					<?php $table->search_box( __( 'Search properties', 'beardo-multisite-analytics-ga4' ), 'beardo-ga4-properties' ); ?>
					<?php $table->display(); ?>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Subsites tab content.
	 *
	 * @since 1.3.2
	 * @param bool  $is_authenticated Is authenticated.
	 * @param array $properties Cached properties list.
	 */
	private function render_subsites_tab( $is_authenticated, $properties ) {
		if ( ! $is_authenticated ) {
			?>
			<div class="notice notice-warning">
				<p><?php echo esc_html__( 'Authenticate first to manage and review subsite property selections.', 'beardo-multisite-analytics-ga4' ); ?></p>
			</div>
			<?php
			return;
		}

		require_once plugin_dir_path( __FILE__ ) . 'class-ga4-sites-list-table.php';

		$site_rows = $this->get_network_site_property_rows( $properties, true );
		$table = new Beardo_GA4_Sites_List_Table( $site_rows );
		$table->prepare_items();
		?>
		<div class="ga4-settings-container">
			<div class="ga4-properties-box">
				<h2 style="display:flex; align-items:center; justify-content:space-between; gap: 10px;">
					<span><?php echo esc_html__( 'Subsites Using GA4', 'beardo-multisite-analytics-ga4' ); ?></span>
					<span style="display:inline-flex; align-items:center; gap: 6px;">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block; margin: 0;">
							<?php wp_nonce_field( 'beardo_ga4_export_sites_csv' ); ?>
							<input type="hidden" name="action" value="beardo_ga4_export_sites_csv">
							<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters. ?>
							<input type="hidden" name="s" value="<?php echo esc_attr( isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '' ); ?>">
							<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters. ?>
							<input type="hidden" name="orderby" value="<?php echo esc_attr( isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '' ); ?>">
							<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list table parameters. ?>
							<input type="hidden" name="order" value="<?php echo esc_attr( isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '' ); ?>">
							<button type="submit" class="button button-small">
								<span class="dashicons dashicons-download"></span>
								<?php echo esc_html__( 'Export CSV', 'beardo-multisite-analytics-ga4' ); ?>
							</button>
						</form>
					</span>
				</h2>

				<?php $table->search_box( __( 'Search Sites', 'beardo-multisite-analytics-ga4' ), 'beardo-ga4-sites' ); ?>
				<?php $table->display(); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render persistent network admin notices produced by runtime errors.
	 *
	 * @since 1.2.0
	 */
	private function render_network_admin_notices_if_present() {
		if ( ! is_multisite() || ! is_network_admin() ) {
			return;
		}

		$notices = $this->error_handler->get_network_admin_notices();
		if ( empty( $notices ) ) {
			return;
		}

		foreach ( $notices as $notice ) {
			$this->render_network_admin_notice_item( $notice );
		}
	}

	/**
	 * Render one network admin notice item.
	 *
	 * @since 1.5.2
	 * @param array<string,mixed> $notice Notice payload.
	 */
	private function render_network_admin_notice_item( $notice ) {
		$title        = isset( $notice['title'] ) ? (string) $notice['title'] : __( 'GA4 Analytics notice', 'beardo-multisite-analytics-ga4' );
		$message      = isset( $notice['message'] ) ? (string) $notice['message'] : '';
		$steps        = ( isset( $notice['steps'] ) && is_array( $notice['steps'] ) ) ? $notice['steps'] : array();
		$blog_context = $this->get_network_admin_notice_context( $notice );
		?>
		<div class="notice notice-error is-dismissible">
			<p><strong><?php echo esc_html( $title ); ?></strong></p>
			<?php if ( '' !== $blog_context ) : ?>
				<p><?php echo esc_html( $blog_context ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $message ) : ?>
				<p><?php echo esc_html( $message ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $steps ) ) : ?>
				<p><strong><?php echo esc_html__( 'How to fix', 'beardo-multisite-analytics-ga4' ); ?>:</strong></p>
				<ul style="margin-left: 1.2em; list-style: disc;">
					<?php foreach ( $steps as $step ) : ?>
						<li><?php echo esc_html( (string) $step ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Build context string for one network admin notice.
	 *
	 * @since 1.5.2
	 * @param array<string,mixed> $notice Notice payload.
	 * @return string
	 */
	private function get_network_admin_notice_context( $notice ) {
		$blog_context = '';

		if ( isset( $notice['blog_id'] ) && is_numeric( $notice['blog_id'] ) && (int) $notice['blog_id'] > 0 ) {
			$blog_context = sprintf(
				/* translators: %d: blog id */
				__( 'Blog ID: %d', 'beardo-multisite-analytics-ga4' ),
				(int) $notice['blog_id']
			);
		}

		if ( isset( $notice['property'] ) && '' !== (string) $notice['property'] ) {
			$property_context = sprintf(
				/* translators: %s: property id */
				__( 'GA4 Property: %s', 'beardo-multisite-analytics-ga4' ),
				(string) $notice['property']
			);

			return '' !== $blog_context ? ( $blog_context . ' | ' . $property_context ) : $property_context;
		}

		return $blog_context;
	}

	/**
	 * Render settings tab content.
	 *
	 * @since 1.0.0
	 * @param string $client_id       Client ID.
	 * @param string $client_secret   Client secret.
	 * @param int    $cache_duration  Cache duration.
	 * @param string $error_emails    Error emails.
	 * @param bool   $logging_enabled Logging enabled.
	 * @param bool   $is_authenticated Is authenticated.
	 * @param array  $properties      Properties.
	 */
	private function render_settings_tab( $client_id, $client_secret, $cache_duration, $error_emails, $logging_enabled, $is_authenticated, $properties ) {
		$current_property = ! is_multisite() ? get_option( 'beardo_ga4_property_id', '' ) : '';
		$cache_stats      = ! is_multisite() ? $this->cache->get_cache_stats( get_current_blog_id() ) : array();
		$auth_url         = null;
		$auth_url_error   = null;
		$keep_data_on_uninstall = Beardo_GA4_Options::get_global( 'beardo_ga4_keep_data_on_uninstall', true );

		if ( ! $is_authenticated && ! empty( $client_id ) && ! empty( $client_secret ) ) {
			$auth_url = $this->api->get_auth_url();
			if ( is_wp_error( $auth_url ) ) {
				$auth_url_error = $auth_url;
				$auth_url       = null;
			}
		}
		$view_context = array(
			'client_id'        => $client_id,
			'client_secret'    => $client_secret,
			'cache_duration'   => $cache_duration,
			'error_emails'     => $error_emails,
			'logging_enabled'  => $logging_enabled,
			'keep_data_on_uninstall' => (bool) $keep_data_on_uninstall,
			'is_authenticated' => $is_authenticated,
			'properties'       => $properties,
			'current_property' => $current_property,
			'cache_stats'      => $cache_stats,
			'auth_url'         => $auth_url,
			'auth_url_error'   => $auth_url_error,
		);

		$this->render_settings_tab_markup( $view_context );
	}

	/**
	 * Render settings tab HTML markup.
	 *
	 * @since 1.5.2
	 */
	private function render_settings_tab_markup( $view_context ) {
		$client_id        = $view_context['client_id'];
		$client_secret    = $view_context['client_secret'];
		$cache_duration   = $view_context['cache_duration'];
		$error_emails     = $view_context['error_emails'];
		$logging_enabled  = $view_context['logging_enabled'];
		$keep_data_on_uninstall = ! empty( $view_context['keep_data_on_uninstall'] );
		$is_authenticated = $view_context['is_authenticated'];
		$properties       = $view_context['properties'];
		$current_property = $view_context['current_property'];
		$cache_stats      = $view_context['cache_stats'];
		$auth_url         = $view_context['auth_url'];
		$auth_url_error   = $view_context['auth_url_error'];
		?>
		<div class="ga4-settings-container">
			<?php $this->render_settings_connection_status( $is_authenticated ); ?>

			<form method="post" action="">
				<?php wp_nonce_field( 'beardo_ga4_network_settings', 'beardo_ga4_network_settings_nonce' ); ?>

				<table class="form-table">
					<thead class="screen-reader-text">
						<tr><th scope="col"><?php echo esc_html__( 'Setting', 'beardo-multisite-analytics-ga4' ); ?></th><th scope="col"><?php echo esc_html__( 'Value', 'beardo-multisite-analytics-ga4' ); ?></th></tr>
					</thead>
					<tbody>
						<tr>
							<th scope="row">
								<label for="beardo_ga4_client_id">
									<?php echo esc_html__( 'OAuth Client ID', 'beardo-multisite-analytics-ga4' ); ?>
								</label>
							</th>
							<td>
								<input
									type="text"
									id="beardo_ga4_client_id"
									name="beardo_ga4_client_id"
									value="<?php echo esc_attr( $client_id ); ?>"
									class="regular-text"
									<?php echo $is_authenticated ? 'readonly' : ''; ?>
								>
								<p class="description">
									<?php echo esc_html__( 'Enter the Client ID from your Google Cloud Console.', 'beardo-multisite-analytics-ga4' ); ?>
								</p>
							</td>
						</tr>

							<tr>
								<th scope="row">
									<label for="beardo_ga4_client_secret">
										<?php echo esc_html__( 'OAuth Client Secret', 'beardo-multisite-analytics-ga4' ); ?>
									</label>
								</th>
								<td>
									<input
										type="<?php echo $is_authenticated ? 'password' : 'text'; ?>"
										id="beardo_ga4_client_secret"
										name="beardo_ga4_client_secret"
										value="<?php echo esc_attr( $client_secret ); ?>"
										class="regular-text"
										<?php echo $is_authenticated ? 'readonly' : ''; ?>
									>
									<p class="description">
										<?php echo esc_html__( 'Enter the Client Secret from your Google Cloud Console.', 'beardo-multisite-analytics-ga4' ); ?>
									</p>
								</td>
							</tr>

							<?php $this->render_settings_redirect_uri_row_if_needed(); ?>

							<?php $this->render_settings_auth_action_row_if_needed( $is_authenticated, $client_id, $client_secret, $auth_url, $auth_url_error ); ?>

							<tr>
								<th scope="row">
									<label for="beardo_ga4_cache_duration">
										<?php echo esc_html__( 'Cache Duration', 'beardo-multisite-analytics-ga4' ); ?>
									</label>
								</th>
								<td>
									<select id="beardo_ga4_cache_duration" name="beardo_ga4_cache_duration">
										<option value="12" <?php selected( $cache_duration, 12 ); ?>>
											<?php echo esc_html__( '12 hours', 'beardo-multisite-analytics-ga4' ); ?>
										</option>
										<option value="24" <?php selected( $cache_duration, 24 ); ?>>
											<?php echo esc_html__( '24 hours', 'beardo-multisite-analytics-ga4' ); ?>
										</option>
									</select>
									<p class="description">
										<?php echo esc_html__( 'How long to cache analytics data before fetching fresh data.', 'beardo-multisite-analytics-ga4' ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<label for="beardo_ga4_error_emails">
										<?php echo esc_html__( 'Error Notification Emails', 'beardo-multisite-analytics-ga4' ); ?>
									</label>
								</th>
								<td>
									<textarea
										id="beardo_ga4_error_emails"
										name="beardo_ga4_error_emails"
										rows="3"
										class="large-text"
									><?php echo esc_textarea( $error_emails ); ?></textarea>
									<p class="description">
										<?php echo esc_html__( 'Comma-separated email addresses to receive error notifications.', 'beardo-multisite-analytics-ga4' ); ?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<?php echo esc_html__( 'API Logging', 'beardo-multisite-analytics-ga4' ); ?>
								</th>
								<td>
									<label>
										<input
											type="checkbox"
											id="beardo_ga4_enable_logging"
											name="beardo_ga4_enable_logging"
											value="1"
											<?php checked( $logging_enabled, true ); ?>
										>
										<?php echo esc_html__( 'Enable API request logging', 'beardo-multisite-analytics-ga4' ); ?>
									</label>
									<p class="description">
										<?php
										printf(
											/* translators: %s: Log directory path */
											esc_html__( 'Logs will be stored in %s and automatically deleted after 30 days.', 'beardo-multisite-analytics-ga4' ),
											'<code>/wp-content/uploads/ga4-logs/</code>'
										);
										?>
									</p>
								</td>
							</tr>

							<tr>
								<th scope="row">
									<?php echo esc_html__( 'Uninstall Behavior', 'beardo-multisite-analytics-ga4' ); ?>
								</th>
								<td>
									<label>
										<input
											type="checkbox"
											id="beardo_ga4_keep_data_on_uninstall"
											name="beardo_ga4_keep_data_on_uninstall"
											value="1"
											<?php checked( $keep_data_on_uninstall, true ); ?>
										>
										<?php echo esc_html__( 'Keep settings and cached data when plugin is uninstalled', 'beardo-multisite-analytics-ga4' ); ?>
									</label>
									<p class="description">
										<?php echo esc_html__( 'Recommended for troubleshooting: if checked, uninstall will preserve OAuth credentials and plugin settings. Uncheck to remove all GA4 plugin data and logs on uninstall.', 'beardo-multisite-analytics-ga4' ); ?>
									</p>
								</td>
							</tr>
						</tbody>
					</table>

					<?php submit_button(); ?>
			</form>

			<?php $this->render_single_site_dashboard_property_box( $is_authenticated, $properties, $current_property, $cache_stats ); ?>
		</div>
		<?php
	}

	/**
	 * Render settings connection status section.
	 *
	 * @since 1.5.2
	 * @param bool $is_authenticated Is authenticated.
	 */
	private function render_settings_connection_status( $is_authenticated ) {
		?>
		<div class="ga4-status-box">
			<h2><?php echo esc_html__( 'Connection Status', 'beardo-multisite-analytics-ga4' ); ?></h2>
			<div class="ga4-status-indicator">
				<?php if ( $is_authenticated ) : ?>
					<span class="ga4-status-badge ga4-status-connected">
						<span class="dashicons dashicons-yes-alt"></span>
						<?php echo esc_html__( 'Connected', 'beardo-multisite-analytics-ga4' ); ?>
					</span>
					<p><?php echo esc_html__( 'Your site is connected to Google Analytics 4.', 'beardo-multisite-analytics-ga4' ); ?></p>
					<p>
						<button type="button" id="ga4-test-connection" class="button"><?php echo esc_html__( 'Test Connection', 'beardo-multisite-analytics-ga4' ); ?></button>
						<button type="button" id="ga4-disconnect" class="button"><?php echo esc_html__( 'Disconnect', 'beardo-multisite-analytics-ga4' ); ?></button>
					</p>
				<?php else : ?>
					<span class="ga4-status-badge ga4-status-disconnected">
						<span class="dashicons dashicons-warning"></span>
						<?php echo esc_html__( 'Not Connected', 'beardo-multisite-analytics-ga4' ); ?>
					</span>
					<p><?php echo esc_html__( 'Enter your OAuth credentials below and click "Authenticate with Google".', 'beardo-multisite-analytics-ga4' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render redirect URI row for network settings page.
	 *
	 * @since 1.5.2
	 */
	private function render_settings_redirect_uri_row_if_needed() {
		if ( ! $this->is_network_settings_page_request() ) {
			return;
		}
		$redirect_uri = $this->api->get_redirect_uri_for_console();
		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Authorized Redirect URI', 'beardo-multisite-analytics-ga4' ); ?></th>
			<td>
				<input type="text" class="regular-text" readonly value="<?php echo esc_attr( $redirect_uri ); ?>" id="ga4-redirect-uri-settings" />
				<button type="button" class="button" id="ga4-copy-redirect-uri-settings" style="margin-left: 6px;"><?php echo esc_html__( 'Copy', 'beardo-multisite-analytics-ga4' ); ?></button>
				<p class="description"><?php echo esc_html__( 'Add this exact URL as an Authorized redirect URI in your Google Cloud OAuth client.', 'beardo-multisite-analytics-ga4' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render authenticate action row when credentials are present.
	 *
	 * @since 1.5.2
	 */
	private function render_settings_auth_action_row_if_needed( $is_authenticated, $client_id, $client_secret, $auth_url, $auth_url_error ) {
		if ( $is_authenticated || empty( $client_id ) || empty( $client_secret ) ) {
			return;
		}
		?>
		<tr>
			<th scope="row"></th>
			<td>
				<?php if ( $auth_url_error instanceof WP_Error ) : ?>
					<div class="notice notice-error inline" style="margin: 0;"><p><?php echo esc_html( $auth_url_error->get_error_message() ); ?></p></div>
				<?php else : ?>
					<a href="<?php echo esc_url( $auth_url ); ?>" class="button button-primary button-large">
						<span class="dashicons dashicons-google" style="margin-top: 3px;"></span>
						<?php echo esc_html__( 'Authenticate with Google', 'beardo-multisite-analytics-ga4' ); ?>
					</a>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render single-site dashboard property box.
	 *
	 * @since 1.5.2
	 */
	private function render_single_site_dashboard_property_box( $is_authenticated, $properties, $current_property, $cache_stats ) {
		if ( is_multisite() ) {
			return;
		}
		?>
		<div class="ga4-properties-box" style="margin-top: 20px;">
			<h2 style="display:flex; align-items:center; justify-content:space-between; gap: 10px;">
				<span><?php echo esc_html__( 'Dashboard Property', 'beardo-multisite-analytics-ga4' ); ?></span>
				<?php if ( $is_authenticated ) : ?>
					<span style="display:inline-flex; align-items:center; gap: 6px;">
						<?php $this->render_resync_button(); ?>
					</span>
				<?php endif; ?>
			</h2>
			<?php if ( ! $is_authenticated ) : ?>
				<p><?php echo esc_html__( 'Authenticate first to load available properties, then select one for your dashboard.', 'beardo-multisite-analytics-ga4' ); ?></p>
			<?php else : ?>
				<?php $this->render_properties_error_notice(); ?>
				<?php if ( empty( $properties ) ) : ?>
					<?php $this->render_empty_properties_state(); ?>
				<?php else : ?>
					<?php $this->render_single_site_property_form( $properties, $current_property, $cache_stats ); ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the single-site dashboard property selection form.
	 *
	 * @since 1.7.3
	 * @param array  $properties       Cached properties list.
	 * @param string $current_property Currently selected property ID.
	 * @param array  $cache_stats      Cache stats for the current blog.
	 */
	private function render_single_site_property_form( $properties, $current_property, $cache_stats ) {
		$pending_ids = $this->get_property_ids_without_domains( $properties );
		$properties  = $this->filter_properties_for_site( $properties );
		$this->render_domain_lookup_state( $pending_ids );
		if ( empty( $pending_ids ) ) {
			$this->render_domain_match_notices( array( 'known' ), $properties, (string) $current_property, true );
		}
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'beardo_ga4_settings', 'beardo_ga4_settings_nonce' ); ?>
			<table class="form-table">
				<thead class="screen-reader-text">
					<tr><th scope="col"><?php echo esc_html__( 'Setting', 'beardo-multisite-analytics-ga4' ); ?></th><th scope="col"><?php echo esc_html__( 'Value', 'beardo-multisite-analytics-ga4' ); ?></th></tr>
				</thead>
				<tbody>
					<tr>
						<th scope="row"><label for="beardo_ga4_property_id"><?php echo esc_html__( 'Select GA4 Property', 'beardo-multisite-analytics-ga4' ); ?></label></th>
						<td>
							<select id="beardo_ga4_property_id" name="beardo_ga4_property_id" class="regular-text">
								<option value=""><?php echo esc_html__( '-- Select Property --', 'beardo-multisite-analytics-ga4' ); ?></option>
								<?php foreach ( $properties as $property ) : ?>
									<option value="<?php echo esc_attr( $property['id'] ); ?>" <?php selected( $current_property, $property['id'] ); ?>><?php echo esc_html( $property['name'] . ' (' . $property['id'] . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php echo esc_html__( 'This property will be used for the analytics page.', 'beardo-multisite-analytics-ga4' ); ?></p>
						</td>
					</tr>
					<?php if ( ! empty( $current_property ) && ! empty( $cache_stats ) ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Cache Status', 'beardo-multisite-analytics-ga4' ); ?></th>
						<td>
							<p><strong><?php echo esc_html__( 'Last Sync:', 'beardo-multisite-analytics-ga4' ); ?></strong> <?php echo esc_html( $cache_stats['last_sync_formatted'] ); ?></p>
							<p><strong><?php echo esc_html__( 'Cached Items:', 'beardo-multisite-analytics-ga4' ); ?></strong> <?php echo esc_html( $cache_stats['cached_items'] ); ?></p>
							<p><button type="button" id="ga4-clear-cache" class="button"><?php echo esc_html__( 'Clear Cache', 'beardo-multisite-analytics-ga4' ); ?></button></p>
						</td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>
			<?php submit_button( __( 'Save Property', 'beardo-multisite-analytics-ga4' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render the shared property re-sync button.
	 *
	 * Used by the network Properties tab and the single-site Dashboard
	 * Property box; admin-settings.js binds it by ID on both screens.
	 *
	 * @since 1.7.3
	 */
	private function render_resync_button() {
		?>
		<button type="button" id="ga4-resync-properties" class="button button-small">
			<span class="dashicons dashicons-update"></span>
			<?php echo esc_html__( 'Re-sync', 'beardo-multisite-analytics-ga4' ); ?>
		</button>
		<?php
	}

	/**
	 * Render the persisted property sync failure as an inline notice.
	 *
	 * @since 1.7.3
	 * @return bool Whether a notice was rendered.
	 */
	private function render_properties_error_notice() {
		$last_error = Beardo_GA4_Options::get_global( Beardo_GA4_API::PROPERTIES_LAST_ERROR_OPTION, array() );
		$reason     = is_array( $last_error ) && isset( $last_error['reason'] ) ? (string) $last_error['reason'] : '';

		if ( '' === $reason ) {
			return false;
		}

		$google_message = isset( $last_error['message'] ) ? (string) $last_error['message'] : '';
		?>
		<div class="notice notice-error inline">
			<p>
				<?php echo esc_html( $this->get_properties_error_message( $reason, $google_message ) ); ?>
				<?php if ( 'service_disabled' === $reason ) : ?>
					<a href="<?php echo esc_url( self::ADMIN_API_LIBRARY_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php echo esc_html__( 'Open the Google API Library', 'beardo-multisite-analytics-ga4' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
		return true;
	}

	/**
	 * Map a property sync failure reason to an actionable message.
	 *
	 * @since 1.7.3
	 * @param string $reason         Reason slug persisted by the API layer.
	 * @param string $google_message Sanitized message from Google, may be empty.
	 * @return string
	 */
	private function get_properties_error_message( $reason, $google_message ) {
		$messages = array(
			'service_disabled'   => __( 'The last property sync failed: the Google Analytics Admin API is not enabled for the connected Google Cloud project. Enable it, then click "Re-sync".', 'beardo-multisite-analytics-ga4' ),
			'insufficient_scope' => __( 'The last property sync failed: the Google connection is missing the required Analytics permission. Disconnect, then reconnect and approve all requested permissions.', 'beardo-multisite-analytics-ga4' ),
			'rate_limited'       => __( 'The last property sync failed: Google temporarily limited API requests. Wait a few minutes, then click "Re-sync".', 'beardo-multisite-analytics-ga4' ),
			'auth_expired'       => __( 'The last property sync failed: the Google connection is no longer valid. Disconnect, then reconnect.', 'beardo-multisite-analytics-ga4' ),
		);

		if ( isset( $messages[ $reason ] ) ) {
			return $messages[ $reason ];
		}

		/* translators: %s: error detail returned by Google. */
		$fallback = __( 'The last property sync failed: %s — If this keeps happening, enable logging in Settings for full details.', 'beardo-multisite-analytics-ga4' );
		if ( '' === $google_message ) {
			$google_message = __( 'unknown error', 'beardo-multisite-analytics-ga4' );
		}

		return sprintf( $fallback, $google_message );
	}

	/**
	 * Render the empty-state text for the property list when no sync error is stored.
	 *
	 * @since 1.7.3
	 */
	private function render_empty_properties_state() {
		$last_sync = (int) Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties_last_sync', 0 );

		if ( $last_sync > 0 ) {
			echo '<p>' . esc_html__( 'Connected to Google, but no GA4 properties were found for this account. Check the Google account you connected with, then click "Re-sync".', 'beardo-multisite-analytics-ga4' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Properties have not been synced yet. Click "Re-sync" to load them.', 'beardo-multisite-analytics-ga4' ) . '</p>';
	}

	/**
	 * Build rows for the network sites/property table.
	 *
	 * @since 1.3.1
	 * @param array $properties Cached properties list.
	 * @return array<int,array{site_name:string,domain:string,property_id:string,property_label:string,site_name_search:string,domain_search:string}>
	 */
	private function get_network_site_property_rows( $properties, $only_configured = false ) {
		if ( ! is_multisite() ) {
			return array();
		}

		$property_name_by_id = $this->get_property_name_map( $properties );

		$sites = get_sites(
			array(
				'number' => 2000,
			)
		);

		$rows = array();
		foreach ( $sites as $site ) {
			$blog_id = (int) $site->blog_id;
			$site_name = (string) get_blog_option( $blog_id, 'blogname', '' );
			$property_id = (string) get_blog_option( $blog_id, 'beardo_ga4_property_id', '' );
			$domain_path = rtrim( (string) $site->domain . $site->path, '/' );

			if ( $only_configured && '' === $property_id ) {
				continue;
			}

			$property_label = $this->get_site_property_label( $property_id, $property_name_by_id );

			$rows[] = array(
				'blog_id'            => $blog_id,
				'site_name'         => $site_name,
				'domain'            => $domain_path,
				'property_id'        => $property_id,
				'property_label'     => $property_label,
				'property_status'    => $this->get_site_property_status( $blog_id, $property_id ),
				'site_name_search'   => strtolower( $site_name ),
				'domain_search'      => strtolower( $domain_path ),
			);
		}

		return $rows;
	}

	/**
	 * Whether a subsite's saved property actually works for that subsite,
	 * using the same domain check reports use, evaluated as that site (its
	 * home URL and any beardo_ga4_site_hosts mapping).
	 *
	 * A property saved before 1.8.1 can belong to another site: reports are
	 * refused, so the Subsites tab must not show it as connected.
	 *
	 * @since 1.8.1
	 * @param int    $blog_id     Site ID.
	 * @param string $property_id Saved property ID.
	 * @return string '' (none saved), 'connected', 'blocked' (no web stream
	 *                for the site) or 'unchecked' (domains not looked up yet).
	 */
	private function get_site_property_status( $blog_id, $property_id ) {
		$status = '';
		if ( '' !== $property_id ) {
			switch_to_blog( $blog_id );
			if ( Beardo_GA4_Domain_Match::property_matches_site( $property_id ) ) {
				$status = 'connected';
			} elseif ( Beardo_GA4_Domain_Match::has_fetched_domains( $property_id ) ) {
				$status = 'blocked';
			} else {
				$status = 'unchecked';
			}
			restore_current_blog();
		}

		return $status;
	}

	/**
	 * Build a property ID to property name map.
	 *
	 * @since 1.3.2
	 * @param array $properties Cached properties list.
	 * @return array<string,string>
	 */
	private function get_property_name_map( $properties ) {
		$property_name_by_id = array();

		if ( ! is_array( $properties ) ) {
			return $property_name_by_id;
		}

		foreach ( $properties as $property ) {
			if ( is_array( $property ) && isset( $property['id'], $property['name'] ) ) {
				$property_name_by_id[ (string) $property['id'] ] = (string) $property['name'];
			}
		}

		return $property_name_by_id;
	}

	/**
	 * Format the property label for a site row.
	 *
	 * @since 1.3.2
	 * @param string               $property_id Property ID.
	 * @param array<string,string> $property_name_by_id Property names keyed by ID.
	 * @return string
	 */
	private function get_site_property_label( $property_id, $property_name_by_id ) {
		if ( '' === $property_id ) {
			return __( 'Not set', 'beardo-multisite-analytics-ga4' );
		}

		if ( isset( $property_name_by_id[ $property_id ] ) ) {
			return $property_name_by_id[ $property_id ] . ' (' . $property_id . ')';
		}

		return $property_id;
	}

	/**
	 * Enqueue the admin settings page script with localized data.
	 *
	 * Replaces the previously inline settings-page scripts. The script is
	 * registered through the standard enqueue API and all dynamic values are
	 * passed via wp_localize_script as the `beardoGa4AdminSettings` object.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	private function enqueue_admin_settings_assets() {
		wp_enqueue_script(
			'beardo-ga4-admin-settings',
			BEARDO_GA4_ASSETS_URL . 'js/admin-settings.js',
			array( 'jquery' ),
			BEARDO_GA4_VERSION,
			true
		);

		$disconnect_confirm = is_multisite()
			? __( 'Are you sure you want to disconnect? This will affect all subsites.', 'beardo-multisite-analytics-ga4' )
			: __( 'Are you sure you want to disconnect?', 'beardo-multisite-analytics-ga4' );

		wp_localize_script(
			'beardo-ga4-admin-settings',
			'beardoGa4AdminSettings',
			array(
				'isAuthenticated' => $this->api->is_authenticated(),
				'nonces'          => array(
					'testConnection'       => wp_create_nonce( 'beardo_ga4_test_connection' ),
					'disconnect'           => wp_create_nonce( 'beardo_ga4_disconnect' ),
					'resyncProperties'     => wp_create_nonce( 'beardo_ga4_resync_properties' ),
					'fetchPropertyDomains' => wp_create_nonce( 'beardo_ga4_fetch_property_domains_batch' ),
					'clearCache'           => wp_create_nonce( 'beardo_ga4_clear_cache' ),
				),
				'i18n'            => array(
					'copiedToClipboard'   => __( 'Redirect URI copied to clipboard.', 'beardo-multisite-analytics-ga4' ),
					'copyRedirectUri'     => __( 'Copy Redirect URI:', 'beardo-multisite-analytics-ga4' ),
					'testing'             => __( 'Testing...', 'beardo-multisite-analytics-ga4' ),
					'testConnection'      => __( 'Test Connection', 'beardo-multisite-analytics-ga4' ),
					'connectionSuccess'   => __( 'Connection successful!', 'beardo-multisite-analytics-ga4' ),
					'connectionFailed'    => __( 'Connection failed: ', 'beardo-multisite-analytics-ga4' ),
					'disconnectConfirm'   => $disconnect_confirm,
					'clearing'            => __( 'Clearing...', 'beardo-multisite-analytics-ga4' ),
					'clearCache'          => __( 'Clear Cache', 'beardo-multisite-analytics-ga4' ),
					'cacheCleared'        => __( 'Cache cleared successfully!', 'beardo-multisite-analytics-ga4' ),
					'clearCacheFailed'    => __( 'Failed to clear cache.', 'beardo-multisite-analytics-ga4' ),
					'domainsLookupFailed' => __( 'Some GA4 properties could not be checked against this site\'s domain, so they are not listed. Click Re-sync to try again.', 'beardo-multisite-analytics-ga4' ),
					/* translators: 1: properties looked up so far, 2: properties to look up on this page. */
					'domainsProgress'     => __( 'Looking up web stream domains: %1$s of %2$s…', 'beardo-multisite-analytics-ga4' ),
					'domainsDone'         => __( 'Done. Web stream domains are up to date for all properties.', 'beardo-multisite-analytics-ga4' ),
					/* translators: %s: number of properties whose domains could not be looked up. */
					'domainsDoneErrors'   => __( 'Finished, but %s properties could not be checked. Hover over "Error" in the Domain column for the reason, or click Re-sync to try again.', 'beardo-multisite-analytics-ga4' ),
				),
			)
		);
	}

	/**
	 * Render instructions tab content.
	 *
	 * @since 1.0.0
	 */
	private function render_instructions_tab() {
		$settings_link = is_multisite()
			? add_query_arg( array( 'page' => 'beardo-ga4-network-settings', 'tab' => 'settings' ), network_admin_url( 'settings.php' ) )
			: add_query_arg( array( 'page' => 'beardo-ga4-settings', 'tab' => 'settings' ), admin_url( 'options-general.php' ) );
		?>
		<div class="ga4-instructions-container" style="max-width: 1200px;">
			<h2><?php echo esc_html__( 'Setup Instructions', 'beardo-multisite-analytics-ga4' ); ?></h2>
			
			<div class="card">
				<h3><?php echo esc_html__( '🚀 Quick Start Guide', 'beardo-multisite-analytics-ga4' ); ?></h3>
				<ol style="line-height: 2;">
					<li><strong><?php echo esc_html__( 'Create Google Cloud Project', 'beardo-multisite-analytics-ga4' ); ?></strong>
						<ul>
							<li><?php echo esc_html__( 'Go to', 'beardo-multisite-analytics-ga4' ); ?> <a href="https://console.cloud.google.com/" target="_blank">Google Cloud Console</a></li>
							<li><?php echo esc_html__( 'Create a new project or select an existing one', 'beardo-multisite-analytics-ga4' ); ?></li>
						</ul>
					</li>
					<li><strong><?php echo esc_html__( 'Enable Required Google APIs', 'beardo-multisite-analytics-ga4' ); ?></strong>
						<ul>
							<li><?php echo esc_html__( 'Go to', 'beardo-multisite-analytics-ga4' ); ?> <a href="https://console.cloud.google.com/apis/library" target="_blank">API Library</a></li>
							<li><?php echo esc_html__( 'Search for "Google Analytics Data API" and click ENABLE', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Search for "Google Analytics Admin API" and click ENABLE', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><em><?php echo esc_html__( 'Both APIs are required: Data API for analytics data, Admin API for property listing', 'beardo-multisite-analytics-ga4' ); ?></em></li>
						</ul>
					</li>
					<li><strong><?php echo esc_html__( 'Configure Google Auth Platform (formerly "OAuth consent screen")', 'beardo-multisite-analytics-ga4' ); ?></strong>
						<?php $this->render_instructions_auth_platform_step(); ?>
					</li>
					<li><strong><?php echo esc_html__( 'Create an OAuth Client', 'beardo-multisite-analytics-ga4' ); ?></strong>
						<ul>
							<li><?php echo esc_html__( 'Go to', 'beardo-multisite-analytics-ga4' ); ?> <a href="https://console.cloud.google.com/auth/clients" target="_blank">Google Auth Platform → Clients</a></li>
							<li><?php echo esc_html__( 'Click "Create client"', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Application type: Web application', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Name: Beardo Multisite Analytics for GA4', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Add Authorized redirect URI:', 'beardo-multisite-analytics-ga4' ); ?>
								<?php $redirect_uri = $this->api->get_redirect_uri_for_console(); ?>
								<div id="ga4-redirect-uri" class="ga4-redirect-uri-box">
									<?php echo esc_html( $redirect_uri ); ?>
								</div>
								<p class="ga4-redirect-uri-actions">
									<button type="button" class="button button-small" id="ga4-copy-redirect-uri"><?php echo esc_html__( 'Copy Redirect URI', 'beardo-multisite-analytics-ga4' ); ?></button>
								</p>
								<p class="ga4-redirect-uri-note">
									<strong><?php echo esc_html__( 'Important:', 'beardo-multisite-analytics-ga4' ); ?></strong>
									<?php echo esc_html__( 'Must match exactly (including http/https). Uses WordPress standard admin-post.php routing.', 'beardo-multisite-analytics-ga4' ); ?>
								</p>
							</li>
							<li><?php echo esc_html__( 'Click "Create"', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><strong><?php echo esc_html__( 'Copy the Client ID and Client Secret immediately — Google shows the secret only once, at creation time. If you miss it, add a new secret to the client.', 'beardo-multisite-analytics-ga4' ); ?></strong></li>
						</ul>
					</li>
					<li><strong><?php echo esc_html__( 'Configure Plugin', 'beardo-multisite-analytics-ga4' ); ?></strong>
						<ul>
							<li><?php echo esc_html__( 'Go to', 'beardo-multisite-analytics-ga4' ); ?> <a href="<?php echo esc_url( $settings_link ); ?>"><?php echo esc_html__( 'Settings tab', 'beardo-multisite-analytics-ga4' ); ?></a></li>
							<li><?php echo esc_html__( 'Paste Client ID and Client Secret', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Save Changes', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Click "Authenticate with Google"', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Authorize the application', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><em><?php echo esc_html__( 'If Google shows "Google hasn\'t verified this app", click "Advanced", then the "Go to … (unsafe)" link. This is expected for your own app that has not been through Google\'s verification.', 'beardo-multisite-analytics-ga4' ); ?></em></li>
						</ul>
					</li>
					<li><strong><?php echo esc_html__( 'Configure Subsites', 'beardo-multisite-analytics-ga4' ); ?></strong>
						<ul>
							<li><?php echo esc_html__( 'Go to each subsite → Settings → GA4 Analytics', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Select the appropriate GA4 property', 'beardo-multisite-analytics-ga4' ); ?></li>
							<li><?php echo esc_html__( 'Save Changes', 'beardo-multisite-analytics-ga4' ); ?></li>
						</ul>
					</li>
				</ol>
			</div>

			<div class="card" style="margin-top: 20px;">
				<h3><?php echo esc_html__( '🔍 Troubleshooting Common Issues', 'beardo-multisite-analytics-ga4' ); ?></h3>
				<table class="widefat striped">
					<thead>
						<tr>
							<th style="width: 30%;"><?php echo esc_html__( 'Issue', 'beardo-multisite-analytics-ga4' ); ?></th>
							<th><?php echo esc_html__( 'Solution', 'beardo-multisite-analytics-ga4' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td><strong><?php echo esc_html__( 'Access blocked: This app\'s request is invalid', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td>
								<?php echo esc_html__( 'The redirect URI in Google Cloud Console doesn\'t match. Make sure you copied the exact URI above (including http/https, with/without www).', 'beardo-multisite-analytics-ga4' ); ?>
							</td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'Access blocked: app has not completed the Google verification process', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td>
								<?php echo esc_html__( 'Your app is still in "Testing" mode and the Google account you signed in with is not a test user. Go to Google Auth Platform → Audience and click "Publish app" (recommended), then authenticate again. Adding the account under "Test users" also works, but only for 7 days at a time.', 'beardo-multisite-analytics-ga4' ); ?>
							</td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'Google asks for an app domain or privacy policy before publishing', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td>
								<?php echo esc_html__( 'Go to Google Auth Platform → Branding. Fill in "Application home page" and "Application privacy policy link", add your site\'s domain under "Authorized domains", and click Save. Then publish the app from the Audience page.', 'beardo-multisite-analytics-ga4' ); ?>
							</td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'Google hasn\'t verified this app', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td>
								<?php echo esc_html__( 'Expected for a published app that has not been through Google\'s verification. Click "Advanced", then the "Go to … (unsafe)" link to continue. Verification is only needed if more than 100 users outside your organization will sign in with this app.', 'beardo-multisite-analytics-ga4' ); ?>
							</td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'Authentication stops working after ~7 days', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td>
								<?php echo esc_html__( 'External apps in "Testing" mode get refresh tokens that expire after 7 days. Go to Google Auth Platform → Audience and click "Publish app" for a long-lived connection, then re-authenticate.', 'beardo-multisite-analytics-ga4' ); ?>
							</td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'Widget not showing', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td>
								<ul style="margin: 0;">
									<li><?php echo esc_html__( 'Verify network is authenticated', 'beardo-multisite-analytics-ga4' ); ?></li>
									<li><?php echo esc_html__( 'Check that subsite has selected a property', 'beardo-multisite-analytics-ga4' ); ?></li>
									<li><?php echo esc_html__( 'Ensure user is logged in', 'beardo-multisite-analytics-ga4' ); ?></li>
								</ul>
							</td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'No data available', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td><?php echo esc_html__( 'Check if the property has data in Google Analytics 4. Try a different date range. Clear cache in subsite settings.', 'beardo-multisite-analytics-ga4' ); ?></td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'API errors', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td><?php echo esc_html__( 'Enable API logging in Settings tab. Check log files in /wp-content/uploads/ga4-logs/', 'beardo-multisite-analytics-ga4' ); ?></td>
						</tr>
						<tr>
							<td><strong><?php echo esc_html__( 'Stale data', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
							<td><?php echo esc_html__( 'Go to subsite Settings → GA4 Analytics → Click "Clear Cache"', 'beardo-multisite-analytics-ga4' ); ?></td>
						</tr>
					</tbody>
				</table>
			</div>

			<div class="card" style="margin-top: 20px;">
				<h3><?php echo esc_html__( '⚙️ Quick Settings Reference', 'beardo-multisite-analytics-ga4' ); ?></h3>
				<table class="form-table">
					<thead class="screen-reader-text">
						<tr><th scope="col"><?php echo esc_html__( 'Setting', 'beardo-multisite-analytics-ga4' ); ?></th><th scope="col"><?php echo esc_html__( 'Description', 'beardo-multisite-analytics-ga4' ); ?></th></tr>
					</thead>
					<tbody>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Cache Duration', 'beardo-multisite-analytics-ga4' ); ?></th>
							<td><?php echo esc_html__( 'How long analytics data is cached. 12 hours recommended for most sites, 24 hours for large networks.', 'beardo-multisite-analytics-ga4' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Error Notification Emails', 'beardo-multisite-analytics-ga4' ); ?></th>
							<td><?php echo esc_html__( 'Comma-separated email addresses to receive error notifications. Sends HTML emails with site logo.', 'beardo-multisite-analytics-ga4' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'API Logging', 'beardo-multisite-analytics-ga4' ); ?></th>
							<td><?php echo esc_html__( 'Enable to log all API requests. Logs stored in /wp-content/uploads/ga4-logs/ and auto-deleted after 30 days.', 'beardo-multisite-analytics-ga4' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Analytics Visibility', 'beardo-multisite-analytics-ga4' ); ?></th>
							<td><?php echo esc_html__( 'Analytics page visible to all logged-in users. Only admins see error notices.', 'beardo-multisite-analytics-ga4' ); ?></td>
						</tr>
					</tbody>
				</table>
			</div>

			<div class="card" style="margin-top: 20px;">
				<h3><?php echo esc_html__( '📊 API Usage & Quotas', 'beardo-multisite-analytics-ga4' ); ?></h3>
				<p><?php echo esc_html__( 'Google Analytics Data API has the following quotas (standard tier):', 'beardo-multisite-analytics-ga4' ); ?></p>
				<ul>
					<li><?php echo esc_html__( 'Requests per day: 50,000', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'Requests per 100 seconds: 2,000', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'Concurrent requests: 10', 'beardo-multisite-analytics-ga4' ); ?></li>
				</ul>
				<p><strong><?php echo esc_html__( 'Plugin Usage:', 'beardo-multisite-analytics-ga4' ); ?></strong></p>
				<ul>
					<li><?php echo esc_html__( '~4 API calls per cache refresh (per subsite)', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'With 12-hour cache: ~8 calls/day per subsite', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'Example: 50 subsites = ~400 calls/day (well within limits)', 'beardo-multisite-analytics-ga4' ); ?></li>
				</ul>
			</div>

			<div class="card" style="margin-top: 20px;">
				<h3><?php echo esc_html__( '🔗 Helpful Links', 'beardo-multisite-analytics-ga4' ); ?></h3>
				<ul>
					<li><a href="https://console.cloud.google.com/" target="_blank"><?php echo esc_html__( 'Google Cloud Console', 'beardo-multisite-analytics-ga4' ); ?></a></li>
					<li><a href="https://analytics.google.com/" target="_blank"><?php echo esc_html__( 'Google Analytics 4', 'beardo-multisite-analytics-ga4' ); ?></a></li>
					<li><a href="https://developers.google.com/analytics/devguides/reporting/data/v1" target="_blank"><?php echo esc_html__( 'GA4 Data API Documentation', 'beardo-multisite-analytics-ga4' ); ?></a></li>
					<li><a href="https://console.cloud.google.com/apis/library" target="_blank"><?php echo esc_html__( 'Enable APIs', 'beardo-multisite-analytics-ga4' ); ?></a></li>
					<li><a href="https://console.cloud.google.com/auth/overview" target="_blank"><?php echo esc_html__( 'Google Auth Platform', 'beardo-multisite-analytics-ga4' ); ?></a></li>
					<li><a href="https://console.cloud.google.com/auth/clients" target="_blank"><?php echo esc_html__( 'Manage OAuth Clients', 'beardo-multisite-analytics-ga4' ); ?></a></li>
				</ul>
			</div>

			<div class="card" style="margin-top: 20px;">
				<h3><?php echo esc_html__( '💡 Best Practices', 'beardo-multisite-analytics-ga4' ); ?></h3>
				<ol>
					<li><?php echo esc_html__( 'Use 24-hour cache for large networks (reduces API usage)', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'Enable logging during initial setup, disable once stable', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'Add multiple admin emails for error notifications', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'Test connection after authentication to verify setup', 'beardo-multisite-analytics-ga4' ); ?></li>
					<li><?php echo esc_html__( 'Use one Google Cloud project for all environments (dev/staging/prod)', 'beardo-multisite-analytics-ga4' ); ?></li>
				</ol>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the sub-steps of the "Configure Google Auth Platform" step of the
	 * Instructions tab.
	 *
	 * External apps must fill in Branding (app domain, privacy policy,
	 * authorized domain) and be published: Testing mode blocks everyone who
	 * is not a test user and expires refresh tokens after 7 days.
	 *
	 * @since 1.8.2
	 */
	private function render_instructions_auth_platform_step() {
		$site_domain = (string) wp_parse_url( $this->api->get_redirect_uri_for_console(), PHP_URL_HOST );
		$site_domain = preg_replace( '/^www\./i', '', $site_domain );
		?>
		<ul>
			<li><?php echo esc_html__( 'Go to', 'beardo-multisite-analytics-ga4' ); ?> <a href="https://console.cloud.google.com/auth/overview" target="_blank">Google Auth Platform</a></li>
			<li><?php echo esc_html__( 'If this is a new project, click "Get started" and complete the wizard: App information (app name and support email), Audience, Contact information', 'beardo-multisite-analytics-ga4' ); ?></li>
			<li><?php echo esc_html__( 'For Audience, choose "Internal" (Google Workspace organizations only; no publishing needed) or "External"', 'beardo-multisite-analytics-ga4' ); ?></li>
			<li><?php echo esc_html__( 'Open Branding. Under "App domain", enter your site\'s URL as the "Application home page" and your privacy policy page as the "Application privacy policy link".', 'beardo-multisite-analytics-ga4' ); ?></li>
			<li>
				<?php
				printf(
					/* translators: %s: the site's domain, e.g. example.com */
					esc_html__( 'Under "Authorized domains", click "Add domain" and enter %s (no https:// or path; for a subdomain, enter the main domain). Click Save.', 'beardo-multisite-analytics-ga4' ),
					'<code>' . esc_html( $site_domain ) . '</code>'
				);
				?>
			</li>
			<li><strong><?php echo esc_html__( 'External apps: open Audience, click "Publish app" and confirm.', 'beardo-multisite-analytics-ga4' ); ?></strong>
				<?php echo esc_html__( 'An app left in "Testing" mode blocks every Google account that is not listed under "Test users", and its sign-ins expire after 7 days, so the plugin would need re-authenticating every week.', 'beardo-multisite-analytics-ga4' ); ?></li>
			<li><em><?php echo esc_html__( 'Publishing does not require Google\'s verification for this plugin. Verification is only needed if more than 100 users outside your organization will sign in with this app.', 'beardo-multisite-analytics-ga4' ); ?></em></li>
		</ul>
		<?php
	}

	/**
	 * Sanitize a CSV cell to mitigate CSV injection and control characters.
	 *
	 * @since 1.3.1
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private function sanitize_csv_cell( $value ) {
		$cell = (string) $value;
		$cell = str_replace( "\0", '', $cell );
		$cell = str_replace( array( "\r", "\n" ), ' ', $cell );

		$trimmed = ltrim( $cell );
		if ( '' !== $trimmed ) {
			$first = $trimmed[0];
			if ( in_array( $first, array( '=', '+', '-', '@' ), true ) ) {
				$cell = "'" . $cell;
			}
		}

		return $cell;
	}

	/**
	 * Handle CSV export for cached GA4 properties.
	 *
	 * @since 1.3.1
	 */
	public function handle_export_properties_csv() {
		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			wp_die(
				esc_html__( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ),
				esc_html__( 'Forbidden', 'beardo-multisite-analytics-ga4' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( 'beardo_ga4_export_properties_csv' );

		$properties = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );
		if ( ! is_array( $properties ) ) {
			$properties = array();
		}

		$search  = $this->get_post_text( 's' );
		$orderby = sanitize_key( $this->get_post_text( 'orderby', 'name' ) );
		$order   = $this->get_post_order_direction( 'ASC' );

		$property_domains = is_multisite() ? Beardo_GA4_Options::get_global( 'beardo_ga4_property_web_domains', array() ) : array();
		if ( ! is_array( $property_domains ) ) {
			$property_domains = array();
		}

		$rows = $this->get_properties_export_rows( $properties, $property_domains );
		$rows = $this->filter_properties_export_rows( $rows, $search );
		$rows = $this->sort_properties_export_rows( $rows, $orderby, $order );

		$filename = sanitize_file_name( 'beardo-ga4-properties-' . gmdate( 'Y-m-d-His' ) . '.csv' );
		$output = $this->start_csv_response( $filename, array( 'Account', 'Property Name', 'Domain', 'Property ID' ) );

		foreach ( $rows as $row ) {
			$account_name = $this->sanitize_csv_cell( $row['account_name'] );
			$name         = $this->sanitize_csv_cell( $row['name'] );
			$id_raw       = (string) $row['id'];
			$id           = $this->sanitize_csv_cell( $id_raw );
			$domain_cell  = $this->sanitize_csv_cell( (string) $row['domain'] );
			fputcsv( $output, array( $account_name, $name, $domain_cell, $id ) );
		}

		$this->finish_csv_response( $output );
	}

	/**
	 * Handle CSV export for subsites and their selected GA4 property.
	 *
	 * @since 1.3.1
	 */
	public function handle_export_sites_csv() {
		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			wp_die(
				esc_html__( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ),
				esc_html__( 'Forbidden', 'beardo-multisite-analytics-ga4' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( 'beardo_ga4_export_sites_csv' );

		$properties = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );
		$rows       = $this->get_network_site_property_rows( $properties, true );

		// Apply search filter (same as list table).
		$search = $this->get_post_text( 's' );
		$rows   = $this->filter_sites_export_rows( $rows, $search );

		// Apply sorting (same as list table).
		$orderby = sanitize_key( $this->get_post_text( 'orderby', 'site_name' ) );
		$order   = $this->get_post_order_direction( 'ASC' );
		$rows    = $this->sort_sites_export_rows( $rows, $orderby, $order );

		$filename = sanitize_file_name( 'beardo-ga4-sites-' . gmdate( 'Y-m-d-His' ) . '.csv' );
		// A saved property can be blocked by the domain match; say so, so the
		// export doesn't imply every listed site is connected.
		$status_labels = array(
			'connected' => 'Connected',
			'blocked'   => 'Not connected (no web stream for this domain)',
			'unchecked' => 'Not checked yet',
		);

		$output = $this->start_csv_response( $filename, array( 'Site Name', 'Domain', 'GA4 Property ID', 'Status' ) );
		foreach ( $rows as $row ) {
			fputcsv(
				$output,
				array(
					$this->sanitize_csv_cell( $row['site_name'] ),
					$this->sanitize_csv_cell( $row['domain'] ),
					$this->sanitize_csv_cell( $row['property_id'] ),
					isset( $status_labels[ $row['property_status'] ] ) ? $status_labels[ $row['property_status'] ] : '',
				)
			);
		}

		$this->finish_csv_response( $output );
	}

	/**
	 * AJAX: Fetch GA4 property web domains in batches and persist them.
	 *
	 * @since 1.3.1
	 */
	public function ajax_fetch_property_domains_batch() {
		check_ajax_referer( 'beardo_ga4_fetch_property_domains_batch', 'nonce' );

		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		// Single-site installs fetch domains too: the domain match applies there.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified at the start of this AJAX handler.
		$offset  = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified at the start of this AJAX handler.
		$limit   = isset( $_POST['limit'] ) ? (int) $_POST['limit'] : 10;
		$offset  = max( 0, $offset );
		$limit   = min( 25, max( 1, $limit ) );
		$all_ids = $this->get_property_ids_for_domains_batch_request();

		$existing = Beardo_GA4_Options::get_global( 'beardo_ga4_property_web_domains', array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		// Page over the full ID list, not the missing IDs: the missing list
		// shrinks after every batch, so an offset into it skips properties.
		$slice = array_slice( $all_ids, $offset, $limit );
		$batch = $this->get_missing_property_domain_ids( $slice, $existing );

		$fetch_result = $this->fetch_property_domain_batch( $batch, $existing );
		$existing     = $fetch_result['existing'];
		$updated      = $fetch_result['updated'];
		$errors       = $fetch_result['errors'];

		Beardo_GA4_Options::update_global( 'beardo_ga4_property_web_domains', $existing );

		$next_offset = $offset + count( $slice );
		$done        = $next_offset >= count( $all_ids );

		wp_send_json_success(
			array(
				'domains_by_property' => $updated,
				'errors_by_property'  => $errors,
				'next_offset'         => $next_offset,
				'done'                => $done,
			)
		);
	}

	/**
	 * Get property IDs for domain fetch request.
	 *
	 * @since 1.5.2
	 * @return array<int,string>
	 */
	private function get_property_ids_for_domains_batch_request() {
		$known_ids = $this->get_cached_network_property_ids();
		$all_ids   = $known_ids;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified in ajax_fetch_property_domains_batch() before this helper is called.
		if ( isset( $_POST['property_ids'] ) && is_array( $_POST['property_ids'] ) ) {
			$all_ids = array();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified in caller; value is unslashed then validated per item below.
			$property_ids = wp_unslash( $_POST['property_ids'] );
			foreach ( $property_ids as $pid ) {
				$submitted_id = '';
				if ( is_scalar( $pid ) ) {
					$submitted_id = trim( (string) $pid );
				}

				if ( '' !== $submitted_id && preg_match( '/^\d+$/', $submitted_id ) && in_array( $submitted_id, $known_ids, true ) ) {
					$all_ids[] = $submitted_id;
				}
			}
		}

		return array_values( array_unique( $all_ids ) );
	}

	/**
	 * Get known property IDs from the cached network property list.
	 *
	 * @since 1.5.2
	 * @return array<int,string>
	 */
	private function get_cached_network_property_ids() {
		$known_ids  = array();
		$properties = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );

		if ( is_array( $properties ) ) {
			foreach ( $properties as $property ) {
				$property_id = $this->get_known_property_id_from_property( $property );

				if ( '' !== $property_id ) {
					$known_ids[] = $property_id;
				}
			}
		}

		return array_values( array_unique( $known_ids ) );
	}

	/**
	 * Number of properties whose web streams have never been looked up.
	 *
	 * @since 1.8.1
	 * @param mixed               $properties Cached properties.
	 * @param array<string,mixed> $domains    Domains by property ID.
	 * @return int
	 */
	private function count_properties_without_domains( $properties, $domains ) {
		$ids = array();
		foreach ( is_array( $properties ) ? $properties : array() as $property ) {
			$ids[] = $this->get_known_property_id_from_property( $property );
		}

		return count( $this->get_missing_property_domain_ids( array_filter( $ids ), is_array( $domains ) ? $domains : array() ) );
	}

	/**
	 * Get IDs without cached domains.
	 *
	 * @since 1.5.2
	 * @param array<int,string> $all_ids All IDs.
	 * @param array<string,mixed> $existing Existing domains by property ID.
	 * @return array<int,string>
	 */
	private function get_missing_property_domain_ids( $all_ids, $existing ) {
		$missing_ids = array();

		foreach ( $all_ids as $id ) {
			if ( ! array_key_exists( $id, $existing ) ) {
				$missing_ids[] = $id;
			}
		}

		return $missing_ids;
	}

	/**
	 * Fetch domains for one batch.
	 *
	 * @since 1.5.2
	 * @param array<int,string> $batch Property ID batch.
	 * @param array<string,mixed> $existing Existing domain map.
	 * @return array{existing:array<string,mixed>,updated:array<string,array<int,string>>,errors:array<string,string>}
	 */
	private function fetch_property_domain_batch( $batch, $existing ) {
		$updated = array();
		$errors  = array();

		foreach ( $batch as $property_id ) {
			$result = $this->api->fetch_property_web_domains( $property_id );
			if ( is_wp_error( $result ) ) {
				$errors[ $property_id ] = $result->get_error_message();
				continue;
			}

			$existing[ $property_id ] = array_values( array_map( 'strval', $result ) );
			$updated[ $property_id ]  = $existing[ $property_id ];
		}

		return array(
			'existing' => $existing,
			'updated'  => $updated,
			'errors'   => $errors,
		);
	}

	/**
	 * Render subsite settings page.
	 *
	 * @since 1.0.0
	 */
	public function render_subsite_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'beardo-multisite-analytics-ga4' ) );
		}

		// On single-site installs, reuse this page for global settings (OAuth + instructions).
		if ( ! is_multisite() ) {
			$this->render_single_site_settings_page();
			return;
		}

		$this->render_multisite_subsite_settings_page();
	}

	/**
	 * Render settings page for single-site installs.
	 *
	 * @since 1.5.2
	 */
	private function render_single_site_settings_page() {
		$property_saved       = false;
		$properties_for_save  = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );
		$property_saved       = $this->save_single_site_property_selection( $properties_for_save );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector.
		$active_tab           = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$client_id_stored     = (string) Beardo_GA4_Options::get_global( 'beardo_ga4_network_client_id', '' );
		$client_secret_stored = (string) Beardo_GA4_Options::get_global( 'beardo_ga4_network_client_secret', '' );
		$client_id            = Beardo_GA4_Crypto::decrypt( $client_id_stored, 'beardo_ga4_network_client_id', true );
		$client_secret        = Beardo_GA4_Crypto::decrypt( $client_secret_stored, 'beardo_ga4_network_client_secret', true );
		$cache_duration       = Beardo_GA4_Options::get_global( 'beardo_ga4_cache_duration', 12 );
		$error_emails         = Beardo_GA4_Options::get_global( 'beardo_ga4_network_error_emails', '' );
		$logging_enabled      = Beardo_GA4_Options::get_global( 'beardo_ga4_enable_logging', false );
		$is_authenticated     = $this->api->is_authenticated();
		$properties           = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );

		wp_enqueue_style( 'beardo-ga4-admin', BEARDO_GA4_ASSETS_URL . self::ADMIN_CSS_PATH, array(), BEARDO_GA4_VERSION );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ); ?></h1>
			<h2 class="nav-tab-wrapper">
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'beardo-ga4-settings', 'tab' => 'settings' ), admin_url( 'options-general.php' ) ) ); ?>" class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>"><?php echo esc_html__( 'Settings', 'beardo-multisite-analytics-ga4' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'beardo-ga4-settings', 'tab' => 'instructions' ), admin_url( 'options-general.php' ) ) ); ?>" class="nav-tab <?php echo $active_tab === 'instructions' ? 'nav-tab-active' : ''; ?>"><?php echo esc_html__( 'Instructions', 'beardo-multisite-analytics-ga4' ); ?></a>
			</h2>

			<?php $this->render_single_site_settings_notices( $property_saved ); ?>
			<?php $this->render_settings_error_notice_if_present(); ?>

			<?php if ( 'instructions' === $active_tab ) : ?>
				<?php $this->render_instructions_tab(); ?>
			<?php else : ?>
				<?php $this->render_settings_tab( $client_id, $client_secret, $cache_duration, $error_emails, $logging_enabled, $is_authenticated, $properties ); ?>
			<?php endif; ?>

			<?php $this->enqueue_admin_settings_assets(); ?>
		</div>
		<?php
	}

	/**
	 * Save single-site property selection if submitted.
	 *
	 * @since 1.5.2
	 * @param array<int,array<string,mixed>> $properties_for_save Available properties.
	 * @return bool
	 */
	private function save_single_site_property_selection( $properties_for_save ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check before nonce verification.
		if ( ! isset( $_POST['beardo_ga4_settings_nonce'], $_POST['beardo_ga4_property_id'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This line performs nonce verification.
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['beardo_ga4_settings_nonce'] ) ), 'beardo_ga4_settings' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce has been verified; value is validated against the approved property list below.
		$selection = $this->validate_property_selection( wp_unslash( $_POST['beardo_ga4_property_id'] ), $properties_for_save );
		$saved     = false;

		if ( $selection['valid'] ) {
			$this->save_valid_property_selection( $selection['id'], $selection['name'] );
			$saved = true;
		}

		return $saved;
	}

	/**
	 * Render single-site settings notices.
	 *
	 * @since 1.5.2
	 * @param bool $property_saved Whether property save succeeded.
	 */
	private function render_single_site_settings_notices( $property_saved ) {
		if ( $property_saved ) {
			?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Property saved successfully!', 'beardo-multisite-analytics-ga4' ); ?></p></div>
			<?php
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice state parameter.
		if ( ! isset( $_GET['updated'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice state parameter.
		$updated = sanitize_text_field( wp_unslash( $_GET['updated'] ) );
		if ( 'authenticated' === $updated ) {
			?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Successfully authenticated with Google Analytics!', 'beardo-multisite-analytics-ga4' ); ?></p></div>
			<?php
			return;
		}

		if ( 'true' === $updated ) {
			?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Settings saved successfully!', 'beardo-multisite-analytics-ga4' ); ?></p></div>
			<?php
		}
	}

	/**
	 * Render subsite property settings page for multisite sites.
	 *
	 * @since 1.5.2
	 */
	private function render_multisite_subsite_settings_page() {

		// Check if network is authenticated.
		$is_authenticated = $this->api->is_authenticated();
		$all_properties   = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );
		$property_saved   = $this->save_subsite_property_selection( $all_properties );
		$properties       = $this->filter_properties_for_site( $all_properties );
		$current_property = get_option( 'beardo_ga4_property_id', '' );
		$cache_stats      = $this->cache->get_cache_stats( get_current_blog_id() );

		if ( $property_saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Property saved successfully!', 'beardo-multisite-analytics-ga4' ) . '</p></div>';
		}
		$this->render_domain_match_notices( $all_properties, $properties, (string) $current_property );

		// Enqueue admin styles and the settings page script.
		wp_enqueue_style( 'beardo-ga4-admin', BEARDO_GA4_ASSETS_URL . self::ADMIN_CSS_PATH, array(), BEARDO_GA4_VERSION );
		$this->enqueue_admin_settings_assets();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'GA4 Analytics Settings', 'beardo-multisite-analytics-ga4' ); ?></h1>

			<?php if ( ! $is_authenticated ) : ?>
				<div class="notice notice-warning">
					<p>
						<?php
						printf(
							/* translators: %s: Network settings URL */
							esc_html__( 'Google Analytics is not configured at the network level. Please contact your network administrator or configure it in %s.', 'beardo-multisite-analytics-ga4' ),
							'<a href="' . esc_url( network_admin_url( 'settings.php?page=beardo-ga4-network-settings' ) ) . '">' . esc_html__( 'Network Settings', 'beardo-multisite-analytics-ga4' ) . '</a>'
						);
						?>
					</p>
				</div>
			<?php elseif ( empty( $all_properties ) ) : ?>
				<div class="notice notice-warning">
					<p><?php echo esc_html__( 'No GA4 properties found. Please sync properties in the network settings.', 'beardo-multisite-analytics-ga4' ); ?></p>
				</div>
			<?php elseif ( ! empty( $properties ) ) : // When none match, render_domain_match_notices() has explained why. ?>
				<form method="post" action="">
					<?php wp_nonce_field( 'beardo_ga4_settings', 'beardo_ga4_settings_nonce' ); ?>

					<table class="form-table">
						<thead class="screen-reader-text">
							<tr><th scope="col"><?php echo esc_html__( 'Setting', 'beardo-multisite-analytics-ga4' ); ?></th><th scope="col"><?php echo esc_html__( 'Value', 'beardo-multisite-analytics-ga4' ); ?></th></tr>
						</thead>
						<tbody>
							<tr>
								<th scope="row">
									<label for="beardo_ga4_subsite_property_id">
										<?php echo esc_html__( 'Select GA4 Property', 'beardo-multisite-analytics-ga4' ); ?>
									</label>
								</th>
								<td>
									<select id="beardo_ga4_subsite_property_id" name="beardo_ga4_property_id" class="regular-text">
										<option value=""><?php echo esc_html__( '-- Select Property --', 'beardo-multisite-analytics-ga4' ); ?></option>
										<?php foreach ( $properties as $property ) : ?>
											<option
												value="<?php echo esc_attr( $property['id'] ); ?>"
												<?php selected( $current_property, $property['id'] ); ?>
											>
												<?php echo esc_html( $property['name'] . ' (' . $property['id'] . ')' ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="description">
										<?php echo esc_html__( 'Select the GA4 property to display analytics for this site.', 'beardo-multisite-analytics-ga4' ); ?>
									</p>
								</td>
							</tr>

							<?php if ( ! empty( $current_property ) ) : ?>
							<tr>
								<th scope="row">
									<?php echo esc_html__( 'Cache Status', 'beardo-multisite-analytics-ga4' ); ?>
								</th>
								<td>
									<p>
										<strong><?php echo esc_html__( 'Last Sync:', 'beardo-multisite-analytics-ga4' ); ?></strong>
										<?php echo esc_html( $cache_stats['last_sync_formatted'] ); ?>
									</p>
									<p>
										<strong><?php echo esc_html__( 'Cached Items:', 'beardo-multisite-analytics-ga4' ); ?></strong>
										<?php echo esc_html( $cache_stats['cached_items'] ); ?>
									</p>
									<p>
										<button type="button" id="ga4-subsite-clear-cache" class="button">
												<?php echo esc_html__( 'Clear Cache', 'beardo-multisite-analytics-ga4' ); ?>
										</button>
									</p>
								</td>
							</tr>
							<?php endif; ?>
						</tbody>
					</table>

					<?php submit_button( __( 'Save Property', 'beardo-multisite-analytics-ga4' ) ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Property IDs whose web stream domains have not been fetched yet.
	 *
	 * @since 1.8.1
	 * @param mixed $properties Approved properties.
	 * @return string[]
	 */
	private function get_property_ids_without_domains( $properties ) {
		$pending = array();
		if ( Beardo_GA4_Domain_Match::is_enforced() && is_array( $properties ) ) {
			foreach ( $properties as $property ) {
				$property_id = $this->get_known_property_id_from_property( $property );
				if ( '' !== $property_id && ! Beardo_GA4_Domain_Match::has_fetched_domains( $property_id ) ) {
					$pending[] = $property_id;
				}
			}
		}
		return $pending;
	}

	/**
	 * While domains are unknown, emit the markup admin-settings.js uses to
	 * fetch them in batches; it reloads the page when every batch is done.
	 *
	 * Deliberately not a WordPress `.notice`: admin customizers that hide
	 * notices remove them from the DOM, which would take the property IDs
	 * with them and the lookup would never run.
	 *
	 * @since 1.8.1
	 * @param string[] $pending_ids Property IDs without known domains.
	 * @return void
	 */
	private function render_domain_lookup_state( $pending_ids ) {
		if ( empty( $pending_ids ) ) {
			return;
		}
		?>
		<div id="ga4-domains-pending" class="ga4-inline-status" aria-live="polite">
			<p><?php echo esc_html__( 'Checking which GA4 properties belong to this site. The page will refresh when this finishes.', 'beardo-multisite-analytics-ga4' ); ?></p>
			<?php foreach ( $pending_ids as $pending_id ) : ?>
				<span class="ga4-property-domain" data-property-id="<?php echo esc_attr( $pending_id ); ?>" data-pending="1" hidden></span>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Explain refused or missing domain matches on the subsite settings page.
	 *
	 * @since 1.8.1
	 * @param mixed  $all_properties   Every approved property.
	 * @param array  $site_properties  Properties matching this site.
	 * @param string $current_property Saved property ID.
	 * @param bool   $inline           Render inside the property box with plugin
	 *                                 styling instead of as a WordPress notice,
	 *                                 which notice-hiding customizers remove.
	 * @return void
	 */
	private function render_domain_match_notices( $all_properties, $site_properties, $current_property, $inline = false ) {
		$message = $this->property_selection_error;

		if ( '' === $message && ! empty( $all_properties ) && empty( $site_properties ) ) {
			$message = Beardo_GA4_Domain_Match::no_match_message();
		} elseif ( '' === $message && '' !== $current_property && ! Beardo_GA4_Domain_Match::property_matches_site( $current_property ) ) {
			$message = Beardo_GA4_Domain_Match::mismatch_message();
		}

		if ( '' !== $message ) {
			$class = $inline ? 'ga4-inline-status ga4-inline-status--warning' : 'notice notice-warning';
			echo '<div class="' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/**
	 * Save selected property for multisite subsite settings page.
	 *
	 * @since 1.5.2
	 * @param array<int,array<string,mixed>> $properties Available properties.
	 * @return bool
	 */
	private function save_subsite_property_selection( $properties ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check before nonce verification.
		if ( ! isset( $_POST['beardo_ga4_settings_nonce'], $_POST['beardo_ga4_property_id'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This line performs nonce verification.
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['beardo_ga4_settings_nonce'] ) ), 'beardo_ga4_settings' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce has been verified; value is validated against the approved property list below.
		$selection = $this->validate_property_selection( wp_unslash( $_POST['beardo_ga4_property_id'] ), $properties );
		$saved     = false;

		if ( $selection['valid'] ) {
			$this->save_valid_property_selection( $selection['id'], $selection['name'] );
			$saved = true;
		}
		$this->property_selection_error = $selection['error'];

		return $saved;
	}

	/**
	 * AJAX: Test connection.
	 *
	 * @since 1.0.0
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'beardo_ga4_test_connection', 'nonce' );

		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		$result = $this->api->test_connection();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success();
	}

	/**
	 * AJAX: Re-sync properties.
	 *
	 * @since 1.0.0
	 */
	public function ajax_resync_properties() {
		check_ajax_referer( 'beardo_ga4_resync_properties', 'nonce' );

		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		$result = $this->api->fetch_properties();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success();
	}

	/**
	 * AJAX: Clear cache.
	 *
	 * @since 1.0.0
	 */
	public function ajax_clear_cache() {
		check_ajax_referer( 'beardo_ga4_clear_cache', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		$this->cache->delete_blog_cache( get_current_blog_id() );

		wp_send_json_success();
	}

	/**
	 * AJAX: Disconnect OAuth.
	 *
	 * @since 1.0.0
	 */
	public function ajax_disconnect() {
		check_ajax_referer( 'beardo_ga4_disconnect', 'nonce' );

		if ( ! current_user_can( $this->get_global_manage_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'beardo-multisite-analytics-ga4' ) ) );
		}

		$this->api->disconnect();

		wp_send_json_success();
	}
}
