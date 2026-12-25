<?php
/**
 * Shared, read-only identity resolver for MTAL Account.
 *
 * WordPress owns accounts and credentials. MTAL resolves an exact account
 * from MTAL-owned canonical identifiers; this class never creates users,
 * links customer records, changes roles, verifies channels or starts sessions.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_Identity_Resolver {
	const META_MOBILE = 'mtal_mobile';
	const META_MOBILE_VERIFIED_VALUE = 'mtal_mobile_verified_value';
	const META_EMAIL_VERIFIED_VALUE = 'mtal_email_verified_value';

	/**
	 * Normalize a login identifier without guessing its type.
	 *
	 * @return array|WP_Error
	 */
	public static function normalize_identifier( $raw_identifier ) {
		if ( ! is_scalar( $raw_identifier ) ) {
			return new WP_Error( 'mtal_identity_identifier_invalid', 'شناسه ورود معتبر نیست.' );
		}

		$value = trim( (string) $raw_identifier );
		if ( '' === $value || strlen( $value ) > 191 ) {
			return new WP_Error( 'mtal_identity_identifier_invalid', 'شناسه ورود معتبر نیست.' );
		}

		$email = strtolower( sanitize_email( $value ) );
		if ( is_email( $email ) ) {
			return array(
				'type'  => 'email',
				'value' => $email,
			);
		}

		if ( ! class_exists( 'MTAL_Customer_Registry' ) ) {
			return new WP_Error( 'mtal_identity_registry_unavailable', 'زیرساخت شناسایی MTAL در دسترس نیست.' );
		}

		$mobile = MTAL_Customer_Registry::normalize_phone( $value );
		if ( is_wp_error( $mobile ) ) {
			return new WP_Error( 'mtal_identity_identifier_invalid', 'شناسه ورود معتبر نیست.' );
		}

		return array(
			'type'  => 'mobile',
			'value' => $mobile,
		);
	}

	/**
	 * Resolve one exact identifier to exactly one active WordPress account.
	 *
	 * An unverified identifier may resolve as a candidate so the OTP layer can
	 * prove control of it. Callers must use verified_channels for delivery to
	 * already-verified channels and must never treat resolution as proof.
	 *
	 * @return array|WP_Error
	 */
	public static function resolve( $raw_identifier ) {
		$identifier = self::normalize_identifier( $raw_identifier );
		if ( is_wp_error( $identifier ) ) {
			return $identifier;
		}

		$user = 'email' === $identifier['type']
			? self::resolve_email_user( $identifier['value'] )
			: self::resolve_mobile_user( $identifier['value'] );

		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( ! self::is_active_user( $user ) ) {
			return new WP_Error( 'mtal_identity_account_unavailable', 'حساب قابل شناسایی نیست.' );
		}

		$verified_channels = self::get_verified_channels( $user->ID );
		$identifier_verified = false;
		if ( 'email' === $identifier['type'] ) {
			$identifier_verified = isset( $verified_channels['email'] )
				&& hash_equals( $verified_channels['email'], $identifier['value'] );
		} else {
			$identifier_verified = isset( $verified_channels['sms'] )
				&& hash_equals( $verified_channels['sms'], $identifier['value'] );
		}

		return array(
			'user_id'             => absint( $user->ID ),
			'user'                => $user,
			'identifier'          => $identifier,
			'identifier_verified' => $identifier_verified,
			'verified_channels'   => $verified_channels,
			'principal_type'      => self::classify_principal( $user ),
		);
	}

	/**
	 * Return independently verified channels belonging to this exact account.
	 *
	 * @return array
	 */
	public static function get_verified_channels( $user_id ) {
		$user_id = absint( $user_id );
		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! self::is_active_user( $user ) ) {
			return array();
		}

		$channels = array();
		$email = strtolower( sanitize_email( (string) $user->user_email ) );
		$verified_email = strtolower( sanitize_email( (string) get_user_meta( $user_id, self::META_EMAIL_VERIFIED_VALUE, true ) ) );
		if ( is_email( $email ) && $email === $verified_email ) {
			$channels['email'] = $email;
		}

		$customer = false;
		if ( class_exists( 'MTAL_Customer_Registry' ) ) {
			$customer = MTAL_Customer_Registry::get_by_user_id( $user_id );
		}

		if ( $customer && ! empty( $customer->phone ) && ! empty( $customer->phone_verified_at ) ) {
			$mapping = MTAL_Customer_Registry::get_active_account( $customer->id );
			$mapped_user_id = $mapping && ! empty( $mapping->wp_user_id ) ? absint( $mapping->wp_user_id ) : 0;
			$mobile = MTAL_Customer_Registry::normalize_phone( $customer->phone );
			if ( $mapped_user_id === $user_id && ! is_wp_error( $mobile ) ) {
				$channels['sms'] = $mobile;
			}
		} elseif ( ! $customer ) {
			$mobile = MTAL_Customer_Registry::normalize_phone( (string) get_user_meta( $user_id, self::META_MOBILE, true ) );
			$verified_mobile = MTAL_Customer_Registry::normalize_phone( (string) get_user_meta( $user_id, self::META_MOBILE_VERIFIED_VALUE, true ) );
			if ( ! is_wp_error( $mobile ) && ! is_wp_error( $verified_mobile ) && $mobile === $verified_mobile ) {
				$channels['sms'] = $mobile;
			}
		}

		return $channels;
	}

	/**
	 * Resolve email by exact match and reject duplicates instead of choosing
	 * the first row returned by WordPress.
	 *
	 * @return WP_User|WP_Error
	 */
	private static function resolve_email_user( $email ) {
		global $wpdb;
		if ( ! isset( $wpdb->users ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return new WP_Error( 'mtal_identity_storage_unavailable', 'منبع حساب‌های WordPress در دسترس نیست.' );
		}

		$sql = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->users} WHERE LOWER(user_email) = %s ORDER BY ID ASC LIMIT 2",
			$email
		);
		$ids = $wpdb->get_col( $sql );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'mtal_identity_lookup_failed', 'بررسی شناسه ورود کامل نشد.' );
		}
		if ( ! is_array( $ids ) || 1 !== count( $ids ) ) {
			return new WP_Error(
				1 < ( is_array( $ids ) ? count( $ids ) : 0 ) ? 'mtal_identity_email_conflict' : 'mtal_identity_account_not_found',
				'حساب قابل شناسایی نیست.'
			);
		}

		$user = get_userdata( absint( $ids[0] ) );
		return self::is_active_user( $user )
			? $user
			: new WP_Error( 'mtal_identity_account_unavailable', 'حساب قابل شناسایی نیست.' );
	}

	/**
	 * Resolve mobile from the customer registry or the MTAL-owned account
	 * field for non-customer principals. Nias metadata is never consulted.
	 *
	 * @return WP_User|WP_Error
	 */
	private static function resolve_mobile_user( $mobile ) {
		$candidates = array();
		$customer = MTAL_Customer_Registry::get_by_phone( $mobile );
		if ( is_wp_error( $customer ) ) {
			return new WP_Error( 'mtal_identity_lookup_failed', 'بررسی شناسه ورود کامل نشد.' );
		}

		if ( $customer ) {
			$mapping = MTAL_Customer_Registry::get_active_account( $customer->id );
			if ( ! $mapping || empty( $mapping->wp_user_id ) ) {
				return new WP_Error( 'mtal_identity_mobile_conflict', 'اتصال حساب این شناسه قابل تأیید نیست.' );
			}
			$candidates[] = absint( $mapping->wp_user_id );
		}

		$meta_users = get_users(
			array(
				'fields'      => 'ID',
				'number'      => 2,
				'count_total' => false,
				'meta_key'    => self::META_MOBILE,
				'meta_value'  => $mobile,
			)
		);
		if ( is_array( $meta_users ) ) {
			foreach ( $meta_users as $meta_user_id ) {
				$candidates[] = absint( $meta_user_id );
			}
		}

		$candidates = array_values( array_unique( array_filter( $candidates ) ) );
		if ( 1 !== count( $candidates ) ) {
			return new WP_Error(
				1 < count( $candidates ) ? 'mtal_identity_mobile_conflict' : 'mtal_identity_account_not_found',
				'حساب قابل شناسایی نیست.'
			);
		}

		$user = get_userdata( $candidates[0] );
		return self::is_active_user( $user )
			? $user
			: new WP_Error( 'mtal_identity_account_unavailable', 'حساب قابل شناسایی نیست.' );
	}

	private static function is_active_user( $user ) {
		return $user instanceof WP_User
			&& $user->exists()
			&& 0 === (int) $user->user_status;
	}

	/**
	 * Classification is descriptive only; it never grants capabilities.
	 */
	private static function classify_principal( $user ) {
		$roles = (array) $user->roles;
		if ( in_array( 'administrator', $roles, true ) && user_can( $user, 'manage_options' ) ) {
			return 'administrator';
		}
		if ( in_array( 'mtal_accommodation_manager', $roles, true ) ) {
			return 'accommodation_manager';
		}
		if ( array_intersect( array( 'customer', 'subscriber' ), $roles ) ) {
			return 'customer';
		}
		return 'other';
	}
}
