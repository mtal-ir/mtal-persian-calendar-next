<?php
/**
 * Administrator-only reconciliation for interrupted manager identity resolution.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Identity_Resolution_Recovery {

	const PAGE_SLUG = 'mtal-identity-resolution-recovery';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 95 );
		add_action( 'admin_post_mtal_reconcile_identity_resolution', array( __CLASS__, 'handle_reconcile' ) );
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
	 * Finalize only when all independently persisted identity/account links agree.
	 * This method never creates, deletes, relinks or transfers an account.
	 *
	 * @return true|WP_Error
	 */
	private static function reconcile( $operation_id ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', (string) $operation_id ) ) {
			return new WP_Error( 'mtal_identity_recovery_invalid_id', 'شناسه عملیات معتبر نیست.' );
		}
		$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
		if ( is_wp_error( $operation ) ) {
			return $operation;
		}
		if ( ! $operation || 'manager_customer_resolution' !== $operation->operation_type || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
			return new WP_Error( 'mtal_identity_recovery_not_pending', 'عملیات در وضعیت قابل بازیابی نیست.' );
		}
		$customer_id = absint( $operation->customer_id );
		$wp_user_id = absint( $operation->wp_user_id );
		if ( ! $customer_id || ! $wp_user_id ) {
			return new WP_Error( 'mtal_identity_recovery_checkpoint_missing', 'این عملیات پیش از ثبت شناسه‌های مشتری و حساب متوقف شده است؛ شواهد کافی برای تطبیق خودکار وجود ندارد و بررسی دستی لازم است.' );
		}
		$customer = MTAL_Customer_Registry::get_customer( $customer_id );
		if ( ! $customer || empty( $customer->phone ) ) {
			return new WP_Error( 'mtal_identity_recovery_customer_missing', 'پرونده مشتری یا شماره canonical آن قابل تأیید نیست؛ عملیات باز می‌ماند.' );
		}
		$locks = MTAL_Customer_Identity_Operations::acquire_locks(
			array(
				'operation_id' => $operation_id,
				'phone' => $customer->phone,
				'customer_id' => $customer_id,
				'wp_user_id' => $wp_user_id,
			)
		);
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		try {
			$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
			if ( is_wp_error( $operation ) || ! $operation || ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
				return new WP_Error( 'mtal_identity_recovery_state_changed', 'وضعیت عملیات هنگام دریافت قفل تغییر کرده است؛ دوباره فهرست را بررسی کنید.' );
			}
			$updated_timestamp = strtotime( (string) $operation->updated_at . ' UTC' );
			if ( ! $updated_timestamp || $updated_timestamp > time() - 300 ) {
				return new WP_Error( 'mtal_identity_recovery_not_stale', 'عملیات باید دست‌کم پنج دقیقه بدون تغییر مانده باشد تا وارد فرایند تطبیق شود.' );
			}
			if ( absint( $operation->customer_id ) !== $customer_id || absint( $operation->wp_user_id ) !== $wp_user_id ) {
				return new WP_Error( 'mtal_identity_recovery_checkpoint_changed', 'شناسه‌های ثبت‌شده در Journal تغییر کرده‌اند؛ تطبیق متوقف شد.' );
			}
			$customer = MTAL_Customer_Registry::get_customer( $customer_id );
			$user = get_userdata( $wp_user_id );
			if ( ! $customer || ! $user || absint( $customer->wp_user_id ) !== $wp_user_id ) {
				return new WP_Error( 'mtal_identity_recovery_registry_mismatch', 'پرونده مرکزی، حساب WordPress و legacy mirror با هم سازگار نیستند؛ عملیات باز می‌ماند.' );
			}
			$canonical = MTAL_Customer_Registry::normalize_phone( $customer->phone );
			$meta_key = class_exists( 'MTAL_Integration' ) ? MTAL_Integration::get_identity_phone_meta_key( $wp_user_id ) : '';
			$account_phone = $meta_key ? MTAL_Customer_Registry::normalize_phone( get_user_meta( $wp_user_id, $meta_key, true ) ) : new WP_Error( 'mtal_identity_phone_meta_missing', 'کلید شماره حساب قابل تأیید نیست.' );
			if ( is_wp_error( $canonical ) || is_wp_error( $account_phone ) || ! hash_equals( (string) $canonical, (string) $account_phone ) ) {
				return new WP_Error( 'mtal_identity_recovery_phone_mismatch', 'شماره canonical پرونده و شماره ثبت‌شده در حساب WordPress یکسان یا قابل تأیید نیست؛ عملیات باز می‌ماند.' );
			}
			$accounts_table = MTAL_Customer_Registry::accounts_table_name();
			$mapping = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$accounts_table} WHERE customer_id = %d AND wp_user_id = %d AND status = 'active' AND active_customer_id = %d AND active_wp_user_id = %d LIMIT 2",
					$customer_id,
					$wp_user_id,
					$customer_id,
					$wp_user_id
				)
			);
			if ( ! $mapping || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_identity_recovery_mapping_mismatch', 'نگاشت فعال و یکتای حساب قابل تأیید نیست؛ عملیات باز می‌ماند.' );
			}
			$mapping_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$accounts_table} WHERE (customer_id = %d AND status = 'active') OR (wp_user_id = %d AND status = 'active')",
					$customer_id,
					$wp_user_id
				)
			);
			if ( 1 !== $mapping_count || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_identity_recovery_mapping_conflict', 'بیش از یک نگاشت فعال یا خطای دیتابیس مشاهده شد؛ عملیات باز می‌ماند.' );
			}

			$required_tables = array(
				MTAL_Customer_Registry::table_name(),
				$accounts_table,
				MTAL_Customer_Registry::audit_table_name(),
				MTAL_Customer_Identity_Operations::table_name(),
			);
			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( $required_tables );
			if ( is_wp_error( $transaction ) ) {
				return $transaction;
			}
			// Re-read every mutable relation after transaction start while all shared locks remain held.
			$latest_customer = MTAL_Customer_Registry::get_customer( $customer_id );
			$latest_user = get_userdata( $wp_user_id );
			$latest_mapping = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id FROM {$accounts_table} WHERE id = %d AND customer_id = %d AND wp_user_id = %d AND status = 'active' AND active_customer_id = %d AND active_wp_user_id = %d LIMIT 1",
					absint( $mapping->id ), $customer_id, $wp_user_id, $customer_id, $wp_user_id
				)
			);
			$latest_mapping_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$accounts_table} WHERE (customer_id = %d AND status = 'active') OR (wp_user_id = %d AND status = 'active')",
					$customer_id, $wp_user_id
				)
			);
			$latest_phone = $latest_customer ? MTAL_Customer_Registry::normalize_phone( $latest_customer->phone ) : new WP_Error( 'mtal_identity_customer_missing', 'پرونده مشتری در دسترس نیست.' );
			$latest_account_phone = $meta_key ? MTAL_Customer_Registry::normalize_phone( get_user_meta( $wp_user_id, $meta_key, true ) ) : new WP_Error( 'mtal_identity_phone_meta_missing', 'کلید شماره حساب قابل تأیید نیست.' );
			if ( ! $latest_customer || ! $latest_user || absint( $latest_customer->wp_user_id ) !== $wp_user_id || ! $latest_mapping || 1 !== $latest_mapping_count || is_wp_error( $latest_phone ) || is_wp_error( $latest_account_phone ) || ! hash_equals( (string) $latest_phone, (string) $latest_account_phone ) || ! empty( $wpdb->last_error ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_identity_recovery_final_readback_failed', 'تطبیق نهایی داخل تراکنش با وضعیت جاری سازگار نیست؛ عملیات باز می‌ماند.' );
			}
			$audit = MTAL_Customer_Registry::record_audit_event(
				'manager_identity_resolution_reconciled',
				$customer_id,
				$wp_user_id,
				'success',
				array( 'method' => 'verified_existing_state', 'mapping_id' => absint( $mapping->id ) ),
				$operation_id
			);
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_identity_recovery_audit_failed', 'ثبت رویداد ممیزی انجام نشد؛ Journal تغییر نکرد.' );
			}
			$journal = MTAL_Customer_Identity_Operations::update_operation(
				$operation_id,
				'succeeded',
				array( 'customer_id' => $customer_id, 'wp_user_id' => $wp_user_id, 'mapping_id' => absint( $mapping->id ), 'outcome' => 'reconciled' )
			);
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

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$rows = MTAL_Customer_Identity_Operations::get_stale_identity_resolution_operations( 300, 50 );
		echo '<div class="wrap"><h1>بازیابی عملیات حل هویت مشتری</h1>';
		echo '<p>این ابزار فقط وضعیت موجود را تطبیق می‌دهد. هیچ حساب WordPress، پرونده مشتری، نگاشت یا مالکیتی ایجاد، حذف یا منتقل نمی‌شود.</p>';
		if ( isset( $_GET['recovery_result'] ) ) {
			$success = '1' === (string) wp_unslash( $_GET['recovery_result'] );
			$code = isset( $_GET['recovery_code'] ) ? sanitize_key( wp_unslash( $_GET['recovery_code'] ) ) : 'unknown';
			echo '<div class="notice ' . ( $success ? 'notice-success' : 'notice-warning' ) . ' inline"><p>' . ( $success ? 'عملیات پس از تطبیق کامل وضعیت موجود و ثبت Audit نهایی شد.' : 'عملیات نهایی نشد و بدون تغییر مالکیت باز ماند. کد: ' ) . ( $success ? '' : '<code>' . esc_html( $code ) . '</code>' ) . '</p></div>';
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
				$can_reconcile = absint( $row->customer_id ) && absint( $row->wp_user_id );
				echo '<tr><td><code>' . esc_html( $row->operation_id ) . '</code></td><td>' . esc_html( $row->status ) . '</td><td><code>' . esc_html( $stage ) . '</code></td><td>' . esc_html( absint( $row->customer_id ) ?: '—' ) . '</td><td>' . esc_html( absint( $row->wp_user_id ) ?: '—' ) . '</td><td>' . esc_html( absint( $row->attempts ) ) . '</td><td>' . esc_html( $row->updated_at ) . '</td><td>';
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
