<?php
/**
 * Every command of the plugin has a synopsis that WP-CLI can read (issue #340).
 *
 * Run with wp eval-file. WP-CLI prints "invalid synopsis part" only when the
 * command with the bad part runs, so this reads the synopsis of each command
 * and runs none of them. A line of a docblock that is followed by a line that
 * starts with a colon is read as synopsis, so a description has one colon line.
 */

$found = WP_CLI::get_root_command()->get_subcommands();
if ( ! isset( $found['skyphusion-ai'] ) ) {
	WP_CLI::error( 'The skyphusion-ai command is not registered.' );
}

$queue = array( 'skyphusion-ai' => $found['skyphusion-ai'] );
// WP-CLI holds a command with no registered parent, such as each worker command,
// until the end of its load. It is not in the tree yet.
foreach ( WP_CLI::get_deferred_additions() as $later => $addition ) {
	if ( 0 === strpos( $later, 'skyphusion-ai ' ) ) {
		$words           = explode( ' ', $later );
		$queue[ $later ] = WP_CLI\Dispatcher\CommandFactory::create( end( $words ), $addition['callable'], $found['skyphusion-ai'] );
	}
}
$count = 0;
$bad   = array();
while ( array() !== $queue ) {
	$name    = array_key_first( $queue );
	$command = $queue[ $name ];
	unset( $queue[ $name ] );
	$children = $command->get_subcommands();
	foreach ( $children as $child => $sub ) {
		$queue[ $name . ' ' . $child ] = $sub;
	}
	if ( array() !== $children ) {
		continue;
	}
	++$count;
	foreach ( WP_CLI\SynopsisParser::parse( $command->get_synopsis() ) as $part ) {
		if ( 'unknown' === $part['type'] ) {
			$bad[] = 'wp ' . $name . ': invalid synopsis part: ' . $part['token'];
		}
	}
}

foreach ( $bad as $line ) {
	WP_CLI::log( $line );
}
if ( array() !== $bad ) {
	WP_CLI::error( 'A command has a synopsis that WP-CLI cannot read.' );
}
// Three worker commands, related, and six methods of the main class.
if ( $count < 10 ) {
	WP_CLI::error( 'Only ' . $count . ' commands were found, so this check did not see all of them.' );
}
WP_CLI::log( 'commands checked: ' . $count );
WP_CLI::log( 'synopsis cases done' );
