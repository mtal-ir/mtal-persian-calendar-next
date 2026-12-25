<?php
/**
 * Shared MTAL Account OTP login controller.
 *
 * Every supported principal resolves through the MTAL-owned identity resolver.
 * OTP proves control of an independently verified channel; it never creates
 * users, mappings, roles, capabilities or channel-verification markers.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_Auth {
	const NONCE_ACTION = 'mtal_account_customer_login';
	const REQUEST_ACTION = 'mtal_account_request_customer_login_otp';
	const VERIFY_ACTION = 'mtal_account_verify_customer_login_otp';
	const EMAIL_VERIFY_REQUEST_ACTION = 'mtal_account_request_email_verification';
	const EMAIL_VERIFY_ACTION = 'mtal_account_verify_email_verification';

	public static function init() {
		add_shortcode( 'mtal_account_login', array( __CLASS__, 'render_login_form' ) );
		add_action( 'wp_ajax_nopriv_' . self::REQUEST_ACTION, array( __CLASS__, 'ajax_request_login_otp' ) );
		add_action( 'wp_ajax_' . self::REQUEST_ACTION, array( __CLASS__, 'ajax_request_login_otp' ) );
		add_action( 'wp_ajax_nopriv_' . self::VERIFY_ACTION, array( __CLASS__, 'ajax_verify_login_otp' ) );
		add_action( 'wp_ajax_' . self::VERIFY_ACTION, array( __CLASS__, 'ajax_verify_login_otp' ) );
		add_action( 'wp_ajax_nopriv_' . self::EMAIL_VERIFY_REQUEST_ACTION, array( __CLASS__, 'ajax_request_email_verification' ) );
		add_action( 'wp_ajax_' . self::EMAIL_VERIFY_REQUEST_ACTION, array( __CLASS__, 'ajax_request_email_verification' ) );
		add_action( 'wp_ajax_nopriv_' . self::EMAIL_VERIFY_ACTION, array( __CLASS__, 'ajax_verify_email_verification' ) );
		add_action( 'wp_ajax_' . self::EMAIL_VERIFY_ACTION, array( __CLASS__, 'ajax_verify_email_verification' ) );
	}

	public static function is_active() {
		return true;
	}

	public static function get_flow_subject( $user_id ) {
		return 'mtal-user:' . absint( $user_id );
	}

	private static function is_login_enabled() {
		return class_exists( 'MTAL_Account_Auth_Settings' )
			&& MTAL_Account_Auth_Settings::is_login_enabled();
	}

	public static function render_login_form() {
		if ( ! self::is_login_enabled() ) {
			return '<div class="mtal-account-auth-notice" role="status">ورود یک‌بارمصرف هنوز برای این سایت فعال نشده است.</div>';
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
		$redirect = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( wp_unslash( $_GET['redirect_to'] ), $default_redirect ) : $default_redirect;
		$config = array(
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
					<label for="mtal-account-identifier">ایمیل یا شماره موبایل</label>
					<input id="mtal-account-identifier" name="identifier" type="text" inputmode="email" autocomplete="username" placeholder="ایمیل یا ۰۹۱۲۱۲۳۴۵۶۷" required>
				</div>
				<div class="mtal-account-auth__otp" data-otp-step hidden>
					<label for="mtal-account-otp">کد یک‌بارمصرف پنج‌رقمی</label>
					<input id="mtal-account-otp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9۰-۹٠-٩]{5}" maxlength="5" placeholder="کد ۵ رقمی">
				</div>
				<div class="mtal-account-auth__actions">
					<button type="button" data-request>دریافت کد ورود</button>
					<button type="button" data-request-email-verification hidden>تأیید مالکیت ایمیل</button>
					<button type="button" data-verify-email hidden>تأیید ایمیل</button>
					<button type="submit" data-verify hidden>تأیید کد و ورود</button>
					<button type="button" data-change hidden>تغییر شناسه</button>
				</div>
			</form>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	private static function request_identifier() {
		if ( isset( $_POST['identifier'] ) ) {
			return sanitize_text_field( wp_unslash( $_POST['identifier'] ) );
		}
		// Backward-compatible request key for the existing staging harness.
		return isset( $_POST['mobile'] ) ? sanitize_text_field( wp_unslash( $_POST['mobile'] ) ) : '';
	}

	private static function resolve_identifier( $identifier ) {
		if ( ! class_exists( 'MTAL_Account_Identity_Resolver' ) ) {
			return new WP_Error( 'mtal_identity_resolver_unavailable', 'زیرساخت شناسایی MTAL در دسترس نیست.' );
		}
		$result = MTAL_Account_Identity_Resolver::resolve( $identifier );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! in_array( $result['principal_type'], array( 'administrator', 'accommodation_manager', 'customer' ), true ) ) {
			return new WP_Error( 'mtal_identity_principal_unsupported', 'حساب قابل شناسایی نیست.' );
		}
		return $result;
	}

	private static function enabled_verified_destinations( $resolved ) {
		$channels = isset( $resolved['verified_channels'] ) && is_array( $resolved['verified_channels'] )
			? $resolved['verified_channels']
			: array();
		$destinations = array();
		foreach ( array( 'sms', 'email' ) as $channel ) {
			if ( empty( $channels[ $channel ] ) || ! MTAL_Account_Auth_Settings::is_channel_enabled( $channel, $channels[ $channel ] ) ) {
				continue;
			}
			$destinations[ $channel ] = (string) $channels[ $channel ];
		}
		return $destinations;
	}

	private static function generic_login_message() {
		return 'اگر شناسه به یک حساب فعال و کانال تأییدشده متصل باشد، کد ورود از مسیر مجاز ارسال می‌شود.';
	}

	private static function generic_verify_error() {
		return new WP_Error( 'mtal_account_login_invalid', 'کد معتبر نیست یا ورود امکان‌پذیر نشد. دوباره تلاش کنید.' );
	}

	private static function verify_request_nonce() {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'درخواست معتبر نیست. صفحه را تازه‌سازی کنید.' ), 403 );
		}
	}

	/**
	 * Retained for the legacy customer policy harness; not used by the shared flow.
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

	/**
	 * Start a separate email-ownership challenge. This is not a login challenge
	 * and never creates a session or changes any mobile/customer identity data.
	 */
	public static function ajax_request_email_verification() {
		self::verify_request_nonce();
		if ( is_user_logged_in() || ! class_exists( 'MTAL_Account_OTP' ) ) {
			wp_send_json_error( array( 'message' => 'در حال حاضر امکان تأیید ایمیل وجود ندارد.' ), 400 );
		}

		$identifier = self::request_identifier();
		$resolved = self::resolve_identifier( $identifier );
		$challenge_id = wp_generate_uuid4();
		if ( ! is_wp_error( $resolved )
			&& 'email' === $resolved['identifier']['type']
			&& ! empty( $resolved['user']->user_email )
			&& hash_equals( strtolower( (string) $resolved['user']->user_email ), $resolved['identifier']['value'] )
			&& MTAL_Account_Auth_Settings::is_channel_enabled( 'email', $resolved['identifier']['value'] ) ) {
			$email = $resolved['identifier']['value'];
			$verified = MTAL_Account_Identity_Resolver::get_verified_channels( $resolved['user_id'] );
			if ( isset( $verified['email'] ) && hash_equals( $verified['email'], $email ) ) {
				wp_send_json_success( array(
					'already_verified' => true,
					'message' => 'این ایمیل قبلاً تأیید شده است؛ اکنون می‌توانید کد ورود را درخواست کنید.',
				) );
			}
			$issued = MTAL_Account_OTP::issue( array(
				'purpose' => 'email_verification',
				'subject' => self::get_flow_subject( $resolved['user_id'] ),
				'destinations' => array( 'email' => $email ),
				'idempotency_key' => wp_generate_uuid4(),
			) );
			if ( ! is_wp_error( $issued ) && ! empty( $issued['challenge_id'] ) ) {
				$challenge_id = (string) $issued['challenge_id'];
			}
		}
		wp_send_json_success( array(
			'challenge_id' => $challenge_id,
			'message' => 'اگر ایمیل به یک حساب فعال تعلق داشته باشد و ارسال ایمیل OTP فعال باشد، کد تأیید ارسال می‌شود.',
		) );
	}

	/**
	 * Consume the email-verification challenge and mark only the unchanged
	 * canonical WordPress email as verified. No login/session is created.
	 */
	public static function ajax_verify_email_verification() {
		self::verify_request_nonce();
		if ( is_user_logged_in() || ! class_exists( 'MTAL_Account_OTP' ) ) {
			wp_send_json_error( array( 'message' => 'کد معتبر نیست یا تأیید ایمیل امکان‌پذیر نشد.' ), 400 );
		}
		$identifier = self::request_identifier();
		$challenge_id = isset( $_POST['challenge_id'] ) ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) ) : '';
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		$resolved = self::resolve_identifier( $identifier );
		if ( is_wp_error( $resolved ) || 'email' !== $resolved['identifier']['type'] ) {
			wp_send_json_error( array( 'message' => 'کد معتبر نیست یا تأیید ایمیل امکان‌پذیر نشد.' ), 401 );
		}
		$email = $resolved['identifier']['value'];
		if ( ! MTAL_Account_Auth_Settings::is_channel_enabled( 'email', $email )
			|| ! hash_equals( strtolower( (string) $resolved['user']->user_email ), $email ) ) {
			wp_send_json_error( array( 'message' => 'کد معتبر نیست یا تأیید ایمیل امکان‌پذیر نشد.' ), 401 );
		}
		$subject = self::get_flow_subject( $resolved['user_id'] );
		$verified = MTAL_Account_OTP::verify( $challenge_id, 'email_verification', $subject, $code, array( 'email' => $email ) );
		if ( is_wp_error( $verified ) || empty( $verified['verified'] ) ) {
			wp_send_json_error( array( 'message' => 'کد معتبر نیست یا تأیید ایمیل امکان‌پذیر نشد.' ), 401 );
		}
		$latest = self::resolve_identifier( $identifier );
		if ( is_wp_error( $latest )
			|| absint( $latest['user_id'] ) !== absint( $resolved['user_id'] )
			|| 'email' !== $latest['identifier']['type']
			|| ! hash_equals( $email, strtolower( (string) $latest['user']->user_email ) )
			|| ! MTAL_Account_Auth_Settings::is_channel_enabled( 'email', $email ) ) {
			wp_send_json_error( array( 'message' => 'کد معتبر نیست یا تأیید ایمیل امکان‌پذیر نشد.' ), 401 );
		}
		$meta_key = MTAL_Account_Identity_Resolver::META_EMAIL_VERIFIED_VALUE;
		update_user_meta( $latest['user_id'], $meta_key, $email );
		if ( ! hash_equals( $email, strtolower( sanitize_email( (string) get_user_meta( $latest['user_id'], $meta_key, true ) ) ) ) ) {
			wp_send_json_error( array( 'message' => 'ثبت وضعیت تأیید ایمیل انجام نشد؛ دوباره تلاش کنید.' ), 500 );
		}
		wp_send_json_success( array(
			'email_verified' => true,
			'message' => 'مالکیت ایمیل با موفقیت تأیید شد. اکنون می‌توانید کد ورود را درخواست کنید.',
		) );
	}

	public static function ajax_request_login_otp() {
		self::verify_request_nonce();
		if ( is_user_logged_in() || ! class_exists( 'MTAL_Account_OTP' ) || ! self::is_login_enabled() ) {
			wp_send_json_error( array( 'message' => 'در حال حاضر امکان شروع ورود وجود ندارد.' ), 400 );
		}

		$identifier = self::request_identifier();
		$resolved = self::resolve_identifier( $identifier );
		$challenge_id = wp_generate_uuid4();

		if ( ! is_wp_error( $resolved ) ) {
			$destinations = self::enabled_verified_destinations( $resolved );
			if ( ! empty( $destinations ) ) {
				$issued = MTAL_Account_OTP::issue(
					array(
						'purpose'         => 'login',
						'subject'         => self::get_flow_subject( $resolved['user_id'] ),
						'destinations'    => $destinations,
						'idempotency_key' => wp_generate_uuid4(),
					)
				);
				if ( ! is_wp_error( $issued ) && ! empty( $issued['challenge_id'] ) ) {
					$challenge_id = (string) $issued['challenge_id'];
				}
			}
		}

		wp_send_json_success(
			array(
				'challenge_id' => $challenge_id,
				'message'      => self::generic_login_message(),
			)
		);
	}

	public static function ajax_verify_login_otp() {
		self::verify_request_nonce();
		if ( is_user_logged_in() || ! class_exists( 'MTAL_Account_OTP' ) || ! self::is_login_enabled() ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 400 );
		}

		$identifier = self::request_identifier();
		$challenge_id = isset( $_POST['challenge_id'] ) ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) ) : '';
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		$resolved = self::resolve_identifier( $identifier );
		if ( is_wp_error( $resolved ) ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		$destinations = self::enabled_verified_destinations( $resolved );
		if ( empty( $destinations ) ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		$subject = self::get_flow_subject( $resolved['user_id'] );
		$verified = MTAL_Account_OTP::verify( $challenge_id, 'login', $subject, $code, $destinations );
		if ( is_wp_error( $verified ) || empty( $verified['verified'] ) ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		// Resolve again after OTP consumption; account, principal and destinations must remain stable.
		$latest = self::resolve_identifier( $identifier );
		if ( is_wp_error( $latest )
			|| absint( $latest['user_id'] ) !== absint( $resolved['user_id'] )
			|| $latest['principal_type'] !== $resolved['principal_type']
			|| self::enabled_verified_destinations( $latest ) !== $destinations ) {
			$error = self::generic_verify_error();
			wp_send_json_error( array( 'message' => $error->get_error_message() ), 401 );
		}

		$user = get_userdata( absint( $latest['user_id'] ) );
		if ( ! $user instanceof WP_User || ! $user->exists() || 0 !== (int) $user->user_status ) {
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
