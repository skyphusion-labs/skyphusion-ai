<?php
/**
 * Index follow-ups of epic #389. Loaded after embed-check-test.php, which has
 * the helpers of the index stand-in.
 */

/** The stand-in with one row for each lock name. */
class Fu_Locking_Db extends Pl_Selecting_Db
{
    public $rows = array();
    private $args = array();
    public function prepare($query, ...$args)
    {
        $this->args = $args;
        return parent::prepare($query, ...$args);
    }
    public function query($query)
    {
        // The removal of a record has a name only.
        list($name, $value) = $this->args + array(1 => null);
        if (0 === strpos($query, 'INSERT IGNORE') && !isset($this->rows[$name])) {
            $this->rows[$name] = $value;
            return 1;
        }
        if (0 === strpos($query, 'DELETE FROM wp_options') && ($this->rows[$name] ?? null) === $value) {
            unset($this->rows[$name]);
            return 1;
        }
        return 0;
    }
    public function get_var($query)
    {
        return $this->rows[$this->args[0]] ?? null;
    }
}

$fu_wpdb = $GLOBALS['wpdb'] ?? null;

/** One removal that waits because every delete is refused. */
function fu_waiting($id = 3001)
{
    pl_fresh();
    pl_store($id, 1);
    $GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
    pl_draft($id);
    $GLOBALS['step_cron'] = array();
    skyphusion_ai_embed_removal_ensure();
    $GLOBALS['pl_log'] = array();
}

// Issue 349: a waiting removal and a run have their own timers.
fu_waiting();
$fu_at = $GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()] - 100;
$GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()] = $fu_at;
expect('N5 a waiting removal queues its own event and no step', array(isset($GLOBALS['step_cron'][skyphusion_ai_embed_step_hook()]), $fu_at <= time() + 200), array(false, true));
skyphusion_ai_embed_schedule('step');
$fu_step = $GLOBALS['step_cron'][skyphusion_ai_embed_step_hook()] - time();
expect('N5 a run keeps its step of one minute while a removal waits', $fu_step >= 58 && $fu_step <= 60, true);
for ($fu_i = 0; $fu_i < 100; $fu_i++) {
    skyphusion_ai_embed_schedule('step');
    skyphusion_ai_embed_schedule('removal');
}
expect('N5 a run that is queued 100 times leaves the removal event at its time', $GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()], $fu_at);
unset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()]);
skyphusion_ai_embed_removal_ensure();
expect('N5 a queued step event does not stop the removal event', isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()]), true);

// N4: no state of a run holds a removal back.
foreach (array('embeddings off', 'a run is active', 'the daily limit is reached') as $fu_case) {
    fu_waiting();
    $GLOBALS['pl_fail'] = array();
    if ('embeddings off' === $fu_case) {
        $GLOBALS['cfais_options']['skyphusion_ai_vectorize']['enabled'] = 0;
    } elseif ('a run is active' === $fu_case) {
        skyphusion_ai_embed_cursor_start();
    } else {
        $GLOBALS['cfais_options']['skyphusion_ai_vectorize']['limit'] = 1;
        skyphusion_ai_embed_add_neurons(1000);
        expect('N4 the limit is reached', skyphusion_ai_embed_limit_blocked(skyphusion_ai_embed_config()), true);
    }
    $GLOBALS['step_cron'] = array();
    skyphusion_ai_embed_on_removal_event();
    expect('N4 the delete is sent when ' . $fu_case, array(count(pl_sent('delete_by_ids')), pl_held('a:skyphusion-ai')), array(1, array()));
}

// N6: the removal event queues itself again while a removal is due.
pl_fresh();
$GLOBALS['cfais_store'] = array();
for ($fu_i = 1; $fu_i <= 500; $fu_i++) {
    skyphusion_ai_embed_pending_write(5000 + $fu_i, str_repeat('a', 32), 'skyphusion-ai', 1);
}
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_on_removal_event();
expect('N6 one event for 500 waiting removals queues the next one', array(count(skyphusion_ai_embed_pending_removals()) > 0, isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()])), array(true, true));
// The kept answer "none can be sent" does not stop a new removal.
pl_fresh();
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_removal_ensure();
skyphusion_ai_embed_pending_write(5001, str_repeat('a', 32), 'skyphusion-ai', 1);
expect('N6 a removal written after "none can be sent" is queued', isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()]), true);
foreach (array('skyphusion-ai.php' => 'skyphusion_ai_embed_removal_hook()', 'uninstall.php' => "'skyphusion_ai_embed_removal_event'", 'includes/reset.php' => "'skyphusion_ai_embed_removal_event'") as $fu_file => $fu_name) {
    expect('N6 ' . $fu_file . ' clears the removal event', strpos(file_get_contents(__DIR__ . '/../' . $fu_file), 'wp_clear_scheduled_hook( ' . $fu_name) !== false, true);
}
expect('S2 reset clears the step event', strpos(file_get_contents(__DIR__ . '/../includes/reset.php'), "wp_clear_scheduled_hook( 'skyphusion_ai_embed_step_event' )") !== false, true);

// S1: two removal runs at once send each delete once.
fu_waiting();
$GLOBALS['pl_fail'] = array();
$GLOBALS['wpdb'] = new Fu_Locking_Db();
$fu_answer = $GLOBALS['pl_answer'];
$fu_again = false;
$GLOBALS['cfais_body_from_request'] = static function () use ($fu_answer, &$fu_again) {
    $reply = $fu_answer();
    // The second event starts while the delete of the first one is on the way.
    if (!$fu_again && pl_sent('delete_by_ids')) {
        $fu_again = true;
        skyphusion_ai_embed_on_removal_event();
    }
    return $reply;
};
skyphusion_ai_embed_on_removal_event();
$GLOBALS['cfais_body_from_request'] = $fu_answer;
expect('S1 a second run during the first one sends nothing', array($fu_again, count(pl_sent('delete_by_ids')), $GLOBALS['wpdb']->rows), array(true, 1, array()));


// Issue 388: a long list on a server that ends a request early.
/** One try on a server that ends the request when this many posts are loaded. */
function fu_killed($loads)
{
    pf_next();
    $GLOBALS['cfais_embed_loaded'] = array();
    $GLOBALS['skyphusion_ai_embed_clock'] = static function () use ($loads) {
        if ($loads <= count($GLOBALS['cfais_embed_loaded'])) {
            throw new RuntimeException('killed');
        }
        return 0.0;
    };
    try {
        skyphusion_ai_embed_retry_removals();
        $ended = 'ended';
    } catch (RuntimeException $error) {
        $ended = $error->getMessage();
    }
    unset($GLOBALS['skyphusion_ai_embed_clock']);
    return array($ended, count(pl_sent('delete_by_ids')), (int) get_option(skyphusion_ai_embed_removal_from_name(), 0));
}

// 3001 to 3005 are hidden. 3015 and 3025 are public and have no text. The others are stores.
pf_rows(array_merge(array_fill(0, 5, true), array_fill(0, 600, false)));
foreach (array(3015, 3025) as $fu_id) {
    foreach (array('post_title', 'post_content', 'post_excerpt') as $fu_field) {
        $GLOBALS['cfais_posts_by_id'][$fu_id][$fu_field] = '';
    }
}
$fu_one = fu_killed(250);
expect('388 a try that is ended sends the first group and one of the rest', array($fu_one[0], $fu_one[1], 0 < $fu_one[2]), array('killed', 6, true));
$fu_two = fu_killed(250);
expect('388 the next try sends more and goes on in the list', array($fu_two[0], $fu_two[1], $fu_two[2] > $fu_one[2]), array('killed', 1, true));
$fu_three = fu_killed(250);
expect('388 a try with only stores left saves its place during the list', array($fu_three[0], $fu_three[2] > $fu_two[2]), array('killed', true));

// SM-22: the time of a run follows a short PHP limit, and only down.
expect('SM-22 the seconds of a run for PHP limits 0, -1, 5, 30, 300 and no number', array_map('skyphusion_ai_embed_run_seconds', array(0, -1, 5, 30, 300, 'none', 1, 24)), array(10, 10, 2, 10, 10, 10, 2, 8));

// SM-22: the most that one run does. Each request takes this many seconds.
function fu_worst($each)
{
    pf_rows(array_merge(array_fill(0, 40, true), array_fill(0, 250, false)));
    foreach (array(3045, 3046, 3047) as $id) {
        foreach (array('post_title', 'post_content', 'post_excerpt') as $field) {
            $GLOBALS['cfais_posts_by_id'][$id][$field] = '';
        }
    }
    $GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused', 'upsert' => 'refused');
    $pauses = 0;
    $GLOBALS['skyphusion_ai_embed_pause'] = static function () use (&$pauses) {
        ++$pauses;
    };
    $GLOBALS['skyphusion_ai_embed_clock'] = static function () use ($each) {
        return (float) ($each * count($GLOBALS['pl_log']));
    };
    skyphusion_ai_embed_retry_removals();
    unset($GLOBALS['skyphusion_ai_embed_clock'], $GLOBALS['skyphusion_ai_embed_pause']);
    $GLOBALS['pl_fail'] = array();
    return array(count(pl_sent('delete_by_ids')), count(pl_sent('upsert')), count($GLOBALS['pl_log']), $pauses);
}
$fu_quick = fu_worst(0);
expect('SM-22 a run sends at most 20 removals and stores, at most 60 requests, and never waits', array(20 >= $fu_quick[0] + $fu_quick[1], 60 >= $fu_quick[2], $fu_quick[3]), array(true, true, 0));
$fu_slow = fu_worst(20);
expect('SM-22 with requests of 20 seconds one removal, one of the rest and one store are sent', array($fu_slow[0], $fu_slow[1], $fu_slow[3]), array(2, 1, 0));

// B1: the lock of a removal run that the server ended does not outlive the next event.
/** A lock that a run left behind this many seconds ago. Returns the deletes of one removal event. */
function fu_left($ago)
{
    fu_waiting();
    $GLOBALS['pl_fail'] = array();
    $GLOBALS['wpdb'] = new Fu_Locking_Db();
    $name = skyphusion_ai_embed_removal_lock_name();
    skyphusion_ai_embed_lock_take($name);
    list($owner, $expiry) = explode(':', $GLOBALS['wpdb']->rows[$name]);
    $GLOBALS['wpdb']->rows[$name] = $owner . ':' . ($expiry - $ago);
    skyphusion_ai_embed_on_removal_event();
    return count(pl_sent('delete_by_ids'));
}
expect('B1 a removal lock that is 241 seconds old does not stop the removal event', fu_left(241), 1);
expect('B1 a removal lock that is 200 seconds old stops it', fu_left(200), 0);
$GLOBALS['wpdb'] = new Fu_Locking_Db();
skyphusion_ai_embed_lock_take();
$fu_row = explode(':', $GLOBALS['wpdb']->rows[skyphusion_ai_embed_lock_name()]);
expect('B1 the step lock keeps its 900 seconds', 2 > abs($fu_row[1] - time() - 900), true);

/**
 * The seconds of one run whose requests each take their full timeout: two
 * removals, and a store that reads the proof twice and drops old passages.
 */
function fu_seconds()
{
    pf_rows(array_merge(array_fill(0, 40, true), array_fill(0, 250, false)));
    foreach (array(3045, 3046, 3047) as $id) {
        foreach (array('post_title', 'post_content', 'post_excerpt') as $field) {
            $GLOBALS['cfais_posts_by_id'][$id][$field] = '';
        }
    }
    for ($id = 3041; $id <= 3290; $id++) {
        skyphusion_ai_embed_part_set($id, 3);
    }
    $GLOBALS['pl_made']['a:skyphusion-ai']['description'] = '';
    $clock = 0.0;
    $model = false;
    $answer = $GLOBALS['cfais_body_from_request'];
    $GLOBALS['cfais_body_from_request'] = static function () use ($answer, &$clock, &$model) {
        $index = '' !== (string) ($GLOBALS['cfais_last_request']['url'] ?? '');
        // The reply of the model is read two times, and its time counts once.
        if ($index || !$model) {
            $clock += (float) ($index ? $GLOBALS['cfais_last_request'] : $GLOBALS['cfais_last_post'])['args']['timeout'];
        }
        $model = !$index;
        // Each kept proof is out of date after this much time.
        unset($GLOBALS['skyphusion_ai_embed_proof'], $GLOBALS['skyphusion_ai_embed_private_rule']);
        return $answer();
    };
    $GLOBALS['skyphusion_ai_embed_clock'] = static function () use (&$clock) {
        return $clock;
    };
    skyphusion_ai_embed_retry_removals();
    unset($GLOBALS['skyphusion_ai_embed_clock']);
    $GLOBALS['cfais_body_from_request'] = $answer;
    return $clock;
}
$fu_seconds = fu_seconds();
expect('B1 the removal lock lives at least as long as that run and ends before the next event', array(190.0 <= $fu_seconds, $fu_seconds <= SKYPHUSION_AI_EMBED_REMOVAL_LOCK_SECONDS, SKYPHUSION_AI_EMBED_REMOVAL_LOCK_SECONDS < SKYPHUSION_AI_EMBED_REMOVAL_WAIT), array(true, true, true));

// NB1: the next removal event is queued before the run.
fu_waiting();
$GLOBALS['step_cron'] = array();
$fu_answer = $GLOBALS['cfais_body_from_request'];
$GLOBALS['cfais_body_from_request'] = static function () {
    throw new RuntimeException('killed');
};
try {
    skyphusion_ai_embed_on_removal_event();
    $fu_ended = 'ended';
} catch (RuntimeException $error) {
    $fu_ended = $error->getMessage();
}
$GLOBALS['cfais_body_from_request'] = $fu_answer;
expect('NB1 a removal event that the server ends has a next event', array($fu_ended, isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()])), array('killed', true));
fu_waiting();
$GLOBALS['pl_fail'] = array();
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_on_removal_event();
expect('NB1 after the last removal is sent no event stays queued', array(count(pl_sent('delete_by_ids')), isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()])), array(1, false));
pl_fresh();
skyphusion_ai_embed_pending_write(5001, str_repeat('b', 32), 'skyphusion-ai', 1);
$GLOBALS['step_cron'] = array();
skyphusion_ai_embed_on_removal_event();
expect('NB1 a removal for another account cannot be sent, and no event stays queued', array(count(skyphusion_ai_embed_pending_removals()), isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()])), array(1, false));

fu_waiting();
$GLOBALS['pl_fail'] = array();
$GLOBALS['step_cron'] = array();
$GLOBALS['step_before_clear'] = static function () {
    skyphusion_ai_embed_pending_write(5002, str_repeat('a', 32), 'skyphusion-ai', 1);
};
skyphusion_ai_embed_on_removal_event();
expect('D1 a removal written before the clear still has an event', array(isset($GLOBALS['step_before_clear']), count(skyphusion_ai_embed_pending_removals()), isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()])), array(false, 1, true));

// N9: 300 removals, and the first 250 are always refused. Removal 251 is sent.
pf_rows(array_fill(0, 300, true));
$GLOBALS['pl_refused_ids'] = array_map(static function ($id) {
    return 'p' . $id;
}, range(3001, 3250));
$fu_runs = 0;
while ($fu_runs < 30 && in_array(3251, array_column(skyphusion_ai_embed_pending_removals(), 'post_id'), true)) {
    ++$fu_runs;
    pf_next();
    skyphusion_ai_embed_retry_removals();
}
unset($GLOBALS['pl_refused_ids']);
expect('N9 removal 251 is sent within 15 runs', array($fu_runs <= 15, in_array(3251, array_column(skyphusion_ai_embed_pending_removals(), 'post_id'), true)), array(true, false));

// Issue 383: a new index can refuse a request with 410 and code 40027.
// N7: only a reply that proves that there is no index ends a removal as missing.
function fu_delete_410($how)
{
    pl_fresh();
    pl_store(901, 1);
    $inner = $GLOBALS['cfais_body_from_request'];
    $GLOBALS['pl_fail'] = array('delete_by_ids' => 'deleted' === $how ? 'deleted' : 'notready', 'index' => 'deleted' === $how ? 'deleted' : '');
    if ('empty' === $how) {
        $GLOBALS['cfais_body_from_request'] = static function (...$args) use ($inner) {
            $reply = $inner(...$args);
            return false === strpos((string) $GLOBALS['cfais_last_request']['url'], '/delete_by_ids') ? $reply : '';
        };
    }
    $state = pl_draft(901);
    $GLOBALS['cfais_body_from_request'] = $inner;
    $GLOBALS['pl_fail'] = array();
    return array($state, count(skyphusion_ai_embed_pending_removals()));
}
expect('N7 a delete answered 410 and 40027 keeps the removal', fu_delete_410('notready'), array('blocked', 1));
expect('N7 a delete answered 410 with no body keeps the removal', fu_delete_410('empty'), array('blocked', 1));
expect('N7 a delete answered 410 and 3005, with no index, ends the removal', fu_delete_410('deleted'), array('removed', 0));

$fu_pauses = 0;
$GLOBALS['skyphusion_ai_embed_pause'] = static function () use (&$fu_pauses) {
    ++$fu_pauses;
};

// N8: a cron run does not wait. S5: the screen counts the removals that wait.
pl_fresh();
for ($fu_id = 911; $fu_id <= 930; ++$fu_id) {
    pl_store($fu_id, 1);
}
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'notready');
for ($fu_id = 911; $fu_id <= 930; ++$fu_id) {
    pl_draft($fu_id);
}
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_on_removal_event();
expect('N8 a cron run with 20 refused removals never waits and sends each once at most', array($fu_pauses, 20 >= count(pl_sent('delete_by_ids')), count(skyphusion_ai_embed_pending_removals())), array(0, true, 20));
expect('S5 the screen counts the removals that wait', false !== strpos(pl_render(), 'wait for removal from the index: 20.'), true);

// The paths that docs/embed-cli.md says do not wait.
pl_fresh();
$GLOBALS['pl_fail'] = array('upsert' => 'notready');
pl_store(941, 1);
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][941]);
$GLOBALS['pl_log'] = array();
$fu_log = pl_cli('retry');
expect('383 a retry sends a refused store once, does not wait and leaves it failed', array($fu_pauses, count(pl_sent('upsert')), in_array('embed_retried=0', $fu_log, true), skyphusion_ai_embed_failed(941)), array(0, 1, true, true));

pl_fresh();
pl_store(942, 1);
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][942]);
$GLOBALS['pl_fail'] = array('upsert' => 'notready');
$GLOBALS['pl_log'] = array();
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('move'), array('index' => 'other-name'));
expect('383 a move sends a refused write once, does not wait and says so', array($fu_pauses, count(pl_sent('upsert')), in_array('embed_reason=write_failed', $GLOBALS['cfais_cli_log'], true)), array(0, 1, true));

pl_fresh();
pl_store(943, 3);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'notready');
$GLOBALS['pl_log'] = array();
$fu_state = skyphusion_ai_embed_sync_post(pl_write(943, 1, 'b'))['state'];
expect('383 a refused delete of extra passages fails the post, does not wait and keeps a row', array($fu_state, $fu_pauses, skyphusion_ai_embed_failed(943), count(skyphusion_ai_embed_pending_removals())), array('blocked', 0, true, 1));
$GLOBALS['pl_fail'] = array();
pl_cli('retry');
expect('383 a later try deletes the extra passages', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_failed(943), skyphusion_ai_embed_pending_removals()), array(array('p943'), false, array()));
unset($GLOBALS['skyphusion_ai_embed_pause']);

// Issue 367: the count of a retry includes what the try of the waiting removals stored.
pl_fresh();
pl_store(951, 3);
pl_store(952, 1);
// 951 waits for a delete of its extra passages, so its row is stored again by the first call.
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
skyphusion_ai_embed_sync_post(pl_write(951, 1, 'b'));
// 952 is only failed, so the second call stores it.
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
skyphusion_ai_embed_sync_post(pl_write(952, 1, 'b'));
$GLOBALS['pl_fail'] = array();
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][951], $GLOBALS['cfais_posts_by_id'][952]);
$GLOBALS['pl_log'] = array();
$fu_log = pl_cli('retry');
expect('367 embed_retried counts the stores of both calls', array(count(pl_sent('upsert')), in_array('embed_retried=2', $fu_log, true), skyphusion_ai_embed_failed(951), skyphusion_ai_embed_failed(952)), array(2, true, false, false));
pl_fresh();
pl_store(953, 3);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
skyphusion_ai_embed_sync_post(pl_write(953, 1, 'b'));
$GLOBALS['pl_fail'] = array();
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][953]);
expect('367 a post that only the first call stored is counted', in_array('embed_retried=1', pl_cli('retry'), true), true);
unset($GLOBALS['skyphusion_ai_embed_posts']);

// Issue 379: a request can end after the round is saved and before the run is.
function fu_killed_event()
{
    ck_lose(array('p1202'));
    ck_due();
    $GLOBALS['cfais_option_write_dies'] = skyphusion_ai_embed_cursor_name();
    try {
        ck_event();
        $ended = 'ended';
    } catch (RuntimeException $error) {
        $ended = $error->getMessage();
    }
    unset($GLOBALS['cfais_option_write_dies']);
    return $ended;
}
function fu_round()
{
    return array((int) skyphusion_ai_embed_cursor()['active'], array_column(skyphusion_ai_embed_check()['rounds'], 'count'), skyphusion_ai_embed_check()['starting']);
}
ck_ready(array(1, 1));
$fu_ends = array();
for ($fu_i = 0; $fu_i < 5; $fu_i++) {
    $fu_ends[] = fu_killed_event();
}
expect('N14 a request that ends 5 times after the round is saved counts one round', array($fu_ends, fu_round()), array(array_fill(0, 5, 'killed'), array(0, array(1), 1)));
ck_due();
ck_event();
expect('379 the next event starts the counted run and clears the mark', fu_round(), array(1, array(1), 0));

// With both rounds on record, the second one still has its run.
ck_ready(array(1, 1));
ck_rounds(1);
fu_killed_event();
ck_due();
ck_event();
expect('379 with two rounds on record the counted run starts', fu_round(), array(1, array(2), 0));
ck_event();
$fu_after = fu_round();
ck_lose(array('p1202'));
ck_due();
ck_event();
expect('N14 and no more runs start', array($fu_after[0], fu_round()[0], skyphusion_ai_embed_check()['short']), array(0, 0, 1));
ck_ready(array(1, 1));
fu_killed_event();
skyphusion_ai_embed_check_plan();
expect('N14 a new plan clears the mark', skyphusion_ai_embed_check()['starting'], 0);

// Issue 382: S3. A clock that was set back leaves saved times in the future.
function fu_ahead($seconds)
{
    ck_ready(array(1, 1));
    ck_lose(array('p1202'));
    // ck_ready aged every write by 700 seconds.
    pl_aged(-700 - $seconds);
    ck_event();
    return array((int) skyphusion_ai_embed_cursor()['active'], in_array(1202, pf_hashed(), true));
}
expect('S3 an entry saved 10 seconds ahead is still new and is not judged', fu_ahead(10), array(0, true));
expect('S3 an entry saved one day ahead is judged', fu_ahead(86400), array(1, false));

// Issue 387: one check after an update from a version that planned none.
function fu_update($from = '0.9.3')
{
    update_option('skyphusion_ai_db_version', $from);
    skyphusion_ai_upgrade();
}
function fu_updated_index()
{
    ck_ready(array(1, 1));
    delete_option(skyphusion_ai_embed_check_name());
    delete_option(skyphusion_ai_embed_update_check_name());
    $GLOBALS['step_cron'] = array();
    $GLOBALS['pl_log'] = array();
}
function fu_planned()
{
    $due = skyphusion_ai_embed_check()['due'];
    return array(0 < $due, isset($GLOBALS['step_cron'][skyphusion_ai_embed_step_hook()]));
}
$fu_version = get_option('skyphusion_ai_db_version', '');

fu_updated_index();
$fu_neurons = get_option('skyphusion_ai_neurons');
fu_update();
expect('N1 the upgrade step only notes: no call, no neurons and no check yet', array($GLOBALS['pl_log'], get_option('skyphusion_ai_neurons') === $fu_neurons, fu_planned()), array(array(), true, array(false, false)));
skyphusion_ai_embed_take_update_check();
$fu_due = skyphusion_ai_embed_check()['due'];
expect('387 an update from 0.9.3 plans one check, with no call to Cloudflare', array(fu_planned(), $GLOBALS['pl_log']), array(array(true, true), array()));
skyphusion_ai_upgrade();
skyphusion_ai_embed_take_update_check();
expect('387 the next request plans nothing', skyphusion_ai_embed_check()['due'], $fu_due);
skyphusion_ai_embed_check_end();
fu_update();
skyphusion_ai_embed_take_update_check();
expect('387 one plan for each version, also after the check ended', skyphusion_ai_embed_check()['due'], 0);

fu_updated_index();
pf_config(array('enabled' => 0));
fu_update();
skyphusion_ai_embed_take_update_check();
pf_config(array('enabled' => 1));
skyphusion_ai_embed_take_update_check();
expect('387 with embeddings off an update plans no check', fu_planned(), array(false, false));

fu_updated_index();
fu_update();
$fu_key = getenv('CLOUDFLARE_API_KEY');
putenv('CLOUDFLARE_API_KEY');
skyphusion_ai_embed_take_update_check();
$fu_before = fu_planned();
$fu_noted = get_option(skyphusion_ai_embed_update_check_name());
skyphusion_ai_embed_take_update_check();
expect('NB3 with no key to read, the next request does not try again', get_option(skyphusion_ai_embed_update_check_name()) === $fu_noted && 0 === strpos($fu_noted, SKYPHUSION_AI_VERSION . ' after '), true);
putenv('CLOUDFLARE_API_KEY=' . $fu_key);
skyphusion_ai_embed_take_update_check();
expect('NB3 a key that is back within 5 minutes is not read yet', fu_planned()[0], false);
skyphusion_ai_embed_update_check_due('0.9.3');
expect('NB3 an upgrade step that runs again keeps that time', get_option(skyphusion_ai_embed_update_check_name()), $fu_noted);
update_option(skyphusion_ai_embed_update_check_name(), SKYPHUSION_AI_VERSION . ' after ' . (time() - 1));
skyphusion_ai_embed_take_update_check();
expect('387 with no key to read, the check is planned after the key is back', array($fu_before[0], fu_planned()[0]), array(false, true));

// N2: the stamp cannot be written, so every request runs the upgrade again.
fu_updated_index();
ck_rounds(1);
$fu_seen = array();
for ($fu_i = 0; $fu_i < 50; $fu_i++) {
    update_option('skyphusion_ai_db_version', '0.9.3');
    $GLOBALS['cfais_option_write_fails'] = 'skyphusion_ai_db_version';
    skyphusion_ai_upgrade();
    skyphusion_ai_embed_take_update_check();
    unset($GLOBALS['cfais_option_write_fails']);
    $fu_seen[] = skyphusion_ai_embed_check()['due'] . ':' . implode(',', array_column(skyphusion_ai_embed_check()['rounds'], 'count'));
}
expect('N2 50 upgrades with a stamp that fails keep the due time and the rounds', array(count(array_unique($fu_seen)), '0:1' === $fu_seen[0]), array(1, false));

expect('387 an update from 0.9.4 notes a check and one from a later version does not', array_map(static function ($from) {
    delete_option(skyphusion_ai_embed_update_check_name());
    skyphusion_ai_embed_update_check_due($from);
    return '' !== get_option(skyphusion_ai_embed_update_check_name(), '');
}, array('', '0.9.0', '0.9.4', '0.9.5', '1.0.0')), array(true, true, true, false, false));

// N3: the planned check keeps every gate. Here the index is now of another site.
fu_updated_index();
fu_update();
skyphusion_ai_embed_take_update_check();
ck_lose(array('p1202'));
$GLOBALS['pl_made']['a:skyphusion-ai']['description'] = 'skyphusion-ai install ffffffffffffffffffffffffffffffff';
ck_due();
ck_event();
expect('N3 a planned check of an index of another site changes no place and starts no run', array(pf_hashed(), (int) skyphusion_ai_embed_cursor()['active'], skyphusion_ai_embed_check()['due']), array(array(1201, 1202), 0, 0));
unset($GLOBALS['skyphusion_ai_embed_posts']);
update_option('skyphusion_ai_db_version', $fu_version);

// Issue 344: an entry that holds another site key is stored again.
$fu_home = get_option('home', '');
function fu_save($id)
{
    $GLOBALS['pl_log'] = array();
    $state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][$id])['state'];
    return array($state, count(pl_sent('upsert')));
}
function fu_entry_key($id, $index = 'a:skyphusion-ai')
{
    return $GLOBALS['pl_index'][$index]['p' . $id]['metadata']['site'] ?? '';
}
pl_fresh();
update_option('home', 'https://main.example');
pl_store(1301, 1);
update_option('home', 'https://other-address.example');
expect('344 a changed Site Address stores the post again', array(fu_save(1301), fu_entry_key(1301)), array(array('embedded', 1), 'other-address.example'));
update_option('home', 'https://main.example');
expect('344 and again after it changes back', array(fu_save(1301), fu_entry_key(1301)), array(array('embedded', 1), 'main.example'));
expect('344 then the post is unchanged', fu_save(1301), array('unchanged', 0));

$fu_server = $_SERVER;
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_X_FORWARDED_HOST'] = 'visitor.example';
expect('N10 a changed Host header stores nothing and makes no call', array(fu_save(1301), $GLOBALS['pl_log']), array(array('unchanged', 0), array()));
$_SERVER = $fu_server;

$fu_places = skyphusion_ai_embed_places(1301);
unset($fu_places[0]['site']);
update_post_meta(1301, skyphusion_ai_embed_places_key(), $fu_places);
update_option('home', 'https://other-address.example');
expect('344 a record with no key, as 0.9.4 saved it, stores nothing again', array(fu_save(1301), $GLOBALS['pl_log']), array(array('unchanged', 0), array()));

// N11: two copies of one site on one index, each with its own records.
pl_fresh();
update_option('home', 'https://main.example');
pl_write(1302, 1);
$fu_records = array('https://main.example' => array(), 'https://copy.example' => array());
$fu_clean = $GLOBALS['cfais_embed_meta'];
$fu_stores = 0;
for ($fu_i = 0; $fu_i < 10; $fu_i++) {
    $fu_site = array_keys($fu_records)[$fu_i % 2];
    update_option('home', $fu_site);
    $GLOBALS['cfais_embed_meta'] = 2 > $fu_i ? $fu_clean : $fu_records[$fu_site];
    $fu_stores += fu_save(1302)[1];
    $fu_records[$fu_site] = $GLOBALS['cfais_embed_meta'];
}
expect('N11 two sites that save one post in turn 10 times make 2 stores', $fu_stores, 2);

pl_fresh();
update_option('home', 'https://main.example');
pl_store(1303, 1);
$GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('move'), array('index' => 'other-index'));
expect('344 the move copied the post', in_array('embed_moved=1', $GLOBALS['cfais_cli_log'], true), true);
unset($GLOBALS['skyphusion_ai_embed_posts']);
pf_config(array('index' => 'other-index'));
expect('344 a move takes the site key to the new place', array(fu_save(1303), fu_entry_key(1303, 'a:other-index')), array(array('unchanged', 0), 'main.example'));
update_option('home', 'https://other-address.example');
expect('344 and a change of address after a move stores it again', fu_save(1303), array('embedded', 1));
update_option('home', $fu_home);

$GLOBALS['pl_fail'] = array();
pl_fresh();
$GLOBALS['wpdb'] = $fu_wpdb;
$GLOBALS['step_cron'] = array();
