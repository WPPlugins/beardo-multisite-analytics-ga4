<?php
/**
 * GA4 Cache management class.
 *
 * Handles caching of analytics data using WordPress Transients API.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GA4 Cache class.
 *
 * @since 1.0.0
 */
class Beardo_GA4_Cache {

	/**
	 * Cache key prefix.
	 *
	 * @var string
	 */
	const CACHE_PREFIX = 'beardo_ga4_stats_';

	/**
	 * Default cache duration in hours.
	 *
	 * @var int
	 */
	const DEFAULT_CACHE_DURATION = 12;

	/**
	 * Get known date ranges used for caching.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	private function get_known_date_ranges() {
		return array( '7days', '30days', '90days' );
	}

	/**
	 * Get known data types used for caching.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	private function get_known_data_types() {
		return array( 'overview', 'trend', 'pages', 'sources', 'devices', 'os' );
	}

	/**
	 * Get all cache keys for a blog.
	 *
	 * @since 1.1.0
	 * @param int $blog_id Blog ID.
	 * @return string[]
	 */
	private function get_all_cache_keys_for_blog( $blog_id ) {
		$keys = array();
		foreach ( $this->get_known_date_ranges() as $date_range ) {
			foreach ( $this->get_known_data_types() as $data_type ) {
				$keys[] = $this->get_cache_key( $blog_id, $date_range, $data_type );
			}
		}
		return $keys;
	}

	/**
	 * Get cached analytics data.
	 *
	 * @since 1.0.0
	 * @param int    $blog_id     Blog ID.
	 * @param string $date_range  Date range identifier.
	 * @param string $data_type   Type of data (overview, trend, pages, sources).
	 * @return array{data:array,cached_at:int,expires_at:int}|false Cached data or false if not found.
	 */
	public function get( $blog_id, $date_range, $data_type = 'overview' ) {
		$cache_key = $this->get_cache_key( $blog_id, $date_range, $data_type );
		$result    = false;

		$cached_data = get_transient( $cache_key );
		$property_id = $this->normalize_cache_property_id( $this->get_option_for_blog( $blog_id, 'beardo_ga4_property_id', '' ) );

		if (
			is_array( $cached_data )
			&& '' !== $property_id
			&& isset( $cached_data['data'], $cached_data['property_id'], $cached_data['cached_at'], $cached_data['expires_at'] )
			&& is_array( $cached_data['data'] )
			&& $property_id === $this->normalize_cache_property_id( $cached_data['property_id'] )
		) {
			$result = array(
				'data'       => $cached_data['data'],
				'cached_at'  => (int) $cached_data['cached_at'],
				'expires_at' => (int) $cached_data['expires_at'],
			);
		}

		return $result;
	}

	/**
	 * Set cached analytics data.
	 *
	 * @since 1.0.0
	 * @param int    $blog_id     Blog ID.
	 * @param string $date_range  Date range identifier.
	 * @param string $data_type   Type of data (overview, trend, pages, sources).
	 * @param array  $data        Data to cache.
	 * @return bool True on success, false on failure.
	 */
	public function set( $blog_id, $date_range, $data_type, $data ) {
		$result      = false;
		$property_id = $this->normalize_cache_property_id( $this->get_option_for_blog( $blog_id, 'beardo_ga4_property_id', '' ) );

		if ( '' !== $property_id ) {
			$cache_key  = $this->get_cache_key( $blog_id, $date_range, $data_type );
			$duration   = $this->get_cache_duration();
			$cache_data = array(
				'data'        => $data,
				'property_id' => $property_id,
				'cached_at'   => time(),
				'expires_at'  => time() + $duration,
			);

			$result = set_transient( $cache_key, $cache_data, $duration );
		}

		return $result;
	}

	/**
	 * Delete cached data for a specific blog and parameters.
	 *
	 * @since 1.0.0
	 * @param int         $blog_id     Blog ID.
	 * @param string|null $date_range  Date range identifier (null to delete all).
	 * @param string|null $data_type   Type of data (null to delete all).
	 * @return bool True on success.
	 */
	public function delete( $blog_id, $date_range = null, $data_type = null ) {
		if ( null === $date_range || null === $data_type ) {
			// Delete all cache for this blog.
			$this->delete_blog_cache( $blog_id );
			return true;
		}

		$cache_key = $this->get_cache_key( $blog_id, $date_range, $data_type );
		return delete_transient( $cache_key );
	}

	/**
	 * Delete all cached data for a blog.
	 *
	 * @since 1.0.0
	 * @param int $blog_id Blog ID.
	 */
	public function delete_blog_cache( $blog_id ) {
		foreach ( $this->get_all_cache_keys_for_blog( (int) $blog_id ) as $cache_key ) {
			delete_transient( $cache_key );
		}
	}

	/**
	 * Delete all cached data across all blogs.
	 *
	 * @since 1.0.0
	 */
	public function delete_all_cache() {
		if ( is_multisite() ) {
			$site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
			foreach ( $site_ids as $site_id ) {
				$this->delete_blog_cache( (int) $site_id );
			}
			return;
		}

		$this->delete_blog_cache( (int) get_current_blog_id() );
	}

	/**
	 * Get cache statistics for a blog.
	 *
	 * @since 1.0.0
	 * @param int $blog_id Blog ID.
	 * @return array Cache statistics.
	 */
	public function get_cache_stats( $blog_id ) {
		$cached_items = 0;
		foreach ( $this->get_known_date_ranges() as $date_range ) {
			foreach ( $this->get_known_data_types() as $data_type ) {
				if ( false !== $this->get( $blog_id, $date_range, $data_type ) ) {
					$cached_items++;
				}
			}
		}

		// Get last sync time from option.
		$last_sync = $this->get_option_for_blog( $blog_id, 'beardo_ga4_last_sync', 0 );

		return array(
			'cached_items' => (int) $cached_items,
			'last_sync'    => $last_sync,
			'last_sync_formatted' => $last_sync ? human_time_diff( $last_sync, time() ) . ' ' . __( 'ago', 'beardo-multisite-analytics-ga4' ) : __( 'Never', 'beardo-multisite-analytics-ga4' ),
		);
	}

	/**
	 * Update last sync time for a blog.
	 *
	 * @since 1.0.0
	 * @param int $blog_id Blog ID.
	 */
	public function update_last_sync( $blog_id ) {
		$this->update_option_for_blog( $blog_id, 'beardo_ga4_last_sync', time() );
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
	 * Normalize a property ID for cache metadata comparison.
	 *
	 * @since 1.5.2
	 * @param mixed $property_id Property ID.
	 * @return string
	 */
	private function normalize_cache_property_id( $property_id ) {
		$normalized = '';
		if ( is_scalar( $property_id ) ) {
			$normalized = trim( (string) $property_id );
		}

		return $normalized;
	}

	/**
	 * Generate cache key.
	 *
	 * @since 1.0.0
	 * @param int    $blog_id     Blog ID.
	 * @param string $date_range  Date range identifier.
	 * @param string $data_type   Type of data.
	 * @return string Cache key.
	 */
	private function get_cache_key( $blog_id, $date_range, $data_type ) {
		// Create hash from date range to keep key short.
		$range_hash = substr( hash( 'sha256', $date_range ), 0, 32 );

		return self::CACHE_PREFIX . $blog_id . '_' . $data_type . '_' . $range_hash;
	}

	/**
	 * Get cache duration in seconds.
	 *
	 * @since 1.0.0
	 * @return int Cache duration in seconds.
	 */
	private function get_cache_duration() {
		$hours = Beardo_GA4_Options::get_global( 'beardo_ga4_cache_duration', self::DEFAULT_CACHE_DURATION );
		$hours = intval( $hours );

		// Ensure valid duration (min 1 hour, max 48 hours).
		if ( $hours < 1 ) {
			$hours = 1;
		} elseif ( $hours > 48 ) {
			$hours = 48;
		}

		return $hours * HOUR_IN_SECONDS;
	}

	/**
	 * Check if cache is valid (not expired).
	 *
	 * @since 1.0.0
	 * @param int    $blog_id     Blog ID.
	 * @param string $date_range  Date range identifier.
	 * @param string $data_type   Type of data.
	 * @return bool True if cache is valid.
	 */
	public function is_valid( $blog_id, $date_range, $data_type = 'overview' ) {
		$is_valid    = false;
		$cached_data = $this->get( $blog_id, $date_range, $data_type );

		if ( false !== $cached_data ) {
			$is_valid = time() < $cached_data['expires_at'];
		}

		return $is_valid;
	}

	/**
	 * Get cached data with metadata.
	 *
	 * @since 1.0.0
	 * @param int    $blog_id     Blog ID.
	 * @param string $date_range  Date range identifier.
	 * @param string $data_type   Type of data.
	 * @return array{data:array,cached_at:int,expires_at:int,age:int}|false Array with data and metadata, or false.
	 */
	public function get_with_metadata( $blog_id, $date_range, $data_type = 'overview' ) {
		$cached_data = $this->get( $blog_id, $date_range, $data_type );

		if ( false === $cached_data ) {
			return false;
		}

		return array(
			'data'       => $cached_data['data'],
			'cached_at'  => $cached_data['cached_at'],
			'expires_at' => $cached_data['expires_at'],
			'age'        => time() - $cached_data['cached_at'],
		);
	}

	/**
	 * Clean up expired transients (manual cleanup).
	 *
	 * @since 1.0.0
	 */
	public function cleanup_expired() {
		$now   = time();
		$count = 0;

		$blog_ids = array( (int) get_current_blog_id() );
		if ( is_multisite() ) {
			$blog_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		}

		foreach ( $blog_ids as $blog_id ) {
			foreach ( $this->get_all_cache_keys_for_blog( (int) $blog_id ) as $cache_key ) {
				$cached = get_transient( $cache_key );
				if ( false === $cached || ! is_array( $cached ) ) {
					continue;
				}

				if ( isset( $cached['expires_at'] ) && (int) $cached['expires_at'] > 0 && $now >= (int) $cached['expires_at'] && delete_transient( $cache_key ) ) {
					$count++;
				}
			}
		}

		return $count;
	}

	/**
	 * Get cache size (approximate).
	 *
	 * @since 1.0.0
	 * @return array Cache size information.
	 */
	public function get_cache_size() {
		$count = 0;
		$size  = 0;

		$blog_ids = array( (int) get_current_blog_id() );
		if ( is_multisite() ) {
			$blog_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		}

		foreach ( $blog_ids as $blog_id ) {
			foreach ( $this->get_all_cache_keys_for_blog( (int) $blog_id ) as $cache_key ) {
				$cached = get_transient( $cache_key );
				if ( false === $cached ) {
					continue;
				}

				$count++;
				$serialized = maybe_serialize( $cached );
				if ( is_string( $serialized ) ) {
					$size += strlen( $serialized );
				}
			}
		}

		return array(
			'count'          => (int) $count,
			'size_bytes'     => (int) $size,
			'size_formatted' => size_format( (int) $size, 2 ),
		);
	}

	/**
	 * Warm up cache for a blog (pre-fetch common data).
	 *
	 * @since 1.0.0
	 * @param int      $blog_id Blog ID.
	 * @param Beardo_GA4_API  $api     API instance.
	 * @return bool|WP_Error True on success, error on failure.
	 */
	public function warmup( $blog_id, $api ) {
		// Get property ID for this blog.
		$property_id = $this->get_option_for_blog( $blog_id, 'beardo_ga4_property_id' );

		if ( empty( $property_id ) ) {
			return new WP_Error(
				'no_property',
				__( 'No GA4 property configured for this site.', 'beardo-multisite-analytics-ga4' )
			);
		}

		// Define common date ranges to pre-fetch.
		$date_ranges = array(
			'7days'  => array( '7daysAgo', 'today' ),
			'30days' => array( '30daysAgo', 'today' ),
			'90days' => array( '90daysAgo', 'today' ),
		);

		$success = true;

		foreach ( $date_ranges as $range_key => $range ) {
			// Fetch overview data.
			$overview = $api->get_overview_data( $property_id, $range[0], $range[1] );
			if ( ! is_wp_error( $overview ) ) {
				$this->set( $blog_id, $range_key, 'overview', $overview );
			} else {
				$success = false;
			}

			// Fetch traffic trend.
			$trend = $api->get_traffic_trend( $property_id, $range[0], $range[1] );
			if ( ! is_wp_error( $trend ) ) {
				$this->set( $blog_id, $range_key, 'trend', $trend );
			}

			// Fetch top pages.
			$pages = $api->get_top_pages( $property_id, $range[0], $range[1] );
			if ( ! is_wp_error( $pages ) ) {
				$this->set( $blog_id, $range_key, 'pages', $pages );
			}

			// Fetch traffic sources.
			$sources = $api->get_traffic_sources( $property_id, $range[0], $range[1] );
			if ( ! is_wp_error( $sources ) ) {
				$this->set( $blog_id, $range_key, 'sources', $sources );
			}
		}

		// Update last sync time.
		$this->update_last_sync( $blog_id );

		return $success;
	}
}
