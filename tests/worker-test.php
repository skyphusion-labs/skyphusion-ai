<?php
/**
 * Assistant Worker deploy. Loaded after member-test.php.
 * A failed deploy does not save a URL.
 */

if (!function_exists('skyphusion_ai_worker_deploy')) {
    require_once dirname(__DIR__) . '/includes/worker.php';
}

expect('the worker address starts empty', skyphusion_ai_worker_url(), '');
expect('an http address is rejected', skyphusion_ai_worker_url_clean('http://skyphusion-ai.example.workers.dev'), '');
expect('the shop host is rejected', skyphusion_ai_worker_url_clean('https://shop.example/'), '');
expect('a query string is rejected', skyphusion_ai_worker_url_clean('https://skyphusion-ai.example.workers.dev/?a=1'), '');
expect('a workers.dev address is kept', skyphusion_ai_worker_url_clean('https://skyphusion-ai.example.workers.dev'), 'https://skyphusion-ai.example.workers.dev');

$worker_sse = "data: {\"response\":\"The \"}\n\ndata: {\"response\":\"shirt\",\"usage\":{\"neurons\":2}}\n\ndata: [DONE]\n\n";
expect('sse chunks join into one answer', skyphusion_ai_worker_sse_text($worker_sse), 'The shirt');
expect('sse neurons are read once from the last chunk', skyphusion_ai_worker_sse_neurons($worker_sse), 2);

$worker_script = (string) file_get_contents(dirname(__DIR__) . '/worker/index.js');
expect('the script uses the AI binding', strpos($worker_script, 'env.AI.run') !== false, true);
expect('the script streams', strpos($worker_script, 'stream: true') !== false, true);
expect('the script has no bearer', strpos($worker_script, 'Bearer') === false, true);
expect('the script does not call Skyphusion', strpos($worker_script, 'skyphusion.org') === false, true);

// Issue #230. The Worker is JavaScript, so its hourly backfill runs under node
// against a stand-in AI binding. No node is a FAILURE here, never a skip: a
// skipped check reads like a passed one. CI's ubuntu-latest image has node.
$worker_node_lines = array();
$worker_node_code = 1;
exec('node ' . escapeshellarg(__DIR__ . '/worker-backfill.mjs') . ' 2>&1', $worker_node_lines, $worker_node_code);
$worker_node_text = implode("\n", $worker_node_lines);
expect('node ran the Worker backfill check', strpos($worker_node_text, 'ok worker backfill: a response reply is still saved') !== false, true);
expect('the Worker backfill check exits 0', $worker_node_code, 0);
if ($worker_node_code !== 0) {
    fwrite(STDERR, $worker_node_text . "\n");
}

// Issue #286. The fetch gate and the browser script, also under node.
foreach (array('worker-gate.mjs' => 'ok worker gate: an honest question is answered', 'assistant-edge.mjs' => 'ok assistant edge: turn 21 drops turn 1') as $worker_node_file => $worker_node_mark) {
    $worker_node_lines = array();
    $worker_node_code = 1;
    exec('node ' . escapeshellarg(__DIR__ . '/' . $worker_node_file) . ' 2>&1', $worker_node_lines, $worker_node_code);
    $worker_node_text = implode("\n", $worker_node_lines);
    expect('node ran ' . $worker_node_file, strpos($worker_node_text, $worker_node_mark) !== false, true);
    expect($worker_node_file . ' exits 0', $worker_node_code, 0);
    if ($worker_node_code !== 0) {
        fwrite(STDERR, $worker_node_text . "\n");
    }
}

$worker_src = (string) file_get_contents(dirname(__DIR__) . '/includes/worker.php');
expect('the command is worker deploy', strpos($worker_src, 'skyphusion-ai worker deploy') !== false, true);
expect('deploy does not add a shop route', strpos($worker_src, 'workers/routes') === false, true);

$worker_prev_key = getenv('CLOUDFLARE_API_KEY');
$worker_prev_account = getenv('CLOUDFLARE_ACCOUNT_ID');
$worker_token = 'sentinel-token-' . str_repeat('a', 30);
putenv('CLOUDFLARE_API_KEY=' . $worker_token);
putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
if (!isset($GLOBALS['cfais_settings']) || !is_array($GLOBALS['cfais_settings'])) {
    $GLOBALS['cfais_settings'] = array();
}
$GLOBALS['cfais_settings']['account_id'] = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$GLOBALS['cfais_settings']['gateway_id'] = '';
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_calls'] = 0;
// The stand-in for the WordPress core lock.
if (!class_exists('WP_Upgrader')) {
    class WP_Upgrader
    {
        public static function create_lock($name, $timeout = null)
        {
            if (!empty($GLOBALS['cfais_locks'][$name])) {
                return false;
            }
            $GLOBALS['cfais_locks'][$name] = $timeout;
            // A test can change the saved state right after a lock is taken.
            if (isset($GLOBALS['cfais_on_lock'])) {
                ($GLOBALS['cfais_on_lock'])($name);
            }
            return true;
        }
        public static function release_lock($name)
        {
            unset($GLOBALS['cfais_locks'][$name]);
            return true;
        }
    }
}
$GLOBALS['cfais_locks'] = array();
$worker_binding = static function ($site) {
    return json_encode(array('success' => true, 'result' => array('bindings' => array(
        array('type' => 'plain_text', 'name' => 'MODEL', 'text' => 'm'),
        array('type' => 'plain_text', 'name' => 'SITE_URL', 'text' => $site),
    ))));
};
// The saved Site Address. WordPress always has one.
$GLOBALS['cfais_options']['home'] = 'https://shop.example';
$worker_home = rtrim((string) home_url('/'), '/');
$worker_ours = $worker_binding($worker_home);
// The settings read before an upload, then the given replies.
$worker_live = static function (array $bodies) use ($worker_ours) {
    return array_merge(array($worker_ours), $bodies);
};
// An upload that works: the read, the upload, the name, the address, the hour, the read again.
$worker_ok_bodies = $worker_live(array(
    '{"success":true,"result":{"id":"skyphusion-ai"}}',
    '{"success":true,"result":{"subdomain":"example-sub"}}',
    '{"success":true,"result":{"enabled":true}}',
    '{"success":true,"result":{"schedules":[{"cron":"0 * * * *"}]}}',
    $worker_ours,
));
$GLOBALS['cfais_bodies'] = $worker_live(array('{"success":false,"errors":[{"message":"Authentication error"}]}'));
// A deploy needs a public assistant and a readable list of indexed posts.
$worker_prev_assistant = $GLOBALS['cfais_options']['skyphusion_ai_assistant'] ?? null;
skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'public'));
$worker_prev_wpdb = $GLOBALS['wpdb'] ?? null;
// Earlier files removed entries from the index. A deploy waits after that.
unset($GLOBALS['cfais_options'][skyphusion_ai_embed_removed_at_option()]);
foreach (array_keys($GLOBALS['cfais_options']) as $worker_name) {
    if (strpos($worker_name, skyphusion_ai_embed_pending_prefix()) === 0) {
        unset($GLOBALS['cfais_options'][$worker_name]);
    }
}
$GLOBALS['wpdb'] = new Cfais_Meta_Db();
$worker_failed = skyphusion_ai_worker_deploy();
expect('a failed deploy is an error', is_wp_error($worker_failed), true);
expect('a failed deploy does not show the token', strpos($worker_failed->message, $worker_token) === false, true);
expect('a failed deploy leaves the address empty', skyphusion_ai_worker_url(), '');
// N6. A refused upload is not tried again without the limiter.
expect('a refused upload is one call after the read', $GLOBALS['cfais_calls'], 2);
// N10. The settings button shows the failure on the settings screen, escaped.
$GLOBALS['cfais_can']['manage_options'] = true;
$GLOBALS['cfais_bodies'] = $worker_live(array('{"success":false,"errors":[{"message":"Refused <b>binding</b> ' . $worker_token . '"}]}'));
$GLOBALS['cfais_calls'] = 0;
skyphusion_ai_worker_handle_deploy();
ob_start();
skyphusion_ai_worker_render();
$worker_failed_screen = (string) ob_get_clean();
expect('the screen says the deploy failed', strpos($worker_failed_screen, 'The Worker deploy failed. Refused &lt;b&gt;binding&lt;/b&gt;') !== false, true);
expect('the failure is an error notice', strpos($worker_failed_screen, 'notice-error') !== false, true);
expect('the failure does not show the token', strpos($worker_failed_screen, $worker_token) === false, true);
ob_start();
skyphusion_ai_worker_render();
expect('the failure is shown once', strpos((string) ob_get_clean(), 'The Worker deploy failed.') === false, true);
unset($GLOBALS['cfais_can']['manage_options']);

$GLOBALS['cfais_calls'] = 0;
$worker_replies = $worker_ok_bodies;
$worker_sent_bodies = array();
$GLOBALS['cfais_body_from_request'] = static function ($sent) use (&$worker_replies, &$worker_sent_bodies) {
    $worker_sent_bodies[] = $sent;
    return (string) array_shift($worker_replies);
};
$worker_deployed = skyphusion_ai_worker_deploy();
unset($GLOBALS['cfais_body_from_request']);
expect('a deploy saves the workers.dev address', $worker_deployed['url'], 'https://skyphusion-ai.example-sub.workers.dev');
expect('the saved address is readable', skyphusion_ai_worker_url(), 'https://skyphusion-ai.example-sub.workers.dev');
expect('deploy reads, uploads, enables the name, sets the hour, reads', $GLOBALS['cfais_calls'], 6);
expect('the hourly call is minute 0', strpos(implode("\n", $worker_sent_bodies), '0 * * * *') !== false, true);

$GLOBALS['cfais_can']['manage_options'] = true;
ob_start();
skyphusion_ai_worker_render();
$worker_screen = (string) ob_get_clean();
expect('the screen names the command', strpos($worker_screen, 'wp skyphusion-ai worker deploy') !== false, true);
expect('the screen shows the workers.dev address', strpos($worker_screen, 'example-sub.workers.dev') !== false, true);
expect('the screen does not show the token', strpos($worker_screen, $worker_token) === false, true);
$worker_saved = get_option('skyphusion_ai_worker', array());
expect('the screen does not show the worker secret', strpos($worker_screen, (string) $worker_saved['secret']) === false, true);
$worker_pack = skyphusion_ai_worker_multipart('export default {}', 'https://shop.example', '@cf/meta/llama-3.3-70b-instruct-fp8-fast', 'skyphusion-ai', 'https://shop.example', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
expect('the upload binds Vectorize', strpos($worker_pack, 'vectorize') !== false, true);
expect('the upload does not contain the token', strpos($worker_pack, $worker_token) === false, true);
$worker_gw_pack = skyphusion_ai_worker_multipart('export default {}', 'https://shop.example', '@cf/meta/llama-3.3-70b-instruct-fp8-fast', 'skyphusion-ai', 'https://shop.example', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', array(
    'id' => 'store',
    'route' => 'route1',
    'cache' => '3600',
    'collect' => 'true',
));
$worker_gw_at = strpos($worker_gw_pack, "\r\n\r\n");
$worker_gw_end = strpos($worker_gw_pack, "\r\n--", $worker_gw_at + 4);
$worker_gw_meta = json_decode(substr($worker_gw_pack, $worker_gw_at + 4, $worker_gw_end - ($worker_gw_at + 4)), true);
$worker_gw_bind = array();
if (is_array($worker_gw_meta) && isset($worker_gw_meta['bindings']) && is_array($worker_gw_meta['bindings'])) {
    foreach ($worker_gw_meta['bindings'] as $worker_gw_row) {
        if (is_array($worker_gw_row) && isset($worker_gw_row['name'])) {
            $worker_gw_bind[$worker_gw_row['name']] = $worker_gw_row;
        }
    }
}
expect('the upload keeps the AI binding', isset($worker_gw_bind['AI']['type']) ? $worker_gw_bind['AI']['type'] : '', 'ai');
expect('the upload keeps Vectorize', isset($worker_gw_bind['VECTORIZE']['type']) ? $worker_gw_bind['VECTORIZE']['type'] : '', 'vectorize');
expect('the upload sends the gateway id', isset($worker_gw_bind['GATEWAY_ID']['text']) ? $worker_gw_bind['GATEWAY_ID']['text'] : '', 'store');
expect('the upload sends the route', isset($worker_gw_bind['GATEWAY_ROUTE']['text']) ? $worker_gw_bind['GATEWAY_ROUTE']['text'] : '', 'route1');
expect('the upload sends the cache ttl', isset($worker_gw_bind['GATEWAY_CACHE']['text']) ? $worker_gw_bind['GATEWAY_CACHE']['text'] : '', '3600');
expect('the upload sends prompt logging', isset($worker_gw_bind['GATEWAY_COLLECT']['text']) ? $worker_gw_bind['GATEWAY_COLLECT']['text'] : '', 'true');
expect('the gateway upload does not contain the token', strpos($worker_gw_pack, $worker_token) === false, true);
$worker_blank_at = strpos($worker_pack, "\r\n\r\n");
$worker_blank_end = strpos($worker_pack, "\r\n--", $worker_blank_at + 4);
$worker_blank_meta = json_decode(substr($worker_pack, $worker_blank_at + 4, $worker_blank_end - ($worker_blank_at + 4)), true);
$worker_blank_id = '';
if (is_array($worker_blank_meta) && isset($worker_blank_meta['bindings']) && is_array($worker_blank_meta['bindings'])) {
    foreach ($worker_blank_meta['bindings'] as $worker_blank_row) {
        if (is_array($worker_blank_row) && isset($worker_blank_row['name']) && 'GATEWAY_ID' === $worker_blank_row['name']) {
            $worker_blank_id = (string) $worker_blank_row['text'];
        }
    }
}
expect('a blank gateway id is an empty binding', $worker_blank_id, '');
// N5. Two rate limit bindings, with the numbers the threat model sets.
expect('the upload binds the client limiter', isset($worker_gw_bind['RL_CLIENT']) ? $worker_gw_bind['RL_CLIENT'] : null, array(
    'type' => 'ratelimit',
    'name' => 'RL_CLIENT',
    'namespace_id' => '286001',
    'simple' => array('limit' => 10, 'period' => 60),
));
expect('the upload binds the global limiter', isset($worker_gw_bind['RL_GLOBAL']) ? $worker_gw_bind['RL_GLOBAL'] : null, array(
    'type' => 'ratelimit',
    'name' => 'RL_GLOBAL',
    'namespace_id' => '286002',
    'simple' => array('limit' => 30, 'period' => 60),
));
// SM-22. Every ceiling, and the worst case for one day in one location.
preg_match_all('/^const ((?:MAX|ANSWER|SUMMARY)_[A-Z_]+) = ([0-9]+);$/m', $worker_script, $worker_limits);
expect('the Worker ceilings', array_combine($worker_limits[1], array_map('intval', $worker_limits[2])), array(
    'MAX_BODY_BYTES' => 131072,
    'MAX_QUESTION' => 500,
    'MAX_TURNS' => 20,
    'MAX_TURN_QUESTION' => 500,
    'MAX_TURN_ANSWER' => 1500,
    'MAX_KEEP' => 10,
    'ANSWER_MAX_TOKENS' => 600,
    'SUMMARY_MAX_TOKENS' => 120,
    'SUMMARY_MAX_CHARS' => 400,
));
// worker-gate.mjs shows that the largest request makes 3 AI calls.
$worker_global = isset($worker_gw_bind['RL_GLOBAL']['simple']) ? $worker_gw_bind['RL_GLOBAL']['simple'] : array('limit' => 0, 'period' => 60);
$worker_day = $worker_global['limit'] * (60 / $worker_global['period']) * 1440 * 3;
expect('the worst case AI calls in one day in one location', (int) $worker_day, 129600);
expect('the script queries Vectorize', strpos($worker_script, 'env.VECTORIZE.query') !== false, true);
expect('the script passes a gateway object', strpos($worker_script, 'gateway: gateway') !== false, true);
expect('a blank gateway id skips the gateway option', strpos($worker_script, 'if (!gateway)') !== false, true);
expect('text calls can use a dynamic route', strpos($worker_script, "'dynamic/' + route") !== false, true);
expect('embeddings stay on the embedding model', strpos($worker_script, 'skyphusionAiRun(env, EMBED_MODEL') !== false, true);
expect('the worker can log the Workers AI model', strpos($worker_script, 'logModel') !== false, true);
expect('the script keeps the large embedding model', strpos($worker_script, '@cf/baai/bge-large-en-v1.5') !== false, true);
expect('the script has an hourly task', strpos($worker_script, 'async scheduled') !== false, true);

$GLOBALS['cfais_user_id'] = 4;
$GLOBALS['cfais_can']['read'] = true;
skyphusion_ai_assistant_apply(array('enabled' => '1'));
if (!defined('SKYPHUSION_AI_VERSION')) {
    define('SKYPHUSION_AI_VERSION', '0.0.0-test');
}
if (!function_exists('plugins_url')) {
    function plugins_url($path = '', $plugin = '')
    {
        return 'https://example.test/wp-content/plugins/skyphusion-ai/' . ltrim($path, '/');
    }
}
if (!function_exists('wp_enqueue_script')) {
    function wp_enqueue_script($handle, $src = '', $deps = array(), $ver = false, $args = array())
    {
        $GLOBALS['cfais_enqueued_scripts'][$handle] = array('src' => $src, 'args' => $args);
    }
}
$GLOBALS['cfais_enqueued_scripts'] = array();
$worker_edge = skyphusion_ai_assistant_shortcode();
expect('the page calls the worker', strpos($worker_edge, 'https://skyphusion-ai.example-sub.workers.dev') !== false, true);
expect('the page does not show the token', strpos($worker_edge, $worker_token) === false, true);
expect('the page does not post the question to PHP', strpos($worker_edge, 'admin-post.php') === false, true);
expect('the edge page keeps a transcript', strpos($worker_edge, 'skyphusion-ai-assistant-transcript') !== false, true);
expect('the edge page sends the turn window', strpos($worker_edge, 'data-keep="10"') !== false, true);
expect('the edge page names its site', '' !== skyphusion_ai_embed_site_key() && false !== strpos($worker_edge, 'data-site="' . skyphusion_ai_embed_site_key() . '"'), true);
expect('the worker summarizes older turns', strpos($worker_script, 'Summarize these earlier turns in one short block.') !== false, true);
expect('the worker labels the summary', strpos($worker_script, 'Earlier talk:') !== false, true);
expect('the worker reads one address header', strpos($worker_script, "request.headers.get('CF-Connecting-IP')") !== false && stripos($worker_script, 'x-forwarded-for') === false && stripos($worker_script, 'x-real-ip') === false, true);
expect('the edge page names no model', strpos($worker_edge, 'data-model') === false, true);
expect('the edge input has the question limit', strpos($worker_edge, 'maxlength="500"') !== false, true);
expect('the worker cites a product sku', strpos($worker_script, 'SKU ') !== false, true);
expect('the worker cites a managed count', strpos($worker_script, ' available.') !== false, true);
expect('the edge page prints no script tag', stripos($worker_edge, '<script') === false, true);
// Issue #328, threat model N26. Without the script, a submit sends nothing. A
// control with no name is in no request, and the method keeps the address.
expect('the edge form does not use GET', 1 === preg_match('/<form[^>]*\smethod="post"/', $worker_edge), true);
expect('the edge form has no field that a submit sends', preg_match('/\sname=/', $worker_edge), 0);
expect('the edge form names no action', preg_match('/\saction=/', $worker_edge), 0);
// A POST to the PHP handler with no good nonce starts no call.
$GLOBALS['cfais_bad_nonce'] = true;
$GLOBALS['cfais_calls'] = 0;
$_POST = array('skyphusion_ai_assistant_question' => 'linen');
$worker_refused_post = '';
try {
    skyphusion_ai_assistant_handle();
} catch (RuntimeException $error) {
    $worker_refused_post = $error->getMessage();
}
unset($GLOBALS['cfais_bad_nonce']);
$_POST = array();
expect('a form post with no nonce starts no call', array($worker_refused_post, $GLOBALS['cfais_calls']), array('bad_nonce', 0));
expect('the edge page enqueues the edge script', isset($GLOBALS['cfais_enqueued_scripts']['skyphusion-ai-assistant-edge']), true);
expect('the edge page draws a product cite', strpos((string) file_get_contents(dirname(__DIR__) . '/assets/js/assistant-edge.js'), 'parsed.citations') !== false, true);

$worker_before = skyphusion_ai_neuron_state();
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = array("data: {\"text\":\"The \"}\n\ndata: {\"text\":\"shirt\",\"usage\":{\"neurons\":1}}\n\ndata: {\"text\":\" is linen.\",\"usage\":{\"neurons\":4}}\n\n");
$worker_answer = skyphusion_ai_assistant_text('Is the shirt linen?');
$worker_after = skyphusion_ai_neuron_state();
expect('an sse body is one answer', $worker_answer, 'The shirt is linen.');
expect('an sse body records one text call', $worker_after['features']['text'], $worker_before['features']['text'] + 1);

$GLOBALS['skyphusion_ai_member_roles'] = array('customer');
skyphusion_ai_member_apply(array('roles' => 'customer'));
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"pages":[{"title":"Linen shirt","url":"https://shop.test/product/cap/"}]}');
// The address stand-in from variation-test.php gives this page the id 220.
$worker_prev_posts = $GLOBALS['cfais_posts_by_id'] ?? null;
// A Worker page is used only when it is on this site.
$GLOBALS['cfais_options']['home'] = 'https://shop.test';
$worker_prev_record = $GLOBALS['cfais_options']['skyphusion_ai_worker'];
$GLOBALS['cfais_options']['skyphusion_ai_worker']['site_key'] = 'shop.test';
$GLOBALS['cfais_options']['skyphusion_ai_worker']['site_url'] = 'https://shop.test';
$GLOBALS['cfais_posts_by_id'] = array(220 => embed_post(220, 'Linen shirt', 'Body'));
$worker_pages = skyphusion_ai_member_results('linen hop');
expect('a member search uses one worker call', $GLOBALS['cfais_calls'], 1);
expect('a member search returns the worker page', $worker_pages[0]['title'], 'Linen shirt');
$worker_hop_url = isset($GLOBALS['cfais_last_post']['url']) ? (string) $GLOBALS['cfais_last_post']['url'] : '';
expect('the member call goes to the worker', strpos($worker_hop_url, 'workers.dev') !== false, true);
expect('the member call does not embed from PHP', strpos($worker_hop_url, 'bge-large') === false, true);
// N7. The same request, against the real Worker gate with the deployed values.
$worker_member_post = $GLOBALS['cfais_last_post'];
$worker_member_secret = (string) get_option('skyphusion_ai_worker', array())['secret'];
$worker_member_headers = $worker_member_post['args']['headers'];
expect('the member call carries the site secret', isset($worker_member_headers['x-skyphusion-worker']) ? $worker_member_headers['x-skyphusion-worker'] : '', $worker_member_secret);
$worker_member_bindings = array(
    array('type' => 'plain_text', 'name' => 'ALLOWED_ORIGIN', 'text' => 'https://shop.example'),
    array('type' => 'plain_text', 'name' => 'SITE_URL', 'text' => 'https://shop.example'),
    array('type' => 'secret_text', 'name' => 'BACKFILL_SECRET', 'text' => $worker_member_secret),
);
$worker_member_lines = array();
$worker_member_code = 1;
exec('node ' . escapeshellarg(__DIR__ . '/worker-member.mjs') . ' ' . escapeshellarg((string) json_encode(array(
    'bindings' => $worker_member_bindings,
    'url' => $worker_member_post['url'],
    'headers' => $worker_member_headers,
    'body' => $worker_member_post['args']['body'],
))) . ' 2>&1', $worker_member_lines, $worker_member_code);
$worker_member_reply = json_decode(implode("\n", $worker_member_lines), true);
expect('the real Worker answers the member search', isset($worker_member_reply['status']) ? $worker_member_reply['status'] : implode(' ', $worker_member_lines), 200);
$GLOBALS['cfais_bodies'] = array(isset($worker_member_reply['body']) ? $worker_member_reply['body'] : '');
$GLOBALS['cfais_calls'] = 0;
$worker_real_pages = skyphusion_ai_worker_retrieve('linen hop');
expect('the site reads the real Worker reply', isset($worker_real_pages[0]['title']) ? $worker_real_pages[0]['title'] : '', 'Linen shirt');
// Issue #376, threat model N12. A failed lookup is blocked, never an empty list.
$GLOBALS['cfais_bodies'] = array('The assistant cannot search this site now. Try again later.');
$GLOBALS['cfais_statuses'] = array(503);
expect('the site reads a failed lookup as blocked', skyphusion_ai_worker_retrieve('linen hop'), array('state' => 'blocked'));
$GLOBALS['cfais_statuses'] = array();
// The Worker counts UTF-16 units. A long search stays inside its limit.
expect('a long search is cut to 500', strlen(skyphusion_ai_worker_question(str_repeat('a', 600))), 500);
expect('a wide character counts as two', skyphusion_ai_worker_question(str_repeat("\u{1F600}", 300)), str_repeat("\u{1F600}", 250));
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_user_id'] = 0;
$GLOBALS['cfais_calls'] = 0;
$worker_closed = skyphusion_ai_member_results('linen hop');
expect('a logged-out visitor still spends nothing', $worker_closed['state'], 'closed');
expect('a logged-out visitor still makes no request', $GLOBALS['cfais_calls'], 0);
$GLOBALS['cfais_user_id'] = 4;
$GLOBALS['cfais_posts_by_id'] = $worker_prev_posts;
$GLOBALS['cfais_options']['home'] = 'https://shop.example';
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_prev_record;
unset($GLOBALS['cfais_options']['skyphusion_ai_neurons']);
update_option('skyphusion_ai_backfill', array('enabled' => 1), false);
$GLOBALS['skyphusion_ai_backfill_seo'] = 'yoast';
$GLOBALS['skyphusion_ai_backfill_candidates'] = array(
    array('post_id' => 6, 'kind' => 'description', 'title' => 'Linen shirt', 'content' => 'Soft linen cloth. Soft linen cloth. Soft linen cloth. Soft linen cloth.'),
);
expect('a wrong secret does not match', skyphusion_ai_worker_secret_matches('nope'), false);
expect('the saved secret matches', skyphusion_ai_worker_secret_matches((string) $worker_saved['secret']), true);
$GLOBALS['cfais_calls'] = 0;
$worker_job = skyphusion_ai_worker_backfill_offer();
expect('the site offers one text job', $worker_job['state'], 'ready');
expect('the job prompt names the page', strpos($worker_job['prompt'], 'Linen shirt') !== false, true);
expect('the offer does not call the model', $GLOBALS['cfais_calls'], 0);
$GLOBALS['cfais_calls'] = 0;
skyphusion_ai_backfill_on_hourly();
expect('the site hourly job does not call the model', $GLOBALS['cfais_calls'], 0);

// The live list gives only post_id, kind and title. The offer reads the page text itself.
$worker_live_keep = array();
foreach (array('cfais_wp_posts', 'cfais_wp_get_posts_args', 'cfais_posts_by_id', 'skyphusion_ai_backfill_candidates') as $worker_live_key) {
    $worker_live_keep[$worker_live_key] = array_key_exists($worker_live_key, $GLOBALS) ? $GLOBALS[$worker_live_key] : null;
}
$GLOBALS['cfais_wp_posts'] = array(6);
$GLOBALS['cfais_posts_by_id'] = array(6 => (object) array('ID' => 6, 'post_title' => 'Linen shirt', 'post_content' => 'Washed flax cloth. Washed flax cloth. Washed flax cloth.'));
$worker_live_rows = skyphusion_ai_backfill_live_candidates();
$worker_live_query = $GLOBALS['cfais_wp_get_posts_args'];
expect('the live page query asks for published posts', $worker_live_query['post_status'], 'publish');
expect('the live page query leaves out password posts', $worker_live_query['has_password'], false);
$worker_live_row = array();
foreach ($worker_live_rows as $worker_live_candidate) {
    if ('description' === $worker_live_candidate['kind']) {
        $worker_live_row = $worker_live_candidate;
    }
}
expect('a live candidate carries no page text', array_keys($worker_live_row), array('post_id', 'kind', 'title'));
$GLOBALS['skyphusion_ai_backfill_candidates'] = array($worker_live_row);
$worker_live_job = skyphusion_ai_worker_backfill_offer();
expect('a live candidate gives a text job', $worker_live_job['state'], 'ready');
expect('the live job prompt holds the page text', strpos(isset($worker_live_job['prompt']) ? $worker_live_job['prompt'] : '', 'Washed flax cloth.') !== false, true);
foreach ($worker_live_keep as $worker_live_key => $worker_live_value) {
    if (null === $worker_live_value) {
        unset($GLOBALS[$worker_live_key]);
    } else {
        $GLOBALS[$worker_live_key] = $worker_live_value;
    }
}

if (!isset($GLOBALS['cfais_stored']) || !is_array($GLOBALS['cfais_stored'])) {
    $GLOBALS['cfais_stored'] = array();
}
$worker_gw_keys = array('gateway_id', 'gateway_route', 'cache', 'log_prompts');
$worker_gw_prev = array();
foreach ($worker_gw_keys as $worker_gw_key) {
    $worker_gw_prev[$worker_gw_key] = array_key_exists($worker_gw_key, $GLOBALS['cfais_stored']) ? $GLOBALS['cfais_stored'][$worker_gw_key] : null;
}
$GLOBALS['cfais_stored']['gateway_id'] = 'store';
$GLOBALS['cfais_stored']['gateway_route'] = 'route1';
$GLOBALS['cfais_stored']['cache'] = '1';
$GLOBALS['cfais_stored']['log_prompts'] = '1';
$GLOBALS['cfais_options']['skyphusion_ai_gateway_down'] = time() + 3600;
expect('the worker keeps the gateway id during the direct hour', skyphusion_ai_worker_gateway_id(), 'store');
expect('php calls go direct during the hour', skyphusion_ai_provider_route('chat', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'store')['gateway_id'], '');
unset($GLOBALS['cfais_options']['skyphusion_ai_gateway_down']);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
$worker_gw_deployed = skyphusion_ai_worker_deploy();
expect('a gateway deploy still saves the address', $worker_gw_deployed['url'], 'https://skyphusion-ai.example-sub.workers.dev');
$worker_gw_saved = get_option('skyphusion_ai_worker', array());
expect('deploy stores the gateway id', isset($worker_gw_saved['gateway_id']) ? $worker_gw_saved['gateway_id'] : '', 'store');
expect('deploy stores the route', isset($worker_gw_saved['gateway_route']) ? $worker_gw_saved['gateway_route'] : '', 'route1');
expect('deploy stores the cache mode', isset($worker_gw_saved['gateway_cache']) ? $worker_gw_saved['gateway_cache'] : '', '3600');
expect('deploy stores prompt logging', isset($worker_gw_saved['gateway_collect']) ? $worker_gw_saved['gateway_collect'] : '', 'true');
expect('the worker matches the saved gateway', skyphusion_ai_worker_stale(), false);
$GLOBALS['cfais_stored']['gateway_route'] = 'other';
expect('a route change marks the worker stale', skyphusion_ai_worker_stale(), true);
ob_start();
skyphusion_ai_worker_render();
$worker_stale_screen = (string) ob_get_clean();
expect('the screen says the worker is behind', strpos($worker_stale_screen, 'The live Worker is behind this site.') !== false, true);
expect('the stale screen does not show the token', strpos($worker_stale_screen, $worker_token) === false, true);
$GLOBALS['cfais_stored']['gateway_route'] = 'route1';
$GLOBALS['cfais_stored']['cache'] = '0';
expect('a cache change marks the worker stale', skyphusion_ai_worker_stale(), true);
$GLOBALS['cfais_stored']['cache'] = '1';
$GLOBALS['cfais_stored']['log_prompts'] = '0';
expect('a logging change marks the worker stale', skyphusion_ai_worker_stale(), true);
$GLOBALS['cfais_stored']['log_prompts'] = '1';
$GLOBALS['cfais_stored']['gateway_id'] = '';
expect('a blank gateway id marks the worker stale', skyphusion_ai_worker_stale(), true);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
skyphusion_ai_worker_deploy();
$worker_cleared = get_option('skyphusion_ai_worker', array());
expect('a blank gateway clears the stored id', isset($worker_cleared['gateway_id']) ? $worker_cleared['gateway_id'] : 'missing', '');
expect('a blank gateway is current after deploy', skyphusion_ai_worker_stale(), false);
expect('a blank gateway clears the route snapshot', isset($worker_cleared['gateway_route']) ? $worker_cleared['gateway_route'] : 'missing', '');
foreach ($worker_gw_keys as $worker_gw_key) {
    if (null === $worker_gw_prev[$worker_gw_key]) {
        unset($GLOBALS['cfais_stored'][$worker_gw_key]);
    } else {
        $GLOBALS['cfais_stored'][$worker_gw_key] = $worker_gw_prev[$worker_gw_key];
    }
}

// N10. A Worker from before this revision, or with another model, is behind.
$worker_now = get_option('skyphusion_ai_worker', array());
expect('a deploy saves the revision and the model', array($worker_now['revision'], $worker_now['model']), array(SKYPHUSION_AI_WORKER_REVISION, skyphusion_ai_worker_model()));
expect('a fresh deploy is current', skyphusion_ai_worker_stale_text(), '');
$worker_old = $worker_now;
unset($worker_old['revision'], $worker_old['model']);
update_option('skyphusion_ai_worker', $worker_old, false);
expect('a deploy with no revision reads as behind', skyphusion_ai_worker_stale_text() !== '', true);
update_option('skyphusion_ai_worker', array_merge($worker_now, array('revision' => 0)), false);
expect('an older revision reads as behind', skyphusion_ai_worker_stale(), true);
// Issue #303. The live Worker of 0.9.1 has revision 1 and old code.
update_option('skyphusion_ai_worker', array_merge($worker_now, array('revision' => 1)), false);
expect('revision 1 reads as behind', skyphusion_ai_worker_stale_text() !== '', true);
// Issues #354 and #376. The Worker of 0.9.4 still answers, and reads as behind.
update_option('skyphusion_ai_worker', array_merge($worker_now, array('revision' => 2)), false);
expect('revision 2 reads as behind and stays in use', array(skyphusion_ai_worker_stale_text() !== '', skyphusion_ai_worker_current_url() !== ''), array(true, true));
update_option('skyphusion_ai_worker', array_merge($worker_now, array('model' => '@cf/other/model')), false);
expect('another model reads as behind', skyphusion_ai_worker_stale(), true);
update_option('skyphusion_ai_worker', $worker_now, false);
// A browser sends no path in Origin. A subdirectory site keeps its path for the site calls.
expect('the origin has no path', skyphusion_ai_worker_origin('https://Shop.Example/blog'), 'https://shop.example');
expect('the origin keeps a port and drops the default one', array(skyphusion_ai_worker_origin('https://shop.example:8443/'), skyphusion_ai_worker_origin('https://shop.example:443/')), array('https://shop.example:8443', 'https://shop.example'));

// Issue #304. N21: an address with letters that are not ASCII.
expect('a host with an umlaut becomes its xn form', skyphusion_ai_worker_origin("https://b\xc3\xbccher.example/shop"), 'https://xn--bcher-kva.example');
expect('a sharp s stays itself, and does not become ss', skyphusion_ai_worker_origin("https://fa\xc3\x9f.example"), 'https://xn--fa-hia.example');
expect('capital letters give the same host', skyphusion_ai_worker_origin("https://B\xc3\x9cCHER.example"), 'https://xn--bcher-kva.example');
expect('a host that does not convert gives no origin', skyphusion_ai_worker_origin("https://a\xef\xbf\xbd.example"), '');
expect('one site key for both forms of the host', skyphusion_ai_worker_site_key("https://b\xc3\xbccher.example/x"), skyphusion_ai_worker_site_key('http://xn--bcher-kva.example/x/'));
// Issue #336. The IDN step must not give another address.
expect('a fullwidth colon gives no origin', skyphusion_ai_worker_origin("https://a.example\xef\xbc\x9a8443"), '');
expect('a fullwidth solidus gives no site key', array(skyphusion_ai_worker_origin("https://a.example\xef\xbc\x8fx"), skyphusion_ai_worker_site_key("https://a.example\xef\xbc\x8fx")), array('', ''));
expect('a percent text is not decoded', skyphusion_ai_worker_site_key("https://b\xc3\xbccher.example/%C3%BC/\xc3\xbc"), "xn--bcher-kva.example/%C3%BC/\xc3\xbc");
foreach (array(
    'https://shop.example' => 'shop.example',
    "https://b\xc3\xbccher.example" => 'xn--bcher-kva.example',
    'https://xn--bcher-kva.example' => 'xn--bcher-kva.example',
    'https://shop.example/blog/' => 'shop.example/blog',
    'https://shop.example:8443/blog' => 'shop.example:8443/blog',
    'https://[2001:DB8::1]' => '[2001:db8::1]',
    'http://[2001:db8::1]:8080/a' => '[2001:db8::1]:8080/a',
    'https://192.0.2.4' => '192.0.2.4',
) as $worker_url => $worker_want) {
    expect('the site key of a usual address: ' . $worker_url, skyphusion_ai_worker_site_key($worker_url), $worker_want);
}
// Issue #336. A saved address with no web scheme gives no site, on each request.
foreach (array('ftp://shop.example', 'shop.example', '//shop.example', '') as $worker_saved_home) {
    $GLOBALS['cfais_options']['home'] = $worker_saved_home;
    foreach (array('https://shop.example', 'http://shop.example') as $worker_url) {
        $GLOBALS['cfais_home'] = $worker_url;
        $GLOBALS['cfais_calls'] = 0;
        $worker_result = skyphusion_ai_worker_deploy();
        expect('no deploy from the saved address ' . json_encode($worker_saved_home) . ' on ' . $worker_url, array(skyphusion_ai_worker_site_url(), is_wp_error($worker_result), $GLOBALS['cfais_calls']), array('', true, 0));
    }
}
unset($GLOBALS['cfais_home']);
$GLOBALS['cfais_options']['home'] = 'https://shop.example';

// N22. Which origins can be uploaded.
foreach (array('https://shop.example', 'http://shop.example.', 'https://a_b.example:8443', 'https://192.0.2.4', 'https://[2001:db8::1]:65535') as $worker_url) {
    expect('an origin: ' . $worker_url, skyphusion_ai_worker_origin_ok($worker_url), true);
}
foreach (array('', 'https://', 'file://shop.example', "https://b\xc3\xbccher.example", 'https://shop.example/', 'https://a@shop.example', 'https://shop.example:0', 'https://shop.example:65536', 'https://shop..example', "https://shop.example\n", 'https://shop example') as $worker_url) {
    expect('not an origin: ' . json_encode($worker_url), skyphusion_ai_worker_origin_ok($worker_url), false);
}
foreach (array('shop.example', '/shop', 'https://', 'https://user@shop.example', 'https://shop.example:0', 'file://shop.example', 'https://shop example') as $worker_url) {
    $GLOBALS['cfais_home'] = $worker_url;
    $GLOBALS['cfais_calls'] = 0;
    $worker_result = skyphusion_ai_worker_deploy();
    expect('no deploy from the site address ' . $worker_url, array(is_wp_error($worker_result) && strpos($worker_result->message, 'Check it in Settings, General.') !== false, $GLOBALS['cfais_calls']), array(true, 0));
}
unset($GLOBALS['cfais_home']);
// S6. The button and WP-CLI give the same bytes. The request scheme does not count.
$worker_origin_sent = static function ($request_home, callable $run) use (&$worker_ok_bodies) {
    $GLOBALS['cfais_home'] = $request_home;
    $replies = $worker_ok_bodies;
    $origin = '';
    $GLOBALS['cfais_body_from_request'] = static function ($sent) use (&$replies, &$origin) {
        if (preg_match('/"name":"ALLOWED_ORIGIN","text":"([^"]*)"/', $sent, $found)) {
            $origin = str_replace('\\/', '/', $found[1]);
        }
        return (string) array_shift($replies);
    };
    $run();
    unset($GLOBALS['cfais_body_from_request'], $GLOBALS['cfais_home']);
    return $origin;
};
$GLOBALS['cfais_options']['home'] = 'http://shop.example';
$worker_could = $GLOBALS['cfais_can'] ?? array();
$GLOBALS['cfais_can']['manage_options'] = true;
// The live Worker is this site over http.
$worker_https_bodies = $worker_ok_bodies;
$worker_ok_bodies[0] = $worker_ok_bodies[5] = $worker_binding('http://shop.example');
expect('the settings button sends the saved scheme', $worker_origin_sent('https://shop.example', 'skyphusion_ai_worker_handle_deploy'), 'http://shop.example');
expect('WP-CLI sends the same bytes', $worker_origin_sent('http://shop.example', 'skyphusion_ai_worker_cli_deploy'), 'http://shop.example');
$worker_ok_bodies = $worker_https_bodies;
$GLOBALS['cfais_options']['home'] = 'https://shop.example';
$GLOBALS['cfais_can'] = $worker_could;
delete_transient(skyphusion_ai_worker_notice_key());

// Issue #287. N13: the secret is a secret binding, and it is nowhere else.
$worker_refused = '{"success":false,"errors":[{"message":"Refused"}]}';
$worker_first = (string) get_option('skyphusion_ai_worker', array())['secret'];
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
skyphusion_ai_worker_deploy();
$worker_second = (string) get_option('skyphusion_ai_worker', array())['secret'];
// N14. Two deploys give two values.
expect('a second deploy stores a new secret', array($worker_second !== $worker_first, preg_match('/^[a-f0-9]{32}$/', $worker_second)), array(true, 1));
// N14. A refused upload keeps the stored value. It does not send that value again.
$GLOBALS['cfais_bodies'] = $worker_live(array($worker_refused));
skyphusion_ai_worker_deploy();
$worker_sent = (string) $GLOBALS['cfais_last_request']['args']['body'];
expect('a failed upload keeps the stored secret', get_option('skyphusion_ai_worker', array())['secret'], $worker_second);
$worker_sent_at = strpos($worker_sent, "\r\n\r\n");
$worker_sent_end = strpos($worker_sent, "\r\n--", $worker_sent_at + 4);
$worker_sent_meta = json_decode(substr($worker_sent, $worker_sent_at + 4, $worker_sent_end - ($worker_sent_at + 4)), true);
$worker_secret_rows = array_values(array_filter($worker_sent_meta['bindings'], function ($row) {
    return 'BACKFILL_SECRET' === $row['name'];
}));
$worker_new_value = (string) $worker_secret_rows[0]['text'];
expect('the secret is bound as secret_text', array(count($worker_secret_rows), $worker_secret_rows[0]['type']), array(1, 'secret_text'));
expect('the upload does not resend the stored secret', strpos($worker_sent, $worker_second) === false, true);
expect('the secret value is in the upload once', substr_count($worker_sent, $worker_new_value), 1);
// N14. The upload worked and the schedule call failed. The live Worker holds the new value.
$worker_failing = $worker_ok_bodies;
$worker_failing[4] = $worker_refused;
$GLOBALS['cfais_bodies'] = $worker_failing;
$worker_late = skyphusion_ai_worker_deploy();
expect('a failed schedule call is an error', is_wp_error($worker_late), true);
expect('the new secret is stored anyway', skyphusion_ai_worker_secret() !== $worker_second && '' !== skyphusion_ai_worker_secret(), true);
expect('the old secret no longer matches', skyphusion_ai_worker_secret_matches($worker_second), false);
expect('a partial deploy saves the account id', get_option('skyphusion_ai_worker')['account_id'], 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
expect('the address stays after the failed call', skyphusion_ai_worker_url(), 'https://skyphusion-ai.example-sub.workers.dev');

// Issue #305. A second deploy while one is running makes no call.
$worker_kept = get_option('skyphusion_ai_worker', array());
$GLOBALS['cfais_locks'] = array('skyphusion_ai_worker_deploy' => 600);
$GLOBALS['cfais_calls'] = 0;
$worker_busy = skyphusion_ai_worker_deploy();
expect('a deploy during a deploy is an error', is_wp_error($worker_busy) && strpos($worker_busy->message, 'already running') !== false, true);
expect('a deploy during a deploy makes no call', $GLOBALS['cfais_calls'], 0);
expect('a refused deploy leaves the other lock in place', isset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy']), true);
$GLOBALS['cfais_locks'] = array();
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
$worker_again = skyphusion_ai_worker_deploy();
expect('a finished deploy releases the lock', array(is_wp_error($worker_again), $GLOBALS['cfais_locks']), array(false, array()));
$GLOBALS['cfais_bodies'] = $worker_live(array($worker_refused));
skyphusion_ai_worker_deploy();
expect('a failed deploy releases the lock', $GLOBALS['cfais_locks'], array());
// A secret that does not save is a failed deploy, and no later call is made.
$worker_before = get_option('skyphusion_ai_worker', array());
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
$GLOBALS['cfais_calls'] = 0;
// The write fails from the upload on.
$worker_unsaved_replies = $worker_ok_bodies;
$GLOBALS['cfais_body_from_request'] = static function ($sent) use (&$worker_unsaved_replies) {
    if ('' !== $sent) {
        $GLOBALS['cfais_option_write_fails'] = 'skyphusion_ai_worker';
    }
    return (string) array_shift($worker_unsaved_replies);
};
$worker_unsaved = skyphusion_ai_worker_deploy();
unset($GLOBALS['cfais_option_write_fails'], $GLOBALS['cfais_body_from_request']);
expect('a failed save is a failed deploy', is_wp_error($worker_unsaved) && strpos($worker_unsaved->message, 'could not save') !== false, true);
expect('a failed save stops after the upload', $GLOBALS['cfais_calls'], 2);
expect('a failed save releases the lock', $GLOBALS['cfais_locks'], array());
// The same deploy twice saves the same record except the secret.
expect('a repeat deploy is not read as a failed save', skyphusion_ai_worker_save(get_option('skyphusion_ai_worker', array())), true);
// A lost reply says what may have happened. A refusal keeps its own text.
// The settings read works, and only the upload after it is lost.
$worker_lost_upload = static function ($transport, $status, $body) use ($worker_ours) {
    $GLOBALS['cfais_body_from_request'] = static function ($sent) use ($transport, $body, $worker_ours) {
        if ('' === $sent) {
            $GLOBALS['cfais_transport_error'] = $transport;
            return $worker_ours;
        }
        return $body;
    };
    $GLOBALS['cfais_statuses'] = $transport ? array(200) : array(200, $status);
    $result = skyphusion_ai_worker_deploy();
    unset($GLOBALS['cfais_body_from_request']);
    $GLOBALS['cfais_statuses'] = array();
    $GLOBALS['cfais_transport_error'] = false;
    return $result;
};
foreach (array('a transport error' => array(true, 200), 'a server error' => array(false, 502)) as $worker_case => $worker_how) {
    $worker_lost = $worker_lost_upload($worker_how[0], $worker_how[1], $worker_refused);
    expect($worker_case . ' on the upload says the reply was lost', is_wp_error($worker_lost) && strpos($worker_lost->message, 'reply from Cloudflare was lost') !== false, true);
}
$GLOBALS['cfais_bodies'] = $worker_live(array($worker_refused));
expect('a refusal keeps the Cloudflare text', skyphusion_ai_worker_deploy()->message, 'Refused');
// A success reply that cannot be read is a lost reply too.
$GLOBALS['cfais_bodies'] = $worker_live(array('<html>Gateway</html>'));
$worker_lost = skyphusion_ai_worker_deploy();
expect('an unreadable 2xx reply says the reply was lost', is_wp_error($worker_lost) && strpos($worker_lost->message, 'reply from Cloudflare was lost') !== false, true);
// A Cloudflare error text that repeats the new secret is stripped.
$worker_echoed = '';
$GLOBALS['cfais_body_from_request'] = static function ($sent) use (&$worker_echoed, $worker_ours) {
    if ('' === $sent) {
        return $worker_ours;
    }
    preg_match('/"name":"BACKFILL_SECRET","text":"([0-9a-f]{32})"/', $sent, $found);
    $worker_echoed = isset($found[1]) ? $found[1] : '';
    return json_encode(array('success' => false, 'errors' => array(array('message' => 'Bad binding ' . $worker_echoed))));
};
$worker_told = skyphusion_ai_worker_deploy();
unset($GLOBALS['cfais_body_from_request']);
expect('the echo test saw the new secret', strlen($worker_echoed), 32);
expect('the new secret is stripped from the error text', $worker_told->message, 'Bad binding ');
update_option('skyphusion_ai_worker', $worker_kept, false);

// Issue #294. Remove the Worker.
$worker_gone = '{"success":true,"result":null}';
$worker_none = '{"success":false,"errors":[{"code":10007,"message":"This Worker does not exist on your account."}]}';
$worker_legacy = array('url' => 'https://skyphusion-ai.example-sub.workers.dev', 'secret' => str_repeat('a', 32));
$worker_record = $worker_legacy + array('account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$worker_remove = static function (array $bodies, array $statuses = array()) use ($worker_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
    $GLOBALS['cfais_bodies'] = $bodies;
    $GLOBALS['cfais_statuses'] = $statuses;
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_request_urls'] = array();
    $result = skyphusion_ai_worker_remove();
    $GLOBALS['cfais_statuses'] = array();
    return $result;
};
$worker_script_url = 'https://api.cloudflare.com/client/v4/accounts/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/workers/scripts/skyphusion-ai';

expect('a removal returns true', $worker_remove(array($worker_ours, $worker_gone)), true);
expect('a removal reads the settings, then deletes the script', $GLOBALS['cfais_request_urls'], array($worker_script_url . '/settings', $worker_script_url));
expect('the second call is the delete', $GLOBALS['cfais_last_request']['args']['method'], 'DELETE');
expect('a removal clears the record', get_option('skyphusion_ai_worker', array()), array());
expect('a removal releases the lock', $GLOBALS['cfais_locks'], array());

expect('a script that is not there is removed', $worker_remove(array($worker_none), array(404)), true);
expect('no delete follows a missing script', $GLOBALS['cfais_calls'], 1);
expect('a missing script clears the record', get_option('skyphusion_ai_worker', array()), array());
expect('a script gone before the delete is removed', $worker_remove(array($worker_ours, $worker_none), array(200, 404)), true);
expect('that also clears the record', get_option('skyphusion_ai_worker', array()), array());

// Issue #394. A failed first read shows fixed text and the code only.
$worker_unread = 'The plugin could not read the Worker on this account';
$worker_keeps = array(
    'a refused read' => array(array($worker_refused), array(403), 1, $worker_unread . ', with error code 403. Nothing was deleted.'),
    'a 404 with another code' => array(array('{"success":false,"errors":[{"code":7003,"message":"Refused ZZMARK"}]}'), array(404), 1, $worker_unread . ', with error code 7003. Nothing was deleted.'),
    'a read reply with no status' => array(array($worker_refused), array(0), 1, $worker_unread . '. Nothing was deleted.'),
);
foreach ($worker_keeps as $worker_case => $worker_how) {
    $worker_result = $worker_remove($worker_how[0], $worker_how[1]);
    expect($worker_case . ' is an error with the reason', is_wp_error($worker_result) && 0 === strpos($worker_result->message, $worker_how[3]), true);
    expect($worker_case . ' shows no Cloudflare text', 1 === preg_match('/ZZMARK|Refused|code 0/', $worker_result->message), false);
    expect($worker_case . ' names the forget control', strpos($worker_result->message, 'Forget this Worker') !== false, true);
    expect($worker_case . ' keeps the record', get_option('skyphusion_ai_worker', array()), $worker_record);
    expect($worker_case . ' stops there', $GLOBALS['cfais_calls'], $worker_how[2]);
    expect($worker_case . ' releases the lock', $GLOBALS['cfais_locks'], array());
}

// Issue #343, S4. A refused delete shows fixed text and the code only.
foreach (array('a Cloudflare code' => array('{"success":false,"errors":[{"code":10000,"message":"Authentication error ZZMARK"}]}', 'error code 10000.'), 'no code' => array($worker_refused, 'error code 403.')) as $worker_case => $worker_how) {
    $worker_result = $worker_remove(array($worker_ours, $worker_how[0]), array(200, 403));
    expect('a refused delete with ' . $worker_case . ' names it', is_wp_error($worker_result) && 0 === strpos($worker_result->message, 'Cloudflare refused the delete, with ' . $worker_how[1]), true);
    expect('a refused delete with ' . $worker_case . ' shows no Cloudflare text', 1 === preg_match('/ZZMARK|Refused/', $worker_result->message), false);
    expect('a refused delete with ' . $worker_case . ' keeps the record and reads no more', array(get_option('skyphusion_ai_worker', array()), $GLOBALS['cfais_calls']), array($worker_record, 2));
}

// Issue #394. A delete with no code does not name code 0.
$worker_result = $worker_remove(array($worker_ours, $worker_refused), array(200, 0));
expect('a delete with no error code says so', is_wp_error($worker_result) && 0 === strpos($worker_result->message, 'The plugin could not confirm the delete, and got no error code.'), true);
expect('a delete with no error code names no code 0', strpos($worker_result->message, 'code 0'), false);

// Issue #343, threat model N13. The reply to the delete is lost, so the Worker
// is read again, and once more after a wait when the first read does not settle
// it. Only a missing script counts as removed. Each read is array(body, status),
// or null when it gets no reply.
$worker_waits = array();
$GLOBALS['skyphusion_ai_worker_pause'] = static function ($seconds) use (&$worker_waits) {
    $worker_waits[] = array($seconds, $GLOBALS['cfais_calls']);
};
$worker_lost_delete = static function (array $reads, array $lost = array('transport')) use ($worker_remove, $worker_ours, &$worker_waits) {
    $worker_waits = array();
    $seen = 0;
    $GLOBALS['cfais_after_request'] = static function ($url, $args) use (&$seen, $reads, $lost) {
        $seen++;
        // Call 1 reads the settings, call 2 deletes, and the reads follow.
        $dead = ('DELETE' === $args['method'] && array('transport') === $lost) || (3 <= $seen && null === ($reads[$seen - 3] ?? null));
        return $dead ? new WP_Error('http_request_failed', 'ZZMARK') : null;
    };
    $bodies = array($worker_ours);
    $statuses = array(200);
    if (array('transport') !== $lost) {
        $bodies[] = $lost[1];
        $statuses[] = $lost[0];
    }
    foreach (array_filter($reads) as $read) {
        $bodies[] = $read[0];
        $statuses[] = $read[1];
    }
    $result = $worker_remove($bodies, $statuses);
    unset($GLOBALS['cfais_after_request']);
    return $result;
};
// The message of 10222 is not known, so the stand-in has none of its own.
$worker_missing_read = array($worker_none, 404);
$worker_10222_read = array('{"success":false,"errors":[{"code":10222,"message":"ZZMARK"}]}', 404);
$worker_same_read = array($worker_ours, 200);
$worker_other_read = array($worker_binding('https://other.example'), 200);
$worker_one_read = array($worker_script_url . '/settings', $worker_script_url, $worker_script_url . '/settings');
$worker_two_reads = array_merge($worker_one_read, array($worker_script_url . '/settings'));
foreach (array('no reply' => array('transport'), 'a 502' => array(502, $worker_refused), 'an unreadable 200' => array(200, '<html>Gateway</html>')) as $worker_case => $worker_lost_how) {
    expect('a delete with ' . $worker_case . ' and a Worker that is gone is removed', $worker_lost_delete(array($worker_missing_read), $worker_lost_how), true);
    expect('a delete with ' . $worker_case . ' is read once, with no wait', array($GLOBALS['cfais_request_urls'], $worker_waits, get_option('skyphusion_ai_worker', array())), array($worker_one_read, array(), array()));
}
foreach (array('10222' => $worker_10222_read, 'a live Worker' => $worker_same_read, 'no reply' => null, 'a server error' => array($worker_refused, 503)) as $worker_case => $worker_first) {
    expect('a lost delete, then ' . $worker_case . ', then 10007 is removed', $worker_lost_delete(array($worker_first, $worker_missing_read)), true);
    expect('after ' . $worker_case . ' there is one wait and one more read', array($GLOBALS['cfais_request_urls'], $worker_waits, get_option('skyphusion_ai_worker', array())), array($worker_two_reads, array(array(2, 3)), array()));
}
$worker_after = array(
    'no reply twice' => array(null, null, 'The Worker may be deleted.'),
    '10222 twice' => array($worker_10222_read, $worker_10222_read, 'The Worker may be deleted.'),
    'a server error twice' => array(array($worker_refused, 503), array($worker_refused, 503), 'The Worker may be deleted.'),
    'no site address twice' => array(array('{"success":true,"result":{"bindings":[]}}', 200), array('{"success":true,"result":{"bindings":[]}}', 200), 'The Worker may be deleted.'),
    'a live Worker twice' => array($worker_same_read, $worker_same_read, 'The Worker is still live.'),
    'a live Worker and no reply' => array($worker_same_read, null, 'The Worker may be deleted.'),
    '10222 and a live Worker' => array($worker_10222_read, $worker_same_read, 'The Worker is still live.'),
    '10222 and another site' => array($worker_10222_read, $worker_other_read, 'now serves another site, other.example. The plugin cannot tell if the delete worked.'),
);
foreach ($worker_after as $worker_case => $worker_how) {
    $worker_result = $worker_lost_delete(array($worker_how[0], $worker_how[1]));
    expect('a lost delete then ' . $worker_case . ' says so', is_wp_error($worker_result) && false !== strpos($worker_result->message, $worker_how[2]), true);
    expect('a lost delete then ' . $worker_case . ' shows no remote text', strpos($worker_result->message, 'ZZMARK'), false);
    expect('a lost delete then ' . $worker_case . ' keeps the record', get_option('skyphusion_ai_worker', array()), $worker_record);
    expect('a lost delete then ' . $worker_case . ' waits once and reads twice', array($GLOBALS['cfais_request_urls'], $worker_waits), array($worker_two_reads, array(array(2, 3))));
    expect('a lost delete then ' . $worker_case . ' releases the lock', $GLOBALS['cfais_locks'], array());
}
$worker_result = $worker_lost_delete(array($worker_other_read, $worker_other_read));
expect('a lost delete then another site does not say that nothing was removed', stripos($worker_result->message, 'not removed'), false);
expect('a lost delete then another site is not confirmed', $worker_result->get_error_code(), 'skyphusion_ai_worker_unconfirmed');
$worker_result = $worker_lost_delete(array($worker_other_read, $worker_missing_read));
expect('another site on the first read is named', is_wp_error($worker_result) && false !== strpos($worker_result->message, 'serves another site, other.example.'), true);
expect('another site on the first read gets no wait and no second read', array($GLOBALS['cfais_request_urls'], $worker_waits, get_option('skyphusion_ai_worker', array())), array($worker_one_read, array(), $worker_record));

$worker_result = $worker_remove(array($worker_binding('https://other.example'), $worker_gone));
expect('another site is named', is_wp_error($worker_result) && strpos($worker_result->message, 'another site, other.example.') !== false, true);
expect('another site is not deleted', $GLOBALS['cfais_calls'], 1);
expect('the other site refusal names the forget control', strpos($worker_result->message, 'Forget this Worker') !== false, true);
expect('another site keeps the record', get_option('skyphusion_ai_worker', array()), $worker_record);
$worker_result = $worker_remove(array($worker_binding($worker_home . '/second'), $worker_gone));
expect('a second site in a subdirectory is another site', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 1));
$worker_result = $worker_remove(array('{"success":true,"result":{"bindings":[]}}', $worker_gone));
expect('a script with no site address is not deleted', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 1));
expect('the same site on the other scheme is removed', $worker_remove(array($worker_binding(str_replace('https://', 'http://', $worker_home)), $worker_gone)), true);

$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
$GLOBALS['cfais_option_delete_fails'] = 'skyphusion_ai_worker';
$GLOBALS['cfais_bodies'] = array($worker_ours, $worker_gone);
$worker_result = skyphusion_ai_worker_remove();
unset($GLOBALS['cfais_option_delete_fails']);
expect('a record that does not clear is an error', is_wp_error($worker_result) && strpos($worker_result->message, 'could not clear') !== false, true);

unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
$GLOBALS['cfais_bodies'] = array($worker_ours, $worker_gone);
$GLOBALS['cfais_calls'] = 0;
expect('a removal runs with no saved address', array(skyphusion_ai_worker_remove(), $GLOBALS['cfais_calls']), array(true, 2));

$GLOBALS['cfais_locks'] = array('skyphusion_ai_worker_deploy' => 600);
$worker_result = $worker_remove(array($worker_ours, $worker_gone));
expect('a removal during a deploy makes no call', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 0));
expect('a removal during a deploy keeps the lock', isset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy']), true);
$GLOBALS['cfais_locks'] = array();

// The account the Worker was deployed to.
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
skyphusion_ai_worker_deploy();
expect('a deploy saves the account id', get_option('skyphusion_ai_worker')['account_id'], 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
expect('a deploy saves the site key', get_option('skyphusion_ai_worker')['site_key'] ?? '', 'shop.example');
expect('a deploy saves the site address', get_option('skyphusion_ai_worker')['site_url'] ?? '', skyphusion_ai_worker_saved_home());
$worker_other_account = str_repeat('b', 32);
$worker_elsewhere = array_merge($worker_record, array('account_id' => $worker_other_account));
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_elsewhere;
$GLOBALS['cfais_bodies'] = array($worker_ours, $worker_gone);
$GLOBALS['cfais_calls'] = 0;
$worker_result = skyphusion_ai_worker_remove();
expect('another account is an error that names it', is_wp_error($worker_result) && strpos($worker_result->message, $worker_other_account) !== false, true);
expect('another account gets no call', $GLOBALS['cfais_calls'], 0);
expect('the account refusal names the forget control', strpos($worker_result->message, 'wp skyphusion-ai worker forget') !== false, true);
expect('another account keeps the record', get_option('skyphusion_ai_worker', array()), $worker_elsewhere);
expect('another account releases the lock', $GLOBALS['cfais_locks'], array());
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record + array('account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$GLOBALS['cfais_bodies'] = array($worker_ours, $worker_gone);
expect('the saved account is removed from', skyphusion_ai_worker_remove(), true);

// A record from an older version has an address and no account id. It can be on
// another account, so its workers.dev name is compared first.
$worker_name = static function ($name) {
    return json_encode(array('success' => true, 'result' => array('subdomain' => $name)));
};
$worker_subdomain_url = 'https://api.cloudflare.com/client/v4/accounts/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/workers/subdomain';
$worker_legacy_run = static function ($action, array $record, array $bodies, array $statuses = array()) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $record;
    $GLOBALS['cfais_bodies'] = $bodies;
    $GLOBALS['cfais_statuses'] = $statuses;
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_request_urls'] = array();
    $result = 'remove' === $action ? skyphusion_ai_worker_remove() : skyphusion_ai_worker_deploy();
    $GLOBALS['cfais_statuses'] = array();
    return $result;
};
$worker_offsite = array('url' => 'https://assistant.shop.example', 'secret' => str_repeat('a', 32));
$worker_refusals = array(
    // The second body would be read as a missing script, or as a finished upload.
    'another subdomain' => array($worker_legacy, array($worker_name('other-sub'), $worker_none), array(200, 404), 1),
    'a failed subdomain read' => array($worker_legacy, array($worker_refused, $worker_none), array(403, 404), 1),
    'an empty subdomain' => array($worker_legacy, array($worker_gone, $worker_none), array(200, 404), 1),
    'an address off workers.dev' => array($worker_offsite, array($worker_name('example-sub'), $worker_none), array(200, 404), 0),
);
foreach (array('remove', 'deploy') as $worker_action) {
    foreach ($worker_refusals as $worker_case => $worker_how) {
        $worker_result = $worker_legacy_run($worker_action, $worker_how[0], $worker_how[1], $worker_how[2]);
        $worker_why = is_wp_error($worker_result) ? $worker_result->message : '';
        $worker_label = 'an older record, ' . $worker_action . ', ' . $worker_case;
        expect($worker_label . ': refused', is_wp_error($worker_result), true);
        expect($worker_label . ': names the account and Forget', strpos($worker_why, 'account aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa') !== false && strpos($worker_why, 'Forget this Worker') !== false, true);
        expect($worker_label . ': keeps the record', get_option('skyphusion_ai_worker', array()), $worker_how[0]);
        expect($worker_label . ': only the name is read', $GLOBALS['cfais_request_urls'], $worker_how[3] ? array($worker_subdomain_url) : array());
        expect($worker_label . ': releases the lock', $GLOBALS['cfais_locks'], array());
    }
}
expect('an older record on this account is removed', $worker_legacy_run('remove', $worker_legacy, array($worker_name('example-sub'), $worker_ours, $worker_gone)), true);
expect('after the name, the settings and the delete', $GLOBALS['cfais_request_urls'], array($worker_subdomain_url, $worker_script_url . '/settings', $worker_script_url));
$worker_result = $worker_legacy_run('deploy', $worker_legacy, array_merge(array($worker_name('example-sub')), $worker_ok_bodies));
expect('an older record on this account deploys', is_wp_error($worker_result), false);
expect('the deploy reads the name before the upload', $GLOBALS['cfais_request_urls'][0] ?? '', $worker_subdomain_url);
expect('the deploy then saves the account id', get_option('skyphusion_ai_worker')['account_id'], 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
$GLOBALS['cfais_request_urls'] = array();
skyphusion_ai_worker_deploy();
expect('with no record a deploy starts at the settings read', $GLOBALS['cfais_request_urls'][0] ?? '', $worker_script_url . '/settings');
// The command names the account too.
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
$GLOBALS['cfais_bodies'] = array($worker_ours, $worker_gone);
$GLOBALS['cfais_cli_success'] = '';
skyphusion_ai_worker_cli_remove();
expect('the command names the account it removed from', $GLOBALS['cfais_cli_success'], 'The Worker is not on Cloudflare account aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa now.');

// The reply to a first upload can be lost while the Worker is live. The account
// id alone is saved, so the Worker stays tracked.
$worker_account = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$worker_only_account = array('account_id' => $worker_account);
$worker_lose = static function ($transport, $status, $body) use ($worker_lost_upload) {
    return $worker_lost_upload($transport, $status, $body);
};
$worker_losses = array(
    'a transport error' => array(true, 200, $worker_refused),
    'a server error' => array(false, 502, $worker_refused),
    'an unreadable reply' => array(false, 200, '<html>Gateway</html>'),
);
foreach ($worker_losses as $worker_case => $worker_how) {
    unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
    $worker_result = $worker_lose($worker_how[0], $worker_how[1], $worker_how[2]);
    expect('a first deploy with ' . $worker_case . ' is an error', is_wp_error($worker_result) && strpos($worker_result->message, 'reply from Cloudflare was lost') !== false, true);
    expect('a first deploy with ' . $worker_case . ' saves only the account id', get_option('skyphusion_ai_worker', array()), $worker_only_account);
}
foreach (array('an older record' => $worker_legacy, 'a full record' => $worker_record) as $worker_case => $worker_kept_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_kept_record;
    // The older record reads the workers.dev name before the upload.
    $GLOBALS['cfais_bodies'] = isset($worker_kept_record['account_id']) ? $worker_live(array('<html></html>')) : array($worker_name('example-sub'), $worker_ours, '<html></html>');
    skyphusion_ai_worker_deploy();
    expect('a lost reply leaves ' . $worker_case . ' unchanged', get_option('skyphusion_ai_worker', array()), $worker_kept_record);
}
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
$GLOBALS['cfais_bodies'] = $worker_live(array($worker_refused));
$GLOBALS['cfais_statuses'] = array(200, 400);
skyphusion_ai_worker_deploy();
$GLOBALS['cfais_statuses'] = array();
expect('a refused first upload saves nothing', get_option('skyphusion_ai_worker', array()), array());
// The rest of the plugin copes with a record that has only the account id.
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_only_account;
expect('it has no address and no secret, so search, the hourly task and the chat stay off', array(skyphusion_ai_worker_url(), skyphusion_ai_worker_secret(), skyphusion_ai_worker_stale()), array('', '', false));
ob_start();
skyphusion_ai_worker_render();
$worker_screen = (string) ob_get_clean();
expect('the screen names the account and no address', strpos($worker_screen, 'Cloudflare account: ' . $worker_account . '. Address: not saved.') !== false, true);
$worker_result = skyphusion_ai_worker_forget();
expect('forget says the address was not saved', is_string($worker_result) && strpos($worker_result, 'Address: not saved.') !== false, true);
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
$GLOBALS['cfais_request_urls'] = array();
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_only_account;
expect('a second deploy on the same account works', is_wp_error(skyphusion_ai_worker_deploy()), false);
expect('it has no address to compare, so it starts at the settings read', $GLOBALS['cfais_request_urls'][0] ?? '', $worker_script_url . '/settings');
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('account_id' => str_repeat('b', 32));
$GLOBALS['cfais_calls'] = 0;
expect('a deploy on another account is refused', array(is_wp_error(skyphusion_ai_worker_deploy()), $GLOBALS['cfais_calls']), array(true, 0));
expect('a missing script clears it', $worker_legacy_run('remove', $worker_only_account, array($worker_none), array(404)), true);
expect('the record is then gone', get_option('skyphusion_ai_worker', array()), array());

// A deploy to another account is refused, so the old Worker stays tracked.
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_elsewhere;
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
$GLOBALS['cfais_calls'] = 0;
$worker_result = skyphusion_ai_worker_deploy();
expect('a deploy to another account is refused', is_wp_error($worker_result), true);
$worker_why = is_wp_error($worker_result) ? $worker_result->message : '';
expect('the deploy refusal names the saved account', strpos($worker_why, $worker_other_account) !== false, true);
expect('the deploy refusal says to remove that Worker first', strpos($worker_why, 'Remove that Worker first') !== false, true);
expect('the deploy refusal names the forget control', strpos($worker_why, 'Forget this Worker') !== false, true);
expect('a refused deploy makes no Cloudflare call', $GLOBALS['cfais_calls'], 0);
expect('a refused deploy keeps the record', get_option('skyphusion_ai_worker', array()), $worker_elsewhere);
expect('a refused account releases the lock', $GLOBALS['cfais_locks'], array());

// Forget this Worker. No Cloudflare call.
$GLOBALS['cfais_calls'] = 0;
$worker_result = skyphusion_ai_worker_forget();
$worker_said = is_string($worker_result) ? $worker_result : '';
expect('forget says it does not stop a live Worker', strpos($worker_said, 'does not stop a live Worker') !== false, true);
expect('forget names the account and address', strpos($worker_said, $worker_other_account) !== false && strpos($worker_said, $worker_record['url']) !== false, true);
expect('forget says where to delete the Worker', strpos($worker_said, 'Cloudflare dashboard') !== false, true);
expect('forget says what to check before private posts', strpos($worker_said, 'Before you include private posts, check') !== false, true);
expect('forget makes no Cloudflare call', $GLOBALS['cfais_calls'], 0);
expect('forget clears the record', get_option('skyphusion_ai_worker', array()), array());
expect('forget releases the lock', $GLOBALS['cfais_locks'], array());
$worker_result = skyphusion_ai_worker_forget();
expect('forget with no record is an error', is_wp_error($worker_result), true);
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('secret' => str_repeat('a', 32));
$worker_result = skyphusion_ai_worker_forget();
expect('an older partial record says what is not saved', is_string($worker_result) && strpos($worker_result, 'Cloudflare account: not saved. Address: not saved.') !== false, true);
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
$GLOBALS['cfais_locks'] = array('skyphusion_ai_worker_deploy' => 600);
$worker_result = skyphusion_ai_worker_forget();
expect('forget during a deploy keeps the record', array(is_wp_error($worker_result), get_option('skyphusion_ai_worker', array())), array(true, $worker_record));
expect('forget during a deploy keeps the lock', isset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy']), true);
$GLOBALS['cfais_locks'] = array();
$GLOBALS['cfais_option_delete_fails'] = 'skyphusion_ai_worker';
$worker_result = skyphusion_ai_worker_forget();
unset($GLOBALS['cfais_option_delete_fails']);
expect('a forget that does not clear is an error', is_wp_error($worker_result) && strpos($worker_result->message, 'could not clear') !== false, true);

// The forget button: same capability and nonce rules, and a required tick.
$worker_forget_press = static function ($tick) use ($worker_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
    $_POST = $tick ? array('skyphusion_ai_worker_forget_confirm' => '1') : array();
    skyphusion_ai_worker_handle_forget();
    $_POST = array();
    return get_option('skyphusion_ai_worker', array());
};
ob_start();
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_elsewhere;
skyphusion_ai_worker_render();
$worker_screen = (string) ob_get_clean();
expect('the screen offers to forget', strpos($worker_screen, 'value="skyphusion_ai_worker_forget"') !== false, true);
expect('the tick is required', strpos($worker_screen, 'name="skyphusion_ai_worker_forget_confirm" value="1" required') !== false, true);
expect('the control names the account and address', strpos($worker_screen, $worker_other_account) !== false && strpos($worker_screen, $worker_record['url']) !== false, true);
expect('the control says a live Worker is not stopped', strpos($worker_screen, 'does not stop a live Worker') !== false, true);
expect('the control says what to check before private posts', strpos($worker_screen, 'Before you include private posts, check') !== false, true);
unset($GLOBALS['cfais_can']['manage_options']);
expect('forget needs manage_options', $worker_forget_press(true), $worker_record);
$GLOBALS['cfais_can']['manage_options'] = true;
$GLOBALS['cfais_bad_nonce'] = true;
$worker_nonce = '';
try {
    $worker_forget_press(true);
} catch (RuntimeException $error) {
    $worker_nonce = $error->getMessage();
}
unset($GLOBALS['cfais_bad_nonce']);
$_POST = array();
expect('a bad nonce forgets nothing', array($worker_nonce, get_option('skyphusion_ai_worker', array())), array('bad_nonce', $worker_record));
expect('forget has its own nonce', end($GLOBALS['cfais_nonce_actions']), 'skyphusion_ai_worker_forget');
expect('forget needs the tick', $worker_forget_press(false), $worker_record);
ob_start();
skyphusion_ai_worker_render();
expect('the screen says to tick the box', strpos((string) ob_get_clean(), 'Tick the box first.') !== false, true);
$GLOBALS['cfais_calls'] = 0;
expect('a confirmed forget clears the record', $worker_forget_press(true), array());
expect('the button makes no Cloudflare call', $GLOBALS['cfais_calls'], 0);
ob_start();
skyphusion_ai_worker_render();
$worker_screen = (string) ob_get_clean();
expect('the screen reports the forget', strpos($worker_screen, 'The saved Worker record is cleared.') !== false, true);
expect('no record means no forget control', strpos($worker_screen, 'value="skyphusion_ai_worker_forget"') === false, true);

// The button: the same capability and nonce rules as the deploy.
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_can']['manage_options']);
skyphusion_ai_worker_handle_remove();
expect('the button needs manage_options', $GLOBALS['cfais_calls'], 0);
$GLOBALS['cfais_can']['manage_options'] = true;
$GLOBALS['cfais_bad_nonce'] = true;
$worker_nonce = '';
try {
    skyphusion_ai_worker_handle_remove();
} catch (RuntimeException $error) {
    $worker_nonce = $error->getMessage();
}
unset($GLOBALS['cfais_bad_nonce']);
expect('a bad nonce removes nothing', array($worker_nonce, $GLOBALS['cfais_calls']), array('bad_nonce', 0));
expect('the removal has its own nonce', end($GLOBALS['cfais_nonce_actions']), 'skyphusion_ai_worker_remove');
ob_start();
skyphusion_ai_worker_render();
expect('the screen offers the removal', strpos((string) ob_get_clean(), 'value="skyphusion_ai_worker_remove"') !== false, true);
$GLOBALS['cfais_bodies'] = array($worker_refused);
$GLOBALS['cfais_statuses'] = array(403);
skyphusion_ai_worker_handle_remove();
ob_start();
skyphusion_ai_worker_render();
expect('the screen shows why the removal failed', strpos((string) ob_get_clean(), 'The Worker was not removed. The plugin could not read the Worker on this account, with error code 403.') !== false, true);
// Issue #343. The screen must not say "not removed" when that is not known.
$GLOBALS['cfais_bodies'] = array($worker_ours);
$GLOBALS['cfais_statuses'] = array(200);
$worker_seen = 0;
$GLOBALS['cfais_after_request'] = static function () use (&$worker_seen) {
    return 1 < ++$worker_seen ? new WP_Error('http_request_failed', 'lost') : null;
};
skyphusion_ai_worker_handle_remove();
unset($GLOBALS['cfais_after_request']);
$GLOBALS['cfais_statuses'] = array();
ob_start();
skyphusion_ai_worker_render();
$worker_unsure_screen = (string) ob_get_clean();
expect('the screen says the Worker may be deleted', strpos($worker_unsure_screen, 'The Worker may be deleted. Select Remove the Worker again.') !== false, true);
expect('that screen does not say it was not removed', strpos($worker_unsure_screen, 'The Worker was not removed.'), false);
// Issue #394. A delete with no error code does not say that the Worker stayed.
$GLOBALS['cfais_bodies'] = array($worker_ours, $worker_refused);
$GLOBALS['cfais_statuses'] = array(200, 0);
skyphusion_ai_worker_handle_remove();
$GLOBALS['cfais_statuses'] = array();
ob_start();
skyphusion_ai_worker_render();
$worker_nocode_screen = (string) ob_get_clean();
expect('the screen says the delete with no code is not confirmed', strpos($worker_nocode_screen, 'The plugin could not confirm the delete, and got no error code.') !== false, true);
expect('the screen of a delete with no code does not say it was not removed', strpos($worker_nocode_screen, 'The Worker was not removed.'), false);
unset($GLOBALS['skyphusion_ai_worker_pause']);
$GLOBALS['cfais_bodies'] = array($worker_ours, $worker_gone);
skyphusion_ai_worker_handle_remove();
ob_start();
skyphusion_ai_worker_render();
$worker_screen = (string) ob_get_clean();
expect('the screen says which account the Worker left', strpos($worker_screen, 'The Worker is not on Cloudflare account aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa now.') !== false, true);
expect('the button stays while credentials are saved', strpos($worker_screen, 'value="skyphusion_ai_worker_remove"') !== false, true);
$worker_key = getenv('CLOUDFLARE_API_KEY');
putenv('CLOUDFLARE_API_KEY');
$worker_stored_key = $GLOBALS['cfais_stored'];
$GLOBALS['cfais_calls'] = 0;
if (array() === skyphusion_ai_worker_credentials()) {
    ob_start();
    skyphusion_ai_worker_render();
    expect('no record and no credentials means no removal button', strpos((string) ob_get_clean(), 'skyphusion_ai_worker_remove') === false, true);
    $worker_result = skyphusion_ai_worker_remove();
    expect('a removal with no credentials makes no call', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 0));
} else {
    expect('the test can run with no credentials', false, true);
}
putenv('CLOUDFLARE_API_KEY=' . $worker_key);

// Uninstall, in its own process with no plugin loaded.
$worker_uninstall_run = static function ($case) {
    $lines = array();
    $code = 1;
    $off = str_starts_with($case, 'nointl') ? ' -d disable_functions=idn_to_ascii' : ('network_slow' === $case ? ' -d disable_functions=microtime' : '');
    exec(escapeshellarg(PHP_BINARY) . $off . ' ' . escapeshellarg(__DIR__ . '/worker-uninstall.php') . ' ' . escapeshellarg($case) . ' 2>&1', $lines, $code);
    $result = json_decode((string) end($lines), true);
    if (0 !== $code || !is_array($result)) {
        fwrite(STDERR, implode("\n", $lines) . "\n");
        return array('calls' => array(), 'commands' => array(), 'options' => array('did not run'));
    }
    return $result;
};
$worker_ran = $worker_uninstall_run('ours');
expect('uninstall reads, then deletes', array_column($worker_ran['calls'], 'method'), array('GET', 'DELETE'));
expect('uninstall waits five seconds a call', array_column($worker_ran['calls'], 'timeout'), array(5, 5));
expect('uninstall removes the Worker before the settings', array_column($worker_ran['calls'], 'settings_saved'), array(true, true));
expect('uninstall removes the Worker before the saved token', array_column($worker_ran['calls'], 'token_saved'), array(true, true));
expect('uninstall still clears the options', $worker_ran['options'], array());
expect('uninstall deletes the token that Connectors saved for this plugin', in_array('connectors_ai_skyphusion_ai_api_key', $worker_ran['options'], true), false);
$worker_ran = $worker_uninstall_run('loaded_self');
expect('uninstall with this copy still loaded removes the Worker', array_column($worker_ran['calls'], 'method'), array('GET', 'DELETE'));
expect('uninstall with this copy still loaded clears the options and the token', $worker_ran['options'], array());
$worker_ran = $worker_uninstall_run('other_connector');
expect('uninstall keeps the token of another provider', $worker_ran['options'], array('connectors_ai_cloudflare_api_key'));
expect('the removal is a WP-CLI command', in_array('skyphusion-ai worker remove', $worker_ran['commands'], true), true);
expect('forget is a WP-CLI command', in_array('skyphusion-ai worker forget', $worker_ran['commands'], true), true);
foreach (array('other_site' => 1, 'unreachable' => 1, 'throws' => 1, 'no_credentials' => 0) as $worker_case => $worker_count) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('uninstall, ' . $worker_case . ': calls', count($worker_ran['calls']), $worker_count);
    expect('uninstall, ' . $worker_case . ': the delete finishes', $worker_ran['options'], array());
}

// Issues #485 and #502. Another copy is active on this site, loaded or only in the list. Uninstall deletes nothing here.
$worker_site_data = array('skyphusion_ai_settings', 'skyphusion_ai_worker', 'skyphusion_ai_worker_deploy.lock', 'skyphusion_ai_worker_pending', 'skyphusion_ai_embed_removed_at', 'skyphusion_ai_embed_site', 'skyphusion_ai_embed_unremoved_5_abc', 'skyphusion_ai_embed_confirmed_site', 'skyphusion_ai_embed_moved_from', 'skyphusion_ai_embed_copied_indexes', 'connectors_ai_skyphusion_ai_api_key');
foreach (array('loaded' => array(), 'other_copy_listed' => array('active_plugins')) as $worker_case => $worker_more) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('#485 ' . $worker_case . ': the site keeps its Worker, token, settings, record and events', array($worker_ran['calls'], $worker_ran['options'], $worker_ran['cleared'] ?? null, $worker_ran['transients'] ?? null), array(array(), array_merge($worker_site_data, $worker_more), array(), array()));
}
// An entry with no file is not a copy.
$worker_ran = $worker_uninstall_run('listed_gone');
expect('#502 an entry without a file does not stop the delete', array(array_column($worker_ran['calls'], 'method'), $worker_ran['options']), array(array('GET', 'DELETE'), array('active_plugins')));

// Issue 426 (N29, S4). Under a hold the uninstall removes no Worker. The delete of the plugin finishes.
foreach (array('confirmed' => array('GET', 'DELETE'), 'held' => array(), 'clearing' => array()) as $worker_case => $worker_methods) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('N29 uninstall, ' . $worker_case . ': the changes', array_values(array_diff(array_column($worker_ran['calls'], 'method'), array('GET'))), array_values(array_diff($worker_methods, array('GET'))));
    expect('N29 uninstall, ' . $worker_case . ': the delete finishes', $worker_ran['options'], array());
}

// N45. On a network, no request is sent for a site in a hold, and its waiting removals go.
foreach (array('network_held' => 0, 'network_site_held' => 2) as $worker_case => $worker_count) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('N45 uninstall, ' . $worker_case . ': the calls are those of this site only', count($worker_ran['calls']), $worker_count);
    expect('N45 uninstall, ' . $worker_case . ': the delete finishes on its own site', array($worker_ran['options'], $worker_ran['blog'] ?? 0), array(array(), 1));
    expect('N45 uninstall, ' . $worker_case . ': no waiting removal of another site is left', array_values(preg_grep('/^skyphusion_ai_embed_(unremoved|sent|count)_/', $worker_ran['other'] ?? array('skyphusion_ai_embed_unremoved_x'))), array());
    expect('N45 uninstall, ' . $worker_case . ': no saved token of another site is left', in_array('connectors_ai_skyphusion_ai_api_key', $worker_ran['other'] ?? array('connectors_ai_skyphusion_ai_api_key'), true), false);
    expect('N45 uninstall, ' . $worker_case . ': the saved address of another site goes too (issue #442)', in_array('skyphusion_ai_embed_confirmed_site', $worker_ran['other'] ?? array('skyphusion_ai_embed_confirmed_site'), true), false);
}

// Issue #467. The token is on the Connectors screen only, so the provider classes load at uninstall.
foreach (array('load_fits', 'load_old_marker', 'load_damaged_marker', 'load_future_marker', 'load_account_env', 'load_account_in_key') as $worker_case) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('#467 ' . $worker_case . ': the Worker is removed and nothing is left', array(array_column($worker_ran['calls'], 'method'), $worker_ran['options']), array(array('GET', 'DELETE'), array()));
    expect('#467 ' . $worker_case . ': one marker, with autoload off', $worker_ran['marker_saves'] ?? null, array(false));
}
foreach (array('load_second_try' => array(), 'load_unsaved_marker' => array(false), 'load_no_account' => array()) as $worker_case => $worker_saves) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('#467 ' . $worker_case . ': no class loads and no call is made', array($worker_ran['provider'] ?? null, $worker_ran['calls']), array(false, array()));
    expect('#467 ' . $worker_case . ': the delete finishes and no marker is left', array($worker_ran['options'], $worker_ran['marker_saves'] ?? null), array(array(), $worker_saves));
}

// These cases end the request. The fixture prints its state after the last step of the plugin.
$worker_uninstall_dies = static function ($case) {
    $lines = array();
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/worker-uninstall.php') . ' ' . escapeshellarg($case) . ' 2>&1', $lines, $code);
    $result = json_decode((string) end($lines), true);
    return array('died' => 0 !== $code) + (is_array($result) ? $result : array('calls' => array('did not run'), 'options' => array('did not run')));
};
$worker_token = 'connectors_ai_skyphusion_ai_api_key';
foreach (array('load_dies' => 0, 'old_marker_load_dies' => 0, 'require_dies' => 0, 'removal_dies' => 1, 'network_load_dies' => 0, 'network_require_dies' => 0) as $worker_case => $worker_count) {
    $worker_ran = $worker_uninstall_dies($worker_case);
    expect('#467 ' . $worker_case . ': the request ends and the saved token is deleted', array($worker_ran['died'], in_array($worker_token, $worker_ran['options'], true), $worker_ran['tokens'] ?? array()), array(true, false, array()));
    expect('#467 ' . $worker_case . ': the late delete makes no call and reads no token', array(count($worker_ran['calls']), $worker_ran['token_reads'] ?? null), array($worker_count, 0));
    expect('#467 ' . $worker_case . ': the Worker record stays', in_array('skyphusion_ai_worker', $worker_ran['options'], true), true);
    expect('#467 ' . $worker_case . ': a marker is left by the load only', in_array('skyphusion_ai_uninstall_load', $worker_ran['options'], true), str_ends_with($worker_case, 'load_dies'));
}
// Issue #496. After more than one day the classes load again, so the error can come back. The docs say so.
$worker_ran = $worker_uninstall_dies('old_marker_load_dies');
expect('#496 a late second try ends with the error and saves a new marker', array($worker_ran['died'], $worker_ran['marker_saves'] ?? null), array(true, array(false)));
$worker_ran = $worker_uninstall_dies('network_require_dies');
expect('#467 the late delete ends on the site where it started', array($worker_ran['token_deletes'] ?? 0, $worker_ran['blog'] ?? 0), array(3, 1));
$worker_ran = $worker_uninstall_dies('loaded_dies');
expect('#467 another loaded copy keeps its token when the request ends', array($worker_ran['died'], in_array($worker_token, $worker_ran['options'], true), $worker_ran['token_deletes'] ?? null), array(true, true, 0));
foreach (array('once' => 1, 'network_once' => 3) as $worker_case => $worker_count) {
    $worker_ran = $worker_uninstall_dies($worker_case);
    expect('#467 ' . $worker_case . ': after a normal delete the late one does nothing', array($worker_ran['died'], $worker_ran['token_deletes'] ?? null), array(false, $worker_count));
}
// The error handler of WordPress runs first. WP-CLI exits in it, and a page load does not.
foreach (array('handler_exit_load_dies' => 1, 'network_handler_exit_load_dies' => 3, 'handler_exit_require_dies' => 1, 'handler_page_load_dies' => 1, 'handler_retry_load_dies' => 2) as $worker_case => $worker_count) {
    $worker_ran = $worker_uninstall_dies($worker_case);
    expect('#467 ' . $worker_case . ': the saved token is deleted and the message does not change', array($worker_ran['died'], in_array($worker_token, $worker_ran['options'], true), $worker_ran['tokens'] ?? array(), $worker_ran['error_message'] ?? null), array(true, false, array(), 'the first error'));
    expect('#467 ' . $worker_case . ': the delete runs again only after an error in it', array($worker_ran['token_deletes'] ?? null, $worker_ran['token_reads'] ?? null, $worker_ran['calls']), array($worker_count, 0, array()));
}
// Issue #534. The late delete stops after 20 seconds. PHP runs with its own microtime() turned
// off, and each site takes eight seconds, so sites 2, 3 and 4 are in the limit.
$worker_slow = array();
exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=microtime ' . escapeshellarg(__DIR__ . '/worker-uninstall.php') . ' network_late_slow_require_dies 2>&1', $worker_slow, $worker_slow_code);
$worker_slow = json_decode((string) end($worker_slow), true);
expect('#534 the late delete stops at its limit of time, after the sites before it', array(0 !== $worker_slow_code, $worker_slow['tokens'] ?? null, $worker_slow['token_deletes'] ?? null, $worker_slow['blog'] ?? null), array(true, array(5, 6), 4, 1));

$worker_ran = $worker_uninstall_dies('handler_page_once');
expect('#467 after a normal delete the error handler deletes nothing', array($worker_ran['token_deletes'] ?? null, $worker_ran['error_message'] ?? null), array(1, 'the first error'));
$worker_ran = $worker_uninstall_run('credentials_throw');
expect('#467 an error in the credentials check does not stop the delete', array($worker_ran['calls'], $worker_ran['options']), array(array(), array()));

// Issue #442. On a network each site is clean. The data of other plugins stays.
$worker_hooks = array('skyphusion_ai_backfill_hourly', 'skyphusion_ai_embed_step_event', 'skyphusion_ai_embed_removal_event', 'skyphusion_ai_embed_hidden_event');
$worker_kept = array('other_plugin_row', '_transient_cfais_other', 'active_plugins', 'wpai_connector_approvals');
$worker_own = basename(dirname(__DIR__)) . '/skyphusion-ai.php';
$worker_ran = $worker_uninstall_run('network_full');
expect('#442 each site keeps the data of other plugins only', array($worker_ran['options'], $worker_ran['other'] ?? null, $worker_ran['third'] ?? null, $worker_ran['blog'] ?? 0), array(array(), $worker_kept, $worker_kept, 1));
expect('#442 the events of each site are cleared', $worker_ran['cleared'] ?? null, array(1 => $worker_hooks, 2 => $worker_hooks, 3 => $worker_hooks));
expect('#442 the approval of this plugin goes, and no other one', $worker_ran['approvals'] ?? null, array(array('other/other.php' => array('skyphusion-ai' => true)), array($worker_own => array('other' => false))));
expect('#442 only the approvals are saved, where they change', $worker_ran['option_saves'] ?? null, array(2 => array('wpai_connector_approvals'), 3 => array('wpai_connector_approvals')));
expect('#442 the cached answers go from each site', array(in_array('cfais_lead_abc', $worker_ran['transients'][2] ?? array(), true), in_array('cfais_lead_calls', $worker_ran['transients'][3] ?? array(), true)), array(true, true));
expect('#442 no request is sent for another site, and there is no warning about the limit', array(array_column($worker_ran['calls'], 'method'), preg_grep('/ limit of /', $worker_ran['warnings'] ?? array('the limit of'))), array(array('GET', 'DELETE'), array()));
expect('#478 a network gives one line for the Worker of each other site', array_map(static fn($text) => substr($text, 0, 22), $worker_ran['warnings'] ?? array()), array('Skyphusion AI: site 2 ', 'Skyphusion AI: site 3 '));
// Another copy is active on site 2, or in the network of site 3. That site keeps all its data.
foreach (array('network_other_copy' => array('other', 'third', 2), 'network_other_copy_wide' => array('third', 'other', 3)) as $worker_case => list($worker_used, $worker_clean, $worker_site)) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('#442 ' . $worker_case . ': a site that uses another copy keeps its data', array(count($worker_ran[$worker_used] ?? array()), $worker_ran['tokens'] ?? null, isset($worker_ran['cleared'][$worker_site]), isset($worker_ran['option_saves'][$worker_site])), array(15, array($worker_site), false, false));
    expect('#442 ' . $worker_case . ': the other one is clean', array($worker_ran[$worker_clean] ?? null, preg_grep('/ limit of /', $worker_ran['warnings'] ?? array('the limit of'))), array($worker_kept, array()));
    // The Worker of a site that keeps its data is not named.
    expect('#478 ' . $worker_case . ': only the clean site is named', array_map(static fn($text) => substr($text, 0, 22), array_values(preg_grep('/ had a saved Worker,/', $worker_ran['warnings'] ?? array()))), array('Skyphusion AI: site ' . (5 - $worker_site) . ' '));
}
// Another copy is active on this site and on site 2. These two keep all their data. Site 3 has no other copy.
$worker_site_data = array_merge($worker_site_data, array('active_plugins', 'skyphusion_ai_embed_sent_abc_9', 'skyphusion_ai_embed_count_1'));
foreach (array('network_other_copy_loaded', 'network_other_copy_listed') as $worker_case) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('#485 ' . $worker_case . ': only the site with no other copy loses its data', array($worker_ran['calls'], $worker_ran['options'], $worker_ran['tokens'] ?? null, count($worker_ran['other'] ?? array()), $worker_ran['third'] ?? null, array_keys($worker_ran['cleared'] ?? array())), array(array(), $worker_site_data, array(2, 1), 15, $worker_kept, array(3)));
    expect('#478 ' . $worker_case . ': the Worker of the clean site is named, and no other one', array_map(static fn($text) => substr($text, 0, 22), array_values(preg_grep('/ had a saved Worker,/', $worker_ran['warnings'] ?? array()))), array('Skyphusion AI: site 3 '));
}
// The loaded copy is in no list, so a must-use plugin can load it on each site. In the second case the list names another one.
foreach (array('network_must_use', 'network_must_use_other_copy') as $worker_case) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('#500 ' . $worker_case . ': no site loses data', array($worker_ran['calls'], count($worker_ran['options']), $worker_ran['tokens'] ?? null, count($worker_ran['other'] ?? array()), count($worker_ran['third'] ?? array()), $worker_ran['cleared'] ?? null, preg_grep('/ had a saved Worker,/', $worker_ran['warnings'] ?? array(' had a saved Worker,'))), array(array(), 'network_must_use' === $worker_case ? 13 : 14, array(2, 3), 15, 15, array(), array()));
}
$worker_ran = $worker_uninstall_dies('network_other_copy_dies');
expect('#442 the late delete keeps the token of a site that uses another copy', array($worker_ran['died'], $worker_ran['tokens'] ?? null), array(true, array(2)));
// PHP ends the request while site 2 is the current one. That site uses another copy.
$worker_ran = $worker_uninstall_dies('network_other_copy_step_dies');
expect('#501 the late delete goes back to the first site, and site 2 keeps its token', array($worker_ran['died'], $worker_ran['tokens'] ?? null, $worker_ran['blog'] ?? 0, in_array($worker_token, $worker_ran['options'], true)), array(true, array(2), 1, false));
// The limit. Each token goes before the other data of any other site.
$worker_ran = $worker_uninstall_run('network_slow');
expect('#442 the limit of time keeps no token and leaves the other data of the last site', array($worker_ran['tokens'] ?? null, $worker_ran['other'] ?? null, in_array('skyphusion_ai_settings', $worker_ran['third'] ?? array(), true)), array(array(), $worker_kept, true));
expect('#442 WP-CLI gives the number of the clean sites', array(count(preg_grep('/ limit of /', $worker_ran['warnings'] ?? array())), str_contains($worker_ran['warnings'][0] ?? '', ' cleaned: 1. ')), array(1, true));
expect('#478 a site that the limit did not clean is named too', count(preg_grep('/ had a saved Worker, /', $worker_ran['warnings'] ?? array())), 2);
$worker_ran = $worker_uninstall_run('network_large');
expect('#442 the limit of sites gives one warning too', array(count($worker_ran['warnings'] ?? array()), str_contains($worker_ran['warnings'][0] ?? '', ' cleaned: 999. ')), array(1, true));

// Issue #478. The owner reads that a Worker can still run. The delete finishes each time.
$worker_account = 'Cloudflare account: aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa. Address: https://skyphusion-ai.example-sub.workers.dev. ';
$worker_no_address = 'Cloudflare account: aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa. Address: not saved. ';
foreach (array(
    'unreachable' => array('The plugin could not read the Worker', $worker_account),
    'throws' => array('Cloudflare refused a request, or', $worker_account),
    'refused' => array('Cloudflare refused a request, or', $worker_account),
    'credentials_throw' => array('Cloudflare refused a request, or', 'Cloudflare account: not saved. Address: not saved. '),
    'no_credentials' => array('Uninstall had no account id or no API token', $worker_account),
    'load_second_try' => array('Uninstall had no account id or no API token', $worker_account),
    'held' => array('The site is on hold,', $worker_account),
    'busy' => array('A deploy or a removal was running,', $worker_account),
    'other_account' => array('The Cloudflare account in the settings is not', str_replace(str_repeat('a', 32), str_repeat('b', 32), $worker_account)),
    'other_site' => array('The Worker on the account serves another site,', $worker_account),
    'flag_only' => array('The plugin could not read the Worker', $worker_no_address),
    'unconfirmed' => array('The reply from Cloudflare did not confirm the delete.', $worker_no_address),
    'network_held' => array('The site is on hold,', $worker_account),
    // Issue #505. No account id and no address is saved, and the account has no such Worker.
    'flag_missing' => array('The Worker is not on this Cloudflare account.', $worker_no_address),
    'empty_record_missing' => array('The Worker is not on this Cloudflare account.', $worker_no_address),
    // Issue #504. The warning shows a host name only.
    'address_path' => array('The plugin could not read the Worker', str_replace('example-sub', 'a', $worker_account)),
    'address_plain_path' => array('The plugin could not read the Worker', str_replace('example-sub', 'a', $worker_account)),
    'address_host' => array('The plugin could not read the Worker', $worker_no_address),
    'address_percent' => array('The plugin could not read the Worker', $worker_no_address),
    // Issue #531. The warning shows only the form that a deploy saves.
    'address_words' => array('The plugin could not read the Worker', $worker_no_address),
    'address_dots' => array('The plugin could not read the Worker', $worker_no_address),
    'address_port' => array('The plugin could not read the Worker', $worker_no_address),
) as $worker_case => list($worker_why, $worker_where)) {
    $worker_ran = $worker_uninstall_run($worker_case);
    $worker_text = $worker_ran['warnings'][0] ?? '';
    expect('#478 ' . $worker_case . ': one warning, with the reason and the place', array(count($worker_ran['warnings'] ?? array()), str_starts_with($worker_text, 'Skyphusion AI: the removal of the Worker skyphusion-ai is not confirmed. It can still be running. ' . $worker_why), str_contains($worker_text, ' ' . $worker_where . 'Look for it under Workers and Pages ')), array(1, true, true));
    expect('#478 ' . $worker_case . ': no token and no text of Cloudflare', preg_match('/uninstall-s|text of Cloudflare|timed out|settings screen/', $worker_text), 0);
    expect('#478 ' . $worker_case . ': the delete of the data is done first and nothing is saved', array($worker_ran['left_at_warning'] ?? null, $worker_ran['options'], $worker_ran['option_saves'] ?? null), array(array(), array(), array()));
}
// A record with other text in it. No part of it is shown.
$worker_text = $worker_uninstall_run('bad_record')['warnings'][0] ?? '';
expect('#478 a damaged record shows no part of itself', array(str_contains($worker_text, 'not confirmed'), str_contains($worker_text, 'evil.example'), str_contains($worker_text, 'uninstall-saved-token')), array(true, false, false));
foreach (array('loaded', 'other_copy_listed') as $worker_case) {
    expect('#478 ' . $worker_case . ': no warning about a Worker that the other copy uses', preg_grep('/not confirmed|had a saved Worker/', $worker_uninstall_run($worker_case)['warnings'] ?? array('not confirmed')), array());
}
// Issue #522. Data stays because of another copy. One line for this site, and one for all other sites.
$worker_kept_here = 'Skyphusion AI: another copy of this plugin is active on this site, so uninstall kept all data of this site. This includes the saved API token, the settings and the Worker. To delete this data, delete the last copy of the plugin too.';
$worker_kept_other = static fn($count) => 'Skyphusion AI: another copy of this plugin is active, or can be active, on other sites. Uninstall kept all data of these sites. Number of these sites: ' . $count . '. To delete this data, delete the last copy of the plugin too.';
foreach (array(
    'loaded' => array($worker_kept_here),
    'other_copy_listed' => array($worker_kept_here),
    'listed_gone' => array(),
    'network_full' => array(),
    'network_other_copy' => array($worker_kept_other(1)),
    'network_other_copy_wide' => array($worker_kept_other(1)),
    'network_other_copy_loaded' => array($worker_kept_here, $worker_kept_other(1)),
    'network_other_copy_listed' => array($worker_kept_here, $worker_kept_other(1)),
    'network_must_use' => array($worker_kept_here, $worker_kept_other(2)),
    'network_must_use_other_copy' => array($worker_kept_here, $worker_kept_other(2)),
) as $worker_case => $worker_lines) {
    expect('#522 ' . $worker_case . ': the warnings about data that stays', array_values(preg_grep('/another copy of this plugin/', $worker_uninstall_run($worker_case)['warnings'] ?? array('another copy of this plugin'))), $worker_lines);
}
foreach (array('ours', 'loaded_self', 'no_worker', 'load_no_account', 'old_cli', 'network_site_held') as $worker_case) {
    $worker_ran = $worker_uninstall_run($worker_case);
    expect('#478 ' . $worker_case . ': no warning, and the delete finishes', array($worker_ran['warnings'] ?? null, array_values(array_diff($worker_ran['options'], array('connectors_ai_skyphusion_ai_api_key')))), array(array(), array()));
}
$worker_ran = $worker_uninstall_run('network_workers');
$worker_lines = $worker_ran['warnings'] ?? array();
expect('#478 a network names at most 20 Workers, then gives the number of the rest', array(count($worker_lines), count(preg_grep('/^Skyphusion AI: site \d+ of this network had a saved Worker, skyphusion-ai\. /', $worker_lines)), str_contains(end($worker_lines) ?: '', 'also had a saved Worker: 5. ')), array(21, 20, true));
expect('#478 a line gives the account and the address of that site', str_contains($worker_lines[2] ?? '', 'site 4 of') && str_contains($worker_lines[2] ?? '', 'Cloudflare account: ' . str_repeat('c', 32) . '. Address: https://skyphusion-ai.site-4.workers.dev. '), true);
expect('#478 a flag alone and a damaged record give no account and no address', array(str_contains($worker_lines[0] ?? '', 'account: not saved. Address: not saved.'), str_contains($worker_lines[1] ?? '', 'account: not saved. Address: not saved.')), array(true, true));
expect('#504 a line shows no other text of a saved address', array(str_contains($worker_lines[3] ?? '', ' Address: https://skyphusion-ai.a.workers.dev. Look for it'), str_contains($worker_lines[4] ?? '', ' Address: not saved. Look for it')), array(true, true));
expect('#531 a line for another site shows no host of another form and no address with a port', array(str_contains($worker_lines[5] ?? '', ' Address: not saved. Look for it'), str_contains($worker_lines[6] ?? '', ' Address: not saved. Look for it')), array(true, true));
// Issue #531. The name of the script comes from the function that the deploy uses.
$worker_host = 'https://' . skyphusion_ai_worker_script_name() . '.';
$worker_label = str_repeat('a', 63);
foreach (array(
    $worker_host . $worker_label . '.workers.dev' => $worker_host . $worker_label . '.workers.dev',
    ' HTTPS://Skyphusion-AI.Example-Sub.workers.dev/ ' => $worker_host . 'example-sub.workers.dev',
    $worker_host . 'a' . $worker_label . '.workers.dev' => '',
    $worker_host . 'a.b.workers.dev' => '',
    $worker_host . '.workers.dev' => '',
    $worker_host . 'workers.dev' => '',
    $worker_host . 'a.workers.dev.evil.example' => '',
    $worker_host . "a.workers.dev\nmore" => '',
    $worker_host . 'a.workers.dev:443' => '',
    'https://user@skyphusion-ai.a.workers.dev' => '',
    'http://skyphusion-ai.a.workers.dev' => '',
    'https://other.a.workers.dev' => '',
    'https://-.workers.dev' => '',
) as $worker_url => $worker_want) {
    expect('#531 the address in a warning: ' . json_encode($worker_url), skyphusion_ai_worker_url_shown($worker_url), $worker_want);
}
expect('#531 a saved value that is not text', skyphusion_ai_worker_url_shown(array('x')), '');
// Issue #505. The record names the account or its address, or the Worker was there, or nothing was saved.
foreach (array('record_missing', 'old_record_missing', 'flag_ours', 'no_worker_missing') as $worker_case) {
    $worker_gone_ran = $worker_uninstall_run($worker_case);
    expect('#505 ' . $worker_case . ': no warning, and the delete finishes', array($worker_gone_ran['warnings'] ?? null, $worker_gone_ran['options']), array(array(), array()));
}
expect('#478 no line holds a token, and no request is sent for another site', array(preg_match('/uninstall-s/', implode(' ', $worker_lines)), count($worker_ran['calls'])), array(0, 2));
expect('#478 the notice is on the row of this plugin', in_array('after_plugin_row_' . basename(dirname(__DIR__)) . '/skyphusion-ai.php', $worker_ran['hooks'] ?? array(), true), true);

// Issue #336. With no intl, a site can still remove its own Worker.
$worker_ran = $worker_uninstall_run('nointl_ours');
expect('no intl: the case has no idn_to_ascii', $worker_ran['has_idn'] ?? null, false);
expect('no intl: the own Worker is this site', $worker_ran['state'] ?? null, 'same');
expect('no intl: the removal deletes the own Worker', array_column($worker_ran['calls'], 'method'), array('GET', 'DELETE'));
expect('no intl: a deploy has no origin', $worker_ran['origin'] ?? null, '');
expect('no intl: a deploy refuses with no call', array(strpos($worker_ran['deploy'][0] ?? '', 'Check it in Settings, General.') !== false, $worker_ran['deploy'][1] ?? null), array(true, array()));
expect('no intl: a fullwidth solidus keeps its bytes', $worker_ran['keys']['solidus'] ?? null, bin2hex("a.example\xef\xbc\x8fx"));
expect('no intl: it is not the key of the ASCII address', array($worker_ran['keys']['ascii'] ?? null, $worker_ran['keys']['colon'] ?? null), array('a.example/x', false));
expect('no intl: the raw key keeps the port and the path', $worker_ran['keys']['port'] ?? null, bin2hex("b\xc3\xbccher.example:8443/blog"));
expect('no intl: another fault gives no key', array($worker_ran['keys']['space'] ?? null, $worker_ran['keys']['zero_port'] ?? null), array('', ''));
$worker_ran = $worker_uninstall_run('nointl_other');
expect('no intl: another host is another site', array($worker_ran['state'] ?? null, array_column($worker_ran['calls'], 'method')), array('other', array('GET')));

// Issue #312. A deploy does not replace the Worker of another site.
if (!function_exists('is_multisite')) {
    function is_network_admin()
    {
        return !empty($GLOBALS['cfais_network_admin']);
    }
    function is_multisite()
    {
        return !empty($GLOBALS['cfais_multisite']);
    }
}
// Issue #478. The row on the Plugins screen and the sentence on the settings screen.
$worker_row_was = array($GLOBALS['cfais_options'], $GLOBALS['cfais_can'] ?? array(), $GLOBALS['cfais_multisite'] ?? false, $GLOBALS['cfais_calls']);
$worker_row = static function ($record, $pending, $can, $network = false, $print = 'skyphusion_ai_worker_plugin_row') {
    unset($GLOBALS['cfais_options']['skyphusion_ai_worker'], $GLOBALS['cfais_options']['skyphusion_ai_worker_pending']);
    if (array() !== $record) {
        $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $record;
    }
    if (0 < $pending) {
        $GLOBALS['cfais_options']['skyphusion_ai_worker_pending'] = $pending;
    }
    $GLOBALS['cfais_can'] = array_fill_keys($can, true);
    $GLOBALS['cfais_multisite'] = $network;
    ob_start();
    $print();
    return (string) ob_get_clean();
};
$worker_both = array('activate_plugins', 'manage_options');
$worker_row_record = array('url' => 'https://skyphusion-ai.row.workers.dev', 'account_id' => str_repeat('d', 32), 'secret' => 'fixture');
$worker_row_text = 'The assistant Worker can stay on your Cloudflare account after you delete this plugin.';
$worker_row_network = 'On a network, do this on each site that has a Worker.';
$GLOBALS['cfais_calls'] = 0;
$worker_shown = $worker_row($worker_row_record, 0, $worker_both);
expect('#478 the row shows with a record, in four columns', array(str_contains($worker_shown, $worker_row_text), str_contains($worker_shown, 'colspan="4"'), str_contains($worker_shown, $worker_row_network)), array(true, true, false));
expect('#478 the row names no account, no address and no secret', preg_match('/dddd|row\.workers\.dev|fixture/', $worker_shown), 0);
expect('#478 the row shows with the flag only', str_contains($worker_row(array(), 1700000000, $worker_both), $worker_row_text), true);
expect('#478 no Worker, no row', $worker_row(array(), 0, $worker_both), '');
foreach ($worker_both as $worker_can) {
    expect('#478 no row with only ' . $worker_can, $worker_row($worker_row_record, 1700000000, array($worker_can)), '');
}
$GLOBALS['wp_list_table'] = new class {
    public function get_column_count()
    {
        return 5;
    }
};
$worker_shown = $worker_row($worker_row_record, 0, $worker_both, true);
unset($GLOBALS['wp_list_table']);
// Issue #506. The main site has no Worker, but another site can have one. The screen must not depend on a record.
$GLOBALS['cfais_network_admin'] = true;
$worker_shown_network = $worker_row(array(), 0, $worker_both, true);
expect('#506 the Network Admin shows the row with no record', array(str_contains($worker_shown_network, $worker_row_text), str_contains($worker_shown_network, $worker_row_network)), array(true, true));
expect('#506 a record of the main site does not change the row', $worker_row($worker_row_record, 1700000000, $worker_both, true), $worker_shown_network);
expect('#506 the Network Admin shows no row to a person who cannot manage the plugin', $worker_row(array(), 0, array('activate_plugins'), true), '');
unset($GLOBALS['cfais_network_admin']);
expect('#506 the Plugins screen of a site on a network still needs a Worker', $worker_row(array(), 0, $worker_both, true), '');
expect('#478 on a network the row covers each column and names each site', array(str_contains($worker_shown, 'colspan="5"'), str_contains($worker_shown, $worker_row_network)), array(true, true));
foreach (array(false, true) as $worker_network) {
    $worker_shown = $worker_row($worker_row_record, 0, array('manage_options'), $worker_network, 'skyphusion_ai_worker_render');
    expect('#478 the settings screen says to remove the Worker first', array(str_contains($worker_shown, 'Remove the Worker before you delete the plugin.'), str_contains($worker_shown, $worker_row_network)), array(true, $worker_network));
}
expect('#478 no view sends a request', $GLOBALS['cfais_calls'], 0);
list($GLOBALS['cfais_options'], $GLOBALS['cfais_can'], $GLOBALS['cfais_multisite'], $GLOBALS['cfais_calls']) = $worker_row_was;

// N1. One key for one site.
$worker_key_of = 'skyphusion_ai_worker_site_key';
foreach (array('http://a.example', 'https://a.example/', 'https://A.EXAMPLE', 'https://a.example:443', 'http://a.example:80') as $worker_url) {
    expect('the same site: ' . $worker_url, $worker_key_of($worker_url), 'a.example');
}
foreach (array('https://www.a.example', 'https://a.example:8443', 'https://a.example/a', 'https://a.example.', 'https://a.example.evil.test', 'http://a.example:443') as $worker_url) {
    expect('another site: ' . $worker_url, $worker_key_of($worker_url) === 'a.example', false);
}
expect('two paths are two sites', $worker_key_of('https://a.example/a') === $worker_key_of('https://a.example/b'), false);

// N2. Which script bindings name a site.
$worker_site_row = static function ($text, $type = 'plain_text') {
    return array('type' => $type, 'name' => 'SITE_URL', 'text' => $text);
};
expect('one plain text binding names the site', skyphusion_ai_worker_live_key(array($worker_site_row('https://a.example/shop/'))), 'a.example/shop');
$worker_unknown = array(
    'no binding' => array(),
    'two bindings' => array($worker_site_row('https://shop.example'), $worker_site_row('https://shop.example')),
    'a secret binding' => array($worker_site_row('https://shop.example', 'secret_text')),
    'a user part' => array($worker_site_row('https://shop.example@b.example/')),
    'a password' => array($worker_site_row('https://u:p@shop.example/')),
    'a query' => array($worker_site_row('https://shop.example/?a=1')),
    'an empty query' => array($worker_site_row('https://shop.example/?')),
    'a fragment' => array($worker_site_row('https://shop.example/#a')),
    'a space' => array($worker_site_row('https://shop.example/a b')),
    'an ESC byte' => array($worker_site_row("https://shop.example/\x1b[31m")),
    'a C1 control' => array($worker_site_row("https://shop.example/\xc2\x9b")),
    '300 bytes' => array($worker_site_row('https://shop.example/' . str_repeat('a', 280))),
    'an empty text' => array($worker_site_row('')),
    'no scheme' => array($worker_site_row('shop.example')),
    'an ftp scheme' => array($worker_site_row('ftp://shop.example')),
    'a text that is not a string' => array($worker_site_row(array('https://shop.example'))),
);
foreach ($worker_unknown as $worker_case => $worker_rows) {
    expect($worker_case . ' gives no site', skyphusion_ai_worker_live_key($worker_rows), '');
}

$worker_reply = static function (array $rows) {
    return json_encode(array('success' => true, 'result' => array('bindings' => $rows)));
};
$worker_other = $worker_binding('https://other.example');
$worker_run = static function (array $bodies, $replace = '', array $statuses = array()) use ($worker_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
    $GLOBALS['cfais_bodies'] = $bodies;
    $GLOBALS['cfais_statuses'] = $statuses;
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_request_urls'] = array();
    $result = skyphusion_ai_worker_deploy($replace);
    $GLOBALS['cfais_statuses'] = array();
    return $result;
};
$worker_upload = array_slice($worker_ok_bodies, 1);
$worker_stopped = static function ($label, $result, $code) use ($worker_record) {
    expect($label . ': stops', is_wp_error($result) ? $result->get_error_code() : 'deployed', $code);
    expect($label . ': no upload', array($GLOBALS['cfais_calls'], (string) ($GLOBALS['cfais_last_request']['args']['method'] ?? '')), array(1, 'GET'));
    expect($label . ': the record does not change', get_option('skyphusion_ai_worker', array()), $worker_record);
    expect($label . ': releases the lock', $GLOBALS['cfais_locks'], array());
};
// N4, N10. The saved record names this account, and that is not enough.
$worker_result = $worker_run(array_merge(array($worker_other), $worker_upload));
$worker_stopped('another site', $worker_result, 'skyphusion_ai_worker_other_site');
expect('another site is named, with the flag', strpos($worker_result->message, 'another site, other.example.') !== false && strpos($worker_result->message, "--replace='other.example'") !== false, true);
foreach (array('no binding' => $worker_unknown['no binding'], 'two bindings' => $worker_unknown['two bindings'], 'an ESC byte' => $worker_unknown['an ESC byte']) as $worker_case => $worker_rows) {
    $worker_stopped($worker_case, $worker_run(array_merge(array($worker_reply($worker_rows)), $worker_upload)), 'skyphusion_ai_worker_unknown_site');
}
// Issue #326. This host with another scheme is not this site.
$worker_stopped('this host with the ftp scheme', $worker_run(array_merge(array($worker_binding('ftp://shop.example')), $worker_upload)), 'skyphusion_ai_worker_unknown_site');
// A redeploy does not move a live https Worker to http.
// Issue #322, threat model N27. The warning is fixed text.
$worker_http_warning = 'The Site Address does not use https. The hourly task sends the Worker secret to your site with no encryption. Set the Site Address to the final https address of your site, because a redirect can change the request of the hourly task.';
$worker_http_note = 'The chat works only on http pages, because the Site Address starts with http. ' . $worker_http_warning;
$worker_https_live = $worker_binding('https://shop.example');
$worker_http_live = $worker_binding('http://shop.example');
$worker_could = $GLOBALS['cfais_can'] ?? array();
$GLOBALS['cfais_can']['manage_options'] = true;
$GLOBALS['cfais_options']['home'] = 'http://shop.example';
unset($GLOBALS['cfais_options']['skyphusion_ai_worker_pending']);
foreach (array('http://shop.example', 'https://shop.example') as $worker_request) {
    $GLOBALS['cfais_home'] = $worker_request;
    $worker_case = 'https to http, request ' . $worker_request;
    $worker_stopped($worker_case, $worker_run(array_merge(array($worker_https_live), $worker_upload)), 'skyphusion_ai_worker_downgrade');
    expect($worker_case . ': no flag', isset($GLOBALS['cfais_options']['skyphusion_ai_worker_pending']), false);
    $worker_stopped($worker_case . ' with a choice', $worker_run(array_merge(array($worker_https_live), $worker_upload), 'shop.example'), 'skyphusion_ai_worker_downgrade');
    $GLOBALS['cfais_bodies'] = array_merge(array($worker_https_live), $worker_upload);
    $GLOBALS['cfais_calls'] = 0;
    skyphusion_ai_worker_handle_deploy();
    $worker_notice = get_transient(skyphusion_ai_worker_notice_key());
    expect($worker_case . ': the button refuses', array($GLOBALS['cfais_calls'], $worker_notice['ok'] ?? null, strpos($worker_notice['message'] ?? '', 'The live Worker uses https') !== false), array(1, false, true));
    $GLOBALS['cfais_bodies'] = array_merge(array($worker_https_live), $worker_upload);
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_cli_error'] = '';
    skyphusion_ai_worker_cli_deploy();
    expect($worker_case . ': WP-CLI refuses', array($GLOBALS['cfais_calls'], strpos($GLOBALS['cfais_cli_error'], 'Change the Site Address to https') !== false), array(1, true));
}
unset($GLOBALS['cfais_home']);
$worker_http_bodies = $worker_ok_bodies;
$worker_http_bodies[0] = $worker_http_bodies[5] = $worker_http_live;
$worker_result = $worker_run($worker_http_bodies);
expect('http to http deploys with the sentence', $worker_result['note'] ?? null, $worker_http_note);
$worker_none_bodies = $worker_http_bodies;
$worker_none_bodies[0] = $worker_none;
$worker_result = $worker_run($worker_none_bodies, '', array(404));
expect('no live Worker and http deploys with the sentence', $worker_result['note'] ?? null, $worker_http_note);
$GLOBALS['cfais_bodies'] = $worker_none_bodies;
$GLOBALS['cfais_statuses'] = array(404);
skyphusion_ai_worker_handle_deploy();
$GLOBALS['cfais_statuses'] = array();
expect('the screen text adds the sentence', get_transient(skyphusion_ai_worker_notice_key())['message'] ?? '', 'The Worker is deployed. ' . $worker_http_note);
$GLOBALS['cfais_bodies'] = $worker_http_bodies;
$GLOBALS['cfais_cli_success'] = '';
skyphusion_ai_worker_cli_deploy();
expect('the terminal text adds the sentence', $GLOBALS['cfais_cli_success'], 'https://skyphusion-ai.example-sub.workers.dev ' . $worker_http_note);
// The settings screen reads the value that goes into SITE_URL, not the request.
$worker_screen = static function () {
    ob_start();
    skyphusion_ai_worker_render();
    return (string) ob_get_clean();
};
delete_transient(skyphusion_ai_worker_notice_key());
foreach (array('http://shop.example', 'https://shop.example') as $worker_request) {
    $GLOBALS['cfais_home'] = $worker_request;
    expect('a saved http address warns on the screen, request ' . $worker_request, substr_count($worker_screen(), '<div class="notice notice-warning inline"><p>' . esc_html($worker_http_warning) . '</p></div>'), 1);
}
// The saved https address moves a live http Worker up, on any request.
$GLOBALS['cfais_options']['home'] = 'https://shop.example';
$GLOBALS['cfais_home'] = 'http://shop.example';
$worker_up_bodies = $worker_ok_bodies;
$worker_up_bodies[0] = $worker_http_live;
$worker_result = $worker_run($worker_up_bodies);
expect('http to https deploys with no sentence', $worker_result['note'] ?? null, '');
$GLOBALS['cfais_bodies'] = $worker_up_bodies;
skyphusion_ai_worker_handle_deploy();
expect('a saved https address adds no sentence', get_transient(skyphusion_ai_worker_notice_key())['message'] ?? '', 'The Worker is deployed.');
delete_transient(skyphusion_ai_worker_notice_key());
foreach (array('http://shop.example', 'https://shop.example') as $worker_request) {
    $GLOBALS['cfais_home'] = $worker_request;
    expect('a saved https address has no warning on the screen, request ' . $worker_request, strpos($worker_screen(), 'does not use https'), false);
}
$GLOBALS['cfais_options']['home'] = 'https://shop.example';
unset($GLOBALS['cfais_home']);
$GLOBALS['cfais_can'] = $worker_could;
delete_transient(skyphusion_ai_worker_notice_key());

// N3. No script deploys. Each other reply stops.
$worker_result = $worker_run(array_merge(array($worker_none), $worker_upload), '', array(404));
expect('a missing script deploys', is_wp_error($worker_result), false);
$worker_unread = array(
    'a server error' => array($worker_refused, 502),
    'a 401' => array($worker_refused, 401),
    'a 403' => array($worker_refused, 403),
    'a 404 with another code' => array('{"success":false,"errors":[{"code":7003,"message":"Refused"}]}', 404),
    'a 2xx that does not parse' => array('<html></html>', 200),
    'a 2xx without success' => array($worker_refused, 200),
);
foreach ($worker_unread as $worker_case => $worker_how) {
    $worker_result = $worker_run(array_merge(array($worker_how[0]), $worker_upload), '', array($worker_how[1]));
    $worker_stopped($worker_case . ' on the settings read', $worker_result, 'skyphusion_ai_worker_unread');
}
$GLOBALS['cfais_transport_error'] = true;
$worker_result = $worker_run($worker_ok_bodies);
$GLOBALS['cfais_transport_error'] = false;
expect('no reply to the settings read stops', array($worker_result->get_error_code(), $GLOBALS['cfais_calls']), array('skyphusion_ai_worker_unread', 1));
// N5. The read is the last call before the upload.
$worker_put_at = 1;
$worker_result = $worker_run($worker_ok_bodies);
expect('the call before the upload is the settings read', array($GLOBALS['cfais_request_urls'][$worker_put_at - 1], $GLOBALS['cfais_request_urls'][$worker_put_at]), array($worker_script_url . '/settings', $worker_script_url));
$worker_result = $worker_legacy_run('deploy', $worker_legacy, array_merge(array($worker_name('example-sub')), $worker_ok_bodies));
expect('with an older record it is still the call before the upload', array_slice($GLOBALS['cfais_request_urls'], 0, 3), array($worker_subdomain_url, $worker_script_url . '/settings', $worker_script_url));
// The changed address: the same choice as another site.
$GLOBALS['cfais_home'] = 'https://new.example';
$worker_result = $worker_run($worker_ok_bodies);
$worker_stopped('a changed address', $worker_result, 'skyphusion_ai_worker_other_site');
$worker_ours_new = $worker_binding('https://new.example');
$worker_result = $worker_run(array($worker_ours, $worker_upload[0], $worker_upload[1], $worker_upload[2], $worker_upload[3], $worker_ours_new), 'shop.example');
expect('a confirmed replace uploads', is_wp_error($worker_result), false);
$GLOBALS['cfais_home'] = 'https://';
$worker_result = $worker_run($worker_ok_bodies);
expect('a site with no key stops before any call', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 0));
unset($GLOBALS['cfais_home']);
// N6. A choice covers one address.
$worker_stopped('a choice for another site', $worker_run(array_merge(array($worker_other), $worker_upload), 'a.example'), 'skyphusion_ai_worker_other_site');
$worker_stopped('a choice and an unknown Worker', $worker_run(array_merge(array($worker_reply(array())), $worker_upload), 'unknown'), 'skyphusion_ai_worker_unknown_site');
$worker_stopped('a choice and this site is live', $worker_run($worker_ok_bodies, 'other.example'), 'skyphusion_ai_worker_changed');
$worker_result = $worker_run(array_merge(array($worker_none), $worker_upload), 'other.example', array(404));
$worker_stopped('a choice and no Worker is live', $worker_result, 'skyphusion_ai_worker_changed');
// N7. The choice is not saved. A lost reply does not keep it.
$GLOBALS['cfais_body_from_request'] = static function ($sent) use ($worker_other) {
    return '' === $sent ? $worker_other : '<html></html>';
};
$worker_result = skyphusion_ai_worker_deploy('other.example');
unset($GLOBALS['cfais_body_from_request']);
expect('a confirmed replace reached the upload', strpos($worker_result->message, 'reply from Cloudflare was lost') !== false, true);
$worker_stopped('a plain deploy after a lost replace', $worker_run(array_merge(array($worker_other), $worker_upload)), 'skyphusion_ai_worker_other_site');
// S1. Another site deployed between the check and the upload.
$worker_raced = $worker_ok_bodies;
$worker_raced[5] = $worker_other;
$worker_result = $worker_run($worker_raced);
expect('a lost race is reported', is_wp_error($worker_result) && strpos($worker_result->message, 'Another site, other.example, deployed') === 0, true);
expect('a lost race saves no new deploy', isset(get_option('skyphusion_ai_worker')['revision']), false);
$worker_result = $worker_run($worker_ok_bodies, '', array(200, 200, 200, 200, 200, 502));
expect('a failed second read does not fail the deploy', is_wp_error($worker_result), false);

// Issue #474. A refused upload with no index names the embedding sync. The
// Cloudflare text speaks of a deleted index, also when none was ever made.
$worker_index_text = 'The Worker was not deployed. The index does not exist. In Settings, Skyphusion AI, press Run the embedding sync. Then deploy the Worker again.';
$worker_index_cf = 'Vectorize binding VECTORIZE references an index which has been deleted.';
$worker_index_url = 'https://api.cloudflare.com/client/v4/accounts/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/vectorize/v2/indexes/skyphusion-ai';
$worker_index_bodies = static function ($code) use ($worker_ours, $worker_index_cf) {
    return array(
        $worker_ours,
        json_encode(array('success' => false, 'errors' => array(array('code' => 10021, 'message' => $worker_index_cf)))),
        json_encode(array('success' => false, 'errors' => array(array('code' => $code, 'message' => 'index reply')))),
    );
};
$worker_index_run = static function ($status, $code) use ($worker_index_bodies) {
    unset($GLOBALS['cfais_options']['skyphusion_ai_worker'], $GLOBALS['cfais_options']['skyphusion_ai_worker_pending']);
    $GLOBALS['cfais_bodies'] = $worker_index_bodies($code);
    $GLOBALS['cfais_statuses'] = array(200, 400, $status);
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_request_urls'] = array();
    $result = skyphusion_ai_worker_deploy();
    $GLOBALS['cfais_statuses'] = array();
    unset($GLOBALS['cfais_bodies']);
    return $result;
};
$worker_prev_pin = $GLOBALS['cfais_options']['skyphusion_ai_embed_pin'] ?? null;
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_pin']);
foreach (array(404 => 3000, 410 => 3005) as $worker_status => $worker_code) {
    $worker_result = $worker_index_run($worker_status, $worker_code);
    $worker_case = 'no index, status ' . $worker_status;
    expect($worker_case . ' names the sync step', is_wp_error($worker_result) ? $worker_result->message : '', $worker_index_text);
    expect($worker_case . ' reads the index once after the upload', array($GLOBALS['cfais_calls'], $GLOBALS['cfais_request_urls'][2] ?? ''), array(3, $worker_index_url));
    expect($worker_case . ' keeps no record and no flag', array(isset($GLOBALS['cfais_options']['skyphusion_ai_worker']), isset($GLOBALS['cfais_options']['skyphusion_ai_worker_pending'])), array(false, false));
}
$worker_index_could = $GLOBALS['cfais_can'] ?? array();
$GLOBALS['cfais_can']['manage_options'] = true;
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
$GLOBALS['cfais_bodies'] = $worker_index_bodies(3000);
$GLOBALS['cfais_statuses'] = array(200, 400, 404);
skyphusion_ai_worker_handle_deploy();
expect('no index, the button shows the text', get_transient(skyphusion_ai_worker_notice_key())['message'] ?? '', 'The Worker deploy failed. ' . $worker_index_text);
delete_transient(skyphusion_ai_worker_notice_key());
$GLOBALS['cfais_bodies'] = $worker_index_bodies(3000);
$GLOBALS['cfais_statuses'] = array(200, 400, 404);
$GLOBALS['cfais_cli_error'] = '';
skyphusion_ai_worker_cli_deploy();
expect('no index, WP-CLI shows the text', $GLOBALS['cfais_cli_error'], $worker_index_text);
$GLOBALS['cfais_statuses'] = array();
unset($GLOBALS['cfais_bodies']);
$GLOBALS['cfais_can'] = $worker_index_could;
// Each other reply to the index read proves nothing.
$worker_index_other = array(
    'the index is there' => array(200, 0),
    'a 403' => array(403, 10000),
    'a 404 with another code' => array(404, 7003),
    'a 410 that is not ready' => array(410, 40027),
    'a 429' => array(429, 971),
    'a 500' => array(500, 1000),
);
foreach ($worker_index_other as $worker_case => $worker_how) {
    $worker_result = $worker_index_run($worker_how[0], $worker_how[1]);
    expect($worker_case . ' on the index read keeps the Cloudflare text', is_wp_error($worker_result) ? $worker_result->message : '', $worker_index_cf);
}
$GLOBALS['cfais_options']['skyphusion_ai_embed_pin'] = array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'created_on' => gmdate('Y-m-d\\TH:i:s', time() - 30));
$worker_result = $worker_index_run(404, 3000);
expect('a new index keeps the Cloudflare text', array(is_wp_error($worker_result) ? $worker_result->message : '', $GLOBALS['cfais_calls']), array($worker_index_cf, 2));
if (null === $worker_prev_pin) {
    unset($GLOBALS['cfais_options']['skyphusion_ai_embed_pin']);
} else {
    $GLOBALS['cfais_options']['skyphusion_ai_embed_pin'] = $worker_prev_pin;
}
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
unset($GLOBALS['cfais_options']['skyphusion_ai_worker_pending']);

// Issue #477. The settings of the site that the Worker does not apply. The
// warning names each one that is in use and never shows its value.
$worker_miss_options = array('skyphusion_ai_assistant', 'skyphusion_ai_prompts', 'cfturnstile_key', 'cfturnstile_secret', 'skyphusion_ai_worker');
$worker_miss_before = array();
foreach ($worker_miss_options as $worker_name_of) {
    $worker_miss_before[$worker_name_of] = $GLOBALS['cfais_options'][$worker_name_of] ?? null;
    unset($GLOBALS['cfais_options'][$worker_name_of]);
}
$worker_miss_stored = $GLOBALS['cfais_stored'] ?? array();
$GLOBALS['cfais_stored']['tool_caps'] = array('assistant' => 0);
if (!function_exists('cfturnstile_check')) {
    function cfturnstile_check()
    {
        return true;
    }
}
$worker_miss_base = array('enabled' => 1, 'audience' => 'public');
$GLOBALS['cfais_options']['skyphusion_ai_assistant'] = $worker_miss_base;
expect('only the budget with each setting off', skyphusion_ai_worker_not_applied(), array('Daily neuron budget'));
$worker_miss_assistant = array(
    'Blocked topics' => array('blocked' => array('private-topic-value')),
    'Check the question before answering' => array('safety' => 1),
    'Extra instructions' => array('rules' => 'private-rule-value'),
    'Daily assistant limit' => array('limit' => 5),
    'Save chats' => array('save' => 1),
);
foreach ($worker_miss_assistant as $worker_label => $worker_set) {
    $GLOBALS['cfais_options']['skyphusion_ai_assistant'] = $worker_set + $worker_miss_base;
    expect($worker_label . ' on is named', in_array($worker_label, skyphusion_ai_worker_not_applied(), true), true);
    expect($worker_label . ' on shows no value', strpos(skyphusion_ai_worker_not_applied_text(), 'private-'), false);
    $GLOBALS['cfais_options']['skyphusion_ai_assistant'] = $worker_miss_base;
    expect($worker_label . ' off is not named', in_array($worker_label, skyphusion_ai_worker_not_applied(), true), false);
}
$GLOBALS['cfais_stored']['tool_caps'] = array('assistant' => 7);
expect('the tool limit also names the daily assistant limit', in_array('Daily assistant limit', skyphusion_ai_worker_not_applied(), true), true);
unset($GLOBALS['cfais_stored']['tool_caps']);
expect('the default tool limit names it too', in_array('Daily assistant limit', skyphusion_ai_worker_not_applied(), true), true);
$GLOBALS['cfais_stored']['tool_caps'] = array('assistant' => 0);
$GLOBALS['cfais_options']['cfturnstile_key'] = 'site-key';
$GLOBALS['cfais_options']['cfturnstile_secret'] = 'secret-key';
expect('Turnstile on is named', in_array('Turnstile', skyphusion_ai_worker_not_applied(), true), true);
unset($GLOBALS['cfais_options']['cfturnstile_key'], $GLOBALS['cfais_options']['cfturnstile_secret']);
expect('Turnstile off is not named', in_array('Turnstile', skyphusion_ai_worker_not_applied(), true), false);
$GLOBALS['cfais_options']['skyphusion_ai_prompts'] = array('assistant' => 'private-prompt-value {pages} {question}');
expect('an edited prompt is named', in_array('Saved assistant prompt', skyphusion_ai_worker_not_applied(), true), true);
expect('an edited prompt shows no value', strpos(skyphusion_ai_worker_not_applied_text(), 'private-'), false);
$GLOBALS['cfais_options']['skyphusion_ai_prompts'] = array('assistant' => skyphusion_ai_prompt_definitions()['assistant']['default']);
expect('the default prompt is not named', in_array('Saved assistant prompt', skyphusion_ai_worker_not_applied(), true), false);
unset($GLOBALS['cfais_options']['skyphusion_ai_prompts']);
$GLOBALS['cfais_options']['skyphusion_ai_assistant'] = array('turns' => 5) + $worker_miss_base;
expect('earlier turns are not named', skyphusion_ai_worker_not_applied(), array('Daily neuron budget'));

// The screen and WP-CLI.
$worker_miss_could = $GLOBALS['cfais_can'] ?? array();
$GLOBALS['cfais_can']['manage_options'] = true;
$worker_miss_screen = static function () {
    ob_start();
    skyphusion_ai_worker_render();
    return (string) ob_get_clean();
};
$worker_miss_not_used = 'A deployed Worker does not apply these settings of this site: Daily neuron budget. The assistant on the site applies them.';
$worker_miss_used = 'The Worker does not apply these settings of this site: Daily neuron budget. To apply them, remove the Worker. Then the assistant runs on the site.';
expect('before a first deploy the screen warns', substr_count($worker_miss_screen(), '<div class="notice notice-warning inline"><p>' . esc_html($worker_miss_not_used) . '</p></div>'), 1);
$GLOBALS['cfais_options']['skyphusion_ai_assistant'] = array('enabled' => 1, 'audience' => 'roles');
expect('no Worker and no public assistant, no warning', strpos($worker_miss_screen(), 'does not apply'), false);
$GLOBALS['cfais_options']['skyphusion_ai_assistant'] = $worker_miss_base;
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record + array('url' => 'https://skyphusion-ai.example-sub.workers.dev', 'revision' => 1);
expect('a Worker that is not current has the second text', strpos($worker_miss_screen(), esc_html($worker_miss_not_used)) !== false, true);
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array(
    'url' => 'https://skyphusion-ai.example-sub.workers.dev',
    'revision' => SKYPHUSION_AI_WORKER_REVISION,
    'site_key' => skyphusion_ai_embed_site_key(),
    'site_url' => skyphusion_ai_worker_saved_home(),
    'account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
);
expect('a current Worker has the first text', strpos($worker_miss_screen(), esc_html($worker_miss_used)) !== false, true);

$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
$GLOBALS['cfais_cli_success'] = '';
$GLOBALS['cfais_cli_warning'] = '';
skyphusion_ai_worker_cli_deploy();
expect('a good WP-CLI deploy keeps the success line', $GLOBALS['cfais_cli_success'], 'https://skyphusion-ai.example-sub.workers.dev');
expect('and warns once with the list', $GLOBALS['cfais_cli_warning'], $worker_miss_used);
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
$GLOBALS['cfais_bodies'] = array_merge(array($worker_other), $worker_upload);
$GLOBALS['cfais_cli_warning'] = '';
skyphusion_ai_worker_cli_deploy();
expect('a refused WP-CLI deploy gives no warning', $GLOBALS['cfais_cli_warning'], '');
unset($GLOBALS['cfais_bodies']);
$GLOBALS['cfais_can'] = $worker_miss_could;
$GLOBALS['cfais_stored'] = $worker_miss_stored;
foreach ($worker_miss_before as $worker_name_of => $worker_value) {
    if (null === $worker_value) {
        unset($GLOBALS['cfais_options'][$worker_name_of]);
    } else {
        $GLOBALS['cfais_options'][$worker_name_of] = $worker_value;
    }
}

// Each document names each setting, with one fixed word for each.
$worker_miss_root = dirname(__DIR__);
$worker_miss_passage = static function ($file, $start, $end) use ($worker_miss_root) {
    $text = (string) file_get_contents($worker_miss_root . '/' . $file);
    $from = strpos($text, $start);
    if (false === $from) {
        return '';
    }
    $to = strpos($text, $end, $from + strlen($start));
    return false === $to ? substr($text, $from) : substr($text, $from, $to - $from);
};
$worker_miss_docs = array(
    'docs/worker.md' => $worker_miss_passage('docs/worker.md', '## Settings that the Worker does not apply', "\n## "),
    'README.md' => $worker_miss_passage('README.md', 'An assistant Worker does not apply every setting', "\n"),
    'readme.txt' => $worker_miss_passage('readme.txt', 'An assistant Worker does not apply every setting', "\n"),
);
foreach ($worker_miss_docs as $worker_file => $worker_passage) {
    foreach (array('blocked topics', 'check of the question', 'extra instructions', 'turnstile', 'daily neuron budget', 'daily assistant limit', 'assistant prompt', 'saved chats') as $worker_word) {
        expect($worker_file . ' says that the Worker does not apply: ' . $worker_word, false !== stripos($worker_passage, $worker_word), true);
    }
}

// N8. WP-CLI replaces only with the address of the message.
$worker_cli = static function (array $assoc) use ($worker_other, $worker_upload, $worker_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
    $GLOBALS['cfais_bodies'] = array_merge(array($worker_other), $worker_upload);
    $GLOBALS['cfais_bodies'][5] = $GLOBALS['cfais_bodies'][0] = $worker_other;
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_cli_success'] = '';
    try {
        skyphusion_ai_worker_cli_deploy(array(), $assoc);
    } catch (RuntimeException $error) {
        return $GLOBALS['cfais_calls'];
    }
    return $GLOBALS['cfais_calls'];
};
foreach (array('no flag' => array(), 'a wrong value' => array('replace' => 'a.example'), 'a bare flag' => array('replace' => true), '--yes' => array('yes' => true), '--force' => array('force' => true), '--replace-unknown' => array('replace-unknown' => true)) as $worker_case => $worker_flags) {
    expect('the command with ' . $worker_case . ' sends no upload', $worker_cli($worker_flags), 1);
}
expect('the command with the address uploads', $worker_cli(array('replace' => 'other.example')) > 1, true);

// N9. A message shows the live address as plain ASCII.
$worker_hostile = $worker_binding("https://b.example/<script>\xc3\xbc\"'&%");
$worker_shown = 'b.example/%3Cscript%3E%C3%BC%22%27%26%25';
$worker_result = $worker_run(array_merge(array($worker_hostile), $worker_upload));
expect('the terminal gets the encoded address', strpos($worker_result->message, 'another site, ' . $worker_shown . '.') !== false, true);
expect('the terminal text is printable ASCII with no markup', preg_match('/[^\x20-\x7e]|[<>"&]/', $worker_result->message), 0);
$worker_result = $worker_remove(array($worker_hostile, $worker_gone));
expect('the removal message uses the same form', strpos($worker_result->message, $worker_shown) !== false && strpos($worker_result->message, '<') === false, true);
$worker_long = $worker_binding('https://a.example/' . str_repeat('<', 100));
$worker_stopped('an address too long to show', $worker_run(array_merge(array($worker_long), $worker_upload)), 'skyphusion_ai_worker_unknown_site');

// N6, S3. The settings screen: a stop, then a choice of its own.
$GLOBALS['cfais_can']['manage_options'] = true;
$worker_press = static function (array $bodies) use ($worker_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
    $GLOBALS['cfais_bodies'] = $bodies;
    $GLOBALS['cfais_calls'] = 0;
    skyphusion_ai_worker_handle_deploy();
};
$worker_press(array_merge(array($worker_hostile), $worker_upload));
expect('the stop holds the address only', get_transient(skyphusion_ai_worker_notice_key()), array('other_site' => $worker_shown));
ob_start();
skyphusion_ai_worker_render();
$worker_screen = (string) ob_get_clean();
expect('the screen names the other site', strpos($worker_screen, 'another site, ' . $worker_shown . '.') !== false, true);
expect('the screen has no live markup', strpos($worker_screen, '<script') === false, true);
expect('the screen offers the choice', strpos($worker_screen, 'value="skyphusion_ai_worker_replace"') !== false && strpos($worker_screen, 'name="skyphusion_ai_worker_replace" value="' . $worker_shown . '"') !== false, true);
$worker_replace = static function ($address, array $bodies) use ($worker_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $worker_record;
    $GLOBALS['cfais_bodies'] = $bodies;
    $GLOBALS['cfais_calls'] = 0;
    $_POST = null === $address ? array() : array('skyphusion_ai_worker_replace' => $address);
    try {
        skyphusion_ai_worker_handle_replace();
    } catch (RuntimeException $error) {
        $_POST = array();
        return $error->getMessage();
    }
    $_POST = array();
    return $GLOBALS['cfais_calls'];
};
$worker_takeover = array($worker_other, $worker_upload[0], $worker_upload[1], $worker_upload[2], $worker_upload[3], $worker_ours);
expect('the choice uploads', $worker_replace('other.example', $worker_takeover), 6);
expect('the nonce holds the hash of the address', end($GLOBALS['cfais_nonce_actions']), 'skyphusion_ai_worker_replace_' . hash('sha256', 'other.example'));
$GLOBALS['cfais_bad_nonce'] = true;
expect('no good nonce, no call', array($worker_replace('other.example', $worker_takeover), $GLOBALS['cfais_calls']), array('bad_nonce', 0));
unset($GLOBALS['cfais_bad_nonce']);
expect('no address, no call', $worker_replace(null, $worker_takeover), 0);
expect('a raw address is not a choice', $worker_replace('<other.example>', $worker_takeover), 0);
unset($GLOBALS['cfais_can']['manage_options']);
expect('the choice needs manage_options', $worker_replace('other.example', $worker_takeover), 0);
$GLOBALS['cfais_can']['manage_options'] = true;
$GLOBALS['cfais_multisite'] = true;
expect('on a network a site admin cannot replace', $worker_replace('other.example', $worker_takeover), 0);
$worker_press(array_merge(array($worker_other), $worker_upload));
ob_start();
skyphusion_ai_worker_render();
$worker_screen = (string) ob_get_clean();
expect('a site admin on a network gets no choice', strpos($worker_screen, 'value="skyphusion_ai_worker_replace"') === false && strpos($worker_screen, 'Only a network administrator') !== false, true);
$GLOBALS['cfais_can']['manage_network_options'] = true;
expect('a network administrator can replace', $worker_replace('other.example', $worker_takeover), 6);
unset($GLOBALS['cfais_multisite'], $GLOBALS['cfais_can']['manage_network_options']);
delete_transient(skyphusion_ai_worker_notice_key());

// N11. After another site took the Worker, a removal from this site deletes nothing.
$worker_result = $worker_remove(array($worker_other, $worker_gone));
expect('no delete after a takeover', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 1));
foreach (array('two bindings', 'a secret binding', 'a user part') as $worker_case) {
    $worker_result = $worker_remove(array($worker_reply($worker_unknown[$worker_case]), $worker_gone));
    expect($worker_case . ' is not deleted', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 1));
}
expect('uninstall does not delete after a takeover', array_column($worker_uninstall_run('other_site')['calls'], 'method'), array('GET'));
unset($GLOBALS['cfais_can']['manage_options']);

// Issue #307. A deploy that is not confirmed leaves a flag.
$worker_flag = 'skyphusion_ai_worker_pending';
$worker_only = array('account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$worker_screen_of = static function () {
    $GLOBALS['cfais_can']['manage_options'] = true;
    delete_transient(skyphusion_ai_worker_notice_key());
    ob_start();
    skyphusion_ai_worker_render();
    unset($GLOBALS['cfais_can']['manage_options']);
    return (string) ob_get_clean();
};
$worker_reset_state = static function ($record = null, $pending = null) {
    unset($GLOBALS['cfais_options']['skyphusion_ai_worker'], $GLOBALS['cfais_options']['skyphusion_ai_worker_pending']);
    if (null !== $record) {
        $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $record;
    }
    if (null !== $pending) {
        $GLOBALS['cfais_options']['skyphusion_ai_worker_pending'] = $pending;
    }
};
// Runs a deploy and calls $at_upload when the upload is sent.
$worker_upload_with = static function (callable $at_upload, array $statuses = array()) use ($worker_ours) {
    $GLOBALS['cfais_statuses'] = $statuses;
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_body_from_request'] = static function ($sent) use ($at_upload, $worker_ours) {
        return '' === $sent ? $worker_ours : $at_upload();
    };
    try {
        return skyphusion_ai_worker_deploy();
    } finally {
        unset($GLOBALS['cfais_body_from_request']);
        $GLOBALS['cfais_statuses'] = array();
    }
};
// N13. Saved before the upload.
$worker_reset_state();
$worker_seen = array();
try {
    $worker_upload_with(static function () use (&$worker_seen, $worker_flag) {
        $worker_seen = array(get_option('skyphusion_ai_worker', array()), 0 < (int) get_option($worker_flag, 0));
        throw new RuntimeException('the request died');
    });
} catch (RuntimeException $error) {
    $worker_seen[] = $error->getMessage();
}
expect('the account id and the flag are saved before the upload', $worker_seen, array($worker_only, true, 'the request died'));
expect('a request that dies in the upload leaves both', array(get_option('skyphusion_ai_worker', array()), 0 < (int) get_option($worker_flag, 0)), array($worker_only, true));
$worker_refuse = static function () use ($worker_refused) {
    return $worker_refused;
};
$worker_reset_state();
$worker_upload_with($worker_refuse, array(200, 400));
expect('a refused first upload leaves no record and no flag', array(get_option('skyphusion_ai_worker', array()), get_option($worker_flag, 0)), array(array(), 0));
$worker_reset_state($worker_record, 1700000000);
$worker_upload_with($worker_refuse, array(200, 400));
expect('a refused upload keeps the earlier record and flag', array(get_option('skyphusion_ai_worker', array()), get_option($worker_flag, 0)), array($worker_record, 1700000000));
foreach (array('a server error' => array(200, 502), 'a 2xx without success' => array(200, 200)) as $worker_case => $worker_how) {
    $worker_reset_state();
    $worker_upload_with($worker_refuse, $worker_how);
    expect($worker_case . ' on the upload keeps the flag', array(get_option('skyphusion_ai_worker', array()), 0 < (int) get_option($worker_flag, 0)), array($worker_only, true));
}
foreach (array('the flag' => $worker_flag, 'the account id' => 'skyphusion_ai_worker') as $worker_case => $worker_fails) {
    $worker_reset_state();
    $GLOBALS['cfais_option_write_fails'] = $worker_fails;
    $worker_result = $worker_upload_with($worker_refuse);
    unset($GLOBALS['cfais_option_write_fails']);
    expect('no upload when ' . $worker_case . ' does not save', array(is_wp_error($worker_result), $GLOBALS['cfais_calls']), array(true, 1));
    expect('and nothing stays when ' . $worker_case . ' does not save', array(get_option('skyphusion_ai_worker', array()), get_option($worker_flag, 0)), array(array(), 0));
}
// Cleared only after the final record reads back.
$worker_reset_state(null, 1700000000);
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
skyphusion_ai_worker_deploy();
expect('a good deploy clears the flag', get_option($worker_flag, 0), 0);
$worker_reset_state($worker_record);
$GLOBALS['cfais_bodies'] = array($worker_ours, '{"success":true,"result":{}}', $worker_refused);
$GLOBALS['cfais_statuses'] = array(200, 200, 502);
skyphusion_ai_worker_deploy();
$GLOBALS['cfais_statuses'] = array();
expect('a failure after the upload keeps the flag', 0 < (int) get_option($worker_flag, 0), true);
// S1. A lost race keeps the flag.
$worker_reset_state($worker_record);
$worker_raced = $worker_ok_bodies;
$worker_raced[5] = $worker_binding('https://other.example');
$GLOBALS['cfais_bodies'] = $worker_raced;
skyphusion_ai_worker_deploy();
expect('a lost race keeps the flag', 0 < (int) get_option($worker_flag, 0), true);
// N14. The flag decides nothing.
$worker_reset_state($worker_record, 1700000000);
$GLOBALS['cfais_bodies'] = array_merge(array($worker_binding('https://other.example')), array_slice($worker_ok_bodies, 1));
$GLOBALS['cfais_calls'] = 0;
$worker_result = skyphusion_ai_worker_deploy();
expect('with the flag, another site still stops the deploy', array($worker_result->get_error_code(), $GLOBALS['cfais_calls']), array('skyphusion_ai_worker_other_site', 1));
$GLOBALS['cfais_bodies'] = $worker_ok_bodies;
expect('with the flag, this site deploys with no choice', is_wp_error(skyphusion_ai_worker_deploy()), false);
// N15. A lost reply to a replace has its own fixed text.
$worker_reset_state($worker_record);
$GLOBALS['cfais_body_from_request'] = static function ($sent) use ($worker_binding) {
    return '' === $sent ? $worker_binding('https://other.example') : '<html></html>';
};
$worker_result = skyphusion_ai_worker_deploy('other.example');
unset($GLOBALS['cfais_body_from_request']);
expect('a lost replace says the other Worker may or may not be replaced', $worker_result->message, 'The reply from Cloudflare was lost. The Worker of the other site may or may not be replaced. Deploy the Worker again to check it.');
expect('a lost replace keeps the flag', 0 < (int) get_option($worker_flag, 0), true);
// The screen.
$worker_warning = 'A deploy was not confirmed. A Worker may be live';
$worker_reset_state($worker_record + array('url' => 'https://skyphusion-ai.example-sub.workers.dev'), 1700000000);
$worker_screen = $worker_screen_of();
expect('the screen warns and gives the time', strpos($worker_screen, $worker_warning) !== false && strpos($worker_screen, 'Last try: 2023-11-14 22:13 UTC.') !== false, true);
$worker_reset_state($worker_only, 1700000000);
$worker_screen = $worker_screen_of();
expect('a first deploy that is not confirmed does not say Not deployed', array(strpos($worker_screen, $worker_warning) !== false, strpos($worker_screen, 'Not deployed.')), array(true, false));
$worker_reset_state($worker_only);
expect('a record with only the account id warns with no flag too', strpos($worker_screen_of(), $worker_warning) !== false, true);
$worker_reset_state();
$worker_screen = $worker_screen_of();
expect('with nothing saved there is no warning', array(strpos($worker_screen, $worker_warning), strpos($worker_screen, 'Not deployed.') !== false), array(false, true));
// N33. Removal, Forget, reset and uninstall delete the flag.
$worker_reset_state($worker_record, 1700000000);
$worker_remove(array($worker_ours, $worker_gone));
expect('a confirmed removal deletes the flag', get_option($worker_flag, 0), 0);
$worker_reset_state($worker_record, 1700000000);
skyphusion_ai_worker_forget();
expect('Forget deletes the flag', get_option($worker_flag, 0), 0);
expect('reset deletes the flag', strpos((string) file_get_contents(dirname(__DIR__) . '/includes/reset.php'), "'skyphusion_ai_worker_pending',") !== false, true);
expect('uninstall.php deletes the flag', strpos((string) file_get_contents(dirname(__DIR__) . '/uninstall.php'), "delete_option( 'skyphusion_ai_worker_pending' );") !== false, true);
$worker_reset_state();

// Issue #332. A damaged time is not printed. The warning stays.
foreach (array('a list' => array(1), 'a far future number' => 99999999999, 'the number one' => 1, 'two days ahead' => time() + 172800) as $worker_case => $worker_value) {
    $worker_reset_state($worker_record, $worker_value);
    $worker_screen = $worker_screen_of();
    expect($worker_case . ' as the flag warns with no time', array(strpos($worker_screen, 'A deploy was not confirmed.') !== false, strpos($worker_screen, 'Last try:')), array(true, false));
}
$worker_reset_state($worker_record, time());
expect('the time of now is printed', strpos($worker_screen_of(), 'Last try: ') !== false, true);
$worker_reset_state();

// Issue #332. The warning changes nothing else, so no other code reads the flag.
$worker_readers = array();
$worker_root = dirname(__DIR__);
foreach (array_merge(glob($worker_root . '/*.php'), glob($worker_root . '/includes/*.php')) as $worker_file) {
    $worker_in = '';
    $worker_prior = 0;
    foreach (token_get_all((string) file_get_contents($worker_file)) as $worker_tok) {
        if (!is_array($worker_tok) || in_array($worker_tok[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            continue;
        }
        $worker_named = trim($worker_tok[1], '\'"\\');
        if (T_FUNCTION === $worker_prior && T_STRING === $worker_tok[0]) {
            $worker_in = $worker_named;
        } elseif (1 === preg_match('/^skyphusion_ai_worker_pending(_name)?$/', $worker_named)) {
            $worker_readers[] = basename($worker_file) . ':' . $worker_in . ':' . $worker_named;
        }
        $worker_prior = $worker_tok[0];
    }
}
$worker_readers = array_values(array_unique($worker_readers));
sort($worker_readers);
// The deploy saves the earlier value, the write reads itself back, and the screen warns.
expect('no new code reads the pending flag', $worker_readers, array(
    // It names the option to delete. It does not read it.
    'embed-hold.php:skyphusion_ai_embed_copy_options:skyphusion_ai_worker_pending_name',
    'reset.php:skyphusion_ai_reset_option_names:skyphusion_ai_worker_pending',
    // It decides if the token is asked for, not if the Worker is removed (issue #467).
    'uninstall.php:skyphusion_ai_uninstall_load_token:skyphusion_ai_worker_pending',
    // It decides if a warning is shown after the delete (issue #478).
    'uninstall.php:skyphusion_ai_uninstall_note_worker:skyphusion_ai_worker_pending',
    'uninstall.php:skyphusion_ai_uninstall_site:skyphusion_ai_worker_pending',
    'worker.php:skyphusion_ai_worker_clear_pending:skyphusion_ai_worker_pending_name',
    'worker.php:skyphusion_ai_worker_deploy_locked:skyphusion_ai_worker_pending',
    'worker.php:skyphusion_ai_worker_mark_pending:skyphusion_ai_worker_pending',
    'worker.php:skyphusion_ai_worker_mark_pending:skyphusion_ai_worker_pending_name',
    'worker.php:skyphusion_ai_worker_pending:skyphusion_ai_worker_pending_name',
    'worker.php:skyphusion_ai_worker_pending_name:skyphusion_ai_worker_pending',
    // The notice on the Plugins screen (issue #478).
    'worker.php:skyphusion_ai_worker_plugin_row:skyphusion_ai_worker_pending',
    'worker.php:skyphusion_ai_worker_render:skyphusion_ai_worker_pending',
    // It decides if a warning is shown after the delete, not if the Worker is removed (issue #478).
    'worker.php:skyphusion_ai_worker_uninstall:skyphusion_ai_worker_pending',
));

// N12. The known callers of the deploy and the removal, and no other.
$worker_callers = array();
$worker_names = '/^skyphusion_ai_worker_(cli_deploy|cli_remove|handle_deploy|handle_replace|handle_remove|uninstall|deploy|deploy_locked|remove|remove_locked)$/';
$worker_root = dirname(__DIR__);
$worker_files = array_merge(glob($worker_root . '/*.php'), glob($worker_root . '/includes/*.php'));
foreach ($worker_files as $worker_file) {
    $worker_tokens = array_values(array_filter(token_get_all((string) file_get_contents($worker_file)), static function ($token) {
        return !is_array($token) || !in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true);
    }));
    $worker_in = '';
    $worker_depth = 0;
    foreach ($worker_tokens as $worker_at => $worker_tok) {
        if ('{' === $worker_tok || (is_array($worker_tok) && in_array($worker_tok[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
            ++$worker_depth;
        } elseif ('}' === $worker_tok && 0 === --$worker_depth) {
            $worker_in = '';
        }
        if (!is_array($worker_tok)) {
            continue;
        }
        $worker_prior = $worker_tokens[$worker_at - 1] ?? '';
        if (T_STRING === $worker_tok[0] && is_array($worker_prior) && T_FUNCTION === $worker_prior[0]) {
            $worker_in = 0 === $worker_depth ? $worker_tok[1] : $worker_in;
            continue;
        }
        $worker_named = trim($worker_tok[1], '\'"\\');
        if (!in_array($worker_tok[0], array(T_STRING, T_CONSTANT_ENCAPSED_STRING, T_NAME_FULLY_QUALIFIED), true) || 1 !== preg_match($worker_names, $worker_named)) {
            continue;
        }
        // The same text names a nonce and a lock. Each other string can be a callback.
        $worker_head = $worker_tokens[$worker_at - 2] ?? '';
        if (T_CONSTANT_ENCAPSED_STRING === $worker_tok[0] && '(' === $worker_prior && is_array($worker_head) && in_array($worker_head[1], array('check_admin_referer', 'wp_nonce_field', 'create_lock', 'release_lock'), true)) {
            continue;
        }
        $worker_callers[] = basename($worker_file) . ':' . $worker_in . ':' . $worker_named;
    }
}
sort($worker_callers);
expect('only the settings handlers, WP-CLI and uninstall reach the deploy and the removal', $worker_callers, array(
    'uninstall.php::skyphusion_ai_worker_uninstall',
    'worker.php::skyphusion_ai_worker_cli_deploy',
    'worker.php::skyphusion_ai_worker_cli_remove',
    'worker.php::skyphusion_ai_worker_handle_deploy',
    'worker.php::skyphusion_ai_worker_handle_remove',
    'worker.php::skyphusion_ai_worker_handle_replace',
    'worker.php:skyphusion_ai_worker_cli_deploy:skyphusion_ai_worker_deploy',
    'worker.php:skyphusion_ai_worker_cli_remove:skyphusion_ai_worker_remove',
    'worker.php:skyphusion_ai_worker_deploy:skyphusion_ai_worker_deploy_locked',
    'worker.php:skyphusion_ai_worker_handle_deploy:skyphusion_ai_worker_deploy',
    'worker.php:skyphusion_ai_worker_handle_remove:skyphusion_ai_worker_remove',
    'worker.php:skyphusion_ai_worker_handle_replace:skyphusion_ai_worker_deploy',
    'worker.php:skyphusion_ai_worker_remove:skyphusion_ai_worker_remove_locked',
    'worker.php:skyphusion_ai_worker_uninstall:skyphusion_ai_worker_remove',
));

$worker_uninstall = (string) file_get_contents(dirname(__DIR__) . '/uninstall.php');
expect('uninstall removes the worker option', strpos($worker_uninstall, 'skyphusion_ai_worker') !== false, true);
$worker_pin = (string) file_get_contents(dirname(__DIR__) . '/includes/endpoint.php');
expect('the snippet pin stays', strpos($worker_pin, "define( 'SKYPHUSION_AI_SNIPPET', '0.0.25' )") !== false, true);

unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
unset($GLOBALS['cfais_options']['skyphusion_ai_backfill']);
unset($GLOBALS['skyphusion_ai_backfill_seo']);
unset($GLOBALS['skyphusion_ai_backfill_candidates']);
unset($GLOBALS['skyphusion_ai_member_roles']);
unset($GLOBALS['cfais_options']['skyphusion_ai_member']);
unset($GLOBALS['cfais_user_id']);
unset($GLOBALS['cfais_can']['read']);
unset($GLOBALS['cfais_can']['manage_options']);
$GLOBALS['wpdb'] = $worker_prev_wpdb;
if (null === $worker_prev_assistant) {
    unset($GLOBALS['cfais_options']['skyphusion_ai_assistant']);
} else {
    $GLOBALS['cfais_options']['skyphusion_ai_assistant'] = $worker_prev_assistant;
}
if (false === $worker_prev_key || '' === $worker_prev_key) {
    putenv('CLOUDFLARE_API_KEY');
} else {
    putenv('CLOUDFLARE_API_KEY=' . $worker_prev_key);
}
if (false === $worker_prev_account || '' === $worker_prev_account) {
    putenv('CLOUDFLARE_ACCOUNT_ID');
} else {
    putenv('CLOUDFLARE_ACCOUNT_ID=' . $worker_prev_account);
}
