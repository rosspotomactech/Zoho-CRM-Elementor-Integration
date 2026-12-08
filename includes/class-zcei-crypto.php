<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encrypts secrets (client secret, tokens) before they are stored in the options table.
 *
 * The key is derived from the site's authentication salts, so a database copy alone
 * does not expose working Zoho credentials. If the salts change, stored secrets can no
 * longer be decrypted and the site must be reconnected to Zoho.
 */
class ZCEI_Crypto {

	const PREFIX    = 'zcei2:';
	const PREFIX_V1 = 'zcei1:';

	private static function salt() {
		return wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' );
	}

	private static function enc_key() {
		return hash( 'sha256', 'zcei2|enc|' . self::salt(), true );
	}

	private static function mac_key() {
		return hash( 'sha256', 'zcei2|mac|' . self::salt(), true );
	}

	/**
	 * Legacy v1 key derivation kept for decrypting values encrypted before 1.0.1.
	 */
	private static function key_v1() {
		$salt  = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$salt .= defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '';
		if ( '' === $salt ) {
			$salt = wp_salt( 'auth' );
		}
		return hash( 'sha256', 'zcei|' . $salt, true );
	}

	public static function encrypt( $plain ) {
		if ( '' === $plain || null === $plain ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::enc_key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return '';
		}
		$mac = hash_hmac( 'sha256', self::PREFIX . $iv . $cipher, self::mac_key(), true );
		return self::PREFIX . base64_encode( $iv . $mac . $cipher );
	}

	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		if ( 0 === strpos( $stored, self::PREFIX ) ) {
			return self::decrypt_payload(
				substr( $stored, strlen( self::PREFIX ) ),
				self::enc_key(),
				self::mac_key(),
				self::PREFIX
			);
		}
		if ( 0 === strpos( $stored, self::PREFIX_V1 ) ) {
			$v1 = self::key_v1();
			return self::decrypt_payload(
				substr( $stored, strlen( self::PREFIX_V1 ) ),
				$v1,
				$v1,
				''
			);
		}
		return '';
	}

	private static function decrypt_payload( $encoded, $enc_key, $mac_key, $mac_prefix ) {
		$raw = base64_decode( $encoded, true );
		if ( false === $raw || strlen( $raw ) < 49 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 16 );
		$mac    = substr( $raw, 16, 32 );
		$cipher = substr( $raw, 48 );
		if ( ! hash_equals( hash_hmac( 'sha256', $mac_prefix . $iv . $cipher, $mac_key, true ), $mac ) ) {
			return '';
		}
		$plain = openssl_decrypt( $cipher, 'aes-256-cbc', $enc_key, OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
