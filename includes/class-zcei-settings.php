<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings > Zoho CRM: connection, activity log and options.
 */
class ZCEI_Settings {

	const SLUG = 'zoho-crm-elementor';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( array( 'save_credentials', 'disconnect', 'refresh_cache', 'test_connection', 'import_connection', 'save_options', 'resend', 'clear_log' ) as $action ) {
			add_action( 'admin_post_zcei_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	public function add_menu_page() {
		add_options_page(
			__( 'Zoho CRM', 'zoho-crm-elementor' ),
			__( 'Zoho CRM', 'zoho-crm-elementor' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'zcei-admin', ZCEI_URL . 'assets/admin.css', array(), ZCEI_VERSION );
		}
	}

	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change Zoho CRM settings.', 'zoho-crm-elementor' ) );
		}
		check_admin_referer( 'zcei_' . $action );
	}

	private function back( $args = array(), $tab = '' ) {
		if ( $tab ) {
			$args['tab'] = $tab;
		}
		wp_safe_redirect( ZCEI_OAuth::settings_url( $args ) );
		exit;
	}

	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/* ---------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------ */

	public function handle_save_credentials() {
		$this->guard( 'save_credentials' );
		$centers = ZCEI_API::data_centers();
		$dc      = self::post( 'zcei_data_center' );
		$changes = array(
			'data_center' => isset( $centers[ $dc ] ) ? $dc : 'us',
			'client_id'   => self::post( 'zcei_client_id' ),
		);
		$secret = self::post( 'zcei_client_secret' );
		if ( '' !== $secret ) {
			$changes['client_secret'] = ZCEI_Crypto::encrypt( $secret );
		}
		ZCEI_API::update_settings( $changes );
		$this->back( array( 'zcei_notice' => 'saved' ) );
	}

	public function handle_disconnect() {
		$this->guard( 'disconnect' );
		ZCEI_API::disconnect( true );
		$this->back( array( 'zcei_notice' => 'disconnected' ) );
	}

	public function handle_refresh_cache() {
		$this->guard( 'refresh_cache' );
		ZCEI_API::clear_cache();
		$api     = new ZCEI_API();
		$modules = $api->get_modules();
		foreach ( array_keys( $modules ) as $module ) {
			$api->get_fields( $module );
		}
		$api->get_users();
		$this->back( array( 'zcei_notice' => empty( $modules ) ? 'refresh_failed' : 'refreshed' ) );
	}

	public function handle_test_connection() {
		$this->guard( 'test_connection' );
		$api    = new ZCEI_API();
		$result = $api->request( 'GET', 'users', array( 'query' => array( 'type' => 'CurrentUser' ) ) );
		if ( is_wp_error( $result ) ) {
			ZCEI_OAuth::flash_detail( $result->get_error_message() );
			$this->back( array( 'zcei_notice' => 'test_failed' ) );
		}
		ZCEI_API::refresh_identity();
		$this->back( array( 'zcei_notice' => 'test_ok' ) );
	}

	public function handle_import_connection() {
		$this->guard( 'import_connection' );
		$result = ZCEI_Migrator::import_connection();
		if ( is_wp_error( $result ) ) {
			ZCEI_OAuth::flash_detail( $result->get_error_message() );
			$this->back( array( 'zcei_notice' => 'import_failed' ) );
		}
		$this->back( array( 'zcei_notice' => 'imported' ) );
	}

	public function handle_save_options() {
		$this->guard( 'save_options' );
		$email = isset( $_POST['zcei_notify_email'] ) ? sanitize_email( wp_unslash( $_POST['zcei_notify_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		ZCEI_API::update_settings(
			array(
				'notify_failures' => empty( $_POST['zcei_notify_failures'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification
				'notify_email'    => $email,
				'log_retention'   => max( 1, min( 3650, absint( self::post( 'zcei_log_retention' ) ) ) ),
				'log_payloads'    => empty( $_POST['zcei_log_payloads'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification
			)
		);
		$this->back( array( 'zcei_notice' => 'saved' ), 'options' );
	}

	public function handle_resend() {
		$this->guard( 'resend' );
		$id    = absint( self::post( 'entry' ) );
		$entry = ZCEI_Log::get( $id );
		$req   = $entry && $entry['request'] ? json_decode( $entry['request'], true ) : null;
		if ( ! is_array( $req ) || empty( $req['module'] ) ) {
			$this->back( array( 'zcei_notice' => 'resend_missing' ), 'log' );
		}
		/* translators: %d: log entry number */
		$result = ZCEI_Submission::send( $req, sprintf( __( 'Resent from entry #%d.', 'zoho-crm-elementor' ), $id ) );
		$this->back(
			array(
				'zcei_notice' => 'error' === $result['status'] ? 'resend_failed' : 'resent',
				'entry'       => $result['log_id'],
			),
			'log'
		);
	}

	public function handle_clear_log() {
		$this->guard( 'clear_log' );
		ZCEI_Log::clear();
		$this->back( array( 'zcei_notice' => 'log_cleared' ), 'log' );
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	private function notice() {
		$notice = isset( $_GET['zcei_notice'] ) ? sanitize_key( $_GET['zcei_notice'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$detail = $notice ? ZCEI_OAuth::consume_detail() : '';
		$map    = array(
			'saved'          => array( 'success', __( 'Settings saved.', 'zoho-crm-elementor' ) ),
			'connected'      => array( 'success', __( 'Zoho CRM is connected.', 'zoho-crm-elementor' ) ),
			'imported'       => array( 'success', __( 'The Zoho connection was imported from the Forms Integrations plugin.', 'zoho-crm-elementor' ) ),
			'disconnected'   => array( 'success', __( 'Zoho CRM was disconnected and its access was revoked.', 'zoho-crm-elementor' ) ),
			'refreshed'      => array( 'success', __( 'Zoho modules, fields and users were reloaded. Reload any open Elementor editor to see the changes.', 'zoho-crm-elementor' ) ),
			'refresh_failed' => array( 'error', __( 'Zoho modules could not be loaded. Test the connection for details.', 'zoho-crm-elementor' ) ),
			'test_ok'        => array( 'success', __( 'The connection to Zoho CRM is working.', 'zoho-crm-elementor' ) ),
			'test_failed'    => array( 'error', __( 'The connection test failed.', 'zoho-crm-elementor' ) ),
			'import_failed'  => array( 'error', __( 'The connection could not be imported.', 'zoho-crm-elementor' ) ),
			'missing_client' => array( 'error', __( 'Enter and save the Client ID and Client Secret before connecting.', 'zoho-crm-elementor' ) ),
			'invalid_state'  => array( 'error', __( 'The authorization link expired or was already used. Click "Connect to Zoho CRM" again.', 'zoho-crm-elementor' ) ),
			'invalid_server' => array( 'error', __( 'Zoho returned an unrecognized accounts server, so the connection was not completed.', 'zoho-crm-elementor' ) ),
			'denied'         => array( 'error', __( 'Access was not granted in Zoho.', 'zoho-crm-elementor' ) ),
			'token_error'    => array( 'error', __( 'Zoho did not complete the connection.', 'zoho-crm-elementor' ) ),
			'resent'         => array( 'success', __( 'The submission was resent to Zoho CRM.', 'zoho-crm-elementor' ) ),
			'resend_failed'  => array( 'error', __( 'The submission was resent, but Zoho CRM rejected it again. See the new log entry below.', 'zoho-crm-elementor' ) ),
			'resend_missing' => array( 'error', __( 'This log entry has no stored request to resend.', 'zoho-crm-elementor' ) ),
			'log_cleared'    => array( 'success', __( 'The activity log was cleared.', 'zoho-crm-elementor' ) ),
		);
		if ( isset( $map[ $notice ] ) ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s%3$s</p></div>',
				esc_attr( $map[ $notice ][0] ),
				esc_html( $map[ $notice ][1] ),
				$detail ? ' ' . esc_html( $detail ) : ''
			);
		}
	}

	private function action_button( $action, $label, $class = 'button', $fields = array(), $confirm = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zcei-inline-form" <?php echo $confirm ? 'onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : ''; ?>>
			<input type="hidden" name="action" value="zcei_<?php echo esc_attr( $action ); ?>" />
			<?php wp_nonce_field( 'zcei_' . $action ); ?>
			<?php foreach ( $fields as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" />
			<?php endforeach; ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'connection'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = array(
			'connection' => __( 'Connection', 'zoho-crm-elementor' ),
			'log'        => __( 'Activity log', 'zoho-crm-elementor' ),
			'options'    => __( 'Notifications and log', 'zoho-crm-elementor' ),
		);
		?>
		<div class="wrap zcei-wrap">
			<h1><?php esc_html_e( 'Zoho CRM for Elementor Forms', 'zoho-crm-elementor' ); ?></h1>
			<?php $this->notice(); ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( ZCEI_OAuth::settings_url( array( 'tab' => $key ) ) ); ?>" class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( 'log' === $tab ) {
				$this->render_log();
			} elseif ( 'options' === $tab ) {
				$this->render_options();
			} else {
				$this->render_connection();
			}
			?>
		</div>
		<?php
	}

	private function render_connection() {
		$settings  = ZCEI_API::settings();
		$conn      = ZCEI_API::connection();
		$connected = ZCEI_API::is_connected();
		$centers   = ZCEI_API::data_centers();
		$console   = str_replace( 'accounts.', 'api-console.', ZCEI_API::accounts_server( $settings['data_center'] ) );
		?>
		<div class="zcei-card">
			<h2><?php esc_html_e( 'Connection status', 'zoho-crm-elementor' ); ?></h2>
			<?php if ( $connected ) : ?>
				<p class="zcei-status zcei-status-ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Connected to Zoho CRM', 'zoho-crm-elementor' ); ?></p>
				<table class="zcei-facts">
					<?php if ( ! empty( $conn['org_name'] ) ) : ?>
						<tr><th><?php esc_html_e( 'Organization', 'zoho-crm-elementor' ); ?></th><td><?php echo esc_html( $conn['org_name'] ); ?></td></tr>
					<?php endif; ?>
					<?php if ( ! empty( $conn['user_email'] ) ) : ?>
						<tr><th><?php esc_html_e( 'Connected user', 'zoho-crm-elementor' ); ?></th><td><?php echo esc_html( trim( ( isset( $conn['user_name'] ) ? $conn['user_name'] : '' ) . ' (' . $conn['user_email'] . ')' ) ); ?></td></tr>
					<?php endif; ?>
					<tr><th><?php esc_html_e( 'API domain', 'zoho-crm-elementor' ); ?></th><td><code><?php echo esc_html( isset( $conn['api_domain'] ) ? $conn['api_domain'] : '' ); ?></code></td></tr>
					<?php if ( ! empty( $conn['connected_at'] ) ) : ?>
						<tr><th><?php esc_html_e( 'Connected on', 'zoho-crm-elementor' ); ?></th><td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $conn['connected_at'] ) ); ?></td></tr>
					<?php endif; ?>
					<?php if ( ! empty( $conn['last_error'] ) ) : ?>
						<tr><th><?php esc_html_e( 'Last token error', 'zoho-crm-elementor' ); ?></th><td><code><?php echo esc_html( $conn['last_error'] ); ?></code></td></tr>
					<?php endif; ?>
				</table>
				<p class="zcei-buttons">
					<?php
					$this->action_button( 'test_connection', __( 'Test connection', 'zoho-crm-elementor' ), 'button button-primary' );
					$this->action_button( 'refresh_cache', __( 'Reload Zoho fields', 'zoho-crm-elementor' ) );
					$this->action_button( 'disconnect', __( 'Disconnect', 'zoho-crm-elementor' ), 'button zcei-danger', array(), __( 'Disconnect Zoho CRM? Forms using the Zoho CRM action will stop sending data until it is reconnected.', 'zoho-crm-elementor' ) );
					?>
				</p>
				<p class="description"><?php esc_html_e( 'Zoho fields are cached for 12 hours. Use "Reload Zoho fields" after adding fields, tags or users in Zoho.', 'zoho-crm-elementor' ); ?></p>
			<?php else : ?>
				<p class="zcei-status zcei-status-off"><span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Not connected', 'zoho-crm-elementor' ); ?></p>
				<?php if ( ZCEI_Migrator::legacy_available() ) : ?>
					<div class="zcei-callout">
						<p><strong><?php esc_html_e( 'Existing Zoho connection found', 'zoho-crm-elementor' ); ?></strong><br />
						<?php esc_html_e( 'This site has a Zoho connection from the "Integrations of Zoho CRM with Elementor Form Pro" plugin. It can be imported instead of creating a new Zoho client.', 'zoho-crm-elementor' ); ?></p>
						<?php $this->action_button( 'import_connection', __( 'Import existing connection', 'zoho-crm-elementor' ), 'button button-primary' ); ?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>

		<div class="zcei-card">
			<h2><?php echo $connected ? esc_html__( 'Zoho API client', 'zoho-crm-elementor' ) : esc_html__( 'Connect Zoho CRM', 'zoho-crm-elementor' ); ?></h2>
			<?php if ( ! $connected ) : ?>
				<ol class="zcei-steps">
					<li>
						<?php
						printf(
							/* translators: %s: Zoho API Console URL */
							wp_kses_post( __( 'Sign in to the <a href="%s" target="_blank" rel="noopener">Zoho API Console</a> with a Zoho CRM administrator account, click <strong>Add Client</strong> and choose <strong>Server-based Applications</strong>.', 'zoho-crm-elementor' ) ),
							esc_url( $console )
						);
						?>
					</li>
					<li><?php esc_html_e( 'Enter a client name (it may not contain the word "Zoho") and copy the two addresses below into the client.', 'zoho-crm-elementor' ); ?></li>
					<li><?php esc_html_e( 'Click Create, then copy the Client ID and Client Secret into the form below and click Save.', 'zoho-crm-elementor' ); ?></li>
					<li><?php esc_html_e( 'Click "Connect to Zoho CRM" and accept the access request.', 'zoho-crm-elementor' ); ?></li>
				</ol>
			<?php endif; ?>
			<table class="form-table zcei-copy">
				<tr>
					<th scope="row"><?php esc_html_e( 'Homepage URL', 'zoho-crm-elementor' ); ?></th>
					<td><input type="text" readonly class="large-text code" value="<?php echo esc_attr( home_url( '/' ) ); ?>" onclick="this.select();" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Authorized Redirect URI', 'zoho-crm-elementor' ); ?></th>
					<td><input type="text" readonly class="large-text code" value="<?php echo esc_attr( ZCEI_OAuth::redirect_uri() ); ?>" onclick="this.select();" /></td>
				</tr>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zcei_save_credentials" />
				<?php wp_nonce_field( 'zcei_save_credentials' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><label for="zcei_data_center"><?php esc_html_e( 'Zoho data center', 'zoho-crm-elementor' ); ?></label></th>
						<td>
							<select id="zcei_data_center" name="zcei_data_center">
								<?php foreach ( $centers as $key => $center ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $settings['data_center'], $key ); ?>><?php echo esc_html( $center[0] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Match the domain in the Zoho CRM address bar, e.g., crm.zoho.com is United States and crm.zoho.eu is Europe.', 'zoho-crm-elementor' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="zcei_client_id"><?php esc_html_e( 'Client ID', 'zoho-crm-elementor' ); ?></label></th>
						<td><input type="text" id="zcei_client_id" name="zcei_client_id" class="regular-text code" value="<?php echo esc_attr( $settings['client_id'] ); ?>" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="zcei_client_secret"><?php esc_html_e( 'Client Secret', 'zoho-crm-elementor' ); ?></label></th>
						<td>
							<input type="password" id="zcei_client_secret" name="zcei_client_secret" class="regular-text code" value="" autocomplete="new-password" placeholder="<?php echo '' !== ZCEI_API::client_secret() ? esc_attr__( 'Saved (leave blank to keep)', 'zoho-crm-elementor' ) : ''; ?>" />
							<p class="description"><?php esc_html_e( 'Stored encrypted in the WordPress database.', 'zoho-crm-elementor' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save', 'zoho-crm-elementor' ), 'secondary', 'submit', false ); ?>
			</form>

			<?php if ( ! $connected && '' !== $settings['client_id'] && '' !== ZCEI_API::client_secret() ) : ?>
				<hr />
				<?php $this->action_button( 'oauth_start', __( 'Connect to Zoho CRM', 'zoho-crm-elementor' ), 'button button-primary button-hero' ); ?>

				<details class="zcei-details">
					<summary><?php esc_html_e( 'Alternative: connect with a Self Client grant code', 'zoho-crm-elementor' ); ?></summary>
					<p><?php esc_html_e( 'Use this when the site cannot receive Zoho\'s redirect, e.g., on a password-protected staging site. In the Zoho API Console, create a Self Client, open the "Generate Code" tab, enter the scope below, choose a 10-minute duration, and paste the generated code here within 10 minutes. Save the Self Client\'s Client ID and Client Secret above first.', 'zoho-crm-elementor' ); ?></p>
					<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( ZCEI_API::SCOPES ); ?>" onclick="this.select();" /></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="zcei_self_client" />
						<?php wp_nonce_field( 'zcei_self_client' ); ?>
						<input type="text" name="zcei_grant_code" class="regular-text code" placeholder="1000.xxxxxxxx.xxxxxxxx" autocomplete="off" />
						<?php submit_button( __( 'Connect with code', 'zoho-crm-elementor' ), 'secondary', 'submit', false ); ?>
					</form>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_options() {
		$settings = ZCEI_API::settings();
		?>
		<div class="zcei-card">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zcei_save_options" />
				<?php wp_nonce_field( 'zcei_save_options' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Failure notifications', 'zoho-crm-elementor' ); ?></th>
						<td>
							<label><input type="checkbox" name="zcei_notify_failures" value="1" <?php checked( ! empty( $settings['notify_failures'] ) ); ?> /> <?php esc_html_e( 'Email an alert when a submission does not reach Zoho CRM', 'zoho-crm-elementor' ); ?></label>
							<p class="description"><?php esc_html_e( 'At most one email per form per hour.', 'zoho-crm-elementor' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="zcei_notify_email"><?php esc_html_e( 'Alert email address', 'zoho-crm-elementor' ); ?></label></th>
						<td><input type="email" id="zcei_notify_email" name="zcei_notify_email" class="regular-text" value="<?php echo esc_attr( $settings['notify_email'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="zcei_log_retention"><?php esc_html_e( 'Keep log entries for', 'zoho-crm-elementor' ); ?></label></th>
						<td><input type="number" min="1" max="3650" id="zcei_log_retention" name="zcei_log_retention" class="small-text" value="<?php echo esc_attr( $settings['log_retention'] ); ?>" /> <?php esc_html_e( 'days', 'zoho-crm-elementor' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Submission data in the log', 'zoho-crm-elementor' ); ?></th>
						<td>
							<label><input type="checkbox" name="zcei_log_payloads" value="1" <?php checked( ! empty( $settings['log_payloads'] ) ); ?> /> <?php esc_html_e( 'Store the data sent to Zoho with every log entry', 'zoho-crm-elementor' ); ?></label>
							<p class="description"><?php esc_html_e( 'When off, submission data is stored only for failed submissions, so they can be resent.', 'zoho-crm-elementor' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'zoho-crm-elementor' ) ); ?>
			</form>
		</div>
		<?php
	}

	private static function status_badge( $status ) {
		$labels = array(
			'success' => __( 'Sent', 'zoho-crm-elementor' ),
			'warning' => __( 'Sent with warnings', 'zoho-crm-elementor' ),
			'error'   => __( 'Failed', 'zoho-crm-elementor' ),
			'skipped' => __( 'Skipped', 'zoho-crm-elementor' ),
		);
		return '<span class="zcei-badge zcei-badge-' . esc_attr( $status ) . '">' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</span>';
	}

	private static function local_time( $gmt ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) );
	}

	private static function record_url( $module, $record_id ) {
		$conn = ZCEI_API::connection();
		$host = isset( $conn['api_domain'] ) ? wp_parse_url( $conn['api_domain'], PHP_URL_HOST ) : 'www.zohoapis.com';
		$host = preg_replace( '/^www\.zohoapis\./', 'crm.zoho.', (string) $host );
		$host = str_replace( 'crm.zoho.ca', 'crm.zohocloud.ca', $host );
		return 'https://' . $host . '/crm/tab/' . rawurlencode( $module ) . '/' . rawurlencode( $record_id );
	}

	private function render_log() {
		$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $entry_id ) {
			$this->render_entry( $entry_id );
			return;
		}

		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$result = ZCEI_Log::query(
			array(
				'status' => $status,
				'page'   => $page,
			)
		);
		$counts = ZCEI_Log::counts();
		$filters = array(
			''        => __( 'All', 'zoho-crm-elementor' ),
			'success' => __( 'Sent', 'zoho-crm-elementor' ),
			'warning' => __( 'Warnings', 'zoho-crm-elementor' ),
			'error'   => __( 'Failed', 'zoho-crm-elementor' ),
			'skipped' => __( 'Skipped', 'zoho-crm-elementor' ),
		);
		?>
		<ul class="subsubsub">
			<?php
			$links = array();
			foreach ( $filters as $key => $label ) {
				$count   = '' === $key ? array_sum( $counts ) : ( isset( $counts[ $key ] ) ? $counts[ $key ] : 0 );
				$links[] = sprintf(
					'<li><a href="%s" class="%s">%s <span class="count">(%d)</span></a></li>',
					esc_url( ZCEI_OAuth::settings_url( array( 'tab' => 'log', 'status' => $key ) ) ),
					$status === $key ? 'current' : '',
					esc_html( $label ),
					(int) $count
				);
			}
			echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput
			?>
		</ul>
		<table class="widefat striped zcei-log">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'zoho-crm-elementor' ); ?></th>
					<th><?php esc_html_e( 'Status', 'zoho-crm-elementor' ); ?></th>
					<th><?php esc_html_e( 'Form', 'zoho-crm-elementor' ); ?></th>
					<th><?php esc_html_e( 'Module', 'zoho-crm-elementor' ); ?></th>
					<th><?php esc_html_e( 'Zoho record', 'zoho-crm-elementor' ); ?></th>
					<th><?php esc_html_e( 'Details', 'zoho-crm-elementor' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $result['rows'] ) ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No submissions have been logged yet.', 'zoho-crm-elementor' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $result['rows'] as $row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( ZCEI_OAuth::settings_url( array( 'tab' => 'log', 'entry' => $row['id'] ) ) ); ?>"><?php echo esc_html( self::local_time( $row['created_at'] ) ); ?></a></td>
						<td><?php echo self::status_badge( $row['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td><?php echo esc_html( $row['form_name'] ? $row['form_name'] : '—' ); ?></td>
						<td><?php echo esc_html( $row['module'] ); ?></td>
						<td>
							<?php if ( $row['record_id'] ) : ?>
								<a href="<?php echo esc_url( self::record_url( $row['module'], $row['record_id'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row['record_id'] ); ?></a>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( wp_trim_words( $row['message'], 24 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) ceil( $result['total'] / 25 );
		if ( $pages > 1 ) {
			$base_args = array(
				'tab'   => 'log',
				'paged' => '%#%',
			);
			if ( '' !== $status ) {
				$base_args['status'] = $status;
			}
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput
				array(
					'base'    => ZCEI_OAuth::settings_url( $base_args ),
					'format'  => '',
					'current' => $page,
					'total'   => $pages,
				)
			);
			echo '</div></div>';
		}
		?>
		<p class="zcei-buttons">
			<?php $this->action_button( 'clear_log', __( 'Clear log', 'zoho-crm-elementor' ), 'button zcei-danger', array(), __( 'Delete every entry in the activity log?', 'zoho-crm-elementor' ) ); ?>
		</p>
		<?php
	}

	private function render_entry( $id ) {
		$entry = ZCEI_Log::get( $id );
		echo '<p><a href="' . esc_url( ZCEI_OAuth::settings_url( array( 'tab' => 'log' ) ) ) . '">&larr; ' . esc_html__( 'Back to the activity log', 'zoho-crm-elementor' ) . '</a></p>';
		if ( ! $entry ) {
			echo '<p>' . esc_html__( 'Log entry not found.', 'zoho-crm-elementor' ) . '</p>';
			return;
		}
		$pretty = function ( $json ) {
			$data = json_decode( (string) $json, true );
			return null === $data ? '' : wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		};
		?>
		<div class="zcei-card">
			<h2>
				<?php
				/* translators: %d: log entry number */
				printf( esc_html__( 'Log entry #%d', 'zoho-crm-elementor' ), (int) $entry['id'] );
				?>
				<?php echo self::status_badge( $entry['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</h2>
			<table class="zcei-facts">
				<tr><th><?php esc_html_e( 'Date', 'zoho-crm-elementor' ); ?></th><td><?php echo esc_html( self::local_time( $entry['created_at'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Form', 'zoho-crm-elementor' ); ?></th><td><?php echo esc_html( $entry['form_name'] ); ?><?php echo $entry['post_id'] ? ' (' . esc_html__( 'page ID', 'zoho-crm-elementor' ) . ' ' . (int) $entry['post_id'] . ')' : ''; ?></td></tr>
				<tr><th><?php esc_html_e( 'Module', 'zoho-crm-elementor' ); ?></th><td><?php echo esc_html( $entry['module'] ); ?></td></tr>
				<?php if ( $entry['record_id'] ) : ?>
					<tr><th><?php esc_html_e( 'Zoho record', 'zoho-crm-elementor' ); ?></th><td><a href="<?php echo esc_url( self::record_url( $entry['module'], $entry['record_id'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $entry['record_id'] ); ?></a> (<?php echo esc_html( $entry['record_action'] ); ?>)</td></tr>
				<?php endif; ?>
				<tr><th><?php esc_html_e( 'Message', 'zoho-crm-elementor' ); ?></th><td><?php echo esc_html( $entry['message'] ); ?></td></tr>
			</table>
			<?php if ( $entry['request'] && in_array( $entry['status'], array( 'error', 'warning' ), true ) ) : ?>
				<?php
				$decoded_req    = json_decode( (string) $entry['request'], true );
				$resend_confirm = '';
				if ( 'warning' === $entry['status'] && is_array( $decoded_req ) && isset( $decoded_req['mode'] ) && 'insert' === $decoded_req['mode'] ) {
					$resend_confirm = __( 'A record was already created in Zoho CRM and this form is set to always create a new record. Resending will create a duplicate record. Continue?', 'zoho-crm-elementor' );
				}
				?>
				<p class="zcei-buttons"><?php $this->action_button( 'resend', __( 'Resend to Zoho CRM', 'zoho-crm-elementor' ), 'button button-primary', array( 'entry' => $entry['id'] ), $resend_confirm ); ?></p>
			<?php endif; ?>
			<?php if ( $entry['request'] ) : ?>
				<h3><?php esc_html_e( 'Data sent', 'zoho-crm-elementor' ); ?></h3>
				<pre class="zcei-json"><?php echo esc_html( $pretty( $entry['request'] ) ); ?></pre>
			<?php endif; ?>
			<?php if ( $entry['response'] ) : ?>
				<h3><?php esc_html_e( 'Zoho response', 'zoho-crm-elementor' ); ?></h3>
				<pre class="zcei-json"><?php echo esc_html( $pretty( $entry['response'] ) ); ?></pre>
			<?php endif; ?>
		</div>
		<?php
	}
}
