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
        list($name, $value) = $this->args;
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

$GLOBALS['pl_fail'] = array();
pl_fresh();
$GLOBALS['wpdb'] = $fu_wpdb;
$GLOBALS['step_cron'] = array();
