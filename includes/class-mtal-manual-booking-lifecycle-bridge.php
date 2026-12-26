<?php
/**
 * WooCommerce payment and lifecycle adapter for independent MTAL manual bookings.
 *
 * The manual-booking table remains the source of truth. A linked WooCommerce
 * order is created only when a payment link is requested or a manager gives
 * final approval, allowing both paths to reuse the existing lifecycle engine.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Manual_Booking_Lifecycle_Bridge {

	const META_MANUAL_BOOKING_ID = '_mtal_manual_booking_id';
	const META_BRIDGE = '_mtal_manual_booking_bridge';

	public static function init() {
		add_action( 'admin_post_mtal_manual_booking_payment_link', array( __CLASS__, 'handle_payment_link' ) );
		add_action( 'admin_post_mtal_manual_booking_final_approval', array( __CLASS__, 'handle_final_approval' ) );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'sync_paid_manual_order' ), 30, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'sync_paid_manual_order' ), 30, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'sync_paid_manual_order' ), 30, 1 );
		add_filter( 'woocommerce_my_account_my_orders_query', array( __CLASS__, 'exclude_bridge_orders_from_customer_orders' ) );
	}

	/**
	 * Keep the internal payment adapter out of ordinary WooCommerce order lists.
	 *
	 * @param array $args WooCommerce customer-order query arguments.
	 * @return array
	 */
	public static function exclude_bridge_orders_from_customer_orders( $args ) {
		$args = is_array( $args ) ? $args : array();
		$meta_query = array();
		if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
			$meta_query[] = $args['meta_query'];
		}
		$meta_query[] = array(
			'key'     => self::META_MANUAL_BOOKING_ID,
			'compare' => 'NOT EXISTS',
		);
		$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $meta_query );
		return $args;
	}

	/**
	 * Create or retrieve the payment/lifecycle order linked to a manual record.
	 *
	 * @param object $booking Manual booking row joined with customer details.
	 * @return WC_Order|WP_Error
	 */
	private static function get_or_create_order( $booking ) {
		global $wpdb;
		if ( ! is_object( $booking ) || empty( $booking->id ) || ! function_exists( 'wc_create_order' ) || ! class_exists( 'WC_Order_Item_Fee' ) ) {
			return new WP_Error( 'mtal_manual_bridge_unavailable', 'اتصال رزرو دستی به ووکامرس در دسترس نیست.' );
		}
		$booking_id = absint( $booking->id );
		if ( ! empty( $booking->wc_order_id ) && function_exists( 'wc_get_order' ) ) {
			$existing = wc_get_order( absint( $booking->wc_order_id ) );
			if ( $existing && absint( $existing->get_meta( self::META_MANUAL_BOOKING_ID ) ) === $booking_id
				&& ! in_array( $existing->get_status(), array( 'cancelled', 'failed', 'refunded' ), true ) ) {
				return $existing;
			}
			$wpdb->update( MTAL_Manual_Booking_Repository::table_name(), array( 'wc_order_id' => 0 ), array( 'id' => $booking_id ), array( '%d' ), array( '%d' ) );
		}

		$lock_key = 'mtal_manual_booking_bridge_lock_' . $booking_id;
		if ( ! add_option( $lock_key, time(), '', false ) ) {
			return new WP_Error( 'mtal_manual_bridge_busy', 'این رزرو هم‌زمان در حال اتصال به پرداخت است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}
		try {
			$booking = MTAL_Manual_Booking_Repository::get_booking_for_manager( $booking_id );
			if ( ! $booking || 'confirmed' !== $booking->status ) {
				return new WP_Error( 'mtal_manual_bridge_booking_invalid', 'رزرو دستی معتبر یا فعال نیست.' );
			}
			if ( ! empty( $booking->wc_order_id ) ) {
				$existing = wc_get_order( absint( $booking->wc_order_id ) );
				if ( $existing && absint( $existing->get_meta( self::META_MANUAL_BOOKING_ID ) ) === $booking_id
					&& ! in_array( $existing->get_status(), array( 'cancelled', 'failed', 'refunded' ), true ) ) {
					return $existing;
				}
				$wpdb->update( MTAL_Manual_Booking_Repository::table_name(), array( 'wc_order_id' => 0 ), array( 'id' => $booking_id ), array( '%d' ), array( '%d' ) );
			}

			$customer_user_id = absint( $booking->wp_user_id );
			try {
				$order = wc_create_order( array( 'customer_id' => $customer_user_id ) );
			} catch ( Exception $exception ) {
				return new WP_Error( 'mtal_manual_bridge_order_failed', 'ساخت سفارش پرداخت برای رزرو دستی انجام نشد.' );
			}
			if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
				return new WP_Error( 'mtal_manual_bridge_order_failed', 'ووکامرس نتوانست سفارش پرداخت رزرو دستی را ایجاد کند.' );
			}

			$suite_name = get_the_title( absint( $booking->suite_id ) );
			$item = new WC_Order_Item_Fee();
			$item->set_name( 'رزرو دستی - ' . ( $suite_name ? $suite_name : 'سوئیت #' . absint( $booking->suite_id ) ) );
			$item->set_amount( (float) $booking->agreed_total );
			$item->set_total( (float) $booking->agreed_total );
			$item->set_tax_status( 'none' );
			$order->add_item( $item );
			$order->set_currency( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'IRT' );
			$order->set_billing_first_name( sanitize_text_field( $booking->first_name ?? '' ) );
			$order->set_billing_last_name( sanitize_text_field( $booking->last_name ?? '' ) );
			$order->set_billing_phone( sanitize_text_field( $booking->phone ?? '' ) );
			$customer_user = $customer_user_id ? get_userdata( $customer_user_id ) : false;
			if ( $customer_user && is_email( $customer_user->user_email ) ) {
				$order->set_billing_email( sanitize_email( $customer_user->user_email ) );
			}
			if ( method_exists( $order, 'set_created_via' ) ) {
				$order->set_created_via( 'mtal-manual-booking' );
			}

			$order->update_meta_data( '_mtal_customer_id', absint( $booking->customer_id ) );
			$order->update_meta_data( '_mtal_booking_suite_id', absint( $booking->suite_id ) );
			$order->update_meta_data( '_mtal_booking_check_in', (string) $booking->check_in );
			$order->update_meta_data( '_mtal_booking_check_out', (string) $booking->check_out );
			$order->update_meta_data( '_mtal_booking_guests', absint( $booking->guests ) );
			$order->update_meta_data( '_mtal_booking_total', absint( $booking->agreed_total ) );
			$order->update_meta_data( self::META_MANUAL_BOOKING_ID, $booking_id );
			$order->update_meta_data( self::META_BRIDGE, 'yes' );
			$order->calculate_totals( false );
			$order->save();
			$order->update_status( 'pending', 'سفارش واسط پرداخت برای رزرو دستی ' . $booking_id . ' ایجاد شد؛ چرخه اقامت هنوز آغاز نشده است.' );

			$updated = $wpdb->update(
				MTAL_Manual_Booking_Repository::table_name(),
				array( 'wc_order_id' => absint( $order->get_id() ), 'updated_at' => current_time( 'mysql', true ) ),
				array( 'id' => $booking_id, 'wc_order_id' => 0 ),
				array( '%d', '%s' ),
				array( '%d', '%d' )
			);
			if ( false === $updated ) {
				$order->update_status( 'cancelled', 'اتصال سفارش به رکورد رزرو دستی ذخیره نشد.' );
				return new WP_Error( 'mtal_manual_bridge_link_failed', 'اتصال سفارش پرداخت به رکورد رزرو دستی ذخیره نشد.' );
			}
			if ( 0 === $updated ) {
				$latest = MTAL_Manual_Booking_Repository::get_booking_for_manager( $booking_id );
				if ( $latest && ! empty( $latest->wc_order_id ) && absint( $latest->wc_order_id ) !== $order->get_id() ) {
					$order->update_status( 'cancelled', 'سفارش تکراری اتصال رزرو دستی شناسایی و بسته شد.' );
					$existing = wc_get_order( absint( $latest->wc_order_id ) );
					return $existing ? $existing : new WP_Error( 'mtal_manual_bridge_link_conflict', 'رزرو به سفارش دیگری متصل شده است؛ سفارش واسط قبلی پیدا نشد.' );
				}
			}
			return $order;
		} finally {
			delete_option( $lock_key );
		}
	}

	/**
	 * Render manager-only payment and final-approval controls for one manual row.
	 *
	 * @param object $booking Manual booking record.
	 * @param string $return_url Local return URL.
	 * @return string
	 */
	public static function render_controls( $booking, $return_url = '' ) {
		if ( ! is_object( $booking ) || empty( $booking->id ) || 'confirmed' !== (string) $booking->status ) {
			return '';
		}
		$booking_id = absint( $booking->id );
		$order = ! empty( $booking->wc_order_id ) && function_exists( 'wc_get_order' ) ? wc_get_order( absint( $booking->wc_order_id ) ) : false;
		$lifecycle_status = $order && class_exists( 'MTAL_Booking_Lifecycle' ) ? MTAL_Booking_Lifecycle::get_status( $order ) : '';
		$return_url = $return_url ? $return_url : ( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=mtal-section-bookings' ) );
		$net_paid = 0;
		global $wpdb;
		$net_paid = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN entry_type = 'payment' THEN amount ELSE -amount END),0) FROM " . MTAL_Manual_Booking_Repository::payments_table_name() . " WHERE booking_id = %d",
			$booking_id
		) );
		$remaining = max( 0, absint( $booking->total_amount ?? $booking->agreed_total ?? 0 ) - $net_paid );
		$html = '<div class="mtal-manual-booking-lifecycle-actions">';
		if ( $order && $order->is_paid() ) {
			$html .= '<p class="description">پرداخت آنلاین دریافت شده است.</p>';
		} elseif ( $order && 'completed' === $order->get_status() ) {
			$html .= '<p class="description">تأیید نهایی مدیر ثبت شده است.</p>';
		} elseif ( $order && ! in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			$html .= '<p><a class="button button-small" href="' . esc_url( $order->get_checkout_payment_url() ) . '" target="_blank" rel="noopener">باز کردن لینک پرداخت</a></p>';
		} else {
			$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-manual-booking-lifecycle-actions__form">';
			$html .= '<input type="hidden" name="action" value="mtal_manual_booking_payment_link"><input type="hidden" name="booking_id" value="' . esc_attr( $booking_id ) . '"><input type="hidden" name="return_url" value="' . esc_url( $return_url ) . '">';
			$html .= wp_nonce_field( 'mtal_manual_booking_payment_link_' . $booking_id, '_wpnonce', true, false );
			$html .= '<button type="submit" class="button button-small">ایجاد لینک پرداخت</button></form>';
		}

		if ( ! $lifecycle_status && ( ! $order || ! $order->is_paid() ) && ( ! $order || 'completed' !== $order->get_status() ) ) {
			$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-manual-booking-lifecycle-actions__form">';
			$html .= '<input type="hidden" name="action" value="mtal_manual_booking_final_approval"><input type="hidden" name="booking_id" value="' . esc_attr( $booking_id ) . '"><input type="hidden" name="return_url" value="' . esc_url( $return_url ) . '">';
			$html .= wp_nonce_field( 'mtal_manual_booking_final_approval_' . $booking_id, '_wpnonce', true, false );
			$html .= '<label>وجه دریافت‌شده (تومان) <input type="number" name="cash_amount" min="0" step="1" value="' . esc_attr( $remaining ) . '" class="small-text"></label> ';
			$html .= '<label>روش دریافت <select name="cash_method"><option value="cash">نقدی</option><option value="card_to_card">کارت‌به‌کارت</option><option value="bank_transfer">واریز بانکی</option></select></label> ';
			$html .= '<button type="submit" class="button button-primary button-small" onclick="return confirm(\'تأیید نهایی رزرو و آغاز چرخه اقامت ثبت شود؟\')">تأیید نهایی</button></form>';
		} elseif ( $lifecycle_status ) {
			$html .= '<p class="description">چرخه رزرو آغاز شده است.</p>';
		}
		$html .= '</div>';
		return $html;
	}

	public static function handle_payment_link() {
		self::authorize_action( 'mtal_manual_booking_payment_link' );
		$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		check_admin_referer( 'mtal_manual_booking_payment_link_' . $booking_id );
		$booking = MTAL_Manual_Booking_Repository::get_booking_for_manager( $booking_id );
		if ( ! $booking || 'confirmed' !== $booking->status ) {
			self::redirect_back( 'failed', 'رزرو دستی فعال یا قابل پرداخت نیست.' );
		}
		$order = self::get_or_create_order( $booking );
		if ( is_wp_error( $order ) ) {
			self::redirect_back( 'failed', $order->get_error_message() );
		}
		if ( $order->is_paid() || 'completed' === $order->get_status() ) {
			self::redirect_back( 'failed', 'این رزرو قبلاً پرداخت یا تأیید نهایی شده است؛ لینک پرداخت جدید صادر نمی‌شود.' );
		}
		self::redirect_back( 'payment_link_ready' );
	}

	public static function handle_final_approval() {
		self::authorize_action( 'mtal_manual_booking_final_approval' );
		$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		check_admin_referer( 'mtal_manual_booking_final_approval_' . $booking_id );
		$booking = MTAL_Manual_Booking_Repository::get_booking_for_manager( $booking_id );
		if ( ! $booking || 'confirmed' !== $booking->status ) {
			self::redirect_back( 'failed', 'رزرو دستی فعال یا قابل تأیید نهایی نیست.' );
		}
		$order = self::get_or_create_order( $booking );
		if ( is_wp_error( $order ) ) {
			self::redirect_back( 'failed', $order->get_error_message() );
		}
		if ( class_exists( 'MTAL_Booking_Lifecycle' ) && MTAL_Booking_Lifecycle::get_status( $order ) ) {
			self::redirect_back( 'approved' );
		}
		if ( $order->is_paid() ) {
			self::sync_paid_manual_order( $order->get_id() );
			if ( class_exists( 'MTAL_Booking_Lifecycle' ) ) {
				MTAL_Booking_Lifecycle::initialize_paid_booking( $order->get_id() );
			}
			self::redirect_back( 'approved' );
		}
		if ( in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			self::redirect_back( 'failed', 'سفارش پرداخت این رزرو بسته شده است؛ ابتدا رزرو را دوباره فعال کنید.' );
		}

		$cash_amount = isset( $_POST['cash_amount'] ) ? MTAL_Manual_Booking_Repository::normalize_amount( wp_unslash( $_POST['cash_amount'] ) ) : 0;
		$cash_method = isset( $_POST['cash_method'] ) ? sanitize_key( wp_unslash( $_POST['cash_method'] ) ) : 'cash';
		$allowed_methods = array( 'cash', 'card_to_card', 'bank_transfer' );
		if ( ! in_array( $cash_method, $allowed_methods, true ) ) {
			self::redirect_back( 'failed', 'روش دریافت وجه معتبر نیست.' );
		}
		$net_paid = 0;
		global $wpdb;
		$net_paid = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN entry_type = 'payment' THEN amount ELSE -amount END),0) FROM " . MTAL_Manual_Booking_Repository::payments_table_name() . " WHERE booking_id = %d",
			$booking_id
		) );
		$remaining_due = max( 0, absint( $booking->agreed_total ) - $net_paid );
		if ( $cash_amount > $remaining_due ) {
			self::redirect_back( 'failed', 'مبلغ دریافت‌شده از مانده قابل پرداخت این رزرو بیشتر است.' );
		}
		if ( $cash_amount > 0 ) {
			$cash_reference = 'manual-final-approval-' . $booking_id;
			$existing_cash_payment = $wpdb->get_var( $wpdb->prepare(
				'SELECT id FROM ' . MTAL_Manual_Booking_Repository::payments_table_name() . ' WHERE booking_id = %d AND reference = %s LIMIT 1',
				$booking_id,
				$cash_reference
			) );
			if ( ! $existing_cash_payment ) {
				$payment_id = MTAL_Manual_Booking_Repository::record_payment(
					$booking_id,
					$cash_amount,
					$cash_method,
					true,
					array( 'reference' => $cash_reference, 'notes' => 'ثبت هم‌زمان با تأیید نهایی مدیر.' )
				);
				if ( is_wp_error( $payment_id ) ) {
					self::redirect_back( 'failed', $payment_id->get_error_message() );
				}
			}
		}
		$order->update_meta_data( '_mtal_booking_manual_approved_at', time() );
		$order->update_meta_data( '_mtal_booking_manual_approved_by', get_current_user_id() );
		$order->save();
		if ( 'completed' !== $order->get_status() ) {
			$order->update_status( 'completed', 'تأیید نهایی مدیر برای رزرو دستی ثبت شد؛ چرخه اقامت آغاز می‌شود.' );
		}
		if ( class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			MTAL_Booking_Lifecycle::initialize_completed_booking( $order->get_id() );
		}
		self::redirect_back( 'approved' );
	}

	/**
	 * Mirror a successful WooCommerce payment into the independent manual ledger.
	 * The reference is stable and checked before insert, making repeated hooks safe.
	 */
	public static function sync_paid_manual_order( $order_id ) {
		global $wpdb;
		if ( ! function_exists( 'wc_get_order' ) || ! class_exists( 'MTAL_Manual_Booking_Repository' ) ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		$booking_id = $order ? absint( $order->get_meta( self::META_MANUAL_BOOKING_ID ) ) : 0;
		if ( ! $order || 'yes' !== (string) $order->get_meta( self::META_BRIDGE ) || ! $booking_id || ! $order->is_paid() ) {
			return;
		}
		$booking = $wpdb->get_row( $wpdb->prepare(
			'SELECT id, wc_order_id FROM ' . MTAL_Manual_Booking_Repository::table_name() . ' WHERE id = %d LIMIT 1',
			$booking_id
		) );
		if ( ! $booking || absint( $booking->wc_order_id ) !== $order->get_id() ) {
			return;
		}
		$reference = 'wc-order-' . $order->get_id();
		$existing = $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . MTAL_Manual_Booking_Repository::payments_table_name() . ' WHERE booking_id = %d AND method = %s AND reference = %s LIMIT 1',
			$booking_id,
			'online_gateway',
			$reference
		) );
		if ( $existing ) {
			return;
		}
		$amount = MTAL_Manual_Booking_Repository::normalize_amount( $order->get_total() );
		if ( $amount < 1 ) {
			return;
		}
		$date_paid = $order->get_date_paid();
		$paid_at = $date_paid ? gmdate( 'Y-m-d H:i:s', $date_paid->getTimestamp() ) : current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			MTAL_Manual_Booking_Repository::payments_table_name(),
			array(
				'booking_id' => $booking_id,
				'amount' => $amount,
				'method' => 'online_gateway',
				'entry_type' => 'payment',
				'paid_at' => $paid_at,
				'confirmed_by' => 0,
				'reference' => $reference,
				'notes' => 'پرداخت موفق از طریق سفارش ووکامرس #' . $order->get_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		if ( false !== $inserted ) {
			MTAL_Manual_Booking_Repository::refresh_financial_status( $booking_id );
		}
	}

	private static function authorize_action( $action ) {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه انجام این عملیات را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
	}

	private static function redirect_back( $notice, $error = '' ) {
		$fallback = admin_url( 'admin.php?page=mtal-section-bookings' );
		$candidate = isset( $_POST['return_url'] ) && is_scalar( $_POST['return_url'] ) ? esc_url_raw( wp_unslash( $_POST['return_url'] ) ) : '';
		$return_url = $candidate ? wp_validate_redirect( $candidate, $fallback ) : $fallback;
		$host = wp_parse_url( $return_url, PHP_URL_HOST );
		$site_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( ! $host || ! $site_host || strtolower( $host ) !== strtolower( $site_host ) ) {
			$return_url = $fallback;
		}
		$args = array( 'manual_notice' => sanitize_key( $notice ) );
		if ( $error ) {
			$args['error'] = sanitize_text_field( $error );
		}
		wp_safe_redirect( add_query_arg( $args, $return_url ) );
		exit;
	}
}

MTAL_Manual_Booking_Lifecycle_Bridge::init();
