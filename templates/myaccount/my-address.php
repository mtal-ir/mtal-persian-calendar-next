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

if ( class_exists( 'WC_Shortcode_My_Account' ) ) {
	WC_Shortcode_My_Account::edit_address( 'billing' );
}
