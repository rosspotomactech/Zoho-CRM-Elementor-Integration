<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage the Zoho CRM integration for Elementor forms.
 */
class ZCEI_CLI {

	/**
	 * Show the connection status.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zoho-crm status
	 */
	public function status() {
		$conn = ZCEI_API::connection();
		if ( ! ZCEI_API::is_connected() ) {
			WP_CLI::warning( 'Zoho CRM is not connected.' );
			return;
		}
		$api   = new ZCEI_API();
		$token = $api->get_access_token();
		WP_CLI::log( 'Organization:  ' . ( isset( $conn['org_name'] ) ? $conn['org_name'] : '(unknown)' ) );
		WP_CLI::log( 'User:          ' . ( isset( $conn['user_email'] ) ? $conn['user_email'] : '(unknown)' ) );
		WP_CLI::log( 'API domain:    ' . ( isset( $conn['api_domain'] ) ? $conn['api_domain'] : '' ) );
		WP_CLI::log( 'Source:        ' . ( isset( $conn['source'] ) ? $conn['source'] : '' ) );
		WP_CLI::log( 'Scope:         ' . ( isset( $conn['scope'] ) ? $conn['scope'] : '' ) );
		if ( is_wp_error( $token ) ) {
			WP_CLI::error( $token->get_error_message() );
		}
		WP_CLI::success( 'Access token is valid.' );
	}

	/**
	 * Import the Zoho connection from the "Integrations of Zoho CRM with Elementor Form Pro" plugin.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zoho-crm import-connection
	 *
	 * @subcommand import-connection
	 */
	public function import_connection() {
		$result = ZCEI_Migrator::import_connection();
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( 'Connection imported.' );
		$this->status();
	}

	/**
	 * Convert the integrations of the Forms Integrations plugin into Zoho CRM actions on the same Elementor forms.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show the converted settings without saving anything.
	 *
	 * [--deactivate-legacy]
	 * : Deactivate the Forms Integrations plugin after every form is updated, so submissions are not sent twice.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zoho-crm migrate --dry-run
	 *     wp zoho-crm migrate --deactivate-legacy --user=admin
	 */
	public function migrate( $args, $assoc ) {
		$dry_run = ! empty( $assoc['dry-run'] );
		$plan    = ZCEI_Migrator::plan();
		if ( empty( $plan ) ) {
			WP_CLI::error( 'No integrations from the Forms Integrations plugin were found.' );
		}

		foreach ( $plan as $group ) {
			WP_CLI::log( sprintf( "\n== Post %d, form %s (%d integrations: %s)", $group['post_id'], $group['form_id'], count( $group['flows'] ), implode( ', ', wp_list_pluck( $group['flows'], 'name' ) ) ) );
			WP_CLI::log( wp_json_encode( $group['settings'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			foreach ( $group['warnings'] as $warning ) {
				WP_CLI::warning( $warning );
			}
		}

		$report = ZCEI_Migrator::apply( $plan, $dry_run );
		$errors = 0;
		WP_CLI::log( '' );
		foreach ( $report as $line ) {
			WP_CLI::log( sprintf( '[%s] %s: %s', $line[0], $line[1], $line[2] ) );
			if ( 'error' === $line[0] ) {
				++$errors;
			}
		}

		if ( $dry_run ) {
			WP_CLI::success( 'Dry run complete. Nothing was changed.' );
			return;
		}
		if ( $errors ) {
			WP_CLI::error( sprintf( '%d form(s) could not be updated. The Forms Integrations plugin was left active.', $errors ) );
		}
		if ( ! empty( $assoc['deactivate-legacy'] ) ) {
			deactivate_plugins( 'integrations-of-zoho-crm-with-elementor-form-pro/izcrmef.php' );
			WP_CLI::log( 'Deactivated Integrations of Zoho CRM with Elementor Form Pro.' );
		}
		WP_CLI::success( 'Migration complete.' );
	}

	/**
	 * Reload Zoho modules, fields and users.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zoho-crm refresh
	 */
	public function refresh() {
		ZCEI_API::clear_cache();
		$api     = new ZCEI_API();
		$modules = $api->get_modules();
		if ( empty( $modules ) ) {
			WP_CLI::error( 'Zoho modules could not be loaded.' );
		}
		foreach ( $modules as $module => $label ) {
			WP_CLI::log( sprintf( '%-24s %d fields', $module, count( $api->get_fields( $module ) ) ) );
		}
		WP_CLI::log( sprintf( '%-24s %d', 'Users', count( $api->get_users() ) ) );
		WP_CLI::success( 'Zoho metadata reloaded.' );
	}

	/**
	 * Show the fields of a Zoho module.
	 *
	 * ## OPTIONS
	 *
	 * [<module>]
	 * : Module API name.
	 * ---
	 * default: Leads
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp zoho-crm fields Contacts
	 */
	public function fields( $args ) {
		$api    = new ZCEI_API();
		$fields = $api->get_fields( isset( $args[0] ) ? $args[0] : 'Leads' );
		$rows   = array();
		foreach ( $fields as $api_name => $field ) {
			$rows[] = array(
				'api_name' => $api_name,
				'label'    => $field['label'],
				'type'     => $field['type'],
				'required' => $field['required'] ? 'yes' : '',
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'api_name', 'label', 'type', 'required' ) );
	}

	/**
	 * Send a test record to Zoho CRM, as a form submission would.
	 *
	 * ## OPTIONS
	 *
	 * --email=<email>
	 * : Email address of the test record.
	 *
	 * [--module=<module>]
	 * : Module API name.
	 * ---
	 * default: Leads
	 * ---
	 *
	 * [--last-name=<name>]
	 * : Last name.
	 * ---
	 * default: Plugin Test
	 * ---
	 *
	 * [--field=<pairs>]
	 * : Additional field, e.g. --field=Company="Example School". Repeat with commas: --field="Company=X,State=Y".
	 *
	 * [--tags=<tags>]
	 * : Comma-separated tags.
	 *
	 * [--note]
	 * : Add a note.
	 *
	 * [--attach=<path>]
	 * : Attach a file.
	 *
	 * [--insert]
	 * : Always create a new record instead of updating a match.
	 *
	 * [--cleanup]
	 * : Delete the record afterwards.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zoho-crm test --email=test@example.com --tags="Plugin Test" --note --cleanup
	 */
	public function test( $args, $assoc ) {
		$fields = array(
			'email'     => array( 'title' => 'Email', 'type' => 'email', 'value' => $assoc['email'], 'raw' => $assoc['email'] ),
			'last_name' => array( 'title' => 'Last name', 'type' => 'text', 'value' => isset( $assoc['last-name'] ) ? $assoc['last-name'] : 'Plugin Test', 'raw' => isset( $assoc['last-name'] ) ? $assoc['last-name'] : 'Plugin Test' ),
		);
		$map = array(
			array( 'zoho_field' => 'Email', 'source' => 'form_field', 'form_field_id' => 'email' ),
			array( 'zoho_field' => 'Last_Name', 'source' => 'form_field', 'form_field_id' => 'last_name' ),
		);
		if ( ! empty( $assoc['field'] ) ) {
			foreach ( explode( ',', $assoc['field'] ) as $pair ) {
				list( $key, $value ) = array_pad( explode( '=', $pair, 2 ), 2, '' );
				$map[] = array( 'zoho_field' => trim( $key ), 'source' => 'static', 'static_value' => trim( $value ) );
			}
		}
		$settings = array(
			'zcei_module'            => isset( $assoc['module'] ) ? $assoc['module'] : 'Leads',
			'zcei_record_mode'       => isset( $assoc['insert'] ) ? 'insert' : 'upsert',
			'zcei_field_map'         => $map,
			'zcei_tags'              => isset( $assoc['tags'] ) ? $assoc['tags'] : '',
			'zcei_note_enable'       => isset( $assoc['note'] ) ? 'yes' : '',
			'zcei_note_title'        => 'Plugin test note',
			'zcei_note_content'      => "Test submission from WP-CLI.\n[all-fields]",
			'zcei_triggers'          => array(),
			'zcei_attachment_fields' => isset( $assoc['attach'] ) ? 'file' : '',
		);
		$files = isset( $assoc['attach'] ) ? array( 'file' => array( 'url' => array( '' ), 'path' => array( $assoc['attach'] ) ) ) : array();
		$replace = function ( $text ) use ( $fields ) {
			$lines = array();
			foreach ( $fields as $f ) {
				$lines[] = $f['title'] . ': ' . $f['value'];
			}
			return str_replace( '[all-fields]', implode( "\n", $lines ), $text );
		};

		$request = ZCEI_Submission::build( $settings, $fields, array( 'form_name' => 'WP-CLI test', 'post_id' => 0 ), $replace, $files );
		WP_CLI::log( wp_json_encode( $request['record'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		$result = ZCEI_Submission::send( $request );
		WP_CLI::log( sprintf( '[%s] %s (record %s, log #%d)', $result['status'], $result['message'], $result['record_id'], $result['log_id'] ) );

		if ( $result['record_id'] && isset( $assoc['cleanup'] ) ) {
			$api     = new ZCEI_API();
			$deleted = $api->delete_record( $settings['zcei_module'], $result['record_id'] );
			if ( is_wp_error( $deleted ) ) {
				WP_CLI::warning( 'Cleanup failed: ' . $deleted->get_error_message() );
			} else {
				WP_CLI::log( 'Deleted test record ' . $result['record_id'] . '.' );
			}
		}

		if ( 'error' === $result['status'] ) {
			WP_CLI::error( 'Test failed.' );
		}
		WP_CLI::success( 'Test complete.' );
	}

	/**
	 * Show recent activity log entries.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Number of entries.
	 * ---
	 * default: 10
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp zoho-crm log --limit=20
	 */
	public function log( $args, $assoc ) {
		$result = ZCEI_Log::query( array( 'per_page' => (int) $assoc['limit'] ) );
		WP_CLI\Utils\format_items( 'table', $result['rows'], array( 'id', 'created_at', 'status', 'form_name', 'module', 'record_id', 'message' ) );
	}
}
