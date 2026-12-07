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

			// An empty pattern means this event/audience is intentionally disabled.
			// Do not create a queue row that would later be retried as a delivery failure.
			if ( '' === $pattern_id ) {
				continue;
			}

			$notification_key = 'booking-event:' . absint( $event->id ) . ':user:' . absint( $recipient['user_id'] );
			$notification_id = MTAL_Notification::enqueue(
				array(
					'notification_key' => $notification_key,
					'order_id' => absint( $event->order_id ),
					'event_type' => $event->event_type,
					'recipient_type' => $recipient['recipient_type'],
					'recipient_id' => absint( $recipient['user_id'] ),
					'channel' => MTAL_Notification::CHANNEL_SMS,
					'pattern_id' => $pattern_id,
					'payload' => $variables,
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

			if ( '' === trim( (string) $record->pattern_id ) ) {
				MTAL_Notification::mark_failed(
					$record->id,
					new WP_Error( 'nias_pattern_not_configured', 'شناسه الگوی پیامک برای این رویداد و گیرنده تنظیم نشده است.' )
				);
				continue;
			}

			$decrypted_payload = MTAL_Notification_Storage::decrypt_payload( (string) $record->payload );
			$payload = is_wp_error( $decrypted_payload ) ? false : json_decode( $decrypted_payload, true );
			if ( ! is_array( $payload ) || empty( $payload ) ) {
				MTAL_Notification::mark_failed(
					$record->id,
					new WP_Error( 'notification_payload_invalid', 'پارامترهای ذخیره‌شده اعلان معتبر نیستند.' )
				);
				continue;
			}

			$mobile = MTAL_Integration::get_verified_mobile( absint( $record->recipient_id ) );
			if ( is_wp_error( $mobile ) || ! is_string( $mobile ) || ! preg_match( '/^09[0-9]{9}$/', $mobile ) ) {
				MTAL_Notification::mark_failed(
					$record->id,
					is_wp_error( $mobile ) ? $mobile : new WP_Error( 'verified_mobile_invalid', 'شماره تأییدشده گیرنده معتبر نیست.' )
				);
				continue;
			}

			// Recheck immediately before the provider call so a switch disabled
			// while this item was being prepared prevents delivery.
			if ( class_exists( 'MTAL_Booking_Lifecycle' )
				&& ! MTAL_Booking_Lifecycle::is_notification_enabled( $record->event_type ) ) {
				MTAL_Notification::mark_cancelled( $record->id );
				continue;
			}

			$result = $provider->send( (string) $record->pattern_id, $payload, $mobile );
			if ( is_wp_error( $result ) ) {
				MTAL_Notification::mark_failed( $record->id, $result );
				continue;
			}
			if ( true !== $result || ! MTAL_Notification::mark_sent( $record->id ) ) {
				// An ambiguous provider response can be retried; Nias does not
				// currently expose an idempotency key in this adapter contract.
				MTAL_Notification::mark_failed(
					$record->id,
					new WP_Error( 'notification_delivery_unconfirmed', 'نتیجه ارسال پیامک به‌طور قطعی تأیید نشد.' )
				);
			}
		}
	}
}
