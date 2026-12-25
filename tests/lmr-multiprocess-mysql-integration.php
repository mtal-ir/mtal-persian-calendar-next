<?php
/**
 * Multi-process MySQL integration test for the production LMR and link_account
 * lock gates. Runs only in an ephemeral WordPress/MySQL database in CI.
 *
 * The parent process holds the production customer/user locks. Independent PHP
 * child processes invoke the real public methods and must be rejected before
 * any Mapping, Audit or Journal write. No staging site or live customer data is
 * used by this test.
 */

if ( ! defined( 'ABSPATH' ) || ! function_exists( 'wp_get_environment_type' )\n\t|| 'true' !== getenv( 'GITHUB_ACTIONS' ) || 'local' !== wp_get_environment_type()\n\t|| ! defined( 'DB_NAME' ) || 'mtal_ci' !== DB_NAME ) {
	fwrite( STDERR, "FAIL: this test must run inside a bootstrapped WordPress environment.\n" );
	exit( 1 );
}

require_once dirname( __DIR__ ) . '/includes/class-mtal-customer-identity-operations.php';
require_once dirname( __DIR__ ) . '/includes/class-mtal-customer-account-mapping-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-mtal-customer-registry.php';
require_once dirname( __DIR__ ) . '/includes/class-mtal-legacy-mapping-reconciliation.php';

$checks = 0;
$assert = static function ( $condition, $label ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( 'Assertion failed: ' . $label );
	}
	++$checks;
	echo "PASS: {$label}\n";
};

global $wpdb;
$actor_id = get_current_user_id();
$customer_user_id = 0;
$customer_id = 0;
$customer_phone = '';
$worker_file = '';
$held_locks = array();
$customer_role_created = false;
$cleanup_errors = array();

try {
	$assert( $actor_id > 0 && current_user_can( 'manage_options' ), 'CI runner is authenticated as a site administrator' );

	if ( ! get_role( 'customer' ) ) {
		add_role( 'customer', 'Customer', array( 'read' => true ) );
		$customer_role_created = true;
	}
	$assert( (bool) get_role( 'customer' ), 'isolated customer role is available' );

	MTAL_Customer_Registry::create_table();
	$required_tables = array(
		MTAL_Customer_Registry::table_name(),
		MTAL_Customer_Registry::accounts_table_name(),
		MTAL_Customer_Registry::audit_table_name(),
		MTAL_Customer_Identity_Operations::table_name(),
	);
	foreach ( $required_tables as $table_name ) {
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) );
		$assert( $table_name === $found, 'required isolated table exists: ' . $table_name );
	}

	$user_token = strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
	$user_result = wp_insert_user(
		array(
			'user_login' => 'mtal-ci-customer-' . substr( $user_token, 0, 16 ),
			'user_pass' => wp_generate_password( 32, true, true ),
			'user_email' => 'mtal-ci-' . substr( $user_token, 0, 16 ) . '@example.invalid',
			'display_name' => 'MTAL CI Customer',
			'role' => 'customer',
		)
	);
	if ( is_wp_error( $user_result ) || ! $user_result ) {
		throw new RuntimeException( 'Could not create isolated CI customer user.' );
	}
	$customer_user_id = absint( $user_result );
	$customer_user = get_userdata( $customer_user_id );
	$assert( $customer_user && in_array( 'customer', (array) $customer_user->roles, true ), 'isolated WordPress customer fixture has the customer role' );

	$customer_phone = '0912' . (string) wp_rand( 1000000, 9999999 );
	$now = current_time( 'mysql', true );
	$inserted = $wpdb->insert(
		MTAL_Customer_Registry::table_name(),
		array(
			'phone' => $customer_phone,
			'wp_user_id' => null,
			'created_operation_id' => null,
			'first_name' => 'MTAL',
			'last_name' => 'CI Fixture',
			'email' => '',
			'phone_verified_at' => null,
			'created_via' => 'ci_lock_test',
			'created_by' => $actor_id,
			'created_at' => $now,
			'updated_at' => $now,
		)
	);
	if ( false === $inserted || ! $wpdb->insert_id ) {
		throw new RuntimeException( 'Could not create isolated CI customer registry fixture: ' . $wpdb->last_error );
	}
	$customer_id = absint( $wpdb->insert_id );
	$customer = MTAL_Customer_Registry::get_customer( $customer_id );
	$assert( $customer && $customer_phone === $customer->phone && empty( $customer->wp_user_id ), 'isolated registry fixture is readable and initially unmapped' );

	$counts_before = array(
		'mapping' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . MTAL_Customer_Registry::accounts_table_name() ),
		'audit' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . MTAL_Customer_Registry::audit_table_name() ),
		'journal' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . MTAL_Customer_Identity_Operations::table_name() ),
	);
	$parent_connection_id = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	$assert( '' !== $parent_connection_id, 'parent MySQL connection id is available' );

	$plugin_root = dirname( __DIR__ );
	$wp_load_path = ABSPATH . 'wp-load.php';
	$worker_source = "<?php\n"
		. "require_once " . var_export( $wp_load_path, true ) . ";\n"
		. "require_once " . var_export( $plugin_root . '/includes/class-mtal-customer-identity-operations.php', true ) . ";\n"
		. "require_once " . var_export( $plugin_root . '/includes/class-mtal-customer-account-mapping-policy.php', true ) . ";\n"
		. "require_once " . var_export( $plugin_root . '/includes/class-mtal-customer-registry.php', true ) . ";\n"
		. "require_once " . var_export( $plugin_root . '/includes/class-mtal-legacy-mapping-reconciliation.php', true ) . ";\n"
		. "wp_set_current_user( absint( \$argv[3] ) );\n"
		. "\$connection_id = (string) \$GLOBALS['wpdb']->get_var( 'SELECT CONNECTION_ID()' );\n"
		. "\$customer_id = absint( \$argv[1] );\n"
		. "\$wp_user_id = absint( \$argv[2] );\n"
		. "\$method = (string) \$argv[4];\n"
		. "if ( 'reconcile' === \$method ) {\n"
		. "  \$result = MTAL_Legacy_Mapping_Reconciliation::reconcile( \$customer_id, \$wp_user_id, str_repeat( 'a', 64 ), 'CI multi-process lock contention', wp_generate_uuid4(), get_current_user_id() );\n"
		. "} elseif ( 'link_account' === \$method ) {\n"
		. "  \$result = MTAL_Customer_Registry::link_account( \$customer_id, \$wp_user_id, get_current_user_id(), 'CI multi-process lock contention' );\n"
		. "} else {\n"
		. "  fwrite( STDERR, 'Unknown integration method.' ); exit( 2 );\n"
		. "}\n"
		. "if ( ! is_wp_error( \$result ) ) { echo wp_json_encode( array( 'connection_id' => \$connection_id, 'result' => 'unexpected_success' ) ); exit( 3 ); }\n"
		. "echo wp_json_encode( array( 'connection_id' => \$connection_id, 'error_code' => \$result->get_error_code() ) );\n";
	$worker_file = tempnam( sys_get_temp_dir(), 'mtal-lmr-worker-' );
	if ( ! $worker_file || false === file_put_contents( $worker_file, $worker_source ) ) {
		throw new RuntimeException( 'Could not create the temporary isolated worker script.' );
	}

	$held_locks = MTAL_Customer_Identity_Operations::acquire_locks(
		array(
			'customer_id' => $customer_id,
			'wp_user_id' => $customer_user_id,
		),
		0
	);
	if ( is_wp_error( $held_locks ) || 2 !== count( $held_locks ) ) {
		$held_locks = array();
		throw new RuntimeException( 'Parent process could not acquire both production identity locks.' );
	}
	$assert( 2 === count( $held_locks ), 'parent process holds the production customer and WP-user locks' );

	$run_child = static function ( $method ) use ( $worker_file, $customer_id, $customer_user_id, $actor_id, $parent_connection_id, $assert ) {
		$command = array(
			PHP_BINARY,
			$worker_file,
			(string) $customer_id,
			(string) $customer_user_id,
			(string) $actor_id,
			(string) $method,
		);
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$pipes = array();
		$process = proc_open( $command, $descriptors, $pipes, null, null, array( 'bypass_shell' => true ) );
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Could not start independent PHP worker for ' . $method . '.' );
		}
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );
		if ( 0 !== $exit_code ) {
			throw new RuntimeException( 'Independent worker failed for ' . $method . ' (exit ' . $exit_code . '): ' . trim( (string) $stderr . ' ' . (string) $stdout ) );
		}
		$result = json_decode( trim( (string) $stdout ), true );
		if ( ! is_array( $result ) ) {
			throw new RuntimeException( 'Independent worker returned invalid JSON for ' . $method . ': ' . trim( (string) $stdout . ' ' . (string) $stderr ) );
		}
		$assert( isset( $result['connection_id'] ) && $parent_connection_id !== (string) $result['connection_id'], $method . ' executes in a separate PHP process and MySQL session' );
		$assert( isset( $result['error_code'] ) && 'mtal_identity_lock_unavailable' === $result['error_code'], $method . ' is rejected by the real production lock before any write' );
	};

	$run_child( 'reconcile' );
	$run_child( 'link_account' );

	$counts_after = array(
		'mapping' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . MTAL_Customer_Registry::accounts_table_name() ),
		'audit' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . MTAL_Customer_Registry::audit_table_name() ),
		'journal' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . MTAL_Customer_Identity_Operations::table_name() ),
	);
	$assert( $counts_before === $counts_after, 'both real methods leave Mapping, Audit and Journal row counts unchanged on lock contention' );
	$customer_after = MTAL_Customer_Registry::get_customer( $customer_id );
	$assert( $customer_after && empty( $customer_after->wp_user_id ), 'legacy Registry account pointer remains unchanged' );
	$assert( get_userdata( $customer_user_id ), 'isolated customer account remains intact after both rejected attempts' );

	MTAL_Customer_Identity_Operations::release_locks( $held_locks );
	$held_locks = array();
	$released_locks = MTAL_Customer_Identity_Operations::acquire_locks(
		array(
			'customer_id' => $customer_id,
			'wp_user_id' => $customer_user_id,
		),
		0
	);
	if ( is_wp_error( $released_locks ) || 2 !== count( $released_locks ) ) {
		throw new RuntimeException( 'Production locks could not be reacquired after the parent released them.' );
	}
	MTAL_Customer_Identity_Operations::release_locks( $released_locks );
	$assert( true, 'both production locks are released and can be reacquired after contention tests' );

} catch ( Throwable $exception ) {
	fwrite( STDERR, 'FAIL: ' . $exception->getMessage() . "\n" );
	$test_failed = true;
} finally {
	if ( ! empty( $held_locks ) ) {
		MTAL_Customer_Identity_Operations::release_locks( $held_locks );
	}
	if ( $customer_id && $customer_phone ) {
		$deleted = $wpdb->delete(
			MTAL_Customer_Registry::table_name(),
			array( 'id' => $customer_id, 'phone' => $customer_phone ),
			array( '%d', '%s' )
		);
		if ( false === $deleted || 1 !== (int) $deleted ) {
			$cleanup_errors[] = 'isolated Registry fixture could not be deleted and verified';
		} elseif ( MTAL_Customer_Registry::get_customer( $customer_id ) ) {
			$cleanup_errors[] = 'isolated Registry fixture remains after cleanup';
		}
	}
	if ( $customer_user_id ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $customer_user_id );
		if ( get_userdata( $customer_user_id ) ) {
			$cleanup_errors[] = 'isolated WordPress customer fixture remains after cleanup';
		}
	}
	if ( $customer_role_created ) {
		remove_role( 'customer' );
		if ( get_role( 'customer' ) ) {
			$cleanup_errors[] = 'temporary customer role remains after cleanup';
		}
	}
	if ( $worker_file && file_exists( $worker_file ) && ! unlink( $worker_file ) ) {
		$cleanup_errors[] = 'temporary worker script could not be removed';
	}
}

if ( ! empty( $cleanup_errors ) ) {
	fwrite( STDERR, 'FAIL: cleanup: ' . implode( '; ', $cleanup_errors ) . "\n" );
	exit( 1 );
}
if ( ! empty( $test_failed ) ) {
	exit( 1 );
}

echo "RESULT: {$checks}/{$checks} multi-process MySQL LMR/link_account assertions passed.\n";
