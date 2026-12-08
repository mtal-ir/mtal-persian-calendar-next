<?php
/**
 * MTAL account address form.
 *
 * Based on WooCommerce's form-edit-address.php template (9.3.0).
 * The explicit action URL ensures the core handler receives the billing
 * address endpoint on submission, including when the form is first displayed
 * on the address overview endpoint.
 *
 * @package WooCommerce\Templates
 * @version 9.3.0
 */

defined( 'ABSPATH' ) || exit;

$page_title = ( 'billing' === $load_address ) ? esc_html__( 'Billing address', 'woocommerce' ) : esc_html__( 'Shipping address', 'woocommerce' );
$form_action = wc_get_endpoint_url( 'edit-address', $load_address, wc_get_page_permalink( 'myaccount' ) );

do_action( 'woocommerce_before_edit_account_address_form' );
?>

<section class="mtal-account-address">
	<div class="mtal-account-address__intro">
		<h2>نشانی مشتری (اختیاری)</h2>
		<p>ثبت نشانی کاملاً اختیاری است. گاهی ممکن است مسافری وسیله‌ای را در محل اقامت جا بگذارد یا پس از پایان اقامت، نیاز به ارسال وسیله‌ای برای او داشته باشیم. در چنین شرایطی، داشتن نشانی شما به ما کمک می‌کند هماهنگی‌های لازم را راحت‌تر انجام دهیم.</p>
		<span class="mtal-account-address__optional-note">تکمیل این بخش کاملاً اختیاری است</span>
	</div>

	<form method="post" action="<?php echo esc_url( $form_action ); ?>" novalidate>

	<h2><?php echo apply_filters( 'woocommerce_my_account_edit_address_title', $page_title, $load_address ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></h2>

	<div class="woocommerce-address-fields">
		<?php do_action( "woocommerce_before_edit_address_form_{$load_address}" ); ?>

		<div class="woocommerce-address-fields__field-wrapper">
			<h3 class="mtal-address-section-title">اطلاعات گیرنده</h3>
			<?php
			$user_id = get_current_user_id();
			$readonly_identity_fields = array(
				'first_name' => array(
					'label' => 'نام',
					'value' => get_user_meta( $user_id, 'first_name', true ),
				),
				'last_name' => array(
					'label' => 'نام خانوادگی',
					'value' => get_user_meta( $user_id, 'last_name', true ),
				),
				'phone' => array(
					'label' => 'شماره تماس',
					'value' => get_user_meta( $user_id, 'phone', true ),
				),
			);

			foreach ( $readonly_identity_fields as $key => $field ) :
				$field_id = 'mtal_account_identity_' . $key;
				?>
				<p class="form-row form-row-wide mtal-account-address__readonly-field">
					<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
					<input
						type="text"
						id="<?php echo esc_attr( $field_id ); ?>"
						value="<?php echo esc_attr( (string) $field['value'] ); ?>"
						readonly
						aria-readonly="true"
					/>
				</p>
			<?php endforeach; ?>

			<h3 class="mtal-address-section-title">نشانی</h3>
			<?php
			foreach ( $address as $key => $field ) {
				// The account address form must not repeat the customer's primary identity fields.
				if ( in_array( $key, array( 'billing_first_name', 'billing_last_name', 'billing_phone' ), true ) ) {
					continue;
				}

				$field_value = wc_get_post_data_by_key( $key, $field['value'] );

				// Default only an unset billing country in this MTAL account form.
				// Keep any saved country or submitted value unchanged.
				if ( 'billing_country' === $key && '' === (string) $field_value ) {
					$field_value = 'IR';
				}

				woocommerce_form_field( $key, $field, $field_value );
			}
			?>
		</div>

		<?php do_action( "woocommerce_after_edit_address_form_{$load_address}" ); ?>

		<p>
			<button type="submit" class="button<?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>" name="save_address" value="<?php esc_attr_e( 'Save address', 'woocommerce' ); ?>">ذخیره نشانی</button>
			<?php wp_nonce_field( 'woocommerce-edit_address', 'woocommerce-edit-address-nonce' ); ?>
			<input type="hidden" name="action" value="edit_address" />
		</p>
	</div>

</form>

<?php do_action( 'woocommerce_after_edit_account_address_form' ); ?>
</section>
