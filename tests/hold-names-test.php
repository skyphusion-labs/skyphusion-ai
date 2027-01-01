<?php
/**
 * Each option name and meta key that the plugin writes is a record that keeps
 * the hold, or a setting that does not (issue #453).
 *
 * A new name fails here until a person puts it in one of the two groups. A
 * record that is in neither group would let a copy end its own hold.
 */

// A site with nothing at Cloudflare can have each of these.
$hn_settings = array(
    'skyphusion_ai_activity',
    'skyphusion_ai_assistant',
    'skyphusion_ai_assistant_chats',
    'skyphusion_ai_backfill',
    'skyphusion_ai_db_version',
    'skyphusion_ai_embed_estimate',
    'skyphusion_ai_embed_note_due',
    'skyphusion_ai_embed_update_check',
    'skyphusion_ai_gateway_down',
    'skyphusion_ai_gateway_down_run',
    'skyphusion_ai_insights',
    'skyphusion_ai_member',
    'skyphusion_ai_model_licences',
    'skyphusion_ai_neurons',
    'skyphusion_ai_prompt_last',
    'skyphusion_ai_prompts',
    'skyphusion_ai_search_outcomes',
    'skyphusion_ai_settings',
    // Locks. Each one ends with its job.
    'skyphusion_ai_embed_step_lock',
    'skyphusion_ai_embed_removal_lock',
    'skyphusion_ai_worker_deploy.lock',
    // The values of the hold itself.
    'skyphusion_ai_embed_confirmed_site',
    'skyphusion_ai_embed_copy_clearing',
);
/** The names that are in neither group. */
function hold_names_unsorted($names, $settings)
{
    $known = array_merge($settings, skyphusion_ai_embed_hold_record_options(), array(skyphusion_ai_embed_option_name()));
    $prefixes = array(skyphusion_ai_embed_pending_prefix(), 'skyphusion_ai_embed_sent_', skyphusion_ai_embed_count_prefix());
    return array_values(array_filter($names, static function ($name) use ($known, $prefixes) {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return false;
            }
        }
        // A transient is a cache.
        return !str_starts_with($name, '_transient_') && !in_array($name, $known, true);
    }));
}

$hn_names = array_merge(array_diff($names_written, array_keys($names_by_hand)), ...array_values($names_by_hand));
expect('#453 each option that the plugin writes is a record of the hold or a setting', hold_names_unsorted($hn_names, $hn_settings), array());
expect('#453 the check finds a new option', hold_names_unsorted(array('skyphusion_ai_made_up'), $hn_settings), array('skyphusion_ai_made_up'));

// Post meta. These keys are not records of an entry: alt text and a list of related posts.
$hn_other_meta = array('skyphusion_ai_backfill_alt_key()', '$key', "skyphusion_ai_backfill_decorative_key()", 'skyphusion_ai_related_list_key()');
$hn_meta = array();
foreach ($names_sources as $hn_text) {
    preg_match_all('/\b(?:update|add)_(?:post_meta|metadata|term_meta|user_meta|comment_meta)\(\s*[^,]+,\s*(\$\w+|\w+\(\)|\'[^\']*\')/', $hn_text, $hn_found);
    $hn_meta = array_merge($hn_meta, $hn_found[1]);
}
$hn_meta = array_values(array_unique($hn_meta));
$hn_records = array_values(array_diff($hn_meta, $hn_other_meta));
$hn_keys = array_map(static function ($call) {
    return function_exists(rtrim($call, '()')) ? call_user_func(rtrim($call, '()')) : $call;
}, $hn_records);
expect('#453 each meta key that the plugin writes is a record of the hold or named here', array(array_values(array_diff($hn_keys, skyphusion_ai_embed_copy_meta())), count($hn_keys)), array(array(), count(skyphusion_ai_embed_copy_meta())));
