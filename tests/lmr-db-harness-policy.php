<?php
/**
 * Static safety policy for the staging-only LMR database integration harness.
 */
$source = file_get_contents( dirname( __DIR__ ) . '/includes/class-mtal-lmr-database-integration-harness.php' );
if ( ! is_string( $source ) || '' === $source ) {
	fwrite( STDERR, "FAIL: LMR database harness source is unavailable.\n" );
	exit( 1 );
}
$checks = array(
	'WP-CLI only' => "defined( 'WP_CLI' ) || ! WP_CLI",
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
	fwrite( STDERR, "FAIL: harness must never execute a real LMR reconciliation.\n" );
	exit( 1 );
}
++$passed;
echo "PASS: no real LMR reconciliation call\n";
echo "RESULT: " . $passed . "/" . ( count( $checks ) + 1 ) . " LMR database harness safety checks passed.\n";
