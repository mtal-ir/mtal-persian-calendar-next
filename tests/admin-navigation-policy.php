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
	if ( empty( $GLOBALS['mtal_nav_submenus'][ $parent_slug ] ) ) { return false; }
	foreach ( $GLOBALS['mtal_nav_submenus'][ $parent_slug ] as $index => $item ) {
		if ( isset( $item[0] ) && $menu_slug === $item[0] ) {
			unset( $GLOBALS['mtal_nav_submenus'][ $parent_slug ][ $index ] );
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

$legacy = array(
	'mtal-booking-settings',
	'mtal-diagnostics',
	'mtal-suite-management',
	'mtal-suite-content',
	'mtal-booking-management',
	'mtal-customer-identity',
	'mtal-account-auth-settings',
	'mtal-account-email-settings',
	'mtal-customer-audit',
	'mtal-customer-migration-preview',
	'mtal-suite-review-management',
	'mtal-suite-source',
	'mtal-identity-resolution-recovery',
	'mtal-manual-bookings',
);
foreach ( $legacy as $slug ) {
	add_submenu_page( 'mtal-booking', $slug, $slug, 'manage_options', $slug, 'mtal_legacy_callback' );
}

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
foreach ( array( 'mtal-section-bookings', 'mtal-section-suites', 'mtal-section-messaging', 'mtal-section-identity', 'mtal-section-settings' ) as $slug ) {
	mtal_admin_nav_assert( in_array( $slug, $mtal_slugs, true ), 'section exists: ' . $slug );
}
mtal_admin_nav_assert( $woocommerce_before === $GLOBALS['mtal_nav_submenus']['woocommerce'], 'WooCommerce menu remains byte-for-byte unchanged' );
foreach ( $legacy as $slug ) {
	mtal_admin_nav_assert( isset( $GLOBALS['mtal_nav_registered_pages'][ $slug ] ), 'original MTAL page remains registered: ' . $slug );
	mtal_admin_nav_assert( in_array( $slug, $mtal_slugs, true ), 'legacy page remains registered in WordPress menu metadata for direct routing: ' . $slug );
}

$menu = file_get_contents( __DIR__ . '/../includes/class-mtal-admin-menu.php' );
mtal_admin_nav_assert( false !== strpos( $menu, "add_action( 'admin_menu', array( __CLASS__, 'register_section_navigation' ), 999 )" ), 'section navigation runs after MTAL screen registration' );
mtal_admin_nav_assert( false !== strpos( $menu, "add_action( 'admin_head', array( __CLASS__, 'hide_legacy_navigation_links' ) )" ), 'legacy links are hidden only at presentation layer' );
mtal_admin_nav_assert( false === strpos( $menu, 'remove_menu_page(' ), 'no top-level WordPress or WooCommerce menu is removed' );
mtal_admin_nav_assert( false === strpos( $menu, 'remove_submenu_page(' ), 'MTAL page registrations are not removed from WordPress menu metadata' );
mtal_admin_nav_assert( false !== strpos( $menu, 'function render_section_tabs(' ), 'section tabs use a shared inline renderer' );
mtal_admin_nav_assert( false !== strpos( $menu, "'mtal_section_tab' => \$key" ), 'tab navigation retains the section page slug' );
mtal_admin_nav_assert( false !== strpos( $menu, 'self::PAGE_SLUG, // The top-level MTAL Booking item already opens the dashboard.' ), 'duplicate Dashboard MTAL submenu is hidden while parent menu remains' );
mtal_admin_nav_assert( false !== strpos( $menu, "'mtal-manual-bookings', // Manual booking and history creation now live in Bookings section tabs." ), 'legacy manual bookings submenu is hidden while its route remains registered' );
foreach ( array( 'رزروها', 'ایجاد رزرو دستی', 'ایجاد سابقه', 'بازیابی عملیات رزرو و سوابق', 'مدیریت نظرات', 'منبع سوئیت‌ها', 'محتوای سوئیت‌ها', 'بازیابی عملیات حل هویت مشتری' ) as $label ) {
	mtal_admin_nav_assert( false !== strpos( $menu, $label ), 'section tab is present: ' . $label );
}
foreach ( array( 'MTAL_Booking_Admin::render_page()', 'MTAL_Manual_Booking_Repository::render_admin_page()', 'MTAL_Manual_Booking_Repository::render_recovery_page()', 'MTAL_Suite_Admin::render_page()', 'MTAL_Suite_Review_Management::render_admin_page()', 'MTAL_Suite_Setup::render_settings_page()', 'MTAL_Account_Email_Settings::render()', 'MTAL_Customer_Identity_Resolution_Recovery::render_page()' ) as $callback ) {
	mtal_admin_nav_assert( false !== strpos( $menu, $callback ), 'existing feature renderer is reused in place: ' . $callback );
}
mtal_admin_nav_assert( false !== strpos( $menu, "'recovery' => array( 'label' => 'بازیابی عملیات رزرو و سوابق'" ), 'record recovery is a tab within the bookings section' );
mtal_admin_nav_assert( false !== strpos( $menu, "'mtal-identity-recovery'," ), 'legacy record-recovery submenu link is hidden' );
mtal_admin_nav_assert( false !== strpos( $menu, "'label' => 'بازیابی عملیات حل هویت مشتری'" ), 'customer identity resolution recovery remains in identity section' );
mtal_admin_nav_assert( false !== strpos( $menu, "'label' => 'ایجاد سابقه'" ), 'history creation has its own bookings tab' );
mtal_admin_nav_assert( false !== strpos( $menu, "'label' => 'ایجاد رزرو دستی'" ), 'manual booking creation has its own bookings tab' );
mtal_admin_nav_assert( false !== strpos( $menu, 'MTAL_Booking_Admin::current_user_can_manage_bookings()' ), 'booking and suite section access uses the existing MTAL capability gate' );
mtal_admin_nav_assert( false !== strpos( $menu, "'content'] = array(" ), 'native suite content editor is exposed as a Suites section tab' );
mtal_admin_nav_assert( false !== strpos( $menu, "MTAL_Suite_Registry::CONTENT_CAPABILITY" ), 'native suite content tab uses the dedicated content capability' );
mtal_admin_nav_assert( false !== strpos( $menu, "'native' === MTAL_Suite_Source_Settings::get_mode()" ), 'native suite content tab is limited to Native mode' );
mtal_admin_nav_assert( false !== strpos( $menu, 'MTAL_Suite_Admin::render_native_content_redirect_fallback()' ), 'native suite content tab reuses the existing WordPress post-type access screen' );

$identity_admin = file_get_contents( __DIR__ . '/../includes/class-mtal-customer-identity-admin.php' );
mtal_admin_nav_assert( false === strpos( $identity_admin, 'remove_submenu_page(' ), 'identity tools do not unregister legacy identity routes' );
mtal_admin_nav_assert( false !== strpos( $identity_admin, "'page' => 'mtal-section-identity'" ), 'customer registry nested tabs remain inside the identity section' );

echo "MTAL admin navigation policy checks: PASS" . PHP_EOL;
