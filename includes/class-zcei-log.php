<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activity log: one row per form submission handled by the Zoho CRM action.
 */
class ZCEI_Log {

	const DB_VERSION = '1';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'zcei_log';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				status varchar(20) NOT NULL DEFAULT '',
				form_name varchar(191) NOT NULL DEFAULT '',
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				module varchar(100) NOT NULL DEFAULT '',
				record_id varchar(40) NOT NULL DEFAULT '',
				record_action varchar(20) NOT NULL DEFAULT '',
				message text NULL,
				request longtext NULL,
				response longtext NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY status (status)
			) {$charset};"
		);
		update_option( 'zcei_db_version', self::DB_VERSION, false );
		self::schedule();
	}

	public static function maybe_upgrade() {
		if ( get_option( 'zcei_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function register_hooks() {
		add_action( 'zcei_daily_cleanup', array( __CLASS__, 'cleanup' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'zcei_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'zcei_daily_cleanup' );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( 'zcei_daily_cleanup' );
	}

	public static function cleanup() {
		global $wpdb;
		$days = max( 1, (int) ZCEI_API::settings()['log_retention'] );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * @param array $entry status, form_name, post_id, module, record_id, record_action, message, request, response
	 * @return int Log entry ID.
	 */
	public static function add( $entry ) {
		global $wpdb;
		$store_payloads = ! empty( ZCEI_API::settings()['log_payloads'] );
		$status         = isset( $entry['status'] ) ? (string) $entry['status'] : 'error';
		$keep_request   = $store_payloads || in_array( $status, array( 'error', 'warning' ), true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'status'        => $status,
				'form_name'     => isset( $entry['form_name'] ) ? mb_substr( (string) $entry['form_name'], 0, 191 ) : '',
				'post_id'       => isset( $entry['post_id'] ) ? (int) $entry['post_id'] : 0,
				'module'        => isset( $entry['module'] ) ? (string) $entry['module'] : '',
				'record_id'     => isset( $entry['record_id'] ) ? (string) $entry['record_id'] : '',
				'record_action' => isset( $entry['record_action'] ) ? (string) $entry['record_action'] : '',
				'message'       => isset( $entry['message'] ) ? (string) $entry['message'] : '',
				'request'       => isset( $entry['request'] ) && $keep_request ? wp_json_encode( $entry['request'] ) : null,
				'response'      => isset( $entry['response'] ) && $store_payloads ? wp_json_encode( $entry['response'] ) : null,
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public static function query( $args = array() ) {
		global $wpdb;
		$args   = wp_parse_args( $args, array( 'status' => '', 'per_page' => 25, 'page' => 1 ) );
		$where  = '1=1';
		$params = array();
		if ( '' !== $args['status'] ) {
			$where   .= ' AND status = %s';
			$params[] = $args['status'];
		}
		$table    = self::table();
		$per_page = max( 1, (int) $args['per_page'] );
		$total    = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) : "SELECT COUNT(*) FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB
		$params[] = $per_page;
		$params[] = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, status, form_name, post_id, module, record_id, record_action, message FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $params ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array(
			'total' => $total,
			'rows'  => $rows,
		);
	}

	public static function counts() {
		global $wpdb;
		$rows   = $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY status', ARRAY_A ); // phpcs:ignore WordPress.DB
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		return $counts;
	}

	public static function clear() {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . self::table() ); // phpcs:ignore WordPress.DB
	}
}
