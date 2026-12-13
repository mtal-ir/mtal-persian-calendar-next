<?php
/**
 * Independent storage and operations for manager-created bookings and
 * historical stay records. These records are never WooCommerce orders.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Manual_Booking_Repository {

	const DB_VERSION = '2';
	const DB_VERSION_OPTION = 'mtal_manual_booking_db_version';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 2 );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_manual_bookings';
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
			notes text NULL,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY customer_id (customer_id),
			KEY suite_dates (suite_id,check_in,check_out),
			KEY financial_status (financial_status),
			KEY status (status)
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
			KEY source (source)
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
	public static function active_suite_dates( $suite_id ) {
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
				'SELECT check_in, check_out FROM ' . self::table_name() . ' WHERE suite_id = %d AND status = %s AND check_out > %s',
				$suite_id,
				'confirmed',
				$today_key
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

	private static function normalize_amount( $amount ) {
		$digits = preg_replace( '/[^0-9]/', '', strtr( (string) $amount, array(
			'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
			'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
		) ) );
		return absint( $digits );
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
		$phone = MTAL_Customer_Registry::normalize_phone( $args['phone'] ?? '' );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		$customer = MTAL_Customer_Registry::get_or_create_from_manager(
			$phone,
			$args['first_name'] ?? '',
			$args['last_name'] ?? '',
			get_current_user_id()
		);
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		$guests = isset( $args['guests'] ) ? absint( $args['guests'] ) : 0;
		if ( $guests < 1 ) {
			return new WP_Error( 'mtal_manual_booking_guests_invalid', 'تعداد مسافران معتبر نیست.' );
		}

		$lock = MTAL_Calendar_Lock::acquire_suite( $suite_id, 5 );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$quote = MTAL_Booking_Pricing::calculate_stay_price(
				$suite_id,
				$args['check_in'] ?? '',
				$args['check_out'] ?? '',
				$guests,
				0,
				3,
				true,
				0,
				true
			);
			if ( is_wp_error( $quote ) ) {
				return $quote;
			}
			$agreed_total = isset( $args['agreed_total'] ) && '' !== trim( (string) $args['agreed_total'] )
				? self::normalize_amount( $args['agreed_total'] )
				: absint( $quote['totalPrice'] );
			$now = current_time( 'mysql', true );
			$inserted = $wpdb->insert(
				self::table_name(),
				array(
					'customer_id' => absint( $customer->id ),
					'suite_id' => $suite_id,
					'check_in' => str_replace( '-', '/', (string) $args['check_in'] ),
					'check_out' => str_replace( '-', '/', (string) $args['check_out'] ),
					'guests' => $guests,
					'quoted_total' => absint( $quote['totalPrice'] ),
					'agreed_total' => $agreed_total,
					'financial_status' => $agreed_total > 0 ? 'unpaid' : 'settled',
					'status' => 'confirmed',
					'notes' => sanitize_textarea_field( $args['notes'] ?? '' ),
					'created_by' => get_current_user_id(),
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%d','%d','%s','%s','%d','%d','%d','%s','%s','%s','%d','%s','%s' )
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				return new WP_Error( 'mtal_manual_booking_save_failed', 'رزرو دستی ذخیره نشد.' );
			}
			return absint( $wpdb->insert_id );
		} finally {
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
		if ( $check_out['jdn'] > $today_jdn ) {
			return new WP_Error( 'mtal_history_must_be_past', 'سوابق تاریخی فقط برای اقامت‌هایی با تاریخ خروج گذشته قابل ثبت هستند.' );
		}
		$customer = MTAL_Customer_Registry::get_or_create_from_manager(
			$phone,
			$args['first_name'] ?? '',
			$args['last_name'] ?? '',
			get_current_user_id()
		);
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		$guests = max( 1, absint( $args['guests'] ?? 1 ) );
		$total = self::normalize_amount( $args['historical_total'] ?? 0 );
		if ( $total < 1 ) {
			return new WP_Error( 'mtal_history_amount_invalid', 'مبلغ تاریخی باید بیشتر از صفر باشد.' );
		}
		$source = sanitize_key( $args['source'] ?? 'in_person' );
		$sources = apply_filters( 'mtal_stay_history_sources', array( 'jabameh', 'jajiga', 'otaghak', 'shab', 'in_person', 'website', 'telephone' ) );
		if ( ! in_array( $source, $sources, true ) ) {
			return new WP_Error( 'mtal_history_source_invalid', 'منبع سابقه معتبر نیست.' );
		}
		$duplicate_id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::history_table_name() . ' WHERE phone = %s AND suite_id = %d AND check_in = %s AND check_out = %s LIMIT 1', $phone, $suite_id, str_replace( '-', '/', (string) $args['check_in'] ), str_replace( '-', '/', (string) $args['check_out'] ) ) );
		if ( $duplicate_id ) {
			return new WP_Error( 'mtal_history_duplicate', 'این اقامت با همین شماره، سوئیت و تاریخ قبلاً در آرشیو ثبت شده است (شناسه سابقه: ' . absint( $duplicate_id ) . ').' );
		}
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::history_table_name(),
			array(
				'customer_id' => absint( $customer->id ),
				'customer_first_name' => sanitize_text_field( ! empty( $args['first_name'] ) ? $args['first_name'] : $customer->first_name ),
				'customer_last_name' => sanitize_text_field( ! empty( $args['last_name'] ) ? $args['last_name'] : $customer->last_name ),
				'phone' => $phone,
				'suite_id' => $suite_id,
				'check_in' => str_replace( '-', '/', (string) ( $args['check_in'] ?? '' ) ),
				'check_out' => str_replace( '-', '/', (string) ( $args['check_out'] ?? '' ) ),
				'guests' => $guests,
				'historical_total' => $total,
				'source' => $source,
				'notes' => sanitize_textarea_field( $args['notes'] ?? '' ),
				'created_by' => get_current_user_id(),
				'created_at' => $now,
			)
		);
		if ( ! $wpdb->insert_id ) {
			return new WP_Error( 'mtal_history_save_failed', 'ثبت سابقه تاریخی انجام نشد.' );
		}
		return absint( $wpdb->insert_id );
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
