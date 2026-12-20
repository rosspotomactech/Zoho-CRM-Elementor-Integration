<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Zoho CRM REST client: stored settings, OAuth token management, metadata and record calls.
 */
class ZCEI_API {

	const API_VERSION      = 'v8';
	const SETTINGS_OPTION  = 'zcei_settings';
	const CONNECTION_OPTION = 'zcei_connection';
	const CACHE_TTL        = 12 * HOUR_IN_SECONDS;
	const SCOPES           = 'ZohoCRM.modules.ALL,ZohoCRM.settings.READ,ZohoCRM.users.READ,ZohoCRM.org.READ';

	/**
	 * Modules that never make sense as a form destination.
	 */
	const EXCLUDED_MODULES = array(
		'Notes', 'Attachments', 'Activities', 'Calls', 'Events', 'Visits', 'Invoices', 'Quotes',
		'Sales_Orders', 'Purchase_Orders', 'Price_Books', 'Products', 'Approvals', 'Feeds',
		'Reports', 'Dashboards', 'Forecasts', 'Documents', 'Home', 'Analytics', 'Services',
		'Appointments', 'Appointments_Rescheduled_History', 'Projects', 'Voice_Of_The_Customer',
		'Social', 'Emails', 'Actions_Performed', 'Email_Analytics', 'Email_Template_Analytics',
		'Email_Sentiment', 'DealHistory', 'Locking_Information__s', 'Cases_Notes',
	);

	/**
	 * Zoho data centers: key => array( label, accounts server ).
	 */
	public static function data_centers() {
		return array(
			'us' => array( __( 'United States (zoho.com)', 'zoho-crm-elementor' ), 'https://accounts.zoho.com' ),
			'eu' => array( __( 'Europe (zoho.eu)', 'zoho-crm-elementor' ), 'https://accounts.zoho.eu' ),
			'uk' => array( __( 'United Kingdom (zoho.uk)', 'zoho-crm-elementor' ), 'https://accounts.zoho.uk' ),
			'in' => array( __( 'India (zoho.in)', 'zoho-crm-elementor' ), 'https://accounts.zoho.in' ),
			'au' => array( __( 'Australia (zoho.com.au)', 'zoho-crm-elementor' ), 'https://accounts.zoho.com.au' ),
			'jp' => array( __( 'Japan (zoho.jp)', 'zoho-crm-elementor' ), 'https://accounts.zoho.jp' ),
			'ca' => array( __( 'Canada (zohocloud.ca)', 'zoho-crm-elementor' ), 'https://accounts.zohocloud.ca' ),
			'sa' => array( __( 'Saudi Arabia (zoho.sa)', 'zoho-crm-elementor' ), 'https://accounts.zoho.sa' ),
			'cn' => array( __( 'China (zoho.com.cn)', 'zoho-crm-elementor' ), 'https://accounts.zoho.com.cn' ),
		);
	}

	public static function accounts_server( $dc ) {
		$centers = self::data_centers();
		return isset( $centers[ $dc ] ) ? $centers[ $dc ][1] : $centers['us'][1];
	}

	/**
	 * Ensure an API domain is an HTTPS URL on a Zoho API host.
	 */
	public static function valid_api_domain( $url ) {
		$url   = untrailingslashit( esc_url_raw( (string) $url ) );
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		if ( ! preg_match( '/^(?:www\.)?zohoapis\.(?:com|eu|uk|in|com\.au|jp|ca|sa|com\.cn)$/', $host ) ) {
			return false;
		}
		return 'https://' . $host;
	}

	/* ---------------------------------------------------------------------
	 * Stored settings and connection
	 * ------------------------------------------------------------------ */

	public static function settings() {
		$defaults = array(
			'data_center'     => 'us',
			'client_id'       => '',
			'client_secret'   => '',
			'notify_failures' => 1,
			'notify_email'    => get_option( 'admin_email' ),
			'log_retention'   => 90,
			'log_payloads'    => 1,
		);
		$stored = get_option( self::SETTINGS_OPTION, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), $defaults );
	}

	public static function update_settings( $changes ) {
		$settings = array_merge( self::settings(), $changes );
		update_option( self::SETTINGS_OPTION, $settings, false );
		return $settings;
	}

	public static function client_secret() {
		return ZCEI_Crypto::decrypt( self::settings()['client_secret'] );
	}

	public static function connection() {
		$stored = get_option( self::CONNECTION_OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	public static function save_connection( $data ) {
		update_option( self::CONNECTION_OPTION, $data, false );
	}

	public static function is_connected() {
		$conn = self::connection();
		return ! empty( $conn['refresh_token'] ) && '' !== ZCEI_Crypto::decrypt( $conn['refresh_token'] );
	}

	/**
	 * Store a fresh token response from Zoho's /oauth/v2/token endpoint.
	 */
	public static function store_token_response( $body, $accounts_server, $source = 'oauth' ) {
		$api_domain = ! empty( $body['api_domain'] ) ? self::valid_api_domain( $body['api_domain'] ) : false;
		$conn       = array(
			'refresh_token'   => ZCEI_Crypto::encrypt( $body['refresh_token'] ),
			'access_token'    => ZCEI_Crypto::encrypt( $body['access_token'] ),
			'expires_at'      => time() + ( isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600 ) - 120,
			'api_domain'      => $api_domain ? $api_domain : 'https://www.zohoapis.com',
			'accounts_server' => esc_url_raw( $accounts_server ),
			'scope'           => isset( $body['scope'] ) ? sanitize_text_field( $body['scope'] ) : '',
			'connected_at'    => time(),
			'source'          => $source,
		);
		self::save_connection( $conn );
		self::clear_cache();
		self::refresh_identity();
		return $conn;
	}

	/**
	 * Look up the connected Zoho user and organization for display on the settings page.
	 */
	public static function refresh_identity() {
		$conn = self::connection();
		if ( empty( $conn ) ) {
			return;
		}
		$api  = new self();
		$user = $api->request( 'GET', 'users', array( 'query' => array( 'type' => 'CurrentUser' ) ) );
		if ( ! is_wp_error( $user ) && ! empty( $user['body']['users'][0] ) ) {
			$u                  = $user['body']['users'][0];
			$conn['user_name']  = isset( $u['full_name'] ) ? sanitize_text_field( $u['full_name'] ) : '';
			$conn['user_email'] = isset( $u['email'] ) ? sanitize_email( $u['email'] ) : '';
		}
		$org = $api->request( 'GET', 'org' );
		if ( ! is_wp_error( $org ) && ! empty( $org['body']['org'][0]['company_name'] ) ) {
			$conn['org_name'] = sanitize_text_field( $org['body']['org'][0]['company_name'] );
		}
		self::save_connection( array_merge( self::connection(), array_intersect_key( $conn, array_flip( array( 'user_name', 'user_email', 'org_name' ) ) ) ) );
	}

	public static function disconnect( $revoke = true ) {
		$conn = self::connection();
		if ( $revoke && ! empty( $conn['refresh_token'] ) && ! empty( $conn['accounts_server'] ) ) {
			$token = ZCEI_Crypto::decrypt( $conn['refresh_token'] );
			if ( $token ) {
				wp_remote_post(
					trailingslashit( $conn['accounts_server'] ) . 'oauth/v2/token/revoke',
					array(
						'body'    => array( 'token' => $token ),
						'timeout' => 15,
					)
				);
			}
		}
		delete_option( self::CONNECTION_OPTION );
		self::clear_cache();
	}

	/* ---------------------------------------------------------------------
	 * Access tokens
	 * ------------------------------------------------------------------ */

	public function get_access_token( $force_refresh = false ) {
		$conn = self::connection();
		if ( empty( $conn['refresh_token'] ) ) {
			return new WP_Error( 'zcei_not_connected', __( 'Zoho CRM is not connected. Connect it under Settings > Zoho CRM.', 'zoho-crm-elementor' ) );
		}

		$access = ZCEI_Crypto::decrypt( isset( $conn['access_token'] ) ? $conn['access_token'] : '' );
		if ( ! $force_refresh && $access && ! empty( $conn['expires_at'] ) && time() < (int) $conn['expires_at'] ) {
			return $access;
		}

		// Avoid several simultaneous submissions each requesting a new token.
		if ( get_transient( 'zcei_refresh_lock' ) && ! $force_refresh ) {
			for ( $i = 0; $i < 10; $i++ ) {
				usleep( 500000 );
				wp_cache_delete( self::CONNECTION_OPTION, 'options' );
				$conn   = self::connection();
				$access = ZCEI_Crypto::decrypt( isset( $conn['access_token'] ) ? $conn['access_token'] : '' );
				if ( $access && time() < (int) $conn['expires_at'] ) {
					return $access;
				}
			}
		}

		set_transient( 'zcei_refresh_lock', 1, 20 );
		try {
			$result = $this->refresh_access_token( $conn );
		} finally {
			delete_transient( 'zcei_refresh_lock' );
		}
		return $result;
	}

	private function refresh_access_token( $conn ) {
		$settings = self::settings();
		$refresh  = ZCEI_Crypto::decrypt( $conn['refresh_token'] );
		$secret   = self::client_secret();

		if ( '' === $refresh || '' === $settings['client_id'] || '' === $secret ) {
			return new WP_Error( 'zcei_missing_credentials', __( 'The Zoho connection is incomplete. Reconnect Zoho CRM under Settings > Zoho CRM.', 'zoho-crm-elementor' ) );
		}

		$accounts = ! empty( $conn['accounts_server'] ) ? $conn['accounts_server'] : self::accounts_server( $settings['data_center'] );
		$response = wp_remote_post(
			trailingslashit( $accounts ) . 'oauth/v2/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'client_id'     => $settings['client_id'],
					'client_secret' => $secret,
					'refresh_token' => $refresh,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			$error = isset( $body['error'] ) ? $body['error'] : 'unknown_error';
			$conn['last_error'] = $error;
			self::save_connection( $conn );
			/* translators: %s: Zoho error code */
			return new WP_Error( 'zcei_token_error', sprintf( __( 'Zoho rejected the token refresh (%s). Reconnect Zoho CRM under Settings > Zoho CRM.', 'zoho-crm-elementor' ), $error ) );
		}

		$conn['access_token'] = ZCEI_Crypto::encrypt( $body['access_token'] );
		$conn['expires_at']   = time() + ( isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600 ) - 120;
		if ( ! empty( $body['api_domain'] ) ) {
			$valid_domain = self::valid_api_domain( $body['api_domain'] );
			if ( $valid_domain ) {
				$conn['api_domain'] = $valid_domain;
			}
		}
		unset( $conn['last_error'] );
		self::save_connection( $conn );

		return $body['access_token'];
	}

	/* ---------------------------------------------------------------------
	 * HTTP
	 * ------------------------------------------------------------------ */

	/**
	 * Call the Zoho CRM API.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path below /crm/{version}/, e.g. "Leads/upsert" or "settings/fields".
	 * @param array  $args   query (array), json (array), multipart (array of file parts), timeout.
	 * @return array|WP_Error array( 'code' => int, 'body' => array )
	 */
	public function request( $method, $path, $args = array(), $retry = true ) {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$conn = self::connection();
		$url  = untrailingslashit( ! empty( $conn['api_domain'] ) ? $conn['api_domain'] : 'https://www.zohoapis.com' ) . '/crm/' . self::API_VERSION . '/' . ltrim( $path, '/' );
		if ( ! empty( $args['query'] ) ) {
			$url = add_query_arg( array_map( 'rawurlencode', $args['query'] ), $url );
		}

		$headers = array(
			'Authorization' => 'Zoho-oauthtoken ' . $token,
			'User-Agent'    => 'ZohoCRM-Elementor-Integration/' . ZCEI_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
		);
		$body = null;

		if ( isset( $args['json'] ) ) {
			$headers['Content-Type'] = 'application/json';
			$body                    = wp_json_encode( $args['json'] );
		} elseif ( isset( $args['multipart'] ) ) {
			$boundary                = 'zcei' . wp_generate_password( 24, false );
			$headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
			$body                    = '';
			foreach ( $args['multipart'] as $part ) {
				$part_name     = preg_replace( '/["\r\n\0\\\\]/', '', (string) $part['name'] );
				$part_filename = preg_replace( '/["\r\n\0\\\\]/', '', (string) $part['filename'] );
				$part_type     = preg_replace( '/[\r\n\0]/', '', ! empty( $part['type'] ) ? (string) $part['type'] : 'application/octet-stream' );
				$body         .= '--' . $boundary . "\r\n";
				$body         .= 'Content-Disposition: form-data; name="' . $part_name . '"; filename="' . $part_filename . "\"\r\n";
				$body         .= 'Content-Type: ' . $part_type . "\r\n\r\n";
				$body         .= $part['contents'] . "\r\n";
			}
			$body .= '--' . $boundary . "--\r\n";
		}

		$response = wp_remote_request(
			$url,
			array(
				'method'  => $method,
				'headers' => $headers,
				'body'    => $body,
				'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : 20,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		if ( 401 === $code && $retry ) {
			$fresh = $this->get_access_token( true );
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			return $this->request( $method, $path, $args, false );
		}

		if ( $code >= 400 ) {
			return new WP_Error( 'zcei_api_error', self::error_message( $decoded, $code ), array( 'status' => $code, 'body' => $decoded ) );
		}

		return array(
			'code' => $code,
			'body' => $decoded,
		);
	}

	/**
	 * Build a readable message from a Zoho error body.
	 */
	public static function error_message( $body, $code = 0 ) {
		$item = $body;
		if ( isset( $body['data'][0] ) && is_array( $body['data'][0] ) ) {
			$item = $body['data'][0];
		}
		$parts = array();
		if ( ! empty( $item['code'] ) ) {
			$parts[] = $item['code'];
		}
		if ( ! empty( $item['message'] ) ) {
			$parts[] = $item['message'];
		}
		if ( ! empty( $item['details']['api_name'] ) ) {
			/* translators: %s: Zoho field API name */
			$parts[] = sprintf( __( 'field: %s', 'zoho-crm-elementor' ), $item['details']['api_name'] );
		}
		if ( empty( $parts ) ) {
			/* translators: %d: HTTP status code */
			$parts[] = sprintf( __( 'HTTP %d from Zoho CRM', 'zoho-crm-elementor' ), $code );
		}
		return implode( ' - ', $parts );
	}

	/* ---------------------------------------------------------------------
	 * Metadata (cached)
	 * ------------------------------------------------------------------ */

	/**
	 * Metadata cache keys include a generation number, so clearing the cache works the
	 * same with or without a persistent object cache.
	 */
	private static function cache_key( $name ) {
		return 'zcei_meta_' . (int) get_option( 'zcei_cache_gen', 1 ) . '_' . $name;
	}

	public static function clear_cache() {
		update_option( 'zcei_cache_gen', (int) get_option( 'zcei_cache_gen', 1 ) + 1, false );
	}

	/**
	 * Whether this request may call Zoho to fill an empty cache. Visitors submitting a
	 * form never trigger metadata calls; only logged-in editors do.
	 */
	private static function may_fetch() {
		return self::is_connected() && ( ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'edit_posts' ) );
	}

	/**
	 * Modules that can receive records: api_name => plural label.
	 */
	public function get_modules() {
		$cached = get_transient( self::cache_key( 'modules' ) );
		if ( false !== $cached ) {
			return $cached;
		}
		if ( ! self::may_fetch() ) {
			return array();
		}
		$response = $this->request( 'GET', 'settings/modules' );
		if ( is_wp_error( $response ) ) {
			return array();
		}
		$modules = array();
		foreach ( (array) ( isset( $response['body']['modules'] ) ? $response['body']['modules'] : array() ) as $module ) {
			$api_name = isset( $module['api_name'] ) ? $module['api_name'] : '';
			if ( '' === $api_name || in_array( $api_name, self::EXCLUDED_MODULES, true ) ) {
				continue;
			}
			if ( empty( $module['api_supported'] ) || ( isset( $module['creatable'] ) && ! $module['creatable'] ) ) {
				continue;
			}
			if ( isset( $module['generated_type'] ) && ! in_array( $module['generated_type'], array( 'default', 'custom' ), true ) ) {
				continue;
			}
			if ( isset( $module['visible'] ) && ! $module['visible'] ) {
				continue;
			}
			$modules[ $api_name ] = ! empty( $module['plural_label'] ) ? $module['plural_label'] : $api_name;
		}
		set_transient( self::cache_key( 'modules' ), $modules, self::CACHE_TTL );
		return $modules;
	}

	/**
	 * Fields of a module: api_name => array( label, type, required, read_only, picklist ).
	 *
	 * @param string $module      Module API name.
	 * @param bool   $allow_fetch Allow fetching on unauthenticated requests (e.g. form submission).
	 * @param bool   $cache_only  When true, return cached fields only and never issue an HTTP call.
	 */
	public function get_fields( $module, $allow_fetch = false, $cache_only = false ) {
		$key    = self::cache_key( 'fields_' . md5( $module ) );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}
		if ( $cache_only ) {
			return array();
		}
		if ( ! self::may_fetch() && ! ( $allow_fetch && self::is_connected() ) ) {
			return array();
		}
		$response = $this->request( 'GET', 'settings/fields', array( 'query' => array( 'module' => $module ) ) );
		if ( is_wp_error( $response ) ) {
			return array();
		}
		$fields = array();
		foreach ( (array) ( isset( $response['body']['fields'] ) ? $response['body']['fields'] : array() ) as $field ) {
			if ( empty( $field['api_name'] ) ) {
				continue;
			}
			$read_only = ! empty( $field['read_only'] ) || ! empty( $field['field_read_only'] ) || ( isset( $field['view_type']['create'] ) && ! $field['view_type']['create'] );
			$type      = isset( $field['data_type'] ) ? $field['data_type'] : 'text';
			if ( $read_only || in_array( $field['api_name'], array( 'Created_By', 'Modified_By', 'Created_Time', 'Modified_Time' ), true ) ) {
				continue;
			}
			if ( in_array( $type, array( 'subform', 'formula', 'autonumber', 'rollup_summary', 'fileupload', 'imageupload', 'profileimage', 'multiselectlookup', 'multiuserlookup' ), true ) ) {
				continue;
			}
			$picklist = array();
			if ( ! empty( $field['pick_list_values'] ) ) {
				foreach ( $field['pick_list_values'] as $value ) {
					if ( isset( $value['actual_value'] ) ) {
						$picklist[] = $value['actual_value'];
					}
				}
			}
			$fields[ $field['api_name'] ] = array(
				'label'    => isset( $field['field_label'] ) ? $field['field_label'] : $field['api_name'],
				'type'     => $type,
				'required' => ! empty( $field['system_mandatory'] ),
				'picklist' => $picklist,
			);
		}
		set_transient( $key, $fields, self::CACHE_TTL );
		return $fields;
	}

	/**
	 * Active users for the record owner dropdown: id => "Name (email)".
	 */
	public function get_users() {
		$cached = get_transient( self::cache_key( 'users' ) );
		if ( false !== $cached ) {
			return $cached;
		}
		if ( ! self::may_fetch() ) {
			return array();
		}
		$response = $this->request( 'GET', 'users', array( 'query' => array( 'type' => 'ActiveConfirmedUsers', 'per_page' => 200 ) ) );
		if ( is_wp_error( $response ) ) {
			return array();
		}
		$users = array();
		foreach ( (array) ( isset( $response['body']['users'] ) ? $response['body']['users'] : array() ) as $user ) {
			if ( empty( $user['id'] ) ) {
				continue;
			}
			$users[ (string) $user['id'] ] = trim( ( isset( $user['full_name'] ) ? $user['full_name'] : '' ) . ( ! empty( $user['email'] ) ? ' (' . $user['email'] . ')' : '' ) );
		}
		set_transient( self::cache_key( 'users' ), $users, self::CACHE_TTL );
		return $users;
	}

	/* ---------------------------------------------------------------------
	 * Records
	 * ------------------------------------------------------------------ */

	/**
	 * Create or update one record.
	 *
	 * @return array|WP_Error array( 'id' => string, 'action' => 'insert'|'update', 'body' => array )
	 */
	public function save_record( $module, $record, $options = array() ) {
		$payload = array( 'data' => array( $record ) );
		if ( isset( $options['trigger'] ) ) {
			$payload['trigger'] = array_values( (array) $options['trigger'] );
		}
		if ( ! empty( $options['lar_id'] ) ) {
			$payload['lar_id'] = (string) $options['lar_id'];
		}

		$path = rawurlencode( $module );
		if ( 'insert' !== ( isset( $options['mode'] ) ? $options['mode'] : 'upsert' ) ) {
			$path .= '/upsert';
			if ( ! empty( $options['duplicate_check_fields'] ) ) {
				$payload['duplicate_check_fields'] = array_values( $options['duplicate_check_fields'] );
			}
		}

		$response = $this->request( 'POST', $path, array( 'json' => $payload ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$item = isset( $response['body']['data'][0] ) ? $response['body']['data'][0] : array();
		if ( empty( $item['details']['id'] ) || ( isset( $item['status'] ) && 'success' !== $item['status'] ) ) {
			return new WP_Error( 'zcei_record_error', self::error_message( $response['body'], $response['code'] ), array( 'body' => $response['body'] ) );
		}

		return array(
			'id'     => (string) $item['details']['id'],
			'action' => isset( $item['action'] ) ? $item['action'] : 'insert',
			'body'   => $response['body'],
		);
	}

	/**
	 * Whether a record already matches every one of the given field values.
	 *
	 * @param string $module Module API name.
	 * @param array  $values Zoho API name => value, e.g., the record about to be saved.
	 * @param array  $fields Zoho API names to match on, e.g., array( 'Email' ).
	 * @return bool|WP_Error False when a match field has no value, because Zoho then creates a new record.
	 */
	public function record_exists( $module, $values, $fields ) {
		$parts = array();
		foreach ( (array) $fields as $field ) {
			$value = isset( $values[ $field ] ) && ! is_array( $values[ $field ] ) ? trim( (string) $values[ $field ] ) : '';
			if ( '' === $value ) {
				return false;
			}
			$parts[] = '(' . $field . ':equals:' . addcslashes( $value, '\\()' ) . ')';
		}
		if ( empty( $parts ) ) {
			return false;
		}

		$response = $this->request(
			'GET',
			rawurlencode( $module ) . '/search',
			array(
				'query' => array(
					'criteria' => count( $parts ) > 1 ? '(' . implode( 'and', $parts ) . ')' : $parts[0],
					'per_page' => 1,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		// Zoho answers 204 with no body when nothing matches.
		return ! empty( $response['body']['data'] );
	}

	public function add_tags( $module, $record_id, $tags ) {
		$tags = array_values( array_filter( array_map( 'trim', (array) $tags ), 'strlen' ) );
		if ( empty( $tags ) ) {
			return true;
		}
		$payload = array(
			'tags' => array_map(
				function ( $name ) {
					return array( 'name' => $name );
				},
				$tags
			),
		);
		return $this->request( 'POST', rawurlencode( $module ) . '/' . rawurlencode( $record_id ) . '/actions/add_tags', array( 'json' => $payload ) );
	}

	public function add_note( $module, $record_id, $title, $content ) {
		$payload = array(
			'data' => array(
				array(
					'Note_Title'   => $title,
					'Note_Content' => $content,
				),
			),
		);
		return $this->request( 'POST', rawurlencode( $module ) . '/' . rawurlencode( $record_id ) . '/Notes', array( 'json' => $payload ) );
	}

	public function upload_attachment( $module, $record_id, $path, $filename = '' ) {
		if ( ! is_readable( $path ) ) {
			/* translators: %s: file name */
			return new WP_Error( 'zcei_file_missing', sprintf( __( 'Uploaded file %s is no longer on the server.', 'zoho-crm-elementor' ), basename( $path ) ) );
		}
		$max_bytes = 20 * MB_IN_BYTES;
		$size      = filesize( $path );
		if ( false === $size || $size > $max_bytes ) {
			/* translators: %s: file name */
			return new WP_Error( 'zcei_file_too_large', sprintf( __( 'Uploaded file %s exceeds Zoho CRM\'s 20 MB attachment limit.', 'zoho-crm-elementor' ), basename( $path ) ) );
		}
		$filetype = wp_check_filetype( $path );
		return $this->request(
			'POST',
			rawurlencode( $module ) . '/' . rawurlencode( $record_id ) . '/Attachments',
			array(
				'timeout'   => 60,
				'multipart' => array(
					array(
						'name'     => 'file',
						'filename' => $filename ? $filename : basename( $path ),
						'type'     => ! empty( $filetype['type'] ) ? $filetype['type'] : 'application/octet-stream',
						'contents' => file_get_contents( $path ), // phpcs:ignore WordPress.WP.AlternativeFunctions
					),
				),
			)
		);
	}

	public function get_record( $module, $record_id ) {
		return $this->request( 'GET', rawurlencode( $module ) . '/' . rawurlencode( $record_id ) );
	}

	public function delete_record( $module, $record_id ) {
		return $this->request( 'DELETE', rawurlencode( $module ), array( 'query' => array( 'ids' => $record_id ) ) );
	}
}
