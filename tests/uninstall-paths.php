<?php
/**
 * The same-copy check of uninstall.php, for the Windows job (issue #463).
 *
 * PHP on Windows mixes back slashes and forward slashes in a path. This runs
 * uninstall.php with this copy loaded, and with another copy loaded. Only the
 * first one can remove the Worker and delete the data of the site (issue #485).
 * It needs PHP only.
 */

$recorded = new ReflectionFunction( require __DIR__ . '/uninstall-path-fixture.php' );
echo 'PHP ', PHP_VERSION, ' on ', PHP_OS_FAMILY, "\n";
echo 'joined:   ', __DIR__ . '/uninstall-path-fixture.php', "\n";
echo 'recorded: ', $recorded->getFileName(), "\n";

$failed = 0;
foreach (
	array(
		'loaded_self' => array( array( 'GET', 'DELETE' ), array() ),
		'loaded'      => array(
			array(),
			array(
				'skyphusion_ai_settings',
				'skyphusion_ai_worker',
				'skyphusion_ai_worker_deploy.lock',
				'skyphusion_ai_worker_pending',
				'skyphusion_ai_embed_removed_at',
				'skyphusion_ai_embed_site',
				'skyphusion_ai_embed_unremoved_5_abc',
				'skyphusion_ai_embed_confirmed_site',
				'skyphusion_ai_embed_moved_from',
				'skyphusion_ai_embed_copied_indexes',
				'connectors_ai_skyphusion_ai_api_key',
			),
		),
	) as $case => $expected
) {
	$lines = array();
	$code  = 1;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/worker-uninstall.php' ) . ' ' . $case . ' 2>&1', $lines, $code );
	$result = json_decode( (string) end( $lines ), true );
	if ( 0 !== $code || ! is_array( $result ) ) {
		echo implode( "\n", $lines ), "\n$case: the fixture did not run\n";
		exit( 2 );
	}
	$got = array( array_column( $result['calls'], 'method' ), $result['options'] );
	if ( $expected === $got ) {
		echo "ok   $case\n";
		continue;
	}
	++$failed;
	echo "FAIL $case: expected ", json_encode( $expected ), ', got ', json_encode( $got ), "\n";
}
exit( 0 === $failed ? 0 : 1 );
