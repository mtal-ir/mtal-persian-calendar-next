<?php
/**
 * Safe temporary date holds and lock primitives for manager booking edits.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Edit_Reservations {

	const HOLD_MINUTES = 30;
	const EXPIRE_HOOK = 'mtal_booking_edit_expire_temporary_holds';

	public static function init() {
		add_action( self::EXPIRE_HOOK, array( __CLASS__, 'expire_temporary_holds' ), 10, 1 );
		add_action( 'wp_ajax_mtal_booking_edit_calendar_rules', array( __CLASS__, 'ajax_calendar_rules' ) );
		add_action( 'wp_ajax_mtal_booking_edit_calculate_price', array( __CLASS__, 'ajax_calculate_price' ) );
	}

	/**
	 * Resolve a booking that the current manager is allowed to edit.
	 *
	 * @return WC_Order|WP_Error
	 */
	private static function get_authorized_order( $order_id ) {
		$order_id = absint( $order_id );
		$order = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return new WP_Error( 'mtal_edit_order_missing', 'رزرو موردنظر پیدا نشد.' );
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! $suite_id || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			return new WP_Error( 'mtal_edit_forbidden', 'شما اجازه ویرایش این رزرو را ندارید.' );
		}

		$allowed_statuses = array( 'mtal-pending', 'pending', 'on-hold', 'processing', 'completed' );
		if ( ! in_array( $order->get_status(), $allowed_statuses, true ) || $order->get_meta( '_mtal_booking_cancelled_at' ) || 'yes' === $order->get_meta( '_mtal_booking_late_payment' ) ) {
			return new WP_Error( 'mtal_edit_order_not_editable', 'این رزرو به دلیل وضعیت فعلی قابل ویرایش نیست.' );
		}

		$expires_at = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
		if ( ! $order->is_paid() && $expires_at && $expires_at <= time() ) {
			return new WP_Error( 'mtal_edit_order_expired', 'مهلت این رزرو پایان یافته و امکان ویرایش آن وجود ندارد.' );
		}

		return $order;
	}

	/**
	 * Validate the order-specific nonce and resolve its current authorization.
	 *
	 * @return WC_Order|WP_Error
	 */
	private static function authorize_ajax_request() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! $order_id ) {
			return new WP_Error( 'mtal_edit_order_missing', 'شناسه رزرو معتبر نیست.' );
		}
		check_ajax_referer( 'mtal_booking_edit_' . $order_id, 'nonce' );
		return self::get_authorized_order( $order_id );
	}

	/**
	 * Return calendar rules for an authorized target suite, excluding only
	 * the current booking's own holds from the availability list.
	 */
	public static function ajax_calendar_rules() {
		$order = self::authorize_ajax_request();
		if ( is_wp_error( $order ) ) {
			wp_send_json_error( array( 'message' => $order->get_error_message() ), 403 );
		}

		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		if ( ! $suite_id || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) || ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			wp_send_json_error( array( 'message' => 'سوئیت انتخاب‌شده معتبر یا در دسترس نیست.' ), 403 );
		}

		$data = MTAL_Persian_Calendar::get_suite_calendar_data( $suite_id );
		$own_order_id = absint( $order->get_id() );
		$held_dates = MTAL_Booking_Workflow::active_held_dates( $suite_id, $own_order_id );
		$data['blockedDates'] = array_values( array_unique( array_merge( $data['blockedDates'], $held_dates ) ) );
		wp_send_json_success( $data );
	}

	/**
	 * Calculate a proposed stay with the authoritative server-side price
	 * engine, excluding the existing order from its own date-conflict check.
	 */
	public static function ajax_calculate_price() {
		$order = self::authorize_ajax_request();
		if ( is_wp_error( $order ) ) {
			wp_send_json_error( array( 'message' => $order->get_error_message() ), 403 );
		}

		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		$check_in = isset( $_POST['check_in'] ) ? sanitize_text_field( wp_unslash( $_POST['check_in'] ) ) : '';
		$check_out = isset( $_POST['check_out'] ) ? sanitize_text_field( wp_unslash( $_POST['check_out'] ) ) : '';
		$guests = isset( $_POST['guests'] ) ? absint( $_POST['guests'] ) : 0;
		if ( ! $suite_id || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) || ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			wp_send_json_error( array( 'message' => 'سوئیت انتخاب‌شده معتبر یا در دسترس نیست.' ), 403 );
		}

		$price = MTAL_Persian_Calendar::calculate_stay_price( $suite_id, $check_in, $check_out, $guests, $order->get_id() );
		if ( is_wp_error( $price ) ) {
			wp_send_json_error( array( 'message' => $price->get_error_message() ), 400 );
		}
		wp_send_json_success( $price );
	}

	/**
	 * Acquire the same per-order transition lock used by the booking workflow,
	 * followed by suite locks in ascending order to avoid lock-order deadlocks.
	 *
	 * @return array|WP_Error Lock names to pass to release_locks().
	 */
	public static function acquire_locks( $order_id, $suite_ids ) {
		global $wpdb;

		$order_id = absint( $order_id );
		$suite_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $suite_ids ) ) ) );
		sort( $suite_ids, SORT_NUMERIC );
		if ( ! $order_id || empty( $suite_ids ) ) {
			return new WP_Error( 'mtal_edit_invalid_lock_scope', 'اطلاعات قفل ویرایش رزرو معتبر نیست.' );
		}

		$order_lock = 'mtal_order_' . substr( md5( $wpdb->prefix . '|' . $order_id ), 0, 40 );
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $order_lock ) );
		if ( '1' !== (string) $acquired ) {
			return new WP_Error( 'mtal_edit_order_busy', 'این رزرو هم‌زمان در حال پرداخت یا تغییر است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}

		$locks = array( $order_lock );
		foreach ( $suite_ids as $suite_id ) {
			$suite_lock = 'mtal_suite_' . substr( md5( $wpdb->prefix . '|suite|' . $suite_id ), 0, 40 );
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $suite_lock ) );
			if ( '1' !== (string) $acquired ) {
				self::release_locks( $locks );
				return new WP_Error( 'mtal_edit_suite_busy', 'تقویم یکی از سوئیت‌ها هم‌زمان در حال تغییر است؛ دوباره تلاش کنید.' );
			}
			$locks[] = $suite_lock;
		}

		return $locks;
	}

	/**
	 * Release locks in reverse acquisition order.
	 */
	public static function release_locks( $locks ) {
		global $wpdb;
		if ( ! is_array( $locks ) ) {
			return;
		}
		foreach ( array_reverse( $locks ) as $lock_name ) {
			if ( is_string( $lock_name ) && preg_match( '/^mtal_(order|suite)_[a-f0-9]{32}$/', $lock_name ) ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
		}
	}

	/**
	 * Return the Jalali night dates between check-in (inclusive) and check-out
	 * (exclusive), using the calendar's canonical date normalizer.
	 *
	 * @return string[]|WP_Error
	 */
	public static function get_stay_dates( $check_in, $check_out ) {
		if ( ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			return new WP_Error( 'mtal_edit_calendar_unavailable', 'موتور تقویم MTAL در دسترس نیست.' );
		}
		$start = MTAL_Persian_Calendar::normalize_booking_date( $check_in );
		$end = MTAL_Persian_Calendar::normalize_booking_date( $check_out );
		if ( ! $start || ! $end || $end['jdn'] <= $start['jdn'] || ( $end['jdn'] - $start['jdn'] ) > 94 ) {
			return new WP_Error( 'mtal_edit_invalid_dates', 'بازه ورود و خروج برای ویرایش معتبر نیست.' );
		}

		$dates = array();
		for ( $jdn = $start['jdn']; $jdn < $end['jdn']; $jdn++ ) {
			$day = MTAL_Persian_Calendar::booking_jdn_to_jalali( $jdn );
			$dates[] = sprintf( '%04d/%02d/%02d', $day[0], $day[1], $day[2] );
		}
		return $dates;
	}

	/**
	 * Read all current date holds owned by an order.
	 *
	 * @return array<int,array{suite_id:int,stay_date:string,expires_at:int}>
	 */
	public static function get_order_holds( $order_id ) {
		global $wpdb;
		$table = MTAL_Booking_Workflow::table_name();
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT suite_id, stay_date, expires_at FROM {$table} WHERE order_id = %d ORDER BY suite_id, stay_date", absint( $order_id ) ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Create a separate temporary hold owner. Existing dates owned by the
	 * original order are deliberately left untouched; only newly requested
	 * nights are claimed under the temporary owner.
	 *
	 * @return int|WP_Error Temporary hold owner ID.
	 */
	public static function create_temporary_holds( $order_id, $suite_id, $dates, $expires_at ) {
		global $wpdb;

		$order_id = absint( $order_id );
		$suite_id = absint( $suite_id );
		$dates = array_values( array_unique( array_map( 'sanitize_text_field', (array) $dates ) ) );
		$expires_at = absint( $expires_at );
		if ( ! $order_id || ! $suite_id || empty( $dates ) || $expires_at <= time() || ! class_exists( 'MTAL_Booking_Workflow' ) ) {
			return new WP_Error( 'mtal_edit_invalid_hold', 'اطلاعات نگهداری موقت تاریخ‌ها معتبر نیست.' );
		}

		$original_rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT stay_date FROM ' . MTAL_Booking_Workflow::table_name() . ' WHERE order_id = %d AND suite_id = %d',
				$order_id,
				$suite_id
			)
		);
		$original_dates = array_fill_keys( is_array( $original_rows ) ? $original_rows : array(), true );
		$new_dates = array();
		foreach ( $dates as $date ) {
			if ( ! preg_match( '/^\d{4}\/\d{2}\/\d{2}$/', $date ) ) {
				return new WP_Error( 'mtal_edit_invalid_hold_date', 'یکی از تاریخ‌های نگهداری موقت معتبر نیست.' );
			}
			if ( ! isset( $original_dates[ $date ] ) ) {
				$new_dates[] = $date;
			}
		}

		$temporary_id = self::generate_temporary_owner_id();
		if ( ! $temporary_id ) {
			return new WP_Error( 'mtal_edit_hold_id_failed', 'شناسه نگهداری موقت تاریخ‌ها ایجاد نشد.' );
		}

		$table = MTAL_Booking_Workflow::table_name();
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE suite_id = %d AND expires_at > 0 AND expires_at <= %d", $suite_id, time() ) );

		foreach ( $new_dates as $date ) {
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (suite_id, stay_date, order_id, expires_at) VALUES (%d, %s, %d, %d)",
					$suite_id,
					$date,
					$temporary_id,
					$expires_at
				)
			);
			if ( 1 !== (int) $inserted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'mtal_edit_dates_unavailable', 'بخشی از تاریخ‌های جدید در همین فاصله توسط رزرو دیگری نگهداری شده است؛ رزرو قبلی تغییری نکرد.' );
			}
		}

		$wpdb->query( 'COMMIT' );
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( $expires_at, self::EXPIRE_HOOK, array( $temporary_id ) );
		}
		return $temporary_id;
	}

	/**
	 * Atomically move temporary holds to the real order and release its
	 * obsolete dates. The caller must hold the order and both suite locks.
	 *
	 * @return true|WP_Error
	 */
	public static function commit_temporary_holds( $temporary_id, $order_id, $old_suite_id, $old_dates, $new_suite_id, $new_dates, $expires_at = 0 ) {
		global $wpdb;

		$temporary_id = absint( $temporary_id );
		$order_id = absint( $order_id );
		$old_suite_id = absint( $old_suite_id );
		$new_suite_id = absint( $new_suite_id );
		$old_dates = array_values( array_unique( array_map( 'sanitize_text_field', (array) $old_dates ) ) );
		$new_dates = array_values( array_unique( array_map( 'sanitize_text_field', (array) $new_dates ) ) );
		$expires_at = absint( $expires_at );
		if ( ! $temporary_id || ! $order_id || ! $old_suite_id || ! $new_suite_id || empty( $new_dates ) ) {
			return new WP_Error( 'mtal_edit_invalid_commit', 'اطلاعات نهایی‌سازی تاریخ‌های رزرو معتبر نیست.' );
		}

		$table = MTAL_Booking_Workflow::table_name();
		$expected_temporary_dates = array();
		$existing_old_rows = $old_suite_id === $new_suite_id
			? $wpdb->get_col(
				$wpdb->prepare(
					"SELECT stay_date FROM {$table} WHERE order_id = %d AND suite_id = %d",
					$order_id,
					$old_suite_id
				)
			)
			: array();
		$old_date_map = array_fill_keys( is_array( $existing_old_rows ) ? $existing_old_rows : array(), true );
		foreach ( $new_dates as $date ) {
			if ( ! isset( $old_date_map[ $date ] ) ) {
				$expected_temporary_dates[] = $date;
			}
		}

		$wpdb->query( 'START TRANSACTION' );
		if ( ! empty( $expected_temporary_dates ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $expected_temporary_dates ), '%s' ) );
			$sql = "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND suite_id = %d AND expires_at > %d AND stay_date IN ({$placeholders})";
			$args = array_merge( array( $temporary_id, $new_suite_id, time() ), $expected_temporary_dates );
			$held_count = (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
			if ( $held_count !== count( $expected_temporary_dates ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'mtal_edit_temporary_hold_expired', 'مهلت نگهداری موقت تاریخ‌های جدید تمام شده است؛ رزرو قبلی حفظ شد.' );
			}
		}

		$updated = $wpdb->update(
			$table,
			array( 'order_id' => $order_id, 'expires_at' => $expires_at ),
			array( 'order_id' => $temporary_id ),
			array( '%d', '%d' ),
			array( '%d' )
		);
		if ( false === $updated || (int) $updated !== count( $expected_temporary_dates ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mtal_edit_hold_transfer_failed', 'انتقال امن تاریخ‌های موقت انجام نشد؛ رزرو قبلی حفظ شد.' );
		}

		if ( $old_suite_id === $new_suite_id ) {
			$placeholders = implode( ',', array_fill( 0, count( $new_dates ), '%s' ) );
			$sql = "DELETE FROM {$table} WHERE order_id = %d AND suite_id = %d AND stay_date NOT IN ({$placeholders})";
			$args = array_merge( array( $order_id, $old_suite_id ), $new_dates );
			$wpdb->query( $wpdb->prepare( $sql, $args ) );
		} else {
			$wpdb->delete( $table, array( 'order_id' => $order_id, 'suite_id' => $old_suite_id ), array( '%d', '%d' ) );
		}

		$wpdb->query( 'COMMIT' );
		return true;
	}

	/**
	 * Roll back only the temporary date rows. The original order's holds are
	 * never touched by this operation.
	 */
	public static function release_temporary_holds( $temporary_id ) {
		global $wpdb;
		if ( ! class_exists( 'MTAL_Booking_Workflow' ) ) {
			return;
		}
		$wpdb->delete( MTAL_Booking_Workflow::table_name(), array( 'order_id' => absint( $temporary_id ) ), array( '%d' ) );
	}

	/**
	 * Expire a temporary owner without affecting the original reservation.
	 */
	public static function expire_temporary_holds( $temporary_id ) {
		global $wpdb;
		$temporary_id = absint( $temporary_id );
		if ( ! $temporary_id || ! class_exists( 'MTAL_Booking_Workflow' ) ) {
			return;
		}
		$table = MTAL_Booking_Workflow::table_name();
		$expires = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT MAX(expires_at) FROM {$table} WHERE order_id = %d", $temporary_id )
		);
		if ( $expires > time() ) {
			wp_schedule_single_event( $expires, self::EXPIRE_HOOK, array( $temporary_id ) );
			return;
		}
		self::release_temporary_holds( $temporary_id );
	}

	/**
	 * Generate a high-range positive owner ID that cannot collide with an
	 * existing WooCommerce order or an active hold owner.
	 */
	private static function generate_temporary_owner_id() {
		global $wpdb;
		$table = MTAL_Booking_Workflow::table_name();
		if ( PHP_INT_SIZE < 8 ) {
			return 0;
		}
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			try {
				$candidate = random_int( 8000000000000000000, PHP_INT_MAX );
			} catch ( Throwable $exception ) {
				return 0;
			}
			if ( function_exists( 'wc_get_order' ) && wc_get_order( $candidate ) ) {
				continue;
			}
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$table} WHERE order_id = %d LIMIT 1", $candidate ) );
			if ( ! $exists ) {
				return $candidate;
			}
		}
		return 0;
	}
}

MTAL_Booking_Edit_Reservations::init();
