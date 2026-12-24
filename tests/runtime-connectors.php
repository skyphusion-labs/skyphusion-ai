<?php
/**
 * The account noted after an update, with a saved Connectors key, in a real
 * WordPress. Run by tests/wp-runtime-smoke.sh.
 *
 * "set" saves a 0.9.1 install whose account setting differs from the account of
 * the Connectors key. "check" runs in the next request, which is the update.
 */

if ( 'set' === $args[0] ) {
	update_option( 'smoke_connectors', 1 );
	update_option( 'connectors_ai_skyphusion_ai_api_key', str_repeat( 'b', 32 ) . ':fixture-connectors-token' );
	update_option( 'skyphusion_ai_settings', array( 'account_id' => str_repeat( 'a', 32 ) ) );
	update_option( 'skyphusion_ai_vectorize', array( 'created' => 1 ) );
	delete_option( 'skyphusion_ai_db_version' );
	return;
}

$smoke_config = (array) get_option( 'skyphusion_ai_vectorize', array() );
$smoke_seen   = isset( $smoke_config['account_seen'] ) ? $smoke_config['account_seen'] : '';
$smoke_due    = get_option( 'skyphusion_ai_embed_note_due' );
delete_option( 'smoke_connectors' );
delete_option( 'connectors_ai_skyphusion_ai_api_key' );
delete_option( 'skyphusion_ai_settings' );
delete_option( 'skyphusion_ai_vectorize' );
delete_option( 'smoke_vectors' );
delete_option( 'smoke_sent' );
if ( str_repeat( 'b', 32 ) !== $smoke_seen || '0' !== $smoke_due ) {
	WP_CLI::error( 'The account of the Connectors key was not noted. Noted: ' . substr( $smoke_seen, 0, 1 ) . ', due: ' . $smoke_due );
}
WP_CLI::log( 'connectors case done' );
