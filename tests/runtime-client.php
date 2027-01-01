<?php
/**
 * One text call through the WordPress AI Client, in a real WordPress. Run by
 * tests/wp-runtime-smoke.sh while the stand-in for Cloudflare is active.
 *
 * The stand-in records a request that can follow a redirect. This case makes
 * sure that the request of the AI Client transporter is one that it saw.
 */

delete_option( 'smoke_chat' );
update_option( 'skyphusion_ai_settings', array( 'account_id' => str_repeat( 'a', 32 ) ) );
$smoke_text = wp_ai_client_prompt( 'Say one word.' )->using_provider( 'skyphusion-ai' )->generate_text();
$smoke_chat = (int) get_option( 'smoke_chat', 0 );
delete_option( 'smoke_chat' );
delete_option( 'skyphusion_ai_settings' );
if ( is_wp_error( $smoke_text ) ) {
	WP_CLI::error( 'The AI Client call failed: ' . $smoke_text->get_error_message() );
}
if ( 'Fixture answer.' !== $smoke_text || 1 > $smoke_chat ) {
	WP_CLI::error( 'The AI Client call did not reach the stand-in. Chat requests: ' . $smoke_chat );
}
WP_CLI::log( 'client case done' );
