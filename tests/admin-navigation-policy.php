<?php
/**
 * Static and isolated registration checks for the MTAL-only admin navigation.
 */
define( 'ABSPATH', '/' );
define( 'MTAL_PC_PATH', dirname( __DIR__ ) . '/' );
$GLOBALS['mtal_nav_submenus'] = array();
$GLOBALS['mtal_nav_registered_pages'] = array();

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon = '', $position = null ) {
	$GLOBALS['mtal_nav_registered_pages'][ $menu_slug ] = true;
}
function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '' ) {
	$GLOBALS['mtal_nav_registered_pages'][ $menu_slug ] = true;
	if ( ! isset( $GLOBALS['mtal_nav_submenus'][ $parent_slug ] ) ) {
		$GLOBALS['mtal_nav_submenus'][ $parent_slug ] = array();
	}
	$GLOBALS['mtal_nav_submenus'][ $parent_slug ][] = array( $menu_slug, $capability, $menu_title, $page_title, $callback );
	return $parent_slug . '_page_' . $menu_slug;
}
function remove_submenu_page( $parent_slug, $menu_slug ) {
	if ( empty( $GLOBALS['mtal_nav_submenus'][ $parent_slug ] ) ) {
		return false;
	}
	foreach ( $GLOBALS['mtal_nav_submenus'][ $parent_slug ] as $index => $item ) {
		if ( isset( $item[0] ) && $menu_slug === $item[0] ) {
			unset( $GLOBALS['mtal_nav_submenus'][ $parent_slug ][ $index ] );
			$GLOBALS['mtal_nav_submenus'][ $parent_slug ] = array_values( $GLOBALS['mtal_nav_submenus'][ $parent_slug ] );
			return $item;
		}
	}
	return false;
}
function current_user_can( $capability ) { return true; }

function mtal_admin_nav_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: " . $message . PHP_EOL );
		exit( 1 );
	}
}

require_once __DIR__ . '/../includes/class-mtal-admin-menu.php';
MTAL_Admin_Menu::register_menu();

// Simulate the legacy MTAL screens registered by their owning classes.
$legacy = array(
	'mtal-booking-settings',
	'mtal-diagnostics',
	'mtal-suite-management',
	'mtal-suite-content',
	'mtal-booking-management',
	'mtal-customer-identity',
	'mtal-account-auth-settings',
	'mtal-account-email-settings',
);
foreach ( $legacy as $slug ) {
	add_submenu_page( 'mtal-booking', $slug, $slug, 'manage_options', $slug, 'mtal_legacy_callback' );
}

// An unrelated WooCommerce menu is a sentinel: the navigation pass must not touch it.
$GLOBALS['mtal_nav_submenus']['woocommerce'] = array(
	array( 'wc-orders', 'manage_woocommerce', 'Orders', 'Orders', 'wc_orders_callback' ),
	array( 'wc-settings', 'manage_woocommerce', 'Settings', 'Settings', 'wc_settings_callback' ),
);
$woocommerce_before = $GLOBALS['mtal_nav_submenus']['woocommerce'];

MTAL_Admin_Menu::register_section_navigation();

$mtal_slugs = array_map(
	static function ( $item ) { return $item[0]; },
	isset( $GLOBALS['mtal_nav_submenus']['mtal-booking'] ) ? $GLOBALS['mtal_nav_submenus']['mtal-booking'] : array()
);
$expected = array(
	'mtal-booking',
	'mtal-section-bookings',
	'mtal-section-suites',
	'mtal-section-messaging',
	'mtal-section-identity',
	'mtal-section-settings',
);
sort( $mtal_slugs );
sort( $expected );
mtal_admin_nav_assert( $expected === $mtal_slugs, 'MTAL menu exposes dashboard plus five section entry points only; got: ' . implode( ',', $mtal_slugs ) );
mtal_admin_nav_assert( $woocommerce_before === $GLOBALS['mtal_nav_submenus']['woocommerce'], 'WooCommerce menu remains byte-for-byte unchanged' );
foreach ( $legacy as $slug ) {
	mtal_admin_nav_assert( isset( $GLOBALS['mtal_nav_registered_pages'][ $slug ] ), 'original MTAL page remains registered: ' . $slug );
	mtal_admin_nav_assert( ! in_array( $slug, $mtal_slugs, true ), 'legacy page link is removed only from the flat MTAL menu: ' . $slug );
}

$menu = file_get_contents( __DIR__ . '/../includes/class-mtal-admin-menu.php' );
mtal_admin_nav_assert( false !== strpos( $menu, "add_action( 'admin_menu', array( __CLASS__, 'register_section_navigation' ), 999 )" ), 'section navigation runs after MTAL screen registration' );
mtal_admin_nav_assert( false === strpos( $menu, 'remove_menu_page(' ), 'no top-level WordPress or WooCommerce menu is removed' );
mtal_admin_nav_assert( false === strpos( $menu, "remove_submenu_page( 'woocommerce" ), 'no WooCommerce submenu is modified' );
mtal_admin_nav_assert( false !== strpos( $menu, "current_user_can( 'manage_options' )" ), 'administrator-only section guards remain' );
mtal_admin_nav_assert( false !== strpos( $menu, 'MTAL_Booking_Admin::current_user_can_manage_bookings()' ), 'booking and suite section access uses the existing MTAL capability gate' );

echo "MTAL admin navigation policy checks: PASS" . PHP_EOL;
