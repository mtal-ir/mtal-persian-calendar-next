<?php
/**
 * Static safety policy for the staging-only primitive harness and CI-only
 * multi-process production-method integration test.
 */
$source = file_get_contents( dirname( __DIR__ ) . '/includes/class-mtal-lmr-database-integration-harness.php' );
$integration_source = file_get_contents( __DIR__ . '/lmr-multiprocess-mysql-integration.php' );
if ( ! is_string( $source ) || '' === $source || ! is_string( $integration_source ) || '' === $integration_source ) {
	fwrite( STDERR, "FAIL: an LMR database integration test source is unavailable.\n" );
	exit( 1 );
}
$checks = array(
	'WP-CLI only staging primitive harness' => "defined( 'WP_CLI' ) || ! WP_CLI",
	'exact staging hostname' => '\'f.alachiqh.ir\' !== $host',
	'explicit staging confirmation' => '\'f.alachiqh.ir\' !== $confirmation',
	'explicit administrator identity' => 'user_can( $actor_id, \'manage_options\' )',
	'independent wpdb connection' => 'new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST )',
	'distinct MySQL sessions' => 'SELECT CONNECTION_ID()',
	'production lock helper' => 'MTAL_Customer_Identity_Operations::acquire_locks',
	'production transaction helper' => 'MTAL_Customer_Identity_Operations::begin_transaction',
	'production rollback helper' => 'MTAL_Customer_Identity_Operations::rollback_transaction',
	'unique isolated scratch table' => 'mtal_lmr_dbtest_',
	'InnoDB-only scratch table' => 'ENGINE=InnoDB',
	'cleanup drops scratch table' => 'DROP TABLE IF EXISTS',
);
$passed = 0;
foreach ( $checks as $label => $needle ) {
	if ( false === strpos( $source, $needle ) ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		exit( 1 );
	}
	++$passed;
	echo "PASS: {$label}\n";
}
if ( false !== strpos( $source, 'MTAL_Legacy_Mapping_Reconciliation::reconcile(' ) ) {
	fwrite( STDERR, "FAIL: staging primitive harness must not execute a real LMR reconciliation.\n" );
	exit( 1 );
}
++$passed;
echo "PASS: staging primitive harness never invokes real reconciliation\n";

$integration_checks = array(
	'GitHub Actions-only execution gate' => "'true' !== getenv( 'GITHUB_ACTIONS' )",
	'local WordPress environment gate' => "'local' !== wp_get_environment_type()",
	'isolated database name gate' => "'mtal_ci' !== DB_NAME",
	'independent PHP worker process' => 'proc_open(',
	'real reconciliation method invocation' => 'MTAL_Legacy_Mapping_Reconciliation::reconcile(',
	'real account-link method invocation' => 'MTAL_Customer_Registry::link_account(',
	'no Mapping/Audit/Journal writes on contention' => '$counts_before === $counts_after',
	'temporary Registry fixture cleanup' => "'phone' => \$customer_phone",
	'temporary WordPress user cleanup' => 'wp_delete_user( $customer_user_id )',
	'temporary worker script cleanup' => 'unlink( $worker_file )',
);
foreach ( $integration_checks as $label => $needle ) {
	if ( false === strpos( $integration_source, $needle ) ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		exit( 1 );
	}
	++$passed;
	echo "PASS: {$label}\n";
}
$total = count( $checks ) + 1 + count( $integration_checks );
echo "RESULT: {$passed}/{$total} LMR database harness safety checks passed.\n";
