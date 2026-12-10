<?php
/**
 * MTAL customer-facing inline availability calendar with a booking hand-off.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Widget_Base;

class MTAL_Calendar_Display_Widget extends Widget_Base {

	public function get_name() {
		return 'mtal_calendar_display';
	}

	public function get_title() {
		return esc_html__( 'تقویم نمایش و رزرو MTAL', 'mtal-persian-calendar' );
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
		return array( 'mtal-persian-calendar-display' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_display_settings',
			array(
				'label' => esc_html__( 'تنظیمات تقویم رزرو MTAL', 'mtal-persian-calendar' ),
			)
		);

		$suite_options = array( '0' => esc_html__( 'بدون سوئیت پیش‌فرض', 'mtal-persian-calendar' ) );
		foreach ( $this->get_bookable_suites() as $suite ) {
			$suite_options[ (string) absint( $suite['referenceId'] ) ] = $suite['title'];
		}

		$this->add_control(
			'default_suite_reference',
			array(
				'label'       => esc_html__( 'سوئیت پیش‌فرض', 'mtal-persian-calendar' ),
				'type'        => Controls_Manager::SELECT,
				'options'     => $suite_options,
				'default'     => '0',
				'description' => esc_html__( 'در صفحات عمومی، فقط تقویم سوئیت انتخاب‌شده نمایش داده می‌شود. در صفحات اختصاصی سوئیت، تنظیمات همان صفحه اولویت دارد.', 'mtal-persian-calendar' ),
			)
		);

		$this->add_control(
			'target_widget_selector',
			array(
				'label'       => esc_html__( 'سلکتور ویجت اصلی انتخاب مشتری', 'mtal-persian-calendar' ),
				'type'        => Controls_Manager::TEXT,
				'default'     => '.mtal-cal-inline-host, .mtal-cal-modal-host',
				'description' => esc_html__( 'در صورت وجود چند ویجت انتخاب مشتری، کلاس یا شناسه ویجت مقصد را وارد کنید. ویجت مقصد باید در همین صفحه باشد.', 'mtal-persian-calendar' ),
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
			'style_clear_button_heading',
			array(
				'label' => esc_html__( 'دکمه پاک کردن', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
			)
		);
		$this->add_control(
			'style_clear_button_background',
			array(
				'label' => esc_html__( 'رنگ پس‌زمینه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-clear-bg: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_clear_button_color',
			array(
				'label' => esc_html__( 'رنگ متن', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-clear-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_clear_button_hover_background',
			array(
				'label' => esc_html__( 'پس‌زمینه هنگام هاور', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-clear-hover-bg: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_clear_button_hover_color',
			array(
				'label' => esc_html__( 'رنگ متن هنگام هاور', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-clear-hover-color: {{VALUE}};' ),
			)
		);

		$this->add_control(
			'style_book_button_heading',
			array(
				'label' => esc_html__( 'دکمه رزرو', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'style_book_button_background',
			array(
				'label' => esc_html__( 'رنگ پس‌زمینه', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-book-bg: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_book_button_color',
			array(
				'label' => esc_html__( 'رنگ متن', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-book-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_book_button_hover_background',
			array(
				'label' => esc_html__( 'پس‌زمینه هنگام هاور', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-book-hover-bg: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'style_book_button_hover_color',
			array(
				'label' => esc_html__( 'رنگ متن هنگام هاور', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--mtal-calendar-book-hover-color: {{VALUE}};' ),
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
	}

	/**
	 * Return only suites that have a published source page and are visible
	 * in customer booking entry points.
	 */
	private function get_bookable_suites() {
		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'              => MTAL_Suite_Registry::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);

		$suites = array();
		foreach ( $query->posts as $suite_id ) {
			$suite_id = absint( $suite_id );
			if ( MTAL_Suite_Registry::is_hidden( $suite_id ) ) {
				continue;
			}

			$source = MTAL_Suite_Registry::get_source_post( $suite_id );
			if ( ! $source || 'publish' !== $source->post_status ) {
				continue;
			}

			$display = MTAL_Suite_Registry::get_display_data( $suite_id );
			if ( ! $display ) {
				continue;
			}

			$suites[] = array(
				'referenceId' => absint( $source->ID ),
				'suiteId'     => $suite_id,
				'title'       => $display['title'],
				'url'         => get_permalink( $source->ID ),
			);
		}

		usort(
			$suites,
			static function ( $a, $b ) {
				return absint( $a['suiteId'] ) <=> absint( $b['suiteId'] );
			}
		);

		return $suites;
	}

	protected function render() {
		$settings          = $this->get_settings_for_display();
		$target_selector   = ! empty( $settings['target_widget_selector'] ) ? $settings['target_widget_selector'] : '.mtal-cal-inline-host, .mtal-cal-modal-host';
		$current_post_id   = absint( get_queried_object_id() );
		$current_post_type = $current_post_id ? get_post_type( $current_post_id ) : '';
		$locked_suite_id   = $current_post_id && class_exists( 'MTAL_Suite_Registry' )
			? MTAL_Suite_Registry::get_suite_by_source( $current_post_id, $current_post_type )
			: 0;
		$suites            = $this->get_bookable_suites();
		$selected_suite = 0;
		$default_reference = absint( $settings['default_suite_reference'] ?? 0 );

		// A suite-specific page always takes precedence over the Elementor default.
		$preferred_reference = $locked_suite_id ? absint( $locked_suite_id ) : $default_reference;
		if ( $preferred_reference ) {
			foreach ( $suites as $suite ) {
				if ( absint( $suite['referenceId'] ) === $preferred_reference || absint( $suite['suiteId'] ) === $preferred_reference ) {
					$selected_suite = $suite;
					break;
				}
			}
		}

		$widget_id = 'mtal-calendar-display-' . esc_attr( $this->get_id() );
		$locked    = (bool) $locked_suite_id;
		$fixed_default = ! $locked && (bool) $selected_suite;
		$display_suites = ( $locked || $fixed_default ) ? ( $selected_suite ? array( $selected_suite ) : array() ) : $suites;
		?>
		<div
			id="<?php echo esc_attr( $widget_id ); ?>"
			class="mtal-cal-display-host"
			data-mtal-display-locked="<?php echo $locked ? '1' : '0'; ?>"
			data-mtal-display-suite="<?php echo $selected_suite ? esc_attr( $selected_suite['referenceId'] ) : '0'; ?>"
			data-mtal-target-widget="<?php echo esc_attr( $target_selector ); ?>"
			data-mtal-suites="<?php echo esc_attr( wp_json_encode( $suites ) ); ?>"
		>
			<div class="mtal-cal-display-toolbar" dir="rtl" <?php echo $fixed_default ? 'hidden' : ''; ?>>
				<label class="mtal-cal-display-room-label" id="<?php echo esc_attr( $widget_id . '-room-label' ); ?>">انتخاب سوئیت</label>
				<select class="mtal-cal-display-room" id="<?php echo esc_attr( $widget_id . '-room' ); ?>" aria-hidden="true" tabindex="-1" <?php disabled( $locked || empty( $suites ) ); ?>>
					<?php if ( ! $locked ) : ?>
						<option value="">ابتدا سوئیت موردنظر را انتخاب کنید</option>
					<?php endif; ?>
					<?php if ( $locked && ! $selected_suite ) : ?>
						<option value="">این سوئیت در حال حاضر قابل رزرو نیست</option>
					<?php endif; ?>
					<?php foreach ( $display_suites as $suite ) : ?>
						<option value="<?php echo esc_attr( $suite['referenceId'] ); ?>" data-suite-url="<?php echo esc_url( $suite['url'] ); ?>" <?php selected( $locked ? $selected_suite['referenceId'] : 0, $suite['referenceId'] ); ?>>
							<?php echo esc_html( $suite['title'] ); ?>
						</option>
						<?php endforeach; ?>
				</select>
				<div class="mtal-cal-display-suite-list" role="group" aria-labelledby="<?php echo esc_attr( $widget_id . '-room-label' ); ?>">
					<?php foreach ( $display_suites as $suite ) : ?>
						<button type="button" class="mtal-cal-display-suite-option<?php echo $locked ? ' is-active' : ''; ?>" data-suite-reference="<?php echo esc_attr( $suite['referenceId'] ); ?>" <?php disabled( $locked ); ?> aria-pressed="<?php echo $locked ? 'true' : 'false'; ?>"><?php echo esc_html( $suite['title'] ); ?></button>
					<?php endforeach; ?>
				</div>
			</div>
			<?php if ( ! $locked ) : ?>
				<div class="mtal-cal-display-guests" dir="rtl" hidden>
					<label for="<?php echo esc_attr( $widget_id . '-guests' ); ?>">تعداد نفرات</label>
					<div class="mtal-cal-display-guest-stepper">
						<button type="button" class="mtal-cal-display-guest-minus" aria-label="کاهش تعداد نفرات">−</button>
						<output class="mtal-cal-display-guest-value" aria-live="polite">۱ نفر</output>
						<button type="button" class="mtal-cal-display-guest-plus" aria-label="افزایش تعداد نفرات">+</button>
					</div>
					<select class="mtal-cal-display-guest-count" id="<?php echo esc_attr( $widget_id . '-guests' ); ?>" aria-label="تعداد نفرات برای برآورد قیمت" tabindex="-1"></select>
				</div>
				<p class="mtal-cal-display-message mtal-cal-display-guide" role="note">این تقویم برای مشاهده روزهای باز و بسته و برآورد قیمت اقامت است. برای ثبت رزرو، پس از انتخاب سوئیت وارد صفحه اختصاصی آن شوید و تاریخ ورود و خروج را مجدداً در تقویم همان صفحه انتخاب کنید.</p>
			<?php endif; ?>
			<?php if ( empty( $display_suites ) ) : ?>
				<p class="mtal-cal-display-message" role="status">در حال حاضر سوئیت قابل رزروی برای نمایش وجود ندارد.</p>
			<?php endif; ?>
			<div class="mtal-cal-display-calendar" hidden>
				<div class="mtal-cal-display-mount"></div>
				<div class="mtal-cal-display-pricing" hidden aria-live="polite"></div>
				<div class="mtal-cal-display-actions" dir="rtl">
					<button type="button" class="mtal-cal-clear-btn mtal-cal-display-clear">پاک کردن</button>
					<button type="button" class="mtal-cal-confirm-btn mtal-cal-display-book" disabled><?php echo $locked ? 'رزرو' : 'مشاهده سوئیت و رزرو'; ?></button>
				</div>
				<p class="mtal-cal-display-message" role="status" aria-live="polite"></p>
			</div>
		</div>
		<?php
	}
}
