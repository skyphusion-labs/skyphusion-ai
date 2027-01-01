<?php
/**
 * What the screen and WP-CLI report about the index (sprint cg1230).
 * Loaded after embed-followup-test.php, which leaves the index stand-in in place.
 */

$rp_can  = $GLOBALS['cfais_can'] ?? null;
$rp_user = $GLOBALS['cfais_user_id'] ?? null;
$GLOBALS['cfais_can']     = array('manage_options' => true);
$GLOBALS['cfais_user_id'] = 7;

// 404: a refused name shows neither sentence about the index.
rn_upgraded();
rn_press('skyphusion_ai_embed_handle_run');
rn_top();
$rp_screen = pl_screen();
expect('404 the name is refused', skyphusion_ai_embed_name_refused(), 'name_taken');
expect('404 a refused name shows no text that the index exists', strpos($rp_screen, 'The index exists'), false);
expect('404 a refused name shows no text that the index was not checked', strpos($rp_screen, 'The index was not checked'), false);
expect('404 and keeps the button that deletes the index', strpos($rp_screen, 'skyphusion_ai_embed_delete') !== false, true);

// 405: the reply to the create is lost, so the name is in use when the create answers.
function rp_lost_create($entries, $count_fails = '')
{
    pl_fresh();
    pl_write(1601, 1);
    pl_index_name('new-index');
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    update_option(skyphusion_ai_embed_option_name(), array_merge($config, array('created' => 0, 'account' => '')), false);
    delete_option(skyphusion_ai_embed_schema_option());
    $GLOBALS['pl_missing'] = array('a:new-index' => true);
    // The index is there when the create arrives.
    $GLOBALS['pl_on'] = array('POST a:' => static function () {
        unset($GLOBALS['pl_missing']['a:new-index']);
    });
    $GLOBALS['pl_count'] = $entries;
    if ('' !== $count_fails) {
        $GLOBALS['cfais_body_from_request'] = static function () use ($count_fails) {
            if ('/info' === substr((string) ($GLOBALS['cfais_last_request']['url'] ?? ''), -5)) {
                return $count_fails;
            }
            return $GLOBALS['pl_answer']();
        };
    }
    $state = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'];
    $GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
    return array($state, skyphusion_ai_embed_schema_behind());
}
expect('405 an index with no entry after a lost reply needs no rebuild', rp_lost_create(0), array('ready', false));
expect('405 an index with entries keeps the rebuild notice', rp_lost_create(3), array('ready', true));
expect('405 a count that cannot be read keeps the rebuild notice', rp_lost_create(0, '<html>'), array('ready', true));
expect('405 a reply with no count keeps the rebuild notice', rp_lost_create(0, '{"success":true,"result":{}}'), array('ready', true));

// 409: the notice at the top is for the admin who pressed the button.
rn_upgraded();
rn_press('skyphusion_ai_embed_handle_run');
$GLOBALS['cfais_user_id'] = 8;
expect('409 a second admin does not see the notice of the first', rn_top(), '');
$GLOBALS['cfais_user_id'] = 7;
expect('409 the first admin still sees it', strpos(rn_top(), 'Each site needs its own index name') !== false, true);

// 409: an index of an older version still asks for a rebuild after the name is accepted.
rn_upgraded();
rn_press('skyphusion_ai_embed_handle_run');
rn_top();
expect('409 no rebuild notice next to the refused name', strpos(pl_screen(), 'skyphusion-ai-embed-schema'), false);
// The name is free: the index under it is the one of this site.
pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
rn_press('skyphusion_ai_embed_handle_run');
expect('409 the rebuild notice comes back when the name is accepted', array(skyphusion_ai_embed_name_refused(), strpos(pl_screen(), 'skyphusion-ai-embed-schema') !== false), array('', true));

// 413: with no list of the records, no count is 0 that was not counted.
function rp_unlisted($refused)
{
    pl_fresh();
    pl_store(1621, 1);
    $GLOBALS['cfais_posts_by_id'][1621] = null;
    skyphusion_ai_embed_removal_pending(1621, 1);
    $GLOBALS['pl_fail'] = $refused ? array('delete_by_ids' => 'refused') : array();
    $GLOBALS['wpdb']->held_fails = true;
    $lines = pl_reconcile();
    $GLOBALS['wpdb']->held_fails = false;
    $GLOBALS['pl_fail'] = array();
    return pl_lines($lines, 'state|failed_in_reconcile|removals_waiting|unread_posts|waiting|kept_other_site');
}
expect('413 the refused removal is counted', rp_unlisted(true), array('embed_state=unread', 'embed_failed_in_reconcile=1', 'embed_removals_waiting=unread', 'embed_kept_other_site=unread', 'embed_unread_posts=unread', 'embed_waiting=unread'));
expect('413 a count that was not made is unread', rp_unlisted(false), array('embed_state=unread', 'embed_failed_in_reconcile=unread', 'embed_removals_waiting=unread', 'embed_kept_other_site=unread', 'embed_unread_posts=unread', 'embed_waiting=unread'));

// 416: a failed term read is not "outside the selection".
function rp_terms($mode, $fail, $status = 'publish')
{
    pl_fresh();
    unset($GLOBALS['cfais_wp_term_fail']);
    pf_config(array('tax_mode' => $mode, 'terms' => array('news')));
    $GLOBALS['cfais_wp_terms'] = array(1631 => array('category' => 'include' === $mode ? array('news') : array('other')));
    pl_store(1631, 1);
    $GLOBALS['cfais_posts_by_id'][1631]['post_status'] = $status;
    $GLOBALS['cfais_wp_term_fail'] = '' === $fail ? array() : array('category' => $fail);
    $GLOBALS['pl_log'] = array();
}
function rp_terms_end()
{
    $GLOBALS['wpdb']->last_error = '';
    unset($GLOBALS['cfais_wp_term_fail'], $GLOBALS['cfais_wp_terms'], $GLOBALS['cfais_wp_term_cache'], $GLOBALS['cfais_wp_term_count_fail']);
    unset($GLOBALS['cfais_options']['skyphusion_ai_worker'], $GLOBALS['skyphusion_ai_embed_private_rule']);
}
foreach (array('include', 'exclude') as $rp_mode) {
    foreach (array('error', 'database') as $rp_fail) {
        $rp_case = '416 ' . $rp_mode . ', ' . $rp_fail . ': ';
        rp_terms($rp_mode, $rp_fail);
        $rp_state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1631])['state'];
        expect($rp_case . 'a save removes nothing and reports the post', array($rp_state, pl_held('a:skyphusion-ai'), skyphusion_ai_embed_failed(1631), count(pl_sent('delete_by_ids')), count(pl_sent('upsert'))), array('blocked', array('p1631'), true, 0, 0));
        expect($rp_case . 'status counts it as failed', skyphusion_ai_embed_tally(array($GLOBALS['cfais_posts_by_id'][1631]), skyphusion_ai_embed_config())['failed'], 1);
        rp_terms($rp_mode, $rp_fail);
        $rp_lines = pl_reconcile(array($GLOBALS['cfais_posts_by_id'][1631]));
        expect($rp_case . 'reconcile removes nothing and reports the post', array(pl_lines($rp_lines, 'outside_selection|state|removed|unread_posts'), pl_held('a:skyphusion-ai'), count(pl_sent('delete_by_ids'))), array(array('embed_outside_selection=0', 'embed_state=unread', 'embed_removed=0', 'embed_unread_posts=1'), array('p1631'), 0));
        rp_terms($rp_mode, $rp_fail);
        skyphusion_ai_embed_removal_pending(1631, 1);
        skyphusion_ai_embed_retry_removals();
        expect($rp_case . 'a waiting removal is not sent', array(pl_held('a:skyphusion-ai'), count(pl_sent('delete_by_ids'))), array(array('p1631'), 0));
        rp_terms_end();
    }
}
// The other rules do not read terms, so they still remove.
rp_terms('include', 'error', 'draft');
expect('416 a draft still leaves when the term read fails', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1631])['state'], pl_held('a:skyphusion-ai')), array('removed', array()));
rp_terms_end();
// A read that passed and gave the slug decides, also when the other read failed.
rp_terms('exclude', '');
$GLOBALS['cfais_wp_terms'] = array(1631 => array('category' => array('news')));
$GLOBALS['cfais_wp_term_fail'] = array('post_tag' => 'error');
expect('416 a slug that leaves the post out still removes it', array(skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1631])['state'], pl_held('a:skyphusion-ai')), array('removed', array()));
rp_terms_end();

// 416: core caches the empty list of a failed term query, with no error left behind.
function rp_primed($mode, $list = array())
{
    rp_terms($mode, '');
    $GLOBALS['cfais_wp_term_cache'] = array(1631 => array('category' => $list, 'post_tag' => array()));
}
function rp_saved()
{
    $state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1631])['state'];
    return array($state, pl_held('a:skyphusion-ai'), count(pl_sent('delete_by_ids')));
}
function rp_reconciled()
{
    $lines = pl_reconcile(array($GLOBALS['cfais_posts_by_id'][1631]));
    return array(pl_lines($lines, 'state|removed|unread_posts'), pl_held('a:skyphusion-ai'), count(pl_sent('delete_by_ids')));
}
$rp_kept = array(array('embed_state=reconciled', 'embed_removed=0', 'embed_unread_posts=0'), array('p1631'), 0);
rp_primed('include');
expect('416 a cached empty list does not remove at a save', array_slice(rp_saved(), 1), array(array('p1631'), 0));
rp_primed('include');
expect('416 a cached empty list does not remove at a reconcile', rp_reconciled(), $rp_kept);
rp_primed('include');
wp_suspend_cache_invalidation(true);
expect('448 a cached empty list does not remove while invalidation is suspended', rp_reconciled(), $rp_kept);
expect('448 and invalidation stays suspended', wp_suspend_cache_invalidation(false), true);
rp_primed('include', array(null));
expect('416 a cached list with a term missing does not remove', array_slice(rp_saved(), 1), array(array('p1631'), 0));
rp_terms_end();
// Exclude mode: the post is in the excluded category and the cache does not show it.
pl_fresh();
pf_config(array('tax_mode' => 'exclude', 'terms' => array('news')));
$GLOBALS['cfais_wp_terms'] = array(1631 => array('category' => array('news')));
$GLOBALS['cfais_wp_term_cache'] = array(1631 => array('category' => array()));
$rp_state = skyphusion_ai_embed_sync_post(pl_write(1631, 1))['state'];
expect('416 a cached empty list does not store an excluded post', array(pl_held('a:skyphusion-ai'), count(pl_sent('upsert'))), array(array(), 0));
rp_terms_end();
foreach (array('include', 'exclude') as $rp_mode) {
    rp_primed($rp_mode);
    $GLOBALS['cfais_wp_term_count_fail'] = true;
    expect('416 ' . $rp_mode . ': a failed check of an empty list is a failed read', rp_saved(), array('blocked', array('p1631'), 0));
    rp_terms_end();
    foreach (array('error', 'database') as $rp_fail) {
        rp_primed($rp_mode);
        $GLOBALS['cfais_wp_term_fail'] = array('category' => $rp_fail);
        expect('416 ' . $rp_mode . ': a failed second read, ' . $rp_fail . ', is a failed read', rp_saved(), array('blocked', array('p1631'), 0));
        rp_terms_end();
    }
}
rp_terms('include', 'hidden');
expect('416 terms that a site filter hides are not a failed read', array(rp_saved()[0], skyphusion_ai_embed_failed(1631)), array('removed', false));
rp_terms_end();
// An old error of another query does not mark a post with no tag as unread.
rp_terms('include', '');
$GLOBALS['cfais_wp_terms'] = array(1631 => array('category' => array('other')));
$GLOBALS['wpdb']->last_error = 'a table of another plugin is not there';
expect('416 an unrelated error does not keep a post that left', array(rp_saved()[0], pl_held('a:skyphusion-ai')), array('removed', array()));
rp_terms_end();
rp_terms('include', '');
pf_config(array('tax_mode' => 'none', 'terms' => array()));
$GLOBALS['wpdb']->term_counts = 0;
rp_saved();
expect('416 with the filter off the term tables are not queried', $GLOBALS['wpdb']->term_counts, 0);
rp_terms_end();

// 416: a private post that a live assistant Worker can read leaves, also with a failed term read.
function rp_private($worker)
{
    global $pl_no_script;
    rp_terms('include', '');
    pl_private_on();
    $GLOBALS['cfais_posts_by_id'][1631]['post_status'] = 'private';
    if ($worker) {
        $GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => '');
        unset($GLOBALS['skyphusion_ai_embed_private_rule']);
    } else {
        unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
        pl_answers($pl_no_script, 404);
    }
    $GLOBALS['cfais_wp_term_fail'] = array('category' => 'error');
}
rp_private(true);
expect('416 a save removes a private post that a live Worker reads', array_slice(rp_saved(), 0, 2), array('removed', array()));
rp_private(true);
expect('416 a reconcile removes a private post that a live Worker reads', array_slice(rp_reconciled(), 0, 2), array(array('embed_state=reconciled', 'embed_removed=1', 'embed_unread_posts=0'), array()));
rp_private(false);
expect('416 a save keeps a private post that no Worker reads', rp_saved(), array('blocked', array('p1631'), 0));
rp_private(false);
expect('416 a reconcile keeps a private post that no Worker reads', rp_reconciled(), array(array('embed_state=unread', 'embed_removed=0', 'embed_unread_posts=1'), array('p1631'), 0));
rp_terms_end();

// 449: a reconcile and a save use one rule for a post that is not public.
function rp_hidden($mode, $worker)
{
    global $pl_no_script, $pl_no_permission;
    rp_terms($mode, '');
    pl_private_on();
    $GLOBALS['cfais_posts_by_id'][1631]['post_status'] = 'private';
    unset($GLOBALS['cfais_options']['skyphusion_ai_worker'], $GLOBALS['skyphusion_ai_embed_private_rule']);
    if ('live' === $worker) {
        $GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => '');
    } elseif ('none' === $worker) {
        pl_answers($pl_no_script, 404);
    } else {
        pl_answers($pl_no_permission, 403);
    }
}
$rp_left = array(array('embed_state=reconciled', 'embed_removed=1', 'embed_unread_posts=0'), array());
foreach (array('none', 'include', 'exclude') as $rp_mode) {
    $rp_case = '449 filter ' . $rp_mode . ': ';
    rp_hidden($rp_mode, 'live');
    expect($rp_case . 'a save removes a private post while a Worker is live', array_slice(rp_saved(), 0, 2), array('removed', array()));
    rp_hidden($rp_mode, 'live');
    expect($rp_case . 'a reconcile removes it too', array_slice(rp_reconciled(), 0, 2), $rp_left);
    rp_hidden($rp_mode, 'none');
    expect($rp_case . 'a reconcile keeps it with no Worker', rp_reconciled(), $rp_kept);
    rp_hidden($rp_mode, 'unreadable');
    $rp_rule = skyphusion_ai_embed_private_rule();
    $rp_save = array_slice(rp_saved(), 1);
    rp_hidden($rp_mode, 'unreadable');
    expect($rp_case . 'with a Worker that cannot be read, a save and a reconcile keep it', array($rp_rule, $rp_save, rp_reconciled()), array('cannot', array(array('p1631'), 0), $rp_kept));
}
rp_hidden('exclude', 'live');
$GLOBALS['cfais_wp_term_fail'] = array('category' => 'error');
expect('449 a reconcile removes a private post with unread terms that the filter does not select by them', array_slice(rp_reconciled(), 0, 2), $rp_left);
rp_hidden('none', 'live');
$GLOBALS['skyphusion_ai_embed_hold_kept'] = array_fill(0, 2, array('until' => PHP_INT_MAX, 'saved' => array('clearing' => true, 'key' => '')));
$rp_held = skyphusion_ai_embed_reconcile(array($GLOBALS['cfais_posts_by_id'][1631]));
expect('449 a reconcile under a site hold sends nothing', array($rp_held['removed'], $GLOBALS['pl_log'], pl_held('a:skyphusion-ai')), array(0, array(), array('p1631')));
hold_off();
rp_terms_end();
rp_terms('include', 'error');
$rp_post = $GLOBALS['cfais_posts_by_id'][1631];
expect('416 a fresh read keeps an unread post as stored', skyphusion_ai_embed_still_stored(1631), true);
expect('416 a waiting row of an unread post counts as a store', skyphusion_ai_embed_row_is_store($rp_post, 1631, true, skyphusion_ai_embed_config()), true);
$rp_tally = skyphusion_ai_embed_tally(array($rp_post), skyphusion_ai_embed_config());
expect('416 status counts an unread post with no failed mark as unknown', array($rp_tally['unknown'], $rp_tally['embedded'], $rp_tally['failed']), array(1, 0, 0));
rp_terms_end();

// 417: a record with no post row is of a deleted post. A failed read removes nothing.
function rp_gone()
{
    pl_fresh();
    pl_store(1641, 2);
    unset($GLOBALS['cfais_posts_by_id'][1641]);
    $GLOBALS['pl_log'] = array();
}
$rp_names = 'state|removed|unread_posts';
rp_gone();
$GLOBALS['wpdb']->row_fails = true;
$rp_lines = pl_reconcile();
expect('417 a failed read of the post row removes nothing', array(pl_lines($rp_lines, $rp_names), count(pl_held('a:skyphusion-ai')), count(pl_sent('delete_by_ids'))), array(array('embed_state=unread', 'embed_removed=0', 'embed_unread_posts=1'), 2, 0));
$GLOBALS['wpdb']->row_fails = false;
$rp_lines = pl_reconcile();
expect('417 a record with no post row is removed', array(pl_lines($rp_lines, $rp_names), pl_held('a:skyphusion-ai')), array(array('embed_state=reconciled', 'embed_removed=1', 'embed_unread_posts=0'), array()));
expect('417 and the next run has nothing left', pl_lines(pl_reconcile(), $rp_names), array('embed_state=reconciled', 'embed_removed=0', 'embed_unread_posts=0'));
// A row that is there and cannot be loaded stays unread.
pl_fresh();
pl_store(1642, 1);
$GLOBALS['cfais_posts_by_id'][1642] = null;
expect('417 a post that cannot be loaded is unread and stays', array(pl_lines(pl_reconcile(), $rp_names), pl_held('a:skyphusion-ai')), array(array('embed_state=unread', 'embed_removed=0', 'embed_unread_posts=1'), array('p1642')));

// 418: a post that is hidden during a move is not counted as moved.
mv_fresh();
pl_store(1651, 2);
pl_store(1652, 3);
$GLOBALS['cfais_body_from_request'] = static function () {
    if ('/upsert' === substr((string) ($GLOBALS['cfais_last_request']['url'] ?? ''), -7)) {
        $GLOBALS['cfais_posts_by_id'][1651]['post_status'] = 'draft';
    }
    return $GLOBALS['pl_answer']();
};
$rp_moved = mv_run();
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
$rp_held = pl_held('a:new-index');
sort($rp_held);
expect('418 moved counts only what is in the target', array(array_values(preg_grep('/^embed_moved=/', $rp_moved)), $rp_held), array(array('embed_moved=3'), array('p1652', 'p1652-1', 'p1652-2')));

// 429: a retry that stores every failed post ends the sentence about failed posts.
function rp_failed_run()
{
    pl_fresh();
    pl_write(1661, 1);
    pl_write(1662, 1);
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    $GLOBALS['pl_fail'] = array('upsert' => 'refused');
    pf_next();
    skyphusion_ai_embed_cli(array('run'), array());
    $GLOBALS['pl_fail'] = array();
}
function rp_retry()
{
    pf_next();
    $GLOBALS['cfais_cli_log'] = array();
    skyphusion_ai_embed_cli(array('retry'), array());
    return array(skyphusion_ai_embed_cursor()['state'], strpos(pl_screen(), 'Posts that failed') !== false);
}
rp_failed_run();
expect('429 the run says that posts failed', array(skyphusion_ai_embed_cursor()['state'], strpos(pl_screen(), 'Posts that failed: 2.') !== false), array('failed', true));
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
expect('429 a retry that stores nothing keeps the sentence', rp_retry(), array('failed', true));
$GLOBALS['pl_fail'] = array();
rp_failed_run();
$GLOBALS['cfais_body_from_request'] = static function () {
    // Only the first write of the retry passes.
    if ('/upsert' === substr((string) ($GLOBALS['cfais_last_request']['url'] ?? ''), -7)) {
        $answer = $GLOBALS['pl_answer']();
        $GLOBALS['pl_fail'] = array('upsert' => 'refused');
        return $answer;
    }
    return $GLOBALS['pl_answer']();
};
expect('429 a retry that leaves one post failed keeps the sentence', rp_retry(), array('failed', true));
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
$GLOBALS['pl_fail'] = array();
rp_failed_run();
expect('429 a retry that stores every failed post ends it', rp_retry(), array('done', false));
rp_failed_run();
pl_store(1663, 1);
$GLOBALS['cfais_posts_by_id'][1663]['post_status'] = 'draft';
skyphusion_ai_embed_removal_pending(1663, 1);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
expect('429 a removal that still waits keeps the sentence', rp_retry(), array('failed', true));
$GLOBALS['pl_fail'] = array();
rp_failed_run();
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1661]);
skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1662]);
expect('429 a retry that stores no post keeps the record', rp_retry(), array('failed', true));
rp_failed_run();
$rp_cursor = skyphusion_ai_embed_cursor();
$rp_cursor['state'] = 'blocked';
skyphusion_ai_embed_cursor_save($rp_cursor);
expect('429 a retry leaves a blocked record as it is', rp_retry()[0], 'blocked');

$GLOBALS['cfais_can']     = $rp_can;
$GLOBALS['cfais_user_id'] = $rp_user;
