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

$GLOBALS['cfais_can']     = $rp_can;
$GLOBALS['cfais_user_id'] = $rp_user;
