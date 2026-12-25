<?php
/**
 * MTAL-owned direct SMTP email transport.
 *
 * Uses the PHPMailer version bundled with WordPress. Credentials are encrypted
 * at rest and never included in diagnostics.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_SMTP_Email_Provider implements MTAL_Account_Communication_Provider_Interface {
	const OPTION_NAME = 'mtal_account_smtp_email_settings';

	public static function encrypt_password( $password ) {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'random_bytes' ) ) {
			return new WP_Error( 'mtal_smtp_encryption_unavailable', 'رمزگذاری گذرواژه SMTP در این سرور در دسترس نیست.' );
		}
		try {
			$iv = random_bytes( 12 );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'mtal_smtp_encryption_failed', 'ساخت داده تصادفی برای رمزگذاری گذرواژه SMTP انجام نشد.' );
		}
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-account-smtp-credentials-v1', true );
		$tag = '';
		$ciphertext = openssl_encrypt( (string) $password, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ciphertext || 16 !== strlen( $tag ) ) {
			return new WP_Error( 'mtal_smtp_encryption_failed', 'رمزگذاری گذرواژه SMTP انجام نشد.' );
		}
		return 'enc:v1:' . base64_encode( $iv . $tag . $ciphertext );
	}

	private static function decrypt_password( $stored ) {
		if ( 0 !== strpos( (string) $stored, 'enc:v1:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'mtal_smtp_credentials_invalid', 'گذرواژه SMTP رمزگذاری‌شده معتبر یا قابل خواندن نیست.' );
		}
		$raw = base64_decode( substr( (string) $stored, 7 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return new WP_Error( 'mtal_smtp_credentials_corrupt', 'ساختار گذرواژه SMTP معتبر نیست.' );
		}
		$iv = substr( $raw, 0, 12 );
		$tag = substr( $raw, 12, 16 );
		$ciphertext = substr( $raw, 28 );
		$key = hash_hmac( 'sha256', wp_salt( 'auth' ), 'mtal-account-smtp-credentials-v1', true );
		$password = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '' );
		return false === $password
			? new WP_Error( 'mtal_smtp_credentials_decryption_failed', 'گذرواژه SMTP قابل رمزگشایی نیست؛ آن را دوباره ثبت کنید.' )
			: $password;
	}

	private function settings() {
		$settings = get_option( self::OPTION_NAME, array() );
		return is_array( $settings ) ? $settings : array();
	}

	public function is_available() {
		$settings = $this->settings();
		if ( empty( $settings['host'] ) || empty( $settings['port'] )
			|| empty( $settings['from_email'] ) || ! is_email( $settings['from_email'] )
			|| ! in_array( isset( $settings['encryption'] ) ? $settings['encryption'] : '', array( 'tls', 'ssl' ), true ) ) {
			return false;
		}
		if ( ! empty( $settings['username'] ) ) {
			if ( empty( $settings['password'] ) || is_wp_error( self::decrypt_password( $settings['password'] ) ) ) {
				return false;
			}
		}
		return class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' )
			|| file_exists( ABSPATH . WPINC . '/PHPMailer/PHPMailer.php' );
	}

	private function load_phpmailer() {
		if ( class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
			return true;
		}
		$base = ABSPATH . WPINC . '/PHPMailer/';
		foreach ( array( 'Exception.php', 'PHPMailer.php', 'SMTP.php' ) as $file ) {
			if ( ! file_exists( $base . $file ) ) {
				return new WP_Error( 'mtal_smtp_library_missing', 'کتابخانه SMTP همراه وردپرس در دسترس نیست.' );
			}
			require_once $base . $file;
		}
		return class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' );
	}

	/**
	 * Verify the SMTP connection and authentication without sending an email.
	 *
	 * @return array|WP_Error
	 */
	public function test_connection() {
		if ( ! $this->is_available() ) {
			return new WP_Error( 'mtal_smtp_not_configured', 'تنظیمات SMTP کامل یا معتبر نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$loaded = $this->load_phpmailer();
		if ( is_wp_error( $loaded ) || true !== $loaded ) {
			return is_wp_error( $loaded ) ? $loaded : new WP_Error( 'mtal_smtp_library_missing', 'کتابخانه SMTP همراه وردپرس در دسترس نیست.' );
		}
		$settings = $this->settings();
		$password = '';
		if ( ! empty( $settings['username'] ) ) {
			$password = self::decrypt_password( $settings['password'] );
			if ( is_wp_error( $password ) ) {
				return $password;
			}
		}
		try {
			$mailer_class = 'PHPMailer\\PHPMailer\\PHPMailer';
			$mailer = new $mailer_class( true );
			$mailer->isSMTP();
			$mailer->Host = (string) $settings['host'];
			$mailer->Port = absint( $settings['port'] );
			$mailer->SMTPAuth = '' !== (string) ( isset( $settings['username'] ) ? $settings['username'] : '' );
			$mailer->Username = (string) ( isset( $settings['username'] ) ? $settings['username'] : '' );
			$mailer->Password = (string) $password;
			$mailer->SMTPSecure = 'ssl' === $settings['encryption']
				? $mailer_class::ENCRYPTION_SMTPS
				: $mailer_class::ENCRYPTION_STARTTLS;
			$mailer->SMTPAutoTLS = true;
			$mailer->SMTPOptions = array( 'ssl' => array( 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false ) );
			$mailer->Timeout = 15;
			$mailer->SMTPDebug = 0;
			if ( ! $mailer->smtpConnect() ) {
				return new WP_Error( 'mtal_smtp_connection_failed', 'اتصال یا احراز هویت SMTP موفق نبود؛ هیچ ایمیلی ارسال نشد.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
			}
			$mailer->smtpClose();
			return array( 'delivery_state' => 'accepted', 'provider' => 'smtp_direct_connection' );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'mtal_smtp_connection_failed', 'اتصال یا احراز هویت SMTP موفق نبود؛ هیچ ایمیلی ارسال نشد.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
	}

	public function send( $recipient, $message, $context = array() ) {
		$recipient = is_string( $recipient ) ? sanitize_email( $recipient ) : '';
		$message = is_string( $message ) ? trim( $message ) : '';
		if ( ! is_email( $recipient ) || '' === $message ) {
			return new WP_Error( 'mtal_smtp_email_invalid', 'مقصد یا محتوای ایمیل معتبر نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$settings = $this->settings();
		if ( ! $this->is_available() ) {
			return new WP_Error( 'mtal_smtp_not_configured', 'تنظیمات SMTP کامل یا معتبر نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$loaded = $this->load_phpmailer();
		if ( is_wp_error( $loaded ) || true !== $loaded ) {
			return is_wp_error( $loaded ) ? $loaded : new WP_Error( 'mtal_smtp_library_missing', 'کتابخانه SMTP همراه وردپرس در دسترس نیست.' );
		}
		$password = '';
		if ( ! empty( $settings['username'] ) ) {
			$password = self::decrypt_password( $settings['password'] );
			if ( is_wp_error( $password ) ) {
				return $password;
			}
		}
		$subject = isset( $context['subject'] ) && is_string( $context['subject'] )
			? sanitize_text_field( $context['subject'] )
			: 'کد یک‌بارمصرف MTAL';

		try {
			$mailer_class = 'PHPMailer\\PHPMailer\\PHPMailer';
			$mailer = new $mailer_class( true );
			$mailer->isSMTP();
			$mailer->Host = (string) $settings['host'];
			$mailer->Port = absint( $settings['port'] );
			$mailer->SMTPAuth = '' !== (string) ( isset( $settings['username'] ) ? $settings['username'] : '' );
			$mailer->Username = (string) ( isset( $settings['username'] ) ? $settings['username'] : '' );
			$mailer->Password = (string) $password;
			$mailer->SMTPSecure = 'ssl' === $settings['encryption']
				? $mailer_class::ENCRYPTION_SMTPS
				: $mailer_class::ENCRYPTION_STARTTLS;
			$mailer->SMTPAutoTLS = true;
			$mailer->SMTPOptions = array(
				'ssl' => array(
					'verify_peer' => true,
					'verify_peer_name' => true,
					'allow_self_signed' => false,
				),
			);
			$mailer->Timeout = 15;
			$mailer->SMTPKeepAlive = false;
			$mailer->SMTPDebug = 0;
			$mailer->CharSet = 'UTF-8';
			$mailer->isHTML( false );
			$mailer->setFrom( (string) $settings['from_email'], isset( $settings['from_name'] ) ? (string) $settings['from_name'] : 'MTAL' );
			$mailer->addAddress( $recipient );
			$mailer->Subject = $subject;
			$mailer->Body = $message;
			$sent = $mailer->send();
			if ( true !== $sent ) {
				return new WP_Error( 'mtal_smtp_acceptance_unconfirmed', 'سرور SMTP پذیرش ایمیل را تأیید نکرد؛ نتیجه ارسال باید بررسی شود.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
			}
			return array( 'delivery_state' => 'accepted', 'provider' => 'smtp_direct' );
		} catch ( Throwable $exception ) {
			// A connection error can occur after the remote server accepted DATA.
			return new WP_Error( 'mtal_smtp_delivery_uncertain', 'ارسال از طریق SMTP با خطا روبه‌رو شد؛ برای جلوگیری از ارسال تکراری، نتیجه باید در گزارش سرور ایمیل بررسی شود.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
		}
	}
}
