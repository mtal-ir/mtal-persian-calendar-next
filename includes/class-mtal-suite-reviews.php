<?php
/**
 * Verified guest reviews for independent MTAL suites.
 *
 * Reviews are stored as WordPress comments attached to the internal suite
 * record. Individual criterion ratings remain private; only the final per-review
 * average is exposed in the public review output.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Suite_Reviews {

	const COMMENT_TYPE = 'mtal_suite_review';
	const META_ORDER_ID = '_mtal_review_order_id';
	const META_SUITE_ID = '_mtal_review_suite_id';
	const META_RATINGS = '_mtal_review_ratings';
	const META_AVERAGE = '_mtal_review_average';
	const ORDER_REVIEW_META = '_mtal_suite_review_comment_id';

	/**
	 * Stable rating keys and their public labels.
	 */
	public static function rating_criteria() {
		return array(
			'cleanliness' => 'نظافت و بهداشت',
			'orderliness' => 'نظم و آراستگی',
			'comfort'     => 'امکانات و راحتی',
			'access'      => 'دسترسی و موقعیت مکانی',
			'nature'      => 'طبیعت و محیط اطراف',
			'host'        => 'برخورد و پاسخ‌گویی میزبان',
			'value'       => 'ارزش در برابر قیمت',
		);
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_account_endpoint' ), 5 );
		add_action( 'init', array( __CLASS__, 'maybe_flush_account_endpoint' ), 99 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_account_menu_item' ), 41 );
		add_action( 'woocommerce_account_mtal-customer-reviews_endpoint', array( __CLASS__, 'render_my_reviews_endpoint' ) );
		add_action( 'admin_post_mtal_submit_suite_review', array( __CLASS__, 'handle_submission' ) );
		add_action( 'admin_post_mtal_update_suite_review', array( __CLASS__, 'handle_review_update' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_admin_eligibility_diagnostics' ) );
		add_action( 'wp_ajax_mtal_load_public_suite_reviews', array( __CLASS__, 'ajax_load_public_suite_reviews' ) );
		add_action( 'wp_ajax_nopriv_mtal_load_public_suite_reviews', array( __CLASS__, 'ajax_load_public_suite_reviews' ) );
	}

	/**
	 * Rebuild account endpoint rewrite rules when the plugin is activated.
	 * Both review endpoints are registered before the single flush.
	 */
	public static function activate() {
		self::register_account_endpoint();
		if ( class_exists( 'MTAL_Suite_Review_Management' ) ) {
			MTAL_Suite_Review_Management::register_endpoint();
		}
		flush_rewrite_rules( false );
		update_option( 'mtal_customer_reviews_rewrite_version', '1', false );
		update_option( 'mtal_suite_review_management_rewrite_version', '1', false );
	}

	/**
	 * Format a review's stored comment timestamp in the site's Jalali calendar.
	 * The original WordPress comment date remains unchanged in the database.
	 *
	 * @param WP_Comment $comment Review comment.
	 * @return string
	 */
	public static function format_review_date( $comment ) {
		if ( ! $comment instanceof WP_Comment ) {
			return '';
		}
		if ( ! class_exists( 'MTAL_Persian_Calendar' ) ) {
			return get_comment_date( get_option( 'date_format' ), $comment );
		}
		if ( empty( $comment->comment_date ) ) {
			return '';
		}
		$datetime = new DateTimeImmutable( $comment->comment_date, wp_timezone() );
		return MTAL_Persian_Calendar::format_jalali_datetime( $datetime );
	}

	public static function register_account_endpoint() {
		add_rewrite_endpoint( 'mtal-customer-reviews', EP_ROOT | EP_PAGES );
	}

	public static function maybe_flush_account_endpoint() {
		if ( '1' === get_option( 'mtal_customer_reviews_rewrite_version' ) ) {
			return;
		}
		self::register_account_endpoint();
		flush_rewrite_rules( false );
		update_option( 'mtal_customer_reviews_rewrite_version', '1', false );
	}

	public static function add_account_menu_item( $items ) {
		if ( ! is_user_logged_in() ) {
			return $items;
		}
		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );
		$items['mtal-customer-reviews'] = 'نظرات من';
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	public static function render_my_reviews_endpoint() {
		if ( ! is_user_logged_in() ) {
			echo '<div class="woocommerce-info">برای مشاهده نظرات ابتدا وارد حساب کاربری شوید.</div>';
			return;
		}
		$reviews = get_comments( array(
			'type'     => self::COMMENT_TYPE,
			'status'   => 'all',
			'user_id'  => get_current_user_id(),
			'number'   => 100,
			'orderby'  => 'comment_date',
			'order'    => 'DESC',
		) );
		echo '<div class="mtal-customer-reviews"><h3>نظرات من</h3>';
		if ( isset( $_GET['mtal_review_updated'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_review_updated'] ) ) ) {
			echo '<div class="woocommerce-message" role="alert">ویرایش شما ثبت شد و نظر دوباره برای بررسی مدیر ارسال شد.</div>';
		}
		if ( empty( $reviews ) ) {
			echo '<p>هنوز نقد و بررسی ثبت نکرده‌اید. پس از پایان اقامت می‌توانید از بخش رزروها نظر خود را ثبت کنید.</p></div>';
			return;
		}
		echo '<style>
			.mtal-customer-reviews__item{margin:18px 0;padding:20px;border:1px solid #e5e7eb;border-radius:12px}
			.mtal-customer-reviews__author{display:flex;align-items:center;gap:12px;margin:0 0 12px}
			.mtal-customer-reviews__avatar{width:48px;height:48px;border-radius:50%;object-fit:cover}
			.mtal-customer-reviews__date{margin:0 0 14px;color:#777;font-size:13px}
			.mtal-customer-reviews__item fieldset{margin:0 0 14px;padding:0 0 12px;border:0;border-bottom:1px solid #eee}
			.mtal-customer-reviews__ratings{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px}
			.mtal-customer-reviews__ratings label{display:flex;align-items:center;gap:8px}
			.mtal-customer-reviews__item input[type=text],.mtal-customer-reviews__item textarea{width:100%;max-width:100%;box-sizing:border-box}
			.mtal-customer-reviews__item textarea{min-height:120px}
		</style>';
		foreach ( $reviews as $review ) {
			if ( in_array( $review->comment_approved, array( 'spam', 'trash' ), true ) ) {
				continue;
			}
			$order_id = absint( get_comment_meta( $review->comment_ID, self::META_ORDER_ID, true ) );
			$suite_id = absint( get_comment_meta( $review->comment_ID, self::META_SUITE_ID, true ) );
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			if ( ! $order || absint( $order->get_customer_id() ) !== get_current_user_id() || absint( $order->get_meta( '_mtal_booking_suite_id' ) ) !== $suite_id ) {
				continue;
			}
			$suite = class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_display_data( $suite_id ) : false;
			$suite_title = is_array( $suite ) && ! empty( $suite['title'] ) ? $suite['title'] : 'سوئیت #' . $suite_id;
			$review_author = get_comment_author( $review );
			$review_avatar = get_avatar( $review, 48, '', $review_author, array( 'class' => 'mtal-customer-reviews__avatar', 'loading' => 'lazy' ) );
			$review_date = self::format_review_date( $review );
			$rejected = '1' === (string) get_comment_meta( $review->comment_ID, '_mtal_review_rejected', true );
			$status = $rejected ? 'رد شده؛ می‌توانید ویرایش و دوباره ارسال کنید' : ( '1' === (string) $review->comment_approved ? 'منتشرشده' : 'در انتظار بررسی' );
			$ratings = get_comment_meta( $review->comment_ID, self::META_RATINGS, true );
			$title = (string) get_comment_meta( $review->comment_ID, '_mtal_review_title', true );
			echo '<article class="mtal-customer-reviews__item">';
			echo '<div class="mtal-customer-reviews__author">' . wp_kses_post( $review_avatar ) . '<strong>' . esc_html( $review_author ) . '</strong></div>';
			echo '<h4>' . esc_html( $suite_title ) . '</h4>';
			echo '<p class="mtal-customer-reviews__date">تاریخ ثبت: ' . esc_html( $review_date ) . '</p>';
			echo '<p>وضعیت: <strong>' . esc_html( $status ) . '</strong></p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="mtal_update_suite_review" />';
			echo '<input type="hidden" name="comment_id" value="' . esc_attr( $review->comment_ID ) . '" />';
			wp_nonce_field( 'mtal_update_suite_review_' . $review->comment_ID, 'mtal_review_edit_nonce' );
			echo '<p><label for="mtal-review-title-' . esc_attr( $review->comment_ID ) . '">عنوان نظر (اختیاری)</label><input id="mtal-review-title-' . esc_attr( $review->comment_ID ) . '" type="text" name="review_title" maxlength="120" value="' . esc_attr( $title ) . '" /></p>';
			echo '<fieldset><legend>امتیازهای شما</legend><div class="mtal-customer-reviews__ratings">';
			foreach ( self::rating_criteria() as $key => $label ) {
				$current_rating = isset( $ratings[ $key ] ) ? absint( $ratings[ $key ] ) : 0;
				echo '<label>' . esc_html( $label ) . '<select name="ratings[' . esc_attr( $key ) . ']" required>';
				echo '<option value="">انتخاب امتیاز</option>';
				for ( $rating = 1; $rating <= 5; $rating++ ) {
					echo '<option value="' . esc_attr( $rating ) . '"' . selected( $current_rating, $rating, false ) . '>' . esc_html( $rating ) . ' از ۵</option>';
				}
				echo '</select></label>';
			}
			echo '</div></fieldset>';
			echo '<p><label for="mtal-review-content-' . esc_attr( $review->comment_ID ) . '">متن نقد و بررسی</label><textarea id="mtal-review-content-' . esc_attr( $review->comment_ID ) . '" name="review_content" minlength="10" maxlength="5000" required>' . esc_textarea( $review->comment_content ) . '</textarea></p>';
			echo '<p><button type="submit" class="woocommerce-button button">ذخیره و ارسال برای بررسی مجدد</button></p>';
			echo '</form></article>';
		}
		echo '</div>';
	}

	/**
	 * Acquire an option-backed lock and recover automatically from abandoned locks.
	 *
	 * @param string $lock_key Lock option name.
	 * @param int    $ttl Lock lifetime in seconds.
	 * @return bool
	 */
	public static function acquire_lock( $lock_key, $ttl = 300 ) {
		if ( add_option( $lock_key, time(), '', false ) ) {
			return true;
		}

		$created_at = absint( get_option( $lock_key, 0 ) );
		if ( $created_at && ( time() - $created_at ) > max( 60, absint( $ttl ) ) ) {
			self::release_lock( $lock_key );
			return add_option( $lock_key, time(), '', false );
		}

		return false;
	}

	/**
	 * Release a review operation lock.
	 */
	public static function release_lock( $lock_key ) {
		delete_option( $lock_key );
	}

	/**
	 * Build an administrator-only, read-only explanation of every review
	 * eligibility condition for a booking order.
	 *
	 * @param int $order_id Booking order ID.
	 * @return array
	 */
	public static function get_eligibility_diagnostics( $order_id ) {
		$order_id = absint( $order_id );
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			return array(
				'eligible' => false,
				'checks' => array(
					array( 'label' => 'وجود سفارش', 'passed' => false, 'detail' => 'سفارش ووکامرس پیدا نشد.' ),
				),
			);
		}

		$checks = array();
		$add_check = static function( $label, $passed, $detail ) use ( &$checks ) {
			$checks[] = array(
				'label' => (string) $label,
				'passed' => (bool) $passed,
				'detail' => (string) $detail,
			);
		};

		$customer_id = absint( $order->get_customer_id() );
		$add_check( 'حساب مشتری', $customer_id > 0, 'شناسه مشتری سفارش: ' . $customer_id );

		$status = $order->get_status();
		$status_allowed = in_array( $status, array( 'processing', 'completed' ), true );
		$payment_allowed = 'completed' === $status || ( 'processing' === $status && $order->is_paid() );
		$add_check( 'وضعیت سفارش و پرداخت', $status_allowed && $payment_allowed,
			'وضعیت: ' . $status . '؛ پرداخت ثبت‌شده: ' . ( $order->is_paid() ? 'بله' : 'خیر' )
		);

		$refunded = method_exists( $order, 'get_total_refunded' ) ? (float) $order->get_total_refunded() : 0;
		$add_check( 'بازپرداخت', $refunded <= 0, 'مبلغ بازپرداخت‌شده: ' . wc_format_decimal( $refunded, 2 ) );

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$suite_valid = $suite_id > 0 && class_exists( 'MTAL_Suite_Registry' ) && MTAL_Suite_Registry::is_suite( $suite_id );
		$add_check( 'اعتبار سوئیت', $suite_valid, 'شناسه سوئیت: ' . $suite_id );

		$suite_post = $suite_valid ? get_post( $suite_id ) : null;
		$source_post = $suite_valid ? MTAL_Suite_Registry::get_source_post( $suite_id ) : null;
		$suite_published = $suite_post && 'publish' === $suite_post->post_status;
		$source_published = $source_post && 'publish' === $source_post->post_status;
		$add_check( 'انتشار سوئیت', $suite_published, 'وضعیت سوئیت: ' . ( $suite_post ? $suite_post->post_status : 'یافت نشد' ) );
		$add_check( 'انتشار صفحه عمومی', $source_published, 'وضعیت صفحه منبع: ' . ( $source_post ? $source_post->post_status : 'یافت نشد' ) );

		$raw_checkout = (string) $order->get_meta( '_mtal_booking_check_out' );
		$checkout = class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::normalize_booking_date( $raw_checkout ) : false;
		$today_text = class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::format_jalali_datetime( current_datetime() ) : '';
		$today_text = preg_replace( '/\s.*$/u', '', $today_text );
		$today = class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::normalize_booking_date( $today_text ) : false;
		$date_passed = $checkout && $today && (int) $checkout['jdn'] < (int) $today['jdn'];
		$add_check( 'تاریخ خروج گذشته است', $date_passed,
			'تاریخ خروج ذخیره‌شده: ' . ( '' !== $raw_checkout ? $raw_checkout : '(خالی)' )
			. '؛ تاریخ امروز سایت: ' . ( '' !== $today_text ? $today_text : '(ناموجود)' )
			. '؛ تبدیل تاریخ خروج: ' . ( $checkout ? 'موفق' : 'ناموفق' )
			. '؛ تبدیل تاریخ امروز: ' . ( $today ? 'موفق' : 'ناموفق' )
		);

		$review_window_open = class_exists( 'MTAL_Booking_Lifecycle' )
			? MTAL_Booking_Lifecycle::is_review_window_open( $order )
			: null;
		$review_window_allowed = null === $review_window_open || true === $review_window_open;
		$add_check( 'مهلت ثبت نقد و بررسی', $review_window_allowed,
			null === $review_window_open
				? 'این سفارش پیش از فعال‌شدن Lifecycle ثبت شده و از قاعده قدیمی استفاده می‌کند.'
				: ( $review_window_open ? 'مهلت ثبت نقد و بررسی باز است.' : 'مهلت ثبت نقد و بررسی هنوز آغاز نشده یا پایان یافته است.' )
		);

		$existing_review_id = self::get_review_id_for_order( $order_id );
		$order_review_id = absint( $order->get_meta( self::ORDER_REVIEW_META ) );
		$no_existing_review = ! $existing_review_id && ! $order_review_id;
		$add_check( 'نظر قبلی ثبت نشده است', $no_existing_review,
			'شناسه نظر متصل به سفارش: ' . $order_review_id . '؛ شناسه نظر پیدا‌شده: ' . $existing_review_id
		);

		$eligible = true;
		foreach ( $checks as $check ) {
			if ( ! $check['passed'] ) {
				$eligible = false;
				break;
			}
		}

		return array( 'eligible' => $eligible, 'checks' => $checks );
	}

	/**
	 * Display eligibility diagnostics only to WooCommerce managers on the
	 * corresponding order administration screen. No customer data is exposed.
	 *
	 * @param WC_Order $order Current admin order.
	 */
	public static function render_admin_eligibility_diagnostics( $order ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $order instanceof WC_Order
			|| ! absint( $order->get_meta( '_mtal_booking_suite_id' ) ) ) {
			return;
		}

		$diagnostics = self::get_eligibility_diagnostics( $order->get_id() );
		echo '<div class="mtal-review-diagnostics" style="clear:both;margin:16px 0;padding:14px;border:1px solid #c3c4c7;background:#fff;">';
		echo '<h3>گزارش تشخیصی ثبت نقد و بررسی (فقط مدیر)</h3>';
		echo '<p><strong>نتیجه کلی: </strong>' . ( $diagnostics['eligible'] ? '<span style="color:#008a20">واجد شرایط</span>' : '<span style="color:#b32d2e">غیرواجد شرایط</span>' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>شرط</th><th>نتیجه</th><th>جزئیات</th></tr></thead><tbody>';
		foreach ( $diagnostics['checks'] as $check ) {
			echo '<tr><td>' . esc_html( $check['label'] ) . '</td><td>' . ( $check['passed'] ? '<span style="color:#008a20">تأیید</span>' : '<span style="color:#b32d2e">رد</span>' ) . '</td><td>' . esc_html( $check['detail'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Check that an order belongs to the current guest and represents a
	 * completed, paid stay whose checkout date has passed.
	 *
	 * @return WC_Order|false
	 */
	public static function get_eligible_order( $order_id, $user_id = 0 ) {
		if ( ! function_exists( 'wc_get_order' ) || ! class_exists( 'MTAL_Persian_Calendar' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return false;
		}

		$order_id = absint( $order_id );
		$user_id  = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! $order_id || ! $user_id ) {
			return false;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || absint( $order->get_customer_id() ) !== $user_id ) {
			return false;
		}

		$order_status = $order->get_status();
		if ( ! in_array( $order_status, array( 'processing', 'completed' ), true ) || ( 'processing' === $order_status && ! $order->is_paid() ) ) {
			return false;
		}

		// Even a partially refunded booking is not eligible for a guest review.
		if ( method_exists( $order, 'get_total_refunded' ) && (float) $order->get_total_refunded() > 0 ) {
			return false;
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return false;
		}

		$suite_post = get_post( $suite_id );
		$source_post = MTAL_Suite_Registry::get_source_post( $suite_id );
		if ( ! $suite_post || 'publish' !== $suite_post->post_status || ! $source_post || 'publish' !== $source_post->post_status ) {
			return false;
		}

		$checkout = MTAL_Persian_Calendar::normalize_booking_date(
			(string) $order->get_meta( '_mtal_booking_check_out' )
		);
		$today_text = MTAL_Persian_Calendar::format_jalali_datetime( current_datetime() );
		$today_text = preg_replace( '/\s.*$/u', '', $today_text );
		$today = MTAL_Persian_Calendar::normalize_booking_date( $today_text );

		if ( ! $checkout || ! $today || $checkout['jdn'] >= $today['jdn'] ) {
			return false;
		}

		// New lifecycle-managed bookings have a precise 10:00 local-time
		// review window and a hard 30-day cutoff, independent of WP-Cron timing.
		if ( class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			$review_window_open = MTAL_Booking_Lifecycle::is_review_window_open( $order );
			if ( false === $review_window_open ) {
				return false;
			}
		}

		return $order;
	}

	/**
	 * Return the existing review for one order, regardless of moderation state.
	 *
	 * @return int Comment ID, or 0.
	 */
	public static function get_review_id_for_order( $order_id ) {
		$ids = get_comments(
			array(
				'type'      => self::COMMENT_TYPE,
				'status'    => 'all',
				'number'    => 1,
				'fields'    => 'ids',
				'meta_key'  => self::META_ORDER_ID,
				'meta_value'=> absint( $order_id ),
			)
		);

		return ! empty( $ids ) ? absint( $ids[0] ) : 0;
	}

	/**
	 * Validate all seven ratings. No partial rating submissions are accepted.
	 *
	 * @return array|WP_Error
	 */
	public static function validate_ratings( $raw_ratings ) {
		if ( ! is_array( $raw_ratings ) ) {
			return new WP_Error( 'mtal_review_ratings_missing', 'لطفاً به همه معیارهای امتیازدهی پاسخ دهید.' );
		}

		$ratings = array();
		foreach ( self::rating_criteria() as $key => $label ) {
			if ( ! isset( $raw_ratings[ $key ] ) || ! is_scalar( $raw_ratings[ $key ] ) ) {
				return new WP_Error( 'mtal_review_rating_missing', 'امتیاز معیار «' . $label . '» ثبت نشده است.' );
			}

			$value = absint( $raw_ratings[ $key ] );
			if ( $value < 1 || $value > 5 || (string) $value !== (string) $raw_ratings[ $key ] ) {
				return new WP_Error( 'mtal_review_rating_invalid', 'امتیاز هر معیار باید عددی بین ۱ تا ۵ باشد.' );
			}
			$ratings[ $key ] = $value;
		}

		return $ratings;
	}

	/**
	 * Create a moderated review after revalidating the booking on the server.
	 */
	public static function handle_submission() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'برای ثبت نظر ابتدا وارد حساب کاربری شوید.', 'mtal-persian-calendar' ), '', array( 'response' => 401 ) );
		}

		check_admin_referer( 'mtal_submit_suite_review', 'mtal_review_nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order = self::get_eligible_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'این رزرو واجد شرایط ثبت نظر نیست یا اقامت هنوز به پایان نرسیده است.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$lock_key = 'mtal_suite_review_lock_' . $order_id;
		if ( ! self::acquire_lock( $lock_key ) ) {
			wp_die( esc_html__( 'درخواست ثبت نظر دیگری برای این رزرو در حال انجام است. کمی بعد دوباره تلاش کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 409 ) );
		}

		if ( self::get_review_id_for_order( $order_id ) || absint( $order->get_meta( self::ORDER_REVIEW_META ) ) ) {
			delete_option( $lock_key );
			wp_die( esc_html__( 'برای این رزرو قبلاً نظر ثبت شده است.', 'mtal-persian-calendar' ), '', array( 'response' => 409 ) );
		}

		$raw_ratings = isset( $_POST['ratings'] ) ? wp_unslash( $_POST['ratings'] ) : array();
		$ratings = self::validate_ratings( $raw_ratings );
		$body = isset( $_POST['review_content'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review_content'] ) ) : '';
		$body_length = function_exists( 'mb_strlen' ) ? mb_strlen( $body ) : strlen( $body );
		$title = isset( $_POST['review_title'] ) ? sanitize_text_field( wp_unslash( $_POST['review_title'] ) ) : '';

		if ( is_wp_error( $ratings ) || $body_length < 10 || $body_length > 20000 ) {
			delete_option( $lock_key );
			$message = is_wp_error( $ratings ) ? $ratings->get_error_message() : 'متن نقد و بررسی باید بین ۱۰ تا ۵۰۰۰ نویسه باشد.';
			wp_die( esc_html( $message ), '', array( 'response' => 400 ) );
		}

		$user = wp_get_current_user();
		$average = round( array_sum( $ratings ) / count( $ratings ), 2 );
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $suite_id,
				'comment_author'       => $user->display_name,
				'comment_author_email' => $user->user_email,
				'comment_content'      => $body,
				'comment_type'         => self::COMMENT_TYPE,
				'user_id'              => get_current_user_id(),
				'comment_approved'     => 0,
				'comment_date'         => current_time( 'mysql' ),
				'comment_date_gmt'     => current_time( 'mysql', true ),
			)
		);

		if ( ! $comment_id || is_wp_error( $comment_id ) ) {
			delete_option( $lock_key );
			wp_die( esc_html__( 'ثبت نظر انجام نشد. لطفاً دوباره تلاش کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
		}

		add_comment_meta( $comment_id, self::META_ORDER_ID, $order_id, true );
		add_comment_meta( $comment_id, self::META_SUITE_ID, $suite_id, true );
		add_comment_meta( $comment_id, self::META_RATINGS, $ratings, true );
		add_comment_meta( $comment_id, self::META_AVERAGE, $average, true );
		if ( '' !== $title ) {
			add_comment_meta( $comment_id, '_mtal_review_title', $title, true );
		}
		$order->update_meta_data( self::ORDER_REVIEW_META, $comment_id );
		$order->save();
		delete_option( $lock_key );

		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = function_exists( 'wc_get_account_endpoint_url' )
				? wc_get_account_endpoint_url( 'mtal-customer-bookings' )
				: home_url( '/' );
		}
		wp_safe_redirect( add_query_arg( 'mtal_review_submitted', '1', $redirect ) );
		exit;
	}

	/**
	 * Update an existing review without allowing its booking or suite relation to change.
	 * The previous version is stored in private comment meta before moderation resets.
	 */
	public static function handle_review_update() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'برای ویرایش نظر ابتدا وارد حساب کاربری شوید.', 'mtal-persian-calendar' ), '', array( 'response' => 401 ) );
		}
		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		check_admin_referer( 'mtal_update_suite_review_' . $comment_id, 'mtal_review_edit_nonce' );
		$review = $comment_id ? get_comment( $comment_id ) : null;
		if ( ! $review || self::COMMENT_TYPE !== $review->comment_type || absint( $review->user_id ) !== get_current_user_id() || in_array( $review->comment_approved, array( 'spam', 'trash' ), true ) ) {
			wp_die( esc_html__( 'این نظر متعلق به حساب کاربری شما نیست یا قابل ویرایش نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$order_id = absint( get_comment_meta( $comment_id, self::META_ORDER_ID, true ) );
		$suite_id = absint( get_comment_meta( $comment_id, self::META_SUITE_ID, true ) );
		$order = self::get_eligible_order( $order_id );
		if ( ! $order || absint( $order->get_meta( '_mtal_booking_suite_id' ) ) !== $suite_id || absint( $review->comment_post_ID ) !== $suite_id || self::get_review_id_for_order( $order_id ) !== $comment_id ) {
			wp_die( esc_html__( 'مالکیت رزرو یا ارتباط نظر با سوئیت تأیید نشد.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$lock_key = 'mtal_suite_review_edit_lock_' . $comment_id;
		if ( ! self::acquire_lock( $lock_key ) ) {
			wp_die( esc_html__( 'ویرایش دیگری برای این نظر در حال انجام است. کمی بعد دوباره تلاش کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 409 ) );
		}
		$ratings = self::validate_ratings( isset( $_POST['ratings'] ) ? wp_unslash( $_POST['ratings'] ) : array() );
		$body = isset( $_POST['review_content'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review_content'] ) ) : '';
		$body_length = function_exists( 'mb_strlen' ) ? mb_strlen( $body ) : strlen( $body );
		$title = isset( $_POST['review_title'] ) ? sanitize_text_field( wp_unslash( $_POST['review_title'] ) ) : '';
		if ( is_wp_error( $ratings ) || $body_length < 10 || $body_length > 20000 ) {
			delete_option( $lock_key );
			$message = is_wp_error( $ratings ) ? $ratings->get_error_message() : 'متن نقد و بررسی باید بین ۱۰ تا ۵۰۰۰ نویسه باشد.';
			wp_die( esc_html( $message ), '', array( 'response' => 400 ) );
		}
		$history = get_comment_meta( $comment_id, '_mtal_review_history', true );
		if ( ! is_array( $history ) ) {
			$history = array();
		}
		$previous_ratings = get_comment_meta( $comment_id, self::META_RATINGS, true );
		$history[] = array(
			'changed_at' => current_time( 'mysql' ),
			'changed_by' => get_current_user_id(),
			'title' => (string) get_comment_meta( $comment_id, '_mtal_review_title', true ),
			'content' => (string) $review->comment_content,
			'ratings' => is_array( $previous_ratings ) ? $previous_ratings : array(),
			'average' => get_comment_meta( $comment_id, self::META_AVERAGE, true ),
			'previous_status' => (string) $review->comment_approved,
		);
		$updated = wp_update_comment( wp_slash( array(
			'comment_ID' => $comment_id,
			'comment_content' => $body,
			'comment_approved' => 0,
		) ), true );
		if ( is_wp_error( $updated ) || ! $updated ) {
			delete_option( $lock_key );
			wp_die( esc_html__( 'ذخیره ویرایش انجام نشد. لطفاً دوباره تلاش کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
		}
		update_comment_meta( $comment_id, '_mtal_review_history', $history );
		update_comment_meta( $comment_id, self::META_RATINGS, $ratings );
		update_comment_meta( $comment_id, self::META_AVERAGE, round( array_sum( $ratings ) / count( $ratings ), 2 ) );
		delete_comment_meta( $comment_id, '_mtal_review_rejected' );
		if ( '' === $title ) {
			delete_comment_meta( $comment_id, '_mtal_review_title' );
		} else {
			update_comment_meta( $comment_id, '_mtal_review_title', $title );
		}
		delete_option( $lock_key );
		$url = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'mtal-customer-reviews' ) : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'mtal_review_updated', '1', $url ) );
		exit;
	}

	/**
	 * Return previous versions only to a manager authorized for this suite.
	 */
	public static function get_review_history( $comment_id ) {
		$review = get_comment( absint( $comment_id ) );
		if ( ! $review || self::COMMENT_TYPE !== $review->comment_type || ! self::can_manage_suite_reviews( absint( get_comment_meta( $review->comment_ID, self::META_SUITE_ID, true ) ) ) ) {
			return array();
		}
		$history = get_comment_meta( $review->comment_ID, '_mtal_review_history', true );
		return is_array( $history ) ? $history : array();
	}

	/**
	 * A manager can inspect private review details only for a suite they can
	 * manage. Site administrators retain access to all suites.
	 */
	public static function can_manage_suite_reviews( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return false;
		}

		return MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id );
	}

	/**
	 * Confirm that both the internal suite and its connected public page are published.
	 */
	private static function is_public_suite( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! $suite_id || ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			return false;
		}

		$suite_post = get_post( $suite_id );
		$source_post = MTAL_Suite_Registry::get_source_post( $suite_id );
		return $suite_post && 'publish' === $suite_post->post_status && $source_post && 'publish' === $source_post->post_status;
	}

	/**
	 * Return safe public fields for approved reviews only.
	 *
	 * Rating criteria, order identifiers and review history are intentionally
	 * excluded from this public response.
	 *
	 * @param int $suite_id Suite ID.
	 * @param int $limit Maximum number of reviews.
	 * @return array
	 */
	public static function get_public_reviews( $suite_id, $limit = 5 ) {
		$suite_id = absint( $suite_id );
		$limit    = max( 1, min( 20, absint( $limit ) ) );
		if ( ! self::is_public_suite( $suite_id ) ) {
			return array();
		}

		$comments = get_comments(
			array(
				'post_id'   => $suite_id,
				'type'      => self::COMMENT_TYPE,
				'status'    => 'approve',
				'meta_query' => array(
					array(
						'key'     => self::META_SUITE_ID,
					'value'   => $suite_id,
					'compare' => '=',
					'type'    => 'NUMERIC',
				),
				),
				'number'  => $limit,
				'orderby' => 'comment_date_gmt',
				'order'   => 'DESC',
			)
		);

		$public_reviews = array();
		foreach ( $comments as $comment ) {
			$author = $comment->comment_author;
			if ( $comment->user_id ) {
				$user = get_userdata( absint( $comment->user_id ) );
				if ( $user && '' !== trim( $user->display_name ) ) {
					$author = $user->display_name;
				}
			}

			$average = get_comment_meta( $comment->comment_ID, self::META_AVERAGE, true );
			$average = is_numeric( $average ) && (float) $average >= 1 && (float) $average <= 5 ? (float) $average : 0;
			$public_reviews[] = array(
				'author'  => (string) $author,
				'average' => $average,
				'avatar'  => wp_kses_post( get_avatar( $comment, 48, '', $author, array( 'class' => 'mtal-suite-reviews__avatar', 'loading' => 'lazy' ) ) ),
				'date'    => self::format_review_date( $comment ),
				'title'   => (string) get_comment_meta( $comment->comment_ID, '_mtal_review_title', true ),
				'content' => (string) $comment->comment_content,
			);
		}

		return $public_reviews;
	}

	/**
	 * Return one page of safe public reviews for the shared Elementor dialog.
	 *
	 * @return array
	 */
	public static function get_public_reviews_page( $suite_id, $page = 1, $per_page = 10 ) {
		$suite_id = absint( $suite_id );
		$page     = max( 1, absint( $page ) );
		$per_page = absint( $per_page );
		if ( $per_page > 0 ) {
			$per_page = max( 5, min( 20, $per_page ) );
		}
		if ( ! self::is_public_suite( $suite_id ) ) {
			return array( 'items' => array(), 'pages' => 0, 'total' => 0 );
		}

		$base_query = array(
			'post_id'    => $suite_id,
			'type'       => self::COMMENT_TYPE,
			'status'     => 'approve',
			'meta_query' => array(
				array(
					'key'     => self::META_SUITE_ID,
					'value'   => $suite_id,
					'compare' => '=',
					'type'    => 'NUMERIC',
				),
			),
		);
		$total = (int) get_comments( array_merge( $base_query, array( 'count' => true ) ) );
		$comments = get_comments( array_merge( $base_query, array(
			'number'  => $per_page,
			'offset'  => ( $page - 1 ) * $per_page,
			'orderby' => 'comment_date_gmt',
			'order'   => 'DESC',
		) ) );

		$items = array();
		foreach ( $comments as $comment ) {
			$author = $comment->comment_author;
			if ( $comment->user_id ) {
				$user = get_userdata( absint( $comment->user_id ) );
				if ( $user && '' !== trim( $user->display_name ) ) {
					$author = $user->display_name;
				}
			}
			$average = get_comment_meta( $comment->comment_ID, self::META_AVERAGE, true );
			$average = is_numeric( $average ) && (float) $average >= 1 && (float) $average <= 5 ? (float) $average : 0;
			$items[] = array(
				'author'  => (string) $author,
				'average' => $average,
				'avatar'  => wp_kses_post( get_avatar( $comment, 48, '', $author, array( 'class' => 'mtal-suite-reviews__avatar', 'loading' => 'lazy' ) ) ),
				'date'    => self::format_review_date( $comment ),
				'title'   => (string) get_comment_meta( $comment->comment_ID, '_mtal_review_title', true ),
				'content' => (string) $comment->comment_content,
			);
		}

		$summary = self::get_public_summary( $suite_id );
		return array(
			'items'   => $items,
			'total'   => $total,
			'pages'   => $total ? ( $per_page ? (int) ceil( $total / $per_page ) : 1 ) : 0,
			'summary' => sprintf(
				'★ %s از ۵　 |　 %s نظر',
				number_format_i18n( (float) $summary['average'], 2 ),
				number_format_i18n( absint( $summary['count'] ) )
			),
		);
	}

	/**
	 * Public read-only AJAX endpoint. Only published suites and approved reviews
	 * can be queried; private review metadata is never included in the response.
	 */
	public static function ajax_load_public_suite_reviews() {
		$suite_id = isset( $_POST['suite_id'] ) ? absint( $_POST['suite_id'] ) : 0;
		$page     = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
		$per_page = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 0;
		if ( ! $suite_id || ! self::is_public_suite( $suite_id ) ) {
			wp_send_json_error( array( 'message' => 'سوئیت معتبر یا عمومی نیست.' ), 404 );
		}
		wp_send_json_success( self::get_public_reviews_page( $suite_id, $page, $per_page ) );
	}

	/**
	 * Public aggregate: only approved reviews contribute to the average.
	 * Private criterion scores are deliberately not returned.
	 */
	public static function get_public_summary( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! self::is_public_suite( $suite_id ) ) {
			return array( 'average' => 0, 'count' => 0 );
		}

		$comments = get_comments(
			array(
				'post_id'   => $suite_id,
				'type'      => self::COMMENT_TYPE,
				'status'    => 'approve',
				'meta_query' => array(
					array(
						'key'     => self::META_SUITE_ID,
					'value'   => $suite_id,
					'compare' => '=',
					'type'    => 'NUMERIC',
				),
				),
				'number'  => 0,
				'fields'  => 'ids',
			)
		);
		$total = 0;
		$count = 0;
		foreach ( $comments as $comment_id ) {
			$value = get_comment_meta( $comment_id, self::META_AVERAGE, true );
			if ( is_numeric( $value ) && (float) $value >= 1 && (float) $value <= 5 ) {
				$total += (float) $value;
				$count++;
			}
		}

		return array(
			'average' => $count ? round( $total / $count, 2 ) : 0,
			'count'   => $count,
		);
	}
}

MTAL_Suite_Reviews::init();
