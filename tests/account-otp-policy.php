<?php
/**
 * Lightweight policy tests for the pure MTAL Account OTP helpers.
 * Database/provider integration remains covered by the dedicated staging suite.
 */
define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	private $code;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_email( $value ) { return strtolower( trim( (string) $value ) ); }
function is_email( $value ) { return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function get_option( $key, $default = false ) { return isset( $GLOBALS['mtal_test_options'][ $key ] ) ? $GLOBALS['mtal_test_options'][ $key ] : $default; }
function apply_filters( $tag, $value ) { return $value; }
function wp_salt( $scheme = 'auth' ) { return 'mtal-account-otp-unit-test-secret'; }
function wp_json_encode( $value ) { return json_encode( $value ); }

require_once dirname( __DIR__ ) . '/includes/account/class-mtal-account-otp.php';

function mtal_assert_same( $expected, $actual, $label ) {
	if ( $expected !== $actual ) {
		fwrite( STDERR, 'FAIL: ' . $label . PHP_EOL );
		exit( 1 );
	}
}

function mtal_invoke_private( $method, $args = array() ) {
	$reflection = new ReflectionMethod( 'MTAL_Account_OTP', $method );
	$reflection->setAccessible( true );
	return $reflection->invokeArgs( null, $args );
}

$mobile_cases = array(
	array( '09123456789', '09123456789' ),
	array( '+989123456789', '09123456789' ),
	array( '00989123456789', '09123456789' ),
	array( '989123456789', '09123456789' ),
	array( '۹۱۲۳۴۵۶۷۸۹', '09123456789' ),
	array( 'not-a-mobile', '' ),
);
foreach ( $mobile_cases as $case ) {
	mtal_assert_same( $case[1], mtal_invoke_private( 'normalize_mobile', array( $case[0] ) ), 'mobile normalization: ' . $case[0] );
}

$wait_cases = array( 1 => 0, 2 => 30, 3 => 60, 4 => 120, 5 => 300, 6 => 300, 20 => 300 );
foreach ( $wait_cases as $count => $expected ) {
	mtal_assert_same( $expected, mtal_invoke_private( 'resend_wait', array( $count ) ), 'resend backoff: ' . $count );
}

mtal_assert_same( 5, MTAL_Account_OTP::MAX_ATTEMPTS, 'five attempts per challenge' );
mtal_assert_same( 60, mtal_invoke_private( 'ttl_seconds' ), 'default OTP TTL is 60 seconds' );
foreach ( array( 60, 90, 120, 180 ) as $ttl ) {
	$GLOBALS['mtal_test_options']['mtal_account_otp_ttl_seconds'] = $ttl;
	mtal_assert_same( $ttl, mtal_invoke_private( 'ttl_seconds' ), 'supported OTP TTL: ' . $ttl );
}
$GLOBALS['mtal_test_options']['mtal_account_otp_ttl_seconds'] = 45;
mtal_assert_same( 60, mtal_invoke_private( 'ttl_seconds' ), 'unsupported OTP TTL falls back to 60 seconds' );
unset( $GLOBALS['mtal_test_options']['mtal_account_otp_ttl_seconds'] );
mtal_assert_same( 64, strlen( mtal_invoke_private( 'flow_hash', array( 'login', '09123456789' ) ) ), 'flow identifiers are keyed hashes' );
$request_hash_a = mtal_invoke_private( 'request_hash', array( 'login', str_repeat( 'a', 64 ), array( 'sms' => '09123456789' ) ) );
$request_hash_b = mtal_invoke_private( 'request_hash', array( 'login', str_repeat( 'a', 64 ), array( 'sms' => '09123456780' ) ) );
mtal_assert_same( 64, strlen( $request_hash_a ), 'request fingerprint is a keyed hash' );
if ( hash_equals( $request_hash_a, $request_hash_b ) ) {
	fwrite( STDERR, 'FAIL: changed OTP destination must change request fingerprint' . PHP_EOL );
	exit( 1 );
}

$destinations = mtal_invoke_private( 'normalize_destinations', array( array(
	'sms' => '+989123456789',
	'email' => 'TEST@example.com',
) ) );
mtal_assert_same( array( 'sms' => '09123456789', 'email' => 'test@example.com' ), $destinations, 'destination normalization' );

$invalid_email = mtal_invoke_private( 'normalize_destinations', array( array( 'email' => 'not-an-email' ) ) );
if ( ! is_wp_error( $invalid_email ) ) {
	fwrite( STDERR, 'FAIL: invalid email destination must be rejected' . PHP_EOL );
	exit( 1 );
}


mtal_assert_same( 'کد یک‌بارمصرف MTAL: 123456', mtal_invoke_private( 'render_message', array( 'sms', '123456' ) ), 'default OTP message template' );
mtal_assert_same( 'کد یک‌بارمصرف MTAL', mtal_invoke_private( 'email_subject' ), 'default OTP email subject' );
$GLOBALS['mtal_test_options']['mtal_notification_otp_sms_template'] = 'Your MTAL code is {code}';
mtal_assert_same( 'Your MTAL code is 654321', mtal_invoke_private( 'render_message', array( 'sms', '654321' ) ), 'editable OTP template rendering' );
$GLOBALS['mtal_test_options']['mtal_notification_otp_sms_template'] = 'Missing placeholder';
$invalid_template = mtal_invoke_private( 'render_message', array( 'sms', '654321' ) );
if ( ! is_wp_error( $invalid_template ) ) {
	fwrite( STDERR, 'FAIL: OTP template without exactly one code placeholder must be rejected' . PHP_EOL );
	exit( 1 );
}

echo "MTAL Account OTP policy tests passed." . PHP_EOL;
