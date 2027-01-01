<?php
/**
 * Remove the plugin's local options, cron jobs, and database-backed cache.
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Another active copy of the plugin uses all the data of the site and its Worker, so
// this copy then deletes nothing of the site. If not, try once to delete the assistant
// Worker, while the account id is still saved.
$skyphusion_ai_worker_left = array();
if ( ! skyphusion_ai_uninstall_site_in_use() ) {
	// A class or a file that does not load can end the request. The saved token goes then too.
	register_shutdown_function( 'skyphusion_ai_uninstall_late_tokens' );
	// The error handler of WordPress runs before that function, and WP-CLI exits in it.
	// This filter runs in the handler, before the exit. The lowest priority runs first.
	add_filter( 'wp_php_error_message', 'skyphusion_ai_uninstall_error_message', PHP_INT_MIN );
	require_once __DIR__ . '/skyphusion-ai.php';
	skyphusion_ai_uninstall_load_token();
	$skyphusion_ai_worker_left = skyphusion_ai_worker_uninstall();
}

/**
 * Delete the data of this plugin on the current site, without the saved API token.
 *
 * It sends no request and it reads no setting. Post meta stays, as written in the docs.
 *
 * @return void
 */
function skyphusion_ai_uninstall_site() {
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
	delete_option( 'skyphusion_ai_uninstall_load' );
	delete_transient( 'skyphusion_ai_write_next' );
	delete_transient( 'skyphusion_ai_link_linked' );
	delete_transient( 'skyphusion_ai_models' );
	delete_transient( 'skyphusion_ai_embed_store_status' );
	delete_transient( 'skyphusion_ai_assistant_last' );
	delete_transient( 'cfais_lead_calls' );
	skyphusion_ai_uninstall_prefixed_rows();
	skyphusion_ai_uninstall_approval();
	// The address that the hold compares goes last.
	delete_option( 'skyphusion_ai_embed_confirmed_site' );
}

/**
 * Take the approval of this plugin for its own connector out of the saved approvals.
 *
 * The approvals of other plugins, and of this plugin for other connectors, stay.
 *
 * @return void
 */
function skyphusion_ai_uninstall_approval() {
	$own      = __DIR__ . '/skyphusion-ai.php';
	$basename = plugin_basename( $own );
	// Another loaded copy can have the same name in the list. Then the approval is that of the other copy.
	if ( defined( 'SKYPHUSION_AI_FILE' )
		&& wp_normalize_path( SKYPHUSION_AI_FILE ) !== wp_normalize_path( $own )
		&& plugin_basename( SKYPHUSION_AI_FILE ) === $basename ) {
		return;
	}
	$approvals = get_option( 'wpai_connector_approvals', array() );
	if ( ! is_array( $approvals ) || ! isset( $approvals[ $basename ] ) || ! is_array( $approvals[ $basename ] ) || ! array_key_exists( 'skyphusion-ai', $approvals[ $basename ] ) ) {
		return;
	}
	unset( $approvals[ $basename ]['skyphusion-ai'] );
	if ( array() === $approvals[ $basename ] ) {
		unset( $approvals[ $basename ] );
	}
	update_option( 'wpai_connector_approvals', $approvals );
}

/**
 * Let WordPress give the token saved in Settings, then Connectors to the provider.
 *
 * The removal of the Worker needs that token. WordPress gives it to the provider
 * on the init action, which is done before this file runs. This registers the
 * provider and its connector and asks WordPress to do that step again. The plugin
 * does not read the saved option. As on a page load, a key in the environment or
 * in a constant wins over the saved one. Without the Connectors screen (before WordPress
 * 7.0), or if WordPress changes these functions, it does nothing and the delete
 * of the plugin continues.
 *
 * The provider classes load here. If the AI Client on this site does not fit them,
 * PHP ends the request and no catch can stop that (issue #467). So a marker is saved
 * before the load. While it is less than one day old, the next delete does not load
 * the classes, and it can finish. After that day they load again, because the owner can
 * have repaired the site by then (issue #496).
 *
 * @return void
 */
function skyphusion_ai_uninstall_load_token() {
	if ( ! class_exists( 'WP_Connector_Registry' ) || ! function_exists( '_wp_connectors_pass_default_keys_to_ai_client' ) ) {
		return;
	}
	$marked = false;
	try {
		if ( '' !== skyphusion_ai_provider_connector_key() ) {
			return;
		}
		// The saved key can hold the account id, as account-id:token. So a site with a
		// Worker continues when no account id is known here.
		if ( '' === skyphusion_ai_embed_credentials()['account_id'] && array() === skyphusion_ai_worker_saved() && 0 === skyphusion_ai_worker_pending() ) {
			return;
		}
		// Classes that are loaded already cannot end the request.
		if ( ! class_exists( 'Cloudflare_AI_Provider', false ) ) {
			$marked = skyphusion_ai_uninstall_mark_load();
			if ( ! $marked ) {
				return;
			}
		}
		skyphusion_ai_provider_boot();
		skyphusion_ai_provider_register();
		$connectors = WP_Connector_Registry::get_instance();
		if ( null === $connectors ) {
			return;
		}
		if ( ! $connectors->is_registered( 'skyphusion-ai' ) ) {
			$connectors->register(
				'skyphusion-ai',
				array(
					'name'           => 'Skyphusion AI',
					'type'           => 'ai_provider',
					'authentication' => array(
						'method'        => 'api_key',
						'setting_name'  => 'connectors_ai_skyphusion_ai_api_key',
						'constant_name' => 'SKYPHUSION_AI_API_KEY',
						'env_var_name'  => 'SKYPHUSION_AI_API_KEY',
					),
				)
			);
		}
		_wp_connectors_pass_default_keys_to_ai_client();
	} catch ( \Throwable $error ) {
		// The delete of the plugin continues. The Worker stays, as without a token.
		unset( $error );
	} finally {
		// PHP does not come here when the load ended the request.
		if ( $marked ) {
			delete_option( 'skyphusion_ai_uninstall_load' );
		}
	}
}

/**
 * Save the time of this load, so that a load that ends the request is not tried again at once.
 *
 * @return bool False when a try of the last day did not finish, or when the time was not saved.
 */
function skyphusion_ai_uninstall_mark_load() {
	$now  = time();
	$last = get_option( 'skyphusion_ai_uninstall_load', 0 );
	// A value that is not a time, or a time to come, is no marker.
	$last = is_numeric( $last ) ? (int) $last : 0;
	if ( $last <= $now && $now - 86400 < $last ) {
		return false;
	}
	update_option( 'skyphusion_ai_uninstall_load', $now, false );
	return (int) get_option( 'skyphusion_ai_uninstall_load', 0 ) === $now;
}

/**
 * Remove prefixed rows and invalidate any matching transient cache entries.
 *
 * @return void
 */
function skyphusion_ai_uninstall_prefixed_rows() {
	global $wpdb;

	$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API for enumerating these plugin-owned keys.
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'skyphusion_ai_embed_count_' ) . '%',
			$wpdb->esc_like( 'skyphusion_ai_embed_unremoved_' ) . '%',
			$wpdb->esc_like( 'skyphusion_ai_embed_sent_' ) . '%',
			$wpdb->esc_like( '_transient_skyphusion_ai_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_skyphusion_ai_' ) . '%',
			$wpdb->esc_like( '_transient_cfais_lead_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_cfais_lead_' ) . '%'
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
 * Delete the saved API token when the request ends before the normal delete of it.
 *
 * PHP calls this at the end of the request, and the error handler of WordPress can
 * call it before that. PHP can end the request in a step on another site, so it goes
 * back to the first site. A site where another copy of the plugin is active keeps its
 * token. It sends no request and it does not read the token. A second call does
 * nothing, but when an error stopped the first call, the second one tries again.
 *
 * @return void
 */
function skyphusion_ai_uninstall_late_tokens() {
	if ( ! empty( $GLOBALS['skyphusion_ai_uninstall_tokens_done'] ) ) {
		return;
	}
	while ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
		restore_current_blog();
	}
	if ( ! skyphusion_ai_uninstall_site_in_use() ) {
		skyphusion_ai_uninstall_saved_token();
	}
	skyphusion_ai_uninstall_other_sites( 'skyphusion_ai_uninstall_saved_token', microtime( true ) + 20 );
	$GLOBALS['skyphusion_ai_uninstall_tokens_done'] = true;
}

/**
 * Delete the saved API token while WordPress prepares its message about a PHP error.
 *
 * @param string $message The message. It does not change.
 * @return string
 */
function skyphusion_ai_uninstall_error_message( $message ) {
	try {
		skyphusion_ai_uninstall_late_tokens();
	} catch ( \Throwable $error ) {
		// The owner must see the first error and not this one.
		unset( $error );
	}
	return $message;
}

/**
 * Delete the data and the saved API token of this site and, on a network, of
 * the other sites. A site where another copy of the plugin is active keeps all its data.
 *
 * The tokens of the other sites go before their other data, so that the limit
 * of time cuts the settings and not the tokens.
 *
 * @return void
 */
function skyphusion_ai_uninstall_all_sites() {
	$in_use = skyphusion_ai_uninstall_site_in_use();
	if ( ! $in_use ) {
		// The token goes first, so that a failure in the other data cannot keep it.
		skyphusion_ai_uninstall_saved_token();
		skyphusion_ai_uninstall_site();
	}
	$until  = microtime( true ) + 20;
	$tokens = skyphusion_ai_uninstall_other_sites( 'skyphusion_ai_uninstall_other_token', $until );
	$GLOBALS['skyphusion_ai_uninstall_tokens_done'] = true;

	$run = skyphusion_ai_uninstall_other_sites( 'skyphusion_ai_uninstall_site', $until );
	// The limit of time can stop the second run before the first one stopped.
	skyphusion_ai_uninstall_warn_kept( $in_use, max( $tokens['kept'], $run['kept'] ) );
	if ( $run['all'] ) {
		return;
	}
	skyphusion_ai_uninstall_warn(
		sprintf(
			/* translators: %d: number of sites. */
			__( 'Skyphusion AI: uninstall stopped at its limit of 1000 sites or about 20 seconds. Number of other sites that it cleaned: %d. The remaining sites can keep their settings, events and saved API token.', 'skyphusion-ai' ),
			$run['done']
		)
	);
}

/**
 * Say that data stays because another copy of the plugin is active (issue #522).
 *
 * @param bool $here  Whether the site where uninstall runs kept its data.
 * @param int  $other The number of other sites that kept their data.
 * @return void
 */
function skyphusion_ai_uninstall_warn_kept( $here, $other ) {
	if ( $here ) {
		skyphusion_ai_uninstall_warn( __( 'Skyphusion AI: another copy of this plugin is active on this site, so uninstall kept all data of this site. This includes the saved API token, the settings and the Worker. To delete this data, delete the last copy of the plugin too.', 'skyphusion-ai' ) );
	}
	if ( 0 < $other ) {
		skyphusion_ai_uninstall_warn(
			sprintf(
				/* translators: %d: number of sites. */
				__( 'Skyphusion AI: another copy of this plugin is active, or can be active, on other sites. Uninstall kept all data of these sites. Number of these sites: %d. To delete this data, delete the last copy of the plugin too.', 'skyphusion-ai' ),
				$other
			)
		);
	}
}

/**
 * First step on another site: delete its saved token, then note its Worker.
 *
 * @return void
 */
function skyphusion_ai_uninstall_other_token() {
	skyphusion_ai_uninstall_saved_token();
	skyphusion_ai_uninstall_note_worker();
}

/**
 * Keep the saved account id and address of a Worker of another site, for the warning at the end.
 *
 * It reads the Worker record and the flag of an unconfirmed deploy, and saves nothing.
 *
 * @return void
 */
function skyphusion_ai_uninstall_note_worker() {
	$record = get_option( 'skyphusion_ai_worker', array() );
	$record = is_array( $record ) ? $record : array();
	if ( array() === $record && 0 === (int) get_option( 'skyphusion_ai_worker_pending', 0 ) ) {
		return;
	}
	$account = isset( $record['account_id'] ) && is_string( $record['account_id'] ) ? $record['account_id'] : '';
	$address = isset( $record['url'] ) && is_string( $record['url'] ) ? $record['url'] : '';

	// Another loaded copy can be of an older version.
	$GLOBALS['skyphusion_ai_uninstall_workers'][ get_current_blog_id() ] = array(
		'account' => function_exists( 'skyphusion_ai_provider_account_id' ) ? skyphusion_ai_provider_account_id( $account ) : '',
		'address' => function_exists( 'skyphusion_ai_worker_url_shown' ) ? skyphusion_ai_worker_url_shown( $address ) : '',
	);
}

/**
 * Show a warning in WP-CLI. Anywhere else it does nothing, because other text can
 * damage the reply of the Plugins screen.
 *
 * @param string $text Plain text.
 * @return void
 */
function skyphusion_ai_uninstall_warn( $text ) {
	if ( '' !== $text && class_exists( 'WP_CLI', false ) && is_callable( array( 'WP_CLI', 'warning' ) ) ) {
		WP_CLI::warning( $text );
	}
}

/**
 * Warn about each Worker that can still run: that of this site, then those of
 * the other sites of a network, at most 20 of them by name.
 *
 * @param string $own The text for the Worker of this site, or an empty string.
 * @return void
 */
function skyphusion_ai_uninstall_warn_workers( $own ) {
	skyphusion_ai_uninstall_warn( $own );
	$workers = isset( $GLOBALS['skyphusion_ai_uninstall_workers'] ) ? $GLOBALS['skyphusion_ai_uninstall_workers'] : array();
	$saved   = __( 'not saved', 'skyphusion-ai' );
	foreach ( array_slice( $workers, 0, 20, true ) as $site => $worker ) {
		skyphusion_ai_uninstall_warn(
			sprintf(
				/* translators: 1: a site number. 2: the name of the Worker script. 3: a Cloudflare account id. 4: the address of the Worker. */
				__( 'Skyphusion AI: site %1$d of this network had a saved Worker, %2$s. Uninstall sends no request for that site, so the Worker can still be running. Cloudflare account: %3$s. Address: %4$s. Look for it under Workers and Pages in the Cloudflare dashboard. It can serve another site now, so check which site it serves before you delete it.', 'skyphusion-ai' ),
				$site,
				'skyphusion-ai',
				'' === $worker['account'] ? $saved : $worker['account'],
				'' === $worker['address'] ? $saved : $worker['address']
			)
		);
	}
	if ( 20 < count( $workers ) ) {
		skyphusion_ai_uninstall_warn(
			sprintf(
				/* translators: %d: number of sites. */
				__( 'Skyphusion AI: number of other sites of this network that also had a saved Worker: %d. Check Workers and Pages in the Cloudflare dashboard of each account that these sites used.', 'skyphusion-ai' ),
				count( $workers ) - 20
			)
		);
	}
}

/**
 * Do one step on each other site of the network. Without a network it does nothing.
 *
 * It reads at most 1000 sites and stops at the given time. It sends no request.
 * It skips a site where another copy of this plugin is active. When the lists of active
 * plugins do not explain why another copy is loaded, it skips all the other sites.
 *
 * @param callable $step  The step. It runs while that site is the current one.
 * @param float    $until The time to stop, in seconds.
 * @return array{done: int, kept: int, all: bool} The number of sites done, the number of sites
 *                                               skipped for another copy, and false when the limit came first.
 */
function skyphusion_ai_uninstall_other_sites( $step, $until ) {
	$run = array(
		'done' => 0,
		'kept' => 0,
		'all'  => true,
	);
	if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
		return $run;
	}
	// A must-use plugin can load a copy on each site, and it is in no list.
	$loaded = skyphusion_ai_uninstall_loaded_copy();
	if ( '' !== $loaded && ! in_array( $loaded, skyphusion_ai_uninstall_listed_copies(), true ) ) {
		$run['kept'] = max( 0, (int) get_sites( array( 'count' => true ) ) - 1 );
		return $run;
	}
	$here = get_current_blog_id();
	for ( $offset = 0; $offset <= 1000; $offset += 100 ) {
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
			if ( 1000 === $offset || $until <= microtime( true ) ) {
				$run['all'] = false;
				return $run;
			}
			switch_to_blog( (int) $site );
			try {
				if ( array() === skyphusion_ai_uninstall_listed_copies() ) {
					call_user_func( $step );
					++$run['done'];
				} else {
					++$run['kept'];
				}
			} finally {
				restore_current_blog();
			}
		}
		if ( 100 > count( $sites ) ) {
			break;
		}
	}
	return $run;
}

/**
 * Whether another copy of this plugin is active on the site where uninstall runs.
 *
 * That copy is loaded now, or it is in a list of active plugins and not loaded, as with
 * "wp --skip-plugins".
 *
 * @return bool
 */
function skyphusion_ai_uninstall_site_in_use() {
	return '' !== skyphusion_ai_uninstall_loaded_copy() || array() !== skyphusion_ai_uninstall_listed_copies();
}

/**
 * The settings file of another copy of this plugin that is loaded in this request.
 *
 * "wp plugin uninstall --deactivate" runs this file with this copy loaded, and that one
 * does not count. PHP on Windows mixes back slashes and forward slashes, so normalize
 * both paths.
 *
 * @return string Empty when no other copy is loaded.
 */
function skyphusion_ai_uninstall_loaded_copy() {
	if ( ! function_exists( 'skyphusion_ai_settings' ) ) {
		return '';
	}
	$loaded = wp_normalize_path( ( new ReflectionFunction( 'skyphusion_ai_settings' ) )->getFileName() );
	return wp_normalize_path( __DIR__ . '/includes/settings.php' ) === $loaded ? '' : $loaded;
}

/**
 * The settings files of the other copies of this plugin that are active on the current site.
 *
 * This reads only the lists of active plugins: that of the site and that of its network.
 * An entry without a file does not count.
 *
 * @return string[]
 */
function skyphusion_ai_uninstall_listed_copies() {
	$entries = get_option( 'active_plugins', array() );
	$entries = is_array( $entries ) ? $entries : array();
	if ( function_exists( 'is_multisite' ) && is_multisite() ) {
		$details = get_site( get_current_blog_id() );
		$network = get_network_option( $details ? (int) $details->network_id : null, 'active_sitewide_plugins', array() );
		$entries = array_merge( $entries, is_array( $network ) ? array_keys( $network ) : array() );
	}
	$own    = array( WP_UNINSTALL_PLUGIN, plugin_basename( __DIR__ . '/skyphusion-ai.php' ) );
	$copies = array();
	foreach ( array_filter( $entries, 'is_string' ) as $entry ) {
		$entry = wp_normalize_path( $entry );
		if ( str_ends_with( $entry, '/skyphusion-ai.php' ) && ! in_array( $entry, $own, true ) && file_exists( WP_PLUGIN_DIR . '/' . $entry ) ) {
			// PHP gives the real path of a loaded file, and a folder can be a link.
			$file     = WP_PLUGIN_DIR . '/' . dirname( $entry ) . '/includes/settings.php';
			$real     = realpath( $file );
			$copies[] = wp_normalize_path( false === $real ? $file : $real );
		}
	}
	return $copies;
}
skyphusion_ai_uninstall_all_sites();
// Last, so that no warning can stop the delete of the data.
skyphusion_ai_uninstall_warn_workers( array() === $skyphusion_ai_worker_left ? '' : skyphusion_ai_worker_left_text( $skyphusion_ai_worker_left ) );
