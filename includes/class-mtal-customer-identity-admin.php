<?php
/**
 * Unified administrator interface for MTAL customer identity.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Identity_Admin {

	const PAGE_SLUG = 'mtal-customer-identity';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 90 );
		add_action( 'show_user_profile', array( __CLASS__, 'render_readonly_phone' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_readonly_phone' ) );
	}

	public static function register_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Replace the former standalone identity submenu entries with one hub.
		remove_submenu_page( 'mtal-booking', 'mtal-customer-audit' );
		remove_submenu_page( 'mtal-booking', 'mtal-customer-migration-preview' );

		add_submenu_page(
			'mtal-booking',
			'هویت مشتریان',
			'هویت مشتریان',
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	private static function tabs() {
		return array(
			'overview'  => 'نمای کلی',
			'migration' => 'مهاجرت حساب‌ها',
			'accounts'  => 'حساب‌های متصل',
			'customers' => 'دفترچه مشتریان',
			'family'    => 'پرونده خانوادگی',
			'merge'     => 'ادغام پرونده‌ها',
			'settings'  => 'تنظیمات هویت',
			'audit'     => 'گزارش رویدادها',
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به مدیریت هویت مشتریان را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$tabs = self::tabs();
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'overview';
		}

		echo '<div class="wrap"><h1>هویت مشتریان</h1>';
		echo '<p>مدیریت یکپارچه پرونده‌های مشتری، حساب‌های WordPress و سوابق هویتی MTAL.</p>';
		echo '<nav class="nav-tab-wrapper" aria-label="بخش‌های هویت مشتریان">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				array( 'page' => self::PAGE_SLUG, 'tab' => $key ),
				admin_url( 'admin.php' )
			);
			$class = $active === $key ? ' nav-tab-active' : '';
			echo '<a class="nav-tab' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav><div class="mtal-identity-tab" style="padding-top:16px;">';

		switch ( $active ) {
			case 'migration':
				MTAL_Customer_Registry::render_legacy_migration_page();
				break;
			case 'audit':
				MTAL_Customer_Registry::render_audit_page();
				break;
			case 'overview':
				self::render_overview();
				break;
			case 'accounts':
				self::render_placeholder( 'حساب‌های متصل', 'مدیریت اتصال، قطع اتصال و جایگزینی حساب‌ها پس از تکمیل آزمون‌های مرحله Account Mapping در این تب قرار می‌گیرد.' );
				break;
			case 'customers':
				self::render_placeholder( 'دفترچه مشتریان', 'جست‌وجو و مدیریت پرونده‌های مرکزی مشتریان در این بخش پیاده‌سازی خواهد شد.' );
				break;
			case 'family':
				self::render_placeholder( 'پرونده خانوادگی', 'مدیریت اعضای مستقل خانواده و دسترسی یک‌طرفه سرپرست در مرحله مربوط اضافه خواهد شد.' );
				break;
			case 'merge':
				self::render_placeholder( 'ادغام پرونده‌ها', 'ابزار ادغام کنترل‌شده فقط پس از تکمیل قواعد مالکیت، تأیید مدیرکل و ثبت ممیزی ساخته خواهد شد.' );
				break;
			case 'settings':
				self::render_placeholder( 'تنظیمات هویت', 'تنظیمات سیاست‌های هویتی و اتصال provider در این تب متمرکز خواهد شد.' );
				break;
		}

		echo '</div></div>';
	}

	private static function render_overview() {
		global $wpdb;
		$customers_table = MTAL_Customer_Registry::table_name();
		$accounts_table = MTAL_Customer_Registry::accounts_table_name();
		$customers = 0;
		$active_accounts = 0;

		$customers_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $customers_table ) ) ) === $customers_table;
		$accounts_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $accounts_table ) ) ) === $accounts_table;
		if ( $customers_exists ) {
			$customers = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$customers_table}" );
		}
		if ( $accounts_exists ) {
			$active_accounts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$accounts_table} WHERE status = 'active' AND active_customer_id IS NOT NULL AND active_wp_user_id IS NOT NULL" );
		}

		echo '<h2>نمای کلی هویت مشتریان</h2>';
		echo '<p>این صفحه نقطه ورود واحد برای ابزارهای هویت مشتری در MTAL Booking است.</p>';
		echo '<div class="notice notice-info inline"><p>در این نسخه، تب مهاجرت فقط پیش‌نمایش خواندنی دارد؛ هیچ مهاجرت واقعی از این صفحه اجرا نمی‌شود.</p></div>';
		echo '<table class="widefat striped" style="max-width:620px"><tbody>';
		echo '<tr><th scope="row">پرونده‌های مرکزی ثبت‌شده</th><td>' . esc_html( number_format_i18n( $customers ) ) . '</td></tr>';
		echo '<tr><th scope="row">اتصال‌های فعال حساب</th><td>' . esc_html( number_format_i18n( $active_accounts ) ) . '</td></tr>';
		echo '</tbody></table>';
	}

	private static function render_placeholder( $title, $description ) {
		echo '<h2>' . esc_html( $title ) . '</h2>';
		echo '<div class="notice notice-info inline"><p>' . esc_html( $description ) . '</p></div>';
		echo '<p>این تب در ساختار نهایی قرار دارد؛ قابلیت عملیاتی آن هنوز آماده نیست و نباید به‌عنوان قابلیت فعال تلقی شود.</p>';
	}

	/**
	 * Show the central MTAL phone on user profiles without allowing edits here.
	 */
	public static function render_readonly_phone( $user ) {
		if ( ! current_user_can( 'manage_options' ) || ! $user instanceof WP_User ) {
			return;
		}

		$customer = MTAL_Customer_Registry::get_by_user_id( $user->ID );
		$phone = $customer && ! empty( $customer->phone ) ? (string) $customer->phone : '';
		$display_phone = $phone ? '0' . $phone : '—';

		echo '<h2>اطلاعات هویتی MTAL</h2>';
		echo '<table class="form-table" role="presentation"><tr>';
		echo '<th><label for="mtal-customer-phone-readonly">شماره تلفن MTAL</label></th><td>';
		echo '<input type="text" id="mtal-customer-phone-readonly" class="regular-text" value="' . esc_attr( $display_phone ) . '" readonly aria-readonly="true">';
		echo '<p class="description">این مقدار از پرونده مرکزی مشتری خوانده می‌شود و در صفحه ویرایش کاربر قابل تغییر نیست. برای تغییر شماره از زبانه «MTAL Booking ← هویت مشتریان» و مسیر مجاز مدیریت هویت استفاده خواهد شد.</p>';
		echo '</td></tr></table>';
	}
}
