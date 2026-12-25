<?php
/**
 * Policy tests for administrator-created customer account mappings.
 */
define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/includes/class-mtal-customer-account-mapping-policy.php';

$checks = 0;
$assert = static function ( $condition, $label ) use ( &$checks ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		exit( 1 );
	}
	++$checks;
	echo "PASS: {$label}\n";
};

$assert( MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( array( 'customer' ) ), 'customer role is eligible' );
$assert( MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( array( 'subscriber' ) ), 'subscriber role is eligible' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( array( 'administrator' ) ), 'administrator role is rejected' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( array( 'mtal_accommodation_manager' ) ), 'accommodation manager role is rejected' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( array( 'shop_manager' ) ), 'shop manager role is rejected' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( array( 'customer', 'administrator' ) ), 'mixed customer and privileged roles are rejected' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_customer_account_role( array( 'customer', 'custom_staff' ) ), 'customer account combined with another role is rejected' );
$assert( MTAL_Customer_Account_Mapping_Policy::can_create_initial_mapping( 0, false, false ), 'two never-mapped entities may be linked' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::can_create_initial_mapping( 17, false, false ), 'legacy account mirror blocks initial mapping' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::can_create_initial_mapping( 0, true, false ), 'customer mapping history blocks a new account' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::can_create_initial_mapping( 0, false, true ), 'WordPress account mapping history blocks a new customer' );


$assert( MTAL_Customer_Account_Mapping_Policy::can_bootstrap_legacy_account( 2, array( 'subscriber' ), false, false, false, false ), 'unmapped legacy subscriber can receive a new identity' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::can_bootstrap_legacy_account( 2, array( 'subscriber' ), true, false, false, false ), 'legacy account with mapping history is rejected' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::can_bootstrap_legacy_account( 2, array( 'subscriber' ), false, true, false, false ), 'legacy account with customer mirror is rejected' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::can_bootstrap_legacy_account( 2, array( 'administrator' ), false, false, false, true ), 'administrator account cannot be bootstrapped as customer' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::can_bootstrap_legacy_account( 2, array( 'subscriber' ), false, false, true, false ), 'current administrator account is not eligible' );

echo "RESULT: {$checks}/{$checks} mapping policy checks passed.\n";
