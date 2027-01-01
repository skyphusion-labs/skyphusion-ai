<?php
/**
 * Site assistant. Loaded after insights-test.php.
 * The assistant is off until the admin turns it on.
 */

if (!function_exists('skyphusion_ai_assistant_ask')) {
    require_once dirname(__DIR__) . '/includes/assistant.php';
}

$assistant_prev_key = getenv('CLOUDFLARE_API_KEY');
$assistant_prev_account = getenv('CLOUDFLARE_ACCOUNT_ID');
$assistant_token = 'sentinel-token-' . str_repeat('a', 30);
putenv('CLOUDFLARE_API_KEY=' . $assistant_token);
putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$GLOBALS['cfais_settings'] = array(
    'endpoint' => 'https://abc123.search.ai.cloudflare.com',
    'lead_search' => true,
    'account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'gateway_id' => '',
);
$GLOBALS['cfais_status'] = 200;

function assistant_clear()
{
    $GLOBALS['cfais_calls'] = 0;
    unset($GLOBALS['cfais_bodies']);
    $GLOBALS['cfais_last_post'] = array('marker' => 1);
    $GLOBALS['cfais_last_request'] = array();
}

$assistant_embed = '{"result":{"data":[[0.25,0.5]]}}';
$assistant_query = '{"success":true,"result":{"matches":[{"id":"p6","score":0.5,"metadata":{"title":"Linen shirt","post_id":"6","url":"https://shop.example/linen"}}]}}';
$assistant_text = '{"choices":[{"message":{"content":"The shirt is linen."}}]}';
$assistant_none = '{"success":true,"result":{"matches":[]}}';

assistant_clear();
$assistant_off = skyphusion_ai_assistant_ask('linen', false);
expect('the assistant is off by default', $assistant_off['state'], 'off');
expect('an off assistant makes no request', $GLOBALS['cfais_calls'], 0);
expect('the shortcode is empty while the assistant is off', skyphusion_ai_assistant_shortcode(), '');
$assistant_defaults = skyphusion_ai_assistant_config();
expect('the audience starts as roles', $assistant_defaults['audience'], 'roles');
expect('the capability starts as read', $assistant_defaults['capability'], 'read');
expect('rules start empty', $assistant_defaults['rules'], '');
expect('blocked topics start empty', $assistant_defaults['blocked'], array());
expect('the question check starts off', $assistant_defaults['safety'], 0);
expect('the assistant limit starts at zero', $assistant_defaults['limit'], 0);
expect('ten earlier turns is the default', $assistant_defaults['turns'], 10);
expect('the assistant stays off', $assistant_defaults['enabled'], 0);
$GLOBALS['cfais_user_id'] = 4;
$GLOBALS['cfais_can']['read'] = true;

skyphusion_ai_assistant_apply(array('enabled' => '1', 'save' => ''));
update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '',
    'created' => 0,
    'related' => 0,
), false);
assistant_clear();
$assistant_index = skyphusion_ai_assistant_ask('linen', false);
expect('a missing index does not call the model', $assistant_index['state'], 'not_created');
expect('a missing index makes no request', $GLOBALS['cfais_calls'], 0);

embed_ready();
assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_none);
$assistant_miss = skyphusion_ai_assistant_ask('unknown item', false);
expect('no matching page says so', $assistant_miss['state'], 'empty');
expect('no matching page uses the fixed sentence', $assistant_miss['answer'], 'I cannot find an answer on this site.');
expect('no matching page does not cite anything', $assistant_miss['citations'], array());
expect('no matching page does not call the text model', $GLOBALS['cfais_calls'], 2);
$assistant_post_url = isset($GLOBALS['cfais_last_post']['url']) ? (string) $GLOBALS['cfais_last_post']['url'] : '';
expect('the miss stays on the embeddings model', strpos($assistant_post_url, 'bge-large') !== false, true);
expect('the miss does not call the text model', strpos($assistant_post_url, 'llama') === false, true);

assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_query, $assistant_text);
$assistant_hit = skyphusion_ai_assistant_ask('linen', false);
expect('a matching page is answered', $assistant_hit['state'], 'answered');
expect('the answer is the model sentence', $assistant_hit['answer'], 'The shirt is linen.');
expect('the citation is the stored title', $assistant_hit['citations'][0]['title'], 'Linen shirt');
expect('the answer makes three requests', $GLOBALS['cfais_calls'], 3);
$assistant_post_url = isset($GLOBALS['cfais_last_post']['url']) ? (string) $GLOBALS['cfais_last_post']['url'] : '';
$assistant_post_body = isset($GLOBALS['cfais_last_post']['args']['body']) ? (string) $GLOBALS['cfais_last_post']['args']['body'] : '';
$assistant_model = skyphusion_ai_assistant_model();
expect('the text call uses the chat path', strpos($assistant_post_url, '/v1/chat/completions') !== false, true);
expect(
    'the text call uses the text model',
    strpos($assistant_post_body, trim((string) json_encode($assistant_model), '"')) !== false,
    true
);
expect('the text url does not carry the token', strpos($assistant_post_url, $assistant_token) === false, true);
$assistant_request_url = isset($GLOBALS['cfais_last_request']['url']) ? (string) $GLOBALS['cfais_last_request']['url'] : '';
expect('retrieval stays on vectorize', strpos($assistant_request_url, '/vectorize/v2/') !== false, true);
$assistant_html = skyphusion_ai_assistant_html($assistant_hit);
expect('the page lists the citation', strpos($assistant_html, 'Linen shirt') !== false, true);
expect('the page shows the answer', strpos($assistant_html, 'The shirt is linen.') !== false, true);
expect('the page does not show the token', strpos($assistant_html, $assistant_token) === false, true);

$assistant_saved = get_option('skyphusion_ai_assistant_chats', array());
expect('a chat is not saved without consent', $assistant_saved, array());

skyphusion_ai_assistant_apply(array('save' => '1'));
assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_query, $assistant_text);
skyphusion_ai_assistant_ask('linen', true);
$assistant_saved = get_option('skyphusion_ai_assistant_chats', array());
expect('consent stores the question', $assistant_saved[0]['question'], 'linen');
expect('consent stores the answer', $assistant_saved[0]['answer'], 'The shirt is linen.');
expect('a saved chat has no address', isset($assistant_saved[0]['ip']), false);

assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_query, $assistant_text);
skyphusion_ai_assistant_ask('wool', false);
$assistant_saved = get_option('skyphusion_ai_assistant_chats', array());
expect('a later chat without consent is not added', count($assistant_saved), 1);

update_option('skyphusion_ai_neurons', array(
    'day' => skyphusion_ai_neuron_today(),
    'neurons' => 10000,
    'estimated' => 0,
    'features' => array(),
    'mailed_80' => 1,
    'mailed_100' => 1,
), false);
assistant_clear();
$assistant_capped = skyphusion_ai_assistant_ask('linen', false);
expect('a spent budget blocks the assistant', $assistant_capped['state'], 'blocked');
expect('a spent budget makes no request', $GLOBALS['cfais_calls'], 0);
expect('a spent budget names the pause', strpos($assistant_capped['answer'], 'paused') !== false, true);
unset($GLOBALS['cfais_options']['skyphusion_ai_neurons']);

$GLOBALS['cfais_can']['manage_options'] = true;
ob_start();
skyphusion_ai_assistant_render();
$assistant_screen = (string) ob_get_clean();
expect('the screen offers the assistant switch', strpos($assistant_screen, 'name="skyphusion_ai_assistant_enabled"') !== false, true);
expect('the screen says the chat button stays', strpos($assistant_screen, 'The chat button stays as it is.') !== false, true);
expect('the screen does not show the token', strpos($assistant_screen, $assistant_token) === false, true);
expect('the screen says what the model gets', strpos($assistant_screen, 'The model gets the question and the page titles. It does not get the text of the pages.') !== false, true);

$assistant_form = skyphusion_ai_assistant_shortcode();
expect('the shortcode prints a form when the assistant is on', strpos($assistant_form, 'skyphusion_ai_assistant_question') !== false, true);
expect('the form asks before saving', strpos($assistant_form, 'skyphusion_ai_assistant_consent') !== false, true);

$assistant_src = (string) file_get_contents(dirname(__DIR__) . '/includes/assistant.php');
expect('the assistant does not read a remote address', strpos($assistant_src, 'REMOTE_ADDR') === false, true);
expect('the assistant uses the embedding index', strpos($assistant_src, 'skyphusion_ai_embed_search') !== false, true);
expect('the assistant stops at the neuron budget', strpos($assistant_src, 'skyphusion_ai_neuron_refusal') !== false, true);
$assistant_uninstall = (string) file_get_contents(dirname(__DIR__) . '/uninstall.php');
expect('uninstall removes the assistant option', strpos($assistant_uninstall, 'skyphusion_ai_assistant') !== false, true);

$GLOBALS['cfais_user_id'] = 0;
$GLOBALS['cfais_can']['read'] = true;
assistant_clear();
$assistant_closed = skyphusion_ai_assistant_ask('linen', false);
expect('a logged-out visitor stays out', $assistant_closed['state'], 'closed');
expect('a logged-out visitor makes no request', $GLOBALS['cfais_calls'], 0);
$GLOBALS['cfais_user_id'] = 4;
unset($GLOBALS['cfais_can']['read']);
assistant_clear();
$assistant_nocap = skyphusion_ai_assistant_ask('linen', false);
expect('a member without the capability stays out', $assistant_nocap['state'], 'closed');
expect('a member without the capability makes no request', $GLOBALS['cfais_calls'], 0);
$GLOBALS['cfais_can']['read'] = true;
skyphusion_ai_assistant_apply(array('audience' => 'public'));
$GLOBALS['cfais_user_id'] = 0;
assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_query, $assistant_text);
$assistant_public = skyphusion_ai_assistant_ask('linen', false);
expect('a public visitor is answered', $assistant_public['state'], 'answered');
$assistant_public_url = isset($GLOBALS['cfais_last_post']['url']) ? (string) $GLOBALS['cfais_last_post']['url'] : '';
expect('a public visitor does not call siteverify', strpos($assistant_public_url, 'siteverify') === false, true);
skyphusion_ai_assistant_apply(array('audience' => 'roles'));
$GLOBALS['cfais_user_id'] = 4;
update_option('skyphusion_ai_assistant', array_merge(skyphusion_ai_assistant_config(), array(
    'enabled' => 1,
    'limit' => 5,
    'day' => skyphusion_ai_neuron_today(),
    'neurons' => 5,
)), false);
assistant_clear();
$assistant_limited = skyphusion_ai_assistant_ask('linen', false);
expect('a spent assistant limit blocks the assistant', $assistant_limited['state'], 'blocked');
expect('a spent assistant limit makes no request', $GLOBALS['cfais_calls'], 0);
expect('a spent assistant limit leaves the site budget open', skyphusion_ai_neuron_at_cap(), false);
expect('a spent assistant limit leaves the text tool open', skyphusion_ai_tool_blocked('text'), false);
update_option('skyphusion_ai_assistant', array_merge(skyphusion_ai_assistant_config(), array(
    'enabled' => 1,
    'limit' => 5,
    'day' => '2000-01-01',
    'neurons' => 5,
)), false);
expect('yesterday does not spend the assistant', skyphusion_ai_assistant_limit_blocked(skyphusion_ai_assistant_config()), false);
update_option('skyphusion_ai_assistant', array_merge(skyphusion_ai_assistant_config(), array(
    'enabled' => 1,
    'limit' => 0,
    'day' => skyphusion_ai_neuron_today(),
    'neurons' => 9,
)), false);
expect('a zero assistant limit does not stop the job', skyphusion_ai_assistant_limit_blocked(skyphusion_ai_assistant_config()), false);
skyphusion_ai_assistant_apply(array(
    'blocked' => array('weapon'),
    'blocked_reply' => 'That topic is closed.',
    'rules' => 'Stay brief.',
    'turns' => 1,
));
assistant_clear();
$assistant_topic = skyphusion_ai_assistant_ask('a weapon question', false);
expect('a blocked topic does not call the model', $assistant_topic['state'], 'blocked');
expect('a blocked topic makes no request', $GLOBALS['cfais_calls'], 0);
expect('a blocked topic uses the saved reply', $assistant_topic['answer'], 'That topic is closed.');
update_option('skyphusion_ai_assistant_chats', array(
    array('question' => 'consented-archive-phrase', 'answer' => 'stored', 'at' => 1),
), false);
assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_query, $assistant_text);
$assistant_ruled = skyphusion_ai_assistant_ask('linen', false, array(
    array('question' => 'older-turn-phrase', 'answer' => 'old'),
    array('question' => 'newer-turn-phrase', 'answer' => 'new'),
));
expect('rules are sent with the question', strpos((string) $GLOBALS['cfais_last_post']['args']['body'], 'Stay brief.') !== false, true);
expect('one earlier turn is sent', strpos((string) $GLOBALS['cfais_last_post']['args']['body'], 'newer-turn-phrase') !== false, true);
expect('an older turn is left out', strpos((string) $GLOBALS['cfais_last_post']['args']['body'], 'older-turn-phrase') === false, true);
expect('a consented row is not copied into the prompt', strpos((string) $GLOBALS['cfais_last_post']['args']['body'], 'consented-archive-phrase') === false, true);

skyphusion_ai_assistant_apply(array('turns' => 10, 'rules' => '', 'blocked' => array()));
$assistant_window = array(
    array('question' => 'compact-oldest-phrase', 'answer' => 'old'),
);
for ($assistant_fill = 2; $assistant_fill <= 9; $assistant_fill++) {
    $assistant_window[] = array('question' => 'compact-fill-' . $assistant_fill, 'answer' => 'fill');
}
$assistant_window[] = array('question' => 'compact-newest-phrase', 'answer' => 'new');
assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_query, $assistant_text);
$assistant_ten = skyphusion_ai_assistant_ask('linen', false, $assistant_window);
expect('ten turns do not add a summary call', $GLOBALS['cfais_calls'], 3);
expect('ten turns still send the oldest phrase', strpos((string) $GLOBALS['cfais_last_post']['args']['body'], 'compact-oldest-phrase') !== false, true);
expect('ten turns send the newest phrase', strpos((string) $GLOBALS['cfais_last_post']['args']['body'], 'compact-newest-phrase') !== false, true);
expect('ten turns do not send the summary label', strpos((string) $GLOBALS['cfais_last_post']['args']['body'], 'Earlier talk:') === false, true);
expect('ten turns still answer', $assistant_ten['state'], 'answered');

$assistant_long = $assistant_window;
$assistant_long[] = array('question' => 'compact-eleventh-phrase', 'answer' => 'eleven', 'ip' => '203.0.113.9');
$assistant_saved_before = get_option('skyphusion_ai_assistant_chats', array());
$assistant_text_before = (int) skyphusion_ai_neuron_state()['features']['text'];
assistant_clear();
$GLOBALS['cfais_bodies'] = array(
    $assistant_embed,
    $assistant_embed,
    $assistant_query,
    '{"choices":[{"message":{"content":"A short earlier block."}}]}',
    $assistant_text,
);
$assistant_eleven = skyphusion_ai_assistant_ask('linen', false, $assistant_long);
$assistant_eleven_body = (string) $GLOBALS['cfais_last_post']['args']['body'];
expect('eleven turns make the summary call and the answer call', $GLOBALS['cfais_calls'], 4);
expect('the summary is one extra text call', skyphusion_ai_neuron_state()['features']['text'], $assistant_text_before + 2);
expect('the answer sends the summary block', strpos($assistant_eleven_body, 'A short earlier block.') !== false, true);
expect('the answer sends the summary label', strpos($assistant_eleven_body, 'Earlier talk:') !== false, true);
expect('the answer sends the latest turn', strpos($assistant_eleven_body, 'compact-eleventh-phrase') !== false, true);
expect('the answer sends a turn inside the latest ten', strpos($assistant_eleven_body, 'compact-newest-phrase') !== false, true);
expect('the answer leaves out the oldest turn', strpos($assistant_eleven_body, 'compact-oldest-phrase') === false, true);
expect('the answer does not send an address', strpos($assistant_eleven_body, '203.0.113.9') === false, true);
expect('an unsaved long chat is not stored', get_option('skyphusion_ai_assistant_chats', array()), $assistant_saved_before);
expect('the transcript still shows the oldest turn', strpos(skyphusion_ai_assistant_html($assistant_eleven), 'compact-oldest-phrase') !== false, true);
expect('the transcript still shows the answer', strpos(skyphusion_ai_assistant_html($assistant_eleven), 'The shirt is linen.') !== false, true);
expect('the transcript does not keep an address', isset($assistant_eleven['transcript'][0]['ip']), false);
$assistant_fields = skyphusion_ai_assistant_turn_fields($assistant_long);
expect('the form repeats the oldest turn', strpos($assistant_fields, 'compact-oldest-phrase') !== false, true);
expect('the form does not add an address field', strpos($assistant_fields, 'name="ip"') === false, true);
expect('the form does not print the address', strpos($assistant_fields, '203.0.113.9') === false, true);
$assistant_screen_src = (string) file_get_contents(dirname(__DIR__) . '/includes/assistant.php');
expect('the screen names the short summary', strpos($assistant_screen_src, 'one short summary of the older turns') !== false, true);
expect('the assistant still does not read a remote address', strpos($assistant_screen_src, 'REMOTE_ADDR') === false, true);

skyphusion_ai_assistant_apply(array('safety' => '1', 'rules' => '', 'blocked' => array(), 'turns' => 10));
assistant_clear();
$GLOBALS['cfais_bodies'] = array('{"choices":[{"message":{"content":"unsafe"}}]}');
$assistant_unsafe = skyphusion_ai_assistant_ask('linen', false);
$assistant_guard_url = isset($GLOBALS['cfais_last_post']['url']) ? (string) $GLOBALS['cfais_last_post']['url'] : '';
$assistant_guard_body = isset($GLOBALS['cfais_last_post']['args']['body']) ? (string) $GLOBALS['cfais_last_post']['args']['body'] : '';
expect('a question check uses the chat path', strpos($assistant_guard_url, '/v1/chat/completions') !== false, true);
expect('a question check uses the guard model', strpos($assistant_guard_body, 'llama-guard-3-8b') !== false, true);
expect('a question check that is not safe skips the writing model', strpos($assistant_guard_body, skyphusion_ai_assistant_model()) === false, true);
expect('a question check makes one request', $GLOBALS['cfais_calls'], 1);
expect('a question check is counted on the assistant', skyphusion_ai_assistant_config()['day'], skyphusion_ai_neuron_today());
expect('an unsafe question is blocked', $assistant_unsafe['state'], 'blocked');
skyphusion_ai_assistant_apply(array('safety' => ''));
assistant_clear();
$GLOBALS['cfais_bodies'] = array($assistant_embed, $assistant_embed, $assistant_query, $assistant_text);
skyphusion_ai_assistant_ask('cotton', false);
$assistant_plain_body = isset($GLOBALS['cfais_last_post']['args']['body']) ? (string) $GLOBALS['cfais_last_post']['args']['body'] : '';
expect('the writing call does not use the guard model', strpos($assistant_plain_body, 'llama-guard') === false, true);
update_option('skyphusion_ai_assistant', array_merge(skyphusion_ai_assistant_config(), array(
    'enabled' => 1,
    'limit' => 10,
    'day' => skyphusion_ai_neuron_today(),
    'neurons' => 8,
)), false);
ob_start();
skyphusion_ai_assistant_render();
$assistant_amber = (string) ob_get_clean();
expect('eight of ten is amber', strpos($assistant_amber, 'usage-amber') !== false, true);
expect('eight of ten is not red', strpos($assistant_amber, 'usage-red') === false, true);
expect('the amber screen keeps the chat button sentence', strpos($assistant_amber, 'The chat button stays as it is.') !== false, true);
expect('the amber screen has no address', strpos($assistant_amber, 'REMOTE_ADDR') === false, true);
update_option('skyphusion_ai_assistant', array_merge(skyphusion_ai_assistant_config(), array(
    'neurons' => 10,
)), false);
ob_start();
skyphusion_ai_assistant_render();
$assistant_red = (string) ob_get_clean();
expect('ten of ten is red', strpos($assistant_red, 'usage-red') !== false, true);
skyphusion_ai_assistant_apply(array('limit' => 0));
ob_start();
skyphusion_ai_assistant_render();
$assistant_open = (string) ob_get_clean();
expect('a zero limit has no amber marker', strpos($assistant_open, 'usage-amber') === false, true);
expect('a zero limit has no red marker', strpos($assistant_open, 'usage-red') === false, true);

$cite_strings = $GLOBALS['cfai_stock_test_strings'];
$cite_plural = $GLOBALS['cfai_stock_test_plural'];
$GLOBALS['cfai_stock_test_strings'] = array();
$GLOBALS['cfai_stock_test_plural'] = '%d available.';
embed_ready();
$GLOBALS['cfais_user_id'] = 4;
$GLOBALS['cfais_can']['read'] = true;
skyphusion_ai_assistant_apply(array(
    'enabled' => '1',
    'audience' => 'roles',
    'safety' => '',
    'limit' => 0,
));

function assistant_product_cite_ask($metadata, $question)
{
    assistant_clear();
    $match = array(
        'id' => 'p6',
        'score' => 0.5,
        'metadata' => $metadata,
    );
    $query = json_encode(array(
        'success' => true,
        'result' => array('matches' => array($match)),
    ));
    $GLOBALS['cfais_bodies'] = array(
        $GLOBALS['assistant_embed_body'],
        $GLOBALS['assistant_embed_body'],
        $query,
        $GLOBALS['assistant_text_body'],
    );
    $result = skyphusion_ai_assistant_ask($question, false);
    return array($result, skyphusion_ai_assistant_html($result), $GLOBALS['cfais_calls']);
}

$GLOBALS['assistant_embed_body'] = $assistant_embed;
$GLOBALS['assistant_text_body'] = $assistant_text;

function assistant_product_page_shows_indexed_facts()
{
    list($result, $html, $calls) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'image' => 'https://shop.example/linen.jpg',
        'sku' => 'SHIRT-1',
        'stock_status' => 'instock',
        'count' => 4,
        'description' => 'SKU SHIRT-1. In stock. 4 available.',
    ), 'cite-product-shirt');
    expect('a product cite is still an answer', $result['state'], 'answered');
    expect('a product cite still makes three requests', $calls, 3);
    expect('a product cite links to the product', strpos($html, 'href="https://shop.example/linen"') !== false, true);
    expect('a product cite names the product', strpos($html, 'Linen shirt') !== false, true);
    expect('a product cite shows the page image', strpos($html, 'src="https://shop.example/linen.jpg"') !== false, true);
    expect('a product cite shows the sku', strpos($html, 'SKU SHIRT-1.') !== false, true);
    expect('a product cite shows the stock status', strpos($html, 'In stock.') !== false, true);
    expect('a product cite shows the managed count', strpos($html, '4 available.') !== false, true);
    ob_start();
    skyphusion_ai_assistant_stream_citations($result['citations']);
    $event = (string) ob_get_clean();
    expect('the stream cites the sku', strpos($event, 'SKU SHIRT-1.') !== false, true);
    expect('the stream cites the image', strpos($event, 'linen.jpg') !== false, true);

    list($script_result, $script_html, $script_calls) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'sku' => '<script>',
        'stock_status' => 'instock',
        'count' => 4,
    ), 'cite-hostile-sku');
    expect('a hostile sku is still an answer', $script_result['state'], 'answered');
    expect('a hostile sku still makes three requests', $script_calls, 3);
    expect('a hostile sku is escaped', strpos($script_html, 'SKU &lt;script&gt;.') !== false, true);
    expect('a hostile sku cannot open a tag', strpos($script_html, '<script') === false, true);
}
assistant_product_page_shows_indexed_facts();

function assistant_non_product_page_hides_product_facts()
{
    list(, $html, $calls) = assistant_product_cite_ask(array(
        'title' => 'Care notes',
        'post_id' => '6',
        'post_type' => 'post',
        'url' => 'https://shop.example/care',
        'description' => 'How to wash linen.',
    ), 'cite-care-notes');
    expect('a page cite still makes three requests', $calls, 3);
    expect('a page cite links the title', strpos($html, 'href="https://shop.example/care"') !== false, true);
    expect('a page cite names the page', strpos($html, 'Care notes') !== false, true);
    expect('a page cite does not show a sku', strpos($html, 'SKU') === false, true);
    expect('a page cite does not show in stock', strpos($html, 'In stock.') === false, true);
    expect('a page cite does not show out of stock', strpos($html, 'Out of stock.') === false, true);
    expect('a page cite does not show backorder', strpos($html, 'On backorder.') === false, true);
    expect('a page cite does not show a count', strpos($html, 'available.') === false, true);
    expect('a page cite does not show an image', strpos($html, '<img') === false, true);
    expect('a page cite does not dump the description', strpos($html, 'How to wash linen.') === false, true);
}
assistant_non_product_page_hides_product_facts();

function assistant_missing_product_facts_are_not_invented()
{
    list(, $no_image,) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'sku' => 'SHIRT-1',
        'stock_status' => 'instock',
        'count' => 4,
    ), 'cite-missing-image');
    expect('a missing image is not invented', strpos($no_image, '<img') === false, true);
    expect('a missing image keeps the sku', strpos($no_image, 'SKU SHIRT-1.') !== false, true);

    list(, $no_sku,) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'image' => 'https://shop.example/linen.jpg',
        'stock_status' => 'instock',
        'count' => 4,
    ), 'cite-missing-sku');
    expect('a missing sku is not invented', strpos($no_sku, 'SKU') === false, true);
    expect('a missing sku keeps the status', strpos($no_sku, 'In stock.') !== false, true);

    list(, $no_status,) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'sku' => 'SHIRT-1',
        'count' => 4,
    ), 'cite-missing-status');
    expect('a missing status does not say in stock', strpos($no_status, 'In stock.') === false, true);
    expect('a missing status does not say out of stock', strpos($no_status, 'Out of stock.') === false, true);
    expect('a missing status does not say backorder', strpos($no_status, 'On backorder.') === false, true);
    expect('a missing status keeps the sku', strpos($no_status, 'SKU SHIRT-1.') !== false, true);

    list(, $unmanaged,) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'sku' => 'SHIRT-1',
        'stock_status' => 'instock',
    ), 'cite-unmanaged-stock');
    expect('an unmanaged product shows the sku', strpos($unmanaged, 'SKU SHIRT-1.') !== false, true);
    expect('an unmanaged product shows the status', strpos($unmanaged, 'In stock.') !== false, true);
    expect('an unmanaged product does not invent a count', strpos($unmanaged, 'available') === false, true);

    list(, $negative,) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'sku' => 'SHIRT-1',
        'stock_status' => 'onbackorder',
        'count' => -8,
    ), 'cite-negative-count');
    expect('a negative count is not printed', strpos($negative, '8') === false, true);
    expect('a negative count does not invent a count', strpos($negative, 'available') === false, true);
    expect('a negative count keeps the sku', strpos($negative, 'SKU SHIRT-1.') !== false, true);

    list(, $zero,) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'sku' => 'SHIRT-1',
        'stock_status' => 'instock',
        'count' => 0,
    ), 'cite-zero-count');
    expect('zero available is shown', strpos($zero, '0 available.') !== false, true);
    expect('an empty image string is not a placeholder', strpos(skyphusion_ai_assistant_html(skyphusion_ai_assistant_result('answered', 'The shirt is linen.', array(array(
        'title' => 'Linen shirt',
        'url' => 'https://shop.example/linen',
        'post_type' => 'product',
        'image' => '',
        'sku' => 'SHIRT-1',
        'stock_status' => 'instock',
    )))), 'src=""') === false, true);
}
assistant_missing_product_facts_are_not_invented();

function assistant_answer_html_has_no_cart_or_order()
{
    list($result, $html, $calls) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'image' => 'https://shop.example/linen.jpg',
        'sku' => 'SHIRT-1',
        'stock_status' => 'instock',
        'count' => 4,
    ), 'cite-no-cart');
    expect('the product answer has no add-to-cart control', strpos($html, 'add-to-cart') === false, true);
    expect('the product answer has no add_to_cart control', strpos($html, 'add_to_cart') === false, true);
    expect('the product answer has no cart button class', strpos($html, 'single_add_to_cart_button') === false, true);
    expect('the product answer does not look up an order', strpos($html, 'wc_get_order') === false, true);
    expect('the product answer is still three requests', $calls, 3);
    $GLOBALS['cfais_user_id'] = 0;
    skyphusion_ai_assistant_apply(array('audience' => 'public'));
    list($public_result, $public_html, $public_calls) = assistant_product_cite_ask(array(
        'title' => 'Linen shirt',
        'post_id' => '6',
        'post_type' => 'product',
        'url' => 'https://shop.example/linen',
        'image' => 'https://shop.example/linen.jpg',
        'sku' => 'SHIRT-1',
        'stock_status' => 'instock',
        'count' => 4,
    ), 'cite-public-visitor');
    expect('a logged-out visitor is still answered', $public_result['state'], 'answered');
    expect('a logged-out visitor still makes three requests', $public_calls, 3);
    expect('a logged-out visitor still sees the product', strpos($public_html, 'SKU SHIRT-1.') !== false, true);
    expect('a logged-out visitor has no add-to-cart control', strpos($public_html, 'add-to-cart') === false, true);
    expect('a logged-out visitor has no add_to_cart control', strpos($public_html, 'add_to_cart') === false, true);
    expect('a logged-out visitor does not look up an order', strpos($public_html, 'wc_get_order') === false, true);
    $GLOBALS['cfais_user_id'] = 4;
    skyphusion_ai_assistant_apply(array('audience' => 'roles'));
}
assistant_answer_html_has_no_cart_or_order();

if (!defined('SKYPHUSION_AI_VERSION')) {
    define('SKYPHUSION_AI_VERSION', '0.0.0-test');
}
if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style($handle, $src = '', $deps = array(), $ver = false, $media = 'all')
    {
        $GLOBALS['cfais_styles'][$handle] = $src;
    }
}
if (!function_exists('plugins_url')) {
    function plugins_url($path = '', $plugin = '')
    {
        return 'https://example.test/wp-content/plugins/skyphusion-ai/' . ltrim($path, '/');
    }
}

function assistant_result_images_are_thumbnails()
{
    $row = array(
        'title' => 'Linen shirt',
        'url' => 'https://shop.example/linen',
        'lines' => array(),
    );
    $with = skyphusion_ai_assistant_html(skyphusion_ai_assistant_result('answered', 'Linen.', array($row + array('image' => 'https://shop.example/linen.jpg'))));
    expect('a result image is a thumbnail', strpos($with, '<img class="skyphusion-ai-assistant-thumb"') !== false, true);
    expect('a result image has a size before the style loads', strpos($with, 'width="64" height="64"') !== false, true);
    $without = skyphusion_ai_assistant_html(skyphusion_ai_assistant_result('answered', 'Linen.', array($row)));
    expect('a result with no image has no image', strpos($without, '<img') === false, true);
    expect('a result with no image keeps its title', strpos($without, '>Linen shirt</a>') !== false, true);

    $GLOBALS['cfais_styles'] = array();
    skyphusion_ai_assistant_apply(array('enabled' => ''));
    skyphusion_ai_assistant_shortcode();
    expect('an off assistant loads no style', $GLOBALS['cfais_styles'], array());
    skyphusion_ai_assistant_apply(array('enabled' => '1'));
    skyphusion_ai_assistant_shortcode();
    $src = isset($GLOBALS['cfais_styles']['skyphusion-ai-assistant']) ? $GLOBALS['cfais_styles']['skyphusion-ai-assistant'] : '';
    expect('the assistant loads its style', substr($src, -strlen('assets/assistant.css')), 'assets/assistant.css');
    unset($GLOBALS['cfais_styles']);
}
assistant_result_images_are_thumbnails();

$GLOBALS['cfai_stock_test_strings'] = $cite_strings;
$GLOBALS['cfai_stock_test_plural'] = $cite_plural;
unset($GLOBALS['assistant_embed_body']);
unset($GLOBALS['assistant_text_body']);
$assistant_pin = (string) file_get_contents(dirname(__DIR__) . '/includes/endpoint.php');
expect('the snippet pin stays', strpos($assistant_pin, "define( 'SKYPHUSION_AI_SNIPPET', '0.0.25' )") !== false, true);
unset($GLOBALS['cfais_user_id']);
unset($GLOBALS['cfais_can']['read']);

unset($GLOBALS['cfais_settings']);
unset($GLOBALS['cfais_bodies']);
unset($GLOBALS['cfais_options']['skyphusion_ai_assistant']);
unset($GLOBALS['cfais_options']['skyphusion_ai_assistant_chats']);
unset($GLOBALS['cfais_options']['skyphusion_ai_neurons']);
unset($GLOBALS['cfais_can']['manage_options']);
if (false === $assistant_prev_key || '' === $assistant_prev_key) {
    putenv('CLOUDFLARE_API_KEY');
} else {
    putenv('CLOUDFLARE_API_KEY=' . $assistant_prev_key);
}
$GLOBALS['cfai_stock_test_products'][94] = new Cfai_Exact_Sku_Product(94, 'simple', true, 0, array(), 'LIVE-SKU', 'outofstock');
$assistant_stale_stock = array('post_type' => 'product', 'post_id' => 94, 'stock_status' => 'instock', 'count' => 8);
$assistant_current_stock = skyphusion_ai_assistant_cite_fill($assistant_stale_stock);
expect('live WooCommerce stock status replaces an indexed status', $assistant_current_stock['stock_status'], 'outofstock');
expect('live managed stock count replaces an indexed count', $assistant_current_stock['count'], 0);
$GLOBALS['cfai_stock_test_products'][94]->mode = false;
$assistant_unmanaged_stock = skyphusion_ai_assistant_cite_fill($assistant_stale_stock);
expect('an old stock count is removed when WooCommerce no longer tracks it', isset($assistant_unmanaged_stock['count']), false);
$GLOBALS['cfai_stock_test_products'][94]->mode = true;
$assistant_stored_before = $GLOBALS['cfais_stored'];
$assistant_leaky_row = array('post_type' => 'product', 'post_id' => 94, 'sku' => 'STALE-SKU', 'stock_status' => 'instock', 'count' => 8, 'quantity' => 8, 'managing_stock' => true);
$GLOBALS['cfais_stored']['stock_mode'] = 'off';
$assistant_off_stock = skyphusion_ai_assistant_cite_fill($assistant_leaky_row);
expect('stock publishing off removes the live and indexed count', isset($assistant_off_stock['count']) || isset($assistant_off_stock['quantity']) || isset($assistant_off_stock['managing_stock']), false);
expect('stock publishing off removes the stock status', isset($assistant_off_stock['stock_status']), false);
expect('stock publishing off removes the sku', isset($assistant_off_stock['sku']), false);
expect('stock publishing off shows no availability line', skyphusion_ai_assistant_cite_lines($assistant_off_stock), array());
$GLOBALS['cfais_stored']['stock_mode'] = 'visible';
$assistant_visible_stock = skyphusion_ai_assistant_cite_fill($assistant_leaky_row);
expect('a visible product keeps the live status in visible mode', $assistant_visible_stock['stock_status'], 'outofstock');
expect('a visible product keeps the live sku in visible mode', $assistant_visible_stock['sku'], 'STALE-SKU');
$GLOBALS['cfai_stock_test_products'][96] = new Cfai_Exact_Sku_Product(96, 'simple', true, 5, array(), 'HIDDEN-SKU', 'instock');
$assistant_hidden_stock = skyphusion_ai_assistant_cite_fill(array('post_type' => 'product', 'post_id' => 96, 'sku' => 'HIDDEN-SKU', 'stock_status' => 'instock', 'count' => 5));
expect('a hidden product shows no count in visible mode', isset($assistant_hidden_stock['count']), false);
expect('a hidden product shows no status in visible mode', isset($assistant_hidden_stock['stock_status']), false);
expect('a hidden product shows no sku in visible mode', isset($assistant_hidden_stock['sku']), false);
$GLOBALS['cfais_stored']['stock_mode'] = 'legacy';
$assistant_legacy_stock = skyphusion_ai_assistant_cite_fill($assistant_hidden_stock + array('post_type' => 'product', 'post_id' => 96));
expect('legacy mode shows the live status', $assistant_legacy_stock['stock_status'], 'instock');
expect('legacy mode shows the live count', $assistant_legacy_stock['count'], 5);
unset($GLOBALS['cfai_stock_test_products'][96]);
$GLOBALS['cfais_stored'] = $assistant_stored_before;
unset($GLOBALS['cfai_stock_test_products'][94]);

if (false === $assistant_prev_account || '' === $assistant_prev_account) {
    putenv('CLOUDFLARE_ACCOUNT_ID');
} else {
    putenv('CLOUDFLARE_ACCOUNT_ID=' . $assistant_prev_account);
}
