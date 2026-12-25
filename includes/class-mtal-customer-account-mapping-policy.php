<?php
/**
 * Pure policy checks for administrator-created customer account mappings.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Account_Mapping_Policy {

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

	/**
	 * Reconciliation accepts ordinary customer accounts and the dedicated
	 * accommodation-manager role only. Privileged WordPress accounts are
	 * never eligible, even if they also carry an allowed role.
	 */
	public static function is_reconciliation_role( $roles, $can_manage_options = false ) {
		if ( $can_manage_options ) {
			return false;
		}
		$roles = array_values( array_unique( array_map(
			static function ( $role ) {
				return strtolower( trim( (string) $role ) );
			},
			is_array( $roles ) ? $roles : array()
		) ) );
		if ( 1 !== count( $roles ) ) {
			return false;
		}
		return in_array( $roles[0], array( 'customer', 'subscriber', 'mtal_accommodation_manager' ), true );
	}

	/**
	 * Reject phone-like sequences and six-digit OTP values in free-text reasons
	 * because the reason is copied to both the Mapping row and Audit details.
	 */
	public static function is_safe_reconciliation_reason( $reason ) {
		$reason = strtr(
			(string) $reason,
			array(
				'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
				'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
			)
		);
		$digits = preg_replace( '/[^0-9]/', '', $reason );
		if ( preg_match( '/(?:0098|98)?0?9[0-9]{9}/', $digits ) ) {
			return false;
		}
		if ( preg_match( '/[0-9]{6}/', $digits ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Deterministic fail-closed classification for read-only preflight facts.
	 */
	public static function classify_reconciliation_facts( $facts ) {
		$facts = is_array( $facts ) ? $facts : array();
		if ( ! empty( $facts['query_error'] ) ) {
			return array( 'status' => 'MANUAL_REVIEW', 'reason' => 'preflight_query_failed' );
		}
		if ( ! empty( $facts['customer_missing'] ) ) {
			return array( 'status' => 'CUSTOMER_MISSING', 'reason' => 'customer_missing' );
		}
		if ( ! empty( $facts['account_missing'] ) ) {
			return array( 'status' => 'ACCOUNT_MISSING', 'reason' => 'account_missing' );
		}
		if ( ! empty( $facts['pointer_mismatch'] ) ) {
			return array( 'status' => 'CONFLICT', 'reason' => 'legacy_pointer_mismatch' );
		}
		if ( ! empty( $facts['duplicate_pointer'] ) ) {
			return array( 'status' => 'CONFLICT', 'reason' => 'duplicate_legacy_pointer' );
		}
		if ( ! empty( $facts['mapping_conflict'] ) ) {
			return array( 'status' => 'CONFLICT', 'reason' => 'mapping_history_conflict' );
		}
		if ( ! empty( $facts['already_reconciled'] ) ) {
			return array( 'status' => 'ALREADY_RECONCILED', 'reason' => 'matching_active_mapping_exists' );
		}
		if ( ! empty( $facts['audit_conflict'] ) ) {
			return array( 'status' => 'MANUAL_REVIEW', 'reason' => 'legacy_audit_registry_mismatch' );
		}
		if ( empty( $facts['role_allowed'] ) ) {
			return array( 'status' => 'ROLE_REJECTED', 'reason' => 'role_not_allowed_for_reconciliation' );
		}
		if ( ! empty( $facts['snapshot_changed'] ) ) {
			return array( 'status' => 'DATA_CHANGED', 'reason' => 'preflight_snapshot_changed' );
		}
		return array( 'status' => 'READY', 'reason' => 'all_preflight_checks_passed' );
	}
}
