<?php
/**
 * Whether an index is the index of this site, and what is done without that proof.
 * Loaded after embed-places-test.php, which has the index stand-in.
 */

$pf_key = skyphusion_ai_embed_site_key();
$pf_other = array('site' => 'other.example', 'url' => 'https://other.example/post');

/** An entry in an index, with its metadata. */
function pf_row($id, $metadata, $place = 'a:skyphusion-ai')
{
    $GLOBALS['pl_index'][$place]['p' . $id] = array('id' => 'p' . $id, 'values' => array(0.25, 0.5), 'metadata' => $metadata);
}

/** The next request: no answer of the earlier one is kept. */
function pf_next()
{
    $GLOBALS['skyphusion_ai_embed_proof'] = array();
    $GLOBALS['pl_log'] = array();
    $GLOBALS['pl_reads'] = array();
}

function pf_config($change)
{
    update_option(skyphusion_ai_embed_option_name(), array_merge(get_option(skyphusion_ai_embed_option_name(), array()), $change), false);
}

/** No record of an index that this site made or used. */
function pf_no_record()
{
    pf_config(array('created' => 0, 'account' => '', 'account_seen' => ''));
}

function pf_ask($model = '@cf/baai/bge-large-en-v1.5')
{
    pf_next();
    return skyphusion_ai_embed_index_proof(str_repeat('a', 32), 'skyphusion-ai', $model, skyphusion_ai_embed_credentials()['token']);
}

/** Run until the pass ends. Gives the state, the reason, and the requests that delete an index. */
function pf_run($batch = 0)
{
    pf_next();
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values(array_filter($GLOBALS['cfais_posts_by_id']));
    for ($i = 0; $i < 20; $i++) {
        $state = skyphusion_ai_embed_step_now($batch)['state'];
        if ('step' !== $state) {
            break;
        }
    }
    return array($state, skyphusion_ai_embed_cursor()['reason'], array_values(preg_grep('/^DELETE/', $GLOBALS['pl_log'])));
}
$pf_done = array('done', '', array());
$pf_taken = array('blocked', 'name_taken', array());

// Each new index names this install. A Reset keeps the id.
pl_fresh();
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
pf_no_record();
skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
$pf_mark = $GLOBALS['pl_made']['a:skyphusion-ai']['description'] ?? '';
expect('a new index names this install', preg_match('/^skyphusion-ai install [0-9a-f]{32}\z/', $pf_mark), 1);
foreach (skyphusion_ai_reset_option_names() as $pf_name) {
    delete_option($pf_name);
}
expect('a Reset keeps the install id', skyphusion_ai_embed_mark(), $pf_mark);
$pf_uninstall = (string) file_get_contents(dirname(__DIR__) . '/uninstall.php');
expect('uninstall deletes the place where a run goes on', strpos($pf_uninstall, "delete_option( '" . skyphusion_ai_embed_removal_from_name() . "' );") !== false, true);
expect('uninstall deletes the install id and the index time', array(strpos($pf_uninstall, "'skyphusion_ai_embed_install'") !== false, strpos($pf_uninstall, "'skyphusion_ai_embed_pin'") !== false), array(true, true));

// The mark of another install decides before every other sign.
pl_fresh();
pl_made('a:skyphusion-ai');
expect('the index of the saved account is ours', pl_store(801, 1), 'embedded');
expect('and its time is saved', get_option('skyphusion_ai_embed_pin')['created_on'], substr($GLOBALS['pl_made']['a:skyphusion-ai']['created_on'], 0, 19));
$GLOBALS['pl_made']['a:skyphusion-ai']['description'] = 'skyphusion-ai install ' . str_repeat('f', 32);
pf_next();
expect('the mark of another install decides', array(pl_store(802, 1), pl_sent('upsert'), pl_places(801)), array('blocked', array(), array('a:skyphusion-ai:1')));
expect('with no pass the screen has the reason', array(skyphusion_ai_embed_cursor()['state'], skyphusion_ai_embed_cursor()['reason'], (int) skyphusion_ai_embed_cursor()['active']), array('blocked', 'name_taken', 0));

// Another request makes the index between the look and the create.
foreach (array('skyphusion-ai install ' . str_repeat('e', 32) => array($pf_taken, array()), '' => array($pf_taken, array()), 'own' => array($pf_done, array('p803'))) as $pf_text => $pf_expected) {
    pl_fresh();
    pf_no_record();
    pl_write(803, 1);
    $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
    $GLOBALS['pl_on'] = array('POST a:' => static function () use ($pf_text) {
        unset($GLOBALS['pl_missing']['a:skyphusion-ai']);
        pl_made('a:skyphusion-ai', 'own' === $pf_text ? skyphusion_ai_embed_mark() : $pf_text);
    });
    expect('an index that another request made first: ' . substr($pf_text, 0, 21), array(pf_run(), pl_held('a:skyphusion-ai')), $pf_expected);
}

// No known account and no entry of ours: nothing is stored and nothing is deleted.
pl_fresh();
pf_config(array('account' => '', 'account_seen' => ''));
pl_made('a:skyphusion-ai');
$pf_state = pl_store(804, 1);
expect('with no known account an unknown index gets no text', array($pf_state, pl_sent('upsert')), array('blocked', array()));
pf_next();
$pf_deleted = skyphusion_ai_embed_delete_index(true);
expect('and it is not deleted', array($pf_deleted['state'], $GLOBALS['pl_log']), array('blocked', array()));

// Another site made the index again, with no mark. At first every read shows it empty.
pl_fresh();
pl_made('a:skyphusion-ai');
pl_store(805, 1);
pl_made('a:skyphusion-ai');
$GLOBALS['pl_index'] = array();
pf_next();
expect('an index that was made again between two saves gets no text', array(pl_store(806, 1), pl_sent('upsert')), array('blocked', array()));
expect('nor in the next pass', array(pf_run(), pl_sent('upsert')), array($pf_taken, array()));
// An older version of this site made it again and stored entries.
pf_row(805, array('site' => $pf_key, 'url' => 'https://' . $pf_key . '/a'));
expect('with our entries it is ours again', array(pf_run()[0], pl_held('a:skyphusion-ai')), array('done', array('p805', 'p806')));
expect('and its new time is saved', get_option('skyphusion_ai_embed_pin')['created_on'], substr($GLOBALS['pl_made']['a:skyphusion-ai']['created_on'], 0, 19));

// The model call can take longer than an answer is kept, and the index can change in that time.
pl_fresh();
pl_made('a:skyphusion-ai');
pl_store(809, 1);
pf_next();
$pf_changed = false;
$GLOBALS['cfais_last_post'] = array();
$GLOBALS['cfais_body_from_request'] = static function () use (&$pf_changed) {
    if (!$pf_changed && array() !== $GLOBALS['cfais_last_post']) {
        $pf_changed = true;
        $GLOBALS['skyphusion_ai_embed_proof'] = array_map(static function ($time) {
            return $time - 60;
        }, $GLOBALS['skyphusion_ai_embed_proof']);
        pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
    }
    return $GLOBALS['pl_answer']();
};
$pf_state = pl_store(810, 1);
$GLOBALS['cfais_body_from_request'] = $GLOBALS['pl_answer'];
expect('an index that changes during the model call gets no text', array($pf_state, $pf_changed, pl_sent('upsert')), array('blocked', true, array()));

// The index is gone: it is made again and every post is stored again.
pl_fresh();
pl_store(807, 1);
pl_store(808, 1);
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
$GLOBALS['pl_index'] = array();
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
expect('an index that is gone is made again with every post', array(pf_run(), pl_held('a:skyphusion-ai')), array($pf_done, array('p807', 'p808')));
pl_fresh();
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
foreach (array(811, 812, 813) as $pf_id) {
    pl_write($pf_id, 1);
}
$GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
skyphusion_ai_embed_step_now(1);
skyphusion_ai_embed_step_now(1);
expect('two posts of the pass are stored', pl_held('a:skyphusion-ai'), array('p811', 'p812'));
$GLOBALS['pl_index'] = array();
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
expect('gone in the middle of a pass, every post is stored again', array(pf_run(1), pl_held('a:skyphusion-ai')), array($pf_done, array('p811', 'p812', 'p813')));

// Cloudflare does not answer: the pass goes on, and only the stores fail.
pl_fresh();
pl_made('a:skyphusion-ai');
pl_write(821, 1);
pl_write(822, 1);
$GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
$GLOBALS['pl_fail'] = array('index' => 'refused');
$pf_state = skyphusion_ai_embed_step_now(1)['state'];
expect('a read that fails does not end the pass and stores nothing', array($pf_state, skyphusion_ai_embed_cursor()['after'], pl_sent('upsert'), skyphusion_ai_embed_failed(821)), array('step', 821, array(), true));
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_step_now(1);
expect('the pass goes on', in_array('p822', pl_held('a:skyphusion-ai'), true), true);
pf_next();
$GLOBALS['pl_fail'] = array('index' => 'refused');
$pf_deleted = skyphusion_ai_embed_delete_index(true);
expect('with no clear answer the index is not deleted', array($pf_deleted['state'], $GLOBALS['pl_log']), array('blocked', array()));

// The settings are saved while Cloudflare answers.
pl_fresh();
pf_no_record();
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
$GLOBALS['pl_on'] = array('POST a:' => static function () {
    pf_config(array('fields' => array('title')));
});
skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
expect('a settings change during the create stays', array(skyphusion_ai_embed_config()['fields'], (int) skyphusion_ai_embed_config()['created']), array(array('title'), 1));

// Each site that was ready before is ready in one run, with no index deleted. No index here has a mark.
$pf_home = $GLOBALS['cfais_options']['home'] ?? null;
$pf_site = 'https://' . $pf_key;
$pf_cases = array(
    'a noted account' => static function () {
        pf_config(array('account' => '', 'account_seen' => str_repeat('a', 32)));
    },
    'a saved account' => static function () {
    },
    'a saved account and an entry that no read shows yet' => static function () {
        pf_row(830, array());
        $GLOBALS['pl_late']['a:skyphusion-ai'] = true;
    },
    'a Reset, when its time is known' => static function () {
        pf_ask();
        pf_no_record();
    },
    'a Reset, when it holds our entries' => static function () use ($pf_key) {
        pf_no_record();
        pf_row(830, array('site' => $pf_key));
    },
    'a change from http to https' => static function () use ($pf_site, $pf_key) {
        update_option('home', str_replace('https://', 'http://', $pf_site));
        pf_no_record();
        pf_row(830, array('site' => $pf_key));
    },
    'a new host, when it holds entries of the saved key' => static function () use ($pf_key) {
        update_option('home', 'https://new-host.example');
        update_option(skyphusion_ai_embed_site_option(), $pf_key);
        pf_no_record();
        pf_row(830, array('site' => $pf_key));
    },
    'entries of 0.9.1, which name no site' => static function () use ($pf_site) {
        pf_no_record();
        pf_row(830, array('url' => $pf_site . '/old-post'));
    },
);
foreach ($pf_cases as $pf_case => $pf_make) {
    pl_fresh();
    pl_made('a:skyphusion-ai');
    pl_write(830, 1);
    $pf_make();
    expect('ready in one run: ' . $pf_case, array(pf_run(), skyphusion_ai_embed_config()['account'], pl_sent('upsert')), array($pf_done, $pl_a, array('POST a:skyphusion-ai upsert')));
    if (null === $pf_home) {
        unset($GLOBALS['cfais_options']['home']);
    } else {
        update_option('home', $pf_home);
    }
}
pl_fresh();
pl_made('a:skyphusion-ai');
$GLOBALS['pl_missing'] = array('b:skyphusion-ai' => true);
pl_write(831, 1);
pf_run();
pl_account('b');
$pf_there = pf_run();
pl_account('a');
expect('ready in one run: the account changed and changed back', array($pf_there, pf_run(), pl_places(831)), array($pf_done, $pf_done, array('a:skyphusion-ai:1', 'b:skyphusion-ai:1')));

// The sample of entries.
pl_fresh();
pf_no_record();
pl_made('a:skyphusion-ai');
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
for ($pf_id = 1; $pf_id <= 45; $pf_id++) {
    skyphusion_ai_embed_part_set($pf_id, 1);
    pf_row($pf_id, 45 === $pf_id ? array('site' => $pf_key) : array());
}
expect('the highest own ids are read, at most 20 in one request', array(pf_ask(), pl_sent('get_by_ids')), array('ours', array('POST a:skyphusion-ai get_by_ids', 'POST a:skyphusion-ai get_by_ids')));
delete_option('skyphusion_ai_embed_pin');
$GLOBALS['pl_index']['a:skyphusion-ai'] = array_merge(array('p900' => array('id' => 'p900', 'metadata' => $pf_other)), $GLOBALS['pl_index']['a:skyphusion-ai']);
expect('one entry of another site decides before our entries', pf_ask(), 'foreign');
$GLOBALS['pl_fail'] = array('list' => 'refused');
expect('a list that fails gives no answer', pf_ask(), 'unread');
$GLOBALS['pl_fail'] = array('get_by_ids' => 'refused');
expect('a read that fails gives no answer', pf_ask(), 'unread');
pl_fresh();
$GLOBALS['pl_size'] = 768;
expect('another shape is not used, but a delete accepts any shape', array(pf_ask(), pf_ask('')), array('foreign', 'ours'));
pl_fresh();
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
expect('a deleted index is gone', pf_ask(), 'gone');

// The key of the saved Worker is ours too.
pl_fresh();
pf_no_record();
pl_made('a:skyphusion-ai');
pf_row(840, $pf_other);
$pf_before = pf_ask();
$pf_worker = get_option('skyphusion_ai_worker', null);
update_option('skyphusion_ai_worker', array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture', 'site_key' => 'other.example'), false);
expect('entries with the key of the saved Worker are ours', array($pf_before, pf_ask()), array('foreign', 'ours'));
null === $pf_worker ? delete_option('skyphusion_ai_worker') : update_option('skyphusion_ai_worker', $pf_worker, false);

// A key that is not ASCII has two forms, so it does not show another site.
expect('a key that is not ASCII is not another site', array(
    skyphusion_ai_embed_row_is_foreign(array('site' => "b\xc3\xbccher.example")),
    skyphusion_ai_embed_row_is_foreign(array('site' => 'xn--bcher-kva.example')),
), array(false, true));

// On a multisite in subdirectories, old entries of /sub look like entries of the main site.
pl_fresh();
pf_no_record();
pl_made('a:skyphusion-ai');
pf_row(850, array('url' => $pf_site . '/sub/post'));
$pf_single = pf_ask();
delete_option('skyphusion_ai_embed_pin');
$GLOBALS['cfais_multisite'] = true;
expect('old entries under a subdirectory do not show our index on a multisite', array($pf_single, pf_ask()), array('ours', 'foreign'));
pf_config(array('created' => 1, 'account' => $pl_a));
expect('they do with the saved account', pf_ask(), 'ours');
unset($GLOBALS['cfais_multisite']);

// Entries of 0.9.1 get a place only from our index.
pl_fresh();
pl_legacy(860, '');
pf_row(860, $pf_other);
skyphusion_ai_embed_resolve(array(860));
expect('an entry that names another site gives no known place', pl_places(860), array('::1'));
pl_fresh();
pl_legacy(861);
$GLOBALS['pl_fail'] = array('index' => 'refused');
$pf_read = skyphusion_ai_embed_resolve(array(861));
expect('with no clear answer no entry is read', array(is_wp_error($pf_read), pl_sent('get_by_ids'), pl_places(861)), array(true, array(), array('::1')));

// Each batch of a move asks about the target.
pl_fresh();
pl_store(870, 1);
pl_store(871, 1);
$GLOBALS['pl_missing'] = array('a:other-index' => true);
$pf_created = false;
pf_next();
skyphusion_ai_embed_move_batch('other-index', array($GLOBALS['cfais_posts_by_id'][870]), $pf_created);
expect('the target of a move names this install', $GLOBALS['pl_made']['a:other-index']['description'], skyphusion_ai_embed_mark());
pl_made('a:other-index', 'skyphusion-ai install ' . str_repeat('f', 32));
pf_next();
$pf_moved = skyphusion_ai_embed_move_batch('other-index', array($GLOBALS['cfais_posts_by_id'][871]), $pf_created);
expect('a later batch writes nothing when the target changed', array($pf_moved['state'], $pf_moved['reason'], pl_sent('upsert'), pl_places(871)), array('blocked', 'name_taken', array(), array('a:skyphusion-ai:1')));

// No answer about the index stops a removal at a known place.
$pf_states = array(
    'another site has the index' => static function () {
        pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
    },
    'Cloudflare does not say' => static function () {
        $GLOBALS['pl_fail'] = array('index' => 'refused', 'list' => 'refused', 'get_by_ids' => 'refused');
    },
    'the index is gone' => static function () {
        $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => 410);
    },
);
foreach ($pf_states as $pf_case => $pf_make) {
    foreach (array('hidden', 'deleted', 'waiting') as $pf_how) {
        pl_fresh();
        pl_store(880, 1);
        $pf_make();
        pf_next();
        if ('hidden' === $pf_how) {
            pl_hide(880);
        } elseif ('deleted' === $pf_how) {
            skyphusion_ai_embed_on_delete(880);
        } else {
            skyphusion_ai_embed_removal_pending(880, 1);
            $GLOBALS['cfais_posts_by_id'][880]['post_status'] = 'draft';
            skyphusion_ai_embed_retry_removals();
        }
        expect('a ' . $pf_how . ' post is removed when ' . $pf_case, pl_sent('delete_by_ids'), array('POST a:skyphusion-ai delete_by_ids'));
    }
}
// A store that waits for an answer does not hold back a removal.
pl_fresh();
pl_store(881, 1);
skyphusion_ai_embed_removal_pending(881, 1);
pl_write(881, 1, 'B');
skyphusion_ai_embed_pending_write(882, $pl_a, 'old-index', 1);
$GLOBALS['pl_fail'] = array('index' => 'refused');
pf_next();
skyphusion_ai_embed_retry_removals();
expect('a removal from another index does not wait for a store', array(pl_sent('delete_by_ids'), pl_sent('upsert')), array(array('POST a:old-index delete_by_ids'), array()));

// An entry of 0.9.1 has no known place. The entry under its id can be one of another site.
$pf_unknown = static function ($metadata, $saved) {
    pl_fresh();
    pl_legacy(890, '');
    pf_row(890, $metadata);
    if ('' === $saved) {
        delete_option(skyphusion_ai_embed_site_option());
    } else {
        update_option(skyphusion_ai_embed_site_option(), $saved);
    }
    $GLOBALS['cfais_posts_by_id'][890]['post_status'] = 'private';
    $state = skyphusion_ai_embed_remove(890, skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials())['state'];
    return array($state, count(pl_sent('delete_by_ids')), count(skyphusion_ai_embed_pending_here()), skyphusion_ai_embed_places(890));
};
expect('the entry of another site is not deleted and no removal waits here', $pf_unknown($pf_other, $pf_key), array('kept', 0, 0, array()));
expect('with no saved key it is not deleted too', $pf_unknown($pf_other, ''), array('kept', 0, 0, array()));
expect('and its removal stays in the list', array_column(skyphusion_ai_embed_pending_removals(), 'post_id'), array(890));
expect('with no saved key an entry with no site is deleted', $pf_unknown(array(), ''), array('removed', 1, 0, array()));
$pf_home = get_option('home', '');
$GLOBALS['cfais_options']['home'] = '';
$pf_no_key = $pf_unknown($pf_other, '');
expect('with no key of this site the hold keeps the removal', array($pf_no_key[0], $pf_no_key[1], $pf_no_key[2], count($pf_no_key[3])), array('blocked', 0, 1, 1));
$GLOBALS['cfais_options']['home'] = $pf_home;
expect('with another saved key the delete is sent', $pf_unknown($pf_other, 'old.example'), array('removed', 1, 0, array()));
expect('for an entry of ours the delete is sent', $pf_unknown(array('site' => $pf_key), $pf_key), array('removed', 1, 0, array()));
expect('for an entry with no site the delete is sent', $pf_unknown(array(), $pf_key), array('removed', 1, 0, array()));
expect('for a key that is not ASCII the delete is sent', $pf_unknown(array('site' => "b\xc3\xbccher.example"), $pf_key), array('removed', 1, 0, array()));

// A user is deleted on the main site of a network. Core switches to each site and deletes the posts there.
// This site was updated from 0.9.1 and had no run since. Another site made the index again.
foreach (array('' => 'no description', 'skyphusion-ai install ' . str_repeat('f', 32) => 'the description of another site') as $pf_text => $pf_case) {
    pl_fresh();
    $GLOBALS['cfais_multisite'] = true;
    // The request starts on the main site and keeps what it read there.
    $GLOBALS['cfais_options']['home'] = 'https://main.example';
    pl_made('a:skyphusion-ai', $pf_text);
    pf_ask();
    $GLOBALS['cfais_options']['home'] = 'https://main.example/sub';
    pl_legacy(895, '');
    pl_legacy(896, '');
    pf_row(895, $pf_other);
    pf_row(896, array());
    $pf_none = get_option(skyphusion_ai_embed_site_option(), '');
    foreach (array(895, 896) as $pf_id) {
        skyphusion_ai_embed_on_delete($pf_id);
        unset($GLOBALS['cfais_posts_by_id'][$pf_id], $GLOBALS['cfais_embed_meta'][$pf_id]);
        skyphusion_ai_embed_after_delete($pf_id);
    }
    expect('a user delete keeps the entry of another site: ' . $pf_case, array($pf_none, pl_held('a:skyphusion-ai'), array_column(skyphusion_ai_embed_pending_removals(), 'post_id')), array('', array('p895'), array(895)));
    $pf_one = array('here' => 0, 'other' => array(), 'unknown' => 1, 'absent' => 1);
    $pf_left = skyphusion_ai_embed_unfinished();
    pf_next();
    skyphusion_ai_embed_retry_removals();
    expect('and its removal is still counted after a retry: ' . $pf_case, array($pf_left, skyphusion_ai_embed_unfinished(), pl_held('a:skyphusion-ai')), array($pf_one, $pf_one, array('p895')));
    unset($GLOBALS['cfais_multisite']);
    $GLOBALS['cfais_options']['home'] = $pf_home;
}

// A failed store with no record names no account. The index is read, and the entry of another site stays.
foreach (array('', $pl_a) as $pf_account) {
    pl_fresh();
    pl_flag_only(891, 1);
    pf_row(891, $pf_other);
    update_option(skyphusion_ai_embed_site_option(), $pf_key);
    pf_config(array('account' => (string) $pf_account, 'account_seen' => ''));
    skyphusion_ai_embed_removal_pending(891, 1);
    $pf_wait = skyphusion_ai_embed_pending_removals()[0]['account'];
    foreach (skyphusion_ai_embed_pending_removals() as $pf_wait_row) {
        delete_option($pf_wait_row['name']);
    }
    pf_next();
    skyphusion_ai_embed_remove(891, skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials());
    expect('a failed store with ' . ('' === $pf_account ? 'no known account' : 'a known account'), array(pl_sent('delete_by_ids'), $pf_wait, pl_held('a:skyphusion-ai')), array(array(), '', array('p891')));
}

// A name in use can be changed, and the run starts again from the first post.
$pf_blocked = static function () {
    pl_fresh();
    pl_write(895, 1);
    pl_write(896, 1);
    $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
    skyphusion_ai_embed_step_now(1);
    pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
    pf_next();
    skyphusion_ai_embed_step_now(1);
};
$pf_blocked();
expect('the run stops in the middle', array(skyphusion_ai_embed_cursor()['reason'], skyphusion_ai_embed_cursor()['after'], skyphusion_ai_embed_config()['created']), array('name_taken', 895, 1));
skyphusion_ai_embed_apply(array('index' => 'new-index'));
$GLOBALS['pl_missing'] = array('a:new-index' => true);
expect('another name is saved', array(skyphusion_ai_embed_config()['index'], skyphusion_ai_embed_cursor()['reason']), array('new-index', ''));
expect('and every post goes to the new index', array(pf_run(1), pl_held('a:new-index')), array($pf_done, array('p895', 'p896')));
$pf_blocked();
$pf_worker = get_option('skyphusion_ai_worker', null);
update_option('skyphusion_ai_worker', array('url' => 'https://skyphusion-ai.example.workers.dev', 'secret' => 'fixture'), false);
skyphusion_ai_embed_apply(array('index' => 'new-index'));
expect('with a saved Worker the name stays and the text says why', array(skyphusion_ai_embed_config()['index'], strpos(skyphusion_ai_embed_name_taken_text(), 'remove the assistant Worker') !== false), array('skyphusion-ai', true));
null === $pf_worker ? delete_option('skyphusion_ai_worker') : update_option('skyphusion_ai_worker', $pf_worker, false);
pl_fresh();
skyphusion_ai_embed_apply(array('index' => 'new-index'));
expect('the name of an index of ours stays', skyphusion_ai_embed_config()['index'], 'skyphusion-ai');
// A save outside a run finds the name in use, and the screen says it.
pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
pl_store(897, 1);
expect('the screen names the reason with no run', array((int) skyphusion_ai_embed_cursor()['active'], strpos(pl_screen(), 'Each site needs its own index name') !== false), array(0, true));

// Core moves the images of a deleted post to its parent with direct SQL, and leaves their old copy in the cache.
if (!function_exists('clean_post_cache')) {
    function clean_post_cache($id)
    {
        wp_cache_delete((int) $id, 'posts');
    }
}
$pf_wp_posts = $GLOBALS['cfais_wp_posts'] ?? null;
/** Page 910 with stored images. Its parent is 900, or none. */
function pf_images($count, $parent)
{
    pl_fresh();
    pf_config(array('images' => 1, 'post_types' => array('post', 'attachment')));
    if (array() !== $parent) {
        pl_write(900, 1, 'A', $parent);
    }
    pl_store(910, 1, 'A', array('post_parent' => array() === $parent ? 0 : 900));
    $GLOBALS['cfais_wp_posts'] = array();
    for ($id = 911; $id < 911 + $count; $id++) {
        pl_store($id, 1, 'A', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 910, 'post_mime_type' => 'image/png'));
        $GLOBALS['cfais_wp_posts'][] = $GLOBALS['cfais_posts_by_id'][$id];
    }
    pf_next();
}
/** Delete page 910 the way core does it. */
function pf_delete_page()
{
    $to = $GLOBALS['cfais_posts_by_id'][910]['post_parent'];
    skyphusion_ai_embed_on_delete(910);
    foreach ($GLOBALS['cfais_wp_posts'] as $image) {
        $GLOBALS['pl_stale']['posts:' . $image['ID']] = static function () use ($image, $to) {
            $GLOBALS['cfais_posts_by_id'][$image['ID']]['post_parent'] = $to;
        };
    }
    unset($GLOBALS['cfais_posts_by_id'][910], $GLOBALS['cfais_embed_meta'][910]);
    skyphusion_ai_embed_after_delete(910);
}
foreach (array(
    'a private parent' => array(array('post_status' => 'private'), array()),
    'a draft parent' => array(array('post_status' => 'draft'), array()),
    'a parent with a password' => array(array('post_password' => 'fixture'), array()),
    'a public parent' => array(array('post_status' => 'publish'), array('p911')),
    'no parent' => array(array(), array('p911')),
) as $pf_case => $pf_parent) {
    pf_images(1, $pf_parent[0]);
    expect('the image is stored', pl_held('a:skyphusion-ai'), array('p910', 'p911'));
    pf_delete_page();
    expect('after a delete the image goes to ' . $pf_case, array(pl_held('a:skyphusion-ai'), $GLOBALS['cfais_posts_by_id'][911]['post_parent']), array($pf_parent[1], array() === $pf_parent[0] ? 0 : 900));
    skyphusion_ai_embed_on_save(911);
    expect('a later save of the image: ' . $pf_case, array(pl_held('a:skyphusion-ai'), pl_sent('upsert')), array($pf_parent[1], array()));
}
// A delete removes images and stores none, also when the text of an image waits for a store.
pf_images(1, array('post_status' => 'publish'));
pl_write(911, 1, 'B', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 910, 'post_mime_type' => 'image/png'));
pf_delete_page();
expect('the delete of a page stores no image', array(pl_held('a:skyphusion-ai'), pl_sent('upsert')), array(array('p911'), array()));
expect('no image is noted after the delete', $GLOBALS['skyphusion_ai_embed_moved_images'], array());
pf_images(23, array('post_status' => 'private'));
pf_delete_page();
expect('20 images are removed now and the others wait', array(count(pl_held('a:skyphusion-ai')), count(skyphusion_ai_embed_pending_here())), array(3, 3));
skyphusion_ai_embed_retry_removals();
expect('the others are removed by the next task', pl_held('a:skyphusion-ai'), array());
// With Trash first, the images are removed when the page goes to the Trash.
pf_images(1, array('post_status' => 'private'));
$GLOBALS['cfais_posts_by_id'][910]['post_status'] = 'trash';
skyphusion_ai_embed_on_save(910);
expect('Trash removes the image', pl_held('a:skyphusion-ai'), array());
pf_delete_page();
expect('and the delete after it sends nothing for it', count(pl_sent('delete_by_ids')), 2);
// The check for hidden posts does not trust the cache either.
pf_images(1, array('post_status' => 'private'));
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
$GLOBALS['pl_stale']['posts:911'] = static function () {
    $GLOBALS['cfais_posts_by_id'][911]['post_parent'] = 900;
};
expect('the check for hidden posts reads the image again', skyphusion_ai_embed_hidden_ids(), array(911));
$GLOBALS['cfais_wp_posts'] = $pf_wp_posts;

// Two requests that change the places of one post. The first one reads its places before the other
// one starts, and saves them after the other one ends.
function pf_move($id)
{
    $created = false;
    return skyphusion_ai_embed_move_batch('other-index', array($GLOBALS['cfais_posts_by_id'][$id]), $created)['state'];
}
$pf_writers = array(
    'a save' => static function () {
        return skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][920])['state'];
    },
    'a step' => static function () {
        return skyphusion_ai_embed_step_now(1)['stored'] ?? 'step';
    },
    'the command embed run' => static function () {
        return pl_cli('run');
    },
);
foreach ($pf_writers as $pf_how => $pf_writer) {
    foreach (array('a move ends during it', 'it ends during a move') as $pf_order) {
        pl_fresh();
        pl_made('a:other-index', skyphusion_ai_embed_mark());
        $pf_state = pl_store(920, 1);
        pl_write(920, 2, 'B');
        $GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][920]);
        pf_next();
        $pf_seen = '';
        $GLOBALS['pl_stale']['post_meta:920'] = 'a move ends during it' === $pf_order
            ? static function () use (&$pf_seen) {
                $pf_seen = pf_move(920);
            }
            : static function () use (&$pf_seen, $pf_writer) {
                $pf_writer();
                $pf_seen = 'copied';
            };
        'a move ends during it' === $pf_order ? $pf_writer() : pf_move(920);
        expect('both places stay: ' . $pf_how . ', ' . $pf_order, array($pf_state, $pf_seen, array_map(static function ($line) {
            return substr($line, 0, strrpos($line, ':'));
        }, pl_places(920))), array('embedded', 'copied', array('a:other-index', 'a:skyphusion-ai')));
        expect('and a hidden post leaves both: ' . $pf_how . ', ' . $pf_order, array(pl_hide(920), pl_held('a:skyphusion-ai'), pl_held('a:other-index')), array('removed', array(), array()));
    }
}

pl_fresh();
pl_store(921, 1);
$GLOBALS['pl_index']['a:other-index']['p921'] = array('id' => 'p921');
$GLOBALS['pl_on_delete'] = array('post_meta:921' => static function () use ($pl_a) {
    skyphusion_ai_embed_place_accepted(921, $pl_a, 'other-index', 1, 'text');
});
pl_hide(921);
expect('a removal keeps a place that another request added', array(pl_places(921), pl_held('a:skyphusion-ai')), array(array('a:other-index:1'), array()));
expect('and that place keeps its record', array(skyphusion_ai_embed_places_stored(921)[0]['hash'], '' === skyphusion_ai_embed_hash_get(921)), array('text', false));
expect('the next removal empties it', array(pl_hide(921), pl_held('a:other-index'), pl_places(921)), array('removed', array(), array()));

pl_fresh();
pl_store(922, 1);
$GLOBALS['pl_on_delete'] = array('post_meta:922' => static function () use ($pl_a) {
    skyphusion_ai_embed_place_accepted(922, $pl_a, 'skyphusion-ai', 3, 'text');
});
pl_hide(922);
expect('a removal keeps a place that another request stored again', array(pl_places(922), skyphusion_ai_embed_places(922)[0]['hash']), array(array('a:skyphusion-ai:3'), ''));

pl_fresh();
skyphusion_ai_embed_place_accepted(923, $pl_a, 'skyphusion-ai', 2, 'one');
$GLOBALS['pl_stale']['post_meta:923'] = static function () use ($pl_a) {
    skyphusion_ai_embed_place_accepted(923, $pl_a, 'skyphusion-ai', 5, 'two');
};
skyphusion_ai_embed_place_accepted(923, $pl_a, 'skyphusion-ai', 3, 'three');
expect('two stores at one place keep the higher count and no hash', array(pl_places(923), skyphusion_ai_embed_places(923)[0]['hash']), array(array('a:skyphusion-ai:5'), ''));

// Version 0.9.1 changes the hash and the part count, not the places.
function pf_old_version($id, $parts, $mark)
{
    $post = pl_write($id, max(1, $parts), $mark);
    foreach (skyphusion_ai_embed_passage_ids($id, $parts) as $passage) {
        $GLOBALS['pl_index']['a:skyphusion-ai'][$passage] = array('id' => $passage);
    }
    update_post_meta($id, skyphusion_ai_embed_hash_key(), hash('sha256', skyphusion_ai_embed_text($post, array('title', 'content', 'excerpt'))));
    update_post_meta($id, skyphusion_ai_embed_part_key(), (string) $parts);
}
pl_fresh();
pl_store(930, 2);
pf_old_version(930, 5, 'B');
expect('an older version stored more passages', array(count(pl_held('a:skyphusion-ai')), skyphusion_ai_embed_places_stored(930)[0]['count']), array(5, 2));
expect('a hidden post leaves with all of them', array(pl_hide(930), pl_held('a:skyphusion-ai')), array('removed', array()));

pl_fresh();
pl_store(931, 2);
pf_old_version(931, 5, 'B');
$pf_state = pl_store(931, 3, 'C');
expect('a shorter text leaves no old passage', array($pf_state, pl_held('a:skyphusion-ai'), pl_places(931)), array('embedded', array('p931', 'p931-1', 'p931-2'), array('a:skyphusion-ai:3')));

pl_fresh();
pl_store(932, 1);
update_post_meta(932, skyphusion_ai_embed_part_key(), '61');
foreach (skyphusion_ai_embed_passage_ids(932, 61) as $pf_id) {
    $GLOBALS['pl_index']['a:skyphusion-ai'][$pf_id] = array('id' => $pf_id);
}
$pf_count = count(pl_held('a:skyphusion-ai'));
expect('a hidden post with 61 passages leaves with all 61', array($pf_count, pl_hide(932), pl_held('a:skyphusion-ai')), array(61, 'removed', array()));

pl_fresh();
$pf_state = pl_store(933, 1);
delete_post_meta(933, skyphusion_ai_embed_hash_key());
delete_post_meta(933, skyphusion_ai_embed_part_key());
$GLOBALS['pl_index'] = array();
$GLOBALS['pl_log'] = array();
expect('a post that an older version removed is stored again', array($pf_state, pl_store(933, 1), count(pl_sent('upsert')), pl_held('a:skyphusion-ai')), array('embedded', 'embedded', 1, array('p933')));

/** Another request changes a post. This request keeps its old copy of the post and its record. */
function pf_old_cache($id, $other, $clears = 1)
{
    $old = array($GLOBALS['cfais_embed_meta'][$id] ?? array(), $GLOBALS['cfais_posts_by_id'][$id] ?? null);
    $other();
    $now = array($GLOBALS['cfais_embed_meta'][$id] ?? array(), $GLOBALS['cfais_posts_by_id'][$id] ?? null);
    list($GLOBALS['cfais_embed_meta'][$id], $GLOBALS['cfais_posts_by_id'][$id]) = $old;
    $read = static function () use ($id, $now, &$clears, &$read) {
        // With two clears, the other request ends between the first read and the save.
        if (0 < --$clears) {
            $GLOBALS['pl_stale']['post_meta:' . $id] = $read;
            return;
        }
        $GLOBALS['cfais_embed_meta'][$id] = $now[0];
    };
    $GLOBALS['pl_stale']['post_meta:' . $id] = $read;
    $GLOBALS['pl_stale']['posts:' . $id] = static function () use ($id, $now) {
        $GLOBALS['cfais_posts_by_id'][$id] = $now[1];
    };
}

// A removal waits for an entry in an index that is not in use now. A store with an old copy of the
// post does not end that wait.
pl_fresh();
pl_legacy(940, 'a:old-index');
skyphusion_ai_embed_resolve(array(940));
$pf_public = $GLOBALS['cfais_posts_by_id'][940];
pf_old_cache(940, static function () {
    pl_hide(940);
});
skyphusion_ai_embed_sync_post($pf_public);
skyphusion_ai_embed_retry_removals();
expect('the removal still waits after a store with an old copy', array_column((array) skyphusion_ai_embed_pending_removals(), 'post_id'), array(940));
pl_index_name('old-index');
pf_next();
skyphusion_ai_embed_retry_removals();
expect('and the entry leaves when that index is in use again', array(pl_held('a:old-index'), pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals()), array(array(), array(), array()));

// A row goes into the record of its post only when the record is saved.
pl_fresh();
pl_write(941, 1);
$pf_name = skyphusion_ai_embed_pending_name(941, '', 'skyphusion-ai');
skyphusion_ai_embed_pending_write(941, '', 'skyphusion-ai', 3);
$GLOBALS['cfais_meta_write_fails'] = skyphusion_ai_embed_places_key();
skyphusion_ai_embed_adopt_unknown(941, $pf_name);
unset($GLOBALS['cfais_meta_write_fails']);
expect('a row stays when the record is not saved', array(count(skyphusion_ai_embed_pending_removals()), pl_places(941)), array(1, array()));
skyphusion_ai_embed_adopt_unknown(941, $pf_name);
expect('and ends when the record has it', array(skyphusion_ai_embed_pending_removals(), pl_places(941)), array(array(), array('::3')));
// The record of another request is read first, so the row goes into that one.
skyphusion_ai_embed_pending_write(941, '', 'skyphusion-ai', 3);
pf_old_cache(941, static function () {
    delete_post_meta(941, skyphusion_ai_embed_places_key());
});
skyphusion_ai_embed_adopt_unknown(941, $pf_name);
expect('the row goes into the record that is saved now', array(skyphusion_ai_embed_pending_removals(), pl_places(941)), array(array(), array('::3')));
// The count of a place that another request dropped is not used again.
pl_fresh();
pl_store(943, 3);
pf_old_cache(943, static function () {
    pl_hide(943);
});
skyphusion_ai_embed_place_may_hold(943, $pl_a, 'skyphusion-ai', 1);
expect('a place that was dropped starts with the new count', pl_places(943), array('a:skyphusion-ai:1'));

// The place of a store is recorded before the request, also when another request just dropped it.
foreach (array(1 => 'before the record is read', 2 => 'before the record is saved') as $pf_clears => $pf_when) {
    pl_fresh();
    pl_store(942, 1);
    $GLOBALS['skyphusion_ai_embed_posts'] = array($GLOBALS['cfais_posts_by_id'][942]);
    skyphusion_ai_embed_rebuild_start();
    $pf_public = $GLOBALS['cfais_posts_by_id'][942];
    pf_old_cache(942, static function () {
        pl_hide(942);
    }, $pf_clears);
    $pf_gone = pl_held('a:skyphusion-ai');
    $pf_request = $GLOBALS['cfais_after_request'];
    $GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pf_request) {
        if ('/upsert' === substr($url, -7)) {
            pl_apply_upsert('a:skyphusion-ai', (string) $args['body']);
            throw new RuntimeException('the process ends here');
        }
        return $pf_request($url, $args);
    };
    $pf_end = '';
    try {
        skyphusion_ai_embed_sync_post($pf_public);
    } catch (RuntimeException $pf_error) {
        $pf_end = $pf_error->getMessage();
    }
    $GLOBALS['cfais_after_request'] = $pf_request;
    expect('a store that ends early leaves its place: ' . $pf_when, array($pf_gone, $pf_end, pl_held('a:skyphusion-ai'), pl_places(942)), array(array(), 'the process ends here', array('p942'), array('a:skyphusion-ai:1')));
    expect('and the entry can be removed: ' . $pf_when, array(pl_hide(942), pl_held('a:skyphusion-ai')), array('removed', array()));
}

// Delete index with another account saved, where no index has this name.
$pf_away = static function () {
    pl_fresh();
    pf_config(array('account' => str_repeat('a', 32)));
    pl_legacy(701);
    pl_store(702, 1);
    pl_account('b');
    $GLOBALS['pl_missing'] = array('b:skyphusion-ai' => true);
    pf_next();
};
$pf_away();
$pf_before = skyphusion_ai_embed_config();
$pf_answer = skyphusion_ai_embed_delete_index(true);
expect('an index of another account is not deleted here', array($pf_answer, skyphusion_ai_embed_config() === $pf_before, pl_places(702)), array(array('state' => 'blocked', 'reason' => 'not_ours'), true, array('a:skyphusion-ai:1')));
pl_account('a');
pf_next();
$pf_states = array(pl_hide(701), pl_hide(702));
expect('and hidden posts still leave it', array($pf_states, pl_held('a:skyphusion-ai')), array(array('removed', 'removed'), array()));
$pf_away();
pf_config(array('created' => 0));
expect('with no index in the settings, Delete index clears the rest', skyphusion_ai_embed_delete_index(true), array('state' => 'deleted'));
$pf_away();
pl_account('a');
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
pl_aged();
expect('an index that is gone from its own account is cleared too', array(skyphusion_ai_embed_delete_index(true), skyphusion_ai_embed_config()['created'], pl_places(702)), array(array('state' => 'deleted'), 0, array()));

// A new name starts the run again from the first post, and its counts too.
pl_fresh();
pf_config(array('account' => str_repeat('a', 32)));
foreach (array(711, 712, 713) as $pf_id) {
    pl_write($pf_id, 1);
}
$GLOBALS['skyphusion_ai_embed_posts'] = array_values(array_filter($GLOBALS['cfais_posts_by_id']));
skyphusion_ai_embed_step_now(1);
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
skyphusion_ai_embed_step_now(1);
$GLOBALS['pl_fail'] = array();
pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
pf_next();
skyphusion_ai_embed_step_now(1);
$pf_cursor = skyphusion_ai_embed_cursor();
expect('a run stops at an index of another site with its counts', array($pf_cursor['state'], $pf_cursor['reason'], $pf_cursor['failed'], $pf_cursor['embedded']), array('blocked', 'name_taken', 1, 1));
skyphusion_ai_embed_apply(array('index' => 'new-index'));
$GLOBALS['pl_missing'] = array('a:new-index' => true);
$pf_ran = pf_run(1);
$pf_cursor = skyphusion_ai_embed_cursor();
expect('the run with the new name ends as done', array($pf_ran, $pf_cursor['failed'], $pf_cursor['embedded'], pl_held('a:new-index')), array($pf_done, 0, 3, array('p711', 'p712', 'p713')));

// One post with entries of two sites under its ids. The removal reads each id that is recorded.
$pf_mixed = static function ($sites, $made = false) use ($pf_key) {
    pl_fresh();
    if ($made) {
        pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
    }
    pl_legacy(10, '');
    skyphusion_ai_embed_part_set(10, count($sites));
    update_option(skyphusion_ai_embed_site_option(), $pf_key);
    foreach ($sites as $part => $site) {
        if ('' !== $site) {
            pf_row(skyphusion_ai_embed_passage_id(10, $part) === 'p10' ? '10' : '10-' . $part, array('site' => $site));
        }
    }
    pf_next();
};
$pf_mixed(array('other.example', $pf_key, $pf_key));
expect('a removal takes only the passages that can be ours', array(pl_hide(10), pl_held('a:skyphusion-ai'), pl_places(10)), array('removed', array('p10'), array()));
$pf_mixed(array('', '', $pf_key));
expect('and also when the first passage is not there', array(pl_hide(10), pl_held('a:skyphusion-ai')), array('removed', array()));
$pf_mixed(array_merge(array('other.example'), array_fill(0, 24, ''), array($pf_key)));
expect('and also past the first 20 ids', array(pl_hide(10), pl_held('a:skyphusion-ai'), count(pl_sent('get_by_ids'))), array('removed', array('p10'), 2));
$pf_mixed(array('other.example', 'other.example', ''));
expect('with no passage of ours nothing is deleted', array(pl_hide(10), pl_held('a:skyphusion-ai'), pl_sent('delete_by_ids'), skyphusion_ai_embed_unfinished()['absent']), array('kept', array('p10', 'p10-1'), array(), 1));
$pf_mixed(array('other.example', $pf_key, $pf_key));
$GLOBALS['pl_fail'] = array('get_by_ids' => 'refused');
$pf_state = pl_hide(10);
expect('a removal waits when that read fails', array($pf_state, pl_sent('delete_by_ids'), count(skyphusion_ai_embed_pending_here())), array('blocked', array(), 1));
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_retry_removals();
expect('and takes the passages later', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals()), array(array('p10'), array()));

// The step looks for the place of an old record with the same read.
$pf_mixed(array('other.example', $pf_key, $pf_key), true);
expect('the place is known when another passage is ours', array(skyphusion_ai_embed_resolve(array(10)), pl_places(10), skyphusion_ai_embed_places(10)[0]['hash']), array(true, array('a:skyphusion-ai:3'), ''));
expect('a hidden post leaves that place', array(pl_hide(10), array_diff(array('p10-1', 'p10-2'), pl_held('a:skyphusion-ai'))), array('removed', array('p10-1', 'p10-2')));
$pf_mixed(array('other.example', $pf_key, $pf_key), true);
skyphusion_ai_embed_resolve(array(10));
$pf_state = pl_store(10, 1, 'B');
expect('a shorter text drops the other passages', array($pf_state, pl_held('a:skyphusion-ai')), array('embedded', array('p10')));
expect('and a hidden post leaves nothing there', array(pl_hide(10), pl_held('a:skyphusion-ai')), array('removed', array()));
$pf_mixed(array('other.example', 'other.example', ''), true);
skyphusion_ai_embed_resolve(array(10));
expect('with no passage of ours the place stays unknown', array(pl_places(10), count(skyphusion_ai_embed_places(10)[0]['absent'])), array(array('::3'), 1));

// With another saved site key, another name can be an old name of this site.
$pf_mixed(array('other.example'), true);
update_option(skyphusion_ai_embed_site_option(), 'old.example');
expect('an entry that can be ours gives a known place', array(skyphusion_ai_embed_resolve(array(10)), pl_places(10)), array(true, array('a:skyphusion-ai:1')));

// The place is on record with fewer passages than the old record has.
$pf_mixed(array($pf_key, $pf_key, $pf_key), true);
delete_post_meta(10, skyphusion_ai_embed_hash_key());
delete_post_meta(10, skyphusion_ai_embed_part_key());
skyphusion_ai_embed_place_accepted(10, $pl_a, 'skyphusion-ai', 1, 'text');
skyphusion_ai_embed_pending_write(10, '', 'skyphusion-ai', 3);
skyphusion_ai_embed_adopt_unknown(10, skyphusion_ai_embed_pending_name(10, '', 'skyphusion-ai'));
skyphusion_ai_embed_resolve(array(10));
expect('the known place takes the higher count', array(pl_places(10), pl_hide(10), pl_held('a:skyphusion-ai')), array(array('a:skyphusion-ai:3'), 'removed', array()));

// Many posts wait for a store and one hidden post waits for its removal. The removal is in the next run.
/** Public posts with a changed text that wait, then one hidden post that waits. */
function pf_waiting($stores)
{
    pl_fresh();
    for ($id = 1; $id <= $stores; $id++) {
        pl_store($id, 1);
        skyphusion_ai_embed_removal_pending($id, 1);
        pl_write($id, 1, 'B');
    }
    pl_store(99, 1);
    skyphusion_ai_embed_removal_pending(99, 1);
    $GLOBALS['cfais_posts_by_id'][99]['post_status'] = 'private';
    pf_config(array('statuses' => array('publish')));
    pf_next();
}
/** The waiting rows of these posts that a run has tried. */
function pf_tried()
{
    $tried = array();
    foreach (skyphusion_ai_embed_pending_removals() as $row) {
        if (0 < $row['tried']) {
            $tried[] = $row['post_id'];
        }
    }
    return $tried;
}
foreach (array('index' => 'the read of the index is refused', 'upsert' => 'each store is refused', 'none' => 'nothing is refused') as $pf_what => $pf_case) {
    pf_waiting(25);
    $GLOBALS['pl_fail'] = array($pf_what => 'refused');
    skyphusion_ai_embed_retry_removals();
    expect('a removal goes before the stores: ' . $pf_case, in_array('p99', pl_held('a:skyphusion-ai'), true), false);
    expect('and 19 stores fill the run: ' . $pf_case, 'none' === $pf_what ? 25 - count(skyphusion_ai_embed_pending_removals()) : count(pf_tried()), 19);
}
// A post with no text now, many removals that are always refused, and a store.
foreach (array(19, 25) as $pf_refused) {
    pl_fresh();
    pl_store(500, 2);
    pl_store(501, 3);
    skyphusion_ai_embed_removal_pending(500, 1);
    $GLOBALS['cfais_posts_by_id'][500] = embed_post(500, '', '');
    for ($pf_id = 1; $pf_id <= $pf_refused; $pf_id++) {
        skyphusion_ai_embed_pending_write($pf_id, $pl_a, 'old-index', 1);
        $GLOBALS['pl_refused_ids'][] = 'p' . $pf_id;
    }
    skyphusion_ai_embed_removal_pending(501, 1);
    pl_write(501, 1, 'B');
    pf_next();
    skyphusion_ai_embed_retry_removals();
    expect('one run removes the post with no text and does the store after ' . $pf_refused, array(pl_held('a:skyphusion-ai'), count(pl_sent('a:old-index delete_by_ids'))), array(array('p501'), 18));
}
// A removal in another index of this account has its place in the run too.
pf_waiting(25);
$GLOBALS['pl_index']['a:old-index']['p98'] = array('id' => 'p98');
skyphusion_ai_embed_pending_write(98, $pl_a, 'old-index', 1);
skyphusion_ai_embed_retry_removals();
expect('a removal in another index goes before the stores', array(pl_held('a:old-index'), in_array('p99', pl_held('a:skyphusion-ai'), true)), array(array(), false));

/** Waiting rows in this order: removals (true) and stores (false). Gives the ids of the removals. */
function pf_rows($rows)
{
    pl_fresh();
    pf_config(array('statuses' => array('publish')));
    $removals = array();
    foreach ($rows as $at => $removal) {
        $id = 3001 + $at;
        pl_write($id, 1);
        skyphusion_ai_embed_place_accepted($id, str_repeat('a', 32), 'skyphusion-ai', 1, 'a text');
        skyphusion_ai_embed_part_set($id, 1);
        skyphusion_ai_embed_pending_write($id, str_repeat('a', 32), 'skyphusion-ai', 1);
        if ($removal) {
            $GLOBALS['cfais_posts_by_id'][$id]['post_status'] = 'private';
            $removals[] = $id;
        }
    }
    pf_next();
    $GLOBALS['cfais_embed_loaded'] = array();
    return $removals;
}
// Many removals and no store: the run does not read each row before its first delete.
$pf_flush = array($GLOBALS['jobs_cache_runtime'] ?? null, $GLOBALS['jobs_flushes'] ?? 0);
pf_rows(array_fill(0, 300, true));
$GLOBALS['jobs_cache_runtime'] = true;
$GLOBALS['jobs_flushes'] = 0;
skyphusion_ai_embed_retry_removals();
expect('a run with no store loads 200 posts and sends 20 deletes', array(count($GLOBALS['cfais_embed_loaded']), count(pl_sent('delete_by_ids')), pf_tried()), array(200, 20, array()));
expect('and the cache of this request is empty after 200 rows', $GLOBALS['jobs_flushes'], 1);
list($GLOBALS['jobs_cache_runtime'], $GLOBALS['jobs_flushes']) = $pf_flush;
// The stores were tried longest ago. The removals after them do not wait.
$pf_ids = pf_rows(array_merge(array_fill(0, 250, false), array_fill(0, 5, true)));
foreach ($pf_ids as $pf_id) {
    skyphusion_ai_embed_pending_tried(skyphusion_ai_embed_pending_name($pf_id, $pl_a, 'skyphusion-ai'), 1);
}
skyphusion_ai_embed_retry_removals();
expect('removals after 250 stores are sent in this run', array(count(pl_sent('delete_by_ids')), array_intersect($pf_ids, array_column(skyphusion_ai_embed_pending_removals(), 'post_id'))), array(5, array()));
// A store has its place, also after the 200 first rows, so the removals do not hold it back.
foreach (array(25 => array(19, 1), 199 => array(19, 1), 200 => array(19, 1)) as $pf_count => $pf_want) {
    pf_rows(array_merge(array_fill(0, $pf_count, true), array(false)));
    skyphusion_ai_embed_retry_removals();
    expect('the removals and the stores of a run, with a store after ' . $pf_count . ' removals', array(count(pl_sent('delete_by_ids')), count(pl_sent('upsert'))), $pf_want);
}

// The list is one query for each 1,000 rows, and it is read as a whole.
pl_fresh();
for ($pf_id = 1; $pf_id <= 2000; $pf_id++) {
    skyphusion_ai_embed_pending_write($pf_id, $pl_a, 'old-index', 1);
}
$GLOBALS['cfais_embed_meta'] = array();
$GLOBALS['wpdb']->lists = 0;
$pf_single = 0;
$GLOBALS['pl_stale']['options:' . skyphusion_ai_embed_pending_name(1, $pl_a, 'old-index')] = static function () use (&$pf_single) {
    ++$pf_single;
};
expect('the list of 2,000 waiting removals is three queries', array(array_column(skyphusion_ai_embed_pending_removals(), 'post_id'), $GLOBALS['wpdb']->lists, $pf_single), array(range(1, 2000), 3, 0));

// A value that is not a list is not a waiting removal.
pl_fresh();
skyphusion_ai_embed_pending_write(1, $pl_a, 'old-index', 1);
foreach (array('O:8:"stdClass":1:{s:5:"count";i:1;}', 'text', 's:4:"text";') as $pf_id => $pf_value) {
    $GLOBALS['cfais_options'][skyphusion_ai_embed_pending_name(2 + $pf_id, $pl_a, 'old-index')] = $pf_value;
}
try {
    $pf_read = array_column(skyphusion_ai_embed_pending_removals(), 'post_id');
} catch (Error $pf_error) {
    $pf_read = $pf_error->getMessage();
}
expect('a waiting removal whose value is not a list is left out', $pf_read, array(1));

// A long list with public posts, and no time left after the first 200 rows.
/** The ids of the posts that a run with no time left loads. */
function pf_short_run()
{
    pf_next();
    $GLOBALS['cfais_embed_loaded'] = array();
    $GLOBALS['pl_log'] = array();
    skyphusion_ai_embed_retry_removals(0);
    return array_keys($GLOBALS['cfais_embed_loaded']);
}
$pf_ids = pf_rows(array_merge(array_fill(0, 600, false), array(true)));
$pf_read = pf_short_run();
expect('a removal after 600 stores is in the first run', array(count($pf_read), count(pl_sent('delete_by_ids')), count(pl_sent('upsert')), in_array($pf_ids[0], array_column(skyphusion_ai_embed_pending_removals(), 'post_id'), true)), array(200, 1, 19, false));
// The first rows: a post that is gone, one with a password, and an image with its parent.
foreach (array('gone', 'a password', 'an image') as $pf_case) {
    pf_rows(array_merge(array_fill(0, 300, false), array(true)));
    if ('gone' === $pf_case) {
        $GLOBALS['cfais_posts_by_id'][3301] = null;
    } elseif ('a password' === $pf_case) {
        $GLOBALS['cfais_posts_by_id'][3301]['post_status'] = 'publish';
        $GLOBALS['cfais_posts_by_id'][3301]['post_password'] = 'a password';
    } else {
        $GLOBALS['cfais_posts_by_id'][3301] = array('post_status' => 'inherit', 'post_type' => 'attachment', 'post_parent' => 9000) + $GLOBALS['cfais_posts_by_id'][3301];
        $GLOBALS['cfais_posts_by_id'][9000] = embed_post(9000, 'Parent', 'Body', array('post_status' => 'private'));
    }
    pf_short_run();
    expect('a removal is with the first rows: ' . $pf_case, array(count(pl_sent('delete_by_ids')), in_array(3301, array_column(skyphusion_ai_embed_pending_removals(), 'post_id'), true)), array(1, false));
}
// Each row is read in its turn. No request is accepted, so no row leaves the list.
$pf_turns = static function ($removals, $stores) {
    pf_rows(array_merge(array_fill(0, $removals, true), array_fill(0, $stores, false)));
    $GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused', 'upsert' => 'refused');
    $all = range(3001 + $removals, 3000 + $removals + $stores);
    $runs = 0;
    while (array() !== $all && 20 > $runs) {
        $all = array_diff($all, pf_short_run());
        ++$runs;
    }
    return $runs;
};
expect('450 rows are read in 3 runs of 200', $pf_turns(0, 450), 3);
expect('and in 3 runs of 180 after 25 removals that are refused', $pf_turns(25, 450), 3);
expect('and in 3 runs of 180 after 200 removals that are refused', $pf_turns(200, 450), 3);
// The place where a run goes on.
$pf_from = static function ($from) {
    pf_rows(array_fill(0, 450, false));
    $GLOBALS['pl_fail'] = array('upsert' => 'refused');
    $rows = array_column(skyphusion_ai_embed_pending_removals(), 'id');
    update_option('skyphusion_ai_embed_removal_from', $from($rows), false);
    $read = pf_short_run();
    return array($read[0], count($read), array_search((int) get_option('skyphusion_ai_embed_removal_from'), $rows, true));
};
expect('a run goes on after the last row', $pf_from(static function ($rows) { return $rows[299]; }), array(3301, 200, 49));
expect('and from the start after the end of the list', $pf_from(static function ($rows) { return $rows[449]; }), array(3001, 200, 199));
expect('and from the start after a row that is past the end', $pf_from(static function ($rows) { return $rows[449] + 1000; }), array(3001, 200, 199));
expect('and from the start when the saved row is not a number', $pf_from(static function ($rows) { return 'x'; }), array(3001, 200, 199));
expect('and after the place of a row that is gone', $pf_from(static function ($rows) {
    skyphusion_ai_embed_removal_forget(skyphusion_ai_embed_pending_name(3300, str_repeat('a', 32), 'skyphusion-ai'));
    return $rows[299];
}), array(3301, 200, 49));
// A run that gets no reply has saved its place.
pf_rows(array_fill(0, 450, false));
$pf_request = $GLOBALS['cfais_after_request'];
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pf_request) {
    return '/upsert' === substr($url, -7) ? new WP_Error('http_request_failed', 'No reply.') : $pf_request($url, $args);
};
$pf_read = array(pf_short_run()[0], pf_short_run()[0], pf_short_run()[0]);
$GLOBALS['cfais_after_request'] = $pf_request;
$GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
expect('a run that ends early does not hold the next one', $pf_read, array(3001, 3201, 3401));
// Two runs at the same time start from one place. Each row has its turn after them too.
pf_rows(array_fill(0, 450, false));
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
$pf_read = array();
pf_at('/upsert', static function () use (&$pf_read) {
    $pf_read = array_merge($pf_read, pf_short_run());
    delete_option('skyphusion_ai_embed_removal_from');
    $pf_read = array_merge($pf_read, pf_short_run());
});
for ($pf_run = 0; $pf_run < 3; $pf_run++) {
    $pf_read = array_merge($pf_read, pf_short_run());
}
expect('two runs at the same time leave out no row', array_diff(range(3001, 3450), $pf_read), array());
// A removal of the rest that the first query does not know, after many that are refused.
pf_rows(array_merge(array_fill(0, 30, true), array_fill(0, 300, false)));
$GLOBALS['cfais_posts_by_id'][3040] = embed_post(3040, '', '');
for ($pf_id = 3001; $pf_id <= 3030; $pf_id++) {
    $GLOBALS['pl_refused_ids'][] = 'p' . $pf_id;
}
pf_short_run();
expect('one removal of the rest is in each run', array(count(pl_sent('delete_by_ids')), in_array(3040, array_column(skyphusion_ai_embed_pending_removals(), 'post_id'), true)), array(19, false));
// Issue 381: with no answer to the query for the order, a long list is still read in parts.
pf_rows(array_fill(0, 1000, false));
$pf_at = array_column(skyphusion_ai_embed_pending_removals(), 'id', 'post_id');
$GLOBALS['wpdb']->order_fails = true;
$GLOBALS['pl_fail'] = array('upsert' => 'refused');
$pf_read = pf_short_run();
expect('381 with no answer for the order the run stops at the limit and saves its place', array($pf_read, (int) get_option(skyphusion_ai_embed_removal_from_name(), 0)), array(range(3001, 3200), (int) $pf_at[3200]));
$pf_read = pf_short_run();
expect('381 and the next run goes on from that place', $pf_read, range(3201, 3400));
expect('N23 and no row is lost', count(skyphusion_ai_embed_pending_removals()), 1000);
$GLOBALS['pl_fail'] = array();

// Issue 380: the saved place is the last row read, also when a removal before it was not sent.
pf_rows(array_fill(0, 600, false));
for ($pf_id = 3001; $pf_id <= 3030; $pf_id++) {
    $GLOBALS['cfais_posts_by_id'][$pf_id] = embed_post($pf_id, '', '');
    $GLOBALS['pl_refused_ids'][] = 'p' . $pf_id;
}
$pf_at = array_column(skyphusion_ai_embed_pending_removals(), 'id', 'post_id');
pf_short_run();
$pf_unsent = array_values(array_diff(range(3001, 3030), pf_tried()));
expect('380 the run finds removals that it does not send', array(array() !== $pf_unsent, (int) get_option(skyphusion_ai_embed_removal_from_name(), 0)), array(true, (int) $pf_at[3200]));
$pf_read = pf_short_run();
expect('380 and the next run goes on after the last row that was read', $pf_read, range(3201, 3400));

// Also when a store gets no reply, which ends the run.
pf_waiting(3);
$GLOBALS['pl_index']['a:old-index']['p98'] = array('id' => 'p98');
skyphusion_ai_embed_pending_write(98, $pl_a, 'old-index', 1);
$pf_request = $GLOBALS['cfais_after_request'];
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pf_request) {
    return '/upsert' === substr($url, -7) ? new WP_Error('http_request_failed', 'No reply.') : $pf_request($url, $args);
};
skyphusion_ai_embed_retry_removals();
$GLOBALS['cfais_after_request'] = $pf_request;
$GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
expect('and before a store that ends the run', array(pf_tried(), pl_held('a:old-index')), array(array(1), array()));

// Only a request with no reply ends the run.
pf_waiting(3);
$GLOBALS['pl_fail'] = array('index' => 'refused');
skyphusion_ai_embed_retry_removals();
expect('a refused read of the index does not end the run', pf_tried(), array(1, 2, 3));
foreach (array('' => 'the index', '/list?count=20' => 'its list', '/get_by_ids' => 'its entries') as $pf_path => $pf_what) {
    pf_waiting(3);
    // An index with no mark is judged by what it holds.
    pl_made('a:skyphusion-ai');
    delete_option('skyphusion_ai_embed_pin');
    unset($GLOBALS['cfais_posts_by_id'][99]);
    $pf_request = $GLOBALS['cfais_after_request'];
    $GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pf_request, $pf_path) {
        return '/indexes/skyphusion-ai' . $pf_path === substr($url, strpos($url, '/indexes/')) ? new WP_Error('http_request_failed', 'No reply.') : $pf_request($url, $args);
    };
    skyphusion_ai_embed_retry_removals();
    $GLOBALS['cfais_after_request'] = $pf_request;
    $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
    expect('no reply ends the run: ' . $pf_what, pf_tried(), array(1));
}

// A store that does not end is marked, so Retry finds the post. An index of another site has its own message.
foreach (array('gone' => true, 'unread' => true, 'foreign' => false) as $pf_proof => $pf_mark) {
    pl_fresh();
    if ('gone' === $pf_proof) {
        $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
    } elseif ('unread' === $pf_proof) {
        $GLOBALS['pl_fail'] = array('index' => 'refused');
    } else {
        pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
    }
    expect('a store is marked as failed: ' . $pf_proof, array(pl_store(950, 1), skyphusion_ai_embed_failed(950)), array('blocked', $pf_mark));
}

// An install with no saved id owns no marked index and makes none.
pl_fresh();
pf_no_record();
pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark_prefix());
delete_option('skyphusion_ai_embed_install');
expect('a mark with no id is not the mark of this install', pf_ask(), 'foreign');
pl_fresh();
pf_no_record();
delete_option('skyphusion_ai_embed_install');
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
// The option is there but empty, so the new id is not saved.
$GLOBALS['cfais_options']['skyphusion_ai_embed_install'] = '';
$pf_state = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
$pf_posts = array_filter($GLOBALS['pl_log'], static function ($line) {
    return 'POST ' === substr($line, 0, 5);
});
expect('with no saved id no index is made', array($pf_state['state'], array_values($pf_posts)), array('blocked', array()));
delete_option('skyphusion_ai_embed_install');
expect('with a saved id the index is made', skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'], 'ready');

// A step that cannot store still removes posts that are not public.
/** Stored posts with a password that no hook has seen, in an index that a step refuses. */
function pf_blocked($count, $foreign = true)
{
    pl_fresh();
    $GLOBALS['skyphusion_ai_embed_posts'] = array();
    for ($id = 721; $id < 721 + $count; $id++) {
        pl_store($id, 1);
        $GLOBALS['cfais_posts_by_id'][$id]['post_password'] = 'a password';
    }
    pl_store(720, 1);
    if ($foreign) {
        pl_made('a:skyphusion-ai', 'skyphusion-ai install ' . str_repeat('f', 32));
    }
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    $GLOBALS['cfais_cron_single'] = array();
    $GLOBALS['pl_log'] = array();
    pf_next();
}
pf_blocked(2);
$pf_result = skyphusion_ai_embed_step_now(0);
$pf_cursor = skyphusion_ai_embed_cursor();
expect('a blocked step removes posts that are not public', pl_held('a:skyphusion-ai'), array('p720'));
expect('and stays blocked with its reason', array($pf_result['state'], $pf_cursor['state'], $pf_cursor['reason'], $pf_result['processed'], pl_sent('upsert')), array('blocked', 'blocked', 'name_taken', 0, array()));

// A run on the command line and the cron event do one such step each.
pf_blocked(25);
$pf_lines = pl_cli('run');
expect('a run on the command line ends after one blocked step', array(count(preg_grep('/^embed_step=/', $pf_lines)), in_array('embed_state=blocked', $pf_lines, true), count(pl_sent('delete_by_ids')), count(pl_held('a:skyphusion-ai'))), array(1, true, 20, 6));
pf_next();
skyphusion_ai_embed_on_step_event();
expect('the cron step removes the rest', pl_held('a:skyphusion-ai'), array('p720'));
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_on_step_event();
expect('and then has nothing to send', pl_sent('delete_by_ids'), array());

// A list of many posts is checked in parts.
pf_blocked(2);
for ($pf_id = 2001; $pf_id < 2300; $pf_id++) {
    pl_write($pf_id, 1);
    skyphusion_ai_embed_hash_set($pf_id, 'text');
}
$GLOBALS['cfais_posts_by_id'][2001]['post_password'] = 'a password';
$GLOBALS['cfais_posts_by_id'][2299]['post_password'] = 'a password';
skyphusion_ai_embed_removal_pending(2001, 1);
$pf_seen = array();
for ($pf_turn = 0; $pf_turn < 40; $pf_turn++) {
    $pf_seen = array_merge($pf_seen, skyphusion_ai_embed_hidden_ids(200));
}
$pf_seen = array_values(array_unique($pf_seen));
sort($pf_seen);
expect('each part has other posts, and one that waits is last', $pf_seen, array(721, 722, 2299));
expect('without a limit all are checked', count(skyphusion_ai_embed_hidden_ids()), 4);

// With no reply the step ends its removals. A refused removal waits.
foreach (array('refused' => 3, 'no reply' => 1) as $pf_fail => $pf_count) {
    pf_blocked(3);
    $GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
    $pf_request = $GLOBALS['cfais_after_request'];
    if ('no reply' === $pf_fail) {
        $GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pf_request) {
            return '/delete_by_ids' === substr($url, -14) ? new WP_Error('http_request_failed', 'No reply.') : $pf_request($url, $args);
        };
    }
    skyphusion_ai_embed_step();
    $GLOBALS['cfais_after_request'] = $pf_request;
    $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
    expect('a blocked step with removals that fail: ' . $pf_fail, count(skyphusion_ai_embed_pending_removals()), $pf_count);
}

// A private post that the owner allowed stays, when no Worker reads this index.
pf_blocked(1);
pf_config(array('statuses' => array('publish', 'private')));
$GLOBALS['cfais_posts_by_id'][720]['post_status'] = 'private';
skyphusion_ai_embed_step();
expect('a private post that may be stored stays', array(skyphusion_ai_embed_private_rule(), pl_held('a:skyphusion-ai')), array('allow', array('p720')));

// The same post when the plugin cannot check for a Worker, and when a Worker reads this index.
foreach (array(403 => array('p720', 'p721'), 500 => array('p720', 'p721'), 200 => array('p720')) as $pf_status => $pf_expected) {
    pf_blocked(2);
    pf_config(array('statuses' => array('publish', 'private')));
    $GLOBALS['cfais_posts_by_id'][721] = array_merge($GLOBALS['cfais_posts_by_id'][721], array('post_password' => '', 'post_status' => 'private'));
    $GLOBALS['pl_worker_status'] = $pf_status;
    $GLOBALS['pl_worker'] = 200 === $pf_status ? pl_worker_reply('https://' . $pf_key, array('skyphusion-ai')) : '{"success":false}';
    unset($GLOBALS['skyphusion_ai_embed_private_rule']);
    skyphusion_ai_embed_step();
    expect('a stored private post leaves only for a Worker that can read it: ' . $pf_status, array(skyphusion_ai_embed_private_rule(), pl_held('a:skyphusion-ai')), array(200 === $pf_status ? 'live' : 'cannot', $pf_expected));
}

// Another request puts the post in the Trash while the private rule is read, and its removal is refused.
pl_fresh();
pf_config(array('statuses' => array('publish', 'private')));
$pf_post = pl_write(961, 1, 'A', array('post_status' => 'private'));
$pf_request = $GLOBALS['cfais_after_request'];
$pf_reads = 0;
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pf_request, &$pf_reads) {
    if ('/upsert' === substr($url, -7)) {
        // The kept answer ends while the store is on the way.
        unset($GLOBALS['skyphusion_ai_embed_private_rule']);
        $pf_reads = 1;
    } elseif (false !== strpos($url, '/workers/scripts/') && 1 === $pf_reads) {
        $pf_reads = 2;
        $last = $GLOBALS['cfais_last_request'];
        pf_old_cache(961, static function () {
            $GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
            $GLOBALS['cfais_posts_by_id'][961]['post_status'] = 'trash';
            skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][961]);
            $GLOBALS['pl_fail'] = array();
        });
        $GLOBALS['cfais_last_request'] = $last;
    }
    return $pf_request($url, $args);
};
skyphusion_ai_embed_sync_post($pf_post);
$GLOBALS['cfais_after_request'] = $pf_request;
pf_next();
skyphusion_ai_embed_retry_removals();
expect('a post that goes to the Trash during that read leaves the index', array($pf_reads, pl_held('a:skyphusion-ai')), array(2, array()));

// Another request hides the post while the extra passages of a shorter text are deleted.
foreach (array('refused' => 'its removal is refused', '' => 'its removal is done') as $pf_what => $pf_case) {
    pl_fresh();
    pl_store(960, 3);
    // Each model call uses 7 neurons.
    $GLOBALS['cfais_body_from_request'] = static function () {
        $pf_reply = json_decode((string) $GLOBALS['pl_answer'](), true);
        if (isset($pf_reply['result']['data'])) {
            $pf_reply['result']['usage'] = array('neurons' => 7);
        }
        return json_encode($pf_reply);
    };
    $pf_request = $GLOBALS['cfais_after_request'];
    $GLOBALS['cfais_after_request'] = static function ($url, $args) use ($pf_request, $pf_what) {
        if ('/delete_by_ids' !== substr($url, -14)) {
            return $pf_request($url, $args);
        }
        $GLOBALS['cfais_after_request'] = $pf_request;
        $last = $GLOBALS['cfais_last_request'];
        pf_old_cache(960, static function () use ($pf_what) {
            $GLOBALS['pl_fail'] = array('delete_by_ids' => $pf_what);
            pl_hide(960);
            $GLOBALS['pl_fail'] = array();
        });
        $GLOBALS['cfais_last_request'] = $last;
        return $pf_request($url, $args);
    };
    pl_store(960, 1, 'B');
    $GLOBALS['cfais_after_request'] = $pf_request;
    pf_next();
    skyphusion_ai_embed_retry_removals();
    expect('a post hidden during that delete leaves the index: ' . $pf_case, pl_held('a:skyphusion-ai'), array());
    expect('and the daily total has its neurons: ' . $pf_case, skyphusion_ai_embed_config()['neurons'], 7);
}

/** Run this once, just before the first request whose address has this end. */
function pf_at($end, $other)
{
    $request = $GLOBALS['cfais_after_request'];
    $GLOBALS['cfais_after_request'] = static function ($url, $args) use ($request, $end, $other) {
        if (substr($url, -strlen($end)) !== $end) {
            return $request($url, $args);
        }
        $GLOBALS['cfais_after_request'] = $request;
        $last = $GLOBALS['cfais_last_request'];
        $other($url, $args);
        $GLOBALS['cfais_last_request'] = $last;
        return $request($url, $args);
    };
}

// A copy writes a place in another index while an older removal from it is sent.
pl_fresh();
pl_store(962, 1);
skyphusion_ai_embed_place_accepted(962, $pl_a, 'old-index', 1, 'an older text');
skyphusion_ai_embed_pending_write(962, $pl_a, 'old-index', 1);
pf_at('/old-index/delete_by_ids', static function () use ($pl_a) {
    skyphusion_ai_embed_place_may_hold(962, $pl_a, 'old-index', 1);
});
skyphusion_ai_embed_retry_removals();
expect('a place that a copy wrote during the removal stays', array(pl_sent('a:old-index delete_by_ids'), pl_places(962)), array(array('POST a:old-index delete_by_ids'), array('a:old-index:1', 'a:skyphusion-ai:1')));

// Another request recorded a place in another index. This request has an older copy of the record.
pl_fresh();
pl_store(974, 1);
skyphusion_ai_embed_pending_write(974, $pl_a, 'old-index', 1);
pf_old_cache(974, static function () use ($pl_a) {
    skyphusion_ai_embed_place_accepted(974, $pl_a, 'old-index', 1, 'an older text');
});
skyphusion_ai_embed_retry_removals();
wp_cache_delete(974, 'post_meta');
expect('a removal in another index drops the place that is saved now', array(pl_sent('a:old-index delete_by_ids'), pl_places(974)), array(array('POST a:old-index delete_by_ids'), array('a:skyphusion-ai:1')));

// A failed store with no record: the entry is ours, the read fails, or there is no entry.
$pf_waits = static function () {
    return array_map(static function ($row) {
        return array($row['account'], count($row['absent']));
    }, (array) skyphusion_ai_embed_pending_removals());
};
pl_fresh();
pl_flag_only(963, 3);
expect('with no record all our entries of the text are deleted', array(pl_hide(963), pl_held('a:skyphusion-ai'), $pf_waits()), array('removed', array(), array()));
pl_fresh();
pl_flag_only(964, 1);
$GLOBALS['pl_fail'] = array('get_by_ids' => 'refused');
expect('a read that fails keeps the removal, and a deploy waits', array(pl_hide(964), $pf_waits(), '' !== skyphusion_ai_embed_pending_refusal()), array('blocked', array(array('', 0)), true));
$GLOBALS['pl_fail'] = array();
skyphusion_ai_embed_retry_removals();
expect('and the next read finds the entry', array(pl_held('a:skyphusion-ai'), $pf_waits()), array(array(), array()));
pl_fresh();
pl_flag_only(965, 1);
$GLOBALS['pl_index'] = array();
expect('with no entry the removal waits for another index', array(pl_hide(965), pl_sent('delete_by_ids'), $pf_waits()), array('kept', array(), array(array('', 1))));
expect('it does not stop a deploy and sends no more requests', array(skyphusion_ai_embed_pending_refusal(), skyphusion_ai_embed_retry_removals(), pl_sent('get_by_ids')), array('', 0, array('POST a:skyphusion-ai get_by_ids')));
pl_index_name('old-index');
$GLOBALS['pl_index']['a:old-index']['p965'] = array('id' => 'p965');
pf_next();
skyphusion_ai_embed_retry_removals();
expect('the index that has the entry ends it', array(pl_held('a:old-index'), $pf_waits()), array(array(), array()));

// The process of a store ends, the post is hidden, and then the store arrives.
pl_fresh();
$pf_post = pl_write(966, 2);
$pf_lines = '';
pf_at('/upsert', static function ($url, $args) use (&$pf_lines) {
    $pf_lines = (string) $args['body'];
    throw new RuntimeException('the process ends here');
});
try {
    skyphusion_ai_embed_sync_post($pf_post);
} catch (RuntimeException $pf_error) {
    $pf_end = $pf_error->getMessage();
}
$GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
expect('a delete before the store arrives keeps one more removal', array(pl_hide(966), pl_places(966), array_column(skyphusion_ai_embed_pending_removals(), 'count')), array('removed', array(), array(2)));
pl_apply_upsert('a:skyphusion-ai', $pf_lines);
skyphusion_ai_embed_retry_removals();
expect('that one deletes what arrived, and no removal waits', array(pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals(), count(pl_sent('delete_by_ids'))), array(array(), array(), 2));
skyphusion_ai_embed_retry_removals();
expect('and no more deletes are sent', count(pl_sent('delete_by_ids')), 2);

// The option of a waiting removal is not saved. The place stays in the record.
$pf_kept = array(
    'an index that is not ours' => static function () {
        pl_legacy(967);
        pf_config(array('account' => str_repeat('b', 32)));
    },
    'an entry that is not found' => static function () {
        pl_legacy(967, '');
    },
    'a place in another account' => static function () {
        skyphusion_ai_embed_place_accepted(967, str_repeat('b', 32), 'skyphusion-ai', 1, 'a text');
    },
    'a store that can still arrive' => static function () use ($pl_a) {
        skyphusion_ai_embed_place_accepted(967, $pl_a, 'skyphusion-ai', 1, '');
    },
);
foreach ($pf_kept as $pf_case => $pf_make) {
    pl_fresh();
    pl_write(967, 1);
    $pf_make();
    $pf_before = pl_places(967);
    pf_next();
    foreach (array('', $pl_a, str_repeat('b', 32)) as $pf_account) {
        $pf_name = skyphusion_ai_embed_pending_name(967, $pf_account, 'skyphusion-ai');
        $pf_lose = static function () use ($pf_name, &$pf_lose) {
            unset($GLOBALS['cfais_options'][$pf_name]);
            $GLOBALS['pl_stale']['options:' . $pf_name] = $pf_lose;
        };
        $pf_lose();
        unset($pf_lose);
    }
    $pf_state = skyphusion_ai_embed_remove(967, skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials())['state'];
    expect('a removal that is not saved keeps the place: ' . $pf_case, array($pf_state, count($pf_before), pl_places(967)), array('blocked', 1, $pf_before));
}

// A row with a lower count is there, and the higher count is not saved.
pl_fresh();
pl_write(975, 3);
skyphusion_ai_embed_place_accepted(975, str_repeat('b', 32), 'skyphusion-ai', 3, 'a text');
skyphusion_ai_embed_pending_write(975, str_repeat('b', 32), 'skyphusion-ai', 1);
$pf_name = skyphusion_ai_embed_pending_name(975, str_repeat('b', 32), 'skyphusion-ai');
$pf_row = get_option($pf_name);
$pf_lose = static function () use ($pf_name, $pf_row, &$pf_lose) {
    $GLOBALS['cfais_options'][$pf_name] = $pf_row;
    $GLOBALS['pl_stale']['options:' . $pf_name] = $pf_lose;
};
$pf_lose();
$pf_state = skyphusion_ai_embed_remove(975, skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials())['state'];
unset($GLOBALS['pl_stale']['options:' . $pf_name], $pf_lose);
expect('a waiting removal with a lower count keeps the place', array($pf_state, pl_places(975)), array('blocked', array('b:skyphusion-ai:3')));

// A store that needs its removal with no saved place names its place.
pl_fresh();
$GLOBALS['cfais_meta_write_fails'] = skyphusion_ai_embed_places_key();
$GLOBALS['pl_late'] = array('a:skyphusion-ai' => true);
$GLOBALS['pl_index']['a:skyphusion-ai']['p968'] = array('id' => 'p968');
skyphusion_ai_embed_take_back(968, skyphusion_ai_embed_credentials(), $pl_a, 'skyphusion-ai', 1, false);
unset($GLOBALS['cfais_meta_write_fails']);
expect('an entry that no read shows yet is deleted', pl_held('a:skyphusion-ai'), array());

// The index is gone and made again. Each place stays, and every post is stored again.
$pf_create = static function () {
    unset($GLOBALS['pl_missing']['a:skyphusion-ai']);
    pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
};
$pf_ends = static function () {
    throw new RuntimeException('the process ends here');
};
$pf_cases = array(
    'the reply is lost' => static function () {
        $GLOBALS['pl_fail'] = array('' => 'lost');
    },
    'the process ends after the create' => static function () use ($pf_create, $pf_ends) {
        pf_at('/indexes', static function () use ($pf_create, $pf_ends) {
            $pf_create();
            $pf_ends();
        });
    },
    'the process ends before the create' => static function () use ($pf_ends) {
        $GLOBALS['pl_stale']['post_meta:971'] = $pf_ends;
    },
    'another request made it first' => static function () use ($pf_create) {
        $GLOBALS['pl_on'] = array('POST a:' => $pf_create);
    },
    'another request stores a post at that time' => static function () use ($pf_create) {
        pf_at('/indexes', static function () use ($pf_create) {
            $pf_create();
            pf_next();
            pl_store(970, 2, 'B');
            $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
        });
    },
);
foreach ($pf_cases as $pf_case => $pf_make) {
    foreach (array('run', 'hide') as $pf_then) {
        pl_fresh();
        pl_store(970, 2);
        pl_store(971, 1);
        $GLOBALS['wpdb'] = new Pl_Selecting_Db();
        // A pass is past both posts.
        skyphusion_ai_embed_cursor_save(array_merge(skyphusion_ai_embed_cursor(), array('after' => 971, 'active' => 1, 'state' => 'running')));
        $GLOBALS['pl_index'] = array();
        $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
        pf_next();
        $pf_make();
        try {
            skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
        } catch (RuntimeException $pf_error) {
            $pf_end = $pf_error->getMessage();
        }
        $GLOBALS['cfais_last_request'] = array('url' => '', 'args' => array('body' => ''));
        $GLOBALS['pl_fail'] = array();
        $GLOBALS['pl_on'] = array();
        expect('the places stay when the index is made again: ' . $pf_case, array(pl_places(970), pl_places(971)), array(array('a:skyphusion-ai:2'), array('a:skyphusion-ai:1')));
        if ('run' === $pf_then) {
            expect('and every post is stored again: ' . $pf_case, array(pf_run()[0], pl_held('a:skyphusion-ai')), array('done', array('p970', 'p970-1', 'p971')));
            continue;
        }
        pf_next();
        pl_hide(970);
        expect('and a hidden post gets its delete: ' . $pf_case, array(count(pl_sent('delete_by_ids')), pl_held('a:skyphusion-ai')), array(1, array()));
    }
}

/** This many posts with a place in an index that is gone. */
function pf_many($count)
{
    pl_fresh();
    for ($id = 2001; $id < 2001 + $count; $id++) {
        skyphusion_ai_embed_place_accepted($id, str_repeat('a', 32), 'skyphusion-ai', 1, 'a text');
        skyphusion_ai_embed_part_set($id, 1);
    }
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    $GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
    pf_next();
}
/** The posts whose place in this index has a hash. */
function pf_hashed($index = 'skyphusion-ai')
{
    return array_values(array_filter(array_keys($GLOBALS['cfais_embed_meta']), static function ($id) use ($index) {
        return '' !== skyphusion_ai_embed_place_hash($id, str_repeat('a', 32), $index);
    }));
}

// The process ends in the second page. The next try reads only the posts that are left.
pf_many(250);
$GLOBALS['pl_stale']['post_meta:2211'] = $pf_ends;
try {
    skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
} catch (RuntimeException $pf_error) {
    $pf_end = $pf_error->getMessage();
}
expect('a process that ends in the second page keeps its work', array(pf_hashed(), pl_sent('POST a:')), array(range(2211, 2250), array()));
pf_next();
$GLOBALS['pl_cleared'] = array();
$pf_state = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'];
$pf_read = array_values(array_unique(preg_grep('/^post_meta:/', $GLOBALS['pl_cleared'])));
expect('the next try reads the rest and makes the index', array($pf_state, $pf_read[0], count($pf_read), pf_hashed(), in_array('POST a:', $GLOBALS['pl_log'], true)), array('ready', 'post_meta:2211', 40, array(), true));

// One post more than a page.
pf_many(201);
$pf_flush = array($GLOBALS['jobs_cache_runtime'] ?? null, $GLOBALS['jobs_flushes'] ?? 0);
$GLOBALS['jobs_cache_runtime'] = true;
$GLOBALS['jobs_flushes'] = 0;
expect('the post after a full page is read too', array(skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'], pf_hashed()), array('ready', array()));
expect('and the cache of this request is empty after each page', $GLOBALS['jobs_flushes'], 2);
list($GLOBALS['jobs_cache_runtime'], $GLOBALS['jobs_flushes']) = $pf_flush;

// These posts are listed again each time, because their place in another index keeps its hash.
pf_many(201);
for ($pf_id = 2001; $pf_id < 2202; $pf_id++) {
    skyphusion_ai_embed_place_accepted($pf_id, $pl_a, 'other-index', 1, 'a text');
}
expect('a place in another index keeps its hash, and the pages end', array(skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'], pf_hashed(), pf_hashed('other-index'), pl_places(2201)), array('ready', array(), range(2001, 2201), array('a:other-index:1', 'a:skyphusion-ai:1')));

// The list of the posts cannot be read.
pf_many(1);
$GLOBALS['wpdb']->fails = true;
expect('no index is made when the list of posts fails', array(skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'], pl_sent('POST a:'), pf_hashed()), array('blocked', array(), array(2001)));

// Another request stored the post. This request has an older copy of the record, with no hash.
pf_many(1);
skyphusion_ai_embed_place_accepted(2001, $pl_a, 'skyphusion-ai', 1, '');
pf_old_cache(2001, static function () use ($pl_a) {
    skyphusion_ai_embed_place_accepted(2001, $pl_a, 'skyphusion-ai', 1, 'a text');
});
$pf_old = $GLOBALS['cfais_embed_meta'][2001];
$GLOBALS['wpdb'] = new class extends Cfais_Meta_Db {
    public $ids = array('2001');
};
$pf_state = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'];
wp_cache_delete(2001, 'post_meta');
expect('the record that is saved now loses its hash', array($pf_state, '' === $pf_old[skyphusion_ai_embed_places_key()][0]['hash'], pf_hashed()), array('ready', true, array()));

// Another request stores a new text between the read and the write of a copy.
pl_fresh();
pl_store(972, 1);
pf_at('/other-index/upsert', static function () {
    pl_store(972, 1, 'B');
});
pf_move(972);
expect('a target with the older text is stored again', array(skyphusion_ai_embed_place_hash(972, $pl_a, 'other-index'), '' !== skyphusion_ai_embed_place_hash(972, $pl_a, 'skyphusion-ai')), array('', true));
pf_move(972);
expect('a copy of the present text has its hash', skyphusion_ai_embed_place_hash(972, $pl_a, 'other-index'), skyphusion_ai_embed_place_hash(972, $pl_a, 'skyphusion-ai'));

// The settings change while the index is deleted.
$pf_after = array(
    'another choice' => array(array('limit' => 77), array('skyphusion-ai', 77, 0, '')),
    'another index' => array(array('index' => 'new-index', 'limit' => 77), array('new-index', 77, 1, $pl_a)),
);
foreach ($pf_after as $pf_case => list($pf_change, $pf_expected)) {
    pl_fresh();
    pl_saved('a');
    pl_store(973, 1);
    pl_aged();
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    pf_next();
    $GLOBALS['pl_on'] = array('DELETE a:skyphusion-ai' => static function () use ($pf_change) {
        pf_config($pf_change);
        update_option('skyphusion_ai_embed_cursor', array('after' => 9), false);
        update_option('skyphusion_ai_embed_pin', array('new'), false);
    });
    $pf_state = skyphusion_ai_embed_delete_index(true)['state'];
    $pf_now = skyphusion_ai_embed_config();
    $pf_same = 'skyphusion-ai' === $pf_now['index'];
    expect('the cursor and the pin go with their own index only: ' . $pf_case, array(get_option('skyphusion_ai_embed_cursor', null), get_option('skyphusion_ai_embed_pin', null)), $pf_same ? array(null, null) : array(array('after' => 9), array('new')));
    expect('a change of the settings during Delete index stays: ' . $pf_case, array($pf_state, array($pf_now['index'], $pf_now['limit'], $pf_now['created'], $pf_now['account']), pl_places(973)), array('deleted', $pf_expected, array()));
}

// Another request writes records while Delete index clears them.
/** Two stored posts, 60 seconds ago. The other request runs when the first one is cleared. */
function pf_clearing($other)
{
    pl_fresh();
    pl_saved('a');
    pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
    pl_store(982, 1);
    pl_store(983, 1);
    pl_aged();
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    pf_next();
    $GLOBALS['pl_stale']['post_meta:982'] = static function () use ($other) {
        $GLOBALS['skyphusion_ai_embed_proof'] = array();
        $other();
    };
    $state = skyphusion_ai_embed_delete_index(true)['state'];
    return array($state, pl_places(983));
}
/** What the index has after the second post is hidden. */
function pf_hidden_983()
{
    pf_next();
    pl_hide(983);
    return in_array('p983', pl_held('a:skyphusion-ai'), true);
}
$pf_stays = array('deleted', array('a:skyphusion-ai:1'));
foreach (array('A' => 'the same text', 'B' => 'a new text') as $pf_mark => $pf_case) {
    $pf_now = pf_clearing(static function () use ($pf_mark) {
        pl_write(983, 1, $pf_mark);
        pf_run();
    });
    expect('a place that is written while the records are cleared stays: ' . $pf_case, array($pf_now, pf_hidden_983()), array($pf_stays, false));
}
// The place is recorded before the delete, and the reply to the store comes after it.
$pf_now = pf_clearing(static function () {
    skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
    pf_at('/upsert', static function () {
        pl_aged();
    });
    pl_store(983, 1, 'B');
});
expect('a store with a late reply keeps its place', array($pf_now, pf_hidden_983()), array($pf_stays, false));
pl_fresh();
pl_store(984, 3);
pf_at('/delete_by_ids', static function () {
    pl_aged();
});
pl_store(984, 1, 'B');
expect('a late reply for the extra passages gives a new time', skyphusion_ai_embed_places_stored(984)[0]['at'] > skyphusion_ai_embed_now(5), true);
pl_fresh();
pl_store(984, 1);
pl_aged();
pf_at('/other-index/upsert', static function () {
    pl_aged();
});
pf_move(984);
$pf_times = array();
foreach (skyphusion_ai_embed_places_stored(984) as $pf_place) {
    $pf_times[$pf_place['index']] = $pf_place['at'] > skyphusion_ai_embed_now(5);
}
expect('a copy with a late reply gives a new time to the target only', $pf_times, array('skyphusion-ai' => false, 'other-index' => true));
// A second Delete index, with no run after it and with one.
foreach (array(0 => array('deleted', array()), 1 => $pf_stays) as $pf_again => $pf_expected) {
    $pf_now = pf_clearing(static function () use ($pf_again) {
        pf_run();
        pl_aged();
        skyphusion_ai_embed_delete_index(true);
        if (1 === $pf_again) {
            pf_run();
        }
    });
    expect('a second Delete index while the records are cleared, with runs after it: ' . $pf_again, array($pf_now, pf_hidden_983()), array($pf_expected, false));
}
// Two servers can have clocks that differ by a few seconds.
foreach (array(3 => 1, 8 => 0) as $pf_age => $pf_left) {
    pl_fresh();
    pl_saved('a');
    pl_store(985, 1);
    skyphusion_ai_embed_pending_write(986, $pl_a, 'skyphusion-ai', 1);
    pl_aged($pf_age);
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    pf_next();
    $pf_state = skyphusion_ai_embed_delete_index(true)['state'];
    expect('records of this age in seconds when the index is deleted: ' . $pf_age, array($pf_state, count(pl_places(985)), count(skyphusion_ai_embed_pending_removals())), array('deleted', $pf_left, $pf_left));
}
// An index that is gone: the records are compared with the time before the answer.
pl_fresh();
pl_saved('a');
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
pl_store(985, 1);
pl_store(986, 1);
pl_aged();
$GLOBALS['pl_missing'] = array('a:skyphusion-ai' => true);
$GLOBALS['pl_stale']['post_meta:985'] = static function () use ($pl_a) {
    skyphusion_ai_embed_place_may_hold(986, $pl_a, 'skyphusion-ai', 1);
};
$pf_state = skyphusion_ai_embed_delete_index(true)['state'];
expect('an index that is gone has only its older records cleared', array($pf_state, pl_places(985), pl_places(986)), array('deleted', array(), array('a:skyphusion-ai:1')));
// A record of an earlier version has no time.
pl_fresh();
pl_saved('a');
pl_store(987, 1);
skyphusion_ai_embed_pending_write(987, $pl_a, 'skyphusion-ai', 1);
unset($GLOBALS['cfais_embed_meta'][987][skyphusion_ai_embed_places_key()][0]['at'], $GLOBALS['cfais_options'][skyphusion_ai_embed_pending_name(987, $pl_a, 'skyphusion-ai')]['at']);
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
pf_next();
$pf_state = skyphusion_ai_embed_delete_index(true)['state'];
expect('a record with no write time is cleared as before', array($pf_state, pl_places(987), skyphusion_ai_embed_pending_removals()), array('deleted', array(), array()));
// A waiting removal that another request writes again.
pl_fresh();
pl_saved('a');
pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
skyphusion_ai_embed_pending_write(988, $pl_a, 'skyphusion-ai', 1);
pl_aged();
$GLOBALS['wpdb'] = new Pl_Selecting_Db();
pf_next();
$GLOBALS['pl_stale']['options:' . skyphusion_ai_embed_pending_name(988, $pl_a, 'skyphusion-ai')] = static function () use ($pl_a) {
    skyphusion_ai_embed_pending_write(988, $pl_a, 'skyphusion-ai', 1);
};
$pf_state = skyphusion_ai_embed_delete_index(true)['state'];
expect('a waiting removal that is written while the records are cleared stays', array($pf_state, array_column(skyphusion_ai_embed_pending_removals(), 'post_id')), array('deleted', array(988)));
// A copy records the same place again while a removal of that place is sent.
pl_fresh();
pl_store(989, 1);
skyphusion_ai_embed_place_may_hold(989, $pl_a, 'old-index', 1);
skyphusion_ai_embed_pending_write(989, $pl_a, 'old-index', 1);
pf_at('/old-index/delete_by_ids', static function () use ($pl_a) {
    skyphusion_ai_embed_place_may_hold(989, $pl_a, 'old-index', 1);
});
skyphusion_ai_embed_retry_removals();
expect('a copy that starts during a waiting removal keeps its record', pl_places(989), array('a:old-index:1', 'a:skyphusion-ai:1'));
// A store starts after the delete of its place is sent, and it arrives later.
foreach (array('a known place' => array('pl_store', 1), 'a place of version 0.9.1' => array('pl_legacy', 'a:skyphusion-ai')) as $pf_case => $pf_make) {
    pl_fresh();
    pl_saved('a');
    pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
    $pf_make[0](993, $pf_make[1]);
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    pf_next();
    pf_at('/delete_by_ids', static function () use ($pl_a) {
        skyphusion_ai_embed_place_may_hold(993, $pl_a, 'skyphusion-ai', 2);
    });
    $pf_state = pl_hide(993);
    $GLOBALS['pl_index']['a:skyphusion-ai']['p993'] = array('id' => 'p993');
    $pf_rows = array_column(skyphusion_ai_embed_pending_removals(), 'count', 'post_id');
    pf_next();
    skyphusion_ai_embed_retry_removals();
    expect('a store that starts during a removal leaves one more removal waiting: ' . $pf_case, array($pf_state, $pf_rows, pl_held('a:skyphusion-ai'), pl_places(993)), array('removed', array(993 => 2), array(), array()));
}
// The delete of a waiting removal is refused, and the post has a place in another index only.
foreach (array('no other request' => false, 'another request records the place' => true) as $pf_case => $pf_other) {
    pl_fresh();
    pl_saved('a');
    pl_write(995, 1);
    skyphusion_ai_embed_place_accepted(995, $pl_a, 'other-index', 1, 'a text');
    skyphusion_ai_embed_pending_write(995, $pl_a, 'skyphusion-ai', 1);
    $GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
    if ($pf_other) {
        pf_at('/skyphusion-ai/delete_by_ids', static function () use ($pl_a) {
            skyphusion_ai_embed_place_may_hold(995, $pl_a, 'skyphusion-ai', 1);
        });
    }
    $pf_warnings = array();
    set_error_handler(static function ($number, $text) use (&$pf_warnings) {
        $pf_warnings[] = $text;
        return true;
    });
    $pf_state = pl_hide(995);
    restore_error_handler();
    $pf_saved = $GLOBALS['cfais_embed_meta'][995][skyphusion_ai_embed_places_key()];
    expect('each place of a refused removal has a time key: ' . $pf_case, array($pf_state, array_column($pf_saved, 'index'), count(array_column($pf_saved, 'at')), $pf_warnings), array('blocked', array('other-index', 'skyphusion-ai'), 2, array()));
}
// A store that starts before, during or after the try that fails can still arrive, so one more delete waits.
foreach (array('before', 'during', 'after') as $pf_when) {
    pl_fresh();
    pl_store(996, 2);
    $pf_starts = static function () use ($pl_a) {
        skyphusion_ai_embed_place_may_hold(996, $pl_a, 'skyphusion-ai', 2);
    };
    if ('before' === $pf_when) {
        $pf_starts();
    }
    $GLOBALS['pl_fail'] = array('delete_by_ids' => 'refused');
    if ('during' === $pf_when) {
        pf_at('/delete_by_ids', $pf_starts);
    }
    $pf_state = pl_hide(996);
    if ('after' === $pf_when) {
        $pf_starts();
    }
    $GLOBALS['pl_fail'] = array();
    skyphusion_ai_embed_retry_removals();
    $pf_rows = array_column(skyphusion_ai_embed_pending_removals(), 'count', 'post_id');
    $GLOBALS['pl_index']['a:skyphusion-ai']['p996'] = array('id' => 'p996');
    skyphusion_ai_embed_retry_removals();
    expect('one more delete waits for a store that starts ' . $pf_when . ' a removal that fails', array($pf_state, $pf_rows, pl_held('a:skyphusion-ai'), skyphusion_ai_embed_pending_removals()), array('blocked', array(996 => 2), array(), array()));
}
// A store of another place needs no more removals.
pl_fresh();
pl_store(994, 1);
pf_at('/delete_by_ids', static function () use ($pl_a) {
    skyphusion_ai_embed_place_may_hold(994, $pl_a, 'other-index', 1);
});
$pf_state = pl_hide(994);
expect('a store of another place during a removal leaves no removal waiting', array($pf_state, skyphusion_ai_embed_pending_removals(), pl_places(994)), array('removed', array(), array('a:other-index:1')));
// The index is made again before the reply to a store is read.
foreach (array('/upsert' => 1, '/delete_by_ids' => 3) as $pf_path => $pf_parts) {
    pl_fresh();
    pl_saved('a');
    pl_made('a:skyphusion-ai', skyphusion_ai_embed_mark());
    pl_store(990, $pf_parts);
    pl_aged();
    $GLOBALS['wpdb'] = new Pl_Selecting_Db();
    pf_next();
    pf_at($pf_path, static function () {
        pl_aged();
        skyphusion_ai_embed_delete_index(true);
        skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
        pf_ask();
    });
    $pf_state = pl_store(990, 1, 'B');
    $pf_hash = skyphusion_ai_embed_place_hash(990, $pl_a, 'skyphusion-ai');
    // The store went to the earlier index.
    $GLOBALS['pl_index'] = array();
    $GLOBALS['cfais_statuses'] = array();
    $pf_run = pf_run();
    expect('a store is done again when its index was made again before the reply: ' . $pf_path, array($pf_state, $pf_hash, $pf_run[0], pl_held('a:skyphusion-ai')), array('embedded', '', 'done', array('p990')));
}
// A place that is found by a read has the time of that read.
pl_fresh();
pl_legacy(991);
skyphusion_ai_embed_resolve(array(991));
expect('a place that is found by a read has a time', '' !== skyphusion_ai_embed_places_stored(991)[0]['at'], true);
$pf_place = array('account' => $pl_a, 'index' => 'skyphusion-ai', 'count' => 1, 'hash' => 'text', 'absent' => array());
$pf_joined = skyphusion_ai_embed_places_merge(array(array('at' => '1796000001.000000') + $pf_place), array(array('at' => '') + $pf_place), array(array('at' => '1796000002.000000') + $pf_place));
expect('two changes of one place keep the later time', array($pf_joined[0]['at'], $pf_joined[0]['hash']), array('1796000002.000000', ''));
/** The reader of a place record in version 0.9.3. */
function pf_reader_093($saved)
{
    $places = array();
    foreach ($saved as $place) {
        if (!is_array($place) || !isset($place['account'], $place['index'], $place['count'], $place['hash'])) {
            continue;
        }
        $places[] = array(
            'account' => (string) $place['account'],
            'index' => (string) $place['index'],
            'count' => max(1, (int) $place['count']),
            'hash' => (string) $place['hash'],
            'absent' => isset($place['absent']) && is_array($place['absent']) ? array_values($place['absent']) : array(),
        );
    }
    return $places;
}
pl_fresh();
pl_store(992, 2);
$pf_hash = skyphusion_ai_embed_hash_get(992);
expect('a record with a write time is the same record for version 0.9.3', pf_reader_093(get_post_meta(992, skyphusion_ai_embed_places_key(), true)), array(array('account' => $pl_a, 'index' => 'skyphusion-ai', 'count' => 2, 'hash' => $pf_hash, 'absent' => array())));
