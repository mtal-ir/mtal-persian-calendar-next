<?php
/**
 * Central delivery facade for account OTP and future MTAL transactional email.
 *
 * No automatic provider fallback is permitted. Only wp_mail is currently
 * implemented for email; SMTP and vendor API routes remain unavailable until
 * separately implemented and tested.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_Communication {
	const EMAIL_ROUTE_OPTION = 'mtal_notification_email_route';

	/**
	 * Resolve a configured provider without silently switching routes.
	 *
	 * @param string $channel sms|email
	 * @return MTAL_Account_Communication_Provider_Interface|WP_Error
	 */
	public static function get_provider( $channel ) {
		$channel = sanitize_key( $channel );
		if ( 'sms' === $channel ) {
			$provider = new MTAL_Account_SMS_Provider();
		} elseif ( 'email' === $channel ) {
			$route = (string) get_option( self::EMAIL_ROUTE_OPTION, 'wp_mail' );
			if ( 'wp_mail' !== $route ) {
				return new WP_Error( 'mtal_account_email_route_unavailable', 'مسیر انتخاب‌شده ایمیل هنوز پیاده‌سازی و تأیید نشده است.' );
			}
			$provider = new MTAL_Account_WP_Mail_Provider();
		} else {
			return new WP_Error( 'mtal_account_channel_invalid', 'کانال ارتباطی معتبر نیست.' );
		}

		$provider = apply_filters( 'mtal_account_communication_provider', $provider, $channel );
		if ( ! $provider instanceof MTAL_Account_Communication_Provider_Interface ) {
			return new WP_Error( 'mtal_account_provider_invalid', 'ارائه‌دهنده ارتباطی MTAL معتبر نیست.' );
		}
		if ( ! $provider->is_available() ) {
			return new WP_Error( 'mtal_account_provider_unavailable', 'ارائه‌دهنده ارتباطی انتخاب‌شده در دسترس نیست.' );
		}
		return $provider;
	}

	/**
	 * Send a legacy SMS template through the same central SMS integration.
	 *
	 * @return array|WP_Error
	 */
	public static function send_sms_pattern( $pattern_id, $params, $recipient ) {
		$provider = self::get_provider( 'sms' );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		if ( ! is_callable( array( $provider, 'send_pattern' ) ) ) {
			return new WP_Error( 'mtal_account_sms_pattern_unsupported', 'ارسال الگوی پیامک از مسیر انتخاب‌شده پشتیبانی نمی‌شود.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		try {
			return $provider->send_pattern( (string) $pattern_id, is_array( $params ) ? $params : array(), (string) $recipient );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'mtal_account_sms_exception', 'در اجرای سرویس پیامک خطای داخلی رخ داد؛ نتیجه ارسال باید بررسی شود.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
		}
	}

	/**
	 * Send once through the selected route. Never retry or fall back implicitly.
	 *
	 * @return array|WP_Error
	 */
	public static function send( $channel, $recipient, $message, $context = array() ) {
		$context = is_array( $context ) ? $context : array();
		$provider = apply_filters( 'mtal_account_communication_provider_for_context', null, sanitize_key( $channel ), $context );
		if ( null === $provider ) {
			$provider = self::get_provider( $channel );
		} elseif ( is_wp_error( $provider ) ) {
			return $provider;
		} elseif ( ! $provider instanceof MTAL_Account_Communication_Provider_Interface ) {
			return new WP_Error( 'mtal_account_provider_invalid', 'ارائه‌دهنده ارتباطی MTAL معتبر نیست.' );
		} elseif ( ! $provider->is_available() ) {
			return new WP_Error( 'mtal_account_provider_unavailable', 'ارائه‌دهنده ارتباطی انتخاب‌شده در دسترس نیست.' );
		}
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		try {
			$result = $provider->send( $recipient, $message, $context );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'mtal_account_delivery_exception', 'در اجرای سرویس ارسال خطای داخلی رخ داد؛ نتیجه ارسال باید بررسی شود.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) || empty( $result['delivery_state'] ) ) {
			return new WP_Error( 'mtal_account_delivery_result_invalid', 'پاسخ سرویس ارسال معتبر نیست؛ نتیجه ارسال نامشخص است.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
		}
		return $result;
	}
}
