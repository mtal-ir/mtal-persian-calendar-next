<?php
/**
 * Canonical MTAL customer identity registry.
 *
 * A normalized mobile number is the shared lookup key across online bookings,
 * manager-entered bookings and historical records. A staff-entered number is
 * canonical MTAL data, but it does not assert OTP verification.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Registry {

	private static $pending_account_deletions = array();

	const DB_VERSION = '9';
	const DB_VERSION_OPTION = 'mtal_customer_registry_db_version';
	const LEGACY_ADMIN_EXEMPT_USER_OPTION = 'mtal_customer_legacy_admin_exempt_user_id';

	public static function init() {
		add_action( 'wp_ajax_mtal_customer_lookup', array( __CLASS__, 'ajax_lookup' ) );
		add_action( 'wp_login', array( __CLASS__, 'handle_user_login' ), 99, 2 );
		add_action( 'delete_user', array( __CLASS__, 'audit_user_deletion' ), 10, 3 );
		add_action( 'deleted_user', array( __CLASS__, 'handle_user_deleted' ), 10, 3 );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 1 );
		// Identity administration is registered centrally by MTAL_Customer_Identity_Admin.
		add_action( 'admin_post_mtal_customer_save_legacy_admin_exemption', array( __CLASS__, 'save_legacy_admin_exemption' ) );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_customers';
	}

	public static function accounts_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_customer_accounts';
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $table === $found;
	}

	/** Administrator-only entry point used by identity-resolution recovery. */
	public static function reconcile_active_account_mapping( $customer_id, $user_id, $actor, $operation_id ) {
		$actor = absint( $actor );
		$operation_id = strtolower( trim( (string) $operation_id ) );
		if ( ! current_user_can( 'manage_options' ) || ! $actor || $actor !== get_current_user_id() ) {
			return new WP_Error( 'mtal_customer_mapping_recovery_forbidden', 'فقط مدیرکل جاری مجاز به تطبیق نگاشت حساب است.' );
		}
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $operation_id ) ) {
			return new WP_Error( 'mtal_customer_mapping_recovery_operation_invalid', 'شناسه عملیات بازیابی معتبر نیست.' );
		}
		return self::ensure_active_account_mapping( $customer_id, $user_id, $actor, 'manager_identity_recovery:' . $operation_id );
	}

	/**
	 * Create or verify the active account mapping while retaining the legacy
	 * customer.wp_user_id mirror for callers that still consume that property.
	 *
	 * @return bool|WP_Error
	 */
	private static function ensure_active_account_mapping( $customer_id, $user_id, $actor = 0, $reason = 'identity_verified' ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$user_id = absint( $user_id );
		if ( ! $customer_id || ! $user_id || ! self::table_exists( self::accounts_table_name() ) ) {
			return new WP_Error( 'mtal_customer_mapping_unavailable', 'جدول یا شناسه‌های نگاشت حساب مشتری در دسترس نیست.' );
		}

		$customer = self::get_customer( $customer_id );
		if ( ! $customer ) {
			return new WP_Error( 'mtal_customer_mapping_customer_missing', 'پرونده مشتری برای اتصال حساب پیدا نشد.' );
		}
		if ( ! empty( $customer->wp_user_id ) && absint( $customer->wp_user_id ) !== $user_id ) {
			return new WP_Error( 'mtal_customer_mapping_mirror_conflict', 'پرونده مشتری در حال حاضر به حساب دیگری اشاره می‌کند.' );
		}

		$accounts_table = self::accounts_table_name();
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$accounts_table} WHERE wp_user_id = %d LIMIT 1", $user_id ) );
		if ( $existing ) {
			if ( 'active' !== $existing->status || absint( $existing->customer_id ) !== $customer_id
				|| absint( $existing->active_customer_id ) !== $customer_id
				|| absint( $existing->active_wp_user_id ) !== $user_id ) {
				return new WP_Error( 'mtal_customer_mapping_history_conflict', 'این حساب دارای نگاشت تاریخی یا متعلق به پرونده دیگری است؛ فعال‌سازی خودکار مجاز نیست.' );
			}
		} else {
			$active_customer = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM {$accounts_table} WHERE active_customer_id = %d LIMIT 1",
				$customer_id
			) );
			if ( $active_customer && absint( $active_customer->active_wp_user_id ) !== $user_id ) {
				return new WP_Error( 'mtal_customer_mapping_account_conflict', 'این پرونده مشتری از قبل حساب فعال دیگری دارد.' );
			}

			$now = current_time( 'mysql', true );
			$inserted = $wpdb->insert(
				$accounts_table,
				array(
					'customer_id' => $customer_id,
					'wp_user_id' => $user_id,
					'status' => 'active',
					'active_customer_id' => $customer_id,
					'active_wp_user_id' => $user_id,
					'linked_at' => $now,
					'unlinked_at' => null,
					'linked_by' => absint( $actor ),
					'unlinked_by' => 0,
					'reason' => sanitize_text_field( (string) $reason ),
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				$retry = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$accounts_table} WHERE wp_user_id = %d LIMIT 1", $user_id ) );
				if ( ! $retry || 'active' !== $retry->status || absint( $retry->customer_id ) !== $customer_id
					|| absint( $retry->active_customer_id ) !== $customer_id || absint( $retry->active_wp_user_id ) !== $user_id ) {
					return new WP_Error( 'mtal_customer_mapping_insert_failed', 'ثبت نگاشت فعال حساب انجام نشد؛ اتصال قبلی حفظ شده و نیازمند تلاش مجدد است.' );
				}
			}
		}

		$updated = $wpdb->update(
			self::table_name(),
			array( 'wp_user_id' => $user_id, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $customer_id, 'wp_user_id' => null ),
			array( '%d', '%s' ),
			array( '%d', null )
		);
		if ( false === $updated ) {
			return new WP_Error( 'mtal_customer_mapping_mirror_failed', 'نگاشت فعال ثبت شد اما همگام‌سازی فیلد سازگاری کامل نشد؛ تلاش مجدد لازم است.' );
		}
		$latest = self::get_customer( $customer_id );
		if ( ! $latest || absint( $latest->wp_user_id ) !== $user_id ) {
			return new WP_Error( 'mtal_customer_mapping_mirror_incomplete', 'نگاشت فعال ثبت شد اما فیلد سازگاری حساب تأیید نشد.' );
		}
		return true;
	}

	public static function maybe_upgrade() {
		$stored_version = (string) get_option( self::DB_VERSION_OPTION, '' );
		if ( version_compare( $stored_version, self::DB_VERSION, '>=' ) ) {
			return;
		}

		/*
		 * Version 7 already has all registry tables and needs the established
		 * phone-nullability repair plus the new indexed audit lookup.
		 */
		if ( '7' === $stored_version ) {
			$migration = self::migrate_phone_column_to_nullable();
			if ( is_wp_error( $migration ) ) {
				self::log_schema_migration_error( $migration );
				return;
			}
			$audit_index = self::ensure_audit_target_user_index();
			if ( is_wp_error( $audit_index ) ) {
				self::log_schema_migration_error( $audit_index );
				return;
			}
			if ( ! self::store_db_version() ) {
				self::log_schema_migration_error( new WP_Error( 'mtal_registry_db_version_write_failed' ) );
			}
			return;
		}

		// Older or uninitialized installs retain the established table-creation path.
		self::create_table();
	}

	/**
	 * Persist the schema version only after the required schema has been verified.
	 */
	private static function store_db_version() {
		$current_version = (string) get_option( self::DB_VERSION_OPTION, '' );
		if ( '' !== $current_version && version_compare( $current_version, self::DB_VERSION, '>' ) ) {
			return true;
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		return version_compare( (string) get_option( self::DB_VERSION_OPTION, '' ), self::DB_VERSION, '>=' );
	}

	/**
	 * Record a non-sensitive migration failure for diagnostics.
	 */
	private static function log_schema_migration_error( $error ) {
		$code = is_wp_error( $error ) ? $error->get_error_code() : 'unknown';
		error_log( '[MTAL] Customer Registry schema migration did not complete (' . sanitize_key( $code ) . ').' );
	}

	/**
	 * Ensure the Audit target-user lookup has a verified non-unique index.
	 *
	 * @return true|WP_Error
	 */
	private static function ensure_audit_target_user_index() {
		global $wpdb;
		$table = self::audit_table_name();
		if ( ! self::table_exists( $table ) ) {
			return new WP_Error( 'mtal_registry_audit_table_missing' );
		}

		$quoted_table = str_replace( '`', '``', $table );
		$indexes = $wpdb->get_results(
			$wpdb->prepare( "SHOW INDEX FROM `{$quoted_table}` WHERE Key_name = %s", 'target_user_id' ),
			ARRAY_A
		);
		if ( ! is_array( $indexes ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_registry_audit_index_lookup_failed' );
		}
		if ( ! empty( $indexes ) ) {
			$index = $indexes[0];
			return 1 === count( $indexes )
				&& isset( $index['Column_name'], $index['Seq_in_index'], $index['Non_unique'] )
				&& 'target_user_id' === (string) $index['Column_name']
				&& 1 === (int) $index['Seq_in_index']
				&& 1 === (int) $index['Non_unique']
				? true
				: new WP_Error( 'mtal_registry_audit_index_definition_conflict' );
		}

		$lock_name = 'mtal_registry_audit_index_' . substr( md5( $table ), 0, 20 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'mtal_registry_audit_index_lock_unavailable' );
		}
		try {
			$indexes = $wpdb->get_results(
				$wpdb->prepare( "SHOW INDEX FROM `{$quoted_table}` WHERE Key_name = %s", 'target_user_id' ),
				ARRAY_A
			);
			if ( ! is_array( $indexes ) || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_registry_audit_index_recheck_failed' );
			}
			if ( empty( $indexes ) ) {
				$altered = $wpdb->query( "ALTER TABLE `{$quoted_table}` ADD KEY `target_user_id` (`target_user_id`)" );
				if ( false === $altered ) {
					return new WP_Error( 'mtal_registry_audit_index_create_failed' );
				}
			}
			$verified = $wpdb->get_results(
				$wpdb->prepare( "SHOW INDEX FROM `{$quoted_table}` WHERE Key_name = %s", 'target_user_id' ),
				ARRAY_A
			);
			if ( ! is_array( $verified ) || 1 !== count( $verified ) || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_registry_audit_index_verification_failed' );
			}
			$index = $verified[0];
			if ( ! isset( $index['Column_name'], $index['Seq_in_index'], $index['Non_unique'] )
				|| 'target_user_id' !== (string) $index['Column_name']
				|| 1 !== (int) $index['Seq_in_index'] || 1 !== (int) $index['Non_unique'] ) {
				return new WP_Error( 'mtal_registry_audit_index_definition_conflict' );
			}
			return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Read the MTAL-owned phone column definition from database metadata.
	 *
	 * @return array|WP_Error
	 */
	private static function get_phone_column_schema() {
		global $wpdb;
		$table = self::table_name();
		if ( ! self::table_exists( $table ) ) {
			return new WP_Error( 'mtal_registry_phone_table_missing' );
		}

		$quoted_table = str_replace( '`', '``', $table );
		$column = $wpdb->get_row(
			$wpdb->prepare( "SHOW COLUMNS FROM `{$quoted_table}` LIKE %s", 'phone' ),
			ARRAY_A
		);
		if ( ! is_array( $column ) || ! isset( $column['Type'], $column['Null'] ) ) {
			return new WP_Error( 'mtal_registry_phone_column_metadata_unavailable' );
		}

		$type = strtolower( trim( (string) $column['Type'] ) );
		if ( preg_match( '/^([a-z]+)(?:\\(([0-9]+)\\))?$/', $type, $type_parts ) ) {
			$data_type = $type_parts[1];
			$column_length = isset( $type_parts[2] ) ? (int) $type_parts[2] : 0;
		} else {
			$data_type = $type;
			$column_length = 0;
		}

		return array(
			'data_type' => $data_type,
			'character_maximum_length' => $column_length,
			'is_nullable' => $column['Null'],
			'column_default' => array_key_exists( 'Default', $column ) ? $column['Default'] : null,
		);
	}

	/**
	 * Confirm that the existing single-column unique phone index is preserved.
	 */
	private static function phone_unique_index_is_valid() {
		global $wpdb;
		$table = self::table_name();
		$quoted_table = str_replace( '`', '``', $table );
		$indexes = $wpdb->get_results(
			$wpdb->prepare( "SHOW INDEX FROM `{$quoted_table}` WHERE Key_name = %s", 'phone' ),
			ARRAY_A
		);
		if ( ! is_array( $indexes ) || 1 !== count( $indexes ) ) {
			return false;
		}

		$index = $indexes[0];
		return isset( $index['Key_name'], $index['Column_name'], $index['Seq_in_index'], $index['Non_unique'] )
			&& 'phone' === (string) $index['Key_name']
			&& 'phone' === (string) $index['Column_name']
			&& 1 === (int) $index['Seq_in_index']
			&& null === $index['Sub_part']
			&& 0 === (int) $index['Non_unique'];
	}

	/**
	 * Apply and verify the version-8 phone nullability migration.
	 *
	 * This changes only wp_mtal_customers.phone. It does not rewrite rows,
	 * alter provider metadata, or touch WordPress/Nias user meta.
	 *
	 * @return true|WP_Error
	 */
	private static function migrate_phone_column_to_nullable() {
		global $wpdb;
		$table = self::table_name();
		$lock_name = 'mtal_registry_schema_' . substr( md5( $table ), 0, 24 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'mtal_registry_schema_migration_lock_unavailable' );
		}

		try {
			$schema = self::get_phone_column_schema();
			if ( is_wp_error( $schema ) ) {
				return $schema;
			}
			if ( 'varchar' !== strtolower( (string) $schema['data_type'] )
				|| 20 !== (int) $schema['character_maximum_length'] ) {
				return new WP_Error( 'mtal_registry_phone_column_definition_unexpected' );
			}
			if ( ! self::phone_unique_index_is_valid() ) {
				return new WP_Error( 'mtal_registry_phone_unique_index_unexpected' );
			}

			$needs_alter = 'YES' !== strtoupper( (string) $schema['is_nullable'] )
				|| null !== $schema['column_default'];
			if ( $needs_alter ) {
				$quoted_table = str_replace( '`', '``', $table );
				$result = $wpdb->query( "ALTER TABLE `{$quoted_table}` MODIFY COLUMN `phone` varchar(20) NULL DEFAULT NULL" );
				if ( false === $result ) {
					return new WP_Error( 'mtal_registry_phone_column_alter_failed' );
				}
			}

			$verified = self::get_phone_column_schema();
			if ( is_wp_error( $verified ) ) {
				return $verified;
			}
			if ( 'varchar' !== strtolower( (string) $verified['data_type'] )
				|| 20 !== (int) $verified['character_maximum_length']
				|| 'YES' !== strtoupper( (string) $verified['is_nullable'] )
				|| null !== $verified['column_default']
				|| ! self::phone_unique_index_is_valid() ) {
				return new WP_Error( 'mtal_registry_phone_column_verification_failed' );
			}

			return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			phone varchar(20) NULL DEFAULT NULL,
			wp_user_id bigint(20) unsigned NULL DEFAULT NULL,
			created_operation_id char(36) NULL DEFAULT NULL,
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			phone_verified_at datetime NULL DEFAULT NULL,
			created_via varchar(40) NOT NULL DEFAULT 'manager',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY phone (phone),
			UNIQUE KEY wp_user_id (wp_user_id),
			UNIQUE KEY created_operation_id (created_operation_id),
			KEY created_via (created_via)
		) {$charset_collate};";
		dbDelta( $sql );
		$phone_schema_migration = self::migrate_phone_column_to_nullable();

		$audit_table = self::audit_table_name();
		$audit_sql = "CREATE TABLE {$audit_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type varchar(64) NOT NULL,
			actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			actor_role varchar(64) NOT NULL DEFAULT '',
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			target_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			outcome varchar(24) NOT NULL DEFAULT 'success',
			details_json longtext NULL,
			operation_id char(36) NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY actor_user_id (actor_user_id),
			KEY customer_id (customer_id),
			KEY target_user_id (target_user_id),
			KEY operation_id (operation_id),
			KEY created_at (created_at)
		) {$charset_collate};";
		dbDelta( $audit_sql );
		$audit_index_ready = self::ensure_audit_target_user_index();
		if ( is_wp_error( $audit_index_ready ) ) {
			self::log_schema_migration_error( $audit_index_ready );
			return;
		}

		$operations_table_ready = class_exists( 'MTAL_Customer_Identity_Operations' ) && MTAL_Customer_Identity_Operations::create_table();

		$accounts_table = self::accounts_table_name();
		$accounts_sql = "CREATE TABLE {$accounts_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) unsigned NOT NULL,
			wp_user_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			active_customer_id bigint(20) unsigned NULL DEFAULT NULL,
			active_wp_user_id bigint(20) unsigned NULL DEFAULT NULL,
			linked_at datetime NOT NULL,
			unlinked_at datetime NULL DEFAULT NULL,
			linked_by bigint(20) unsigned NOT NULL DEFAULT 0,
			unlinked_by bigint(20) unsigned NOT NULL DEFAULT 0,
			reason varchar(191) NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY wp_user_id (wp_user_id),
			UNIQUE KEY active_customer_id (active_customer_id),
			UNIQUE KEY active_wp_user_id (active_wp_user_id),
			KEY customer_id (customer_id),
			KEY status (status)
		) {$charset_collate};";
		dbDelta( $accounts_sql );

		if ( self::table_exists( $table ) && self::table_exists( $audit_table ) && self::table_exists( $accounts_table ) && $operations_table_ready ) {
			if ( is_wp_error( $phone_schema_migration ) ) {
				self::log_schema_migration_error( $phone_schema_migration );
				return;
			}
			if ( ! self::store_db_version() ) {
				self::log_schema_migration_error( new WP_Error( 'mtal_registry_db_version_write_failed' ) );
			}
		} elseif ( is_wp_error( $phone_schema_migration ) ) {
			self::log_schema_migration_error( $phone_schema_migration );
		}
	}

	/**
	 * Normalize Iranian mobile formats to 09xxxxxxxxx.
	 *
	 * @return string|WP_Error
	 */
	public static function normalize_phone( $raw ) {
		if ( ! is_scalar( $raw ) ) {
			return new WP_Error( 'mtal_customer_phone_invalid', 'شماره موبایل معتبر نیست.' );
		}
		$phone = strtr(
			trim( (string) $raw ),
			array(
				'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
				'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
			)
		);
		$phone = preg_replace( '/[^0-9]/', '', $phone );
		if ( 14 === strlen( $phone ) && 0 === strpos( $phone, '0098' ) ) {
			$phone = '0' . substr( $phone, 4 );
		} elseif ( 12 === strlen( $phone ) && 0 === strpos( $phone, '98' ) ) {
			$phone = '0' . substr( $phone, 2 );
		} elseif ( 10 === strlen( $phone ) && '9' === substr( $phone, 0, 1 ) ) {
			$phone = '0' . $phone;
		}
		if ( ! preg_match( '/^09[0-9]{9}$/', $phone ) ) {
			return new WP_Error( 'mtal_customer_phone_invalid', 'شماره موبایل باید یک شماره معتبر ایران باشد.' );
		}
		return $phone;
	}

	public static function get_by_phone( $raw_phone ) {
		global $wpdb;
		$phone = self::normalize_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE phone = %s LIMIT 1", $phone ) );
	}

	public static function get_customer( $customer_id ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		if ( ! $customer_id ) {
			return false;
		}
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $customer_id ) );
	}

	/**
	 * Create a central customer identity without requiring a phone or WP account.
	 * This initial administrative API does not create or link a WordPress user.
	 *
	 * @return object|WP_Error
	 */
	public static function create_customer( $profile, $actor, $operation_id = '' ) {
		global $wpdb;
		$actor = absint( $actor );
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! $actor || $actor !== get_current_user_id() ) {
			return new WP_Error( 'mtal_customer_create_forbidden', 'فقط مدیرکل می‌تواند هویت مرکزی مشتری ایجاد کند.' );
		}
		if ( ! is_array( $profile ) ) {
			return new WP_Error( 'mtal_customer_profile_invalid', 'اطلاعات پرونده مشتری معتبر نیست.' );
		}

		$raw_phone = isset( $profile['phone'] ) ? $profile['phone'] : '';
		if ( ! is_scalar( $raw_phone ) ) {
			return new WP_Error( 'mtal_customer_phone_invalid', 'شماره موبایل معتبر نیست.' );
		}
		$phone = '' === trim( (string) $raw_phone ) ? null : self::normalize_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$first_name = isset( $profile['first_name'] ) ? sanitize_text_field( (string) $profile['first_name'] ) : '';
		$last_name  = isset( $profile['last_name'] ) ? sanitize_text_field( (string) $profile['last_name'] ) : '';
		$email      = isset( $profile['email'] ) ? sanitize_email( (string) $profile['email'] ) : '';
		if ( '' !== $email && ! is_email( $email ) ) {
			return new WP_Error( 'mtal_customer_email_invalid', 'نشانی ایمیل معتبر نیست.' );
		}

		$operation_id = strtolower( trim( (string) $operation_id ) );
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $operation_id ) ) {
			return new WP_Error( 'mtal_customer_operation_id_invalid', 'شناسه عملیات ایجاد پرونده معتبر نیست؛ فرم را دوباره باز کنید.' );
		}

		$request_hash = MTAL_Customer_Identity_Operations::create_request_hash(
			'customer_registry_create',
			array(
				'actor_user_id' => $actor,
				'phone'         => $phone,
				'first_name'    => $first_name,
				'last_name'     => $last_name,
				'email'         => $email,
			)
		);
		if ( is_wp_error( $request_hash ) ) {
			return $request_hash;
		}

		$locks = MTAL_Customer_Identity_Operations::acquire_locks(
			array(
				'operation_id' => $operation_id,
				'phone'        => $phone,
			)
		);
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}

		try {
			$started = MTAL_Customer_Identity_Operations::begin_operation(
				$operation_id,
				'customer_registry_create',
				$request_hash,
				$actor
			);
			if ( is_wp_error( $started ) ) {
				return $started;
			}

			if ( ! $started['created'] ) {
				$prior = $started['operation'];
				if ( 'succeeded' === $prior->status ) {
					$existing_customer = self::get_customer( absint( $prior->customer_id ) );
					if ( $existing_customer && isset( $existing_customer->created_operation_id ) && hash_equals( $operation_id, (string) $existing_customer->created_operation_id ) ) {
						return $existing_customer;
					}
					return new WP_Error( 'mtal_customer_create_recovery_required', 'عملیات قبلی موفق ثبت شده اما پرونده متناظر قابل تطبیق نیست؛ بررسی دستی لازم است.' );
				}
				if ( 'failed' === $prior->status ) {
					return new WP_Error( 'mtal_customer_create_previous_failed', 'این درخواست قبلاً با خطا پایان یافته است؛ فرم را دوباره باز کنید و درخواست تازه‌ای ثبت کنید.' );
				}
				return new WP_Error( 'mtal_customer_create_recovery_required', 'این درخواست قبلاً آغاز شده اما نتیجه نهایی ندارد؛ پیش از تلاش مجدد باید بررسی شود.' );
			}

			if ( null !== $phone ) {
				$existing = self::get_by_phone( $phone );
				if ( is_wp_error( $existing ) ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'phone_lookup_failed' ), $existing->get_error_code() );
					return $existing;
				}
				if ( $existing ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'duplicate_phone' ), 'mtal_customer_phone_exists' );
					return new WP_Error( 'mtal_customer_phone_exists', 'این شماره قبلاً به یک پرونده مشتری متصل شده است.' );
				}
			}

			$transaction = MTAL_Customer_Identity_Operations::begin_transaction(
				array(
					self::table_name(),
					self::audit_table_name(),
					MTAL_Customer_Identity_Operations::table_name(),
				)
			);
			if ( is_wp_error( $transaction ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'transaction_not_started' ), $transaction->get_error_code() );
				return $transaction;
			}

			$now = current_time( 'mysql', true );
			$inserted = $wpdb->insert(
				self::table_name(),
				array(
					'phone'                => $phone,
					'wp_user_id'           => null,
					'first_name'           => $first_name,
					'last_name'            => $last_name,
					'email'                => $email,
					'phone_verified_at'    => null,
					'created_via'          => 'admin_registry',
					'created_by'           => $actor,
					'created_at'           => $now,
					'updated_at'           => $now,
					'created_operation_id' => $operation_id,
				),
				array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				$rolled_back = MTAL_Customer_Identity_Operations::rollback_transaction();
				if ( $rolled_back ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'customer_insert_failed' ), 'mtal_customer_create_failed' );
				}
				return new WP_Error( 'mtal_customer_create_failed', 'ایجاد پرونده مشتری انجام نشد؛ هیچ حساب WordPress ساخته نشده است.' );
			}

			$customer_id = absint( $wpdb->insert_id );
			$customer = self::get_customer( $customer_id );
			if ( ! $customer || ! isset( $customer->created_operation_id ) || ! hash_equals( $operation_id, (string) $customer->created_operation_id ) ) {
				$rolled_back = MTAL_Customer_Identity_Operations::rollback_transaction();
				if ( $rolled_back ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'customer_readback_failed' ), 'mtal_customer_create_incomplete' );
				}
				return new WP_Error( 'mtal_customer_create_incomplete', 'پرونده درج‌شده قابل تأیید نیست؛ نتیجه عملیات برای بررسی نگه داشته شد.' );
			}

			$journal_customer_updated = $wpdb->update(
				MTAL_Customer_Identity_Operations::table_name(),
				array( 'customer_id' => $customer_id, 'updated_at' => $now ),
				array( 'operation_id' => $operation_id, 'status' => 'started' ),
				array( '%d', '%s' ),
				array( '%s', '%s' )
			);
			if ( false === $journal_customer_updated || 1 !== (int) $journal_customer_updated ) {
				$rolled_back = MTAL_Customer_Identity_Operations::rollback_transaction();
				if ( $rolled_back ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'journal_customer_id_failed' ), 'mtal_customer_journal_update_failed' );
				}
				return new WP_Error( 'mtal_customer_journal_update_failed', 'ثبت شناسه پرونده در Journal انجام نشد؛ ایجاد پرونده Commit نشد.' );
			}

			$audit_saved = self::record_audit_event(
				'customer_created',
				$customer_id,
				0,
				'success',
				array( 'source' => 'admin_registry', 'has_phone' => null !== $phone ),
				$operation_id
			);
			if ( ! $audit_saved ) {
				$rolled_back = MTAL_Customer_Identity_Operations::rollback_transaction();
				if ( $rolled_back ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'audit_write_failed' ), 'mtal_customer_audit_write_failed' );
				}
				return new WP_Error( 'mtal_customer_audit_write_failed', 'ثبت رویداد ممیزی انجام نشد؛ ایجاد پرونده Commit نشد.' );
			}

			$journal_saved = MTAL_Customer_Identity_Operations::update_operation(
				$operation_id,
				'succeeded',
				array( 'customer_id' => $customer_id, 'outcome' => 'created' )
			);
			if ( is_wp_error( $journal_saved ) ) {
				$rolled_back = MTAL_Customer_Identity_Operations::rollback_transaction();
				if ( $rolled_back ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => 'journal_finalize_failed' ), $journal_saved->get_error_code() );
				}
				return new WP_Error( 'mtal_customer_journal_finalize_failed', 'نهایی‌سازی Journal انجام نشد؛ ایجاد پرونده Commit نشد.' );
			}

			$committed = MTAL_Customer_Identity_Operations::commit_transaction();
			if ( is_wp_error( $committed ) ) {
				return new WP_Error( 'mtal_customer_commit_uncertain', 'نتیجه Commit قطعی نیست؛ این درخواست را تکرار نکنید تا وضعیت عملیات بررسی شود.' );
			}

			$created = self::get_customer( $customer_id );
			if ( ! $created || ! isset( $created->created_operation_id ) || ! hash_equals( $operation_id, (string) $created->created_operation_id ) ) {
				return new WP_Error( 'mtal_customer_create_readback_uncertain', 'عملیات ثبت شد اما بازیابی نهایی پرونده ناموفق بود؛ شناسه عملیات برای بررسی حفظ شده است.' );
			}
			return $created;
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	/**
	 * Return the single active WordPress account mapping for a customer.
	 *
	 * @return object|false
	 */
	public static function get_active_account( $customer_id ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		if ( ! $customer_id || ! self::table_exists( self::accounts_table_name() ) ) {
			return false;
		}
		$table = self::accounts_table_name();
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table}
			WHERE active_customer_id = %d AND customer_id = %d
			AND status = 'active' AND active_wp_user_id = wp_user_id
			LIMIT 1",
			$customer_id,
			$customer_id
		) );
	}

	/**
	 * Mark the canonical MTAL mobile as OTP-verified after a successful login challenge.
	 *
	 * This method never creates, transfers or replaces an account mapping.
	 *
	 * @return true|WP_Error
	 */
	public static function mark_phone_verified_after_otp( $customer_id, $user_id, $raw_phone, $challenge_id = '' ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$user_id = absint( $user_id );
		$phone = self::normalize_phone( $raw_phone );
		if ( ! $customer_id || ! $user_id || is_wp_error( $phone ) ) {
			return new WP_Error( 'mtal_customer_otp_verification_invalid', 'اطلاعات تأیید شماره مشتری معتبر نیست.' );
		}

		$locks = MTAL_Customer_Identity_Operations::acquire_locks(
			array(
				'phone' => $phone,
				'customer_id' => $customer_id,
				'wp_user_id' => $user_id,
			)
		);
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}

		try {
			$customer = self::get_customer( $customer_id );
			$mapping = self::get_active_account( $customer_id );
			if ( ! $customer || (string) $customer->phone !== $phone
				|| absint( $customer->wp_user_id ) !== $user_id
				|| ! $mapping || absint( $mapping->wp_user_id ) !== $user_id ) {
				return new WP_Error( 'mtal_customer_otp_mapping_conflict', 'اتصال فعال حساب و پرونده مشتری پس از تأیید کد تغییر کرده است.' );
			}

			$transaction = MTAL_Customer_Identity_Operations::begin_transaction(
				array( self::table_name(), self::accounts_table_name(), self::audit_table_name() )
			);
			if ( is_wp_error( $transaction ) ) {
				return $transaction;
			}

			$now = current_time( 'mysql', true );
			$updated = $wpdb->update(
				self::table_name(),
				array(
					'phone_verified_at' => $now,
					'updated_at' => $now,
				),
				array(
					'id' => $customer_id,
					'phone' => $phone,
					'wp_user_id' => $user_id,
				),
				array( '%s', '%s' ),
				array( '%d', '%s', '%d' )
			);
			$latest = self::get_customer( $customer_id );
			$audit = false !== $updated
				&& $latest
				&& ! empty( $latest->phone_verified_at )
				&& self::record_audit_event(
					'customer_phone_otp_verified',
					$customer_id,
					$user_id,
					'success',
					array( 'source' => 'mtal_account_otp_login' ),
					$challenge_id
				);
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_customer_otp_verification_persist_failed', 'ثبت وضعیت تأیید شماره و گزارش امنیتی کامل نشد.' );
			}

			$commit = MTAL_Customer_Identity_Operations::commit_transaction();
			if ( is_wp_error( $commit ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return $commit;
			}
			return true;
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	/**
	 * Account-linking administration is restricted to the site administrator.
	 */
	private static function can_manage_identity_links() {
		return is_user_logged_in() && current_user_can( 'manage_options' );
	}

	/**
	 * Link a WordPress account to an existing customer identity.
	 *
	 * Historical links are never reassigned to a different customer. An
	 * explicitly unlinked account may be reactivated only for its same customer.
	 *
	 * @return bool|WP_Error
	 */
		public static function link_account( $customer_id, $wp_user_id, $actor = 0, $reason = '', $operation_id = '' ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$wp_user_id = absint( $wp_user_id );
		$actor = absint( $actor );
		$reason = sanitize_text_field( (string) $reason );
		if ( ! self::can_manage_identity_links() || ! $actor || $actor !== get_current_user_id() ) {
			return new WP_Error( 'mtal_customer_link_forbidden', 'فقط مدیرکل مجاز به اتصال حساب مشتری است.' );
		}
		$user = $wp_user_id ? get_userdata( $wp_user_id ) : false;
		if ( ! $customer_id || ! $wp_user_id || '' === $reason || ! $user || ! self::table_exists( self::accounts_table_name() ) ) {
			return new WP_Error( 'mtal_customer_link_invalid', 'شناسه مشتری، حساب موجود و دلیل اتصال الزامی است.' );
		}
		if ( ! class_exists( 'MTAL_Customer_Account_Mapping_Policy' ) || ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( $user->roles ) || user_can( $user, 'manage_options' ) ) {
			return new WP_Error( 'mtal_customer_link_role_rejected', 'فقط حساب‌های مشتری با نقش customer یا subscriber قابل اتصال هستند.' );
		}
		$customer = self::get_customer( $customer_id );
		if ( ! $customer ) {
			return new WP_Error( 'mtal_customer_link_unavailable', 'پرونده مشتری در دسترس نیست.' );
		}
		if ( empty( $customer->phone ) || is_wp_error( self::normalize_phone( $customer->phone ) ) ) {
			return new WP_Error( 'mtal_customer_link_phone_unavailable', 'پرونده مشتری شماره canonical معتبر ندارد؛ اتصال برای ورود OTP ممکن نیست.' );
		}
		$operation_id = $operation_id ? strtolower( sanitize_text_field( $operation_id ) ) : MTAL_Customer_Identity_Operations::new_operation_id();
		$hash = MTAL_Customer_Identity_Operations::create_request_hash( 'link_account', array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'actor_user_id' => $actor, 'reason' => $reason ) );
		if ( is_wp_error( $hash ) ) { return $hash; }
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id ) );
		if ( is_wp_error( $locks ) ) { return $locks; }
		try {
			$started = MTAL_Customer_Identity_Operations::begin_operation( $operation_id, 'link_account', $hash, $actor, $customer_id, $wp_user_id );
			if ( is_wp_error( $started ) ) { return $started; }
			if ( ! $started['created'] ) {
				$prior = $started['operation'];
				if ( 'succeeded' === $prior->status ) { return true; }
				return new WP_Error( 'mtal_customer_link_recovery_required', 'این عملیات قبلاً آغاز شده است و پیش از اجرای مجدد باید وضعیت آن بررسی شود.' );
			}
			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( array( self::table_name(), self::accounts_table_name(), self::audit_table_name(), MTAL_Customer_Identity_Operations::table_name() ) );
			if ( is_wp_error( $transaction ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), $transaction->get_error_code() );
				return $transaction;
			}
			$table = self::accounts_table_name();
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE wp_user_id = %d LIMIT 1", $wp_user_id ) );
			$existing_query_failed = ! empty( $wpdb->last_error );
			$active = self::get_active_account( $customer_id );
			$active_query_failed = ! empty( $wpdb->last_error );
			$other_customer_history = $wpdb->get_row( $wpdb->prepare(
				"SELECT wp_user_id FROM {$table} WHERE customer_id = %d AND wp_user_id <> %d LIMIT 1",
				$customer_id,
				$wp_user_id
			) );
			$history_query_failed = ! empty( $wpdb->last_error );
			if ( $existing_query_failed || $active_query_failed || $history_query_failed ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), 'mapping_lookup_failed' );
				return new WP_Error( 'mtal_customer_link_lookup_failed', 'بررسی سوابق اتصال کامل نشد؛ برای جلوگیری از نگاشت اشتباه عملیات متوقف شد.' );
			}
			if ( $active && absint( $active->wp_user_id ) === $wp_user_id ) {
				$mirror = $wpdb->update( self::table_name(), array( 'wp_user_id' => $wp_user_id, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $customer_id ) );
				$valid = false !== $mirror && self::get_customer( $customer_id ) && absint( self::get_customer( $customer_id )->wp_user_id ) === $wp_user_id;
			} elseif ( $active || $other_customer_history || ( $existing && ( absint( $existing->customer_id ) !== $customer_id || 'unlinked' !== $existing->status ) ) || ( ! empty( $customer->wp_user_id ) && absint( $customer->wp_user_id ) !== $wp_user_id ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), 'mapping_conflict' );
				return new WP_Error( 'mtal_customer_link_conflict', 'نگاشت فعلی یا سابقه حساب با اتصال درخواستی تعارض دارد.' );
			} else {
				$now = current_time( 'mysql', true );
				if ( $existing ) {
					$changed = $wpdb->update( $table, array( 'status' => 'active', 'active_customer_id' => $customer_id, 'active_wp_user_id' => $wp_user_id, 'linked_at' => $now, 'unlinked_at' => null, 'linked_by' => $actor, 'unlinked_by' => 0, 'reason' => $reason, 'updated_at' => $now ), array( 'id' => absint( $existing->id ), 'status' => 'unlinked', 'active_customer_id' => null, 'active_wp_user_id' => null ) );
				} else {
					$changed = $wpdb->insert( $table, array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'status' => 'active', 'active_customer_id' => $customer_id, 'active_wp_user_id' => $wp_user_id, 'linked_at' => $now, 'unlinked_at' => null, 'linked_by' => $actor, 'unlinked_by' => 0, 'reason' => $reason, 'created_at' => $now, 'updated_at' => $now ) );
				}
				$mirror = false !== $changed ? $wpdb->update( self::table_name(), array( 'wp_user_id' => $wp_user_id, 'updated_at' => $now ), array( 'id' => $customer_id ) ) : false;
				$latest = self::get_customer( $customer_id );
				$valid = false !== $changed && false !== $mirror && $latest && absint( $latest->wp_user_id ) === $wp_user_id;
			}
			if ( empty( $valid ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), 'link_write_failed' );
				return new WP_Error( 'mtal_customer_link_failed', 'اتصال حساب و همگام‌سازی نگاشت کامل نشد؛ تغییرات داخلی برگشت داده شد.' );
			}
			$audit = self::record_audit_event( 'customer_account_linked', $customer_id, $wp_user_id, 'success', array( 'reason' => $reason ), $operation_id );
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array(), 'audit_write_failed' );
				return new WP_Error( 'mtal_customer_link_audit_failed', 'ثبت گزارش ممیزی انجام نشد؛ تغییرات اتصال Commit نشد.' );
			}
			$journal = MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'succeeded', array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id ) );
			if ( is_wp_error( $journal ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return $journal;
			}
			$commit = MTAL_Customer_Identity_Operations::commit_transaction();
			if ( is_wp_error( $commit ) ) {
				return $commit;
			}
			return true;
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	public static function unlink_account( $customer_id, $wp_user_id, $actor = 0, $reason = '', $operation_id = '' ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$wp_user_id = absint( $wp_user_id );
		$actor = absint( $actor );
		$reason = sanitize_text_field( (string) $reason );
		if ( ! self::can_manage_identity_links() || ! $actor || $actor !== get_current_user_id() ) {
			return new WP_Error( 'mtal_customer_unlink_forbidden', 'فقط مدیرکل مجاز به قطع اتصال حساب مشتری است.' );
		}
		if ( ! $customer_id || ! $wp_user_id || '' === $reason || ! self::table_exists( self::accounts_table_name() ) ) {
			return new WP_Error( 'mtal_customer_unlink_invalid', 'شناسه‌ها و دلیل قطع اتصال الزامی است.' );
		}
		$operation_id = $operation_id ? strtolower( sanitize_text_field( $operation_id ) ) : MTAL_Customer_Identity_Operations::new_operation_id();
		$hash = MTAL_Customer_Identity_Operations::create_request_hash( 'unlink_account', array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'actor_user_id' => $actor, 'reason' => $reason ) );
		if ( is_wp_error( $hash ) ) { return $hash; }
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id ) );
		if ( is_wp_error( $locks ) ) { return $locks; }
		try {
			$started = MTAL_Customer_Identity_Operations::begin_operation( $operation_id, 'unlink_account', $hash, $actor, $customer_id, $wp_user_id );
			if ( is_wp_error( $started ) ) { return $started; }
			if ( ! $started['created'] ) {
				if ( 'succeeded' === $started['operation']->status ) { return true; }
				return new WP_Error( 'mtal_customer_unlink_recovery_required', 'این عملیات قبلاً آغاز شده است و پیش از اجرای مجدد باید وضعیت آن بررسی شود.' );
			}
			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( array( self::table_name(), self::accounts_table_name(), self::audit_table_name(), MTAL_Customer_Identity_Operations::table_name() ) );
			if ( is_wp_error( $transaction ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), $transaction->get_error_code() );
				return $transaction;
			}
			$table = self::accounts_table_name();
			$mapping = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE customer_id = %d AND wp_user_id = %d AND status = 'active' AND active_customer_id = %d AND active_wp_user_id = %d LIMIT 1", $customer_id, $wp_user_id, $customer_id, $wp_user_id ) );
			if ( ! $mapping ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), 'active_mapping_missing' );
				return new WP_Error( 'mtal_customer_unlink_not_active', 'نگاشت فعال متناظر برای قطع اتصال پیدا نشد.' );
			}
			$now = current_time( 'mysql', true );
			$updated = $wpdb->update( $table, array( 'status' => 'unlinked', 'active_customer_id' => null, 'active_wp_user_id' => null, 'unlinked_at' => $now, 'unlinked_by' => $actor, 'reason' => $reason, 'updated_at' => $now ), array( 'id' => absint( $mapping->id ), 'status' => 'active', 'active_customer_id' => $customer_id, 'active_wp_user_id' => $wp_user_id ) );
			$mirror = false !== $updated ? $wpdb->update( self::table_name(), array( 'wp_user_id' => null, 'updated_at' => $now ), array( 'id' => $customer_id, 'wp_user_id' => $wp_user_id ) ) : false;
			$latest = self::get_customer( $customer_id );
			if ( false === $updated || 1 !== (int) $updated || false === $mirror || ! $latest || ! empty( $latest->wp_user_id ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), 'unlink_write_failed' );
				return new WP_Error( 'mtal_customer_unlink_failed', 'قطع اتصال یا همگام‌سازی mirror کامل نشد؛ تغییرات برگشت داده شد.' );
			}
			$audit = self::record_audit_event( 'customer_account_unlinked', $customer_id, $wp_user_id, 'success', array( 'reason' => $reason ), $operation_id );
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array(), 'audit_write_failed' );
				return new WP_Error( 'mtal_customer_unlink_audit_failed', 'ثبت گزارش ممیزی انجام نشد؛ قطع اتصال Commit نشد.' );
			}
			$journal = MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'succeeded', array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id ) );
			if ( is_wp_error( $journal ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return $journal;
			}
			$commit = MTAL_Customer_Identity_Operations::commit_transaction();
			if ( is_wp_error( $commit ) ) { return $commit; }
			return true;
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	public static function replace_account( $customer_id, $old_user_id, $new_user_id, $actor = 0, $reason = '', $operation_id = '' ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$old_user_id = absint( $old_user_id );
		$new_user_id = absint( $new_user_id );
		$actor = absint( $actor );
		$reason = sanitize_text_field( (string) $reason );
		if ( ! self::can_manage_identity_links() || ! $actor || $actor !== get_current_user_id() ) {
			return new WP_Error( 'mtal_customer_replace_forbidden', 'فقط مدیرکل مجاز به جایگزینی حساب مشتری است.' );
		}
		if ( ! $customer_id || ! $old_user_id || ! $new_user_id || $old_user_id === $new_user_id || '' === $reason || ! get_userdata( $new_user_id ) || ! self::table_exists( self::accounts_table_name() ) ) {
			return new WP_Error( 'mtal_customer_replace_invalid', 'شناسه‌ها، حساب جدید موجود و دلیل جایگزینی الزامی است.' );
		}
		$operation_id = $operation_id ? strtolower( sanitize_text_field( $operation_id ) ) : MTAL_Customer_Identity_Operations::new_operation_id();
		$hash = MTAL_Customer_Identity_Operations::create_request_hash( 'replace_account', array( 'customer_id' => $customer_id, 'old_wp_user_id' => $old_user_id, 'new_wp_user_id' => $new_user_id, 'actor_user_id' => $actor, 'reason' => $reason ) );
		if ( is_wp_error( $hash ) ) { return $hash; }
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'customer_id' => $customer_id, 'wp_user_ids' => array( $old_user_id, $new_user_id ) ) );
		if ( is_wp_error( $locks ) ) { return $locks; }
		try {
			$started = MTAL_Customer_Identity_Operations::begin_operation( $operation_id, 'replace_account', $hash, $actor, $customer_id, $new_user_id );
			if ( is_wp_error( $started ) ) { return $started; }
			if ( ! $started['created'] ) {
				if ( 'succeeded' === $started['operation']->status ) { return true; }
				return new WP_Error( 'mtal_customer_replace_recovery_required', 'این عملیات قبلاً آغاز شده است و پیش از اجرای مجدد باید وضعیت آن بررسی شود.' );
			}
			$checkpoint = MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'started', array( 'customer_id' => $customer_id, 'old_wp_user_id' => $old_user_id, 'new_wp_user_id' => $new_user_id ) );
			if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( array( self::table_name(), self::accounts_table_name(), self::audit_table_name(), MTAL_Customer_Identity_Operations::table_name() ) );
			if ( is_wp_error( $transaction ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), $transaction->get_error_code() );
				return $transaction;
			}
			$table = self::accounts_table_name();
			$old = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE customer_id = %d AND wp_user_id = %d AND status = 'active' AND active_customer_id = %d AND active_wp_user_id = %d LIMIT 1", $customer_id, $old_user_id, $customer_id, $old_user_id ) );
			$new_history = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE wp_user_id = %d LIMIT 1", $new_user_id ) );
			if ( ! $old || $new_history ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), ! $old ? 'old_mapping_missing' : 'new_account_history_conflict' );
				return new WP_Error( 'mtal_customer_replace_conflict', 'نگاشت فعلی معتبر نیست یا حساب جدید سابقه اتصال دارد.' );
			}
			$now = current_time( 'mysql', true );
			$ended = $wpdb->update( $table, array( 'status' => 'replaced', 'active_customer_id' => null, 'active_wp_user_id' => null, 'unlinked_at' => $now, 'unlinked_by' => $actor, 'reason' => $reason, 'updated_at' => $now ), array( 'id' => absint( $old->id ), 'status' => 'active', 'active_customer_id' => $customer_id, 'active_wp_user_id' => $old_user_id ) );
			$inserted = false !== $ended ? $wpdb->insert( $table, array( 'customer_id' => $customer_id, 'wp_user_id' => $new_user_id, 'status' => 'active', 'active_customer_id' => $customer_id, 'active_wp_user_id' => $new_user_id, 'linked_at' => $now, 'unlinked_at' => null, 'linked_by' => $actor, 'unlinked_by' => 0, 'reason' => $reason, 'created_at' => $now, 'updated_at' => $now ) ) : false;
			$mirror = false !== $inserted ? $wpdb->update( self::table_name(), array( 'wp_user_id' => $new_user_id, 'updated_at' => $now ), array( 'id' => $customer_id, 'wp_user_id' => $old_user_id ) ) : false;
			$latest = self::get_customer( $customer_id );
			if ( false === $ended || 1 !== (int) $ended || false === $inserted || false === $mirror || 1 !== (int) $mirror || ! $latest || absint( $latest->wp_user_id ) !== $new_user_id ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array(), 'replace_write_failed' );
				return new WP_Error( 'mtal_customer_replace_failed', 'جایگزینی کامل نشد؛ تغییرات داخلی برگشت داده شد.' );
			}
			$audit = self::record_audit_event( 'customer_account_replaced', $customer_id, $new_user_id, 'success', array( 'old_wp_user_id' => $old_user_id, 'new_wp_user_id' => $new_user_id, 'reason' => $reason ), $operation_id );
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array(), 'audit_write_failed' );
				return new WP_Error( 'mtal_customer_replace_audit_failed', 'ثبت گزارش ممیزی انجام نشد؛ جایگزینی Commit نشد.' );
			}
			$journal = MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'succeeded', array( 'customer_id' => $customer_id, 'old_wp_user_id' => $old_user_id, 'new_wp_user_id' => $new_user_id ) );
			if ( is_wp_error( $journal ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return $journal;
			}
			$commit = MTAL_Customer_Identity_Operations::commit_transaction();
			if ( is_wp_error( $commit ) ) { return $commit; }
			return true;
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

public static function get_by_user_id( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}
		$customer_table = self::table_name();
		$accounts_table = self::accounts_table_name();
		if ( ! self::table_exists( $accounts_table ) ) {
			if ( ! get_userdata( $user_id ) ) {
				return false;
			}
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$customer_table} WHERE wp_user_id = %d LIMIT 1", $user_id ) );
		}

		$mapping = $wpdb->get_row( $wpdb->prepare(
			"SELECT c.*, a.wp_user_id AS wp_user_id, a.id AS account_mapping_id, a.status AS account_mapping_status
			FROM {$accounts_table} a
			INNER JOIN {$customer_table} c ON c.id = a.customer_id
			WHERE a.wp_user_id = %d AND a.status = 'active'
			AND a.active_customer_id = a.customer_id AND a.active_wp_user_id = a.wp_user_id
			LIMIT 1",
			$user_id
		) );
		if ( $mapping ) {
			return $mapping;
		}

		$has_history = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$accounts_table} WHERE wp_user_id = %d",
			$user_id
		) );
		if ( $has_history ) {
			return false;
		}

		// Compatibility read-through only for an existing WordPress account.
		// A deleted legacy account must never resolve as an active customer.
		if ( ! get_userdata( $user_id ) ) {
			return false;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$customer_table} WHERE wp_user_id = %d LIMIT 1", $user_id ) );
	}

	/**
	 * Create or retrieve a customer through the shared manager identity flow.
	 * A staff-entered phone is canonical MTAL data, not OTP verification.
	 *
	 * @return object|WP_Error
	 */
	public static function get_or_create_from_manager( $raw_phone, $first_name = '', $last_name = '', $created_by = 0, $operation_id = '' ) {
		if (
			! is_user_logged_in()
			|| ! class_exists( 'MTAL_Booking_Admin' )
			|| ! MTAL_Booking_Admin::current_user_can_manage_bookings()
			|| absint( $created_by ) !== get_current_user_id()
		) {
			return new WP_Error( 'mtal_customer_manager_forbidden', 'اجازه ایجاد یا اتصال هویت مشتری را ندارید.' );
		}
		$phone = self::normalize_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		if ( ! class_exists( 'MTAL_Customer_Identity_Operations' ) ) {
			return new WP_Error( 'mtal_identity_operations_unavailable', 'زیرساخت ثبت و کنترل عملیات هویت در دسترس نیست.' );
		}
		$first_name = sanitize_text_field( (string) $first_name );
		$last_name = sanitize_text_field( (string) $last_name );
		$created_by = absint( $created_by );
		$operation_id = '' !== (string) $operation_id
			? strtolower( sanitize_text_field( (string) $operation_id ) )
			: MTAL_Customer_Identity_Operations::new_operation_id();
		$request_hash = MTAL_Customer_Identity_Operations::create_request_hash(
			'manager_customer_resolution',
			array(
				'phone' => $phone,
				'first_name' => $first_name,
				'last_name' => $last_name,
				'actor_user_id' => $created_by,
			)
		);
		if ( is_wp_error( $request_hash ) ) {
			return $request_hash;
		}
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'phone' => $phone ) );
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		try {
			$started = MTAL_Customer_Identity_Operations::begin_operation(
				$operation_id,
				'manager_customer_resolution',
				$request_hash,
				$created_by
			);
			if ( is_wp_error( $started ) ) {
				return $started;
			}
			if ( ! $started['created'] ) {
				$prior = $started['operation'];
				if ( 'succeeded' === $prior->status ) {
					$result = json_decode( (string) $prior->result_json, true );
					$customer_id = is_array( $result ) && ! empty( $result['customer_id'] ) ? absint( $result['customer_id'] ) : 0;
					$customer = $customer_id ? self::get_customer( $customer_id ) : false;
					if ( $customer && ! empty( $customer->wp_user_id ) && get_userdata( absint( $customer->wp_user_id ) ) ) {
						return $customer;
					}
					return new WP_Error( 'mtal_customer_resolution_recovery_required', 'عملیات قبلی موفق ثبت شده اما نتیجه آن اکنون قابل تأیید نیست؛ بررسی و تطبیق لازم است.' );
				}
				return new WP_Error( 'mtal_customer_resolution_recovery_required', 'این عملیات قبلاً آغاز شده و پیش از تلاش مجدد باید وضعیت حساب و پرونده مشتری بررسی شود.' );
			}

			$customer = self::get_or_create_from_manager_locked( $phone, $first_name, $last_name, $created_by, $operation_id );
			if ( is_wp_error( $customer ) ) {
				$journal_error = MTAL_Customer_Identity_Operations::update_operation(
					$operation_id,
					'recovery_required',
					array( 'recovery_code' => $customer->get_error_code() ),
					$customer->get_error_code()
				);
				if ( is_wp_error( $journal_error ) ) {
					return new WP_Error( 'mtal_customer_resolution_journal_failed', 'عملیات هویت با خطا متوقف شد و ثبت وضعیت بازیابی نیز کامل نشد؛ بررسی مستقیم وضعیت عملیات لازم است.' );
				}
				return $customer;
			}

			$transaction = MTAL_Customer_Identity_Operations::begin_transaction();
			if ( is_wp_error( $transaction ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer->id, 'wp_user_id' => $customer->wp_user_id ), $transaction->get_error_code() );
				return $transaction;
			}
			$audit = self::record_audit_event(
				'manager_identity_resolved',
				$customer->id,
				$customer->wp_user_id,
				'success',
				array( 'account_linked' => ! empty( $customer->wp_user_id ) ),
				$operation_id
			);
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer->id, 'wp_user_id' => $customer->wp_user_id ), 'manager_identity_audit_failed' );
				return new WP_Error( 'mtal_customer_resolution_audit_failed', 'ثبت ممیزی نهایی انجام نشد؛ عملیات برای بررسی و بازیابی علامت‌گذاری شد.' );
			}
			$journal = MTAL_Customer_Identity_Operations::update_operation(
				$operation_id,
				'succeeded',
				array( 'customer_id' => $customer->id, 'wp_user_id' => $customer->wp_user_id )
			);
			if ( is_wp_error( $journal ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer->id, 'wp_user_id' => $customer->wp_user_id ), $journal->get_error_code() );
				return $journal;
			}
			$commit = MTAL_Customer_Identity_Operations::commit_transaction();
			if ( is_wp_error( $commit ) ) {
				return $commit;
			}
			return $customer;
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	/**
	 * Perform the serialized identity resolution and account synchronization.
	 *
	 * @return object|WP_Error
	 */
	private static function get_or_create_from_manager_locked( $phone, $first_name, $last_name, $created_by, $operation_id = '' ) {
		global $wpdb;
		$table = self::table_name();
		$now = current_time( 'mysql', true );
		$customer = self::get_by_phone( $phone );
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		if ( ! $customer ) {
			$inserted_customer = $wpdb->insert(
				$table,
				array(
					'phone' => $phone,
					'wp_user_id' => null,
					'created_operation_id' => $operation_id,
					'first_name' => $first_name,
					'last_name' => $last_name,
					'email' => '',
					'created_via' => 'manager',
					'created_by' => absint( $created_by ),
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%s', null, '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
			$customer = self::get_by_phone( $phone );
			if ( false === $inserted_customer && ( ! $customer || strtolower( (string) $customer->created_operation_id ) !== strtolower( (string) $operation_id ) ) ) {
				return new WP_Error( 'mtal_customer_identity_precreate_failed', 'ایجاد پرونده مرکزی پیش از ساخت حساب کامل نشد؛ حساب WordPress جدیدی ایجاد نشد.' );
			}
			if ( ! $customer || strtolower( (string) $customer->created_operation_id ) !== strtolower( (string) $operation_id ) ) {
				return new WP_Error( 'mtal_customer_identity_precreate_conflict', 'پرونده موجود به عملیات دیگری تعلق دارد؛ ساخت یا اتصال حساب متوقف شد.' );
			}
		}
		$checkpoint = MTAL_Customer_Identity_Operations::update_identity_resolution_progress( $operation_id, 'customer_identified', $customer ? $customer->id : 0, 0 );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }

		$user_id = $customer && ! empty( $customer->wp_user_id )
			? absint( $customer->wp_user_id )
			: self::find_user_by_registry_phone( $phone );
		$created_account = false;

		if ( $customer && ! empty( $customer->wp_user_id ) && ! get_userdata( $user_id ) ) {
			self::record_audit_event( 'manager_identity_conflict', $customer->id, $user_id, 'blocked', array( 'reason' => 'linked_user_missing' ) );
			return new WP_Error( 'mtal_customer_linked_user_missing', 'پروفایل مشتری به حسابی متصل است که دیگر در دسترس نیست؛ بررسی مدیرکل لازم است.' );
		}

		if ( ! $user_id ) {
			$meta_key = class_exists( 'MTAL_Integration' )
				? MTAL_Integration::get_identity_phone_meta_key()
				: 'phone';
			$accounts_with_phone = self::find_users_by_meta_phone( $meta_key, $phone );
			if ( ! empty( $accounts_with_phone ) ) {
				self::record_audit_event( 'manager_identity_conflict', $customer ? $customer->id : 0, $accounts_with_phone[0], 'blocked', array( 'reason' => 'phone_meta_owned_by_unlinked_account' ) );
				return new WP_Error( 'mtal_customer_phone_account_conflict', 'این شماره در حساب کاربری دیگری وجود دارد اما اتصال آن در دفترچه MTAL مشخص نیست؛ برای جلوگیری از ساخت حساب تکراری، بررسی مدیرکل لازم است.' );
			}
			$user_id = self::create_manager_customer_account( $phone, $first_name, $last_name, $operation_id, $customer ? $customer->id : 0 );
			if ( is_wp_error( $user_id ) ) {
				self::record_audit_event( 'manager_identity_create_failed', $customer ? $customer->id : 0, 0, 'failed', array( 'reason' => $user_id->get_error_code() ) );
				return $user_id;
			}
			$created_account = true;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'mtal_customer_user_missing', 'حساب مشتری برای اتصال پیدا نشد.' );
		}
		$checkpoint = MTAL_Customer_Identity_Operations::update_identity_resolution_progress( $operation_id, $created_account ? 'wp_account_marked' : 'wp_account_verified', $customer ? $customer->id : 0, $user_id );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
		$linked_customer = self::get_by_user_id( $user_id );
		if ( $linked_customer && ( ! $customer || absint( $linked_customer->id ) !== absint( $customer->id ) ) ) {
			self::record_audit_event( 'manager_identity_conflict', $customer ? $customer->id : 0, $user_id, 'blocked', array( 'reason' => 'user_already_linked_to_other_customer' ) );
			return new WP_Error( 'mtal_customer_user_already_linked', 'این حساب کاربری قبلاً به پروفایل مشتری دیگری متصل شده است؛ عملیات متوقف شد.' );
		}

		$phone_sync = class_exists( 'MTAL_Integration' )
			? MTAL_Integration::sync_mobile( $user_id, $phone )
			: new WP_Error( 'mtal_identity_integration_missing', 'لایه اتصال شماره تلفن MTAL در دسترس نیست.' );
		if ( is_wp_error( $phone_sync ) ) {
			self::record_audit_event( 'manager_phone_sync', $customer ? $customer->id : 0, $user_id, 'failed', array( 'reason' => $phone_sync->get_error_code() ) );
			if ( $created_account && ! self::cleanup_new_manager_account( $user_id, $phone ) ) {
				self::record_audit_event( 'manager_account_cleanup_failed', $customer ? $customer->id : 0, $user_id, 'failed', array( 'reason' => 'phone_sync_failed' ) );
			}
			return $phone_sync;
		}
		$checkpoint = MTAL_Customer_Identity_Operations::update_identity_resolution_progress( $operation_id, 'phone_meta_synced', $customer ? $customer->id : 0, $user_id );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
		self::record_audit_event( 'manager_phone_sync', $customer ? $customer->id : 0, $user_id, 'success', array( 'meta_key' => MTAL_Integration::get_identity_phone_meta_key( $user_id ) ) );

		$linked_customer = self::get_by_user_id( $user_id );
		if ( $linked_customer && ( ! $customer || absint( $linked_customer->id ) !== absint( $customer->id ) ) ) {
			self::record_audit_event( 'manager_identity_conflict', $customer ? $customer->id : 0, $user_id, 'blocked', array( 'reason' => 'user_already_linked_to_other_customer' ) );
			return new WP_Error( 'mtal_customer_user_already_linked', 'این حساب کاربری قبلاً به پروفایل مشتری دیگری متصل شده است؛ عملیات متوقف شد.' );
		}

		$profile_data = array(
			'wp_user_id' => $user_id,
			'updated_at' => $now,
		);
		if ( $customer ) {
			if ( '' === (string) $customer->first_name && '' !== $first_name ) {
				$profile_data['first_name'] = $first_name;
			}
			if ( '' === (string) $customer->last_name && '' !== $last_name ) {
				$profile_data['last_name'] = $last_name;
			}
			if ( '' === (string) $customer->email && is_email( $user->user_email ) ) {
				$profile_data['email'] = sanitize_email( $user->user_email );
			}
			if ( empty( $customer->wp_user_id ) ) {
				$updated = $wpdb->update( $table, $profile_data, array( 'id' => absint( $customer->id ), 'wp_user_id' => null ) );
				$latest_customer = self::get_by_phone( $phone );
				if ( false === $updated || ( 0 === $updated && ( ! $latest_customer || absint( $latest_customer->wp_user_id ) !== $user_id ) ) ) {
					self::record_audit_event( 'manager_customer_link', $customer->id, $user_id, 'failed', array( 'reason' => 'registry_update_conflict_or_failure' ) );
					return new WP_Error( 'mtal_customer_link_failed', 'اتصال حساب مشتری به دفترچه مرکزی انجام نشد؛ حساب معتبر ایجادشده حفظ شده است. دوباره تلاش کنید.' );
				}
			} elseif ( absint( $customer->wp_user_id ) !== $user_id ) {
				return new WP_Error( 'mtal_customer_phone_conflict', 'این شماره به حساب دیگری متصل است؛ عملیات متوقف شد.' );
			}
		} else {
			$inserted = $wpdb->insert(
				$table,
				array(
					'phone' => $phone,
					'wp_user_id' => $user_id,
					'first_name' => $first_name,
					'last_name' => $last_name,
					'email' => is_email( $user->user_email ) ? sanitize_email( $user->user_email ) : '',
					'created_via' => 'manager',
					'created_by' => $created_by,
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%s','%d','%s','%s','%s','%s','%d','%s','%s' )
			);
			if ( false === $inserted ) {
				$customer = self::get_by_phone( $phone );
				if ( ! $customer || absint( $customer->wp_user_id ) !== $user_id ) {
					self::record_audit_event( 'manager_customer_create_failed', 0, $user_id, 'failed', array( 'reason' => 'registry_insert_failed' ) );
					return new WP_Error( 'mtal_customer_save_failed', 'حساب مشتری ایجاد شد، اما ثبت پروفایل مرکزی کامل نشد؛ حساب حفظ شده و تلاش مجدد امن است.' );
				}
			}
		}

		$customer = self::get_by_phone( $phone );
		if ( ! $customer || absint( $customer->wp_user_id ) !== $user_id ) {
			return new WP_Error( 'mtal_customer_link_incomplete', 'اتصال پروفایل مشتری کامل نشد؛ حساب حفظ شده و برای تکمیل دوباره تلاش کنید.' );
		}

		$updates = array();
		if ( '' === (string) $customer->first_name && '' !== $first_name ) {
			$updates['first_name'] = $first_name;
		}
		if ( '' === (string) $customer->last_name && '' !== $last_name ) {
			$updates['last_name'] = $last_name;
		}
		if ( ! empty( $updates ) ) {
			$updates['updated_at'] = $now;
			$wpdb->update( $table, $updates, array( 'id' => absint( $customer->id ) ) );
			$customer = self::get_by_phone( $phone );
		}

		$checkpoint = MTAL_Customer_Identity_Operations::update_identity_resolution_progress( $operation_id, 'registry_linked', $customer->id, $user_id );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
		$mapping_result = self::ensure_active_account_mapping( $customer->id, $user_id, $created_by, 'manager_customer_resolution' );
		if ( is_wp_error( $mapping_result ) ) {
			self::record_audit_event( 'manager_account_mapping_failed', $customer->id, $user_id, 'failed', array( 'reason' => $mapping_result->get_error_code() ) );
			return $mapping_result;
		}
		$checkpoint = MTAL_Customer_Identity_Operations::update_identity_resolution_progress( $operation_id, 'mapping_synced', $customer->id, $user_id );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
		self::sync_missing_user_profile_fields( $user_id, $customer );
		return $customer;
	}

	/**
	 * Find an account previously created by this idempotent MTAL workflow.
	 */
	private static function find_user_by_registry_phone( $phone ) {
		$users = get_users( array(
			'meta_key' => '_mtal_customer_registry_phone',
			'meta_value' => $phone,
			'number' => 2,
			'fields' => 'ID',
			'count_total' => false,
		) );
		if ( count( $users ) > 1 ) {
			return 0;
		}
		return ! empty( $users[0] ) ? absint( $users[0] ) : 0;
	}

	/**
	 * Find accounts carrying the configured provider phone meta.
	 *
	 * @return int[]
	 */
	private static function find_users_by_meta_phone( $meta_key, $phone ) {
		$users = get_users( array(
			'meta_key' => $meta_key,
			'meta_value' => $phone,
			'number' => 3,
			'fields' => 'ID',
			'count_total' => false,
		) );
		return array_map( 'absint', (array) $users );
	}

	/**
	 * Create a WordPress account with a stable non-phone username.
	 *
	 * @return int|WP_Error
	 */
	private static function create_manager_customer_account( $phone, $first_name, $last_name, $operation_id = '', $customer_id = 0 ) {
		$login = 'mtal_' . substr( hash( 'sha256', $phone ), 0, 20 );
		$existing_id = username_exists( $login );
		if ( $existing_id ) {
			return new WP_Error( 'mtal_customer_username_conflict', 'شناسه داخلی حساب مشتری از قبل وجود دارد اما اتصال آن در دفترچه مرکزی پیدا نشد؛ برای جلوگیری از تغییر مالکیت، بررسی مدیرکل لازم است.' );
		}

		$role = get_role( 'customer' ) ? 'customer' : 'subscriber';
		$user_id = wp_insert_user( array(
			'user_login' => $login,
			'user_pass' => wp_generate_password( 40, true, true ),
			'user_email' => '',
			'display_name' => trim( $first_name . ' ' . $last_name ) ?: 'مشتری',
			'first_name' => $first_name,
			'last_name' => $last_name,
			'role' => $role,
		) );
		if ( is_wp_error( $user_id ) || ! $user_id ) {
			return is_wp_error( $user_id ) ? $user_id : new WP_Error( 'mtal_customer_account_create_failed', 'ساخت حساب مشتری انجام نشد.' );
		}
		$operation_marker = update_user_meta( $user_id, '_mtal_customer_identity_operation_id', $operation_id );
		$operation_marker_readback = get_user_meta( $user_id, '_mtal_customer_identity_operation_id', true );
		$created_marker = update_user_meta( $user_id, '_mtal_customer_registry_created', 1 );
		$phone_marker = update_user_meta( $user_id, '_mtal_customer_registry_phone', $phone );
		$checkpoint = MTAL_Customer_Identity_Operations::update_identity_resolution_progress( $operation_id, 'wp_account_created', $customer_id, $user_id );
		if ( is_wp_error( $checkpoint ) ) {
			return new WP_Error( 'mtal_customer_account_checkpoint_failed', 'حساب WordPress ایجاد شد؛ ثبت شناسه آن در Journal کامل نشد و حساب حفظ شد. نشانگر عملیات برای بازیابی احتمالی ثبت شده است.' );
		}
		if ( false === $operation_marker || strtolower( (string) $operation_marker_readback ) !== strtolower( (string) $operation_id ) ) {
			return new WP_Error( 'mtal_customer_account_marker_failed', 'شناسه حساب در Journal ثبت شد اما نشانگر عملیات در حساب تأیید نشد؛ بازیابی مدیرکل لازم است.' );
		}
		if ( false === $created_marker || false === $phone_marker || 1 !== absint( get_user_meta( $user_id, '_mtal_customer_registry_created', true ) ) || $phone !== (string) get_user_meta( $user_id, '_mtal_customer_registry_phone', true ) ) {
			return new WP_Error( 'mtal_customer_account_metadata_incomplete', 'حساب WordPress ایجاد شده و شناسه آن در Journal ثبت است، اما نشانگرهای داخلی کامل نیستند؛ حساب حفظ و برای بازیابی مدیرکل علامت‌گذاری شد.' );
		}
		return absint( $user_id );
	}

	/**
	 * Remove only an account created by this workflow when it has no dependent
	 * posts, orders or MTAL profile relation.
	 */
	private static function cleanup_new_manager_account( $user_id, $phone, $allow_unmarked = false ) {
		$user_id = absint( $user_id );
		$marker_matches = get_user_meta( $user_id, '_mtal_customer_registry_phone', true ) === $phone;
		if ( ! $user_id || ( ! $marker_matches && ! $allow_unmarked ) || self::get_by_user_id( $user_id ) ) {
			return false;
		}
		$posts = get_posts( array(
			'author' => $user_id,
			'post_type' => 'any',
			'post_status' => 'any',
			'numberposts' => 1,
			'fields' => 'ids',
			'suppress_filters' => true,
		) );
		if ( ! empty( $posts ) ) {
			return false;
		}
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders( array( 'customer_id' => $user_id, 'limit' => 1, 'return' => 'ids' ) );
			if ( ! empty( $orders ) ) {
				return false;
			}
		}
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		if ( function_exists( 'wp_delete_user' ) ) {
			wp_delete_user( $user_id );
		}
		return ! get_userdata( $user_id );
	}

	/**
	 * Persist a security/audit event without storing phone numbers or secrets.
	 */
	public static function record_audit_event( $event_type, $customer_id = 0, $target_user_id = 0, $outcome = 'success', $details = array(), $operation_id = '' ) {
		global $wpdb;
		$table = self::audit_table_name();
		$details = is_array( $details ) ? $details : array();
		$details_json = wp_json_encode( $details );
		$actor_user_id = get_current_user_id();
		$actor = $actor_user_id ? get_userdata( $actor_user_id ) : false;
		$actor_roles = $actor instanceof WP_User ? array_map( 'sanitize_key', (array) $actor->roles ) : array();
		$actor_role = substr( implode( ',', $actor_roles ), 0, 64 );
		$inserted = $wpdb->insert(
			$table,
			array(
				'event_type' => sanitize_key( $event_type ),
				'actor_user_id' => $actor_user_id,
				'actor_role' => $actor_role,
				'customer_id' => absint( $customer_id ),
				'target_user_id' => absint( $target_user_id ),
				'outcome' => sanitize_key( $outcome ),
				'details_json' => is_string( $details_json ) ? $details_json : '{}',
				'operation_id' => preg_match( '/^[a-f0-9-]{36}$/i', (string) $operation_id ) ? strtolower( (string) $operation_id ) : null,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s','%d','%s','%d','%d','%s','%s','%s','%s' )
		);
		return false !== $inserted;
	}

	public static function audit_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_customer_audit';
	}

	/**
	 * Administrator-only audit viewer. Accommodation managers cannot view or
	 * modify this log through MTAL.
	 */
	public static function register_audit_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_submenu_page(
			'mtal-booking',
			'گزارش رویدادهای هویت مشتری',
			'گزارش هویت مشتری',
			'manage_options',
			'mtal-customer-audit',
			array( __CLASS__, 'render_audit_page' )
		);
	}

	/**
	 * Register the explicit legacy administrator exemption used by the
	 * forthcoming read-only legacy-account migration preview.
	 */
	public static function register_legacy_migration_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_submenu_page(
			'mtal-booking',
			'تنظیم استثنای مهاجرت حساب‌های قدیمی',
			'مهاجرت حساب‌های قدیمی',
			'manage_options',
			'mtal-customer-migration-preview',
			array( __CLASS__, 'render_legacy_migration_page' )
		);
	}

	/**
	 * Save the one explicitly identified pre-existing site administrator.
	 * This setting does not create, migrate, unlink, or otherwise modify users.
	 */
	public static function save_legacy_admin_exemption() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه تغییر این تنظیم را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_customer_save_legacy_admin_exemption', 'mtal_customer_legacy_admin_nonce' );

		$user_id = isset( $_POST['legacy_admin_user_id'] ) ? absint( wp_unslash( $_POST['legacy_admin_user_id'] ) ) : 0;
		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
			wp_die( esc_html__( 'شناسه واردشده به یک حساب موجود با دسترسی مدیرکل تعلق ندارد. هیچ تغییری ذخیره نشد.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}

		update_option( self::LEGACY_ADMIN_EXEMPT_USER_OPTION, $user_id, false );
		if ( self::table_exists( self::audit_table_name() ) ) {
			self::record_audit_event(
				'legacy_admin_exemption_configured',
				0,
				$user_id,
				'success',
				array( 'setting' => 'legacy_admin_exemption' )
			);
		}

		$redirect = add_query_arg(
			array( 'page' => 'mtal-customer-identity', 'tab' => 'migration', 'mtal_legacy_admin_saved' => '1' ),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Build a read-only classification of legacy customer account links.
	 *
	 * This method performs SELECT queries only. It deliberately does not write
	 * audit events, options, transients, users, customers, or account mappings.
	 *
	 * @return array|WP_Error
	 */
	private static function get_legacy_migration_dry_run() {
		global $wpdb;

		$customers_table = self::table_name();
		$accounts_table = self::accounts_table_name();
		if ( ! self::table_exists( $customers_table ) || ! self::table_exists( $accounts_table ) ) {
			return new WP_Error( 'mtal_migration_tables_missing', 'جدول پرونده مشتری یا جدول نگاشت حساب در دسترس نیست؛ پیش‌نمایش متوقف شد.' );
		}

		$exempt_user_id = absint( get_option( self::LEGACY_ADMIN_EXEMPT_USER_OPTION, 0 ) );
		$exempt_user = $exempt_user_id ? get_userdata( $exempt_user_id ) : false;
		if ( ! $exempt_user_id || ! $exempt_user || ! user_can( $exempt_user, 'manage_options' ) ) {
			return new WP_Error( 'mtal_migration_exemption_invalid', 'شناسه استثنای مدیرکل تعیین نشده یا دیگر معتبر نیست؛ پیش‌نمایش اجرا نشد.' );
		}

		$legacy_rows = $wpdb->get_results(
			"SELECT id, wp_user_id FROM {$customers_table} WHERE wp_user_id IS NOT NULL ORDER BY id ASC"
		);
		if ( ! is_array( $legacy_rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_migration_customer_read_failed', 'خواندن پرونده‌های قدیمی ناموفق بود؛ پیش‌نمایش متوقف شد.' );
		}

		$mapping_rows = $wpdb->get_results(
			"SELECT customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} ORDER BY id ASC"
		);
		if ( ! is_array( $mapping_rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_migration_mapping_read_failed', 'خواندن نگاشت‌های حساب ناموفق بود؛ پیش‌نمایش متوقف شد.' );
		}

		$legacy_user_counts = array();
		foreach ( $legacy_rows as $legacy_row ) {
			$user_id = absint( $legacy_row->wp_user_id );
			$legacy_user_counts[ $user_id ] = isset( $legacy_user_counts[ $user_id ] ) ? $legacy_user_counts[ $user_id ] + 1 : 1;
		}

		$mappings_by_user = array();
		$mappings_by_customer = array();
		foreach ( $mapping_rows as $mapping ) {
			$user_id = absint( $mapping->wp_user_id );
			$customer_id = absint( $mapping->customer_id );
			$mappings_by_user[ $user_id ] = $mapping;
			$mappings_by_customer[ $customer_id ][] = $mapping;
		}

		$user_cache = array();
		$report = array(
			'total' => count( $legacy_rows ),
			'eligible' => 0,
			'orphaned' => 0,
			'conflicts' => 0,
			'skipped' => 0,
			'already_mapped' => 0,
			'rows' => array(),
		);

		foreach ( $legacy_rows as $legacy_row ) {
			$customer_id = absint( $legacy_row->id );
			$user_id = absint( $legacy_row->wp_user_id );
			$category = '';
			$reason = '';

			if ( ! $user_id ) {
				$category = 'conflicts';
				$reason = 'legacy_wp_user_id_is_zero_or_invalid';
			} elseif ( $user_id === $exempt_user_id ) {
				$category = 'skipped';
				$reason = 'explicit_legacy_admin_exemption';
			} elseif ( isset( $legacy_user_counts[ $user_id ] ) && 1 < $legacy_user_counts[ $user_id ] ) {
				$category = 'conflicts';
				$reason = 'duplicate_legacy_customer_for_wp_user';
			} else {
				if ( ! array_key_exists( $user_id, $user_cache ) ) {
					$user_cache[ $user_id ] = get_userdata( $user_id );
				}
				$wp_user_exists = (bool) $user_cache[ $user_id ];
				$mapping = isset( $mappings_by_user[ $user_id ] ) ? $mappings_by_user[ $user_id ] : false;
				$customer_mappings = isset( $mappings_by_customer[ $customer_id ] ) ? $mappings_by_customer[ $customer_id ] : array();
				$customer_has_other_active_mapping = false;
				$customer_has_any_mapping = ! empty( $customer_mappings );

				foreach ( $customer_mappings as $customer_mapping ) {
					if (
						'active' === (string) $customer_mapping->status
						&& (
							absint( $customer_mapping->active_customer_id ) !== $customer_id
							|| absint( $customer_mapping->active_wp_user_id ) !== absint( $customer_mapping->wp_user_id )
							|| absint( $customer_mapping->wp_user_id ) !== $user_id
						)
					) {
						$customer_has_other_active_mapping = true;
					}
				}

				if ( $customer_has_other_active_mapping ) {
					$category = 'conflicts';
					$reason = 'customer_has_inconsistent_or_different_active_mapping';
				} elseif ( $mapping ) {
					$mapping_is_exact_active = (
						'active' === (string) $mapping->status
						&& absint( $mapping->customer_id ) === $customer_id
						&& absint( $mapping->active_customer_id ) === $customer_id
						&& absint( $mapping->active_wp_user_id ) === $user_id
					);
					if ( $mapping_is_exact_active && $wp_user_exists ) {
						$category = 'already_mapped';
						$reason = 'matching_active_mapping_already_exists';
					} else {
						$category = 'conflicts';
						$reason = 'wp_user_mapping_is_historical_or_inconsistent_or_belongs_to_another_customer';
					}
				} elseif ( $customer_has_any_mapping ) {
					$category = 'conflicts';
					$reason = 'customer_has_existing_mapping_for_another_wp_user';
				} elseif ( ! $wp_user_exists ) {
					$category = 'orphaned';
					$reason = 'wordpress_user_missing_candidate_requires_review';
				} else {
					$category = 'eligible';
					$reason = 'wordpress_user_exists_and_no_mapping_conflict';
				}
			}

			$report[ $category ]++;
			$report['rows'][] = array(
				'customer_id' => $customer_id,
				'wp_user_id' => $user_id,
				'category' => $category,
				'reason' => $reason,
			);
		}

		return $report;
	}

	/**
	 * Display the explicit administrator exception and an on-demand read-only
	 * migration preview. No result is persisted between requests.
	 */
	public static function render_legacy_migration_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$exempt_user_id = absint( get_option( self::LEGACY_ADMIN_EXEMPT_USER_OPTION, 0 ) );
		$exempt_user = $exempt_user_id ? get_userdata( $exempt_user_id ) : false;
		$report = null;
		$report_error = null;
		if ( isset( $_POST['mtal_run_legacy_dry_run'] ) && '1' === (string) wp_unslash( $_POST['mtal_run_legacy_dry_run'] ) ) {
			check_admin_referer( 'mtal_customer_run_legacy_dry_run', 'mtal_customer_legacy_dry_run_nonce' );
			$report = self::get_legacy_migration_dry_run();
			if ( is_wp_error( $report ) ) {
				$report_error = $report->get_error_message();
				$report = null;
			}
		}
		if ( isset( $_GET['mtal_legacy_admin_saved'] ) && '1' === (string) wp_unslash( $_GET['mtal_legacy_admin_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>شناسه حساب استثنا ذخیره شد. هیچ حساب یا پرونده مشتری مهاجرت یا ویرایش نشده است.</p></div>';
		}

		echo '<div class="wrap"><h1>مهاجرت حساب‌های قدیمی</h1>';
		echo '<p>این بخش فقط حساب‌های قدیمی متصل به پرونده مشتری را بررسی می‌کند. نقش مدیرکل به‌تنهایی مبنای استثنا نیست.</p>';
		echo '<div class="notice notice-warning inline"><p><strong>شناسه استثنا:</strong> باید دقیقاً حساب مدیرکل موجود پیش از نصب موتور هویت MTAL باشد. سیستم از روی نام، ایمیل یا نقش حدس نمی‌زند.</p></div>';

		if ( $exempt_user_id && $exempt_user && user_can( $exempt_user, 'manage_options' ) ) {
			echo '<p>شناسه استثنای فعلی: <strong>' . esc_html( $exempt_user_id ) . '</strong> (حساب موجود و دارای دسترسی مدیرکل)</p>';
		} elseif ( $exempt_user_id ) {
			echo '<div class="notice notice-error inline"><p>شناسه ذخیره‌شده دیگر به یک حساب مدیرکل معتبر اشاره نمی‌کند؛ پیش‌نمایش مهاجرت متوقف خواهد شد.</p></div>';
		} else {
			echo '<p>هنوز حساب استثنا تعیین نشده است. پیش‌نمایش تا تعیین و اعتبارسنجی آن اجرا نمی‌شود.</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_customer_save_legacy_admin_exemption">';
		wp_nonce_field( 'mtal_customer_save_legacy_admin_exemption', 'mtal_customer_legacy_admin_nonce' );
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="mtal-legacy-admin-user-id">شناسه حساب مدیرکل استثنا</label></th><td>';
		echo '<input id="mtal-legacy-admin-user-id" name="legacy_admin_user_id" type="number" min="1" step="1" class="regular-text" value="' . esc_attr( $exempt_user_id ? $exempt_user_id : '' ) . '" required>';
		echo '<p class="description">شناسه عددی حساب WordPress (user ID). حساب باید در حال حاضر موجود و دارای دسترسی manage_options باشد.</p>';
		echo '</td></tr></tbody></table>';
		submit_button( 'ذخیره شناسه استثنا' );
		echo '</form>';

		echo '<hr><h2>پیش‌نمایش فقط‌خواندنی</h2><p>اجرای پیش‌نمایش فقط SELECT انجام می‌دهد؛ هیچ تنظیم، پرونده، حساب، نگاشت یا رویداد ممیزی ذخیره یا تغییر نمی‌کند. نتیجه فقط در همین درخواست نمایش داده می‌شود.</p>';
		echo '<form method="post" action="' . esc_url( add_query_arg( array( 'page' => 'mtal-customer-identity', 'tab' => 'migration' ), admin_url( 'admin.php' ) ) ) . '">';
		wp_nonce_field( 'mtal_customer_run_legacy_dry_run', 'mtal_customer_legacy_dry_run_nonce' );
		echo '<input type="hidden" name="mtal_run_legacy_dry_run" value="1">';
		submit_button( 'اجرای پیش‌نمایش فقط‌خواندنی', 'secondary', 'submit', false, ( $exempt_user_id && $exempt_user && user_can( $exempt_user, 'manage_options' ) ) ? array() : array( 'disabled' => 'disabled' ) );
		echo '</form>';

		if ( $report_error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $report_error ) . '</p></div>';
		}
		if ( is_array( $report ) ) {
			echo '<h3>خلاصه طبقه‌بندی</h3><table class="widefat striped"><thead><tr><th>کل</th><th>واجد شرایط</th><th>پرونده یتیمِ نیازمند بررسی</th><th>تعارض</th><th>مستثنا</th><th>از قبل نگاشت‌شده</th></tr></thead><tbody><tr>';
			foreach ( array( 'total', 'eligible', 'orphaned', 'conflicts', 'skipped', 'already_mapped' ) as $key ) {
				echo '<td>' . esc_html( $report[ $key ] ) . '</td>';
			}
			echo '</tr></tbody></table>';
			echo '<h3>جزئیات پرونده‌ها</h3><p>فقط شناسه‌ها و کد علت نمایش داده می‌شوند؛ نام، ایمیل و شماره موبایل خوانده یا نمایش داده نمی‌شود.</p>';
			echo '<table class="widefat striped"><thead><tr><th>شناسه پرونده</th><th>شناسه حساب WordPress</th><th>طبقه‌بندی</th><th>علت</th></tr></thead><tbody>';
			$visible_rows = array_slice( $report['rows'], 0, 200 );
			foreach ( $visible_rows as $row ) {
				echo '<tr><td>' . esc_html( $row['customer_id'] ) . '</td><td>' . esc_html( $row['wp_user_id'] ) . '</td><td>' . esc_html( $row['category'] ) . '</td><td><code>' . esc_html( $row['reason'] ) . '</code></td></tr>';
			}
			if ( empty( $visible_rows ) ) {
				echo '<tr><td colspan="4">پرونده قدیمی متصل به حسابی برای بررسی پیدا نشد.</td></tr>';
			}
			echo '</tbody></table>';
			if ( 200 < count( $report['rows'] ) ) {
				echo '<p>برای جلوگیری از صفحه بسیار طولانی، فقط ۲۰۰ ردیف نخست نمایش داده شده است؛ شمارش خلاصه شامل همه ردیف‌هاست.</p>';
			}
		}

		echo '<p><strong>محدوده این مرحله:</strong> این گزارش هیچ مهاجرت واقعی اجرا نمی‌کند. اجرای واقعی باید در مرحله‌ای جداگانه، پس از بررسی نتیجه و تأیید مستقل انجام شود.</p>';
		echo '</div>';
	}

	public static function render_audit_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه مشاهده گزارش هویت مشتری را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::audit_table_name() . ' ORDER BY id DESC LIMIT 100' );
		echo '<div class="wrap"><h1>گزارش رویدادهای هویت مشتری</h1><p>این گزارش شامل شناسه‌ها و نتیجه عملیات است؛ شماره تلفن، رمز و کد تأیید در آن ذخیره نمی‌شود.</p>';
		echo '<table class="widefat striped"><thead><tr><th>زمان (UTC)</th><th>رویداد</th><th>عامل</th><th>نقش عامل</th><th>پروفایل</th><th>حساب هدف</th><th>نتیجه</th><th>جزئیات</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="8">هنوز رویدادی ثبت نشده است.</td></tr>';
		} else {
			foreach ( $rows as $row ) {
				echo '<tr><td>' . esc_html( $row->created_at ) . '</td><td>' . esc_html( $row->event_type ) . '</td><td>' . esc_html( absint( $row->actor_user_id ) ) . '</td><td>' . esc_html( $row->actor_role ) . '</td><td>' . esc_html( absint( $row->customer_id ) ) . '</td><td>' . esc_html( absint( $row->target_user_id ) ) . '</td><td>' . esc_html( $row->outcome ) . '</td><td><code>' . esc_html( $row->details_json ) . '</code></td></tr>';
			}
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Link a customer only after the configured identity provider confirms
	 * that this exact mobile belongs to the currently authenticated user.
	 *
	 * @return object|WP_Error|false
	 */
	public static function link_current_verified_user( $user_id, $verified_phone = null ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || ! class_exists( 'MTAL_Integration' ) ) {
			return false;
		}
		if ( null === $verified_phone ) {
			$verified_phone = MTAL_Integration::get_verified_mobile( $user_id );
			if ( is_wp_error( $verified_phone ) ) {
				return $verified_phone;
			}
		}
		$phone = self::normalize_phone( $verified_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'phone' => $phone, 'wp_user_id' => $user_id ) );
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		try {
			return self::link_current_verified_user_locked( $user_id, $phone );
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	/**
	 * Complete provider-verified linking while holding the same phone lock used
	 * by manager-created customer records.
	 */
	private static function link_current_verified_user_locked( $user_id, $phone ) {
		global $wpdb;
		$existing_user_record = self::get_by_user_id( $user_id );
		if ( $existing_user_record && $phone !== (string) $existing_user_record->phone ) {
			self::record_audit_event( 'verified_phone_change_blocked', $existing_user_record->id, $user_id, 'blocked', array( 'reason' => 'controlled_phone_change_required' ) );
			return new WP_Error(
				'mtal_customer_phone_change_requires_review',
				'شماره تأییدشده حساب تغییر کرده است؛ اتصال سوابق قبلی به شماره جدید نیازمند بررسی و تأیید جداگانه است.'
			);
		}

		$customer = self::get_by_phone( $phone );
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		if ( $customer && ! empty( $customer->wp_user_id ) && absint( $customer->wp_user_id ) !== $user_id ) {
			self::record_audit_event( 'verified_phone_conflict', $customer->id, $user_id, 'blocked', array( 'reason' => 'phone_linked_to_different_user' ) );
			return new WP_Error( 'mtal_customer_already_linked', 'این شماره قبلاً به حساب کاربری دیگری متصل شده است.' );
		}
		if ( $customer && ! empty( $customer->wp_user_id ) && ! get_userdata( absint( $customer->wp_user_id ) ) ) {
			return new WP_Error( 'mtal_customer_linked_user_missing', 'پروفایل مشتری به حسابی متصل است که دیگر در دسترس نیست.' );
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'mtal_customer_user_missing', 'حساب کاربری برای اتصال پیدا نشد.' );
		}
		$first_name = sanitize_text_field( (string) get_user_meta( $user_id, 'first_name', true ) );
		$last_name = sanitize_text_field( (string) get_user_meta( $user_id, 'last_name', true ) );
		$now = current_time( 'mysql', true );

		if ( ! $customer ) {
			$inserted = $wpdb->insert(
				self::table_name(),
				array(
					'phone' => $phone,
					'wp_user_id' => $user_id,
					'first_name' => $first_name,
					'last_name' => $last_name,
					'email' => sanitize_email( $user->user_email ),
					'phone_verified_at' => $now,
					'created_via' => 'verified_account',
					'created_by' => 0,
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				$customer = self::get_by_phone( $phone );
				if ( ! $customer ) {
					self::record_audit_event( 'verified_identity_link_failed', 0, $user_id, 'failed', array( 'reason' => 'registry_insert_failed' ) );
					return new WP_Error( 'mtal_customer_link_failed', 'ایجاد پروفایل مشتری انجام نشد.' );
				}
			} else {
				$customer = self::get_by_phone( $phone );
			}
		} else {
			$updates = array(
				'wp_user_id' => $user_id,
				'phone_verified_at' => $now,
				'updated_at' => $now,
			);
			if ( '' === (string) $customer->first_name && '' !== $first_name ) {
				$updates['first_name'] = $first_name;
			}
			if ( '' === (string) $customer->last_name && '' !== $last_name ) {
				$updates['last_name'] = $last_name;
			}
			if ( '' === (string) $customer->email && is_email( $user->user_email ) ) {
				$updates['email'] = sanitize_email( $user->user_email );
			}
			$updated = $wpdb->update( self::table_name(), $updates, array( 'id' => absint( $customer->id ), 'wp_user_id' => null ) );
			$latest_customer = self::get_by_phone( $phone );
			if ( false === $updated || ( 0 === $updated && ( ! $latest_customer || absint( $latest_customer->wp_user_id ) !== $user_id ) ) ) {
				return new WP_Error( 'mtal_customer_link_failed', 'اتصال پروفایل مشتری به حساب تأییدشده انجام نشد یا هم‌زمان به حساب دیگری متصل شده است.' );
			}
			$customer = $latest_customer;
		}
		if ( ! $customer || absint( $customer->wp_user_id ) !== $user_id ) {
			self::record_audit_event( 'verified_phone_conflict', is_object( $customer ) ? $customer->id : 0, $user_id, 'blocked', array( 'reason' => 'concurrent_registry_link_conflict' ) );
			return new WP_Error( 'mtal_customer_already_linked', 'اتصال شماره در یک عملیات هم‌زمان به حساب دیگری انجام شده است.' );
		}
		$mapping_result = self::ensure_active_account_mapping( $customer->id, $user_id, 0, 'identity_provider_verified' );
		if ( is_wp_error( $mapping_result ) ) {
			self::record_audit_event( 'verified_account_mapping_failed', $customer->id, $user_id, 'failed', array( 'reason' => $mapping_result->get_error_code() ) );
			return $mapping_result;
		}
		$customer = self::get_customer( $customer->id );
		self::record_audit_event( 'verified_identity_linked', $customer->id, $user_id, 'success', array( 'source' => 'identity_provider' ) );
		self::sync_missing_user_profile_fields( $user_id, $customer );
		return $customer;
	}

	/**
	 * After identity linking, fill only empty account fields from the canonical
	 * customer profile. Existing user-entered values are preserved.
	 */
	private static function sync_missing_user_profile_fields( $user_id, $customer ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || ! is_object( $customer ) ) {
			return;
		}
		$first_name = sanitize_text_field( (string) $customer->first_name );
		$last_name = sanitize_text_field( (string) $customer->last_name );
		$email = sanitize_email( (string) $customer->email );
		$verified_phone = sanitize_text_field( (string) $customer->phone );

		$meta_map = array(
			'first_name' => $first_name,
			'last_name' => $last_name,
			'billing_first_name' => $first_name,
			'billing_last_name' => $last_name,
			'billing_email' => $email,
			'billing_phone' => $verified_phone,
		);
		foreach ( $meta_map as $key => $value ) {
			if ( '' !== $value && '' === (string) get_user_meta( $user_id, $key, true ) ) {
				update_user_meta( $user_id, $key, $value );
			}
		}
	}

	public static function handle_user_login( $user_login, $user ) {
		// MTAL Account owns identity proof in OTP mode; legacy provider metadata is not proof.
		if ( class_exists( 'MTAL_Account_Auth' ) && MTAL_Account_Auth::is_active() ) {
			return;
		}
		if ( $user instanceof WP_User ) {
			self::link_current_verified_user( $user->ID );
		}
	}

	/**
	 * Preserve the MTAL customer relation and audit WordPress account deletion.
	 * Historical/manual records remain attached to the existing registry row.
	 */
	public static function audit_user_deletion( $user_id, $reassign = null, $user = null ) {
		$user_id = absint( $user_id );
		$customer = self::get_by_user_id( $user_id );
		if ( ! $user_id || ! $customer || ! class_exists( 'MTAL_Customer_Identity_Operations' ) ) { return; }
		$operation_id = MTAL_Customer_Identity_Operations::new_operation_id();
		$actor = get_current_user_id();
		$hash = MTAL_Customer_Identity_Operations::create_request_hash( 'wordpress_account_delete', array( 'customer_id' => absint( $customer->id ), 'wp_user_id' => $user_id, 'actor_user_id' => absint( $actor ) ) );
		if ( is_wp_error( $hash ) ) {
			wp_die( esc_html__( 'ثبت امن عملیات حذف حساب مشتری ممکن نشد؛ حذف حساب متوقف شد.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
		}
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'operation_id' => $operation_id, 'phone' => (string) $customer->phone, 'customer_id' => absint( $customer->id ), 'wp_user_id' => $user_id ) );
		if ( is_wp_error( $locks ) ) {
			self::record_audit_event( 'customer_account_delete_journal_failed', $customer->id, $user_id, 'failed', array( 'reason' => $locks->get_error_code() ) );
			wp_die( esc_html__( 'قفل امن عملیات حذف حساب مشتری در دسترس نیست؛ حذف حساب متوقف شد.', 'mtal-persian-calendar' ), '', array( 'response' => 409 ) );
		}
		$started = MTAL_Customer_Identity_Operations::begin_operation( $operation_id, 'wordpress_account_delete', $hash, $actor, absint( $customer->id ), $user_id );
		if ( is_wp_error( $started ) ) {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
			self::record_audit_event( 'customer_account_delete_journal_failed', $customer->id, $user_id, 'failed', array( 'reason' => $started->get_error_code() ) );
			wp_die( esc_html__( 'ثبت Journal حذف حساب مشتری ممکن نشد؛ حذف حساب متوقف شد.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
		}
		$checkpoint = MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'started', array( 'customer_id' => absint( $customer->id ), 'wp_user_id' => $user_id ) );
		$audit = ! is_wp_error( $checkpoint ) && self::record_audit_event( 'customer_account_deletion_requested', $customer->id, $user_id, 'pending', array( 'reason' => 'wordpress_user_deletion' ), $operation_id );
		if ( ! $audit ) {
			MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => absint( $customer->id ), 'wp_user_id' => $user_id ), is_wp_error( $checkpoint ) ? $checkpoint->get_error_code() : 'deletion_request_audit_failed' );
		}
		self::$pending_account_deletions[ $user_id ] = array( 'operation_id' => $operation_id, 'customer_id' => absint( $customer->id ), 'locks' => $locks );
	}

	/** Finalize MTAL mapping after WordPress has irreversibly deleted the account. */
public static function finalize_deleted_account_mapping( $customer_id, $user_id, $operation_id ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$user_id = absint( $user_id );
		if ( ! $customer_id || ! $user_id || get_userdata( $user_id ) ) {
			return new WP_Error( 'mtal_customer_delete_not_confirmed', 'حذف حساب WordPress قابل تأیید نیست؛ تغییر نگاشت متوقف شد.' );
		}
		$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
		if ( is_wp_error( $operation ) || ! $operation || 'wordpress_account_delete' !== $operation->operation_type || absint( $operation->customer_id ) !== $customer_id || absint( $operation->wp_user_id ) !== $user_id || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
			return new WP_Error( 'mtal_customer_delete_operation_invalid', 'Journal حذف حساب با پرونده و حساب تطبیق ندارد.' );
		}
		$required = array( self::table_name(), self::accounts_table_name(), self::audit_table_name(), MTAL_Customer_Identity_Operations::table_name() );
		$transaction = MTAL_Customer_Identity_Operations::begin_transaction( $required );
		if ( is_wp_error( $transaction ) ) {
			MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id ), $transaction->get_error_code() );
			return $transaction;
		}
		$accounts = self::accounts_table_name();
		$mapping = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$accounts} WHERE customer_id = %d AND wp_user_id = %d LIMIT 1", $customer_id, $user_id ) );
		$customer = self::get_customer( $customer_id );
		$legacy_only = ! $mapping && $customer && absint( $customer->wp_user_id ) === $user_id;
		if ( ! $customer || ( ! $mapping && ! $legacy_only ) || ( $mapping && ! in_array( $mapping->status, array( 'active', 'deleted' ), true ) )
			|| ( $mapping && 'active' === $mapping->status && ( absint( $mapping->active_customer_id ) !== $customer_id || absint( $mapping->active_wp_user_id ) !== $user_id ) )
			|| ( $mapping && 'deleted' === $mapping->status && ( ! empty( $mapping->active_customer_id ) || ! empty( $mapping->active_wp_user_id ) ) )
			|| ( ! empty( $customer->wp_user_id ) && absint( $customer->wp_user_id ) !== $user_id ) ) {
			MTAL_Customer_Identity_Operations::rollback_transaction();
			MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id ), 'deletion_mapping_conflict' );
			return new WP_Error( 'mtal_customer_delete_mapping_conflict', 'وضعیت Mapping یا mirror با حذف حساب سازگار نیست؛ عملیات باز ماند.' );
		}
		$now = current_time( 'mysql', true );
		if ( $mapping && 'active' === $mapping->status ) {
			$changed = $wpdb->update( $accounts, array( 'status' => 'deleted', 'active_customer_id' => null, 'active_wp_user_id' => null, 'unlinked_at' => $now, 'updated_at' => $now, 'reason' => 'wordpress_user_deleted' ), array( 'id' => absint( $mapping->id ), 'status' => 'active', 'active_customer_id' => $customer_id, 'active_wp_user_id' => $user_id ) );
			if ( false === $changed || 1 !== (int) $changed ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id ), 'deletion_mapping_update_failed' );
				return new WP_Error( 'mtal_customer_delete_mapping_update_failed', 'ثبت وضعیت تاریخی نگاشت حساب انجام نشد.' );
			}
		}
		if ( ! empty( $customer->wp_user_id ) ) {
			$mirror = $wpdb->update( self::table_name(), array( 'wp_user_id' => null, 'updated_at' => $now ), array( 'id' => $customer_id, 'wp_user_id' => $user_id ) );
			if ( false === $mirror ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id ), 'deletion_mirror_clear_failed' );
				return new WP_Error( 'mtal_customer_delete_mirror_clear_failed', 'پاک‌کردن mirror انجام نشد؛ عملیات باز ماند.' );
			}
		}
		$latest = self::get_customer( $customer_id );
		if ( ! $latest || ! empty( $latest->wp_user_id ) ) {
			MTAL_Customer_Identity_Operations::rollback_transaction();
			MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id ), 'deletion_final_state_mismatch' );
			return new WP_Error( 'mtal_customer_delete_final_state_mismatch', 'وضعیت نهایی mirror تأیید نشد.' );
		}
		$audit = self::record_audit_event( 'customer_account_deleted', $customer_id, $user_id, 'success', array( 'reason' => 'wordpress_user_deleted', 'legacy_mirror_cleared' => true, 'mapping_history_exists' => ! $legacy_only ), $operation_id );
		if ( ! $audit ) {
			MTAL_Customer_Identity_Operations::rollback_transaction();
			MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id ), 'deletion_audit_failed' );
			return new WP_Error( 'mtal_customer_delete_audit_failed', 'ثبت Audit حذف انجام نشد؛ عملیات باز ماند.' );
		}
		$journal = MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'succeeded', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id, 'outcome' => 'deleted' ) );
		if ( is_wp_error( $journal ) ) { MTAL_Customer_Identity_Operations::rollback_transaction(); return $journal; }
		$commit = MTAL_Customer_Identity_Operations::commit_transaction();
		return is_wp_error( $commit ) ? $commit : true;
	}

	public static function handle_user_deleted( $user_id, $reassign = null, $user = null ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || empty( self::$pending_account_deletions[ $user_id ] ) ) { return; }
		$pending = self::$pending_account_deletions[ $user_id ];
		unset( self::$pending_account_deletions[ $user_id ] );
		try {
			$result = self::finalize_deleted_account_mapping( $pending['customer_id'], $user_id, $pending['operation_id'] );
			if ( is_wp_error( $result ) ) {
				self::record_audit_event( 'customer_account_delete_recovery_required', $pending['customer_id'], $user_id, 'partial', array( 'reason' => $result->get_error_code() ), $pending['operation_id'] );
			}
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $pending['locks'] );
		}
	}

public static function ajax_lookup() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) ) {
			wp_send_json_error( array( 'message' => 'اجازه جست‌وجوی اطلاعات مشتری را ندارید.' ), 403 );
		}
		check_ajax_referer( 'mtal_customer_lookup', 'nonce' );
		$suite_id = isset( $_POST['suite_id'] ) ? absint( wp_unslash( $_POST['suite_id'] ) ) : 0;
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'ابتدا یک سوئیت معتبر انتخاب کنید.' ), 400 );
		}
		if ( ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'شما اجازه مدیریت مشتریان این سوئیت را ندارید.' ), 403 );
		}
		$raw_phone = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$phone = self::normalize_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			wp_send_json_error( array( 'message' => $phone->get_error_message() ), 400 );
		}

		$not_found_response = array(
			'found' => false,
			'message' => 'در سوئیت‌های تحت مدیریت شما سابقه‌ای برای این شماره پیدا نشد؛ اطلاعات موردنیاز را وارد کنید.',
		);
		$customer = self::get_by_phone( $phone );
		if ( is_wp_error( $customer ) ) {
			wp_send_json_error( array( 'message' => $customer->get_error_message() ), 400 );
		}
		if ( ! $customer ) {
			wp_send_json_success( $not_found_response );
		}

		$history = class_exists( 'MTAL_Manual_Booking_Repository' )
			? MTAL_Manual_Booking_Repository::get_customer_history( absint( $customer->id ), $suite_id )
			: array( 'manual_bookings' => array(), 'historical_records' => array() );
		$history_summary = array( 'manual_bookings' => array(), 'historical_records' => array(), 'online_orders' => array() );

		$online_orders = array();
		if ( function_exists( 'wc_get_orders' ) ) {
			$online_orders = wc_get_orders( array(
				'limit' => 20,
				'status' => 'any',
				'orderby' => 'date',
				'order' => 'DESC',
				'meta_query' => array(
					'relation' => 'AND',
					array( 'key' => '_mtal_customer_id', 'value' => absint( $customer->id ), 'compare' => '=' ),
					array( 'key' => '_mtal_booking_suite_id', 'value' => $suite_id, 'compare' => '=' ),
				),
			) );
		}

		/*
		 * A manager may resolve a customer's identity only after that customer
		 * has a booking or historical stay in at least one suite assigned to
		 * the current manager. Keep the selected-suite history summary scoped
		 * to the selected suite; this broader check only authorizes identity
		 * disclosure within the manager's own portfolio.
		 */
		if ( ! current_user_can( 'manage_options' ) ) {
			$assigned_suite_ids = array_values( array_unique( array_filter( array_map( 'absint', MTAL_Suite_Registry::get_assigned_suite_ids() ) ) ) );
			$has_portfolio_record = false;
			if ( ! empty( $assigned_suite_ids ) && class_exists( 'MTAL_Manual_Booking_Repository' ) ) {
				global $wpdb;
				$placeholders = implode( ',', array_fill( 0, count( $assigned_suite_ids ), '%d' ) );
				$manual_sql = $wpdb->prepare(
					'SELECT id FROM ' . MTAL_Manual_Booking_Repository::table_name() . ' WHERE customer_id = %d AND suite_id IN (' . $placeholders . ') LIMIT 1',
					array_merge( array( absint( $customer->id ) ), $assigned_suite_ids )
				);
				$history_sql = $wpdb->prepare(
					'SELECT id FROM ' . MTAL_Manual_Booking_Repository::history_table_name() . ' WHERE customer_id = %d AND suite_id IN (' . $placeholders . ') LIMIT 1',
					array_merge( array( absint( $customer->id ) ), $assigned_suite_ids )
				);
				$has_portfolio_record = (bool) $wpdb->get_var( $manual_sql ) || (bool) $wpdb->get_var( $history_sql );
			}
			if ( ! $has_portfolio_record && function_exists( 'wc_get_orders' ) && ! empty( $assigned_suite_ids ) ) {
				$portfolio_orders = wc_get_orders( array(
					'limit' => 1,
					'status' => 'any',
					'return' => 'ids',
					'meta_query' => array(
						'relation' => 'AND',
						array( 'key' => '_mtal_customer_id', 'value' => absint( $customer->id ), 'compare' => '=' ),
						array( 'key' => '_mtal_booking_suite_id', 'value' => $assigned_suite_ids, 'compare' => 'IN' ),
					),
				) );
				$has_portfolio_record = ! empty( $portfolio_orders );
			}
			if ( ! $has_portfolio_record ) {
				wp_send_json_success( $not_found_response );
			}
		}

		foreach ( (array) ( $history['manual_bookings'] ?? array() ) as $booking ) {
			$history_summary['manual_bookings'][] = array(
				'id' => absint( $booking->id ),
				'check_in' => (string) $booking->check_in,
				'check_out' => (string) $booking->check_out,
				'guests' => absint( $booking->guests ),
			);
		}
		foreach ( (array) $online_orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$history_summary['online_orders'][] = array(
				'number' => (string) $order->get_order_number(),
				'check_in' => (string) $order->get_meta( '_mtal_booking_check_in' ),
				'check_out' => (string) $order->get_meta( '_mtal_booking_check_out' ),
				'guests' => absint( $order->get_meta( '_mtal_booking_guests' ) ),
				'status' => sanitize_key( $order->get_status() ),
			);
		}
		foreach ( (array) ( $history['historical_records'] ?? array() ) as $stay ) {
			$history_summary['historical_records'][] = array(
				'id' => absint( $stay->id ),
				'check_in' => (string) $stay->check_in,
				'check_out' => (string) $stay->check_out,
				'guests' => absint( $stay->guests ),
			);
		}
		wp_send_json_success(
			array(
				'found' => true,
				'customer' => array(
					'first_name' => (string) $customer->first_name,
					'last_name' => (string) $customer->last_name,
					'account_linked' => ! empty( $customer->wp_user_id ),
					'history' => $history_summary,
				),
			)
		);
	}
}

MTAL_Customer_Registry::init();
