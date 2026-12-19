<?php
/**
 * Build the approved template variables for MTAL booking notifications.
 *
 * This class only prepares message parameters. It never resolves recipients
 * or sends notifications.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Variable_Builder {

	/**
	 * Event types supported by the booking notification pipeline.
	 *
	 * @return string[]
	 */
	private static function get_supported_events() {
		return array(
			'mtal_booking_created',
			'mtal_booking_approved',
			'mtal_booking_rejected',
			'mtal_booking_payment_confirmed',
			'mtal_booking_delta_payment',
			'mtal_booking_checkin',
			'mtal_booking_checkout',
			'mtal_booking_review_invitation',
			'mtal_booking_review_reminder_3',
			'mtal_booking_review_reminder_7',
			'mtal_booking_cancelled_by_guest',
			'mtal_booking_cancelled_by_manager',
		);
	}

	/**
	 * Build a strict, whitelisted set of Nias pattern parameters.
	 *
	 * Dates are already stored as Jalali booking dates. They are normalized
	 * through the calendar's own date parser and are not converted through
	 * the server's Gregorian timezone.
	 *
	 * @param WC_Order|int $order      Booking order or ID.
	 * @param string                 $event_type Booking event identifier.
	 * @param DateTimeInterface|string|null $event_time Event occurrence time (UTC MySQL string or date object).
	 * @return array|WP_Error
	 */
	public static function build( $order, $event_type, $event_time = null ) {
		if ( is_numeric( $order ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order ) ) : false;
		}

		if ( ! ( $order instanceof WC_Order ) ) {
			return new WP_Error( 'mtal_variables_invalid_order', 'سفارش رزرو معتبر نیست.' );
		}

		$event_type = sanitize_key( $event_type );
		if ( ! in_array( $event_type, self::get_supported_events(), true ) ) {
			return new WP_Error( 'mtal_variables_unknown_event', 'نوع رویداد برای ساخت متغیرهای پیامک شناخته‌شده نیست.' );
		}

		if ( ! class_exists( 'MTAL_Persian_Calendar' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return new WP_Error( 'mtal_variables_dependencies_missing', 'تقویم یا اطلاعات سوئیت برای ساخت متن پیامک در دسترس نیست.' );
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_variables_invalid_suite', 'سوئیت معتبر برای این سفارش پیدا نشد.' );
		}

		$suite = MTAL_Suite_Registry::get_display_data( $suite_id );
		if ( ! is_array( $suite ) || empty( $suite['title'] ) ) {
			return new WP_Error( 'mtal_variables_suite_title_missing', 'عنوان نمایشی سوئیت برای پیامک پیدا نشد.' );
		}

		$check_in_raw  = (string) $order->get_meta( '_mtal_booking_check_in' );
		$check_out_raw = (string) $order->get_meta( '_mtal_booking_check_out' );
		$check_in      = MTAL_Persian_Calendar::normalize_booking_date( $check_in_raw );
		$check_out     = MTAL_Persian_Calendar::normalize_booking_date( $check_out_raw );

		if ( ! $check_in || ! $check_out || (int) $check_out['jdn'] <= (int) $check_in['jdn'] ) {
			return new WP_Error( 'mtal_variables_invalid_dates', 'تاریخ ورود یا خروج ثبت‌شده برای این رزرو معتبر نیست.' );
		}

		$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
		if ( $guests < 1 ) {
			return new WP_Error( 'mtal_variables_invalid_guests', 'تعداد نفرات ثبت‌شده برای این رزرو معتبر نیست.' );
		}

		$stay_nights = (int) $check_out['jdn'] - (int) $check_in['jdn'];
		$total       = $order->get_meta( '_mtal_booking_total' );
		if ( ! is_numeric( $total ) || (float) $total < 0 ) {
			$total = $order->get_total();
		}
		if ( ! is_numeric( $total ) || (float) $total < 0 ) {
			return new WP_Error( 'mtal_variables_invalid_total', 'مبلغ ثبت‌شده برای این رزرو معتبر نیست.' );
		}

		$status = function_exists( 'wc_get_order_status_name' )
			? wc_get_order_status_name( $order->get_status() )
			: $order->get_status();

		$booking_link = method_exists( $order, 'get_view_order_url' )
			? $order->get_view_order_url()
			: '';
		$payment_link = '';
		if ( ! $order->is_paid() && 'pending' === $order->get_status() ) {
			$payment_link = $order->get_checkout_payment_url();
		}

		$event_datetime = self::normalize_event_datetime( $event_time );
		$event_date = $event_datetime instanceof DateTimeInterface
			? MTAL_Persian_Calendar::format_jalali_datetime( $event_datetime )
			: '';

		$formatted_total = function_exists( 'wc_price' )
			? MTAL_Persian_Calendar::format_price_persian( (float) $total, array( 'currency' => $order->get_currency() ) )
			: (string) $total;
		$formatted_total = html_entity_decode(
			wp_strip_all_tags( (string) $formatted_total ),
			ENT_QUOTES,
			get_bloginfo( 'charset' ) ? get_bloginfo( 'charset' ) : 'UTF-8'
		);
		$formatted_total = trim( preg_replace( '/\\s+/u', ' ', $formatted_total ) );

		$variables = array(
			'mtal_suite_name'      => sanitize_text_field( $suite['title'] ),
			'mtal_checkin_date'    => self::to_persian_digits( $check_in['slash'] ),
			'mtal_checkout_date'   => self::to_persian_digits( $check_out['slash'] ),
			'mtal_guest_count'     => self::to_persian_digits( (string) $guests ),
			'mtal_stay_nights'     => self::to_persian_digits( (string) $stay_nights ),
			'mtal_booking_total'   => sanitize_text_field( $formatted_total ),
			'mtal_booking_status'  => sanitize_text_field( (string) $status ),
			'mtal_booking_link'    => esc_url_raw( (string) $booking_link ),
			'mtal_payment_link'    => esc_url_raw( (string) $payment_link ),
			'mtal_event_date'      => self::to_persian_digits( $event_date ),
			'mtal_booking_number'  => sanitize_text_field( (string) $order->get_order_number() ),
			'mtal_customer_name'   => sanitize_text_field( (string) $order->get_formatted_billing_full_name() ),
		);

		if ( in_array( $event_type, array( 'mtal_booking_cancelled_by_guest', 'mtal_booking_cancelled_by_manager' ), true ) ) {
			$variables['mtal_cancellation_reason'] = sanitize_textarea_field( (string) $order->get_meta( '_mtal_booking_cancel_reason' ) );
		}

		/**
		 * Filter the completed, whitelisted variables for a booking event.
		 *
		 * The filter may change values for localization, but may not add keys.
		 *
		 * @param array    $variables Prepared variables.
		 * @param WC_Order $order     Booking order.
		 * @param string   $event_type Event identifier.
		 */
		$filtered = apply_filters( 'mtal_booking_notification_variables', $variables, $order, $event_type );
		if ( is_array( $filtered ) ) {
			$variables = array_intersect_key( $filtered, $variables );
		}

		foreach ( $variables as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				return new WP_Error( 'mtal_variables_invalid_value', 'یکی از مقادیر الگوی پیامک معتبر نیست.' );
			}
			$variables[ $key ] = (string) $value;
		}

		return $variables;
	}

	/**
	 * Normalize the persisted event timestamp into the WordPress site timezone.
	 *
	 * The event outbox stores UTC MySQL timestamps. Using that timestamp keeps
	 * the message date stable across retries instead of showing worker time.
	 *
	 * @param DateTimeInterface|string|null $event_time Event occurrence time.
	 * @return DateTimeInterface|null
	 */
	private static function normalize_event_datetime( $event_time ) {
		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );

		if ( $event_time instanceof DateTimeInterface ) {
			$datetime = DateTimeImmutable::createFromInterface( $event_time );
			return $datetime->setTimezone( $timezone );
		}

		if ( is_string( $event_time ) && '' !== trim( $event_time ) ) {
			$datetime = DateTimeImmutable::createFromFormat(
				'!Y-m-d H:i:s',
				trim( $event_time ),
				new DateTimeZone( 'UTC' )
			);
			if ( $datetime instanceof DateTimeImmutable ) {
				return $datetime->setTimezone( $timezone );
			}
			return null;
		}

		return function_exists( 'current_datetime' ) ? current_datetime() : null;
	}

	/**
	 * Convert ASCII digits to Persian digits without altering other characters.
	 *
	 * @param string $value Input string.
	 * @return string
	 */
	private static function to_persian_digits( $value ) {
		return strtr(
			(string) $value,
			array(
				'0' => '۰',
				'1' => '۱',
				'2' => '۲',
				'3' => '۳',
				'4' => '۴',
				'5' => '۵',
				'6' => '۶',
				'7' => '۷',
				'8' => '۸',
				'9' => '۹',
			)
		);
	}
}
