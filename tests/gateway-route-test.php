<?php
/**
 * One route value for each call, and what a gateway reply may start.
 * Issues #428, #434 and #415.
 */

$gr_root = dirname(__DIR__);
$gr_account = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$gr_writer = '@cf/meta/llama-3.3-70b-instruct-fp8-fast';

$gr_stored = $GLOBALS['cfais_stored'] ?? array();
$gr_settings_set = isset($GLOBALS['cfais_settings']);
$gr_settings = $gr_settings_set ? $GLOBALS['cfais_settings'] : null;
$gr_options = $GLOBALS['cfais_options'] ?? array();
$gr_status = $GLOBALS['cfais_status'] ?? 200;
$gr_key = getenv('CLOUDFLARE_API_KEY');
$gr_env_account = getenv('CLOUDFLARE_ACCOUNT_ID');

function gr_clear_fallback()
{
    unset($GLOBALS['cfais_options']['skyphusion_ai_gateway_down'], $GLOBALS['cfais_options']['skyphusion_ai_gateway_down_run']);
}

function gr_aig($headers)
{
    $found = array();
    foreach (array_keys((array) $headers) as $name) {
        if (0 === stripos((string) $name, 'cf-aig-')) {
            $found[] = (string) $name;
        }
    }
    return $found;
}

/** A failed reply as the gateway or the run route sends it. */
function gr_reply($status, $body)
{
    return array('cf_status' => $status, 'body' => (string) json_encode($body));
}

gr_clear_fallback();
$GLOBALS['cfais_stored'] = array('gateway_id' => 'store', 'log_prompts' => '1');
$GLOBALS['cfais_settings'] = array('account_id' => $gr_account, 'gateway_id' => 'store');

// N36: one function builds the route, and one function makes the headers.
$gr_sources = array($gr_root . '/skyphusion-ai.php', $gr_root . '/uninstall.php');
$gr_sources = array_merge($gr_sources, (array) glob($gr_root . '/includes/*.php'));
$gr_id_header = array();
$gr_run_path = array();
$gr_gateway_host = array();
foreach ($gr_sources as $gr_path) {
    $gr_source = (string) file_get_contents($gr_path);
    $gr_name = basename($gr_path);
    if (false !== strpos($gr_source, 'cf-aig-gateway-id')) {
        $gr_id_header[$gr_name] = substr_count($gr_source, 'cf-aig-gateway-id');
    }
    if (false !== strpos($gr_source, '/ai/run/')) {
        $gr_run_path[] = $gr_name;
    }
    if (false !== strpos($gr_source, 'gateway.ai.cloudflare.com/v1/')) {
        $gr_gateway_host[] = $gr_name;
    }
}
expect('N36 one place writes the gateway id header', $gr_id_header, array('gateway.php' => 1));
expect('N36 only routes.php builds a run address', $gr_run_path, array('routes.php'));
expect('N36 only routes.php builds a gateway host address', $gr_gateway_host, array('routes.php'));
foreach (array('provider-models.php', 'provider-speech.php') as $gr_name) {
    preg_match_all('/skyphusion_ai_provider_post\(\s*\$this,\s*([^,]+),/', (string) file_get_contents($gr_root . '/includes/' . $gr_name), $gr_posts);
    $gr_passed = array_values(array_unique(array_map('trim', $gr_posts[1])));
    expect('N36 ' . $gr_name . ' posts a route, not an address', $gr_passed, array('$route'));
}
$gr_transport = (string) file_get_contents($gr_root . '/includes/provider-models.php');
expect('N36 the AI Client headers come from the route', false !== strpos($gr_transport, 'skyphusion_ai_gateway_transport_headers( $route,'), true);

$gr_run = skyphusion_ai_provider_route('run', $gr_account, 'store', $gr_writer);
$gr_chat = skyphusion_ai_provider_route('chat', $gr_account, 'store');
$gr_run_headers = skyphusion_ai_gateway_metadata_header($gr_run, 'text', $gr_writer);
$gr_chat_headers = skyphusion_ai_gateway_metadata_header($gr_chat, 'text', $gr_writer);
expect('N36 a run call names the gateway', $gr_run_headers['cf-aig-gateway-id'] ?? '', 'store');
expect('N36 a run call states the log choice', $gr_run_headers['cf-aig-collect-log-payload'] ?? '', 'true');
expect('N36 a chat call needs no gateway id header', isset($gr_chat_headers['cf-aig-gateway-id']), false);
expect('N36 a chat call states the log choice', $gr_chat_headers['cf-aig-collect-log-payload'] ?? '', 'true');
expect('N36 an embeddings call keeps no body', skyphusion_ai_gateway_metadata_header($gr_run, 'embeddings', '@cf/baai/bge-large-en-v1.5')['cf-aig-collect-log-payload'] ?? '', 'false');
expect('N36 a slug with a trailing newline is not a slug', preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', "store\n"), 0);
foreach (array('routes.php', 'gateway.php') as $gr_name) {
    preg_match_all('#\{0,63\}\$/([A-Za-z]*)#', (string) file_get_contents($gr_root . '/includes/' . $gr_name), $gr_flags);
    foreach ($gr_flags[1] as $gr_flag) {
        expect('N36 each slug check in ' . $gr_name . ' uses the D modifier', false !== strpos($gr_flag, 'D'), true);
    }
}

// N37: a direct call has no gateway header, and one call reads the fallback once.
$gr_direct = skyphusion_ai_provider_route('run', $gr_account, '', $gr_writer);
expect('N37 a direct call has no gateway header', gr_aig(skyphusion_ai_gateway_transport_headers($gr_direct, 't')), array());
skyphusion_ai_gateway_mark($gr_run, 'text', 2001);
expect('N37 a fallback that starts after the build does not change the call', skyphusion_ai_gateway_metadata_header($gr_run, 'text', $gr_writer)['cf-aig-gateway-id'] ?? '', 'store');
$gr_after = skyphusion_ai_provider_route('run', $gr_account, 'store', $gr_writer);
expect('N37 a call built during the fallback has no gateway header', gr_aig(skyphusion_ai_gateway_transport_headers($gr_after, 't')), array());
expect('N37 the run address does not change in a fallback', $gr_after['url'], $gr_run['url']);
gr_clear_fallback();

// N38: only a measured refusal starts a fallback, and only for its own kind.
$gr_cases = array(
    array('run', 400, array('errors' => array(array('code' => 2001))), true),
    array('run', 400, array('error' => array(array('code' => 2001))), true),
    array('chat', 400, array('error' => array(array('code' => 2001))), true),
    array('chat', 401, array('error' => array(array('code' => 2009))), true),
    array('chat', 401, array('errors' => array(array('code' => 2009))), true),
    array('run', 401, array('errors' => array(array('code' => 2009))), false),
    array('run', 401, array('errors' => array(array('code' => 10000))), false),
    array('run', 429, array('errors' => array(array('code' => 2003))), false),
    array('chat', 429, array('error' => array(array('code' => 2003))), false),
    array('run', 504, array('errors' => array(array('code' => 2014))), false),
    array('run', 400, array('errors' => array(array('code' => 7000))), false),
    array('run', 400, array('errors' => array(array('code' => 5006))), false),
    array('run', 400, array('errors' => array(array('code' => 2003))), false),
    array('chat', 401, array('error' => array(array('code' => 2001))), false),
    array('run', 404, array('errors' => array(array('code' => 2001))), false),
    array('run', 500, array('errors' => array(array('code' => 2001))), false),
    array('run', 400, array('errors' => array(array('message' => '2001', 'internalCode' => 2001))), false),
    array('chat', 502, array(), false),
);
foreach ($gr_cases as $gr_case) {
    list($gr_kind, $gr_code, $gr_body, $gr_starts) = $gr_case;
    gr_clear_fallback();
    $gr_route = 'run' === $gr_kind ? $gr_run : $gr_chat;
    skyphusion_ai_gateway_note($gr_route, 'text', gr_reply($gr_code, $gr_body));
    $gr_label = 'N38 ' . $gr_kind . ' ' . $gr_code . ' ' . json_encode($gr_body);
    expect($gr_label . ' on its own kind', skyphusion_ai_gateway_fallback_active($gr_kind), $gr_starts);
    expect($gr_label . ' leaves the other kind', skyphusion_ai_gateway_fallback_active('run' === $gr_kind ? 'chat' : 'run'), false);
}
gr_clear_fallback();
skyphusion_ai_gateway_note($gr_run, 'text', new WP_Error('http_request_failed', 'cURL error 7: Failed to connect'));
expect('N38 a run call with no reply starts nothing', skyphusion_ai_gateway_fallback_active(), false);

$GLOBALS['cfais_options']['skyphusion_ai_gateway_down'] = time() + 600;
expect('#428 an end time saved by 0.9.6 keeps chat calls direct', skyphusion_ai_provider_route('chat', $gr_account, 'store')['gateway_id'], '');
expect('#428 an end time saved by 0.9.6 leaves run calls on the gateway', skyphusion_ai_provider_route('run', $gr_account, 'store', $gr_writer)['gateway_id'], 'store');
gr_clear_fallback();
skyphusion_ai_gateway_mark($gr_run, 'text', 2001);
skyphusion_ai_gateway_mark($gr_chat, 'text', 2009);
expect('N38 each kind has its own end time', isset($GLOBALS['cfais_options']['skyphusion_ai_gateway_down_run']['until'], $GLOBALS['cfais_options']['skyphusion_ai_gateway_down']['until']), true);
foreach (array('uninstall.php', 'includes/reset.php') as $gr_name) {
    $gr_source = (string) file_get_contents($gr_root . '/' . $gr_name);
    expect($gr_name . ' removes both end times', false !== strpos($gr_source, "'skyphusion_ai_gateway_down'") && false !== strpos($gr_source, "'skyphusion_ai_gateway_down_run'"), true);
}

// N39: the notice and the status say which calls left the gateway, and why.
gr_clear_fallback();
$gr_status_ok = skyphusion_ai_gateway_status();
expect('N39 a healthy gateway is not reported as direct', array($gr_status_ok['run'], $gr_status_ok['chat']), array('gateway', 'gateway'));
skyphusion_ai_gateway_note($gr_run, 'text', gr_reply(400, array('errors' => array(array('code' => 2001, 'message' => 'reply-text-not-shown')))));
$gr_notice = skyphusion_ai_gateway_notice_text();
expect('N39 the notice names the run calls', false !== strpos($gr_notice, 'Embedding, text tool, image and speech calls go direct'), true);
expect('N39 the notice gives the code', false !== strpos($gr_notice, 'code 2001'), true);
expect('N39 the notice gives the UTC end time', false !== strpos($gr_notice, gmdate('Y-m-d H:i', skyphusion_ai_gateway_fallback_until('run')) . ' UTC'), true);
expect('N39 the notice says what stops applying', false !== strpos($gr_notice, 'No log, cache, rate limit, guardrail or spend rule of the gateway applies'), true);
expect('N39 the notice carries no reply text', strpos($gr_notice, 'reply-text-not-shown'), false);
expect('N39 the notice does not name the chat calls', strpos($gr_notice, 'Chat calls'), false);
$gr_status_down = skyphusion_ai_gateway_status();
expect('N39 the status reports the run route', array($gr_status_down['run'], $gr_status_down['chat']), array('direct', 'gateway'));
gr_clear_fallback();
skyphusion_ai_gateway_note($gr_chat, 'text', gr_reply(401, array('error' => array(array('code' => 2009)))));
$gr_notice = skyphusion_ai_gateway_notice_text();
expect('N39 a chat notice names the chat calls and the code', false !== strpos($gr_notice, 'code 2009. Chat calls go direct'), true);
gr_clear_fallback();

// #428: an embeddings call uses the run route, with the gateway and no kept body.
putenv('CLOUDFLARE_API_KEY=route-test-token');
putenv('CLOUDFLARE_ACCOUNT_ID=' . $gr_account);
cfais_neuron_reset();
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_body'] = json_encode(array('success' => true, 'result' => array('data' => array(array(0.5, 0.5)))));
unset($GLOBALS['cfais_last_post']);
skyphusion_ai_provider_embeddings(array('route-test-text'));
$gr_posted = $GLOBALS['cfais_last_post'] ?? array('url' => '', 'args' => array('headers' => array()));
expect('#428 embeddings post to the run route', 0 === strpos($gr_posted['url'], 'https://api.cloudflare.com/client/v4/accounts/' . $gr_account . '/ai/run/@cf/'), true);
expect('#428 embeddings name the gateway', $gr_posted['args']['headers']['cf-aig-gateway-id'] ?? '', 'store');
expect('#428 embeddings keep no body in the log', $gr_posted['args']['headers']['cf-aig-collect-log-payload'] ?? '', 'false');

// #434: a spent tool limit is a tool limit, not an unreachable Cloudflare.
cfais_neuron_reset();
$GLOBALS['cfais_stored']['tool_caps'] = array('embeddings' => 2);
$GLOBALS['cfais_options']['skyphusion_ai_neurons'] = array('day' => gmdate('Y-m-d'), 'neurons' => 2, 'tools' => array('embeddings' => 2));
$gr_capped = skyphusion_ai_provider_embeddings(array('route-test-text'));
expect('#434 a spent embeddings limit keeps its own error', is_wp_error($gr_capped) ? $gr_capped->get_error_code() : '', 'skyphusion_ai_tool_cap');

// #415: the readme says which calls the log choice covers.
$gr_readme = (string) file_get_contents($gr_root . '/readme.txt');
expect('#415 the readme limits the log choice to text calls', false !== strpos($gr_readme, 'it asks for a log of its text calls also when logging is off in your gateway.'), true);

cfais_neuron_reset();
$GLOBALS['cfais_stored'] = $gr_stored;
$GLOBALS['cfais_options'] = $gr_options;
$GLOBALS['cfais_status'] = $gr_status;
if ($gr_settings_set) {
    $GLOBALS['cfais_settings'] = $gr_settings;
} else {
    unset($GLOBALS['cfais_settings']);
}
putenv(false === $gr_key ? 'CLOUDFLARE_API_KEY' : 'CLOUDFLARE_API_KEY=' . $gr_key);
putenv(false === $gr_env_account ? 'CLOUDFLARE_ACCOUNT_ID' : 'CLOUDFLARE_ACCOUNT_ID=' . $gr_env_account);
