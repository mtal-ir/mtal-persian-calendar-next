<?php
/**
 * Durable outbox for MTAL booking domain events.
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

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 1 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry_dispatch' ), 10, 3 );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_booking_events';
	}

	public static function maybe_upgrade() {
		if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
			return;
		}
		self::create_table();
	}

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

	public static function dispatch( $event_type, $order_id, $context = array() ) {
		$event_type = sanitize_key( $event_type );
		$order_id = absint( $order_id );
		$allowed = array(
			'mtal_booking_created', 'mtal_booking_approved', 'mtal_booking_rejected',
			'mtal_booking_payment_confirmed', 'mtal_booking_delta_payment',
			'mtal_booking_checkin', 'mtal_booking_checkout',
			'mtal_booking_review_invitation', 'mtal_booking_review_reminder_3',
			'mtal_booking_review_reminder_7',
			'mtal_booking_cancelled_by_guest', 'mtal_booking_cancelled_by_manager',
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
				$safe_context[ $key ] = 'source' === $key ? sanitize_key( (string) $context[ $key ] ) : absint( $context[ $key ] );
			}
		}
		$source_id = 'mtal_booking_delta_payment' === $event_type && ! empty( $safe_context['delta_order_id'] ) ? absint( $safe_context['delta_order_id'] ) : 0;
		$event_key = $event_type . ':' . $order_id . ( $source_id ? ':' . $source_id : '' );
		if ( strlen( $event_key ) > 191 ) {
			$event_key = substr( $event_type, 0, 100 ) . ':' . $order_id . ':' . md5( $event_key );
		}

		$now = current_time( 'mysql', true );
		$data = array(
			'event_key' => $event_key,
			'event_type' => $event_type,
			'order_id' => $order_id,
			'context' => wp_json_encode( $safe_context ),
			'status' => self::STATUS_QUEUED,
			'attempts' => 0,
			'available_at' => $now,
			'last_error' => '',
			'created_at' => $now,
			'updated_at' => $now,
		);
		global $wpdb;
		$inserted = $wpdb->insert( self::table_name(), $data );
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

	public static function get_by_key( $event_key ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_key = %s LIMIT 1", $event_key ) );
	}

	public static function get_due_events( $limit = 30 ) {
		global $wpdb;
		$table = self::table_name();
		$limit = min( 100, max( 1, absint( $limit ) ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status IN ('queued','failed') AND available_at <= %s AND attempts < %d ORDER BY id ASC LIMIT %d",
				current_time( 'mysql', true ),
				5,
				$limit
			)
		);
	}

	public static function claim_event( $event_id ) {
		global $wpdb;
		$table = self::table_name();
		$now = current_time( 'mysql', true );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'processing', attempts = attempts + 1, last_error = '', updated_at = %s
				WHERE id = %d AND status IN ('queued','failed') AND available_at <= %s AND attempts < %d",
				$now, absint( $event_id ), $now, 5
			)
		);
		if ( 1 !== (int) $updated ) {
			return false;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $event_id ) ) );
	}

	public static function complete_event( $event_id, $warning = '' ) {
		$warning = sanitize_textarea_field( (string) $warning );
		return self::update_processing_event( $event_id, self::STATUS_COMPLETED, $warning, null );
	}

	public static function fail_event( $event_id, $error ) {
		$event = self::get_by_id( $event_id );
		if ( ! $event || self::STATUS_PROCESSING !== $event->status ) {
			return false;
		}
		$message = is_wp_error( $error ) ? '[' . sanitize_key( $error->get_error_code() ) . '] ' . $error->get_error_message() : (string) $error;
		$message = sanitize_textarea_field( $message );
		$message = preg_replace( '/(?<!\d)09\d{9}(?!\d)/u', '[شماره حذف شد]', $message );
		$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 1000 ) : substr( $message, 0, 1000 );
		$attempts = absint( $event->attempts );
		$delay = min( 6 * HOUR_IN_SECONDS, 60 * ( 2 ** max( 0, $attempts - 1 ) ) );
		$available = $attempts >= 5 ? '9999-12-31 23:59:59' : gmdate( 'Y-m-d H:i:s', time() + $delay );
		return self::update_processing_event( $event_id, self::STATUS_FAILED, $message, $available );
	}

	public static function get_by_id( $event_id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", absint( $event_id ) ) );
	}

	private static function update_processing_event( $event_id, $status, $error, $available_at ) {
		global $wpdb;
		$table = self::table_name();
		$sql = "UPDATE {$table} SET status = %s, last_error = %s, updated_at = %s";
		$args = array( $status, $error, current_time( 'mysql', true ) );
		if ( null !== $available_at ) {
			$sql .= ", available_at = %s";
			$args[] = $available_at;
		}
		$sql .= " WHERE id = %d AND status = 'processing'";
		$args[] = absint( $event_id );
		return 1 === (int) $wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	public static function recover_stale_events( $minutes = 10 ) {
		global $wpdb;
		$table = self::table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 2, absint( $minutes ) ) * MINUTE_IN_SECONDS ) );
		$requeued = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'queued', available_at = %s, updated_at = %s,
				last_error = %s WHERE status = 'processing' AND updated_at < %s AND attempts < %d",
				current_time( 'mysql', true ), current_time( 'mysql', true ),
				'Processing lease expired; queued for retry.', $cutoff, 5
			)
		);
		$exhausted = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'failed', available_at = %s, updated_at = %s,
				last_error = %s WHERE status = 'processing' AND updated_at < %s AND attempts >= %d",
				'9999-12-31 23:59:59', current_time( 'mysql', true ),
				'Processing lease expired after maximum attempts.', $cutoff, 5
			)
		);
		return false === $requeued || false === $exhausted ? false : (int) $requeued + (int) $exhausted;
	}

	private static function schedule_retry( $event_type, $order_id, $context ) {
		$args = array( $event_type, absint( $order_id ), $context );
		if ( ! wp_next_scheduled( self::RETRY_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 60, self::RETRY_HOOK, $args );
		}
	}

	public static function retry_dispatch( $event_type, $order_id, $context = array() ) {
		self::dispatch( $event_type, $order_id, is_array( $context ) ? $context : array() );
	}
}
