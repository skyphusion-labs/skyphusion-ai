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
function rp_lost_create($entries, $count_fails = false)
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
    if ($count_fails) {
        $GLOBALS['cfais_body_from_request'] = static function () {
            if ('/info' === substr((string) ($GLOBALS['cfais_last_request']['url'] ?? ''), -5)) {
                return '<html>';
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
expect('405 a count that cannot be read keeps the rebuild notice', rp_lost_create(0, true), array('ready', true));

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
    unset($GLOBALS['cfais_wp_term_fail'], $GLOBALS['cfais_wp_terms']);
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

$GLOBALS['cfais_can']     = $rp_can;
$GLOBALS['cfais_user_id'] = $rp_user;
