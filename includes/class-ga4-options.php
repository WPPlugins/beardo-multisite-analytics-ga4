<?php
/**
 * GA4 Options helper.
 *
 * Provides a single place to read/write "global" plugin settings.
 * On multisite this maps to network (site) options; on single-site it maps to normal options.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.0.1
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beardo_GA4_Options {
	/**
	 * Get a global option.
	 *
	 * @param string $key     Option key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_global( $key, $default = false ) {
		if ( is_multisite() ) {
			return get_site_option( $key, $default );
		}

		return get_option( $key, $default );
	}

	/**
	 * Update a global option.
	 *
	 * @param string $key   Option key.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public static function update_global( $key, $value ) {
		if ( is_multisite() ) {
			return update_site_option( $key, $value );
		}

		return update_option( $key, $value );
	}

	/**
	 * Delete a global option.
	 *
	 * @param string $key Option key.
	 * @return bool
	 */
	public static function delete_global( $key ) {
		if ( is_multisite() ) {
			return delete_site_option( $key );
		}

		return delete_option( $key );
	}
}
