<?php
/**
 * Reset clears plugin state and keeps text already stored on posts.
 * Issue #125.
 *
 * The Vectorize index is not deleted. A credential is not printed.
 */

$reset_secret = 'reset-sentinel-not-printed';
$reset_saved_env = getenv('CLOUDFLARE_API_KEY');
$reset_saved_stored = $GLOBALS['cfais_stored'];
$reset_mail_before = isset($GLOBALS['cfais_mail']) ? count($GLOBALS['cfais_mail']) : 0;
$reset_calls_before = isset($GLOBALS['cfais_calls']) ? (int) $GLOBALS['cfais_calls'] : 0;
$reset_can = isset($GLOBALS['cfais_can']) ? $GLOBALS['cfais_can'] : array();

if (!function_exists('delete_option')) {
    function delete_option($name)
    {
        unset($GLOBALS['cfais_options'][$name]);
        if ('skyphusion_ai_settings' === $name) {
            $GLOBALS['cfais_stored'] = array();
        }
        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($name)
    {
        unset($GLOBALS['cfais_store'][$name]);
        return true;
    }
}

require_once dirname(__DIR__) . '/includes/reset.php';

$reset_src = (string) file_get_contents(dirname(__DIR__) . '/includes/reset.php');
expect('reset does not send mail', strpos($reset_src, 'wp_mail') === false, true);
expect('reset does not delete post meta', strpos($reset_src, 'delete_post_meta') === false, true);
expect('reset does not call the index delete', strpos($reset_src, 'embed_delete') === false, true);
expect('reset does not call the network', strpos($reset_src, 'wp_remote_') === false, true);

expect('an empty confirm does not run', skyphusion_ai_reset_confirmed(array()), false);
expect('a ticked box confirms the reset', skyphusion_ai_reset_confirmed(array('skyphusion_ai_reset_confirm' => '1')), true);

putenv('CLOUDFLARE_API_KEY=' . $reset_secret);
$GLOBALS['cfais_stored']['endpoint'] = 'https://abc123.search.ai.cloudflare.com';
$GLOBALS['cfais_stored']['account_id'] = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$GLOBALS['cfais_options']['skyphusion_ai_prompts'] = array('assistant' => 'Custom prompt text.');
$GLOBALS['cfais_options']['skyphusion_ai_prompt_last'] = array('assistant' => 'last');
$GLOBALS['cfais_options']['skyphusion_ai_neurons'] = array('day' => '2026-10-26', 'neurons' => 40);
$GLOBALS['cfais_options']['skyphusion_ai_backfill'] = array('enabled' => 1, 'neurons' => 12);
$GLOBALS['cfais_options']['skyphusion_ai_insights'] = array(array('text' => 'red shoes'));
$GLOBALS['cfais_options']['skyphusion_ai_search_outcomes'] = array('day' => '2026-10-26');
$GLOBALS['cfais_options']['skyphusion_ai_vectorize'] = array('created' => 1, 'index' => 'shop');
$GLOBALS['cfais_options']['skyphusion_ai_embed_count'] = array(7 => array('page' => 1, 'posts' => 100, 'passages' => 100, 'chars' => 10));
$GLOBALS['cfais_options']['skyphusion_ai_embed_count_7'] = array('page' => 1, 'posts' => 100, 'passages' => 100, 'chars' => 10, 'time' => time());
$GLOBALS['cfais_options']['skyphusion_ai_assistant'] = array('enabled' => 1);
$GLOBALS['cfais_options']['skyphusion_ai_assistant_chats'] = array(array('q' => 'hello'));
$GLOBALS['cfais_options']['skyphusion_ai_gateway_down'] = time() + 100;
$GLOBALS['cfais_options']['connectors_ai_cloudflare_api_key'] = $reset_secret;
$GLOBALS['cfais_options']['wpai_connector_approvals'] = array(
    'skyphusion-ai.php' => array('skyphusion-ai' => true),
    'other/plugin.php' => array('cloudflare' => true),
);
$GLOBALS['cfais_store']['skyphusion_ai_models'] = array('value' => array('ok' => 1), 'expires' => 0, 'ttl' => 0);
$GLOBALS['cfais_store']['cfais_lead_abc'] = array('value' => 'cached answer', 'expires' => 0, 'ttl' => 0);
$GLOBALS['cfais_store']['skyphusion_ai_pc_abc'] = array('value' => array('text' => 'cached'), 'expires' => 0, 'ttl' => 0);
$GLOBALS['cfais_embed_meta'][4]['_yoast_wpseo_metadesc'] = 'A description already written.';
$GLOBALS['cfais_embed_meta'][4]['_wp_attachment_image_alt'] = 'Alt already written.';
$GLOBALS['cfais_embed_meta'][4]['skyphusion_ai_embed_hash'] = 'hash-of-stored-text';
$GLOBALS['cfais_embed_meta'][4]['_skyphusion_ai_decorative_alt'] = '1';
$GLOBALS['skyphusion_ai_backfill_aioseo'][4] = 'All in One SEO text.';
$reset_meta_before = $GLOBALS['cfais_embed_meta'][4];

// Issue #294. A saved Worker stops the reset, with or without an address.
foreach (array('an address' => array('url' => 'https://skyphusion-ai.example.workers.dev'), 'a secret only' => array('secret' => str_repeat('a', 32)), 'an account id only' => array('account_id' => str_repeat('a', 32))) as $reset_case => $reset_record) {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = $reset_record;
    $reset_blocked = skyphusion_ai_reset_apply();
    expect('a Worker with ' . $reset_case . ' stops the reset', $reset_blocked['blocked'], true);
    expect('the record with ' . $reset_case . ' stays', $GLOBALS['cfais_options']['skyphusion_ai_worker'], $reset_record);
    expect('other state stays with ' . $reset_case, isset($GLOBALS['cfais_options']['skyphusion_ai_prompts']), true);
}
$GLOBALS['cfais_can']['manage_options'] = true;
ob_start();
skyphusion_ai_reset_render();
expect('the reset section points to the button', strpos((string) ob_get_clean(), 'Select Remove the Worker before you reset.') !== false, true);
$_POST['skyphusion_ai_reset_confirm'] = '1';
skyphusion_ai_reset_handle();
unset($_POST['skyphusion_ai_reset_confirm']);
$reset_notice = get_transient('skyphusion_ai_check_' . get_current_user_id());
expect('the refused reset is not a success', $reset_notice['ok'], false);
expect('the refused reset names the button', strpos($reset_notice['message'], 'Select Remove the Worker first.') !== false, true);
expect('the refused reset names the forget control', strpos($reset_notice['message'], 'use Forget this Worker') !== false, true);
ob_start();
skyphusion_ai_reset_render();
expect('the reset section names the forget control', strpos((string) ob_get_clean(), 'use Forget this Worker') !== false, true);
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);

// A deploy or a removal that is running holds the lock.
$GLOBALS['cfais_locks'] = array('skyphusion_ai_worker_deploy' => 600);
$reset_busy = skyphusion_ai_reset_apply();
expect('a reset during a deploy is refused', $reset_busy['blocked'], true);
expect('a reset during a deploy clears nothing', isset($GLOBALS['cfais_options']['skyphusion_ai_prompts']), true);
expect('a reset during a deploy leaves the lock', isset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy']), true);
$_POST['skyphusion_ai_reset_confirm'] = '1';
skyphusion_ai_reset_handle();
unset($_POST['skyphusion_ai_reset_confirm']);
$reset_notice = get_transient('skyphusion_ai_check_' . get_current_user_id());
expect('the busy reset says why', array($reset_notice['ok'], strpos($reset_notice['message'], 'already running') !== false), array(false, true));
$GLOBALS['cfais_locks'] = array();
$GLOBALS['cfais_deleted_locked'] = array();
$GLOBALS['cfais_options']['skyphusion_ai_embed_removed_at'] = time();
$GLOBALS['cfais_options']['skyphusion_ai_embed_unremoved_5_abc'] = array('count' => 1, 'account' => str_repeat('a', 32), 'index' => 'skyphusion-ai');
$reset_saved_wpdb = $GLOBALS['wpdb'] ?? null;
$GLOBALS['wpdb'] = new Cfais_Meta_Db();
$reset_result = skyphusion_ai_reset_apply();
$GLOBALS['wpdb'] = $reset_saved_wpdb;
expect('the last removal time stays', isset($GLOBALS['cfais_options']['skyphusion_ai_embed_removed_at']), true);
expect('a kept removal stays', isset($GLOBALS['cfais_options']['skyphusion_ai_embed_unremoved_5_abc']), true);
expect('a reset with no Worker runs', $reset_result['blocked'], false);
expect('the reset holds the lock while it clears', $GLOBALS['cfais_deleted_locked']['skyphusion_ai_prompts'] ?? false, true);
expect('the reset releases the lock', $GLOBALS['cfais_locks'], array());
expect('settings are cleared', $GLOBALS['cfais_stored'], array());
expect('prompt edits are cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_prompts']), false);
expect('the last prompt row is cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_prompt_last']), false);
expect('usage is cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_neurons']), false);
expect('backfill progress is cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_backfill']), false);
expect('search logs are cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_insights']), false);
expect('search counts are cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_search_outcomes']), false);
expect('the local index record is cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_vectorize']), false);
expect('the running count is cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_embed_count']), false);
expect('the per-user running count is cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_embed_count_7']), false);
expect('assistant settings are cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_assistant']), false);
expect('assistant chats are cleared', isset($GLOBALS['cfais_options']['skyphusion_ai_assistant_chats']), false);
expect('the model list cache is cleared', isset($GLOBALS['cfais_store']['skyphusion_ai_models']), false);
expect('a cached lead answer is cleared', isset($GLOBALS['cfais_store']['cfais_lead_abc']), false);
expect('a prompt cache row is cleared', isset($GLOBALS['cfais_store']['skyphusion_ai_pc_abc']), false);
expect('the connector credential option stays', $GLOBALS['cfais_options']['connectors_ai_cloudflare_api_key'], $reset_secret);
expect('another plugin approval stays', !empty($GLOBALS['cfais_options']['wpai_connector_approvals']['other/plugin.php']['cloudflare']), true);
expect('this plugin approval is dropped', isset($GLOBALS['cfais_options']['wpai_connector_approvals']['skyphusion-ai.php']), false);
expect('a meta description stays on the post', $GLOBALS['cfais_embed_meta'][4]['_yoast_wpseo_metadesc'], 'A description already written.');
expect('alt text stays on the post', $GLOBALS['cfais_embed_meta'][4]['_wp_attachment_image_alt'], 'Alt already written.');
expect('the embed hash stays', $GLOBALS['cfais_embed_meta'][4]['skyphusion_ai_embed_hash'], 'hash-of-stored-text');
expect('a decorative image mark stays', $GLOBALS['cfais_embed_meta'][4]['_skyphusion_ai_decorative_alt'], '1');
expect('the post meta row is unchanged', $GLOBALS['cfais_embed_meta'][4], $reset_meta_before);
expect('All in One SEO text stays', $GLOBALS['skyphusion_ai_backfill_aioseo'][4], 'All in One SEO text.');
expect('the result says the index is kept', $reset_result['index'], 'kept');
expect('the result does not contain the sentinel', strpos((string) json_encode($reset_result), $reset_secret) === false, true);
expect('the notice does not contain the sentinel', strpos(skyphusion_ai_reset_notice(), $reset_secret) === false, true);
expect('reset does not call the network', isset($GLOBALS['cfais_calls']) ? (int) $GLOBALS['cfais_calls'] : 0, $reset_calls_before);
expect('the environment credential is unchanged', getenv('CLOUDFLARE_API_KEY'), $reset_secret);
expect('kept meta includes the alt key', in_array('_wp_attachment_image_alt', skyphusion_ai_reset_kept_meta_keys(), true), true);
expect('kept meta includes the embed hash', in_array('skyphusion_ai_embed_hash', skyphusion_ai_reset_kept_meta_keys(), true), true);

$GLOBALS['cfais_can']['manage_options'] = true;
ob_start();
skyphusion_ai_reset_render();
$reset_html = ob_get_clean();
expect('the button says Reset this plugin', strpos($reset_html, 'Reset this plugin') !== false, true);
expect('the button does not print the sentinel', strpos($reset_html, $reset_secret) === false, true);
$GLOBALS['cfais_can']['manage_options'] = false;
ob_start();
skyphusion_ai_reset_render();
$reset_hidden = ob_get_clean();
expect('the button is hidden without manage_options', $reset_hidden, '');

expect('reset sent no mail', isset($GLOBALS['cfais_mail']) ? count($GLOBALS['cfais_mail']) : 0, $reset_mail_before);

// The index is kept, so a kept removal still stops a deploy after the reset.
$reset_saved_account = getenv('CLOUDFLARE_ACCOUNT_ID');
$reset_saved_assistant = $GLOBALS['cfais_options']['skyphusion_ai_assistant'] ?? null;
$reset_saved_status = $GLOBALS['cfais_status'] ?? 200;
putenv('CLOUDFLARE_ACCOUNT_ID=' . str_repeat('a', 32));
skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'public'));
$GLOBALS['wpdb'] = new Cfais_Meta_Db();
$GLOBALS['cfais_status'] = 500;
$reset_deploy = skyphusion_ai_worker_deploy();
expect('a deploy after the reset is stopped by the kept removal', is_wp_error($reset_deploy) && strpos($reset_deploy->message, 'could not be removed from the index') !== false, true);
$GLOBALS['wpdb'] = $reset_saved_wpdb;
$GLOBALS['cfais_status'] = $reset_saved_status;
$GLOBALS['cfais_options']['skyphusion_ai_assistant'] = $reset_saved_assistant;
putenv(false === $reset_saved_account ? 'CLOUDFLARE_ACCOUNT_ID' : 'CLOUDFLARE_ACCOUNT_ID=' . $reset_saved_account);
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_unremoved_5_abc'], $GLOBALS['cfais_options']['skyphusion_ai_embed_removed_at']);

$GLOBALS['cfais_stored'] = $reset_saved_stored;
unset($GLOBALS['cfais_options']['connectors_ai_cloudflare_api_key']);
unset($GLOBALS['cfais_options']['wpai_connector_approvals']);
unset($GLOBALS['cfais_embed_meta'][4]);
unset($GLOBALS['skyphusion_ai_backfill_aioseo']);
$GLOBALS['cfais_can'] = $reset_can;
if (is_string($reset_saved_env) && '' !== $reset_saved_env) {
    putenv('CLOUDFLARE_API_KEY=' . $reset_saved_env);
} else {
    putenv('CLOUDFLARE_API_KEY');
}
