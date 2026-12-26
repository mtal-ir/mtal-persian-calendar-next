<?php
/**
 * Admin list screen for MTAL suite entities.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Suite_Admin {

	const PAGE_SLUG = 'mtal-suite-management';
	const CONTENT_PAGE_SLUG = 'mtal-suite-content';
	const CALENDAR_PAGE_SLUG = 'mtal-suite-calendar';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_calendar_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_suite_form_assets' ) );
		add_action( 'admin_enqueue_scripts', array( 'MTAL_My_Account_Suites', 'enqueue_admin_assets' ), 30 );
		add_action( 'admin_post_mtal_save_suite', array( __CLASS__, 'handle_save_suite' ) );
		add_action( 'admin_post_mtal_toggle_suite_hidden', array( __CLASS__, 'handle_toggle_hidden' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_dashboard_calendar_assets' ), 40 );
		add_action( 'wp_ajax_mtal_load_dashboard_suite_calendar', array( __CLASS__, 'ajax_load_dashboard_suite_calendar' ) );
	}

	public static function register_menu() {
		add_submenu_page(
			'mtal-booking',
			'عیب‌یابی MTAL',
			'عیب‌یابی و گزارش‌ها',
			'manage_options',
			'mtal-diagnostics',
			array( __CLASS__, 'render_diagnostics_page' )
		);

		$can_manage_bookings = class_exists( 'MTAL_Booking_Admin' )
			&& MTAL_Booking_Admin::current_user_can_manage_bookings();

		if ( $can_manage_bookings ) {
			add_submenu_page(
				'mtal-booking',
				'مدیریت سوئیت‌ها',
				'مدیریت سوئیت‌ها',
				'read',
				self::PAGE_SLUG,
				array( __CLASS__, 'render_page' )
			);

			// Hidden screen: each suite links directly to its own calendar manager.
			add_submenu_page(
				'',
				'مدیریت تقویم سوئیت',
				'',
				'read',
				self::CALENDAR_PAGE_SLUG,
				array( __CLASS__, 'render_calendar_page' )
			);
		}

		// Content editing is deliberately independent from operational booking
		// access: a site administrator may have the dedicated content capability
		// even when a hosting integration filters manage_options.
		if (
			current_user_can( MTAL_Suite_Registry::CONTENT_CAPABILITY ) &&
			class_exists( 'MTAL_Suite_Source_Settings' ) &&
			'native' === MTAL_Suite_Source_Settings::get_mode()
		) {
			$page_hook = add_submenu_page(
				'mtal-booking',
				'محتوای سوئیت‌ها',
				'محتوای سوئیت‌ها',
				MTAL_Suite_Registry::CONTENT_CAPABILITY,
				self::CONTENT_PAGE_SLUG,
				array( __CLASS__, 'render_native_content_redirect_fallback' )
			);

			// Redirect on the screen's load hook, before WordPress sends admin HTML.
			if ( $page_hook ) {
				add_action( 'load-' . $page_hook, array( __CLASS__, 'handle_native_content_redirect' ) );
			}
		}
	}

	/**
	 * Redirect before the admin screen starts rendering its HTML.
	 *
	 * The page callback runs too late for a reliable header redirect; the
	 * dynamic load-{hook_suffix} action is fired before the admin header.
	 */
	public static function handle_native_content_redirect() {
		if (
			! current_user_can( MTAL_Suite_Registry::CONTENT_CAPABILITY ) ||
			! class_exists( 'MTAL_Suite_Source_Settings' ) ||
			'native' !== MTAL_Suite_Source_Settings::get_mode()
		) {
			wp_die( esc_html__( 'شما اجازه مدیریت محتوای سوئیت‌ها را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . MTAL_Suite_Registry::POST_TYPE ) );
		exit;
	}

	/**
	 * Keep a useful fallback if WordPress ever invokes the page callback
	 * without the expected load hook.
	 */
	public static function render_native_content_redirect_fallback() {
		if (
			! current_user_can( MTAL_Suite_Registry::CONTENT_CAPABILITY ) ||
			! class_exists( 'MTAL_Suite_Source_Settings' ) ||
			'native' !== MTAL_Suite_Source_Settings::get_mode()
		) {
			wp_die( esc_html__( 'شما اجازه مدیریت محتوای سوئیت‌ها را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$editor_url = admin_url( 'edit.php?post_type=' . MTAL_Suite_Registry::POST_TYPE );
		echo '<div class="wrap"><h1>' . esc_html__( 'محتوای سوئیت‌ها', 'mtal-persian-calendar' ) . '</h1>';
		echo '<p>' . esc_html__( 'برای مدیریت محتوای سوئیت‌ها از ویرایشگر استاندارد وردپرس استفاده کنید.', 'mtal-persian-calendar' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $editor_url ) . '">' . esc_html__( 'باز کردن فهرست محتوای سوئیت‌ها', 'mtal-persian-calendar' ) . '</a></p></div>';
	}

	/**
	 * Load the WordPress media picker only on the suite management screen.
	 */
	public static function enqueue_suite_form_assets( $hook_suffix ) {
		$is_admin_form = isset( $_GET['page'] ) && in_array( sanitize_key( wp_unslash( $_GET['page'] ) ), array( self::PAGE_SLUG, 'mtal-section-suites' ), true );
		$is_account_form = isset( $_GET['mtal_suite_action'] ) && 'edit' === sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) );
		if ( ! $is_admin_form && ! $is_account_form ) {
			return;
		}

		$action = $is_account_form ? 'edit' : ( isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '' );
		if ( ! in_array( $action, array( 'add', 'edit' ), true ) ) {
			return;
		}

		if ( current_user_can( 'manage_options' ) ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'jquery' );
		wp_add_inline_script(
			'jquery',
			<<<'JS'
(function($){$(function(){
var frame;
$('#mtal-suite-select-image').on('click',function(e){e.preventDefault();if(frame){frame.open();return;}frame=wp.media({title:'انتخاب تصویر سوئیت',button:{text:'استفاده از تصویر'},multiple:false,library:{type:'image'}});frame.on('select',function(){var item=frame.state().get('selection').first().toJSON();$('#mtal-suite-image-id').val(item.id);$('#mtal-suite-image-preview').empty().append($('<img>',{src:item.url,alt:'',css:{maxWidth:'180px',height:'auto'}}));$('#mtal-suite-remove-image').prop('hidden',false);});frame.open();});
$('#mtal-suite-remove-image').on('click',function(e){e.preventDefault();$('#mtal-suite-image-id').val('0');$('#mtal-suite-image-preview').empty();$(this).prop('hidden',true);});
function asciiDigits(value){var fa='۰۱۲۳۴۵۶۷۸۹',ar='٠١٢٣٤٥٦٧٨٩';return String(value).replace(/[۰-۹٠-٩]/g,function(char){var index=fa.indexOf(char);if(index<0){index=ar.indexOf(char);}return index<0?char:String(index);});}
function toPersianDigits(value){return String(value).replace(/\d/g,function(digit){return '۰۱۲۳۴۵۶۷۸۹'[Number(digit)];});}
function countDigits(value){return (String(value).match(/[0-9۰-۹]/g)||[]).length;}
function formatPrice(value){var digits=asciiDigits(value).replace(/[^0-9]/g,'');return toPersianDigits(digits.replace(/\B(?=(\d{3})+(?!\d))/g,','));}
$('.mtal-price-input').each(function(){this.value=formatPrice(this.value);}).on('input',function(){var start=this.selectionStart;var before=this.value;var digitsBefore=countDigits(before.slice(0,start));this.value=formatPrice(before);var pos=0,count=0;while(pos<this.value.length&&count<digitsBefore){if(/[0-9۰-۹]/.test(this.value.charAt(pos)))count++;pos++;}this.setSelectionRange(pos,pos);});
$('form').on('submit',function(){$('.mtal-price-input').each(function(){this.value=asciiDigits(this.value).replace(/[^0-9]/g,'');});});
var $managerPicker=$('#mtal-suite-manager-picker');
var $managerSelected=$('.mtal-suite-manager-selected');
if($managerPicker.length&&$managerSelected.length){
function refreshManagerOptions(){
var selectedIds=[];
$managerSelected.find('.mtal-suite-manager-chip').each(function(){selectedIds.push(String($(this).data('manager-id')));});
$managerPicker.find('option').each(function(){if(this.value){$(this).prop('disabled',selectedIds.indexOf(String(this.value))!==-1);}});
}
$managerPicker.on('change',function(){
var id=String(this.value);
if(!id){return;}
var $option=$(this).find('option:selected');
var label=$option.text();
var $chip=$('<span>',{class:'mtal-suite-manager-chip','data-manager-id':id}).css({display:'inline-flex',alignItems:'center',gap:'8px',padding:'6px 10px',border:'1px solid #c3d0a8',borderRadius:'20px',background:'#f4f7ed'});
$chip.append($('<span>').text(label));
$chip.append($('<input>',{type:'hidden',name:'suite_manager_ids[]',value:id}));
$chip.append($('<button>',{type:'button',class:'mtal-suite-manager-remove','aria-label':'حذف '+label,title:'حذف مدیر',text:'×'}).css({border:0,background:'transparent',color:'#a12622',cursor:'pointer',fontSize:'18px',lineHeight:1,padding:0}));
$managerSelected.append($chip);
this.value='';
refreshManagerOptions();
});
$managerSelected.on('click','.mtal-suite-manager-remove',function(){
$(this).closest('.mtal-suite-manager-chip').remove();
refreshManagerOptions();
});
refreshManagerOptions();
}
});})(jQuery);
JS
		);
	}

	/** Securely hide or restore a suite without changing its operational data. */
	public static function handle_toggle_hidden() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( 'شما اجازه انجام این عملیات را ندارید.', '', array( 'response' => 403 ) );
		}
		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		$mode = isset( $_POST['hidden_mode'] ) ? sanitize_key( wp_unslash( $_POST['hidden_mode'] ) ) : '';
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) || ! in_array( $mode, array( 'hide', 'restore' ), true ) ) {
			wp_die( 'درخواست معتبر نیست.', '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'mtal_suite_hidden_' . $suite_id . '_' . $mode );
		if ( ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( 'شما اجازه مدیریت این سوئیت را ندارید.', '', array( 'response' => 403 ) );
		}
		if ( 'hide' === $mode ) {
			if ( ! MTAL_Suite_Registry::can_hide( $suite_id ) ) {
				wp_die( 'این سوئیت در وضعیت فعلی قابل پنهان‌سازی نیست.', '', array( 'response' => 409 ) );
			}
			update_post_meta( $suite_id, MTAL_Suite_Registry::META_HIDDEN, '1' );
		} else {
			delete_post_meta( $suite_id, MTAL_Suite_Registry::META_HIDDEN );
		}
		$redirect = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : '';
		if ( ! $redirect || 0 !== strpos( $redirect, home_url( '/' ) ) ) {
			$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Save a new or existing independent MTAL suite.
	 */
	public static function handle_save_suite() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه انجام این عملیات را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'mtal_save_suite', 'mtal_suite_nonce' );

		if ( ! class_exists( 'MTAL_Suite_Registry' ) || ! class_exists( 'MTAL_Suite_Source_Settings' ) ) {
			wp_die( esc_html__( 'مدل سوئیت‌ها یا تنظیمات منبع MTAL در دسترس نیست.', 'mtal-persian-calendar' ) );
		}
		if ( 'configured' !== MTAL_Suite_Source_Settings::get_setup_status()['status'] ) {
			wp_die( 'ابتدا راه‌اندازی MTAL را از بخش منبع سوئیت‌ها تکمیل کنید.', '', array( 'response' => 409 ) );
		}

		$source_mode = MTAL_Suite_Source_Settings::get_mode();
		$configured_source_type = MTAL_Suite_Source_Settings::get_source_post_type();
		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		if ( ! $suite_id && ! current_user_can( 'manage_options' ) ) {
			wp_die( 'ایجاد سوئیت جدید فقط توسط مدیر کل سایت امکان‌پذیر است.', '', array( 'response' => 403 ) );
		}
		if ( ! $suite_id && MTAL_Suite_Registry::get_unlinked_suite_id() ) {
			wp_die( 'یک سوئیت مستقلِ بدون اتصال از قبل وجود دارد. لطفاً همان سوئیت را ویرایش کنید یا ابتدا آن را به نوشته منبع متصل کنید.', 'امکان افزودن سوئیت جدید وجود ندارد', array( 'response' => 409 ) );
		}
		$title = isset( $_POST['suite_title'] )
			? sanitize_text_field( wp_unslash( $_POST['suite_title'] ) )
			: ( $suite_id ? get_the_title( $suite_id ) : '' );
		$status = isset( $_POST['suite_status'] ) ? sanitize_key( wp_unslash( $_POST['suite_status'] ) ) : 'draft';
		$is_image_admin = current_user_can( 'manage_options' );
		$image_id = $is_image_admin && isset( $_POST['suite_image_id'] ) ? absint( $_POST['suite_image_id'] ) : 0;
		$source_post_id = isset( $_POST['source_post_id'] ) ? absint( $_POST['source_post_id'] ) : 0;
		$max_capacity = isset( $_POST['suite_max_capacity'] ) ? absint( $_POST['suite_max_capacity'] ) : 5;
		$max_capacity = max( 1, min( 50, $max_capacity ) );
		$base_capacity = isset( $_POST['suite_base_capacity'] ) ? absint( $_POST['suite_base_capacity'] ) : 2;
		$base_capacity = max( 1, min( $max_capacity, $base_capacity ) );
		$regular_price = isset( $_POST['suite_regular_price'] ) ? absint( str_replace( ',', '', wp_unslash( $_POST['suite_regular_price'] ) ) ) : 0;
		$weekend_price = isset( $_POST['suite_weekend_price'] ) ? absint( str_replace( ',', '', wp_unslash( $_POST['suite_weekend_price'] ) ) ) : 0;
		$extra_guest_price = isset( $_POST['suite_extra_guest_price'] ) ? absint( str_replace( ',', '', wp_unslash( $_POST['suite_extra_guest_price'] ) ) ) : 0;

		if ( '' === $title ) {
			wp_die( esc_html__( 'عنوان سوئیت الزامی است.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}
		if ( ! in_array( $status, array( 'publish', 'draft' ), true ) ) {
			$status = 'draft';
		}
		if ( $image_id && ( 'attachment' !== get_post_type( $image_id ) || ! wp_attachment_is_image( $image_id ) ) ) {
			wp_die( esc_html__( 'تصویر انتخاب‌شده معتبر نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}

		if ( $suite_id && ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			wp_die( esc_html__( 'شناسه سوئیت معتبر نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 404 ) );
		}
		if ( $suite_id && ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( esc_html__( 'شما اجازه ویرایش این سوئیت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		// Accommodation managers may edit suite operations, but never its featured image.
		if ( ! $is_image_admin && $suite_id ) {
			$image_id = absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_IMAGE_OVERRIDE, true ) );
		}
		if ( ! $suite_id && ! current_user_can( 'publish_posts' ) && 'publish' === $status ) {
			wp_die( esc_html__( 'شما اجازه انتشار سوئیت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$source_post = null;
		if ( $source_post_id ) {
			if ( 'external' !== $source_mode || ! $configured_source_type ) {
				wp_die( 'در حالت مستقل MTAL اتصال به نوشته منبع خارجی امکان‌پذیر نیست.', '', array( 'response' => 400 ) );
			}
			$source_post = get_post( $source_post_id );
			if ( ! $source_post || $configured_source_type !== $source_post->post_type || in_array( $source_post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				wp_die( esc_html__( 'نوشته منبع انتخاب‌شده معتبر نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
			}
			$linked_suite_id = MTAL_Suite_Registry::get_suite_by_source( $source_post_id, $configured_source_type );
			if ( $linked_suite_id && $linked_suite_id !== $suite_id ) {
				wp_die( esc_html__( 'این نوشته منبع قبلاً به سوئیت دیگری متصل شده است.', 'mtal-persian-calendar' ), '', array( 'response' => 409 ) );
			}
		}

		if ( $suite_id && MTAL_Suite_Registry::is_hidden( $suite_id ) && $source_post_id ) {
			wp_die( 'برای اتصال سوئیت پنهان به نوشته منبع، ابتدا آن را به پنل‌ها بازگردانی کنید.', '', array( 'response' => 409 ) );
		}

		$current_suite_post = $suite_id ? get_post( $suite_id ) : null;
		$suite_content = 'native' === $source_mode && isset( $_POST['suite_content'] )
			? wp_kses_post( wp_unslash( $_POST['suite_content'] ) )
			: ( $current_suite_post ? (string) $current_suite_post->post_content : '' );
		$post_data = array(
			'post_type'    => MTAL_Suite_Registry::POST_TYPE,
			'post_status'  => $status,
			'post_title'   => $title,
			'post_content' => $suite_content,
		);
		if ( $suite_id ) {
			$post_data['ID'] = $suite_id;
			$result = wp_update_post( $post_data, true );
		} else {
			$result = wp_insert_post( $post_data, true );
		}
		if ( is_wp_error( $result ) || ! $result ) {
			wp_die( esc_html__( 'ذخیره سوئیت انجام نشد.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
		}
		$suite_id = absint( $result );
		if ( self::can_assign_suite_managers() && isset( $_POST['suite_manager_ids_present'] ) ) {
			$raw_manager_ids = isset( $_POST['suite_manager_ids'] ) ? wp_unslash( $_POST['suite_manager_ids'] ) : array();
			MTAL_Suite_Registry::set_manager_ids( $suite_id, is_array( $raw_manager_ids ) ? $raw_manager_ids : array() );
		}

		if ( 'native' === $source_mode ) {
			delete_post_meta( $suite_id, MTAL_Suite_Registry::META_TITLE_OVERRIDE );
		} else {
			update_post_meta( $suite_id, MTAL_Suite_Registry::META_TITLE_OVERRIDE, $title );
		}
		update_post_meta( $suite_id, '_mtal_suite_max_capacity', $max_capacity );
		update_post_meta( $suite_id, '_mtal_base_capacity', $base_capacity );
		update_post_meta( $suite_id, '_mtal_regular_price', $regular_price );
		update_post_meta( $suite_id, '_mtal_weekend_price', $weekend_price );
		update_post_meta( $suite_id, '_mtal_extra_guest_price', $extra_guest_price );
		if ( 'native' !== $source_mode ) {
			if ( $image_id ) {
				update_post_meta( $suite_id, MTAL_Suite_Registry::META_IMAGE_OVERRIDE, $image_id );
			} else {
				delete_post_meta( $suite_id, MTAL_Suite_Registry::META_IMAGE_OVERRIDE );
			}
		}

		if ( $source_post ) {
			update_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_TYPE, $configured_source_type );
			update_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID, $source_post_id );
		} elseif ( 'native' !== $source_mode ) {
			$existing_source_type = (string) get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_TYPE, true );
			$existing_source_id = absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID, true ) );
			$existing_source_post = $existing_source_id ? get_post( $existing_source_id ) : null;
			$existing_source_is_valid = $existing_source_post
				&& $existing_source_post->post_type === $existing_source_type
				&& ! in_array( $existing_source_post->post_status, array( 'trash', 'auto-draft' ), true );
			$unlink_missing_source = isset( $_POST['unlink_missing_source'] ) && '1' === (string) wp_unslash( $_POST['unlink_missing_source'] );
			if ( ! $existing_source_type || ( $existing_source_type === $configured_source_type && $existing_source_is_valid ) || $unlink_missing_source ) {
				delete_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_TYPE );
				delete_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID );
			}
		}

		$return_to = isset( $_POST['return_to'] ) ? esc_url_raw( wp_unslash( $_POST['return_to'] ) ) : '';
		if ( $return_to && 0 === strpos( $return_to, wc_get_account_endpoint_url( 'mtal-suites' ) ) ) {
			$return_to = add_query_arg( 'mtal_suite_updated', '1', $return_to );
			wp_safe_redirect( $return_to );
		} else {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&updated=1' ) );
		}
		exit;
	}

	/** Explain why a second unlinked suite cannot be created. */
	private static function render_unlinked_suite_notice( $suite_id ) {
		$display = MTAL_Suite_Display_Resolver::get_data( $suite_id );
		$title = $display ? $display['title'] : get_the_title( $suite_id );
		$edit_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&action=edit&suite_id=' . absint( $suite_id ) );
		echo '<div class="wrap" dir="rtl"><h1>سوئیت مستقل آماده ویرایش است</h1>';
		echo '<div class="notice notice-info" style="padding:12px 16px;"><p>در حال حاضر یک سوئیت مستقلِ بدون اتصال وجود دارد. برای جلوگیری از ایجاد سوئیت‌های بلااستفاده، امکان ساخت سوئیت مستقل دوم تا زمان اتصال سوئیت فعلی به نوشته منبع وجود ندارد.</p>';
		echo '<p><strong>' . esc_html( $title ) . '</strong> — شناسه MTAL: #' . absint( $suite_id ) . '</p>';
		if ( MTAL_Suite_Registry::is_hidden( $suite_id ) ) {
			echo '<p>این سوئیت در حال حاضر پنهان است؛ برای ویرایش نیازی به بازگردانی آن نیست.</p>';
		}
		echo '<p><a class="button button-primary" href="' . esc_url( $edit_url ) . '">ویرایش سوئیت آماده</a> <a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">بازگشت به فهرست سوئیت‌ها</a></p></div></div>';
	}

	/** Render the existing suite editor inside the WooCommerce account endpoint. */
	public static function render_account_form( $suite_id, $return_url ) {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( 'شما اجازه ویرایش سوئیت را ندارید.', '', array( 'response' => 403 ) );
		}
		if ( current_user_can( 'manage_options' ) ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'jquery' );
		self::enqueue_suite_form_assets( '' );
		self::render_suite_form( absint( $suite_id ), $return_url );
	}

	/**
	 * Manager assignment is deliberately restricted to the WordPress admin
	 * screens and users with site-administration capability.
	 */
	private static function can_assign_suite_managers() {
		return is_admin() && current_user_can( 'manage_options' );
	}

	/**
	 * Render the add/edit form for an independent MTAL suite.
	 */
	private static function render_suite_form( $suite_id = 0, $return_url = '' ) {
		$suite = $suite_id ? get_post( $suite_id ) : null;
		if ( $suite_id && ( ! $suite || MTAL_Suite_Registry::POST_TYPE !== $suite->post_type ) ) {
			wp_die( esc_html__( 'شناسه سوئیت معتبر نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 404 ) );
		}
		if ( $suite_id && ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( esc_html__( 'شما اجازه ویرایش این سوئیت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$source_mode = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '';
		$title = '';
		if ( $suite_id ) {
			$title = 'native' === $source_mode
				? get_the_title( $suite_id )
				: (string) get_post_meta( $suite_id, MTAL_Suite_Registry::META_TITLE_OVERRIDE, true );
			if ( '' === $title ) {
				$title = get_the_title( $suite_id );
			}
		}
		$image_id = $suite_id && 'external' === $source_mode
			? absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_IMAGE_OVERRIDE, true ) )
			: 0;
		$display_data = $suite_id ? MTAL_Suite_Display_Resolver::get_data( $suite_id ) : null;
		$preview_image_id = is_array( $display_data ) && ! empty( $display_data['image_id'] ) ? absint( $display_data['image_id'] ) : 0;
		$is_image_admin = current_user_can( 'manage_options' );
		$source_post_type = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_source_post_type() : '';
		$source = $suite_id && 'external' === $source_mode ? MTAL_Suite_Registry::get_source_post( $suite_id ) : null;
		$source_type_mismatch = $source && $source_post_type && $source->post_type !== $source_post_type;
		$stored_source_id = $suite_id ? absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID, true ) ) : 0;
		$source_missing = $stored_source_id && ! $source;
		$source_id = $source && ! $source_type_mismatch ? absint( $source->ID ) : 0;
		$status = $suite_id ? $suite->post_status : 'draft';
		$max_capacity = $suite_id ? absint( get_post_meta( $suite_id, '_mtal_suite_max_capacity', true ) ) : 5;
		$max_capacity = $max_capacity > 0 ? min( 50, $max_capacity ) : 5;
		$base_capacity = $suite_id ? absint( get_post_meta( $suite_id, '_mtal_base_capacity', true ) ) : 2;
		$base_capacity = $base_capacity > 0 ? min( $max_capacity, $base_capacity ) : min( 2, $max_capacity );
		$regular_price = $suite_id ? absint( get_post_meta( $suite_id, '_mtal_regular_price', true ) ) : 0;
		$weekend_price = $suite_id ? absint( get_post_meta( $suite_id, '_mtal_weekend_price', true ) ) : 0;
		$extra_guest_price = $suite_id ? absint( get_post_meta( $suite_id, '_mtal_extra_guest_price', true ) ) : 0;
		$manager_ids = $suite_id ? MTAL_Suite_Registry::get_manager_ids( $suite_id ) : array();
		$manager_users = self::can_assign_suite_managers() ? get_users( array( 'role' => 'mtal_accommodation_manager', 'orderby' => 'display_name', 'order' => 'ASC', 'fields' => array( 'ID', 'display_name', 'user_email' ) ) ) : array();
		$source_posts = 'external' === $source_mode && $source_post_type
			? get_posts(
				array(
					'post_type'      => $source_post_type,
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => 200,
					'orderby'        => 'title',
					'order'          => 'ASC',
				)
			)
			: array();
		if ( $source && ! $source_type_mismatch ) {
			$source_is_listed = false;
			foreach ( $source_posts as $listed_source ) {
				if ( absint( $listed_source->ID ) === absint( $source->ID ) ) {
					$source_is_listed = true;
					break;
				}
			}
			if ( ! $source_is_listed ) {
				array_unshift( $source_posts, $source );
			}
		}
		$linked_source_ids = array();
		$linked_suites = get_posts(
			array(
				'post_type'      => MTAL_Suite_Registry::POST_TYPE,
				'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $linked_suites as $linked_suite_id ) {
			$linked_type = (string) get_post_meta( $linked_suite_id, MTAL_Suite_Registry::META_SOURCE_POST_TYPE, true );
			$linked_id = absint( get_post_meta( $linked_suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID, true ) );
			if ( $source_post_type === $linked_type && $linked_id ) {
				$linked_source_ids[ $linked_id ] = absint( $linked_suite_id );
			}
		}

		echo '<div class="wrap" dir="rtl">';
		echo '<h1>' . ( $suite_id ? 'ویرایش سوئیت' : 'افزودن سوئیت جدید' ) . '</h1>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="return_to" value="' . esc_attr( $return_url ) . '">';
		echo '<input type="hidden" name="action" value="mtal_save_suite">';
		echo '<input type="hidden" name="suite_id" value="' . absint( $suite_id ) . '">';
		wp_nonce_field( 'mtal_save_suite', 'mtal_suite_nonce' );
		if ( 'native' === $source_mode ) {
			echo '<section class="mtal-suite-featured-image" style="margin:18px 0 24px;padding:18px;border:1px solid #dcdcde;border-radius:10px;background:#fff;">';
			echo '<h2 style="margin-top:0;">محتوای سوئیت</h2>';
			if ( $preview_image_id && wp_attachment_is_image( $preview_image_id ) ) {
				echo wp_kses_post( wp_get_attachment_image( $preview_image_id, 'large', false, array( 'style' => 'display:block;width:auto;max-width:100%;max-height:220px;height:auto;object-fit:contain;border-radius:8px;margin-bottom:12px;' ) ) );
			}
			echo '<p class="description">عنوان، توضیحات، تصویر شاخص و فیلدهای متادیتا از ویرایشگر استاندارد وردپرس مدیریت می‌شوند تا Elementor و قالب تکی از همان محتوا استفاده کنند.</p>';
			if ( $suite_id && current_user_can( MTAL_Suite_Registry::CONTENT_CAPABILITY ) ) {
				$content_edit_url = get_edit_post_link( $suite_id, 'raw' );
				if ( $content_edit_url ) {
					echo '<p><a class="button button-primary" href="' . esc_url( $content_edit_url ) . '">ویرایش محتوای سوئیت</a></p>';
				}
			} elseif ( $suite_id ) {
				echo '<p class="description">ویرایش محتوای عمومی فقط در دسترس مدیر کل سایت است.</p>';
			} else {
				echo '<p class="description">پس از ایجاد سوئیت، از منوی «محتوای سوئیت‌ها» عنوان، توضیحات و تصویر شاخص را تکمیل کنید.</p>';
			}
			echo '</section>';
		} else {
			echo '<section class="mtal-suite-featured-image" style="margin:18px 0 24px;padding:18px;border:1px solid #dcdcde;border-radius:10px;background:#fff;">';
			echo '<h2 style="margin-top:0;">تصویر شاخص سوئیت</h2>';
			echo '<div id="mtal-suite-image-preview" style="margin:10px 0;">';
			if ( $preview_image_id && wp_attachment_is_image( $preview_image_id ) ) {
				echo wp_kses_post( wp_get_attachment_image( $preview_image_id, 'large', false, array( 'style' => 'display:block;width:auto;max-width:100%;max-height:260px;height:auto;object-fit:contain;border-radius:8px;' ) ) );
			} else {
				echo '<p class="description">تصویری برای این سوئیت ثبت نشده است.</p>';
			}
			echo '</div>';
			if ( $is_image_admin ) {
				echo '<input type="hidden" id="mtal-suite-image-id" name="suite_image_id" value="' . absint( $image_id ) . '">';
				echo '<p><button type="button" class="button" id="mtal-suite-select-image">انتخاب تصویر</button> <button type="button" class="button" id="mtal-suite-remove-image"' . ( $image_id ? '' : ' hidden' ) . '>حذف تصویر اختصاصی</button></p>';
				echo '<p class="description">در صورت حذف تصویر اختصاصی، تصویر نوشته منبع (در صورت اتصال) قابل استفاده خواهد بود.</p>';
			} else {
				echo '<p class="description">تصویر شاخص فقط توسط مدیر کل سایت قابل تغییر است.</p>';
			}
			echo '</section>';
		}
		echo '<table class="form-table"><tbody>';
		if ( 'native' === $source_mode && $suite_id ) {
			echo '<tr><th>عنوان سوئیت</th><td><strong>' . esc_html( $title ) . '</strong><p class="description">عنوان در ویرایشگر محتوای سوئیت تغییر می‌کند.</p></td></tr>';
		} else {
			echo '<tr><th><label for="mtal-suite-title">عنوان سوئیت</label></th><td><input class="regular-text" required type="text" id="mtal-suite-title" name="suite_title" value="' . esc_attr( $title ) . '"></td></tr>';
		}
		if ( self::can_assign_suite_managers() ) {
			echo '<tr><th><label for="mtal-suite-manager-ids">مدیران اقامتگاه</label></th><td>';
			echo '<input type="hidden" name="suite_manager_ids_present" value="1">';
			if ( ! empty( $manager_users ) ) {
				echo '<div class="mtal-suite-manager-picker" style="max-width:520px;">';
				echo '<div class="mtal-suite-manager-selected" aria-live="polite" style="display:flex;flex-wrap:wrap;gap:8px;margin:0 0 10px;">';
				foreach ( $manager_users as $manager_user ) {
					$manager_user_id = absint( $manager_user->ID );
					if ( ! in_array( $manager_user_id, $manager_ids, true ) ) {
						continue;
					}
					$manager_label = $manager_user->display_name . ' — ' . $manager_user->user_email;
					echo '<span class="mtal-suite-manager-chip" data-manager-id="' . $manager_user_id . '" style="display:inline-flex;align-items:center;gap:8px;padding:6px 10px;border:1px solid #c3d0a8;border-radius:20px;background:#f4f7ed;">';
					echo '<span>' . esc_html( $manager_label ) . '</span><input type="hidden" name="suite_manager_ids[]" value="' . $manager_user_id . '">';
					echo '<button type="button" class="mtal-suite-manager-remove" aria-label="' . esc_attr( 'حذف ' . $manager_user->display_name ) . '" title="حذف مدیر" style="border:0;background:transparent;color:#a12622;cursor:pointer;font-size:18px;line-height:1;padding:0;">&times;</button></span>';
				}
				echo '</div>';
				echo '<select id="mtal-suite-manager-picker" style="min-width:320px;max-width:100%;"><option value="">انتخاب مدیر برای افزودن…</option>';
				foreach ( $manager_users as $manager_user ) {
					echo '<option value="' . absint( $manager_user->ID ) . '">' . esc_html( $manager_user->display_name . ' — ' . $manager_user->user_email ) . '</option>';
				}
				echo '</select>';
				echo '<p class="description">برای افزودن مدیر، نام او را از فهرست انتخاب کنید. مدیران انتخاب‌شده بالای فهرست نمایش داده می‌شوند و با × می‌توانید هرکدام را حذف کنید.</p></div>';
			} else {
				echo '<p class="description">هنوز کاربری با نقش «مدیر اقامتگاه» ایجاد نشده است.</p>';
			}
			echo '</td></tr>';
		}
		echo '<tr><th colspan="2"><h2>ظرفیت و قیمت‌گذاری</h2></th></tr>';
		echo '<tr><th><label for="mtal-suite-base-capacity">ظرفیت پایه (نفر)</label></th><td><input type="number" id="mtal-suite-base-capacity" name="suite_base_capacity" min="1" max="' . absint( $max_capacity ) . '" step="1" required value="' . absint( $base_capacity ) . '"><p class="description">تعداد نفراتی که قیمت عادی و آخر هفته برای آن‌ها محاسبه می‌شود.</p></td></tr>';
		echo '<tr><th><label for="mtal-suite-max-capacity">حداکثر گنجایش (نفر)</label></th><td><input type="number" id="mtal-suite-max-capacity" name="suite_max_capacity" min="1" max="50" step="1" required value="' . absint( $max_capacity ) . '"><p class="description">بیشترین تعداد مسافر مجاز برای این سوئیت؛ ظرفیت پایه نباید از این مقدار بیشتر باشد.</p></td></tr>';
		echo '<tr><th><label for="mtal-suite-regular-price">قیمت عادی هر شب</label></th><td><input class="regular-text mtal-price-input" inputmode="numeric" type="text" id="mtal-suite-regular-price" name="suite_regular_price" value="' . esc_attr( number_format( $regular_price, 0, '', ',' ) ) . '"><p class="description">مبلغ به واحد پولی فعلی افزونه.</p></td></tr>';
		echo '<tr><th><label for="mtal-suite-weekend-price">قیمت آخر هفته هر شب</label></th><td><input class="regular-text mtal-price-input" inputmode="numeric" type="text" id="mtal-suite-weekend-price" name="suite_weekend_price" value="' . esc_attr( number_format( $weekend_price, 0, '', ',' ) ) . '"><p class="description">در صورت صفر بودن، قیمت عادی اعمال می‌شود.</p></td></tr>';
		echo '<tr><th><label for="mtal-suite-extra-guest-price">هزینه هر نفر اضافه در هر شب</label></th><td><input class="regular-text mtal-price-input" inputmode="numeric" type="text" id="mtal-suite-extra-guest-price" name="suite_extra_guest_price" value="' . esc_attr( number_format( $extra_guest_price, 0, '', ',' ) ) . '"></td></tr>';
		if ( 'external' === $source_mode && $source_post_type ) {
			echo '<tr><th><label for="mtal-suite-source">نوشته منبع (' . esc_html( $source_post_type ) . ')</label></th><td><select id="mtal-suite-source" name="source_post_id"><option value="0">بدون نوشته منبع</option>';
		}
		foreach ( $source_posts as $source_post ) {
			$linked_suite_id = isset( $linked_source_ids[ $source_post->ID ] ) ? $linked_source_ids[ $source_post->ID ] : 0;
			if ( $linked_suite_id && $linked_suite_id !== $suite_id ) {
				continue;
			}
			echo '<option value="' . absint( $source_post->ID ) . '"' . selected( $source_id, $source_post->ID, false ) . '>' . esc_html( get_the_title( $source_post ) ) . ' (#' . absint( $source_post->ID ) . ')</option>';
		}
		if ( 'external' === $source_mode && $source_post_type ) {
			echo '</select><p class="description">اتصال به نوشته منبع اختیاری است و هر نوشته فقط می‌تواند به یک سوئیت MTAL متصل باشد.</p>';
			if ( $source_type_mismatch ) {
				echo '<p class="description" style="color:#b32d2e;">اتصال قبلی به نوع نوشته <code>' . esc_html( $source->post_type ) . '</code> حفظ شده اما با منبع فعلی هم‌خوان نیست؛ برای اتصال مجدد، یک نوشته از منبع فعلی انتخاب کنید.</p>';
			} elseif ( $source_missing ) {
				echo '<p class="description" style="color:#b32d2e;">نوشته منبع قبلی در دسترس نیست؛ اتصال قبلی حفظ می‌شود. برای پاک‌کردن همین اتصال خراب، گزینه زیر را آگاهانه انتخاب کنید.</p><label><input type="checkbox" name="unlink_missing_source" value="1"> پاک‌کردن اتصال منبع حذف‌شده</label>';
			}
			echo '</td></tr>';
		} else {
			echo '<tr><th>منبع محتوا</th><td><p class="description">محتوای این سوئیت مستقیماً توسط MTAL مدیریت می‌شود.</p></td></tr>';
		}
		echo '<tr><th><label for="mtal-suite-status">وضعیت</label></th><td><select id="mtal-suite-status" name="suite_status"><option value="draft"' . selected( $status, 'draft', false ) . '>پیش‌نویس</option><option value="publish"' . selected( $status, 'publish', false ) . '>منتشرشده</option></select></td></tr>';
		echo '</tbody></table>';
		echo '<div class="mtal-suite-form-actions" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;width:100%;margin-top:20px;">';
		echo '<button type="submit" class="button button-primary" style="display:block;width:100%;min-height:44px;margin:0;padding:9px 14px;border-color:#637426;background:#637426;color:#fff;font-weight:600;">' . esc_html( $suite_id ? 'ذخیره تغییرات' : 'ایجاد سوئیت' ) . '</button>';
		echo '<a class="button" style="display:flex;align-items:center;justify-content:center;width:100%;min-height:44px;box-sizing:border-box;margin:0;padding:9px 14px;text-align:center;" href="' . esc_url( $return_url ? $return_url : admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">انصراف</a>';
		echo '</div>';
		echo '</form></div>';
	}

	public static function enqueue_calendar_assets( $hook_suffix ) {
		if ( ! isset( $_GET['page'] ) || self::CALENDAR_PAGE_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
		self::enqueue_calendar_assets_for_suite( $suite_id );
	}

	/** Load calendar assets when the calendar is rendered inside WooCommerce My Account. */
	public static function enqueue_account_calendar_assets() {
		global $wp;
		$is_account_endpoint = function_exists( 'is_account_page' )
			&& is_account_page()
			&& isset( $wp->query_vars )
			&& is_array( $wp->query_vars )
			&& array_key_exists( MTAL_My_Account_Suites::ENDPOINT, $wp->query_vars );
		if ( ! $is_account_endpoint
			|| ! isset( $_GET['mtal_suite_action'] )
			|| 'calendar' !== sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) ) ) {
			return;
		}
		$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
		if ( ! $suite_id || ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings()
			|| ! current_user_can( 'edit_post', $suite_id ) ) {
			return;
		}
		self::enqueue_calendar_assets_for_suite( $suite_id );
	}

	/**
	 * Load the canonical calendar engine on the account dashboard only.
	 * Suite data itself is fetched lazily through the authorized AJAX endpoint.
	 */
	public static function enqueue_dashboard_calendar_assets() {
		if (
			! function_exists( 'is_account_page' )
			|| ! is_account_page()
			|| ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() )
			|| ! is_user_logged_in()
			|| ! class_exists( 'MTAL_Booking_Admin' )
			|| ! MTAL_Booking_Admin::current_user_can_manage_bookings()
		) {
			return;
		}
		$calendar_css_path = MTAL_PC_PATH . 'assets/css/mtal-calendar.css';
		$calendar_engine_path = MTAL_PC_PATH . 'assets/js/persian-calendar-standalone.js';
		$calendar_init_path = MTAL_PC_PATH . 'assets/js/datepicker-init.js';
		wp_enqueue_style( 'mtal-persian-calendar-css', MTAL_PC_URL . 'assets/css/mtal-calendar.css', array(), file_exists( $calendar_css_path ) ? (string) filemtime( $calendar_css_path ) : MTAL_PC_VERSION );
		wp_enqueue_script( 'mtal-persian-calendar-engine', MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js', array(), file_exists( $calendar_engine_path ) ? (string) filemtime( $calendar_engine_path ) : MTAL_PC_VERSION, true );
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
	}

	/**
	 * Return the exact suite-management calendar markup for one authorized suite.
	 * The calendar engine and save endpoint remain the existing canonical ones.
	 */
	public static function ajax_load_dashboard_suite_calendar() {
		check_ajax_referer( 'mtal_dashboard_suite_calendar', 'nonce' );
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			wp_send_json_error( array( 'message' => 'شما اجازه مدیریت تقویم سوئیت‌ها را ندارید.' ), 403 );
		}
		$suite_id = isset( $_POST['suite_id'] ) ? absint( wp_unslash( $_POST['suite_id'] ) ) : 0;
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'سوئیت معتبر نیست یا اجازه مدیریت آن را ندارید.' ), 403 );
		}
		$display = MTAL_Suite_Display_Resolver::get_data( $suite_id );
		$data = self::get_calendar_snapshot( $suite_id );
		if ( ! $display || is_wp_error( $data ) ) {
			wp_send_json_error( array( 'message' => is_wp_error( $data ) ? $data->get_error_message() : 'اطلاعات سوئیت در دسترس نیست.' ), 503 );
		}
		ob_start();
		self::render_calendar_content( $suite_id, '', false, true, $data );
		$html = ob_get_clean();
		if ( ! is_string( $html ) || '' === trim( $html ) ) {
			wp_send_json_error( array( 'message' => 'نمای تقویم سوئیت ساخته نشد؛ لطفاً دوباره تلاش کنید.' ), 503 );
		}
		wp_send_json_success( array( 'html' => $html ) );
	}

	private static function get_calendar_snapshot( $suite_id ) {
		if ( ! class_exists( 'MTAL_Calendar_Data' ) ) {
			return new WP_Error( 'mtal_calendar_snapshot_unavailable', 'سرویس یکپارچه تقویم در دسترس نیست.' );
		}

		$data = MTAL_Calendar_Data::get_snapshot( $suite_id );
		if ( is_wp_error( $data ) || ! is_array( $data ) || absint( $data['suiteId'] ?? 0 ) !== absint( $suite_id ) ) {
			return is_wp_error( $data ) ? $data : new WP_Error( 'mtal_calendar_snapshot_invalid', 'اطلاعات تقویم سوئیت معتبر نیست.' );
		}

		$array_fields = array( 'blockedDates', 'heldDates', 'holidayDates', 'manualPrices', 'periodicDiscountCampaigns' );
		foreach ( $array_fields as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_array( $data[ $field ] ) ) {
				return new WP_Error( 'mtal_calendar_snapshot_incomplete', 'اطلاعات تقویم سوئیت کامل نیست.' );
			}
		}

		$scalar_fields = array( 'regularPrice', 'weekendPrice', 'baseCapacity', 'extraGuestPrice', 'maxCapacity' );
		foreach ( $scalar_fields as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_numeric( $data[ $field ] ) ) {
				return new WP_Error( 'mtal_calendar_snapshot_incomplete', 'اطلاعات قیمت یا ظرفیت تقویم کامل نیست.' );
			}
		}

		return $data;
	}

	private static function enqueue_calendar_assets_for_suite( $suite_id ) {
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return;
		}
		$data = self::get_calendar_snapshot( $suite_id );
		if ( is_wp_error( $data ) ) {
			return;
		}
		$reserved_dates = $data['heldDates'];
		$calendar_css_path = MTAL_PC_PATH . 'assets/css/mtal-calendar.css';
		$calendar_engine_path = MTAL_PC_PATH . 'assets/js/persian-calendar-standalone.js';
		$calendar_init_path = MTAL_PC_PATH . 'assets/js/datepicker-init.js';
		$calendar_css_version = file_exists( $calendar_css_path ) ? (string) filemtime( $calendar_css_path ) : MTAL_PC_VERSION;
		$calendar_engine_version = file_exists( $calendar_engine_path ) ? (string) filemtime( $calendar_engine_path ) : MTAL_PC_VERSION;
		$calendar_init_version = file_exists( $calendar_init_path ) ? (string) filemtime( $calendar_init_path ) : MTAL_PC_VERSION;
		wp_enqueue_style( 'mtal-persian-calendar-css', MTAL_PC_URL . 'assets/css/mtal-calendar.css', array(), $calendar_css_version );
		wp_enqueue_script( 'mtal-persian-calendar-engine', MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js', array(), $calendar_engine_version, true );
		wp_enqueue_script( 'mtal-persian-calendar-init', MTAL_PC_URL . 'assets/js/datepicker-init.js', array( 'mtal-persian-calendar-engine' ), $calendar_init_version, true );
		wp_localize_script(
			'mtal-persian-calendar-init',
			'mtalCalendarConfig',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'isUserLoggedIn'  => true,
				'nonce'           => wp_create_nonce( 'mtal_calendar_rules_nonce' ),
				'maxMonths'       => 3,
				'postId'          => $suite_id,
				'suiteId'         => $suite_id,
				'blockedDates'    => $data['blockedDates'],
				'reservedDates'   => $reserved_dates,
				'holidayDates'    => $data['holidayDates'],
				'manualPrices'    => $data['manualPrices'],
				'periodicDiscountCampaigns' => $data['periodicDiscountCampaigns'],
				'regularPrice'    => $data['regularPrice'],
				'weekendPrice'    => $data['weekendPrice'],
				'baseCapacity'    => $data['baseCapacity'],
				'extraGuestPrice' => $data['extraGuestPrice'],
				'maxGuests'       => $data['maxCapacity'],
			)
		);
	}

	/** Render the suite calendar within the WooCommerce account endpoint. */
	public static function render_account_calendar( $suite_id, $return_url ) {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings()
			|| ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( esc_html__( 'شما اجازه مدیریت تقویم این سوئیت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		self::render_calendar_content( $suite_id, $return_url, false );
	}

	public static function render_calendar_page() {
		if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			wp_die( esc_html__( 'شناسه سوئیت معتبر نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 404 ) );
		}
		if ( ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			wp_die( 'شما اجازه مدیریت تقویم این سوئیت را ندارید.', '', array( 'response' => 403 ) );
		}
		self::render_calendar_content( $suite_id, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
	}

	private static function render_calendar_content( $suite_id, $back_url, $show_heading = true, $dashboard_modal = false, $snapshot = null ) {
		$display = MTAL_Suite_Display_Resolver::get_data( $suite_id );
		if ( ! $display ) {
			wp_die( esc_html__( 'اطلاعات سوئیت در دسترس نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 404 ) );
		}
		$data = is_array( $snapshot ) ? $snapshot : self::get_calendar_snapshot( $suite_id );
		if ( is_wp_error( $data ) ) {
			wp_die( esc_html( $data->get_error_message() ), '', array( 'response' => 503 ) );
		}
		$reserved_dates = $data['heldDates'];
		$source_post = 'native' === ( class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '' ) ? null : MTAL_Suite_Registry::get_source_post( $suite_id );
		if ( 'valid' !== $display['source_status'] ) { $source_post = null; }
		$image_markup = ! empty( $display['image_id'] )
			? wp_get_attachment_image( absint( $display['image_id'] ), 'medium', false, array( 'class' => 'mtal-admin-calendar-suite-image', 'alt' => $display['title'] ) )
			: '<span class="mtal-admin-calendar-suite-image-placeholder" aria-hidden="true">▧</span>';

		echo '<div class="mtal-account-calendar' . ( $dashboard_modal ? ' mtal-account-calendar--dashboard-modal' : '' ) . '" dir="rtl">';
		$heading_class = $dashboard_modal ? 'mtal-admin-calendar-heading mtal-dashboard-calendar-heading' : 'mtal-admin-calendar-heading';
		echo '<header class="' . esc_attr( $heading_class ) . '"><div class="mtal-admin-calendar-suite-image-wrap">' . $image_markup . '</div><div class="mtal-admin-calendar-heading-text">';
		echo '<h3' . ( $dashboard_modal ? ' id="mtal-dashboard-calendar-title-' . absint( $suite_id ) . '"' : '' ) . '>' . ( $dashboard_modal ? esc_html( $display['title'] ) : 'مدیریت تقویم و قیمت‌ها: ' . esc_html( $display['title'] ) ) . '</h3>';
		echo '<p>شناسه مستقل MTAL: <strong>' . absint( $suite_id ) . '</strong>';
		if ( $source_post ) {
			echo ' | نوشته منبع: ' . esc_html( get_the_title( $source_post ) ) . ' (#' . absint( $source_post->ID ) . ')';
		} elseif ( in_array( $display['source_status'], array( 'missing', 'source_type_mismatch' ), true ) ) {
			echo ' | <span class="description">اتصال منبع نیازمند بازبینی است</span>';
		}
		echo '</p></div>';
		if ( $dashboard_modal ) {
			echo '<button type="button" class="mtal-dashboard-calendar-modal__close" data-mtal-dashboard-calendar-close aria-label="بستن تقویم">×</button>';
		}
		echo '</header>';
		if ( $show_heading ) {
			echo '<p><a class="button" href="' . esc_url( $back_url ) . '">بازگشت به مدیریت سوئیت‌ها</a></p>';
		}
		echo '<div id="mtal-admin-cal-suite-' . absint( $suite_id ) . '" class="mtal-admin-cal-host" data-mtal-suite-id="' . absint( $suite_id ) . '" data-mtal-post-id="' . absint( $suite_id ) . '"';
		echo ' data-mtal-regular-price="' . esc_attr( $data['regularPrice'] ) . '" data-mtal-weekend-price="' . esc_attr( $data['weekendPrice'] ) . '"';
		echo ' data-mtal-base-capacity="' . esc_attr( $data['baseCapacity'] ) . '" data-mtal-extra-guest-price="' . esc_attr( $data['extraGuestPrice'] ) . '" data-mtal-max-guests="' . esc_attr( $data['maxCapacity'] ) . '"';
		echo ' data-mtal-blocked-dates="' . esc_attr( wp_json_encode( $data['blockedDates'] ) ) . '" data-mtal-reserved-dates="' . esc_attr( wp_json_encode( $reserved_dates ) ) . '"';
		echo ' data-mtal-holiday-dates="' . esc_attr( wp_json_encode( $data['holidayDates'] ) ) . '" data-mtal-manual-prices="' . esc_attr( wp_json_encode( $data['manualPrices'] ) ) . '"';
		echo ' data-mtal-periodic-campaigns="' . esc_attr( wp_json_encode( $data['periodicDiscountCampaigns'] ) ) . '"><div class="mtal-admin-cal-mount"></div></div></div>';
	}

	/**
	 * Render the dedicated, read-only MTAL diagnostics screen.
	 */
	public static function render_diagnostics_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) {
			wp_die( esc_html__( 'مدل سوئیت‌های MTAL در دسترس نیست.', 'mtal-persian-calendar' ) );
		}

		echo '<div class="wrap" dir="rtl">';
		echo '<h1>عیب‌یابی MTAL</h1>';
		echo '<p>این صفحه فقط وضعیت داده‌ها و مهاجرت را نمایش می‌دهد؛ هیچ تنظیم یا داده‌ای را تغییر نمی‌دهد و مقادیر متا یا اطلاعات شخصی مشتریان را نشان نمی‌دهد.</p>';
		self::render_nias_integration_diagnostics();
		self::render_migration_diagnostics();
		echo '</div>';
	}

	/**
	 * Show read-only Nias integration diagnostics to site administrators.
	 *
	 * This check never sends an SMS or reads customer mobile numbers.
	 */
	private static function render_nias_integration_diagnostics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$identity_functions = array(
			'nias_user_mobile'      => function_exists( 'nias_user_mobile' ),
			'nias_normalize_mobile' => function_exists( 'nias_normalize_mobile' ),
		);
		$sms_functions = array(
			'nias_sms_is_configured' => function_exists( 'nias_sms_is_configured' ),
			'nias_sms_send_pattern'  => function_exists( 'nias_sms_send_pattern' ),
		);

		$identity_provider = null;
		$identity_error    = null;
		if ( class_exists( 'MTAL_Integration' ) && method_exists( 'MTAL_Integration', 'get_identity_provider' ) ) {
			$identity_provider = MTAL_Integration::get_identity_provider();
			if ( is_wp_error( $identity_provider ) ) {
				$identity_error = $identity_provider->get_error_message();
				$identity_provider = null;
			}
		}

		$sms_provider = null;
		$sms_error    = null;
		if ( class_exists( 'MTAL_Integration' ) && method_exists( 'MTAL_Integration', 'get_sms_provider' ) ) {
			$sms_provider = MTAL_Integration::get_sms_provider();
			if ( is_wp_error( $sms_provider ) ) {
				$sms_error = $sms_provider->get_error_message();
				$sms_provider = null;
			}
		}

		$identity_available = null;
		if ( $identity_provider && method_exists( $identity_provider, 'is_available' ) ) {
			try {
				$identity_available = (bool) $identity_provider->is_available();
			} catch ( Throwable $error ) {
				$identity_error = 'بررسی ارائه‌دهنده هویت با خطا متوقف شد.';
			}
		}

		$sms_available = null;
		if ( $sms_provider && method_exists( $sms_provider, 'is_available' ) ) {
			try {
				$sms_available = (bool) $sms_provider->is_available();
			} catch ( Throwable $error ) {
				$sms_error = 'بررسی ارائه‌دهنده پیامک با خطا متوقف شد.';
			}
		}

		$yes_no = static function ( $value ) {
			return $value ? 'موجود' : 'ناموجود';
		};
		$ready_label = static function ( $value ) {
			if ( true === $value ) {
				return 'آماده';
			}
			if ( false === $value ) {
				return 'آماده نیست';
			}
			return 'قابل بررسی نیست';
		};

		echo '<div class="notice notice-info" style="padding:12px 16px;margin:16px 0;">';
		echo '<h2 style="margin-top:0;">وضعیت اتصال به Nias Login (فقط خواندنی)</h2>';
		echo '<p>این بررسی فقط وجود اجزای اتصال و وضعیت اعلام‌شده توسط Providerها را می‌سنجد. هیچ پیامکی ارسال نمی‌شود، شماره موبایلی خوانده یا نمایش داده نمی‌شود و هیچ تنظیم یا داده‌ای تغییر نمی‌کند.</p>';

		echo '<h3>سرویس هویت</h3><ul style="list-style:disc;padding-right:20px;">';
		echo '<li>کلاس آداپتور هویت MTAL: <strong>' . esc_html( $yes_no( class_exists( 'MTAL_Nias_Identity_Provider' ) ) ) . '</strong></li>';
		foreach ( $identity_functions as $function => $exists ) {
			echo '<li>تابع <code>' . esc_html( $function ) . '</code>: <strong>' . esc_html( $yes_no( $exists ) ) . '</strong></li>';
		}
		echo '<li>Provider انتخاب‌شده: <strong>' . esc_html( $identity_provider ? get_class( $identity_provider ) : 'در دسترس نیست' ) . '</strong></li>';
		echo '<li>آمادگی Provider هویت: <strong>' . esc_html( $ready_label( $identity_available ) ) . '</strong></li>';
		if ( $identity_error ) {
			echo '<li>جزئیات: ' . esc_html( $identity_error ) . '</li>';
		}
		echo '</ul>';

		echo '<h3>سرویس پیامک</h3><ul style="list-style:disc;padding-right:20px;">';
		echo '<li>کلاس آداپتور پیامک MTAL: <strong>' . esc_html( $yes_no( class_exists( 'MTAL_Nias_SMS_Provider' ) ) ) . '</strong></li>';
		foreach ( $sms_functions as $function => $exists ) {
			echo '<li>تابع <code>' . esc_html( $function ) . '</code>: <strong>' . esc_html( $yes_no( $exists ) ) . '</strong></li>';
		}
		echo '<li>Provider انتخاب‌شده: <strong>' . esc_html( $sms_provider ? get_class( $sms_provider ) : 'در دسترس نیست' ) . '</strong></li>';
		echo '<li>آمادگی Provider پیامک: <strong>' . esc_html( $ready_label( $sms_available ) ) . '</strong></li>';
		if ( $sms_error ) {
			echo '<li>جزئیات: ' . esc_html( $sms_error ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Show read-only migration diagnostics to site administrators.
	 */
	private static function render_migration_diagnostics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$state_v1 = get_option( '_mtal_suite_calendar_migration_v1', array() );
		$state_v2 = get_option( '_mtal_suite_calendar_migration_v2', array() );
		$state_v3 = get_option( '_mtal_suite_calendar_migration_v3', array() );
		$statuses = array( 'publish', 'private', 'draft', 'pending', 'future' );


		$source_post_type = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_source_post_type() : '';
		$source_status_counts = $source_post_type && post_type_exists( $source_post_type ) ? wp_count_posts( $source_post_type ) : false;
		$all_sources_count = 0;
		foreach ( $statuses as $status ) {
			if ( $source_status_counts && isset( $source_status_counts->$status ) ) {
				$all_sources_count += (int) $source_status_counts->$status;
			}
		}



		$mtal_status_counts = wp_count_posts( MTAL_Suite_Registry::POST_TYPE );
		$mtal_count = 0;
		foreach ( $statuses as $status ) {
			if ( isset( $mtal_status_counts->$status ) ) {
				$mtal_count += (int) $mtal_status_counts->$status;
			}
		}

		$source_samples = $source_post_type && post_type_exists( $source_post_type ) ? new WP_Query(
			array(
				'post_type'              => $source_post_type,
				'post_status'            => $statuses,
				'posts_per_page'         => 10,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		) : (object) array( 'posts' => array() );

		echo '<div class="notice notice-info" style="padding:12px 16px;margin:16px 0;">';
		echo '<h2 style="margin-top:0;">گزارش وضعیت مهاجرت (فقط خواندنی)</h2>';
		echo '<p>این گزارش فقط برای مدیرکل نمایش داده می‌شود. از مقادیر متاهای ذخیره‌شده هیچ‌کدام نمایش داده نمی‌شود.</p>';
		echo '<ul style="list-style:disc;padding-right:20px;">';
		echo '<li>نوع نوشته منبع انتخاب‌شده: <strong>' . esc_html( $source_post_type ? $source_post_type : 'حالت مستقل MTAL' ) . '</strong></li>';
		echo '<li>وضعیت ثبت منبع: <strong>' . ( $source_post_type && post_type_exists( $source_post_type ) ? 'ثبت شده' : ( $source_post_type ? 'در دسترس نیست' : 'بدون منبع خارجی' ) ) . '</strong></li>';
		echo '<li>تعداد کل نوشته‌های منبع در وضعیت‌های بررسی‌شده: <strong>' . absint( $all_sources_count ) . '</strong></li>';

		echo '<li>تعداد رکوردهای مستقل <code>' . esc_html( MTAL_Suite_Registry::POST_TYPE ) . '</code>: <strong>' . absint( $mtal_count ) . '</strong></li>';
		echo '<li>وضعیت مهاجرت v1: <code>' . esc_html( wp_json_encode( $state_v1 ) ) . '</code></li>';
		echo '<li>وضعیت مهاجرت v2: <code>' . esc_html( wp_json_encode( $state_v2 ) ) . '</code></li>';
		echo '<li>وضعیت مهاجرت v3: <code>' . esc_html( wp_json_encode( $state_v3 ) ) . '</code></li>';
		echo '</ul>';

		if ( ! empty( $source_samples->posts ) ) {
			echo '<h3>نمونه نوشته‌های منبع و نام کلیدهای متا (حداکثر ۱۰ مورد)</h3>';
			echo '<table class="widefat striped"><thead><tr><th>شناسه</th><th>عنوان</th><th>نام کلیدهای متا</th></tr></thead><tbody>';
			foreach ( $source_samples->posts as $source_post_id ) {
				$all_meta = get_post_meta( $source_post_id );
				$keys = array_keys( $all_meta );
				sort( $keys );
				echo '<tr>';
				echo '<td>' . absint( $source_post_id ) . '</td>';
				echo '<td>' . esc_html( get_the_title( $source_post_id ) ) . '</td>';
				echo '<td><code>' . esc_html( implode( ', ', $keys ) ) . '</code></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p><strong>هیچ نوشته‌ای از نوع <code>suites</code> در وضعیت‌های بررسی‌شده پیدا نشد.</strong></p>';
		}

		echo '</div>';
	}

	public static function render_page() {
		if (
			! class_exists( 'MTAL_Booking_Admin' ) ||
			! MTAL_Booking_Admin::current_user_can_manage_bookings()
		) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ) );
		}

		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) {
			wp_die( esc_html__( 'مدل سوئیت‌های MTAL در دسترس نیست.', 'mtal-persian-calendar' ) );
		}
		$source_mode = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '';
		if ( class_exists( 'MTAL_Suite_Source_Settings' ) ) {
			$source_setup = MTAL_Suite_Source_Settings::get_setup_status();
			if ( 'configured' !== $source_setup['status'] ) {
				echo '<div class="wrap" dir="rtl"><div class="notice notice-error"><p><strong>مدیریت سوئیت‌ها موقتاً متوقف است.</strong> ' . esc_html( $source_setup['message'] ) . '</p>';
				if ( current_user_can( 'manage_options' ) ) {
					echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=mtal-suite-source' ) ) . '">تنظیم منبع سوئیت‌ها</a></p>';
				} else {
					echo '<p>لطفاً از مدیر کل سایت بخواهید تنظیمات منبع سوئیت‌ها را بررسی کند.</p>';
				}
				echo '</div></div>';
				return;
			}
		}

		$discount_action = isset( $_GET['mtal_suite_action'] ) ? sanitize_key( wp_unslash( $_GET['mtal_suite_action'] ) ) : '';
		if ( in_array( $discount_action, array( 'discounts', 'periodic-discounts' ), true ) ) {
			$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
			if ( ! $suite_id || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
				wp_die( esc_html__( 'شما اجازه مدیریت تخفیف این سوئیت را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
			}
			if ( class_exists( 'MTAL_My_Account_Suites' ) ) {
				MTAL_My_Account_Suites::render_admin_discount_page( $suite_id, $discount_action );
				return;
			}
		}

		$screen_action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'add' === $screen_action && ! current_user_can( 'manage_options' ) ) {
			wp_die( 'ایجاد سوئیت جدید فقط توسط مدیر کل سایت امکان‌پذیر است.', '', array( 'response' => 403 ) );
		}
		if ( in_array( $screen_action, array( 'add', 'edit' ), true ) ) {
			$suite_id = isset( $_GET['suite_id'] ) ? absint( $_GET['suite_id'] ) : 0;
			if ( ! $suite_id && in_array( $screen_action, array( 'add', 'edit' ), true ) ) {
				$existing_unlinked_id = MTAL_Suite_Registry::get_unlinked_suite_id();
				if ( $existing_unlinked_id ) {
					self::render_unlinked_suite_notice( $existing_unlinked_id );
					return;
				}
			}
			self::render_suite_form( 'edit' === $screen_action ? $suite_id : 0 );
			return;
		}

		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$suite_query_args = array(
			'post_type' => MTAL_Suite_Registry::POST_TYPE,
			'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => 20, 'paged' => $paged, 'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => false,
		);
		$suite_query_args['meta_query'] = array( 'relation' => 'OR', array( 'key' => MTAL_Suite_Registry::META_HIDDEN, 'compare' => 'NOT EXISTS' ), array( 'key' => MTAL_Suite_Registry::META_HIDDEN, 'value' => '1', 'compare' => '!=' ) );
		$hidden_query_args = array( 'post_type' => MTAL_Suite_Registry::POST_TYPE, 'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ), 'posts_per_page' => -1, 'meta_key' => MTAL_Suite_Registry::META_HIDDEN, 'meta_value' => '1', 'orderby' => 'date', 'order' => 'DESC' );
		if ( ! current_user_can( 'manage_options' ) ) {
			$assigned_suite_ids = MTAL_Suite_Registry::get_assigned_suite_ids();
			$suite_query_args['post__in'] = $assigned_suite_ids ? $assigned_suite_ids : array( 0 );
			$hidden_query_args['post__in'] = $assigned_suite_ids ? $assigned_suite_ids : array( 0 );
		}
		$suites_query = new WP_Query( $suite_query_args );
		$hidden_query = new WP_Query( $hidden_query_args );
		$suite_view = isset( $_GET['mtal_suite_view'] ) && 'cards' === sanitize_key( wp_unslash( $_GET['mtal_suite_view'] ) ) ? 'cards' : 'table';

		echo '<div class="wrap">';
		echo '<h1>مدیریت سوئیت‌ها</h1>';
		echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&action=add' ) ) . '">افزودن سوئیت</a></p>';
		echo '<p>این فهرست، سوئیت‌هایی را نشان می‌دهد که در مدل مستقل MTAL ثبت شده‌اند. منبع عنوان، توضیحات و تصویر مطابق تنظیمات مرکزی MTAL تعیین می‌شود.</p>';
		$table_url = remove_query_arg( 'mtal_suite_view' );
		$cards_url = add_query_arg( 'mtal_suite_view', 'cards' );
		echo '<p class="mtal-suite-view-toggle"><a class="button ' . ( 'table' === $suite_view ? 'button-primary' : '' ) . '" href="' . esc_url( $table_url ) . '">نمای جدولی</a> <a class="button ' . ( 'cards' === $suite_view ? 'button-primary' : '' ) . '" href="' . esc_url( $cards_url ) . '">نمای کارتی</a></p>';
		if ( 'cards' === $suite_view ) {
			echo '<div class="mtal-suite-admin-cards" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px;margin:18px 0;">';
			foreach ( $suites_query->posts as $suite_card ) {
				$display_card = MTAL_Suite_Display_Resolver::get_data( $suite_card->ID );
				if ( ! $display_card ) { continue; }
				$source_card = 'native' === $source_mode ? null : MTAL_Suite_Registry::get_source_post( $suite_card->ID );
				$card_source_status = isset( $display_card['source_status'] ) ? $display_card['source_status'] : 'none';
				$card_image = ! empty( $display_card['image_id'] ) ? wp_get_attachment_image( $display_card['image_id'], 'medium', false, array( 'style' => 'width:100%;height:150px;object-fit:cover;border-radius:8px;' ) ) : '<div style="height:150px;display:grid;place-items:center;background:#f0f0f1;border-radius:8px;">بدون تصویر</div>';
				$card_edit = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&action=edit&suite_id=' . absint( $suite_card->ID ) );
				$card_calendar = add_query_arg( array( 'page' => self::CALENDAR_PAGE_SLUG, 'suite_id' => absint( $suite_card->ID ) ), admin_url( 'admin.php' ) );
				$card_discount = add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'discounts', 'suite_id' => absint( $suite_card->ID ) ), admin_url( 'admin.php' ) );
				$card_periodic = add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'periodic-discounts', 'suite_id' => absint( $suite_card->ID ) ), admin_url( 'admin.php' ) );
				$card_status = get_post_status_object( $suite_card->post_status );
				echo '<article style="padding:16px;border:1px solid #dcdcde;border-radius:10px;background:#fff;min-width:0;">' . $card_image . '<h2 style="font-size:16px;margin:12px 0 4px;">' . esc_html( $display_card['title'] ) . '</h2><p style="margin:0 0 10px;color:#646970;">شناسه MTAL: #' . absint( $suite_card->ID ) . ' · ' . esc_html( $card_status && ! empty( $card_status->label ) ? $card_status->label : $suite_card->post_status ) . '</p>';
				echo '<p>ظرفیت پایه: ' . absint( get_post_meta( $suite_card->ID, '_mtal_base_capacity', true ) ?: 2 ) . ' نفر · حداکثر: ' . absint( get_post_meta( $suite_card->ID, '_mtal_suite_max_capacity', true ) ?: 5 ) . ' نفر</p>';
				echo '<p>قیمت عادی: ' . esc_html( MTAL_Persian_Calendar::format_number_persian( absint( get_post_meta( $suite_card->ID, '_mtal_regular_price', true ) ) ) ) . ' · آخر هفته: ' . esc_html( MTAL_Persian_Calendar::format_number_persian( absint( get_post_meta( $suite_card->ID, '_mtal_weekend_price', true ) ) ) ) . '</p>';
				$card_source_label = 'native' === $source_mode ? 'مدیریت مستقل MTAL' : ( 'source_type_mismatch' === $card_source_status ? 'اتصال قدیمی — نیازمند بازبینی' : ( 'missing' === $card_source_status ? 'منبع قبلی در دسترس نیست' : ( $source_card ? get_the_title( $source_card ) . ' (#' . $source_card->ID . ')' : 'بدون اتصال' ) ) );
				echo '<p>منبع محتوا: ' . esc_html( $card_source_label ) . '</p>';
				echo '<p style="display:flex;flex-wrap:wrap;gap:6px;"><a class="button button-small" href="' . esc_url( $card_edit ) . '">ویرایش</a><a class="button button-small" href="' . esc_url( $card_calendar ) . '">تقویم</a><a class="button button-small" href="' . esc_url( $card_discount ) . '">تخفیف اقامت طولانی</a><a class="button button-small" href="' . esc_url( $card_periodic ) . '">تخفیف دوره‌ای</a></p></article>';
			}
			echo '</div>';
		} else {
			echo '<div style="overflow-x:auto;">';
		echo '<table class="widefat striped" style="min-width:1100px;">';
		echo '<thead><tr>';
		echo '<th style="width:280px;">سوئیت و مدیریت</th>';
		echo '<th style="width:180px;">مدیر مسئول</th>';
		echo '<th style="width:270px;">ظرفیت و قیمت‌گذاری</th>';
		echo '<th>منبع محتوا</th>';
		echo '<th style="width:120px;">وضعیت</th>';
		echo '</tr></thead><tbody>';

		if ( ! $suites_query->have_posts() ) {
			echo '<tr><td colspan="5">هنوز سوئیتی در مدل مستقل MTAL ثبت نشده است. برای شروع از دکمه «افزودن سوئیت» استفاده کنید.</td></tr>';
		} else {
			foreach ( $suites_query->posts as $suite ) {
				$display = MTAL_Suite_Display_Resolver::get_data( $suite->ID );
				if ( ! $display ) {
					continue;
				}

				$source_post = 'native' === $source_mode ? null : MTAL_Suite_Registry::get_source_post( $suite->ID );
				$source_label = 'native' === $source_mode ? 'مدیریت مستقل MTAL' : ( 'source_type_mismatch' === $display['source_status'] ? 'اتصال قدیمی — نیازمند بازبینی' : ( 'missing' === $display['source_status'] ? 'منبع قبلی در دسترس نیست' : '—' ) );
				if ( $source_post && 'valid' === $display['source_status'] ) {
					$source_type = get_post_type_object( $source_post->post_type );
					$source_name = $source_type && isset( $source_type->labels->singular_name )
						? $source_type->labels->singular_name
						: $source_post->post_type;
					$source_title = get_the_title( $source_post );
					$source_edit_url = get_edit_post_link( $source_post->ID, 'raw' );
					$source_label = esc_html( $source_name ) . ' #' . absint( $source_post->ID );
					if ( $source_edit_url && current_user_can( 'edit_post', $source_post->ID ) ) {
						$source_label = '<a href="' . esc_url( $source_edit_url ) . '">' . esc_html( $source_title ? $source_title : $source_name ) . '</a><br><small>' . esc_html( $source_name ) . ' #' . absint( $source_post->ID ) . '</small>';
					}
				}

				$status_object = get_post_status_object( $suite->post_status );
				$status_label = $status_object && ! empty( $status_object->label )
					? $status_object->label
					: $suite->post_status;

				$base_capacity = absint( get_post_meta( $suite->ID, '_mtal_base_capacity', true ) );
				$base_capacity = $base_capacity > 0 ? $base_capacity : 2;
				$max_capacity = absint( get_post_meta( $suite->ID, '_mtal_suite_max_capacity', true ) );
				$max_capacity = $max_capacity > 0 ? $max_capacity : 5;
				$regular_price = absint( get_post_meta( $suite->ID, '_mtal_regular_price', true ) );
				$weekend_price = absint( get_post_meta( $suite->ID, '_mtal_weekend_price', true ) );
				$extra_guest_price = absint( get_post_meta( $suite->ID, '_mtal_extra_guest_price', true ) );
				$manager_names = array();
				foreach ( MTAL_Suite_Registry::get_manager_ids( $suite->ID ) as $manager_id ) {
					$manager_user = get_userdata( $manager_id );
					if ( $manager_user && '' !== trim( (string) $manager_user->display_name ) ) {
						$manager_names[] = $manager_user->display_name;
					}
				}

				echo '<tr>';
				echo '<td style="vertical-align:middle;">';
				if ( ! empty( $display['image_id'] ) ) {
					echo wp_kses_post( wp_get_attachment_image( $display['image_id'], array( 72, 72 ), false, array( 'style' => 'width:72px;height:72px;object-fit:cover;border-radius:6px;float:right;margin-left:12px;' ) ) );
				} else {
					echo '<span style="display:inline-block;width:72px;height:72px;line-height:72px;text-align:center;background:#f0f0f1;border-radius:6px;float:right;margin-left:12px;color:#646970;">—</span>';
				}
				echo '<strong style="display:block;padding-top:5px;">' . esc_html( $display['title'] ) . '</strong>';
				echo '<small style="display:block;color:#646970;margin:4px 0;">شناسه MTAL: #' . absint( $suite->ID ) . ' · عنوان از ' . esc_html( 'override' === $display['title_source'] ? 'تنظیم اختصاصی' : ( 'source' === $display['title_source'] ? 'نوشته منبع' : 'رکورد MTAL' ) ) . '</small>';
				$edit_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&action=edit&suite_id=' . absint( $suite->ID ) );
				$calendar_url = add_query_arg( array( 'page' => self::CALENDAR_PAGE_SLUG, 'suite_id' => absint( $suite->ID ) ), admin_url( 'admin.php' ) );
				echo '<div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:7px;"><a class="button button-small" href="' . esc_url( $edit_url ) . '">ویرایش</a><a class="button button-small" href="' . esc_url( $calendar_url ) . '">مدیریت تقویم</a><a class="button button-small" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'discounts', 'suite_id' => absint( $suite->ID ) ), admin_url( 'admin.php' ) ) ) . '">تخفیف اقامت طولانی</a><a class="button button-small" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'periodic-discounts', 'suite_id' => absint( $suite->ID ) ), admin_url( 'admin.php' ) ) ) . '">تخفیف‌های دوره‌ای</a></div>';
				if ( ! $source_post ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-top:5px;">';
					wp_nonce_field( 'mtal_suite_hidden_' . $suite->ID . '_hide' );
					echo '<input type="hidden" name="action" value="mtal_toggle_suite_hidden"><input type="hidden" name="suite_id" value="' . absint( $suite->ID ) . '"><input type="hidden" name="hidden_mode" value="hide"><input type="hidden" name="redirect_to" value="' . esc_attr( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '"><button class="button button-small" type="submit">پنهان‌کردن</button></form>';
				}
				echo '<div style="clear:both;"></div></td>';
				$manager_label = $manager_names ? implode( '، ', $manager_names ) : 'بدون مدیر';
				echo '<td style="vertical-align:middle;line-height:1.9;">' . esc_html( $manager_label ) . '</td>';
				echo '<td style="vertical-align:middle;line-height:1.9;">';
				echo '<div>ظرفیت پایه: <strong>' . absint( $base_capacity ) . '</strong> نفر</div>';
				echo '<div>حداکثر گنجایش: <strong>' . absint( $max_capacity ) . '</strong> نفر</div>';
				echo '<div>قیمت عادی: <strong>' . esc_html( MTAL_Persian_Calendar::format_number_persian( $regular_price ) ) . '</strong></div>';
				echo '<div style="color:#646970;font-size:12px;">آخر هفته: ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $weekend_price ) ) . ' · نفر اضافه: ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $extra_guest_price ) ) . '</div>';
				echo '</td>';
				echo '<td style="vertical-align:middle;">' . $source_label . '</td>';
				echo '<td style="vertical-align:middle;">' . esc_html( $status_label ) . '</td>';
				echo '</tr>';
			}
		}

		echo '</tbody></table></div>';
		}

		if ( $hidden_query->have_posts() ) {
			echo '<h2 style="margin-top:28px;">سوئیت‌های پنهان</h2><p>این سوئیت‌ها در فهرست عمومی و مسیر رزرو جدید نمایش داده نمی‌شوند؛ اطلاعات آن‌ها محفوظ است.</p>';
			if ( 'cards' === $suite_view ) {
				echo '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px;">';
				foreach ( $hidden_query->posts as $hidden_suite ) {
					$hidden_display = MTAL_Suite_Display_Resolver::get_data( $hidden_suite->ID );
					$restore_url = admin_url( 'admin-post.php' );
					echo '<article style="padding:14px;border:1px solid #dcdcde;border-radius:10px;background:#fff;"><strong>' . esc_html( $hidden_display ? $hidden_display['title'] : get_the_title( $hidden_suite ) ) . '</strong><p>شناسه MTAL: #' . absint( $hidden_suite->ID ) . '</p>';
					echo '<p><a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&action=edit&suite_id=' . absint( $hidden_suite->ID ) ) ) . '">ویرایش</a> <a class="button button-small" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'discounts', 'suite_id' => absint( $hidden_suite->ID ) ), admin_url( 'admin.php' ) ) ) . '">تخفیف اقامت طولانی</a> <a class="button button-small" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'periodic-discounts', 'suite_id' => absint( $hidden_suite->ID ) ), admin_url( 'admin.php' ) ) ) . '">تخفیف‌های دوره‌ای</a></p><form method="post" action="' . esc_url( $restore_url ) . '">';
					wp_nonce_field( 'mtal_suite_hidden_' . $hidden_suite->ID . '_restore' );
					echo '<input type="hidden" name="action" value="mtal_toggle_suite_hidden"><input type="hidden" name="suite_id" value="' . absint( $hidden_suite->ID ) . '"><input type="hidden" name="hidden_mode" value="restore"><input type="hidden" name="redirect_to" value="' . esc_attr( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '"><button class="button button-small" type="submit">بازگردانی به پنل‌ها</button></form></article>';
				}
				echo '</div>';
			} else {
				echo '<div style="overflow-x:auto;"><table class="widefat striped"><thead><tr><th>سوئیت</th><th>شناسه MTAL</th><th>عملیات</th></tr></thead><tbody>';
				foreach ( $hidden_query->posts as $hidden_suite ) {
					$hidden_display = MTAL_Suite_Display_Resolver::get_data( $hidden_suite->ID );
					$restore_url = admin_url( 'admin-post.php' );
					echo '<tr><td>' . esc_html( $hidden_display ? $hidden_display['title'] : get_the_title( $hidden_suite ) ) . '</td><td>#' . absint( $hidden_suite->ID ) . '</td><td><a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&action=edit&suite_id=' . absint( $hidden_suite->ID ) ) ) . '">ویرایش</a> <a class="button button-small" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'discounts', 'suite_id' => absint( $hidden_suite->ID ) ), admin_url( 'admin.php' ) ) ) . '">تخفیف اقامت طولانی</a> <a class="button button-small" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'mtal_suite_action' => 'periodic-discounts', 'suite_id' => absint( $hidden_suite->ID ) ), admin_url( 'admin.php' ) ) ) . '">تخفیف‌های دوره‌ای</a> <form method="post" action="' . esc_url( $restore_url ) . '" style="display:inline-block;">';
					wp_nonce_field( 'mtal_suite_hidden_' . $hidden_suite->ID . '_restore' );
					echo '<input type="hidden" name="action" value="mtal_toggle_suite_hidden"><input type="hidden" name="suite_id" value="' . absint( $hidden_suite->ID ) . '"><input type="hidden" name="hidden_mode" value="restore"><input type="hidden" name="redirect_to" value="' . esc_attr( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '"><button class="button button-small" type="submit">بازگردانی به پنل‌ها</button></form></td></tr>';
				}
				echo '</tbody></table></div>';
			}
		}

		if ( $suites_query->max_num_pages > 1 ) {
			$base_url = add_query_arg(
				array(
					'page'  => self::PAGE_SLUG,
					'paged' => '%#%',
				),
				admin_url( 'admin.php' )
			);
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'      => $base_url,
						'format'    => '',
						'current'   => $paged,
						'total'     => (int) $suites_query->max_num_pages,
						'prev_text' => '« قبلی',
						'next_text' => 'بعدی »',
					)
				)
			);
			echo '</div></div>';
		}

		echo '</div>';
		wp_reset_postdata();
	}
}

MTAL_Suite_Admin::init();
