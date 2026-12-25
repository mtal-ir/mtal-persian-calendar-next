<?php
/**
 * Policy tests for the staging-only customer OTP browser test mode.
 */
define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	private $code;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['mtal_auth_test_options'] )
		? $GLOBALS['mtal_auth_test_options'][ $key ]
		: $default;
}
function home_url() { return $GLOBALS['mtal_auth_test_home']; }
function sanitize_email( $value ) { return filter_var( (string) $value, FILTER_SANITIZE_EMAIL ); }
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function add_action() {}
function add_filter() {}
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\\-]/', '', (string) $value ) ); }
function apply_filters( $tag, $value ) {
	$args = func_get_args();
	if ( 'mtal_account_communication_provider_for_context' === $tag ) {
		return MTAL_Account_Auth_Settings::filter_provider( $value, $args[2], $args[3] );
	}
	return $value;
}

class MTAL_Customer_Registry {
	public static function normalize_phone( $value ) {
		$value = preg_replace( '/[\s\-()]+/', '', (string) $value );
		if ( 0 === strpos( $value, '+98' ) ) {
			$value = '0' . substr( $value, 3 );
		} elseif ( 0 === strpos( $value, '0098' ) ) {
			$value = '0' . substr( $value, 4 );
		} elseif ( 0 === strpos( $value, '98' ) && 12 === strlen( $value ) ) {
			$value = '0' . substr( $value, 2 );
		} elseif ( 10 === strlen( $value ) && 0 === strpos( $value, '9' ) ) {
			$value = '0' . $value;
		}
		return preg_match( '/^09[0-9]{9}$/', $value )
			? $value
			: new WP_Error( 'invalid_mobile', 'Invalid mobile.' );
	}
}

require_once dirname( __DIR__ ) . '/includes/account/class-mtal-account-communication-provider-interface.php';
require_once dirname( __DIR__ ) . '/includes/account/class-mtal-account-auth-settings.php';
require_once dirname( __DIR__ ) . '/includes/account/class-mtal-account-communication.php';

function mtal_auth_policy_assert( $condition, $label ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $label . PHP_EOL );
		exit( 1 );
	}
}

$GLOBALS['mtal_auth_test_options'] = array();
$GLOBALS['mtal_auth_test_home'] = 'https://f.alachiqh.ir';

mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_login_enabled(), 'customer SMS login defaults off' );
mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_test_mode_enabled(), 'fake mode defaults off' );

$GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::ENABLE_OPTION ] = 'no';
mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_live_sms_enabled(), 'string no never enables live SMS' );
$GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::ENABLE_OPTION ] = 'yes';
mtal_auth_policy_assert( MTAL_Account_Auth_Settings::is_live_sms_enabled(), 'only an explicit yes enables live SMS' );
unset( $GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::ENABLE_OPTION ] );
mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_live_email_enabled(), 'live email OTP defaults off' );
$GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::EMAIL_ENABLE_OPTION ] = 'yes';
mtal_auth_policy_assert( MTAL_Account_Auth_Settings::is_live_email_enabled(), 'email OTP requires an explicit yes' );
mtal_auth_policy_assert( MTAL_Account_Auth_Settings::is_channel_enabled( 'email' ), 'explicitly enabled email channel is available' );
unset( $GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::EMAIL_ENABLE_OPTION ] );

$GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::TEST_MODE_OPTION ] = 'yes';
$GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::TEST_MOBILE_OPTION ] = '09123456789';

mtal_auth_policy_assert( MTAL_Account_Auth_Settings::is_test_mode_enabled(), 'fake mode is available on the exact staging host with a valid test mobile' );
mtal_auth_policy_assert( MTAL_Account_Auth_Settings::is_login_enabled(), 'fake mode enables the shared login entry point' );
$GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::EMAIL_ENABLE_OPTION ] = 'yes';
mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_live_email_enabled() && ! MTAL_Account_Auth_Settings::is_channel_enabled( 'email' ), 'fake staging mode blocks live email even if the option was stale' );
unset( $GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::EMAIL_ENABLE_OPTION ] );
mtal_auth_policy_assert( MTAL_Account_Auth_Settings::is_test_mobile( '+989123456789' ), 'test mobile normalization matches the configured identity' );
mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_test_mobile( '09123456780' ), 'other mobile numbers are excluded from fake mode' );

mtal_auth_policy_assert(
	MTAL_Account_Auth_Settings::TEST_CODE === MTAL_Account_Auth_Settings::filter_generated_code(
		'13579',
		'login',
		'09123456789',
		array( 'sms' => '09123456789' )
	),
	'fixed test code is selected only for the configured login mobile'
);
mtal_auth_policy_assert(
	'13579' === MTAL_Account_Auth_Settings::filter_generated_code(
		'13579',
		'registration',
		'09123456789',
		array( 'sms' => '09123456789' )
	),
	'registration OTP keeps its random code'
);
mtal_auth_policy_assert(
	'13579' === MTAL_Account_Auth_Settings::filter_generated_code(
		'13579',
		'login',
		'09123456780',
		array( 'sms' => '09123456780' )
	),
	'other login identities keep their random code'
);

mtal_auth_policy_assert(
	'13579' === MTAL_Account_Auth_Settings::filter_generated_code(
		'13579',
		'login',
		'09123456789',
		array( 'sms' => '09123456789', 'email' => 'test@example.com' )
	),
	'combined-channel requests never receive the fixed browser-test code'
);

$real_provider = new stdClass();
$fake_provider = MTAL_Account_Auth_Settings::filter_provider(
	$real_provider,
	'sms',
	array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:1', 'flow_destinations' => array( 'sms' => '09123456789' ) )
);
mtal_auth_policy_assert( $fake_provider instanceof MTAL_Account_Auth_Fake_Browser_Provider, 'fake provider intercepts login SMS for the guarded test flow' );
mtal_auth_policy_assert( $fake_provider->is_available(), 'fake provider is available only while guarded staging mode is active' );
$delivery = $fake_provider->send(
	'09123456789',
	'کد یک‌بارمصرف MTAL: ' . MTAL_Account_Auth_Settings::TEST_CODE,
	array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:1', 'flow_destinations' => array( 'sms' => '09123456789' ) )
);
mtal_auth_policy_assert( is_array( $delivery ) && 'accepted' === $delivery['delivery_state'], 'fake provider accepts the test delivery without a real provider' );

$facade_delivery = MTAL_Account_Communication::send(
	'sms',
	'09123456789',
	'کد آزمایشی',
	array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:1', 'flow_destinations' => array( 'sms' => '09123456789' ) )
);
mtal_auth_policy_assert( is_array( $facade_delivery ) && 'accepted' === $facade_delivery['delivery_state'], 'central communication facade uses Fake Provider before checking real SMS availability' );

$facade_rejection = MTAL_Account_Communication::send(
	'sms',
	'09123456780',
	'کد آزمایشی',
	array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:2', 'flow_destinations' => array( 'sms' => '09123456780' ) )
);
mtal_auth_policy_assert( is_wp_error( $facade_rejection ), 'central communication facade cannot fall back to real SMS for other login mobiles' );

$other_login_provider = MTAL_Account_Auth_Settings::filter_provider(
	$real_provider,
	'sms',
	array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:2', 'flow_destinations' => array( 'sms' => '09123456780' ) )
);
mtal_auth_policy_assert( is_wp_error( $other_login_provider ), 'non-test mobile is blocked before a provider is selected' );

mtal_auth_policy_assert(
	$real_provider === MTAL_Account_Auth_Settings::filter_provider(
		$real_provider,
		'sms',
		array( 'purpose' => 'registration', 'flow_subject' => 'mtal-user:1', 'flow_destinations' => array( 'sms' => '09123456789' ) )
	),
	'non-login OTP delivery keeps the configured provider'
);
mtal_auth_policy_assert(
	is_wp_error( MTAL_Account_Auth_Settings::filter_provider(
		$real_provider,
		'email',
		array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:1', 'flow_destinations' => array( 'sms' => '09123456789' ) )
	) ),
	'email delivery is blocked in SMS-only fake mode to prevent a real email'
);

$GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::TEST_EMAIL_OPTION ] = 'otp-test@example.com';
mtal_auth_policy_assert( MTAL_Account_Auth_Settings::is_channel_enabled( 'email', 'otp-test@example.com' ), 'configured staging email can use the fake email channel' );
mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_channel_enabled( 'email', 'other@example.com' ), 'other verified email addresses are excluded from fake staging delivery' );
mtal_auth_policy_assert(
	MTAL_Account_Auth_Settings::TEST_CODE === MTAL_Account_Auth_Settings::filter_generated_code(
		'13579',
		'login',
		'mtal-user:2',
		array( 'email' => 'otp-test@example.com' )
	),
	'fixed staging code is available for the explicitly configured email-only test identity'
);
$email_fake_provider = MTAL_Account_Auth_Settings::filter_provider(
	$real_provider,
	'email',
	array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:2', 'flow_destinations' => array( 'email' => 'otp-test@example.com' ) )
);
mtal_auth_policy_assert( $email_fake_provider instanceof MTAL_Account_Auth_Fake_Browser_Provider, 'fake provider intercepts only the explicitly configured staging email' );
$email_delivery = $email_fake_provider->send(
	'otp-test@example.com',
	'کد یک‌بارمصرف MTAL: ' . MTAL_Account_Auth_Settings::TEST_CODE,
	array( 'purpose' => 'login', 'flow_destinations' => array( 'email' => 'otp-test@example.com' ) )
);
mtal_auth_policy_assert( is_array( $email_delivery ) && 'accepted' === $email_delivery['delivery_state'], 'fake email provider accepts without sending a real email' );
mtal_auth_policy_assert(
	MTAL_Account_Auth_Settings::TEST_CODE === MTAL_Account_Auth_Settings::filter_generated_code(
		'13579',
		'email_verification',
		'mtal-user:2',
		array( 'email' => 'otp-test@example.com' )
	),
	'fixed staging code is available for the dedicated email-verification purpose'
);
$email_verification_fake_provider = MTAL_Account_Auth_Settings::filter_provider(
	$real_provider,
	'email',
	array( 'purpose' => 'email_verification', 'flow_subject' => 'mtal-user:2', 'flow_destinations' => array( 'email' => 'otp-test@example.com' ) )
);
mtal_auth_policy_assert( $email_verification_fake_provider instanceof MTAL_Account_Auth_Fake_Browser_Provider, 'fake provider intercepts dedicated email verification only for the configured staging email' );
$email_verification_delivery = $email_verification_fake_provider->send(
	'otp-test@example.com',
	'کد تأیید: ' . MTAL_Account_Auth_Settings::TEST_CODE,
	array( 'purpose' => 'email_verification', 'flow_destinations' => array( 'email' => 'otp-test@example.com' ) )
);
mtal_auth_policy_assert( is_array( $email_verification_delivery ) && 'accepted' === $email_verification_delivery['delivery_state'], 'fake provider accepts email-verification delivery without real email' );
mtal_auth_policy_assert(
	is_wp_error( MTAL_Account_Auth_Settings::filter_provider(
		$real_provider,
		'sms',
		array( 'purpose' => 'email_verification', 'flow_destinations' => array( 'sms' => '09123456789' ) )
	) ),
	'email-verification purpose cannot be redirected to SMS in Fake Staging'
);
unset( $GLOBALS['mtal_auth_test_options'][ MTAL_Account_Auth_Settings::TEST_EMAIL_OPTION ] );

$GLOBALS['mtal_auth_test_home'] = 'https://alachiqh.ir';
mtal_auth_policy_assert( ! MTAL_Account_Auth_Settings::is_test_mode_enabled(), 'fake mode is hard-disabled outside the exact staging hostname' );
mtal_auth_policy_assert(
	'13579' === MTAL_Account_Auth_Settings::filter_generated_code(
		'13579',
		'login',
		'09123456789',
		array( 'sms' => '09123456789' )
	),
	'production host never receives the fixed test code'
);
mtal_auth_policy_assert(
	$real_provider === MTAL_Account_Auth_Settings::filter_provider(
		$real_provider,
		'sms',
		array( 'purpose' => 'login', 'flow_subject' => 'mtal-user:1', 'flow_destinations' => array( 'sms' => '09123456789' ) )
	),
	'production host never selects the fake provider'
);

echo "MTAL Account auth settings policy tests passed." . PHP_EOL;
