<?php
/**
 * Per-suite long-stay discount rules.
 *
 * Rules are stored on the independent MTAL suite and are managed through the
 * existing suite-assignment permissions. This class only owns rule storage
 * and selection; pricing integration is handled by the pricing engine.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Long_Stay_Discount {

	const META_KEY = '_mtal_long_stay_discount_rules';
	const DATA_VERSION = 1;

	/**
	 * Return normalized rules for one suite.
	 *
	 * @param int $suite_id Independent MTAL suite ID.
	 * @return array
	 */
	public static function get_rules( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! self::is_valid_suite( $suite_id ) ) {
			return array();
		}

		$rules = get_post_meta( $suite_id, self::META_KEY, true );
		$normalized = self::normalize_rules( $rules );
		return is_wp_error( $normalized ) ? array() : $normalized;
	}

	/**
	 * Save a suite's rules after checking the existing suite-management ACL.
	 *
	 * Each rule uses min_nights, max_nights (0 means no upper limit), and
	 * percentage. An empty array removes all rules for the suite.
	 *
	 * @param int   $suite_id Independent MTAL suite ID.
	 * @param array $rules Submitted rules.
	 * @return bool|WP_Error
	 */
	public static function save_rules( $suite_id, $rules ) {
		$suite_id = absint( $suite_id );
		if ( ! self::is_valid_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_invalid_discount_suite', 'سوئیت انتخاب‌شده معتبر نیست.' );
		}

		if ( ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_forbidden_discount_suite', 'شما اجازه مدیریت تخفیف این سوئیت را ندارید.' );
		}

		if ( ! is_array( $rules ) ) {
			return new WP_Error( 'mtal_invalid_discount_rules', 'ساختار پلکان‌های تخفیف معتبر نیست.' );
		}

		$normalized = self::normalize_rules( $rules );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		if ( ! class_exists( 'MTAL_Calendar_Lock' ) ) {
			return new WP_Error( 'mtal_discount_lock_unavailable', 'قفل مشترک تقویم در دسترس نیست؛ تنظیم تخفیف ذخیره نشد.' );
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
	 * Find the single highest eligible rule for a stay length.
	 *
	 * @param int $suite_id Independent MTAL suite ID.
	 * @param int $nights   Number of nights.
	 * @return array|null
	 */
	public static function get_applicable_rule( $suite_id, $nights ) {
		$nights = absint( $nights );
		if ( $nights < 1 ) {
			return null;
		}

		$selected = null;
		foreach ( self::get_rules( $suite_id ) as $rule ) {
			$within_upper_bound = 0 === $rule['max_nights'] || $nights <= $rule['max_nights'];
			if ( $nights >= $rule['min_nights'] && $within_upper_bound ) {
				if ( null === $selected || $rule['min_nights'] > $selected['min_nights'] ) {
					$selected = $rule;
				}
			}
		}

		return $selected;
	}

	/**
	 * Validate and normalize a submitted or stored rules array.
	 *
	 * Rules may not overlap. max_nights = 0 represents an open-ended range.
	 *
	 * @param mixed $rules Raw rules.
	 * @return array|WP_Error
	 */
	private static function normalize_rules( $rules ) {
		if ( ! is_array( $rules ) ) {
			return new WP_Error( 'mtal_invalid_discount_rules', 'ساختار پلکان‌های تخفیف معتبر نیست.' );
		}

		$normalized = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				return new WP_Error( 'mtal_invalid_discount_rule', 'اطلاعات یکی از پلکان‌های تخفیف معتبر نیست.' );
			}

			$min_nights = isset( $rule['min_nights'] ) && is_scalar( $rule['min_nights'] )
				? absint( $rule['min_nights'] )
				: 0;
			$max_nights = isset( $rule['max_nights'] ) && is_scalar( $rule['max_nights'] )
				? absint( $rule['max_nights'] )
				: 0;
			$percentage = isset( $rule['percentage'] ) && is_numeric( $rule['percentage'] )
				? (float) $rule['percentage']
				: 0;

			if ( $min_nights < 1 || ( $max_nights > 0 && $max_nights < $min_nights ) || $percentage <= 0 || $percentage > 100 ) {
				return new WP_Error( 'mtal_invalid_discount_rule_values', 'حداقل/حداکثر شب یا درصد یکی از پلکان‌ها خارج از محدوده مجاز است.' );
			}

			$normalized[] = array(
				'min_nights' => $min_nights,
				'max_nights' => $max_nights,
				'percentage' => round( $percentage, 2 ),
			);
		}

		usort(
			$normalized,
			static function ( $left, $right ) {
				return $left['min_nights'] <=> $right['min_nights'];
			}
		);

		$previous = null;
		foreach ( $normalized as $rule ) {
			if ( null !== $previous && ( 0 === $previous['max_nights'] || $rule['min_nights'] <= $previous['max_nights'] ) ) {
				return new WP_Error( 'mtal_overlapping_discount_rules', 'بازه پلکان‌های تخفیف نباید با یکدیگر هم‌پوشانی داشته باشند.' );
			}
			$previous = $rule;
		}

		return $normalized;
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
