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

$GLOBALS['cfais_can']     = $rp_can;
$GLOBALS['cfais_user_id'] = $rp_user;
