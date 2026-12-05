<?php
/**
 * MTAL single optional customer address endpoint.
 *
 * The standard WooCommerce billing address form is reused for field rendering,
 * country/state behavior, nonce handling, validation, and customer storage.
 *
 * @package MTAL
 */

defined( 'ABSPATH' ) || exit;
?>

<section class="mtal-account-address">
	<div class="mtal-account-address__intro">
		<h2>نشانی مشتری (اختیاری)</h2>
		<p>ثبت نشانی کاملاً اختیاری است. گاهی ممکن است مسافری وسیله‌ای را در محل اقامت جا بگذارد یا پس از پایان اقامت، نیاز به ارسال وسیله‌ای برای او داشته باشیم. در چنین شرایطی، داشتن نشانی شما به ما کمک می‌کند هماهنگی‌های لازم را راحت‌تر انجام دهیم.</p>
		<span class="mtal-account-address__optional-note">تکمیل این بخش کاملاً اختیاری است</span>
	</div>

	<?php
	if ( class_exists( 'WC_Shortcode_My_Account' ) ) {
		WC_Shortcode_My_Account::edit_address( 'billing' );
	}
	?>
</section>
