<?php
/**
 * Responsive suite list inside the WooCommerce My Account area.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_My_Account_Suites {

	const ENDPOINT = 'mtal-suites';
	const REWRITE_VERSION = '2';
	private static $admin_context = false;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_endpoint' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite_rules' ), 99 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_account_menu_item' ), 20 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render_endpoint' ) );
		add_action( 'template_redirect', array( __CLASS__, 'protect_endpoint' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_mtal_save_long_stay_discounts', array( __CLASS__, 'handle_save_long_stay_discounts' ) );
		add_action( 'admin_post_mtal_save_periodic_discount_campaign', array( __CLASS__, 'handle_save_periodic_discount_campaign' ) );
		add_action( 'wp_enqueue_scripts', array( 'MTAL_Suite_Admin', 'enqueue_account_calendar_assets' ), 20 );
	}

	private static function can_manage() {
		return class_exists( 'MTAL_My_Account_Bookings' ) && MTAL_My_Account_Bookings::can_manage_bookings();
	}

	public static function activate() {
		self::register_endpoint();
		if ( class_exists( 'MTAL_My_Account_Bookings' ) ) {
			MTAL_My_Account_Bookings::register_endpoint();
		}
		flush_rewrite_rules();
		update_option( 'mtal_my_account_suites_rewrite_version', self::REWRITE_VERSION, false );
	}

	public static function register_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function maybe_flush_rewrite_rules() {
		if ( self::REWRITE_VERSION === get_option( 'mtal_my_account_suites_rewrite_version' ) ) {
			return;
		}
		self::register_endpoint();
		flush_rewrite_rules( false );
		update_option( 'mtal_my_account_suites_rewrite_version', self::REWRITE_VERSION, false );
	}

	public static function add_account_menu_item( $items ) {
		if ( ! self::can_manage() ) {
			return $items;
		}

		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );
		$items[ self::ENDPOINT ] = 'مدیریت سوئیت‌ها';
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	public static function protect_endpoint() {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ENDPOINT ) && ! self::can_manage() ) {
			wp_die(
				esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ),
				esc_html__( 'دسترسی غیرمجاز', 'mtal-persian-calendar' ),
				array( 'response' => 403 )
			);
		}
	}

	public static function enqueue_assets() {
		global $wp;
		$is_endpoint = function_exists( 'is_account_page' )
			&& is_account_page()
			&& isset( $wp->query_vars )
			&& is_array( $wp->query_vars )
			&& array_key_exists( self::ENDPOINT, $wp->query_vars );

		if ( ! $is_endpoint || ! self::can_manage() ) {
			return;
		}

		$path = MTAL_PC_PATH . 'assets/css/mtal-my-account-suites.css';
		$version = file_exists( $path ) ? (string) filemtime( $path ) : MTAL_PC_VERSION;
		wp_enqueue_style( 'mtal-my-account-suites', MTAL_PC_URL . 'assets/css/mtal-my-account-suites.css', array(), $version );
		if ( isset( $_GET['mtal_suite_action'] ) && 'periodic-discounts' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) ) ) {
			$script_path = MTAL_PC_PATH . 'assets/js/mtal-periodic-date-picker.js';
			$script_version = file_exists( $script_path ) ? (string) filemtime( $script_path ) : MTAL_PC_VERSION;
			wp_enqueue_script( 'mtal-periodic-date-picker', MTAL_PC_URL . 'assets/js/mtal-periodic-date-picker.js', array( 'mtal-persian-calendar-engine' ), $script_version, true );
		}
		if ( isset( $_GET['mtal_suite_action'] ) && 'discounts' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) ) ) {
			wp_enqueue_script( 'jquery' );
			wp_add_inline_script(
				'jquery',
				<<<'JS'
(function($){
	$(function(){
		var $list = $('#mtal-long-stay-rules');
		var nextIndex = parseInt($list.attr('data-next-index'), 10) || 0;
		$('#mtal-add-long-stay-rule').on('click', function(e){
			e.preventDefault();
			var index = nextIndex++;
			var row = '<div class="mtal-long-stay-rule" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr)) auto;gap:10px;align-items:end;margin:12px 0;padding:14px;border:1px solid #ddd;border-radius:8px;">' +
				'<label>حداقل شب<input type="number" min="1" step="1" required name="rules['+index+'][min_nights]" value="" style="display:block;width:100%;"></label>' +
				'<label>حداکثر شب<input type="number" min="1" step="1" name="rules['+index+'][max_nights]" value="" placeholder="بدون محدودیت" style="display:block;width:100%;"></label>' +
				'<label>درصد تخفیف<input type="number" min="0.01" max="100" step="0.01" required name="rules['+index+'][percentage]" value="" style="display:block;width:100%;"></label>' +
				'<button type="button" class="button mtal-remove-long-stay-rule">حذف</button></div>';
			$list.append(row);
		});
		$list.on('click', '.mtal-remove-long-stay-rule', function(){
			$(this).closest('.mtal-long-stay-rule').remove();
		});
	});
})(jQuery);
JS
			);
		}
	}

	private static function get_suites( $page, $limit = 12, $hidden = false ) {
		$args = array(
			'post_type' => MTAL_Suite_Registry::POST_TYPE,
			'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => $limit, 'paged' => max( 1, absint( $page ) ),
			'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => false,
		);
		$args['meta_query'] = $hidden
			? array( array( 'key' => MTAL_Suite_Registry::META_HIDDEN, 'value' => '1' ) )
			: array( 'relation' => 'OR', array( 'key' => MTAL_Suite_Registry::META_HIDDEN, 'compare' => 'NOT EXISTS' ), array( 'key' => MTAL_Suite_Registry::META_HIDDEN, 'value' => '1', 'compare' => '!=' ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			$assigned_suite_ids = MTAL_Suite_Registry::get_assigned_suite_ids();
			$args['post__in'] = $assigned_suite_ids ? $assigned_suite_ids : array( 0 );
		}
		return new WP_Query( $args );
	}

	private static function get_suite_calendar_url( $suite_id ) {
		return add_query_arg(
			array(
				'mtal_suite_action' => 'calendar',
				'suite_id'          => absint( $suite_id ),
			),
			wc_get_account_endpoint_url( self::ENDPOINT )
		);
	}

	private static function get_suite_editor_url( $suite_id ) {
		return add_query_arg(
			array( 'mtal_suite_action' => 'edit', 'suite_id' => absint( $suite_id ) ),
			wc_get_account_endpoint_url( self::ENDPOINT )
		);
	}

	private static function get_suite_discount_url( $suite_id ) {
		$base_url = self::$admin_context ? admin_url( 'admin.php?page=' . MTAL_Suite_Admin::PAGE_SLUG ) : wc_get_account_endpoint_url( self::ENDPOINT );
		return add_query_arg( array( 'mtal_suite_action' => 'discounts', 'suite_id' => absint( $suite_id ) ), $base_url );
	}

	private static function get_suite_add_url() {
		return add_query_arg(
			'mtal_suite_action',
			'add',
			wc_get_account_endpoint_url( self::ENDPOINT )
		);
	}

	private static function get_suite_edit_url( $suite_id ) {
		return add_query_arg(
			array(
				'page'     => MTAL_Suite_Admin::PAGE_SLUG,
				'action'   => $suite_id ? 'edit' : 'add',
				'suite_id' => absint( $suite_id ),
			),
			admin_url( 'admin.php' )
		);
	}

	/** Keep the one-unlinked-suite explanation inside the WooCommerce account screen. */
	private static function render_unlinked_suite_notice( $suite_id ) {
		$display = MTAL_Suite_Registry::get_display_data( $suite_id );
		$title = $display ? $display['title'] : get_the_title( $suite_id );
		$edit_url = self::get_suite_editor_url( $suite_id );
		echo '<div class="mtal-account-suites__empty mtal-account-suites__notice" role="status"><button type="button" class="mtal-account-suites__notice-close" aria-label="بستن پیام" onclick="this.parentNode.hidden=true">× <span>بستن</span></button><strong>سوئیت مستقل آماده ویرایش است</strong>';
		echo '<p>در حال حاضر یک سوئیت مستقلِ بدون اتصال وجود دارد. برای جلوگیری از ایجاد سوئیت‌های بلااستفاده، امکان ساخت سوئیت مستقل دوم تا زمان اتصال سوئیت فعلی به نوشته منبع وجود ندارد.</p>';
		echo '<p><strong>' . esc_html( $title ) . '</strong> — شناسه MTAL: #' . absint( $suite_id ) . '</p>';
		if ( MTAL_Suite_Registry::is_hidden( $suite_id ) ) {
			echo '<p>این سوئیت در حال حاضر پنهان است؛ برای ویرایش نیازی به بازگردانی آن نیست.</p>';
		}
		echo '<a class="mtal-account-suites__add" href="' . esc_url( $edit_url ) . '">ویرایش سوئیت آماده</a></div>';
	}

	/**
	 * Render and save the per-suite long-stay discount settings.
	 */
	public static function render_long_stay_discounts( $suite_id, $account_url ) {
		$rules = MTAL_Booking_Long_Stay_Discount::get_rules( $suite_id );
		$back_url = add_query_arg( array( 'mtal_suite_action' => 'discounts', 'suite_id' => absint( $suite_id ) ), $account_url );
		$saved = isset( $_GET['mtal_discount_saved'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_discount_saved'] ) );
		$error = isset( $_GET['mtal_discount_error'] ) ? sanitize_text_field( wp_unslash( $_GET['mtal_discount_error'] ) ) : '';

		echo '<section class="mtal-account-suites__discounts" dir="rtl">';
		echo '<div class="mtal-long-stay-discounts__toolbar"><a class="mtal-long-stay-discounts__back" href="' . esc_url( $account_url ) . '">بازگشت به مدیریت سوئیت‌ها</a></div>';
		echo '<header class="mtal-account-suites__header"><div><h2>تخفیف اقامت طولانی</h2><p>' . esc_html( get_the_title( $suite_id ) ) . ' — شناسه MTAL: #' . absint( $suite_id ) . '</p></div></header>';
		if ( $saved ) {
			echo '<div class="mtal-account-suites__empty" role="status">پلکان‌های تخفیف با موفقیت ذخیره شدند.</div>';
		}
		if ( $error ) {
			echo '<div class="mtal-account-suites__empty" role="alert">' . esc_html( $error ) . '</div>';
		}
		echo '<p>تخفیف بر اساس تعداد شب اقامت و فقط روی قیمت اقامت این سوئیت محاسبه می‌شود؛ هزینه نفرات اضافه شامل این تخفیف نیست. برای بازه بدون سقف، حداکثر شب را خالی بگذارید.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-long-stay-discount-form">';
		echo '<input type="hidden" name="action" value="mtal_save_long_stay_discounts"><input type="hidden" name="suite_id" value="' . absint( $suite_id ) . '"><input type="hidden" name="return_to" value="' . esc_attr( $back_url ) . '">';
		wp_nonce_field( 'mtal_save_long_stay_discounts_' . $suite_id, 'mtal_discount_nonce' );
		echo '<div id="mtal-long-stay-rules" data-next-index="' . count( $rules ) . '">';
		foreach ( $rules as $index => $rule ) {
			echo '<div class="mtal-long-stay-rule" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr)) auto;gap:10px;align-items:end;margin:12px 0;padding:14px;border:1px solid #ddd;border-radius:8px;">';
			echo '<label>حداقل شب<input type="number" min="1" step="1" required name="rules[' . absint( $index ) . '][min_nights]" value="' . absint( $rule['min_nights'] ) . '" style="display:block;width:100%;"></label>';
			echo '<label>حداکثر شب<input type="number" min="1" step="1" name="rules[' . absint( $index ) . '][max_nights]" value="' . ( $rule['max_nights'] ? absint( $rule['max_nights'] ) : '' ) . '" placeholder="بدون محدودیت" style="display:block;width:100%;"></label>';
			echo '<label>درصد تخفیف<input type="number" min="0.01" max="100" step="0.01" required name="rules[' . absint( $index ) . '][percentage]" value="' . esc_attr( $rule['percentage'] ) . '" style="display:block;width:100%;"></label>';
			echo '<button type="button" class="button mtal-remove-long-stay-rule">حذف</button></div>';
		}
		echo '</div>';
		echo '<p><button type="button" class="button" id="mtal-add-long-stay-rule">افزودن پلکان</button></p>';
		echo '<div class="mtal-long-stay-discount-form__actions"><button type="submit" class="button button-primary">ذخیره پلکان‌های تخفیف</button>';
		echo '<a class="button" href="' . esc_url( $account_url ) . '">انصراف</a></div>';
		echo '</form></section>';
	}

	/**
	 * Render the independent periodic campaign manager for one suite.
	 */
	public static function render_periodic_discounts( $suite_id, $account_url ) {
		$campaigns = MTAL_Booking_Periodic_Discount::get_campaigns( $suite_id );
		$back_url = add_query_arg( array( 'mtal_suite_action' => 'periodic-discounts', 'suite_id' => absint( $suite_id ) ), $account_url );
		$saved = isset( $_GET['mtal_periodic_saved'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_periodic_saved'] ) );
		$error = isset( $_GET['mtal_periodic_error'] ) ? sanitize_text_field( wp_unslash( $_GET['mtal_periodic_error'] ) ) : '';

		echo '<section class="mtal-account-suites__discounts mtal-periodic-discounts" dir="rtl">';
		echo '<div class="mtal-periodic-discounts__toolbar"><a class="mtal-periodic-discounts__back" href="' . esc_url( $account_url ) . '">بازگشت به مدیریت سوئیت‌ها</a></div>';
		echo '<header class="mtal-account-suites__header"><div><h2>تخفیف‌های دوره‌ای</h2><p>' . esc_html( get_the_title( $suite_id ) ) . ' — شناسه MTAL: #' . absint( $suite_id ) . '</p></div></header>';
		if ( $saved ) {
			echo '<div class="mtal-account-suites__empty" role="status">تغییرات کمپین با موفقیت ذخیره شد.</div>';
		}
		if ( $error ) {
			echo '<div class="mtal-account-suites__empty" role="alert">' . esc_html( $error ) . '</div>';
		}
		echo '<p>مبلغ تخفیف برای هر شب اقامت در بازه تعیین‌شده است. تاریخ شروع و پایان هر دو شامل شب اقامت هستند؛ تاریخ خروج محاسبه نمی‌شود. در هم‌پوشانی کمپین‌ها فقط بیشترین مبلغ تخفیف اعمال خواهد شد.</p>';

		$render_form = static function ( $campaign = null ) use ( $suite_id, $back_url ) {
			$is_edit = is_array( $campaign );
			$id = $is_edit ? $campaign['id'] : '';
			$title = $is_edit ? $campaign['title'] : '';
			$start = $is_edit ? $campaign['start_date'] : '';
			$end = $is_edit ? $campaign['end_date'] : '';
			$amount = $is_edit ? $campaign['amount_per_night'] : '';
			$enabled = $is_edit ? ! empty( $campaign['enabled'] ) : true;
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-periodic-discount-form" style="margin:14px 0;padding:16px;border:1px solid #ddd;border-radius:10px;">';
			echo '<input type="hidden" name="action" value="mtal_save_periodic_discount_campaign"><input type="hidden" name="suite_id" value="' . absint( $suite_id ) . '"><input type="hidden" name="campaign_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="operation" value="save"><input type="hidden" name="return_to" value="' . esc_attr( $back_url ) . '">';
			wp_nonce_field( 'mtal_periodic_campaign_' . $suite_id, 'mtal_periodic_nonce' );
			echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;align-items:end;">';
			echo '<label>عنوان کمپین<input type="text" name="title" maxlength="120" required value="' . esc_attr( $title ) . '" style="display:block;width:100%;"></label>';
			echo '<label>تاریخ شروع (شمسی)<span class="mtal-periodic-date-field" data-date-role="start"><input type="text" class="mtal-periodic-date-display" readonly autocomplete="off" placeholder="انتخاب تاریخ شروع" value="' . esc_attr( self::format_periodic_date_display( $start ) ) . '"><input type="hidden" name="start_date" value="' . esc_attr( $start ) . '"><button type="button" class="mtal-periodic-date-trigger" aria-label="انتخاب تاریخ شروع" aria-expanded="false">تقویم</button></span></label>';
			echo '<label>تاریخ پایان (شمسی)<span class="mtal-periodic-date-field" data-date-role="end"><input type="text" class="mtal-periodic-date-display" readonly autocomplete="off" placeholder="انتخاب تاریخ پایان" value="' . esc_attr( self::format_periodic_date_display( $end ) ) . '"><input type="hidden" name="end_date" value="' . esc_attr( $end ) . '"><button type="button" class="mtal-periodic-date-trigger" aria-label="انتخاب تاریخ پایان" aria-expanded="false">تقویم</button></span></label>';
			echo '<label>تخفیف هر شب (تومان)<input type="number" name="amount_per_night" min="1" step="1" required value="' . esc_attr( $amount ) . '" style="display:block;width:100%;"></label>';
			echo '</div><p class="mtal-periodic-date-error" role="alert" aria-live="polite"></p><p><label><input type="checkbox" name="enabled" value="1" ' . checked( $enabled, true, false ) . '> کمپین فعال باشد</label></p>';
			echo '<button type="submit" class="button button-primary">' . ( $is_edit ? 'ذخیره تغییرات کمپین' : 'ایجاد کمپین' ) . '</button></form>';
			if ( $is_edit ) {
				foreach ( array( 'toggle' => ( $enabled ? 'غیرفعال‌کردن' : 'فعال‌کردن' ), 'delete' => 'حذف کمپین' ) as $operation => $label ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:4px 6px 12px 0;">';
					echo '<input type="hidden" name="action" value="mtal_save_periodic_discount_campaign"><input type="hidden" name="suite_id" value="' . absint( $suite_id ) . '"><input type="hidden" name="campaign_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="return_to" value="' . esc_attr( $back_url ) . '">';
					wp_nonce_field( 'mtal_periodic_campaign_' . $suite_id, 'mtal_periodic_nonce' );
					echo '<button type="submit" class="button" ' . ( 'delete' === $operation ? 'onclick="return confirm(\'از حذف این کمپین مطمئن هستید؟\')"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
				}
			}
		};
		echo '<h3>افزودن کمپین جدید</h3>';
		$render_form();
		if ( $campaigns ) {
			echo '<h3>کمپین‌های ثبت‌شده</h3>';
			foreach ( $campaigns as $campaign ) {
				$render_form( $campaign );
			}
		} else {
			echo '<p>هنوز کمپینی برای این سوئیت تعریف نشده است.</p>';
		}
		echo '</section>';
	}

	/**
	 * Render a stored Jalali campaign date with Persian digits in the form.
	 */
	private static function format_periodic_date_display( $date ) {
		$date = is_scalar( $date ) ? (string) $date : '';
		if ( ! preg_match( '/^(\d{4})\/(\d{2})\/(\d{2})$/', $date ) ) {
			return $date;
		}
		return strtr( $date, array(
			'0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
			'5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
		) );
	}

	/**
	 * Save, toggle or delete one periodic discount campaign.
	 */
	public static function handle_save_periodic_discount_campaign() {
		if ( ! self::can_manage() || ! class_exists( 'MTAL_Suite_Registry' ) || ! class_exists( 'MTAL_Booking_Periodic_Discount' ) || ! class_exists( 'MTAL_Calendar_Lock' ) ) {
			wp_die( 'شما اجازه انجام این عملیات را ندارید.', '', array( 'response' => 403 ) );
		}
		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			wp_die( 'شناسه سوئیت معتبر نیست.', '', array( 'response' => 400 ) );
		}
		if ( ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( 'شما اجازه مدیریت کمپین‌های این سوئیت را ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_periodic_campaign_' . $suite_id, 'mtal_periodic_nonce' );

		$suite_lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
		if ( is_wp_error( $suite_lock ) ) {
			self::redirect_after_periodic_save( $suite_id, 'تقویم این سوئیت هم‌اکنون در حال به‌روزرسانی است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}

		$error = '';
		$saved = false;
		try {
			// Read the latest campaigns only after taking the same lock used by
			// booking creation and calendar-rule updates (avoid lost updates).
			$campaign_id = isset( $_POST['campaign_id'] ) ? sanitize_key( wp_unslash( $_POST['campaign_id'] ) ) : '';
			$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : 'save';
			$campaigns = MTAL_Booking_Periodic_Discount::get_campaigns( $suite_id );
			$found_index = null;
			foreach ( $campaigns as $index => $campaign ) {
				if ( $campaign['id'] === $campaign_id ) {
					$found_index = $index;
					break;
				}
			}

			if ( 'delete' === $operation || 'toggle' === $operation ) {
				if ( null === $found_index ) {
					$error = 'کمپین موردنظر پیدا نشد.';
				} elseif ( 'delete' === $operation ) {
					array_splice( $campaigns, $found_index, 1 );
				} else {
					$campaigns[ $found_index ]['enabled'] = empty( $campaigns[ $found_index ]['enabled'] );
					$campaigns[ $found_index ]['updated_at'] = time();
				}
			} elseif ( 'save' === $operation ) {
				$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
				$start = isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : '';
				$end = isset( $_POST['end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) : '';
				$amount_raw = isset( $_POST['amount_per_night'] ) ? trim( (string) wp_unslash( $_POST['amount_per_night'] ) ) : '';
				$amount_raw = strtr( $amount_raw, array( '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9' ) );
				if ( '' === $title || ! preg_match( '/^\\d+$/', $amount_raw ) || (int) $amount_raw < 1 ) {
					$error = 'عنوان و مبلغ صحیح و مثبت برای کمپین وارد کنید.';
				} else {
					$created_at = null === $found_index ? time() : $campaigns[ $found_index ]['created_at'];
					$new_campaign = array(
						'id' => $campaign_id ? $campaign_id : str_replace( '-', '', wp_generate_uuid4() ),
						'title' => $title,
						'start_date' => $start,
						'end_date' => $end,
						'amount_per_night' => (int) $amount_raw,
						'enabled' => isset( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) ),
						'created_at' => $created_at,
						'updated_at' => time(),
					);
					if ( null === $found_index ) {
						$campaigns[] = $new_campaign;
					} else {
						$campaigns[ $found_index ] = $new_campaign;
					}
				}
			} else {
				$error = 'عملیات کمپین معتبر نیست.';
			}

			if ( '' === $error ) {
				$result = MTAL_Booking_Periodic_Discount::save_campaigns( $suite_id, $campaigns );
				if ( is_wp_error( $result ) ) {
					$error = $result->get_error_message();
				} else {
					$saved = true;
				}
			}
		} finally {
			MTAL_Calendar_Lock::release_suite( $suite_lock );
		}

		self::redirect_after_periodic_save( $suite_id, $error, $saved );
	}
	private static function redirect_after_periodic_save( $suite_id, $error = '', $saved = false ) {
		$url = isset( $_POST['return_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['return_to'] ) ), '' ) : '';
		if ( ! $url || false === strpos( $url, 'mtal_suite_action=periodic-discounts' ) || false === strpos( $url, 'suite_id=' . absint( $suite_id ) ) ) {
			$url = add_query_arg( array( 'mtal_suite_action' => 'periodic-discounts', 'suite_id' => absint( $suite_id ) ), wc_get_account_endpoint_url( self::ENDPOINT ) );
		}
		if ( $saved ) {
			$url = add_query_arg( 'mtal_periodic_saved', '1', $url );
		} elseif ( $error ) {
			$url = add_query_arg( 'mtal_periodic_error', $error, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Handle a complete replacement of one suite's discount schedule.
	 */
	public static function handle_save_long_stay_discounts() {
		if ( ! self::can_manage() || ! class_exists( 'MTAL_Suite_Registry' ) || ! class_exists( 'MTAL_Booking_Long_Stay_Discount' ) || ! class_exists( 'MTAL_Calendar_Lock' ) ) {
			wp_die( 'شما اجازه انجام این عملیات را ندارید.', '', array( 'response' => 403 ) );
		}
		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			wp_die( 'شناسه سوئیت معتبر نیست.', '', array( 'response' => 400 ) );
		}
		if ( ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( 'شما اجازه مدیریت تخفیف این سوئیت را ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_save_long_stay_discounts_' . $suite_id, 'mtal_discount_nonce' );

		$submitted = isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? wp_unslash( $_POST['rules'] ) : array();
		$rules = array();
		foreach ( $submitted as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$min_raw = isset( $rule['min_nights'] ) && is_scalar( $rule['min_nights'] ) ? trim( (string) $rule['min_nights'] ) : '';
			$max_raw = isset( $rule['max_nights'] ) && is_scalar( $rule['max_nights'] ) ? trim( (string) $rule['max_nights'] ) : '';
			$percentage_raw = isset( $rule['percentage'] ) && is_scalar( $rule['percentage'] ) ? trim( (string) $rule['percentage'] ) : '';
			if ( '' === $min_raw && '' === $max_raw && '' === $percentage_raw ) {
				continue;
			}
			if ( ! preg_match( '/^\\d+$/', $min_raw ) || ( '' !== $max_raw && ! preg_match( '/^\\d+$/', $max_raw ) ) || ! preg_match( '/^\\d+(?:\\.\\d{1,2})?$/', $percentage_raw ) ) {
				self::redirect_after_discount_save( $suite_id, 'اطلاعات یکی از پلکان‌ها معتبر نیست؛ تعداد شب باید عدد صحیح و درصد حداکثر دو رقم اعشار داشته باشد.' );
			}
			$rules[] = array(
				'min_nights' => (int) $min_raw,
				'max_nights' => '' === $max_raw ? 0 : (int) $max_raw,
				'percentage' => (float) $percentage_raw,
			);
		}

		$suite_lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
		if ( is_wp_error( $suite_lock ) ) {
			self::redirect_after_discount_save( $suite_id, 'تقویم این سوئیت هم‌اکنون در حال به‌روزرسانی است؛ چند لحظه بعد دوباره تلاش کنید.' );
		}
		$error = '';
		$saved = false;
		try {
			$result = MTAL_Booking_Long_Stay_Discount::save_rules( $suite_id, $rules );
			if ( is_wp_error( $result ) ) {
				$error = $result->get_error_message();
			} else {
				$saved = true;
			}
		} finally {
			MTAL_Calendar_Lock::release_suite( $suite_lock );
		}
		self::redirect_after_discount_save( $suite_id, $error, $saved );
	}
	private static function redirect_after_discount_save( $suite_id, $error = '', $saved = false ) {
		$url = isset( $_POST['return_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['return_to'] ) ), '' ) : '';
		if ( ! $url || false === strpos( $url, 'mtal_suite_action=discounts' ) || false === strpos( $url, 'suite_id=' . absint( $suite_id ) ) ) {
			$url = self::get_suite_discount_url( $suite_id );
		}
		if ( $saved ) {
			$url = add_query_arg( 'mtal_discount_saved', '1', $url );
		} elseif ( $error ) {
			$url = add_query_arg( 'mtal_discount_error', $error, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}


	/** Render the WooCommerce discount interfaces inside the WordPress admin screen. */
	public static function render_admin_discount_page( $suite_id, $action ) {
		if ( ! self::can_manage() || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( esc_html__( 'شما اجازه مدیریت این سوئیت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$base_url = admin_url( 'admin.php?page=' . MTAL_Suite_Admin::PAGE_SLUG );
		$screen_url = add_query_arg( array( 'mtal_suite_action' => $action, 'suite_id' => absint( $suite_id ) ), $base_url );
		echo '<div class="wrap mtal-account-suites mtal-suite-admin-discounts" dir="rtl">';
		echo '<h1>مدیریت سوئیت‌ها</h1>';
		if ( 'periodic-discounts' === $action && class_exists( 'MTAL_Booking_Periodic_Discount' ) ) {
			self::render_periodic_discounts( $suite_id, $base_url );
		} elseif ( 'discounts' === $action && class_exists( 'MTAL_Booking_Long_Stay_Discount' ) ) {
			self::render_long_stay_discounts( $suite_id, $base_url );
		} else {
			wp_die( 'صفحه مدیریت تخفیف در دسترس نیست.', '', array( 'response' => 404 ) );
		}
		echo '</div>';
	}

	/** Load suite discount styles and controls only on the dedicated admin screen. */
	public static function enqueue_admin_assets( $hook_suffix ) {
		if ( ! isset( $_GET['page'] ) || MTAL_Suite_Admin::PAGE_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) || ! isset( $_GET['mtal_suite_action'] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) );
		if ( ! in_array( $action, array( 'discounts', 'periodic-discounts' ), true ) ) {
			return;
		}
		$css_path = MTAL_PC_PATH . 'assets/css/mtal-my-account-suites.css';
		wp_enqueue_style( 'mtal-my-account-suites-admin', MTAL_PC_URL . 'assets/css/mtal-my-account-suites.css', array(), file_exists( $css_path ) ? (string) filemtime( $css_path ) : MTAL_PC_VERSION );
		if ( 'periodic-discounts' === $action ) {
			$engine_path = MTAL_PC_PATH . 'assets/js/persian-calendar-standalone.js';
			$picker_path = MTAL_PC_PATH . 'assets/js/mtal-periodic-date-picker.js';
			wp_enqueue_script( 'mtal-persian-calendar-engine', MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js', array(), file_exists( $engine_path ) ? (string) filemtime( $engine_path ) : MTAL_PC_VERSION, true );
			wp_enqueue_script( 'mtal-periodic-date-picker', MTAL_PC_URL . 'assets/js/mtal-periodic-date-picker.js', array( 'mtal-persian-calendar-engine' ), file_exists( $picker_path ) ? (string) filemtime( $picker_path ) : MTAL_PC_VERSION, true );
		}
		if ( 'discounts' === $action ) {
			wp_enqueue_script( 'jquery' );
			wp_add_inline_script( 'jquery', <<<'JS'
(function($){$(function(){var $list=$('#mtal-long-stay-rules');var nextIndex=parseInt($list.attr('data-next-index'),10)||0;$('#mtal-add-long-stay-rule').on('click',function(e){e.preventDefault();var i=nextIndex++;var row='<div class="mtal-long-stay-rule" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr)) auto;gap:10px;align-items:end;margin:12px 0;padding:14px;border:1px solid #ddd;border-radius:8px;"><label>حداقل شب<input type="number" min="1" step="1" required name="rules['+i+'][min_nights]" style="display:block;width:100%;"></label><label>حداکثر شب<input type="number" min="1" step="1" name="rules['+i+'][max_nights]" placeholder="بدون محدودیت" style="display:block;width:100%;"></label><label>درصد تخفیف<input type="number" min="0.01" max="100" step="0.01" required name="rules['+i+'][percentage]" style="display:block;width:100%;"></label><button type="button" class="button mtal-remove-long-stay-rule">حذف</button></div>';$list.append(row);});$list.on('click','.mtal-remove-long-stay-rule',function(){$(this).closest('.mtal-long-stay-rule').remove();});});})(jQuery);
JS
			);
		}
	}

	public static function render_endpoint() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		if ( ! class_exists( 'MTAL_Suite_Registry' ) || ! class_exists( 'MTAL_Suite_Admin' ) ) {
			echo '<p>مدیریت سوئیت‌های MTAL در دسترس نیست.</p>';
			return;
		}

		$page = isset( $_GET['mtal_suites_page'] ) ? max( 1, absint( $_GET['mtal_suites_page'] ) ) : 1;
		$query = self::get_suites( $page );
		$hidden_query = self::get_suites( 1, 50, true );
		$account_url = wc_get_account_endpoint_url( self::ENDPOINT );
		$calendar_requested = isset( $_GET['mtal_suite_action'] ) && 'calendar' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) );
		if ( $calendar_requested ) {
			$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
			if ( ! $suite_id || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
				wp_die( 'شناسه سوئیت معتبر نیست یا اجازه مدیریت تقویم آن را ندارید.', '', array( 'response' => 403 ) );
			}
			echo '<section class="mtal-account-suites" dir="rtl">';
			echo '<a href="' . esc_url( $account_url ) . '" style="display:inline-flex;align-items:center;justify-content:center;min-height:42px;margin-bottom:16px;padding:9px 18px;border:1px solid #C1D1A9;border-radius:8px;background:#E2E9D6;color:#637426;font-weight:600;text-decoration:none;">بازگشت به مدیریت سوئیت‌ها</a>';
			echo '<header class="mtal-account-suites__header"><div><h2>مدیریت تقویم</h2><p>' . esc_html( get_the_title( $suite_id ) ) . ' — شناسه MTAL: #' . absint( $suite_id ) . '</p></div></header>';
			MTAL_Suite_Admin::render_account_calendar( $suite_id, $account_url );
			echo '</section>';
			return;
		}

		$periodic_discounts_requested = isset( $_GET['mtal_suite_action'] ) && 'periodic-discounts' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) );
		if ( $periodic_discounts_requested ) {
			$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
			if ( ! $suite_id || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) || ! class_exists( 'MTAL_Booking_Periodic_Discount' ) ) {
				wp_die( 'شناسه سوئیت معتبر نیست یا اجازه مدیریت کمپین‌های آن را ندارید.', '', array( 'response' => 403 ) );
			}
			self::render_periodic_discounts( $suite_id, $account_url );
			return;
		}

		$discounts_requested = isset( $_GET['mtal_suite_action'] ) && 'discounts' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) );
		if ( $discounts_requested ) {
			$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
			if ( ! $suite_id || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) || ! class_exists( 'MTAL_Booking_Long_Stay_Discount' ) ) {
				wp_die( 'شناسه سوئیت معتبر نیست یا اجازه مدیریت تخفیف آن را ندارید.', '', array( 'response' => 403 ) );
			}
			self::render_long_stay_discounts( $suite_id, $account_url );
			return;
		}

		$add_requested = isset( $_GET['mtal_suite_action'] ) && 'add' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) );
		$edit_requested = isset( $_GET['mtal_suite_action'] ) && 'edit' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) );

		echo '<section class="mtal-account-suites" dir="rtl">';
		if ( $edit_requested ) {
			echo '<header class="mtal-account-suites__header"><a href="' . esc_url( $account_url ) . '" style="display:inline-flex;align-items:center;justify-content:center;min-height:42px;padding:9px 18px;border:1px solid #d2ddbF;border-radius:8px;background:#e2e9d6;color:#424e19;font-weight:600;text-decoration:none;">مشاهده سوئیت‌های مستقل و دسترسی به تنظیمات آن‌ها</a></header>';
		} else {
			echo '<header class="mtal-account-suites__header"><div><h2>مدیریت سوئیت‌ها</h2><p>مشاهده سوئیت‌های مستقل و دسترسی به تنظیمات آن‌ها</p></div>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<a class="mtal-account-suites__add" href="' . esc_url( self::get_suite_add_url() ) . '">افزودن سوئیت جدید</a>';
			} else {
				echo '<span>برای ایجاد سوئیت جدید با مدیر کل سایت تماس بگیرید.</span>';
			}
			echo '</header>';
		}

		if ( $add_requested && ! current_user_can( 'manage_options' ) ) {
			wp_die( 'ایجاد سوئیت جدید فقط توسط مدیر کل سایت امکان‌پذیر است.', '', array( 'response' => 403 ) );
		}
		if ( $edit_requested ) {
			$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
			if ( ! $suite_id || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
				wp_die( 'شناسه سوئیت معتبر نیست یا اجازه ویرایش آن را ندارید.', '', array( 'response' => 403 ) );
			}
			MTAL_Suite_Admin::render_account_form( $suite_id, $account_url );
			echo '</section>';
			return;
		}

		if ( $add_requested ) {
			$unlinked_suite_id = MTAL_Suite_Registry::get_unlinked_suite_id();
			if ( $unlinked_suite_id ) {
				self::render_unlinked_suite_notice( $unlinked_suite_id );
			} else {
				$add_admin_url = admin_url( 'admin.php?page=' . MTAL_Suite_Admin::PAGE_SLUG . '&action=add' );
				echo '<div class="mtal-account-suites__empty"><p>سوئیت مستقلِ بدون اتصال فعالی وجود ندارد؛ می‌توانید سوئیت جدید ایجاد کنید.</p><a class="mtal-account-suites__add" href="' . esc_url( $add_admin_url ) . '">ایجاد سوئیت جدید</a></div>';
			}
		}

		if ( ! $query->have_posts() && ! $add_requested ) {
			echo '<div class="mtal-account-suites__empty"><strong>هنوز سوئیتی ثبت نشده است.</strong><p>برای شروع، یک سوئیت مستقل ایجاد کنید.</p><a class="mtal-account-suites__add" href="' . esc_url( self::get_suite_add_url() ) . '">افزودن سوئیت</a></div>';
		} elseif ( $query->have_posts() ) {
			echo '<div class="mtal-account-suites__grid">';
			foreach ( $query->posts as $suite ) {
				$display = MTAL_Suite_Registry::get_display_data( $suite->ID );
				if ( ! is_array( $display ) ) {
					continue;
				}

				$image = ! empty( $display['imageId'] ) ? wp_get_attachment_image( $display['imageId'], 'medium', false, array( 'class' => 'mtal-account-suites__image', 'alt' => $display['title'] ) ) : '<span class="mtal-account-suites__image-placeholder" aria-hidden="true">▧</span>';
				$base = absint( get_post_meta( $suite->ID, '_mtal_base_capacity', true ) );
				$base = $base > 0 ? $base : 2;
				$max = absint( get_post_meta( $suite->ID, '_mtal_suite_max_capacity', true ) );
				$max = $max > 0 ? $max : 5;
				$regular = absint( get_post_meta( $suite->ID, '_mtal_regular_price', true ) );
				$weekend = absint( get_post_meta( $suite->ID, '_mtal_weekend_price', true ) );
				$extra = absint( get_post_meta( $suite->ID, '_mtal_extra_guest_price', true ) );
				$status = get_post_status_object( $suite->post_status );
				$status_label = $status && ! empty( $status->label ) ? $status->label : $suite->post_status;
				$source = MTAL_Suite_Registry::get_source_post( $suite->ID );

				echo '<article class="mtal-account-suites__card">';
				echo '<div class="mtal-account-suites__identity">' . $image . '<div class="mtal-account-suites__identity-text"><h3>' . esc_html( $display['title'] ) . '</h3><span>شناسه مستقل MTAL: #' . absint( $suite->ID ) . '</span><span class="mtal-account-suites__status">' . esc_html( $status_label ) . '</span></div></div>';
				echo '<div class="mtal-account-suites__details">';
				echo '<div><span>قیمت عادی هر شب</span><strong>' . esc_html( MTAL_Persian_Calendar::format_number_persian( $regular ) ) . '</strong></div>';
				echo '<div><span>قیمت آخر هفته</span><strong>' . esc_html( MTAL_Persian_Calendar::format_number_persian( $weekend ) ) . '</strong></div>';
				echo '<div><span>هزینه نفر اضافه</span><strong>' . esc_html( MTAL_Persian_Calendar::format_number_persian( $extra ) ) . '</strong></div>';
				echo '<div><span>ظرفیت پایه</span><strong>' . esc_html( MTAL_Persian_Calendar::format_number_persian( $base ) ) . ' نفر</strong></div>';
				echo '<div><span>حداکثر گنجایش</span><strong>' . esc_html( MTAL_Persian_Calendar::format_number_persian( $max ) ) . ' نفر</strong></div>';
				echo '<div class="mtal-account-suites__source"><span>نوشته منبع</span><strong>' . ( $source ? esc_html( get_the_title( $source ) ) . ' (#' . absint( $source->ID ) . ')' : 'بدون اتصال' ) . '</strong></div>';
				echo '</div>';
				echo '<div class="mtal-account-suites__actions"><a href="' . esc_url( self::get_suite_editor_url( $suite->ID ) ) . '">ویرایش</a><a href="' . esc_url( self::get_suite_calendar_url( $suite->ID ) ) . '">تقویم</a><a href="' . esc_url( self::get_suite_discount_url( $suite->ID ) ) . '">تخفیف اقامت طولانی</a><a href="' . esc_url( add_query_arg( array( 'mtal_suite_action' => 'periodic-discounts', 'suite_id' => absint( $suite->ID ) ), $account_url ) ) . '">تخفیف‌های دوره‌ای</a></div>';
				if ( ! $source ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-account-suites__hide-form">';
					wp_nonce_field( 'mtal_suite_hidden_' . $suite->ID . '_hide' );
					echo '<input type="hidden" name="action" value="mtal_toggle_suite_hidden"><input type="hidden" name="suite_id" value="' . absint( $suite->ID ) . '"><input type="hidden" name="hidden_mode" value="hide"><input type="hidden" name="redirect_to" value="' . esc_attr( $account_url ) . '"><button type="submit">پنهان‌کردن سوئیت</button></form>';
				}
				echo '</article>';
			}
			echo '</div>';
		}

		if ( $query->max_num_pages > 1 ) {
			echo '<nav class="mtal-account-suites__pagination" aria-label="صفحه‌بندی سوئیت‌ها">';
			for ( $i = 1; $i <= (int) $query->max_num_pages; $i++ ) {
				$url = add_query_arg( 'mtal_suites_page', $i );
				if ( $i === $page ) {
					echo '<span aria-current="page">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $i ) ) . '</span>';
				} else {
					echo '<a href="' . esc_url( $url ) . '">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $i ) ) . '</a>';
				}
			}
			echo '</nav>';
		}

		if ( $hidden_query->have_posts() ) {
			echo '<section class="mtal-account-suites__hidden"><h3>سوئیت‌های پنهان</h3><p>این سوئیت‌ها در مسیر رزرو جدید نمایش داده نمی‌شوند. اطلاعات و سوابق آن‌ها محفوظ است.</p><div class="mtal-account-suites__grid">';
			foreach ( $hidden_query->posts as $hidden_suite ) {
				$hidden_display = MTAL_Suite_Registry::get_display_data( $hidden_suite->ID );
				echo '<article class="mtal-account-suites__card"><h4>' . esc_html( $hidden_display ? $hidden_display['title'] : get_the_title( $hidden_suite ) ) . '</h4><span>شناسه MTAL: #' . absint( $hidden_suite->ID ) . '</span><div class="mtal-account-suites__actions"><a href="' . esc_url( self::get_suite_editor_url( $hidden_suite->ID ) ) . '">ویرایش</a><a href="' . esc_url( self::get_suite_discount_url( $hidden_suite->ID ) ) . '">تخفیف اقامت طولانی</a><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'mtal_suite_hidden_' . $hidden_suite->ID . '_restore' );
				echo '<input type="hidden" name="action" value="mtal_toggle_suite_hidden"><input type="hidden" name="suite_id" value="' . absint( $hidden_suite->ID ) . '"><input type="hidden" name="hidden_mode" value="restore"><input type="hidden" name="redirect_to" value="' . esc_attr( $account_url ) . '"><button type="submit">بازگردانی به پنل‌ها</button></form></div></article>';
			}
			echo '</div></section>';
		}
		echo '</section>';
		wp_reset_postdata();
	}
}

MTAL_My_Account_Suites::init();
