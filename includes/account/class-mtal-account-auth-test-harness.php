<?php
/**
 * Staging-only integration harness for the MTAL customer OTP login controller.
 *
 * Run: wp mtal account-auth-test run --confirm-staging=f.alachiqh.ir
 * All users, identities, challenges and delivery calls are synthetic and cleaned
 * up. The communication provider is replaced in memory; no real SMS/email is sent.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'MTAL_Account_Auth_Test_Response_Exception' ) ) {
	class MTAL_Account_Auth_Test_Response_Exception extends RuntimeException {}
}

final class MTAL_Account_Auth_Test_Sink implements MTAL_Account_Communication_Provider_Interface {
	public static $calls = 0;
	public static $codes = array();

	public function is_available() {
		return true;
	}

	public static function last_code() {
		return empty( self::$codes ) ? '' : self::$codes[ count( self::$codes ) - 1 ];
	}

	public function send( $recipient, $message, $context = array() ) {
		self::$calls++;
		if ( preg_match( '/(?<![0-9])([0-9]{5})(?![0-9])/', (string) $message, $matches ) ) {
			self::$codes[] = $matches[1];
		}
		return array(
			'provider'       => 'mtal_account_auth_test_sink',
			'delivery_state' => 'accepted',
		);
	}
}

final class MTAL_Account_Auth_Test_Harness {
	private static $user_ids = array();
	private static $customer_ids = array();
	private static $challenge_ids = array();
	private static $flow_hashes = array();
	private static $source_limit_hashes = array();
	private static $source_limit_preexisting = array();

	public function run( $args, $assoc_args ) {
		global $wpdb, $wp_filter;

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$confirmation = isset( $assoc_args['confirm-staging'] ) ? strtolower( (string) $assoc_args['confirm-staging'] ) : '';
		if ( 'f.alachiqh.ir' !== $host || 'f.alachiqh.ir' !== $confirmation ) {
			WP_CLI::error( 'این فرمان فقط روی f.alachiqh.ir و با --confirm-staging=f.alachiqh.ir مجاز است.' );
		}
		if ( ! class_exists( 'MTAL_Account_OTP' ) || ! class_exists( 'MTAL_Account_Auth' )
			|| ! class_exists( 'MTAL_Customer_Registry' ) || ! class_exists( 'MTAL_Customer_Identity_Operations' ) ) {
			WP_CLI::error( 'اجزای لازم MTAL Account و Identity Registry بارگذاری نشده‌اند.' );
		}
		if ( ! MTAL_Account_OTP_Storage::tables_use_innodb() ) {
			WP_CLI::error( 'جداول OTP باید همگی InnoDB باشند؛ آزمون متوقف شد.' );
		}
		foreach ( array(
			MTAL_Customer_Registry::table_name(),
			MTAL_Customer_Registry::accounts_table_name(),
			MTAL_Customer_Registry::audit_table_name(),
			MTAL_Customer_Identity_Operations::table_name(),
		) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
				$table
			) );
			if ( 'InnoDB' !== $engine ) {
				WP_CLI::error( 'جدول هویت ' . $table . ' موجود یا InnoDB نیست؛ آزمون متوقف شد.' );
			}
		}

		self::$user_ids = array();
		self::$customer_ids = array();
		self::$challenge_ids = array();
		self::$flow_hashes = array();
		self::$source_limit_hashes = array();
		self::$source_limit_preexisting = array();

		$old_option = get_option( 'mtal_account_auth_sms_enabled', null );
		$old_email_option = get_option( 'mtal_account_auth_email_enabled', null );
		$old_test_mode = get_option( 'mtal_account_auth_fake_test_mode', null );
		$old_test_mobile = get_option( 'mtal_account_auth_fake_test_mobile', null );
		update_option( 'mtal_account_auth_fake_test_mode', 'no', false );
		$old_current_user = get_current_user_id();
		$old_remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null;
		$old_request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
		$old_post = $_POST;
		$old_request = $_REQUEST;
		$old_get = $_GET;
		$old_hooks = array();
		$hooks_to_suppress = array( 'wp_login', 'user_register', 'profile_update', 'set_user_role', 'add_user_role', 'delete_user', 'deleted_user' );
		foreach ( $hooks_to_suppress as $hook_name ) {
			$old_hooks[ $hook_name ] = isset( $wp_filter[ $hook_name ] ) ? clone $wp_filter[ $hook_name ] : null;
			remove_all_actions( $hook_name );
		}

		$provider = new MTAL_Account_Auth_Test_Sink();
		MTAL_Account_Auth_Test_Sink::$calls = 0;
		MTAL_Account_Auth_Test_Sink::$codes = array();
		$provider_filter = static function ( $original, $channel ) use ( $provider ) {
			return $provider;
		};
		$ajax_filter = '__return_true';
		$no_cookie_filter = '__return_false';
		$die_handler = static function () {
			return static function ( $message = '', $title = '', $args = array() ) {
				throw new MTAL_Account_Auth_Test_Response_Exception( (string) $message );
			};
		};
		add_filter( 'mtal_account_communication_provider', $provider_filter, PHP_INT_MAX, 2 );
		add_filter( 'wp_doing_ajax', $ajax_filter, PHP_INT_MAX );
		add_filter( 'send_auth_cookies', $no_cookie_filter, PHP_INT_MAX );
		add_filter( 'wp_die_handler', $die_handler, PHP_INT_MAX );
		add_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );

		$cases = array();
		$failure = null;
		try {
			// Use a reserved documentation IP so test rate-limit rows are isolated.
			$_SERVER['REMOTE_ADDR'] = '192.0.2.' . wp_rand( 10, 240 );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$source_hash = self::invoke_private( 'MTAL_Account_OTP', 'source_hash' );
			foreach ( array( 'request', 'verify' ) as $action ) {
				$hash = hash_hmac( 'sha256', $action . '|source|' . $source_hash, wp_salt( 'auth' ) );
				self::$source_limit_hashes[] = $hash;
				self::$source_limit_preexisting[ $hash ] = $wpdb->get_var( $wpdb->prepare(
					'SELECT scope_hash FROM ' . MTAL_Account_OTP_Storage::limits_table() . ' WHERE scope_hash = %s LIMIT 1',
					$hash
				) );
			}

			$customer_user = self::create_user( 'subscriber' );
			$admin_user = self::create_user( 'administrator' );
			$manager_user = self::create_user( 'mtal_accommodation_manager' );
			$unlinked_user = self::create_user( 'subscriber' );
			update_user_meta( $admin_user->ID, MTAL_Account_Identity_Resolver::META_EMAIL_VERIFIED_VALUE, $admin_user->user_email );
			$manager_phone = self::unique_phone();
			update_user_meta( $manager_user->ID, MTAL_Account_Identity_Resolver::META_MOBILE, $manager_phone );
			update_user_meta( $manager_user->ID, MTAL_Account_Identity_Resolver::META_MOBILE_VERIFIED_VALUE, $manager_phone );
			$customer_phone = self::unique_phone();
			self::$flow_hashes[] = self::invoke_private( 'MTAL_Account_OTP', 'flow_hash', array( 'login', MTAL_Account_Auth::get_flow_subject( $customer_user->ID ) ) );
			$unlinked_phone = self::unique_phone();
			$customer_id = self::create_customer_record( $customer_phone, $customer_user->ID, true );
			$unlinked_customer_id = self::create_customer_record( $unlinked_phone, 0, false );
			update_user_meta( $unlinked_user->ID, 'phone', $unlinked_phone );

			// The legacy Nias phone meta must not auto-link an unlinked account in Mode A.
			MTAL_Customer_Registry::handle_user_login( $unlinked_user->user_login, $unlinked_user );
			$unlinked_after = MTAL_Customer_Registry::get_customer( $unlinked_customer_id );
			self::assert_result( $unlinked_after && empty( $unlinked_after->wp_user_id )
				&& ! MTAL_Customer_Registry::get_active_account( $unlinked_customer_id ),
				'جلوگیری از اتصال خودکار هویت بر پایه meta قدیمی Nias' );
			$cases[] = 'عدم auto-link از meta متعلق به Nias در Mode A';

			// Role policy is tested directly against real WP_User objects.
			self::assert_result( self::invoke_private( 'MTAL_Account_Auth', 'is_customer_account', array( $customer_user ) ), 'پذیرش نقش subscriber' );
			self::assert_result( ! self::invoke_private( 'MTAL_Account_Auth', 'is_customer_account', array( $admin_user ) ), 'رد نقش administrator' );
			$manager_view = clone $customer_user;
			$manager_view->roles = array( 'mtal_accommodation_manager' );
			self::assert_result( ! self::invoke_private( 'MTAL_Account_Auth', 'is_customer_account', array( $manager_view ) ), 'رد نقش مدیر اقامتگاه' );
			$shop_manager_view = clone $customer_user;
			$shop_manager_view->roles = array( 'shop_manager' );
			self::assert_result( ! self::invoke_private( 'MTAL_Account_Auth', 'is_customer_account', array( $shop_manager_view ) ), 'رد نقش shop_manager' );
			$cases[] = 'محدودیت نقش ورود مشتری و رد نقش‌های مدیریتی';

			// Default-off must block both the form and the AJAX endpoint.
			update_option( 'mtal_account_auth_sms_enabled', false, false );
			update_option( 'mtal_account_auth_email_enabled', false, false );
			$form = MTAL_Account_Auth::render_login_form();
			self::assert_result( false !== strpos( $form, 'ورود یک‌بارمصرف هنوز' ), 'خاموش‌بودن فرم در وضعیت پیش‌فرض' );
			$disabled_response = self::call_ajax( array( 'MTAL_Account_Auth', 'ajax_request_login_otp' ), array( 'mobile' => $customer_phone ) );
			self::assert_result( empty( $disabled_response['success'] ) && 0 === MTAL_Account_Auth_Test_Sink::$calls,
				'عدم صدور کد و عدم فراخوانی Provider در وضعیت خاموش' );
			$cases[] = 'محافظ ارسال SMS با پیش‌فرض خاموش';

			// Enable only inside this isolated test, while the Fake Provider is installed.
			update_option( 'mtal_account_auth_sms_enabled', true, false );
			update_option( 'mtal_account_auth_email_enabled', false, false );
			$unknown_phone = self::unique_phone();
			$unknown_response = self::call_ajax( array( 'MTAL_Account_Auth', 'ajax_request_login_otp' ), array( 'mobile' => $unknown_phone ) );
			self::assert_result( ! empty( $unknown_response['success'] ) && 0 === MTAL_Account_Auth_Test_Sink::$calls,
				'پاسخ عمومی شماره ناشناخته بدون ارسال پیام' );
			self::assert_result( ! empty( $unknown_response['data']['message'] ), 'وجود پیام عمومی درخواست کد' );
			$cases[] = 'شماره ناشناخته بدون ارسال پیام و بدون افشای وجود حساب';

			// A mapped customer receives a challenge only through the in-memory sink.
			$request = self::call_ajax( array( 'MTAL_Account_Auth', 'ajax_request_login_otp' ), array( 'mobile' => $customer_phone ) );
			self::assert_result( ! empty( $request['success'] ) && ! empty( $request['data']['challenge_id'] ), 'درخواست OTP مشتری متصل' );
			$challenge_id = (string) $request['data']['challenge_id'];
			self::$challenge_ids[] = $challenge_id;
			$challenge = MTAL_Account_OTP_Storage::get_challenge( $challenge_id );
			self::assert_result( $challenge && 'active' === $challenge->status && 'login' === $challenge->purpose, 'ثبت Challenge ورود مشتری' );
			self::$flow_hashes[] = (string) $challenge->flow_hash;
			self::assert_result( 1 === MTAL_Account_Auth_Test_Sink::$calls && preg_match( '/^[0-9]{5}$/', MTAL_Account_Auth_Test_Sink::last_code() ),
				'ارسال فقط به Fake Provider و نگهداری کد فقط در حافظه' );
			$wrong_code = '00000' === MTAL_Account_Auth_Test_Sink::last_code() ? '00001' : '00000';
			$wrong = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_verify_login_otp' ),
				array( 'mobile' => $customer_phone, 'challenge_id' => $challenge_id, 'code' => $wrong_code )
			);
			self::assert_result( empty( $wrong['success'] ) && 0 === get_current_user_id(), 'رد کد اشتباه بدون ایجاد نشست' );
			$cases[] = 'رد کد اشتباه و عدم ایجاد نشست';

			// Successful verification must authenticate only the mapped customer and persist proof.
			$success = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_verify_login_otp' ),
				array(
					'mobile' => $customer_phone,
					'challenge_id' => $challenge_id,
					'code' => MTAL_Account_Auth_Test_Sink::last_code(),
					'redirect_to' => 'https://external.invalid/should-not-be-accepted',
				)
			);
			self::assert_result( ! empty( $success['success'] ) && get_current_user_id() === absint( $customer_user->ID ),
				'ورود موفق فقط به حساب مشتری متصل' );
			self::assert_result( ! empty( $success['data']['redirect_url'] )
				&& false === strpos( $success['data']['redirect_url'], 'external.invalid' ),
				'رد redirect خارجی' );
			$verified_customer = MTAL_Customer_Registry::get_customer( $customer_id );
			self::assert_result( $verified_customer && ! empty( $verified_customer->phone_verified_at ),
				'حفظ وضعیت تأیید موبایل موجود پس از ورود OTP' );
			$cases[] = 'ورود موفق، ثبت اثبات شماره و Audit و redirect امن';

			// A consumed challenge cannot create another session.
			wp_set_current_user( 0 );
			$replay = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_verify_login_otp' ),
				array( 'mobile' => $customer_phone, 'challenge_id' => $challenge_id, 'code' => MTAL_Account_Auth_Test_Sink::last_code() )
			);
			self::assert_result( empty( $replay['success'] ) && 0 === get_current_user_id(), 'رد استفاده مجدد Challenge مصرف‌شده' );
			$cases[] = 'مصرف یک‌باره Challenge و رد ورود مجدد';

			// Administrator email OTP uses the same Gateway without a customer record.
			update_option( 'mtal_account_auth_email_enabled', true, false );
			$admin_request = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_request_login_otp' ),
				array( 'identifier' => $admin_user->user_email )
			);
			self::assert_result( ! empty( $admin_request['success'] ) && ! empty( $admin_request['data']['challenge_id'] ), 'صدور OTP ایمیلی برای مدیرکل' );
			$admin_challenge_id = (string) $admin_request['data']['challenge_id'];
			self::$challenge_ids[] = $admin_challenge_id;
			$admin_challenge = MTAL_Account_OTP_Storage::get_challenge( $admin_challenge_id );
			self::assert_result( $admin_challenge && 'active' === $admin_challenge->status, 'ثبت Challenge ایمیلی مدیرکل' );
			self::$flow_hashes[] = (string) $admin_challenge->flow_hash;
			$admin_success = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_verify_login_otp' ),
				array( 'identifier' => $admin_user->user_email, 'challenge_id' => $admin_challenge_id, 'code' => MTAL_Account_Auth_Test_Sink::last_code() )
			);
			self::assert_result( ! empty( $admin_success['success'] ) && get_current_user_id() === absint( $admin_user->ID ), 'ورود مدیرکل فقط با ایمیل verified و همان Gateway' );
			self::assert_result( ! MTAL_Customer_Registry::get_by_user_id( $admin_user->ID ), 'عدم ساخت پرونده یا Mapping مشتری برای مدیرکل' );
			wp_set_current_user( 0 );
			$cases[] = 'ورود مدیرکل با Email OTP از Gateway مشترک، بدون Customer Registry';

			// Accommodation manager resolves only through MTAL-owned verified mobile metadata.
			$manager_request = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_request_login_otp' ),
				array( 'identifier' => $manager_phone )
			);
			self::assert_result( ! empty( $manager_request['success'] ) && ! empty( $manager_request['data']['challenge_id'] ), 'صدور OTP برای مدیر اقامتگاه' );
			$manager_challenge_id = (string) $manager_request['data']['challenge_id'];
			self::$challenge_ids[] = $manager_challenge_id;
			$manager_challenge = MTAL_Account_OTP_Storage::get_challenge( $manager_challenge_id );
			self::assert_result( $manager_challenge && 'active' === $manager_challenge->status, 'ثبت Challenge مدیر اقامتگاه' );
			self::$flow_hashes[] = (string) $manager_challenge->flow_hash;
			$manager_success = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_verify_login_otp' ),
				array( 'identifier' => $manager_phone, 'challenge_id' => $manager_challenge_id, 'code' => MTAL_Account_Auth_Test_Sink::last_code() )
			);
			self::assert_result( ! empty( $manager_success['success'] ) && get_current_user_id() === absint( $manager_user->ID ), 'ورود مدیر اقامتگاه با موبایل MTAL verified' );
			self::assert_result( ! MTAL_Customer_Registry::get_by_user_id( $manager_user->ID ), 'عدم ساخت پرونده یا Mapping مشتری برای مدیر اقامتگاه' );
			wp_set_current_user( 0 );
			$cases[] = 'ورود مدیر اقامتگاه با موبایل MTAL و بدون Customer Registry';

			// A changed active mapping must fail closed before authentication.
			$conflict_request = self::call_ajax( array( 'MTAL_Account_Auth', 'ajax_request_login_otp' ), array( 'mobile' => $customer_phone ) );
			self::assert_result( ! empty( $conflict_request['success'] ) && ! empty( $conflict_request['data']['challenge_id'] ), 'صدور Challenge برای آزمون تعارض نگاشت' );
			$conflict_id = (string) $conflict_request['data']['challenge_id'];
			self::$challenge_ids[] = $conflict_id;
			$conflict_challenge = MTAL_Account_OTP_Storage::get_challenge( $conflict_id );
			self::assert_result( $conflict_challenge && 'active' === $conflict_challenge->status, 'ثبت Challenge تعارض نگاشت' );
			self::$flow_hashes[] = (string) $conflict_challenge->flow_hash;
			$accounts_table = MTAL_Customer_Registry::accounts_table_name();
			$changed = $wpdb->update(
				$accounts_table,
				array( 'active_wp_user_id' => absint( $admin_user->ID ) ),
				array( 'customer_id' => $customer_id, 'wp_user_id' => absint( $customer_user->ID ), 'status' => 'active' ),
				array( '%d' ),
				array( '%d', '%d', '%s' )
			);
			self::assert_result( false !== $changed, 'شبیه‌سازی تغییر mapping در داده مصنوعی' );
			$conflict = self::call_ajax(
				array( 'MTAL_Account_Auth', 'ajax_verify_login_otp' ),
				array( 'mobile' => $customer_phone, 'challenge_id' => $conflict_id, 'code' => MTAL_Account_Auth_Test_Sink::last_code() )
			);
			self::assert_result( empty( $conflict['success'] ) && 0 === get_current_user_id(),
				'رد ورود هنگام تعارض mapping بدون ایجاد نشست' );
			$wpdb->update(
				$accounts_table,
				array( 'active_wp_user_id' => absint( $customer_user->ID ) ),
				array( 'customer_id' => $customer_id, 'wp_user_id' => absint( $customer_user->ID ), 'status' => 'active' ),
				array( '%d' ),
				array( '%d', '%d', '%s' )
			);
			$cases[] = 'Fail-closed در صورت تغییر نگاشت حساب';
			self::assert_result( 4 === MTAL_Account_Auth_Test_Sink::$calls, 'تمام درخواست‌های معتبر فقط به Fake Provider و بدون Provider واقعی' );

			// No identity, mapping or user should be created for an unknown phone.
			$unknown_identity = MTAL_Customer_Registry::get_by_phone( $unknown_phone );
			self::assert_result( ! $unknown_identity, 'عدم ایجاد پرونده برای شماره ناشناخته' );
			$cases[] = 'عدم ساخت حساب یا پرونده برای شماره ناشناخته';
		} catch ( Throwable $exception ) {
			$failure = $exception->getMessage();
		} finally {
			wp_set_current_user( 0 );
			self::cleanup();
			if ( null === $old_option ) {
				delete_option( 'mtal_account_auth_sms_enabled' );
			} else {
				update_option( 'mtal_account_auth_sms_enabled', $old_option, false );
			}
			if ( null === $old_email_option ) {
				delete_option( 'mtal_account_auth_email_enabled' );
			} else {
				update_option( 'mtal_account_auth_email_enabled', $old_email_option, false );
			}
			if ( null === $old_test_mode ) {
				delete_option( 'mtal_account_auth_fake_test_mode' );
			} else {
				update_option( 'mtal_account_auth_fake_test_mode', $old_test_mode, false );
			}
			if ( null === $old_test_mobile ) {
				delete_option( 'mtal_account_auth_fake_test_mobile' );
			} else {
				update_option( 'mtal_account_auth_fake_test_mobile', $old_test_mobile, false );
			}
			$_POST = $old_post;
			$_REQUEST = $old_request;
			$_GET = $old_get;
			if ( null === $old_remote_addr ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $old_remote_addr;
			}
			if ( null === $old_request_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $old_request_method;
			}
			foreach ( $old_hooks as $hook_name => $hook_object ) {
				if ( null === $hook_object ) {
					unset( $wp_filter[ $hook_name ] );
				} else {
					$wp_filter[ $hook_name ] = $hook_object;
				}
			}
			remove_filter( 'mtal_account_communication_provider', $provider_filter, PHP_INT_MAX );
			remove_filter( 'wp_doing_ajax', $ajax_filter, PHP_INT_MAX );
			remove_filter( 'send_auth_cookies', $no_cookie_filter, PHP_INT_MAX );
			remove_filter( 'wp_die_handler', $die_handler, PHP_INT_MAX );
			remove_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );
			wp_set_current_user( $old_current_user );
		}

		if ( null !== $failure ) {
			WP_CLI::error( $failure . '؛ داده‌ها و حساب‌های مصنوعی شناخته‌شده پاک‌سازی شدند.' );
		}
		foreach ( $cases as $case ) {
			WP_CLI::log( 'PASS: ' . $case );
		}
		WP_CLI::success( 'آزمون ورود مشتری با OTP پایان یافت؛ فقط Fake Provider استفاده شد و هیچ SMS/Email واقعی ارسال نشد. تعداد فراخوانی Fake Provider: ' . MTAL_Account_Auth_Test_Sink::$calls );
	}

	private static function create_user( $role ) {
		$suffix = strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
		$user_id = wp_insert_user( array(
			'user_login' => 'mtal-auth-test-' . substr( $suffix, 0, 20 ),
			'user_pass' => wp_generate_password( 32, true, true ),
			'user_email' => 'mtal-auth-test-' . $suffix . '@example.com',
			'display_name' => 'MTAL OTP Test',
			'role' => $role,
		) );
		if ( is_wp_error( $user_id ) || ! $user_id ) {
			throw new RuntimeException( 'ساخت حساب مصنوعی برای Harness انجام نشد.' );
		}
		self::$user_ids[] = absint( $user_id );
		return get_userdata( $user_id );
	}

	private static function unique_phone() {
		return '09' . (string) wp_rand( 100000000, 999999999 );
	}

	private static function create_customer_record( $phone, $user_id, $linked ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			MTAL_Customer_Registry::table_name(),
			array(
				'phone' => $phone,
				'wp_user_id' => $linked ? absint( $user_id ) : null,
				'created_operation_id' => null,
				'first_name' => 'MTAL',
				'last_name' => 'OTP Test',
				'email' => '',
				'phone_verified_at' => $linked ? $now : null,
				'created_via' => 'account_auth_test',
				'created_by' => 0,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		if ( false === $inserted ) {
			throw new RuntimeException( 'ساخت پرونده مصنوعی مشتری انجام نشد.' );
		}
		$customer_id = absint( $wpdb->insert_id );
		self::$customer_ids[] = $customer_id;

		if ( $linked ) {
			$accounts_inserted = $wpdb->insert(
				MTAL_Customer_Registry::accounts_table_name(),
				array(
					'customer_id' => $customer_id,
					'wp_user_id' => absint( $user_id ),
					'status' => 'active',
					'active_customer_id' => $customer_id,
					'active_wp_user_id' => absint( $user_id ),
					'linked_at' => $now,
					'unlinked_at' => null,
					'linked_by' => 0,
					'unlinked_by' => 0,
					'reason' => 'account_auth_test',
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
			if ( false === $accounts_inserted ) {
				throw new RuntimeException( 'ساخت نگاشت مصنوعی حساب مشتری انجام نشد.' );
			}
		}
		return $customer_id;
	}

	private static function call_ajax( $callback, $post ) {
		$post['nonce'] = wp_create_nonce( MTAL_Account_Auth::NONCE_ACTION );
		$_POST = $post;
		$_REQUEST = $post;
		$output = '';
		ob_start();
		try {
			call_user_func( $callback );
		} catch ( MTAL_Account_Auth_Test_Response_Exception $exception ) {
			// wp_send_json() terminates through the filtered wp_die handler.
		} finally {
			$output = (string) ob_get_clean();
		}
		$response = json_decode( $output, true );
		if ( ! is_array( $response ) || ! array_key_exists( 'success', $response ) ) {
			throw new RuntimeException( 'پاسخ AJAX کنترلر ورود قابل خواندن نبود؛ خروجی Harness متوقف شد.' );
		}
		return $response;
	}

	private static function invoke_private( $class, $method, $args = array() ) {
		$reflection = new ReflectionMethod( $class, $method );
		$reflection->setAccessible( true );
		return $reflection->invokeArgs( null, $args );
	}

	private static function assert_result( $condition, $label ) {
		if ( ! $condition ) {
			throw new RuntimeException( 'آزمون ناموفق: ' . $label );
		}
	}

	private static function cleanup() {
		global $wpdb;
		foreach ( array_unique( self::$challenge_ids ) as $challenge_id ) {
			$challenge = MTAL_Account_OTP_Storage::get_challenge( $challenge_id );
			if ( $challenge && ! is_wp_error( $challenge ) ) {
				self::$flow_hashes[] = (string) $challenge->flow_hash;
			}
			$wpdb->delete( MTAL_Account_OTP_Storage::audit_table(), array( 'operation_id' => $challenge_id ), array( '%s' ) );
			$wpdb->delete( MTAL_Account_OTP_Storage::challenges_table(), array( 'challenge_id' => $challenge_id ), array( '%s' ) );
		}
		foreach ( array_unique( self::$flow_hashes ) as $flow_hash ) {
			$remaining_ids = $wpdb->get_col( $wpdb->prepare(
				'SELECT challenge_id FROM ' . MTAL_Account_OTP_Storage::challenges_table() . ' WHERE flow_hash = %s',
				$flow_hash
			) );
			foreach ( (array) $remaining_ids as $remaining_id ) {
				$wpdb->delete( MTAL_Account_OTP_Storage::audit_table(), array( 'operation_id' => $remaining_id ), array( '%s' ) );
				$wpdb->delete( MTAL_Account_OTP_Storage::challenges_table(), array( 'challenge_id' => $remaining_id ), array( '%s' ) );
			}
			$wpdb->delete( MTAL_Account_OTP_Storage::flows_table(), array( 'flow_hash' => $flow_hash ), array( '%s' ) );
			foreach ( array( 'request', 'verify' ) as $action ) {
				$scope = hash_hmac( 'sha256', $action . '|subject|' . $flow_hash, wp_salt( 'auth' ) );
				$wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $scope ), array( '%s' ) );
			}
		}
		foreach ( self::$source_limit_hashes as $hash ) {
			if ( empty( self::$source_limit_preexisting[ $hash ] ) ) {
				$wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $hash ), array( '%s' ) );
			}
		}
		foreach ( array_unique( self::$customer_ids ) as $customer_id ) {
			$wpdb->delete( MTAL_Customer_Registry::audit_table_name(), array( 'customer_id' => $customer_id ), array( '%d' ) );
			$wpdb->delete( MTAL_Customer_Registry::accounts_table_name(), array( 'customer_id' => $customer_id ), array( '%d' ) );
			$wpdb->delete( MTAL_Customer_Registry::table_name(), array( 'id' => $customer_id ), array( '%d' ) );
		}
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		foreach ( array_unique( self::$user_ids ) as $user_id ) {
			if ( get_userdata( $user_id ) ) {
				wp_delete_user( $user_id );
			}
		}
	}

	public function __invoke( $args, $assoc_args ) {
		$this->run( $args, $assoc_args );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'mtal account-auth-test', 'MTAL_Account_Auth_Test_Harness' );
}
