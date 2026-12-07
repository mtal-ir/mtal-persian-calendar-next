<?php
/**
 * Central WordPress admin navigation for MTAL Booking.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Admin_Menu {

	const PAGE_SLUG = 'mtal-booking';
	const SETTINGS_SLUG = 'mtal-booking-settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 5 );
	}

	public static function register_menu() {
		add_menu_page(
			'MTAL Booking',
			'MTAL Booking',
			'read',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_dashboard' ),
			'dashicons-calendar-alt',
			56
		);

		add_submenu_page(
			self::PAGE_SLUG,
			'داشبورد MTAL',
			'داشبورد MTAL',
			'read',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_dashboard' )
		);

		if ( current_user_can( 'manage_options' ) ) {
			add_submenu_page(
				self::PAGE_SLUG,
				'تنظیمات MTAL Booking',
				'تنظیمات MTAL Booking',
				'manage_options',
				self::SETTINGS_SLUG,
				array( __CLASS__, 'render_settings' )
			);
		}
	}

	public static function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) && ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap"><h1>داشبورد MTAL Booking</h1>';
		echo '<p>به پنل مدیریت MTAL Booking خوش آمدید.</p>';
		echo '<p>برای مدیریت رزروها و سوئیت‌های منتسب به خود از زیرمنوهای همین بخش استفاده کنید.</p></div>';
	}

	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$tabs = array(
			'general'       => 'عمومی',
			'sms'           => 'پیامک و اعلان‌ها',
			'lifecycle'     => 'چرخه اقامت و یادآوری‌ها',
			'integrations'  => 'وضعیت سرویس‌های اتصال',
		);
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'general';
		}

		echo '<div class="wrap"><h1>تنظیمات MTAL Booking</h1><nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				array( 'page' => self::SETTINGS_SLUG, 'tab' => $key ),
				admin_url( 'admin.php' )
			);
			$class = $active === $key ? ' nav-tab-active' : '';
			echo '<a class="nav-tab' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav><div class="mtal-settings-tab" style="padding-top:16px;">';
		switch ( $active ) {
			case 'sms':
				MTAL_Booking_Notification_Settings::render();
				break;
			case 'lifecycle':
				echo '<h2>چرخه اقامت و یادآوری‌ها</h2><p>تنظیمات رویدادهای چرخه اقامت و یادآوری‌ها در مرحله بعدی توسعه اضافه خواهد شد.</p>';
				break;
			case 'integrations':
				echo '<h2>وضعیت سرویس‌های اتصال</h2><p>نمایش وضعیت سرویس‌های هویت و پیامک در مرحله بعدی توسعه تکمیل خواهد شد.</p>';
				break;
			default:
				echo '<h2>تنظیمات عمومی</h2><p>تنظیمات عمومی MTAL Booking در این بخش قرار خواهد گرفت.</p>';
				break;
		}
		echo '</div></div>';
	}
}


require_once MTAL_PC_PATH . 'includes/class-mtal-booking-notification-settings.php';
MTAL_Booking_Notification_Settings::init();
