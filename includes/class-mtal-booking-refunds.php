<?php
/**
 * Internal financial refund records for MTAL bookings.
 *
 * These records are accounting notes only. They never create WooCommerce
 * refunds or trigger a payment-gateway transfer.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Refunds {

	const META_KEY = '_mtal_internal_refund_entries';

	public static function init() {
		add_action( 'admin_post_mtal_booking_internal_refund_add', array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_mtal_booking_internal_refund_edit', array( __CLASS__, 'handle_edit' ) );
		add_action( 'admin_post_mtal_booking_internal_refund_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_menu' ), 30 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_admin_order_panel' ), 20 );
	}

	/**
	 * Register a dedicated financial ledger page for site administrators.
	 */
	public static function register_admin_menu() {
		add_submenu_page(
			'mtal-booking-management',
			'سوابق استرداد مالی',
			'سوابق استرداد مالی',
			'manage_options',
			'mtal-booking-refunds',
			array( __CLASS__, 'render_admin_refunds_page' )
		);
	}

	/**
	 * Show all booking orders that contain internal refund records.
	 * Editing and logical deletion are available only to site administrators.
	 */
	public static function render_admin_refunds_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap"><h1>سوابق استرداد مالی</h1>';
		echo '<p>این صفحه سوابق مالی داخلی رزروها را نمایش می‌دهد. ثبت این سوابق به معنی انتقال وجه یا بازپرداخت واقعی از طریق ووکامرس و درگاه نیست.</p>';

		if ( ! function_exists( 'wc_get_orders' ) ) {
			echo '<div class="notice notice-warning"><p>برای مشاهده سوابق استرداد، ووکامرس باید فعال باشد.</p></div></div>';
			return;
		}

		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$results = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 20,
				'page'       => $paged,
				'paginate'   => true,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'status'     => 'all',
				'meta_query' => array(
					array(
						'key'     => self::META_KEY,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_mtal_booking_suite_id',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		$orders = is_object( $results ) && isset( $results->orders ) ? $results->orders : array();
		$total_pages = is_object( $results ) && isset( $results->max_num_pages ) ? (int) $results->max_num_pages : 1;

		if ( empty( $orders ) ) {
			echo '<div class="notice notice-info"><p>هنوز سابقه استرداد مالی برای رزروها ثبت نشده است.</p></div>';
		} else {
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order || ! self::get_order_suite_id( $order ) ) {
					continue;
				}
				$entries = self::get_entries( $order );
				if ( empty( $entries ) ) {
					continue;
				}
				$suite_id = self::get_order_suite_id( $order );
				$suite_name = get_the_title( $suite_id );
				$suite_name = $suite_name ? $suite_name : 'سوئیت #' . $suite_id;
				echo '<div class="card" style="max-width:100%;margin:16px 0;padding:16px;">';
				echo '<h2 style="margin-top:0;">رزرو #' . esc_html( $order->get_order_number() ) . ' — ' . esc_html( $suite_name ) . '</h2>';
				echo '<p>مشتری: ' . esc_html( $order->get_formatted_billing_full_name() ? $order->get_formatted_billing_full_name() : 'مهمان' ) . ' | وضعیت سفارش: ' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</p>';
				self::render_order_section( $order, true );
				echo '</div>';
			}
		}

		if ( $total_pages > 1 ) {
			$base_url = add_query_arg(
				array(
					'page'  => 'mtal-booking-refunds',
					'paged' => '%#%',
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

	private static function get_order_suite_id( $order ) {
		return $order instanceof WC_Order ? absint( $order->get_meta( '_mtal_booking_suite_id' ) ) : 0;
	}

	private static function can_access_order( $order ) {
		$suite_id = self::get_order_suite_id( $order );
		return $suite_id && class_exists( 'MTAL_Booking_Admin' )
			&& MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id );
	}

	private static function is_paid_order( $order ) {
		$paid_at = $order instanceof WC_Order ? $order->get_date_paid() : false;
		return $paid_at && self::get_order_suite_id( $order );
	}

	/**
	 * The net amount retained from a successfully paid order, after actual
	 * WooCommerce refunds. Internal records are deducted separately.
	 */
	public static function get_paid_amount( $order ) {
		if ( ! self::is_paid_order( $order ) ) {
			return 0.0;
		}
		return max( 0, (float) $order->get_total() - (float) $order->get_total_refunded() );
	}

	public static function get_entries( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return array();
		}
		$entries = $order->get_meta( self::META_KEY, true );
		return is_array( $entries ) ? array_values( $entries ) : array();
	}

	private static function is_active_entry( $entry ) {
		return is_array( $entry ) && empty( $entry['deleted_at'] );
	}

	public static function get_internal_total( $order, $exclude_entry_id = '' ) {
		$total = 0.0;
		foreach ( self::get_entries( $order ) as $entry ) {
			if ( ! self::is_active_entry( $entry ) ) {
				continue;
			}
			if ( $exclude_entry_id && isset( $entry['id'] ) && hash_equals( (string) $exclude_entry_id, (string) $entry['id'] ) ) {
				continue;
			}
			$total += isset( $entry['amount'] ) ? (float) $entry['amount'] : 0;
		}
		return $total;
	}

	public static function get_summary( $order ) {
		$paid = self::get_paid_amount( $order );
		$internal = self::get_internal_total( $order );
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		return array(
			'paid'      => (float) wc_format_decimal( $paid, $decimals ),
			'woo'       => (float) wc_format_decimal( (float) $order->get_total_refunded(), $decimals ),
			'internal'  => (float) wc_format_decimal( $internal, $decimals ),
			'remaining' => (float) wc_format_decimal( max( 0, $paid - $internal ), $decimals ),
			'currency'  => $order->get_currency(),
		);
	}

	private static function acquire_lock( $order_id ) {
		global $wpdb;
		$name = 'mtal_refund_' . substr( md5( $wpdb->prefix . '|' . absint( $order_id ) ), 0, 32 );
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
		return '1' === (string) $result ? $name : false;
	}

	private static function release_lock( $name ) {
		global $wpdb;
		if ( is_string( $name ) && 0 === strpos( $name, 'mtal_refund_' ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	private static function get_redirect_url( $order ) {
		$url = wp_get_referer();
		if ( ! $url && $order instanceof WC_Order ) {
			$url = is_admin() ? $order->get_edit_order_url() : wc_get_account_endpoint_url( 'mtal-bookings' );
		}
		return $url ? $url : home_url( '/' );
	}

	private static function redirect_with_notice( $order, $notice ) {
		$url = add_query_arg( 'mtal_refund_notice', sanitize_key( $notice ), self::get_redirect_url( $order ) );
		wp_safe_redirect( $url );
		exit;
	}

	private static function get_submitted_amount() {
		$raw = isset( $_POST['refund_amount'] ) ? wc_clean( wp_unslash( $_POST['refund_amount'] ) ) : '';
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		$amount = wc_format_decimal( $raw, $decimals );
		return is_numeric( $amount ) ? (float) $amount : 0.0;
	}

	private static function get_submitted_description() {
		$raw = isset( $_POST['refund_description'] ) ? wp_unslash( $_POST['refund_description'] ) : '';
		return sanitize_textarea_field( $raw );
	}

	private static function load_authorized_order( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || ! self::can_access_order( $order ) ) {
			return new WP_Error( 'mtal_refund_forbidden', 'سفارش معتبر نیست یا شما به این سوئیت دسترسی ندارید.' );
		}
		return $order;
	}

	public static function handle_add() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		check_admin_referer( 'mtal_booking_internal_refund_add_' . $order_id );
		$order = self::load_authorized_order( $order_id );
		if ( is_wp_error( $order ) ) {
			wp_die( esc_html( $order->get_error_message() ), '', array( 'response' => 403 ) );
		}

		$lock = self::acquire_lock( $order_id );
		if ( ! $lock ) {
			self::redirect_with_notice( $order, 'busy' );
		}
		try {
			$order = wc_get_order( $order_id );
			if ( ! self::can_access_order( $order ) || 'cancelled' !== $order->get_status() || ! self::is_paid_order( $order ) ) {
				self::release_lock( $lock );
				self::redirect_with_notice( $order, 'not_eligible' );
			}
			$summary = self::get_summary( $order );
			$amount = self::get_submitted_amount();
			if ( $amount <= 0 || $amount > $summary['remaining'] ) {
				self::release_lock( $lock );
				self::redirect_with_notice( $order, 'invalid_amount' );
			}
			$entries = self::get_entries( $order );
			$entries[] = array(
				'id'          => wp_generate_uuid4(),
				'amount'      => wc_format_decimal( $amount, wc_get_price_decimals() ),
				'currency'    => $order->get_currency(),
				'description' => self::get_submitted_description(),
				'created_at'  => time(),
				'created_by'  => get_current_user_id(),
				'history'     => array(),
				'deleted_at'  => 0,
				'deleted_by'  => 0,
			);
			$order->update_meta_data( self::META_KEY, $entries );
			$order->add_order_note( 'ثبت مالی داخلی استرداد به مبلغ ' . wc_format_decimal( $amount, wc_get_price_decimals() ) . ' ' . $order->get_currency() . ' توسط کاربر #' . get_current_user_id() . '؛ هیچ بازپرداختی در ووکامرس یا درگاه انجام نشد.' );
			$order->save();
		} finally {
			self::release_lock( $lock );
		}
		self::redirect_with_notice( $order, 'saved' );
	}

	public static function handle_edit() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز است.', '', array( 'response' => 403 ) );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$entry_id = isset( $_POST['entry_id'] ) ? sanitize_text_field( wp_unslash( $_POST['entry_id'] ) ) : '';
		check_admin_referer( 'mtal_booking_internal_refund_edit_' . $order_id . '_' . $entry_id );
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::get_order_suite_id( $order ) ) {
			wp_die( 'سفارش رزرو معتبر نیست.', '', array( 'response' => 404 ) );
		}
		$lock = self::acquire_lock( $order_id );
		if ( ! $lock ) {
			self::redirect_with_notice( $order, 'busy' );
		}
		try {
			$order = wc_get_order( $order_id );
			$entries = self::get_entries( $order );
			$amount = self::get_submitted_amount();
			$description = self::get_submitted_description();
			$found = false;
			foreach ( $entries as &$entry ) {
				if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! hash_equals( $entry_id, (string) $entry['id'] ) || ! self::is_active_entry( $entry ) ) {
					continue;
				}
				$maximum = self::get_paid_amount( $order ) - self::get_internal_total( $order, $entry_id );
				if ( $amount <= 0 || $amount > $maximum ) {
					unset( $entry );
					self::release_lock( $lock );
					self::redirect_with_notice( $order, 'invalid_amount' );
				}
				if ( ! isset( $entry['history'] ) || ! is_array( $entry['history'] ) ) {
					$entry['history'] = array();
				}
				$entry['history'][] = array(
					'amount'      => isset( $entry['amount'] ) ? $entry['amount'] : '',
					'description' => isset( $entry['description'] ) ? $entry['description'] : '',
					'changed_at'  => time(),
					'changed_by'  => get_current_user_id(),
				);
				$entry['amount'] = wc_format_decimal( $amount, wc_get_price_decimals() );
				$entry['description'] = $description;
				$entry['updated_at'] = time();
				$entry['updated_by'] = get_current_user_id();
				$found = true;
				break;
			}
			unset( $entry );
			if ( ! $found ) {
				self::release_lock( $lock );
				self::redirect_with_notice( $order, 'entry_missing' );
			}
			$order->update_meta_data( self::META_KEY, $entries );
			$order->add_order_note( 'سابقه مالی داخلی استرداد توسط مدیر کل #' . get_current_user_id() . ' ویرایش شد.' );
			$order->save();
		} finally {
			self::release_lock( $lock );
		}
		self::redirect_with_notice( $order, 'updated' );
	}

	public static function handle_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز است.', '', array( 'response' => 403 ) );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$entry_id = isset( $_POST['entry_id'] ) ? sanitize_text_field( wp_unslash( $_POST['entry_id'] ) ) : '';
		check_admin_referer( 'mtal_booking_internal_refund_delete_' . $order_id . '_' . $entry_id );
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::get_order_suite_id( $order ) ) {
			wp_die( 'سفارش رزرو معتبر نیست.', '', array( 'response' => 404 ) );
		}
		$lock = self::acquire_lock( $order_id );
		if ( ! $lock ) {
			self::redirect_with_notice( $order, 'busy' );
		}
		try {
			$order = wc_get_order( $order_id );
			$entries = self::get_entries( $order );
			$found = false;
			foreach ( $entries as &$entry ) {
				if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! hash_equals( $entry_id, (string) $entry['id'] ) || ! self::is_active_entry( $entry ) ) {
					continue;
				}
				$entry['deleted_at'] = time();
				$entry['deleted_by'] = get_current_user_id();
				$found = true;
				break;
			}
			unset( $entry );
			if ( ! $found ) {
				self::release_lock( $lock );
				self::redirect_with_notice( $order, 'entry_missing' );
			}
			$order->update_meta_data( self::META_KEY, $entries );
			$order->add_order_note( 'سابقه مالی داخلی استرداد توسط مدیر کل #' . get_current_user_id() . ' حذف منطقی شد.' );
			$order->save();
		} finally {
			self::release_lock( $lock );
		}
		self::redirect_with_notice( $order, 'deleted' );
	}

	public static function render_order_section( $order, $admin_context = false ) {
		if ( ! self::can_access_order( $order ) ) {
			return;
		}
		$summary = self::get_summary( $order );
		$entries = self::get_entries( $order );
		$can_edit = $admin_context && current_user_can( 'manage_options' );
		$eligible = 'cancelled' === $order->get_status() && self::is_paid_order( $order );
		$currency_args = array( 'currency' => $order->get_currency() );
		$notice = isset( $_GET['mtal_refund_notice'] ) ? sanitize_key( wp_unslash( $_GET['mtal_refund_notice'] ) ) : '';
		$notices = array(
			'saved' => 'سابقه استرداد مالی ثبت شد؛ هیچ وجهی به‌صورت خودکار منتقل نشده است.',
			'updated' => 'سابقه مالی با موفقیت ویرایش شد.',
			'deleted' => 'سابقه مالی حذف منطقی شد و از محاسبه مانده کنار گذاشته شد.',
			'busy' => 'این سفارش هم‌زمان در حال پردازش است؛ دوباره تلاش کنید.',
			'not_eligible' => 'فقط رزرو لغوشده با پرداخت موفق امکان ثبت استرداد دارد.',
			'invalid_amount' => 'مبلغ واردشده معتبر نیست یا از مانده قابل استرداد بیشتر است.',
			'entry_missing' => 'سابقه موردنظر پیدا نشد یا قبلاً حذف شده است.',
		);

		echo '<section class="mtal-booking-refunds"><h4>گزارش مالی و استرداد</h4>';
		if ( isset( $notices[ $notice ] ) ) {
			echo '<p class="mtal-booking-refunds__notice" role="status">' . esc_html( $notices[ $notice ] ) . '</p>';
		}
		echo '<div class="mtal-booking-refunds__summary">';
		echo '<p>مبلغ پرداخت‌شده پس از بازپرداخت واقعی ووکامرس: <strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $summary['paid'], $currency_args ) ) . '</strong></p>';
		echo '<p>بازپرداخت واقعی ووکامرس: <strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $summary['woo'], $currency_args ) ) . '</strong></p>';
		echo '<p>استرداد داخلی ثبت‌شده: <strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $summary['internal'], $currency_args ) ) . '</strong></p>';
		echo '<p>مانده قابل ثبت: <strong>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( $summary['remaining'], $currency_args ) ) . '</strong></p>';
		echo '</div>';

		if ( $eligible && $summary['remaining'] > 0 ) {
			echo '<form method="post" class="mtal-booking-refunds__form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="mtal_booking_internal_refund_add">';
			echo '<input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'mtal_booking_internal_refund_add_' . $order->get_id() ) ) . '">';
			echo '<label>مبلغ ثبت استرداد (' . esc_html( $order->get_currency() ) . ')<input type="number" name="refund_amount" min="' . esc_attr( 0 === wc_get_price_decimals() ? '1' : '0.01' ) . '" step="' . esc_attr( function_exists( 'wc_get_price_decimals' ) && 0 === wc_get_price_decimals() ? '1' : '0.01' ) . '" max="' . esc_attr( $summary['remaining'] ) . '" value="' . esc_attr( wc_format_decimal( $summary['remaining'], wc_get_price_decimals() ) ) . '" required></label>';
			echo '<label>توضیحات (اختیاری)<textarea name="refund_description" rows="2" maxlength="1000"></textarea></label>';
			echo '<button type="submit" class="button button-primary">ثبت سابقه استرداد</button>';
			echo '<p class="description">این عملیات فقط سابقه مالی داخلی ثبت می‌کند و بازپرداختی در ووکامرس یا درگاه انجام نمی‌دهد.</p>';
			echo '</form>';
		} elseif ( ! $eligible && empty( $entries ) ) {
			echo '<p class="description">ثبت استرداد فقط پس از لغو رزرو و احراز پرداخت موفق فعال می‌شود.</p>';
		}

		if ( ! empty( $entries ) ) {
			echo '<div class="mtal-booking-refunds__table-wrap"><table class="widefat striped mtal-booking-refunds__table"><thead><tr><th>مبلغ</th><th>تاریخ</th><th>ثبت‌کننده</th><th>توضیحات</th>';
			if ( $can_edit ) {
				echo '<th>مدیریت</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
					continue;
				}
				$deleted = ! empty( $entry['deleted_at'] );
				if ( $deleted && ! $can_edit ) {
					continue;
				}
				$user = ! empty( $entry['created_by'] ) ? get_userdata( absint( $entry['created_by'] ) ) : false;
				$created = ! empty( $entry['created_at'] ) ? (int) $entry['created_at'] : 0;
				echo '<tr' . ( $deleted ? ' class="is-deleted"' : '' ) . '>';
				echo '<td>' . wp_kses_post( MTAL_Persian_Calendar::format_price_persian( isset( $entry['amount'] ) ? (float) $entry['amount'] : 0, $currency_args ) ) . ( $deleted ? ' <span class="description">(حذف‌شده)</span>' : '' ) . '</td>';
				echo '<td>' . ( $created ? esc_html( wp_date( 'Y-m-d H:i', $created, wp_timezone() ) ) : '—' ) . '</td>';
				echo '<td>' . esc_html( $user ? $user->display_name : 'کاربر حذف‌شده' ) . '</td>';
				echo '<td>' . esc_html( isset( $entry['description'] ) ? $entry['description'] : '' ) . '</td>';
				if ( $can_edit ) {
					echo '<td>';
					if ( ! $deleted ) {
						echo '<details><summary>ویرایش</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
						echo '<input type="hidden" name="action" value="mtal_booking_internal_refund_edit"><input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '"><input type="hidden" name="entry_id" value="' . esc_attr( $entry['id'] ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'mtal_booking_internal_refund_edit_' . $order->get_id() . '_' . $entry['id'] ) ) . '">';
						echo '<input type="number" name="refund_amount" min="' . esc_attr( 0 === wc_get_price_decimals() ? '1' : '0.01' ) . '" step="' . esc_attr( 0 === wc_get_price_decimals() ? '1' : '0.01' ) . '" value="' . esc_attr( $entry['amount'] ) . '" required>';
						echo '<textarea name="refund_description" rows="2" maxlength="1000">' . esc_textarea( isset( $entry['description'] ) ? $entry['description'] : '' ) . '</textarea><button class="button button-primary" type="submit">ذخیره</button></form>';
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'این سابقه از محاسبه مانده حذف می‌شود. ادامه می‌دهید؟\')">';
						echo '<input type="hidden" name="action" value="mtal_booking_internal_refund_delete"><input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '"><input type="hidden" name="entry_id" value="' . esc_attr( $entry['id'] ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'mtal_booking_internal_refund_delete_' . $order->get_id() . '_' . $entry['id'] ) ) . '"><button class="button" type="submit">حذف</button></form></details>';
					}
					echo '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section>';
	}

	public static function render_admin_order_panel( $order ) {
		if ( ! $order instanceof WC_Order || ! self::get_order_suite_id( $order ) ) {
			return;
		}
		self::render_order_section( $order, true );
	}
}

MTAL_Booking_Refunds::init();
