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

// Issue #350. A removal that does not pass is not reported as reconciled.
pl_fresh();
pl_store(1221, 1);
$GLOBALS['cfais_posts_by_id'][1221]['post_password'] = 'locked';
$GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][1221]);
$GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
$sr_lines = pl_cli('reconcile');
expect('#350 a refused removal is counted and named', array_values(preg_grep('/^embed_(state|removed|failed_in_reconcile)=/', $sr_lines)), array('embed_state=failed', 'embed_removed=0', 'embed_failed_in_reconcile=1'));
$GLOBALS['pl_fail'] = array();
pf_next();
$sr_lines = pl_cli('reconcile');
// The waiting removals go first in this command, so the post is gone before the selection is read.
expect('#350 a removal that passes is reconciled', array(array_values(preg_grep('/^embed_(state|failed_in_reconcile)=/', $sr_lines)), pl_places(1221)), array(array('embed_state=reconciled', 'embed_failed_in_reconcile=0'), array()));
unset($GLOBALS['skyphusion_ai_embed_posts']);

// Issue #347. Site Health does not report a good index before a run confirms it.
pl_fresh();
pl_account('b');
delete_transient('skyphusion_ai_embed_store_status');
$sr_calls = $GLOBALS['cfais_calls'];
$sr_health = skyphusion_ai_health_embeddings();
expect('#347 an unconfirmed index asks for a run, with no request', array($sr_health['status'], $sr_health['label'], $GLOBALS['cfais_calls'] - $sr_calls), array('recommended', 'A run is necessary for the Vectorize index', 0));
pl_account('a');

// Issue #375. A failed read of the index is not an empty list.
pl_fresh();
pl_store(1231, 1);
$GLOBALS['pl_fail'] = array('get_by_ids' => 'refused');
$GLOBALS['cfais_cli_log'] = array();
unset($GLOBALS['cfais_cli_error']);
skyphusion_ai_related_cli(array('show', '1231'), array());
expect('#375 a failed read is named and is an error', array($GLOBALS['cfais_cli_log'], $GLOBALS['cfais_cli_error'] ?? ''), array(array('related_state=unread'), 'The index could not be read.'));
