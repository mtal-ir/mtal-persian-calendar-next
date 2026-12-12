<?php
/**
 * MTAL availability search widget for the homepage hero.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Group_Control_Typography;
use Elementor\Widget_Base;

class MTAL_Availability_Search_Widget extends Widget_Base {

	public function get_name() {
		return 'mtal_availability_search';
	}

	public function get_title() {
		return esc_html__( 'جستجوی سوئیت‌های قابل رزرو MTAL', 'mtal-persian-calendar' );
	}

	public function get_icon() {
		return 'eicon-search';
	}

	public function get_categories() {
		return array( 'mtal-booking' );
	}

	public function get_style_depends() {
		return array( 'mtal-persian-calendar-css' );
	}

	public function get_script_depends() {
		return array( 'mtal-availability-search' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'mtal_availability_search_settings',
			array(
				'label' => esc_html__( 'تنظیمات جستجو', 'mtal-persian-calendar' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'show_search_button',
			array(
				'label'        => esc_html__( 'نمایش دکمه جستجو', 'mtal-persian-calendar' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'نمایش', 'mtal-persian-calendar' ),
				'label_off'    => esc_html__( 'مخفی', 'mtal-persian-calendar' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);


		$this->end_controls_section();

		$this->start_controls_section(
			'mtal_availability_search_style',
			array(
				'label' => esc_html__( 'استایل جستجوی سوئیت', 'mtal-persian-calendar' ),
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$style_controls = array(
			'style_date_bg'          => array( 'رنگ پس‌زمینه فیلد تاریخ', Controls_Manager::COLOR, '--mtal-search-date-bg', 'color' ),
			'style_date_text'        => array( 'رنگ متن فیلد تاریخ', Controls_Manager::COLOR, '--mtal-search-date-text', 'color' ),
			'style_date_label'       => array( 'رنگ عنوان فیلد تاریخ', Controls_Manager::COLOR, '--mtal-search-date-label', 'color' ),
			'style_date_border'      => array( 'رنگ حاشیه فیلد تاریخ', Controls_Manager::COLOR, '--mtal-search-date-border', 'color' ),
			'style_search_button_bg' => array( 'پس‌زمینه دکمه جستجو', Controls_Manager::COLOR, '--mtal-search-button-bg', 'color' ),
			'style_search_button_text' => array( 'رنگ متن دکمه جستجو', Controls_Manager::COLOR, '--mtal-search-button-text', 'color' ),
			'style_search_button_hover' => array( 'پس‌زمینه دکمه هنگام هاور', Controls_Manager::COLOR, '--mtal-search-button-hover', 'color' ),
			'style_results_bg'       => array( 'پس‌زمینه بخش نتایج', Controls_Manager::COLOR, '--mtal-search-results-bg', 'color' ),
			'style_results_border'   => array( 'حاشیه بخش نتایج', Controls_Manager::COLOR, '--mtal-search-results-border', 'color' ),
			'style_suite_title'      => array( 'رنگ عنوان سوئیت', Controls_Manager::COLOR, '--mtal-search-suite-title', 'color' ),
			'style_suite_capacity'   => array( 'رنگ متن ظرفیت سوئیت', Controls_Manager::COLOR, '--mtal-search-suite-capacity', 'color' ),
			'style_summary_color'    => array( 'رنگ خلاصه تعداد سوئیت‌ها', Controls_Manager::COLOR, '--mtal-search-summary-color', 'color' ),
			'style_skeleton_base'    => array( 'رنگ پایه اسکلتون', Controls_Manager::COLOR, '--mtal-search-skeleton-base', 'color' ),
			'style_skeleton_shine'   => array( 'رنگ درخشش اسکلتون', Controls_Manager::COLOR, '--mtal-search-skeleton-shine', 'color' ),
		);
		foreach ( $style_controls as $control_id => $control_data ) {
			$this->add_control(
				$control_id,
				array(
					'label' => esc_html__( $control_data[0], 'mtal-persian-calendar' ),
					'type'  => $control_data[1],
					'selectors' => array( '{{WRAPPER}}' => $control_data[2] . ': {{VALUE}};' ),
				)
			);
		}

		$dimension_controls = array(
			'style_date_radius'          => array( 'گردی گوشه فیلدهای تاریخ', '--mtal-search-date-radius', 0, 30 ),
			'style_search_button_radius' => array( 'گردی گوشه دکمه جستجو', '--mtal-search-button-radius', 0, 30 ),
			'style_results_radius'       => array( 'گردی گوشه بخش نتایج', '--mtal-search-results-radius', 0, 36 ),
			'style_suite_image_radius'   => array( 'گردی گوشه تصویر سوئیت', '--mtal-search-image-radius', 0, 30 ),
		);
		foreach ( $dimension_controls as $control_id => $control_data ) {
			$this->add_control(
				$control_id,
				array(
					'label' => esc_html__( $control_data[0], 'mtal-persian-calendar' ),
					'type'  => Controls_Manager::SLIDER,
					'size_units' => array( 'px' ),
					'range' => array( 'px' => array( 'min' => $control_data[2], 'max' => $control_data[3] ) ),
					'selectors' => array( '{{WRAPPER}}' => $control_data[1] . ': {{SIZE}}{{UNIT}};' ),
				)
			);
		}

		$size_controls = array(
			'style_suite_title_size'    => array( 'اندازه عنوان سوئیت', '--mtal-search-suite-title-size', 10, 24 ),
			'style_suite_capacity_size' => array( 'اندازه متن ظرفیت', '--mtal-search-suite-capacity-size', 9, 18 ),
			'style_summary_size'        => array( 'اندازه متن خلاصه', '--mtal-search-summary-size', 10, 22 ),
		);
		foreach ( $size_controls as $control_id => $control_data ) {
			$this->add_control(
				$control_id,
				array(
					'label' => esc_html__( $control_data[0], 'mtal-persian-calendar' ),
					'type'  => Controls_Manager::SLIDER,
					'size_units' => array( 'px' ),
					'range' => array( 'px' => array( 'min' => $control_data[2], 'max' => $control_data[3] ) ),
					'selectors' => array( '{{WRAPPER}}' => $control_data[1] . ': {{SIZE}}{{UNIT}};' ),
				)
			);
		}


		$this->add_control(
			'style_typography_heading',
			array(
				'label' => esc_html__( 'تنظیمات تایپوگرافی نوشته‌ها', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$typography_controls = array(
			'style_date_label_typography' => array( 'عنوان فیلدهای تاریخ', '{{WRAPPER}} .mtal-availability-date-label' ),
			'style_date_value_typography' => array( 'مقدار تاریخ انتخاب‌شده', '{{WRAPPER}} .mtal-availability-date-value' ),
			'style_search_button_typography' => array( 'نوشته دکمه جستجو', '{{WRAPPER}} .mtal-availability-search-button' ),
			'style_status_typography' => array( 'وضعیت جستجو و پیام خطا', '{{WRAPPER}} .mtal-availability-search-status' ),
			'style_suite_title_typography' => array( 'عنوان سوئیت', '{{WRAPPER}} .mtal-availability-suite-title' ),
			'style_suite_capacity_typography' => array( 'ظرفیت سوئیت', '{{WRAPPER}} .mtal-availability-suite-capacity' ),
			'style_summary_typography' => array( 'خلاصه تعداد سوئیت‌ها', '{{WRAPPER}} .mtal-availability-search-summary' ),
			'style_empty_typography' => array( 'پیام نبود سوئیت', '{{WRAPPER}} .mtal-availability-search-results.is-empty' ),
		);
		foreach ( $typography_controls as $control_id => $control_data ) {
			$this->add_group_control(
				Group_Control_Typography::get_type(),
				array(
					'name'     => $control_id,
					'label'    => esc_html__( $control_data[0], 'mtal-persian-calendar' ),
					'selector' => $control_data[1],
				)
			);
		}

		$this->end_controls_section();
	}

	protected function render() {
		$settings = $this->get_settings_for_display();
		$show_search_button = ! isset( $settings['show_search_button'] ) || 'yes' === $settings['show_search_button'];
		$widget_id = 'mtal-availability-search-' . esc_attr( $this->get_id() );
		?>
		<div id="<?php echo esc_attr( $widget_id ); ?>" class="mtal-availability-search" data-show-search-button="<?php echo $show_search_button ? '1' : '0'; ?>" dir="rtl">
			<div class="mtal-availability-search-fields">
				<button type="button" class="mtal-availability-date-field" data-date-field="check-in" aria-label="انتخاب تاریخ ورود">
					<span class="mtal-availability-date-label">تاریخ ورود</span>
					<span class="mtal-availability-date-value">انتخاب تاریخ</span>
					<span class="mtal-availability-date-icon" aria-hidden="true">▦</span>
				</button>
				<button type="button" class="mtal-availability-date-field" data-date-field="check-out" aria-label="انتخاب تاریخ خروج">
					<span class="mtal-availability-date-label">تاریخ خروج</span>
					<span class="mtal-availability-date-value">انتخاب تاریخ</span>
					<span class="mtal-availability-date-icon" aria-hidden="true">▦</span>
				</button>
				<button type="button" class="mtal-availability-search-button" hidden disabled>جستجو</button>
			</div>
			<div class="mtal-availability-calendar-source" aria-hidden="true"></div>
			<div class="mtal-availability-search-status" role="status" aria-live="polite" hidden></div>
			<div class="mtal-availability-search-results" hidden></div>
		</div>
		<?php
	}
}
