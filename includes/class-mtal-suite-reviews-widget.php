<?php
/**
 * Public Elementor widget for verified MTAL suite reviews.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;
use Elementor\Widget_Base;

final class MTAL_Suite_Reviews_Widget extends Widget_Base {

	public function get_name() {
		return 'mtal_suite_reviews';
	}

	public function get_title() {
		return esc_html__( 'نقد و بررسی سوئیت MTAL', 'mtal-persian-calendar' );
	}

	public function get_icon() {
		return 'eicon-testimonial';
	}

	public function get_categories() {
		return array( 'mtal-booking' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_reviews_settings',
			array(
				'label' => esc_html__( 'تنظیمات نقد و بررسی', 'mtal-persian-calendar' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'heading',
			array(
				'label'       => esc_html__( 'عنوان بخش', 'mtal-persian-calendar' ),
				'type'        => Controls_Manager::TEXT,
				'default'     => esc_html__( 'نظرات مهمانان', 'mtal-persian-calendar' ),
				'label_block' => true,
			)
		);

		$this->add_control(
			'review_count',
			array(
				'label'   => esc_html__( 'تعداد نظرات قابل نمایش', 'mtal-persian-calendar' ),
				'type'    => Controls_Manager::NUMBER,
				'min'     => 1,
				'max'     => 20,
				'step'    => 1,
				'default' => 5,
			)
		);

		$this->add_control(
			'empty_message',
			array(
				'label'       => esc_html__( 'پیام در صورت نبود نظر', 'mtal-persian-calendar' ),
				'type'        => Controls_Manager::TEXTAREA,
				'rows'        => 3,
				'default'     => esc_html__( 'هنوز نظری برای این سوئیت ثبت نشده است.', 'mtal-persian-calendar' ),
				'placeholder' => esc_html__( 'متن دلخواه برای زمانی که نظری وجود ندارد', 'mtal-persian-calendar' ),
				'label_block' => true,
			)
		);

		$this->end_controls_section();

		$this->start_controls_section(
			'section_reviews_style',
			array(
				'label' => esc_html__( 'استایل نقد و بررسی', 'mtal-persian-calendar' ),
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			'heading_style_heading',
			array(
				'label' => esc_html__( 'عنوان بخش', 'mtal-persian-calendar' ),
				'type'  => Controls_Manager::HEADING,
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'heading_typography',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__heading',
			)
		);

		$this->add_control(
			'heading_color',
			array(
				'label'     => esc_html__( 'رنگ عنوان', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__heading' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_responsive_control(
			'heading_spacing',
			array(
				'label'      => esc_html__( 'فاصله پایین عنوان', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 80 ),
					'em' => array( 'min' => 0, 'max' => 5, 'step' => 0.1 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__heading' => 'margin-bottom: {{SIZE}}{{UNIT}};',
				),
			)
		);

		$this->add_control(
			'summary_style_heading',
			array(
				'label'     => esc_html__( 'کادر خلاصه امتیاز', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_control(
			'summary_background',
			array(
				'label'     => esc_html__( 'رنگ پس‌زمینه', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__summary' => 'background-color: {{VALUE}};',
				),
			)
		);

		$this->add_group_control(
			Group_Control_Border::get_type(),
			array(
				'name'     => 'summary_border',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__summary',
			)
		);

		$this->add_responsive_control(
			'summary_border_radius',
			array(
				'label'      => esc_html__( 'گردی گوشه‌ها', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%' ),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__summary' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);

		$this->add_responsive_control(
			'summary_padding',
			array(
				'label'      => esc_html__( 'فاصله داخلی', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__summary' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);

		$this->add_responsive_control(
			'summary_spacing',
			array(
				'label'      => esc_html__( 'فاصله پایین کادر', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 80 ),
					'em' => array( 'min' => 0, 'max' => 5, 'step' => 0.1 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__summary' => 'margin-bottom: {{SIZE}}{{UNIT}};',
				),
			)
		);

		$this->add_control(
			'score_style_heading',
			array(
				'label'     => esc_html__( 'عدد امتیاز', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'score_typography',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__score',
			)
		);

		$this->add_control(
			'score_color',
			array(
				'label'     => esc_html__( 'رنگ عدد امتیاز', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__score' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'stars_style_heading',
			array(
				'label'     => esc_html__( 'ستاره‌ها', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_control(
			'stars_color',
			array(
				'label'     => esc_html__( 'رنگ ستاره‌ها', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__stars, {{WRAPPER}} .mtal-suite-reviews__review-stars' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_responsive_control(
			'stars_size',
			array(
				'label'      => esc_html__( 'اندازه ستاره‌ها', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em' ),
				'range'      => array(
					'px' => array( 'min' => 8, 'max' => 60 ),
					'em' => array( 'min' => 0.5, 'max' => 4, 'step' => 0.1 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__stars, {{WRAPPER}} .mtal-suite-reviews__review-stars' => 'font-size: {{SIZE}}{{UNIT}};',
				),
			)
		);

		$this->add_control(
			'count_style_heading',
			array(
				'label'     => esc_html__( 'تعداد نظرات', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'count_typography',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__count',
			)
		);

		$this->add_control(
			'count_color',
			array(
				'label'     => esc_html__( 'رنگ تعداد نظرات', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__count' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'list_style_heading',
			array(
				'label'     => esc_html__( 'فهرست نظرات', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_responsive_control(
			'list_gap',
			array(
				'label'      => esc_html__( 'فاصله بین کارت‌ها', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 60 ),
					'em' => array( 'min' => 0, 'max' => 4, 'step' => 0.1 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__list' => 'gap: {{SIZE}}{{UNIT}};',
				),
			)
		);

		$this->add_control(
			'card_style_heading',
			array(
				'label'     => esc_html__( 'کارت هر نظر', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_control(
			'card_background',
			array(
				'label'     => esc_html__( 'رنگ پس‌زمینه کارت', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__item' => 'background-color: {{VALUE}};',
				),
			)
		);

		$this->add_group_control(
			Group_Control_Border::get_type(),
			array(
				'name'     => 'card_border',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__item',
			)
		);

		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => 'card_shadow',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__item',
			)
		);

		$this->add_responsive_control(
			'card_border_radius',
			array(
				'label'      => esc_html__( 'گردی گوشه‌های کارت', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%' ),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__item' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);

		$this->add_responsive_control(
			'card_padding',
			array(
				'label'      => esc_html__( 'فاصله داخلی کارت', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__item' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);

		$this->add_control(
			'review_title_style_heading',
			array(
				'label'     => esc_html__( 'عنوان هر نظر', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'review_title_typography',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__item-title',
			)
		);

		$this->add_control(
			'review_title_color',
			array(
				'label'     => esc_html__( 'رنگ عنوان نظر', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__item-title' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'meta_style_heading',
			array(
				'label'     => esc_html__( 'نام نویسنده و تاریخ', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'meta_typography',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__meta',
			)
		);

		$this->add_control(
			'meta_color',
			array(
				'label'     => esc_html__( 'رنگ نام و تاریخ', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__meta' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'avatar_style_heading',
			array(
				'label'     => esc_html__( 'تصویر نویسنده', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_responsive_control(
			'avatar_size',
			array(
				'label'      => esc_html__( 'اندازه تصویر', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array(
					'px' => array( 'min' => 20, 'max' => 100 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__avatar' => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};',
				),
			)
		);

		$this->add_responsive_control(
			'avatar_radius',
			array(
				'label'      => esc_html__( 'گردی تصویر (۰ تا ۵۰ درصد)', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( '%' ),
				'range'      => array(
					'%' => array( 'min' => 0, 'max' => 50 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__avatar' => 'border-radius: {{SIZE}}%;',
				),
			)
		);

		$this->add_control(
			'content_style_heading',
			array(
				'label'     => esc_html__( 'متن نظر', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'content_typography',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__content',
			)
		);

		$this->add_control(
			'content_color',
			array(
				'label'     => esc_html__( 'رنگ متن نظر', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__content' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'empty_style_heading',
			array(
				'label'     => esc_html__( 'پیام نبود نظر', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);

		$this->add_control(
			'empty_background',
			array(
				'label'     => esc_html__( 'رنگ پس‌زمینه پیام', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__empty' => 'background-color: {{VALUE}};',
				),
			)
		);

		$this->add_group_control(
			Group_Control_Border::get_type(),
			array(
				'name'     => 'empty_border',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__empty',
			)
		);

		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => 'empty_shadow',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__empty',
			)
		);

		$this->add_responsive_control(
			'empty_border_radius',
			array(
				'label'      => esc_html__( 'گردی گوشه‌های پیام', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%' ),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__empty' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);

		$this->add_responsive_control(
			'empty_padding',
			array(
				'label'      => esc_html__( 'فاصله داخلی پیام', 'mtal-persian-calendar' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array(
					'{{WRAPPER}} .mtal-suite-reviews__empty' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'empty_typography',
				'selector' => '{{WRAPPER}} .mtal-suite-reviews__empty',
			)
		);

		$this->add_control(
			'empty_color',
			array(
				'label'     => esc_html__( 'رنگ متن پیام', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__empty' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'empty_alignment',
			array(
				'label'     => esc_html__( 'تراز متن پیام', 'mtal-persian-calendar' ),
				'type'      => Controls_Manager::CHOOSE,
				'options'   => array(
					'right' => array(
						'title' => esc_html__( 'راست', 'mtal-persian-calendar' ),
						'icon'  => 'eicon-text-align-right',
					),
					'center' => array(
						'title' => esc_html__( 'وسط', 'mtal-persian-calendar' ),
						'icon'  => 'eicon-text-align-center',
					),
					'left' => array(
						'title' => esc_html__( 'چپ', 'mtal-persian-calendar' ),
						'icon'  => 'eicon-text-align-left',
					),
				),
				'selectors' => array(
					'{{WRAPPER}} .mtal-suite-reviews__empty' => 'text-align: {{VALUE}};',
				),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Resolve the independent suite connected to the current public source post.
	 */
	private function get_current_suite_id() {
		$post_id = absint( get_queried_object_id() );
		if ( ! $post_id || ! class_exists( 'MTAL_Suite_Identity_Resolver' ) ) {
			return 0;
		}
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return 0;
		}
		$suite_id = MTAL_Suite_Identity_Resolver::resolve( $post_id );
		return $suite_id && class_exists( 'MTAL_Suite_Display_Resolver' ) && MTAL_Suite_Display_Resolver::is_published( $suite_id ) ? $suite_id : 0;
	}

	protected function render() {
		if ( ! class_exists( 'MTAL_Suite_Reviews' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return;
		}

		$suite_id = $this->get_current_suite_id();
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
				echo '<div class="mtal-suite-reviews-empty">این ویجت را در صفحه متصل به یک سوئیت قرار دهید.</div>';
			}
			return;
		}

		$settings      = $this->get_settings_for_display();
		$heading       = isset( $settings['heading'] ) ? trim( (string) $settings['heading'] ) : '';
		$empty_message = isset( $settings['empty_message'] ) ? trim( (string) $settings['empty_message'] ) : '';
		$limit         = isset( $settings['review_count'] ) ? absint( $settings['review_count'] ) : 5;
		$limit         = max( 1, min( 20, $limit ) );
		$summary       = MTAL_Suite_Reviews::get_public_summary( $suite_id );
		$reviews       = MTAL_Suite_Reviews::get_public_reviews( $suite_id, $limit );
		$average       = isset( $summary['average'] ) ? (float) $summary['average'] : 0;
		$count         = isset( $summary['count'] ) ? absint( $summary['count'] ) : 0;
		$summary_star_fill = max( 0, min( 100, ( $average / 5 ) * 100 ) );

		if ( '' === $empty_message ) {
			$empty_message = esc_html__( 'هنوز نظری برای این سوئیت ثبت نشده است.', 'mtal-persian-calendar' );
		}
		?>
		<section class="mtal-suite-reviews" dir="rtl" aria-label="<?php echo esc_attr( '' !== $heading ? $heading : 'نقد و بررسی سوئیت' ); ?>">
			<style>
				.mtal-suite-reviews{width:100%;color:inherit}
				.mtal-suite-reviews__heading{margin:0 0 16px}
				.mtal-suite-reviews__summary{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0 0 20px;padding:14px 16px;border:1px solid #e5e7eb;border-radius:12px}
				.mtal-suite-reviews__score{font-size:26px;font-weight:700;line-height:1.2}
				.mtal-suite-reviews__stars{color:#d69e18;letter-spacing:2px;white-space:nowrap;background:linear-gradient(90deg,currentColor var(--mtal-rating-fill),#d1d5db var(--mtal-rating-fill));-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
				.mtal-suite-reviews__count{font-size:14px;opacity:.8}
				.mtal-suite-reviews__list{display:grid;gap:14px}
				.mtal-suite-reviews__item{padding:16px;border:1px solid #e5e7eb;border-radius:12px}
				.mtal-suite-reviews__item-title{margin:0 0 8px;font-size:16px}
				.mtal-suite-reviews__meta{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 10px;font-size:13px;opacity:.82}
				.mtal-suite-reviews__review-rating{display:inline-flex;align-items:center;gap:5px;direction:ltr;white-space:nowrap}
				.mtal-suite-reviews__review-stars{color:#d69e18;letter-spacing:1px;font-size:14px;line-height:1;background:linear-gradient(90deg,currentColor var(--mtal-rating-fill),#d1d5db var(--mtal-rating-fill));-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
				.mtal-suite-reviews__review-score{font-size:11px;opacity:.8}
				.mtal-suite-reviews__author{display:inline-flex;align-items:center;gap:8px}
				.mtal-suite-reviews__avatar{width:40px;height:40px;border-radius:50%;object-fit:cover}
				.mtal-suite-reviews__content{margin:0;line-height:1.9;white-space:normal;overflow-wrap:anywhere}
				.mtal-suite-reviews__manager-response{position:relative;display:flex;align-items:flex-start;gap:10px;margin:14px 0 0 18px;padding:12px 14px;border-inline-start:2px solid #9fb87c;border-radius:10px;background:#f3f6ec}
				.mtal-suite-reviews__manager-response-marker{display:inline-flex;flex:0 0 26px;width:26px;height:26px;align-items:center;justify-content:center;margin-top:2px;border-radius:50%;background:#637426;color:#fff;font-size:17px;line-height:1}
				.mtal-suite-reviews__manager-response-body{flex:1;min-width:0}
				.mtal-suite-reviews__manager-identity{display:flex;align-items:center;gap:8px;margin-bottom:7px;font-size:12px}
				.mtal-suite-reviews__manager-avatar{width:30px;height:30px;border-radius:50%;object-fit:cover}
				.mtal-suite-reviews__manager-response h5{margin:0 0 6px;font-size:13px;color:#424e19}
				.mtal-suite-reviews__manager-response-title{margin:0 0 5px;font-weight:600}
				.mtal-suite-reviews__manager-response-content{margin:0;line-height:1.9;white-space:pre-line;overflow-wrap:anywhere}
				@media(max-width:600px){.mtal-suite-reviews__manager-response{margin-inline-start:8px;padding:10px}}
				.mtal-suite-reviews__empty{padding:16px;border:1px dashed #d1d5db;border-radius:12px}
			</style>
			<?php if ( '' !== $heading ) : ?>
				<h3 class="mtal-suite-reviews__heading"><?php echo esc_html( $heading ); ?></h3>
			<?php endif; ?>

			<div class="mtal-suite-reviews__summary" aria-label="<?php echo esc_attr( sprintf( 'میانگین امتیاز %s از ۵ بر اساس %d نظر', number_format_i18n( $average, 2 ), $count ) ); ?>">
				<strong class="mtal-suite-reviews__score"><?php echo esc_html( number_format_i18n( $average, 2 ) ); ?><small> / ۵</small></strong>
				<span class="mtal-suite-reviews__stars" style="--mtal-rating-fill:<?php echo esc_attr( number_format( $summary_star_fill, 2, '.', '' ) ); ?>%" aria-hidden="true">★★★★★</span>
				<span class="mtal-suite-reviews__count"><?php echo esc_html( number_format_i18n( $count ) ); ?> نظر</span>
			</div>

			<?php if ( empty( $reviews ) ) : ?>
				<p class="mtal-suite-reviews__empty"><?php echo esc_html( $empty_message ); ?></p>
			<?php else : ?>
				<div class="mtal-suite-reviews__list">
					<?php foreach ( $reviews as $review ) : ?>
						<article class="mtal-suite-reviews__item">
							<?php if ( '' !== $review['title'] ) : ?>
								<h4 class="mtal-suite-reviews__item-title"><?php echo esc_html( $review['title'] ); ?></h4>
							<?php endif; ?>
							<div class="mtal-suite-reviews__meta">
								<span class="mtal-suite-reviews__author"><?php echo wp_kses_post( $review['avatar'] ); ?><span><?php echo esc_html( $review['author'] ); ?></span></span>
								<time><?php echo esc_html( $review['date'] ); ?></time>
								<?php if ( ! empty( $review['average'] ) ) : ?>
									<?php $review_star_fill = max( 0, min( 100, ( (float) $review['average'] / 5 ) * 100 ) ); ?>
									<span class="mtal-suite-reviews__review-rating" aria-label="<?php echo esc_attr( sprintf( 'امتیاز %s از ۵', number_format_i18n( (float) $review['average'], 2 ) ) ); ?>">
										<span class="mtal-suite-reviews__review-stars" style="--mtal-rating-fill:<?php echo esc_attr( number_format( $review_star_fill, 2, '.', '' ) ); ?>%" aria-hidden="true">★★★★★</span>
										<span class="mtal-suite-reviews__review-score"><?php echo esc_html( number_format_i18n( (float) $review['average'], 2 ) ); ?></span>
									</span>
								<?php endif; ?>
							</div>
							<p class="mtal-suite-reviews__content"><?php echo nl2br( esc_html( $review['content'] ) ); ?></p>
							<?php if ( ! empty( $review['manager_response'] ) ) : ?>
								<?php $manager_response = $review['manager_response']; ?>
								<section class="mtal-suite-reviews__manager-response" aria-label="پاسخ مدیر اقامتگاه">
									<span class="mtal-suite-reviews__manager-response-marker" aria-hidden="true">↶</span>
									<div class="mtal-suite-reviews__manager-response-body">
										<div class="mtal-suite-reviews__manager-identity"><?php echo wp_kses_post( str_replace( 'mtal-manager-review-response__avatar', 'mtal-suite-reviews__manager-avatar', $manager_response['manager_avatar'] ) ); ?><strong><?php echo esc_html( $manager_response['manager_name'] ); ?></strong></div>
										<h5>پاسخ مدیر اقامتگاه</h5>
										<?php if ( '' !== $manager_response['title'] ) : ?><p class="mtal-suite-reviews__manager-response-title"><?php echo esc_html( $manager_response['title'] ); ?></p><?php endif; ?>
										<p class="mtal-suite-reviews__manager-response-content"><?php echo nl2br( esc_html( $manager_response['content'] ) ); ?></p>
									</div>
								</section>
							<?php endif; ?>
						</article>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}
}
