<?php
/**
 * Uninstall routine for Beardo Multisite Analytics for GA4.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

const BEARDO_GA4_OWNED_SITE_OPTION_NAMES = array(
	'beardo_ga4_property_id',
	'beardo_ga4_property_name',
	'beardo_ga4_last_sync',
	'beardo_ga4_dashboard_errors',
	'beardo_ga4_site_db_version',
	// Pre-1.7.0 keys, in case an install was removed before the migration ran.
	'ga4_property_id',
	'ga4_property_name',
	'ga4_last_sync',
	'ga4_dashboard_errors',
);

const BEARDO_GA4_OWNED_GLOBAL_OPTION_NAMES = array(
	'beardo_ga4_cache_duration',
	'beardo_ga4_enable_logging',
	'beardo_ga4_keep_data_on_uninstall',
	'beardo_ga4_network_client_id',
	'beardo_ga4_network_client_secret',
	'beardo_ga4_network_error_emails',
	'beardo_ga4_network_properties',
	'beardo_ga4_network_properties_last_sync',
	'beardo_ga4_properties_last_error',
	'beardo_ga4_property_web_domains',
	'beardo_ga4_network_access_token',
	'beardo_ga4_network_refresh_token',
	'beardo_ga4_network_token_expires',
	'beardo_ga4_network_admin_notices',
	'beardo_ga4_db_version',
	// Pre-1.7.0 keys, in case an install was removed before the migration ran.
	'ga4_cache_duration',
	'ga4_enable_logging',
	'ga4_keep_data_on_uninstall',
	'ga4_network_client_id',
	'ga4_network_client_secret',
	'ga4_network_error_emails',
	'ga4_network_properties',
	'ga4_network_properties_last_sync',
	'ga4_property_web_domains',
	'ga4_network_access_token',
	'ga4_network_refresh_token',
	'ga4_network_token_expires',
	'ga4_network_admin_notices',
);

/**
 * Determine whether plugin data should be kept on uninstall.
 *
 * @return bool
 */
function beardo_ga4_md_should_keep_data_on_uninstall() {
	if ( function_exists( 'is_multisite' ) && is_multisite() ) {
		return (bool) get_site_option( 'beardo_ga4_keep_data_on_uninstall', true );
	}

	return (bool) get_option( 'beardo_ga4_keep_data_on_uninstall', true );
}

/**
 * Delete exact option names with a WordPress option deletion callback.
 *
 * @param string[] $option_names    Option names to delete.
 * @param callable $delete_callback WordPress option deletion callback.
 * @return void
 */
function beardo_ga4_md_delete_owned_option_names( $option_names, $delete_callback ) {
	foreach ( $option_names as $option_name ) {
		$delete_callback( $option_name );
	}
}

/**
 * Delete plugin-owned options from the current site's options table.
 *
 * @param bool $include_global_options Whether global option names are stored in this table.
 * @return void
 */
function beardo_ga4_md_delete_owned_options_for_current_site( $include_global_options ) {
	$option_names = BEARDO_GA4_OWNED_SITE_OPTION_NAMES;
	if ( $include_global_options ) {
		$option_names = array_merge( $option_names, BEARDO_GA4_OWNED_GLOBAL_OPTION_NAMES );
	}

	beardo_ga4_md_delete_owned_option_names( $option_names, 'delete_option' );
}

/**
 * Delete plugin-owned global options from network storage.
 *
 * @return void
 */
function beardo_ga4_md_delete_owned_network_options() {
	beardo_ga4_md_delete_owned_option_names( BEARDO_GA4_OWNED_GLOBAL_OPTION_NAMES, 'delete_site_option' );
}

/**
 * Get a usable WordPress filesystem instance.
 *
 * @return object|null
 */
function beardo_ga4_md_get_wp_filesystem() {
	global $wp_filesystem;

	if ( isset( $wp_filesystem ) && is_object( $wp_filesystem ) ) {
		return $wp_filesystem;
	}

	if ( ! function_exists( 'WP_Filesystem' ) && defined( 'ABSPATH' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	if ( function_exists( 'WP_Filesystem' ) ) {
		WP_Filesystem();
	}

	if ( isset( $wp_filesystem ) && is_object( $wp_filesystem ) ) {
		return $wp_filesystem;
	}

	return null;
}

/**
 * Recursively remove a directory and all children.
 *
 * @param string $path Absolute directory path.
 * @return void
 */
function beardo_ga4_md_delete_directory_recursive( $path ) {
	$path = (string) $path;
	if ( '' === $path || ! file_exists( $path ) ) {
		return;
	}

	if ( is_file( $path ) || is_link( $path ) ) {
		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $path );
		}
		return;
	}

	$items = scandir( $path );
	if ( false !== $items ) {
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			beardo_ga4_md_delete_directory_recursive( $path . DIRECTORY_SEPARATOR . $item );
		}
	}

	$filesystem = beardo_ga4_md_get_wp_filesystem();
	if ( is_object( $filesystem ) && method_exists( $filesystem, 'rmdir' ) ) {
		$filesystem->rmdir( $path );
	}
}

/**
 * Remove plugin log directory for the current site.
 *
 * @return void
 */
function beardo_ga4_md_delete_logs_for_current_site() {
	if ( ! function_exists( 'wp_upload_dir' ) ) {
		return;
	}

	$upload_dir = wp_upload_dir();
	if ( ! is_array( $upload_dir ) || empty( $upload_dir['basedir'] ) ) {
		return;
	}

	$logs_dir = trailingslashit( $upload_dir['basedir'] ) . 'ga4-logs';
	beardo_ga4_md_delete_directory_recursive( $logs_dir );
}

if ( beardo_ga4_md_should_keep_data_on_uninstall() ) {
	return;
}

if ( function_exists( 'is_multisite' ) && is_multisite() ) {
	beardo_ga4_md_delete_owned_network_options();

	$beardo_ga4_site_ids = function_exists( 'get_sites' )
		? get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		)
		: array();

	if ( is_array( $beardo_ga4_site_ids ) && ! empty( $beardo_ga4_site_ids ) && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		foreach ( $beardo_ga4_site_ids as $beardo_ga4_site_id ) {
			switch_to_blog( (int) $beardo_ga4_site_id );
			beardo_ga4_md_delete_owned_options_for_current_site( false );
			beardo_ga4_md_delete_logs_for_current_site();
			restore_current_blog();
		}
	}
} else {
	beardo_ga4_md_delete_owned_options_for_current_site( true );
	beardo_ga4_md_delete_logs_for_current_site();
}
