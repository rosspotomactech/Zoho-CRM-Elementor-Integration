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

	const PREFIX = 'zcei1:';

	private static function key() {
		$salt = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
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
			return 'plain:' . base64_encode( $plain );
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		$mac    = hash_hmac( 'sha256', $iv . $cipher, self::key(), true );
		return self::PREFIX . base64_encode( $iv . $mac . $cipher );
	}

	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'plain:' ) ) {
			return (string) base64_decode( substr( $stored, 6 ) );
		}
		if ( 0 !== strpos( $stored, self::PREFIX ) || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) < 49 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 16 );
		$mac    = substr( $raw, 16, 32 );
		$cipher = substr( $raw, 48 );
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $cipher, self::key(), true ), $mac ) ) {
			return '';
		}
		$plain = openssl_decrypt( $cipher, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
