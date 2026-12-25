<?php
/**
 * Shared transaction, lock and idempotency primitives for customer identity.
 *
 * This class deliberately stores operation metadata only; request payloads,
 * phone numbers, passwords and OTP values must never be persisted here.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Identity_Operations {

	const TABLE_SUFFIX = 'mtal_customer_identity_operations';
	const LOCK_TIMEOUT = 10;

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			operation_id char(36) NOT NULL,
			operation_type varchar(64) NOT NULL,
			related_operation_id char(36) NULL DEFAULT NULL,
			status varchar(24) NOT NULL DEFAULT 'started',
			request_hash char(64) NOT NULL,
			actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			result_json longtext NULL,
			error_code varchar(100) NOT NULL DEFAULT '',
			attempts smallint(5) unsigned NOT NULL DEFAULT 1,
			started_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			completed_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY operation_id (operation_id),
			KEY operation_type_status (operation_type, status),
			KEY related_operation_id (related_operation_id),
			KEY customer_id (customer_id),
			KEY wp_user_id (wp_user_id),
			KEY updated_at (updated_at)
		) {$charset_collate};";
		dbDelta( $sql );
		return self::table_exists( $table );
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $table === $found;
	}

	/**
	 * Acquire an optional operation lock first, then identity locks in fixed order: phone, customer, WP user.
	 *
	 * @param array $resources Associative values: phone, customer_id, wp_user_id.
	 * @return array|WP_Error Lock names to pass to release_locks().
	 */
	public static function acquire_locks( $resources, $timeout = self::LOCK_TIMEOUT ) {
		global $wpdb;
		$resources = is_array( $resources ) ? $resources : array();
		$wp_user_ids = array();
		if ( isset( $resources['wp_user_id'] ) ) {
			$wp_user_ids[] = absint( $resources['wp_user_id'] );
		}
		if ( isset( $resources['wp_user_ids'] ) && is_array( $resources['wp_user_ids'] ) ) {
			$wp_user_ids = array_merge( $wp_user_ids, array_map( 'absint', $resources['wp_user_ids'] ) );
		}
		$wp_user_ids = array_values( array_unique( array_filter( $wp_user_ids ) ) );
		sort( $wp_user_ids, SORT_NUMERIC );
		$ordered = array(
			'phone'       => isset( $resources['phone'] ) ? trim( (string) $resources['phone'] ) : '',
			'customer_id' => isset( $resources['customer_id'] ) ? absint( $resources['customer_id'] ) : 0,
		);
		$locks = array();
		if ( ! empty( $resources['operation_id'] ) ) {
			$operation_id = strtolower( trim( (string) $resources['operation_id'] ) );
			if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $operation_id ) ) {
				self::release_locks( $locks );
				return new WP_Error( 'mtal_identity_operation_lock_invalid', 'شناسه قفل عملیات معتبر نیست.' );
			}
			$name = 'mtal_id_' . substr( hash( 'sha256', 'operation_id:' . $operation_id ), 0, 40 );
			$acquired = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, absint( $timeout ) ) )
			);
			if ( 1 !== $acquired ) {
				self::release_locks( $locks );
				return new WP_Error( 'mtal_identity_lock_unavailable', 'این عملیات در حال بررسی یا اجراست؛ کمی بعد دوباره تلاش کنید.' );
			}
			$locks[] = $name;
		}
		foreach ( $ordered as $type => $value ) {
			if ( '' === (string) $value || 0 === $value ) {
				continue;
			}
			$name = 'mtal_id_' . substr( hash( 'sha256', $type . ':' . (string) $value ), 0, 40 );
			$acquired = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, absint( $timeout ) ) )
			);
			if ( 1 !== $acquired ) {
				self::release_locks( $locks );
				return new WP_Error( 'mtal_identity_lock_unavailable', 'عملیات هویت دیگری در حال اجراست؛ کمی بعد دوباره تلاش کنید.' );
			}
			$locks[] = $name;
		}
		foreach ( $wp_user_ids as $user_id ) {
			$name = 'mtal_id_' . substr( hash( 'sha256', 'wp_user_id:' . (string) $user_id ), 0, 40 );
			$acquired = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, absint( $timeout ) ) )
			);
			if ( 1 !== $acquired ) {
				self::release_locks( $locks );
				return new WP_Error( 'mtal_identity_lock_unavailable', 'عملیات هویت دیگری در حال اجراست؛ کمی بعد دوباره تلاش کنید.' );
			}
			$locks[] = $name;
		}
		return $locks;
	}

	/**
	 * Release locks in reverse acquisition order, including after failed work.
	 */
	public static function release_locks( $locks ) {
		global $wpdb;
		foreach ( array_reverse( (array) $locks ) as $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', (string) $name ) );
		}
	}

	public static function begin_transaction( $required_tables = array() ) {
		global $wpdb;
		foreach ( (array) $required_tables as $table_name ) {
			$table_name = (string) $table_name;
			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
					$table_name
				)
			);
			if ( 'InnoDB' !== $engine ) {
				return new WP_Error( 'mtal_identity_transaction_engine_unsupported', 'یکی از جدول‌های لازم برای تراکنش InnoDB نیست یا موتور آن قابل تأیید نیست؛ عملیات برای جلوگیری از ثبت ناقص متوقف شد.' );
			}
		}
		return false === $wpdb->query( 'START TRANSACTION' )
			? new WP_Error( 'mtal_identity_transaction_start_failed', 'شروع تراکنش هویت انجام نشد.' )
			: true;
	}

	public static function commit_transaction() {
		global $wpdb;
		return false === $wpdb->query( 'COMMIT' )
			? new WP_Error( 'mtal_identity_transaction_commit_uncertain', 'نتیجه Commit تراکنش قطعی نیست و باید وضعیت عملیات بررسی شود.' )
			: true;
	}

	public static function rollback_transaction() {
		global $wpdb;
		return false !== $wpdb->query( 'ROLLBACK' );
	}

	public static function new_operation_id() {
		return wp_generate_uuid4();
	}

	/**
	 * Hash a canonical request without storing its potentially sensitive values.
	 */
	public static function create_request_hash( $operation_type, $canonical_request ) {
		$payload = wp_json_encode(
			array(
				'type' => sanitize_key( $operation_type ),
				'request' => $canonical_request,
			)
		);
		if ( ! is_string( $payload ) ) {
			return new WP_Error( 'mtal_identity_request_hash_failed', 'ساخت اثرانگشت درخواست عملیات انجام نشد.' );
		}
		return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/**
	 * Create an operation or return its existing state for a safe retry.
	 *
	 * @return array|WP_Error { created: bool, operation: object }
	 */
	public static function begin_operation( $operation_id, $operation_type, $request_hash, $actor_user_id = 0, $customer_id = 0, $wp_user_id = 0, $related_operation_id = '' ) {
		global $wpdb;
		$table = self::table_name();
		$operation_id = strtolower( trim( (string) $operation_id ) );
		$operation_type = sanitize_key( $operation_type );
		$request_hash = strtolower( trim( (string) $request_hash ) );
		$related_operation_id = strtolower( trim( (string) $related_operation_id ) );
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $operation_id )
			|| '' === $operation_type || ! preg_match( '/^[a-f0-9]{64}$/', $request_hash )
			|| ( '' !== $related_operation_id && ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $related_operation_id ) ) ) {
			return new WP_Error( 'mtal_identity_operation_invalid', 'شناسه یا مشخصات عملیات معتبر نیست.' );
		}
		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$table,
			array(
				'operation_id' => $operation_id,
				'operation_type' => $operation_type,
				'related_operation_id' => '' !== $related_operation_id ? $related_operation_id : null,
				'status' => 'started',
				'request_hash' => $request_hash,
				'actor_user_id' => absint( $actor_user_id ),
				'customer_id' => absint( $customer_id ),
				'wp_user_id' => absint( $wp_user_id ),
				'started_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);
		if ( false !== $inserted ) {
			$operation = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $wpdb->insert_id ) );
			return $operation ? array( 'created' => true, 'operation' => $operation ) : new WP_Error( 'mtal_identity_operation_readback_failed', 'ثبت عملیات انجام شد اما بازیابی آن ناموفق بود؛ بررسی لازم است.' );
		}
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE operation_id = %s LIMIT 1", $operation_id ) );
		if ( ! $existing ) {
			return new WP_Error( 'mtal_identity_operation_insert_failed', 'ثبت شناسه عملیات انجام نشد.' );
		}
		if ( $existing->operation_type !== $operation_type || ! hash_equals( (string) $existing->request_hash, $request_hash )
			|| strtolower( (string) $existing->related_operation_id ) !== $related_operation_id ) {
			return new WP_Error( 'mtal_identity_operation_reuse_conflict', 'شناسه عملیات قبلاً برای درخواست متفاوتی استفاده شده است.' );
		}
		return array( 'created' => false, 'operation' => $existing );
	}

	/** Persist a non-terminal checkpoint for manager identity resolution. */
	public static function update_identity_resolution_progress( $operation_id, $stage, $customer_id = 0, $wp_user_id = 0 ) {
		global $wpdb;
		$allowed_stages = array( 'customer_identified', 'wp_account_created', 'wp_account_verified', 'wp_account_marked', 'phone_meta_synced', 'registry_linked', 'mapping_synced' );
		$stage = sanitize_key( $stage );
		if ( ! in_array( $stage, $allowed_stages, true ) ) {
			return new WP_Error( 'mtal_identity_checkpoint_invalid', 'مرحله ثبت پیشرفت عملیات معتبر نیست.' );
		}
		$operation_id = strtolower( trim( (string) $operation_id ) );
		$result = array( 'stage' => $stage );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE " . self::table_name() . " SET customer_id = IF(%d > 0, %d, customer_id), wp_user_id = IF(%d > 0, %d, wp_user_id), result_json = %s, updated_at = %s WHERE operation_id = %s AND operation_type = 'manager_customer_resolution' AND status IN ('started', 'recovery_required')",
				absint( $customer_id ), absint( $customer_id ), absint( $wp_user_id ), absint( $wp_user_id ), wp_json_encode( $result ), current_time( 'mysql', true ), $operation_id
			)
		);
		if ( false === $updated ) {
			return new WP_Error( 'mtal_identity_checkpoint_write_failed', 'ثبت مرحله پیشرفت عملیات در Journal انجام نشد.' );
		}
		if ( 1 !== (int) $updated ) {
			$operation = self::get_operation( $operation_id );
			if ( is_wp_error( $operation ) || ! $operation || 'manager_customer_resolution' !== $operation->operation_type || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
				return new WP_Error( 'mtal_identity_checkpoint_state_conflict', 'وضعیت عملیات اجازه ثبت مرحله جدید را نمی‌دهد.' );
			}
			$matches = ( absint( $customer_id ) === 0 || absint( $operation->customer_id ) === absint( $customer_id ) ) && ( absint( $wp_user_id ) === 0 || absint( $operation->wp_user_id ) === absint( $wp_user_id ) );
			if ( ! $matches ) {
				return new WP_Error( 'mtal_identity_checkpoint_readback_conflict', 'شناسه‌های ثبت‌شده در Journal با مرحله جاری تطبیق ندارند.' );
			}
		}
		return true;
	}

	/** List stale manager identity resolutions for administrator reconciliation. */
	public static function get_stale_identity_resolution_operations( $minimum_age_seconds = 300, $limit = 50 ) {
		global $wpdb;
		$minimum_age_seconds = max( 300, absint( $minimum_age_seconds ) );
		$limit = min( 100, max( 1, absint( $limit ) ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $minimum_age_seconds );
		$sql = $wpdb->prepare(
			"SELECT operation_id, operation_type, status, actor_user_id, customer_id, wp_user_id, error_code, attempts, started_at, updated_at, result_json FROM " . self::table_name() . " WHERE operation_type = 'manager_customer_resolution' AND status IN ('started', 'recovery_required') AND updated_at <= %s ORDER BY updated_at ASC, id ASC LIMIT %d",
			$cutoff,
			$limit
		);
		$rows = $wpdb->get_results( $sql );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_identity_resolution_list_failed', 'خواندن عملیات نیمه‌تمام حل هویت ناموفق بود.' );
		}
		return $rows;
	}

	/** Retrieve one operation journal row by its UUID. */
	public static function get_operation( $operation_id ) {
		global $wpdb;
		$operation_id = strtolower( trim( (string) $operation_id ) );
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $operation_id ) ) {
			return new WP_Error( 'mtal_identity_operation_invalid', 'شناسه عملیات معتبر نیست.' );
		}
		$operation = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE operation_id = %s LIMIT 1', $operation_id ) );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_identity_operation_read_failed', 'خواندن وضعیت عملیات از Journal ناموفق بود.' );
		}
		return $operation;
	}

	/** List stale record-creation operations for administrator reconciliation. */
	public static function get_stale_record_operations( $minimum_age_seconds = 300, $limit = 50 ) {
		global $wpdb;
		$minimum_age_seconds = max( 300, absint( $minimum_age_seconds ) );
		$limit = min( 100, max( 1, absint( $limit ) ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $minimum_age_seconds );
		$sql = $wpdb->prepare(
			"SELECT operation_id, operation_type, related_operation_id, status, actor_user_id, customer_id, wp_user_id, error_code, attempts, started_at, updated_at
			FROM " . self::table_name() . "
			WHERE operation_type IN ('manual_booking_create', 'historical_record_create')
			AND status IN ('started', 'recovery_required') AND updated_at <= %s
			ORDER BY updated_at ASC, id ASC LIMIT %d",
			$cutoff,
			$limit
		);
		$rows = $wpdb->get_results( $sql );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_identity_operation_list_failed', 'خواندن عملیات نیمه‌تمام ناموفق بود.' );
		}
		return $rows;
	}

	/** List stale account-mapping and WordPress deletion operations for administrator reconciliation. */
	public static function get_stale_account_operations( $minimum_age_seconds = 300, $limit = 50 ) {
		global $wpdb;
		$minimum_age_seconds = max( 300, absint( $minimum_age_seconds ) );
		$limit = min( 100, max( 1, absint( $limit ) ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $minimum_age_seconds );
		$sql = $wpdb->prepare(
			"SELECT operation_id, operation_type, status, actor_user_id, customer_id, wp_user_id, result_json, error_code, attempts, started_at, updated_at
			FROM " . self::table_name() . "
			WHERE operation_type IN ('link_account', 'unlink_account', 'replace_account', 'wordpress_account_delete', 'legacy_mapping_reconciliation')
			AND status IN ('started', 'recovery_required') AND updated_at <= %s
			ORDER BY updated_at ASC, id ASC LIMIT %d",
			$cutoff,
			$limit
		);
		$rows = $wpdb->get_results( $sql );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_identity_account_operation_list_failed', 'خواندن عملیات نیمه‌تمام نگاشت حساب ناموفق بود.' );
		}
		return $rows;
	}

	/**
	 * Count a bounded retry for an operation that is not already terminal.
	 * The default policy permits at most three recorded attempts.
	 */
	public static function increment_retry_attempt( $operation_id, $maximum_attempts = 3 ) {
		global $wpdb;
		$maximum_attempts = min( 3, max( 1, absint( $maximum_attempts ) ) );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE " . self::table_name() . "
				SET attempts = attempts + 1, updated_at = %s
				WHERE operation_id = %s
				AND status IN ('started', 'recovery_required')
				AND attempts < %d",
				current_time( 'mysql', true ),
				 sanitize_text_field( (string) $operation_id ),
				$maximum_attempts
			)
		);
		if ( false === $updated ) {
			return new WP_Error( 'mtal_identity_retry_update_failed', 'ثبت تلاش مجدد عملیات انجام نشد.' );
		}
		return 1 === (int) $updated;
	}

	/**
	 * Update a known operation state. Only allow-listed identifiers/statuses are persisted.
	 */
	public static function update_operation( $operation_id, $status, $result = array(), $error_code = '' ) {
		global $wpdb;
		$allowed = array( 'started', 'succeeded', 'failed', 'recovery_required' );
		$status = sanitize_key( $status );
		if ( ! in_array( $status, $allowed, true ) ) {
			return new WP_Error( 'mtal_identity_operation_status_invalid', 'وضعیت عملیات معتبر نیست.' );
		}
		$result = is_array( $result ) ? $result : array();
		$allowed_result_keys = array( 'customer_id', 'wp_user_id', 'mapping_id', 'old_wp_user_id', 'new_wp_user_id', 'booking_id', 'history_id', 'status', 'outcome', 'recovery_code', 'proof_timestamp_hash' );
		$safe_result = array();
		foreach ( $result as $key => $value ) {
			$key = sanitize_key( $key );
			if ( ! in_array( $key, $allowed_result_keys, true ) || ( ! is_scalar( $value ) && null !== $value ) ) {
				continue;
			}
			if ( in_array( $key, array( 'customer_id', 'wp_user_id', 'mapping_id', 'old_wp_user_id', 'new_wp_user_id' ), true ) ) {
				$safe_result[ $key ] = absint( $value );
			} else {
				$safe_result[ $key ] = substr( sanitize_key( (string) $value ), 0, 64 );
			}
		}
		$result_json = wp_json_encode( $safe_result );
		if ( ! is_string( $result_json ) ) {
			return new WP_Error( 'mtal_identity_operation_result_invalid', 'نتیجه عملیات قابل ثبت نیست.' );
		}
		$now = current_time( 'mysql', true );
		$data = array(
			'status' => $status,
			'result_json' => $result_json,
			'error_code' => sanitize_key( $error_code ),
			'updated_at' => $now,
		);
		if ( in_array( $status, array( 'succeeded', 'failed' ), true ) ) {
			$data['completed_at'] = $now;
		} else {
			$data['completed_at'] = null;
		}
		$updated = $wpdb->update(
			self::table_name(),
			$data,
			array( 'operation_id' => sanitize_text_field( (string) $operation_id ) )
		);
		if ( false === $updated ) {
			return new WP_Error( 'mtal_identity_operation_update_failed', 'به‌روزرسانی وضعیت عملیات انجام نشد.' );
		}
		if ( 0 === (int) $updated ) {
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM " . self::table_name() . " WHERE operation_id = %s LIMIT 1",
					sanitize_text_field( (string) $operation_id )
				)
			);
			if ( ! $exists ) {
				return new WP_Error( 'mtal_identity_operation_missing', 'شناسه عملیات برای به‌روزرسانی پیدا نشد.' );
			}
		}
		return true;
	}
}
