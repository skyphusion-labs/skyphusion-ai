<?php
/**
 * Each status report says what it knows. Loaded after embed-check-test.php,
 * which has the index stand-in and the health stand-ins.
 */

/** The vector count lines of embed status --store. */
function sr_vectors()
{
    $GLOBALS['cfais_cli_log'] = array();
    skyphusion_ai_embed_cli(array('status'), array('store' => true));
    return array_values(preg_grep('/^embed_vectors=/', $GLOBALS['cfais_cli_log']));
}

// Issue #339. A count that could not be read is not an empty index.
pl_fresh();
$GLOBALS['pl_fail'] = array('info' => 'refused');
expect('#339 a count that could not be read is named', sr_vectors(), array('embed_vectors=unread'));
