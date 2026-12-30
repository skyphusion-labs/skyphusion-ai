<?php
/**
 * Remove the plugin's local options, cron jobs, and database-backed cache.
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Try once to delete the assistant Worker, while the account id is still saved.
// When the plugin is loaded from another folder, another copy of it is active and
// owns the Worker, so this copy leaves it alone. That copy also uses the saved API
// token. "wp plugin uninstall --deactivate" runs this file with this copy loaded.
$skyphusion_ai_only_copy = ! function_exists( 'skyphusion_ai_settings' )
	|| __DIR__ . '/includes/settings.php' === ( new ReflectionFunction( 'skyphusion_ai_settings' ) )->getFileName();
if ( $skyphusion_ai_only_copy ) {
	require_once __DIR__ . '/skyphusion-ai.php';
	skyphusion_ai_worker_uninstall();
}

wp_clear_scheduled_hook( 'skyphusion_ai_backfill_hourly' );
wp_clear_scheduled_hook( 'skyphusion_ai_embed_step_event' );
wp_clear_scheduled_hook( 'skyphusion_ai_embed_removal_event' );
wp_clear_scheduled_hook( 'skyphusion_ai_embed_hidden_event' );

delete_option( 'skyphusion_ai_settings' );
delete_option( 'cloudflare_ai_search_settings' );
delete_option( 'skyphusion_ai_db_version' );
delete_option( 'skyphusion_ai_search_outcomes' );
delete_option( 'skyphusion_ai_neurons' );
delete_option( 'skyphusion_ai_vectorize' );
delete_option( 'skyphusion_ai_embed_note_due' );
delete_option( 'skyphusion_ai_embed_estimate' );
delete_option( 'skyphusion_ai_embed_count' );
delete_option( 'skyphusion_ai_embed_install' );
delete_option( 'skyphusion_ai_embed_pin' );
delete_option( 'skyphusion_ai_embed_cursor' );
delete_option( 'skyphusion_ai_embed_check' );
delete_option( 'skyphusion_ai_embed_update_check' );
delete_option( 'skyphusion_ai_embed_step_lock' );
delete_option( 'skyphusion_ai_embed_removal_lock' );
delete_option( 'skyphusion_ai_embed_schema' );
delete_option( 'skyphusion_ai_embed_schema_pending' );
delete_option( 'skyphusion_ai_embed_site' );
delete_option( 'skyphusion_ai_embed_confirmed_site' );
delete_option( 'skyphusion_ai_embed_copy_clearing' );
delete_option( 'skyphusion_ai_embed_moved_from' );
delete_option( 'skyphusion_ai_embed_copied_indexes' );
delete_option( 'skyphusion_ai_gateway_down' );
delete_option( 'skyphusion_ai_gateway_down_run' );
delete_option( 'skyphusion_ai_insights' );
delete_option( 'skyphusion_ai_assistant' );
delete_option( 'skyphusion_ai_member' );
delete_option( 'skyphusion_ai_worker' );
delete_option( 'skyphusion_ai_worker_pending' );
delete_option( 'skyphusion_ai_worker_deploy.lock' );
delete_option( 'skyphusion_ai_assistant_chats' );
delete_option( 'skyphusion_ai_backfill' );
delete_option( 'skyphusion_ai_prompts' );
delete_option( 'skyphusion_ai_prompt_last' );
delete_option( 'skyphusion_ai_activity' );
delete_option( 'skyphusion_ai_model_licences' );
delete_option( 'skyphusion_ai_embed_removed_at' );
delete_option( 'skyphusion_ai_embed_removal_from' );
delete_transient( 'skyphusion_ai_write_next' );
delete_transient( 'skyphusion_ai_link_linked' );
delete_transient( 'skyphusion_ai_models' );
delete_transient( 'skyphusion_ai_embed_store_status' );
delete_transient( 'skyphusion_ai_assistant_last' );

/**
 * Remove prefixed rows and invalidate any matching transient cache entries.
 *
 * @return void
 */
function skyphusion_ai_uninstall_prefixed_rows() {
	global $wpdb;

	$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API for enumerating these plugin-owned keys.
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'skyphusion_ai_embed_count_' ) . '%',
			$wpdb->esc_like( 'skyphusion_ai_embed_unremoved_' ) . '%',
			$wpdb->esc_like( 'skyphusion_ai_embed_sent_' ) . '%',
			$wpdb->esc_like( '_transient_skyphusion_ai_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_skyphusion_ai_' ) . '%'
		)
	);
	foreach ( (array) $rows as $name ) {
		if ( str_starts_with( $name, '_transient_timeout_' ) ) {
			delete_transient( substr( $name, strlen( '_transient_timeout_' ) ) );
		} elseif ( str_starts_with( $name, '_transient_' ) ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
		delete_option( $name );
	}
}

/**
 * Delete the API token that Settings, then Connectors saved for this plugin.
 *
 * WordPress names the option from the provider id, which is skyphusion-ai. The
 * token of another provider has another name and stays.
 *
 * @return void
 */
function skyphusion_ai_uninstall_saved_token() {
	delete_option( 'connectors_ai_skyphusion_ai_api_key' );
}

/**
 * Remove the prefixed rows and the saved API token of this site and, on a
 * network, of the other sites.
 *
 * It reads at most 1000 sites and stops after about 20 seconds. It sends no
 * request.
 *
 * @param bool $delete_token False when another active copy uses the token.
 * @return void
 */
function skyphusion_ai_uninstall_all_sites( $delete_token ) {
	// The token goes first, so that a failure in the rows cannot keep it.
	if ( $delete_token ) {
		skyphusion_ai_uninstall_saved_token();
	}
	skyphusion_ai_uninstall_prefixed_rows();
	if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
		return;
	}
	$here  = get_current_blog_id();
	$until = microtime( true ) + 20;
	for ( $offset = 0; $offset < 1000; $offset += 100 ) {
		$sites = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $offset,
				'orderby' => 'id',
			)
		);
		foreach ( $sites as $site ) {
			if ( (int) $site === $here ) {
				continue;
			}
			if ( $until <= microtime( true ) ) {
				return;
			}
			switch_to_blog( (int) $site );
			try {
				if ( $delete_token ) {
					skyphusion_ai_uninstall_saved_token();
				}
				skyphusion_ai_uninstall_prefixed_rows();
			} finally {
				restore_current_blog();
			}
		}
		if ( 100 > count( $sites ) ) {
			return;
		}
	}
}
skyphusion_ai_uninstall_all_sites( $skyphusion_ai_only_copy );
