<?php
/**
 * A stand-in for the Cloudflare Worker API, for tests/wp-runtime-smoke.sh only.
 *
 * The smoke test copies this file into mu-plugins before it deletes the plugin.
 * It writes one line for each request and no request leaves the machine. The
 * line names the fixture token that the request had. It does not hold the token.
 * It also names the redirect limit of the request (issue 451).
 */

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( false === strpos( $url, 'api.cloudflare.com/' ) ) {
			return $pre;
		}
		$sent  = isset( $args['headers']['Authorization'] ) ? $args['headers']['Authorization'] : '';
		$names = array(
			'Bearer fixture-saved-token'    => 'saved-token',
			'Bearer fixture-env-token'      => 'env-token',
			'Bearer fixture-constant-token' => 'constant-token',
		);
		$token = isset( $names[ $sent ] ) ? $names[ $sent ] : 'other-token';
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		file_put_contents( WP_CONTENT_DIR . '/worker-requests.log', $args['method'] . ' ' . $path . ' ' . $token . ' redirection=' . (int) $args['redirection'] . "\n", FILE_APPEND );
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'success' => true,
					'result'  => array(
						'bindings' => array(
							array(
								'type' => 'plain_text',
								'name' => 'SITE_URL',
								'text' => home_url( '/' ),
							),
						),
					),
				)
			),
		);
	},
	10,
	3
);
