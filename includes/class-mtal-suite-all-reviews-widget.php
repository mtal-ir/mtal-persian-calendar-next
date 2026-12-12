<?php
/**
 * Compact trigger and shared modal for all public reviews of the current MTAL suite.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;
use Elementor\Widget_Base;

final class MTAL_Suite_All_Reviews_Widget extends Widget_Base {

	public function get_name() {
		return 'mtal_suite_all_reviews';
	}

	public function get_title() {
		return esc_html__( 'همه نظرات سوئیت', 'mtal-persian-calendar' );
	}

	public function get_icon() {
		return 'eicon-comments';
	}

	public function get_categories() {
		return array( 'mtal-booking' );
	}

	protected function register_controls() {
		$this->start_controls_section( 'section_content', array(
			'label' => esc_html__( 'تنظیمات نمایش همه نظرات', 'mtal-persian-calendar' ),
			'tab'   => Controls_Manager::TAB_CONTENT,
		) );

		$this->add_control( 'button_text', array(
			'label'       => esc_html__( 'متن دکمه', 'mtal-persian-calendar' ),
			'type'        => Controls_Manager::TEXT,
			'default'     => esc_html__( 'مشاهده همه نظرات', 'mtal-persian-calendar' ),
			'label_block' => true,
			'dynamic'     => array( 'active' => true ),
			'description' => esc_html__( 'می‌توانید از عنوان سوئیت و شورت‌کدهای [mtal_suite_title]، [mtal_reviews_count] و [mtal_reviews_average] استفاده کنید.', 'mtal-persian-calendar' ),
		) );

		$this->add_control( 'button_icon', array(
			'label'   => esc_html__( 'آیکن دکمه', 'mtal-persian-calendar' ),
			'type'    => Controls_Manager::ICONS,
			'default' => array( 'value' => 'fas fa-comments', 'library' => 'fa-solid' ),
		) );

		$this->add_control( 'show_summary', array(
			'label'        => esc_html__( 'نمایش خلاصه امتیاز و تعداد نظرات', 'mtal-persian-calendar' ),
			'type'         => Controls_Manager::SWITCHER,
			'label_on'     => esc_html__( 'نمایش', 'mtal-persian-calendar' ),
			'label_off'    => esc_html__( 'مخفی', 'mtal-persian-calendar' ),
			'return_value' => 'yes',
			'default'      => 'yes',
		) );

		$this->add_control( 'show_average', array(
			'label'        => esc_html__( 'نمایش میانگین امتیاز', 'mtal-persian-calendar' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => 'yes',
			'condition'    => array( 'show_summary' => 'yes' ),
		) );

		$this->add_control( 'show_count', array(
			'label'        => esc_html__( 'نمایش تعداد نظرات', 'mtal-persian-calendar' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => 'yes',
			'condition'    => array( 'show_summary' => 'yes' ),
		) );

		$this->add_control( 'modal_title', array(
			'label'       => esc_html__( 'عنوان پنجره نظرات', 'mtal-persian-calendar' ),
			'type'        => Controls_Manager::TEXT,
			'default'     => esc_html__( 'نظرات مهمانان', 'mtal-persian-calendar' ),
			'label_block' => true,
			'dynamic'     => array( 'active' => true ),
		) );

		$this->add_control( 'per_page', array(
			'label'       => esc_html__( 'تعداد نظرات در مودال (۰ = همه نظرات)', 'mtal-persian-calendar' ),
			'type'        => Controls_Manager::NUMBER,
			'min'         => 0,
			'max'         => 20,
			'step'        => 1,
			'default'     => 0,
			'description' => esc_html__( 'با مقدار صفر، همه نظرات تأییدشده در یک بار بارگذاری نمایش داده می‌شوند؛ مقادیر ۵ تا ۲۰ صفحه‌بندی را فعال می‌کنند.', 'mtal-persian-calendar' ),
		) );

		$this->end_controls_section();

		$this->start_controls_section( 'section_button_style', array(
			'label' => esc_html__( 'استایل دکمه', 'mtal-persian-calendar' ),
			'tab'   => Controls_Manager::TAB_STYLE,
		) );

		$this->add_group_control( Group_Control_Typography::get_type(), array(
			'name' => 'button_typography',
			'selector' => '{{WRAPPER}} .mtal-all-reviews__trigger',
		) );

		$this->add_responsive_control( 'button_icon_size', array(
			'label' => esc_html__( 'اندازه آیکن دکمه', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::SLIDER,
			'size_units' => array( 'px', 'em' ),
			'range' => array(
				'px' => array( 'min' => 8, 'max' => 48 ),
				'em' => array( 'min' => 0.5, 'max' => 2.5, 'step' => 0.1 ),
			),
			'default' => array( 'unit' => 'em', 'size' => 1 ),
			'selectors' => array(
				'{{WRAPPER}} .mtal-all-reviews__button-icon' => 'font-size: {{SIZE}}{{UNIT}};',
			),
		) );

		$this->add_control( 'button_color', array(
			'label' => esc_html__( 'رنگ متن و آیکن', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::COLOR,
			'selectors' => array( '{{WRAPPER}} .mtal-all-reviews__trigger' => 'color: {{VALUE}};' ),
		) );

		$this->add_control( 'button_background', array(
			'label' => esc_html__( 'رنگ پس‌زمینه', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::COLOR,
			'selectors' => array( '{{WRAPPER}} .mtal-all-reviews__trigger' => 'background-color: {{VALUE}};' ),
		) );

		$this->add_group_control( Group_Control_Border::get_type(), array(
			'name' => 'button_border',
			'selector' => '{{WRAPPER}} .mtal-all-reviews__trigger',
		) );

		$this->add_group_control( Group_Control_Box_Shadow::get_type(), array(
			'name' => 'button_shadow',
			'selector' => '{{WRAPPER}} .mtal-all-reviews__trigger',
		) );

		$this->add_responsive_control( 'button_radius', array(
			'label' => esc_html__( 'گردی گوشه‌ها', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::DIMENSIONS,
			'size_units' => array( 'px', '%' ),
			'selectors' => array( '{{WRAPPER}} .mtal-all-reviews__trigger' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
		) );

		$this->add_responsive_control( 'button_padding', array(
			'label' => esc_html__( 'فاصله داخلی دکمه', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::DIMENSIONS,
			'size_units' => array( 'px', 'em' ),
			'selectors' => array( '{{WRAPPER}} .mtal-all-reviews__trigger' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
		) );

		$this->end_controls_section();

		$this->start_controls_section( 'section_summary_style', array(
			'label' => esc_html__( 'استایل اطلاعات خلاصه', 'mtal-persian-calendar' ),
			'tab'   => Controls_Manager::TAB_STYLE,
		) );

		$this->add_group_control( Group_Control_Typography::get_type(), array(
			'name' => 'summary_typography',
			'selector' => '{{WRAPPER}} .mtal-all-reviews__summary',
		) );

		$this->add_control( 'summary_color', array(
			'label' => esc_html__( 'رنگ اطلاعات', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::COLOR,
			'selectors' => array( '{{WRAPPER}} .mtal-all-reviews__summary' => 'color: {{VALUE}};' ),
		) );

		$this->add_control( 'summary_icon_color', array(
			'label' => esc_html__( 'رنگ آیکن‌ها', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::COLOR,
			'selectors' => array(
				'{{WRAPPER}} .mtal-all-reviews__average-icon' => 'color: {{VALUE}};',
				'{{WRAPPER}} .mtal-all-reviews__count-icon' => 'color: {{VALUE}};',
			),
		) );

		$this->add_responsive_control( 'summary_gap', array(
			'label' => esc_html__( 'فاصله بین اطلاعات', 'mtal-persian-calendar' ),
			'type' => Controls_Manager::SLIDER,
			'size_units' => array( 'px', 'em' ),
			'range' => array( 'px' => array( 'min' => 0, 'max' => 40 ), 'em' => array( 'min' => 0, 'max' => 3, 'step' => 0.1 ) ),
			'selectors' => array( '{{WRAPPER}} .mtal-all-reviews__summary' => 'gap: {{SIZE}}{{UNIT}};' ),
		) );

		$this->end_controls_section();
	}

	/**
	 * Resolve the independent MTAL suite connected to the current public page.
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

	/**
	 * Replace only the documented MTAL tokens; do not execute arbitrary shortcodes.
	 */
	private function render_button_text( $template, $suite_id, $summary ) {
		$title = class_exists( 'MTAL_Suite_Display_Resolver' )
			? MTAL_Suite_Display_Resolver::get_title( $suite_id )
			: get_the_title( $suite_id );
		$tokens = array(
			'[mtal_suite_title]'     => $title,
			'[mtal_reviews_count]'   => number_format_i18n( absint( $summary['count'] ) ),
			'[mtal_reviews_average]' => number_format_i18n( (float) $summary['average'], 2 ),
		);
		return strtr( (string) $template, $tokens );
	}

	protected function render() {
		if ( ! class_exists( 'MTAL_Suite_Reviews' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return;
		}

		$suite_id = $this->get_current_suite_id();
		if ( ! $suite_id || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) {
			if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
				echo '<div class="mtal-all-reviews__notice">این ویجت را در صفحه متصل به یک سوئیت قرار دهید.</div>';
			}
			return;
		}

		$settings = $this->get_settings_for_display();
		$summary = MTAL_Suite_Reviews::get_public_summary( $suite_id );
		$count   = isset( $summary['count'] ) ? absint( $summary['count'] ) : 0;
		if ( ! $count ) {
			if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
				echo '<div class="mtal-all-reviews__notice">پس از انتشار اولین نظر تأییدشده، دکمه نمایش داده می‌شود.</div>';
			}
			return;
		}

		$text = isset( $settings['button_text'] ) ? $this->render_button_text( $settings['button_text'], $suite_id, $summary ) : 'مشاهده همه نظرات';
		$text = trim( $text ) ? $text : 'مشاهده همه نظرات';
		$modal_title = isset( $settings['modal_title'] ) ? $this->render_button_text( $settings['modal_title'], $suite_id, $summary ) : 'نظرات مهمانان';
		$per_page = isset( $settings['per_page'] ) ? absint( $settings['per_page'] ) : 0;
		if ( $per_page > 0 ) {
			$per_page = max( 5, min( 20, $per_page ) );
		}

		wp_enqueue_style( 'mtal-all-reviews-modal' );
		wp_enqueue_script( 'mtal-all-reviews-modal' );
		$needs_modal = true;
		if ( $needs_modal ) {
			add_action( 'wp_footer', array( __CLASS__, 'render_shared_modal' ), 99 );
		}

		echo '<div class="mtal-all-reviews" dir="rtl">';
		echo '<button type="button" class="mtal-all-reviews__trigger" data-suite-id="' . esc_attr( $suite_id ) . '" data-modal-title="' . esc_attr( $modal_title ) . '" data-per-page="' . esc_attr( $per_page ) . '" aria-haspopup="dialog">';
		if ( ! empty( $settings['button_icon']['value'] ) ) {
			$button_icon_html = \Elementor\Icons_Manager::render_icon( $settings['button_icon'], array( 'aria-hidden' => 'true' ) );
			if ( is_string( $button_icon_html ) && '' !== $button_icon_html ) {
				echo '<span class="mtal-all-reviews__button-icon">' . $button_icon_html . '</span>';
			}
		}
		echo '<span>' . esc_html( $text ) . '</span></button>';

		if ( 'yes' === ( isset( $settings['show_summary'] ) ? $settings['show_summary'] : 'yes' ) ) {
			echo '<div class="mtal-all-reviews__summary" aria-label="' . esc_attr( sprintf( 'میانگین امتیاز %s از ۵، %d نظر', number_format_i18n( (float) $summary['average'], 2 ), $count ) ) . '">';
			if ( 'yes' === ( isset( $settings['show_average'] ) ? $settings['show_average'] : 'yes' ) ) {
				echo '<span class="mtal-all-reviews__summary-item"><span class="mtal-all-reviews__average-icon" aria-hidden="true">★</span> ' . esc_html( number_format_i18n( (float) $summary['average'], 2 ) ) . ' از ۵</span>';
			}
			if ( 'yes' === ( isset( $settings['show_count'] ) ? $settings['show_count'] : 'yes' ) ) {
				echo '<span class="mtal-all-reviews__summary-item"><span class="mtal-all-reviews__count-icon" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-5 4v-4.5a2.5 2.5 0 0 1-1-2z"/></svg></span> ' . esc_html( number_format_i18n( $count ) ) . ' نظر</span>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * One shared dialog is printed regardless of how many widget instances exist.
	 */
	public static function render_shared_modal() {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		?>
		<div class="mtal-reviews-modal" id="mtal-reviews-modal" hidden>
			<div class="mtal-reviews-modal__backdrop" data-mtal-modal-close></div>
			<section class="mtal-reviews-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="mtal-reviews-modal-title" tabindex="-1">
				<header class="mtal-reviews-modal__header">
					<h2 id="mtal-reviews-modal-title">نظرات مهمانان</h2>
					<button type="button" class="mtal-reviews-modal__close" data-mtal-modal-close aria-label="بستن پنجره">×</button>
				</header>
				<div class="mtal-reviews-modal__summary" aria-live="polite"></div>
				<div class="mtal-reviews-modal__list" aria-live="polite"></div>
				<p class="mtal-reviews-modal__status" role="status"></p>
				<button type="button" class="mtal-reviews-modal__more" hidden>نمایش نظرات بیشتر</button>
			</section>
		</div>
		<?php
	}
}
