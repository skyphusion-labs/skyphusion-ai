<?php
/**
 * The check of the entries after an index is made again (issue #370).
 * Loaded after embed-new-index-test.php, which uses the same index stand-in.
 */

/** An index of this site with one post for each number of passages. The writes are old and the check is due. */
function ck_ready($parts, $first = 1201)
{
    pl_fresh();
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
    foreach ($parts as $at => $count) {
        pl_store($first + $at, $count);
    }
    ck_due();
}

/** The same stand-in with a row for the step lock. */
class Ck_Locking_Db extends Pl_Selecting_Db
{
    private $row = null;
    private $value = '';
    public function prepare($query, ...$args)
    {
        $this->value = $args[1] ?? '';
        return parent::prepare($query, ...$args);
    }
    public function query($query)
    {
        if (0 === strpos($query, 'INSERT IGNORE') && null === $this->row) {
            $this->row = $this->value;
            return 1;
        }
        if (0 === strpos($query, 'DELETE FROM wp_options') && $this->value === $this->row) {
            $this->row = null;
            return 1;
        }
        return 0;
    }
    public function get_var($query)
    {
        return $this->row;
    }
}

/** Time passes: the writes are old, and a check that is planned is due. */
function ck_due()
{
    pl_aged(700);
    $check = get_option(skyphusion_ai_embed_check_name(), array());
    if (!empty($check['due'])) {
        update_option(skyphusion_ai_embed_check_name(), array_merge($check, array('due' => time() - 1)), false);
    }
    $GLOBALS['step_cron'] = array();
}

/** One cron event. WordPress takes it out of the queue before it runs. */
function ck_event()
{
    pf_next();
    $GLOBALS['step_cron'] = array();
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    skyphusion_ai_embed_on_step_event();
}

/** Seconds to the next step event, to the nearest ten, or null. */
function ck_wait()
{
    $when = $GLOBALS['step_cron'][skyphusion_ai_embed_step_hook()] ?? null;
    return null === $when ? null : (int) round(($when - time()) / 10) * 10;
}

/** Change the passes that are on record for this index. */
function ck_rounds($count, $age = 0, $index = 'skyphusion-ai')
{
    $check = skyphusion_ai_embed_check();
    $check['rounds'][str_repeat('a', 32) . '|' . $index] = array('since' => time() - $age, 'count' => $count);
    skyphusion_ai_embed_check_save($check);
}

/** Cloudflare drops these entries. */
function ck_lose($ids)
{
    foreach ($ids as $id) {
        unset($GLOBALS['pl_index']['a:skyphusion-ai'][$id]);
    }
}

// From a new index to a full one.
pl_fresh();
pf_no_record();
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
pl_write(1201, 1);
pl_write(1202, 45);
pl_write(1203, 1);
$GLOBALS['step_cron'] = array();
$ck_run = pf_run();
expect('the end of a run plans the check of a new index', array($ck_run, skyphusion_ai_embed_check()['after'], ck_wait()), array($pf_done, 0, 600));
$ck_all = pl_held('a:skyphusion-ai');
ck_lose(array('p1202-30', 'p1203'));
expect('the stand-in lost two entries', count($ck_all) - count(pl_held('a:skyphusion-ai')), 2);
ck_due();
ck_event();
expect('a check that finds missing entries starts one pass and sends no store', array(pf_hashed(), (int) skyphusion_ai_embed_cursor()['active'], pl_sent('upsert'), ck_wait()), array(array(1201), 1, array(), 60));
ck_event();
expect('entries that are lost after a new index are stored again', array(pl_held('a:skyphusion-ai'), count(pl_sent('upsert')), skyphusion_ai_embed_cursor()['state']), array($ck_all, 2, 'done'));
expect('and the check is planned again', ck_wait(), 600);
ck_due();
ck_event();
expect('a full index ends the check', array(skyphusion_ai_embed_check()['due'], pl_sent('get_by_ids'), ck_wait()), array(0, array(), null));
expect('and the passes of this day stay on record', array_column(skyphusion_ai_embed_check()['rounds'], 'count'), array(1));

// Fewer entries by the count, but a read by id finds each of them.
ck_ready(array(1, 1));
$GLOBALS['pl_count'] = 1;
ck_event();
expect('a low count with all entries there sends no store', array(pf_hashed(), (int) skyphusion_ai_embed_cursor()['active'], pl_sent('upsert'), count(pl_sent('get_by_ids')), get_option(skyphusion_ai_embed_check_name(), null)), array(array(1201, 1202), 0, array(), 1, null));

// A read with no clear answer.
foreach (array(
    'the read of the index' => array('index' => 'refused'),
    'the count' => array('info' => 'refused'),
    'a count with no number' => array('info' => 'nullresult'),
    'the list' => array('list' => 'refused'),
    'the read by id' => array('get_by_ids' => 'refused'),
    'the read of the index gives 40027' => array('index' => 'notready'),
    'the count gives 40027' => array('info' => 'notready'),
    'the list gives 40027' => array('list' => 'notready'),
    'the read by id gives 40027' => array('get_by_ids' => 'notready'),
    'a read by id with no result' => array('get_by_ids' => 'nullresult'),
) as $ck_case => $ck_fail) {
    ck_ready(array(1, 1));
    ck_lose(array('p1202'));
    $GLOBALS['pl_fail'] = $ck_fail;
    ck_event();
    $ck_now = skyphusion_ai_embed_check();
    expect('a failed read changes no record: ' . $ck_case, array(pf_hashed(), (int) skyphusion_ai_embed_cursor()['active'], $ck_now['after'], $ck_now['missing'], $ck_now['rounds'], ck_wait()), array(array(1201, 1202), 0, 0, 0, array(), 600));
}
// The index lists an entry, and the read by id gives none at all.
ck_ready(array(1, 1));
ck_lose(array('p1202'));
$GLOBALS['cfais_body_from_request'] = static function () {
    $read = '/get_by_ids' === substr((string) ($GLOBALS['cfais_last_request']['url'] ?? ''), -11);
    $reply = $GLOBALS['pl_answer']();
    return $read ? '{"success":true,"result":{}}' : $reply;
};
ck_event();
expect('a reply that also lacks an entry that is there changes no record', array(pf_hashed(), ck_wait()), array(array(1201, 1202), 600));
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
ck_ready(array(1, 1));
ck_lose(array('p1201', 'p1202'));
$GLOBALS['pl_count'] = 1;
ck_event();
expect('an empty list with a count changes no record', pf_hashed(), array(1201, 1202));
unset($GLOBALS['pl_count']);
ck_due();
ck_event();
expect('an index with no entry at all gets every post again', array(pf_hashed(), (int) skyphusion_ai_embed_cursor()['active']), array(array(), 1));

// A new write shows only after about a minute.
ck_ready(array(1, 1));
pl_store(1203, 1);
ck_lose(array('p1203'));
ck_event();
expect('a write that is less than ten minutes old is not judged', array(pf_hashed(), (int) skyphusion_ai_embed_cursor()['active']), array(array(1201, 1202, 1203), 0));
$ck_left = ck_wait();
ck_due();
ck_event();
expect('one more check reads a write that was left out', array($ck_left, pf_hashed(), (int) skyphusion_ai_embed_cursor()['active']), array(600, array(1201, 1202), 1));
ck_ready(array(1, 1));
$ck_waits = array();
for ($ck_round = 0; $ck_round < 2; $ck_round++) {
    pl_store(1203, 1, 'B' . $ck_round);
    ck_lose(array('p1203'));
    ck_event();
    $ck_waits[] = ck_wait();
    $ck_check = get_option(skyphusion_ai_embed_check_name());
    if (0 === $ck_round) {
        update_option(skyphusion_ai_embed_check_name(), array_merge((array) $ck_check, array('due' => time() - 1)), false);
    }
}
expect('there is only one such check, and then the check ends', array($ck_waits, $ck_check), array(array(600, null), false));
// The count from the check before this one goes away when one more check is planned.
ck_ready(array(1, 1));
skyphusion_ai_embed_check_save(skyphusion_ai_embed_check(), array('short' => 1));
pl_store(1203, 1);
ck_lose(array('p1203'));
ck_event();
expect('the plan of one more check clears the saved count', array(ck_wait(), skyphusion_ai_embed_check()['extra'], skyphusion_ai_embed_check()['short']), array(600, 1, 0));
// The write is left out in the first event of a check that needs two.
ck_ready(array(1, 40, 1));
pl_store(1199, 1);
$GLOBALS['cfais_embed_meta'][1199][skyphusion_ai_embed_places_key()][0]['at'] = skyphusion_ai_embed_now();
pl_store(1200, 500);
$GLOBALS['cfais_embed_meta'][1200][skyphusion_ai_embed_places_key()][0]['at'] = skyphusion_ai_embed_now(700);
$GLOBALS['pl_count'] = 1;
ck_event();
$ck_waits = array(ck_wait());
$ck_check = (array) get_option(skyphusion_ai_embed_check_name());
update_option(skyphusion_ai_embed_check_name(), array_merge($ck_check, array('due' => time() - 1)), false);
$GLOBALS['step_cron'] = array();
$GLOBALS['cfais_embed_meta'][1199][skyphusion_ai_embed_places_key()][0]['at'] = skyphusion_ai_embed_now(700);
ck_event();
$ck_waits[] = ck_wait();
expect('a write that was left out in an earlier event of the check counts too', $ck_waits, array(60, 600));
// A new write after the position where the first event stops is read by the next event.
ck_ready(array(500, 40, 1));
$GLOBALS['cfais_embed_meta'][1203][skyphusion_ai_embed_places_key()][0]['at'] = skyphusion_ai_embed_now();
$GLOBALS['pl_count'] = 1;
ck_event();
$ck_part = array(skyphusion_ai_embed_check()['after'], skyphusion_ai_embed_check()['young'], ck_wait());
$GLOBALS['cfais_embed_meta'][1203][skyphusion_ai_embed_places_key()][0]['at'] = skyphusion_ai_embed_now(700);
ck_due();
ck_event();
expect('only a write that the event has passed is noted as left out', array($ck_part, ck_wait()), array(array(1201, 0, 60), null));
unset($GLOBALS['pl_count']);
// The post is stored again while the check reads.
ck_ready(array(1, 1));
ck_lose(array('p1202'));
pf_at('/get_by_ids', static function () {
    $key = skyphusion_ai_embed_places_key();
    $GLOBALS['cfais_embed_meta'][1202][$key][0]['at'] = skyphusion_ai_embed_now();
});
ck_event();
expect('a post that is stored during the read keeps its record', pf_hashed(), array(1201, 1202));
// The owner turns embeddings off while the check reads.
ck_ready(array(1, 1));
ck_lose(array('p1202'));
pf_at('/get_by_ids', static function () {
    pf_config(array('enabled' => 0));
});
ck_event();
$ck_off = array((int) skyphusion_ai_embed_cursor()['active'], ck_wait());
pf_config(array('enabled' => 1));
ck_event();
expect('no pass starts when embeddings are turned off during the read, and one starts when they are on again', array($ck_off, (int) skyphusion_ai_embed_cursor()['active'], pf_hashed()), array(array(0, null), 1, array(1201)));

// At most two passes.
ck_ready(array(1, 1));
$ck_active = array();
for ($ck_round = 1; $ck_round <= 3; $ck_round++) {
    ck_lose(array('p1202'));
    ck_due();
    ck_event();
    $ck_active[] = (int) skyphusion_ai_embed_cursor()['active'];
    if (1 === end($ck_active)) {
        ck_event();
    }
}
expect('after two rounds the check stops and gives the number', array($ck_active, skyphusion_ai_embed_check()['short'], pf_hashed(), ck_wait()), array(array(1, 1, 0), 1, array(1201, 1202), null));
$ck_text = 'Cloudflare did not keep the entries of some posts: 1. Delete the index, save an index name that was never used, then run again.';
expect('the screen and the status give the number', array(strpos(pl_screen(), $ck_text) !== false, array_values(array_intersect(pl_cli('status'), array('embed_missing=1', 'embed_check=waiting', $ck_text)))), array(true, array('embed_missing=1', $ck_text)));
pf_run();
expect('the next run plans the check again', array(ck_wait(), in_array('embed_check=waiting', pl_cli('status'), true), strpos(pl_screen(), 'the plugin checks that Cloudflare kept the entries') !== false), array(600, true, false));
pl_store(1202, 1, 'B');
ck_due();
ck_event();
expect('and a full index takes the number away', array(skyphusion_ai_embed_check()['short'], array_values(preg_grep('/^embed_(missing|check)=/', pl_cli('status')))), array(0, array()));

// The passes count for 24 hours, for one account and index name.
foreach (array('two passes today' => array(2, 0, 'skyphusion-ai', 0), 'two passes, 25 hours ago' => array(2, 90000, 'skyphusion-ai', 1), 'two passes of another index' => array(2, 0, 'other-index', 1)) as $ck_case => $ck_row) {
    ck_ready(array(1, 1));
    ck_rounds($ck_row[0], $ck_row[1], $ck_row[2]);
    ck_due();
    ck_lose(array('p1202'));
    ck_event();
    expect('the daily limit holds the extra pass: ' . $ck_case, (int) skyphusion_ai_embed_cursor()['active'], $ck_row[3]);
}
// The index is made again, or deleted, and the passes still count.
ck_ready(array(1, 1));
ck_rounds(2);
pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
ck_due();
ck_event();
$ck_new = array(ck_wait(), array_column(skyphusion_ai_embed_check()['rounds'], 'count'), pl_sent('get_by_ids'));
pf_next();
skyphusion_ai_embed_delete_index(true);
expect('a new creation time or a delete does not start the count of passes again', array($ck_new, get_option(skyphusion_ai_embed_check_name())), array(array(600, array(2), array()), array('rounds' => array(str_repeat('a', 32) . '|skyphusion-ai' => array('since' => get_option(skyphusion_ai_embed_check_name())['rounds'][str_repeat('a', 32) . '|skyphusion-ai']['since'], 'count' => 2)))));

// 27 reads are needed: 494 posts of one entry, 200 posts in one page, and 19 posts in one read.
pf_many(494);
$GLOBALS['pl_missing'] = array();
pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
for ($ck_id = 2001; $ck_id < 2494; $ck_id++) {
    pf_row($ck_id, array('site' => $pf_key));
}
pf_ask();
ck_due();
ck_event();
$ck_part = array(count(pl_sent('get_by_ids')), skyphusion_ai_embed_check()['after'], ck_wait(), count(pf_hashed()));
ck_due();
$GLOBALS['skyphusion_ai_embed_posts'] = array();
ck_event();
expect('the check stops at 25 reads and goes on in the next event', array($ck_part, count(pl_sent('get_by_ids')), count(pf_hashed()), (int) skyphusion_ai_embed_cursor()['active']), array(array(25, 2457, 60, 494), 2, 493, 1));
// One post needs more reads than one event has.
ck_ready(array(500, 40));
ck_lose(array('p1201-480'));
ck_event();
$ck_part = array(count(pl_sent('get_by_ids')), skyphusion_ai_embed_check()['after']);
ck_due();
ck_event();
expect('a long post is read to its end', array($ck_part, pf_hashed()), array(array(27, 1201), array(1202)));

// What stops the check.
ck_ready(array(1, 1));
ck_lose(array('p1202'));
skyphusion_ai_embed_cursor_start();
expect('the check does not run while a pass is active', array(skyphusion_ai_embed_check_run(), pl_sent('info')), array('', array()));
skyphusion_ai_embed_cursor_save(array());
$GLOBALS['wpdb'] = new Ck_Locking_Db();
$ck_held = skyphusion_ai_embed_lock_take();
pf_next();
$ck_ran = array(skyphusion_ai_embed_check_run(), $GLOBALS['pl_reads']);
skyphusion_ai_embed_lock_release($ck_held);
$ck_ran[] = skyphusion_ai_embed_check_run();
expect('the check does not run while a step holds the lock, and frees the lock at its end', array('unlocked' !== $ck_held, $ck_ran, skyphusion_ai_embed_lock_row()), array(true, array('', array(), 'again'), ''));
foreach (array(
    'another site has the index' => array(static function () {
        pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
    }, null),
    'the index is gone' => array(static function () {
        $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
    }, null),
    'embeddings are off' => array(static function () {
        pf_config(array('enabled' => 0));
    }, null),
    'there is no token' => array(static function () {
        putenv('CLOUDFLARE_API_KEY');
    }, null),
    'the bridge has the token' => array(static function () {
        putenv('CLOUDFLARE_API_KEY=' . str_repeat('a', 32) . ':' . skyphusion_ai_bridge_token());
    }, null),
) as $ck_case => $ck_stop) {
    ck_ready(array(1, 1));
    ck_lose(array('p1202'));
    $ck_stop[0]();
    ck_event();
    expect('the check changes nothing and queues nothing: ' . $ck_case, array(pf_hashed(), pl_sent('info'), ck_wait()), array(array(1201, 1202), array(), $ck_stop[1]));
}
pl_account('a');

// The one step event.
pl_fresh();
$GLOBALS['step_cron'] = array(skyphusion_ai_embed_step_hook() => time() + 600);
skyphusion_ai_embed_schedule('step');
$ck_waits = array(ck_wait());
skyphusion_ai_embed_schedule('limit');
$ck_waits[] = ck_wait();
expect('a planned check does not delay a step, and a step that is queued stays', $ck_waits, array(60, 60));
ck_ready(array(1));
skyphusion_ai_embed_hidden_event();
expect('the daily event queues a check that has no event', ck_wait(), 60);

// Reset and Uninstall delete the record.
expect('Reset and Uninstall delete the check', array(in_array('skyphusion_ai_embed_check', skyphusion_ai_reset_option_names(), true), strpos((string) file_get_contents(dirname(__DIR__) . '/uninstall.php'), "delete_option( 'skyphusion_ai_embed_check' )") !== false), array(true, true));

// A name that is not saved gives a message.
$ck_worker = get_option('skyphusion_ai_worker', null);
$ck_address = array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture');
$ck_uses = 'The index name was not changed, because the plugin still uses the saved index. Press Delete index first, then save the new name.';
$ck_reads = 'The index name was not changed, because the assistant Worker reads the saved index. Remove the Worker first.';
$ck_rule = 'The index name was not changed. Use lowercase letters, digits and hyphens. Start with a letter. Use at most 32 characters.';
foreach (array(
    'the index is in use' => array('new-index', false, '', $ck_uses),
    'a Worker reads it' => array('new-index', true, '', $ck_reads . ' Then press Delete index, and save the new name.'),
    'a Worker reads a name that is taken' => array('new-index', true, 'name_taken', $ck_reads),
    'the name does not fit the rule' => array('New Index!', false, '', $ck_rule),
    'the same name' => array('skyphusion-ai', false, '', false),
    'an empty field' => array(' ', false, '', false),
) as $ck_case => $ck_row) {
    pl_fresh();
    delete_transient(skyphusion_ai_embed_notice_key());
    $ck_row[1] ? update_option('skyphusion_ai_worker', $ck_address, false) : delete_option('skyphusion_ai_worker');
    skyphusion_ai_embed_cursor_save(array('state' => 'blocked', 'reason' => $ck_row[2]));
    skyphusion_ai_embed_apply(array('index' => $ck_row[0]));
    expect('an ignored index name gives a message: ' . $ck_case, array(get_transient(skyphusion_ai_embed_notice_key()), skyphusion_ai_embed_config()['index']), array($ck_row[3], 'skyphusion-ai'));
}
update_option('skyphusion_ai_worker', $ck_address, false);
skyphusion_ai_embed_apply(array('index' => 'new-index', 'private' => '1'));
$ck_told = (string) get_transient(skyphusion_ai_embed_notice_key());
expect('two messages of one save are both shown', array(strpos($ck_told, $ck_reads) === 0, strpos($ck_told, 'Private posts were not included.') !== false), array(true, true));
null === $ck_worker ? delete_option('skyphusion_ai_worker') : update_option('skyphusion_ai_worker', $ck_worker, false);
delete_transient(skyphusion_ai_embed_notice_key());

// Cloudflare refuses the name, and no read finds an index.
pl_fresh();
pl_write(1210, 1);
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
$ck_create = static function () {
    pf_at('/indexes', static function () {
        // The create gives 409, and the reads after it still find nothing.
        unset($GLOBALS['pl_missing']['a:skyphusion-ai']);
        $GLOBALS['pl_on']['GET a:skyphusion-ai'] = static function () {
            $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
        };
    });
};
$ck_create();
$ck_run = pf_run();
$ck_busy = 'Cloudflare does not accept this index name yet.';
expect('a refused create with no index to read does not name another site', array($ck_run, strpos(pl_screen(), $ck_busy) !== false, strpos(pl_screen(), 'already in use') !== false), array(array('blocked', 'name_busy', array()), true, false));
$ck_create();
$ck_out = ni_cli()[0];
expect('the command says it too', strpos(end($ck_out), $ck_busy) === 0, true);
skyphusion_ai_embed_apply(array('index' => 'new-index'));
expect('and another name can be saved', array(skyphusion_ai_embed_config()['index'], skyphusion_ai_embed_cursor()['reason']), array('new-index', ''));
expect('the reason of a refused create', array(skyphusion_ai_embed_name_reason(true, 'gone'), skyphusion_ai_embed_name_reason(true, 'foreign'), skyphusion_ai_embed_name_reason(true, 'unread'), skyphusion_ai_embed_name_reason(false, 'foreign'), skyphusion_ai_embed_name_reason(false, 'unread')), array('name_busy', 'name_taken', 'name_taken', 'name_taken', ''));

// The Delete index form.
pl_fresh();
$ck_form = 'name="action" value="skyphusion_ai_embed_delete"';
$ck_shown = array(strpos(pl_screen(), $ck_form) !== false);
pf_no_record();
$ck_shown[] = strpos(pl_screen(), $ck_form) !== false;
expect('the screen has the Delete index form only with an index', $ck_shown, array(true, false));
$ck_can = $GLOBALS['cfais_can']['manage_options'] ?? null;
$GLOBALS['cfais_can']['manage_options'] = true;
pl_fresh();
$ck_screen = pl_screen();
$ck_part = substr($ck_screen, (int) strpos($ck_screen, $ck_form));
$ck_part = substr($ck_part, 0, (int) strpos($ck_part, '</form>'));
expect('the form has a box that must be selected, and the button', array(
    preg_match('/<input type="checkbox" name="skyphusion_ai_embed_delete_confirm" value="1" required \/>/', $ck_part),
    preg_match('/<button type="submit">Delete index<\/button>/', $ck_part),
), array(1, 1));
$ck_box = 'The index was not deleted. Select the box and press Delete index again.';
$ck_not = 'The index was not deleted. Cloudflare did not confirm the request. Check the Cloudflare account ID and the API token, then press Delete index again.';
$ck_gone = 'The index is deleted. To store the posts again, save an index name that was never used, then press Run the embedding sync.';
foreach (array(
    'the box is not selected' => array(false, null, 0, 'warning', $ck_box, 1),
    'the read of the index is refused' => array(true, array('index' => 'refused'), 0, 'warning', $ck_not, 1),
    'the delete is refused' => array(true, array('' => 'refused'), 1, 'warning', $ck_not, 1),
    'the index is not of this site' => array(true, 'foreign', 0, 'warning', skyphusion_ai_embed_not_ours_text(), 1),
    'the index is deleted' => array(true, null, 1, 'success', $ck_gone, 0),
    'the index was already gone' => array(true, 'gone', 0, 'success', $ck_gone, 0),
) as $ck_case => $ck_row) {
    pl_fresh();
    pl_store(1211, 1);
    unset($_POST['skyphusion_ai_embed_delete_confirm']);
    if ($ck_row[0]) {
        $_POST['skyphusion_ai_embed_delete_confirm'] = '1';
    }
    if ('foreign' === $ck_row[1]) {
        pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
    } elseif ('gone' === $ck_row[1]) {
        $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
    } else {
        $GLOBALS['pl_fail'] = (array) $ck_row[1];
    }
    delete_transient(skyphusion_ai_embed_notice_key());
    pf_next();
    skyphusion_ai_embed_handle_delete();
    $ck_sent = count(preg_grep('/^DELETE/', $GLOBALS['pl_log']));
    ob_start();
    skyphusion_ai_embed_print_notice();
    $ck_printed = ob_get_clean();
    ob_start();
    skyphusion_ai_embed_print_notice();
    $ck_twice = ob_get_clean();
    $ck_notice = '<div class="notice notice-' . $ck_row[3] . '"><p>' . esc_html($ck_row[4]) . '</p></div>';
    expect('the message after Delete index: ' . $ck_case, array($ck_sent, substr_count($ck_printed, $ck_notice), substr_count($ck_printed, '<p>The index '), strpos($ck_twice, $ck_notice), skyphusion_ai_embed_config()['created']), array($ck_row[2], 1, 0 === strpos($ck_row[4], 'The index ') ? 1 : 0, false, $ck_row[5]));
}
$GLOBALS['pl_fail'] = array();
$GLOBALS['pl_missing'] = array();
unset($_POST['skyphusion_ai_embed_delete_confirm']);
if (null === $ck_can) {
    unset($GLOBALS['cfais_can']['manage_options']);
} else {
    $GLOBALS['cfais_can']['manage_options'] = $ck_can;
}
delete_transient(skyphusion_ai_embed_notice_key());
