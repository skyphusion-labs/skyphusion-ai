<?php
/**
 * Optional assistant Worker on the merchant account.
 *
 * A blank URL keeps the PHP call. The token is not stored in the option
 * and not printed on the page.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Raise this when the Worker script or its bindings change. A live Worker with
 * an older number is behind.
 */
const SKYPHUSION_AI_WORKER_REVISION = 4;

/**
 * Rate limit bindings. The two namespace ids must differ. The period is 10 or
 * 60 seconds.
 */
const SKYPHUSION_AI_WORKER_CLIENT_NAMESPACE = '286001';
const SKYPHUSION_AI_WORKER_CLIENT_LIMIT     = 10;
const SKYPHUSION_AI_WORKER_GLOBAL_NAMESPACE = '286002';
const SKYPHUSION_AI_WORKER_GLOBAL_LIMIT     = 30;
const SKYPHUSION_AI_WORKER_RATE_PERIOD      = 60;

// Seconds before the second read, after a delete whose reply was lost.
const SKYPHUSION_AI_WORKER_REMOVE_WAIT_SECONDS = 2;

/**
 * Option for the deployed Worker URL.
 *
 * @return string
 */
function skyphusion_ai_worker_option_name() {
	return 'skyphusion_ai_worker';
}

/**
 * Script name on the merchant account.
 *
 * @return string
 */
function skyphusion_ai_worker_script_name() {
	return 'skyphusion-ai';
}

/**
 * Saved Worker URL. Empty until a deploy succeeds.
 *
 * @return string
 */
function skyphusion_ai_worker_url() {
	$stored = array();
	if ( function_exists( 'get_option' ) ) {
		$stored = get_option( skyphusion_ai_worker_option_name(), array() );
	}
	if ( ! is_array( $stored ) || ! isset( $stored['url'] ) ) {
		return '';
	}
	return skyphusion_ai_worker_url_clean( $stored['url'] );
}

/**
 * Keep an https workers.dev URL. Drop anything else.
 *
 * @param mixed $url Raw URL.
 * @return string
 */
function skyphusion_ai_worker_url_clean( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	if ( ! function_exists( 'wp_parse_url' ) ) {
		return '';
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
		return '';
	}
	if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
		return '';
	}
	if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
		return '';
	}
	$host = strtolower( (string) $parts['host'] );
	if ( ! str_ends_with( $host, '.workers.dev' ) ) {
		return '';
	}
	$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
	if ( '/' === $path ) {
		$path = '';
	}
	return 'https://' . $host . $path;
}

/**
 * The workers.dev name of the account, from a Worker address in the form that a deploy saves.
 *
 * That form is the script name, one label, then workers.dev. A path after the host is permitted.
 *
 * @param string $url Worker URL in lower case.
 * @return string Empty when the address has another form, such as one with a port.
 */
function skyphusion_ai_worker_url_subdomain( $url ) {
	$pattern = '#^https://' . preg_quote( skyphusion_ai_worker_script_name(), '#' ) . '\.([a-z0-9-]{1,63})\.workers\.dev(/|$)#D';
	return 1 === preg_match( $pattern, $url, $found ) ? $found[1] : '';
}

/**
 * The saved address for a warning in a terminal: the host only, and no path.
 *
 * The saved option can hold other text, and a person could read that as a part of
 * the warning (issues #504 and #531). Give it the saved value, because
 * skyphusion_ai_worker_url_clean() removes a port with no sign.
 *
 * @param mixed $url Raw URL.
 * @return string Empty when the address does not have the form that a deploy saves.
 */
function skyphusion_ai_worker_url_shown( $url ) {
	$name = is_string( $url ) ? skyphusion_ai_worker_url_subdomain( strtolower( trim( $url ) ) ) : '';
	return '' === $name ? '' : 'https://' . skyphusion_ai_worker_script_name() . '.' . $name . '.workers.dev';
}

/**
 * Join SSE text chunks. One body is one answer.
 *
 * @param string $body Response body.
 * @return string
 */
function skyphusion_ai_worker_sse_text( $body ) {
	$text = '';
	foreach ( preg_split( "/\r\n|\n|\r/", (string) $body ) as $line ) {
		$line = trim( $line );
		if ( ! str_starts_with( $line, 'data:' ) ) {
			continue;
		}
		$data = trim( substr( $line, 5 ) );
		if ( '' === $data || '[DONE]' === $data ) {
			continue;
		}
		$parsed = json_decode( $data, true );
		if ( ! is_array( $parsed ) ) {
			continue;
		}
		if ( isset( $parsed['text'] ) && is_string( $parsed['text'] ) ) {
			$text .= $parsed['text'];
		} elseif ( isset( $parsed['response'] ) && is_string( $parsed['response'] ) ) {
			$text .= $parsed['response'];
		}
	}
	return $text;
}

/**
 * Neuron figure from the last SSE chunk that has one.
 *
 * @param string $body Response body.
 * @return int
 */
function skyphusion_ai_worker_sse_neurons( $body ) {
	$neurons = 0;
	foreach ( preg_split( "/\r\n|\n|\r/", (string) $body ) as $line ) {
		$line = trim( $line );
		if ( ! str_starts_with( $line, 'data:' ) ) {
			continue;
		}
		$parsed = json_decode( trim( substr( $line, 5 ) ), true );
		if ( is_array( $parsed ) && isset( $parsed['usage']['neurons'] ) ) {
			$neurons = (int) $parsed['usage']['neurons'];
		}
	}
	if ( 0 > $neurons ) {
		return 0;
	}
	return $neurons;
}

/**
 * Saved Worker row. Empty until a deploy succeeds.
 *
 * @return array<string, mixed>
 */
function skyphusion_ai_worker_saved() {
	$stored = array();
	if ( function_exists( 'get_option' ) ) {
		$stored = get_option( skyphusion_ai_worker_option_name(), array() );
	}
	if ( ! is_array( $stored ) ) {
		return array();
	}
	return $stored;
}

/**
 * Gateway slug for the Worker. A blank slug keeps the direct AI binding.
 *
 * The one-hour direct fallback is a PHP request policy. This slug stays.
 *
 * @return string
 */
function skyphusion_ai_worker_gateway_id() {
	$settings = array();
	if ( function_exists( 'get_option' ) ) {
		$settings = get_option( 'skyphusion_ai_settings', array() );
	}
	if ( ! is_array( $settings ) || ! isset( $settings['gateway_id'] ) ) {
		return '';
	}
	$value = trim( (string) $settings['gateway_id'] );
	if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $value ) ) {
		return '';
	}
	return $value;
}

/**
 * Cache mode baked into the Worker at deploy.
 *
 * 3600 matches the PHP cache header. skip matches a cache set to off.
 * An empty string adds no cache field, as a missing PHP choice does.
 *
 * @return string
 */
function skyphusion_ai_worker_gateway_cache() {
	if ( ! function_exists( 'skyphusion_ai_settings' ) ) {
		return '';
	}
	$settings = skyphusion_ai_settings();
	if ( ! is_array( $settings ) || ! isset( $settings['cache'] ) ) {
		return '';
	}
	if ( '1' === (string) $settings['cache'] ) {
		return '3600';
	}
	if ( '0' === (string) $settings['cache'] ) {
		return 'skip';
	}
	return '';
}

/**
 * Whether text calls on the Worker may store the request body.
 *
 * Embeddings stay off in the script. false matches Log prompts left off.
 *
 * @return string
 */
function skyphusion_ai_worker_gateway_collect() {
	if ( function_exists( 'skyphusion_ai_gateway_log_prompts' ) && skyphusion_ai_gateway_log_prompts() ) {
		return 'true';
	}
	return 'false';
}

/**
 * Gateway values the next deploy writes into the Worker.
 *
 * A blank id clears the gateway option. Route, cache, and logging
 * matter only while an id is set.
 *
 * @return array{id: string, route: string, cache: string, collect: string}
 */
function skyphusion_ai_worker_gateway_env() {
	$id    = skyphusion_ai_worker_gateway_id();
	$route = '';
	if ( '' !== $id && function_exists( 'skyphusion_ai_gateway_route' ) ) {
		$route = skyphusion_ai_gateway_route();
	}
	return array(
		'id'      => $id,
		'route'   => $route,
		'cache'   => ( '' === $id ) ? '' : skyphusion_ai_worker_gateway_cache(),
		'collect' => ( '' === $id ) ? 'false' : skyphusion_ai_worker_gateway_collect(),
	);
}

/**
 * The model id the next deploy writes into the Worker.
 *
 * @return string
 */
function skyphusion_ai_worker_model() {
	if ( function_exists( 'skyphusion_ai_assistant_model' ) ) {
		return (string) skyphusion_ai_assistant_model();
	}
	return '@cf/meta/llama-3.3-70b-instruct-fp8-fast';
}

/**
 * Parts of a site address. parse_url() can change bytes that are not ASCII, so
 * they are encoded before the parse and decoded after it.
 *
 * @param string $url Site address.
 * @return array<string, mixed>
 */
function skyphusion_ai_worker_url_parts( $url ) {
	if ( ! function_exists( 'wp_parse_url' ) ) {
		return array();
	}
	$url   = (string) $url;
	$ascii = $url;
	// The percent sign is encoded too, so that text which was already there stays.
	$encoded = 1 === preg_match( '/[\x80-\xFF]/', $url );
	if ( $encoded ) {
		$ascii = (string) preg_replace_callback(
			'/[%\x80-\xFF]/',
			static function ( $found ) {
				return sprintf( '%%%02X', ord( $found[0] ) );
			},
			$url
		);
	}
	$parts = wp_parse_url( $ascii );
	if ( ! is_array( $parts ) ) {
		return array();
	}
	foreach ( array( 'host', 'path' ) as $name ) {
		if ( $encoded && isset( $parts[ $name ] ) ) {
			$parts[ $name ] = (string) preg_replace_callback(
				'/%([0-9A-F]{2})/',
				static function ( $found ) {
					return chr( (int) hexdec( $found[1] ) );
				},
				$parts[ $name ]
			);
		}
	}
	return $parts;
}

/**
 * A host as a browser sends it. A host with letters that are not ASCII becomes
 * its xn-- form. With no intl extension the host keeps its text.
 *
 * @param string $host Host of the site address.
 * @return string Empty when the host cannot be converted.
 */
function skyphusion_ai_worker_ascii_host( $host ) {
	if ( 1 !== preg_match( '/[\x80-\xFF]/', $host ) || ! function_exists( 'idn_to_ascii' ) ) {
		return strtolower( $host );
	}
	$info = array();

	// The other mode changes some letters, which gives another domain.
	$ascii = idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46, $info );
	if ( false === $ascii || '' === $ascii || ! empty( $info['errors'] ) ) {
		return '';
	}
	return strtolower( $ascii );
}

/**
 * The origin a browser sends for a site address. It has no path.
 *
 * @param string $url Site address.
 * @return string Empty when the address has no scheme or host, has a user part
 *                or port 0, or has a host that cannot be converted.
 */
function skyphusion_ai_worker_origin( $url ) {
	$parts = skyphusion_ai_worker_url_parts( $url );
	if ( ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return '';
	}
	$scheme = strtolower( (string) $parts['scheme'] );
	$host   = skyphusion_ai_worker_ascii_host( (string) $parts['host'] );
	$port   = isset( $parts['port'] ) ? (int) $parts['port'] : null;
	// The IDN step can make a colon or a slash, which gives another address.
	$name = '#\A(?:(?:[a-z0-9_-]+\.)*[a-z0-9_-]+\.?|\[[0-9a-f:.]+\])\z#';
	if ( 1 !== preg_match( $name, $host ) || 0 === $port ) {
		return '';
	}
	$origin = $scheme . '://' . $host;
	if ( null !== $port && ! ( 'https' === $scheme && 443 === $port ) && ! ( 'http' === $scheme && 80 === $port ) ) {
		$origin .= ':' . $port;
	}
	return skyphusion_ai_worker_origin_ok( $origin ) ? $origin : '';
}

/**
 * The origin with the host as it is, for a server that cannot convert it.
 *
 * Only a site key uses this, so that the site can still know and remove its own
 * Worker. A deploy does not use it. The host keeps its own bytes, so it is
 * never equal to an ASCII host.
 *
 * @param string $url A web address.
 * @return string Empty unless idn_to_ascii() is missing and only the letters of the host are in the way.
 */
function skyphusion_ai_worker_raw_origin( $url ) {
	if ( function_exists( 'idn_to_ascii' ) ) {
		return '';
	}
	$parts = skyphusion_ai_worker_url_parts( $url );
	if ( ! isset( $parts['host'] ) || 1 !== preg_match( '/[\x80-\xFF]/', (string) $parts['host'] ) ) {
		return '';
	}
	// With ASCII letters in place of the others, all other checks must pass.
	$stand = skyphusion_ai_worker_origin( (string) preg_replace( '/[\x80-\xFF]+/', 'z', (string) $url ) );
	if ( '' === $stand ) {
		return '';
	}
	$port = 1 === preg_match( '/:[0-9]+\z/', $stand, $found ) ? $found[0] : '';
	return substr( $stand, 0, strpos( $stand, '://' ) + 3 ) . strtolower( (string) $parts['host'] ) . $port;
}

/**
 * True for an origin that the Worker can compare with the Origin header.
 *
 * @param string $origin Origin.
 * @return bool
 */
function skyphusion_ai_worker_origin_ok( $origin ) {
	$pattern = '#\Ahttps?://(?:(?:[a-z0-9_-]+\.)*[a-z0-9_-]+\.?|\[[0-9a-f:.]+\])(?::([1-9][0-9]{0,4}))?\z#';
	if ( 1 !== preg_match( $pattern, (string) $origin, $found ) ) {
		return false;
	}
	return ! isset( $found[1] ) || 65535 >= (int) $found[1];
}

/**
 * The site address for a deploy. The scheme is that of the saved Site Address,
 * not of the current request, so the settings button and WP-CLI agree.
 *
 * @return string With no slash at the end.
 */
function skyphusion_ai_worker_site_url() {
	if ( ! function_exists( 'home_url' ) ) {
		return '';
	}
	$saved  = function_exists( 'get_option' ) ? (string) get_option( 'home', '' ) : '';
	$scheme = strtolower( (string) wp_parse_url( $saved, PHP_URL_SCHEME ) );
	// With no scheme given, WordPress takes the scheme of the request.
	if ( 'http' !== $scheme && 'https' !== $scheme ) {
		return '';
	}
	return rtrim( (string) home_url( '/', $scheme ), '/' );
}

/**
 * The warning for a site address that does not use https. It reads the value
 * that a deploy puts in the SITE_URL binding, not the current request.
 *
 * @return string Empty for an https address, and for no address.
 */
function skyphusion_ai_worker_http_warning() {
	if ( 0 !== strpos( skyphusion_ai_worker_site_url(), 'http:' ) ) {
		return '';
	}
	return __( 'The Site Address does not use https. The hourly task sends the Worker secret to your site with no encryption. Set the Site Address to the final https address of your site, because a redirect can change the request of the hourly task.', 'skyphusion-ai' );
}

/**
 * The saved Site Address, scheme included.
 *
 * It does not use home_url(), which other plugins change for each request.
 *
 * @return string
 */
function skyphusion_ai_worker_saved_home() {
	return function_exists( 'get_option' ) ? rtrim( trim( (string) get_option( 'home', '' ) ), '/' ) : '';
}

/**
 * True when the Worker was deployed for the address this site has now, scheme included.
 *
 * The site key has no scheme, but the Worker answers only the origin it was given.
 *
 * @param array<string, mixed> $saved Deploy record.
 * @return bool
 */
function skyphusion_ai_worker_address_current( $saved ) {
	return isset( $saved['site_url'] ) && skyphusion_ai_worker_saved_home() === $saved['site_url'];
}

/**
 * The Worker address that visitors and member search may use. The deploy
 * record must be revision 2 or later and name this site. A changed model or
 * gateway does not stop the use.
 *
 * @return string Empty when the site must answer on its own.
 */
function skyphusion_ai_worker_current_url() {
	$saved = skyphusion_ai_worker_saved();
	$key   = skyphusion_ai_embed_site_key();
	$named = isset( $saved['site_key'] ) ? (string) $saved['site_key'] : '';
	if ( ! isset( $saved['revision'] ) || 2 > (int) $saved['revision'] ) {
		return '';
	}
	if ( '' === $key || $key !== $named || ! skyphusion_ai_worker_address_current( $saved ) || '' !== skyphusion_ai_worker_other_account() ) {
		return '';
	}
	return skyphusion_ai_worker_url();
}

/**
 * True when a live Worker does not match this site.
 *
 * No saved address is not stale. A deploy with no revision, or an older one,
 * is stale. So is a saved site key, model or gateway choice that differs.
 *
 * @return bool
 */
function skyphusion_ai_worker_stale() {
	if ( '' === skyphusion_ai_worker_url() ) {
		return false;
	}
	if ( '' !== skyphusion_ai_worker_other_account() ) {
		return true;
	}
	$saved = skyphusion_ai_worker_saved();
	$now   = skyphusion_ai_worker_gateway_env();
	if ( ! isset( $saved['revision'] ) || SKYPHUSION_AI_WORKER_REVISION > (int) $saved['revision'] ) {
		return true;
	}
	if ( ! isset( $saved['site_key'] ) || skyphusion_ai_embed_site_key() !== (string) $saved['site_key'] ) {
		return true;
	}
	if ( ! skyphusion_ai_worker_address_current( $saved ) ) {
		return true;
	}
	if ( ! isset( $saved['model'] ) || skyphusion_ai_worker_model() !== (string) $saved['model'] ) {
		return true;
	}
	if ( ! isset( $saved['gateway_id'] ) || (string) $saved['gateway_id'] !== $now['id'] ) {
		return true;
	}
	if ( '' === $now['id'] ) {
		return false;
	}
	$route   = isset( $saved['gateway_route'] ) ? (string) $saved['gateway_route'] : '';
	$cache   = isset( $saved['gateway_cache'] ) ? (string) $saved['gateway_cache'] : '';
	$collect = isset( $saved['gateway_collect'] ) ? (string) $saved['gateway_collect'] : 'false';
	return $route !== $now['route'] || $cache !== $now['cache'] || $collect !== $now['collect'];
}

/**
 * Screen sentence when the live Worker is behind, or an empty string.
 *
 * @return string
 */
function skyphusion_ai_worker_stale_text() {
	if ( ! skyphusion_ai_worker_stale() ) {
		return '';
	}
	$other = skyphusion_ai_worker_other_account();
	if ( '' !== $other ) {
		/* translators: %s: a Cloudflare account id. */
		return sprintf( __( 'The saved Worker is on Cloudflare account %s, not the account that is set now. That Worker is still live, and the site does not use it. Set that account and remove the Worker.', 'skyphusion-ai' ), $other );
	}
	return __( 'The live Worker is behind this site. Deploy the Worker again.', 'skyphusion-ai' );
}

/**
 * Multipart body for the script upload. The token is not in it.
 *
 * @param string $script  Worker source.
 * @param string $origin  Allowed browser origin.
 * @param string $model   Default model id.
 * @param string $index   Vectorize index name.
 * @param string $site    Site address the Worker calls.
 * @param string $secret  Shared secret for the hourly call.
 * @param array  $gateway Gateway id, route, cache, and collect.
 * @return string
 */
function skyphusion_ai_worker_multipart( $script, $origin, $model, $index, $site, $secret, $gateway = array() ) {
	if ( ! is_array( $gateway ) ) {
		$gateway = array();
	}
	$gateway_id      = isset( $gateway['id'] ) ? (string) $gateway['id'] : '';
	$gateway_route   = isset( $gateway['route'] ) ? (string) $gateway['route'] : '';
	$gateway_cache   = isset( $gateway['cache'] ) ? (string) $gateway['cache'] : '';
	$gateway_collect = isset( $gateway['collect'] ) ? (string) $gateway['collect'] : 'false';
	$metadata        = wp_json_encode(
		array(
			'main_module'        => 'index.js',
			'compatibility_date' => '2026-10-01',
			'bindings'           => array(
				array(
					'type' => 'ai',
					'name' => 'AI',
				),
				array(
					'type'       => 'vectorize',
					'name'       => 'VECTORIZE',
					'index_name' => $index,
				),
				array(
					'type' => 'plain_text',
					'name' => 'ALLOWED_ORIGIN',
					'text' => $origin,
				),
				array(
					'type' => 'plain_text',
					'name' => 'MODEL',
					'text' => $model,
				),
				array(
					'type' => 'plain_text',
					'name' => 'SITE_URL',
					'text' => $site,
				),
				array(
					'type' => 'plain_text',
					'name' => 'SITE_KEY',
					'text' => skyphusion_ai_embed_site_key(),
				),
				array(
					'type' => 'secret_text',
					'name' => 'BACKFILL_SECRET',
					'text' => $secret,
				),
				array(
					'type' => 'plain_text',
					'name' => 'GATEWAY_ID',
					'text' => $gateway_id,
				),
				array(
					'type' => 'plain_text',
					'name' => 'GATEWAY_ROUTE',
					'text' => $gateway_route,
				),
				array(
					'type' => 'plain_text',
					'name' => 'GATEWAY_CACHE',
					'text' => $gateway_cache,
				),
				array(
					'type' => 'plain_text',
					'name' => 'GATEWAY_COLLECT',
					'text' => $gateway_collect,
				),
				array(
					'type'         => 'ratelimit',
					'name'         => 'RL_CLIENT',
					'namespace_id' => SKYPHUSION_AI_WORKER_CLIENT_NAMESPACE,
					'simple'       => array(
						'limit'  => SKYPHUSION_AI_WORKER_CLIENT_LIMIT,
						'period' => SKYPHUSION_AI_WORKER_RATE_PERIOD,
					),
				),
				array(
					'type'         => 'ratelimit',
					'name'         => 'RL_GLOBAL',
					'namespace_id' => SKYPHUSION_AI_WORKER_GLOBAL_NAMESPACE,
					'simple'       => array(
						'limit'  => SKYPHUSION_AI_WORKER_GLOBAL_LIMIT,
						'period' => SKYPHUSION_AI_WORKER_RATE_PERIOD,
					),
				),
			),
		)
	);

	$boundary = 'skyphusionaiworker';
	$body     = '--' . $boundary . "\r\n";
	$body    .= "Content-Disposition: form-data; name=\"metadata\"\r\n";
	$body    .= "Content-Type: application/json\r\n\r\n";
	$body    .= (string) $metadata . "\r\n";
	$body    .= '--' . $boundary . "\r\n";
	$body    .= "Content-Disposition: form-data; name=\"index.js\"; filename=\"index.js\"\r\n";
	$body    .= "Content-Type: application/javascript+module\r\n\r\n";
	$body    .= (string) $script . "\r\n";
	$body    .= '--' . $boundary . "--\r\n";
	return $body;
}

/**
 * Read one Cloudflare JSON response. The token is not part of the error.
 *
 * @param string $method       HTTP method.
 * @param string $url          API URL.
 * @param string $token        Account token. Not stored.
 * @param string $body         Request body.
 * @param string $content_type Content type.
 * @param int    $timeout      Seconds to wait.
 * @param int    $error_number Set to the Cloudflare error code on a failed reply.
 * @return array<string, mixed>|WP_Error
 */
function skyphusion_ai_worker_api( $method, $url, $token, $body, $content_type, $timeout = 30, &$error_number = 0 ) {
	if ( 'GET' !== $method && skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_error();
	}
	if ( '' === $url || '' === $token || ! function_exists( 'wp_remote_request' ) ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'Add the Cloudflare account before deploying the Worker.', 'skyphusion-ai' ) );
	}
	$response = wp_remote_request(
		$url,
		array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => $content_type,
			),
			'body'        => $body,
		)
	);
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'skyphusion_ai_worker_lost', __( 'The site could not reach Cloudflare.', 'skyphusion-ai' ) );
	}
	$raw     = (string) wp_remote_retrieve_body( $response );
	$decoded = json_decode( $raw, true );
	$status  = (int) wp_remote_retrieve_response_code( $response );
	if ( $status < 200 || $status >= 300 || ! is_array( $decoded ) || empty( $decoded['success'] ) ) {
		$message = __( 'Cloudflare did not accept the Worker.', 'skyphusion-ai' );
		if ( is_array( $decoded ) && isset( $decoded['errors'][0]['message'] ) ) {
			$message = (string) $decoded['errors'][0]['message'];
		}
		$message = str_replace( $token, '', $message );
		// The Cloudflare code, or the HTTP status when the reply has none. A
		// caller that shows fixed text can name it.
		$error_number = isset( $decoded['errors'][0]['code'] ) ? (int) $decoded['errors'][0]['code'] : $status;
		// A server error, or a success reply that cannot be read, does not say
		// whether the change was made.
		$unread = 200 <= $status && $status < 300 && ! is_array( $decoded );
		$code   = 500 <= $status || $unread ? 'skyphusion_ai_worker_lost' : 'skyphusion_ai_worker';
		// 10007 is the Cloudflare code for a script that is not on the account.
		if ( 404 === $status && isset( $decoded['errors'][0]['code'] ) && 10007 === (int) $decoded['errors'][0]['code'] ) {
			$code = 'skyphusion_ai_worker_missing';
		}
		// A 4xx reply that parses says that Cloudflare changed nothing.
		$refused = 400 <= $status && 500 > $status && is_array( $decoded ) ? 'refused' : '';
		return new WP_Error( $code, $message, $refused );
	}
	return $decoded;
}

/**
 * Deploy the assistant Worker. Save the URL only after success.
 *
 * With no argument it never replaces the Worker of another site. The choice to
 * replace belongs to one call. No option, constant or filter can make it.
 *
 * @param string $replace The other site's address, as the refusal showed it.
 * @return array{url: string}|WP_Error
 */
function skyphusion_ai_worker_deploy( $replace = '' ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_error();
	}
	// Each deploy makes its own secret. Two at once can leave the site and the
	// Worker with different ones, so only one runs.
	if ( ! skyphusion_ai_worker_lock() ) {
		return skyphusion_ai_worker_lock_error();
	}
	try {
		return skyphusion_ai_worker_deploy_locked( (string) $replace );
	} finally {
		WP_Upgrader::release_lock( 'skyphusion_ai_worker_deploy' );
	}
}

/**
 * The error for a lock that another deploy or removal holds.
 *
 * @return WP_Error
 */
function skyphusion_ai_worker_lock_error() {
	return new WP_Error( 'skyphusion_ai_worker_busy', __( 'A Worker deploy or removal is already running, or the lock could not be taken. Wait ten minutes at most, then try again.', 'skyphusion-ai' ) );
}

/**
 * Take the deploy lock. WordPress takes it with one atomic insert, and a lock
 * older than ten minutes is from a request that died.
 *
 * @return bool
 */
function skyphusion_ai_worker_lock() {
	if ( ! class_exists( 'WP_Upgrader' ) ) {
		$file = ( defined( 'ABSPATH' ) ? ABSPATH : '' ) . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! is_readable( $file ) ) {
			return false;
		}
		require_once $file;
	}
	return (bool) WP_Upgrader::create_lock( 'skyphusion_ai_worker_deploy', 600 );
}

/**
 * The time in seconds, for the deploy time limit.
 *
 * @return int
 */
function skyphusion_ai_worker_clock() {
	return (int) apply_filters( 'skyphusion_ai_worker_clock', time() );
}

/**
 * The deploy. Call skyphusion_ai_worker_deploy(), which holds the lock.
 *
 * @param string $replace The other site's address the admin chose to replace.
 * @return array<string, mixed>|WP_Error
 */
function skyphusion_ai_worker_deploy_locked( $replace = '' ) {
	$credentials = array(
		'account_id' => '',
		'token'      => '',
	);
	if ( function_exists( 'skyphusion_ai_embed_credentials' ) ) {
		$credentials = skyphusion_ai_embed_credentials();
	}
	$account = isset( $credentials['account_id'] ) ? (string) $credentials['account_id'] : '';
	$token   = isset( $credentials['token'] ) ? (string) $credentials['token'] : '';
	if ( '' === $account || '' === $token ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'Add the Cloudflare account before deploying the Worker.', 'skyphusion-ai' ) );
	}
	// A deploy to another account would leave the saved Worker live and untracked.
	$known = skyphusion_ai_worker_saved_account();
	if ( '' !== $known && 0 !== strcasecmp( $known, $account ) ) {
		/* translators: %s: a Cloudflare account id. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'The saved Worker is on Cloudflare account %s. Remove that Worker first, then deploy.', 'skyphusion-ai' ), $known ) );
	}
	$site   = skyphusion_ai_worker_site_url();
	$origin = skyphusion_ai_worker_origin( $site );
	// The Worker refuses each chat request when this does not match the browser.
	if ( ! skyphusion_ai_worker_origin_ok( $origin ) ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'The Worker was not deployed. The Site Address does not give a web address that the Worker can check. Check it in Settings, General.', 'skyphusion-ai' ) );
	}
	$same = skyphusion_ai_worker_check_address( $account, $token );
	if ( is_wp_error( $same ) ) {
		return $same;
	}
	// Inside the deploy lock, and before any call that changes the Worker.
	$started = skyphusion_ai_worker_clock();
	$refusal = skyphusion_ai_embed_worker_refusal();
	if ( null !== $refusal ) {
		return $refusal;
	}
	// The lock lasts 600 seconds. A slow check leaves too little of it for the upload.
	if ( skyphusion_ai_worker_clock() - $started > 300 ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'The Worker was not deployed. The check of the index took too long. Deploy again.', 'skyphusion-ai' ) );
	}
	$script = '';
	$path   = dirname( __DIR__ ) . '/worker/index.js';
	if ( is_readable( $path ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local script file, not a remote URL.
		$script = (string) file_get_contents( $path );
	}
	if ( '' === $script ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'The Worker script is missing.', 'skyphusion-ai' ) );
	}
	$index = 'skyphusion-ai';
	if ( function_exists( 'skyphusion_ai_embed_config' ) ) {
		$embed = skyphusion_ai_embed_config();
		if ( isset( $embed['index'] ) && '' !== (string) $embed['index'] ) {
			$index = (string) $embed['index'];
		}
	}
	// Each deploy makes a new secret. A stored one is never sent again.
	$secret      = bin2hex( random_bytes( 16 ) );
	$model       = skyphusion_ai_worker_model();
	$gateway     = skyphusion_ai_worker_gateway_env();
	$script_name = skyphusion_ai_worker_script_name();
	$base        = 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $account );
	// The last call before the upload. The index check can take minutes, and
	// another site can deploy in that time.
	$live = skyphusion_ai_worker_live( $account, $token );
	if ( is_wp_error( $live ) ) {
		return new WP_Error( 'skyphusion_ai_worker_unread', __( 'Cloudflare did not answer the check of the live Worker. Nothing was deployed. Check the account and the token, then deploy again.', 'skyphusion-ai' ) );
	}
	$stop = skyphusion_ai_worker_deploy_stop( $live, $replace );
	if ( null !== $stop ) {
		return $stop;
	}
	// An http origin would refuse each request from the https pages of this site,
	// and the hourly call would send the secret without encryption.
	$plain = 0 === strpos( $origin, 'http:' );
	if ( $plain && 'https' === $live['scheme'] ) {
		return new WP_Error( 'skyphusion_ai_worker_downgrade', __( 'The Worker was not deployed. The live Worker uses https, but the Site Address starts with http. Change the Site Address to https in Settings, General, then deploy again.', 'skyphusion-ai' ) );
	}
	// A request can die during the upload. The flag and the account id must be
	// saved before it, so that the site still knows about a Worker.
	$record  = skyphusion_ai_worker_saved();
	$pending = skyphusion_ai_worker_pending();
	if ( ! skyphusion_ai_worker_mark_pending( time() ) || ( array() === $record && ! skyphusion_ai_worker_save( array( 'account_id' => $account ) ) ) ) {
		skyphusion_ai_worker_unmark( $record, $pending );
		return new WP_Error( 'skyphusion_ai_worker', __( 'This site could not save the deploy record. Nothing was deployed.', 'skyphusion-ai' ) );
	}
	$uploaded = skyphusion_ai_worker_api(
		'PUT',
		$base . '/workers/scripts/' . rawurlencode( $script_name ),
		$token,
		skyphusion_ai_worker_multipart( $script, $origin, $model, $index, $site, $secret, $gateway ),
		'multipart/form-data; boundary=skyphusionaiworker'
	);
	if ( is_wp_error( $uploaded ) ) {
		if ( 'skyphusion_ai_worker_lost' === $uploaded->get_error_code() ) {
			// The Worker may be live. The new secret is not saved, because the
			// upload is not confirmed. The flag stays.
			if ( 'other' === $live['state'] ) {
				return new WP_Error( 'skyphusion_ai_worker', __( 'The reply from Cloudflare was lost. The Worker of the other site may or may not be replaced. Deploy the Worker again to check it.', 'skyphusion-ai' ) );
			}
			return new WP_Error( 'skyphusion_ai_worker', __( 'The reply from Cloudflare was lost. The Worker may hold a new secret while this site keeps the old one. Deploy the Worker again.', 'skyphusion-ai' ) );
		}
		if ( 'refused' === $uploaded->get_error_data() ) {
			skyphusion_ai_worker_unmark( $record, $pending );
			// Only a read of the index by name proves that it is not there. A read
			// can miss a new index for a short time, so a new one is not read.
			if ( ! skyphusion_ai_embed_index_is_new( $account, $index ) && skyphusion_ai_embed_index_missing( $account, $index, $token ) ) {
				return new WP_Error( 'skyphusion_ai_worker', __( 'The Worker was not deployed. The index does not exist. In Settings, Skyphusion AI, press Run the embedding sync. Then deploy the Worker again.', 'skyphusion-ai' ) );
			}
		}
		// The upload holds the new secret, so an error text could repeat it.
		return new WP_Error( $uploaded->get_error_code(), str_replace( $secret, '', $uploaded->get_error_message() ) );
	}
	// The live Worker holds the new secret now. Save it before a later call can fail.
	$uploaded = array(
		'account_id' => $account,
		'secret'     => $secret,
	);
	if ( ! skyphusion_ai_worker_save( array_merge( skyphusion_ai_worker_saved(), $uploaded ) ) ) {
		return skyphusion_ai_worker_save_error();
	}
	$sub = skyphusion_ai_worker_api( 'GET', $base . '/workers/subdomain', $token, '', 'application/json' );
	if ( is_wp_error( $sub ) ) {
		return $sub;
	}
	$subdomain = '';
	if ( isset( $sub['result']['subdomain'] ) ) {
		$subdomain = strtolower( (string) $sub['result']['subdomain'] );
	}
	if ( ! preg_match( '/^[a-z0-9-]{1,63}$/', $subdomain ) ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'Cloudflare did not return a workers.dev name.', 'skyphusion-ai' ) );
	}
	$enabled = skyphusion_ai_worker_api(
		'POST',
		$base . '/workers/scripts/' . rawurlencode( $script_name ) . '/subdomain',
		$token,
		wp_json_encode( array( 'enabled' => true ) ),
		'application/json'
	);
	if ( is_wp_error( $enabled ) ) {
		return $enabled;
	}
	$schedule = skyphusion_ai_worker_api(
		'PUT',
		$base . '/workers/scripts/' . rawurlencode( $script_name ) . '/schedules',
		$token,
		wp_json_encode(
			array(
				array(
					'cron' => '0 * * * *',
				),
			)
		),
		'application/json'
	);
	if ( is_wp_error( $schedule ) ) {
		return $schedule;
	}
	// Another site can deploy between the check and the upload. A read that fails
	// says nothing, so it does not fail a deploy that Cloudflare accepted.
	$after = skyphusion_ai_worker_live( $account, $token );
	if ( ! is_wp_error( $after ) && 'other' === $after['state'] ) {
		/* translators: %s: the address of the other site. */
		return new WP_Error( 'skyphusion_ai_worker', sprintf( __( 'Another site, %s, deployed a Worker after this one. The chat on this site does not work with that Worker.', 'skyphusion-ai' ), $after['address'] ) );
	}
	if ( ! is_wp_error( $after ) && 'unknown' === $after['state'] ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'The live Worker changed after this upload. It does not say which site it serves. Check it in the Cloudflare dashboard.', 'skyphusion-ai' ) );
	}
	$url = skyphusion_ai_worker_url_clean( 'https://' . $script_name . '.' . $subdomain . '.workers.dev' );
	if ( '' === $url ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'Cloudflare did not return a workers.dev name.', 'skyphusion-ai' ) );
	}
	$saved = skyphusion_ai_worker_save(
		array(
			'url'             => $url,
			'account_id'      => $account,
			'secret'          => $secret,
			'revision'        => SKYPHUSION_AI_WORKER_REVISION,
			'site_key'        => skyphusion_ai_embed_site_key(),
			'site_url'        => skyphusion_ai_worker_saved_home(),
			'model'           => $model,
			'gateway_id'      => $gateway['id'],
			'gateway_route'   => $gateway['route'],
			'gateway_cache'   => $gateway['cache'],
			'gateway_collect' => $gateway['collect'],
		)
	);
	if ( ! $saved ) {
		return skyphusion_ai_worker_save_error();
	}
	skyphusion_ai_worker_clear_pending();
	return array(
		'url'  => skyphusion_ai_worker_url(),
		'note' => $plain ? __( 'The chat works only on http pages, because the Site Address starts with http.', 'skyphusion-ai' ) . ' ' . skyphusion_ai_worker_http_warning() : '',
	);
}

/**
 * Delete the Worker from the Cloudflare account.
 *
 * The saved record is cleared only after Cloudflare confirms the delete, or
 * says that the script does not exist. It runs with no saved address, because
 * a reset on an older version cleared the record and left the Worker live.
 *
 * @param int  $timeout Seconds to wait for each Cloudflare call.
 * @param bool $found   Set to true when the account has the Worker of this site.
 * @return true|WP_Error
 */
function skyphusion_ai_worker_remove( $timeout = 30, &$found = false ) {
	$found = false;
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_error();
	}
	if ( ! skyphusion_ai_worker_lock() ) {
		return skyphusion_ai_worker_lock_error();
	}
	try {
		return skyphusion_ai_worker_remove_locked( (int) $timeout, $found );
	} finally {
		WP_Upgrader::release_lock( 'skyphusion_ai_worker_deploy' );
	}
}

/**
 * The removal. Call skyphusion_ai_worker_remove(), which holds the lock.
 *
 * @param int  $timeout Seconds to wait for each Cloudflare call.
 * @param bool $found   Set to true when the account has the Worker of this site.
 * @return true|WP_Error
 */
function skyphusion_ai_worker_remove_locked( $timeout, &$found = false ) {
	$credentials = skyphusion_ai_worker_credentials();
	if ( array() === $credentials ) {
		return skyphusion_ai_worker_refusal( __( 'Add the Cloudflare account before removing the Worker.', 'skyphusion-ai' ) );
	}
	// The Worker is on the account that deployed it. A record from an older
	// version has no account id. Its address is compared below.
	$account = skyphusion_ai_worker_saved_account();
	if ( '' !== $account && 0 !== strcasecmp( $account, $credentials['account_id'] ) ) {
		/* translators: %s: a Cloudflare account id. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'The Worker was deployed to Cloudflare account %s. Set that account id and a token for it, then remove the Worker. It was not removed.', 'skyphusion-ai' ), $account ), 'skyphusion_ai_worker_not_account' );
	}
	$token = $credentials['token'];
	// Before a missing script counts as gone, and before a delete.
	$same = skyphusion_ai_worker_check_address( $credentials['account_id'], $token, $timeout );
	if ( is_wp_error( $same ) ) {
		return $same;
	}
	// Two sites on one account use the same script name.
	$number = 0;
	$live   = skyphusion_ai_worker_live( $credentials['account_id'], $token, $timeout, $number );
	if ( is_wp_error( $live ) ) {
		// Fixed text and the code only. The Cloudflare text is not shown.
		$text = __( 'The plugin could not read the Worker on this account. Nothing was deleted.', 'skyphusion-ai' );
		if ( 0 !== $number ) {
			/* translators: %d: a Cloudflare error code or an HTTP status. */
			$text = sprintf( __( 'The plugin could not read the Worker on this account, with error code %d. Nothing was deleted.', 'skyphusion-ai' ), $number );
		}
		return skyphusion_ai_worker_refusal( $text, $live->get_error_code() );
	}
	if ( 'missing' === $live['state'] ) {
		return skyphusion_ai_worker_removed();
	}
	if ( 'unknown' === $live['state'] ) {
		return skyphusion_ai_worker_refusal( __( 'The Worker on this account does not say which site it serves. It was not removed. Check it in the Cloudflare dashboard.', 'skyphusion-ai' ), 'skyphusion_ai_worker_not_ours' );
	}
	if ( 'same' !== $live['state'] ) {
		/* translators: %s: the address of the other site. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'The Worker on this account serves another site, %s. It was not removed.', 'skyphusion-ai' ), $live['address'] ), 'skyphusion_ai_worker_not_ours' );
	}
	$found   = true;
	$script  = skyphusion_ai_worker_script_url( $credentials['account_id'] );
	$number  = 0;
	$deleted = skyphusion_ai_worker_api( 'DELETE', $script, $token, '', 'application/json', $timeout, $number );
	if ( is_wp_error( $deleted ) && 'skyphusion_ai_worker_lost' === $deleted->get_error_code() ) {
		return skyphusion_ai_worker_remove_lost( $credentials['account_id'], $token, $timeout );
	}
	if ( is_wp_error( $deleted ) && 'skyphusion_ai_worker_missing' !== $deleted->get_error_code() ) {
		if ( 0 === $number ) {
			return skyphusion_ai_worker_refusal( __( 'The plugin could not confirm the delete, and got no error code.', 'skyphusion-ai' ), 'skyphusion_ai_worker_unconfirmed' );
		}
		/* translators: %d: a Cloudflare error code or an HTTP status. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'Cloudflare refused the delete, with error code %d.', 'skyphusion-ai' ), $number ) );
	}
	return skyphusion_ai_worker_removed();
}

/**
 * The reply to a delete was lost, so read the Worker again.
 *
 * Only a missing script counts as removed. A failed read and a script that does
 * not name its site say nothing about the delete. A read right after a delete
 * can still find the script, or give another error. So such a result gets one
 * more read after a short wait, and the second read decides.
 *
 * @param string $account Account id.
 * @param string $token   API token.
 * @param int    $timeout Seconds to wait for the Cloudflare call.
 * @return true|WP_Error
 */
function skyphusion_ai_worker_remove_lost( $account, $token, $timeout ) {
	$live  = skyphusion_ai_worker_live( $account, $token, $timeout );
	$state = is_wp_error( $live ) ? 'unknown' : $live['state'];
	if ( 'same' === $state || 'unknown' === $state ) {
		skyphusion_ai_worker_pause( SKYPHUSION_AI_WORKER_REMOVE_WAIT_SECONDS );
		$live  = skyphusion_ai_worker_live( $account, $token, $timeout );
		$state = is_wp_error( $live ) ? 'unknown' : $live['state'];
	}
	if ( 'missing' === $state ) {
		return skyphusion_ai_worker_removed();
	}
	if ( 'same' === $state ) {
		return skyphusion_ai_worker_refusal( __( 'The reply from Cloudflare to the delete was lost. The Worker is still live. Select Remove the Worker again.', 'skyphusion-ai' ) );
	}
	if ( 'other' === $state ) {
		/* translators: %s: the address of the other site. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'The reply from Cloudflare to the delete was lost. The Worker on this account now serves another site, %s. The plugin cannot tell if the delete worked. The saved record stays.', 'skyphusion-ai' ), $live['address'] ), 'skyphusion_ai_worker_unconfirmed' );
	}
	return skyphusion_ai_worker_refusal( __( 'The reply from Cloudflare to the delete was lost, and the Worker could not be checked. The Worker may be deleted. Select Remove the Worker again.', 'skyphusion-ai' ), 'skyphusion_ai_worker_unconfirmed' );
}

/**
 * Wait some seconds during a removal. A test may set
 * skyphusion_ai_worker_pause.
 *
 * @param int $seconds Seconds.
 * @return void
 */
function skyphusion_ai_worker_pause( $seconds ) {
	if ( isset( $GLOBALS['skyphusion_ai_worker_pause'] ) && is_callable( $GLOBALS['skyphusion_ai_worker_pause'] ) ) {
		call_user_func( $GLOBALS['skyphusion_ai_worker_pause'], $seconds );
		return;
	}
	sleep( $seconds );
}

/**
 * Option name of the flag for a deploy that is not confirmed.
 *
 * @return string
 */
function skyphusion_ai_worker_pending_name() {
	return 'skyphusion_ai_worker_pending';
}

/**
 * Time of a deploy that is not confirmed, or 0.
 *
 * The flag is a warning for the admin. No deploy or removal reads it to decide
 * anything.
 *
 * @return int
 */
function skyphusion_ai_worker_pending() {
	return function_exists( 'get_option' ) ? (int) get_option( skyphusion_ai_worker_pending_name(), 0 ) : 0;
}

/**
 * Save the flag and read it back.
 *
 * @param int $time Unix time of the deploy.
 * @return bool
 */
function skyphusion_ai_worker_mark_pending( $time ) {
	if ( ! function_exists( 'update_option' ) ) {
		return false;
	}
	update_option( skyphusion_ai_worker_pending_name(), (int) $time, false );
	return skyphusion_ai_worker_pending() === (int) $time;
}

/**
 * Delete the flag.
 *
 * @return void
 */
function skyphusion_ai_worker_clear_pending() {
	if ( function_exists( 'delete_option' ) ) {
		delete_option( skyphusion_ai_worker_pending_name() );
	}
}

/**
 * Put the record and the flag back after a try that changed nothing on
 * Cloudflare.
 *
 * @param array<string, mixed> $record  Record from before the try.
 * @param int                  $pending Flag from before the try.
 * @return void
 */
function skyphusion_ai_worker_unmark( array $record, $pending ) {
	if ( array() === $record ) {
		skyphusion_ai_worker_clear_record();
	}
	if ( 0 < $pending ) {
		skyphusion_ai_worker_mark_pending( $pending );
	} else {
		skyphusion_ai_worker_clear_pending();
	}
}

/**
 * API address of the script on one account.
 *
 * @param string $account Account id.
 * @return string
 */
function skyphusion_ai_worker_script_url( $account ) {
	return 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $account ) . '/workers/scripts/' . rawurlencode( skyphusion_ai_worker_script_name() );
}

/**
 * The site key of the live script, from its SITE_URL binding.
 *
 * The text is remote data. Anything but one plain text binding with a plain
 * site address gives no key.
 *
 * @param mixed $bindings Bindings from the script settings.
 * @return string Empty when the script does not say which site it serves.
 */
function skyphusion_ai_worker_live_key( $bindings ) {
	$found = array();
	foreach ( is_array( $bindings ) ? $bindings : array() as $binding ) {
		if ( is_array( $binding ) && isset( $binding['name'] ) && 'SITE_URL' === $binding['name'] ) {
			$found[] = $binding;
		}
	}
	if ( 1 !== count( $found ) || ! isset( $found[0]['type'], $found[0]['text'] ) || 'plain_text' !== $found[0]['type'] || ! is_string( $found[0]['text'] ) ) {
		return '';
	}
	$text = $found[0]['text'];
	// No space, control character, query or fragment.
	if ( 255 < strlen( $text ) || 1 === preg_match( '/[\x00-\x20\x7F?#]|\xC2[\x80-\x9F]/', $text ) ) {
		return '';
	}
	$parts = wp_parse_url( $text );
	if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return '';
	}
	// This plugin writes a web address. Another scheme is not from it.
	if ( ! isset( $parts['scheme'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
		return '';
	}
	return skyphusion_ai_worker_site_key( $text );
}

/**
 * A live address as a message can show it: printable ASCII with no markup.
 *
 * @param string $key Site key of the live script.
 * @return string
 */
function skyphusion_ai_worker_shown_address( $key ) {
	return (string) preg_replace_callback(
		'#[^A-Za-z0-9._~/:\[\]-]#',
		static function ( $found ) {
			return sprintf( '%%%02X', ord( $found[0] ) );
		},
		(string) $key
	);
}

/**
 * Which site the live script serves.
 *
 * The state is missing (no script), same, other or unknown. An error means the
 * script could not be read, which is never the same as no script.
 *
 * @param string $account Account id.
 * @param string $token   API token.
 * @param int    $timeout Seconds to wait for the Cloudflare call.
 * @param int    $error_number Set to the Cloudflare code or the HTTP status of a refused read.
 * @return array{state: string, address: string, scheme: string, index: string}|WP_Error
 */
function skyphusion_ai_worker_live( $account, $token, $timeout = 30, &$error_number = 0 ) {
	$settings = skyphusion_ai_worker_api( 'GET', skyphusion_ai_worker_script_url( $account ) . '/settings', $token, '', 'application/json', $timeout, $error_number );
	if ( is_wp_error( $settings ) ) {
		if ( 'skyphusion_ai_worker_missing' === $settings->get_error_code() ) {
			return array(
				'state'   => 'missing',
				'address' => '',
				'scheme'  => '',
				'index'   => '',
			);
		}
		return $settings;
	}
	$bindings = isset( $settings['result']['bindings'] ) ? $settings['result']['bindings'] : array();
	$theirs   = skyphusion_ai_worker_live_key( $bindings );
	$address  = skyphusion_ai_worker_shown_address( $theirs );
	$state    = 'other';
	if ( '' === $theirs ) {
		$state = 'unknown';
	} elseif ( skyphusion_ai_worker_site_key( skyphusion_ai_worker_site_url() ) === $theirs ) {
		$state = 'same';
	} elseif ( 255 < strlen( $address ) ) {
		// An address that cannot be shown whole cannot be chosen.
		$state = 'unknown';
	}
	// The key has no scheme, because http and https are one site.
	$scheme = '';
	foreach ( 'same' === $state ? $bindings : array() as $binding ) {
		if ( isset( $binding['name'], $binding['text'] ) && 'SITE_URL' === $binding['name'] ) {
			$scheme = strtolower( (string) wp_parse_url( $binding['text'], PHP_URL_SCHEME ) );
		}
	}
	// The index of the live script, only when it has exactly one Vectorize binding.
	$indexes = array();
	foreach ( is_array( $bindings ) ? $bindings : array() as $binding ) {
		if ( isset( $binding['type'] ) && 'vectorize' === $binding['type'] ) {
			$indexes[] = isset( $binding['index_name'] ) && is_string( $binding['index_name'] ) ? $binding['index_name'] : '';
		}
	}
	return array(
		'state'   => $state,
		'address' => 'unknown' === $state ? '' : $address,
		'scheme'  => $scheme,
		'index'   => 1 === count( $indexes ) ? $indexes[0] : '',
	);
}

/**
 * Why this deploy must not upload, or null when it can.
 *
 * A choice to replace covers one address. The live Worker must still serve it.
 *
 * @param array{state: string, address: string} $live    Live state.
 * @param string                                $replace Address the admin chose to replace.
 * @return WP_Error|null
 */
function skyphusion_ai_worker_deploy_stop( array $live, $replace ) {
	if ( 'unknown' === $live['state'] ) {
		return new WP_Error( 'skyphusion_ai_worker_unknown_site', __( 'The Worker on this account does not say which site it serves. It was not replaced. Check it in the Cloudflare dashboard.', 'skyphusion-ai' ) );
	}
	if ( '' !== $replace && 'missing' !== $live['state'] && $live['address'] === $replace ) {
		return null;
	}
	if ( 'other' === $live['state'] ) {
		/* translators: %s: the address of the other site. */
		$message = sprintf( __( 'The Worker on this account serves another site, %s. It was not replaced.', 'skyphusion-ai' ), $live['address'] );
		/* translators: %s: the address of the other site. */
		$message .= ' ' . sprintf( __( 'To replace it, run wp skyphusion-ai worker deploy --replace=\'%s\' or use the settings screen.', 'skyphusion-ai' ), $live['address'] );
		return new WP_Error( 'skyphusion_ai_worker_other_site', $message, $live['address'] );
	}
	if ( '' !== $replace ) {
		return new WP_Error( 'skyphusion_ai_worker_changed', __( 'The Worker on this account is not the one you chose to replace. Nothing was deployed. Deploy the Worker again.', 'skyphusion-ai' ) );
	}
	return null;
}

/**
 * Compare an older record with the current account by its workers.dev name.
 *
 * A record with an address and no account id can belong to another account. A
 * record with an account id, or with no address, has nothing to compare here.
 *
 * @param string $account Current account id.
 * @param string $token   API token.
 * @param int    $timeout Seconds to wait for the Cloudflare call.
 * @return true|WP_Error
 */
function skyphusion_ai_worker_check_address( $account, $token, $timeout = 30 ) {
	$saved = skyphusion_ai_worker_saved();
	if ( '' !== skyphusion_ai_worker_saved_account() || empty( $saved['url'] ) ) {
		return true;
	}
	$name = skyphusion_ai_worker_url_subdomain( skyphusion_ai_worker_url_clean( $saved['url'] ) );
	if ( '' === $name ) {
		/* translators: %s: a Cloudflare account id. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'The saved Worker address is not a workers.dev address of this plugin, so it cannot be compared with Cloudflare account %s. Nothing was changed.', 'skyphusion-ai' ), $account ) );
	}
	$reply = skyphusion_ai_worker_api( 'GET', 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $account ) . '/workers/subdomain', $token, '', 'application/json', $timeout );
	if ( is_wp_error( $reply ) || empty( $reply['result']['subdomain'] ) ) {
		/* translators: %s: a Cloudflare account id. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'The workers.dev name of Cloudflare account %s could not be read, so the saved Worker cannot be matched to it. Nothing was changed.', 'skyphusion-ai' ), $account ) );
	}
	if ( strtolower( (string) $reply['result']['subdomain'] ) !== $name ) {
		/* translators: %s: a Cloudflare account id. */
		return skyphusion_ai_worker_refusal( sprintf( __( 'The saved Worker address does not belong to Cloudflare account %s. Set the account id that deployed it and a token for it. Nothing was changed.', 'skyphusion-ai' ), $account ), 'skyphusion_ai_worker_not_account' );
	}
	return true;
}

/**
 * The success text of a removal. It names the account that was checked.
 *
 * @return string
 */
function skyphusion_ai_worker_removed_text() {
	$credentials = skyphusion_ai_worker_credentials();
	$account     = isset( $credentials['account_id'] ) ? $credentials['account_id'] : '';
	/* translators: %s: a Cloudflare account id. */
	return sprintf( __( 'The Worker is not on Cloudflare account %s now.', 'skyphusion-ai' ), $account );
}

/**
 * The Cloudflare account and token, or an empty array.
 *
 * @return array{account_id: string, token: string}|array{}
 */
function skyphusion_ai_worker_credentials() {
	if ( ! function_exists( 'skyphusion_ai_embed_credentials' ) ) {
		return array();
	}
	$credentials = skyphusion_ai_embed_credentials();
	$account     = isset( $credentials['account_id'] ) ? (string) $credentials['account_id'] : '';
	$token       = isset( $credentials['token'] ) ? (string) $credentials['token'] : '';
	if ( '' === $account || '' === $token ) {
		return array();
	}
	// The bridge stand-in is not a Cloudflare token. It goes on no request.
	if ( function_exists( 'skyphusion_ai_bridge_token_is' ) && skyphusion_ai_bridge_token_is( $token ) ) {
		return array();
	}
	return array(
		'account_id' => $account,
		'token'      => $token,
	);
}

/**
 * Host, port and path of a site address. The scheme is left out, so a move to
 * https does not make the site look like another one.
 *
 * @param string $url Site address.
 * @return string Empty when the address has no scheme or host.
 */
function skyphusion_ai_worker_site_key( $url ) {
	$origin = skyphusion_ai_worker_origin( $url );
	if ( '' === $origin ) {
		$origin = skyphusion_ai_worker_raw_origin( $url );
	}
	if ( '' === $origin ) {
		return '';
	}
	$parts = skyphusion_ai_worker_url_parts( $url );
	$path  = isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';
	return substr( $origin, strpos( $origin, '://' ) + 3 ) . $path;
}

/**
 * The account id the saved Worker was deployed to. Empty for an older record.
 *
 * @return string
 */
function skyphusion_ai_worker_saved_account() {
	$saved = skyphusion_ai_worker_saved();
	return isset( $saved['account_id'] ) ? (string) $saved['account_id'] : '';
}

/**
 * The account of the saved Worker when it is known and is not the account set now.
 *
 * @return string Empty when they match, or the record names no account.
 */
function skyphusion_ai_worker_other_account() {
	$known = skyphusion_ai_worker_saved_account();
	if ( '' === $known || 0 === strcasecmp( $known, (string) skyphusion_ai_embed_credentials()['account_id'] ) ) {
		return '';
	}
	return $known;
}

/**
 * A refusal that also names the way to drop the saved record.
 *
 * @param string $message Why the action did not run.
 * @param string $code    Error code.
 * @return WP_Error
 */
function skyphusion_ai_worker_refusal( $message, $code = 'skyphusion_ai_worker' ) {
	return new WP_Error( $code, $message . ' ' . __( 'If you cannot reach that Worker, or it is already deleted, use Forget this Worker on the settings screen or wp skyphusion-ai worker forget.', 'skyphusion-ai' ) );
}

/**
 * Clear the saved record and read it back.
 *
 * @return bool
 */
function skyphusion_ai_worker_clear_record() {
	if ( function_exists( 'delete_option' ) ) {
		delete_option( skyphusion_ai_worker_option_name() );
	}
	$cleared = array() === skyphusion_ai_worker_saved();
	// The flag stays while a record stays.
	if ( $cleared ) {
		skyphusion_ai_worker_clear_pending();
	}
	return $cleared;
}

/**
 * Clear the saved record after Cloudflare says the Worker is gone.
 *
 * @return true|WP_Error
 */
function skyphusion_ai_worker_removed() {
	if ( ! skyphusion_ai_worker_clear_record() ) {
		return new WP_Error( 'skyphusion_ai_worker', __( 'The Worker was removed, but this site could not clear its record. Remove the Worker again.', 'skyphusion-ai' ) );
	}
	return true;
}

/**
 * The account and address in the saved record.
 *
 * @return string
 */
function skyphusion_ai_worker_record_text() {
	$account = skyphusion_ai_worker_saved_account();
	if ( '' === $account ) {
		$account = __( 'not saved', 'skyphusion-ai' );
	}
	$url = skyphusion_ai_worker_url();
	if ( '' === $url ) {
		$url = __( 'not saved', 'skyphusion-ai' );
	}
	/* translators: 1: a Cloudflare account id. 2: the address of the Worker. */
	return sprintf( __( 'Cloudflare account: %1$s. Address: %2$s.', 'skyphusion-ai' ), $account, $url );
}

/**
 * Drop the saved record without a Cloudflare call.
 *
 * This does not stop a live Worker. It is for an owner who cannot reach the
 * account, or who already deleted the Worker in the dashboard.
 *
 * @return string|WP_Error What was forgotten, and what to do next.
 */
function skyphusion_ai_worker_forget() {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_error();
	}
	if ( ! skyphusion_ai_worker_lock() ) {
		return skyphusion_ai_worker_lock_error();
	}
	try {
		if ( array() === skyphusion_ai_worker_saved() ) {
			return new WP_Error( 'skyphusion_ai_worker', __( 'This site has no saved Worker record.', 'skyphusion-ai' ) );
		}
		// Read before the record is cleared.
		$record = skyphusion_ai_worker_record_text();
		if ( ! skyphusion_ai_worker_clear_record() ) {
			return new WP_Error( 'skyphusion_ai_worker', __( 'This site could not clear the Worker record. Try again.', 'skyphusion-ai' ) );
		}
		return __( 'The saved Worker record is cleared. This does not stop a live Worker.', 'skyphusion-ai' ) . ' ' . $record . ' ' . __( 'If that Worker serves this site, delete it in the Cloudflare dashboard, under Workers and Pages.', 'skyphusion-ai' ) . ' ' . __( 'Before you include private posts, check in the Cloudflare dashboard that the Worker is deleted.', 'skyphusion-ai' );
	} finally {
		WP_Upgrader::release_lock( 'skyphusion_ai_worker_deploy' );
	}
}

/**
 * One removal try while the plugin is deleted. It never stops the delete.
 *
 * The reason is empty when the Worker is removed, and when this site saved no
 * Worker and the try gives no sign of one. A script that is not on the account
 * counts as removed only when the record names that account or its address.
 *
 * @return array{removed: bool, reason: string, account: string, address: string}
 */
function skyphusion_ai_worker_uninstall() {
	$result = array(
		'removed' => false,
		'reason'  => 'error',
		'account' => '',
		'address' => '',
	);
	// A record that cannot be read can name a Worker.
	$known = true;
	try {
		// Read first, because a removal clears the record.
		$record            = skyphusion_ai_worker_saved();
		$known             = array() !== $record || 0 < skyphusion_ai_worker_pending();
		$address           = skyphusion_ai_worker_url();
		$result['address'] = skyphusion_ai_worker_url_shown( $record['url'] ?? '' );
		$account           = skyphusion_ai_worker_saved_account();
		$result['account'] = skyphusion_ai_provider_account_id( '' !== $account ? $account : skyphusion_ai_embed_credentials()['account_id'] );
		if ( array() === skyphusion_ai_worker_credentials() ) {
			$result['reason'] = 'no_credentials';
		} else {
			// A short wait, so that a slow reply does not hold up the delete.
			$found = false;
			$done  = skyphusion_ai_worker_remove( 5, $found );
			if ( is_wp_error( $done ) ) {
				$reasons          = array(
					'skyphusion_ai_embed_site_hold'    => 'hold',
					'skyphusion_ai_worker_busy'        => 'busy',
					'skyphusion_ai_worker_not_account' => 'other_account',
					'skyphusion_ai_worker_not_ours'    => 'other_site',
					'skyphusion_ai_worker_lost'        => 'unreachable',
					'skyphusion_ai_worker_unconfirmed' => 'unconfirmed',
				);
				$result['reason'] = $reasons[ $done->get_error_code() ] ?? 'error';
			} elseif ( ! $found && '' === $account && '' === $address ) {
				// Nothing ties the Worker to the account in the settings (issue #505).
				$result['reason'] = 'not_found';
			} else {
				$result['removed'] = true;
				$result['reason']  = '';
			}
		}
	} catch ( \Throwable $error ) {
		$result['reason'] = 'error';
	}
	if ( ! $known && 'unconfirmed' !== $result['reason'] ) {
		$result['reason'] = '';
	}
	return $result;
}

/**
 * The text for an owner whose Worker can still run after the plugin is deleted.
 *
 * Fixed text, the script name, the account id and the address. The text of an
 * error can hold text from Cloudflare, so it is not used.
 *
 * @param array{removed: bool, reason: string, account: string, address: string} $result Result of skyphusion_ai_worker_uninstall().
 * @return string Empty when there is nothing to say.
 */
function skyphusion_ai_worker_left_text( array $result ) {
	$reasons = array(
		'no_credentials' => __( 'Uninstall had no account id or no API token that it can use, so it did not ask Cloudflare.', 'skyphusion-ai' ),
		'hold'           => __( 'The site is on hold, because its address changed or it is a copy. The Worker can belong to the original site.', 'skyphusion-ai' ),
		'busy'           => __( 'A deploy or a removal was running, or the lock could not be taken.', 'skyphusion-ai' ),
		'other_account'  => __( 'The Cloudflare account in the settings is not the account of the saved Worker.', 'skyphusion-ai' ),
		'other_site'     => __( 'The Worker on the account serves another site, or does not say which site it serves.', 'skyphusion-ai' ),
		'unreachable'    => __( 'The plugin could not read the Worker on the Cloudflare account.', 'skyphusion-ai' ),
		'unconfirmed'    => __( 'The reply from Cloudflare did not confirm the delete. The Worker may be deleted.', 'skyphusion-ai' ),
		'not_found'      => __( 'The Worker is not on this Cloudflare account. The site did not save the account of its last deploy, so the Worker can be on another account.', 'skyphusion-ai' ),
		'error'          => __( 'Cloudflare refused a request, or the removal ended with an error.', 'skyphusion-ai' ),
	);
	if ( ! isset( $reasons[ $result['reason'] ] ) ) {
		return '';
	}
	/* translators: %s: the name of the Worker script. */
	$text  = sprintf( __( 'Skyphusion AI: the removal of the Worker %s is not confirmed. It can still be running.', 'skyphusion-ai' ), skyphusion_ai_worker_script_name() );
	$text .= ' ' . $reasons[ $result['reason'] ] . ' ';
	$saved = __( 'not saved', 'skyphusion-ai' );
	/* translators: 1: a Cloudflare account id. 2: the address of the Worker. */
	$text .= sprintf( __( 'Cloudflare account: %1$s. Address: %2$s.', 'skyphusion-ai' ), '' === $result['account'] ? $saved : $result['account'], '' === $result['address'] ? $saved : $result['address'] );
	return $text . ' ' . __( 'Look for it under Workers and Pages in the Cloudflare dashboard. Check which site it serves before you delete it.', 'skyphusion-ai' );
}

/**
 * Say on the Plugins screen that a Worker can outlive the plugin.
 *
 * It reads only the record and the flag of this site. The Network Admin is a screen of
 * the main site, but the Worker can be on another site. So there it always shows, and it
 * reads no record (issue #506). It sends no request and it names no account and no other site.
 *
 * @return void
 */
function skyphusion_ai_worker_plugin_row() {
	if ( ! current_user_can( 'activate_plugins' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! is_network_admin() && array() === skyphusion_ai_worker_saved() && 0 === skyphusion_ai_worker_pending() ) {
		return;
	}
	$table   = isset( $GLOBALS['wp_list_table'] ) ? $GLOBALS['wp_list_table'] : null;
	$columns = is_object( $table ) && method_exists( $table, 'get_column_count' ) ? (int) $table->get_column_count() : 4;
	echo '<tr class="plugin-update-tr active"><td colspan="' . esc_attr( (string) $columns ) . '" class="plugin-update colspanchange">';
	echo '<div class="notice inline notice-warning notice-alt"><p>';
	echo esc_html__( 'The assistant Worker can stay on your Cloudflare account after you delete this plugin. Before you deactivate and delete the plugin, open Settings, then Skyphusion AI, and select Remove the Worker.', 'skyphusion-ai' );
	if ( is_multisite() ) {
		echo ' ' . esc_html__( 'On a network, do this on each site that has a Worker.', 'skyphusion-ai' );
	}
	echo '</p></div></td></tr>';
}
if ( defined( 'SKYPHUSION_AI_FILE' ) && function_exists( 'plugin_basename' ) ) {
	add_action( 'after_plugin_row_' . plugin_basename( SKYPHUSION_AI_FILE ), 'skyphusion_ai_worker_plugin_row' );
}

/**
 * Shared secret for the hourly call. Empty until a deploy saves one.
 *
 * @return string
 */
function skyphusion_ai_worker_secret() {
	$stored = array();
	if ( function_exists( 'get_option' ) ) {
		$stored = get_option( skyphusion_ai_worker_option_name(), array() );
	}
	if ( ! is_array( $stored ) || ! isset( $stored['secret'] ) ) {
		return '';
	}
	$secret = (string) $stored['secret'];
	if ( ! preg_match( '/^[a-f0-9]{32}$/', $secret ) ) {
		return '';
	}
	return $secret;
}

/**
 * Save the deploy record and read it back.
 *
 * The result of update_option() is not enough: it is false for a failed write
 * and for a value that did not change.
 *
 * @param array<string, mixed> $record Values to keep.
 * @return bool False when the stored record is not this one.
 */
function skyphusion_ai_worker_save( array $record ) {
	if ( ! function_exists( 'update_option' ) || ! function_exists( 'get_option' ) ) {
		return false;
	}
	update_option( skyphusion_ai_worker_option_name(), $record, false );
	$stored = get_option( skyphusion_ai_worker_option_name(), array() );
	if ( ! is_array( $stored ) ) {
		return false;
	}
	foreach ( $record as $key => $value ) {
		if ( ! array_key_exists( $key, $stored ) || $stored[ $key ] !== $value ) {
			return false;
		}
	}
	return true;
}

/**
 * The error for a record that did not save.
 *
 * @return WP_Error
 */
function skyphusion_ai_worker_save_error() {
	return new WP_Error( 'skyphusion_ai_worker', __( 'The Worker was uploaded, but this site could not save the result. Deploy the Worker again.', 'skyphusion-ai' ) );
}

/**
 * True when the header matches the saved secret.
 *
 * @param string $given Header value.
 * @return bool
 */
function skyphusion_ai_worker_secret_matches( $given ) {
	$stored = skyphusion_ai_worker_secret();
	$given  = trim( (string) $given );
	if ( '' === $stored || '' === $given ) {
		return false;
	}
	return hash_equals( $stored, $given );
}

/**
 * Cut a search text to the Worker question limit.
 *
 * The Worker counts JavaScript string length, where a character outside the
 * basic plane counts as two.
 *
 * @param string $question Search text.
 * @return string
 */
function skyphusion_ai_worker_question( $question ) {
	$chars = preg_split( '//u', trim( (string) $question ), -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $chars ) ) {
		return '';
	}
	$kept  = '';
	$units = 0;
	foreach ( $chars as $char ) {
		$units += ( 4 === strlen( $char ) ) ? 2 : 1;
		if ( 500 < $units ) {
			break;
		}
		$kept .= $char;
	}
	return $kept;
}

/**
 * Ask the Worker for pages. One request. No generated answer.
 *
 * The Worker serves this call only with the site secret.
 *
 * @param string $question Search text.
 * @return array<int, array{title: string, url: string}>|array{state: string}
 */
function skyphusion_ai_worker_retrieve( $question ) {
	$url = skyphusion_ai_worker_url();
	if ( '' === $url || ! function_exists( 'wp_remote_post' ) ) {
		return array( 'state' => 'blocked' );
	}
	$response = wp_remote_post(
		$url,
		array(
			'timeout'     => 20,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type'        => 'application/json',
				'x-skyphusion-worker' => skyphusion_ai_worker_secret(),
			),
			'body'        => wp_json_encode(
				array(
					'action'   => 'retrieve',
					'question' => skyphusion_ai_worker_question( $question ),
				)
			),
		)
	);
	if ( is_wp_error( $response ) ) {
		return array( 'state' => 'blocked' );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( $status < 200 || $status >= 300 ) {
		return array( 'state' => 'blocked' );
	}
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $decoded ) || ! isset( $decoded['pages'] ) || ! is_array( $decoded['pages'] ) ) {
		return array( 'state' => 'blocked' );
	}
	$rows = array();
	foreach ( $decoded['pages'] as $page ) {
		if ( ! is_array( $page ) ) {
			continue;
		}
		$rows[] = array(
			'title' => isset( $page['title'] ) ? (string) $page['title'] : '',
			'url'   => isset( $page['url'] ) ? (string) $page['url'] : '',
		);
	}
	return $rows;
}

/**
 * Next empty text for the Worker. This function does not call the model.
 *
 * @return array<string, mixed>
 */
function skyphusion_ai_worker_backfill_offer() {
	if ( ! function_exists( 'skyphusion_ai_backfill_config' ) || ! function_exists( 'skyphusion_ai_backfill_candidates' ) ) {
		return array( 'state' => 'stop' );
	}
	$config = skyphusion_ai_backfill_config();
	if ( empty( $config['enabled'] ) ) {
		return array( 'state' => 'stop' );
	}
	if ( function_exists( 'skyphusion_ai_backfill_blocked' ) && skyphusion_ai_backfill_blocked( $config ) ) {
		return array( 'state' => 'stop' );
	}
	if ( function_exists( 'skyphusion_ai_neuron_refusal' ) && is_wp_error( skyphusion_ai_neuron_refusal() ) ) {
		return array( 'state' => 'stop' );
	}
	$seo = function_exists( 'skyphusion_ai_backfill_seo_plugin' ) ? skyphusion_ai_backfill_seo_plugin() : '';
	foreach ( skyphusion_ai_backfill_candidates() as $candidate ) {
		if ( ! is_array( $candidate ) ) {
			continue;
		}
		$post_id = isset( $candidate['post_id'] ) ? (int) $candidate['post_id'] : 0;
		$kind    = ( isset( $candidate['kind'] ) && 'alt' === $candidate['kind'] ) ? 'alt' : 'description';
		if ( 1 > $post_id || ! function_exists( 'skyphusion_ai_backfill_current' ) ) {
			continue;
		}
		$current = skyphusion_ai_backfill_current( $post_id, $kind, $seo );
		if ( null === $current || '' !== $current ) {
			continue;
		}
		$title = isset( $candidate['title'] ) ? (string) $candidate['title'] : '';
		$page  = '';
		if ( 'description' === $kind && function_exists( 'skyphusion_ai_backfill_plain' ) ) {
			$raw  = isset( $candidate['content'] ) ? (string) $candidate['content'] : ( function_exists( 'skyphusion_ai_backfill_page_text' ) ? skyphusion_ai_backfill_page_text( $post_id ) : '' );
			$page = skyphusion_ai_backfill_plain( $raw );
			if ( function_exists( 'skyphusion_ai_backfill_plain_length' ) && function_exists( 'skyphusion_ai_backfill_content_floor' ) ) {
				if ( skyphusion_ai_backfill_plain_length( $page ) < skyphusion_ai_backfill_content_floor() ) {
					continue;
				}
			}
		}
		$prompt = '';
		$model  = '';
		if ( 'alt' === $kind && function_exists( 'skyphusion_ai_backfill_alt_prompt' ) ) {
			$prompt = skyphusion_ai_backfill_alt_prompt( $title );
			$model  = function_exists( 'skyphusion_ai_backfill_vision_model' ) ? skyphusion_ai_backfill_vision_model() : '';
		} elseif ( function_exists( 'skyphusion_ai_backfill_prompt' ) ) {
			$prompt = skyphusion_ai_backfill_prompt( $kind, $title, $page );
			$model  = function_exists( 'skyphusion_ai_backfill_model' ) ? skyphusion_ai_backfill_model() : '';
		}
		if ( '' === $prompt ) {
			continue;
		}
		return array(
			'state'   => 'ready',
			'post_id' => $post_id,
			'kind'    => $kind,
			'prompt'  => $prompt,
			'model'   => $model,
		);
	}
	return array( 'state' => 'stop' );
}

/**
 * Store text from the Worker. This function does not call the model.
 *
 * @param int    $post_id Post id.
 * @param string $kind    alt or description.
 * @param string $text    Text from the Worker.
 * @return bool
 */
function skyphusion_ai_worker_backfill_keep( $post_id, $kind, $text ) {
	if ( ! function_exists( 'skyphusion_ai_backfill_write' ) || ! function_exists( 'skyphusion_ai_backfill_seo_plugin' ) ) {
		return false;
	}
	$kind = ( 'alt' === $kind ) ? 'alt' : 'description';
	return skyphusion_ai_backfill_write( (int) $post_id, $kind, skyphusion_ai_backfill_seo_plugin(), (string) $text );
}

/**
 * REST permission. The header must match the saved secret.
 *
 * @param WP_REST_Request $request Request.
 * @return bool
 */
function skyphusion_ai_worker_backfill_permission( $request ) {
	$header = '';
	if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
		$header = (string) $request->get_header( 'x-skyphusion-worker' );
	}
	return skyphusion_ai_worker_secret_matches( $header );
}

/**
 * REST: next empty text.
 *
 * @return array<string, mixed>
 */
function skyphusion_ai_worker_backfill_next_route() {
	return skyphusion_ai_worker_backfill_offer();
}

/**
 * REST: store the Worker text.
 *
 * @param WP_REST_Request $request Request.
 * @return array{state: string}
 */
function skyphusion_ai_worker_backfill_save_route( $request ) {
	$post_id = 0;
	$kind    = 'description';
	$text    = '';
	if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$kind    = (string) $request->get_param( 'kind' );
		$text    = (string) $request->get_param( 'text' );
	}
	$kept = skyphusion_ai_worker_backfill_keep( $post_id, $kind, $text );
	return array( 'state' => $kept ? 'saved' : 'stop' );
}

/**
 * Register the two routes the Worker calls.
 *
 * @return void
 */
function skyphusion_ai_worker_rest_boot() {
	if ( ! function_exists( 'register_rest_route' ) ) {
		return;
	}
	register_rest_route(
		'skyphusion-ai/v1',
		'/backfill-next',
		array(
			'methods'             => 'POST',
			'callback'            => 'skyphusion_ai_worker_backfill_next_route',
			'permission_callback' => 'skyphusion_ai_worker_backfill_permission',
		)
	);
	register_rest_route(
		'skyphusion-ai/v1',
		'/backfill-save',
		array(
			'methods'             => 'POST',
			'callback'            => 'skyphusion_ai_worker_backfill_save_route',
			'permission_callback' => 'skyphusion_ai_worker_backfill_permission',
		)
	);
}

add_action( 'rest_api_init', 'skyphusion_ai_worker_rest_boot' );

/**
 * WP-CLI deploy. Same function as the settings button.
 *
 * Only --replace with the address from the refusal replaces the Worker of
 * another site. A bare flag has no value and does not count.
 *
 * @param array<int, string>   $args       Not used.
 * @param array<string, mixed> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_worker_cli_deploy( $args = array(), $assoc_args = array() ) {
	unset( $args );
	if ( class_exists( 'WP_CLI' ) && skyphusion_ai_embed_hold_cli_stops() ) {
		return;
	}
	$replace = isset( $assoc_args['replace'] ) && is_string( $assoc_args['replace'] ) ? $assoc_args['replace'] : '';
	$result  = skyphusion_ai_worker_deploy( $replace );
	if ( is_wp_error( $result ) ) {
		if ( class_exists( 'WP_CLI' ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		return;
	}
	if ( class_exists( 'WP_CLI' ) ) {
		WP_CLI::success( trim( $result['url'] . ' ' . $result['note'] ) );
		$missing = skyphusion_ai_worker_not_applied_text();
		if ( '' !== $missing ) {
			WP_CLI::warning( $missing );
		}
	}
}

/**
 * WP-CLI removal. Same function as the settings button.
 *
 * @return void
 */
function skyphusion_ai_worker_cli_remove() {
	if ( class_exists( 'WP_CLI' ) && skyphusion_ai_embed_hold_cli_stops() ) {
		return;
	}
	$result = skyphusion_ai_worker_remove();
	if ( ! class_exists( 'WP_CLI' ) ) {
		return;
	}
	if ( is_wp_error( $result ) ) {
		WP_CLI::error( $result->get_error_message() );
		return;
	}
	WP_CLI::success( skyphusion_ai_worker_removed_text() );
}

/**
 * WP-CLI forget. Same function as the settings button.
 *
 * @return void
 */
function skyphusion_ai_worker_cli_forget() {
	if ( class_exists( 'WP_CLI' ) && skyphusion_ai_embed_hold_cli_stops() ) {
		return;
	}
	$result = skyphusion_ai_worker_forget();
	if ( ! class_exists( 'WP_CLI' ) ) {
		return;
	}
	if ( is_wp_error( $result ) ) {
		WP_CLI::error( $result->get_error_message() );
		return;
	}
	WP_CLI::success( $result );
}

/**
 * Transient for the result of the last Worker button press.
 *
 * @return string
 */
function skyphusion_ai_worker_notice_key() {
	$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	return 'skyphusion_ai_worker_notice_' . $user;
}

/**
 * Print the result of the last Worker button press, once.
 *
 * @return void
 */
function skyphusion_ai_worker_render_notice() {
	if ( ! function_exists( 'get_transient' ) || ! function_exists( 'esc_attr' ) ) {
		return;
	}
	$notice = get_transient( skyphusion_ai_worker_notice_key() );
	if ( ! is_array( $notice ) || ! ( isset( $notice['message'] ) || isset( $notice['other_site'] ) ) ) {
		return;
	}
	if ( function_exists( 'delete_transient' ) ) {
		delete_transient( skyphusion_ai_worker_notice_key() );
	}
	if ( isset( $notice['other_site'] ) ) {
		skyphusion_ai_worker_render_replace( (string) $notice['other_site'] );
		return;
	}
	$class = ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error';
	echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( (string) $notice['message'] ) . '</p></div>';
}

/**
 * True when this user can replace the Worker of another site. On a multisite
 * network that site can be another site of the network.
 *
 * @return bool
 */
function skyphusion_ai_worker_can_replace() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	return ! function_exists( 'is_multisite' ) || ! is_multisite() || current_user_can( 'manage_network_options' );
}

/**
 * Keep an address only in the form that a refusal shows.
 *
 * @param mixed $address Raw value.
 * @return string Empty for any other form.
 */
function skyphusion_ai_worker_address_clean( $address ) {
	return is_string( $address ) && 1 === preg_match( '#\A[A-Za-z0-9._~/:\[\]%-]{1,255}\z#', $address ) ? $address : '';
}

/**
 * Nonce action for one choice. A nonce for one site does not fit another.
 *
 * @param string $address Address of the other site.
 * @return string
 */
function skyphusion_ai_worker_replace_action( $address ) {
	return 'skyphusion_ai_worker_replace_' . hash( 'sha256', $address );
}

/**
 * Print the stop for another site's Worker, with the choice to replace it.
 *
 * @param string $address Address of the other site.
 * @return void
 */
function skyphusion_ai_worker_render_replace( $address ) {
	$address = skyphusion_ai_worker_address_clean( $address );
	if ( '' === $address ) {
		return;
	}
	/* translators: %s: the address of the other site. */
	$stop = sprintf( __( 'The Worker on this account serves another site, %s. It was not replaced.', 'skyphusion-ai' ), $address );
	echo '<div class="notice notice-error"><p>' . esc_html( $stop ) . '</p></div>';
	echo '<p>' . esc_html__( 'Two sites on one Cloudflare account use the same Worker name. If you replace that Worker, the chat on that site stops. Replace it when this site changed its address, or when that site must not use the Worker now.', 'skyphusion-ai' ) . '</p>';
	if ( ! skyphusion_ai_worker_can_replace() ) {
		echo '<p>' . esc_html__( 'Only a network administrator can replace it.', 'skyphusion-ai' ) . '</p>';
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_worker_replace" />';
	echo '<input type="hidden" name="skyphusion_ai_worker_replace" value="' . esc_attr( $address ) . '" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( skyphusion_ai_worker_replace_action( $address ) );
	}
	/* translators: %s: the address of the other site. */
	echo '<button type="submit">' . esc_html( sprintf( __( 'Replace the Worker of %s', 'skyphusion-ai' ), $address ) ) . '</button>';
	echo '</form>';
}

/**
 * The settings in use on this site that the assistant Worker does not apply.
 *
 * The list names each setting. It never holds a value.
 *
 * @return array<int, string> Translated labels.
 */
function skyphusion_ai_worker_not_applied() {
	if ( ! function_exists( 'skyphusion_ai_assistant_config' ) ) {
		return array();
	}
	$config = skyphusion_ai_assistant_config();
	$labels = array();
	if ( ! empty( $config['blocked'] ) ) {
		$labels[] = __( 'Blocked topics', 'skyphusion-ai' );
	}
	if ( ! empty( $config['safety'] ) ) {
		$labels[] = __( 'Check the question before answering', 'skyphusion-ai' );
	}
	if ( '' !== trim( (string) ( $config['rules'] ?? '' ) ) ) {
		$labels[] = __( 'Extra instructions', 'skyphusion-ai' );
	}
	if ( function_exists( 'skyphusion_ai_assistant_turnstile_required' ) && skyphusion_ai_assistant_turnstile_required( $config ) ) {
		$labels[] = __( 'Turnstile', 'skyphusion-ai' );
	}
	$labels[] = __( 'Daily neuron budget', 'skyphusion-ai' );
	$cap      = function_exists( 'skyphusion_ai_tool_cap' ) ? skyphusion_ai_tool_cap( 'assistant' ) : 0;
	if ( 0 < (int) ( $config['limit'] ?? 0 ) || 0 < $cap ) {
		$labels[] = __( 'Daily assistant limit', 'skyphusion-ai' );
	}
	if ( function_exists( 'skyphusion_ai_prompt_overrides' ) && function_exists( 'skyphusion_ai_prompt_definitions' ) ) {
		$saved    = skyphusion_ai_prompt_overrides();
		$defaults = skyphusion_ai_prompt_definitions();
		if ( isset( $saved['assistant'], $defaults['assistant']['default'] ) && $saved['assistant'] !== $defaults['assistant']['default'] ) {
			$labels[] = __( 'Saved assistant prompt', 'skyphusion-ai' );
		}
	}
	if ( ! empty( $config['save'] ) ) {
		$labels[] = __( 'Save chats', 'skyphusion-ai' );
	}
	return $labels;
}

/**
 * The warning about the settings that the Worker does not apply.
 *
 * A Worker that the site uses now has another text than a Worker that it does
 * not use, or a Worker that is not deployed.
 *
 * @return string Empty when there is no such setting.
 */
function skyphusion_ai_worker_not_applied_text() {
	$labels = skyphusion_ai_worker_not_applied();
	if ( array() === $labels ) {
		return '';
	}
	if ( '' !== skyphusion_ai_worker_current_url() ) {
		/* translators: %s: a list of setting names, separated by commas. */
		$text = __( 'The Worker does not apply these settings of this site: %s. To apply them, remove the Worker. Then the assistant runs on the site.', 'skyphusion-ai' );
	} else {
		/* translators: %s: a list of setting names, separated by commas. */
		$text = __( 'A deployed Worker does not apply these settings of this site: %s. The assistant on the site applies them.', 'skyphusion-ai' );
	}
	return sprintf( $text, implode( ', ', $labels ) );
}

/**
 * Print the deploy and removal controls.
 *
 * @return void
 */
function skyphusion_ai_worker_render() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! function_exists( 'esc_html' ) ) {
		return;
	}
	$url = skyphusion_ai_worker_url();
	echo '<hr />';
	echo '<h2>' . esc_html__( 'Assistant Worker', 'skyphusion-ai' ) . '</h2>';
	skyphusion_ai_worker_render_notice();
	echo '<p>' . esc_html__( 'Deploy the assistant onto your Cloudflare account. A blank address keeps the PHP call. The page does not show the token.', 'skyphusion-ai' ) . '</p>';
	$http = skyphusion_ai_worker_http_warning();
	if ( '' !== $http ) {
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $http ) . '</p></div>';
	}
	$pending = skyphusion_ai_worker_pending();
	// A record with no address is from a deploy that did not finish.
	$unconfirmed = 0 < $pending || ( '' === $url && array() !== skyphusion_ai_worker_saved() );
	if ( $unconfirmed ) {
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A deploy was not confirmed. A Worker may be live on your Cloudflare account. Select Deploy the Worker to deploy again, or Remove the Worker.', 'skyphusion-ai' );
		// A damaged value gives no date. A day ahead allows for a wrong clock.
		if ( 1577836800 <= $pending && time() + 86400 >= $pending ) {
			/* translators: %s: a date and a time. */
			echo ' ' . esc_html( sprintf( __( 'Last try: %s UTC.', 'skyphusion-ai' ), gmdate( 'Y-m-d H:i', $pending ) ) );
		}
		echo '</p></div>';
	}
	if ( '' === $url ) {
		if ( ! $unconfirmed ) {
			echo '<p>' . esc_html__( 'Not deployed.', 'skyphusion-ai' ) . '</p>';
		}
	} else {
		echo '<p>' . esc_html( $url ) . '</p>';
		$stale = skyphusion_ai_worker_stale_text();
		if ( '' !== $stale ) {
			echo '<p>' . esc_html( $stale ) . '</p>';
		}
	}
	// A deploy needs a public assistant. A saved Worker answers whatever the audience is.
	$missing = '';
	if ( '' !== $url || ( function_exists( 'skyphusion_ai_embed_assistant_public' ) && skyphusion_ai_embed_assistant_public() ) ) {
		$missing = skyphusion_ai_worker_not_applied_text();
	}
	if ( '' !== $missing ) {
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $missing ) . '</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_worker_deploy" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_worker_deploy' );
	}
	echo '<button type="submit">' . esc_html__( 'Deploy the Worker', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
	echo '<p>' . esc_html__( 'The same deploy runs as wp skyphusion-ai worker deploy.', 'skyphusion-ai' ) . '</p>';
	// An older reset could clear the record and leave the Worker live, so
	// credentials alone are enough to offer the removal.
	if ( array() === skyphusion_ai_worker_saved() && array() === skyphusion_ai_worker_credentials() ) {
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_worker_remove" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_worker_remove' );
	}
	echo '<button type="submit">' . esc_html__( 'Remove the Worker', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
	echo '<p>' . esc_html__( 'The same removal runs as wp skyphusion-ai worker remove.', 'skyphusion-ai' ) . '</p>';
	$first = __( 'Remove the Worker before you delete the plugin. It can keep running after the plugin is gone.', 'skyphusion-ai' );
	if ( function_exists( 'is_multisite' ) && is_multisite() ) {
		$first .= ' ' . __( 'On a network, do this on each site that has a Worker.', 'skyphusion-ai' );
	}
	echo '<p>' . esc_html( $first ) . '</p>';
	skyphusion_ai_worker_render_forget();
}

/**
 * Print the control that drops the saved record.
 *
 * @return void
 */
function skyphusion_ai_worker_render_forget() {
	if ( array() === skyphusion_ai_worker_saved() ) {
		return;
	}
	echo '<h3>' . esc_html__( 'Forget this Worker', 'skyphusion-ai' ) . '</h3>';
	echo '<p>' . esc_html__( 'Use this only when you cannot reach the account, the Worker is already deleted, or another site replaced it. It clears the saved record on this site. It does not stop a live Worker.', 'skyphusion-ai' ) . '</p>';
	echo '<p>' . esc_html__( 'Before you include private posts, check in the Cloudflare dashboard that the Worker is deleted.', 'skyphusion-ai' ) . '</p>';
	echo '<p>' . esc_html( skyphusion_ai_worker_record_text() ) . '</p>';
	echo '<p>' . esc_html__( 'If that Worker serves this site, delete it in the Cloudflare dashboard, under Workers and Pages.', 'skyphusion-ai' ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_worker_forget" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_worker_forget' );
	}
	echo '<p><label><input type="checkbox" name="skyphusion_ai_worker_forget_confirm" value="1" required /> ';
	echo esc_html__( 'Clear the record. I know that a live Worker keeps running.', 'skyphusion-ai' ) . '</label></p>';
	echo '<button type="submit">' . esc_html__( 'Forget this Worker', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
}

/**
 * Settings button. Same forget as WP-CLI, after the admin confirms it.
 *
 * @return void
 */
function skyphusion_ai_worker_handle_forget() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( function_exists( 'check_admin_referer' ) ) {
		check_admin_referer( 'skyphusion_ai_worker_forget' );
	}
	$confirmed = isset( $_POST['skyphusion_ai_worker_forget_confirm'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer ran above.
		&& '1' === sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_worker_forget_confirm'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer ran above.
	if ( ! $confirmed ) {
		$notice = array(
			'ok'      => false,
			'message' => __( 'The Worker record was not cleared. Tick the box first.', 'skyphusion-ai' ),
		);
	} else {
		$result = skyphusion_ai_worker_forget();
		$notice = array(
			'ok'      => ! is_wp_error( $result ),
			'message' => is_wp_error( $result ) ? $result->get_error_message() : $result,
		);
	}
	if ( function_exists( 'set_transient' ) ) {
		set_transient( skyphusion_ai_worker_notice_key(), $notice, 60 );
	}
	if ( function_exists( 'wp_safe_redirect' ) ) {
		wp_safe_redirect( admin_url( 'options-general.php?page=cloudflare-ai-search' ) );
		exit;
	}
}

/**
 * Settings button. Same deploy as WP-CLI.
 *
 * @return void
 */
function skyphusion_ai_worker_handle_deploy() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( function_exists( 'check_admin_referer' ) ) {
		check_admin_referer( 'skyphusion_ai_worker_deploy' );
	}
	skyphusion_ai_worker_deploy_answer( skyphusion_ai_worker_deploy() );
}

/**
 * Settings button for the choice to replace another site's Worker.
 *
 * @return void
 */
function skyphusion_ai_worker_handle_replace() {
	if ( ! skyphusion_ai_worker_can_replace() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The nonce action holds this value and is checked next. The clean function allows one form only; sanitize_text_field() would drop the percent codes.
	$address = isset( $_POST['skyphusion_ai_worker_replace'] ) ? skyphusion_ai_worker_address_clean( wp_unslash( $_POST['skyphusion_ai_worker_replace'] ) ) : '';
	if ( function_exists( 'check_admin_referer' ) ) {
		check_admin_referer( skyphusion_ai_worker_replace_action( $address ) );
	}
	if ( '' === $address ) {
		return;
	}
	skyphusion_ai_worker_deploy_answer( skyphusion_ai_worker_deploy( $address ) );
}

/**
 * Save the result of a deploy for the settings screen and go back to it.
 *
 * @param array<string, mixed>|WP_Error $result Deploy result.
 * @return void
 */
function skyphusion_ai_worker_deploy_answer( $result ) {
	if ( is_wp_error( $result ) && 'skyphusion_ai_worker_other_site' === $result->get_error_code() ) {
		// The address only. The screen builds its text, and no choice is saved.
		$notice = array( 'other_site' => (string) $result->get_error_data() );
	} elseif ( is_wp_error( $result ) ) {
		$notice = array(
			'ok'      => false,
			/* translators: %s: the reason the deploy failed. */
			'message' => sprintf( __( 'The Worker deploy failed. %s', 'skyphusion-ai' ), $result->get_error_message() ),
		);
	} else {
		$notice = array(
			'ok'      => true,
			'message' => trim( __( 'The Worker is deployed.', 'skyphusion-ai' ) . ' ' . $result['note'] ),
		);
	}
	if ( function_exists( 'set_transient' ) ) {
		set_transient( skyphusion_ai_worker_notice_key(), $notice, 60 );
	}
	if ( function_exists( 'wp_safe_redirect' ) ) {
		wp_safe_redirect( admin_url( 'options-general.php?page=cloudflare-ai-search' ) );
		exit;
	}
}

/**
 * Settings button. Same removal as WP-CLI.
 *
 * @return void
 */
function skyphusion_ai_worker_handle_remove() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( function_exists( 'check_admin_referer' ) ) {
		check_admin_referer( 'skyphusion_ai_worker_remove' );
	}
	$result = skyphusion_ai_worker_remove();
	if ( is_wp_error( $result ) && 'skyphusion_ai_worker_unconfirmed' === $result->get_error_code() ) {
		// The Worker may be deleted, so the notice must not say that it was not.
		$notice = array(
			'ok'      => false,
			'message' => $result->get_error_message(),
		);
	} elseif ( is_wp_error( $result ) ) {
		$notice = array(
			'ok'      => false,
			/* translators: %s: the reason the removal failed. */
			'message' => sprintf( __( 'The Worker was not removed. %s', 'skyphusion-ai' ), $result->get_error_message() ),
		);
	} else {
		$notice = array(
			'ok'      => true,
			'message' => skyphusion_ai_worker_removed_text(),
		);
	}
	if ( function_exists( 'set_transient' ) ) {
		set_transient( skyphusion_ai_worker_notice_key(), $notice, 60 );
	}
	if ( function_exists( 'wp_safe_redirect' ) ) {
		wp_safe_redirect( admin_url( 'options-general.php?page=cloudflare-ai-search' ) );
		exit;
	}
}

/**
 * Edge form. The browser calls the Worker. PHP is not on that request.
 *
 * @param string $url   Worker URL.
 * @param string $model Not printed. The Worker uses the deployed model.
 * @return string
 */
function skyphusion_ai_worker_edge_html( $url, $model ) {
	unset( $model );
	$keep = 10;
	if ( function_exists( 'skyphusion_ai_assistant_config' ) ) {
		$config = skyphusion_ai_assistant_config();
		if ( isset( $config['turns'] ) ) {
			$keep = (int) $config['turns'];
		}
	}
	if ( 0 > $keep ) {
		$keep = 0;
	}
	if ( 10 < $keep ) {
		$keep = 10;
	}
	// The browser script sends the question to the Worker. Without the script
	// the form must send nothing: the input has no name, and the method keeps
	// the page address as it is.
	$html  = '<form class="skyphusion-ai-assistant-edge" method="post" data-worker="' . esc_url( $url ) . '" data-keep="' . esc_attr( (string) $keep ) . '" data-site="' . esc_attr( skyphusion_ai_embed_site_key() ) . '">';
	$html .= '<div class="skyphusion-ai-assistant-transcript"></div>';
	$html .= '<p><label>' . esc_html__( 'Ask this site', 'skyphusion-ai' ) . ' ';
	$html .= '<input type="text" value="" maxlength="500" /></label></p>';
	$html .= '<button type="submit">' . esc_html__( 'Ask', 'skyphusion-ai' ) . '</button>';
	$html .= '<pre class="skyphusion-ai-assistant-stream"></pre>';
	$html .= '</form>';
	skyphusion_ai_worker_edge_enqueue();
	return $html;
}

/**
 * Load the browser script for the edge form.
 *
 * The script is assets/js/assistant-edge.js. It loads in the footer, after
 * the form. The transcript stays on the page. The request sends the turns to
 * the Worker. The Worker summarizes a chat longer than ten turns. The script
 * does not store the chat and does not read an IP address. The Worker does
 * read the visitor IP address on each chat request. It gives that address
 * (for IPv6, its first 64 bits) to Cloudflare Workers rate limiting on the
 * site owner's account, as a counter key for 60 seconds. It does not write
 * the address to storage or to a log.
 *
 * @return void
 */
function skyphusion_ai_worker_edge_enqueue() {
	if ( ! function_exists( 'wp_enqueue_script' ) || ! function_exists( 'plugins_url' ) ) {
		return;
	}
	wp_enqueue_script(
		'skyphusion-ai-assistant-edge',
		plugins_url( 'assets/js/assistant-edge.js', SKYPHUSION_AI_FILE ),
		array(),
		SKYPHUSION_AI_VERSION,
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	WP_CLI::add_command( 'skyphusion-ai worker deploy', 'skyphusion_ai_worker_cli_deploy' );
	WP_CLI::add_command( 'skyphusion-ai worker remove', 'skyphusion_ai_worker_cli_remove' );
	WP_CLI::add_command( 'skyphusion-ai worker forget', 'skyphusion_ai_worker_cli_forget' );
}

add_action( 'admin_post_skyphusion_ai_worker_deploy', 'skyphusion_ai_worker_handle_deploy' );
add_action( 'admin_post_skyphusion_ai_worker_replace', 'skyphusion_ai_worker_handle_replace' );
add_action( 'admin_post_skyphusion_ai_worker_remove', 'skyphusion_ai_worker_handle_remove' );
add_action( 'admin_post_skyphusion_ai_worker_forget', 'skyphusion_ai_worker_handle_forget' );
