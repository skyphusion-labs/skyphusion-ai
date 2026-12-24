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
    preg_match('#accounts/([0-9a-f]+)/vectorize/v2/indexes(?:/([^/]+))?(?:/([^/]+))?$#', $url, $at);
    $place = substr($at[1], 0, 1) . ':' . ($at[2] ?? '');
    $suffix = $at[3] ?? '';
    $GLOBALS['pl_log'][] = trim($method . ' ' . $place . ' ' . $suffix);
    $fail = $GLOBALS['pl_fail'][$suffix] ?? '';
    if ('refused' === $fail) {
        return '{"success":false}';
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
        foreach (explode("\n", trim($sent)) as $line) {
            $row = json_decode($line, true);
            $GLOBALS['pl_index'][$place][$row['id']] = $row;
        }
    }
    $input = json_decode($sent, true);
    if ('delete_by_ids' === $suffix) {
        foreach ($input['ids'] as $id) {
            unset($GLOBALS['pl_index'][$place][$id]);
        }
    }
    if ('get_by_ids' === $suffix) {
        $found = array();
        foreach ($input['ids'] as $id) {
            if (isset($GLOBALS['pl_index'][$place][$id])) {
                $found[] = $GLOBALS['pl_index'][$place][$id];
            }
        }
        return json_encode(array('success' => true, 'result' => array('vectors' => $found)));
    }
    if ('DELETE' === $method) {
        unset($GLOBALS['pl_index'][$place]);
    }
    return '{"success":true,"result":{}}';
};

function pl_account($letter)
{
    if ('b' === $letter) {
        putenv('CLOUDFLARE_API_KEY=' . str_repeat('b', 32) . ':other-account-token');
        return;
    }
    putenv('CLOUDFLARE_API_KEY=sentinel-token-' . str_repeat('a', 30));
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
expect('N23 a refused write saves no place', skyphusion_ai_embed_places_stored(1), array());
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
pl_account('b');
pl_hide(5);
expect('N25 one read in the current index', $GLOBALS['pl_log'], array('POST b:skyphusion-ai get_by_ids'));
expect('N25 the entry in the other account stays', pl_held('a:skyphusion-ai'), array('p5'));
$pl_open = skyphusion_ai_embed_unfinished();
expect('N25 it is counted as not in this index', array($pl_open['unknown'], $pl_open['absent']), array(1, 1));
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_retry_removals();
expect('N25 it is not read there again', $GLOBALS['pl_log'], array());
pl_account('a');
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
skyphusion_ai_embed_places_save(10, array(array('account' => $pl_a, 'index' => 'Bad Name', 'count' => 1, 'hash' => 'h')));
skyphusion_ai_embed_hash_set(10, 'h');
pl_write(10, 1);
pl_hide(10);
skyphusion_ai_embed_retry_removals();
expect('N28 a bad index name is never in a request', $GLOBALS['pl_log'], array('POST a:skyphusion-ai get_by_ids'));
expect('and the record is kept as place not known', array(pl_places(10), skyphusion_ai_embed_unfinished()['absent']), array(array(), 1));
$GLOBALS['pl_log'] = array();
expect('SM-18 a record that names another account sends no request', array(skyphusion_ai_embed_delete_ids(array('p10'), $pl_b, 'skyphusion-ai', 'token'), $GLOBALS['pl_log']), array('held', array()));
expect('SM-18 a bad index name sends no request', array(skyphusion_ai_embed_delete_ids(array('p10'), $pl_a, '../x', 'token'), $GLOBALS['pl_log']), array('held', array()));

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
    public function prepare($query, ...$args)
    {
        $this->keys = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
        return parent::prepare($query, ...$args);
    }
    public function get_col($query)
    {
        if (strpos($query, 'FROM wp_options') !== false) {
            return parent::get_col($query);
        }
        $found = array();
        foreach ($GLOBALS['cfais_embed_meta'] as $id => $meta) {
            if (array_intersect(array_keys($meta), $this->keys)) {
                $found[] = (string) $id;
            }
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
pl_account('b');
expect('the newer text is stored in B', pl_store(26, 1, 'B'), 'embedded');
pl_account('a');
$GLOBALS['pl_log'] = array();
expect('one save in A stores it there again', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][26])['state'], pl_sent('upsert')), array('embedded', array('POST a:skyphusion-ai upsert')));

// A move keeps the hash and count of the place that it copies.
pl_fresh();
pl_store(27, 3);
$pl_text = skyphusion_ai_embed_places_stored(27)[0];
pl_account('b');
pl_store(27, 1, 'B');
pl_account('a');
$pl_created = true;
skyphusion_ai_embed_move_batch('new-index', array($GLOBALS['cfais_posts_by_id'][27]), $pl_created);
$pl_after = skyphusion_ai_embed_places_stored(27);
expect('the move keeps the count of the copied place', pl_places(27), array('a:new-index:3', 'a:skyphusion-ai:3', 'b:skyphusion-ai:1'));
expect('and its hash, at both ends', array($pl_after[0]['hash'], $pl_after[2]['hash']), array($pl_text['hash'], $pl_text['hash']));

// N29: each earlier place is kept, with its count, until its removal is done.
pl_fresh();
pl_store(11, 3);
pl_account('b');
pl_store(11, 3);
pl_account('a');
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

unset($GLOBALS['cfais_body_from_request'], $GLOBALS['skyphusion_ai_embed_posts']);
$GLOBALS['cfais_options'] = $pl_prev['options'];
$GLOBALS['cfais_stored'] = $pl_prev['stored'];
$GLOBALS['cfais_store'] = $pl_prev['store'];
$GLOBALS['cfais_embed_meta'] = $pl_prev['meta'];
$GLOBALS['cfais_posts_by_id'] = $pl_prev['by_id'];
$GLOBALS['wpdb'] = $pl_prev['wpdb'];
putenv(false === $pl_prev['key'] ? 'CLOUDFLARE_API_KEY' : 'CLOUDFLARE_API_KEY=' . $pl_prev['key']);
putenv(false === $pl_prev['account'] ? 'CLOUDFLARE_ACCOUNT_ID' : 'CLOUDFLARE_ACCOUNT_ID=' . $pl_prev['account']);
