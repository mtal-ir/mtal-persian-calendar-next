<?php
/**
 * Persistence layer for notification delivery records.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Notification_Storage {

	const DB_VERSION = '5';
	const DB_VERSION_OPTION = 'mtal_notifications_db_version';

	/** Runtime guard: no queueing or delivery until migration and key config are ready. */
	public static function is_security_ready() {
		return self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' )
			&& false !== self::get_active_encryption_key()
			&& defined( 'MTAL_SMS_FINGERPRINT_KEY' )
			&& is_string( MTAL_SMS_FINGERPRINT_KEY )
			&& (bool) preg_match( '/^[a-f0-9]{64}$/i', MTAL_SMS_FINGERPRINT_KEY );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_notifications';
	}

	public static function maybe_upgrade() {
		// Security migration is deliberately not automatic. Run the read-only
		// WP-CLI preflight first, review its report, then authorize migration
		// through a separate controlled operation.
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
			sms_destination_ciphertext longtext NULL,
			sms_destination_fingerprint char(64) NOT NULL DEFAULT '',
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
			KEY event_type (event_type),
			KEY sms_destination_fingerprint (sms_destination_fingerprint)
		) {$charset_collate};";
		dbDelta( $sql );
		$revocations_table = $wpdb->prefix . 'mtal_sms_destination_revocations';
		$revocations_sql = "CREATE TABLE {$revocations_table} (
			fingerprint char(64) NOT NULL,
			revoked_at datetime NOT NULL,
			revocation_source varchar(50) NOT NULL DEFAULT 'explicit',
			PRIMARY KEY  (fingerprint),
			KEY revoked_at (revoked_at)
		) {$charset_collate};";
		dbDelta( $revocations_sql );

		$has_ciphertext = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table_name} LIKE %s", 'sms_destination_ciphertext' ) );
		$has_fingerprint = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table_name} LIKE %s", 'sms_destination_fingerprint' ) );
		$has_payload = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table_name} LIKE %s", 'payload' ) );
		$has_revocation_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $revocations_table ) ) );
		if ( ! $has_ciphertext || ! $has_fingerprint || ! $has_payload || $has_revocation_table !== $revocations_table ) {
			return;
		}

		// A genuinely fresh, empty installation has no legacy ciphertext to
		// migrate. Mark its schema current so the worker can start once keys
		// are configured. Never infer freshness from an existing data set.
		if ( false === get_option( self::DB_VERSION_OPTION, false ) ) {
			$wpdb->last_error = '';
			$notification_count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );
			if ( ! empty( $wpdb->last_error ) || null === $notification_count ) {
				return;
			}
			$wpdb->last_error = '';
			$revocation_count = $wpdb->get_var( "SELECT COUNT(*) FROM {$revocations_table}" );
			if ( ! empty( $wpdb->last_error ) || null === $revocation_count || 0 !== (int) $notification_count || 0 !== (int) $revocation_count ) {
				return;
			}
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		}
	}

	/**
	 * Run the legacy ciphertext migration only after an explicit preflight review.
	 * This method is intentionally not called during normal WordPress requests.
	 *
	 * @return bool Whether the migration completed and its version marker was saved.
	 */
	public static function migrate_legacy_ciphertext() {
		global $wpdb;
		$table_name = self::table_name();
		$revocations_table = $wpdb->prefix . 'mtal_sms_destination_revocations';
		if ( ! class_exists( 'MTAL_Notification_Security_Diagnostic' ) ) {
			return false;
		}
		$preflight = MTAL_Notification_Security_Diagnostic::build_report();
		if ( empty( $preflight['summary']['ready_for_migration_review'] ) ) {
			return false;
		}
		$required_columns = array( 'payload', 'sms_destination_ciphertext', 'sms_destination_fingerprint', 'channel', 'status' );
		foreach ( $required_columns as $column ) {
			$wpdb->last_error = '';
			$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table_name} LIKE %s", $column ) );
			if ( ! empty( $wpdb->last_error ) || ! $found ) {
				return false;
			}
		}
		$wpdb->last_error = '';
		$has_revocation_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $revocations_table ) ) );
		if ( ! empty( $wpdb->last_error ) || $has_revocation_table !== $revocations_table ) {
			return false;
		}

		// Preserve every historical revocation fingerprint: the configured key
		// must exactly match the legacy derived key before migration can proceed.
		if ( ! self::legacy_fingerprint_key_is_preserved() || ! self::get_active_encryption_key() ) {
			return false;
		}

		// Legacy SMS rows without a destination snapshot cannot be safely sent.
		$quarantined = $wpdb->query(
			"UPDATE {$table_name}
			SET status = 'needs_review', last_error = 'Legacy SMS notification has no encrypted destination snapshot.'
			WHERE channel = 'sms' AND status IN ('queued','failed','processing')
			AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')"
		);
		if ( false === $quarantined ) {
			return false;
		}

		// Convert legacy ciphertext in bounded batches. Each row is updated only
		// after successful authenticated decryption and encryption; retries skip
		// rows already carrying the gcm2 envelope.
		$last_id = 0;
		while ( true ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, channel, payload, sms_destination_ciphertext FROM {$table_name}
					WHERE id > %d AND (payload LIKE 'gcm:%' OR sms_destination_ciphertext LIKE 'gcm1:%')
					ORDER BY id ASC LIMIT 100",
					$last_id
				)
			);
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
				return false;
			}
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				$last_id = absint( $row->id );
				$updates = array();
				if ( 0 === strpos( (string) $row->payload, 'gcm:' ) ) {
					$plain_payload = self::decrypt_legacy_payload( $row->payload );
					if ( is_wp_error( $plain_payload ) ) {
						return false;
					}
					$encrypted_payload = self::encrypt_payload( $plain_payload );
					if ( is_wp_error( $encrypted_payload ) ) {
						return false;
					}
					$updates['payload'] = $encrypted_payload;
				}
				if ( 0 === strpos( (string) $row->sms_destination_ciphertext, 'gcm1:' ) ) {
					$plain_destination = self::decrypt_legacy_sms_destination( $row->sms_destination_ciphertext );
					if ( is_wp_error( $plain_destination ) ) {
						return false;
					}
					$encrypted_destination = self::encrypt_sms_destination( $plain_destination );
					if ( is_wp_error( $encrypted_destination ) ) {
						return false;
					}
					$updates['sms_destination_ciphertext'] = $encrypted_destination;
				}
				if ( ! empty( $updates ) ) {
					$updated = $wpdb->update( $table_name, $updates, array( 'id' => $last_id ) );
					if ( false === $updated ) {
						return false;
					}
				}
			}
		}

		// No legacy envelopes may remain when the version marker is advanced.
		$legacy_left = $wpdb->get_var( "SELECT id FROM {$table_name} WHERE payload LIKE 'gcm:%' OR sms_destination_ciphertext LIKE 'gcm1:%' LIMIT 1" );
		if ( ! empty( $wpdb->last_error ) || $legacy_left ) {
			return false;
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		return self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' );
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
	/** Read and validate the configured versioned encryption keyring. */
	private static function get_encryption_keyring() {
		if ( ! defined( 'MTAL_NOTIFICATION_ENCRYPTION_KEYS' ) || ! is_array( MTAL_NOTIFICATION_ENCRYPTION_KEYS ) ) {
			return array();
		}
		$keys = array();
		foreach ( MTAL_NOTIFICATION_ENCRYPTION_KEYS as $key_id => $encoded_key ) {
			$key_id = is_string( $key_id ) ? sanitize_key( $key_id ) : '';
			if ( '' === $key_id || ! is_string( $encoded_key ) || ! preg_match( '/^[a-f0-9]{64}$/i', $encoded_key ) ) {
				continue;
			}
			$keys[ $key_id ] = hex2bin( strtolower( $encoded_key ) );
		}
		return $keys;
	}

	private static function get_active_encryption_key() {
		if ( ! defined( 'MTAL_NOTIFICATION_ACTIVE_KEY_ID' ) ) {
			return false;
		}
		$key_id = sanitize_key( MTAL_NOTIFICATION_ACTIVE_KEY_ID );
		$keyring = self::get_encryption_keyring();
		return isset( $keyring[ $key_id ] ) && 32 === strlen( $keyring[ $key_id ] )
			? array( $key_id, $keyring[ $key_id ] )
			: false;
	}

	private static function legacy_fingerprint_key_is_preserved() {
		if ( ! defined( 'MTAL_SMS_FINGERPRINT_KEY' ) || ! is_string( MTAL_SMS_FINGERPRINT_KEY )
			|| ! preg_match( '/^[a-f0-9]{64}$/i', MTAL_SMS_FINGERPRINT_KEY ) ) {
			return false;
		}
		$salt = wp_salt( 'auth' );
		if ( ! is_string( $salt ) || '' === $salt ) {
			return false;
		}
		$legacy = hash_hmac( 'sha256', $salt, 'mtal-booking-sms-destination-fingerprint-key-v1', true );
		return hash_equals( bin2hex( $legacy ), strtolower( MTAL_SMS_FINGERPRINT_KEY ) );
	}

	private static function decrypt_legacy_payload( $encrypted ) {
		if ( 0 !== strpos( (string) $encrypted, 'gcm:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'notification_legacy_payload_unreadable', 'محتوای قدیمی اعلان قابل رمزگشایی نیست.' );
		}
		$salt = wp_salt( 'auth' );
		$raw = base64_decode( substr( (string) $encrypted, 4 ), true );
		if ( ! is_string( $salt ) || '' === $salt || false === $raw || strlen( $raw ) < 29 ) {
			return new WP_Error( 'notification_legacy_payload_corrupt', 'محتوای قدیمی اعلان ناقص است.' );
		}
		$key = hash_hmac( 'sha256', $salt, 'mtal-booking-notification-payload', true );
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), '' );
		return false === $plain ? new WP_Error( 'notification_legacy_payload_decryption_failed', 'رمزگشایی محتوای قدیمی اعلان انجام نشد.' ) : $plain;
	}

	private static function decrypt_legacy_sms_destination( $encrypted ) {
		if ( 0 !== strpos( (string) $encrypted, 'gcm1:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'notification_legacy_destination_unreadable', 'Snapshot قدیمی مقصد پیامک قابل رمزگشایی نیست.' );
		}
		$salt = wp_salt( 'auth' );
		$raw = base64_decode( substr( (string) $encrypted, 5 ), true );
		if ( ! is_string( $salt ) || '' === $salt || false === $raw || strlen( $raw ) < 29 ) {
			return new WP_Error( 'notification_legacy_destination_corrupt', 'Snapshot قدیمی مقصد پیامک ناقص است.' );
		}
		$key = hash_hmac( 'sha256', $salt, 'mtal-booking-sms-destination-encryption-v1', true );
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), '' );
		return is_string( $plain ) && preg_match( '/^09[0-9]{9}$/', $plain )
			? $plain
			: new WP_Error( 'notification_legacy_destination_decryption_failed', 'رمزگشایی یا اعتبارسنجی Snapshot قدیمی مقصد پیامک انجام نشد.' );
	}

	private static function encrypt_envelope( $plaintext, $purpose ) {
		$active = self::get_active_encryption_key();
		if ( ! $active || ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'random_bytes' ) ) {
			return new WP_Error( 'notification_encryption_unavailable', 'کلید نسخه‌دار رمزگذاری اعلان در دسترس نیست.' );
		}
		try {
			$iv = random_bytes( 12 );
		} catch ( Exception $exception ) {
			return new WP_Error( 'notification_encryption_failed', 'ساخت مقدار تصادفی برای رمزگذاری انجام نشد.' );
		}
		list( $key_id, $key ) = $active;
		$tag = '';
		$ciphertext = openssl_encrypt( (string) $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $purpose, 16 );
		if ( false === $ciphertext || 16 !== strlen( $tag ) ) {
			return new WP_Error( 'notification_encryption_failed', 'رمزگذاری اعلان انجام نشد.' );
		}
		return 'gcm2:' . $key_id . ':' . base64_encode( $iv . $tag . $ciphertext );
	}

	private static function decrypt_envelope( $encrypted, $purpose ) {
		if ( ! is_string( $encrypted ) || ! preg_match( '/^gcm2:([a-z0-9_-]+):(.+)$/', $encrypted, $matches ) || ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'notification_ciphertext_unreadable', 'قالب رمزگذاری اعلان معتبر یا قابل پشتیبانی نیست.' );
		}
		$keyring = self::get_encryption_keyring();
		$key_id = $matches[1];
		if ( ! isset( $keyring[ $key_id ] ) ) {
			return new WP_Error( 'notification_encryption_key_missing', 'کلید نسخهٔ لازم برای رمزگشایی اعلان موجود نیست.' );
		}
		$raw = base64_decode( $matches[2], true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return new WP_Error( 'notification_ciphertext_corrupt', 'محتوای رمزگذاری‌شده اعلان ناقص است.' );
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $keyring[ $key_id ], OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), $purpose );
		return false === $plain ? new WP_Error( 'notification_decryption_failed', 'رمزگشایی اعلان انجام نشد.' ) : $plain;
	}

	/** Encrypt notification template variables at rest using the active key ID. */
	public static function encrypt_payload( $plaintext ) {
		return self::encrypt_envelope( $plaintext, 'mtal-notification-payload-v2' );
	}

	/** Decrypt a stored notification payload using its envelope key ID. */
	public static function decrypt_payload( $encrypted ) {
		return self::decrypt_envelope( $encrypted, 'mtal-notification-payload-v2' );
	}

	/** Encrypt a normalized SMS destination with the active versioned key. */
	public static function encrypt_sms_destination( $mobile ) {
		$mobile = is_string( $mobile ) ? trim( $mobile ) : '';
		if ( ! preg_match( '/^09[0-9]{9}$/' , $mobile ) ) {
			return new WP_Error( 'notification_destination_invalid', 'مقصد پیامک معتبر نیست.' );
		}
		return self::encrypt_envelope( $mobile, 'mtal-sms-destination-v2' );
	}

	/** Decrypt an SMS destination only for in-memory delivery. */
	public static function decrypt_sms_destination( $encrypted ) {
		$mobile = self::decrypt_envelope( $encrypted, 'mtal-sms-destination-v2' );
		if ( is_wp_error( $mobile ) ) {
			return $mobile;
		}
		return preg_match( '/^09[0-9]{9}$/' , $mobile )
			? $mobile
			: new WP_Error( 'notification_destination_decryption_failed', 'اعتبارسنجی مقصد پیامک انجام نشد.' );
	}

	/** Return a keyed fingerprint stable across auth-salt and encryption-key rotations. */
	public static function fingerprint_sms_destination( $mobile ) {
		$mobile = is_string( $mobile ) ? trim( $mobile ) : '';
		if ( ! preg_match( '/^09[0-9]{9}$/' , $mobile ) || ! defined( 'MTAL_SMS_FINGERPRINT_KEY' )
			|| ! is_string( MTAL_SMS_FINGERPRINT_KEY ) || ! preg_match( '/^[a-f0-9]{64}$/i', MTAL_SMS_FINGERPRINT_KEY ) ) {
			return new WP_Error( 'notification_destination_fingerprint_invalid', 'کلید پایدار شناسه مقصد پیامک در دسترس نیست.' );
		}
		$key = hex2bin( strtolower( MTAL_SMS_FINGERPRINT_KEY ) );
		return hash_hmac( 'sha256', $mobile, $key );
	}

	/** Acquire a destination-scoped lock shared by delivery and revocation. */
	public static function acquire_destination_lock( $fingerprint ) {
		global $wpdb;
		if ( ! is_string( $fingerprint ) || ! preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			return false;
		}
		$name = 'mtal_sms_dst_' . substr( $fingerprint, 0, 40 );
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
	}

	public static function release_destination_lock( $fingerprint ) {
		global $wpdb;
		if ( is_string( $fingerprint ) && preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			$name = 'mtal_sms_dst_' . substr( $fingerprint, 0, 40 );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}


	/** Check whether a keyed destination fingerprint has been explicitly revoked. */
	public static function is_sms_destination_revoked( $fingerprint ) {
		global $wpdb;
		if ( ! is_string( $fingerprint ) || ! preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			return true;
		}
		$table = $wpdb->prefix . 'mtal_sms_destination_revocations';
		$revoked = $wpdb->get_var( $wpdb->prepare( "SELECT fingerprint FROM {$table} WHERE fingerprint = %s LIMIT 1", $fingerprint ) );
		// If revocation state cannot be read, fail closed and suppress delivery.
		if ( ! empty( $wpdb->last_error ) ) {
			return true;
		}
		return (bool) $revoked;
	}

	/** Persist a revocation so future notifications cannot reuse this destination. */
	public static function add_sms_destination_revocation( $fingerprint, $source = 'explicit' ) {
		global $wpdb;
		if ( ! is_string( $fingerprint ) || ! preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'mtal_sms_destination_revocations';
		$source = sanitize_key( $source );
		if ( '' === $source ) {
			$source = 'explicit';
		}
		return false !== $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (fingerprint, revoked_at, revocation_source) VALUES (%s, %s, %s)
				ON DUPLICATE KEY UPDATE revoked_at = VALUES(revoked_at), revocation_source = VALUES(revocation_source)",
				$fingerprint,
				current_time( 'mysql', true ),
				$source
			)
		);
	}

	/** Explicitly clear a revocation only after a new authorization/consent action. */
	public static function clear_sms_destination_revocation( $fingerprint ) {
		global $wpdb;
		if ( ! is_string( $fingerprint ) || ! preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'mtal_sms_destination_revocations';
		return false !== $wpdb->delete( $table, array( 'fingerprint' => $fingerprint ), array( '%s' ) );
	}

	/** Cancel all unsent records for a revoked destination. */
	public static function cancel_unsent_for_fingerprint( $fingerprint ) {
		global $wpdb;
		if ( ! is_string( $fingerprint ) || ! preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			return false;
		}
		$table = self::table_name();
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'cancelled', available_at = %s, updated_at = %s, last_error = %s
				WHERE sms_destination_fingerprint = %s AND status IN ('queued','failed','processing')",
				'9999-12-31 23:59:59',
				current_time( 'mysql', true ),
				'SMS destination revoked; delivery stopped.',
				$fingerprint
			)
		);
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
