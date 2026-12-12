<?php
/**
 * Resolve verified SMS recipients for MTAL booking events.
 *
 * Phone numbers are resolved at runtime and are never persisted by this class.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Recipient_Resolver {

	/**
	 * Define the audiences for each booking event.
	 *
	 * @return array<string,string[]>
	 */
	private static function get_event_audiences() {
		return array(
			'mtal_booking_created' => array( 'customer', 'managers' ),
			'mtal_booking_approved' => array( 'customer', 'managers' ),
			'mtal_booking_rejected' => array( 'customer', 'managers' ),
			'mtal_booking_payment_confirmed' => array( 'customer', 'managers' ),
			'mtal_booking_delta_payment' => array( 'customer', 'managers' ),
			'mtal_booking_checkin' => array( 'customer', 'managers' ),
			'mtal_booking_checkout' => array( 'customer', 'managers' ),
			'mtal_booking_review_invitation' => array( 'customer', 'managers' ),
			'mtal_booking_review_reminder_3' => array( 'customer', 'managers' ),
			'mtal_booking_review_reminder_7' => array( 'customer', 'managers' ),
			'mtal_booking_cancelled_by_guest' => array( 'customer', 'managers' ),
			'mtal_booking_cancelled_by_manager' => array( 'customer', 'managers' ),
		);
	}

	/**
	 * Resolve recipients for one booking event.
	 *
	 * A failure to resolve one manager never prevents other managers from
	 * being returned. Only the verified identity-provider number is accepted;
	 * WooCommerce billing_phone is intentionally never used as a fallback.
	 *
	 * @param WC_Order|int $order      Booking order or ID.
	 * @param string       $event_type Domain event identifier.
	 * @return array|WP_Error
	 */
	public static function resolve( $order, $event_type ) {
		if ( is_numeric( $order ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order ) ) : false;
		}
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mtal_recipient_invalid_order', 'سفارش رزرو معتبر نیست.' );
		}

		$event_type = sanitize_key( $event_type );
		$audiences = self::get_event_audiences();
		if ( ! isset( $audiences[ $event_type ] ) ) {
			return new WP_Error( 'mtal_recipient_unknown_event', 'نوع رویداد برای تعیین گیرندگان شناخته‌شده نیست.' );
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_recipient_invalid_suite', 'سوئیت معتبر برای این سفارش پیدا نشد.' );
		}

		if ( ! class_exists( 'MTAL_Integration' ) ) {
			return new WP_Error( 'mtal_recipient_identity_unavailable', 'سرویس هویت برای دریافت شماره‌های تأییدشده در دسترس نیست.' );
		}

		$recipients = array();
		$errors = array();
		$seen_users = array();

		if ( in_array( 'customer', $audiences[ $event_type ], true ) ) {
			$customer_id = absint( $order->get_customer_id() );
			if ( ! $customer_id ) {
				$errors[] = array(
					'recipient_type' => 'customer',
					'user_id'        => 0,
					'code'           => 'customer_account_missing',
				);
			} else {
				self::append_recipient( $customer_id, 'customer', $recipients, $errors, $seen_users );
			}
		}

		if ( in_array( 'managers', $audiences[ $event_type ], true ) ) {
			$manager_ids = MTAL_Suite_Registry::get_manager_ids( $suite_id );
			foreach ( $manager_ids as $manager_id ) {
				$manager_id = absint( $manager_id );
				if ( ! $manager_id || isset( $seen_users[ $manager_id ] ) ) {
					continue;
				}

				$user = get_userdata( $manager_id );
				if ( ! $user ) {
					$errors[] = array(
						'recipient_type' => 'manager',
						'user_id'        => $manager_id,
						'code'           => 'manager_account_missing',
					);
					continue;
				}

				// Site administrators must not receive accommodation-manager SMS.
			if ( user_can( $user, 'manage_options' ) ) {
					continue;
				}

				self::append_recipient( $manager_id, 'manager', $recipients, $errors, $seen_users );
			}
		}

		return array(
			'recipients' => $recipients,
			'errors'     => $errors,
		);
	}

	/**
	 * Append one recipient after resolving their verified mobile.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $type        customer|manager.
	 * @param array  $recipients  Resolved recipients (by reference).
	 * @param array  $errors      Non-fatal resolution errors (by reference).
	 * @param array  $seen_users  Already handled users (by reference).
	 * @return void
	 */
	private static function append_recipient( $user_id, $type, &$recipients, &$errors, &$seen_users ) {
		$user_id = absint( $user_id );
		$seen_users[ $user_id ] = true;

		$mobile = MTAL_Integration::get_verified_mobile( $user_id );
		if ( is_wp_error( $mobile ) || ! is_string( $mobile ) || ! preg_match( '/^09[0-9]{9}$/', $mobile ) ) {
			$errors[] = array(
				'recipient_type' => $type,
				'user_id'        => $user_id,
				'code'           => is_wp_error( $mobile ) ? sanitize_key( $mobile->get_error_code() ) : 'verified_mobile_invalid',
			);
			return;
		}

		$recipients[] = array(
			'user_id'        => $user_id,
			'recipient_type' => $type,
			'mobile'         => $mobile,
		);
	}
}
