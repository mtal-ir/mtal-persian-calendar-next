<?php
/**
 * Read-only preflight and administrator-only reconciliation of legacy links.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Transaction phase coordinator shared by the production reconciliation path
 * and deterministic failure-injection tests.
 */
final class MTAL_LMR_Atomic_Transaction {

	/**
	 * Execute the write protocol without retrying any failed phase.
	 *
	 * Required callbacks: begin, validate, insert_mapping, verify_mapping,
	 * record_audit, update_journal, commit, verify_commit, rollback,
	 * mark_failed and mark_recovery.
	 */
	public static function execute( $callbacks ) {
		$required = array( 'begin', 'validate', 'insert_mapping', 'verify_mapping', 'record_audit', 'update_journal', 'commit', 'verify_commit', 'rollback', 'mark_failed', 'mark_recovery' );
		foreach ( $required as $name ) {
			if ( ! isset( $callbacks[ $name ] ) || ! is_callable( $callbacks[ $name ] ) ) {
				return new WP_Error( 'mtal_lmr_transaction_callback_missing', 'یکی از مراحل تراکنش تطبیق تعریف نشده است.' );
			}
		}

		$begun = call_user_func( $callbacks['begin'] );
		if ( is_wp_error( $begun ) || true !== $begun ) {
			$error = is_wp_error( $begun ) ? $begun : new WP_Error( 'mtal_lmr_transaction_begin_failed', 'شروع تراکنش انجام نشد.' );
			call_user_func( $callbacks['mark_failed'], 'transaction_not_started', $error );
			return $error;
		}

		$mapping_id = 0;
		$phases = array(
			'validate' => 'validate',
			'insert_mapping' => 'insert_mapping',
			'verify_mapping' => 'verify_mapping',
			'record_audit' => 'record_audit',
			'update_journal' => 'update_journal',
		);
		foreach ( $phases as $phase => $callback_name ) {
			$result = call_user_func( $callbacks[ $callback_name ], $mapping_id );
			if ( 'insert_mapping' === $phase && is_array( $result ) && isset( $result['mapping_id'] ) ) {
				$mapping_id = absint( $result['mapping_id'] );
			}
			$failed = is_wp_error( $result ) || false === $result || ( 'insert_mapping' === $phase && ! $mapping_id );
			if ( $failed ) {
				$error = is_wp_error( $result ) ? $result : new WP_Error( 'mtal_lmr_' . $phase . '_failed', 'مرحله ' . $phase . ' انجام نشد.' );
				$rolled_back = call_user_func( $callbacks['rollback'] );
				if ( 'update_journal' === $phase || false === $rolled_back || is_wp_error( $rolled_back ) ) {
					call_user_func( $callbacks['mark_recovery'], $phase . '_failed', $error );
				} else {
					call_user_func( $callbacks['mark_failed'], $phase . '_failed', $error );
				}
				return $error;
			}
		}

		$committed = call_user_func( $callbacks['commit'] );
		if ( is_wp_error( $committed ) || true !== $committed ) {
			$error = is_wp_error( $committed ) ? $committed : new WP_Error( 'mtal_lmr_commit_uncertain', 'نتیجه Commit قطعی نیست.' );
			call_user_func( $callbacks['mark_recovery'], 'commit_uncertain', $error );
			return $error;
		}

		$verified = call_user_func( $callbacks['verify_commit'], $mapping_id );
		if ( is_wp_error( $verified ) || true !== $verified ) {
			$error = is_wp_error( $verified ) ? $verified : new WP_Error( 'mtal_lmr_post_commit_verification_failed', 'تأیید نهایی پس از Commit ناموفق بود.' );
			call_user_func( $callbacks['mark_recovery'], 'post_commit_verification_failed', $error );
			return $error;
		}

		return array( 'status' => 'COMMITTED', 'mapping_id' => $mapping_id );
	}
}

final class MTAL_Legacy_Mapping_Reconciliation {

	const OPERATION_TYPE = 'legacy_mapping_reconciliation';
	const AUDIT_EVENT = 'legacy_customer_account_reconciled';

	public static function init() {
		// The admin hub owns the UI and registers the authenticated handler.
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $table === $found;
	}

	/**
	 * Return a non-sensitive snapshot and classification for one legacy pair.
	 * This method performs SELECTs only and never writes an audit or journal.
	 */
	public static function preflight_pair( $customer_id, $wp_user_id ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$wp_user_id = absint( $wp_user_id );
		$customers = MTAL_Customer_Registry::table_name();
		$accounts = MTAL_Customer_Registry::accounts_table_name();
		$audit = MTAL_Customer_Registry::audit_table_name();

		if ( ! $customer_id || ! $wp_user_id || ! self::table_exists( $customers ) || ! self::table_exists( $accounts ) || ! self::table_exists( $audit ) ) {
			return new WP_Error( 'mtal_lmr_preflight_tables_unavailable', 'جدول یا شناسه لازم برای پیش‌بررسی در دسترس نیست.' );
		}

		$customer = $wpdb->get_row( $wpdb->prepare( "SELECT id, wp_user_id, phone_verified_at FROM {$customers} WHERE id = %d LIMIT 1", $customer_id ) );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_customer_lookup_failed', 'خواندن پرونده برای پیش‌بررسی ناموفق بود.' );
		}
		$user = get_userdata( $wp_user_id );
		$pointer_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$customers} WHERE wp_user_id = %d", $wp_user_id ) );
		if ( null === $pointer_count || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_pointer_lookup_failed', 'بررسی یکتایی Legacy pointer ناموفق بود.' );
		}
		$history = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id, linked_at, unlinked_at, linked_by, unlinked_by, reason, created_at, updated_at
			FROM {$accounts} WHERE customer_id = %d OR wp_user_id = %d ORDER BY id ASC",
			$customer_id,
			$wp_user_id
		), ARRAY_A );
		if ( ! is_array( $history ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_mapping_history_lookup_failed', 'خواندن تمام سوابق نگاشت ناموفق بود.' );
		}
		$audit_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT event_type, outcome, operation_id, created_at FROM {$audit}
			WHERE customer_id = %d OR target_user_id = %d ORDER BY id ASC",
			$customer_id,
			$wp_user_id
		), ARRAY_A );
		if ( ! is_array( $audit_rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_audit_lookup_failed', 'خواندن سوابق Audit ناموفق بود؛ بررسی دستی لازم است.' );
		}

		$roles = $user instanceof WP_User ? array_values( (array) $user->roles ) : array();
		sort( $roles, SORT_STRING );
		$matching_active = false;
		$mapping_conflict = false;
		if ( ! empty( $history ) ) {
			if ( 1 === count( $history ) ) {
				$row = $history[0];
				$matching_active = 'active' === $row['status']
					&& absint( $row['customer_id'] ) === $customer_id
					&& absint( $row['wp_user_id'] ) === $wp_user_id
					&& absint( $row['active_customer_id'] ) === $customer_id
					&& absint( $row['active_wp_user_id'] ) === $wp_user_id;
				$mapping_conflict = ! $matching_active;
			} else {
				$mapping_conflict = true;
			}
		}

		$audit_conflict = false;
		$has_legacy_verified_event = false;
		foreach ( $audit_rows as $event ) {
			if ( 'verified_identity_linked' === sanitize_key( $event['event_type'] ) ) {
				$has_legacy_verified_event = true;
			}
		}
		// An old "verified" event paired with an empty current proof timestamp is
		// a discrepancy requiring human review, never a basis to set OTP proof.
		if ( $customer && $has_legacy_verified_event && empty( $customer->phone_verified_at ) ) {
			$audit_conflict = true;
		}

		$facts = array(
			'customer_missing' => ! $customer,
			'account_missing' => ! $user,
			'pointer_mismatch' => $customer && absint( $customer->wp_user_id ) !== $wp_user_id,
			'duplicate_pointer' => (int) $pointer_count > 1,
			'mapping_conflict' => $mapping_conflict,
			'already_reconciled' => $matching_active,
			'audit_conflict' => $audit_conflict,
			'role_allowed' => $user instanceof WP_User
				&& MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( $roles, user_can( $user, 'manage_options' ) ),
		);
		$classification = MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( $facts );

		$snapshot = array(
			'customer_id' => $customer_id,
			'wp_user_id' => $wp_user_id,
			'registry_wp_user_id' => $customer ? absint( $customer->wp_user_id ) : 0,
			'phone_verified_at' => $customer ? (string) $customer->phone_verified_at : '',
			'roles' => $roles,
			'pointer_count' => (int) $pointer_count,
			'mapping_history' => $history,
			'audit_history' => $audit_rows,
		);
		$fingerprint = hash( 'sha256', wp_json_encode( $snapshot ) );

		return array(
			'customer_id' => $customer_id,
			'wp_user_id' => $wp_user_id,
			'status' => $classification['status'],
			'reason' => $classification['reason'],
			'fingerprint' => $fingerprint,
			'phone_verified' => $customer && ! empty( $customer->phone_verified_at ),
			'proof_timestamp' => $customer ? (string) $customer->phone_verified_at : '',
			'role' => implode( ', ', $roles ),
		);
	}

	/** Read-only classification of all Registry rows carrying a legacy pointer. */
	public static function preflight_all() {
		global $wpdb;
		$table = MTAL_Customer_Registry::table_name();
		if ( ! self::table_exists( $table ) ) {
			return new WP_Error( 'mtal_lmr_registry_unavailable', 'جدول پرونده‌های مشتری در دسترس نیست.' );
		}
		$legacy = $wpdb->get_results( "SELECT id, wp_user_id FROM {$table} WHERE wp_user_id IS NOT NULL ORDER BY id ASC" );
		if ( ! is_array( $legacy ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_legacy_list_failed', 'فهرست Legacy pointerها قابل خواندن نیست.' );
		}
		$rows = array();
		foreach ( $legacy as $item ) {
			$check = self::preflight_pair( absint( $item->id ), absint( $item->wp_user_id ) );
			if ( is_wp_error( $check ) ) {
				$rows[] = array(
					'customer_id' => absint( $item->id ),
					'wp_user_id' => absint( $item->wp_user_id ),
					'status' => 'MANUAL_REVIEW',
					'reason' => $check->get_error_code(),
					'fingerprint' => '',
					'phone_verified' => false,
					'role' => '',
				);
			} else {
				$rows[] = $check;
			}
		}
		return $rows;
	}

	/**
	 * Execute one explicitly approved pair. Legacy Registry fields are read-only:
	 * the only domain write is the new active mapping row.
	 */
	public static function reconcile( $customer_id, $wp_user_id, $fingerprint, $reason, $operation_id, $actor ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$wp_user_id = absint( $wp_user_id );
		$actor = absint( $actor );
		$reason = sanitize_textarea_field( (string) $reason );
		$reason = substr( trim( $reason ), 0, 191 );
		$operation_id = strtolower( trim( (string) $operation_id ) );
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! $actor || $actor !== get_current_user_id() ) {
			return new WP_Error( 'mtal_lmr_forbidden', 'فقط مدیرکل جاری مجاز به اجرای تطبیق Legacy است.' );
		}
		if ( ! $customer_id || ! $wp_user_id || ! preg_match( '/^[a-f0-9]{64}$/', (string) $fingerprint )
			|| strlen( $reason ) < 10
			|| ! MTAL_Customer_Account_Mapping_Policy::is_safe_reconciliation_reason( $reason )
			|| ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $operation_id ) ) {
			return new WP_Error( 'mtal_lmr_input_invalid', 'شناسه‌ها، دلیل، اثرانگشت یا شناسه عملیات معتبر نیستند.' );
		}

		$locks = MTAL_Customer_Identity_Operations::acquire_locks(
			array( 'operation_id' => $operation_id, 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id )
		);
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}

		try {
			$current = self::preflight_pair( $customer_id, $wp_user_id );
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			if ( 'ALREADY_RECONCILED' === $current['status'] ) {
				return array( 'status' => 'ALREADY_RECONCILED', 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id );
			}
			if ( 'READY' !== $current['status'] ) {
				return new WP_Error( 'mtal_lmr_not_ready', 'نتیجه پیش‌بررسی اجازه اجرا نمی‌دهد: ' . $current['reason'] );
			}
			if ( ! hash_equals( $current['fingerprint'], (string) $fingerprint ) ) {
				return new WP_Error( 'mtal_lmr_data_changed', 'اطلاعات از زمان پیش‌بررسی تغییر کرده است؛ پیش‌بررسی تازه لازم است.' );
			}

			$request_hash = MTAL_Customer_Identity_Operations::create_request_hash(
				self::OPERATION_TYPE,
				array(
					'customer_id' => $customer_id,
					'wp_user_id' => $wp_user_id,
					'fingerprint' => $fingerprint,
					'reason' => $reason,
					'actor_user_id' => $actor,
				)
			);
			if ( is_wp_error( $request_hash ) ) {
				return $request_hash;
			}
			$started = MTAL_Customer_Identity_Operations::begin_operation(
				$operation_id,
				self::OPERATION_TYPE,
				$request_hash,
				$actor,
				$customer_id,
				$wp_user_id
			);
			if ( is_wp_error( $started ) ) {
				return $started;
			}
			if ( ! $started['created'] ) {
				$prior = $started['operation'];
				if ( 'succeeded' === $prior->status ) {
					return new WP_Error( 'mtal_lmr_succeeded_mapping_missing', 'Journal موفق است اما Preflight نگاشت فعال را پیدا نکرد؛ بررسی دستی لازم است.' );
				}
				return new WP_Error( 'mtal_lmr_recovery_required', 'این شناسه عملیات قبلاً آغاز شده اما نتیجه قطعی ندارد؛ اجرای مجدد خودکار ممنوع است.' );
			}

			$tables = array(
				MTAL_Customer_Registry::table_name(),
				MTAL_Customer_Registry::accounts_table_name(),
				MTAL_Customer_Registry::audit_table_name(),
				MTAL_Customer_Identity_Operations::table_name(),
			);
			$customers_table = MTAL_Customer_Registry::table_name();
			$accounts_table = MTAL_Customer_Registry::accounts_table_name();
			$audit_table = MTAL_Customer_Registry::audit_table_name();
			$usermeta_table = $wpdb->usermeta;
			$capabilities_key = $wpdb->prefix . 'capabilities';
			$proof_timestamp = (string) $current['proof_timestamp'];

			$transaction_result = MTAL_LMR_Atomic_Transaction::execute(
				array(
					'begin' => static function () use ( $tables ) {
						return MTAL_Customer_Identity_Operations::begin_transaction( $tables );
					},
					'validate' => static function () use ( $wpdb, $customer_id, $wp_user_id, $fingerprint, $proof_timestamp, $customers_table, $accounts_table, $audit_table, $usermeta_table, $capabilities_key ) {
						$locked_customer = $wpdb->get_row( $wpdb->prepare(
							"SELECT id, wp_user_id, phone_verified_at FROM {$customers_table} WHERE id = %d FOR UPDATE",
							$customer_id
						) );
						$customer_lookup_failed = ! empty( $wpdb->last_error );

						$capabilities_value = $wpdb->get_var( $wpdb->prepare(
							"SELECT meta_value FROM {$usermeta_table} WHERE user_id = %d AND meta_key = %s LIMIT 1 FOR UPDATE",
							$wp_user_id,
							$capabilities_key
						) );
						$capabilities_lookup_failed = ! empty( $wpdb->last_error ) || null === $capabilities_value;

						$pointer_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id FROM {$customers_table} WHERE wp_user_id = %d FOR UPDATE",
							$wp_user_id
						) );
						$pointer_lookup_failed = ! is_array( $pointer_rows ) || ! empty( $wpdb->last_error );

						$customer_mapping_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE customer_id = %d FOR UPDATE",
							$customer_id
						) );
						$customer_mapping_lookup_failed = ! is_array( $customer_mapping_rows ) || ! empty( $wpdb->last_error );
						$user_mapping_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE wp_user_id = %d FOR UPDATE",
							$wp_user_id
						) );
						$user_mapping_lookup_failed = ! is_array( $user_mapping_rows ) || ! empty( $wpdb->last_error );

						$customer_audit_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id FROM {$audit_table} WHERE customer_id = %d FOR UPDATE",
							$customer_id
						) );
						$customer_audit_lookup_failed = ! is_array( $customer_audit_rows ) || ! empty( $wpdb->last_error );
						$user_audit_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id FROM {$audit_table} WHERE target_user_id = %d FOR UPDATE",
							$wp_user_id
						) );
						$user_audit_lookup_failed = ! is_array( $user_audit_rows ) || ! empty( $wpdb->last_error );

						if ( function_exists( 'clean_user_cache' ) ) {
							clean_user_cache( $wp_user_id );
						}
						$locked_user = get_userdata( $wp_user_id );

						$lookup_failed = $customer_lookup_failed || $capabilities_lookup_failed
							|| $pointer_lookup_failed || $customer_mapping_lookup_failed || $user_mapping_lookup_failed
							|| $customer_audit_lookup_failed || $user_audit_lookup_failed;
						if ( $lookup_failed || ! $locked_customer || absint( $locked_customer->wp_user_id ) !== $wp_user_id
							|| ! $locked_user || 1 !== count( $pointer_rows )
							|| ! empty( $customer_mapping_rows ) || ! empty( $user_mapping_rows ) ) {
							return new WP_Error( 'mtal_lmr_locked_preflight_conflict', 'وضعیت زوج یا حساب پس از قفل با پیش‌بررسی سازگار نیست.' );
						}

						$locked_preflight = self::preflight_pair( $customer_id, $wp_user_id );
						if ( is_wp_error( $locked_preflight ) || 'READY' !== $locked_preflight['status']
							|| ! hash_equals( (string) $fingerprint, (string) $locked_preflight['fingerprint'] )
							|| (string) $locked_customer->phone_verified_at !== $proof_timestamp ) {
							return new WP_Error( 'mtal_lmr_locked_snapshot_changed', 'نقش، Legacy pointer، سوابق Mapping/Audit یا وضعیت OTP از زمان پیش‌بررسی تغییر کرده است.' );
						}
						return true;
					},
					'insert_mapping' => static function () use ( $wpdb, $accounts_table, $customer_id, $wp_user_id, $actor, $reason ) {
						$now = current_time( 'mysql', true );
						$inserted = $wpdb->insert(
							$accounts_table,
							array(
								'customer_id' => $customer_id,
								'wp_user_id' => $wp_user_id,
								'status' => 'active',
								'active_customer_id' => $customer_id,
								'active_wp_user_id' => $wp_user_id,
								'linked_at' => $now,
								'unlinked_at' => null,
								'linked_by' => $actor,
								'unlinked_by' => 0,
								'reason' => $reason,
								'created_at' => $now,
								'updated_at' => $now,
							),
							array( '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
						);
						if ( false === $inserted || ! $wpdb->insert_id ) {
							return new WP_Error( 'mtal_lmr_mapping_insert_failed', 'ثبت نگاشت رسمی انجام نشد.' );
						}
						return array( 'mapping_id' => absint( $wpdb->insert_id ) );
					},
					'verify_mapping' => static function ( $mapping_id ) use ( $wpdb, $accounts_table, $customer_id, $wp_user_id ) {
						$mapping = $wpdb->get_row( $wpdb->prepare(
							"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE id = %d LIMIT 1",
							$mapping_id
						) );
						if ( ! $mapping || 'active' !== $mapping->status || absint( $mapping->customer_id ) !== $customer_id
							|| absint( $mapping->wp_user_id ) !== $wp_user_id || absint( $mapping->active_customer_id ) !== $customer_id
							|| absint( $mapping->active_wp_user_id ) !== $wp_user_id ) {
							return new WP_Error( 'mtal_lmr_mapping_readback_failed', 'تأیید مجدد نگاشت ثبت‌شده ناموفق بود.' );
						}
						return true;
					},
					'record_audit' => static function () use ( $customer_id, $wp_user_id, $reason, $operation_id ) {
						$audit_ok = MTAL_Customer_Registry::record_audit_event(
							self::AUDIT_EVENT,
							$customer_id,
							$wp_user_id,
							'success',
							array(
								'reason' => $reason,
								'source' => 'legacy_pointer',
								'otp_verified' => false,
								'registry_pointer_preserved' => true,
							),
							$operation_id
						);
						return $audit_ok ? true : new WP_Error( 'mtal_lmr_audit_insert_failed', 'ثبت Audit ناموفق بود.' );
				},
				'update_journal' => static function () use ( $operation_id, $customer_id, $wp_user_id, $proof_timestamp ) {
					return MTAL_Customer_Identity_Operations::update_operation(
						$operation_id,
						'succeeded',
						array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'outcome' => 'reconciled', 'proof_timestamp_hash' => hash( 'sha256', $proof_timestamp ) )
					);
				},
				'commit' => static function () {
					return MTAL_Customer_Identity_Operations::commit_transaction();
				},
				'verify_commit' => static function ( $mapping_id ) use ( $wpdb, $accounts_table, $audit_table, $customers_table, $customer_id, $wp_user_id, $operation_id, $proof_timestamp ) {
					$final = $wpdb->get_row( $wpdb->prepare(
						"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE id = %d AND customer_id = %d AND wp_user_id = %d LIMIT 1",
						$mapping_id,
						$customer_id,
						$wp_user_id
					) );
					$audit_final = $wpdb->get_var( $wpdb->prepare(
						"SELECT COUNT(*) FROM {$audit_table} WHERE operation_id = %s AND event_type = %s AND customer_id = %d AND target_user_id = %d",
						$operation_id,
						self::AUDIT_EVENT,
						$customer_id,
						$wp_user_id
					) );
					$operation_audit_count = $wpdb->get_var( $wpdb->prepare(
						<?php
/**
 * Read-only preflight and administrator-only reconciliation of legacy links.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Transaction phase coordinator shared by the production reconciliation path
 * and deterministic failure-injection tests.
 */
final class MTAL_LMR_Atomic_Transaction {

	/**
	 * Execute the write protocol without retrying any failed phase.
	 *
	 * Required callbacks: begin, validate, insert_mapping, verify_mapping,
	 * record_audit, update_journal, commit, verify_commit, rollback,
	 * mark_failed and mark_recovery.
	 */
	public static function execute( $callbacks ) {
		$required = array( 'begin', 'validate', 'insert_mapping', 'verify_mapping', 'record_audit', 'update_journal', 'commit', 'verify_commit', 'rollback', 'mark_failed', 'mark_recovery' );
		foreach ( $required as $name ) {
			if ( ! isset( $callbacks[ $name ] ) || ! is_callable( $callbacks[ $name ] ) ) {
				return new WP_Error( 'mtal_lmr_transaction_callback_missing', 'یکی از مراحل تراکنش تطبیق تعریف نشده است.' );
			}
		}

		$begun = call_user_func( $callbacks['begin'] );
		if ( is_wp_error( $begun ) || true !== $begun ) {
			$error = is_wp_error( $begun ) ? $begun : new WP_Error( 'mtal_lmr_transaction_begin_failed', 'شروع تراکنش انجام نشد.' );
			call_user_func( $callbacks['mark_failed'], 'transaction_not_started', $error );
			return $error;
		}

		$mapping_id = 0;
		$phases = array(
			'validate' => 'validate',
			'insert_mapping' => 'insert_mapping',
			'verify_mapping' => 'verify_mapping',
			'record_audit' => 'record_audit',
			'update_journal' => 'update_journal',
		);
		foreach ( $phases as $phase => $callback_name ) {
			$result = call_user_func( $callbacks[ $callback_name ], $mapping_id );
			if ( 'insert_mapping' === $phase && is_array( $result ) && isset( $result['mapping_id'] ) ) {
				$mapping_id = absint( $result['mapping_id'] );
			}
			$failed = is_wp_error( $result ) || false === $result || ( 'insert_mapping' === $phase && ! $mapping_id );
			if ( $failed ) {
				$error = is_wp_error( $result ) ? $result : new WP_Error( 'mtal_lmr_' . $phase . '_failed', 'مرحله ' . $phase . ' انجام نشد.' );
				$rolled_back = call_user_func( $callbacks['rollback'] );
				if ( 'update_journal' === $phase || false === $rolled_back || is_wp_error( $rolled_back ) ) {
					call_user_func( $callbacks['mark_recovery'], $phase . '_failed', $error );
				} else {
					call_user_func( $callbacks['mark_failed'], $phase . '_failed', $error );
				}
				return $error;
			}
		}

		$committed = call_user_func( $callbacks['commit'] );
		if ( is_wp_error( $committed ) || true !== $committed ) {
			$error = is_wp_error( $committed ) ? $committed : new WP_Error( 'mtal_lmr_commit_uncertain', 'نتیجه Commit قطعی نیست.' );
			call_user_func( $callbacks['mark_recovery'], 'commit_uncertain', $error );
			return $error;
		}

		$verified = call_user_func( $callbacks['verify_commit'], $mapping_id );
		if ( is_wp_error( $verified ) || true !== $verified ) {
			$error = is_wp_error( $verified ) ? $verified : new WP_Error( 'mtal_lmr_post_commit_verification_failed', 'تأیید نهایی پس از Commit ناموفق بود.' );
			call_user_func( $callbacks['mark_recovery'], 'post_commit_verification_failed', $error );
			return $error;
		}

		return array( 'status' => 'COMMITTED', 'mapping_id' => $mapping_id );
	}
}

final class MTAL_Legacy_Mapping_Reconciliation {

	const OPERATION_TYPE = 'legacy_mapping_reconciliation';
	const AUDIT_EVENT = 'legacy_customer_account_reconciled';

	public static function init() {
		// The admin hub owns the UI and registers the authenticated handler.
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $table === $found;
	}

	/**
	 * Return a non-sensitive snapshot and classification for one legacy pair.
	 * This method performs SELECTs only and never writes an audit or journal.
	 */
	public static function preflight_pair( $customer_id, $wp_user_id ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$wp_user_id = absint( $wp_user_id );
		$customers = MTAL_Customer_Registry::table_name();
		$accounts = MTAL_Customer_Registry::accounts_table_name();
		$audit = MTAL_Customer_Registry::audit_table_name();

		if ( ! $customer_id || ! $wp_user_id || ! self::table_exists( $customers ) || ! self::table_exists( $accounts ) || ! self::table_exists( $audit ) ) {
			return new WP_Error( 'mtal_lmr_preflight_tables_unavailable', 'جدول یا شناسه لازم برای پیش‌بررسی در دسترس نیست.' );
		}

		$customer = $wpdb->get_row( $wpdb->prepare( "SELECT id, wp_user_id, phone_verified_at FROM {$customers} WHERE id = %d LIMIT 1", $customer_id ) );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_customer_lookup_failed', 'خواندن پرونده برای پیش‌بررسی ناموفق بود.' );
		}
		$user = get_userdata( $wp_user_id );
		$pointer_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$customers} WHERE wp_user_id = %d", $wp_user_id ) );
		if ( null === $pointer_count || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_pointer_lookup_failed', 'بررسی یکتایی Legacy pointer ناموفق بود.' );
		}
		$history = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id, linked_at, unlinked_at, linked_by, unlinked_by, reason, created_at, updated_at
			FROM {$accounts} WHERE customer_id = %d OR wp_user_id = %d ORDER BY id ASC",
			$customer_id,
			$wp_user_id
		), ARRAY_A );
		if ( ! is_array( $history ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_mapping_history_lookup_failed', 'خواندن تمام سوابق نگاشت ناموفق بود.' );
		}
		$audit_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT event_type, outcome, operation_id, created_at FROM {$audit}
			WHERE customer_id = %d OR target_user_id = %d ORDER BY id ASC",
			$customer_id,
			$wp_user_id
		), ARRAY_A );
		if ( ! is_array( $audit_rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_audit_lookup_failed', 'خواندن سوابق Audit ناموفق بود؛ بررسی دستی لازم است.' );
		}

		$roles = $user instanceof WP_User ? array_values( (array) $user->roles ) : array();
		sort( $roles, SORT_STRING );
		$matching_active = false;
		$mapping_conflict = false;
		if ( ! empty( $history ) ) {
			if ( 1 === count( $history ) ) {
				$row = $history[0];
				$matching_active = 'active' === $row['status']
					&& absint( $row['customer_id'] ) === $customer_id
					&& absint( $row['wp_user_id'] ) === $wp_user_id
					&& absint( $row['active_customer_id'] ) === $customer_id
					&& absint( $row['active_wp_user_id'] ) === $wp_user_id;
				$mapping_conflict = ! $matching_active;
			} else {
				$mapping_conflict = true;
			}
		}

		$audit_conflict = false;
		$has_legacy_verified_event = false;
		foreach ( $audit_rows as $event ) {
			if ( 'verified_identity_linked' === sanitize_key( $event['event_type'] ) ) {
				$has_legacy_verified_event = true;
			}
		}
		// An old "verified" event paired with an empty current proof timestamp is
		// a discrepancy requiring human review, never a basis to set OTP proof.
		if ( $customer && $has_legacy_verified_event && empty( $customer->phone_verified_at ) ) {
			$audit_conflict = true;
		}

		$facts = array(
			'customer_missing' => ! $customer,
			'account_missing' => ! $user,
			'pointer_mismatch' => $customer && absint( $customer->wp_user_id ) !== $wp_user_id,
			'duplicate_pointer' => (int) $pointer_count > 1,
			'mapping_conflict' => $mapping_conflict,
			'already_reconciled' => $matching_active,
			'audit_conflict' => $audit_conflict,
			'role_allowed' => $user instanceof WP_User
				&& MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( $roles, user_can( $user, 'manage_options' ) ),
		);
		$classification = MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( $facts );

		$snapshot = array(
			'customer_id' => $customer_id,
			'wp_user_id' => $wp_user_id,
			'registry_wp_user_id' => $customer ? absint( $customer->wp_user_id ) : 0,
			'phone_verified_at' => $customer ? (string) $customer->phone_verified_at : '',
			'roles' => $roles,
			'pointer_count' => (int) $pointer_count,
			'mapping_history' => $history,
			'audit_history' => $audit_rows,
		);
		$fingerprint = hash( 'sha256', wp_json_encode( $snapshot ) );

		return array(
			'customer_id' => $customer_id,
			'wp_user_id' => $wp_user_id,
			'status' => $classification['status'],
			'reason' => $classification['reason'],
			'fingerprint' => $fingerprint,
			'phone_verified' => $customer && ! empty( $customer->phone_verified_at ),
			'proof_timestamp' => $customer ? (string) $customer->phone_verified_at : '',
			'role' => implode( ', ', $roles ),
		);
	}

	/** Read-only classification of all Registry rows carrying a legacy pointer. */
	public static function preflight_all() {
		global $wpdb;
		$table = MTAL_Customer_Registry::table_name();
		if ( ! self::table_exists( $table ) ) {
			return new WP_Error( 'mtal_lmr_registry_unavailable', 'جدول پرونده‌های مشتری در دسترس نیست.' );
		}
		$legacy = $wpdb->get_results( "SELECT id, wp_user_id FROM {$table} WHERE wp_user_id IS NOT NULL ORDER BY id ASC" );
		if ( ! is_array( $legacy ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_lmr_legacy_list_failed', 'فهرست Legacy pointerها قابل خواندن نیست.' );
		}
		$rows = array();
		foreach ( $legacy as $item ) {
			$check = self::preflight_pair( absint( $item->id ), absint( $item->wp_user_id ) );
			if ( is_wp_error( $check ) ) {
				$rows[] = array(
					'customer_id' => absint( $item->id ),
					'wp_user_id' => absint( $item->wp_user_id ),
					'status' => 'MANUAL_REVIEW',
					'reason' => $check->get_error_code(),
					'fingerprint' => '',
					'phone_verified' => false,
					'role' => '',
				);
			} else {
				$rows[] = $check;
			}
		}
		return $rows;
	}

	/**
	 * Execute one explicitly approved pair. Legacy Registry fields are read-only:
	 * the only domain write is the new active mapping row.
	 */
	public static function reconcile( $customer_id, $wp_user_id, $fingerprint, $reason, $operation_id, $actor ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$wp_user_id = absint( $wp_user_id );
		$actor = absint( $actor );
		$reason = sanitize_textarea_field( (string) $reason );
		$reason = substr( trim( $reason ), 0, 191 );
		$operation_id = strtolower( trim( (string) $operation_id ) );
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! $actor || $actor !== get_current_user_id() ) {
			return new WP_Error( 'mtal_lmr_forbidden', 'فقط مدیرکل جاری مجاز به اجرای تطبیق Legacy است.' );
		}
		if ( ! $customer_id || ! $wp_user_id || ! preg_match( '/^[a-f0-9]{64}$/', (string) $fingerprint )
			|| strlen( $reason ) < 10
			|| ! MTAL_Customer_Account_Mapping_Policy::is_safe_reconciliation_reason( $reason )
			|| ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $operation_id ) ) {
			return new WP_Error( 'mtal_lmr_input_invalid', 'شناسه‌ها، دلیل، اثرانگشت یا شناسه عملیات معتبر نیستند.' );
		}

		$locks = MTAL_Customer_Identity_Operations::acquire_locks(
			array( 'operation_id' => $operation_id, 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id )
		);
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}

		try {
			$current = self::preflight_pair( $customer_id, $wp_user_id );
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			if ( 'ALREADY_RECONCILED' === $current['status'] ) {
				return array( 'status' => 'ALREADY_RECONCILED', 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id );
			}
			if ( 'READY' !== $current['status'] ) {
				return new WP_Error( 'mtal_lmr_not_ready', 'نتیجه پیش‌بررسی اجازه اجرا نمی‌دهد: ' . $current['reason'] );
			}
			if ( ! hash_equals( $current['fingerprint'], (string) $fingerprint ) ) {
				return new WP_Error( 'mtal_lmr_data_changed', 'اطلاعات از زمان پیش‌بررسی تغییر کرده است؛ پیش‌بررسی تازه لازم است.' );
			}

			$request_hash = MTAL_Customer_Identity_Operations::create_request_hash(
				self::OPERATION_TYPE,
				array(
					'customer_id' => $customer_id,
					'wp_user_id' => $wp_user_id,
					'fingerprint' => $fingerprint,
					'reason' => $reason,
					'actor_user_id' => $actor,
				)
			);
			if ( is_wp_error( $request_hash ) ) {
				return $request_hash;
			}
			$started = MTAL_Customer_Identity_Operations::begin_operation(
				$operation_id,
				self::OPERATION_TYPE,
				$request_hash,
				$actor,
				$customer_id,
				$wp_user_id
			);
			if ( is_wp_error( $started ) ) {
				return $started;
			}
			if ( ! $started['created'] ) {
				$prior = $started['operation'];
				if ( 'succeeded' === $prior->status ) {
					return new WP_Error( 'mtal_lmr_succeeded_mapping_missing', 'Journal موفق است اما Preflight نگاشت فعال را پیدا نکرد؛ بررسی دستی لازم است.' );
				}
				return new WP_Error( 'mtal_lmr_recovery_required', 'این شناسه عملیات قبلاً آغاز شده اما نتیجه قطعی ندارد؛ اجرای مجدد خودکار ممنوع است.' );
			}

			$tables = array(
				MTAL_Customer_Registry::table_name(),
				MTAL_Customer_Registry::accounts_table_name(),
				MTAL_Customer_Registry::audit_table_name(),
				MTAL_Customer_Identity_Operations::table_name(),
			);
			$customers_table = MTAL_Customer_Registry::table_name();
			$accounts_table = MTAL_Customer_Registry::accounts_table_name();
			$audit_table = MTAL_Customer_Registry::audit_table_name();
			$usermeta_table = $wpdb->usermeta;
			$capabilities_key = $wpdb->prefix . 'capabilities';
			$proof_timestamp = (string) $current['proof_timestamp'];

			$transaction_result = MTAL_LMR_Atomic_Transaction::execute(
				array(
					'begin' => static function () use ( $tables ) {
						return MTAL_Customer_Identity_Operations::begin_transaction( $tables );
					},
					'validate' => static function () use ( $wpdb, $customer_id, $wp_user_id, $fingerprint, $proof_timestamp, $customers_table, $accounts_table, $audit_table, $usermeta_table, $capabilities_key ) {
						$locked_customer = $wpdb->get_row( $wpdb->prepare(
							"SELECT id, wp_user_id, phone_verified_at FROM {$customers_table} WHERE id = %d FOR UPDATE",
							$customer_id
						) );
						$customer_lookup_failed = ! empty( $wpdb->last_error );

						$capabilities_value = $wpdb->get_var( $wpdb->prepare(
							"SELECT meta_value FROM {$usermeta_table} WHERE user_id = %d AND meta_key = %s LIMIT 1 FOR UPDATE",
							$wp_user_id,
							$capabilities_key
						) );
						$capabilities_lookup_failed = ! empty( $wpdb->last_error ) || null === $capabilities_value;

						$pointer_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id FROM {$customers_table} WHERE wp_user_id = %d FOR UPDATE",
							$wp_user_id
						) );
						$pointer_lookup_failed = ! is_array( $pointer_rows ) || ! empty( $wpdb->last_error );

						$customer_mapping_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE customer_id = %d FOR UPDATE",
							$customer_id
						) );
						$customer_mapping_lookup_failed = ! is_array( $customer_mapping_rows ) || ! empty( $wpdb->last_error );
						$user_mapping_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE wp_user_id = %d FOR UPDATE",
							$wp_user_id
						) );
						$user_mapping_lookup_failed = ! is_array( $user_mapping_rows ) || ! empty( $wpdb->last_error );

						$customer_audit_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id FROM {$audit_table} WHERE customer_id = %d FOR UPDATE",
							$customer_id
						) );
						$customer_audit_lookup_failed = ! is_array( $customer_audit_rows ) || ! empty( $wpdb->last_error );
						$user_audit_rows = $wpdb->get_results( $wpdb->prepare(
							"SELECT id FROM {$audit_table} WHERE target_user_id = %d FOR UPDATE",
							$wp_user_id
						) );
						$user_audit_lookup_failed = ! is_array( $user_audit_rows ) || ! empty( $wpdb->last_error );

						if ( function_exists( 'clean_user_cache' ) ) {
							clean_user_cache( $wp_user_id );
						}
						$locked_user = get_userdata( $wp_user_id );

						$lookup_failed = $customer_lookup_failed || $capabilities_lookup_failed
							|| $pointer_lookup_failed || $customer_mapping_lookup_failed || $user_mapping_lookup_failed
							|| $customer_audit_lookup_failed || $user_audit_lookup_failed;
						if ( $lookup_failed || ! $locked_customer || absint( $locked_customer->wp_user_id ) !== $wp_user_id
							|| ! $locked_user || 1 !== count( $pointer_rows )
							|| ! empty( $customer_mapping_rows ) || ! empty( $user_mapping_rows ) ) {
							return new WP_Error( 'mtal_lmr_locked_preflight_conflict', 'وضعیت زوج یا حساب پس از قفل با پیش‌بررسی سازگار نیست.' );
						}

						$locked_preflight = self::preflight_pair( $customer_id, $wp_user_id );
						if ( is_wp_error( $locked_preflight ) || 'READY' !== $locked_preflight['status']
							|| ! hash_equals( (string) $fingerprint, (string) $locked_preflight['fingerprint'] )
							|| (string) $locked_customer->phone_verified_at !== $proof_timestamp ) {
							return new WP_Error( 'mtal_lmr_locked_snapshot_changed', 'نقش، Legacy pointer، سوابق Mapping/Audit یا وضعیت OTP از زمان پیش‌بررسی تغییر کرده است.' );
						}
						return true;
					},
					'insert_mapping' => static function () use ( $wpdb, $accounts_table, $customer_id, $wp_user_id, $actor, $reason ) {
						$now = current_time( 'mysql', true );
						$inserted = $wpdb->insert(
							$accounts_table,
							array(
								'customer_id' => $customer_id,
								'wp_user_id' => $wp_user_id,
								'status' => 'active',
								'active_customer_id' => $customer_id,
								'active_wp_user_id' => $wp_user_id,
								'linked_at' => $now,
								'unlinked_at' => null,
								'linked_by' => $actor,
								'unlinked_by' => 0,
								'reason' => $reason,
								'created_at' => $now,
								'updated_at' => $now,
							),
							array( '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
						);
						if ( false === $inserted || ! $wpdb->insert_id ) {
							return new WP_Error( 'mtal_lmr_mapping_insert_failed', 'ثبت نگاشت رسمی انجام نشد.' );
						}
						return array( 'mapping_id' => absint( $wpdb->insert_id ) );
					},
					'verify_mapping' => static function ( $mapping_id ) use ( $wpdb, $accounts_table, $customer_id, $wp_user_id ) {
						$mapping = $wpdb->get_row( $wpdb->prepare(
							"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE id = %d LIMIT 1",
							$mapping_id
						) );
						if ( ! $mapping || 'active' !== $mapping->status || absint( $mapping->customer_id ) !== $customer_id
							|| absint( $mapping->wp_user_id ) !== $wp_user_id || absint( $mapping->active_customer_id ) !== $customer_id
							|| absint( $mapping->active_wp_user_id ) !== $wp_user_id ) {
							return new WP_Error( 'mtal_lmr_mapping_readback_failed', 'تأیید مجدد نگاشت ثبت‌شده ناموفق بود.' );
						}
						return true;
					},
					'record_audit' => static function () use ( $customer_id, $wp_user_id, $reason, $operation_id ) {
						$audit_ok = MTAL_Customer_Registry::record_audit_event(
							self::AUDIT_EVENT,
							$customer_id,
							$wp_user_id,
							'success',
							array(
								'reason' => $reason,
								'source' => 'legacy_pointer',
								'otp_verified' => false,
								'registry_pointer_preserved' => true,
							),
							$operation_id
						);
						return $audit_ok ? true : new WP_Error( 'mtal_lmr_audit_insert_failed', 'ثبت Audit ناموفق بود.' );
				},
				'update_journal' => static function () use ( $operation_id, $customer_id, $wp_user_id, $proof_timestamp ) {
					return MTAL_Customer_Identity_Operations::update_operation(
						$operation_id,
						'succeeded',
						array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'outcome' => 'reconciled', 'proof_timestamp_hash' => hash( 'sha256', $proof_timestamp ) )
					);
				},
				'commit' => static function () {
					return MTAL_Customer_Identity_Operations::commit_transaction();
				},
				'verify_commit' => static function ( $mapping_id ) use ( $wpdb, $accounts_table, $audit_table, $customers_table, $customer_id, $wp_user_id, $operation_id, $proof_timestamp ) {
					$final = $wpdb->get_row( $wpdb->prepare(
						"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts_table} WHERE id = %d AND customer_id = %d AND wp_user_id = %d LIMIT 1",
						$mapping_id,
						$customer_id,
						$wp_user_id
					) );
					$audit_final = $wpdb->get_var( $wpdb->prepare(
						"SELECT COUNT(*) FROM {$audit_table} WHERE operation_id = %s AND event_type = %s AND customer_id = %d AND target_user_id = %d",
						$operation_id,
						self::AUDIT_EVENT,
						$customer_id,
						$wp_user_id
					) );
					$operation_audit_count = $wpdb->get_var( $wpdb->prepare(
						"SELECT COUNT(*) FROM {$audit_table} WHERE operation_id = %s",
						$operation_id
					) );
					$registry = $wpdb->get_row( $wpdb->prepare(
						"SELECT wp_user_id, phone_verified_at FROM {$customers_table} WHERE id = %d LIMIT 1",
						$customer_id
					) );
					$operation_final = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
					$registry_unchanged = $registry && absint( $registry->wp_user_id ) === $wp_user_id
						&& (string) $registry->phone_verified_at === $proof_timestamp;
					if ( ! $final || 'active' !== $final->status || absint( $final->active_customer_id ) !== $customer_id
						|| absint( $final->active_wp_user_id ) !== $wp_user_id || 1 !== (int) $audit_final
						|| 1 !== (int) $operation_audit_count || ! $registry_unchanged
						|| is_wp_error( $operation_final ) || ! $operation_final || 'succeeded' !== $operation_final->status
						|| ! empty( $wpdb->last_error ) ) {
						return new WP_Error( 'mtal_lmr_post_commit_verification_failed', 'تأیید Mapping، Audit، Journal یا عدم تغییر Legacy/OTP پس از Commit کامل نیست.' );
					}
					return true;
				},
				'rollback' => static function () {
					return MTAL_Customer_Identity_Operations::rollback_transaction();
				},
				'mark_failed' => static function ( $outcome, $error ) use ( $operation_id ) {
					MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'outcome' => $outcome ), $error->get_error_code() );
				},
				'mark_recovery' => static function ( $outcome, $error ) use ( $operation_id, $customer_id, $wp_user_id, $proof_timestamp ) {
					MTAL_Customer_Identity_Operations::update_operation(
						$operation_id,
						'recovery_required',
						array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'outcome' => $outcome, 'proof_timestamp_hash' => hash( 'sha256', $proof_timestamp ) ),
						$error->get_error_code()
					);
				},
				),
			);

			if ( is_wp_error( $transaction_result ) ) {
				return $transaction_result;
			}
			return array( 'status' => 'RECONCILED', 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'mapping_id' => absint( $transaction_result['mapping_id'] ) );

		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	/**
	 * Safely finalize a stale interrupted reconciliation. It never creates a
	 * mapping: it only verifies a complete mapping+audit result or confirms that
	 * the transaction left no domain writes.
	 */
	public static function recover_operation( $operation_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mtal_lmr_recovery_forbidden', 'فقط مدیرکل مجاز به بازیابی عملیات تطبیق است.' );
		}
		$operation_id = strtolower( trim( (string) $operation_id ) );
		$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
		if ( is_wp_error( $operation ) || ! $operation || self::OPERATION_TYPE !== $operation->operation_type
			|| ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
			return new WP_Error( 'mtal_lmr_recovery_not_pending', 'عملیات در وضعیت قابل بازیابی نیست.' );
		}
		$updated_at = strtotime( (string) $operation->updated_at . ' UTC' );
		if ( ! $updated_at || $updated_at > time() - 300 ) {
			return new WP_Error( 'mtal_lmr_recovery_not_stale', 'عملیات باید دست‌کم پنج دقیقه بدون تغییر مانده باشد.' );
		}
		$customer_id = absint( $operation->customer_id );
		$wp_user_id = absint( $operation->wp_user_id );
		if ( ! $customer_id || ! $wp_user_id ) {
			return new WP_Error( 'mtal_lmr_recovery_subject_missing', 'شناسه‌های زوج در Journal کامل نیستند؛ بررسی دستی لازم است.' );
		}
		$locks = MTAL_Customer_Identity_Operations::acquire_locks(
			array( 'operation_id' => $operation_id, 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id )
		);
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		try {
			$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
			if ( is_wp_error( $operation ) || ! $operation || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
				return new WP_Error( 'mtal_lmr_recovery_state_changed', 'وضعیت Journal تغییر کرده است؛ فهرست را تازه‌سازی کنید.' );
			}
			$accounts = MTAL_Customer_Registry::accounts_table_name();
			$audit = MTAL_Customer_Registry::audit_table_name();
			$registry = $wpdb->get_row( $wpdb->prepare(
				'SELECT wp_user_id, phone_verified_at FROM ' . MTAL_Customer_Registry::table_name() . ' WHERE id = %d LIMIT 1',
				$customer_id
			) );
			$result_data = json_decode( (string) $operation->result_json, true );
			$proof_hash = is_array( $result_data ) && ! empty( $result_data['proof_timestamp_hash'] ) ? (string) $result_data['proof_timestamp_hash'] : '';
			$registry_unchanged = $registry && absint( $registry->wp_user_id ) === $wp_user_id
				&& preg_match( '/^[a-f0-9]{64}$/', $proof_hash )
				&& hash_equals( $proof_hash, hash( 'sha256', (string) $registry->phone_verified_at ) );
			$mapping = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, customer_id, wp_user_id, status, active_customer_id, active_wp_user_id FROM {$accounts} WHERE customer_id = %d OR wp_user_id = %d",
				$customer_id,
				$wp_user_id
			) );
			$audit_count = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$audit} WHERE operation_id = %s AND event_type = %s AND customer_id = %d AND target_user_id = %d",
				$operation_id,
				self::AUDIT_EVENT,
				$customer_id,
				$wp_user_id
			) );
			$operation_audit_count = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$audit} WHERE operation_id = %s",
				$operation_id
			) );
			if ( ! is_array( $mapping ) || null === $audit_count || null === $operation_audit_count || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_lmr_recovery_lookup_failed', 'خواندن شواهد بازیابی ناموفق بود؛ عملیات باز می‌ماند.' );
			}
			if ( 1 === count( $mapping ) && 1 === (int) $audit_count && 1 === (int) $operation_audit_count && $registry_unchanged && get_userdata( $wp_user_id ) ) {
				$row = $mapping[0];
				if ( absint( $row->customer_id ) !== $customer_id || absint( $row->wp_user_id ) !== $wp_user_id
					|| 'active' !== $row->status || absint( $row->active_customer_id ) !== $customer_id
					|| absint( $row->active_wp_user_id ) !== $wp_user_id ) {
					return new WP_Error( 'mtal_lmr_recovery_mapping_conflict', 'نگاشت موجود با زوج Journal سازگار نیست؛ بررسی دستی لازم است.' );
				}
				$verified = MTAL_Customer_Identity_Operations::update_operation(
					$operation_id,
					'succeeded',
					array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'mapping_id' => absint( $row->id ), 'outcome' => 'recovered_verified', 'proof_timestamp_hash' => $proof_hash )
				);
				if ( is_wp_error( $verified ) ) {
					return $verified;
				}
				return true;
			}
			if ( empty( $mapping ) && 0 === (int) $audit_count && 0 === (int) $operation_audit_count && $registry_unchanged && get_userdata( $wp_user_id ) ) {
				$failed = MTAL_Customer_Identity_Operations::update_operation(
					$operation_id,
					'failed',
					array( 'outcome' => 'recovered_no_domain_writes' ),
					'mtal_lmr_recovered_without_writes'
				);
				return is_wp_error( $failed ) ? $failed : true;
			}
			return new WP_Error( 'mtal_lmr_recovery_manual_review', 'وضعیت Mapping و Audit ترکیبی یا متعارض است؛ بازیابی خودکار انجام نشد.' );
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

}
