<?php
/**
 * Durable outbox for MTAL booking domain events.
 *
 * This layer records that a booking event occurred. It does not resolve
 * recipients or send messages; those responsibilities belong to the
 * notification pipeline.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Event_Dispatcher {

	const DB_VERSION = '1';
	const DB_VERSION_OPTION = 'mtal_booking_events_db_version';
	const RETRY_HOOK = 'mtal_booking_event_dispatch_retry';

	const STATUS_QUEUED = 'queued';
	const STATUS_PROCESSING = 'processing';
	const STATUS_COMPLETED = 'completed';
	const STATUS_FAILED = 'failed';

	/** Register schema upgrades and transient dispatch retries. */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 1 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry_dispatch' ), 10, 3 );
	}

	/** Return the durable event outbox table. */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_booking_events';
	}

	/** Create or upgrade the event outbox table. */
	public static function maybe_upgrade() {
		if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
			return;
		}
		self::create_table();
	}

	/** Install the event outbox table. */
	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_key varchar(191) NOT NULL,
			event_type varchar(100) NOT NULL,
			order_id bigint(20) unsigned NOT NULL,
			context longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			available_at datetime NOT NULL,
			last_error text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_key (event_key),
			KEY status_available (status,available_at),
			KEY order_id (order_id),
			KEY event_type (event_type)
		) {$charset};";
		dbDelta( $sql );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Persist a booking event exactly once.
	 *
	 * @param string $event_type Domain event identifier.
	 * @param int    $order_id   Booking order ID.
	 * @param array  $context    Small non-sensitive event context.
	 * @return int|WP_Error Outbox record ID.
	 */
	public static function dispatch( $event_type, $order_id, $context = array() ) {
		$event_type = sanitize_key( $event_type );
		$order_id = absint( $order_id );
		$allowed = array(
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
		);
		if ( ! in_array( $event_type, $allowed, true ) || ! $order_id || ! function_exists( 'wc_get_order' ) ) {
			return new WP_Error( 'mtal_booking_event_invalid', 'رویداد رزرو یا شناسه سفارش معتبر نیست.' );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || absint( $order->get_meta( '_mtal_booking_suite_id' ) ) < 1 ) {
			return new WP_Error( 'mtal_booking_event_order_invalid', 'سفارش معتبر MTAL برای ثبت رویداد پیدا نشد.' );
		}

		$context = is_array( $context ) ? $context : array();
		$safe_context = array();
		foreach ( array( 'source', 'delta_order_id', 'reminder_day' ) as $key ) {
			if ( isset( $context[ $key ] ) && is_scalar( $context[ $key ] ) ) {
				$safe_context[ $key ] = 'source' === $key
					? sanitize_key( (string) $context[ $key ] )
					: absint( $context[ $key ] );
			}
		}
		$source_id = 'mtal_booking_delta_payment' === $event_type && ! empty( $safe_context['delta_order_id'] )
			? absint( $safe_context['delta_order_id'] )
			: 0;
		$event_key = $event_type . ':' . $order_id . ( $source_id ? ':' . $source_id : '' );
		if ( strlen( $event_key ) > 191 ) {
			$event_key = substr( $event_type, 0, 100 ) . ':' . $order_id . ':' . md5( $event_key );
		}

		$now = current_time( 'mysql', true );
		$data = array(
			'event_key'    => $event_key,
			'event_type'   => $event_type,
			'order_id'     => $order_id,
			'context'      => wp_json_encode( $safe_context ),
			'status'       => self::STATUS_QUEUED,
			'attempts'     => 0,
			'available_at' => $now,
			'last_error'   => '',
			'created_at'   => $now,
			'updated_at'   => $now,
		);

		global $wpdb;
		$inserted = $wpdb->insert(
			self::table_name(),
			$data,
			array( '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( false !== $inserted ) {
			return absint( $wpdb->insert_id );
		}

		$existing = self::get_by_key( $event_key );
		if ( $existing ) {
			return absint( $existing->id );
		}

		self::schedule_retry( $event_type, $order_id, $safe_context );
		return new WP_Error( 'mtal_booking_event_storage_failed', 'ثبت پایدار رویداد رزرو انجام نشد؛ تلاش مجدد زمان‌بندی شد.' );
	}

	/** Retrieve one outbox event by its idempotency key. */
	public static function get_by_key( $event_key ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE event_key = %s LIMIT 1", $event_key )
		);
	}

	/** Return due queued events for a future notification worker. */
	public static function get_due_events( $limit = 50 ) {
		global $wpdb;
		$table = self::table_name();
		$limit = min( 200, max( 1, absint( $limit ) ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND available_at <= %s ORDER BY id ASC LIMIT %d",
				self::STATUS_QUEUED,
				current_time( 'mysql', true ),
				$limit
			)
		);
	}

	/** Schedule a best-effort retry without affecting the booking transaction. */
	private static function schedule_retry( $event_type, $order_id, $context ) {
		$args = array( $event_type, absint( $order_id ), $context );
		if ( ! wp_next_scheduled( self::RETRY_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 60, self::RETRY_HOOK, $args );
		}
	}

	/** Retry persistence after a transient database failure. */
	public static function retry_dispatch( $event_type, $order_id, $context = array() ) {
		self::dispatch( $event_type, $order_id, is_array( $context ) ? $context : array() );
	}
}
