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

// Issue #348. No count is read before the index is confirmed for the account in use.
pl_fresh();
pl_account('b');
pf_next();
expect('#348 an index of another account has no count, and no request', array(sr_vectors(), $GLOBALS['pl_log']), array(array('embed_vectors=unconfirmed'), array()));
pl_fresh();
pf_config(array('created' => 0));
pf_next();
expect('#348 with no index there is no count, and no request', array(sr_vectors(), $GLOBALS['pl_log']), array(array('embed_vectors=not_created'), array()));
