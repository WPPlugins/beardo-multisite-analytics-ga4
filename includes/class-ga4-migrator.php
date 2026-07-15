<?php
/**
 * Beardo GA4 data migrator.
 *
 * One-time migration of options and scheduled events stored under the
 * pre-1.7.0 "ga4_" naming to the plugin-unique "beardo_ga4_" prefix. The
 * routine is idempotent and gated by a stored schema version.
 *
 * The slug changed at 1.7.0, so moving from a pre-1.7.0 build is always a
 * side-by-side install (not an in-place update). Migration is therefore
 * NON-DESTRUCTIVE: it copies legacy values to the new keys and leaves the
 * legacy keys in place so the older build keeps working and the move is
 * reversible. Legacy keys are removed by uninstall.php.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.7.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beardo_GA4_Migrator {
	/**
	 * Option storing the schema version for global (network) data.
	 *
	 * @var string
	 */
	const GLOBAL_VERSION_OPTION = 'beardo_ga4_db_version';

	/**
	 * Option storing the schema version for per-site data (multisite).
	 *
	 * @var string
	 */
	const SITE_VERSION_OPTION = 'beardo_ga4_site_db_version';

	/**
	 * Sentinel distinguishing "option absent" from a stored false/empty value.
	 *
	 * @var string
	 */
	const ABSENT = "\0beardo_ga4_absent\0";

	/**
	 * Current cron hook name.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'beardo_ga4_cleanup_logs';

	/**
	 * Migrate global (network) data, once per install.
	 *
	 * On single-site it also migrates the per-site options, which share the
	 * options table.
	 *
	 * @since 1.7.0
	 * @param string $version Target plugin version.
	 * @return void
	 */
	public static function maybe_migrate_global( $version ) {
		$installed = (string) Beardo_GA4_Options::get_global( self::GLOBAL_VERSION_OPTION, '' );
		if ( version_compare( $installed, (string) $version, '>=' ) ) {
			return;
		}

		self::migrate_global_options();

		if ( ! is_multisite() ) {
			self::migrate_site_options();
		}

		self::migrate_cron();

		Beardo_GA4_Options::update_global( self::GLOBAL_VERSION_OPTION, (string) $version );
	}

	/**
	 * Migrate the current site's per-site data on multisite, once per blog.
	 *
	 * @since 1.7.0
	 * @param string $version Target plugin version.
	 * @return void
	 */
	public static function maybe_migrate_site( $version ) {
		if ( ! is_multisite() ) {
			return;
		}

		$installed = (string) get_option( self::SITE_VERSION_OPTION, '' );
		if ( version_compare( $installed, (string) $version, '>=' ) ) {
			return;
		}

		self::migrate_site_options();
		update_option( self::SITE_VERSION_OPTION, (string) $version );
	}

	/**
	 * Copy global options from the legacy "ga4_" keys to the "beardo_ga4_" keys.
	 *
	 * @since 1.7.0
	 * @return void
	 */
	private static function migrate_global_options() {
		$plain_suffixes = array(
			'cache_duration',
			'enable_logging',
			'keep_data_on_uninstall',
			'network_error_emails',
			'network_properties',
			'network_properties_last_sync',
			'property_web_domains',
			'network_token_expires',
			'network_admin_notices',
		);

		foreach ( $plain_suffixes as $suffix ) {
			self::migrate_global_value( 'ga4_' . $suffix, 'beardo_ga4_' . $suffix );
		}

		// Encrypted values are bound to their option key (used as the crypto
		// context), so they must be decrypted under the old key and re-encrypted
		// under the new one. Tokens fall back to legacy ciphertext; config
		// secrets fall back to plaintext.
		self::migrate_encrypted_global( 'ga4_network_access_token', 'beardo_ga4_network_access_token', false );
		self::migrate_encrypted_global( 'ga4_network_refresh_token', 'beardo_ga4_network_refresh_token', false );
		self::migrate_encrypted_global( 'ga4_network_client_id', 'beardo_ga4_network_client_id', true );
		self::migrate_encrypted_global( 'ga4_network_client_secret', 'beardo_ga4_network_client_secret', true );
	}

	/**
	 * Copy a single global option value, preserving false/empty stored values.
	 *
	 * Non-destructive: the legacy key is left in place so a still-installed
	 * pre-1.7.0 build keeps working and the move is reversible. Legacy keys are
	 * removed by uninstall.php, not here.
	 *
	 * @since 1.7.0
	 * @param string $old_key Legacy option key.
	 * @param string $new_key New option key.
	 * @return void
	 */
	private static function migrate_global_value( $old_key, $new_key ) {
		if ( self::ABSENT !== Beardo_GA4_Options::get_global( $new_key, self::ABSENT ) ) {
			return;
		}

		$value = Beardo_GA4_Options::get_global( $old_key, self::ABSENT );
		if ( self::ABSENT !== $value ) {
			Beardo_GA4_Options::update_global( $new_key, $value );
		}
	}

	/**
	 * Re-key an encrypted global value to a new option key (and crypto context).
	 *
	 * @since 1.7.0
	 * @param string $old_key         Legacy option key.
	 * @param string $new_key         New option key.
	 * @param bool   $allow_plaintext Whether a non-envelope legacy value is plaintext.
	 * @return void
	 */
	private static function migrate_encrypted_global( $old_key, $new_key, $allow_plaintext ) {
		$stored = '';
		if ( self::ABSENT === Beardo_GA4_Options::get_global( $new_key, self::ABSENT ) ) {
			$stored = (string) Beardo_GA4_Options::get_global( $old_key, '' );
		}

		if ( '' === $stored ) {
			return;
		}

		$plaintext    = Beardo_GA4_Crypto::decrypt( $stored, $old_key, $allow_plaintext );
		$re_encrypted = ( '' === $plaintext ) ? '' : Beardo_GA4_Crypto::encrypt( $plaintext, $new_key );

		// Non-destructive: write the re-keyed copy and leave the legacy value in
		// place (also left untouched on a failed decrypt, for recovery).
		if ( '' !== $re_encrypted ) {
			Beardo_GA4_Options::update_global( $new_key, $re_encrypted );
		}
	}

	/**
	 * Copy the current site's per-site options to the new keys.
	 *
	 * Non-destructive: legacy keys are left in place (removed by uninstall.php).
	 *
	 * @since 1.7.0
	 * @return void
	 */
	private static function migrate_site_options() {
		$suffixes = array( 'property_id', 'property_name', 'last_sync', 'dashboard_errors' );

		foreach ( $suffixes as $suffix ) {
			$old_key = 'ga4_' . $suffix;
			$new_key = 'beardo_ga4_' . $suffix;

			if ( self::ABSENT !== get_option( $new_key, self::ABSENT ) ) {
				continue;
			}

			$value = get_option( $old_key, self::ABSENT );
			if ( self::ABSENT !== $value ) {
				update_option( $new_key, $value );
			}
		}
	}

	/**
	 * Ensure the daily cleanup cron is scheduled under the current hook name.
	 *
	 * The legacy hook is left alone: a still-installed pre-1.7.0 build owns it,
	 * and that build's own deactivation clears it.
	 *
	 * @since 1.7.0
	 * @return void
	 */
	private static function migrate_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}
}
