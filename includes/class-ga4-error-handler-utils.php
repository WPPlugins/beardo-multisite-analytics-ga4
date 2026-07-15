<?php
/**
 * GA4 Error Handler utility helpers.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.5.2
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Utility methods used by Beardo_GA4_Error_Handler.
 *
 * @since 1.5.2
 */
class Beardo_GA4_Error_Handler_Utils {
	/**
	 * Get client IP address securely.
	 *
	 * @since 1.5.2
	 * @return string Client IP address.
	 */
	public static function get_client_ip() {
		$headers = array(
			'HTTP_CF_CONNECTING_IP',
			'HTTP_CLIENT_IP',
			'HTTP_X_FORWARDED_FOR',
			'HTTP_X_FORWARDED',
			'HTTP_X_CLUSTER_CLIENT_IP',
			'HTTP_FORWARDED_FOR',
			'HTTP_FORWARDED',
			'REMOTE_ADDR',
		);

		foreach ( $headers as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$ip = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
				$ip = explode( ',', $ip )[0];
				$ip = trim( $ip );

				if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					return $ip;
				}
			}
		}

		return 'Unknown';
	}

	/**
	 * Parse configured notification recipients.
	 *
	 * @since 1.5.2
	 * @return array<int,string>
	 */
	public static function get_notification_recipients() {
		$email_addresses = (string) Beardo_GA4_Options::get_global( 'beardo_ga4_network_error_emails', '' );
		if ( '' === $email_addresses ) {
			return array();
		}

		$emails = array_map( 'trim', explode( ',', $email_addresses ) );
		$emails = array_filter( $emails, 'is_email' );

		return array_values( $emails );
	}

	/**
	 * Build site context used in error notification emails.
	 *
	 * @since 1.5.2
	 * @param int|null $blog_id Blog ID.
	 * @return array{site_name:string,site_url:string,admin_url:string,property_id:string,blog_id:int|string|null}
	 */
	public static function get_notification_site_context( $blog_id ) {
		if ( $blog_id && is_multisite() && function_exists( 'switch_to_blog' ) ) {
			switch_to_blog( (int) $blog_id );
			$context = array(
				'site_name'   => (string) get_bloginfo( 'name' ),
				'site_url'    => (string) get_bloginfo( 'url' ),
				'admin_url'   => (string) network_admin_url( 'settings.php?page=beardo-ga4-network-settings' ),
				'property_id' => (string) get_option( 'beardo_ga4_property_id', __( 'Not configured', 'beardo-multisite-analytics-ga4' ) ),
				'blog_id'     => $blog_id,
			);

			if ( function_exists( 'restore_current_blog' ) ) {
				restore_current_blog();
			}

			return $context;
		}

		if ( is_multisite() ) {
			return array(
				'site_name'   => (string) get_network()->site_name,
				'site_url'    => (string) network_home_url(),
				'admin_url'   => (string) network_admin_url( 'settings.php?page=beardo-ga4-network-settings' ),
				'property_id' => (string) __( 'Global', 'beardo-multisite-analytics-ga4' ),
				'blog_id'     => 'N/A',
			);
		}

		return array(
			'site_name'   => (string) get_bloginfo( 'name' ),
			'site_url'    => (string) home_url(),
			'admin_url'   => (string) admin_url( 'options-general.php?page=beardo-ga4-settings' ),
			'property_id' => (string) __( 'Global', 'beardo-multisite-analytics-ga4' ),
			'blog_id'     => 'N/A',
		);
	}

	/**
	 * Get the refresh window (seconds) based on cache duration.
	 *
	 * @since 1.5.2
	 * @return int
	 */
	public static function get_refresh_window_seconds() {
		$hours = (int) Beardo_GA4_Options::get_global( 'beardo_ga4_cache_duration', 12 );
		if ( $hours <= 0 ) {
			$hours = 12;
		}

		$hours = min( $hours, 168 );
		return $hours * HOUR_IN_SECONDS;
	}
}
