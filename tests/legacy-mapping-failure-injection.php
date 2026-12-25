<?php
/**
 * Deterministic failure-injection tests for the production LMR transaction coordinator.
 * These tests exercise the same phase coordinator used by reconcile(); database
 * locking and real MySQL rollback remain separate staging/integration checks.
 */
define( 'ABSPATH', __DIR__ . '/' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		public function __construct( $code, $message = '' ) {
			$this->code = (string) $code;
			$this->message = (string) $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}

require_once dirname( __DIR__ ) . '/includes/class-mtal-legacy-mapping-reconciliation.php';

$checks = 0;
$assert = static function ( $condition, $label ) use ( &$checks ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		exit( 1 );
	}
	++$checks;
	echo "PASS: {$label}\n";
};

$scenario = static function ( $fault = '', $rollback_failure = false ) {
	$state = array(
		'calls' => array(),
		'mapping_id' => 0,
		'audit' => false,
		'journal' => false,
		'committed' => false,
		'rolled_back' => false,
		'failed' => '',
		'recovery' => '',
	);
	$call = static function ( $name ) use ( &$state ) {
		$state['calls'][] = $name;
	};
	$error = static function ( $code ) {
		return new WP_Error( $code, $code );
	};

	$callbacks = array(
		'begin' => static function () use ( $call, $error, $fault ) {
			$call( 'begin' );
			return 'begin' === $fault ? $error( 'injected_begin_failure' ) : true;
		},
		'validate' => static function () use ( $call, $error, $fault ) {
			$call( 'validate' );
			return in_array( $fault, array( 'snapshot_changed', 'duplicate_mapping', 'role_changed', 'otp_changed', 'pointer_changed' ), true )
				? $error( 'injected_' . $fault )
				: true;
		},
		'insert_mapping' => static function () use ( &$state, $call, $error, $fault ) {
			$call( 'insert_mapping' );
			if ( 'mapping_insert' === $fault ) {
				return $error( 'injected_mapping_insert_failure' );
			}
			$state['mapping_id'] = 731;
			return array( 'mapping_id' => 731 );
		},
		'verify_mapping' => static function ( $mapping_id ) use ( &$state, $call, $error, $fault ) {
			$call( 'verify_mapping' );
			return 731 === $mapping_id && 'mapping_readback' !== $fault
				? true
				: $error( 'injected_mapping_readback_failure' );
		},
		'record_audit' => static function () use ( &$state, $call, $error, $fault ) {
			$call( 'record_audit' );
			if ( 'audit_insert' === $fault ) {
				return $error( 'injected_audit_insert_failure' );
			}
			$state['audit'] = true;
			return true;
		},
		'update_journal' => static function () use ( &$state, $call, $error, $fault ) {
			$call( 'update_journal' );
			if ( 'journal_update' === $fault ) {
				return $error( 'injected_journal_update_failure' );
			}
			$state['journal'] = true;
			return true;
		},
		'commit' => static function () use ( &$state, $call, $error, $fault ) {
			$call( 'commit' );
			if ( 'commit_uncertain' === $fault ) {
				return $error( 'injected_commit_uncertain' );
			}
			$state['committed'] = true;
			return true;
		},
		'verify_commit' => static function ( $mapping_id ) use ( &$state, $call, $error, $fault ) {
			$call( 'verify_commit' );
			return 731 === $mapping_id && ! $fault
				? true
				: ( 'post_commit_verify' === $fault ? $error( 'injected_post_commit_failure' ) : true );
		},
		'rollback' => static function () use ( &$state, $call, $rollback_failure ) {
			$call( 'rollback' );
			if ( $rollback_failure ) {
				return false;
			}
			$state['rolled_back'] = true;
			$state['mapping_id'] = 0;
			$state['audit'] = false;
			$state['journal'] = false;
			return true;
		},
		'mark_failed' => static function ( $phase, $failure ) use ( &$state, $call ) {
			$call( 'mark_failed' );
			$state['failed'] = $phase . ':' . $failure->get_error_code();
		},
		'mark_recovery' => static function ( $phase, $failure ) use ( &$state, $call ) {
			$call( 'mark_recovery' );
			$state['recovery'] = $phase . ':' . $failure->get_error_code();
		},
	);

	$result = MTAL_LMR_Atomic_Transaction::execute( $callbacks );
	return array( $result, $state );
};

list( $result, $state ) = $scenario();
$assert( ! is_wp_error( $result ) && 'COMMITTED' === $result['status'] && 731 === $result['mapping_id'], 'happy path commits one verified mapping' );
$assert( $state['committed'] && $state['audit'] && $state['journal'] && ! $state['rolled_back'], 'happy path includes mapping, audit, journal and commit' );
$assert( array_search( 'update_journal', $state['calls'], true ) < array_search( 'commit', $state['calls'], true ), 'journal success is written before commit' );

list( $result, $state ) = $scenario( 'mapping_insert' );
$assert( is_wp_error( $result ) && $state['rolled_back'] && ! $state['audit'] && ! $state['committed'], 'mapping insert failure rolls back before audit and commit' );
$assert( '' !== $state['failed'] && '' === $state['recovery'], 'mapping insert failure is marked failed after rollback' );

list( $result, $state ) = $scenario( 'mapping_readback' );
$assert( is_wp_error( $result ) && $state['rolled_back'] && ! $state['committed'], 'mapping readback mismatch rolls back the insert' );

list( $result, $state ) = $scenario( 'audit_insert' );
$assert( is_wp_error( $result ) && $state['rolled_back'] && ! $state['committed'], 'audit failure rolls back the mapping' );
$assert( false === array_search( 'update_journal', $state['calls'], true ), 'audit failure never marks journal success' );

list( $result, $state ) = $scenario( 'journal_update' );
$assert( is_wp_error( $result ) && $state['rolled_back'] && ! $state['committed'], 'journal failure rolls back all domain writes' );
$assert( '' !== $state['recovery'] && '' === $state['failed'], 'journal failure is escalated to recovery review' );

list( $result, $state ) = $scenario( 'commit_uncertain' );
$assert( is_wp_error( $result ) && ! $state['rolled_back'] && ! $state['committed'], 'uncertain commit is never blindly rolled back or retried' );
$assert( '' !== $state['recovery'], 'uncertain commit is marked recovery-required' );

list( $result, $state ) = $scenario( 'post_commit_verify' );
$assert( is_wp_error( $result ) && $state['committed'] && ! $state['rolled_back'], 'post-commit verification failure does not retry or rollback committed work' );
$assert( '' !== $state['recovery'], 'post-commit mismatch is sent to recovery' );

list( $result, $state ) = $scenario( 'audit_insert', true );
$assert( is_wp_error( $result ) && ! $state['rolled_back'] && '' !== $state['recovery'], 'rollback failure escalates to recovery review' );

foreach ( array( 'snapshot_changed', 'duplicate_mapping', 'role_changed', 'otp_changed', 'pointer_changed' ) as $fault ) {
	list( $result, $state ) = $scenario( $fault );
	$assert( is_wp_error( $result ) && false === array_search( 'insert_mapping', $state['calls'], true ), $fault . ' is rejected before any mapping write' );
}

echo "RESULT: {$checks}/{$checks} legacy mapping failure-injection checks passed.\n";
