<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns an Elementor form submission into a Zoho CRM request, and sends that request.
 *
 * A "request" is a plain array so it can be stored in the activity log and resent later:
 * module, mode, record, new_only_record, duplicate_check_fields, trigger, lar_id, tags, note,
 * attachments, form_name, post_id. "new_only_record" holds the fields sent only when the
 * submission creates a record (placeholder values and rows marked "only for new records").
 */
class ZCEI_Submission {

	/**
	 * How long a saved record counts as existing without a Zoho search.
	 */
	const RECENT_SECONDS = 10 * MINUTE_IN_SECONDS;

	/* ---------------------------------------------------------------------
	 * Building the request
	 * ------------------------------------------------------------------ */

	/**
	 * @param \ElementorPro\Modules\Forms\Classes\Form_Record $record
	 * @param array                                           $settings Form widget settings.
	 * @return array array( 'skip' => string ) when the send conditions are not met, otherwise the request.
	 */
	public static function build_from_elementor( $record, $settings ) {
		$fields = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $field ) {
			$fields[ $id ] = array(
				'title' => isset( $field['title'] ) ? $field['title'] : $id,
				'type'  => isset( $field['type'] ) ? $field['type'] : 'text',
				'value' => isset( $field['value'] ) ? $field['value'] : '',
				'raw'   => isset( $field['raw_value'] ) ? $field['raw_value'] : '',
			);
		}

		$context = array(
			'form_name'  => isset( $settings['form_name'] ) ? $settings['form_name'] : '',
			'post_id'    => isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'page_url'   => isset( $_POST['referrer'] ) ? esc_url_raw( wp_unslash( $_POST['referrer'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'page_title' => isset( $_POST['referer_title'] ) ? sanitize_text_field( wp_unslash( $_POST['referer_title'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'remote_ip'  => class_exists( '\ElementorPro\Core\Utils' ) ? \ElementorPro\Core\Utils::get_client_ip() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' ),
			'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
		);

		$replace = function ( $text ) use ( $record, $fields ) {
			$text = (string) $text;
			if ( false !== strpos( $text, '[all-fields]' ) ) {
				$text = str_replace( '[all-fields]', self::all_fields_text( $fields ), $text );
			}
			return $record->replace_setting_shortcodes( $text );
		};

		$files = (array) $record->get( 'files' );

		return self::build( $settings, $fields, $context, $replace, $files );
	}

	/**
	 * Core builder, independent of Elementor so it can be exercised from WP-CLI.
	 *
	 * @param array    $settings Action settings (zcei_* keys).
	 * @param array    $fields   id => array( title, type, value, raw ).
	 * @param array    $context  form_name, post_id, page_url, page_title, remote_ip, user_agent.
	 * @param callable $replace  Replaces [field id="..."] and [all-fields] in text settings.
	 * @param array    $files    Elementor uploaded files: id => array( url => [], path => [] ).
	 */
	public static function build( $settings, $fields, $context, $replace, $files = array() ) {
		$get = function ( $key, $default = '' ) use ( $settings ) {
			return isset( $settings[ $key ] ) && '' !== $settings[ $key ] && null !== $settings[ $key ] ? $settings[ $key ] : $default;
		};

		// 1. Send conditions.
		$mode       = $get( 'zcei_condition_mode', 'always' );
		$conditions = array_filter(
			(array) $get( 'zcei_conditions', array() ),
			function ( $rule ) {
				return ! empty( $rule['field_id'] );
			}
		);
		if ( 'always' !== $mode && ! empty( $conditions ) ) {
			$results = array();
			foreach ( $conditions as $rule ) {
				$results[] = self::evaluate( $rule, $fields );
			}
			$passed = 'all' === $mode ? ! in_array( false, $results, true ) : in_array( true, $results, true );
			if ( ! $passed ) {
				return array( 'skip' => __( 'Send conditions were not met, so nothing was sent to Zoho CRM.', 'zoho-crm-elementor' ) );
			}
		}

		$module      = $get( 'zcei_module', 'Leads' );
		$api         = new ZCEI_API();
		$meta_fields = $api->get_fields( $module, true );
		$send_empty  = 'yes' === $get( 'zcei_send_empty', '' );

		// 2. Field mapping.
		$record   = array();
		$new_only = array();
		foreach ( (array) $get( 'zcei_field_map', array() ) as $map ) {
			$zoho_field = isset( $map['zoho_field'] ) ? $map['zoho_field'] : '';
			if ( '_custom' === $zoho_field || '' === $zoho_field ) {
				$zoho_field = isset( $map['zoho_field_custom'] ) ? trim( $map['zoho_field_custom'] ) : '';
			}
			if ( '' === $zoho_field ) {
				continue;
			}

			$source = isset( $map['source'] ) ? $map['source'] : 'form_field';
			$value  = '';
			if ( 'static' === $source ) {
				$value = call_user_func( $replace, isset( $map['static_value'] ) ? $map['static_value'] : '' );
			} elseif ( 'meta' === $source ) {
				$value = self::meta_value( isset( $map['meta_key'] ) ? $map['meta_key'] : '', $context, $fields );
			} else {
				$field_id = isset( $map['form_field_id'] ) ? trim( $map['form_field_id'] ) : '';
				if ( isset( $fields[ $field_id ] ) ) {
					$raw   = $fields[ $field_id ]['raw'];
					$value = is_array( $raw ) ? $raw : $fields[ $field_id ]['value'];
				}
			}

			$is_empty      = is_array( $value ) ? ! array_filter( array_map( 'trim', array_map( 'strval', $value ) ), 'strlen' ) : '' === trim( (string) $value );
			$from_fallback = false;
			if ( $is_empty && isset( $map['fallback'] ) && '' !== trim( (string) $map['fallback'] ) ) {
				$value         = call_user_func( $replace, $map['fallback'] );
				$from_fallback = true;
			}

			$type      = isset( $meta_fields[ $zoho_field ]['type'] ) ? $meta_fields[ $zoho_field ]['type'] : '';
			$converted = self::convert( $value, $type );
			if ( null === $converted ) {
				if ( $send_empty ) {
					$record[ $zoho_field ] = null;
				}
				continue;
			}

			// Placeholder values and rows marked "only for new records" are sent only when the
			// submission creates a record, so they never replace data already in Zoho.
			if ( $from_fallback || 'yes' === ( isset( $map['only_new'] ) ? $map['only_new'] : '' ) ) {
				$new_only[ $zoho_field ] = $converted;
			} else {
				$record[ $zoho_field ] = $converted;
			}
		}

		$owner = $get( 'zcei_owner', '' );
		if ( '' !== $owner && ! isset( $record['Owner'] ) ) {
			$record['Owner'] = array( 'id' => (string) $owner );
		}

		// 3. Tags.
		$tags = self::split_list( $get( 'zcei_tags', '' ) );
		foreach ( (array) $get( 'zcei_tag_rules', array() ) as $rule ) {
			if ( ! empty( $rule['field_id'] ) && self::evaluate( $rule, $fields ) ) {
				$tags = array_merge( $tags, self::split_list( isset( $rule['tags'] ) ? $rule['tags'] : '' ) );
			}
		}
		$tags = array_values( array_unique( $tags ) );

		// 4. Note.
		$note = null;
		if ( 'yes' === $get( 'zcei_note_enable', '' ) ) {
			$content = trim( call_user_func( $replace, $get( 'zcei_note_content', '[all-fields]' ) ) );
			if ( '' !== $content ) {
				$note = array(
					'title'   => wp_strip_all_tags( call_user_func( $replace, $get( 'zcei_note_title', __( 'Website form submission', 'zoho-crm-elementor' ) ) ) ),
					'content' => $content,
				);
			}
		}

		// 5. Attachments from upload fields.
		$attachments = array();
		foreach ( self::split_list( $get( 'zcei_attachment_fields', '' ) ) as $field_id ) {
			if ( empty( $files[ $field_id ]['path'] ) ) {
				continue;
			}
			foreach ( (array) $files[ $field_id ]['path'] as $path ) {
				if ( $path ) {
					$attachments[] = array(
						'path' => $path,
						'name' => basename( $path ),
					);
				}
			}
		}

		// 6. Record options.
		$triggers = $get( 'zcei_triggers', array() );
		$triggers = is_array( $triggers ) ? array_values( array_intersect( $triggers, array( 'workflow', 'approval', 'blueprint' ) ) ) : array();

		return array(
			'module'                 => $module,
			'mode'                   => 'insert' === $get( 'zcei_record_mode', 'upsert' ) ? 'insert' : 'upsert',
			'record'                 => $record,
			'new_only_record'        => $new_only,
			'duplicate_check_fields' => self::split_list( $get( 'zcei_duplicate_fields', '' ) ),
			'trigger'                => $triggers,
			'lar_id'                 => trim( (string) $get( 'zcei_lar_id', '' ) ),
			'tags'                   => $tags,
			'note'                   => $note,
			'attachments'            => $attachments,
			'form_name'              => isset( $context['form_name'] ) ? $context['form_name'] : '',
			'post_id'                => isset( $context['post_id'] ) ? (int) $context['post_id'] : 0,
		);
	}

	public static function split_list( $text ) {
		if ( is_array( $text ) ) {
			return array_values( array_filter( array_map( 'trim', $text ), 'strlen' ) );
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $text ) ), 'strlen' ) );
	}

	private static function all_fields_text( $fields ) {
		$lines = array();
		foreach ( $fields as $field ) {
			if ( in_array( $field['type'], array( 'html', 'step', 'honeypot', 'recaptcha', 'recaptcha_v3', 'upload' ), true ) ) {
				continue;
			}
			$value = is_array( $field['raw'] ) ? implode( ', ', $field['raw'] ) : $field['value'];
			if ( '' === trim( (string) $value ) ) {
				continue;
			}
			$lines[] = $field['title'] . ': ' . $value;
		}
		return implode( "\n", $lines );
	}

	private static function meta_value( $key, $context, $fields ) {
		switch ( $key ) {
			case 'page_url':
			case 'page_title':
			case 'remote_ip':
			case 'user_agent':
			case 'form_name':
				return isset( $context[ $key ] ) ? $context[ $key ] : '';
			case 'date':
				return wp_date( 'Y-m-d' );
			case 'datetime':
				return wp_date( 'c' );
			case 'all_fields':
				return self::all_fields_text( $fields );
		}
		return '';
	}

	/**
	 * Evaluate a rule (field_id, operator, value) against the submitted fields.
	 * Checkbox and multi-select fields match "equals" when any selected option equals the value.
	 */
	public static function evaluate( $rule, $fields ) {
		$field_id = isset( $rule['field_id'] ) ? trim( $rule['field_id'] ) : '';
		$operator = isset( $rule['operator'] ) ? $rule['operator'] : 'equals';
		$expected = isset( $rule['value'] ) ? self::lower( trim( (string) $rule['value'] ) ) : '';

		$items = array();
		if ( isset( $fields[ $field_id ] ) ) {
			$raw   = $fields[ $field_id ]['raw'];
			$items = is_array( $raw ) ? $raw : array( $fields[ $field_id ]['value'] );
		}
		$items  = array_map(
			function ( $item ) {
				return self::lower( trim( (string) $item ) );
			},
			$items
		);
		$joined = implode( ', ', array_filter( $items, 'strlen' ) );

		switch ( $operator ) {
			case 'not_equals':
				return ! in_array( $expected, $items, true ) && $joined !== $expected;
			case 'contains':
				return '' !== $expected && false !== strpos( $joined, $expected );
			case 'not_contains':
				return '' === $expected || false === strpos( $joined, $expected );
			case 'is_empty':
				return '' === $joined;
			case 'not_empty':
				return '' !== $joined;
			case 'greater_than':
				return is_numeric( $joined ) && is_numeric( $expected ) && (float) $joined > (float) $expected;
			case 'less_than':
				return is_numeric( $joined ) && is_numeric( $expected ) && (float) $joined < (float) $expected;
			case 'equals':
			default:
				return in_array( $expected, $items, true ) || $joined === $expected;
		}
	}

	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
	}

	/**
	 * Convert a submitted value to the shape Zoho expects for the field type.
	 * Returns null for empty values.
	 */
	public static function convert( $value, $type ) {
		if ( is_array( $value ) ) {
			$value = array_values( array_filter( array_map( 'trim', array_map( 'strval', $value ) ), 'strlen' ) );
			if ( empty( $value ) ) {
				return null;
			}
		} else {
			$value = trim( (string) $value );
			if ( '' === $value ) {
				return null;
			}
		}

		switch ( $type ) {
			case 'multiselectpicklist':
				return is_array( $value ) ? $value : self::split_list( $value );

			case 'boolean':
				$text = self::lower( is_array( $value ) ? implode( ',', $value ) : $value );
				return ! in_array( $text, array( '0', 'false', 'no', 'off', 'n' ), true );

			case 'integer':
			case 'bigint':
				$number = preg_replace( '/[^0-9\-]/', '', is_array( $value ) ? reset( $value ) : $value );
				return '' === $number || '-' === $number ? null : (int) $number;

			case 'double':
			case 'currency':
			case 'decimal':
			case 'percent':
				$number = preg_replace( '/[^0-9.\-]/', '', is_array( $value ) ? reset( $value ) : $value );
				return is_numeric( $number ) ? (float) $number : null;

			case 'date':
				$text = is_array( $value ) ? reset( $value ) : $value;
				try {
					$date = new DateTimeImmutable( $text, wp_timezone() );
					return $date->format( 'Y-m-d' );
				} catch ( Exception $e ) {
					return $text;
				}

			case 'datetime':
				$text = is_array( $value ) ? reset( $value ) : $value;
				try {
					$date = new DateTime( $text, wp_timezone() );
					return $date->format( 'c' );
				} catch ( Exception $e ) {
					return $text;
				}

			case 'ownerlookup':
			case 'lookup':
				return array( 'id' => is_array( $value ) ? (string) reset( $value ) : $value );

			default:
				return is_array( $value ) ? implode( ', ', $value ) : $value;
		}
	}

	/* ---------------------------------------------------------------------
	 * Sending the request
	 * ------------------------------------------------------------------ */

	/**
	 * Send a built request to Zoho CRM and log the outcome.
	 *
	 * @return array status (success|warning|error), message, record_id, log_id
	 */
	public static function send( $request, $log_note = '' ) {
		$api      = new ZCEI_API();
		$warnings = array();
		$log      = array(
			'form_name' => $request['form_name'],
			'post_id'   => $request['post_id'],
			'module'    => $request['module'],
			'request'   => $request,
		);

		// Fields marked "only for new records" (and placeholder values) are added only when no
		// existing record matches, so they never replace data already in Zoho.
		$record   = $request['record'];
		$kept     = array();
		$new_only = isset( $request['new_only_record'] ) && is_array( $request['new_only_record'] ) ? $request['new_only_record'] : array();
		if ( $new_only ) {
			$existing = self::has_existing_record( $api, $request, $new_only );
			if ( true === $existing ) {
				$kept = array_keys( $new_only );
			} else {
				$record = array_merge( $new_only, $record );
				if ( is_wp_error( $existing ) ) {
					/* translators: %s: error message */
					$log_note = trim( $log_note . ' ' . sprintf( __( 'Could not check for an existing record (%s), so the fields for new records were sent.', 'zoho-crm-elementor' ), $existing->get_error_message() ) );
				}
			}
		}

		$result = $api->save_record(
			$request['module'],
			$record,
			array(
				'mode'                   => $request['mode'],
				'duplicate_check_fields' => $request['duplicate_check_fields'],
				'trigger'                => $request['trigger'],
				'lar_id'                 => $request['lar_id'],
			)
		);

		if ( is_wp_error( $result ) ) {
			$data    = $result->get_error_data();
			$message = $result->get_error_message();
			$log_id  = ZCEI_Log::add(
				$log + array(
					'status'   => 'error',
					'message'  => trim( $log_note . ' ' . $message ),
					'response' => isset( $data['body'] ) ? $data['body'] : null,
				)
			);
			self::notify_failure( $request, $message, $log_id );
			return array(
				'status'    => 'error',
				'message'   => $message,
				'record_id' => '',
				'log_id'    => $log_id,
			);
		}

		$record_id = $result['id'];
		self::remember_record( $request, array_merge( $new_only, $record ), $record_id );
		$tags_ok = false;
		$note_ok   = false;
		$attached  = 0;

		if ( ! empty( $request['tags'] ) ) {
			$tag_result = $api->add_tags( $request['module'], $record_id, $request['tags'] );
			if ( is_wp_error( $tag_result ) ) {
				/* translators: %s: error message */
				$warnings[] = sprintf( __( 'Tags not added: %s', 'zoho-crm-elementor' ), $tag_result->get_error_message() );
			} else {
				$tags_ok = true;
			}
		}

		if ( ! empty( $request['note'] ) ) {
			$note_result = $api->add_note( $request['module'], $record_id, $request['note']['title'], $request['note']['content'] );
			if ( is_wp_error( $note_result ) ) {
				/* translators: %s: error message */
				$warnings[] = sprintf( __( 'Note not added: %s', 'zoho-crm-elementor' ), $note_result->get_error_message() );
			} else {
				$note_ok = true;
			}
		}

		foreach ( (array) $request['attachments'] as $file ) {
			$file_result = $api->upload_attachment( $request['module'], $record_id, $file['path'], $file['name'] );
			if ( is_wp_error( $file_result ) ) {
				/* translators: 1: file name, 2: error message */
				$warnings[] = sprintf( __( 'Attachment %1$s not uploaded: %2$s', 'zoho-crm-elementor' ), $file['name'], $file_result->get_error_message() );
			} else {
				++$attached;
			}
		}

		$action  = 'update' === $result['action'] ? __( 'Updated existing record', 'zoho-crm-elementor' ) : __( 'Created record', 'zoho-crm-elementor' );
		$details = array();
		if ( $tags_ok ) {
			/* translators: %s: comma-separated tags */
			$details[] = sprintf( __( 'tags: %s', 'zoho-crm-elementor' ), implode( ', ', $request['tags'] ) );
		}
		if ( $note_ok ) {
			$details[] = __( 'note added', 'zoho-crm-elementor' );
		}
		if ( $kept ) {
			/* translators: %s: comma-separated Zoho field names */
			$details[] = sprintf( __( 'existing values kept for: %s', 'zoho-crm-elementor' ), implode( ', ', $kept ) );
		}
		if ( $attached > 0 ) {
			/* translators: %d: number of files */
			$details[] = sprintf( _n( '%d file attached', '%d files attached', $attached, 'zoho-crm-elementor' ), $attached );
		}
		$message = $action . ( $details ? ' (' . implode( '; ', $details ) . ')' : '' ) . '.';
		if ( $warnings ) {
			$message .= ' ' . implode( ' ', $warnings );
		}

		$status = $warnings ? 'warning' : 'success';
		$log_id = ZCEI_Log::add(
			$log + array(
				'status'        => $status,
				'record_id'     => $record_id,
				'record_action' => $result['action'],
				'message'       => trim( $log_note . ' ' . $message ),
				'response'      => $result['body'],
			)
		);

		if ( $warnings ) {
			self::notify_failure( $request, implode( ' ', $warnings ), $log_id );
		}

		return array(
			'status'    => $status,
			'message'   => $message,
			'record_id' => $record_id,
			'log_id'    => $log_id,
		);
	}

	/**
	 * Whether Zoho already has a record matching this submission, found with the same fields
	 * Zoho uses to detect duplicates (the duplicate check fields, or Email for Leads and Contacts).
	 *
	 * @return bool|WP_Error True when a record matches. False when none does, or when the
	 *                       submission always creates a new record.
	 */
	private static function has_existing_record( $api, $request, $new_only ) {
		if ( 'insert' === $request['mode'] ) {
			return false;
		}
		$fields = self::match_fields( $request );
		if ( empty( $fields ) ) {
			return new WP_Error( 'zcei_no_match_fields', __( 'no duplicate check fields are set for this module', 'zoho-crm-elementor' ) );
		}
		$values = array_merge( $new_only, $request['record'] );

		// Zoho's search can take a while to list a record that was just created, so a record this
		// plugin saved moments ago counts as existing without asking Zoho.
		$key = self::recent_key( $request['module'], $fields, $values );
		if ( '' !== $key && get_transient( $key ) ) {
			return true;
		}
		return $api->record_exists( $request['module'], $values, $fields );
	}

	/**
	 * The Zoho fields that identify an existing record: the duplicate check fields, or Email
	 * for Leads and Contacts.
	 */
	private static function match_fields( $request ) {
		$fields = ! empty( $request['duplicate_check_fields'] ) ? $request['duplicate_check_fields'] : array();
		if ( empty( $fields ) && in_array( $request['module'], array( 'Leads', 'Contacts' ), true ) ) {
			$fields = array( 'Email' );
		}
		return $fields;
	}

	/**
	 * Cache key for "a record with these values was saved moments ago", or an empty string when
	 * a match field has no value. Matching ignores letter case, as Zoho's duplicate check does.
	 */
	private static function recent_key( $module, $fields, $values ) {
		$parts = array();
		foreach ( $fields as $field ) {
			$value = isset( $values[ $field ] ) && ! is_array( $values[ $field ] ) ? self::lower( trim( (string) $values[ $field ] ) ) : '';
			if ( '' === $value ) {
				return '';
			}
			$parts[] = $field . '=' . $value;
		}
		return $parts ? 'zcei_recent_' . md5( $module . '|' . implode( '|', $parts ) ) : '';
	}

	/**
	 * Remember a saved record for a few minutes, until Zoho's search can find it.
	 */
	private static function remember_record( $request, $values, $record_id ) {
		$key = self::recent_key( $request['module'], self::match_fields( $request ), $values );
		if ( '' !== $key ) {
			set_transient( $key, $record_id, self::RECENT_SECONDS );
		}
	}

	/**
	 * Email the site's notification address about a failed submission, at most once per hour per form.
	 */
	private static function notify_failure( $request, $message, $log_id ) {
		$settings = ZCEI_API::settings();
		if ( empty( $settings['notify_failures'] ) || empty( $settings['notify_email'] ) ) {
			return;
		}
		$throttle = 'zcei_notified_' . md5( $request['form_name'] . '|' . $request['post_id'] );
		if ( get_transient( $throttle ) ) {
			return;
		}
		set_transient( $throttle, 1, HOUR_IN_SECONDS );

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] A form submission did not reach Zoho CRM', 'zoho-crm-elementor' ), $site );
		$body    = sprintf(
			/* translators: 1: form name, 2: error message, 3: log URL */
			__( "A submission from the form \"%1\$s\" was not fully sent to Zoho CRM.\n\nError: %2\$s\n\nThe submission is saved in the activity log, where it can be reviewed and resent:\n%3\$s\n\nFurther failures from this form within the next hour will not generate another email.", 'zoho-crm-elementor' ),
			$request['form_name'] ? $request['form_name'] : __( '(unnamed form)', 'zoho-crm-elementor' ),
			$message,
			admin_url( 'options-general.php?page=zoho-crm-elementor&tab=log&entry=' . (int) $log_id )
		);
		wp_mail( $settings['notify_email'], $subject, $body );
	}
}
