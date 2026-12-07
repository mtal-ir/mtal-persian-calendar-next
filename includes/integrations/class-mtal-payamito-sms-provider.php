<?php
/**
 * Direct REST SMS adapter for Payamito's approved service sender.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Payamito_SMS_Provider implements MTAL_Notification_Provider_Interface {

	const OPTION_NAME = 'mtal_payamito_sms_credentials';
	const API_URL = 'https://rest.payamak-panel.com/api/SendSMS/SendSMS';
	const DEFAULT_SENDER = '9981803271';

	/**
	 * Read credentials without exposing the API key to callers or logs.
	 *
	 * @return array
	 */
	private function get_credentials() {
		$settings = get_option( self::OPTION_NAME, array() );
		$settings = is_array( $settings ) ? $settings : array();

		return array(
			'username' => isset( $settings['username'] ) ? trim( (string) $settings['username'] ) : '',
			'api_key'  => isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : '',
			'sender'   => isset( $settings['sender'] ) ? trim( (string) $settings['sender'] ) : self::DEFAULT_SENDER,
		);
	}

	/**
	 * Whether the provider has the minimum local configuration to send.
	 *
	 * This is a configuration check, not a live network test.
	 *
	 * @return bool
	 */
	public function is_available() {
		$credentials = $this->get_credentials();
		return '' !== $credentials['username']
			&& '' !== $credentials['api_key']
			&& '' !== $credentials['sender']
			&& function_exists( 'wp_remote_post' );
	}

	/**
	 * Payamito's confirmed service sender accepts free text without a pattern.
	 *
	 * @return bool
	 */
	public function supports_text() {
		return $this->is_available();
	}

	/**
	 * Send a rendered transactional message using the REST SendSMS method.
	 *
	 * @param string $text      Rendered message body.
	 * @param string $recipient Verified Iranian mobile number.
	 * @return true|WP_Error
	 */
	public function send_text( $text, $recipient ) {
		if ( ! $this->is_available() ) {
			return new WP_Error( 'mtal_payamito_not_configured', 'اطلاعات اتصال پیامیتو کامل نیست.' );
		}

		$text = is_string( $text ) ? trim( $text ) : '';
		$recipient = is_string( $recipient ) ? trim( $recipient ) : '';
		if ( '' === $text || strlen( $text ) > 4000 ) {
			return new WP_Error( 'mtal_sms_text_invalid', 'متن پیامک خالی یا بیش از اندازه مجاز است.' );
		}
		if ( ! preg_match( '/^09[0-9]{9}$/', $recipient ) ) {
			return new WP_Error( 'mtal_sms_invalid_recipient', 'شماره گیرنده پیامک معتبر نیست.' );
		}

		$credentials = $this->get_credentials();
		$payload = array(
			'username' => $credentials['username'],
			'password' => $credentials['api_key'],
			'to'       => $recipient,
			'from'     => $credentials['sender'],
			'text'     => $text,
			'isflash'  => false,
		);

		$response = wp_remote_post(
			self::API_URL,
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'blocking'            => true,
				'reject_unsafe_urls'  => true,
				'headers'             => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'                => wp_json_encode( $payload ),
				'data_format'         => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'mtal_payamito_http_error', 'ارتباط با سرویس پیامیتو برقرار نشد.' );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );
		if ( $status_code < 200 || $status_code >= 300 ) {
			return new WP_Error( 'mtal_payamito_http_status', 'سرویس پیامیتو پاسخ HTTP موفقی برنگرداند.' );
		}

		$result = json_decode( $response_body, true );
		if ( ! is_array( $result ) || ! isset( $result['RetStatus'] ) ) {
			return new WP_Error( 'mtal_payamito_invalid_response', 'پاسخ سرویس پیامیتو معتبر نیست.' );
		}

		$ret_status = (int) $result['RetStatus'];
		$value = isset( $result['Value'] ) ? trim( (string) $result['Value'] ) : '';
		if ( 1 !== $ret_status || '' === $value || '-' === substr( $value, 0, 1 ) ) {
			// Do not persist the raw provider response: it may contain sensitive data.
			return new WP_Error(
				'mtal_payamito_send_rejected',
				'پیامیتو ارسال پیامک را تأیید نکرد. کد وضعیت: ' . $ret_status
			);
		}

		return true;
	}

	/**
	 * Pattern delivery is intentionally unsupported for this service-line setup.
	 *
	 * @param string $pattern_id Pattern identifier.
	 * @param array  $params     Pattern parameters.
	 * @param string $recipient  Recipient mobile.
	 * @return WP_Error
	 */
	public function send( $pattern_id, $params, $recipient ) {
		return new WP_Error( 'mtal_payamito_pattern_unsupported', 'ارسال پیامک پیامیتو در MTAL از طریق متن مستقیم انجام می‌شود و الگو پشتیبانی نمی‌شود.' );
	}
}
