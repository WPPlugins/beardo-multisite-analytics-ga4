<?php
/**
 * Legacy OAuth callback (removed).
 *
 * This plugin supports OAuth callbacks ONLY via WordPress admin-post routing:
 * `wp-admin/admin-post.php?action=beardo_ga4_oauth_callback`
 *
 * @package Beardo_GA4_Multisite_Dashboard
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

wp_die(
	esc_html__( 'This OAuth callback endpoint is no longer supported. Please use the admin-post callback URL shown in the plugin settings.', 'beardo-multisite-analytics-ga4' ),
	esc_html__( 'GA4 Analytics', 'beardo-multisite-analytics-ga4' ),
	array( 'response' => 410 )
);
