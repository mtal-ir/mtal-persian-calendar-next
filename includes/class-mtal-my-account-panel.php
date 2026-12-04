<?php
/**
 * Central menu normalization for the MTAL WooCommerce account area.
 *
 * This class only controls menu visibility and ordering. Existing endpoint
 * callbacks remain responsible for authorization and request handling.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_My_Account_Panel {

	/**
	 * Register the final account-menu filter after endpoint menu contributors.
	 */
	public static function init() {
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'normalize_account_menu' ), 999 );
	}

	/**
	 * Check whether the current account has the accommodation-manager role.
	 *
	 * @return bool
	 */
	private static function is_accommodation_manager() {
		if ( class_exists( 'MTAL_Accommodation_Manager_Role' ) ) {
			return MTAL_Accommodation_Manager_Role::is_role_user();
		}

		$user = wp_get_current_user();
		return $user && $user->exists() && in_array( 'mtal_accommodation_manager', (array) $user->roles, true );
	}

	/**
	 * Normalize known MTAL/WooCommerce items without discarding other plugins'
	 * account endpoints.
	 *
	 * @param array $items Current WooCommerce account menu items.
	 * @return array
	 */
	public static function normalize_account_menu( $items ) {
		if ( ! is_user_logged_in() || ! is_array( $items ) ) {
			return $items;
		}

		unset( $items['downloads'] );

		$is_site_admin = current_user_can( 'manage_options' );
		$is_manager    = self::is_accommodation_manager();

		// Orders remain available to customers and site administrators.
		if ( $is_manager && ! $is_site_admin ) {
			unset( $items['orders'] );
		}

		// Customer-facing endpoints are available to every authenticated user.
		if ( class_exists( 'MTAL_Customer_Account_Bookings' ) ) {
			$items['mtal-customer-bookings'] = isset( $items['mtal-customer-bookings'] )
				? $items['mtal-customer-bookings']
				: 'رزروها';
		}

		if ( class_exists( 'MTAL_Suite_Reviews' ) ) {
			$items['mtal-customer-reviews'] = isset( $items['mtal-customer-reviews'] )
				? $items['mtal-customer-reviews']
				: 'نظرات من';
		}

		// Keep management links aligned with the same authorization methods
		// already used by their corresponding endpoints.
		if (
			class_exists( 'MTAL_My_Account_Bookings' )
			&& MTAL_My_Account_Bookings::can_manage_bookings()
		) {
			$items['mtal-bookings'] = isset( $items['mtal-bookings'] )
				? $items['mtal-bookings']
				: 'مدیریت رزروها';
		} else {
			unset( $items['mtal-bookings'] );
		}

		if (
			class_exists( 'MTAL_My_Account_Suites' )
			&& class_exists( 'MTAL_My_Account_Bookings' )
			&& MTAL_My_Account_Bookings::can_manage_bookings()
		) {
			$items['mtal-suites'] = isset( $items['mtal-suites'] )
				? $items['mtal-suites']
				: 'مدیریت سوئیت‌ها';
		} else {
			unset( $items['mtal-suites'] );
		}

		$can_manage_reviews = $is_site_admin || $is_manager;
		if ( $can_manage_reviews && class_exists( 'MTAL_Suite_Review_Management' ) ) {
			$items['mtal-suite-review-management'] = isset( $items['mtal-suite-review-management'] )
				? $items['mtal-suite-review-management']
				: 'مدیریت نظرات';
		} else {
			unset( $items['mtal-suite-review-management'] );
		}

		// Put the agreed core items in a predictable order while retaining
		// any unrelated third-party WooCommerce endpoints.
		$preferred_order = array(
			'dashboard',
			'orders',
			'mtal-customer-bookings',
			'mtal-customer-reviews',
			'mtal-bookings',
			'mtal-suites',
			'mtal-suite-review-management',
			'edit-address',
			'edit-account',
		);

		$ordered = array();
		foreach ( $preferred_order as $key ) {
			if ( isset( $items[ $key ] ) ) {
				$ordered[ $key ] = $items[ $key ];
				unset( $items[ $key ] );
			}
		}

		// Keep other extensions' items; logout is always last.
		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );

		foreach ( $items as $key => $label ) {
			$ordered[ $key ] = $label;
		}

		if ( null !== $logout ) {
			$ordered['customer-logout'] = $logout;
		}

		return $ordered;
	}
}
