<?php
/**
 * GA4 API wrapper class.
 *
 * Handles OAuth authentication and Google Analytics 4 Data API requests.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GA4 API class.
 *
 * @since 1.0.0
 */
class Beardo_GA4_API {

	/**
	 * OAuth state transient key prefix.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const OAUTH_STATE_TRANSIENT_PREFIX = 'beardo_ga4_oauth_state_';

	/**
	 * Seconds to wait before re-attempting a failed property-domains fetch.
	 *
	 * @since 1.7.2
	 * @var int
	 */
	private const DOMAINS_RETRY_TTL = 3600;

	/**
	 * Google OAuth authorization endpoint.
	 *
	 * @var string
	 */
	const OAUTH_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

	/**
	 * Google OAuth token endpoint.
	 *
	 * @var string
	 */
	const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';

	/**
	 * Google Analytics Data API base URL.
	 *
	 * @var string
	 */
	const API_BASE_URL = 'https://analyticsdata.googleapis.com/v1beta';

	/**
	 * JSON content type header value.
	 *
	 * @var string
	 */
	private const JSON_CONTENT_TYPE = 'application/json';

	/**
	 * Bearer token prefix.
	 *
	 * @var string
	 */
	private const BEARER_PREFIX = 'Bearer ';

	/**
	 * Google Analytics Admin API base URL.
	 *
	 * @var string
	 */
	const ADMIN_API_BASE_URL = 'https://analyticsadmin.googleapis.com/v1beta';

	/**
	 * Required OAuth scope.
	 *
	 * @var string
	 */
	const OAUTH_SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

	/**
	 * Option storing the most recent property sync failure.
	 *
	 * @var string
	 */
	const PROPERTIES_LAST_ERROR_OPTION = 'beardo_ga4_properties_last_error';

	/**
	 * Maximum stored length for a persisted sync error message.
	 *
	 * @var int
	 */
	private const PROPERTIES_ERROR_MESSAGE_MAX_LENGTH = 500;

	/**
	 * Error handler instance.
	 *
	 * @var Beardo_GA4_Error_Handler
	 */
	private $error_handler;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Beardo_GA4_Error_Handler $error_handler Error handler instance.
	 */
	public function __construct( $error_handler ) {
		$this->error_handler = $error_handler;
	}

	/**
	 * Get OAuth authorization URL.
	 *
	 * @since 1.0.0
	 * @return string|WP_Error Authorization URL or error.
	 */
	public function get_auth_url() {
		$client_id = $this->get_client_id();

		if ( empty( $client_id ) ) {
			return new WP_Error(
				'missing_client_id',
				__( 'OAuth Client ID is not configured.', 'beardo-multisite-analytics-ga4' )
			);
		}

		$redirect_uri = $this->get_redirect_uri();
		$state_token  = $this->create_oauth_state_token();

		$params = array(
			'client_id'     => $client_id,
			'redirect_uri'  => $redirect_uri,
			'response_type' => 'code',
			'scope'         => self::OAUTH_SCOPE,
			'access_type'   => 'offline',
			'prompt'        => 'consent',
			'state'         => $state_token,
		);

		return add_query_arg( $params, self::OAUTH_AUTH_URL );
	}

	/**
	 * Create and persist a short-lived OAuth state token.
	 *
	 * Using a transient is more reliable than WP nonces for OAuth redirects,
	 * because the user may re-authenticate or the session may change.
	 *
	 * @since 1.0.0
	 * @return string State token.
	 */
	private function create_oauth_state_token() {
		$token   = wp_generate_password( 32, false, false );
		$user_id = get_current_user_id();

		// 15 minutes should cover the consent roundtrip.
		set_site_transient( self::OAUTH_STATE_TRANSIENT_PREFIX . $token, (int) $user_id, 15 * MINUTE_IN_SECONDS );

		return $token;
	}

	/**
	 * Validate and consume an OAuth state token.
	 *
	 * @since 1.0.0
	 * @param string $token   State token.
	 * @param int    $user_id Current user ID.
	 * @return bool True if valid.
	 */
	public function validate_and_consume_oauth_state( $token, $user_id ) {
		$token   = (string) $token;
		$user_id = (int) $user_id;

		if ( '' === $token || $user_id <= 0 ) {
			return false;
		}

		$expected_user_id = (int) get_site_transient( self::OAUTH_STATE_TRANSIENT_PREFIX . $token );
		delete_site_transient( self::OAUTH_STATE_TRANSIENT_PREFIX . $token );

		return $expected_user_id > 0 && $expected_user_id === $user_id;
	}

	/**
	 * Get the OAuth redirect URI for Google Cloud Console.
	 *
	 * @since 1.0.0
	 * @return string Redirect URI.
	 */
	public function get_redirect_uri_for_console() {
		return $this->get_redirect_uri();
	}

	/**
	 * Exchange authorization code for access token.
	 *
	 * @since 1.0.0
	 * @param string $code Authorization code.
	 * @return bool|WP_Error True on success, error on failure.
	 */
	public function exchange_code_for_token( $code ) {
		$result = true;
		$client_id     = $this->get_client_id();
		$client_secret = $this->get_client_secret();

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			$result = new WP_Error(
				'missing_credentials',
				__( 'OAuth credentials are not configured.', 'beardo-multisite-analytics-ga4' )
			);
		} else {
			$body = array(
				'code'          => $code,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => $this->get_redirect_uri(),
				'grant_type'    => 'authorization_code',
			);

			$response = wp_remote_post(
				self::OAUTH_TOKEN_URL,
				array(
					'body'    => $body,
					'timeout' => 30,
				)
			);

			$response_code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
			$response_body = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );

			if ( is_wp_error( $response ) || 200 !== $response_code ) {
				if ( is_wp_error( $response ) ) {
					$error_message = $response->get_error_message();
					$result = $response;
				} else {
					$error_message = isset( $response_body['error_description'] )
						? $response_body['error_description']
						: __( 'Unknown error during token exchange.', 'beardo-multisite-analytics-ga4' );
					$result = new WP_Error( 'token_exchange_failed', $error_message );
				}

				$this->error_handler->log_error(
					'OAuth token exchange failed: ' . $error_message,
					'ERROR'
				);
			} else {
				// Store tokens.
				$this->store_tokens( $response_body );

				// Fetch and cache properties list.
				$this->fetch_properties();

				$this->error_handler->log_error( 'OAuth authentication successful', 'INFO' );
			}
		}

		return $result;
	}

	/**
	 * Refresh access token using refresh token.
	 *
	 * @since 1.0.0
	 * @return bool|WP_Error True on success, error on failure.
	 */
	public function refresh_access_token() {
		$refresh_token = $this->get_refresh_token();
		$client_id     = $this->get_client_id();
		$client_secret = $this->get_client_secret();

		if ( empty( $refresh_token ) || empty( $client_id ) || empty( $client_secret ) ) {
			$error = new WP_Error(
				'missing_refresh_data',
				__( 'Missing refresh token or OAuth credentials.', 'beardo-multisite-analytics-ga4' )
			);

			$this->error_handler->log_error(
				'Token refresh failed: Missing credentials',
				'ERROR'
			);

			$this->error_handler->send_error_notification(
				__( 'Authentication required', 'beardo-multisite-analytics-ga4' ),
				__( 'The plugin could not refresh the GA4 access token because a required credential is missing or unreadable.', 'beardo-multisite-analytics-ga4' ),
				null,
				'missing_refresh_data',
				array(
					__( 'Go to Network Admin → Settings → GA4 Analytics.', 'beardo-multisite-analytics-ga4' ),
					__( 'Verify your OAuth Client ID and Client Secret are saved.', 'beardo-multisite-analytics-ga4' ),
					__( 'Click “Authenticate with Google” and complete the consent flow.', 'beardo-multisite-analytics-ga4' ),
					__( 'If this started after a migration or a salts change, re-authentication is required.', 'beardo-multisite-analytics-ga4' ),
				)
			);

			return $error;
		}

		$body = array(
			'refresh_token' => $refresh_token,
			'client_id'     => $client_id,
			'client_secret' => $client_secret,
			'grant_type'    => 'refresh_token',
		);

		$response = wp_remote_post(
			self::OAUTH_TOKEN_URL,
			array(
				'body'    => $body,
				'timeout' => 30,
			)
		);

		$response_code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
		$response_body = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_wp_error( $response ) || 200 !== $response_code ) {
			if ( is_wp_error( $response ) ) {
				$error_message = $response->get_error_message();
				$event_key     = 'token_refresh_http_error';
				$steps         = array(
					__( 'Confirm your server can make outbound HTTPS requests to Google.', 'beardo-multisite-analytics-ga4' ),
					__( 'Check firewall/WAF rules, DNS, and SSL/TLS settings.', 'beardo-multisite-analytics-ga4' ),
					__( 'After connectivity is restored, the next scheduled refresh should succeed automatically.', 'beardo-multisite-analytics-ga4' ),
				);
			} else {
				$error_message = isset( $response_body['error_description'] )
					? $response_body['error_description']
					: __( 'Unknown error during token refresh.', 'beardo-multisite-analytics-ga4' );
				$google_error  = isset( $response_body['error'] ) ? (string) $response_body['error'] : '';
				$event_key     = 'token_refresh_failed';
				$steps         = array(
					__( 'Go to Network Admin → Settings → GA4 Analytics.', 'beardo-multisite-analytics-ga4' ),
					__( 'Click "Authenticate with Google" and complete the consent flow again.', 'beardo-multisite-analytics-ga4' ),
				);
				if ( 'invalid_grant' === $google_error ) {
					$event_key = 'token_refresh_invalid_grant';
					$steps[]   = __( 'This typically means the refresh token was revoked or expired. Re-authentication is required.', 'beardo-multisite-analytics-ga4' );
				}
			}

			$this->error_handler->log_error(
				'Token refresh failed: ' . $error_message,
				'ERROR'
			);

			$this->error_handler->send_error_notification(
				__( 'Token refresh failed', 'beardo-multisite-analytics-ga4' ),
				$error_message,
				null,
				$event_key,
				$steps
			);

			return is_wp_error( $response ) ? $response : new WP_Error( 'token_refresh_failed', $error_message );
		}

		// Store new access token (refresh token is not returned again).
		$tokens = array(
			'access_token' => $response_body['access_token'],
			'expires_in'   => $response_body['expires_in'],
		);

		$this->store_tokens( $tokens, false );

		$this->error_handler->log_error( 'Access token refreshed successfully', 'INFO' );

		return true;
	}

	/**
	 * Get valid access token, refreshing if necessary.
	 *
	 * @since 1.0.0
	 * @return string|WP_Error Access token or error.
	 */
	public function get_valid_access_token() {
		$access_token = $this->get_access_token();
		$token_expiry = (int) Beardo_GA4_Options::get_global( 'beardo_ga4_network_token_expires', 0 );

		// Check if token is expired or about to expire (5 minute buffer).
		if ( time() >= ( $token_expiry - 300 ) ) {
			$refresh_result = $this->refresh_access_token();

			if ( is_wp_error( $refresh_result ) ) {
				return $refresh_result;
			}

			$access_token = $this->get_access_token();
		}

		if ( empty( $access_token ) ) {
			$settings_location = is_multisite()
				? __( 'Network Admin settings', 'beardo-multisite-analytics-ga4' )
				: __( 'Settings page', 'beardo-multisite-analytics-ga4' );

			return new WP_Error(
				'no_access_token',
				sprintf(
					/* translators: %s: settings location */
					__( 'No valid access token available. Please authenticate in %s.', 'beardo-multisite-analytics-ga4' ),
					esc_html( $settings_location )
				)
			);
		}

		return $access_token;
	}

	/**
	 * Fetch list of available GA4 properties.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Array of properties or error.
	 */
	public function fetch_properties() {
		$access_token = $this->get_valid_access_token();

		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$base_url   = add_query_arg( 'pageSize', 200, self::ADMIN_API_BASE_URL . '/accountSummaries' );
		$page_token = null;
		$properties = array();
		$max_pages  = 20;

		for ( $page = 0; $page < $max_pages; $page++ ) {
			$url = $base_url;
			if ( null !== $page_token && '' !== $page_token ) {
				$url = add_query_arg( 'pageToken', rawurlencode( $page_token ), $url );
			}

			$response = wp_remote_get(
				$url,
				array(
					'headers' => array(
						'Authorization' => self::BEARER_PREFIX . $access_token,
						'Content-Type'  => self::JSON_CONTENT_TYPE,
					),
					'timeout' => 30,
				)
			);

			$response_code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
			$response_body = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );

			if ( is_wp_error( $response ) || 200 !== $response_code ) {
				$error_message = $this->get_response_error_message(
					$response,
					$response_body,
					array( 'error', 'message' ),
					__( 'Unknown error fetching properties.', 'beardo-multisite-analytics-ga4' )
				);

				$reason = $this->classify_properties_error( $response, $response_code, $response_body );
				$this->persist_properties_error( $reason, $error_message );

				$this->error_handler->log_error(
					'Failed to fetch properties: ' . $error_message,
					'ERROR'
				);

				return is_wp_error( $response ) ? $response : new WP_Error( 'fetch_properties_failed', $error_message, array( 'reason' => $reason ) );
			}

			$account_summaries = isset( $response_body['accountSummaries'] ) && is_array( $response_body['accountSummaries'] )
				? $response_body['accountSummaries']
				: array();

			foreach ( $account_summaries as $account ) {
				if ( is_array( $account ) ) {
					$account_name       = isset( $account['displayName'] ) && is_scalar( $account['displayName'] ) ? (string) $account['displayName'] : '';
					$property_summaries = isset( $account['propertySummaries'] ) && is_array( $account['propertySummaries'] )
						? $account['propertySummaries']
						: array();

					foreach ( $property_summaries as $property ) {
						if ( is_array( $property ) ) {
							$property_id = $this->get_property_id_from_summary( $property );

							if ( '' !== $property_id ) {
								$properties[] = array(
									'id'           => $property_id,
									'name'         => isset( $property['displayName'] ) && is_scalar( $property['displayName'] ) ? (string) $property['displayName'] : '',
									'account_name' => $account_name,
								);
							}
						}
					}
				}
			}

			$next_page_token = isset( $response_body['nextPageToken'] ) && is_scalar( $response_body['nextPageToken'] )
				? trim( (string) $response_body['nextPageToken'] )
				: '';

			// Stop if there are no more pages.
			if ( '' === $next_page_token ) {
				break;
			}

			$page_token = $next_page_token;
		}

		// Store properties as a global option.
		Beardo_GA4_Options::update_global( 'beardo_ga4_network_properties', $properties );
		Beardo_GA4_Options::update_global( 'beardo_ga4_network_properties_last_sync', time() );
		Beardo_GA4_Options::delete_global( 'beardo_ga4_property_web_domains' );
		Beardo_GA4_Options::delete_global( self::PROPERTIES_LAST_ERROR_OPTION );

		$this->error_handler->log_error(
			sprintf( 'Successfully fetched %d properties', count( $properties ) ),
			'INFO'
		);

		return $properties;
	}

	/**
	 * Extract a canonical property ID from an Admin API property summary.
	 *
	 * @since 1.5.2
	 * @param mixed $property Property summary.
	 * @return string
	 */
	private function get_property_id_from_summary( $property ) {
		$property_id = '';

		if ( is_array( $property ) && isset( $property['property'] ) && is_scalar( $property['property'] ) ) {
			$property_name = trim( (string) $property['property'] );

			if ( preg_match( '/^properties\/(\d+)$/', $property_name, $matches ) ) {
				$property_id = $matches[1];
			} elseif ( preg_match( '/^\d+$/', $property_name ) ) {
				$property_id = $property_name;
			}
		}

		return $property_id;
	}

	/**
	 * Classify a failed property fetch into an actionable reason slug.
	 *
	 * Prefers the Google ErrorInfo `reason` detail, then falls back to the RPC
	 * status string and HTTP code.
	 *
	 * @since 1.7.3
	 * @param array|WP_Error $response      HTTP response or WP_Error.
	 * @param int            $response_code HTTP status code.
	 * @param array          $response_body Decoded response body.
	 * @return string One of: transport_error, service_disabled, insufficient_scope, rate_limited, auth_expired, http_error.
	 */
	private function classify_properties_error( $response, $response_code, $response_body ) {
		if ( is_wp_error( $response ) ) {
			return 'transport_error';
		}

		$reason_map = array(
			'SERVICE_DISABLED'                => 'service_disabled',
			'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => 'insufficient_scope',
			'RATE_LIMIT_EXCEEDED'             => 'rate_limited',
		);

		$google_reason = $this->get_google_error_reason( $response_body );
		$status        = $this->get_nested_array_value( $response_body, array( 'error', 'status' ) );
		$status        = is_string( $status ) ? $status : '';

		$reason = 'http_error';
		if ( isset( $reason_map[ $google_reason ] ) ) {
			$reason = $reason_map[ $google_reason ];
		} elseif ( 'RESOURCE_EXHAUSTED' === $status || 429 === $response_code ) {
			$reason = 'rate_limited';
		} elseif ( 'UNAUTHENTICATED' === $status || 401 === $response_code ) {
			$reason = 'auth_expired';
		}

		return $reason;
	}

	/**
	 * Extract the first ErrorInfo reason string from a Google error body.
	 *
	 * @since 1.7.3
	 * @param array $response_body Decoded response body.
	 * @return string
	 */
	private function get_google_error_reason( $response_body ) {
		$details = $this->get_nested_array_value( $response_body, array( 'error', 'details' ) );
		$reason  = '';

		if ( ! is_array( $details ) ) {
			return $reason;
		}

		foreach ( $details as $detail ) {
			if ( is_array( $detail ) && isset( $detail['reason'] ) && is_string( $detail['reason'] ) ) {
				$reason = $detail['reason'];
				break;
			}
		}

		return $reason;
	}

	/**
	 * Persist the most recent property sync failure for admin display.
	 *
	 * Stored unconditionally (not gated on the logging setting) so the settings
	 * screens can explain an empty property list. Only a sanitized, capped
	 * message is stored — never the response body.
	 *
	 * @since 1.7.3
	 * @param string $reason        Reason slug from classify_properties_error().
	 * @param string $error_message Extracted error message.
	 * @return void
	 */
	private function persist_properties_error( $reason, $error_message ) {
		// Strip newlines/control characters explicitly (log-safety, Rule 09).
		$message = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $error_message );
		$message = sanitize_text_field( $message );
		if ( strlen( $message ) > self::PROPERTIES_ERROR_MESSAGE_MAX_LENGTH ) {
			$message = substr( $message, 0, self::PROPERTIES_ERROR_MESSAGE_MAX_LENGTH );
		}

		Beardo_GA4_Options::update_global(
			self::PROPERTIES_LAST_ERROR_OPTION,
			array(
				'reason'    => $reason,
				'message'   => $message,
				'timestamp' => time(),
			)
		);
	}

	/**
	 * Fetch web stream domains for a GA4 property.
	 *
	 * Uses the Admin API dataStreams endpoint and extracts webStreamData.defaultUri.
	 *
	 * @since 1.3.1
	 * @param mixed $property_id GA4 property ID (numeric).
	 * @return string[]|WP_Error Unique list of domains/hosts.
	 */
	public function fetch_property_web_domains( $property_id ) {
		if ( ! is_scalar( $property_id ) ) {
			return new WP_Error( 'invalid_property_id', __( 'Invalid property ID.', 'beardo-multisite-analytics-ga4' ) );
		}

		$property_id = trim( (string) $property_id );
		if ( '' === $property_id || ! preg_match( '/^\d+$/', $property_id ) ) {
			return new WP_Error( 'invalid_property_id', __( 'Invalid property ID.', 'beardo-multisite-analytics-ga4' ) );
		}

		$result = null;

		$access_token = $this->get_valid_access_token();
		if ( is_wp_error( $access_token ) ) {
			$result = $access_token;
		}

		if ( null === $result ) {
			$url = self::ADMIN_API_BASE_URL . '/properties/' . rawurlencode( $property_id ) . '/dataStreams';

			$response = wp_remote_get(
				$url,
				array(
					'headers' => array(
						'Authorization' => self::BEARER_PREFIX . $access_token,
						'Content-Type'  => self::JSON_CONTENT_TYPE,
					),
					'timeout' => 15,
				)
			);

			$response_code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
			$response_body = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );

			if ( is_wp_error( $response ) || 200 !== $response_code ) {
				$error_message = $this->get_response_error_message(
					$response,
					$response_body,
					array( 'error', 'message' ),
					__( 'Unknown error fetching property streams.', 'beardo-multisite-analytics-ga4' )
				);
				$result = is_wp_error( $response ) ? $response : new WP_Error( 'fetch_property_streams_failed', $error_message );
			} else {
				$domains = $this->extract_domains_from_streams( $response_body );
				$domains = array_values( array_unique( array_filter( $domains ) ) );
				sort( $domains, SORT_NATURAL | SORT_FLAG_CASE );
				$result = $domains;
			}
		}

		return $result;
	}

	/**
	 * Ensure a property's real web domains are cached for report filtering.
	 *
	 * Fetches the property's data-stream hostnames from GA4 (the authoritative
	 * source for the hostName dimension) when none are stored yet, so the report
	 * hostname filter works on single-site and domain-mapped installs without a
	 * manual sync. Rate-limited so a failing fetch is retried at most once per
	 * window.
	 *
	 * @since 1.7.2
	 * @param string $property_id Approved GA4 property ID.
	 * @return void
	 */
	public function ensure_property_domains_cached( $property_id ) {
		$map = Beardo_GA4_Options::get_global( 'beardo_ga4_property_web_domains', array() );
		$map = is_array( $map ) ? $map : array();

		if ( isset( $map[ $property_id ] ) && is_array( $map[ $property_id ] ) && ! empty( $map[ $property_id ] ) ) {
			return;
		}

		$retry_key = 'beardo_ga4_domains_try_' . $property_id;
		if ( false !== get_site_transient( $retry_key ) ) {
			return;
		}
		set_site_transient( $retry_key, 1, self::DOMAINS_RETRY_TTL );

		$domains = $this->fetch_property_web_domains( $property_id );
		if ( is_array( $domains ) && ! empty( $domains ) ) {
			$map[ $property_id ] = $domains;
			Beardo_GA4_Options::update_global( 'beardo_ga4_property_web_domains', $map );
		}
	}

	/**
	 * Extract domains from a dataStreams response payload.
	 *
	 * @since 1.3.2
	 * @param array $response_body Decoded response body.
	 * @return string[]
	 */
	private function extract_domains_from_streams( $response_body ) {
		$domains = array();
		$data_streams = isset( $response_body['dataStreams'] ) && is_array( $response_body['dataStreams'] )
			? $response_body['dataStreams']
			: array();

		foreach ( $data_streams as $stream ) {
			$default_uri = $this->get_stream_default_uri( $stream );

			if ( '' === $default_uri ) {
				continue;
			}

			$host = wp_parse_url( $default_uri, PHP_URL_HOST );
			$host = is_string( $host ) ? trim( $host ) : '';
			$domains[] = '' !== $host ? $host : $default_uri;
		}

		return $domains;
	}

	/**
	 * Extract the default URI from a data stream payload.
	 *
	 * @since 1.3.2
	 * @param mixed $stream Stream payload.
	 * @return string
	 */
	private function get_stream_default_uri( $stream ) {
		if ( ! is_array( $stream ) || ! isset( $stream['webStreamData']['defaultUri'] ) ) {
			return '';
		}

		return (string) $stream['webStreamData']['defaultUri'];
	}

	/**
	 * Run analytics report.
	 *
	 * @since 1.0.0
	 * @param string $property_id GA4 property ID.
	 * @param array  $request_body Request body parameters.
	 * @return array|WP_Error Report data or error.
	 */
	public function run_report( $property_id, $request_body ) {
		if ( ! is_scalar( $property_id ) ) {
			return new WP_Error( 'invalid_property_id', __( 'Invalid property ID.', 'beardo-multisite-analytics-ga4' ) );
		}

		$property_id = trim( (string) $property_id );
		if ( '' === $property_id || ! preg_match( '/^\d+$/', $property_id ) ) {
			return new WP_Error( 'invalid_property_id', __( 'Invalid property ID.', 'beardo-multisite-analytics-ga4' ) );
		}

		$property_id = $this->get_approved_report_property_id( $property_id );
		if ( '' === $property_id ) {
			return new WP_Error( 'invalid_property_id', __( 'Invalid property ID.', 'beardo-multisite-analytics-ga4' ) );
		}

		// On multisite the approved list is network-wide; the property must also
		// belong to THIS site. Checked on every report, not only at save time.
		if ( ! $this->property_allowed_for_current_site( $property_id ) ) {
			return new WP_Error( 'property_domain_mismatch', Beardo_GA4_Domain_Match::mismatch_message() );
		}

		// Restrict every report to the property's real hostnames so GA4 ghost /
		// referral spam (fake hits carrying a foreign hostname) is excluded.
		$request_body = Beardo_GA4_Report_Filter::apply( $request_body, $property_id );

		$access_token = $this->get_valid_access_token();

		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$url = self::API_BASE_URL . '/properties/' . rawurlencode( $property_id ) . ':runReport';

		$response = wp_remote_post(
			$url,
			array(
				'headers' => array(
					'Authorization' => self::BEARER_PREFIX . $access_token,
					'Content-Type'  => self::JSON_CONTENT_TYPE,
				),
				'body'    => wp_json_encode( $request_body ),
				'timeout' => 30,
			)
		);

		$response_code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
		$response_body = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_wp_error( $response ) || 200 !== $response_code ) {
			$error_message = $this->get_response_error_message(
				$response,
				$response_body,
				array( 'error', 'message' ),
				__( 'Unknown error running report.', 'beardo-multisite-analytics-ga4' )
			);

			$log_msg = $this->get_report_failure_log_message( $response, $property_id, $error_message, $response_code );

			$this->error_handler->log_error( $log_msg, 'ERROR', get_current_blog_id() );

			// Send notification for HTTP transport errors or certain status codes.
			$should_notify = is_wp_error( $response ) || in_array( $response_code, array( 401, 403, 429 ), true );
			if ( $should_notify ) {
				if ( is_wp_error( $response ) ) {
					$event_key = 'beardo_ga4_api_http_error';
					$steps     = array(
						__( 'Confirm your server can reach Google over HTTPS (DNS, firewall, WAF, SSL).', 'beardo-multisite-analytics-ga4' ),
						__( 'Try again after connectivity is restored; the next refresh should succeed automatically.', 'beardo-multisite-analytics-ga4' ),
					);
					$notif_msg = sprintf(
						/* translators: 1: property id, 2: error message */
						__( 'Failed to fetch analytics data for property %1$s: %2$s', 'beardo-multisite-analytics-ga4' ),
						$property_id,
						$error_message
					);
				} else {
					$event_key = 'beardo_ga4_api_http_' . (int) $response_code;
					$steps     = array(
						__( 'Go to Network Admin → Settings → GA4 Analytics.', 'beardo-multisite-analytics-ga4' ),
					);

					if ( 401 === (int) $response_code || 403 === (int) $response_code ) {
						$steps[] = __( 'Click "Authenticate with Google" to refresh permissions and tokens.', 'beardo-multisite-analytics-ga4' );
						$steps[] = __( 'Confirm the Google account used has access to this GA4 property.', 'beardo-multisite-analytics-ga4' );
						$steps[] = __( 'Ensure the GA4 Data API and Admin API are enabled in Google Cloud.', 'beardo-multisite-analytics-ga4' );
					} elseif ( 429 === (int) $response_code ) {
						$steps[] = __( 'You are being rate-limited by Google. Wait and try again later.', 'beardo-multisite-analytics-ga4' );
						$steps[] = __( 'Consider increasing Cache Duration to reduce refresh frequency.', 'beardo-multisite-analytics-ga4' );
						$steps[] = __( 'Check Google Analytics API quotas for your project.', 'beardo-multisite-analytics-ga4' );
					}
					$notif_msg = sprintf(
						/* translators: 1: property id, 2: error message, 3: http status */
						__( 'Failed to fetch analytics data for property %1$s: %2$s (HTTP %3$d)', 'beardo-multisite-analytics-ga4' ),
						$property_id,
						$error_message,
						(int) $response_code
					);
				}

				$this->error_handler->send_error_notification(
					__( 'GA4 API request failed', 'beardo-multisite-analytics-ga4' ),
					$notif_msg,
					get_current_blog_id(),
					$event_key,
					$steps
				);
			}

			return is_wp_error( $response )
				? $response
				: new WP_Error( 'api_request_failed', $error_message, array( 'status' => $response_code ) );
		}

		$this->error_handler->log_error(
			sprintf( 'Successfully fetched report for property %s', $property_id ),
			'INFO',
			get_current_blog_id()
		);

		return $response_body;
	}

	/**
	 * Whether the current site may report on a property (domain match).
	 *
	 * @since 1.8.1
	 * @param string $property_id Approved property ID.
	 * @return bool
	 */
	private function property_allowed_for_current_site( $property_id ) {
		if ( Beardo_GA4_Domain_Match::is_enforced() && ! Beardo_GA4_Domain_Match::has_known_domains( $property_id ) ) {
			$this->ensure_property_domains_cached( $property_id );
		}

		return Beardo_GA4_Domain_Match::property_matches_site( $property_id );
	}

	/**
	 * Confirm a report property ID exists in the approved property list.
	 *
	 * @since 1.5.2
	 * @param string $property_id Canonical numeric property ID.
	 * @return string Approved property ID, or empty string.
	 */
	private function get_approved_report_property_id( $property_id ) {
		$approved_id = '';
		$properties  = Beardo_GA4_Options::get_global( 'beardo_ga4_network_properties', array() );

		if ( is_array( $properties ) ) {
			foreach ( $properties as $property ) {
				$allowed_id = '';

				if ( is_array( $property ) && isset( $property['id'] ) && is_scalar( $property['id'] ) ) {
					$allowed_id = trim( (string) $property['id'] );
				}

				if ( '' !== $allowed_id && preg_match( '/^\d+$/', $allowed_id ) && $property_id === $allowed_id ) {
					$approved_id = $allowed_id;
					break;
				}
			}
		}

		return $approved_id;
	}

	/**
	 * Resolve an error message from an HTTP response payload.
	 *
	 * @since 1.3.2
	 * @param array|WP_Error    $response      HTTP response or WP_Error.
	 * @param array             $response_body Decoded response body.
	 * @param array<int,string> $error_path    Path to the error message in the response body.
	 * @param string            $fallback      Fallback message.
	 * @return string
	 */
	private function get_response_error_message( $response, $response_body, $error_path, $fallback ) {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		$error_value = $this->get_nested_array_value( $response_body, $error_path );
		return is_string( $error_value ) && '' !== $error_value ? $error_value : $fallback;
	}

	/**
	 * Get a nested value from an array.
	 *
	 * @since 1.3.2
	 * @param array             $data Source array.
	 * @param array<int,string> $path Key path.
	 * @return mixed|null
	 */
	private function get_nested_array_value( $data, $path ) {
		$current = $data;

		foreach ( $path as $segment ) {
			if ( ! is_array( $current ) || ! array_key_exists( $segment, $current ) ) {
				return null;
			}

			$current = $current[ $segment ];
		}

		return $current;
	}

	/**
	 * Build the log message for a failed report request.
	 *
	 * @since 1.3.2
	 * @param array|WP_Error $response      HTTP response or WP_Error.
	 * @param string         $property_id   Property ID.
	 * @param string         $error_message Error message.
	 * @param int            $response_code HTTP status code.
	 * @return string
	 */
	private function get_report_failure_log_message( $response, $property_id, $error_message, $response_code ) {
		if ( is_wp_error( $response ) ) {
			return sprintf( 'API request failed for property %s: %s', $property_id, $error_message );
		}

		return sprintf( 'API request failed for property %s: %s (HTTP %d)', $property_id, $error_message, $response_code );
	}

	/**
	 * Get analytics overview data.
	 *
	 * @since 1.0.0
	 * @param string $property_id GA4 property ID.
	 * @param string $start_date  Start date (YYYY-MM-DD or relative like '30daysAgo').
	 * @param string $end_date    End date (YYYY-MM-DD or 'today').
	 * @return array|WP_Error Analytics data or error.
	 */
	public function get_overview_data( $property_id, $start_date = '30daysAgo', $end_date = 'today' ) {
		$request_body = array(
			'dateRanges' => array(
				array(
					'startDate' => $start_date,
					'endDate'   => $end_date,
				),
			),
			'metrics'    => array(
				array( 'name' => 'totalUsers' ),
				array( 'name' => 'sessions' ),
				array( 'name' => 'screenPageViews' ),
				array( 'name' => 'averageSessionDuration' ),
				array( 'name' => 'bounceRate' ),
			),
		);

		return $this->run_report( $property_id, $request_body );
	}

	/**
	 * Get traffic trend data.
	 *
	 * @since 1.0.0
	 * @param string $property_id GA4 property ID.
	 * @param string $start_date  Start date.
	 * @param string $end_date    End date.
	 * @return array|WP_Error Traffic trend data or error.
	 */
	public function get_traffic_trend( $property_id, $start_date = '30daysAgo', $end_date = 'today' ) {
		$request_body = array(
			'dateRanges' => array(
				array(
					'startDate' => $start_date,
					'endDate'   => $end_date,
				),
			),
			'dimensions' => array(
				array( 'name' => 'date' ),
			),
			'metrics'    => array(
				array( 'name' => 'sessions' ),
			),
			'orderBys'   => array(
				array(
					'dimension' => array(
						'dimensionName' => 'date',
					),
				),
			),
		);

		return $this->run_report( $property_id, $request_body );
	}

	/**
	 * Get top pages data.
	 *
	 * @since 1.0.0
	 * @param string $property_id GA4 property ID.
	 * @param string $start_date  Start date.
	 * @param string $end_date    End date.
	 * @param int    $limit       Number of pages to return.
	 * @return array|WP_Error Top pages data or error.
	 */
	public function get_top_pages( $property_id, $start_date = '30daysAgo', $end_date = 'today', $limit = 5 ) {
		$request_body = array(
			'dateRanges' => array(
				array(
					'startDate' => $start_date,
					'endDate'   => $end_date,
				),
			),
			'dimensions' => array(
				array( 'name' => 'pagePath' ),
				array( 'name' => 'pageTitle' ),
			),
			'metrics'    => array(
				array( 'name' => 'screenPageViews' ),
			),
			'orderBys'   => array(
				array(
					'metric' => array(
						'metricName' => 'screenPageViews',
					),
					'desc'   => true,
				),
			),
			'limit'      => $limit,
		);

		return $this->run_report( $property_id, $request_body );
	}

	/**
	 * Get traffic sources data.
	 *
	 * @since 1.0.0
	 * @param string $property_id GA4 property ID.
	 * @param string $start_date  Start date.
	 * @param string $end_date    End date.
	 * @return array|WP_Error Traffic sources data or error.
	 */
	public function get_traffic_sources( $property_id, $start_date = '30daysAgo', $end_date = 'today' ) {
		$request_body = array(
			'dateRanges' => array(
				array(
					'startDate' => $start_date,
					'endDate'   => $end_date,
				),
			),
			'dimensions' => array(
				array( 'name' => 'sessionDefaultChannelGroup' ),
			),
			'metrics'    => array(
				array( 'name' => 'sessions' ),
			),
		);

		return $this->run_report( $property_id, $request_body );
	}

	/**
	 * Store OAuth tokens.
	 *
	 * @since 1.0.0
	 * @param array $tokens        Token data.
	 * @param bool  $store_refresh Whether to store refresh token.
	 */
	private function store_tokens( $tokens, $store_refresh = true ) {
		// Encrypt and store access token.
		if ( isset( $tokens['access_token'] ) ) {
			$encrypted_token = Beardo_GA4_Crypto::encrypt( (string) $tokens['access_token'], 'beardo_ga4_network_access_token' );
			Beardo_GA4_Options::update_global( 'beardo_ga4_network_access_token', $encrypted_token );
		}

		// Encrypt and store refresh token.
		if ( $store_refresh && isset( $tokens['refresh_token'] ) ) {
			$encrypted_token = Beardo_GA4_Crypto::encrypt( (string) $tokens['refresh_token'], 'beardo_ga4_network_refresh_token' );
			Beardo_GA4_Options::update_global( 'beardo_ga4_network_refresh_token', $encrypted_token );
		}

		// Store token expiry time.
		if ( isset( $tokens['expires_in'] ) ) {
			$expires_at = time() + intval( $tokens['expires_in'] );
			Beardo_GA4_Options::update_global( 'beardo_ga4_network_token_expires', $expires_at );
		}
	}

	/**
	 * Decrypt token option and migrate legacy format to AEAD envelope.
	 *
	 * @since 1.2.0
	 * @param string $option_key Global option key.
	 * @return string Decrypted token.
	 */
	private function get_and_maybe_migrate_encrypted_token( $option_key ) {
		$option_key = (string) $option_key;
		$stored     = (string) Beardo_GA4_Options::get_global( $option_key, '' );

		if ( '' === $stored ) {
			return '';
		}

		// New envelope.

		$is_new_envelope = Beardo_GA4_Crypto::is_envelope( $stored );

		// Decrypt (handles both AEAD envelope and legacy formats).
		$plaintext = Beardo_GA4_Crypto::decrypt( $stored, $option_key, false );
		if ( '' === $plaintext ) {
			return '';
		}

		// Silent migration on successful legacy decrypt.
		if ( ! $is_new_envelope ) {
			$re_encrypted = Beardo_GA4_Crypto::encrypt( $plaintext, $option_key );
			if ( '' !== $re_encrypted && Beardo_GA4_Crypto::is_envelope( $re_encrypted ) ) {
				Beardo_GA4_Options::update_global( $option_key, $re_encrypted );
			}
		}

		return $plaintext;
	}

	/**
	 * Decrypt config option (client id/secret) and migrate plaintext to envelope.
	 *
	 * @since 1.2.0
	 * @param string $option_key Global option key.
	 * @return string Decrypted value.
	 */
	private function get_and_maybe_migrate_config_secret( $option_key ) {
		$option_key = (string) $option_key;
		$stored     = (string) Beardo_GA4_Options::get_global( $option_key, '' );

		if ( '' === $stored ) {
			return '';
		}

		// Envelope.
		if ( Beardo_GA4_Crypto::is_envelope( $stored ) ) {
			return Beardo_GA4_Crypto::decrypt( $stored, $option_key, false );
		}

		// Legacy values for these options were plaintext; migrate safely.
		$plaintext = $stored;
		$encrypted = Beardo_GA4_Crypto::encrypt( $plaintext, $option_key );
		if ( '' !== $encrypted && Beardo_GA4_Crypto::is_envelope( $encrypted ) ) {
			Beardo_GA4_Options::update_global( $option_key, $encrypted );
		}

		return $plaintext;
	}

	/**
	 * Get OAuth client ID.
	 *
	 * @since 1.0.0
	 * @return string Client ID.
	 */
	private function get_client_id() {
		return $this->get_and_maybe_migrate_config_secret( 'beardo_ga4_network_client_id' );
	}

	/**
	 * Get OAuth client secret.
	 *
	 * @since 1.0.0
	 * @return string Client secret.
	 */
	private function get_client_secret() {
		return $this->get_and_maybe_migrate_config_secret( 'beardo_ga4_network_client_secret' );
	}

	/**
	 * Get decrypted access token.
	 *
	 * @since 1.0.0
	 * @return string Access token.
	 */
	private function get_access_token() {
		return $this->get_and_maybe_migrate_encrypted_token( 'beardo_ga4_network_access_token' );
	}

	/**
	 * Get decrypted refresh token.
	 *
	 * @since 1.0.0
	 * @return string Refresh token.
	 */
	private function get_refresh_token() {
		return $this->get_and_maybe_migrate_encrypted_token( 'beardo_ga4_network_refresh_token' );
	}

	/**
	 * Get OAuth redirect URI.
	 *
	 * @since 1.0.0
	 * @return string Redirect URI.
	 */
	private function get_redirect_uri() {
		// IMPORTANT: admin-post.php is not under /wp-admin/network/.
		$redirect_uri = admin_url( 'admin-post.php?action=beardo_ga4_oauth_callback' );

		// Prefer HTTPS when the configured Home URL uses HTTPS (common behind reverse proxies).
		$home_scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
		if ( 'https' === strtolower( (string) $home_scheme ) ) {
			$redirect_uri = set_url_scheme( $redirect_uri, 'https' );
		}

		/**
		 * Filter OAuth redirect URI used for Google auth requests.
		 *
		 * @since 1.5.2
		 * @param string $redirect_uri Redirect URI.
		 */
		$filtered_uri = apply_filters( 'beardo_ga4_oauth_redirect_uri', $redirect_uri );

		if ( $this->is_valid_oauth_redirect_uri( $filtered_uri, $redirect_uri ) ) {
			$redirect_uri = (string) $filtered_uri;
		}

		return (string) $redirect_uri;
	}

	/**
	 * Confirm a filtered OAuth redirect URI still targets the trusted callback.
	 *
	 * @since 1.5.2
	 * @param mixed  $filtered_uri  Filtered redirect URI.
	 * @param string $canonical_uri Canonical redirect URI.
	 * @return bool True when the filtered URI remains safe to use.
	 */
	private function is_valid_oauth_redirect_uri( $filtered_uri, $canonical_uri ) {
		$is_valid = false;

		if ( is_scalar( $filtered_uri ) ) {
			$filtered_uri    = (string) $filtered_uri;
			$filtered_parts  = wp_parse_url( $filtered_uri );
			$canonical_parts = wp_parse_url( $canonical_uri );
			$home_parts      = wp_parse_url( home_url() );

			if ( is_array( $filtered_parts ) && is_array( $canonical_parts ) ) {
				$query_args = array();
				if ( isset( $filtered_parts['query'] ) ) {
					wp_parse_str( (string) $filtered_parts['query'], $query_args );
				}

				$action = isset( $query_args['action'] ) && is_scalar( $query_args['action'] )
					? (string) $query_args['action']
					: '';

				$filtered_path  = isset( $filtered_parts['path'] ) ? (string) $filtered_parts['path'] : '';
				$canonical_path = isset( $canonical_parts['path'] ) ? (string) $canonical_parts['path'] : '';

				$filtered_origin = array(
					'scheme' => isset( $filtered_parts['scheme'] ) ? strtolower( (string) $filtered_parts['scheme'] ) : '',
					'host'   => isset( $filtered_parts['host'] ) ? strtolower( (string) $filtered_parts['host'] ) : '',
					'port'   => isset( $filtered_parts['port'] ) ? (int) $filtered_parts['port'] : null,
				);
				$canonical_origin = array(
					'scheme' => isset( $canonical_parts['scheme'] ) ? strtolower( (string) $canonical_parts['scheme'] ) : '',
					'host'   => isset( $canonical_parts['host'] ) ? strtolower( (string) $canonical_parts['host'] ) : '',
					'port'   => isset( $canonical_parts['port'] ) ? (int) $canonical_parts['port'] : null,
				);
				$home_origin      = is_array( $home_parts )
					? array(
						'scheme' => isset( $home_parts['scheme'] ) ? strtolower( (string) $home_parts['scheme'] ) : '',
						'host'   => isset( $home_parts['host'] ) ? strtolower( (string) $home_parts['host'] ) : '',
						'port'   => isset( $home_parts['port'] ) ? (int) $home_parts['port'] : null,
					)
					: array();

				$origin_matches = '' !== $filtered_origin['scheme']
					&& '' !== $filtered_origin['host']
					&& ( $filtered_origin === $canonical_origin || $filtered_origin === $home_origin );

				$is_valid = $origin_matches
					&& '' !== $filtered_path
					&& $filtered_path === $canonical_path
					&& ! isset( $filtered_parts['user'] )
					&& ! isset( $filtered_parts['pass'] )
					&& ! isset( $filtered_parts['fragment'] )
					&& 'beardo_ga4_oauth_callback' === $action;
			}
		}

		return $is_valid;
	}

	/**
	 * Check if authenticated.
	 *
	 * @since 1.0.0
	 * @return bool True if authenticated.
	 */
	public function is_authenticated() {
		$access_token = $this->get_access_token();
		return ! empty( $access_token );
	}

	/**
	 * Test API connection.
	 *
	 * @since 1.0.0
	 * @return bool|WP_Error True on success, error on failure.
	 */
	public function test_connection() {
		$access_token = $this->get_valid_access_token();

		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		// Try to fetch properties as a connection test.
		$result = $this->fetch_properties();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Disconnect (clear stored credentials).
	 *
	 * @since 1.0.0
	 */
	public function disconnect() {
		Beardo_GA4_Options::delete_global( 'beardo_ga4_network_access_token' );
		Beardo_GA4_Options::delete_global( 'beardo_ga4_network_refresh_token' );
		Beardo_GA4_Options::delete_global( 'beardo_ga4_network_token_expires' );
		Beardo_GA4_Options::delete_global( 'beardo_ga4_network_properties' );

		$this->error_handler->log_error( 'OAuth connection disconnected', 'INFO' );
	}

	/**
	 * Get device category data.
	 *
	 * @since 1.1.1
	 * @param string $property_id GA4 property ID.
	 * @param string $start_date  Start date.
	 * @param string $end_date    End date.
	 * @return array|WP_Error Device data or error.
	 */
	public function get_device_data( $property_id, $start_date = '30daysAgo', $end_date = 'today' ) {
		$request_body = array(
			'dateRanges' => array(
				array(
					'startDate' => $start_date,
					'endDate'   => $end_date,
				),
			),
			'dimensions' => array(
				array( 'name' => 'deviceCategory' ),
			),
			'metrics'    => array(
				array( 'name' => 'totalUsers' ),
			),
			'orderBys'   => array(
				array(
					'metric' => array(
						'metricName' => 'totalUsers',
					),
					'desc'   => true,
				),
			),
		);

		return $this->run_report( $property_id, $request_body );
	}

	/**
	 * Get operating system data.
	 *
	 * @since 1.1.1
	 * @param string $property_id GA4 property ID.
	 * @param string $start_date  Start date.
	 * @param string $end_date    End date.
	 * @return array|WP_Error OS data or error.
	 */
	public function get_os_data( $property_id, $start_date = '30daysAgo', $end_date = 'today' ) {
		$request_body = array(
			'dateRanges' => array(
				array(
					'startDate' => $start_date,
					'endDate'   => $end_date,
				),
			),
			'dimensions' => array(
				array( 'name' => 'operatingSystem' ),
			),
			'metrics'    => array(
				array( 'name' => 'totalUsers' ),
			),
			'orderBys'   => array(
				array(
					'metric' => array(
						'metricName' => 'totalUsers',
					),
					'desc'   => true,
				),
			),
		);

		return $this->run_report( $property_id, $request_body );
	}
}
