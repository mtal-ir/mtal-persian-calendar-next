<?php
/**
 * Administrator controls for customer OTP login and isolated browser testing.
 *
 * The fake browser provider is restricted to f.alachiqh.ir and one explicitly
 * configured test customer. It never stores or returns a generated OTP value.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_Auth_Settings {
	const ENABLE_OPTION = 'mtal_account_auth_sms_enabled';
	const EMAIL_ENABLE_OPTION = 'mtal_account_auth_email_enabled';
	const TEST_MODE_OPTION = 'mtal_account_auth_fake_test_mode';
	const TEST_MOBILE_OPTION = 'mtal_account_auth_fake_test_mobile';
	const TEST_EMAIL_OPTION = 'mtal_account_auth_fake_test_email';
	const TEST_HOST = 'f.alachiqh.ir';
	const TEST_CODE = '24681';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_post_mtal_account_auth_save_settings', array( __CLASS__, 'save_settings' ) );
		add_filter( 'mtal_account_communication_provider_for_context', array( __CLASS__, 'filter_provider' ), 20, 3 );
		add_filter( 'mtal_account_otp_generated_code', array( __CLASS__, 'filter_generated_code' ), 20, 4 );
	}

	public static function is_test_host() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return self::TEST_HOST === $host;
	}

	public static function get_test_mobile() {
		if ( ! class_exists( 'MTAL_Customer_Registry' ) ) {
			return '';
		}
		$mobile = MTAL_Customer_Registry::normalize_phone( (string) get_option( self::TEST_MOBILE_OPTION, '' ) );
		return is_wp_error( $mobile ) ? '' : (string) $mobile;
	}

	public static function get_test_email() {
		$email = sanitize_email( (string) get_option( self::TEST_EMAIL_OPTION, '' ) );
		return is_email( $email ) ? strtolower( $email ) : '';
	}

	public static function is_test_email( $email ) {
		$email = strtolower( sanitize_email( (string) $email ) );
		return self::is_test_mode_enabled() && '' !== self::get_test_email()
			&& is_email( $email ) && hash_equals( self::get_test_email(), $email );
	}

	public static function is_test_mode_enabled() {
		return self::is_test_host()
			&& 'yes' === (string) get_option( self::TEST_MODE_OPTION, 'no' )
			&& '' !== self::get_test_mobile();
	}

	public static function is_live_sms_enabled() {
		$value = get_option( self::ENABLE_OPTION, false );
		return true === $value || 1 === $value || '1' === $value || 'yes' === $value;
	}

	public static function is_live_email_enabled() {
		$value = get_option( self::EMAIL_ENABLE_OPTION, false );
		return ! self::is_test_mode_enabled() && ( true === $value || 1 === $value || '1' === $value || 'yes' === $value );
	}

	public static function is_channel_enabled( $channel, $destination = '' ) {
		if ( 'sms' === $channel ) {
			return self::is_test_mode_enabled() ? self::is_test_mobile( $destination ) : self::is_live_sms_enabled();
		}
		if ( 'email' === $channel ) {
			return self::is_test_mode_enabled() ? self::is_test_email( $destination ) : self::is_live_email_enabled();
		}
		return false;
	}

	public static function is_login_enabled() {
		return self::is_test_mode_enabled() || self::is_live_sms_enabled() || self::is_live_email_enabled();
	}

	public static function is_test_mobile( $mobile ) {
		if ( ! self::is_test_mode_enabled() || ! class_exists( 'MTAL_Customer_Registry' ) ) {
			return false;
		}
		$normalized = MTAL_Customer_Registry::normalize_phone( (string) $mobile );
		if ( is_wp_error( $normalized ) ) {
			return false;
		}
		return hash_equals( self::get_test_mobile(), (string) $normalized );
	}

	/**
	 * Use a known code only for the one staging test identity. The OTP engine
	 * still stores only its keyed hash, never this code itself.
	 */
	public static function filter_generated_code( $code, $purpose, $subject, $destinations ) {
		if ( ! in_array( $purpose, array( 'login', 'email_verification' ), true ) || ! self::is_test_mode_enabled() || ! is_array( $destinations ) || empty( $destinations ) ) {
			return $code;
		}
		if ( 'email_verification' === $purpose && ( empty( $destinations['email'] ) || isset( $destinations['sms'] ) ) ) {
			return $code;
		}
		if ( isset( $destinations['sms'] ) && ! self::is_test_mobile( $destinations['sms'] ) ) {
			return $code;
		}
		if ( isset( $destinations['email'] ) && ! self::is_test_email( $destinations['email'] ) ) {
			return $code;
		}
		return self::TEST_CODE;
	}

	/**
	 * Intercept only customer-login SMS for the configured staging test mobile.
	 * All other channels, purposes, numbers and notification traffic retain
	 * their originally selected provider.
	 */
	public static function filter_provider( $provider, $channel, $context ) {
		if ( ! self::is_test_mode_enabled() || ! is_array( $context )
			|| ! in_array( ( isset( $context['purpose'] ) ? $context['purpose'] : '' ), array( 'login', 'email_verification' ), true ) ) {
			return $provider;
		}
		$destinations = isset( $context['flow_destinations'] ) && is_array( $context['flow_destinations'] ) ? $context['flow_destinations'] : array();
		if ( 'email_verification' === $context['purpose'] ) {
			return 'email' === $channel && ! empty( $destinations['email'] ) && self::is_test_email( $destinations['email'] )
				? new MTAL_Account_Auth_Fake_Browser_Provider()
				: new WP_Error( 'mtal_account_fake_provider_rejected', 'این مقصد در حالت آزمایشی مجاز نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		if ( 'sms' === $channel && ! empty( $destinations['sms'] ) && self::is_test_mobile( $destinations['sms'] ) ) {
			return new MTAL_Account_Auth_Fake_Browser_Provider();
		}
		if ( 'email' === $channel && ! empty( $destinations['email'] ) && self::is_test_email( $destinations['email'] ) ) {
			return new MTAL_Account_Auth_Fake_Browser_Provider();
		}
		// Test mode blocks every other login channel/destination; no real delivery fallback.
		return new WP_Error( 'mtal_account_fake_provider_rejected', 'این مقصد در حالت آزمایشی مجاز نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
	}

	public static function register_page() {
		add_submenu_page(
			'mtal-booking',
			'ورود حساب MTAL',
			'ورود حساب MTAL',
			'manage_options',
			'mtal-account-auth-settings',
			array( __CLASS__, 'render_page' )
		);
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه تغییر تنظیمات ورود مشتری را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_account_auth_save_settings', 'mtal_account_auth_settings_nonce' );

		$test_mode = self::is_test_host()
			&& isset( $_POST['fake_test_mode'] )
			&& 'yes' === sanitize_key( wp_unslash( $_POST['fake_test_mode'] ) );

		if ( $test_mode ) {
			$raw_mobile = isset( $_POST['fake_test_mobile'] ) ? sanitize_text_field( wp_unslash( $_POST['fake_test_mobile'] ) ) : '';
			$mobile = class_exists( 'MTAL_Customer_Registry' )
				? MTAL_Customer_Registry::normalize_phone( $raw_mobile )
				: new WP_Error( 'mtal_account_test_mobile_unavailable', 'سرویس هویت مشتری در دسترس نیست.' );
			if ( is_wp_error( $mobile ) || '' === (string) $mobile ) {
				$redirect = add_query_arg(
					array( 'page' => 'mtal-account-auth-settings', 'mtal_auth_settings_error' => 'test_mobile' ),
					admin_url( 'admin.php' )
				);
				wp_safe_redirect( $redirect );
				exit;
			}
			$test_email = isset( $_POST['fake_test_email'] ) ? strtolower( sanitize_email( wp_unslash( $_POST['fake_test_email'] ) ) ) : '';
			if ( '' !== $test_email && ! is_email( $test_email ) ) {
				wp_die( 'ایمیل آزمایشی معتبر نیست.', '', array( 'response' => 400 ) );
			}
			update_option( self::TEST_MOBILE_OPTION, (string) $mobile, false );
			update_option( self::TEST_EMAIL_OPTION, $test_email, false );
			update_option( self::TEST_MODE_OPTION, 'yes', false );
			// Test mode and live delivery are mutually exclusive.
			update_option( self::ENABLE_OPTION, false, false );
			update_option( self::EMAIL_ENABLE_OPTION, false, false );
		} else {
			$enabled = isset( $_POST['enable_customer_sms_login'] )
				&& 'yes' === sanitize_key( wp_unslash( $_POST['enable_customer_sms_login'] ) );
			update_option( self::TEST_MODE_OPTION, 'no', false );
			update_option( self::ENABLE_OPTION, $enabled, false );
			// Email OTP is managed only from the central Email & SMTP settings page.
		}

		$redirect = add_query_arg(
			array( 'page' => 'mtal-account-auth-settings', 'mtal_auth_settings_saved' => '1' ),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$test_host = self::is_test_host();
		$test_mode = self::is_test_mode_enabled();
		$live_enabled = ! $test_mode && self::is_live_sms_enabled();
		$email_live_enabled = ! $test_mode && self::is_live_email_enabled();
		$test_mobile = self::get_test_mobile();
		$test_email = self::get_test_email();

		echo '<div class="wrap"><h1>ورود حساب MTAL با کد یک‌بارمصرف</h1>';
		if ( isset( $_GET['mtal_auth_settings_saved'] ) && '1' === (string) wp_unslash( $_GET['mtal_auth_settings_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>تنظیمات ورود مشتری ذخیره شد.</p></div>';
		}
		if ( isset( $_GET['mtal_auth_settings_error'] ) && 'test_mobile' === sanitize_key( wp_unslash( $_GET['mtal_auth_settings_error'] ) ) ) {
			echo '<div class="notice notice-error"><p>برای فعال‌کردن حالت آزمایشی، شماره موبایل معتبر و ثبت‌شده در MTAL وارد کنید. تنظیمات قبلی تغییر نکرد.</p></div>';
		}

		echo '<p>ارسال واقعی OTP از طریق SMS و Email به‌صورت پیش‌فرض خاموش است. هر کانال فقط با انتخاب آگاهانه مدیرکل فعال می‌شود.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_account_auth_save_settings">';
		wp_nonce_field( 'mtal_account_auth_save_settings', 'mtal_account_auth_settings_nonce' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">ارسال واقعی پیامک OTP</th><td>';
		echo '<label><input type="checkbox" name="enable_customer_sms_login" value="yes" ' . checked( $live_enabled, true, false ) . '> فعال‌کردن ارسال واقعی SMS OTP برای ورود حساب‌های MTAL</label>';
		echo '<p class="description">با فعال‌کردن این گزینه، OTP از مسیر پیامک مرکزی MTAL ارسال می‌شود. در حالت Fake Staging این مسیر واقعی خاموش می‌ماند.</p>';
		echo '</td></tr>';
		echo '<tr><th scope="row">ارسال واقعی ایمیل OTP</th><td>';
		echo '<strong>' . ( $email_live_enabled ? 'فعال' : 'غیرفعال' ) . '</strong>';
		echo '<p class="description">فعال‌سازی و مدیریت ارسال Email OTP فقط از صفحه مرکزی «ایمیل و SMTP» انجام می‌شود. مسیر پیش‌فرض wp_mail است و هیچ fallback پنهانی به SMS یا مسیر دیگری انجام نمی‌شود.</p>';
		echo '</td></tr>';

		if ( $test_host ) {
			echo '<tr><th scope="row">حالت آزمایشی مرورگر</th><td>';
			echo '<label><input type="checkbox" name="fake_test_mode" value="yes" ' . checked( $test_mode, true, false ) . '> فعال‌کردن Fake Provider برای یک شماره تست</label>';
			echo '<p class="description">این حالت فقط روی f.alachiqh.ir معتبر است، ارسال واقعی ندارد و فقط برای شماره‌ای کار می‌کند که در فیلد زیر ثبت می‌کنید. فعال‌کردن آن، ارسال واقعی پیامک ورود را خاموش می‌کند.</p>';
			echo '<label for="mtal-account-auth-test-mobile">شماره موبایل حساب تست</label><br>';
			echo '<input id="mtal-account-auth-test-mobile" type="tel" class="regular-text" name="fake_test_mobile" value="' . esc_attr( $test_mobile ) . '" placeholder="09xxxxxxxxx"><br>';
			echo '<label for="mtal-account-auth-test-email">ایمیل تأییدشده حساب تست (اختیاری)</label><br>';
			echo '<input id="mtal-account-auth-test-email" type="email" class="regular-text" name="fake_test_email" value="' . esc_attr( $test_email ) . '" placeholder="test@example.com">';
			if ( $test_mode ) {
				echo '<p class="description"><strong>کد ثابت آزمایشی: ' . esc_html( self::TEST_CODE ) . '</strong> — این کد فقط برای همین شماره در همین Staging پذیرفته می‌شود و در دیتابیس ذخیره نمی‌شود.</p>';
			}
			echo '</td></tr>';
		} else {
			echo '<tr><th scope="row">حالت آزمایشی مرورگر</th><td><p>این قابلیت فقط روی f.alachiqh.ir در دسترس است؛ در این میزبان هیچ گزینه Fake Provider قابل فعال‌سازی نیست.</p></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( 'ذخیره تنظیمات ورود مشتری' );
		echo '</form></div>';
	}
}

final class MTAL_Account_Auth_Fake_Browser_Provider implements MTAL_Account_Communication_Provider_Interface {
	public function is_available() {
		return MTAL_Account_Auth_Settings::is_test_mode_enabled();
	}

	public function send( $recipient, $message, $context = array() ) {
		if ( ! $this->is_available() || ! is_array( $context )
			|| ! in_array( ( isset( $context['purpose'] ) ? $context['purpose'] : '' ), array( 'login', 'email_verification' ), true ) ) {
			return new WP_Error( 'mtal_account_fake_provider_rejected', 'درخواست Fake Provider خارج از محدوده آزمایش مجاز است.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		$destinations = isset( $context['flow_destinations'] ) && is_array( $context['flow_destinations'] ) ? $context['flow_destinations'] : array();
		$sms_allowed = ! empty( $destinations['sms'] ) && MTAL_Account_Auth_Settings::is_test_mobile( $destinations['sms'] )
			&& MTAL_Account_Auth_Settings::is_test_mobile( $recipient );
		$email_allowed = ! empty( $destinations['email'] ) && MTAL_Account_Auth_Settings::is_test_email( $destinations['email'] )
			&& MTAL_Account_Auth_Settings::is_test_email( $recipient );
		if ( ! $sms_allowed && ! $email_allowed ) {
			return new WP_Error( 'mtal_account_fake_provider_rejected', 'درخواست Fake Provider خارج از محدوده آزمایش مجاز است.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		return array(
			'provider' => 'mtal_account_auth_fake_browser',
			'delivery_state' => 'accepted',
		);
	}
}
