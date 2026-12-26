<?php
/**
 * Independent storage and operations for manager-created bookings and
 * historical stay records. These records are never WooCommerce orders.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Manual_Booking_Repository {

	const ACCOUNT_ENDPOINT = 'mtal-manual-bookings';
	const ACCOUNT_REWRITE_VERSION = '2';
	const DB_VERSION = '6';
	const DB_VERSION_OPTION = 'mtal_manual_booking_db_version';

	private static $account_context = false;
	private static $asset_diagnostic = array();

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_account_endpoint' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_account_rewrite_rules' ), 99 );
		add_action( 'woocommerce_account_' . self::ACCOUNT_ENDPOINT . '_endpoint', array( __CLASS__, 'render_account_endpoint' ) );
		add_action( 'template_redirect', array( __CLASS__, 'protect_account_endpoint' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_account_assets' ), 40 );
		add_action( 'wp_head', array( __CLASS__, 'print_asset_diagnostic' ), 9999 );
		add_action( 'wp_footer', array( __CLASS__, 'print_asset_diagnostic' ), 1 );
		add_action( 'wp_print_footer_scripts', array( __CLASS__, 'print_asset_diagnostic' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'print_asset_diagnostic' ), 9999 );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 2 );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ), 20 );
		add_action( 'admin_menu', array( __CLASS__, 'register_recovery_page' ), 21 );
		add_action( 'admin_post_mtal_reconcile_record_operation', array( __CLASS__, 'handle_record_operation_reconciliation' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_mtal_manual_booking_calendar_snapshot', array( __CLASS__, 'ajax_calendar_snapshot' ) );
		add_action( 'wp_ajax_mtal_manual_history_calendar_snapshot', array( __CLASS__, 'ajax_history_calendar_snapshot' ) );
		add_action( 'wp_ajax_mtal_manual_booking_price_preview', array( __CLASS__, 'ajax_manual_booking_price_preview' ) );
		add_action( 'admin_post_mtal_create_manual_booking', array( __CLASS__, 'handle_manual_booking_submission' ) );
		add_action( 'admin_post_mtal_update_manual_booking', array( __CLASS__, 'handle_manual_booking_update' ) );
		add_action( 'admin_post_mtal_cancel_manual_booking', array( __CLASS__, 'handle_manual_booking_cancellation' ) );
		add_action( 'admin_post_mtal_reactivate_manual_booking', array( __CLASS__, 'handle_manual_booking_reactivation' ) );
		add_action( 'admin_post_mtal_create_stay_history', array( __CLASS__, 'handle_history_submission' ) );
		add_action( 'admin_post_mtal_update_stay_history', array( __CLASS__, 'handle_history_update_submission' ) );
		add_action( 'admin_post_mtal_delete_stay_history', array( __CLASS__, 'handle_history_deletion' ) );
	}

	public static function register_account_endpoint() {
		add_rewrite_endpoint( self::ACCOUNT_ENDPOINT, EP_ROOT | EP_PAGES );
	}

	/**
	 * Register the account endpoint before WordPress generates rewrite rules
	 * when the plugin is activated.
	 */
	public static function activate() {
		self::register_account_endpoint();
		flush_rewrite_rules();
		update_option( 'mtal_manual_bookings_account_rewrite_version', self::ACCOUNT_REWRITE_VERSION, false );
	}

	public static function maybe_flush_account_rewrite_rules() {
		if ( self::ACCOUNT_REWRITE_VERSION === get_option( 'mtal_manual_bookings_account_rewrite_version' ) ) {
			return;
		}
		self::register_account_endpoint();
		flush_rewrite_rules( false );
		update_option( 'mtal_manual_bookings_account_rewrite_version', self::ACCOUNT_REWRITE_VERSION, false );
	}

	public static function protect_account_endpoint() {
		if (
			function_exists( 'is_wc_endpoint_url' )
			&& is_wc_endpoint_url( self::ACCOUNT_ENDPOINT )
			&& ( ! class_exists( 'MTAL_My_Account_Bookings' ) || ! MTAL_My_Account_Bookings::can_manage_bookings() )
		) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), esc_html__( 'دسترسی غیرمجاز', 'mtal-persian-calendar' ), array( 'response' => 403 ) );
		}
	}

	public static function enqueue_account_assets() {
		global $wp;

		$is_wc_endpoint = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ACCOUNT_ENDPOINT );
		$is_manual_bookings_endpoint = $is_wc_endpoint;
		$query_var_present = false;
		if ( ! $is_manual_bookings_endpoint && isset( $wp->query_vars ) && is_array( $wp->query_vars ) ) {
			$query_var_present = array_key_exists( self::ACCOUNT_ENDPOINT, $wp->query_vars );
			$is_manual_bookings_endpoint = $query_var_present;
		}
		$get_query_var_present = false;
		if ( ! $is_manual_bookings_endpoint && function_exists( 'get_query_var' ) ) {
			$get_query_var_present = null !== get_query_var( self::ACCOUNT_ENDPOINT, null );
			$is_manual_bookings_endpoint = $get_query_var_present;
		}
		$account_class_exists = class_exists( 'MTAL_My_Account_Bookings' );
		$can_manage_bookings = $is_manual_bookings_endpoint && $account_class_exists && MTAL_My_Account_Bookings::can_manage_bookings();

		self::$asset_diagnostic['account_enqueue_callback'] = array(
			'ran' => true,
			'is_wc_endpoint_url' => (bool) $is_wc_endpoint,
			'wp_query_var_present' => (bool) $query_var_present,
			'get_query_var_present' => (bool) $get_query_var_present,
			'account_class_exists' => (bool) $account_class_exists,
			'can_manage_bookings' => (bool) $can_manage_bookings,
			'will_delegate_to_admin_assets' => (bool) ( $is_manual_bookings_endpoint && $can_manage_bookings ),
		);

		if ( ! $is_manual_bookings_endpoint || ! $can_manage_bookings ) {
			return;
		}

		self::enqueue_admin_assets( 'mtal-booking_page_mtal-manual-bookings' );
	}

	/**
	 * Temporary administrator-only diagnostics for the WooCommerce endpoint.
	 * Remove after identifying why the endpoint assets are absent.
	 */
	public static function print_asset_diagnostic() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		global $wp;
		$is_wc_endpoint = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ACCOUNT_ENDPOINT );
		$query_var_present = isset( $wp->query_vars ) && is_array( $wp->query_vars ) && array_key_exists( self::ACCOUNT_ENDPOINT, $wp->query_vars );
		$get_query_var_present = function_exists( 'get_query_var' ) && null !== get_query_var( self::ACCOUNT_ENDPOINT, null );
		$endpoint_detected = $is_wc_endpoint || $query_var_present || $get_query_var_present;
		if ( ! $endpoint_detected && empty( self::$asset_diagnostic['endpoint_detected_at_head'] ) ) {
			return;
		}
		if ( $endpoint_detected ) {
			self::$asset_diagnostic['endpoint_detected_at_head'] = true;
		}

		$scripts = array();
		foreach ( array( 'mtal-customer-lookup', 'mtal-persian-calendar-engine', 'mtal-manual-bookings-calendar' ) as $handle ) {
			$scripts[ $handle ] = array(
				'registered' => (bool) wp_script_is( $handle, 'registered' ),
				'enqueued' => (bool) wp_script_is( $handle, 'enqueued' ),
				'done' => (bool) wp_script_is( $handle, 'done' ),
			);
		}

		$wp_scripts = function_exists( 'wp_scripts' ) ? wp_scripts() : null;
		$diagnostic = array(
			'phase' => current_filter(),
			'endpoint_detected' => true,
			'did_wp_enqueue_scripts' => (int) did_action( 'wp_enqueue_scripts' ),
			'did_wp_footer' => (int) did_action( 'wp_footer' ),
			'did_wp_print_footer_scripts' => (int) did_action( 'wp_print_footer_scripts' ),
			'core_wp_footer_callback_priority' => has_action( 'wp_footer', '_wp_footer_scripts' ),
			'account_enqueue' => isset( self::$asset_diagnostic['account_enqueue_callback'] ) ? self::$asset_diagnostic['account_enqueue_callback'] : array( 'ran' => false ),
			'admin_enqueue' => isset( self::$asset_diagnostic['admin_enqueue_callback'] ) ? self::$asset_diagnostic['admin_enqueue_callback'] : array( 'ran' => false ),
			'footer_script_queue' => $wp_scripts instanceof WP_Scripts ? array_values( array_intersect( array( 'mtal-customer-lookup', 'mtal-persian-calendar-engine', 'mtal-manual-bookings-calendar' ), $wp_scripts->queue ) ) : array(),
			'footer_script_done' => $wp_scripts instanceof WP_Scripts ? array_values( array_intersect( array( 'mtal-customer-lookup', 'mtal-persian-calendar-engine', 'mtal-manual-bookings-calendar' ), $wp_scripts->done ) ) : array(),
			'scripts' => $scripts,
		);
		$json = wp_json_encode( $diagnostic, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		echo "\n<!-- MTAL-ASSET-DIAG " . esc_html( $json ) . " -->\n";
	}

	public static function render_account_endpoint() {
		if ( ! class_exists( 'MTAL_My_Account_Bookings' ) || ! MTAL_My_Account_Bookings::can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		self::$account_context = true;
		self::render_admin_page();
		self::$account_context = false;
	}

	private static function get_management_page_url( $args = array() ) {
		if ( self::$account_context && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$url = wc_get_account_endpoint_url( self::ACCOUNT_ENDPOINT );
		} elseif ( isset( $_GET['page'] ) && 'mtal-section-bookings' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			$active_tab = isset( $_GET['mtal_section_tab'] ) ? sanitize_key( wp_unslash( $_GET['mtal_section_tab'] ) ) : 'manual';
			$url = add_query_arg( array( 'page' => 'mtal-section-bookings', 'mtal_section_tab' => $active_tab ), admin_url( 'admin.php' ) );
		} else {
			$url = admin_url( 'admin.php?page=mtal-manual-bookings' );
		}
		return is_array( $args ) && $args ? add_query_arg( $args, $url ) : $url;
	}

	public static function register_admin_page() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			return;
		}
		add_submenu_page(
			'mtal-booking',
			'رزرو دستی و سوابق اقامت',
			'رزرو دستی و سوابق',
			'read',
			'mtal-manual-bookings',
			array( __CLASS__, 'render_admin_page' )
		);
	}

	public static function enqueue_admin_assets( $hook_suffix ) {
		$admin_class_exists = class_exists( 'MTAL_Booking_Admin' );
		$can_manage_admin_bookings = $admin_class_exists && MTAL_Booking_Admin::current_user_can_manage_bookings();
		$hook_matches = in_array( $hook_suffix, array( 'mtal-booking_page_mtal-manual-bookings', 'mtal-booking_page_mtal-section-bookings' ), true );
		self::$asset_diagnostic['admin_enqueue_callback'] = array(
			'ran' => true,
			'hook_suffix' => (string) $hook_suffix,
			'expected_hook_matches' => (bool) $hook_matches,
			'admin_class_exists' => (bool) $admin_class_exists,
			'can_manage_admin_bookings' => (bool) $can_manage_admin_bookings,
			'will_enqueue_assets' => (bool) ( $hook_matches && $can_manage_admin_bookings ),
		);
		if ( ! $hook_matches || ! $can_manage_admin_bookings ) {
			return;
		}
		$account_css_path = MTAL_PC_PATH . 'assets/css/mtal-my-account-bookings.css';
		wp_enqueue_style( 'mtal-my-account-bookings', MTAL_PC_URL . 'assets/css/mtal-my-account-bookings.css', array(), file_exists( $account_css_path ) ? (string) filemtime( $account_css_path ) : MTAL_PC_VERSION );

		wp_add_inline_style( 'mtal-my-account-bookings', <<<'CSS'
.mtal-manual-bookings-account {
	width: 100%;
	min-width: 0;
	direction: rtl;
	color: inherit;
}
.mtal-manual-bookings-account .mtal-manual-bookings-grid {
	display: grid !important;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	align-items: start;
	gap: 18px;
	width: 100%;
	margin-top: 18px;
}
.mtal-manual-bookings-account .mtal-manual-bookings-card {
	display: block !important;
	visibility: visible !important;
	min-width: 0;
	box-sizing: border-box;
	padding: 18px;
	border: 1px solid #d2ddbf;
	border-radius: 12px;
	background: #fff;
	box-shadow: 0 2px 9px rgba(49, 58, 19, .045);
}
.mtal-manual-bookings-account .mtal-manual-bookings-card__heading {
	margin-bottom: 18px;
}
.mtal-manual-bookings-account .mtal-manual-bookings-card__heading h2 {
	margin: 5px 0 8px;
	color: #313a13;
	font-size: 19px;
	font-weight: 800;
}
.mtal-manual-bookings-account .mtal-manual-bookings-card__heading p {
	margin: 0;
	color: #647048;
	font-size: 13px;
	line-height: 1.8;
}
.mtal-manual-bookings-account .mtal-manual-bookings-card__eyebrow {
	color: #637426;
	font-size: 12px;
	font-weight: 700;
}
.mtal-manual-bookings-account .mtal-manual-bookings-form {
	display: block !important;
	width: 100%;
	min-width: 0;
	margin: 0;
}
.mtal-manual-bookings-account .mtal-manual-bookings-form p {
	margin: 0 0 14px;
}
.mtal-manual-bookings-account .mtal-manual-bookings-form label {
	display: block;
	color: #424e19;
	font-size: 13px;
	font-weight: 700;
	line-height: 1.9;
}
.mtal-manual-bookings-account .mtal-manual-bookings-form input:not([type="hidden"]),
.mtal-manual-bookings-account .mtal-manual-bookings-form select,
.mtal-manual-bookings-account .mtal-manual-bookings-form textarea {
	display: block;
	width: 100%;
	max-width: 100%;
	min-height: 42px;
	box-sizing: border-box;
	margin-top: 5px;
	padding: 9px 11px;
	border: 1px solid #d8dfc9;
	border-radius: 8px;
	background: #fff;
	color: #313a13;
	font: inherit;
	font-size: 14px;
}
.mtal-manual-bookings-account .mtal-manual-bookings-form textarea {
	min-height: 76px;
	resize: vertical;
}
.mtal-manual-bookings-account .mtal-manual-bookings-form small {
	display: inline-block;
	margin-top: 5px;
	color: #68705a;
	font-size: 12px;
	line-height: 1.8;
}
.mtal-manual-bookings-account .mtal-manual-date-picker {
	width: 100%;
	min-width: 0;
	margin: 14px 0;
}
.mtal-manual-bookings-account .mtal-manual-date-picker__summary {
	padding: 10px 12px;
	border: 1px solid #e2e9d6;
	border-radius: 8px;
	background: #f8f9f4;
	color: #424e19;
}
.mtal-manual-bookings-account .mtal-manual-date-picker__calendar {
	width: 100%;
	min-width: 0;
}
.mtal-manual-bookings-account .mtal-manual-bookings-submit {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-height: 44px;
	padding: 10px 18px;
	border: 1px solid #637426;
	border-radius: 9px;
	background: #637426;
	color: #fff;
	font: inherit;
	font-weight: 700;
	cursor: pointer;
}
.mtal-manual-bookings-account .mtal-manual-bookings-submit:hover {
	background: #424e19;
	border-color: #424e19;
}
.mtal-manual-bookings-account .mtal-manual-bookings-edit-card {
	display: block;
	width: 100%;
	max-width: 760px;
	box-sizing: border-box;
}

@media (max-width: 900px) {
	.mtal-manual-bookings-account .mtal-manual-bookings-grid {
		grid-template-columns: minmax(0, 1fr);
	}
}
CSS
		);
		$lookup_path = MTAL_PC_PATH . 'assets/js/mtal-customer-lookup.js';
		wp_enqueue_script( 'mtal-customer-lookup', MTAL_PC_URL . 'assets/js/mtal-customer-lookup.js', array(), file_exists( $lookup_path ) ? (string) filemtime( $lookup_path ) : MTAL_PC_VERSION, true );
		wp_localize_script( 'mtal-customer-lookup', 'mtalCustomerLookupConfig', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'mtal_customer_lookup' ),
			'labels' => array(
				'checking' => 'در حال جست‌وجوی مشتری…',
				'notFound' => 'در سوئیت‌های تحت مدیریت شما سابقه‌ای برای این شماره پیدا نشد؛ اطلاعات موردنیاز را وارد کنید.',
				'error' => 'جست‌وجوی مشتری انجام نشد؛ شماره و دسترسی سوئیت را بررسی کنید.',
				'linked' => 'حساب کاربری متصل و شماره تأییدشده است.',
				'unlinked' => 'پروفایل ثبت شده؛ هنوز به حساب تأییدشده متصل نیست.',
			),
		) );
		$css = MTAL_PC_PATH . 'assets/css/mtal-calendar.css';
		wp_enqueue_style( 'mtal-persian-calendar-css', MTAL_PC_URL . 'assets/css/mtal-calendar.css', array(), file_exists( $css ) ? (string) filemtime( $css ) : MTAL_PC_VERSION );
		$calendar_engine_path = MTAL_PC_PATH . 'assets/js/persian-calendar-standalone.js';
		$calendar_engine_version = file_exists( $calendar_engine_path ) ? (string) filemtime( $calendar_engine_path ) : MTAL_PC_VERSION;
		wp_enqueue_script( 'mtal-persian-calendar-engine', MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js', array(), $calendar_engine_version, true );
		$js = MTAL_PC_PATH . 'assets/js/mtal-manual-bookings-calendar.js';
		wp_enqueue_script( 'mtal-manual-bookings-calendar', MTAL_PC_URL . 'assets/js/mtal-manual-bookings-calendar.js', array( 'mtal-persian-calendar-engine', 'jquery' ), file_exists( $js ) ? (string) filemtime( $js ) : MTAL_PC_VERSION, true );
		$today = current_datetime();
		$jdn = MTAL_Persian_Calendar::gregorian_to_jdn( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), (int) $today->format( 'j' ) );
		$jalali = MTAL_Persian_Calendar::booking_jdn_to_jalali( $jdn );
		wp_localize_script( 'mtal-manual-bookings-calendar', 'mtalManualBookingsCalendarConfig', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'mtal_manual_booking_calendar' ),
			'pricePreviewNonce' => wp_create_nonce( 'mtal_manual_booking_price_preview' ),
			'today' => array( 'jy' => (int) $jalali[0], 'jm' => (int) $jalali[1], 'jd' => (int) $jalali[2] ),
		) );

		wp_add_inline_script( 'mtal-manual-bookings-calendar', <<<'JS'
(function($){
	'use strict';
	function asciiDigits(value){
		var fa='۰۱۲۳۴۵۶۷۸۹', ar='٠١٢٣٤٥٦٧٨٩';
		return String(value).replace(/[۰-۹٠-٩]/g,function(char){
			var index=fa.indexOf(char);
			if(index<0){index=ar.indexOf(char);}
			return index<0?char:String(index);
		});
	}
	function toPersianDigits(value){
		return String(value).replace(/\d/g,function(digit){return '۰۱۲۳۴۵۶۷۸۹'[Number(digit)];});
	}
	function formatPrice(value){
		var digits=asciiDigits(value).replace(/[^0-9]/g,'');
		return toPersianDigits(digits.replace(/\B(?=(\d{3})+(?!\d))/g,','));
	}
	function countDigits(value){
		return (String(value).match(/[0-9۰-۹]/g)||[]).length;
	}
	function formatInput(input){
		var before=input.value;
		var start=input.selectionStart;
		var digitsBefore=countDigits(before.slice(0,start));
		input.value=formatPrice(before);
		var pos=0,count=0;
		while(pos<input.value.length&&count<digitsBefore){
			if(/[0-9۰-۹]/.test(input.value.charAt(pos)))count++;
			pos++;
		}
		if(document.activeElement===input){input.setSelectionRange(pos,pos);}
	}
	$('.mtal-price-input').each(function(){this.value=formatPrice(this.value);});
	$(document).on('input','.mtal-price-input',function(){formatInput(this);});
	$('form').on('submit',function(){
		$(this).find('.mtal-price-input').each(function(){this.value=asciiDigits(this.value).replace(/[^0-9]/g,'');});
	});
})(jQuery);
JS
		);
	}

	/**
	 * Return an advisory quote for manager-created bookings.
	 *
	 * This endpoint is read-only. The final create/update handlers recalculate
	 * the quote under the suite calendar lock before saving.
	 */
	public static function ajax_manual_booking_price_preview() {
		check_ajax_referer( 'mtal_manual_booking_price_preview', 'nonce' );
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_send_json_error( array( 'message' => 'اجازه محاسبه قیمت رزرو دستی را ندارید.' ), 403 );
		}

		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		$guests = isset( $_POST['guests'] ) ? absint( $_POST['guests'] ) : 0;
		$check_in = isset( $_POST['check_in'] ) ? sanitize_text_field( wp_unslash( $_POST['check_in'] ) ) : '';
		$check_out = isset( $_POST['check_out'] ) ? sanitize_text_field( wp_unslash( $_POST['check_out'] ) ) : '';
		$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;

		if ( ! $suite_id || ! $guests || $guests > 65535 || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) || ! self::manager_can_access_suite( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'سوئیت یا تعداد مسافران معتبر نیست.' ), 400 );
		}

		if ( $booking_id ) {
			$booking = self::get_booking_for_manager( $booking_id );
			if ( ! $booking || 'confirmed' !== $booking->status ) {
				wp_send_json_error( array( 'message' => 'رزرو برای محاسبه مجدد در دسترس نیست.' ), 403 );
			}
		}

		$quote = MTAL_Booking_Pricing::calculate_stay_price(
			$suite_id,
			$check_in,
			$check_out,
			$guests,
			0,
			3,
			true,
			0,
			true,
			$booking_id,
			true
		);
		if ( is_wp_error( $quote ) ) {
			wp_send_json_error( array( 'message' => $quote->get_error_message() ), 400 );
		}

		wp_send_json_success( array(
			'totalPrice' => absint( $quote['totalPrice'] ),
			'nights' => absint( $quote['nights'] ),
			'guests' => absint( $quote['guests'] ),
			'baseCapacity' => absint( $quote['baseCapacity'] ),
			'extraGuests' => absint( $quote['extraGuests'] ),
			'extraGuestsTotal' => absint( $quote['extraGuestsTotal'] ),
			'pricingEngineVersion' => absint( $quote['pricingEngineVersion'] ),
		) );
	}

	public static function ajax_calendar_snapshot() {
		check_ajax_referer( 'mtal_manual_booking_calendar', 'nonce' );
		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		$exclude_booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		if ( $exclude_booking_id ) {
			$editing_booking = self::get_booking_for_manager( $exclude_booking_id );
			if ( ! $editing_booking || 'confirmed' !== $editing_booking->status ) {
				wp_send_json_error( array( 'message' => 'رزرو برای ویرایش در دسترس نیست.' ), 403 );
			}
		}
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) || ! self::manager_can_access_suite( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'اجازه مشاهده تقویم این سوئیت را ندارید.' ), 403 );
		}
		$data = MTAL_Calendar_Data::get_snapshot( $suite_id, 0, $exclude_booking_id );
		if ( is_wp_error( $data ) ) {
			wp_send_json_error( array( 'message' => $data->get_error_message() ), 500 );
		}
		$data['blockedDates'] = array_values( array_unique( array_merge( (array) $data['blockedDates'], (array) $data['heldDates'] ) ) );
		unset( $data['heldDates'] );
		wp_send_json_success( $data );
	}

	/**
	 * Read-only calendar data for historical stays in the selected suite.
	 * Only occupied date keys are returned; guest names and contact details are
	 * intentionally never sent to the browser.
	 */
	public static function ajax_history_calendar_snapshot() {
		check_ajax_referer( 'mtal_manual_booking_calendar', 'nonce' );
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_send_json_error( array( 'message' => 'اجازه مشاهده تقویم سوابق را ندارید.' ), 403 );
		}
		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		$history_id = isset( $_POST['history_id'] ) ? absint( $_POST['history_id'] ) : 0;
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) || ! self::manager_can_access_suite( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'اجازه مشاهده سوابق این سوئیت را ندارید.' ), 403 );
		}
		if ( $history_id && ! self::get_history_for_manager( $history_id ) ) {
			wp_send_json_error( array( 'message' => 'سابقه برای ویرایش در دسترس نیست.' ), 403 );
		}
		wp_send_json_success( array(
			'historyDates' => self::get_history_occupied_dates( $suite_id, $history_id ),
		) );
	}

	private static function get_manageable_suite_ids() {
		if ( current_user_can( 'manage_options' ) ) {
			return array_map( 'absint', get_posts( array(
				'post_type' => 'mtal_suite',
				'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page' => -1,
				'fields' => 'ids',
				'no_found_rows' => true,
			) ) );
		}
		return class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_assigned_suite_ids() : array();
	}


	/** Register the identity-operation recovery page for site administrators only. */
	public static function register_recovery_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_submenu_page(
			'mtal-booking',
			'بازیابی عملیات رزرو و سوابق',
			'بازیابی عملیات هویت',
			'manage_options',
			'mtal-identity-recovery',
			array( __CLASS__, 'render_recovery_page' )
		);
	}

	/** Display only stale operation metadata; no customer phone or personal details are exposed. */
	public static function render_recovery_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل مجاز به مشاهده این صفحه است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>بازیابی عملیات رزرو و سوابق</h1>';
		echo '<p>این صفحه فقط عملیات ایجاد رزرو دستی و سابقه تاریخی را که بیش از پنج دقیقه در وضعیت شروع‌شده یا نیازمند بازیابی مانده‌اند نمایش می‌دهد. هیچ حساب یا مالکیت مشتری از این صفحه تغییر نمی‌کند.</p>';
		if ( isset( $_GET['recovery_result'] ) ) {
			$result = sanitize_key( wp_unslash( $_GET['recovery_result'] ) );
			$messages = array(
				'recovered' => array( 'success', 'رکورد موجود پیدا و نتیجه عملیات با Audit تطبیق داده شد.' ),
				'missing' => array( 'warning', 'رکوردی برای این شناسه پیدا نشد؛ عملیات به‌عنوان ناموفق و بدون رکورد بسته شد. برای ثبت مجدد باید فرم جدید ایجاد شود.' ),
			);
			if ( isset( $messages[ $result ] ) ) {
				echo '<div class="notice notice-' . esc_attr( $messages[ $result ][0] ) . '"><p>' . esc_html( $messages[ $result ][1] ) . '</p></div>';
			}
		}
		if ( isset( $_GET['recovery_error'] ) ) {
			echo '<div class="notice notice-error"><p>بازیابی انجام نشد. کد خطا: ' . esc_html( sanitize_key( wp_unslash( $_GET['recovery_error'] ) ) ) . '</p></div>';
		}
		$operations = MTAL_Customer_Identity_Operations::get_stale_record_operations( 300, 50 );
		if ( is_wp_error( $operations ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $operations->get_error_message() ) . '</p></div></div>';
			return;
		}
		if ( empty( $operations ) ) {
			echo '<div class="notice notice-success"><p>در حال حاضر عملیات نیمه‌تمامِ قدیمی برای بررسی وجود ندارد.</p></div></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>شناسه عملیات</th><th>نوع</th><th>وضعیت</th><th>شروع</th><th>آخرین تغییر</th><th>تلاش</th><th>کد خطا</th><th>اقدام</th></tr></thead><tbody>';
		foreach ( $operations as $operation ) {
			$type_label = 'manual_booking_create' === $operation->operation_type ? 'رزرو دستی' : 'سابقه تاریخی';
			$action_url = admin_url( 'admin-post.php' );
			echo '<tr><td><code>' . esc_html( $operation->operation_id ) . '</code></td>';
			echo '<td>' . esc_html( $type_label ) . '</td><td>' . esc_html( $operation->status ) . '</td>';
			echo '<td>' . esc_html( $operation->started_at ) . '</td><td>' . esc_html( $operation->updated_at ) . '</td>';
			echo '<td>' . esc_html( absint( $operation->attempts ) ) . '</td><td><code>' . esc_html( $operation->error_code ) . '</code></td><td>';
			echo '<form method="post" action="' . esc_url( $action_url ) . '">';
			echo '<input type="hidden" name="action" value="mtal_reconcile_record_operation">';
			echo '<input type="hidden" name="operation_id" value="' . esc_attr( $operation->operation_id ) . '">';
			wp_nonce_field( 'mtal_reconcile_record_operation_' . $operation->operation_id );
			echo '<button type="submit" class="button button-primary">بررسی و تطبیق</button></form></td></tr>';
		}
		echo '</tbody></table><p>اگر رکورد دقیقاً یک‌بار وجود داشته باشد، Journal به‌صورت تراکنشی تکمیل می‌شود. اگر هیچ رکوردی وجود نداشته باشد، عملیات با ثبت رویداد ممیزی به وضعیت ناموفق بسته می‌شود. چند رکورد یا خطای خواندن، بدون تغییر باقی می‌ماند.</p></div>';
	}

	/** Administrator action that reconciles one stale record-creation operation. */
	public static function handle_record_operation_reconciliation() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'فقط مدیرکل مجاز به بازیابی عملیات است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$operation_id = isset( $_POST['operation_id'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['operation_id'] ) ) ) : '';
		check_admin_referer( 'mtal_reconcile_record_operation_' . $operation_id );
		$result = self::reconcile_record_creation_operation( $operation_id );
		$redirect = admin_url( 'admin.php?page=mtal-section-bookings&mtal_section_tab=recovery' );
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'recovery_error', $result->get_error_code(), $redirect );
		} else {
			$redirect = add_query_arg( 'recovery_result', $result['status'], $redirect );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Reconcile a stale record creation operation without recreating records or changing ownership.
	 *
	 * @return array|WP_Error
	 */
	public static function reconcile_record_creation_operation( $operation_id ) {
		global $wpdb;
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'operation_id' => $operation_id ), 5 );
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		try {
			$operation = MTAL_Customer_Identity_Operations::get_operation( $operation_id );
			if ( is_wp_error( $operation ) ) {
				return $operation;
			}
			if ( ! $operation || ! in_array( $operation->operation_type, array( 'manual_booking_create', 'historical_record_create' ), true ) ) {
				return new WP_Error( 'mtal_record_reconcile_operation_missing', 'عملیات ثبت رکورد پیدا نشد یا نوع آن پشتیبانی نمی‌شود.' );
			}
			if ( ! in_array( $operation->status, array( 'started', 'recovery_required' ), true ) ) {
				return new WP_Error( 'mtal_record_reconcile_not_pending', 'این عملیات دیگر در وضعیت قابل بازیابی نیست.' );
			}
			$updated_at = strtotime( (string) $operation->updated_at . ' UTC' );
			if ( ! $updated_at || $updated_at > time() - 300 ) {
				return new WP_Error( 'mtal_record_reconcile_too_recent', 'برای جلوگیری از تداخل با درخواست در حال اجرا، فقط عملیات قدیمی‌تر از پنج دقیقه قابل بررسی است.' );
			}

			$is_manual = 'manual_booking_create' === $operation->operation_type;
			$record_table = $is_manual ? self::table_name() : self::history_table_name();
			$record_key = $is_manual ? 'booking_id' : 'history_id';
			$event_type = $is_manual ? 'manual_booking_reconciled' : 'historical_record_reconciled';
			$matches = $wpdb->get_results(
				$wpdb->prepare( "SELECT id, customer_id, suite_id FROM {$record_table} WHERE record_operation_id = %s LIMIT 2", $operation->operation_id )
			);
			if ( ! is_array( $matches ) || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'mtal_record_reconcile_read_failed', 'خواندن رکورد مرتبط ناموفق بود؛ وضعیت عملیات تغییر نکرد.' );
			}
			if ( count( $matches ) > 1 ) {
				return new WP_Error( 'mtal_record_reconcile_duplicate_conflict', 'بیش از یک رکورد با شناسه عملیات پیدا شد؛ هیچ تغییری اعمال نشد و بررسی فنی لازم است.' );
			}
			if ( empty( $matches ) ) {
				$related_operation_id = (string) $operation->related_operation_id;
				if ( '' === $related_operation_id ) {
					return new WP_Error( 'mtal_record_reconcile_identity_link_missing', 'شناسه عملیات حل هویت به این درخواست متصل نیست؛ برای جلوگیری از بستن زودهنگام، بررسی دستی لازم است.' );
				}
				$identity_operation = MTAL_Customer_Identity_Operations::get_operation( $related_operation_id );
				if ( is_wp_error( $identity_operation ) ) {
					return $identity_operation;
				}
				if ( ! $identity_operation || 'manager_customer_resolution' !== $identity_operation->operation_type ) {
					return new WP_Error( 'mtal_record_reconcile_identity_operation_missing', 'عملیات متناظر حل هویت پیدا نشد؛ وضعیت ثبت رکورد تغییر نکرد.' );
				}
				if ( ! in_array( $identity_operation->status, array( 'succeeded', 'failed' ), true ) ) {
					return new WP_Error( 'mtal_record_reconcile_identity_pending', 'عملیات حل هویت هنوز تعیین تکلیف نشده است؛ ابتدا باید همان عملیات هویت بررسی شود.' );
				}
			}

			$required_tables = array( $record_table, MTAL_Customer_Identity_Operations::table_name(), MTAL_Customer_Registry::audit_table_name() );
			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( $required_tables );
			if ( is_wp_error( $transaction ) ) {
				return $transaction;
			}

			if ( empty( $matches ) ) {
				$audit = MTAL_Customer_Registry::record_audit_event(
					'record_creation_reconciled_missing',
					absint( $operation->customer_id ),
					absint( $operation->wp_user_id ),
					'failed',
					array( 'operation_type' => $operation->operation_type, 'outcome' => 'no_record_found' ),
					$operation->operation_id
				);
				if ( ! $audit ) {
					MTAL_Customer_Identity_Operations::rollback_transaction();
					return new WP_Error( 'mtal_record_reconcile_audit_failed', 'ثبت Audit بازیابی انجام نشد؛ وضعیت عملیات تغییر نکرد.' );
				}
				$updated = MTAL_Customer_Identity_Operations::update_operation( $operation->operation_id, 'failed', array( 'status' => 'no_record_found' ), 'reconciled_no_record' );
				if ( is_wp_error( $updated ) ) {
					MTAL_Customer_Identity_Operations::rollback_transaction();
					return $updated;
				}
				$commit = MTAL_Customer_Identity_Operations::commit_transaction();
				return is_wp_error( $commit ) ? $commit : array( 'status' => 'missing' );
			}

			$record = $wpdb->get_row(
				$wpdb->prepare( "SELECT id, customer_id, suite_id FROM {$record_table} WHERE record_operation_id = %s LIMIT 1 FOR UPDATE", $operation->operation_id )
			);
			if ( ! $record || ! empty( $wpdb->last_error ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_record_reconcile_lock_failed', 'قفل یا خواندن رکورد برای تطبیق انجام نشد؛ وضعیت عملیات تغییر نکرد.' );
			}
			$customer = MTAL_Customer_Registry::get_customer( absint( $record->customer_id ) );
			if ( ! $customer ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_record_reconcile_customer_missing', 'رکورد وجود دارد اما پرونده مشتری متناظر پیدا نشد؛ هیچ مالکیتی تغییر نکرد.' );
			}
			$related_identity = MTAL_Customer_Identity_Operations::get_operation( (string) $operation->related_operation_id );
			if ( is_wp_error( $related_identity ) || ! $related_identity
				|| 'manager_customer_resolution' !== $related_identity->operation_type
				|| 'succeeded' !== $related_identity->status ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_record_reconcile_identity_unconfirmed', 'رکورد وجود دارد اما نتیجه Journal حل هویت تأیید نشده است؛ عملیات برای بررسی دستی باز ماند.' );
			}
			$identity_result = json_decode( (string) $related_identity->result_json, true );
			if ( ! is_array( $identity_result ) || absint( $identity_result['customer_id'] ?? 0 ) !== absint( $record->customer_id ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_record_reconcile_identity_mismatch', 'شناسه مشتری در نتیجه عملیات هویت با رکورد ذخیره‌شده یکسان نیست؛ هیچ تغییری اعمال نشد.' );
			}
			$audit = MTAL_Customer_Registry::record_audit_event(
				$event_type,
				absint( $record->customer_id ),
				absint( $customer->wp_user_id ),
				'success',
				array( 'record_id' => absint( $record->id ), 'suite_id' => absint( $record->suite_id ), 'operation_type' => $operation->operation_type ),
				$operation->operation_id
			);
			if ( ! $audit ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return new WP_Error( 'mtal_record_reconcile_audit_failed', 'ثبت Audit تطبیق انجام نشد؛ وضعیت عملیات تغییر نکرد.' );
			}
			$updated = MTAL_Customer_Identity_Operations::update_operation(
				$operation->operation_id,
				'succeeded',
				array( $record_key => absint( $record->id ), 'customer_id' => absint( $record->customer_id ), 'wp_user_id' => absint( $customer->wp_user_id ) )
			);
			if ( is_wp_error( $updated ) ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				return $updated;
			}
			$commit = MTAL_Customer_Identity_Operations::commit_transaction();
			return is_wp_error( $commit ) ? $commit : array( 'status' => 'recovered', 'record_id' => absint( $record->id ) );
		} finally {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
		}
	}

	public static function render_admin_page() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$suite_ids = self::get_manageable_suite_ids();
		echo self::$account_context
			? '<div class="mtal-manual-bookings-account"><h3>رزرو دستی و سوابق اقامت</h3>'
			: '<div class="wrap mtal-manual-bookings-account"><h1>رزرو دستی و سوابق اقامت</h1>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( 'اطلاعات با موفقیت ثبت شد. شناسه: ' . absint( $_GET['saved'] ) ) . '</p></div>';
		}
		if ( isset( $_GET['manual_notice'] ) ) {
			$manual_notice = sanitize_key( wp_unslash( $_GET['manual_notice'] ) );
			$messages = array(
				'updated' => 'رزرو دستی با موفقیت ویرایش شد.',
				'cancelled' => 'رزرو دستی لغو شد و تاریخ‌های آن آزاد شدند؛ وجهی به‌صورت خودکار مسترد نشده است.',
				'reactivated' => 'رزرو دستی دوباره تأیید شد و تاریخ‌های آن به تقویم بازگشتند.',
				'failed' => 'عملیات روی رزرو دستی انجام نشد؛ اطلاعات قبلی حفظ شده است.',
			);
			if ( isset( $messages[ $manual_notice ] ) ) {
				echo '<div class="notice notice-' . ( 'failed' === $manual_notice ? 'error' : 'success' ) . '"><p>' . esc_html( $messages[ $manual_notice ] ) . '</p></div>';
			}
		}
		if ( isset( $_GET['history_notice'] ) ) {
			$history_notice = sanitize_key( wp_unslash( $_GET['history_notice'] ) );
			$history_messages = array(
				'updated' => 'سابقه تاریخی با موفقیت ویرایش شد.',
				'deleted' => 'سابقه تاریخی حذف شد.',
			);
			if ( isset( $history_messages[ $history_notice ] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $history_messages[ $history_notice ] ) . '</p></div>';
			}
		}
		if ( isset( $_GET['error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ) . '</p></div>';
		}
		if ( empty( $suite_ids ) ) {
			echo '<div class="notice notice-warning"><p>هنوز سوئیتی برای مدیریت به حساب شما اختصاص داده نشده است.</p></div></div>';
			return;
		}
		$suite_options = '';
		foreach ( $suite_ids as $suite_id ) {
			if ( ! self::manager_can_access_suite( $suite_id ) ) {
				continue;
			}
			$suite_options .= '<option value="' . esc_attr( $suite_id ) . '">' . esc_html( get_the_title( $suite_id ) . ' (#' . $suite_id . ')' ) . '</option>';
		}
		if ( isset( $_GET['edit_manual'] ) ) {
			self::render_manual_booking_edit_form( absint( $_GET['edit_manual'] ), $suite_options );
		}
		if ( isset( $_GET['edit_history'] ) ) {
			self::render_history_edit_form( absint( $_GET['edit_history'] ), $suite_options );
		}
		echo '<p>با ثبت رزرو دستی، تاریخ‌ها در تقویم نگه داشته می‌شوند؛ چرخه رزرو فقط پس از پرداخت موفق لینک پرداخت یا تأیید نهایی مدیر آغاز می‌شود. سوابق تاریخی صرفاً آرشیوی هستند.</p>';
		echo '<div class="mtal-manual-bookings-grid">';

		$section_tab = isset( $_GET['mtal_section_tab'] ) ? sanitize_key( wp_unslash( $_GET['mtal_section_tab'] ) ) : '';
		if ( '' === $section_tab || 'manual' === $section_tab ) {
		echo '<section class="mtal-manual-bookings-card mtal-manual-bookings-card--manual">';
		echo '<div class="mtal-manual-bookings-card__heading"><span class="mtal-manual-bookings-card__eyebrow">ثبت اقامت جدید</span><h2>ایجاد رزرو دستی</h2><p>برای رزروهای تلفنی یا حضوری؛ پس از ثبت، تاریخ‌ها در تقویم عملیاتی مسدود می‌شوند.</p></div>';
		echo '<form class="mtal-manual-bookings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-mtal-date-form="manual">';
		echo '<input type="hidden" name="action" value="mtal_create_manual_booking">';
		echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_management_page_url() ) . '">';
		echo '<input type="hidden" name="identity_operation_id" value="' . esc_attr( MTAL_Customer_Identity_Operations::new_operation_id() ) . '">';
		echo '<input type="hidden" name="record_operation_id" value="' . esc_attr( MTAL_Customer_Identity_Operations::new_operation_id() ) . '">';
		wp_nonce_field( 'mtal_create_manual_booking' );
		echo '<p><label>سوئیت<br><select name="suite_id" class="regular-text" required>' . $suite_options . '</select></label></p>';
		echo '<p><label>شماره موبایل مشتری<br><input class="regular-text mtal-customer-phone" name="phone" type="tel" inputmode="tel" autocomplete="off" required></label></p>';
		echo '<p class="mtal-customer-lookup-result" aria-live="polite"></p>';
		echo '<p><label>نام<br><input class="regular-text mtal-customer-first-name" name="first_name" type="text"></label></p>';
		echo '<p><label>نام خانوادگی<br><input class="regular-text mtal-customer-last-name" name="last_name" type="text"></label></p>';
		echo '<div class="mtal-manual-date-picker" data-mtal-date-picker="manual">';
		echo '<input type="hidden" name="check_in" data-mtal-check-in><input type="hidden" name="check_out" data-mtal-check-out>';
		echo '<p class="mtal-manual-date-picker__summary" data-mtal-date-summary aria-live="polite">برای انتخاب ورود و خروج از تقویم استفاده کنید.</p>';
		echo '<div class="mtal-manual-date-picker__calendar" data-mtal-calendar-mount></div></div>';
		echo '<p><label>تعداد مسافران<br><input class="small-text" name="guests" type="number" min="1" max="65535" value="1" required></label><br><small>در رزرو دستی محدودیت ظرفیت سوئیت اعمال نمی‌شود؛ تعداد واقعی مسافران را وارد کنید.</small></p>';
		echo '<div class="notice notice-info inline" data-mtal-price-preview aria-live="polite"><p><strong>برآورد موتور قیمت‌گذاری:</strong> <span data-mtal-price-value>پس از انتخاب سوئیت، تاریخ ورود و خروج نمایش داده می‌شود.</span></p><p>این مبلغ فقط برای اطلاع مدیر است؛ مبلغ توافق‌شده را پس از توافق با مسافر به‌صورت دستی وارد کنید.</p></div>';
		echo '<p><label>مبلغ توافق‌شده (تومان)<br><input class="regular-text mtal-price-input" name="agreed_total" type="text" inputmode="numeric" autocomplete="off" required></label></p>';
		echo '<p><label>یادداشت<br><textarea class="large-text" name="notes" rows="2"></textarea></label></p>';
		echo '<button type="submit" class="mtal-manual-bookings-submit">ثبت رزرو دستی</button><p class="description">پس از ثبت، برای آغاز چرخه رزرو باید پرداخت آنلاین انجام شود یا مدیر تأیید نهایی را ثبت کند.</p>';
		echo '</form></section>';
		}


		if ( '' === $section_tab || 'history' === $section_tab ) {
		echo '<section class="mtal-manual-bookings-card mtal-manual-bookings-card--history">';
		echo '<div class="mtal-manual-bookings-card__heading"><span class="mtal-manual-bookings-card__eyebrow">ثبت اقامت گذشته</span><h2>ثبت سابقه تاریخی</h2><p>فقط برای اقامت‌هایی که تاریخ خروجشان گذشته است؛ این سابقه هیچ روزی را در تقویم عملیاتی مسدود نمی‌کند.</p></div>';
		echo '<form class="mtal-manual-bookings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-mtal-date-form="history">';
		echo '<input type="hidden" name="action" value="mtal_create_stay_history">';
		echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_management_page_url() ) . '">';
		echo '<input type="hidden" name="identity_operation_id" value="' . esc_attr( MTAL_Customer_Identity_Operations::new_operation_id() ) . '">';
		echo '<input type="hidden" name="record_operation_id" value="' . esc_attr( MTAL_Customer_Identity_Operations::new_operation_id() ) . '">';
		wp_nonce_field( 'mtal_create_stay_history' );
		echo '<p><label>سوئیت<br><select name="suite_id" class="regular-text" required>' . $suite_options . '</select></label></p>';
		echo '<p><label>شماره موبایل مشتری<br><input class="regular-text mtal-customer-phone" name="phone" type="tel" inputmode="tel" autocomplete="off" required></label></p>';
		echo '<p class="mtal-customer-lookup-result" aria-live="polite"></p>';
		echo '<p><label>نام<br><input class="regular-text mtal-customer-first-name" name="first_name" type="text"></label></p>';
		echo '<p><label>نام خانوادگی<br><input class="regular-text mtal-customer-last-name" name="last_name" type="text"></label></p>';
		echo '<div class="mtal-manual-date-picker" data-mtal-date-picker="history">';
		echo '<input type="hidden" name="check_in" data-mtal-check-in><input type="hidden" name="check_out" data-mtal-check-out>';
		echo '<p class="mtal-manual-date-picker__summary" data-mtal-date-summary aria-live="polite">فقط تاریخ‌های گذشته قابل انتخاب هستند.</p>';
		echo '<div class="mtal-manual-date-picker__calendar" data-mtal-calendar-mount></div></div>';
		echo '<p><label>تعداد مسافران<br><input class="small-text" name="guests" type="number" min="1" value="1" required></label></p>';
		echo '<p><label>مبلغ نهایی تاریخی (تومان)<br><input class="regular-text mtal-price-input" name="historical_total" type="text" inputmode="numeric" autocomplete="off" required></label></p>';
		echo '<p><label>منبع رزرو<br><select name="source"><option value="jabameh">جاباما</option><option value="jajiga">جاجیگا</option><option value="otaghak">اتاقک</option><option value="shab">شب</option><option value="in_person">حضوری</option><option value="telephone">تلفنی</option><option value="website">وب‌سایت</option><option value="other_company">شرکت دیگر</option></select></label></p>';
		echo '<p><label>یادداشت<br><textarea class="large-text" name="notes" rows="2"></textarea></label></p>';
		echo '<button type="submit" class="mtal-manual-bookings-submit">ثبت سابقه تاریخی</button>';
		echo '</form></section>';
		}
		echo '</div></div>';
	}

	public static function handle_manual_booking_submission() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه ثبت رزرو دستی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_create_manual_booking' );
		$args = array();
		$args['identity_operation_id'] = isset( $_POST['identity_operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['identity_operation_id'] ) ) : '';
		$args['record_operation_id'] = isset( $_POST['record_operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['record_operation_id'] ) ) : '';
		foreach ( array( 'suite_id','phone','first_name','last_name','check_in','check_out','guests','agreed_total','notes' ) as $key ) {
			$args[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$result = self::create_booking( $args );
		self::redirect_after_save( $result );
	}

	public static function handle_manual_booking_update() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه ویرایش رزرو دستی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		check_admin_referer( 'mtal_update_manual_booking_' . $booking_id );
		$args = array();
		foreach ( array( 'suite_id', 'check_in', 'check_out', 'guests', 'agreed_total', 'notes' ) as $key ) {
			$args[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$result = self::update_booking( $booking_id, $args );
		$url = self::get_manual_booking_return_url();
		$url = add_query_arg( is_wp_error( $result ) ? array( 'error' => rawurlencode( $result->get_error_message() ) ) : array( 'manual_notice' => 'updated' ), $url );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Return to the local management screen that initiated a manual-booking action.
	 * The submitted URL is constrained to this site's host to prevent open redirects.
	 */
	private static function get_manual_booking_return_url() {
		$fallback = admin_url( 'admin.php?page=mtal-manual-bookings' );
		if ( ! isset( $_POST['return_url'] ) || ! is_scalar( $_POST['return_url'] ) ) {
			return $fallback;
		}

		$candidate = esc_url_raw( wp_unslash( $_POST['return_url'] ) );
		if ( '' === $candidate ) {
			return $fallback;
		}
		$validated = wp_validate_redirect( $candidate, $fallback );
		$candidate_host = wp_parse_url( $validated, PHP_URL_HOST );
		$site_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( ! $candidate_host || ! $site_host || strtolower( $candidate_host ) !== strtolower( $site_host ) ) {
			return $fallback;
		}
		return $validated;
	}

	public static function handle_manual_booking_cancellation() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه لغو رزرو دستی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		check_admin_referer( 'mtal_cancel_manual_booking_' . $booking_id );
		$reason = isset( $_POST['cancel_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['cancel_reason'] ) ) : '';
		$result = self::cancel_booking( $booking_id, $reason );
		$url = self::get_manual_booking_return_url();
		$url = add_query_arg( 'manual_notice', is_wp_error( $result ) ? 'failed' : 'cancelled', $url );
		if ( is_wp_error( $result ) ) {
			$url = add_query_arg( 'error', $result->get_error_message(), $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	public static function handle_manual_booking_reactivation() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه تأیید مجدد رزرو دستی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		check_admin_referer( 'mtal_reactivate_manual_booking_' . $booking_id );
		$result = self::reactivate_booking( $booking_id );
		$url = self::get_manual_booking_return_url();
		$url = add_query_arg( 'manual_notice', is_wp_error( $result ) ? 'failed' : 'reactivated', $url );
		if ( is_wp_error( $result ) ) {
			$url = add_query_arg( 'error', $result->get_error_message(), $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	public static function handle_history_submission() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه ثبت سابقه تاریخی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_create_stay_history' );
		$args = array();
		$args['identity_operation_id'] = isset( $_POST['identity_operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['identity_operation_id'] ) ) : '';
		$args['record_operation_id'] = isset( $_POST['record_operation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['record_operation_id'] ) ) : '';
		foreach ( array( 'suite_id','phone','first_name','last_name','check_in','check_out','guests','historical_total','source','notes','owner_change_reason' ) as $key ) {
			$args[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$result = self::create_history_record( $args );
		self::redirect_after_save( $result );
	}

	public static function handle_history_update_submission() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه ویرایش سابقه تاریخی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$history_id = isset( $_POST['history_id'] ) ? absint( $_POST['history_id'] ) : 0;
		check_admin_referer( 'mtal_update_stay_history_' . $history_id );
		$args = array();
		foreach ( array( 'suite_id','phone','first_name','last_name','check_in','check_out','guests','historical_total','source','notes' ) as $key ) {
			$args[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$args['owner_change_reason'] = isset( $_POST['owner_change_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['owner_change_reason'] ) ) : '';
		$result = self::update_history_record( $history_id, $args );
		$url = self::get_manual_booking_return_url();
		$url = is_wp_error( $result ) ? add_query_arg( 'error', $result->get_error_message(), $url ) : add_query_arg( 'history_notice', 'updated', $url );
		wp_safe_redirect( $url );
		exit;
	}

	public static function handle_history_deletion() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه حذف سابقه تاریخی را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$history_id = isset( $_POST['history_id'] ) ? absint( $_POST['history_id'] ) : 0;
		check_admin_referer( 'mtal_delete_stay_history_' . $history_id );
		$result = self::delete_history_record( $history_id );
		$url = self::get_manual_booking_return_url();
		$url = is_wp_error( $result ) ? add_query_arg( 'error', $result->get_error_message(), $url ) : add_query_arg( 'history_notice', 'deleted', $url );
		wp_safe_redirect( $url );
		exit;
	}

	private static function redirect_after_save( $result ) {
		$url = self::get_manual_booking_return_url();
		if ( is_wp_error( $result ) ) {
			$url = add_query_arg( 'error', rawurlencode( $result->get_error_message() ), $url );
		} else {
			$url = add_query_arg( 'saved', absint( $result ), $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_manual_bookings';
	}

	public static function get_booking_for_manager( $booking_id ) {
		global $wpdb;
		$booking_id = absint( $booking_id );
		if ( ! $booking_id || ! class_exists( 'MTAL_Customer_Registry' ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT b.*, c.phone, c.first_name, c.last_name, c.wp_user_id FROM ' . self::table_name() . ' b LEFT JOIN ' . MTAL_Customer_Registry::table_name() . ' c ON c.id = b.customer_id WHERE b.id = %d LIMIT 1',
			$booking_id
		) );
		return $row && self::manager_can_access_suite( $row->suite_id ) ? $row : null;
	}

	public static function render_manual_booking_edit_form( $booking_id, $suite_options = '' ) {
		$booking = self::get_booking_for_manager( $booking_id );
		if ( ! $booking || 'confirmed' !== $booking->status ) {
			echo '<div class="notice notice-warning"><p>این رزرو دستی پیدا نشد یا دیگر قابل ویرایش نیست.</p></div>';
			return;
		}
		$suite_options = str_replace( 'value="' . absint( $booking->suite_id ) . '"', 'value="' . absint( $booking->suite_id ) . '" selected="selected"', $suite_options );
		echo '<section style="background:#fff;border:1px solid #8c8f94;border-radius:8px;padding:20px;margin:18px 0;max-width:760px;">';
		echo '<h2>ویرایش رزرو دستی #' . esc_html( $booking->id ) . '</h2>';
		echo '<p>مشتری: ' . esc_html( trim( $booking->first_name . ' ' . $booking->last_name ) ) . ' — ' . esc_html( $booking->phone ) . '</p>';
		echo '<p>مشتری این رزرو ثابت می‌ماند؛ برای جلوگیری از انتقال ناخواسته سابقه بین پروفایل‌ها، فقط مشخصات اقامت و مبلغ قابل ویرایش است.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-mtal-date-form="manual-edit">';
		echo '<input type="hidden" name="action" value="mtal_update_manual_booking"><input type="hidden" name="booking_id" value="' . esc_attr( $booking->id ) . '">';
		echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_management_page_url() ) . '">';
		wp_nonce_field( 'mtal_update_manual_booking_' . absint( $booking->id ) );
		echo '<p><label>سوئیت<br><select name="suite_id" class="regular-text" required>' . $suite_options . '</select></label></p>';
		echo '<div class="mtal-manual-date-picker" data-mtal-date-picker="manual-edit" data-initial-check-in="' . esc_attr( $booking->check_in ) . '" data-initial-check-out="' . esc_attr( $booking->check_out ) . '">';
		echo '<input type="hidden" name="check_in" data-mtal-check-in value="' . esc_attr( $booking->check_in ) . '"><input type="hidden" name="check_out" data-mtal-check-out value="' . esc_attr( $booking->check_out ) . '">';
		echo '<p class="mtal-manual-date-picker__summary" data-mtal-date-summary aria-live="polite">تاریخ‌های فعلی: ' . esc_html( $booking->check_in . ' تا ' . $booking->check_out ) . ' — برای ثبت ویرایش، تاریخ ورود و خروج را دوباره از تقویم انتخاب کنید.</p>';
		echo '<div class="mtal-manual-date-picker__calendar" data-mtal-calendar-mount></div></div>';
		echo '<p><label>تعداد نفرات<br><input class="small-text" type="number" min="1" max="65535" name="guests" value="' . esc_attr( $booking->guests ) . '" required></label><br><small>در رزرو دستی محدودیت ظرفیت سوئیت اعمال نمی‌شود.</small></p>';
		echo '<div class="notice notice-info inline" data-mtal-price-preview aria-live="polite"><p><strong>برآورد موتور قیمت‌گذاری:</strong> <span data-mtal-price-value>در حال محاسبه برآورد فعلی…</span></p><p>این مبلغ فقط برای اطلاع مدیر است؛ مبلغ توافق‌شده را پس از توافق با مسافر به‌صورت دستی وارد کنید.</p></div>';
		echo '<p><label>مبلغ توافقی (تومان)<br><input class="regular-text mtal-price-input" name="agreed_total" type="text" inputmode="numeric" autocomplete="off" value="' . esc_attr( number_format( absint( $booking->agreed_total ), 0, '', ',' ) ) . '" required></label></p>';
		echo '<p><label>یادداشت<br><textarea class="large-text" name="notes" rows="3">' . esc_textarea( $booking->notes ) . '</textarea></label></p>';
		submit_button( 'ذخیره تغییرات رزرو', 'primary' );
		echo ' <a class="button" href="' . esc_url( self::get_management_page_url() ) . '">انصراف</a>';
		echo '</form></section>';
	}

	public static function update_booking( $booking_id, $args ) {
		global $wpdb;
		$booking_id = absint( $booking_id );
		$booking = self::get_booking_for_manager( $booking_id );
		if ( ! $booking || 'confirmed' !== $booking->status || ! is_array( $args ) ) {
			return new WP_Error( 'mtal_manual_booking_not_editable', 'این رزرو دستی قابل ویرایش نیست.' );
		}
		$linked_order = ! empty( $booking->wc_order_id ) && function_exists( 'wc_get_order' ) ? wc_get_order( absint( $booking->wc_order_id ) ) : false;
		if ( $linked_order && ( $linked_order->is_paid() || ( class_exists( 'MTAL_Booking_Lifecycle' ) && MTAL_Booking_Lifecycle::get_status( $linked_order ) ) ) ) {
			return new WP_Error( 'mtal_manual_booking_lifecycle_started', 'پس از آغاز چرخه رزرو، ویرایش تاریخ‌ها و مبلغ این رزرو مجاز نیست.' );
		}
		$new_suite_id = absint( $args['suite_id'] ?? 0 );
		if ( ! $new_suite_id || ! self::manager_can_access_suite( $new_suite_id ) || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $new_suite_id ) ) {
			return new WP_Error( 'mtal_manual_booking_suite_forbidden', 'به سوئیت انتخابی دسترسی ندارید.' );
		}
		$guests = absint( $args['guests'] ?? 0 );
		if ( $guests < 1 || $guests > 65535 ) {
			return new WP_Error( 'mtal_manual_booking_guests_invalid', 'تعداد مسافران باید بین ۱ تا ۶۵۵۳۵ نفر باشد.' );
		}
		$suite_ids = array_values( array_unique( array( absint( $booking->suite_id ), $new_suite_id ) ) );
		sort( $suite_ids, SORT_NUMERIC );
		$locks = array();
		foreach ( $suite_ids as $suite_id ) {
			$lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
			if ( is_wp_error( $lock ) ) {
				foreach ( array_reverse( $locks ) as $held_lock ) { MTAL_Calendar_Lock::release_suite( $held_lock ); }
				return $lock;
			}
			$locks[] = $lock;
		}
		try {
			$quote = MTAL_Booking_Pricing::calculate_stay_price( $new_suite_id, $args['check_in'] ?? '', $args['check_out'] ?? '', $guests, 0, 3, true, 0, true, $booking_id, true );
			if ( is_wp_error( $quote ) ) {
				return $quote;
			}
			$check_in = MTAL_Persian_Calendar::normalize_booking_date( $args['check_in'] ?? '' );
			$check_out = MTAL_Persian_Calendar::normalize_booking_date( $args['check_out'] ?? '' );
			$agreed_total = self::normalize_amount( $args['agreed_total'] ?? '' );
			if ( ! $check_in || ! $check_out || $agreed_total < 1 ) {
				return new WP_Error( 'mtal_manual_booking_data_invalid', 'تاریخ‌ها یا مبلغ توافقی معتبر نیستند.' );
			}
			$updated = $wpdb->update( self::table_name(), array(
				'suite_id' => $new_suite_id,
				'check_in' => self::canonical_jalali_date( $check_in ),
				'check_out' => self::canonical_jalali_date( $check_out ),
				'guests' => $guests,
				'quoted_total' => absint( $quote['totalPrice'] ),
				'agreed_total' => $agreed_total,
				'notes' => sanitize_textarea_field( $args['notes'] ?? '' ),
				'updated_at' => current_time( 'mysql', true ),
			), array( 'id' => $booking_id, 'status' => 'confirmed' ), array( '%d','%s','%s','%d','%d','%d','%s','%s' ), array( '%d','%s' ) );
			if ( false === $updated ) {
				return new WP_Error( 'mtal_manual_booking_update_failed', 'ذخیره تغییرات رزرو انجام نشد.' );
			}
			self::refresh_financial_status( $booking_id );
			if ( $linked_order ) {
				$linked_order->update_meta_data( '_mtal_booking_suite_id', $new_suite_id );
				$linked_order->update_meta_data( '_mtal_booking_check_in', self::canonical_jalali_date( $check_in ) );
				$linked_order->update_meta_data( '_mtal_booking_check_out', self::canonical_jalali_date( $check_out ) );
				$linked_order->update_meta_data( '_mtal_booking_guests', $guests );
				$linked_order->update_meta_data( '_mtal_booking_total', $agreed_total );
				foreach ( $linked_order->get_items( 'fee' ) as $item ) {
					$item->set_name( 'رزرو دستی - ' . get_the_title( $new_suite_id ) );
					$item->set_amount( (float) $agreed_total );
					$item->set_total( (float) $agreed_total );
					$item->save();
				}
				$linked_order->calculate_totals( false );
				$linked_order->save();
				if ( class_exists( 'MTAL_Booking_Lifecycle' ) ) {
					MTAL_Booking_Lifecycle::clear_scheduled_events( $linked_order->get_id() );
				}
			}
			return true;
		} finally {
			foreach ( array_reverse( $locks ) as $held_lock ) { MTAL_Calendar_Lock::release_suite( $held_lock ); }
		}
	}

	public static function cancel_booking( $booking_id, $reason = '' ) {
		global $wpdb;
		$booking = self::get_booking_for_manager( $booking_id );
		if ( ! $booking || 'confirmed' !== $booking->status ) {
			return new WP_Error( 'mtal_manual_booking_not_cancellable', 'این رزرو دستی قبلاً لغو شده یا قابل لغو نیست.' );
		}
		$lock = MTAL_Calendar_Lock::acquire_suite( absint( $booking->suite_id ), 5 );
		if ( is_wp_error( $lock ) ) { return $lock; }
		try {
			$updated = $wpdb->update( self::table_name(), array(
				'status' => 'cancelled',
				'cancelled_at' => current_time( 'mysql', true ),
				'cancelled_by' => get_current_user_id(),
				'cancel_reason' => sanitize_textarea_field( $reason ),
				'updated_at' => current_time( 'mysql', true ),
			), array( 'id' => absint( $booking_id ), 'status' => 'confirmed' ), array( '%s','%s','%d','%s','%s' ), array( '%d','%s' ) );
			if ( false === $updated || 0 === $updated ) {
				return new WP_Error( 'mtal_manual_booking_cancel_failed', 'لغو رزرو انجام نشد.' );
			}
			if ( ! empty( $booking->wc_order_id ) && function_exists( 'wc_get_order' ) ) {
				$linked_order = wc_get_order( absint( $booking->wc_order_id ) );
				if ( $linked_order && ! in_array( $linked_order->get_status(), array( 'cancelled', 'refunded' ), true ) ) {
					$linked_order->update_status( 'cancelled', 'رزرو دستی مرتبط توسط مدیر لغو شد؛ وجهی به‌صورت خودکار مسترد نشده است.' );
				}
			}
			return true;
		} finally {
			MTAL_Calendar_Lock::release_suite( $lock );
		}
	}

	public static function reactivate_booking( $booking_id ) {
		global $wpdb;
		$booking_id = absint( $booking_id );
		$booking = self::get_booking_for_manager( $booking_id );
		if ( ! $booking || 'cancelled' !== $booking->status ) {
			return new WP_Error( 'mtal_manual_booking_not_reactivatable', 'این رزرو دستی لغوشده نیست یا به آن دسترسی ندارید.' );
		}
		$lock = MTAL_Calendar_Lock::acquire_suite( absint( $booking->suite_id ), 5 );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			// Reuse the canonical pricing/availability engine to reject past,
			// blocked, held, or newly occupied dates before restoring the booking.
			$quote = MTAL_Booking_Pricing::calculate_stay_price(
				absint( $booking->suite_id ),
				$booking->check_in,
				$booking->check_out,
				absint( $booking->guests ),
				0,
				3,
				true,
				0,
				true,
				0,
				true
			);
			if ( is_wp_error( $quote ) ) {
				return $quote;
			}
			$updated = $wpdb->update(
				self::table_name(),
				array(
					'status' => 'confirmed',
					'wc_order_id' => 0,
					'reactivated_at' => current_time( 'mysql', true ),
					'reactivated_by' => get_current_user_id(),
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => $booking_id, 'status' => 'cancelled' ),
				array( '%s', '%s', '%d', '%s' ),
				array( '%d', '%s' )
			);
			if ( false === $updated || 0 === $updated ) {
				return new WP_Error( 'mtal_manual_booking_reactivation_failed', 'تأیید مجدد رزرو انجام نشد؛ ممکن است وضعیت آن هم‌زمان تغییر کرده باشد.' );
			}
			return true;
		} finally {
			MTAL_Calendar_Lock::release_suite( $lock );
		}
	}

	public static function payments_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_manual_booking_payments';
	}

	public static function history_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_stay_history';
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$bookings = self::table_name();
		$payments = self::payments_table_name();
		$history = self::history_table_name();

		dbDelta( "CREATE TABLE {$bookings} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) unsigned NOT NULL,
			suite_id bigint(20) unsigned NOT NULL,
			check_in char(10) NOT NULL,
			check_out char(10) NOT NULL,
			guests smallint(5) unsigned NOT NULL DEFAULT 1,
			quoted_total bigint(20) unsigned NOT NULL DEFAULT 0,
			agreed_total bigint(20) unsigned NOT NULL DEFAULT 0,
			financial_status varchar(20) NOT NULL DEFAULT 'unpaid',
			status varchar(20) NOT NULL DEFAULT 'confirmed',
			wc_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			record_operation_id char(36) NULL DEFAULT NULL,
			cancelled_at datetime NULL,
			cancelled_by bigint(20) unsigned NOT NULL DEFAULT 0,
			cancel_reason text NULL,
			reactivated_at datetime NULL,
			reactivated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			notes text NULL,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY customer_id (customer_id),
			KEY suite_dates (suite_id,check_in,check_out),
			KEY financial_status (financial_status),
			KEY status (status),
			KEY wc_order_id (wc_order_id),
			UNIQUE KEY record_operation_id (record_operation_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$payments} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			booking_id bigint(20) unsigned NOT NULL,
			amount bigint(20) unsigned NOT NULL,
			method varchar(40) NOT NULL,
			entry_type varchar(12) NOT NULL DEFAULT 'payment',
			paid_at datetime NOT NULL,
			confirmed_by bigint(20) unsigned NOT NULL,
			reference varchar(191) NOT NULL DEFAULT '',
			notes text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY booking_id (booking_id),
			KEY paid_at (paid_at)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$history} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_first_name varchar(100) NOT NULL DEFAULT '',
			customer_last_name varchar(100) NOT NULL DEFAULT '',
			phone varchar(20) NOT NULL,
			record_operation_id char(36) NULL DEFAULT NULL,
			suite_id bigint(20) unsigned NOT NULL,
			check_in char(10) NOT NULL,
			check_out char(10) NOT NULL,
			guests smallint(5) unsigned NOT NULL DEFAULT 1,
			historical_total bigint(20) unsigned NOT NULL DEFAULT 0,
			source varchar(60) NOT NULL DEFAULT 'in_person',
			notes text NULL,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY customer_id (customer_id),
			KEY phone (phone),
			KEY suite_id (suite_id),
			KEY check_in (check_in),
			KEY source (source),
			UNIQUE KEY record_operation_id (record_operation_id)
		) {$charset};" );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( self::DB_VERSION !== (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
			self::create_tables();
		}
	}

	/**
	 * Return Jalali nights occupied by confirmed independent manual bookings.
	 * Checkout is exclusive, matching the existing WooCommerce date model.
	 *
	 * @param int $suite_id Canonical suite ID.
	 * @return array
	 */
	public static function active_suite_dates( $suite_id, $exclude_booking_id = 0 ) {
		global $wpdb;
		$suite_id = absint( $suite_id );
		if ( ! $suite_id ) {
			return array();
		}
		$today = current_datetime();
		$today_jdn = MTAL_Persian_Calendar::gregorian_to_jdn(
			(int) $today->format( 'Y' ),
			(int) $today->format( 'n' ),
			(int) $today->format( 'j' )
		);
		$today_jalali = MTAL_Persian_Calendar::booking_jdn_to_jalali( $today_jdn );
		$today_key = sprintf( '%04d/%02d/%02d', $today_jalali[0], $today_jalali[1], $today_jalali[2] );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT check_in, check_out FROM ' . self::table_name() . ' WHERE suite_id = %d AND status = %s AND check_out > %s AND id <> %d',
				$suite_id,
				'confirmed',
				$today_key,
				absint( $exclude_booking_id )
			)
		);
		$dates = array();
		foreach ( (array) $rows as $row ) {
			$start = MTAL_Persian_Calendar::normalize_booking_date( $row->check_in );
			$end = MTAL_Persian_Calendar::normalize_booking_date( $row->check_out );
			if ( ! $start || ! $end || $end['jdn'] <= $start['jdn'] ) {
				continue;
			}
			for ( $jdn = max( $start['jdn'], $today_jdn ); $jdn < $end['jdn']; $jdn++ ) {
				$day = MTAL_Persian_Calendar::booking_jdn_to_jalali( $jdn );
				$dates[] = sprintf( '%04d/%02d/%02d', $day[0], $day[1], $day[2] );
			}
		}
		return array_values( array_unique( $dates ) );
	}

	private static function manager_can_access_suite( $suite_id ) {
		return class_exists( 'MTAL_Booking_Admin' )
			&& MTAL_Booking_Admin::current_user_can_manage_bookings( absint( $suite_id ) );
	}

	/**
	 * Return the first day of the current Jalali year minus nine years.
	 * Historical stay entry is limited to ten Jalali calendar years including this year.
	 *
	 * @return int Minimum allowed JDN for historical stay dates.
	 */
	private static function get_history_minimum_jdn() {
		$today = current_datetime();
		$today_jdn = MTAL_Persian_Calendar::gregorian_to_jdn(
			(int) $today->format( 'Y' ),
			(int) $today->format( 'n' ),
			(int) $today->format( 'j' )
		);
		$today_jalali = MTAL_Persian_Calendar::booking_jdn_to_jalali( $today_jdn );
		$minimum = MTAL_Persian_Calendar::normalize_booking_date(
			sprintf( '%04d/01/01', max( 1300, (int) $today_jalali[0] - 9 ) )
		);
		return $minimum ? absint( $minimum['jdn'] ) : 0;
	}

	private static function canonical_jalali_date( $normalized_date ) {
		if ( ! is_array( $normalized_date ) || empty( $normalized_date['jdn'] ) ) {
			return '';
		}
		$parts = MTAL_Persian_Calendar::booking_jdn_to_jalali( absint( $normalized_date['jdn'] ) );
		return sprintf( '%04d/%02d/%02d', $parts[0], $parts[1], $parts[2] );
	}

	/**
	 * Find any historical stay that overlaps the requested inclusive date range.
	 * Both check-in and check-out days count as occupied for historical records.
	 *
	 * @param int   $suite_id        Suite ID.
	 * @param array $check_in        Normalized Jalali check-in date.
	 * @param array $check_out       Normalized Jalali check-out date.
	 * @param int   $exclude_history_id Current record to ignore during updates.
	 * @return int Conflicting history ID, or 0 when the range is free.
	 */
	private static function find_history_overlap( $suite_id, $check_in, $check_out, $exclude_history_id = 0 ) {
		global $wpdb;
		$start = self::canonical_jalali_date( $check_in );
		$end = self::canonical_jalali_date( $check_out );
		if ( ! $start || ! $end ) {
			return 0;
		}
		$sql = 'SELECT id FROM ' . self::history_table_name() . ' WHERE suite_id = %d AND check_in <= %s AND check_out >= %s AND id <> %d ORDER BY check_in ASC, id ASC LIMIT 1';
		return absint( $wpdb->get_var( $wpdb->prepare( $sql, absint( $suite_id ), $end, $start, absint( $exclude_history_id ) ) ) );
	}

	/**
	 * Return occupied historical calendar days for one authorized suite.
	 * The checkout day is included, matching the historical overlap rule.
	 *
	 * @param int $suite_id Suite ID.
	 * @param int $exclude_history_id Optional record excluded while editing.
	 * @return array Canonical Jalali date keys; no guest data is exposed.
	 */
	private static function get_history_occupied_dates( $suite_id, $exclude_history_id = 0 ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT check_in, check_out FROM ' . self::history_table_name() . ' WHERE suite_id = %d AND id <> %d',
				absint( $suite_id ),
				absint( $exclude_history_id )
			)
		);
		$today = current_datetime();
		$today_jdn = MTAL_Persian_Calendar::gregorian_to_jdn(
			(int) $today->format( 'Y' ),
			(int) $today->format( 'n' ),
			(int) $today->format( 'j' )
		);
		$dates = array();
		foreach ( (array) $rows as $row ) {
			$start = MTAL_Persian_Calendar::normalize_booking_date( $row->check_in );
			$end = MTAL_Persian_Calendar::normalize_booking_date( $row->check_out );
			if ( ! $start || ! $end || $end['jdn'] < $start['jdn'] ) {
				continue;
			}
			$last_jdn = min( $end['jdn'], $today_jdn - 1 );
			for ( $jdn = $start['jdn']; $jdn <= $last_jdn; $jdn++ ) {
				$day = MTAL_Persian_Calendar::booking_jdn_to_jalali( $jdn );
				$dates[] = sprintf( '%04d/%02d/%02d', $day[0], $day[1], $day[2] );
			}
		}
		return array_values( array_unique( $dates ) );
	}

	private static function normalize_amount( $amount ) {
		$digits = preg_replace( '/[^0-9]/', '', strtr( (string) $amount, array(
			'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
			'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
		) ) );
		return absint( $digits );
	}

	/**
	 * Start or inspect an idempotent manual/history record creation operation.
	 * The request hash is HMACed; raw customer data is never stored in the journal.
	 *
	 * @return array|WP_Error
	 */
	private static function begin_record_creation_operation( $operation_id, $operation_type, $request, $related_identity_operation_id = '' ) {
		$operation_id = trim( (string) $operation_id );
		if ( '' === $operation_id ) {
			$operation_id = MTAL_Customer_Identity_Operations::new_operation_id();
		}
		$locks = MTAL_Customer_Identity_Operations::acquire_locks( array( 'operation_id' => $operation_id ) );
		if ( is_wp_error( $locks ) ) {
			return $locks;
		}
		$hash = MTAL_Customer_Identity_Operations::create_request_hash( $operation_type, $request );
		if ( is_wp_error( $hash ) ) {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
			return $hash;
		}
		$started = MTAL_Customer_Identity_Operations::begin_operation(
			$operation_id,
			$operation_type,
			$hash,
			get_current_user_id(),
			0,
			0,
			$related_identity_operation_id
		);
		if ( is_wp_error( $started ) ) {
			MTAL_Customer_Identity_Operations::release_locks( $locks );
			return $started;
		}
		if ( ! $started['created'] ) {
			$prior = $started['operation'];
			MTAL_Customer_Identity_Operations::release_locks( $locks );
			if ( 'succeeded' === $prior->status ) {
				$result = json_decode( (string) $prior->result_json, true );
				$record_key = 'manual_booking_create' === $operation_type ? 'booking_id' : 'history_id';
				$record_id = is_array( $result ) && isset( $result[ $record_key ] ) ? absint( $result[ $record_key ] ) : 0;
				if ( $record_id > 0 ) {
					return array( 'created' => false, 'record_id' => $record_id, 'operation_id' => $operation_id );
				}
				return new WP_Error( 'mtal_record_operation_result_missing', 'عملیات قبلاً موفق ثبت شده اما شناسه رکورد آن قابل بازیابی نیست؛ بررسی لازم است.' );
			}
			return new WP_Error( 'mtal_record_operation_recovery_required', 'این درخواست قبلاً آغاز شده یا نیازمند بازیابی است؛ برای جلوگیری از ثبت تکراری، اجرای مجدد متوقف شد.' );
		}
		return array( 'created' => true, 'record_id' => 0, 'operation_id' => $operation_id, 'locks' => $locks );
	}

	/**
	 * Complete record creation inside the caller's active transaction.
	 * Audit and journal success are part of the same commit as the record row.
	 *
	 * @return bool|WP_Error
	 */
	private static function complete_record_creation_operation( $operation_id, $customer, $record_id, $record_key, $event_type, $details ) {
		$audit = MTAL_Customer_Registry::record_audit_event(
			$event_type,
			absint( $customer->id ),
			absint( $customer->wp_user_id ),
			'success',
			$details,
			$operation_id
		);
		if ( ! $audit ) {
			MTAL_Customer_Identity_Operations::rollback_transaction();
			MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array(), 'record_audit_write_failed' );
			return new WP_Error( 'mtal_record_audit_failed', 'ثبت گزارش ممیزی انجام نشد؛ رکورد و وضعیت موفقیت Commit نشدند.' );
		}
		$result = array(
			$record_key => absint( $record_id ),
			'customer_id' => absint( $customer->id ),
			'wp_user_id' => absint( $customer->wp_user_id ),
		);
		$journal = MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'succeeded', $result );
		if ( is_wp_error( $journal ) ) {
			MTAL_Customer_Identity_Operations::rollback_transaction();
			MTAL_Customer_Identity_Operations::update_operation( $operation_id, 'recovery_required', array(), $journal->get_error_code() );
			return $journal;
		}
		$commit = MTAL_Customer_Identity_Operations::commit_transaction();
		return is_wp_error( $commit ) ? $commit : true;
	}

	/**
	 * Create an immediately confirmed manual booking, independently of Woo.
	 *
	 * @return int|WP_Error New booking ID.
	 */
	public static function create_booking( $args ) {
		global $wpdb;
		if ( ! is_user_logged_in() || ! is_array( $args ) ) {
			return new WP_Error( 'mtal_manual_booking_forbidden', 'برای ثبت رزرو دستی باید وارد حساب مدیر شوید.' );
		}
		$suite_id = isset( $args['suite_id'] ) ? absint( $args['suite_id'] ) : 0;
		if ( ! $suite_id || ! self::manager_can_access_suite( $suite_id ) || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_manual_booking_suite_forbidden', 'اجازه ثبت رزرو برای این سوئیت را ندارید.' );
		}
		$agreed_total = isset( $args['agreed_total'] ) ? self::normalize_amount( $args['agreed_total'] ) : 0;
		if ( $agreed_total < 1 ) {
			return new WP_Error( 'mtal_manual_booking_total_invalid', 'مبلغ توافق‌شده را پس از توافق با مسافر به‌صورت دستی وارد کنید.' );
		}
		$phone = MTAL_Customer_Registry::normalize_phone( $args['phone'] ?? '' );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		$guests = isset( $args['guests'] ) ? absint( $args['guests'] ) : 0;
		if ( $guests < 1 || $guests > 65535 ) {
			return new WP_Error( 'mtal_manual_booking_guests_invalid', 'تعداد مسافران باید بین ۱ تا ۶۵۵۳۵ نفر باشد.' );
		}
		$check_in = MTAL_Persian_Calendar::normalize_booking_date( $args['check_in'] ?? '' );
		$check_out = MTAL_Persian_Calendar::normalize_booking_date( $args['check_out'] ?? '' );
		if ( ! $check_in || ! $check_out || $check_out['jdn'] <= $check_in['jdn'] ) {
			return new WP_Error( 'mtal_manual_booking_dates_invalid', 'تاریخ‌های رزرو دستی معتبر نیستند.' );
		}
		$check_in_value = self::canonical_jalali_date( $check_in );
		$check_out_value = self::canonical_jalali_date( $check_out );
		$notes = sanitize_textarea_field( $args['notes'] ?? '' );

		$lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$operation_locks = array();
			$identity_operation_id = isset( $args['identity_operation_id'] ) ? strtolower( sanitize_text_field( $args['identity_operation_id'] ) ) : '';
			if ( '' === $identity_operation_id ) {
				$identity_operation_id = MTAL_Customer_Identity_Operations::new_operation_id();
			}
			$operation = self::begin_record_creation_operation(
				$args['record_operation_id'] ?? '',
				'manual_booking_create',
				array(
					'suite_id' => $suite_id,
					'phone' => $phone,
					'first_name' => sanitize_text_field( $args['first_name'] ?? '' ),
					'last_name' => sanitize_text_field( $args['last_name'] ?? '' ),
					'check_in' => $check_in_value,
					'check_out' => $check_out_value,
					'guests' => $guests,
					'agreed_total' => $agreed_total,
					'notes' => $notes,
					'actor_user_id' => get_current_user_id(),
					'identity_operation_id' => $identity_operation_id,
				),
				$identity_operation_id
			);
			if ( is_wp_error( $operation ) ) {
				return $operation;
			}
			if ( ! $operation['created'] ) {
				return absint( $operation['record_id'] );
			}
			$record_operation_id = $operation['operation_id'];
			$operation_locks = $operation['locks'];

			$quote = MTAL_Booking_Pricing::calculate_stay_price(
				$suite_id,
				$check_in_value,
				$check_out_value,
				$guests,
				0,
				3,
				true,
				0,
				true,
				0,
				true
			);
			if ( is_wp_error( $quote ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'failed', array(), $quote->get_error_code() );
				return $quote;
			}


			$customer = MTAL_Customer_Registry::get_or_create_from_manager(
				$phone,
				$args['first_name'] ?? '',
				$args['last_name'] ?? '',
				get_current_user_id(),
$identity_operation_id
			);
			if ( is_wp_error( $customer ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'recovery_required', array(), $customer->get_error_code() );
				return $customer;
			}

			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( array( self::table_name(), MTAL_Customer_Identity_Operations::table_name(), MTAL_Customer_Registry::audit_table_name() ) );
			if ( is_wp_error( $transaction ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'recovery_required', array(), $transaction->get_error_code() );
				return $transaction;
			}
			$now = current_time( 'mysql', true );
			$inserted = $wpdb->insert(
				self::table_name(),
				array(
					'customer_id' => absint( $customer->id ),
					'suite_id' => $suite_id,
					'check_in' => $check_in_value,
					'check_out' => $check_out_value,
					'guests' => $guests,
					'quoted_total' => absint( $quote['totalPrice'] ),
					'agreed_total' => $agreed_total,
					'financial_status' => 'unpaid',
					'status' => 'confirmed',
					'record_operation_id' => $record_operation_id,
					'notes' => $notes,
					'created_by' => get_current_user_id(),
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%d','%d','%s','%s','%d','%d','%d','%s','%s','%s','%s','%d','%s','%s' )
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'recovery_required', array(), 'manual_booking_insert_failed' );
				return new WP_Error( 'mtal_manual_booking_save_failed', 'رزرو دستی ذخیره نشد؛ هویت و حساب معتبر مشتری حذف نشده‌اند و عملیات برای بررسی علامت‌گذاری شد.' );
			}
			$booking_id = absint( $wpdb->insert_id );
			$completed = self::complete_record_creation_operation(
				$record_operation_id,
				$customer,
				$booking_id,
				'booking_id',
				'manual_booking_created',
				array( 'booking_id' => $booking_id, 'suite_id' => $suite_id )
			);
			if ( is_wp_error( $completed ) ) {
				return $completed;
			}
			return $booking_id;
		} finally {
			if ( ! empty( $operation_locks ) ) {
				MTAL_Customer_Identity_Operations::release_locks( $operation_locks );
			}
			MTAL_Calendar_Lock::release_suite( $lock );
		}
	}


	/**
	 * Record a payment only after an explicit manager confirmation.
	 *
	 * @return int|WP_Error Payment ID.
	 */
	public static function record_payment( $booking_id, $amount, $method, $confirmed, $details = array() ) {
		global $wpdb;
		$booking_id = absint( $booking_id );
		$booking = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE id = %d LIMIT 1', $booking_id ) );
		if ( ! $booking || ! self::manager_can_access_suite( $booking->suite_id ) ) {
			return new WP_Error( 'mtal_manual_payment_forbidden', 'به این رزرو دسترسی ندارید.' );
		}
		if ( true !== $confirmed ) {
			return new WP_Error( 'mtal_manual_payment_confirmation_required', 'برای ثبت وجه دریافتی باید تأیید صریح مدیر انجام شود.' );
		}
		$amount = self::normalize_amount( $amount );
		if ( $amount < 1 || ! is_array( $details ) ) {
			return new WP_Error( 'mtal_manual_payment_amount_invalid', 'مبلغ پرداخت معتبر نیست.' );
		}
		$method = sanitize_key( $method );
		$allowed = apply_filters( 'mtal_manual_booking_payment_methods', array( 'cash', 'card_to_card', 'bank_transfer', 'online_gateway' ) );
		if ( ! in_array( $method, $allowed, true ) ) {
			return new WP_Error( 'mtal_manual_payment_method_invalid', 'روش پرداخت معتبر نیست.' );
		}
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::payments_table_name(),
			array(
				'booking_id' => $booking_id,
				'amount' => $amount,
				'method' => $method,
				'entry_type' => 'payment',
				'paid_at' => sanitize_text_field( $details['paid_at'] ?? $now ),
				'confirmed_by' => get_current_user_id(),
				'reference' => sanitize_text_field( $details['reference'] ?? '' ),
				'notes' => sanitize_textarea_field( $details['notes'] ?? '' ),
				'created_at' => $now,
			),
			array( '%d','%d','%s','%s','%s','%d','%s','%s','%s' )
		);
		if ( ! $wpdb->insert_id ) {
			return new WP_Error( 'mtal_manual_payment_save_failed', 'ثبت پرداخت انجام نشد.' );
		}
		self::refresh_financial_status( $booking_id );
		return absint( $wpdb->insert_id );
	}

	/**
	 * Record a refund only after an explicit manager confirmation.
	 *
	 * @return int|WP_Error Refund ledger ID.
	 */
	public static function record_refund( $booking_id, $amount, $method, $confirmed, $details = array() ) {
		global $wpdb;
		$booking_id = absint( $booking_id );
		$booking = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE id = %d LIMIT 1', $booking_id ) );
		if ( ! $booking || ! self::manager_can_access_suite( $booking->suite_id ) ) {
			return new WP_Error( 'mtal_manual_refund_forbidden', 'به این رزرو دسترسی ندارید.' );
		}
		if ( true !== $confirmed ) {
			return new WP_Error( 'mtal_manual_refund_confirmation_required', 'برای ثبت استرداد وجه باید تأیید صریح مدیر انجام شود.' );
		}
		$amount = self::normalize_amount( $amount );
		if ( $amount < 1 || ! is_array( $details ) ) {
			return new WP_Error( 'mtal_manual_refund_amount_invalid', 'مبلغ استرداد معتبر نیست.' );
		}
		$net_paid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(CASE WHEN entry_type = %s THEN amount ELSE -amount END),0) FROM ' . self::payments_table_name() . ' WHERE booking_id = %d', 'payment', $booking_id ) );
		if ( $amount > $net_paid ) {
			return new WP_Error( 'mtal_manual_refund_exceeds_paid', 'مبلغ استرداد نمی‌تواند از وجه خالص دریافت‌شده بیشتر باشد.' );
		}
		$method = sanitize_key( $method );
		$allowed = apply_filters( 'mtal_manual_booking_payment_methods', array( 'cash', 'card_to_card', 'bank_transfer', 'online_gateway' ) );
		if ( ! in_array( $method, $allowed, true ) ) {
			return new WP_Error( 'mtal_manual_refund_method_invalid', 'روش استرداد معتبر نیست.' );
		}
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::payments_table_name(),
			array(
				'booking_id' => $booking_id,
				'amount' => $amount,
				'method' => $method,
				'entry_type' => 'refund',
				'paid_at' => sanitize_text_field( $details['paid_at'] ?? $now ),
				'confirmed_by' => get_current_user_id(),
				'reference' => sanitize_text_field( $details['reference'] ?? '' ),
				'notes' => sanitize_textarea_field( $details['notes'] ?? '' ),
				'created_at' => $now,
			)
		);
		if ( ! $wpdb->insert_id ) {
			return new WP_Error( 'mtal_manual_refund_save_failed', 'ثبت استرداد وجه انجام نشد.' );
		}
		self::refresh_financial_status( $booking_id );
		return absint( $wpdb->insert_id );
	}

	public static function refresh_financial_status( $booking_id ) {
		global $wpdb;
		$booking_id = absint( $booking_id );
		$booking = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE id = %d LIMIT 1', $booking_id ) );
		if ( ! $booking ) {
			return false;
		}
		$paid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN entry_type = 'payment' THEN amount ELSE -amount END),0) FROM " . self::payments_table_name() . ' WHERE booking_id = %d', $booking_id ) );
		$refunded = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM " . self::payments_table_name() . " WHERE booking_id = %d AND entry_type = 'refund'", $booking_id ) );
		$gross_paid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM " . self::payments_table_name() . " WHERE booking_id = %d AND entry_type = 'payment'", $booking_id ) );
		$status = ( $gross_paid > 0 && $refunded >= $gross_paid && $paid <= 0 ) ? 'refunded' : ( $paid <= 0 ? 'unpaid' : ( $paid >= (int) $booking->agreed_total ? 'settled' : 'has_balance' ) );
		return false !== $wpdb->update(
			self::table_name(),
			array( 'financial_status' => $status, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $booking_id ),
			array( '%s','%s' ),
			array( '%d' )
		);
	}


	public static function get_history_for_manager( $history_id ) {
		global $wpdb;
		$history_id = absint( $history_id );
		if ( ! $history_id ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::history_table_name() . ' WHERE id = %d LIMIT 1', $history_id ) );
		return $row && self::manager_can_access_suite( $row->suite_id ) ? $row : null;
	}

	public static function render_history_edit_form( $history_id, $suite_options = '' ) {
		$record = self::get_history_for_manager( $history_id );
		if ( ! $record ) {
			echo '<div class="notice notice-warning"><p>این سابقه تاریخی پیدا نشد یا به آن دسترسی ندارید.</p></div>';
			return;
		}
		$suite_options = str_replace( 'value="' . absint( $record->suite_id ) . '">', 'value="' . absint( $record->suite_id ) . '" selected="selected">', $suite_options );
		$source_options = array(
			'jabameh' => 'جاباما',
			'jajiga' => 'جاجیگا',
			'otaghak' => 'اتاقک',
			'shab' => 'شب',
			'in_person' => 'حضوری',
			'telephone' => 'تلفنی',
			'website' => 'وب‌سایت',
			'other_company' => 'شرکت دیگر',
		);
		echo '<section class="mtal-manual-bookings-card mtal-manual-bookings-card--history-edit">';
		echo '<div class="mtal-manual-bookings-card__heading"><span class="mtal-manual-bookings-card__eyebrow">مدیریت سوابق اقامت</span><h2>ویرایش سابقه تاریخی #' . esc_html( $record->id ) . '</h2><p>برای اصلاح بازه اقامت، تاریخ ورود و خروج را از تقویم انتخاب کنید.</p></div>';
		echo '<form class="mtal-manual-bookings-form mtal-manual-bookings-form--history-edit" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-mtal-date-form="history-edit">';
		echo '<input type="hidden" name="action" value="mtal_update_stay_history"><input type="hidden" name="history_id" value="' . esc_attr( $record->id ) . '">';
		echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_management_page_url() ) . '">';
		wp_nonce_field( 'mtal_update_stay_history_' . absint( $record->id ) );
		echo '<p><label>سوئیت<br><select name="suite_id" class="regular-text" required>' . $suite_options . '</select></label></p>';
		$phone_readonly = current_user_can( 'manage_options' ) ? '' : ' readonly';
		echo '<p><label>شماره موبایل مشتری<br><input class="regular-text" name="phone" type="tel" inputmode="tel" value="' . esc_attr( $record->phone ) . '"' . $phone_readonly . ' required></label></p>';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<p><label>دلیل تغییر مالکیت (در صورت تغییر شماره)<br><textarea class="large-text" name="owner_change_reason" rows="2"></textarea></label></p>';
		} else {
			echo '<p><small>تغییر شماره و انتقال مالکیت سابقه فقط از مسیر کنترل‌شده مدیرکل امکان‌پذیر است.</small></p>';
		}
		echo '<p><label>نام<br><input class="regular-text" name="first_name" type="text" value="' . esc_attr( $record->customer_first_name ) . '"></label></p>';
		echo '<p><label>نام خانوادگی<br><input class="regular-text" name="last_name" type="text" value="' . esc_attr( $record->customer_last_name ) . '"></label></p>';
		echo '<div class="mtal-manual-date-picker" data-mtal-date-picker="history-edit" data-initial-check-in="' . esc_attr( $record->check_in ) . '" data-initial-check-out="' . esc_attr( $record->check_out ) . '">';
		echo '<input type="hidden" name="check_in" data-mtal-check-in value="' . esc_attr( $record->check_in ) . '"><input type="hidden" name="check_out" data-mtal-check-out value="' . esc_attr( $record->check_out ) . '">';
		$display_range = MTAL_Persian_Calendar::to_persian_digits( $record->check_in . ' تا ' . $record->check_out );
		echo '<p class="mtal-manual-date-picker__summary" data-mtal-date-summary>تاریخ‌های فعلی: ' . esc_html( $display_range ) . ' — برای اصلاح، بازه را از تقویم انتخاب کنید.</p>';
		echo '<div class="mtal-manual-date-picker__calendar" data-mtal-calendar-mount></div></div>';
		echo '<p><label>تعداد مسافران<br><input class="small-text" name="guests" type="number" min="1" max="65535" value="' . esc_attr( absint( $record->guests ) ) . '" required></label></p>';
		echo '<p><label>مبلغ نهایی تاریخی (تومان)<br><input class="regular-text mtal-price-input" name="historical_total" type="text" inputmode="numeric" autocomplete="off" value="' . esc_attr( number_format( absint( $record->historical_total ), 0, '', ',' ) ) . '" required></label></p>';
		echo '<p><label>منبع رزرو<br><select name="source" required>';
		foreach ( $source_options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $record->source, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label>یادداشت<br><textarea class="large-text" name="notes" rows="3">' . esc_textarea( $record->notes ) . '</textarea></label></p>';
		submit_button( 'ذخیره تغییرات سابقه', 'primary' );
		echo ' <a class="button" href="' . esc_url( self::get_management_page_url() ) . '">انصراف</a>';
		echo '</form></section>';
	}

	public static function update_history_record( $history_id, $args ) {
		global $wpdb;
		$record = self::get_history_for_manager( $history_id );
		if ( ! $record || ! is_array( $args ) ) {
			return new WP_Error( 'mtal_history_not_editable', 'این سابقه تاریخی برای ویرایش در دسترس نیست.' );
		}
		$suite_id = absint( $args['suite_id'] ?? 0 );
		if ( ! $suite_id || ! self::manager_can_access_suite( $suite_id ) || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_history_suite_forbidden', 'به سوئیت انتخابی دسترسی ندارید.' );
		}
		$phone = MTAL_Customer_Registry::normalize_phone( $args['phone'] ?? '' );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		$record_phone = MTAL_Customer_Registry::normalize_phone( $record->phone );
		if ( is_wp_error( $record_phone ) ) {
			return new WP_Error( 'mtal_history_existing_phone_invalid', 'شماره ثبت‌شده این سابقه معتبر نیست؛ بررسی مدیرکل لازم است.' );
		}
		if ( ! current_user_can( 'manage_options' ) && $phone !== $record_phone ) {
			MTAL_Customer_Registry::record_audit_event( 'history_owner_change_blocked', $record->customer_id, 0, 'blocked', array( 'history_id' => absint( $history_id ), 'reason' => 'manager_cannot_transfer_ownership' ) );
			return new WP_Error( 'mtal_history_owner_change_forbidden', 'مدیر اقامتگاه مجاز به تغییر شماره یا انتقال مالکیت سابقه نیست. برای اصلاح این مورد با مدیرکل هماهنگ کنید.' );
		}
		$owner_change_reason = sanitize_textarea_field( $args['owner_change_reason'] ?? '' );
		if ( current_user_can( 'manage_options' ) && $phone !== $record_phone && strlen( $owner_change_reason ) < 8 ) {
			return new WP_Error( 'mtal_history_owner_change_reason_required', 'برای تغییر مالکیت سابقه، دلیل روشن و حداقل ۸ نویسه وارد کنید.' );
		}
		$check_in = MTAL_Persian_Calendar::normalize_booking_date( $args['check_in'] ?? '' );
		$check_out = MTAL_Persian_Calendar::normalize_booking_date( $args['check_out'] ?? '' );
		if ( ! $check_in || ! $check_out || $check_out['jdn'] <= $check_in['jdn'] ) {
			return new WP_Error( 'mtal_history_dates_invalid', 'تاریخ‌های سابقه تاریخی معتبر نیستند.' );
		}
		$today = current_datetime();
		$today_jdn = MTAL_Persian_Calendar::gregorian_to_jdn( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), (int) $today->format( 'j' ) );
		if ( $check_out['jdn'] >= $today_jdn ) {
			return new WP_Error( 'mtal_history_must_be_past', 'سوابق تاریخی فقط برای اقامت‌هایی با تاریخ خروج گذشته قابل ثبت هستند.' );
		}
		$minimum_history_jdn = self::get_history_minimum_jdn();
		if ( $minimum_history_jdn && $check_in['jdn'] < $minimum_history_jdn ) {
			return new WP_Error( 'mtal_history_date_too_old', 'ثبت یا ویرایش سابقه تاریخی فقط برای ده سال شمسی اخیر امکان‌پذیر است.' );
		}
		$overlap_id = self::find_history_overlap( $suite_id, $check_in, $check_out, $history_id );
		if ( $overlap_id ) {
			return new WP_Error( 'mtal_history_overlap', 'این بازه با سابقه تاریخی دیگری در همین سوئیت تداخل دارد (شناسه سابقه: ' . $overlap_id . ').' );
		}
		$guests = absint( $args['guests'] ?? 0 );
		if ( $guests < 1 || $guests > 65535 ) {
			return new WP_Error( 'mtal_history_guests_invalid', 'تعداد مسافران باید بین ۱ تا ۶۵۵۳۵ نفر باشد.' );
		}
		$total_raw = trim( (string) ( $args['historical_total'] ?? '' ) );
		if ( '' === $total_raw ) {
			return new WP_Error( 'mtal_history_amount_invalid', 'مبلغ تاریخی را وارد کنید؛ مبلغ صفر نیز قابل ثبت است.' );
		}
		$total = self::normalize_amount( $total_raw );
		$source = sanitize_key( $args['source'] ?? '' );
		$sources = apply_filters( 'mtal_stay_history_sources', array( 'jabameh', 'jajiga', 'otaghak', 'shab', 'in_person', 'website', 'telephone', 'other_company' ) );
		if ( ! in_array( $source, $sources, true ) ) {
			return new WP_Error( 'mtal_history_source_invalid', 'منبع سابقه معتبر نیست.' );
		}
		$check_in_value = self::canonical_jalali_date( $check_in );
		$check_out_value = self::canonical_jalali_date( $check_out );
		$previous_customer = MTAL_Customer_Registry::get_by_phone( $record->phone );
		$previous_user_id = is_object( $previous_customer ) ? absint( $previous_customer->wp_user_id ) : 0;
		$customer = MTAL_Customer_Registry::get_or_create_from_manager(
			$phone,
			$args['first_name'] ?? '',
			$args['last_name'] ?? '',
			get_current_user_id()
		);
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		$updated = $wpdb->update(
			self::history_table_name(),
			array(
				'customer_id' => absint( $customer->id ),
				'customer_first_name' => sanitize_text_field( $args['first_name'] ?? $customer->first_name ),
				'customer_last_name' => sanitize_text_field( $args['last_name'] ?? $customer->last_name ),
				'phone' => $phone,
				'suite_id' => $suite_id,
				'check_in' => $check_in_value,
				'check_out' => $check_out_value,
				'guests' => $guests,
				'historical_total' => $total,
				'source' => $source,
				'notes' => sanitize_textarea_field( $args['notes'] ?? '' ),
			),
			array( 'id' => absint( $history_id ) ),
			array( '%d','%s','%s','%s','%d','%s','%s','%d','%d','%s','%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			MTAL_Customer_Registry::record_audit_event( 'historical_record_update_failed', $record->customer_id, 0, 'failed', array( 'history_id' => absint( $history_id ), 'reason' => 'history_update_failed' ) );
			return new WP_Error( 'mtal_history_update_failed', 'ذخیره تغییرات سابقه تاریخی انجام نشد.' );
		}
		MTAL_Customer_Registry::record_audit_event(
			$phone !== $record_phone ? 'history_owner_transferred' : 'historical_record_updated',
			$customer->id,
			$customer->wp_user_id,
			'success',
			array(
				'history_id' => absint( $history_id ),
				'suite_id' => $suite_id,
				'previous_customer_id' => absint( $record->customer_id ),
				'previous_user_id' => $previous_user_id,
				'new_customer_id' => absint( $customer->id ),
				'reason' => $phone !== $record_phone ? $owner_change_reason : '',
			)
		);
		return true;
	}

	public static function delete_history_record( $history_id ) {
		global $wpdb;
		$record = self::get_history_for_manager( $history_id );
		if ( ! $record ) {
			return new WP_Error( 'mtal_history_not_deletable', 'این سابقه تاریخی پیدا نشد یا به آن دسترسی ندارید.' );
		}
		$deleted = $wpdb->delete( self::history_table_name(), array( 'id' => absint( $history_id ) ), array( '%d' ) );
		if ( false === $deleted || 0 === $deleted ) {
			return new WP_Error( 'mtal_history_delete_failed', 'حذف سابقه تاریخی انجام نشد.' );
		}
		$customer = class_exists( 'MTAL_Customer_Registry' ) ? MTAL_Customer_Registry::get_by_phone( $record->phone ) : false;
		MTAL_Customer_Registry::record_audit_event( 'historical_record_deleted', $record->customer_id, is_object( $customer ) ? $customer->wp_user_id : 0, 'success', array( 'history_id' => absint( $history_id ), 'suite_id' => absint( $record->suite_id ) ) );
		return true;
	}

	/**
	 * Save a past stay as a frozen historical amount. No pricing engine,
	 * calendar, lifecycle, SMS, WooCommerce or review hooks are involved.
	 *
	 * @return int|WP_Error History record ID.
	 */
	public static function create_history_record( $args ) {
		global $wpdb;
		if ( ! is_user_logged_in() || ! is_array( $args ) ) {
			return new WP_Error( 'mtal_history_forbidden', 'برای ثبت سابقه باید وارد حساب مدیر شوید.' );
		}
		$suite_id = absint( $args['suite_id'] ?? 0 );
		if ( ! $suite_id || ! self::manager_can_access_suite( $suite_id ) || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return new WP_Error( 'mtal_history_suite_forbidden', 'اجازه ثبت سابقه برای این سوئیت را ندارید.' );
		}
		$phone = MTAL_Customer_Registry::normalize_phone( $args['phone'] ?? '' );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		$check_in = MTAL_Persian_Calendar::normalize_booking_date( $args['check_in'] ?? '' );
		$check_out = MTAL_Persian_Calendar::normalize_booking_date( $args['check_out'] ?? '' );
		if ( ! $check_in || ! $check_out || $check_out['jdn'] <= $check_in['jdn'] ) {
			return new WP_Error( 'mtal_history_dates_invalid', 'تاریخ‌های سابقه تاریخی معتبر نیستند.' );
		}
		$today = current_datetime();
		$today_jdn = MTAL_Persian_Calendar::gregorian_to_jdn( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), (int) $today->format( 'j' ) );
		if ( $check_out['jdn'] >= $today_jdn ) {
			return new WP_Error( 'mtal_history_must_be_past', 'سوابق تاریخی فقط برای اقامت‌هایی با تاریخ خروج گذشته قابل ثبت هستند.' );
		}
		$minimum_history_jdn = self::get_history_minimum_jdn();
		if ( $minimum_history_jdn && $check_in['jdn'] < $minimum_history_jdn ) {
			return new WP_Error( 'mtal_history_date_too_old', 'ثبت یا ویرایش سابقه تاریخی فقط برای ده سال شمسی اخیر امکان‌پذیر است.' );
		}
		$guests = absint( $args['guests'] ?? 1 );
		if ( $guests < 1 || $guests > 65535 ) {
			return new WP_Error( 'mtal_history_guests_invalid', 'تعداد مسافران باید بین ۱ تا ۶۵۵۳۵ نفر باشد.' );
		}
		$total_raw = trim( (string) ( $args['historical_total'] ?? '' ) );
		if ( '' === $total_raw ) {
			return new WP_Error( 'mtal_history_amount_invalid', 'مبلغ تاریخی را وارد کنید؛ مبلغ صفر نیز قابل ثبت است.' );
		}
		$total = self::normalize_amount( $total_raw );
		$source = sanitize_key( $args['source'] ?? 'in_person' );
		$sources = apply_filters( 'mtal_stay_history_sources', array( 'jabameh', 'jajiga', 'otaghak', 'shab', 'in_person', 'website', 'telephone', 'other_company' ) );
		if ( ! in_array( $source, $sources, true ) ) {
			return new WP_Error( 'mtal_history_source_invalid', 'منبع سابقه معتبر نیست.' );
		}
		$check_in_value = self::canonical_jalali_date( $check_in );
		$check_out_value = self::canonical_jalali_date( $check_out );
		$first_name = sanitize_text_field( $args['first_name'] ?? '' );
		$last_name = sanitize_text_field( $args['last_name'] ?? '' );
		$notes = sanitize_textarea_field( $args['notes'] ?? '' );

		$lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$operation_locks = array();
			$identity_operation_id = isset( $args['identity_operation_id'] ) ? strtolower( sanitize_text_field( $args['identity_operation_id'] ) ) : '';
			if ( '' === $identity_operation_id ) {
				$identity_operation_id = MTAL_Customer_Identity_Operations::new_operation_id();
			}
			$operation = self::begin_record_creation_operation(
				$args['record_operation_id'] ?? '',
				'historical_record_create',
				array(
					'suite_id' => $suite_id,
					'phone' => $phone,
					'first_name' => $first_name,
					'last_name' => $last_name,
					'check_in' => $check_in_value,
					'check_out' => $check_out_value,
					'guests' => $guests,
					'historical_total' => $total,
					'source' => $source,
					'notes' => $notes,
					'actor_user_id' => get_current_user_id(),
					'identity_operation_id' => $identity_operation_id,
				),
				$identity_operation_id
			);
			if ( is_wp_error( $operation ) ) {
				return $operation;
			}
			if ( ! $operation['created'] ) {
				return absint( $operation['record_id'] );
			}
			$record_operation_id = $operation['operation_id'];
			$operation_locks = $operation['locks'];

			$overlap_id = self::find_history_overlap( $suite_id, $check_in, $check_out );
			if ( $overlap_id ) {
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'failed', array(), 'history_overlap' );
				return new WP_Error( 'mtal_history_overlap', 'این بازه با سابقه تاریخی دیگری در همین سوئیت تداخل دارد (شناسه سابقه: ' . $overlap_id . ').' );
			}

			$customer = MTAL_Customer_Registry::get_or_create_from_manager(
				$phone,
				$first_name,
				$last_name,
				get_current_user_id(),
$identity_operation_id
			);
			if ( is_wp_error( $customer ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'recovery_required', array(), $customer->get_error_code() );
				return $customer;
			}

			$transaction = MTAL_Customer_Identity_Operations::begin_transaction( array( self::history_table_name(), MTAL_Customer_Identity_Operations::table_name(), MTAL_Customer_Registry::audit_table_name() ) );
			if ( is_wp_error( $transaction ) ) {
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'recovery_required', array(), $transaction->get_error_code() );
				return $transaction;
			}
			$now = current_time( 'mysql', true );
			$inserted = $wpdb->insert(
				self::history_table_name(),
				array(
					'customer_id' => absint( $customer->id ),
					'customer_first_name' => '' !== $first_name ? $first_name : sanitize_text_field( $customer->first_name ),
					'customer_last_name' => '' !== $last_name ? $last_name : sanitize_text_field( $customer->last_name ),
					'phone' => $phone,
					'record_operation_id' => $record_operation_id,
					'suite_id' => $suite_id,
					'check_in' => $check_in_value,
					'check_out' => $check_out_value,
					'guests' => $guests,
					'historical_total' => $total,
					'source' => $source,
					'notes' => $notes,
					'created_by' => get_current_user_id(),
					'created_at' => $now,
				)
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				MTAL_Customer_Identity_Operations::rollback_transaction();
				MTAL_Customer_Identity_Operations::update_operation( $record_operation_id, 'recovery_required', array(), 'history_insert_failed' );
				return new WP_Error( 'mtal_history_save_failed', 'ثبت سابقه تاریخی انجام نشد؛ هویت و حساب معتبر مشتری حذف نشده‌اند و عملیات برای بررسی علامت‌گذاری شد.' );
			}
			$history_id = absint( $wpdb->insert_id );
			$completed = self::complete_record_creation_operation(
				$record_operation_id,
				$customer,
				$history_id,
				'history_id',
				'historical_record_created',
				array( 'history_id' => $history_id, 'suite_id' => $suite_id )
			);
			if ( is_wp_error( $completed ) ) {
				return $completed;
			}
			return $history_id;
		} finally {
			if ( ! empty( $operation_locks ) ) {
				MTAL_Customer_Identity_Operations::release_locks( $operation_locks );
			}
			MTAL_Calendar_Lock::release_suite( $lock );
		}
	}


	/**
	 * Query staff-visible manual bookings or historical stays using the same
	 * suite permissions and shared search filters as the WooCommerce list.
	 *
	 * @return object { records, total, max_num_pages }
	 */
	public static function get_manager_records( $source, $suite_filter_id = 0, $search = '', $status = 'all', $page = 1, $limit = 20 ) {
		global $wpdb;
		$source = sanitize_key( $source );
		if ( ! in_array( $source, array( 'manual', 'history' ), true ) || ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() || ! class_exists( 'MTAL_Customer_Registry' ) ) {
			return (object) array( 'records' => array(), 'total' => 0, 'max_num_pages' => 1 );
		}
		$suite_ids = self::get_manageable_suite_ids();
		$suite_filter_id = absint( $suite_filter_id );
		if ( $suite_filter_id ) {
			if ( ! in_array( $suite_filter_id, $suite_ids, true ) || ! self::manager_can_access_suite( $suite_filter_id ) ) {
				return (object) array( 'records' => array(), 'total' => 0, 'max_num_pages' => 1 );
			}
			$suite_ids = array( $suite_filter_id );
		}
		if ( empty( $suite_ids ) ) {
			return (object) array( 'records' => array(), 'total' => 0, 'max_num_pages' => 1 );
		}
		$table = 'manual' === $source ? self::table_name() : self::history_table_name();
		$customer_table = MTAL_Customer_Registry::table_name();
		$fields = 'manual' === $source
			? 'b.id, b.customer_id, b.suite_id, b.check_in, b.check_out, b.guests, b.agreed_total AS total_amount, b.financial_status, b.status, b.wc_order_id, b.notes, b.created_at, c.phone, c.first_name, c.last_name'
			: 'b.id, b.customer_id, b.suite_id, b.check_in, b.check_out, b.guests, b.historical_total AS total_amount, b.source, b.notes, b.created_at, c.phone, c.first_name, c.last_name';
		$placeholders = implode( ',', array_fill( 0, count( $suite_ids ), '%d' ) );
		$where = array( 'b.suite_id IN (' . $placeholders . ')' );
		$args = array_map( 'absint', $suite_ids );
		if ( 'manual' === $source && in_array( $status, array( 'confirmed', 'cancelled' ), true ) ) {
			$where[] = 'b.status = %s';
			$args[] = $status;
		}
		$search = sanitize_text_field( (string) $search );
		$search = strtr( $search, array( '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9' ) );
		if ( '' !== trim( $search ) ) {
			$like = '%' . $wpdb->esc_like( trim( $search ) ) . '%';
			$reference_prefix = 'manual' === $source ? 'MAN' : 'HIS';
			$reference_id = 0;
			if ( preg_match( '/^' . $reference_prefix . '-0*(\\d+)$/i', trim( $search ), $reference_match ) ) {
				$reference_id = absint( $reference_match[1] );
			}
			$where[] = '(c.phone LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR b.check_in LIKE %s OR b.check_out LIKE %s OR CAST(b.id AS CHAR) LIKE %s OR b.id = %d)';
			array_push( $args, $like, $like, $like, $like, $like, $like, $reference_id );
		}
		$where_sql = implode( ' AND ', $where );
		$count_sql = $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $table . ' b LEFT JOIN ' . $customer_table . ' c ON c.id = b.customer_id WHERE ' . $where_sql, $args );
		$total = absint( $wpdb->get_var( $count_sql ) );
		$page = max( 1, absint( $page ) );
		$limit = max( 1, min( 100, absint( $limit ) ) );
		$query_args = array_merge( $args, array( $limit, ( $page - 1 ) * $limit ) );
		$sql = $wpdb->prepare( 'SELECT ' . $fields . ' FROM ' . $table . ' b LEFT JOIN ' . $customer_table . ' c ON c.id = b.customer_id WHERE ' . $where_sql . ' ORDER BY b.created_at DESC, b.id DESC LIMIT %d OFFSET %d', $query_args );
		$records = $wpdb->get_results( $sql );
		return (object) array( 'records' => is_array( $records ) ? $records : array(), 'total' => $total, 'max_num_pages' => max( 1, (int) ceil( $total / $limit ) ) );
	}

	/**
	 * Return manual and historical stays only for the customer profile linked to
	 * the currently authenticated WordPress user; manager-created profiles are
	 * valid canonical records without provider verification metadata.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array
	 */
	public static function get_linked_user_stays( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		$empty = array(
			'profile_id' => 0,
			'manual_bookings' => array(),
			'historical_records' => array(),
		);
		if ( ! is_user_logged_in() || ! $user_id || get_current_user_id() !== $user_id || ! class_exists( 'MTAL_Customer_Registry' ) ) {
			return $empty;
		}
		$customer = MTAL_Customer_Registry::get_by_user_id( $user_id );
		// A manager-created profile is canonical once linked to this exact authenticated user;
		// provider verification metadata is not required for staff-entered customer identity.
		if ( ! is_object( $customer ) || absint( $customer->wp_user_id ) !== $user_id || ( empty( $customer->phone_verified_at ) && 'manager' !== (string) $customer->created_via ) ) {
			return $empty;
		}
		if ( ! get_userdata( $user_id ) ) {
			return $empty;
		}
		$customer_id = absint( $customer->id );
		if ( ! $customer_id ) {
			return $empty;
		}
		$manual = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, customer_id, suite_id, check_in, check_out, guests, agreed_total, financial_status, status, created_at FROM ' . self::table_name() . ' WHERE customer_id = %d ORDER BY check_in DESC, id DESC',
				$customer_id
			)
		);
		$history = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, customer_id, suite_id, check_in, check_out, guests, historical_total, source, created_at FROM ' . self::history_table_name() . ' WHERE customer_id = %d ORDER BY check_in DESC, id DESC',
				$customer_id
			)
		);
		return array(
			'profile_id' => $customer_id,
			'manual_bookings' => is_array( $manual ) ? $manual : array(),
			'historical_records' => is_array( $history ) ? $history : array(),
		);
	}

	public static function get_customer_history( $customer_id, $suite_id = 0 ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		$suite_id = absint( $suite_id );
		if ( ! $customer_id ) {
			return array();
		}
		$where = 'customer_id = %d';
		$args = array( $customer_id );
		if ( $suite_id ) {
			if ( ! self::manager_can_access_suite( $suite_id ) ) {
				return array();
			}
			$where .= ' AND suite_id = %d';
			$args[] = $suite_id;
		} elseif ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$manual_bookings = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE ' . $where . ' ORDER BY check_in DESC', $args ) );
		$history_where = 'customer_id = %d';
		$history_args = array( $customer_id );
		if ( $suite_id ) {
			$history_where .= ' AND suite_id = %d';
			$history_args[] = $suite_id;
		}
		$historical_records = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::history_table_name() . ' WHERE ' . $history_where . ' ORDER BY check_in DESC', $history_args ) );
		return array(
			'manual_bookings' => is_array( $manual_bookings ) ? $manual_bookings : array(),
			'historical_records' => is_array( $historical_records ) ? $historical_records : array(),
		);
	}
}

MTAL_Manual_Booking_Repository::init();
