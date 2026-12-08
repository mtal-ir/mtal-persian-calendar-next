<?php
/**
 * Admin settings for MTAL Booking SMS notifications.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Notification_Settings {

	const ENABLE_OPTION = 'mtal_booking_sms_enabled';
	const PATTERNS_OPTION = 'mtal_booking_sms_patterns';
	const AUDIENCES_OPTION = 'mtal_booking_sms_audiences';
	const TEXTS_OPTION = 'mtal_booking_sms_texts';
	const PAYAMITO_OPTION = 'mtal_payamito_sms_credentials';

	/**
	 * Events and recipient audiences must stay aligned with the resolver.
	 *
	 * @return array
	 */
	private static function get_pattern_fields() {
		$audiences = array( 'customer' => 'مشتری', 'manager' => 'مدیر اقامتگاه' );
		return array(
			'mtal_booking_created' => array( 'label' => 'ثبت درخواست رزرو', 'audiences' => $audiences ),
			'mtal_booking_approved' => array( 'label' => 'تأیید رزرو', 'audiences' => $audiences ),
			'mtal_booking_rejected' => array( 'label' => 'رد رزرو', 'audiences' => $audiences ),
			'mtal_booking_payment_confirmed' => array( 'label' => 'تأیید پرداخت', 'audiences' => $audiences ),
			'mtal_booking_delta_payment' => array( 'label' => 'پرداخت مابه‌التفاوت', 'audiences' => $audiences ),
			'mtal_booking_checkin' => array( 'label' => 'ورود به اقامت', 'audiences' => $audiences ),
			'mtal_booking_checkout' => array( 'label' => 'خروج از اقامت', 'audiences' => $audiences ),
			'mtal_booking_review_invitation' => array( 'label' => 'دعوت به ثبت نظر', 'audiences' => $audiences ),
			'mtal_booking_review_reminder_3' => array( 'label' => 'یادآوری ثبت نظر؛ روز سوم', 'audiences' => $audiences ),
			'mtal_booking_review_reminder_7' => array( 'label' => 'یادآوری ثبت نظر؛ روز هفتم', 'audiences' => $audiences ),
			'mtal_booking_cancelled_by_guest' => array( 'label' => 'لغو رزرو توسط مسافر', 'audiences' => $audiences ),
			'mtal_booking_cancelled_by_manager' => array( 'label' => 'لغو رزرو توسط مدیر', 'audiences' => $audiences ),
		);
	}

	/**
	 * Return the variable tokens supported by the selected event.
	 *
	 * @param string $event_type Event key.
	 * @return string[]
	 */
	private static function get_event_variable_tokens( $event_type ) {
		$tokens = array(
			'mtal_suite_name', 'mtal_checkin_date', 'mtal_checkout_date',
			'mtal_guest_count', 'mtal_stay_nights', 'mtal_booking_total',
			'mtal_booking_status', 'mtal_booking_link', 'mtal_payment_link',
			'mtal_event_date', 'mtal_booking_number', 'mtal_customer_name',
		);
		if ( in_array( $event_type, array( 'mtal_booking_cancelled_by_guest', 'mtal_booking_cancelled_by_manager' ), true ) ) {
			$tokens[] = 'mtal_cancellation_reason';
		}
		return $tokens;
	}

	/**
	 * Persian default templates for every event and recipient audience.
	 *
	 * These are presentation and first-use defaults only. They do not enable
	 * any notification or the global SMS delivery switch.
	 *
	 * @return array
	 */
	private static function get_default_message_texts() {
		return array(
			'mtal_booking_created' => array(
				'customer' => 'درخواست رزرو شما برای اقامتگاه {mtal_suite_name} با شماره {mtal_booking_number} ثبت شد. پس از بررسی، نتیجه به شما اطلاع داده می‌شود.',
				'manager'  => 'درخواست رزرو جدید ثبت شد. مسافر: {mtal_customer_name}؛ شماره رزرو: {mtal_booking_number}؛ اقامتگاه: {mtal_suite_name}؛ ورود: {mtal_checkin_date}؛ خروج: {mtal_checkout_date}؛ نفرات: {mtal_guest_count}؛ مبلغ: {mtal_booking_total}',
			),
			'mtal_booking_approved' => array(
				'customer' => 'رزرو شماره {mtal_booking_number} برای اقامتگاه {mtal_suite_name} تأیید شد. تاریخ ورود: {mtal_checkin_date}؛ تاریخ خروج: {mtal_checkout_date}. منتظر دیدار شما هستیم.',
				'manager'  => 'رزرو شماره {mtal_booking_number} تأیید شد. مسافر: {mtal_customer_name}؛ اقامتگاه: {mtal_suite_name}؛ ورود: {mtal_checkin_date}؛ خروج: {mtal_checkout_date}؛ مبلغ: {mtal_booking_total}',
			),
			'mtal_booking_rejected' => array(
				'customer' => 'متأسفانه درخواست رزرو شماره {mtal_booking_number} برای اقامتگاه {mtal_suite_name} تأیید نشد. برای پیگیری بیشتر با پشتیبانی تماس بگیرید.',
				'manager'  => 'درخواست رزرو شماره {mtal_booking_number} برای مسافر {mtal_customer_name} رد شد. اقامتگاه: {mtal_suite_name}؛ تاریخ ورود: {mtal_checkin_date}؛ تاریخ خروج: {mtal_checkout_date}',
			),
			'mtal_booking_payment_confirmed' => array(
				'customer' => 'پرداخت رزرو شماره {mtal_booking_number} با موفقیت تأیید شد. اقامتگاه: {mtal_suite_name}؛ مبلغ رزرو: {mtal_booking_total}. از اعتماد شما سپاسگزاریم.',
				'manager'  => 'پرداخت رزرو شماره {mtal_booking_number} تأیید شد. مسافر: {mtal_customer_name}؛ اقامتگاه: {mtal_suite_name}؛ مبلغ: {mtal_booking_total}',
			),
			'mtal_booking_delta_payment' => array(
				'customer' => 'پرداخت مابه‌التفاوت رزرو شماره {mtal_booking_number} با موفقیت ثبت شد. از همراهی شما سپاسگزاریم.',
				'manager'  => 'پرداخت مابه‌التفاوت رزرو شماره {mtal_booking_number} توسط مسافر {mtal_customer_name} ثبت شد. اقامتگاه: {mtal_suite_name}',
			),
			'mtal_booking_checkin' => array(
				'customer' => 'اقامت شما در {mtal_suite_name} آغاز شد. شماره رزرو: {mtal_booking_number}؛ تاریخ خروج: {mtal_checkout_date}. اقامت خوشی داشته باشید.',
				'manager'  => 'ورود مسافر ثبت شد. {mtal_customer_name}؛ رزرو شماره {mtal_booking_number}؛ اقامتگاه: {mtal_suite_name}؛ تعداد نفرات: {mtal_guest_count}',
			),
			'mtal_booking_checkout' => array(
				'customer' => 'امیدواریم از اقامت در {mtal_suite_name} لذت برده باشید. خروج شما برای رزرو شماره {mtal_booking_number} ثبت شد. به امید دیدار دوباره.',
				'manager'  => 'خروج مسافر ثبت شد. {mtal_customer_name}؛ رزرو شماره {mtal_booking_number}؛ اقامتگاه: {mtal_suite_name}؛ مدت اقامت: {mtal_stay_nights} شب',
			),
			'mtal_booking_review_invitation' => array(
				'customer' => 'از اینکه {mtal_suite_name} را برای اقامت انتخاب کردید سپاسگزاریم. خوشحال می‌شویم تجربه خود را درباره رزرو شماره {mtal_booking_number} ثبت کنید.',
				'manager'  => 'اقامت {mtal_customer_name} در {mtal_suite_name} پایان یافت. رزرو شماره {mtal_booking_number}؛ لطفاً وضعیت ثبت نظر مسافر را پیگیری کنید.',
			),
			'mtal_booking_review_reminder_3' => array(
				'customer' => 'یادآوری دوستانه: هنوز فرصت دارید تجربه اقامت خود در {mtal_suite_name} را برای رزرو شماره {mtal_booking_number} با ما به اشتراک بگذارید.',
				'manager'  => 'یادآوری روز سوم ثبت نظر: مسافر {mtal_customer_name} برای رزرو شماره {mtal_booking_number} در {mtal_suite_name} هنوز نظر خود را ثبت نکرده است.',
			),
			'mtal_booking_review_reminder_7' => array(
				'customer' => 'اگر فرصت نکرده‌اید، خوشحال می‌شویم نظر خود را درباره اقامت در {mtal_suite_name} و رزرو شماره {mtal_booking_number} ثبت کنید. نظر شما ارزشمند است.',
				'manager'  => 'یادآوری روز هفتم ثبت نظر: نظر مسافر {mtal_customer_name} برای رزرو شماره {mtal_booking_number} در {mtal_suite_name} هنوز ثبت نشده است.',
			),
			'mtal_booking_cancelled_by_guest' => array(
				'customer' => 'درخواست لغو رزرو شماره {mtal_booking_number} برای اقامتگاه {mtal_suite_name} ثبت شد. در صورت نیاز به راهنمایی با پشتیبانی تماس بگیرید.',
				'manager'  => 'مسافر درخواست لغو رزرو را ثبت کرد. مسافر: {mtal_customer_name}؛ شماره رزرو: {mtal_booking_number}؛ اقامتگاه: {mtal_suite_name}؛ دلیل اعلام‌شده: {mtal_cancellation_reason}',
			),
			'mtal_booking_cancelled_by_manager' => array(
				'customer' => 'رزرو شماره {mtal_booking_number} برای اقامتگاه {mtal_suite_name} توسط مدیر لغو شد. در صورت نیاز به توضیحات بیشتر با پشتیبانی تماس بگیرید.',
				'manager'  => 'رزرو شماره {mtal_booking_number} برای مسافر {mtal_customer_name} توسط مدیر لغو شد. اقامتگاه: {mtal_suite_name}؛ دلیل ثبت‌شده: {mtal_cancellation_reason}',
			),
		);
	}

	/**
	 * Restrict SMS settings to users with the actual Administrator role.
	 * A custom role receiving manage_options must not gain access to this section.
	 *
	 * @return bool
	 */
	private static function current_user_is_site_administrator() {
		$user = wp_get_current_user();
		return $user instanceof WP_User
			&& in_array( 'administrator', (array) $user->roles, true )
			&& current_user_can( 'manage_options' );
	}

	public static function init() {
		add_filter( 'mtal_booking_notification_pattern_id', array( __CLASS__, 'filter_pattern_id' ), 10, 4 );
		add_action( 'admin_post_mtal_booking_save_sms_settings', array( __CLASS__, 'save' ) );
		add_action( 'wp_ajax_mtal_booking_send_test_sms', array( __CLASS__, 'send_test_sms' ) );
	}

	/**
	 * Disable legacy pattern dispatch; Payamito uses direct text.
	 */
	public static function filter_pattern_id( $pattern_id, $event_type, $recipient_type, $order ) {
		// MTAL now sends free text through the approved Payamito service line.
		// Legacy pattern IDs remain stored but are deliberately not dispatched.
		return '';
	}

	/**
	 * Return the direct-text template for an enabled event/audience pair.
	 *
	 * @param string $event_type Event key.
	 * @param string $recipient_type Audience key.
	 * @return string
	 */
	public static function get_message_text( $event_type, $recipient_type ) {
		$event_type = sanitize_key( $event_type );
		$recipient_type = sanitize_key( $recipient_type );
		$enabled = get_option( self::AUDIENCES_OPTION, array() );
		if ( ! is_array( $enabled ) || empty( $enabled[ $event_type ][ $recipient_type ] )
			|| 'yes' !== $enabled[ $event_type ][ $recipient_type ] ) {
			return '';
		}
		$texts = get_option( self::TEXTS_OPTION, array() );
		if ( is_array( $texts ) && isset( $texts[ $event_type ][ $recipient_type ] )
			&& is_string( $texts[ $event_type ][ $recipient_type ] )
			&& '' !== trim( $texts[ $event_type ][ $recipient_type ] ) ) {
			return sanitize_textarea_field( $texts[ $event_type ][ $recipient_type ] );
		}
		$defaults = self::get_default_message_texts();
		return isset( $defaults[ $event_type ][ $recipient_type ] )
			? $defaults[ $event_type ][ $recipient_type ]
			: '';
	}

	/**
	 * Validate and normalize a provider pattern identifier.
	 */
	private static function sanitize_pattern_id( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		return preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $value ) ? $value : '';
	}

	/**
	 * Persist settings. This handler never invokes the SMS provider.
	 */

	/**
	 * Send one administrator-requested test SMS directly through the provider.
	 * Test values are request-only and are never persisted.
	 */
	public static function send_test_sms() {
		if ( ! self::current_user_is_site_administrator() ) {
			wp_send_json_error( array( 'message' => 'فقط مدیر کل سایت اجازه ارسال پیامک آزمایشی را دارد.' ), 403 );
		}
		if ( false === check_ajax_referer( 'mtal_booking_test_sms', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'اعتبار درخواست منقضی شده است؛ صفحه را تازه‌سازی کنید.' ), 403 );
		}
		$user_id = get_current_user_id();
		$lock_key = 'mtal_sms_test_lock_' . $user_id;
		if ( get_transient( $lock_key ) ) {
			wp_send_json_error( array( 'message' => 'برای جلوگیری از ارسال تکراری، لطفاً پیش از ارسال بعدی کمی صبر کنید.' ), 429 );
		}
		$recipient = isset( $_POST['recipient'] ) && is_string( $_POST['recipient'] ) ? trim( wp_unslash( $_POST['recipient'] ) ) : '';
		$recipient = strtr( $recipient, array(
			'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
			'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
		) );
		$text = isset( $_POST['message'] ) && is_string( $_POST['message'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) ) : '';
		if ( ! preg_match( '/^09[0-9]{9}$/', $recipient ) ) {
			wp_send_json_error( array( 'message' => 'شماره مقصد معتبر نیست؛ شماره موبایل ایران را با ۰۹ وارد کنید.' ), 400 );
		}
		if ( '' === $text || strlen( $text ) > 4000 ) {
			wp_send_json_error( array( 'message' => 'متن پیامک نباید خالی یا بیش از ۴۰۰۰ بایت باشد.' ), 400 );
		}
		$provider = class_exists( 'MTAL_Integration' ) ? MTAL_Integration::get_sms_provider() : new WP_Error( 'mtal_sms_provider_missing', 'سرویس پیامک در دسترس نیست.' );
		if ( is_wp_error( $provider ) || ! is_object( $provider ) || ! is_callable( array( $provider, 'send_text' ) ) ) {
			wp_send_json_error( array( 'message' => is_wp_error( $provider ) ? $provider->get_error_message() : 'درگاه پیامک امکان ارسال متن مستقیم را ندارد.' ), 503 );
		}
		// Lock before the network call. The test tool never retries a request.
		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );
		$result = $provider->send_text( $text, $recipient );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$data = is_array( $data ) ? $data : array();
			$state = isset( $data['delivery_state'] ) ? $data['delivery_state'] : 'not_sent';
			$message = $result->get_error_message();
			if ( 'unknown' === $state ) {
				$message .= ' برای جلوگیری از ارسال تکراری، دوباره تلاش نکنید و ابتدا پنل پیامیتو را بررسی کنید.';
			}
			$diagnostics = array(
				'ret_status' => isset( $data['provider_ret_status'] ) ? (int) $data['provider_ret_status'] : null,
				'str_ret_status' => isset( $data['provider_ret_message'] ) ? (string) $data['provider_ret_message'] : '',
				'value' => isset( $data['provider_value'] ) ? (string) $data['provider_value'] : '',
			);
			wp_send_json_error( array(
				'message' => $message,
				'delivery_state' => $state,
				'provider_diagnostics' => $diagnostics,
			), 502 );
		}
		$diagnostics = isset( $result['provider_diagnostics'] ) && is_array( $result['provider_diagnostics'] )
			? $result['provider_diagnostics']
			: array();
		wp_send_json_success( array(
			'message' => 'درخواست ارسال با موفقیت توسط API پیامیتو پذیرفته شد؛ این نتیجه لزوماً به معنی تحویل پیامک به تلفن همراه نیست.',
			'delivery_state' => 'accepted',
			'provider_diagnostics' => $diagnostics,
		) );
	}

	public static function save() {
		if ( ! self::current_user_is_site_administrator() ) {
			wp_die( esc_html__( 'فقط مدیر کل سایت اجازه تغییر تنظیمات پیامک را دارد.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_booking_save_sms_settings', 'mtal_booking_sms_nonce' );

		$posted = isset( $_POST['patterns'] ) && is_array( $_POST['patterns'] ) ? wp_unslash( $_POST['patterns'] ) : array();
		$posted_audiences = isset( $_POST['audiences'] ) && is_array( $_POST['audiences'] ) ? wp_unslash( $_POST['audiences'] ) : array();
		$posted_texts = isset( $_POST['texts'] ) && is_array( $_POST['texts'] ) ? wp_unslash( $_POST['texts'] ) : array();
		$allowed_fields = self::get_pattern_fields();
		$clean_patterns = array();
		$clean_audiences = array();
		$clean_texts = array();

		foreach ( $allowed_fields as $event_type => $event ) {
			foreach ( $event['audiences'] as $audience => $label ) {
				$event_values = isset( $posted[ $event_type ] ) && is_array( $posted[ $event_type ] ) ? $posted[ $event_type ] : array();
				$audience_values = isset( $posted_audiences[ $event_type ] ) && is_array( $posted_audiences[ $event_type ] ) ? $posted_audiences[ $event_type ] : array();
				$raw = isset( $event_values[ $audience ] ) ? $event_values[ $audience ] : '';
				$enabled_value = isset( $audience_values[ $audience ] ) && is_string( $audience_values[ $audience ] )
					? wp_unslash( $audience_values[ $audience ] )
					: '';
				$clean_patterns[ $event_type ][ $audience ] = self::sanitize_pattern_id( $raw );
				$clean_audiences[ $event_type ][ $audience ] = 'yes' === $enabled_value ? 'yes' : 'no';
				$text_values = isset( $posted_texts[ $event_type ] ) && is_array( $posted_texts[ $event_type ] ) ? $posted_texts[ $event_type ] : array();
				$raw_text = isset( $text_values[ $audience ] ) && is_string( $text_values[ $audience ] ) ? $text_values[ $audience ] : '';
				$clean_texts[ $event_type ][ $audience ] = sanitize_textarea_field( $raw_text );
			}
		}
		$payamito = get_option( self::PAYAMITO_OPTION, array() );
		$payamito = is_array( $payamito ) ? $payamito : array();
		$username = isset( $_POST['payamito_username'] ) && is_string( $_POST['payamito_username'] )
			? sanitize_text_field( wp_unslash( $_POST['payamito_username'] ) )
			: '';
		$api_key = isset( $_POST['payamito_api_key'] ) && is_string( $_POST['payamito_api_key'] )
			? trim( wp_unslash( $_POST['payamito_api_key'] ) )
			: '';
		$sender = isset( $_POST['payamito_sender'] ) && is_string( $_POST['payamito_sender'] )
			? preg_replace( '/[^0-9]/', '', wp_unslash( $_POST['payamito_sender'] ) )
			: '';
		$payamito['username'] = $username;
		$payamito['sender'] = '' !== $sender ? $sender : '9981803271';
		// Encrypt new credentials; migrate a legacy plaintext key when the field is left blank.
		$stored_key = isset( $payamito['api_key'] ) ? (string) $payamito['api_key'] : '';
		if ( '' !== $api_key ) {
			if ( preg_match( '/[\\x00-\\x1F\\x7F]/', $api_key ) ) {
				wp_die( esc_html__( 'کلید API شامل نویسه نامعتبر است؛ مقدار را بررسی کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
			}
			$encrypted_key = MTAL_Payamito_SMS_Provider::encrypt_api_key( $api_key );
			if ( is_wp_error( $encrypted_key ) ) {
				wp_die( esc_html( $encrypted_key->get_error_message() ), '', array( 'response' => 500 ) );
			}
			$payamito['api_key'] = $encrypted_key;
		} elseif ( '' !== $stored_key && 0 !== strpos( $stored_key, 'enc:v1:' ) ) {
			$encrypted_key = MTAL_Payamito_SMS_Provider::encrypt_api_key( $stored_key );
			if ( is_wp_error( $encrypted_key ) ) {
				wp_die( esc_html( $encrypted_key->get_error_message() ), '', array( 'response' => 500 ) );
			}
			$payamito['api_key'] = $encrypted_key;
		}
		update_option( self::PAYAMITO_OPTION, $payamito, false );

		$enabled = isset( $_POST['mtal_booking_sms_enabled'] ) && is_string( $_POST['mtal_booking_sms_enabled'] )
			&& 'yes' === wp_unslash( $_POST['mtal_booking_sms_enabled'] );
		update_option( self::PATTERNS_OPTION, $clean_patterns, false );
		update_option( self::AUDIENCES_OPTION, $clean_audiences, false );
		update_option( self::TEXTS_OPTION, $clean_texts, false );
		update_option( self::ENABLE_OPTION, $enabled ? 'yes' : 'no', false );

		$redirect = add_query_arg(
			array(
				'page' => MTAL_Admin_Menu::SETTINGS_SLUG,
				'tab' => 'sms',
				'mtal_sms_saved' => '1',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render the SMS settings tab.
	 */
	public static function render() {
		if ( ! self::current_user_is_site_administrator() ) {
			wp_die( esc_html__( 'فقط مدیر کل سایت اجازه مشاهده تنظیمات پیامک را دارد.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$enabled = 'yes' === get_option( self::ENABLE_OPTION, 'no' );
		$patterns = get_option( self::PATTERNS_OPTION, array() );
		$patterns = is_array( $patterns ) ? $patterns : array();
		$audiences = get_option( self::AUDIENCES_OPTION, array() );
		$audiences = is_array( $audiences ) ? $audiences : array();
		$texts = get_option( self::TEXTS_OPTION, array() );
		$texts = is_array( $texts ) ? $texts : array();
		$fields = self::get_pattern_fields();

		if ( isset( $_GET['mtal_sms_saved'] ) && is_scalar( $_GET['mtal_sms_saved'] )
			&& '1' === (string) wp_unslash( $_GET['mtal_sms_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>تنظیمات پیامک با موفقیت ذخیره شد. با ذخیره تنظیمات هیچ پیامکی ارسال نشده است.</p></div>';
		}

		echo '<h2>پیامک و اعلان‌ها</h2>';
		echo '<p>برای هر رویداد و گیرنده، متن خدماتی را مستقیماً در MTAL بنویسید. متن از طریق خط خدماتی پیامیتو ارسال می‌شود و به Pattern نیاز ندارد. فقط پیام‌های تراکنشی مرتبط با رزرو مجازند؛ همه اعلان‌ها به‌صورت پیش‌فرض خاموش هستند.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_save_sms_settings">';
		wp_nonce_field( 'mtal_booking_save_sms_settings', 'mtal_booking_sms_nonce' );
		$payamito_settings = get_option( self::PAYAMITO_OPTION, array() );
		$payamito_settings = is_array( $payamito_settings ) ? $payamito_settings : array();
		$payamito_username = isset( $payamito_settings['username'] ) ? (string) $payamito_settings['username'] : '';
		$payamito_sender = isset( $payamito_settings['sender'] ) ? (string) $payamito_settings['sender'] : '9981803271';
		$payamito_key_configured = ! empty( $payamito_settings['api_key'] ) && ! MTAL_Payamito_SMS_Provider::has_credential_error();

		echo '<h3>اتصال مستقیم به پیامیتو</h3>';
		echo '<p>ارسال متن آزاد از طریق REST API پیامیتو و خط خدماتی تأییدشده انجام می‌شود؛ در این مسیر از Pattern استفاده نمی‌شود.</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="mtal-payamito-username">نام کاربری پیامیتو</label></th><td><input id="mtal-payamito-username" name="payamito_username" type="text" class="regular-text" autocomplete="off" value="' . esc_attr( $payamito_username ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-payamito-api-key">کلید API</label></th><td><input id="mtal-payamito-api-key" name="payamito_api_key" type="password" class="regular-text" autocomplete="new-password" value="" placeholder="' . ( $payamito_key_configured ? 'کلید ذخیره شده است؛ برای حفظ آن خالی بگذارید' : 'کلید API را وارد کنید' ) . '"><p class="description">کلید API با AES-256-GCM و با استفاده از کلید مشتق‌شده از WordPress AUTH salt رمزگذاری می‌شود. کلید ذخیره‌شده نمایش داده نمی‌شود؛ برای تغییر، مقدار جدید وارد کنید و برای حفظ آن فیلد را خالی بگذارید. تغییر AUTH salt وردپرس می‌تواند رمزگشایی کلید ذخیره‌شده را ناممکن کند.</p></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-payamito-sender">شماره فرستنده خدماتی</label></th><td><input id="mtal-payamito-sender" name="payamito_sender" type="text" class="regular-text" dir="ltr" value="' . esc_attr( $payamito_sender ) . '"><p class="description">شماره تأییدشده طبق پاسخ پشتیبانی پیامیتو؛ مقدار پیش‌فرض 9981803271 است.</p></td></tr>';
		echo '</tbody></table>';
		echo '<p class="description">وضعیت «پذیرفته‌شده توسط پیامیتو» تأیید پذیرش درخواست از سوی API است و لزوماً رسید تحویل به تلفن همراه نیست. موارد «نتیجه نامشخص» به‌صورت خودکار دوباره ارسال نمی‌شوند؛ پیش از هر اقدام دستی، وضعیت پیام را در پنل پیامیتو بررسی کنید.</p>';
		echo '<p class="description">موارد «نتیجه نامشخص» به‌صورت خودکار دوباره ارسال نمی‌شوند؛ پیش از هر اقدام دستی، وضعیت پیام را در پنل پیامیتو بررسی کنید.</p>';


		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">ارسال پیامک</th><td>';
		echo '<label><input type="checkbox" name="mtal_booking_sms_enabled" value="yes" ' . checked( $enabled, true, false ) . '> فعال‌سازی ارسال واقعی پیامک‌های MTAL Booking</label>';
		echo '<p class="description">این گزینه به‌صورت پیش‌فرض خاموش است. تا زمانی که آن را فعال نکنید، Worker پیامکی ارسال نخواهد کرد. ذخیره این فرم به‌تنهایی هیچ پیامکی نمی‌فرستد.</p>';
		echo '</td></tr></tbody></table>';

		echo '<h3>متن پیامک و الگوی جایگزین</h3>';
		$variable_labels = array(
			'mtal_suite_name' => 'نام اقامتگاه',
			'mtal_checkin_date' => 'تاریخ ورود',
			'mtal_checkout_date' => 'تاریخ خروج',
			'mtal_guest_count' => 'تعداد مسافران',
			'mtal_stay_nights' => 'تعداد شب‌های اقامت',
			'mtal_booking_total' => 'مبلغ کل رزرو',
			'mtal_booking_status' => 'وضعیت رزرو',
			'mtal_booking_link' => 'پیوند مشاهده رزرو',
			'mtal_payment_link' => 'پیوند پرداخت',
			'mtal_event_date' => 'تاریخ رویداد',
			'mtal_booking_number' => 'شماره رزرو',
			'mtal_customer_name' => 'نام و نام خانوادگی مسافر',
			'mtal_cancellation_reason' => 'دلیل لغو رزرو',
		);
		echo '<div class="mtal-sms-variables"><p class="description">برای کپی‌کردن کد هر متغیر روی آن کلیک کنید؛ سپس آن را در متن پیامک قرار دهید.</p><div class="mtal-sms-variable-list">';
		foreach ( $variable_labels as $token => $label ) {
			if ( 'mtal_cancellation_reason' === $token ) {
				echo '<button type="button" class="button button-small mtal-sms-variable" data-token="{mtal_cancellation_reason}" title="فقط برای رویدادهای لغو">دلیل لغو رزرو <code>{mtal_cancellation_reason}</code></button>';
				continue;
			}
			echo '<button type="button" class="button button-small mtal-sms-variable" data-token="{' . esc_attr( $token ) . '}">' . esc_html( $label ) . ' <code>{' . esc_html( $token ) . '}</code></button>';
		}
		echo '</div></div>';
		echo '<style>
			.mtal-sms-variable-list{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0 18px}
			.mtal-sms-variable{display:inline-flex!important;align-items:center;gap:6px;max-width:100%;height:auto!important;white-space:normal!important;padding:5px 9px!important}
			.mtal-sms-variable code{direction:ltr;unicode-bidi:embed}
			.mtal-sms-event{border:1px solid #dcdcde;background:#fff;border-radius:6px;margin:16px 0;padding:14px}
			.mtal-sms-event h4{font-size:14px;margin:0 0 12px;padding-bottom:10px;border-bottom:1px solid #eee}
			.mtal-sms-audiences{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
			.mtal-sms-audience{min-width:0;background:#f8f9fa;border:1px solid #e2e4e7;border-radius:5px;padding:12px}
			.mtal-sms-audience h5{font-size:13px;margin:0 0 10px}
			.mtal-sms-audience textarea{width:100%;min-height:90px;direction:rtl}
			@media(max-width:782px){.mtal-sms-audiences{grid-template-columns:1fr}}
		</style>';
		echo '<div class="mtal-sms-events">';
		foreach ( $fields as $event_type => $event ) {
			echo '<section class="mtal-sms-event">';
			echo '<h4>' . esc_html( $event['label'] ) . '</h4>';
			echo '<div class="mtal-sms-audiences">';
			foreach ( $event['audiences'] as $audience => $audience_label ) {
				$event_audiences = isset( $audiences[ $event_type ] ) && is_array( $audiences[ $event_type ] ) ? $audiences[ $event_type ] : array();
				$is_enabled = isset( $event_audiences[ $audience ] ) && 'yes' === $event_audiences[ $audience ];
				$event_texts = isset( $texts[ $event_type ] ) && is_array( $texts[ $event_type ] ) ? $texts[ $event_type ] : array();
				$message_text = isset( $event_texts[ $audience ] ) && is_string( $event_texts[ $audience ] )
					? $event_texts[ $audience ]
					: '';
				if ( '' === trim( $message_text ) ) {
					$defaults = self::get_default_message_texts();
					$message_text = isset( $defaults[ $event_type ][ $audience ] )
						? $defaults[ $event_type ][ $audience ]
						: '';
				}
				echo '<div class="mtal-sms-audience">';
				echo '<h5>' . esc_html( $audience_label ) . '</h5>';
				echo '<label><input type="checkbox" name="audiences[' . esc_attr( $event_type ) . '][' . esc_attr( $audience ) . ']" value="yes" ' . checked( $is_enabled, true, false ) . '> فعال‌سازی پیامک برای ' . esc_html( $audience_label ) . '</label>';
				echo '<p><label for="mtal-sms-text-' . esc_attr( $event_type . '-' . $audience ) . '">متن پیامک مستقیم</label></p>';
				echo '<textarea id="mtal-sms-text-' . esc_attr( $event_type . '-' . $audience ) . '" class="large-text" rows="4" name="texts[' . esc_attr( $event_type ) . '][' . esc_attr( $audience ) . ']" placeholder="متن پیامک؛ متغیرها مانند {mtal_booking_number}">' . esc_textarea( $message_text ) . '</textarea>';
				echo '</div>';
			}
			echo '</div></section>';
		}
		echo '</div>';
		echo '<script>
			(function(){
				var buttons=document.querySelectorAll(".mtal-sms-variable");
				buttons.forEach(function(button){
					button.addEventListener("click",function(){
						var token=button.getAttribute("data-token");
						if(!token){return;}
						var done=function(){var old=button.getAttribute("data-original-label");if(!old){old=button.textContent;button.setAttribute("data-original-label",old);}button.setAttribute("aria-label","کد متغیر کپی شد");};
						if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(token).then(done).catch(function(){fallbackCopy(token,done);});}
						else{fallbackCopy(token,done);}
					});
				});
				function fallbackCopy(value,callback){
					var field=document.createElement("textarea");field.value=value;field.style.position="fixed";field.style.opacity="0";document.body.appendChild(field);field.select();
					try{if(document.execCommand("copy")){callback();}}finally{document.body.removeChild(field);}
				}
			})();
		</script>';

		submit_button( 'ذخیره تنظیمات پیامک' );
		echo '</form>';

		self::render_test_sms_tool();
		self::render_status();
	}


	/**
	 * Render a non-persistent, single-recipient Payamito test sender.
	 */
	private static function render_test_sms_tool() {
		$nonce = wp_create_nonce( 'mtal_booking_test_sms' );
		$default_message = "این یک پیام آزمایشی از سامانه MTAL Booking است.\n\nدر صورت دریافت این پیام، مسیر ارسال پیامک از طریق پیامیتو با موفقیت آزمایش شده است.";
		echo '<hr><h3>ارسال پیامک آزمایشی</h3>';
		echo '<p>این ابزار مستقل از صف اعلان‌ها و سوئیچ‌های ارسال عمومی است. هر بار ارسال فقط یک پیامک به یک شماره می‌فرستد؛ شماره و متن ذخیره نمی‌شوند و ارسال خودکار مجدد انجام نخواهد شد.</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="mtal-test-sms-recipient">شماره موبایل مقصد</label></th><td><input id="mtal-test-sms-recipient" type="tel" class="regular-text" dir="ltr" inputmode="numeric" autocomplete="off" placeholder="09123456789" maxlength="11"><p class="description">شماره موبایل ایران با ۰۹؛ این مقدار ذخیره نمی‌شود.</p></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-test-sms-message">متن پیامک</label></th><td><textarea id="mtal-test-sms-message" class="large-text" rows="4" maxlength="4000">' . esc_textarea( $default_message ) . '</textarea><p class="description">متن قابل ویرایش است و پس از ارسال ذخیره نمی‌شود.</p></td></tr>';
		echo '</tbody></table>';
		echo '<p><button type="button" class="button button-secondary" id="mtal-test-sms-send">ارسال پیامک آزمایشی</button> <span id="mtal-test-sms-result" role="status" aria-live="polite" style="white-space:pre-line"></span></p>';
		echo '<script>
		(function(){
			var button=document.getElementById("mtal-test-sms-send");
			var result=document.getElementById("mtal-test-sms-result");
			if(!button||!result){return;}
			button.addEventListener("click",function(){
				if(button.disabled){return;}
				var recipient=document.getElementById("mtal-test-sms-recipient").value;
				var message=document.getElementById("mtal-test-sms-message").value;
				if(!recipient.trim()||!message.trim()){result.textContent="شماره مقصد و متن پیامک را وارد کنید.";return;}
				if(!window.confirm("فقط یک پیامک به شماره واردشده ارسال شود؟")){return;}
				button.disabled=true;
				result.textContent="در حال ارسال درخواست به پیامیتو…";
				var body=new URLSearchParams();
				body.append("action","mtal_booking_send_test_sms");
				body.append("nonce","' . esc_js( $nonce ) . '");
				body.append("recipient",recipient);
				body.append("message",message);
				window.fetch("' . esc_url( admin_url( 'admin-ajax.php' ) ) . '",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded; charset=UTF-8"},body:body.toString()})
				.then(function(response){return response.json().then(function(data){return {ok:response.ok,data:data};});})
				.then(function(response){
					var payload=response.data&&response.data.data?response.data.data:{};
					var message=payload.message||(response.data&&response.data.message)||"پاسخ قابل‌خواندن از سرور دریافت نشد.";
					var diagnostics=payload.provider_diagnostics||{};
					var details=[];
					if(diagnostics.ret_status!==undefined&&diagnostics.ret_status!==null){details.push("RetStatus: "+String(diagnostics.ret_status));}
					if(diagnostics.str_ret_status){details.push("StrRetStatus: "+String(diagnostics.str_ret_status));}
					if(diagnostics.value){details.push("Value: "+String(diagnostics.value));}
					result.textContent=message+(details.length?"\\n\\nجزئیات پاسخ پیامیتو:\\n"+details.join("\\n"):"");
				})
				.catch(function(){result.textContent="ارتباط با سرور قطع شد؛ نتیجه ممکن است نامشخص باشد. پیش از تلاش دوباره پنل پیامیتو را بررسی کنید.";})
				.finally(function(){button.disabled=false;});
			});
		})();
		</script>';
	}

	/**
	 * Read-only integration and queue status; this does not send a test SMS.
	 */
	private static function render_status() {
		$provider_status = 'اطلاعات اتصال پیامیتو کامل نیست یا سرویس آماده ارسال نیست.';
		$credential_error = class_exists( 'MTAL_Payamito_SMS_Provider' ) && MTAL_Payamito_SMS_Provider::has_credential_error();
		if ( $credential_error ) {
			$provider_status = 'کلید ذخیره‌شده پیامیتو قابل رمزگشایی نیست؛ کلید API را دوباره وارد و تنظیمات را ذخیره کنید.';
		}
		if ( ! $credential_error && class_exists( 'MTAL_Integration' ) ) {
			$provider = MTAL_Integration::get_sms_provider();
			if ( ! is_wp_error( $provider ) && is_object( $provider ) && is_callable( array( $provider, 'is_available' ) ) ) {
				$provider_status = $provider->is_available()
					? 'اطلاعات اتصال پیامیتو کامل است؛ این بررسی به معنی آزمایش زنده API نیست.'
					: 'اطلاعات اتصال پیامیتو کامل نیست یا سرویس آماده ارسال نیست.';
				if ( $provider->is_available() && is_callable( array( $provider, 'supports_text' ) ) ) {
					$provider_status .= $provider->supports_text()
						? ' ارسال متن مستقیم از طریق پیامیتو فعال است.'
						: ' ارسال پیامک پیامیتو پیکربندی نشده است.';
				}
			}
		}

		echo '<hr><h3>وضعیت سرویس و صف اعلان‌ها</h3>';
		echo '<p><strong>وضعیت اتصال پیامک:</strong> ' . esc_html( $provider_status ) . '</p>';
		echo '<p class="description">آماده بودن سرویس فقط کامل بودن تنظیمات محلی را نشان می‌دهد و به معنی آزمایش زنده API یا ارسال موفق پیامک نیست.</p>';

		if ( ! class_exists( 'MTAL_Notification_Storage' ) ) {
			echo '<p>اطلاعات صف اعلان‌ها در دسترس نیست.</p>';
			return;
		}

		global $wpdb;
		$table = MTAL_Notification_Storage::table_name();
		$counts = array();
		foreach ( array( 'queued', 'processing', 'sent', 'failed', 'uncertain' ) as $status ) {
			$counts[ $status ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
		}
		$labels = array(
			'queued' => 'در انتظار',
			'processing' => 'در حال پردازش',
			'sent' => 'پذیرفته‌شده توسط پیامیتو',
			'failed' => 'ناموفق / ردشده',
			'uncertain' => 'نتیجه نامشخص؛ نیازمند بررسی',
		);
		echo '<table class="widefat striped" style="max-width:600px"><thead><tr><th>وضعیت</th><th>تعداد</th></tr></thead><tbody>';
		foreach ( $labels as $status => $label ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( number_format_i18n( $counts[ $status ] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
