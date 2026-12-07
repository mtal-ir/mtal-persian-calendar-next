<?php
/**
 * Persistence layer for notification delivery records.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Notification_Storage {

	const DB_VERSION = '2';
	const DB_VERSION_OPTION = 'mtal_notifications_db_version';

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_notifications';
	}

	public static function maybe_upgrade() {
		if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
			return;
		}
		self::create_table();
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table_name = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			notification_key varchar(191) NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event_type varchar(100) NOT NULL,
			recipient_type varchar(30) NOT NULL,
			recipient_id bigint(20) unsigned NOT NULL DEFAULT 0,
			channel varchar(20) NOT NULL,
			pattern_id varchar(191) NOT NULL DEFAULT '',
			payload longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			available_at datetime NOT NULL,
			last_error text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY notification_key (notification_key),
			KEY order_id (order_id),
			KEY status_available (status,available_at),
			KEY event_type (event_type)
		) {$charset_collate};";
		dbDelta( $sql );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	public static function insert( $data ) {
		global $wpdb;
		$inserted = $wpdb->insert( self::table_name(), $data );
		return false === $inserted ? false : absint( $wpdb->insert_id );
	}

	public static function get_by_key( $notification_key ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE notification_key = %s LIMIT 1", $notification_key ) );
	}

	public static function get( $notification_id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", absint( $notification_id ) ) );
	}

	public static function update( $notification_id, $data ) {
		global $wpdb;
		return $wpdb->update( self::table_name(), $data, array( 'id' => absint( $notification_id ) ) );
	}

	/**
	 * Atomically claim one due notification. A concurrent worker cannot claim it twice.
	 *
	 * @return object|false
	 */
	public static function claim( $notification_id ) {
		global $wpdb;
		$table = self::table_name();
		$now = current_time( 'mysql', true );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				SET status = 'processing', attempts = attempts + 1, last_error = '', updated_at = %s
				WHERE id = %d AND status IN ('queued','failed') AND available_at <= %s AND attempts < %d",
				$now,
				absint( $notification_id ),
				$now,
				MTAL_Notification::MAX_ATTEMPTS
			)
		);
		return 1 === (int) $updated ? self::get( $notification_id ) : false;
	}

	/** Return IDs of notifications ready for delivery or retry. */
	public static function get_due_ids( $limit = 30 ) {
		global $wpdb;
		$table = self::table_name();
		$limit = min( 100, max( 1, absint( $limit ) ) );
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table}
				WHERE status IN ('queued','failed') AND available_at <= %s AND attempts < %d
				ORDER BY id ASC LIMIT %d",
				current_time( 'mysql', true ),
				MTAL_Notification::MAX_ATTEMPTS,
				$limit
			)
		);
	}

	/** Requeue abandoned processing records after the worker lease expires. */
	public static function recover_stale( $minutes = 10 ) {
		global $wpdb;
		$table = self::table_name();
		$minutes = max( 2, absint( $minutes ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $minutes * MINUTE_IN_SECONDS ) );
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'queued', available_at = %s, updated_at = %s,
				last_error = %s WHERE status = 'processing' AND updated_at < %s AND attempts < %d",
				current_time( 'mysql', true ),
				current_time( 'mysql', true ),
				'Processing lease expired; queued for retry.',
				$cutoff,
				MTAL_Notification::MAX_ATTEMPTS
			)
		);
	}
}
