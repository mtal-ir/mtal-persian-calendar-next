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
		add_action( 'admin_post_mtal_customer_identity_create', array( __CLASS__, 'handle_create_customer' ) );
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
				self::render_accounts();
				break;
			case 'customers':
				self::render_customers();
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


	/**
	 * Create a central customer record. This never creates a WordPress account.
	 */
	public static function handle_create_customer() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل می‌تواند پرونده مشتری ایجاد کند.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_customer_identity_create', 'mtal_customer_identity_nonce' );

		$profile = array(
			'first_name' => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
			'last_name'  => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
			'phone'      => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'email'      => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
		);

		$operation_id = isset( $_POST['identity_operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['identity_operation_id'] ) ) : '';
		$result = MTAL_Customer_Registry::create_customer( $profile, get_current_user_id(), $operation_id );
		$args = array(
			'page' => self::PAGE_SLUG,
			'tab' => 'customers',
			'mtal_customer_created' => is_wp_error( $result ) ? '0' : '1',
		);
		if ( is_wp_error( $result ) ) {
			$args['mtal_customer_error'] = $result->get_error_code();
		} else {
			$args['customer_id'] = absint( $result->id );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function render_customers() {
		global $wpdb;
		$table = MTAL_Customer_Registry::table_name();
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;

		echo '<h2>دفترچه مشتریان</h2>';
		echo '<p>هر ردیف یک هویت مرکزی MTAL است. ایجاد پرونده در این بخش به‌تنهایی حساب WordPress نمی‌سازد و شماره تلفن خالی نیز مجاز است.</p>';

		if ( isset( $_GET['mtal_customer_created'] ) && '1' === (string) wp_unslash( $_GET['mtal_customer_created'] ) ) {
			echo '<div class="notice notice-success inline"><p>پرونده مشتری با شناسه ' . esc_html( absint( isset( $_GET['customer_id'] ) ? $_GET['customer_id'] : 0 ) ) . ' ایجاد شد. هیچ حساب WordPress ساخته یا متصل نشده است.</p></div>';
		} elseif ( isset( $_GET['mtal_customer_created'] ) && '0' === (string) wp_unslash( $_GET['mtal_customer_created'] ) ) {
			echo '<div class="notice notice-error inline"><p>ایجاد پرونده انجام نشد. کد خطا: <code>' . esc_html( isset( $_GET['mtal_customer_error'] ) ? sanitize_key( wp_unslash( $_GET['mtal_customer_error'] ) ) : 'unknown' ) . '</code>. اطلاعات فرم برای جلوگیری از افشای داده در URL بازگردانده نشده است.</p></div>';
		}

		echo '<h3>ایجاد پرونده مشتری</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_customer_identity_create">';
		echo '<input type="hidden" name="identity_operation_id" value="' . esc_attr( MTAL_Customer_Identity_Operations::new_operation_id() ) . '">';
		wp_nonce_field( 'mtal_customer_identity_create', 'mtal_customer_identity_nonce' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="mtal-customer-first-name">نام</label></th><td><input class="regular-text" id="mtal-customer-first-name" name="first_name" type="text" maxlength="100"></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-customer-last-name">نام خانوادگی</label></th><td><input class="regular-text" id="mtal-customer-last-name" name="last_name" type="text" maxlength="100"></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-customer-phone">شماره موبایل</label></th><td><input class="regular-text" id="mtal-customer-phone" name="phone" type="tel" inputmode="tel" autocomplete="off"><p class="description">اختیاری؛ در صورت ورود، قالب شماره ایران بررسی و شماره تکراری رد می‌شود. ثبت دستی به‌معنی تأیید OTP نیست.</p></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-customer-email">ایمیل</label></th><td><input class="regular-text" id="mtal-customer-email" name="email" type="email" maxlength="191"></td></tr>';
		echo '</tbody></table>';
		submit_button( 'ایجاد پرونده مرکزی مشتری' );
		echo '</form>';

		if ( ! $exists ) {
			echo '<div class="notice notice-error inline"><p>جدول پرونده‌های مشتری در دسترس نیست؛ فهرست متوقف شد.</p></div>';
			return;
		}

		$search = isset( $_GET['customer_search'] ) && is_string( $_GET['customer_search'] ) ? sanitize_text_field( wp_unslash( $_GET['customer_search'] ) ) : '';
		$page = isset( $_GET['customer_page'] ) ? max( 1, absint( $_GET['customer_page'] ) ) : 1;
		$per_page = 25;
		$where = '1=1';
		$args = array();
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= ' AND (CAST(id AS CHAR) LIKE %s OR first_name LIKE %s OR last_name LIKE %s OR phone LIKE %s OR email LIKE %s)';
			$args = array( $like, $like, $like, $like, $like );
		}
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total = $args ? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : (int) $wpdb->get_var( $count_sql );
		$offset = ( $page - 1 ) * $per_page;
		$list_sql = "SELECT id, phone, wp_user_id, first_name, last_name, email, created_via, created_at FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d";
		$list_args = $args;
		$list_args[] = $per_page;
		$list_args[] = $offset;
		$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_args ) );
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		if ( $page > $pages ) {
			$page = $pages;
			$offset = ( $page - 1 ) * $per_page;
			$list_args = $args;
			$list_args[] = $per_page;
			$list_args[] = $offset;
			$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_args ) );
		}

		echo '<hr><h3>پرونده‌های ثبت‌شده</h3>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '"><input type="hidden" name="tab" value="customers"><label for="mtal-customer-search">جست‌وجو در شناسه، نام، شماره یا ایمیل </label> <input id="mtal-customer-search" name="customer_search" type="search" value="' . esc_attr( $search ) . '"> ';
		submit_button( 'جست‌وجو', 'secondary', 'submit', false );
		$clear_url = add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'customers' ), admin_url( 'admin.php' ) );
		echo ' <a class="button" href="' . esc_url( $clear_url ) . '">پاک‌کردن</a></form>';
		echo '<p>تعداد پرونده‌های منطبق: <strong>' . esc_html( number_format_i18n( $total ) ) . '</strong></p>';
		echo '<table class="widefat striped"><thead><tr><th>شناسه</th><th>نام مشتری</th><th>شماره MTAL</th><th>ایمیل</th><th>شناسه حساب WordPress</th><th>منبع ایجاد</th><th>زمان ایجاد (UTC)</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="7">پرونده‌ای برای نمایش پیدا نشد.</td></tr>';
		} else {
			foreach ( $rows as $row ) {
				$name = trim( $row->first_name . ' ' . $row->last_name );
				echo '<tr><td>' . esc_html( absint( $row->id ) ) . '</td><td>' . esc_html( $name ? $name : '—' ) . '</td><td>' . esc_html( $row->phone ? $row->phone : '—' ) . '</td><td>' . esc_html( $row->email ? $row->email : '—' ) . '</td><td>' . esc_html( $row->wp_user_id ? absint( $row->wp_user_id ) : '—' ) . '</td><td><code>' . esc_html( $row->created_via ) . '</code></td><td>' . esc_html( $row->created_at ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';

		if ( $pages > 1 ) {
			$base = add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'customers', 'customer_search' => $search, 'customer_page' => '%#%' ), admin_url( 'admin.php' ) );
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array( 'base' => $base, 'format' => '', 'current' => $page, 'total' => $pages, 'prev_text' => '« قبلی', 'next_text' => 'بعدی »' ) ) ) . '</div></div>';
		}
	}

	private static function render_accounts() {
		global $wpdb;
		$table = MTAL_Customer_Registry::accounts_table_name();
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
		echo '<h2>حساب‌های متصل</h2>';
		echo '<p>این فهرست فقط‌خواندنی است. اتصال، قطع اتصال یا جایگزینی حساب تا تکمیل آزمون‌های Account Mapping از این صفحه قابل اجرا نیست.</p>';
		if ( ! $exists ) {
			echo '<div class="notice notice-error inline"><p>جدول نگاشت حساب‌ها در دسترس نیست.</p></div>';
			return;
		}
		$rows = $wpdb->get_results( "SELECT customer_id, wp_user_id, status, active_customer_id, active_wp_user_id, linked_at, unlinked_at, reason FROM {$table} ORDER BY id DESC LIMIT 100" );
		echo '<table class="widefat striped"><thead><tr><th>شناسه پرونده</th><th>شناسه حساب WordPress</th><th>نام نمایشی حساب</th><th>وضعیت نگاشت</th><th>نگاشت فعال مشتری</th><th>نگاشت فعال حساب</th><th>اتصال</th><th>قطع اتصال</th><th>علت</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="9">هنوز نگاشت حسابی ثبت نشده است.</td></tr>';
		} else {
			foreach ( $rows as $row ) {
				$user = get_userdata( absint( $row->wp_user_id ) );
				$status = 'active' === $row->status ? 'فعال' : $row->status;
				echo '<tr><td>' . esc_html( absint( $row->customer_id ) ) . '</td><td>' . esc_html( absint( $row->wp_user_id ) ) . '</td><td>' . esc_html( $user ? $user->display_name : 'حساب حذف‌شده' ) . '</td><td>' . esc_html( $status ) . '</td><td>' . esc_html( $row->active_customer_id ? absint( $row->active_customer_id ) : '—' ) . '</td><td>' . esc_html( $row->active_wp_user_id ? absint( $row->active_wp_user_id ) : '—' ) . '</td><td>' . esc_html( $row->linked_at ) . '</td><td>' . esc_html( $row->unlinked_at ? $row->unlinked_at : '—' ) . '</td><td>' . esc_html( $row->reason ? $row->reason : '—' ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';
		echo '<p>برای جلوگیری از بارگذاری بیش از حد، حداکثر ۱۰۰ نگاشت اخیر نمایش داده می‌شود.</p>';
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
