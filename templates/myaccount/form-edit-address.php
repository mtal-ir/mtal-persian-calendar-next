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

<form method="post" action="<?php echo esc_url( $form_action ); ?>" novalidate>

	<h2><?php echo apply_filters( 'woocommerce_my_account_edit_address_title', $page_title, $load_address ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></h2>

	<div class="woocommerce-address-fields">
		<?php do_action( "woocommerce_before_edit_address_form_{$load_address}" ); ?>

		<div class="woocommerce-address-fields__field-wrapper">
			<?php
			foreach ( $address as $key => $field ) {
				woocommerce_form_field( $key, $field, wc_get_post_data_by_key( $key, $field['value'] ) );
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
