<?php
/**
 * Staging-only OTP boundary harness for TTL, immutable destinations,
 * idempotency conflicts, active-challenge replacement, rate limits and cooldown.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_OTP_Boundary_Harness {

	private static $diagnostic_capture_enabled = false;

	public static function is_diagnostic_capture_enabled() {
		return self::$diagnostic_capture_enabled;
	}

	public static function set_diagnostic_capture_enabled( $enabled ) {
		self::$diagnostic_capture_enabled = (bool) $enabled;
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

	private static function issue_args( $subject, $destinations, $key ) {
		return array(
			'purpose'         => 'login',
			'subject'         => $subject,
			'destinations'    => $destinations,
			'idempotency_key' => $key,
		);
	}

	private static function track_flow( $subject, &$flows ) {
		$hash = self::invoke_private( 'flow_hash', array( 'login', $subject ) );
		$flows[] = $hash;
		return $hash;
	}

	private static function track_source_limit( $action, &$source_hashes, &$source_preexisting ) {
		global $wpdb;
		$source = self::invoke_private( 'source_hash' );
		$hash = hash_hmac( 'sha256', $action . '|source|' . $source, wp_salt( 'auth' ) );
		$source_hashes[] = $hash;
		if ( ! array_key_exists( $hash, $source_preexisting ) ) {
			$source_preexisting[ $hash ] = $wpdb->get_var( $wpdb->prepare(
				'SELECT scope_hash FROM ' . MTAL_Account_OTP_Storage::limits_table() . ' WHERE scope_hash = %s LIMIT 1',
				$hash
			) );
		}
		return $hash;
	}

	private static function cleanup( $challenge_ids, $flow_hashes, $source_hashes, $source_preexisting ) {
		global $wpdb;
		$ok = true;

		// Discover every challenge attached to our unique test flows, including
		// a row committed before a later delivery/persistence error was returned.
		foreach ( array_unique( $flow_hashes ) as $flow_hash ) {
			$rows = $wpdb->get_col( $wpdb->prepare(
				'SELECT challenge_id FROM ' . MTAL_Account_OTP_Storage::challenges_table() . ' WHERE flow_hash = %s',
				$flow_hash
			) );
			if ( ! empty( $wpdb->last_error ) ) {
				$ok = false;
			} elseif ( is_array( $rows ) ) {
				$challenge_ids = array_merge( $challenge_ids, $rows );
			}
		}

		foreach ( array_unique( $challenge_ids ) as $id ) {
			$audit_result = $wpdb->delete( MTAL_Account_OTP_Storage::audit_table(), array( 'operation_id' => $id ), array( '%s' ) );
			$challenge_result = $wpdb->delete( MTAL_Account_OTP_Storage::challenges_table(), array( 'challenge_id' => $id ), array( '%s' ) );
			if ( false === $audit_result || false === $challenge_result ) {
				$ok = false;
			}
			$remaining = MTAL_Account_OTP_Storage::get_challenge( $id );
			if ( is_wp_error( $remaining ) || $remaining ) {
				$ok = false;
			}
		}

		foreach ( array_unique( $flow_hashes ) as $flow_hash ) {
			$result = $wpdb->delete( MTAL_Account_OTP_Storage::flows_table(), array( 'flow_hash' => $flow_hash ), array( '%s' ) );
			if ( false === $result ) {
				$ok = false;
			}
			foreach ( array( 'request', 'verify' ) as $action ) {
				$scope = hash_hmac( 'sha256', $action . '|subject|' . $flow_hash, wp_salt( 'auth' ) );
				$deleted = $wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $scope ), array( '%s' ) );
				if ( false === $deleted ) {
					$ok = false;
				}
			}
		}

		foreach ( $source_hashes as $hash ) {
			if ( empty( $source_preexisting[ $hash ] ) ) {
				$deleted = $wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $hash ), array( '%s' ) );
				if ( false === $deleted ) {
					$ok = false;
				}
			}
		}
		return $ok;
	}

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

		$base = 'otp-boundary-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
		$original_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null;
		$_SERVER['REMOTE_ADDR'] = sprintf( '2001:db8::%x', random_int( 1, 65535 ) );

		$source = self::invoke_private( 'source_hash' );
		$source_hashes = array(
			hash_hmac( 'sha256', 'request|source|' . $source, wp_salt( 'auth' ) ),
			hash_hmac( 'sha256', 'verify|source|' . $source, wp_salt( 'auth' ) ),
		);
		$source_preexisting = array();
		foreach ( $source_hashes as $hash ) {
			$source_preexisting[ $hash ] = $wpdb->get_var( $wpdb->prepare(
				'SELECT scope_hash FROM ' . MTAL_Account_OTP_Storage::limits_table() . ' WHERE scope_hash = %s LIMIT 1',
				$hash
			) );
		}

		$challenge_ids = array();
		$flow_hashes = array();
		$cases = array();
		$active_ttl = 60;
		$active_policy = array();
		$provider = new MTAL_Account_OTP_Test_Sink();
		MTAL_Account_OTP_Test_Sink::$calls = 0;
		MTAL_Account_OTP_Test_Sink::$codes = array();

		$provider_filter = static function ( $original, $channel ) use ( $provider ) {
			return $provider;
		};
		$ttl_filter = static function ( $original ) use ( &$active_ttl ) {
			return $active_ttl;
		};
		$policy_filter = static function ( $defaults ) use ( &$active_policy ) {
			return array_replace_recursive( $defaults, $active_policy );
		};

		add_filter( 'mtal_account_communication_provider', $provider_filter, PHP_INT_MAX, 2 );
		add_filter( 'mtal_account_otp_ttl_seconds', $ttl_filter, PHP_INT_MAX );
		add_filter( 'mtal_account_otp_rate_policy', $policy_filter, PHP_INT_MAX );

		$failure = null;
		$cleanup_ok = false;

		try {
			// All supported TTL values and immutable expiry on idempotent replay.
			foreach ( array( 60, 90, 120, 180 ) as $ttl ) {
				$subject = $base . '-ttl-' . $ttl;
				$flow_hash = self::track_flow( $subject, $flow_hashes );
				$key = $base . '-ttl-key-' . $ttl;
				$active_ttl = $ttl;
				$before = time();
				$issued = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $key ) );
				self::assert_result( ! is_wp_error( $issued ), 'صدور OTP با TTL ' . $ttl );
				$challenge_ids[] = (string) $issued['challenge_id'];
				$row = MTAL_Account_OTP_Storage::get_challenge( $issued['challenge_id'] );
				$delta = $row ? strtotime( $row->expires_at . ' UTC' ) - strtotime( $row->created_at . ' UTC' ) : 0;
				self::assert_result( $row && 'active' === $row->status, 'ثبت Challenge با TTL ' . $ttl );
				self::assert_result( $ttl === (int) $issued['ttl_seconds'] && $delta >= $ttl - 1 && $delta <= $ttl, 'مدت انقضای واقعی ' . $ttl . ' ثانیه' );

				$original_expiry = (string) $issued['expires_at'];
				$calls_before_replay = MTAL_Account_OTP_Test_Sink::$calls;
				$active_ttl = ( 60 === $ttl ) ? 180 : 60;
				$replay = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $key ) );
				self::assert_result( ! is_wp_error( $replay ) && ! empty( $replay['idempotent'] ), 'Idempotency replay برای TTL ' . $ttl );
				self::assert_result( $original_expiry === (string) $replay['expires_at'], 'عدم تمدید TTL در replay برای ' . $ttl );
				self::assert_result( $calls_before_replay === MTAL_Account_OTP_Test_Sink::$calls, 'عدم ارسال مجدد Provider در replay برای ' . $ttl );
			}
			$cases[] = 'TTLهای ۶۰/۹۰/۱۲۰/۱۸۰ ثانیه و تثبیت انقضا در Idempotency replay';

			// Reusing one idempotency key with a different destination must conflict.
			$subject = $base . '-idempotency-conflict';
			$flow_hash = self::track_flow( $subject, $flow_hashes );
			$key = $base . '-same-key';
			$first = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $key ) );
			self::assert_result( ! is_wp_error( $first ), 'صدور اولیه برای تعارض Idempotency' );
			$challenge_ids[] = (string) $first['challenge_id'];
			$calls_before_conflict = MTAL_Account_OTP_Test_Sink::$calls;
			$conflict = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000001' ), $key ) );
			self::assert_result( is_wp_error( $conflict ) && 'mtal_otp_idempotency_conflict' === $conflict->get_error_code(), 'رد Idempotency key با مقصد متفاوت' );
			$still_active = MTAL_Account_OTP_Storage::get_challenge( $first['challenge_id'] );
			self::assert_result( $still_active && 'active' === $still_active->status, 'حفظ Challenge اصلی پس از تعارض Idempotency' );
			self::assert_result( $calls_before_conflict === MTAL_Account_OTP_Test_Sink::$calls, 'عدم ارسال Provider در تعارض Idempotency' );
			$cases[] = 'رد Idempotency key تکراری با مقصد متفاوت';

			// Destination mismatch revokes the old challenge; a fresh destination gets a new challenge.
			$subject = $base . '-destination-change';
			$flow_hash = self::track_flow( $subject, $flow_hashes );
			$old_destination = array( 'sms' => '09120000000' );
			$new_destination = array( 'sms' => '09120000002' );
			$old_issue = MTAL_Account_OTP::issue( self::issue_args( $subject, $old_destination, $base . '-destination-old' ) );
			self::assert_result( ! is_wp_error( $old_issue ), 'صدور OTP پیش از تغییر مقصد' );
			$challenge_ids[] = (string) $old_issue['challenge_id'];
			$old_code = MTAL_Account_OTP_Test_Sink::last_code();
			$mismatch = MTAL_Account_OTP::verify( $old_issue['challenge_id'], 'login', $subject, $old_code, $new_destination );
			self::assert_result( is_wp_error( $mismatch ) && 'mtal_otp_invalid_or_expired' === $mismatch->get_error_code(), 'رد تأیید با مقصد تغییرکرده' );
			$old_row = MTAL_Account_OTP_Storage::get_challenge( $old_issue['challenge_id'] );
			self::assert_result( $old_row && 'revoked' === $old_row->status, 'ابطال Challenge پس از تغییر مقصد' );
			$mismatch_audits = (int) $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::audit_table() . ' WHERE operation_id = %s AND event_type = %s',
				$old_issue['challenge_id'],
				'otp_destination_mismatch'
			) );
			self::assert_result( 1 === $mismatch_audits, 'ثبت Audit تغییر مقصد' );

			$new_issue = MTAL_Account_OTP::issue( self::issue_args( $subject, $new_destination, $base . '-destination-new' ) );
			self::assert_result( ! is_wp_error( $new_issue ), 'صدور OTP تازه برای مقصد جدید' );
			$challenge_ids[] = (string) $new_issue['challenge_id'];
			$new_code = MTAL_Account_OTP_Test_Sink::last_code();
			$new_verified = MTAL_Account_OTP::verify( $new_issue['challenge_id'], 'login', $subject, $new_code, $new_destination );
			self::assert_result( ! is_wp_error( $new_verified ) && ! empty( $new_verified['verified'] ), 'تأیید OTP تازه برای مقصد جدید' );
			$cases[] = 'ابطال مقصد قبلی و صدور/تأیید درخواست تازه برای مقصد جدید';

			// Only the latest issued challenge may remain active for a flow.
			$subject = $base . '-latest-only';
			$flow_hash = self::track_flow( $subject, $flow_hashes );
			$first = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $base . '-latest-one' ) );
			self::assert_result( ! is_wp_error( $first ), 'صدور Challenge اول' );
			$challenge_ids[] = (string) $first['challenge_id'];
			$first_code = MTAL_Account_OTP_Test_Sink::last_code();
			$second = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $base . '-latest-two' ) );
			self::assert_result( ! is_wp_error( $second ), 'صدور Challenge دوم' );
			$challenge_ids[] = (string) $second['challenge_id'];
			$first_row = MTAL_Account_OTP_Storage::get_challenge( $first['challenge_id'] );
			$second_row = MTAL_Account_OTP_Storage::get_challenge( $second['challenge_id'] );
			$active_count = (int) $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::challenges_table() . ' WHERE flow_hash = %s AND status = %s',
				$flow_hash,
				'active'
			) );
			self::assert_result( $first_row && 'revoked' === $first_row->status && $second_row && 'active' === $second_row->status && 1 === $active_count, 'اعتبار انحصاری آخرین Challenge' );
			$old_verify = MTAL_Account_OTP::verify( $first['challenge_id'], 'login', $subject, $first_code, array( 'sms' => '09120000000' ) );
			self::assert_result( is_wp_error( $old_verify ), 'رد کد Challenge قبلی پس از صدور جدید' );
			$second_code = MTAL_Account_OTP_Test_Sink::last_code();
			$second_verify = MTAL_Account_OTP::verify( $second['challenge_id'], 'login', $subject, $second_code, array( 'sms' => '09120000000' ) );
			self::assert_result( ! is_wp_error( $second_verify ) && ! empty( $second_verify['verified'] ), 'تأیید آخرین Challenge' );
			$cases[] = 'ابطال خودکار کد قبلی و اعتبار انحصاری آخرین Challenge';

			// Request Rate Limit: first issue passes; second distinct issue is blocked.
			$subject = $base . '-request-rate-limit';
			self::track_flow( $subject, $flow_hashes );
			$active_policy = array(
				'request_subject' => array( 'limit' => 2, 'window' => 900, 'block' => 300 ),
				'request_ip'      => array( 'limit' => 1000, 'window' => 900, 'block' => 300 ),
			);
			$rate_first = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $base . '-rate-request-one' ) );
			self::assert_result( ! is_wp_error( $rate_first ), 'اولین درخواست در Rate Limit' );
			$challenge_ids[] = (string) $rate_first['challenge_id'];
			$rate_second = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $base . '-rate-request-two' ) );
			self::assert_result( is_wp_error( $rate_second ) && 'mtal_otp_rate_limited' === $rate_second->get_error_code(), 'مسدودشدن درخواست دوم در Rate Limit' );
			$active_policy = array();
			$cases[] = 'Rate Limit درخواست صدور بر مبنای Subject';

			// Request source/IP Rate Limit is independent from per-subject limits.
			$base_test_ip = $_SERVER['REMOTE_ADDR'];
			$_SERVER['REMOTE_ADDR'] = sprintf( '2001:db8::%x', random_int( 1, 65535 ) );
			self::track_source_limit( 'request', $source_hashes, $source_preexisting );
			$active_policy = array(
				'request_subject' => array( 'limit' => 1000, 'window' => 900, 'block' => 300 ),
				'request_ip'      => array( 'limit' => 2, 'window' => 900, 'block' => 300 ),
			);
			$ip_subject_one = $base . '-request-ip-one';
			$ip_subject_two = $base . '-request-ip-two';
			self::track_flow( $ip_subject_one, $flow_hashes );
			self::track_flow( $ip_subject_two, $flow_hashes );
			$ip_first = MTAL_Account_OTP::issue( self::issue_args( $ip_subject_one, array( 'sms' => '09120000000' ), $base . '-request-ip-one-key' ) );
			self::assert_result( ! is_wp_error( $ip_first ), 'اولین درخواست در Rate Limit مبدأ' );
			$challenge_ids[] = (string) $ip_first['challenge_id'];
			$ip_second = MTAL_Account_OTP::issue( self::issue_args( $ip_subject_two, array( 'sms' => '09120000000' ), $base . '-request-ip-two-key' ) );
			self::assert_result( is_wp_error( $ip_second ) && 'mtal_otp_rate_limited' === $ip_second->get_error_code(), 'مسدودشدن درخواست دوم از همان IP' );
			$active_policy = array();
			$_SERVER['REMOTE_ADDR'] = $base_test_ip;
			$cases[] = 'Rate Limit درخواست صدور بر مبنای IP مستقل از Subject';

			// Verify Rate Limit blocks the next verification without consuming the challenge.
			$subject = $base . '-verify-rate-limit';
			self::track_flow( $subject, $flow_hashes );
			$verify_issue = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $base . '-rate-verify' ) );
			self::assert_result( ! is_wp_error( $verify_issue ), 'صدور Challenge برای Rate Limit تأیید' );
			$challenge_ids[] = (string) $verify_issue['challenge_id'];
			$verify_code = MTAL_Account_OTP_Test_Sink::last_code();
			$active_policy = array(
				'verify_subject' => array( 'limit' => 2, 'window' => 900, 'block' => 300 ),
				'verify_ip'      => array( 'limit' => 1000, 'window' => 900, 'block' => 300 ),
			);
			$wrong = MTAL_Account_OTP::verify( $verify_issue['challenge_id'], 'login', $subject, '000000', array( 'sms' => '09120000000' ) );
			self::assert_result( is_wp_error( $wrong ) && 'mtal_otp_invalid_or_expired' === $wrong->get_error_code(), 'اولین تلاش اشتباه در Verify Rate Limit' );
			$blocked_verify = MTAL_Account_OTP::verify( $verify_issue['challenge_id'], 'login', $subject, $verify_code, array( 'sms' => '09120000000' ) );
			self::assert_result( is_wp_error( $blocked_verify ) && 'mtal_otp_rate_limited' === $blocked_verify->get_error_code(), 'مسدودشدن تلاش بعدی Verify' );
			$verify_row = MTAL_Account_OTP_Storage::get_challenge( $verify_issue['challenge_id'] );
			self::assert_result( $verify_row && 'active' === $verify_row->status && 1 === (int) $verify_row->attempts, 'عدم مصرف Challenge در اثر Rate Limit' );
			$active_policy = array();
			$cases[] = 'Rate Limit تأیید و حفظ Challenge در زمان مسدودیت';

			// Verify source/IP Rate Limit spans distinct subjects and leaves the blocked challenge untouched.
			$ip_verify_subject_one = $base . '-verify-ip-one';
			$ip_verify_subject_two = $base . '-verify-ip-two';
			self::track_flow( $ip_verify_subject_one, $flow_hashes );
			self::track_flow( $ip_verify_subject_two, $flow_hashes );
			$ip_verify_one = MTAL_Account_OTP::issue( self::issue_args( $ip_verify_subject_one, array( 'sms' => '09120000000' ), $base . '-verify-ip-one-key' ) );
			self::assert_result( ! is_wp_error( $ip_verify_one ), 'صدور Challenge اول برای Rate Limit IP تأیید' );
			$challenge_ids[] = (string) $ip_verify_one['challenge_id'];
			$ip_verify_two = MTAL_Account_OTP::issue( self::issue_args( $ip_verify_subject_two, array( 'sms' => '09120000000' ), $base . '-verify-ip-two-key' ) );
			self::assert_result( ! is_wp_error( $ip_verify_two ), 'صدور Challenge دوم برای Rate Limit IP تأیید' );
			$challenge_ids[] = (string) $ip_verify_two['challenge_id'];
			$ip_verify_two_code = MTAL_Account_OTP_Test_Sink::last_code();
			$_SERVER['REMOTE_ADDR'] = sprintf( '2001:db8::%x', random_int( 1, 65535 ) );
			self::track_source_limit( 'verify', $source_hashes, $source_preexisting );
			$active_policy = array(
				'verify_subject' => array( 'limit' => 1000, 'window' => 900, 'block' => 300 ),
				'verify_ip'      => array( 'limit' => 2, 'window' => 900, 'block' => 300 ),
			);
			$ip_wrong = MTAL_Account_OTP::verify( $ip_verify_one['challenge_id'], 'login', $ip_verify_subject_one, '000000', array( 'sms' => '09120000000' ) );
			self::assert_result( is_wp_error( $ip_wrong ) && 'mtal_otp_invalid_or_expired' === $ip_wrong->get_error_code(), 'اولین Verify از IP محدودشده' );
			$ip_blocked = MTAL_Account_OTP::verify( $ip_verify_two['challenge_id'], 'login', $ip_verify_subject_two, $ip_verify_two_code, array( 'sms' => '09120000000' ) );
			self::assert_result( is_wp_error( $ip_blocked ) && 'mtal_otp_rate_limited' === $ip_blocked->get_error_code(), 'مسدودشدن Verify دوم از همان IP' );
			$ip_blocked_row = MTAL_Account_OTP_Storage::get_challenge( $ip_verify_two['challenge_id'] );
			self::assert_result( $ip_blocked_row && 'active' === $ip_blocked_row->status && 0 === (int) $ip_blocked_row->attempts, 'عدم تغییر Challenge دوم در Rate Limit IP' );
			$active_policy = array();
			$_SERVER['REMOTE_ADDR'] = $base_test_ip;
			$cases[] = 'Rate Limit تأیید بر مبنای IP مستقل از Subject';

			// Use a dedicated synthetic source and generous request limits so
			// earlier scenarios cannot mask the cooldown result with Rate Limit.
			$_SERVER['REMOTE_ADDR'] = sprintf( '2001:db8::%x', random_int( 1, 65535 ) );
			self::track_source_limit( 'request', $source_hashes, $source_preexisting );
			$active_policy = array(
				'request_subject' => array( 'limit' => 1000, 'window' => 900, 'block' => 300 ),
				'request_ip'      => array( 'limit' => 1000, 'window' => 900, 'block' => 300 ),
			);
			// Runtime cooldowns: seed prior expiry count, expire only the isolated test row,
			// and verify the server-side retry_after for each configured step.
			$cooldown_steps = array( 1 => 30, 2 => 60, 3 => 120, 4 => 300 );
			foreach ( $cooldown_steps as $prior_count => $expected_wait ) {
				$subject = $base . '-cooldown-' . $expected_wait;
				$flow_hash = self::track_flow( $subject, $flow_hashes );
				$issued = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $base . '-cooldown-key-' . $expected_wait ) );
				self::assert_result( ! is_wp_error( $issued ), 'صدور Challenge برای Cooldown ' . $expected_wait );
				$challenge_ids[] = (string) $issued['challenge_id'];
				$now = gmdate( 'Y-m-d H:i:s', time() );
				self::assert_result( MTAL_Account_OTP_Storage::save_flow_state( $flow_hash, $prior_count, $now, null ), 'ثبت شمارنده انقضای قبلی برای Cooldown ' . $expected_wait );
				$expired_at = gmdate( 'Y-m-d H:i:s', time() - 1 );
				self::assert_result( MTAL_Account_OTP_Storage::update_challenge( $issued['challenge_id'], array( 'expires_at' => $expired_at ) ), 'منقضی‌کردن ردیف اختصاصی Cooldown ' . $expected_wait );
				self::set_diagnostic_capture_enabled( true );
				try {
					$blocked = MTAL_Account_OTP::issue( self::issue_args( $subject, array( 'sms' => '09120000000' ), $base . '-cooldown-retry-' . $expected_wait ) );
				} finally {
					self::set_diagnostic_capture_enabled( false );
				}
				if ( ! is_wp_error( $blocked ) ) {
					throw new RuntimeException( 'اعمال Cooldown ' . $expected_wait . '؛ درخواست به‌جای خطای WP_Error موفق شد.' );
				}
				self::assert_result( 'mtal_otp_resend_wait' === $blocked->get_error_code(), 'اعمال Cooldown ' . $expected_wait . '؛ خطای واقعی: ' . $blocked->get_error_code() );
				$data = $blocked->get_error_data();
				$retry_after = is_array( $data ) && isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 0;
				self::assert_result( $retry_after >= $expected_wait - 5 && $retry_after <= $expected_wait, 'مقدار retry_after برای Cooldown ' . $expected_wait );
				$flow_state = MTAL_Account_OTP_Storage::get_flow_state( $flow_hash );
				self::assert_result( $flow_state && (int) $flow_state->consecutive_expirations === $prior_count + 1, 'ثبت شمارنده انقضا برای Cooldown ' . $expected_wait );
			}
			$cases[] = 'Cooldown پلکانی Runtime: ۳۰/۶۰/۱۲۰/۳۰۰ ثانیه';
			$active_policy = array();
			$_SERVER['REMOTE_ADDR'] = $base_test_ip;

			self::assert_result( MTAL_Account_OTP_Test_Sink::$calls > 0, 'تمام ارسال‌ها از Fake Provider انجام شده‌اند' );
		} catch ( Throwable $exception ) {
			$failure = $exception->getMessage();
		} finally {
			remove_filter( 'mtal_account_communication_provider', $provider_filter, PHP_INT_MAX );
			remove_filter( 'mtal_account_otp_ttl_seconds', $ttl_filter, PHP_INT_MAX );
			remove_filter( 'mtal_account_otp_rate_policy', $policy_filter, PHP_INT_MAX );
			$cleanup_ok = self::cleanup( $challenge_ids, $flow_hashes, $source_hashes, $source_preexisting );
			if ( null === $original_ip ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $original_ip;
			}
		}

		if ( ! $cleanup_ok ) {
			WP_CLI::error( 'پاک‌سازی یا راستی‌آزمایی پاک‌سازی داده‌های اختصاصی Harness کامل نشد؛ جداول OTP باید بررسی شوند.' );
		}
		if ( null !== $failure ) {
			WP_CLI::error( $failure . '؛ Provider جعلی استفاده شد و پاک‌سازی داده‌های اختصاصی تأیید شد.' );
		}

		foreach ( $cases as $case ) {
			WP_CLI::log( 'PASS: ' . $case );
		}
		WP_CLI::success( 'آزمون مرزهای OTP پایان یافت؛ فقط Fake Provider استفاده شد، پیام واقعی ارسال نشد و داده‌های اختصاصی آزمون پاک‌سازی شدند. تعداد فراخوانی Fake Provider: ' . MTAL_Account_OTP_Test_Sink::$calls );
	}

	public function __invoke( $args, $assoc_args ) {
		$this->run( $args, $assoc_args );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'mtal otp-test-boundaries', 'MTAL_Account_OTP_Boundary_Harness' );
}
