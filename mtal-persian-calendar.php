<?php
/**
 * Plugin Name: MTAL Booking
 * Description: افزونه مستقل تقویم جلالی برای انتخاب بازه دو‌تاریخی، مدیریت روزهای بسته و تعطیلات و قیمت‌گذاری؛ با ابزارک‌های المنتور و یکپارچگی با ووکامرس.
 * Version: 0.7.52-dev
 * Author: MTAL.IR
 * Author URI: https://mtal.ir
 * Text Domain: mtal-persian-calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MTAL_PC_VERSION', '0.7.52-dev' );
define( 'MTAL_PC_PATH', plugin_dir_path( __FILE__ ) );
define( 'MTAL_PC_URL', plugin_dir_url( __FILE__ ) );

final class MTAL_Persian_Calendar {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_typography_assets' ) );
		add_action( 'elementor/elements/categories_registered', array( $this, 'register_elementor_widget_category' ) );
		add_action( 'elementor/widgets/register', array( $this, 'register_elementor_widgets' ) );
		add_action( 'elementor_pro/forms/fields/register', array( $this, 'register_elementor_form_field' ) );

		add_action( 'wp_ajax_mtal_save_suite_calendar_rules', array( $this, 'ajax_save_suite_calendar_rules' ) );
		add_action( 'wp_ajax_mtal_get_suite_calendar_rules', array( $this, 'ajax_get_suite_calendar_rules' ) );
		add_action( 'wp_ajax_nopriv_mtal_get_suite_calendar_rules', array( $this, 'ajax_get_suite_calendar_rules' ) );
		add_action( 'wp_ajax_mtal_calculate_suite_price', array( $this, 'ajax_calculate_suite_price' ) );
		add_action( 'wp_ajax_nopriv_mtal_calculate_suite_price', array( $this, 'ajax_calculate_suite_price' ) );
		add_action( 'wp_ajax_mtal_search_available_suites', array( $this, 'ajax_search_available_suites' ) );
		add_action( 'wp_ajax_nopriv_mtal_search_available_suites', array( $this, 'ajax_search_available_suites' ) );
	}

	public static function normalize_date_list( $raw ) {
		$items = array();

		if ( is_array( $raw ) ) {
			$items = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$items = $decoded;
			} else {
				$items = preg_split( '/[\s,،\r\n]+/u', $raw );
			}
		}

		$clean = array();
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$str = trim( $item );
			if ( preg_match( '/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $str, $m ) ) {
				$jy = intval( $m[1] );
				$jm = intval( $m[2] );
				$jd = intval( $m[3] );
				if ( $jy >= 1300 && $jy <= 1500 && $jm >= 1 && $jm <= 12 && $jd >= 1 && $jd <= 31 ) {
					$formatted = sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
					$clean[ $formatted ] = $formatted;
				}
			}
		}

		$result = array_values( $clean );
		sort( $result );
		return $result;
	}

	public static function normalize_manual_prices( $raw ) {
		$map = array();
		if ( is_array( $raw ) ) {
			$map = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$map = $decoded;
			}
		}

		$clean = array();
		foreach ( $map as $date_key => $price_val ) {
			if ( ! is_string( $date_key ) ) {
				continue;
			}
			$k = trim( $date_key );
			if ( preg_match( '/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $k, $m ) ) {
				$formatted = sprintf( '%04d/%02d/%02d', intval( $m[1] ), intval( $m[2] ), intval( $m[3] ) );
				$price_num = max( 0, intval( preg_replace( '/[^\d]/', '', (string) $price_val ) ) );
				if ( $price_num > 0 ) {
					$clean[ $formatted ] = $price_num;
				}
			}
		}
		ksort( $clean );
		return $clean;
	}

	/**
	 * Resolve either an MTAL suite ID or a linked display-post ID to the
	 * independent MTAL suite record. Display-post IDs are accepted only as
	 * compatibility references; operational data is always read from MTAL.
	 */
	public static function resolve_suite_id( $reference_id ) {
		$reference_id = absint( $reference_id );
		if ( ! $reference_id ) { return 0; }
		if ( class_exists( 'MTAL_Suite_Identity_Resolver' ) ) {
			return MTAL_Suite_Identity_Resolver::resolve( $reference_id );
		}
		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) { return 0; }
		if ( MTAL_Suite_Registry::is_suite( $reference_id ) ) { return $reference_id; }
		return MTAL_Suite_Registry::get_suite_by_source( $reference_id );
	}

	/**
	 * Read operational calendar settings from the independent MTAL record.
	 *
	 * The legacy postId field remains the caller's reference ID for existing
	 * Elementor/JavaScript integrations. suiteId identifies the data owner.
	 */
	public static function get_suite_calendar_data( $reference_id ) {
		$reference_id = absint( $reference_id );
		$suite_id     = self::resolve_suite_id( $reference_id );
		$storage_id   = $suite_id;

		$blocked_meta      = $storage_id ? get_post_meta( $storage_id, '_mtal_blocked_dates', true ) : array();
		$holiday_meta      = $storage_id ? get_post_meta( $storage_id, '_mtal_holiday_dates', true ) : array();
		$manual_meta       = $storage_id ? get_post_meta( $storage_id, '_mtal_manual_prices', true ) : array();
		$regular_price     = $storage_id ? intval( get_post_meta( $storage_id, '_mtal_regular_price', true ) ) : 0;
		$weekend_price     = $storage_id ? intval( get_post_meta( $storage_id, '_mtal_weekend_price', true ) ) : 0;
		$base_capacity_raw = $storage_id ? get_post_meta( $storage_id, '_mtal_base_capacity', true ) : '';
		$base_capacity     = '' !== $base_capacity_raw ? max( 1, intval( $base_capacity_raw ) ) : 2;
		$extra_guest_price = $storage_id ? intval( get_post_meta( $storage_id, '_mtal_extra_guest_price', true ) ) : 0;
		$max_capacity_raw  = $storage_id ? get_post_meta( $storage_id, '_mtal_suite_max_capacity', true ) : '';
		$max_capacity      = '' !== $max_capacity_raw ? max( 1, intval( $max_capacity_raw ) ) : 5;

		return array(
			'postId'          => $reference_id,
			'suiteId'         => $suite_id,
			'blockedDates'    => self::normalize_date_list( $blocked_meta ),
			'holidayDates'    => self::normalize_date_list( $holiday_meta ),
			'manualPrices'    => self::normalize_manual_prices( $manual_meta ),
			'periodicDiscountCampaigns' => class_exists( 'MTAL_Booking_Periodic_Discount' ) ? MTAL_Booking_Periodic_Discount::get_campaigns( $suite_id ) : array(),
			'regularPrice'    => max( 0, $regular_price ),
			'weekendPrice'    => max( 0, $weekend_price ),
			'baseCapacity'    => $base_capacity,
			'extraGuestPrice' => max( 0, $extra_guest_price ),
			'maxCapacity'     => $max_capacity,
		);
	}

	/**
	 * Persist operational calendar settings to the independent MTAL record.
	 * The supplied ID may be a suite ID or its linked display-post ID.
	 */
	public static function save_suite_calendar_data( $reference_id, $data ) {
		$suite_id = self::resolve_suite_id( $reference_id );
		if ( ! $suite_id || ! is_array( $data ) ) {
			return false;
		}

		if ( array_key_exists( 'blockedDates', $data ) ) {
			update_post_meta( $suite_id, '_mtal_blocked_dates', self::normalize_date_list( $data['blockedDates'] ) );
		}
		if ( array_key_exists( 'holidayDates', $data ) ) {
			update_post_meta( $suite_id, '_mtal_holiday_dates', self::normalize_date_list( $data['holidayDates'] ) );
		}
		if ( array_key_exists( 'manualPrices', $data ) ) {
			update_post_meta( $suite_id, '_mtal_manual_prices', self::normalize_manual_prices( $data['manualPrices'] ) );
		}
		if ( array_key_exists( 'regularPrice', $data ) ) {
			update_post_meta( $suite_id, '_mtal_regular_price', max( 0, absint( $data['regularPrice'] ) ) );
		}
		if ( array_key_exists( 'weekendPrice', $data ) ) {
			update_post_meta( $suite_id, '_mtal_weekend_price', max( 0, absint( $data['weekendPrice'] ) ) );
		}
		if ( array_key_exists( 'baseCapacity', $data ) ) {
			update_post_meta( $suite_id, '_mtal_base_capacity', max( 1, absint( $data['baseCapacity'] ) ) );
		}
		if ( array_key_exists( 'extraGuestPrice', $data ) ) {
			update_post_meta( $suite_id, '_mtal_extra_guest_price', max( 0, absint( $data['extraGuestPrice'] ) ) );
		}
		if ( array_key_exists( 'maxCapacity', $data ) ) {
			update_post_meta( $suite_id, '_mtal_suite_max_capacity', max( 1, absint( $data['maxCapacity'] ) ) );
		}

		return true;
	}

	/**
	 * Load the shared typography policy throughout the WordPress admin.
	 * All MTAL components inherit the active admin/site font without bundling one.
	 */
	public function enqueue_admin_typography_assets() {
		$typography_path = MTAL_PC_PATH . 'assets/css/mtal-typography.css';
		wp_enqueue_style(
			'mtal-typography',
			MTAL_PC_URL . 'assets/css/mtal-typography.css',
			array(),
			file_exists( $typography_path ) ? (string) filemtime( $typography_path ) : MTAL_PC_VERSION
		);
	}

	public function enqueue_assets() {
		$typography_path = MTAL_PC_PATH . 'assets/css/mtal-typography.css';
		wp_enqueue_style(
			'mtal-typography',
			MTAL_PC_URL . 'assets/css/mtal-typography.css',
			array(),
			file_exists( $typography_path ) ? (string) filemtime( $typography_path ) : MTAL_PC_VERSION
		);

		wp_register_style(
			'mtal-persian-calendar-css',
			MTAL_PC_URL . 'assets/css/mtal-calendar.css',
			array(),
			(string) filemtime( MTAL_PC_PATH . 'assets/css/mtal-calendar.css' )
		);

		wp_register_script(
			'mtal-persian-calendar-engine',
			MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js',
			array(),
			MTAL_PC_VERSION,
			true
		);

		wp_register_script(
			'mtal-persian-calendar-init',
			MTAL_PC_URL . 'assets/js/datepicker-init.js',
			array( 'mtal-persian-calendar-engine' ),
			MTAL_PC_VERSION,
			true
		);

		wp_register_script(
			'mtal-availability-search',
			MTAL_PC_URL . 'assets/js/availability-search-widget.js',
			array( 'mtal-persian-calendar-engine', 'mtal-persian-calendar-init' ),
			MTAL_PC_VERSION,
			true
		);

		wp_register_script(
			'mtal-persian-calendar-display',
			MTAL_PC_URL . 'assets/js/calendar-display-widget.js',
			array( 'mtal-persian-calendar-init' ),
			MTAL_PC_VERSION,
			true
		);

		wp_register_style( 'mtal-all-reviews-modal', MTAL_PC_URL . 'assets/css/mtal-suite-all-reviews.css', array(), (string) filemtime( MTAL_PC_PATH . 'assets/css/mtal-suite-all-reviews.css' ) );
		wp_register_script( 'mtal-all-reviews-modal', MTAL_PC_URL . 'assets/js/mtal-suite-all-reviews.js', array(), (string) filemtime( MTAL_PC_PATH . 'assets/js/mtal-suite-all-reviews.js' ), true );
		wp_localize_script( 'mtal-all-reviews-modal', 'mtalAllReviewsConfig', array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) ) );
		wp_enqueue_style( 'mtal-all-reviews-modal' );
		wp_enqueue_script( 'mtal-all-reviews-modal' );

		$current_post_id = is_singular() ? get_the_ID() : 0;
		$current_suite_id = $current_post_id ? self::resolve_suite_id( $current_post_id ) : 0;
		$suite_data = $current_suite_id ? self::get_suite_calendar_data( $current_suite_id ) : false;
		if ( ! is_array( $suite_data ) || is_wp_error( $suite_data ) ) {
			$suite_data = array(
				'blockedDates' => array(),
				'holidayDates' => array(),
				'manualPrices' => array(),
				'periodicDiscountCampaigns' => array(),
				'regularPrice' => 0,
				'weekendPrice' => 0,
				'baseCapacity' => 2,
				'extraGuestPrice' => 0,
				'maxCapacity' => 5,
			);
		}

		wp_localize_script(
			'mtal-persian-calendar-init',
			'mtalCalendarConfig',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'isUserLoggedIn'  => is_user_logged_in(),
				'userId'          => get_current_user_id(),
				'loginUrl'        => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url(),
				'nonce'           => wp_create_nonce( 'mtal_calendar_rules_nonce' ),
				'maxMonths'       => 3,
				'postId'          => $current_suite_id,
				'blockedDates'    => $suite_data['blockedDates'],
				'holidayDates'    => $suite_data['holidayDates'],
				'manualPrices'    => $suite_data['manualPrices'],
				'periodicDiscountCampaigns' => $suite_data['periodicDiscountCampaigns'],
				'regularPrice'    => $suite_data['regularPrice'],
				'weekendPrice'    => $suite_data['weekendPrice'],
				'baseCapacity'    => $suite_data['baseCapacity'],
				'extraGuestPrice' => $suite_data['extraGuestPrice'],
				'maxGuests'       => $suite_data['maxCapacity'],
			)
		);
	}

	/**
	 * Convert a valid Jalali date to the same JDN used by the JavaScript calendar.
	 */
	public static function jalali_to_jdn( $jy, $jm, $jd ) {
		$epbase = $jy - ( $jy >= 0 ? 474 : 473 );
		$epyear = 474 + ( ( $epbase % 2820 ) + 2820 ) % 2820;
		return $jd
			+ ( $jm <= 7 ? ( $jm - 1 ) * 31 : ( $jm - 1 ) * 30 + 6 )
			+ intdiv( $epyear * 682 - 110, 2816 )
			+ ( $epyear - 1 ) * 365
			+ intdiv( $epbase, 2820 ) * 1029983
			+ 1948320;
	}

	public static function gregorian_to_jdn( $year, $month, $day ) {
		$a = intdiv( 14 - $month, 12 );
		$y = $year + 4800 - $a;
		$m = $month + 12 * $a - 3;
		return $day + intdiv( 153 * $m + 2, 5 ) + 365 * $y
			+ intdiv( $y, 4 ) - intdiv( $y, 100 ) + intdiv( $y, 400 ) - 32045;
	}

	private static function jdn_to_jalali( $jdn ) {
		$a = $jdn + 32044;
		$b = intdiv( 4 * $a + 3, 146097 );
		$c = $a - intdiv( 146097 * $b, 4 );
		$d = intdiv( 4 * $c + 3, 1461 );
		$e = $c - intdiv( 1461 * $d, 4 );
		$m = intdiv( 5 * $e + 2, 153 );
		$gy = 100 * $b + $d - 4800 + intdiv( $m, 10 );
		$jy = $gy - 621;
		if ( $jdn < self::jalali_to_jdn( $jy, 1, 1 ) ) {
			--$jy;
		} elseif ( $jdn >= self::jalali_to_jdn( $jy + 1, 1, 1 ) ) {
			++$jy;
		}
		$offset = $jdn - self::jalali_to_jdn( $jy, 1, 1 );
		if ( $offset < 186 ) {
			$jm = 1 + intdiv( $offset, 31 );
			$jd = ( $offset % 31 ) + 1;
		} else {
			$offset -= 186;
			$jm = 7 + intdiv( $offset, 30 );
			$jd = ( $offset % 30 ) + 1;
		}
		return array( $jy, $jm, $jd );
	}

	private static function normalize_jalali_input( $value ) {
		$value = strtr( (string) $value, array(
			'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
			'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
		) );
		if ( ! preg_match( '/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', trim( $value ), $m ) ) {
			return false;
		}
		$jy = (int) $m[1]; $jm = (int) $m[2]; $jd = (int) $m[3];
		if ( $jy < 1300 || $jy > 1500 || $jm < 1 || $jm > 12 ) {
			return false;
		}
		$leap = self::jalali_to_jdn( $jy + 1, 1, 1 ) - self::jalali_to_jdn( $jy, 1, 1 ) === 366;
		$month_days = $jm <= 6 ? 31 : ( $jm <= 11 ? 30 : ( $leap ? 30 : 29 ) );
		if ( $jd < 1 || $jd > $month_days ) {
			return false;
		}
		return array( 'jy' => $jy, 'jm' => $jm, 'jd' => $jd, 'jdn' => self::jalali_to_jdn( $jy, $jm, $jd ), 'slash' => sprintf( '%04d/%02d/%02d', $jy, $jm, $jd ) );
	}


	/**
	 * Public date helpers used by the booking workflow.
	 */
	public static function normalize_booking_date( $value ) {
		return self::normalize_jalali_input( $value );
	}

	public static function booking_jdn_to_jalali( $jdn ) {
		return self::jdn_to_jalali( $jdn );
	}

	/**
	 * Convert visible numeric text to Persian digits without changing stored values.
	 *
	 * @param mixed $value Display value.
	 * @return string
	 */
	public static function to_persian_digits( $value ) {
		return strtr( (string) $value, array(
			'0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
			'5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
			'٠' => '۰', '١' => '۱', '٢' => '۲', '٣' => '۳', '٤' => '۴',
			'٥' => '۵', '٦' => '۶', '٧' => '۷', '٨' => '۸', '٩' => '۹',
		) );
	}

	/**
	 * Format a visible number with the site's separators and Persian digits.
	 *
	 * @param int|float $number Numeric value.
	 * @param int       $decimals Number of decimal places.
	 * @return string
	 */
	public static function format_number_persian( $number, $decimals = 0 ) {
		$decimals  = max( 0, absint( $decimals ) );
		$formatted = function_exists( 'number_format_i18n' )
			? number_format_i18n( (float) $number, $decimals )
			: number_format( (float) $number, $decimals );
		return self::to_persian_digits( $formatted );
	}

	/**
	 * Format a WooCommerce price for display using Persian digits.
	 * The returned HTML structure from WooCommerce is preserved.
	 *
	 * @param int|float $price Price value.
	 * @param array     $args WooCommerce price arguments.
	 * @return string
	 */
	/**
	 * Convert digits in visible HTML text nodes without changing markup or entities.
	 * WooCommerce currency symbols may be encoded as numeric HTML entities; a plain
	 * digit replacement would corrupt the hexadecimal digits inside those entities.
	 *
	 * @param string $html HTML fragment returned by WooCommerce.
	 * @return string
	 */
	private static function to_persian_digits_in_html( $html ) {
		$formatted = preg_replace_callback(
			'/(<[^>]*>|&(?:#(?:[0-9]+|[xX][0-9A-Fa-f]+)|[A-Za-z][A-Za-z0-9]+);)|([^<]+)/u',
			static function ( $matches ) {
				if ( isset( $matches[1] ) && '' !== $matches[1] ) {
					return $matches[1];
				}
				return self::to_persian_digits( isset( $matches[2] ) ? $matches[2] : '' );
			},
			(string) $html
		);

		return null === $formatted ? (string) $html : $formatted;
	}

	public static function format_price_persian( $price, $args = array() ) {
		if ( function_exists( 'wc_price' ) ) {
			return self::to_persian_digits_in_html( wc_price( $price, $args ) );
		}
		return self::format_number_persian( $price );
	}

	/**
	 * Format a WooCommerce/WordPress date-time using the Jalali calendar.
	 *
	 * @param DateTimeInterface|null $datetime Date in the WordPress site timezone.
	 * @return string
	 */
	public static function format_jalali_datetime( $datetime ) {
		if ( ! $datetime instanceof DateTimeInterface ) {
			return '';
		}
		$year  = (int) $datetime->format( 'Y' );
		$month = (int) $datetime->format( 'n' );
		$day   = (int) $datetime->format( 'j' );
		$jdn   = self::gregorian_to_jdn( $year, $month, $day );
		$jalali = self::jdn_to_jalali( $jdn );
		$value = sprintf(
			'%04d/%02d/%02d %02d:%02d',
			$jalali[0],
			$jalali[1],
			$jalali[2],
			(int) $datetime->format( 'H' ),
			(int) $datetime->format( 'i' )
		);
		return strtr( $value, array(
			'0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
			'5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
		) );
	}

	/**
	 * Recalculate a stay on the server before creating a WooCommerce order.
	 *
	 * @return array|WP_Error
	 */
	public static function calculate_stay_price( $post_id, $check_in, $check_out, $guests, $booking_order_id = 0 ) {
		if ( ! class_exists( 'MTAL_Booking_Pricing' ) ) {
			return new WP_Error( 'mtal_pricing_engine_unavailable', 'موتور محاسبه قیمت در دسترس نیست.' );
		}
		return MTAL_Booking_Pricing::calculate_stay_price( $post_id, $check_in, $check_out, $guests, $booking_order_id, 3 );
	}

	public function ajax_calculate_suite_price() {
		check_ajax_referer( 'mtal_calendar_rules_nonce', 'nonce' );
		$reference_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$suite_id = self::resolve_suite_id( $reference_id );
		$source_post = $suite_id && class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_source_post( $suite_id ) : null;
		$suite_is_public = $suite_id && class_exists( 'MTAL_Suite_Display_Resolver' ) ? MTAL_Suite_Display_Resolver::is_published( $suite_id ) : false;
		$can_preview = $suite_id && current_user_can( 'edit_post', $suite_id );
		if ( ! $can_preview && $source_post ) { $can_preview = current_user_can( 'edit_post', $source_post->ID ); }
		if ( ! $suite_id || ( ! $suite_is_public && ! $can_preview ) ) {
			wp_send_json_error( array( 'message' => 'سوئیت معتبر یا در دسترس نیست.' ), 404 );
		}

		$booking_order_id = 0;
		if ( class_exists( 'MTAL_Booking_Workflow' ) ) {
			$booking_order_id = MTAL_Booking_Workflow::get_valid_active_booking_order_id(
				isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0,
				$suite_id
			);
		}

		$requested_check_in = isset( $_POST['check_in'] ) ? sanitize_text_field( wp_unslash( $_POST['check_in'] ) ) : '';
		$requested_check_out = isset( $_POST['check_out'] ) ? sanitize_text_field( wp_unslash( $_POST['check_out'] ) ) : '';
		$requested_guests = isset( $_POST['guests'] ) ? absint( $_POST['guests'] ) : 0;

		// Once a customer request is registered, customer-side price requests may
		// only recalculate the exact stay and guest count stored on that order.
		// This applies while awaiting manager review and after approval. Manager
		// edits use the dedicated authorized reservation-edit endpoints.
		if ( $booking_order_id ) {
			$active_order = wc_get_order( $booking_order_id );
			if ( $active_order && in_array( $active_order->get_status(), array( 'mtal-pending', 'pending' ), true ) ) {
				$saved_check_in = self::normalize_booking_date( (string) $active_order->get_meta( '_mtal_booking_check_in' ) );
				$saved_check_out = self::normalize_booking_date( (string) $active_order->get_meta( '_mtal_booking_check_out' ) );
				$posted_check_in = self::normalize_booking_date( $requested_check_in );
				$posted_check_out = self::normalize_booking_date( $requested_check_out );
				$saved_guests = max( 1, absint( $active_order->get_meta( '_mtal_booking_guests' ) ) );
				if ( ! $saved_check_in || ! $saved_check_out || ! $posted_check_in || ! $posted_check_out
					|| (int) $saved_check_in['jdn'] !== (int) $posted_check_in['jdn']
					|| (int) $saved_check_out['jdn'] !== (int) $posted_check_out['jdn']
					|| $saved_guests !== $requested_guests ) {
					wp_send_json_error( array( 'message' => 'درخواست رزرو ثبت شده است؛ تغییر تاریخ یا تعداد نفرات از طرف مسافر تا تعیین تکلیف درخواست امکان‌پذیر نیست.' ), 409 );
				}
			}
		}

		$max_months = isset( $_POST['max_months'] ) ? min( 3, max( 1, absint( $_POST['max_months'] ) ) ) : 3;
		$price = MTAL_Booking_Pricing::calculate_stay_price(
			$suite_id,
			$requested_check_in,
			$requested_check_out,
			$requested_guests,
			$booking_order_id,
			$max_months,
			true
		);

		if ( is_wp_error( $price ) ) {
			wp_send_json_error( array( 'message' => $price->get_error_message() ), 400 );
		}

		wp_send_json_success( $price );
	}

	public function ajax_get_suite_calendar_rules() {
		$reference_id = isset( $_REQUEST['post_id'] ) ? absint( $_REQUEST['post_id'] ) : 0;
		$suite_id = self::resolve_suite_id( $reference_id );
		if ( ! $suite_id ) {
			wp_send_json_error( array( 'message' => 'سوئیت معتبر نیست.' ), 404 );
		}
		// Resolve any valid booking exception first, then use the canonical
		// calendar snapshot service for rules and active holds.
		$booking_order_id = class_exists( 'MTAL_Booking_Workflow' )
			? MTAL_Booking_Workflow::get_valid_active_booking_order_id(
				isset( $_REQUEST['order_id'] ) ? absint( $_REQUEST['order_id'] ) : 0,
				$suite_id
			)
			: 0;
		$data = class_exists( 'MTAL_Calendar_Data' )
			? MTAL_Calendar_Data::get_snapshot( $suite_id, $booking_order_id )
			: new WP_Error( 'mtal_calendar_snapshot_unavailable', 'سرویس یکپارچه تقویم در دسترس نیست.' );
		if ( is_wp_error( $data ) ) {
			wp_send_json_error( array( 'message' => $data->get_error_message() ), 500 );
		}
		$data['postId'] = $reference_id;
		$data['blockedDates'] = array_values( array_unique( array_merge( $data['blockedDates'], $data['heldDates'] ) ) );
		unset( $data['heldDates'] );
		wp_send_json_success( $data );
	}

	/**
	 * Search all visible suites against the authoritative booking calculation.
	 * The checkout date is exclusive, matching the booking workflow's night loop.
	 */
	public function ajax_search_available_suites() {
		check_ajax_referer( 'mtal_calendar_rules_nonce', 'nonce' );

		$check_in  = self::normalize_jalali_input( isset( $_POST['check_in'] ) ? wp_unslash( $_POST['check_in'] ) : '' );
		$check_out = self::normalize_jalali_input( isset( $_POST['check_out'] ) ? wp_unslash( $_POST['check_out'] ) : '' );
		if ( ! $check_in || ! $check_out || $check_out['jdn'] <= $check_in['jdn'] || ( $check_out['jdn'] - $check_in['jdn'] ) > 94 ) {
			wp_send_json_error( array( 'message' => 'تاریخ ورود و خروج معتبر نیست.' ), 400 );
		}

		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) {
			wp_send_json_success( array( 'suites' => array() ) );
		}

		$query = new WP_Query(
			array(
				'post_type'              => MTAL_Suite_Registry::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);

		$available = array();
		$date_error = null;
		foreach ( $query->posts as $suite_id ) {
			$suite_id = absint( $suite_id );
			if ( MTAL_Suite_Registry::is_hidden( $suite_id ) ) {
				continue;
			}

			if ( ! class_exists( 'MTAL_Suite_Display_Resolver' ) || ! MTAL_Suite_Display_Resolver::is_published( $suite_id ) ) { continue; }
			// Reuse the same server-side validation as an actual booking attempt.
			$availability = self::calculate_stay_price( $suite_id, $check_in['slash'], $check_out['slash'], 1 );
			if ( is_wp_error( $availability ) ) {
				if ( in_array( $availability->get_error_code(), array( 'mtal_invalid_dates', 'mtal_dates_outside_horizon' ), true ) && ! $date_error ) {
					$date_error = $availability;
				}
				continue;
			}

			$display = MTAL_Suite_Display_Resolver::get_data( $suite_id );
			if ( ! $display || empty( $display['is_published'] ) ) { continue; }
			$suite_data = self::get_suite_calendar_data( $suite_id );
			$available[] = array(
				'title' => $display['title'],
				'imageUrl' => $display['image_url'],
				'url' => $display['permalink'],
				'maxCapacity' => (int) $suite_data['maxCapacity'],
				'suiteId' => $suite_id,
			);
		}

		if ( empty( $available ) && $date_error ) {
			wp_send_json_error( array( 'message' => $date_error->get_error_message() ), 400 );
		}

		usort(
			$available,
			static function ( $a, $b ) {
				return absint( $a['suiteId'] ) <=> absint( $b['suiteId'] );
			}
		);
		wp_send_json_success( array( 'suites' => $available ) );
	}

	public function ajax_save_suite_calendar_rules() {
		check_ajax_referer( 'mtal_calendar_rules_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$is_mtal_suite = $post_id && class_exists( 'MTAL_Suite_Registry' ) && MTAL_Suite_Registry::is_suite( $post_id );
		$can_manage_suite = $is_mtal_suite && class_exists( 'MTAL_Booking_Admin' ) && MTAL_Booking_Admin::current_user_can_manage_bookings( $post_id );
		$is_accommodation_manager = class_exists( 'MTAL_Accommodation_Manager_Role' ) && MTAL_Accommodation_Manager_Role::is_role_user();
		$can_edit_legacy_post = $post_id && ! $is_mtal_suite && current_user_can( 'edit_posts' ) && current_user_can( 'edit_post', $post_id ) && ( current_user_can( 'manage_options' ) || ! $is_accommodation_manager );
		if ( ! $can_manage_suite && ! $can_edit_legacy_post ) {
			wp_send_json_error( array( 'message' => 'شناسه سوئیت نامعتبر یا بدون مجوز است.' ), 403 );
		}

		$blocked_dates = self::normalize_date_list( isset( $_POST['blocked_dates'] ) ? wp_unslash( $_POST['blocked_dates'] ) : array() );
		$holiday_dates = self::normalize_date_list( isset( $_POST['holiday_dates'] ) ? wp_unslash( $_POST['holiday_dates'] ) : array() );
		$manual_prices = self::normalize_manual_prices( isset( $_POST['manual_prices'] ) ? wp_unslash( $_POST['manual_prices'] ) : array() );
		$suite_lock = false;
		if ( $is_mtal_suite ) {
			$suite_lock = MTAL_Calendar_Lock::acquire_suite( $post_id, 5 );
			if ( is_wp_error( $suite_lock ) ) {
				wp_send_json_error( array( 'message' => $suite_lock->get_error_message() ), 409 );
			}
		}

		$response = array(
			'success' => false,
			'code'    => 500,
			'data'    => array( 'message' => 'ذخیره تنظیمات تقویم انجام نشد.' ),
		);
		try {
			if ( $is_mtal_suite && class_exists( 'MTAL_Booking_Workflow' ) ) {
				// Read current rules and active holds only after acquiring the shared
				// suite lock, then preserve existing rules on reserved stay nights.
				$current_rules = self::get_suite_calendar_data( $post_id );
				$reserved_dates = MTAL_Booking_Workflow::active_held_dates( $post_id );
				$blocked_map = array_fill_keys( $blocked_dates, true );
				$holiday_map = array_fill_keys( $holiday_dates, true );

				foreach ( $reserved_dates as $reserved_date ) {
					if ( in_array( $reserved_date, $current_rules['blockedDates'], true ) ) {
						$blocked_map[ $reserved_date ] = true;
					} else {
						unset( $blocked_map[ $reserved_date ] );
					}
					if ( in_array( $reserved_date, $current_rules['holidayDates'], true ) ) {
						$holiday_map[ $reserved_date ] = true;
					} else {
						unset( $holiday_map[ $reserved_date ] );
					}
					if ( array_key_exists( $reserved_date, $current_rules['manualPrices'] ) ) {
						$manual_prices[ $reserved_date ] = $current_rules['manualPrices'][ $reserved_date ];
					} else {
						unset( $manual_prices[ $reserved_date ] );
					}
				}

				$blocked_dates = array_keys( $blocked_map );
				$holiday_dates = array_keys( $holiday_map );
				sort( $blocked_dates );
				sort( $holiday_dates );
				ksort( $manual_prices );
			}

			$saved = self::save_suite_calendar_data(
				$post_id,
				array(
					'blockedDates' => $blocked_dates,
					'holidayDates' => $holiday_dates,
					'manualPrices' => $manual_prices,
				)
			);
			if ( ! $saved ) {
				$response = array(
					'success' => false,
					'code'    => 404,
					'data'    => array( 'message' => 'برای این نوشته، سوئیت مستقل MTAL پیدا نشد.' ),
				);
			} else {
				$response_data = self::get_suite_calendar_data( $post_id );
				if ( $is_mtal_suite && class_exists( 'MTAL_Booking_Workflow' ) ) {
					$response_data['reservedDates'] = MTAL_Booking_Workflow::active_held_dates( $post_id );
				}
				$response = array(
					'success' => true,
					'code'    => 200,
					'data'    => array(
						'message' => 'تنظیمات تقویم و روزها با موفقیت در مدل مستقل MTAL ذخیره شد.',
						'data'    => $response_data,
					),
				);
			}
		} finally {
			if ( $suite_lock ) {
				MTAL_Calendar_Lock::release_suite( $suite_lock );
			}
		}

		if ( $response['success'] ) {
			wp_send_json_success( $response['data'] );
		}
		wp_send_json_error( $response['data'], $response['code'] );
	}

	public function register_elementor_widget_category( $elements_manager ) {
		$elements_manager->add_category(
			'mtal-booking',
			array(
				'title' => esc_html__( 'MTAL Booking', 'mtal-persian-calendar' ),
				'icon'  => 'eicon-calendar',
			)
		);
	}

	public function register_elementor_widgets( $widgets_manager ) {
		$widget_file = MTAL_PC_PATH . 'includes/class-mtal-inline-calendar-widget.php';
		if ( file_exists( $widget_file ) ) {
			require_once $widget_file;
			if ( class_exists( '\MTAL_Inline_Calendar_Widget' ) ) {
				$widgets_manager->register( new \MTAL_Inline_Calendar_Widget() );
			}
		}

		$display_widget_file = MTAL_PC_PATH . 'includes/class-mtal-calendar-display-widget.php';
		if ( file_exists( $display_widget_file ) ) {
			require_once $display_widget_file;
			if ( class_exists( '\MTAL_Calendar_Display_Widget' ) ) {
				$widgets_manager->register( new \MTAL_Calendar_Display_Widget() );
			}
		}

		$reviews_widget_file = MTAL_PC_PATH . 'includes/class-mtal-suite-reviews-widget.php';
		if ( file_exists( $reviews_widget_file ) ) {
			require_once $reviews_widget_file;
			if ( class_exists( '\MTAL_Suite_Reviews_Widget' ) ) {
				$widgets_manager->register( new \MTAL_Suite_Reviews_Widget() );
			}
		}

		$all_reviews_widget_file = MTAL_PC_PATH . 'includes/class-mtal-suite-all-reviews-widget.php';
		if ( file_exists( $all_reviews_widget_file ) ) {
			require_once $all_reviews_widget_file;
			if ( class_exists( '\\MTAL_Suite_All_Reviews_Widget' ) ) {
				$widgets_manager->register( new \MTAL_Suite_All_Reviews_Widget() );
			}
		}

		$search_widget_file = MTAL_PC_PATH . 'includes/class-mtal-availability-search-widget.php';
		if ( file_exists( $search_widget_file ) ) {
			require_once $search_widget_file;
			if ( class_exists( '\MTAL_Availability_Search_Widget' ) ) {
				$widgets_manager->register( new \MTAL_Availability_Search_Widget() );
			}
		}

		// Legacy Elementor admin settings widget intentionally removed; WordPress admin is the single settings source.
	}

	public function register_elementor_form_field( $form_fields_registrar ) {
		$field_file = MTAL_PC_PATH . 'includes/class-mtal-elementor-form-field.php';
		if ( file_exists( $field_file ) ) {
			require_once $field_file;
			if ( class_exists( '\MTAL_Elementor_Form_Field' ) ) {
				$form_fields_registrar->register( new \MTAL_Elementor_Form_Field() );
			}
		}
	}
}

require_once MTAL_PC_PATH . 'includes/class-mtal-admin-menu.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-source-settings.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-registry.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-identity-resolver.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-display-resolver.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-setup.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-public-page.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-pricing.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-pricing-snapshot.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-long-stay-discount.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-periodic-discount.php';
MTAL_Suite_Registry::init();
MTAL_Admin_Menu::init();

require_once MTAL_PC_PATH . 'includes/integrations/class-mtal-identity-provider-interface.php';
require_once MTAL_PC_PATH . 'includes/integrations/class-mtal-nias-identity-provider.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-integration.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-customer-identity-operations.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-customer-account-mapping-policy.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-legacy-mapping-reconciliation.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-customer-registry.php';
MTAL_Customer_Registry::init();
require_once MTAL_PC_PATH . 'includes/class-mtal-customer-identity-admin.php';
MTAL_Customer_Identity_Admin::init();
require_once MTAL_PC_PATH . 'includes/class-mtal-customer-identity-resolution-recovery.php';
MTAL_Customer_Identity_Resolution_Recovery::init();
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-variable-builder.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-recipient-resolver.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-notification-provider-interface.php';
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-communication-provider-interface.php';
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-wp-mail-provider.php';
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-sms-provider.php';
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-communication.php';
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-otp-storage.php';
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-otp.php';
MTAL_Account_OTP::init();
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-identity-resolver.php';
require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-auth.php';
MTAL_Account_Auth::init();
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-otp-test-harness.php';
	require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-otp-boundary-harness.php';
	require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-auth-test-harness.php';
	require_once MTAL_PC_PATH . 'includes/account/class-mtal-account-identity-resolver-cli.php';
	require_once MTAL_PC_PATH . 'includes/class-mtal-lmr-database-integration-harness.php';
}
require_once MTAL_PC_PATH . 'includes/integrations/class-mtal-payamito-sms-provider.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-sms-log-storage.php';
add_action( 'init', array( 'MTAL_SMS_Log_Storage', 'maybe_upgrade' ), 1 );
require_once MTAL_PC_PATH . 'includes/class-mtal-sms-log-admin.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-notification-storage.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-notification.php';
MTAL_Notification::init();
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-event-dispatcher.php';
MTAL_Booking_Event_Dispatcher::init();
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-notification-worker.php';
MTAL_Booking_Notification_Worker::init();
require_once MTAL_PC_PATH . 'includes/class-mtal-calendar-lock.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-workflow.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-form.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-calendar-data.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-manual-booking-repository.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-lifecycle.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-manual-booking-lifecycle-bridge.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-edit-reservations.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-reviews.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-admin.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-booking-refunds.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-my-account-bookings.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-customer-account-bookings.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-my-account-suites.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-admin.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-accommodation-manager-role.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-suite-review-management.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-github-updater.php';
require_once MTAL_PC_PATH . 'includes/class-mtal-my-account-panel.php';
register_activation_hook( __FILE__, array( 'MTAL_Customer_Registry', 'create_table' ) );
register_activation_hook( __FILE__, array( 'MTAL_Manual_Booking_Repository', 'create_tables' ) );
register_activation_hook( __FILE__, array( 'MTAL_Manual_Booking_Repository', 'activate' ) );
register_activation_hook( __FILE__, array( 'MTAL_Suite_Registry', 'activate' ) );
register_activation_hook( __FILE__, array( 'MTAL_Notification_Storage', 'create_table' ) );
register_activation_hook( __FILE__, array( 'MTAL_Account_OTP_Storage', 'create_tables' ) );
register_activation_hook( __FILE__, array( 'MTAL_My_Account_Bookings', 'activate' ) );
register_activation_hook( __FILE__, array( 'MTAL_Customer_Account_Bookings', 'activate' ) );
register_activation_hook( __FILE__, array( 'MTAL_Suite_Reviews', 'activate' ) );
register_activation_hook( __FILE__, array( 'MTAL_My_Account_Suites', 'activate' ) );
MTAL_Persian_Calendar::instance();
MTAL_My_Account_Panel::init();