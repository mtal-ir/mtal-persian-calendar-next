<?php
/**
 * Durable, encrypted persistence for MTAL Account OTP challenges and minimal audit.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_OTP_Storage {
	const DB_VERSION = '1';
	const DB_VERSION_OPTION = 'mtal_account_otp_db_version';

	public static function challenges_table() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_account_otp_challenges';
	}

	public static function audit_table() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_account_otp_audit';
	}

	public static function flows_table() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_account_otp_flows';
	}

	public static function limits_table() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_account_otp_limits';
	}

	public static function maybe_upgrade() {
		if ( version_compare( (string) get_option( self::DB_VERSION_OPTION, '' ), self::DB_VERSION, '>=' ) ) {
			return;
		}
		self::create_tables();
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();
		$challenges = self::challenges_table();
		$audit      = self::audit_table();
		$flows      = self::flows_table();
		$limits     = self::limits_table();

		dbDelta( "CREATE TABLE {$challenges} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			challenge_id char(36) NOT NULL,
			operation_id char(36) NOT NULL,
			idempotency_hash char(64) NOT NULL,
			request_hash char(64) NOT NULL,
			purpose varchar(40) NOT NULL,
			flow_hash char(64) NOT NULL,
			code_hash char(64) NOT NULL,
			destinations_encrypted longtext NOT NULL,
			channels varchar(40) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			expiration_counted tinyint(1) unsigned NOT NULL DEFAULT 0,
			delivery_status varchar(20) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			max_attempts tinyint(3) unsigned NOT NULL DEFAULT 5,
			expires_at datetime NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			consumed_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY challenge_id (challenge_id),
			UNIQUE KEY operation_id (operation_id),
			UNIQUE KEY idempotency_hash (idempotency_hash),
			KEY flow_status (flow_hash,status),
			KEY expires_at (expires_at)
		) {$charset_collate};" );

		dbDelta( "CREATE TABLE {$audit} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id char(36) NOT NULL,
			operation_id char(36) NOT NULL,
			event_type varchar(48) NOT NULL,
			outcome varchar(24) NOT NULL,
			metadata_hash char(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY operation_id (operation_id),
			KEY event_type_created (event_type,created_at)
		) {$charset_collate};" );

		dbDelta( "CREATE TABLE {$flows} (
			flow_hash char(64) NOT NULL,
			consecutive_expirations tinyint(3) unsigned NOT NULL DEFAULT 0,
			last_issued_at datetime NULL DEFAULT NULL,
			cooldown_until datetime NULL DEFAULT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (flow_hash),
			KEY updated_at (updated_at)
		) {$charset_collate};" );

		dbDelta( "CREATE TABLE {$limits} (
			scope_hash char(64) NOT NULL,
			window_started_at datetime NOT NULL,
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			blocked_until datetime NULL DEFAULT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (scope_hash),
			KEY blocked_until (blocked_until)
		) {$charset_collate};" );

		$ready = self::table_exists( $challenges ) && self::table_exists( $audit )
			&& self::table_exists( $flows ) && self::table_exists( $limits );
		if ( $ready ) {
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		}
		return $ready;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $table === $found;
	}

	public static function tables_use_innodb() {
		global $wpdb;
		foreach ( array( self::challenges_table(), self::audit_table(), self::flows_table(), self::limits_table() ) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
				$table
			) );
			if ( 'InnoDB' !== $engine ) {
				return false;
			}
		}
		return true;
	}

	public static function encrypt_snapshot( $value ) {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'random_bytes' ) ) {
			return new WP_Error( 'mtal_otp_encryption_unavailable', 'رمزگذاری مقصدهای OTP در این سرور در دسترس نیست.' );
		}
		try {
			$iv = random_bytes( 12 );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'mtal_otp_encryption_failed', 'ساخت داده تصادفی برای رمزگذاری مقصد OTP انجام نشد.' );
		}
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-account-otp-destinations-v1', true );
		$tag = '';
		$ciphertext = openssl_encrypt( wp_json_encode( $value ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ciphertext || 16 !== strlen( $tag ) ) {
			return new WP_Error( 'mtal_otp_encryption_failed', 'رمزگذاری مقصد OTP انجام نشد.' );
		}
		return 'gcm:v1:' . base64_encode( $iv . $tag . $ciphertext );
	}

	public static function decrypt_snapshot( $encrypted ) {
		if ( 0 !== strpos( (string) $encrypted, 'gcm:v1:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'mtal_otp_snapshot_unreadable', 'ساختار مقصد رمزگذاری‌شده OTP معتبر نیست.' );
		}
		$raw = base64_decode( substr( (string) $encrypted, 7 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return new WP_Error( 'mtal_otp_snapshot_corrupt', 'مقصد رمزگذاری‌شده OTP ناقص است.' );
		}
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-account-otp-destinations-v1', true );
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), '' );
		if ( false === $plain ) {
			return new WP_Error( 'mtal_otp_snapshot_decryption_failed', 'رمزگشایی مقصد OTP ناموفق بود.' );
		}
		$value = json_decode( $plain, true );
		return is_array( $value ) ? $value : new WP_Error( 'mtal_otp_snapshot_corrupt', 'مقصد رمزگشایی‌شده OTP معتبر نیست.' );
	}

	public static function get_challenge( $challenge_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::challenges_table() . ' WHERE challenge_id = %s LIMIT 1',
			(string) $challenge_id
		) );
		return ! empty( $wpdb->last_error ) ? new WP_Error( 'mtal_otp_challenge_read_failed', 'خواندن درخواست OTP انجام نشد.' ) : $row;
	}

	public static function get_by_idempotency_hash( $hash ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::challenges_table() . ' WHERE idempotency_hash = %s LIMIT 1',
			(string) $hash
		) );
		return ! empty( $wpdb->last_error ) ? new WP_Error( 'mtal_otp_idempotency_read_failed', 'بررسی شناسه تکرار درخواست OTP انجام نشد.' ) : $row;
	}

	public static function get_latest_for_flow( $flow_hash ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::challenges_table() . ' WHERE flow_hash = %s ORDER BY id DESC LIMIT 1',
			(string) $flow_hash
		) );
		return ! empty( $wpdb->last_error ) ? new WP_Error( 'mtal_otp_latest_read_failed', 'بررسی آخرین درخواست OTP انجام نشد.' ) : $row;
	}

	public static function insert_challenge( $data ) {
		global $wpdb;
		if ( class_exists( 'MTAL_Account_OTP_Failure_Harness' ) ) {
			MTAL_Account_OTP_Failure_Harness::capture_challenge_attempt( $data );
			if ( MTAL_Account_OTP_Failure_Harness::consume_failpoint( 'insert_challenge' ) ) {
				return false;
			}
		}
		$result = $wpdb->insert( self::challenges_table(), $data );
		return 1 === (int) $result;
	}

	public static function update_challenge( $challenge_id, $data ) {
		global $wpdb;
		$result = $wpdb->update( self::challenges_table(), $data, array( 'challenge_id' => (string) $challenge_id ) );
		return false !== $result;
	}

	public static function record_audit( $operation_id, $event_type, $outcome, $metadata = array() ) {
		global $wpdb;
		if ( class_exists( 'MTAL_Account_OTP_Failure_Harness' ) && MTAL_Account_OTP_Failure_Harness::consume_failpoint( 'record_audit' ) ) {
			return false;
		}
		$encoded = wp_json_encode( is_array( $metadata ) ? $metadata : array() );
		$metadata_hash = hash_hmac( 'sha256', is_string( $encoded ) ? $encoded : '', wp_salt( 'auth' ) );
		return 1 === (int) $wpdb->insert(
			self::audit_table(),
			array(
				'event_id' => wp_generate_uuid4(),
				'operation_id' => (string) $operation_id,
				'event_type' => sanitize_key( $event_type ),
				'outcome' => sanitize_key( $outcome ),
				'metadata_hash' => $metadata_hash,
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	public static function get_flow_state( $flow_hash ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::flows_table() . ' WHERE flow_hash = %s LIMIT 1',
			(string) $flow_hash
		) );
		return ! empty( $wpdb->last_error ) ? new WP_Error( 'mtal_otp_flow_read_failed', 'خواندن وضعیت جریان OTP انجام نشد.' ) : $row;
	}

	public static function save_flow_state( $flow_hash, $expired_count, $last_issued_at, $cooldown_until ) {
		global $wpdb;
		if ( class_exists( 'MTAL_Account_OTP_Failure_Harness' ) && MTAL_Account_OTP_Failure_Harness::consume_failpoint( 'save_flow_state' ) ) {
			return false;
		}
		$sql = $wpdb->prepare(
			'INSERT INTO ' . self::flows_table() . ' (flow_hash,consecutive_expirations,last_issued_at,cooldown_until,updated_at)
			VALUES (%s,%d,%s,NULLIF(%s,\'\'),%s)
			ON DUPLICATE KEY UPDATE consecutive_expirations = VALUES(consecutive_expirations),
			last_issued_at = VALUES(last_issued_at), cooldown_until = VALUES(cooldown_until), updated_at = VALUES(updated_at)',
			(string) $flow_hash, absint( $expired_count ), $last_issued_at, null === $cooldown_until ? '' : $cooldown_until, current_time( 'mysql', true )
		);
		return false !== $wpdb->query( $sql );
	}

	/**
	 * Fixed-window abuse control. Only keyed hashes are stored; raw identifiers/IPs never enter this table.
	 */
	public static function consume_rate_limit( $scope_hash, $limit, $window_seconds, $block_seconds ) {
		global $wpdb;
		$lock = 'mtal_otp_rate_' . substr( (string) $scope_hash, 0, 32 );
		$acquired = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) );
		if ( ! $acquired ) {
			return new WP_Error( 'mtal_otp_rate_lock_unavailable', 'کنترل امنیتی درخواست در دسترس نیست؛ کمی بعد دوباره تلاش کنید.' );
		}
		try {
			$table = self::limits_table();
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE scope_hash = %s LIMIT 1", (string) $scope_hash ) );
			if ( ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_otp_rate_read_failed', 'خواندن وضعیت کنترل سوءاستفاده انجام نشد.' );
			}
			$now_ts = time();
			$now = gmdate( 'Y-m-d H:i:s', $now_ts );
			if ( $row && ! empty( $row->blocked_until ) && strtotime( $row->blocked_until . ' UTC' ) > $now_ts ) {
				return new WP_Error( 'mtal_otp_rate_limited', 'درخواست‌های زیادی ثبت شده است؛ کمی بعد دوباره تلاش کنید.' );
			}
			$window_start = $row ? strtotime( $row->window_started_at . ' UTC' ) : 0;
			$count = ( $row && $window_start > $now_ts - absint( $window_seconds ) ) ? absint( $row->attempts ) + 1 : 1;
			$started = ( $count === 1 ) ? $now : $row->window_started_at;
			$blocked = $count >= absint( $limit ) ? gmdate( 'Y-m-d H:i:s', $now_ts + absint( $block_seconds ) ) : null;
			$sql = $wpdb->prepare(
				'INSERT INTO ' . $table . ' (scope_hash,window_started_at,attempts,blocked_until,updated_at)
				VALUES (%s,%s,%d,NULLIF(%s,\'\'),%s)
				ON DUPLICATE KEY UPDATE window_started_at = VALUES(window_started_at),
				attempts = VALUES(attempts), blocked_until = VALUES(blocked_until), updated_at = VALUES(updated_at)',
				(string) $scope_hash, $started, $count, $blocked, $now
			);
			if ( false === $wpdb->query( $sql ) ) {
				return new WP_Error( 'mtal_otp_rate_storage_failed', 'ثبت کنترل امنیتی درخواست انجام نشد.' );
			}
			if ( $count >= absint( $limit ) ) {
				return new WP_Error( 'mtal_otp_rate_limited', 'درخواست‌های زیادی ثبت شده است؛ کمی بعد دوباره تلاش کنید.' );
			}
			return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
