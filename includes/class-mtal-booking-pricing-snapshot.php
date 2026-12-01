<?php
/**
 * Immutable pricing snapshots for MTAL booking orders and financial revisions.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Pricing_Snapshot {

	const META_KEY = '_mtal_booking_pricing_snapshot';
	const REVISIONS_META_KEY = '_mtal_booking_pricing_revisions';
	const SNAPSHOT_VERSION = 2;

	public static function create( $price, $currency = '' ) {
		if ( ! is_array( $price ) || empty( $price['breakdown'] ) || ! is_array( $price['breakdown'] ) ) {
			return new WP_Error( 'mtal_invalid_pricing_snapshot', 'جزئیات محاسبه قیمت برای ساخت سابقه مالی معتبر نیست.' );
		}

		$nights = array();
		$base_total = 0;
		$long_stay_total = 0;
		$manual_total = 0;
		$campaign_total = 0;
		$final_total = 0;

		foreach ( $price['breakdown'] as $night ) {
			if ( ! is_array( $night ) || empty( $night['date'] ) ) {
				return new WP_Error( 'mtal_invalid_pricing_night', 'اطلاعات یکی از شب‌های اقامت ناقص است.' );
			}
			$base = max( 0, (float) ( isset( $night['price'] ) ? $night['price'] : 0 ) );
			$long_stay = max( 0, (float) ( isset( $night['long_stay_discount'] ) ? $night['long_stay_discount'] : 0 ) );
			$manual = max( 0, (float) ( isset( $night['manual_discount'] ) ? $night['manual_discount'] : 0 ) );
			$campaign = max( 0, (float) ( isset( $night['campaign_discount'] ) ? $night['campaign_discount'] : 0 ) );
			$final = max( 0, (float) ( isset( $night['final_price'] ) ? $night['final_price'] : ( $base - $long_stay - $manual - $campaign ) ) );

			$base_total += $base;
			$long_stay_total += $long_stay;
			$manual_total += $manual;
			$campaign_total += $campaign;
			$final_total += $final;

			$nights[] = array(
				'date' => sanitize_text_field( $night['date'] ),
				'base_price' => $base,
				'base_type' => sanitize_key( isset( $night['source'] ) ? $night['source'] : 'regular' ),
				'long_stay_discount' => $long_stay,
				'manual_discount' => $manual,
				'campaign_discount' => $campaign,
				'campaign' => isset( $night['campaign'] ) && is_array( $night['campaign'] ) ? $night['campaign'] : null,
				'final_price' => $final,
			);
		}

		$extra_total = max( 0, (float) ( isset( $price['extraGuestsTotal'] ) ? $price['extraGuestsTotal'] : 0 ) );
		$accommodation_total = max( 0, $final_total );

		return array(
			'snapshot_version' => self::SNAPSHOT_VERSION,
			'engine_version' => absint( isset( $price['pricingEngineVersion'] ) ? $price['pricingEngineVersion'] : 1 ),
			'created_at' => gmdate( 'c' ),
			'currency' => $currency ? sanitize_text_field( $currency ) : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ),
			'suite_id' => absint( isset( $price['postId'] ) ? $price['postId'] : 0 ),
			'guests' => absint( isset( $price['guests'] ) ? $price['guests'] : 0 ),
			'nights_count' => count( $nights ),
			'extra_guests_count' => absint( isset( $price['extraGuests'] ) ? $price['extraGuests'] : 0 ),
			'extra_guests_per_night' => max( 0, (float) ( isset( $price['extraGuestsPerNightTotal'] ) ? $price['extraGuestsPerNightTotal'] : 0 ) ),
			'manual_discount_per_night_requested' => max( 0, (float) ( isset( $price['manualDiscountPerNightRequested'] ) ? $price['manualDiscountPerNightRequested'] : 0 ) ),
			'base_capacity' => absint( isset( $price['baseCapacity'] ) ? $price['baseCapacity'] : 0 ),
			'nights' => $nights,
			'totals' => array(
				'base_accommodation' => $base_total,
				'long_stay_discount' => $long_stay_total,
				'manual_discount' => $manual_total,
				'campaign_discount' => $campaign_total,
				'total_discount' => $long_stay_total + $manual_total + $campaign_total,
				'accommodation_total' => $accommodation_total,
				'extra_guests_total' => $extra_total,
				'grand_total' => $accommodation_total + $extra_total,
			),
		);
	}

	public static function save_to_order( $order, $snapshot, $meta_key = self::META_KEY ) {
		if ( ! $order instanceof WC_Order || is_wp_error( $snapshot ) || ! is_array( $snapshot ) ) {
			return false;
		}
		$order->update_meta_data( $meta_key, $snapshot );
		return true;
	}

	public static function append_revision( $order, $snapshot, $event = 'booking_edit' ) {
		if ( ! $order instanceof WC_Order || is_wp_error( $snapshot ) || ! is_array( $snapshot ) ) {
			return false;
		}
		$revisions = $order->get_meta( self::REVISIONS_META_KEY, true );
		$revisions = is_array( $revisions ) ? $revisions : array();
		$revisions[] = array(
			'revision' => count( $revisions ) + 1,
			'event' => sanitize_key( $event ),
			'created_at' => gmdate( 'c' ),
			'snapshot' => $snapshot,
		);
		$order->update_meta_data( self::REVISIONS_META_KEY, $revisions );
		return true;
	}
}
