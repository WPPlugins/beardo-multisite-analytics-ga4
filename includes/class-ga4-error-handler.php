<?php
/**
 * GA4 Error Handler class.
 *
 * Handles error logging and email notifications.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GA4 Error Handler class.
 *
 * @since 1.0.0
 */
class Beardo_GA4_Error_Handler {
	/**
	 * Network admin notice option key.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	private const NETWORK_NOTICES_OPTION = 'beardo_ga4_network_admin_notices';

	/**
	 * Apache access-deny rules for the public uploads log directory.
	 *
	 * @var string
	 */
	private const LOG_HTACCESS_CONTENT = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";

	/**
	 * Silence direct directory index access.
	 *
	 * @var string
	 */
	private const LOG_INDEX_CONTENT = "<?php\n// Silence is golden.\n";

	/**
	 * Log directory path.
	 *
	 * @var string
	 */
	private $log_dir;

	/**
	 * Whether logging is enabled.
	 *
	 * @var bool
	 */
	private $logging_enabled;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$upload_dir      = wp_upload_dir();
		$this->log_dir   = $upload_dir['basedir'] . '/ga4-logs';
		$this->logging_enabled = (bool) Beardo_GA4_Options::get_global( 'beardo_ga4_enable_logging', false );

		if ( file_exists( $this->log_dir ) ) {
			self::ensure_log_directory_is_protected( $this->log_dir );
		}

		// Register log cleanup cron.
		add_action( 'beardo_ga4_cleanup_logs', array( $this, 'cleanup_old_logs' ) );
	}

	/**
	 * Ensure the log directory exists with access-deny files in place.
	 *
	 * @since 1.5.2
	 * @param string $log_dir Log directory path.
	 * @return bool True when the directory exists and protection files are present.
	 */
	public static function ensure_log_directory_is_protected( $log_dir ) {
		$protected = false;
		$log_dir   = rtrim( (string) $log_dir, "\\/" );

		if ( '' !== $log_dir ) {
			if ( ! file_exists( $log_dir ) ) {
				wp_mkdir_p( $log_dir );
			}

			if ( is_dir( $log_dir ) ) {
				$htaccess_file    = $log_dir . DIRECTORY_SEPARATOR . '.htaccess';
				$index_file       = $log_dir . DIRECTORY_SEPARATOR . 'index.php';
				$htaccess_written = false !== file_put_contents( $htaccess_file, self::LOG_HTACCESS_CONTENT );
				$index_written    = false !== file_put_contents( $index_file, self::LOG_INDEX_CONTENT );
				$protected        = $htaccess_written && $index_written && file_exists( $htaccess_file ) && file_exists( $index_file );
			}
		}

		return $protected;
	}

	/**
	 * Log error message.
	 *
	 * @since 1.0.0
	 * @param string   $message  Error message.
	 * @param string   $level    Log level (INFO, WARNING, ERROR).
	 * @param int|null $blog_id  Blog ID (null for network-wide).
	 */
	public function log_error( $message, $level = 'ERROR', $blog_id = null ) {
		// Only log if enabled.
		if ( ! $this->logging_enabled ) {
			return;
		}

		if ( ! self::ensure_log_directory_is_protected( $this->log_dir ) ) {
			return;
		}

		// Generate log filename with current date.
		$log_file = $this->log_dir . '/ga4-' . gmdate( 'Y-m-d' ) . '.log';

		// Format log entry.
		$timestamp   = gmdate( 'Y-m-d H:i:s' );
		$blog_info   = $blog_id ? "[BLOG_ID:{$blog_id}]" : '[NETWORK]';
		$log_message = $this->normalize_log_message( $message );
		$log_entry   = sprintf(
			"[%s] [%s] %s %s\n",
			$timestamp,
			$level,
			$blog_info,
			$log_message
		);

		// Write to a dedicated plugin log file in uploads.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional file logging via message type 3.
		error_log( $log_entry, 3, $log_file );

		/**
		 * Fires after logging an error.
		 *
		 * @since 1.0.0
		 * @param string   $message Normalized error message.
		 * @param string   $level   Log level.
		 * @param int|null $blog_id Blog ID.
		 */
		do_action( 'beardo_ga4_after_log_error', $log_message, $level, $blog_id );
	}

	/**
	 * Normalize a message for the line-based log file.
	 *
	 * @since 1.5.2
	 * @param mixed $message Error message.
	 * @return string
	 */
	private function normalize_log_message( $message ) {
		$normalized = (string) $message;
		$normalized = str_replace( array( "\r", "\n" ), ' ', $normalized );
		$normalized = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $normalized );

		return is_string( $normalized ) ? $normalized : '';
	}

	/**
	 * Log security-related events.
	 *
	 * @since 1.1.0
	 * @param string   $event    Security event description.
	 * @param array    $context  Additional context data.
	 * @param int|null $blog_id  Blog ID (null for network-wide).
	 */
	public function log_security_event( $event, $context = array(), $blog_id = null ) {
		$user_id = get_current_user_id();
		$user_info = $user_id ? "User ID: {$user_id}" : 'Anonymous';

		$ip = Beardo_GA4_Error_Handler_Utils::get_client_ip();
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : 'Unknown';

		$message = sprintf(
			'SECURITY EVENT: %s | %s | IP: %s | UA: %s | Context: %s',
			$event,
			$user_info,
			$ip,
			$user_agent,
			wp_json_encode( $context )
		);

		$this->log_error( $message, 'SECURITY', $blog_id );
	}

	/**
	 * Send error notification email.
	 *
	 * @since 1.0.0
	 * @param string   $subject  Email subject.
	 * @param string   $message  Error message.
	 * @param int|null $blog_id  Blog ID (null for network-wide).
	 * @param string   $event_key Optional event key for throttling.
	 * @param string[] $steps Optional steps for how to fix.
	 * @return bool True if email sent successfully.
	 */
	public function send_error_notification( $subject, $message, $blog_id = null, $event_key = '', $steps = array() ) {
		$emails = Beardo_GA4_Error_Handler_Utils::get_notification_recipients();

		if ( empty( $emails ) ) {
			return false;
		}

		$blog_id_for_display = $blog_id;

		// Throttle per condition per refresh window.
		$event_key = (string) $event_key;
		if ( '' !== $event_key && ! $this->should_send_notification( $event_key, $blog_id_for_display ) ) {
			return false;
		}

		$site_context = Beardo_GA4_Error_Handler_Utils::get_notification_site_context( $blog_id );
		$site_name    = $site_context['site_name'];
		$site_url     = $site_context['site_url'];
		$admin_url    = $site_context['admin_url'];
		$property_id  = $site_context['property_id'];
		$blog_id      = $site_context['blog_id'];

		// Get site logo.
		$logo_url = $this->get_site_logo_url( $blog_id );

		// Build HTML email.
		$email_body = $this->get_email_template( array(
			'site_name'   => $site_name,
			'site_url'    => $site_url,
			'logo_url'    => $logo_url,
			'blog_id'     => $blog_id,
			'error_message' => $message,
			'steps'       => is_array( $steps ) ? $steps : array(),
			'timestamp'   => current_time( 'mysql' ),
			'property_id' => $property_id,
			'admin_url'   => $admin_url,
		) );

		// Store a network admin notice for visibility (multisite network only).
		if ( is_multisite() ) {
			$this->store_network_admin_notice(
				array(
					'event_key' => $event_key,
					'title'     => (string) $subject,
					'message'   => (string) $message,
					'steps'     => is_array( $steps ) ? array_values( $steps ) : array(),
					'blog_id'   => $blog_id_for_display,
					'property'  => (string) $property_id,
				)
			);
		}

		// Email headers.
		$from_name  = is_multisite() ? (string) get_network_option( null, 'site_name' ) : (string) get_bloginfo( 'name' );
		$from_email = is_multisite() ? (string) get_network_option( null, 'admin_email' ) : (string) get_option( 'admin_email' );
		$from_name  = sanitize_text_field( $from_name );
		$from_email = sanitize_email( $from_email );

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . $from_name . ' <' . $from_email . '>',
		);

		// Send email to all recipients.
		$email_subject = sprintf(
			'[%s] GA4 Analytics: %s',
			$site_name,
			$subject
		);

		$sent = false;
		foreach ( $emails as $email ) {
			if ( wp_mail( $email, $email_subject, $email_body, $headers ) ) {
				$sent = true;
			}
		}

		// Log email notification.
		if ( $sent ) {
			$this->log_error(
				sprintf( 'Error notification sent: %s', $subject ),
				'INFO',
				$blog_id_for_display
			);
		}

		return $sent;
	}

	/**
	 * Decide whether we should send a notification for a given event.
	 *
	 * @since 1.2.0
	 * @param string   $event_key Event key.
	 * @param int|null $blog_id Blog ID.
	 * @return bool
	 */
	private function should_send_notification( $event_key, $blog_id = null ) {
		$event_key = sanitize_key( (string) $event_key );
		if ( '' === $event_key ) {
			return true;
		}

		$window_seconds = Beardo_GA4_Error_Handler_Utils::get_refresh_window_seconds();
		$blog_id_key    = is_numeric( $blog_id ) ? (int) $blog_id : 0;
		$transient_key  = 'beardo_ga4_notify_' . $event_key . '_' . $blog_id_key;

		$last_sent = is_multisite()
			? get_site_transient( $transient_key )
			: get_transient( $transient_key );

		if ( ! empty( $last_sent ) ) {
			return false;
		}

		if ( is_multisite() ) {
			set_site_transient( $transient_key, time(), $window_seconds );
		} else {
			set_transient( $transient_key, time(), $window_seconds );
		}

		return true;
	}

	/**
	 * Store a network admin notice (multisite only).
	 *
	 * @since 1.2.0
	 * @param array $notice Notice data.
	 * @return void
	 */
	private function store_network_admin_notice( $notice ) {
		if ( ! is_multisite() ) {
			return;
		}

		$notice = is_array( $notice ) ? $notice : array();
		$notices = Beardo_GA4_Options::get_global( self::NETWORK_NOTICES_OPTION, array() );
		$notices = is_array( $notices ) ? $notices : array();

		$notice['timestamp'] = time();
		$notices[] = $notice;

		// Keep only last 5.
		$notices = array_slice( $notices, -5 );
		Beardo_GA4_Options::update_global( self::NETWORK_NOTICES_OPTION, $notices );
	}

	/**
	 * Get network admin notices.
	 *
	 * @since 1.2.0
	 * @return array
	 */
	public function get_network_admin_notices() {
		if ( ! is_multisite() ) {
			return array();
		}

		$notices = Beardo_GA4_Options::get_global( self::NETWORK_NOTICES_OPTION, array() );
		$notices = is_array( $notices ) ? $notices : array();

		// Filter out notices older than 7 days.
		$cutoff = time() - ( 7 * DAY_IN_SECONDS );
		$notices = array_filter( $notices, function( $notice ) use ( $cutoff ) {
			return isset( $notice['timestamp'] ) && (int) $notice['timestamp'] >= $cutoff;
		} );

		return array_values( $notices );
	}

	/**
	 * Get HTML email template.
	 *
	 * @since 1.0.0
	 * @param array $vars Template variables.
	 * @return string HTML email content.
	 */
	private function get_email_template( $vars ) {
		$defaults = array(
			'site_name'     => '',
			'site_url'      => '',
			'logo_url'      => '',
			'blog_id'       => '',
			'error_message' => '',
			'steps'         => array(),
			'timestamp'     => '',
			'property_id'   => '',
			'admin_url'     => '',
		);

		$vars = wp_parse_args( $vars, $defaults );

		ob_start();
		?>
		<!DOCTYPE html>
		<html lang="en">
		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1.0">
			<title><?php echo esc_html__( 'GA4 Analytics Error', 'beardo-multisite-analytics-ga4' ); ?></title>
		</head>
		<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen-Sans, Ubuntu, Cantarell, 'Helvetica Neue', sans-serif; line-height: 1.6; color: #333; margin: 0; padding: 0; background-color: #f5f5f5;">
			<div class="container" style="max-width: 600px; margin: 20px auto; background: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);">
				<div class="header" style="background: #0073aa; padding: 30px 20px; text-align: center;">
					<?php if ( ! empty( $vars['logo_url'] ) ) : ?>
						<img src="<?php echo esc_url( $vars['logo_url'] ); ?>" alt="<?php echo esc_attr( $vars['site_name'] ); ?>" style="max-width: 200px; height: auto; display: block; margin: 0 auto;">
					<?php else : ?>
						<h1 style="color: #ffffff; margin: 15px 0 0 0; font-size: 24px; font-weight: 600;"><?php echo esc_html( $vars['site_name'] ); ?></h1>
					<?php endif; ?>
				</div>

				<div class="content" style="padding: 30px;">
					<h2 style="color: #0073aa; font-size: 20px; margin-top: 0;"><?php echo esc_html__( 'GA4 Analytics Error Notification', 'beardo-multisite-analytics-ga4' ); ?></h2>

					<p><?php echo esc_html__( 'An error occurred with the GA4 Analytics integration on your site.', 'beardo-multisite-analytics-ga4' ); ?></p>

					<div class="error-box" style="border-left: 4px solid #dc3232; padding: 20px; margin: 20px 0; border-radius: 4px; background-color: #fef7f7;">
						<table class="info-table" style="width: 100%; border-collapse: collapse; margin: 20px 0;">
							<thead style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0;">
								<tr><th>Detail</th><th>Value</th></tr>
							</thead>
							<tbody>
							<tr>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5; font-weight: 600; width: 150px; color: #555;"><strong style="color: #dc3232;"><?php echo esc_html__( 'Site:', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5;">
									<a href="<?php echo esc_url( $vars['site_url'] ); ?>">
										<?php echo esc_html( $vars['site_name'] ); ?>
									</a>
								</td>
							</tr>
							<tr>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5; font-weight: 600; width: 150px; color: #555;"><strong style="color: #dc3232;"><?php echo esc_html__( 'Blog ID:', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5;"><?php echo esc_html( $vars['blog_id'] ); ?></td>
							</tr>
							<tr>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5; font-weight: 600; width: 150px; color: #555;"><strong style="color: #dc3232;"><?php echo esc_html__( 'GA4 Property:', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5;"><?php echo esc_html( $vars['property_id'] ); ?></td>
							</tr>
							<tr>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5; font-weight: 600; width: 150px; color: #555;"><strong style="color: #dc3232;"><?php echo esc_html__( 'Time:', 'beardo-multisite-analytics-ga4' ); ?></strong></td>
								<td style="padding: 10px; border-bottom: 1px solid #e5e5e5;"><?php echo esc_html( $vars['timestamp'] ); ?></td>
							</tr>
							<tr>
								<td colspan="2" style="padding: 10px; border-bottom: 1px solid #e5e5e5;">
									<strong style="color: #dc3232;"><?php echo esc_html__( 'Error Message:', 'beardo-multisite-analytics-ga4' ); ?></strong><br>
									<span style="color: #dc3232; font-family: monospace; display: block; margin-top: 10px; padding: 10px; background: #fff; border-radius: 3px;">
										<?php echo esc_html( $vars['error_message'] ); ?>
									</span>
								</td>
							</tr>
							</tbody>
						</table>
					</div>

					<?php if ( ! empty( $vars['steps'] ) && is_array( $vars['steps'] ) ) : ?>
						<p><strong><?php echo esc_html__( 'How to fix', 'beardo-multisite-analytics-ga4' ); ?>:</strong></p>
						<ul style="margin-left: 1.2em; list-style: disc;">
							<?php foreach ( $vars['steps'] as $step ) : ?>
								<li><?php echo esc_html( (string) $step ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p><?php echo esc_html__( 'Please review your GA4 configuration and ensure the API credentials are valid.', 'beardo-multisite-analytics-ga4' ); ?></p>
					<?php endif; ?>

					<div style="text-align: center;">
						<a href="<?php echo esc_url( $vars['admin_url'] ); ?>" class="button" style="display: inline-block; padding: 12px 24px; background: #0073aa; color: #ffffff; text-decoration: none; border-radius: 4px; margin: 20px 0; font-weight: 600;">
							<?php echo esc_html__( 'Go to Settings', 'beardo-multisite-analytics-ga4' ); ?>
						</a>
					</div>
				</div>

				<div class="footer" style="padding: 20px; text-align: center; font-size: 12px; color: #666; background-color: #f9f9f9; border-top: 1px solid #e5e5e5;">
					<p>
						<?php
						printf(
							/* translators: %s: Site name */
							esc_html__( 'This is an automated notification from %s', 'beardo-multisite-analytics-ga4' ),
							'<strong>' . esc_html( $vars['site_name'] ) . '</strong>'
						);
						?>
						<br>
						<?php echo esc_html__( 'Beardo Multisite Analytics for GA4 Plugin', 'beardo-multisite-analytics-ga4' ); ?>
					</p>
				</div>
			</div>
		</body>
		</html>
		<?php
		return ob_get_clean();
	}

	/**
	 * Get site logo URL.
	 *
	 * @since 1.0.0
	 * @param int|null $blog_id Blog ID.
	 * @return string Logo URL or empty string.
	 */
	private function get_site_logo_url( $blog_id = null ) {
		if ( $blog_id && is_multisite() && function_exists( 'switch_to_blog' ) ) {
			switch_to_blog( (int) $blog_id );
		}

		// Try to get custom logo.
		$logo_id = get_theme_mod( 'custom_logo' );
		
		if ( $logo_id ) {
			$logo_url = wp_get_attachment_image_url( $logo_id, 'full' );
		} else {
			// Fallback to site icon.
			$logo_url = get_site_icon_url( 512 );
		}

		if ( $blog_id && is_multisite() && function_exists( 'restore_current_blog' ) ) {
			restore_current_blog();
		}

		return $logo_url ? $logo_url : '';
	}

	/**
	 * Clean up old log files (older than 30 days).
	 *
	 * @since 1.0.0
	 */
	public function cleanup_old_logs() {
		if ( ! file_exists( $this->log_dir ) ) {
			return;
		}

		$files = glob( $this->log_dir . '/ga4-*.log' );
		$cutoff_time = time() - ( 30 * DAY_IN_SECONDS );

		foreach ( $files as $file ) {
			if ( filemtime( $file ) < $cutoff_time ) {
				wp_delete_file( $file );
			}
		}

		$this->log_error( 'Log cleanup completed', 'INFO' );
	}

	/**
	 * Store error for dashboard display.
	 *
	 * @since 1.0.0
	 * @param string $message Error message.
	 * @param int    $blog_id Blog ID.
	 */
	public function store_dashboard_error( $message, $blog_id ) {
		$errors = $this->get_option_for_blog( $blog_id, 'beardo_ga4_dashboard_errors', array() );

		// Add new error.
		$errors[] = array(
			'message'   => $message,
			'timestamp' => time(),
		);

		// Keep only last 5 errors.
		$errors = array_slice( $errors, -5 );

		$this->update_option_for_blog( $blog_id, 'beardo_ga4_dashboard_errors', $errors );
	}

	/**
	 * Get dashboard errors for a blog.
	 *
	 * @since 1.0.0
	 * @param int $blog_id Blog ID.
	 * @return array Array of errors.
	 */
	public function get_dashboard_errors( $blog_id ) {
		$errors = $this->get_option_for_blog( $blog_id, 'beardo_ga4_dashboard_errors', array() );

		// Filter out errors older than 24 hours.
		$cutoff = time() - DAY_IN_SECONDS;
		$errors = array_filter( $errors, function( $error ) use ( $cutoff ) {
			return isset( $error['timestamp'] ) && $error['timestamp'] > $cutoff;
		} );

		return array_values( $errors );
	}

	/**
	 * Clear dashboard errors for a blog.
	 *
	 * @since 1.0.0
	 * @param int $blog_id Blog ID.
	 */
	public function clear_dashboard_errors( $blog_id ) {
		$this->delete_option_for_blog( $blog_id, 'beardo_ga4_dashboard_errors' );
	}

	/**
	 * Dismiss a specific error.
	 *
	 * @since 1.0.0
	 * @param int $blog_id Blog ID.
	 * @param int $error_index Error index to dismiss.
	 */
	public function dismiss_error( $blog_id, $error_index ) {
		$errors = $this->get_option_for_blog( $blog_id, 'beardo_ga4_dashboard_errors', array() );

		if ( isset( $errors[ $error_index ] ) ) {
			unset( $errors[ $error_index ] );
			$this->update_option_for_blog( $blog_id, 'beardo_ga4_dashboard_errors', array_values( $errors ) );
		}
	}

	/**
	 * Get an option for a given blog ID.
	 *
	 * On multisite, uses blog options. On single-site, falls back to normal options.
	 *
	 * @since 1.1.0
	 * @param int    $blog_id Blog ID.
	 * @param string $key     Option key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	private function get_option_for_blog( $blog_id, $key, $default = false ) {
		if ( is_multisite() ) {
			return get_blog_option( (int) $blog_id, (string) $key, $default );
		}

		return get_option( (string) $key, $default );
	}

	/**
	 * Update an option for a given blog ID.
	 *
	 * On multisite, uses blog options. On single-site, falls back to normal options.
	 *
	 * @since 1.1.0
	 * @param int    $blog_id Blog ID.
	 * @param string $key     Option key.
	 * @param mixed  $value   Value.
	 * @return bool
	 */
	private function update_option_for_blog( $blog_id, $key, $value ) {
		if ( is_multisite() ) {
			return update_blog_option( (int) $blog_id, (string) $key, $value );
		}

		return update_option( (string) $key, $value );
	}

	/**
	 * Delete an option for a given blog ID.
	 *
	 * On multisite, uses blog options. On single-site, falls back to normal options.
	 *
	 * @since 1.1.0
	 * @param int    $blog_id Blog ID.
	 * @param string $key     Option key.
	 * @return bool
	 */
	private function delete_option_for_blog( $blog_id, $key ) {
		if ( is_multisite() ) {
			return delete_blog_option( (int) $blog_id, (string) $key );
		}

		return delete_option( (string) $key );
	}

	/**
	 * Get log file contents.
	 *
	 * @since 1.0.0
	 * @param string|null $date  Date in Y-m-d format, or null for today.
	 * @param int         $lines Number of lines to return (from end).
	 * @return string|false Log contents or false.
	 */
	public function get_log_contents( $date = null, $lines = 100 ) {
		$required_capability = is_multisite() ? 'manage_network' : 'manage_options';
		if ( ! current_user_can( $required_capability ) ) {
			return false;
		}

		if ( null === $date ) {
			$date = gmdate( 'Y-m-d' );
		}

		if ( ! is_string( $date ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}

		$date_parts = explode( '-', $date );
		if ( ! checkdate( (int) $date_parts[1], (int) $date_parts[2], (int) $date_parts[0] ) ) {
			return false;
		}

		$log_dir  = realpath( $this->log_dir );
		$log_file = realpath( $this->log_dir . '/ga4-' . $date . '.log' );

		if ( false === $log_dir || false === $log_file || ! is_file( $log_file ) ) {
			return false;
		}

		$log_dir_path  = rtrim( str_replace( '\\', '/', $log_dir ), '/' );
		$log_file_path = str_replace( '\\', '/', $log_file );

		if ( dirname( $log_file_path ) !== $log_dir_path ) {
			return false;
		}

		// Read last N lines.
		$file = new SplFileObject( $log_file, 'r' );
		$file->seek( PHP_INT_MAX );
		$total_lines = $file->key() + 1;

		$start_line = max( 0, $total_lines - $lines );
		$file->seek( $start_line );

		$contents = '';
		while ( ! $file->eof() ) {
			$contents .= $file->current();
			$file->next();
		}

		return $contents;
	}

	/**
	 * Get list of available log files.
	 *
	 * @since 1.0.0
	 * @return array<int,array{date:string,size:int,size_formatted:string,modified:int}> Array of safe log file metadata.
	 */
	public function get_log_files() {
		$required_capability = is_multisite() ? 'manage_network' : 'manage_options';
		if ( ! current_user_can( $required_capability ) ) {
			return array();
		}

		$log_dir = realpath( $this->log_dir );
		if ( false === $log_dir || ! is_dir( $log_dir ) ) {
			return array();
		}

		$files = glob( $log_dir . '/ga4-*.log' );
		if ( false === $files ) {
			return array();
		}

		$log_files    = array();
		$log_dir_path = rtrim( str_replace( '\\', '/', $log_dir ), '/' );

		foreach ( $files as $file ) {
			$filename = basename( $file );
			$matches  = array();

			if ( 1 === preg_match( '/^ga4-(\d{4}-\d{2}-\d{2})\.log$/', $filename, $matches ) ) {
				$date       = $matches[1];
				$date_parts = explode( '-', $date );
				$log_file   = realpath( $file );
				$date_valid = checkdate( (int) $date_parts[1], (int) $date_parts[2], (int) $date_parts[0] );

				if ( false !== $log_file && is_file( $log_file ) && $date_valid ) {
					$log_file_path = str_replace( '\\', '/', $log_file );

					if ( dirname( $log_file_path ) === $log_dir_path ) {
						$file_size     = filesize( $log_file );
						$file_modified = filemtime( $log_file );

						if ( false !== $file_size && false !== $file_modified ) {
							$log_files[] = array(
								'date'           => $date,
								'size'           => (int) $file_size,
								'size_formatted' => size_format( (int) $file_size, 2 ),
								'modified'       => (int) $file_modified,
							);
						}
					}
				}
			}
		}

		// Sort by date descending.
		usort( $log_files, function( $a, $b ) {
			return strcmp( $b['date'], $a['date'] );
		} );

		return $log_files;
	}
}
