<?php
/**
 * Static policy checks for the MTAL multi-source booking-list controls.
 */
function mtal_booking_list_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: " . $message . PHP_EOL );
		exit( 1 );
	}
}

$menu = file_get_contents( __DIR__ . '/../includes/class-mtal-admin-menu.php' );
$bookings = file_get_contents( __DIR__ . '/../includes/class-mtal-my-account-bookings.php' );
$repository = file_get_contents( __DIR__ . '/../includes/class-mtal-manual-booking-repository.php' );
$admin = file_get_contents( __DIR__ . '/../includes/class-mtal-booking-admin.php' );
$script = file_get_contents( __DIR__ . '/../assets/js/mtal-my-account-bookings.js' );

mtal_booking_list_assert( false === strpos( $menu, "\$_GET['mtal_booking_type'] = 'online'" ), 'Bookings section must not force the source filter to online.' );
mtal_booking_list_assert( false !== strpos( $bookings, "array( 'all', 'online', 'manual', 'history' )" ), 'The source filter must retain all supported booking sources.' );
mtal_booking_list_assert( false !== strpos( $bookings, "get_manager_records( 'manual'" ) && false !== strpos( $bookings, "get_manager_records( 'history'" ), 'Manual and historical repositories must remain connected to the list.' );
mtal_booking_list_assert( false !== strpos( $bookings, 'render_admin_table( $orders, $manual_records, $history_records )' ), 'The admin table must receive all three record sources in one list.' );
mtal_booking_list_assert( false !== strpos( $repository, '$reference_prefix' ) && false !== strpos( $repository, 'preg_match' ), 'Manual/history reference prefixes must be parsed for ID search.' );
mtal_booking_list_assert( false !== strpos( $bookings, 'بازگردانی فیلترها' ), 'A non-mutating restore-filters control must be present.' );
mtal_booking_list_assert( false !== strpos( $bookings, 'mtal-account-bookings-filter__search-row' ) && strpos( $bookings, 'بازگردانی فیلترها' ) > strpos( $bookings, 'mtal_booking_search' ), 'The restore-filters control must be placed beside the booking search field.' );
mtal_booking_list_assert( false === strpos( $bookings, 'نوع رزرو، سوئیت و جست‌وجو روی منابع مربوط اعمال می‌شوند؛ فیلتر وضعیت فقط برای رزروهای اینترنتی فعال است.' ), 'The explanatory filter-help sentence must not be rendered.' );
mtal_booking_list_assert( false !== strpos( $bookings, "'IRR' === \$currency" ) && false !== strpos( $bookings, '(float) $amount / 10' ), 'Legacy Rial amounts must be displayed as Toman without changing stored values.' );
mtal_booking_list_assert( false !== strpos( $bookings, '$force_cards = false' ), 'Manual/history records must support the admin card view.' );
mtal_booking_list_assert( false !== strpos( $bookings, "<th>شماره رزرو</th><th>نوع رزرو</th>" ), 'The unified admin table must expose a booking-type column.' );
mtal_booking_list_assert( false !== strpos( $bookings, "'manual' === \$source ? 'رزرو دستی' : 'سابقه تاریخی'" ), 'Manual and history table rows must expose their booking type.' );
mtal_booking_list_assert( 1 === substr_count( $bookings, 'render_manager_external_records( $manual_records, $history_records, true )' ), 'Admin manual/history cards must be rendered exactly once.' );
mtal_booking_list_assert( false !== strpos( $admin, '$is_section_context' ), 'The section wrapper must avoid duplicate management headings.' );
mtal_booking_list_assert( false !== strpos( $script, "querySelectorAll('[data-mtal-bookings-table]')" ) && false !== strpos( $script, "querySelectorAll('.mtal-admin-bookings-cards')" ), 'The view switch must toggle every source table and card container.' );

echo "PASS: MTAL booking-list policy checks" . PHP_EOL;
