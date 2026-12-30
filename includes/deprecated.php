<?php
/**
 * One-release compatibility shim.
 *
 * Old function names call the renamed functions. Each old name is
 * declared only when no other code declared it first. The lead renderer
 * and the block filter are hooked under the old callback names so
 * an older consumer can still remove them. The old CSS classes stay
 * in the markup the renderers print. skyphusion_ai_settings() reads
 * the old option key when the new key is absent.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'CLOUDFLARE_AI_SEARCH_VERSION' ) && defined( 'SKYPHUSION_AI_VERSION' ) ) {
	define( 'CLOUDFLARE_AI_SEARCH_VERSION', SKYPHUSION_AI_VERSION );
}
if ( ! defined( 'CLOUDFLARE_AI_SEARCH_FILE' ) && defined( 'SKYPHUSION_AI_FILE' ) ) {
	define( 'CLOUDFLARE_AI_SEARCH_FILE', SKYPHUSION_AI_FILE );
}
if ( ! defined( 'CLOUDFLARE_AI_SEARCH_SNIPPET' ) && defined( 'SKYPHUSION_AI_SNIPPET' ) ) {
	define( 'CLOUDFLARE_AI_SEARCH_SNIPPET', SKYPHUSION_AI_SNIPPET );
}

$skyphusion_ai_own_render_lead = false;
$skyphusion_ai_own_lead_block  = false;

if ( ! function_exists( 'cloudflare_ai_search_action_links' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_action_links().
	 *
	 * @param mixed $links Passed through.
	 * @return mixed Result of skyphusion_ai_action_links().
	 */
	function cloudflare_ai_search_action_links( $links ) {
		return skyphusion_ai_action_links( $links );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_activate' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_activate().
	 *
	 * @return mixed Result of skyphusion_ai_activate().
	 */
	function cloudflare_ai_search_activate() {
		return skyphusion_ai_activate();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_add_menu' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_add_menu().
	 *
	 * @return mixed Result of skyphusion_ai_add_menu().
	 */
	function cloudflare_ai_search_add_menu() {
		return skyphusion_ai_add_menu();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_admin_assets' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_admin_assets().
	 *
	 * @param mixed $hook Passed through.
	 * @return mixed Result of skyphusion_ai_admin_assets().
	 */
	function cloudflare_ai_search_admin_assets( $hook ) {
		return skyphusion_ai_admin_assets( $hook );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_admin_notice' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_admin_notice().
	 *
	 * @return mixed Result of skyphusion_ai_admin_notice().
	 */
	function cloudflare_ai_search_admin_notice() {
		return skyphusion_ai_admin_notice();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_choice_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_choice_text().
	 *
	 * @param mixed $decoded Passed through.
	 * @return mixed Result of skyphusion_ai_choice_text().
	 */
	function cloudflare_ai_search_choice_text( $decoded ) {
		return skyphusion_ai_choice_text( $decoded );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_cli_accent_color' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_cli_accent_color().
	 *
	 * @param mixed $assoc Passed through.
	 * @param mixed $argv Passed through.
	 * @return mixed Result of skyphusion_ai_cli_accent_color().
	 */
	function cloudflare_ai_search_cli_accent_color( $assoc, $argv ) {
		return skyphusion_ai_cli_accent_color( $assoc, $argv );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_cli_truthy' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_cli_truthy().
	 *
	 * @param mixed $value Passed through.
	 * @return mixed Result of skyphusion_ai_cli_truthy().
	 */
	function cloudflare_ai_search_cli_truthy( $value ) {
		return skyphusion_ai_cli_truthy( $value );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_component' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_component().
	 *
	 * @param mixed $tag Passed through.
	 * @param mixed $settings Passed through.
	 * @return mixed Result of skyphusion_ai_component().
	 */
	function cloudflare_ai_search_component( $tag, $settings ) {
		return skyphusion_ai_component( $tag, $settings );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_defaults' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_defaults().
	 *
	 * @return mixed Result of skyphusion_ai_defaults().
	 */
	function cloudflare_ai_search_defaults() {
		return skyphusion_ai_defaults();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_enqueue' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_enqueue().
	 *
	 * @return mixed Result of skyphusion_ai_enqueue().
	 */
	function cloudflare_ai_search_enqueue() {
		return skyphusion_ai_enqueue();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_account_id' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_account_id().
	 *
	 * @return mixed Result of skyphusion_ai_field_account_id().
	 */
	function cloudflare_ai_search_field_account_id() {
		return skyphusion_ai_field_account_id();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_chat' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_chat().
	 *
	 * @return mixed Result of skyphusion_ai_field_chat().
	 */
	function cloudflare_ai_search_field_chat() {
		return skyphusion_ai_field_chat();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_color' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_color().
	 *
	 * @return mixed Result of skyphusion_ai_field_color().
	 */
	function cloudflare_ai_search_field_color() {
		return skyphusion_ai_field_color();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_endpoint' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_endpoint().
	 *
	 * @return mixed Result of skyphusion_ai_field_endpoint().
	 */
	function cloudflare_ai_search_field_endpoint() {
		return skyphusion_ai_field_endpoint();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_gateway_id' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_gateway_id().
	 *
	 * @return mixed Result of skyphusion_ai_field_gateway_id().
	 */
	function cloudflare_ai_search_field_gateway_id() {
		return skyphusion_ai_field_gateway_id();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_hide_branding' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_hide_branding().
	 *
	 * @return mixed Result of skyphusion_ai_field_hide_branding().
	 */
	function cloudflare_ai_search_field_hide_branding() {
		return skyphusion_ai_field_hide_branding();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_hide_checkout' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_hide_checkout().
	 *
	 * @return mixed Result of skyphusion_ai_field_hide_checkout().
	 */
	function cloudflare_ai_search_field_hide_checkout() {
		return skyphusion_ai_field_hide_checkout();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_lead_search' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_lead_search().
	 *
	 * @return mixed Result of skyphusion_ai_field_lead_search().
	 */
	function cloudflare_ai_search_field_lead_search() {
		return skyphusion_ai_field_lead_search();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_max_results' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_max_results().
	 *
	 * @return mixed Result of skyphusion_ai_field_max_results().
	 */
	function cloudflare_ai_search_field_max_results() {
		return skyphusion_ai_field_max_results();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_modal' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_modal().
	 *
	 * @return mixed Result of skyphusion_ai_field_modal().
	 */
	function cloudflare_ai_search_field_modal() {
		return skyphusion_ai_field_modal();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_placeholder' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_placeholder().
	 *
	 * @return mixed Result of skyphusion_ai_field_placeholder().
	 */
	function cloudflare_ai_search_field_placeholder() {
		return skyphusion_ai_field_placeholder();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_placement' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_placement().
	 *
	 * @return mixed Result of skyphusion_ai_field_placement().
	 */
	function cloudflare_ai_search_field_placement() {
		return skyphusion_ai_field_placement();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_search_bar' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_search_bar().
	 *
	 * @return mixed Result of skyphusion_ai_field_search_bar().
	 */
	function cloudflare_ai_search_field_search_bar() {
		return skyphusion_ai_field_search_bar();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_field_theme' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_field_theme().
	 *
	 * @return mixed Result of skyphusion_ai_field_theme().
	 */
	function cloudflare_ai_search_field_theme() {
		return skyphusion_ai_field_theme();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_handle_test' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_handle_test().
	 *
	 * @return mixed Result of skyphusion_ai_handle_test().
	 */
	function cloudflare_ai_search_handle_test() {
		return skyphusion_ai_handle_test();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_answer' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_answer().
	 *
	 * @param mixed $question Passed through.
	 * @return mixed Result of skyphusion_ai_lead_answer().
	 */
	function cloudflare_ai_search_lead_answer( $question ) {
		return skyphusion_ai_lead_answer( $question );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_block' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_block().
	 *
	 * @param mixed $html Passed through.
	 * @param mixed $block Passed through.
	 * @return mixed Result of skyphusion_ai_lead_block().
	 */
	function cloudflare_ai_search_lead_block( $html, $block ) {
		return skyphusion_ai_lead_block( $html, $block );
	}
	$skyphusion_ai_own_lead_block = true;
}

if ( ! function_exists( 'cloudflare_ai_search_lead_cache_key' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_cache_key().
	 *
	 * @param mixed $question Passed through.
	 * @return mixed Result of skyphusion_ai_lead_cache_key().
	 */
	function cloudflare_ai_search_lead_cache_key( $question ) {
		return skyphusion_ai_lead_cache_key( $question );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_cache_ttl' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_cache_ttl().
	 *
	 * @return mixed Result of skyphusion_ai_lead_cache_ttl().
	 */
	function cloudflare_ai_search_lead_cache_ttl() {
		return skyphusion_ai_lead_cache_ttl();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_ceiling' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_ceiling().
	 *
	 * @return mixed Result of skyphusion_ai_lead_ceiling().
	 */
	function cloudflare_ai_search_lead_ceiling() {
		return skyphusion_ai_lead_ceiling();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_max_length' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_max_length().
	 *
	 * @return mixed Result of skyphusion_ai_lead_max_length().
	 */
	function cloudflare_ai_search_lead_max_length() {
		return skyphusion_ai_lead_max_length();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_normalise' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_normalise().
	 *
	 * @param mixed $question Passed through.
	 * @return mixed Result of skyphusion_ai_lead_normalise().
	 */
	function cloudflare_ai_search_lead_normalise( $question ) {
		return skyphusion_ai_lead_normalise( $question );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_take_slot' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_take_slot().
	 *
	 * @return mixed Result of skyphusion_ai_lead_take_slot().
	 */
	function cloudflare_ai_search_lead_take_slot() {
		return skyphusion_ai_lead_take_slot();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_lead_too_long' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_lead_too_long().
	 *
	 * @param mixed $question Passed through.
	 * @return mixed Result of skyphusion_ai_lead_too_long().
	 */
	function cloudflare_ai_search_lead_too_long( $question ) {
		return skyphusion_ai_lead_too_long( $question );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_normalize_endpoint' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_normalize_endpoint().
	 *
	 * @param mixed $url Passed through.
	 * @return mixed Result of skyphusion_ai_normalize_endpoint().
	 */
	function cloudflare_ai_search_normalize_endpoint( $url ) {
		return skyphusion_ai_normalize_endpoint( $url );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_part_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_part_text().
	 *
	 * @param mixed $content Passed through.
	 * @return mixed Result of skyphusion_ai_part_text().
	 */
	function cloudflare_ai_search_part_text( $content ) {
		return skyphusion_ai_part_text( $content );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_print_stock' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_print_stock().
	 *
	 * @return mixed Result of skyphusion_ai_print_stock().
	 */
	function cloudflare_ai_search_print_stock() {
		return skyphusion_ai_print_stock();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_query' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_query().
	 *
	 * @param mixed $question Passed through.
	 * @return mixed Result of skyphusion_ai_query().
	 */
	function cloudflare_ai_search_query( $question ) {
		return skyphusion_ai_query( $question );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_quiet_page' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_quiet_page().
	 *
	 * @return mixed Result of skyphusion_ai_quiet_page().
	 */
	function cloudflare_ai_search_quiet_page() {
		return skyphusion_ai_quiet_page();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_read_answer' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_read_answer().
	 *
	 * @param mixed $decoded Passed through.
	 * @return mixed Result of skyphusion_ai_read_answer().
	 */
	function cloudflare_ai_search_read_answer( $decoded ) {
		return skyphusion_ai_read_answer( $decoded );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_ready' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_ready().
	 *
	 * @return mixed Result of skyphusion_ai_ready().
	 */
	function cloudflare_ai_search_ready() {
		return skyphusion_ai_ready();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_register_settings' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_register_settings().
	 *
	 * @return mixed Result of skyphusion_ai_register_settings().
	 */
	function cloudflare_ai_search_register_settings() {
		return skyphusion_ai_register_settings();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_reject' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_reject().
	 *
	 * @param mixed $code Passed through.
	 * @param mixed $message Passed through.
	 * @return mixed Result of skyphusion_ai_reject().
	 */
	function cloudflare_ai_search_reject( $code, $message ) {
		return skyphusion_ai_reject( $code, $message );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_render_bar' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_render_bar().
	 *
	 * @return mixed Result of skyphusion_ai_render_bar().
	 */
	function cloudflare_ai_search_render_bar() {
		return skyphusion_ai_render_bar();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_render_footer' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_render_footer().
	 *
	 * @return mixed Result of skyphusion_ai_render_footer().
	 */
	function cloudflare_ai_search_render_footer() {
		return skyphusion_ai_render_footer();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_render_lead' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_render_lead().
	 *
	 * @param mixed $query Passed through.
	 * @param mixed $from_block Passed through.
	 * @return mixed Result of skyphusion_ai_render_lead().
	 */
	function cloudflare_ai_search_render_lead( $query = null, $from_block = false ) {
		return skyphusion_ai_render_lead( $query, $from_block );
	}
	$skyphusion_ai_own_render_lead = true;
}

if ( ! function_exists( 'cloudflare_ai_search_render_page' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_render_page().
	 *
	 * @return mixed Result of skyphusion_ai_render_page().
	 */
	function cloudflare_ai_search_render_page() {
		return skyphusion_ai_render_page();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_render_product_links' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_render_product_links().
	 *
	 * @return mixed Result of skyphusion_ai_render_product_links().
	 */
	function cloudflare_ai_search_render_product_links() {
		return skyphusion_ai_render_product_links();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_row_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_row_text().
	 *
	 * @param mixed $row Passed through.
	 * @return mixed Result of skyphusion_ai_row_text().
	 */
	function cloudflare_ai_search_row_text( $row ) {
		return skyphusion_ai_row_text( $row );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_sanitize' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_sanitize().
	 *
	 * @param mixed $input Passed through.
	 * @return mixed Result of skyphusion_ai_sanitize().
	 */
	function cloudflare_ai_search_sanitize( $input ) {
		return skyphusion_ai_sanitize( $input );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_script_tag' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_script_tag().
	 *
	 * @param mixed $tag Passed through.
	 * @param mixed $handle Passed through.
	 * @param mixed $src Passed through.
	 * @return mixed Result of skyphusion_ai_script_tag().
	 */
	function cloudflare_ai_search_script_tag( $tag, $handle, $src ) {
		return skyphusion_ai_script_tag( $tag, $handle, $src );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_section_appearance' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_section_appearance().
	 *
	 * @return mixed Result of skyphusion_ai_section_appearance().
	 */
	function cloudflare_ai_search_section_appearance() {
		return skyphusion_ai_section_appearance();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_section_connection' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_section_connection().
	 *
	 * @return mixed Result of skyphusion_ai_section_connection().
	 */
	function cloudflare_ai_search_section_connection() {
		return skyphusion_ai_section_connection();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_section_display' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_section_display().
	 *
	 * @return mixed Result of skyphusion_ai_section_display().
	 */
	function cloudflare_ai_search_section_display() {
		return skyphusion_ai_section_display();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_section_workers' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_section_workers().
	 *
	 * @return mixed Result of skyphusion_ai_section_workers().
	 */
	function cloudflare_ai_search_section_workers() {
		return skyphusion_ai_section_workers();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_settings' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_settings().
	 *
	 * @return mixed Result of skyphusion_ai_settings().
	 */
	function cloudflare_ai_search_settings() {
		return skyphusion_ai_settings();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_shortcode' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_shortcode().
	 *
	 * @return mixed Result of skyphusion_ai_shortcode().
	 */
	function cloudflare_ai_search_shortcode() {
		return skyphusion_ai_shortcode();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_snippet_allowed_html' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_snippet_allowed_html().
	 *
	 * @return mixed Result of skyphusion_ai_snippet_allowed_html().
	 */
	function cloudflare_ai_search_snippet_allowed_html() {
		return skyphusion_ai_snippet_allowed_html();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_snippet_src' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_snippet_src().
	 *
	 * @param mixed $url Passed through.
	 * @return mixed Result of skyphusion_ai_snippet_src().
	 */
	function cloudflare_ai_search_snippet_src( $url ) {
		return skyphusion_ai_snippet_src( $url );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_allowed_html' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_allowed_html().
	 *
	 * @return mixed Result of skyphusion_ai_stock_allowed_html().
	 */
	function cloudflare_ai_search_stock_allowed_html() {
		return skyphusion_ai_stock_allowed_html();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_attribute_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_attribute_text().
	 *
	 * @param mixed $product Passed through.
	 * @return mixed Result of skyphusion_ai_stock_attribute_text().
	 */
	function cloudflare_ai_search_stock_attribute_text( $product ) {
		return skyphusion_ai_stock_attribute_text( $product );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_block' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_block().
	 *
	 * @param mixed $html Passed through.
	 * @param mixed $block Passed through.
	 * @return mixed Result of skyphusion_ai_stock_block().
	 */
	function cloudflare_ai_search_stock_block( $html, $block ) {
		return skyphusion_ai_stock_block( $html, $block );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_escape' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_escape().
	 *
	 * @param mixed $value Passed through.
	 * @return mixed Result of skyphusion_ai_stock_escape().
	 */
	function cloudflare_ai_search_stock_escape( $value ) {
		return skyphusion_ai_stock_escape( $value );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_grouped_rows' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_grouped_rows().
	 *
	 * @param mixed $product Passed through.
	 * @return mixed Result of skyphusion_ai_stock_grouped_rows().
	 */
	function cloudflare_ai_search_stock_grouped_rows( $product ) {
		return skyphusion_ai_stock_grouped_rows( $product );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_html' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_html().
	 *
	 * @param mixed $rows Passed through.
	 * @return mixed Result of skyphusion_ai_stock_html().
	 */
	function cloudflare_ai_search_stock_html( $rows ) {
		return skyphusion_ai_stock_html( $rows );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_labels' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_labels().
	 *
	 * @return mixed Result of skyphusion_ai_stock_labels().
	 */
	function cloudflare_ai_search_stock_labels() {
		return skyphusion_ai_stock_labels();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_line' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_line().
	 *
	 * @param mixed $row Passed through.
	 * @param mixed $labels Passed through.
	 * @return mixed Result of skyphusion_ai_stock_line().
	 */
	function cloudflare_ai_search_stock_line( $row, $labels = null ) {
		return skyphusion_ai_stock_line( $row, $labels );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_markup' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_markup().
	 *
	 * @return mixed Result of skyphusion_ai_stock_markup().
	 */
	function cloudflare_ai_search_stock_markup() {
		return skyphusion_ai_stock_markup();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_max_variations' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_max_variations().
	 *
	 * @return mixed Result of skyphusion_ai_stock_max_variations().
	 */
	function cloudflare_ai_search_stock_max_variations() {
		return skyphusion_ai_stock_max_variations();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_plain' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_plain().
	 *
	 * @param mixed $value Passed through.
	 * @return mixed Result of skyphusion_ai_stock_plain().
	 */
	function cloudflare_ai_search_stock_plain( $value ) {
		return skyphusion_ai_stock_plain( $value );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_price_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_price_text().
	 *
	 * @param mixed $product Passed through.
	 * @return mixed Result of skyphusion_ai_stock_price_text().
	 */
	function cloudflare_ai_search_stock_price_text( $product ) {
		return skyphusion_ai_stock_price_text( $product );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_quantity' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_quantity().
	 *
	 * @param mixed $product Passed through.
	 * @param mixed $managing Passed through.
	 * @return mixed Result of skyphusion_ai_stock_quantity().
	 */
	function cloudflare_ai_search_stock_quantity( $product, $managing ) {
		return skyphusion_ai_stock_quantity( $product, $managing );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_quantity_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_quantity_text().
	 *
	 * @param mixed $quantity Passed through.
	 * @return mixed Result of skyphusion_ai_stock_quantity_text().
	 */
	function cloudflare_ai_search_stock_quantity_text( $quantity ) {
		return skyphusion_ai_stock_quantity_text( $quantity );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_row_from_product' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_row_from_product().
	 *
	 * @param mixed $product Passed through.
	 * @param mixed $include_attributes Passed through.
	 * @return mixed Result of skyphusion_ai_stock_row_from_product().
	 */
	function cloudflare_ai_search_stock_row_from_product( $product, $include_attributes ) {
		return skyphusion_ai_stock_row_from_product( $product, $include_attributes );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_rows' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_rows().
	 *
	 * @return mixed Result of skyphusion_ai_stock_rows().
	 */
	function cloudflare_ai_search_stock_rows() {
		return skyphusion_ai_stock_rows();
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_sentence' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_sentence().
	 *
	 * @param mixed $text Passed through.
	 * @return mixed Result of skyphusion_ai_stock_sentence().
	 */
	function cloudflare_ai_search_stock_sentence( $text ) {
		return skyphusion_ai_stock_sentence( $text );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_stock_variation_rows' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_stock_variation_rows().
	 *
	 * @param mixed $product Passed through.
	 * @return mixed Result of skyphusion_ai_stock_variation_rows().
	 */
	function cloudflare_ai_search_stock_variation_rows( $product ) {
		return skyphusion_ai_stock_variation_rows( $product );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_token_source' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_token_source().
	 *
	 * @param mixed $env Passed through.
	 * @param mixed $constant Passed through.
	 * @param mixed $stored Passed through.
	 * @return mixed Result of skyphusion_ai_token_source().
	 */
	function cloudflare_ai_search_token_source( $env, $constant, $stored ) {
		return skyphusion_ai_token_source( $env, $constant, $stored );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_token_source_notice' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_token_source_notice().
	 *
	 * @param mixed $key Passed through.
	 * @return mixed Result of skyphusion_ai_token_source_notice().
	 */
	function cloudflare_ai_search_token_source_notice( $key ) {
		return skyphusion_ai_token_source_notice( $key );
	}
}

if ( ! function_exists( 'cloudflare_ai_search_token_source_now' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_token_source_now().
	 *
	 * @return mixed Result of skyphusion_ai_token_source_now().
	 */
	function cloudflare_ai_search_token_source_now() {
		return skyphusion_ai_token_source_now();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_account_from_settings' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_account_from_settings().
	 *
	 * @return mixed Result of skyphusion_ai_provider_account_from_settings().
	 */
	function cloudflare_ai_provider_account_from_settings() {
		return skyphusion_ai_provider_account_from_settings();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_account_id' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_account_id().
	 *
	 * @param mixed $value Passed through.
	 * @return mixed Result of skyphusion_ai_provider_account_id().
	 */
	function cloudflare_ai_provider_account_id( $value ) {
		return skyphusion_ai_provider_account_id( $value );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_audio_data_uri' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_audio_data_uri().
	 *
	 * @param mixed $content_type Passed through.
	 * @param mixed $body         Passed through.
	 * @param mixed $decoded      Passed through.
	 * @return mixed Result of skyphusion_ai_provider_audio_data_uri().
	 */
	function cloudflare_ai_provider_audio_data_uri( $content_type, $body, $decoded ) {
		return skyphusion_ai_provider_audio_data_uri( $content_type, $body, $decoded );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_boot' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_boot().
	 *
	 * @return void
	 */
	function cloudflare_ai_provider_boot() {
		skyphusion_ai_provider_boot();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_catalog' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_catalog().
	 *
	 * @return mixed Result of skyphusion_ai_provider_catalog().
	 */
	function cloudflare_ai_provider_catalog() {
		return skyphusion_ai_provider_catalog();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_catalog_entry' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_catalog_entry().
	 *
	 * @param mixed $model_id Passed through.
	 * @return mixed Result of skyphusion_ai_provider_catalog_entry().
	 */
	function cloudflare_ai_provider_catalog_entry( $model_id ) {
		return skyphusion_ai_provider_catalog_entry( $model_id );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_chat_body' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_chat_body().
	 *
	 * @param mixed $spec Passed through.
	 * @return mixed Result of skyphusion_ai_provider_chat_body().
	 */
	function cloudflare_ai_provider_chat_body( $spec ) {
		return skyphusion_ai_provider_chat_body( $spec );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_chat_url' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_chat_url().
	 *
	 * @param mixed $account_id Passed through.
	 * @param mixed $gateway_id Passed through.
	 * @return mixed Result of skyphusion_ai_provider_chat_url().
	 */
	function cloudflare_ai_provider_chat_url( $account_id, $gateway_id ) {
		return skyphusion_ai_provider_chat_url( $account_id, $gateway_id );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_connector_key' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_connector_key().
	 *
	 * @return mixed Result of skyphusion_ai_provider_connector_key().
	 */
	function cloudflare_ai_provider_connector_key() {
		return skyphusion_ai_provider_connector_key();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_credentials' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_credentials().
	 *
	 * @param mixed $api_key             Passed through.
	 * @param mixed $account_id          Passed through.
	 * @param mixed $fallback_account_id Passed through.
	 * @return mixed Result of skyphusion_ai_provider_credentials().
	 */
	function cloudflare_ai_provider_credentials( $api_key, $account_id, $fallback_account_id = '' ) {
		return skyphusion_ai_provider_credentials( $api_key, $account_id, $fallback_account_id );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_embeddings' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_embeddings().
	 *
	 * @param mixed $texts Passed through.
	 * @return mixed Result of skyphusion_ai_provider_embeddings().
	 */
	function cloudflare_ai_provider_embeddings( $texts ) {
		return skyphusion_ai_provider_embeddings( $texts );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_embeddings_body' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_embeddings_body().
	 *
	 * @param mixed $texts Passed through.
	 * @return mixed Result of skyphusion_ai_provider_embeddings_body().
	 */
	function cloudflare_ai_provider_embeddings_body( $texts ) {
		return skyphusion_ai_provider_embeddings_body( $texts );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_embeddings_model' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_embeddings_model().
	 *
	 * @return mixed Result of skyphusion_ai_provider_embeddings_model().
	 */
	function cloudflare_ai_provider_embeddings_model() {
		return skyphusion_ai_provider_embeddings_model();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_error_message' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_error_message().
	 *
	 * @param mixed $status  Passed through.
	 * @param mixed $decoded Passed through.
	 * @return mixed Result of skyphusion_ai_provider_error_message().
	 */
	function cloudflare_ai_provider_error_message( $status, $decoded ) {
		return skyphusion_ai_provider_error_message( $status, $decoded );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_fallback_account_id' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_fallback_account_id().
	 *
	 * @return mixed Result of skyphusion_ai_provider_fallback_account_id().
	 */
	function cloudflare_ai_provider_fallback_account_id() {
		return skyphusion_ai_provider_fallback_account_id();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_gateway_from_settings' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_gateway_from_settings().
	 *
	 * @return mixed Result of skyphusion_ai_provider_gateway_from_settings().
	 */
	function cloudflare_ai_provider_gateway_from_settings() {
		return skyphusion_ai_provider_gateway_from_settings();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_gateway_id' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_gateway_id().
	 *
	 * @param mixed $value Passed through.
	 * @return mixed Result of skyphusion_ai_provider_gateway_id().
	 */
	function cloudflare_ai_provider_gateway_id( $value ) {
		return skyphusion_ai_provider_gateway_id( $value );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_links' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_links().
	 *
	 * @param mixed $account_id Passed through.
	 * @return mixed Result of skyphusion_ai_provider_links().
	 */
	function cloudflare_ai_provider_links( $account_id ) {
		return skyphusion_ai_provider_links( $account_id );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_model_id' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_model_id().
	 *
	 * @param mixed $value Passed through.
	 * @return mixed Result of skyphusion_ai_provider_model_id().
	 */
	function cloudflare_ai_provider_model_id( $value ) {
		return skyphusion_ai_provider_model_id( $value );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_model_metadata' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_model_metadata().
	 *
	 * @param mixed $entry Passed through.
	 * @return mixed Result of skyphusion_ai_provider_model_metadata().
	 */
	function cloudflare_ai_provider_model_metadata( $entry ) {
		return skyphusion_ai_provider_model_metadata( $entry );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_post' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_post().
	 *
	 * The same two addresses are accepted. Any other returns a WP_Error.
	 *
	 * @param mixed $model   Passed through.
	 * @param mixed $url     Passed through.
	 * @param mixed $payload Passed through.
	 * @return mixed Result of skyphusion_ai_provider_post().
	 */
	function cloudflare_ai_provider_post( $model, $url, $payload ) {
		return skyphusion_ai_provider_post( $model, $url, $payload );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_prompt_messages' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_prompt_messages().
	 *
	 * @param mixed $prompt Passed through.
	 * @return mixed Result of skyphusion_ai_provider_prompt_messages().
	 */
	function cloudflare_ai_provider_prompt_messages( $prompt ) {
		return skyphusion_ai_provider_prompt_messages( $prompt );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_prompt_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_prompt_text().
	 *
	 * @param mixed $prompt Passed through.
	 * @return mixed Result of skyphusion_ai_provider_prompt_text().
	 */
	function cloudflare_ai_provider_prompt_text( $prompt ) {
		return skyphusion_ai_provider_prompt_text( $prompt );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_read_embeddings' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_read_embeddings().
	 *
	 * @param mixed $decoded Passed through.
	 * @return mixed Result of skyphusion_ai_provider_read_embeddings().
	 */
	function cloudflare_ai_provider_read_embeddings( $decoded ) {
		return skyphusion_ai_provider_read_embeddings( $decoded );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_read_image' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_read_image().
	 *
	 * @param mixed $decoded Passed through.
	 * @return mixed Result of skyphusion_ai_provider_read_image().
	 */
	function cloudflare_ai_provider_read_image( $decoded ) {
		return skyphusion_ai_provider_read_image( $decoded );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_read_text' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_read_text().
	 *
	 * @param mixed $decoded Passed through.
	 * @return mixed Result of skyphusion_ai_provider_read_text().
	 */
	function cloudflare_ai_provider_read_text( $decoded ) {
		return skyphusion_ai_provider_read_text( $decoded );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_register' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_register().
	 *
	 * @return void
	 */
	function cloudflare_ai_provider_register() {
		skyphusion_ai_provider_register();
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_request_account' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_request_account().
	 *
	 * @param mixed $model Passed through.
	 * @return mixed Result of skyphusion_ai_provider_request_account().
	 */
	function cloudflare_ai_provider_request_account( $model ) {
		return skyphusion_ai_provider_request_account( $model );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_resolve_credentials' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_resolve_credentials().
	 *
	 * @param mixed $api_key    Passed through.
	 * @param mixed $account_id Passed through.
	 * @return mixed Result of skyphusion_ai_provider_resolve_credentials().
	 */
	function cloudflare_ai_provider_resolve_credentials( $api_key, $account_id ) {
		return skyphusion_ai_provider_resolve_credentials( $api_key, $account_id );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_run_url' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_run_url().
	 *
	 * A call built from this address alone does not use the gateway.
	 *
	 * @param mixed $account_id Passed through.
	 * @param mixed $gateway_id Passed through.
	 * @param mixed $model      Passed through.
	 * @return mixed Result of skyphusion_ai_provider_run_url().
	 */
	function cloudflare_ai_provider_run_url( $account_id, $gateway_id, $model ) {
		return skyphusion_ai_provider_run_url( $account_id, $gateway_id, $model );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_speech_body' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_speech_body().
	 *
	 * @param mixed $text  Passed through.
	 * @param mixed $voice Passed through.
	 * @return mixed Result of skyphusion_ai_provider_speech_body().
	 */
	function cloudflare_ai_provider_speech_body( $text, $voice ) {
		return skyphusion_ai_provider_speech_body( $text, $voice );
	}
}

if ( ! function_exists( 'cloudflare_ai_provider_tool_content' ) ) {
	/**
	 * Compatibility wrapper for skyphusion_ai_provider_tool_content().
	 *
	 * @param mixed $content Passed through.
	 * @return mixed Result of skyphusion_ai_provider_tool_content().
	 */
	function cloudflare_ai_provider_tool_content( $content ) {
		return skyphusion_ai_provider_tool_content( $content );
	}
}

/*
 * Register the lead renderer and the block filter under the old
 * callback names. The new names are registered by frontend.php and
 * removed here, in the same load, before plugins_loaded. An older
 * consumer removes the old names. If both stayed hooked, the answer
 * would render twice.
 *
 * This runs only for a wrapper that this file declared. When another
 * plugin owns the old name, the new name stays hooked and the other
 * function is not hooked.
 */
if ( $skyphusion_ai_own_render_lead ) {
	remove_action( 'woocommerce_before_shop_loop', 'skyphusion_ai_render_lead', 5 );
	remove_action( 'loop_start', 'skyphusion_ai_render_lead', 5 );
	add_action( 'woocommerce_before_shop_loop', 'cloudflare_ai_search_render_lead', 5 );
	add_action( 'loop_start', 'cloudflare_ai_search_render_lead', 5 );
}
if ( $skyphusion_ai_own_lead_block ) {
	remove_filter( 'render_block', 'skyphusion_ai_lead_block', 10 );
	add_filter( 'render_block', 'cloudflare_ai_search_lead_block', 10, 2 );
}
