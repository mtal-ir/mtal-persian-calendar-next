<?php
/**
 * Native MTAL booking form and authenticated AJAX adapter.
 *
 * The rendered form intentionally contains only hidden compatibility fields.
 * Calendar UI and guest selection remain owned by the MTAL calendar engine.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Booking_Form {

	public static function init() {
		add_shortcode( 'mtal_booking_form', array( __CLASS__, 'render_shortcode' ) );
		add_action( 'wp_ajax_mtal_submit_booking', array( __CLASS__, 'ajax_submit' ) );
	}

	/**
	 * Render the hidden native form beside the MTAL calendar.
	 *
	 * Optional suite_id is a compatibility reference; the calendar host
	 * overwrites it with its own authoritative reference before submission.
	 */
	public static function render_shortcode( $atts = array() ) {
		$atts = shortcode_atts(
			array( 'suite_id' => '' ),
			$atts,
			'mtal_booking_form'
		);
		$suite_reference_id = absint( $atts['suite_id'] );
		if ( ! $suite_reference_id ) { $suite_reference_id = absint( get_the_ID() ); }
		$canonical_suite_id = class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::resolve_suite_id( $suite_reference_id ) : 0;
		if ( $canonical_suite_id ) { $suite_reference_id = $canonical_suite_id; }

		$form_id = 'mtal-booking-native-form-' . wp_unique_id();
		ob_start();
		?>
		<form
			id="<?php echo esc_attr( $form_id ); ?>"
			class="mtal-booking-native-form"
			method="post"
			action="#"
			aria-hidden="true"
			hidden
			style="display:none!important"
			autocomplete="off"
		>
			<input type="hidden" id="form-field-mtal_post_id" name="form_fields[mtal_post_id]" value="<?php echo esc_attr( $suite_reference_id ); ?>">
			<input type="hidden" id="form-field-checkin_checkout" name="form_fields[checkin_checkout]" value="">
			<input type="hidden" id="form-field-mtal_qty" name="form_fields[mtal_qty]" value="">
			<input type="hidden" name="mtal_booking_form_nonce" value="<?php echo esc_attr( wp_create_nonce( 'mtal_booking_form_submit' ) ); ?>">
		</form>
		<?php
		return ob_get_clean();
	}

	/**
	 * Submit through the existing, authoritative booking workflow.
	 *
	 * The compatibility record/handler let the existing workflow process
	 * the request without duplicating pricing, locking, order or hold logic.
	 */
	public static function ajax_submit() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'برای ثبت درخواست رزرو، ابتدا وارد حساب کاربری خود شوید.' ), 401 );
		}

		if ( false === check_ajax_referer( 'mtal_booking_form_submit', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'اعتبار فرم منقضی شده است؛ صفحه را تازه‌سازی و دوباره تلاش کنید.' ), 403 );
		}

		if ( ! class_exists( 'MTAL_Booking_Workflow' ) || ! function_exists( 'wc_create_order' ) ) {
			wp_send_json_error( array( 'message' => 'سرویس ثبت رزرو در حال حاضر در دسترس نیست.' ), 503 );
		}

		$suite_reference_id = isset( $_POST['suite_id'] ) ? absint( wp_unslash( $_POST['suite_id'] ) ) : 0;
		$date_range = isset( $_POST['checkin_checkout'] ) ? sanitize_text_field( wp_unslash( $_POST['checkin_checkout'] ) ) : '';
		$guests = isset( $_POST['mtal_qty'] ) ? absint( wp_unslash( $_POST['mtal_qty'] ) ) : 0;

		if ( ! $suite_reference_id || '' === $date_range || $guests < 1 ) {
			wp_send_json_error( array( 'message' => 'تاریخ، سوئیت یا تعداد مسافران کامل نیست؛ اطلاعات را بررسی کنید.' ), 400 );
		}

		$user = wp_get_current_user();
		$first_name = trim( (string) get_user_meta( $user->ID, 'first_name', true ) );
		$last_name = trim( (string) get_user_meta( $user->ID, 'last_name', true ) );
		$account_name = trim( $first_name . ' ' . $last_name );
		if ( '' === $account_name ) {
			$account_name = (string) $user->display_name;
		}

		$fields = array(
			'mtal_post_id' => array( 'value' => (string) $suite_reference_id ),
			'checkin_checkout' => array( 'value' => $date_range ),
			'mtal_qty' => array( 'value' => (string) $guests ),
			'fullname' => array( 'value' => $account_name ),
			'email' => array( 'value' => (string) $user->user_email ),
		);

		$record = new class( $fields ) {
			private $fields;
			public function __construct( $fields ) {
				$this->fields = $fields;
			}
			public function get( $key ) {
				return 'fields' === $key ? $this->fields : null;
			}
		};

		$handler = new class() {
			public $errors = array();
			public $response_data = array();
			public function add_error_message( $message ) {
				$this->errors[] = (string) $message;
			}
			public function add_response_data( $key, $value ) {
				$this->response_data[ sanitize_key( $key ) ] = $value;
			}
		};

		MTAL_Booking_Workflow::handle_elementor_submission( $record, $handler );

		if ( ! empty( $handler->errors ) ) {
			wp_send_json_error( array( 'message' => $handler->errors[0] ), 400 );
		}

		if ( empty( $handler->response_data['mtal_booking_order_id'] ) || empty( $handler->response_data['mtal_booking_access_token'] ) ) {
			wp_send_json_error( array( 'message' => 'ثبت درخواست کامل نشد؛ لطفاً وضعیت رزرو را بررسی و در صورت نیاز با پشتیبانی تماس بگیرید.' ), 500 );
		}

		wp_send_json_success( $handler->response_data );
	}
}

MTAL_Booking_Form::init();
