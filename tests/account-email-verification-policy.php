<?php
/**
 * Static policy checks for the unified first-email-verification and login OTP flow.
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

$request_start = strpos( $auth, 'public static function ajax_request_login_otp' );
$verify_start = strpos( $auth, 'public static function ajax_verify_login_otp' );
$class_end = strpos( $auth, "\n}\n\nrequire_once MTAL_PC_PATH . 'includes/account/class-mtal-account-auth-settings.php';" );
$request_method = false !== $request_start && false !== $verify_start ? substr( $auth, $request_start, $verify_start - $request_start ) : '';
$verify_method = false !== $verify_start && false !== $class_end ? substr( $auth, $verify_start, $class_end - $verify_start ) : '';

mtal_email_verification_assert( false !== strpos( $otp, "'email_verification'" ), 'OTP engine recognizes a distinct email_verification purpose' );
mtal_email_verification_assert( false !== strpos( $otp, 'public static function get_challenge_purpose' ), 'server can read the purpose of an opaque active challenge' );
$destinations_start = strpos( $auth, 'private static function enabled_verified_destinations' );
$request_start_for_channels = strpos( $auth, 'private static function generic_login_message' );
$destinations_method = false !== $destinations_start && false !== $request_start_for_channels ? substr( $auth, $destinations_start, $request_start_for_channels - $destinations_start ) : '';
mtal_email_verification_assert( false !== strpos( $destinations_method, 'MTAL_Account_Identity_Resolver::get_verified_channels( $user_id )' ), 'OTP destinations are reloaded from all verified channels on the resolved account' );
mtal_email_verification_assert( false !== strpos( $destinations_method, "array( 'sms', 'email' )" ) && false === strpos( $destinations_method, "identifier']['type" ), 'mobile or email login identifier does not narrow the account verified-channel delivery set' );
mtal_email_verification_assert( false !== strpos( $request_method, "'email_verification'" ) && false !== strpos( $request_method, "array( 'email' => \$email )" ), 'unverified canonical email receives its own email-verification challenge' );
mtal_email_verification_assert( false !== strpos( $request_method, 'get_verified_channels' ) && false !== strpos( $request_method, 'is_channel_enabled' ), 'email verification is required only when email is not already verified and email OTP is enabled' );
mtal_email_verification_assert( false !== strpos( $request_method, 'An unverified email must never silently fall back to SMS' ) && false !== strpos( $request_method, '$destinations = array();' ), 'unverified email cannot fall back to another verified channel when email OTP is unavailable' );
mtal_email_verification_assert( false !== strpos( $verify_method, 'get_challenge_purpose' ) && false !== strpos( $verify_method, 'MTAL_Account_OTP::verify( $challenge_id, $purpose' ), 'server selects the challenge purpose and consumes the same OTP' );
mtal_email_verification_assert( false !== strpos( $verify_method, 'META_EMAIL_VERIFIED_VALUE' ), 'successful email OTP writes the MTAL canonical email verified marker' );
mtal_email_verification_assert( false !== strpos( $verify_method, 'wp_set_auth_cookie' ) && false !== strpos( $verify_method, 'wp_set_current_user' ), 'same successful OTP flow creates the WordPress login session' );
mtal_email_verification_assert( false !== strpos( $verify_method, 'get_userdata' ) && false !== strpos( $verify_method, 'user_status' ), 'account is reloaded and active status checked before login' );
mtal_email_verification_assert( false === strpos( $verify_method, 'wp_insert_user' ) && false === strpos( $verify_method, 'META_MOBILE_VERIFIED_VALUE' ) && false === strpos( $verify_method, 'phone_verified_at' ), 'email verification cannot create accounts or verify mobile identity' );
mtal_email_verification_assert( false !== strpos( $verify_method, 'principal_type' ) && false !== strpos( $verify_method, 'user_id' ), 'same resolved account and principal are rechecked before login' );
mtal_email_verification_assert( false !== strpos( $identity, "const META_EMAIL_VERIFIED_VALUE = 'mtal_email_verified_value';" ), 'canonical email verified marker name remains stable' );
mtal_email_verification_assert( false !== strpos( $auth, 'ارسال کد و ورود' ) && false === strpos( $js, 'data-request-email-verification' ) && false === strpos( $js, 'mtal_account_request_email_verification' ), 'login UI exposes one request action instead of separate verification and login actions' );
mtal_email_verification_assert( false !== strpos( $js, 'mtal_account_request_customer_login_otp' ) && false !== strpos( $js, 'mtal_account_verify_customer_login_otp' ), 'single OTP is requested and verified through the shared login flow' );

echo "MTAL unified email verification and login policy tests passed." . PHP_EOL;
