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
			self::PAGE_SLUG, // The top-level MTAL Booking item already opens the dashboard.
			self::SETTINGS_SLUG,
			'mtal-manual-bookings', // Manual booking and history creation now live in Bookings section tabs.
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
			'mtal-identity-recovery',
		);
		echo '<style>';
		foreach ( $legacy_slugs as $slug ) {
			echo '#toplevel_page_' . esc_attr( self::PAGE_SLUG ) . ' .wp-submenu li:has(> a[href*="page=' . esc_attr( $slug ) . '"]) { display:none !important; }';
		}
		echo '</style>';
	}

	/**
	 * Render an MTAL section as one persistent admin screen with horizontal tabs.
	 * The selected feature is rendered below the tabs without navigating to its
	 * legacy admin.php?page=... screen.
	 */
	private static function render_section_tabs( $title, $description, $section_slug, $tabs, $default_tab ) {
		$active = isset( $_GET['mtal_section_tab'] ) ? sanitize_key( wp_unslash( $_GET['mtal_section_tab'] ) ) : $default_tab;
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = $default_tab;
		}
		if ( empty( $tabs[ $active ]['capability'] ) || ! current_user_can( $tabs[ $active ]['capability'] ) ) {
			$active = $default_tab;
		}
		if ( ! isset( $tabs[ $active ] ) || ( ! empty( $tabs[ $active ]['capability'] ) && ! current_user_can( $tabs[ $active ]['capability'] ) ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این بخش را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap mtal-admin-section"><h1>' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $description ) . '</p>';
		echo '<nav class="nav-tab-wrapper mtal-admin-section__tabs" aria-label="' . esc_attr( $title ) . '">';
		foreach ( $tabs as $key => $tab ) {
			if ( ! empty( $tab['capability'] ) && ! current_user_can( $tab['capability'] ) ) {
				continue;
			}
			$url = add_query_arg(
				array( 'page' => $section_slug, 'mtal_section_tab' => $key ),
				admin_url( 'admin.php' )
			);
			$class = $active === $key ? ' nav-tab-active' : '';
			echo '<a class="nav-tab' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $tab['label'] ) . '</a>';
		}
		echo '</nav><div class="mtal-admin-section__content" style="padding-top:18px;">';
		call_user_func( $tabs[ $active ]['render'] );
		echo '</div></div>';
	}

	public static function render_bookings_section() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه مدیریت رزروها را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$tabs = array(
			'online' => array( 'label' => 'رزروها', 'capability' => 'read', 'render' => static function () { $_GET['mtal_booking_type'] = 'online'; MTAL_Booking_Admin::render_page(); } ),
			'manual' => array( 'label' => 'ایجاد رزرو دستی', 'capability' => 'read', 'render' => static function () { MTAL_Manual_Booking_Repository::render_admin_page(); } ),
			'history' => array( 'label' => 'ایجاد سابقه', 'capability' => 'read', 'render' => static function () { MTAL_Manual_Booking_Repository::render_admin_page(); } ),
			'recovery' => array( 'label' => 'بازیابی عملیات رزرو و سوابق', 'capability' => 'manage_options', 'render' => static function () { MTAL_Manual_Booking_Repository::render_recovery_page(); } ),
		);
		self::render_section_tabs( 'مدیریت رزروها', 'رزروها، ایجاد رزرو دستی، ثبت سابقه تاریخی و بازیابی عملیات نیمه‌تمام در همین صفحه قرار دارند.', 'mtal-section-bookings', $tabs, 'online' );
	}

	public static function render_suites_section() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه مدیریت سوئیت‌ها را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$tabs = array(
			'management' => array( 'label' => 'مدیریت سوئیت‌ها', 'capability' => 'read', 'render' => static function () { MTAL_Suite_Admin::render_page(); } ),
			'reviews' => array( 'label' => 'مدیریت نظرات', 'capability' => 'read', 'render' => static function () { MTAL_Suite_Review_Management::render_admin_page(); } ),
			'source' => array( 'label' => 'منبع سوئیت‌ها', 'capability' => 'manage_options', 'render' => static function () { MTAL_Suite_Setup::render_settings_page(); } ),
		);
		// Native-mode suite content is a dedicated WordPress post type. Keep its
		// editor reachable from the Suites section instead of restoring a flat
		// legacy submenu entry.
		if (
			class_exists( 'MTAL_Suite_Source_Settings' ) &&
			'native' === MTAL_Suite_Source_Settings::get_mode() &&
			current_user_can( MTAL_Suite_Registry::CONTENT_CAPABILITY )
		) {
			$tabs['content'] = array(
				'label' => 'محتوای سوئیت‌ها',
				'capability' => MTAL_Suite_Registry::CONTENT_CAPABILITY,
				'render' => static function () { MTAL_Suite_Admin::render_native_content_redirect_fallback(); },
			);
		}
		self::render_section_tabs( 'مدیریت سوئیت‌ها', 'مدیریت سوئیت‌ها، محتوای پست‌تایپ سوئیت‌ها، نظرات و منبع محتوایی در همین صفحه انجام می‌شود.', 'mtal-section-suites', $tabs, 'management' );
	}

	public static function render_messaging_section() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به تنظیمات پیام‌رسانی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$tabs = array(
			'sms' => array( 'label' => 'پیامک و اعلان‌ها', 'capability' => 'manage_options', 'render' => static function () { MTAL_Booking_Notification_Settings::render(); } ),
			'email' => array( 'label' => 'ایمیل و SMTP', 'capability' => 'manage_options', 'render' => static function () { MTAL_Account_Email_Settings::render(); } ),
			'lifecycle' => array( 'label' => 'چرخه اقامت و یادآوری‌ها', 'capability' => 'manage_options', 'render' => static function () { self::render_lifecycle_settings(); } ),
			'logs' => array( 'label' => 'گزارش پیامک‌ها', 'capability' => 'manage_options', 'render' => static function () { if ( class_exists( 'MTAL_SMS_Log_Admin' ) ) { MTAL_SMS_Log_Admin::render(); } } ),
		);
		self::render_section_tabs( 'پیام‌رسانی', 'تنظیمات پیامک، ایمیل، اعلان‌های چرخه اقامت و گزارش ارسال در همین صفحه قرار دارند.', 'mtal-section-messaging', $tabs, 'sms' );
	}

	public static function render_identity_section() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به مدیریت هویت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$tabs = array(
			'customers' => array( 'label' => 'هویت مشتریان', 'capability' => 'manage_options', 'render' => static function () { MTAL_Customer_Identity_Admin::render_page(); } ),
			'login' => array( 'label' => 'ورود و OTP', 'capability' => 'manage_options', 'render' => static function () { MTAL_Account_Auth_Settings::render_page(); } ),
			'recovery' => array( 'label' => 'بازیابی عملیات حل هویت مشتری', 'capability' => 'manage_options', 'render' => static function () { MTAL_Customer_Identity_Resolution_Recovery::render_page(); } ),
		);
		self::render_section_tabs( 'ورود، عضویت و هویت', 'مدیریت پرونده مشتریان، تنظیمات ورود و بازیابی عملیات حل هویت مشتری در همین صفحه انجام می‌شود.', 'mtal-section-identity', $tabs, 'customers' );
	}

	public static function render_system_section() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به تنظیمات سیستم را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$tabs = array(
			'general' => array( 'label' => 'تنظیمات عمومی', 'capability' => 'manage_options', 'render' => static function () { self::render_general_settings(); } ),
			'integrations' => array( 'label' => 'وضعیت سرویس‌ها', 'capability' => 'manage_options', 'render' => static function () { echo '<h2>وضعیت سرویس‌های اتصال</h2><p>نمایش وضعیت سرویس‌های هویت و پیامک در مرحله بعدی توسعه تکمیل خواهد شد.</p>'; } ),
			'diagnostics' => array( 'label' => 'عیب‌یابی و گزارش‌ها', 'capability' => 'manage_options', 'render' => static function () { MTAL_Suite_Admin::render_diagnostics_page(); } ),
		);
		self::render_section_tabs( 'تنظیمات و سلامت سیستم', 'تنظیمات عمومی، وضعیت سرویس‌ها و ابزارهای عیب‌یابی در همین صفحه نمایش داده می‌شوند.', 'mtal-section-settings', $tabs, 'general' );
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
