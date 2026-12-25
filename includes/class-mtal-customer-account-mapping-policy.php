<?php
/**
 * Pure policy checks for administrator-created customer account mappings.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;

	/**
	 * A legacy WordPress account may receive a new MTAL identity only when it
	 * is an ordinary customer account with no prior mapping or registry mirror.
	 */
	public static function can_bootstrap_legacy_account( $user_id, $roles, $has_mapping_history, $has_customer_mirror, $is_current_user, $can_manage_options ) {
		return (int) $user_id > 0
			&& self::is_customer_account_role( $roles )
			&& ! (bool) $has_mapping_history
			&& ! (bool) $has_customer_mirror
			&& ! (bool) $is_current_user
			&& ! (bool) $can_manage_options;
	}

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

		$allowed = array( 'customer', 'subscriber' );
		if ( empty( $roles ) || array_diff( $roles, $allowed ) ) {
			return false;
		}

		return (bool) array_intersect( $allowed, $roles );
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
