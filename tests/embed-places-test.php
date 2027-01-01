<?php
/**
 * Where each stored entry is: one account and one index (issue #317).
 * A small index stand-in keeps the ids, so each test reads what is left there.
 * Loaded after reader-visibility-test.php.
 */

$pl_prev = array(
    'key' => getenv('CLOUDFLARE_API_KEY'),
    'account' => getenv('CLOUDFLARE_ACCOUNT_ID'),
    'options' => $GLOBALS['cfais_options'] ?? array(),
    'by_id' => $GLOBALS['cfais_posts_by_id'] ?? null,
    'meta' => $GLOBALS['cfais_embed_meta'] ?? array(),
    'wpdb' => $GLOBALS['wpdb'] ?? null,
    'stored' => $GLOBALS['cfais_stored'] ?? array(),
    'store' => $GLOBALS['cfais_store'] ?? array(),
);
$pl_a = str_repeat('a', 32);
$pl_b = str_repeat('b', 32);

$GLOBALS['pl_answer'] = static function () {
    $url = (string) ($GLOBALS['cfais_last_request']['url'] ?? '');
    if ('' === $url) {
        // The model call is a post, so no index request is waiting.
        $body = json_decode((string) $GLOBALS['cfais_last_post']['args']['body'], true);
        $count = count((array) ($body['text'] ?? array('')));
        return json_encode(array('result' => array('data' => array_fill(0, $count, array(0.25, 0.5)))));
    }
    $method = (string) $GLOBALS['cfais_last_request']['args']['method'];
    $sent = (string) $GLOBALS['cfais_last_request']['args']['body'];
    $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
    if (false !== strpos($url, '/workers/scripts/')) {
        $GLOBALS['pl_log'][] = $method . ' worker';
        // The status is for this read only.
        if (200 !== $GLOBALS['pl_worker_status']) {
            $GLOBALS['cfais_statuses'] = array($GLOBALS['pl_worker_status']);
        }
        return $GLOBALS['pl_worker'];
    }
    preg_match('#accounts/([0-9a-f]+)/vectorize/v2/indexes(?:/([^/]+))?(?:/([^/]+))?$#', $url, $at);
    $place = substr($at[1], 0, 1) . ':' . ($at[2] ?? '');
    $suffix = $at[3] ?? '';
    $suffix = 'list?count=20' === $suffix ? 'list' : $suffix;
    $line = trim($method . ' ' . $place . ' ' . $suffix);
    // The reads of the proof have their own list, because each store may ask for one.
    if ('GET' === $method && ('' === $suffix || 'list' === $suffix)) {
        $GLOBALS['pl_reads'][] = $line;
    } else {
        $GLOBALS['pl_log'][] = $line;
    }
    $fail = $GLOBALS['pl_fail']['GET' === $method && '' === $suffix ? 'index' : $suffix] ?? '';
    if ('' === $suffix && 'POST' === $method) {
        $body = json_decode($sent, true);
        $place = substr($at[1], 0, 1) . ':' . $body['name'];
        if (!isset($GLOBALS['pl_missing'][$place])) {
            return '{"success":false,"errors":[{"code":3002}]}';
        }
        unset($GLOBALS['pl_missing'][$place]);
        pl_made($place, $body['description'] ?? '');
        // A test can have an index that is made now, and one that the next reads do not find.
        if (isset($GLOBALS['pl_now'])) {
            $GLOBALS['pl_made'][$place]['created_on'] = gmdate('Y-m-d\\TH:i:s') . '.123456Z';
            if ('unfound' === $GLOBALS['pl_now']) {
                $GLOBALS['pl_missing'][$place] = 410;
            }
        }
        return json_encode(array('success' => true, 'result' => $GLOBALS['pl_made'][$place]));
    } elseif (isset($GLOBALS['pl_missing'][$place])) {
        return '{"success":false,"errors":[{"code":' . (410 === $GLOBALS['pl_missing'][$place] ? 3005 : 3000) . '}]}';
    }
    // Cloudflare takes at most 100 ids in one delete (issue 408, measured 2026-12-30 UTC).
    if ('delete_by_ids' === $suffix && 100 < count((array) (json_decode($sent, true)['ids'] ?? array()))) {
        $GLOBALS['cfais_statuses'] = array(400);
        return '{"success":false,"errors":[{"code":40007,"message":"too many ids in payload; max id count is 100"}]}';
    }
    foreach ((array) ($GLOBALS['pl_refused_ids'] ?? array()) as $pl_refused) {
        if ('delete_by_ids' === $suffix && false !== strpos($sent, '"' . $pl_refused . '"')) {
            return '{"success":false}';
        }
    }
    if ('delete_by_ids' === $suffix && isset($GLOBALS['pl_refuse_id']) && false !== strpos($sent, '"' . $GLOBALS['pl_refuse_id'] . '"')) {
        return '{"success":false}';
    }
    // What another request does while this removal is on the way.
    if ('delete_by_ids' === $suffix && isset($GLOBALS['pl_on_delete'])) {
        $GLOBALS['pl_stale'] = $GLOBALS['pl_on_delete'];
        unset($GLOBALS['pl_on_delete']);
    }
    if ('refused' === $fail) {
        return '{"success":false}';
    }
    // The index is there, but it does not take this request yet. Cloudflare answers 40027. 3005 is its other 410.
    if ('notready' === $fail || 'deleted' === $fail) {
        return '{"success":false,"errors":[{"code":' . ('deleted' === $fail ? 3005 : 40027) . '}]}';
    }
    if ('garbage' === $fail) {
        return '{"success":true,"result":{"vectors":[7]}}';
    }
    if ('noresult' === $fail) {
        return '{"success":true}';
    }
    if ('nullresult' === $fail) {
        return '{"success":true,"result":null}';
    }
    if ('upsert' === $suffix) {
        pl_apply_upsert($place, $sent);
    }
    $input = json_decode($sent, true);
    if ('delete_by_ids' === $suffix) {
        foreach ($input['ids'] as $id) {
            unset($GLOBALS['pl_index'][$place][$id]);
        }
    }
    // For about a minute after a first write, no read shows the entry.
    $late = !empty($GLOBALS['pl_late'][$place]);
    if ('list' === $suffix) {
        $ids = $late ? array() : array_slice(array_keys($GLOBALS['pl_index'][$place] ?? array()), 0, 20);
        return json_encode(array('success' => true, 'result' => array('vectors' => array_map(static function ($id) {
            return array('id' => (string) $id);
        }, $ids))));
    }
    if ('get_by_ids' === $suffix) {
        if (20 < count($input['ids'])) {
            return '{"success":false,"errors":[{"code":40007,"message":"max id count is 20"}]}';
        }
        $found = array();
        foreach ($input['ids'] as $id) {
            if (!$late && isset($GLOBALS['pl_index'][$place][$id])) {
                $found[] = $GLOBALS['pl_index'][$place][$id];
            }
        }
        return json_encode(array('success' => true, 'result' => array('vectors' => $found)));
    }
    if ('DELETE' === $method) {
        unset($GLOBALS['pl_index'][$place]);
        $GLOBALS['pl_missing'][$place] = 410;
    }
    // An index that no test made is one that this site made.
    if ('GET' === $method && '' === $suffix) {
        $made = $GLOBALS['pl_made'][$place] ?? array('description' => skyphusion_ai_embed_mark(), 'created_on' => '2026-12-01T00:00:00.000000Z');
        return json_encode(array('success' => true, 'result' => $made + array('name' => $at[2], 'config' => array('dimensions' => $GLOBALS['pl_size'] ?? 1024, 'metric' => 'cosine'))));
    }
    // The number of entries. A test can set another one.
    if ('info' === $suffix) {
        return json_encode(array('success' => true, 'result' => array('vectorCount' => $GLOBALS['pl_count'] ?? count($GLOBALS['pl_index'][$place] ?? array()))));
    }
    // Applied, then a reply that cannot be read.
    if ('lost' === $fail) {
        return '<html>';
    }
    return '{"success":true,"result":{}}';
};

/** Put the state back as it was before the first file that uses the index stand-in. */
function pl_restore($prev)
{
    unset($GLOBALS['cfais_body_from_request'], $GLOBALS['skyphusion_ai_embed_posts']);
    $GLOBALS['cfais_options'] = $prev['options'];
    $GLOBALS['cfais_stored'] = $prev['stored'];
    $GLOBALS['cfais_store'] = $prev['store'];
    $GLOBALS['cfais_embed_meta'] = $prev['meta'];
    $GLOBALS['cfais_posts_by_id'] = $prev['by_id'];
    $GLOBALS['wpdb'] = $prev['wpdb'];
    putenv(false === $prev['key'] ? 'CLOUDFLARE_API_KEY' : 'CLOUDFLARE_API_KEY=' . $prev['key']);
    putenv(false === $prev['account'] ? 'CLOUDFLARE_ACCOUNT_ID' : 'CLOUDFLARE_ACCOUNT_ID=' . $prev['account']);
}

/** The key of a request in pl_fail: the part after the index name, or index for a read by name. */
function pl_request_part($method, $url)
{
    preg_match('#/indexes/[^/]+(?:/([a-z_]+))?#', $url, $at);
    $part = $at[1] ?? '';
    return 'GET' === $method && '' === $part ? 'index' : $part;
}

/** An index with this description. Each one is made at another time. */
function pl_made($place, $description = '')
{
    $GLOBALS['pl_clock'] = ($GLOBALS['pl_clock'] ?? 0) + 1;
    $GLOBALS['pl_made'][$place] = array(
        'description' => $description,
        'created_on' => gmdate('Y-m-d\\TH:i:s', 1796000000 + $GLOBALS['pl_clock']) . '.123456Z',
    );
}

/** A Worker settings reply for a script of this address with these Vectorize bindings. */
function pl_worker_reply($site, $indexes)
{
    $bindings = array(array('name' => 'SITE_URL', 'type' => 'plain_text', 'text' => $site));
    foreach ($indexes as $index) {
        $bindings[] = array('name' => 'VECTORIZE', 'type' => 'vectorize', 'index_name' => $index);
    }
    return json_encode(array('success' => true, 'result' => array('bindings' => $bindings)));
}

function pl_apply_upsert($place, $sent)
{
    foreach (explode("\n", trim($sent)) as $line) {
        $row = json_decode($line, true);
        $GLOBALS['pl_index'][$place][$row['id']] = $row;
    }
}

if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event($when, $recurrence, $hook)
    {
        $GLOBALS['step_cron'][$hook] = (int) $when;
        return true;
    }
}

// A change by another request is seen only after the cache of that record is cleared.
if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete($key, $group = '')
    {
        $GLOBALS['pl_cleared'][] = $group . ':' . $key;
        if (isset($GLOBALS['pl_stale'][$group . ':' . $key])) {
            $other = $GLOBALS['pl_stale'][$group . ':' . $key];
            unset($GLOBALS['pl_stale'][$group . ':' . $key]);
            $other();
        }
        return true;
    }
}

// Applied, then no reply at all.
$GLOBALS['cfais_after_request'] = static function ($url, $args) {
    // What another request does while this store is on the way.
    if (isset($GLOBALS['pl_during']) && '/upsert' === substr($url, -7)) {
        $GLOBALS['pl_stale'] = $GLOBALS['pl_during'];
        unset($GLOBALS['pl_during']);
    }
    // The status is read before the body, so it is set while the request is made.
    if (preg_match('#accounts/([0-9a-f]+)/vectorize/v2/indexes(?:/([^/]+))?#', $url, $at)) {
        $body = (array) json_decode((string) ($args['body'] ?? ''), true);
        // What another request does just before this one arrives, such as 'GET a:skyphusion-ai'.
        $line = $args['method'] . ' ' . substr($at[1], 0, 1) . ':' . ($at[2] ?? '');
        if (isset($GLOBALS['pl_on'][$line]) && substr($url, -strlen($at[0])) === $at[0]) {
            $other = $GLOBALS['pl_on'][$line];
            unset($GLOBALS['pl_on'][$line]);
            $other();
        }
        $missing = $GLOBALS['pl_missing'][substr($at[1], 0, 1) . ':' . ($at[2] ?? $body['name'] ?? '')] ?? null;
        if (!isset($at[2])) {
            $GLOBALS['cfais_statuses'] = null === $missing ? array(409) : array();
        } elseif (null !== $missing) {
            $GLOBALS['cfais_statuses'] = array(410 === $missing ? 410 : 404);
        } elseif (in_array($GLOBALS['pl_fail'][pl_request_part($args['method'], $url)] ?? '', array('notready', 'deleted'), true)) {
            $GLOBALS['cfais_statuses'] = array(410);
        } elseif ('/get_by_ids' === substr($url, -11) && 20 < count($body['ids'] ?? array())) {
            $GLOBALS['cfais_statuses'] = array(400);
        }
    }
    if ('lost-unreached' !== ($GLOBALS['pl_fail']['upsert'] ?? '') || !preg_match('#accounts/([0-9a-f]+)/vectorize/v2/indexes/([^/]+)/upsert$#', $url, $at)) {
        return null;
    }
    pl_apply_upsert(substr($at[1], 0, 1) . ':' . $at[2], (string) $args['body']);
    $GLOBALS['pl_log'][] = 'POST ' . substr($at[1], 0, 1) . ':' . $at[2] . ' upsert';
    $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
    return new WP_Error('http_request_failed', 'The reply did not arrive.');
};

function pl_account($letter)
{
    if ('b' === $letter) {
        putenv('CLOUDFLARE_API_KEY=' . str_repeat('b', 32) . ':other-account-token');
        return;
    }
    putenv('CLOUDFLARE_API_KEY=sentinel-token-' . str_repeat('a', 30));
}

/** Use an account that a run has saved, as after Run. */
function pl_saved($letter)
{
    pl_account($letter);
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    update_option(skyphusion_ai_embed_option_name(), array_merge($config, array('account' => str_repeat($letter, 32))), false);
}

function pl_index_name($name)
{
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    update_option(skyphusion_ai_embed_option_name(), array_merge($config, array('index' => $name)), false);
}

function pl_fresh()
{
    foreach (array_keys($GLOBALS['cfais_options']) as $name) {
        if (strpos($name, 'skyphusion_ai_embed_') === 0 || strpos($name, 'skyphusion_ai_neuron') === 0) {
            unset($GLOBALS['cfais_options'][$name]);
        }
    }
    pl_account('a');
    embed_ready();
    $GLOBALS['cfais_status'] = 200;
    $GLOBALS['cfais_statuses'] = array();
    $GLOBALS['cfais_bodies'] = array();
    $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
    $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
    $GLOBALS['cfais_embed_meta'] = array();
    $GLOBALS['cfais_posts_by_id'] = array();
    $GLOBALS['pl_index'] = array();
    $GLOBALS['pl_fail'] = array();
    $GLOBALS['pl_log'] = array();
    $GLOBALS['pl_reads'] = array();
    $GLOBALS['pl_made'] = array();
    $GLOBALS['pl_late'] = array();
    $GLOBALS['skyphusion_ai_embed_proof'] = array();
    $GLOBALS['pl_cleared'] = array();
    // Another site with its own index: private posts may be stored.
    $GLOBALS['pl_worker'] = pl_worker_reply('https://other.example', array('their-index'));
    $GLOBALS['pl_worker_status'] = 200;
    unset($GLOBALS['skyphusion_ai_embed_private_rule']);
    unset($GLOBALS['pl_during'], $GLOBALS['pl_stale'], $GLOBALS['pl_on_delete'], $GLOBALS['pl_now'], $GLOBALS['pl_count']);
    unset($GLOBALS['pl_on'], $GLOBALS['pl_missing'], $GLOBALS['pl_size'], $GLOBALS['pl_refused_ids'], $GLOBALS['skyphusion_ai_embed_posts']);
    $GLOBALS['step_cron'] = array();
    $GLOBALS['cfais_option_ids'] = array();
    $GLOBALS['wpdb'] = new Cfais_Meta_Db();
}

/** Save a post whose text makes this many passages. */
function pl_write($id, $parts, $mark = 'A', $extra = array())
{
    $length = 100;
    do {
        $post = embed_post($id, '', str_repeat($mark, $length), $extra);
        $length += 100;
    } while (count(skyphusion_ai_embed_passages(skyphusion_ai_embed_text($post, array('title', 'content', 'excerpt')))) < $parts);
    $GLOBALS['cfais_posts_by_id'][$id] = $post;
    return $post;
}

function pl_store($id, $parts, $mark = 'A', $extra = array())
{
    return skyphusion_ai_embed_sync_post(pl_write($id, $parts, $mark, $extra))['state'];
}

function pl_hide($id)
{
    $GLOBALS['cfais_posts_by_id'][$id]['post_status'] = 'private';
    return skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][$id])['state'];
}

/** A record as version 0.9.1 wrote it: a hash and a part count, no place. */
function pl_legacy($id, $place = 'a:skyphusion-ai')
{
    $post = pl_write($id, 1);
    skyphusion_ai_embed_hash_set($id, hash('sha256', skyphusion_ai_embed_text($post, array('title', 'content', 'excerpt'))));
    skyphusion_ai_embed_part_set($id, 1);
    if ('' !== $place) {
        $GLOBALS['pl_index'][$place]['p' . $id] = array('id' => 'p' . $id, 'values' => array(0.25, 0.5));
    }
}

/** Make each write time in the records this many seconds older. */
function pl_aged($seconds = 60)
{
    $older = static function ($row) use ($seconds) {
        if (is_array($row) && '' !== ($row['at'] ?? '')) {
            $row['at'] = sprintf('%.6F', $row['at'] - $seconds);
        }
        return $row;
    };
    $key = skyphusion_ai_embed_places_key();
    foreach ($GLOBALS['cfais_embed_meta'] as $id => $meta) {
        if (isset($meta[$key])) {
            $GLOBALS['cfais_embed_meta'][$id][$key] = array_map($older, $meta[$key]);
        }
    }
    foreach ($GLOBALS['cfais_options'] as $name => $row) {
        if (0 === strpos($name, skyphusion_ai_embed_pending_prefix())) {
            $GLOBALS['cfais_options'][$name] = $older($row);
        }
    }
}

function pl_held($place)
{
    $ids = array_keys($GLOBALS['pl_index'][$place] ?? array());
    sort($ids);
    return $ids;
}

function pl_sent($suffix)
{
    return array_values(array_filter($GLOBALS['pl_log'], static function ($line) use ($suffix) {
        return substr($line, -strlen($suffix)) === $suffix;
    }));
}

function pl_places($id)
{
    $out = array();
    foreach (skyphusion_ai_embed_places($id) as $place) {
        $out[] = substr($place['account'], 0, 1) . ':' . $place['index'] . ':' . $place['count'];
    }
    sort($out);
    return $out;
}

function pl_render()
{
    ob_start();
    skyphusion_ai_embed_render_unfinished();
    return (string) ob_get_clean();
}

function pl_cli($command)
{
    $GLOBALS['cfais_cli_log'] = array();
    skyphusion_ai_embed_cli(array($command), array());
    return $GLOBALS['cfais_cli_log'];
}

putenv('CLOUDFLARE_ACCOUNT_ID=' . $pl_a);

// N23: a place is written only after Cloudflare accepts the write.
pl_fresh();
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
expect('N23 a refused write is blocked', pl_store(1, 1), 'blocked');
// A refused write and a write with a lost reply look alike here, so the place is kept.
$pl_row = skyphusion_ai_embed_places_stored(1);
expect('N23 a refused write keeps one place with no text hash', array(pl_places(1), $pl_row[0]['hash']), array(array('a:skyphusion-ai:1'), ''));
expect('N23 and the post is marked failed', skyphusion_ai_embed_failed(1), true);
$GLOBALS['pl_fail'] = array();
$GLOBALS['pl_log'] = array();
pl_hide(1);
expect('N23 a later removal sends the delete', pl_sent('delete_by_ids'), array('POST a:skyphusion-ai delete_by_ids'));
pl_fresh();
$GLOBALS['pl_fail'] = array();
expect('N23 an accepted write stores', pl_store(1, 1), 'embedded');
expect('N23 the place is the account and index of the request', pl_places(1), array('a:skyphusion-ai:1'));
skyphusion_ai_embed_place_accepted(2, '', 'skyphusion-ai', 1, 'x');
skyphusion_ai_embed_place_accepted(2, $pl_a, 'Bad Name', 1, 'x');
expect('N23 an empty account or a bad index name is never saved', skyphusion_ai_embed_places_stored(2), array());

// N24: a record of version 0.9.1 is shown as place not known, also after the account changed.
pl_fresh();
pl_legacy(3);
pl_account('b');
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][3]);
$pl_lines = pl_cli('status');
expect('N24 status counts it as place not known', in_array('embed_place_unknown=1', $pl_lines, true), true);
expect('N24 and not as stored', in_array('embed_embedded=0', $pl_lines, true), true);
expect('N24 status writes no place', skyphusion_ai_embed_places_stored(3), array());
expect('N24 status sends nothing', $GLOBALS['pl_log'], array());

// N24: a normal run finds the place by a read and does not store again.
pl_fresh();
pl_legacy(3);
pl_legacy(4);
expect('N24 the read does not fail', skyphusion_ai_embed_resolve(array(3, 4)), true);
expect('N24 one read for both posts', $GLOBALS['pl_log'], array('POST a:skyphusion-ai get_by_ids'));
expect('N24 the read writes the place', pl_places(3), array('a:skyphusion-ai:1'));
expect('N24 a post found there is unchanged', skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][3])['state'], 'unchanged');
expect('N24 nothing is stored again', pl_sent('upsert'), array());

// N25: a removal for an unknown place reads first, and does not delete what it did not find.
pl_fresh();
pl_legacy(5);
pl_saved('b');
pl_hide(5);
expect('N25 one read in the current index', $GLOBALS['pl_log'], array('POST b:skyphusion-ai get_by_ids'));
expect('N25 the entry in the other account stays', pl_held('a:skyphusion-ai'), array('p5'));
$pl_open = skyphusion_ai_embed_unfinished();
expect('N25 it is counted as not in this index', array($pl_open['unknown'], $pl_open['absent']), array(1, 1));
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_retry_removals();
expect('N25 it is not read there again', $GLOBALS['pl_log'], array());
pl_saved('a');
skyphusion_ai_embed_retry_removals();
expect('N25 the account that stored it removes it', pl_held('a:skyphusion-ai'), array());
expect('N25 and nothing is kept', array(skyphusion_ai_embed_pending_removals(), pl_places(5), skyphusion_ai_embed_hash_get(5)), array(array(), array(), ''));

// N26 and the failed read: an unread record of a hidden post stops a deploy.
foreach (array('refused', 'garbage', 'noresult', 'nullresult') as $pl_how) {
    pl_fresh();
    pl_legacy(6);
    $GLOBALS['cfais_posts_by_id'][6]['post_status'] = 'private';
    $GLOBALS['wpdb']->ids = array('6');
    $GLOBALS['pl_fail'] = array('get_by_ids' => $pl_how);
    expect('N26 a failed read stops the deploy: ' . $pl_how, strpos(skyphusion_ai_embed_remove_hidden(skyphusion_ai_embed_config()), 'could not remove hidden posts') !== false, true);
    expect('a failed read writes no place and no absent: ' . $pl_how, array(skyphusion_ai_embed_places_stored(6), skyphusion_ai_embed_pending_removals()[0]['absent']), array(array(), array()));
    expect('a failed read deletes nothing: ' . $pl_how, pl_sent('delete_by_ids'), array());
    $pl_public = pl_write(7, 1);
    skyphusion_ai_embed_hash_set(7, 'an-older-text');
    expect('a failed read blocks the store: ' . $pl_how, array(skyphusion_ai_embed_sync_post($pl_public)['state'], pl_sent('upsert'), skyphusion_ai_embed_places_stored(7)), array('blocked', array(), array()));
}
pl_fresh();
pl_legacy(6, 'b:skyphusion-ai');
$GLOBALS['cfais_posts_by_id'][6]['post_status'] = 'private';
$GLOBALS['wpdb']->ids = array('6');
expect('N26 a read that shows it is not here allows the deploy', skyphusion_ai_embed_remove_hidden(skyphusion_ai_embed_config()) . skyphusion_ai_embed_pending_refusal(), '');
pl_fresh();
pl_legacy(6);
$GLOBALS['cfais_posts_by_id'][6]['post_status'] = 'private';
$GLOBALS['wpdb']->ids = array('6');
expect('N26 a delete stops this deploy', strpos(skyphusion_ai_embed_remove_hidden(skyphusion_ai_embed_config()), 'the plugin removed them') !== false, true);
expect('N26 and the next check finds nothing', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_remove_hidden(skyphusion_ai_embed_config()), skyphusion_ai_embed_pending_refusal()), array(array(), '', ''));

// A bridge reply with no vector list is a failed read. An empty list is not.
expect('a bridge reply with no list gets no result', isset(skyphusion_ai_vectorize_bridge_envelope('getByIds', array('ok' => true))['result']), false);
expect('a bridge reply with an empty list keeps it', skyphusion_ai_vectorize_bridge_envelope('getByIds', array('ok' => true, 'vectors' => array()))['result'], array());

// N27: a store goes to the saved account and the current index, whatever the record says.
pl_fresh();
skyphusion_ai_embed_place_accepted(8, $pl_b, 'other-index', 1, 'old');
pl_store(8, 1);
expect('N27 the store goes to the current place', pl_sent('upsert'), array('POST a:skyphusion-ai upsert'));
expect('N27 the earlier place is kept', pl_places(8), array('a:skyphusion-ai:1', 'b:other-index:1'));

// N28 and SM-18: a delete is sent only for the account saved now, with a good index name.
pl_fresh();
pl_store(9, 1);
pl_account('b');
$GLOBALS['pl_log'] = array();
pl_hide(9);
skyphusion_ai_embed_retry_removals();
expect('N28 nothing is deleted for another account', pl_sent('delete_by_ids'), array());
$pl_open = skyphusion_ai_embed_unfinished();
expect('N28 and it is counted with that account', $pl_open['other'], array($pl_a => 1));
expect('N28 the screen names the account', strpos(pl_render(), $pl_a) !== false, true);
expect('N28 the command names the account', in_array('embed_unremoved_account=' . $pl_a . ':1', pl_cli('status'), true), true);
pl_account('a');
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_retry_removals();
expect('N28 one delete when that account is saved again', $GLOBALS['pl_log'], array('POST a:skyphusion-ai delete_by_ids'));
pl_fresh();
skyphusion_ai_embed_places_save(10, array(array('account' => $pl_a, 'index' => 'Bad Name', 'count' => 1, 'hash' => 'h', 'absent' => array())), array());
skyphusion_ai_embed_hash_set(10, 'h');
pl_write(10, 1);
pl_hide(10);
skyphusion_ai_embed_retry_removals();
expect('N28 a bad index name is never in a request', $GLOBALS['pl_log'], array('POST a:skyphusion-ai get_by_ids'));
expect('and the record is kept as place not known', array(pl_places(10), skyphusion_ai_embed_unfinished()['absent']), array(array(), 1));
$GLOBALS['pl_log'] = array();
expect('SM-18 a record that names another account sends no request', array(skyphusion_ai_embed_delete_ids(array('p10'), $pl_b, 'skyphusion-ai', 'token', 1), $GLOBALS['pl_log']), array('held', array()));
expect('SM-18 a bad index name sends no request', array(skyphusion_ai_embed_delete_ids(array('p10'), $pl_a, '../x', 'token', 1), $GLOBALS['pl_log']), array('held', array()));

// A row that fails the grammar is not a place, and a later save does not erase the trace of it.
pl_fresh();
update_post_meta(22, skyphusion_ai_embed_places_key(), array(
    array('account' => 'zzz', 'index' => 'skyphusion-ai', 'count' => 3, 'hash' => 'h'),
    array('account' => $pl_a, 'index' => '../x', 'count' => 2, 'hash' => 'h'),
    array('account' => $pl_b, 'index' => 'other-index', 'count' => 1, 'hash' => 'h'),
));
expect('bad rows become one place not known', pl_places(22), array(':' . ':3', 'b:other-index:1'));
skyphusion_ai_embed_hash_set(22, '');
expect('and the next save keeps it', array(count(get_post_meta(22, skyphusion_ai_embed_places_key(), true)), pl_places(22)), array(2, array(':' . ':3', 'b:other-index:1')));

// The command prints an account id or a fixed word.
pl_fresh();
pl_write(23, 1);
$GLOBALS['cfais_posts_by_id'][23]['post_status'] = 'private';
skyphusion_ai_embed_pending_write(23, "zzz\nembed_embedded=9", 'skyphusion-ai', 1);
$pl_lines = pl_cli('status');
expect('a bad account id is printed as a fixed word', array(in_array('embed_unremoved_account=invalid:1', $pl_lines, true), strpos(implode('|', $pl_lines), 'zzz')), array(true, false));

// The deploy check reads the place record, with or without a hash and a part count.
class Pl_Selecting_Db extends Cfais_Meta_Db
{
    private $keys = array();
    public $fails = false;
    public function prepare($query, ...$args)
    {
        $this->keys = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
        return parent::prepare($query, ...$args);
    }
    public function get_col($query)
    {
        if (strpos($query, 'FROM wp_options') !== false || strpos($query, 'SELECT p.ID FROM wp_posts') === 0) {
            return parent::get_col($query);
        }
        $found = array();
        if (preg_match("/ REGEXP '(.+)' ORDER BY post_id ASC LIMIT (\\d+)$/", $query, $page)) {
            $this->last_error = $this->fails ? 'the query failed' : '';
            foreach ($this->fails ? array() : $GLOBALS['cfais_embed_meta'] as $id => $meta) {
                if ($id > $this->keys[1] && isset($meta[$this->keys[0]]) && preg_match('/' . $page[1] . '/', serialize($meta[$this->keys[0]]))) {
                    $found[] = (string) $id;
                }
            }
            sort($found, SORT_NUMERIC);
            return array_slice($found, 0, (int) $page[2]);
        }
        foreach ($GLOBALS['cfais_embed_meta'] as $id => $meta) {
            if (array_intersect(array_keys($meta), $this->keys)) {
                $found[] = (string) $id;
            }
        }
        if (preg_match('/ORDER BY post_id (ASC|DESC) LIMIT (\d+)$/', $query, $order)) {
            'ASC' === $order[1] ? sort($found, SORT_NUMERIC) : rsort($found, SORT_NUMERIC);
            $found = array_slice($found, 0, (int) $order[2]);
        }
        return $found;
    }
}
function pl_only_places($id)
{
    expect('only the place record is left: ' . $id, array_keys($GLOBALS['cfais_embed_meta'][$id]), array('_skyphusion_ai_embed_places'));
    $GLOBALS['cfais_posts_by_id'][$id]['post_status'] = 'private';
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    expect('the deploy check removes it: ' . $id, array(strpos(skyphusion_ai_embed_remove_hidden(skyphusion_ai_embed_config()), 'the plugin removed them') !== false, pl_held('a:skyphusion-ai')), array(true, array()));
}
pl_fresh();
pl_legacy(24);
delete_post_meta(24, skyphusion_ai_embed_part_key());
skyphusion_ai_embed_resolve(array(24));
skyphusion_ai_embed_hash_set(24, '');
pl_only_places(24);
// The request ends after the place is written and before the hash and part count.
pl_fresh();
pl_write(25, 1);
$GLOBALS['pl_index']['a:skyphusion-ai']['p25'] = array('id' => 'p25');
skyphusion_ai_embed_place_accepted(25, $pl_a, 'skyphusion-ai', 1, 'h');
pl_only_places(25);

// The image sync selects on the place record too (issue #334).
pl_fresh();
$pl_posts = $GLOBALS['cfais_wp_posts'] ?? null;
pl_write(28, 1, 'A', array('post_status' => 'private'));
$pl_image = pl_write(29, 1, 'A', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 28));
$GLOBALS['pl_index']['a:skyphusion-ai']['p29'] = array('id' => 'p29');
skyphusion_ai_embed_place_accepted(29, $pl_a, 'skyphusion-ai', 1, 'h');
$GLOBALS['cfais_wp_posts'] = array($pl_image);
skyphusion_ai_embed_sync_images(array('ID' => 28));
expect('an image with only a place record is removed with its hidden parent', array(pl_held('a:skyphusion-ai'), pl_places(29)), array(array(), array()));
$GLOBALS['cfais_wp_posts'] = $pl_posts;

// A 0.9.1 record keeps its own text hash when another place gets newer text.
pl_fresh();
pl_legacy(26);
pl_saved('b');
expect('the newer text is stored in B', pl_store(26, 1, 'B'), 'embedded');
pl_saved('a');
$GLOBALS['pl_log'] = array();
expect('one save in A stores it there again', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][26])['state'], pl_sent('upsert')), array('embedded', array('POST a:skyphusion-ai upsert')));

// A move keeps the hash and count of the place that it copies.
pl_fresh();
pl_store(27, 3);
$pl_text = skyphusion_ai_embed_places_stored(27)[0];
pl_saved('b');
pl_store(27, 1, 'B');
pl_saved('a');
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][27]), $pl_created);
$pl_after = skyphusion_ai_embed_places_stored(27);
expect('the move keeps the count of the copied place', pl_places(27), array('a:new-index:3', 'a:skyphusion-ai:3', 'b:skyphusion-ai:1'));
expect('and its hash, at both ends', array($pl_after[0]['hash'], $pl_after[2]['hash']), array($pl_text['hash'], $pl_text['hash']));

// N29: each earlier place is kept, with its count, until its removal is done.
pl_fresh();
pl_store(11, 3);
pl_saved('b');
pl_store(11, 3);
pl_saved('a');
pl_store(11, 1, 'C');
expect('N29 both places are recorded with their counts', pl_places(11), array('a:skyphusion-ai:1', 'b:skyphusion-ai:3'));
pl_hide(11);
expect('N29 the saved account holds nothing of the post', pl_held('a:skyphusion-ai'), array());
expect('N29 the other account is kept and shown', array(count(pl_held('b:skyphusion-ai')), skyphusion_ai_embed_unfinished()['other']), array(3, array($pl_b => 1)));
pl_account('b');
skyphusion_ai_embed_retry_removals();
expect('N29 saving that account removes it', array(pl_held('b:skyphusion-ai'), skyphusion_ai_embed_pending_removals(), pl_places(11)), array(array(), array(), array()));

// N29: after a copy, a hidden post leaves both indexes.
pl_fresh();
pl_store(12, 2);
$pl_created = false;
$pl_moved = skyphusion_ai_embed_move_batch('copy-index', array($GLOBALS['cfais_posts_by_id'][12]), $pl_created);
expect('N29 the copy is recorded', array($pl_moved['state'], pl_places(12)), array('copied', array('a:copy-index:2', 'a:skyphusion-ai:2')));
pl_hide(12);
expect('N29 both indexes hold nothing of the post', array(pl_held('a:skyphusion-ai'), pl_held('a:copy-index')), array(array(), array()));

// The text of each place counts, not only the last text of the post.
pl_fresh();
pl_store(13, 1, 'A');
pl_account('b');
pl_store(13, 1, 'A');
pl_store(13, 1, 'B');
pl_account('a');
$GLOBALS['pl_log'] = array();
expect('a place with old text is not unchanged', skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][13])['state'], 'embedded');
expect('and it is stored again there', pl_sent('upsert'), array('POST a:skyphusion-ai upsert'));
pl_fresh();
pl_store(13, 1, 'A');
pl_account('b');
pl_store(13, 1, 'B');
pl_hide(13);
$GLOBALS['cfais_posts_by_id'][13]['post_status'] = 'publish';
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][13]);
pl_account('a');
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_retry_removals();
expect('a post that was private while another account was saved is stored again', pl_sent('upsert'), array('POST a:skyphusion-ai upsert'));
expect('and nothing waits', skyphusion_ai_embed_pending_removals(), array());

// A refused trim keeps the higher count until Cloudflare accepts the delete.
pl_fresh();
pl_store(14, 3);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
expect('a refused trim blocks', pl_store(14, 1, 'B'), 'blocked');
expect('a refused trim keeps the higher count', pl_places(14), array('a:skyphusion-ai:3'));
$GLOBALS['pl_fail'] = array();
pl_hide(14);
expect('a later removal names every passage', pl_held('a:skyphusion-ai'), array());

// A store whose reply is lost may be in the index. A later removal names every passage.
foreach (array('lost', 'lost-unreached') as $pl_how) {
    pl_fresh();
    $GLOBALS['pl_fail'] = array('upsert' => $pl_how);
    expect('a lost reply blocks: ' . $pl_how, array(pl_store(40, 2), pl_held('a:skyphusion-ai'), pl_places(40)), array('blocked', array('p40', 'p40-1'), array('a:skyphusion-ai:2')));
    $GLOBALS['pl_fail'] = array();
    pl_hide(40);
    expect('a lost first store is removed: ' . $pl_how, pl_held('a:skyphusion-ai'), array());
    expect('and nothing is left: ' . $pl_how, array(pl_places(40), skyphusion_ai_embed_failed(40)), array(array(), false));
}
pl_fresh();
pl_store(41, 2);
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
pl_store(41, 5, 'B');
$GLOBALS['pl_fail'] = array();
expect('a lost longer text raises the count', pl_places(41), array('a:skyphusion-ai:5'));
pl_hide(41);
expect('a lost longer text is removed', pl_held('a:skyphusion-ai'), array());
pl_fresh();
pl_store(42, 5);
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
pl_store(42, 2, 'B');
expect('a lost shorter text keeps the higher count', pl_places(42), array('a:skyphusion-ai:5'));
// The delete can lose its reply too.
pl_fresh();
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
pl_store(43, 5);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'lost');
expect('a lost delete reply blocks', pl_hide(43), 'blocked');
expect('and the place keeps its count', pl_places(43), array('a:skyphusion-ai:5'));
$GLOBALS['pl_fail'] = array();
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_retry_removals();
expect('and the retry finishes it', array(pl_sent('delete_by_ids'), pl_places(43)), array(array('POST a:skyphusion-ai delete_by_ids'), array()));
expect('a finished removal clears the failed mark', skyphusion_ai_embed_failed(43), false);
// The account or the index changes after a lost store.
pl_fresh();
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
pl_store(44, 2);
$GLOBALS['pl_fail'] = array();
pl_account('b');
pl_hide(44);
pl_account('a');
skyphusion_ai_embed_retry_removals();
expect('a lost store is removed after an account change', array(pl_held('a:skyphusion-ai'), pl_places(44)), array(array(), array()));
pl_fresh();
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
pl_store(45, 2);
$GLOBALS['pl_fail'] = array();
pl_index_name('new-index');
pl_hide(45);
expect('a lost store is removed after an index change', array(pl_held('a:skyphusion-ai'), pl_places(45)), array(array(), array()));
pl_fresh();
pl_store(46, 1, 'A');
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
pl_store(46, 1, 'B');
$GLOBALS['pl_fail'] = array();
expect('the old text is stored again after a lost store', pl_store(46, 1, 'A'), 'embedded');
pl_fresh();
pl_store(47, 3);
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
pl_store(47, 1, 'B');
expect('a refused store does not lower the count', pl_places(47), array('a:skyphusion-ai:3'));
// No record, no write.
pl_fresh();
$GLOBALS['cfais_meta_write_fails'] = skyphusion_ai_embed_places_key();
expect('a place that cannot be saved blocks the store', array(pl_store(48, 1), pl_sent('upsert')), array('blocked', array()));
unset($GLOBALS['cfais_meta_write_fails']);
pl_fresh();
pl_store(48, 1);
$GLOBALS['pl_log'] = array();
$GLOBALS['cfais_meta_write_fails'] = skyphusion_ai_embed_places_key();
$pl_created = true;
$pl_moved = skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][48]), $pl_created);
unset($GLOBALS['cfais_meta_write_fails']);
expect('a place that cannot be saved blocks the move', array($pl_moved['state'], pl_sent('upsert'), pl_held('a:new-index'), pl_places(48)), array('blocked', array(), array(), array('a:skyphusion-ai:1')));
// A move.
pl_fresh();
pl_store(49, 2);
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
$pl_created = true;
$pl_moved = skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][49]), $pl_created);
expect('a lost move records the target', array($pl_moved['state'], pl_places(49)), array('blocked', array('a:new-index:2', 'a:skyphusion-ai:2')));
$GLOBALS['pl_fail'] = array();
pl_hide(49);
expect('a lost move is removed from both indexes', array(pl_held('a:skyphusion-ai'), pl_held('a:new-index')), array(array(), array()));
pl_fresh();
pl_store(50, 1);
putenv('CLOUDFLARE_API_KEY=' . $pl_a . ':' . skyphusion_ai_bridge_token());
expect('a move through the bridge is blocked at the start', skyphusion_ai_embed_move_check('new-index')['state'], 'blocked');
pl_account('a');

// A failed store with no place record, as an earlier version left it.
function pl_flag_only($id, $parts, $extra = array())
{
    $post = pl_write($id, $parts, 'A', $extra);
    for ($i = 0; $i < $parts; $i++) {
        $key = 'p' . $id . (0 === $i ? '' : '-' . $i);
        $GLOBALS['pl_index']['a:skyphusion-ai'][$key] = array('id' => $key);
    }
    skyphusion_ai_embed_fail_set($id, true);
    return $post;
}
pl_fresh();
pl_flag_only(51, 3);
pl_hide(51);
expect('a failed store with no place is removed when the post is hidden', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_failed(51)), array(array(), false));
pl_fresh();
pl_flag_only(52, 2);
$GLOBALS['cfais_posts_by_id'][52]['post_status'] = 'private';
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
expect('the deploy check lists a failed store', array(strpos(skyphusion_ai_embed_remove_hidden(skyphusion_ai_embed_config()), 'the plugin removed them') !== false, pl_held('a:skyphusion-ai')), array(true, array()));
pl_fresh();
pl_flag_only(53, 2);
$GLOBALS['cfais_posts_by_id'][53]['post_status'] = 'private';
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][53]);
skyphusion_ai_embed_reconcile(array($GLOBALS["cfais_posts_by_id"][53]));
expect('reconcile removes a failed store of a hidden post', pl_held('a:skyphusion-ai'), array());
pl_fresh();
pl_flag_only(54, 2);
$GLOBALS['cfais_posts_by_id'][54]['post_status'] = 'private';
putenv('CLOUDFLARE_API_KEY');
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][54]);
$pl_wait = skyphusion_ai_embed_pending_removals();
expect('with no token a failed store waits with its count', array(count($pl_wait), $pl_wait[0]['count'] ?? 0), array(1, 2));
pl_account('a');
pl_fresh();
pl_write(55, 1, 'A', array('post_status' => 'private'));
$pl_image = pl_flag_only(56, 1, array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 55));
$GLOBALS['cfais_wp_posts'] = array($pl_image);
skyphusion_ai_embed_sync_images(array('ID' => 55));
expect('a failed image store is removed with its hidden parent', pl_held('a:skyphusion-ai'), array());
$GLOBALS['cfais_wp_posts'] = $pl_posts;
pl_fresh();
pl_flag_only(57, 1);
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][57]);
skyphusion_ai_embed_rebuild_start();
expect('a rebuild keeps the trace of a failed store', skyphusion_ai_embed_failed(57), true);

// A post that is hidden while its store is on the way is removed after the reply.
function pl_hidden_during($id)
{
    $GLOBALS['pl_during'] = array('posts:' . $id => static function () use ($id) {
        $GLOBALS['cfais_posts_by_id'][$id]['post_status'] = 'private';
    });
}
pl_fresh();
pl_hidden_during(60);
expect('a post hidden during the store is removed', array(pl_store(60, 2), pl_held('a:skyphusion-ai'), pl_places(60)), array('removed', array(), array()));
expect('the settings are read again too', in_array('options:skyphusion_ai_worker', $GLOBALS['pl_cleared'], true) && in_array('options:' . skyphusion_ai_embed_option_name(), $GLOBALS['pl_cleared'], true), true);
skyphusion_ai_embed_retry_removals();
expect('and no removal waits after one more delete', array(skyphusion_ai_embed_pending_removals(), count(pl_sent('delete_by_ids'))), array(array(), 2));
pl_fresh();
pl_hidden_during(61);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
expect('a refused delete after the store blocks', array(pl_store(61, 2), pl_places(61), count(skyphusion_ai_embed_pending_removals())), array('blocked', array('a:skyphusion-ai:2'), 1));
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_retry_removals();
expect('and the retry removes it', array(pl_held('a:skyphusion-ai'), pl_places(61)), array(array(), array()));
pl_fresh();
$GLOBALS['pl_during'] = array('posts:62' => static function () {
    unset($GLOBALS['cfais_posts_by_id'][62]);
});
expect('a post deleted during the store is removed', array(pl_store(62, 1), pl_held('a:skyphusion-ai')), array('removed', array()));
pl_fresh();
update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), array('images' => 1)), false);
pl_write(63, 1);
$GLOBALS['pl_during'] = array('posts:63' => static function () {
    $GLOBALS['cfais_inherited'][64] = 'private';
});
expect('an image whose parent is hidden during the store is removed', array(pl_store(64, 1, 'A', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 63)), count(pl_sent('upsert')), pl_held('a:skyphusion-ai')), array('removed', 1, array()));
unset($GLOBALS['cfais_inherited']);
// No reply: the store can arrive after the delete, so one more removal waits.
pl_fresh();
pl_hidden_during(65);
$GLOBALS['pl_fail'] = array('upsert' => 'lost-unreached');
expect('a store with no reply for a hidden post blocks', array(pl_store(65, 2), pl_held('a:skyphusion-ai')), array('blocked', array()));
expect('and keeps one more removal', array_column(skyphusion_ai_embed_pending_removals(), 'count'), array(2));
$GLOBALS['pl_fail'] = array();
$GLOBALS['pl_index']['a:skyphusion-ai']['p65'] = array('id' => 'p65');
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_retry_removals();
expect('which deletes what arrived late', array(pl_held('a:skyphusion-ai'), pl_sent('delete_by_ids'), skyphusion_ai_embed_pending_removals()), array(array(), array('POST a:skyphusion-ai delete_by_ids'), array()));
pl_fresh();
pl_hidden_during(66);
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
pl_store(66, 1);
skyphusion_ai_embed_retry_removals();
expect('a store with a reply keeps no removal after one more delete', array(skyphusion_ai_embed_pending_removals(), count(pl_sent('delete_by_ids'))), array(array(), 2));
// A move.
pl_fresh();
pl_store(67, 2);
pl_hidden_during(67);
$pl_created = true;
$pl_moved = skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][67]), $pl_created);
expect('a post hidden during a move leaves both indexes', array(pl_held('a:skyphusion-ai'), pl_held('a:new-index'), pl_places(67)), array(array(), array(), array()));
pl_fresh();
pl_store(68, 2);
pl_hidden_during(68);
$GLOBALS['pl_fail'] = array('upsert' => 'lost-unreached');
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][68]), $pl_created);
$GLOBALS['pl_fail'] = array();
$GLOBALS['pl_index']['a:new-index']['p68'] = array('id' => 'p68');
skyphusion_ai_embed_retry_removals();
expect('a move with no reply is deleted again in the target', array(pl_held('a:new-index'), skyphusion_ai_embed_pending_removals()), array(array(), array()));
// The same when only the target is taken back.
pl_fresh();
update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name()), array('statuses' => array('publish', 'private'))), false);
pl_store(70, 1);
$GLOBALS['pl_worker'] = pl_worker_reply('https://other.example', array('new-index'));
unset($GLOBALS['skyphusion_ai_embed_private_rule']);
$GLOBALS['pl_during'] = array('posts:70' => static function () {
    $GLOBALS['cfais_posts_by_id'][70]['post_status'] = 'private';
});
$GLOBALS['pl_fail'] = array('upsert' => 'lost-unreached');
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][70]), $pl_created);
$GLOBALS['pl_fail'] = array();
$GLOBALS['pl_index']['a:new-index']['p70'] = array('id' => 'p70');
skyphusion_ai_embed_retry_removals();
// The store of the move can be open, so the removal stays for one more delete (issue 408).
expect('408 the removal of that target stays once more', count(skyphusion_ai_embed_pending_removals()), 1);
skyphusion_ai_embed_retry_removals();
expect('N19 a target with no reply is deleted again', array(pl_held('a:new-index'), pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals()), array(array(), array('p70'), array()));
// A delete that Cloudflare rate limits leaves the entry.
pl_fresh();
pl_store(69, 2);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
$GLOBALS['cfais_status'] = 429;
expect('a rate limited delete keeps the removal and the place', array(pl_hide(69), count(skyphusion_ai_embed_pending_removals()), pl_places(69), pl_held('a:skyphusion-ai')), array('blocked', 1, array('a:skyphusion-ai:2'), array('p69', 'p69-1')));
$GLOBALS['pl_fail'] = array();
$GLOBALS['cfais_status'] = 200;
skyphusion_ai_embed_retry_removals();
expect('and the retry removes it after the limit', array(pl_held('a:skyphusion-ai'), pl_places(69), count(skyphusion_ai_embed_pending_removals())), array(array(), array(), 0));
expect('one delete that worked is enough', count(pl_sent('delete_by_ids')), 2);
// The number of tries that fail does not change this.
pl_fresh();
pl_store(70, 2);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
pl_hide(70);
skyphusion_ai_embed_retry_removals();
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'notready');
skyphusion_ai_embed_retry_removals();
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_retry_removals();
expect('one delete that worked is enough after three that failed', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals(), count(pl_sent('delete_by_ids'))), array(array(), array(), 4));
// Each run sends at most 20 removals.
pl_fresh();
$pl_ids = range(1301, 1325);
foreach ($pl_ids as $pl_id) {
    pl_store($pl_id, 1);
}
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
array_map('pl_hide', $pl_ids);
$GLOBALS['pl_fail'] = array();
$GLOBALS['pl_log'] = array();
$pl_left = array(count(skyphusion_ai_embed_pending_removals()));
foreach (array(1, 2) as $pl_run) {
    skyphusion_ai_embed_retry_removals();
    $pl_left[] = count(skyphusion_ai_embed_pending_removals());
}
expect('25 removals that failed end in two runs, with one delete each', array($pl_left, count(pl_sent('delete_by_ids')), pl_held('a:skyphusion-ai')), array(array(25, 5, 0), 25, array()));

// A private post is stored only when no assistant Worker can read this index.
function pl_private_on()
{
    update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), array('statuses' => array('publish', 'private'))), false);
}
function pl_private($id, $extra = array())
{
    return pl_store($id, 1, 'A', array_merge(array('post_status' => 'private'), $extra));
}
/** Answer the next settings read this way, with this HTTP status. */
function pl_answers($body, $status = 200)
{
    $GLOBALS['pl_worker'] = $body;
    $GLOBALS['pl_worker_status'] = $status;
    unset($GLOBALS['skyphusion_ai_embed_private_rule']);
}
$pl_here = skyphusion_ai_worker_site_url();
$pl_no_script = '{"success":false,"errors":[{"code":10007,"message":"This Worker does not exist on your account."}]}';
$pl_no_permission = '{"success":false,"errors":[{"message":"Authentication error"}]}';
$pl_refusals = array(
    'this site reads this index' => array(pl_worker_reply($pl_here, array('skyphusion-ai')), 200),
    'this site, another index name' => array(pl_worker_reply($pl_here, array('their-index')), 200),
    'another site, the same index' => array(pl_worker_reply('https://other.example', array('skyphusion-ai')), 200),
    'no Vectorize binding' => array(pl_worker_reply('https://other.example', array()), 200),
    'two Vectorize bindings' => array(pl_worker_reply('https://other.example', array('their-index', 'more')), 200),
    'an empty index name' => array(pl_worker_reply('https://other.example', array('')), 200),
    'no site address' => array('{"success":true,"result":{"bindings":[{"name":"VECTORIZE","type":"vectorize","index_name":"their-index"}]}}', 200),
    '403 with no code' => array($pl_no_permission, 403),
    '404 with no code' => array($pl_no_permission, 404),
    'no reply body' => array('<html>', 200),
);
foreach ($pl_refusals as $pl_how => $pl_reply) {
    pl_fresh();
    pl_private_on();
    pl_answers($pl_reply[0], $pl_reply[1]);
    $pl_post = pl_write(80, 1, 'A', array('post_status' => 'private'));
    expect('a private post is not stored: ' . $pl_how, array(skyphusion_ai_embed_sync_post($pl_post), $GLOBALS['pl_log']), array(array('state' => 'blocked', 'held' => true), array('GET worker')));
}
pl_fresh();
pl_private_on();
pl_answers($pl_no_script, 404);
expect('with no script on the account a private post is stored', array(pl_private(81), pl_held('a:skyphusion-ai')), array('embedded', array('p81')));
pl_fresh();
pl_private_on();
expect('the script of another site with its own index allows it', pl_private(82), 'embedded');
pl_fresh();
pl_private_on();
$GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => '');
expect('this site with a Worker record stores no private post and asks nothing', array(pl_private(83), $GLOBALS['pl_log']), array('blocked', array()));
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
pl_fresh();
pl_private_on();
putenv('CLOUDFLARE_API_KEY=' . $pl_a . ':' . skyphusion_ai_bridge_token());
expect('a public post goes through the bridge stand-in token', pl_store(112, 1), 'embedded');
$GLOBALS['pl_log'] = array();
$pl_post = pl_write(113, 1, 'A', array('post_status' => 'private'));
expect('and a private post then sends nothing', array(skyphusion_ai_embed_sync_post($pl_post)['state'], $GLOBALS['pl_log']), array('blocked', array()));
pl_account('a');
pl_fresh();
pl_private_on();
pl_answers(pl_worker_reply($pl_here, array('skyphusion-ai')));
expect('a public post is stored with no settings read', array(pl_store(84, 1), pl_sent('worker')), array('embedded', array()));
pl_fresh();
pl_private_on();
pl_private(85);
$GLOBALS['pl_log'] = array();
pl_answers(pl_worker_reply($pl_here, array('skyphusion-ai')));
expect('an unchanged private post is removed when a Worker reads the index', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][85])['state'], pl_held('a:skyphusion-ai'), pl_places(85)), array('removed', array(), array()));
pl_fresh();
pl_private_on();
pl_private(86);
pl_private(87);
expect('one read for a run', count(pl_sent('worker')), 1);
$GLOBALS['skyphusion_ai_embed_private_rule']['at'] -= 30;
pl_private(88);
expect('an answer 30 seconds old is read again', count(pl_sent('worker')), 2);
// Public to private while the store is on the way.
pl_fresh();
pl_private_on();
pl_answers(pl_worker_reply($pl_here, array('skyphusion-ai')));
pl_hidden_during(89);
expect('a post made private during the store is removed when a Worker is live', array(pl_store(89, 1), pl_held('a:skyphusion-ai'), pl_places(89)), array('removed', array(), array()));
// A pending removal of a private post does not wait for a store that the rule refuses.
pl_fresh();
pl_private_on();
pl_private(90);
skyphusion_ai_embed_pending_write(90, $pl_a, 'skyphusion-ai', 1);
pl_answers(pl_worker_reply($pl_here, array('skyphusion-ai')));
skyphusion_ai_embed_retry_removals();
expect('a waiting removal of a private post is sent when a Worker is live', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals()), array(array(), array()));
pl_fresh();
pl_private_on();
pl_private(91);
skyphusion_ai_embed_pending_write(91, $pl_a, 'skyphusion-ai', 1);
pl_answers($pl_no_permission, 403);
skyphusion_ai_embed_retry_removals();
expect('and it is removed when the check is not possible', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals()), array(array(), array()));
// A move copies a private post only when the rule allows it.
pl_fresh();
pl_private_on();
pl_private(92);
pl_store(93, 1);
pl_answers($pl_no_permission, 403);
$pl_created = true;
$pl_moved = skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][92], $GLOBALS['cfais_posts_by_id'][93]), $pl_created);
expect('a move leaves a private post out and keeps it', array($pl_moved['state'], $pl_moved['skipped'], pl_held('a:new-index'), pl_held('a:skyphusion-ai')), array('copied', 1, array('p93'), array('p92', 'p93')));
pl_fresh();
pl_private_on();
pl_private(100);
pl_answers(pl_worker_reply('https://other.example', array('new-index')));
$pl_created = true;
$pl_moved = skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][100]), $pl_created);
expect('a move to the index that another Worker reads leaves the private post out', array($pl_moved['skipped'], pl_held('a:new-index')), array(1, array()));
// Issue #355 (N19): when only the target may not hold the post, only the target is emptied.
pl_fresh();
pl_private_on();
pl_store(101, 1);
$pl_hash = skyphusion_ai_embed_places_stored(101)[0]['hash'];
pl_answers(pl_worker_reply('https://other.example', array('new-index')));
pl_hidden_during(101);
$GLOBALS['pl_log'] = array();
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][101]), $pl_created);
expect('a post made private during that move leaves the target', pl_held('a:new-index'), array());
expect('N19 and it stays in the current index', array(pl_held('a:skyphusion-ai'), pl_sent('delete_by_ids'), pl_places(101)), array(array('p101'), array('POST a:new-index delete_by_ids'), array('a:skyphusion-ai:1')));
expect('N19 the record of the current place does not change', array(skyphusion_ai_embed_places_stored(101)[0]['hash'], skyphusion_ai_embed_hash_get(101)), array($pl_hash, $pl_hash));
// A delete of the target that does not pass waits, and the current index keeps the post.
pl_fresh();
pl_private_on();
pl_store(102, 1);
pl_answers(pl_worker_reply('https://other.example', array('new-index')));
pl_hidden_during(102);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][102]), $pl_created);
$GLOBALS['pl_fail'] = array();
$pl_rows = skyphusion_ai_embed_pending_removals();
expect('N19 a refused delete of the target waits for the target only', array(count($pl_rows), $pl_rows[0]['index'] ?? '', pl_places(102)), array(1, 'new-index', array('a:new-index:1', 'a:skyphusion-ai:1')));
skyphusion_ai_embed_retry_removals();
// The store of the move can be open, so the removal stays for one more delete (issue 408).
expect('408 the removal of that target stays once more', count(skyphusion_ai_embed_pending_removals()), 1);
skyphusion_ai_embed_retry_removals();
expect('N19 and the retry empties the target', array(pl_held('a:new-index'), pl_held('a:skyphusion-ai'), pl_places(102), skyphusion_ai_embed_pending_removals()), array(array(), array('p102'), array('a:skyphusion-ai:1'), array()));
// With a current index that the plugin cannot check, the post leaves each place.
pl_fresh();
pl_private_on();
pl_store(103, 1);
pl_answers($pl_no_permission, 403);
pl_hidden_during(103);
$GLOBALS['pl_log'] = array();
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][103]), $pl_created);
expect('N19 a current index that cannot be checked is emptied too', array(pl_held('a:new-index'), pl_held('a:skyphusion-ai'), count(pl_sent('delete_by_ids'))), array(array(), array(), 2));
// A refused private post does not stop the run for the public post after it.
pl_fresh();
pl_private_on();
pl_answers($pl_no_permission, 403);
pl_flag_only(110, 1, array('post_status' => 'private'));
pl_flag_only(111, 1, array());
$pl_run = skyphusion_ai_embed_retry(array($GLOBALS['cfais_posts_by_id'][110], $GLOBALS['cfais_posts_by_id'][111]));
expect('the run stores the public post after a refused private post', array($pl_run['retried'], count(pl_sent('upsert'))), array(1, 1));
// The daily check.
function pl_daily($reply, $status = 200)
{
    $GLOBALS['pl_log'] = array();
    pl_answers($reply, $status);
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    skyphusion_ai_embed_hidden_event();
}
pl_fresh();
pl_private_on();
pl_store(94, 1);
pl_daily(pl_worker_reply($pl_here, array('skyphusion-ai')));
expect('with no private post in the index the daily check sends nothing', $GLOBALS['pl_log'], array());
foreach (array('this site' => pl_worker_reply($pl_here, array('skyphusion-ai')), 'another site, the same index' => pl_worker_reply('https://other.example', array('skyphusion-ai'))) as $pl_how => $pl_reply) {
    pl_fresh();
    pl_private_on();
    pl_private(95);
    pl_daily($pl_reply);
    expect('the daily check removes private posts: ' . $pl_how, array(pl_held('a:skyphusion-ai'), pl_places(95)), array(array(), array()));
}
foreach (array('another index' => array(pl_worker_reply('https://other.example', array('their-index')), 200), 'no script' => array($pl_no_script, 404), 'no permission' => array($pl_no_permission, 403)) as $pl_how => $pl_reply) {
    pl_fresh();
    pl_private_on();
    pl_private(96);
    pl_daily($pl_reply[0], $pl_reply[1]);
    expect('the daily check removes nothing: ' . $pl_how, array(pl_held('a:skyphusion-ai'), pl_sent('delete_by_ids')), array(array('p96'), array()));
}
// One refused post does not block the others for ever.
pl_fresh();
pl_private_on();
pl_private(97);
pl_private(98);
pl_answers(pl_worker_reply($pl_here, array('skyphusion-ai')));
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
$GLOBALS['pl_refuse_id'] = 'p97';
skyphusion_ai_embed_hidden_event();
skyphusion_ai_embed_hidden_event();
expect('a refused post waits and the next one is removed', pl_held('a:skyphusion-ai'), array('p97'));
unset($GLOBALS['pl_refuse_id']);
// The screen and the command say why.
pl_fresh();
pl_private_on();
pl_private(99);
$pl_screen = static function () {
    ob_start();
    skyphusion_ai_embed_render_private();
    return (string) ob_get_clean();
};
expect('nothing is said when private posts are stored', array($pl_screen(), preg_grep('/^embed_private/', pl_cli('status'))), array('', array()));
pl_answers(pl_worker_reply($pl_here, array('skyphusion-ai')));
expect('the screen says that a Worker is live', strpos($pl_screen(), 'assistant Worker is live') !== false, true);
expect('the command says it', in_array('embed_private=not_stored_worker', pl_cli('status'), true), true);
pl_answers($pl_no_permission, 403);
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
$pl_text = $pl_screen();
expect('the screen says that it cannot check, with the count', array(strpos($pl_text, 'cannot check') !== false, strpos($pl_text, 'still in the index: 1.') !== false), array(true, true));
unset($GLOBALS['skyphusion_ai_embed_private_rule']);
$pl_lines = pl_cli('status');
expect('the command says it with the count', array(in_array('embed_private=not_stored_unchecked', $pl_lines, true), in_array('embed_private_in_index=1', $pl_lines, true)), array(true, true));
// The daily event is scheduled once, and each way of stopping the plugin clears it.
pl_fresh();
unset($GLOBALS['step_cron'][skyphusion_ai_embed_hidden_hook()]);
skyphusion_ai_embed_hidden_ensure();
expect('the daily check is scheduled', isset($GLOBALS['step_cron'][skyphusion_ai_embed_hidden_hook()]), true);
foreach (array('skyphusion-ai.php' => 'skyphusion_ai_embed_hidden_hook() )', 'uninstall.php' => "'skyphusion_ai_embed_hidden_event' )", 'includes/reset.php' => "'skyphusion_ai_embed_hidden_event' )") as $pl_file => $pl_name) {
    expect('the daily check is cleared in ' . $pl_file, strpos((string) file_get_contents(dirname(__DIR__) . '/' . $pl_file), 'wp_clear_scheduled_hook( ' . $pl_name) !== false, true);
}

// N30: the records are protected meta.
foreach (array('skyphusion_ai_embed_hash', 'skyphusion_ai_embed_parts', 'skyphusion_ai_embed_failed', '_skyphusion_ai_embed_places') as $pl_key) {
    expect('N30 protected: ' . $pl_key, skyphusion_ai_embed_protected_meta(false, $pl_key, 'post'), true);
}
expect('N30 other keys are not changed', array(skyphusion_ai_embed_protected_meta(false, 'color', 'post'), skyphusion_ai_embed_protected_meta(true, 'color', 'post'), skyphusion_ai_embed_protected_meta(false, 'skyphusion_ai_embed_hash', 'user')), array(false, true, false));

// N31: a removal that did not finish is shown until it is done. Nothing else deletes it.
pl_fresh();
pl_store(15, 1);
$GLOBALS['cfais_posts_by_id'][15]['post_status'] = 'private';
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
skyphusion_ai_embed_on_delete(15);
unset($GLOBALS['cfais_posts_by_id'][15], $GLOBALS['cfais_embed_meta'][15]);
expect('N31 the screen counts it', strpos(pl_render(), 'wait for removal from the index: 1.') !== false, true);
expect('N31 the command counts it', in_array('embed_unremoved_here=1', pl_cli('status'), true), true);
pl_account('b');
skyphusion_ai_embed_rebuild_start(25);
pl_index_name('other-index');
skyphusion_ai_reset_clear();
embed_ready();
pl_account('a');
expect('N31 an account change, an index change, a rebuild and a reset keep it', array(count(skyphusion_ai_embed_pending_removals()), pl_held('a:skyphusion-ai')), array(1, array('p15')));
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_retry_removals();
expect('N31 it ends when the delete is accepted', array(skyphusion_ai_embed_pending_removals(), pl_held('a:skyphusion-ai')), array(array(), array()));

// N32: deleting an index finishes the records of that account and index only.
pl_fresh();
pl_store(16, 1);
pl_index_name('other-index');
pl_store(17, 1);
pl_index_name('skyphusion-ai');
pl_legacy(18);
$GLOBALS['wpdb']->ids = array('16', '17');
pl_aged();
expect('N32 the index is deleted', skyphusion_ai_embed_delete_index(true)['state'], 'deleted');
expect('N32 its records are finished', array(pl_places(16), skyphusion_ai_embed_hash_get(16)), array(array(), ''));
expect('N32 the other index and the unknown record stay', array(pl_places(17), pl_places(18)), array(array('a:other-index:1'), array(':' . ':1')));

// N33: a reset keeps the place, the hash and the part count.
pl_fresh();
pl_index_name('other-index');
pl_store(19, 1);
skyphusion_ai_reset_clear();
embed_ready();
expect('N33 the reset keeps all three', count(array_intersect(array('skyphusion_ai_embed_hash', 'skyphusion_ai_embed_parts', '_skyphusion_ai_embed_places'), skyphusion_ai_reset_kept_meta_keys())), 3);
$GLOBALS['pl_log'] = array();
pl_hide(19);
expect('N33 a removal after a reset goes to the recorded index', pl_sent('delete_by_ids'), array('POST a:other-index delete_by_ids'));

// Issue #318: the run stops early on an error code. It reads no message text.
$pl_sentence = 'The site could not reach Cloudflare.';
$pl_strings = $GLOBALS['cfai_stock_test_strings'];
foreach (array('as written' => $pl_sentence, 'translated' => 'Other words.') as $pl_case => $pl_words) {
    pl_fresh();
    $GLOBALS['cfai_stock_test_strings'][$pl_sentence] = $pl_words;
    $GLOBALS['cfais_transport_error'] = true;
    $pl_result = skyphusion_ai_embed_sync_post(pl_write(20, 1));
    $GLOBALS['cfais_transport_error'] = false;
    expect('no reply stops the run: ' . $pl_case, array($pl_result['state'], !empty($pl_result['unreached'])), array('blocked', true));
}
$GLOBALS['cfai_stock_test_strings'] = $pl_strings;
foreach (array('the same sentence' => $pl_sentence, 'another sentence' => 'No.') as $pl_case => $pl_words) {
    pl_fresh();
    $GLOBALS['cfais_status'] = 500;
    $GLOBALS['cfais_body_from_request'] = static function () use ($pl_words) {
        return json_encode(array('errors' => array(array('message' => $pl_words))));
    };
    embed_proven();
    $pl_result = skyphusion_ai_embed_sync_post(pl_write(21, 1));
    expect('a refusal does not stop the run: ' . $pl_case, array($pl_result['state'], !empty($pl_result['unreached'])), array('blocked', false));
}
$GLOBALS['cfais_status'] = 200;
expect('the code decides, with any text', array(
    skyphusion_ai_embed_unreached(new WP_Error('cloudflare_ai_embeddings_unreached', 'Other words.')),
    skyphusion_ai_embed_unreached(new WP_Error('cloudflare_ai_embeddings', $pl_sentence)),
), array(true, false));
$pl_compared = array();
foreach (glob(dirname(__DIR__) . '/includes/embed*.php') as $pl_file) {
    if (preg_match('/[!=]==?[^;{]*get_error_message\(|get_error_message\(\)\s*[!=]=/', (string) file_get_contents($pl_file))) {
        $pl_compared[] = basename($pl_file);
    }
}
expect('no embed file compares a message', $pl_compared, array());

// A removal that was owed is done also when the private check is not possible.
pl_fresh();
pl_store(120, 1);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
pl_hide(120);
$GLOBALS['pl_fail'] = array();
// The text changed since it was stored, so a store would be needed and is refused.
pl_write(120, 1, 'B', array('post_status' => 'private'));
pl_private_on();
pl_answers($pl_no_permission, 403);
$GLOBALS['pl_log'] = array();
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_on_step_event();
expect('with no possible check the owed delete is sent', array(count(pl_sent('delete_by_ids')), pl_held('a:skyphusion-ai'), pl_sent('upsert')), array(1, array(), array()));
$GLOBALS['step_cron'] = array();
// A check of the index queues its own event.
delete_option('skyphusion_ai_embed_check');
skyphusion_ai_embed_on_step_event();
expect('the waiting removal ends after one more delete and no event is queued', array(skyphusion_ai_embed_pending_removals(), isset($GLOBALS['step_cron'][skyphusion_ai_embed_step_hook()]), isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()])), array(array(), false, false));

// The writers and the readers on one path: a stored entry holds the site key,
// its place is recorded before the reply, and a copy keeps the key it had.
$GLOBALS['cfais_options']['home'] = 'https://shop.example';
function pl_sites($place)
{
    $out = array();
    foreach ($GLOBALS['pl_index'][$place] ?? array() as $id => $row) {
        $out[$id] = $row['metadata']['site'] ?? '';
    }
    ksort($out);
    return $out;
}

pl_fresh();
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
pl_store(101, 2);
expect('a store with a lost reply holds the site key and its place is recorded', array(array_values(array_unique(pl_sites('a:skyphusion-ai'))), count(pl_sites('a:skyphusion-ai')), pl_places(101)), array(array('shop.example'), 2, array('a:skyphusion-ai:2')));

pl_fresh();
pl_store(101, 1);
pl_store(105, 1);
pl_store(201, 1);
// Another site with this index name wrote its own entry under the id of post 105.
$GLOBALS['pl_index']['a:skyphusion-ai']['p105']['metadata'] = array('post_id' => '105', 'title' => 'Theirs', 'site' => 'other.example', 'url' => 'https://other.example/theirs', 'sku' => 'THEIRS');
$pl_created = true;
$pl_moved = skyphusion_ai_embed_move_batch('new-index', array_values($GLOBALS['cfais_posts_by_id']), $pl_created);
expect('a move keeps the site key of each entry that it copies', array($pl_moved['state'], pl_sites('a:new-index')), array('copied', array('p101' => 'shop.example', 'p201' => 'shop.example')));
expect('a move does not copy a foreign entry and counts its post', array($pl_moved['moved'], $pl_moved['skipped'], pl_held('a:new-index')), array(2, 1, array('p101', 'p201')));
expect('and writes no target place for it', pl_places(105), array('a:skyphusion-ai:1'));
pl_index_name('new-index');
expect('the next run stores the own post in the target', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][105])['state'], pl_sites('a:new-index')['p105'] ?? ''), array('embedded', 'shop.example'));

// A post with one foreign passage is left out whole.
pl_index_name('skyphusion-ai');
pl_fresh();
pl_store(103, 2);
$GLOBALS['pl_index']['a:skyphusion-ai']['p103-1']['metadata'] = array('post_id' => '103', 'site' => 'other.example', 'url' => 'https://other.example/theirs');
$pl_created = true;
$pl_moved = skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][103]), $pl_created);
expect('a move leaves out every passage of a post with a foreign one', array($pl_moved['state'], $pl_moved['moved'], $pl_moved['skipped'], pl_held('a:new-index'), pl_places(103), pl_sent('upsert')), array('copied', 0, 1, array(), array('a:skyphusion-ai:2'), array('POST a:skyphusion-ai upsert')));

// A foreign entry that is already in the index the site reads.
pl_fresh();
pl_store(101, 1);
pl_store(105, 1);
pl_store(201, 1);
$GLOBALS['pl_index']['a:new-index'] = $GLOBALS['pl_index']['a:skyphusion-ai'];
$GLOBALS['pl_index']['a:new-index']['p105']['metadata'] = array('post_id' => '105', 'title' => 'Theirs', 'site' => 'other.example', 'url' => 'https://other.example/theirs', 'sku' => 'THEIRS');
pl_index_name('new-index');
$pl_matches = array();
foreach (array('p105' => 0.9, 'p201' => 0.5) as $pl_id => $pl_score) {
    $pl_matches[] = array('id' => $pl_id, 'score' => $pl_score, 'metadata' => $GLOBALS['pl_index']['a:new-index'][$pl_id]['metadata'] ?? array());
}
$pl_matches = json_encode(array('success' => true, 'result' => array('matches' => $pl_matches)));
unset($GLOBALS['cfais_body_from_request']);
$pl_vector = '{"result":{"data":[[0.25,0.5]]}}';
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array($pl_vector, $pl_vector, $pl_matches);
expect('search drops a foreign entry that is in the index', array_column(skyphusion_ai_embed_search('q', 5), 'post_id'), array(201));
$GLOBALS['cfais_bodies'] = array(json_encode(array('success' => true, 'result' => array($GLOBALS['pl_index']['a:new-index']['p101'] ?? array()))), $pl_matches);
expect('related posts drop a foreign entry that is in the index', array_column(skyphusion_ai_related_rows($GLOBALS['cfais_posts_by_id'][101]), 'post_id'), array(201));
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];

// A removal that waits for account a is tried again after a is saved again.
function pl_waiting()
{
    pl_fresh();
    pl_store(301, 1);
    pl_account('b');
    $GLOBALS['cfais_posts_by_id'][301]['post_status'] = 'draft';
    skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][301]);
    skyphusion_ai_embed_on_step_event();
    $GLOBALS['step_cron'] = array();
    pl_account('a');
    $GLOBALS['pl_log'] = array();
}
pl_waiting();
expect('the removal waits', array(pl_held('a:skyphusion-ai'), strpos(pl_render(), 'wait for removal') !== false), array(array('p301'), true));
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
skyphusion_ai_embed_hidden_event();
expect('the daily check sends a waiting removal', array(pl_held('a:skyphusion-ai'), pl_render()), array(array(), ''));
pl_waiting();
skyphusion_ai_embed_removal_ensure();
expect('a waiting removal queues the removal event', isset($GLOBALS['step_cron']['skyphusion_ai_embed_removal_event']), true);
pl_waiting();
skyphusion_ai_embed_on_index_saved(array('index' => 'other-name'), array('index' => 'skyphusion-ai'));
expect('a saved index name queues a waiting removal', isset($GLOBALS['step_cron']['skyphusion_ai_embed_removal_event']), true);
foreach (array('run', 'rebuild', 'reconcile', 'retry') as $pl_command) {
    pl_waiting();
    pl_cli($pl_command);
    expect('cli ' . $pl_command . ' sends a waiting removal', pl_held('a:skyphusion-ai'), array());
}
pl_waiting();
skyphusion_ai_embed_step_now();
expect('Run sends a waiting removal', pl_held('a:skyphusion-ai'), array());

// More than 20 rows drain, and rows that always fail do not hold back the rest.
pl_fresh();
$pl_stuck = array();
for ($pl_i = 401; $pl_i <= 425; $pl_i++) {
    skyphusion_ai_embed_pending_write($pl_i, $pl_a, 'skyphusion-ai', 1);
    $GLOBALS['pl_index']['a:skyphusion-ai']['p' . $pl_i] = array('id' => 'p' . $pl_i);
    if ($pl_i <= 420) {
        $pl_stuck[] = 'p' . $pl_i;
    }
}
$GLOBALS['pl_refused_ids'] = $pl_stuck;
skyphusion_ai_embed_retry_removals();
skyphusion_ai_embed_retry_removals();
sort($pl_stuck);
expect('rows behind 20 failing rows are removed', pl_held('a:skyphusion-ai'), $pl_stuck);
unset($GLOBALS['pl_refused_ids']);
skyphusion_ai_embed_retry_removals();
skyphusion_ai_embed_retry_removals();
expect('a list longer than 20 drains', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals()), array(array(), array()));

// The account changed, and the new one has no index of this name.
function pl_moved($missing = true)
{
    pl_fresh();
    pl_store(501, 1);
    pl_account('b');
    if ($missing) {
        $GLOBALS['pl_missing'] = array('b:skyphusion-ai' => true);
    }
    $GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][501]);
    delete_option('skyphusion_ai_embed_cursor');
    $GLOBALS['pl_log'] = array();
    $GLOBALS['pl_reads'] = array();
}
function pl_screen()
{
    ob_start();
    skyphusion_ai_embed_render();
    return (string) ob_get_clean();
}
function pl_creates()
{
    return array_values(array_filter($GLOBALS['pl_log'], static function ($line) {
        return 'POST b:' === $line;
    }));
}
pl_moved();
skyphusion_ai_embed_pending_write(502, $pl_a, 'skyphusion-ai', 1);
expect('the screen does not claim an index on another account', strpos(pl_screen(), 'The index exists') !== false, false);
expect('cli does not claim an index on another account', in_array('embed_created=unconfirmed', pl_cli('status'), true), true);
$pl_run = skyphusion_ai_embed_step_now();
expect('a run makes the index on the new account', array($pl_run['state'], pl_creates(), pl_held('b:skyphusion-ai')), array('done', array('POST b:'), array('p501')));
expect('a changed account keeps places and waiting removals', array(pl_places(501), count(skyphusion_ai_embed_pending_removals())), array(array('a:skyphusion-ai:1', 'b:skyphusion-ai:1'), 1));
expect('the screen says the index exists', strpos(pl_screen(), 'The index exists') !== false, true);
pl_moved(false);
skyphusion_ai_embed_step_now();
expect('an index that is on the new account is used', array(pl_creates(), skyphusion_ai_embed_config()['account'], pl_held('b:skyphusion-ai')), array(array(), $pl_b, array('p501')));
pl_moved(false);
$pl_config = get_option(skyphusion_ai_embed_option_name());
unset($pl_config['account']);
update_option(skyphusion_ai_embed_option_name(), $pl_config, false);
pl_account('a');
skyphusion_ai_embed_step_now();
expect('a record with no account reads the index once and saves it', array($GLOBALS['pl_reads'], skyphusion_ai_embed_config()['account']), array(array('GET a:skyphusion-ai'), $pl_a));
pl_moved(false);
$GLOBALS['pl_fail'] = array('index' => 'refused');
$pl_run = skyphusion_ai_embed_step_now();
expect('an unclear answer blocks and changes nothing', array($pl_run['state'], pl_creates(), skyphusion_ai_embed_config()['account'], pl_sent('upsert')), array('blocked', array(), $pl_a, array()));
pl_moved();
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][501]);
pl_store(503, 1);
expect('a post save makes no index', pl_creates(), array());
pl_moved(false);
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
$pl_log = pl_cli('run');
expect('a run in which every store fails is not a success', array(in_array('embed_state=failed', $pl_log, true), in_array('embed_state=ran', $pl_log, true), skyphusion_ai_embed_cursor()['state']), array(true, false, 'failed'));
expect('the screen says that the run stored nothing', strpos(pl_screen(), 'Posts that failed: 1.') !== false, true);
pl_fresh();
$pl_config = get_option(skyphusion_ai_embed_option_name());
update_option(skyphusion_ai_embed_option_name(), array_merge($pl_config, array('created' => 0, 'enabled' => 1, 'account' => '')), false);
pl_made('a:skyphusion-ai');
$pl_log = pl_cli('run');
expect('a taken index name is named', array(in_array(skyphusion_ai_embed_name_taken_text(), $pl_log, true), strpos(pl_screen(), 'Each site needs its own index name') !== false, skyphusion_ai_embed_config()['created']), array(true, true, 0));

/** An index that is not set up, as after Reset. */
function pl_no_index_record()
{
    update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), array('created' => 0, 'account' => '')), false);
}
function pl_draft($id)
{
    $GLOBALS['cfais_posts_by_id'][$id]['post_status'] = 'draft';
    return skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][$id])['state'];
}

pl_fresh();
pl_store(700, 1);
pl_no_index_record();
expect('S1 with no index a hidden post is still removed', array(pl_draft(700), pl_held('a:skyphusion-ai')), array('removed', array()));
pl_fresh();
pl_store(701, 1);
pl_no_index_record();
skyphusion_ai_embed_on_delete(701);
expect('S1 with no index a deleted post is still removed', pl_held('a:skyphusion-ai'), array());
pl_fresh();
pl_store(702, 1);
pl_no_index_record();
$pl_token = getenv('CLOUDFLARE_API_KEY');
putenv('CLOUDFLARE_API_KEY');
pl_draft(702);
expect('S1 with no index and no token the removal waits', count(skyphusion_ai_embed_pending_removals()), 1);
putenv('CLOUDFLARE_API_KEY=' . $pl_token);
pl_fresh();
$pl_posts = $GLOBALS['cfais_wp_posts'] ?? null;
pl_write(703, 1, 'A', array('post_status' => 'private'));
$pl_image = pl_write(704, 1, 'A', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 703));
$GLOBALS['pl_index']['a:skyphusion-ai']['p704'] = array('id' => 'p704');
skyphusion_ai_embed_place_accepted(704, $pl_a, 'skyphusion-ai', 1, 'h');
pl_no_index_record();
$GLOBALS['cfais_wp_posts'] = array($pl_image);
skyphusion_ai_embed_sync_images(array('ID' => 703));
expect('S1 with no index an image of a hidden post is removed', pl_held('a:skyphusion-ai'), array());
$GLOBALS['cfais_wp_posts'] = $pl_posts;

pl_fresh();
$GLOBALS['pl_index']['a:skyphusion-ai']['p705'] = array('id' => 'p705');
skyphusion_ai_embed_pending_write(705, $pl_a, 'skyphusion-ai', 1);
pl_write(705, 1);
pl_no_index_record();
skyphusion_ai_embed_on_step_event();
expect('S2 with no index a waiting removal is sent and nothing is stored', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals(), pl_sent('upsert')), array(array(), array(), array()));
pl_fresh();
skyphusion_ai_embed_pending_write(706, $pl_a, 'old-index', 1);
pl_no_index_record();
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_removal_ensure();
expect('S2 with no index a row of another index queues the removal event', isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()]), true);

pl_fresh();
skyphusion_ai_worker_save(array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture', 'revision' => SKYPHUSION_AI_WORKER_REVISION, 'site_key' => skyphusion_ai_embed_site_key(), 'site_url' => skyphusion_ai_worker_site_url(), 'account_id' => $pl_a, 'model' => skyphusion_ai_worker_model(), 'gateway_id' => skyphusion_ai_worker_gateway_env()['id']));
expect('S3 the fixture Worker is current on its account', array(skyphusion_ai_worker_current_url() !== '', skyphusion_ai_worker_stale()), array(true, false));
putenv('CLOUDFLARE_ACCOUNT_ID=' . $pl_b);
expect('S3 a Worker on another account is not used', array(skyphusion_ai_worker_current_url(), skyphusion_ai_worker_stale()), array('', true));
expect('S3 the notice names that account', strpos(skyphusion_ai_worker_stale_text(), $pl_a) !== false, true);
putenv('CLOUDFLARE_ACCOUNT_ID=' . $pl_a);
delete_option('skyphusion_ai_worker');

pl_fresh();
pl_private_on();
pl_private(707);
$GLOBALS['wpdb']->ids = array(707);
skyphusion_ai_embed_pending_write(707, $pl_a, 'skyphusion-ai', 1);
pl_answers(pl_worker_reply($pl_here, array('skyphusion-ai')));
$GLOBALS['pl_refused_ids'] = array('p707');
$pl_state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][707])['state'];
expect('S4 a refused removal of a private post keeps the waiting row', array($pl_state, count(skyphusion_ai_embed_pending_removals())), array('blocked', 1));
expect('S4 the screen counts the held post while a Worker is live', strpos(pl_screen(), 'still in the index: 1.') !== false, true);
expect('S4 cli counts the held post while a Worker is live', in_array('embed_private_in_index=1', pl_cli('status'), true), true);

/** A site with no index record, and an index with this description that is there. */
function pl_taken_index($description, $size = 1024)
{
    pl_no_index_record();
    pl_made('a:skyphusion-ai', $description);
    $GLOBALS['pl_size'] = $size;
    $ready = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
    return array($ready['state'], $ready['reason'] ?? '', skyphusion_ai_embed_config()['created']);
}
pl_fresh();
expect('S5 an empty index with our mark is used', array(pl_taken_index(skyphusion_ai_embed_mark()), skyphusion_ai_embed_schema_behind()), array(array('ready', '', 1), true));
pl_fresh();
expect('S5 an empty index with no mark is not taken', pl_taken_index(''), array('blocked', 'name_taken', 0));
pl_fresh();
pl_store(708, 1);
$GLOBALS['wpdb']->ids = array(708);
expect('S5 an index that holds our entries is used', array(pl_taken_index(''), skyphusion_ai_embed_schema_behind()), array(array('ready', '', 1), true));
pl_fresh();
expect('S5 an index of another shape is not used', pl_taken_index(skyphusion_ai_embed_mark(), 768), array('blocked', 'name_taken', 0));
pl_fresh();
pl_store(709, 1);
$GLOBALS['wpdb']->ids = array(709);
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
pl_no_index_record();
skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
expect('S5 a new index keeps the place with no hash', array(pl_places(709), skyphusion_ai_embed_places(709)[0]['hash']), array(array('a:skyphusion-ai:1'), ''));
expect('S5 and the unchanged post is stored again', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][709])['state'], pl_places(709)), array('embedded', array('a:skyphusion-ai:1')));
pl_fresh();
pl_store(710, 1);
$GLOBALS['wpdb']->ids = array(710);
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
pl_aged();
expect('S5 S7 delete of an index that is gone runs the cleanup', array(skyphusion_ai_embed_delete_index(true)['state'], skyphusion_ai_embed_config()['created'], pl_places(710)), array('deleted', 0, array()));
pl_fresh();
update_option('skyphusion_ai_embed_cursor', array('after' => 9), false);
skyphusion_ai_embed_delete_index(true);
expect('S7 delete-index forgets the cursor', get_option('skyphusion_ai_embed_cursor', null), null);
expect('S7 Reset forgets the cursor', in_array('skyphusion_ai_embed_cursor', skyphusion_ai_reset_option_names(), true), true);

pl_fresh();
pl_store(711, 1);
pl_write(712, 1);
$GLOBALS['cfais_posts_by_id'][711]['post_status'] = 'draft';
$GLOBALS['pl_refused_ids'] = array('p711');
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][711], $GLOBALS['cfais_posts_by_id'][712]);
delete_option('skyphusion_ai_embed_cursor');
skyphusion_ai_embed_rebuild_start();
update_option(skyphusion_ai_embed_schema_option(), 2, false);
$pl_run = skyphusion_ai_embed_step_now();
expect('S6 a pass with a blocked post is not done and does not settle', array($pl_run['state'], skyphusion_ai_embed_schema_behind()), array('failed', true));
pl_fresh();
pl_write(713, 1);
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][713]);
delete_option('skyphusion_ai_embed_cursor');
putenv('CLOUDFLARE_API_KEY');
$pl_run = skyphusion_ai_embed_step_now();
expect('S6 with no token the run is blocked', array($pl_run['state'], skyphusion_ai_embed_cursor()['state']), array('blocked', 'blocked'));
putenv('CLOUDFLARE_API_KEY=' . $pl_token);
pl_fresh();
pl_write(714, 1);
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][714]);
delete_option('skyphusion_ai_embed_cursor');
// A rebuild that 0.9.1 began.
update_option(skyphusion_ai_embed_schema_option(), 2, false);
update_option(skyphusion_ai_embed_schema_pending_option(), 1, false);
skyphusion_ai_embed_step_now();
expect('S6 a rebuild that an older version began keeps the notice', skyphusion_ai_embed_schema_behind(), true);
skyphusion_ai_embed_rebuild_start();
skyphusion_ai_embed_step_now();
expect('S6 a rebuild of this version clears the notice', skyphusion_ai_embed_schema_behind(), false);

/** A rebuild pass in which each store fails. */
function pl_failed_rebuild($ids)
{
    pl_fresh();
    $GLOBALS['skyphusion_ai_embed_posts'] = array();
    foreach ($ids as $id) {
        pl_write($id, 1);
        $GLOBALS['skyphusion_ai_embed_posts'][] = $GLOBALS['cfais_posts_by_id'][$id];
    }
    delete_option('skyphusion_ai_embed_cursor');
    skyphusion_ai_embed_rebuild_start();
    update_option(skyphusion_ai_embed_schema_option(), 2, false);
    $GLOBALS['pl_fail'] = array('upsert' => 'refused');
    $state = skyphusion_ai_embed_step_now()['state'];
    return array($state, skyphusion_ai_embed_schema_behind());
}
expect('439 a rebuild pass with failed posts keeps the notice', pl_failed_rebuild(array(720, 721)), array('failed', true));
skyphusion_ai_embed_cli(array('retry'), array());
expect('439 a retry that stores nothing keeps the notice', skyphusion_ai_embed_schema_behind(), true);
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_cli(array('retry'), array());
expect('439 a retry that stores each failed post clears the notice', array(skyphusion_ai_embed_cursor()['state'], skyphusion_ai_embed_schema_behind()), array('done', false));
pl_failed_rebuild(array(722));
$GLOBALS['skyphusion_ai_embed_posts'][] = pl_write(723, 1);
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_cli(array('retry'), array());
expect('439 a post with no entry keeps the notice after the retry', array(skyphusion_ai_embed_cursor()['state'], skyphusion_ai_embed_schema_behind()), array('done', true));

pl_fresh();
pl_write(715, 1);
skyphusion_ai_embed_pending_write(715, $pl_a, 'skyphusion-ai', 1);
$pl_after = $GLOBALS['cfais_after_request'];
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pl_after) {
    if ('/upsert' === substr($url, -7)) {
        pl_index_name('another-name');
    }
    return $pl_after($url, $args);
};
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][715]);
$GLOBALS['cfais_after_request'] = $pl_after;
expect('S8 a store ends the row of the place that it wrote', skyphusion_ai_embed_pending_removals(), array());

pl_fresh();
pl_legacy(720);
pl_no_index_record();
$GLOBALS['pl_log'] = array();
$pl_state = pl_draft(720);
expect('X1 a record with no place is not looked for in an index that is not ours', array($pl_state, pl_sent('get_by_ids'), pl_sent('delete_by_ids'), pl_held('a:skyphusion-ai'), array_column(skyphusion_ai_embed_pending_removals(), 'account')), array('kept', array(), array(), array('p720'), array('')));
expect('X1 that row is not due', skyphusion_ai_embed_removals_due(), array());
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_on_step_event();
expect('X1 and the step event does not send it or queue again', array(pl_sent('get_by_ids'), isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()])), array(array(), false));
pl_fresh();
pl_write(721, 1);
skyphusion_ai_embed_fail_set(721, true);
$GLOBALS['pl_index']['a:skyphusion-ai']['p721'] = array('id' => 'p721');
pl_no_index_record();
pl_draft(721);
expect('X1 a failed store with no place is not deleted by name', array(pl_sent('delete_by_ids'), pl_held('a:skyphusion-ai'), array_column(skyphusion_ai_embed_pending_removals(), 'account')), array(array(), array('p721'), array('')));
pl_fresh();
pl_write(722, 1);
pl_account('b');
$GLOBALS['pl_log'] = array();
$pl_state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][722])['state'];
expect('X1 a save after an account change stores nothing', array($pl_state, pl_sent('upsert')), array('blocked', array()));
pl_account('a');
pl_fresh();
pl_legacy(723, '');
pl_account('b');
$GLOBALS['pl_index']['b:skyphusion-ai']['p723'] = array('id' => 'p723');
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_resolve(array(723));
expect('X1 no record is adopted from an index that is not ours', array(pl_sent('get_by_ids'), pl_places(723)), array(array(), array('::1')));
expect('X1 a move does not start from an index that is not ours', skyphusion_ai_embed_move_check('other-name')['state'], 'blocked');
pl_account('a');
pl_fresh();
pl_account('b');
skyphusion_ai_embed_apply(array('index' => 'second-name'));
expect('X1 the name can be changed when the index is not ours', array(skyphusion_ai_embed_config()['index'], skyphusion_ai_embed_config()['created']), array('second-name', 0));
pl_account('a');
expect('X1 and the old account does not vouch for the new name', function_exists('skyphusion_ai_embed_index_ours') && ! skyphusion_ai_embed_index_ours(skyphusion_ai_embed_config()), true);
pl_fresh();
skyphusion_ai_embed_apply(array('index' => 'second-name'));
expect('X1 the name of our index stays', skyphusion_ai_embed_config()['index'], 'skyphusion-ai');

/** The index on account B has this description, and this site has an index on A. */
function pl_on_b($description)
{
    pl_account('b');
    if (!isset($GLOBALS['pl_made']['b:skyphusion-ai'])) {
        pl_made('b:skyphusion-ai', $description);
    }
    $GLOBALS['wpdb']->ids = array(724);
    $ready = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
    return array($ready['state'], $ready['reason'] ?? '', substr(skyphusion_ai_embed_config()['account'], 0, 1));
}
pl_fresh();
pl_store(724, 1);
expect('X2 an index of another site on the new account is not taken', pl_on_b(''), array('blocked', 'name_taken', 'a'));
pl_account('a');
expect('X2 and the change back works', skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'], 'ready');
pl_fresh();
pl_store(724, 1);
pl_on_b(skyphusion_ai_embed_mark());
pl_store(724, 1, 'B');
pl_account('a');
skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
expect('X2 a move to and from an account with our index works', pl_on_b(''), array('ready', '', 'b'));
pl_account('a');

pl_fresh();
$GLOBALS['pl_index']['b:skyphusion-ai']['p1'] = array('id' => 'p1');
pl_made('b:skyphusion-ai');
pl_account('b');
$GLOBALS['pl_log'] = array();
$pl_log = pl_cli('purge');
expect('X3 an index that is not ours is not deleted', array(pl_held('b:skyphusion-ai'), in_array('embed_delete=blocked', $pl_log, true), function_exists('skyphusion_ai_embed_not_ours_text') && in_array(skyphusion_ai_embed_not_ours_text(), $pl_log, true), skyphusion_ai_embed_config()['created']), array(array('p1'), true, true, 1));
pl_account('a');
pl_fresh();
pl_store(725, 1);
pl_no_index_record();
pl_made('a:skyphusion-ai');
$GLOBALS['wpdb']->ids = array(725);
expect('X3 an index that holds our entries is deleted', array(skyphusion_ai_embed_delete_index(true)['state'], pl_held('a:skyphusion-ai')), array('deleted', array()));

/** An install from 0.9.1 with no Run yet, then the update step on account A. */
function pl_updated()
{
    pl_fresh();
    pl_legacy(730);
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    unset($config['account']);
    update_option(skyphusion_ai_embed_option_name(), $config, false);
    delete_option('skyphusion_ai_db_version');
    skyphusion_ai_upgrade();
    pl_init();
    $GLOBALS['wpdb']->ids = array(730, 731);
    $GLOBALS['pl_log'] = array();
}
/** The callback that runs on init, after core passes the Connectors keys. */
function pl_init()
{
    if (function_exists('skyphusion_ai_embed_take_account_note')) {
        skyphusion_ai_embed_take_account_note();
    }
}
function pl_seen()
{
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    return array(substr((string) ($config['account'] ?? ''), 0, 1), substr((string) ($config['account_seen'] ?? ''), 0, 1));
}
function pl_changes()
{
    return array_values(preg_grep('/upsert|delete_by_ids|^DELETE|^POST [ab]:$/', $GLOBALS['pl_log']));
}
function pl_other_account()
{
    pl_account('b');
    $GLOBALS['pl_index']['b:skyphusion-ai'] = array('p730' => array('id' => 'p730'), 'p731' => array('id' => 'p731'));
    pl_made('b:skyphusion-ai');
}
pl_updated();
expect('X5 the update notes the account in use', pl_seen(), array('', 'a'));
delete_option('skyphusion_ai_db_version');
pl_account('b');
skyphusion_ai_upgrade();
pl_init();
expect('X5 a later update does not move the note', pl_seen(), array('', 'a'));
pl_updated();
pl_other_account();
expect('X5 a save sends no write', array(pl_store(731, 1), pl_changes()), array('blocked', array()));
pl_updated();
pl_other_account();
pl_draft(730);
expect('X5 a removal of an unrecorded post sends no delete', array(pl_changes(), array_keys($GLOBALS['pl_index']['b:skyphusion-ai'])), array(array(), array('p730', 'p731')));
pl_updated();
pl_other_account();
pl_cli('purge');
expect('X5 a purge sends no delete', pl_changes(), array());
pl_updated();
pl_other_account();
$pl_run = skyphusion_ai_embed_step_now();
expect('X5 a run against that index changes nothing', array($pl_run['state'], pl_changes(), pl_seen()), array('blocked', array(), array('', 'a')));
pl_account('a');
skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
expect('X5 a run on the noted account saves it and drops the note', pl_seen(), array('a', ''));
pl_updated();
expect('X5 with no change of account a save stores', pl_store(731, 1), 'embedded');
pl_account('a');

/** A 0.9.1 install at the update step, before any key is readable. */
function pl_before_init()
{
    pl_fresh();
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    unset($config['account'], $config['account_seen']);
    update_option(skyphusion_ai_embed_option_name(), $config, false);
    delete_option('skyphusion_ai_db_version');
    putenv('CLOUDFLARE_API_KEY');
    skyphusion_ai_upgrade();
}
pl_fresh();
$config = get_option(skyphusion_ai_embed_option_name(), array());
unset($config['account']);
update_option(skyphusion_ai_embed_option_name(), $config, false);
delete_option('skyphusion_ai_db_version');
skyphusion_ai_upgrade();
expect('Y1 the update step reads no account', array(pl_seen(), get_option('skyphusion_ai_embed_note_due')), array(array('', ''), '1'));
pl_before_init();
pl_account('b');
pl_init();
expect('Y1 the key that is readable at init is noted, not the setting', array(pl_seen(), get_option('skyphusion_ai_embed_note_due')), array(array('', 'b'), '0'));
pl_before_init();
$pl_settings = get_option('skyphusion_ai_settings', array());
update_option('skyphusion_ai_settings', array_merge($pl_settings, array('account_id' => '')), false);
pl_account('a');
$pl_env = getenv('CLOUDFLARE_ACCOUNT_ID');
putenv('CLOUDFLARE_ACCOUNT_ID');
pl_init();
expect('Y1 with no account nothing is noted and it stays due', array(pl_seen(), get_option('skyphusion_ai_embed_note_due')), array(array('', ''), '1'));
update_option('skyphusion_ai_settings', $pl_settings, false);
if (false !== $pl_env) {
    putenv('CLOUDFLARE_ACCOUNT_ID=' . $pl_env);
}
pl_init();
expect('Y1 the next request notes it', array(pl_seen(), get_option('skyphusion_ai_embed_note_due')), array(array('', 'a'), '0'));
pl_before_init();
pl_account('a');
skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
expect('Y1 a saved account ends the wait', array(pl_seen(), get_option('skyphusion_ai_embed_note_due')), array(array('a', ''), '0'));
pl_account('a');

// Y2, Z1: a move does not write into an index that another site can hold.
$pl_move = static function () {
    $GLOBALS['cfais_cli_log'] = array();
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    $GLOBALS['wpdb']->ids = array_keys($GLOBALS['cfais_posts_by_id']);
    skyphusion_ai_embed_cli(array('move'), array('index' => 'other-index'));
    return $GLOBALS['cfais_cli_log'];
};
pl_fresh();
pl_store(401, 1);
pl_made('a:other-index');
$GLOBALS['pl_log'] = array();
$pl_out = $pl_move();
expect('Y2 a move into a taken index writes nothing and says why', array(pl_sent('upsert'), in_array('embed_state=blocked', $pl_out, true), in_array(skyphusion_ai_embed_name_taken_text(), $pl_out, true)), array(array(), true, true));
expect('Z1 it leaves no record of that index', pl_places(401), array('a:skyphusion-ai:1'));
// A move that stopped half way goes on: the target has our mark.
pl_fresh();
$GLOBALS['pl_missing'] = array('a:other-index' => true);
pl_store(402, 1);
$GLOBALS['pl_fail'] = array('upsert' => 'lost');
$pl_move();
$GLOBALS['pl_fail'] = array();
$pl_out = $pl_move();
expect('Y2 a move that stopped half way goes on', array(in_array('embed_state=copied', $pl_out, true), pl_held('a:other-index')), array(true, array('p402')));
// An empty index with this name can be the new index of another site.
pl_fresh();
pl_store(403, 1);
pl_made('a:other-index');
$pl_out = $pl_move();
expect('Y2 an empty index with no mark does not take the move', array(in_array('embed_state=blocked', $pl_out, true), pl_held('a:other-index')), array(true, array()));
expect('Y3 the taken name text gives both ways on', array(strpos(skyphusion_ai_embed_name_taken_text(), 'Save another index name.') !== false, strpos(skyphusion_ai_embed_name_taken_text(), 'delete it in the Cloudflare dashboard') !== false), array(true, true));

// Z2: a retry reads each post again just before it removes or stores it.
pl_fresh();
pl_store(601, 1);
pl_store(602, 1);
pl_store(603, 1);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
foreach (array(601, 602, 603) as $pl_id) {
    pl_draft($pl_id);
    skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][$pl_id]);
}
$GLOBALS['pl_fail'] = array();
// Published again with another text.
pl_write(603, 1, 'B');
$GLOBALS['pl_on_delete'] = array(
    'posts:602' => static function () {
        $GLOBALS['cfais_posts_by_id'][602]['post_status'] = 'publish';
    },
    'posts:603' => static function () {
        $GLOBALS['cfais_posts_by_id'][603]['post_status'] = 'draft';
    },
);
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_retry_removals();
expect('Z2 a post published during the retry is not removed', in_array('p602', pl_held('a:skyphusion-ai'), true), true);
expect('Z2 a post hidden during the retry is not stored', pl_sent('upsert'), array());

// Z3: a removal with no clear answer leaves no hash, so the post is stored again.
pl_fresh();
pl_store(611, 1);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'lost');
pl_draft(611);
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][611]);
$GLOBALS['pl_fail'] = array();
$GLOBALS['cfais_posts_by_id'][611]['post_status'] = 'publish';
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][611]);
expect('Z3 a lost reply to a removal does not leave the post out', pl_held('a:skyphusion-ai'), array('p611'));

// Z4: an old copy of a post does not end a waiting removal.
foreach (array('hidden' => 621, 'deleted' => 622) as $pl_how => $pl_id) {
    pl_fresh();
    pl_store($pl_id, 1);
    skyphusion_ai_embed_removal_pending($pl_id, 1);
    $pl_old = $GLOBALS['cfais_posts_by_id'][$pl_id];
    $GLOBALS['pl_stale'] = array('posts:' . $pl_id => static function () use ($pl_how, $pl_id) {
        if ('hidden' === $pl_how) {
            $GLOBALS['cfais_posts_by_id'][$pl_id]['post_status'] = 'draft';
            return;
        }
        $GLOBALS['cfais_posts_by_id'][$pl_id] = null;
    });
    skyphusion_ai_embed_sync_post($pl_old);
    expect('Z4 the removal of a ' . $pl_how . ' post still waits', count(skyphusion_ai_embed_pending_removals()), 1);
}

// Z5: a purge during a WP-CLI run stops it.
$pl_run = static function () {
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    $GLOBALS['wpdb']->ids = array_keys($GLOBALS['cfais_posts_by_id']);
    $GLOBALS['cfais_cli_log'] = array();
    skyphusion_ai_embed_cli(array('run'), array('batch' => 1));
    return $GLOBALS['cfais_cli_log'];
};
pl_fresh();
pl_write(631, 1);
pl_write(632, 1);
update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), array('enabled' => 1)), false);
$GLOBALS['pl_during'] = array('options:' . skyphusion_ai_embed_option_name() => static function () {
    update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), array('created' => 0, 'enabled' => 0, 'account' => '')), false);
    delete_option(skyphusion_ai_embed_cursor_name());
});
$pl_out = $pl_run();
$pl_config = skyphusion_ai_embed_config();
expect('Z5 a purge stops the run', array(count(pl_sent('upsert')), $pl_config['created'], $pl_config['enabled'], in_array('embed_state=off', $pl_out, true)), array(1, 0, 0, true));
pl_fresh();
pl_write(633, 1);
pl_write(634, 1);
update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), array('enabled' => 1, 'created' => 0, 'account' => '')), false);
$pl_out = $pl_run();
expect('Z5 a run with no index creates one', array(count(pl_sent('upsert')), skyphusion_ai_embed_config()['created'], in_array('embed_state=ran', $pl_out, true)), array(2, 1, true));

// Z6: "no removal can be sent" is kept, so the rows are not read on each request.
pl_fresh();
$GLOBALS['cfais_store'] = array();
skyphusion_ai_embed_pending_write(641, str_repeat('b', 32), 'skyphusion-ai', 1);
$GLOBALS['step_cron'] = array();
$GLOBALS['wpdb'] = new Cfais_Meta_Db();
skyphusion_ai_embed_removal_ensure();
skyphusion_ai_embed_removal_ensure();
expect('Z6 the second request reads no rows', array($GLOBALS['wpdb']->lists, $GLOBALS['step_cron']), array(1, array()));
skyphusion_ai_embed_pending_write(642, str_repeat('b', 32), 'skyphusion-ai', 1);
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_removal_ensure();
expect('Z6 a new row is read again', $GLOBALS['wpdb']->lists, 2);
pl_index_name('another-name');
skyphusion_ai_embed_removal_ensure();
expect('Z6 another index name is read again', $GLOBALS['wpdb']->lists, 3);
pl_account('b');
skyphusion_ai_embed_removal_ensure();
expect('Z6 another account is read again, and the removal is queued', array($GLOBALS['wpdb']->lists, array() !== $GLOBALS['step_cron']), array(4, true));
pl_account('a');
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_removal_ensure();
$GLOBALS['wpdb']->lists = 0;
if (function_exists('skyphusion_ai_embed_removal_changed')) {
    skyphusion_ai_embed_removal_changed();
}
skyphusion_ai_embed_removal_ensure();
expect('Z6 a settings change is read again', $GLOBALS['wpdb']->lists, 1);

// W1: a retry still removes a post that is emptied, or gone by the time it is read again.
pl_fresh();
pl_store(701, 1);
foreach (array('post_title', 'post_content', 'post_excerpt') as $pl_field) {
    $GLOBALS['cfais_posts_by_id'][701][$pl_field] = '';
}
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][701]);
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_retry_removals();
skyphusion_ai_embed_retry_removals();
expect('W1 an emptied post is removed by the retry', array(pl_held('a:skyphusion-ai'), count(skyphusion_ai_embed_pending_removals())), array(array(), 0));
pl_fresh();
pl_store(702, 1);
pl_store(703, 1);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
foreach (array(702, 703) as $pl_id) {
    pl_draft($pl_id);
    skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][$pl_id]);
}
$GLOBALS['pl_fail'] = array();
pl_write(703, 1, 'B');
$GLOBALS['pl_on_delete'] = array('posts:703' => static function () {
    $GLOBALS['cfais_posts_by_id'][703] = null;
});
skyphusion_ai_embed_retry_removals();
skyphusion_ai_embed_retry_removals();
expect('W1 a post deleted during the retry is removed', array(pl_held('a:skyphusion-ai'), count(skyphusion_ai_embed_pending_removals())), array(array(), 0));

// W2: with a model that has no preset, no create is sent, so a move writes nothing.
pl_fresh();
pl_store(704, 1);
update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), array('model' => '@cf/example/no-preset')), false);
$GLOBALS['pl_log'] = array();
$pl_created = false;
$pl_moved = skyphusion_ai_embed_move_batch('other-index', array($GLOBALS['cfais_posts_by_id'][704]), $pl_created);
expect('W2 a move with no create writes nothing', array($pl_moved['state'], $GLOBALS['pl_log'], pl_places(704)), array('blocked', array(), array('a:skyphusion-ai:1')));

// Issue #335 (N21): a damaged record cannot make the plugin build a very large list of ids.
pl_fresh();
$pl_huge = 2000000000;
$pl_key = skyphusion_ai_embed_places_key();
$pl_row = array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'count' => $pl_huge, 'hash' => 'x');
$GLOBALS['cfais_embed_meta'][750][$pl_key] = array($pl_row);
expect('N21 a damaged place count is capped', skyphusion_ai_embed_places_stored(750)[0]['count'], 10000);
$GLOBALS['cfais_embed_meta'][751][$pl_key] = array(array_merge($pl_row, array('account' => 'bad', 'count' => $pl_huge)));
expect('N21 and the count of a place that does not parse', skyphusion_ai_embed_places_stored(751)[0]['count'], 10000);
skyphusion_ai_embed_part_set(752, $pl_huge);
expect('N21 a damaged part count is capped', skyphusion_ai_embed_part_count(752), 10000);
$pl_name = skyphusion_ai_embed_pending_name(753, str_repeat('a', 32), 'skyphusion-ai');
update_option($pl_name, array('count' => $pl_huge, 'account' => str_repeat('a', 32), 'index' => 'skyphusion-ai'), false);
expect(
    'N21 a damaged count of a waiting removal is capped',
    array(skyphusion_ai_embed_pending_count(753, str_repeat('a', 32), 'skyphusion-ai'), skyphusion_ai_embed_pending_removals()[0]['count']),
    array(10000, 10000)
);
expect('N21 one delete never names more than the cap', count(skyphusion_ai_embed_passage_ids(754, $pl_huge)), 10000);
// The cap is the most passages that a store can make, so a removal leaves none.
$pl_most = count(skyphusion_ai_embed_passages(str_repeat('word ', 1500000)));
expect('N21 the longest text makes as many passages as the cap', $pl_most, SKYPHUSION_AI_EMBED_MAX_PASSAGES);
pl_fresh();
skyphusion_ai_embed_part_set(755, $pl_most);
foreach (skyphusion_ai_embed_passage_ids(755, $pl_most) as $pl_passage) {
    $GLOBALS['pl_index']['a:skyphusion-ai'][$pl_passage] = array('id' => $pl_passage);
}
pl_write(755, 1);
$pl_removed = skyphusion_ai_embed_delete_passages(755, $pl_most, str_repeat('a', 32), 'skyphusion-ai', 'token');
expect('N21 a post with the most passages is removed in full', array($pl_removed, pl_held('a:skyphusion-ai')), array('removed', array()));

// Issue #352 (N20): a removal with no clear answer of a 0.9.1 record. The old
// hash stays on the post, and the place record must overrule it.
foreach (array('refused', 'lost') as $pl_how) {
    foreach (array(false, true) as $pl_row_fails) {
        pl_fresh();
        pl_legacy(760);
        skyphusion_ai_embed_part_set(760, 0);
        $GLOBALS['cfais_posts_by_id'][760]['post_status'] = 'draft';
        $GLOBALS['pl_fail'] = array('delete_by_ids' => $pl_how);
        if ($pl_row_fails) {
            $GLOBALS['cfais_option_write_fails'] = skyphusion_ai_embed_pending_name(760, '', 'skyphusion-ai');
        }
        $pl_state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][760])['state'];
        unset($GLOBALS['cfais_option_write_fails']);
        $GLOBALS['pl_fail'] = array();
        $pl_case = $pl_how . ($pl_row_fails ? ', and no waiting row' : '');
        expect('N20 ' . $pl_case . ': the post may still be held', array($pl_state, skyphusion_ai_embed_may_be_held(760), count(skyphusion_ai_embed_pending_removals())), array('blocked', true, $pl_row_fails ? 0 : 1));
        $GLOBALS['cfais_posts_by_id'][760]['post_status'] = 'publish';
        expect('N20 ' . $pl_case . ': the next save stores the text again', skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][760])['state'], 'embedded');
    }
}

// Issue #356 (N22): empty markup is no text, and nothing else is taken for empty.
$pl_text = static function ($content, $title = '') {
    return skyphusion_ai_embed_text(array('post_title' => $title, 'post_content' => $content, 'post_excerpt' => ''), array('title', 'content', 'excerpt'));
};
foreach (array(
    '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->',
    "<!-- a note\nover two lines -->",
    "<div class=\"a\"> <span></span><br /><br/>\n<a href=\"/x\"></a></div>",
    '<H2></H2><ul><li></li></ul>',
) as $pl_at => $pl_content) {
    expect('N22 empty markup has no text ' . $pl_at, $pl_text($pl_content), '');
}
foreach (array(
    '<img src="a.jpg" alt="A cat">',
    '[gallery]',
    'a < b',
    '<3',
    '<p>.</p>',
    '<iframe src="/x"></iframe>',
    '<video src="a.mp4"></video>',
    '<embed src="a.swf">',
    '<pre></pre><picture></picture>',
    '<!-- not closed',
    '<p title="a > b"></p>',
) as $pl_at => $pl_content) {
    expect('N22 this is text ' . $pl_at, $pl_text($pl_content), $pl_content);
}
$pl_limits = array(ini_get('pcre.jit'), ini_get('pcre.backtrack_limit'));
ini_set('pcre.jit', '0');
ini_set('pcre.backtrack_limit', '1000');
$pl_long = '<!--' . str_repeat('a', 2000000) . '-->';
expect('N22 a field that the expression cannot read is text', array(strlen($pl_text($pl_long)), preg_last_error() !== PREG_NO_ERROR), array(strlen($pl_long), true));
ini_set('pcre.jit', $pl_limits[0]);
ini_set('pcre.backtrack_limit', $pl_limits[1]);
expect('N22 a title is enough, and the text sent stays as before', $pl_text('<p></p>', 'Title'), "Title\n<p></p>");
// The text of a post with text is the trimmed fields, as version 0.9.5 made it.
$pl_changed = array();
for ($pl_i = 0; $pl_i < 20; $pl_i++) {
    $pl_fields = array(
        'post_title' => $pl_i % 3 ? "  Post {$pl_i} " : '',
        'post_content' => "<!-- wp:paragraph -->\n<p>Body {$pl_i} &amp; more</p>\n<!-- /wp:paragraph -->" . str_repeat(' <p></p>', $pl_i % 4),
        'post_excerpt' => $pl_i % 2 ? '<p></p>' : '',
    );
    $pl_old = implode("\n", array_filter(array_map('trim', array_values($pl_fields)), 'strlen'));
    if (hash('sha256', skyphusion_ai_embed_text($pl_fields, array('title', 'content', 'excerpt'))) !== hash('sha256', $pl_old)) {
        $pl_changed[] = $pl_i;
    }
}
expect('N22 the hashes of 20 posts with text do not change', $pl_changed, array());
// A stored post that now shows nothing is removed.
pl_fresh();
pl_store(761, 1);
$GLOBALS['cfais_posts_by_id'][761] = array_merge($GLOBALS['cfais_posts_by_id'][761], array('post_title' => '', 'post_content' => '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->', 'post_excerpt' => ''));
expect('N22 a post that is emptied to empty markup is removed', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][761])['state'], pl_held('a:skyphusion-ai')), array('removed', array()));

// Issue 345. Reconcile also reads each post that has a record.
/** Reconcile with these posts as the selection. Returns the lines of the command. */
function pl_reconcile($selected = array(), $flags = array())
{
    $GLOBALS['skyphusion_ai_embed_posts'] = $selected;
    $GLOBALS['cfais_cli_log'] = array();
    $GLOBALS['skyphusion_ai_embed_proof'] = array();
    $GLOBALS['pl_log'] = array();
    skyphusion_ai_embed_cli(array('reconcile'), $flags);
    return $GLOBALS['cfais_cli_log'];
}
/** The lines of these names. */
function pl_lines($lines, $names)
{
    return array_values(preg_grep('/^embed_(' . $names . ')=/', $lines));
}
/** Five stored posts that the settings no longer select. 775 cannot be loaded. */
function pl_left_out()
{
    pl_fresh();
    foreach (array(771, 772, 773, 774, 775) as $id) {
        pl_store($id, 1);
    }
    $GLOBALS['cfais_posts_by_id'][771]['post_type'] = 'page';
    $GLOBALS['cfais_posts_by_id'][772]['post_status'] = 'trash';
    $GLOBALS['cfais_posts_by_id'][773]['post_type'] = 'gone_type';
    $GLOBALS['cfais_posts_by_id'][774]['post_type'] = 'attachment';
    $GLOBALS['cfais_posts_by_id'][775] = null;
}
pl_left_out();
$pl_seen = array();
$pl_request = $GLOBALS['cfais_after_request'];
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pl_request, &$pl_seen) {
    if ('/delete_by_ids' === substr($url, -14)) {
        $pl_seen[] = in_array('embed_outside_selection=4', $GLOBALS['cfais_cli_log'], true);
    }
    return $pl_request($url, $args);
};
$pl_lines = pl_reconcile();
$GLOBALS['cfais_after_request'] = $pl_request;
expect('345 a type that is off, the trash, an unknown type and an image with images off are removed', array(pl_lines($pl_lines, 'removed|unread_posts|state'), pl_held('a:skyphusion-ai')), array(array('embed_state=unread', 'embed_removed=4', 'embed_unread_posts=1'), array('p775')));
expect('345 S1 the number outside the selection is printed before the first delete', $pl_seen, array(true, true, true, true));
pl_left_out();
$pl_lines = pl_reconcile(array(), array('dry-run' => true));
expect('345 S1 --dry-run only counts', array(pl_lines($pl_lines, 'outside_selection|state'), pl_sent('delete_by_ids'), count(pl_held('a:skyphusion-ai'))), array(array('embed_outside_selection=4', 'embed_state=counted'), array(), 5));
expect('345 S2 no line for a list of types that is not empty', preg_grep('/list of post types is empty/', $pl_lines), array());
// --dry-run sends no waiting removal either.
pl_left_out();
skyphusion_ai_embed_pending_write(776, $pl_a, 'skyphusion-ai', 1);
$GLOBALS['cfais_calls'] = 0;
pl_reconcile(array(), array('dry-run' => true));
expect('345 S1 --dry-run sends no waiting removal', array($GLOBALS['cfais_calls'], $GLOBALS['pl_log'], count(skyphusion_ai_embed_pending_removals())), array(0, array(), 1));
update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name()), array('post_types' => array())), false);
$pl_lines = pl_reconcile(array(), array('dry-run' => true));
expect('345 S2 an empty list of post types is said', count(preg_grep('/list of post types is empty/', $pl_lines)), 1);
// Issue 412: an option that the action does not use stops the command.
pl_left_out();
$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_cli_error']);
$pl_lines = pl_reconcile(array(), array('dryrun' => true));
expect('412 a mistyped --dry-run makes no call and removes nothing', array($GLOBALS['cfais_calls'], pl_sent('delete_by_ids'), count(pl_held('a:skyphusion-ai')), $pl_lines), array(0, array(), 5, array()));
expect('412 and the text names the action and the option', $GLOBALS['cfais_cli_error'] ?? '', 'embed reconcile does not take the option --dryrun. Nothing was done.');
unset($GLOBALS['cfais_cli_error']);
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('run'), array('dry-run' => true));
expect('412 --dry-run with run makes no call', array($GLOBALS['cfais_calls'], $GLOBALS['cfais_cli_log'], isset($GLOBALS['cfais_cli_error'])), array(0, array(), true));
unset($GLOBALS['cfais_cli_error']);
$pl_synopsis = file_get_contents(dirname(__DIR__) . '/includes/cli.php');
$pl_synopsis = substr($pl_synopsis, 0, strpos($pl_synopsis, 'public function embed('));
$pl_synopsis = substr($pl_synopsis, strrpos($pl_synopsis, '/**'));
preg_match_all('/\[--([a-z-]+)/', $pl_synopsis, $pl_flags);
$pl_used = array_values(array_unique(array_merge(...array_values(skyphusion_ai_embed_cli_options()))));
sort($pl_used);
sort($pl_flags[1]);
expect('412 the synopsis of embed names each option that an action uses', $pl_flags[1], $pl_used);
// Issue 419: a word or a "no" form must not start the real command.
/** Run embed on five left-out posts. Returns the calls, the lines and whether it stopped with a text. */
function pl_embed($args, $flags = array())
{
    pl_left_out();
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_cli_log'] = array();
    $GLOBALS['pl_log'] = array();
    unset($GLOBALS['cfais_cli_error']);
    skyphusion_ai_embed_cli($args, $flags);
    return array($GLOBALS['cfais_calls'], $GLOBALS['cfais_cli_log'], isset($GLOBALS['cfais_cli_error']));
}
$pl_words = array(
    'reconcile dry-run' => array('reconcile', 'dry-run'),
    'run x' => array('run', 'x'),
    'rebuild x' => array('rebuild', 'x'),
    'retry x' => array('retry', 'x'),
    'status x' => array('status', 'x'),
    'estimate x' => array('estimate', 'x'),
    'move new-index' => array('move', 'new-index'),
    'purge x' => array('purge', 'x'),
    'delete-index x' => array('delete-index', 'x'),
);
foreach ($pl_words as $pl_case => $pl_args) {
    expect('419 an extra word stops with no call: ' . $pl_case, pl_embed($pl_args, 'delete-index x' === $pl_case ? array('yes' => true) : array()), array(0, array(), true));
}
foreach (array('--no-yes' => false, '--yes=false' => 'false', '--yes=0' => '0', '--yes=no' => 'no') as $pl_case => $pl_value) {
    $pl_got = pl_embed(array('delete-index'), array('yes' => $pl_value));
    expect('419 delete-index is not confirmed by ' . $pl_case, array($pl_got[0], in_array('embed_delete=blocked', $pl_got[1], true)), array(0, true));
    $pl_got = pl_embed(array(), array('yes' => $pl_value));
    expect('419 no action is an estimate with ' . $pl_case, array($pl_got[0], in_array('embed_called=0', $pl_got[1], true), preg_grep('/^embed_step=/', $pl_got[1])), array(0, true, array()));
}
foreach (array('--no-dry-run' => false, '--dry-run=false' => 'false', '--dry-run=0' => '0') as $pl_case => $pl_value) {
    expect('419 reconcile stops with no call on ' . $pl_case, pl_embed(array('reconcile'), array('dry-run' => $pl_value)), array(0, array(), true));
}
$pl_got = pl_embed(array('reconcile'), array('dry-run' => 'true'));
expect('419 --dry-run=true only counts', array($pl_got[0], in_array('embed_state=counted', $pl_got[1], true)), array(0, true));
$pl_got = pl_embed(array('search', 'two', 'words'));
expect('419 search keeps its words', $pl_got[2], false);
// The control: a real yes does send a call, so the zero above means something.
$pl_got = pl_embed(array('delete-index'), array('yes' => true));
expect('419 a real yes sends calls', 0 < $pl_got[0], true);
unset($GLOBALS['cfais_cli_error']);
// Issue 408: Vectorize takes at most 100 ids in one delete.
/** A post stored with one place of $count passages. Each passage is in the index. */
function pl_large($count, $id = 1)
{
    pl_fresh();
    // pl_fresh sets a plain database. The record of a large delete needs this one.
    if (class_exists('Pl_Record_Db', false)) {
        $GLOBALS['wpdb'] = new Pl_Record_Db();
    }
    pl_store($id, 1);
    for ($part = 1; $part < $count; $part++) {
        $pid = 'p' . $id . '-' . $part;
        $GLOBALS['pl_index']['a:skyphusion-ai'][$pid] = array('id' => $pid, 'values' => array(0.25, 0.5));
    }
    $text = skyphusion_ai_embed_text($GLOBALS['cfais_posts_by_id'][$id], array('title', 'content', 'excerpt'));
    skyphusion_ai_embed_place_accepted($id, str_repeat('a', 32), 'skyphusion-ai', $count, hash('sha256', $text));
    skyphusion_ai_embed_part_set($id, $count);
    $GLOBALS['pl_log'] = array();
}
/** Record the size of each delete. $script may answer for one of them. */
function pl_groups($script = null)
{
    $GLOBALS['pl_sizes'] = array();
    $GLOBALS['cfais_body_from_request'] = static function () use ($script) {
        $url = (string) ($GLOBALS['cfais_last_request']['url'] ?? '');
        if ('/delete_by_ids' !== substr($url, -14)) {
            return $GLOBALS['pl_answer']();
        }
        $GLOBALS['pl_sizes'][] = count(json_decode($GLOBALS['cfais_last_request']['args']['body'], true)['ids']);
        $reply = $script ? $script(count($GLOBALS['pl_sizes'])) : null;
        return null === $reply ? $GLOBALS['pl_answer']() : $reply;
    };
}
function pl_left($id = 1)
{
    return count($GLOBALS['pl_index']['a:skyphusion-ai'] ?? array());
}
foreach (array(100 => array(100), 101 => array(100, 1), 250 => array(100, 100, 50)) as $pl_total => $pl_want) {
    pl_large($pl_total);
    pl_groups();
    $pl_state = pl_hide(1);
    expect('408 ' . $pl_total . ' ids go in groups of at most 100', array($pl_state, $GLOBALS['pl_sizes'], pl_left(), pl_places(1), skyphusion_ai_embed_pending_removals()), array('removed', $pl_want, 0, array(), array()));
}
$pl_no = array(
    'refused' => static function () {
        return '{"success":false}';
    },
    'no reply' => static function () {
        $GLOBALS['cfais_request_dead'] = true;
        return '';
    },
);
foreach ($pl_no as $pl_case => $pl_answer_two) {
    pl_large(250);
    $pl_usual = $GLOBALS['cfais_after_request'];
    if ('no reply' === $pl_case) {
        // The transport fails from the second delete on.
        $GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pl_usual) {
            static $seen = 0;
            if ('/delete_by_ids' === substr($url, -14) && 2 === ++$seen) {
                return new WP_Error('http_request_failed', 'no reply');
            }
            return $pl_usual($url, $args);
        };
        pl_groups();
    } else {
        pl_groups(static function ($n) use ($pl_answer_two) {
            return 2 === $n ? $pl_answer_two() : null;
        });
    }
    $pl_state = pl_hide(1);
    $GLOBALS['cfais_after_request'] = $pl_usual;
    expect('408 a second group ' . $pl_case . ': no later group, the row and the count stay', array($pl_state, count($GLOBALS['pl_sizes']), pl_left(), pl_places(1), count(skyphusion_ai_embed_pending_removals())), array('blocked', 'refused' === $pl_case ? 2 : 1, 150, array('a:skyphusion-ai:250'), 1));
    pl_groups();
    skyphusion_ai_embed_retry_removals();
    expect('408 the next run after a second group ' . $pl_case . ' goes on from there', array($GLOBALS['pl_sizes'], pl_left(), pl_places(1), skyphusion_ai_embed_pending_removals()), array(array(100, 50), 0, array(), array()));
}
// The largest count, with one second for each request.
pl_large(10000);
$pl_now = 0.0;
$GLOBALS['skyphusion_ai_embed_clock'] = static function () use (&$pl_now) {
    return $pl_now;
};
$pl_slow = static function () use (&$pl_now) {
    $pl_now += 1.0;
    return null;
};
pl_groups($pl_slow);
$pl_began = $pl_now;
pl_hide(1);
$pl_first = count($GLOBALS['pl_sizes']);
expect('408 a save stops after its 10 seconds', array($pl_first, $pl_now - $pl_began, pl_places(1)), array(10, 10.0, array('a:skyphusion-ai:10000')));
$pl_runs = array();
while (skyphusion_ai_embed_pending_removals() && count($pl_runs) < 30) {
    pl_groups($pl_slow);
    skyphusion_ai_embed_retry_removals();
    $pl_runs[] = count($GLOBALS['pl_sizes']);
}
expect('408 the largest count ends after some runs', array($pl_first + array_sum($pl_runs), max($pl_runs), pl_left(), pl_places(1), skyphusion_ai_embed_pending_removals()), array(100, 10, 0, array(), array()));
unset($GLOBALS['skyphusion_ai_embed_clock']);
// The record needs a database. This one keeps each option row as core does, by name and value.
class Pl_Record_Db extends Pl_Selecting_Db
{
    private $args = array();
    public function prepare($query, ...$args)
    {
        $this->args = $args;
        return parent::prepare($query, ...$args);
    }
    /** The row as the table holds it. */
    private function raw($name)
    {
        $value = $GLOBALS['cfais_options'][$name] ?? null;
        return is_array($value) ? serialize($value) : $value;
    }
    public function get_var($query)
    {
        if (false === strpos($query, 'COALESCE')) {
            return $this->raw($this->args[0]);
        }
        // As core: null for a failed query. Only a store of 0.9.6 reads here.
        if (!empty($GLOBALS['pl_fail_read'])) {
            $GLOBALS['pl_fail_read'] = false;
            return null;
        }
        // A late read replica: no row yet, although the write statements see it.
        return empty($GLOBALS['pl_blind_read']) ? $this->raw($this->args[0]) ?? '-' : '-';
    }
    public function query($query)
    {
        $rows = &$GLOBALS['cfais_options'];
        if (0 === strpos($query, 'UPDATE ')) {
            list($new, $name, $old) = $this->args;
            if ((false !== strpos($query, 'AND option_value') && $this->raw($name) !== $old)) {
                return 0;
            }
            $rows[$name] = $new;
            return 1;
        }
        // The removal of all records of one index.
        if (0 === strpos($query, 'DELETE FROM ') && false !== strpos($query, 'option_name LIKE')) {
            $start = stripslashes(rtrim($this->args[0], '%'));
            foreach (array_keys($rows) as $name) {
                if (0 === strpos($name, $start)) {
                    unset($rows[$name]);
                }
            }
            return 1;
        }
        // The removal of a record by name. False is a failed query.
        if (0 === strpos($query, 'DELETE FROM ') && false === strpos($query, 'AND option_value =')) {
            if (!empty($GLOBALS['pl_no_delete'])) {
                return false;
            }
            // The value that stays ends as the pattern does. A pattern is "%" and that end.
            list($name, $keep) = $this->args + array(1 => null);
            if (!isset($rows[$name]) || (null !== $keep && substr((string) $this->raw($name), 1 - strlen($keep)) === substr($keep, 1))) {
                return 0;
            }
            unset($rows[$name]);
            return 1;
        }
        list($name, $value) = $this->args;
        if (0 === strpos($query, 'INSERT IGNORE') && !isset($rows[$name])) {
            $rows[$name] = $value;
            return 1;
        }
        if (0 === strpos($query, 'DELETE FROM ') && $this->raw($name) === $value) {
            unset($rows[$name]);
            return 1;
        }
        return 0;
    }
}
$pl_plain_db = $GLOBALS['wpdb'];
function pl_record($id = 1, $place = 'skyphusion-ai')
{
    return (string) ($GLOBALS['cfais_options'][skyphusion_ai_embed_sent_name($id, str_repeat('a', 32), $place)] ?? '');
}
/** The range of the record, without its stamp. */
function pl_range($id = 1)
{
    return substr(pl_record($id), 17);
}
/** Refuse the delete with this number. */
function pl_refuse_at($at)
{
    pl_groups(static function ($n) use ($at) {
        return $at === $n ? '{"success":false}' : null;
    });
}
// A delete that ends leaves no record.
pl_large(250);
pl_groups();
pl_hide(1);
expect('408 a delete that ends leaves no record', array(pl_left(), pl_record()), array(0, ''));
// A group that is refused leaves the range that passed.
pl_large(250);
pl_refuse_at(2);
pl_hide(1);
expect('408 a delete that stops records the range that passed', array(pl_range(), 1 === preg_match('/^[0-9a-f]{16}:250:150:0$/', pl_record())), array('250:150:0', true));
skyphusion_ai_embed_sent_stored(1, str_repeat('a', 32), 'skyphusion-ai', 180);
expect('432 a store removes the record of a removal', pl_record(), '');
pl_groups();
skyphusion_ai_embed_retry_removals();
expect('408 after that store the delete covers its passages again', array($GLOBALS['pl_sizes'], pl_record()), array(array(100, 100, 50), ''));
// The record of a drop of old passages stays for a store that writes none of them.
pl_large(350);
pl_refuse_at(2);
$pl_drop = array_slice(skyphusion_ai_embed_passage_ids(1, 350), 5);
skyphusion_ai_embed_delete_ids($pl_drop, str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
$pl_kept = pl_record();
skyphusion_ai_embed_sent_stored(1, str_repeat('a', 32), 'skyphusion-ai', 5);
expect('433 a store of the same count keeps the record of a drop', array(pl_range(), pl_record() === $pl_kept), array('350:250:5', true));
skyphusion_ai_embed_sent_stored(1, str_repeat('a', 32), 'skyphusion-ai', 6);
expect('433 a store of another count removes the record of a drop', pl_record(), '');
// A damaged record is not believed.
foreach (array('x', -5, 0, 251, '150.5') as $pl_bad) {
    pl_large(250);
    update_option(skyphusion_ai_embed_sent_name(1, str_repeat('a', 32), 'skyphusion-ai'), '0123456789abcdef:250:' . $pl_bad . ':0');
    pl_groups();
    $pl_state = pl_hide(1);
    expect('408 a record with from ' . $pl_bad . ' counts as none', array($pl_state, $GLOBALS['pl_sizes'], pl_left(), pl_record()), array('removed', array(100, 100, 50), 0, ''));
}
pl_large(250);
update_option(skyphusion_ai_embed_sent_name(1, str_repeat('a', 32), 'skyphusion-ai'), array('stamp' => array(), 'top' => 250, 'from' => 'x'));
pl_groups();
expect('408 a record that is an array counts as none', array(pl_hide(1), $GLOBALS['pl_sizes'], pl_left(), pl_record()), array('removed', array(100, 100, 50), 0, ''));
// A record that covers the whole list does not end it with no request.
pl_large(350);
update_option(skyphusion_ai_embed_sent_name(1, str_repeat('a', 32), 'skyphusion-ai'), '0123456789abcdef:350:200:0');
pl_groups();
$pl_state = skyphusion_ai_embed_delete_ids(array_slice(skyphusion_ai_embed_passage_ids(1, 350), 200), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
expect('408 removed is not said with no request', array($pl_state, $GLOBALS['pl_sizes']), array('removed', array(100, 50)));
// A list with a gap is not recorded.
pl_large(350);
pl_refuse_at(2);
$pl_gap = skyphusion_ai_embed_passage_ids(1, 350);
unset($pl_gap[10]);
skyphusion_ai_embed_delete_ids(array_values($pl_gap), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
expect('408 a list with a gap leaves no record', pl_record(), '');
// A store that ends during one delete request, with its own delete of the old passages there.
pl_large(350);
pl_groups(static function ($n) {
    if (2 === $n) {
        $url = $GLOBALS['cfais_last_request'];
        skyphusion_ai_embed_sent_stored(1, str_repeat('a', 32), 'skyphusion-ai', 200);
        skyphusion_ai_embed_delete_ids(array_slice(skyphusion_ai_embed_passage_ids(1, 350), 200), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
        $GLOBALS['cfais_last_request'] = $url;
        return null;
    }
    // Groups 3 and 4 are the delete of the store. Group 5 is the third of the first delete.
    return 5 === $n ? '{"success":false}' : null;
});
$pl_state = skyphusion_ai_embed_delete_ids(skyphusion_ai_embed_passage_ids(1, 350), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
expect('408 a store inside a delete request leaves no wrong record', array($pl_state, pl_range()), array('refused', ''));
// Another delete of the post ends during one delete request.
pl_large(350);
pl_groups(static function ($n) {
    if (2 === $n) {
        $url = $GLOBALS['cfais_last_request'];
        skyphusion_ai_embed_delete_ids(skyphusion_ai_embed_passage_ids(1, 350), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
        $GLOBALS['cfais_last_request'] = $url;
        return null;
    }
    return 6 < $n ? '{"success":false}' : null;
});
skyphusion_ai_embed_delete_ids(skyphusion_ai_embed_passage_ids(1, 350), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
expect('408 a delete does not bring back the record that another delete ended', array(pl_left(), pl_record()), array(0, ''));
// A store with a small place during a large delete.
pl_large(250);
pl_groups(static function ($n) {
    if (3 === $n) {
        skyphusion_ai_embed_sent_stored(1, str_repeat('a', 32), 'skyphusion-ai', 80);
        return '{"success":false}';
    }
    return null;
});
skyphusion_ai_embed_delete_ids(skyphusion_ai_embed_passage_ids(1, 250), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
expect('408 a store removes a record also when its count is at most 100', pl_record(), '');
// A store during the first group, before any group passed.
pl_large(250);
pl_groups(static function ($n) {
    if (1 === $n) {
        skyphusion_ai_embed_sent_stored(1, str_repeat('a', 32), 'skyphusion-ai', 80);
        return null;
    }
    return 3 === $n ? '{"success":false}' : null;
});
skyphusion_ai_embed_delete_ids(skyphusion_ai_embed_passage_ids(1, 250), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
expect('408 a store during the first group stops the recording', pl_record(), '');
// A store that drops nothing still stops the recording of a delete in progress.
pl_large(350);
pl_groups(static function ($n) {
    if (2 === $n) {
        skyphusion_ai_embed_sent_stored(1, str_repeat('a', 32), 'skyphusion-ai', 200);
        return null;
    }
    return 2 < $n ? '{"success":false}' : null;
});
skyphusion_ai_embed_delete_ids(skyphusion_ai_embed_passage_ids(1, 350), str_repeat('a', 32), 'skyphusion-ai', 'token', 1);
expect('408 a store during a delete stops the recording of that delete', pl_record(), '');
foreach (array('250:251:0', '250:0:0', '0:0:0', '250:x:0', '250:100:101', '250:100') as $pl_bad) {
    expect('408 the range ' . $pl_bad . ' is not read', skyphusion_ai_embed_sent_parse('0123456789abcdef:' . $pl_bad), null);
}
// The index goes away between two groups.
pl_large(250);
pl_groups(static function ($n) {
    if (2 === $n) {
        $GLOBALS['pl_missing']['a:skyphusion-ai'] = 410;
    }
    return null;
});
$pl_state = pl_hide(1);
expect('408 an index that goes away between two groups ends the removal', array($pl_state, count($GLOBALS['pl_sizes']), pl_places(1), skyphusion_ai_embed_pending_removals(), pl_record()), array('removed', 2, array(), array(), ''));
/** A store of this post, with a delete of it that stops during the upsert. */
function pl_delete_during_upsert($id, $count, $index, $then = array())
{
    $GLOBALS['pl_sizes'] = array();
    $done = false;
    $GLOBALS['cfais_body_from_request'] = static function () use ($id, $count, $index, $then, &$done) {
        $request = $GLOBALS['cfais_last_request'];
        if (!$done && '/upsert' === substr((string) $request['url'], -7)) {
            $done = true;
            $GLOBALS['cfais_body_from_request'] = static function () {
                if ('/delete_by_ids' !== substr((string) $GLOBALS['cfais_last_request']['url'], -14)) {
                    return $GLOBALS['pl_answer']();
                }
                $GLOBALS['pl_sizes'][] = 1;
                return 2 === count($GLOBALS['pl_sizes']) ? '{"success":false}' : $GLOBALS['pl_answer']();
            };
            $body = $GLOBALS['cfais_body_from_request'];
            $GLOBALS['pl_inside'] = skyphusion_ai_embed_delete_ids(skyphusion_ai_embed_passage_ids($id, $count), str_repeat('a', 32), $index, 'token', $id);
            $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
            $GLOBALS['cfais_last_request'] = $request;
            // Faults of the database for the calls after the delete.
            foreach ($then as $fault) {
                $GLOBALS[$fault] = true;
            }
        }
        return $GLOBALS['pl_answer']();
    };
}
$pl_long = embed_post(1, '', str_repeat('C ', 100000));
$pl_long_count = count(skyphusion_ai_embed_passages(skyphusion_ai_embed_text($pl_long, array('title', 'content', 'excerpt'))));
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_delete_during_upsert(1, $pl_long_count, 'skyphusion-ai');
skyphusion_ai_embed_sync_post($pl_long);
expect('408 a delete that starts during a store is cut by the store', array($GLOBALS['pl_inside'], pl_record()), array('refused', ''));
/** A record from an earlier delete of post 1, and a store of it that notes the record at its request. */
function pl_store_over_record($faults = array())
{
    $post = embed_post(1, '', str_repeat('C ', 100000));
    pl_large(400);
    $GLOBALS['cfais_posts_by_id'][1] = $post;
    update_option(skyphusion_ai_embed_sent_name(1, str_repeat('a', 32), 'skyphusion-ai'), '0123456789abcdef:600:64:0');
    unset($GLOBALS['pl_at_upsert']);
    $GLOBALS['cfais_body_from_request'] = static function () {
        if ('/upsert' === substr((string) $GLOBALS['cfais_last_request']['url'], -7)) {
            $GLOBALS['pl_at_upsert'] = pl_record();
        }
        return $GLOBALS['pl_answer']();
    };
    foreach ($faults as $fault) {
        $GLOBALS[$fault] = true;
    }
    $result = skyphusion_ai_embed_sync_post($post);
    $GLOBALS['pl_no_delete'] = false;
    $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
    return array($result['state'], $GLOBALS['pl_at_upsert'] ?? 'not sent');
}
// The first statement of a store removes the record before the request, which may be the last thing it does.
expect('408 the record is removed before the request of a store', pl_store_over_record(), array('embedded', ''));
expect('408 with a record that cannot be removed, nothing is sent', pl_store_over_record(array('pl_no_delete')), array('blocked', 'not sent'));
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_delete_during_upsert(1, $pl_long_count, 'skyphusion-ai', array('pl_no_delete'));
skyphusion_ai_embed_sync_post($pl_long);
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
$GLOBALS['pl_no_delete'] = false;
expect('408 a store that cannot remove that record keeps no hash', skyphusion_ai_embed_place_hash(1, str_repeat('a', 32), 'skyphusion-ai'), '');
// A stored post writes all of its passages again, so a later delete sends all of them.
$pl_long = embed_post(1, '', str_repeat('B ', 100000));
$pl_long_count = count(skyphusion_ai_embed_passages(skyphusion_ai_embed_text($pl_long, array('title', 'content', 'excerpt'))));
pl_large($pl_long_count);
pl_groups(static function ($n) {
    return 2 === $n ? '{"success":false}' : null;
});
pl_hide(1);
pl_groups();
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
$pl_state = skyphusion_ai_embed_sync_post($pl_long)['state'];
pl_hide(1);
expect('408 a post stored again after a delete that stopped is removed in full', array(100 < $pl_long_count, $pl_state, pl_left(), pl_places(1), skyphusion_ai_embed_pending_removals()), array(true, 'embedded', 0, array(), array()));
// The drop of old passages after a shorter text, stopped half way, goes on.
pl_large(350);
pl_groups(static function ($n) {
    return 2 === $n ? '{"success":false}' : null;
});
$pl_state = pl_store(1, 1, 'B');
expect('408 a drop of old passages that stops is blocked', array($pl_state, pl_left(), count(skyphusion_ai_embed_pending_removals())), array('blocked', 250, 1));
pl_groups();
skyphusion_ai_embed_retry_removals();
expect('408 the store again drops only what is left', array($GLOBALS['pl_sizes'], pl_left(), skyphusion_ai_embed_pending_removals()), array(array(100, 100, 49), 1, array()));
// A row that 0.9.5 left refused goes through with no action of the owner.
pl_large(1001);
$GLOBALS['cfais_posts_by_id'][1]['post_status'] = 'private';
skyphusion_ai_embed_places_save(1, array(array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'count' => 1001, 'hash' => '', 'absent' => array(), 'at' => '1.000000', 'emptied' => true)), skyphusion_ai_embed_places(1));
skyphusion_ai_embed_pending_write(1, str_repeat('a', 32), 'skyphusion-ai', 1001);
pl_groups();
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_removal_ensure();
$pl_queued = isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()]);
skyphusion_ai_embed_retry_removals();
expect('408 a removal that 0.9.5 could not send goes through after the update', array($pl_queued, count($GLOBALS['pl_sizes']), max($GLOBALS['pl_sizes']), pl_left(), pl_places(1), skyphusion_ai_embed_pending_removals()), array(true, 11, 100, 0, array(), array()));
// M2 of the review: after both record statements of a store fail, the record is not true.
/** Run $during while the next upsert is on the way. Its delete stops at the second group, and both record statements then fail. */
function pl_stale_record_store($during)
{
    $done = false;
    $GLOBALS['cfais_body_from_request'] = static function () use ($during, &$done) {
        $request = $GLOBALS['cfais_last_request'];
        if (!$done && '/upsert' === substr((string) $request['url'], -7)) {
            $done = true;
            $reply = $GLOBALS['pl_answer'];
            pl_refuse_at(2);
            $during();
            $GLOBALS['cfais_body_from_request'] = $reply;
            $GLOBALS['cfais_last_request'] = $request;
            $GLOBALS['pl_no_delete'] = true;
        }
        return $GLOBALS['pl_answer']();
    };
}
function pl_stale_record_done()
{
    $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
    $GLOBALS['pl_no_delete'] = false;
}
/** Retry until no removal waits. The number of runs, at most 30. */
function pl_runs()
{
    $runs = 0;
    while (array() !== skyphusion_ai_embed_pending_removals() && 30 > $runs) {
        skyphusion_ai_embed_retry_removals();
        ++$runs;
    }
    return $runs;
}
function pl_ids_in($place)
{
    return count($GLOBALS['pl_index'][$place] ?? array());
}
$pl_long = embed_post(1, '', str_repeat('C ', 100000));
$pl_long_count = count(skyphusion_ai_embed_passages(skyphusion_ai_embed_text($pl_long, array('title', 'content', 'excerpt'))));
// The waiting removal of an index that is not in use.
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_delete_during_upsert(1, $pl_long_count, 'skyphusion-ai', array('pl_no_delete'));
skyphusion_ai_embed_sync_post($pl_long);
pl_stale_record_done();
pl_refuse_at(1);
pl_hide(1);
pl_index_name('other-index');
pl_groups();
skyphusion_ai_embed_retry_removals();
expect('408 M2 a removal of an index not in use stays once more', array(0 < pl_left(), count(skyphusion_ai_embed_pending_removals()), pl_places(1)), array(true, 1, array()));
expect('408 M2 and the next run removes all of it', array(pl_runs(), pl_left(), skyphusion_ai_embed_pending_removals()), array(1, 0, array()));
// The take-back of the target of a move.
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
skyphusion_ai_embed_sync_post($pl_long);
pl_private_on();
pl_answers(pl_worker_reply('https://other.example', array('new-index')));
pl_delete_during_upsert(1, $pl_long_count, 'new-index', array('pl_no_delete'));
pl_hidden_during(1);
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($pl_long), $pl_created);
pl_stale_record_done();
pl_groups();
expect('408 M2 a take-back of a move target keeps the removal', array(0 < pl_ids_in('a:new-index'), count(skyphusion_ai_embed_pending_removals()), pl_places(1)), array(true, 1, array('a:skyphusion-ai:' . $pl_long_count)));
expect('408 M2 and the next run empties the target', array(pl_runs(), pl_ids_in('a:new-index'), pl_left(), skyphusion_ai_embed_pending_removals()), array(1, 0, $pl_long_count, array()));
// The post is deleted for good while the store is on the way, so its places are gone.
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_stale_record_store(static function () {
    skyphusion_ai_embed_on_delete(1);
    unset($GLOBALS['cfais_posts_by_id'][1], $GLOBALS['cfais_embed_meta'][1]);
});
skyphusion_ai_embed_sync_post($pl_long);
pl_stale_record_done();
pl_groups();
$pl_stayed = pl_left();
$pl_ran = pl_runs();
expect('408 M2 a post deleted for good during a store is removed in full', array($pl_stayed, $pl_ran, pl_left(), skyphusion_ai_embed_pending_removals()), array(100, 1, 0, array()));
// A shorter text drops old passages in the same store: that place also gets no hash.
pl_large($pl_long_count + 50);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_stale_record_store(static function () {
});
skyphusion_ai_embed_sync_post($pl_long);
pl_stale_record_done();
expect('408 a shorter store with a record that can be left keeps no hash', skyphusion_ai_embed_place_hash(1, str_repeat('a', 32), 'skyphusion-ai'), '');
// When the row of the second delete cannot be written, the place stays.
pl_large(100);
skyphusion_ai_embed_places_save(1, array(array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'count' => 100, 'hash' => '', 'absent' => array(), 'at' => '1.000000')), skyphusion_ai_embed_places(1));
$GLOBALS['cfais_option_write_fails'] = skyphusion_ai_embed_pending_name(1, str_repeat('a', 32), 'skyphusion-ai');
skyphusion_ai_embed_take_back_target(1, array('account_id' => str_repeat('a', 32), 'token' => 'token'), str_repeat('a', 32), 'skyphusion-ai', 100, false);
unset($GLOBALS['cfais_option_write_fails']);
expect('408 a take-back that cannot write its row keeps the place', array(pl_left(), pl_places(1)), array(0, array('a:skyphusion-ai:100')));
// When a store cannot write its place, the row of the take-back says that the store was open.
pl_large(100);
skyphusion_ai_embed_places_save(1, array(), skyphusion_ai_embed_places(1));
$GLOBALS['cfais_meta_write_fails'] = skyphusion_ai_embed_places_key();
skyphusion_ai_embed_take_back(1, array('account_id' => str_repeat('a', 32), 'token' => 'token'), str_repeat('a', 32), 'skyphusion-ai', 100, false);
unset($GLOBALS['cfais_meta_write_fails']);
expect('408 a take-back with no place keeps the removal once more', array(pl_left(), count(skyphusion_ai_embed_pending_removals())), array(0, 1));
expect('408 and the next run ends it', array(pl_runs(), skyphusion_ai_embed_pending_removals()), array(1, array()));
// A store that is killed after a delete during it: no statement fails, and the record is not true.
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_stale_record_store(static function () {
    skyphusion_ai_embed_on_delete(1);
    unset($GLOBALS['cfais_posts_by_id'][1], $GLOBALS['cfais_embed_meta'][1]);
});
$pl_dies = $GLOBALS['cfais_body_from_request'];
$GLOBALS['cfais_body_from_request'] = static function () use ($pl_dies) {
    $upsert = '/upsert' === substr((string) $GLOBALS['cfais_last_request']['url'], -7);
    $reply = $pl_dies();
    if ($upsert) {
        // Cloudflare applies the write, and the request of the site ends here.
        throw new RuntimeException('killed');
    }
    return $reply;
};
try {
    skyphusion_ai_embed_sync_post($pl_long);
} catch (RuntimeException $pl_killed) {
    pl_stale_record_done();
}
pl_groups();
$pl_stayed = pl_left();
$pl_ran = pl_runs();
expect('408 after a killed store and a delete for good, nothing stays', array(0 < $pl_stayed, $pl_ran, pl_left(), skyphusion_ai_embed_pending_removals()), array(true, 2, 0, array()));
// The row keeps the fact of an open store when the post and its places go away later.
foreach (array('not in use', 'not sent') as $pl_path) {
    pl_large(100);
    skyphusion_ai_embed_places_save(1, array(array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'count' => 100, 'hash' => '', 'absent' => array(), 'at' => '1.000000')), skyphusion_ai_embed_places(1));
    if ('not sent' === $pl_path) {
        skyphusion_ai_embed_removal_pending(1, 100);
    } else {
        skyphusion_ai_embed_pending_write(1, str_repeat('a', 32), 'skyphusion-ai', 100);
        pl_index_name('other-index');
        pl_refuse_at(1);
        skyphusion_ai_embed_retry_removals();
    }
    unset($GLOBALS['cfais_posts_by_id'][1], $GLOBALS['cfais_embed_meta'][1]);
    pl_groups();
    expect('408 an open store is known after the post is gone, ' . $pl_path, array(pl_runs(), pl_left(), skyphusion_ai_embed_pending_removals()), array(2, 0, array()));
}
// A removal from a row with no place that stops once is not sent once more after it passes.
pl_large(250);
skyphusion_ai_embed_pending_write(1, str_repeat('a', 32), 'skyphusion-ai', 250);
unset($GLOBALS['cfais_posts_by_id'][1], $GLOBALS['cfais_embed_meta'][1]);
pl_refuse_at(2);
skyphusion_ai_embed_retry_removals();
pl_groups();
expect('408 a row with no place ends at the run that passes', array(pl_runs(), pl_left(), skyphusion_ai_embed_pending_removals()), array(1, 0, array()));
// The waiting removal of an index not in use sends the higher count of the row and the place.
pl_large(250);
skyphusion_ai_embed_pending_write(1, str_repeat('a', 32), 'skyphusion-ai', 100);
pl_index_name('other-index');
pl_groups();
pl_runs();
expect('408 a removal of an index not in use names all passages of the place', array(array_sum($GLOBALS['pl_sizes']), pl_left(), pl_places(1)), array(250, 0, array()));
// A row is forgotten under the name that it has, also when its data names another place.
pl_large(5);
skyphusion_ai_embed_pending_write(1, str_repeat('a', 32), 'skyphusion-ai', 5, array(), skyphusion_ai_embed_pending_name(1, str_repeat('a', 32), 'first-index'));
pl_index_name('other-index');
expect('408 a row with another name ends', array(pl_runs(), skyphusion_ai_embed_pending_removals()), array(1, array()));
// The largest count ends in each of the three paths, with one second for each request.
foreach (array('remove' => 'skyphusion-ai', 'not in use' => 'other-index', 'take-back' => 'other-index') as $pl_path => $pl_current) {
    pl_large(10000);
    skyphusion_ai_embed_places_save(1, array(array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'count' => 10000, 'hash' => '', 'absent' => array(), 'at' => '1.000000')), skyphusion_ai_embed_places(1));
    pl_index_name($pl_current);
    $pl_now = 0.0;
    $GLOBALS['skyphusion_ai_embed_clock'] = static function () use (&$pl_now) {
        return $pl_now;
    };
    pl_groups(static function () use (&$pl_now) {
        $pl_now += 1.0;
        return null;
    });
    if ('take-back' === $pl_path) {
        skyphusion_ai_embed_take_back_target(1, array('account_id' => str_repeat('a', 32), 'token' => 'token'), str_repeat('a', 32), 'skyphusion-ai', 10000, false);
    } else {
        $GLOBALS['cfais_posts_by_id'][1]['post_status'] = 'private';
        skyphusion_ai_embed_removal_pending(1, 10000);
    }
    $pl_ran = pl_runs();
    unset($GLOBALS['skyphusion_ai_embed_clock']);
    echo '408 runs for 10000 passages, ' . $pl_path . ': ' . $pl_ran . ', deletes: ' . count($GLOBALS['pl_sizes']) . "\n";
    expect('408 10000 passages end with no row, ' . $pl_path, array(30 > $pl_ran, pl_left(), pl_places(1), skyphusion_ai_embed_pending_removals()), array(true, 0, array(), array()));
}
// A removal with no failure sends each id once and keeps no row.
foreach (array(1, 100, 350) as $pl_total) {
    pl_large($pl_total);
    pl_groups();
    pl_hide(1);
    skyphusion_ai_embed_retry_removals();
    expect('408 a removal of ' . $pl_total . ' with no failure makes no second pass', array(array_sum($GLOBALS['pl_sizes']), skyphusion_ai_embed_pending_removals()), array($pl_total, array()));
}
// Issue 432: the read of the store finds no row, as on a late read replica.
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_refuse_at(2);
pl_hide(1);
pl_groups();
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
$GLOBALS['pl_blind_read'] = true;
$pl_state = skyphusion_ai_embed_sync_post($pl_long)['state'];
unset($GLOBALS['pl_blind_read']);
pl_groups();
pl_hide(1);
expect('432 a store with a late read hides no record from itself', array($pl_state, array_sum($GLOBALS['pl_sizes']), pl_left()), array('embedded', $pl_long_count, 0));
// Issue 433: the record of a delete stays, and the text is shorter at the next store.
pl_large($pl_long_count);
$GLOBALS['cfais_posts_by_id'][1] = $pl_long;
pl_delete_during_upsert(1, $pl_long_count, 'skyphusion-ai', array('pl_fail_read', 'pl_no_delete'));
skyphusion_ai_embed_sync_post($pl_long);
pl_stale_record_done();
unset($GLOBALS['pl_fail_read']);
$pl_stale = pl_range();
pl_groups();
$pl_state = pl_store(1, 1, 'short');
pl_hide(1);
skyphusion_ai_embed_retry_removals();
expect('433 a shorter text after a record that stayed leaves no passage', array($pl_stale, $pl_state, pl_left(), skyphusion_ai_embed_pending_removals()), array($pl_long_count . ':' . ($pl_long_count - 100) . ':0', 'embedded', 0, array()));
// With one group for each run, the drop ends, and it sends each id once.
pl_large($pl_long_count);
$pl_now = 0.0;
$GLOBALS['skyphusion_ai_embed_clock'] = static function () use (&$pl_now) {
    return $pl_now;
};
$pl_slow = static function () use (&$pl_now) {
    $pl_now += 100.0;
    return null;
};
pl_groups($pl_slow);
$pl_state = pl_store(1, 1, 'short');
$pl_first = $GLOBALS['pl_sizes'];
$pl_held = pl_places(1);
pl_groups($pl_slow);
$pl_ran = pl_runs();
unset($GLOBALS['skyphusion_ai_embed_clock']);
expect('433 with one group for each run the drop keeps the higher count', array($pl_state, $pl_first, $pl_held), array('blocked', array(100), array('a:skyphusion-ai:' . $pl_long_count)));
expect('433 and ends in a known number of runs', array($pl_ran, $GLOBALS['pl_sizes'], pl_left(), pl_places(1), skyphusion_ai_embed_pending_removals()), array(4, array(100, 100, 100, $pl_long_count - 401), 1, array('a:skyphusion-ai:1'), array()));
// Issue 431: one save has one time limit, also with two places.
pl_large(2000);
$pl_two = skyphusion_ai_embed_places(1);
$pl_two[] = array_merge($pl_two[0], array('index' => 'old-index'));
skyphusion_ai_embed_places_save(1, $pl_two, skyphusion_ai_embed_places(1));
$GLOBALS['pl_index']['a:old-index'] = $GLOBALS['pl_index']['a:skyphusion-ai'];
$pl_now = 0.0;
$GLOBALS['skyphusion_ai_embed_clock'] = static function () use (&$pl_now) {
    return $pl_now;
};
$pl_slow = static function () use (&$pl_now) {
    $pl_now += 1.0;
    return null;
};
pl_groups($pl_slow);
pl_hide(1);
expect('431 a save with two places waits one limit, and each place gets a group', array($pl_now, count($GLOBALS['pl_sizes']), pl_ids_in('a:skyphusion-ai'), pl_ids_in('a:old-index'), count(skyphusion_ai_embed_pending_removals()), isset($GLOBALS['skyphusion_ai_embed_send_until'])), array(11.0, 11, 1000, 1900, 2, false));
// The next post of the same request gets its own limit.
pl_store(2, 1);
for ($pl_part = 1; $pl_part < 250; $pl_part++) {
    $GLOBALS['pl_index']['a:skyphusion-ai']['p2-' . $pl_part] = array('id' => 'p2-' . $pl_part, 'values' => array(0.25, 0.5));
}
skyphusion_ai_embed_place_accepted(2, str_repeat('a', 32), 'skyphusion-ai', 250, '');
pl_groups($pl_slow);
expect('431 the next post in the same request gets its own limit', array(pl_hide(2), $GLOBALS['pl_sizes']), array('removed', array(100, 100, 50)));
unset($GLOBALS['skyphusion_ai_embed_clock']);
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
// Issue 427 (N42): a 0.9.1 record of a long post is read in parts, each try from
// where the one before stopped.
/** Each read takes 4 seconds, so one save reads 3 times. */
function pl_slow_reads()
{
    $GLOBALS['skyphusion_ai_embed_clock'] = static function () {
        return 4.0 * count(pl_sent('get_by_ids'));
    };
}
/** A 0.9.1 record of so many passages, with these entries in the index. */
function pl_long_legacy($id, $count, $numbers)
{
    pl_fresh();
    pl_legacy($id, '');
    skyphusion_ai_embed_part_set($id, $count);
    foreach ($numbers as $number) {
        $name = 'p' . $id . (0 === $number ? '' : '-' . $number);
        $GLOBALS['pl_index']['a:skyphusion-ai'][$name] = array('id' => $name, 'values' => array(0.25, 0.5));
    }
    pl_slow_reads();
}
function pl_seek($id)
{
    $places = skyphusion_ai_embed_places($id);
    return array((int) ($places[0]['seek']['next'] ?? 0), (string) ($places[0]['account'] ?? 'none'));
}

pl_long_legacy(4270, 10000, array(9999));
pl_hide(4270);
$pl_first = pl_seek(4270);
expect('427 one try stops at its time limit and keeps the place and the waiting row', array(count(pl_sent('get_by_ids')), $pl_first, count(skyphusion_ai_embed_pending_removals())), array(3, array(60, ''), 1));
pl_hide(4270);
expect('427 the next try goes on from there', array(pl_seek(4270)[0], pl_held('a:skyphusion-ai')), array(120, array('p4270-9999')));
$pl_tries = 2;
$pl_last = 120;
$pl_up = true;
while (array() !== skyphusion_ai_embed_pending_removals() && 300 > $pl_tries) {
    skyphusion_ai_embed_retry_removals();
    ++$pl_tries;
    if (array() !== skyphusion_ai_embed_pending_removals()) {
        $pl_up = $pl_up && pl_seek(4270)[0] > $pl_last;
        $pl_last = pl_seek(4270)[0];
    }
}
expect('427 the position goes up at each try, the work ends and the last passage is deleted', array($pl_up, 300 > $pl_tries, pl_held('a:skyphusion-ai'), pl_places(4270), count(skyphusion_ai_embed_pending_removals()), count(pl_sent('get_by_ids'))), array(true, true, array(), array(), 0, 500));

pl_long_legacy(4271, 250, range(0, 249));
pl_hide(4271);
$pl_tries = 1;
while (array() !== skyphusion_ai_embed_pending_removals() && 30 > $pl_tries) {
    skyphusion_ai_embed_retry_removals();
    ++$pl_tries;
}
expect('427 entries found before a stop are deleted, and none is left', array(30 > $pl_tries, pl_held('a:skyphusion-ai'), pl_places(4271)), array(true, array(), array()));

pl_long_legacy(4272, 200, array());
pl_hide(4272);
$pl_at = pl_seek(4272)[0];
$GLOBALS['pl_fail'] = array('get_by_ids' => 'refused');
skyphusion_ai_embed_retry_removals();
expect('427 a failed read is not finished: the position and the row stay', array($pl_at, pl_seek(4272)[0], count(skyphusion_ai_embed_pending_removals())), array(60, 60, 1));
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_retry_removals();
skyphusion_ai_embed_retry_removals();
expect('427 with each id read and none found, the row says not in this index', array_map(static function ($row) { return count($row['absent']); }, skyphusion_ai_embed_pending_removals()), array(1));

pl_long_legacy(4273, 200, array(150));
$GLOBALS['cfais_posts_by_id'][4273]['post_content'] .= ' Newer text.';
$pl_states = array();
for ($pl_tries = 0; $pl_tries < 6 && 'embedded' !== end($pl_states); $pl_tries++) {
    $pl_states[] = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][4273])['state'];
}
// The fourth try stores and has no time left for the old passages, so one more try drops them.
expect('427 a store of a long 0.9.1 record also goes on where it stopped', array($pl_states, count(pl_sent('get_by_ids')), pl_held('a:skyphusion-ai'), pl_places(4273)), array(array('blocked', 'blocked', 'blocked', 'blocked', 'embedded'), 12, array('p4273'), array('a:skyphusion-ai:1')));
unset($GLOBALS['skyphusion_ai_embed_clock']);

// Issue 435 (N43): a post that was never sent leaves no waiting removal.
function pl_spent($spent)
{
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    $day = function_exists('skyphusion_ai_neuron_today') ? skyphusion_ai_neuron_today() : gmdate('Y-m-d');
    update_option(skyphusion_ai_embed_option_name(), array_merge($config, array('limit' => $spent ? 1 : 0, 'day' => $day, 'neurons' => 5)), false);
}
function pl_gone($id)
{
    $GLOBALS['pl_log'] = array();
    skyphusion_ai_embed_on_delete($id);
    return array(count(skyphusion_ai_embed_pending_removals()), count(pl_sent('delete_by_ids')), count(pl_sent('get_by_ids')));
}

pl_fresh();
pl_store(4349, 1);
pl_spent(true);
expect('435 a store that the limit stops, then a delete, leaves no row and sends nothing', array(pl_store(4350, 3), pl_gone(4350)), array('limit', array(0, 0, 0)));

pl_fresh();
pl_store(4356, 1);
$GLOBALS['cfais_body_from_request'] = static function () {
    // A model call with no vectors, as when the model refuses the call.
    return '' === (string) ($GLOBALS['cfais_last_request']['url'] ?? '') ? '{"success":false,"errors":[{"code":3036}]}' : $GLOBALS['pl_answer']();
};
$pl_state = pl_store(4357, 3);
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('435 a store that the model call stops, then a delete, leaves no row', array($pl_state, skyphusion_ai_embed_failed(4357), pl_gone(4357)), array('blocked', true, array(0, 0, 0)));

pl_fresh();
$GLOBALS['pl_fail'] = array('index' => 'refused');
$pl_state = pl_store(4351, 3);
$GLOBALS['pl_fail'] = array();
expect('435 a store that the index check stops, then a delete, leaves no row', array($pl_state, skyphusion_ai_embed_failed(4351), pl_gone(4351)), array('blocked', true, array(0, 0, 0)));

pl_fresh();
pl_spent(true);
pl_store(4352, 3);
skyphusion_ai_embed_removal_pending(4352, 0);
expect('435 and with no removal that can be sent now, no row waits', count(skyphusion_ai_embed_pending_removals()), 0);

pl_fresh();
pl_write(4353, 3);
skyphusion_ai_embed_fail_set(4353, true);
$GLOBALS['pl_index']['a:skyphusion-ai']['p4353'] = array('id' => 'p4353', 'values' => array(0.25, 0.5));
pl_spent(true);
pl_store(4353, 3);
$pl_after = pl_gone(4353);
expect('435 a failed mark with no unsent mark can be a lost reply: the entry is deleted', array(0 < $pl_after[1], pl_held('a:skyphusion-ai')), array(true, array()));

pl_fresh();
pl_write(4354, 3);
skyphusion_ai_embed_fail_set(4354, true);
$GLOBALS['pl_fail'] = array('get_by_ids' => 'refused', 'delete_by_ids' => 'refused');
$pl_after = pl_gone(4354);
expect('435 when the request fails, the row stays', $pl_after[0], 1);

pl_fresh();
pl_spent(true);
pl_store(4355, 3);
pl_spent(false);
$pl_state = pl_store(4355, 3);
$pl_marked = get_post_meta(4355, skyphusion_ai_embed_unsent_key(), true);
skyphusion_ai_embed_places_save(4355, array(), skyphusion_ai_embed_places(4355));
skyphusion_ai_embed_hash_set(4355, '');
skyphusion_ai_embed_part_set(4355, 0);
expect('435 a request that was sent ends the mark', array($pl_state, $pl_marked, skyphusion_ai_embed_unsent(4355)), array('embedded', '', false));

// Issue 447: one test for each guard of a record that no other test needs.

// A record of a delete with another top does not give its position to this delete.
pl_large(120);
update_option(skyphusion_ai_embed_sent_name(1, $pl_a, 'skyphusion-ai'), '0123456789abcdef:350:250:5');
pl_groups();
$pl_state = skyphusion_ai_embed_delete_ids(array_slice(skyphusion_ai_embed_passage_ids(1, 320), 200), $pl_a, 'skyphusion-ai', (string) skyphusion_ai_embed_credentials()['token'], 1);
expect('447 N40 a record with another top: all 120 ids are sent', array($pl_state, $GLOBALS['pl_sizes']), array('removed', array(100, 20)));

// A read position of one index is not used in another one.
pl_fresh();
$GLOBALS['skyphusion_ai_embed_clock'] = static function () {
    return 1000.0;
};
$pl_read_here = static function ($index) use ($pl_a) {
    $seek = array('key' => skyphusion_ai_embed_place_key($pl_a, 'skyphusion-ai'), 'next' => 60, 'found' => false);
    // The time is used after one read.
    return skyphusion_ai_embed_ids_here(4358, 200, $pl_a, $index, (string) skyphusion_ai_embed_credentials()['token'], $seek, 0.0)['seek']['next'];
};
$pl_step = SKYPHUSION_AI_EMBED_READ_IDS;
expect('447 N42 a read position is used again only in its own index', array($pl_read_here('skyphusion-ai'), $pl_read_here('other-index')), array(60 + $pl_step, $pl_step));

// A save inside a longer call does not make the time limit of that call longer.
pl_fresh();
pl_write(4359, 1);
$pl_limits = array();
$GLOBALS['skyphusion_ai_embed_send_until'] = 1002.0;
$GLOBALS['cfais_body_from_request'] = static function () use (&$pl_limits) {
    $pl_limits[] = $GLOBALS['skyphusion_ai_embed_send_until'] ?? null;
    return $GLOBALS['pl_answer']();
};
$pl_state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][4359])['state'];
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('447 N44 a save keeps the shorter limit of the outer call', array($pl_state, array_values(array_unique($pl_limits)), $GLOBALS['skyphusion_ai_embed_send_until']), array('embedded', array(1002.0), 1002.0));
unset($GLOBALS['skyphusion_ai_embed_send_until'], $GLOBALS['skyphusion_ai_embed_clock']);

// The never-sent mark does not end a removal of 0.9.6 that already waits, for a post with no place.
pl_fresh();
pl_write(4361, 1);
skyphusion_ai_embed_unsent_note(4361);
skyphusion_ai_embed_pending_write(4361, '', 'skyphusion-ai', 1);
skyphusion_ai_embed_removal_pending(4361, 7);
$pl_row = skyphusion_ai_embed_pending_read(skyphusion_ai_embed_pending_name(4361, '', 'skyphusion-ai'));
expect('447 N43 a waiting row of 0.9.6 is kept up to date despite the mark', (int) ($pl_row['count'] ?? 0), 7);

// A post with a place gets no mark, and an old mark does not count for it.
pl_fresh();
pl_store(4362, 1);
skyphusion_ai_embed_unsent_note(4362);
expect('447 N43 a post with a place gets no mark', get_post_meta(4362, skyphusion_ai_embed_unsent_key(), true), '');
update_post_meta(4362, skyphusion_ai_embed_unsent_key(), '1');
expect('447 N43 a mark does not count for a post with a place', skyphusion_ai_embed_unsent(4362), false);

// Issue 430 (N45): no record of a large delete stays behind.
$pl_a_account = str_repeat('a', 32);
pl_large(150, 4300);
$pl_left_record = skyphusion_ai_embed_sent_name(4300, $pl_a_account, 'skyphusion-ai');
update_option($pl_left_record, '0123456789abcdef:150:50:0');
$pl_state = skyphusion_ai_embed_delete_ids(array('p4300'), str_repeat('b', 32), 'skyphusion-ai', 'token', 4300);
update_option(skyphusion_ai_embed_sent_name(4300, str_repeat('b', 32), 'skyphusion-ai'), '0123456789abcdef:150:50:0');
skyphusion_ai_embed_delete_ids(array('p4300'), str_repeat('b', 32), 'skyphusion-ai', 'token', 4300);
expect('430 a delete that is held removes the record of its place', array($pl_state, isset($GLOBALS['cfais_options'][skyphusion_ai_embed_sent_name(4300, str_repeat('b', 32), 'skyphusion-ai')])), array('held', false));
$pl_state = skyphusion_ai_embed_delete_ids(array('p4300'), $pl_a_account, 'skyphusion-ai', (string) skyphusion_ai_embed_credentials()['token'], 4300);
expect('430 a short delete that passes removes a record that an earlier call left', array($pl_state, isset($GLOBALS['cfais_options'][$pl_left_record])), array('removed', false));

pl_large(1, 4301);
$pl_mine = skyphusion_ai_embed_sent_name(4301, $pl_a_account, 'skyphusion-ai');
$pl_far = skyphusion_ai_embed_sent_name(4301, $pl_a_account, 'other-index');
$pl_far_row = skyphusion_ai_embed_pending_name(4302, $pl_a_account, 'other-index');
update_option($pl_mine, '0123456789abcdef:150:50:0');
update_option($pl_far, '0123456789abcdef:150:50:0');
update_option($pl_far_row, array('count' => 3, 'account' => $pl_a_account, 'index' => 'other-index', 'at' => '1'));
$pl_state = skyphusion_ai_embed_delete_index(true)['state'];
expect('430 Delete index removes the records of its index only, and no waiting row of another', array($pl_state, isset($GLOBALS['cfais_options'][$pl_mine]), isset($GLOBALS['cfais_options'][$pl_far]), isset($GLOBALS['cfais_options'][$pl_far_row])), array('deleted', false, true, true));

foreach (array('network' => array(), 'network_large' => range(1001, 1005)) as $pl_case => $pl_kept_sites) {
    $pl_lines_out = array();
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/worker-uninstall.php') . ' ' . $pl_case . ' 2>&1', $pl_lines_out, $pl_code);
    $pl_out = json_decode((string) end($pl_lines_out), true);
    $pl_own = preg_grep('/^skyphusion_ai_embed_(sent|count|unremoved)_/', $pl_out['options'] ?? array('skyphusion_ai_embed_sent_x'));
    expect('430 uninstall on ' . $pl_case . ' removes the rows from each site it reads and ends on its own site', array($pl_code, $pl_own, $pl_out['other'] ?? null, $pl_out['left'] ?? null, $pl_out['blog'] ?? 0), array(0, array(), array('other_plugin_row'), $pl_kept_sites, 1));
}

$GLOBALS['wpdb'] = $pl_plain_db;
// The records cannot be listed.
pl_left_out();
$GLOBALS['wpdb']->held_fails = true;
$pl_lines = pl_reconcile();
$GLOBALS['wpdb']->held_fails = false;
expect('345 N16 a failed query for the records removes nothing', array(pl_lines($pl_lines, 'outside_selection|state|removed'), pl_sent('delete_by_ids')), array(array('embed_outside_selection=unread', 'embed_state=unread', 'embed_removed=0'), array()));
// The settings cannot be read after the first batch.
pl_fresh();
foreach (range(781, 786) as $pl_id) {
    pl_store($pl_id, 1);
    $GLOBALS['cfais_posts_by_id'][$pl_id]['post_type'] = 'page';
}
$pl_saved_config = get_option(skyphusion_ai_embed_option_name());
$pl_request = $GLOBALS['cfais_after_request'];
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pl_request) {
    if ('/delete_by_ids' === substr($url, -14) && 1 === count(pl_sent('delete_by_ids'))) {
        unset($GLOBALS['cfais_options'][skyphusion_ai_embed_option_name()]);
    }
    return $pl_request($url, $args);
};
$pl_lines = pl_reconcile(array(), array('batch' => 2));
$GLOBALS['cfais_after_request'] = $pl_request;
update_option(skyphusion_ai_embed_option_name(), $pl_saved_config, false);
expect('345 N16 no later batch is judged when the settings give off', array(count(pl_sent('delete_by_ids')), pl_lines($pl_lines, 'state|removed')), array(2, array('embed_state=off', 'embed_removed=2')));
// N17: a place of another site is kept.
pl_fresh();
pl_store(791, 1);
pl_store(792, 1);
$pl_meta = $GLOBALS['cfais_embed_meta'][791][skyphusion_ai_embed_places_key()];
$pl_meta[0]['site'] = 'other.example';
$GLOBALS['cfais_embed_meta'][791][skyphusion_ai_embed_places_key()] = array($pl_meta[0], array_merge($pl_meta[0], array('index' => 'old-index', 'site' => skyphusion_ai_embed_site_key())));
$GLOBALS['cfais_embed_meta'][792][skyphusion_ai_embed_places_key()][0]['site'] = 'other.example';
$GLOBALS['cfais_posts_by_id'][791]['post_type'] = 'page';
$GLOBALS['cfais_posts_by_id'][792]['post_type'] = 'page';
$pl_lines = pl_reconcile();
expect('345 N17 one delete, for the place of this site only', array(count(pl_sent('delete_by_ids')), count(pl_sent('old-index delete_by_ids')), pl_held('a:skyphusion-ai'), pl_places(791), pl_places(792)), array(1, 1, array('p791', 'p792'), array('a:skyphusion-ai:1'), array('a:skyphusion-ai:1')));
expect('345 N17 the kept places are counted by post', pl_lines($pl_lines, 'removed|kept_other_site|state'), array('embed_state=reconciled', 'embed_removed=1', 'embed_kept_other_site=2'));
// N17: a post in the selection with no text keeps the place of another site too.
pl_fresh();
pl_store(793, 1);
$pl_meta = $GLOBALS['cfais_embed_meta'][793][skyphusion_ai_embed_places_key()][0];
$GLOBALS['cfais_embed_meta'][793][skyphusion_ai_embed_places_key()] = array(array_merge($pl_meta, array('site' => 'other.example')), array_merge($pl_meta, array('index' => 'old-index', 'site' => skyphusion_ai_embed_site_key())));
$GLOBALS['cfais_posts_by_id'][793] = array_merge($GLOBALS['cfais_posts_by_id'][793], array('post_title' => '', 'post_content' => '', 'post_excerpt' => ''));
$pl_lines = pl_reconcile(array($GLOBALS['cfais_posts_by_id'][793]));
expect('345 N17 a post with no text is removed for this site only', array(count(pl_sent('delete_by_ids')), count(pl_sent('old-index delete_by_ids')), pl_held('a:skyphusion-ai'), pl_places(793)), array(1, 1, array('p793'), array('a:skyphusion-ai:1')));
expect('345 N17 and its kept place is counted', pl_lines($pl_lines, 'outside_selection|removed|kept_other_site|state'), array('embed_outside_selection=0', 'embed_state=reconciled', 'embed_removed=1', 'embed_kept_other_site=1'));
// A save of a hidden post removes each place, as before.
pl_fresh();
pl_store(794, 1);
$GLOBALS['cfais_embed_meta'][794][skyphusion_ai_embed_places_key()][0]['site'] = 'other.example';
pl_hide(794);
expect('345 N17 a save of a hidden post still removes the place of another site', array(pl_held('a:skyphusion-ai'), pl_places(794)), array(array(), array()));
// N18: 50,000 records, and never more rows than one batch.
pl_fresh();
for ($pl_id = 1; $pl_id <= 50000; $pl_id++) {
    $GLOBALS['cfais_embed_meta'][$pl_id] = array(skyphusion_ai_embed_part_key() => '1');
}
$GLOBALS['skyphusion_ai_embed_posts'] = array();
$pl_most = 0;
$pl_read = 0;
$pl_walk = skyphusion_ai_embed_each_batch(
    function ($rows) use (&$pl_most, &$pl_read) {
        $pl_most = max($pl_most, count($rows));
        $pl_read += count($rows);
    },
    0,
    skyphusion_ai_embed_reconcile_source()
);
expect('345 N18 50,000 records are read and never more than one batch is held', array($pl_read, $pl_most), array(50000, (int) skyphusion_ai_embed_cursor()['batch']));
$pl_callers = array();
foreach (glob(dirname(__DIR__) . '/{*,includes/*}.php', GLOB_BRACE) as $pl_file) {
    preg_match_all('/(?<!function )skyphusion_ai_embed_(?:reconcile_all|reconcile_source|outside_count)\(/', file_get_contents($pl_file), $pl_found);
    $pl_callers[basename($pl_file)] = count($pl_found[0]);
}
expect('345 N18 only the command line code reads the wider list', array_filter($pl_callers), array('embed.php' => 4));
pl_fresh();
