<?php
/**
 * Deterministic policy tests for the read-only MTAL Account identity resolver.
 */
define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	private $code;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
class WP_User {
	public $ID;
	public $user_email;
	public $roles;
	public $user_status;
	public function __construct( $id, $email, $roles = array(), $status = 0 ) {
		$this->ID = (int) $id;
		$this->user_email = $email;
		$this->roles = $roles;
		$this->user_status = (int) $status;
	}
	public function exists() { return $this->ID > 0; }
}
class MTAL_Test_DB {
	public $users = 'wp_users';
	public $last_error = '';
	public function prepare( $query, ...$args ) { return array( 'query' => $query, 'args' => $args ); }
	public function get_col( $prepared ) {
		$email = isset( $prepared['args'][0] ) ? strtolower( $prepared['args'][0] ) : '';
		$ids = array();
		foreach ( $GLOBALS['mtal_test_users'] as $user ) {
			if ( strtolower( $user->user_email ) === $email ) { $ids[] = $user->ID; }
		}
		return array_slice( $ids, 0, 2 );
	}
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_email( $value ) { return strtolower( trim( (string) $value ) ); }
function is_email( $value ) { return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function get_userdata( $id ) { return isset( $GLOBALS['mtal_test_users'][ (int) $id ] ) ? $GLOBALS['mtal_test_users'][ (int) $id ] : false; }
function get_user_meta( $id, $key, $single = true ) {
	return isset( $GLOBALS['mtal_test_meta'][ (int) $id ][ $key ] ) ? $GLOBALS['mtal_test_meta'][ (int) $id ][ $key ] : '';
}
function get_users( $args ) {
	$found = array();
	foreach ( $GLOBALS['mtal_test_meta'] as $id => $meta ) {
		if ( isset( $meta[ $args['meta_key'] ] ) && $meta[ $args['meta_key'] ] === $args['meta_value'] ) { $found[] = (int) $id; }
	}
	return array_slice( $found, 0, (int) $args['number'] );
}
function user_can( $user, $cap ) { return 'manage_options' === $cap && in_array( 'administrator', (array) $user->roles, true ); }

class MTAL_Customer_Registry {
	public static $by_phone = array();
	public static $by_user = array();
	public static $mappings = array();
	public static function normalize_phone( $raw ) {
		$value = strtr( trim( (string) $raw ), array( '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9' ) );
		$value = preg_replace( '/[^0-9]/', '', $value );
		if ( 12 === strlen( $value ) && 0 === strpos( $value, '98' ) ) { $value = '0' . substr( $value, 2 ); }
		if ( 10 === strlen( $value ) && '9' === substr( $value, 0, 1 ) ) { $value = '0' . $value; }
		return preg_match( '/^09[0-9]{9}$/', $value ) ? $value : new WP_Error( 'invalid_phone' );
	}
	public static function get_by_phone( $phone ) { return isset( self::$by_phone[ $phone ] ) ? self::$by_phone[ $phone ] : false; }
	public static function get_active_account( $customer_id ) { return isset( self::$mappings[ $customer_id ] ) ? self::$mappings[ $customer_id ] : false; }
	public static function get_by_user_id( $user_id ) { return isset( self::$by_user[ $user_id ] ) ? self::$by_user[ $user_id ] : false; }
}

$GLOBALS['wpdb'] = new MTAL_Test_DB();
$GLOBALS['mtal_test_users'] = array(
	1 => new WP_User( 1, 'admin@example.com', array( 'administrator' ) ),
	2 => new WP_User( 2, 'manager@example.com', array( 'mtal_accommodation_manager' ) ),
	3 => new WP_User( 3, 'customer@example.com', array( 'customer' ) ),
	4 => new WP_User( 4, 'duplicate@example.com', array( 'customer' ) ),
	5 => new WP_User( 5, 'duplicate@example.com', array( 'customer' ) ),
);
$GLOBALS['mtal_test_meta'] = array(
	1 => array( 'mtal_email_verified_value' => 'admin@example.com' ),
	2 => array( 'mtal_email_verified_value' => 'manager@example.com', 'mtal_mobile' => '09123456780', 'mtal_mobile_verified_value' => '09123456780' ),
	3 => array(),
);
require_once dirname( __DIR__ ) . '/includes/account/class-mtal-account-identity-resolver.php';

function mtal_identity_assert( $condition, $label ) {
	if ( ! $condition ) { fwrite( STDERR, 'FAIL: ' . $label . PHP_EOL ); exit( 1 ); }
}

$normalized_email = MTAL_Account_Identity_Resolver::normalize_identifier( '  ADMIN@Example.com ' );
mtal_identity_assert( ! is_wp_error( $normalized_email ) && 'admin@example.com' === $normalized_email['value'], 'email normalization' );
$normalized_mobile = MTAL_Account_Identity_Resolver::normalize_identifier( '+989123456789' );
mtal_identity_assert( ! is_wp_error( $normalized_mobile ) && '09123456789' === $normalized_mobile['value'], 'Iranian mobile normalization' );
mtal_identity_assert( is_wp_error( MTAL_Account_Identity_Resolver::normalize_identifier( 'not-an-identifier' ) ), 'invalid identifier rejected' );

$admin = MTAL_Account_Identity_Resolver::resolve( 'admin@example.com' );
mtal_identity_assert( ! is_wp_error( $admin ) && 1 === $admin['user_id'], 'administrator resolves without customer registry mapping' );
mtal_identity_assert( 'administrator' === $admin['principal_type'], 'administrator principal classification' );
mtal_identity_assert( isset( $admin['verified_channels']['email'] ), 'verified email is independently exposed' );

$manager = MTAL_Account_Identity_Resolver::resolve( 'manager@example.com' );
mtal_identity_assert( ! is_wp_error( $manager ) && 'accommodation_manager' === $manager['principal_type'], 'manager resolves by WordPress email' );
mtal_identity_assert( isset( $manager['verified_channels']['sms'] ), 'manager MTAL mobile meta is independently verified' );

$duplicate = MTAL_Account_Identity_Resolver::resolve( 'duplicate@example.com' );
mtal_identity_assert( is_wp_error( $duplicate ) && 'mtal_identity_email_conflict' === $duplicate->get_error_code(), 'duplicate email fails closed' );

$customer = (object) array( 'id' => 33, 'phone' => '09123456789', 'phone_verified_at' => '2026-12-25 10:00:00' );
$mapping = (object) array( 'wp_user_id' => 3 );
MTAL_Customer_Registry::$by_phone['09123456789'] = $customer;
MTAL_Customer_Registry::$by_user[3] = $customer;
MTAL_Customer_Registry::$mappings[33] = $mapping;
$mobile_customer = MTAL_Account_Identity_Resolver::resolve( '۰۹۱۲۳۴۵۶۷۸۹' );
mtal_identity_assert( ! is_wp_error( $mobile_customer ) && 3 === $mobile_customer['user_id'], 'customer resolves through active registry mapping' );
mtal_identity_assert( isset( $mobile_customer['verified_channels']['sms'] ), 'customer verified mobile comes from registry timestamp' );

$GLOBALS['mtal_test_meta'][2]['mtal_mobile'] = '09123456789';
$collision = MTAL_Account_Identity_Resolver::resolve( '09123456789' );
mtal_identity_assert( is_wp_error( $collision ) && 'mtal_identity_mobile_conflict' === $collision->get_error_code(), 'cross-source mobile collision fails closed' );

$GLOBALS['mtal_test_users'][6] = new WP_User( 6, 'inactive@example.com', array( 'customer' ), 1 );
$inactive = MTAL_Account_Identity_Resolver::resolve( 'inactive@example.com' );
mtal_identity_assert( is_wp_error( $inactive ), 'inactive account rejected' );

echo "MTAL Account identity resolver policy tests passed." . PHP_EOL;
