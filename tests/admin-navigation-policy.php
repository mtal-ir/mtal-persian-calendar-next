<?php
/**
 * Static policy checks for the MTAL-only admin navigation reorganization.
 */
function mtal_admin_nav_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: " . $message . PHP_EOL );
		exit( 1 );
	}
}

$menu = file_get_contents( __DIR__ . '/../includes/class-mtal-admin-menu.php' );
mtal_admin_nav_assert( false !== strpos( $menu, "add_action( 'admin_menu', array( __CLASS__, 'register_section_navigation' ), 999 )" ), 'section navigation runs after MTAL screen registration' );
foreach ( array(
	'mtal-section-bookings',
	'mtal-section-suites',
	'mtal-section-messaging',
	'mtal-section-identity',
	'mtal-section-settings',
) as $slug ) {
	mtal_admin_nav_assert( false !== strpos( $menu, $slug ), 'section exists: ' . $slug );
}
foreach ( array(
	'mtal-booking-management',
	'mtal-suite-management',
	'mtal-suite-content',
	'mtal-booking-settings',
	'mtal-account-email-settings',
	'mtal-customer-identity',
	'mtal-account-auth-settings',
	'mtal-diagnostics',
) as $slug ) {
	mtal_admin_nav_assert( false !== strpos( $menu, $slug ), 'existing screen remains linked: ' . $slug );
}
mtal_admin_nav_assert( false !== strpos( $menu, "remove_submenu_page( self::PAGE_SLUG, \$slug )" ), 'only submenu links under the MTAL parent are removed' );
mtal_admin_nav_assert( false === strpos( $menu, 'remove_menu_page(' ), 'no top-level WordPress or WooCommerce menu is removed' );
mtal_admin_nav_assert( false === strpos( $menu, "remove_submenu_page( 'woocommerce" ), 'no WooCommerce submenu is modified' );
mtal_admin_nav_assert( false !== strpos( $menu, "current_user_can( 'manage_options' )" ), 'administrator-only section guards remain' );
mtal_admin_nav_assert( false !== strpos( $menu, 'MTAL_Booking_Admin::current_user_can_manage_bookings()' ), 'booking and suite section access uses the existing MTAL capability gate' );

echo "MTAL admin navigation policy checks: PASS" . PHP_EOL;
