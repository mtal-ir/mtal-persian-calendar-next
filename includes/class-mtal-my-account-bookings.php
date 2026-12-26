<?php
/**
 * Privileged MTAL booking management inside the WooCommerce My Account area.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_My_Account_Bookings {

	/** Whether the shared booking renderer is serving the WordPress admin screen. */
	private static $admin_context = false;

	const ENDPOINT = 'mtal-bookings';
	const REWRITE_VERSION = '1';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_endpoint' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite_rules' ), 99 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_account_menu_item' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render_endpoint' ) );
		add_action( 'admin_post_mtal_booking_lifecycle_setting_save', array( __CLASS__, 'handle_lifecycle_setting_save' ) );
		add_action( 'template_redirect', array( __CLASS__, 'protect_endpoint' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function can_manage_bookings() {
		if ( class_exists( 'MTAL_Booking_Admin' ) ) {
			return MTAL_Booking_Admin::current_user_can_manage_bookings();
		}
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
	}

	public static function register_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function maybe_flush_rewrite_rules() {
		if ( self::REWRITE_VERSION === get_option( 'mtal_my_account_bookings_rewrite_version' ) ) {
			return;
		}
		self::register_endpoint();
		flush_rewrite_rules( false );
		update_option( 'mtal_my_account_bookings_rewrite_version', self::REWRITE_VERSION, false );
	}

	public static function activate() {
		if ( class_exists( 'MTAL_Booking_Workflow' ) ) {
			MTAL_Booking_Workflow::activate();
		}
		self::register_endpoint();
		flush_rewrite_rules();
		update_option( 'mtal_my_account_bookings_rewrite_version', self::REWRITE_VERSION, false );
	}

	public static function add_account_menu_item( $items ) {
		if ( ! self::can_manage_bookings() ) {
			return $items;
		}

		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );
		$items[ self::ENDPOINT ] = 'مدیریت رزروها';
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	public static function protect_endpoint() {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ENDPOINT ) && ! self::can_manage_bookings() ) {
			wp_die(
				esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ),
				esc_html__( 'دسترسی غیرمجاز', 'mtal-persian-calendar' ),
				array( 'response' => 403 )
			);
		}
	}

	public static function enqueue_assets() {
		global $wp;

		$is_account_page       = function_exists( 'is_account_page' ) && is_account_page();
		$is_bookings_endpoint  = $is_account_page
			&& isset( $wp->query_vars )
			&& is_array( $wp->query_vars )
			&& array_key_exists( self::ENDPOINT, $wp->query_vars );
		$can_manage = self::can_manage_bookings();

		if ( ! $is_bookings_endpoint || ! $can_manage ) {
			return;
		}

		$bookings_css_path = MTAL_PC_PATH . 'assets/css/mtal-my-account-bookings.css';
		$bookings_css_version = file_exists( $bookings_css_path ) ? (string) filemtime( $bookings_css_path ) : MTAL_PC_VERSION;

		wp_enqueue_style(
			'mtal-my-account-bookings',
			MTAL_PC_URL . 'assets/css/mtal-my-account-bookings.css',
			array(),
			$bookings_css_version
		);

		wp_enqueue_style(
			'mtal-booking-edit-calendar',
			MTAL_PC_URL . 'assets/css/mtal-calendar.css',
			array(),
			MTAL_PC_VERSION
		);
		wp_enqueue_script(
			'mtal-booking-edit-calendar-engine',
			MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js',
			array(),
			MTAL_PC_VERSION,
			true
		);
		$bookings_js_path = MTAL_PC_PATH . 'assets/js/mtal-my-account-bookings.js';
		$bookings_js_version = file_exists( $bookings_js_path ) ? (string) filemtime( $bookings_js_path ) : MTAL_PC_VERSION;
		wp_enqueue_script(
			'mtal-my-account-bookings',
			MTAL_PC_URL . 'assets/js/mtal-my-account-bookings.js',
			array(),
			$bookings_js_version,
			true
		);

		$booking_edit_js_path = MTAL_PC_PATH . 'assets/js/booking-edit.js';
		$booking_edit_js_version = file_exists( $booking_edit_js_path ) ? (string) filemtime( $booking_edit_js_path ) : MTAL_PC_VERSION;
		wp_enqueue_script(
			'mtal-booking-edit',
			MTAL_PC_URL . 'assets/js/booking-edit.js',
			array( 'mtal-booking-edit-calendar-engine' ),
			$booking_edit_js_version,
			true
		);
		wp_localize_script(
			'mtal-booking-edit',
			'mtalBookingEditConfig',
			array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) )
		);
	}


	private static function get_status_options() {
		$options = array(
			'all'          => 'همه وضعیت‌ها',
			'mtal-pending' => 'در انتظار تأیید مدیر',
			'pending'      => 'در انتظار پرداخت',
			'processing'   => 'در حال انجام',
			'completed'    => 'تکمیل‌شده',
			'on-hold'      => 'در انتظار بررسی',
			'cancelled'    => 'لغوشده',
			'failed'       => 'ناموفق',
			'refunded'     => 'مستردشده',
			'delta-pending' => 'در انتظار پرداخت مابه‌التفاوت',
		);
		if ( class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			foreach ( MTAL_Booking_Lifecycle::get_status_labels() as $key => $label ) {
				if ( MTAL_Booking_Lifecycle::STATUS_CANCELLED !== $key ) {
					$options[ 'lifecycle:' . $key ] = $label;
				}
			}
		}
		return $options;
	}

	/**
	 * Return suite IDs the current manager is allowed to view.
	 *
	 * @return int[]
	 */
	private static function get_manageable_suite_ids() {
		if ( ! class_exists( 'MTAL_Suite_Registry' ) || ! class_exists( 'MTAL_Booking_Admin' ) ) {
			return array();
		}

		if ( current_user_can( 'manage_options' ) ) {
			$query = new WP_Query(
				array(
					'post_type'              => MTAL_Suite_Registry::POST_TYPE,
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page'         => -1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$suite_ids = $query->posts;
		} else {
			$suite_ids = MTAL_Suite_Registry::get_assigned_suite_ids();
		}

		$suite_ids = array_values( array_unique( array_filter( array_map( 'absint', $suite_ids ) ) ) );
		return array_values(
			array_filter(
				$suite_ids,
				static function ( $suite_id ) {
					return MTAL_Suite_Registry::is_suite( $suite_id )
						&& MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id );
				}
			)
		);
	}

	/**
	 * Normalize Persian and Arabic numerals so numeric searches work consistently.
	 */
	private static function normalize_search_term( $term ) {
		$term = sanitize_text_field( (string) $term );
		return strtr(
			$term,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
	}

	private static function get_booking_meta_query( $suite_id = 0 ) {
		$meta_query = array(
			'relation' => 'AND',
			array(
				'key'     => '_mtal_booking_suite_id',
				'compare' => 'EXISTS',
			),
			array(
				'key'     => '_mtal_manual_booking_id',
				'compare' => 'NOT EXISTS',
			),
		);
		if ( ! current_user_can( 'manage_options' ) ) {
			$suite_ids = class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_assigned_suite_ids() : array();
			$meta_query[] = array(
				'key'     => '_mtal_booking_suite_id',
				'value'   => empty( $suite_ids ) ? array( 0 ) : array_map( 'absint', $suite_ids ),
				'compare' => 'IN',
				'type'    => 'NUMERIC',
			);
		}
		if ( $suite_id ) {
			$meta_query[] = array(
				'key'     => '_mtal_booking_suite_id',
				'value'   => absint( $suite_id ),
				'compare' => '=',
				'type'    => 'NUMERIC',
			);
		}
		return $meta_query;
	}

	private static function get_special_status_orders( $status, $page, $suite_id, $limit ) {
		$page = max( 1, absint( $page ) );
		$limit = max( 1, absint( $limit ) );
		$meta_query = self::get_booking_meta_query( $suite_id );
		$query_statuses = array( 'mtal-pending', 'pending', 'processing', 'completed', 'on-hold', 'failed', 'refunded' );

		if ( 'delta-pending' === $status ) {
			$meta_query[] = array(
				'key'     => '_mtal_booking_edit_pending',
				'value'   => 'yes',
				'compare' => '=',
			);
		} elseif ( 0 === strpos( $status, 'lifecycle:' ) && class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			$lifecycle_status = substr( $status, strlen( 'lifecycle:' ) );
			$allowed_lifecycle = array_keys( MTAL_Booking_Lifecycle::get_status_labels() );
			$allowed_lifecycle = array_diff( $allowed_lifecycle, array( MTAL_Booking_Lifecycle::STATUS_CANCELLED ) );
			if ( ! in_array( $lifecycle_status, $allowed_lifecycle, true ) ) {
				return (object) array( 'orders' => array(), 'total' => 0, 'max_num_pages' => 1 );
			}
			$meta_query[] = array(
				'key'     => MTAL_Booking_Lifecycle::META_STATUS,
				'value'   => $lifecycle_status,
				'compare' => '=',
			);
		} else {
			return (object) array( 'orders' => array(), 'total' => 0, 'max_num_pages' => 1 );
		}

		if ( 0 === strpos( $status, 'lifecycle:' ) ) {
			$results = wc_get_orders(
				array(
					'type'       => 'shop_order',
					'limit'      => $limit,
					'page'       => $page,
					'paginate'   => true,
					'orderby'    => 'date',
					'order'      => 'DESC',
					'status'     => $query_statuses,
					'meta_query' => $meta_query,
				)
			);
			return is_object( $results ) ? $results : (object) array(
				'orders'        => array(),
				'total'         => 0,
				'max_num_pages' => 1,
			);
		}

		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => -1,
				'paginate'   => false,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'status'     => $query_statuses,
				'meta_query' => $meta_query,
			)
		);
		$orders = is_array( $orders ) ? $orders : array();

		if ( 'delta-pending' === $status ) {
			$orders = array_values(
				array_filter(
					$orders,
					static function ( $parent ) {
						if ( ! $parent instanceof WC_Order || 'yes' !== $parent->get_meta( '_mtal_booking_edit_pending' ) ) {
							return false;
						}
					$delta_id = absint( $parent->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) );
					$delta = $delta_id ? wc_get_order( $delta_id ) : false;
					return $delta instanceof WC_Order
						&& 'mtal-delta-pay' === $delta->get_status()
						&& absint( $delta->get_meta( '_mtal_booking_edit_delta_for' ) ) === $parent->get_id();
					}
				)
			);
		} else {
			$orders = array_values(
				array_filter(
					$orders,
					static function ( $order ) {
						if ( ! $order instanceof WC_Order ) {
							return false;
						}
					if ( 'cancelled' !== $order->get_status() ) {
						return true;
					}
					return absint( $order->get_meta( '_mtal_booking_cancelled_by' ) ) > 0
						&& 'completed' === $order->get_meta( '_mtal_booking_cancelled_from_status' );
					}
				)
			);
		}

		usort(
			$orders,
			static function ( $left, $right ) {
				$left_date = $left->get_date_created();
				$right_date = $right->get_date_created();
				$left_timestamp = $left_date ? $left_date->getTimestamp() : 0;
				$right_timestamp = $right_date ? $right_date->getTimestamp() : 0;
				return $left_timestamp === $right_timestamp
					? $right->get_id() <=> $left->get_id()
					: $right_timestamp <=> $left_timestamp;
			}
		);
		$total = count( $orders );
		return (object) array(
			'orders'        => array_slice( $orders, ( $page - 1 ) * $limit, $limit ),
			'total'         => $total,
			'max_num_pages' => max( 1, (int) ceil( $total / $limit ) ),
		);
	}

	private static function get_orders( $status, $page, $suite_id = 0, $search = '', $limit = 12 ) {
		if ( 'delta-pending' === $status || 0 === strpos( $status, 'lifecycle:' ) ) {
			return self::get_special_status_orders( $status, $page, $suite_id, $limit );
		}
		$statuses = array( 'mtal-pending', 'pending', 'processing', 'completed', 'on-hold', 'cancelled', 'failed', 'refunded' );
		$statuses = array_values( array_diff( $statuses, array( 'all' ) ) );
		$page = max( 1, absint( $page ) );
		$limit = max( 1, absint( $limit ) );
		$args = array(
			'type'       => 'shop_order',
			'limit'      => $limit,
			'page'       => $page,
			'paginate'   => true,
		'orderby'    => 'date',
			'order'      => 'DESC',
			'status'     => 'all' === $status ? $statuses : array( $status ),
			'meta_query' => self::get_booking_meta_query( $suite_id ),
		);

		if ( '' !== $search ) {
			$args['s'] = $search;
			$args['search_filter'] = 'all';
		}

		$query_orders = static function ( $query_args ) use ( $search ) {
			if ( '' === $search ) {
				return wc_get_orders( $query_args );
			}

			$booking_search_meta_keys = static function ( $keys ) {
				$keys = is_array( $keys ) ? $keys : array();
				$mtal_keys = array(
					'_billing_first_name',
					'_billing_last_name',
					'_billing_phone',
					'_billing_email',
					'_mtal_booking_suite_id',
					'_mtal_booking_check_in',
					'_mtal_booking_check_out',
					'_mtal_booking_guests',
					'_mtal_booking_total',
					'_mtal_booking_manual_discount_per_night',
					'_mtal_booking_expires_at',
				);
				return array_values( array_unique( array_merge( $keys, $mtal_keys ) ) );
			};
			add_filter( 'woocommerce_order_table_search_query_meta_keys', $booking_search_meta_keys );
			add_filter( 'woocommerce_shop_order_search_fields', $booking_search_meta_keys );
			$results = wc_get_orders( $query_args );
			remove_filter( 'woocommerce_order_table_search_query_meta_keys', $booking_search_meta_keys );
			remove_filter( 'woocommerce_shop_order_search_fields', $booking_search_meta_keys );
			return $results;
		};

		// The management list is a complete booking history: include every MTAL order
		// status, including automatic cancellations from manager-approval/payment timeouts.
		return $query_orders( $args );
	}

	private static function format_booking_price_persian( $amount, $currency = 'IRT' ) {
		$currency = strtoupper( trim( (string) $currency ) );
		if ( 'IRR' === $currency ) {
			$amount = (float) $amount / 10;
			$currency = 'IRT';
		}
		if ( '' === $currency ) {
			$currency = 'IRT';
		}
		return MTAL_Persian_Calendar::format_price_persian( $amount, array( 'currency' => $currency ) );
	}

	private static function format_booking_reference( $type, $number ) {
		$number = trim( (string) $number );
		if ( preg_match( '/^\\d+$/', $number ) ) {
			$number = str_pad( $number, 6, '0', STR_PAD_LEFT );
		}
		return strtoupper( sanitize_key( $type ) ) . '-' . $number;
	}

	private static function render_field( $label, $value, $extra_class = '' ) {
		$class = 'mtal-account-booking__field' . ( $extra_class ? ' ' . sanitize_html_class( $extra_class ) : '' );
		echo '<div class="' . esc_attr( $class ) . '"><span class="mtal-account-booking__label">' . esc_html( $label ) . '</span><span class="mtal-account-booking__value">' . wp_kses_post( $value ) . '</span></div>';
	}

	private static function render_table_row( $label, $value ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . wp_kses_post( $value ) . '</td></tr>';
	}

	private static function render_status_badge( $status, $label ) {
		$status_class = sanitize_html_class( $status );
		return '<span class="mtal-account-booking__status mtal-account-booking__status--' . esc_attr( $status_class ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Render the WooCommerce order path and the independent stay lifecycle.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	private static function render_lifecycle_status_rail( $order, $show_order_cycle = true ) {
		if ( ! $order instanceof WC_Order || ! class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			return '';
		}

		if ( $show_order_cycle ) {
			$order_status = $order->get_status();
			$date_paid = method_exists( $order, 'get_date_paid' ) ? $order->get_date_paid() : null;
			$transaction_id = method_exists( $order, 'get_transaction_id' ) ? (string) $order->get_transaction_id() : '';
			$has_recorded_payment = (bool) $date_paid || '' !== trim( $transaction_id );
			$manual_completed = 'completed' === $order_status && ! $has_recorded_payment;
			$woo_steps = array(
				array( 'label' => 'ثبت رزرو', 'done' => true ),
				array( 'label' => 'تأیید مدیر', 'done' => 'mtal-pending' !== $order_status ),
				array( 'label' => $manual_completed ? 'بدون پرداخت آنلاین' : 'پرداخت ثبت‌شده', 'done' => $has_recorded_payment || $manual_completed, 'skipped' => $manual_completed ),
				array( 'label' => 'تکمیل سفارش', 'done' => 'completed' === $order_status ),
			);
			$woo_terminal = in_array( $order_status, array( 'cancelled', 'failed', 'refunded' ), true );
			$html = '<section class="mtal-lifecycle-rail" aria-label="چرخه وضعیت رزرو">';
			$html .= '<div class="mtal-lifecycle-rail__heading"><strong>چرخه رزرو</strong><span>' . esc_html( wc_get_order_status_name( $order_status ) ) . '</span></div>';
			$html .= '<ol class="mtal-lifecycle-rail__steps mtal-lifecycle-rail__steps--woo">';
			foreach ( $woo_steps as $step ) {
				$classes = $step['done'] ? 'is-done' : 'is-pending';
				if ( ! empty( $step['skipped'] ) ) {
					$classes .= ' is-skipped';
				}
				if ( $woo_terminal ) {
					$classes = 'is-stopped';
				}
				$html .= '<li class="' . esc_attr( $classes ) . '"><span class="mtal-lifecycle-rail__dot"></span><span>' . esc_html( $step['label'] ) . '</span></li>';
			}
			$html .= '</ol>';
		} else {
			$html = '<section class="mtal-lifecycle-rail" aria-label="چرخه رزرو">';
			$woo_terminal = false;
		}

		$lifecycle_status = MTAL_Booking_Lifecycle::get_status( $order );
		$labels = MTAL_Booking_Lifecycle::get_status_labels();
		$sequence = array(
			'awaiting_checkin' => 'در انتظار ورود',
			'in_stay' => 'در حال اقامت',
			'checked_out' => 'پایان اقامت',
			'review_ready' => 'آماده ثبت نقد',
			'review_expired' => 'پایان مهلت نقد',
		);
		if ( ! MTAL_Booking_Lifecycle::is_review_enabled( $order ) ) {
			unset( $sequence['review_ready'], $sequence['review_expired'] );
		}
		$current_index = array_search( $lifecycle_status, array_keys( $sequence ), true );
		$stay_heading = $show_order_cycle ? 'چرخه اقامت و پس از تکمیل' : 'چرخه رزرو';
		$html .= '<div class="mtal-lifecycle-rail__heading"><strong>' . esc_html( $stay_heading ) . '</strong><span>' . esc_html( $lifecycle_status && isset( $labels[ $lifecycle_status ] ) ? $labels[ $lifecycle_status ] : 'هنوز آغاز نشده' ) . '</span></div>';
		$stay_steps_class = MTAL_Booking_Lifecycle::is_review_enabled( $order )
			? 'mtal-lifecycle-rail__steps--stay'
			: 'mtal-lifecycle-rail__steps--stay mtal-lifecycle-rail__steps--stay-review-disabled';
		$html .= '<ol class="mtal-lifecycle-rail__steps ' . esc_attr( $stay_steps_class ) . '">';
		foreach ( $sequence as $key => $label ) {
			$index = array_search( $key, array_keys( $sequence ), true );
			$classes = '' === $lifecycle_status ? 'is-pending' : ( false !== $current_index && $index <= $current_index ? 'is-done' : 'is-pending' );
			if ( MTAL_Booking_Lifecycle::STATUS_CANCELLED === $lifecycle_status ) {
				$classes = 'is-stopped';
			}
			if ( $key === $lifecycle_status ) {
				$classes .= ' is-current';
			}
			$html .= '<li class="' . esc_attr( $classes ) . '"><span class="mtal-lifecycle-rail__dot"></span><span>' . esc_html( $label ) . '</span></li>';
		}
		$html .= '</ol>';
		if ( MTAL_Booking_Lifecycle::STATUS_CANCELLED === $lifecycle_status || $woo_terminal ) {
			$html .= '<p class="mtal-lifecycle-rail__notice">این رزرو لغو، ناموفق یا مسترد شده است؛ چرخه عملیاتی ادامه پیدا نمی‌کند.</p>';
		}
		$html .= '</section>';
		return $html;
	}

	/**
	 * Format a lifecycle timestamp in the site's timezone and Jalali calendar.
	 */
	private static function format_lifecycle_timestamp( $timestamp ) {
		$timestamp = absint( $timestamp );
		if ( ! $timestamp ) {
			return '—';
		}
		$datetime = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( wp_timezone() );
		return class_exists( 'MTAL_Persian_Calendar' )
			? MTAL_Persian_Calendar::format_jalali_datetime( $datetime )
			: wp_date( 'Y-m-d H:i', $timestamp, wp_timezone() );
	}

	/**
	 * Read-only event history and pending schedule details for one booking.
	 */
	/**
	 * Render event schedules and per-booking automation controls.
	 */
	private static function render_lifecycle_details( $order ) {
		if ( ! $order instanceof WC_Order || ! class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			return;
		}
		$status = MTAL_Booking_Lifecycle::get_status( $order );
		$labels = MTAL_Booking_Lifecycle::get_status_labels();
		$source = (string) $order->get_meta( MTAL_Booking_Lifecycle::META_SOURCE );
		$source_label = 'manual_completion' === $source ? 'تکمیل دستی مدیر (بدون ثبت پرداخت آنلاین)' : ( 'payment' === $source ? 'پرداخت ثبت‌شده' : 'ثبت نشده' );
		$history = MTAL_Booking_Lifecycle::get_history( $order );
		$events = MTAL_Booking_Lifecycle::get_event_overview( $order );

		echo '<section class="mtal-lifecycle-details"><h4>چرخه عملیاتی رزرو</h4>';
		echo '<p><strong>وضعیت فعلی:</strong> ' . esc_html( $status && isset( $labels[ $status ] ) ? $labels[ $status ] : 'هنوز آغاز نشده' ) . '</p>';
		echo '<p><strong>منشأ آغاز چرخه:</strong> ' . esc_html( $source_label ) . '</p>';
		if ( $order->get_meta( MTAL_Booking_Lifecycle::META_UPDATED_AT ) ) {
			echo '<p><strong>آخرین تغییر:</strong> ' . esc_html( self::format_lifecycle_timestamp( $order->get_meta( MTAL_Booking_Lifecycle::META_UPDATED_AT ) ) ) . '</p>';
		}
		echo '<h5>رویدادهای چرخه و تنظیمات این رزرو</h5><div class="mtal-lifecycle-details__table-wrap"><table class="mtal-account-booking__table"><thead><tr><th>مرحله</th><th>وضعیت</th><th>زمان</th><th>تنظیم</th></tr></thead><tbody>';
		foreach ( $events as $event_key => $event ) {
			if ( ! empty( $event['executed_at'] ) ) {
				$event_state = 'اجراشده';
				$event_time = self::format_lifecycle_timestamp( $event['executed_at'] );
			} elseif ( ! empty( $event['scheduled_at'] ) ) {
				$event_state = 'در انتظار اجرا';
				$event_time = self::format_lifecycle_timestamp( $event['scheduled_at'] );
			} else {
				$event_state = 'زمان‌بندی نشده';
				$event_time = '—';
			}
			$setting_key = '';
			$setting_label = '';
			if ( 'review_ready' === $event_key ) {
				$setting_key = 'review';
				$setting_label = 'ثبت نقد و بررسی';
			} elseif ( in_array( $event_key, array( 'reminder_day_3', 'reminder_day_7' ), true ) ) {
				$setting_key = $event_key;
				$setting_label = 'یادآوری';
			}
			echo '<tr><td>' . esc_html( $event['label'] ) . '</td><td>' . esc_html( $event_state ) . '</td><td>' . esc_html( $event_time ) . '</td><td>';
			if ( $setting_key ) {
				self::render_lifecycle_setting_control( $order, $setting_key, $setting_label );
			} else {
				echo '—';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<h5>تاریخچه تغییر وضعیت</h5>';
		if ( empty( $history ) ) {
			echo '<p>هنوز تغییری در چرخه عملیاتی ثبت نشده است.</p>';
		} else {
			echo '<ol class="mtal-lifecycle-details__history">';
			foreach ( array_reverse( $history ) as $entry ) {
				$to = isset( $entry['to'], $labels[ $entry['to'] ] ) ? $labels[ $entry['to'] ] : ( isset( $entry['to'] ) ? $entry['to'] : '—' );
				$from = ! empty( $entry['from'] ) && isset( $labels[ $entry['from'] ] ) ? $labels[ $entry['from'] ] : 'شروع چرخه';
				$note = isset( $entry['note'] ) ? $entry['note'] : '';
				echo '<li><strong>' . esc_html( $from . ' ← ' . $to ) . '</strong><small>' . esc_html( self::format_lifecycle_timestamp( isset( $entry['timestamp'] ) ? $entry['timestamp'] : 0 ) ) . '</small>';
				if ( $note ) {
					echo '<p>' . esc_html( $note ) . '</p>';
				}
				echo '</li>';
			}
			echo '</ol>';
		}
		echo '</section>';
	}

	private static function render_lifecycle_setting_control( $order, $setting, $label ) {
		$enabled = MTAL_Booking_Lifecycle::is_event_enabled( $order, $setting );
		$nonce_action = 'mtal_booking_lifecycle_setting_' . absint( $order->get_id() ) . '_' . $setting;
		echo '<form class="mtal-lifecycle-setting-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_lifecycle_setting_save">';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( absint( $order->get_id() ) ) . '">';
		echo '<input type="hidden" name="setting" value="' . esc_attr( $setting ) . '">';
		echo '<input type="hidden" name="enabled" value="0">';
		echo wp_nonce_field( $nonce_action, '_wpnonce', true, false );
		echo '<label><input type="checkbox" name="enabled" value="1" ' . checked( $enabled, true, false ) . '> ' . esc_html( $label ) . ' فعال</label>';
		echo '<button type="submit" class="button button-small">ذخیره</button>';
		echo '</form>';
	}

	public static function handle_lifecycle_setting_save() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$setting = isset( $_POST['setting'] ) ? sanitize_key( wp_unslash( $_POST['setting'] ) ) : '';
		$enabled = isset( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );
		$allowed_settings = array( 'review', 'reminder_day_3', 'reminder_day_7' );
		$order = $order_id ? wc_get_order( $order_id ) : false;
		$suite_id = $order ? absint( $order->get_meta( '_mtal_booking_suite_id' ) ) : 0;
		$can_manage = $suite_id && class_exists( 'MTAL_Booking_Admin' )
			? MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id )
			: ( $suite_id && ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) ) );

		if ( ! $order || ! $suite_id || ! $can_manage || ! in_array( $setting, $allowed_settings, true ) ) {
			wp_die( 'دسترسی یا اطلاعات رزرو معتبر نیست.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_booking_lifecycle_setting_' . $order_id . '_' . $setting );
		$saved = MTAL_Booking_Lifecycle::update_event_setting( $order, $setting, $enabled );
		$redirect = wp_get_referer();
		if ( ! $redirect && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$redirect = wc_get_account_endpoint_url( self::ENDPOINT );
		}
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}
		$redirect = add_query_arg( 'mtal_lifecycle_setting', $saved ? 'saved' : 'failed', $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Global lifecycle automation settings. Only site administrators may edit.
	 */
	private static function render_lifecycle_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			return;
		}
		$settings = MTAL_Booking_Lifecycle::get_settings();
		$fields = array(
			'enable_checkin' => 'فعال‌سازی رویداد ورود در روز ورود',
			'enable_checkout' => 'فعال‌سازی رویداد خروج در روز خروج',
			'enable_review_ready' => 'آغاز مهلت ثبت نقد و بررسی',
			'enable_reminder_day_3' => 'رویداد یادآوری روز سوم پس از خروج',
			'enable_reminder_day_7' => 'رویداد یادآوری روز هفتم پس از خروج',
			'enable_review_expiry' => 'پایان مهلت ۳۰ روزه نقد و بررسی',
		);
		echo '<details class="mtal-lifecycle-settings"><summary>تنظیمات عمومی چرخه رزرو</summary>';
		echo '<p>این تنظیمات برای همه رزروها اعمال می‌شوند. غیرفعال‌کردن هر مرحله، مراحل مستقل دیگر را متوقف نمی‌کند.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_lifecycle_settings_save">';
		wp_nonce_field( 'mtal_booking_lifecycle_settings_save' );
		foreach ( $fields as $key => $label ) {
			echo '<label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1" ' . checked( ! empty( $settings[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '<button type="submit" class="button button-primary">ذخیره تنظیمات چرخه</button></form></details>';
	}

	public static function handle_lifecycle_settings_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'شما اجازه تغییر تنظیمات چرخه را ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mtal_booking_lifecycle_settings_save' );
		$keys = array( 'enable_checkin', 'enable_checkout', 'enable_review_ready', 'enable_reminder_day_3', 'enable_reminder_day_7', 'enable_review_expiry' );
		$settings = array();
		foreach ( $keys as $key ) {
			$settings[ $key ] = isset( $_POST[ $key ] ) && '1' === sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		}
		update_option( MTAL_Booking_Lifecycle::SETTINGS_OPTION, $settings, false );
		MTAL_Booking_Lifecycle::refresh_all_booking_schedules();
		$redirect = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::ENDPOINT ) : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'mtal_lifecycle_settings', 'saved', $redirect ) );
		exit;
	}

	private static function get_current_booking_total( $order ) {
		$total = $order instanceof WC_Order ? $order->get_meta( '_mtal_booking_total' ) : null;
		return is_numeric( $total ) && (float) $total >= 0 ? (float) $total : ( $order instanceof WC_Order ? (float) $order->get_total() : 0 );
	}

	private static function get_suite_name( $suite_id ) {
		if ( class_exists( 'MTAL_Suite_Registry' ) ) {
			$display = MTAL_Suite_Registry::get_display_data( $suite_id );
			if ( is_array( $display ) && ! empty( $display['title'] ) ) {
				return $display['title'];
			}
		}
		$title = get_the_title( $suite_id );
		return $title ? $title : 'سوئیت #' . absint( $suite_id );
	}

	/**
	 * Whether a booking can be cancelled by its assigned manager.
	 */
	private static function is_order_cancellable( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$allowed_statuses = array( 'mtal-pending', 'pending', 'on-hold', 'processing', 'completed' );
		if ( ! in_array( $order->get_status(), $allowed_statuses, true ) || $order->get_meta( '_mtal_booking_cancelled_at' ) ) {
			return false;
		}
		$total = (float) $order->get_total();
		$refunded = (float) $order->get_total_refunded();
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		return ! ( $total > 0 && (float) wc_format_decimal( $refunded, $decimals ) >= (float) wc_format_decimal( $total, $decimals ) );
	}

	private static function render_cancellation_form( $order_id, $class_name, $label ) {
		$reason_id = 'mtal-booking-cancel-reason-' . absint( $order_id ) . '-' . sanitize_html_class( $class_name );
		echo '<details class="mtal-account-booking-cancel">';
		echo '<summary class="' . esc_attr( $class_name ) . '">' . esc_html( $label ) . '</summary>';
		echo '<form method="post" class="mtal-account-booking-cancel-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_my_account_booking_cancel">';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( absint( $order_id ) ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'mtal_my_account_booking_cancel_' . absint( $order_id ) ) ) . '">';
		echo '<label class="screen-reader-text" for="' . esc_attr( $reason_id ) . '">دلیل لغو (اختیاری)</label>';
		echo '<input type="text" id="' . esc_attr( $reason_id ) . '" name="cancel_reason" maxlength="500" placeholder="دلیل لغو (اختیاری)">';
		echo '<div class="mtal-account-booking-cancel-form__actions">';
		echo '<button type="submit" class="mtal-account-booking-cancel-form__confirm" onclick="return confirm(\'این رزرو لغو و تاریخ‌های آن آزاد شوند؟ وجهی به‌صورت خودکار مسترد نمی‌شود.\')">تأیید لغو</button>';
		echo '<button type="button" class="mtal-account-booking-cancel-form__dismiss" onclick="this.closest(\'details\').open = false;">انصراف</button>';
		echo '</div></form></details>';
	}
	private static function get_editable_suite_ids( $current_suite_id ) {
		if ( current_user_can( 'manage_options' ) ) {
			$query = new WP_Query(
				array(
					'post_type'              => MTAL_Suite_Registry::POST_TYPE,
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page'         => -1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$suite_ids = $query->posts;
		} else {
			$suite_ids = MTAL_Suite_Registry::get_assigned_suite_ids();
		}

		$suite_ids[] = absint( $current_suite_id );
		$suite_ids = array_values( array_unique( array_filter( array_map( 'absint', $suite_ids ) ) ) );
		return array_values(
			array_filter(
				$suite_ids,
				static function ( $suite_id ) {
					return MTAL_Suite_Registry::is_suite( $suite_id )
						&& MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id );
				}
			)
		);
	}

	private static function render_edit_form( $order ) {
		if ( ! $order instanceof WC_Order || ! class_exists( 'MTAL_Booking_Edit_Reservations' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return;
		}
		$order_id = $order->get_id();
		$current_suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$suite_ids = self::get_editable_suite_ids( $current_suite_id );
		$allowed_statuses = array( 'mtal-pending', 'pending', 'on-hold', 'processing', 'completed' );
		if ( ! in_array( $order->get_status(), $allowed_statuses, true ) || $order->get_meta( '_mtal_booking_cancelled_at' ) || 'yes' === $order->get_meta( '_mtal_booking_late_payment' ) || 'yes' === $order->get_meta( '_mtal_booking_edit_pending' ) || MTAL_Booking_Edit_Reservations::has_active_payment_attempt( $order ) || ! in_array( $current_suite_id, $suite_ids, true ) ) {
			return;
		}
		$expires_at = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
		if ( ! $order->is_paid() && $expires_at && $expires_at <= time() ) {
			return;
		}

		$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
		$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
		$guests = max( 1, absint( $order->get_meta( '_mtal_booking_guests' ) ) );
		$pricing_snapshot = $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true );
		$saved_price_total = is_array( $pricing_snapshot ) && isset( $pricing_snapshot['totals']['grand_total'] )
			? max( 0, (float) $pricing_snapshot['totals']['grand_total'] )
			: ( is_numeric( $order->get_meta( '_mtal_booking_total' ) ) ? max( 0, (float) $order->get_meta( '_mtal_booking_total' ) ) : (float) $order->get_total() );
		$saved_extra_total = is_array( $pricing_snapshot ) && isset( $pricing_snapshot['totals']['extra_guests_total'] )
			? max( 0, (float) $pricing_snapshot['totals']['extra_guests_total'] )
			: 0;
		$saved_manual_discount = is_array( $pricing_snapshot ) && isset( $pricing_snapshot['totals']['manual_discount'] )
			? max( 0, (float) $pricing_snapshot['totals']['manual_discount'] )
			: 0;
		$nonce = wp_create_nonce( 'mtal_booking_edit_' . $order_id );

		echo '<section class="mtal-booking-edit"><h4 class="mtal-booking-edit__title">ویرایش رزرو</h4>';
		echo '<form class="mtal-booking-edit__form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-order-id="' . esc_attr( $order_id ) . '" data-nonce="' . esc_attr( $nonce ) . '">';
		echo '<input type="hidden" name="action" value="mtal_booking_edit_save">';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( $order_id ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
		echo '<label for="mtal-edit-suite-' . esc_attr( $order_id ) . '">سوئیت</label>';
		echo '<select id="mtal-edit-suite-' . esc_attr( $order_id ) . '" name="suite_id" class="mtal-booking-edit__suite" required>';
		foreach ( $suite_ids as $suite_id ) {
			$display = MTAL_Suite_Registry::get_display_data( $suite_id );
			$title = is_array( $display ) && ! empty( $display['title'] ) ? $display['title'] : get_the_title( $suite_id );
			echo '<option value="' . esc_attr( $suite_id ) . '"' . selected( $suite_id, $current_suite_id, false ) . '>' . esc_html( $title ? $title : 'سوئیت #' . $suite_id ) . '</option>';
		}
		echo '</select>';
		echo '<label for="mtal-edit-guests-' . esc_attr( $order_id ) . '">تعداد نفرات</label>';
		echo '<input id="mtal-edit-guests-' . esc_attr( $order_id ) . '" class="mtal-booking-edit__guests" type="number" name="guests" min="1" max="50" value="' . esc_attr( $guests ) . '" required>';
		echo '<div class="mtal-booking-edit__calendar" aria-label="تقویم انتخاب تاریخ"></div>';
		echo '<input type="hidden" class="mtal-booking-edit__check-in" name="check_in" value="' . esc_attr( $check_in ) . '">';
		echo '<input type="hidden" class="mtal-booking-edit__check-out" name="check_out" value="' . esc_attr( $check_out ) . '">';
		$price_summary = 'مبلغ نهایی رزرو: ' . MTAL_Persian_Calendar::format_price_persian( $saved_price_total, array( 'currency' => $order->get_currency() ) );
		if ( $saved_extra_total > 0 ) {
			$price_summary .= ' — هزینه نفرات اضافه: ' . MTAL_Persian_Calendar::format_price_persian( $saved_extra_total, array( 'currency' => $order->get_currency() ) );
		}
		if ( $saved_manual_discount > 0 ) {
			$price_summary .= ' — مجموع تخفیف دستی: ' . MTAL_Persian_Calendar::format_price_persian( $saved_manual_discount, array( 'currency' => $order->get_currency() ) );
		}
		echo '<p class="mtal-booking-edit__price" data-saved-price="1" aria-live="polite">' . wp_kses_post( $price_summary ) . '</p>';
		echo '<p class="mtal-booking-edit__message" role="status"></p>';
		echo '<button type="submit" class="mtal-booking-edit__submit" disabled>ثبت تغییرات رزرو</button>';
		echo '</form></section>';
	}


	private static function render_manual_discount_section( $order ) {
		if ( ! $order instanceof WC_Order || ! class_exists( 'MTAL_Booking_Edit_Reservations' ) || ! class_exists( 'MTAL_Booking_Pricing_Snapshot' ) ) {
			return;
		}

		$order_id = $order->get_id();
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$snapshot = $order->get_meta( MTAL_Booking_Pricing_Snapshot::META_KEY, true );
		$per_night = is_numeric( $order->get_meta( '_mtal_booking_manual_discount_per_night' ) )
			? max( 0, (float) $order->get_meta( '_mtal_booking_manual_discount_per_night' ) )
			: ( is_array( $snapshot ) && isset( $snapshot['manual_discount_per_night_requested'] ) ? max( 0, (float) $snapshot['manual_discount_per_night_requested'] ) : 0 );
		$discount_total = is_array( $snapshot ) && isset( $snapshot['totals']['manual_discount'] )
			? max( 0, (float) $snapshot['totals']['manual_discount'] )
			: 0;
		$allowed_statuses = array( 'mtal-pending', 'pending', 'on-hold' );
		$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
		$can_edit = ! $order->is_paid()
			&& in_array( $order->get_status(), $allowed_statuses, true )
			&& ! $order->get_meta( '_mtal_booking_cancelled_at' )
			&& 'yes' !== $order->get_meta( '_mtal_booking_late_payment' )
			&& 'yes' !== $order->get_meta( '_mtal_booking_edit_pending' )
			&& ( ! $expires || $expires > time() )
			&& ! MTAL_Booking_Edit_Reservations::has_active_payment_attempt( $order )
			&& class_exists( 'MTAL_Booking_Admin' )
			&& MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id );

		echo '<section class="mtal-booking-manual-discount">';
		echo '<h4>تخفیف دستی رزرو</h4>';
		if ( $per_night > 0 ) {
			echo '<p>تخفیف ثبت‌شده برای هر شب: <strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $per_night, array( 'currency' => $order->get_currency() ) ) ) . '</strong></p>';
		} else {
			echo '<p>برای این رزرو هنوز تخفیف دستی ثبت نشده است.</p>';
		}
		if ( $discount_total > 0 ) {
			echo '<p>مجموع تخفیف در محاسبه فعلی: <strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $discount_total, array( 'currency' => $order->get_currency() ) ) ) . '</strong></p>';
		}
		if ( $order->is_paid() ) {
			echo '<p class="mtal-booking-manual-discount__locked">این رزرو پرداخت شده است؛ تخفیف فقط در سابقه مالی باقی می‌ماند و قابل تغییر نیست.</p>';
		} elseif ( $can_edit ) {
			echo '<form class="mtal-booking-manual-discount__form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="mtal_booking_manual_discount_save">';
			echo '<input type="hidden" name="order_id" value="' . esc_attr( $order_id ) . '">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'mtal_booking_manual_discount_' . $order_id ) ) . '">';
			echo '<label for="mtal-manual-discount-' . esc_attr( $order_id ) . '">مبلغ تخفیف ثابت برای هر شب</label>';
			echo '<input id="mtal-manual-discount-' . esc_attr( $order_id ) . '" type="number" name="manual_discount_per_night" min="0" step="any" value="' . esc_attr( $per_night ) . '" inputmode="decimal" required>';
			echo '<p class="description">مبلغ به‌ازای هر شب اقامت است. هزینه نفرات اضافه شامل تخفیف نمی‌شود. برای حذف تخفیف، عدد صفر وارد کنید.</p>';
			echo '<button type="submit" class="button button-primary">ذخیره تخفیف و به‌روزرسانی مبلغ رزرو</button>';
			echo '</form>';
		} else {
			echo '<p class="mtal-booking-manual-discount__locked">در وضعیت فعلی امکان تغییر تخفیف وجود ندارد یا فرایند پرداخت/ویرایش دیگری در جریان است.</p>';
		}
		echo '</section>';
	}

	private static function render_edit_payment_status( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$payment_attempt = absint( $order->get_meta( '_mtal_booking_payment_attempt_started_at' ) );
		if ( $payment_attempt ) {
			echo '<section class="mtal-booking-edit-payment-status"><h4>وضعیت پرداخت رزرو</h4><p>فرایند پرداخت این رزرو آغاز شده است؛ برای جلوگیری از مغایرت مبلغ، ویرایش تا تعیین تکلیف پرداخت موقتاً غیرفعال است.</p></section>';
		}
		$delta_id = absint( $order->get_meta( '_mtal_booking_edit_pending_delta_order_id' ) );
		if ( ! $delta_id ) {
			return;
		}
		$delta = wc_get_order( $delta_id );
		if ( ! $delta || absint( $delta->get_meta( '_mtal_booking_edit_delta_for' ) ) !== $order->get_id() ) {
			return;
		}
		$expires = absint( $delta->get_meta( '_mtal_booking_edit_delta_expires_at' ) );
		echo '<section class="mtal-booking-edit-payment-status"><h4>وضعیت درخواست تغییر رزرو</h4>';
		if ( 'yes' === $delta->get_meta( '_mtal_booking_edit_delta_committed' ) ) {
			echo '<p>پرداخت مابه‌التفاوت دریافت و تغییرات رزرو نهایی شد.</p>';
		} elseif ( 'yes' === $delta->get_meta( '_mtal_booking_edit_delta_late_payment' ) ) {
			echo '<p><strong>نیازمند بررسی مدیر:</strong> پرداخت مابه‌التفاوت پس از پایان مهلت دریافت شده است؛ رزرو قبلی خودکار تغییر نکرده است.</p>';
		} elseif ( 'yes' === $delta->get_meta( '_mtal_booking_edit_delta_failed' ) ) {
			echo '<p>پرداخت ناموفق شد و تاریخ‌های موقت آزاد شدند؛ رزرو قبلی حفظ شده است.</p>';
		} elseif ( 'yes' === $delta->get_meta( '_mtal_booking_edit_delta_cancelled' ) ) {
			echo '<p>درخواست تغییر رزرو لغو شد و لینک پرداخت باطل است.</p>';
		} elseif ( 'yes' === $delta->get_meta( '_mtal_booking_edit_delta_expired' ) || ( $expires && $expires <= time() ) ) {
			echo '<p>مهلت پرداخت پایان یافت؛ رزرو قبلی بدون تغییر حفظ شد.</p>';
		} elseif ( in_array( $delta->get_status(), array( 'mtal-delta-pay', 'pending' ), true ) ) {
			echo '<p><strong>در انتظار پرداخت مابه‌التفاوت</strong></p>';
			echo '<p>سفارش پرداخت: #' . esc_html( $delta->get_order_number() ) . '</p>';
			echo '<p>مبلغ: ' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $delta->get_total(), array( 'currency' => $delta->get_currency() ) ) ) . '</p>';
			if ( $expires ) {
				echo '<p>زمان باقی‌مانده: ' . esc_html( human_time_diff( time(), $expires ) ) . '</p>';
			}
			echo '<p>لینک پرداخت برای مشتری ایمیل شده و در جزئیات رزرو او نمایش داده می‌شود.</p>';
		} elseif ( $delta->is_paid() ) {
			echo '<p>پرداخت دریافت شده و نهایی‌سازی تغییر رزرو در حال انجام است.</p>';
		}
		echo '</section>';
	}

	private static function render_edit_credit_section( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$entries = $order->get_meta( '_mtal_booking_edit_credit_entries', true );
		if ( ! is_array( $entries ) || empty( $entries ) ) {
			return;
		}
		$active_total = 0;
		echo '<section class="mtal-booking-edit-credit"><h4>اعتبار ناشی از تغییرات رزرو</h4>';
		echo '<p>این مبالغ سابقه داخلی اعتبار هستند و به‌معنای انتقال وجه یا بازپرداخت واقعی نیستند.</p>';
		echo '<table class="shop_table"><thead><tr><th>مبلغ</th><th>تاریخ ثبت</th><th>ثبت‌کننده</th><th>توضیحات</th></tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$amount = isset( $entry['amount'] ) ? (float) $entry['amount'] : 0;
			$deleted = ! empty( $entry['deleted_at'] );
			if ( ! $deleted ) {
				$applied = isset( $entry['applied_amount'] ) ? max( 0, (float) $entry['applied_amount'] ) : 0;
				$active_total += max( 0, $amount - $applied );
			}
			$user = ! empty( $entry['created_by'] ) ? get_user_by( 'id', absint( $entry['created_by'] ) ) : false;
			$created = ! empty( $entry['created_at'] ) ? wp_date( 'Y-m-d H:i', absint( $entry['created_at'] ), wp_timezone() ) : '—';
			echo '<tr' . ( $deleted ? ' class="is-deleted"' : '' ) . '>';
			echo '<td>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $amount, array( 'currency' => $order->get_currency() ) ) ) . '</td>';
			echo '<td>' . esc_html( $created ) . '</td>';
			echo '<td>' . esc_html( $user ? $user->display_name : 'سیستم' ) . '</td>';
			echo '<td>' . esc_html( isset( $entry['description'] ) ? $entry['description'] : '—' ) . ( $deleted ? ' — حذف‌شده' : '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p><strong>اعتبار فعال: </strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $active_total, array( 'currency' => $order->get_currency() ) ) ) . '</p>';
		echo '</section>';
	}

	private static function render_decision_form( $order_id, $decision, $label, $class_name ) {
		$form_class = 'approve' === $decision ? 'mtal-booking-decision-form mtal-booking-decision-form--approve' : 'mtal-booking-decision-form';
		echo '<form method="post" class="' . esc_attr( $form_class ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_my_account_booking_decision">';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( absint( $order_id ) ) . '">';
		echo '<input type="hidden" name="decision" value="' . esc_attr( $decision ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'mtal_my_account_booking_decision_' . absint( $order_id ) ) ) . '">';
		echo '<button type="submit" class="' . esc_attr( $class_name ) . '"';
		if ( 'reject' === $decision ) {
			echo ' onclick="return confirm(\'درخواست رد و تاریخ‌ها آزاد شوند؟\')"';
		}
		echo '>' . esc_html( $label ) . '</button></form>';
	}


	/**
	 * Build a stable URL for the bookings list while preserving its current filters.
	 */
	private static function get_booking_list_url() {
		$url = self::$admin_context
			? add_query_arg( 'page', 'mtal-booking-management', admin_url( 'admin.php' ) )
			: ( function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::ENDPOINT ) : home_url( '/' ) );
		$args = array();
		foreach ( array( 'mtal_booking_type', 'mtal_booking_status', 'mtal_booking_suite', 'mtal_booking_search', 'mtal_booking_page' ) as $key ) {
			if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
				continue;
			}
			$value = wp_unslash( $_GET[ $key ] );
			if ( 'mtal_booking_type' === $key ) {
				$args[ $key ] = sanitize_key( $value );
			} elseif ( 'mtal_booking_status' === $key ) {
				$args[ $key ] = sanitize_text_field( $value );
			} elseif ( 'mtal_booking_search' === $key ) {
				$args[ $key ] = self::normalize_search_term( $value );
			} else {
				$args[ $key ] = absint( $value );
			}
		}
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	private static function get_booking_detail_url( $order_id ) {
		return add_query_arg( 'mtal_booking_order', absint( $order_id ), self::get_booking_list_url() );
	}

	/**
	 * Render one booking in its own account-endpoint view.
	 *
	 * @param WC_Order $order Booking order.
	 */
	private static function render_booking_details( $order ) {
		$order_id = $order->get_id();
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$suite_name = self::get_suite_name( $suite_id );
		$suite_display = class_exists( 'MTAL_Suite_Registry' )
			? MTAL_Suite_Registry::get_display_data( $suite_id )
			: false;
		$suite_image_id = is_array( $suite_display ) && ! empty( $suite_display['imageId'] )
			? absint( $suite_display['imageId'] )
			: 0;
		$name = trim( $order->get_formatted_billing_full_name() );
		$name = $name ? $name : 'مهمان';
		$phone = $order->get_billing_phone();
		$email = $order->get_billing_email();
		$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
		$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
		$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
		$order_status = $order->get_status();
		$status_label = wc_get_order_status_name( $order_status );
		$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
		$is_actionable = 'mtal-pending' === $order_status && $expires > time();
		$is_cancellable = self::is_order_cancellable( $order );
		$template_id = 'mtal-booking-detail-' . absint( $order_id );
		$active_section = isset( $_GET['mtal_booking_section'] ) ? sanitize_key( wp_unslash( $_GET['mtal_booking_section'] ) ) : 'details';
		$sections = self::$admin_context ? array( 'details', 'lifecycle', 'edit', 'finance' ) : array( 'details', 'lifecycle', 'finance' );
		if ( ! in_array( $active_section, $sections, true ) ) {
			$active_section = 'details';
		}
		$detail_tabs = array(
			'details'   => array( 'label' => 'جزئیات رزرو', 'icon' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>' ),
			'lifecycle' => array( 'label' => 'چرخه عملیاتی', 'icon' => '<circle cx="5" cy="6" r="2"/><circle cx="19" cy="18" r="2"/><path d="M7 6h5a3 3 0 0 1 3 3v3a3 3 0 0 0 3 3h1"/>' ),
			'edit'      => array( 'label' => 'ویرایش و تخفیف', 'icon' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z"/>' ),
			'finance'   => array( 'label' => 'امور مالی', 'icon' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>' ),
		);
		if ( ! self::$admin_context ) {
			unset( $detail_tabs['edit'] );
		}

		echo '<section class="mtal-account-booking-detail" data-mtal-booking-detail>';
		echo '<div class="mtal-account-booking-detail__topbar">';
		echo '<a class="mtal-account-booking-detail__back" href="' . esc_url( self::get_booking_list_url() ) . '"><span aria-hidden="true">←</span> بازگشت به فهرست رزروها</a>';
		echo '<div class="mtal-account-booking-detail__status">' . self::render_status_badge( $order_status, $status_label ) . '</div>';
		echo '</div>';
		echo '<header class="mtal-account-booking-detail__header">';
		echo '<div class="mtal-account-booking-detail__header-main">';
		if ( $suite_image_id ) {
			$suite_image = wp_get_attachment_image(
				$suite_image_id,
				'medium',
				false,
				array(
					'alt'     => $suite_name,
					'loading' => 'lazy',
				)
			);
			if ( $suite_image ) {
				echo '<div class="mtal-account-booking-detail__suite-image">' . wp_kses_post( $suite_image ) . '</div>';
			}
		}
		echo '<div class="mtal-account-booking-detail__heading"><p class="mtal-account-booking-detail__eyebrow">مدیریت رزرو</p><h2>جزئیات رزرو ' . esc_html( self::format_booking_reference( 'WEB', $order->get_order_number() ) ) . '</h2>';
		echo '<p class="mtal-account-booking-detail__subtitle">' . esc_html( $suite_name ) . ' · ' . esc_html( $name ) . '</p></div></div>';
		echo '</header>';
		echo '<div class="mtal-account-booking-detail__summary">';
		echo '<div><span>مشتری</span><strong>' . esc_html( $name ) . '</strong></div>';
		echo '<div><span>سوئیت</span><strong>' . esc_html( $suite_name ) . '</strong></div>';
		echo '<div><span>تاریخ اقامت</span><strong>' . esc_html( ( $check_in ? $check_in : '—' ) . ' تا ' . ( $check_out ? $check_out : '—' ) ) . '</strong></div>';
		echo '<div><span>تعداد مسافران</span><strong>' . esc_html( $guests ? $guests . ' نفر' : '—' ) . '</strong></div>';
		echo '<div><span>مبلغ فعلی</span><strong>' . wp_kses_post( self::format_booking_price_persian( self::get_current_booking_total( $order ), $order->get_currency() ) ) . '</strong></div>';
		echo '</div>';
		echo self::render_lifecycle_status_rail( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="mtal-account-booking-detail__workspace">';
		echo '<nav class="mtal-account-booking-detail__nav" role="tablist" aria-label="بخش‌های مدیریت رزرو">';
		foreach ( $detail_tabs as $key => $tab ) {
			$is_active = $active_section === $key;
			echo '<button type="button" class="mtal-account-booking-detail__nav-item' . ( $is_active ? ' is-active' : '' ) . '" id="' . esc_attr( $template_id . '-tab-' . $key ) . '" role="tab" aria-selected="' . ( $is_active ? 'true' : 'false' ) . '" aria-controls="' . esc_attr( $template_id . '-panel-' . $key ) . '" data-mtal-booking-section="' . esc_attr( $key ) . '"><svg viewBox="0 0 24 24" aria-hidden="true">' . $tab['icon'] . '</svg><span>' . esc_html( $tab['label'] ) . '</span></button>';
		}
		echo '</nav>';
		echo '<div class="mtal-account-booking-detail__content">';
		echo '<section class="mtal-account-booking-detail__panel' . ( 'details' === $active_section ? ' is-active' : '' ) . '" id="' . esc_attr( $template_id . '-panel-details' ) . '" role="tabpanel" aria-labelledby="' . esc_attr( $template_id . '-tab-details' ) . '" data-mtal-booking-panel="details"' . ( 'details' !== $active_section ? ' hidden' : '' ) . '>';
		echo '<div class="mtal-account-booking__table-wrap"><table class="mtal-account-booking__table"><tbody>';
		self::render_table_row( 'نام مشتری', esc_html( $name ) );
		self::render_table_row( 'شماره تماس', $phone ? esc_html( $phone ) : '—' );
		self::render_table_row( 'ایمیل', $email ? esc_html( $email ) : '—' );
		self::render_table_row( 'سوئیت', esc_html( $suite_name ) );
		self::render_table_row( 'شناسه رزرو', esc_html( self::format_booking_reference( 'WEB', $order->get_order_number() ) ) );
		self::render_table_row( 'تاریخ ورود', esc_html( $check_in ? $check_in : '—' ) );
		self::render_table_row( 'تاریخ خروج', esc_html( $check_out ? $check_out : '—' ) );
		self::render_table_row( 'تعداد مسافران', $guests ? esc_html( $guests . ' نفر' ) : '—' );
		self::render_table_row( 'مبلغ فعلی رزرو', self::format_booking_price_persian( self::get_current_booking_total( $order ), $order->get_currency() ) );
		self::render_table_row( 'مبلغ سفارش اصلی', MTAL_Persian_Calendar::format_price_persian( $order->get_total(), array( 'currency' => $order->get_currency() ) ) );
		self::render_table_row( 'وضعیت سفارش', self::render_status_badge( $order_status, $status_label ) );
		self::render_table_row( 'تاریخ ثبت', $order->get_date_created() ? esc_html( class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::format_jalali_datetime( ( new DateTimeImmutable( '@' . $order->get_date_created()->getTimestamp() ) )->setTimezone( wp_timezone() ) ) : wc_format_datetime( $order->get_date_created() ) ) : '—' );
		self::render_table_row( 'مهلت درخواست', $expires ? esc_html( class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::format_jalali_datetime( ( new DateTimeImmutable( '@' . $expires ) )->setTimezone( wp_timezone() ) ) : wp_date( 'Y-m-d H:i:s', $expires, wp_timezone() ) ) : '—' );
		if ( $order->get_customer_note() ) {
			self::render_table_row( 'یادداشت مشتری', esc_html( $order->get_customer_note() ) );
		}
		echo '</tbody></table></div>';
		if ( $is_actionable ) {
			echo '<div class="mtal-account-booking-detail__actions">';
			self::render_decision_form( $order_id, 'approve', 'تأیید و ارسال لینک پرداخت', 'mtal-account-booking-modal__approve' );
			self::render_decision_form( $order_id, 'reject', 'رد درخواست و آزادسازی تاریخ‌ها', 'mtal-account-booking-modal__reject' );
			echo '</div>';
		} elseif ( 'mtal-pending' === $order_status ) {
			echo '<p class="mtal-account-booking__notice">مهلت این درخواست به پایان رسیده است و امکان تصمیم‌گیری ندارد.</p>';
		}
		if ( $is_cancellable ) {
			echo '<div class="mtal-account-booking-detail__actions">';
			self::render_cancellation_form( $order_id, 'mtal-account-booking-modal__cancel', 'لغو رزرو' );
			echo '</div>';
		}
		echo '</section>';
		echo '<section class="mtal-account-booking-detail__panel' . ( 'lifecycle' === $active_section ? ' is-active' : '' ) . '" id="' . esc_attr( $template_id . '-panel-lifecycle' ) . '" role="tabpanel" aria-labelledby="' . esc_attr( $template_id . '-tab-lifecycle' ) . '" data-mtal-booking-panel="lifecycle"' . ( 'lifecycle' !== $active_section ? ' hidden' : '' ) . '>';
		self::render_lifecycle_details( $order );
		echo '</section>';
		if ( self::$admin_context ) {
			echo '<section class="mtal-account-booking-detail__panel' . ( 'edit' === $active_section ? ' is-active' : '' ) . '" id="' . esc_attr( $template_id . '-panel-edit' ) . '" role="tabpanel" aria-labelledby="' . esc_attr( $template_id . '-tab-edit' ) . '" data-mtal-booking-panel="edit"' . ( 'edit' !== $active_section ? ' hidden' : '' ) . '>';
			self::render_edit_form( $order );
			self::render_edit_payment_status( $order );
			self::render_manual_discount_section( $order );
			echo '</section>';
		}
		echo '<section class="mtal-account-booking-detail__panel' . ( 'finance' === $active_section ? ' is-active' : '' ) . '" id="' . esc_attr( $template_id . '-panel-finance' ) . '" role="tabpanel" aria-labelledby="' . esc_attr( $template_id . '-tab-finance' ) . '" data-mtal-booking-panel="finance"' . ( 'finance' !== $active_section ? ' hidden' : '' ) . '>';
		if ( class_exists( 'MTAL_Booking_Refunds' ) ) {
			MTAL_Booking_Refunds::render_order_section( $order, false );
		}
		self::render_edit_credit_section( $order );
		echo '</section>';
		echo '</div></div></section>';
	}

	/**
	 * Render the shared booking-management experience inside WordPress admin.
	 * The WooCommerce endpoint remains unchanged and uses the same business logic.
	 */
	public static function render_admin_page() {
		if ( ! self::can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		self::$admin_context = true;
		self::render_endpoint();
		self::$admin_context = false;
	}

	public static function render_admin_table( $orders, $manual_records = array(), $history_records = array() ) {
		if ( ! self::$admin_context ) {
			return;
		}
		echo '<div class="mtal-admin-bookings-table-wrap" data-mtal-bookings-table>';
		echo '<table class="widefat fixed striped mtal-admin-bookings-table"><thead><tr>';
		echo '<th>شماره رزرو</th><th>نوع رزرو</th><th>مشتری و تماس</th><th>سوئیت</th><th>تاریخ اقامت</th><th>نفرات</th><th>مبلغ</th><th>وضعیت / مهلت</th><th>عملیات</th>';
		echo '</tr></thead><tbody>';
		$has_rows = false;
		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof WC_Order || ! $order->get_meta( '_mtal_booking_suite_id' ) ) {
				continue;
			}
			$order_id = $order->get_id();
			$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
			if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
				continue;
			}
			$has_rows = true;
			$customer = trim( $order->get_formatted_billing_full_name() );
			$customer = $customer ? $customer : 'مهمان';
			$phone = $order->get_billing_phone();
			$suite_name = self::get_suite_name( $suite_id );
			$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
			$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
			$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
			$status = $order->get_status();
			$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
			$created = $order->get_date_created();
			$detail_url = self::get_booking_detail_url( $order_id );
			$financial_html = self::format_booking_price_persian( self::get_current_booking_total( $order ), $order->get_currency() );
			if ( class_exists( 'MTAL_Booking_Refunds' ) ) {
				$financial = MTAL_Booking_Refunds::get_summary( $order );
				$financial_html .= '<br><small>مانده پس از بازپرداخت واقعی: ' . self::format_booking_price_persian( $financial['paid'], $order->get_currency() ) . '</small>';
				$financial_html .= '<br><small>استرداد داخلی: ' . self::format_booking_price_persian( $financial['internal'], $order->get_currency() ) . '</small>';
				$financial_html .= '<br><small>مانده قابل ثبت: ' . self::format_booking_price_persian( $financial['remaining'], $order->get_currency() ) . '</small>';
			}
			echo '<tr>';
			echo '<td><a href="' . esc_url( $detail_url ) . '">' . esc_html( self::format_booking_reference( 'WEB', $order->get_order_number() ) ) . '</a>';
			if ( $created ) {
				echo '<br><small>' . esc_html( class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::format_jalali_datetime( ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( wp_timezone() ) ) : wc_format_datetime( $created ) ) . '</small>';
			}
			echo '</td>';
			echo '<td>رزرو اینترنتی</td>';
			echo '<td>' . esc_html( $customer ) . '<br><small>' . esc_html( $phone ? $phone : '—' ) . '</small></td>';
			echo '<td>' . esc_html( $suite_name ) . '</td>';
			echo '<td>' . esc_html( ( $check_in ? $check_in : '—' ) . ' تا ' . ( $check_out ? $check_out : '—' ) ) . '</td>';
			echo '<td>' . esc_html( $guests ? $guests : '—' ) . '</td>';
			echo '<td>' . wp_kses_post( $financial_html ) . '</td>';
			echo '<td>' . wp_kses_post( self::render_status_badge( $status, wc_get_order_status_name( $status ) ) );
			if ( $expires && in_array( $status, array( 'mtal-pending', 'pending' ), true ) ) {
				echo '<br><small>' . esc_html( $expires > time() ? 'مهلت باقی‌مانده: ' . human_time_diff( time(), $expires ) : 'مهلت پایان یافته' ) . '</small>';
			}
			echo '</td><td><a class="button button-small" href="' . esc_url( $detail_url ) . '">جزئیات</a>';
			if ( 'mtal-pending' === $status && $expires > time() ) {
				echo '<div class="mtal-admin-bookings-table__decisions">';
				self::render_decision_form( $order_id, 'approve', 'تأیید', 'mtal-account-booking-row__approve' );
				self::render_decision_form( $order_id, 'reject', 'رد', 'mtal-account-booking-row__reject' );
				echo '</div>';
			}
			echo '</td></tr>';
		}
		foreach ( array( 'manual' => (array) $manual_records, 'history' => (array) $history_records ) as $source => $records ) {
			foreach ( $records as $record ) {
				$suite_id = absint( $record->suite_id );
				if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
					continue;
				}
				$has_rows = true;
				$record_id = absint( $record->id );
				$prefix = 'manual' === $source ? 'MAN' : 'HIS';
				$customer = trim( (string) $record->first_name . ' ' . (string) $record->last_name );
				$customer = $customer ? $customer : 'مشتری';
				$suite_name = self::get_suite_name( $suite_id );
				$bridge_order = 'manual' === $source && ! empty( $record->wc_order_id ) && function_exists( 'wc_get_order' ) ? wc_get_order( absint( $record->wc_order_id ) ) : false;
				$manual_lifecycle_status = $bridge_order && class_exists( 'MTAL_Booking_Lifecycle' ) ? MTAL_Booking_Lifecycle::get_status( $bridge_order ) : '';
				$manual_completed = $bridge_order && ( $bridge_order->is_paid() || 'completed' === $bridge_order->get_status() || $manual_lifecycle_status );
				$status_label = 'manual' === $source
					? ( 'cancelled' === $record->status ? 'لغوشده' : ( $manual_completed ? 'تکمیل‌شده' : ( $bridge_order ? 'در انتظار پرداخت یا تأیید نهایی' : 'در انتظار تأیید نهایی' ) ) )
					: 'سابقه تاریخی';
				$edit_url = 'manual' === $source
					? add_query_arg( array( 'page' => 'mtal-manual-bookings', 'edit_manual' => $record_id ), admin_url( 'admin.php' ) )
					: add_query_arg( array( 'page' => 'mtal-manual-bookings', 'edit_history' => $record_id ), admin_url( 'admin.php' ) );
				echo '<tr><td><a href="' . esc_url( $edit_url ) . '">' . esc_html( self::format_booking_reference( $prefix, $record_id ) ) . '</a></td>';
				echo '<td>' . esc_html( 'manual' === $source ? 'رزرو دستی' : 'سابقه تاریخی' ) . '</td>';
				echo '<td>' . esc_html( $customer ) . '<br><small>' . esc_html( $record->phone ? $record->phone : '—' ) . '</small></td>';
				echo '<td>' . esc_html( $suite_name ) . '</td>';
				echo '<td>' . esc_html( (string) $record->check_in . ' تا ' . (string) $record->check_out ) . '</td>';
				echo '<td>' . esc_html( absint( $record->guests ) ) . '</td>';
				echo '<td>' . wp_kses_post( self::format_booking_price_persian( absint( $record->total_amount ), 'IRT' ) ) . '</td>';
				echo '<td>' . esc_html( $status_label ) . '</td><td>';
				if ( 'manual' === $source && 'confirmed' === $record->status ) {
					echo '<a class="button button-small" href="' . esc_url( $edit_url ) . '">ویرایش</a> ';
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:3px 0;">';
					echo '<input type="hidden" name="action" value="mtal_cancel_manual_booking"><input type="hidden" name="booking_id" value="' . esc_attr( $record_id ) . '"><input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
					wp_nonce_field( 'mtal_cancel_manual_booking_' . $record_id );
					echo '<button type="submit" class="button button-small" onclick="return confirm(\'این رزرو دستی لغو و تاریخ‌های آن آزاد شوند؟ وجهی به‌صورت خودکار مسترد نمی‌شود.\')">لغو رزرو</button></form>';
				} elseif ( 'manual' === $source && 'cancelled' === $record->status ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:3px 0;"><input type="hidden" name="action" value="mtal_reactivate_manual_booking"><input type="hidden" name="booking_id" value="' . esc_attr( $record_id ) . '"><input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
					wp_nonce_field( 'mtal_reactivate_manual_booking_' . $record_id );
					echo '<button type="submit" class="button button-small" onclick="return confirm(\'رزرو دوباره تأیید شود؟ فقط در صورت آزاد بودن تمام تاریخ‌ها، رزرو به تقویم بازمی‌گردد.\')">تأیید مجدد</button></form>';
				} elseif ( 'history' === $source ) {
					echo '<a class="button button-small" href="' . esc_url( $edit_url ) . '">ویرایش</a> ';
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:3px 0;"><input type="hidden" name="action" value="mtal_delete_stay_history"><input type="hidden" name="history_id" value="' . esc_attr( $record_id ) . '"><input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
					wp_nonce_field( 'mtal_delete_stay_history_' . $record_id );
					echo '<button type="submit" class="button button-small" onclick="return confirm(\'این سابقه تاریخی برای همیشه حذف شود؟ این عملیات قابل بازگشت نیست.\')">حذف</button></form>';
				} else {
					echo '—';
				}
				if ( 'manual' === $source && class_exists( 'MTAL_Manual_Booking_Lifecycle_Bridge' ) ) {
					echo wp_kses_post( MTAL_Manual_Booking_Lifecycle_Bridge::render_controls( $record, self::get_booking_list_url() ) );
				}
				echo '</td></tr>';
			}
		}
		if ( ! $has_rows ) {
			echo '<tr><td colspan="8">رزروی با این فیلتر پیدا نشد.</td></tr>';
		}

		echo '</tbody></table></div>';
	}

	private static function render_manager_external_records( $manual_records, $history_records, $force_cards = false ) {
		$render_table = self::$admin_context && ! $force_cards;
		$sections = array(
			'manual' => array( 'title' => 'رزروهای دستی', 'records' => (array) $manual_records ),
			'history' => array( 'title' => 'سوابق تاریخی اقامت', 'records' => (array) $history_records ),
		);
		foreach ( $sections as $source => $section ) {
			if ( empty( $section['records'] ) ) {
				continue;
			}

			echo '<section class="mtal-admin-bookings-source-section mtal-admin-bookings-source-section--' . esc_attr( $source ) . '">';
			echo '<h4>' . esc_html( $section['title'] ) . '</h4>';

			if ( $render_table ) {
				echo '<div class="mtal-admin-bookings-table-wrap" data-mtal-bookings-table><table class="widefat fixed striped mtal-admin-bookings-table"><thead><tr>';
				echo '<th>شناسه</th><th>مشتری و تماس</th><th>سوئیت</th><th>تاریخ اقامت</th><th>نفرات</th><th>مبلغ</th><th>وضعیت</th><th>منبع رزرو</th><th>نوع ثبت</th><th>عملیات</th>';
				echo '</tr></thead><tbody>';
			} else {
				echo '<div class="mtal-account-bookings-grid">';
			}

			foreach ( $section['records'] as $record ) {
				$suite_id = absint( $record->suite_id );
				if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
					continue;
				}
				$record_id = absint( $record->id );
				$customer_name = trim( (string) $record->first_name . ' ' . (string) $record->last_name );
				$customer_name = $customer_name ? $customer_name : 'مشتری';
				$suite_name = self::get_suite_name( $suite_id );
				$amount = absint( $record->total_amount );
				$created_label = '';
				if ( ! empty( $record->created_at ) ) {
					try {
						$created = ( new DateTimeImmutable( $record->created_at, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() );
						$created_label = class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::format_jalali_datetime( $created ) : $created->format( 'Y-m-d H:i' );
					} catch ( Exception $exception ) {
						$created_label = '';
					}
				}
				$bridge_order = 'manual' === $source && ! empty( $record->wc_order_id ) && function_exists( 'wc_get_order' ) ? wc_get_order( absint( $record->wc_order_id ) ) : false;
				$manual_lifecycle_status = $bridge_order && class_exists( 'MTAL_Booking_Lifecycle' ) ? MTAL_Booking_Lifecycle::get_status( $bridge_order ) : '';
				$manual_completed = $bridge_order && ( $bridge_order->is_paid() || 'completed' === $bridge_order->get_status() || $manual_lifecycle_status );
				$manual_status_class = 'cancelled' === $record->status ? 'cancelled' : ( $manual_completed ? 'completed' : 'pending' );
				if ( 'manual' === $source ) {
					$status_label = 'cancelled' === $record->status
						? 'لغوشده'
						: ( $manual_completed ? 'تکمیل‌شده' : ( $bridge_order ? 'در انتظار پرداخت یا تأیید نهایی' : 'در انتظار تأیید نهایی' ) );
					$type_label = 'دستی';
					$source_label = 'ثبت توسط مدیر';
				} else {
					$status_label = 'سابقه تاریخی';
					$type_label = 'آرشیو';
					$source_labels = array(
						'jabameh' => 'جاباما',
						'jajiga' => 'جاجیگا',
						'otaghak' => 'اتاقک',
						'shab' => 'شب',
						'in_person' => 'حضوری',
						'telephone' => 'تلفنی',
						'website' => 'وب‌سایت',
						'other_company' => 'شرکت دیگر',
					);
					$source_label = isset( $source_labels[ $record->source ] ) ? $source_labels[ $record->source ] : 'سایر';
				}

				if ( $render_table ) {
					echo '<tr><td>' . esc_html( self::format_booking_reference( 'manual' === $source ? 'MAN' : 'HIS', $record_id ) ) . ( $created_label ? '<br><small>' . esc_html( $created_label ) . '</small>' : '' ) . '</td>';
					echo '<td>' . esc_html( $customer_name ) . '<br><small>' . esc_html( $record->phone ? $record->phone : '—' ) . '</small></td>';
					echo '<td>' . esc_html( $suite_name ) . '</td>';
					echo '<td>' . esc_html( (string) $record->check_in . ' تا ' . (string) $record->check_out ) . '</td>';
					echo '<td>' . esc_html( absint( $record->guests ) ) . '</td>';
					echo '<td>' . wp_kses_post( self::format_booking_price_persian( $amount, 'IRT' ) ) . '</td>';
					echo '<td>' . esc_html( $status_label ) . '</td><td>' . esc_html( $source_label ) . '</td><td>' . esc_html( $type_label ) . '</td><td>';
					if ( 'manual' === $source && 'confirmed' === $record->status ) {
						$edit_url = add_query_arg( array( 'page' => 'mtal-manual-bookings', 'edit_manual' => $record_id ), admin_url( 'admin.php' ) );
						echo '<a class="button button-small" href="' . esc_url( $edit_url ) . '">ویرایش</a> ';
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:3px 0;">';
						echo '<input type="hidden" name="action" value="mtal_cancel_manual_booking"><input type="hidden" name="booking_id" value="' . esc_attr( $record_id ) . '">';
						echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
						wp_nonce_field( 'mtal_cancel_manual_booking_' . $record_id );
						echo '<button type="submit" class="button button-small" onclick="return confirm(\'این رزرو دستی لغو و تاریخ‌های آن آزاد شوند؟ وجهی به‌صورت خودکار مسترد نمی‌شود.\')">لغو رزرو</button></form>';
					} elseif ( 'manual' === $source && 'cancelled' === $record->status ) {
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:3px 0;">';
						echo '<input type="hidden" name="action" value="mtal_reactivate_manual_booking"><input type="hidden" name="booking_id" value="' . esc_attr( $record_id ) . '">';
						echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
						wp_nonce_field( 'mtal_reactivate_manual_booking_' . $record_id );
						echo '<button type="submit" class="button button-small" onclick="return confirm(\'رزرو دوباره تأیید شود؟ فقط در صورت آزاد بودن تمام تاریخ‌ها، رزرو به تقویم بازمی‌گردد.\')">تأیید مجدد</button></form>';
					} elseif ( 'history' === $source ) {
						$edit_url = add_query_arg( array( 'page' => 'mtal-manual-bookings', 'edit_history' => $record_id ), admin_url( 'admin.php' ) );
						echo '<a class="button button-small" href="' . esc_url( $edit_url ) . '">ویرایش</a> ';
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:3px 0;">';
						echo '<input type="hidden" name="action" value="mtal_delete_stay_history"><input type="hidden" name="history_id" value="' . esc_attr( $record_id ) . '">';
						echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
						wp_nonce_field( 'mtal_delete_stay_history_' . $record_id );
						echo '<button type="submit" class="button button-small" onclick="return confirm(\'این سابقه تاریخی برای همیشه حذف شود؟ این عملیات قابل بازگشت نیست.\')">حذف</button></form>';
					} else {
						echo '—';
					}
					echo '</td></tr>';
					continue;
				}

				$suite_display = class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_display_data( $suite_id ) : false;
				$suite_image_id = is_array( $suite_display ) && ! empty( $suite_display['imageId'] ) ? absint( $suite_display['imageId'] ) : 0;
				$suite_image = $suite_image_id ? wp_get_attachment_image( $suite_image_id, 'medium', false, array( 'class' => 'mtal-account-booking-row__suite-image', 'alt' => $suite_name ) ) : '';
				$phone = (string) $record->phone;
				$tel_phone = preg_replace( '/(?!^\\+)[^0-9]/', '', strtr( $phone, array(
					'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
					'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
				) ) );
				$edit_endpoint_url = self::$admin_context
					? add_query_arg( 'page', 'mtal-manual-bookings', admin_url( 'admin.php' ) )
					: ( function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'mtal-manual-bookings' ) : home_url( '/' ) );

				echo '<article class="mtal-account-booking-row mtal-account-booking-row--external mtal-account-booking-row--' . esc_attr( $source ) . '">';
				echo '<header class="mtal-account-booking-row__suite-head">';
				if ( $suite_image ) {
					echo '<span class="mtal-account-booking-row__suite-image-wrap">' . wp_kses_post( $suite_image ) . '</span>';
				}
				echo '<h4 class="mtal-account-booking-row__suite-title">' . esc_html( $suite_name ) . '</h4>';
				echo '<span class="mtal-account-booking-row__record-type">' . esc_html( 'manual' === $source ? 'رزرو دستی' : 'سابقه تاریخی' ) . '</span></header>';
				if ( 'manual' === $source ) {
					if ( $bridge_order ) {
						echo self::render_lifecycle_status_rail( $bridge_order, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup is generated by the renderer.
						self::render_lifecycle_details( $bridge_order );
					} else {
						echo '<section class="mtal-lifecycle-rail"><div class="mtal-lifecycle-rail__heading"><strong>چرخه رزرو</strong><span>هنوز آغاز نشده</span></div><p>این چرخه پس از پرداخت موفق یا تأیید نهایی مدیر آغاز می‌شود.</p></section>';
					}
				}
				echo '<div class="mtal-account-booking-row__fields">';
				self::render_field( 'شناسه رزرو', esc_html( self::format_booking_reference( 'manual' === $source ? 'MAN' : 'HIS', $record_id ) ) . ( $created_label ? '<br><small>' . esc_html( $created_label ) . '</small>' : '' ) );
				self::render_field( 'نام مشتری', esc_html( $customer_name ) );
				self::render_field( 'شماره تلفن', $phone && $tel_phone ? '<a href="tel:' . esc_attr( $tel_phone ) . '">' . esc_html( $phone ) . '</a>' : '—' );
				self::render_field( 'تعداد نفرات', esc_html( MTAL_Persian_Calendar::format_number_persian( absint( $record->guests ) ) . ' نفر' ) );
				self::render_field( 'تاریخ اقامت', esc_html( MTAL_Persian_Calendar::to_persian_digits( (string) $record->check_in ) . ' تا ' . MTAL_Persian_Calendar::to_persian_digits( (string) $record->check_out ) ) );
				self::render_field( 'مبلغ', self::format_booking_price_persian( $amount, 'IRT' ) );
				self::render_field( 'وضعیت', self::render_status_badge( 'manual' === $source ? $manual_status_class : 'history', $status_label ) );
				self::render_field( 'منبع / نوع ثبت', esc_html( $source_label . ' — ' . $type_label ) );
				if ( ! empty( $record->notes ) ) {
					self::render_field( 'یادداشت', nl2br( esc_html( (string) $record->notes ) ), 'mtal-account-booking__field--' . esc_attr( $source ) . '-note' );
				}
				echo '</div><div class="mtal-account-booking-row__actions mtal-account-booking-row__external-actions">';

				if ( 'manual' === $source && 'confirmed' === $record->status ) {
					$edit_url = add_query_arg( 'edit_manual', $record_id, $edit_endpoint_url );
					echo '<a class="mtal-account-booking-row__external-button" href="' . esc_url( $edit_url ) . '">ویرایش</a>';
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-account-booking-row__external-form">';
					echo '<input type="hidden" name="action" value="mtal_cancel_manual_booking"><input type="hidden" name="booking_id" value="' . esc_attr( $record_id ) . '">';
					echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
					wp_nonce_field( 'mtal_cancel_manual_booking_' . $record_id );
					echo '<button type="submit" class="mtal-account-booking-row__external-button mtal-account-booking-row__external-button--danger" onclick="return confirm(\'این رزرو دستی لغو و تاریخ‌های آن آزاد شوند؟ وجهی به‌صورت خودکار مسترد نمی‌شود.\')">لغو رزرو</button></form>';
				} elseif ( 'manual' === $source && 'cancelled' === $record->status ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-account-booking-row__external-form">';
					echo '<input type="hidden" name="action" value="mtal_reactivate_manual_booking"><input type="hidden" name="booking_id" value="' . esc_attr( $record_id ) . '">';
					echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
					wp_nonce_field( 'mtal_reactivate_manual_booking_' . $record_id );
					echo '<button type="submit" class="mtal-account-booking-row__external-button" onclick="return confirm(\'رزرو دوباره تأیید شود؟ فقط در صورت آزاد بودن تمام تاریخ‌ها، رزرو به تقویم بازمی‌گردد.\')">تأیید مجدد</button></form>';
				} elseif ( 'history' === $source ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mtal-account-booking-row__external-form mtal-account-booking-row__external-form--history-delete">';
					echo '<input type="hidden" name="action" value="mtal_delete_stay_history"><input type="hidden" name="history_id" value="' . esc_attr( $record_id ) . '">';
					echo '<input type="hidden" name="return_url" value="' . esc_url( self::get_booking_list_url() ) . '">';
					wp_nonce_field( 'mtal_delete_stay_history_' . $record_id );
					echo '<button type="submit" class="mtal-account-booking-row__external-button mtal-account-booking-row__external-button--danger" onclick="return confirm(\'این سابقه تاریخی برای همیشه حذف شود؟ این عملیات قابل بازگشت نیست.\')">حذف</button></form>';
				}
				if ( 'manual' === $source && class_exists( 'MTAL_Manual_Booking_Lifecycle_Bridge' ) ) {
					echo wp_kses_post( MTAL_Manual_Booking_Lifecycle_Bridge::render_controls( $record, self::get_booking_list_url() ) );
				}
				echo '</div></article>';
			}

			echo $render_table ? '</tbody></table></div>' : '</div>';
			echo '</section>';
		}
	}

	public static function render_endpoint() {
		if ( ! self::can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			echo '<p>برای مشاهده رزروها، ووکامرس باید فعال باشد.</p>';
			return;
		}

		$type_filter = isset( $_GET['mtal_booking_type'] ) ? sanitize_key( wp_unslash( $_GET['mtal_booking_type'] ) ) : 'all';
		if ( ! in_array( $type_filter, array( 'all', 'online', 'manual', 'history' ), true ) ) {
			$type_filter = 'all';
		}
		$options = self::get_status_options();
		$status = isset( $_GET['mtal_booking_status'] ) ? sanitize_text_field( wp_unslash( $_GET['mtal_booking_status'] ) ) : 'all';
		if ( ! isset( $options[ $status ] ) || ! in_array( $type_filter, array( 'all', 'online' ), true ) ) {
			$status = 'all';
		}
		$manageable_suite_ids = self::get_manageable_suite_ids();
		$suite_filter_id = isset( $_GET['mtal_booking_suite'] ) ? absint( $_GET['mtal_booking_suite'] ) : 0;
		if ( $suite_filter_id && ! in_array( $suite_filter_id, $manageable_suite_ids, true ) ) {
			$suite_filter_id = 0;
		}
		$search = isset( $_GET['mtal_booking_search'] ) ? self::normalize_search_term( wp_unslash( $_GET['mtal_booking_search'] ) ) : '';
		$search_active = '' !== trim( $search );
		// Search spans every status and every suite the current manager may access.
		if ( $search_active ) {
			$status = 'all';
			$suite_filter_id = 0;
		}
		$page = isset( $_GET['mtal_booking_page'] ) ? max( 1, absint( $_GET['mtal_booking_page'] ) ) : 1;

		$pending = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'status'     => array( 'mtal-pending' ),
				'limit'      => 1,
				'paginate'   => true,
				'return'     => 'ids',
				'meta_query' => self::get_booking_meta_query(),
			)
		);
		$pending_count = is_object( $pending ) && isset( $pending->total ) ? absint( $pending->total ) : 0;

		$page_class = self::$admin_context ? 'mtal-account-bookings-page mtal-wp-admin-bookings' : 'mtal-account-bookings-page';
		echo '<div class="' . esc_attr( $page_class ) . '" data-mtal-bookings-view="' . ( self::$admin_context ? 'table' : 'cards' ) . '">';
		if ( ! self::$admin_context ) {
			echo '<h3>مدیریت رزروها</h3>';
			echo '<p>رزروهای اینترنتی، رزروهای دستی و سوابق تاریخی اقامت در یک فهرست مدیریتی.</p>';
		}
		if ( in_array( $type_filter, array( 'all', 'online' ), true ) ) {
			echo '<p><strong>در انتظار تأیید مدیر: ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $pending_count ) ) . '</strong></p>';
		}
		if ( isset( $_GET['mtal_lifecycle_settings'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['mtal_lifecycle_settings'] ) ) ) {
			echo '<p class="mtal-account-bookings-notice" role="status">تنظیمات چرخه رزرو ذخیره شد.</p>';
		}

		$notice = isset( $_GET['mtal_booking_notice'] )
			? sanitize_key( wp_unslash( $_GET['mtal_booking_notice'] ) )
			: ( isset( $_GET['manual_notice'] ) ? sanitize_key( wp_unslash( $_GET['manual_notice'] ) ) : ( isset( $_GET['history_notice'] ) ? sanitize_key( wp_unslash( $_GET['history_notice'] ) ) : '' ) );
		$notice_messages = array(
			'decision_saved'        => 'تصمیم مدیر ثبت شد.',
			'cancelled' => 'رزرو دستی لغو شد و تاریخ‌های آن آزاد شدند؛ وجهی به‌صورت خودکار مسترد نشده است.',
			'reactivated' => 'رزرو دستی دوباره تأیید شد و تاریخ‌های آن به تقویم بازگشتند.',
			'updated' => 'سابقه تاریخی با موفقیت ویرایش شد.',
			'deleted' => 'سابقه تاریخی حذف شد.',
			'failed' => 'عملیات روی رزرو دستی انجام نشد؛ اطلاعات قبلی حفظ شده است.',
			'mtal_booking_expired'  => 'مهلت درخواست به پایان رسیده و تاریخ‌ها آزاد شدند.',
			'mtal_booking_not_pending' => 'این درخواست دیگر در انتظار تصمیم مدیر نیست.',
			'booking_cancelled' => 'رزرو لغو شد و تاریخ‌ها آزاد شدند؛ وجهی به‌صورت خودکار مسترد نشده است.',
			'mtal_booking_fully_refunded' => 'این سفارش کاملاً مسترد شده و قابل لغو مجدد نیست.',
			'mtal_booking_not_cancellable' => 'این رزرو در وضعیت فعلی قابل لغو نیست یا قبلاً لغو شده است.',
			'mtal_booking_transition_busy' => 'رزرو هم‌زمان در حال تغییر است؛ لطفاً دوباره تلاش کنید.',
			'mtal_booking_forbidden' => 'شما به مدیریت این سوئیت دسترسی ندارید.',
		);
		if ( isset( $notice_messages[ $notice ] ) ) {
			echo '<p class="mtal-account-bookings-notice" role="status">' . esc_html( $notice_messages[ $notice ] ) . '</p>';
		}
		if ( isset( $_GET['manual_notice'] ) && 'failed' === sanitize_key( wp_unslash( $_GET['manual_notice'] ) ) && isset( $_GET['error'] ) ) {
			echo '<p class="mtal-account-bookings-notice" role="alert">' . esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ) . '</p>';
		}

		$lifecycle_setting_notice = isset( $_GET['mtal_lifecycle_setting'] ) ? sanitize_key( wp_unslash( $_GET['mtal_lifecycle_setting'] ) ) : '';
		if ( 'saved' === $lifecycle_setting_notice ) {
			echo '<p class="mtal-account-bookings-notice" role="status">تنظیم این رزرو ذخیره شد.</p>';
		} elseif ( 'failed' === $lifecycle_setting_notice ) {
			echo '<p class="mtal-account-bookings-notice" role="alert">ذخیره تنظیم این رزرو انجام نشد.</p>';
		}
		$edit_notice = isset( $_GET['mtal_booking_edit_notice'] ) ? sanitize_key( wp_unslash( $_GET['mtal_booking_edit_notice'] ) ) : '';
		$edit_notice_messages = array(
			'saved' => 'تغییرات رزرو با موفقیت ثبت شد.',
			'delta_pending' => 'درخواست تغییر رزرو ثبت شد؛ رزرو قبلی تا پرداخت مابه‌التفاوت محفوظ است. لینک پرداخت برای مشتری ایمیل شد و در جزئیات رزرو نیز نمایش داده می‌شود.',
			'busy' => 'رزرو یا تقویم هم‌زمان در حال تغییر است؛ چند لحظه بعد دوباره تلاش کنید.',
			'invalid' => 'اطلاعات ویرایش یا دسترسی به سوئیت انتخابی معتبر نیست.',
			'invalid_dates' => 'تاریخ‌های انتخابی معتبر نیستند.',
			'price_error' => 'قیمت یا ظرفیت تاریخ‌های انتخابی قابل تأیید نیست.',
			'invalid_discount' => 'مبلغ تخفیف واردشده معتبر نیست؛ رزرو قبلی بدون تغییر حفظ شد.',
			'dates_unavailable' => 'بخشی از تاریخ‌های جدید در دسترس نیست؛ رزرو قبلی تغییری نکرد.',
			'delta_order_failed' => 'ساخت سفارش مابه‌التفاوت انجام نشد؛ رزرو قبلی حفظ شد.',
			'commit_failed' => 'نهایی‌سازی امن تاریخ‌ها انجام نشد؛ اطلاعات رزرو قبلی بازگردانده شد.',
			'not_editable' => 'این رزرو در وضعیت فعلی قابل ویرایش نیست.',
			'forbidden' => 'شما اجازه مدیریت سوئیت انتخابی را ندارید.',
		);
		if ( isset( $edit_notice_messages[ $edit_notice ] ) ) {
			echo '<p class="mtal-account-bookings-notice" role="status">' . esc_html( $edit_notice_messages[ $edit_notice ] ) . '</p>';
		}
		$discount_notice = isset( $_GET['mtal_booking_discount_notice'] ) ? sanitize_key( wp_unslash( $_GET['mtal_booking_discount_notice'] ) ) : '';
		$discount_notice_messages = array(
			'saved' => 'تخفیف دستی ذخیره شد و مبلغ رزرو به‌روزرسانی شد.',
			'invalid' => 'مبلغ تخفیف معتبر نیست؛ رزرو بدون تغییر باقی ماند.',
			'not_editable' => 'این رزرو پرداخت‌شده یا در وضعیت فعلی غیرقابل تغییر است.',
			'busy' => 'رزرو هم‌زمان در حال پردازش است؛ چند لحظه بعد دوباره تلاش کنید.',
			'price_error' => 'محاسبه قیمت رزرو انجام نشد؛ هیچ تغییری ثبت نشد.',
			'save_failed' => 'ذخیره امن تخفیف انجام نشد؛ اطلاعات قبلی حفظ شد.',
			'forbidden' => 'شما اجازه مدیریت تخفیف این رزرو را ندارید.',
		);
		if ( isset( $discount_notice_messages[ $discount_notice ] ) ) {
			echo '<p class="mtal-account-bookings-notice" role="status">' . esc_html( $discount_notice_messages[ $discount_notice ] ) . '</p>';
		}

		$refund_notice = isset( $_GET['mtal_refund_notice'] ) ? sanitize_key( wp_unslash( $_GET['mtal_refund_notice'] ) ) : '';
		$refund_notice_messages = array(
			'saved' => 'سابقه استرداد مالی ثبت شد؛ هیچ وجهی به‌صورت خودکار منتقل نشده است.',
			'updated' => 'سابقه مالی با موفقیت ویرایش شد.',
			'deleted' => 'سابقه مالی حذف منطقی شد و از محاسبه مانده کنار گذاشته شد.',
			'busy' => 'این سفارش هم‌زمان در حال پردازش است؛ دوباره تلاش کنید.',
			'not_eligible' => 'فقط رزرو لغوشده با پرداخت موفق امکان ثبت استرداد دارد.',
			'invalid_amount' => 'مبلغ واردشده معتبر نیست یا از مانده قابل استرداد بیشتر است.',
			'entry_missing' => 'سابقه موردنظر پیدا نشد یا قبلاً حذف شده است.',
		);
		if ( isset( $refund_notice_messages[ $refund_notice ] ) ) {
			echo '<p class="mtal-account-bookings-notice" role="status">' . esc_html( $refund_notice_messages[ $refund_notice ] ) . '</p>';
		}

		$detail_order_id = isset( $_GET['mtal_booking_order'] ) ? absint( $_GET['mtal_booking_order'] ) : 0;
		if ( $detail_order_id ) {
			$detail_order = wc_get_order( $detail_order_id );
			$detail_suite_id = $detail_order ? absint( $detail_order->get_meta( '_mtal_booking_suite_id' ) ) : 0;
			if ( ! $detail_order instanceof WC_Order || ! $detail_suite_id ) {
				wp_die( 'رزرو موردنظر پیدا نشد.', '', array( 'response' => 404 ) );
			}
			if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $detail_suite_id ) ) {
				wp_die( 'شما اجازه مدیریت این رزرو را ندارید.', '', array( 'response' => 403 ) );
			}
			self::render_booking_details( $detail_order );
			echo '</div>';
			return;
		}

		echo '<form method="get" class="mtal-account-bookings-filter">';
		foreach ( $_GET as $key => $value ) {
			if ( in_array( $key, array( 'mtal_booking_status', 'mtal_booking_page', 'mtal_booking_suite', 'mtal_booking_search', 'mtal_booking_type', 'mtal_booking_notice', 'mtal_booking_edit_notice', 'mtal_booking_discount_notice', 'mtal_refund_notice', 'mtal_lifecycle_setting' ), true ) || ! is_scalar( $value ) ) {
				continue;
			}
			echo '<input type="hidden" name="' . esc_attr( sanitize_key( $key ) ) . '" value="' . esc_attr( wp_unslash( $value ) ) . '">';
		}
		echo '<input type="hidden" name="mtal_booking_status" value="' . esc_attr( $status ) . '">';
		echo '<details class="mtal-account-bookings-filter__details">';
		echo '<summary class="mtal-account-bookings-filter__summary">فیلترها و جست‌وجو</summary>';
		echo '<div class="mtal-account-bookings-filter__content">';
		echo '<div class="mtal-account-bookings-filter__controls">';
		echo '<label class="mtal-account-bookings-filter__field"><span>نوع رزرو</span><select name="mtal_booking_type" data-mtal-booking-type>';
		foreach ( array( 'all' => 'همه اقامت‌ها', 'online' => 'رزرو اینترنتی', 'manual' => 'رزرو دستی', 'history' => 'سوابق تاریخی' ) as $type_value => $type_label ) {
			echo '<option value="' . esc_attr( $type_value ) . '"' . selected( $type_filter, $type_value, false ) . '>' . esc_html( $type_label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label class="mtal-account-bookings-filter__field"><span>فیلتر سوئیت</span><select name="mtal_booking_suite"' . ( $search_active ? ' disabled' : '' ) . '>';
		echo '<option value="0"' . selected( 0, $suite_filter_id, false ) . '>همه سوئیت‌های مجاز</option>';
		foreach ( $manageable_suite_ids as $available_suite_id ) {
			$suite_display = MTAL_Suite_Registry::get_display_data( $available_suite_id );
			$suite_label = is_array( $suite_display ) && ! empty( $suite_display['title'] ) ? $suite_display['title'] : get_the_title( $available_suite_id );
			echo '<option value="' . esc_attr( $available_suite_id ) . '"' . selected( $available_suite_id, $suite_filter_id, false ) . '>' . esc_html( $suite_label ? $suite_label : 'سوئیت #' . $available_suite_id ) . '</option>';
		}
		echo '</select></label>';
		$selected_booking_status = 0 === strpos( $status, 'lifecycle:' ) ? 'all' : $status;
		$selected_lifecycle_status = 0 === strpos( $status, 'lifecycle:' ) ? $status : 'all';
		echo '<label class="mtal-account-bookings-filter__field"><span>وضعیت رزرو اینترنتی</span><select name="mtal_booking_status_select"' . ( $search_active ? ' disabled' : '' ) . '>';
		foreach ( $options as $value => $label ) {
			if ( 0 === strpos( $value, 'lifecycle:' ) ) {
				continue;
			}
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $selected_booking_status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label class="mtal-account-bookings-filter__field"><span>چرخه اقامت</span><select name="mtal_booking_lifecycle_select"' . ( $search_active ? ' disabled' : '' ) . '>';
		echo '<option value="all"' . selected( 'all', $selected_lifecycle_status, false ) . '>همه وضعیت‌های چرخه</option>';
		foreach ( $options as $value => $label ) {
			if ( 0 !== strpos( $value, 'lifecycle:' ) ) {
				continue;
			}
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $selected_lifecycle_status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		if ( self::$admin_context ) {
			$reset_url = ( isset( $_GET['page'] ) && 'mtal-section-bookings' === sanitize_key( wp_unslash( $_GET['page'] ) ) )
				? add_query_arg( array( 'page' => 'mtal-section-bookings', 'mtal_section_tab' => 'online' ), admin_url( 'admin.php' ) )
				: add_query_arg( 'page', 'mtal-booking-management', admin_url( 'admin.php' ) );
		} else {
			$reset_url = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::ENDPOINT ) : home_url( '/' );
		}
		echo '<div class="mtal-account-bookings-filter__search-row">';
		echo '<label class="mtal-account-bookings-filter__field mtal-account-bookings-filter__field--search"><span>جست‌وجو در رزروها</span><input type="search" name="mtal_booking_search" value="' . esc_attr( $search ) . '" placeholder="نام، تلفن، شماره رزرو، ایمیل، تاریخ یا اطلاعات رزرو..." aria-describedby="mtal-booking-search-help"></label>';
		echo '<a class="button button-secondary mtal-booking-filter-reset" href="' . esc_url( $reset_url ) . '">بازگردانی فیلترها</a>';
		echo '</div>';
		echo '</div>';
		echo '</div></details>';
		echo '</form>'; // Keep booking action forms outside the GET filter form.

		if ( self::$admin_context ) {
			echo '<div class="mtal-admin-bookings-view-switch" role="group" aria-label="شیوه نمایش رزروها">';
			echo '<button type="button" class="button button-primary" data-mtal-bookings-view-toggle="table" aria-pressed="true">نمایش جدولی</button> ';
			echo '<button type="button" class="button" data-mtal-bookings-view-toggle="cards" aria-pressed="false">نمایش کارتی</button>';
			echo '</div>';
		}

		echo '<div class="mtal-account-bookings-results" aria-live="polite" aria-busy="false">';
		$per_page = self::$admin_context ? 20 : 12;
		$results = in_array( $type_filter, array( 'all', 'online' ), true )
			? self::get_orders( $status, $page, $suite_filter_id, $search, $per_page )
			: (object) array( 'orders' => array(), 'max_num_pages' => 1 );
		$orders = is_object( $results ) && isset( $results->orders ) ? $results->orders : array();
		$manual_results = in_array( $type_filter, array( 'all', 'manual' ), true ) && class_exists( 'MTAL_Manual_Booking_Repository' )
			? MTAL_Manual_Booking_Repository::get_manager_records( 'manual', $suite_filter_id, $search, 'all', $page, $per_page )
			: (object) array( 'records' => array(), 'max_num_pages' => 1 );
		$history_results = in_array( $type_filter, array( 'all', 'history' ), true ) && class_exists( 'MTAL_Manual_Booking_Repository' )
			? MTAL_Manual_Booking_Repository::get_manager_records( 'history', $suite_filter_id, $search, 'all', $page, $per_page )
			: (object) array( 'records' => array(), 'max_num_pages' => 1 );
		$manual_records = (array) ( $manual_results->records ?? array() );
		$history_records = (array) ( $history_results->records ?? array() );
		$has_external_records = ! empty( $manual_records ) || ! empty( $history_records );
		$total_pages = max( 1, absint( $results->max_num_pages ?? 1 ), absint( $manual_results->max_num_pages ?? 1 ), absint( $history_results->max_num_pages ?? 1 ) );

		if ( empty( $orders ) ) {
			if ( ! $has_external_records ) {
				if ( self::$admin_context ) {
					echo '<div class="mtal-admin-bookings-cards" hidden><p>رزروی با این فیلتر پیدا نشد.</p></div>';
				} else {
					echo '<p>رزروی با این فیلتر پیدا نشد.</p>';
				}
			}
		} else {
			echo '<div class="mtal-admin-bookings-cards"' . ( self::$admin_context ? ' hidden' : '' ) . '><div class="mtal-account-bookings-grid">';
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order || ! $order->get_meta( '_mtal_booking_suite_id' ) ) {
					continue;
				}
				$order_id = $order->get_id();
				$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
				if ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
					continue;
				}
				$suite_name = self::get_suite_name( $suite_id );
				$name = trim( $order->get_formatted_billing_full_name() );
				$name = $name ? $name : 'مهمان';
				$phone = $order->get_billing_phone();
				$tel_phone = preg_replace(
					'/(?!^\\+)[^0-9]/',
					'',
					strtr(
						(string) $phone,
						array(
							'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
							'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
							'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
							'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
						)
					)
				);
				$email = $order->get_billing_email();
				$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
				$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
				$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
				$order_status = $order->get_status();
				$status_label = wc_get_order_status_name( $order_status );
				$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
				$is_actionable = 'mtal-pending' === $order_status && $expires > time();
				$is_cancellable = self::is_order_cancellable( $order );

				echo '<article class="mtal-account-booking-row">';
				$suite_display = class_exists( 'MTAL_Suite_Registry' )
					? MTAL_Suite_Registry::get_display_data( $suite_id )
					: false;
				$suite_image_id = is_array( $suite_display ) && ! empty( $suite_display['imageId'] )
					? absint( $suite_display['imageId'] )
					: 0;
				$suite_image = $suite_image_id
					? wp_get_attachment_image(
						$suite_image_id,
						'large',
						false,
						array(
							'class'   => 'mtal-account-booking-row__suite-image',
							'alt'     => $suite_name,
							'loading' => 'lazy',
						)
					)
					: '';
				if ( '' === $suite_image && function_exists( 'wc_placeholder_img' ) ) {
					$suite_image = wc_placeholder_img( 'large' );
				}
				echo '<header class="mtal-account-booking-row__suite-head">';
				if ( $suite_image ) {
					echo '<span class="mtal-account-booking-row__suite-image-wrap">' . wp_kses_post( $suite_image ) . '</span>';
				}
				echo '<h4 class="mtal-account-booking-row__suite-title">' . esc_html( $suite_name ) . '</h4></header>';
				echo self::render_lifecycle_status_rail( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup is generated by the renderer.
				echo '<div class="mtal-account-booking-row__fields">';
				self::render_field( 'شناسه رزرو', esc_html( self::format_booking_reference( 'WEB', $order->get_order_number() ) ) );
				self::render_field( 'نام مشتری', esc_html( $name ) );
				self::render_field( 'شماره تلفن', $phone && $tel_phone ? '<a href="tel:' . esc_attr( $tel_phone ) . '">' . esc_html( $phone ) . '</a>' : '—' );
				self::render_field( 'تعداد نفرات', $guests ? esc_html( MTAL_Persian_Calendar::format_number_persian( $guests ) . ' نفر' ) : '—' );
				self::render_field( 'نام سوئیت', esc_html( $suite_name ) );
				self::render_field( 'تاریخ اقامت', esc_html( ( $check_in ? MTAL_Persian_Calendar::to_persian_digits( $check_in ) : '—' ) . ' تا ' . ( $check_out ? MTAL_Persian_Calendar::to_persian_digits( $check_out ) : '—' ) ) );
				self::render_field( 'مبلغ فعلی رزرو', self::format_booking_price_persian( self::get_current_booking_total( $order ), $order->get_currency() ) );
				self::render_field( 'وضعیت', self::render_status_badge( $order_status, $status_label ) );
				echo '</div><div class="mtal-account-booking-row__actions">';
				if ( $is_actionable ) {
					self::render_decision_form( $order_id, 'approve', 'تأیید', 'mtal-account-booking-row__approve' );
					self::render_decision_form( $order_id, 'reject', 'رد', 'mtal-account-booking-row__reject' );
				}
				if ( $is_cancellable ) {
					self::render_cancellation_form( $order_id, 'mtal-account-booking-row__cancel', 'لغو رزرو' );
				}
				echo '<a class="mtal-account-booking-row__details" href="' . esc_url( self::get_booking_detail_url( $order_id ) ) . '">مشاهده جزئیات</a></div></article>';


			}
			echo '</div></div>';
		}

		if ( self::$admin_context ) {
			self::render_admin_table( $orders, $manual_records, $history_records );
		} else {
			self::render_manager_external_records( $manual_records, $history_records );
		}
		if ( self::$admin_context && $has_external_records ) {
			echo '<div class="mtal-admin-bookings-cards" hidden>';
			self::render_manager_external_records( $manual_records, $history_records, true );
			echo '</div>';
		}

		if ( $total_pages > 1 ) {
			echo '<nav class="woocommerce-pagination mtal-account-bookings-pagination" aria-label="صفحه‌بندی رزروها">';
			for ( $i = 1; $i <= $total_pages; $i++ ) {
				$url = add_query_arg(
					array(
						'mtal_booking_status' => $status,
						'mtal_booking_suite'  => $suite_filter_id,
						'mtal_booking_search' => $search,
						'mtal_booking_type'   => $type_filter,
						'mtal_booking_page'   => $i,
					)
				);
				if ( $i === $page ) {
					echo '<span class="page-numbers current" aria-current="page">' . esc_html( $i ) . '</span> ';
				} else {
					echo '<a class="page-numbers" href="' . esc_url( $url ) . '">' . esc_html( $i ) . '</a> ';
				}
			}
			echo '</nav>';
		}

		echo '</div>';
		echo '</div>';
	}
}

MTAL_My_Account_Bookings::init();
