<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Repeater;
use ElementorPro\Modules\Forms\Classes\Action_Base;

/**
 * "Zoho CRM" action for the Elementor Pro form widget.
 */
class ZCEI_Elementor_Action extends Action_Base {

	const NAME = 'zcei_zoho_crm';

	private static $cached_options = null;

	public function get_name() {
		return self::NAME;
	}

	public function get_label() {
		return __( 'Zoho CRM', 'zoho-crm-elementor' );
	}

	private static function operators() {
		return array(
			'equals'       => __( 'Equals', 'zoho-crm-elementor' ),
			'not_equals'   => __( 'Does not equal', 'zoho-crm-elementor' ),
			'contains'     => __( 'Contains', 'zoho-crm-elementor' ),
			'not_contains' => __( 'Does not contain', 'zoho-crm-elementor' ),
			'not_empty'    => __( 'Is not empty', 'zoho-crm-elementor' ),
			'is_empty'     => __( 'Is empty', 'zoho-crm-elementor' ),
			'greater_than' => __( 'Greater than (number)', 'zoho-crm-elementor' ),
			'less_than'    => __( 'Less than (number)', 'zoho-crm-elementor' ),
		);
	}

	/**
	 * Zoho modules and their fields, loaded from the metadata cache (and from Zoho for
	 * priority modules when an editor opens the page with an empty cache).
	 */
	private function zoho_options() {
		if ( null !== self::$cached_options ) {
			return self::$cached_options;
		}

		$api     = new ZCEI_API();
		$modules = $api->get_modules();

		$groups = array(
			array(
				'label'   => __( 'Other', 'zoho-crm-elementor' ),
				'options' => array(
					''        => __( '— Select a Zoho field —', 'zoho-crm-elementor' ),
					'_custom' => __( 'Enter an API name manually', 'zoho-crm-elementor' ),
				),
			),
		);

		$priority = array( 'Leads', 'Contacts', 'Accounts', 'Deals', 'Cases' );
		$ordered  = array_merge( array_intersect( $priority, array_keys( $modules ) ), array_diff( array_keys( $modules ), $priority ) );

		foreach ( $ordered as $module ) {
			$cache_only = ! in_array( $module, $priority, true );
			$fields     = $api->get_fields( $module, false, $cache_only );
			if ( empty( $fields ) ) {
				continue;
			}
			$options = array();
			foreach ( $fields as $api_name => $field ) {
				$options[ $api_name ] = $field['label'] . ( $field['required'] ? ' *' : '' ) . ' (' . $api_name . ')';
			}
			asort( $options, SORT_NATURAL | SORT_FLAG_CASE );
			$groups[] = array(
				'label'   => $modules[ $module ],
				'options' => $options,
			);
		}

		self::$cached_options = array(
			'modules' => $modules,
			'groups'  => $groups,
			'users'   => $api->get_users(),
		);
		return self::$cached_options;
	}

	public function register_settings_section( $widget ) {
		$zoho      = $this->zoho_options();
		$modules   = $zoho['modules'];
		$connected = ZCEI_API::is_connected();

		if ( empty( $modules ) ) {
			$modules = array(
				'Leads'    => __( 'Leads', 'zoho-crm-elementor' ),
				'Contacts' => __( 'Contacts', 'zoho-crm-elementor' ),
				'Accounts' => __( 'Accounts', 'zoho-crm-elementor' ),
				'Deals'    => __( 'Deals', 'zoho-crm-elementor' ),
			);
		}

		$widget->start_controls_section(
			'section_zcei',
			array(
				'label'     => __( 'Zoho CRM', 'zoho-crm-elementor' ),
				'condition' => array(
					'submit_actions' => $this->get_name(),
				),
			)
		);

		if ( ! $connected ) {
			$widget->add_control(
				'zcei_not_connected',
				array(
					'type'            => Controls_Manager::RAW_HTML,
					'raw'             => sprintf(
						/* translators: %s: settings page URL */
						__( 'Zoho CRM is not connected. <a href="%s" target="_blank">Connect it under Settings &gt; Zoho CRM</a>, then reload this editor.', 'zoho-crm-elementor' ),
						esc_url( admin_url( 'options-general.php?page=zoho-crm-elementor' ) )
					),
					'content_classes' => 'elementor-panel-alert elementor-panel-alert-warning',
				)
			);
		}

		$widget->add_control(
			'zcei_module',
			array(
				'label'   => __( 'Zoho module', 'zoho-crm-elementor' ),
				'type'    => Controls_Manager::SELECT,
				'options' => $modules,
				'default' => 'Leads',
			)
		);

		$widget->add_control(
			'zcei_record_mode',
			array(
				'label_block' => true,
				'label'       => __( 'Existing records', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::SELECT,
				'options'     => array(
					'upsert' => __( 'Update the existing record (recommended)', 'zoho-crm-elementor' ),
					'insert' => __( 'Always create a new record', 'zoho-crm-elementor' ),
				),
				'default'     => 'upsert',
				'description' => __( 'When updating, Zoho matches the submission to an existing record by its duplicate check fields (Email for Leads and Contacts by default).', 'zoho-crm-elementor' ),
			)
		);

		$widget->add_control(
			'zcei_duplicate_fields',
			array(
				'label_block' => true,
				'label'       => __( 'Duplicate check fields', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'placeholder' => 'Email',
				'description' => __( 'Optional. Comma-separated Zoho API names used to find an existing record. Leave blank to use the module\'s unique fields.', 'zoho-crm-elementor' ),
				'condition'   => array(
					'zcei_record_mode' => 'upsert',
				),
			)
		);

		// Field mapping.
		$map = new Repeater();
		$map->add_control(
			'zoho_field',
			array(
				'label'       => __( 'Zoho field', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::SELECT,
				'groups'      => $zoho['groups'],
				'default'     => '',
				'label_block' => true,
				'description' => __( 'Fields are grouped by module. Use the group for the module selected above. * marks a required field.', 'zoho-crm-elementor' ),
			)
		);
		$map->add_control(
			'zoho_field_custom',
			array(
				'label'       => __( 'Zoho field API name', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'placeholder' => 'e.g., Lead_Source',
				'condition'   => array(
					'zoho_field' => '_custom',
				),
			)
		);
		$map->add_control(
			'source',
			array(
				'label'   => __( 'Value from', 'zoho-crm-elementor' ),
				'type'    => Controls_Manager::SELECT,
				'options' => array(
					'form_field' => __( 'Form field', 'zoho-crm-elementor' ),
					'static'     => __( 'Fixed value', 'zoho-crm-elementor' ),
					'meta'       => __( 'Submission details', 'zoho-crm-elementor' ),
				),
				'default' => 'form_field',
			)
		);
		$map->add_control(
			'form_field_id',
			array(
				'label'       => __( 'Form field ID', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'description' => __( 'Shown on the field\'s Advanced tab, under ID.', 'zoho-crm-elementor' ),
				'condition'   => array(
					'source' => 'form_field',
				),
			)
		);
		$map->add_control(
			'static_value',
			array(
				'label'       => __( 'Fixed value', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'description' => __( 'Sent with every submission. May include [field id="..."] shortcodes.', 'zoho-crm-elementor' ),
				'condition'   => array(
					'source' => 'static',
				),
			)
		);
		$map->add_control(
			'meta_key',
			array(
				'label'     => __( 'Detail', 'zoho-crm-elementor' ),
				'type'      => Controls_Manager::SELECT,
				'options'   => array(
					'page_url'   => __( 'Page URL', 'zoho-crm-elementor' ),
					'page_title' => __( 'Page title', 'zoho-crm-elementor' ),
					'form_name'  => __( 'Form name', 'zoho-crm-elementor' ),
					'date'       => __( 'Submission date', 'zoho-crm-elementor' ),
					'datetime'   => __( 'Submission date and time', 'zoho-crm-elementor' ),
					'remote_ip'  => __( 'Visitor IP address', 'zoho-crm-elementor' ),
					'user_agent' => __( 'Visitor browser (user agent)', 'zoho-crm-elementor' ),
					'all_fields' => __( 'All form fields (as text)', 'zoho-crm-elementor' ),
				),
				'default'   => 'page_url',
				'condition' => array(
					'source' => 'meta',
				),
			)
		);

		$map->add_control(
			'fallback',
			array(
				'label'       => __( 'Value when empty', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'placeholder' => 'e.g., Not provided',
				'description' => __( 'Optional. Sent when the source is blank, e.g., for a Zoho field that is required but optional on the form. Used only when the submission creates a new record, so it never replaces data already in Zoho.', 'zoho-crm-elementor' ),
				'condition'   => array(
					'source!' => 'static',
				),
			)
		);
		$map->add_control(
			'only_new',
			array(
				'label'        => __( 'Only for new records', 'zoho-crm-elementor' ),
				'type'         => Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => __( 'Sends this field only when the submission creates a new record, so it never replaces data already in Zoho. Works with "Update the existing record".', 'zoho-crm-elementor' ),
			)
		);

		$widget->add_control(
			'zcei_field_map',
			array(
				'label'       => __( 'Field mapping', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::REPEATER,
				'fields'      => $map->get_controls(),
				'default'     => array(
					array(
						'zoho_field'    => 'Last_Name',
						'source'        => 'form_field',
						'form_field_id' => 'name',
					),
					array(
						'zoho_field'    => 'Email',
						'source'        => 'form_field',
						'form_field_id' => 'email',
					),
				),
				'title_field' => '{{ "_custom" === zoho_field ? zoho_field_custom : zoho_field }} &larr; {{ "form_field" === source ? form_field_id : ( "static" === source ? \'"\' + static_value + \'"\' : meta_key ) }}{{ "yes" === only_new ? " (new records only)" : "" }}',
			)
		);

		// Tags.
		$widget->add_control(
			'zcei_tags',
			array(
				'label_block' => true,
				'label'       => __( 'Tags for every submission', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'placeholder' => 'Website, Newsletter',
				'description' => __( 'Comma-separated. Tags that do not exist in Zoho yet are created automatically.', 'zoho-crm-elementor' ),
				'separator'   => 'before',
			)
		);

		$tag_rules = new Repeater();
		$this->add_rule_controls( $tag_rules );
		$tag_rules->add_control(
			'tags',
			array(
				'label'       => __( 'Add tags', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'placeholder' => 'Teacher',
				'description' => __( 'Comma-separated.', 'zoho-crm-elementor' ),
			)
		);
		$widget->add_control(
			'zcei_tag_rules',
			array(
				'label'       => __( 'Conditional tags', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::REPEATER,
				'fields'      => $tag_rules->get_controls(),
				'title_field' => 'If {{ field_id }} {{ ( operator || "" ).replace("_", " ") }} {{ value }} &rarr; {{ tags }}',
				'description' => __( 'Adds tags when a field matches, e.g., when "role" equals "Teacher", add the "Teacher" tag. For checkboxes, "equals" matches when that option is one of the selections.', 'zoho-crm-elementor' ),
			)
		);

		// Send conditions.
		$widget->add_control(
			'zcei_condition_mode',
			array(
				'label_block' => true,
				'label'     => __( 'Send to Zoho', 'zoho-crm-elementor' ),
				'type'      => Controls_Manager::SELECT,
				'options'   => array(
					'always' => __( 'For every submission', 'zoho-crm-elementor' ),
					'all'    => __( 'Only when all conditions match', 'zoho-crm-elementor' ),
					'any'    => __( 'Only when any condition matches', 'zoho-crm-elementor' ),
				),
				'default'   => 'always',
				'separator' => 'before',
			)
		);
		$conditions = new Repeater();
		$this->add_rule_controls( $conditions );
		$widget->add_control(
			'zcei_conditions',
			array(
				'label'       => __( 'Conditions', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::REPEATER,
				'fields'      => $conditions->get_controls(),
				'title_field' => '{{ field_id }} {{ ( operator || "" ).replace("_", " ") }} {{ value }}',
				'condition'   => array(
					'zcei_condition_mode!' => 'always',
				),
			)
		);

		// Ownership and automation.
		$users = array( '' => __( 'Default (the connected Zoho user)', 'zoho-crm-elementor' ) ) + $zoho['users'];
		$widget->add_control(
			'zcei_owner',
			array(
				'label'       => __( 'Record owner', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::SELECT,
				'options'     => $users,
				'default'     => '',
				'separator'   => 'before',
				'label_block' => true,
			)
		);
		$widget->add_control(
			'zcei_lar_id',
			array(
				'label_block' => true,
				'label'       => __( 'Assignment rule ID', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'description' => __( 'Optional. Applies a Zoho assignment rule instead of a fixed owner. Find the ID in Zoho under Setup > Automation > Assignment Rules (in the rule\'s URL).', 'zoho-crm-elementor' ),
			)
		);
		$widget->add_control(
			'zcei_triggers',
			array(
				'label'       => __( 'Run Zoho automation', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::SELECT2,
				'multiple'    => true,
				'options'     => array(
					'workflow'  => __( 'Workflow rules', 'zoho-crm-elementor' ),
					'approval'  => __( 'Approval processes', 'zoho-crm-elementor' ),
					'blueprint' => __( 'Blueprints', 'zoho-crm-elementor' ),
				),
				'default'     => array( 'workflow' ),
				'label_block' => true,
				'description' => __( 'Zoho automation to run when the record is saved, e.g., workflow rules that send a welcome email.', 'zoho-crm-elementor' ),
			)
		);

		// Note and attachments.
		$widget->add_control(
			'zcei_note_enable',
			array(
				'label'        => __( 'Add a note to the record', 'zoho-crm-elementor' ),
				'type'         => Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'separator'    => 'before',
			)
		);
		$widget->add_control(
			'zcei_note_title',
			array(
				'label_block' => true,
				'label'     => __( 'Note title', 'zoho-crm-elementor' ),
				'type'      => Controls_Manager::TEXT,
				'ai'        => array( 'active' => false ),
				'default'   => __( 'Website form submission', 'zoho-crm-elementor' ),
				'condition' => array(
					'zcei_note_enable' => 'yes',
				),
			)
		);
		$widget->add_control(
			'zcei_note_content',
			array(
				'label'       => __( 'Note content', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXTAREA,
				'ai'          => array( 'active' => false ),
				'default'     => '[all-fields]',
				'description' => __( 'Use [all-fields] for every field, or [field id="..."] for one field.', 'zoho-crm-elementor' ),
				'condition'   => array(
					'zcei_note_enable' => 'yes',
				),
			)
		);
		$widget->add_control(
			'zcei_attachment_fields',
			array(
				'label_block' => true,
				'label'       => __( 'Attach uploaded files', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'placeholder' => 'resume',
				'description' => __( 'Optional. Comma-separated IDs of File Upload fields. Their files are attached to the Zoho record. Set each upload field\'s "Attachment Type" to "Attach as link".', 'zoho-crm-elementor' ),
			)
		);
		$widget->add_control(
			'zcei_send_empty',
			array(
				'label'        => __( 'Clear Zoho fields left blank', 'zoho-crm-elementor' ),
				'type'         => Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => __( 'Off (recommended): blank form fields are skipped, so existing Zoho data is never erased.', 'zoho-crm-elementor' ),
			)
		);

		$widget->end_controls_section();
	}

	private function add_rule_controls( $repeater ) {
		$repeater->add_control(
			'field_id',
			array(
				'label'       => __( 'Form field ID', 'zoho-crm-elementor' ),
				'type'        => Controls_Manager::TEXT,
				'ai'          => array( 'active' => false ),
				'placeholder' => 'role',
			)
		);
		$repeater->add_control(
			'operator',
			array(
				'label'   => __( 'Condition', 'zoho-crm-elementor' ),
				'type'    => Controls_Manager::SELECT,
				'options' => self::operators(),
				'default' => 'equals',
			)
		);
		$repeater->add_control(
			'value',
			array(
				'label'     => __( 'Value', 'zoho-crm-elementor' ),
				'type'      => Controls_Manager::TEXT,
				'ai'        => array( 'active' => false ),
				'condition' => array(
					'operator!' => array( 'is_empty', 'not_empty' ),
				),
			)
		);
	}

	public function on_export( $element ) {
		foreach ( array( 'zcei_owner', 'zcei_lar_id' ) as $key ) {
			unset( $element['settings'][ $key ] );
		}
		return $element;
	}

	public function run( $record, $ajax_handler ) {
		$settings = $record->get( 'form_settings' );

		try {
			$request = ZCEI_Submission::build_from_elementor( $record, $settings );

			if ( isset( $request['skip'] ) ) {
				ZCEI_Log::add(
					array(
						'status'    => 'skipped',
						'form_name' => isset( $settings['form_name'] ) ? $settings['form_name'] : '',
						'post_id'   => isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
						'module'    => isset( $settings['zcei_module'] ) ? $settings['zcei_module'] : '',
						'message'   => $request['skip'],
					)
				);
				return;
			}

			$result = ZCEI_Submission::send( $request );
		} catch ( \Throwable $e ) {
			$result = array(
				'status'  => 'error',
				'message' => $e->getMessage(),
			);
			ZCEI_Log::add(
				array(
					'status'    => 'error',
					'form_name' => isset( $settings['form_name'] ) ? $settings['form_name'] : '',
					'module'    => isset( $settings['zcei_module'] ) ? $settings['zcei_module'] : '',
					'message'   => 'PHP error: ' . $e->getMessage(),
				)
			);
		}

		// Shown only to logged-in editors testing the form; visitors always see the normal success message.
		if ( 'success' !== $result['status'] ) {
			$ajax_handler->add_admin_error_message( __( 'Zoho CRM:', 'zoho-crm-elementor' ) . ' ' . $result['message'] );
		}
	}
}
