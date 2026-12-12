<?php
/**
 * Public page template routing and standalone MTAL suite calendar shortcode.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class MTAL_Suite_Public_Page {
	public static function init() {
		add_filter( 'template_include', array( __CLASS__, 'filter_template' ), 5 );
		add_shortcode( 'mtal_suite_calendar', array( __CLASS__, 'render_calendar_shortcode' ) );
	}

	public static function filter_template( $template ) {
		if ( ! function_exists( 'is_singular' ) || ! is_singular( MTAL_Suite_Registry::POST_TYPE ) ) {
			return $template;
		}
		if ( ! class_exists( 'MTAL_Suite_Source_Settings' ) || 'native' !== MTAL_Suite_Source_Settings::get_mode() ) {
			return $template;
		}
		$plugin_template = MTAL_PC_PATH . 'templates/single-mtal-suite.php';
		if ( ! file_exists( $plugin_template ) ) { return $template; }
		wp_enqueue_style(
			'mtal-suite-single',
			MTAL_PC_URL . 'assets/css/mtal-suite-single.css',
			array(),
			(string) filemtime( MTAL_PC_PATH . 'assets/css/mtal-suite-single.css' )
		);
		return $plugin_template;
	}

	/**
	 * Render the same calendar engine used by the Elementor widget on a native suite page.
	 */
	public static function render_calendar_shortcode( $atts = array() ) {
		$atts = shortcode_atts( array( 'suite_id' => 0 ), $atts, 'mtal_suite_calendar' );
		$suite_id = absint( $atts['suite_id'] );
		if ( class_exists( 'MTAL_Suite_Identity_Resolver' ) ) {
			$suite_id = MTAL_Suite_Identity_Resolver::resolve( $suite_id );
		}
		if ( ! $suite_id || ! class_exists( 'MTAL_Calendar_Data' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return '<div class="mtal-calendar-unavailable" role="status">سوئیت یا سرویس تقویم معتبر نیست.</div>';
		}

		$is_public = class_exists( 'MTAL_Suite_Display_Resolver' ) && MTAL_Suite_Display_Resolver::is_published( $suite_id );
		$can_preview = current_user_can( 'edit_post', $suite_id );
		if ( ! $is_public && ! $can_preview ) {
			return '<div class="mtal-calendar-unavailable" role="status">تقویم این سوئیت در دسترس نیست.</div>';
		}

		$data = MTAL_Calendar_Data::get_snapshot( $suite_id );
		if ( is_wp_error( $data ) || ! is_array( $data ) || empty( $data['suiteId'] ) ) {
			return '<div class="mtal-calendar-unavailable" role="status">اطلاعات تقویم در حال حاضر در دسترس نیست.</div>';
		}
		foreach ( array( 'blockedDates', 'heldDates', 'holidayDates', 'manualPrices', 'periodicDiscountCampaigns' ) as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_array( $data[ $field ] ) ) {
				return '<div class="mtal-calendar-unavailable" role="status">ساختار اطلاعات تقویم معتبر نیست.</div>';
			}
		}
		foreach ( array( 'regularPrice', 'weekendPrice', 'baseCapacity', 'extraGuestPrice', 'maxCapacity' ) as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_numeric( $data[ $field ] ) ) {
				return '<div class="mtal-calendar-unavailable" role="status">ساختار اطلاعات تقویم معتبر نیست.</div>';
			}
		}

		wp_enqueue_style( 'mtal-persian-calendar-css' );
		wp_enqueue_script( 'mtal-persian-calendar-init' );
		$blocked = array_values( array_unique( array_merge( $data['blockedDates'], $data['heldDates'] ) ) );
		$host_id = 'mtal-suite-calendar-' . wp_unique_id();
		$storage_scope = 'suite_' . $suite_id;

		ob_start();
		?>
		<div
			id="<?php echo esc_attr( $host_id ); ?>"
			class="mtal-cal-wrap mtal-cal-inline-host"
			data-mtal-post-id="<?php echo esc_attr( $suite_id ); ?>"
			data-mtal-mode="inline"
			data-mtal-max-months="3"
			data-mtal-target=""
			data-mtal-target-total-price=""
			data-mtal-target-extra-guest=""
			data-mtal-storage-scope="<?php echo esc_attr( $storage_scope ); ?>"
			data-mtal-trigger-label="انتخاب تاریخ سفر"
			data-mtal-blocked-dates="<?php echo esc_attr( wp_json_encode( $blocked ) ); ?>"
			data-mtal-holiday-dates="<?php echo esc_attr( wp_json_encode( $data['holidayDates'] ) ); ?>"
			data-mtal-manual-prices="<?php echo esc_attr( wp_json_encode( $data['manualPrices'] ) ); ?>"
			data-mtal-periodic-campaigns="<?php echo esc_attr( wp_json_encode( $data['periodicDiscountCampaigns'] ) ); ?>"
			data-mtal-regular-price="<?php echo esc_attr( $data['regularPrice'] ); ?>"
			data-mtal-weekend-price="<?php echo esc_attr( $data['weekendPrice'] ); ?>"
			data-mtal-base-capacity="<?php echo esc_attr( $data['baseCapacity'] ); ?>"
			data-mtal-extra-guest-price="<?php echo esc_attr( $data['extraGuestPrice'] ); ?>"
			data-mtal-max-guests="<?php echo esc_attr( $data['maxCapacity'] ); ?>"
		>
			<div class="mtal-cal-inline-mount"></div>
		</div>
		<?php
		if ( class_exists( 'MTAL_Booking_Form' ) ) {
			echo MTAL_Booking_Form::render_shortcode( array( 'suite_id' => $suite_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return ob_get_clean();
	}
}

MTAL_Suite_Public_Page::init();
