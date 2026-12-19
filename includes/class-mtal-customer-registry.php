<?php
/**
 * Canonical MTAL customer identity registry.
 *
 * A normalized mobile number is the shared lookup key across online bookings,
 * manager-entered bookings and historical records. A phone number entered by
 * staff is not proof of ownership and never links a WordPress account.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Customer_Registry {

	const DB_VERSION = '2';
	const DB_VERSION_OPTION = 'mtal_customer_registry_db_version';

	public static function init() {
		add_action( 'wp_ajax_mtal_customer_lookup', array( __CLASS__, 'ajax_lookup' ) );
		add_action( 'wp_login', array( __CLASS__, 'handle_user_login' ), 99, 2 );
		// Recheck on authenticated account visits as well: some identity plugins
		// complete mobile verification after the original login request.
		add_action( 'wp', array( __CLASS__, 'handle_account_access' ), 20 );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 1 );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mtal_customers';
	}

	public static function maybe_upgrade() {
		if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
			return;
		}
		self::create_table();
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			phone varchar(20) NOT NULL,
			wp_user_id bigint(20) unsigned NULL DEFAULT NULL,
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			phone_verified_at datetime NULL DEFAULT NULL,
			phone_verified_provider varchar(100) NOT NULL DEFAULT '',
			created_via varchar(40) NOT NULL DEFAULT 'manager',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY phone (phone),
			UNIQUE KEY wp_user_id (wp_user_id),
			KEY created_via (created_via)
		) {$charset_collate};";
		dbDelta( $sql );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Normalize Iranian mobile formats to 09xxxxxxxxx.
	 *
	 * @return string|WP_Error
	 */
	public static function normalize_phone( $raw ) {
		if ( ! is_scalar( $raw ) ) {
			return new WP_Error( 'mtal_customer_phone_invalid', 'شماره موبایل معتبر نیست.' );
		}
		$phone = strtr(
			trim( (string) $raw ),
			array(
				'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
				'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
			)
		);
		$phone = preg_replace( '/[^0-9]/', '', $phone );
		if ( 14 === strlen( $phone ) && 0 === strpos( $phone, '0098' ) ) {
			$phone = '0' . substr( $phone, 4 );
		} elseif ( 12 === strlen( $phone ) && 0 === strpos( $phone, '98' ) ) {
			$phone = '0' . substr( $phone, 2 );
		} elseif ( 10 === strlen( $phone ) && '9' === substr( $phone, 0, 1 ) ) {
			$phone = '0' . $phone;
		}
		if ( ! preg_match( '/^09[0-9]{9}$/', $phone ) ) {
			return new WP_Error( 'mtal_customer_phone_invalid', 'شماره موبایل باید یک شماره معتبر ایران باشد.' );
		}
		return $phone;
	}

	public static function get_by_phone( $raw_phone ) {
		global $wpdb;
		$phone = self::normalize_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE phone = %s LIMIT 1", $phone ) );
	}

	public static function get_by_id( $customer_id ) {
		global $wpdb;
		$customer_id = absint( $customer_id );
		if ( ! $customer_id ) {
			return false;
		}
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $customer_id ) );
	}

	public static function get_by_user_id( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE wp_user_id = %d LIMIT 1", $user_id ) );
	}

	/**
	 * Create or retrieve a customer from a staff-entered number.
	 * Existing non-empty profile values are never overwritten by a lookup.
	 *
	 * @return object|WP_Error
	 */
	public static function get_or_create_from_manager( $raw_phone, $first_name = '', $last_name = '', $created_by = 0 ) {
		global $wpdb;
		$phone = self::normalize_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}
		$table = self::table_name();
		$now = current_time( 'mysql', true );
		$first_name = sanitize_text_field( (string) $first_name );
		$last_name = sanitize_text_field( (string) $last_name );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (phone, first_name, last_name, created_via, created_by, created_at, updated_at)
				VALUES (%s, %s, %s, 'manager', %d, %s, %s)",
				$phone,
				$first_name,
				$last_name,
				absint( $created_by ),
				$now,
				$now
			)
		);
		$customer = self::get_by_phone( $phone );
		if ( ! $customer ) {
			return new WP_Error( 'mtal_customer_save_failed', 'پروفایل مشتری ذخیره یا بازیابی نشد.' );
		}
		$updates = array();
		if ( '' === (string) $customer->first_name && '' !== $first_name ) {
			$updates['first_name'] = $first_name;
		}
		if ( '' === (string) $customer->last_name && '' !== $last_name ) {
			$updates['last_name'] = $last_name;
		}
		if ( ! empty( $updates ) ) {
			$updates['updated_at'] = $now;
			$wpdb->update( $table, $updates, array( 'id' => absint( $customer->id ) ) );
			$customer = self::get_by_phone( $phone );
		}
		return $customer;
	}

	/**
	 * Link the current user's canonical Registry profile only after the active
	 * identity provider independently confirms the user's mobile number.
	 *
	 * Guest MTAL orders for this exact profile are then attached through WooCommerce
	 * CRUD. Conflicts stop the entire linking operation for manual review.
	 *
	 * @return object|WP_Error|false
	 */
	public static function link_current_verified_user( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( ! $user_id || ! class_exists( 'MTAL_Integration' ) ) {
			return false;
		}

		$verified_phone = MTAL_Integration::get_verified_mobile( $user_id );
		$provider_id = MTAL_Integration::get_identity_provider_id();
		if ( is_wp_error( $provider_id ) ) {
			return $provider_id;
		}
		if ( is_wp_error( $verified_phone ) ) {
			return $verified_phone;
		}
		$phone = self::normalize_phone( $verified_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$lock_name = 'mtal_customer_' . substr( md5( $wpdb->prefix . '|' . $phone ), 0, 40 );
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $acquired ) {
			return new WP_Error( 'mtal_customer_link_busy', 'اتصال پروفایل مشتری هم‌زمان در حال انجام است؛ دوباره تلاش کنید.' );
		}

		try {
			$existing_user_record = self::get_by_user_id( $user_id );
			if ( $existing_user_record && $phone !== (string) $existing_user_record->phone ) {
				return new WP_Error(
					'mtal_customer_phone_change_requires_review',
					'شماره تأییدشده حساب تغییر کرده است؛ اتصال سوابق قبلی به شماره جدید نیازمند بررسی و تأیید جداگانه است.'
				);
			}

			$customer = self::get_by_phone( $phone );
			if ( is_wp_error( $customer ) ) {
				return $customer;
			}
			if ( $customer && ! empty( $customer->wp_user_id ) && absint( $customer->wp_user_id ) !== $user_id ) {
				return new WP_Error( 'mtal_customer_already_linked', 'این شماره قبلاً به حساب کاربری دیگری متصل شده است.' );
			}

			$user = get_userdata( $user_id );
			if ( ! $user ) {
				return new WP_Error( 'mtal_customer_user_missing', 'حساب کاربری برای اتصال پیدا نشد.' );
			}

			$registry_orders = $customer ? self::get_registry_booking_orders( absint( $customer->id ) ) : array();
			if ( is_wp_error( $registry_orders ) ) {
				return $registry_orders;
			}
			foreach ( $registry_orders as $order ) {
				$owner_id = absint( $order->get_customer_id() );
				if ( $owner_id && $owner_id !== $user_id ) {
					return new WP_Error(
						'mtal_customer_order_owner_conflict',
						'حداقل یک سفارش این پروفایل قبلاً به حساب دیگری متصل شده است؛ برای جلوگیری از جابه‌جایی مالکیت، اتصال خودکار متوقف شد و بررسی دستی لازم است.'
					);
				}
			}

			$first_name = sanitize_text_field( (string) get_user_meta( $user_id, 'first_name', true ) );
			$last_name = sanitize_text_field( (string) get_user_meta( $user_id, 'last_name', true ) );
			$now = current_time( 'mysql', true );

			if ( ! $customer ) {
				$inserted = $wpdb->insert(
					self::table_name(),
					array(
						'phone' => $phone,
						'wp_user_id' => $user_id,
						'first_name' => $first_name,
						'last_name' => $last_name,
						'email' => sanitize_email( $user->user_email ),
						'phone_verified_at' => $now,
						'phone_verified_provider' => $provider_id,
						'created_via' => 'verified_account',
						'created_by' => 0,
						'created_at' => $now,
						'updated_at' => $now,
					)
				);
				if ( false === $inserted ) {
					$customer = self::get_by_phone( $phone );
					if ( ! $customer || absint( $customer->wp_user_id ) !== $user_id ) {
						return new WP_Error( 'mtal_customer_link_failed', 'ایجاد پروفایل متصل‌شده انجام نشد؛ احتمال تعارض هم‌زمان وجود دارد.' );
					}
				} else {
					$customer = self::get_by_phone( $phone );
				}
			} else {
				$updates = array();
				if ( empty( $customer->wp_user_id ) ) {
					$updates['wp_user_id'] = $user_id;
				}
				if ( empty( $customer->phone_verified_at ) ) {
					$updates['phone_verified_at'] = $now;
				}
			if ( (string) $customer->phone_verified_provider !== $provider_id ) {
					$updates['phone_verified_provider'] = $provider_id;
				}
				if ( '' === (string) $customer->first_name && '' !== $first_name ) {
					$updates['first_name'] = $first_name;
				}
				if ( '' === (string) $customer->last_name && '' !== $last_name ) {
					$updates['last_name'] = $last_name;
				}
				if ( '' === (string) $customer->email && is_email( $user->user_email ) ) {
					$updates['email'] = sanitize_email( $user->user_email );
				}
				if ( ! empty( $updates ) ) {
					$updates['updated_at'] = $now;
					$updated = $wpdb->update( self::table_name(), $updates, array( 'id' => absint( $customer->id ) ) );
					if ( false === $updated ) {
						return new WP_Error( 'mtal_customer_link_failed', 'اتصال پروفایل مشتری به حساب تأییدشده انجام نشد.' );
					}
					$customer = self::get_by_phone( $phone );
				}
			}

			if ( ! $customer || absint( $customer->wp_user_id ) !== $user_id ) {
				return new WP_Error( 'mtal_customer_link_failed', 'تأیید نهایی اتصال پروفایل مشتری انجام نشد.' );
			}

			self::sync_missing_user_profile_fields( $user_id, $customer );
			$linked = self::link_guest_booking_orders( $customer, $user_id, $registry_orders, $provider_id );
			if ( is_wp_error( $linked ) ) {
				return $linked;
			}

			return self::get_by_id( absint( $customer->id ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Find only MTAL booking orders belonging to one Registry profile.
	 * WooCommerce CRUD/query APIs keep this compatible with HPOS.
	 *
	 * @return WC_Order[]|WP_Error
	 */
	private static function get_registry_booking_orders( $customer_id ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new WP_Error( 'mtal_customer_order_query_unavailable', 'ووکامرس برای بازیابی سفارش‌های پروفایل در دسترس نیست.' );
		}
		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'status'     => 'any',
				'limit'      => -1,
				'return'     => 'objects',
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => self::CUSTOMER_META_KEY,
						'value'   => absint( $customer_id ),
						'compare' => '=',
					),
					array(
						'key'     => '_mtal_booking_suite_id',
						'compare' => 'EXISTS',
					),
				),
			)
		);
		if ( is_wp_error( $orders ) || ! is_array( $orders ) ) {
			return new WP_Error( 'mtal_customer_order_query_failed', 'بازیابی سفارش‌های متصل به پروفایل انجام نشد؛ اتصال خودکار متوقف شد.' );
		}
		$matched = array();
		foreach ( $orders as $order ) {
			if ( $order instanceof WC_Order
				&& absint( $order->get_meta( self::CUSTOMER_META_KEY ) ) === absint( $customer_id )
				&& absint( $order->get_meta( '_mtal_booking_suite_id' ) ) > 0
			) {
				$matched[] = $order;
			}
		}
		return $matched;
	}

	/**
	 * Attach Guest MTAL orders to a verified account without changing booking,
	 * guest, pricing or payment data. Per-order metadata and notes form an
	 * append-only audit record; retrying skips orders already owned by the user.
	 *
	 * @param object    $customer       Canonical Registry profile.
	 * @param int       $user_id        Verified WordPress user ID.
	 * @param WC_Order[] $registry_orders Matching MTAL orders.
	 * @return true|WP_Error
	 */
	private static function link_guest_booking_orders( $customer, $user_id, $registry_orders, $provider_id ) {
		global $wpdb;
		$customer_id = absint( $customer->id );
		$user_id = absint( $user_id );

		foreach ( $registry_orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$order_id = absint( $order->get_id() );
			$owner_id = absint( $order->get_customer_id() );
			if ( $owner_id === $user_id ) {
				continue;
			}
			if ( $owner_id ) {
				return new WP_Error( 'mtal_customer_order_owner_conflict', 'مالک یکی از سفارش‌های این پروفایل با حساب تأییدشده متفاوت است؛ اتصال خودکار متوقف شد.' );
			}

			$order_lock = 'mtal_order_' . substr( md5( $wpdb->prefix . '|' . $order_id ), 0, 40 );
			$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $order_lock ) );
			if ( '1' !== (string) $locked ) {
				return new WP_Error( 'mtal_customer_order_link_busy', 'یکی از سفارش‌های مشتری هم‌زمان در حال تغییر است؛ اتصال سوابق در ورود بعدی دوباره بررسی می‌شود.' );
			}

			try {
				$fresh_order = wc_get_order( $order_id );
				if ( ! $fresh_order || absint( $fresh_order->get_meta( self::CUSTOMER_META_KEY ) ) !== $customer_id || ! absint( $fresh_order->get_meta( '_mtal_booking_suite_id' ) ) ) {
					continue;
				}
				$fresh_owner = absint( $fresh_order->get_customer_id() );
				if ( $fresh_owner === $user_id ) {
					continue;
				}
				if ( $fresh_owner ) {
					return new WP_Error( 'mtal_customer_order_owner_conflict', 'مالک سفارش در فاصله بررسی تغییر کرده است؛ اتصال خودکار متوقف شد.' );
				}

				$linked_at = time();
				$fresh_order->set_customer_id( $user_id );
				$fresh_order->update_meta_data(
					'_mtal_customer_link_audit',
					array(
						'registry_id'    => $customer_id,
						'from_user_id'   => 0,
						'to_user_id'     => $user_id,
						'identity_source'=> sanitize_key( $provider_id ),
						'linked_at'      => $linked_at,
						'linked_at_utc'  => current_time( 'mysql', true ),
					)
				);
				$fresh_order->update_meta_data( '_mtal_customer_linked_user_id', $user_id );
				$fresh_order->update_meta_data( '_mtal_customer_linked_at', $linked_at );
				$fresh_order->add_order_note(
					sprintf(
						'سفارش مهمان پس از احراز شماره توسط سرویس هویت به حساب کاربری #%d متصل شد. شناسه پروفایل مشتری: #%d. مبلغ، پرداخت، تاریخ اقامت و اطلاعات مهمان تغییر نکردند.',
						$user_id,
						$customer_id
					)
				);
				$saved_id = $fresh_order->save();
				if ( ! $saved_id ) {
					return new WP_Error( 'mtal_customer_order_link_failed', 'اتصال یکی از سفارش‌های مهمان ذخیره نشد؛ عملیات در ورود بعدی قابل تکرار است.' );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $order_lock ) );
			}
		}
		return true;
	}

	public static function handle_user_login( $user_login, $user ) {
		if ( $user instanceof WP_User ) {
			self::link_current_verified_user( $user->ID );
		}
	}

	/**
	 * Retry verified linking on account visits in case the identity provider
	 * completed mobile verification after the original login event.
	 */
	public static function handle_account_access() {
		if ( is_user_logged_in() && function_exists( 'is_account_page' ) && is_account_page() ) {
			self::link_current_verified_user( get_current_user_id() );
		}
	}

	/**
	 * After verified identity linking, fill only empty account fields from the
	 * canonical customer profile. Existing user-entered values are preserved.
	 */
	private static function sync_missing_user_profile_fields( $user_id, $customer ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || ! is_object( $customer ) ) {
			return;
		}
		$first_name = sanitize_text_field( (string) $customer->first_name );
		$last_name = sanitize_text_field( (string) $customer->last_name );
		$email = sanitize_email( (string) $customer->email );
		$verified_phone = sanitize_text_field( (string) $customer->phone );

		$meta_map = array(
			'first_name' => $first_name,
			'last_name' => $last_name,
			'billing_first_name' => $first_name,
			'billing_last_name' => $last_name,
			'billing_email' => $email,
			'billing_phone' => $verified_phone,
		);
		foreach ( $meta_map as $key => $value ) {
			if ( '' !== $value && '' === (string) get_user_meta( $user_id, $key, true ) ) {
				update_user_meta( $user_id, $key, $value );
			}
		}
	}

	public static function ajax_lookup() {
		if ( ! is_user_logged_in() || ! class_exists( 'MTAL_Booking_Admin' ) ) {
			wp_send_json_error( array( 'message' => 'اجازه جست‌وجوی اطلاعات مشتری را ندارید.' ), 403 );
		}
		check_ajax_referer( 'mtal_customer_lookup', 'nonce' );
		$suite_id = isset( $_POST['suite_id'] ) ? absint( wp_unslash( $_POST['suite_id'] ) ) : 0;
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'ابتدا یک سوئیت معتبر انتخاب کنید.' ), 400 );
		}
		if ( ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'شما اجازه مدیریت مشتریان این سوئیت را ندارید.' ), 403 );
		}
		$raw_phone = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$phone = self::normalize_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			wp_send_json_error( array( 'message' => $phone->get_error_message() ), 400 );
		}
		$customer = self::get_by_phone( $phone );
		if ( is_wp_error( $customer ) ) {
			wp_send_json_error( array( 'message' => $customer->get_error_message() ), 400 );
		}
		if ( ! $customer ) {
			wp_send_json_success(
				array(
					'found' => false,
					'phone' => $phone,
					'message' => 'برای این شماره هنوز پروفایل مشتری ثبت نشده است.',
				)
			);
		}
		$history = class_exists( 'MTAL_Manual_Booking_Repository' )
			? MTAL_Manual_Booking_Repository::get_customer_history( absint( $customer->id ), $suite_id )
			: array( 'manual_bookings' => array(), 'historical_records' => array() );
		$history_summary = array( 'manual_bookings' => array(), 'historical_records' => array(), 'online_orders' => array() );
		foreach ( (array) ( $history['manual_bookings'] ?? array() ) as $booking ) {
			$history_summary['manual_bookings'][] = array(
				'id' => absint( $booking->id ),
				'check_in' => (string) $booking->check_in,
				'check_out' => (string) $booking->check_out,
				'guests' => absint( $booking->guests ),
				'agreed_total' => absint( $booking->agreed_total ),
				'financial_status' => sanitize_key( $booking->financial_status ),
			);
		}
		if ( function_exists( 'wc_get_orders' ) ) {
			$online_orders = wc_get_orders( array(
				'limit' => 20,
				'status' => 'any',
				'orderby' => 'date',
				'order' => 'DESC',
				'meta_query' => array(
					'relation' => 'AND',
					array( 'key' => '_mtal_customer_id', 'value' => absint( $customer->id ), 'compare' => '=' ),
					array( 'key' => '_mtal_booking_suite_id', 'value' => $suite_id, 'compare' => '=' ),
				),
			) );
			foreach ( (array) $online_orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				$history_summary['online_orders'][] = array(
					'id' => absint( $order->get_id() ),
					'number' => (string) $order->get_order_number(),
					'check_in' => (string) $order->get_meta( '_mtal_booking_check_in' ),
					'check_out' => (string) $order->get_meta( '_mtal_booking_check_out' ),
					'guests' => absint( $order->get_meta( '_mtal_booking_guests' ) ),
					'status' => sanitize_key( $order->get_status() ),
					'total' => (float) $order->get_total(),
				);
			}
		}
		foreach ( (array) ( $history['historical_records'] ?? array() ) as $stay ) {
			$history_summary['historical_records'][] = array(
				'id' => absint( $stay->id ),
				'check_in' => (string) $stay->check_in,
				'check_out' => (string) $stay->check_out,
				'guests' => absint( $stay->guests ),
				'historical_total' => absint( $stay->historical_total ),
				'source' => sanitize_key( $stay->source ),
			);
		}
		wp_send_json_success(
			array(
				'found' => true,
				'customer' => array(
					'id' => absint( $customer->id ),
					'phone' => (string) $customer->phone,
					'first_name' => (string) $customer->first_name,
					'last_name' => (string) $customer->last_name,
					'email' => (string) $customer->email,
					'account_linked' => ! empty( $customer->wp_user_id ),
					'phone_verified' => ! empty( $customer->phone_verified_at ),
					'created_via' => (string) $customer->created_via,
					'history' => $history_summary,
				),
			)
		);
	}
}

MTAL_Customer_Registry::init();
