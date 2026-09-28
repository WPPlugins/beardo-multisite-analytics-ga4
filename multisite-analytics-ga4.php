<?php
/**
 * Plugin Name: Beardo Multisite Analytics for GA4
 * Description: Display Google Analytics 4 data in site dashboard with network-level authentication.
 * Version: 1.8.2
 * Author: Beardo.Tools
 * Author URI: https://beardo.tools
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: beardo-multisite-analytics-ga4
 * Domain Path: /languages
 * Network: true
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Tested up to: 7.1
 *
 * @package Beardo_GA4_Multisite_Dashboard
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin class.
 *
 * @since 1.0.0
 */
final class Beardo_GA4_Multisite_Dashboard {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	const VERSION = '1.8.2';

	/**
	 * Minimum WordPress version.
	 *
	 * @var string
	 */
	const MIN_WP_VERSION = '6.0';

	/**
	 * Minimum PHP version.
	 *
	 * @var string
	 */
	const MIN_PHP_VERSION = '8.0';

	/**
	 * Single instance of the class.
	 *
	 * @var Beardo_GA4_Multisite_Dashboard
	 */
	private static $instance = null;

	/**
	 * Plugin directory path.
	 *
	 * @var string
	 */
	public $plugin_path;

	/**
	 * Plugin directory URL.
	 *
	 * @var string
	 */
	public $plugin_url;

	/**
	 * GA4 API instance.
	 *
	 * @var Beardo_GA4_API
	 */
	public $api;

	/**
	 * Cache manager instance.
	 *
	 * @var Beardo_GA4_Cache
	 */
	public $cache;

	/**
	 * Error handler instance.
	 *
	 * @var Beardo_GA4_Error_Handler
	 */
	public $error_handler;

	/**
	 * Admin settings instance.
	 *
	 * @var Beardo_GA4_Admin
	 */
	public $admin;

	/**
	 * Analytics view instance.
	 *
	 * @var Beardo_GA4_Analytics_View
	 */
	public $analytics_view;

	/**
	 * Get single instance of the class.
	 *
	 * @since 1.0.0
	 * @return Beardo_GA4_Multisite_Dashboard
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		$this->plugin_path = plugin_dir_path( __FILE__ );
		$this->plugin_url  = plugin_dir_url( __FILE__ );

		// Check requirements before initialization.
		if ( ! $this->check_requirements() ) {
			return;
		}

		$this->define_constants();
		$this->includes();
		$this->init_hooks();
	}

	/**
	 * Check if requirements are met.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	private function check_requirements() {
		// Check WordPress version.
		if ( version_compare( get_bloginfo( 'version' ), self::MIN_WP_VERSION, '<' ) ) {
			add_action( 'admin_notices', array( $this, 'wp_version_notice' ) );
			return false;
		}

		// Check PHP version.
		if ( version_compare( PHP_VERSION, self::MIN_PHP_VERSION, '<' ) ) {
			add_action( 'admin_notices', array( $this, 'php_version_notice' ) );
			return false;
		}

		return true;
	}

	/**
	 * Define plugin constants.
	 *
	 * @since 1.0.0
	 */
	private function define_constants() {
		define( 'BEARDO_GA4_VERSION', self::VERSION );
		define( 'BEARDO_GA4_PLUGIN_FILE', __FILE__ );
		define( 'BEARDO_GA4_PLUGIN_PATH', $this->plugin_path );
		define( 'BEARDO_GA4_PLUGIN_URL', $this->plugin_url );
		define( 'BEARDO_GA4_INCLUDES_PATH', $this->plugin_path . 'includes/' );
		define( 'BEARDO_GA4_ASSETS_URL', $this->plugin_url . 'assets/' );
	}

	/**
	 * Include required files.
	 *
	 * @since 1.0.0
	 */
	private function includes() {
		// Core classes.
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-options.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-crypto.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-migrator.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-report-filter.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-domain-match.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-api.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-cache.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-error-handler-utils.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-error-handler.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-properties-list-table.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-admin.php';
		require_once BEARDO_GA4_INCLUDES_PATH . 'class-ga4-analytics-view.php';
	}

	/**
	 * Initialize hooks.
	 *
	 * @since 1.0.0
	 */
	private function init_hooks() {
		// Initialize on plugins_loaded.
		add_action( 'plugins_loaded', array( $this, 'init' ) );

		// Activation and deactivation hooks.
		register_activation_hook( __FILE__, array( $this, 'activate' ) );
		register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );
	}

	/**
	 * Initialize plugin components.
	 *
	 * @since 1.0.0
	 */
	public function init() {
		// Migrate data stored under the pre-1.7.0 "ga4_" option/cron names before
		// any component reads it.
		Beardo_GA4_Migrator::maybe_migrate_global( self::VERSION );

		// Initialize error handler first (needed by other components).
		$this->error_handler = new Beardo_GA4_Error_Handler();

		// Initialize cache manager.
		$this->cache = new Beardo_GA4_Cache();

		// Initialize API wrapper.
		$this->api = new Beardo_GA4_API( $this->error_handler );

		// Initialize admin interface.
		if ( is_admin() || is_network_admin() ) {
			$this->admin = new Beardo_GA4_Admin( $this->api, $this->cache, $this->error_handler );
		}

		// Initialize analytics view.
		$this->analytics_view = new Beardo_GA4_Analytics_View( $this->api, $this->cache, $this->error_handler );

		// Add icon sprite to admin head.
		add_action( 'admin_head', array( $this, 'add_icon_sprite_to_head' ) );

		// Add security headers for admin pages. Hooked on current_screen, not
		// admin_init: core assigns $hook_suffix (and the current screen) only
		// AFTER admin_init fires, so an admin_init callback can never match a
		// plugin screen. current_screen fires right after that assignment and
		// still before any output, so headers can be sent.
		add_action( 'current_screen', array( $this, 'add_security_headers' ) );

		// On multisite, migrate per-site legacy options lazily on first admin load.
		add_action(
			'admin_init',
			static function () {
				Beardo_GA4_Migrator::maybe_migrate_site( self::VERSION );
			}
		);

		// Add a Settings link in the plugin meta row on /plugins.php.
		add_filter( 'plugin_row_meta', array( $this, 'add_plugin_row_meta_links' ), 10, 2 );

		/**
		 * Fires after plugin initialization.
		 *
		 * @since 1.0.0
		 */
		do_action( 'beardo_ga4_multisite_dashboard_init' );
	}

	/**
	 * Add plugin row meta links on the Plugins screen.
	 *
	 * Adds a "Settings" link in the meta row (pipes), pointing to the correct settings screen.
	 *
	 * @since 1.3.1
	 * @param string[] $links Existing meta links.
	 * @param string   $file  Plugin file.
	 * @return string[]
	 */
	public function add_plugin_row_meta_links( $links, $file ) {
		if ( plugin_basename( BEARDO_GA4_PLUGIN_FILE ) !== $file ) {
			return $links;
		}

		$settings_url = is_multisite()
			? network_admin_url( 'settings.php?page=beardo-ga4-network-settings' )
			: admin_url( 'options-general.php?page=beardo-ga4-settings' );

		$links[] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $settings_url ),
			esc_html__( 'Settings', 'beardo-multisite-analytics-ga4' )
		);

		return $links;
	}

	/**
	 * Plugin activation.
	 *
	 * @since 1.0.0
	 */
	public function activate() {
		$is_multisite = is_multisite();

		// Prepare protected log storage.
		$upload_dir = wp_upload_dir();
		$logs_dir   = $upload_dir['basedir'] . '/ga4-logs';

		Beardo_GA4_Error_Handler::ensure_log_directory_is_protected( $logs_dir );

		// Migrate data from a prior "ga4_" install BEFORE seeding defaults, so
		// existing settings and the network OAuth connection win over fresh
		// defaults. This must run here because the activation request fires after
		// plugins_loaded, so init()'s migration hook does not run on activation.
		Beardo_GA4_Migrator::maybe_migrate_global( self::VERSION );

		$this->initialize_default_options_on_activation( $is_multisite );

		// Schedule log cleanup cron job.
		if ( ! wp_next_scheduled( 'beardo_ga4_cleanup_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'beardo_ga4_cleanup_logs' );
		}

		/**
		 * Fires on plugin activation.
		 *
		 * @since 1.0.0
		 */
		do_action( 'beardo_ga4_multisite_dashboard_activate' );
	}

	/**
	 * Initialize default options on activation if they are missing.
	 *
	 * @since 1.0.0
	 * @param bool $is_multisite Whether WordPress is running in multisite mode.
	 * @return void
	 */
	private function initialize_default_options_on_activation( $is_multisite ) {
		if ( $is_multisite ) {
			if ( false === get_site_option( 'beardo_ga4_cache_duration' ) ) {
				update_site_option( 'beardo_ga4_cache_duration', 12 );
			}

			if ( false === get_site_option( 'beardo_ga4_enable_logging' ) ) {
				update_site_option( 'beardo_ga4_enable_logging', false );
			}

			if ( false === get_site_option( 'beardo_ga4_keep_data_on_uninstall' ) ) {
				update_site_option( 'beardo_ga4_keep_data_on_uninstall', true );
			}
			return;
		}

		if ( false === get_option( 'beardo_ga4_cache_duration', false ) ) {
			update_option( 'beardo_ga4_cache_duration', 12 );
		}

		if ( false === get_option( 'beardo_ga4_enable_logging', false ) ) {
			update_option( 'beardo_ga4_enable_logging', false );
		}

		if ( false === get_option( 'beardo_ga4_keep_data_on_uninstall', false ) ) {
			update_option( 'beardo_ga4_keep_data_on_uninstall', true );
		}
	}

	/**
	 * Plugin deactivation.
	 *
	 * @since 1.0.0
	 */
	public function deactivate() {
		// Clear scheduled events.
		wp_clear_scheduled_hook( 'beardo_ga4_cleanup_logs' );

		/**
		 * Fires on plugin deactivation.
		 *
		 * @since 1.0.0
		 */
		do_action( 'beardo_ga4_multisite_dashboard_deactivate' );
	}

	/**
	 * Get admin page hooks where plugin UI can run.
	 *
	 * Page hooks are captured from the add_*_page() return values at menu
	 * registration time, so the gate can never drift from core's screen
	 * naming conventions. The site dashboard (widget host) is handled
	 * separately in is_plugin_admin_screen().
	 *
	 * @since 1.7.3
	 * @return string[]
	 */
	private function get_plugin_admin_page_hooks() {
		$page_hooks = array();

		if ( $this->admin instanceof Beardo_GA4_Admin ) {
			$page_hooks = $this->admin->get_page_hooks();
		}

		return $page_hooks;
	}

	/**
	 * Get the current admin page hook.
	 *
	 * Core sets $hook_suffix after admin_init and before current_screen
	 * fires, and unlike WP_Screen IDs it carries no network-admin suffix, so
	 * it matches the add_*_page() return values in both site and network
	 * admin. Callers must run on current_screen or later.
	 *
	 * @since 1.7.3
	 * @return string
	 */
	private function get_current_admin_page_hook() {
		return isset( $GLOBALS['hook_suffix'] ) ? (string) $GLOBALS['hook_suffix'] : '';
	}

	/**
	 * Check whether an admin screen belongs to this plugin.
	 *
	 * @since 1.5.2
	 * @param string $page_hook Admin page hook.
	 * @return bool
	 */
	private function is_plugin_admin_screen( $page_hook ) {
		if ( '' === $page_hook ) {
			return false;
		}

		// The site dashboard hosts the analytics widget; the network admin
		// dashboard has no plugin UI.
		if ( 'index.php' === $page_hook ) {
			return ! is_network_admin();
		}

		return in_array( $page_hook, $this->get_plugin_admin_page_hooks(), true );
	}

	/**
	 * Add security headers for admin pages.
	 *
	 * @since 1.1.0
	 */
	public function add_security_headers() {
		if ( ! is_admin() && ! is_network_admin() ) {
			return;
		}

		$page_hook = $this->get_current_admin_page_hook();
		if ( ! $this->is_plugin_admin_screen( $page_hook ) ) {
			return;
		}

		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );

		// Content Security Policy for admin pages. All third-party (Google) calls
		// are made server-side via wp_remote_*, so the browser only loads
		// same-origin assets. Inline localized scripts/styles still need
		// 'unsafe-inline'.
		$csp  = "default-src 'self'; ";
		$csp .= "script-src 'self' 'unsafe-inline'; ";
		$csp .= "style-src 'self' 'unsafe-inline'; ";
		$csp .= "img-src 'self' data: https:; ";
		$csp .= "font-src 'self' data:; ";
		$csp .= "connect-src 'self'; ";
		$csp .= "frame-ancestors 'self';";

		header( "Content-Security-Policy: $csp" );
	}

	/**
	 * Display multisite required notice.
	 *
	 * @since 1.0.0
	 */
	public function multisite_required_notice() {
		?>
		<div class="notice notice-error">
			<p>
				<?php
				printf(
					/* translators: %s: Plugin name */
					esc_html__( '%s requires WordPress Multisite to be enabled.', 'beardo-multisite-analytics-ga4' ),
					'<strong>Beardo Multisite Analytics for GA4</strong>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Add icon sprite to admin head.
	 *
	 * @since 1.1.0
	 */
	public function add_icon_sprite_to_head() {
		if ( ! is_admin() ) {
			return;
		}

		// Only output on screens where our widget/settings can appear.
		$page_hook = $this->get_current_admin_page_hook();
		if ( '' !== $page_hook && ! $this->is_plugin_admin_screen( $page_hook ) ) {
			return;
		}

		$sprite_path = $this->plugin_path . 'assets/icons/tabler/tabler-sprite.svg';
		$sprite      = file_exists( $sprite_path ) ? file_get_contents( $sprite_path ) : '';
		if ( empty( $sprite ) ) {
			return;
		}

		$allowed_svg = array(
			'svg'    => array(
				'xmlns'       => true,
				'aria-hidden' => true,
				'focusable'   => true,
				'style'       => true,
			),
			'symbol' => array(
				'id'               => true,
				'viewbox'          => true,
				'fill'             => true,
				'stroke'           => true,
				'stroke-width'     => true,
				'stroke-linecap'   => true,
				'stroke-linejoin'  => true,
			),
			'path'   => array(
				'd'               => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
			),
		);

		// Escaped output: allow only the SVG sprite markup we ship.
		echo wp_kses( $sprite, $allowed_svg );
	}

	/**
	 * Display WordPress version notice.
	 *
	 * @since 1.0.0
	 */
	public function wp_version_notice() {
		?>
		<div class="notice notice-error">
			<p>
				<?php
				printf(
					/* translators: 1: Plugin name, 2: Required WordPress version */
					esc_html__( '%1$s requires WordPress version %2$s or higher.', 'beardo-multisite-analytics-ga4' ),
					'<strong>Beardo Multisite Analytics for GA4</strong>',
					esc_html( self::MIN_WP_VERSION )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Display PHP version notice.
	 *
	 * @since 1.0.0
	 */
	public function php_version_notice() {
		?>
		<div class="notice notice-error">
			<p>
				<?php
				printf(
					/* translators: 1: Plugin name, 2: Required PHP version */
					esc_html__( '%1$s requires PHP version %2$s or higher.', 'beardo-multisite-analytics-ga4' ),
					'<strong>Beardo Multisite Analytics for GA4</strong>',
					esc_html( self::MIN_PHP_VERSION )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Get plugin instance.
	 *
	 * @since 1.0.0
	 * @return Beardo_GA4_Multisite_Dashboard
	 */
	public static function get_instance() {
		return self::instance();
	}
}

/**
 * Initialize the plugin.
 *
 * @since 1.0.0
 * @return Beardo_GA4_Multisite_Dashboard
 */
function beardo_ga4_multisite_dashboard() {
	return Beardo_GA4_Multisite_Dashboard::instance();
}

// Start the plugin.
beardo_ga4_multisite_dashboard();
