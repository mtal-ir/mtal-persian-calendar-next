<?php
/**
 * Central notification registry and delivery-state manager.
 *
 * This class records notification intent only. It deliberately does not send
 * email or SMS and is not connected to booking or lifecycle events yet.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Notification {

	const STATUS_QUEUED     = 'queued';
	const STATUS_PROCESSING = 'processing';
	const STATUS_SENT       = 'sent';
	const STATUS_FAILED     = 'failed';
	const STATUS_CANCELLED  = 'cancelled';

	const CHANNEL_SMS   = 'sms';
	const CHANNEL_EMAIL = 'email';

	/**
	 * Register storage upgrade checks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( 'MTAL_Notification_Storage', 'maybe_upgrade' ), 1 );
	}

	/**
	 * Register one notification request exactly once per stable key.
	 *
	 * Required args: notification_key, event_type, recipient_type, channel.
	 * Optional args: order_id, recipient_id, available_at.
	 *
	 * @param array $args Notification request.
	 * @return int|WP_Error Existing or newly created record ID.
	 */
	public static function enqueue( $args ) {
		if ( ! is_array( $args ) ) {
			return new WP_Error( 'mtal_notification_invalid_request', 'درخواست اعلان معتبر نیست.' );
		}

		$notification_key = isset( $args['notification_key'] ) ? sanitize_text_field( $args['notification_key'] ) : '';
		$event_type       = isset( $args['event_type'] ) ? sanitize_key( $args['event_type'] ) : '';
		$recipient_type   = isset( $args['recipient_type'] ) ? sanitize_key( $args['recipient_type'] ) : '';
		$channel          = isset( $args['channel'] ) ? sanitize_key( $args['channel'] ) : '';

		if ( '' === $notification_key || strlen( $notification_key ) > 191
			|| '' === $event_type || strlen( $event_type ) > 100
			|| ! in_array( $recipient_type, array( 'customer', 'manager', 'admin', 'system' ), true )
			|| ! in_array( $channel, array( self::CHANNEL_SMS, self::CHANNEL_EMAIL ), true ) ) {
			return new WP_Error( 'mtal_notification_invalid_request', 'مشخصات اعلان یا گیرنده معتبر نیست.' );
		}

		$existing = MTAL_Notification_Storage::get_by_key( $notification_key );
		if ( $existing ) {
			return absint( $existing->id );
		}

		$now = current_time( 'mysql', true );
		$available_at = isset( $args['available_at'] ) && is_string( $args['available_at'] )
			? sanitize_text_field( $args['available_at'] )
			: $now;

		$data = array(
			'notification_key' => $notification_key,
			'order_id'         => isset( $args['order_id'] ) ? absint( $args['order_id'] ) : 0,
			'event_type'       => $event_type,
			'recipient_type'   => $recipient_type,
			'recipient_id'     => isset( $args['recipient_id'] ) ? absint( $args['recipient_id'] ) : 0,
			'channel'          => $channel,
			'status'           => self::STATUS_QUEUED,
			'attempts'         => 0,
			'available_at'     => $available_at,
			'last_error'       => '',
			'created_at'       => $now,
			'updated_at'       => $now,
		);

		$inserted_id = MTAL_Notification_Storage::insert( $data );
		if ( false !== $inserted_id ) {
			return $inserted_id;
		}

		// A concurrent request may have inserted the same unique key.
		$existing = MTAL_Notification_Storage::get_by_key( $notification_key );
		if ( $existing ) {
			return absint( $existing->id );
		}

		return new WP_Error( 'mtal_notification_storage_error', 'ثبت اعلان در پایگاه داده انجام نشد.' );
	}

	/**
	 * Retrieve a notification record.
	 *
	 * @param int $notification_id Record ID.
	 * @return object|null
	 */
	public static function get( $notification_id ) {
		return MTAL_Notification_Storage::get( $notification_id );
	}

	/**
	 * Move a queued/failed record into processing and increment attempts.
	 *
	 * @param int $notification_id Record ID.
	 * @return bool
	 */
	public static function mark_processing( $notification_id ) {
		$record = self::get( $notification_id );
		if ( ! $record || ! in_array( $record->status, array( self::STATUS_QUEUED, self::STATUS_FAILED ), true ) ) {
			return false;
		}

		$result = MTAL_Notification_Storage::update(
			$notification_id,
			array(
				'status'      => self::STATUS_PROCESSING,
				'attempts'    => absint( $record->attempts ) + 1,
				'last_error'  => '',
				'updated_at'  => current_time( 'mysql', true ),
			)
		);

		return false !== $result && 1 === (int) $result;
	}

	/**
	 * Mark a notification as successfully sent.
	 *
	 * @param int $notification_id Record ID.
	 * @return bool
	 */
	public static function mark_sent( $notification_id ) {
		return self::update_terminal_status( $notification_id, self::STATUS_SENT, '' );
	}

	/**
	 * Mark a notification as failed and retain a bounded error message.
	 *
	 * @param int          $notification_id Record ID.
	 * @param string|WP_Error $error        Failure details.
	 * @return bool
	 */
	public static function mark_failed( $notification_id, $error ) {
		$message = is_wp_error( $error ) ? $error->get_error_message() : (string) $error;
		$message = sanitize_textarea_field( $message );
		if ( function_exists( 'mb_substr' ) ) {
			$message = mb_substr( $message, 0, 2000 );
		} else {
			$message = substr( $message, 0, 2000 );
		}
		return self::update_terminal_status( $notification_id, self::STATUS_FAILED, $message );
	}

	/**
	 * Cancel a notification that has not entered processing.
	 *
	 * @param int $notification_id Record ID.
	 * @return bool
	 */
	public static function mark_cancelled( $notification_id ) {
		$record = self::get( $notification_id );
		if ( ! $record || ! in_array( $record->status, array( self::STATUS_QUEUED, self::STATUS_FAILED ), true ) ) {
			return false;
		}
		return self::update_terminal_status( $notification_id, self::STATUS_CANCELLED, '' );
	}

	/**
	 * Apply a terminal delivery state to a processing record.
	 *
	 * @param int    $notification_id Record ID.
	 * @param string $status          Target state.
	 * @param string $error           Error message.
	 * @return bool
	 */
	private static function update_terminal_status( $notification_id, $status, $error ) {
		$record = self::get( $notification_id );
		if ( ! $record ) {
			return false;
		}

		if ( self::STATUS_CANCELLED !== $status && self::STATUS_PROCESSING !== $record->status ) {
			return false;
		}

		$result = MTAL_Notification_Storage::update(
			$notification_id,
			array(
				'status'     => $status,
				'last_error' => $error,
				'updated_at' => current_time( 'mysql', true ),
			)
		);

		return false !== $result && 1 === (int) $result;
	}
}
