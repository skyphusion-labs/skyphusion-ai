<?php
/**
 * Plugin Name: Skyphusion AI for Cloudflare
 * Plugin URI: https://github.com/skyphusion-labs/skyphusion-ai
 * Description: Workers AI, AI Gateway, and AI Search for WordPress and WooCommerce. Search from Settings, then Skyphusion AI. Set the Workers AI token with CLOUDFLARE_API_KEY, or Settings then Connectors when that screen exists.
 * Version: 0.9.10
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: Conrad Rockenhaus (skyphusion)
 * Author URI: https://skyphusion.org
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: skyphusion-ai
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SKYPHUSION_AI_VERSION', '0.9.10' );
define( 'SKYPHUSION_AI_FILE', __FILE__ );

require_once __DIR__ . '/includes/endpoint.php';
require_once __DIR__ . '/includes/routes.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/admin-screen.php';
require_once __DIR__ . '/includes/defaults.php';
require_once __DIR__ . '/includes/reset.php';
require_once __DIR__ . '/includes/activity.php';
require_once __DIR__ . '/includes/upgrade.php';
require_once __DIR__ . '/includes/stock.php';
require_once __DIR__ . '/includes/search-stock.php';
require_once __DIR__ . '/includes/search-product.php';
require_once __DIR__ . '/includes/search-variation.php';
require_once __DIR__ . '/includes/frontend.php';
require_once __DIR__ . '/includes/cli.php';
require_once __DIR__ . '/includes/provider.php';
require_once __DIR__ . '/includes/nopaid.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/insights.php';
require_once __DIR__ . '/includes/assistant.php';
require_once __DIR__ . '/includes/backfill.php';
require_once __DIR__ . '/includes/translate.php';
require_once __DIR__ . '/includes/links.php';
require_once __DIR__ . '/includes/prompts.php';
require_once __DIR__ . '/includes/member.php';
require_once __DIR__ . '/includes/worker.php';
require_once __DIR__ . '/includes/privacy.php';
require_once __DIR__ . '/includes/agent-tools.php';
require_once __DIR__ . '/includes/search-ability.php';
require_once __DIR__ . '/includes/abilities.php';
require_once __DIR__ . '/includes/llms.php';
require_once __DIR__ . '/includes/deprecated.php';

/**
 * Seed the settings option on first activation when neither key exists.
 */
function skyphusion_ai_activate() {
	if ( get_option( 'skyphusion_ai_settings', null ) === null && get_option( 'cloudflare_ai_search_settings', null ) === null ) {
		add_option( 'skyphusion_ai_settings', skyphusion_ai_defaults() );
	}

	// A delete that did not finish can leave its marker (issue #467).
	delete_option( 'skyphusion_ai_uninstall_load' );

	// Deactivation cleared the event that tries waiting removals.
	skyphusion_ai_embed_removal_ensure();

	$cursor = skyphusion_ai_embed_cursor();
	if ( ! empty( $cursor['active'] ) && skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		if ( 'running' === $cursor['state'] ) {
			skyphusion_ai_embed_schedule( 'step' );
		} elseif ( 'limit' === $cursor['state'] ) {
			skyphusion_ai_embed_schedule( 'limit' );
		}
	}
}
register_activation_hook( __FILE__, 'skyphusion_ai_activate' );

/**
 * Stop local cron jobs until the plugin is active again.
 */
function skyphusion_ai_deactivate() {
	wp_clear_scheduled_hook( 'skyphusion_ai_backfill_hourly' );
	wp_clear_scheduled_hook( skyphusion_ai_embed_step_hook() );
	wp_clear_scheduled_hook( skyphusion_ai_embed_removal_hook() );
	wp_clear_scheduled_hook( skyphusion_ai_embed_hidden_hook() );
}
register_deactivation_hook( __FILE__, 'skyphusion_ai_deactivate' );
