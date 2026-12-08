<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports the connection and integrations from the "Integrations of Zoho CRM with
 * Elementor Form Pro" plugin by Forms Integrations (table {prefix}izcrmef_flow).
 */
class ZCEI_Migrator {

	public static function legacy_table() {
		global $wpdb;
		return $wpdb->prefix . 'izcrmef_flow';
	}

	public static function legacy_flows() {
		global $wpdb;
		$table = self::legacy_table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB
			return array();
		}
		$rows  = $wpdb->get_results( "SELECT id, name, status, flow_details, updated_at FROM {$table} ORDER BY updated_at DESC, id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB
		$flows = array();
		foreach ( (array) $rows as $row ) {
			$details = json_decode( $row['flow_details'], true );
			if ( is_array( $details ) ) {
				$row['details'] = $details;
				$flows[]        = $row;
			}
		}
		return $flows;
	}

	public static function legacy_available() {
		foreach ( self::legacy_flows() as $flow ) {
			if ( ! empty( $flow['details']['tokenDetails']['refresh_token'] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function data_center_key( $legacy ) {
		$map = array(
			'com'    => 'us',
			'eu'     => 'eu',
			'uk'     => 'uk',
			'in'     => 'in',
			'com.au' => 'au',
			'jp'     => 'jp',
			'ca'     => 'ca',
			'sa'     => 'sa',
			'com.cn' => 'cn',
		);
		return isset( $map[ $legacy ] ) ? $map[ $legacy ] : 'us';
	}

	/**
	 * Copy the client credentials and refresh token of the most recently used legacy
	 * integration whose token still works.
	 *
	 * @return true|WP_Error
	 */
	public static function import_connection() {
		$flows = self::legacy_flows();
		if ( empty( $flows ) ) {
			return new WP_Error( 'zcei_no_legacy', __( 'No integrations from the Forms Integrations plugin were found.', 'zoho-crm-elementor' ) );
		}

		$previous_settings   = ZCEI_API::settings();
		$previous_connection = ZCEI_API::connection();
		$last_error          = null;

		foreach ( $flows as $flow ) {
			$d = $flow['details'];
			if ( empty( $d['tokenDetails']['refresh_token'] ) || empty( $d['clientId'] ) || empty( $d['clientSecret'] ) ) {
				continue;
			}
			$dc           = self::data_center_key( isset( $d['dataCenter'] ) ? $d['dataCenter'] : 'com' );
			$raw_accounts = ! empty( $d['accountServer'] ) ? untrailingslashit( rawurldecode( (string) $d['accountServer'] ) ) : '';
			$accounts     = $raw_accounts ? ZCEI_OAuth::valid_accounts_server( $raw_accounts ) : ZCEI_API::accounts_server( $dc );
			if ( ! $accounts ) {
				$accounts = ZCEI_API::accounts_server( $dc );
			}
			$raw_api_domain = ! empty( $d['tokenDetails']['api_domain'] ) ? stripslashes( (string) $d['tokenDetails']['api_domain'] ) : '';
			$api_domain     = $raw_api_domain ? ZCEI_API::valid_api_domain( $raw_api_domain ) : false;

			ZCEI_API::update_settings(
				array(
					'data_center'   => $dc,
					'client_id'     => $d['clientId'],
					'client_secret' => ZCEI_Crypto::encrypt( $d['clientSecret'] ),
				)
			);
			ZCEI_API::save_connection(
				array(
					'refresh_token'   => ZCEI_Crypto::encrypt( $d['tokenDetails']['refresh_token'] ),
					'access_token'    => '',
					'expires_at'      => 0,
					'api_domain'      => $api_domain ? $api_domain : 'https://www.zohoapis.com',
					'accounts_server' => $accounts,
					'scope'           => isset( $d['tokenDetails']['scope'] ) ? $d['tokenDetails']['scope'] : '',
					'connected_at'    => time(),
					'source'          => 'import',
				)
			);

			$api   = new ZCEI_API();
			$token = $api->get_access_token( true );
			if ( ! is_wp_error( $token ) ) {
				ZCEI_API::clear_cache();
				ZCEI_API::refresh_identity();
				return true;
			}
			$last_error = $token;
		}

		// Nothing worked: restore what was there before.
		update_option( ZCEI_API::SETTINGS_OPTION, $previous_settings, false );
		ZCEI_API::save_connection( $previous_connection );
		return $last_error ? $last_error : new WP_Error( 'zcei_no_token', __( 'None of the existing integrations has a usable Zoho token.', 'zoho-crm-elementor' ) );
	}

	private static function legacy_field_id( $form_field ) {
		if ( preg_match( '/^fields\.([\w-]+)\.(raw_value|value)$/', (string) $form_field, $m ) ) {
			return $m[1];
		}
		return '';
	}

	private static function operator( $logic ) {
		$map = array(
			'equal'       => 'equals',
			'not_equal'   => 'not_equals',
			'contain'     => 'contains',
			'not_contain' => 'not_contains',
			'greater'     => 'greater_than',
			'less'        => 'less_than',
		);
		return isset( $map[ $logic ] ) ? $map[ $logic ] : '';
	}

	/**
	 * Group the legacy integrations by Elementor form and convert each group to the
	 * Zoho CRM action's settings.
	 *
	 * @return array List of array( post_id, form_id, flows, settings, warnings ).
	 */
	public static function plan() {
		$groups = array();
		foreach ( array_reverse( self::legacy_flows() ) as $flow ) {
			$d       = $flow['details'];
			$form_id = '';
			$post_id = 0;
			foreach ( (array) ( isset( $d['fields'] ) ? $d['fields'] : array() ) as $field ) {
				if ( isset( $field['name'] ) && 'id' === $field['name'] ) {
					$form_id = $field['value'];
				}
				if ( isset( $field['name'] ) && 'form_post_id' === $field['name'] ) {
					$post_id = (int) $field['value'];
				}
			}
			if ( ! $form_id && ! empty( $d['primaryKey'][0]['value'] ) ) {
				$form_id = $d['primaryKey'][0]['value'];
			}
			$key = $post_id . ':' . $form_id;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'post_id'  => $post_id,
					'form_id'  => $form_id,
					'flows'    => array(),
					'settings' => array(),
					'warnings' => array(),
				);
			}
			$groups[ $key ]['flows'][] = $flow;
		}

		foreach ( $groups as &$group ) {
			$group = self::convert_group( $group );
		}
		unset( $group );
		return array_values( $groups );
	}

	private static function convert_group( $group ) {
		$first    = $group['flows'][0]['details'];
		$module   = isset( $first['module'] ) ? $first['module'] : 'Leads';
		$warnings = array();

		// Field mapping (from the first integration; the others are compared against it).
		$field_map = array();
		foreach ( (array) ( isset( $first['field_map'] ) ? $first['field_map'] : array() ) as $map ) {
			if ( empty( $map['zohoFormField'] ) ) {
				continue;
			}
			if ( isset( $map['formField'] ) && 'custom' === $map['formField'] ) {
				$field_map[] = array(
					'zoho_field'   => $map['zohoFormField'],
					'source'       => 'static',
					'static_value' => isset( $map['customValue'] ) ? $map['customValue'] : '',
				);
				continue;
			}
			$field_id = self::legacy_field_id( isset( $map['formField'] ) ? $map['formField'] : '' );
			if ( '' === $field_id ) {
				/* translators: %s: Zoho field */
				$warnings[] = sprintf( __( 'Mapping to %s uses an unsupported source and was skipped.', 'zoho-crm-elementor' ), $map['zohoFormField'] );
				continue;
			}
			$field_map[] = array(
				'zoho_field'    => $map['zohoFormField'],
				'source'        => 'form_field',
				'form_field_id' => $field_id,
			);
		}

		$static_tags = array();
		$tag_rules   = array();
		$conditions  = array();
		$all_conditional = true;
		$triggers    = array();
		$duplicate   = array();
		$mode        = 'upsert';
		$owner       = '';
		$lar_id      = '';

		foreach ( $group['flows'] as $flow ) {
			$d       = $flow['details'];
			$actions = isset( $d['actions'] ) ? $d['actions'] : array();
			$tags    = ZCEI_Submission::split_list( isset( $actions['tag_rec'] ) ? $actions['tag_rec'] : '' );

			if ( isset( $d['module'] ) && $d['module'] !== $module ) {
				/* translators: 1: integration name, 2: module */
				$warnings[] = sprintf( __( 'Integration "%1$s" sends to %2$s, a different module. Only one module per form is supported; it was not migrated.', 'zoho-crm-elementor' ), $flow['name'], $d['module'] );
				continue;
			}
			if ( wp_json_encode( isset( $d['field_map'] ) ? $d['field_map'] : array() ) !== wp_json_encode( isset( $first['field_map'] ) ? $first['field_map'] : array() ) ) {
				$a = isset( $d['field_map'] ) ? $d['field_map'] : array();
				$b = isset( $first['field_map'] ) ? $first['field_map'] : array();
				$normalize = function ( $maps ) {
					$out = array();
					foreach ( (array) $maps as $m ) {
						$out[] = ( isset( $m['zohoFormField'] ) ? $m['zohoFormField'] : '' ) . '=' . ( isset( $m['formField'] ) ? $m['formField'] : '' ) . ( isset( $m['customValue'] ) ? ':' . $m['customValue'] : '' );
					}
					sort( $out );
					return $out;
				};
				if ( $normalize( $a ) !== $normalize( $b ) ) {
					/* translators: %s: integration name */
					$warnings[] = sprintf( __( 'Integration "%s" maps fields differently from the first integration on this form. The first integration\'s mapping was used.', 'zoho-crm-elementor' ), $flow['name'] );
				}
			}

			foreach ( array( 'workflow', 'approval', 'blueprint' ) as $trigger ) {
				if ( ! empty( $actions[ $trigger ] ) ) {
					$triggers[] = $trigger;
				}
			}
			if ( ! empty( $actions['owner'] ) ) {
				$owner = (string) $actions['owner'];
			}
			if ( ! empty( $actions['assignment_rules'] ) ) {
				$lar_id = (string) $actions['assignment_rules'];
			}
			if ( ! empty( $actions['upsert']['crmField'] ) ) {
				foreach ( (array) $actions['upsert']['crmField'] as $f ) {
					if ( ! empty( $f['i'] ) ) {
						$duplicate[] = $f['i'];
					}
				}
			}

			// Conditions.
			$logics      = array();
			$conditional = isset( $d['condition']['action_behavior'] ) && 'cond' === $d['condition']['action_behavior'];
			if ( $conditional ) {
				foreach ( (array) $d['condition']['logics'] as $logic ) {
					if ( is_array( $logic ) && ! empty( $logic['field'] ) && ! empty( $logic['logic'] ) ) {
						$operator = self::operator( $logic['logic'] );
						$field_id = self::legacy_field_id( $logic['field'] );
						if ( ! $operator || ! $field_id ) {
							/* translators: %s: integration name */
							$warnings[] = sprintf( __( 'Integration "%s" has a condition that could not be converted.', 'zoho-crm-elementor' ), $flow['name'] );
							continue;
						}
						$logics[] = array(
							'field_id' => $field_id,
							'operator' => $operator,
							'value'    => isset( $logic['val'] ) ? $logic['val'] : '',
						);
					}
				}
				if ( count( $logics ) > 1 ) {
					/* translators: %s: integration name */
					$warnings[] = sprintf( __( 'Integration "%s" combines several conditions; only the first was used.', 'zoho-crm-elementor' ), $flow['name'] );
				}
			}

			if ( $conditional && ! empty( $logics ) ) {
				$conditions[] = $logics[0];
				if ( $tags ) {
					$tag_rules[] = $logics[0] + array( 'tags' => implode( ', ', $tags ) );
				}
			} else {
				$all_conditional = false;
				$static_tags     = array_merge( $static_tags, $tags );
			}
		}

		$settings = array(
			'zcei_module'           => $module,
			'zcei_record_mode'      => $mode,
			'zcei_duplicate_fields' => implode( ', ', array_unique( $duplicate ) ),
			'zcei_field_map'        => self::with_ids( $field_map ),
			'zcei_tags'             => implode( ', ', array_unique( $static_tags ) ),
			'zcei_tag_rules'        => self::with_ids( $tag_rules ),
			'zcei_condition_mode'   => $all_conditional && $conditions ? 'any' : 'always',
			'zcei_conditions'       => $all_conditional ? self::with_ids( $conditions ) : array(),
			'zcei_owner'            => $owner,
			'zcei_lar_id'           => $lar_id,
			'zcei_triggers'         => array_values( array_unique( $triggers ) ),
			'zcei_note_enable'      => '',
			'zcei_send_empty'       => '',
		);

		$group['settings'] = $settings;
		$group['warnings'] = array_values( array_unique( $warnings ) );
		return $group;
	}

	/**
	 * Elementor repeater rows carry a short unique _id.
	 */
	private static function with_ids( $rows ) {
		foreach ( $rows as &$row ) {
			$row['_id'] = substr( md5( wp_json_encode( $row ) . wp_rand() ), 0, 7 );
		}
		unset( $row );
		return array_values( $rows );
	}

	/**
	 * Write the planned settings into each Elementor form and add the Zoho CRM action.
	 *
	 * @return array Report lines.
	 */
	public static function apply( $plan, $dry_run = true ) {
		$report = array();
		foreach ( $plan as $group ) {
			$label = sprintf( 'post %d, form %s', $group['post_id'], $group['form_id'] );
			if ( ! class_exists( '\Elementor\Plugin' ) ) {
				$report[] = array( 'error', $label, __( 'Elementor is not active.', 'zoho-crm-elementor' ) );
				continue;
			}
			$document = \Elementor\Plugin::$instance->documents->get( $group['post_id'] );
			if ( ! $document ) {
				$report[] = array( 'error', $label, __( 'The page or template could not be loaded.', 'zoho-crm-elementor' ) );
				continue;
			}
			$elements = $document->get_elements_data();
			$found    = false;
			$elements = self::update_element( $elements, $group['form_id'], $group['settings'], $found );
			if ( ! $found ) {
				$report[] = array( 'error', $label, __( 'The form widget was not found on the page.', 'zoho-crm-elementor' ) );
				continue;
			}
			if ( $dry_run ) {
				$report[] = array( 'dry-run', $label, __( 'Ready to update.', 'zoho-crm-elementor' ) );
				continue;
			}
			$saved    = $document->save( array( 'elements' => $elements ) );
			$report[] = $saved ? array( 'updated', $label, __( 'Zoho CRM action added.', 'zoho-crm-elementor' ) ) : array( 'error', $label, __( 'Elementor did not save the document. Run the command with --user=<administrator>.', 'zoho-crm-elementor' ) );
		}
		return $report;
	}

	private static function update_element( $elements, $form_id, $settings, &$found ) {
		foreach ( $elements as &$element ) {
			if ( isset( $element['id'] ) && $element['id'] === $form_id && isset( $element['widgetType'] ) && 'form' === $element['widgetType'] ) {
				$actions = isset( $element['settings']['submit_actions'] ) ? (array) $element['settings']['submit_actions'] : array( 'email' );
				if ( ! in_array( ZCEI_Elementor_Action_Name::NAME, $actions, true ) ) {
					$actions[] = ZCEI_Elementor_Action_Name::NAME;
				}
				$element['settings']['submit_actions'] = array_values( $actions );
				$element['settings']                   = array_merge( $element['settings'], $settings );
				$found                                 = true;
			}
			if ( ! empty( $element['elements'] ) ) {
				$element['elements'] = self::update_element( $element['elements'], $form_id, $settings, $found );
			}
		}
		unset( $element );
		return $elements;
	}
}

/**
 * The action name without loading Elementor's Action_Base.
 */
class ZCEI_Elementor_Action_Name {
	const NAME = 'zcei_zoho_crm';
}
