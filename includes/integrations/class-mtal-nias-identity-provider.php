<?php
/**
 * Nias Login adapter for the MTAL identity-provider contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Nias_Identity_Provider implements MTAL_Identity_Provider_Interface {

	/**
	 * Check that the documented Nias mobile APIs are available.
	 *
	 * @return bool
	 */
	public function is_available() {
		return function_exists( 'nias_user_mobile' ) && function_exists( 'nias_normalize_mobile' );
	}

	/**
	 * Return the stable identifier for this adapter.
	 *
	 * @return string
	 */
	public function get_provider_id() {
		return 'nias';
	}

	/**
	 * Read and normalize the verified mobile number stored by Nias Login.
	 *
	 * Nias Login is configured on this site to require SMS-code verification
	 * before accepting a user's mobile number. MTAL does not inspect or modify
	 * Nias user metadata directly.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string|WP_Error
	 */
	public function get_verified_mobile( $user_id ) {
		$user_id = absint( $user_id );

		if ( ! $user_id ) {
			return new WP_Error(
				'mtal_identity_invalid_user',
				'شناسه کاربر برای دریافت شماره موبایل معتبر نیست.'
			);
		}

		if ( ! $this->is_available() ) {
			return new WP_Error(
				'mtal_identity_provider_unavailable',
				'سرویس هویت متصل در دسترس نیست.'
			);
		}

		$mobile = nias_user_mobile( $user_id );
		if ( ! is_string( $mobile ) || '' === trim( $mobile ) ) {
			return new WP_Error(
				'mtal_verified_mobile_missing',
				'شماره موبایل تأییدشده‌ای برای این حساب ثبت نشده است.'
			);
		}

		$normalized = nias_normalize_mobile( $mobile );
		if ( ! is_string( $normalized ) || ! preg_match( '/^09[0-9]{9}$/', $normalized ) ) {
			return new WP_Error(
				'mtal_verified_mobile_invalid',
				'شماره موبایل تأییدشده حساب معتبر نیست.'
			);
		}

		return $normalized;
	}
}
