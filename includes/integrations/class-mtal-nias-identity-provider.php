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
	 * Write the MTAL-managed mobile to the configured identity meta key.
	 *
	 * A manager-entered number is not marked as verified by this operation.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $mobile Normalized mobile number.
	 * @return true|WP_Error
	 */
	public function sync_mobile( $user_id, $mobile ) {
		$user_id = absint( $user_id );
		$mobile  = is_scalar( $mobile ) ? trim( (string) $mobile ) : '';

		if ( ! $user_id || ! get_userdata( $user_id ) || ! preg_match( '/^09[0-9]{9}$/', $mobile ) ) {
			return new WP_Error( 'mtal_identity_sync_invalid', 'اطلاعات اتصال شماره به حساب معتبر نیست.' );
		}

		$meta_key = class_exists( 'MTAL_Integration' )
			? MTAL_Integration::get_identity_phone_meta_key( $user_id )
			: 'phone';
		$existing = get_user_meta( $user_id, $meta_key, true );
		if ( ! empty( $existing ) ) {
			$existing_normalized = class_exists( 'MTAL_Customer_Registry' )
				? MTAL_Customer_Registry::normalize_phone( $existing )
				: $existing;
			if ( is_wp_error( $existing_normalized ) || ! is_string( $existing_normalized ) || $mobile !== $existing_normalized ) {
				return new WP_Error( 'mtal_identity_sync_conflict', 'این حساب از قبل شماره اصلی دیگری دارد؛ تغییر شماره باید از مسیر کنترل‌شده انجام شود.' );
			}
		}

		update_user_meta( $user_id, $meta_key, $mobile );
		$stored = get_user_meta( $user_id, $meta_key, true );
		if ( ! is_string( $stored ) || $mobile !== $stored ) {
			return new WP_Error( 'mtal_identity_sync_failed', 'همگام‌سازی شماره در حساب کاربری انجام نشد.' );
		}

		return true;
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
