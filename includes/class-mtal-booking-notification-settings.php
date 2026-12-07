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

	/**
	 * Events and recipient audiences must stay aligned with the resolver.
	 *
	 * @return array
	 */
	private static function get_pattern_fields() {
		return array(
			'mtal_booking_created' => array(
				'label' => 'ایجاد رزرو',
				'audiences' => array( 'customer' => 'مشتری', 'manager' => 'مدیر اقامتگاه' ),
			),
			'mtal_booking_approved' => array(
				'label' => 'تأیید رزرو',
				'audiences' => array( 'customer' => 'مشتری' ),
			),
			'mtal_booking_rejected' => array(
				'label' => 'رد رزرو',
				'audiences' => array( 'customer' => 'مشتری' ),
			),
			'mtal_booking_payment_confirmed' => array(
				'label' => 'تأیید پرداخت',
				'audiences' => array( 'customer' => 'مشتری', 'manager' => 'مدیر اقامتگاه' ),
			),
			'mtal_booking_delta_payment' => array(
				'label' => 'پرداخت مابه‌التفاوت',
				'audiences' => array( 'customer' => 'مشتری' ),
			),
			'mtal_booking_checkin' => array(
				'label' => 'ورود به اقامت',
				'audiences' => array( 'customer' => 'مشتری', 'manager' => 'مدیر اقامتگاه' ),
			),
			'mtal_booking_checkout' => array(
				'label' => 'خروج از اقامت',
				'audiences' => array( 'customer' => 'مشتری', 'manager' => 'مدیر اقامتگاه' ),
			),
			'mtal_booking_review_invitation' => array(
				'label' => 'دعوت به ثبت نظر',
				'audiences' => array( 'customer' => 'مشتری' ),
			),
			'mtal_booking_review_reminder_3' => array(
				'label' => 'یادآوری ثبت نظر؛ روز سوم',
				'audiences' => array( 'customer' => 'مشتری' ),
			),
			'mtal_booking_review_reminder_7' => array(
				'label' => 'یادآوری ثبت نظر؛ روز هفتم',
				'audiences' => array( 'customer' => 'مشتری' ),
			),
		);
	}

	public static function init() {
		add_filter( 'mtal_booking_notification_pattern_id', array( __CLASS__, 'filter_pattern_id' ), 10, 4 );
		add_action( 'admin_post_mtal_booking_save_sms_settings', array( __CLASS__, 'save' ) );
	}

	/**
	 * Supply the configured Nias pattern for an event/audience pair.
	 */
	public static function filter_pattern_id( $pattern_id, $event_type, $recipient_type, $order ) {
		$patterns = get_option( self::PATTERNS_OPTION, array() );
		if ( ! is_array( $patterns ) ) {
			return '';
		}
		$event_type = sanitize_key( $event_type );
		$recipient_type = sanitize_key( $recipient_type );
		if ( ! isset( $patterns[ $event_type ] ) || ! is_array( $patterns[ $event_type ] )
			|| ! isset( $patterns[ $event_type ][ $recipient_type ] ) || ! is_string( $patterns[ $event_type ][ $recipient_type ] ) ) {
			return '';
		}
		return self::sanitize_pattern_id( $patterns[ $event_type ][ $recipient_type ] );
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
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه تغییر تنظیمات پیامک را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_booking_save_sms_settings', 'mtal_booking_sms_nonce' );

		$posted = isset( $_POST['patterns'] ) && is_array( $_POST['patterns'] ) ? wp_unslash( $_POST['patterns'] ) : array();
		$allowed_fields = self::get_pattern_fields();
		$clean_patterns = array();

		foreach ( $allowed_fields as $event_type => $event ) {
			foreach ( $event['audiences'] as $audience => $label ) {
				$event_values = isset( $posted[ $event_type ] ) && is_array( $posted[ $event_type ] ) ? $posted[ $event_type ] : array();
				$raw = isset( $event_values[ $audience ] ) ? $event_values[ $audience ] : '';
				$clean_patterns[ $event_type ][ $audience ] = self::sanitize_pattern_id( $raw );
			}
		}

		$enabled = isset( $_POST['mtal_booking_sms_enabled'] ) && is_string( $_POST['mtal_booking_sms_enabled'] )
			&& 'yes' === wp_unslash( $_POST['mtal_booking_sms_enabled'] );
		update_option( self::PATTERNS_OPTION, $clean_patterns, false );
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
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$enabled = 'yes' === get_option( self::ENABLE_OPTION, 'no' );
		$patterns = get_option( self::PATTERNS_OPTION, array() );
		$patterns = is_array( $patterns ) ? $patterns : array();
		$fields = self::get_pattern_fields();

		if ( isset( $_GET['mtal_sms_saved'] ) && is_scalar( $_GET['mtal_sms_saved'] )
			&& '1' === (string) wp_unslash( $_GET['mtal_sms_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>تنظیمات پیامک با موفقیت ذخیره شد. با ذخیره تنظیمات هیچ پیامکی ارسال نشده است.</p></div>';
		}

		echo '<h2>پیامک و اعلان‌ها</h2>';
		echo '<p>شناسه الگوها را مطابق الگوهای تعریف‌شده در سرویس نیاس وارد کنید. خالی گذاشتن هر فیلد، ارسال همان اعلان برای آن گیرنده را غیرفعال می‌کند.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_save_sms_settings">';
		wp_nonce_field( 'mtal_booking_save_sms_settings', 'mtal_booking_sms_nonce' );

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">ارسال پیامک</th><td>';
		echo '<label><input type="checkbox" name="mtal_booking_sms_enabled" value="yes" ' . checked( $enabled, true, false ) . '> فعال‌سازی ارسال واقعی پیامک‌های MTAL Booking</label>';
		echo '<p class="description">این گزینه به‌صورت پیش‌فرض خاموش است. تا زمانی که آن را فعال نکنید، Worker پیامکی ارسال نخواهد کرد. ذخیره این فرم به‌تنهایی هیچ پیامکی نمی‌فرستد.</p>';
		echo '</td></tr></tbody></table>';

		echo '<h3>شناسه الگوهای پیامک نیاس</h3>';
		echo '<table class="widefat striped" style="max-width:1000px"><thead><tr><th>رویداد</th><th>گیرنده</th><th>شناسه الگوی نیاس</th></tr></thead><tbody>';
		foreach ( $fields as $event_type => $event ) {
			foreach ( $event['audiences'] as $audience => $audience_label ) {
				$event_values = isset( $patterns[ $event_type ] ) && is_array( $patterns[ $event_type ] ) ? $patterns[ $event_type ] : array();
				$value = isset( $event_values[ $audience ] ) ? self::sanitize_pattern_id( $event_values[ $audience ] ) : '';
				echo '<tr>';
				echo '<td>' . esc_html( $event['label'] ) . '</td>';
				echo '<td>' . esc_html( $audience_label ) . '</td>';
				echo '<td><input type="text" class="regular-text" dir="ltr" autocomplete="off" maxlength="100" name="patterns[' . esc_attr( $event_type ) . '][' . esc_attr( $audience ) . ']" value="' . esc_attr( $value ) . '" placeholder="مثلاً 12345"></td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table>';
		echo '<p class="description">شناسه‌ها فقط حروف انگلیسی، اعداد، خط تیره و زیرخط می‌پذیرند. برای هر رویداد و گیرنده، الگوی مستقل قابل تعریف است.</p>';
		submit_button( 'ذخیره تنظیمات پیامک' );
		echo '</form>';

		self::render_status();
	}

	/**
	 * Read-only integration and queue status; this does not send a test SMS.
	 */
	private static function render_status() {
		$provider_status = 'سرویس نیاس در دسترس نیست یا پیکربندی نشده است.';
		if ( class_exists( 'MTAL_Integration' ) ) {
			$provider = MTAL_Integration::get_sms_provider();
			if ( ! is_wp_error( $provider ) && is_object( $provider ) && is_callable( array( $provider, 'is_available' ) ) ) {
				$provider_status = $provider->is_available()
					? 'سرویس پیامک نیاس آماده گزارش شده است.'
					: 'سرویس نیاس در دسترس نیست یا پیکربندی نشده است.';
			}
		}

		echo '<hr><h3>وضعیت سرویس و صف اعلان‌ها</h3>';
		echo '<p><strong>وضعیت اتصال پیامک:</strong> ' . esc_html( $provider_status ) . '</p>';
		echo '<p class="description">آماده بودن سرویس فقط وضعیت پیکربندی را نشان می‌دهد و به معنی ارسال موفق پیامک یا اعتبار شناسه الگوها نیست.</p>';

		if ( ! class_exists( 'MTAL_Notification_Storage' ) ) {
			echo '<p>اطلاعات صف اعلان‌ها در دسترس نیست.</p>';
			return;
		}

		global $wpdb;
		$table = MTAL_Notification_Storage::table_name();
		$counts = array();
		foreach ( array( 'queued', 'processing', 'sent', 'failed' ) as $status ) {
			$counts[ $status ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
		}
		$labels = array(
			'queued' => 'در انتظار',
			'processing' => 'در حال پردازش',
			'sent' => 'ارسال‌شده',
			'failed' => 'ناموفق',
		);
		echo '<table class="widefat striped" style="max-width:600px"><thead><tr><th>وضعیت</th><th>تعداد</th></tr></thead><tbody>';
		foreach ( $labels as $status => $label ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( number_format_i18n( $counts[ $status ] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
