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
	 * Encrypt a Payamito API key using a key derived for this credential only.
	 *
	 * @param string $api_key Plain API key.
	 * @return string|WP_Error Versioned encrypted envelope.
	 */
	public static function encrypt_api_key( $api_key ) {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'random_bytes' ) ) {
			return new WP_Error( 'mtal_payamito_encryption_unavailable', 'رمزگذاری کلید پیامیتو در این سرور در دسترس نیست.' );
		}
		try {
			$iv = random_bytes( 12 );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'mtal_payamito_encryption_failed', 'ساخت داده تصادفی برای رمزگذاری کلید پیامیتو انجام نشد.' );
		}
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-payamito-api-credentials-v1', true );
		$tag = '';
		$ciphertext = openssl_encrypt( (string) $api_key, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ciphertext || 16 !== strlen( $tag ) ) {
			return new WP_Error( 'mtal_payamito_encryption_failed', 'رمزگذاری کلید پیامیتو انجام نشد.' );
		}
		return 'enc:v1:' . base64_encode( $iv . $tag . $ciphertext );
	}

	/**
	 * Decrypt a stored API key. Plain legacy values are returned for migration.
	 *
	 * @param string $stored Stored key envelope or legacy plaintext.
	 * @return string|WP_Error
	 */
	public static function decrypt_api_key( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, 'enc:v1:' ) ) {
			return $stored;
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'mtal_payamito_decryption_unavailable', 'امکان رمزگشایی کلید ذخیره‌شده پیامیتو وجود ندارد.' );
		}
		$raw = base64_decode( substr( $stored, 7 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return new WP_Error( 'mtal_payamito_credential_corrupt', 'ساختار کلید رمزگذاری‌شده پیامیتو معتبر نیست.' );
		}
		$iv = substr( $raw, 0, 12 );
		$tag = substr( $raw, 12, 16 );
		$ciphertext = substr( $raw, 28 );
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-payamito-api-credentials-v1', true );
		$plaintext = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '' );
		return false === $plaintext
			? new WP_Error( 'mtal_payamito_credential_decryption_failed', 'کلید ذخیره‌شده پیامیتو قابل رمزگشایی نیست؛ کلید API را دوباره ثبت کنید.' )
			: $plaintext;
	}

	/** True when the configured key is encrypted but cannot be decrypted. */
	public static function has_credential_error() {
		$settings = get_option( self::OPTION_NAME, array() );
		$stored = is_array( $settings ) && isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
		return '' !== $stored && is_wp_error( self::decrypt_api_key( $stored ) );
	}

	/**
	 * Read credentials without exposing the API key to callers or logs.
	 *
	 * @return array
	 */
	private function get_credentials() {
		$settings = get_option( self::OPTION_NAME, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$stored_key = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
		$api_key = self::decrypt_api_key( $stored_key );

		return array(
			'username' => isset( $settings['username'] ) ? trim( (string) $settings['username'] ) : '',
			'api_key'  => is_wp_error( $api_key ) ? '' : trim( $api_key ),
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
	 * @return array|WP_Error Structured provider acceptance data.
	 */
	public function send_text( $text, $recipient ) {
		if ( ! $this->is_available() ) {
			return new WP_Error( 'mtal_payamito_not_configured', 'اطلاعات اتصال پیامیتو کامل نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}

		$text = is_string( $text ) ? trim( $text ) : '';
		$recipient = is_string( $recipient ) ? trim( $recipient ) : '';
		if ( '' === $text || strlen( $text ) > 4000 ) {
			return new WP_Error( 'mtal_sms_text_invalid', 'متن پیامک خالی یا بیش از اندازه مجاز است.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		if ( ! preg_match( '/^09[0-9]{9}$/', $recipient ) ) {
			return new WP_Error( 'mtal_sms_invalid_recipient', 'شماره گیرنده پیامک معتبر نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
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
			// The request may have reached Payamito before the connection failed.
			return new WP_Error( 'mtal_payamito_http_error', 'ارتباط با سرویس پیامیتو قطع شد؛ نتیجه ارسال نامشخص است.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );
		$result = json_decode( $response_body, true );
		if ( is_array( $result ) && isset( $result['RetStatus'] ) && 1 !== (int) $result['RetStatus'] ) {
			$ret_status = (int) $result['RetStatus'];
			$str_ret_status = isset( $result['StrRetStatus'] ) && is_scalar( $result['StrRetStatus'] )
				? self::sanitize_diagnostic_value( $result['StrRetStatus'], 300 )
				: '';
			$provider_value = isset( $result['Value'] ) && is_scalar( $result['Value'] )
				? self::sanitize_diagnostic_value( $result['Value'], 120 )
				: '';

			// Status 35 is not classified as a definite rejection until its meaning is verified.
			if ( 35 === $ret_status ) {
				return new WP_Error(
					'mtal_payamito_status_unconfirmed',
					'پیامیتو کد وضعیت ۳۵ را برگرداند؛ تا روشن‌شدن معنای دقیق آن، نتیجه ارسال نامشخص است.',
					array(
						'delivery_state' => 'unknown',
						'retryable' => false,
						'provider_code' => $ret_status,
						'provider_ret_status' => $ret_status,
						'provider_ret_message' => $str_ret_status,
						'provider_value' => $provider_value,
					)
				);
			}

			// Credit, daily/volume limits and daily API quota may clear without changing the request.
			$temporary_codes = array( 2, 3, 4, 19 );
			$is_temporary = in_array( $ret_status, $temporary_codes, true );
			return new WP_Error(
				$is_temporary ? 'mtal_payamito_temporary_rejection' : 'mtal_payamito_send_rejected',
				'پیامیتو درخواست ارسال را نپذیرفت. کد وضعیت: ' . $ret_status,
				array(
					'delivery_state' => $is_temporary ? 'not_sent' : 'rejected',
					'retryable' => $is_temporary,
					'provider_code' => $ret_status,
					'provider_ret_status' => $ret_status,
					'provider_ret_message' => $str_ret_status,
					'provider_value' => $provider_value,
				)
			);
		}
		if ( $status_code < 200 || $status_code >= 300 ) {
			return new WP_Error( 'mtal_payamito_http_status', 'پاسخ HTTP پیامیتو ناموفق است؛ نتیجه ارسال نامشخص است.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
		}
		if ( ! is_array( $result ) || ! isset( $result['RetStatus'] ) ) {
			return new WP_Error( 'mtal_payamito_invalid_response', 'پاسخ پیامیتو معتبر نیست؛ نتیجه ارسال نامشخص است.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
		}

		$ret_status = (int) $result['RetStatus'];
		$value = isset( $result['Value'] ) ? trim( (string) $result['Value'] ) : '';
		$str_ret_status = isset( $result['StrRetStatus'] ) && is_scalar( $result['StrRetStatus'] )
			? self::sanitize_diagnostic_value( $result['StrRetStatus'], 300 )
			: '';
		$diagnostic_value = self::sanitize_diagnostic_value( $value, 120 );
		if ( 1 !== $ret_status || '' === $value || '-' === substr( $value, 0, 1 ) ) {
			// RetStatus=1 without a usable provider reference is not safe to retry.
			return new WP_Error(
				'mtal_payamito_acceptance_unconfirmed',
				'پاسخ پیامیتو پذیرش پیامک را به‌طور قطعی تأیید نمی‌کند؛ نتیجه نامشخص است.',
				array(
					'delivery_state' => 'unknown',
					'retryable' => false,
					'provider_ret_status' => $ret_status,
					'provider_ret_message' => $str_ret_status,
					'provider_value' => $diagnostic_value,
				)
			);
		}

		return array(
			'provider_message_id' => $value,
			'provider_ret_status' => $ret_status,
			'provider_ret_message' => $str_ret_status,
			'provider_diagnostics' => array(
				'ret_status' => $ret_status,
				'str_ret_status' => $str_ret_status,
				'value' => $diagnostic_value,
			),
		);
	}

	/**
	 * Sanitize a small provider response field for temporary administrator diagnostics.
	 * This data is returned only to the requesting admin and is never persisted.
	 *
	 * @param mixed $value  Provider response value.
	 * @param int   $length Maximum output length.
	 * @return string
	 */
	private static function sanitize_diagnostic_value( $value, $length ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = sanitize_text_field( (string) $value );
		$value = preg_replace( '/(?<!\d)(?:\+98|0098|98)?0?9\d{9}(?!\d)/u', '[شماره حذف شد]', $value );
		return function_exists( 'mb_substr' )
			? mb_substr( $value, 0, $length, 'UTF-8' )
			: substr( $value, 0, $length );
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
		return new WP_Error( 'mtal_payamito_pattern_unsupported', 'ارسال پیامک پیامیتو در MTAL از طریق متن مستقیم انجام می‌شود و الگو پشتیبانی نمی‌شود.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
	}
}
