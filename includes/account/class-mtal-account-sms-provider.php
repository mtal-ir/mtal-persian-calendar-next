<?php
/**
 * Adapter from the shared MTAL SMS integration to the Account delivery contract.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_SMS_Provider implements MTAL_Account_Communication_Provider_Interface {
	public function is_available() {
		if ( ! class_exists( 'MTAL_Integration' ) ) {
			return false;
		}
		$provider = MTAL_Integration::get_sms_provider();
		return ! is_wp_error( $provider ) && is_object( $provider ) && $provider->is_available()
			&& ( is_callable( array( $provider, 'send_text' ) ) || is_callable( array( $provider, 'send' ) ) );
	}

	public function supports_text() {
		if ( ! class_exists( 'MTAL_Integration' ) ) {
			return false;
		}
		$provider = MTAL_Integration::get_sms_provider();
		return ! is_wp_error( $provider ) && is_object( $provider ) && is_callable( array( $provider, 'send_text' ) );
	}

	public function send( $recipient, $message, $context = array() ) {
		if ( ! $this->supports_text() ) {
			return new WP_Error( 'mtal_account_sms_text_unsupported', 'ارائه‌دهنده پیامک متن مستقیم را پشتیبانی نمی‌کند.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		if ( ! class_exists( 'MTAL_Integration' ) ) {
			return new WP_Error( 'mtal_account_sms_unavailable', 'سرویس پیامک MTAL در دسترس نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$provider = MTAL_Integration::get_sms_provider();
		if ( is_wp_error( $provider ) || ! is_object( $provider ) || ! is_callable( array( $provider, 'send_text' ) ) ) {
			return new WP_Error( 'mtal_account_sms_unavailable', 'سرویس پیامک MTAL در دسترس نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$result = $provider->send_text( $message, $recipient );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array( 'delivery_state' => 'accepted', 'provider' => 'sms_adapter' );
	}

	public function send_pattern( $pattern_id, $params, $recipient ) {
		if ( ! class_exists( 'MTAL_Integration' ) ) {
			return new WP_Error( 'mtal_account_sms_unavailable', 'سرویس پیامک MTAL در دسترس نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$provider = MTAL_Integration::get_sms_provider();
		if ( is_wp_error( $provider ) || ! is_object( $provider ) || ! $provider->is_available() || ! is_callable( array( $provider, 'send' ) ) ) {
			return new WP_Error( 'mtal_account_sms_pattern_unavailable', 'ارسال الگوی پیامک در دسترس نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$result = $provider->send( (string) $pattern_id, is_array( $params ) ? $params : array(), (string) $recipient );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return true === $result ? array( 'delivery_state' => 'accepted', 'provider' => 'sms_adapter' ) : new WP_Error( 'mtal_account_sms_pattern_unconfirmed', 'پذیرش ارسال الگوی پیامک تأیید نشد.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
	}
}
