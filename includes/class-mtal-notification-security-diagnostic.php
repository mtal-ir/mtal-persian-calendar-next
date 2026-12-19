<?php
/**
 * Read-only preflight report for notification encryption and migration readiness.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Notification_Security_Diagnostic {

	/**
	 * WP-CLI command: wp mtal notifications security-check
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public static function run( $args, $assoc_args ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		$report = self::build_report();
		WP_CLI::log( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( ! empty( $report['summary']['ready_for_migration_review'] ) ) {
			WP_CLI::success( 'Preflight checks passed. This is not authorization to migrate.' );
		} else {
			WP_CLI::warning( 'Preflight found blockers or incomplete checks. No migration was performed.' );
		}
	}

	/**
	 * Build a report without writing options, rows, logs, files, or secrets.
	 *
	 * @return array
	 */
	public static function build_report() {
		global $wpdb;

		$report = array(
			'mode' => 'read-only',
			'writes_performed' => false,
			'secrets_or_plaintext_exposed' => false,
			'database' => array(),
			'configuration' => array(),
			'counts' => array(),
			'unknown_key_ids' => array(),
			'issues' => array(),
			'summary' => array(),
		);

		$option_version = (string) get_option( MTAL_Notification_Storage::DB_VERSION_OPTION, '' );
		$report['database']['stored_version'] = '' === $option_version ? 'not-set' : $option_version;
		$report['database']['required_version'] = MTAL_Notification_Storage::DB_VERSION;
		$report['database']['version_matches'] = MTAL_Notification_Storage::DB_VERSION === $option_version;
		$report['database']['source_version_supported'] = in_array( $option_version, array( '', '4', MTAL_Notification_Storage::DB_VERSION ), true );

		$keyring_defined = defined( 'MTAL_NOTIFICATION_ENCRYPTION_KEYS' ) && is_array( MTAL_NOTIFICATION_ENCRYPTION_KEYS );
		$keyring = array();
		$invalid_key_count = 0;
		if ( $keyring_defined ) {
			foreach ( MTAL_NOTIFICATION_ENCRYPTION_KEYS as $key_id => $encoded_key ) {
				$normalized_id = is_string( $key_id ) ? sanitize_key( $key_id ) : '';
				if ( '' === $normalized_id || ! is_string( $encoded_key ) || ! preg_match( '/^[a-f0-9]{64}$/i', $encoded_key ) ) {
					++$invalid_key_count;
					continue;
				}
				$keyring[ $normalized_id ] = true;
			}
		}
		$active_key_id = defined( 'MTAL_NOTIFICATION_ACTIVE_KEY_ID' ) ? sanitize_key( MTAL_NOTIFICATION_ACTIVE_KEY_ID ) : '';
		$active_key_available = '' !== $active_key_id && isset( $keyring[ $active_key_id ] );
		$fingerprint_format_valid = defined( 'MTAL_SMS_FINGERPRINT_KEY' )
			&& is_string( MTAL_SMS_FINGERPRINT_KEY )
			&& (bool) preg_match( '/^[a-f0-9]{64}$/i', MTAL_SMS_FINGERPRINT_KEY );
		$fingerprint_matches_legacy = false;
		if ( $fingerprint_format_valid ) {
			$salt = wp_salt( 'auth' );
			if ( is_string( $salt ) && '' !== $salt ) {
				$legacy_fingerprint = hash_hmac( 'sha256', $salt, 'mtal-booking-sms-destination-fingerprint-key-v1', true );
				$fingerprint_matches_legacy = hash_equals( bin2hex( $legacy_fingerprint ), strtolower( MTAL_SMS_FINGERPRINT_KEY ) );
			}
		}
		$report['configuration'] = array(
			'encryption_keyring_defined' => $keyring_defined,
			'valid_encryption_key_count' => count( $keyring ),
			'invalid_encryption_key_entry_count' => $invalid_key_count,
			'active_key_id' => '' === $active_key_id ? 'not-set' : $active_key_id,
			'active_key_available' => $active_key_available,
			'fingerprint_key_format_valid' => $fingerprint_format_valid,
			'fingerprint_key_matches_legacy' => $fingerprint_matches_legacy,
			'openssl_available' => function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ),
		);

		$notifications_table = MTAL_Notification_Storage::table_name();
		$revocations_table = $wpdb->prefix . 'mtal_sms_destination_revocations';
		$report['database']['notifications_table_exists'] = self::table_exists( $notifications_table );
		$report['database']['revocations_table_exists'] = self::table_exists( $revocations_table );

		$unknown_key_ids = array();
		$database_checks_ok = true;
		if ( $report['database']['notifications_table_exists'] ) {
			$required_columns = array( 'payload', 'sms_destination_ciphertext', 'sms_destination_fingerprint', 'channel', 'status' );
			$missing_columns = array();
			foreach ( $required_columns as $column ) {
				if ( ! self::column_exists( $notifications_table, $column ) ) {
					$missing_columns[] = $column;
				}
			}
			$report['database']['missing_notification_columns'] = $missing_columns;
			if ( empty( $missing_columns ) ) {
				$queries = array(
					'total_notifications' => "SELECT COUNT(*) FROM {$notifications_table}",
					'legacy_payload_gcm' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm:%'",
					'malformed_legacy_payload_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm:%' AND (payload NOT REGEXP '^gcm:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING(payload, 5)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING(payload, 5))) < 29)",
					'versioned_payload_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm2:%'",
					'malformed_versioned_payload_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm2:%' AND (payload NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'malformed_legacy_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm1:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING(sms_destination_ciphertext, 6)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING(sms_destination_ciphertext, 6))) < 29)",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['source_version_supported']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'malformed_legacy_payload_envelopes',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'malformed_legacy_sms_destination_envelopes',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['source_version_supported'] ) {
			$report['issues'][] = 'notification_db_version_unrecognized';
		} elseif ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_migration_pending';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'malformed_legacy_payload_envelopes', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_legacy_sms_destination_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING(payload, 5)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING(payload, 5))) < 29)",
					'versioned_payload_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm2:%'",
					'malformed_versioned_payload_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm2:%' AND (payload NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING(sms_destination_ciphertext, 6)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING(sms_destination_ciphertext, 6))) < 29)",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING(payload, 5)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING(payload, 5))) < 29)",
					'versioned_payload_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm2:%'",
					'malformed_versioned_payload_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload LIKE 'gcm2:%' AND (payload NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}$' OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'malformed_versioned_sms_destination_envelopes' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%' AND (sms_destination_ciphertext NOT REGEXP '^gcm2:[a-z0-9_-]+:[A-Za-z0-9+/]+={0,2}
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'malformed_versioned_payload_envelopes',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_versioned_sms_destination_envelopes',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_versioned_payload_envelopes', 'malformed_or_unrecognized_sms_destinations', 'malformed_versioned_sms_destination_envelopes', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(sms_destination_ciphertext, ':', -1))) < 29)",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
 OR FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1)) IS NULL OR OCTET_LENGTH(FROM_BASE64(SUBSTRING_INDEX(payload, ':', -1))) < 29)",
					'malformed_or_unrecognized_payload' => "SELECT COUNT(*) FROM {$notifications_table} WHERE payload IS NULL OR payload = '' OR (payload NOT LIKE 'gcm:%' AND payload NOT LIKE 'gcm2:%')",
					'sms_notifications' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms'",
					'legacy_sms_destinations_gcm1' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm1:%'",
					'versioned_sms_destinations_gcm2' => "SELECT COUNT(*) FROM {$notifications_table} WHERE sms_destination_ciphertext LIKE 'gcm2:%'",
					'missing_active_sms_destination_snapshots' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND status IN ('queued','failed','processing') AND (sms_destination_ciphertext IS NULL OR sms_destination_ciphertext = '')",
					'malformed_or_unrecognized_sms_destinations' => "SELECT COUNT(*) FROM {$notifications_table} WHERE channel = 'sms' AND sms_destination_ciphertext IS NOT NULL AND sms_destination_ciphertext <> '' AND sms_destination_ciphertext NOT LIKE 'gcm1:%' AND sms_destination_ciphertext NOT LIKE 'gcm2:%'",
				);
				foreach ( $queries as $name => $sql ) {
					$value = self::count_query( $sql );
					$report['counts'][ $name ] = $value;
					if ( null === $value ) {
						$database_checks_ok = false;
					}
				}
				$unknown_key_ids['payload'] = self::find_unknown_key_ids( $notifications_table, 'payload', $keyring );
				$unknown_key_ids['sms_destination'] = self::find_unknown_key_ids( $notifications_table, 'sms_destination_ciphertext', $keyring );
			} else {
				$database_checks_ok = false;
			}
		} else {
			$database_checks_ok = false;
		}

		if ( $report['database']['revocations_table_exists'] ) {
			$report['counts']['revocation_records'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table}" );
			$report['counts']['malformed_revocation_fingerprints'] = self::count_query( "SELECT COUNT(*) FROM {$revocations_table} WHERE fingerprint NOT REGEXP '^[A-Fa-f0-9]{64}$'" );
		} else {
			$database_checks_ok = false;
		}
		$report['unknown_key_ids'] = $unknown_key_ids;

		$report['summary']['ready_for_migration_review'] =
			$report['database']['version_matches']
			&& $report['database']['notifications_table_exists']
			&& $report['database']['revocations_table_exists']
			&& $database_checks_ok
			&& $active_key_available
			&& 0 === $invalid_key_count
			&& $fingerprint_format_valid
			&& $fingerprint_matches_legacy
			&& $report['configuration']['openssl_available']
			&& self::all_zero( $report['counts'], array(
				'legacy_payload_gcm',
				'malformed_or_unrecognized_payload',
				'legacy_sms_destinations_gcm1',
				'missing_active_sms_destination_snapshots',
				'malformed_or_unrecognized_sms_destinations',
				'malformed_revocation_fingerprints',
			) )
			&& self::no_unknown_keys( $unknown_key_ids );

		if ( ! $report['database']['version_matches'] ) {
			$report['issues'][] = 'notification_db_version_not_current';
		}
		if ( ! $report['database']['notifications_table_exists'] ) {
			$report['issues'][] = 'notifications_table_missing';
		}
		if ( ! $report['database']['revocations_table_exists'] ) {
			$report['issues'][] = 'revocations_table_missing';
		}
		if ( ! $active_key_available || 0 !== $invalid_key_count ) {
			$report['issues'][] = 'encryption_key_configuration_invalid';
		}
		if ( ! $fingerprint_format_valid || ! $fingerprint_matches_legacy ) {
			$report['issues'][] = 'fingerprint_key_not_preserved';
		}
		if ( ! $report['configuration']['openssl_available'] ) {
			$report['issues'][] = 'openssl_unavailable';
		}
		if ( ! $database_checks_ok ) {
			$report['issues'][] = 'database_checks_incomplete';
		}
		if ( ! self::no_unknown_keys( $unknown_key_ids ) ) {
			$report['issues'][] = 'ciphertext_references_unknown_key_ids';
		}
		if ( ! self::all_zero( $report['counts'], array( 'legacy_payload_gcm', 'legacy_sms_destinations_gcm1', 'malformed_or_unrecognized_payload', 'malformed_or_unrecognized_sms_destinations', 'missing_active_sms_destination_snapshots', 'malformed_revocation_fingerprints' ) ) ) {
			$report['issues'][] = 'legacy_or_malformed_records_need_review';
		}

		return $report;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return empty( $wpdb->last_error ) && $found === $table;
	}

	private static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		return empty( $wpdb->last_error ) && ! empty( $found );
	}

	private static function count_query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$value = $wpdb->get_var( $sql );
		return empty( $wpdb->last_error ) && null !== $value ? (int) $value : null;
	}

	private static function find_unknown_key_ids( $table, $column, $keyring ) {
		global $wpdb;
		$allowed_columns = array( 'payload', 'sms_destination_ciphertext' );
		if ( ! in_array( $column, $allowed_columns, true ) ) {
			return array();
		}
		$wpdb->last_error = '';
		$sql = "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX({$column}, ':', 2), ':', -1) AS key_id, COUNT(*) AS row_count
			FROM {$table} WHERE {$column} LIKE 'gcm2:%' GROUP BY key_id";
		$rows = $wpdb->get_results( $sql );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( array( 'check_error' => true ) );
		}
		$unknown = array();
		foreach ( $rows as $row ) {
			$key_id = (string) $row->key_id;
			if ( ! isset( $keyring[ $key_id ] ) ) {
				$unknown[] = array( 'key_id' => sanitize_key( $key_id ), 'records' => (int) $row->row_count );
			}
		}
		return $unknown;
	}

	private static function all_zero( $counts, $keys ) {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $counts ) || null === $counts[ $key ] || 0 !== (int) $counts[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private static function no_unknown_keys( $unknown ) {
		foreach ( $unknown as $items ) {
			if ( ! is_array( $items ) || ! empty( $items ) ) {
				return false;
			}
		}
		return true;
	}
}
