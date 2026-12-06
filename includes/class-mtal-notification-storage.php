<?php
/**
 * Persistence layer for notification delivery records.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Notification_Storage {

	const DB_VERSION = '1';
	const DB_VERSION_OPTION = 'mtal_notifications_db_version';

	/**
	 * Return the dedicated notification table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_notifications';
	}

	/**
	 * Create or upgrade the notification table.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
			return;
		}
		self::create_table();
	}

	/**
	 * Install the table using WordPress dbDelta.
	 *
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			notification_key varchar(191) NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event_type varchar(100) NOT NULL,
			recipient_type varchar(30) NOT NULL,
			recipient_id bigint(20) unsigned NOT NULL DEFAULT 0,
			channel varchar(20) NOT NULL,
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

	/**
	 * Insert a new notification record.
	 *
	 * @param array $data Record fields.
	 * @return int|false Inserted ID or false.
	 */
	public static function insert( $data ) {
		global $wpdb;

		$inserted = $wpdb->insert(
			self::table_name(),
			$data,
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		return false === $inserted ? false : absint( $wpdb->insert_id );
	}

	/**
	 * Find a notification by its unique key.
	 *
	 * @param string $notification_key Stable key.
	 * @return object|null
	 */
	public static function get_by_key( $notification_key ) {
		global $wpdb;
		$table = self::table_name();

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE notification_key = %s LIMIT 1",
				$notification_key
			)
		);
	}

	/**
	 * Find a notification by its primary ID.
	 *
	 * @param int $notification_id Record ID.
	 * @return object|null
	 */
	public static function get( $notification_id ) {
		global $wpdb;
		$table = self::table_name();

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d LIMIT 1",
				absint( $notification_id )
			)
		);
	}

	/**
	 * Update a notification record.
	 *
	 * @param int   $notification_id Record ID.
	 * @param array $data            Fields to update.
	 * @return int|false
	 */
	public static function update( $notification_id, $data ) {
		global $wpdb;

		return $wpdb->update(
			self::table_name(),
			$data,
			array( 'id' => absint( $notification_id ) )
		);
	}
}
