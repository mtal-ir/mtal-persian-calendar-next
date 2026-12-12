<?php
/**
 * Per-suite fixed-amount periodic discount campaigns.
 *
 * Campaign definitions belong to an independent MTAL suite. This class owns
 * storage, validation and deterministic per-night campaign selection.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Periodic_Discount {

	const META_KEY    = '_mtal_periodic_discount_campaigns';
	const DATA_VERSION = 1;

	/**
	 * Return normalized campaigns for one independent suite.
	 *
	 * @param int $suite_id Suite ID.
	 * @return array
	 */
	public static function get_campaigns( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! self::is_valid_suite( $suite_id ) ) {
			return array();
		}

		$campaigns = get_post_meta( $suite_id, self::META_KEY, true );
		$normalized = self::normalize_campaigns( $campaigns );
		return is_wp_error( $normalized ) ? array() : $normalized;
	}

	/**
	 * Replace a suite's campaigns after checking the existing suite ACL.
	 *
	 * @param int   $suite_id  Suite ID.
	 * @param array $campaigns Campaign definitions.
	 * @return bool|WP_Error
	 */
	public static function save_campaigns( $suite_id, $campaigns ) {
		$suite_id = absint( $suite_id );
		if ( ! self::is_valid_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_invalid_periodic_discount_suite', 'سوئیت انتخاب‌شده معتبر نیست.' );
		}

		if ( ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_forbidden_periodic_discount_suite', 'شما اجازه مدیریت تخفیف این سوئیت را ندارید.' );
		}

		if ( ! is_array( $campaigns ) ) {
			return new WP_Error( 'mtal_invalid_periodic_campaigns', 'ساختار کمپین‌های تخفیف معتبر نیست.' );
		}

		$normalized = self::normalize_campaigns( $campaigns );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		if ( ! class_exists( 'MTAL_Calendar_Lock' ) ) {
			return new WP_Error( 'mtal_discount_lock_unavailable', 'قفل مشترک تقویم در دسترس نیست؛ کمپین ذخیره نشد.' );
		}
		$suite_lock = false;
		if ( ! MTAL_Calendar_Lock::is_suite_held_by_current_connection( $suite_id ) ) {
			$suite_lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
			if ( is_wp_error( $suite_lock ) ) {
				return $suite_lock;
			}
		}

		try {
			if ( empty( $normalized ) ) {
				delete_post_meta( $suite_id, self::META_KEY );
			} else {
				update_post_meta( $suite_id, self::META_KEY, $normalized );
			}
		} finally {
			if ( $suite_lock ) {
				MTAL_Calendar_Lock::release_suite( $suite_lock );
			}
		}

		return true;
	}

	/**
	 * Select the highest-value active campaign covering a Jalali stay night.
	 * When amounts tie, the oldest campaign wins; ID is a stable final tie-break.
	 *
	 * @param int    $suite_id Suite ID.
	 * @param string $date     Jalali date (YYYY/MM/DD).
	 * @return array|null
	 */
	public static function get_applicable_campaign( $suite_id, $date ) {
		$normalized_date = self::normalize_date( $date );
		if ( ! $normalized_date ) {
			return null;
		}

		$selected = null;
		foreach ( self::get_campaigns( $suite_id ) as $campaign ) {
			if ( empty( $campaign['enabled'] ) ) {
				continue;
			}
			$campaign_start = self::normalize_date( $campaign['start_date'] );
			$campaign_end = self::normalize_date( $campaign['end_date'] );
			if ( ! $campaign_start || ! $campaign_end
				|| $normalized_date['jdn'] < $campaign_start['jdn']
				|| $normalized_date['jdn'] > $campaign_end['jdn'] ) {
				continue;
			}

			if ( null === $selected
				|| $campaign['amount_per_night'] > $selected['amount_per_night']
				|| ( $campaign['amount_per_night'] === $selected['amount_per_night']
					&& ( $campaign['created_at'] < $selected['created_at']
						|| ( $campaign['created_at'] === $selected['created_at'] && strcmp( $campaign['id'], $selected['id'] ) < 0 ) ) ) ) {
				$selected = $campaign;
			}
		}

		if ( null === $selected ) {
			return null;
		}

		return $selected;
	}

	/**
	 * Validate and normalize all campaign records.
	 *
	 * @param mixed $campaigns Raw records.
	 * @return array|WP_Error
	 */
	private static function normalize_campaigns( $campaigns ) {
		if ( ! is_array( $campaigns ) ) {
			if ( empty( $campaigns ) ) {
				return array();
			}
			return new WP_Error( 'mtal_invalid_periodic_campaigns', 'ساختار کمپین‌های تخفیف معتبر نیست.' );
		}

		$normalized = array();
		$seen_ids = array();
		foreach ( $campaigns as $campaign ) {
			if ( ! is_array( $campaign ) ) {
				return new WP_Error( 'mtal_invalid_periodic_campaign', 'اطلاعات یکی از کمپین‌ها معتبر نیست.' );
			}

			$id = isset( $campaign['id'] ) && is_scalar( $campaign['id'] )
				? sanitize_key( (string) $campaign['id'] )
				: '';
			$title = isset( $campaign['title'] ) && is_scalar( $campaign['title'] )
				? sanitize_text_field( (string) $campaign['title'] )
				: '';
			$start = isset( $campaign['start_date'] ) && is_scalar( $campaign['start_date'] )
				? self::normalize_date( (string) $campaign['start_date'] )
				: false;
			$end = isset( $campaign['end_date'] ) && is_scalar( $campaign['end_date'] )
				? self::normalize_date( (string) $campaign['end_date'] )
				: false;
			$amount_raw = isset( $campaign['amount_per_night'] ) ? $campaign['amount_per_night'] : null;
			$amount = is_numeric( $amount_raw ) ? (float) $amount_raw : 0;
			$enabled = ! array_key_exists( 'enabled', $campaign ) || (bool) $campaign['enabled'];

			if ( '' === $id || isset( $seen_ids[ $id ] ) || '' === $title || ! $start || ! $end
				|| $end['jdn'] < $start['jdn'] || $amount <= 0 || floor( $amount ) !== $amount ) {
				return new WP_Error( 'mtal_invalid_periodic_campaign_values', 'عنوان، شناسه، بازه تاریخ یا مبلغ یکی از کمپین‌ها معتبر نیست.' );
			}

			$created_at = isset( $campaign['created_at'] ) ? absint( $campaign['created_at'] ) : 0;
			$updated_at = isset( $campaign['updated_at'] ) ? absint( $campaign['updated_at'] ) : 0;
			if ( ! $created_at ) {
				$created_at = time();
			}
			if ( ! $updated_at ) {
				$updated_at = $created_at;
			}

			$normalized[] = array(
				'id'               => $id,
				'title'            => $title,
				'start_date'       => $start['slash'],
				'end_date'         => $end['slash'],
				'amount_per_night' => (int) $amount,
				'enabled'          => $enabled,
				'created_at'       => $created_at,
				'updated_at'       => $updated_at,
				'_start_jdn'       => $start['jdn'],
				'_end_jdn'         => $end['jdn'],
			);
			$seen_ids[ $id ] = true;
		}

		usort(
			$normalized,
			static function ( $left, $right ) {
				if ( $left['created_at'] === $right['created_at'] ) {
					return strcmp( $left['id'], $right['id'] );
				}
				return $left['created_at'] <=> $right['created_at'];
			}
		);

		foreach ( $normalized as &$campaign ) {
			unset( $campaign['_start_jdn'], $campaign['_end_jdn'] );
		}
		unset( $campaign );

		return $normalized;
	}

	/**
	 * Normalize a valid Jalali date using the booking calendar's own converter.
	 *
	 * @param string $date Date string.
	 * @return array|false
	 */
	private static function normalize_date( $date ) {
		if ( ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			return false;
		}
		$normalized = MTAL_Persian_Calendar::normalize_booking_date( $date );
		if ( ! is_array( $normalized ) || empty( $normalized['jdn'] ) ) {
			return false;
		}
		return array(
			'slash' => $normalized['slash'],
			'jdn'   => (int) $normalized['jdn'],
		);
	}

	/**
	 * Confirm the supplied ID is an independent MTAL suite.
	 *
	 * @param int $suite_id Suite ID.
	 * @return bool
	 */
	private static function is_valid_suite( $suite_id ) {
		return $suite_id > 0
			&& class_exists( 'MTAL_Suite_Registry' )
			&& MTAL_Suite_Registry::is_suite( $suite_id );
	}
}
