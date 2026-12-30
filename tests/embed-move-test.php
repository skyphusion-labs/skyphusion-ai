<?php
/**
 * A move of posts with many passages, and of posts that the index does not return (issues #358 and #361).
 * Loaded after embed-proof-test.php, which has the helpers of the index stand-in.
 */

/** Move to another index with WP-CLI. Gives the output. */
function mv_run($batch = 0)
{
    pf_next();
    $GLOBALS['mv_most'] = 0;
    $GLOBALS['cfais_cli_log'] = array();
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    $request = $GLOBALS['cfais_after_request'];
    $GLOBALS['cfais_after_request'] = static function ($url, $args) use ($request) {
        if ('/get_by_ids' === substr($url, -11)) {
            $GLOBALS['mv_most'] = max($GLOBALS['mv_most'], count(json_decode($args['body'], true)['ids']));
        }
        return $request($url, $args);
    };
    skyphusion_ai_embed_cli(array('move'), array('index' => 'new-index') + ($batch ? array('batch' => (string) $batch) : array()));
    $GLOBALS['cfais_after_request'] = $request;
    return $GLOBALS['cfais_cli_log'];
}

/** The hash of the text in the other index, for one post. */
function mv_hash($id)
{
    return skyphusion_ai_embed_place_hash($id, str_repeat('a', 32), 'new-index');
}

function mv_fresh()
{
    pl_fresh();
    $GLOBALS['pl_missing'] = array('a:new-index' => true);
}

$mv_retry = 'The index did not return all entries of these posts. Wait two minutes after a run, then run the command again.';

mv_fresh();
pl_store(1001, 25);
$mv_out = mv_run();
expect('a post with 25 passages is copied in full', array(in_array('embed_state=copied', $mv_out, true), in_array('embed_moved=25', $mv_out, true), count(pl_held('a:new-index')), pl_places(1001), mv_hash(1001)), array(true, true, 25, array('a:new-index:25', 'a:skyphusion-ai:25'), skyphusion_ai_embed_hash_get(1001)));
expect('no read has more than 20 ids', array($GLOBALS['mv_most'], count(pl_sent('a:skyphusion-ai get_by_ids'))), array(20, 2));
expect('and nothing counts as not found', preg_grep('/not_found|reason/', $mv_out), array());

// The second read of a batch fails, so the batch writes nothing.
mv_fresh();
pl_store(1002, 25);
$mv_reads = 0;
$GLOBALS['cfais_body_from_request'] = static function () use (&$mv_reads) {
    if ('/get_by_ids' === substr((string) ($GLOBALS['cfais_last_request']['url'] ?? ''), -11) && 2 === ++$mv_reads) {
        $GLOBALS['pl_fail'] = array('get_by_ids' => 'refused');
    }
    return $GLOBALS['pl_answer']();
};
$mv_out = mv_run();
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('a failed read names its reason', array(in_array('embed_state=blocked', $mv_out, true), in_array('embed_reason=read_failed', $mv_out, true), in_array('Cloudflare did not answer a read of the index. Run the command again.', $mv_out, true)), array(true, true, true));
expect('and the batch writes nothing', array($mv_reads, pl_sent('upsert'), pl_places(1002)), array(2, array(), array('a:skyphusion-ai:25')));
foreach (array('garbage', 'noresult', 'nullresult') as $mv_kind) {
    $GLOBALS['pl_fail'] = array('get_by_ids' => $mv_kind);
    expect('a reply to a read that does not parse is a failed read: ' . $mv_kind, array(in_array('embed_reason=read_failed', mv_run(), true), pl_places(1002)), array(true, array('a:skyphusion-ai:25')));
}

$GLOBALS['pl_fail'] = array('upsert' => 'refused');
$mv_out = mv_run();
expect('a failed write names its reason', array(in_array('embed_state=blocked', $mv_out, true), in_array('embed_reason=write_failed', $mv_out, true), in_array('Cloudflare did not accept a write to the new index. Run the command again.', $mv_out, true), mv_hash(1002)), array(true, true, true, ''));

// The index does not return one of three passages.
mv_fresh();
pl_store(1003, 3);
$mv_lost = $GLOBALS['pl_index']['a:skyphusion-ai']['p1003-1'];
unset($GLOBALS['pl_index']['a:skyphusion-ai']['p1003-1']);
$mv_before = skyphusion_ai_embed_places_stored(1003);
$mv_out = mv_run();
expect('a post with one missing passage gets no hash in the target', array(in_array('embed_not_found=1', $mv_out, true), pl_held('a:new-index'), pl_places(1003), mv_hash(1003)), array(true, array('p1003', 'p1003-2'), array('a:new-index:3', 'a:skyphusion-ai:3'), ''));
expect('and its place in the index in use does not change', array_values(array_filter(skyphusion_ai_embed_places_stored(1003), static function ($place) {
    return 'skyphusion-ai' === $place['index'];
})), $mv_before);
$GLOBALS['pl_index']['a:skyphusion-ai']['p1003-1'] = $mv_lost;
$mv_out = mv_run();
expect('the same command copies the rest later', array(preg_grep('/not_found/', $mv_out), count(pl_held('a:new-index')), mv_hash(1003)), array(array(), 3, skyphusion_ai_embed_hash_get(1003)));

// No read shows the entries for about a minute after a first store.
mv_fresh();
pl_store(1004, 2);
pl_store(1005, 1);
$GLOBALS['pl_index']['a:skyphusion-ai'] = array_diff_key($GLOBALS['pl_index']['a:skyphusion-ai'], array('p1004' => 1, 'p1004-1' => 1));
$mv_out = mv_run();
expect('a post that is not found is counted and gets no place', array(in_array('embed_not_found=1', $mv_out, true), in_array($mv_retry, $mv_out, true), in_array('embed_moved=1', $mv_out, true), pl_places(1004), pl_places(1005)), array(true, true, true, array('a:skyphusion-ai:2'), array('a:new-index:1', 'a:skyphusion-ai:1')));
mv_fresh();
pl_store(1006, 1);
pl_store(1007, 1);
unset($GLOBALS['pl_index']['a:skyphusion-ai']['p1006']);
$mv_out = mv_run(1);
expect('a batch with no entry does not stop the move', array(in_array('embed_state=copied', $mv_out, true), in_array('embed_batches=2', $mv_out, true), in_array('embed_not_found=1', $mv_out, true), pl_held('a:new-index')), array(true, true, true, array('p1007')));

// A move writes passages in the new index, so the record of a large delete there is cut (issue 408).
$mv_plain_db = $GLOBALS['wpdb'];
mv_fresh();
$GLOBALS['wpdb'] = new Pl_Record_Db();
pl_store(1090, 1);
$mv_sent = skyphusion_ai_embed_sent_name(1090, str_repeat('a', 32), 'new-index');
update_option($mv_sent, '0123456789abcdef:250:1');
mv_run();
expect('408 a move cuts the record of the passages that it writes', array(isset($GLOBALS['cfais_options'][$mv_sent]), substr((string) ($GLOBALS['cfais_options'][$mv_sent] ?? ''), 17)), array(true, '250:1'));
expect('408 and gives it a new stamp', $GLOBALS['cfais_options'][$mv_sent] === '0123456789abcdef:250:1', false);
mv_fresh();
$GLOBALS['wpdb'] = new Pl_Record_Db();
$mv_long = embed_post(1091, '', str_repeat('C ', 30000));
$mv_long_count = count(skyphusion_ai_embed_passages(skyphusion_ai_embed_text($mv_long, array('title', 'content', 'excerpt'))));
$GLOBALS['cfais_posts_by_id'][1091] = $mv_long;
skyphusion_ai_embed_sync_post($mv_long);
pl_delete_during_upsert(1091, $mv_long_count, 'new-index');
$GLOBALS['pl_missing'] = array();
mv_run();
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('408 a delete that starts during a move is cut by the move', array(100 < $mv_long_count, $GLOBALS['pl_inside'] ?? '', substr((string) ($GLOBALS['cfais_options'][skyphusion_ai_embed_sent_name(1091, str_repeat('a', 32), 'new-index')] ?? ''), 17)), array(true, 'refused', $mv_long_count . ':' . $mv_long_count));
foreach (array(array('pl_fail_read'), array('pl_fail_read', 'pl_no_delete')) as $mv_faults) {
    mv_fresh();
    $GLOBALS['wpdb'] = new Pl_Record_Db();
    $GLOBALS['cfais_posts_by_id'][1091] = $mv_long;
    skyphusion_ai_embed_sync_post($mv_long);
    pl_delete_during_upsert(1091, $mv_long_count, 'new-index', $mv_faults);
    mv_run();
    $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
    $GLOBALS['pl_no_delete'] = false;
    $mv_left = isset($GLOBALS['cfais_options'][skyphusion_ai_embed_sent_name(1091, str_repeat('a', 32), 'new-index')]);
    $mv_hash = skyphusion_ai_embed_place_hash(1091, str_repeat('a', 32), 'new-index');
    if (1 === count($mv_faults)) {
        expect('408 a record that a move cannot read is removed', array($mv_left, '' === $mv_hash), array(false, false));
    } else {
        expect('408 a move that cannot remove that record gives the target no hash', array($mv_left, $mv_hash), array(true, ''));
    }
}
// The first call of a move cuts the record before the request, which may be the last thing it does.
mv_fresh();
$GLOBALS['wpdb'] = new Pl_Record_Db();
$GLOBALS['cfais_posts_by_id'][1091] = $mv_long;
skyphusion_ai_embed_sync_post($mv_long);
$mv_sent_long = skyphusion_ai_embed_sent_name(1091, str_repeat('a', 32), 'new-index');
update_option($mv_sent_long, '0123456789abcdef:600:1');
unset($GLOBALS['mv_at_upsert']);
$GLOBALS['cfais_body_from_request'] = static function () use ($mv_sent_long) {
    if ('/upsert' === substr((string) $GLOBALS['cfais_last_request']['url'], -7)) {
        $GLOBALS['mv_at_upsert'] = substr((string) ($GLOBALS['cfais_options'][$mv_sent_long] ?? ''), 17);
    }
    return $GLOBALS['pl_answer']();
};
mv_run();
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('408 the record is cut before the request of a move', $GLOBALS['mv_at_upsert'] ?? 'not sent', '600:' . $mv_long_count);
// The first call that cannot read or remove the record stops the move of that post.
mv_fresh();
$GLOBALS['wpdb'] = new Pl_Record_Db();
$GLOBALS['cfais_posts_by_id'][1091] = $mv_long;
skyphusion_ai_embed_sync_post($mv_long);
update_option($mv_sent_long, '0123456789abcdef:600:1');
$GLOBALS['pl_fail_read'] = true;
$GLOBALS['pl_no_delete'] = true;
$GLOBALS['pl_log'] = array();
mv_run();
$GLOBALS['pl_no_delete'] = false;
expect('408 with a record that cannot be read or removed, a move sends nothing', array(pl_sent('upsert'), pl_held('a:new-index')), array(array(), array()));
$GLOBALS['wpdb'] = $mv_plain_db;
