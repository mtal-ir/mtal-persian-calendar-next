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
	const META_EVENTS      = '_mtal_booking_lifecycle_events';
	const META_SOURCE      = '_mtal_booking_lifecycle_source';
	const META_REVIEW_ENABLED = '_mtal_booking_review_enabled';
	const META_REMINDER_DAY_3_ENABLED = '_mtal_booking_reminder_day_3_enabled';
	const META_REMINDER_DAY_7_ENABLED = '_mtal_booking_reminder_day_7_enabled';
	const SETTINGS_OPTION  = 'mtal_booking_lifecycle_settings';
	const CRON_HOOK         = 'mtal_booking_lifecycle_event';
	const RECOVERY_HOOK     = 'mtal_booking_lifecycle_recovery';
	const RECOVERY_SCHEDULE = 'mtal_booking_lifecycle_recovery_5min';
	const RECOVERY_PAGE_OPTION = 'mtal_booking_lifecycle_recovery_page';
	const RECOVERY_BATCH_SIZE = 25;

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
		add_filter( 'cron_schedules', array( __CLASS__, 'add_recovery_schedule' ) );
		add_action( 'init', array( __CLASS__, 'schedule_recovery' ), 21 );
		add_action( self::RECOVERY_HOOK, array( __CLASS__, 'recover_scheduled_events' ) );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'initialize_paid_booking' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'initialize_paid_booking' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'initialize_completed_booking' ), 20, 1 );

		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'mark_booking_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'mark_booking_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'mark_booking_cancelled' ), 20, 1 );
		add_action( 'mtal_booking_dates_updated', array( __CLASS__, 'reschedule_order_events' ), 10, 1 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled_event' ), 10, 2 );
	}

	/**
	 * Register the bounded lifecycle recovery interval.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array
	 */
	public static function add_recovery_schedule( $schedules ) {
		$schedules[ self::RECOVERY_SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'MTAL Booking lifecycle recovery (5 minutes)',
		);
		return $schedules;
	}

	/**
	 * Keep one recurring recovery task scheduled.
	 */
	public static function schedule_recovery() {
		if ( ! wp_next_scheduled( self::RECOVERY_HOOK ) ) {
			wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), self::RECOVERY_SCHEDULE, self::RECOVERY_HOOK );
		}
	}

	/**
	 * Rebuild missing lifecycle cron events in small, paginated batches.
	 *
	 * Recovery only reconstructs schedules from persisted lifecycle state and
	 * booking dates. The normal event handler revalidates every transition,
	 * review setting, refund and existing review before dispatching anything.
	 */
	public static function recover_scheduled_events() {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return;
		}

		$lock_key = 'mtal_booking_lifecycle_recovery_lock';
		$lock_time = (int) get_option( $lock_key, 0 );
		if ( $lock_time && ( time() - $lock_time ) > 600 ) {
			delete_option( $lock_key );
		}
		if ( ! add_option( $lock_key, time(), '', false ) ) {
			return;
		}

		try {
			$statuses = array_map(
				static function ( $status ) {
					return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
				},
				array_keys( wc_get_order_statuses() )
			);
			$page = max( 1, absint( get_option( self::RECOVERY_PAGE_OPTION, 1 ) ) );
			$results = wc_get_orders(
				array(
					'type'       => 'shop_order',
					'limit'      => self::RECOVERY_BATCH_SIZE,
					'page'       => $page,
					'paginate'   => true,
					'orderby'    => 'ID',
					'order'      => 'ASC',
					'status'     => $statuses,
					'meta_query' => array(
						'relation' => 'AND',
						array(
							'key'     => '_mtal_booking_suite_id',
							'compare' => 'EXISTS',
						),
						array(
							'key'     => self::META_STATUS,
							'compare' => 'EXISTS',
						),
					),
				)
			);

			if ( ! is_object( $results ) || ! isset( $results->orders, $results->max_num_pages ) ) {
				update_option( self::RECOVERY_PAGE_OPTION, 1, false );
				return;
			}

			foreach ( $results->orders as $order ) {
				if ( $order instanceof WC_Order && self::is_booking_order( $order ) ) {
					// Do not clear valid pending hooks during recovery. Missing hooks
					// are restored; existing hooks and executed-event records survive.
					self::schedule_order_events( $order->get_id(), false );
				}
			}

			$max_pages = absint( $results->max_num_pages );
			$next_page = ( $max_pages > 0 && $page < $max_pages ) ? $page + 1 : 1;
			update_option( self::RECOVERY_PAGE_OPTION, $next_page, false );
		} finally {
			delete_option( $lock_key );
		}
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
	 * A partial refund must not cancel the guest's stay lifecycle.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function is_fully_refunded( $order ) {
		if ( ! $order instanceof WC_Order || ! method_exists( $order, 'get_total_refunded' ) ) {
			return false;
		}
		$total = (float) $order->get_total();
		$refunded = (float) $order->get_total_refunded();
		return $total > 0 && $refunded >= ( $total - 0.00001 );
	}

	/**
	 * Reject orders that must never advance or recover a guest-stay lifecycle.
	 * Partial refunds remain valid and do not interrupt an active stay.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function is_lifecycle_order_invalid( $order ) {
		if ( ! ( $order instanceof WC_Order ) ) {
			return true;
		}
		$status = $order->get_status();
		return (bool) $order->get_meta( '_mtal_booking_cancelled_at' )
			|| 'yes' === (string) $order->get_meta( '_mtal_booking_late_payment' )
			|| in_array( $status, array( 'cancelled', 'failed', 'trash' ), true )
			|| self::is_fully_refunded( $order );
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

		if ( self::is_fully_refunded( $order ) ) {
			return;
		}

		if ( self::transition(
			$order,
			self::STATUS_AWAITING_CHECKIN,
			'پرداخت رزرو تأیید شد؛ چرخه عملیاتی اقامت آغاز شد.',
			'payment'
		) ) {
			$order = self::get_order( $order->get_id() );
			if ( $order ) {
				$order->update_meta_data( self::META_SOURCE, 'payment' );
				$order->save();
			}
			self::schedule_order_events( $order_id );
		}
	}

	/**
	 * Start the operational lifecycle for a manager-completed booking that
	 * has no online payment. Completing an order is not treated as a payment.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function initialize_completed_booking( $order_id ) {
		$order = self::get_order( $order_id );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return;
		}

		// Paid orders use the normal payment path; this branch is only for
		// telephone, in-person, or otherwise manually completed reservations.
		if ( self::has_recorded_payment( $order ) ) {
			self::initialize_paid_booking( $order_id );
			return;
		}

		if ( self::get_status( $order )
			|| $order->get_meta( '_mtal_booking_cancelled_at' )
			|| 'yes' === (string) $order->get_meta( '_mtal_booking_late_payment' )
			|| self::is_fully_refunded( $order ) ) {
			return;
		}

		if ( self::transition(
			$order,
			self::STATUS_AWAITING_CHECKIN,
			'سفارش به‌صورت دستی تکمیل شد؛ چرخه عملیاتی رزرو بدون ثبت پرداخت آنلاین آغاز شد.',
			'manual_completion'
		) ) {
			$order = self::get_order( $order_id );
			if ( $order ) {
				$order->update_meta_data( self::META_SOURCE, 'manual_completion' );
				$order->save();
				if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
					MTAL_Booking_Event_Dispatcher::dispatch( 'mtal_booking_payment_confirmed', $order_id, array( 'source' => 'manual_completion' ) );
				}
			}
			self::schedule_order_events( $order_id );
		}
	}

	/**
	 * Determine whether a lifecycle was initialized through an allowed path.
	 * Legacy paid lifecycle orders remain supported.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function has_recorded_payment( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$date_paid = method_exists( $order, 'get_date_paid' ) ? $order->get_date_paid() : null;
		$transaction_id = method_exists( $order, 'get_transaction_id' ) ? (string) $order->get_transaction_id() : '';
		return (bool) $date_paid || '' !== trim( $transaction_id );
	}

	private static function is_lifecycle_started( $order ) {
		$source = (string) $order->get_meta( self::META_SOURCE );
		// Preserve legacy lifecycle orders created before the source marker
		// existed; newly initialized manual completions always carry a source.
		return in_array( $source, array( 'payment', 'manual_completion' ), true )
			|| ( self::get_status( $order ) && $order->is_paid() );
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
		if ( 'refunded' === $order->get_status() && ! self::is_fully_refunded( $order ) ) {
			return;
		}

		self::clear_scheduled_events( $order->get_id() );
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
	 * Independent lifecycle event configuration. SMS notification switches default off;
	 * operational lifecycle scheduling and transitions remain independent.
	 */
	private static function get_event_settings() {
		$defaults = array(
			'enable_checkin'         => false,
			'enable_checkout'        => false,
			'enable_review_ready'    => false,
			'enable_reminder_day_3'  => false,
			'enable_reminder_day_7'  => false,
			'enable_review_expiry'   => true,
		);
		$saved = get_option( self::SETTINGS_OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	/**
	 * Public read-only view of global lifecycle notification settings.
	 *
	 * @return array
	 */
	public static function get_settings() {
		return self::get_event_settings();
	}

	/**
	 * Check whether the SMS notification for a lifecycle event is enabled.
	 * This never controls scheduling, lifecycle transitions or review windows.
	 *
	 * @param string $event_type Booking notification event.
	 * @return bool
	 */
	public static function is_notification_enabled( $event_type ) {
		$setting_map = array(
			'mtal_booking_checkin' => 'enable_checkin',
			'mtal_booking_checkout' => 'enable_checkout',
			'mtal_booking_review_invitation' => 'enable_review_ready',
			'mtal_booking_review_reminder_3' => 'enable_reminder_day_3',
			'mtal_booking_review_reminder_7' => 'enable_reminder_day_7',
		);
		$event_type = sanitize_key( $event_type );
		if ( ! isset( $setting_map[ $event_type ] ) ) {
			return true;
		}
		$settings = self::get_event_settings();
		return ! empty( $settings[ $setting_map[ $event_type ] ] );
	}

	/**
	 * Persist global SMS notification switches without rebuilding lifecycle jobs.
	 *
	 * @param array $input Submitted checkbox values.
	 * @return bool
	 */
	public static function update_notification_settings( $input ) {
		if ( ! is_array( $input ) ) {
			return false;
		}
		$settings = self::get_event_settings();
		$allowed = array(
			'enable_checkin',
			'enable_checkout',
			'enable_review_ready',
			'enable_reminder_day_3',
			'enable_reminder_day_7',
		);
		foreach ( $allowed as $key ) {
			$settings[ $key ] = isset( $input[ $key ] ) && is_string( $input[ $key ] ) && 'yes' === $input[ $key ];
		}
		return update_option( self::SETTINGS_OPTION, $settings, false );
	}

	/**
	 * Convert a Jalali JDN to a local 10:00 site datetime.
	 *
	 * @param int $jdn Julian Day Number.
	 * @return DateTimeImmutable|false
	 */
	private static function jdn_to_local_event_datetime( $jdn ) {
		$jdn = absint( $jdn );
		if ( ! $jdn ) {
			return false;
		}

		// Fliegel–Van Flandern Gregorian inverse, avoiding strtotime on Jalali text.
		$l = $jdn + 68569;
		$n = intdiv( 4 * $l, 146097 );
		$l = $l - intdiv( 146097 * $n + 3, 4 );
		$i = intdiv( 4000 * ( $l + 1 ), 1461001 );
		$l = $l - intdiv( 1461 * $i, 4 ) + 31;
		$j = intdiv( 80 * $l, 2447 );
		$day = $l - intdiv( 2447 * $j, 80 );
		$l = intdiv( $j, 11 );
		$month = $j + 2 - 12 * $l;
		$year = 100 * ( $n - 49 ) + $i + $l;

		try {
			$date = sprintf( '%04d-%02d-%02d 10:00:00', $year, $month, $day );
			return new DateTimeImmutable( $date, wp_timezone() );
		} catch ( Exception $exception ) {
			return false;
		}
	}


	/**
	 * Check the actual local-time review window, even if WP-Cron is delayed.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return bool|null Null for legacy orders without lifecycle metadata.
	 */
	public static function is_review_enabled( $order ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return true;
		}
		return 'no' !== (string) $order->get_meta( self::META_REVIEW_ENABLED );
	}

	/**
	 * Read a per-booking automation switch; legacy reservations default to enabled.
	 */
	public static function is_event_enabled( $order, $setting ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return true;
		}
		$meta_keys = array(
			'review'         => self::META_REVIEW_ENABLED,
			'reminder_day_3' => self::META_REMINDER_DAY_3_ENABLED,
			'reminder_day_7' => self::META_REMINDER_DAY_7_ENABLED,
		);
		if ( ! isset( $meta_keys[ $setting ] ) ) {
			return false;
		}
		return 'no' !== (string) $order->get_meta( $meta_keys[ $setting ] );
	}

	/**
	 * Save one per-booking switch and rebuild pending schedules without changing executed events.
	 */
	public static function update_event_setting( $order, $setting, $enabled ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return false;
		}
		$meta_keys = array(
			'review'         => self::META_REVIEW_ENABLED,
			'reminder_day_3' => self::META_REMINDER_DAY_3_ENABLED,
			'reminder_day_7' => self::META_REMINDER_DAY_7_ENABLED,
		);
		if ( ! isset( $meta_keys[ $setting ] ) ) {
			return false;
		}
		$order->update_meta_data( $meta_keys[ $setting ], $enabled ? 'yes' : 'no' );
		$order->save();
		self::schedule_order_events( $order->get_id() );
		$order->add_order_note( 'تنظیم رزرو «' . $setting . '» ' . ( $enabled ? 'فعال' : 'غیرفعال' ) . ' شد.' );
		return true;
	}

	public static function is_review_window_open( $order ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) || ! self::get_status( $order ) ) {
			return null;
		}
		if ( ! self::is_review_enabled( $order ) ) {
			return false;
		}
		$status = self::get_status( $order );
		if ( in_array( $status, array( self::STATUS_CANCELLED, self::STATUS_REVIEW_EXPIRED ), true ) ) {
			return false;
		}
		$checkout = MTAL_Persian_Calendar::normalize_booking_date( (string) $order->get_meta( '_mtal_booking_check_out' ) );
		if ( ! $checkout ) {
			return false;
		}
		$window_start = self::jdn_to_local_event_datetime( (int) $checkout['jdn'] + 1 );
		$window_end = self::jdn_to_local_event_datetime( (int) $checkout['jdn'] + 30 );
		if ( ! $window_start || ! $window_end ) {
			return false;
		}
		$now = current_datetime();
		return $now >= $window_start && $now < $window_end;
	}

	/**
	 * Build and schedule all enabled events for a paid booking.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function schedule_order_events( $order_id, $clear_existing = true ) {
		$order = self::get_order( $order_id );
		if ( ! $order || ! self::is_booking_order( $order ) || ! self::is_lifecycle_started( $order )
			|| self::STATUS_CANCELLED === self::get_status( $order )
			|| self::is_lifecycle_order_invalid( $order ) ) {
			return;
		}

		if ( $clear_existing ) {
			self::clear_scheduled_events( $order->get_id() );
		}
		$check_in = MTAL_Persian_Calendar::normalize_booking_date( (string) $order->get_meta( '_mtal_booking_check_in' ) );
		$check_out = MTAL_Persian_Calendar::normalize_booking_date( (string) $order->get_meta( '_mtal_booking_check_out' ) );
		if ( ! $check_in || ! $check_out || (int) $check_out['jdn'] <= (int) $check_in['jdn'] ) {
			return;
		}

		$executed = self::get_executed_events( $order );
		$current_status = self::get_status( $order );
		$review_window_expired = self::STATUS_REVIEW_EXPIRED === $current_status;
		$events = array(
			'checkin'  => array( 'jdn' => (int) $check_in['jdn'] ),
			'checkout' => array( 'jdn' => (int) $check_out['jdn'] ),
		);
		if ( ! $review_window_expired && self::is_event_enabled( $order, 'reminder_day_3' ) ) {
			$events['reminder_day_3'] = array( 'jdn' => (int) $check_out['jdn'] + 3 );
		}
		if ( ! $review_window_expired && self::is_event_enabled( $order, 'reminder_day_7' ) ) {
			$events['reminder_day_7'] = array( 'jdn' => (int) $check_out['jdn'] + 7 );
		}
		if ( self::is_review_enabled( $order ) ) {
			if ( ! $review_window_expired ) {
				$events['review_ready'] = array( 'jdn' => (int) $check_out['jdn'] + 1 );
			}
			$events['review_expiry'] = array( 'jdn' => (int) $check_out['jdn'] + 30 );
		}

		foreach ( $events as $event_key => $event ) {
			if ( isset( $executed[ $event_key ] ) ) {
				continue;
			}
			$datetime = self::jdn_to_local_event_datetime( $event['jdn'] );
			if ( ! $datetime ) {
				continue;
			}
			$args = array( absint( $order->get_id() ), $event_key );
			$scheduled = wp_next_scheduled( self::CRON_HOOK, $args );
			if ( $scheduled && ! $clear_existing && absint( $scheduled ) !== $datetime->getTimestamp() ) {
				// Repair stale timestamps when booking dates changed but the
				// original reschedule hook was interrupted.
				wp_unschedule_event( $scheduled, self::CRON_HOOK, $args );
				$scheduled = false;
			}
			if ( ! $scheduled ) {
				wp_schedule_single_event( $datetime->getTimestamp(), self::CRON_HOOK, $args );
			}
		}
	}

	/**
	 * Read-only lifecycle audit history for management interfaces.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return array
	 */
	public static function get_history( $order ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return array();
		}
		$history = $order->get_meta( self::META_HISTORY, true );
		return is_array( $history ) ? $history : array();
	}

	/**
	 * Read-only event execution log for management interfaces.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return array
	 */
	public static function get_executed_events( $order ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return array();
		}
		$events = $order->get_meta( self::META_EVENTS, true );
		return is_array( $events ) ? $events : array();
	}

	/**
	 * Return the actual next scheduled timestamps and execution records.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return array
	 */
	public static function get_event_overview( $order ) {
		$order = self::get_order( $order );
		if ( ! $order || ! self::is_booking_order( $order ) ) {
			return array();
		}
		$labels = array(
			'checkin' => 'ورود',
			'checkout' => 'خروج',
			'review_ready' => 'آغاز مهلت نقد و بررسی',
			'reminder_day_3' => 'یادآوری روز سوم',
			'reminder_day_7' => 'یادآوری روز هفتم',
			'review_expiry' => 'پایان مهلت نقد و بررسی',
		);
		if ( ! self::is_review_enabled( $order ) ) {
			$labels['review_ready'] = 'ثبت نقد و بررسی (غیرفعال برای این رزرو)';
			$labels['review_expiry'] = 'پایان مهلت نقد و بررسی (غیرفعال)';
		}
		if ( ! self::is_event_enabled( $order, 'reminder_day_3' ) ) {
			$labels['reminder_day_3'] .= ' (غیرفعال برای این رزرو)';
		}
		if ( ! self::is_event_enabled( $order, 'reminder_day_7' ) ) {
			$labels['reminder_day_7'] .= ' (غیرفعال برای این رزرو)';
		}
		$executed = self::get_executed_events( $order );
		$overview = array();
		foreach ( $labels as $key => $label ) {
			$args = array( absint( $order->get_id() ), $key );
			$scheduled = wp_next_scheduled( self::CRON_HOOK, $args );
			$overview[ $key ] = array(
				'label' => $label,
				'scheduled_at' => $scheduled ? absint( $scheduled ) : 0,
				'executed_at' => isset( $executed[ $key ]['timestamp'] ) ? absint( $executed[ $key ]['timestamp'] ) : 0,
			);
		}
		return $overview;
	}

	/**
	 * Rebuild event timestamps after an authorized manager changes stay dates.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function reschedule_order_events( $order_id ) {
		self::schedule_order_events( $order_id );
	}

	/**
	 * Rebuild pending lifecycle schedules for all MTAL bookings after a global
	 * automation setting changes. Existing executed events remain untouched.
	 *
	 * @return void
	 */
	public static function refresh_all_booking_schedules() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$statuses = array_map(
			static function ( $status ) {
				return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
			},
			array_keys( wc_get_order_statuses() )
		);
		$page = 1;
		do {
			$results = wc_get_orders(
				array(
					'type'       => 'shop_order',
					'limit'      => 100,
					'page'       => $page,
					'paginate'   => true,
					'orderby'    => 'ID',
					'order'      => 'ASC',
					'status'     => $statuses,
					'meta_query' => array(
						array(
							'key'     => '_mtal_booking_suite_id',
							'compare' => 'EXISTS',
						),
					),
				)
			);
			$orders = is_object( $results ) && isset( $results->orders ) ? $results->orders : array();
			foreach ( $orders as $order ) {
				if ( $order instanceof WC_Order ) {
					self::schedule_order_events( $order->get_id() );
				}
			}
			$max_pages = is_object( $results ) && isset( $results->max_num_pages ) ? absint( $results->max_num_pages ) : 0;
			++$page;
		} while ( $max_pages >= $page && ! empty( $orders ) );
	}
	/**
	 * Remove every pending lifecycle event for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function clear_scheduled_events( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}
		foreach ( array( 'checkin', 'checkout', 'review_ready', 'reminder_day_3', 'reminder_day_7', 'review_expiry' ) as $event_key ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $order_id, $event_key ) );
		}
	}

	/**
	 * Execute one lifecycle event idempotently.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event_key Event identifier.
	 * @return void
	 */
	public static function run_scheduled_event( $order_id, $event_key ) {
		$order = self::get_order( $order_id );
		$event_key = sanitize_key( $event_key );
		if ( ! $order || ! self::is_booking_order( $order )
			|| self::STATUS_CANCELLED === self::get_status( $order )
			|| ! self::is_lifecycle_started( $order )
			|| self::is_lifecycle_order_invalid( $order )
			|| ( in_array( $event_key, array( 'review_ready', 'review_expiry' ), true ) && ! self::is_review_enabled( $order ) )
			|| ( in_array( $event_key, array( 'reminder_day_3', 'reminder_day_7' ), true ) && ! self::is_event_enabled( $order, $event_key ) ) ) {
			return;
		}

		$lock_key = 'mtal_lifecycle_event_lock_' . absint( $order->get_id() ) . '_' . $event_key;
		$lock_time = (int) get_option( $lock_key, 0 );
		if ( $lock_time && ( time() - $lock_time ) > 600 ) {
			delete_option( $lock_key );
		}
		if ( ! add_option( $lock_key, time(), '', false ) ) {
			return;
		}

		try {
			$events = $order->get_meta( self::META_EVENTS, true );
			$events = is_array( $events ) ? $events : array();
			if ( isset( $events[ $event_key ] ) ) {
				return;
			}

			$transitions = array(
				'checkin'       => array( self::STATUS_AWAITING_CHECKIN, self::STATUS_IN_STAY, 'زمان ورود رزرو فرا رسید؛ اقامت آغاز شد.' ),
				'checkout'      => array( self::STATUS_IN_STAY, self::STATUS_CHECKED_OUT, 'زمان خروج رزرو فرا رسید؛ اقامت پایان یافت.' ),
				'review_ready'  => array( self::STATUS_CHECKED_OUT, self::STATUS_REVIEW_READY, 'مهلت ثبت نقد و بررسی برای این رزرو آغاز شد.' ),
				'review_expiry' => array( self::STATUS_REVIEW_READY, self::STATUS_REVIEW_EXPIRED, 'مهلت ۳۰ روزه ثبت نقد و بررسی پایان یافت.' ),
			);

			if ( isset( $transitions[ $event_key ] ) ) {
				list( $expected, $target, $note ) = $transitions[ $event_key ];
				if ( ! self::advance_lifecycle_to( $order, $target, $note ) ) {
					return;
				}
				$dispatch_order = self::get_order( $order->get_id() );
				if ( $dispatch_order && class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
					$event_map = array(
						'checkin' => 'mtal_booking_checkin',
						'checkout' => 'mtal_booking_checkout',
						'review_ready' => 'mtal_booking_review_invitation',
					);
					if ( isset( $event_map[ $event_key ] ) ) {
						$has_review = class_exists( 'MTAL_Suite_Reviews' ) && MTAL_Suite_Reviews::get_review_id_for_order( $dispatch_order->get_id() );
						$review_invitation_allowed = 'review_ready' !== $event_key
							|| ( ! $has_review && self::is_review_window_open( $dispatch_order ) );
						if ( $review_invitation_allowed ) {
							MTAL_Booking_Event_Dispatcher::dispatch( $event_map[ $event_key ], $dispatch_order->get_id(), array( 'source' => 'lifecycle' ) );
						}
					}
				}
			} elseif ( in_array( $event_key, array( 'reminder_day_3', 'reminder_day_7' ), true ) ) {
				if ( ! self::advance_lifecycle_to( $order, self::STATUS_CHECKED_OUT, 'اقامت برای اجرای رویداد یادآوری پایان‌یافته تلقی شد.' ) ) {
					return;
				}
				if ( self::STATUS_REVIEW_EXPIRED === self::get_status( $order ) ) {
					return;
				}
				$day = 'reminder_day_3' === $event_key ? 3 : 7;
				$has_review = class_exists( 'MTAL_Suite_Reviews' ) && MTAL_Suite_Reviews::get_review_id_for_order( $order->get_id() );
				if ( ! $has_review && self::is_review_window_open( $order ) ) {
					if ( class_exists( 'MTAL_Booking_Event_Dispatcher' ) ) {
						$notification_event = 3 === $day ? 'mtal_booking_review_reminder_3' : 'mtal_booking_review_reminder_7';
						MTAL_Booking_Event_Dispatcher::dispatch( $notification_event, $order->get_id(), array( 'source' => 'lifecycle', 'reminder_day' => $day ) );
					}
					// Deliberately neutral: this hook sends no email or SMS by itself.
					do_action( 'mtal_booking_lifecycle_reminder', $order->get_id(), $day, $order );
				}
			} else {
				return;
			}

			$events[ $event_key ] = array(
				'timestamp' => time(),
				'event'     => $event_key,
			);
			$order = self::get_order( $order->get_id() );
			if ( $order ) {
				$order->update_meta_data( self::META_EVENTS, $events );
				$order->save();
			}
		} finally {
			delete_option( $lock_key );
		}
	}


	/**
	 * Advance through prerequisite lifecycle states when an earlier event is
	 * disabled. This keeps every configured stage independently executable.
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $target Target lifecycle status.
	 * @param string   $note Transition note.
	 * @return bool
	 */
	private static function advance_lifecycle_to( $order, $target, $note ) {
		$sequence = array(
			self::STATUS_AWAITING_CHECKIN,
			self::STATUS_IN_STAY,
			self::STATUS_CHECKED_OUT,
			self::STATUS_REVIEW_READY,
			self::STATUS_REVIEW_EXPIRED,
		);
		$current = self::get_status( $order );
		if ( self::STATUS_CANCELLED === $current ) {
			return false;
		}
		$current_index = array_search( $current, $sequence, true );
		$target_index = array_search( $target, $sequence, true );
		if ( false === $target_index || false === $current_index ) {
			return false;
		}
		if ( $current_index >= $target_index ) {
			return true;
		}
		for ( $index = $current_index + 1; $index <= $target_index; $index++ ) {
			$next_status = $sequence[ $index ];
			$transition_note = $next_status === $target
				? $note
				: 'مرحله قبلی برای اجرای مستقل رویداد زمان‌بندی‌شده تکمیل شد.';
			if ( ! self::transition( $order, $next_status, $transition_note, 'scheduled_event' ) ) {
				return false;
			}
			$order = self::get_order( $order->get_id() );
			if ( ! $order ) {
				return false;
			}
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
