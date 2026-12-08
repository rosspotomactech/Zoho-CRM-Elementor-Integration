<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Zoho OAuth 2.0 authorization: start, callback (admin-post) and Self Client grant codes.
 */
class ZCEI_OAuth {

	public static function register_hooks() {
		add_action( 'admin_post_zcei_oauth_start', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_zcei_oauth_callback', array( __CLASS__, 'callback' ) );
		add_action( 'admin_post_zcei_self_client', array( __CLASS__, 'self_client' ) );
	}

	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=zcei_oauth_callback' );
	}

	public static function settings_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'options-general.php?page=zoho-crm-elementor' ) );
	}

	/**
	 * Store a short-lived error detail for the current user instead of reflecting it in the URL.
	 */
	public static function flash_detail( $detail ) {
		$user_id = get_current_user_id();
		if ( $user_id && '' !== (string) $detail ) {
			set_transient( 'zcei_notice_detail_' . $user_id, sanitize_text_field( (string) $detail ), 2 * MINUTE_IN_SECONDS );
		}
	}

	public static function consume_detail() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '';
		}
		$key    = 'zcei_notice_detail_' . $user_id;
		$detail = get_transient( $key );
		if ( false !== $detail ) {
			delete_transient( $key );
			return (string) $detail;
		}
		return '';
	}

	/**
	 * Only Zoho's own accounts servers may receive the client secret.
	 */
	public static function valid_accounts_server( $url ) {
		foreach ( ZCEI_API::data_centers() as $center ) {
			if ( untrailingslashit( (string) $url ) === $center[1] ) {
				return $center[1];
			}
		}
		return false;
	}

	/**
	 * Send the administrator to Zoho's consent screen.
	 */
	public static function start() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to connect Zoho CRM.', 'zoho-crm-elementor' ) );
		}
		check_admin_referer( 'zcei_oauth_start' );

		$settings = ZCEI_API::settings();
		if ( '' === $settings['client_id'] || '' === ZCEI_API::client_secret() ) {
			wp_safe_redirect( self::settings_url( array( 'zcei_notice' => 'missing_client' ) ) );
			exit;
		}

		$state = wp_generate_password( 32, false );
		set_transient( 'zcei_oauth_state_' . $state, get_current_user_id(), 15 * MINUTE_IN_SECONDS );

		$url = add_query_arg(
			array(
				'scope'         => ZCEI_API::SCOPES,
				'client_id'     => rawurlencode( $settings['client_id'] ),
				'response_type' => 'code',
				'access_type'   => 'offline',
				'prompt'        => 'consent',
				'redirect_uri'  => rawurlencode( self::redirect_uri() ),
				'state'         => $state,
			),
			ZCEI_API::accounts_server( $settings['data_center'] ) . '/oauth/v2/auth'
		);

		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- Zoho's consent screen.
		exit;
	}

	/**
	 * Zoho redirects here with ?action=zcei_oauth_callback&code=...&state=...&accounts-server=...
	 */
	public static function callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to connect Zoho CRM.', 'zoho-crm-elementor' ) );
		}

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Verified via single-use OAuth state transient.
		$user  = $state ? get_transient( 'zcei_oauth_state_' . $state ) : false;
		if ( $state ) {
			delete_transient( 'zcei_oauth_state_' . $state );
		}

		if ( ! $user || (int) $user !== get_current_user_id() ) {
			self::finish( 'invalid_state' );
		}
		if ( ! empty( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::finish( 'denied', sanitize_text_field( wp_unslash( $_GET['error'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}

		$settings        = ZCEI_API::settings();
		$raw_server      = isset( $_GET['accounts-server'] ) ? wp_unslash( $_GET['accounts-server'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		$accounts_server = $raw_server ? self::valid_accounts_server( esc_url_raw( rawurldecode( $raw_server ) ) ) : ZCEI_API::accounts_server( $settings['data_center'] );
		if ( ! $accounts_server ) {
			self::finish( 'invalid_server' );
		}

		$code   = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$result = self::exchange_code( $code, $accounts_server, self::redirect_uri() );
		if ( is_wp_error( $result ) ) {
			self::finish( 'token_error', $result->get_error_message() );
		}

		ZCEI_API::store_token_response( $result, $accounts_server, 'oauth' );
		self::finish( 'connected' );
	}

	/**
	 * Connect with a grant code generated in the Zoho API Console (Self Client).
	 */
	public static function self_client() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to connect Zoho CRM.', 'zoho-crm-elementor' ) );
		}
		check_admin_referer( 'zcei_self_client' );

		$code     = isset( $_POST['zcei_grant_code'] ) ? sanitize_text_field( wp_unslash( $_POST['zcei_grant_code'] ) ) : '';
		$settings = ZCEI_API::settings();
		$server   = ZCEI_API::accounts_server( $settings['data_center'] );
		$result   = self::exchange_code( $code, $server, '' );

		if ( is_wp_error( $result ) ) {
			self::finish( 'token_error', $result->get_error_message() );
		}

		ZCEI_API::store_token_response( $result, $server, 'self_client' );
		self::finish( 'connected' );
	}

	/**
	 * Exchange an authorization or grant code for tokens.
	 *
	 * @return array|WP_Error Token response.
	 */
	public static function exchange_code( $code, $accounts_server, $redirect_uri ) {
		$settings = ZCEI_API::settings();
		if ( '' === $code ) {
			return new WP_Error( 'zcei_no_code', __( 'No authorization code was provided.', 'zoho-crm-elementor' ) );
		}

		$body = array(
			'grant_type'    => 'authorization_code',
			'client_id'     => $settings['client_id'],
			'client_secret' => ZCEI_API::client_secret(),
			'code'          => $code,
		);
		if ( $redirect_uri ) {
			$body['redirect_uri'] = $redirect_uri;
		}

		$response = wp_remote_post(
			$accounts_server . '/oauth/v2/token',
			array(
				'timeout' => 20,
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['refresh_token'] ) || empty( $data['access_token'] ) ) {
			$error = isset( $data['error'] ) ? $data['error'] : __( 'no refresh token returned', 'zoho-crm-elementor' );
			/* translators: %s: Zoho error code */
			return new WP_Error( 'zcei_token_error', sprintf( __( 'Zoho did not issue tokens (%s).', 'zoho-crm-elementor' ), $error ) );
		}
		return $data;
	}

	private static function finish( $notice, $detail = '' ) {
		if ( $detail ) {
			self::flash_detail( $detail );
		}
		wp_safe_redirect( self::settings_url( array( 'zcei_notice' => $notice ) ) );
		exit;
	}
}
