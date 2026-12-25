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

$assert( MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( array( 'customer' ), false ), 'reconciliation accepts customer role' );
$assert( MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( array( 'subscriber' ), false ), 'reconciliation accepts subscriber role' );
$assert( MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( array( 'mtal_accommodation_manager' ), false ), 'reconciliation accepts dedicated accommodation manager role' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( array( 'administrator' ), true ), 'reconciliation rejects site administrator' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( array( 'shop_manager' ), false ), 'reconciliation rejects shop manager' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( array( 'customer', 'mtal_accommodation_manager' ), false ), 'reconciliation rejects mixed roles' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_reconciliation_role( array( 'mtal_accommodation_manager' ), true ), 'reconciliation rejects manager with manage_options' );
$assert( 'READY' === MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( array( 'role_allowed' => true ) )['status'], 'clean pair is READY' );
$assert( 'CONFLICT' === MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( array( 'pointer_mismatch' => true, 'role_allowed' => true ) )['status'], 'legacy pointer mismatch is conflict' );
$assert( 'CONFLICT' === MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( array( 'duplicate_pointer' => true, 'role_allowed' => true ) )['status'], 'duplicate legacy pointer is conflict' );
$assert( 'MANUAL_REVIEW' === MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( array( 'audit_conflict' => true, 'role_allowed' => true ) )['status'], 'legacy audit mismatch requires manual review' );
$assert( 'ALREADY_RECONCILED' === MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( array( 'already_reconciled' => true, 'role_allowed' => true ) )['status'], 'matching active mapping is a no-op' );
$assert( 'ROLE_REJECTED' === MTAL_Customer_Account_Mapping_Policy::classify_reconciliation_facts( array( 'role_allowed' => false ) )['status'], 'unsupported role is rejected' );
$assert( MTAL_Customer_Account_Mapping_Policy::is_safe_reconciliation_reason( 'تطبیق بر اساس پرونده بایگانی' ), 'ordinary reconciliation reason is accepted' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_safe_reconciliation_reason( 'شماره 09123456789 بررسی شد' ), 'raw Iranian phone in reason is rejected' );
$assert( ! MTAL_Customer_Account_Mapping_Policy::is_safe_reconciliation_reason( 'کد یکبارمصرف 246810' ), 'six digit OTP in reason is rejected' );

echo "RESULT: {$checks}/{$checks} mapping policy checks passed.\n";
