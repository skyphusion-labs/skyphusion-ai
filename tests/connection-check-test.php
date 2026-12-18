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
if (!function_exists('check_admin_referer')) {
    function check_admin_referer($action = -1)
    {
        if (empty($GLOBALS['cc_nonce_ok'])) {
            throw new RuntimeException('bad_nonce');
        }
        return 1;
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
expect('reachable and found: status is 200', $r['status'], 200);
expect('reachable and found: message names HTTP 200', strpos($r['message'], 'HTTP 200') !== false, true);
expect('exactly one search per check', $GLOBALS['cfais_calls'], 1);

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
$GLOBALS['cc_nonce_ok'] = true;
$err = '';
try {
    skyphusion_ai_handle_test();
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
expect('a non-admin is refused', $err, 'wp_die');
expect('a non-admin sends no request', $GLOBALS['cfais_calls'], 0);

// Earlier test files define check_admin_referer() as a no-op, so the nonce gate
// is asserted on the handler source: capability, then nonce, then the request.
$cc_src = file_get_contents(dirname(__DIR__) . '/includes/settings.php');
$cc_fn  = substr($cc_src, strpos($cc_src, 'function skyphusion_ai_handle_test()'));
$p_cap  = strpos($cc_fn, "current_user_can( 'manage_options' )");
$p_non  = strpos($cc_fn, "check_admin_referer( 'skyphusion_ai_test' )");
$p_req  = strpos($cc_fn, 'skyphusion_ai_connection_check(');
expect('the handler checks the capability', $p_cap !== false, true);
expect('the handler checks the nonce', $p_non !== false, true);
expect('capability, then nonce, then the request', $p_cap < $p_non && $p_non < $p_req, true);

cfais_reset();
$GLOBALS['cfais_can'] = array('manage_options' => true);
$GLOBALS['cc_nonce_ok'] = true;
$GLOBALS['cfais_bodies'] = array($cc_hit);
$err = '';
try {
    skyphusion_ai_handle_test();
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
expect('an admin with a nonce is redirected', $err, 'redirect');
expect('an admin click sends one request', $GLOBALS['cfais_calls'], 1);
expect('the result is stored for one admin key', count($GLOBALS['cfais_store']), 1);

cfais_reset();
$GLOBALS['cfais_can'] = array();
$_POST = array();
