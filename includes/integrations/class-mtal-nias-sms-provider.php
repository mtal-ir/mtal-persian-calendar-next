<?php
/**
 * Nias Login adapter for the MTAL SMS notification-provider contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Nias_SMS_Provider implements MTAL_Notification_Provider_Interface {

	/**
	 * Check that Nias SMS sending is available and configured.
	 *
	 * @return bool
	 */
	public function is_available() {
		return function_exists( 'nias_sms_is_configured' )
			&& ( function_exists( 'nias_sms_send_pattern' ) || function_exists( 'nias_sms_send_text' ) )
			&& nias_sms_is_configured();
	}

	/**
	 * Whether the currently selected Nias gateway supports free-text SMS.
	 *
	 * @return bool
	 */
	public function supports_text() {
		if ( ! $this->is_available() || ! function_exists( 'nias_sms_gateway' ) ) {
			return false;
		}
		$gateway = nias_sms_gateway();
		return is_array( $gateway ) && ! empty( $gateway['supports_text'] );
	}

	/**
	 * Send a free-text SMS through the selected Nias gateway.
	 *
	 * @param string $text      Rendered message body.
	 * @param string $recipient Verified mobile number.
	 * @return true|WP_Error
	 */
	public function send_text( $text, $recipient ) {
		if ( ! $this->is_available() || ! function_exists( 'nias_sms_send_text' ) ) {
			return new WP_Error( 'mtal_sms_text_api_unavailable', 'API ارسال متن آزاد در نیاس در دسترس نیست.' );
		}
		if ( ! $this->supports_text() ) {
			return new WP_Error( 'mtal_sms_text_not_supported', 'درگاه پیامک انتخاب‌شده از ارسال متن آزاد پشتیبانی نمی‌کند.' );
		}
		$text = is_string( $text ) ? trim( $text ) : '';
		if ( '' === $text || strlen( $text ) > 4000 ) {
			return new WP_Error( 'mtal_sms_text_invalid', 'متن پیامک خالی یا بیش از اندازه مجاز است.' );
		}
		if ( ! is_string( $recipient ) || ! preg_match( '/^09[0-9]{9}$/', trim( $recipient ) ) ) {
			return new WP_Error( 'mtal_sms_invalid_recipient', 'شماره گیرنده پیامک معتبر نیست.' );
		}
		$result = nias_sms_send_text( trim( $recipient ), $text, array( 'label' => 'MTAL Booking' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return true === $result
			? true
			: new WP_Error( 'mtal_sms_send_failed', 'ارسال متن پیامک توسط سرویس نیاس تأیید نشد.' );
	}

	/**
	 * Send a Nias pattern SMS.
	 *
	 * @param string $pattern_id Nias pattern identifier.
	 * @param array  $params     Pattern parameters.
	 * @param string $recipient  Recipient mobile number.
	 * @return true|WP_Error
	 */
	public function send( $pattern_id, $params, $recipient ) {
		if ( ! $this->is_available() ) {
			return new WP_Error(
				'mtal_sms_provider_unavailable',
				'سرویس پیامک Nias در دسترس یا پیکربندی‌شده نیست.'
			);
		}

		if ( ! is_string( $pattern_id ) && ! is_numeric( $pattern_id ) ) {
			return new WP_Error(
				'mtal_sms_invalid_pattern',
				'شناسه الگوی پیامک معتبر نیست.'
			);
		}

		$pattern_id = trim( (string) $pattern_id );
		if ( '' === $pattern_id ) {
			return new WP_Error(
				'mtal_sms_invalid_pattern',
				'شناسه الگوی پیامک نمی‌تواند خالی باشد.'
			);
		}

		if ( ! is_array( $params ) ) {
			return new WP_Error(
				'mtal_sms_invalid_params',
				'پارامترهای الگوی پیامک باید به‌صورت آرایه ارسال شوند.'
			);
		}

		if ( ! is_string( $recipient ) || '' === trim( $recipient ) ) {
			return new WP_Error(
				'mtal_sms_invalid_recipient',
				'شماره گیرنده پیامک معتبر نیست.'
			);
		}

		$recipient = trim( $recipient );
		if ( function_exists( 'nias_normalize_mobile' ) ) {
			$recipient = nias_normalize_mobile( $recipient );
		}

		if ( ! is_string( $recipient ) || ! preg_match( '/^09[0-9]{9}$/', $recipient ) ) {
			return new WP_Error(
				'mtal_sms_invalid_recipient',
				'شماره گیرنده پیامک باید یک شماره موبایل معتبر ایران باشد.'
			);
		}

		// Keep MTAL booking messages identifiable in Nias's shared message log.
		// Nias accepts an optional fourth argument for log metadata; it does not
		// alter the selected gateway, pattern, recipient, or pattern parameters.
		$result = nias_sms_send_pattern(
			$recipient,
			$pattern_id,
			$params,
			array(
				'label' => 'MTAL Booking',
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( true !== $result ) {
			return new WP_Error(
				'mtal_sms_send_failed',
				'ارسال پیامک توسط سرویس Nias با موفقیت تأیید نشد.'
			);
		}

		return true;
	}
}
