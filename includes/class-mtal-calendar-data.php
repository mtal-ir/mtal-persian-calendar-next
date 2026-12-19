<?php
/**
 * Canonical read service for MTAL suite calendar state.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Calendar_Data {

	/**
	 * Return one consistent read snapshot of suite rules and active date holds.
	 *
	 * This is a read adapter only. It does not grant access, mutate calendar
	 * settings, acquire locks, or replace server-side authorization.
	 *
	 * @param int $reference_id Suite ID or linked display-post ID.
	 * @param int $exclude_order_id Optional order whose own holds are ignored.
	 * @return array|WP_Error
	 */
	public static function get_snapshot( $reference_id, $exclude_order_id = 0, $exclude_manual_booking_id = 0 ) {
		$suite_id = MTAL_Persian_Calendar::resolve_suite_id( $reference_id );
		if ( ! $suite_id ) {
			return new WP_Error( 'mtal_invalid_suite', 'سوئیت معتبر نیست.' );
		}

		$data = MTAL_Persian_Calendar::get_suite_calendar_data( $suite_id );
		if ( ! is_array( $data ) || absint( $data['suiteId'] ?? 0 ) !== $suite_id ) {
			return new WP_Error( 'mtal_calendar_data_unavailable', 'اطلاعات تقویم سوئیت در دسترس نیست.' );
		}

		$held_dates = class_exists( 'MTAL_Booking_Workflow' )
			? MTAL_Booking_Workflow::active_held_dates( $suite_id, absint( $exclude_order_id ) )
			: array();

		// Confirmed manager-created bookings are independent of WooCommerce,
		// but their occupied nights participate in the same shared calendar.
		if ( class_exists( 'MTAL_Manual_Booking_Repository' ) ) {
			$held_dates = array_merge( $held_dates, MTAL_Manual_Booking_Repository::active_suite_dates( $suite_id, absint( $exclude_manual_booking_id ) ) );
		}

		$data['suiteId'] = $suite_id;
		$data['heldDates'] = array_values( array_unique( array_filter( $held_dates, 'is_string' ) ) );

		return $data;
	}
}
