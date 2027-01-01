<?php
/**
 * A stand-in for Cloudflare, for tests/wp-runtime-smoke.sh only.
 *
 * The smoke test copies this file into mu-plugins. It keeps the stored vector
 * ids in one option, and no request leaves the machine. It also lists each
 * request that can follow a redirect (issue 451), without its headers. For a
 * chat request it keeps the Authorization header, a dummy value (issue 494).
 */

// A constant wins over the Connectors key, so the Connectors case leaves it out.
if ( ! get_option( 'smoke_connectors' ) ) {
	define( 'CLOUDFLARE_API_KEY', 'fixture-token-local-only' );
}

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( false === strpos( $url, 'cloudflare.com/' ) ) {
			return $pre;
		}
		update_option( 'smoke_sent', 1 + (int) get_option( 'smoke_sent', 0 ) );
		if ( isset( $args['redirection'] ) && 0 === (int) $args['redirection'] ) {
			update_option( 'smoke_limited', 1 + (int) get_option( 'smoke_limited', 0 ) );
		} else {
			$followed   = (array) get_option( 'smoke_redirected', array() );
			$followed[] = $args['method'] . ' ' . wp_parse_url( $url, PHP_URL_PATH );
			update_option( 'smoke_redirected', $followed );
		}
		if ( false !== strpos( $url, '/ai/v1/chat/completions' ) ) {
			update_option( 'smoke_chat', 1 + (int) get_option( 'smoke_chat', 0 ) );
			// A dummy value (issue 494).
			update_option( 'smoke_bearer', isset( $args['headers']['Authorization'] ) ? $args['headers']['Authorization'] : '' );
			return array(
				// The AI Client needs the message of the status, as a real reply has it.
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'id'      => 'fixture',
						'choices' => array(
							array(
								'index'         => 0,
								'message'       => array(
									'role'    => 'assistant',
									'content' => 'Fixture answer.',
								),
								'finish_reason' => 'stop',
							),
						),
					)
				),
			);
		}
		$body    = isset( $args['body'] ) ? (string) $args['body'] : '';
		$result  = array();
		$vectors = (array) get_option( 'smoke_vectors', array() );
		if ( false !== strpos( $url, '/ai/run/' ) ) {
			$asked  = json_decode( $body, true );
			$result = array( 'data' => array_fill( 0, count( $asked['text'] ), array_fill( 0, 1024, 0.1 ) ) );
		} elseif ( '/upsert' === substr( $url, -7 ) ) {
			foreach ( explode( "\n", trim( $body ) ) as $line ) {
				$row                   = json_decode( $line, true );
				$vectors[ $row['id'] ] = 1;
			}
			update_option( 'smoke_vectors', $vectors );
		} elseif ( '/delete_by_ids' === substr( $url, -14 ) ) {
			$asked = json_decode( $body, true );
			foreach ( $asked['ids'] as $id ) {
				unset( $vectors[ $id ] );
			}
			update_option( 'smoke_vectors', $vectors );
		} elseif ( 1 === preg_match( '#/vectorize/v2/indexes/[^/?]+/?$#', $url ) ) {
			// The index that this site made. Without this reply the plugin stores nothing.
			$result = array(
				'config'      => array(
					'dimensions' => 1024,
					'metric'     => 'cosine',
				),
				// The upgrade step runs an old plugin that does not have the mark.
				'description' => function_exists( 'skyphusion_ai_embed_mark' ) ? skyphusion_ai_embed_mark() : '',
				'created_on'  => '2026-01-01T00:00:00.000000Z',
			);
		}
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'success' => true,
					'result'  => $result,
				)
			),
		);
	},
	10,
	3
);
