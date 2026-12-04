<?php
/**
 * Minimal WooCommerce account dashboard template for MTAL Booking.
 *
 * The MTAL dashboard callback renders the greeting and account content.
 * Keep WooCommerce extension hooks available without its default welcome copy.
 *
 * @package MTAL_Persian_Calendar
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_account_dashboard' );
do_action( 'woocommerce_before_my_account' );
