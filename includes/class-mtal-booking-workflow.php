<?php
/**
 * WooCommerce booking approval workflow for MTAL Persian Calendar.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Workflow {
	const HOLD_MINUTES = 30;
	const CRON_HOOK = 'mtal_booking_expire_order';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_order_statuses' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ), 5 );
		add_filter( 'woocommerce_order_needs_payment', array( __CLASS__, 'prevent_expired_payment' ), 10, 3 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment', array( __CLASS__, 'add_delta_payment_status' ), 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_hpos_order_actions' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_booking_details_panel' ), 5 );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_order_statuses' ) );
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'handle_elementor_submission' ), 20, 2 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_order_metabox' ) );
		add_action( 'admin_post_mtal_booking_decision', array( __CLASS__, 'handle_admin_decision' ) );
		add_action( 'admin_post_mtal_booking_manual_payment', array( __CLASS__, 'handle_manual_payment_submission' ) );
		add_action( 'admin_post_mtal_my_account_booking_decision', array( __CLASS__, 'handle_my_account_booking_decision' ) );
		add_action( 'admin_post_mtal_my_account_booking_cancel', array( __CLASS__, 'handle_my_account_booking_cancellation' ) );
		add_action( 'wp_ajax_mtal_booking_active_request', array( __CLASS__, 'ajax_active_booking_request' ) );
		add_action( 'wp_ajax_mtal_booking_status', array( __CLASS__, 'ajax_booking_status' ) );
		add_action( 'wp_ajax_mtal_booking_cancel', array( __CLASS__, 'ajax_cancel_booking' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'expire_order' ), 10, 1 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'confirm_paid_booking' ) );
		add_action( 'mtal_booking_retry_payment_confirmation', array( __CLASS__, 'confirm_paid_booking' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'confirm_paid_booking' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'confirm_paid_booking' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'release_order_holds' ) );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'release_order_holds' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'release_order_holds' ) );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_booking_holds';
	}

	public static function activate() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			suite_id bigint(20) unsigned NOT NULL,
			stay_date char(10) NOT NULL,
			order_id bigint(20) unsigned NOT NULL,
			expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (suite_id,stay_date),
			KEY order_id (order_id),
			KEY expires_at (expires_at)
		) ENGINE=InnoDB {$charset};";
		dbDelta( $sql );
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		if ( 'InnoDB' !== $engine ) {
			$wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" );
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		}
		update_option( 'mtal_pc_booking_db_version', 'InnoDB' === $engine ? '2' : '1', false );
	}

	public static function maybe_upgrade() {
		if ( '2' !== get_option( 'mtal_pc_booking_db_version' ) ) {
			self::activate();
		}
	}

	public static function register_order_statuses() {
		register_post_status( 'wc-mtal-pending', array(
			'label' => 'در انتظار تأیید مدیر',
			'public' => false,
			'show_in_admin_all_list' => true,
			'show_in_admin_status_list' => true,
			'label_count' => _n_noop( 'در انتظار تأیید مدیر <span class="count">(%s)</span>', 'در انتظار تأیید مدیر <span class="count">(%s)</span>' ),
		) );
		register_post_status( 'wc-mtal-delta-pay', array(
			'label' => 'در انتظار پرداخت مابه‌التفاوت',
			'public' => false,
			'show_in_admin_all_list' => true,
			'show_in_admin_status_list' => true,
			'label_count' => _n_noop( 'در انتظار پرداخت مابه‌التفاوت <span class="count">(%s)</span>', 'در انتظار پرداخت مابه‌التفاوت <span class="count">(%s)</span>' ),
		) );
	}

	public static function add_order_statuses( $statuses ) {
		$statuses['wc-mtal-pending'] = 'در انتظار تأیید مدیر';
		$statuses['wc-mtal-delta-pay'] = 'در انتظار پرداخت مابه‌التفاوت';
		return $statuses;
	}

	/**
	 * Resolve an MTAL booking only when it belongs to the authenticated customer.
	 *
	 * @return WC_Order|false
	 */
	public static function get_customer_booking_order( $order_id ) {
		if ( ! is_user_logged_in() || ! function_exists( 'wc_get_order' ) ) {
			return false;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || absint( $order->get_customer_id() ) !== get_current_user_id() || ! absint( $order->get_meta( '_mtal_booking_suite_id' ) ) ) {
			return false;
		}
		return $order;
	}

	/**
	 * Validate the current customer's active booking before excluding its own holds.
	 *
	 * @return int Valid active order ID, or 0.
	 */
	public static function get_valid_active_booking_order_id( $order_id, $suite_id ) {
		$order_id = absint( $order_id );
		$suite_id = absint( $suite_id );
		if ( ! $order_id || ! $suite_id ) {
			return 0;
		}
		$order = self::get_customer_booking_order( $order_id );
		if ( ! $order || absint( $order->get_meta( '_mtal_booking_suite_id' ) ) !== $suite_id ) {
			return 0;
		}
		$expires = (int) $order->get_meta( '_mtal_booking_expires_at' );
		if ( $expires <= time() || $order->is_paid() || ! in_array( $order->get_status(), array( 'mtal-pending', 'pending' ), true ) ) {
			return 0;
		}
		return $order_id;
	}

	public static function is_date_held( $suite_id, $jalali_date, $exclude_order_id = 0 ) {
		global $wpdb;
		$table = self::table_name();
		$now = time();
		$exclude_order_id = absint( $exclude_order_id );
		$sql = "SELECT order_id FROM {$table} WHERE suite_id = %d AND stay_date = %s AND (expires_at = 0 OR expires_at > %d)";
		$args = array( absint( $suite_id ), $jalali_date, $now );
		if ( $exclude_order_id ) {
			$sql .= " AND order_id != %d";
			$args[] = $exclude_order_id;
		}
		$held = $wpdb->get_var( $wpdb->prepare( $sql . ' LIMIT 1', $args ) );
		return ! empty( $held );
	}

	public static function active_held_dates( $suite_id, $exclude_order_id = 0 ) {
		global $wpdb;
		$table = self::table_name();
		$now = time();
		$exclude_order_id = absint( $exclude_order_id );
		$sql = "SELECT stay_date FROM {$table} WHERE suite_id = %d AND (expires_at = 0 OR expires_at > %d)";
		$args = array( absint( $suite_id ), $now );
		if ( $exclude_order_id ) {
			$sql .= " AND order_id != %d";
			$args[] = $exclude_order_id;
		}
		$dates = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
		return is_array( $dates ) ? $dates : array();
	}

	/**
	 * Acquire a short-lived atomic submission lock for a suite.
	 *
	 * @return string|false Option name when acquired.
	 */
	private static function acquire_submission_lock( $suite_id ) {
		$lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
		return is_wp_error( $lock ) ? false : $lock;
	}

	private static function release_submission_lock( $key ) {
		MTAL_Calendar_Lock::release_suite( $key );
	}

	/**
	 * Serialize payment, expiry, cancellation and approval transitions for one order.
	 * MySQL advisory locks are connection-scoped and require no additional table.
	 *
	 * @return string|false Lock name when acquired.
	 */
	private static function acquire_order_transition_lock( $order_id ) {
		global $wpdb;
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return false;
		}
		$lock_name = 'mtal_order_' . substr( md5( $wpdb->prefix . '|' . $order_id ), 0, 40 );
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $acquired ) {
			return false;
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		$suite_id = $order ? absint( $order->get_meta( '_mtal_booking_suite_id' ) ) : 0;
		$suite_lock = $suite_id ? MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 ) : false;
		if ( $suite_id && is_wp_error( $suite_lock ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			return false;
		}

		return array(
			'order' => $lock_name,
			'suite' => $suite_lock,
		);
	}

	private static function release_order_transition_lock( $locks ) {
		global $wpdb;
		if ( is_array( $locks ) ) {
			if ( ! empty( $locks['suite'] ) ) {
				MTAL_Calendar_Lock::release_suite( $locks['suite'] );
			}
			if ( ! empty( $locks['order'] ) && is_string( $locks['order'] ) && preg_match( '/^mtal_order_[a-f0-9]{40}$/', $locks['order'] ) ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $locks['order'] ) );
			}
			return;
		}
		// Backward-compatible cleanup for any in-flight legacy caller.
		if ( is_string( $locks ) && preg_match( '/^mtal_order_[a-f0-9]{40}$/', $locks ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $locks ) );
		}
	}

	private static function claim_dates( $suite_id, $dates, $order_id, $expires_at ) {
		global $wpdb;
		$table = self::table_name();
		$now = time();
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'mtal_hold_transaction_start_failed', 'شروع تراکنش امن نگهداری تاریخ‌ها ممکن نشد؛ رزروی ثبت نشد.' );
		}
		$expired_deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE suite_id = %d AND expires_at > 0 AND expires_at <= %d", $suite_id, $now ) );
		if ( false === $expired_deleted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mtal_hold_cleanup_failed', 'پاک‌سازی نگهداری‌های منقضی‌شده انجام نشد؛ رزروی ثبت نشد.' );
		}
		foreach ( $dates as $date ) {
			$inserted = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$table} (suite_id, stay_date, order_id, expires_at) VALUES (%d, %s, %d, %d)",
				$suite_id, $date, $order_id, $expires_at
			) );
			if ( 1 !== (int) $inserted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'mtal_date_unavailable', 'بخشی از تاریخ‌های انتخابی در همین فاصله توسط درخواست دیگری رزرو موقت شده است. لطفاً تاریخ دیگری انتخاب کنید.' );
			}
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mtal_hold_transaction_commit_failed', 'ثبت نهایی نگهداری تاریخ‌ها انجام نشد؛ لطفاً وضعیت رزرو را بررسی کنید.' );
		}
		return true;
	}


	/**
	 * Create a manager-entered WooCommerce booking and claim its calendar nights.
	 *
	 * Availability is checked under the same canonical suite lock used by online
	 * submissions and Legacy booking writes. The agreed amount is never recalculated.
	 *
	 * @param array $data Booking data.
	 * @return WC_Order|WP_Error
	 */
	public static function create_manual_booking_order( $data ) {
		if ( ! is_array( $data ) || ! class_exists( 'MTAL_Manual_Booking_Order' ) || ! class_exists( 'MTAL_Booking_Pricing' ) || ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			return new WP_Error( 'mtal_manual_booking_dependencies_missing', 'پیش‌نیازهای ثبت رزرو دستی آماده نیستند.' );
		}

		$suite_id = isset( $data['suite_id'] ) ? absint( $data['suite_id'] ) : 0;
		if ( ! $suite_id || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			return new WP_Error( 'mtal_manual_booking_forbidden', 'برای ثبت رزرو در این سوئیت مجوز کافی ندارید.' );
		}

		$start = MTAL_Persian_Calendar::normalize_booking_date( $data['check_in'] ?? '' );
		$end   = MTAL_Persian_Calendar::normalize_booking_date( $data['check_out'] ?? '' );
		$guests = isset( $data['guests'] ) ? absint( $data['guests'] ) : 0;
		if ( ! $start || ! $end || is_wp_error( $start ) || is_wp_error( $end ) || empty( $start['jdn'] ) || empty( $end['jdn'] ) || $end['jdn'] <= $start['jdn'] || $guests < 1 || $guests > 65535 ) {
			return new WP_Error( 'mtal_manual_booking_invalid_stay', 'تاریخ ورود، خروج یا تعداد مسافران معتبر نیست.' );
		}

		$check_in = sprintf( '%04d/%02d/%02d', $start['year'], $start['month'], $start['day'] );
		$check_out = sprintf( '%04d/%02d/%02d', $end['year'], $end['month'], $end['day'] );
		$dates = array();
		for ( $jdn = $start['jdn']; $jdn < $end['jdn']; $jdn++ ) {
			$day = MTAL_Persian_Calendar::booking_jdn_to_jalali( $jdn );
			$dates[] = sprintf( '%04d/%02d/%02d', $day[0], $day[1], $day[2] );
		}

		$suite_lock = self::acquire_submission_lock( $suite_id );
		if ( ! $suite_lock ) {
			return new WP_Error( 'mtal_manual_booking_calendar_busy', 'تقویم این سوئیت هم‌زمان در حال تغییر است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}

		$order = false;
		try {
			// This canonical engine checks calendar rules, existing Woo holds,
			// confirmed Legacy manual bookings and supported booking horizons.
			// Its calculated price is deliberately ignored: the manager-agreed
			// amount remains authoritative for this manual booking.
			$availability = MTAL_Booking_Pricing::calculate_stay_price(
				$suite_id,
				$check_in,
				$check_out,
				$guests,
				0,
				3,
				true,
				0,
				true,
				0,
				true
			);
			if ( is_wp_error( $availability ) ) {
				return $availability;
			}

			$order_data = $data;
			$order_data['suite_id'] = $suite_id;
			$order_data['check_in'] = $check_in;
			$order_data['check_out'] = $check_out;
			$order_data['guests'] = $guests;
			$order = MTAL_Manual_Booking_Order::create_order( $order_data );
			if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
				return is_wp_error( $order ) ? $order : new WP_Error( 'mtal_manual_booking_order_create_failed', 'سفارش رزرو دستی ایجاد نشد.' );
			}

			$order_id = $order->get_id();
			$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
			if ( ! $expires || $expires <= time() ) {
				$order->update_status( 'cancelled', 'مهلت معتبر برای نگهداری تاریخ‌ها ایجاد نشد؛ سفارش لغو شد.' );
				return new WP_Error( 'mtal_manual_booking_expiry_invalid', 'مهلت ۳۰ دقیقه‌ای رزرو به‌درستی ایجاد نشد؛ سفارش لغو شد.' );
			}

			$claimed = self::claim_dates( $suite_id, $dates, $order_id, $expires );
			if ( is_wp_error( $claimed ) ) {
				$order->update_status( 'cancelled', $claimed->get_error_message() );
				self::release_order_holds( $order_id );
				return $claimed;
			}

			$cron_args = array( $order_id );
			$scheduled = wp_schedule_single_event( $expires, self::CRON_HOOK, $cron_args );
			if ( false === $scheduled && ! wp_next_scheduled( self::CRON_HOOK, $cron_args ) ) {
				$order->update_status( 'cancelled', 'زمان‌بندی انقضای رزرو انجام نشد؛ نگهداری تاریخ‌ها آزاد شد.' );
				self::release_order_holds( $order_id );
				return new WP_Error( 'mtal_manual_booking_expiry_schedule_failed', 'زمان‌بندی انقضای رزرو انجام نشد؛ سفارش لغو و تاریخ‌ها آزاد شدند.' );
			}

			if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
				MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_created', $order_id, array( 'source' => 'manual_booking' ) );
			}

			return $order;
		} catch ( Exception $exception ) {
			if ( $order instanceof WC_Order ) {
				$order->update_status( 'cancelled', 'خطای داخلی هنگام ثبت رزرو دستی؛ تاریخ‌ها آزاد شدند.' );
				self::release_order_holds( $order->get_id() );
			}
			return new WP_Error( 'mtal_manual_booking_creation_failed', 'ثبت رزرو دستی کامل نشد؛ سفارش احتمالی لغو و تاریخ‌ها آزاد شدند.' );
		} finally {
			self::release_submission_lock( $suite_lock );
		}
	}

	private static function extract_fields( $record ) {
		$raw = $record->get( 'fields' );
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $id => $field ) {
			$value = is_array( $field ) && isset( $field['value'] ) ? $field['value'] : '';
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			$value = strtr( $value, array( '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9' ) );
			$out[ sanitize_key( $id ) ] = $value;
		}
		return $out;
	}

	private static function find_date_range( $fields ) {
		foreach ( $fields as $value ) {
			if ( preg_match_all( '/\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}/u', $value, $matches ) && count( $matches[0] ) >= 2 ) {
				return array( str_replace( '-', '/', $matches[0][0] ), str_replace( '-', '/', $matches[0][1] ) );
			}
		}
		return false;
	}

	private static function find_field_value( $fields, $pattern ) {
		foreach ( $fields as $key => $value ) {
			if ( preg_match( $pattern, $key ) && '' !== $value ) {
				return $value;
			}
		}
		return '';
	}

	public static function handle_elementor_submission( $record, $handler ) {
		if ( ! is_user_logged_in() ) {
			if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( 'برای ثبت درخواست رزرو، ابتدا وارد حساب کاربری خود شوید.' );
			}
			return;
		}
		if ( ! function_exists( 'wc_create_order' ) || ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			return;
		}
		$verified_phone = MTAL_Integration::get_verified_mobile( get_current_user_id() );
		if ( is_wp_error( $verified_phone ) ) {
			if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( 'برای ثبت رزرو، شماره موبایل تأییدشده‌ای در حساب کاربری شما در دسترس نیست. لطفاً شماره خود را در سامانه ورود تأیید کنید و دوباره تلاش کنید.' );
			}
			return;
		}
		// Register the verified account in MTAL's shared customer identity layer.
		// Identity-link conflicts must never interrupt the established WooCommerce booking flow.
		$customer_identity = class_exists( 'MTAL_Customer_Registry' )
			? MTAL_Customer_Registry::link_current_verified_user( get_current_user_id(), $verified_phone )
			: false;

		$fields = self::extract_fields( $record );
		$suite_reference_id = isset( $fields['mtal_post_id'] ) ? absint( $fields['mtal_post_id'] ) : 0;
		$suite_id = $suite_reference_id ? MTAL_Persian_Calendar::resolve_suite_id( $suite_reference_id ) : 0;
		$range = self::find_date_range( $fields );
		$guests = isset( $fields['mtal_qty'] ) ? absint( $fields['mtal_qty'] ) : 0;
		if ( ! $suite_id || ! $range || $guests < 1 ) {
			if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$missing = array();
				if ( ! $suite_id ) $missing[] = 'شناسه سوئیت معتبر';
				if ( ! $range ) $missing[] = 'بازه تاریخ ورود و خروج';
				if ( $guests < 1 ) $missing[] = 'تعداد مسافران';
				$handler->add_error_message( 'اطلاعات رزرو به سرور نرسید یا ناقص است: ' . implode( '، ', $missing ) . '. فرم را بررسی کنید و دوباره ارسال نکنید؛ با پشتیبانی تماس بگیرید.' );
			}
			return;
		}
		$suite_is_public = class_exists( 'MTAL_Suite_Display_Resolver' ) && MTAL_Suite_Display_Resolver::is_published( $suite_id );
		if ( ! $suite_is_public ) {
			if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( 'سوئیت انتخاب‌شده معتبر یا منتشرشده نیست؛ لطفاً صفحه سوئیت را دوباره بارگذاری کنید.' );
			}
			return;
		}
		// The canonical suite ID is used for all calendar coordination and order metadata.
		// Normalize and validate the stay before creating any WooCommerce order.
		$start = MTAL_Persian_Calendar::normalize_booking_date( $range[0] );
		$end = MTAL_Persian_Calendar::normalize_booking_date( $range[1] );
		if ( ! $start || ! $end || $end['jdn'] <= $start['jdn'] ) {
			if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( 'بازه تاریخ انتخابی معتبر نیست؛ لطفاً تاریخ‌ها را دوباره انتخاب کنید.' );
			}
			return;
		}
		$dates = array();
		for ( $jdn = $start['jdn']; $jdn < $end['jdn']; $jdn++ ) {
			$day = MTAL_Persian_Calendar::booking_jdn_to_jalali( $jdn );
			$dates[] = sprintf( '%04d/%02d/%02d', $day[0], $day[1], $day[2] );
		}
		foreach ( $dates as $date ) {
			if ( self::is_date_held( $suite_id, $date ) ) {
				if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
					$handler->add_error_message( 'بخشی از تاریخ‌های انتخابی هم‌اکنون در درخواست رزرو دیگری نگه داشته شده است. سفارش جدیدی ساخته نشد؛ لطفاً تاریخ دیگری انتخاب کنید.' );
				}
				return;
			}
		}

		// Serialize submissions for the same suite to prevent rapid duplicate requests
		// from creating multiple orders before the date-hold transaction is committed.
		$submission_lock = self::acquire_submission_lock( $suite_id );
		if ( ! $submission_lock ) {
			if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( 'درخواست رزرو دیگری برای این سوئیت هم‌زمان در حال ثبت است؛ چند لحظه صبر کنید و وضعیت را بررسی کنید.' );
			}
			return;
		}

		try {
		// Recheck availability after acquiring the lock; another request may have
		// completed between the first check and lock acquisition.
		foreach ( $dates as $date ) {
			if ( self::is_date_held( $suite_id, $date ) ) {
						if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
					$handler->add_error_message( 'بخشی از تاریخ‌های انتخابی هم‌اکنون رزرو موقت شده است. سفارش جدیدی ساخته نشد؛ لطفاً تاریخ دیگری انتخاب کنید.' );
				}
				return;
			}
		}

		// Recompute the authoritative price and snapshot only after acquiring the
		// same suite lock used by calendar-rule writes and manager reservation edits.
		$price = MTAL_Persian_Calendar::calculate_stay_price( $suite_id, $range[0], $range[1], $guests );
		if ( is_wp_error( $price ) ) {
				if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( $price->get_error_message() );
			}
			return;
		}

		$pricing_snapshot = MTAL_Booking_Pricing_Snapshot::create( $price, get_woocommerce_currency() );
		if ( is_wp_error( $pricing_snapshot ) ) {
				if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( $pricing_snapshot->get_error_message() );
			}
			return;
		}

		$expires = time() + ( self::HOLD_MINUTES * MINUTE_IN_SECONDS );
		try {
			$order = wc_create_order( array( 'customer_id' => get_current_user_id() ) );
		} catch ( Exception $e ) {
				if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( 'ساخت سفارش در ووکامرس انجام نشد. لطفاً با پشتیبانی تماس بگیرید.' );
			}
			return;
		}
		if ( is_wp_error( $order ) || ! $order ) {
				if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( 'ووکامرس نتوانست سفارش رزرو را ایجاد کند. لطفاً با پشتیبانی تماس بگیرید.' );
			}
			return;
		}

		$item = new WC_Order_Item_Fee();
		$item->set_name( 'درخواست رزرو - ' . get_the_title( $suite_id ) );
		$item->set_amount( (float) $price['totalPrice'] );
		$item->set_total( (float) $price['totalPrice'] );
		$item->set_tax_status( 'none' );
		$order->add_item( $item );

		$name = isset( $fields['fullname'] ) ? $fields['fullname'] : '';
		$email = self::find_field_value( $fields, '/email/i' );
		if ( $name ) {
			$order->set_billing_first_name( sanitize_text_field( $name ) );
		}
		$order->set_billing_phone( $verified_phone );
		if ( $email && is_email( $email ) ) {
			$order->set_billing_email( sanitize_email( $email ) );
		}
		$order->set_currency( get_woocommerce_currency() );
		$order->calculate_totals( false );
		if ( is_object( $customer_identity ) && ! is_wp_error( $customer_identity ) && ! empty( $customer_identity->id ) ) {
			$order->update_meta_data( '_mtal_customer_id', absint( $customer_identity->id ) );
		}
		$order->update_meta_data( '_mtal_booking_suite_id', $suite_id );
		$order->update_meta_data( '_mtal_booking_check_in', $range[0] );
		$order->update_meta_data( '_mtal_booking_check_out', $range[1] );
		$order->update_meta_data( '_mtal_booking_guests', $guests );
		$order->update_meta_data( '_mtal_booking_expires_at', $expires );
		$order->update_meta_data( '_mtal_booking_total', (int) $price['totalPrice'] );
		MTAL_Booking_Pricing_Snapshot::save_to_order( $order, $pricing_snapshot );
		$order->save();

		$claimed = self::claim_dates( $suite_id, $dates, $order->get_id(), $expires );
		if ( is_wp_error( $claimed ) ) {
			$order->update_status( 'cancelled', $claimed->get_error_message() );
				if ( is_object( $handler ) && method_exists( $handler, 'add_error_message' ) ) {
				$handler->add_error_message( $claimed->get_error_message() );
			}
			return;
		}
		} finally {
			self::release_submission_lock( $submission_lock );
		}

		$order->update_status( 'mtal-pending', 'درخواست رزرو ثبت شد؛ مهلت تصمیم‌گیری و پرداخت ۳۰ دقیقه است.' );
		if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
			MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_created', $order->get_id(), array( 'source' => 'booking_submission' ) );
		}
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( $expires, self::CRON_HOOK, array( $order->get_id() ) );
		}
		if ( is_object( $handler ) && method_exists( $handler, 'add_response_data' ) ) {
			$handler->add_response_data( 'mtal_booking_order_id', $order->get_id() );
			$handler->add_response_data( 'mtal_booking_expires_at', $expires );
			$handler->add_response_data( 'mtal_booking_check_in', $range[0] );
			$handler->add_response_data( 'mtal_booking_check_out', $range[1] );
			$handler->add_response_data( 'mtal_booking_guests', $guests );
		}
	}

	/**
	 * Return the latest unexpired booking request owned by the current customer.
	 * No bearer token or data from browser storage is needed to restore the request.
	 */
	public static function ajax_active_booking_request() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'برای بازیابی رزرو فعال، ابتدا وارد حساب کاربری خود شوید.' ), 401 );
		}
		check_ajax_referer( 'mtal_calendar_rules_nonce', 'nonce' );
		$orders = wc_get_orders( array(
			'customer_id' => get_current_user_id(),
			'status'      => array( 'mtal-pending', 'pending' ),
			'limit'       => 20,
			'orderby'     => 'date',
			'order'       => 'DESC',
			'return'      => 'objects',
		) );
		foreach ( $orders as $order ) {
			if ( ! $order || absint( $order->get_customer_id() ) !== get_current_user_id() || $order->is_paid() || ! absint( $order->get_meta( '_mtal_booking_suite_id' ) ) ) {
				continue;
			}
			$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
			if ( ! $expires || $expires <= time() ) {
				continue;
			}
			wp_send_json_success( array(
				'booking' => array(
					'orderId'  => $order->get_id(),
					'expiresAt' => $expires,
					'checkIn'  => (string) $order->get_meta( '_mtal_booking_check_in' ),
					'checkOut' => (string) $order->get_meta( '_mtal_booking_check_out' ),
					'guests'   => (int) $order->get_meta( '_mtal_booking_guests' ),
					'postId'   => (int) $order->get_meta( '_mtal_booking_suite_id' ),
					'status'   => $order->get_status(),
				),
			) );
		}
		wp_send_json_success( array( 'booking' => null ) );
	}

	public static function ajax_cancel_booking() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'برای لغو درخواست رزرو، ابتدا وارد حساب کاربری خود شوید.' ), 401 );
		}
		check_ajax_referer( 'mtal_calendar_rules_nonce', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order = self::get_customer_booking_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => 'درخواست رزرو پیدا نشد یا متعلق به حساب کاربری شما نیست.' ), 403 );
		}
		$attempt_key = 'mtal_cancel_attempts_' . $order_id . '_' . get_current_user_id();
		$attempts = (int) get_transient( $attempt_key );
		if ( $attempts >= 3 ) {
			wp_send_json_error( array( 'message' => 'حداکثر ۳ بار تلاش برای لغو این درخواست مجاز است.' ), 429 );
		}
		set_transient( $attempt_key, $attempts + 1, DAY_IN_SECONDS );

		$lock_name = self::acquire_order_transition_lock( $order_id );
		if ( ! $lock_name ) {
			wp_send_json_error( array( 'message' => 'رزرو هم‌زمان در حال تغییر است؛ چند لحظه بعد دوباره تلاش کنید.' ), 409 );
		}
		$response = array( 'success' => false, 'message' => 'این درخواست دیگر قابل لغو نیست؛ ممکن است پرداخت آن انجام شده یا رزرو نهایی شده باشد.' );
		$status_code = 409;
		try {
			$order = self::get_customer_booking_order( $order_id );
			if ( ! $order ) {
				$status_code = 403;
				$response['message'] = 'درخواست رزرو پیدا نشد یا متعلق به حساب کاربری شما نیست.';
			} elseif ( in_array( $order->get_status(), array( 'mtal-pending', 'pending' ), true ) && ! $order->is_paid() && ! $order->get_meta( '_mtal_booking_cancelled_at' ) ) {
				$order->update_meta_data( '_mtal_booking_cancelled_at', time() );
				$order->update_meta_data( '_mtal_booking_cancelled_by', get_current_user_id() );
				$order->update_meta_data( '_mtal_booking_cancel_reason', 'لغو توسط مشتری' );
				$order->save();
				$order->update_status( 'cancelled', 'درخواست توسط کاربر از طریق صفحه رزرو لغو شد؛ تاریخ‌ها آزاد شدند.' );
				self::release_order_holds( $order_id );
				if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
					MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_cancelled_by_guest', $order_id, array( 'source' => 'customer_cancellation' ) );
				}
				$response = array( 'success' => true, 'message' => 'درخواست شما لغو شد و تاریخ‌های انتخابی آزاد شدند.' );
				$status_code = 200;
			}
		} finally {
			self::release_order_transition_lock( $lock_name );
		}
		if ( $response['success'] ) {
			wp_send_json_success( array( 'message' => $response['message'] ) );
		}
		wp_send_json_error( array( 'message' => $response['message'] ), $status_code );
	}

	public static function ajax_booking_status() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'برای پیگیری رزرو، ابتدا وارد حساب کاربری خود شوید.' ), 401 );
		}
		check_ajax_referer( 'mtal_calendar_rules_nonce', 'nonce' );
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order = self::get_customer_booking_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => 'درخواست رزرو پیدا نشد یا متعلق به حساب کاربری شما نیست.' ), 403 );
		}
		$status = $order->get_status();
		$pricing_snapshot = $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true );
		$pricing_revisions = $order->get_meta( MTAL_Booking_Pricing_Snapshot::REVISIONS_META_KEY, true );
		if ( is_array( $pricing_revisions ) && ! empty( $pricing_revisions ) ) {
			$latest_revision = end( $pricing_revisions );
			if ( is_array( $latest_revision ) && ! empty( $latest_revision['snapshot'] ) && is_array( $latest_revision['snapshot'] ) ) {
				$pricing_snapshot = $latest_revision['snapshot'];
			}
		}
		$pricing_summary = array();
		if ( is_array( $pricing_snapshot ) && ! empty( $pricing_snapshot['totals'] ) && is_array( $pricing_snapshot['totals'] ) ) {
			$base_accommodation = max( 0, (float) ( isset( $pricing_snapshot['totals']['base_accommodation'] ) ? $pricing_snapshot['totals']['base_accommodation'] : 0 ) );
			$long_stay_discount = max( 0, (float) ( isset( $pricing_snapshot['totals']['long_stay_discount'] ) ? $pricing_snapshot['totals']['long_stay_discount'] : 0 ) );
			$periodic_campaigns = array();
			if ( ! empty( $pricing_snapshot['nights'] ) && is_array( $pricing_snapshot['nights'] ) ) {
				foreach ( $pricing_snapshot['nights'] as $snapshot_night ) {
					if ( ! empty( $snapshot_night['campaign']['title'] ) ) {
						$campaign_id = isset( $snapshot_night['campaign']['id'] ) ? sanitize_key( $snapshot_night['campaign']['id'] ) : '';
						$campaign_key = $campaign_id ? $campaign_id : sanitize_title( $snapshot_night['campaign']['title'] );
						$periodic_campaigns[ $campaign_key ] = sanitize_text_field( $snapshot_night['campaign']['title'] );
					}
				}
			}
			$pricing_summary = array(
				'longStayDiscountTotal' => $long_stay_discount,
				'longStayDiscountPercentage' => $base_accommodation > 0 ? round( ( $long_stay_discount / $base_accommodation ) * 100, 2 ) : 0,
				'manualDiscountTotal' => max( 0, (float) ( isset( $pricing_snapshot['totals']['manual_discount'] ) ? $pricing_snapshot['totals']['manual_discount'] : 0 ) ),
				'periodicDiscountTotal' => max( 0, (float) ( isset( $pricing_snapshot['totals']['campaign_discount'] ) ? $pricing_snapshot['totals']['campaign_discount'] : 0 ) ),
				'periodicDiscountCampaignTitles' => array_values( $periodic_campaigns ),
				'accommodationTotal' => max( 0, (float) ( isset( $pricing_snapshot['totals']['accommodation_total'] ) ? $pricing_snapshot['totals']['accommodation_total'] : 0 ) ),
				'extraGuestsTotal' => max( 0, (float) ( isset( $pricing_snapshot['totals']['extra_guests_total'] ) ? $pricing_snapshot['totals']['extra_guests_total'] : 0 ) ),
				'grandTotal' => max( 0, (float) ( isset( $pricing_snapshot['totals']['grand_total'] ) ? $pricing_snapshot['totals']['grand_total'] : 0 ) ),
			);
		}
		$messages = array(
			'mtal-pending' => 'درخواست شما ثبت شده و در انتظار بررسی مدیر است.',
			'pending' => 'درخواست شما تأیید شد؛ برای تکمیل رزرو، پرداخت را انجام دهید.',
			'cancelled' => 'درخواست رزرو شما رد یا منقضی شد و تاریخ‌ها آزاد شدند.',
			'processing' => 'پرداخت شما دریافت شد و رزرو تأیید شده است.',
			'completed' => 'رزرو شما با موفقیت تأیید شد.',
			'on-hold' => 'پرداخت/رزرو شما نیازمند بررسی مدیر است.',
		);
		wp_send_json_success( array(
			'status' => $status,
			'statusLabel' => wc_get_order_status_name( $status ),
			'message' => isset( $messages[ $status ] ) ? $messages[ $status ] : 'وضعیت درخواست شما: ' . wc_get_order_status_name( $status ),
			'expiresAt' => (int) $order->get_meta( '_mtal_booking_expires_at' ),
				'paymentUrl' => ( 'pending' === $status && ! $order->is_paid() && ( ! (int) $order->get_meta( '_mtal_booking_expires_at' ) || (int) $order->get_meta( '_mtal_booking_expires_at' ) > time() ) ) ? $order->get_checkout_payment_url() : '',
			'checkIn' => (string) $order->get_meta( '_mtal_booking_check_in' ),
			'checkOut' => (string) $order->get_meta( '_mtal_booking_check_out' ),
			'guests' => (int) $order->get_meta( '_mtal_booking_guests' ),
			'suiteId' => (int) $order->get_meta( '_mtal_booking_suite_id' ),
			'pricing' => $pricing_summary,
			'currencySymbol' => function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol( $order->get_currency() ) : '',
			'isFinal' => ! in_array( $status, array( 'mtal-pending', 'pending' ), true ),
		) );
	}

	private static function email_booking_decision( $order, $approved ) {
		$email = $order->get_billing_email();
		if ( ! $email || ! is_email( $email ) || ! function_exists( 'WC' ) || ! WC()->mailer() ) return;
		$subject = $approved ? 'درخواست رزرو شما تأیید شد' : 'وضعیت درخواست رزرو شما';
		$message = $approved
			? 'درخواست رزرو شما تأیید شد. برای تکمیل رزرو، از طریق لینک زیر پرداخت را انجام دهید: ' . $order->get_checkout_payment_url()
			: 'متأسفانه درخواست رزرو شما تأیید نشد و تاریخ‌های انتخابی آزاد شدند. برای اطلاعات بیشتر با پشتیبانی تماس بگیرید.';
		wp_mail( $email, $subject, $message, array( 'Content-Type: text/plain; charset=UTF-8' ) );
	}

	public static function add_order_metabox() {
		add_meta_box(
			'mtal-booking-decision',
			'مدیریت درخواست رزرو',
			array( __CLASS__, 'render_order_metabox' ),
			'shop_order',
			'side',
			'high'
		);
	}

	public static function render_order_metabox( $post ) {
		$order = wc_get_order( $post->ID );
		if ( ! $order || ! $order->get_meta( '_mtal_booking_suite_id' ) ) {
			echo '<p>این سفارش مربوط به رزرو تقویم MTAL نیست.</p>';
			return;
		}
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			return;
		}
		self::render_booking_details_panel( $order );
		$status = $order->get_status();
		if ( MTAL_Manual_Booking_Order::SOURCE_MANUAL === $order->get_meta( MTAL_Manual_Booking_Order::SOURCE_META_KEY )
			&& 'pending' === $status
			&& 'approved' === $order->get_meta( '_mtal_booking_approval_state' ) ) {
			self::render_manual_payment_form( $order );
			return;
		}
		if ( 'mtal-pending' !== $status ) {
			echo '<p>وضعیت فعلی: ' . esc_html( wc_get_order_status_name( $status ) ) . '</p>';
			return;
		}
		$url = admin_url( 'admin-post.php?action=mtal_booking_decision&order_id=' . $order->get_id() );
		$nonce = wp_create_nonce( 'mtal_booking_decision_' . $order->get_id() );
		echo '<p><a class="button button-primary" href="' . esc_url( add_query_arg( array( 'decision' => 'approve', '_wpnonce' => $nonce ), $url ) ) . '">تأیید درخواست و ارسال لینک پرداخت</a></p>';
		echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'decision' => 'reject', '_wpnonce' => $nonce ), $url ) ) . '" onclick="return confirm(\'درخواست رد و تاریخ‌ها آزاد شوند؟\')">رد درخواست و آزادسازی تاریخ‌ها</a></p>';
	}


	/**
	 * Display the booking metadata stored on the WooCommerce order.
	 * Shared by the HPOS order screen and the legacy order metabox.
	 */
	public static function render_booking_details_panel( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || ! $order->get_meta( '_mtal_booking_suite_id' ) ) {
			return;
		}
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			return;
		}
		$suite_name = get_the_title( $suite_id );
		$suite_name = $suite_name ? $suite_name : 'سوئیت #' . $suite_id;
		$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
		$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
		$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
		$total = $order->get_meta( '_mtal_booking_total' );
		$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
		echo '<div class="mtal-booking-order-details"><h3>جزئیات رزرو تقویم MTAL</h3><table class="widefat striped"><tbody>';
		$rows = array(
			'سوئیت' => $suite_name,
			'تاریخ ورود' => $check_in ? $check_in : '—',
			'تاریخ خروج' => $check_out ? $check_out : '—',
			'تعداد نفرات' => $guests ? $guests . ' نفر' : '—',
			'مبلغ رزرو' => null !== $total && '' !== $total ? wp_strip_all_tags( MTAL_Persian_Calendar::format_price_persian( (float) $total, array( 'currency' => $order->get_currency() ) ) ) : wp_strip_all_tags( MTAL_Persian_Calendar::format_price_persian( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ),
			'وضعیت سفارش' => wc_get_order_status_name( $order->get_status() ),
			'مهلت درخواست/پرداخت' => $expires ? wp_date( 'Y-m-d H:i:s', $expires ) : '—',
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th style="width:35%">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function render_hpos_order_actions( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || ! $order->get_meta( '_mtal_booking_suite_id' ) ) {
			return;
		}
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			return;
		}
		if ( MTAL_Manual_Booking_Order::SOURCE_MANUAL === $order->get_meta( MTAL_Manual_Booking_Order::SOURCE_META_KEY )
			&& 'pending' === $order->get_status()
			&& 'approved' === $order->get_meta( '_mtal_booking_approval_state' ) ) {
			self::render_manual_payment_form( $order );
			return;
		}
		if ( 'mtal-pending' !== $order->get_status() ) {
			return;
		}
		$order_id = $order->get_id();
		$base = admin_url( 'admin-post.php?action=mtal_booking_decision&order_id=' . $order_id );
		$nonce = wp_create_nonce( 'mtal_booking_decision_' . $order_id );
		echo '<p><strong>درخواست رزرو MTAL</strong></p>';
		echo '<p><a class="button button-primary" href="' . esc_url( add_query_arg( array( 'decision' => 'approve', '_wpnonce' => $nonce ), $base ) ) . '">تأیید و ارسال لینک پرداخت</a> ';
		echo '<a class="button" href="' . esc_url( add_query_arg( array( 'decision' => 'reject', '_wpnonce' => $nonce ), $base ) ) . '">رد و آزادسازی تاریخ‌ها</a></p>';
	}

	/**
	 * Render the final full-payment action for an approved manual booking.
	 *
	 * @param WC_Order $order Booking order.
	 * @return void
	 */
	public static function render_manual_payment_form( $order ) {
		if ( ! $order instanceof WC_Order
			|| MTAL_Manual_Booking_Order::SOURCE_MANUAL !== $order->get_meta( MTAL_Manual_Booking_Order::SOURCE_META_KEY )
			|| 'pending' !== $order->get_status()
			|| 'approved' !== $order->get_meta( '_mtal_booking_approval_state' )
			|| $order->is_paid()
			|| $order->get_meta( '_mtal_booking_cancelled_at' )
			|| absint( $order->get_meta( '_mtal_booking_expires_at' ) ) <= time() ) {
			return;
		}
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			return;
		}
		$action_url = admin_url( 'admin-post.php' );
		echo '<div class="mtal-manual-payment-finalization"><h3>تأیید نهایی و ثبت تسویه حضوری</h3>';
		echo '<p>این عملیات فقط پس از دریافت کامل مبلغ رزرو از مسافر انجام شود. با ثبت موفق، سفارش paid و completed می‌شود و لینک پرداخت آنلاین غیرفعال خواهد شد.</p>';
		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_manual_payment">';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">';
		wp_nonce_field( 'mtal_booking_manual_payment_' . $order->get_id() );
		echo '<label for="mtal-manual-payment-method-' . esc_attr( $order->get_id() ) . '">روش دریافت وجه کامل</label> ';
		echo '<select required name="payment_method" id="mtal-manual-payment-method-' . esc_attr( $order->get_id() ) . '">';
		echo '<option value="">انتخاب روش پرداخت</option><option value="cash">نقدی</option><option value="pos">کارت‌خوان</option><option value="bank_transfer">واریز بانکی تأییدشده</option>';
		echo '</select> ';
		echo '<button type="submit" class="button button-primary" onclick="return confirm(\'تأیید می‌کنید کل مبلغ این رزرو را دریافت کرده‌اید؟ این عملیات لینک پرداخت آنلاین را غیرفعال می‌کند.\')">تأیید نهایی پس از دریافت کامل وجه</button>';
		echo '</form></div>';
	}

	/**
	 * Handle the manager's final manual-payment action.
	 */
	public static function handle_manual_payment_submission() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$payment_method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '';
		if ( ! $order_id ) {
			wp_die( 'سفارش معتبر نیست.', '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'mtal_booking_manual_payment_' . $order_id );
		$result = self::finalize_manual_payment( $order_id, $payment_method );
		$redirect = wp_get_referer();
		if ( ! $redirect && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$redirect = wc_get_account_endpoint_url( 'mtal-bookings' );
		}
		if ( ! $redirect ) {
			$redirect = admin_url( 'admin.php?page=mtal-booking-management' );
		}
		$notice = is_wp_error( $result ) ? $result->get_error_code() : 'manual_payment_saved';
		wp_safe_redirect( add_query_arg( 'mtal_booking_notice', $notice, $redirect ) );
		exit;
	}

	public static function add_delta_payment_status( $statuses, $order ) {
		if ( $order instanceof WC_Order && $order->get_meta( '_mtal_booking_edit_delta_for' ) && 'mtal-delta-pay' === $order->get_status() ) {
			$statuses[] = 'mtal-delta-pay';
		}
		return array_values( array_unique( $statuses ) );
	}

	public static function prevent_expired_payment( $needs_payment, $order, $valid_statuses ) {
		if ( $order && $order->get_meta( '_mtal_booking_edit_delta_for' ) ) {
			$delta_expires = absint( $order->get_meta( '_mtal_booking_edit_delta_expires_at' ) );
			if ( 'yes' === $order->get_meta( '_mtal_booking_edit_delta_expired' ) || 'yes' === $order->get_meta( '_mtal_booking_edit_delta_failed' ) || 'yes' === $order->get_meta( '_mtal_booking_edit_delta_cancelled' ) || ! $delta_expires || $delta_expires <= time() ) {
				return false;
			}
		}
		if ( $order && $order->get_meta( '_mtal_booking_suite_id' ) ) {
			if ( 'yes' === $order->get_meta( '_mtal_booking_manual_payment_finalizing' ) || 'yes' === $order->get_meta( '_mtal_booking_manual_payment_finalized' ) || $order->is_paid() ) {
				return false;
			}
			if ( $order->get_meta( '_mtal_booking_cancelled_at' ) ) {
				return false;
			}
			$expires = (int) $order->get_meta( '_mtal_booking_expires_at' );
			if ( $expires && $expires <= time() ) {
				return false;
			}
		}
		return $needs_payment;
	}

	/**
	 * Apply an approval or rejection to a pending MTAL booking.
	 *
	 * @return true|WP_Error
	 */
	private static function apply_booking_decision( $order_id, $decision ) {
		$order_id = absint( $order_id );
		$lock_name = self::acquire_order_transition_lock( $order_id );
		if ( ! $lock_name ) {
			return new WP_Error( 'mtal_booking_transition_busy', 'این رزرو هم‌زمان در حال تغییر است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}

		try {
			$order = wc_get_order( $order_id );
			$suite_id = $order ? absint( $order->get_meta( '_mtal_booking_suite_id' ) ) : 0;
			if ( ! $order || ! $suite_id ) {
				return new WP_Error( 'mtal_booking_not_found', 'رزرو معتبر پیدا نشد.' );
			}
			if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
				return new WP_Error( 'mtal_booking_forbidden', 'شما به مدیریت این سوئیت دسترسی ندارید.' );
			}
			if ( 'mtal-pending' !== $order->get_status() || $order->is_paid() || $order->get_meta( '_mtal_booking_cancelled_at' ) ) {
				return new WP_Error( 'mtal_booking_not_pending', 'این درخواست دیگر در انتظار تصمیم مدیر نیست یا پرداخت آن انجام شده است.' );
			}

			$expires = (int) $order->get_meta( '_mtal_booking_expires_at' );
			if ( ! $expires || $expires <= time() ) {
				$order->update_meta_data( '_mtal_booking_cancelled_at', time() );
				$order->update_meta_data( '_mtal_booking_cancelled_by', 0 );
				$order->update_meta_data( '_mtal_booking_cancel_reason', 'انقضای مهلت تصمیم‌گیری' );
				$order->save();
				$order->update_status( 'cancelled', 'مهلت ۳۰ دقیقه‌ای درخواست به پایان رسید؛ تاریخ‌ها آزاد شدند.' );
				self::release_order_holds( $order_id );
				return new WP_Error( 'mtal_booking_expired', 'مهلت این درخواست به پایان رسیده و تاریخ‌ها آزاد شدند.' );
			}

			if ( 'reject' === $decision ) {
				$order->update_meta_data( '_mtal_booking_cancelled_at', time() );
				$order->update_meta_data( '_mtal_booking_cancelled_by', get_current_user_id() );
				$order->update_meta_data( '_mtal_booking_cancel_reason', 'درخواست رزرو توسط مدیر رد شد' );
				$order->save();
				$order->update_status( 'cancelled', 'درخواست رزرو توسط مدیر رد شد؛ تاریخ‌ها آزاد شدند.' );
				self::release_order_holds( $order_id );
				self::email_booking_decision( $order, false );
				if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
					MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_rejected', $order_id, array( 'source' => 'manager_decision' ) );
				}
			} elseif ( 'approve' === $decision ) {
				if ( MTAL_Manual_Booking_Order::SOURCE_MANUAL === $order->get_meta( MTAL_Manual_Booking_Order::SOURCE_META_KEY ) ) {
					$order->update_meta_data( '_mtal_booking_approval_state', 'approved' );
					$order->update_meta_data( '_mtal_booking_approved_at', time() );
					$order->update_meta_data( '_mtal_booking_approved_by', get_current_user_id() );
					$order->save();
				}
				$order->update_status( 'pending', 'درخواست توسط مدیر تأیید شد؛ لینک پرداخت برای مشتری فعال است.' );
				$order->add_order_note( 'لینک پرداخت: ' . $order->get_checkout_payment_url() );
				self::email_booking_decision( $order, true );
				if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
					MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_approved', $order_id, array( 'source' => 'manager_decision' ) );
				}
			} else {
				return new WP_Error( 'mtal_booking_invalid_decision', 'عملیات درخواستی معتبر نیست.' );
			}
			return true;
		} finally {
			self::release_order_transition_lock( $lock_name );
		}
	}

	/**
	 * Handle decisions submitted from the privileged My Account endpoint.
	 * This front-end action deliberately uses POST and a per-order nonce.
	 */
	public static function handle_my_account_booking_decision() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$can_manage = class_exists( 'MTAL_Booking_Admin' )
			? MTAL_Booking_Admin::current_user_can_manage_bookings()
			: ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );

		if ( ! $can_manage || ! $order_id || ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			wp_die( 'دسترسی غیرمجاز است.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_my_account_booking_decision_' . $order_id );

		$result = self::apply_booking_decision( $order_id, $decision );
		$redirect = wp_get_referer();
		if ( ! $redirect && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$redirect = wc_get_account_endpoint_url( 'mtal-bookings' );
		}
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'mtal_booking_notice', $result->get_error_code(), $redirect );
		} else {
			$redirect = add_query_arg( 'mtal_booking_notice', 'decision_saved', $redirect );
		}
		wp_safe_redirect( $redirect );
		exit;
	}


	/**
	 * Cancel an MTAL booking from the privileged account-management endpoint.
	 *
	 * @return true|WP_Error
	 */
	private static function apply_manager_cancellation( $order_id, $reason ) {
		$order_id = absint( $order_id );
		$lock_name = self::acquire_order_transition_lock( $order_id );
		if ( ! $lock_name ) {
			return new WP_Error( 'mtal_booking_transition_busy', 'این رزرو هم‌زمان در حال تغییر است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}

		try {
			$order = wc_get_order( $order_id );
			$suite_id = $order ? absint( $order->get_meta( '_mtal_booking_suite_id' ) ) : 0;
			if ( ! $order || ! $suite_id ) {
				return new WP_Error( 'mtal_booking_not_found', 'رزرو معتبر پیدا نشد.' );
			}
			if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
				return new WP_Error( 'mtal_booking_forbidden', 'شما به مدیریت این سوئیت دسترسی ندارید.' );
			}

			$allowed_statuses = array( 'mtal-pending', 'pending', 'on-hold', 'processing', 'completed' );
			if ( ! in_array( $order->get_status(), $allowed_statuses, true ) || $order->get_meta( '_mtal_booking_cancelled_at' ) ) {
				return new WP_Error( 'mtal_booking_not_cancellable', 'این رزرو در وضعیت فعلی قابل لغو نیست.' );
			}

			$total = (float) $order->get_total();
			$refunded = (float) $order->get_total_refunded();
			$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
			if ( $total > 0 && (float) wc_format_decimal( $refunded, $decimals ) >= (float) wc_format_decimal( $total, $decimals ) ) {
				return new WP_Error( 'mtal_booking_fully_refunded', 'این سفارش به‌طور کامل مسترد شده و امکان لغو دوباره آن وجود ندارد.' );
			}

			$reason = sanitize_textarea_field( $reason );
			if ( '' === $reason ) {
				$reason = 'لغو توسط مدیر';
			}
			$cancelled_at = time();
			$cancelled_by = get_current_user_id();
			$cancelled_from_status = $order->get_status();

			$order->update_meta_data( '_mtal_booking_cancelled_at', $cancelled_at );
			$order->update_meta_data( '_mtal_booking_cancelled_from_status', $cancelled_from_status );
			$order->update_meta_data( '_mtal_booking_cancelled_by', $cancelled_by );
			$order->update_meta_data( '_mtal_booking_cancel_reason', $reason );
			$order->save();

			$order_note = 'رزرو توسط مدیر لغو شد. مدیر: #' . $cancelled_by . '؛ زمان: ' . wp_date( 'Y-m-d H:i:s', $cancelled_at ) . '؛ دلیل: ' . $reason;
			$order->update_status( 'cancelled', $order_note );
			self::release_order_holds( $order_id );
			if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
				MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_cancelled_by_manager', $order_id, array( 'source' => 'manager_cancellation' ) );
			}

			return true;
		} finally {
			self::release_order_transition_lock( $lock_name );
		}
	}

	/**
	 * Process a manager cancellation submitted from the My Account endpoint.
	 */
	public static function handle_my_account_booking_cancellation() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$reason = isset( $_POST['cancel_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['cancel_reason'] ) ) : '';
		$can_manage = class_exists( 'MTAL_Booking_Admin' )
			? MTAL_Booking_Admin::current_user_can_manage_bookings()
			: ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );

		if ( ! $can_manage || ! $order_id ) {
			wp_die( 'دسترسی غیرمجاز است.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_my_account_booking_cancel_' . $order_id );

		$result = self::apply_manager_cancellation( $order_id, $reason );
		$redirect = wp_get_referer();
		if ( ! $redirect && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$redirect = wc_get_account_endpoint_url( 'mtal-bookings' );
		}
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}
		$notice = is_wp_error( $result ) ? $result->get_error_code() : 'booking_cancelled';
		$redirect = add_query_arg( 'mtal_booking_notice', $notice, $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function handle_admin_decision() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$decision = isset( $_GET['decision'] ) ? sanitize_key( wp_unslash( $_GET['decision'] ) ) : '';
		$can_manage = class_exists( 'MTAL_Booking_Admin' )
			? MTAL_Booking_Admin::current_user_can_manage_bookings()
			: ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );
		if ( ! $can_manage || ! $order_id || ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			wp_die( 'دسترسی غیرمجاز است.' );
		}
		check_admin_referer( 'mtal_booking_decision_' . $order_id );

		$result = self::apply_booking_decision( $order_id, $decision );
		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = admin_url( 'post.php?post=' . $order_id . '&action=edit' );
		}
		if ( is_wp_error( $result ) && 'mtal_booking_expired' !== $result->get_error_code() ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function expire_order( $order_id ) {
		$order_id = absint( $order_id );
		$lock_name = self::acquire_order_transition_lock( $order_id );
		if ( ! $lock_name ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK, array( $order_id ) );
			return;
		}
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! in_array( $order->get_status(), array( 'mtal-pending', 'pending' ), true ) || $order->is_paid() || $order->get_meta( '_mtal_booking_cancelled_at' ) ) {
				return;
			}
			$expires = (int) $order->get_meta( '_mtal_booking_expires_at' );
			if ( $expires > time() ) {
				wp_schedule_single_event( $expires, self::CRON_HOOK, array( $order->get_id() ) );
				return;
			}
			$order->update_meta_data( '_mtal_booking_cancelled_at', time() );
			$order->update_meta_data( '_mtal_booking_cancelled_by', 0 );
			$order->update_meta_data( '_mtal_booking_cancel_reason', 'انقضای مهلت پرداخت' );
			$order->save();
			$order->update_status( 'cancelled', 'مهلت ۳۰ دقیقه‌ای درخواست/پرداخت به پایان رسید؛ تاریخ‌ها آزاد شدند.' );
			self::release_order_holds( $order->get_id() );
		} finally {
			self::release_order_transition_lock( $lock_name );
		}
	}

	public static function confirm_paid_booking( $order_id ) {
		$order_id = absint( $order_id );
		$lock_name = self::acquire_order_transition_lock( $order_id );
		if ( ! $lock_name ) {
			wp_schedule_single_event( time() + 15, 'mtal_booking_retry_payment_confirmation', array( $order_id ) );
			return;
		}
		try {
			$order = wc_get_order( $order_id );
			if ( $order && $order->get_meta( '_mtal_booking_edit_delta_for' ) && class_exists( 'MTAL_Booking_Edit_Reservations' ) && method_exists( 'MTAL_Booking_Edit_Reservations', 'confirm_delta_payment' ) ) {
				MTAL_Booking_Edit_Reservations::confirm_delta_payment( $order_id );
				return;
			}
			if ( ! $order || ! $order->get_meta( '_mtal_booking_suite_id' ) || ! $order->is_paid() ) {
				return;
			}
			$expires = (int) $order->get_meta( '_mtal_booking_expires_at' );
			$was_cancelled = $order->get_meta( '_mtal_booking_cancelled_at' ) || 'cancelled' === $order->get_status();
			if ( $was_cancelled || ( $expires && $expires <= time() ) ) {
				$order->delete_meta_data( '_mtal_booking_payment_attempt_started_at' );
				$order->add_order_note( 'پرداخت پس از لغو رزرو یا پایان مهلت دریافت شد؛ تاریخ‌ها آزاد باقی می‌مانند و سفارش برای بررسی مدیر در وضعیت در انتظار بررسی قرار گرفت.' );
				$order->update_meta_data( '_mtal_booking_late_payment', 'yes' );
				$order->save();
				$order->update_status( 'on-hold', 'پرداخت دیرهنگام یا پس از لغو؛ نیازمند بررسی مدیر است.' );
				self::release_order_holds( $order_id );
				return;
			}
			global $wpdb;
			$wpdb->update(
				self::table_name(),
				array( 'expires_at' => 0 ),
				array( 'order_id' => $order_id ),
				array( '%d' ),
				array( '%d' )
			);
			$order->delete_meta_data( '_mtal_booking_expires_at' );
			$order->delete_meta_data( '_mtal_booking_payment_attempt_started_at' );
			$order->save();
			if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
				MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_payment_confirmed', $order_id, array( 'source' => 'woocommerce_payment' ) );
			}
		} finally {
			self::release_order_transition_lock( $lock_name );
		}
	}

	/**
	 * Register a full off-site payment for a manager-entered booking.
	 *
	 * The WooCommerce payment_complete() API is authoritative for paid state,
	 * paid date, order status and payment-complete hooks. A per-order transition
	 * lock serializes this operation against online callbacks and expiry.
	 *
	 * @param int    $order_id       WooCommerce order ID.
	 * @param string $payment_method cash, pos or bank_transfer.
	 * @return true|WP_Error
	 */
	public static function finalize_manual_payment( $order_id, $payment_method ) {
		$order_id = absint( $order_id );
		$methods = array(
			'cash'          => array( 'id' => 'mtal_manual_cash', 'title' => 'پرداخت نقدی حضوری' ),
			'pos'           => array( 'id' => 'mtal_manual_pos', 'title' => 'پرداخت با کارت‌خوان حضوری' ),
			'bank_transfer' => array( 'id' => 'mtal_manual_bank_transfer', 'title' => 'واریز بانکی تأییدشده توسط مدیر' ),
		);
		if ( ! $order_id || ! isset( $methods[ $payment_method ] ) ) {
			return new WP_Error( 'mtal_manual_payment_invalid_method', 'روش پرداخت حضوری معتبر نیست.' );
		}

		$locks = self::acquire_order_transition_lock( $order_id );
		if ( ! $locks ) {
			return new WP_Error( 'mtal_booking_transition_busy', 'این رزرو هم‌زمان در حال تغییر است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}

		try {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! $order->get_meta( '_mtal_booking_suite_id' )
				|| MTAL_Manual_Booking_Order::SOURCE_MANUAL !== $order->get_meta( MTAL_Manual_Booking_Order::SOURCE_META_KEY ) ) {
				return new WP_Error( 'mtal_manual_payment_order_invalid', 'سفارش رزرو دستی معتبر پیدا نشد.' );
			}

			$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
			if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
				return new WP_Error( 'mtal_manual_payment_forbidden', 'شما به مدیریت این سوئیت دسترسی ندارید.' );
			}

			if ( $order->is_paid() || $order->get_date_paid() ) {
				return new WP_Error( 'mtal_manual_payment_already_paid', 'این سفارش قبلاً پرداخت شده است؛ پرداخت حضوری دیگری ثبت نشد.' );
			}
			if ( 'yes' === $order->get_meta( '_mtal_booking_manual_payment_finalizing' ) ) {
				return new WP_Error( 'mtal_manual_payment_reconciliation_required', 'ثبت پرداخت حضوری قبلی کامل نشده و نیازمند بررسی مدیر است؛ دوباره پرداخت را ثبت نکنید.' );
			}
			if ( 'pending' !== $order->get_status()
				|| 'approved' !== $order->get_meta( '_mtal_booking_approval_state' )
				|| $order->get_meta( '_mtal_booking_cancelled_at' ) ) {
				return new WP_Error( 'mtal_manual_payment_not_approved', 'تسویه حضوری فقط پس از تأیید اولیه مدیر و پیش از لغو سفارش امکان‌پذیر است.' );
			}

			$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
			if ( ! $expires || $expires <= time() ) {
				return new WP_Error( 'mtal_manual_payment_expired', 'مهلت ۳۰ دقیقه‌ای این درخواست به پایان رسیده است؛ پرداخت حضوری ثبت نشد.' );
			}

			$expected_total = (float) wc_format_decimal( $order->get_meta( '_mtal_booking_total' ), wc_get_price_decimals() );
			$order_total = (float) wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
			if ( $expected_total <= 0 || $order_total <= 0 || $expected_total !== $order_total ) {
				return new WP_Error( 'mtal_manual_payment_amount_mismatch', 'مبلغ سفارش با مبلغ توافق‌شده یکسان نیست؛ تسویه حضوری متوقف شد.' );
			}

			$paid_at = time();
			$paid_by = get_current_user_id();
			$method = $methods[ $payment_method ];
			$order->set_payment_method( $method['id'] );
			$order->set_payment_method_title( $method['title'] );
			$order->update_meta_data( '_mtal_booking_manual_payment_finalizing', 'yes' );
			$order->update_meta_data( '_mtal_booking_manual_payment_method', $payment_method );
			$order->update_meta_data( '_mtal_booking_manual_payment_method_id', $method['id'] );
			$order->update_meta_data( '_mtal_booking_manual_payment_method_title', $method['title'] );
			$order->update_meta_data( '_mtal_booking_manual_payment_amount', $order_total );
			$order->update_meta_data( '_mtal_booking_manual_payment_currency', $order->get_currency() );
			$order->update_meta_data( '_mtal_booking_manual_payment_recorded_at', $paid_at );
			$order->update_meta_data( '_mtal_booking_manual_payment_recorded_by', $paid_by );
			$order->add_order_note(
				'مدیر ثبت کرد که کل مبلغ رزرو به‌طور کامل خارج از سایت دریافت شده است. روش: '
				. $method['title'] . '؛ مبلغ: ' . wc_price( $order_total, array( 'currency' => $order->get_currency() ) )
				. '؛ مدیر ثبت‌کننده: #' . $paid_by . '؛ زمان ثبت: ' . wp_date( 'Y-m-d H:i:s', $paid_at ) . '.'
			);
			$order->save();

			// The customer must not be able to start a new online payment once
			// the manual settlement has entered its guarded finalization section.
			$force_completed = static function( $status, $callback_order_id ) use ( $order_id ) {
				return absint( $callback_order_id ) === $order_id ? 'completed' : $status;
			};
			add_filter( 'woocommerce_payment_complete_order_status', $force_completed, PHP_INT_MAX, 2 );
			$payment_complete = $order->payment_complete();
			remove_filter( 'woocommerce_payment_complete_order_status', $force_completed, PHP_INT_MAX );

			$order = wc_get_order( $order_id );
			if ( ! $payment_complete || ! $order || ! $order->is_paid() ) {
				if ( $order ) {
					$order->delete_meta_data( '_mtal_booking_manual_payment_finalizing' );
					$order->delete_meta_data( '_mtal_booking_manual_payment_finalized' );
					$order->save();
					$order->add_order_note( 'ثبت پرداخت حضوری از طریق WooCommerce payment_complete موفق نشد؛ سفارش برای بررسی باقی ماند و لینک پرداخت باید بررسی شود.' );
				}
				return new WP_Error( 'mtal_manual_payment_completion_failed', 'ووکامرس پرداخت را نهایی نکرد؛ وضعیت سفارش را بررسی کنید و دوباره بدون بررسی اقدام نکنید.' );
			}

			if ( 'completed' !== $order->get_status() ) {
				$order->update_status( 'completed', 'پرداخت کامل حضوری با API ووکامرس ثبت شد؛ وضعیت نهایی رزرو completed است.' );
			}
			$order->update_meta_data( '_mtal_booking_manual_payment_finalizing', 'no' );
			$order->update_meta_data( '_mtal_booking_manual_payment_finalized', 'yes' );
			$order->update_meta_data( '_mtal_booking_manual_payment_finalized_at', time() );
			$order->save();

			return true;
		} finally {
			self::release_order_transition_lock( $locks );
		}
	}

	public static function release_order_holds( $order_id ) {
		global $wpdb;
		$wpdb->delete( self::table_name(), array( 'order_id' => absint( $order_id ) ), array( '%d' ) );
	}
}
MTAL_Booking_Workflow::init();
