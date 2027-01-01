<?php
// Live test: record each request of the WordPress HTTP layer. No token is written.
function skyphusion_live_row( $row ) {
	$row['t'] = microtime( true );
	file_put_contents( SKYPHUSION_LIVE_LOG, json_encode( $row ) . "\n", FILE_APPEND | LOCK_EX );
}
function skyphusion_live_aig( $headers ) {
	$out = array();
	foreach ( (array) $headers as $k => $v ) {
		if ( 0 === stripos( (string) $k, 'cf-aig-' ) && 'cf-aig-authorization' !== strtolower( $k ) ) {
			$out[ strtolower( $k ) ] = is_array( $v ) ? implode( ',', $v ) : (string) $v;
		}
	}
	return (object) $out;
}
// The file and function of the plugin that sent the request.
function skyphusion_live_at() {
	$stack = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS );
	foreach ( $stack as $i => $frame ) {
		$parts = explode( '/plugins/skyphusion-ai/', $frame['file'] ?? '' );
		if ( isset( $parts[1] ) ) {
			return $parts[1] . ':' . ( $stack[ $i + 1 ]['function'] ?? '' );
		}
	}
	return '';
}
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( false === strpos( $url, 'cloudflare' ) && false === strpos( $url, 'workers.dev' ) ) {
			return $pre;
		}
		$row = array(
			'ev'     => 'send',
			'method' => $args['method'],
			'url'    => $url,
			'h'      => skyphusion_live_aig( $args['headers'] ),
		);
		if ( false !== strpos( $url, 'delete_by_ids' ) || false !== strpos( $url, 'deleteByIds' ) ) {
			$body       = json_decode( (string) $args['body'], true );
			$row['ids'] = isset( $body['ids'] ) ? count( $body['ids'] ) : -1;
		}
		skyphusion_live_row( $row );
		return $pre;
	},
	PHP_INT_MAX,
	3
);
add_action(
	'http_api_debug',
	function ( $response, $context, $class, $args, $url ) {
		if ( false === strpos( $url, 'cloudflare' ) && false === strpos( $url, 'workers.dev' ) ) {
			return;
		}
		$row = array(
			'ev'     => 'got',
			'method' => $args['method'],
			'url'    => $url,
			'at'     => skyphusion_live_at(),
		);
		if ( is_wp_error( $response ) ) {
			$row['error'] = $response->get_error_message();
		} else {
			$row['status'] = (int) wp_remote_retrieve_response_code( $response );
			$all           = wp_remote_retrieve_headers( $response );
			$row['h']      = skyphusion_live_aig( is_object( $all ) ? $all->getAll() : $all );
			$sent = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( isset( $sent['result']['mutationId'] ) ) {
				$row['mutation'] = $sent['result']['mutationId'];
			}
			if ( $row['status'] >= 300 ) {
				// The whole body. A cut here can end inside an account id or a
				// workers.dev name, and api.redact() does not find a part of one.
				// The runner cuts after it redacts: api.head() and api.tail().
				$row['body'] = (string) wp_remote_retrieve_body( $response );
			}
		}
		skyphusion_live_row( $row );
	},
	10,
	5
);
foreach ( array( 'skyphusion_ai_backfill_hourly', 'skyphusion_ai_embed_step_event', 'skyphusion_ai_embed_removal_event', 'skyphusion_ai_embed_hidden_event' ) as $skyphusion_live_hook ) {
	add_action(
		$skyphusion_live_hook,
		function () use ( $skyphusion_live_hook ) {
			skyphusion_live_row( array( 'ev' => 'hook', 'hook' => $skyphusion_live_hook, 'via' => defined( 'WP_CLI' ) ? 'cli' : ( defined( 'DOING_CRON' ) ? 'wp-cron' : 'other' ) ) );
		},
		0
	);
}
add_action(
	'wp_ajax_live_nonce',
	function () {
		echo esc_html( wp_create_nonce( sanitize_key( $_GET['a'] ) ) );
		wp_die();
	}
);
