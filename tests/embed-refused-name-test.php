<?php
/**
 * A refused index name on the settings screen (issues #364 and #365).
 * Loaded after embed-new-index-test.php, which has the helpers of the index stand-in.
 */

/** The notices at the top of the next admin screen. */
function rn_top()
{
    ob_start();
    skyphusion_ai_embed_print_refused_notice();
    return (string) ob_get_clean();
}

/** A press of a button on the settings screen. */
function rn_press($handler)
{
    pf_next();
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    $handler();
}

/** A site with an index from an older version, whose name another site uses. */
function rn_upgraded()
{
    pl_fresh();
    pl_write(1201, 1);
    pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
}

$rn_can = $GLOBALS['cfais_can'] ?? null;
$rn_user = $GLOBALS['cfais_user_id'] ?? null;
$GLOBALS['cfais_can'] = array('manage_options' => true);
$GLOBALS['cfais_user_id'] = 7;

rn_upgraded();
expect('before a run the index of an older version asks for a rebuild', strpos(pl_screen(), 'skyphusion-ai-embed-schema') !== false, true);
expect('with no run there is no notice at the top', rn_top(), '');
rn_press('skyphusion_ai_embed_handle_run');
$rn_top = rn_top();
expect('after Run a refused name shows at the top of the page', strpos($rn_top, 'Each site needs its own index name') !== false && strpos($rn_top, 'class="notice notice-warning"') !== false, true);
expect('the notice at the top links to the field', array(strpos($rn_top, 'options-general.php?page=cloudflare-ai-search#skyphusion-ai-embed-index"') !== false, substr_count(pl_screen(), 'id="skyphusion-ai-embed-index"')), array(true, 1));
expect('the notice at the top shows once', rn_top(), '');
expect('no rebuild notice shows next to a refused name', strpos(pl_screen(), 'skyphusion-ai-embed-schema') === false, true);
expect('the notice at the top is printed with the admin notices', strpos((string) file_get_contents(dirname(__DIR__) . '/includes/embed-step.php'), "add_action( 'admin_notices', 'skyphusion_ai_embed_print_refused_notice' )") !== false, true);

// The Rebuild button is a run too.
rn_upgraded();
rn_press('skyphusion_ai_embed_handle_rebuild');
expect('after Rebuild a refused name shows at the top of the page', strpos(rn_top(), 'Each site needs its own index name') !== false, true);

// A user who cannot manage the site sees nothing.
rn_upgraded();
rn_press('skyphusion_ai_embed_handle_run');
$GLOBALS['cfais_can'] = array();
expect('the notice at the top is only for an admin', rn_top(), '');
$GLOBALS['cfais_can'] = array('manage_options' => true);
rn_top();

// Another name is saved, and a run fills the new index.
rn_upgraded();
rn_press('skyphusion_ai_embed_handle_run');
rn_top();
skyphusion_ai_embed_apply(array('index' => 'new-index'));
$GLOBALS['pl_missing'] = array('a:new-index' => true);
expect('no rebuild notice shows after another name is saved', strpos(pl_screen(), 'skyphusion-ai-embed-schema'), false);
rn_press('skyphusion_ai_embed_handle_run');
expect('the run fills the new index', array(skyphusion_ai_embed_cursor()['state'], pl_held('a:new-index')), array('done', array('p1201')));
expect('a run that is not refused shows nothing at the top', rn_top(), '');
expect('the rebuild notice goes away when a run fills the new index', array(skyphusion_ai_embed_schema_behind(), strpos(pl_screen(), 'skyphusion-ai-embed-schema')), array(false, false));

$GLOBALS['cfais_can'] = $rn_can;
$GLOBALS['cfais_user_id'] = $rn_user;
