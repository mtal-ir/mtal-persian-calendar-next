<?php
/**
 * Independent operational lifecycle for MTAL accommodation bookings.
 *
 * WooCommerce order statuses remain the financial/payment state. This class
 * stores the guest-stay lifecycle in order metadata and never changes the
 * WooCommerce order status.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Lifecycle {

	const META_STATUS      = '_mtal_booking_lifecycle_status';
	const META_UPDATED_AT  = '_mtal_booking_lifecycle_updated_at';
	const META_HISTORY     = '_mtal_booking_lifecycle_history';

	const STATUS_AWAITING_CHECKIN = 'awaiting_checkin';
	const STATUS_IN_STAY          = 'in_stay';
	const STATUS_CHECKED_OUT      = 'checked_out';
	const STATUS_REVIEW_READY     = 'review_ready';
	const STATUS_REVIEW_EXPIRED   = 'review_expired';
	const STATUS_CANCELLED        = 'cancelled';

	/**
	 * Register lifecycle listeners. These hooks only initialize or invalidate
	 * lifecycle metadata; scheduled stay transitions are added separately.
	 */
	public static function init() {
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'initialize_paid_booking' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'initialize_paid_booking' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'initialize_paid_booking' ), 20, 1 );

		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'mark_booking_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'mark_booking_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'mark_booking_cancelled' ), 20, 1 );
	}

	/**
	 * Human-readable lifecycle labels.
	 *
	 * @return array
	 */
	public static function get_status_labels() {
		return array(
			self::STATUS_AWAITING_CHECKIN => 'در انتظار ورود',
			self::STATUS_IN_STAY          => 'در حال اقامت',
			self::STATUS_CHECKED_OUT      => 'اقامت پایان‌یافته',
			self::STATUS_REVIEW_READY     => 'آماده ثبت نقد و بررسی',
			self::STATUS_REVIEW_EXPIRED   => 'مهلت ثبت نقد و بررسی پایان‌یافته',
			self::STATUS_CANCELLED        => 'لغو یا نامعتبر',
		);
	}

	/**
	 * Get the current operational status for a booking order.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return string Empty when no lifecycle state has been initialized.
	 */
	public static function get_status( $order ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return '';
		}

		$status = (string) $order->get_meta( self::META_STATUS );
		$labels = self::get_status_labels();
		return isset( $labels[ $status ] ) ? $status : '';
	}

	/**
	 * Get the localized label for an order's lifecycle status.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return string
	 */
	public static function get_status_label( $order ) {
		$status = self::get_status( $order );
		$labels = self::get_status_labels();
		return $status && isset( $labels[ $status ] ) ? $labels[ $status ] : 'هنوز آغاز نشده';
	}

	/**
	 * Initialize the independent lifecycle once a valid booking is paid.
	 * Repeated WooCommerce payment/status hooks never reset an existing state.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function initialize_paid_booking( $order_id ) {
		$order = self::get_order( $order_id );
		if ( ! $order || ! self::is_booking_order( $order ) || ! $order->is_paid() ) {
			return;
		}

		if ( $order->get_meta( '_mtal_booking_cancelled_at' )
			|| 'yes' === (string) $order->get_meta( '_mtal_booking_late_payment' )
			|| self::get_status( $order ) ) {
			return;
		}

		$refunded = method_exists( $order, 'get_total_refunded' ) ? (float) $order->get_total_refunded() : 0.0;
		if ( $refunded > 0 ) {
			return;
		}

		self::transition(
			$order,
			self::STATUS_AWAITING_CHECKIN,
			'پرداخت رزرو تأیید شد؛ چرخه عملیاتی اقامت آغاز شد.',
			'payment'
		);
	}

	/**
	 * Mark a booking invalid when its WooCommerce order is cancelled, failed,
	 * or fully refunded. No WooCommerce status is modified here.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function mark_booking_cancelled( $order_id ) {
		$order = self::get_order( $order_id );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return;
		}

		if ( self::STATUS_CANCELLED === self::get_status( $order ) ) {
			return;
		}

		self::transition(
			$order,
			self::STATUS_CANCELLED,
			'وضعیت عملیاتی رزرو به دلیل لغو، ناموفق شدن یا استرداد کامل سفارش بسته شد.',
			'woocommerce'
		);
	}

	/**
	 * Apply a lifecycle transition and append an audit entry.
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $new_status Target lifecycle status.
	 * @param string   $note Optional transition explanation.
	 * @param string   $source Transition source.
	 * @return bool
	 */
	public static function transition( $order, $new_status, $note = '', $source = 'system' ) {
		$order = self::get_order( $order );
		$new_status = sanitize_key( $new_status );
		$labels = self::get_status_labels();

		if ( ! $order || ! self::is_booking_order( $order ) || ! isset( $labels[ $new_status ] ) ) {
			return false;
		}

		$old_status = self::get_status( $order );
		if ( $old_status === $new_status ) {
			return true;
		}

		if ( ! self::is_transition_allowed( $old_status, $new_status ) ) {
			return false;
		}

		$timestamp = time();
		$history = $order->get_meta( self::META_HISTORY, true );
		$history = is_array( $history ) ? $history : array();
		$history[] = array(
			'from'      => $old_status,
			'to'        => $new_status,
			'timestamp' => $timestamp,
			'actor_id'  => get_current_user_id(),
			'source'    => sanitize_key( $source ),
			'note'      => sanitize_textarea_field( $note ),
		);

		// Keep the audit trail bounded on long-lived orders.
		if ( count( $history ) > 100 ) {
			$history = array_slice( $history, -100 );
		}

		$order->update_meta_data( self::META_STATUS, $new_status );
		$order->update_meta_data( self::META_UPDATED_AT, $timestamp );
		$order->update_meta_data( self::META_HISTORY, $history );
		$order->save();

		if ( '' !== trim( (string) $note ) ) {
			$order->add_order_note(
				'وضعیت عملیاتی رزرو: ' . $labels[ $new_status ] . ' — ' . sanitize_textarea_field( $note )
			);
		}

		return true;
	}

	/**
	 * Validate allowed operational transitions.
	 *
	 * @param string $current Current state.
	 * @param string $target  Target state.
	 * @return bool
	 */
	private static function is_transition_allowed( $current, $target ) {
		if ( self::STATUS_CANCELLED === $target ) {
			return true;
		}

		if ( '' === $current ) {
			return self::STATUS_AWAITING_CHECKIN === $target;
		}

		$transitions = array(
			self::STATUS_AWAITING_CHECKIN => array( self::STATUS_IN_STAY ),
			self::STATUS_IN_STAY          => array( self::STATUS_CHECKED_OUT ),
			self::STATUS_CHECKED_OUT      => array( self::STATUS_REVIEW_READY ),
			self::STATUS_REVIEW_READY     => array( self::STATUS_REVIEW_EXPIRED ),
			self::STATUS_REVIEW_EXPIRED   => array(),
			self::STATUS_CANCELLED        => array(),
		);

		return isset( $transitions[ $current ] ) && in_array( $target, $transitions[ $current ], true );
	}

	/**
	 * Resolve an order object or ID without bypassing WooCommerce CRUD.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return WC_Order|false
	 */
	private static function get_order( $order ) {
		if ( $order instanceof WC_Order ) {
			return $order;
		}

		return function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order ) ) : false;
	}

	/**
	 * Confirm that an order belongs to MTAL Booking.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function is_booking_order( $order ) {
		return $order instanceof WC_Order && absint( $order->get_meta( '_mtal_booking_suite_id' ) ) > 0;
	}
}

MTAL_Booking_Lifecycle::init();
