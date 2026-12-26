<?php
/**
 * Customer-facing, read-only booking history in WooCommerce My Account.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Account_Bookings {

	const ENDPOINT       = 'mtal-customer-bookings';
	const REWRITE_VERSION = '1';
	const PER_PAGE       = 12;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_endpoint' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite_rules' ), 99 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_account_menu_item' ), 40 );
		add_filter( 'woocommerce_my_account_my_orders_columns', array( __CLASS__, 'add_my_orders_booking_column' ), 20 );
		add_action( 'woocommerce_my_account_my_orders_column_mtal-booking-info', array( __CLASS__, 'render_my_orders_booking_column' ) );
		add_action( 'woocommerce_my_account_my_orders_column_order-date', array( __CLASS__, 'render_my_orders_order_date' ) );
		add_action( 'woocommerce_view_order', array( __CLASS__, 'render_view_order_booking_summary' ), 5 );
		add_action( 'woocommerce_pay_order_before_payment', array( __CLASS__, 'render_pay_order_booking_summary' ), 5 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'render_thankyou_booking_summary' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_booking_order_styles' ), 40 );
		add_filter( 'body_class', array( __CLASS__, 'filter_booking_order_body_classes' ) );
		add_filter( 'woocommerce_thankyou_order_received_text', array( __CLASS__, 'filter_booking_order_received_text' ), 10, 2 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render_endpoint' ) );
	}

	public static function register_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	/**
	 * Flush once after this endpoint is first introduced or its rewrite version changes.
	 */
	public static function maybe_flush_rewrite_rules() {
		if ( self::REWRITE_VERSION === get_option( 'mtal_customer_bookings_rewrite_version' ) ) {
			return;
		}

		self::register_endpoint();
		flush_rewrite_rules( false );
		update_option( 'mtal_customer_bookings_rewrite_version', self::REWRITE_VERSION, false );
	}

	public static function activate() {
		self::register_endpoint();
		flush_rewrite_rules();
		update_option( 'mtal_customer_bookings_rewrite_version', self::REWRITE_VERSION, false );
	}

	public static function add_account_menu_item( $items ) {
		if ( ! is_user_logged_in() ) {
			return $items;
		}

		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );

		$items[ self::ENDPOINT ] = 'رزروها';

		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	/**
	 * Fetch only this customer's MTAL booking orders.
	 *
	 * @param int $page Current page.
	 * @return object|array
	 */
	private static function get_customer_orders( $page ) {
		return wc_get_orders(
			array(
				'type'       => 'shop_order',
				'customer_id' => get_current_user_id(),
				'status'     => 'any',
				'limit'      => self::PER_PAGE,
				'page'       => max( 1, absint( $page ) ),
				'paginate'   => true,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => '_mtal_booking_suite_id',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_mtal_manual_booking_id',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}

	private static function is_customer_booking( $order ) {
		return $order instanceof WC_Order
			&& get_current_user_id() === absint( $order->get_customer_id() )
			&& absint( $order->get_meta( '_mtal_booking_suite_id' ) ) > 0;
	}

	/**
	 * Add a read-only MTAL booking summary to WooCommerce's standard order table.
	 * The column remains available for regular WooCommerce orders as well.
	 *
	 * @param array $columns Existing customer order table columns.
	 * @return array
	 */
	public static function add_my_orders_booking_column( $columns ) {
		$booking_column = array( 'mtal-booking-info' => 'اطلاعات رزرو' );
		$updated_columns = array();
		$inserted = false;

		foreach ( $columns as $key => $label ) {
			$updated_columns[ $key ] = $label;
			if ( 'order-number' === $key ) {
				$updated_columns = array_merge( $updated_columns, $booking_column );
				$inserted = true;
			}
		}

		if ( ! $inserted ) {
			$updated_columns = array_merge( $booking_column, $updated_columns );
		}

		return $updated_columns;
	}

	/**
	 * Render booking metadata for the order owner in the standard My Account orders table.
	 * Non-MTAL orders intentionally receive an empty marker; WooCommerce's other columns
	 * and order actions are left untouched.
	 *
	 * @param WC_Order $order Order being rendered by WooCommerce.
	 */
	public static function render_my_orders_booking_column( $order ) {
		if ( ! self::is_customer_booking( $order ) ) {
			echo '<span class="mtal-my-orders-booking-info__empty">—</span>';
			return;
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$suite = self::get_suite_display( $suite_id );
		$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
		$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
		$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );

		echo '<div class="mtal-my-orders-booking-info">';
		echo '<strong class="mtal-my-orders-booking-info__suite">' . esc_html( $suite['title'] ) . '</strong>';
		if ( '' !== $check_in ) {
			echo '<span>ورود: ' . esc_html( $check_in ) . '</span>';
		}
		if ( '' !== $check_out ) {
			echo '<span>خروج: ' . esc_html( $check_out ) . '</span>';
		}
		if ( $guests > 0 ) {
			echo '<span>مهمانان: ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $guests ) ) . ' نفر</span>';
		}
		echo '</div>';
	}

	/**
	 * Render the standard My Account order date in the Jalali calendar.
	 * The stored WooCommerce date and timezone are never modified.
	 *
	 * @param WC_Order $order Order being rendered.
	 */
	public static function render_my_orders_order_date( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$created = $order->get_date_created();
		if ( ! $created ) {
			echo '&mdash;';
			return;
		}

		$datetime = ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( wp_timezone() );
		$formatted = class_exists( 'MTAL_Persian_Calendar' )
			? MTAL_Persian_Calendar::format_jalali_datetime( $datetime )
			: wc_format_datetime( $created, 'Y-m-d' );
		$date_only = trim( strtok( $formatted, ' ' ) );
		echo '<time datetime="' . esc_attr( $datetime->format( 'c' ) ) . '">' . esc_html( $date_only ) . '</time>';
	}

	/**
	 * Add page-specific classes only when the current order belongs to this customer
	 * and is an MTAL booking. These classes scope removal of WooCommerce defaults.
	 *
	 * @param array $classes Existing body classes.
	 * @return array
	 */
	/**
	 * Resolve the current WooCommerce order screen only when it belongs to
	 * the logged-in customer and represents an MTAL booking.
	 *
	 * @return array|false
	 */
	private static function get_current_customer_booking_screen() {
		$screens = array(
			'view'     => 'view-order',
			'pay'      => 'order-pay',
			'thankyou' => 'order-received',
		);

		foreach ( $screens as $context => $query_var ) {
			$order_id = absint( get_query_var( $query_var ) );
			if ( ! $order_id ) {
				continue;
			}

			$order = wc_get_order( $order_id );
			if ( self::is_customer_booking( $order ) ) {
				return array(
					'context' => $context,
					'order'   => $order,
				);
			}
		}

		return false;
	}

	/**
	 * Load the account stylesheet on order-pay and order-received too.
	 * These WooCommerce screens are outside is_account_page(), but need the
	 * same MTAL booking summary and conditional order cleanup styles.
	 */
	public static function enqueue_booking_order_styles() {
		if ( ! self::get_current_customer_booking_screen() ) {
			return;
		}

		$css_path = MTAL_PC_PATH . 'assets/css/mtal-my-account-panel.css';
		wp_enqueue_style(
			'mtal-my-account-panel',
			MTAL_PC_URL . 'assets/css/mtal-my-account-panel.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : MTAL_PC_VERSION
		);
	}

	/**
	 * Add page-specific body classes only for the current customer's MTAL order.
	 *
	 * @param array $classes Existing body classes.
	 * @return array
	 */
	public static function filter_booking_order_body_classes( $classes ) {
		$screen = self::get_current_customer_booking_screen();
		if ( $screen ) {
			$classes[] = 'mtal-booking-order-' . $screen['context'];
		}

		return $classes;
	}

	/**
	 * Replace WooCommerce's generic receipt text for the owner's MTAL booking.
	 *
	 * @param string         $text  Default receipt text.
	 * @param WC_Order|false $order Order received.
	 * @return string
	 */
	public static function filter_booking_order_received_text( $text, $order ) {
		if ( self::is_customer_booking( $order ) ) {
			return 'متشکریم، رزرو شما نهایی شد و منتظر حضور شما هستیم.';
		}

		return $text;
	}

	/**
	 * Resolve a booking order and render its summary on the standard order details page.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public static function render_view_order_booking_summary( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( self::is_customer_booking( $order ) ) {
			self::render_booking_summary( $order, 'view' );
		}
	}

	/**
	 * Render booking details before the payment form, only for the logged-in owner.
	 * WooCommerce's payment template does not pass arguments to this action,
	 * so resolve the order from its registered order-pay query variable.
	 */
	public static function render_pay_order_booking_summary() {
		$order_id = absint( get_query_var( 'order-pay' ) );
		if ( ! $order_id ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( self::is_customer_booking( $order ) ) {
			self::render_booking_summary( $order, 'pay' );
		}
	}

	/**
	 * Render booking details on the thank-you page, only for the logged-in owner.
	 *
	 * @param int $order_id Completed checkout order ID.
	 */
	public static function render_thankyou_booking_summary( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( self::is_customer_booking( $order ) ) {
			self::render_booking_summary( $order, 'thankyou' );
		}
	}

	/**
	 * Shared, read-only booking summary for standard WooCommerce order screens.
	 *
	 * @param WC_Order $order   Verified customer booking order.
	 * @param string   $context Current order screen.
	 */
	private static function render_booking_summary( $order, $context ) {
		if ( ! self::is_customer_booking( $order ) ) {
			return;
		}

		$suite = self::get_suite_display( absint( $order->get_meta( '_mtal_booking_suite_id' ) ) );
		$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
		$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
		$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
		$created = $order->get_date_created();
		$context_titles = array(
			'view'     => 'اطلاعات رزرو این سفارش',
			'pay'      => 'اطلاعات رزرو پیش از پرداخت',
			'thankyou' => 'خلاصه رزرو ثبت‌شده',
		);
		$title = isset( $context_titles[ $context ] ) ? $context_titles[ $context ] : $context_titles['view'];

		echo '<section class="mtal-order-booking-summary mtal-order-booking-summary--' . esc_attr( $context ) . '" aria-labelledby="mtal-order-booking-summary-title">';
		echo '<div class="mtal-order-booking-summary__header">';
		if ( ! empty( $suite['imageUrl'] ) ) {
			echo '<img class="mtal-order-booking-summary__image" src="' . esc_url( $suite['imageUrl'] ) . '" alt="' . esc_attr( $suite['title'] ) . '" loading="lazy" />';
		}
		echo '<div class="mtal-order-booking-summary__heading">';
		echo '<h2 id="mtal-order-booking-summary-title">' . esc_html( $title ) . '</h2>';
		echo '<h3 class="mtal-order-booking-summary__suite">' . esc_html( $suite['title'] ) . '</h3>';
		echo '</div>';
		echo '</div>';
		echo '<dl class="mtal-order-booking-summary__grid">';
		self::render_summary_item( 'شماره سفارش', $order->get_order_number() );
		self::render_summary_item( 'وضعیت سفارش', wp_strip_all_tags( wc_get_order_status_name( $order->get_status() ) ) );
		self::render_summary_item( 'تاریخ ورود', $check_in ? self::format_booking_date_with_weekday( $check_in ) : '—' );
		self::render_summary_item( 'تاریخ خروج', $check_out ? self::format_booking_date_with_weekday( $check_out ) : '—' );
		self::render_summary_item( 'تعداد مهمانان', $guests ? MTAL_Persian_Calendar::format_number_persian( $guests ) . ' نفر' : '—' );
		$pricing_snapshot = self::get_effective_pricing_snapshot( $order );
		$manual_discount_per_night = isset( $pricing_snapshot['manual_discount_per_night_requested'] )
			? max( 0, (float) $pricing_snapshot['manual_discount_per_night_requested'] )
			: max( 0, (float) $order->get_meta( '_mtal_booking_manual_discount_per_night' ) );
		$manual_discount_total = isset( $pricing_snapshot['totals']['manual_discount'] ) ? max( 0, (float) $pricing_snapshot['totals']['manual_discount'] ) : 0;
		if ( $manual_discount_per_night > 0 ) {
			self::render_summary_item( 'تخفیف دستی هر شب', wp_strip_all_tags( MTAL_Persian_Calendar::format_price_persian( $manual_discount_per_night, array( 'currency' => $order->get_currency() ) ) ) );
		}
		if ( $manual_discount_total > 0 ) {
			self::render_summary_item( 'مجموع تخفیف دستی', wp_strip_all_tags( MTAL_Persian_Calendar::format_price_persian( $manual_discount_total, array( 'currency' => $order->get_currency() ) ) ) );
		}
		self::render_summary_item( 'مبلغ نهایی رزرو', wp_strip_all_tags( MTAL_Persian_Calendar::format_price_persian( self::get_current_booking_total( $order ), array( 'currency' => $order->get_currency() ) ) ) );
		if ( $order->get_payment_method_title() ) {
			self::render_summary_item( 'روش پرداخت', $order->get_payment_method_title() );
		}
		if ( $created ) {
			$created_local = ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( wp_timezone() );
			$created_jalali = class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::format_jalali_datetime( $created_local ) : wc_format_datetime( $created );
			self::render_summary_item( 'تاریخ ثبت سفارش', $created_jalali );
		}
		echo '</dl>';
		if ( $order->get_customer_note() ) {
			echo '<p class="mtal-order-booking-summary__note"><strong>یادداشت سفارش:</strong> ' . esc_html( $order->get_customer_note() ) . '</p>';
		}
		echo '</section>';
	}

	/**
	 * Output one escaped label/value pair in the shared summary.
	 *
	 * @param string $label Item label.
	 * @param string $value Item value.
	 */
	private static function render_summary_item( $label, $value ) {
		echo '<div class="mtal-order-booking-summary__item"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
	}

	private static function get_suite_display( $suite_id ) {
		$display = class_exists( 'MTAL_Suite_Registry' )
			? MTAL_Suite_Registry::get_display_data( $suite_id )
			: false;

		if ( ! is_array( $display ) ) {
			$title = get_the_title( $suite_id );
			$display = array(
				'title'    => $title ? $title : 'سوئیت #' . absint( $suite_id ),
				'imageUrl' => '',
				'sourcePostId' => 0,
			);
		}

		$source_post = ! empty( $display['sourcePostId'] )
			? get_post( absint( $display['sourcePostId'] ) )
			: null;

		$display['description'] = '';
		$display['permalink'] = '';
		if ( $source_post && is_post_publicly_viewable( $source_post ) ) {
			$display['permalink'] = get_permalink( $source_post );
		}

		if ( $source_post && ! in_array( $source_post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			$description = trim( (string) $source_post->post_excerpt );
			if ( '' === $description ) {
				$description = (string) $source_post->post_content;
			}
			$display['description'] = wpautop( wp_kses_post( $description ) );
		}

		$display['regularPrice'] = absint( get_post_meta( $suite_id, '_mtal_regular_price', true ) );
		$display['weekendPrice'] = absint( get_post_meta( $suite_id, '_mtal_weekend_price', true ) );
		$display['baseCapacity'] = absint( get_post_meta( $suite_id, '_mtal_base_capacity', true ) );
		$display['maxCapacity'] = absint( get_post_meta( $suite_id, '_mtal_suite_max_capacity', true ) );
		$display['extraGuestPrice'] = absint( get_post_meta( $suite_id, '_mtal_extra_guest_price', true ) );

		return $display;
	}

	private static function render_row( $label, $value ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . wp_kses_post( $value ) . '</td></tr>';
	}

	private static function format_booking_date_with_weekday( $date ) {
		$date = (string) $date;
		if ( '' === $date || ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			return $date;
		}

		$normalized = MTAL_Persian_Calendar::normalize_booking_date( $date );
		if ( ! is_array( $normalized ) || ! isset( $normalized['jdn'] ) ) {
			return $date;
		}

		$weekdays = array( 'شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه' );
		$weekday_index = ( (int) $normalized['jdn'] + 2 ) % 7;
		if ( $weekday_index < 0 ) {
			$weekday_index += 7;
		}

		return MTAL_Persian_Calendar::to_persian_digits( $date ) . ' (' . $weekdays[ $weekday_index ] . ')';
	}

	private static function render_status( $order ) {
		return esc_html( wc_get_order_status_name( $order->get_status() ) );
	}

	/**
	 * Render the stay lifecycle as a compact, read-only progress rail for the guest.
	 *
	 * @param WC_Order $order Customer-owned booking order.
	 * @return string
	 */
	private static function render_customer_lifecycle_card( $order ) {
		if ( ! self::is_customer_booking( $order ) || ! class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			return '';
		}

		$status = MTAL_Booking_Lifecycle::get_status( $order );
		$labels = MTAL_Booking_Lifecycle::get_status_labels();
		$review_enabled = MTAL_Booking_Lifecycle::is_review_enabled( $order );
		$steps = array(
			'awaiting_checkin' => 'در انتظار ورود',
			'in_stay'          => 'در حال اقامت',
			'checked_out'      => 'پایان اقامت',
		);
		if ( $review_enabled ) {
			$steps['review_ready'] = 'آماده ثبت نقد';
			$steps['review_expired'] = 'پایان مهلت ثبت نقد';
		}

		$current_index = array_search( $status, array_keys( $steps ), true );
		$cancelled = MTAL_Booking_Lifecycle::STATUS_CANCELLED === $status;
		$current_label = $status && isset( $labels[ $status ] ) ? $labels[ $status ] : 'هنوز آغاز نشده';
		$html = '<section class="mtal-customer-booking-lifecycle" aria-label="چرخه اقامت">';
		$html .= '<div class="mtal-customer-booking-lifecycle__heading"><strong>چرخه اقامت</strong><span>' . esc_html( $current_label ) . '</span></div>';
		$html .= '<ol class="mtal-customer-booking-lifecycle__steps">';
		foreach ( $steps as $key => $label ) {
			$index = array_search( $key, array_keys( $steps ), true );
			$classes = '' === $status ? 'is-pending' : ( false !== $current_index && $index <= $current_index ? 'is-done' : 'is-pending' );
			if ( $cancelled ) {
				$classes = 'is-stopped';
			}
			if ( $key === $status ) {
				$classes .= ' is-current';
			}
			$html .= '<li class="' . esc_attr( $classes ) . '"><span class="mtal-customer-booking-lifecycle__dot"></span><span>' . esc_html( $label ) . '</span></li>';
		}
		$html .= '</ol>';
		if ( $cancelled ) {
			$html .= '<p class="mtal-customer-booking-lifecycle__notice">این رزرو لغو یا نامعتبر شده و چرخه اقامت ادامه پیدا نمی‌کند.</p>';
		}
		$html .= '</section>';
		return $html;
	}

	private static function get_current_booking_total( $order ) {
		$total = $order instanceof WC_Order ? $order->get_meta( '_mtal_booking_total' ) : null;
		return is_numeric( $total ) && (float) $total >= 0 ? (float) $total : ( $order instanceof WC_Order ? (float) $order->get_total() : 0 );
	}

	/**
	 * Show a pending reservation-edit payment only to the owner of the
	 * original booking, after verifying the linked delta order.
	 */
	private static function render_edit_payment_notice( $booking_order ) {
		if ( ! self::is_customer_booking( $booking_order ) ) {
			return;
		}
		$delta_order_id = absint( $booking_order->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) );
		if ( ! $delta_order_id ) {
			return;
		}
		$delta_order = wc_get_order( $delta_order_id );
		if ( ! $delta_order || absint( $delta_order->get_customer_id() ) !== get_current_user_id() || absint( $delta_order->get_meta( '_mtal_booking_edit_delta_for' ) ) !== $booking_order->get_id() ) {
			return;
		}

		$status = $delta_order->get_status();
		$expires = absint( $delta_order->get_meta( '_mtal_booking_edit_delta_expires_at' ) );
		echo '<section class="woocommerce-info mtal-booking-edit-payment-notice" aria-live="polite">';
		echo '<strong>وضعیت تغییر رزرو</strong>';
		if ( 'yes' === $delta_order->get_meta( '_mtal_booking_edit_delta_committed' ) ) {
			echo '<p>پرداخت دریافت شد و تغییرات رزرو با موفقیت تأیید و نهایی شده است.</p>';
		} elseif ( 'yes' === $delta_order->get_meta( '_mtal_booking_edit_delta_late_payment' ) ) {
			echo '<p>پرداخت پس از پایان مهلت دریافت شده و برای بررسی مدیر علامت‌گذاری شده است. تا زمان بررسی، رزرو قبلی تغییر نکرده است.</p>';
		} elseif ( 'yes' === $delta_order->get_meta( '_mtal_booking_edit_delta_cancelled' ) ) {
			echo '<p>درخواست تغییر رزرو لغو شده است و لینک پرداخت آن دیگر معتبر نیست.</p>';
		} elseif ( 'yes' === $delta_order->get_meta( '_mtal_booking_edit_delta_failed' ) ) {
			echo '<p>پرداخت مابه‌التفاوت ناموفق شد؛ تاریخ‌های موقت آزاد شده و رزرو قبلی شما بدون تغییر حفظ شده است.</p>';
		} elseif ( $delta_order->is_paid() || in_array( $status, array( 'processing', 'completed' ), true ) ) {
			echo '<p>پرداخت مابه‌التفاوت دریافت شده و تغییرات رزرو در حال نهایی‌سازی است.</p>';
		} elseif ( ! in_array( $status, array( 'mtal-delta-pay', 'pending' ), true ) || ! $expires || $expires <= time() || 'yes' === $delta_order->get_meta( '_mtal_booking_edit_delta_expired' ) ) {
			echo '<p>مهلت پرداخت مابه‌التفاوت به پایان رسیده است. رزرو قبلی شما بدون تغییر حفظ شده است.</p>';
		} else {
			echo '<p>برای نهایی‌شدن تغییرات رزرو، مابه‌التفاوت را تا پایان مهلت پرداخت کنید.</p>';
			echo '<p><strong>مبلغ قابل پرداخت: </strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $delta_order->get_total(), array( 'currency' => $delta_order->get_currency() ) ) ) . '</p>';
			echo '<p><strong>زمان باقی‌مانده: </strong>' . esc_html( human_time_diff( time(), $expires ) ) . '</p>';
			echo '<p><a class="woocommerce-button button" href="' . esc_url( $delta_order->get_checkout_payment_url() ) . '">پرداخت مابه‌التفاوت</a></p>';
		}
		echo '</section>';
	}

	/**
	 * Render the verified guest-review form only for the owner of an eligible stay.
	 * All eligibility checks are repeated by the submission handler.
	 */
		private static function render_edit_credit_notice( $order ) {
		if ( ! self::is_customer_booking( $order ) ) {
			return;
		}
		$entries = $order->get_meta( '_mtal_booking_edit_credit_entries', true );
		if ( ! is_array( $entries ) ) {
			return;
		}
		$total = 0;
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && empty( $entry['deleted_at'] ) ) {
				$amount = isset( $entry['amount'] ) ? (float) $entry['amount'] : 0;
				$applied = isset( $entry['applied_amount'] ) ? max( 0, (float) $entry['applied_amount'] ) : 0;
				$total += max( 0, $amount - $applied );
			}
		}
		if ( $total <= 0 ) {
			return;
		}
		echo '<div class="woocommerce-info mtal-booking-edit-credit-notice">';
		echo '<strong>اعتبار ناشی از تغییر رزرو: </strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $total, array( 'currency' => $order->get_currency() ) ) );
		echo '<p>این مبلغ به‌عنوان اعتبار داخلی ثبت شده و هنوز بازپرداخت واقعی یا انتقال وجه انجام نشده است. برای پیگیری با پشتیبانی مجموعه تماس بگیرید.</p>';
		echo '</div>';
	}


	private static function get_effective_pricing_snapshot( $order ) {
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

	private static function render_booking_details( $order ) {
		if ( ! self::is_customer_booking( $order ) ) {
			echo '<div class="woocommerce-error" role="alert">رزرو موردنظر پیدا نشد یا اجازه مشاهده آن را ندارید.</div>';
			return;
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$suite = self::get_suite_display( $suite_id );
		$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
		$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
		$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
		$created = $order->get_date_created();

		echo '<div class="mtal-customer-booking-details">';
		echo '<p class="mtal-customer-booking-details__back"><a class="mtal-customer-booking-details__back-link" href="' . esc_url( wc_get_endpoint_url( self::ENDPOINT, '', wc_get_page_permalink( 'myaccount' ) ) ) . '">بازگشت به فهرست رزروها</a></p>';

		$suite_url = ! empty( $suite['permalink'] ) ? $suite['permalink'] : '';

		echo '<div class="mtal-customer-booking-details__intro">';
		if ( ! empty( $suite['imageUrl'] ) ) {
			$image_html = '<img src="' . esc_url( $suite['imageUrl'] ) . '" alt="' . esc_attr( $suite['title'] ) . '" />';
			if ( $suite_url ) {
				$image_html = '<a href="' . esc_url( $suite_url ) . '" aria-label="' . esc_attr( 'مشاهده صفحه ' . $suite['title'] ) . '">' . $image_html . '</a>';
			}
			echo '<div class="mtal-customer-booking-details__image">' . $image_html . '</div>';
		}
		echo '<div class="mtal-customer-booking-details__intro-content">';
		echo '<h3>جزئیات رزرو شماره ' . esc_html( $order->get_order_number() ) . '</h3>';
		if ( $suite_url ) {
			echo '<h4><a href="' . esc_url( $suite_url ) . '">' . esc_html( $suite['title'] ) . '</a></h4>';
			echo '<p><a class="woocommerce-button button" href="' . esc_url( $suite_url ) . '">مشاهده صفحه سوئیت</a></p>';
		} else {
			echo '<h4>' . esc_html( $suite['title'] ) . '</h4>';
		}
		echo '</div>';
		echo '</div>';
		if ( ! empty( $suite['description'] ) ) {
			echo '<div class="mtal-customer-booking-details__description">' . wp_kses_post( $suite['description'] ) . '</div>';
		}

		echo '<table class="woocommerce-table shop_table"><tbody>';
		self::render_row( 'شماره رزرو', esc_html( $order->get_order_number() ) );
		self::render_row( 'وضعیت', self::render_status( $order ) );
		self::render_row( 'تاریخ ورود', $check_in ? esc_html( self::format_booking_date_with_weekday( $check_in ) ) : '—' );
		self::render_row( 'تاریخ خروج', $check_out ? esc_html( self::format_booking_date_with_weekday( $check_out ) ) : '—' );
		self::render_row( 'تعداد مسافران', $guests ? esc_html( MTAL_Persian_Calendar::format_number_persian( $guests ) . ' نفر' ) : '—' );
		$pricing_snapshot = self::get_effective_pricing_snapshot( $order );
		$manual_discount_per_night = isset( $pricing_snapshot['manual_discount_per_night_requested'] )
			? max( 0, (float) $pricing_snapshot['manual_discount_per_night_requested'] )
			: max( 0, (float) $order->get_meta( '_mtal_booking_manual_discount_per_night' ) );
		$manual_discount_total = isset( $pricing_snapshot['totals']['manual_discount'] ) ? max( 0, (float) $pricing_snapshot['totals']['manual_discount'] ) : 0;
		if ( $manual_discount_per_night > 0 ) {
			self::render_row( 'تخفیف دستی هر شب', MTAL_Persian_Calendar::format_price_persian( $manual_discount_per_night, array( 'currency' => $order->get_currency() ) ) );
		}
		if ( $manual_discount_total > 0 ) {
			self::render_row( 'مجموع تخفیف دستی', MTAL_Persian_Calendar::format_price_persian( $manual_discount_total, array( 'currency' => $order->get_currency() ) ) );
		}
		self::render_row( 'مبلغ نهایی رزرو پس از تخفیف', MTAL_Persian_Calendar::format_price_persian( self::get_current_booking_total( $order ), array( 'currency' => $order->get_currency() ) ) );
		self::render_row( 'تاریخ ثبت درخواست', $created ? esc_html( class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::format_jalali_datetime( ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( wp_timezone() ) ) : wc_format_datetime( $created ) ) : '—' );
		if ( $order->get_customer_note() ) {
			self::render_row( 'یادداشت ثبت‌شده', esc_html( $order->get_customer_note() ) );
		}
		echo '</tbody></table>';
		self::render_edit_payment_notice( $order );
		self::render_edit_credit_notice( $order );

		echo '<h4>اطلاعات سوئیت</h4>';
		echo '<table class="woocommerce-table shop_table"><tbody>';
		if ( $suite['baseCapacity'] ) {
			self::render_row( 'ظرفیت پایه', esc_html( MTAL_Persian_Calendar::format_number_persian( $suite['baseCapacity'] ) . ' نفر' ) );
		}
		if ( $suite['maxCapacity'] ) {
			self::render_row( 'حداکثر ظرفیت', esc_html( MTAL_Persian_Calendar::format_number_persian( $suite['maxCapacity'] ) . ' نفر' ) );
		}
		if ( $suite['regularPrice'] ) {
			self::render_row( 'قیمت عادی هر شب', MTAL_Persian_Calendar::format_price_persian( $suite['regularPrice'] ) );
		}
		if ( $suite['weekendPrice'] ) {
			self::render_row( 'قیمت آخر هفته هر شب', MTAL_Persian_Calendar::format_price_persian( $suite['weekendPrice'] ) );
		}
		if ( $suite['extraGuestPrice'] ) {
			self::render_row( 'هزینه هر نفر اضافه در هر شب', MTAL_Persian_Calendar::format_price_persian( $suite['extraGuestPrice'] ) );
		}
		echo '</tbody></table>';
		echo '<div class="woocommerce-info mtal-suite-review-notice"><a href="' . esc_url( wc_get_account_endpoint_url( 'mtal-customer-reviews' ) ) . '">برای ثبت یا ویرایش نقد و بررسی اقامت‌ها به بخش «نظرات من» بروید.</a></div>';
		echo '</div>';
	}

	private static function render_linked_stay_card( $stay, $type ) {
		if ( ! is_object( $stay ) ) {
			return;
		}
		$suite_id = absint( $stay->suite_id );
		$suite = self::get_suite_display( $suite_id );
		$title = ! empty( $suite['title'] ) ? $suite['title'] : get_the_title( $suite_id );
		$title = $title ? $title : 'سوئیت';
		$image_url = ! empty( $suite['imageUrl'] ) ? $suite['imageUrl'] : '';
		$check_in = (string) $stay->check_in;
		$check_out = (string) $stay->check_out;
		$guests = absint( $stay->guests );
		$is_history = 'history' === $type;
		$source_labels = array(
			'jabameh' => 'جاباما',
			'jajiga' => 'جاجیگا',
			'otaghak' => 'اتاقک',
			'shab' => 'شب',
			'in_person' => 'حضوری',
			'telephone' => 'تلفنی',
			'website' => 'وب‌سایت',
			'other_company' => 'شرکت دیگر',
		);
		$source_label = $is_history && isset( $source_labels[ $stay->source ] ) ? $source_labels[ $stay->source ] : '';
		$status_labels = array( 'confirmed' => 'تأییدشده', 'cancelled' => 'لغوشده' );
		$status_label = ! $is_history && isset( $status_labels[ $stay->status ] ) ? $status_labels[ $stay->status ] : ( $is_history ? 'سابقه تاریخی' : 'رزرو دستی' );
		$amount = $is_history ? absint( $stay->historical_total ) : absint( $stay->agreed_total );
		$amount_label = $is_history ? 'مبلغ ثبت‌شده تاریخی' : 'مبلغ توافق‌شده';
		$financial_labels = array( 'unpaid' => 'پرداخت‌نشده', 'partial' => 'پرداخت بخشی', 'paid' => 'تسویه‌شده', 'refunded' => 'مستردشده' );

		echo '<article class="mtal-customer-booking-card mtal-customer-booking-card--' . esc_attr( $type ) . '">';
		echo '<div class="mtal-customer-booking-card__top">';
		if ( $image_url ) {
			echo '<img class="mtal-customer-booking-card__image" src="' . esc_url( $image_url ) . '" alt="' . esc_attr( $title ) . '" loading="lazy" />';
		}
		echo '<div><h4 class="mtal-customer-booking-card__title">' . esc_html( $title ) . '</h4>';
		echo '<span class="mtal-customer-booking-card__number">' . ( $is_history ? 'شناسه سابقه: #' : 'شماره رزرو دستی: #' ) . esc_html( absint( $stay->id ) ) . '</span>';
		echo '<span class="mtal-customer-booking-card__status">' . esc_html( $status_label ) . '</span></div></div>';
		echo '<div class="mtal-customer-booking-card__body">';
		echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">تاریخ ورود</span><span class="mtal-customer-booking-card__value">' . esc_html( self::format_booking_date_with_weekday( $check_in ) ) . '</span></div>';
		echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">تاریخ خروج</span><span class="mtal-customer-booking-card__value">' . esc_html( self::format_booking_date_with_weekday( $check_out ) ) . '</span></div>';
		echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">تعداد مسافران</span><span class="mtal-customer-booking-card__value">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $guests ) ) . ' نفر</span></div>';
		echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">' . esc_html( $amount_label ) . '</span><span class="mtal-customer-booking-card__value">' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $amount ) ) . '</span></div>';
		if ( ! $is_history ) {
			$financial_status = sanitize_key( $stay->financial_status );
			$financial_label = isset( $financial_labels[ $financial_status ] ) ? $financial_labels[ $financial_status ] : 'وضعیت مالی ثبت‌شده';
			echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">وضعیت پرداخت</span><span class="mtal-customer-booking-card__value">' . esc_html( $financial_label ) . '</span></div>';
		} elseif ( $source_label ) {
			echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">منبع اقامت</span><span class="mtal-customer-booking-card__value">' . esc_html( $source_label ) . '</span></div>';
		}
		echo '</div><div class="mtal-customer-booking-card__footer"><span class="mtal-customer-booking-card__number">' . ( $is_history ? 'سابقه ثبت‌شده در آرشیو اقامت' : 'ثبت‌شده توسط مدیریت اقامتگاه' ) . '</span></div></article>';
	}

	private static function render_booking_list() {
		$page = isset( $_GET['booking_page'] ) ? max( 1, absint( wp_unslash( $_GET['booking_page'] ) ) ) : 1;
		$results = self::get_customer_orders( $page );
		$total_pages = is_object( $results ) && isset( $results->max_num_pages ) ? max( 1, absint( $results->max_num_pages ) ) : 1;

		if ( $page > $total_pages ) {
			$page = $total_pages;
			$results = self::get_customer_orders( $page );
		}

		$orders = is_object( $results ) && isset( $results->orders ) ? $results->orders : array();
		$linked_stays = class_exists( 'MTAL_Manual_Booking_Repository' )
			? MTAL_Manual_Booking_Repository::get_linked_user_stays( get_current_user_id() )
			: array( 'manual_bookings' => array(), 'historical_records' => array() );
		$manual_bookings = (array) ( $linked_stays['manual_bookings'] ?? array() );
		$historical_records = (array) ( $linked_stays['historical_records'] ?? array() );

		echo '<div class="mtal-customer-bookings">';
		echo '<h3>رزروهای من</h3>';
		if ( empty( $orders ) && empty( $manual_bookings ) && empty( $historical_records ) ) {
			echo '<p>هنوز رزرو یا سابقه اقامتی به حساب تأییدشده شما متصل نشده است.</p></div>';
			return;
		}

		echo '<style>
			.mtal-customer-bookings__grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;margin:18px 0}
			@media(max-width:1023px){.mtal-customer-bookings__grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
			@media(max-width:767px){.mtal-customer-bookings__grid{grid-template-columns:repeat(1,minmax(0,1fr))}}
			.mtal-customer-booking-card{display:flex;flex-direction:column;min-width:0;overflow:hidden;border:1px solid #e5e7eb;border-radius:12px;background:#fff;box-shadow:0 2px 8px rgba(0,0,0,.045)}
			.mtal-customer-booking-card__top{display:flex;align-items:center;gap:14px;padding:16px;border-bottom:1px solid #f0f0f0}
			.mtal-customer-booking-card__image{width:104px;height:88px;flex:0 0 104px;object-fit:contain;border-radius:8px;background:#f4f4f4}
			.mtal-customer-booking-card__title{margin:0 0 7px;font-size:16px;font-weight:700}
			.mtal-customer-booking-card__number{font-size:13px;color:#777}
			.mtal-customer-booking-card__status{display:inline-block;margin-top:8px;padding:4px 9px;border-radius:20px;background:#f1f5f9;color:#334155;font-size:12px}
			.mtal-customer-booking-card__body{display:grid;grid-template-columns:1fr 1fr;gap:13px;padding:16px}
			.mtal-customer-booking-card__item{min-width:0}
			.mtal-customer-booking-card__label{display:block;margin-bottom:4px;color:#777;font-size:12px}
			.mtal-customer-booking-card__value{display:block;font-size:14px;font-weight:600;overflow-wrap:anywhere}
			.mtal-customer-booking-card__footer{padding:0 16px 16px}
			.mtal-customer-booking-lifecycle{margin:0 16px 16px;padding:12px;border:1px solid #e5e7eb;border-radius:10px;background:#fafbf8}
			.mtal-customer-booking-lifecycle__heading{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;margin-bottom:10px;font-size:13px}
			.mtal-customer-booking-lifecycle__heading span{font-weight:600;color:#637426}
			.mtal-customer-booking-lifecycle__steps{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px 12px;margin:0;padding:0;list-style:none}
			.mtal-customer-booking-lifecycle__steps li{display:flex;align-items:center;gap:7px;min-width:0;color:#888;font-size:12px}
			.mtal-customer-booking-lifecycle__dot{width:8px;height:8px;flex:0 0 8px;border:1px solid #cbd5e1;border-radius:50%;background:#fff}
			.mtal-customer-booking-lifecycle__steps li.is-done{color:#637426}
			.mtal-customer-booking-lifecycle__steps li.is-done .mtal-customer-booking-lifecycle__dot{border-color:#637426;background:#637426}
			.mtal-customer-booking-lifecycle__steps li.is-current{font-weight:700}
			.mtal-customer-booking-lifecycle__steps li.is-current .mtal-customer-booking-lifecycle__dot{box-shadow:0 0 0 3px #d2ddbf}
			.mtal-customer-booking-lifecycle__steps li.is-stopped{color:#9a6b6b}
			.mtal-customer-booking-lifecycle__steps li.is-stopped .mtal-customer-booking-lifecycle__dot{border-color:#c88;background:#c88}
			.mtal-customer-booking-lifecycle__notice{margin:10px 0 0;color:#8a5555;font-size:12px}
			.mtal-customer-booking-card__footer .button{display:block;text-align:center;width:100%;box-sizing:border-box}
			@media(max-width:480px){.mtal-customer-booking-card__top{gap:10px;padding:12px}.mtal-customer-booking-card__image{width:82px;height:76px;flex-basis:82px}.mtal-customer-booking-card__body{padding:12px;gap:11px}.mtal-customer-booking-card__footer{padding:0 12px 12px}}
		</style>';
		echo '<div class="mtal-customer-bookings__grid">';

		foreach ( $orders as $order ) {
			if ( ! self::is_customer_booking( $order ) ) {
				continue;
			}

			$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
			$suite = self::get_suite_display( $suite_id );
			$detail_url = wc_get_endpoint_url( self::ENDPOINT, $order->get_id(), wc_get_page_permalink( 'myaccount' ) );
			$image_url = ! empty( $suite['imageUrl'] ) ? $suite['imageUrl'] : '';
			$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
			$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
			$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );

			echo '<article class="mtal-customer-booking-card">';
			echo '<div class="mtal-customer-booking-card__top">';
			if ( $image_url ) {
				echo '<img class="mtal-customer-booking-card__image" src="' . esc_url( $image_url ) . '" alt="' . esc_attr( $suite['title'] ) . '" loading="lazy" />';
			}
			echo '<div><h4 class="mtal-customer-booking-card__title">' . esc_html( $suite['title'] ) . '</h4>';
			echo '<span class="mtal-customer-booking-card__number">شماره رزرو: #' . esc_html( $order->get_order_number() ) . '</span>';
			echo '<span class="mtal-customer-booking-card__status">' . self::render_status( $order ) . '</span></div>';
			echo '</div>';

			echo '<div class="mtal-customer-booking-card__body">';
			echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">تاریخ ورود</span><span class="mtal-customer-booking-card__value">' . ( $check_in ? esc_html( self::format_booking_date_with_weekday( $check_in ) ) : '—' ) . '</span></div>';
			echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">تاریخ خروج</span><span class="mtal-customer-booking-card__value">' . ( $check_out ? esc_html( self::format_booking_date_with_weekday( $check_out ) ) : '—' ) . '</span></div>';
			echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">تعداد مسافران</span><span class="mtal-customer-booking-card__value">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $guests ) ) . ' نفر</span></div>';
			echo '<div class="mtal-customer-booking-card__item"><span class="mtal-customer-booking-card__label">مبلغ کل</span><span class="mtal-customer-booking-card__value">' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( self::get_current_booking_total( $order ), array( 'currency' => $order->get_currency() ) ) ) . '</span></div>';
			echo '</div>';
			echo self::render_customer_lifecycle_card( $order );

			echo '<div class="mtal-customer-booking-card__footer"><a class="woocommerce-button button" href="' . esc_url( $detail_url ) . '">مشاهده جزئیات رزرو</a></div>';
			self::render_edit_payment_notice( $order );
			echo '</article>';
		}

		echo '</div>';

		if ( ! empty( $manual_bookings ) ) {
			echo '<h4 class="mtal-customer-bookings__section-title">رزروهای ثبت‌شده توسط مدیریت</h4>';
			echo '<div class="mtal-customer-bookings__grid">';
			foreach ( $manual_bookings as $manual_booking ) {
				self::render_linked_stay_card( $manual_booking, 'manual' );
			}
			echo '</div>';
		}
		if ( ! empty( $historical_records ) ) {
			echo '<h4 class="mtal-customer-bookings__section-title">سوابق تاریخی اقامت</h4>';
			echo '<div class="mtal-customer-bookings__grid">';
			foreach ( $historical_records as $historical_record ) {
				self::render_linked_stay_card( $historical_record, 'history' );
			}
			echo '</div>';
		}

		if ( $total_pages > 1 ) {
			$base_url = wc_get_endpoint_url( self::ENDPOINT, '', wc_get_page_permalink( 'myaccount' ) );
			$visible_pages = array();

			if ( $total_pages <= 5 ) {
				$visible_pages = range( 1, $total_pages );
			} else {
				$visible_pages = array( 1 );
				for ( $i = max( 2, $page - 1 ); $i <= min( $total_pages - 1, $page + 1 ); $i++ ) {
					$visible_pages[] = $i;
				}
				$visible_pages[] = $total_pages;
			}

			echo '<nav class="woocommerce-pagination mtal-customer-bookings__pagination" aria-label="صفحه‌بندی رزروها">';

			if ( 1 < $page ) {
				$first_url = add_query_arg( 'booking_page', 1, $base_url );
				$previous_url = add_query_arg( 'booking_page', $page - 1, $base_url );
				echo '<a class="mtal-pagination__control" href="' . esc_url( $first_url ) . '" aria-label="رفتن به صفحه ابتدا">ابتدا</a>';
				echo '<a class="mtal-pagination__control" href="' . esc_url( $previous_url ) . '" aria-label="رفتن به صفحه قبلی">قبلی</a>';
			} else {
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">ابتدا</span>';
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">قبلی</span>';
			}

			$previous_page = 0;
			foreach ( $visible_pages as $visible_page ) {
				if ( $previous_page && $visible_page - $previous_page > 1 ) {
					echo '<span class="mtal-pagination__ellipsis" aria-hidden="true">…</span>';
				}

				if ( $visible_page === $page ) {
					echo '<span class="mtal-pagination__number is-current" aria-current="page">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $visible_page ) ) . '</span>';
				} else {
					$page_url = add_query_arg( 'booking_page', $visible_page, $base_url );
					echo '<a class="mtal-pagination__number" href="' . esc_url( $page_url ) . '" aria-label="رفتن به صفحه ' . esc_attr( MTAL_Persian_Calendar::format_number_persian( $visible_page ) ) . '">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $visible_page ) ) . '</a>';
				}

				$previous_page = $visible_page;
			}

			if ( $page < $total_pages ) {
				$next_url = add_query_arg( 'booking_page', $page + 1, $base_url );
				$last_url = add_query_arg( 'booking_page', $total_pages, $base_url );
				echo '<a class="mtal-pagination__control" href="' . esc_url( $next_url ) . '" aria-label="رفتن به صفحه بعدی">بعدی</a>';
				echo '<a class="mtal-pagination__control" href="' . esc_url( $last_url ) . '" aria-label="رفتن به صفحه انتها">انتها</a>';
			} else {
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">بعدی</span>';
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">انتها</span>';
			}

			echo '</nav>';
		}
		echo '</div>';
	}
	public static function render_endpoint() {
		if ( ! is_user_logged_in() ) {
			echo '<div class="woocommerce-info">برای مشاهده رزروها ابتدا وارد حساب کاربری شوید.</div>';
			return;
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			echo '<div class="woocommerce-info">برای مشاهده رزروها، ووکامرس باید فعال باشد.</div>';
			return;
		}

		if ( isset( $_GET['mtal_review_submitted'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_review_submitted'] ) ) ) {
			echo '<div class="woocommerce-message" role="alert">نظر شما برای بررسی ارسال شد.</div>';
		}

		$requested_order_id = absint( get_query_var( self::ENDPOINT, 0 ) );
		if ( $requested_order_id ) {
			$order = wc_get_order( $requested_order_id );
			self::render_booking_details( $order );
			return;
		}

		self::render_booking_list();
	}
}

MTAL_Customer_Account_Bookings::init();
