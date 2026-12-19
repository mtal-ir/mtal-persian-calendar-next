<?php
/**
 * Central integration layer for replaceable MTAL service providers.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Integration {

	/**
	 * Resolve the active identity provider.
	 *
	 * The filter allows a future provider adapter to be supplied without
	 * coupling the booking workflow to a vendor-specific implementation.
	 *
	 * @return MTAL_Identity_Provider_Interface|WP_Error
	 */
	public static function get_identity_provider() {
		$provider = apply_filters( 'mtal_identity_provider', null );

		if ( null === $provider && class_exists( 'MTAL_Nias_Identity_Provider' ) ) {
			$provider = new MTAL_Nias_Identity_Provider();
		}

		if ( ! $provider instanceof MTAL_Identity_Provider_Interface ) {
			return new WP_Error(
				'mtal_identity_provider_invalid',
				'سرویس هویت پیکربندی‌شده برای MTAL معتبر نیست.'
			);
		}

		return $provider;
	}

	/**
	 * Resolve the active SMS notification provider.
	 *
	 * @return MTAL_Notification_Provider_Interface|WP_Error
	 */
	public static function get_sms_provider() {
		$provider = apply_filters( 'mtal_sms_provider', null );

		if ( null === $provider && class_exists( 'MTAL_Payamito_SMS_Provider' ) ) {
			$provider = new MTAL_Payamito_SMS_Provider();
		}

		if ( ! $provider instanceof MTAL_Notification_Provider_Interface ) {
			return new WP_Error(
				'mtal_sms_provider_invalid',
				'سرویس پیامک پیکربندی‌شده برای MTAL معتبر نیست.'
			);
		}

		return $provider;
	}

	/**
	 * Return the verified mobile number for a user via the active provider.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string|WP_Error
	 */
	public static function get_verified_mobile( $user_id ) {
		$provider = self::get_identity_provider();
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		if ( ! $provider->is_available() ) {
			return new WP_Error(
				'mtal_identity_provider_unavailable',
				'سرویس هویت متصل در دسترس نیست.'
			);
		}

		return $provider->get_verified_mobile( $user_id );
	}
}
