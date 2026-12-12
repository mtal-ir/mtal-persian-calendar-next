<?php
/**
 * Elementor Persian Calendar Widget (Inline Single, Inline 2-Col Horizontal, 3-Month Stacked Modal).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Widget_Base;

class MTAL_Inline_Calendar_Widget extends Widget_Base {

	public function get_name() {
		return 'mtal_inline_persian_calendar';
	}

	public function get_title() {
		return esc_html__( 'تقویم جلالی مستقل (MTAL)', 'mtal-persian-calendar' );
	}

	public function get_icon() {
		return 'eicon-calendar';
	}

	public function get_categories() {
		return array( 'mtal-booking' );
	}

	public function get_style_depends() {
		return array( 'mtal-persian-calendar-css' );
	}

	public function get_script_depends() {
		return array(
			'mtal-persian-calendar-engine',
			'mtal-persian-calendar-init',
		);
	}

	private static function get_suite_options() {
		$options = array( '' => esc_html__( 'انتخاب سوئیت', 'mtal-persian-calendar' ) );
		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) { return $options; }
		$suite_ids = get_posts( array(
			'post_type' => MTAL_Suite_Registry::POST_TYPE,
			'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => -1,
			'orderby' => 'title',
			'order' => 'ASC',
			'fields' => 'ids',
			'no_found_rows' => true,
		) );
		foreach ( $suite_ids as $suite_id ) {
			$title = class_exists( 'MTAL_Suite_Display_Resolver' ) ? MTAL_Suite_Display_Resolver::get_title( $suite_id ) : get_the_title( $suite_id );
			$options[ absint( $suite_id ) ] = $title . ' (#' . absint( $suite_id ) . ')';
		}
		return $options;
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_calendar_settings',
			array(
				'label' => esc_html__( 'تنظیمات تقویم MTAL', 'mtal-persian-calendar' ),
			)
		);

		$this->add_control(
			'suite_reference_mode',
			array(
				'label' => esc_html__( 'منبع انتخاب سوئیت', 'mtal-persian-calendar' ),
				'type' => Controls_Manager::SELECT,
				'default' => 'current',
				'options' => array(
					'current' => esc_html__( 'تشخیص خودکار از صفحه جاری (سازگاری قبلی)', 'mtal-persian-calendar' ),
					'manual' => esc_html__( 'انتخاب مستقیم سوئیت MTAL', 'mtal-persian-calendar' ),
				),
			)
		);
		$this->add_control(
			'suite_id',
			array(
				'label' => esc_html__( 'سوئیت MTAL', 'mtal-persian-calendar' ),
				'type' => Controls_Manager::SELECT2,
				'options' => self::get_suite_options(),
				'condition' => array( 'suite_reference_mode' => 'manual' ),
			)
		);

		$this->add_control(
			'display_mode',
			array(
				'label'   => esc_html__( 'حالت نمایش تقویم', 'mtal-persian-calendar' ),
				'type'    => Controls_Manager::SELECT,
				'default' => 'inline',
				'options' => array(
					'inline'        => esc_html__( 'اینلاین تکی', 'mtal-persian-calendar' ),
					'inline_2col'   => esc_html__( 'اینلاین دوتایی افقی (دسکتاپ)', 'mtal-persian-calendar' ),
					'modal_3months' => esc_html__( 'مودال ۳ ماهه عمودی (زیر هم)', 'mtal-persian-calendar' ),
				),
			)
		);

		$this->add_control(
			'max_months',
			array(
				'label'   => esc_html__( 'حداکثر بازه ماه قابل انتخاب', 'mtal-persian-calendar' ),
				'type'    => Controls_Manager::NUMBER,
				'default' => 3,
				'min'     => 1,
				'max'     => 3,
			)
		);

		$this->add_control(
			'trigger_label',
			array(
				'label'     => esc_html__( 'متن دکمه باز کردن مودال', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::TEXT,
				'default'   => esc_html__( 'انتخاب تاریخ سفر', 'mtal-persian-calendar' ),
				'condition' => array(
					'display_mode' => 'modal_3months',
				),
			)
		);

		$this->add_control(
			'target_input_selector',
			array(
				'label'       => esc_html__( 'سلکتور فیلد مخفی تاریخ ورود و خروج', 'mtal-persian-calendar' ),
				'type'        => Controls_Manager::TEXT,
				'placeholder' => '#form-field-checkin_checkout',
				'description' => esc_html__( 'مقدار بازه انتخابی در این فیلد فرم المنتور ریخته می‌شود.', 'mtal-persian-calendar' ),
			)
		);

		$this->add_control(
			'target_total_price_selector',
			array(
				'label'       => esc_html__( 'سلکتور فیلد مخفی مبلغ کل (تومان)', 'mtal-persian-calendar' ),
				'type'        => Controls_Manager::TEXT,
				'placeholder' => '#form-field-total_price',
				'description' => esc_html__( 'مبلغ نهایی رزرو (شامل شب‌ها + هزینه نفر اضافه) در این فیلد مخفی قرار می‌گیرد.', 'mtal-persian-calendar' ),
			)
		);

		$this->add_control(
			'target_extra_guest_selector',
			array(
				'label'       => esc_html__( 'سلکتور فیلد مخفی نفر اضافه (تعداد و هزینه)', 'mtal-persian-calendar' ),
				'type'        => Controls_Manager::TEXT,
				'placeholder' => '#form-field-extra_guests',
				'description' => esc_html__( 'تعداد نفرات اضافه و مبلغ کل نفر اضافه در این فیلد مخفی قرار می‌گیرد.', 'mtal-persian-calendar' ),
			)
		);

		$this->end_controls_section();


		$this->start_controls_section(
			'section_calendar_style',
			array(
				'label' => esc_html__( 'استایل تقویم', 'mtal-persian-calendar' ),
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			'style_panel_heading',
			array(
				'label' => esc_html__( 'قاب اصلی تقویم', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
			)
		);
		$this->add_control(
			'style_panel_background',
			array(
				'label' => esc_html__( 'رنگ پس‌زمینه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-panel-bg: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_panel_border_color',
			array(
				'label' => esc_html__( 'رنگ حاشیه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-panel-border-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_panel_border_width',
			array(
				'label' => esc_html__( 'ضخامت حاشیه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range' => array( 'px' => array( 'min' => 0, 'max' => 8 ) ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-panel-border-width: {{SIZE}}{{UNIT}};' ),
			)
		);
		$this->add_control(
			'style_panel_radius',
			array(
				'label' => esc_html__( 'گردی گوشه‌ها', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range' => array( 'px' => array( 'min' => 0, 'max' => 40 ) ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-panel-radius: {{SIZE}}{{UNIT}};' ),
			)
		);
		$this->add_control(
			'style_panel_padding',
			array(
				'label' => esc_html__( 'فاصله داخلی', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em', '%' ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-panel-padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->add_control(
			'style_month_heading',
			array(
				'label' => esc_html__( 'عنوان ماه و رنگ اصلی', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'style_accent_color',
			array(
				'label' => esc_html__( 'رنگ اصلی تقویم', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-accent: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_month_title_color',
			array(
				'label' => esc_html__( 'رنگ عنوان ماه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-month-title-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_month_title_size',
			array(
				'label' => esc_html__( 'اندازه عنوان ماه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em', 'rem' ),
				'range' => array( 'px' => array( 'min' => 10, 'max' => 36 ) ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-month-title-size: {{SIZE}}{{UNIT}};' ),
			)
		);

		$this->add_control(
			'style_days_heading',
			array(
				'label' => esc_html__( 'روزها و وضعیت‌ها', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'style_day_border_heading',
			array(
				'label' => esc_html__( 'حاشیه خانه‌های روزها', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'style_day_border_style',
			array(
				'label' => esc_html__( 'نوع حاشیه روزها', 'mtal-persian-calendar' ),
				'type' => Controls_Manager::SELECT,
				'options' => array(
					'solid' => esc_html__( 'پیوسته', 'mtal-persian-calendar' ),
					'dashed' => esc_html__( 'خط‌چین', 'mtal-persian-calendar' ),
					'dotted' => esc_html__( 'نقطه‌چین', 'mtal-persian-calendar' ),
					'double' => esc_html__( 'دولایه', 'mtal-persian-calendar' ),
				),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-day-border-style: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_day_border_color',
			array(
				'label' => esc_html__( 'رنگ حاشیه روزها', 'mtal-persian-calendar' ),
				'type' => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-day-border-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_day_border_width',
			array(
				'label' => esc_html__( 'ضخامت حاشیه روزها', 'mtal-persian-calendar' ),
				'type' => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range' => array( 'px' => array( 'min' => 0, 'max' => 6 ) ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-day-border-width: {{SIZE}}{{UNIT}};' ),
			)
		);
		$this->add_control(
			'style_day_radius',
			array(
				'label' => esc_html__( 'گردی گوشه خانه‌های روزها', 'mtal-persian-calendar' ),
				'type' => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range' => array( 'px' => array( 'min' => 0, 'max' => 24 ) ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-day-radius: {{SIZE}}{{UNIT}};' ),
			)
		);

		$day_style_controls = array(
			'style_weekday_color'       => array( 'رنگ نام روزهای هفته', '--mtal-calendar-weekday-color' ),
			'style_day_text_color'      => array( 'رنگ عدد روزها', '--mtal-calendar-day-color' ),
			'style_selected_bg'         => array( 'پس‌زمینه روز انتخاب‌شده', '--mtal-calendar-selected-bg' ),
			'style_selected_color'      => array( 'متن روز انتخاب‌شده', '--mtal-calendar-selected-color' ),
			'style_holiday_bg'          => array( 'پس‌زمینه روز تعطیل', '--mtal-calendar-holiday-bg' ),
			'style_holiday_color'       => array( 'متن روز تعطیل', '--mtal-calendar-holiday-color' ),
			'style_blocked_bg'          => array( 'پس‌زمینه روز مسدود', '--mtal-calendar-blocked-bg' ),
			'style_blocked_color'       => array( 'متن روز مسدود', '--mtal-calendar-blocked-color' ),
			'style_day_price_color'     => array( 'رنگ قیمت عادی', '--mtal-calendar-price-color' ),
			'style_discount_price_color'=> array( 'رنگ قیمت تخفیف‌خورده', '--mtal-calendar-discount-price-color' ),
		);
		foreach ( $day_style_controls as $control_id => $control_data ) {
			$this->add_control(
				$control_id,
				array(
					'label' => esc_html__( $control_data[0], 'mtal-persian-calendar' ),
					'type'  => Controls_Manager::COLOR,
					'selectors' => array( '{{WRAPPER}}' => $control_data[1] . ': {{VALUE}};' ),
				)
			);
		}

		$this->add_control(
			'style_buttons_heading',
			array(
				'label' => esc_html__( 'دکمه‌ها', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'style_button_background',
			array(
				'label' => esc_html__( 'پس‌زمینه دکمه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-button-bg: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_button_color',
			array(
				'label' => esc_html__( 'رنگ متن دکمه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-button-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_button_radius',
			array(
				'label' => esc_html__( 'گردی گوشه دکمه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range' => array( 'px' => array( 'min' => 0, 'max' => 30 ) ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-button-radius: {{SIZE}}{{UNIT}};' ),
			)
		);

		$this->add_control(
			'style_summary_heading',
			array(
				'label' => esc_html__( 'خلاصه اقامت و قیمت', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'style_summary_background',
			array(
				'label' => esc_html__( 'پس‌زمینه باکس قیمت', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-summary-bg: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_summary_text_color',
			array(
				'label' => esc_html__( 'رنگ متن جزئیات', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-summary-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_summary_total_color',
			array(
				'label' => esc_html__( 'رنگ مبلغ نهایی', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-summary-total-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_summary_radius',
			array(
				'label' => esc_html__( 'گردی گوشه باکس قیمت', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range' => array( 'px' => array( 'min' => 0, 'max' => 30 ) ),
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-summary-radius: {{SIZE}}{{UNIT}};' ),
			)
		);

		$this->end_controls_section();

		if ( class_exists( 'MTAL_Booking_Admin' ) && MTAL_Booking_Admin::current_user_can_manage_bookings() ) {
			$this->start_controls_section(
				'section_booking_management',
				array(
					'label' => esc_html__( 'مدیریت رزروها', 'mtal-persian-calendar' ),
				)
			);

			$this->add_control(
				'booking_management_link',
				array(
					'type' => Controls_Manager::RAW_HTML,
					'raw'  => '<a class="elementor-button elementor-button-default" href="' . esc_url( admin_url( 'admin.php?page=mtal-booking-management' ) ) . '" target="_blank" rel="noopener noreferrer">رفتن به مدیریت رزروها</a><p class="description">فهرست درخواست‌ها و عملیات تأیید یا رد رزروها در پیشخوان وردپرس باز می‌شود.</p>',
				)
			);

			$this->end_controls_section();
		}
	}

	protected function render() {
		$settings             = $this->get_settings_for_display();
		$raw_mode             = isset( $settings['display_mode'] ) ? $settings['display_mode'] : 'inline';
		$allowed_modes        = array( 'inline', 'inline_2col', 'modal_3months' );
		$mode                 = in_array( $raw_mode, $allowed_modes, true ) ? $raw_mode : 'inline';
		$max_months           = isset( $settings['max_months'] ) ? max( 1, min( 3, intval( $settings['max_months'] ) ) ) : 3;
		$target               = ! empty( $settings['target_input_selector'] ) ? esc_attr( $settings['target_input_selector'] ) : '';
		$target_total_price   = ! empty( $settings['target_total_price_selector'] ) ? esc_attr( $settings['target_total_price_selector'] ) : '';
		$target_extra_guest   = ! empty( $settings['target_extra_guest_selector'] ) ? esc_attr( $settings['target_extra_guest_selector'] ) : '';
		$trigger_label        = ! empty( $settings['trigger_label'] ) ? esc_html( $settings['trigger_label'] ) : esc_html__( 'انتخاب تاریخ سفر', 'mtal-persian-calendar' );
		$widget_id            = 'mtal-cal-widget-' . esc_attr( $this->get_id() );
		$reference_mode = isset( $settings['suite_reference_mode'] ) ? sanitize_key( $settings['suite_reference_mode'] ) : 'current';
		$reference_id = 'manual' === $reference_mode && ! empty( $settings['suite_id'] ) ? absint( $settings['suite_id'] ) : absint( get_the_ID() );
		$post_id = class_exists( 'MTAL_Persian_Calendar' ) ? MTAL_Persian_Calendar::resolve_suite_id( $reference_id ) : 0;
		$storage_scope = 'suite_' . $post_id;
		$host_class = 'modal_3months' === $mode ? 'mtal-cal-modal-host' : 'mtal-cal-inline-host';
		$suite_data = $post_id && class_exists( 'MTAL_Calendar_Data' )
			? MTAL_Calendar_Data::get_snapshot( $post_id )
			: new WP_Error( 'mtal_calendar_snapshot_unavailable', 'سوئیت مشخص‌شده برای این تقویم معتبر نیست یا راه‌اندازی MTAL تکمیل نشده است.' );

		$snapshot_array_fields = array( 'blockedDates', 'heldDates', 'holidayDates', 'manualPrices', 'periodicDiscountCampaigns' );
		$snapshot_scalar_fields = array( 'regularPrice', 'weekendPrice', 'baseCapacity', 'extraGuestPrice', 'maxCapacity' );
		$snapshot_valid = is_array( $suite_data ) && ! is_wp_error( $suite_data ) && ! empty( $suite_data['suiteId'] );

		if ( $snapshot_valid ) {
			foreach ( $snapshot_array_fields as $field ) {
				if ( ! isset( $suite_data[ $field ] ) || ! is_array( $suite_data[ $field ] ) ) {
					$snapshot_valid = false;
					break;
				}
			}
		}

		if ( $snapshot_valid ) {
			foreach ( $snapshot_scalar_fields as $field ) {
				if ( ! isset( $suite_data[ $field ] ) || ! is_numeric( $suite_data[ $field ] ) ) {
					$snapshot_valid = false;
					break;
				}
			}
		}

		if ( ! $snapshot_valid ) {
			echo '<div class="mtal-calendar-unavailable" role="status">اطلاعات تقویم در حال حاضر در دسترس نیست. لطفاً صفحه را دوباره بارگذاری کنید.</div>';
			return;
		}

		// Initial markup is fail-safe: temporary holds are blocked until the
		// token-aware AJAX refresh can release the current customer's own hold.
		$visible_blocked_dates = array_values( array_unique( array_merge( $suite_data['blockedDates'], $suite_data['heldDates'] ) ) );
		?>
		<div
			id="<?php echo $widget_id; ?>"
			class="mtal-cal-wrap <?php echo esc_attr( $host_class ); ?>"
			data-mtal-post-id="<?php echo esc_attr( $post_id ); ?>"
			data-mtal-mode="<?php echo esc_attr( $mode ); ?>"
			data-mtal-max-months="<?php echo esc_attr( $max_months ); ?>"
			data-mtal-target="<?php echo $target; ?>"
			data-mtal-target-total-price="<?php echo $target_total_price; ?>"
			data-mtal-target-extra-guest="<?php echo $target_extra_guest; ?>"
			data-mtal-storage-scope="<?php echo esc_attr( $storage_scope ); ?>"
			data-mtal-trigger-label="<?php echo $trigger_label; ?>"
			data-mtal-blocked-dates="<?php echo esc_attr( wp_json_encode( $visible_blocked_dates ) ); ?>"
			data-mtal-holiday-dates="<?php echo esc_attr( wp_json_encode( $suite_data['holidayDates'] ) ); ?>"
			data-mtal-manual-prices="<?php echo esc_attr( wp_json_encode( $suite_data['manualPrices'] ) ); ?>"
			data-mtal-periodic-campaigns="<?php echo esc_attr( wp_json_encode( $suite_data['periodicDiscountCampaigns'] ) ); ?>"
			data-mtal-regular-price="<?php echo esc_attr( $suite_data['regularPrice'] ); ?>"
			data-mtal-weekend-price="<?php echo esc_attr( $suite_data['weekendPrice'] ); ?>"
			data-mtal-base-capacity="<?php echo esc_attr( $suite_data['baseCapacity'] ); ?>"
			data-mtal-extra-guest-price="<?php echo esc_attr( $suite_data['extraGuestPrice'] ); ?>"
			data-mtal-max-guests="<?php echo esc_attr( $suite_data['maxCapacity'] ); ?>"
		>
			<div class="mtal-cal-inline-mount"></div>
		</div>
		<?php
		// The native MTAL form is emitted automatically with this calendar host.
		// Keep the shortcode available for backward compatibility, but no page-level
		// shortcode placement is required for the standard booking flow.
		if ( class_exists( 'MTAL_Booking_Form' ) ) {
			echo MTAL_Booking_Form::render_shortcode( array( 'suite_id' => $post_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}
}