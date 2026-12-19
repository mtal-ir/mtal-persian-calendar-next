<?php
/**
 * Notification queue and delivery-state manager.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Notification {

	const STATUS_QUEUED = 'queued';
	const STATUS_PROCESSING = 'processing';
	const STATUS_SENT = 'sent';
	const STATUS_FAILED = 'failed';
	const STATUS_UNCERTAIN = 'uncertain';
	const STATUS_CANCELLED = 'cancelled';
	const STATUS_NEEDS_REVIEW = 'needs_review';
	const CHANNEL_SMS = 'sms';
	const CHANNEL_EMAIL = 'email';
	const MAX_ATTEMPTS = 5;

	public static function init() {
		add_action( 'init', array( 'MTAL_Notification_Storage', 'maybe_upgrade' ), 1 );
		add_action( 'mtal_sms_destination_revoked', array( __CLASS__, 'handle_destination_revoked' ), 10, 1 );
		add_action( 'mtal_sms_destination_reauthorized', array( __CLASS__, 'handle_destination_reauthorized' ), 10, 1 );
	}

	/**
	 * Persist one notification per event/recipient. Payload contains approved template variables and may include the reserved
	 * rendered-message snapshot. Phone numbers and identity data are forbidden.
	 *
	 * @return int|WP_Error
	 */
	public static function enqueue( $args ) {
		if ( ! is_array( $args ) ) {
			return new WP_Error( 'mtal_notification_invalid_request', 'درخواست اعلان معتبر نیست.' );
		}
		$key = isset( $args['notification_key'] ) ? sanitize_text_field( $args['notification_key'] ) : '';
		$event = isset( $args['event_type'] ) ? sanitize_key( $args['event_type'] ) : '';
		$type = isset( $args['recipient_type'] ) ? sanitize_key( $args['recipient_type'] ) : '';
		$channel = isset( $args['channel'] ) ? sanitize_key( $args['channel'] ) : '';
		$recipient_id = isset( $args['recipient_id'] ) ? absint( $args['recipient_id'] ) : 0;
		$pattern_id = isset( $args['pattern_id'] ) && is_scalar( $args['pattern_id'] ) ? sanitize_text_field( (string) $args['pattern_id'] ) : '';
		$payload = isset( $args['payload'] ) && is_array( $args['payload'] ) ? $args['payload'] : array();

		if ( '' === $key || strlen( $key ) > 191 || '' === $event || strlen( $event ) > 100
			|| ! in_array( $type, array( 'customer', 'guest_customer', 'manager', 'admin', 'system' ), true )
			|| ! in_array( $channel, array( self::CHANNEL_SMS, self::CHANNEL_EMAIL ), true )
			|| ! $recipient_id || empty( $payload ) ) {
			return new WP_Error( 'mtal_notification_invalid_request', 'مشخصات اعلان یا گیرنده معتبر نیست.' );
		}

		$existing = MTAL_Notification_Storage::get_by_key( $key );
		if ( $existing ) {
			return absint( $existing->id );
		}

		// Reject obvious personal/contact fields; the verified mobile is snapshotted at enqueue time.
		foreach ( array( 'mobile', 'phone', 'recipient', 'email', 'password', 'token' ) as $forbidden_key ) {
			if ( array_key_exists( $forbidden_key, $payload ) ) {
				return new WP_Error( 'mtal_notification_sensitive_payload', 'اطلاعات تماس یا هویتی نباید در محتوای ذخیره‌شده اعلان باشد.' );
			}
		}
		foreach ( $payload as $value ) {
			if ( ! is_scalar( $value ) ) {
				return new WP_Error( 'mtal_notification_invalid_payload', 'پارامترهای اعلان باید مقادیر ساده داشته باشند.' );
			}
		}

		$encoded_payload = wp_json_encode( $payload );
		if ( ! is_string( $encoded_payload ) || strlen( $encoded_payload ) > 20000 ) {
			return new WP_Error( 'mtal_notification_payload_too_large', 'حجم پارامترهای اعلان معتبر نیست.' );
		}
		$sms_destination_ciphertext = null;
		$sms_destination_fingerprint = '';
		if ( self::CHANNEL_SMS === $channel ) {
			$sms_destination = isset( $args['sms_destination'] ) && is_string( $args['sms_destination'] ) ? trim( $args['sms_destination'] ) : '';
			$sms_destination_ciphertext = MTAL_Notification_Storage::encrypt_sms_destination( $sms_destination );
			if ( is_wp_error( $sms_destination_ciphertext ) ) {
				return $sms_destination_ciphertext;
			}
			$sms_destination_fingerprint = MTAL_Notification_Storage::fingerprint_sms_destination( $sms_destination );
			if ( is_wp_error( $sms_destination_fingerprint ) ) {
				return $sms_destination_fingerprint;
			}
		}

		$destination_lock_acquired = false;
		if ( self::CHANNEL_SMS === $channel ) {
			if ( ! MTAL_Notification_Storage::acquire_destination_lock( $sms_destination_fingerprint ) ) {
				return new WP_Error( 'notification_destination_busy', 'مقصد پیامک هم‌زمان در حال پردازش است؛ ثبت اعلان را دوباره بررسی کنید.' );
			}
			$destination_lock_acquired = true;
		}
		try {
			if ( self::CHANNEL_SMS === $channel && MTAL_Notification_Storage::is_sms_destination_revoked( $sms_destination_fingerprint ) ) {
				return new WP_Error( 'notification_destination_revoked', 'این مقصد پیامک قبلاً لغو شده و برای استفاده دوباره به رضایت/مجوز صریح نیاز دارد.' );
			}

		$encrypted_payload = MTAL_Notification_Storage::encrypt_payload( $encoded_payload );
		if ( is_wp_error( $encrypted_payload ) ) {
			return $encrypted_payload;
		}


		$now = current_time( 'mysql', true );
		$data = array(
			'notification_key' => $key,
			'order_id' => isset( $args['order_id'] ) ? absint( $args['order_id'] ) : 0,
			'event_type' => $event,
			'recipient_type' => $type,
			'recipient_id' => $recipient_id,
			'channel' => $channel,
			'pattern_id' => $pattern_id,
			'payload' => $encrypted_payload,
			'sms_destination_ciphertext' => $sms_destination_ciphertext,
			'sms_destination_fingerprint' => $sms_destination_fingerprint,
			'status' => self::STATUS_QUEUED,
			'attempts' => 0,
			'available_at' => isset( $args['available_at'] ) && is_string( $args['available_at'] ) ? sanitize_text_field( $args['available_at'] ) : $now,
			'last_error' => '',
			'created_at' => $now,
			'updated_at' => $now,
		);
		$inserted = MTAL_Notification_Storage::insert( $data );
		if ( false !== $inserted ) {
			if ( self::CHANNEL_SMS === $channel && class_exists( 'MTAL_SMS_Log_Storage' ) ) {
				MTAL_SMS_Log_Storage::record( array(
					'notification_id' => $inserted,
					'order_id' => isset( $args['order_id'] ) ? absint( $args['order_id'] ) : 0,
					'event_type' => 'notification_created',
					'recipient_type' => $type,
					'notification_status' => self::STATUS_QUEUED,
				) );
			}
			return $inserted;
		}
		$existing = MTAL_Notification_Storage::get_by_key( $key );
		return $existing ? absint( $existing->id ) : new WP_Error( 'mtal_notification_storage_error', 'ثبت اعلان در پایگاه داده انجام نشد.' );
		} finally {
			if ( $destination_lock_acquired ) {
				MTAL_Notification_Storage::release_destination_lock( $sms_destination_fingerprint );
			}
		}
	}

	/**
	 * Stop unsent SMS notifications when a destination is explicitly revoked.
	 * The raw number is used only to calculate a keyed fingerprint and is never logged.
	 *
	 * @param string $mobile Normalized revoked destination.
	 * @return int|WP_Error Number of stopped notifications or an error.
	 */
	public static function handle_destination_revoked( $mobile ) {
		return self::revoke_sms_destination( $mobile );
	}

	public static function handle_destination_reauthorized( $mobile ) {
		return self::restore_sms_destination( $mobile );
	}

	public static function revoke_sms_destination( $mobile ) {
		$fingerprint = MTAL_Notification_Storage::fingerprint_sms_destination( $mobile );
		if ( is_wp_error( $fingerprint ) ) {
			return $fingerprint;
		}
		if ( ! MTAL_Notification_Storage::acquire_destination_lock( $fingerprint ) ) {
			return new WP_Error( 'notification_destination_busy', 'مقصد پیامک هم‌زمان در حال پردازش است؛ ابطال را دوباره بررسی کنید.' );
		}
		try {
			if ( ! MTAL_Notification_Storage::add_sms_destination_revocation( $fingerprint ) ) {
				return new WP_Error( 'notification_destination_revoke_failed', 'ثبت ابطال مقصد پیامک انجام نشد.' );
			}
			$result = MTAL_Notification_Storage::cancel_unsent_for_fingerprint( $fingerprint );
			return false === $result ? new WP_Error( 'notification_destination_revoke_failed', 'توقف پیامک‌های صف‌شده برای مقصد لغوشده انجام نشد.' ) : (int) $result;
		} finally {
			MTAL_Notification_Storage::release_destination_lock( $fingerprint );
		}
	}

	/** Re-authorize a destination for future notifications only; cancelled rows stay cancelled. */
	public static function restore_sms_destination( $mobile ) {
		$fingerprint = MTAL_Notification_Storage::fingerprint_sms_destination( $mobile );
		if ( is_wp_error( $fingerprint ) ) {
			return $fingerprint;
		}
		if ( ! MTAL_Notification_Storage::acquire_destination_lock( $fingerprint ) ) {
			return new WP_Error( 'notification_destination_busy', 'مقصد پیامک هم‌زمان در حال پردازش است؛ مجوزدهی را دوباره بررسی کنید.' );
		}
		try {
			return MTAL_Notification_Storage::clear_sms_destination_revocation( $fingerprint );
		} finally {
			MTAL_Notification_Storage::release_destination_lock( $fingerprint );
		}
	}

	public static function get( $notification_id ) {
		return MTAL_Notification_Storage::get( $notification_id );
	}

	public static function mark_processing( $notification_id ) {
		return MTAL_Notification_Storage::claim( $notification_id );
	}

	public static function mark_sent( $notification_id, $provider_data = array() ) {
		global $wpdb;
		$table = MTAL_Notification_Storage::table_name();
		$data = array(
			'status' => self::STATUS_SENT,
			'last_error' => '',
			'updated_at' => current_time( 'mysql', true ),
		);
		if ( is_array( $provider_data ) ) {
			if ( isset( $provider_data['provider_message_id'] ) && is_scalar( $provider_data['provider_message_id'] ) ) {
				$data['provider_message_id'] = sanitize_text_field( (string) $provider_data['provider_message_id'] );
			}
			if ( isset( $provider_data['provider_ret_status'] ) && is_numeric( $provider_data['provider_ret_status'] ) ) {
				$data['provider_ret_status'] = (int) $provider_data['provider_ret_status'];
			}
			if ( isset( $provider_data['provider_ret_message'] ) && is_scalar( $provider_data['provider_ret_message'] ) ) {
				$data['provider_ret_message'] = sanitize_text_field( (string) $provider_data['provider_ret_message'] );
			}
		}
		$before = self::get( $notification_id );
		$result = $wpdb->update( $table, $data, array( 'id' => absint( $notification_id ), 'status' => self::STATUS_PROCESSING ) );
		$success = 1 === (int) $result;
		if ( $success && $before && self::CHANNEL_SMS === $before->channel && class_exists( 'MTAL_SMS_Log_Storage' ) ) {
			MTAL_SMS_Log_Storage::record( array(
				'notification_id' => $before->id,
				'order_id' => $before->order_id,
				'event_type' => 'provider_accepted',
				'recipient_type' => $before->recipient_type,
				'notification_status' => self::STATUS_SENT,
				'provider_message_id' => isset( $data['provider_message_id'] ) ? $data['provider_message_id'] : '',
				'provider_ret_status' => isset( $data['provider_ret_status'] ) ? $data['provider_ret_status'] : null,
				'provider_ret_message' => isset( $data['provider_ret_message'] ) ? $data['provider_ret_message'] : '',
			) );
		}
		return $success;
	}

	/**
	 * Store a bounded, privacy-filtered error. Retry is opt-in at the call site.
	 */
	public static function mark_failed( $notification_id, $error, $retryable = true ) {
		$record = self::get( $notification_id );
		if ( ! $record || self::STATUS_PROCESSING !== $record->status ) {
			return false;
		}
		$code = is_wp_error( $error ) ? sanitize_key( $error->get_error_code() ) : 'delivery_failed';
		$message = is_wp_error( $error ) ? $error->get_error_message() : (string) $error;
		$message = sanitize_textarea_field( $message );
		$message = preg_replace( '/(?<!\\d)(?:\\+98|0098|98)?0?9\\d{9}(?!\\d)/u', '[شماره حذف شد]', $message );
		$message = '[' . $code . '] ' . $message;
		$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 1000 ) : substr( $message, 0, 1000 );

		$attempts = absint( $record->attempts );
		$available_at = '9999-12-31 23:59:59';
		if ( $retryable && $attempts < self::MAX_ATTEMPTS ) {
			$delay = min( 6 * HOUR_IN_SECONDS, 60 * ( 2 ** max( 0, $attempts - 1 ) ) );
			$available_at = gmdate( 'Y-m-d H:i:s', time() + $delay );
		}
		return self::update_processing_record( $notification_id, self::STATUS_FAILED, $message, $available_at );
	}

	/** Stop automatic retries when the provider may already have accepted the SMS. */
	public static function mark_uncertain( $notification_id, $error ) {
		$record = self::get( $notification_id );
		if ( ! $record || self::STATUS_PROCESSING !== $record->status ) {
			return false;
		}
		$code = is_wp_error( $error ) ? sanitize_key( $error->get_error_code() ) : 'delivery_outcome_unknown';
		$message = is_wp_error( $error ) ? $error->get_error_message() : (string) $error;
		$message = sanitize_textarea_field( $message );
		$message = preg_replace( '/(?<!\\d)(?:\\+98|0098|98)?0?9\\d{9}(?!\\d)/u', '[شماره حذف شد]', $message );
		$message = '[' . $code . '] ' . $message;
		$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 1000 ) : substr( $message, 0, 1000 );
		return self::update_processing_record( $notification_id, self::STATUS_UNCERTAIN, $message, '9999-12-31 23:59:59' );
	}

	public static function mark_cancelled( $notification_id ) {
		$record = self::get( $notification_id );
		if ( ! $record || ! in_array( $record->status, array( self::STATUS_QUEUED, self::STATUS_FAILED, self::STATUS_PROCESSING ), true ) ) {
			return false;
		}
		return self::update_processing_record( $notification_id, self::STATUS_CANCELLED, '', null, true );
	}

	private static function update_processing_record( $notification_id, $status, $error, $available_at, $allow_unclaimed = false ) {
		global $wpdb;
		$table = MTAL_Notification_Storage::table_name();
		$where_status = $allow_unclaimed ? "status IN ('queued','failed','processing')" : "status = 'processing'";
		$sql = "UPDATE {$table} SET status = %s, last_error = %s, updated_at = %s";
		$args = array( $status, $error, current_time( 'mysql', true ) );
		if ( null !== $available_at ) {
			$sql .= ", available_at = %s";
			$args[] = $available_at;
		}
		$sql .= " WHERE id = %d AND {$where_status}";
		$args[] = absint( $notification_id );
		$result = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		$success = 1 === (int) $result;
		if ( $success && class_exists( 'MTAL_SMS_Log_Storage' ) ) {
			$record = self::get( $notification_id );
			if ( $record && self::CHANNEL_SMS === $record->channel ) {
				$event_type = self::STATUS_FAILED === $status ? 'provider_failed' : ( self::STATUS_UNCERTAIN === $status ? 'notification_uncertain' : 'notification_cancelled' );
				$error_code = '';
				$error_message = '';
				if ( '' !== (string) $error ) {
					if ( preg_match( '/^\\[([^\\]]+)\\]\\s*(.*)$/us', (string) $error, $matches ) ) {
						$error_code = sanitize_key( $matches[1] );
						$error_message = $matches[2];
					} else {
						$error_message = (string) $error;
					}
				}
				MTAL_SMS_Log_Storage::record( array(
					'notification_id' => $record->id,
					'order_id' => $record->order_id,
					'event_type' => $event_type,
					'recipient_type' => $record->recipient_type,
					'notification_status' => $status,
					'error_code' => $error_code,
					'error_message' => $error_message,
				) );
			}
		}
		return $success;
	}
}
