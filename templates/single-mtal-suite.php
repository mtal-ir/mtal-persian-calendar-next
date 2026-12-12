<?php
/**
 * Theme-compatible, plugin-owned single template for native MTAL suites.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$suite_id = get_queried_object_id();
$suite = get_post( $suite_id );
if ( $suite ) {
	$GLOBALS['post'] = $suite; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $suite );
}
$display = class_exists( 'MTAL_Suite_Display_Resolver' ) ? MTAL_Suite_Display_Resolver::get_data( $suite_id ) : false;
get_header();
?>
<main id="primary" class="site-main mtal-suite-single" dir="rtl">
	<?php if ( $suite && $display && ! empty( $display['is_published'] ) ) : ?>
		<article id="mtal-suite-<?php echo esc_attr( $suite_id ); ?>" <?php post_class( 'mtal-suite-single__article', $suite_id ); ?>>
			<header class="mtal-suite-single__header">
				<h1 class="mtal-suite-single__title"><?php echo esc_html( $display['title'] ); ?></h1>
			</header>
			<?php if ( ! empty( $display['image_url'] ) ) : ?>
				<figure class="mtal-suite-single__image">
					<img src="<?php echo esc_url( $display['image_url'] ); ?>" alt="<?php echo esc_attr( $display['title'] ); ?>">
				</figure>
			<?php endif; ?>
			<?php if ( ! empty( $display['description'] ) ) : ?>
				<div class="mtal-suite-single__description">
					<?php echo apply_filters( 'the_content', $display['description'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			<?php endif; ?>
			<section class="mtal-suite-single__booking" aria-labelledby="mtal-suite-booking-title">
				<h2 id="mtal-suite-booking-title">انتخاب تاریخ و ثبت درخواست رزرو</h2>
				<?php echo do_shortcode( '[mtal_suite_calendar suite_id="' . absint( $suite_id ) . '"]' ); ?>
			</section>
		</article>
	<?php else : ?>
		<div class="mtal-suite-single__unavailable" role="status">این سوئیت در حال حاضر برای نمایش عمومی در دسترس نیست.</div>
	<?php endif; ?>
</main>
<?php
wp_reset_postdata();
get_footer();
