<?php
/**
 * Durable bridge between booking events, recipient resolution and SMS delivery.
 *
 * Actual provider delivery is disabled unless the explicit site option is
 * enabled. Queue construction and dry-run inspection remain available.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Notification_Worker {

	const CRON_HOOK = 'mtal_booking_notification_worker';
	const CRON_SCHEDULE = 'mtal_booking_every_minute';
	const ENABLE_OPTION = 'mtal_booking_sms_enabled';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedule' ) );
		add_action( 'init', array( __CLASS__, 'schedule_worker' ), 20 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
	}

	public static function add_cron_schedule( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display' => 'MTAL Booking notification worker (1 minute)',
		);
		return $schedules;
	}

	public static function schedule_worker() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Process event outbox and delivery queue. No booking transaction is blocked.
	 */
	public static function run() {
		if ( ! class_exists( 'MTAL_Booking_Event_Dispatcher' ) || ! class_exists( 'MTAL_Notification_Storage' ) ) {
			return;
		}
		// Pause event fan-out and delivery until key configuration and the
		// versioned ciphertext migration have both completed successfully.
		if ( ! MTAL_Notification_Storage::is_security_ready() ) {
			return;
		}

		MTAL_Booking_Event_Dispatcher::recover_stale_events();
		MTAL_Notification_Storage::recover_stale();

		$events = MTAL_Booking_Event_Dispatcher::get_due_events( 25 );
		foreach ( $events as $candidate ) {
			$event = MTAL_Booking_Event_Dispatcher::claim_event( $candidate->id );
			if ( $event ) {
				self::process_event( $event );
			}
		}

		// Sending remains opt-in and disabled by default; event-to-notification
		// fan-out and queue persistence can be verified without a real SMS.
		if ( 'yes' !== get_option( self::ENABLE_OPTION, 'no' ) ) {
			return;
		}
		self::deliver_due_notifications( 25 );
	}

	private static function process_event( $event ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $event->order_id ) ) : false;
		if ( ! $order ) {
			MTAL_Booking_Event_Dispatcher::fail_event( $event->id, new WP_Error( 'booking_order_missing', 'سفارش رویداد پیدا نشد.' ) );
			return;
		}

		// Global lifecycle switches suppress SMS fan-out only. The lifecycle
		// event itself has already occurred and remains recorded independently.
		if ( class_exists( 'MTAL_Booking_Lifecycle' )
			&& ! MTAL_Booking_Lifecycle::is_notification_enabled( $event->event_type ) ) {
			MTAL_Booking_Event_Dispatcher::complete_event( $event->id, 'SMS notification disabled by global lifecycle settings.' );
			return;
		}

		$resolved = MTAL_Booking_Recipient_Resolver::resolve( $order, $event->event_type );
		if ( is_wp_error( $resolved ) ) {
			MTAL_Booking_Event_Dispatcher::fail_event( $event->id, $resolved );
			return;
		}

		$variables = MTAL_Booking_Variable_Builder::build( $order, $event->event_type, $event->created_at );
		if ( is_wp_error( $variables ) ) {
			MTAL_Booking_Event_Dispatcher::fail_event( $event->id, $variables );
			return;
		}

		$enqueue_failed = false;
		$recipient_warnings = array();
		if ( ! empty( $resolved['errors'] ) ) {
			foreach ( $resolved['errors'] as $recipient_error ) {
				if ( ! empty( $recipient_error['code'] ) ) {
					$recipient_warnings[] = sanitize_key( $recipient_error['code'] );
				}
			}
		}
		foreach ( $resolved['recipients'] as $recipient ) {
			$pattern_id = apply_filters(
				'mtal_booking_notification_pattern_id',
				'',
				$event->event_type,
				$recipient['recipient_type'],
				$order
			);
			$pattern_id = is_scalar( $pattern_id ) ? trim( (string) $pattern_id ) : '';
			$message_template = class_exists( 'MTAL_Booking_Notification_Settings' )
				? MTAL_Booking_Notification_Settings::get_message_text( $event->event_type, $recipient['recipient_type'] )
				: '';
			$message_text = '';
			if ( '' !== $message_template ) {
				$message_text = self::render_message_template( $message_template, $variables );
				if ( is_wp_error( $message_text ) ) {
					$recipient_warnings[] = 'template_variable_invalid';
					continue;
				}
			}

			// Queue only an enabled audience with either a direct-text template
			// or a configured pattern fallback.
			if ( '' === $pattern_id && '' === $message_text ) {
				continue;
			}

			$queue_payload = $variables;
			if ( '' !== $message_text ) {
				// This rendered snapshot is encrypted with the rest of the payload,
				// so later template edits cannot alter already queued notifications.
				$queue_payload['_mtal_message_text'] = $message_text;
			}

			$notification_key = 'booking-event:' . absint( $event->id ) . ':' . sanitize_key( $recipient['recipient_type'] ) . ':' . absint( $recipient['recipient_id'] );
			$notification_id = MTAL_Notification::enqueue(
				array(
					'notification_key' => $notification_key,
					'order_id' => absint( $event->order_id ),
					'event_type' => $event->event_type,
					'recipient_type' => $recipient['recipient_type'],
					'recipient_id' => absint( $recipient['recipient_id'] ),
					'sms_destination' => $recipient['mobile'],
					'channel' => MTAL_Notification::CHANNEL_SMS,
					'pattern_id' => $pattern_id,
					'payload' => $queue_payload,
				)
			);
			if ( is_wp_error( $notification_id ) ) {
				$enqueue_failed = true;
			}
		}

		// Missing verified numbers are deliberately not replaced by billing_phone.
		// They are reflected in the event log but do not block valid recipients.
		if ( $enqueue_failed ) {
			MTAL_Booking_Event_Dispatcher::fail_event(
				$event->id,
				new WP_Error( 'notification_enqueue_partial_failure', 'ثبت یک یا چند اعلان گیرنده انجام نشد.' )
			);
			return;
		}
		$warning = empty( $recipient_warnings )
			? ''
			: 'Some recipients were skipped: ' . implode( ', ', array_unique( $recipient_warnings ) );
		MTAL_Booking_Event_Dispatcher::complete_event( $event->id, $warning );
	}

	/**
	 * Replace only known MTAL variable tokens in a saved message template.
	 * Unknown or unavailable variables fail closed instead of leaking tokens.
	 *
	 * @param string $template Message template.
	 * @param array  $variables Prepared variables.
	 * @return string|WP_Error
	 */
	private static function render_message_template( $template, $variables ) {
		$unknown = array();
		preg_match_all( '/\\{([a-zA-Z0-9_]+)\\}/', $template, $matches );
		foreach ( array_unique( $matches[1] ) as $key ) {
			if ( ! array_key_exists( $key, $variables ) ) {
				$unknown[] = $key;
			}
		}
		if ( ! empty( $unknown ) ) {
			return new WP_Error( 'mtal_sms_template_variable_unknown', 'متغیر نامعتبر یا ناموجود در متن پیامک: ' . implode( ', ', $unknown ) );
		}
		$replace = array();
		foreach ( $variables as $key => $value ) {
			$replace[ '{' . $key . '}' ] = (string) $value;
		}
		$rendered = strtr( $template, $replace );
		$rendered = trim( preg_replace( '/[ \\t]+/u', ' ', $rendered ) );
		if ( '' === $rendered || strlen( $rendered ) > 4000 ) {
			return new WP_Error( 'mtal_sms_template_invalid_length', 'متن نهایی پیامک خالی یا بیش از اندازه مجاز است.' );
		}
		return $rendered;
	}

	private static function deliver_due_notifications( $limit ) {
		$provider = MTAL_Integration::get_sms_provider();
		if ( is_wp_error( $provider ) || ! $provider->is_available() ) {
			return;
		}

		$ids = MTAL_Notification_Storage::get_due_ids( $limit );
		foreach ( $ids as $notification_id ) {
			$pending = MTAL_Notification::get( $notification_id );
			if ( ! $pending ) {
				continue;
			}
			if ( class_exists( 'MTAL_Booking_Lifecycle' )
				&& ! MTAL_Booking_Lifecycle::is_notification_enabled( $pending->event_type ) ) {
				MTAL_Notification::mark_cancelled( $notification_id );
				continue;
			}
			$record = MTAL_Notification::mark_processing( $notification_id );
			if ( ! $record ) {
				continue;
			}
			if ( 'sms' === $record->channel && class_exists( 'MTAL_SMS_Log_Storage' ) ) {
				MTAL_SMS_Log_Storage::record( array(
					'notification_id' => $record->id,
					'order_id' => $record->order_id,
					'event_type' => 'processing_started',
					'recipient_type' => $record->recipient_type,
					'notification_status' => 'processing',
				) );
			}

			$decrypted_payload = MTAL_Notification_Storage::decrypt_payload( (string) $record->payload );
			$payload = is_wp_error( $decrypted_payload ) ? false : json_decode( $decrypted_payload, true );
			if ( ! is_array( $payload ) || empty( $payload ) ) {
				MTAL_Notification::mark_failed(
					$record->id,
					new WP_Error( 'notification_payload_invalid', 'پارامترهای ذخیره‌شده اعلان معتبر نیستند.' ),
					false
				);
				continue;
			}

			$fingerprint = (string) $record->sms_destination_fingerprint;
			$mobile = MTAL_Notification_Storage::decrypt_sms_destination( (string) $record->sms_destination_ciphertext );
			if ( is_wp_error( $mobile ) || ! preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
				MTAL_Notification::mark_failed(
					$record->id,
					is_wp_error( $mobile ) ? $mobile : new WP_Error( 'notification_destination_snapshot_missing', 'Snapshot مقصد پیامک موجود یا معتبر نیست.' ),
					false
				);
				continue;
			}

			// The same destination-scoped lock serializes delivery against explicit
			// revocation. A revoked item is cancelled before the provider is called.
			if ( ! MTAL_Notification_Storage::acquire_destination_lock( $fingerprint ) ) {
				MTAL_Notification::mark_failed( $record->id, new WP_Error( 'notification_destination_busy', 'قفل مقصد پیامک در دسترس نیست.' ), true );
				continue;
			}
			try {
				$fresh_record = MTAL_Notification::get( $record->id );
				if ( ! $fresh_record || MTAL_Notification::STATUS_PROCESSING !== $fresh_record->status
					|| ! hash_equals( $fingerprint, (string) $fresh_record->sms_destination_fingerprint ) ) {
					continue;
				}
				if ( MTAL_Notification_Storage::is_sms_destination_revoked( $fingerprint ) ) {
					MTAL_Notification::mark_cancelled( $record->id );
					continue;
				}
				if ( class_exists( 'MTAL_Booking_Lifecycle' )
					&& ! MTAL_Booking_Lifecycle::is_notification_enabled( $fresh_record->event_type ) ) {
					MTAL_Notification::mark_cancelled( $fresh_record->id );
					continue;
				}

				$message_text = isset( $payload['_mtal_message_text'] ) && is_string( $payload['_mtal_message_text'] )
					? $payload['_mtal_message_text']
					: '';
				unset( $payload['_mtal_message_text'] );
				if ( '' !== $message_text && is_callable( array( $provider, 'supports_text' ) )
					&& $provider->supports_text() && is_callable( array( $provider, 'send_text' ) ) ) {
					$result = $provider->send_text( $message_text, $mobile );
				} elseif ( '' !== trim( (string) $fresh_record->pattern_id ) ) {
					$result = $provider->send( (string) $fresh_record->pattern_id, $payload, $mobile );
				} else {
					$result = new WP_Error( 'mtal_sms_no_delivery_method', 'درگاه فعال از ارسال متن آزاد پشتیبانی نمی‌کند و الگوی جایگزین نیز تنظیم نشده است.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
				}
				if ( is_wp_error( $result ) ) {
					$error_data = $result->get_error_data();
					$delivery_state = is_array( $error_data ) && isset( $error_data['delivery_state'] )
						? sanitize_key( $error_data['delivery_state'] )
						: 'unknown';
					if ( 'unknown' === $delivery_state ) {
						MTAL_Notification::mark_uncertain( $record->id, $result );
					} elseif ( 'rejected' === $delivery_state ) {
						MTAL_Notification::mark_failed( $record->id, $result, false );
					} else {
						$retryable = is_array( $error_data ) && ! empty( $error_data['retryable'] );
						MTAL_Notification::mark_failed( $record->id, $result, $retryable );
					}
					continue;
				}
				$provider_data = array();
				if ( is_array( $result )
					&& isset( $result['provider_message_id'], $result['provider_ret_status'] )
					&& is_scalar( $result['provider_message_id'] )
					&& '' !== trim( (string) $result['provider_message_id'] )
					&& is_numeric( $result['provider_ret_status'] )
					&& 1 === (int) $result['provider_ret_status'] ) {
					$provider_data = $result;
				} elseif ( true !== $result ) {
					MTAL_Notification::mark_uncertain(
						$record->id,
						new WP_Error( 'notification_delivery_unconfirmed', 'نتیجه ارسال پیامک به‌طور قطعی تأیید نشد.' )
					);
					continue;
				}
				if ( ! MTAL_Notification::mark_sent( $record->id, $provider_data ) ) {
					MTAL_Notification::mark_uncertain(
						$record->id,
						new WP_Error( 'notification_state_update_failed', 'پیامیتو درخواست را پذیرفت اما ثبت وضعیت محلی انجام نشد؛ نتیجه نیازمند بررسی است.' )
					);
				}
			} finally {
				MTAL_Notification_Storage::release_destination_lock( $fingerprint );
			}
		}
	}
}
