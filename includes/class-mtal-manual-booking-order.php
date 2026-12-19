<?php
/**
 * WooCommerce order foundation for newly created manager-entered MTAL bookings.
 *
 * Legacy manual bookings and historical stay records remain in their existing
 * repositories and are deliberately not migrated by this class.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Manual_Booking_Order {

	const SOURCE_META_KEY = '_mtal_booking_source';
	const SOURCE_MANUAL = 'manual';
	const CUSTOMER_META_KEY = '_mtal_customer_id';
	const CREATED_BY_META_KEY = '_mtal_booking_created_by';
	const PAYMENT_METHOD_ID = 'mtal_manual';
	const PAYMENT_METHOD_TITLE = 'پرداخت حضوری توسط مدیر';

	/**
	 * Create the WooCommerce order foundation for a new manager-entered booking.
	 *
	 * This method creates no calendar hold and sends no notification. Those
	 * coordinated operations are added by the later workflow stages.
	 *
	 * @param array $data Booking data.
	 * @return WC_Order|WP_Error
	 */
	public static function create_order( $data ) {
		if ( ! function_exists( 'wc_create_order' ) || ! function_exists( 'wc_get_order' ) || ! class_exists( 'WC_Order_Item_Fee' ) ) {
			return new WP_Error( 'mtal_manual_booking_woocommerce_unavailable', 'ووکامرس برای ایجاد سفارش رزرو در دسترس نیست.' );
		}
		if ( ! is_array( $data ) || ! class_exists( 'MTAL_Customer_Registry' ) || ! class_exists( 'MTAL_Booking_Admin' ) || ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			return new WP_Error( 'mtal_manual_booking_dependencies_missing', 'پیش‌نیازهای ثبت رزرو دستی آماده نیستند.' );
		}

		$suite_id = isset( $data['suite_id'] ) ? absint( $data['suite_id'] ) : 0;
		$customer_registry_id = isset( $data['customer_registry_id'] ) ? absint( $data['customer_registry_id'] ) : 0;
		$creator_id = get_current_user_id();
		if ( ! $suite_id || ! $customer_registry_id || ! $creator_id || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			return new WP_Error( 'mtal_manual_booking_forbidden', 'برای ثبت این رزرو یا دسترسی به سوئیت مجوز کافی ندارید.' );
		}

		$suite_post = get_post( $suite_id );
		if ( ! $suite_post || 'mtal_suite' !== $suite_post->post_type || 'publish' !== $suite_post->post_status ) {
			return new WP_Error( 'mtal_manual_booking_invalid_suite', 'سوئیت انتخاب‌شده معتبر یا منتشرشده نیست.' );
		}

		$customer = MTAL_Customer_Registry::get_by_id( $customer_registry_id );
		if ( ! $customer || is_wp_error( $customer ) ) {
			return new WP_Error( 'mtal_manual_booking_customer_missing', 'پروفایل مشتری در دفتر هویت MTAL پیدا نشد.' );
		}
		$phone = MTAL_Customer_Registry::normalize_phone( $customer->phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$check_in = isset( $data['check_in'] ) && is_scalar( $data['check_in'] ) ? sanitize_text_field( (string) $data['check_in'] ) : '';
		$check_out = isset( $data['check_out'] ) && is_scalar( $data['check_out'] ) ? sanitize_text_field( (string) $data['check_out'] ) : '';
		$start = MTAL_Persian_Calendar::normalize_booking_date( $check_in );
		$end = MTAL_Persian_Calendar::normalize_booking_date( $check_out );
		if ( ! $start || ! $end || is_wp_error( $start ) || is_wp_error( $end ) || empty( $start['jdn'] ) || empty( $end['jdn'] ) || $end['jdn'] <= $start['jdn'] ) {
			return new WP_Error( 'mtal_manual_booking_invalid_dates', 'تاریخ ورود و خروج معتبر نیستند.' );
		}
		$check_in = (string) $start['slash'];
		$check_out = (string) $end['slash'];

		$guests = isset( $data['guests'] ) ? absint( $data['guests'] ) : 0;
		if ( $guests < 1 ) {
			return new WP_Error( 'mtal_manual_booking_invalid_guests', 'تعداد مسافران باید حداقل یک نفر باشد.' );
		}

		$raw_total = isset( $data['total'] ) ? $data['total'] : null;
		if ( ! is_scalar( $raw_total ) ) {
			return new WP_Error( 'mtal_manual_booking_invalid_total', 'مبلغ توافق‌شده رزرو معتبر نیست.' );
		}
		$normalized_total = strtr( (string) $raw_total, array( '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9' ) );
		$normalized_total = str_replace( array( ',', '٬', ' ' ), '', $normalized_total );
		if ( ! is_numeric( $normalized_total ) ) {
			return new WP_Error( 'mtal_manual_booking_invalid_total', 'مبلغ توافق‌شده رزرو معتبر نیست.' );
		}
		$total = (float) wc_format_decimal( $normalized_total, wc_get_price_decimals() );
		if ( $total <= 0 ) {
			return new WP_Error( 'mtal_manual_booking_invalid_total', 'مبلغ توافق‌شده باید بیشتر از صفر باشد.' );
		}

		$linked_user_id = ! empty( $customer->wp_user_id ) ? absint( $customer->wp_user_id ) : 0;
		// Registry linkage is authoritative. A staff-entered phone alone never
		// creates or selects a WordPress account.
		if ( $linked_user_id && ! get_userdata( $linked_user_id ) ) {
			return new WP_Error( 'mtal_manual_booking_customer_link_invalid', 'اتصال حساب کاربری پروفایل مشتری معتبر نیست و نیازمند بررسی است.' );
		}

		try {
			$order = wc_create_order( array( 'customer_id' => $linked_user_id ) );
		} catch ( Exception $exception ) {
			return new WP_Error( 'mtal_manual_booking_order_create_failed', 'ایجاد سفارش ووکامرس انجام نشد.' );
		}
		if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
			return new WP_Error( 'mtal_manual_booking_order_create_failed', 'ووکامرس سفارش رزرو را ایجاد نکرد.' );
		}

		$booking_created_at = time();

		try {
			$item = new WC_Order_Item_Fee();
			$suite_name = get_the_title( $suite_id );
			$item->set_name( 'رزرو حضوری - ' . ( $suite_name ? $suite_name : 'سوئیت #' . $suite_id ) );
			$item->set_amount( $total );
			$item->set_total( $total );
			$item->set_tax_status( 'none' );
			$order->add_item( $item );

			$order->set_currency( get_woocommerce_currency() );
			$order->set_billing_first_name( sanitize_text_field( (string) $customer->first_name ) );
			$order->set_billing_last_name( sanitize_text_field( (string) $customer->last_name ) );
			$order->set_billing_phone( $phone );
			if ( ! empty( $customer->email ) && is_email( $customer->email ) ) {
				$order->set_billing_email( sanitize_email( $customer->email ) );
			}
			$order->calculate_totals( false );

			$order->update_meta_data( self::SOURCE_META_KEY, self::SOURCE_MANUAL );
			$order->update_meta_data( self::CUSTOMER_META_KEY, $customer_registry_id );
			$order->update_meta_data( self::CREATED_BY_META_KEY, $creator_id );
			$order->update_meta_data( '_mtal_booking_suite_id', $suite_id );
			$order->update_meta_data( '_mtal_booking_check_in', $check_in );
			$order->update_meta_data( '_mtal_booking_check_out', $check_out );
			$order->update_meta_data( '_mtal_booking_guests', $guests );
			$order->update_meta_data( '_mtal_booking_total', $total );
			$order->update_meta_data( '_mtal_booking_created_at', $booking_created_at );
			$order->update_meta_data( '_mtal_booking_expires_at', $booking_created_at + ( MTAL_Booking_Workflow::HOLD_MINUTES * MINUTE_IN_SECONDS ) );
			$order->update_meta_data( '_mtal_booking_manual_payment_method_id', self::PAYMENT_METHOD_ID );
			$order->update_meta_data( '_mtal_booking_manual_payment_method_title', self::PAYMENT_METHOD_TITLE );
			$order->update_meta_data( '_mtal_booking_approval_state', 'awaiting_manager' );
			$order->update_meta_data( '_mtal_booking_price_source', 'manager_agreed' );
			$manager_notes = isset( $data['notes'] ) ? sanitize_textarea_field( $data['notes'] ) : '';
			if ( '' !== $manager_notes ) {
				$order->update_meta_data( '_mtal_booking_manager_notes', $manager_notes );
				$order->add_order_note( 'یادداشت مدیر هنگام ثبت رزرو: ' . $manager_notes );
			}
			$order->set_status( 'mtal-pending' );
			$order->add_order_note( 'درخواست رزرو دستی جدید توسط مدیر ثبت شد. شماره تلفن صرفاً از پروفایل مشتری دریافت شده و به‌تنهایی احراز هویت حساب محسوب نمی‌شود.' );
			$order->save();
		} catch ( Exception $exception ) {
			$order->update_status( 'failed', 'ساخت اطلاعات پایه رزرو دستی کامل نشد.' );
			return new WP_Error( 'mtal_manual_booking_order_setup_failed', 'ذخیره اطلاعات پایه سفارش رزرو دستی کامل نشد.' );
		}

		return $order;
	}
}
