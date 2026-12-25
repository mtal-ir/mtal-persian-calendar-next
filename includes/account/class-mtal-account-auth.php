<?php
/**
 * MTAL customer OTP login flow.
 *
 * This controller authenticates only an already-linked customer account.
 * It never creates users, changes roles, or infers identity from Nias metadata.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_Auth {

	const NONCE_ACTION = 'mtal_account_customer_login';
	const REQUEST_ACTION = 'mtal_account_request_customer_login_otp';
	const VERIFY_ACTION = 'mtal_account_verify_customer_login_otp';

	public static function init() {
		add_shortcode( 'mtal_account_login', array( __CLASS__, 'render_login_form' ) );
		add_action( 'wp_ajax_nopriv_' . self::REQUEST_ACTION, array( __CLASS__, 'ajax_request_login_otp' ) );
		add_action( 'wp_ajax_' . self::REQUEST_ACTION, array( __CLASS__, 'ajax_request_login_otp' ) );
		add_action( 'wp_ajax_nopriv_' . self::VERIFY_ACTION, array( __CLASS__, 'ajax_verify_login_otp' ) );
		add_action( 'wp_ajax_' . self::VERIFY_ACTION, array( __CLASS__, 'ajax_verify_login_otp' ) );
	}

	/**
	 * MTAL Account mode is authoritative once this controller is loaded.
	 * Legacy provider metadata must not silently authenticate or link identities.
	 */
	public static function is_active() {
		return true;
	}

	/**
	 * Live SMS delivery is opt-in. The default remains disabled until a
	 * dedicated administrator setting is implemented and explicitly enabled.
	 */
	private static function is_login_sms_enabled() {
		$enabled = class_exists( 'MTAL_Account_Auth_Settings' )
			? MTAL_Account_Auth_Settings::is_login_enabled()
			: (bool) get_option( 'mtal_account_auth_sms_enabled', false );
		return (bool) apply_filters( 'mtal_account_auth_sms_enabled', $enabled );
	}

	/**
	 * Render the customer login entry point.
	 */
	public static function render_login_form() {
		if ( ! self::is_login_sms_enabled() ) {
			return '<div class="mtal-account-auth-notice" role="status">ورود پیامکی هنوز برای این سایت فعال نشده است.</div>';
		}
		if ( is_user_logged_in() ) {
			$account_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' );
			return '<div class="mtal-account-auth-notice" role="status">شما وارد حساب کاربری شده‌اید. <a href="' . esc_url( $account_url ) . '">رفتن به حساب کاربری</a></div>';
		}

		$script_path = MTAL_PC_PATH . 'assets/js/mtal-account-auth.js';
		$script_url  = MTAL_PC_URL . 'assets/js/mtal-account-auth.js';
		wp_enqueue_script( 'mtal-account-auth', $script_url, array(), file_exists( $script_path ) ? (string) filemtime( $script_path ) : MTAL_PC_VERSION, true );

		$style_path = MTAL_PC_PATH . 'assets/css/mtal-account-auth.css';
		$style_url  = MTAL_PC_URL . 'assets/css/mtal-account-auth.css';
		wp_enqueue_style( 'mtal-account-auth', $style_url, array(), file_exists( $style_path ) ? (string) filemtime( $style_path ) : MTAL_PC_VERSION );

		$default_redirect = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' );
		$redirect         = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( wp_unslash( $_GET['redirect_to'] ), $default_redirect ) : $default_redirect;
		$config           = array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( self::NONCE_ACTION ),
			'redirect' => $redirect,
		);
		wp_add_inline_script( 'mtal-account-auth', 'window.MTALAccountAuth = ' . wp_json_encode( $config ) . ';', 'before' );

		ob_start();
		?>
		<section class="mtal-account-auth" dir="rtl">
			<form class="mtal-account-auth__form" novalidate>
				<div class="mtal-account-auth__status" data-status role="status" aria-live="polite"></div>
				<div class="mtal-account-auth__field">
					<label for="mtal-account-mobile">شماره موبایل</label>
					<input id="mtal-account-mobile" name="mobile" type="tel" inputmode="tel" autocomplete="tel" placeholder="۰۹۱۲۱۲۳۴۵۶۷" required>
				</div>
				<div class="mtal-account-auth__otp" data-otp-step hidden>
					<label for="mtal-account-otp">کد یک‌بارمصرف</label>
					<input id="mtal-account-otp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9۰-۹٠-٩]{6}" maxlength="6" placeholder="کد ۶ رقمی">
				</div>
				<div class="mtal-account-auth__actions">
					<button type="button" data-request>دریافت کد ورود</button>
					<button type="submit" data-verify hidden>تأیید کد و ورود</button>
					<button type="button" data-change hidden>تغییر شماره</button>
				</div>
			</form>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Resolve only an existing, active MTAL customer-account mapping.
	 *
	 * @return array|false
	 */
	private static function resolve_customer_account( $raw_mobile ) {
		if ( ! class_exists( 'MTAL_Customer_Registry' ) ) {
			return false;
		}
		$mobile = MTAL_Customer_Registry::normalize_phone( $raw_mobile );
		if ( is_wp_error( $mobile ) ) {
			return false;
		}
		if ( class_exists( 'MTAL_Account_Auth_Settings' )
			&& MTAL_Account_Auth_Settings::is_test_mode_enabled()
			&& ! MTAL_Account_Auth_Settings::is_test_mobile( $mobile ) ) {
			return false;
		}
		$customer = MTAL_Customer_Registry::get_by_phone( $mobile );
		if ( ! $customer || is_wp_error( $customer ) ) {
			return false;
		}
		$mapping = MTAL_Customer_Registry::get_active_account( $customer->id );
		if ( ! $mapping || empty( $mapping->wp_user_id ) ) {
			return false;
		}
		$user = get_userdata( absint( $mapping->wp_user_id ) );
		if ( ! self::is_customer_account( $user ) ) {
			return false;
		}
		return array(
			'mobile'   => $mobile,
			'customer' => $customer,
			'mapping'  => $mapping,
			'user'     => $user,
		);
	}

	/**
	 * Keep privileged and accommodation-manager accounts out of customer login.
	 */
	private static function is_customer_account( $user ) {
		if ( ! $user instanceof WP_User || ! $user->exists() ) {
			return false;
		}
		$roles = (array) $user->roles;
		$blocked_roles = array( 'administrator', 'editor', 'shop_manager', 'mtal_accommodation_manager' );
		if ( array_intersect( $blocked_roles, $roles ) ) {
			return false;
		}
		if ( user_can( $user, 'manage_options' ) || user_can( $user, 'edit_users' ) || user_can( $user, 'promote_users' ) || user_can( $user, 'manage_woocommerce' ) ) {
			return false;
		}
		if ( function_exists( 'is_super_admin' ) && is_super_admin( $user->ID ) ) {
			return false;
		}
		$allowed_roles = array( 'customer', 'subscriber' );
		return ! empty( $roles ) && empty( array_diff( $roles, $allowed_roles ) ) && (bool) array_intersect( $allowed_roles, $roles );
	}

	private static function generic_login_message() {
		return 'اگر این شماره به حساب مشتری فعال متصل باشد و سرویس ارسال در دسترس باشد، کد ورود ارسال می‌شود.';
	}

	private static function generic_verify_error() {
		return new WP_Error( 'mtal_account_login_invalid', 'کد معتبر نیست یا ورود امکان‌پذیر نشد. دوباره تلاش کنید.' );
	}

	private static function verify_request_nonce() {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'درخواست معتبر نیست. صفحه را تازه‌سازی کنید.' ), 403 );
		}
	}

	public static function ajax_request_login_otp() {
		self::verify_request_nonce();
		if ( is_user_logged_in() || ! class_exists( 'MTAL_Account_OTP' ) || ! self::is_login_sms_enabled() ) {
			wp_send_json_error( array( 'message' => 'در حال حاضر امکان شروع ورود وجود ندارد.' ), 400 );
		}

		$raw_mobile = isset( $_POST['mobile'] ) ? sanitize_text_field( wp_unslash( $_POST['mobile'] ) ) : '';
		$target     = self::resolve_customer_account( $raw_mobile );
		$challenge  = wp_generate_uuid4();

		if ( $target ) {
			$issued = MTAL_Account_OTP::issue(
				array(
					'purpose'         => 'login',
					'subject'         => $target['mobile'],
					'destinations'    => array( 'sms' => $target['mobile'] ),
					'idempotency_key' => wp_generate_uuid4(),
				)
			);
			if ( ! is_wp_error( $issued ) && ! empty( $issued['challenge_id'] ) ) {
				$challenge = (string) $issued['challenge_id'];
			}
		}

		// The same response shape is returned whether or not an account exists.
		wp_send_json_success(
			array(
				'challenge_id' => $challenge,
				'message'      => self::generic_login_message(),
			)
		);
	}

	public static function ajax_verify_login_otp() {
		self::verify_request_nonce();
		if ( is_user_logged_in() || ! class_exists( 'MTAL_Account_OTP' ) || ! self::is_login_sms_enabled() ) {
			wp_send_json_error( array( 'message' => self::generic_verify_error()->get_error_message() ), 400 );
		}

		$raw_mobile   = isset( $_POST['mobile'] ) ? sanitize_text_field( wp_unslash( $_POST['mobile'] ) ) : '';
		$challenge_id = isset( $_POST['challenge_id'] ) ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) ) : '';
		$code         = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		$target       = self::resolve_customer_account( $raw_mobile );
		if ( ! $target ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		$verified = MTAL_Account_OTP::verify(
			$challenge_id,
			'login',
			$target['mobile'],
			$code,
			array( 'sms' => $target['mobile'] )
		);
		if ( is_wp_error( $verified ) || empty( $verified['verified'] ) ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		// Re-read the mapping after OTP verification to close the account-change race.
		$latest = self::resolve_customer_account( $target['mobile'] );
		if ( ! $latest
			|| absint( $latest['mapping']->wp_user_id ) !== absint( $target['user']->ID )
			|| ! self::is_customer_account( $latest['user'] ) ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		$user = $latest['user'];
		$verification_saved = MTAL_Customer_Registry::mark_phone_verified_after_otp(
			$latest['customer']->id,
			$user->ID,
			$latest['mobile'],
			$challenge_id
		);
		if ( is_wp_error( $verification_saved ) ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, false, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user );

		$default_redirect = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' );
		$requested_redirect = isset( $_POST['redirect_to'] ) ? wp_unslash( $_POST['redirect_to'] ) : '';
		$redirect = wp_validate_redirect( $requested_redirect, $default_redirect );

		wp_send_json_success(
			array(
				'message'      => 'ورود با موفقیت انجام شد.',
				'redirect_url' => $redirect,
			)
		);
	}
}

require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-auth-settings.php';
MTAL_Account_Auth_Settings::init();
