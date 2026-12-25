<?php
/**
 * Administrator-only reconciliation for interrupted manager identity resolution.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Identity_Resolution_Recovery {

	private static $pending_delete_locks = array();

	const PAGE_SLUG = 'mtal-identity-resolution-recovery';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 95 );
		add_action( 'admin_post_mtal_reconcile_identity_resolution', array( __CLASS__, 'handle_reconcile' ) );
		add_action( 'admin_post_mtal_reconcile_account_operation', array( __CLASS__, 'handle_account_reconcile' ) );
	}

	public static function register_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_submenu_page(
			'mtal-booking',
			'بازیابی عملیات حل هویت',
			'بازیابی عملیات حل هویت',
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function handle_reconcile() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل مجاز به بازیابی عملیات هویت است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_reconcile_identity_resolution', 'mtal_identity_recovery_nonce' );
		$operation_id = isset( $_POST['operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['operation_id'] ) ) : '';
		$result = self::reconcile( $operation_id );
		$args = array(
			'page' => self::PAGE_SLUG,
			'recovery_result' => is_wp_error( $result ) ? '0' : '1',
			'recovery_code' => is_wp_error( $result ) ? $result->get_error_code() : 'reconciled',
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Resolve only identities explicitly attached to this operation.
	 * @return array|WP_Error
	 */
	private static function resolve_operation_subjects( $operation ) {
		global $wpdb;
		$customer_id = absint( $operation->customer_id );
		$wp_user_id = absint( $operation->wp_user_id );
		$customers_table = MTAL_Customer_Registry::table_name();
		if ( ! $customer_id ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT id FROM {$customers_table} WHERE created_operation_id = %s LIMIT 2", $operation->operation_id )
			);
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_identity_recovery_customer_lookup_failed', 'جست‌وجوی پرونده ایجادشده توسط این عملیات ناموفق بود.' );
			}
			if ( 1 !== count( $rows ) ) {
				return new WP_Error( 'mtal_identity_recovery_customer_checkpoint_missing', 'پرونده یکتای منتسب به این عملیات پیدا نشد؛ تطبیق خودکار مجاز نیست.' );
			}
			$customer_id = absint( $rows[0]->id );
		}
		if ( ! $wp_user_id ) {
			$candidates = get_users(
				array(
					'meta_key' => '_mtal_customer_identity_operation_id',
					'meta_value' => $operation->operation_id,
					'number' => 2,
					'fields' => 'ID',
					'count_total' => false,
				)
			);
			if ( 1 !== count( $candidates ) ) {
				return new WP_Error( 'mtal_identity_recovery_account_checkpoint_missing', 'حساب یکتای منتسب به این عملیات پیدا نشد؛ هیچ حسابی بر اساس شماره یا نام کاربری حدس زده نمی‌شود.' );
			}
			$wp_user_id = absint( $candidates[0] );
		}
		if ( ! $customer_id || ! $wp_user_id ) {
			return new WP_Error( 'mtal_identity_recovery_subject_missing', 'شناسه‌های لازم برای تطبیق عملیات در دسترس نیستند.' );
		}
		return array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id );
	}

	/**
	 * Reconcile a stale manager resolution without transferring account ownership.
	 * Newly-created accounts can have their own operation marker repaired; an
	 * existing account is never given a missing phone value automatically.
	 *
	 * @return true|WP_Error
	 */
	private static function reconcile( $operation_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mtal_identity_recovery_forbidden', 'فقط مدیرکل مجاز به بازیابی عملیات هویت است.' );
		}
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', (string) $operation_id ) ) {
			return new WP_Error( 'mtal_identity_recovery_invalid_id', 'شناسه عملیات معتبر نیست.' );
		}
		$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
		if ( is_wp_error( $operation ) ) { return $operation; }
		if ( ! $operation || 'manager_customer_resolution' !== $operation->operation_type || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
			return new WP_Error( 'mtal_identity_recovery_not_pending', 'عملیات در وضعیت قابل بازیابی نیست.' );
		}
		$subjects = self::resolve_operation_subjects( $operation );
		if ( is_wp_error( $subjects ) ) { return $subjects; }
		$customer_id = absint( $subjects['customer_id'] );
		$wp_user_id = absint( $subjects['wp_user_id'] );
		$customer = MTAL_Customer_Registry::get_customer( $customer_id );
		$user = get_userdata( $wp_user_id );
		if ( ! $customer || ! $user || empty( $customer->phone ) ) {
			return new WP_Error( 'mtal_identity_recovery_subject_invalid', 'پرونده مشتری، شماره canonical یا حساب WordPress قابل تأیید نیست.' );
		}
		if ( ! empty( $customer->created_operation_id ) && strtolower( (string) $customer->created_operation_id ) !== strtolower( (string) $operation_id ) && ! absint( $operation->customer_id ) ) {
			return new WP_Error( 'mtal_identity_recovery_customer_owner_conflict', 'پرونده مرکزی به عملیات دیگری تعلق دارد؛ تطبیق خودکار متوقف شد.' );
		}
		$locks = MTAL_Customer_Identity_Operations::acquire_locks(
			array(
				'operation_id' => $operation_id,
				'phone' => $customer->phone,
				'customer_id' => $customer_id,
				'wp_user_id' => $wp_user_id,
			)
		);
		if ( is_wp_error( $locks ) ) { return $locks; }
		try {
			$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
			if ( is_wp_error( $operation ) || ! $operation || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
				return new WP_Error( 'mtal_identity_recovery_state_changed', 'وضعیت عملیات تغییر کرده است؛ فهرست را دوباره بررسی کنید.' );
			}
			$updated_timestamp = strtotime( (string) $operation->updated_at . ' UTC' );
			if ( ! $updated_timestamp || $updated_timestamp > time() - 300 ) {
				return new WP_Error( 'mtal_identity_recovery_not_stale', 'عملیات باید دست‌کم پنج دقیقه بدون تغییر مانده باشد.' );
			}
			if ( ( absint( $operation->customer_id ) && absint( $operation->customer_id ) !== $customer_id ) || ( absint( $operation->wp_user_id ) && absint( $operation->wp_user_id ) !== $wp_user_id ) ) {
				return new WP_Error( 'mtal_identity_recovery_checkpoint_changed', 'شناسه‌های Journal با شواهد بازیابی یکسان نیستند.' );
			}
			$customer = MTAL_Customer_Registry::get_customer( $customer_id );
			$user = get_userdata( $wp_user_id );
			if ( ! $customer || ! $user || ! empty( $customer->wp_user_id ) && absint( $customer->wp_user_id ) !== $wp_user_id ) {
				return new WP_Error( 'mtal_identity_recovery_registry_conflict', 'حساب یا legacy mirror به پرونده دیگری اشاره می‌کند؛ عملیات باز می‌ماند.' );
			}
			$canonical = MTAL_Customer_Registry::normalize_phone( $customer->phone );
			if ( is_wp_error( $canonical ) ) { return $canonical; }
			$operation_marker = (string) get_user_meta( $wp_user_id, '_mtal_customer_identity_operation_id', true );
			$result_data = json_decode( (string) $operation->result_json, true );
			$stage = is_array( $result_data ) && ! empty( $result_data['stage'] ) ? sanitize_key( $result_data['stage'] ) : '';
			$created_flag = 1 === absint( get_user_meta( $wp_user_id, '_mtal_customer_registry_created', true ) );
			$created_by_this_operation = strtolower( $operation_marker ) === strtolower( (string) $operation_id )
				|| ( 'wp_account_created' === $stage && absint( $operation->wp_user_id ) === $wp_user_id && $created_flag );
			if ( '' !== $operation_marker && strtolower( $operation_marker ) !== strtolower( (string) $operation_id ) ) {
				return new WP_Error( 'mtal_identity_recovery_account_owner_conflict', 'نشانگر حساب به عملیات دیگری تعلق دارد؛ هیچ تغییری اعمال نشد.' );
			}
			if ( $created_by_this_operation ) {
				if ( '' === $operation_marker ) {
					update_user_meta( $wp_user_id, '_mtal_customer_identity_operation_id', $operation_id );
					if ( strtolower( (string) get_user_meta( $wp_user_id, '_mtal_customer_identity_operation_id', true ) ) !== strtolower( (string) $operation_id ) ) {
						return new WP_Error( 'mtal_identity_recovery_operation_marker_failed', 'ثبت نشانگر مالکیت عملیات روی حساب تازه‌ساخته‌شده انجام نشد.' );
					}
				}
				if ( ! $created_flag ) {
					update_user_meta( $wp_user_id, '_mtal_customer_registry_created', 1 );
					if ( 1 !== absint( get_user_meta( $wp_user_id, '_mtal_customer_registry_created', true ) ) ) {
						return new WP_Error( 'mtal_identity_recovery_created_marker_failed', 'نشانگر ایجاد حساب MTAL قابل ثبت نیست.' );
					}
				}
				$internal_phone = (string) get_user_meta( $wp_user_id, '_mtal_customer_registry_phone', true );
				if ( '' !== $internal_phone ) {
					$normalized_internal = MTAL_Customer_Registry::normalize_phone( $internal_phone );
					if ( is_wp_error( $normalized_internal ) || ! hash_equals( (string) $canonical, (string) $normalized_internal ) ) {
						return new WP_Error( 'mtal_identity_recovery_internal_phone_conflict', 'شماره نشانگر داخلی حساب با پرونده مرکزی تعارض دارد.' );
					}
				} else {
					update_user_meta( $wp_user_id, '_mtal_customer_registry_phone', $canonical );
					if ( (string) get_user_meta( $wp_user_id, '_mtal_customer_registry_phone', true ) !== (string) $canonical ) {
						return new WP_Error( 'mtal_identity_recovery_internal_phone_write_failed', 'ثبت شماره canonical روی حساب تازه‌ساخته‌شده انجام نشد.' );
					}
				}
			}
			$meta_key = class_exists( 'MTAL_Integration' ) ? MTAL_Integration::get_identity_phone_meta_key( $wp_user_id ) : '';
			$account_phone_raw = $meta_key ? get_user_meta( $wp_user_id, $meta_key, true ) : '';
			if ( '' === (string) $account_phone_raw ) {
				if ( ! $created_by_this_operation || ! class_exists( 'MTAL_Integration' ) ) {
					return new WP_Error( 'mtal_identity_recovery_phone_missing', 'شماره حساب موجود قابل تأیید نیست؛ همگام‌سازی خودکار برای حساب قدیمی مجاز نیست.' );
				}
				$sync = MTAL_Integration::sync_mobile( $wp_user_id, $canonical );
				if ( is_wp_error( $sync ) ) { return $sync; }
				$account_phone_raw = get_user_meta( $wp_user_id, $meta_key, true );
			}
			$account_phone = MTAL_Customer_Registry::normalize_phone( $account_phone_raw );
			if ( is_wp_error( $account_phone ) || ! hash_equals( (string) $canonical, (string) $account_phone ) ) {
				return new WP_Error( 'mtal_identity_recovery_phone_conflict', 'شماره canonical پرونده و حساب یکسان نیست؛ عملیات باز می‌ماند.' );
			}
			$checkpoint = MTAL_Customer_Identity_Operations::update_identity_resolution_progress( $operation_id, 'phone_meta_synced', $customer_id, $wp_user_id );
			if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }

			$required_tables = array(
				MTAL_Customer_Registry::table_name(),
				MTAL_Customer_Registry::accounts_table_name(),
				MTAL_Customer_Registry::audit_table_name(),
				MTAL_Customer_Identity_Operations::table_name(),
			);
			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( $required_tables );
			if ( is_wp_error( $transaction ) ) { return $transaction; }
			$mapping = MTAL_Customer_Registry::reconcile_active_account_mapping( $customer_id, $wp_user_id, get_current_user_id(), $operation_id );
			if ( is_wp_error( $mapping ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id ), $mapping->get_error_code() );
				return $mapping;
			}
			$latest_customer = MTAL_Customer_Registry::get_customer( $customer_id );
			$latest_mapping_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM " . MTAL_Customer_Registry::accounts_table_name() . " WHERE (customer_id = %d AND status = 'active') OR (wp_user_id = %d AND status = 'active')",
					$customer_id, $wp_user_id
				)
			);
			if ( ! $latest_customer || absint( $latest_customer->wp_user_id ) !== $wp_user_id || 1 !== $latest_mapping_count || ! empty( $wpdb->last_error ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_identity_recovery_final_state_mismatch', 'پس از تطبیق، Registry و Mapping در read-back نهایی یکسان نیستند.' );
			}
			$audit = MTAL_Customer_Registry::record_audit_event(
				'manager_identity_resolution_recovered',
				$customer_id,
				$wp_user_id,
				'success',
				array( 'method' => 'operation_scoped_repair', 'created_account' => $created_by_this_operation ),
				$operation_id
			);
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_identity_recovery_audit_failed', 'ثبت Audit انجام نشد؛ تغییرات دیتابیسی Commit نشد.' );
			}
			$journal = MTAL_Customer_Identity_Operations::update_operation(
				$operation_id,
				'succeeded',
				array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'outcome' => 'recovered' )
			);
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

	/** Recover deletion only after WordPress confirms the account no longer exists. */
	private static function reconcile_deleted_account_operation( $operation_id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mtal_identity_delete_recovery_forbidden', 'فقط مدیرکل مجاز به بازیابی حذف حساب است.' );
		}
		$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
		if ( is_wp_error( $operation ) ) { return $operation; }
		if ( ! $operation || 'wordpress_account_delete' !== $operation->operation_type || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
			return new WP_Error( 'mtal_identity_delete_recovery_not_pending', 'عملیات حذف حساب در وضعیت قابل بازیابی نیست.' );
		}
		$updated_at = strtotime( (string) $operation->updated_at . ' UTC' );
		if ( ! $updated_at || $updated_at > time() - 300 ) {
			return new WP_Error( 'mtal_identity_delete_recovery_not_stale', 'عملیات باید دست‌کم پنج دقیقه بدون تغییر مانده باشد.' );
		}
		$customer_id = absint( $operation->customer_id );
		$user_id = absint( $operation->wp_user_id );
		if ( ! $customer_id || ! $user_id ) { return new WP_Error( 'mtal_identity_delete_recovery_subject_missing', 'شناسه‌های پرونده و حساب در Journal موجود نیست.' ); }
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'operation_id' => $operation_id, 'customer_id' => $customer_id, 'wp_user_id' => $user_id ) );
		if ( is_wp_error( $locks ) ) { return $locks; }
		try {
			$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
			if ( is_wp_error( $operation ) || ! $operation || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
				return new WP_Error( 'mtal_identity_delete_recovery_state_changed', 'وضعیت عملیات تغییر کرده است؛ فهرست را دوباره بررسی کنید.' );
			}
			if ( get_userdata( $user_id ) ) {
				$required = array( MTAL_Customer_Registry::audit_table_name(), MTAL_Customer_Identity_Operations::table_name() );
				$transaction = MTAL_Customer_Identity_Operations::begin_transaction( $required );
				if ( is_wp_error( $transaction ) ) { return $transaction; }
				$audit = MTAL_Customer_Registry::record_audit_event( 'customer_account_deletion_not_completed', $customer_id, $user_id, 'failed', array( 'reason' => 'wordpress_account_still_exists' ), $operation_id );
				$journal = $audit ? MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'failed', array( 'customer_id' => $customer_id, 'wp_user_id' => $user_id, 'outcome' => 'account_still_exists' ), 'wordpress_account_still_exists' ) : new WP_Error( 'mtal_identity_delete_recovery_audit_failed', 'ثبت Audit نتیجه حذف انجام نشد.' );
				if ( is_wp_error( $journal ) ) { MTAL_Customer_Identity_Operations::rollback_transaction(); return $journal; }
				$commit = MTAL_Customer_Identity_Operations::commit_transaction();
				return is_wp_error( $commit ) ? $commit : true;
			}
			return MTAL_Customer_Registry::finalize_deleted_account_mapping( $customer_id, $user_id, $operation_id );
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	/**
	 * Reconcile a stale link/unlink/replace journal by verifying either the
	 * complete intended state or the untouched pre-operation state. Mixed
	 * states are never guessed or rewritten.
	 */
	private static function reconcile_account_mapping_operation( $operation_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mtal_identity_account_recovery_forbidden', 'فقط مدیرکل مجاز به بازیابی نگاشت حساب است.' );
		}
		$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
		if ( is_wp_error( $operation ) ) { return $operation; }
		if ( ! $operation || ! in_array( $operation->operation_type, array( 'link_account', 'unlink_account', 'replace_account', 'wordpress_account_delete', 'legacy_mapping_reconciliation' ), true )
			|| ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
			return new WP_Error( 'mtal_identity_account_recovery_not_pending', 'عملیات در وضعیت قابل بازیابی نیست.' );
		}
		$updated_at = strtotime( (string) $operation->updated_at . ' UTC' );
		if ( ! $updated_at || $updated_at > time() - 300 ) {
			return new WP_Error( 'mtal_identity_account_recovery_not_stale', 'عملیات باید دست‌کم پنج دقیقه بدون تغییر مانده باشد.' );
		}
		$data = json_decode( (string) $operation->result_json, true );
		$data = is_array( $data ) ? $data : array();
		$customer_id = absint( $operation->customer_id );
		$wp_user_id = absint( $operation->wp_user_id );
		$old_user_id = absint( $data['old_wp_user_id'] ?? 0 );
		$new_user_id = absint( $data['new_wp_user_id'] ?? 0 );
		if ( 'replace_account' === $operation->operation_type && ( ! $old_user_id || ! $new_user_id || $new_user_id !== $wp_user_id ) ) {
			return new WP_Error( 'mtal_identity_account_recovery_checkpoint_missing', 'شناسه حساب قبلی و جدید در Journal ثبت نشده؛ تطبیق خودکار مجاز نیست.' );
		}
		if ( ! $customer_id || ! $wp_user_id ) {
			return new WP_Error( 'mtal_identity_account_recovery_subject_missing', 'شناسه پرونده یا حساب در Journal موجود نیست.' );
		}
		$lock_users = 'replace_account' === $operation->operation_type ? array( $old_user_id, $new_user_id ) : array( $wp_user_id );
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array(
			'operation_id' => $operation_id,
			'customer_id' => $customer_id,
			'wp_user_ids' => $lock_users,
		) );
		if ( is_wp_error( $locks ) ) { return $locks; }
		try {
			$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
			if ( is_wp_error( $operation ) || ! $operation || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
				return new WP_Error( 'mtal_identity_account_recovery_state_changed', 'وضعیت عملیات تغییر کرده است؛ فهرست را دوباره بررسی کنید.' );
			}
			$required = array(
				MTAL_Customer_Registry::table_name(),
				MTAL_Customer_Registry::accounts_table_name(),
				MTAL_Customer_Registry::audit_table_name(),
				MTAL_Customer_Identity_Operations::table_name(),
			);
			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( $required );
			if ( is_wp_error( $transaction ) ) { return $transaction; }
			$accounts = MTAL_Customer_Registry::accounts_table_name();
			$customer = MTAL_Customer_Registry::get_customer( $customer_id );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$accounts} WHERE customer_id = %d OR wp_user_id = %d", $customer_id, $wp_user_id ) );
			if ( 'replace_account' === $operation->operation_type ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$accounts} WHERE customer_id = %d OR wp_user_id IN (%d, %d)", $customer_id, $old_user_id, $new_user_id ) );
			}
			if ( ! $customer || ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_identity_account_recovery_read_failed', 'خواندن وضعیت جاری Registry و Mapping ناموفق بود.' );
			}
			$find = static function( $user_id ) use ( $rows ) {
				foreach ( $rows as $row ) {
					if ( absint( $row->wp_user_id ) === absint( $user_id ) ) { return $row; }
				}
				return null;
			};
			$active_for_customer = array_values( array_filter( $rows, static function( $row ) use ( $customer_id ) {
				return 'active' === $row->status && absint( $row->active_customer_id ) === $customer_id && absint( $row->active_wp_user_id ) > 0;
			} ) );
			$success = false;
			$untouched = false;
			$event = '';
			if ( 'link_account' === $operation->operation_type ) {
				$target = $find( $wp_user_id );
				$success = $target && 'active' === $target->status && absint( $target->customer_id ) === $customer_id
					&& absint( $target->active_customer_id ) === $customer_id && absint( $target->active_wp_user_id ) === $wp_user_id
					&& absint( $customer->wp_user_id ) === $wp_user_id && 1 === count( $active_for_customer );
				$untouched = ( ! $target || ( 'unlinked' === $target->status && empty( $target->active_customer_id ) && empty( $target->active_wp_user_id ) ) )
					&& empty( $customer->wp_user_id ) && 0 === count( $active_for_customer );
				$event = $success ? 'customer_account_link_reconciled' : 'customer_account_link_aborted';
			} elseif ( 'unlink_account' === $operation->operation_type ) {
				$target = $find( $wp_user_id );
				$success = $target && 'unlinked' === $target->status && empty( $target->active_customer_id ) && empty( $target->active_wp_user_id )
					&& empty( $customer->wp_user_id ) && 0 === count( $active_for_customer );
				$untouched = $target && 'active' === $target->status && absint( $target->active_customer_id ) === $customer_id
					&& absint( $target->active_wp_user_id ) === $wp_user_id && absint( $customer->wp_user_id ) === $wp_user_id
					&& 1 === count( $active_for_customer );
				$event = $success ? 'customer_account_unlink_reconciled' : 'customer_account_unlink_aborted';
			} else {
				$old = $find( $old_user_id );
				$new = $find( $new_user_id );
				$success = $old && 'replaced' === $old->status && empty( $old->active_customer_id ) && empty( $old->active_wp_user_id )
					&& $new && 'active' === $new->status && absint( $new->customer_id ) === $customer_id
					&& absint( $new->active_customer_id ) === $customer_id && absint( $new->active_wp_user_id ) === $new_user_id
					&& absint( $customer->wp_user_id ) === $new_user_id && 1 === count( $active_for_customer );
				$untouched = $old && 'active' === $old->status && absint( $old->active_customer_id ) === $customer_id
					&& absint( $old->active_wp_user_id ) === $old_user_id && ! $new
					&& absint( $customer->wp_user_id ) === $old_user_id && 1 === count( $active_for_customer );
				$event = $success ? 'customer_account_replace_reconciled' : 'customer_account_replace_aborted';
			}
			if ( ! $success && ! $untouched ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_identity_account_recovery_ambiguous', 'وضعیت Mapping و legacy mirror نه کامل است و نه دست‌نخورده؛ هیچ اصلاح خودکاری انجام نشد و عملیات باز ماند.' );
			}
			$outcome = $success ? 'success' : 'failed';
			$audit = MTAL_Customer_Registry::record_audit_event( $event, $customer_id, $wp_user_id, $outcome, array( 'operation_type' => $operation->operation_type, 'state_verified_only' => true ), $operation_id );
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_identity_account_recovery_audit_failed', 'ثبت Audit بازیابی انجام نشد؛ وضعیت عملیات باز ماند.' );
			}
			$journal = MTAL_Customer_Identity_Operations::update_operation( $operation_id, $success ? 'succeeded' : 'failed', array(
				'customer_id' => $customer_id,
				'wp_user_id' => $wp_user_id,
				'outcome' => $success ? 'reconciled' : 'confirmed_uncommitted',
			) );
			if ( is_wp_error( $journal ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return $journal;
			}
			$commit = MTAL_Customer_Identity_Operations::commit_transaction();
			return is_wp_error( $commit ) ? $commit : true;
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	public static function handle_account_reconcile() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل مجاز به بازیابی نگاشت حساب است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_reconcile_account_operation', 'mtal_account_recovery_nonce' );
		$operation_id = isset( $_POST['operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['operation_id'] ) ) : '';
		$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
		$result = is_wp_error( $operation ) || ! $operation ? $operation : ( 'legacy_mapping_reconciliation' === $operation->operation_type ? MTAL_Legacy_Mapping_Reconciliation::recover_operation( $operation_id ) : ( 'wordpress_account_delete' === $operation->operation_type ? self::reconcile_deleted_account_operation( $operation_id ) : self::reconcile_account_mapping_operation( $operation_id ) ) );
		$args = array(
			'page' => self::PAGE_SLUG,
			'account_recovery_result' => is_wp_error( $result ) ? '0' : '1',
			'account_recovery_code' => is_wp_error( $result ) ? $result->get_error_code() : 'reconciled',
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$rows = MTAL_Customer_Identity_Operations::get_stale_identity_resolution_operations( 300, 50 );
		$account_rows = MTAL_Customer_Identity_Operations::get_stale_account_operations( 300, 50 );
		echo '<div class="wrap"><h1>بازیابی عملیات حل هویت مشتری</h1>';
		echo '<p>این ابزار فقط عملیات دارای شواهد قطعی را بازیابی می‌کند: نشانگرهای حساب تازه‌ساخته‌شده را تکمیل می‌کند، شماره ثبت‌شده را فقط برای همان حساب با پرونده تطبیق می‌دهد و Mapping فعال و legacy mirror را در تراکنش همگام می‌کند. حساب WordPress یا پرونده مرکزی جدیدی ایجاد یا حذف نمی‌شود؛ حساب موجود حذف نمی‌شود و مالکیت سوابق منتقل نمی‌شود. هر تعارض باعث توقف و باقی‌ماندن عملیات برای بررسی دستی است.</p>';
		if ( isset( $_GET['recovery_result'] ) ) {
			$success = '1' === (string) wp_unslash( $_GET['recovery_result'] );
			$code = isset( $_GET['recovery_code'] ) ? sanitize_key( wp_unslash( $_GET['recovery_code'] ) ) : 'unknown';
			echo '<div class="notice ' . ( $success ? 'notice-success' : 'notice-warning' ) . ' inline"><p>' . ( $success ? 'عملیات پس از تطبیق کامل وضعیت موجود و ثبت Audit نهایی شد.' : 'عملیات نهایی نشد و بدون تغییر مالکیت باز ماند. کد: ' ) . ( $success ? '' : '<code>' . esc_html( $code ) . '</code>' ) . '</p></div>';
		}
		if ( isset( $_GET['account_recovery_result'] ) ) {
			$success = '1' === (string) wp_unslash( $_GET['account_recovery_result'] );
			$code = isset( $_GET['account_recovery_code'] ) ? sanitize_key( wp_unslash( $_GET['account_recovery_code'] ) ) : 'unknown';
			echo '<div class="notice ' . ( $success ? 'notice-success' : 'notice-warning' ) . ' inline"><p>' . ( $success ? 'وضعیت عملیات نگاشت با شواهد جاری تطبیق داده شد.' : 'عملیات نگاشت قابل نهایی‌سازی نبود و بدون تغییر باقی ماند. کد: ' ) . ( $success ? '' : '<code>' . esc_html( $code ) . '</code>' ) . '</p></div>';
		}
		if ( is_wp_error( $account_rows ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $account_rows->get_error_message() ) . '</p></div>';
		} else {
			echo '<h2>بازیابی اتصال و نگاشت حساب‌ها</h2>';
			echo '<p>این بخش فقط وضعیت نهایی کامل یا وضعیت کاملاً دست‌نخورده عملیات اتصال، قطع اتصال و جایگزینی را تأیید می‌کند. حالت‌های ترکیبی و مبهم بدون اصلاح خودکار باز می‌مانند. هیچ حساب WordPress حذف یا هیچ سابقه‌ای منتقل نمی‌شود.</p>';
			echo '<table class="widefat striped"><thead><tr><th>شناسه عملیات</th><th>نوع</th><th>وضعیت</th><th>شناسه مشتری</th><th>شناسه حساب</th><th>تلاش</th><th>آخرین به‌روزرسانی UTC</th><th>اقدام</th></tr></thead><tbody>';
			if ( empty( $account_rows ) ) {
				echo '<tr><td colspan="8">عملیات نیمه‌تمام قدیمی برای نمایش وجود ندارد.</td></tr>';
			} else {
				foreach ( $account_rows as $account_row ) {
					echo '<tr><td><code>' . esc_html( $account_row->operation_id ) . '</code></td><td><code>' . esc_html( $account_row->operation_type ) . '</code></td><td>' . esc_html( $account_row->status ) . '</td><td>' . esc_html( absint( $account_row->customer_id ) ?: '—' ) . '</td><td>' . esc_html( absint( $account_row->wp_user_id ) ?: '—' ) . '</td><td>' . esc_html( absint( $account_row->attempts ) ) . '</td><td>' . esc_html( $account_row->updated_at ) . '</td><td>';
					if ( in_array( $account_row->operation_type, array( 'link_account', 'unlink_account', 'replace_account', 'wordpress_account_delete' ), true ) ) {
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mtal_reconcile_account_operation"><input type="hidden" name="operation_id" value="' . esc_attr( $account_row->operation_id ) . '">';
						wp_nonce_field( 'mtal_reconcile_account_operation', 'mtal_account_recovery_nonce' );
						submit_button( 'بررسی و نهایی‌سازی', 'secondary', 'submit', false );
						echo '</form>';
					} else {
						echo '<span>حذف حساب فقط پس از تأیید عدم وجود حساب و سازگاری پرونده و Mapping قابل نهایی‌سازی است.</span>';
					}
					echo '</td></tr>';
				}
			}
			echo '</tbody></table>';
		}
		if ( is_wp_error( $rows ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $rows->get_error_message() ) . '</p></div></div>';
			return;
		}
		echo '<p>فقط عملیات شروع‌شده یا نیازمند بازیابی که حداقل پنج دقیقه از آخرین به‌روزرسانی آن‌ها گذشته باشد نمایش داده می‌شوند؛ حداکثر ۵۰ مورد.</p>';
		echo '<table class="widefat striped"><thead><tr><th>شناسه عملیات</th><th>وضعیت</th><th>مرحله ثبت‌شده</th><th>شناسه مشتری</th><th>شناسه حساب</th><th>تلاش</th><th>آخرین به‌روزرسانی UTC</th><th>اقدام</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="8">عملیات نیمه‌تمام قدیمی برای نمایش وجود ندارد.</td></tr>';
		} else {
			foreach ( $rows as $row ) {
				$result = json_decode( (string) $row->result_json, true );
				$stage = is_array( $result ) && ! empty( $result['stage'] ) ? sanitize_key( $result['stage'] ) : 'checkpoint_unavailable';
				$candidate = self::resolve_operation_subjects( $row );
				$can_reconcile = ! is_wp_error( $candidate );
				$display_customer_id = $can_reconcile ? absint( $candidate['customer_id'] ) : absint( $row->customer_id );
				$display_wp_user_id = $can_reconcile ? absint( $candidate['wp_user_id'] ) : absint( $row->wp_user_id );
				echo '<tr><td><code>' . esc_html( $row->operation_id ) . '</code></td><td>' . esc_html( $row->status ) . '</td><td><code>' . esc_html( $stage ) . '</code></td><td>' . esc_html( $display_customer_id ?: '—' ) . '</td><td>' . esc_html( $display_wp_user_id ?: '—' ) . '</td><td>' . esc_html( absint( $row->attempts ) ) . '</td><td>' . esc_html( $row->updated_at ) . '</td><td>';
				if ( $can_reconcile ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mtal_reconcile_identity_resolution"><input type="hidden" name="operation_id" value="' . esc_attr( $row->operation_id ) . '">';
					wp_nonce_field( 'mtal_reconcile_identity_resolution', 'mtal_identity_recovery_nonce' );
					submit_button( 'تطبیق و نهایی‌سازی', 'secondary', 'submit', false );
					echo '</form>';
				} else {
					echo '<span>شواهد کافی برای تطبیق خودکار وجود ندارد؛ بررسی دستی لازم است.</span>';
				}
				echo '</td></tr>';
			}
		}
		echo '</tbody></table></div>';
	}
}
