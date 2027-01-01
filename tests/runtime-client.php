<?php
/**
 * One text call through the WordPress AI Client, in a real WordPress. Run by
 * tests/wp-runtime-smoke.sh while the stand-in for Cloudflare is active.
 *
 * Issue #494. The stand-in defines CLOUDFLARE_API_KEY. The first run has no
 * other token. The second has a different SKYPHUSION_AI_API_KEY. In both, the
 * request must carry CLOUDFLARE_API_KEY. The last part runs the check that
 * WordPress makes for a token typed on Connectors. All values are dummies.
 *
 * The stand-in records a request that can follow a redirect. This case makes
 * sure that the request of the AI Client transporter is one that it saw.
 */

delete_option( 'smoke_chat' );
update_option( 'skyphusion_ai_settings', array( 'account_id' => str_repeat( 'a', 32 ) ) );
$smoke_text = wp_ai_client_prompt( 'Say one word.' )->using_provider( 'skyphusion-ai' )->generate_text();
$smoke_chat   = (int) get_option( 'smoke_chat', 0 );
$smoke_bearer = (string) get_option( 'smoke_bearer', '' );
delete_option( 'smoke_chat' );
delete_option( 'smoke_bearer' );

// The same two steps that a POST from the Connectors screen goes through.
$smoke_typed = static function ( $token ) {
	$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
	$request->set_param( 'connectors_ai_skyphusion_ai_api_key', $token );
	$response = apply_filters( 'rest_post_dispatch', rest_do_request( $request ), rest_get_server(), $request );
	return (string) $response->get_data()['connectors_ai_skyphusion_ai_api_key'];
};
$smoke_bad   = $smoke_typed( 'fixture typed token with spaces' );
$smoke_good  = $smoke_typed( 'fixture-typed-token' );
delete_option( 'connectors_ai_skyphusion_ai_api_key' );
delete_option( 'skyphusion_ai_settings' );
if ( is_wp_error( $smoke_text ) ) {
	WP_CLI::error( 'The AI Client call failed: ' . $smoke_text->get_error_message() );
}
if ( 'Fixture answer.' !== $smoke_text || 1 > $smoke_chat ) {
	WP_CLI::error( 'The AI Client call did not reach the stand-in. Chat requests: ' . $smoke_chat );
}
if ( 'Bearer fixture-token-local-only' !== $smoke_bearer ) {
	WP_CLI::error( 'The AI Client call did not use CLOUDFLARE_API_KEY.' );
}
if ( '' !== $smoke_bad || '' === $smoke_good ) {
	WP_CLI::error( 'Connectors did not test the typed token. Bad kept: ' . ( '' === $smoke_bad ? 'no' : 'yes' ) . ', good kept: ' . ( '' === $smoke_good ? 'no' : 'yes' ) );
}
WP_CLI::log( 'client case done' );
