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
		add_action( 'mtal_booking_edit_expire_delta_order', array( __CLASS__, 'expire_delta_order' ), 10, 1 );
		add_action( 'admin_post_mtal_booking_edit_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_mtal_booking_manual_discount_save', array( __CLASS__, 'handle_manual_discount_save' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'cancel_pending_edit' ), 20, 1 );
		add_action( 'mtal_booking_edit_retry_cancel_cleanup', array( __CLASS__, 'cancel_pending_edit' ), 10, 1 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'handle_delta_failed_payment' ), 20, 1 );
		add_action( 'mtal_booking_edit_retry_failed_delta', array( __CLASS__, 'handle_delta_failed_payment' ), 10, 1 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'guard_booking_payment_attempt' ), 1, 1 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'clear_failed_booking_payment_attempt' ), 30, 1 );
		add_action( 'mtal_booking_edit_clear_stale_payment_attempt', array( __CLASS__, 'clear_stale_booking_payment_attempt' ), 10, 1 );
		add_filter( 'woocommerce_email_subject_customer_invoice', array( __CLASS__, 'filter_delta_invoice_subject' ), 10, 2 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'render_delta_email_notice' ), 10, 4 );
		add_action( 'wp_ajax_mtal_booking_edit_calendar_rules', array( __CLASS__, 'ajax_calendar_rules' ) );
		add_action( 'wp_ajax_mtal_booking_edit_calculate_price', array( __CLASS__, 'ajax_calculate_price' ) );
	}

	/**
	 * Mark the beginning of a booking payment attempt while holding the same
	 * order/suite locks used by manager edits.
	 */
	/**
	 * Clear a payment-attempt marker after a failed gateway attempt.
	 */
	public static function clear_failed_booking_payment_attempt( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || ! absint( $order->get_meta( '_mtal_booking_suite_id' ) ) || $order->is_paid() ) {
			return;
		}
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$locks = self::acquire_locks( $order->get_id(), array( $suite_id ) );
		if ( is_wp_error( $locks ) ) {
			wp_schedule_single_event( time() + 15, 'mtal_booking_edit_clear_stale_payment_attempt', array( $order->get_id() ) );
			return;
		}
		try {
			$order = wc_get_order( $order->get_id() );
			if ( $order && ! $order->is_paid() && 'failed' === $order->get_status() && $order->get_meta( '_mtal_booking_payment_attempt_started_at' ) ) {
				$order->delete_meta_data( '_mtal_booking_payment_attempt_started_at' );
				$order->add_order_note( 'تلاش پرداخت ناموفق بود؛ امکان ویرایش رزرو دوباره فعال شد.' );
				$order->save();
			}
		} finally {
			self::release_locks( $locks );
		}
	}

	/**
	 * Clear abandoned payment-attempt markers after a conservative 30-minute lease.
	 */
	public static function clear_stale_booking_payment_attempt( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || ! absint( $order->get_meta( '_mtal_booking_suite_id' ) ) || $order->is_paid() ) {
			return;
		}
		$started = absint( $order->get_meta( '_mtal_booking_payment_attempt_started_at' ) );
		if ( ! $started || $started > time() - self::HOLD_MINUTES * MINUTE_IN_SECONDS ) {
			return;
		}
		$locks = self::acquire_locks( $order->get_id(), array( absint( $order->get_meta( '_mtal_booking_suite_id' ) ) ) );
		if ( is_wp_error( $locks ) ) {
			wp_schedule_single_event( time() + 60, 'mtal_booking_edit_clear_stale_payment_attempt', array( absint( $order_id ) ) );
			return;
		}
		try {
			$order = wc_get_order( absint( $order_id ) );
			$started = absint( $order ? $order->get_meta( '_mtal_booking_payment_attempt_started_at' ) : 0 );
			if ( $order && ! $order->is_paid() && $started && $started <= time() - self::HOLD_MINUTES * MINUTE_IN_SECONDS ) {
				$order->delete_meta_data( '_mtal_booking_payment_attempt_started_at' );
				$order->add_order_note( 'نشانگر تلاش پرداخت پس از ۳۰ دقیقه بدون تأیید پرداخت پاک شد؛ رزرو دوباره قابل ویرایش است.' );
				$order->save();
			}
		} finally {
			self::release_locks( $locks );
		}
	}

	/**
	 * Return whether a payment attempt is still within its protected lease.
	 */
	public static function has_active_payment_attempt( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$started = absint( $order->get_meta( '_mtal_booking_payment_attempt_started_at' ) );
		if ( ! $started ) {
			return false;
		}
		if ( $started <= time() - self::HOLD_MINUTES * MINUTE_IN_SECONDS ) {
			self::clear_stale_booking_payment_attempt( $order->get_id() );
			$order = wc_get_order( $order->get_id() );
			return $order && absint( $order->get_meta( '_mtal_booking_payment_attempt_started_at' ) ) > time() - self::HOLD_MINUTES * MINUTE_IN_SECONDS;
		}
		return true;
	}

	public static function guard_booking_payment_attempt( $order ) {
		if ( ! $order instanceof WC_Order || ! absint( $order->get_meta( '_mtal_booking_suite_id' ) ) || $order->get_meta( '_mtal_booking_edit_delta_for' ) ) {
			return;
		}
		$order_id = $order->get_id();
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$locks = self::acquire_locks( $order_id, array( $suite_id ) );
		if ( is_wp_error( $locks ) ) {
			wp_die( 'رزرو هم‌زمان در حال ویرایش است. لطفاً صفحه پرداخت را دوباره بارگذاری کنید.', 'پرداخت موقتاً متوقف شد', array( 'response' => 409 ) );
		}
		try {
			$current = wc_get_order( $order_id );
			if ( ! $current || $current->get_order_key() !== $order->get_order_key() || $current->get_meta( '_mtal_booking_cancelled_at' ) || $current->get_meta( '_mtal_booking_edit_pending' ) ) {
				wp_die( 'اطلاعات رزرو تغییر کرده است. صفحه را دوباره بارگذاری و لینک پرداخت جدید را دریافت کنید.', 'لینک پرداخت قدیمی است', array( 'response' => 409 ) );
			}
			$expires = absint( $current->get_meta( '_mtal_booking_expires_at' ) );
			if ( $expires && $expires <= time() ) {
				wp_die( 'مهلت پرداخت این رزرو پایان یافته است. برای راهنمایی با پشتیبانی تماس بگیرید.', 'مهلت پرداخت پایان یافته', array( 'response' => 403 ) );
			}
			if ( ! $current->is_paid() ) {
				$current->update_meta_data( '_mtal_booking_payment_attempt_started_at', time() );
				$current->save();
				wp_schedule_single_event( time() + self::HOLD_MINUTES * MINUTE_IN_SECONDS, 'mtal_booking_edit_clear_stale_payment_attempt', array( $order_id ) );
			}
		} finally {
			self::release_locks( $locks );
		}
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

		if ( self::has_active_payment_attempt( $order ) ) {
			return new WP_Error( 'mtal_edit_payment_in_progress', 'برای این رزرو فرایند پرداخت آغاز شده است؛ تا تعیین تکلیف پرداخت، ویرایش آن برای جلوگیری از مغایرت مبلغ موقتاً متوقف است.' );
		}

		$pending_edit = 'yes' === $order->get_meta( '_mtal_booking_edit_pending' );
		if ( $pending_edit ) {
			return new WP_Error( 'mtal_edit_pending_payment', 'برای این رزرو یک تغییر در انتظار پرداخت ثبت شده است؛ ابتدا وضعیت همان درخواست مشخص شود.' );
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

		$own_order_id = absint( $order->get_id() );
		$data = class_exists( 'MTAL_Calendar_Data' )
			? MTAL_Calendar_Data::get_snapshot( $suite_id, $own_order_id )
			: new WP_Error( 'mtal_calendar_snapshot_unavailable', 'سرویس یکپارچه تقویم در دسترس نیست.' );
		if ( is_wp_error( $data ) ) {
			wp_send_json_error( array( 'message' => $data->get_error_message() ), 500 );
		}
		$data['blockedDates'] = array_values( array_unique( array_merge( $data['blockedDates'], $data['heldDates'] ) ) );
		unset( $data['heldDates'] );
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

		if ( $order->is_paid() ) {
			$price = self::calculate_manager_stay_price( $suite_id, $check_in, $check_out, $guests, $order->get_id() );
			if ( ! is_wp_error( $price ) ) {
				$price = MTAL_Booking_Pricing::apply_manual_discount_schedule( $price, self::get_effective_paid_snapshot( $order ) );
			}
		} else {
			$manual_discount = self::get_saved_manual_discount( $order );
			$price = self::calculate_manager_stay_price( $suite_id, $check_in, $check_out, $guests, $order->get_id(), $manual_discount );
		}
		if ( is_wp_error( $price ) ) {
			wp_send_json_error( array( 'message' => $price->get_error_message() ), 400 );
		}
		wp_send_json_success( $price );
	}


	/**
	 * Return the currently saved fixed discount per night for this booking.
	 *
	 * @return float
	 */
	private static function get_saved_manual_discount( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return 0.0;
		}
		$stored = $order->get_meta( '_mtal_booking_manual_discount_per_night' );
		if ( is_numeric( $stored ) ) {
			return max( 0, (float) $stored );
		}
		$snapshot = $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true );
		return is_array( $snapshot ) && isset( $snapshot['manual_discount_per_night_requested'] )
			? max( 0, (float) $snapshot['manual_discount_per_night_requested'] )
			: 0.0;
	}

	/**
	 * Calculate a stay under the manager-edit policy.
	 *
	 * This bypasses only the customer three-month horizon. Date validity,
	 * supported Jalali years, the 94-night limit, capacity, blocked dates and
	 * active holds remain enforced by the canonical pricing engine.
	 *
	 * @return array|WP_Error
	 */
	private static function calculate_manager_stay_price( $suite_id, $check_in, $check_out, $guests, $order_id, $manual_discount = 0 ) {
		return MTAL_Booking_Pricing::calculate_stay_price(
			$suite_id,
			$check_in,
			$check_out,
			$guests,
			$order_id,
			3,
			false,
			$manual_discount,
			true
		);
	}

	/**
	 * Normalize the manager-entered fixed discount per night.
	 *
	 * @return float|WP_Error
	 */
	private static function get_manual_discount_input() {
		if ( isset( $_POST['manual_discount_per_night'] ) && ! is_scalar( $_POST['manual_discount_per_night'] ) ) {
			return new WP_Error( 'mtal_invalid_manual_discount', 'مبلغ تخفیف هر شب باید عددی معتبر و غیرمنفی باشد.' );
		}
		$raw = isset( $_POST['manual_discount_per_night'] ) ? trim( (string) wp_unslash( $_POST['manual_discount_per_night'] ) ) : '0';
		if ( '' === $raw ) {
			return 0.0;
		}
		$value = function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $raw ) : $raw;
		if ( ! is_numeric( $value ) || (float) $value < 0 ) {
			return new WP_Error( 'mtal_invalid_manual_discount', 'مبلغ تخفیف هر شب باید عددی معتبر و غیرمنفی باشد.' );
		}
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		return (float) wc_format_decimal( $value, $decimals );
	}


	/**
	 * Save a booking-specific fixed discount without changing stay dates or guests.
	 * The same order lock and server-side pricing engine used by booking edits
	 * protect the unpaid order total, snapshot and payment link.
	 */
	public static function handle_manual_discount_save() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! $order_id ) {
			wp_die( 'شناسه رزرو معتبر نیست.', '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'mtal_booking_manual_discount_' . $order_id );

		$order = self::get_authorized_order( $order_id );
		if ( is_wp_error( $order ) ) {
			$notice = 'mtal_edit_forbidden' === $order->get_error_code() ? 'forbidden' : 'not_editable';
			self::redirect_after_discount_save( $order_id, $notice );
		}
		$allowed_statuses = array( 'mtal-pending', 'pending', 'on-hold' );
		if ( $order->is_paid() || ! in_array( $order->get_status(), $allowed_statuses, true ) ) {
			self::redirect_after_discount_save( $order_id, 'not_editable' );
		}

		$manual_discount = self::get_manual_discount_input();
		if ( is_wp_error( $manual_discount ) ) {
			self::redirect_after_discount_save( $order_id, 'invalid' );
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$locks = self::acquire_locks( $order_id, array( $suite_id ) );
		if ( is_wp_error( $locks ) ) {
			self::redirect_after_discount_save( $order_id, 'busy' );
		}

		$notice = 'save_failed';
		try {
			$order = self::get_authorized_order( $order_id );
			if ( is_wp_error( $order ) ) {
				$notice = 'not_editable';
			} elseif ( $order->is_paid() || ! in_array( $order->get_status(), $allowed_statuses, true ) ) {
				$notice = 'not_editable';
			} elseif ( ! class_exists( 'MTAL_Booking_Pricing' ) || ! class_exists( 'MTAL_Booking_Pricing_Snapshot' ) ) {
				$notice = 'price_error';
			} else {
				$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
				$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
				$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
				$guests = max( 1, absint( $order->get_meta( '_mtal_booking_guests' ) ) );
				$price = self::calculate_manager_stay_price( $suite_id, $check_in, $check_out, $guests, $order_id, $manual_discount );
				if ( ! is_wp_error( $price ) ) {
					$previous_snapshot = $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true );
					if ( is_array( $previous_snapshot ) && isset( $previous_snapshot['totals']['extra_guests_total'] ) ) {
						$calculated_extra_total = max( 0, (float) ( isset( $price['extraGuestsTotal'] ) ? $price['extraGuestsTotal'] : 0 ) );
						$saved_extra_total = max( 0, (float) $previous_snapshot['totals']['extra_guests_total'] );
						$accommodation_total = max( 0, (float) $price['totalPrice'] - $calculated_extra_total );
						$price['extraGuestsTotal'] = $saved_extra_total;
						$price['extraGuestsPerNightTotal'] = max( 0, (float) ( isset( $previous_snapshot['extra_guests_per_night'] ) ? $previous_snapshot['extra_guests_per_night'] : 0 ) );
						$price['extraGuests'] = absint( isset( $previous_snapshot['extra_guests_count'] ) ? $previous_snapshot['extra_guests_count'] : ( isset( $price['extraGuests'] ) ? $price['extraGuests'] : 0 ) );
						$price['totalPrice'] = $accommodation_total + $saved_extra_total;
					}
				}
				$snapshot = is_wp_error( $price ) ? $price : MTAL_Booking_Pricing_Snapshot::create( $price, $order->get_currency() );

				if ( is_wp_error( $snapshot ) || ! isset( $price['totalPrice'] ) ) {
					$notice = 'price_error';
				} else {
					$old_total = (float) $order->get_total();
					$old_booking_total = $order->get_meta( '_mtal_booking_total' );
					$old_discount = $order->get_meta( '_mtal_booking_manual_discount_per_night' );
					$old_snapshot = $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true );
					$old_order_key = $order->get_order_key();
					$new_total = max( 0, (float) $price['totalPrice'] );

					$order->update_meta_data( '_mtal_booking_manual_discount_per_night', $manual_discount );
					$order->update_meta_data( '_mtal_booking_total', $new_total );
					MTAL_Booking_Pricing_Snapshot::save_to_order( $order, $snapshot );
					self::replace_unpaid_order_total( $order, $suite_id, $new_total );
					if ( function_exists( 'wc_generate_order_key' ) && method_exists( $order, 'set_order_key' ) ) {
						$order->set_order_key( wc_generate_order_key() );
					}
					$order->add_order_note(
						'تخفیف دستی رزرو توسط مدیر ثبت/به‌روزرسانی شد. مبلغ هر شب: ' .
						wc_format_localized_price( $manual_discount ) .
						'؛ مجموع تخفیف: ' . wc_format_localized_price( isset( $price['manualDiscountTotal'] ) ? $price['manualDiscountTotal'] : 0 ) .
						'؛ مبلغ نهایی رزرو: ' . wc_format_localized_price( $new_total )
					);

					$saved_id = $order->save();
					if ( absint( $saved_id ) === $order_id ) {
						$notice = 'saved';
						if ( 'pending' === $order->get_status() ) {
							self::send_delta_invoice( $order );
						}
					} else {
						if ( null !== $old_booking_total && '' !== $old_booking_total ) {
							$order->update_meta_data( '_mtal_booking_total', $old_booking_total );
						} else {
							$order->delete_meta_data( '_mtal_booking_total' );
						}
						if ( null !== $old_discount && '' !== $old_discount ) {
							$order->update_meta_data( '_mtal_booking_manual_discount_per_night', $old_discount );
						} else {
							$order->delete_meta_data( '_mtal_booking_manual_discount_per_night' );
						}
						if ( is_array( $old_snapshot ) ) {
							$order->update_meta_data( MTAL_Booking_Pricing_Snapshot::META_KEY, $old_snapshot );
						} else {
							$order->delete_meta_data( MTAL_Booking_Pricing_Snapshot::META_KEY );
						}
						self::replace_unpaid_order_total( $order, $suite_id, $old_total );
						if ( $old_order_key && method_exists( $order, 'set_order_key' ) ) {
							$order->set_order_key( $old_order_key );
						}
						$order->save();
						$notice = 'save_failed';
					}
				}
			}
		} finally {
			self::release_locks( $locks );
		}

		self::redirect_after_discount_save( $order_id, $notice );
	}

	private static function redirect_after_discount_save( $order_id, $notice ) {
		$redirect = wp_get_referer();
		if ( ! $redirect && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$redirect = wc_get_account_endpoint_url( 'mtal-bookings' );
		}
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}
		$redirect = add_query_arg(
			array(
				'mtal_booking_discount_notice' => sanitize_key( $notice ),
				'mtal_booking_discount_order' => absint( $order_id ),
			),
			$redirect
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Get the latest committed paid-booking snapshot without rewriting the
	 * original snapshot stored on the parent order.
	 */
	private static function get_effective_paid_snapshot( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return array();
		}
		$revisions = $order->get_meta( MTAL_Booking_Pricing_Snapshot::REVISIONS_META_KEY, true );
		if ( is_array( $revisions ) && ! empty( $revisions ) ) {
			$latest = end( $revisions );
			if ( is_array( $latest ) && ! empty( $latest['snapshot'] ) && is_array( $latest['snapshot'] ) ) {
				return $latest['snapshot'];
			}
		}
		$snapshot = $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true );
		return is_array( $snapshot ) ? $snapshot : array();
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
			$suite_lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
			if ( is_wp_error( $suite_lock ) ) {
				self::release_locks( $locks );
				return new WP_Error( 'mtal_edit_suite_busy', $suite_lock->get_error_message() );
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
			if ( is_string( $lock_name ) && preg_match( '/^mtal_order_[a-f0-9]{40}$/', $lock_name ) ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			} else {
				MTAL_Calendar_Lock::release_suite( $lock_name );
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
				'SELECT stay_date FROM ' . MTAL_Booking_Workflow::table_name() . ' WHERE order_id = %d AND suite_id = %d AND (expires_at = 0 OR expires_at > %d)',
				$order_id,
				$suite_id,
				time()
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
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		if ( 'InnoDB' !== $engine ) {
			return new WP_Error( 'mtal_edit_holds_not_transactional', 'جدول تقویم از تراکنش امن پشتیبانی نمی‌کند؛ هیچ تاریخی نگهداری نشد.' );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'mtal_edit_hold_transaction_start_failed', 'شروع تراکنش نگهداری موقت تاریخ‌ها ممکن نشد.' );
		}
		$expired_deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE suite_id = %d AND expires_at > 0 AND expires_at <= %d", $suite_id, time() ) );
		if ( false === $expired_deleted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mtal_edit_expired_hold_cleanup_failed', 'پاک‌سازی نگهداری‌های منقضی‌شده انجام نشد.' );
		}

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

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mtal_edit_hold_transaction_commit_failed', 'ثبت نگهداری موقت تاریخ‌ها انجام نشد.' );
		}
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
	public static function commit_temporary_holds( $temporary_id, $order_id, $old_suite_id, $old_dates, $new_suite_id, $new_dates, $expires_at = 0, $before_commit = null ) {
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
					"SELECT stay_date FROM {$table} WHERE order_id = %d AND suite_id = %d AND (expires_at = 0 OR expires_at > %d)",
					$order_id,
					$old_suite_id,
					time()
				)
			)
			: array();
		$old_date_map = array_fill_keys( is_array( $existing_old_rows ) ? $existing_old_rows : array(), true );
		foreach ( $new_dates as $date ) {
			if ( ! isset( $old_date_map[ $date ] ) ) {
				$expected_temporary_dates[] = $date;
			}
		}

		$transaction_tables = array_unique( array_filter( array( $table, $wpdb->posts, $wpdb->postmeta, $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_order_addresses', $wpdb->prefix . 'wc_order_operational_data', $wpdb->prefix . 'wc_orders_meta', $wpdb->prefix . 'woocommerce_order_items', $wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->comments, $wpdb->commentmeta ) ) );
		$table_placeholders = implode( ',', array_fill( 0, count( $transaction_tables ), '%s' ) );
		$non_transactional_tables = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$table_placeholders}) AND ENGINE <> 'InnoDB'",
			$transaction_tables
		) );
		if ( $non_transactional_tables > 0 ) {
			return new WP_Error( 'mtal_edit_transactions_unavailable', 'یکی از جدول‌های رزرو یا سفارش از تراکنش امن پشتیبانی نمی‌کند؛ هیچ تغییری اعمال نشد.' );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'mtal_edit_transaction_start_failed', 'شروع تراکنش امن ویرایش رزرو ممکن نشد.' );
		}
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
			$deleted = $wpdb->query( $wpdb->prepare( $sql, $args ) );
			if ( false === $deleted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'mtal_edit_old_holds_cleanup_failed', 'پاک‌سازی تاریخ‌های قبلی انجام نشد؛ تغییرات رزرو ذخیره نشد.' );
			}
		} else {
			$deleted = $wpdb->delete( $table, array( 'order_id' => $order_id, 'suite_id' => $old_suite_id ), array( '%d', '%d' ) );
			if ( false === $deleted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'mtal_edit_old_holds_cleanup_failed', 'پاک‌سازی تاریخ‌های قبلی انجام نشد؛ تغییرات رزرو ذخیره نشد.' );
			}
		}

		if ( is_callable( $before_commit ) ) {
			$callback_result = call_user_func( $before_commit );
			if ( is_wp_error( $callback_result ) || false === $callback_result ) {
				$wpdb->query( 'ROLLBACK' );
				return is_wp_error( $callback_result ) ? $callback_result : new WP_Error( 'mtal_edit_commit_callback_failed', 'ذخیره اطلاعات رزرو انجام نشد؛ تغییرات تقویم بازگردانده شد.' );
			}
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mtal_edit_transaction_commit_failed', 'ثبت نهایی تغییرات رزرو انجام نشد؛ لطفاً وضعیت رزرو را بررسی کنید.' );
		}
		return true;
	}

	/**
	 * Roll back only the temporary date rows. The original order's holds are
	 * never touched by this operation.
	 */
	public static function release_temporary_holds( $temporary_id ) {
		global $wpdb;
		$temporary_id = absint( $temporary_id );
		if ( ! $temporary_id || ! class_exists( 'MTAL_Booking_Workflow' ) ) {
			return;
		}

		$table = MTAL_Booking_Workflow::table_name();
		$suite_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT suite_id FROM {$table} WHERE order_id = %d", $temporary_id ) );
		$suite_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $suite_ids ) ) ) );
		sort( $suite_ids, SORT_NUMERIC );
		$locks = array();
		foreach ( $suite_ids as $suite_id ) {
			// The caller may already own this suite lock. Avoid recursive
			// GET_LOCK() calls and release only locks acquired in this method.
			if ( MTAL_Calendar_Lock::is_suite_held_by_current_connection( $suite_id ) ) {
				continue;
			}
			$lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
			if ( is_wp_error( $lock ) ) {
				foreach ( array_reverse( $locks ) as $held_lock ) {
					MTAL_Calendar_Lock::release_suite( $held_lock );
				}
				if ( function_exists( 'wp_schedule_single_event' ) ) {
					wp_schedule_single_event( time() + 15, self::EXPIRE_HOOK, array( $temporary_id ) );
				}
				return;
			}
			$locks[] = $lock;
		}

		try {
			$wpdb->delete( $table, array( 'order_id' => $temporary_id ), array( '%d' ) );
		} finally {
			foreach ( array_reverse( $locks ) as $held_lock ) {
				MTAL_Calendar_Lock::release_suite( $held_lock );
			}
		}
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

	/**
	 * Handle a manager's reservation edit request.
	 * Paid increases use a separate 30-minute delta order; all other edits
	 * are committed only after a temporary hold has been acquired.
	 */
	public static function handle_save() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! $order_id ) {
			wp_die( 'شناسه رزرو معتبر نیست.', '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'mtal_booking_edit_' . $order_id );

		$order = self::get_authorized_order( $order_id );
		if ( is_wp_error( $order ) ) {
			wp_die( esc_html( $order->get_error_message() ), '', array( 'response' => 403 ) );
		}

		$new_suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		$guests = isset( $_POST['guests'] ) ? absint( $_POST['guests'] ) : 0;
		$check_in = isset( $_POST['check_in'] ) ? sanitize_text_field( wp_unslash( $_POST['check_in'] ) ) : '';
		$check_out = isset( $_POST['check_out'] ) ? sanitize_text_field( wp_unslash( $_POST['check_out'] ) ) : '';
		if ( ! $new_suite_id || $guests < 1 || $guests > 50 || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $new_suite_id ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $new_suite_id ) ) {
			self::redirect_after_save( $order_id, 'invalid' );
		}

		$locks = self::acquire_locks( $order_id, array( absint( $order->get_meta( '_mtal_booking_suite_id' ) ), $new_suite_id ) );
		if ( is_wp_error( $locks ) ) {
			self::redirect_after_save( $order_id, 'busy' );
		}

		$temporary_id = 0;
		try {
			$order = self::get_authorized_order( $order_id );
			if ( is_wp_error( $order ) ) {
				self::redirect_after_save_with_locks( $order_id, 'not_editable', $locks );
			}

			$old_suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
			if ( ! MTAL_Booking_Admin::current_user_can_manage_bookings( $new_suite_id ) ) {
				self::redirect_after_save_with_locks( $order_id, 'forbidden', $locks );
			}

			$old_check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
			$old_check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
			$old_guests = max( 1, absint( $order->get_meta( '_mtal_booking_guests' ) ) );
			$old_dates = self::get_stay_dates( $old_check_in, $old_check_out );
			$new_dates = self::get_stay_dates( $check_in, $check_out );
			if ( is_wp_error( $old_dates ) || is_wp_error( $new_dates ) ) {
				self::redirect_after_save_with_locks( $order_id, 'invalid_dates', $locks );
			}

			$is_paid = $order->is_paid();
			if ( $is_paid ) {
				$price = self::calculate_manager_stay_price( $new_suite_id, $check_in, $check_out, $guests, $order_id );
				if ( ! is_wp_error( $price ) ) {
					$price = MTAL_Booking_Pricing::apply_manual_discount_schedule( $price, self::get_effective_paid_snapshot( $order ) );
				}
			} else {
				$manual_discount = self::get_saved_manual_discount( $order );
				$price = self::calculate_manager_stay_price( $new_suite_id, $check_in, $check_out, $guests, $order_id, $manual_discount );
			}
			if ( is_wp_error( $price ) || ! isset( $price['totalPrice'] ) ) {
				self::redirect_after_save_with_locks( $order_id, 'price_error', $locks );
			}
			$pricing_snapshot = MTAL_Booking_Pricing_Snapshot::create( $price, $order->get_currency() );
			if ( is_wp_error( $pricing_snapshot ) ) {
				self::redirect_after_save_with_locks( $order_id, 'price_error', $locks );
			}
			$new_total = max( 0, (float) $price['totalPrice'] );
			$old_total = (float) $order->get_meta( '_mtal_booking_total' );
			if ( $old_total <= 0 ) {
				$old_total = (float) $order->get_total();
			}

			$old_credit_entries = $order->get_meta( '_mtal_booking_edit_credit_entries', true );
			$credit_entries = is_array( $old_credit_entries ) ? $old_credit_entries : array();
			$net_paid = $is_paid ? self::get_net_paid_amount( $order ) : 0;
			$comparison_amount = $is_paid ? $net_paid : $old_total;
			$delta_amount = round( $new_total - $comparison_amount, wc_get_price_decimals() );

			// Apply any previously recorded internal credit before requesting
			// additional money. Consumption is committed only with the edit.
			if ( $is_paid && $delta_amount > 0 && ! empty( $credit_entries ) ) {
				$remaining_to_apply = $delta_amount;
				foreach ( $credit_entries as &$credit_entry ) {
					if ( ! is_array( $credit_entry ) || ! empty( $credit_entry['deleted_at'] ) || $remaining_to_apply <= 0 ) {
						continue;
					}
					$credit_amount = max( 0, isset( $credit_entry['amount'] ) ? (float) $credit_entry['amount'] : 0 );
					$already_applied = max( 0, isset( $credit_entry['applied_amount'] ) ? (float) $credit_entry['applied_amount'] : 0 );
					$available_credit = max( 0, $credit_amount - $already_applied );
					$apply_now = min( $remaining_to_apply, $available_credit );
					if ( $apply_now > 0 ) {
						$credit_entry['applied_amount'] = $already_applied + $apply_now;
						$remaining_to_apply -= $apply_now;
					}
				}
				unset( $credit_entry );
				$delta_amount = round( max( 0, $remaining_to_apply ), wc_get_price_decimals() );
			}

			if ( $is_paid && $delta_amount > 0 ) {
				$expires_at = time() + ( self::HOLD_MINUTES * MINUTE_IN_SECONDS );
				$temporary_id = self::create_temporary_holds( $order_id, $new_suite_id, $new_dates, $expires_at );
				if ( is_wp_error( $temporary_id ) ) {
					self::redirect_after_save_with_locks( $order_id, 'dates_unavailable', $locks );
				}
				$delta_order = self::create_delta_order( $order, $temporary_id, $new_suite_id, $check_in, $check_out, $guests, $new_total, $delta_amount, $expires_at, $credit_entries, $pricing_snapshot );
				if ( is_wp_error( $delta_order ) ) {
					self::release_temporary_holds( $temporary_id );
					self::redirect_after_save_with_locks( $order_id, 'delta_order_failed', $locks );
				}
				$order->update_meta_data( '_mtal_booking_edit_pending', 'yes' );
				$order->update_meta_data( '_mtal_booking_edit_pending_delta_order_id', $delta_order->get_id() );
				$order->update_meta_data( '_mtal_booking_edit_pending_since', time() );
				$order->add_order_note( 'درخواست ویرایش رزرو ثبت شد. پرداخت مابه‌التفاوت در سفارش جداگانه #' . $delta_order->get_order_number() . ' در انتظار انجام است؛ رزرو قبلی تا پرداخت محفوظ می‌ماند.' );
				$saved_parent_id = $order->save();
				if ( absint( $saved_parent_id ) !== absint( $order_id ) ) {
					$delta_order->update_meta_data( '_mtal_booking_edit_delta_cancelled', 'yes' );
					$delta_order->add_order_note( 'ثبت ارتباط درخواست تغییر با رزرو اصلی ناموفق بود؛ لینک پرداخت باطل شد.' );
					$delta_order->update_status( 'cancelled', 'ثبت ارتباط سفارش مابه‌التفاوت با رزرو اصلی ناموفق بود.' );
					self::release_temporary_holds( $temporary_id );
					self::redirect_after_save_with_locks( $order_id, 'parent_update_failed', $locks );
				}
				wp_schedule_single_event( $expires_at, 'mtal_booking_edit_expire_delta_order', array( $delta_order->get_id() ) );
				self::send_delta_invoice( $delta_order );
				self::redirect_after_save_with_locks( $order_id, 'delta_pending', $locks );
			}

			$hold_expiry = $is_paid ? 0 : absint( $order->get_meta( '_mtal_booking_expires_at' ) );
			$temporary_id = self::create_temporary_holds( $order_id, $new_suite_id, $new_dates, time() + self::HOLD_MINUTES * MINUTE_IN_SECONDS );
			if ( is_wp_error( $temporary_id ) ) {
				self::redirect_after_save_with_locks( $order_id, 'dates_unavailable', $locks );
			}

			if ( $is_paid && $delta_amount < 0 ) {
				$credit_entries[] = array(
					'id' => function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'mtal-credit-', true ),
					'amount' => abs( $delta_amount ),
					'currency' => $order->get_currency(),
					'created_at' => time(),
					'created_by' => get_current_user_id(),
					'old_total' => $comparison_amount,
					'new_total' => $new_total,
					'description' => 'اعتبار ناشی از کاهش مبلغ پس از ویرایش رزرو',
					'deleted_at' => 0,
				);
			}

			$original_order_key = method_exists( $order, 'get_order_key' ) ? $order->get_order_key() : '';
			$original_total = $order->get_total();
			$original_booking_meta = array(
				'suite_id' => $old_suite_id,
				'check_in' => $old_check_in,
				'check_out' => $old_check_out,
				'guests' => $old_guests,
				'booking_total' => $order->get_meta( '_mtal_booking_total' ),
				'pricing_snapshot' => $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true ),
				'manual_discount_per_night' => $order->get_meta( '_mtal_booking_manual_discount_per_night' ),
			);

			$order->update_meta_data( '_mtal_booking_suite_id', $new_suite_id );
			$order->update_meta_data( '_mtal_booking_check_in', $check_in );
			$order->update_meta_data( '_mtal_booking_check_out', $check_out );
			$order->update_meta_data( '_mtal_booking_guests', $guests );
			$order->update_meta_data( '_mtal_booking_total', $new_total );
			$order->update_meta_data( '_mtal_booking_edit_credit_entries', $credit_entries );
			$order->delete_meta_data( '_mtal_booking_edit_pending' );
			$order->delete_meta_data( '_mtal_booking_edit_pending_delta_order_id' );
			if ( ! $is_paid ) {
				$order->update_meta_data( '_mtal_booking_manual_discount_per_night', max( 0, (float) ( isset( $price['manualDiscountPerNightRequested'] ) ? $price['manualDiscountPerNightRequested'] : 0 ) ) );
				MTAL_Booking_Pricing_Snapshot::save_to_order( $order, $pricing_snapshot );
				self::replace_unpaid_order_total( $order, $new_suite_id, $new_total );
				if ( function_exists( 'wc_generate_order_key' ) && method_exists( $order, 'set_order_key' ) ) {
					$order->set_order_key( wc_generate_order_key() );
				}
			}
			$committed = self::commit_temporary_holds(
				$temporary_id,
				$order_id,
				$old_suite_id,
				$old_dates,
				$new_suite_id,
				$new_dates,
				$hold_expiry,
				function() use ( $order ) {
					$saved_order_id = $order->save();
					return absint( $saved_order_id ) === absint( $order->get_id() );
				}
			);
			if ( is_wp_error( $committed ) ) {
				$order->update_meta_data( '_mtal_booking_suite_id', $original_booking_meta['suite_id'] );
				$order->update_meta_data( '_mtal_booking_check_in', $original_booking_meta['check_in'] );
				$order->update_meta_data( '_mtal_booking_check_out', $original_booking_meta['check_out'] );
				$order->update_meta_data( '_mtal_booking_guests', $original_booking_meta['guests'] );
				$order->update_meta_data( '_mtal_booking_total', $original_booking_meta['booking_total'] );
				if ( null !== $original_booking_meta['manual_discount_per_night'] && '' !== $original_booking_meta['manual_discount_per_night'] ) {
					$order->update_meta_data( '_mtal_booking_manual_discount_per_night', $original_booking_meta['manual_discount_per_night'] );
				} else {
					$order->delete_meta_data( '_mtal_booking_manual_discount_per_night' );
				}
				if ( is_array( $original_booking_meta['pricing_snapshot'] ) ) {
					$order->update_meta_data( MTAL_Booking_Pricing_Snapshot::META_KEY, $original_booking_meta['pricing_snapshot'] );
				} else {
					$order->delete_meta_data( MTAL_Booking_Pricing_Snapshot::META_KEY );
				}
				$order->update_meta_data( '_mtal_booking_edit_credit_entries', $old_credit_entries );
				if ( ! $is_paid ) {
					self::replace_unpaid_order_total( $order, $old_suite_id, $original_total );
					if ( $original_order_key && method_exists( $order, 'set_order_key' ) ) {
						$order->set_order_key( $original_order_key );
					}
				}
				$order->save();
				self::release_temporary_holds( $temporary_id );
				self::redirect_after_save_with_locks( $order_id, 'commit_failed', $locks );
			}

			if ( $is_paid ) {
				MTAL_Booking_Pricing_Snapshot::append_revision( $order, $pricing_snapshot, 'paid_booking_edit' );
			}
			$order->add_order_note(
				'ویرایش رزرو توسط مدیر انجام شد. سوئیت: ' . get_the_title( $new_suite_id ) .
				'؛ تاریخ ورود: ' . $check_in . '؛ تاریخ خروج: ' . $check_out .
				'؛ تعداد نفرات: ' . $guests . '؛ مبلغ جدید محاسبه‌شده: ' . wc_format_localized_price( $new_total )
			);
			if ( $is_paid && $delta_amount < 0 ) {
				$order->add_order_note( 'مبلغ ' . wc_format_localized_price( abs( $delta_amount ) ) . ' به‌عنوان اعتبار داخلی ناشی از کاهش مبلغ ثبت شد؛ هیچ وجهی به‌صورت خودکار منتقل نشده است.' );
			}
			$order->save();

			// Paid booking date edits must replace the old lifecycle event schedule.
			if ( $is_paid && class_exists( 'MTAL_Booking_Lifecycle' ) ) {
				do_action( 'mtal_booking_dates_updated', $order_id );
			}

			if ( ! $is_paid && 'pending' === $order->get_status() ) {
				self::send_delta_invoice( $order );
			}
			self::redirect_after_save_with_locks( $order_id, 'saved', $locks );
		} finally {
			self::release_locks( $locks );
		}
	}

	private static function replace_unpaid_order_total( $order, $suite_id, $amount ) {
		$booking_item = false;
		$booking_item_prefix = 'درخواست رزرو - ';
		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( 0 === strpos( (string) $item->get_name(), $booking_item_prefix ) ) {
				if ( ! $booking_item ) {
					$booking_item = $item;
				} else {
					$order->remove_item( $item->get_id() );
				}
			}
		}

		if ( ! $booking_item ) {
			$booking_item = new WC_Order_Item_Fee();
			$booking_item->set_name( $booking_item_prefix . get_the_title( $suite_id ) );
			$booking_item->set_tax_status( 'none' );
			$order->add_item( $booking_item );
		}

		$booking_item->set_amount( (float) $amount );
		$booking_item->set_total( (float) $amount );
		$booking_item->set_taxes( array( 'total' => array(), 'subtotal' => array() ) );
		$order->calculate_totals( false );
	}

	private static function get_net_paid_amount( $order ) {
		$paid = $order->is_paid() ? max( 0, (float) $order->get_total() - (float) $order->get_total_refunded() ) : 0;
		$delta_orders = wc_get_orders(
			array(
				'type' => 'shop_order',
				'limit' => -1,
				'return' => 'objects',
				'status' => 'any',
				'meta_query' => array(
					array(
						'key' => '_mtal_booking_edit_delta_for',
						'value' => $order->get_id(),
						'compare' => '=',
					),
				),
			)
		);
		foreach ( $delta_orders as $delta_order ) {
			if ( $delta_order instanceof WC_Order && $delta_order->is_paid() ) {
				$paid += max( 0, (float) $delta_order->get_total() - (float) $delta_order->get_total_refunded() );
			}
		}
		$credits = $order->get_meta( '_mtal_booking_edit_credit_entries', true );
		if ( is_array( $credits ) ) {
			foreach ( $credits as $entry ) {
				if ( is_array( $entry ) && empty( $entry['deleted_at'] ) ) {
					$amount = isset( $entry['amount'] ) ? (float) $entry['amount'] : 0;
					$applied = isset( $entry['applied_amount'] ) ? (float) $entry['applied_amount'] : 0;
					$paid -= max( 0, $amount - $applied );
				}
			}
		}
		return max( 0, $paid );
	}

	private static function create_delta_order( $booking_order, $temporary_id, $suite_id, $check_in, $check_out, $guests, $new_total, $delta_amount, $expires_at, $credit_entries = array(), $pricing_snapshot = array() ) {
		try {
			$delta_order = wc_create_order( array( 'customer_id' => $booking_order->get_customer_id() ) );
		} catch ( Exception $exception ) {
			return new WP_Error( 'mtal_edit_delta_order_create_failed', 'سفارش مابه‌التفاوت ایجاد نشد.' );
		}
		if ( is_wp_error( $delta_order ) || ! $delta_order ) {
			return new WP_Error( 'mtal_edit_delta_order_create_failed', 'سفارش مابه‌التفاوت ایجاد نشد.' );
		}

		$item = new WC_Order_Item_Fee();
		$item->set_name( 'مابه‌التفاوت تغییر رزرو #' . $booking_order->get_order_number() );
		$item->set_amount( (float) $delta_amount );
		$item->set_total( (float) $delta_amount );
		$item->set_tax_status( 'none' );
		$delta_order->add_item( $item );
		$delta_order->set_currency( $booking_order->get_currency() );
		$delta_order->set_billing_first_name( $booking_order->get_billing_first_name() );
		$delta_order->set_billing_last_name( $booking_order->get_billing_last_name() );
		$billing_email = $booking_order->get_billing_email();
		if ( ! $billing_email && $booking_order->get_customer_id() ) {
			$customer_user = get_user_by( 'id', $booking_order->get_customer_id() );
			$billing_email = $customer_user ? $customer_user->user_email : '';
		}
		$delta_order->set_billing_email( $billing_email );
		$delta_order->set_billing_phone( $booking_order->get_billing_phone() );
		if ( $booking_order->get_payment_method() ) {
			$delta_order->set_payment_method( $booking_order->get_payment_method() );
			$delta_order->set_payment_method_title( $booking_order->get_payment_method_title() );
		}
		$delta_order->calculate_totals( false );
		$delta_order->update_meta_data( '_mtal_booking_edit_delta_for', $booking_order->get_id() );
		$delta_order->update_meta_data( '_mtal_booking_edit_temp_hold_owner', $temporary_id );
		$delta_order->update_meta_data( '_mtal_booking_edit_delta_expires_at', $expires_at );
		MTAL_Booking_Pricing_Snapshot::save_to_order( $delta_order, $pricing_snapshot );
		$delta_order->update_meta_data( '_mtal_booking_edit_target', array(
			'suite_id' => $suite_id,
			'check_in' => $check_in,
			'check_out' => $check_out,
			'guests' => $guests,
			'new_total' => $new_total,
			'pricing_snapshot' => $pricing_snapshot,
			'credit_entries' => is_array( $credit_entries ) ? $credit_entries : array(),
		) );
		$delta_order->save();
		$delta_order->update_status( 'mtal-delta-pay', 'در انتظار پرداخت مابه‌التفاوت تغییر رزرو #' . $booking_order->get_order_number() . '؛ مهلت پرداخت ۳۰ دقیقه است.' );
		$delta_order->add_order_note( 'برای قطعی‌شدن تغییر رزرو، سوئیت و تاریخ‌های جدید به‌صورت موقت تا پایان مهلت پرداخت نگه داشته شده‌اند.' );
		return $delta_order;
	}

	private static function send_delta_invoice( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->get_billing_email() || ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return;
		}
		$emails = WC()->mailer()->get_emails();
		if ( isset( $emails['WC_Email_Customer_Invoice'] ) && method_exists( $emails['WC_Email_Customer_Invoice'], 'trigger' ) ) {
			$emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $order );
		}
	}

	public static function filter_delta_invoice_subject( $subject, $order ) {
		if ( $order instanceof WC_Order && $order->get_meta( '_mtal_booking_edit_delta_for' ) ) {
			return 'پرداخت مابه‌التفاوت تغییر رزرو - سفارش #' . $order->get_order_number();
		}
		return $subject;
	}

	public static function render_delta_email_notice( $order, $sent_to_admin, $plain_text, $email ) {
		if ( ! $order instanceof WC_Order || ! $order->get_meta( '_mtal_booking_edit_delta_for' ) || $sent_to_admin ) {
			return;
		}
		$expires = absint( $order->get_meta( '_mtal_booking_edit_delta_expires_at' ) );
		$message = 'برای نهایی‌شدن تغییر رزرو، لطفاً مابه‌التفاوت را از طریق لینک پرداخت همین ایمیل حداکثر تا ۳۰ دقیقه آینده پرداخت کنید. در این مدت رزرو قبلی شما محفوظ است.';
		$target = $order->get_meta( '_mtal_booking_edit_target', true );
		$details = array();
		if ( is_array( $target ) ) {
			$suite_name = ! empty( $target['suite_id'] ) ? get_the_title( absint( $target['suite_id'] ) ) : '';
			if ( $suite_name ) {
				$details[] = 'سوئیت جدید: ' . $suite_name;
			}
			if ( ! empty( $target['check_in'] ) && ! empty( $target['check_out'] ) ) {
				$details[] = 'تاریخ اقامت جدید: ' . $target['check_in'] . ' تا ' . $target['check_out'];
			}
			if ( ! empty( $target['guests'] ) ) {
				$details[] = 'تعداد نفرات: ' . absint( $target['guests'] );
			}
			if ( isset( $target['new_total'] ) ) {
				$details[] = 'مبلغ جدید رزرو: ' . wp_strip_all_tags( MTAL_Persian_Calendar::format_price_persian( (float) $target['new_total'], array( 'currency' => $order->get_currency() ) ) );
			}
		}
		if ( $plain_text ) {
			echo "\n" . $message . "\n";
			foreach ( $details as $detail ) {
				echo $detail . "\n";
			}
			if ( $expires ) {
				echo 'پایان مهلت پرداخت: ' . wp_date( 'Y-m-d H:i', $expires, wp_timezone() ) . "\n";
			}
		} else {
			echo '<p>' . esc_html( $message ) . '</p>';
			if ( ! empty( $details ) ) {
				echo '<ul>';
				foreach ( $details as $detail ) {
					echo '<li>' . esc_html( $detail ) . '</li>';
				}
				echo '</ul>';
			}
			if ( $expires ) {
				echo '<p><strong>پایان مهلت پرداخت: </strong>' . esc_html( wp_date( 'Y-m-d H:i', $expires, wp_timezone() ) ) . '</p>';
			}
		}
	}

	private static function redirect_after_save_with_locks( $order_id, $notice, $locks ) {
		self::release_locks( $locks );
		self::redirect_after_save( $order_id, $notice );
	}

	private static function redirect_after_save( $order_id, $notice ) {
		$redirect = wp_get_referer();
		if ( ! $redirect && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$redirect = wc_get_account_endpoint_url( 'mtal-bookings' );
		}
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}
		$redirect = add_query_arg( array( 'mtal_booking_edit_notice' => sanitize_key( $notice ), 'mtal_booking_edit_order' => absint( $order_id ) ), $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function handle_delta_failed_payment( $order_id ) {
		$delta = wc_get_order( absint( $order_id ) );
		if ( ! $delta || ! $delta->get_meta( '_mtal_booking_edit_delta_for' ) || $delta->is_paid() ) {
			return;
		}
		$parent_id = absint( $delta->get_meta( '_mtal_booking_edit_delta_for' ) );
		$parent = wc_get_order( $parent_id );
		if ( ! $parent ) {
			self::release_temporary_holds( absint( $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) ) );
			return;
		}
		$target = $delta->get_meta( '_mtal_booking_edit_target', true );
		$suite_ids = array( absint( $parent->get_meta( '_mtal_booking_suite_id' ) ), is_array( $target ) && isset( $target['suite_id'] ) ? absint( $target['suite_id'] ) : 0 );
		$locks = self::acquire_locks( $parent_id, $suite_ids );
		if ( is_wp_error( $locks ) ) {
			wp_schedule_single_event( time() + 15, 'mtal_booking_edit_retry_failed_delta', array( absint( $order_id ) ) );
			return;
		}
		try {
			$delta = wc_get_order( absint( $order_id ) );
			$parent = wc_get_order( $parent_id );
			if ( ! $delta || ! $parent || ! $delta->get_meta( '_mtal_booking_edit_delta_for' ) || $delta->is_paid() || 'failed' !== $delta->get_status() ) {
				return;
			}
			$delta->update_meta_data( '_mtal_booking_edit_delta_failed', 'yes' );
			$delta->add_order_note( 'پرداخت مابه‌التفاوت ناموفق شد؛ تاریخ‌های موقت آزاد و رزرو قبلی حفظ شد.' );
			$delta->save();
			self::release_temporary_holds( absint( $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) ) );
			if ( absint( $parent->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) ) === $delta->get_id() ) {
				$parent->delete_meta_data( '_mtal_booking_edit_pending' );
				$parent->save();
			}
		} finally {
			self::release_locks( $locks );
		}
	}

	public static function cancel_pending_edit( $order_id ) {
		$order_id = absint( $order_id );
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$is_delta = (bool) $order->get_meta( '_mtal_booking_edit_delta_for' );
		// Expiry and parent-cancellation callers set these markers before
		// changing the delta status and perform the associated cleanup while
		// already holding the required locks. Avoid reacquiring those locks
		// from this nested WooCommerce status hook.
		if ( $is_delta && ( 'yes' === $order->get_meta( '_mtal_booking_edit_delta_expired' ) || 'yes' === $order->get_meta( '_mtal_booking_edit_delta_cancelled' ) ) ) {
			return;
		}
		$parent_id = $is_delta ? absint( $order->get_meta( '_mtal_booking_edit_delta_for' ) ) : $order_id;
		$parent = $is_delta ? wc_get_order( $parent_id ) : $order;
		if ( ! $parent ) {
			if ( $is_delta ) {
				self::release_temporary_holds( absint( $order->get_meta( '_mtal_booking_edit_temp_hold_owner' ) ) );
			}
			return;
		}

		$delta = $is_delta ? $order : wc_get_order( absint( $parent->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) ) );
		$target = $delta ? $delta->get_meta( '_mtal_booking_edit_target', true ) : array();
		$suite_ids = array(
			absint( $parent->get_meta( '_mtal_booking_suite_id' ) ),
			is_array( $target ) && isset( $target['suite_id'] ) ? absint( $target['suite_id'] ) : 0,
		);
		$locks = self::acquire_locks( $parent_id, $suite_ids );
		if ( is_wp_error( $locks ) ) {
			wp_schedule_single_event( time() + 15, 'mtal_booking_edit_retry_cancel_cleanup', array( $order_id ) );
			return;
		}

		try {
			$order = wc_get_order( $order_id );
			$parent = $is_delta ? wc_get_order( $parent_id ) : $order;
			if ( ! $order || ! $parent || 'cancelled' !== $order->get_status() ) {
				return;
			}

			if ( $is_delta ) {
				if ( 'yes' !== $order->get_meta( '_mtal_booking_edit_delta_expired' ) ) {
					$order->update_meta_data( '_mtal_booking_edit_delta_cancelled', 'yes' );
				}
				self::release_temporary_holds( absint( $order->get_meta( '_mtal_booking_edit_temp_hold_owner' ) ) );
				if ( absint( $parent->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) ) === $order->get_id() ) {
					$parent->delete_meta_data( '_mtal_booking_edit_pending' );
					$parent->save();
				}
				$order->save();
				return;
			}

			if ( ! $parent->get_meta( '_mtal_booking_edit_pending' ) ) {
				return;
			}
			$delta_id = absint( $parent->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) );
			$delta = $delta_id ? wc_get_order( $delta_id ) : false;
			if ( $delta && ! $delta->is_paid() && 'cancelled' !== $delta->get_status() ) {
				$delta->update_meta_data( '_mtal_booking_edit_delta_cancelled', 'yes' );
				$delta->add_order_note( 'رزرو اصلی لغو شد؛ درخواست تغییر و لینک پرداخت مابه‌التفاوت باطل شد.' );
				$delta->update_status( 'cancelled', 'درخواست تغییر رزرو لغو شد.' );
			}
			$temp_id = absint( $delta ? $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) : 0 );
			if ( $temp_id ) {
				self::release_temporary_holds( $temp_id );
			}
			$parent->delete_meta_data( '_mtal_booking_edit_pending' );
			$parent->save();
		} finally {
			self::release_locks( $locks );
		}
	}

	public static function expire_delta_order( $delta_order_id ) {
		$delta = wc_get_order( absint( $delta_order_id ) );
		if ( ! $delta || ! $delta->get_meta( '_mtal_booking_edit_delta_for' ) ) {
			return;
		}
		$parent_id = absint( $delta->get_meta( '_mtal_booking_edit_delta_for' ) );
		$parent = wc_get_order( $parent_id );
		if ( ! $parent ) {
			self::release_temporary_holds( absint( $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) ) );
			return;
		}
		$target = $delta->get_meta( '_mtal_booking_edit_target', true );
		$suite_ids = array( absint( $parent->get_meta( '_mtal_booking_suite_id' ) ), is_array( $target ) && isset( $target['suite_id'] ) ? absint( $target['suite_id'] ) : 0 );
		$locks = self::acquire_locks( $parent_id, $suite_ids );
		if ( is_wp_error( $locks ) ) {
			wp_schedule_single_event( time() + 30, 'mtal_booking_edit_expire_delta_order', array( $delta_order_id ) );
			return;
		}
		try {
			$delta = wc_get_order( absint( $delta_order_id ) );
			$parent = wc_get_order( $parent_id );
			$expires = absint( $delta ? $delta->get_meta( '_mtal_booking_edit_delta_expires_at' ) : 0 );
			if ( ! $delta || ! $parent || $delta->is_paid() || 'mtal-delta-pay' !== $delta->get_status() || $expires > time() ) {
				if ( $expires > time() ) {
					wp_schedule_single_event( $expires, 'mtal_booking_edit_expire_delta_order', array( $delta_order_id ) );
				}
				return;
			}
			$temp_id = absint( $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) );
			self::release_temporary_holds( $temp_id );
			$delta->update_meta_data( '_mtal_booking_edit_delta_expired', 'yes' );
			$delta->add_order_note( 'مهلت ۳۰ دقیقه‌ای پرداخت مابه‌التفاوت پایان یافت؛ رزرو اصلی بدون تغییر حفظ شد.' );
			$delta->update_status( 'cancelled', 'مهلت پرداخت مابه‌التفاوت پایان یافت.' );
			if ( absint( $parent->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) ) === $delta_order_id ) {
				$parent->delete_meta_data( '_mtal_booking_edit_pending' );
				$parent->save();
			}
		} finally {
			self::release_locks( $locks );
		}
	}

	/**
	 * Called by the booking workflow while the delta order transition lock is held.
	 */
	public static function confirm_delta_payment( $delta_order_id ) {
		$delta = wc_get_order( absint( $delta_order_id ) );
		if ( ! $delta || ! $delta->is_paid() || ! $delta->get_meta( '_mtal_booking_edit_delta_for' ) || 'yes' === $delta->get_meta( '_mtal_booking_edit_delta_committed' ) ) {
			return;
		}
		$parent_id = absint( $delta->get_meta( '_mtal_booking_edit_delta_for' ) );
		$parent = wc_get_order( $parent_id );
		if ( ! $parent ) {
			self::mark_delta_late_payment( $delta, 'سفارش رزرو اصلی پیدا نشد.' );
			self::release_temporary_holds( absint( $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) ) );
			return;
		}
		$target = $delta->get_meta( '_mtal_booking_edit_target', true );
		if ( ! is_array( $target ) || empty( $target['suite_id'] ) ) {
			self::mark_delta_late_payment( $delta, 'اطلاعات تغییر رزرو ناقص است.' );
			self::release_temporary_holds( absint( $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) ) );
			return;
		}
		$locks = self::acquire_locks( $parent_id, array( absint( $parent->get_meta( '_mtal_booking_suite_id' ) ), absint( $target['suite_id'] ) ) );
		if ( is_wp_error( $locks ) ) {
			wp_schedule_single_event( time() + 15, 'mtal_booking_retry_payment_confirmation', array( $delta_order_id ) );
			return;
		}
		try {
			$delta = wc_get_order( absint( $delta_order_id ) );
			$parent = wc_get_order( $parent_id );
			$expires = absint( $delta ? $delta->get_meta( '_mtal_booking_edit_delta_expires_at' ) : 0 );
			$pending_id = absint( $parent ? $parent->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) : 0 );
			$temp_id = absint( $delta ? $delta->get_meta( '_mtal_booking_edit_temp_hold_owner' ) : 0 );
			if ( ! $delta || ! $parent || ! $delta->is_paid() || $expires <= time() || $pending_id !== $delta_order_id || 'yes' !== $parent->get_meta( '_mtal_booking_edit_pending' ) || $parent->get_meta( '_mtal_booking_cancelled_at' ) || 'cancelled' === $parent->get_status() ) {
				self::mark_delta_late_payment( $delta, 'پرداخت پس از انقضای درخواست تغییر یا لغو رزرو دریافت شد؛ رزرو قبلی بدون تغییر باقی ماند.' );
				self::release_temporary_holds( $temp_id );
				return;
			}

			$old_suite_id = absint( $parent->get_meta( '_mtal_booking_suite_id' ) );
			$old_dates = self::get_stay_dates( $parent->get_meta( '_mtal_booking_check_in' ), $parent->get_meta( '_mtal_booking_check_out' ) );
			$new_dates = self::get_stay_dates( $target['check_in'], $target['check_out'] );
			if ( is_wp_error( $old_dates ) || is_wp_error( $new_dates ) ) {
				self::mark_delta_late_payment( $delta, 'تاریخ‌های رزرو برای نهایی‌سازی معتبر نیستند.' );
				self::release_temporary_holds( $temp_id );
				return;
			}
			$committed = self::commit_temporary_holds(
				$temp_id,
				$parent_id,
				$old_suite_id,
				$old_dates,
				absint( $target['suite_id'] ),
				$new_dates,
				0,
				function() use ( $parent, $delta, $target ) {
					$parent->update_meta_data( '_mtal_booking_suite_id', absint( $target['suite_id'] ) );
					$parent->update_meta_data( '_mtal_booking_check_in', sanitize_text_field( $target['check_in'] ) );
					$parent->update_meta_data( '_mtal_booking_check_out', sanitize_text_field( $target['check_out'] ) );
					$parent->update_meta_data( '_mtal_booking_guests', absint( $target['guests'] ) );
					$parent->update_meta_data( '_mtal_booking_total', (float) $target['new_total'] );
					if ( isset( $target['credit_entries'] ) && is_array( $target['credit_entries'] ) ) {
						$parent->update_meta_data( '_mtal_booking_edit_credit_entries', $target['credit_entries'] );
					}
					if ( isset( $target['pricing_snapshot'] ) && is_array( $target['pricing_snapshot'] ) ) {
						MTAL_Booking_Pricing_Snapshot::append_revision( $parent, $target['pricing_snapshot'], 'paid_delta_edit' );
					}
					$parent->delete_meta_data( '_mtal_booking_edit_pending' );
					$parent->delete_meta_data( '_mtal_booking_edit_pending_delta_order_id' );
					$parent->delete_meta_data( '_mtal_booking_edit_pending_since' );
					$parent->add_order_note( 'پرداخت مابه‌التفاوت سفارش #' . $delta->get_order_number() . ' موفق بود؛ تغییرات رزرو قطعی شد.' );
					$saved_parent_id = $parent->save();
					if ( absint( $saved_parent_id ) !== absint( $parent->get_id() ) ) {
						return false;
					}
					$delta->update_meta_data( '_mtal_booking_edit_delta_committed', 'yes' );
					$delta->add_order_note( 'تغییرات رزرو اصلی #' . $parent->get_order_number() . ' پس از پرداخت با موفقیت نهایی شد.' );
					$saved_delta_id = $delta->save();
					return absint( $saved_delta_id ) === absint( $delta->get_id() );
				}
			);
			if ( is_wp_error( $committed ) ) {
				self::mark_delta_late_payment( $delta, $committed->get_error_message() );
				self::release_temporary_holds( $temp_id );
				return;
			}

			// A paid delta order commits the new stay dates on the parent order.
			if ( class_exists( 'MTAL_Booking_Lifecycle' ) ) {
				do_action( 'mtal_booking_dates_updated', $parent_id );
			}
			if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
				MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_delta_payment', $parent_id, array( 'source' => 'delta_payment', 'delta_order_id' => $delta_order_id ) );
			}
		} finally {
			self::release_locks( $locks );
		}
	}

	private static function mark_delta_late_payment( $delta, $reason ) {
		if ( ! $delta instanceof WC_Order ) {
			return;
		}
		$delta->update_meta_data( '_mtal_booking_edit_delta_late_payment', 'yes' );
		$delta->add_order_note( $reason . ' نیازمند بررسی مدیر است.' );
		$delta->update_status( 'on-hold', 'پرداخت مابه‌التفاوت دیرهنگام؛ نیازمند بررسی مدیر.' );
	}


}

MTAL_Booking_Edit_Reservations::init();
