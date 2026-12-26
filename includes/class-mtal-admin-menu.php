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
		// Reorganize only MTAL-owned submenu links after every MTAL screen is registered.
		add_action( 'admin_menu', array( __CLASS__, 'register_section_navigation' ), 999 );
		add_action( 'admin_head', array( __CLASS__, 'hide_legacy_navigation_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_dashboard_assets' ) );
		add_action( 'admin_post_mtal_booking_save_lifecycle_settings', array( __CLASS__, 'save_lifecycle_settings' ) );
		add_action( 'admin_post_mtal_booking_save_general_settings', array( __CLASS__, 'save_general_settings' ) );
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


	/**
	 * Replace the flat MTAL submenu with six clear entry points:
	 * dashboard, bookings, suites, messaging, identity/login, and settings/health.
	 *
	 * Existing screen registrations, callbacks, capabilities, URLs, and handlers
	 * remain intact. Only links inside the MTAL-owned menu are reorganized.
	 */
	public static function register_section_navigation() {
		$sections = array(
			array( 'slug' => 'mtal-section-bookings', 'title' => 'رزروها', 'capability' => 'read', 'callback' => 'render_bookings_section' ),
			array( 'slug' => 'mtal-section-suites', 'title' => 'سوئیت‌ها', 'capability' => 'read', 'callback' => 'render_suites_section' ),
			array( 'slug' => 'mtal-section-messaging', 'title' => 'پیام‌رسانی', 'capability' => 'manage_options', 'callback' => 'render_messaging_section' ),
			array( 'slug' => 'mtal-section-identity', 'title' => 'ورود، عضویت و هویت', 'capability' => 'manage_options', 'callback' => 'render_identity_section' ),
			array( 'slug' => 'mtal-section-settings', 'title' => 'تنظیمات و سلامت سیستم', 'capability' => 'manage_options', 'callback' => 'render_system_section' ),
		);

		foreach ( $sections as $section ) {
			if ( ! current_user_can( $section['capability'] ) ) {
				continue;
			}
			add_submenu_page(
				self::PAGE_SLUG,
				$section['title'],
				$section['title'],
				$section['capability'],
				$section['slug'],
				array( __CLASS__, $section['callback'] )
			);
		}

		// Do not unregister or remove legacy submenu entries: WordPress uses their
		// registration metadata to authorize direct admin.php?page=... requests.
		// Their visual links are hidden by hide_legacy_navigation_links() instead.
	}


	/**
	 * Hide legacy MTAL submenu links visually while preserving their WordPress
	 * page registration and direct-access routing metadata.
	 */
	public static function hide_legacy_navigation_links() {
		$legacy_slugs = array(
			self::SETTINGS_SLUG,
			'mtal-diagnostics',
			'mtal-suite-management',
			'mtal-suite-content',
			'mtal-booking-management',
			'mtal-customer-identity',
			'mtal-account-auth-settings',
			'mtal-account-email-settings',
			'mtal-customer-audit',
			'mtal-customer-migration-preview',
			'mtal-suite-review-management',
			'mtal-suite-source',
			'mtal-identity-resolution-recovery',
		);
		echo '<style>';
		foreach ( $legacy_slugs as $slug ) {
			echo '#toplevel_page_' . esc_attr( self::PAGE_SLUG ) . ' .wp-submenu li:has(> a[href*="page=' . esc_attr( $slug ) . '"]) { display:none !important; }';
		}
		echo '</style>';
	}

	private static function render_section_hub( $title, $description, $links ) {
		if ( ! current_user_can( 'manage_options' )
			&& ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این بخش را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $description ) . '</p>';
		echo '<div class="mtal-admin-section-links" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:16px;max-width:1100px;">';
		foreach ( $links as $link ) {
			if ( ! empty( $link['capability'] ) && ! current_user_can( $link['capability'] ) ) {
				continue;
			}
			echo '<a class="postbox" style="display:block;padding:18px;text-decoration:none;" href="' . esc_url( $link['url'] ) . '">';
			echo '<strong style="display:block;font-size:14px;margin-bottom:6px;">' . esc_html( $link['title'] ) . '</strong>';
			echo '<span style="color:#646970;">' . esc_html( $link['description'] ) . '</span>';
			echo '</a>';
		}
		echo '</div></div>';
	}

	public static function render_bookings_section() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه مدیریت رزروها را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		self::render_section_hub( 'مدیریت رزروها', 'درخواست‌های رزرو، رزروهای دستی و سوابق را از بخش مدیریتی MTAL پیگیری کنید.', array(
			array( 'title' => 'رزروهای اینترنتی و مدیریت رزروها', 'description' => 'درخواست‌ها، وضعیت رزرو و عملیات مجاز.', 'url' => admin_url( 'admin.php?page=mtal-booking-management&mtal_booking_type=online' ) ),
			array( 'title' => 'رزروهای دستی', 'description' => 'مشاهده و مدیریت رزروهای ثبت‌شده توسط مدیر.', 'url' => admin_url( 'admin.php?page=mtal-booking-management&mtal_booking_type=manual' ) ),
			array( 'title' => 'سوابق تاریخی اقامت', 'description' => 'مشاهده سوابق آرشیوی اقامت‌ها.', 'url' => admin_url( 'admin.php?page=mtal-booking-management&mtal_booking_type=history' ) ),
		) );
	}

	public static function render_suites_section() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه مدیریت سوئیت‌ها را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$links = array(
			array( 'title' => 'مدیریت سوئیت‌ها', 'description' => 'فهرست سوئیت‌ها، مشخصات، ظرفیت و تنظیمات عملیاتی.', 'url' => admin_url( 'admin.php?page=mtal-suite-management' ) ),
			array( 'title' => 'مدیریت نظرات', 'description' => 'بررسی و مدیریت دیدگاه‌های ثبت‌شده برای سوئیت‌ها.', 'url' => admin_url( 'admin.php?page=mtal-suite-review-management' ) ),
			array( 'title' => 'منبع محتوایی سوئیت‌ها', 'description' => 'تنظیم منبع محتوای سوئیت‌ها و نوع نوشته متصل.', 'url' => admin_url( 'admin.php?page=mtal-suite-source' ), 'capability' => 'manage_options' ),
		);
		if ( class_exists( 'MTAL_Suite_Registry' ) && current_user_can( MTAL_Suite_Registry::CONTENT_CAPABILITY )
			&& class_exists( 'MTAL_Suite_Source_Settings' ) && 'native' === MTAL_Suite_Source_Settings::get_mode() ) {
			$links[] = array( 'title' => 'محتوای سوئیت‌ها', 'description' => 'مدیریت محتوای نمایشی سوئیت‌ها.', 'url' => admin_url( 'admin.php?page=mtal-suite-content' ), 'capability' => MTAL_Suite_Registry::CONTENT_CAPABILITY );
		}
		self::render_section_hub( 'مدیریت سوئیت‌ها', 'اطلاعات و امکانات سوئیت‌ها را در همین بخش مدیریت کنید.', $links );
	}

	public static function render_messaging_section() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به تنظیمات پیام‌رسانی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		self::render_section_hub( 'پیام‌رسانی', 'تنظیمات سرویس‌ها، رویدادها و گزارش ارسال پیام‌ها در یک بخش گردآوری شده‌اند.', array(
			array( 'title' => 'پیامک و اعلان‌ها', 'description' => 'سرویس پیامک، قالب‌ها و گیرندگان اعلان‌ها.', 'url' => admin_url( 'admin.php?page=' . self::SETTINGS_SLUG . '&tab=sms' ) ),
			array( 'title' => 'ایمیل و SMTP', 'description' => 'مسیر ارسال ایمیل و تنظیمات اتصال.', 'url' => admin_url( 'admin.php?page=mtal-account-email-settings' ) ),
			array( 'title' => 'چرخه اقامت و یادآوری‌ها', 'description' => 'فعال‌سازی اعلان‌های رویدادهای چرخه اقامت.', 'url' => admin_url( 'admin.php?page=' . self::SETTINGS_SLUG . '&tab=lifecycle' ) ),
			array( 'title' => 'گزارش پیامک‌ها', 'description' => 'مشاهده گزارش و خطاهای پیامک.', 'url' => admin_url( 'admin.php?page=' . self::SETTINGS_SLUG . '&tab=sms_logs' ) ),
		) );
	}

	public static function render_identity_section() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به مدیریت هویت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		self::render_section_hub( 'ورود، عضویت و هویت', 'تنظیمات ورود و ابزارهای مدیریت هویت MTAL در این بخش قرار دارند.', array(
			array( 'title' => 'هویت مشتریان', 'description' => 'دفترچه مشتریان، حساب‌های متصل و گزارش رویدادهای هویتی.', 'url' => admin_url( 'admin.php?page=mtal-customer-identity' ) ),
			array( 'title' => 'تنظیمات ورود و OTP', 'description' => 'روش‌های ورود و تنظیمات احراز هویت حساب.', 'url' => admin_url( 'admin.php?page=mtal-account-auth-settings' ) ),
			array( 'title' => 'بازیابی عملیات حل هویت', 'description' => 'بررسی و بازیابی عملیات هویتی ناتمام یا نیازمند رسیدگی.', 'url' => admin_url( 'admin.php?page=mtal-identity-resolution-recovery' ) ),
		) );
	}

	public static function render_system_section() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به تنظیمات سیستم را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		self::render_section_hub( 'تنظیمات و سلامت سیستم', 'تنظیمات عمومی MTAL و ابزارهای عیب‌یابی در این بخش قرار دارند.', array(
			array( 'title' => 'تنظیمات عمومی MTAL', 'description' => 'تنظیمات پایه و رفتار عمومی افزونه.', 'url' => admin_url( 'admin.php?page=' . self::SETTINGS_SLUG . '&tab=general' ) ),
			array( 'title' => 'وضعیت سرویس‌های اتصال', 'description' => 'نمای کلی وضعیت سرویس‌های متصل.', 'url' => admin_url( 'admin.php?page=' . self::SETTINGS_SLUG . '&tab=integrations' ) ),
			array( 'title' => 'عیب‌یابی و گزارش‌ها', 'description' => 'ابزارهای تشخیصی مدیریتی MTAL.', 'url' => admin_url( 'admin.php?page=mtal-diagnostics' ) ),
		) );
	}

	public static function enqueue_dashboard_assets( $hook_suffix ) {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		$engine_path = MTAL_PC_PATH . 'assets/js/persian-calendar-standalone.js';
		$engine_url  = MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js';
		wp_register_script( 'mtal-persian-calendar-engine', $engine_url, array(), file_exists( $engine_path ) ? (string) filemtime( $engine_path ) : MTAL_PC_VERSION, true );

		$calendar_css_path = MTAL_PC_PATH . 'assets/css/mtal-calendar.css';
		wp_enqueue_style( 'mtal-persian-calendar-css', MTAL_PC_URL . 'assets/css/mtal-calendar.css', array(), file_exists( $calendar_css_path ) ? (string) filemtime( $calendar_css_path ) : MTAL_PC_VERSION );
		$calendar_init_path = MTAL_PC_PATH . 'assets/js/datepicker-init.js';
		wp_enqueue_script( 'mtal-persian-calendar-init', MTAL_PC_URL . 'assets/js/datepicker-init.js', array( 'mtal-persian-calendar-engine' ), file_exists( $calendar_init_path ) ? (string) filemtime( $calendar_init_path ) : MTAL_PC_VERSION, true );
		wp_localize_script( 'mtal-persian-calendar-init', 'mtalCalendarConfig', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'isUserLoggedIn' => true,
			'nonce' => wp_create_nonce( 'mtal_calendar_rules_nonce' ),
			'maxMonths' => 3,
			'postId' => 0,
			'suiteId' => 0,
			'blockedDates' => array(),
			'reservedDates' => array(),
			'holidayDates' => array(),
			'manualPrices' => array(),
			'periodicDiscountCampaigns' => array(),
			'regularPrice' => 0,
			'weekendPrice' => 0,
			'baseCapacity' => 2,
			'extraGuestPrice' => 0,
			'maxGuests' => 2,
		) );

		$css_path = MTAL_PC_PATH . 'assets/css/mtal-admin-dashboard.css';
		$js_path  = MTAL_PC_PATH . 'assets/js/mtal-my-account-panel.js';
		wp_enqueue_style( 'mtal-admin-dashboard', MTAL_PC_URL . 'assets/css/mtal-admin-dashboard.css', array(), file_exists( $css_path ) ? (string) filemtime( $css_path ) : MTAL_PC_VERSION );
		wp_enqueue_script( 'mtal-my-account-panel', MTAL_PC_URL . 'assets/js/mtal-my-account-panel.js', array( 'mtal-persian-calendar-engine' ), file_exists( $js_path ) ? (string) filemtime( $js_path ) : MTAL_PC_VERSION, true );
	}

	public static function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) && ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		if ( class_exists( 'MTAL_My_Account_Panel' ) && class_exists( 'MTAL_Suite_Registry' ) && function_exists( 'wc_get_orders' ) ) {
			MTAL_My_Account_Panel::render_wordpress_admin_dashboard();
			return;
		}

		echo '<div class="wrap"><h1>داشبورد MTAL Booking</h1><p>سرویس داشبورد هنوز آماده نیست.</p></div>';
	}

	/**
	 * Save global lifecycle SMS notification preferences.
	 * These switches do not alter the booking lifecycle or scheduled transitions.
	 */
	public static function save_lifecycle_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه تغییر تنظیمات چرخه اقامت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_booking_save_lifecycle_settings', 'mtal_booking_lifecycle_nonce' );
		$posted = isset( $_POST['notifications'] ) && is_array( $_POST['notifications'] ) ? wp_unslash( $_POST['notifications'] ) : array();
		MTAL_Booking_Lifecycle::update_notification_settings( $posted );
		$redirect = add_query_arg(
			array(
				'page' => self::SETTINGS_SLUG,
				'tab' => 'lifecycle',
				'mtal_lifecycle_saved' => '1',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render notification-only switches for lifecycle events.
	 */
	private static function render_lifecycle_settings() {
		if ( ! class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			echo '<h2>چرخه اقامت و یادآوری‌ها</h2><div class="notice notice-error"><p>سرویس چرخه اقامت در دسترس نیست.</p></div>';
			return;
		}
		$settings = MTAL_Booking_Lifecycle::get_settings();
		$fields = array(
			'enable_checkin' => array( 'ورود به اقامت', 'اعلان پیامکی هنگام آغاز اقامت برای مشتری و مدیر اقامتگاه.' ),
			'enable_checkout' => array( 'خروج از اقامت', 'اعلان پیامکی هنگام پایان اقامت برای مشتری و مدیر اقامتگاه.' ),
			'enable_review_ready' => array( 'دعوت به ثبت نقد و بررسی', 'اعلان پیامکی آغاز مهلت ثبت نظر، در صورت فعال بودن امکان ثبت نظر برای رزرو.' ),
			'enable_reminder_day_3' => array( 'یادآوری روز سوم', 'اعلان پیامکی سه روز پس از خروج، فقط در صورت ثبت‌نشدن نظر.' ),
			'enable_reminder_day_7' => array( 'یادآوری روز هفتم', 'اعلان پیامکی هفت روز پس از خروج، مستقل از یادآوری روز سوم و فقط در صورت ثبت‌نشدن نظر.' ),
		);
		if ( isset( $_GET['mtal_lifecycle_saved'] ) && is_scalar( $_GET['mtal_lifecycle_saved'] )
			&& '1' === (string) wp_unslash( $_GET['mtal_lifecycle_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>تنظیمات اعلان‌های چرخه اقامت ذخیره شد. هیچ پیامکی ارسال نشده و زمان‌بندی یا وضعیت رزروها تغییر نکرده است.</p></div>';
		}
		echo '<h2>چرخه اقامت و یادآوری‌ها</h2>';
		echo '<p>این گزینه‌ها فقط ارسال اعلان پیامکی رویدادها را کنترل می‌کنند. غیرفعال‌کردن هر گزینه، زمان‌بندی رویداد، تغییر وضعیت چرخه اقامت یا مهلت ثبت نقد و بررسی را متوقف نمی‌کند. لغو رزرو از بخش مدیریت رزروها انجام می‌شود.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_save_lifecycle_settings">';
		wp_nonce_field( 'mtal_booking_save_lifecycle_settings', 'mtal_booking_lifecycle_nonce' );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $fields as $key => $field ) {
			$enabled = ! empty( $settings[ $key ] );
			echo '<tr><th scope="row">' . esc_html( $field[0] ) . '</th><td>';
			echo '<label><input type="checkbox" name="notifications[' . esc_attr( $key ) . ']" value="yes" ' . checked( $enabled, true, false ) . '> فعال بودن اعلان پیامکی</label>';
			echo '<p class="description">' . esc_html( $field[1] ) . '</p>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		submit_button( 'ذخیره تنظیمات چرخه اقامت' );
		echo '</form>';
	}

	/**
	 * Save general MTAL settings, including the opt-in uninstall table cleanup.
	 */
	public static function save_general_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه تغییر تنظیمات عمومی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_booking_save_general_settings', 'mtal_booking_general_nonce' );
		$enabled = isset( $_POST['delete_tables_on_uninstall'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['delete_tables_on_uninstall'] ) );
		update_option( 'mtal_delete_tables_on_uninstall', $enabled ? 'yes' : 'no', false );
		$redirect = add_query_arg(
			array( 'page' => self::SETTINGS_SLUG, 'tab' => 'general', 'mtal_general_saved' => '1' ),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render general settings. Destructive cleanup is opt-in and runs only on uninstall.
	 */
	private static function render_general_settings() {
		$enabled = 'yes' === get_option( 'mtal_delete_tables_on_uninstall', 'no' );
		if ( isset( $_GET['mtal_general_saved'] ) && '1' === (string) wp_unslash( $_GET['mtal_general_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>تنظیمات عمومی ذخیره شد.</p></div>';
		}
		echo '<h2>تنظیمات عمومی</h2>';
		echo '<p>این گزینه فقط هنگام حذف کامل افزونه، داده‌ها و تنظیمات اختصاصی MTAL Booking را پاک می‌کند. غیرفعال‌کردن افزونه یا به‌روزرسانی آن هیچ داده‌ای را حذف نمی‌کند.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_save_general_settings">';
		wp_nonce_field( 'mtal_booking_save_general_settings', 'mtal_booking_general_nonce' );
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">حذف اطلاعات افزونه هنگام حذف کامل</th><td>';
		echo '<label><input id="mtal-delete-on-uninstall" type="checkbox" name="delete_tables_on_uninstall" value="yes" ' . checked( $enabled, true, false ) . '> حذف اطلاعات اختصاصی MTAL Booking از دیتابیس هنگام Uninstall</label>';
		echo '<p class="description">پیش‌فرض خاموش است. با فعال‌بودن آن، سوئیت‌های مستقل MTAL، تنظیمات و متاهای اختصاصی، نقش مدیر اقامتگاه، زمان‌بندی‌ها و هشت جدول اختصاصی افزونه حذف می‌شوند. سفارش‌ها، پرداخت‌ها، حساب کاربران، محتوای اصلی سایت و داده‌های وردپرس، ووکامرس و سایر افزونه‌ها حفظ می‌شوند.</p>';
		echo '</td></tr></tbody></table>';
		echo '<dialog id="mtal-uninstall-warning" aria-labelledby="mtal-uninstall-warning-title" style="max-width:620px;width:calc(100% - 32px);border:2px solid #b32d2e;border-radius:10px;padding:24px;box-shadow:0 12px 40px rgba(0,0,0,.28);">';
		echo '<h2 id="mtal-uninstall-warning-title" style="color:#b32d2e;margin-top:0;">هشدار جدی: حذف دائمی اطلاعات MTAL Booking</h2>';
		echo '<div style="color:#b32d2e;font-size:14px;line-height:2;">';
		echo '<p><strong>با فعال‌کردن این گزینه، هنگام حذف کامل افزونه MTAL Booking، اطلاعات اختصاصی آن از دیتابیس پاک می‌شود و این عملیات قابل بازگشت نیست.</strong></p>';
		echo '<p><strong>مواردی که حذف می‌شوند:</strong> سوئیت‌های مستقل ساخته‌شده توسط MTAL، تنظیمات و اطلاعات اختصاصی مرتبط با MTAL، نقش و قابلیت‌های اختصاصی مدیر اقامتگاه، زمان‌بندی‌ها و رویدادهای زمان‌بندی‌شده افزونه، داده‌های موقت و هر هشت جدول اختصاصی MTAL Booking.</p>';
		echo '<p><strong>مواردی که حفظ می‌شوند:</strong> سفارش‌ها و سوابق پرداخت ووکامرس، حساب‌های کاربری، محتوای اصلی سایت، تنظیمات و داده‌های وردپرس، ووکامرس و سایر افزونه‌ها.</p>';
		echo '<p><strong>این پاک‌سازی هنگام ذخیره این فرم یا غیرفعال‌کردن افزونه انجام نمی‌شود؛ فقط وقتی اجرا می‌شود که افزونه را از بخش افزونه‌های وردپرس به‌طور کامل حذف کنید.</strong></p>';
		echo '<p><strong>پیش از ادامه، از دیتابیس و فایل‌های سایت نسخه پشتیبان تهیه کنید و مطمئن شوید دیگر به اطلاعات اختصاصی MTAL نیاز ندارید.</strong></p>';
		echo '</div>';
		echo '<p style="text-align:left;margin-bottom:0;"><button type="button" class="button button-primary" id="mtal-uninstall-warning-close">متوجه شدم؛ بستن هشدار</button></p>';
		echo '</dialog>';
		echo '<style>#mtal-uninstall-warning::backdrop{background:rgba(0,0,0,.68)}#mtal-uninstall-warning{direction:rtl;text-align:right}#mtal-uninstall-warning p{margin:0 0 12px}</style>';
		echo '<script>(function(){var checkbox=document.getElementById("mtal-delete-on-uninstall");var dialog=document.getElementById("mtal-uninstall-warning");var closeButton=document.getElementById("mtal-uninstall-warning-close");if(!checkbox||!dialog||!closeButton||typeof dialog.showModal!=="function"){return;}checkbox.addEventListener("change",function(){if(this.checked&&!dialog.open){dialog.showModal();}});closeButton.addEventListener("click",function(){dialog.close("acknowledged");});dialog.addEventListener("cancel",function(event){event.preventDefault();checkbox.checked=false;dialog.close("cancelled");});})();</script>';
		submit_button( 'ذخیره تنظیمات عمومی' );
		echo '</form>';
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
			'sms_logs'      => 'گزارش پیامک‌ها',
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
				self::render_lifecycle_settings();
				break;
			case 'integrations':
				echo '<h2>وضعیت سرویس‌های اتصال</h2><p>نمایش وضعیت سرویس‌های هویت و پیامک در مرحله بعدی توسعه تکمیل خواهد شد.</p>';
				break;
			case 'sms_logs':
				if ( class_exists( 'MTAL_SMS_Log_Admin' ) ) {
					MTAL_SMS_Log_Admin::render();
				}
				break;
			default:
				self::render_general_settings();
				break;
		}
		echo '</div></div>';
	}
}


require_once MTAL_PC_PATH . 'includes/class-mtal-booking-notification-settings.php';
MTAL_Booking_Notification_Settings::init();
