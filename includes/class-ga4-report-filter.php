<?php
/**
 * GA4 report hostname filter.
 *
 * Restricts Data API reports to a property's real hostnames so GA4 ghost /
 * referral spam (fake hits carrying a foreign or blank hostname) is excluded
 * from every dashboard report at the source.
 *
 * Note: this filter only helps against ghost spam that uses a fake hostname.
 * Measurement Protocol spam that spoofs a real hostname (same hostName as
 * legitimate traffic but a fake pageTitle) cannot be distinguished at the
 * hostName dimension level; use Measurement Protocol API secrets in GA4 to
 * prevent those hits from being recorded.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.7.2
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beardo_GA4_Report_Filter {
	/**
	 * Option holding the per-property hostname map.
	 *
	 * @var string
	 */
	const DOMAINS_OPTION = 'beardo_ga4_property_web_domains';

	/**
	 * Add a hostName allowlist filter to a report request.
	 *
	 * The allowlist is the property's synced web domains (fetched from GA4, so
	 * they match what GA4 records as hostName). Applied only when those domains
	 * are known, so a property whose domains are not synced is never blanked
	 * out. Extendable/disable-able via the filter hooks below.
	 *
	 * @since 1.7.2
	 * @param mixed  $request_body Report request body.
	 * @param string $property_id  Approved GA4 property ID.
	 * @return array
	 */
	public static function apply( $request_body, $property_id ) {
		$request_body = is_array( $request_body ) ? $request_body : array();

		/**
		 * Filters whether to apply the hostname (ghost-spam) filter to reports.
		 *
		 * @since 1.7.2
		 * @param bool   $enabled     Whether the filter is applied.
		 * @param string $property_id GA4 property ID.
		 */
		if ( ! apply_filters( 'beardo_ga4_enable_report_hostname_filter', true, $property_id ) ) {
			return $request_body;
		}

		$hostnames = self::get_report_hostnames( $property_id );
		if ( empty( $hostnames ) ) {
			return $request_body;
		}

		$host_filter = array(
			'filter' => array(
				'fieldName'    => 'hostName',
				'inListFilter' => array(
					'values'        => $hostnames,
					'caseSensitive' => false,
				),
			),
		);

		$existing = isset( $request_body['dimensionFilter'] ) ? $request_body['dimensionFilter'] : null;

		$request_body['dimensionFilter'] = self::combine_dimension_filters( $existing, $host_filter );

		return $request_body;
	}

	/**
	 * Combine an existing dimension filter with the hostname filter via AND.
	 *
	 * @since 1.7.2
	 * @param mixed $existing    Existing dimensionFilter expression, if any.
	 * @param array $host_filter Hostname filter expression.
	 * @return array
	 */
	private static function combine_dimension_filters( $existing, $host_filter ) {
		if ( ! is_array( $existing ) || empty( $existing ) ) {
			return $host_filter;
		}

		return array(
			'andGroup' => array(
				'expressions' => array( $existing, $host_filter ),
			),
		);
	}

	/**
	 * Resolve the legitimate hostnames for a property's reports.
	 *
	 * @since 1.7.2
	 * @param string $property_id GA4 property ID.
	 * @return string[] Normalized hostnames (empty disables filtering).
	 */
	private static function get_report_hostnames( $property_id ) {
		$map   = Beardo_GA4_Options::get_global( self::DOMAINS_OPTION, array() );
		$map   = is_array( $map ) ? $map : array();
		$hosts = isset( $map[ $property_id ] ) && is_array( $map[ $property_id ] ) ? $map[ $property_id ] : array();

		$hosts = self::expand_host_variants( $hosts );

		/**
		 * Filters the hostnames treated as legitimate for a property's reports.
		 *
		 * Return an empty array to disable hostname filtering for this property;
		 * add entries to allow extra hostnames (e.g. staging domains).
		 *
		 * @since 1.7.2
		 * @param string[] $hosts       Known hostnames for the property.
		 * @param string   $property_id GA4 property ID.
		 */
		$hosts = apply_filters( 'beardo_ga4_report_hostnames', $hosts, $property_id );

		return self::normalize_hostnames( $hosts );
	}

	/**
	 * Add the www/non-www counterpart for each host to avoid dropping real traffic.
	 *
	 * @since 1.7.2
	 * @param mixed $hosts Hostnames.
	 * @return string[]
	 */
	private static function expand_host_variants( $hosts ) {
		if ( ! is_array( $hosts ) ) {
			return array();
		}

		$expanded = array();
		foreach ( $hosts as $host ) {
			$host = is_string( $host ) ? strtolower( trim( $host ) ) : '';
			if ( '' === $host ) {
				continue;
			}

			$expanded[] = $host;
			$expanded[] = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : 'www.' . $host;
		}

		return $expanded;
	}

	/**
	 * Lowercase, trim, and de-duplicate a list of hostnames.
	 *
	 * @since 1.7.2
	 * @param mixed $hosts Hostnames.
	 * @return string[]
	 */
	private static function normalize_hostnames( $hosts ) {
		if ( ! is_array( $hosts ) ) {
			return array();
		}

		$clean = array();
		foreach ( $hosts as $host ) {
			$host = is_string( $host ) ? strtolower( trim( $host ) ) : '';
			if ( '' !== $host ) {
				$clean[ $host ] = $host;
			}
		}

		return array_values( $clean );
	}
}
