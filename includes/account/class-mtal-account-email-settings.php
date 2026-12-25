<?php
/**
 * Central MTAL email transport settings and administrator-requested test mail.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_Email_Settings {
	const ROUTE_OPTION = 'mtal_notification_email_route';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_post_mtal_account_email_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_mtal_account_email_test', array( __CLASS__, 'send_test' ) );
		add_action( 'admin_post_mtal_account_smtp_connection_test', array( __CLASS__, 'test_smtp_connection' ) );
	}

	private static function is_admin() {
		$user = wp_get_current_user();
		return $user instanceof WP_User
			&& in_array( 'administrator', (array) $user->roles, true )
			&& current_user_can( 'manage_options' );
	}

	public static function register_page() {
		add_submenu_page( 'mtal-booking', 'تنظیمات ایمیل MTAL', 'ایمیل و SMTP', 'manage_options', 'mtal-account-email-settings', array( __CLASS__, 'render' ) );
	}

	public static function save() {
		if ( ! self::is_admin() ) {
			wp_die( 'فقط مدیرکل سایت اجازه تغییر تنظیمات ایمیل را دارد.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_account_email_save', 'mtal_account_email_nonce' );
		$route = isset( $_POST['email_route'] ) ? sanitize_key( wp_unslash( $_POST['email_route'] ) ) : 'wp_mail';
		if ( ! in_array( $route, array( 'wp_mail', 'smtp_direct' ), true ) ) {
			wp_die( 'مسیر ایمیل معتبر نیست.', '', array( 'response' => 400 ) );
		}
		$host = isset( $_POST['smtp_host'] ) ? sanitize_text_field( wp_unslash( $_POST['smtp_host'] ) ) : '';
		$port = isset( $_POST['smtp_port'] ) ? absint( $_POST['smtp_port'] ) : 587;
		$encryption = isset( $_POST['smtp_encryption'] ) ? sanitize_key( wp_unslash( $_POST['smtp_encryption'] ) ) : 'tls';
		$username = isset( $_POST['smtp_username'] ) ? sanitize_text_field( wp_unslash( $_POST['smtp_username'] ) ) : '';
		$password = isset( $_POST['smtp_password'] ) && is_string( $_POST['smtp_password'] ) ? trim( wp_unslash( $_POST['smtp_password'] ) ) : '';
		$from_email = isset( $_POST['smtp_from_email'] ) ? sanitize_email( wp_unslash( $_POST['smtp_from_email'] ) ) : '';
		$from_name = isset( $_POST['smtp_from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['smtp_from_name'] ) ) : 'MTAL';
		$old = get_option( MTAL_Account_SMTP_Email_Provider::OPTION_NAME, array() );
		$old = is_array( $old ) ? $old : array();
		if ( 'smtp_direct' === $route ) {
			if ( '' === $host || ! preg_match( '/^[A-Za-z0-9.-]{1,253}$/', $host )
				|| $port < 1 || $port > 65535
				|| ! in_array( $encryption, array( 'tls', 'ssl' ), true )
				|| ! is_email( $from_email )
				|| ( '' !== $username && '' === $password && empty( $old['password'] ) )
				|| ( '' === $username && '' !== $password ) ) {
				wp_die( 'تنظیمات SMTP ناقص یا نامعتبر است؛ میزبان، پورت، رمزنگاری، فرستنده و جفت نام‌کاربری/گذرواژه را بررسی کنید.', '', array( 'response' => 400 ) );
			}
		}
		$clean = array(
			'host' => $host,
			'port' => $port,
			'encryption' => $encryption,
			'username' => $username,
			'from_email' => $from_email,
			'from_name' => $from_name,
		);
		if ( '' !== $password ) {
			$encrypted = MTAL_Account_SMTP_Email_Provider::encrypt_password( $password );
			if ( is_wp_error( $encrypted ) ) {
				wp_die( esc_html( $encrypted->get_error_message() ), '', array( 'response' => 500 ) );
			}
			$clean['password'] = $encrypted;
		} elseif ( ! empty( $old['password'] ) ) {
			$clean['password'] = $old['password'];
		}
		update_option( MTAL_Account_SMTP_Email_Provider::OPTION_NAME, $clean, false );
		update_option( self::ROUTE_OPTION, $route, false );
		$email_otp_enabled = isset( $_POST['enable_customer_email_login'] )
			&& 'yes' === sanitize_key( wp_unslash( $_POST['enable_customer_email_login'] ) );
		if ( class_exists( 'MTAL_Account_Auth_Settings' ) && MTAL_Account_Auth_Settings::is_test_mode_enabled() ) {
			$email_otp_enabled = false;
		}
		update_option( MTAL_Account_Auth_Settings::EMAIL_ENABLE_OPTION, $email_otp_enabled, false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'mtal-account-email-settings', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function test_smtp_connection() {
		if ( ! self::is_admin() ) {
			wp_die( 'فقط مدیرکل سایت اجازه بررسی اتصال SMTP را دارد.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_account_smtp_connection_test', 'mtal_account_smtp_connection_nonce' );
		if ( 'smtp_direct' !== MTAL_Account_Communication::get_email_route() ) {
			wp_die( 'برای آزمون اتصال، ابتدا مسیر SMTP مستقیم را انتخاب و ذخیره کنید.', '', array( 'response' => 400 ) );
		}
		$lock_key = 'mtal_account_smtp_connection_lock_' . get_current_user_id();
		if ( get_transient( $lock_key ) ) {
			wp_die( 'برای جلوگیری از درخواست‌های تکراری، کمی بعد دوباره تلاش کنید.', '', array( 'response' => 429 ) );
		}
		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );
		$result = ( new MTAL_Account_SMTP_Email_Provider() )->test_connection();
		$state = is_wp_error( $result ) ? 'failed' : 'accepted';
		$code = is_wp_error( $result ) ? sanitize_key( $result->get_error_code() ) : '';
		wp_safe_redirect( add_query_arg( array( 'page' => 'mtal-account-email-settings', 'connection_test' => $state, 'error_code' => $code ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function send_test() {
		if ( ! self::is_admin() ) {
			wp_die( 'فقط مدیرکل سایت اجازه ارسال ایمیل آزمایشی را دارد.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_account_email_test', 'mtal_account_email_test_nonce' );
		$recipient = isset( $_POST['test_recipient'] ) ? sanitize_email( wp_unslash( $_POST['test_recipient'] ) ) : '';
		if ( ! is_email( $recipient ) ) {
			wp_die( 'نشانی ایمیل مقصد معتبر نیست.', '', array( 'response' => 400 ) );
		}
		$lock_key = 'mtal_account_email_test_lock_' . get_current_user_id();
		if ( get_transient( $lock_key ) ) {
			wp_die( 'برای جلوگیری از ارسال تکراری، کمی بعد دوباره تلاش کنید.', '', array( 'response' => 429 ) );
		}
		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );
		$result = MTAL_Account_Communication::send( 'email', $recipient, 'این یک پیام آزمایشی از سرویس ایمیل MTAL است.', array( 'subject' => 'آزمایش مسیر ایمیل MTAL', 'purpose' => 'admin_test' ) );
		$data = is_wp_error( $result ) ? $result->get_error_data() : array();
		$data = is_array( $data ) ? $data : array();
		$state = is_wp_error( $result )
			? ( isset( $data['delivery_state'] ) && 'unknown' === $data['delivery_state'] ? 'unknown' : 'failed' )
			: ( isset( $result['delivery_state'] ) ? sanitize_key( $result['delivery_state'] ) : 'unknown' );
		$code = is_wp_error( $result ) ? sanitize_key( $result->get_error_code() ) : '';
		wp_safe_redirect( add_query_arg( array( 'page' => 'mtal-account-email-settings', 'test' => $state, 'error_code' => $code ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render() {
		if ( ! self::is_admin() ) {
			wp_die( 'فقط مدیرکل سایت اجازه دسترسی به تنظیمات ایمیل را دارد.', '', array( 'response' => 403 ) );
		}
		$route = (string) get_option( self::ROUTE_OPTION, 'wp_mail' );
		$email_otp_enabled = class_exists( 'MTAL_Account_Auth_Settings' ) && MTAL_Account_Auth_Settings::is_live_email_enabled();
		$s = get_option( MTAL_Account_SMTP_Email_Provider::OPTION_NAME, array() );
		$s = is_array( $s ) ? $s : array();
		echo '<div class="wrap"><h1>تنظیمات مرکزی ایمیل MTAL</h1>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success"><p>تنظیمات مسیر ایمیل ذخیره شد. ذخیره تنظیمات به‌تنهایی هیچ ایمیلی ارسال نمی‌کند.</p></div>';
		}
		if ( isset( $_GET['connection_test'] ) ) {
			$connection_state = sanitize_key( wp_unslash( $_GET['connection_test'] ) );
			$connection_message = 'accepted' === $connection_state
				? 'اتصال و احراز هویت SMTP موفق بود؛ هیچ ایمیلی ارسال نشد.'
				: 'اتصال SMTP موفق نبود. کد خطا: ' . ( isset( $_GET['error_code'] ) ? sanitize_key( wp_unslash( $_GET['error_code'] ) ) : 'unknown' );
			echo '<div class="notice ' . ( 'accepted' === $connection_state ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $connection_message ) . '</p></div>';
		}
		if ( isset( $_GET['test'] ) ) {
			$state = sanitize_key( wp_unslash( $_GET['test'] ) );
			$message = 'accepted' === $state
				? 'درخواست ایمیل توسط مسیر انتخاب‌شده پذیرفته شد؛ تحویل به Inbox باید جداگانه بررسی شود.'
				: ( 'unknown' === $state ? 'نتیجه ارسال نامشخص است؛ پیش از تلاش مجدد، گزارش سرور ایمیل را بررسی کنید.' : 'ارسال ایمیل پذیرفته نشد. کد خطا: ' . ( isset( $_GET['error_code'] ) ? sanitize_key( wp_unslash( $_GET['error_code'] ) ) : 'unknown' ) );
			echo '<div class="notice ' . ( 'accepted' === $state ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $message ) . '</p></div>';
		}
		echo '<p>این سرویس مرکزی برای OTP و اعلان‌های ایمیلی MTAL استفاده می‌شود. هیچ مسیر جایگزینی خودکار نیست.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mtal_account_email_save">';
		wp_nonce_field( 'mtal_account_email_save', 'mtal_account_email_nonce' );
		echo '<table class="form-table"><tbody><tr><th>مسیر ارسال</th><td><select name="email_route">';
		echo '<option value="wp_mail" ' . selected( $route, 'wp_mail', false ) . '>WordPress wp_mail (قابل اتصال به افزونه SMTP)</option>';
		echo '<option value="smtp_direct" ' . selected( $route, 'smtp_direct', false ) . '>SMTP مستقیم MTAL</option>';
		echo '</select><p class="description">مسیر API تا زمان انتخاب و پیاده‌سازی یک سرویس‌دهنده مشخص، قابل انتخاب نیست.</p></td></tr>';
		echo '<tr><th>SMTP Host</th><td><input class="regular-text" name="smtp_host" value="' . esc_attr( isset( $s['host'] ) ? $s['host'] : '' ) . '" autocomplete="off"></td></tr>';
		echo '<tr><th>Port</th><td><input type="number" min="1" max="65535" name="smtp_port" value="' . esc_attr( isset( $s['port'] ) ? $s['port'] : 587 ) . '"></td></tr>';
		echo '<tr><th>Encryption</th><td><select name="smtp_encryption"><option value="tls" ' . selected( isset( $s['encryption'] ) ? $s['encryption'] : 'tls', 'tls', false ) . '>STARTTLS</option><option value="ssl" ' . selected( isset( $s['encryption'] ) ? $s['encryption'] : '', 'ssl', false ) . '>SSL/TLS</option></select></td></tr>';
		echo '<tr><th>Username</th><td><input class="regular-text" name="smtp_username" value="' . esc_attr( isset( $s['username'] ) ? $s['username'] : '' ) . '" autocomplete="off"></td></tr>';
		echo '<tr><th>Password</th><td><input type="password" class="regular-text" name="smtp_password" value="" autocomplete="new-password"><p class="description">گذرواژه ذخیره‌شده نمایش داده نمی‌شود؛ برای حفظ مقدار فعلی این فیلد را خالی بگذارید.</p></td></tr>';
		echo '<tr><th>From Email</th><td><input type="email" class="regular-text" name="smtp_from_email" value="' . esc_attr( isset( $s['from_email'] ) ? $s['from_email'] : '' ) . '"></td></tr>';
		echo '<tr><th>From Name</th><td><input class="regular-text" name="smtp_from_name" value="' . esc_attr( isset( $s['from_name'] ) ? $s['from_name'] : 'MTAL' ) . '"></td></tr>';
		echo '<tr><th>ارسال Email OTP ورود</th><td>';
		echo '<label><input type="checkbox" name="enable_customer_email_login" value="yes" ' . checked( $email_otp_enabled, true, false ) . '> فعال‌کردن ارسال واقعی کد ورود به ایمیل‌های تأییدشده MTAL</label>';
		echo '<p class="description">این گزینه مستقل از آزمون ایمیل است. با فعال‌کردن و ذخیره آن، درخواست OTP ورود به ایمیل تأییدشده از مسیر انتخاب‌شده در بالا ارسال می‌شود. پیش‌فرض خاموش است؛ در حالت Fake Staging ارسال واقعی ایمیل مسدود می‌ماند.</p>';
		echo '</td></tr></tbody></table>';
		submit_button( 'ذخیره تنظیمات ایمیل' );
		echo '</form><hr><h2>بررسی اتصال SMTP بدون ارسال ایمیل</h2><p>این آزمون فقط اتصال و احراز هویت را بررسی می‌کند و هیچ ایمیلی ارسال نمی‌کند. فقط وقتی مسیر SMTP مستقیم انتخاب و ذخیره شده باشد فعال است.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mtal_account_smtp_connection_test">';
		wp_nonce_field( 'mtal_account_smtp_connection_test', 'mtal_account_smtp_connection_nonce' );
		$connection_button_attributes = 'smtp_direct' !== $route ? array( 'disabled' => 'disabled' ) : array();
		submit_button( 'آزمون اتصال SMTP (بدون ارسال ایمیل)', 'secondary', 'submit', false, $connection_button_attributes );
		echo '</form><hr><h2>ارسال ایمیل آزمایشی</h2><p>با فشردن دکمه زیر، یک ایمیل واقعی به نشانی واردشده ارسال می‌شود. این کار فقط با اقدام صریح مدیرکل انجام می‌شود.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mtal_account_email_test">';
		wp_nonce_field( 'mtal_account_email_test', 'mtal_account_email_test_nonce' );
		echo '<input type="email" name="test_recipient" class="regular-text" required placeholder="you@example.com"> ';
		submit_button( 'ارسال ایمیل آزمایشی واقعی', 'secondary', 'submit', false );
		echo '</form></div>';
	}
}
