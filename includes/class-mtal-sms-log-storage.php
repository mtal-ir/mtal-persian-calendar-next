<?php
/**
 * Append-only, privacy-minimized history for MTAL SMS notifications.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_SMS_Log_Storage {

	const DB_VERSION = '1';
	const DB_VERSION_OPTION = 'mtal_sms_logs_db_version';

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_sms_logs';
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
		$table = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			notification_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event_type varchar(60) NOT NULL,
			recipient_type varchar(30) NOT NULL DEFAULT '',
			notification_status varchar(30) NOT NULL DEFAULT '',
			provider_message_id varchar(191) NOT NULL DEFAULT '',
			provider_ret_status int(11) NULL,
			provider_ret_message varchar(191) NOT NULL DEFAULT '',
			delivery_status varchar(30) NOT NULL DEFAULT '',
			delivery_code int(11) NULL,
			delivery_message varchar(191) NOT NULL DEFAULT '',
			error_code varchar(100) NOT NULL DEFAULT '',
			error_message varchar(500) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY notification_id (notification_id),
			KEY order_id (order_id),
			KEY event_type (event_type),
			KEY created_at (created_at)
		) {$charset_collate};";
		dbDelta( $sql );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Append one safe event. Logging must never interrupt notification delivery.
	 *
	 * @param array $data Event snapshot.
	 * @return int|false
	 */
	public static function record( $data ) {
		global $wpdb;
		if ( ! is_array( $data ) || empty( $data['event_type'] ) ) {
			return false;
		}

		$allowed_events = array(
			'notification_created',
			'processing_started',
			'provider_accepted',
			'provider_failed',
			'delivery_checked',
			'delivery_updated',
			'notification_uncertain',
			'notification_cancelled',
		);
		$event_type = sanitize_key( $data['event_type'] );
		if ( ! in_array( $event_type, $allowed_events, true ) ) {
			return false;
		}

		$error_message = isset( $data['error_message'] ) && is_scalar( $data['error_message'] )
			? sanitize_textarea_field( (string) $data['error_message'] )
			: '';
		$error_message = self::redact_sensitive_text( $error_message );
		$error_message = self::truncate( $error_message, 500 );

		$provider_message = isset( $data['provider_ret_message'] ) && is_scalar( $data['provider_ret_message'] )
			? sanitize_text_field( (string) $data['provider_ret_message'] )
			: '';
		$delivery_message = isset( $data['delivery_message'] ) && is_scalar( $data['delivery_message'] )
			? sanitize_text_field( (string) $data['delivery_message'] )
			: '';

		$row = array(
			'notification_id' => isset( $data['notification_id'] ) ? absint( $data['notification_id'] ) : 0,
			'order_id' => isset( $data['order_id'] ) ? absint( $data['order_id'] ) : 0,
			'event_type' => $event_type,
			'recipient_type' => isset( $data['recipient_type'] ) ? sanitize_key( $data['recipient_type'] ) : '',
			'notification_status' => isset( $data['notification_status'] ) ? sanitize_key( $data['notification_status'] ) : '',
			'provider_message_id' => isset( $data['provider_message_id'] ) && is_scalar( $data['provider_message_id'] )
				? self::truncate( sanitize_text_field( (string) $data['provider_message_id'] ), 191 )
				: '',
			'provider_ret_status' => isset( $data['provider_ret_status'] ) && is_numeric( $data['provider_ret_status'] ) ? (int) $data['provider_ret_status'] : null,
			'provider_ret_message' => self::truncate( self::redact_sensitive_text( $provider_message ), 191 ),
			'delivery_status' => isset( $data['delivery_status'] ) ? sanitize_key( $data['delivery_status'] ) : '',
			'delivery_code' => isset( $data['delivery_code'] ) && is_numeric( $data['delivery_code'] ) ? (int) $data['delivery_code'] : null,
			'delivery_message' => self::truncate( self::redact_sensitive_text( $delivery_message ), 191 ),
			'error_code' => isset( $data['error_code'] ) ? self::truncate( sanitize_key( $data['error_code'] ), 100 ) : '',
			'error_message' => $error_message,
			'created_at' => current_time( 'mysql', true ),
		);

		$inserted = $wpdb->insert( self::table_name(), $row );
		return false === $inserted ? false : absint( $wpdb->insert_id );
	}

	private static function redact_sensitive_text( $text ) {
		$text = preg_replace( '/(?<!\d)(?:\+98|0098|98)?0?9\d{9}(?!\d)/u', '[شماره حذف شد]', (string) $text );
		$text = preg_replace( '/https?:\/\/\S+/iu', '[پیوند حذف شد]', $text );
		$text = preg_replace( '/(?:api[_ -]?key|password|token|authorization)\s*[:=]\s*\S+/iu', '[اطلاعات محرمانه حذف شد]', $text );
		return $text;
	}

	private static function truncate( $value, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $value, 0, $length ) : substr( (string) $value, 0, $length );
	}
}
