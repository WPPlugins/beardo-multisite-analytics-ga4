<?php
/**
 * GA4 Crypto helper.
 *
 * Provides versioned encryption/decryption with AEAD where available.
 *
 * @package Beardo_GA4_Multisite_Dashboard
 * @since 1.2.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beardo_GA4_Crypto {
	/**
	 * Prefix for versioned encrypted payloads.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	private const PREFIX = 'ga4md:enc:v1:';

	/**
	 * Encrypt a value.
	 *
	 * @since 1.2.0
	 * @param string $plaintext Plaintext.
	 * @param string $context   Context (e.g., option key).
	 * @return string Encrypted envelope string (or legacy encrypted string if no AEAD backend is available).
	 */
	public static function encrypt( $plaintext, $context ) {
		$plaintext = (string) $plaintext;
		$context   = (string) $context;

		if ( '' === $plaintext ) {
			return '';
		}

		$envelope_data = null;

		// Prefer Sodium (XChaCha20-Poly1305).
		if ( self::can_use_sodium() ) {
			$key   = self::derive_key( $context );
			$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
			$aad   = self::build_aad( $context );

			$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext, $aad, $nonce, $key );

			$envelope_data = array(
				'v'   => 1,
				'alg' => 'xchacha20poly1305_ietf',
				'n'   => self::b64url_encode( $nonce ),
				'ct'  => self::b64url_encode( $ciphertext ),
				'ctx' => $context,
			);
		} elseif ( self::can_use_openssl_gcm() ) {
			// Fallback: OpenSSL AES-256-GCM.
			$key   = self::derive_key( $context );
			$nonce = random_bytes( 12 );
			$aad   = self::build_aad( $context );

			$tag = '';
			$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16 );
			if ( false !== $ciphertext ) {
				$envelope_data = array(
					'v'   => 1,
					'alg' => 'aes-256-gcm',
					'n'   => self::b64url_encode( $nonce ),
					'ct'  => self::b64url_encode( $ciphertext ),
					'tag' => self::b64url_encode( $tag ),
					'ctx' => $context,
				);
			}
		}

		// Use AEAD envelope if available, otherwise last-resort legacy CBC.
		return null !== $envelope_data ? self::encode_envelope( $envelope_data ) : self::legacy_encrypt( $plaintext );
	}
	/**
	 * Decrypt a value.
	 *
	 * @since 1.2.0
	 * @param string $stored          Stored value.
	 * @param string $context         Context (e.g., option key).
	 * @param bool   $allow_plaintext Whether to return stored value as-is when not prefixed.
	 * @return string Decrypted plaintext (empty string on failure).
	 */
	public static function decrypt( $stored, $context, $allow_plaintext = false ) {
		$stored  = (string) $stored;
		$context = (string) $context;

		if ( '' === $stored ) {
			return '';
		}

		if ( ! self::is_envelope( $stored ) ) {
			return $allow_plaintext ? $stored : self::legacy_decrypt( $stored );
		}

		// Envelope decryption path.
		$envelope = self::decode_envelope( $stored );
		if ( ! self::is_valid_envelope_for_context( $envelope, $context ) ) {
			return '';
		}

		$plaintext = self::decrypt_envelope_payload( $envelope, $context );

		return false === $plaintext ? '' : (string) $plaintext;
	}

	/**
	 * Validate envelope structure and context.
	 *
	 * @since 1.2.0
	 * @param array  $envelope Envelope payload.
	 * @param string $context  Expected context.
	 * @return bool
	 */
	private static function is_valid_envelope_for_context( $envelope, $context ) {
		return ! empty( $envelope )
			&& ! empty( $envelope['alg'] )
			&& ! empty( $envelope['n'] )
			&& ! empty( $envelope['ct'] )
			&& ( ! isset( $envelope['ctx'] ) || (string) $envelope['ctx'] === (string) $context );
	}

	/**
	 * Decrypt a validated envelope using the configured backend.
	 *
	 * @since 1.2.0
	 * @param array  $envelope Valid envelope payload.
	 * @param string $context  Context.
	 * @return string|false
	 */
	private static function decrypt_envelope_payload( $envelope, $context ) {
		$alg        = (string) $envelope['alg'];
		$nonce      = self::b64url_decode( (string) $envelope['n'] );
		$ciphertext = self::b64url_decode( (string) $envelope['ct'] );
		$aad        = self::build_aad( $context );
		$key        = self::derive_key( $context );

		if ( 'xchacha20poly1305_ietf' === $alg && self::can_use_sodium() ) {
			try {
				return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, $aad, $nonce, $key );
			} catch ( Exception $e ) {
				return false;
			}
		}

		if ( 'aes-256-gcm' === $alg && self::can_use_openssl_gcm() ) {
			$tag = isset( $envelope['tag'] ) ? self::b64url_decode( (string) $envelope['tag'] ) : '';
			return openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad );
		}

		return false;
	}

	/**
	 * Check whether a value is an encrypted envelope.
	 *
	 * @since 1.2.0
	 * @param string $stored Value.
	 * @return bool
	 */
	public static function is_envelope( $stored ) {
		return 0 === strpos( (string) $stored, self::PREFIX );
	}

	/**
	 * Whether a modern AEAD backend is available.
	 *
	 * @since 1.2.0
	 * @return bool
	 */
	public static function can_encrypt_aead() {
		return self::can_use_sodium() || self::can_use_openssl_gcm();
	}

	/**
	 * Derive a 32-byte key from WordPress salts.
	 *
	 * @since 1.2.0
	 * @param string $context Context.
	 * @return string Binary key (32 bytes).
	 */
	private static function derive_key( $context ) {
		$ikm  = (string) wp_salt( 'auth' );
		$salt = 'ga4md';
		$info = 'ga4md|' . (string) $context;

		// hash_hkdf is available in PHP 7.1+.
		$key = hash_hkdf( 'sha256', $ikm, 32, $info, $salt );
		// Ensure binary output.
		return (string) $key;
	}

	/**
	 * Build associated data.
	 *
	 * @since 1.2.0
	 * @param string $context Context.
	 * @return string AAD.
	 */
	private static function build_aad( $context ) {
		$context = (string) $context;
		$site = is_multisite() ? (string) network_home_url() : (string) home_url();
		return 'ga4md|' . $context . '|' . $site;
	}

	/**
	 * Encode an envelope.
	 *
	 * @since 1.2.0
	 * @param array $payload Payload.
	 * @return string
	 */
	private static function encode_envelope( $payload ) {
		$json = wp_json_encode( $payload );
		if ( ! is_string( $json ) ) {
			return '';
		}
		return self::PREFIX . self::b64url_encode( $json );
	}

	/**
	 * Decode an envelope.
	 *
	 * @since 1.2.0
	 * @param string $stored Stored.
	 * @return array
	 */
	private static function decode_envelope( $stored ) {
		$stored = (string) $stored;
		$encoded = substr( $stored, strlen( self::PREFIX ) );
		$json = self::b64url_decode( $encoded );
		if ( '' === $json ) {
			return array();
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Base64url encode.
	 *
	 * @since 1.2.0
	 * @param string $raw Raw bytes.
	 * @return string
	 */
	private static function b64url_encode( $raw ) {
		$raw = (string) $raw;
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/**
	 * Base64url decode.
	 *
	 * @since 1.2.0
	 * @param string $encoded Encoded string.
	 * @return string
	 */
	private static function b64url_decode( $encoded ) {
		$encoded = (string) $encoded;
		if ( '' === $encoded ) {
			return '';
		}

		$pad_len = 4 - ( strlen( $encoded ) % 4 );
		if ( 4 !== $pad_len ) {
			$encoded .= str_repeat( '=', $pad_len );
		}

		$decoded = base64_decode( strtr( $encoded, '-_', '+/' ), true );
		return false === $decoded ? '' : $decoded;
	}

	/**
	 * Legacy encrypt (AES-256-CBC) for backward compatibility.
	 *
	 * @since 1.2.0
	 * @param string $plaintext Plaintext.
	 * @return string
	 */
	private static function legacy_encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;
		$method    = 'AES-256-CBC';

		$ivlen = ( '' !== $plaintext && function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_cipher_iv_length' ) )
			? openssl_cipher_iv_length( $method )
			: false;

		if ( ! is_int( $ivlen ) || $ivlen <= 0 ) {
			return '';
		}

		$iv  = function_exists( 'openssl_random_pseudo_bytes' ) ? openssl_random_pseudo_bytes( $ivlen ) : random_bytes( $ivlen );
		$key = (string) wp_salt( 'auth' );

		$encrypted = openssl_encrypt( $plaintext, $method, $key, 0, $iv );

		return false === $encrypted ? '' : base64_encode( $iv . $encrypted );
	}

	/**
	 * Legacy decrypt (AES-256-CBC) for backward compatibility.
	 *
	 * @since 1.2.0
	 * @param string $stored Stored legacy value.
	 * @return string
	 */
	private static function legacy_decrypt( $stored ) {
		$stored = (string) $stored;
		$method = 'AES-256-CBC';

		$ivlen = ( '' !== $stored && function_exists( 'openssl_decrypt' ) && function_exists( 'openssl_cipher_iv_length' ) )
			? openssl_cipher_iv_length( $method )
			: false;

		if ( ! is_int( $ivlen ) || $ivlen <= 0 ) {
			return '';
		}

		$decoded = base64_decode( $stored, true );
		if ( false === $decoded || strlen( $decoded ) <= $ivlen ) {
			return '';
		}

		$iv   = substr( $decoded, 0, $ivlen );
		$data = substr( $decoded, $ivlen );
		$key  = (string) wp_salt( 'auth' );

		$plaintext = openssl_decrypt( $data, $method, $key, 0, $iv );
		return false === $plaintext ? '' : (string) $plaintext;
	}

	/**
	 * Check Sodium support.
	 *
	 * @since 1.2.0
	 * @return bool
	 */
	private static function can_use_sodium() {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
	}

	/**
	 * Check OpenSSL GCM support.
	 *
	 * @since 1.2.0
	 * @return bool
	 */
	private static function can_use_openssl_gcm() {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_decrypt' ) || ! function_exists( 'openssl_get_cipher_methods' ) ) {
			return false;
		}

		$methods = openssl_get_cipher_methods();
		return is_array( $methods ) && in_array( 'aes-256-gcm', $methods, true );
	}
}
