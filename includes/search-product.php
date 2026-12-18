<?php
/**
 * Exact SKU matches in the public WooCommerce search results.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Look up a visible, purchasable product or variation by its complete SKU.
 *
 * @param string $sku Search text.
 * @return array{id: int, attributes: array<string, string>}|null
 */
function skyphusion_ai_product_by_sku( $sku ) {
	if ( '' === $sku || 100 < strlen( $sku ) || ! function_exists( 'wc_get_product_id_by_sku' ) ) {
		return null;
	}
	$id = wc_get_product_id_by_sku( $sku );
	if ( ! $id ) {
		return null;
	}
	$product = wc_get_product( $id );
	if ( ! $product || 0 !== strcasecmp( $sku, $product->get_sku() ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
		return null;
	}

	$attributes = array();
	if ( $product->is_type( 'variation' ) ) {
		if ( ! $product->variation_is_visible() ) {
			return null;
		}
		$attributes = array_filter(
			(array) $product->get_variation_attributes(),
			static function ( $value ) {
				return '' !== (string) $value;
			}
		);
		$product    = wc_get_product( $product->get_parent_id() );
	}
	if ( ! $product || 'publish' !== $product->get_status() || ! $product->is_visible() || '' !== get_post_field( 'post_password', $product->get_id() ) ) {
		return null;
	}

	return array(
		'id'         => $product->get_id(),
		'attributes' => $attributes,
	);
}

/**
 * Use the exact match in the main WooCommerce search.
 *
 * @param string   $search The native search SQL.
 * @param WP_Query $query  Current query.
 * @return string
 */
function skyphusion_ai_product_sku_search( $search, $query ) {
	if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() || 'product' !== $query->get( 'post_type' ) ) {
		return $search;
	}
	$settings = skyphusion_ai_settings();
	if ( '' === $settings['endpoint'] ) {
		return $search;
	}

	$match = skyphusion_ai_product_by_sku( trim( (string) $query->get( 's' ) ) );
	if ( null === $match ) {
		return $search;
	}

	global $wpdb;
	$query->set( 'skyphusion_ai_sku_match', $match );
	return $wpdb->prepare( " AND {$wpdb->posts}.ID = %d", $match['id'] );
}
add_filter( 'posts_search', 'skyphusion_ai_product_sku_search', 10, 2 );

/**
 * Select the matching variation when a shopper follows the product link.
 *
 * @param string  $url  Product link.
 * @param WP_Post $post Linked post.
 * @return string
 */
function skyphusion_ai_product_sku_link( $url, $post ) {
	if ( ! is_search() || 'product' !== $post->post_type ) {
		return $url;
	}
	$match = get_query_var( 'skyphusion_ai_sku_match' );
	if ( ! is_array( $match ) || (int) $post->ID !== $match['id'] || empty( $match['attributes'] ) ) {
		return $url;
	}
	return add_query_arg( $match['attributes'], $url );
}
add_filter( 'post_type_link', 'skyphusion_ai_product_sku_link', 10, 2 );
