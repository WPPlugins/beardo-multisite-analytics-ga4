<?php
/**
 * GA4 property-to-site domain matching.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.8.1
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether a GA4 property belongs to the current site.
 *
 * On multisite every subsite shares the network's Google connection, so the
 * property list contains every property that account can see, including
 * other subsites' properties. A site may only use a property that has a web
 * data stream for the site's own domain. This is checked when the property is
 * saved AND every time a report runs, so a property saved before this check
 * existed is also held to it.
 *
 * Single-site installs use the same rule, so an account with many properties
 * only offers the one for this site. A staging or local copy whose domain has
 * no web stream can add hosts with beardo_ga4_site_hosts, or turn the check
 * off with beardo_ga4_require_domain_match.
 *
 * @since 1.8.1
 */
class Beardo_GA4_Domain_Match {

	/**
	 * Option holding the per-property web stream hostname map.
	 *
	 * @var string
	 */
	const DOMAINS_OPTION = 'beardo_ga4_property_web_domains';

	/**
	 * Whether properties must match the site's domain.
	 *
	 * @return bool
	 */
	public static function is_enforced() {
		/**
		 * Filters whether GA4 properties must match the site's domain.
		 *
		 * @since 1.8.1
		 * @param bool $enforced Default true.
		 */
		return (bool) apply_filters( 'beardo_ga4_require_domain_match', true );
	}

	/**
	 * Whether the current site may use a property.
	 *
	 * @param string $property_id Canonical numeric property ID.
	 * @return bool
	 */
	public static function property_matches_site( $property_id ) {
		$property_id = is_scalar( $property_id ) ? trim( (string) $property_id ) : '';
		$matches     = true;

		if ( self::is_enforced() ) {
			$matches = '' !== $property_id
				&& array() !== array_intersect( self::property_hosts( $property_id ), self::site_hosts() );
		}

		/**
		 * Filters whether the current site may use a GA4 property.
		 *
		 * @since 1.8.1
		 * @param bool   $matches     Whether the property's web streams match the site.
		 * @param string $property_id GA4 property ID.
		 * @param int    $blog_id     Current blog ID.
		 */
		return (bool) apply_filters( 'beardo_ga4_property_allowed_for_site', $matches, $property_id, get_current_blog_id() );
	}

	/**
	 * Whether the property's web stream domains are known yet.
	 *
	 * @param string $property_id Canonical numeric property ID.
	 * @return bool
	 */
	public static function has_known_domains( $property_id ) {
		return array() !== self::property_hosts( (string) $property_id );
	}

	/**
	 * Whether the property's web streams have been looked up at all (a
	 * property with no web streams is looked up but has no domains).
	 *
	 * @param string $property_id Canonical numeric property ID.
	 * @return bool
	 */
	public static function has_fetched_domains( $property_id ) {
		$map = Beardo_GA4_Options::get_global( self::DOMAINS_OPTION, array() );
		return is_array( $map ) && array_key_exists( (string) $property_id, $map );
	}

	/**
	 * Normalised hostnames of the current site.
	 *
	 * @return string[]
	 */
	public static function site_hosts() {
		$hosts = array_filter(
			array(
				self::normalize_host( home_url() ),
				self::normalize_host( site_url() ),
			)
		);

		/**
		 * Filters the hostnames a GA4 property may match for the current site,
		 * e.g. to add mapped or alternate domains.
		 *
		 * @since 1.8.1
		 * @param string[] $hosts Normalised hostnames.
		 */
		$hosts = (array) apply_filters( 'beardo_ga4_site_hosts', array_values( array_unique( $hosts ) ) );

		return array_values( array_unique( array_filter( array_map( array( __CLASS__, 'normalize_host' ), $hosts ) ) ) );
	}

	/**
	 * Normalised web stream hostnames recorded for a property.
	 *
	 * @param string $property_id Canonical numeric property ID.
	 * @return string[]
	 */
	public static function property_hosts( $property_id ) {
		$map     = Beardo_GA4_Options::get_global( self::DOMAINS_OPTION, array() );
		$domains = ( is_array( $map ) && isset( $map[ $property_id ] ) && is_array( $map[ $property_id ] ) ) ? $map[ $property_id ] : array();

		return array_values( array_unique( array_filter( array_map( array( __CLASS__, 'normalize_host' ), $domains ) ) ) );
	}

	/**
	 * Reduce a URL or hostname to a comparable host: lower case, no scheme,
	 * port, path or leading "www.".
	 *
	 * @param mixed $value URL or hostname.
	 * @return string
	 */
	public static function normalize_host( $value ) {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		if ( '' !== $value && false === strpos( $value, '://' ) ) {
			$value = '//' . $value;
		}

		$host = '' !== $value ? wp_parse_url( $value, PHP_URL_HOST ) : '';
		$host = is_string( $host ) ? rtrim( $host, '.' ) : '';

		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Message shown when a property has no web stream for this site.
	 *
	 * @return string
	 */
	public static function mismatch_message() {
		return sprintf(
			/* translators: 1: this site's domain, 2: what to do after adding the stream. */
			__( 'This GA4 property does not have a web data stream for %1$s. Set up this domain in Google Analytics first (Admin → Data streams → Add stream → Web), then %2$s', 'beardo-multisite-analytics-ga4' ),
			self::primary_host(),
			self::after_setup_instruction()
		);
	}

	/**
	 * Message shown when no property on the account matches this site.
	 *
	 * @return string
	 */
	public static function no_match_message() {
		return sprintf(
			/* translators: 1: this site's domain, 2: what to do after adding the stream. */
			__( 'No GA4 property on the connected Google account has a web data stream for %1$s. Set up this domain in Google Analytics first (Admin → Data streams → Add stream → Web), then %2$s', 'beardo-multisite-analytics-ga4' ),
			self::primary_host(),
			self::after_setup_instruction()
		);
	}

	/**
	 * First normalised host of the current site.
	 *
	 * @return string
	 */
	private static function primary_host() {
		$hosts = self::site_hosts();
		return isset( $hosts[0] ) ? $hosts[0] : '';
	}

	/**
	 * Next step once the web stream exists.
	 *
	 * @return string
	 */
	private static function after_setup_instruction() {
		return is_multisite()
			? __( 'ask your network administrator to sync property domains and select the property again.', 'beardo-multisite-analytics-ga4' )
			: __( 'click Re-sync and select the property again.', 'beardo-multisite-analytics-ga4' );
	}
}
