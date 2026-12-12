<?php
/**
 * Remove only MTAL Booking-owned custom database tables when explicitly enabled.
 *
 * The option is intentionally disabled by default. Deactivation never runs this file.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( 'yes' !== get_option( 'mtal_delete_tables_on_uninstall', 'no' ) ) {
	return;
}

global $wpdb;

$mtal_owned_tables = array(
	$wpdb->prefix . 'mtal_booking_holds',
	$wpdb->prefix . 'mtal_booking_events',
	$wpdb->prefix . 'mtal_notifications',
	$wpdb->prefix . 'mtal_sms_logs',
);

foreach ( $mtal_owned_tables as $table_name ) {
	// Table names are constructed exclusively from the trusted WordPress DB prefix
	// and fixed MTAL-owned suffixes; no user input is used here.
	$wpdb->query( "DROP TABLE IF EXISTS `{$table_name}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
}
