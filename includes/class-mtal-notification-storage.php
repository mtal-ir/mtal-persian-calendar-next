<?php
/**
 * Persistence layer for notification delivery records.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Notification_Storage {

	const DB_VERSION = '3';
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
			provider_message_id varchar(191) NOT NULL DEFAULT '',
			provider_ret_status int(11) NULL,
			provider_ret_message varchar(191) NOT NULL DEFAULT '',
			delivery_status varchar(30) NOT NULL DEFAULT '',
			delivery_code int(11) NULL,
			delivery_message varchar(191) NOT NULL DEFAULT '',
			delivery_checked_at datetime NULL,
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
	 * Encrypt notification template variables at rest.
	 *
	 * AES-256-GCM authenticates the payload and keeps order/payment URLs out
	 * of plaintext database fields. Fail closed if encryption is unavailable.
	 *
	 * @param string $plaintext JSON payload.
	 * @return string|WP_Error
	 */
	public static function encrypt_payload( $plaintext ) {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'random_bytes' ) ) {
			return new WP_Error( 'notification_encryption_unavailable', 'رمزگذاری محتوای اعلان در این سرور در دسترس نیست.' );
		}
		try {
			$iv = random_bytes( 12 );
		} catch ( Exception $exception ) {
			return new WP_Error( 'notification_encryption_failed', 'ساخت کلید تصادفی برای محتوای اعلان انجام نشد.' );
		}
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-booking-notification-payload', true );
		$tag = '';
		$ciphertext = openssl_encrypt( (string) $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ciphertext || 16 !== strlen( $tag ) ) {
			return new WP_Error( 'notification_encryption_failed', 'رمزگذاری محتوای اعلان انجام نشد.' );
		}
		return 'gcm:' . base64_encode( $iv . $tag . $ciphertext );
	}

	/**
	 * Decrypt a stored notification payload.
	 *
	 * @param string $encrypted Encrypted payload envelope.
	 * @return string|WP_Error
	 */
	public static function decrypt_payload( $encrypted ) {
		if ( 0 !== strpos( (string) $encrypted, 'gcm:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'notification_payload_unreadable', 'قالب رمزگذاری محتوای اعلان معتبر یا قابل پشتیبانی نیست.' );
		}
		$raw = base64_decode( substr( (string) $encrypted, 4 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return new WP_Error( 'notification_payload_corrupt', 'محتوای رمزگذاری‌شده اعلان ناقص است.' );
		}
		$iv = substr( $raw, 0, 12 );
		$tag = substr( $raw, 12, 16 );
		$ciphertext = substr( $raw, 28 );
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-booking-notification-payload', true );
		$plaintext = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '' );
		return false === $plaintext
			? new WP_Error( 'notification_payload_decryption_failed', 'رمزگشایی محتوای اعلان انجام نشد.' )
			: $plaintext;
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
		// A crashed SMS worker may have died after Payamito accepted the request.
		// Never automatically retry that ambiguous delivery outcome.
		$sms_uncertain = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'uncertain', available_at = %s, updated_at = %s,
				last_error = %s WHERE status = 'processing' AND channel = 'sms' AND updated_at < %s",
				'9999-12-31 23:59:59',
				current_time( 'mysql', true ),
				'Processing lease expired; SMS delivery outcome is uncertain. Automatic retry paused.',
				$cutoff
			)
		);
		// Preserve the existing retry policy for non-SMS channels.
		$requeued = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'queued', available_at = %s, updated_at = %s,
				last_error = %s WHERE status = 'processing' AND channel <> 'sms' AND updated_at < %s AND attempts < %d",
				current_time( 'mysql', true ),
				current_time( 'mysql', true ),
				'Processing lease expired; queued for retry.',
				$cutoff,
				MTAL_Notification::MAX_ATTEMPTS
			)
		);
		$exhausted = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'failed', available_at = %s, updated_at = %s,
				last_error = %s WHERE status = 'processing' AND channel <> 'sms' AND updated_at < %s AND attempts >= %d",
				'9999-12-31 23:59:59',
				current_time( 'mysql', true ),
				'Processing lease expired after maximum attempts.',
				$cutoff,
				MTAL_Notification::MAX_ATTEMPTS
			)
		);
		return false === $sms_uncertain || false === $requeued || false === $exhausted
			? false
			: (int) $sms_uncertain + (int) $requeued + (int) $exhausted;
	}
}
