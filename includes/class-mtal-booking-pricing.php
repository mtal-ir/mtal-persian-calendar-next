<?php
/**
 * Canonical server-side booking price calculation.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Pricing {

	const ENGINE_VERSION = 4;

	/**
	 * Calculate a stay using one canonical algorithm for checkout and order creation.
	 *
	 * @return array|WP_Error
	 */
	public static function calculate_stay_price( $reference_id, $check_in, $check_out, $guests, $booking_order_id = 0, $max_months = 3, $allow_unpublished = false, $manual_discount_per_night = 0, $allow_unbounded_horizon = false, $exclude_manual_booking_id = 0, $allow_over_capacity = false ) {
		$reference_id = absint( $reference_id );
		$suite_id = MTAL_Persian_Calendar::resolve_suite_id( $reference_id );
		$suite_available = $suite_id && class_exists( 'MTAL_Suite_Display_Resolver' ) ? MTAL_Suite_Display_Resolver::is_published( $suite_id ) : false;
		if ( ! $suite_available && $suite_id && $allow_unpublished && class_exists( 'MTAL_Suite_Registry' ) ) {
			$suite_post = get_post( $suite_id );
			$mode = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '';
			$source_post = MTAL_Suite_Registry::get_source_post( $suite_id );
			$source_available = 'native' === $mode || ( $source_post && ! in_array( $source_post->post_status, array( 'trash', 'auto-draft' ), true ) );
			$suite_available = $suite_post && ! in_array( $suite_post->post_status, array( 'trash', 'auto-draft' ), true )
				&& ! MTAL_Suite_Registry::is_hidden( $suite_id ) && $source_available;
		}
		if ( ! $suite_id || ! $suite_available || absint( $guests ) < 1 ) {
			return new WP_Error( 'mtal_invalid_booking', 'سوئیت یا تعداد مسافران معتبر نیست.' );
		}

		$start = MTAL_Persian_Calendar::normalize_booking_date( $check_in );
		$end = MTAL_Persian_Calendar::normalize_booking_date( $check_out );
		if ( ! $start || ! $end || $end['jdn'] <= $start['jdn'] || ( $end['jdn'] - $start['jdn'] ) > 94 ) {
			return new WP_Error( 'mtal_invalid_dates', 'تاریخ ورود و خروج معتبر نیست.' );
		}

		$today = current_datetime();
		$today_jdn = MTAL_Persian_Calendar::gregorian_to_jdn(
			(int) $today->format( 'Y' ),
			(int) $today->format( 'n' ),
			(int) $today->format( 'j' )
		);
		$today_jalali = MTAL_Persian_Calendar::booking_jdn_to_jalali( $today_jdn );

		if ( $allow_unbounded_horizon ) {
			// Manager edit endpoints may bypass only the customer three-month
			// horizon. normalize_booking_date() still enforces supported years.
			$horizon_year = 1500;
			$horizon_month = 12;
		} else {
			$max_months = min( 3, max( 1, absint( $max_months ) ) );
			$month_index = ( $today_jalali[0] * 12 ) + ( $today_jalali[1] - 1 ) + ( $max_months - 1 );
			$horizon_year = (int) floor( $month_index / 12 );
			$horizon_month = ( $month_index % 12 ) + 1;
		}

		$leap = MTAL_Persian_Calendar::jalali_to_jdn( $horizon_year + 1, 1, 1 ) - MTAL_Persian_Calendar::jalali_to_jdn( $horizon_year, 1, 1 ) === 366;
		$last_day = $horizon_month <= 6 ? 31 : ( $horizon_month <= 11 ? 30 : ( $leap ? 30 : 29 ) );
		$max_jdn = MTAL_Persian_Calendar::jalali_to_jdn( $horizon_year, $horizon_month, $last_day );

		if ( $start['jdn'] < $today_jdn || $end['jdn'] > $max_jdn ) {
			return new WP_Error( 'mtal_dates_outside_horizon', 'بازه انتخابی خارج از محدوده مجاز تقویم است.' );
		}

		$nights = $end['jdn'] - $start['jdn'];
		$long_stay_rule = class_exists( 'MTAL_Booking_Long_Stay_Discount' )
			? MTAL_Booking_Long_Stay_Discount::get_applicable_rule( $suite_id, $nights )
			: null;
		$long_stay_percentage = is_array( $long_stay_rule ) && isset( $long_stay_rule['percentage'] )
			? min( 100, max( 0, (float) $long_stay_rule['percentage'] ) )
			: 0;
		$price_decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 0;

		$data = MTAL_Calendar_Data::get_snapshot( $suite_id, absint( $booking_order_id ), absint( $exclude_manual_booking_id ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! $allow_over_capacity && absint( $guests ) > (int) $data['maxCapacity'] ) {
			return new WP_Error( 'mtal_guest_capacity_exceeded', 'تعداد نفرات از حداکثر ظرفیت این سوئیت بیشتر است.' );
		}

		$blocked = array_fill_keys( $data['blockedDates'], true );
		$held = array_fill_keys( $data['heldDates'], true );
		$base_total = 0;
		$accommodation_total = 0;
		$manual_discount_total = 0;
		$long_stay_discount_total = 0;
		$periodic_discount_total = 0;
		$manual_discount_per_night = max( 0, (float) $manual_discount_per_night );
		$breakdown = array();

		for ( $jdn = $start['jdn']; $jdn < $end['jdn']; $jdn++ ) {
			$day = MTAL_Persian_Calendar::booking_jdn_to_jalali( $jdn );
			$key = sprintf( '%04d/%02d/%02d', $day[0], $day[1], $day[2] );

			if ( isset( $blocked[ $key ] ) || isset( $held[ $key ] ) ) {
				return new WP_Error( 'mtal_date_unavailable', 'یکی از تاریخ‌های انتخابی در حال حاضر مسدود یا در انتظار درخواست دیگری است: ' . $key );
			}

			$weekday = ( ( $jdn + 2 ) % 7 + 7 ) % 7;
			if ( isset( $data['manualPrices'][ $key ] ) ) {
				$night_price = (int) $data['manualPrices'][ $key ];
				$source = 'manual';
			} elseif ( ( 4 === $weekday || 5 === $weekday ) && $data['weekendPrice'] > 0 ) {
				$night_price = (int) $data['weekendPrice'];
				$source = 'weekend';
			} else {
				$night_price = (int) $data['regularPrice'];
				$source = 'regular';
			}

			$base_total += $night_price;
			$long_stay_discount = min( $night_price, round( $night_price * $long_stay_percentage / 100, $price_decimals ) );
			$long_stay_discount_total += $long_stay_discount;
			$remaining_after_long_stay = max( 0, $night_price - $long_stay_discount );
			$manual_discount = min( $remaining_after_long_stay, $manual_discount_per_night );
			$manual_discount_total += $manual_discount;

			$campaign = class_exists( 'MTAL_Booking_Periodic_Discount' )
				? MTAL_Booking_Periodic_Discount::get_applicable_campaign( $suite_id, $key )
				: null;
			$remaining_after_manual = max( 0, $remaining_after_long_stay - $manual_discount );
			$campaign_discount = is_array( $campaign ) && isset( $campaign['amount_per_night'] )
				? min( $remaining_after_manual, max( 0, (int) $campaign['amount_per_night'] ) )
				: 0;
			$periodic_discount_total += $campaign_discount;
			$final_night_price = max( 0, $remaining_after_manual - $campaign_discount );
			$accommodation_total += $final_night_price;
			$breakdown[] = array(
				'date' => $key,
				'price' => $night_price,
				'source' => $source,
				'long_stay_discount' => $long_stay_discount,
				'manual_discount' => $manual_discount,
				'campaign_discount' => $campaign_discount,
				'campaign' => $campaign,
				'final_price' => $final_night_price,
			);
		}

		$extra_guests = max( 0, absint( $guests ) - (int) $data['baseCapacity'] );
		$extra_per_night = $extra_guests * (int) $data['extraGuestPrice'];
		$extra_total = $nights * $extra_per_night;

		return array(
			'postId' => $suite_id,
			'nights' => $nights,
			'guests' => absint( $guests ),
			'baseCapacity' => (int) $data['baseCapacity'],
			'extraGuests' => $extra_guests,
			'nightsBaseTotal' => $base_total,
			'extraGuestsPerNightTotal' => $extra_per_night,
			'extraGuestsTotal' => $extra_total,
			'longStayDiscountPercentage' => $long_stay_percentage,
			'longStayDiscountTotal' => $long_stay_discount_total,
			'manualDiscountPerNightRequested' => $manual_discount_per_night,
			'manualDiscountTotal' => $manual_discount_total,
			'periodicDiscountTotal' => $periodic_discount_total,
			'campaignDiscountTotal' => $periodic_discount_total,
			'totalPrice' => $accommodation_total + $extra_total,
			'breakdown' => $breakdown,
			'pricingEngineVersion' => self::ENGINE_VERSION,
		);
	}

	/**
	 * Preserve already-recorded per-night manual discounts during paid edits.
	 * Only dates in the previous financial snapshot retain a discount; new
	 * nights receive none.
	 *
	 * @param array $price Newly calculated stay price.
	 * @param array $snapshot Previously committed financial snapshot.
	 * @return array
	 */
	public static function apply_manual_discount_schedule( $price, $snapshot ) {
		if ( ! is_array( $price ) || empty( $price['breakdown'] ) || ! is_array( $snapshot ) || empty( $snapshot['nights'] ) || ! is_array( $snapshot['nights'] ) ) {
			return $price;
		}

		$previous_nights = array();
		foreach ( $snapshot['nights'] as $night ) {
			if ( is_array( $night ) && ! empty( $night['date'] ) ) {
				$previous_nights[ (string) $night['date'] ] = $night;
			}
		}
		$same_suite = ! empty( $snapshot['suite_id'] )
			&& ! empty( $price['postId'] )
			&& absint( $snapshot['suite_id'] ) === absint( $price['postId'] );

		$base_total = 0;
		$long_stay_total = 0;
		$manual_total = 0;
		$periodic_total = 0;
		$accommodation_total = 0;
		foreach ( $price['breakdown'] as &$night ) {
			$date = isset( $night['date'] ) ? (string) $night['date'] : '';
			if ( $same_suite && isset( $previous_nights[ $date ] ) ) {
				$previous = $previous_nights[ $date ];
				$night['price'] = max( 0, (float) ( isset( $previous['base_price'] ) ? $previous['base_price'] : 0 ) );
				$night['source'] = isset( $previous['base_type'] ) ? sanitize_key( $previous['base_type'] ) : 'regular';
				$night['long_stay_discount'] = max( 0, (float) ( isset( $previous['long_stay_discount'] ) ? $previous['long_stay_discount'] : 0 ) );
				$night['manual_discount'] = max( 0, (float) ( isset( $previous['manual_discount'] ) ? $previous['manual_discount'] : 0 ) );
				$night['campaign_discount'] = max( 0, (float) ( isset( $previous['campaign_discount'] ) ? $previous['campaign_discount'] : 0 ) );
				$night['campaign'] = isset( $previous['campaign'] ) && is_array( $previous['campaign'] ) ? $previous['campaign'] : null;
				$night['final_price'] = max( 0, (float) ( isset( $previous['final_price'] ) ? $previous['final_price'] : $night['price'] ) );
			} else {
				$base = max( 0, (float) ( isset( $night['price'] ) ? $night['price'] : 0 ) );
				$long_stay = max( 0, (float) ( isset( $night['long_stay_discount'] ) ? $night['long_stay_discount'] : 0 ) );
				$campaign_requested = max( 0, (float) ( isset( $night['campaign_discount'] ) ? $night['campaign_discount'] : 0 ) );
				$remaining_after_long_stay = max( 0, $base - $long_stay );
				// Carry the previously agreed discount only on dates from the
				// original stay; newly added nights never receive a new manual discount.
				$previous_manual = isset( $previous_nights[ $date ] )
					? max( 0, (float) ( isset( $previous_nights[ $date ]['manual_discount'] ) ? $previous_nights[ $date ]['manual_discount'] : 0 ) )
					: 0;
				$night['manual_discount'] = min( $remaining_after_long_stay, $previous_manual );
				$campaign = min( max( 0, $remaining_after_long_stay - $night['manual_discount'] ), $campaign_requested );
				$night['campaign_discount'] = $campaign;
				$night['final_price'] = max( 0, $remaining_after_long_stay - $night['manual_discount'] - $campaign );
			}
			$base_total += max( 0, (float) $night['price'] );
			$long_stay_total += max( 0, (float) $night['long_stay_discount'] );
			$manual_total += max( 0, (float) $night['manual_discount'] );
			$periodic_total += max( 0, (float) ( isset( $night['campaign_discount'] ) ? $night['campaign_discount'] : 0 ) );
			$accommodation_total += max( 0, (float) $night['final_price'] );
		}
		unset( $night );

		$price['nightsBaseTotal'] = $base_total;
		$price['longStayDiscountTotal'] = $long_stay_total;
		$price['longStayDiscountPercentage'] = $base_total > 0 ? round( ( $long_stay_total / $base_total ) * 100, 2 ) : 0;
		$price['manualDiscountPerNightRequested'] = 0;
		$price['manualDiscountTotal'] = $manual_total;
		$price['periodicDiscountTotal'] = $periodic_total;
		$price['campaignDiscountTotal'] = $periodic_total;
		$price['totalPrice'] = $accommodation_total + max( 0, (float) ( isset( $price['extraGuestsTotal'] ) ? $price['extraGuestsTotal'] : 0 ) );
		return $price;
	}
}
