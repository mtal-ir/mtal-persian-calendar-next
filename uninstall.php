<?php
/**
 * Remove MTAL Booking-owned data only when the administrator explicitly opts in.
 * WooCommerce orders/payments, user accounts, site content and third-party data
 * are intentionally preserved.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
if ( 'yes' !== get_option( 'mtal_delete_tables_on_uninstall', 'no' ) ) {
	return;
}
global $wpdb;

/* Remove only the fifteen custom tables owned by MTAL Booking. */
$mtal_owned_tables = array(
	$wpdb->prefix . 'mtal_booking_holds',
	$wpdb->prefix . 'mtal_booking_events',
	$wpdb->prefix . 'mtal_notifications',
	$wpdb->prefix . 'mtal_sms_logs',
	$wpdb->prefix . 'mtal_customers',
	$wpdb->prefix . 'mtal_customer_audit',
	$wpdb->prefix . 'mtal_customer_accounts',
	$wpdb->prefix . 'mtal_customer_identity_operations',
	$wpdb->prefix . 'mtal_account_otp_challenges',
	$wpdb->prefix . 'mtal_account_otp_audit',
	$wpdb->prefix . 'mtal_account_otp_flows',
	$wpdb->prefix . 'mtal_account_otp_limits',
	$wpdb->prefix . 'mtal_manual_bookings',
	$wpdb->prefix . 'mtal_manual_booking_payments',
	$wpdb->prefix . 'mtal_stay_history',
);
foreach ( $mtal_owned_tables as $table_name ) {
	$wpdb->query( "DROP TABLE IF EXISTS `{$table_name}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/* Clear every queued MTAL lifecycle, notification and booking-expiry event. */
$mtal_cron_hooks = array(
	'mtal_booking_lifecycle_event',
	'mtal_booking_lifecycle_recovery',
	'mtal_booking_event_dispatch_retry',
	'mtal_booking_notification_worker',
	'mtal_booking_expire_order',
	'mtal_booking_retry_payment_confirmation',
);
if ( function_exists( 'wp_unschedule_hook' ) ) {
	foreach ( $mtal_cron_hooks as $cron_hook ) {
		// Remove all scheduled instances, including events carrying order/event arguments.
		wp_unschedule_hook( $cron_hook );
	}
}

/* Delete canonical MTAL suite posts, including drafts and trashed records. */
$suite_ids = get_posts(
	array(
		'post_type'              => 'mtal_suite',
		'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future', 'trash', 'auto-draft' ),
		'posts_per_page'         => -1,
		'fields'                 => 'ids',
		'no_found_rows'          => true,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
	)
);
foreach ( $suite_ids as $suite_id ) {
	wp_delete_post( absint( $suite_id ), true );
}

/* Remove MTAL-prefixed metadata from legacy content, never from WooCommerce orders/refunds. */
$mtal_meta_like = $wpdb->esc_like( '_mtal_' ) . '%';
$wpdb->query(
	$wpdb->prepare(
		"DELETE postmeta FROM {$wpdb->postmeta} AS postmeta
		 INNER JOIN {$wpdb->posts} AS posts ON posts.ID = postmeta.post_id
		 WHERE postmeta.meta_key LIKE %s
		 AND posts.post_type NOT IN ('shop_order', 'shop_order_refund', 'shop_order_placehold')",
		$mtal_meta_like
	)
); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/* Remove only the MTAL role; keep every user account and all other roles. */
$mtal_role = 'mtal_accommodation_manager';
if ( function_exists( 'get_users' ) && class_exists( 'WP_User' ) ) {
	$manager_ids = get_users( array( 'role' => $mtal_role, 'fields' => 'ID', 'number' => -1 ) );
	foreach ( $manager_ids as $manager_id ) {
		$user = new WP_User( absint( $manager_id ) );
		$user->remove_role( $mtal_role );
		if ( empty( $user->roles ) ) {
			$user->set_role( 'subscriber' );
		}
	}
}
if ( function_exists( 'remove_role' ) ) {
	remove_role( $mtal_role );
}

/* Remove only MTAL capabilities added to the administrator role. */
$administrator = function_exists( 'get_role' ) ? get_role( 'administrator' ) : false;
if ( $administrator ) {
	$mtal_capabilities = array(
		'manage_mtal_suite_content',
		'edit_mtal_suite',
		'read_mtal_suite',
		'delete_mtal_suite',
		'edit_mtal_suites',
		'edit_others_mtal_suites',
		'publish_mtal_suites',
		'read_private_mtal_suites',
		'delete_mtal_suites',
		'delete_private_mtal_suites',
		'delete_published_mtal_suites',
		'delete_others_mtal_suites',
		'edit_private_mtal_suites',
		'edit_published_mtal_suites',
	);
	foreach ( $mtal_capabilities as $capability ) {
		$administrator->remove_cap( $capability );
	}
}

/* Revert only MTAL's Elementor CPT support entry; preserve every other CPT. */
$elementor_cpt_support = get_option( 'elementor_cpt_support', false );
if ( is_array( $elementor_cpt_support ) && in_array( 'mtal_suite', $elementor_cpt_support, true ) ) {
	$elementor_cpt_support = array_values( array_diff( $elementor_cpt_support, array( 'mtal_suite' ) ) );
	update_option( 'elementor_cpt_support', $elementor_cpt_support );
}

/* Remove MTAL-owned transient/cache entries without clearing other plugins' caches. */
$mtal_option_patterns = array(
	$wpdb->esc_like( 'mtal_lifecycle_event_lock_' ) . '%',
	$wpdb->esc_like( 'mtal_booking_lifecycle_recovery_lock' ),
);
foreach ( $mtal_option_patterns as $pattern ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

$mtal_transient_patterns = array(
	$wpdb->esc_like( '_transient_mtal_' ) . '%',
	$wpdb->esc_like( '_transient_timeout_mtal_' ) . '%',
);
foreach ( $mtal_transient_patterns as $pattern ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/* Explicit inventory of MTAL-owned options and migration/schema markers. */
$mtal_options = array(
	'mtal_delete_tables_on_uninstall',
	'mtal_suite_source_settings',
	'_mtal_suite_rewrite_flush_pending',
	'_mtal_suite_rewrite_version',
	'_mtal_suite_calendar_migration_v1',
	'_mtal_suite_calendar_migration_v2',
	'_mtal_suite_calendar_migration_v3',
	'mtal_booking_sms_enabled',
	'mtal_booking_sms_patterns',
	'mtal_booking_sms_audiences',
	'mtal_booking_sms_texts',
	'mtal_payamito_sms_credentials',
	'mtal_booking_lifecycle_settings',
	'mtal_booking_lifecycle_recovery_page',
	'mtal_notifications_db_version',
	'mtal_booking_events_db_version',
	'mtal_sms_logs_db_version',
	'mtal_customer_registry_db_version',
	'mtal_account_otp_db_version',
	'mtal_account_otp_ttl_seconds',
	'mtal_notification_email_route',
	'mtal_notification_otp_sms_template',
	'mtal_notification_otp_email_template',
	'mtal_notification_otp_email_subject',
	'mtal_manual_booking_db_version',
	'mtal_customer_reviews_rewrite_version',
	'mtal_suite_review_management_rewrite_version',
	'mtal_my_account_suites_rewrite_version',
	'mtal_my_account_bookings_rewrite_version',
	'mtal_customer_bookings_rewrite_version',
);
foreach ( $mtal_options as $option_name ) {
	delete_option( $option_name );
}
