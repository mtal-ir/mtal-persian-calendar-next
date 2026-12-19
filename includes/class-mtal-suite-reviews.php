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
	const PER_PAGE = 12;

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
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_guest_to_review_form' ), 1 );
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

	public static function get_review_form_url( $order_id ) {
		if ( ! function_exists( 'wc_get_endpoint_url' ) || ! function_exists( 'wc_get_page_permalink' ) ) {
			return home_url( '/' );
		}
		$order_id = absint( $order_id );
		if ( ! $order_id && function_exists( 'wc_get_account_endpoint_url' ) ) {
			return wc_get_account_endpoint_url( 'mtal-customer-reviews' );
		}
		return wc_get_endpoint_url( 'mtal-customer-reviews', $order_id, wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * Require authentication before a guest can open a booking-specific review form.
	 * WordPress validates the local redirect target after login.
	 */
	public static function maybe_redirect_guest_to_review_form() {
		$order_id = absint( get_query_var( 'mtal-customer-reviews' ) );
		if ( ! $order_id || is_user_logged_in() || ! function_exists( 'wp_login_url' ) ) {
			return;
		}
		wp_safe_redirect( wp_login_url( self::get_review_form_url( $order_id ) ) );
		exit;
	}

	public static function render_my_reviews_endpoint() {
		if ( ! is_user_logged_in() ) {
			echo '<div class="woocommerce-info">برای مشاهده و ثبت نظر ابتدا وارد حساب کاربری شوید.</div>';
			return;
		}
		$order_id = absint( get_query_var( 'mtal-customer-reviews' ) );
		if ( $order_id ) {
			self::render_booking_review_form( $order_id );
			return;
		}
		$user_id = get_current_user_id();
		$orders = function_exists( 'wc_get_orders' ) ? wc_get_orders( array(
			'type'        => 'shop_order',
			'customer_id' => $user_id,
			'status'      => 'any',
			'limit'       => -1,
			'orderby'     => 'date',
			'order'       => 'DESC',
			'meta_query'  => array(
				array(
					'key'     => '_mtal_booking_suite_id',
					'compare' => 'EXISTS',
				),
			),
		) ) : array();

		echo '<div class="mtal-customer-reviews"><h3>نظرات من</h3>';
		if ( isset( $_GET['mtal_review_submitted'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_review_submitted'] ) ) ) {
			echo '<div class="woocommerce-message" role="alert">نظر شما با موفقیت ثبت شد و برای بررسی مدیریت ارسال شد.</div>';
		}
		if ( isset( $_GET['mtal_review_updated'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_review_updated'] ) ) ) {
			echo '<div class="woocommerce-message" role="alert">ویرایش شما ثبت شد و برای بررسی مدیریت ارسال شد.</div>';
		}

		$eligible_reviews = array();
		foreach ( $orders as $order ) {
			if ( ! ( $order instanceof WC_Order ) ) {
				continue;
			}
			$order_id = $order->get_id();
			$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
			$review_id = self::get_review_id_for_order( $order_id );
			$review = $review_id ? get_comment( $review_id ) : null;
			$order_eligible = (bool) self::get_eligible_order( $order_id );
			if ( ! $order_eligible && ! $review ) {
				continue;
			}
			if ( $review && ( absint( $review->user_id ) !== $user_id || absint( get_comment_meta( $review_id, self::META_ORDER_ID, true ) ) !== absint( $order_id ) || absint( get_comment_meta( $review_id, self::META_SUITE_ID, true ) ) !== $suite_id || absint( $review->comment_post_ID ) !== $suite_id ) ) {
				continue;
			}
			if ( $review && in_array( $review->comment_approved, array( 'spam', 'trash' ), true ) ) {
				continue;
			}
			if ( ! $review && absint( $order->get_meta( self::ORDER_REVIEW_META ) ) ) {
				continue;
			}
			$suite = class_exists( 'MTAL_Suite_Display_Resolver' ) ? MTAL_Suite_Display_Resolver::get_data( $suite_id ) : false;
			$suite_title = is_array( $suite ) && ! empty( $suite['title'] ) ? $suite['title'] : 'سوئیت #' . $suite_id;
			$image_url = is_array( $suite ) && ! empty( $suite['image_url'] ) ? $suite['image_url'] : '';
			if ( '' === $image_url && function_exists( 'wc_placeholder_img_src' ) ) {
				$image_url = wc_placeholder_img_src( 'woocommerce_thumbnail' );
			}
			$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
			$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
			$manager_response = null;
			$rejection_reason = '';
			$review_title = '';
			$review_content = '';
			if ( $review ) {
				$pending_review_revision = get_comment_meta( $review_id, '_mtal_review_pending_revision', true );
				if ( is_array( $pending_review_revision ) && isset( $pending_review_revision['content'] ) ) {
					$review_title = isset( $pending_review_revision['title'] ) ? (string) $pending_review_revision['title'] : '';
					$review_content = (string) $pending_review_revision['content'];
				} else {
					$review_title = (string) get_comment_meta( $review_id, '_mtal_review_title', true );
					$review_content = (string) $review->comment_content;
				}
				if ( '1' === (string) $review->comment_approved ) {
					$manager_response = self::get_manager_response_data( $review_id );
				}
				$reason_data = get_comment_meta( $review_id, '_mtal_review_rejection_reason', true );
				$is_rejected_review = '1' === (string) get_comment_meta( $review_id, '_mtal_review_rejected', true );
				$is_rejected_revision = '1' === (string) get_comment_meta( $review_id, '_mtal_review_revision_rejected', true );
				if ( is_array( $reason_data ) && ! empty( $reason_data['reason'] ) && ( ( 'review' === ( $reason_data['scope'] ?? 'review' ) && $is_rejected_review ) || ( 'revision' === ( $reason_data['scope'] ?? '' ) && $is_rejected_revision ) ) ) {
					$rejection_reason = (string) $reason_data['reason'];
				}
			}
			$button_label = 'ثبت نظر';
			$button_class = 'mtal-customer-reviews__button--submit';
			$badge = 'در انتظار ثبت نظر';
			$description = 'برای اقامت شما در واحد «' . $suite_title . '»، از تاریخ ' . $check_in . ' تا ' . $check_out . '، هنوز نظری ثبت نشده است. خوشحال می‌شویم تجربه‌تان را با ما به اشتراک بگذارید.';
			if ( $review ) {
				$pending_revision = get_comment_meta( $review_id, '_mtal_review_pending_revision', true );
				$has_pending_revision = is_array( $pending_revision ) && isset( $pending_revision['content'] );
				$is_rejected_review = '1' === (string) get_comment_meta( $review_id, '_mtal_review_rejected', true );
				$is_rejected_revision = '1' === (string) get_comment_meta( $review_id, '_mtal_review_revision_rejected', true );
				$button_label = 'ویرایش نظر';
				$button_class = 'mtal-customer-reviews__button--edit';
				if ( $is_rejected_review ) {
					$badge = $order_eligible ? 'نیازمند ویرایش' : 'رد شده';
					$description = $order_eligible
						? 'نظر شما تأیید نشده است. دلیل بررسی را بخوانید و در صورت امکان نظر را اصلاح و دوباره ارسال کنید.'
						: 'نظر شما رد شده است. دلیل ثبت‌شده را می‌توانید در همین بخش بخوانید و در صورت نیاز از پشتیبانی پیگیری کنید.';
				} elseif ( $is_rejected_revision ) {
					$badge = 'ویرایش پیشنهادی رد شد';
					$description = 'نسخه ویرایش‌شده تأیید نشد؛ نسخه منتشرشده قبلی همچنان در سایت باقی است.';
				} elseif ( $has_pending_revision || '1' !== (string) $review->comment_approved ) {
					$badge = 'در حال بررسی';
					$description = 'نظر یا ویرایش شما با موفقیت ثبت شده و در انتظار بررسی مدیریت است. پس از تأیید، در سایت نمایش داده خواهد شد.';
				} else {
					$badge = 'تأیید و منتشر شده';
					$description = $order_eligible
						? 'نظر شما تأیید شده و در سایت نمایش داده می‌شود. در صورت تمایل می‌توانید آن را ویرایش کنید؛ نسخه جدید پس از بررسی و تأیید مجدد جایگزین خواهد شد.'
						: 'نظر شما تأیید شده و در سایت نمایش داده می‌شود. پاسخ مدیر نیز در همین کارت قابل مشاهده است.';
				}
			}
			$eligible_reviews[] = array(
				'order'        => $order,
				'can_edit'     => $order_eligible,
				'suite_title'  => $suite_title,
				'image_url'    => $image_url,
				'check_in'     => $check_in,
				'check_out'    => $check_out,
				'button_label' => $button_label,
				'button_class' => $button_class,
				'badge'        => $badge,
				'description'  => $description,
				'manager_response' => $manager_response,
				'rejection_reason' => $rejection_reason,
				'review_title' => $review_title,
				'review_content' => $review_content,
			);
		}

		$total_reviews = count( $eligible_reviews );
		$total_pages = max( 1, (int) ceil( $total_reviews / self::PER_PAGE ) );
		$page = isset( $_GET['reviews_page'] ) ? max( 1, absint( wp_unslash( $_GET['reviews_page'] ) ) ) : 1;
		if ( $page > $total_pages ) {
			$page = $total_pages;
		}
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$page_reviews = array_slice( $eligible_reviews, $offset, self::PER_PAGE );

		echo '<style>
			.mtal-customer-reviews__grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));grid-auto-rows:1fr;align-items:stretch;gap:18px;margin:18px 0}
			@media(max-width:1023px){.mtal-customer-reviews__grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
			@media(max-width:767px){.mtal-customer-reviews__grid{grid-template-columns:repeat(1,minmax(0,1fr))}}
			.mtal-customer-reviews__card{display:flex;flex-direction:column;min-width:0;max-width:100%;box-sizing:border-box;overflow:hidden;border:1px solid #e5e7eb;border-radius:12px;background:#fff;box-shadow:0 2px 8px rgba(0,0,0,.045)}
			.mtal-customer-reviews__image{display:block;width:100%;height:170px;object-fit:cover;background:#f4f4f4}
			.mtal-customer-reviews__card-content{display:flex;flex:1;flex-direction:column;min-width:0;max-width:100%;box-sizing:border-box;padding:16px}
			.mtal-customer-reviews__card h4{margin:0 0 10px}
			.mtal-customer-reviews__meta{margin:6px 0;color:#666;font-size:13px}
			.mtal-customer-reviews__status{display:inline-block;align-self:flex-start;margin:4px 0 10px;padding:5px 10px;border-radius:20px;background:#f3f4f6;color:#374151;font-size:12px}
			.mtal-customer-reviews__description{flex:1;line-height:1.9;margin:8px 0 14px}
			.mtal-customer-reviews__review-copy,.mtal-customer-reviews__rejection-reason{display:flex;flex-direction:column;min-height:7.8em;margin:12px 0;padding:12px;border:1px solid #e5e7eb;border-radius:10px;background:#f8faf5;min-width:0;max-width:100%;box-sizing:border-box;overflow:hidden}
			.mtal-customer-reviews__review-title{display:block;min-height:1.8em;max-width:100%;box-sizing:border-box;margin:0 0 7px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;line-height:1.8}
			.mtal-customer-reviews__review-title--empty{visibility:hidden}.mtal-customer-reviews__read-button{display:block;width:100%;min-width:0;max-width:100%;min-height:5.2em;box-sizing:border-box;overflow:hidden;overflow-wrap:anywhere;word-break:break-word;white-space:normal;padding:0;appearance:none;border:0;background:transparent!important;color:inherit!important;text-align:right;font:inherit;cursor:pointer}
			.mtal-customer-reviews__read-button>span:first-child{display:-webkit-box;min-height:3.8em;overflow-wrap:anywhere;word-break:break-word;white-space:normal;-webkit-box-orient:vertical;-webkit-line-clamp:2;overflow:hidden;overflow-wrap:anywhere;line-height:1.9;max-height:3.8em}
			.mtal-customer-reviews__read-more{display:inline-block;margin-top:5px;color:#637426;font-size:12px;font-weight:700}
			.mtal-customer-reviews__read-button:hover,.mtal-customer-reviews__read-button:focus,.mtal-customer-reviews__read-button:focus-visible{background:transparent!important;background-color:transparent!important;color:inherit!important;box-shadow:none!important}
			.mtal-customer-reviews__reader[hidden]{display:none!important}.mtal-customer-reviews__reader{position:fixed;inset:0;z-index:1000001;display:flex;align-items:center;justify-content:center;padding:18px;direction:rtl}
			.mtal-customer-reviews__reader-backdrop{position:absolute;inset:0;border:0;background:rgba(15,23,42,.62)}.mtal-customer-reviews__reader-backdrop:hover,.mtal-customer-reviews__reader-backdrop:focus,.mtal-customer-reviews__reader-backdrop:focus-visible{background:rgba(15,23,42,.62)!important;background-color:rgba(15,23,42,.62)!important;box-shadow:none!important}
			.mtal-customer-reviews__reader-dialog{position:relative;width:min(620px,100%);max-height:88vh;overflow:auto;padding:24px;border-radius:14px;background:#fff;color:#313a13;box-shadow:0 20px 70px rgba(0,0,0,.25)}
			.mtal-customer-reviews__reader-dialog h3{margin:0 40px 16px 0}.mtal-customer-reviews__reader-close{position:absolute;top:12px;inset-inline-end:12px;width:34px;height:34px;border:0;border-radius:50%;background:#e2e9d6;color:#637426;font-size:24px;cursor:pointer}
			.mtal-customer-reviews__reader-body{white-space:pre-wrap;overflow-wrap:anywhere;line-height:2}body.mtal-customer-reviews-reader-open{overflow:hidden}
			@media(max-width:480px){.mtal-customer-reviews__reader{padding:8px}.mtal-customer-reviews__reader-dialog{padding:18px}}
			.mtal-customer-reviews__manager-response,.mtal-customer-reviews__rejection-reason{margin:12px 0;padding:12px;border-radius:9px;line-height:1.9}
			.mtal-customer-reviews__manager-response{border-inline-start:3px solid #637426;background:#f3f6ec}
			.mtal-customer-reviews__rejection-reason{border-inline-start:3px solid #b42318;background:#fff5f4}
			.mtal-customer-reviews__manager-response h5,.mtal-customer-reviews__rejection-reason h5{margin:0 0 8px;font-size:14px}
			.mtal-customer-reviews__manager-response h6{margin:0 0 6px;font-size:13px}
			.mtal-customer-reviews__manager-identity{display:flex;align-items:center;gap:8px;margin-bottom:8px;font-size:12px}
			.mtal-customer-reviews__manager-identity img{width:34px;height:34px;border-radius:50%;object-fit:cover}
			.mtal-customer-reviews__manager-response p,.mtal-customer-reviews__rejection-reason p{margin:0;white-space:pre-line;overflow-wrap:anywhere}
			.mtal-customer-reviews__rejection-reason .mtal-customer-reviews__support-hint{margin-top:10px;font-size:12px;color:#7f1d1d}
			.mtal-customer-reviews__button{display:inline-block;align-self:flex-start;padding:10px 18px;border:1px solid transparent;border-radius:7px;text-decoration:none!important;font-weight:600;transition:filter .15s ease}
			.mtal-customer-reviews__button:hover{filter:brightness(.96)}
			.mtal-customer-reviews__button:focus-visible{outline:2px solid currentColor;outline-offset:3px}
			.mtal-customer-reviews__button--submit{background:#D2DDBF;color:#637426!important;border-color:#D2DDBF}
			.mtal-customer-reviews__button--edit{background:#637426;color:#D2DDBF!important;border-color:#637426}
			.mtal-customer-reviews__pagination{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:8px;margin:24px 0}
			.mtal-customer-reviews__pagination .mtal-pagination__number{display:inline-flex;align-items:center;justify-content:center;width:38px;height:38px;border-radius:50%;background:#D2DDBF;color:#637426;text-decoration:none;font-weight:600}
			.mtal-customer-reviews__pagination .mtal-pagination__number.is-current{background:#637426;color:#fff}
			.mtal-customer-reviews__pagination .mtal-pagination__control{display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:0 12px;border-radius:20px;background:#D2DDBF;color:#637426;text-decoration:none;font-size:13px;font-weight:600}
			.mtal-customer-reviews__pagination .mtal-pagination__control.is-disabled{opacity:.45;cursor:not-allowed}
			.mtal-customer-reviews__pagination .mtal-pagination__ellipsis{padding:0 3px;color:#637426}
			.mtal-customer-reviews__summary{margin:12px 0;color:#666;font-size:13px}
			.mtal-customer-reviews__form{margin:18px 0;padding:20px;border:1px solid #e5e7eb;border-radius:12px}
			.mtal-customer-reviews__form fieldset{margin:0 0 16px;padding:0 0 14px;border:0;border-bottom:1px solid #eee}
			.mtal-customer-reviews__form fieldset legend{font-weight:600;margin-bottom:8px}
			.mtal-customer-reviews__form input[type=text],.mtal-customer-reviews__form textarea{width:100%;max-width:100%;box-sizing:border-box}
			.mtal-customer-reviews__form textarea{min-height:130px}
			.mtal-customer-reviews__choices{display:flex;flex-wrap:wrap;gap:12px}
			.mtal-customer-reviews__choices label{display:inline-flex;align-items:center;gap:5px}
		</style>';

		if ( $total_reviews ) {
			$first_item = $offset + 1;
			$last_item = min( $offset + self::PER_PAGE, $total_reviews );
			echo '<p class="mtal-customer-reviews__summary">نمایش ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $first_item ) ) . ' تا ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $last_item ) ) . ' از ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $total_reviews ) ) . ' اقامت</p>';
			echo '<div class="mtal-customer-reviews__grid">';
			foreach ( $page_reviews as $review_card ) {
				$order = $review_card['order'];
				echo '<article class="mtal-customer-reviews__card">';
				if ( ! empty( $review_card['image_url'] ) ) {
					echo '<img class="mtal-customer-reviews__image" src="' . esc_url( $review_card['image_url'] ) . '" alt="' . esc_attr( $review_card['suite_title'] ) . '" loading="lazy" />';
				}
				echo '<div class="mtal-customer-reviews__card-content">';
				echo '<h4>' . esc_html( $review_card['suite_title'] ) . '</h4>';
				echo '<p class="mtal-customer-reviews__meta">شماره رزرو: #' . esc_html( $order->get_order_number() ) . '</p>';
				echo '<p class="mtal-customer-reviews__meta">تاریخ اقامت: ' . esc_html( $review_card['check_in'] ) . ' تا ' . esc_html( $review_card['check_out'] ) . '</p>';
				echo '<span class="mtal-customer-reviews__status">' . esc_html( $review_card['badge'] ) . '</span>';
				echo '<p class="mtal-customer-reviews__description">' . esc_html( $review_card['description'] ) . '</p>';
				if ( '' !== $review_card['review_content'] || '' !== $review_card['review_title'] ) {
					echo '<section class="mtal-customer-reviews__review-copy">';
					if ( '' !== $review_card['review_title'] ) {
						echo '<h5 class="mtal-customer-reviews__review-title">' . esc_html( $review_card['review_title'] ) . '</h5>';
					} else {
						echo '<h5 class="mtal-customer-reviews__review-title mtal-customer-reviews__review-title--empty" aria-hidden="true"></h5>';
					}
					echo '<button type="button" class="mtal-customer-reviews__read-button" data-mtal-customer-review-read data-reader-title="' . esc_attr( $review_card['review_title'] ? $review_card['review_title'] : 'متن کامل نظر' ) . '" data-reader-content="' . esc_attr( $review_card['review_content'] ) . '"><span>' . esc_html( $review_card['review_content'] ) . '</span><span class="mtal-customer-reviews__read-more">مشاهده متن کامل</span></button></section>';
				}
				if ( ! empty( $review_card['manager_response'] ) ) {
					$response = $review_card['manager_response'];
					echo '<section class="mtal-customer-reviews__manager-response"><div class="mtal-customer-reviews__manager-identity">' . wp_kses_post( $response['manager_avatar'] ) . '<strong>' . esc_html( $response['manager_name'] ) . '</strong></div><h5>پاسخ مدیر اقامتگاه</h5>';
					if ( '' !== $response['title'] ) {
						echo '<h6>' . esc_html( $response['title'] ) . '</h6>';
					}
					echo '<p>' . nl2br( esc_html( $response['content'] ) ) . '</p></section>';
				}
				if ( '' !== $review_card['rejection_reason'] ) {
					echo '<section class="mtal-customer-reviews__rejection-reason"><h5>دلیل رد نظر</h5><button type="button" class="mtal-customer-reviews__read-button" data-mtal-customer-review-read data-reader-title="دلیل رد نظر" data-reader-content="' . esc_attr( $review_card['rejection_reason'] ) . '"><span>' . esc_html( $review_card['rejection_reason'] ) . '</span><span class="mtal-customer-reviews__read-more">مشاهده دلیل کامل</span></button><p class="mtal-customer-reviews__support-hint">اگر این توضیح برایتان روشن نیست، از دکمه «پشتیبانی» در هدر ثابت پنل پیگیری کنید.</p></section>';
				}
				if ( ! empty( $review_card['can_edit'] ) ) {
					echo '<a class="mtal-customer-reviews__button ' . esc_attr( $review_card['button_class'] ) . '" href="' . esc_url( self::get_review_form_url( $order->get_id() ) ) . '">' . esc_html( $review_card['button_label'] ) . '</a>';
				}
				echo '</div></article>';
			}
			echo '</div>';
		} else {
			echo '<p>در حال حاضر نقد و بررسی ثبت‌شده یا اقامت واجد شرایطی برای ثبت نظر وجود ندارد.</p>';
		}


		echo '<div class="mtal-customer-reviews__reader" data-mtal-customer-review-reader hidden aria-hidden="true"><button type="button" class="mtal-customer-reviews__reader-backdrop" data-reader-close aria-label="بستن پنجره"></button><section class="mtal-customer-reviews__reader-dialog" role="dialog" aria-modal="true" aria-labelledby="mtal-customer-reviews-reader-title" tabindex="-1"><button type="button" class="mtal-customer-reviews__reader-close" data-reader-close aria-label="بستن">×</button><h3 id="mtal-customer-reviews-reader-title" data-reader-heading></h3><div class="mtal-customer-reviews__reader-body" data-reader-body></div></section></div>';
		echo '<script>(function(){var root=document.querySelector("[data-mtal-customer-review-reader]");if(!root||root.dataset.ready==="1")return;root.dataset.ready="1";var focus=null;function close(){root.hidden=true;root.setAttribute("aria-hidden","true");document.body.classList.remove("mtal-customer-reviews-reader-open");if(focus&&focus.focus)focus.focus()}document.addEventListener("click",function(e){var trigger=e.target.closest("[data-mtal-customer-review-read]");if(trigger){focus=document.activeElement;root.querySelector("[data-reader-heading]").textContent=trigger.getAttribute("data-reader-title")||"متن کامل";root.querySelector("[data-reader-body]").textContent=trigger.getAttribute("data-reader-content")||"";root.hidden=false;root.setAttribute("aria-hidden","false");document.body.classList.add("mtal-customer-reviews-reader-open");root.querySelector(".mtal-customer-reviews__reader-dialog").focus();return}if(e.target.closest("[data-reader-close]"))close()});document.addEventListener("keydown",function(e){if(!root.hidden&&e.key==="Escape")close()})})();</script>';

		if ( $total_pages > 1 ) {
			$base_url = self::get_review_form_url( 0 );
			$visible_pages = array();
			if ( $total_pages <= 5 ) {
				$visible_pages = range( 1, $total_pages );
			} else {
				$visible_pages = array( 1 );
				for ( $i = max( 2, $page - 1 ); $i <= min( $total_pages - 1, $page + 1 ); $i++ ) {
					$visible_pages[] = $i;
				}
				$visible_pages[] = $total_pages;
			}

			echo '<nav class="woocommerce-pagination mtal-customer-reviews__pagination" aria-label="صفحه‌بندی نظرات من">';
			if ( 1 < $page ) {
				echo '<a class="mtal-pagination__control" href="' . esc_url( add_query_arg( 'reviews_page', 1, $base_url ) ) . '" aria-label="رفتن به صفحه ابتدا">ابتدا</a>';
				echo '<a class="mtal-pagination__control" href="' . esc_url( add_query_arg( 'reviews_page', $page - 1, $base_url ) ) . '" aria-label="رفتن به صفحه قبلی">قبلی</a>';
			} else {
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">ابتدا</span>';
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">قبلی</span>';
			}

			$previous_page = 0;
			foreach ( $visible_pages as $visible_page ) {
				if ( $previous_page && $visible_page - $previous_page > 1 ) {
					echo '<span class="mtal-pagination__ellipsis" aria-hidden="true">…</span>';
				}
				if ( $visible_page === $page ) {
					echo '<span class="mtal-pagination__number is-current" aria-current="page">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $visible_page ) ) . '</span>';
				} else {
					echo '<a class="mtal-pagination__number" href="' . esc_url( add_query_arg( 'reviews_page', $visible_page, $base_url ) ) . '" aria-label="رفتن به صفحه ' . esc_attr( MTAL_Persian_Calendar::format_number_persian( $visible_page ) ) . '">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $visible_page ) ) . '</a>';
				}
				$previous_page = $visible_page;
			}

			if ( $page < $total_pages ) {
				echo '<a class="mtal-pagination__control" href="' . esc_url( add_query_arg( 'reviews_page', $page + 1, $base_url ) ) . '" aria-label="رفتن به صفحه بعدی">بعدی</a>';
				echo '<a class="mtal-pagination__control" href="' . esc_url( add_query_arg( 'reviews_page', $total_pages, $base_url ) ) . '" aria-label="رفتن به صفحه انتها">انتها</a>';
			} else {
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">بعدی</span>';
				echo '<span class="mtal-pagination__control is-disabled" aria-disabled="true">انتها</span>';
			}
			echo '</nav>';
		}
		echo '</div>';
	}

	/**
	 * Render the dedicated form for one verified booking.
	 */
	private static function render_booking_review_form( $order_id ) {
		$order = self::get_eligible_order( $order_id );
		if ( ! $order ) {
			echo '<div class="woocommerce-error" role="alert">این رزرو واجد شرایط ثبت یا ویرایش نظر نیست.</div>';
			echo '<p><a href="' . esc_url( self::get_review_form_url( 0 ) ) . '">بازگشت به نظرات من</a></p>';
			return;
		}
		$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
		$suite = class_exists( 'MTAL_Suite_Display_Resolver' ) ? MTAL_Suite_Display_Resolver::get_data( $suite_id ) : false;
		$suite_title = is_array( $suite ) && ! empty( $suite['title'] ) ? $suite['title'] : 'سوئیت #' . $suite_id;
		$suite_image = is_array( $suite ) && ! empty( $suite['image_url'] ) ? $suite['image_url'] : '';
		if ( '' === $suite_image && function_exists( 'wc_placeholder_img_src' ) ) {
			$suite_image = wc_placeholder_img_src( 'woocommerce_thumbnail' );
		}
		$suite_url = is_array( $suite ) && ! empty( $suite['permalink'] ) ? $suite['permalink'] : '';
		$review_id = self::get_review_id_for_order( $order_id );
		$review = $review_id ? get_comment( $review_id ) : null;
		if ( $review && (
			self::COMMENT_TYPE !== $review->comment_type ||
			absint( $review->user_id ) !== get_current_user_id() ||
			absint( get_comment_meta( $review_id, self::META_ORDER_ID, true ) ) !== absint( $order_id ) ||
			absint( get_comment_meta( $review_id, self::META_SUITE_ID, true ) ) !== $suite_id ||
			absint( $review->comment_post_ID ) !== $suite_id ||
			in_array( $review->comment_approved, array( 'spam', 'trash' ), true )
		) ) {
			echo '<div class="woocommerce-error" role="alert">ارتباط این نظر با حساب کاربری و رزرو تأیید نشد.</div>';
			return;
		}
		if ( ! $review && absint( $order->get_meta( self::ORDER_REVIEW_META ) ) ) {
			echo '<div class="woocommerce-error" role="alert">برای این رزرو سابقه ثبت نظر وجود دارد و امکان ثبت دوباره فراهم نیست.</div>';
			return;
		}
		$pending_revision = $review ? get_comment_meta( $review_id, '_mtal_review_pending_revision', true ) : array();
		$values = is_array( $pending_revision ) ? $pending_revision : array();
		$ratings = isset( $values['ratings'] ) && is_array( $values['ratings'] )
			? $values['ratings']
			: ( $review ? get_comment_meta( $review_id, self::META_RATINGS, true ) : array() );
		$title = isset( $values['title'] ) ? (string) $values['title'] : ( $review ? (string) get_comment_meta( $review_id, '_mtal_review_title', true ) : '' );
		$content = isset( $values['content'] ) ? (string) $values['content'] : ( $review ? (string) $review->comment_content : '' );
		$is_edit = $review instanceof WP_Comment;
		$action = $is_edit ? 'mtal_update_suite_review' : 'mtal_submit_suite_review';

		echo '<style>
			.mtal-customer-reviews__form{margin:18px 0;padding:20px;border:1px solid #D2DDBF;border-radius:12px}
			.mtal-customer-reviews__form .mtal-review-back{display:inline-flex;align-items:center;justify-content:center;margin:0 0 18px;padding:9px 16px;border:1px solid #D2DDBF;border-radius:8px;background:#D2DDBF;color:#637426;text-decoration:none!important;font-weight:600;transition:background .15s ease,color .15s ease}
			.mtal-customer-reviews__form .mtal-review-back:hover{background:#C1D1A9;color:#526120}
			.mtal-customer-reviews__form .mtal-review-back:focus-visible{outline:2px solid #637426;outline-offset:3px}
			.mtal-customer-reviews__suite-summary{display:flex;align-items:center;gap:18px;margin:0 0 18px}
			.mtal-customer-reviews__suite-image{display:block;flex:0 0 132px;width:132px;height:112px;object-fit:cover;border-radius:10px;background:#F3F6EC}
			.mtal-customer-reviews__suite-info{min-width:0}
			.mtal-customer-reviews__suite-info h3{margin:0 0 8px}
			.mtal-customer-reviews__suite-info p{margin:5px 0;line-height:1.8}
			.mtal-customer-reviews__suite-info a{color:#637426;text-decoration:underline;text-underline-offset:3px}
			.mtal-customer-reviews__form .mtal-review-guidance{margin:12px 0 20px;line-height:1.9}
			.mtal-customer-reviews__form .mtal-review-title-row{display:flex;align-items:center;gap:12px;margin:0 0 20px}
			.mtal-customer-reviews__form .mtal-review-title-row label{flex:0 0 auto;margin:0;font-weight:600}
			.mtal-customer-reviews__form input[type=text]{flex:1;min-width:0;width:100%;max-width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #637426;border-radius:8px;background:#D2DDBF;color:#313A13}
			.mtal-customer-reviews__form .mtal-review-ratings{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 18px;margin:0 0 20px}
			.mtal-customer-reviews__form .mtal-review-ratings fieldset{display:grid;grid-template-columns:minmax(0,1fr);align-items:center;gap:8px;margin:0;padding:12px;border:1px solid #D2DDBF;border-radius:9px;background:#F8F9F4;min-width:0}
			.mtal-customer-reviews__form .mtal-review-ratings legend{grid-column:1;margin:0;padding:0;font-weight:600;line-height:1.7}
			.mtal-customer-reviews__form .mtal-review-rating-row{grid-column:1;display:flex;flex-direction:row;align-items:center;justify-content:space-between;gap:12px;min-width:0;direction:ltr}
			.mtal-customer-reviews__form .mtal-customer-reviews__choices{display:flex;flex:0 0 auto;flex-direction:row-reverse;align-items:center;gap:3px;direction:ltr;white-space:nowrap}
			.mtal-customer-reviews__form .mtal-customer-reviews__choices label{position:relative;display:inline-flex;align-items:center;justify-content:center;cursor:pointer}
			.mtal-customer-reviews__form .mtal-customer-reviews__choices input[type=radio]{position:absolute;width:1px;height:1px;margin:0;opacity:0}
			.mtal-customer-reviews__form .mtal-review-star{display:inline-block;color:#CBCBCB;font-size:25px;line-height:1;transition:color .12s ease,transform .12s ease}
			.mtal-customer-reviews__form .mtal-customer-reviews__choices label:has(input:checked) .mtal-review-star,.mtal-customer-reviews__form .mtal-customer-reviews__choices label:has(input:checked) ~ label .mtal-review-star{color:#637426}
			.mtal-customer-reviews__form .mtal-review-rating-feedback{display:block;flex:1;min-width:0;margin:0;color:#526120;font-size:12px;line-height:1.8;text-align:right;direction:rtl}
			@media (hover:hover) and (pointer:fine){
				.mtal-customer-reviews__form .mtal-customer-reviews__choices label:hover .mtal-review-star,.mtal-customer-reviews__form .mtal-customer-reviews__choices label:hover ~ label .mtal-review-star{color:#526120}
				.mtal-customer-reviews__form .mtal-customer-reviews__choices label:hover .mtal-review-star{transform:scale(1.08)}
			}
			.mtal-customer-reviews__form .mtal-customer-reviews__choices label:has(input:focus-visible) .mtal-review-star,.mtal-customer-reviews__form .mtal-customer-reviews__choices label:has(input:focus-visible) ~ label .mtal-review-star{color:#526120}
			.mtal-customer-reviews__form .mtal-customer-reviews__choices input:focus-visible + .mtal-review-star{outline:2px solid #637426;outline-offset:3px;border-radius:3px}
			.mtal-customer-reviews__form .mtal-review-sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
			.mtal-customer-reviews__form .mtal-review-ratings fieldset:last-child{grid-column:1/-1;width:50%;justify-self:center}
			.mtal-customer-reviews__form .mtal-review-content-row{margin:0 0 18px}
			.mtal-customer-reviews__form .mtal-review-content-row label{display:block;margin:0 0 8px;font-weight:600}
			.mtal-customer-reviews__form textarea{display:block;width:100%;max-width:100%;min-height:130px;box-sizing:border-box;padding:12px;border:1px solid #637426;border-radius:8px;background:#D2DDBF;color:#313A13}
			.mtal-customer-reviews__form .mtal-review-submit-row{text-align:left;margin:0}
			.mtal-customer-reviews__form .mtal-review-submit{padding:11px 22px;border:1px solid #637426;border-radius:8px;background:#637426;color:#D2DDBF;font-weight:600;cursor:pointer;transition:filter .15s ease}
			.mtal-customer-reviews__form .mtal-review-submit:hover{filter:brightness(.92)}
			.mtal-customer-reviews__form .mtal-review-submit:focus-visible{outline:2px solid #637426;outline-offset:3px}
			@media(max-width:767px){
				.mtal-customer-reviews__suite-summary{flex-direction:column;align-items:stretch}
				.mtal-customer-reviews__suite-image{width:100%;height:190px;flex-basis:auto}
				.mtal-customer-reviews__form .mtal-review-ratings{grid-template-columns:minmax(0,1fr)}
				.mtal-customer-reviews__form .mtal-review-ratings fieldset:last-child{grid-column:1;width:100%}
				.mtal-customer-reviews__form .mtal-customer-reviews__choices{gap:4px}
				.mtal-customer-reviews__form .mtal-customer-reviews__choices label{min-width:40px;min-height:44px}
				.mtal-customer-reviews__form .mtal-review-rating-row{flex-direction:column;justify-content:center;gap:2px}
				.mtal-customer-reviews__form .mtal-review-rating-feedback{flex:0 0 auto;margin:2px 0 0;text-align:center}
			}
		</style>';
		echo '<div class="mtal-customer-reviews__form">';
		echo '<a class="mtal-review-back" href="' . esc_url( self::get_review_form_url( 0 ) ) . '">بازگشت به فهرست نظرات من</a>';
		echo '<div class="mtal-customer-reviews__suite-summary">';
		if ( '' !== $suite_image ) {
			echo '<img class="mtal-customer-reviews__suite-image" src="' . esc_url( $suite_image ) . '" alt="' . esc_attr( $suite_title ) . '" loading="lazy" />';
		}
		echo '<div class="mtal-customer-reviews__suite-info">';
		echo '<h3>' . ( $is_edit ? 'ویرایش نظر' : 'ثبت نظر' ) . ' برای ';
		if ( '' !== $suite_url ) {
			echo '<a href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $suite_title ) . '</a>';
		} else {
			echo esc_html( $suite_title );
		}
		echo '</h3>';
		echo '<p>شماره رزرو: #' . esc_html( $order->get_order_number() ) . '</p>';
		echo '<p>تاریخ اقامت: ' . esc_html( (string) $order->get_meta( '_mtal_booking_check_in' ) ) . ' تا ' . esc_html( (string) $order->get_meta( '_mtal_booking_check_out' ) ) . '</p>';
		echo '</div></div>';
		if ( isset( $_GET['mtal_review_submitted'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_review_submitted'] ) ) ) {
			echo '<div class="woocommerce-message" role="alert">نظر شما با موفقیت ثبت شد و در انتظار بررسی مدیریت است.</div>';
		}
		if ( isset( $_GET['mtal_review_updated'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mtal_review_updated'] ) ) ) {
			echo '<div class="woocommerce-message" role="alert">ویرایش شما برای بررسی مدیریت ارسال شد.</div>';
		}
		echo '<p class="mtal-review-guidance">به همه معیارهای امتیازدهی پاسخ دهید. نظر شما پس از بررسی مدیریت منتشر خواهد شد.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		if ( $is_edit ) {
			echo '<input type="hidden" name="comment_id" value="' . esc_attr( $review_id ) . '" />';
			wp_nonce_field( 'mtal_update_suite_review_' . $review_id, 'mtal_review_edit_nonce' );
		} else {
			echo '<input type="hidden" name="order_id" value="' . esc_attr( $order_id ) . '" />';
			wp_nonce_field( 'mtal_submit_suite_review', 'mtal_review_nonce' );
		}
		echo '<p class="mtal-review-title-row"><label for="mtal-review-title-' . esc_attr( $order_id ) . '">عنوان نظر (اختیاری)</label><input id="mtal-review-title-' . esc_attr( $order_id ) . '" type="text" name="review_title" maxlength="120" value="' . esc_attr( $title ) . '" /></p>';
		echo '<div class="mtal-review-ratings">';
		foreach ( self::rating_criteria() as $key => $label ) {
			$current_rating = isset( $ratings[ $key ] ) ? absint( $ratings[ $key ] ) : 0;
			echo '<fieldset><legend>' . esc_html( $label ) . ' <span aria-hidden="true">*</span></legend><div class="mtal-review-rating-row"><div class="mtal-customer-reviews__choices">';
			for ( $rating = 5; $rating >= 1; $rating-- ) {
				echo '<label><input type="radio" name="ratings[' . esc_attr( $key ) . ']" value="' . esc_attr( $rating ) . '"' . checked( $current_rating, $rating, false ) . ' required /><span class="mtal-review-star" aria-hidden="true">&#9733;</span><span class="mtal-review-sr-only">' . esc_html( $rating ) . ' از ۵ ستاره</span></label>';
			}
			echo '</div><p class="mtal-review-rating-feedback" aria-live="polite" aria-atomic="true">۱ = خیلی ضعیف | ۵ = عالی</p></div></fieldset>';
		}
		echo '</div>';
		echo '<p class="mtal-review-content-row"><label for="mtal-review-content-' . esc_attr( $order_id ) . '">متن نقد و بررسی <span aria-hidden="true">*</span></label><textarea id="mtal-review-content-' . esc_attr( $order_id ) . '" name="review_content" minlength="10" maxlength="5000" required>' . esc_textarea( $content ) . '</textarea></p>';
		echo '<p class="mtal-review-submit-row"><button type="submit" class="mtal-review-submit">' . ( $is_edit ? 'ذخیره و ارسال ویرایش برای بررسی' : 'ثبت و ارسال نظر' ) . '</button></p>';
		echo '</form></div>';
		echo '<script>(function(){var root=document.querySelector(".mtal-customer-reviews__form");if(!root){return;}var descriptions={"1":"۱ از ۵ — خیلی ضعیف","2":"۲ از ۵ — ضعیف","3":"۳ از ۵ — متوسط","4":"۴ از ۵ — خوب","5":"۵ از ۵ — عالی"};root.querySelectorAll(".mtal-review-ratings fieldset").forEach(function(fieldset){var feedback=fieldset.querySelector(".mtal-review-rating-feedback");var updateFeedback=function(){var selected=fieldset.querySelector("input[type=radio]:checked");feedback.textContent=selected?"انتخاب شما: "+descriptions[selected.value]:"۱ = خیلی ضعیف | ۵ = عالی";};updateFeedback();fieldset.addEventListener("change",function(event){if(event.target.matches("input[type=radio]")){fieldset.querySelectorAll("input[type=radio]").forEach(function(radio){radio.setCustomValidity("");});updateFeedback();}});});root.addEventListener("invalid",function(event){var field=event.target;if(field.matches(".mtal-review-ratings input[type=radio]")){field.setCustomValidity("لطفاً برای این معیار یک امتیاز انتخاب کنید.");}else if(field.matches("textarea[name=review_content]")){if(!field.value.trim()){field.setCustomValidity("لطفاً متن نقد و بررسی را وارد کنید.");}else if(field.value.length<10){field.setCustomValidity("متن نقد و بررسی باید حداقل ۱۰ نویسه باشد.");}}},true);var reviewContent=root.querySelector("textarea[name=review_content]");if(reviewContent){reviewContent.addEventListener("input",function(){reviewContent.setCustomValidity("");});}})();</script>';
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
		$display_data = $suite_valid && class_exists( 'MTAL_Suite_Display_Resolver' ) ? MTAL_Suite_Display_Resolver::get_data( $suite_id ) : false;
		$suite_published = $suite_post && 'publish' === $suite_post->post_status;
		$public_available = is_array( $display_data ) && ! empty( $display_data['is_published'] );
		$add_check( 'انتشار سوئیت', $suite_published, 'وضعیت سوئیت: ' . ( $suite_post ? $suite_post->post_status : 'یافت نشد' ) );
		$add_check( 'دسترسی صفحه عمومی', $public_available, 'وضعیت منبع: ' . ( is_array( $display_data ) ? $display_data['source_status'] : 'اطلاعات نمایش موجود نیست' ) );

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
		$suite_public = class_exists( 'MTAL_Suite_Display_Resolver' ) && MTAL_Suite_Display_Resolver::is_published( $suite_id );
		if ( ! $suite_post || 'publish' !== $suite_post->post_status || ! $suite_public ) {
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
	 * Return the manager's public response only when a response exists.
	 * The caller controls visibility by querying approved reviews or verifying ownership.
	 *
	 * @param int $comment_id Review comment ID.
	 * @return array|null
	 */
	public static function get_manager_response_data( $comment_id ) {
		$response = get_comment_meta( absint( $comment_id ), '_mtal_manager_review_response', true );
		if ( ! is_array( $response ) || empty( $response['content'] ) ) {
			return null;
		}
		$manager_id = isset( $response['manager_user_id'] ) ? absint( $response['manager_user_id'] ) : 0;
		$manager_name = isset( $response['manager_display_name'] ) ? (string) $response['manager_display_name'] : '';
		if ( '' === $manager_name && $manager_id ) {
			$manager = get_userdata( $manager_id );
			$manager_name = $manager ? $manager->display_name : '';
		}
		return array(
			'title' => isset( $response['title'] ) ? (string) $response['title'] : '',
			'content' => (string) $response['content'],
			'manager_name' => $manager_name,
			'manager_avatar' => wp_kses_post( get_avatar( $manager_id, 40, '', $manager_name, array( 'class' => 'mtal-manager-review-response__avatar', 'loading' => 'lazy' ) ) ),
		);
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

		$redirect = self::get_review_form_url( $order_id );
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
		$average = round( array_sum( $ratings ) / count( $ratings ), 2 );
		if ( '1' === (string) $review->comment_approved ) {
			// Keep the published version public while the proposed revision is moderated.
			update_comment_meta( $comment_id, '_mtal_review_pending_revision', array(
				'changed_at' => current_time( 'mysql' ),
				'changed_by' => get_current_user_id(),
				'title'      => $title,
				'content'    => $body,
				'ratings'    => $ratings,
				'average'    => $average,
			) );
			delete_comment_meta( $comment_id, '_mtal_review_revision_rejected' );
		} else {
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
			if ( is_wp_error( $updated ) || false === $updated ) {
				delete_option( $lock_key );
				wp_die( esc_html__( 'ذخیره ویرایش انجام نشد. لطفاً دوباره تلاش کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
			}
			update_comment_meta( $comment_id, '_mtal_review_history', $history );
			update_comment_meta( $comment_id, self::META_RATINGS, $ratings );
			update_comment_meta( $comment_id, self::META_AVERAGE, $average );
			delete_comment_meta( $comment_id, '_mtal_review_rejected' );
			delete_comment_meta( $comment_id, '_mtal_review_pending_revision' );
		}
		if ( '1' !== (string) $review->comment_approved ) {
			if ( '' === $title ) {
				delete_comment_meta( $comment_id, '_mtal_review_title' );
			} else {
				update_comment_meta( $comment_id, '_mtal_review_title', $title );
			}
			delete_comment_meta( $comment_id, '_mtal_review_revision_rejected' );
		}
		delete_option( $lock_key );
		$url = self::get_review_form_url( $order_id );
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
		return $suite_post && 'publish' === $suite_post->post_status
			&& class_exists( 'MTAL_Suite_Display_Resolver' )
			&& MTAL_Suite_Display_Resolver::is_published( $suite_id );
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
				'manager_response' => self::get_manager_response_data( $comment->comment_ID ),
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
				'manager_response' => self::get_manager_response_data( $comment->comment_ID ),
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
				MTAL_Persian_Calendar::format_number_persian( (float) $summary['average'], 2 ),
				MTAL_Persian_Calendar::format_number_persian( absint( $summary['count'] ) )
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
