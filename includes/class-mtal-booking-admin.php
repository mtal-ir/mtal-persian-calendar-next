<?php
/**
 * Admin booking-management screen for MTAL Persian Calendar.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_booking_assets' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'restrict_order_meta_capabilities' ), 10, 4 );
		add_action( 'pre_get_posts', array( __CLASS__, 'scope_legacy_order_list' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'scope_hpos_order_list' ) );
	}

	/**
	 * Administrators and assigned accommodation managers may manage bookings.
	 */
	public static function current_user_can_manage_bookings( $suite_id = 0 ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return false;
		}
		$user = wp_get_current_user();
		$manager_role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		if ( ! $user->exists() || ! in_array( $manager_role, (array) $user->roles, true ) ) {
			return false;
		}
		if ( absint( $suite_id ) ) {
			return MTAL_Suite_Registry::current_user_can_manage_suite( absint( $suite_id ) );
		}
		return ! empty( MTAL_Suite_Registry::get_assigned_suite_ids( $user->ID ) );
	}

	/**
	 * Restrict native WooCommerce order access for accommodation managers.
	 * Managers may only read or edit MTAL orders belonging to their assigned suites.
	 */
	public static function restrict_order_meta_capabilities( $caps, $cap, $user_id, $args ) {
		$protected_caps = array( 'edit_post', 'read_post', 'delete_post', 'edit_shop_order', 'read_shop_order', 'delete_shop_order' );
		if ( ! in_array( $cap, $protected_caps, true ) || empty( $args[0] ) ) {
			return $caps;
		}
		$user = get_userdata( absint( $user_id ) );
		$manager_role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		if ( ! $user || ! in_array( $manager_role, (array) $user->roles, true ) ) {
			return $caps;
		}
		$order_id = absint( $args[0] );
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return 'shop_order' === get_post_type( $order_id ) ? array( 'do_not_allow' ) : $caps;
		}
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * Limit the legacy WooCommerce orders screen to the manager's assigned suites.
	 */
	public static function scope_legacy_order_list( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) ) {
			return;
		}
		$user = wp_get_current_user();
		$manager_role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		if ( ! in_array( $manager_role, (array) $user->roles, true ) ) {
			return;
		}
		$suite_ids = class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_assigned_suite_ids( $user->ID ) : array();
		$meta_query = $query->get( 'meta_query' );
		if ( ! is_array( $meta_query ) ) {
			$meta_query = array();
		}
		$meta_query[] = array(
			'key'     => '_mtal_booking_suite_id',
			'value'   => empty( $suite_ids ) ? array( 0 ) : array_map( 'absint', $suite_ids ),
			'compare' => 'IN',
			'type'    => 'NUMERIC',
		);
		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * Limit the HPOS WooCommerce orders screen to the manager's assigned suites.
	 */
	public static function scope_hpos_order_list( $query_args ) {
		$user = wp_get_current_user();
		$manager_role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		if ( ! in_array( $manager_role, (array) $user->roles, true ) ) {
			return $query_args;
		}
		if ( ! isset( $query_args['meta_query'] ) || ! is_array( $query_args['meta_query'] ) ) {
			$query_args['meta_query'] = array();
		}
		$suite_ids = class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_assigned_suite_ids( $user->ID ) : array();
		$query_args['meta_query'][] = array(
			'key'     => '_mtal_booking_suite_id',
			'value'   => empty( $suite_ids ) ? array( 0 ) : array_map( 'absint', $suite_ids ),
			'compare' => 'IN',
			'type'    => 'NUMERIC',
		);
		return $query_args;
	}

	public static function register_menu() {
		if ( ! self::current_user_can_manage_bookings() ) {
			return;
		}

		add_submenu_page(
			'mtal-booking',
			'مدیریت رزروها',
			'مدیریت رزروها',
			'read',
			'mtal-booking-management',
			array( __CLASS__, 'render_page' )
		);
	}

	/** Load shared booking-management assets only on the MTAL bookings admin screen. */
	public static function enqueue_booking_assets( $hook_suffix ) {
		if ( 'mtal-booking_page_mtal-booking-management' !== $hook_suffix || ! self::current_user_can_manage_bookings() ) {
			return;
		}

		$calendar_css = MTAL_PC_PATH . 'assets/css/mtal-calendar.css';
		wp_enqueue_style( 'mtal-booking-edit-calendar', MTAL_PC_URL . 'assets/css/mtal-calendar.css', array(), file_exists( $calendar_css ) ? (string) filemtime( $calendar_css ) : MTAL_PC_VERSION );

		$calendar_engine = MTAL_PC_PATH . 'assets/js/persian-calendar-standalone.js';
		wp_enqueue_script( 'mtal-booking-edit-calendar-engine', MTAL_PC_URL . 'assets/js/persian-calendar-standalone.js', array(), file_exists( $calendar_engine ) ? (string) filemtime( $calendar_engine ) : MTAL_PC_VERSION, true );

		$bookings_css = MTAL_PC_PATH . 'assets/css/mtal-admin-bookings.css';
		wp_enqueue_style( 'mtal-admin-bookings', MTAL_PC_URL . 'assets/css/mtal-admin-bookings.css', array( 'mtal-booking-edit-calendar' ), file_exists( $bookings_css ) ? (string) filemtime( $bookings_css ) : MTAL_PC_VERSION );

		$bookings_js = MTAL_PC_PATH . 'assets/js/mtal-my-account-bookings.js';
		wp_enqueue_script( 'mtal-my-account-bookings', MTAL_PC_URL . 'assets/js/mtal-my-account-bookings.js', array( 'mtal-booking-edit-calendar-engine' ), file_exists( $bookings_js ) ? (string) filemtime( $bookings_js ) : MTAL_PC_VERSION, true );

		$edit_js = MTAL_PC_PATH . 'assets/js/booking-edit.js';
		wp_enqueue_script( 'mtal-booking-edit', MTAL_PC_URL . 'assets/js/booking-edit.js', array( 'mtal-booking-edit-calendar-engine' ), file_exists( $edit_js ) ? (string) filemtime( $edit_js ) : MTAL_PC_VERSION, true );
		wp_localize_script( 'mtal-booking-edit', 'mtalBookingEditConfig', array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) ) );
	}

	public static function render_page() {
		if ( ! self::current_user_can_manage_bookings() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ) );
		}

		echo '<div class="wrap">';
		echo '<h1>مدیریت رزروها</h1>';
		echo '<p>درخواست‌های رزرو ثبت‌شده از طریق تقویم MTAL در این صفحه نمایش داده می‌شوند.</p>';

		if ( ! function_exists( 'wc_get_orders' ) ) {
			echo '<div class="notice notice-warning"><p>برای مشاهده و مدیریت رزروها، ووکامرس باید فعال باشد.</p></div>';
			echo '</div>';
			return;
		}

		if ( class_exists( 'MTAL_My_Account_Bookings' ) && method_exists( 'MTAL_My_Account_Bookings', 'render_admin_page' ) ) {
			MTAL_My_Account_Bookings::render_admin_page();
			echo '</div>';
			return;
		}

		$status_options = array(
			'all'               => 'همه وضعیت‌ها',
			'mtal-pending' => 'در انتظار تأیید مدیر',
			'pending'           => 'در انتظار پرداخت',
			'processing'        => 'در حال انجام',
			'completed'         => 'تکمیل‌شده',
			'on-hold'           => 'در انتظار بررسی',
			'cancelled'         => 'لغوشده',
			'failed'            => 'ناموفق',
			'refunded'          => 'مستردشده',
		);
		$selected_status = isset( $_GET['booking_status'] )
			? sanitize_key( wp_unslash( $_GET['booking_status'] ) )
			: 'all';
		if ( ! isset( $status_options[ $selected_status ] ) ) {
			$selected_status = 'all';
		}

		$all_statuses = array_keys( $status_options );
		unset( $all_statuses[ array_search( 'all', $all_statuses, true ) ] );
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$args = array(
			'type'       => 'shop_order',
			'limit'      => 20,
			'page'       => $paged,
			'paginate'   => true,
			'orderby'    => 'date',
			'order'      => 'DESC',
			'status'     => 'all' === $selected_status ? array_values( $all_statuses ) : array( $selected_status ),
			'meta_query' => array(
				array(
					'key'     => '_mtal_booking_suite_id',
					'compare' => 'EXISTS',
				),
			),
		);

		if ( ! current_user_can( 'manage_options' ) ) {
			$assigned_suite_ids = class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_assigned_suite_ids() : array();
			$args['meta_query'][] = array(
				'key'     => '_mtal_booking_suite_id',
				'value'   => array_map( 'absint', $assigned_suite_ids ),
				'compare' => 'IN',
				'type'    => 'NUMERIC',
			);
		}

		$results = wc_get_orders( $args );
		$orders  = is_object( $results ) && isset( $results->orders ) ? $results->orders : array();
		$total_pages = is_object( $results ) && isset( $results->max_num_pages ) ? (int) $results->max_num_pages : 1;

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin:16px 0;">';
		echo '<input type="hidden" name="page" value="mtal-booking-management">';
		echo '<label for="mtal-booking-status">فیلتر وضعیت: </label> ';
		echo '<select id="mtal-booking-status" name="booking_status">';
		foreach ( $status_options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $selected_status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';
		submit_button( 'اعمال فیلتر', 'secondary', '', false );
		echo '</form>';

		echo '<table class="widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th>شماره سفارش</th><th>مشتری و تماس</th><th>سوئیت</th><th>تاریخ اقامت</th><th>نفرات</th><th>مبلغ</th><th>وضعیت / مهلت</th><th>عملیات</th>';
		echo '</tr></thead><tbody>';

		if ( empty( $orders ) ) {
			echo '<tr><td colspan="8">درخواستی برای نمایش پیدا نشد.</td></tr>';
		} else {
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order || ! $order->get_meta( '_mtal_booking_suite_id' ) ) {
					continue;
				}
				$order_id = $order->get_id();
				$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
				if ( ! self::current_user_can_manage_bookings( $suite_id ) ) {
					continue;
				}
				$suite_name = get_the_title( $suite_id );
				$suite_name = $suite_name ? $suite_name : 'سوئیت #' . $suite_id;
				$customer = trim( $order->get_formatted_billing_full_name() );
				$customer = $customer ? $customer : 'مهمان';
				$phone = $order->get_billing_phone();
				$check_in = $order->get_meta( '_mtal_booking_check_in' );
				$check_out = $order->get_meta( '_mtal_booking_check_out' );
				$guests = absint( $order->get_meta( '_mtal_booking_guests' ) );
				$status = $order->get_status();
				$expires = absint( $order->get_meta( '_mtal_booking_expires_at' ) );
				$created = $order->get_date_created();
				$edit_url = method_exists( $order, 'get_edit_order_url' )
					? $order->get_edit_order_url()
					: admin_url( 'post.php?post=' . $order_id . '&action=edit' );

				echo '<tr>';
				echo '<td><a href="' . esc_url( $edit_url ) . '">#' . esc_html( $order->get_order_number() ) . '</a>';
				if ( $created ) {
					echo '<br><small>' . esc_html( wc_format_datetime( $created ) ) . '</small>';
				}
				echo '</td>';
				echo '<td>' . esc_html( $customer ) . '<br><small>' . esc_html( $phone ? $phone : '—' ) . '</small></td>';
				echo '<td>' . esc_html( $suite_name ) . '</td>';
				echo '<td>' . esc_html( $check_in . ' تا ' . $check_out ) . '</td>';
				echo '<td>' . esc_html( $guests ) . '</td>';
				$financial_html = MTAL_Persian_Calendar::format_price_persian( $order->get_total(), array( 'currency' => $order->get_currency() ) );
				if ( class_exists( 'MTAL_Booking_Refunds' ) ) {
					$financial = MTAL_Booking_Refunds::get_summary( $order );
					$financial_html .= '<br><small>مانده پس از بازپرداخت واقعی: ' . MTAL_Persian_Calendar::format_price_persian( $financial['paid'], array( 'currency' => $order->get_currency() ) ) . '</small>';
					$financial_html .= '<br><small>استرداد داخلی: ' . MTAL_Persian_Calendar::format_price_persian( $financial['internal'], array( 'currency' => $order->get_currency() ) ) . '</small>';
					$financial_html .= '<br><small>مانده قابل ثبت: ' . MTAL_Persian_Calendar::format_price_persian( $financial['remaining'], array( 'currency' => $order->get_currency() ) ) . '</small>';
				}
				echo '<td>' . wp_kses_post( $financial_html ) . '</td>';
				echo '<td>' . esc_html( wc_get_order_status_name( $status ) );
				if ( $expires && in_array( $status, array( 'mtal-pending', 'pending' ), true ) ) {
					echo '<br><small>';
					echo $expires > time()
						? esc_html( 'مهلت باقی‌مانده: ' . human_time_diff( time(), $expires ) )
						: esc_html( 'مهلت پایان یافته' );
					echo '</small>';
				}
				echo '</td>';
				echo '<td><a class="button button-small" href="' . esc_url( $edit_url ) . '">جزئیات</a>';
				if ( 'pending' === $status
					&& class_exists( 'MTAL_Manual_Booking_Order' )
					&& MTAL_Manual_Booking_Order::SOURCE_MANUAL === $order->get_meta( MTAL_Manual_Booking_Order::SOURCE_META_KEY )
					&& 'approved' === $order->get_meta( '_mtal_booking_approval_state' ) ) {
					MTAL_Booking_Workflow::render_manual_payment_form( $order );
				} elseif ( 'mtal-pending' === $status ) {
					$decision_url = add_query_arg(
						array(
							'action'   => 'mtal_booking_decision',
							'order_id' => $order_id,
						),
						admin_url( 'admin-post.php' )
					);
					$nonce = 'mtal_booking_decision_' . $order_id;
					$approve_url = wp_nonce_url( add_query_arg( 'decision', 'approve', $decision_url ), $nonce );
					$reject_url  = wp_nonce_url( add_query_arg( 'decision', 'reject', $decision_url ), $nonce );
					echo '<br><a class="button button-primary button-small" style="margin-top:5px;" href="' . esc_url( $approve_url ) . '">تأیید</a> ';
					echo '<a class="button button-small" style="margin-top:5px;" href="' . esc_url( $reject_url ) . '" onclick="return confirm(\'درخواست رد و تاریخ‌ها آزاد شوند؟\')">رد</a>';
				}
				echo '</td></tr>';
			}
		}

		echo '</tbody></table>';

		if ( $total_pages > 1 ) {
			$base_url = add_query_arg(
				array(
					'page'           => 'mtal-booking-management',
					'booking_status' => $selected_status,
					'paged'          => '%#%',
				),
				admin_url( 'admin.php' )
			);
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post( paginate_links( array(
				'base'      => $base_url,
				'format'    => '',
				'current'   => $paged,
				'total'     => $total_pages,
				'prev_text' => '« قبلی',
				'next_text' => 'بعدی »',
			) ) );
			echo '</div></div>';
		}

		echo '</div>';
	}
}

MTAL_Booking_Admin::init();
