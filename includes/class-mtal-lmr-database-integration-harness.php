<?php
/**
 * Staging-only MySQL integration harness for the LMR lock and transaction primitives.
 * HTTP is not supported. Requires WP-CLI, an explicitly selected administrator,
 * the exact staging hostname and an explicit confirmation.
 * Creates one uniquely named scratch InnoDB table and never writes to MTAL
 * identity, account, booking or order tables.
 *
 * Run: wp --user=<administrator-id> mtal lmr-db-test run --confirm-staging=f.alachiqh.ir
 */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

final class MTAL_LMR_Database_Integration_Harness {
	public function run( $args, $assoc_args ) {
		global $wpdb;

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$confirmation = isset( $assoc_args['confirm-staging'] ) ? strtolower( (string) $assoc_args['confirm-staging'] ) : '';
		$actor_id = get_current_user_id();
		if ( 'f.alachiqh.ir' !== $host || 'f.alachiqh.ir' !== $confirmation ) {
			WP_CLI::error( 'این فرمان فقط روی f.alachiqh.ir و با --confirm-staging=f.alachiqh.ir مجاز است.' );
		}
		if ( ! $actor_id || ! user_can( $actor_id, 'manage_options' ) ) {
			WP_CLI::error( 'اجرای آزمون فقط با انتخاب صریح حساب مدیرکل از طریق --user مجاز است.' );
		}
		if ( ! class_exists( 'MTAL_Customer_Identity_Operations' ) || ! class_exists( 'wpdb' ) ||
			! defined( 'DB_USER' ) || ! defined( 'DB_PASSWORD' ) || ! defined( 'DB_NAME' ) || ! defined( 'DB_HOST' ) || empty( $wpdb->dbh ) ) {
			WP_CLI::error( 'سرویس هویت یا امکان ساخت اتصال مستقل دیتابیس در دسترس نیست.' );
		}

		$suffix = strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
		$table = $wpdb->prefix . 'mtal_lmr_dbtest_' . $suffix;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			WP_CLI::error( 'نام جدول scratch آزمون معتبر نیست.' );
		}

		$second_db = null;
		$table_created = false;
		$transaction_started = false;
		$second_lock_held = false;
		$primary_locks = array();
		$lock_name = '';
		$failure = '';
		$cleanup_failure = '';
		$cases = array();

		try {
			$second_db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			if ( ! $second_db || empty( $second_db->dbh ) || $second_db->dbh === $wpdb->dbh ) {
				throw new RuntimeException( 'اتصال دوم مستقل MySQL ساخته نشد.' );
			}
			$primary_connection_id = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
			$second_connection_id = (string) $second_db->get_var( 'SELECT CONNECTION_ID()' );
			if ( '' === $primary_connection_id || '' === $second_connection_id || $primary_connection_id === $second_connection_id ) {
				throw new RuntimeException( 'شناسه دو نشست MySQL مستقل و متفاوت نیست.' );
			}
			$cases[] = 'دو نشست مستقل MySQL با CONNECTION_ID متفاوت ساخته شد.';
			$isolation_set = $second_db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' );
			if ( false === $isolation_set ) {
				throw new RuntimeException( 'تنظیم سطح جداسازی نشست دوم برای آزمون visibility انجام نشد.' );
			}

			$operation_id = wp_generate_uuid4();
			$lock_resources = array(
				'operation_id' => $operation_id,
				'customer_id' => wp_rand( 1000000000, 2000000000 ),
				'wp_user_id' => wp_rand( 1000000000, 2000000000 ),
			);
			$lock_name = 'mtal_id_' . substr( hash( 'sha256', 'operation_id:' . strtolower( $operation_id ) ), 0, 40 );
			$held = $second_db->get_var( $second_db->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
			if ( '1' !== (string) $held ) {
				throw new RuntimeException( 'اتصال دوم نتوانست قفل آزمایشی اختصاصی را بگیرد.' );
			}
			$second_lock_held = true;

			$blocked = MTAL_Customer_Identity_Operations::acquire_locks( $lock_resources, 0 );
			if ( ! is_wp_error( $blocked ) || 'mtal_identity_lock_unavailable' !== $blocked->get_error_code() ) {
				throw new RuntimeException( 'سرویس واقعی Lock هنگام اشغال قفل از نشست دوم، درخواست رقیب را متوقف نکرد.' );
			}
			$released = $second_db->get_var( $second_db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			$second_lock_held = false;
			if ( '1' !== (string) $released ) {
				throw new RuntimeException( 'آزادسازی قفل از نشست دوم تأیید نشد.' );
			}

			$primary_locks = MTAL_Customer_Identity_Operations::acquire_locks( $lock_resources, 1 );
			if ( is_wp_error( $primary_locks ) || ! is_array( $primary_locks ) || 3 !== count( $primary_locks ) ) {
				throw new RuntimeException( 'سرویس واقعی Lock پس از آزادشدن قفل، آن را دریافت نکرد.' );
			}
			MTAL_Customer_Identity_Operations::release_locks( $primary_locks );
			$primary_locks = array();
			$cases[] = 'قفل تولیدی MTAL در رقابت دو نشست مستقل رد و پس از آزادسازی دوباره دریافت شد.';

			$existing_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( ! empty( $wpdb->last_error ) ) {
				throw new RuntimeException( 'بررسی عدم وجود جدول scratch پیش از ساخت ناموفق بود.' );
			}
			if ( $table === $existing_table ) {
				throw new RuntimeException( 'نام جدول scratch تصادفاً از قبل وجود دارد؛ برای جلوگیری از حذف داده ناشناس آزمون متوقف شد.' );
			}
			$table_created = true;
			$created = $wpdb->query(
				"CREATE TABLE {$table} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					marker char(36) NOT NULL,
					PRIMARY KEY (id),
					UNIQUE KEY marker (marker)
				) ENGINE=InnoDB"
			);
			if ( false === $created ) {
				throw new RuntimeException( 'ساخت جدول scratch اختصاصی آزمون انجام نشد.' );
			}

			$engine = $wpdb->get_var( $wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
				$table
			) );
			if ( 'InnoDB' !== $engine ) {
				throw new RuntimeException( 'موتور جدول scratch آزمون InnoDB نیست.' );
			}

			$started = MTAL_Customer_Identity_Operations::begin_transaction( array( $table ) );
			if ( is_wp_error( $started ) || true !== $started ) {
				throw new RuntimeException( 'تابع تولیدی begin_transaction تراکنش را آغاز نکرد.' );
			}
			$transaction_started = true;

			$marker = wp_generate_uuid4();
			$inserted = $wpdb->insert( $table, array( 'marker' => $marker ), array( '%s' ) );
			if ( false === $inserted ) {
				throw new RuntimeException( 'درج داده آزمایشی داخل تراکنش انجام نشد.' );
			}
			$inside_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE marker = %s", $marker ) );
			$outside_count = (int) $second_db->get_var( $second_db->prepare( "SELECT COUNT(*) FROM {$table} WHERE marker = %s", $marker ) );
			if ( ! empty( $wpdb->last_error ) || ! empty( $second_db->last_error ) || 1 !== $inside_count || 0 !== $outside_count ) {
				throw new RuntimeException( 'خوانایی داده داخل تراکنش و پنهان‌بودن آن از نشست مستقل مطابق انتظار نبود.' );
			}

			if ( ! MTAL_Customer_Identity_Operations::rollback_transaction() ) {
				throw new RuntimeException( 'تابع تولیدی rollback_transaction شکست خورد.' );
			}
			$transaction_started = false;
			$after_primary = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE marker = %s", $marker ) );
			$after_second = (int) $second_db->get_var( $second_db->prepare( "SELECT COUNT(*) FROM {$table} WHERE marker = %s", $marker ) );
			if ( ! empty( $wpdb->last_error ) || ! empty( $second_db->last_error ) || 0 !== $after_primary || 0 !== $after_second ) {
				throw new RuntimeException( 'پس از Rollback رکورد آزمایشی در یکی از نشست‌ها باقی مانده است.' );
			}
			$cases[] = 'تراکنش واقعی InnoDB: درج، جداسازی مشاهده بین دو نشست، Rollback و نبود رکورد در هر دو نشست تأیید شد.';
		} catch ( Throwable $exception ) {
			$failure = $exception->getMessage();
		} finally {
			if ( $transaction_started && ! MTAL_Customer_Identity_Operations::rollback_transaction() ) {
				$cleanup_failure = 'Rollback اضطراری تراکنش ناموفق بود.';
			}
			if ( is_array( $primary_locks ) && ! empty( $primary_locks ) ) {
				MTAL_Customer_Identity_Operations::release_locks( $primary_locks );
			}
			if ( $second_lock_held && $second_db ) {
				$second_db->get_var( $second_db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
			if ( $table_created ) {
				if ( false === $wpdb->query( "DROP TABLE IF EXISTS {$table}" ) ) {
					$cleanup_failure = 'حذف جدول scratch آزمون تأیید نشد.';
				} else {
					$remaining_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
					if ( $table === $remaining_table || ! empty( $wpdb->last_error ) ) {
						$cleanup_failure = 'پس از DROP، نبود جدول scratch در دیتابیس تأیید نشد.';
					} else {
						$table_created = false;
					}
				}
			}
			if ( $second_db && method_exists( $second_db, 'close' ) ) {
				$second_db->close();
			}
		}

		if ( '' !== $cleanup_failure ) {
			WP_CLI::error( trim( $failure . ' ' . $cleanup_failure ) . ' وضعیت جدول scratch باید پیش از اجرای مجدد بررسی شود.' );
		}
		if ( '' !== $failure ) {
			WP_CLI::error( $failure . '؛ جدول scratch اختصاصی آزمون پاک‌سازی شد.' );
		}
		foreach ( $cases as $case ) {
			WP_CLI::log( 'PASS: ' . $case );
		}
		WP_CLI::success( 'آزمون واقعی Lock و Transaction دیتابیس پایان یافت؛ هیچ جدول هویت، حساب، رزرو یا سفارش MTAL تغییر نکرد و جدول scratch حذف شد.' );
	}

	public function __invoke( $args, $assoc_args ) {
		$this->run( $args, $assoc_args );
	}
}

WP_CLI::add_command( 'mtal lmr-db-test', 'MTAL_LMR_Database_Integration_Harness' );
