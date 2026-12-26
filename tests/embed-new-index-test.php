<?php
/**
 * What a run does with an index that was just made (issue #366).
 * Loaded after embed-proof-test.php, which has the helpers of the index stand-in.
 */

/** The index in use was made this many seconds ago. */
function ni_made($seconds)
{
    pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
    $GLOBALS['pl_made']['a:skyphusion-ai']['created_on'] = gmdate('Y-m-d\\TH:i:s', time() - $seconds) . '.123456Z';
}

/** One step of the run that is active, or of a new one. */
function ni_step()
{
    pf_next();
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    return skyphusion_ai_embed_step_now();
}

/** A run with WP-CLI. Gives the output, and the seconds of each wait. */
function ni_cli()
{
    pf_next();
    $waits = array();
    $GLOBALS['cfais_cli_log'] = array();
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    $GLOBALS['skyphusion_ai_embed_pause'] = static function ($seconds) use (&$waits) {
        $waits[] = $seconds;
    };
    skyphusion_ai_embed_cli(array('run'), array());
    unset($GLOBALS['skyphusion_ai_embed_pause']);
    return array($GLOBALS['cfais_cli_log'], $waits);
}

// The first post is stored, and the index then does not take the second one.
pl_fresh();
ni_made(10);
pl_store(1101, 1);
pl_write(1102, 1);
$GLOBALS['pl_fail'] = array('upsert' => 'notready');
$GLOBALS['step_cron'] = array();
$ni_first = ni_step();
$ni_cursor = skyphusion_ai_embed_cursor();
expect('a new index that is not ready gives the state wait', array($ni_first['state'], $ni_first['after'], $ni_first['remaining']), array('wait', 1101, 1));
expect('the wait does not move the cursor', array($ni_cursor['after'], $ni_cursor['active'], $ni_cursor['state']), array(1101, 1, 'running'));
$ni_due = $GLOBALS['step_cron'][skyphusion_ai_embed_step_hook()] ?? 0;
expect('and the next step runs in about a minute', $ni_due >= time() + 58 && $ni_due <= time() + 60, true);
$GLOBALS['pl_fail'] = array();
$ni_state = ni_step()['state'];
expect('a 410 from a new index does not count as failed, and the next step stores the post', array($ni_cursor['failed'], $ni_state, skyphusion_ai_embed_failed(1102), pl_held('a:skyphusion-ai')), array(0, 'done', false, array('p1101', 'p1102')));
// The other 410 has code 3005. It does the same.
pl_fresh();
ni_made(10);
pl_write(1112, 1);
$GLOBALS['pl_fail'] = array('upsert' => 'deleted');
$ni_states = array(ni_step()['state'], skyphusion_ai_embed_cursor()['failed']);
$GLOBALS['pl_fail'] = array();
$ni_states[] = ni_step()['state'];
expect('a 410 with code 3005 from a new index gives the state wait too', array($ni_states, pl_held('a:skyphusion-ai')), array(array('wait', 0, 'done'), array('p1112')));

foreach (array('notready', 'deleted') as $ni_fail) {
    foreach (array('two minutes old' => 121, 'of a clock that is far ahead' => -400) as $ni_name => $ni_age) {
        pl_fresh();
        ni_made($ni_age);
        pl_write(1103, 1);
        $GLOBALS['pl_fail'] = array('upsert' => $ni_fail);
        $ni_state = ni_step()['state'];
        expect('a 410 from an index fails: ' . $ni_name . ', ' . $ni_fail, array($ni_state, skyphusion_ai_embed_cursor()['failed'], skyphusion_ai_embed_failed(1103)), array('failed', 1, true));
    }
}
pl_fresh();
ni_made(10);
pl_write(1104, 1);
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
expect('another refusal by a new index fails', array(ni_step()['state'], skyphusion_ai_embed_cursor()['failed']), array('failed', 1));

// The command waits, and goes on when the index is ready.
pl_fresh();
ni_made(10);
pl_write(1105, 1);
$GLOBALS['pl_fail'] = array('upsert' => 'notready');
list($ni_out, $ni_waits) = ni_cli();
expect('the CLI ends after 6 waits', array($ni_waits, end($ni_out), count(pl_sent('upsert'))), array(array_fill(0, 6, 20), 'embed_state=wait', 7));
expect('and says why it waits', count(array_keys($ni_out, 'The new index is not ready yet. The run tries again in 20 seconds.', true)), 6);
$ni_answer = $GLOBALS['pl_answer'];
$ni_tries = 0;
$GLOBALS['cfais_after_request'] = (static function ($request) use (&$ni_tries) {
    return static function ($url, $args) use ($request, &$ni_tries) {
        if ('/upsert' === substr($url, -7) && 3 === ++$ni_tries) {
            $GLOBALS['pl_fail'] = array();
        }
        return $request($url, $args);
    };
})($ni_request = $GLOBALS['cfais_after_request']);
list($ni_out, $ni_waits) = ni_cli();
$GLOBALS['cfais_after_request'] = $ni_request;
expect('the CLI goes on when the index is ready', array($ni_waits, end($ni_out), pl_held('a:skyphusion-ai')), array(array(20, 20), 'embed_state=ran', array('p1105')));

// The read that comes after the model call finds no index.
pl_fresh();
ni_made(10);
pl_write(1106, 1);
$GLOBALS['cfais_last_post'] = array();
$GLOBALS['cfais_body_from_request'] = static function () {
    if (array() !== $GLOBALS['cfais_last_post'] && '' === (string) ($GLOBALS['cfais_last_request']['url'] ?? '')) {
        $GLOBALS['skyphusion_ai_embed_proof'] = array();
        $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
        $GLOBALS['cfais_last_post'] = array('args' => $GLOBALS['cfais_last_post']['args']);
        $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
    }
    return $GLOBALS['pl_answer']();
};
$ni_state = ni_step()['state'];
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('a new index that a read does not find gives the state wait', array($ni_state, skyphusion_ai_embed_cursor()['failed'], pl_sent('upsert')), array('wait', 0, array()));

// This site makes the index, and the reads that follow do not find it yet.
pl_fresh();
pf_no_record();
pl_write(1110, 1);
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
$GLOBALS['pl_now'] = 'unfound';
$ni_states = array(ni_step()['state']);
$ni_made = pl_sent('POST a:');
$ni_states[] = ni_step()['state'];
$ni_again = pl_sent('POST a:');
$GLOBALS['pl_missing'] = array();
$ni_states[] = ni_step()['state'];
expect('an index that was just made is not made a second time', array($ni_states, $ni_made, $ni_again, pl_held('a:skyphusion-ai')), array(array('wait', 'wait', 'done'), array('POST a:'), array(), array('p1110')));
// More than two minutes later the index is really not there, so it is made again.
pl_fresh();
$GLOBALS['cfais_options']['skyphusion_ai_embed_pin'] = array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'created_on' => gmdate('Y-m-d\\TH:i:s', time() - 121));
pl_write(1111, 1);
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
expect('an older index that is gone is made again', array(ni_step()['state'], pl_sent('POST a:')), array('done', array('POST a:')));

// A store that failed after the model call is in the count of the day.
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
pl_fresh();
$GLOBALS['cfais_last_post'] = array();
$GLOBALS['cfais_body_from_request'] = static function () {
    $model = '' === (string) ($GLOBALS['cfais_last_request']['url'] ?? '');
    $reply = json_decode($GLOBALS['pl_answer'](), true);
    if ($model) {
        $reply['result']['usage'] = array('neurons' => 7);
    }
    return json_encode($reply);
};
skyphusion_ai_embed_add_neurons(0);
$ni_before = skyphusion_ai_embed_config()['neurons'];
pl_store(1107, 1);
$ni_one = skyphusion_ai_embed_config()['neurons'] - $ni_before;
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
pl_store(1108, 1);
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('a store that failed adds its neurons to the count', array($ni_one, skyphusion_ai_embed_config()['neurons'] - $ni_before), array(7, 14));

// Another request deletes the index during a store. The count does not put the old settings back.
pl_fresh();
pl_write(1109, 1);
$ni_counted = null;
$GLOBALS['cfais_last_post'] = array();
$GLOBALS['cfais_body_from_request'] = static function () use (&$ni_counted) {
    if (array() !== $GLOBALS['cfais_last_post'] && '' === (string) ($GLOBALS['cfais_last_request']['url'] ?? '')) {
        $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
        $GLOBALS['pl_stale'] = array('options:' . skyphusion_ai_embed_option_name() => static function () use (&$ni_counted) {
            // The count reads the settings again before it writes them, so it is not there yet.
            $ni_counted = skyphusion_ai_embed_config()['neurons'];
            pf_config(array('created' => 0, 'enabled' => 0));
        });
        $reply = json_decode($GLOBALS['pl_answer'](), true);
        $reply['result']['usage'] = array('neurons' => 7);
        return json_encode($reply);
    }
    return $GLOBALS['pl_answer']();
};
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1109]);
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('the count of a store keeps the settings that another request saved', array($ni_counted, skyphusion_ai_embed_config()['created'], skyphusion_ai_embed_config()['neurons']), array(0, 0, 7));

// Each model call of a run that waits is in the count of the day one time.
pl_fresh();
ni_made(10);
pl_write(1113, 1);
$GLOBALS['pl_fail'] = array('upsert' => 'notready');
$GLOBALS['cfais_last_post'] = array();
$GLOBALS['cfais_body_from_request'] = static function () {
    $model = '' === (string) ($GLOBALS['cfais_last_request']['url'] ?? '');
    $reply = json_decode($GLOBALS['pl_answer'](), true);
    if ($model) {
        $reply['result']['usage'] = array('neurons' => 7);
    }
    return json_encode($reply);
};
skyphusion_ai_embed_add_neurons(0);
$ni_before = skyphusion_ai_embed_config()['neurons'];
ni_step();
$ni_one = array(count(pl_sent('upsert')), skyphusion_ai_embed_config()['neurons'] - $ni_before);
$ni_out = ni_cli()[0];
$ni_all = array(count(pl_sent('upsert')), skyphusion_ai_embed_config()['neurons'] - $ni_before);
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('a wait counts each model call one time', array($ni_one, end($ni_out), $ni_all), array(array(1, 7), 'embed_state=wait', array(7, 56)));

// A 410 with code 40027 is no answer. It changes no record and it makes no index.
foreach (array('new' => 10, 'older' => 900) as $ni_name => $ni_age) {
    foreach (array('index' => 'the read by name', 'info' => 'the count', 'delete_by_ids' => 'a removal', '' => 'the delete of the index') as $ni_part => $ni_what) {
        pl_fresh();
        ni_made($ni_age);
        pl_store(1114, 2);
        pl_write(1115, 1, 'A', array('post_status' => 'private'));
        skyphusion_ai_embed_pending_write(1115, str_repeat('a', 32), 'skyphusion-ai', 1);
        $ni_records = static function () {
            return array(skyphusion_ai_embed_places(1114), array_column(skyphusion_ai_embed_pending_removals(), 'count', 'post_id'), get_option('skyphusion_ai_embed_pin'), skyphusion_ai_embed_config()['created'], skyphusion_ai_embed_config()['enabled']);
        };
        pf_ask();
        $ni_had = $ni_records();
        // The other requests of a removal and of Delete index get this reply too, so none of them can end.
        $GLOBALS['pl_fail'] = array($ni_part => 'notready', 'delete_by_ids' => 'notready', '' => 'notready');
        pf_next();
        $ni_token = skyphusion_ai_embed_credentials()['token'];
        $ni_got = array(
            skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'],
            skyphusion_ai_embed_store_count(skyphusion_ai_embed_config()),
            skyphusion_ai_embed_index_missing(str_repeat('a', 32), 'skyphusion-ai', $ni_token),
            skyphusion_ai_embed_delete_index(true)['state'],
        );
        skyphusion_ai_embed_retry_removals();
        expect('a 410 with code 40027 changes no record: ' . $ni_name . ' index, ' . $ni_what, array($ni_got, count(pl_sent('delete_by_ids')), in_array('POST a:', $GLOBALS['pl_log'], true), $ni_records() == $ni_had), array(array('ready', 'info' === $ni_part ? null : 2, false, 'blocked'), 1, false, true));
    }
}
$GLOBALS['pl_fail'] = array();

// The mark "emptied" is only for a place with an empty hash.
pl_fresh();
$ni_hash = hash('sha256', 'text');
$ni_place = array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'count' => 1, 'at' => '');
update_post_meta(1116, skyphusion_ai_embed_places_key(), array($ni_place + array('hash' => $ni_hash, 'emptied' => true)));
update_post_meta(1117, skyphusion_ai_embed_places_key(), array($ni_place + array('hash' => '', 'emptied' => true)));
$ni_full = skyphusion_ai_embed_places_stored(1116)[0];
$ni_empty = skyphusion_ai_embed_places_stored(1117)[0];
expect('a saved place with a full hash is read without the mark emptied', array($ni_full['hash'], isset($ni_full['emptied']), $ni_empty['emptied'] ?? false), array($ni_hash, false, true));

/** Every option and every post record. */
function ni_all_records()
{
    return array($GLOBALS['cfais_options'], $GLOBALS['cfais_embed_meta']);
}

// The list read of the ownership proof gets 40027. The index has no mark and no saved time, so the
// entries decide. This site saved the index before, so an empty list would make it ours.
pl_fresh();
pl_saved('a');
pl_made('a:skyphusion-ai');
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_pin']);
$GLOBALS['pl_fail'] = array('list' => 'notready');
$ni_had = ni_all_records();
$ni_got = pf_ask();
expect('a 410 with code 40027 to the list read of the proof changes no record', array($ni_got, $GLOBALS['pl_reads'], ni_all_records() === $ni_had), array('unread', array('GET a:skyphusion-ai', 'GET a:skyphusion-ai list'), true));

// The create of an index gets 40027. A run empties the hashes before it sends the create, so the
// records are read when the create arrives.
pl_fresh();
pf_no_record();
pl_write(1119, 1);
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
$ni_had = null;
$ni_creates = 0;
$ni_request = $GLOBALS['cfais_after_request'];
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($ni_request, &$ni_had, &$ni_creates) {
    $reply = $ni_request($url, $args);
    if ('POST' === $args['method'] && '/vectorize/v2/indexes' === substr($url, -21)) {
        ++$ni_creates;
        $ni_had = ni_all_records();
        $GLOBALS['cfais_statuses'] = array(410);
        $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
        $GLOBALS['cfais_body_from_request'] = static function () {
            $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
            return '{"success":false,"errors":[{"code":40027}]}';
        };
    }
    return $reply;
};
pf_next();
$ni_got = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'];
$GLOBALS['cfais_after_request'] = $ni_request;
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('a 410 with code 40027 to the create of an index changes no record', array($ni_got, $ni_creates, ni_all_records() === $ni_had), array('blocked', 1, true));
