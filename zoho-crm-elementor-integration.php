<?php
/**
 * Plugin Name: Zoho CRM Integration for Elementor Forms
 * Description: Sends Elementor Pro form submissions to Zoho CRM, with field mapping, duplicate handling, conditional tags, notes, file attachments and an activity log.
 * Version: 1.0.1
 * Tested up to: 7.1.5
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Potomac Technologies, LLC
 * Author URI: https://potomactech.net
 * License: GPL-3.0-or-later
 * Text Domain: zoho-crm-elementor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'ZCEI_VERSION', '1.0.1' );
define( 'ZCEI_FILE', __FILE__ );
define( 'ZCEI_PATH', plugin_dir_path( __FILE__ ) );
define( 'ZCEI_URL', plugin_dir_url( __FILE__ ) );

// Check GitHub for new releases and install them through the WordPress updater.
$zcei_puc_file = ZCEI_PATH . 'plugin-update-checker/plugin-update-checker.php';

if ( file_exists( $zcei_puc_file ) ) {
	require_once $zcei_puc_file;

	$zcei_update_checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
		'https://github.com/rosspotomactech/Zoho-CRM-Elementor-Integration/',
		__FILE__,
		'zoho-crm-elementor-integration'
	);

	// Install updates from the release ZIP built by the GitHub Action.
	$zcei_update_checker->getVcsApi()->enableReleaseAssets();
}

require_once ZCEI_PATH . 'includes/class-zcei-crypto.php';
require_once ZCEI_PATH . 'includes/class-zcei-api.php';
require_once ZCEI_PATH . 'includes/class-zcei-log.php';
require_once ZCEI_PATH . 'includes/class-zcei-submission.php';
require_once ZCEI_PATH . 'includes/class-zcei-oauth.php';
require_once ZCEI_PATH . 'includes/class-zcei-migrator.php';

register_activation_hook( __FILE__, array( 'ZCEI_Log', 'install' ) );
register_deactivation_hook( __FILE__, array( 'ZCEI_Log', 'unschedule' ) );

add_action( 'plugins_loaded', function () {
	ZCEI_Log::maybe_upgrade();
	ZCEI_Log::register_hooks();
	ZCEI_OAuth::register_hooks();

	if ( is_admin() ) {
		require_once ZCEI_PATH . 'includes/class-zcei-settings.php';
		new ZCEI_Settings();
	}

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once ZCEI_PATH . 'includes/class-zcei-cli.php';
		WP_CLI::add_command( 'zoho-crm', 'ZCEI_CLI' );
	}
} );

/**
 * Register the "Zoho CRM" action in the Elementor Pro form widget.
 */
add_action( 'elementor_pro/forms/actions/register', function ( $form_actions_registrar ) {
	require_once ZCEI_PATH . 'includes/class-zcei-elementor-action.php';
	$form_actions_registrar->register( new ZCEI_Elementor_Action() );
} );

/**
 * Add a Settings link on the Plugins screen.
 */
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	$url = admin_url( 'options-general.php?page=zoho-crm-elementor' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'zoho-crm-elementor' ) . '</a>' );
	return $links;
} );
