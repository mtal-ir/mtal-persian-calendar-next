<?php
/**
 * Pure policy checks for administrator-created customer account mappings.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Account_Mapping_Policy {

	/**
	 * Only ordinary customer accounts may be manually mapped to a customer identity.
	 */
	public static function is_customer_account_role( $roles ) {
		$roles = array_map(
			static function ( $role ) {
				return strtolower( trim( (string) $role ) );
			},
			is_array( $roles ) ? $roles : array()
		);

		$forbidden = array( 'administrator', 'shop_manager', 'mtal_accommodation_manager' );
		if ( array_intersect( $forbidden, $roles ) ) {
			return false;
		}

		return (bool) array_intersect( array( 'customer', 'subscriber' ), $roles );
	}

	/**
	 * Initial mapping requires both entities to have no mapping history.
	 */
	public static function can_create_initial_mapping( $customer_wp_user_id, $customer_has_history, $account_has_history ) {
		return 0 === (int) $customer_wp_user_id
			&& ! (bool) $customer_has_history
			&& ! (bool) $account_has_history;
	}
}
