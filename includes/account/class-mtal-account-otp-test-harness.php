<?php
/**
 * Staging-only WP-CLI integration harness for the MTAL Account OTP engine.
 *
 * The command is deliberately unavailable over HTTP. It is hard-bound to the
 * f.alachiqh.ir staging hostname and requires an explicit confirmation flag.
 * Run with: wp mtal otp-test run --confirm-staging=f.alachiqh.ir
 * All delivery is intercepted by an in-memory sink; no SMS/email provider is
 * called and the OTP value is never written to logs or database.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_OTP_Test_Sink implements MTAL_Account_Communication_Provider_Interface {
	public static $calls = 0;
	public static $codes = array();

	public function is_available() {
		return true;
	}

	public static function last_code() {
		return empty( self::$codes ) ? '' : self::$codes[ count( self::$codes ) - 1 ];
	}

	public function send( $recipient, $message, $context = array() ) {
		self::$calls++;
		if ( preg_match( '/(?<![0-9])([0-9]{6})(?![0-9])/', (string) $message, $matches ) ) {
			self::$codes[] = $matches[1];
		}
		return array(
			'provider'       => 'mtal_test_sink',
			'delivery_state' => 'accepted',
		);
	}
}

final class MTAL_Account_OTP_Test_Harness {
	public function run( $args, $assoc_args ) {
		global $wpdb;

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$confirmation = isset( $assoc_args['confirm-staging'] ) ? strtolower( (string) $assoc_args['confirm-staging'] ) : '';
		if ( 'f.alachiqh.ir' !== $host || 'f.alachiqh.ir' !== $confirmation ) {
			WP_CLI::error( 'این فرمان فقط روی f.alachiqh.ir و با --confirm-staging=f.alachiqh.ir مجاز است.' );
		}
		if ( ! MTAL_Account_OTP_Storage::tables_use_innodb() ) {
			WP_CLI::error( 'جداول OTP باید همگی InnoDB باشند؛ آزمون متوقف شد.' );
		}

		$cases = array();
		$challenge_ids = array();
		$flow_hashes = array();
		$source_hash = self::invoke_private( 'source_hash' );
		$source_limit_hashes = array(
			hash_hmac( 'sha256', 'request|source|' . $source_hash, wp_salt( 'auth' ) ),
			hash_hmac( 'sha256', 'verify|source|' . $source_hash, wp_salt( 'auth' ) ),
		);
		$source_limit_preexisting = array();
		foreach ( $source_limit_hashes as $hash ) {
			$source_limit_preexisting[ $hash ] = $wpdb->get_var( $wpdb->prepare(
				'SELECT scope_hash FROM ' . MTAL_Account_OTP_Storage::limits_table() . ' WHERE scope_hash = %s LIMIT 1',
				$hash
			) );
		}

		$provider = new MTAL_Account_OTP_Test_Sink();
		$filter = static function ( $original, $channel ) use ( $provider ) {
			return $provider;
		};
		add_filter( 'mtal_account_communication_provider', $filter, PHP_INT_MAX, 2 );

		try {
			$base = 'otp-test-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
			$destinations = array( 'sms' => '09120000000' );

			// Issue + encrypted destination + idempotent replay + one-time verify.
			$subject = $base . '-success';
			$issue = MTAL_Account_OTP::issue( self::issue_args( $subject, $destinations, $base . '-key-success' ) );
			self::assert_result( ! is_wp_error( $issue ), 'صدور Challenge' );
			$id = $issue['challenge_id'];
			$challenge_ids[] = $id;
			$flow_hashes[] = self::invoke_private( 'flow_hash', array( 'login', $subject ) );
			$row = MTAL_Account_OTP_Storage::get_challenge( $id );
			self::assert_result( $row && 'active' === $row->status, 'ثبت Challenge فعال' );
			self::assert_result( 0 === strpos( (string) $row->destinations_encrypted, 'gcm:v1:' ), 'رمزگذاری Snapshot مقصد' );
			self::assert_result( false === strpos( (string) $row->code_hash, MTAL_Account_OTP_Test_Sink::$codes[0] ), 'عدم ذخیره کد خام' );

			$replay = MTAL_Account_OTP::issue( self::issue_args( $subject, $destinations, $base . '-key-success' ) );
			self::assert_result( ! is_wp_error( $replay ) && ! empty( $replay['idempotent'] ) && $id === $replay['challenge_id'], 'Idempotency replay' );

			$code = MTAL_Account_OTP_Test_Sink::last_code();
			self::assert_result( is_string( $code ) && preg_match( '/^[0-9]{6}$/', $code ), 'دریافت کد فقط در حافظه Provider جعلی' );
			$verified = MTAL_Account_OTP::verify( $id, 'login', $subject, $code, $destinations );
			self::assert_result( ! is_wp_error( $verified ) && ! empty( $verified['verified'] ), 'تأیید کد صحیح' );
			$consumed = MTAL_Account_OTP_Storage::get_challenge( $id );
			self::assert_result( $consumed && 'consumed' === $consumed->status, 'مصرف یک‌باره Challenge' );
			$reverify = MTAL_Account_OTP::verify( $id, 'login', $subject, $code, $destinations );
			self::assert_result( is_wp_error( $reverify ), 'رد استفاده مجدد از کد' );
			$cases[] = 'صدور، رمزگذاری مقصد، Idempotency و Verify یک‌بارمصرف';

			// Five wrong attempts lock only this challenge.
			$subject = $base . '-wrong';
			$issue = MTAL_Account_OTP::issue( self::issue_args( $subject, $destinations, $base . '-key-wrong' ) );
			self::assert_result( ! is_wp_error( $issue ), 'صدور Challenge تلاش اشتباه' );
			$id = $issue['challenge_id'];
			$challenge_ids[] = $id;
			$flow_hashes[] = self::invoke_private( 'flow_hash', array( 'login', $subject ) );
			$real_code = end( $provider::$codes );
			$wrong_code = '000000' === $real_code ? '000001' : '000000';
			for ( $attempt = 1; $attempt <= 5; $attempt++ ) {
				$result = MTAL_Account_OTP::verify( $id, 'login', $subject, $wrong_code, $destinations );
				self::assert_result( is_wp_error( $result ), 'رد تلاش اشتباه ' . $attempt );
			}
			$locked = MTAL_Account_OTP_Storage::get_challenge( $id );
			self::assert_result( $locked && 'locked' === $locked->status && 5 === (int) $locked->attempts, 'قفل Challenge پس از پنج تلاش' );
			$cases[] = 'پنج تلاش اشتباه و قفل Challenge';

			// Expiry is forced only on this isolated test row.
			$subject = $base . '-expiry';
			$issue = MTAL_Account_OTP::issue( self::issue_args( $subject, $destinations, $base . '-key-expiry' ) );
			self::assert_result( ! is_wp_error( $issue ), 'صدور Challenge انقضا' );
			$id = $issue['challenge_id'];
			$challenge_ids[] = $id;
			$flow_hashes[] = self::invoke_private( 'flow_hash', array( 'login', $subject ) );
			self::assert_result( MTAL_Account_OTP_Storage::update_challenge( $id, array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 5 ) ) ), 'تنظیم انقضای مصنوعی ردیف تست' );
			$expired_result = MTAL_Account_OTP::verify( $id, 'login', $subject, end( $provider::$codes ), $destinations );
			$expired = MTAL_Account_OTP_Storage::get_challenge( $id );
			self::assert_result( is_wp_error( $expired_result ) && $expired && 'expired' === $expired->status, 'رد Challenge منقضی' );
			$cases[] = 'انقضا و رد کد منقضی';

			// Revoke.
			$subject = $base . '-revoke';
			$issue = MTAL_Account_OTP::issue( self::issue_args( $subject, $destinations, $base . '-key-revoke' ) );
			self::assert_result( ! is_wp_error( $issue ), 'صدور Challenge ابطال' );
			$id = $issue['challenge_id'];
			$challenge_ids[] = $id;
			$flow_hashes[] = self::invoke_private( 'flow_hash', array( 'login', $subject ) );
			$revoked = MTAL_Account_OTP::revoke( 'login', $subject, 'test_harness' );
			$row = MTAL_Account_OTP_Storage::get_challenge( $id );
			self::assert_result( true === $revoked && $row && 'revoked' === $row->status, 'ابطال Challenge' );
			$cases[] = 'ابطال Challenge';

			self::assert_result( 4 === MTAL_Account_OTP_Test_Sink::$calls, 'تمام ارسال‌ها فقط به Provider جعلی' );
		} catch ( Throwable $exception ) {
			$failure = $exception->getMessage();
		} finally {
			remove_filter( 'mtal_account_communication_provider', $filter, PHP_INT_MAX );
			self::cleanup( $challenge_ids, $flow_hashes, $source_limit_hashes, $source_limit_preexisting );
		}

		if ( isset( $failure ) ) {
			WP_CLI::error( $failure . '؛ داده‌های شناخته‌شده آزمون پاک‌سازی شدند.' );
		}

		foreach ( $cases as $case ) {
			WP_CLI::log( 'PASS: ' . $case );
		}
		WP_CLI::success( 'آزمون OTP پایان یافت؛ Provider جعلی استفاده شد و داده‌های اختصاصی آزمون پاک‌سازی شدند. تعداد فراخوانی Provider جعلی: ' . MTAL_Account_OTP_Test_Sink::$calls );
	}

	private static function issue_args( $subject, $destinations, $key ) {
		return array(
			'purpose'         => 'login',
			'subject'         => $subject,
			'destinations'    => $destinations,
			'idempotency_key' => $key,
		);
	}

	private static function assert_result( $condition, $label ) {
		if ( ! $condition ) {
			throw new RuntimeException( 'آزمون ناموفق: ' . $label );
		}
	}

	private static function invoke_private( $method, $args = array() ) {
		$reflection = new ReflectionMethod( 'MTAL_Account_OTP', $method );
		$reflection->setAccessible( true );
		return $reflection->invokeArgs( null, $args );
	}

	private static function cleanup( $challenge_ids, $flow_hashes, $source_limit_hashes, $source_limit_preexisting ) {
		global $wpdb;
		foreach ( array_unique( $challenge_ids ) as $id ) {
			$wpdb->delete( MTAL_Account_OTP_Storage::audit_table(), array( 'operation_id' => $id ), array( '%s' ) );
			$wpdb->delete( MTAL_Account_OTP_Storage::challenges_table(), array( 'challenge_id' => $id ), array( '%s' ) );
		}
		foreach ( array_unique( $flow_hashes ) as $hash ) {
			$wpdb->delete( MTAL_Account_OTP_Storage::flows_table(), array( 'flow_hash' => $hash ), array( '%s' ) );
			foreach ( array( 'request', 'verify' ) as $action ) {
				$scope = hash_hmac( 'sha256', $action . '|subject|' . $hash, wp_salt( 'auth' ) );
				$wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $scope ), array( '%s' ) );
			}
		}
		foreach ( $source_limit_hashes as $hash ) {
			if ( empty( $source_limit_preexisting[ $hash ] ) ) {
				$wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $hash ), array( '%s' ) );
			}
		}
	}

	public function __invoke( $args, $assoc_args ) {
		$this->run( $args, $assoc_args );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'mtal otp-test', 'MTAL_Account_OTP_Test_Harness' );
}
