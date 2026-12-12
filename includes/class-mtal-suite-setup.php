<?php
/**
 * First-run setup and source configuration screen.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class MTAL_Suite_Setup {
	const PAGE_SLUG = 'mtal-suite-source';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 30 );
		add_action( 'admin_notices', array( __CLASS__, 'render_admin_notice' ) );
		add_action( 'admin_footer', array( __CLASS__, 'render_modal_script' ) );
		add_action( 'admin_post_mtal_suite_source_save', array( __CLASS__, 'handle_save' ) );
	}

	public static function register_menu() {
		add_submenu_page(
			'mtal-booking',
			'منبع محتوایی سوئیت‌ها',
			'منبع سوئیت‌ها',
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_settings_page' )
		);
	}

	public static function render_admin_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'MTAL_Suite_Source_Settings' ) ) { return; }
		$status = MTAL_Suite_Source_Settings::get_setup_status();
		if ( 'incomplete' === $status['status'] ) {
			echo '<div class="notice notice-warning"><p><strong>راه‌اندازی MTAL Booking تکمیل نشده است.</strong> برای فعال‌کردن مدیریت سوئیت‌ها، منبع محتوایی را انتخاب کنید. <button type="button" class="button button-primary" id="mtal-open-suite-setup">ادامه راه‌اندازی</button></p></div>';
			self::render_modal();
			return;
		}
		if ( 'needs_attention' === $status['status'] ) {
			$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
			echo '<div class="notice notice-error"><p><strong>منبع سوئیت‌های MTAL نیازمند رسیدگی است.</strong> ' . esc_html( $status['message'] ) . ' <a class="button" href="' . esc_url( $url ) . '">بررسی تنظیمات منبع</a></p></div>';
		}
	}

	private static function render_modal() {
		$types = MTAL_Suite_Source_Settings::get_available_post_types();
		echo '<div id="mtal-suite-setup-modal" class="mtal-suite-setup-overlay" role="dialog" aria-modal="true" aria-labelledby="mtal-suite-setup-title" style="display:none;position:fixed;inset:0;z-index:100100;background:rgba(15,23,10,.58);align-items:center;justify-content:center;padding:24px;box-sizing:border-box;">';
		echo '<div style="width:min(620px,100%);max-height:90vh;overflow:auto;background:#fff;border-radius:14px;padding:28px;box-shadow:0 20px 70px rgba(0,0,0,.24);direction:rtl;">';
		echo '<button type="button" id="mtal-close-suite-setup" aria-label="بستن" style="float:left;border:0;background:transparent;font-size:24px;cursor:pointer;">&times;</button>';
		echo '<h1 id="mtal-suite-setup-title" style="margin-top:0;">به MTAL Booking خوش آمدید</h1>';
		echo '<p>برای شروع، مشخص کنید اطلاعات محتوایی سوئیت‌ها از کجا تأمین شود. تنظیمات رزرو، قیمت، ظرفیت و تقویم در مدل مستقل MTAL نگهداری می‌شوند.</p>';
		self::render_source_form( false, array(), $types );
		echo '</div></div>';
	}

	private static function render_source_form( $is_settings_page, $settings, $types ) {
		$mode = isset( $settings['mode'] ) ? $settings['mode'] : '';
		$source = isset( $settings['source_post_type'] ) ? $settings['source_post_type'] : '';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-suite-source-form">';
		echo '<input type="hidden" name="action" value="mtal_suite_source_save">';
		wp_nonce_field( MTAL_Suite_Source_Settings::NONCE_ACTION, 'mtal_suite_source_nonce' );

		echo '<fieldset style="border:1px solid #dcdcde;border-radius:10px;padding:16px;margin:18px 0;">';
		echo '<legend style="font-weight:600;padding:0 8px;">روش تأمین محتوای سوئیت‌ها</legend>';
		echo '<p><label><input type="radio" name="mode" value="external" ' . checked( 'external', $mode, false ) . '> <strong>استفاده از CPT موجود سایت</strong></label><br><span class="description">عنوان، توضیحات و تصویر از نوع نوشته انتخابی دریافت می‌شود.</span></p>';
		echo '<p><label><input type="radio" name="mode" value="native" ' . checked( 'native', $mode, false ) . '> <strong>استفاده از ساختار مستقل MTAL</strong></label><br><span class="description">مدیریت محتوای سوئیت‌ها به‌طور کامل توسط MTAL انجام می‌شود.</span></p>';
		echo '<p><label for="mtal-suite-source-post-type"><strong>نوع نوشته منبع</strong></label><br>';
		echo '<select id="mtal-suite-source-post-type" name="source_post_type" style="min-width:260px;max-width:100%;">';
		echo '<option value="">انتخاب CPT</option>';
		if ( $source && ! isset( $types[ $source ] ) ) {
			echo '<option value="' . esc_attr( $source ) . '" selected disabled>' . esc_html( $source . ' — در دسترس نیست' ) . '</option>';
		}
		foreach ( $types as $name => $object ) {
			echo '<option value="' . esc_attr( $name ) . '" ' . selected( $source, $name, false ) . '>' . esc_html( $object->labels->singular_name . ' (' . $name . ')' ) . '</option>';
		}
		echo '</select></p>';
		if ( empty( $types ) ) {
			echo '<p class="description">در حال حاضر CPT عمومی و مدیریتی دیگری برای انتخاب وجود ندارد؛ می‌توانید حالت مستقل MTAL را انتخاب کنید.</p>';
		}
		echo '</fieldset>';

		if ( $is_settings_page ) {
			echo '<div class="notice notice-warning inline"><p><strong>هشدار تغییر منبع:</strong> تغییر منبع، متاهای اتصال فعلی را حذف نمی‌کند؛ اما سوئیت‌های متصل به منبع قبلی ممکن است تا زمان بازبینی و اتصال مجدد در فهرست عمومی نمایش داده نشوند. اطلاعات رزرو و قیمت‌گذاری حذف نمی‌شوند.</p></div>';
			echo '<p><label><input type="checkbox" name="confirm_source_change" value="1"> متوجه اثر تغییر منبع بر ارتباط سوئیت‌های موجود هستم و این تغییر را آگاهانه تأیید می‌کنم.</label></p>';
		}

		submit_button( $is_settings_page ? 'ذخیره تنظیمات منبع' : 'ذخیره و تکمیل راه‌اندازی', 'primary' );
		echo '</form>';
	}

	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$status = MTAL_Suite_Source_Settings::get_setup_status();
		$settings = $status['settings'];
		$types = MTAL_Suite_Source_Settings::get_available_post_types();
		echo '<div class="wrap" dir="rtl"><h1>منبع محتوایی سوئیت‌ها</h1>';
		if ( isset( $_GET['mtal_source_saved'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_source_saved'] ) ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>تنظیمات منبع سوئیت‌ها ذخیره شد.</p></div>';
		}
		if ( isset( $_GET['mtal_source_error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['mtal_source_error'] ) ) ) . '</p></div>';
		}
		echo '<p>' . esc_html( $status['message'] ) . '</p>';
		self::render_source_form( true, $settings, $types );
		echo '</div>';
	}

	public static function render_modal_script() {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'MTAL_Suite_Source_Settings' ) ) { return; }
		$status = MTAL_Suite_Source_Settings::get_setup_status();
		if ( 'incomplete' !== $status['status'] && ! isset( $_GET['page'] ) || ( isset( $_GET['page'] ) && self::PAGE_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) && 'incomplete' !== $status['status'] ) ) { return; }
		echo '<style>.mtal-suite-setup-overlay.is-open{display:flex!important}.mtal-suite-setup-overlay .button-primary{background:#637426;border-color:#637426}</style>';
		echo '<script>(function(){document.querySelectorAll(".mtal-suite-source-form").forEach(function(form){var radios=form.querySelectorAll("input[name=mode]");var select=form.querySelector("select[name=source_post_type]");function sync(){var selected=form.querySelector("input[name=mode]:checked");if(select){select.disabled=!selected||selected.value!=="external";}}radios.forEach(function(r){r.addEventListener("change",sync);});sync();});var modal=document.getElementById("mtal-suite-setup-modal");if(!modal)return;var open=function(){modal.classList.add("is-open");};var close=function(){modal.classList.remove("is-open");};var trigger=document.getElementById("mtal-open-suite-setup");var closer=document.getElementById("mtal-close-suite-setup");if(trigger)trigger.addEventListener("click",open);if(closer)closer.addEventListener("click",close);modal.addEventListener("click",function(e){if(e.target===modal)close();});document.addEventListener("keydown",function(e){if(e.key==="Escape")close();});open();})();</script>';
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه تغییر تنظیمات منبع سوئیت‌ها را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$type = isset( $_POST['source_post_type'] ) ? sanitize_key( wp_unslash( $_POST['source_post_type'] ) ) : '';
		$nonce = isset( $_POST['mtal_suite_source_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['mtal_suite_source_nonce'] ) ) : '';
		$allow_change = isset( $_POST['confirm_source_change'] ) && '1' === (string) wp_unslash( $_POST['confirm_source_change'] );
		$result = MTAL_Suite_Source_Settings::save_settings(
			array( 'mode' => $mode, 'source_post_type' => $type ),
			$nonce,
			$allow_change
		);

		$target = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		if ( is_wp_error( $result ) ) {
			$target = add_query_arg( 'mtal_source_error', rawurlencode( $result->get_error_message() ), $target );
		} else {
			$target = add_query_arg( 'mtal_source_saved', '1', $target );
		}
		wp_safe_redirect( $target );
		exit;
	}
}

MTAL_Suite_Setup::init();
