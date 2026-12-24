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


/**
 * Isolated contention test for the OTP per-flow MySQL advisory lock.
 *
 * Uses a second, independent database connection to hold the exact flow lock.
 * The regular issue() path must time out with mtal_otp_flow_busy before it
 * writes a challenge or reaches the communication provider. Once the lock is
 * released, one controlled issue must succeed through the in-memory sink.
 *
 * This verifies lock contention/serialization, not a full multi-process race
 * between two issue() calls. It is intentionally named and reported narrowly.
 */
final class MTAL_Account_OTP_Concurrency_Harness {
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
		if ( ! class_exists( 'wpdb' ) || ! defined( 'DB_USER' ) || ! defined( 'DB_PASSWORD' ) || ! defined( 'DB_NAME' ) || ! defined( 'DB_HOST' ) ) {
			WP_CLI::error( 'ساخت اتصال مستقل دیتابیس برای آزمون هم‌زمانی ممکن نیست.' );
		}

		$subject = 'otp-concurrency-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
		$flow_hash = self::invoke_private( 'flow_hash', array( 'login', $subject ) );
		$lock_name = 'mtal_otp_' . substr( $flow_hash, 0, 40 );
		$idempotency_key = 'otp-concurrency-key-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
		$idempotency_hash = self::invoke_private( 'idempotency_hash', array( 'login', $idempotency_key ) );
		$second_db = null;
		$lock_held = false;
		$challenge_id = '';
		$filter = null;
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
		MTAL_Account_OTP_Test_Sink::$calls = 0;
		MTAL_Account_OTP_Test_Sink::$codes = array();
		$filter = static function ( $original, $channel ) use ( $provider ) {
			return $provider;
		};
		add_filter( 'mtal_account_communication_provider', $filter, PHP_INT_MAX, 2 );

		try {
			$second_db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			if ( ! $second_db || empty( $second_db->dbh ) || empty( $wpdb->dbh ) || $second_db->dbh === $wpdb->dbh ) {
				throw new RuntimeException( 'اتصال مستقل دیتابیس برای آزمون ساخته نشد.' );
			}
			$acquired = $second_db->get_var( $second_db->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
			if ( '1' !== (string) $acquired ) {
				throw new RuntimeException( 'اتصال دوم نتوانست قفل اختصاصی Flow را در اختیار بگیرد.' );
			}
			$lock_held = true;

			$blocked = MTAL_Account_OTP::issue( array(
				'purpose' => 'login',
				'subject' => $subject,
				'destinations' => array( 'sms' => '09120000000' ),
				'idempotency_key' => $idempotency_key,
			) );
			if ( ! is_wp_error( $blocked ) || 'mtal_otp_flow_busy' !== $blocked->get_error_code() ) {
				throw new RuntimeException( 'درخواست در زمان اشغال قفل Flow با کد مورد انتظار متوقف نشد.' );
			}
			if ( 0 !== MTAL_Account_OTP_Test_Sink::$calls ) {
				throw new RuntimeException( 'Provider پیش از آزادشدن قفل Flow فراخوانی شد.' );
			}
			$absent = MTAL_Account_OTP_Storage::get_by_idempotency_hash( $idempotency_hash );
			if ( is_wp_error( $absent ) || null !== $absent ) {
				throw new RuntimeException( 'درخواست مسدودشده نباید Challenge یا Idempotency row ایجاد کند.' );
			}

			$released = $second_db->get_var( $second_db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			$lock_held = false;
			if ( '1' !== (string) $released ) {
				throw new RuntimeException( 'آزادسازی قفل Flow از اتصال دوم تأیید نشد.' );
			}

			$issued = MTAL_Account_OTP::issue( array(
				'purpose' => 'login',
				'subject' => $subject,
				'destinations' => array( 'sms' => '09120000000' ),
				'idempotency_key' => $idempotency_key,
			) );
			if ( is_wp_error( $issued ) ) {
				throw new RuntimeException( 'پس از آزادشدن قفل، صدور OTP موفق نشد: ' . $issued->get_error_code() );
			}
			$challenge_id = (string) $issued['challenge_id'];
			$row = MTAL_Account_OTP_Storage::get_challenge( $challenge_id );
			if ( ! $row || 'active' !== $row->status || ! hash_equals( $flow_hash, (string) $row->flow_hash ) ) {
				throw new RuntimeException( 'پس از آزادشدن قفل، دقیقاً یک Challenge فعال قابل تأیید نبود.' );
			}
			$replay = MTAL_Account_OTP::issue( array(
				'purpose' => 'login',
				'subject' => $subject,
				'destinations' => array( 'sms' => '09120000000' ),
				'idempotency_key' => $idempotency_key,
			) );
			if ( is_wp_error( $replay ) || empty( $replay['idempotent'] ) || $challenge_id !== (string) $replay['challenge_id'] ) {
				throw new RuntimeException( 'درخواست پس از آزادشدن قفل، Idempotency مورد انتظار را حفظ نکرد.' );
			}
			if ( 1 !== MTAL_Account_OTP_Test_Sink::$calls ) {
				throw new RuntimeException( 'پس از آزادشدن قفل باید فقط یک ارسال به Provider جعلی انجام شود.' );
			}
		} catch ( Throwable $exception ) {
			$failure = $exception->getMessage();
		} finally {
			if ( $lock_held && $second_db ) {
				$second_db->get_var( $second_db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
			if ( $second_db && method_exists( $second_db, 'close' ) ) {
				$second_db->close();
			}
			remove_filter( 'mtal_account_communication_provider', $filter, PHP_INT_MAX );
			if ( '' === $challenge_id ) {
				$possibly_created = MTAL_Account_OTP_Storage::get_by_idempotency_hash( $idempotency_hash );
				if ( $possibly_created && ! is_wp_error( $possibly_created ) ) {
					$challenge_id = (string) $possibly_created->challenge_id;
				}
			}
			if ( '' !== $challenge_id ) {
				$wpdb->delete( MTAL_Account_OTP_Storage::audit_table(), array( 'operation_id' => $challenge_id ), array( '%s' ) );
				$wpdb->delete( MTAL_Account_OTP_Storage::challenges_table(), array( 'challenge_id' => $challenge_id ), array( '%s' ) );
			}
			$wpdb->delete( MTAL_Account_OTP_Storage::flows_table(), array( 'flow_hash' => $flow_hash ), array( '%s' ) );
			foreach ( array( 'request', 'verify' ) as $action ) {
				$scope = hash_hmac( 'sha256', $action . '|subject|' . $flow_hash, wp_salt( 'auth' ) );
				$wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $scope ), array( '%s' ) );
			}
			foreach ( $source_limit_hashes as $hash ) {
				if ( empty( $source_limit_preexisting[ $hash ] ) ) {
					$wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $hash ), array( '%s' ) );
				}
			}
		}

		if ( isset( $failure ) ) {
			WP_CLI::error( $failure . '؛ داده‌های شناخته‌شده آزمون پاک‌سازی شدند.' );
		}
		WP_CLI::log( 'PASS: قفل Flow از اتصال مستقل دیتابیس اشغال شد و درخواست رقیب با mtal_otp_flow_busy متوقف شد.' );
		WP_CLI::log( 'PASS: پیش از آزادشدن قفل هیچ Challenge یا فراخوانی Provider ایجاد نشد.' );
		WP_CLI::log( 'PASS: پس از آزادشدن قفل یک Challenge صادر شد و replay همان Challenge را برگرداند.' );
		WP_CLI::success( 'آزمون contention قفل OTP پایان یافت؛ فقط Provider جعلی استفاده شد و داده‌های اختصاصی آزمون پاک‌سازی شدند. تعداد فراخوانی Provider جعلی: ' . MTAL_Account_OTP_Test_Sink::$calls );
	}

	private static function invoke_private( $method, $args = array() ) {
		$reflection = new ReflectionMethod( 'MTAL_Account_OTP', $method );
		$reflection->setAccessible( true );
		return $reflection->invokeArgs( null, $args );
	}

	public function __invoke( $args, $assoc_args ) {
		$this->run( $args, $assoc_args );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'mtal otp-test-concurrency', 'MTAL_Account_OTP_Concurrency_Harness' );
}


/**
 * Controlled transaction-failure harness for ACC-OTP-015.
 * One-shot in-memory failpoints are armed only by this WP-CLI command after
 * exact staging-host confirmation. No public filter, DB trigger, schema
 * change or real communication provider is used. The commit case aborts
 * immediately before COMMIT is issued; it does not simulate an ambiguous
 * server-side commit outcome.
 */
final class MTAL_Account_OTP_Failure_Harness {
	private static $armed_failpoint = '';
	private static $attempt_ids = array();

	private static function authorized_runtime() {
		return defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' )
			&& 'f.alachiqh.ir' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	public static function capture_challenge_attempt( $data ) {
		if ( self::authorized_runtime() && ! empty( $data['challenge_id'] ) ) {
			self::$attempt_ids[] = (string) $data['challenge_id'];
		}
	}

	public static function consume_failpoint( $name ) {
		if ( ! self::authorized_runtime() || '' === self::$armed_failpoint || self::$armed_failpoint !== (string) $name ) {
			return false;
		}
		self::$armed_failpoint = '';
		return true;
	}

	private static function arm( $name ) {
		if ( ! self::authorized_runtime() ) {
			throw new RuntimeException( 'Failpoint خارج از محیط مجاز قابل فعال‌سازی نیست.' );
		}
		self::$armed_failpoint = (string) $name;
	}

	private static function disarm() {
		self::$armed_failpoint = '';
	}

	private static function invoke_private( $method, $args = array() ) {
		$reflection = new ReflectionMethod( 'MTAL_Account_OTP', $method );
		$reflection->setAccessible( true );
		return $reflection->invokeArgs( null, $args );
	}

	private static function assert_result( $condition, $label ) {
		if ( ! $condition ) {
			throw new RuntimeException( 'آزمون ناموفق: ' . $label );
		}
	}

	private static function issue_args( $subject, $key ) {
		return array(
			'purpose' => 'login',
			'subject' => $subject,
			'destinations' => array( 'sms' => '09120000000' ),
			'idempotency_key' => $key,
		);
	}

	private static function run_case( $label, $failpoint, $expected_error, $subject, $key, &$records ) {
		global $wpdb;
		$flow_hash = self::invoke_private( 'flow_hash', array( 'login', $subject ) );
		$source_hash = self::invoke_private( 'source_hash' );
		$subject_limit = hash_hmac( 'sha256', 'request|subject|' . $flow_hash, wp_salt( 'auth' ) );
		$source_limit = hash_hmac( 'sha256', 'request|source|' . $source_hash, wp_salt( 'auth' ) );
		$preexisting = array();
		foreach ( array( $subject_limit, $source_limit ) as $scope ) {
			$preexisting[ $scope ] = $wpdb->get_var( $wpdb->prepare(
				'SELECT scope_hash FROM ' . MTAL_Account_OTP_Storage::limits_table() . ' WHERE scope_hash = %s LIMIT 1',
				$scope
			) );
		}
		$record_index = count( $records );
		$records[] = array( 'label' => $label, 'flow_hash' => $flow_hash, 'challenge_id' => '', 'limits' => $preexisting );

		self::$attempt_ids = array();
		MTAL_Account_OTP_Test_Sink::$calls = 0;
		self::arm( $failpoint );
		try {
			$result = MTAL_Account_OTP::issue( self::issue_args( $subject, $key ) );
		} finally {
			self::disarm();
		}
		// Capture the generated ID before assertions so cleanup can still remove
		// any row if a failpoint unexpectedly fails to trigger.
		$id = 1 === count( self::$attempt_ids ) ? self::$attempt_ids[0] : '';
		$records[ $record_index ]['challenge_id'] = $id;
		self::assert_result( is_wp_error( $result ), $label . ': عملیات باید متوقف شود' );
		self::assert_result( $expected_error === $result->get_error_code(), $label . ': کد خطای مورد انتظار' );
		self::assert_result( '' !== $id, $label . ': ثبت شناسه Challenge در حافظه Harness' );

		$challenge_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::challenges_table() . ' WHERE challenge_id = %s', $id ) );
		$flow_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::flows_table() . ' WHERE flow_hash = %s', $flow_hash ) );
		$audit_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::audit_table() . ' WHERE operation_id = %s', $id ) );
		self::assert_result( 0 === $challenge_count, $label . ': نبود Challenge پس از Rollback' );
		self::assert_result( 0 === $flow_count, $label . ': نبود Flow پس از Rollback' );
		self::assert_result( 0 === $audit_count, $label . ': نبود Audit پس از Rollback' );
		self::assert_result( 0 === MTAL_Account_OTP_Test_Sink::$calls, $label . ': عدم فراخوانی Provider پیش از Commit' );
	}

	private static function cleanup( $records ) {
		global $wpdb;
		$clean = true;
		foreach ( $records as $record ) {
			$id = (string) $record['challenge_id'];
			$flow = (string) $record['flow_hash'];
			if ( '' !== $id ) {
				$wpdb->delete( MTAL_Account_OTP_Storage::audit_table(), array( 'operation_id' => $id ), array( '%s' ) );
				$wpdb->delete( MTAL_Account_OTP_Storage::challenges_table(), array( 'challenge_id' => $id ), array( '%s' ) );
			}
			$wpdb->delete( MTAL_Account_OTP_Storage::flows_table(), array( 'flow_hash' => $flow ), array( '%s' ) );
			foreach ( $record['limits'] as $scope => $existing ) {
				if ( empty( $existing ) ) {
					$wpdb->delete( MTAL_Account_OTP_Storage::limits_table(), array( 'scope_hash' => $scope ), array( '%s' ) );
				}
			}
		}
		foreach ( $records as $record ) {
			$id = (string) $record['challenge_id'];
			$flow = (string) $record['flow_hash'];
			if ( '' !== $id ) {
				$clean = $clean && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::audit_table() . ' WHERE operation_id = %s', $id ) );
				$clean = $clean && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::challenges_table() . ' WHERE challenge_id = %s', $id ) );
			}
			$clean = $clean && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::flows_table() . ' WHERE flow_hash = %s', $flow ) );
			foreach ( $record['limits'] as $scope => $existing ) {
				if ( empty( $existing ) ) {
					$clean = $clean && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . MTAL_Account_OTP_Storage::limits_table() . ' WHERE scope_hash = %s', $scope ) );
				}
			}
		}
		return $clean;
	}

	public function run( $args, $assoc_args ) {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$confirmation = isset( $assoc_args['confirm-staging'] ) ? strtolower( (string) $assoc_args['confirm-staging'] ) : '';
		if ( 'f.alachiqh.ir' !== $host || 'f.alachiqh.ir' !== $confirmation ) {
			WP_CLI::error( 'این فرمان فقط روی f.alachiqh.ir و با --confirm-staging=f.alachiqh.ir مجاز است.' );
		}
		if ( ! MTAL_Account_OTP_Storage::tables_use_innodb() ) {
			WP_CLI::error( 'جداول OTP باید همگی InnoDB باشند؛ آزمون متوقف شد.' );
		}
		$records = array();
		$cases = array();
		$failure = '';
		$provider = new MTAL_Account_OTP_Test_Sink();
		MTAL_Account_OTP_Test_Sink::$calls = 0;
		MTAL_Account_OTP_Test_Sink::$codes = array();
		$filter = static function ( $original, $channel ) use ( $provider ) { return $provider; };
		add_filter( 'mtal_account_communication_provider', $filter, PHP_INT_MAX, 2 );
		try {
			$base = 'otp-failure-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
			$scenarios = array(
				array( '015-A: شکست insert_challenge و Rollback', 'insert_challenge', 'mtal_otp_issue_persist_failed', '-a' ),
				array( '015-B: شکست save_flow_state و Rollback', 'save_flow_state', 'mtal_otp_issue_persist_failed', '-b' ),
				array( '015-C: شکست record_audit و Rollback', 'record_audit', 'mtal_otp_issue_persist_failed', '-c' ),
				array( '015-D: لغو کنترل‌شده پیش از COMMIT و Rollback', 'commit_before_execute', 'mtal_otp_commit_uncertain', '-d' ),
			);
			foreach ( $scenarios as $scenario ) {
				self::run_case( $scenario[0], $scenario[1], $scenario[2], $base . $scenario[3], $base . '-key' . $scenario[3], $records );
				$cases[] = $scenario[0];
			}
		} catch ( Throwable $exception ) {
			$failure = $exception->getMessage();
		} finally {
			self::disarm();
			remove_filter( 'mtal_account_communication_provider', $filter, PHP_INT_MAX );
			$clean = self::cleanup( $records );
		}
		if ( ! $clean ) {
			WP_CLI::error( 'پاک‌سازی کامل داده‌های اختصاصی آزمون تأیید نشد؛ جداول OTP باید بررسی شوند.' );
		}
		if ( '' !== $failure ) {
			WP_CLI::error( $failure . '؛ داده‌های ثبت‌شده آزمون پاک‌سازی شدند.' );
		}
		foreach ( $cases as $case ) { WP_CLI::log( 'PASS: ' . $case ); }
		WP_CLI::success( 'ACC-OTP-015 پایان یافت؛ چهار مسیر Rollback تأیید شد، Provider جعلی فراخوانی نشد و داده‌های اختصاصی پاک‌سازی شدند.' );
	}

	public function __invoke( $args, $assoc_args ) { $this->run( $args, $assoc_args ); }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'mtal otp-test-failure', 'MTAL_Account_OTP_Failure_Harness' );
}
