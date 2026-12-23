<?php
/**
 * The known-product check on the settings screen. Issue #258.
 *
 * Loaded by tests/endpoint-test.php after lead-guard-test.php, which defines
 * the WordPress stand-ins (transport, bodies, status, capability map). The
 * transport is the only stub. The check and the admin handler run real code.
 */

$cc_endpoint = 'https://abc123.search.ai.cloudflare.com';
$cc_page     = 'https://shop.example/product/fixture/';
$cc_hit      = '{"result":{"chunks":[{"item":{"key":"https://shop.example/product/fixture"},"text":"Fixture mug SKU-777"}]}}';
$cc_miss     = '{"result":{"chunks":[{"item":{"key":"https://shop.example/product/other"},"text":"Other thing"}]}}';

if (!function_exists('wp_die')) {
    function wp_die($message = '')
    {
        throw new RuntimeException('wp_die');
    }
}
if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = '')
    {
        return htmlspecialchars((string) $text);
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($v)
    {
        return trim(strip_tags((string) $v));
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash($v)
    {
        return $v;
    }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return 7;
    }
}
if (!function_exists('wp_safe_redirect')) {
    function wp_safe_redirect($url)
    {
        throw new RuntimeException('redirect');
    }
}

cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_hit);
$r = skyphusion_ai_connection_check($cc_endpoint, 'SKU-777', '');
expect('reachable and found by SKU text: ok', $r['ok'], true);
expect('a text match says a result mentions it', strpos($r['message'], 'mentions') !== false, true);
expect('reachable and found: status is 200', $r['status'], 200);
expect('reachable and found: message names HTTP 200', strpos($r['message'], 'HTTP 200') !== false, true);
expect('exactly one search per check', $GLOBALS['cfais_calls'], 1);
expect('the request caps the response size', $GLOBALS['cfais_last_post']['args']['limit_response_size'], 1048576);
expect('the request rejects unsafe URLs', $GLOBALS['cfais_last_post']['args']['reject_unsafe_urls'], true);

cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_hit);
expect('found by URL: ok', skyphusion_ai_connection_check($cc_endpoint, 'mug', $cc_page)['ok'], true);

cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_miss);
$r = skyphusion_ai_connection_check($cc_endpoint, 'SKU-777', '');
expect('reachable but not found: not ok', $r['ok'], false);
expect('reachable but not found: status is 200', $r['status'], 200);
expect('reachable but not found: says it is reachable', strpos($r['message'], 'reachable (HTTP 200)') !== false, true);
expect('reachable but not found: says not returned', strpos($r['message'], 'did not return') !== false, true);

cfais_reset();
$GLOBALS['cfais_transport_error'] = true;
$r = skyphusion_ai_connection_check($cc_endpoint, 'SKU-777', '');
expect('unreachable: not ok', $r['ok'], false);
expect('unreachable: status is 0', $r['status'], 0);
expect('unreachable: says no status came back', strpos($r['message'], 'No HTTP status') !== false, true);

cfais_reset();
$GLOBALS['cfais_status'] = 429;
$r = skyphusion_ai_connection_check($cc_endpoint, 'SKU-777', '');
expect('429: not ok', $r['ok'], false);
expect('429: status is 429', $r['status'], 429);
expect('429: message says the limit was reached', strpos($r['message'], 'rate limit was reached') !== false, true);
expect('429: one search only, no retry', $GLOBALS['cfais_calls'], 1);

cfais_reset();
$GLOBALS['cfais_status'] = 503;
expect('other status is shown', strpos(skyphusion_ai_connection_check($cc_endpoint, 'x', '')['message'], 'HTTP 503') !== false, true);

// A short text-only query is not a match, even when the index contains it.
cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_hit);
$r = skyphusion_ai_connection_check($cc_endpoint, 'a', '');
expect('a 1 character text query is refused as a match', $r['ok'], false);
expect('a 1 character query says what to do', strpos($r['message'], 'at least 3') !== false, true);
cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_hit);
expect('a 1 character query with a URL still matches by URL', skyphusion_ai_connection_check($cc_endpoint, 'a', $cc_page)['ok'], true);

// The boundary of the short-query guard. The body mentions both strings.
cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_hit);
$r = skyphusion_ai_connection_check($cc_endpoint, 'mu', '');
expect('a 2 character text query is refused as a match', $r['ok'], false);
expect('a 2 character query says what to do', strpos($r['message'], 'at least 3') !== false, true);
cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_hit);
expect('a 3 character text query is allowed to match', skyphusion_ai_connection_check($cc_endpoint, 'mug', '')['ok'], true);

// The query text is never stored or logged by the check, so log_prompts off holds.
cfais_reset();
$GLOBALS['cfais_bodies'] = array($cc_miss);
skyphusion_ai_connection_check($cc_endpoint, 'SECRET-QUERY-TEXT', '');
expect('the check stores no transient', $GLOBALS['cfais_store'], array());
expect('the check stores no option', $GLOBALS['cfais_options'], array());

// A hostile body never reaches the message.
cfais_reset();
$GLOBALS['cfais_bodies'] = array('{"result":{"chunks":[{"item":{"key":"https://shop.example/x"},"text":"<script>alert(1)</script>"}]}}');
$r = skyphusion_ai_connection_check($cc_endpoint, 'zzz', '');
expect('a response body is never echoed', strpos($r['message'], 'script') !== false, false);

// The admin handler: capability, then nonce, then one request.
cfais_reset();
$_POST = array('skyphusion_ai_check_query' => 'SKU-777', 'skyphusion_ai_check_url' => '');
$GLOBALS['cfais_can'] = array('manage_options' => false);
$err = '';
try {
    skyphusion_ai_handle_test();
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
expect('a non-admin is refused', $err, 'wp_die');
expect('a non-admin sends no request', $GLOBALS['cfais_calls'], 0);

// Nonce gate by behaviour: an administrator with a bad nonce is refused, sends
// nothing and stores nothing.
cfais_reset();
$GLOBALS['cfais_can'] = array('manage_options' => true);
$GLOBALS['cfais_bad_nonce'] = true;
$err = '';
try {
    skyphusion_ai_handle_test();
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
$GLOBALS['cfais_bad_nonce'] = false;
expect('an admin with a bad nonce is refused', $err, 'bad_nonce');
expect('a bad nonce sends no request', $GLOBALS['cfais_calls'], 0);
expect('a bad nonce stores nothing', $GLOBALS['cfais_store'], array());

cfais_reset();
$GLOBALS['cfais_can'] = array('manage_options' => true);
$GLOBALS['cfais_bodies'] = array($cc_hit);
$GLOBALS['cfais_nonce_actions'] = array();
$err = '';
try {
    skyphusion_ai_handle_test();
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
expect('an admin with a nonce is redirected', $err, 'redirect');
expect('the check verifies the nonce action of its form', $GLOBALS['cfais_nonce_actions'], array('skyphusion_ai_test'));
expect('an admin click sends one request', $GLOBALS['cfais_calls'], 1);
expect('the result is stored for one admin key', count($GLOBALS['cfais_store']), 1);
expect('the stored result does not contain the query text', strpos(serialize($GLOBALS['cfais_store']), 'SKU-777') === false, true);

cfais_reset();
$GLOBALS['cfais_can'] = array();
$_POST = array();
