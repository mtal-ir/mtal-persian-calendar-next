<?php
/**
 * MTAL Account OTP lifecycle: issue, deliver, verify and revoke.
 *
 * The service owns OTP validity only. WordPress remains the owner of users,
 * passwords, roles and sessions; this class never creates or authenticates a
 * WordPress user and never changes channel-verification flags.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_OTP {
	const MAX_ATTEMPTS = 5;
	const PURPOSES = array( 'login', 'email_verification', 'registration', 'profile_mobile_change', 'profile_email_change', 'password_recovery' );

	public static function init() {
		add_action( 'init', array( 'MTAL_Account_OTP_Storage', 'maybe_upgrade' ), 1 );
	}

	private static function normalize_digits( $value ) {
		return strtr( (string) $value, array(
			'۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
			'٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
		) );
	}

	private static function normalize_mobile( $value ) {
		$value = preg_replace( '/[\s\-()]+/', '', self::normalize_digits( $value ) );
		if ( 0 === strpos( $value, '+98' ) ) {
			$value = '0' . substr( $value, 3 );
		} elseif ( 0 === strpos( $value, '0098' ) ) {
			$value = '0' . substr( $value, 4 );
		} elseif ( 0 === strpos( $value, '98' ) && 12 === strlen( $value ) ) {
			$value = '0' . substr( $value, 2 );
		} elseif ( 10 === strlen( $value ) && 0 === strpos( $value, '9' ) ) {
			$value = '0' . $value;
		}
		return preg_match( '/^09[0-9]{9}$/', $value ) ? $value : '';
	}

	private static function normalize_destinations( $destinations ) {
		if ( ! is_array( $destinations ) ) {
			return new WP_Error( 'mtal_otp_destinations_invalid', 'مقصدهای دریافت کد معتبر نیستند.' );
		}
		$clean = array();
		if ( isset( $destinations['sms'] ) ) {
			$mobile = self::normalize_mobile( $destinations['sms'] );
			if ( '' === $mobile ) {
				return new WP_Error( 'mtal_otp_mobile_invalid', 'مقصد پیامک معتبر نیست.' );
			}
			$clean['sms'] = $mobile;
		}
		if ( isset( $destinations['email'] ) ) {
			$email = strtolower( sanitize_email( (string) $destinations['email'] ) );
			if ( ! is_email( $email ) ) {
				return new WP_Error( 'mtal_otp_email_invalid', 'مقصد ایمیل معتبر نیست.' );
			}
			$clean['email'] = $email;
		}
		return empty( $clean )
			? new WP_Error( 'mtal_otp_destinations_empty', 'حداقل یک مقصد تأییدشده برای دریافت کد لازم است.' )
			: $clean;
	}

	private static function normalize_subject( $subject ) {
		$subject = trim( sanitize_text_field( (string) $subject ) );
		if ( '' === $subject || strlen( $subject ) > 191 ) {
			return '';
		}
		$mobile = self::normalize_mobile( $subject );
		if ( '' !== $mobile ) {
			return $mobile;
		}
		return strtolower( $subject );
	}

	private static function flow_hash( $purpose, $subject ) {
		return hash_hmac( 'sha256', 'flow|' . $purpose . '|' . $subject, wp_salt( 'auth' ) );
	}

	private static function idempotency_hash( $purpose, $key ) {
		return hash_hmac( 'sha256', 'idempotency|' . $purpose . '|' . $key, wp_salt( 'auth' ) );
	}

	private static function request_hash( $purpose, $flow_hash, $destinations ) {
		$payload = wp_json_encode( array( 'purpose' => $purpose, 'flow_hash' => $flow_hash, 'destinations' => $destinations ) );
		return is_string( $payload ) ? hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) ) : new WP_Error( 'mtal_otp_request_fingerprint_failed', 'ساخت اثرانگشت امن درخواست OTP انجام نشد.' );
	}

	private static function source_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$ip = 'unknown-source';
		}
		return hash_hmac( 'sha256', 'source|' . $ip, wp_salt( 'auth' ) );
	}

	private static function rate_policy() {
		$defaults = array(
			'request_subject' => array( 'limit' => 10, 'window' => 900, 'block' => 900 ),
			'request_ip'      => array( 'limit' => 30, 'window' => 900, 'block' => 900 ),
			'verify_subject'  => array( 'limit' => 20, 'window' => 900, 'block' => 900 ),
			'verify_ip'       => array( 'limit' => 60, 'window' => 900, 'block' => 900 ),
		);
		$policy = apply_filters( 'mtal_account_otp_rate_policy', $defaults );
		return is_array( $policy ) ? array_replace_recursive( $defaults, $policy ) : $defaults;
	}

	private static function consume_rate_limits( $action, $flow_hash ) {
		$policy = self::rate_policy();
		$source = self::source_hash();
		$scopes = array(
			'action_subject' => hash_hmac( 'sha256', $action . '|subject|' . $flow_hash, wp_salt( 'auth' ) ),
			'action_source'  => hash_hmac( 'sha256', $action . '|source|' . $source, wp_salt( 'auth' ) ),
		);
		$subject_key = 'request' === $action ? 'request_subject' : 'verify_subject';
		$source_key  = 'request' === $action ? 'request_ip' : 'verify_ip';
		foreach ( $scopes as $scope => $hash ) {
			$settings = 'action_subject' === $scope ? $policy[ $subject_key ] : $policy[ $source_key ];
			$result = MTAL_Account_OTP_Storage::consume_rate_limit(
				$hash,
				isset( $settings['limit'] ) ? absint( $settings['limit'] ) : 1,
				isset( $settings['window'] ) ? absint( $settings['window'] ) : 900,
				isset( $settings['block'] ) ? absint( $settings['block'] ) : 900
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	private static function acquire_flow_lock( $flow_hash ) {
		global $wpdb;
		$name = 'mtal_otp_' . substr( $flow_hash, 0, 40 );
		$acquired = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) );
		return $acquired ? $name : new WP_Error( 'mtal_otp_flow_busy', 'درخواست دیگری برای این جریان در حال انجام است؛ کمی بعد دوباره تلاش کنید.' );
	}

	private static function release_flow_lock( $lock ) {
		global $wpdb;
		if ( is_string( $lock ) && '' !== $lock ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function begin_transaction() {
		global $wpdb;
		if ( ! MTAL_Account_OTP_Storage::tables_use_innodb() ) {
			return new WP_Error( 'mtal_otp_storage_engine_unsupported', 'جداول OTP برای اجرای امن تراکنش آماده نیستند.' );
		}
		return false === $wpdb->query( 'START TRANSACTION' )
			? new WP_Error( 'mtal_otp_transaction_start_failed', 'شروع تراکنش OTP انجام نشد.' )
			: true;
	}

	private static function commit_transaction() {
		global $wpdb;
		if ( class_exists( 'MTAL_Account_OTP_Failure_Harness' ) && MTAL_Account_OTP_Failure_Harness::consume_failpoint( 'commit_before_execute' ) ) {
			return new WP_Error( 'mtal_otp_commit_uncertain', 'نتیجه ثبت عملیات OTP قطعی نیست و باید وضعیت آن بررسی شود.' );
		}
		return false === $wpdb->query( 'COMMIT' )
			? new WP_Error( 'mtal_otp_commit_uncertain', 'نتیجه ثبت عملیات OTP قطعی نیست و باید وضعیت آن بررسی شود.' )
			: true;
	}

	private static function rollback_transaction() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
	}

	private static function render_message( $channel, $code ) {
		$channel = 'email' === $channel ? 'email' : 'sms';
		$option = 'mtal_notification_otp_' . $channel . '_template';
		$default = 'کد یک‌بارمصرف MTAL: {code}';
		$template = get_option( $option, $default );
		$template = is_string( $template ) ? sanitize_text_field( $template ) : '';
		$template = apply_filters( 'mtal_notification_otp_' . $channel . '_template', $template, $code );
		if ( ! is_string( $template ) || 1 !== substr_count( $template, '{code}' ) ) {
			return new WP_Error( 'mtal_otp_template_invalid', 'قالب پیام OTP باید دقیقاً یک جایگاه {code} داشته باشد.' );
		}
		$message = trim( str_replace( '{code}', (string) $code, $template ) );
		if ( '' === $message || strlen( $message ) > 4000 ) {
			return new WP_Error( 'mtal_otp_template_invalid', 'قالب نهایی پیام OTP خالی یا بیش از اندازه مجاز است.' );
		}
		return $message;
	}

	private static function email_subject() {
		$subject = get_option( 'mtal_notification_otp_email_subject', 'کد یک‌بارمصرف MTAL' );
		$subject = is_string( $subject ) ? sanitize_text_field( $subject ) : 'کد یک‌بارمصرف MTAL';
		$subject = apply_filters( 'mtal_notification_otp_email_subject', $subject );
		return is_string( $subject ) && '' !== trim( $subject ) ? sanitize_text_field( $subject ) : 'کد یک‌بارمصرف MTAL';
	}

	private static function ttl_seconds() {
		$ttl = absint( get_option( 'mtal_account_otp_ttl_seconds', 60 ) );
		$ttl = in_array( $ttl, array( 60, 90, 120, 180 ), true ) ? $ttl : 60;
		$ttl = apply_filters( 'mtal_account_otp_ttl_seconds', $ttl );
		return in_array( absint( $ttl ), array( 60, 90, 120, 180 ), true ) ? absint( $ttl ) : 60;
	}

	private static function resend_wait( $expired_count ) {
		$waits = array( 1 => 0, 2 => 30, 3 => 60, 4 => 120 );
		return isset( $waits[ $expired_count ] ) ? $waits[ $expired_count ] : ( $expired_count >= 5 ? 300 : 0 );
	}

	/**
	 * Issue one OTP for a stable flow subject. Destinations are immutable snapshots.
	 *
	 * Required args: purpose, subject, destinations, idempotency_key.
	 * Destinations must already be authorized/verified by the caller.
	 *
	 * @return array|WP_Error No OTP value or destination is returned.
	 */
	public static function issue( $args ) {
		if ( ! is_array( $args ) ) {
			return new WP_Error( 'mtal_otp_request_invalid', 'درخواست صدور کد معتبر نیست.' );
		}
		$purpose = isset( $args['purpose'] ) ? sanitize_key( $args['purpose'] ) : '';
		$subject = isset( $args['subject'] ) ? self::normalize_subject( $args['subject'] ) : '';
		$idempotency_key = isset( $args['idempotency_key'] ) ? trim( sanitize_text_field( (string) $args['idempotency_key'] ) ) : '';
		$destinations = self::normalize_destinations( isset( $args['destinations'] ) ? $args['destinations'] : array() );
		if ( ! in_array( $purpose, self::PURPOSES, true ) || '' === $subject || '' === $idempotency_key || strlen( $idempotency_key ) > 191 || is_wp_error( $destinations ) ) {
			return is_wp_error( $destinations ) ? $destinations : new WP_Error( 'mtal_otp_request_invalid', 'مشخصات درخواست OTP کامل یا معتبر نیست.' );
		}

		$flow_hash = self::flow_hash( $purpose, $subject );
		$idempotency_hash = self::idempotency_hash( $purpose, $idempotency_key );
		$request_hash = self::request_hash( $purpose, $flow_hash, $destinations );
		if ( is_wp_error( $request_hash ) ) {
			return $request_hash;
		}
		$lock = self::acquire_flow_lock( $flow_hash );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		try {
			$existing = MTAL_Account_OTP_Storage::get_by_idempotency_hash( $idempotency_hash );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( $existing ) {
				if ( ! hash_equals( (string) $existing->flow_hash, $flow_hash ) || ! hash_equals( (string) $existing->request_hash, $request_hash ) ) {
					return new WP_Error( 'mtal_otp_idempotency_conflict', 'شناسه تکرار درخواست قبلاً برای جریان دیگری استفاده شده است.' );
				}
				return array(
					'challenge_id' => (string) $existing->challenge_id,
					'expires_at' => (string) $existing->expires_at,
					'channels' => explode( ',', (string) $existing->channels ),
					'delivery_status' => (string) $existing->delivery_status,
					'idempotent' => true,
				);
			}

			$rate = self::consume_rate_limits( 'request', $flow_hash );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}
			$encrypted_destinations = MTAL_Account_OTP_Storage::encrypt_snapshot( $destinations );
			if ( is_wp_error( $encrypted_destinations ) ) {
				return $encrypted_destinations;
			}

			$started = self::begin_transaction();
			if ( is_wp_error( $started ) ) {
				return $started;
			}

			$now_ts = time();
			$now = gmdate( 'Y-m-d H:i:s', $now_ts );
			$flow_state = MTAL_Account_OTP_Storage::get_flow_state( $flow_hash );
			if ( is_wp_error( $flow_state ) ) {
				self::rollback_transaction();
				return $flow_state;
			}
			$expired_count = $flow_state ? absint( $flow_state->consecutive_expirations ) : 0;
			$last_issued_ts = $flow_state && ! empty( $flow_state->last_issued_at ) ? strtotime( $flow_state->last_issued_at . ' UTC' ) : 0;
			if ( $last_issued_ts && $now_ts - $last_issued_ts >= 1800 ) {
				$expired_count = 0;
			}

			$latest = MTAL_Account_OTP_Storage::get_latest_for_flow( $flow_hash );
			if ( is_wp_error( $latest ) ) {
				self::rollback_transaction();
				return $latest;
			}
			if ( $latest && 'active' === $latest->status && strtotime( $latest->expires_at . ' UTC' ) <= $now_ts ) {
				if ( ! MTAL_Account_OTP_Storage::update_challenge( $latest->challenge_id, array( 'status' => 'expired', 'expiration_counted' => 1, 'updated_at' => $now ) ) ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_expiry_update_failed', 'ثبت انقضای درخواست قبلی OTP انجام نشد.' );
				}
				$expired_count++;
			} elseif ( $latest && 'expired' === $latest->status && empty( $latest->expiration_counted ) ) {
				if ( ! MTAL_Account_OTP_Storage::update_challenge( $latest->challenge_id, array( 'expiration_counted' => 1, 'updated_at' => $now ) ) ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_expiry_update_failed', 'ثبت وضعیت انقضای درخواست قبلی OTP انجام نشد.' );
				}
				$expired_count++;
			}

			$wait = self::resend_wait( $expired_count );
			$cooldown_until_ts = 0;
			$latest_is_expired = $latest && ( 'expired' === $latest->status || ( 'active' === $latest->status && strtotime( $latest->expires_at . ' UTC' ) <= $now_ts ) );
			if ( $wait > 0 && $latest_is_expired ) {
				if ( $flow_state && ! empty( $flow_state->cooldown_until ) ) {
					$cooldown_until_ts = strtotime( $flow_state->cooldown_until . ' UTC' );
				}
				if ( ! $cooldown_until_ts ) {
					$expired_at = strtotime( $latest->expires_at . ' UTC' );
					$cooldown_until_ts = $expired_at + $wait;
				}
			}
			if ( $cooldown_until_ts > $now_ts ) {
				$cooldown_until = gmdate( 'Y-m-d H:i:s', $cooldown_until_ts );
				$prior_issue = $flow_state && ! empty( $flow_state->last_issued_at ) ? $flow_state->last_issued_at : ( $latest ? $latest->created_at : $now );
				$flow_saved = MTAL_Account_OTP_Storage::save_flow_state( $flow_hash, $expired_count, $prior_issue, $cooldown_until );
				$audit_ok = $flow_saved && MTAL_Account_OTP_Storage::record_audit( $latest->challenge_id, 'otp_resend_limited', 'blocked', array( 'purpose' => $purpose ) );
				if ( ! $audit_ok ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_audit_failed', 'ثبت رویداد امنیتی OTP انجام نشد؛ عملیات متوقف شد.' );
				}
				$commit = self::commit_transaction();
				return is_wp_error( $commit ) ? $commit : new WP_Error( 'mtal_otp_resend_wait', 'برای درخواست کد جدید باید کمی صبر کنید.', array( 'retry_after' => max( 1, $cooldown_until_ts - $now_ts ) ) );
			}

			$challenge_id = wp_generate_uuid4();
			$code = (string) apply_filters( 'mtal_account_otp_generated_code', (string) random_int( 10000, 99999 ), $purpose, $subject, $destinations );
			if ( ! preg_match( '/^[0-9]{5}$/', $code ) ) {
				self::rollback_transaction();
				return new WP_Error( 'mtal_otp_generated_code_invalid', 'کد تولیدشده OTP معتبر نیست؛ عملیات متوقف شد.' );
			}
			$messages = array();
			foreach ( array_keys( $destinations ) as $channel ) {
				$rendered_message = self::render_message( $channel, $code );
				if ( is_wp_error( $rendered_message ) ) {
					self::rollback_transaction();
					return $rendered_message;
				}
				$messages[ $channel ] = $rendered_message;
			}
			$code_hash = hash_hmac( 'sha256', $challenge_id . '|' . $purpose . '|' . $code, wp_salt( 'auth' ) );
			$expires_at = gmdate( 'Y-m-d H:i:s', $now_ts + self::ttl_seconds() );
			if ( $latest && 'active' === $latest->status ) {
				if ( ! MTAL_Account_OTP_Storage::update_challenge( $latest->challenge_id, array( 'status' => 'revoked', 'updated_at' => $now ) ) ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_previous_revoke_failed', 'ابطال درخواست قبلی OTP انجام نشد؛ کد جدید صادر نشد.' );
				}
			}
			$inserted = MTAL_Account_OTP_Storage::insert_challenge( array(
				'challenge_id' => $challenge_id,
				'operation_id' => $challenge_id,
				'idempotency_hash' => $idempotency_hash,
				'request_hash' => $request_hash,
				'purpose' => $purpose,
				'flow_hash' => $flow_hash,
				'code_hash' => $code_hash,
				'destinations_encrypted' => $encrypted_destinations,
				'channels' => implode( ',', array_keys( $destinations ) ),
				'status' => 'active',
				'delivery_status' => 'pending',
				'attempts' => 0,
				'max_attempts' => self::MAX_ATTEMPTS,
				'expires_at' => $expires_at,
				'created_at' => $now,
				'updated_at' => $now,
			) );
			$flow_saved = MTAL_Account_OTP_Storage::save_flow_state( $flow_hash, $expired_count, $now, null );
			$audit_saved = $inserted && $flow_saved && MTAL_Account_OTP_Storage::record_audit( $challenge_id, 'otp_issued', 'created', array( 'purpose' => $purpose, 'channels' => array_keys( $destinations ) ) );
			if ( ! $inserted || ! $flow_saved || ! $audit_saved ) {
				self::rollback_transaction();
				return new WP_Error( 'mtal_otp_issue_persist_failed', 'ثبت کامل درخواست OTP و گزارش امنیتی انجام نشد؛ کدی صادر نشد.' );
			}
			$commit = self::commit_transaction();
			if ( is_wp_error( $commit ) ) {
				self::rollback_transaction();
				return $commit;
			}

			$delivery = array();
			foreach ( $destinations as $channel => $destination ) {
				$context = array( 'purpose' => $purpose, 'flow_subject' => $subject, 'flow_destinations' => $destinations );
				if ( 'email' === $channel ) {
					$context['subject'] = self::email_subject();
				}
				$result = MTAL_Account_Communication::send( $channel, $destination, $messages[ $channel ], $context );
				if ( is_wp_error( $result ) ) {
					$data = $result->get_error_data();
					$data = is_array( $data ) ? $data : array();
					$delivery[ $channel ] = isset( $data['delivery_state'] ) ? sanitize_key( $data['delivery_state'] ) : 'unknown';
				} else {
					$delivery[ $channel ] = 'accepted';
				}
				$provider_label = ! is_wp_error( $result ) && isset( $result['provider'] ) ? sanitize_key( $result['provider'] ) : 'unknown';
				$route_label = 'email' === $channel ? MTAL_Account_Communication::get_email_route() : 'sms';
				$audit_details = array(
					'provider' => $provider_label,
					'route' => sanitize_key( $route_label ),
					'error_code' => is_wp_error( $result ) ? sanitize_key( $result->get_error_code() ) : '',
				);
				if ( ! MTAL_Account_OTP_Storage::record_audit( $challenge_id, 'otp_delivery_' . $channel, $delivery[ $channel ], $audit_details ) ) {
					$revoked = MTAL_Account_OTP_Storage::update_challenge( $challenge_id, array( 'status' => 'revoked', 'delivery_status' => 'unknown', 'updated_at' => current_time( 'mysql', true ) ) );
					return new WP_Error( $revoked ? 'mtal_otp_delivery_audit_failed' : 'mtal_otp_delivery_audit_revoke_failed', $revoked ? 'ثبت نتیجه ارسال در گزارش امنیتی انجام نشد؛ این کد برای جلوگیری از وضعیت مبهم باطل شد.' : 'ثبت گزارش ارسال و ابطال کد هر دو با خطا روبه‌رو شدند؛ بررسی فوری وضعیت عملیات لازم است.' );
				}
			}

			$accepted = count( array_filter( $delivery, static function ( $state ) { return 'accepted' === $state; } ) );
			$unknown = count( array_filter( $delivery, static function ( $state ) { return 'unknown' === $state; } ) );
			$delivery_status = $accepted === count( $delivery ) ? 'accepted' : ( $accepted > 0 ? 'partial' : ( $unknown > 0 ? 'unknown' : 'failed' ) );
			$delivery_saved = MTAL_Account_OTP_Storage::update_challenge( $challenge_id, array( 'delivery_status' => $delivery_status, 'updated_at' => current_time( 'mysql', true ) ) );
			if ( ! $delivery_saved ) {
				return new WP_Error( 'mtal_otp_delivery_state_persist_failed', 'ثبت وضعیت ارسال OTP انجام نشد؛ نتیجه ارسال ممکن است نامشخص باشد.', array( 'delivery_state' => 'unknown', 'retryable' => false ) );
			}

			return array(
				'challenge_id' => $challenge_id,
				'expires_at' => $expires_at,
				'ttl_seconds' => self::ttl_seconds(),
				'channels' => array_keys( $destinations ),
				'delivery_status' => $delivery_status,
				'delivery' => $delivery,
				'idempotent' => false,
			);
		} catch ( Throwable $exception ) {
			self::rollback_transaction();
			if ( class_exists( 'MTAL_Account_OTP_Boundary_Harness' ) && MTAL_Account_OTP_Boundary_Harness::is_diagnostic_capture_enabled() ) {
				$diagnostic_message = sanitize_text_field( $exception->getMessage() );
				$diagnostic_message = preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}/i', '[redacted-email]', $diagnostic_message );
				$diagnostic_message = preg_replace( '/[0-9]{6,}/', '[redacted-number]', $diagnostic_message );
				$diagnostic_message = substr( (string) $diagnostic_message, 0, 400 );
				error_log( '[MTAL OTP Harness Diagnostic] exception=' . get_class( $exception ) . '; message=' . $diagnostic_message . '; file=' . basename( $exception->getFile() ) . '; line=' . absint( $exception->getLine() ) );
			}
			return new WP_Error( 'mtal_otp_internal_error', 'در اجرای عملیات OTP خطای داخلی رخ داد؛ وضعیت عملیات باید بررسی شود.' );
		} finally {
			self::release_flow_lock( $lock );
		}
	}

	/**
	 * Verify an OTP. Wrong codes never lock the WordPress account or MTAL identity.
	 *
	 * @return array|WP_Error
	 */
	/**
	 * Read the purpose for an opaque challenge ID without exposing its subject,
	 * destination snapshot, code hash, or other stored challenge data.
	 */
	public static function get_challenge_purpose( $challenge_id ) {
		$challenge_id = sanitize_text_field( (string) $challenge_id );
		if ( ! preg_match( '/^[a-f0-9-]{36}$/i', $challenge_id ) ) {
			return new WP_Error( 'mtal_otp_challenge_invalid', 'درخواست OTP معتبر نیست.' );
		}
		$challenge = MTAL_Account_OTP_Storage::get_challenge( $challenge_id );
		if ( is_wp_error( $challenge ) ) {
			return $challenge;
		}
		if ( ! $challenge || ! in_array( (string) $challenge->purpose, self::PURPOSES, true ) || 'active' !== (string) $challenge->status ) {
			return new WP_Error( 'mtal_otp_challenge_invalid', 'درخواست OTP معتبر نیست یا قبلاً مصرف شده است.' );
		}
		return (string) $challenge->purpose;
	}

	public static function verify( $challenge_id, $purpose, $subject, $code, $destinations ) {
		$purpose = sanitize_key( (string) $purpose );
		$subject = self::normalize_subject( $subject );
		$code = self::normalize_digits( trim( (string) $code ) );
		$destinations = self::normalize_destinations( $destinations );
		if ( is_wp_error( $destinations ) ) {
			return new WP_Error( 'mtal_otp_invalid_or_expired', 'کد معتبر نیست یا مهلت آن پایان یافته است.' );
		}
		if ( ! preg_match( '/^[a-f0-9-]{36}$/i', (string) $challenge_id ) || ! in_array( $purpose, self::PURPOSES, true ) || '' === $subject || ! preg_match( '/^[0-9]{5}$/', $code ) ) {
			return new WP_Error( 'mtal_otp_invalid', 'کد یا درخواست معتبر نیست.' );
		}
		$flow_hash = self::flow_hash( $purpose, $subject );
		$request_hash = self::request_hash( $purpose, $flow_hash, $destinations );
		if ( is_wp_error( $request_hash ) ) {
			return $request_hash;
		}
		$rate = self::consume_rate_limits( 'verify', $flow_hash );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		$lock = self::acquire_flow_lock( $flow_hash );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$started = self::begin_transaction();
			if ( is_wp_error( $started ) ) {
				return $started;
			}
			$challenge = MTAL_Account_OTP_Storage::get_challenge( $challenge_id );
			if ( is_wp_error( $challenge ) ) {
				self::rollback_transaction();
				return $challenge;
			}
			if ( ! $challenge || ! hash_equals( (string) $challenge->flow_hash, $flow_hash ) || $challenge->purpose !== $purpose || 'active' !== $challenge->status ) {
				self::rollback_transaction();
				return new WP_Error( 'mtal_otp_invalid_or_expired', 'کد معتبر نیست یا مهلت آن پایان یافته است.' );
			}
			if ( ! hash_equals( (string) $challenge->request_hash, $request_hash ) ) {
				$revoked = MTAL_Account_OTP_Storage::update_challenge( $challenge_id, array( 'status' => 'revoked', 'updated_at' => current_time( 'mysql', true ) ) );
				$audit = $revoked && MTAL_Account_OTP_Storage::record_audit( $challenge_id, 'otp_destination_mismatch', 'revoked', array( 'purpose' => $purpose ) );
				if ( ! $audit ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_audit_failed', 'ثبت رویداد امنیتی انجام نشد؛ تأیید کد متوقف شد.' );
				}
				$commit = self::commit_transaction();
				return is_wp_error( $commit ) ? $commit : new WP_Error( 'mtal_otp_invalid_or_expired', 'کد معتبر نیست یا مهلت آن پایان یافته است.' );
			}
			$now_ts = time();
			$now = gmdate( 'Y-m-d H:i:s', $now_ts );
			if ( strtotime( $challenge->expires_at . ' UTC' ) <= $now_ts ) {
				$expired = MTAL_Account_OTP_Storage::update_challenge( $challenge_id, array( 'status' => 'expired', 'updated_at' => $now ) );
				$audit = $expired && MTAL_Account_OTP_Storage::record_audit( $challenge_id, 'otp_expired', 'expired', array( 'purpose' => $purpose ) );
				if ( ! $audit ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_audit_failed', 'ثبت رویداد امنیتی انجام نشد؛ عملیات متوقف شد.' );
				}
				$commit = self::commit_transaction();
				return is_wp_error( $commit ) ? $commit : new WP_Error( 'mtal_otp_invalid_or_expired', 'کد معتبر نیست یا مهلت آن پایان یافته است.' );
			}
			$expected = hash_hmac( 'sha256', $challenge_id . '|' . $purpose . '|' . $code, wp_salt( 'auth' ) );
			if ( ! hash_equals( (string) $challenge->code_hash, $expected ) ) {
				$attempts = absint( $challenge->attempts ) + 1;
				$status = $attempts >= min( self::MAX_ATTEMPTS, absint( $challenge->max_attempts ) ) ? 'locked' : 'active';
				$updated = MTAL_Account_OTP_Storage::update_challenge( $challenge_id, array( 'attempts' => $attempts, 'status' => $status, 'updated_at' => $now ) );
				$audit = $updated && MTAL_Account_OTP_Storage::record_audit( $challenge_id, 'otp_verification', 'rejected', array( 'purpose' => $purpose, 'attempts' => $attempts ) );
				if ( ! $audit ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_audit_failed', 'ثبت رویداد امنیتی انجام نشد؛ عملیات متوقف شد.' );
				}
				$commit = self::commit_transaction();
				return is_wp_error( $commit ) ? $commit : new WP_Error( 'mtal_otp_invalid_or_expired', 'کد معتبر نیست یا مهلت آن پایان یافته است.' );
			}

			$updated = MTAL_Account_OTP_Storage::update_challenge( $challenge_id, array( 'status' => 'consumed', 'consumed_at' => $now, 'updated_at' => $now ) );
			$flow_saved = MTAL_Account_OTP_Storage::save_flow_state( $flow_hash, 0, $now, null );
			$audit = $updated && $flow_saved && MTAL_Account_OTP_Storage::record_audit( $challenge_id, 'otp_verification', 'accepted', array( 'purpose' => $purpose ) );
			if ( ! $audit ) {
				self::rollback_transaction();
				return new WP_Error( 'mtal_otp_audit_failed', 'ثبت رویداد امنیتی انجام نشد؛ تأیید کد انجام نشد.' );
			}
			$commit = self::commit_transaction();
			return is_wp_error( $commit ) ? $commit : array( 'verified' => true, 'purpose' => $purpose, 'challenge_id' => (string) $challenge_id );
		} catch ( Throwable $exception ) {
			self::rollback_transaction();
			return new WP_Error( 'mtal_otp_internal_error', 'در بررسی کد خطای داخلی رخ داد؛ وضعیت عملیات باید بررسی شود.' );
		} finally {
			self::release_flow_lock( $lock );
		}
	}

	/**
	 * Revoke the current challenge for a flow when its destination or context changes.
	 */
	public static function revoke( $purpose, $subject, $reason = 'context_changed' ) {
		$purpose = sanitize_key( (string) $purpose );
		$subject = self::normalize_subject( $subject );
		if ( ! in_array( $purpose, self::PURPOSES, true ) || '' === $subject ) {
			return new WP_Error( 'mtal_otp_revoke_invalid', 'درخواست ابطال OTP معتبر نیست.' );
		}
		$flow_hash = self::flow_hash( $purpose, $subject );
		$lock = self::acquire_flow_lock( $flow_hash );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$started = self::begin_transaction();
			if ( is_wp_error( $started ) ) {
				return $started;
			}
			$latest = MTAL_Account_OTP_Storage::get_latest_for_flow( $flow_hash );
			if ( is_wp_error( $latest ) ) {
				self::rollback_transaction();
				return $latest;
			}
			if ( $latest && 'active' === $latest->status ) {
				if ( ! MTAL_Account_OTP_Storage::update_challenge( $latest->challenge_id, array( 'status' => 'revoked', 'updated_at' => current_time( 'mysql', true ) ) ) ) {
					self::rollback_transaction();
					return new WP_Error( 'mtal_otp_revoke_failed', 'ابطال درخواست OTP انجام نشد.' );
				}
			}
			$audit = MTAL_Account_OTP_Storage::record_audit( $latest ? $latest->challenge_id : wp_generate_uuid4(), 'otp_revoked', 'revoked', array( 'purpose' => $purpose, 'reason' => sanitize_key( $reason ) ) );
			if ( ! $audit ) {
				self::rollback_transaction();
				return new WP_Error( 'mtal_otp_audit_failed', 'ثبت رویداد ابطال انجام نشد؛ عملیات متوقف شد.' );
			}
			$commit = self::commit_transaction();
			return is_wp_error( $commit ) ? $commit : true;
		} catch ( Throwable $exception ) {
			self::rollback_transaction();
			return new WP_Error( 'mtal_otp_revoke_internal_error', 'در ابطال درخواست OTP خطای داخلی رخ داد؛ وضعیت عملیات باید بررسی شود.' );
		} finally {
			self::release_flow_lock( $lock );
		}
	}
}
