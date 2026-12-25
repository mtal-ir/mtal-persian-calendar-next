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
		add_action( 'admin_post_mtal_customer_identity_link', array( __CLASS__, 'handle_link_account' ) );
		add_action( 'admin_post_mtal_customer_identity_bootstrap', array( __CLASS__, 'handle_bootstrap_existing_account' ) );
		add_action( 'admin_post_mtal_legacy_mapping_reconcile', array( __CLASS__, 'handle_legacy_mapping_reconcile' ) );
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


	/**
	 * Perform an explicitly confirmed first-time account-to-customer mapping.
	 * This never changes the account role, phone, OTP state or booking records.
	 */
	public static function handle_link_account() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل مجاز به اتصال حساب مشتری است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_customer_identity_link', 'mtal_customer_identity_link_nonce' );

		$customer_id = isset( $_POST['customer_id'] ) ? absint( $_POST['customer_id'] ) : 0;
		$wp_user_id = isset( $_POST['wp_user_id'] ) ? absint( $_POST['wp_user_id'] ) : 0;
		$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$operation_id = isset( $_POST['identity_operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['identity_operation_id'] ) ) : '';
		$confirmed = isset( $_POST['identity_link_confirmed'] ) && '1' === (string) wp_unslash( $_POST['identity_link_confirmed'] );
		$error = '';

		$user = $wp_user_id ? get_userdata( $wp_user_id ) : false;
		$customer = $customer_id ? MTAL_Customer_Registry::get_customer( $customer_id ) : false;
		$canonical_phone = $customer && ! empty( $customer->phone )
			? MTAL_Customer_Registry::normalize_phone( $customer->phone )
			: new WP_Error( 'mtal_customer_link_phone_missing', 'پرونده مشتری شماره canonical ندارد.' );
		if ( ! $customer || ! $user || is_wp_error( $canonical_phone ) || $wp_user_id === get_current_user_id() || strlen( $reason ) < 10 || ! $confirmed ) {
			$error = 'mtal_customer_link_input_invalid';
		} elseif ( ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( $user->roles ) ) {
			$error = 'mtal_customer_link_role_rejected';
		} else {
			global $wpdb;
			$accounts_table = MTAL_Customer_Registry::accounts_table_name();
			$customer_history_raw = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$accounts_table} WHERE customer_id = %d", $customer_id ) );
			$customer_history_error = ! empty( $wpdb->last_error ) || null === $customer_history_raw;
			$account_history_raw = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$accounts_table} WHERE wp_user_id = %d", $wp_user_id ) );
			$account_history_error = ! empty( $wpdb->last_error ) || null === $account_history_raw;
			$customer_history = (int) $customer_history_raw;
			$account_history = (int) $account_history_raw;
			if ( $customer_history_error || $account_history_error || ! MTAL_Customer_Account_Mapping_Policy::can_create_initial_mapping( $customer->wp_user_id, $customer_history, $account_history ) ) {
				$error = 'mtal_customer_link_pair_not_unmapped';
			}
		}

		$result = $error
			? new WP_Error( $error, 'این حساب یا پرونده قبلاً سابقه اتصال دارد یا شرایط اتصال اولیه را ندارد.' )
			: MTAL_Customer_Registry::link_account( $customer_id, $wp_user_id, get_current_user_id(), $reason, $operation_id );

		$args = array(
			'page' => self::PAGE_SLUG,
			'tab' => 'accounts',
			'mtal_mapping_result' => is_wp_error( $result ) ? '0' : '1',
		);
		if ( is_wp_error( $result ) ) {
			$args['mtal_mapping_error'] = $result->get_error_code();
		} else {
			$args['customer_id'] = $customer_id;
			$args['wp_user_id'] = $wp_user_id;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}


	/**
	 * Create a fresh MTAL customer identity for an existing, never-mapped
	 * WordPress customer account, then link that identity to the same account.
	 * The supplied mobile is canonical but remains unverified until OTP login.
	 */
	public static function handle_bootstrap_existing_account() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل مجاز به ایجاد هویت برای حساب موجود است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_customer_identity_bootstrap', 'mtal_customer_identity_bootstrap_nonce' );

		global $wpdb;
		$wp_user_id = isset( $_POST['wp_user_id'] ) ? absint( $_POST['wp_user_id'] ) : 0;
		$raw_phone = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$confirmed = isset( $_POST['identity_bootstrap_confirmed'] ) && '1' === (string) wp_unslash( $_POST['identity_bootstrap_confirmed'] );
		$user = $wp_user_id ? get_userdata( $wp_user_id ) : false;
		$phone = MTAL_Customer_Registry::normalize_phone( $raw_phone );
		$error = '';

		if ( ! $user || is_wp_error( $phone ) || strlen( $reason ) < 10 || ! $confirmed ) {
			$error = 'mtal_identity_bootstrap_input_invalid';
		} else {
			$accounts_table = MTAL_Customer_Registry::accounts_table_name();
			$history_raw = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$accounts_table} WHERE wp_user_id = %d", $wp_user_id ) );
			if ( null === $history_raw || ! empty( $wpdb->last_error ) ) {
				$error = 'mtal_identity_bootstrap_history_lookup_failed';
			} elseif ( (int) $history_raw > 0 ) {
				$error = 'mtal_identity_bootstrap_account_has_history';
			} else {
				$customers_table = MTAL_Customer_Registry::table_name();
				$mirror_raw = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$customers_table} WHERE wp_user_id = %d", $wp_user_id ) );
				if ( null === $mirror_raw || ! empty( $wpdb->last_error ) ) {
					$error = 'mtal_identity_bootstrap_customer_lookup_failed';
				} elseif ( ! MTAL_Customer_Account_Mapping_Policy::can_bootstrap_legacy_account(
					$wp_user_id,
					$user->roles,
					(int) $history_raw > 0,
					(int) $mirror_raw > 0,
					$wp_user_id === get_current_user_id(),
					user_can( $user, 'manage_options' )
				) ) {
					$error = 'mtal_identity_bootstrap_account_not_eligible';
				}
				$existing = '' === $error ? MTAL_Customer_Registry::get_by_phone( $phone ) : false;
				if ( is_wp_error( $existing ) ) {
					$error = $existing->get_error_code();
				} elseif ( $existing ) {
					$error = 'mtal_identity_bootstrap_phone_exists';
				}
			}
		}

		$customer = false;
		if ( '' === $error ) {
			$first_name = (string) get_user_meta( $wp_user_id, 'first_name', true );
			$last_name = (string) get_user_meta( $wp_user_id, 'last_name', true );
			if ( '' === trim( $first_name . $last_name ) ) {
				$first_name = (string) $user->display_name;
			}
			$customer = MTAL_Customer_Registry::create_customer(
				array(
					'first_name' => $first_name,
					'last_name'  => $last_name,
					'phone'      => $phone,
					'email'      => $user->user_email,
				),
				get_current_user_id(),
				MTAL_Customer_Identity_Operations::new_operation_id()
			);
			if ( is_wp_error( $customer ) ) {
				$error = $customer->get_error_code();
			}
		}

		$link_result = false;
		if ( '' === $error && $customer ) {
			$link_result = MTAL_Customer_Registry::link_account(
				absint( $customer->id ),
				$wp_user_id,
				get_current_user_id(),
				$reason,
				MTAL_Customer_Identity_Operations::new_operation_id()
			);
			if ( is_wp_error( $link_result ) ) {
				$error = $link_result->get_error_code();
			}
		}

		$args = array(
			'page' => self::PAGE_SLUG,
			'tab' => 'accounts',
			'mtal_bootstrap_result' => '' === $error ? '1' : '0',
		);
		if ( '' !== $error ) {
			$args['mtal_bootstrap_error'] = $error;
			if ( $customer && ! is_wp_error( $customer ) ) {
				$args['mtal_bootstrap_customer_id'] = absint( $customer->id );
			}
		} else {
			$args['customer_id'] = absint( $customer->id );
			$args['wp_user_id'] = $wp_user_id;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}


	/**
	 * Execute one explicitly approved legacy pair reconciliation.
	 */
	public static function handle_legacy_mapping_reconcile() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل مجاز به تطبیق اتصال‌های قدیمی است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_legacy_mapping_reconcile', 'mtal_legacy_mapping_nonce' );
		$customer_id = isset( $_POST['customer_id'] ) ? absint( wp_unslash( $_POST['customer_id'] ) ) : 0;
		$wp_user_id = isset( $_POST['wp_user_id'] ) ? absint( wp_unslash( $_POST['wp_user_id'] ) ) : 0;
		$fingerprint = isset( $_POST['preflight_fingerprint'] ) ? sanitize_text_field( wp_unslash( $_POST['preflight_fingerprint'] ) ) : '';
		$operation_id = isset( $_POST['operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['operation_id'] ) ) : '';
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$confirmed = isset( $_POST['legacy_mapping_confirmed'] ) && '1' === (string) wp_unslash( $_POST['legacy_mapping_confirmed'] );

		$result = $confirmed
			? MTAL_Legacy_Mapping_Reconciliation::reconcile( $customer_id, $wp_user_id, $fingerprint, $reason, $operation_id, get_current_user_id() )
			: new WP_Error( 'mtal_lmr_confirmation_required', 'تأیید صریح مدیرکل دریافت نشد؛ هیچ تغییری انجام نشد.' );

		$args = array(
			'page' => self::PAGE_SLUG,
			'tab' => 'accounts',
			'mtal_lmr_result' => is_wp_error( $result ) ? '0' : '1',
		);
		if ( is_wp_error( $result ) ) {
			$args['mtal_lmr_error'] = $result->get_error_code();
		} else {
			$args['mtal_lmr_status'] = isset( $result['status'] ) ? sanitize_key( $result['status'] ) : 'completed';
			$args['customer_id'] = $customer_id;
			$args['wp_user_id'] = $wp_user_id;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Display a fresh, read-only preflight and an independent form per READY pair.
	 */
	private static function render_legacy_reconciliation() {
		$rows = MTAL_Legacy_Mapping_Reconciliation::preflight_all();
		echo '<hr><h3>تطبیق اتصال‌های قدیمی (Legacy Mapping Reconciliation)</h3>';
		echo '<p>این پیش‌بررسی فقط‌خواندنی است. هیچ شماره‌ای نمایش داده نمی‌شود و این عملیات مالکیت موبایل یا OTP را اثبات نمی‌کند. هر زوج فقط با فرم و تأیید مستقل اجرا می‌شود.</p>';

		if ( isset( $_GET['mtal_lmr_result'] ) && '1' === (string) wp_unslash( $_GET['mtal_lmr_result'] ) ) {
			$status = isset( $_GET['mtal_lmr_status'] ) ? sanitize_key( wp_unslash( $_GET['mtal_lmr_status'] ) ) : '';
			$message = 'RECONCILED' === $status ? 'نگاشت رسمی برای این زوج ثبت و پس از Commit بررسی شد.' : 'این زوج از قبل دارای نگاشت رسمی منطبق است؛ هیچ ردیف جدیدی ساخته نشد.';
			echo '<div class="notice notice-success inline"><p>' . esc_html( $message ) . '</p></div>';
		} elseif ( isset( $_GET['mtal_lmr_result'] ) && '0' === (string) wp_unslash( $_GET['mtal_lmr_result'] ) ) {
			echo '<div class="notice notice-error inline"><p>تطبیق انجام نشد یا نیازمند بررسی است. کد: <code>' . esc_html( isset( $_GET['mtal_lmr_error'] ) ? sanitize_key( wp_unslash( $_GET['mtal_lmr_error'] ) ) : 'unknown' ) . '</code>. پیش از تلاش مجدد وضعیت را دوباره بررسی کنید.</p></div>';
		}

		if ( is_wp_error( $rows ) ) {
			echo '<div class="notice notice-error inline"><p>پیش‌بررسی متوقف شد: ' . esc_html( $rows->get_error_code() ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>پرونده</th><th>حساب WordPress</th><th>نقش</th><th>وضعیت</th><th>علت</th><th>وضعیت phone_verified_at</th><th>عملیات</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="7">Legacy pointer فعالی برای بررسی پیدا نشد.</td></tr>';
		}
		$labels = array(
			'READY' => 'آماده پس از تأیید',
			'ALREADY_RECONCILED' => 'از قبل تطبیق شده',
			'MANUAL_REVIEW' => 'بررسی دستی',
			'CONFLICT' => 'تعارض',
			'ACCOUNT_MISSING' => 'حساب موجود نیست',
			'CUSTOMER_MISSING' => 'پرونده موجود نیست',
			'ROLE_REJECTED' => 'نقش غیرمجاز',
			'DATA_CHANGED' => 'داده تغییر کرده',
		);
		foreach ( $rows as $row ) {
			$status = isset( $row['status'] ) ? $row['status'] : 'MANUAL_REVIEW';
			echo '<tr>';
			echo '<td>#' . esc_html( absint( $row['customer_id'] ) ) . '</td>';
			echo '<td>#' . esc_html( absint( $row['wp_user_id'] ) ) . '</td>';
			echo '<td>' . esc_html( $row['role'] ) . '</td>';
			echo '<td><strong>' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</strong></td>';
			echo '<td><code>' . esc_html( sanitize_key( $row['reason'] ) ) . '</code></td>';
			echo '<td>' . esc_html( ! empty( $row['phone_verified'] ) ? 'ثبت شده' : 'خالی' ) . '؛ اثبات OTP نیست و بدون تغییر</td>';
			echo '<td>';
			if ( 'READY' === $status && ! empty( $row['fingerprint'] ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="mtal_legacy_mapping_reconcile">';
				echo '<input type="hidden" name="customer_id" value="' . esc_attr( absint( $row['customer_id'] ) ) . '">';
				echo '<input type="hidden" name="wp_user_id" value="' . esc_attr( absint( $row['wp_user_id'] ) ) . '">';
				echo '<input type="hidden" name="preflight_fingerprint" value="' . esc_attr( $row['fingerprint'] ) . '">';
				echo '<input type="hidden" name="operation_id" value="' . esc_attr( MTAL_Customer_Identity_Operations::new_operation_id() ) . '">';
				wp_nonce_field( 'mtal_legacy_mapping_reconcile', 'mtal_legacy_mapping_nonce' );
				echo '<textarea name="reason" rows="2" maxlength="191" required minlength="10" class="large-text" placeholder="دلیل مستند تطبیق این زوج؛ بدون شماره یا اطلاعات حساس"></textarea>';
				echo '<p><label><input type="checkbox" name="legacy_mapping_confirmed" value="1" required> تأیید می‌کنم فقط نگاشت رسمی همین زوج ثبت شود؛ Legacy pointer و OTP بدون تغییر می‌مانند.</label></p>';
				submit_button( 'تطبیق همین زوج', 'primary', 'submit', false );
				echo '</form>';
			} else {
				echo 'بدون اقدام؛ پیش‌بررسی تازه لازم است.';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p>اجرای این فرم‌ها مستقل است. وضعیت READY مجوز دائمی نیست؛ پیش از ثبت، تمام کنترل‌ها زیر Lock و داخل Transaction دوباره انجام می‌شوند.</p>';
	}

	private static function render_accounts() {
		global $wpdb;
		$table = MTAL_Customer_Registry::accounts_table_name();
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
		echo '<h2>حساب‌های متصل</h2>';
		echo '<p>فهرست نگاشت‌ها فقط‌خواندنی است؛ اتصال اولیه جدید از فرم پایین و فقط با تأیید مدیرکل انجام می‌شود. قطع اتصال و جایگزینی حساب در این نسخه فعال نیست.</p>';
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

		if ( isset( $_GET['mtal_mapping_result'] ) && '1' === (string) wp_unslash( $_GET['mtal_mapping_result'] ) ) {
			echo '<div class="notice notice-success inline"><p>اتصال اولیه حساب و پرونده ثبت شد. این عملیات شماره موبایل را OTP-verified نمی‌کند و نقش، شماره یا سوابق رزرو را تغییر نمی‌دهد.</p></div>';
		} elseif ( isset( $_GET['mtal_mapping_result'] ) && '0' === (string) wp_unslash( $_GET['mtal_mapping_result'] ) ) {
			echo '<div class="notice notice-error inline"><p>اتصال انجام نشد. کد خطا: <code>' . esc_html( isset( $_GET['mtal_mapping_error'] ) ? sanitize_key( wp_unslash( $_GET['mtal_mapping_error'] ) ) : 'unknown' ) . '</code>. هیچ انتقال یا جایگزینی انجام نشده است.</p></div>';
		}

		self::render_initial_link_form();
		self::render_bootstrap_existing_account_form();
		self::render_legacy_reconciliation();
	}

	/**
	 * Offer only customer identities and WordPress customer accounts with no mapping history.
	 */
	private static function render_initial_link_form() {
		global $wpdb;
		$customers_table = MTAL_Customer_Registry::table_name();
		$accounts_table = MTAL_Customer_Registry::accounts_table_name();

		$customer_rows = $wpdb->get_results(
			"SELECT c.id, c.first_name, c.last_name
			FROM {$customers_table} c
			WHERE c.wp_user_id IS NULL AND c.phone IS NOT NULL AND c.phone <> ''
			AND NOT EXISTS (SELECT 1 FROM {$accounts_table} a WHERE a.customer_id = c.id)
			ORDER BY c.id DESC LIMIT 200"
		);
		if ( ! is_array( $customer_rows ) || ! empty( $wpdb->last_error ) ) {
			echo '<div class="notice notice-error inline"><p>فهرست پرونده‌های بدون سابقه اتصال قابل بررسی نیست؛ فرم اتصال متوقف شد.</p></div>';
			return;
		}

		$history_ids = $wpdb->get_col( "SELECT wp_user_id FROM {$accounts_table}" );
		if ( ! is_array( $history_ids ) || ! empty( $wpdb->last_error ) ) {
			echo '<div class="notice notice-error inline"><p>فهرست سوابق حساب‌ها قابل بررسی نیست؛ فرم اتصال متوقف شد.</p></div>';
			return;
		}
		$history_map = array_fill_keys( array_map( 'absint', $history_ids ), true );
		$users = get_users(
			array(
				'role__in' => array( 'customer', 'subscriber' ),
				'number' => 500,
				'orderby' => 'ID',
				'order' => 'ASC',
				'fields' => 'all',
			)
		);
		$eligible_users = array();
		foreach ( $users as $user ) {
			if ( ! $user instanceof WP_User || absint( $user->ID ) === get_current_user_id()
				|| ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( $user->roles )
				|| isset( $history_map[ absint( $user->ID ) ] ) || user_can( $user, 'manage_options' ) ) {
				continue;
			}
			$eligible_users[] = $user;
		}

		echo '<hr><h3>اتصال اولیه حساب به پرونده</h3>';
		echo '<p>فقط حساب‌ها و پرونده‌هایی نمایش داده می‌شوند که هیچ سابقه نگاشتی ندارند. این اقدام دستی و فقط با تأیید مدیرکل است؛ تطبیق نام یا شماره به‌تنهایی کافی نیست. شماره Nias خوانده یا تغییر داده نمی‌شود.</p>';
		if ( empty( $customer_rows ) || empty( $eligible_users ) ) {
			echo '<div class="notice notice-info inline"><p>در حال حاضر جفت حساب و پرونده واجد شرایط برای اتصال اولیه پیدا نشد.</p></div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_customer_identity_link">';
		echo '<input type="hidden" name="identity_operation_id" value="' . esc_attr( MTAL_Customer_Identity_Operations::new_operation_id() ) . '">';
		wp_nonce_field( 'mtal_customer_identity_link', 'mtal_customer_identity_link_nonce' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="mtal-link-customer">پرونده MTAL</label></th><td><select class="regular-text" required id="mtal-link-customer" name="customer_id"><option value="">انتخاب پرونده</option>';
		foreach ( $customer_rows as $row ) {
			$name = trim( (string) $row->first_name . ' ' . (string) $row->last_name );
			echo '<option value="' . esc_attr( absint( $row->id ) ) . '">' . esc_html( '#' . absint( $row->id ) . ' — ' . ( $name ? $name : 'بدون نام' ) ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-link-user">حساب WordPress</label></th><td><select class="regular-text" required id="mtal-link-user" name="wp_user_id"><option value="">انتخاب حساب</option>';
		foreach ( $eligible_users as $user ) {
			$label = '#' . absint( $user->ID ) . ' — ' . $user->display_name . ( $user->user_email ? ' (' . $user->user_email . ')' : '' );
			echo '<option value="' . esc_attr( absint( $user->ID ) ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">فقط نقش‌های customer و subscriber؛ حساب‌های مدیر، مدیر اقامتگاه، مدیر فروشگاه و حساب‌های دارای سابقه اتصال حذف شده‌اند.</p></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-link-reason">دلیل و مبنای بررسی</label></th><td><textarea class="large-text" rows="3" maxlength="191" required minlength="10" id="mtal-link-reason" name="reason"></textarea><p class="description">شرح کوتاه و بدون درج شماره موبایل، ایمیل یا اطلاعات حساس.</p></td></tr>';
		echo '</tbody></table>';
		echo '<p><label><input type="checkbox" name="identity_link_confirmed" value="1" required> ارتباط واقعی این حساب با این پرونده را مستقل از صرفاً تطبیق نام یا شماره بررسی کرده‌ام و مسئولیت تأیید دستی آن را می‌پذیرم. می‌دانم این اقدام مالکیت شماره را با OTP تأیید نمی‌کند.</label></p>';
		submit_button( 'ثبت اتصال اولیه حساب و پرونده' );
		echo '</form>';
	}


	/**
	 * Bootstrap a legacy WordPress customer account that has no MTAL identity yet.
	 */
	private static function render_bootstrap_existing_account_form() {
		global $wpdb;
		$accounts_table = MTAL_Customer_Registry::accounts_table_name();
		$history_ids = $wpdb->get_col( "SELECT wp_user_id FROM {$accounts_table}" );
		if ( ! is_array( $history_ids ) || ! empty( $wpdb->last_error ) ) {
			echo '<div class="notice notice-error inline"><p>بررسی سوابق حساب‌ها ناموفق بود؛ ایجاد هویت برای حساب موجود متوقف شد.</p></div>';
			return;
		}
		$history_map = array_fill_keys( array_map( 'absint', $history_ids ), true );
		$users = get_users( array( 'role__in' => array( 'customer', 'subscriber' ), 'number' => 500, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'all' ) );
		$eligible = array();
		foreach ( $users as $user ) {
			if ( ! $user instanceof WP_User || absint( $user->ID ) === get_current_user_id()
				|| ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( $user->roles )
				|| isset( $history_map[ absint( $user->ID ) ] ) || user_can( $user, 'manage_options' ) ) {
				continue;
			}
			$eligible[] = $user;
		}

		echo '<hr><h3>ایجاد هویت MTAL برای حساب قدیمی WordPress</h3>';
		echo '<p>برای حسابی که هنوز هیچ پرونده یا سابقه اتصال MTAL ندارد، یک پرونده جدید با مشخصات نام و ایمیل حساب وردپرس ساخته و به همان حساب متصل می‌شود. شماره واردشده فقط شماره canonical MTAL است و تا ورود موفق OTP تأییدشده محسوب نمی‌شود. اطلاعات Nias خوانده یا تغییر داده نمی‌شود.</p>';
		if ( isset( $_GET['mtal_bootstrap_result'] ) && '1' === (string) wp_unslash( $_GET['mtal_bootstrap_result'] ) ) {
			echo '<div class="notice notice-success inline"><p>پرونده MTAL ایجاد و به حساب WordPress متصل شد. اکنون می‌توان ورود OTP را آزمایش کرد.</p></div>';
		} elseif ( isset( $_GET['mtal_bootstrap_result'] ) && '0' === (string) wp_unslash( $_GET['mtal_bootstrap_result'] ) ) {
			$partial_id = isset( $_GET['mtal_bootstrap_customer_id'] ) ? absint( $_GET['mtal_bootstrap_customer_id'] ) : 0;
			echo '<div class="notice notice-error inline"><p>عملیات کامل نشد. کد خطا: <code>' . esc_html( isset( $_GET['mtal_bootstrap_error'] ) ? sanitize_key( wp_unslash( $_GET['mtal_bootstrap_error'] ) ) : 'unknown' ) . '</code>.';
			if ( $partial_id ) {
				echo ' پرونده #' . esc_html( $partial_id ) . ' ایجاد شده اما اتصال کامل نشده است؛ آن را حذف نکنید. می‌توان پس از بررسی از فرم اتصال اولیه بالا استفاده کرد.';
			}
			echo '</p></div>';
		}
		if ( empty( $eligible ) ) {
			echo '<div class="notice notice-info inline"><p>حساب مشتری واجد شرایط و بدون سابقه اتصال پیدا نشد.</p></div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_customer_identity_bootstrap">';
		wp_nonce_field( 'mtal_customer_identity_bootstrap', 'mtal_customer_identity_bootstrap_nonce' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="mtal-bootstrap-user">حساب WordPress</label></th><td><select class="regular-text" required id="mtal-bootstrap-user" name="wp_user_id"><option value="">انتخاب حساب قدیمی</option>';
		foreach ( $eligible as $user ) {
			$label = '#' . absint( $user->ID ) . ' — ' . $user->display_name . ( $user->user_email ? ' (' . $user->user_email . ')' : '' );
			echo '<option value="' . esc_attr( absint( $user->ID ) ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-bootstrap-phone">شماره موبایل MTAL</label></th><td><input class="regular-text" required id="mtal-bootstrap-phone" name="phone" type="tel" inputmode="tel" autocomplete="off"><p class="description">شماره متعلق به صاحب حساب را وارد کنید. شماره در MTAL ثبت می‌شود اما این فرم مالکیت آن را تأیید نمی‌کند؛ تأیید فقط با OTP انجام خواهد شد.</p></td></tr>';
		echo '<tr><th scope="row"><label for="mtal-bootstrap-reason">دلیل ایجاد و اتصال</label></th><td><textarea class="large-text" rows="3" maxlength="191" required minlength="10" id="mtal-bootstrap-reason" name="reason">ایجاد هویت MTAL برای حساب قدیمی آزمایشی فاقد پرونده</textarea></td></tr>';
		echo '</tbody></table>';
		echo '<p><label><input type="checkbox" name="identity_bootstrap_confirmed" value="1" required> تأیید می‌کنم این حساب متعلق به همین مشتری آزمایشی است، شماره را با اطلاع او وارد کرده‌ام و می‌دانم این عملیات OTP انجام نمی‌دهد.</label></p>';
		submit_button( 'ایجاد پرونده و اتصال به همین حساب' );
		echo '</form>';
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
