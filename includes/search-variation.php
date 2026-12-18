<?php
/**
 * Purchasable variation for an AI Search hit on a variable product.
 *
 * AI Search indexes pages. A variation has no page, so a hit is always the
 * variable parent. At render time this file asks WooCommerce which one
 * visible, purchasable variation the shopper meant: an exact variation SKU
 * in the query, or attribute terms in the query that fit exactly one.
 * Zero or several fits leave the parent link as it was. It never guesses.
 * The stock text comes from WooCommerce at render time, never from the index.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Query text as lower-case words, padded so a whole-word test is a substring test.
 *
 * @param mixed $text Any text.
 * @return string
 */
function skyphusion_ai_variation_words( $text ) {
	$text = strtolower( is_string( $text ) ? $text : '' );
	$text = trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $text ) );
	return '' === $text ? '' : ' ' . $text . ' ';
}

/**
 * Whether the padded query holds this label as whole words.
 *
 * A label of one character (a size such as S or M) never matches. A single
 * letter in a query is too weak a signal to pick a purchasable item.
 *
 * @param string $words Padded query words.
 * @param mixed  $label Option slug or name.
 * @return bool
 */
function skyphusion_ai_variation_has_label( $words, $label ) {
	$label = skyphusion_ai_variation_words( $label );
	if ( '' === $words || strlen( trim( $label ) ) < 2 ) {
		return false;
	}
	return false !== strpos( $words, $label );
}

/**
 * Whether one variation can be offered to a shopper.
 *
 * @param mixed $variation Product object, or anything else.
 * @return bool
 */
function skyphusion_ai_variation_offerable( $variation ) {
	return is_object( $variation )
		&& method_exists( $variation, 'is_type' ) && $variation->is_type( 'variation' )
		&& $variation->variation_is_visible()
		&& $variation->is_purchasable()
		&& $variation->is_in_stock();
}

/**
 * Whether the parent can be shown to a visitor at all.
 *
 * @param mixed $variable Product object, or anything else.
 * @return bool
 */
function skyphusion_ai_variation_parent_ok( $variable ) {
	return is_object( $variable )
		&& $variable->is_type( 'variable' )
		&& 'publish' === $variable->get_status()
		&& $variable->is_visible()
		&& '' === get_post_field( 'post_password', $variable->get_id() );
}

/**
 * Attribute values of one variation, keyed like the parent URL query.
 *
 * @param object $variation Variation product.
 * @return array<string, string>
 */
function skyphusion_ai_variation_values( $variation ) {
	$values = array();
	foreach ( (array) $variation->get_variation_attributes() as $key => $value ) {
		$key = (string) $key;
		if ( 0 !== strpos( $key, 'attribute_' ) ) {
			$key = 'attribute_' . $key;
		}
		$values[ $key ] = (string) $value;
	}
	return $values;
}

/**
 * Attribute choices the query names, as query key => allowed slugs.
 *
 * An attribute counts only when the query holds at least one of its options.
 *
 * @param object $variable Variable product.
 * @param string $words  Padded query words.
 * @return array<string, array<int, string>>
 */
function skyphusion_ai_variation_named( $variable, $words ) {
	$named = array();
	foreach ( (array) $variable->get_variation_attributes() as $name => $options ) {
		$key   = 'attribute_' . sanitize_title( (string) $name );
		$taxon = function_exists( 'taxonomy_exists' ) && function_exists( 'get_term_by' ) && taxonomy_exists( (string) $name );
		foreach ( (array) $options as $slug ) {
			$slug   = (string) $slug;
			$labels = array( $slug );
			if ( $taxon ) {
				$term = get_term_by( 'slug', $slug, (string) $name );
				if ( is_object( $term ) && isset( $term->name ) ) {
					$labels[] = (string) $term->name;
				}
			}
			foreach ( $labels as $label ) {
				if ( skyphusion_ai_variation_has_label( $words, $label ) ) {
					$named[ $key ][] = $slug;
					break;
				}
			}
		}
	}
	return $named;
}

/**
 * The one variation a query points at, or null.
 *
 * An exact SKU of any child of this parent decides alone: when that child
 * cannot be offered the answer is null, and attribute words are not tried.
 *
 * @param object $variable Variable product.
 * @param string $query  Search text.
 * @return object|null Variation product.
 */
function skyphusion_ai_variation_pick( $variable, $query ) {
	$children = $variable->get_children();
	if ( ! is_array( $children ) || ! function_exists( 'wc_get_product' ) ) {
		return null;
	}
	$sku      = trim( $query );
	$offer    = array();
	$sku_hit  = false;
	$sku_pick = null;
	foreach ( array_slice( $children, 0, skyphusion_ai_stock_max_variations() ) as $child_id ) {
		$child = wc_get_product( $child_id );
		if ( ! is_object( $child ) || ! method_exists( $child, 'is_type' ) || ! $child->is_type( 'variation' ) ) {
			continue;
		}
		$is_offer = skyphusion_ai_variation_offerable( $child );
		if ( '' !== $sku && '' !== $child->get_sku() && 0 === strcasecmp( $sku, $child->get_sku() ) ) {
			$sku_hit = true;
			if ( $is_offer ) {
				$sku_pick = $child;
			}
		}
		if ( $is_offer ) {
			$offer[] = $child;
		}
	}
	if ( $sku_hit ) {
		return $sku_pick;
	}

	$named = skyphusion_ai_variation_named( $variable, skyphusion_ai_variation_words( $query ) );
	if ( array() === $named ) {
		return null;
	}
	$fit = array();
	foreach ( $offer as $child ) {
		$values = skyphusion_ai_variation_values( $child );
		$ok     = true;
		foreach ( $named as $key => $slugs ) {
			$have = isset( $values[ $key ] ) ? $values[ $key ] : '';
			if ( '' !== $have && ! in_array( $have, $slugs, true ) ) {
				$ok = false;
				break;
			}
		}
		if ( $ok ) {
			$fit[] = $child;
		}
	}
	return 1 === count( $fit ) ? $fit[0] : null;
}

/**
 * Resolve one hit URL to a purchasable variation.
 *
 * @param string $url   Source URL from the index.
 * @param string $query Search text.
 * @return array{url: string, stock: string}|null
 */
function skyphusion_ai_variation_resolve( $url, $query ) {
	if ( '' === $url || false !== strpos( $url, '?' ) || '' === trim( $query ) || 100 < strlen( $query )
		|| ! function_exists( 'url_to_postid' ) || ! function_exists( 'wc_get_product' ) ) {
		return null;
	}
	$id = (int) url_to_postid( $url );
	if ( $id <= 0 ) {
		return null;
	}
	$variable = wc_get_product( $id );
	if ( ! skyphusion_ai_variation_parent_ok( $variable ) ) {
		return null;
	}
	$variation = skyphusion_ai_variation_pick( $variable, $query );
	if ( null === $variation ) {
		return null;
	}
	$values = array_filter(
		skyphusion_ai_variation_values( $variation ),
		static function ( $value ) {
			return '' !== $value;
		}
	);
	if ( array() === $values ) {
		return null;
	}

	$stock    = '';
	$settings = skyphusion_ai_settings();
	if ( skyphusion_ai_stock_can_publish( $variable, $settings['stock_mode'] ) ) {
		$stock = skyphusion_ai_search_stock_facts( $variation );
	}
	return array(
		'url'   => add_query_arg( $values, get_permalink( $variable->get_id() ) ),
		'stock' => $stock,
	);
}

/**
 * Point each variable-parent source at its variation, with current stock.
 *
 * Rows that do not resolve keep their URL and get no stock note.
 *
 * @param mixed  $result Answer row with source_urls.
 * @param string $query  Search text.
 * @return mixed Same shape, plus source_stock.
 */
function skyphusion_ai_variation_apply( $result, $query ) {
	if ( ! is_array( $result ) || ! isset( $result['source_urls'] ) || ! is_array( $result['source_urls'] ) ) {
		return $result;
	}
	$stock                 = array();
	$result['source_urls'] = array_values( $result['source_urls'] );
	foreach ( $result['source_urls'] as $index => $url ) {
		$hit             = is_string( $url ) ? skyphusion_ai_variation_resolve( $url, $query ) : null;
		$stock[ $index ] = '';
		if ( null !== $hit ) {
			$result['source_urls'][ $index ] = $hit['url'];
			$stock[ $index ]                 = $hit['stock'];
		}
	}
	$result['source_stock'] = $stock;
	return $result;
}
