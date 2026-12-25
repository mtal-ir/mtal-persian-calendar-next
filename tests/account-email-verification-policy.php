<?php
/**
 * Static policy checks for the dedicated MTAL email ownership verification flow.
 */
$auth = file_get_contents( dirname( __DIR__ ) . '/includes/account/class-mtal-account-auth.php' );
$identity = file_get_contents( dirname( __DIR__ ) . '/includes/account/class-mtal-account-identity-resolver.php' );
$otp = file_get_contents( dirname( __DIR__ ) . '/includes/account/class-mtal-account-otp.php' );
$js = file_get_contents( dirname( __DIR__ ) . '/assets/js/mtal-account-auth.js' );

function mtal_email_verification_assert( $condition, $label ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $label . PHP_EOL );
		exit( 1 );
	}
}

mtal_email_verification_assert( false !== strpos( $otp, "'email_verification'" ), 'OTP engine recognizes a distinct email_verification purpose' );
mtal_email_verification_assert( false !== strpos( $auth, 'ajax_request_email_verification' ), 'dedicated email-verification request endpoint exists' );
mtal_email_verification_assert( false !== strpos( $auth, 'ajax_verify_email_verification' ), 'dedicated email-verification consume endpoint exists' );
$verify_start = strpos( $auth, 'public static function ajax_verify_email_verification' );
$login_start = strpos( $auth, 'public static function ajax_request_login_otp' );
$verify_method = false !== $verify_start && false !== $login_start
	? substr( $auth, $verify_start, $login_start - $verify_start )
	: '';
mtal_email_verification_assert( false !== strpos( $verify_method, 'MTAL_Account_OTP::verify' ) && false !== strpos( $verify_method, "'email_verification'" ), 'email verification consumes only its own OTP purpose' );
mtal_email_verification_assert( false === strpos( $verify_method, 'wp_set_auth_cookie' ) && false === strpos( $verify_method, 'wp_set_current_user' ), 'email verification never creates an authenticated session' );
mtal_email_verification_assert( false === strpos( $verify_method, 'wp_insert_user' ) && false === strpos( $verify_method, 'phone_verified_at' ) && false === strpos( $verify_method, 'META_MOBILE_VERIFIED_VALUE' ), 'email verification never creates users or verifies mobile identity' );
mtal_email_verification_assert( false !== strpos( $auth, 'META_EMAIL_VERIFIED_VALUE' ), 'verified marker is owned by MTAL identity resolver' );
mtal_email_verification_assert( false !== strpos( $auth, 'get_flow_subject( $resolved[\'user_id\'] )' ), 'challenge is bound to the resolved WordPress user' );
mtal_email_verification_assert( false !== strpos( $identity, "const META_EMAIL_VERIFIED_VALUE = 'mtal_email_verified_value';" ), 'canonical email verified marker name remains stable' );
mtal_email_verification_assert( false !== strpos( $js, 'mtal_account_request_email_verification' ), 'login screen can request an email verification code' );
mtal_email_verification_assert( false !== strpos( $js, 'mtal_account_verify_email_verification' ), 'login screen can consume the email verification code' );

echo "MTAL Account email verification policy tests passed." . PHP_EOL;
