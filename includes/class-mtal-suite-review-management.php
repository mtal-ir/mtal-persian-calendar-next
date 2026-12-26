<?php
/**
 * Moderation screens for verified MTAL suite reviews.
 *
 * Site administrators can moderate from wp-admin and WooCommerce My Account.
 * Accommodation managers can moderate only assigned suites from My Account.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Suite_Review_Management {

	const ENDPOINT = 'mtal-suite-review-management';
	const REJECTED_META = '_mtal_review_rejected';
	const REJECTION_REASON_META = '_mtal_review_rejection_reason';
	const MANAGER_RESPONSE_META = '_mtal_manager_review_response';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_endpoint' ), 5 );
		add_action( 'init', array( __CLASS__, 'maybe_flush_endpoint' ), 99 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_account_menu_item' ), 42 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render_account_endpoint' ) );
		add_action( 'template_redirect', array( __CLASS__, 'protect_account_endpoint' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
		add_action( 'admin_post_mtal_moderate_suite_review', array( __CLASS__, 'handle_moderation' ) );
		add_action( 'admin_post_mtal_save_suite_review_response', array( __CLASS__, 'handle_save_response' ) );
		add_action( 'admin_post_mtal_update_suite_review_rejection_reason', array( __CLASS__, 'handle_update_rejection_reason' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_management_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_management_assets' ) );
	}

	public static function register_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function maybe_flush_endpoint() {
		if ( '1' === get_option( 'mtal_suite_review_management_rewrite_version' ) ) {
			return;
		}
		self::register_endpoint();
		flush_rewrite_rules( false );
		update_option( 'mtal_suite_review_management_rewrite_version', '1', false );
	}

	private static function is_accommodation_manager() {
		$user = wp_get_current_user();
		$role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		return $user && $user->exists() && in_array( $role, (array) $user->roles, true );
	}

	private static function can_open_management() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( ! self::is_accommodation_manager() || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return false;
		}
		return ! empty( MTAL_Suite_Registry::get_assigned_suite_ids( get_current_user_id() ) );
	}

	/**
	 * Reject direct requests to the account moderation endpoint without an assigned suite.
	 */
	public static function protect_account_endpoint() {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ENDPOINT ) && ! self::can_open_management() ) {
			wp_die(
				esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ),
				esc_html__( 'دسترسی غیرمجاز', 'mtal-persian-calendar' ),
				array( 'response' => 403 )
			);
		}
	}

	public static function add_account_menu_item( $items ) {
		if ( ! is_user_logged_in() || ! self::can_open_management() ) {
			return $items;
		}
		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );
		$items[ self::ENDPOINT ] = 'مدیریت نظرات';
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	public static function register_admin_page() {
		if ( ! self::can_open_management() ) {
			return;
		}
		add_submenu_page(
			'mtal-booking',
			'مدیریت نظرات سوئیت‌ها',
			'مدیریت نظرات',
			'read',
			'mtal-suite-review-management',
			array( __CLASS__, 'render_admin_page' )
		);
	}

	public static function render_admin_page() {
		if ( ! self::can_open_management() ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>مدیریت نظرات سوئیت‌ها</h1>';
		self::render_review_list( true );
		echo '</div>';
	}

	public static function render_account_endpoint() {
		if ( ! is_user_logged_in() || ! self::can_open_management() ) {
			wp_die(
				esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ),
				esc_html__( 'دسترسی غیرمجاز', 'mtal-persian-calendar' ),
				array( 'response' => 403 )
			);
		}
		echo '<div class="mtal-suite-review-management"><h3>مدیریت نظرات</h3>';
		self::render_review_list( false );
		echo '</div>';
	}

	public static function enqueue_management_assets( $hook = '' ) {
		// Custom MTAL endpoints are registered with WordPress rewrite rules;
		// WooCommerce's endpoint detector may not recognize them unless they
		// are also added to its internal endpoint query-var registry.
		$is_account_endpoint = function_exists( 'is_account_page' )
			&& is_account_page()
			&& false !== get_query_var( self::ENDPOINT, false );
		$is_admin_page = is_admin() && ( false !== strpos( (string) $hook, 'mtal-suite-review-management' ) || ( isset( $_GET['page'], $_GET['mtal_section_tab'] ) && 'mtal-section-suites' === sanitize_key( wp_unslash( $_GET['page'] ) ) && 'reviews' === sanitize_key( wp_unslash( $_GET['mtal_section_tab'] ) ) ) );
		if ( ! $is_account_endpoint && ! $is_admin_page ) {
			return;
		}

		$css_path = MTAL_PC_PATH . 'assets/css/mtal-suite-review-management.css';
		$js_path  = MTAL_PC_PATH . 'assets/js/mtal-suite-review-management.js';
		wp_enqueue_style( 'mtal-suite-review-management', MTAL_PC_URL . 'assets/css/mtal-suite-review-management.css', array(), file_exists( $css_path ) ? (string) filemtime( $css_path ) : MTAL_PC_VERSION );
		wp_enqueue_script( 'mtal-suite-review-management', MTAL_PC_URL . 'assets/js/mtal-suite-review-management.js', array(), file_exists( $js_path ) ? (string) filemtime( $js_path ) : MTAL_PC_VERSION, true );
	}

	private static function get_scope_suite_ids() {
		if ( current_user_can( 'manage_options' ) ) {
			return null;
		}
		if ( ! self::is_accommodation_manager() || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return array();
		}
		return MTAL_Suite_Registry::get_assigned_suite_ids( get_current_user_id() );
	}

	private static function get_review_query( $page, $count = false ) {
		$args = array(
			'type'    => MTAL_Suite_Reviews::COMMENT_TYPE,
			'number'  => 0,
			'fields'  => 'all',
			'orderby' => 'comment_date',
			'order'   => 'DESC',
		);
		$suite_ids = self::get_scope_suite_ids();
		if ( is_array( $suite_ids ) ) {
			if ( empty( $suite_ids ) ) {
				return $count ? 0 : array();
			}
			$args['meta_query'] = array(
				array(
					'key'     => MTAL_Suite_Reviews::META_SUITE_ID,
					'value'   => array_map( 'absint', $suite_ids ),
					'compare' => 'IN',
					'type'    => 'NUMERIC',
				),
			);
		}

		// Validate the full actionable set before counting and slicing.
		// Filtering after pagination can produce short pages and hide controls.
		$reviews = array_merge(
			get_comments( array_merge( $args, array( 'status' => 'approve' ) ) ),
			get_comments( array_merge( $args, array( 'status' => 'hold' ) ) )
		);
		$reviews = array_values(
			array_filter(
				$reviews,
				static function ( $review ) {
					if ( ! $review instanceof WP_Comment || in_array( $review->comment_approved, array( 'spam', 'trash' ), true ) ) {
						return false;
					}
				$suite_id = absint( get_comment_meta( $review->comment_ID, MTAL_Suite_Reviews::META_SUITE_ID, true ) );
				return $suite_id > 0
					&& absint( $review->comment_post_ID ) === $suite_id
					&& MTAL_Suite_Reviews::can_manage_suite_reviews( $suite_id );
				}
			)
		);

		usort(
			$reviews,
			static function ( $a, $b ) {
				return strcmp( $b->comment_date_gmt, $a->comment_date_gmt );
			}
		);

		if ( $count ) {
			return count( $reviews );
		}

		$offset = ( max( 1, absint( $page ) ) - 1 ) * 12;
		return array_slice( $reviews, $offset, 12 );
	}

	private static function render_review_list( $admin_screen ) {
		if ( ! class_exists( 'MTAL_Suite_Reviews' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			echo '<p>بخش نقد و بررسی در دسترس نیست.</p>';
			return;
		}

		$page = isset( $_GET['review_page'] ) ? max( 1, absint( $_GET['review_page'] ) ) : 1;
		$total = (int) self::get_review_query( 1, true );
		$total_pages = max( 1, (int) ceil( $total / 12 ) );
		$page = min( $page, $total_pages );
		$reviews = self::get_review_query( $page, false );
		if ( isset( $_GET['mtal_moderation_result'] ) ) {
			$result = sanitize_key( wp_unslash( $_GET['mtal_moderation_result'] ) );
			if ( 'approved' === $result ) {
				echo '<div class="' . ( $admin_screen ? 'notice notice-success' : 'woocommerce-message' ) . '"><p>نظر با موفقیت تأیید و منتشر شد.</p></div>';
			} elseif ( 'rejected' === $result ) {
				echo '<div class="' . ( $admin_screen ? 'notice notice-info' : 'woocommerce-info' ) . '"><p>نظر رد شد و از نمایش عمومی خارج شد؛ نویسنده می‌تواند آن را ویرایش و دوباره ارسال کند.</p></div>';
			} elseif ( 'approved_revision' === $result ) {
				echo '<div class="' . ( $admin_screen ? 'notice notice-success' : 'woocommerce-message' ) . '"><p>نسخه ویرایش‌شده تأیید و جایگزین نظر منتشرشده قبلی شد.</p></div>';
			} elseif ( 'revision_rejected' === $result ) {
				echo '<div class="' . ( $admin_screen ? 'notice notice-info' : 'woocommerce-info' ) . '"><p>نسخه ویرایش‌شده رد شد؛ نسخه منتشرشده قبلی همچنان در سایت باقی ماند.</p></div>';
			} elseif ( 'response_saved' === $result ) {
				echo '<div class="' . ( $admin_screen ? 'notice notice-success' : 'woocommerce-message' ) . '"><p>پاسخ مدیر با موفقیت ذخیره شد.</p></div>';
			} elseif ( 'rejection_reason_updated' === $result ) {
				echo '<div class="' . ( $admin_screen ? 'notice notice-success' : 'woocommerce-message' ) . '"><p>دلیل رد با موفقیت به‌روزرسانی شد.</p></div>';
			}
		}
		if ( empty( $reviews ) ) {
			echo '<p>نظری برای بررسی وجود ندارد.</p>';
			return;
		}

		$base_url = $admin_screen
			? admin_url( 'admin.php?page=mtal-suite-review-management' )
			: wc_get_account_endpoint_url( self::ENDPOINT );

		echo '<div class="mtal-review-moderation-grid">';
		foreach ( $reviews as $review ) {
			$suite_id = absint( get_comment_meta( $review->comment_ID, MTAL_Suite_Reviews::META_SUITE_ID, true ) );
			if ( absint( $review->comment_post_ID ) !== $suite_id || ! MTAL_Suite_Reviews::can_manage_suite_reviews( $suite_id ) ) {
				continue;
			}
			if ( in_array( $review->comment_approved, array( 'spam', 'trash' ), true ) ) {
				continue;
			}
			$suite = MTAL_Suite_Registry::get_display_data( $suite_id );
			$suite_title = is_array( $suite ) && ! empty( $suite['title'] ) ? $suite['title'] : 'سوئیت #' . $suite_id;
			$rejected = '1' === (string) get_comment_meta( $review->comment_ID, self::REJECTED_META, true );
			$revision_rejected = '1' === (string) get_comment_meta( $review->comment_ID, '_mtal_review_revision_rejected', true );
			$pending_revision = get_comment_meta( $review->comment_ID, '_mtal_review_pending_revision', true );
			$has_pending_revision = is_array( $pending_revision ) && isset( $pending_revision['content'] );
			$status = $has_pending_revision
				? 'ویرایش پیشنهادی در انتظار بررسی؛ نسخه منتشرشده فعلی فعال است'
				: ( $rejected ? 'رد شده' : ( $revision_rejected ? 'ویرایش پیشنهادی رد شده؛ نسخه قبلی همچنان منتشر است' : ( '1' === (string) $review->comment_approved ? 'منتشرشده' : 'در انتظار بررسی' ) ) );
			$title = $has_pending_revision && isset( $pending_revision['title'] )
				? (string) $pending_revision['title']
				: (string) get_comment_meta( $review->comment_ID, '_mtal_review_title', true );
			$ratings = $has_pending_revision && isset( $pending_revision['ratings'] ) && is_array( $pending_revision['ratings'] )
				? $pending_revision['ratings']
				: get_comment_meta( $review->comment_ID, MTAL_Suite_Reviews::META_RATINGS, true );
			$display_content = $has_pending_revision ? (string) $pending_revision['content'] : (string) $review->comment_content;
			$display_average = $has_pending_revision && isset( $pending_revision['average'] )
				? $pending_revision['average']
				: get_comment_meta( $review->comment_ID, MTAL_Suite_Reviews::META_AVERAGE, true );

			echo '<article class="mtal-review-moderation-card">';
			echo '<h4>' . esc_html( $suite_title ) . '</h4>';
			echo '<div class="mtal-review-moderation-card__author">' . wp_kses_post( get_avatar( $review, 42, '', get_comment_author( $review ), array( 'class' => 'mtal-review-moderation-card__avatar', 'loading' => 'lazy' ) ) ) . '<span><strong>نویسنده:</strong> ' . esc_html( get_comment_author( $review ) ) . '</span></div>';
			echo '<p><strong>تاریخ ثبت:</strong> ' . esc_html( MTAL_Suite_Reviews::format_review_date( $review ) ) . '</p>';
			echo '<p><strong>وضعیت:</strong> ' . esc_html( $status ) . ' | <strong>میانگین:</strong> ' . esc_html( $display_average ) . ' از ۵</p>';
			echo '<section class="mtal-review-card__copy">';
			if ( '' !== $title ) {
				echo '<h5 class="mtal-review-card__title">' . esc_html( $title ) . '</h5>';
			} else {
				echo '<h5 class="mtal-review-card__title mtal-review-card__title--empty" aria-hidden="true"></h5>';
			}
			echo '<button type="button" class="mtal-review-card__excerpt" data-mtal-review-content-open data-review-title="' . esc_attr( $title ) . '" data-review-content="' . esc_attr( $display_content ) . '"><span>' . esc_html( $display_content ) . '</span><span class="mtal-review-card__more">مشاهده متن کامل</span></button></section>';
			echo '<div class="mtal-review-moderation-card__ratings">';
			foreach ( MTAL_Suite_Reviews::rating_criteria() as $key => $label ) {
				$value = isset( $ratings[ $key ] ) ? absint( $ratings[ $key ] ) : 0;
				echo '<div><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value ) . ' از ۵</div>';
			}
			echo '</div>';

			if ( $has_pending_revision ) {
				echo '<p class="description">نسخه منتشرشده قبلی تا زمان تأیید این ویرایش در سایت باقی می‌ماند.</p>';
			}

			$history = MTAL_Suite_Reviews::get_review_history( $review->comment_ID );
			if ( ! empty( $history ) ) {
				echo '<details class="mtal-review-moderation-card__history"><summary>مشاهده تاریخچه ویرایش‌ها (' . esc_html( count( $history ) ) . ')</summary>';
				foreach ( array_reverse( $history ) as $version ) {
					echo '<article><p><strong>تاریخ تغییر:</strong> ' . esc_html( isset( $version['changed_at'] ) ? $version['changed_at'] : '' ) . '</p>';
					if ( ! empty( $version['title'] ) ) {
						echo '<h5>' . esc_html( $version['title'] ) . '</h5>';
					}
					echo '<p>' . nl2br( esc_html( isset( $version['content'] ) ? $version['content'] : '' ) ) . '</p>';
					if ( ! empty( $version['ratings'] ) && is_array( $version['ratings'] ) ) {
						foreach ( MTAL_Suite_Reviews::rating_criteria() as $key => $label ) {
							$value = isset( $version['ratings'][ $key ] ) ? absint( $version['ratings'][ $key ] ) : 0;
							echo '<span>' . esc_html( $label . ': ' . $value . ' از ۵' ) . '؛ </span>';
						}
					}
					echo '</article>';
				}
				echo '</details>';
			}

			echo '<div class="mtal-review-moderation-card__actions">';
			if ( $has_pending_revision ) {
				self::render_moderation_form( $review->comment_ID, 'approve', 'تأیید و جایگزینی نسخه منتشرشده', $admin_screen );
				self::render_modal_trigger( $review->comment_ID, 'reject', 'رد ویرایش پیشنهادی' );
			} elseif ( $rejected ) {
				self::render_moderation_form( $review->comment_ID, 'approve', 'تأیید و انتشار', $admin_screen );
				self::render_modal_trigger( $review->comment_ID, 'edit_reason', 'ویرایش دلیل رد' );
			} elseif ( $revision_rejected ) {
				self::render_modal_trigger( $review->comment_ID, 'response', 'پاسخ' );
				self::render_modal_trigger( $review->comment_ID, 'edit_reason', 'ویرایش دلیل رد ویرایش' );
			} else {
				if ( '1' === (string) $review->comment_approved ) {
					$response = get_comment_meta( $review->comment_ID, self::MANAGER_RESPONSE_META, true );
					self::render_modal_trigger( $review->comment_ID, 'response', is_array( $response ) && ! empty( $response['content'] ) ? 'ویرایش پاسخ' : 'پاسخ' );
				} else {
					self::render_moderation_form( $review->comment_ID, 'approve', 'تأیید و انتشار', $admin_screen );
				}
				self::render_modal_trigger( $review->comment_ID, 'reject', 'رد نظر' );
			}
			echo '</div></article>';
		}
		echo '</div>';
		self::render_review_modal();
		self::render_review_content_modal();
		self::render_review_pagination( $page, $total_pages, $base_url, $admin_screen, $total );
	}

	private static function render_review_content_modal() {
		echo '<div class="mtal-review-content-modal" data-mtal-review-content-modal hidden aria-hidden="true"><button type="button" class="mtal-review-content-modal__backdrop" data-mtal-review-content-close aria-label="بستن پنجره"></button><section class="mtal-review-content-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="mtal-review-content-modal-title" tabindex="-1"><button type="button" class="mtal-review-content-modal__close" data-mtal-review-content-close aria-label="بستن">×</button><h3 id="mtal-review-content-modal-title" data-review-content-modal-title></h3><div class="mtal-review-content-modal__body" data-review-content-modal-body></div></section></div>';
	}

	private static function render_review_pagination( $page, $total_pages, $base_url, $admin_screen, $total ) {
		if ( $total_pages <= 1 ) return;
		$visible_pages = $total_pages <= 5 ? range( 1, $total_pages ) : array_values( array_unique( array_merge( array( 1 ), range( max( 2, $page - 1 ), min( $total_pages - 1, $page + 1 ) ), array( $total_pages ) ) ) );
		$url = static function( $target ) use ( $base_url, $admin_screen ) {
			return $admin_screen
				? add_query_arg( 'review_page', absint( $target ), $base_url )
				: add_query_arg( 'review_page', absint( $target ), $base_url );
		};
		echo '<p class="mtal-review-pagination__summary">نمایش ' . esc_html( MTAL_Persian_Calendar::format_number_persian( ( ( $page - 1 ) * 12 ) + 1 ) ) . ' تا ' . esc_html( MTAL_Persian_Calendar::format_number_persian( min( $page * 12, $total ) ) ) . ' از ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $total ) ) . ' نظر</p><nav class="mtal-review-pagination" aria-label="صفحه‌بندی مدیریت نظرات">';
		foreach ( array( array( 1, 'ابتدا' ), array( max( 1, $page - 1 ), 'قبلی' ) ) as $item ) echo 1 === $page ? '<span class="mtal-pagination__control is-disabled" aria-disabled="true">' . esc_html( $item[1] ) . '</span>' : '<a class="mtal-pagination__control" href="' . esc_url( $url( $item[0] ) ) . '">' . esc_html( $item[1] ) . '</a>';
		$previous = 0;
		foreach ( $visible_pages as $visible ) {
			if ( $previous && $visible - $previous > 1 ) echo '<span class="mtal-pagination__ellipsis" aria-hidden="true">…</span>';
			echo $visible === $page ? '<span class="mtal-pagination__number is-current" aria-current="page">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $visible ) ) . '</span>' : '<a class="mtal-pagination__number" href="' . esc_url( $url( $visible ) ) . '">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $visible ) ) . '</a>';
			$previous = $visible;
		}
		foreach ( array( array( min( $total_pages, $page + 1 ), 'بعدی' ), array( $total_pages, 'انتها' ) ) as $item ) echo $page >= $total_pages ? '<span class="mtal-pagination__control is-disabled" aria-disabled="true">' . esc_html( $item[1] ) . '</span>' : '<a class="mtal-pagination__control" href="' . esc_url( $url( $item[0] ) ) . '">' . esc_html( $item[1] ) . '</a>';
		echo '</nav>';
	}

	private static function render_modal_trigger( $comment_id, $mode, $label ) {
		$nonce_action = 'response' === $mode
			? 'mtal_save_suite_review_response_' . absint( $comment_id )
			: ( 'edit_reason' === $mode ? 'mtal_update_suite_review_rejection_reason_' . absint( $comment_id ) : 'mtal_moderate_suite_review_' . absint( $comment_id ) . '_reject' );
		$nonce = wp_create_nonce( $nonce_action );
		$response = get_comment_meta( $comment_id, self::MANAGER_RESPONSE_META, true );
		$response = is_array( $response ) ? $response : array();
		$rejection = get_comment_meta( $comment_id, self::REJECTION_REASON_META, true );
		$rejection = is_array( $rejection ) ? $rejection : array();
		$title_value = 'response' === $mode && isset( $response['title'] ) ? $response['title'] : '';
		$content_value = 'response' === $mode ? ( isset( $response['content'] ) ? $response['content'] : '' ) : ( 'edit_reason' === $mode && isset( $rejection['reason'] ) ? $rejection['reason'] : '' );
		$nonce_field = 'reject' === $mode ? 'mtal_review_moderation_nonce' : 'mtal_review_modal_nonce';
		$action = 'response' === $mode ? 'mtal_save_suite_review_response' : ( 'edit_reason' === $mode ? 'mtal_update_suite_review_rejection_reason' : 'mtal_moderate_suite_review' );
		echo '<button type="button" class="button mtal-review-action-button mtal-review-action-button--' . esc_attr( $mode ) . '" data-mtal-review-modal data-mode="' . esc_attr( $mode ) . '" data-comment-id="' . absint( $comment_id ) . '" data-nonce="' . esc_attr( $nonce ) . '" data-nonce-field="' . esc_attr( $nonce_field ) . '" data-action="' . esc_attr( $action ) . '" data-title-value="' . esc_attr( $title_value ) . '" data-content-value="' . esc_attr( $content_value ) . '">' . esc_html( $label ) . '</button>';
	}

	private static function render_review_modal() {
		echo '<div class="mtal-review-modal" data-mtal-review-modal-root hidden aria-hidden="true">';
		echo '<button type="button" class="mtal-review-modal__backdrop" data-mtal-review-modal-close aria-label="بستن پنجره"></button>';
		echo '<section class="mtal-review-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="mtal-review-modal-title" tabindex="-1">';
		echo '<button type="button" class="mtal-review-modal__close" data-mtal-review-modal-close aria-label="بستن">×</button>';
		echo '<h3 id="mtal-review-modal-title" data-modal-title>پاسخ مدیر اقامتگاه</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-mtal-review-modal-form>';
		echo '<input type="hidden" name="action" value="" data-modal-action>';
		echo '<input type="hidden" name="comment_id" value="" data-modal-comment-id>';
		echo '<input type="hidden" name="decision" value="" data-modal-decision>';
		echo '<input type="hidden" name="mtal_review_modal_nonce" value="" data-modal-nonce>';
		echo '<label class="mtal-review-modal__title-field" data-modal-title-field><span>عنوان (اختیاری)</span><input type="text" name="response_title" maxlength="160" data-modal-title-input></label>';
		echo '<label class="mtal-review-modal__content-field"><span data-modal-content-label>متن پاسخ</span><textarea name="response_content" rows="6" minlength="10" maxlength="5000" required data-modal-content-input></textarea></label>';
		echo '<div class="mtal-review-modal__actions"><button type="submit" class="button button-primary" data-modal-submit>ذخیره</button><button type="button" class="button" data-mtal-review-modal-close>انصراف</button></div>';
		echo '</form></section></div>';
	}

	private static function render_moderation_form( $comment_id, $decision, $label, $admin_screen ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mtal_moderate_suite_review" />';
		echo '<input type="hidden" name="comment_id" value="' . absint( $comment_id ) . '" />';
		echo '<input type="hidden" name="decision" value="' . esc_attr( $decision ) . '" />';
		wp_nonce_field( 'mtal_moderate_suite_review_' . absint( $comment_id ) . '_' . $decision, 'mtal_review_moderation_nonce' );
		$class = 'approve' === $decision ? 'button button-primary' : 'button';
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	private static function get_authorized_review( $comment_id ) {
		$review = get_comment( absint( $comment_id ) );
		$suite_id = $review ? absint( get_comment_meta( $review->comment_ID, MTAL_Suite_Reviews::META_SUITE_ID, true ) ) : 0;
		if ( ! $review || MTAL_Suite_Reviews::COMMENT_TYPE !== $review->comment_type || ! $suite_id || absint( $review->comment_post_ID ) !== $suite_id || ! MTAL_Suite_Reviews::can_manage_suite_reviews( $suite_id ) || in_array( $review->comment_approved, array( 'spam', 'trash' ), true ) ) {
			return false;
		}
		return $review;
	}

	private static function redirect_after_review_action( $result ) {
		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=mtal-suite-review-management' ) : wc_get_account_endpoint_url( self::ENDPOINT );
		}
		wp_safe_redirect( add_query_arg( 'mtal_moderation_result', $result, $redirect ) );
		exit;
	}

	public static function handle_save_response() {
		if ( ! is_user_logged_in() || ! self::can_open_management() ) {
			wp_die( esc_html__( 'شما اجازه پاسخ‌گویی به نظرات را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		check_admin_referer( 'mtal_save_suite_review_response_' . $comment_id, 'mtal_review_modal_nonce' );
		$review = self::get_authorized_review( $comment_id );
		if ( ! $review || '1' !== (string) $review->comment_approved || '1' === (string) get_comment_meta( $comment_id, self::REJECTED_META, true ) || is_array( get_comment_meta( $comment_id, '_mtal_review_pending_revision', true ) ) ) {
			wp_die( esc_html__( 'فقط برای نظر تأییدشده می‌توان پاسخ عمومی ثبت کرد.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$title = isset( $_POST['response_title'] ) ? sanitize_text_field( wp_unslash( $_POST['response_title'] ) ) : '';
		$content = isset( $_POST['response_content'] ) ? sanitize_textarea_field( wp_unslash( $_POST['response_content'] ) ) : '';
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $content ) : strlen( $content );
		if ( $length < 10 || $length > 5000 ) {
			wp_die( esc_html__( 'متن پاسخ باید بین ۱۰ تا ۵۰۰۰ نویسه باشد.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}
		$user = wp_get_current_user();
		update_comment_meta( $comment_id, self::MANAGER_RESPONSE_META, array(
			'title' => $title,
			'content' => $content,
			'manager_user_id' => get_current_user_id(),
			'manager_display_name' => $user->display_name,
			'updated_at' => current_time( 'mysql' ),
		) );
		self::redirect_after_review_action( 'response_saved' );
	}

	public static function handle_update_rejection_reason() {
		if ( ! is_user_logged_in() || ! self::can_open_management() ) {
			wp_die( esc_html__( 'شما اجازه ویرایش دلیل رد را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		check_admin_referer( 'mtal_update_suite_review_rejection_reason_' . $comment_id, 'mtal_review_modal_nonce' );
		$review = self::get_authorized_review( $comment_id );
		$is_rejected = '1' === (string) get_comment_meta( $comment_id, self::REJECTED_META, true ) || '1' === (string) get_comment_meta( $comment_id, '_mtal_review_revision_rejected', true );
		if ( ! $review || ! $is_rejected ) {
			wp_die( esc_html__( 'برای این نظر دلیل رد فعالی وجود ندارد.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$reason = isset( $_POST['rejection_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['rejection_reason'] ) ) : '';
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $reason ) : strlen( $reason );
		if ( $length < 10 || $length > 3000 ) {
			wp_die( esc_html__( 'دلیل رد باید بین ۱۰ تا ۳۰۰۰ نویسه باشد.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}
		$user = wp_get_current_user();
		$existing = get_comment_meta( $comment_id, self::REJECTION_REASON_META, true );
		$existing = is_array( $existing ) ? $existing : array();
		$existing['reason'] = $reason;
		$existing['manager_user_id'] = get_current_user_id();
		$existing['manager_display_name'] = $user->display_name;
		$existing['updated_at'] = current_time( 'mysql' );
		update_comment_meta( $comment_id, self::REJECTION_REASON_META, $existing );
		self::redirect_after_review_action( 'rejection_reason_updated' );
	}

	public static function handle_moderation() {
		if ( ! is_user_logged_in() || ! self::can_open_management() ) {
			wp_die( esc_html__( 'شما اجازه مدیریت نظرات را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
		$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$rejection_reason = isset( $_POST['rejection_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['rejection_reason'] ) ) : '';
		$reason_length = function_exists( 'mb_strlen' ) ? mb_strlen( $rejection_reason ) : strlen( $rejection_reason );
		if ( 'reject' === $decision && ( $reason_length < 10 || $reason_length > 3000 ) ) {
			wp_die( esc_html__( 'برای رد نظر، دلیل روشن و حداقل ۱۰ نویسه‌ای الزامی است.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}
		if ( ! $comment_id || ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			wp_die( esc_html__( 'درخواست مدیریت نظر معتبر نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'mtal_moderate_suite_review_' . $comment_id . '_' . $decision, 'mtal_review_moderation_nonce' );

		$review = get_comment( $comment_id );
		$suite_id = $review ? absint( get_comment_meta( $comment_id, MTAL_Suite_Reviews::META_SUITE_ID, true ) ) : 0;
		if (
			! $review ||
			MTAL_Suite_Reviews::COMMENT_TYPE !== $review->comment_type ||
			! $suite_id ||
			absint( $review->comment_post_ID ) !== $suite_id ||
			! MTAL_Suite_Reviews::can_manage_suite_reviews( $suite_id ) ||
			in_array( $review->comment_approved, array( 'spam', 'trash' ), true )
		) {
			wp_die( esc_html__( 'این نظر در محدوده دسترسی شما نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$lock_key = 'mtal_suite_review_moderation_lock_' . $comment_id;
		if ( ! MTAL_Suite_Reviews::acquire_lock( $lock_key ) ) {
			wp_die( esc_html__( 'درخواست دیگری برای این نظر در حال انجام است. کمی بعد دوباره تلاش کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 409 ) );
		}

		$pending_revision = get_comment_meta( $comment_id, '_mtal_review_pending_revision', true );
		$has_pending_revision = is_array( $pending_revision ) && isset( $pending_revision['content'] );
		if ( 'approve' === $decision ) {
			if ( $has_pending_revision ) {
				$history = get_comment_meta( $comment_id, '_mtal_review_history', true );
				if ( ! is_array( $history ) ) {
					$history = array();
				}
				$previous_ratings = get_comment_meta( $comment_id, MTAL_Suite_Reviews::META_RATINGS, true );
				$history[] = array(
					'changed_at' => current_time( 'mysql' ),
					'changed_by' => get_current_user_id(),
					'title' => (string) get_comment_meta( $comment_id, '_mtal_review_title', true ),
					'content' => (string) $review->comment_content,
					'ratings' => is_array( $previous_ratings ) ? $previous_ratings : array(),
					'average' => get_comment_meta( $comment_id, MTAL_Suite_Reviews::META_AVERAGE, true ),
					'previous_status' => (string) $review->comment_approved,
				);
				$update_result = wp_update_comment( wp_slash( array(
					'comment_ID'       => $comment_id,
					'comment_content'  => (string) $pending_revision['content'],
					'comment_approved' => 1,
				) ), true );
				$updated = ! is_wp_error( $update_result ) && false !== $update_result;
				if ( $updated ) {
					update_comment_meta( $comment_id, '_mtal_review_history', $history );
					update_comment_meta( $comment_id, MTAL_Suite_Reviews::META_RATINGS, isset( $pending_revision['ratings'] ) ? $pending_revision['ratings'] : array() );
					update_comment_meta( $comment_id, MTAL_Suite_Reviews::META_AVERAGE, isset( $pending_revision['average'] ) ? $pending_revision['average'] : 0 );
					if ( ! empty( $pending_revision['title'] ) ) {
						update_comment_meta( $comment_id, '_mtal_review_title', (string) $pending_revision['title'] );
					} else {
						delete_comment_meta( $comment_id, '_mtal_review_title' );
					}
					delete_comment_meta( $comment_id, '_mtal_review_pending_revision' );
					delete_comment_meta( $comment_id, self::REJECTED_META );
					delete_comment_meta( $comment_id, '_mtal_review_revision_rejected' );
					delete_comment_meta( $comment_id, self::REJECTION_REASON_META );
				}
			} else {
				$updated = wp_set_comment_status( $comment_id, 'approve' );
				if ( $updated ) {
					delete_comment_meta( $comment_id, self::REJECTED_META );
					delete_comment_meta( $comment_id, '_mtal_review_revision_rejected' );
					delete_comment_meta( $comment_id, self::REJECTION_REASON_META );
				}
			}
		} else {
			if ( $has_pending_revision ) {
				delete_comment_meta( $comment_id, '_mtal_review_pending_revision' );
				update_comment_meta( $comment_id, '_mtal_review_revision_rejected', '1' );
				$updated = true;
			} else {
				$updated = wp_set_comment_status( $comment_id, 'hold' );
				if ( $updated ) {
					update_comment_meta( $comment_id, self::REJECTED_META, '1' );
				}
			}
			if ( $updated ) {
				$user = wp_get_current_user();
				update_comment_meta( $comment_id, self::REJECTION_REASON_META, array(
					'reason' => $rejection_reason,
					'scope' => $has_pending_revision ? 'revision' : 'review',
					'manager_user_id' => get_current_user_id(),
					'manager_display_name' => $user->display_name,
					'updated_at' => current_time( 'mysql' ),
				) );
			}
		}
		MTAL_Suite_Reviews::release_lock( $lock_key );
		if ( ! $updated ) {
			wp_die( esc_html__( 'تغییر وضعیت نظر انجام نشد. لطفاً دوباره تلاش کنید.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
		}

		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = current_user_can( 'manage_options' )
				? admin_url( 'admin.php?page=mtal-suite-review-management' )
				: wc_get_account_endpoint_url( self::ENDPOINT );
		}
		$result = 'approve' === $decision
			? ( $has_pending_revision ? 'approved_revision' : 'approved' )
			: ( $has_pending_revision ? 'revision_rejected' : 'rejected' );
		wp_safe_redirect( add_query_arg( 'mtal_moderation_result', $result, $redirect ) );
		exit;
	}
}

MTAL_Suite_Review_Management::init();
