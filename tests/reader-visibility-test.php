<?php
/**
 * A match is shown only to a reader who may see its post, and the assistant
 * Worker is deployed only from an index that every visitor may read.
 * Loaded after llms-test.php.
 */

$vis_prev = array(
    'key' => getenv('CLOUDFLARE_API_KEY'),
    'account' => getenv('CLOUDFLARE_ACCOUNT_ID'),
    'options' => $GLOBALS['cfais_options'] ?? array(),
    'store' => $GLOBALS['cfais_store'] ?? array(),
    'user' => $GLOBALS['cfais_user_id'] ?? null,
    'can' => $GLOBALS['cfais_can'] ?? null,
    'can_post' => $GLOBALS['cfais_can_post'] ?? null,
    'by_id' => $GLOBALS['cfais_posts_by_id'] ?? null,
    'meta' => $GLOBALS['cfais_embed_meta'] ?? array(),
    'wpdb' => $GLOBALS['wpdb'] ?? null,
);
putenv('CLOUDFLARE_API_KEY=sentinel-token-' . str_repeat('a', 30));
putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_store'] = array();
$GLOBALS['cfais_can'] = array('read' => true);
$GLOBALS['cfais_can_post'] = array('read_post' => array(101 => false, 102 => false, 103 => false, 220 => false));
$GLOBALS['cfais_posts_by_id'] = array(
    101 => embed_post(101, 'Public one', 'Body'),
    102 => embed_post(102, 'Private one', 'Body', array('post_status' => 'private')),
    103 => embed_post(103, 'Locked one', 'Body', array('post_password' => 'locked')),
    105 => embed_post(105, 'Public two', 'Body'),
    // The address stand-in from variation-test.php gives these ids to shop addresses.
    201 => embed_post(201, 'Public shop page', 'Body'),
    220 => embed_post(220, 'Private shop page', 'Body', array('post_status' => 'private')),
);
embed_ready();
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);

function vis_match($id)
{
    return array(
        'id' => 'p' . $id,
        'score' => 0.5,
        'metadata' => array('title' => 'Title ' . $id, 'post_id' => (string) $id, 'url' => 'https://example.test/p' . $id, 'site' => skyphusion_ai_embed_site_key()),
    );
}

function vis_answers($ids)
{
    $GLOBALS['cfais_calls'] = 0;
    $embed = '{"result":{"data":[[0.25,0.5]]}}';
    $GLOBALS['cfais_bodies'] = array(
        $embed,
        $embed,
        json_encode(array('success' => true, 'result' => array('matches' => array_map('vis_match', $ids)))),
    );
}

function vis_ids($rows)
{
    return array_map('intval', array_column((array) $rows, 'post_id'));
}

// Who sees which match. 104 is a deleted post and 0 names no post.
$GLOBALS['cfais_user_id'] = 0;
vis_answers(array(102, 103, 104, 0, 101, 105));
expect('a visitor sees only public matches', vis_ids(skyphusion_ai_embed_search('q', 5)), array(101, 105));
vis_answers(array(102, 101));
expect('a dropped match leaves its place to the next one', vis_ids(skyphusion_ai_embed_search('q', 1)), array(101));
$GLOBALS['cfais_user_id'] = 7;
$GLOBALS['cfais_can_post']['read_post'][102] = true;
// A capability does not open a locked post or a deleted one.
$GLOBALS['cfais_can_post']['read_post'][103] = true;
$GLOBALS['cfais_can_post']['read_post'][104] = true;
vis_answers(array(102, 103, 104, 101));
expect('a reader who can read a private post sees it', vis_ids(skyphusion_ai_embed_search('q', 5)), array(102, 101));
$GLOBALS['cfais_can_post']['read_post'][102] = false;
vis_answers(array(102, 103, 104, 101));
expect('a command line report lists every match', vis_ids(skyphusion_ai_embed_search('q', 5, true)), array(102, 103, 104, 101));

// Related pages.
$GLOBALS['cfais_user_id'] = 0;
$vis_stored = json_encode(array('success' => true, 'result' => array(array('id' => 'p101', 'values' => array(0.25, 0.5), 'metadata' => array('site' => skyphusion_ai_embed_site_key())))));
$GLOBALS['cfais_bodies'] = array($vis_stored, json_encode(array('success' => true, 'result' => array('matches' => array_map('vis_match', array(102, 103, 104, 105))))));
expect('related pages leave out a hidden neighbour', vis_ids(skyphusion_ai_related_rows($GLOBALS['cfais_posts_by_id'][101])), array(105));

// Member search. A stored list belongs to one reader.
skyphusion_ai_member_apply(array('roles' => 'customer'));
$GLOBALS['skyphusion_ai_member_roles'] = array('customer');
$GLOBALS['cfais_user_id'] = 7;
$GLOBALS['cfais_can_post']['read_post'][102] = true;
vis_answers(array(102, 101));
$vis_first = skyphusion_ai_member_results('crossover');
expect('the first member sees the private page', array_column($vis_first, 'title'), array('Private one', 'Public one'));
expect('a listed page has a title and an address only', array_keys($vis_first[0]), array('title', 'url'));
$GLOBALS['cfais_user_id'] = 8;
$GLOBALS['cfais_can_post']['read_post'][102] = false;
vis_answers(array(102, 101));
$vis_second = skyphusion_ai_member_results('crossover');
expect('another member does not get the first list', array_column($vis_second, 'title'), array('Public one'));
expect('another member has a search of their own', $GLOBALS['cfais_calls'], 2);
$GLOBALS['cfais_user_id'] = 7;
$GLOBALS['cfais_calls'] = 0;
expect('a stored list is checked again when it is read', array_column(skyphusion_ai_member_results('crossover'), 'title'), array('Public one'));
expect('the stored list was used', $GLOBALS['cfais_calls'], 0);

// A Worker list names pages by address. It is used only when every page passes.
// A page must be on this site, so the Site Address is that of the pages here.
$GLOBALS['cfais_options']['home'] = 'https://shop.test';
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture', 'revision' => 2, 'site_key' => 'shop.test', 'site_url' => 'https://shop.test');
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"pages":[{"title":"Open","url":"https://shop.test/product/hoodie/"}]}');
// The title is that of the post now, not the one the Worker sent.
expect('a Worker list of public pages is shown', array_column(skyphusion_ai_member_results('worker open'), 'title'), array('Public shop page'));
foreach (array('https://shop.test/product/cap/', 'https://example.test/unknown') as $vis_address) {
    vis_answers(array(102, 101));
    array_unshift($GLOBALS['cfais_bodies'], '{"pages":[{"title":"Unchecked","url":"' . $vis_address . '"}]}');
    expect('a Worker page that fails the check is replaced by a checked search: ' . $vis_address, array_column(skyphusion_ai_member_results('worker ' . $vis_address), 'title'), array('Public one'));
}

$GLOBALS['cfais_options']['home'] = 'https://shop.example';

// Private posts stay off while a Worker is saved.
unset($GLOBALS['cfais_store'][skyphusion_ai_embed_notice_key()]);
$vis_applied = skyphusion_ai_embed_apply(array('private' => '1'));
expect('private posts are not turned on while a Worker is saved', $vis_applied['statuses'], array('publish'));
$GLOBALS['cfais_can']['manage_options'] = true;
ob_start();
skyphusion_ai_embed_print_notice();
$vis_notice = (string) ob_get_clean();
expect('the admin is told why', strpos($vis_notice, 'Private posts were not included.') !== false, true);
expect('the notice names the removal control', strpos($vis_notice, 'Select Remove the Worker before') !== false, true);
expect('the notice names the forget control and its limit', strpos($vis_notice, 'Forget this Worker does not stop a live Worker.') !== false, true);
// An unfinished deploy saves a record with no address.
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('account_id' => str_repeat('a', 32), 'secret' => 'fixture');
$vis_applied = skyphusion_ai_embed_apply(array('private' => '1'));
expect('private posts are not turned on while a record has no address', $vis_applied['statuses'], array('publish'));
// A lost first reply saves the account id only.
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('account_id' => str_repeat('a', 32));
$vis_applied = skyphusion_ai_embed_apply(array('private' => '1'));
expect('private posts are not turned on with an account-only record', $vis_applied['statuses'], array('publish'));
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
$vis_applied = skyphusion_ai_embed_apply(array('private' => '1'));
expect('private posts can be turned on with no Worker', $vis_applied['statuses'], array('publish', 'private'));

// The stored result of the assistant belongs to one reader.
$vis_result = static function ($name) {
    return array(
        'state' => 'answered',
        'answer' => 'Answer for ' . $name . '.',
        'citations' => array(),
        'transcript' => array(array('question' => 'Question of ' . $name . '.', 'answer' => 'Answer for ' . $name . '.')),
    );
};
// The page is the printed result and the hidden turn fields in one string.
$vis_page_of = static function ($user) {
    $GLOBALS['cfais_user_id'] = $user;
    return skyphusion_ai_assistant_shortcode();
};
$vis_ask_as = static function ($user, $name) use ($vis_result) {
    $GLOBALS['cfais_user_id'] = $user;
    skyphusion_ai_assistant_stream_store($vis_result($name));
};

skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'public'));
$GLOBALS['cfais_store'] = array();
$vis_ask_as(0, 'visitor A');
expect('nothing is stored for a signed-out visitor', $GLOBALS['cfais_store'], array());
$vis_seen = $vis_page_of(0);
expect('visitor B still gets the form', strpos($vis_seen, 'skyphusion_ai_assistant_question') !== false, true);
expect('visitor B gets no question or answer of visitor A', strpos($vis_seen, 'visitor A'), false);
expect('visitor B gets no hidden turn fields', strpos($vis_seen, 'skyphusion_ai_assistant_turn_'), false);

// The name without a user id is never read.
set_transient('skyphusion_ai_assistant_last', $vis_result('an unnamed record'), 120);
expect('a visitor is not shown an unnamed record', strpos($vis_page_of(0), 'an unnamed record'), false);
expect('a signed-in reader is not shown an unnamed record', strpos($vis_page_of(7), 'an unnamed record'), false);

$vis_ask_as(7, 'user seven');
$vis_ask_as(8, 'user eight');
$vis_seven = $vis_page_of(7);
$vis_eight = $vis_page_of(8);
expect('a signed-in reader sees their own result', strpos($vis_seven, 'Question of user seven.') !== false, true);
expect('and their own turn fields', strpos($vis_seven, 'name="skyphusion_ai_assistant_turn_question[]" value="Question of user seven."') !== false, true);
expect('another signed-in reader does not', strpos($vis_eight, 'user seven'), false);
expect('the first reader does not get the second result', strpos($vis_seven, 'user eight'), false);
expect('a visitor gets neither', strpos($vis_page_of(0), 'user '), false);

// Worker deploy.
function vis_age_removal()
{
    $GLOBALS['cfais_options']['skyphusion_ai_embed_removed_at'] = time() - 301;
}
function vis_pending()
{
    $pending = array();
    foreach ($GLOBALS['cfais_options'] as $name => $row) {
        if (strpos($name, 'skyphusion_ai_embed_unremoved_') === 0) {
            $pending[(int) substr($name, 30)] = (int) (is_array($row) ? $row['count'] : $row);
        }
    }
    ksort($pending);
    return $pending;
}
function vis_set_pending($pending)
{
    foreach (array_keys($GLOBALS['cfais_options']) as $name) {
        if (strpos($name, 'skyphusion_ai_embed_unremoved_') === 0) {
            unset($GLOBALS['cfais_options'][$name]);
        }
    }
    $account = (string) skyphusion_ai_embed_credentials()['account_id'];
    $index = (string) skyphusion_ai_embed_config()['index'];
    foreach ($pending as $id => $count) {
        $name = 'skyphusion_ai_embed_unremoved_' . $id . '_' . substr(md5($account . '|' . $index), 0, 12);
        $GLOBALS['cfais_options'][$name] = array('count' => $count, 'account' => $account, 'index' => $index);
    }
}
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_removed_at']);
vis_set_pending(array());
$vis_db = new Cfais_Meta_Db();
$GLOBALS['wpdb'] = $vis_db;
$GLOBALS['cfais_embed_meta'] = array();
function vis_refusal()
{
    $refusal = skyphusion_ai_embed_worker_refusal();
    return null === $refusal ? '' : $refusal->message;
}
skyphusion_ai_assistant_apply(array('enabled' => '', 'audience' => 'public'));
skyphusion_ai_embed_apply(array('private' => ''));
expect('no deploy while the assistant is off', strpos(vis_refusal(), 'set its audience to public') !== false, true);
skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'roles'));
expect('no deploy while the audience is not public', strpos(vis_refusal(), 'set its audience to public') !== false, true);
$GLOBALS['cfais_calls'] = 0;
$vis_deploy = skyphusion_ai_worker_deploy();
expect('the deploy function stops at the check', is_wp_error($vis_deploy), true);
expect('a stopped deploy makes no request', $GLOBALS['cfais_calls'], 0);
skyphusion_ai_assistant_apply(array('audience' => 'public'));
expect('a deploy is allowed with a public assistant and an empty index', vis_refusal(), '');
skyphusion_ai_embed_apply(array('private' => '1'));
expect('no deploy while private posts are included', strpos(vis_refusal(), 'Turn off Include private posts') !== false, true);
// A refused deploy changes nothing on the account and leaves the other controls usable.
$vis_record = array('url' => 'https://skyphusion-ai.example-sub.workers.dev', 'secret' => 'fixture', 'account_id' => str_repeat('a', 32));
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $vis_record;
$GLOBALS['cfais_locks'] = array();
$GLOBALS['cfais_calls'] = 0;
$vis_deploy = skyphusion_ai_worker_deploy();
expect('a deploy is refused for private posts', is_wp_error($vis_deploy) && strpos($vis_deploy->message, 'Turn off Include private posts') !== false, true);
expect('the refusal makes no request', $GLOBALS['cfais_calls'], 0);
expect('the refusal releases the lock', $GLOBALS['cfais_locks'], array());
$GLOBALS['cfais_locks'] = array('skyphusion_ai_worker_deploy' => 600);
$vis_deploy = skyphusion_ai_worker_deploy();
expect('the check runs inside the deploy lock', strpos($vis_deploy->message, 'already running') !== false, true);
$GLOBALS['cfais_locks'] = array();
$GLOBALS['cfais_bodies'] = array(
    json_encode(array('success' => true, 'result' => array('bindings' => array(array('type' => 'plain_text', 'name' => 'SITE_URL', 'text' => rtrim((string) home_url('/'), '/')))))),
    '{"success":true,"result":null}',
);
expect('the Worker can be removed after a refused deploy', skyphusion_ai_worker_remove(), true);
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = $vis_record;
skyphusion_ai_worker_forget();
expect('the Worker can be forgotten after a refused deploy', skyphusion_ai_worker_saved(), array());
unset($GLOBALS['cfais_bodies']);
skyphusion_ai_embed_apply(array('private' => ''));

// A slow check leaves too little of the lock, so nothing is uploaded.
$vis_saved_filters = $GLOBALS['cfai_stock_test_filters'];
$vis_slow = static function ($seconds) {
    $GLOBALS['cfai_stock_test_filters']['skyphusion_ai_worker_clock'] = 1000;
    $GLOBALS['cfais_options']['skyphusion_ai_embed_unremoved_120_old'] = array('count' => 1, 'account' => str_repeat('a', 32), 'index' => 'old-index');
    $GLOBALS['cfais_body_from_request'] = static function () use ($seconds) {
        $GLOBALS['cfai_stock_test_filters']['skyphusion_ai_worker_clock'] = 1000 + $seconds;
        return '{"success":false}';
    };
    $result = skyphusion_ai_worker_deploy();
    unset($GLOBALS['cfais_body_from_request'], $GLOBALS['cfais_options']['skyphusion_ai_embed_unremoved_120_old']);
    return is_wp_error($result) ? $result->message : '';
};
$GLOBALS['cfais_locks'] = array();
expect('a check over 300 seconds stops the deploy', strpos($vis_slow(301), 'took too long. Deploy again.') !== false, true);
expect('the slow deploy releases the lock', $GLOBALS['cfais_locks'], array());
expect('a check of 300 seconds goes on', strpos($vis_slow(300), 'took too long'), false);
$GLOBALS['cfai_stock_test_filters'] = $vis_saved_filters;

// Turning the setting off leaves the stored vectors. The deploy check removes them.
$vis_db->ids = array('101', '102', '103', '104', '105');
foreach (array(101, 102, 103, 104) as $vis_id) {
    skyphusion_ai_embed_hash_set($vis_id, 'stored');
    embed_place($vis_id);
}
$GLOBALS['cfais_status'] = 500;
$GLOBALS['cfais_bodies'] = array('{"success":false}');
expect('no deploy while a hidden post cannot be removed', strpos(vis_refusal(), 'could not remove hidden posts') !== false, true);
expect('a failed removal keeps the record', skyphusion_ai_embed_hash_get(102), 'stored');
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}', '{"success":true,"result":{}}', '{"success":true,"result":{}}');
expect('the deploy that removes hidden posts still stops', strpos(vis_refusal(), 'the plugin removed them') !== false, true);
expect('the private, locked and deleted posts were removed', $GLOBALS['cfais_calls'], 3);
expect('the public post stays', skyphusion_ai_embed_hash_get(101), 'stored');
// Each post had one delete that worked, so no more deletes are sent.
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}', '{"success":true,"result":{}}', '{"success":true,"result":{}}');
expect('the next deploy waits after a removal', strpos(vis_refusal(), 'Wait five minutes') !== false, true);
vis_age_removal();
expect('the deploy is allowed when the wait is over', array(vis_refusal(), $GLOBALS['cfais_calls']), array('', 0));
$vis_db->last_error = 'gone';
expect('no deploy when the index records cannot be read', strpos(vis_refusal(), 'could not check for them') !== false, true);

// A removal does not wait for the embeddings model to match.
skyphusion_ai_embed_hash_set(102, 'stored');
embed_place(102);
$vis_config = get_option('skyphusion_ai_vectorize', array());
$vis_config['model'] = 'another-model';
update_option('skyphusion_ai_vectorize', $vis_config, false);
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}');
$vis_sync = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][102]);
expect('a post that is left out is removed with another model saved', $vis_sync['state'], 'removed');

// An image follows its parent.
if (!function_exists('get_post_status')) {
    function get_post_status($post_id)
    {
        $post = (array) get_post($post_id);
        // As in core: an image has the status of its parent, or publish when no parent is there.
        $parent = 'inherit' === ($post['post_status'] ?? '') && 0 < ($post['post_parent'] ?? 0) ? (array) get_post($post['post_parent']) : array();
        return $GLOBALS['cfais_inherited'][(int) $post_id] ?? ($parent['post_status'] ?? 'publish');
    }
}
$GLOBALS['cfais_inherited'] = array(106 => 'private');
$vis_image = embed_post(106, 'Picture', 'Alt', array('post_type' => 'attachment', 'post_status' => 'inherit'));
$vis_config = array_merge(skyphusion_ai_embed_config(), array('images' => 1, 'statuses' => array('publish')));
expect('an image of a private post stays out', skyphusion_ai_embed_included($vis_image, $vis_config), false);
$vis_config['statuses'] = array('publish', 'private');
expect('it is included when private posts are', skyphusion_ai_embed_included($vis_image, $vis_config), true);
unset($GLOBALS['cfais_inherited']);

// The saved Worker and the assistant settings.
function vis_notices()
{
    unset($GLOBALS['cfais_store'][skyphusion_ai_embed_notice_key()]);
    ob_start();
    skyphusion_ai_embed_print_notice();
    return (string) ob_get_clean();
}
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture');
skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'public'));
expect('no Worker warning while the assistant is public', strpos(vis_notices(), 'still answers every visitor'), false);
skyphusion_ai_assistant_apply(array('audience' => 'roles'));
expect('a warning while the audience is not public', strpos(vis_notices(), 'still answers every visitor') !== false, true);
skyphusion_ai_assistant_apply(array('enabled' => '', 'audience' => 'public'));
expect('a warning while the assistant is off', strpos(vis_notices(), 'still answers every visitor') !== false, true);
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
expect('no Worker warning with no Worker', strpos(vis_notices(), 'still answers every visitor'), false);
skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'public'));

// A removal that fails is kept, tried again, and stops a deploy.
$vis_config = get_option('skyphusion_ai_vectorize', array());
$vis_config['model'] = '@cf/baai/bge-large-en-v1.5';
update_option('skyphusion_ai_vectorize', $vis_config, false);
$vis_db->last_error = '';
$vis_db->ids = array();
$GLOBALS['cfais_embed_meta'] = array();
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_removed_at']);
vis_set_pending(array());
$vis_fail = static function () {
    $GLOBALS['cfais_status'] = 500;
    $GLOBALS['cfais_bodies'] = array('{"success":false}', '{"success":false}', '{"success":false}');
};
$vis_pass = static function () {
    $GLOBALS['cfais_status'] = 200;
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}', '{"success":true,"result":{}}', '{"success":true,"result":{}}');
};
$GLOBALS['cfais_posts_by_id'][107] = embed_post(107, 'Deleted soon', 'Body');
skyphusion_ai_embed_hash_set(107, 'stored');
skyphusion_ai_embed_part_set(107, 3);
embed_place(107);
$vis_fail();
skyphusion_ai_embed_on_delete(107);
// The site deletes the post and its records next.
unset($GLOBALS['cfais_posts_by_id'][107], $GLOBALS['cfais_embed_meta'][107]);
expect('a failed removal is kept after the post is gone', vis_pending(), array(107 => 3));
$vis_fail();
expect('no deploy while a removal has not finished', strpos(vis_refusal(), 'could not be removed') !== false, true);
$vis_pass();
expect('the kept removal is tried again at deploy, then the deploy waits', strpos(vis_refusal(), 'Wait five minutes') !== false, true);
expect('every passage of the deleted post is named', substr_count((string) $GLOBALS['cfais_last_request']['args']['body'], '"'), 8);
expect('the finished removal is forgotten', vis_pending(), array());
vis_age_removal();
expect('the deploy is then allowed', vis_refusal(), '');

// The scheduled event tries it again with no pass running.
vis_set_pending(array(108 => 1));
$vis_pass();
skyphusion_ai_embed_on_step_event();
expect('the scheduled event tries a kept removal', vis_pending(), array());
expect('the scheduled try makes one request', $GLOBALS['cfais_calls'], 1);
expect('a removal outside the deploy also makes the deploy wait', strpos(vis_refusal(), 'Wait five minutes') !== false, true);
$GLOBALS['step_cron'] = array();
vis_set_pending(array(108 => 1));
$vis_fail();
skyphusion_ai_embed_on_step_event();
expect('a try that fails queues the next one', isset($GLOBALS['step_cron']['skyphusion_ai_embed_removal_event']), true);
vis_set_pending(array());

// With no credentials the removal is kept too.
$GLOBALS['cfais_posts_by_id'][109] = embed_post(109, 'Trashed', 'Body', array('post_status' => 'trash'));
skyphusion_ai_embed_hash_set(109, 'stored');
skyphusion_ai_embed_part_set(109, 1);
embed_place(109);
$vis_key = getenv('CLOUDFLARE_API_KEY');
$vis_settings = $GLOBALS['cfais_settings'] ?? null;
putenv('CLOUDFLARE_API_KEY');
$GLOBALS['cfais_settings'] = array();
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][109]);
expect('a removal with no credentials is kept', vis_pending(), array(109 => 1));
putenv('CLOUDFLARE_API_KEY=' . $vis_key);
$GLOBALS['cfais_settings'] = $vis_settings;
// A post that belongs again is no longer removed.
$GLOBALS['cfais_posts_by_id'][109]['post_status'] = 'publish';
$vis_text = skyphusion_ai_embed_text($GLOBALS['cfais_posts_by_id'][109], skyphusion_ai_embed_config()['fields']);
skyphusion_ai_embed_hash_set(109, hash('sha256', $vis_text));
embed_place(109);
$vis_pass();
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][109]);
expect('a post that belongs again drops the kept removal', vis_pending(), array());
expect('and is not removed from the index', $GLOBALS['cfais_calls'], 0);

// Old passages of a stored post that could not be dropped.
$GLOBALS['cfais_posts_by_id'][110] = embed_post(110, 'Shorter', 'Body');
skyphusion_ai_embed_hash_set(110, 'older');
skyphusion_ai_embed_part_set(110, 4);
embed_place(110);
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = array('{"result":{"data":[[0.25,0.5]]}}', '{"result":{"data":[[0.25,0.5]]}}', '{"success":true,"result":{}}', '{"success":false}');
$vis_sync = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][110]);
expect('a failed passage removal blocks the store', $vis_sync['state'], 'blocked');
expect('it is kept', vis_pending(), array(110 => 4));
expect('the hash is cleared so the next try stores again', skyphusion_ai_embed_hash_get(110), '');
vis_set_pending(array());

// One record for each post, so one request cannot drop the record of another.
vis_set_pending(array());
$vis_fail();
skyphusion_ai_embed_remove(301, skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials());
expect('each kept removal has its own record', vis_pending(), array(301 => 1));

// A run tries at most 20, and stops at the first failed request.
vis_set_pending(array_fill_keys(range(401, 425), 1));
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array_fill(0, 30, '{"success":true,"result":{}}');
skyphusion_ai_embed_retry_removals();
expect('a run tries at most 20 removals', $GLOBALS['cfais_calls'], 20);
expect('the rest wait for the next run', count(vis_pending()), 5);
vis_set_pending(array_fill_keys(range(401, 425), 1));
$GLOBALS['cfais_transport_error'] = true;
$GLOBALS['cfais_calls'] = 0;
skyphusion_ai_embed_retry_removals();
$GLOBALS['cfais_transport_error'] = false;
expect('a request with no reply ends the run', $GLOBALS['cfais_calls'], 1);
expect('nothing is forgotten after no reply', count(vis_pending()), 25);

// A refused entry does not hold back the entries after it.
vis_set_pending(array(401 => 1, 402 => 1));
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = array('{"success":false}', '{"success":false}', '{"success":true,"result":{}}');
skyphusion_ai_embed_retry_removals();
expect('the entry after a refused one is removed', array_keys(vis_pending()), array(401));

// Only the replies that name a missing or deleted index finish a removal.
$vis_reply = static function ($status, $code) {
    $GLOBALS['cfais_status'] = $status;
    $body = json_encode(array('success' => false, 'errors' => array(array('code' => $code))));
    $GLOBALS['cfais_bodies'] = array($body, $body, $body);
};
// One removal that did not finish, kept by the plugin itself.
$vis_keep = static function ($post_id) use ($vis_reply) {
    vis_set_pending(array());
    embed_place($post_id);
    $vis_reply(500, 1);
    skyphusion_ai_embed_remove($post_id, skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials());
};
foreach (array(array(401, 10000), array(403, 3000), array(429, 3000), array(500, 3000), array(503, 3005), array(404, 7003), array(404, 40040), array(404, 3005), array(410, 3000), array(410, 40027), array(200, 3000)) as $vis_case) {
    $vis_keep(302);
    $vis_reply($vis_case[0], $vis_case[1]);
    skyphusion_ai_embed_retry_removals();
    expect('the removal stays after reply ' . $vis_case[0] . ' ' . $vis_case[1], array_keys(vis_pending()), array(302));
}
foreach (array(array(404, 3000), array(410, 3005)) as $vis_case) {
    $vis_keep(302);
    $vis_reply($vis_case[0], $vis_case[1]);
    $GLOBALS['cfais_calls'] = 0;
    skyphusion_ai_embed_retry_removals();
    expect('the removal ends after reply ' . $vis_case[0] . ' ' . $vis_case[1], vis_pending(), array());
    expect('one delete and one read of the index ' . $vis_case[1], $GLOBALS['cfais_calls'], 2);
}

// A kept removal stays with the account and index it belongs to.
$vis_old_key = getenv('CLOUDFLARE_API_KEY');
$vis_old_config = get_option(skyphusion_ai_embed_option_name(), array());
$vis_old_account = skyphusion_ai_embed_credentials()['account_id'];
$vis_moves = array(
    'account' => static function () {
        putenv('CLOUDFLARE_API_KEY=' . str_repeat('b', 32) . ':other-account-token');
    },
    'index' => static function () use ($vis_old_config) {
        update_option(skyphusion_ai_embed_option_name(), array_merge($vis_old_config, array('index' => 'other-index')), false);
    },
);
foreach ($vis_moves as $vis_what => $vis_move) {
    $vis_keep(302);
    $vis_move();
    // The new place takes the delete and has no such post.
    $GLOBALS['cfais_request_urls'] = array();
    $vis_reply(404, 3000);
    $GLOBALS['cfais_status'] = 404;
    embed_place(303);
    skyphusion_ai_embed_remove(303, skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials());
    $GLOBALS['cfais_request_urls'] = array();
    $vis_reply(403, 10000);
    skyphusion_ai_embed_retry_removals();
    if ('account' === $vis_what) {
        // A delete for another account is never sent. It waits for that account.
        expect('a removal for another account sends no request', $GLOBALS['cfais_request_urls'], array());
    } else {
        expect('the retry goes to the old index', strpos($GLOBALS['cfais_request_urls'][0] ?? '', $vis_old_account . '/vectorize/v2/indexes/skyphusion-ai/delete_by_ids') !== false, true);
    }
    expect('the old removal stays after a change of ' . $vis_what, array_keys(vis_pending()), array(302));
    expect('it does not stop a deploy for the new ' . $vis_what, skyphusion_ai_embed_pending_refusal(), '');
    putenv('CLOUDFLARE_API_KEY=' . $vis_old_key);
    update_option(skyphusion_ai_embed_option_name(), $vis_old_config, false);
    $vis_reply(500, 1);
    expect('it stops a deploy again when the ' . $vis_what . ' is back', skyphusion_ai_embed_pending_refusal() !== '', true);
}

// Deleting the index finishes only the removals for that index.
$vis_keep(302);
$vis_moves['index']();
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}');
skyphusion_ai_embed_delete_index(true);
expect('a removal for another index is kept', array_keys(vis_pending()), array(302));
update_option(skyphusion_ai_embed_option_name(), $vis_old_config, false);
vis_set_pending(array());

// The refusal names the cause when a public post could not be stored again.
vis_set_pending(array(110 => 4));
$GLOBALS['cfais_status'] = 500;
$GLOBALS['cfais_bodies'] = array_fill(0, 6, '{"success":false}');
expect('the refusal names the store that failed', strpos(vis_refusal(), 'could not be stored again') !== false, true);
vis_set_pending(array(302 => 1));
$GLOBALS['cfais_bodies'] = array_fill(0, 6, '{"success":false}');
expect('a failed removal keeps its own message', strpos(vis_refusal(), 'could not be removed') !== false, true);
vis_set_pending(array());

// No reply while a post is stored again ends the run, for the embedding and for the upsert.
$GLOBALS['cfais_posts_by_id'][118] = embed_post(118, 'Also public', 'Body');
foreach (array('cfais_transport_error' => 'the embedding', 'cfais_request_dead' => 'the upsert') as $vis_flag => $vis_what) {
    vis_set_pending(array(110 => 1, 118 => 1));
    foreach (array(110, 118) as $vis_id) {
        skyphusion_ai_embed_hash_set($vis_id, '');
        skyphusion_ai_embed_part_set($vis_id, 1);
        embed_place($vis_id);
    }
    $GLOBALS['cfais_status'] = 200;
    $GLOBALS['cfais_bodies'] = array_fill(0, 12, '{"success":true,"result":{"data":[[0.25,0.5]]}}');
    $GLOBALS[$vis_flag] = true;
    $GLOBALS['cfais_calls'] = 0;
    skyphusion_ai_embed_retry_removals();
    $GLOBALS[$vis_flag] = false;
    // The upsert case has one embedding request before the upsert.
    expect('no reply to ' . $vis_what . ' ends the run', $GLOBALS['cfais_calls'], 'cfais_request_dead' === $vis_flag ? 2 : 1);
    expect('both posts wait after ' . $vis_what, array_keys(vis_pending()), array(110, 118));
}

// A list that cannot be read queues the next try.
vis_set_pending(array(110 => 1));
$vis_db->last_error = 'gone';
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_on_step_event();
expect('an unread list queues the next try', isset($GLOBALS['step_cron']['skyphusion_ai_embed_removal_event']), true);
$vis_db->last_error = '';
vis_set_pending(array());

// An edit that only shortens a public post does not make a deploy wait.
skyphusion_ai_embed_hash_set(110, 'older');
skyphusion_ai_embed_part_set(110, 4);
embed_place(110);
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_removed_at']);
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = array('{"result":{"data":[[0.25,0.5]]}}', '{"result":{"data":[[0.25,0.5]]}}', '{"success":true,"result":{}}', '{"success":true,"result":{}}');
$vis_sync = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][110]);
expect('the shortened public post is stored', $vis_sync['state'], 'embedded');
expect('it leaves no removal time', get_option('skyphusion_ai_embed_removed_at', 0), 0);

// One rule for what is stored and what a visitor may see.
if (!function_exists('is_post_type_viewable')) {
    function is_post_type_viewable($type)
    {
        return !in_array($type, (array) ($GLOBALS['cfais_unviewable_types'] ?? array()), true);
    }
}
$vis_config = array_merge(skyphusion_ai_embed_config(), array('images' => 1, 'statuses' => array('publish'), 'post_types' => array('post', 'internal_note')));
$GLOBALS['cfais_unviewable_types'] = array('internal_note');
$vis_note = embed_post(111, 'Note', 'Body', array('post_type' => 'internal_note'));
expect('a type that is not viewable is not stored', skyphusion_ai_embed_included($vis_note, $vis_config), false);
$vis_child = embed_post(112, 'Picture', 'Alt', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 103));
$GLOBALS['cfais_posts_by_id'][112] = $vis_child;
expect('an image of a locked post is not stored', skyphusion_ai_embed_included($vis_child, $vis_config), false);
// A stored status of publish makes the stand-in read it as viewable, as WordPress reads an image.
$GLOBALS['cfais_posts_by_id'][112]['post_status'] = 'publish';
expect('an image of a locked post is not public', skyphusion_ai_embed_is_public(112), false);
$GLOBALS['cfais_can_post']['read_post'][112] = true;
expect('an image of a locked post is not shown', skyphusion_ai_reader_can_see(112), false);
$GLOBALS['cfais_posts_by_id'][112]['post_parent'] = 101;
expect('an image of an open post is stored', skyphusion_ai_embed_included($GLOBALS['cfais_posts_by_id'][112], $vis_config), true);
$GLOBALS['cfais_unviewable_types'] = array('attachment');
expect('an image is not stored when its type is not viewable', skyphusion_ai_embed_included($GLOBALS['cfais_posts_by_id'][112], $vis_config), false);
unset($GLOBALS['cfais_unviewable_types']);

// The database drops the open published posts before the check.
if (!function_exists('get_post_types')) {
    function get_post_types()
    {
        return (array) ($GLOBALS['cfais_type_names'] ?? array());
    }
}
$GLOBALS['cfais_type_names'] = array('post', 'attachment');
$vis_db->queries = array();
skyphusion_ai_embed_hidden_ids();
$vis_query = implode(' ', $vis_db->queries);
expect('the scan filters on the password', strpos($vis_query, "post_password <> ''") !== false, true);
expect('the scan takes inherit only from attachments', strpos($vis_query, "p.post_status = 'inherit' AND p.post_type = 'attachment'") !== false, true);
expect('the scan filters on the type', strpos($vis_query, 'post_type NOT IN (%s, %s)') !== false, true);
unset($GLOBALS['cfais_type_names']);

// Saving a post that visitors can no longer open removes its stored images.
$GLOBALS['cfais_posts_by_id'][113] = embed_post(113, 'Now locked', 'Body', array('post_password' => 'locked'));
$GLOBALS['cfais_posts_by_id'][114] = embed_post(114, 'Picture', 'Alt', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 113));
skyphusion_ai_embed_hash_set(114, 'stored');
skyphusion_ai_embed_part_set(114, 1);
embed_place(114);
$vis_posts = $GLOBALS['cfais_wp_posts'] ?? null;
$GLOBALS['cfais_wp_posts'] = array($GLOBALS['cfais_posts_by_id'][114]);
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = array_fill(0, 4, '{"success":true,"result":{}}');
skyphusion_ai_embed_on_save(113);
expect('the stored image of a locked post is removed on save', skyphusion_ai_embed_hash_get(114), '');
// WordPress reports the earlier status for an image of a trashed post.
$GLOBALS['cfais_posts_by_id'][116] = embed_post(116, 'In the trash', 'Body', array('post_status' => 'trash'));
$GLOBALS['cfais_posts_by_id'][117] = embed_post(117, 'Old picture', 'Alt', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 116));
expect('an image of a trashed post is not stored', skyphusion_ai_embed_included($GLOBALS['cfais_posts_by_id'][117], $vis_config), false);
$GLOBALS['cfais_can_post']['read_post'][117] = true;
expect('an image of a trashed post is not shown to a reader', skyphusion_ai_reader_can_see(117), false);
unset($GLOBALS['cfais_can_post']['read_post'][117]);

// With no reply, the other images are kept for the cron task without more requests.
$GLOBALS['cfais_posts_by_id'][115] = embed_post(115, 'Second picture', 'Alt', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 113));
foreach (array(114, 115) as $vis_id) {
    skyphusion_ai_embed_hash_set($vis_id, 'stored');
    skyphusion_ai_embed_part_set($vis_id, 1);
    embed_place($vis_id);
}
$GLOBALS['cfais_wp_posts'] = array($GLOBALS['cfais_posts_by_id'][114], $GLOBALS['cfais_posts_by_id'][115]);
vis_set_pending(array());
$GLOBALS['cfais_transport_error'] = true;
$GLOBALS['cfais_calls'] = 0;
skyphusion_ai_embed_on_save(113);
$GLOBALS['cfais_transport_error'] = false;
expect('one request is tried when there is no reply', $GLOBALS['cfais_calls'], 1);
expect('both images are kept for the next try', array_keys(vis_pending()), array(114, 115));
vis_set_pending(array());
$GLOBALS['cfais_wp_posts'] = $vis_posts;

// A match shows the title and address the post has now.
$GLOBALS['cfais_user_id'] = 0;
$GLOBALS['cfais_status'] = 200;
vis_answers(array(201));
$vis_now = skyphusion_ai_embed_search('q', 5);
expect('a search shows the current title', $vis_now[0]['title'] ?? '', 'Public shop page');
expect('a search shows the current address', $vis_now[0]['url'] ?? '', 'https://shop.test/product/hoodie/');
$GLOBALS['cfais_bodies'] = array($vis_stored, json_encode(array('success' => true, 'result' => array('matches' => array(vis_match(201))))));
$vis_now = skyphusion_ai_related_rows($GLOBALS['cfais_posts_by_id'][101]);
expect('related pages show the current title', $vis_now[0]['title'] ?? '', 'Public shop page');

putenv(false === $vis_prev['key'] ? 'CLOUDFLARE_API_KEY' : 'CLOUDFLARE_API_KEY=' . $vis_prev['key']);
putenv(false === $vis_prev['account'] ? 'CLOUDFLARE_ACCOUNT_ID' : 'CLOUDFLARE_ACCOUNT_ID=' . $vis_prev['account']);
$GLOBALS['cfais_options'] = $vis_prev['options'];
$GLOBALS['cfais_store'] = $vis_prev['store'];
$GLOBALS['cfais_user_id'] = $vis_prev['user'];
$GLOBALS['cfais_can'] = $vis_prev['can'];
$GLOBALS['cfais_can_post'] = $vis_prev['can_post'];
$GLOBALS['cfais_posts_by_id'] = $vis_prev['by_id'];
$GLOBALS['cfais_embed_meta'] = $vis_prev['meta'];
$GLOBALS['wpdb'] = $vis_prev['wpdb'];
unset($GLOBALS['skyphusion_ai_member_roles'], $GLOBALS['cfais_bodies']);
