<?php
/**
 * The site key of a stored entry, and the readers that use it. Loaded after
 * reader-visibility-test.php.
 */

require_once dirname(__DIR__) . '/includes/upgrade.php';

if (!function_exists('delete_post_meta_by_key')) {
    function delete_post_meta_by_key($key)
    {
        $GLOBALS['cfais_meta_keys_deleted'][] = $key;
        return true;
    }
}

$sk_prev = array(
    'options' => $GLOBALS['cfais_options'],
    'store' => $GLOBALS['cfais_store'] ?? array(),
    'user' => $GLOBALS['cfais_user_id'] ?? 0,
    'by_id' => $GLOBALS['cfais_posts_by_id'] ?? null,
    'meta' => $GLOBALS['cfais_embed_meta'] ?? array(),
    'key' => getenv('CLOUDFLARE_API_KEY'),
    'account' => getenv('CLOUDFLARE_ACCOUNT_ID'),
);
putenv('CLOUDFLARE_API_KEY=sentinel-token-' . str_repeat('a', 30));
putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_user_id'] = 0;

function sk_home($home)
{
    $GLOBALS['cfais_options']['home'] = $home;
}

function sk_row($id, $metadata, $score = 0.5)
{
    return array(
        'id' => 'p' . $id,
        'score' => $score,
        'metadata' => array_merge(array('title' => 'Title ' . $id, 'post_id' => (string) $id), $metadata),
    );
}

function sk_matches($rows)
{
    return json_encode(array('success' => true, 'result' => array('matches' => $rows)));
}

function sk_answers($rows)
{
    $GLOBALS['cfais_calls'] = 0;
    $embed = '{"result":{"data":[[0.25,0.5]]}}';
    $GLOBALS['cfais_bodies'] = array($embed, $embed, sk_matches($rows));
}

function sk_ours($url)
{
    return skyphusion_ai_embed_row_is_ours('' === $url ? array() : array('url' => $url));
}

// The key is from the saved Site Address.
sk_home('https://Shop.Example/a/');
expect('the site key is host and path', skyphusion_ai_embed_site_key(), 'shop.example/a');
sk_home('shop.example/a');
expect('an address with no scheme still has a site key', skyphusion_ai_embed_site_key(), 'shop.example/a');
sk_home('');
expect('no address gives no site key', skyphusion_ai_embed_site_key(), '');
expect('with no site key no entry is ours', skyphusion_ai_embed_row_is_ours(array('site' => '', 'url' => 'https://shop.example/x')), false);
ob_start();
$sk_can = $GLOBALS['cfais_can'] ?? null;
$GLOBALS['cfais_can']['manage_options'] = true;
skyphusion_ai_embed_render();
expect('the screen says when the address has no host', strpos((string) ob_get_clean(), 'skyphusion-ai-embed-site') !== false, true);
$GLOBALS['cfais_can'] = $sk_can;

// A plugin that changes home_url for one request does not change the key.
sk_home('https://shop.example');
$GLOBALS['cfais_home'] = 'https://de.shop.example';
$sk_meta = skyphusion_ai_embed_metadata(embed_post(101, 'One', 'Body'));
expect('stored metadata holds the key of the saved address', $sk_meta['site'] ?? '', 'shop.example');
$GLOBALS['cfais_home'] = 'https://fr.shop.example';
expect('the entry is ours while home_url differs', skyphusion_ai_embed_row_is_ours($sk_meta), true);
unset($GLOBALS['cfais_home']);

// The key in the entry decides over its address.
expect('an equal key is ours', skyphusion_ai_embed_row_is_ours(array('site' => 'shop.example', 'url' => 'https://other.example/x')), true);
expect('another key is not ours', skyphusion_ai_embed_row_is_ours(array('site' => 'shop.example/shop', 'url' => 'https://shop.example/x')), false);

// An entry with no key is judged by its address.
sk_home('https://ex.com');
foreach (array('https://ex.com/x/', 'http://ex.com/x/', 'https://EX.com/x', 'https://ex.com/?p=4', 'https://ex.com/index.php/x/') as $sk_url) {
    expect('keyless entry kept at the root: ' . $sk_url, sk_ours($sk_url), true);
}
foreach (array('https://ex.com:8443/x', 'https://ex.com.evil.test/x', 'https://u@ex.com/x', 'ftp://ex.com/x', '', 'not a url') as $sk_url) {
    expect('keyless entry dropped at the root: ' . $sk_url, sk_ours($sk_url), false);
}
sk_home('https://ex.com/a');
foreach (array('https://ex.com/a', 'https://ex.com/a/', 'https://ex.com/a/?p=4') as $sk_url) {
    expect('keyless entry kept under a path: ' . $sk_url, sk_ours($sk_url), true);
}
foreach (array('https://ex.com/ab', 'https://ex.com/') as $sk_url) {
    expect('keyless entry dropped outside the path: ' . $sk_url, sk_ours($sk_url), false);
}
if (function_exists('idn_to_ascii')) {
    sk_home("https://b\xc3\xbccher.example");
    expect('a host in another form is the same host', sk_ours('https://xn--bcher-kva.example/x'), true);
}

// A post whose own address is too long to be stored.
sk_home('https://shop.example');
embed_ready();
$GLOBALS['cfais_permalinks'] = array(301 => 'https://shop.example/' . str_repeat('a', 300));
$GLOBALS['cfais_posts_by_id'] = array(301 => embed_post(301, 'Local long title', 'Body'));
$sk_theirs = array('title' => 'Their title', 'image' => 'https://other.example/i.jpg', 'sku' => 'THEIRS', 'stock_status' => 'instock');
foreach (array('reader' => false, 'operator' => true) as $sk_who => $sk_operator) {
    sk_answers(array(sk_row(301, $sk_theirs, 0.9), sk_row(301, array('site' => 'other.example') + $sk_theirs, 0.8), sk_row(301, array(), 0.5)));
    expect('a long address with no key and no URL is dropped, ' . $sk_who, skyphusion_ai_embed_search('q', 5, $sk_operator), array());
}
sk_answers(array(sk_row(301, array('site' => 'other.example') + $sk_theirs, 0.9), sk_row(301, array('site' => 'shop.example'), 0.5)));
$sk_long_rows = skyphusion_ai_embed_search('q', 5);
expect('a long address with the key and no URL is kept with the local title', array_map(static function ($row) {
    return array($row['title'], $row['url'], $row['score'], isset($row['sku']) || isset($row['image']) || isset($row['stock_status']));
}, $sk_long_rows), array(array('Local long title', '', 0.5, false)));
sk_home('');
expect('with no site key an entry with no address is not ours', skyphusion_ai_embed_row_is_ours(array('post_id' => '301')), false);
sk_home('https://shop.example');
unset($GLOBALS['cfais_permalinks']);

// The search.
$GLOBALS['cfais_posts_by_id'] = array(
    101 => embed_post(101, 'One', 'Body'),
    105 => embed_post(105, 'Two', 'Body'),
    201 => embed_post(201, 'Public shop page', 'Body'),
);
sk_answers(array(sk_row(101, array('site' => 'other.example'), 0.9), sk_row(101, array('site' => 'shop.example'), 0.5)));
$sk_found = skyphusion_ai_embed_search('q', 5);
expect('an entry of another site does not hide the own entry', array_column($sk_found, 'score'), array(0.5));
sk_answers(array(sk_row(105, array('site' => 'other.example')), sk_row(101, array('site' => 'shop.example'))));
expect('the command line search drops entries of another site', array_column(skyphusion_ai_embed_search('q', 5, true), 'post_id'), array(101));

// Related pages.
$sk_stored = static function ($site) {
    return json_encode(array('success' => true, 'result' => array(array('id' => 'p101', 'values' => array(0.25, 0.5), 'metadata' => array('site' => $site, 'post_id' => '101')))));
};
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array($sk_stored('other.example'), sk_matches(array(sk_row(105, array('site' => 'shop.example')))));
expect('a stored entry of another site gives no related pages', skyphusion_ai_related_rows($GLOBALS['cfais_posts_by_id'][101]), array());
expect('and no index query', $GLOBALS['cfais_calls'], 1);
$GLOBALS['cfais_bodies'] = array($sk_stored('shop.example'), sk_matches(array(
    sk_row(105, array('site' => 'other.example', 'terms' => 'Linen')),
    sk_row(201, array('site' => 'shop.example')),
)));
expect('a neighbour of another site is dropped', array_column(skyphusion_ai_related_rows($GLOBALS['cfais_posts_by_id'][101]), 'post_id'), array(201));

// Member search.
skyphusion_ai_member_apply(array('roles' => 'customer'));
$GLOBALS['skyphusion_ai_member_roles'] = array('customer');
$GLOBALS['cfais_user_id'] = 7;
sk_home('https://shop.test');
$sk_record = array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture', 'revision' => 2, 'site_key' => 'shop.test', 'site_url' => 'https://shop.test');
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $sk_record;
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"pages":[{"title":"Sent by the Worker","url":"https://shop.test/product/hoodie/"}]}');
$sk_pages = skyphusion_ai_member_results('own page');
expect('a Worker page has the current title and address', $sk_pages, array(array('title' => 'Public shop page', 'url' => 'https://shop.test/product/hoodie/')));
expect('the Worker answered that search', $GLOBALS['cfais_calls'], 1);

// The address stand-in knows this page, but the site is another one.
sk_home('https://shop.example');
$sk_record['site_key'] = 'shop.example';
$sk_record['site_url'] = 'https://shop.example';
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $sk_record;
sk_answers(array(sk_row(101, array('site' => 'shop.example'))));
array_unshift($GLOBALS['cfais_bodies'], '{"pages":[{"title":"Theirs","url":"https://shop.test/product/hoodie/"}]}');
expect('a Worker page outside this site is replaced by a checked search', array_column(skyphusion_ai_member_results('their page'), 'title'), array('One'));

$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('revision' => 1) + $sk_record;
sk_answers(array(sk_row(101, array('site' => 'shop.example'))));
expect('an older Worker is not asked', array_column(skyphusion_ai_member_results('old worker'), 'title'), array('One'));
expect('the older Worker search did not reach the Worker', strpos((string) ($GLOBALS['cfais_last_post']['url'] ?? ''), 'workers.dev'), false);
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);

set_transient('skyphusion_ai_ms_' . hash('sha256', '7|old list'), array(array('post_id' => 105, 'title' => 'Cached before', 'url' => 'https://other.example/x')), 60);
sk_answers(array());
expect('a list cached by an older version is not shown', skyphusion_ai_member_results('old list'), array());

// The key in the deploy record and in the Worker bindings.
sk_home('https://shop.example/a');
$sk_body = skyphusion_ai_worker_multipart('x', 'https://shop.example', 'm', 'i', 'https://shop.example/a', 's', array());
$sk_parsed = preg_match('/\{"main_module".*\}\]\}/s', $sk_body, $sk_found_json) ? json_decode($sk_found_json[0], true) : array();
$sk_bound = array();
foreach ($sk_parsed['bindings'] ?? array() as $sk_binding) {
    if (in_array($sk_binding['name'], array('SITE_KEY', 'SITE_URL'), true)) {
        $sk_bound[] = array($sk_binding['name'], $sk_binding['text']);
    }
}
expect('the upload has one site key beside the site address', $sk_bound, array(array('SITE_URL', 'https://shop.example/a'), array('SITE_KEY', 'shop.example/a')));
$sk_current = array(
    'url' => 'https://skyphusion-ai.example.workers.dev',
    'revision' => SKYPHUSION_AI_WORKER_REVISION,
    'model' => skyphusion_ai_worker_model(),
    'gateway_id' => skyphusion_ai_worker_gateway_env()['id'],
    'gateway_route' => skyphusion_ai_worker_gateway_env()['route'],
    'gateway_cache' => skyphusion_ai_worker_gateway_env()['cache'],
    'gateway_collect' => skyphusion_ai_worker_gateway_env()['collect'],
);
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $sk_current + array('site_key' => 'shop.example/a', 'site_url' => 'https://shop.example/a');
expect('a Worker with the present site key is current', skyphusion_ai_worker_stale(), false);
sk_home('https://shop.example/b');
expect('a changed site key makes the Worker behind', skyphusion_ai_worker_stale(), true);
sk_home('https://shop.example/a');
// The key has no scheme, but the Worker answers only the origin it was given.
foreach (array('http became https' => 'http://shop.example/a', 'no saved address' => null) as $sk_name => $sk_url) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $sk_current + array('site_key' => 'shop.example/a') + (null === $sk_url ? array() : array('site_url' => $sk_url));
    expect('the Worker is not current: ' . $sk_name, array(skyphusion_ai_worker_stale(), skyphusion_ai_worker_current_url()), array(true, ''));
}
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $sk_current;
expect('a deploy record with no site key is behind', skyphusion_ai_worker_stale(), true);
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);

// The index record.
embed_ready();
skyphusion_ai_embed_schema_mark();
expect('the index record holds the site key', get_option('skyphusion_ai_embed_site', ''), 'shop.example/a');
expect('an index for this address is current', skyphusion_ai_embed_schema_behind(), false);
sk_home('https://shop.example/b');
expect('an index for another address is behind', skyphusion_ai_embed_schema_behind(), true);
ob_start();
skyphusion_ai_embed_render_schema_notice(null);
expect('the notice names another site address', strpos((string) ob_get_clean(), 'or for another site address') !== false, true);
sk_home('https://shop.example/a');
$GLOBALS['cfais_options']['skyphusion_ai_embed_schema'] = 2;
expect('an index from before the site key is behind', skyphusion_ai_embed_schema_behind(), true);

// The update drops related lists that an older version saved.
$sk_upgrade = static function ($seen) {
    $GLOBALS['cfais_meta_keys_deleted'] = array();
    $GLOBALS['cfais_options']['skyphusion_ai_db_version'] = $seen;
    skyphusion_ai_upgrade();
    return $GLOBALS['cfais_meta_keys_deleted'];
};
expect('an update from an older version deletes the saved lists', $sk_upgrade('0.9.0'), array('skyphusion_ai_related_list'));
expect('a later update does not', $sk_upgrade('0.9.5'), array());
expect('the saved list is a protected key', skyphusion_ai_embed_protected_meta(false, 'skyphusion_ai_related_list', 'post'), true);

// A server with no intl, in its own process.
$sk_lines = array();
$sk_code = 1;
exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=idn_to_ascii ' . escapeshellarg(__DIR__ . '/worker-uninstall.php') . ' nointl_ours 2>&1', $sk_lines, $sk_code);
$sk_nointl = json_decode((string) end($sk_lines), true);
expect('no intl: the entry has no key, and the address decides', $sk_nointl['rows'] ?? $sk_lines, array(
    'stored_key' => false,
    'own_address' => true,
    'other_address' => false,
));

// A path the Worker would read another way is judged by neither.
sk_home('https://shop.example/a');
foreach (array('https://shop.example/a/x.y/', 'https://shop.example/a/.well', 'https://shop.example/a/...', 'https://shop.example/a/x?next=/../b', 'https://shop.example/a/x#a\\b') as $sk_url) {
    expect('keyless entry with a plain path is kept: ' . $sk_url, sk_ours($sk_url), true);
}
foreach (array('https://shop.example/a/../b', 'https://shop.example/a/./b', 'https://shop.example/a/b/..', 'https://shop.example/a/b/.', 'https://shop.example/a/%2e%2e/b', 'https://shop.example/a/%2E/b', 'https://shop.example/a/.%2E', 'https://shop.example/a/..?p=4', 'https://shop.example/a/x\\y', 'https://shop.example/a/..\\b') as $sk_url) {
    expect('keyless entry with a dot segment or backslash is dropped: ' . $sk_url, sk_ours($sk_url), false);
}

// The Worker address that visitors and member search use.
embed_ready();
skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'public'));
$sk_worker = array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture', 'revision' => 2, 'site_key' => 'shop.test', 'site_url' => 'https://shop.test');
$GLOBALS['cfais_body_from_request'] = static function () {
    if ('' !== (string) ($GLOBALS['cfais_last_request']['url'] ?? '')) {
        $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
        return sk_matches(array());
    }
    $GLOBALS['sk_posted'][] = (string) $GLOBALS['cfais_last_post']['url'];
    if (false !== strpos((string) $GLOBALS['cfais_last_post']['url'], 'workers.dev')) {
        return '{"pages":[{"title":"Sent by the Worker","url":"https://shop.test/product/hoodie/"}]}';
    }
    return '{"result":{"data":[[0.25,0.5]]}}';
};
$GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
$sk_without_key = $sk_worker;
unset($sk_without_key['site_key']);
$sk_cases = array(
    'a current record' => array('https://shop.test', $sk_worker, true),
    'a changed model' => array('https://shop.test', array('model' => '@cf/other/model') + $sk_worker, true),
    'revision 1' => array('https://shop.test', array('revision' => 1) + $sk_worker, false),
    'no site key' => array('https://shop.test', $sk_without_key, false),
    'another site key' => array('https://shop.test', array('site_key' => 'other.example') + $sk_worker, false),
    'an empty own key' => array('', array('site_key' => '') + $sk_worker, false),
);
foreach ($sk_cases as $sk_name => $sk_case) {
    list($sk_address, $sk_saved, $sk_used) = $sk_case;
    sk_home($sk_address);
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $sk_saved;

    $GLOBALS['cfais_user_id'] = 0;
    $sk_page = skyphusion_ai_assistant_shortcode();
    expect('the shortcode with ' . $sk_name, array(false !== strpos($sk_page, 'workers.dev'), false !== strpos($sk_page, 'skyphusion-ai-assistant-php')), array($sk_used, !$sk_used));

    $GLOBALS['cfais_user_id'] = 7;
    $GLOBALS['sk_posted'] = array();
    skyphusion_ai_member_find('where is it');
    expect('member search with ' . $sk_name, false !== strpos(implode(' ', $GLOBALS['sk_posted']), 'workers.dev'), $sk_used);

    $GLOBALS['cfais_can']['manage_options'] = true;
    $sk_notices = vis_notices();
    expect('the Worker notice with ' . $sk_name, array(substr_count($sk_notices, 'from an older version or for another site address'), substr_count($sk_notices, '<div class="notice')), $sk_used ? array(0, 0) : array(1, 1));
}
unset($GLOBALS['cfais_body_from_request'], $GLOBALS['sk_posted']);

// Both causes give one notice. No saved address gives none.
sk_home('https://shop.test');
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $sk_without_key;
skyphusion_ai_assistant_apply(array('audience' => 'roles'));
$sk_notices = vis_notices();
expect('one notice when both causes are true', array(substr_count($sk_notices, 'still answers every visitor'), substr_count($sk_notices, '<div class="notice')), array(1, 1));
skyphusion_ai_assistant_apply(array('audience' => 'public'));
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('account_id' => str_repeat('a', 32), 'secret' => 'fixture');
expect('a record with no address gives no old Worker notice', strpos(vis_notices(), 'from an older version'), false);
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);

putenv(false === $sk_prev['key'] ? 'CLOUDFLARE_API_KEY' : 'CLOUDFLARE_API_KEY=' . $sk_prev['key']);
putenv(false === $sk_prev['account'] ? 'CLOUDFLARE_ACCOUNT_ID' : 'CLOUDFLARE_ACCOUNT_ID=' . $sk_prev['account']);
$GLOBALS['cfais_options'] = $sk_prev['options'];
$GLOBALS['cfais_store'] = $sk_prev['store'];
$GLOBALS['cfais_user_id'] = $sk_prev['user'];
$GLOBALS['cfais_posts_by_id'] = $sk_prev['by_id'];
$GLOBALS['cfais_embed_meta'] = $sk_prev['meta'];
unset($GLOBALS['skyphusion_ai_member_roles'], $GLOBALS['cfais_bodies'], $GLOBALS['cfais_meta_keys_deleted']);
