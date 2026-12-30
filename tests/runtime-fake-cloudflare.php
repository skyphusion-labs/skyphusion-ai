<?php
/**
 * A stand-in for Cloudflare, for tests/wp-runtime-smoke.sh only.
 *
 * The smoke test copies this file into mu-plugins. It keeps the stored vector
 * ids in one option, and no request leaves the machine.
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
