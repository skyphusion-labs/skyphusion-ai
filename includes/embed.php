<?php
/**
 * Keep a Cloudflare Vectorize index in step with published posts.
 *
 * The admin sees a neuron estimate before the first run. A later save
 * calls the model only when the chosen text changed. Title and content
 * are stored as short passages. Deleting the plugin removes the saved
 * choice and leaves the index in the Cloudflare account.
 *
 * On pagefeather the Worker can provision Workers AI and
 * Vectorize as bindings. When SKYPHUSION_AI_CF_BRIDGE is set and
 * skyphusion_worker_call() exists, embeddings and the Vectorize data
 * plane use that bridge. Every other install keeps the REST API.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option name for the Vectorize choice.
 *
 * @return string
 */
function skyphusion_ai_embed_option_name() {
	return 'skyphusion_ai_vectorize';
}

/**
 * Post meta that remembers the text already stored.
 *
 * @return string
 */
function skyphusion_ai_embed_hash_key() {
	return 'skyphusion_ai_embed_hash';
}

/**
 * Version of the metadata stored beside each vector.
 *
 * Raise it when the metadata gains a field. Version 2 added the terms line
 * (#210). Version 3 added the key of the site. A site that is behind sees a
 * notice and rebuilds when the admin says so. Nothing re-embeds on its own, because the site owner pays for the model.
 *
 * @return int
 */
function skyphusion_ai_embed_schema_now() {
	return 3;
}

/**
 * Option that records the metadata version the index was written with.
 *
 * @return string
 */
function skyphusion_ai_embed_schema_option() {
	return 'skyphusion_ai_embed_schema';
}

/**
 * Option that records the site key the index was written with.
 *
 * @return string
 */
function skyphusion_ai_embed_site_option() {
	return 'skyphusion_ai_embed_site';
}

/**
 * Option that is set while a rebuild runs, until its pass is done.
 *
 * @return string
 */
function skyphusion_ai_embed_schema_pending_option() {
	return 'skyphusion_ai_embed_schema_pending';
}

/**
 * True when an index exists and was written with older metadata, or for
 * another site address.
 *
 * An index that never recorded a version predates the record, so it is behind.
 *
 * @return bool
 */
function skyphusion_ai_embed_schema_behind() {
	if ( ! function_exists( 'get_option' ) ) {
		return false;
	}
	$config = skyphusion_ai_embed_config();
	if ( empty( $config['created'] ) ) {
		return false;
	}
	if ( (int) get_option( skyphusion_ai_embed_schema_option(), 0 ) < skyphusion_ai_embed_schema_now() ) {
		return true;
	}
	$saved = (string) get_option( skyphusion_ai_embed_site_option(), '' );
	return '' !== $saved && skyphusion_ai_embed_site_key() !== $saved;
}

/**
 * Record that the index now carries the current metadata.
 *
 * @return void
 */
function skyphusion_ai_embed_schema_mark() {
	if ( function_exists( 'update_option' ) ) {
		update_option( skyphusion_ai_embed_schema_option(), skyphusion_ai_embed_schema_now(), false );
		update_option( skyphusion_ai_embed_site_option(), skyphusion_ai_embed_site_key(), false );
	}
	if ( function_exists( 'delete_option' ) ) {
		delete_option( skyphusion_ai_embed_schema_pending_option() );
	}
}

/**
 * Called when a pass is done. A rebuild pass brings the record up to date.
 *
 * @return void
 */
function skyphusion_ai_embed_schema_settle() {
	// An older version saved another number, and its entries are not current.
	if ( function_exists( 'get_option' ) && skyphusion_ai_embed_schema_now() === (int) get_option( skyphusion_ai_embed_schema_pending_option(), 0 ) ) {
		skyphusion_ai_embed_schema_mark();
	}
}

/**
 * Forget every stored hash and start a pass from the first post.
 *
 * The admin button and WP-CLI rebuild both call this. Every included post is
 * embedded again, so it spends neurons. The record of the metadata version is
 * brought up to date when the pass is done.
 *
 * The lock is held while the hashes are cleared, so no step runs between the
 * clear and the restart.
 *
 * @param int $batch Batch size, or zero for the saved size.
 * @return bool False when a step is running and nothing was changed.
 */
function skyphusion_ai_embed_rebuild_start( $batch = 0 ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return false;
	}
	$held = skyphusion_ai_embed_lock_take();
	if ( '' === $held ) {
		return false;
	}
	try {
		foreach ( skyphusion_ai_embed_ids() as $post_id ) {
			skyphusion_ai_embed_hash_set( $post_id, '' );
			// With no place, the fail flag is the only trace of a store that may have arrived.
			if ( array() !== skyphusion_ai_embed_places_stored( $post_id ) ) {
				skyphusion_ai_embed_fail_set( $post_id, false );
			}
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( skyphusion_ai_embed_schema_pending_option(), skyphusion_ai_embed_schema_now(), false );
		}
		skyphusion_ai_embed_cursor_start( $batch );
	} finally {
		skyphusion_ai_embed_lock_release( $held );
	}
	return true;
}

/**
 * Saved choice, with defaults filled in.
 *
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_config() {
	$stored = array();
	if ( function_exists( 'get_option' ) ) {
		$stored = get_option( skyphusion_ai_embed_option_name(), array() );
	}
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	$index = 'skyphusion-ai';
	if ( isset( $stored['index'] ) ) {
		$clean = skyphusion_ai_embed_index_name( $stored['index'] );
		if ( '' !== $clean ) {
			$index = $clean;
		}
	}
	$types = array( 'post', 'product' );
	if ( isset( $stored['post_types'] ) && is_array( $stored['post_types'] ) ) {
		$types = skyphusion_ai_embed_names( $stored['post_types'] );
	}
	$fields = array( 'title', 'content', 'excerpt' );
	if ( isset( $stored['fields'] ) && is_array( $stored['fields'] ) ) {
		$fields = skyphusion_ai_embed_field_list( $stored['fields'] );
	}
	$model = '';
	if ( isset( $stored['model'] ) && is_string( $stored['model'] ) ) {
		$model = $stored['model'];
	}
	$created = 0;
	if ( ! empty( $stored['created'] ) ) {
		$created = 1;
	}
	$enabled = 0;
	if ( array_key_exists( 'enabled', $stored ) ) {
		$enabled = empty( $stored['enabled'] ) ? 0 : 1;
	} elseif ( 1 === $created ) {
		$enabled = 1;
	}
	$related = 0;
	if ( ! empty( $stored['related'] ) ) {
		$related = 1;
	}
	$related_place = 'after';
	if ( isset( $stored['related_place'] ) && in_array( (string) $stored['related_place'], array( 'after', 'before', 'paragraph' ), true ) ) {
		$related_place = (string) $stored['related_place'];
	}
	$related_paragraph = 1;
	if ( isset( $stored['related_paragraph'] ) && is_numeric( $stored['related_paragraph'] ) ) {
		$related_paragraph = (int) $stored['related_paragraph'];
		if ( 1 > $related_paragraph ) {
			$related_paragraph = 1;
		}
		if ( 20 < $related_paragraph ) {
			$related_paragraph = 20;
		}
	}
	$related_why = 1;
	if ( array_key_exists( 'related_why', $stored ) ) {
		$related_why = empty( $stored['related_why'] ) ? 0 : 1;
	}
	$statuses = array( 'publish' );
	if ( isset( $stored['statuses'] ) && is_array( $stored['statuses'] ) ) {
		$statuses = array();
		foreach ( $stored['statuses'] as $status ) {
			$status = (string) $status;
			if ( 'publish' === $status || 'private' === $status ) {
				$statuses[] = $status;
			}
		}
		if ( array() === $statuses ) {
			$statuses = array( 'publish' );
		}
	}
	$after = '';
	if ( isset( $stored['after'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $stored['after'] ) ) {
		$after = (string) $stored['after'];
	}
	$tax_mode = 'none';
	if ( isset( $stored['tax_mode'] ) && in_array( (string) $stored['tax_mode'], array( 'include', 'exclude' ), true ) ) {
		$tax_mode = (string) $stored['tax_mode'];
	}
	$terms = array();
	if ( isset( $stored['terms'] ) && is_array( $stored['terms'] ) ) {
		$terms = skyphusion_ai_embed_names( $stored['terms'] );
	}
	$limit = 3000;
	if ( isset( $stored['limit'] ) && is_numeric( $stored['limit'] ) && (int) $stored['limit'] >= 0 ) {
		$limit = (int) $stored['limit'];
	}
	$day = '';
	if ( isset( $stored['day'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $stored['day'] ) ) {
		$day = (string) $stored['day'];
	}
	$neurons = isset( $stored['neurons'] ) ? max( 0, (int) $stored['neurons'] ) : 0;
	return array(
		'index'             => $index,
		'post_types'        => $types,
		'fields'            => $fields,
		'model'             => $model,
		'created'           => $created,
		'account'           => isset( $stored['account'] ) && is_string( $stored['account'] ) ? $stored['account'] : '',
		'account_seen'      => isset( $stored['account_seen'] ) && is_string( $stored['account_seen'] ) ? $stored['account_seen'] : '',
		'enabled'           => $enabled,
		'related'           => $related,
		'related_place'     => $related_place,
		'related_paragraph' => $related_paragraph,
		'related_why'       => $related_why,
		'statuses'          => $statuses,
		'images'            => empty( $stored['images'] ) ? 0 : 1,
		'after'             => $after,
		'tax_mode'          => $tax_mode,
		'terms'             => $terms,
		'limit'             => $limit,
		'day'               => $day,
		'neurons'           => $neurons,
	);
}

/**
 * Index name Cloudflare will accept, or an empty string.
 *
 * @param mixed $value Raw name.
 * @return string
 */
function skyphusion_ai_embed_index_name( $value ) {
	$value = strtolower( trim( (string) $value ) );
	if ( ! preg_match( '/^[a-z][a-z0-9-]{0,31}$/', $value ) ) {
		return '';
	}
	return $value;
}

/**
 * Keep short slugs. Drop anything else.
 *
 * @param array<int, mixed> $values Raw slugs.
 * @return array<int, string>
 */
function skyphusion_ai_embed_names( $values ) {
	$clean = array();
	foreach ( $values as $value ) {
		$name = strtolower( trim( (string) $value ) );
		if ( ! preg_match( '/^[a-z0-9_-]{1,20}$/', $name ) ) {
			continue;
		}
		if ( in_array( $name, $clean, true ) ) {
			continue;
		}
		$clean[] = $name;
	}
	return $clean;
}

/**
 * Title, content, and excerpt are the fields this index stores.
 *
 * @param array<int, mixed> $values Raw field names.
 * @return array<int, string>
 */
function skyphusion_ai_embed_field_list( $values ) {
	$allowed = array( 'title', 'content', 'excerpt' );
	$clean   = array();
	foreach ( $values as $value ) {
		$name = strtolower( trim( (string) $value ) );
		if ( ! in_array( $name, $allowed, true ) || in_array( $name, $clean, true ) ) {
			continue;
		}
		$clean[] = $name;
	}
	return $clean;
}

/**
 * Map a field name to the post array key.
 *
 * @param string $field Field name.
 * @return string
 */
function skyphusion_ai_embed_field_key( $field ) {
	if ( 'title' === $field ) {
		return 'post_title';
	}
	if ( 'content' === $field ) {
		return 'post_content';
	}
	if ( 'excerpt' === $field ) {
		return 'post_excerpt';
	}
	return '';
}

/**
 * Text that would be embedded, in field order.
 *
 * @param array<string, mixed> $post   One post.
 * @param array<int, string>   $fields Chosen fields.
 * @return string
 */
function skyphusion_ai_embed_text( $post, $fields ) {
	$parts = array();
	foreach ( $fields as $field ) {
		$key = skyphusion_ai_embed_field_key( (string) $field );
		if ( '' === $key || ! isset( $post[ $key ] ) || ! is_string( $post[ $key ] ) ) {
			continue;
		}
		$part = trim( $post[ $key ] );
		if ( '' !== $part ) {
			$parts[] = $part;
		}
	}
	// When no field shows anything, the post has no text. Text that is sent stays as it was.
	foreach ( $parts as $part ) {
		if ( ! skyphusion_ai_embed_shows_nothing( $part ) ) {
			return implode( "\n", $parts );
		}
	}
	return '';
}

/**
 * True when a field holds only HTML comments, tags that show nothing and white
 * space (issue 356). Other tags, a shortcode, a character outside a tag and a
 * less-than sign that opens no tag count as text. So does a field that the
 * expression cannot read.
 *
 * @param string $part One field.
 * @return bool
 */
function skyphusion_ai_embed_shows_nothing( $part ) {
	$rest = preg_replace( '/<!--.*?-->|<\/?(?:p|div|span|br|hr|ul|ol|li|a|b|i|u|em|strong|h[1-6]|blockquote|figure|section|article|header|footer|main|aside|nav|table|thead|tbody|tfoot|tr|th|td)(?=[\s\/>])[^<>]*>|\s+/is', '', $part );
	return '' === $rest;
}

/**
 * Stable id for one post inside the index.
 *
 * @param int $post_id Post id.
 * @return string
 */
function skyphusion_ai_embed_vector_id( $post_id ) {
	return 'p' . (string) (int) $post_id;
}

/**
 * Characters in one stored passage.
 *
 * About 500 characters stays under the 512-token input of
 * `@cf/baai/bge-large-en-v1.5`.
 *
 * @return int
 */
function skyphusion_ai_embed_passage_size() {
	return 500;
}

/**
 * Characters repeated at the start of the next passage.
 *
 * The overlap is short so a sentence on the cut is still found.
 *
 * @return int
 */
function skyphusion_ai_embed_passage_overlap() {
	return 60;
}

/**
 * Cut one window on a paragraph, a sentence, or a space.
 *
 * The cut stays in the second half. A window with no break is kept whole.
 *
 * @param string $window Text that is already at most one passage long.
 * @return int
 */
function skyphusion_ai_embed_passage_cut( $window ) {
	$size = strlen( $window );
	$half = intdiv( $size, 2 );
	if ( 1 > $half ) {
		return $size;
	}
	foreach ( array( "\n\n", "\n", '. ', ' ' ) as $mark ) {
		$pos = strrpos( $window, $mark );
		if ( false === $pos || $half > $pos ) {
			continue;
		}
		$cut = $pos + strlen( $mark );
		if ( $cut > $size || $half >= $cut ) {
			continue;
		}
		return $cut;
	}
	return $size;
}

/**
 * Split title and content into short passages.
 *
 * Marker: chunk-passages. Vectorize does not split text. This does.
 * A short post stays one passage. The next passage repeats a short tail
 * of the previous one.
 *
 * @param string $text Title and content already joined.
 * @return array<int, string>
 */
function skyphusion_ai_embed_passages( $text ) {
	$text = trim( (string) $text );
	if ( '' === $text ) {
		return array();
	}
	$size    = skyphusion_ai_embed_passage_size();
	$overlap = skyphusion_ai_embed_passage_overlap();
	$length  = strlen( $text );
	if ( $length <= $size ) {
		return array( $text );
	}
	$passages = array();
	$start    = 0;
	$guard    = 0;
	while ( $length > $start && SKYPHUSION_AI_EMBED_MAX_PASSAGES > $guard ) {
		++$guard;
		$remaining = $length - $start;
		if ( $remaining <= $size ) {
			$tail = trim( substr( $text, $start ) );
			if ( '' !== $tail ) {
				$passages[] = $tail;
			}
			break;
		}
		$window = substr( $text, $start, $size );
		$cut    = skyphusion_ai_embed_passage_cut( $window );
		if ( 1 > $cut ) {
			$cut = $size;
		}
		$piece = trim( substr( $text, $start, $cut ) );
		if ( '' !== $piece ) {
			$passages[] = $piece;
		}
		$next = $start + $cut - $overlap;
		if ( $next <= $start ) {
			$next = $start + $cut;
		}
		$start = $next;
	}
	return $passages;
}

/** The most passages of one post. No stored passage count is read as more (issue 335). */
const SKYPHUSION_AI_EMBED_MAX_PASSAGES = 10000;

/**
 * A passage count from stored data. A damaged record cannot ask for more ids.
 *
 * @param mixed $count Stored count.
 * @return int
 */
function skyphusion_ai_embed_capped_count( $count ) {
	return min( SKYPHUSION_AI_EMBED_MAX_PASSAGES, (int) $count );
}

/**
 * Stable id for one passage. The first passage keeps the post id.
 *
 * @param int $post_id Post id.
 * @param int $index   Passage index, starting at zero.
 * @return string
 */
function skyphusion_ai_embed_passage_id( $post_id, $index ) {
	$base  = skyphusion_ai_embed_vector_id( $post_id );
	$index = (int) $index;
	if ( 1 > $index ) {
		return $base;
	}
	return $base . '-' . (string) $index;
}

/**
 * Ids for the passages already stored, or one id when the count is unknown.
 *
 * @param int $post_id Post id.
 * @param int $count   Stored passage count.
 * @return array<int, string>
 */
function skyphusion_ai_embed_passage_ids( $post_id, $count ) {
	$count = skyphusion_ai_embed_capped_count( $count );
	if ( 1 > $count ) {
		$count = 1;
	}
	$ids   = array();
	$index = 0;
	while ( $count > $index ) {
		$ids[] = skyphusion_ai_embed_passage_id( $post_id, $index );
		++$index;
	}
	return $ids;
}

/**
 * True when this vector id belongs to the post.
 *
 * @param string $vector_id Vector id.
 * @param int    $post_id   Post id.
 * @return bool
 */
function skyphusion_ai_embed_same_post( $vector_id, $post_id ) {
	$vector_id = (string) $vector_id;
	$own       = skyphusion_ai_embed_vector_id( $post_id );
	if ( $vector_id === $own ) {
		return true;
	}
	$prefix = $own . '-';
	return 0 === strpos( $vector_id, $prefix );
}

/**
 * Post meta that remembers how many passages were stored.
 *
 * @return string
 */
function skyphusion_ai_embed_part_key() {
	return 'skyphusion_ai_embed_parts';
}

/**
 * Passage count already stored for one post.
 *
 * @param int $post_id Post id.
 * @return int
 */
function skyphusion_ai_embed_part_count( $post_id ) {
	if ( ! function_exists( 'get_post_meta' ) ) {
		return 0;
	}
	$value = get_post_meta( (int) $post_id, skyphusion_ai_embed_part_key(), true );
	if ( ! is_numeric( $value ) ) {
		return 0;
	}
	$count = skyphusion_ai_embed_capped_count( $value );
	if ( 0 > $count ) {
		return 0;
	}
	return $count;
}

/**
 * Remember or forget the passage count for one post.
 *
 * @param int $post_id Post id.
 * @param int $count   Passage count, or zero to forget it.
 * @return void
 */
function skyphusion_ai_embed_part_set( $post_id, $count ) {
	$count = (int) $count;
	if ( 1 > $count ) {
		if ( function_exists( 'delete_post_meta' ) ) {
			delete_post_meta( (int) $post_id, skyphusion_ai_embed_part_key() );
		}
		return;
	}
	if ( function_exists( 'update_post_meta' ) ) {
		update_post_meta( (int) $post_id, skyphusion_ai_embed_part_key(), (string) $count );
	}
}

/**
 * Taxonomies the category and tag filter reads for one post type.
 *
 * A WooCommerce product files its categories and tags under its own
 * taxonomies. Every other type uses the core ones.
 *
 * @param string $type Post type.
 * @return array<int, string>
 */
function skyphusion_ai_embed_term_taxonomies( $type ) {
	if ( 'product' === $type ) {
		return array( 'product_cat', 'product_tag' );
	}
	return array( 'category', 'post_tag' );
}

/**
 * Category and tag slugs of one post.
 *
 * A row that already carries categories or tags keeps them. A row made from
 * a WP_Post has neither key, so the slugs come from the term API, which reads
 * the term cache get_posts() loaded (issue #198).
 *
 * @param array<string, mixed> $post   One post.
 * @param bool                 $failed Set to true when a term read fails.
 * @return array<int, string>
 */
function skyphusion_ai_embed_post_slugs( $post, &$failed = false ) {
	$have    = array();
	$carried = false;
	foreach ( array( 'categories', 'tags' ) as $bucket ) {
		if ( ! isset( $post[ $bucket ] ) || ! is_array( $post[ $bucket ] ) ) {
			continue;
		}
		$carried = true;
		foreach ( $post[ $bucket ] as $slug ) {
			$have[] = (string) $slug;
		}
	}
	if ( $carried ) {
		return $have;
	}
	return skyphusion_ai_embed_api_terms( $post, 'slug', $failed, true );
}

/**
 * One field of every category and tag term of one post, from the term API.
 *
 * The taxonomies come from skyphusion_ai_embed_term_taxonomies(), so a
 * product reads product_cat and product_tag. get_the_terms() reads the term
 * cache when get_posts() loaded it. Issues #198 and #203.
 *
 * @param array<string, mixed> $post    One post.
 * @param string               $field   Term field: slug or name.
 * @param bool                 $failed  Set to true when a term read fails.
 * @param bool                 $confirm Check an empty answer in the database.
 * @return array<int, string>
 */
function skyphusion_ai_embed_api_terms( $post, $field, &$failed = false, $confirm = false ) {
	$found = array();
	if ( ! function_exists( 'get_the_terms' ) || ! is_array( $post ) ) {
		return $found;
	}
	$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
	$type    = isset( $post['post_type'] ) ? (string) $post['post_type'] : '';
	if ( 1 > $post_id ) {
		return $found;
	}
	foreach ( skyphusion_ai_embed_term_taxonomies( $type ) as $taxonomy ) {
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( $confirm ) {
			$terms = skyphusion_ai_embed_confirm_terms( $terms, $post_id, $type, $taxonomy );
		}
		if ( ! is_array( $terms ) ) {
			if ( is_wp_error( $terms ) ) {
				$failed = true;
			}
			continue;
		}
		foreach ( $terms as $term ) {
			if ( is_object( $term ) && isset( $term->$field ) ) {
				$found[] = (string) $term->$field;
			}
		}
	}
	return $found;
}

/**
 * True when the term API gave a list of terms with nothing missing in it.
 *
 * @param mixed $terms Answer of get_the_terms().
 * @return bool
 */
function skyphusion_ai_embed_terms_whole( $terms ) {
	return is_array( $terms ) && array() !== $terms && count( $terms ) === count( array_filter( $terms, 'is_object' ) );
}

/**
 * The answer of get_the_terms(), checked when it gives no terms.
 *
 * WordPress caches an empty list when its term query fails, and a later query
 * clears the database error. So the error after get_the_terms() shows nothing.
 * An answer with no terms, or with a term missing, is checked with one query of
 * our own, whose result and error are about that query.
 *
 * @param mixed  $terms    Answer of get_the_terms().
 * @param int    $post_id  Post id.
 * @param string $type     Post type.
 * @param string $taxonomy Taxonomy.
 * @return mixed The terms, false for no terms, or WP_Error for a failed read.
 */
function skyphusion_ai_embed_confirm_terms( $terms, $post_id, $type, $taxonomy ) {
	global $wpdb;
	if ( is_wp_error( $terms ) || skyphusion_ai_embed_terms_whole( $terms ) || ! is_object( $wpdb ) || ! function_exists( 'clean_object_term_cache' ) ) {
		return $terms;
	}
	$unread = new WP_Error( 'skyphusion_ai_terms_unread', 'The terms of a post could not be read.' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$held = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} AS r INNER JOIN {$wpdb->term_taxonomy} AS x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN {$wpdb->terms} AS t ON t.term_id = x.term_id WHERE r.object_id = %d AND x.taxonomy = %s", $post_id, $taxonomy ) );
	if ( null === $held || '' !== (string) $wpdb->last_error ) {
		return $unread;
	}
	if ( 0 === (int) $held ) {
		return $terms;
	}
	// The cache is wrong, or a filter of the site hides the terms. Ask once more.
	// Core cleans nothing while an import suspends invalidation, so lift that for this clean.
	$suspended = function_exists( 'wp_suspend_cache_invalidation' ) && wp_suspend_cache_invalidation( false );
	clean_object_term_cache( $post_id, $type );
	if ( $suspended ) {
		wp_suspend_cache_invalidation( true );
	}
	// An older error must not count against this read.
	$wpdb->last_error = '';
	$again            = get_the_terms( $post_id, $taxonomy );
	if ( is_wp_error( $again ) || '' !== (string) $wpdb->last_error || ( is_array( $again ) && array() !== $again && ! skyphusion_ai_embed_terms_whole( $again ) ) ) {
		return $unread;
	}
	return $again;
}

/**
 * True when the category and tag filter keeps this post.
 *
 * Mode none keeps every post. Include keeps a match. Exclude drops a match.
 *
 * A term read that failed decides nothing, unless a wanted term was read. Then
 * $unread is true, and the caller does not store or remove by the answer.
 *
 * @param array<string, mixed> $post   One post.
 * @param array<string, mixed> $config Saved choices.
 * @param bool                 $unread Set to true when the filter cannot be judged.
 * @return bool
 */
function skyphusion_ai_embed_terms_ok( $post, $config, &$unread = false ) {
	$unread = false;
	$mode   = isset( $config['tax_mode'] ) ? (string) $config['tax_mode'] : 'none';
	if ( 'include' !== $mode && 'exclude' !== $mode ) {
		return true;
	}
	$wanted = array();
	if ( isset( $config['terms'] ) && is_array( $config['terms'] ) ) {
		$wanted = $config['terms'];
	}
	$failed = false;
	$have   = skyphusion_ai_embed_post_slugs( $post, $failed );
	$hit    = false;
	foreach ( $wanted as $slug ) {
		if ( in_array( (string) $slug, $have, true ) ) {
			$hit = true;
			break;
		}
	}
	$unread = $failed && ! $hit;
	if ( 'include' === $mode ) {
		return $hit;
	}
	return ! $hit;
}

/**
 * True when a password protects the post, or an image is under a trashed post.
 *
 * An attachment has the password of its parent.
 *
 * @param array<string, mixed> $post One post.
 * @return bool
 */
function skyphusion_ai_embed_locked( $post ) {
	if ( ! empty( $post['post_password'] ) ) {
		return true;
	}
	if ( ! isset( $post['post_type'], $post['post_parent'] ) || 'attachment' !== $post['post_type'] || 1 > (int) $post['post_parent'] ) {
		return false;
	}
	$above = skyphusion_ai_embed_load( (int) $post['post_parent'] );
	if ( null === $above ) {
		return false;
	}
	// WordPress gives an image of a trashed post the status from before the trash.
	return ! empty( $above['post_password'] ) || ( isset( $above['post_status'] ) && 'trash' === $above['post_status'] );
}

/**
 * True when this post belongs in the index.
 *
 * A password-protected post stays out. A draft, a revision, and a
 * type the admin did not choose stay out. Private stays out until
 * the admin includes it.
 *
 * @param array<string, mixed> $post   One post.
 * @param array<string, mixed> $config Saved choices.
 * @param bool                 $unread Set to true when only the terms could say, and they could not be read.
 * @return bool
 */
function skyphusion_ai_embed_included( $post, $config, &$unread = false ) {
	$unread = false;
	if ( skyphusion_ai_embed_locked( $post ) ) {
		return false;
	}
	$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
	if ( function_exists( 'get_post_meta' ) && '1' === (string) get_post_meta( $post_id, 'skyphusion_ai_embed_exclude', true ) ) {
		return false;
	}
	$status   = isset( $post['post_status'] ) ? (string) $post['post_status'] : '';
	$statuses = array( 'publish' );
	if ( isset( $config['statuses'] ) && is_array( $config['statuses'] ) ) {
		$statuses = $config['statuses'];
	}
	$type = isset( $post['post_type'] ) ? (string) $post['post_type'] : '';
	// A visitor cannot open a type that is not viewable, so it is not stored.
	if ( '' !== $type && function_exists( 'is_post_type_viewable' ) && ! is_post_type_viewable( $type ) ) {
		return false;
	}
	if ( 'attachment' === $type ) {
		if ( empty( $config['images'] ) ) {
			return false;
		}
		if ( 'inherit' !== $status && 'publish' !== $status ) {
			return false;
		}
		// An attachment with status inherit has the status of its parent.
		if ( 'inherit' === $status && function_exists( 'get_post_status' ) ) {
			$inherited = (string) get_post_status( $post_id );
			if ( 'publish' !== $inherited && ! in_array( $inherited, $statuses, true ) ) {
				return false;
			}
		}
	} else {
		if ( ! in_array( $status, $statuses, true ) ) {
			return false;
		}
		if ( '' === $type || 'revision' === $type ) {
			return false;
		}
		$types = array();
		if ( isset( $config['post_types'] ) && is_array( $config['post_types'] ) ) {
			$types = $config['post_types'];
		}
		if ( ! in_array( $type, $types, true ) ) {
			return false;
		}
	}
	$after = isset( $config['after'] ) ? (string) $config['after'] : '';
	if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $after ) ) {
		$dated = isset( $post['post_date_gmt'] ) ? (string) $post['post_date_gmt'] : '';
		if ( '' !== $dated && substr( $dated, 0, 10 ) < $after ) {
			return false;
		}
	}
	return skyphusion_ai_embed_terms_ok( $post, $config, $unread );
}

/**
 * Models whose Vectorize preset sets the dimensions.
 *
 * @return array<int, string>
 */
function skyphusion_ai_embed_presets() {
	return array(
		'@cf/baai/bge-small-en-v1.5',
		'@cf/baai/bge-base-en-v1.5',
		'@cf/baai/bge-large-en-v1.5',
	);
}

/**
 * Create-index body, or null when the model has no preset or this install has
 * no saved id. An index with no id would match every site with no id.
 *
 * @param string $name  Index name.
 * @param string $model Embeddings model id.
 * @return array<string, mixed>|null
 */
function skyphusion_ai_embed_create_body( $name, $model ) {
	if ( '' === skyphusion_ai_embed_index_name( $name ) ) {
		return null;
	}
	if ( ! in_array( $model, skyphusion_ai_embed_presets(), true ) ) {
		return null;
	}
	$mark = skyphusion_ai_embed_mark();
	if ( skyphusion_ai_embed_mark_prefix() === $mark && ! skyphusion_ai_cf_bridge_on() ) {
		return null;
	}
	return array(
		'name'        => $name,
		'description' => $mark,
		'config'      => array(
			'preset' => $model,
		),
	);
}

/**
 * Neuron estimate for the posts that would call the model.
 *
 * The character count is divided by four. That is an estimate.
 * This function does not call the model.
 *
 * @param array<int, mixed>    $posts  Posts to consider.
 * @param array<string, mixed> $config Saved choices.
 * @return array{posts: int, tokens: int, neurons: int, passages: int, days: int, stored: int}
 */
function skyphusion_ai_embed_estimate( $posts, $config ) {
	return skyphusion_ai_embed_estimate_from( skyphusion_ai_embed_estimate_tally( $posts, $config ), $config );
}

/**
 * Posts, passages and characters a run would send. This does not call the model.
 *
 * The screen adds these up one page at a time. The run adds them up for
 * every post at once.
 *
 * @param array<int, mixed>    $posts  Posts to consider.
 * @param array<string, mixed> $config Saved choices.
 * @return array{posts: int, passages: int, chars: int}
 */
function skyphusion_ai_embed_estimate_tally( $posts, $config ) {
	$behind        = skyphusion_ai_embed_schema_behind();
	$chars         = 0;
	$count         = 0;
	$passage_count = 0;
	$fields        = array();
	if ( isset( $config['fields'] ) && is_array( $config['fields'] ) ) {
		$fields = $config['fields'];
	}
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) || ! skyphusion_ai_embed_included( $post, $config ) ) {
			continue;
		}
		$text = skyphusion_ai_embed_text( $post, $fields );
		if ( '' === $text ) {
			continue;
		}
		$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
		// While the index is behind, a rebuild sends every post, so the count does too.
		if ( ! $behind && '' !== skyphusion_ai_embed_stored_here( $post_id, hash( 'sha256', $text ) ) ) {
			continue;
		}
		$pieces = skyphusion_ai_embed_passages( $text );
		if ( array() === $pieces ) {
			continue;
		}
		++$count;
		$passage_count += count( $pieces );
		foreach ( $pieces as $piece ) {
			$chars += strlen( $piece );
		}
	}
	return array(
		'posts'    => $count,
		'passages' => $passage_count,
		'chars'    => $chars,
	);
}

/**
 * Neuron estimate from a tally.
 *
 * @param array<string, mixed> $tally  Output of skyphusion_ai_embed_estimate_tally(), or a sum of them.
 * @param array<string, mixed> $config Saved choices.
 * @return array<string, int>
 */
function skyphusion_ai_embed_estimate_from( $tally, $config ) {
	$count         = isset( $tally['posts'] ) ? (int) $tally['posts'] : 0;
	$passage_count = isset( $tally['passages'] ) ? (int) $tally['passages'] : 0;
	$chars         = isset( $tally['chars'] ) ? (int) $tally['chars'] : 0;
	$tokens        = intdiv( $chars, 4 );

	$model = '@cf/baai/bge-large-en-v1.5';
	if ( function_exists( 'skyphusion_ai_provider_embeddings_model' ) ) {
		$model = skyphusion_ai_provider_embeddings_model();
	}
	$rate    = skyphusion_ai_neuron_rate( $model );
	$neurons = skyphusion_ai_neuron_from_tokens( $tokens, (int) $rate[0] );
	$limit   = isset( $config['limit'] ) ? (int) $config['limit'] : 3000;
	$days    = 1;
	if ( $limit >= 1 && $neurons > $limit ) {
		$days = (int) ceil( $neurons / $limit );
	}
	return array(
		'posts'    => $count,
		'tokens'   => $tokens,
		'neurons'  => $neurons,
		'passages' => $passage_count,
		'days'     => $days,
		'stored'   => $passage_count * 1024,
	);
}

/**
 * Hash already stored for one post.
 *
 * @param int $post_id Post id.
 * @return string
 */
function skyphusion_ai_embed_hash_get( $post_id ) {
	if ( ! function_exists( 'get_post_meta' ) ) {
		return '';
	}
	$value = get_post_meta( (int) $post_id, skyphusion_ai_embed_hash_key(), true );
	if ( ! is_string( $value ) ) {
		return '';
	}
	return $value;
}

/**
 * Remember or forget the hash for one post.
 *
 * @param int    $post_id Post id.
 * @param string $hash    Sha256, or an empty string to forget it.
 * @return void
 */
function skyphusion_ai_embed_hash_set( $post_id, $hash ) {
	if ( '' === $hash ) {
		if ( function_exists( 'delete_post_meta' ) ) {
			delete_post_meta( (int) $post_id, skyphusion_ai_embed_hash_key() );
		}
		// The text at each place must be stored again too.
		if ( array() !== skyphusion_ai_embed_places_stored( $post_id ) ) {
			$before = skyphusion_ai_embed_places( $post_id );
			$places = $before;
			foreach ( array_keys( $places ) as $at ) {
				$places[ $at ]['hash'] = '';
			}
			skyphusion_ai_embed_places_save( $post_id, $places, $before );
		}
		return;
	}
	if ( function_exists( 'update_post_meta' ) ) {
		update_post_meta( (int) $post_id, skyphusion_ai_embed_hash_key(), $hash );
	}
}

/**
 * Post meta for an embedding that did not store.
 *
 * @return string
 */
function skyphusion_ai_embed_fail_key() {
	return 'skyphusion_ai_embed_failed';
}

/**
 * Post meta key for a post whose text was never sent to an index.
 *
 * @return string
 */
function skyphusion_ai_embed_unsent_key() {
	return 'skyphusion_ai_embed_unsent';
}

/**
 * True when the mark says that no text of this post was ever sent, and the
 * record shows no entry either. A failed mark with no such mark can be a
 * store of an earlier version whose reply was lost.
 *
 * @param int $post_id Post id.
 * @return bool
 */
function skyphusion_ai_embed_unsent( $post_id ) {
	return function_exists( 'get_post_meta' )
		&& '1' === (string) get_post_meta( (int) $post_id, skyphusion_ai_embed_unsent_key(), true )
		&& array() === skyphusion_ai_embed_places( $post_id );
}

/**
 * Mark a post before a first store. A post with a place, a hash, a part count
 * or a failed store gets no mark.
 *
 * @param int $post_id Post id.
 * @return void
 */
function skyphusion_ai_embed_unsent_note( $post_id ) {
	if ( function_exists( 'update_post_meta' ) && ! skyphusion_ai_embed_failed( $post_id ) && array() === skyphusion_ai_embed_places( $post_id ) ) {
		update_post_meta( (int) $post_id, skyphusion_ai_embed_unsent_key(), '1' );
	}
}

/**
 * Remember or forget a failed store.
 *
 * @param int  $post_id Post id.
 * @param bool $failed  True when the last store did not finish.
 * @return void
 */
function skyphusion_ai_embed_fail_set( $post_id, $failed ) {
	if ( $failed ) {
		if ( function_exists( 'update_post_meta' ) ) {
			update_post_meta( (int) $post_id, skyphusion_ai_embed_fail_key(), '1' );
		}
		return;
	}
	if ( function_exists( 'delete_post_meta' ) ) {
		delete_post_meta( (int) $post_id, skyphusion_ai_embed_fail_key() );
	}
}

/**
 * True when the last store for this post did not finish.
 *
 * @param int $post_id Post id.
 * @return bool
 */
function skyphusion_ai_embed_failed( $post_id ) {
	if ( ! function_exists( 'get_post_meta' ) ) {
		return false;
	}
	return '1' === (string) get_post_meta( (int) $post_id, skyphusion_ai_embed_fail_key(), true );
}

/**
 * True when embeddings are on.
 *
 * A missing switch follows the index. An explicit zero stays off.
 *
 * @param array<string, mixed> $config Saved choices.
 * @return bool
 */
function skyphusion_ai_embed_on( $config ) {
	return ! empty( $config['enabled'] );
}

/**
 * True when Workers AI and Vectorize should use the WfP op bridge.
 *
 * Both halves are required. skyphusion_worker_call() is the bridge.
 * SKYPHUSION_AI_CF_BRIDGE means the bindings are provisioned, the same
 * pattern as SKYPHUSION_AI_ALT. The Worker does not write this constant
 * yet. Until it does, this stays false and every call uses the REST API.
 *
 * @return bool
 */
function skyphusion_ai_cf_bridge_on() {
	if ( ! defined( 'SKYPHUSION_AI_CF_BRIDGE' ) || ! SKYPHUSION_AI_CF_BRIDGE ) {
		return false;
	}
	return function_exists( 'skyphusion_worker_call' );
}

/**
 * Local stand-in account id. It is not a Cloudflare account.
 *
 * The URL builder rejects an empty account id. The bridge never sends
 * this value. A control-plane call with no real token is refused before
 * any HTTP request, so it is not sent there either.
 *
 * @return string
 */
function skyphusion_ai_bridge_account_id() {
	return str_repeat( '0', 32 );
}

/**
 * Local stand-in token. It is not a Cloudflare token.
 *
 * Callers refuse to run when the token is empty. This value only fills
 * that gap. It must not be placed on a request.
 *
 * @return string
 */
function skyphusion_ai_bridge_token() {
	return 'skyphusion-ai-wfp-bridge';
}

/**
 * True when the token is the local stand-in.
 *
 * @param string $token Token from the credential helper.
 * @return bool
 */
function skyphusion_ai_bridge_token_is( $token ) {
	return skyphusion_ai_bridge_token() === (string) $token;
}

/**
 * One op-bridge call. The name is aiEmbed or vectorize.
 *
 * The Worker reply is JSON. ok true, or success true, is accepted.
 * The token is not part of the message.
 *
 * @param string               $name    Op name the Worker keys on.
 * @param array<string, mixed> $payload Op body.
 * @return array<string, mixed>|WP_Error
 */
function skyphusion_ai_worker_op( $name, $payload ) {
	if ( skyphusion_ai_embed_hold_stops_op( $name, $payload ) ) {
		return skyphusion_ai_embed_hold_error();
	}
	if ( 'aiEmbed' !== $name && 'vectorize' !== $name ) {
		return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
	}
	if ( ! function_exists( 'skyphusion_worker_call' ) || ! function_exists( 'wp_json_encode' ) ) {
		return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
	}
	$encoded = wp_json_encode( array( $name => $payload ) );
	if ( ! is_string( $encoded ) || '' === $encoded ) {
		return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
	}
	try {
		$raw = skyphusion_worker_call( $encoded );
	} catch ( Throwable $error ) {
		unset( $error );
		return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
	}
	$decoded = json_decode( (string) $raw, true );
	if ( ! is_array( $decoded ) ) {
		return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
	}
	$ok = ! empty( $decoded['success'] );
	if ( array_key_exists( 'ok', $decoded ) && true === $decoded['ok'] ) {
		$ok = true;
	}
	if ( ! $ok ) {
		return new WP_Error( 'skyphusion_ai_embed', 'Vectorize did not accept the change.' );
	}
	return $decoded;
}

/**
 * Index and suffix from a Vectorize REST URL.
 *
 * An empty suffix is the collection, or one index. Those are control
 * plane. The binding cannot create or list indexes.
 *
 * @param string $url Absolute Vectorize URL.
 * @return array{index: string, suffix: string}|null
 */
function skyphusion_ai_vectorize_url_parts( $url ) {
	if ( function_exists( 'wp_parse_url' ) ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
	} else {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$path = parse_url( (string) $url, PHP_URL_PATH );
	}
	if ( ! is_string( $path ) ) {
		return null;
	}
	$matched = preg_match( '#/vectorize/v2/indexes(?:/([^/]+))?(?:/([^/]+))?$#', $path, $parts );
	if ( 1 !== $matched ) {
		return null;
	}
	$index  = isset( $parts[1] ) ? rawurldecode( (string) $parts[1] ) : '';
	$suffix = isset( $parts[2] ) ? rawurldecode( (string) $parts[2] ) : '';
	return array(
		'index'  => $index,
		'suffix' => $suffix,
	);
}

/**
 * Binding method for one data-plane URL, or null.
 *
 * Query, upsert, getByIds, and deleteByIds are data plane. Create,
 * list, info, and index delete are not. A URL for a different index
 * is not this binding.
 *
 * @param string $method HTTP method.
 * @param string $url    Absolute Vectorize URL.
 * @return string|null
 */
function skyphusion_ai_vectorize_bridge_op( $method, $url ) {
	if ( 'POST' !== strtoupper( (string) $method ) ) {
		return null;
	}
	$parts = skyphusion_ai_vectorize_url_parts( $url );
	if ( null === $parts ) {
		return null;
	}
	$map = array(
		'query'         => 'query',
		'upsert'        => 'upsert',
		'get_by_ids'    => 'getByIds',
		'delete_by_ids' => 'deleteByIds',
	);
	if ( ! isset( $map[ $parts['suffix'] ] ) ) {
		return null;
	}
	$config = skyphusion_ai_embed_config();
	$bound  = '';
	if ( isset( $config['index'] ) ) {
		$bound = skyphusion_ai_embed_index_name( (string) $config['index'] );
	}
	if ( '' === $bound || $parts['index'] !== $bound ) {
		return null;
	}
	return $map[ $parts['suffix'] ];
}

/**
 * Vectors from one NDJSON upsert body.
 *
 * @param string $body Request body.
 * @return array<int, array<string, mixed>>|null
 */
function skyphusion_ai_vectorize_ndjson_vectors( $body ) {
	$lines = preg_split( "/\r\n|\n|\r/", (string) $body );
	if ( ! is_array( $lines ) ) {
		return null;
	}
	$vectors = array();
	foreach ( $lines as $line ) {
		$line = trim( (string) $line );
		if ( '' === $line ) {
			continue;
		}
		$row = json_decode( $line, true );
		if ( ! is_array( $row ) || ! isset( $row['id'], $row['values'] ) || ! is_array( $row['values'] ) ) {
			return null;
		}
		$one = array(
			'id'     => (string) $row['id'],
			'values' => $row['values'],
		);
		if ( isset( $row['metadata'] ) && is_array( $row['metadata'] ) ) {
			$one['metadata'] = $row['metadata'];
		}
		$vectors[] = $one;
	}
	if ( array() === $vectors ) {
		return null;
	}
	return $vectors;
}

/**
 * Worker payload for one data-plane op, or null when the body is unusable.
 *
 * @param string $op            Binding method name.
 * @param string $body          Request body.
 * @param string $content_type  Content type.
 * @return array<string, mixed>|null
 */
function skyphusion_ai_vectorize_bridge_payload( $op, $body, $content_type ) {
	$payload = array(
		'op' => $op,
	);
	if ( 'upsert' === $op ) {
		$typed = (string) $content_type;
		$json  = false !== strpos( $typed, 'ndjson' ) || false !== strpos( $typed, 'json' );
		if ( ! $json ) {
			return null;
		}
		$vectors = skyphusion_ai_vectorize_ndjson_vectors( $body );
		if ( null === $vectors ) {
			return null;
		}
		$payload['vectors'] = $vectors;
		return $payload;
	}
	$decoded = json_decode( (string) $body, true );
	if ( ! is_array( $decoded ) ) {
		return null;
	}
	if ( 'query' === $op ) {
		if ( ! isset( $decoded['vector'] ) || ! is_array( $decoded['vector'] ) ) {
			return null;
		}
		$payload['vector'] = $decoded['vector'];
		if ( isset( $decoded['topK'] ) && is_numeric( $decoded['topK'] ) ) {
			$payload['topK'] = (int) $decoded['topK'];
		}
		if ( isset( $decoded['returnMetadata'] ) ) {
			$payload['returnMetadata'] = (string) $decoded['returnMetadata'];
		}
		return $payload;
	}
	if ( ! isset( $decoded['ids'] ) || ! is_array( $decoded['ids'] ) ) {
		return null;
	}
	$ids = array();
	foreach ( $decoded['ids'] as $id ) {
		$ids[] = (string) $id;
	}
	$payload['ids'] = $ids;
	return $payload;
}

/**
 * REST-shaped envelope from a Worker vectorize reply.
 *
 * Callers already read result.matches and a list of vectors. The bridge
 * keeps that shape so the rest of the plugin does not change.
 *
 * @param string               $op    Binding method name.
 * @param array<string, mixed> $reply Worker JSON.
 * @return array<string, mixed>
 */
function skyphusion_ai_vectorize_bridge_envelope( $op, $reply ) {
	if ( ! empty( $reply['success'] ) && isset( $reply['result'] ) ) {
		return $reply;
	}
	if ( 'query' === $op ) {
		$matches = array();
		if ( isset( $reply['matches'] ) && is_array( $reply['matches'] ) ) {
			$matches = $reply['matches'];
		} elseif ( isset( $reply['result']['matches'] ) && is_array( $reply['result']['matches'] ) ) {
			$matches = $reply['result']['matches'];
		}
		return array(
			'success' => true,
			'result'  => array(
				'matches' => $matches,
			),
		);
	}
	if ( 'getByIds' === $op ) {
		$vectors = null;
		if ( isset( $reply['vectors'] ) && is_array( $reply['vectors'] ) ) {
			$vectors = $reply['vectors'];
		} elseif ( isset( $reply['result'] ) && is_array( $reply['result'] ) ) {
			if ( isset( $reply['result']['vectors'] ) && is_array( $reply['result']['vectors'] ) ) {
				$vectors = $reply['result']['vectors'];
			} else {
				$vectors = $reply['result'];
			}
		}
		// A reply with no vector list gets no result, so it is not read as "not found".
		if ( null === $vectors ) {
			return array( 'success' => true );
		}
		return array(
			'success' => true,
			'result'  => $vectors,
		);
	}
	$result = array(
		'ok' => true,
	);
	if ( isset( $reply['result'] ) && is_array( $reply['result'] ) ) {
		$result = $reply['result'];
	}
	return array(
		'success' => true,
		'result'  => $result,
	);
}

/**
 * Data-plane call through the bridge, or null to keep the REST path.
 *
 * Null is only for a control-plane call, or another index, when a real
 * token is present. The stand-in token is never sent. Create and list
 * are not binding ops.
 *
 * @param string $method       HTTP method.
 * @param string $url          Absolute URL.
 * @param string $token        API token or the local stand-in.
 * @param string $body         Request body.
 * @param string $content_type Content type.
 * @return array<string, mixed>|WP_Error|null
 */
function skyphusion_ai_vectorize_via_bridge( $method, $url, $token, $body, $content_type ) {
	$op = skyphusion_ai_vectorize_bridge_op( $method, $url );
	if ( null === $op ) {
		if ( skyphusion_ai_bridge_token_is( $token ) ) {
			return new WP_Error( 'skyphusion_ai_embed', 'Vectorize did not accept the change.' );
		}
		return null;
	}
	$payload = skyphusion_ai_vectorize_bridge_payload( $op, $body, $content_type );
	if ( null === $payload ) {
		return new WP_Error( 'skyphusion_ai_embed', 'Vectorize did not accept the change.' );
	}
	$reply = skyphusion_ai_worker_op( 'vectorize', $payload );
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	return skyphusion_ai_vectorize_bridge_envelope( $op, $reply );
}

/**
 * Workers AI embeddings through the aiEmbed op. No token is sent.
 *
 * The neuron budget still applies. The return shape matches the REST helper.
 *
 * @param array<int, string> $texts Texts to embed.
 * @return array<int, array<int, float>>|WP_Error
 */
function skyphusion_ai_bridge_embeddings( $texts ) {
	$body = skyphusion_ai_provider_embeddings_body( $texts );
	if ( empty( $body['text'] ) ) {
		return new WP_Error( 'cloudflare_ai_embeddings', __( 'Add the Cloudflare account ID and API token before embedding text.', 'skyphusion-ai' ) );
	}
	if ( function_exists( 'skyphusion_ai_neuron_refusal' ) ) {
		$refusal = skyphusion_ai_neuron_refusal();
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}
	}
	if ( function_exists( 'skyphusion_ai_tool_refusal' ) ) {
		$tool = skyphusion_ai_tool_refusal( 'embeddings' );
		if ( is_wp_error( $tool ) ) {
			return $tool;
		}
	}
	$model = '@cf/baai/bge-large-en-v1.5';
	if ( function_exists( 'skyphusion_ai_provider_embeddings_model' ) ) {
		$model = skyphusion_ai_provider_embeddings_model();
	}
	$reply = skyphusion_ai_worker_op(
		'aiEmbed',
		array(
			'model' => $model,
			'text'  => $body['text'],
		)
	);
	if ( is_wp_error( $reply ) ) {
		if ( function_exists( 'skyphusion_ai_neuron_record' ) ) {
			skyphusion_ai_neuron_record( 'embeddings', $model, $reply );
		}
		return new WP_Error( 'cloudflare_ai_embeddings_unreached', __( 'The site could not reach Cloudflare.', 'skyphusion-ai' ) );
	}
	$decoded = $reply;
	if ( isset( $reply['data'] ) && is_array( $reply['data'] ) && ! isset( $reply['result'] ) ) {
		$decoded = array(
			'success' => true,
			'result'  => array(
				'data' => $reply['data'],
			),
		);
	}
	if ( function_exists( 'skyphusion_ai_neuron_record' ) ) {
		skyphusion_ai_neuron_record( 'embeddings', $model, $decoded );
	}
	$vectors = skyphusion_ai_provider_read_embeddings( $decoded );
	if ( array() === $vectors ) {
		return new WP_Error( 'cloudflare_ai_embeddings_unreached', __( 'The site could not reach Cloudflare.', 'skyphusion-ai' ) );
	}
	return $vectors;
}

/**
 * Mark the pre-provisioned index ready. No create request is sent.
 *
 * A binding cannot create or list an index. The WfP provisioner already
 * created it. A model with no preset stays blocked, as it does on REST.
 *
 * @param array<string, mixed> $config Saved choices.
 * @param string               $model  Embeddings model id.
 * @return array{state: string}
 */
function skyphusion_ai_embed_ensure_bridge( $config, $model ) {
	$body = skyphusion_ai_embed_create_body( (string) $config['index'], $model );
	if ( null === $body ) {
		return array( 'state' => 'blocked' );
	}
	$config['created'] = 1;
	$config['enabled'] = 1;
	$config['model']   = $model;
	if ( function_exists( 'update_option' ) ) {
		update_option( skyphusion_ai_embed_option_name(), $config, false );
	}
	skyphusion_ai_embed_schema_mark();
	return array( 'state' => 'ready' );
}

/**
 * Account id and token from the same places as Workers AI.
 *
 * When the bridge is on and no real token is stored, the return is a
 * local stand-in so callers can proceed. The stand-in is not sent.
 *
 * @return array{account_id: string, token: string}
 */
function skyphusion_ai_embed_credentials() {
	$settings = array();
	if ( function_exists( 'skyphusion_ai_settings' ) ) {
		$settings = skyphusion_ai_settings();
	}
	$account = '';
	if ( isset( $settings['account_id'] ) ) {
		$account = (string) $settings['account_id'];
	}
	$key = '';
	if ( function_exists( 'skyphusion_ai_provider_connector_key' ) ) {
		$key = skyphusion_ai_provider_connector_key();
	}
	if ( ! function_exists( 'skyphusion_ai_provider_resolve_credentials' ) ) {
		$resolved = array(
			'account_id' => '',
			'token'      => '',
		);
	} else {
		$resolved = skyphusion_ai_provider_resolve_credentials( $key, $account );
	}
	if ( ! skyphusion_ai_cf_bridge_on() ) {
		return $resolved;
	}
	if ( '' !== $resolved['account_id'] && '' !== $resolved['token'] ) {
		return $resolved;
	}
	if ( '' === $resolved['account_id'] ) {
		$resolved['account_id'] = skyphusion_ai_bridge_account_id();
	}
	$resolved['token'] = skyphusion_ai_bridge_token();
	return $resolved;
}

/**
 * Vectorize URL on the account API. The gateway host is not used.
 *
 * @param string $account Account id.
 * @param string $index   Index name. Empty for the collection URL.
 * @param string $suffix  Path after the index name.
 * @return string
 */
function skyphusion_ai_vectorize_url( $account, $index, $suffix ) {
	$account = skyphusion_ai_provider_account_id( $account );
	if ( '' === $account ) {
		return '';
	}
	// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Vectorize API host, not a remote asset.
	$url   = 'https://api.cloudflare.com/client/v4/accounts/' . $account . '/vectorize/v2/indexes';
	$index = skyphusion_ai_embed_index_name( $index );
	if ( '' === $index ) {
		return $url;
	}
	$url   .= '/' . rawurlencode( $index );
	$suffix = trim( (string) $suffix, '/' );
	if ( '' !== $suffix ) {
		$url .= '/' . $suffix;
	}
	return $url;
}

/**
 * True when a reply says that the index does not exist.
 *
 * Vectorize answers 404 with code 3000 for a name it does not have, and 410
 * with code 3005 for an index that was deleted. No other reply proves it.
 *
 * @param int   $status  HTTP status.
 * @param mixed $decoded Decoded body.
 * @return bool
 */
function skyphusion_ai_vectorize_no_index( $status, $decoded ) {
	$codes = array(
		404 => 3000,
		410 => 3005,
	);
	if ( ! isset( $codes[ $status ] ) || ! is_array( $decoded ) || ! isset( $decoded['errors'][0]['code'] ) ) {
		return false;
	}
	return (int) $decoded['errors'][0]['code'] === $codes[ $status ];
}

/**
 * True when an index that is there does not take requests yet.
 *
 * For some seconds after an index is made, Vectorize can answer 410 with code
 * 40027. The same index can answer the next request, so this reply does not
 * prove that an index is gone.
 *
 * @param int   $status  HTTP status.
 * @param mixed $decoded Decoded body.
 * @return bool
 */
function skyphusion_ai_vectorize_not_ready( $status, $decoded ) {
	return 410 === $status && is_array( $decoded ) && isset( $decoded['errors'][0]['code'] ) && 40027 === (int) $decoded['errors'][0]['code'];
}

/**
 * One Vectorize call. The token stays in the header.
 *
 * @param string $method       HTTP method.
 * @param string $url          Absolute URL.
 * @param string $token        API token.
 * @param string $body         Request body.
 * @param string $content_type Content type.
 * @return array<string, mixed>|WP_Error
 */
function skyphusion_ai_vectorize_request( $method, $url, $token, $body, $content_type ) {
	if ( skyphusion_ai_embed_hold_stops( $method, $url ) ) {
		return skyphusion_ai_embed_hold_error();
	}
	if ( skyphusion_ai_cf_bridge_on() ) {
		$bridged = skyphusion_ai_vectorize_via_bridge( $method, $url, $token, $body, $content_type );
		if ( null !== $bridged ) {
			return $bridged;
		}
	}
	if ( '' === $url || '' === $token ) {
		return new WP_Error( 'skyphusion_ai_embed', 'Add the Cloudflare account ID and API token before embedding text.' );
	}
	$args = array(
		'method'      => $method,
		'timeout'     => 20,
		'redirection' => 0,
		'headers'     => array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => $content_type,
		),
		'body'        => $body,
	);
	if ( ! function_exists( 'wp_remote_request' ) ) {
		return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
	}
	$response = wp_remote_request( $url, $args );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
	}
	$status  = (int) wp_remote_retrieve_response_code( $response );
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( $status < 200 || $status >= 300 || ! is_array( $decoded ) || empty( $decoded['success'] ) ) {
		$code = skyphusion_ai_vectorize_no_index( $status, $decoded ) ? 'skyphusion_ai_embed_no_index' : 'skyphusion_ai_embed';
		if ( 409 === $status ) {
			$code = 'skyphusion_ai_embed_name_taken';
		} elseif ( skyphusion_ai_vectorize_not_ready( $status, $decoded ) ) {
			$code = 'skyphusion_ai_embed_not_ready';
		}
		return new WP_Error( $code, 'Vectorize did not accept the change.' );
	}
	return $decoded;
}

/**
 * Create the index once, when the model has a preset.
 *
 * The state wait says that this site made the index less than two minutes ago
 * and a read does not find it yet.
 *
 * @param array<string, mixed> $config Saved choices.
 * @return array{state: string}
 */
function skyphusion_ai_embed_ensure( $config ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return array( 'state' => 'hold' );
	}
	$model = '@cf/baai/bge-large-en-v1.5';
	if ( function_exists( 'skyphusion_ai_provider_embeddings_model' ) ) {
		$model = skyphusion_ai_provider_embeddings_model();
	}
	$created = ! empty( $config['created'] );
	if ( $created && ( ! isset( $config['model'] ) || $config['model'] !== $model ) ) {
		return array( 'state' => 'blocked' );
	}
	if ( skyphusion_ai_cf_bridge_on() ) {
		return $created ? array( 'state' => 'ready' ) : skyphusion_ai_embed_ensure_bridge( $config, $model );
	}
	$account = skyphusion_ai_embed_account();
	$token   = skyphusion_ai_embed_credentials()['token'];
	$index   = (string) $config['index'];
	if ( '' === $account || '' === $token ) {
		return array( 'state' => 'blocked' );
	}
	$taken = false;
	$made  = false;
	$empty = false;
	$proof = skyphusion_ai_embed_index_proof( $account, $index, $model, $token, true );
	// Each store asks for its own proof, so a read that fails does not end a pass.
	if ( 'unread' === $proof && skyphusion_ai_embed_index_confirmed( $config ) ) {
		return array( 'state' => 'ready' );
	}
	// For some seconds after a create, a read can still say that there is no index.
	if ( 'gone' === $proof && skyphusion_ai_embed_index_is_new( $account, $index ) ) {
		return array( 'state' => 'wait' );
	}
	if ( 'gone' === $proof ) {
		$body = skyphusion_ai_embed_create_body( $index, $model );
		if ( null === $body ) {
			return array( 'state' => 'blocked' );
		}
		// The new index is empty, so every post must be stored again. This comes before the
		// create, because the reply can be lost. Each place stays, so its removal is still sent.
		// A post that is done is not listed again, so a new try goes on with the rest.
		$after = 0;
		do {
			$ids = skyphusion_ai_embed_hashed_ids( $after );
			if ( null === $ids ) {
				return array( 'state' => 'blocked' );
			}
			foreach ( $ids as $post_id ) {
				$after = $post_id;
				skyphusion_ai_embed_unhash( $post_id, $account, $index );
			}
			$more = 200 === count( $ids );
			skyphusion_ai_embed_forget_batch();
		} while ( $more );
		if ( $created ) {
			skyphusion_ai_embed_cursor_start();
		}
		$result = skyphusion_ai_vectorize_request( 'POST', skyphusion_ai_vectorize_url( $account, '', '' ), $token, (string) wp_json_encode( $body ), 'application/json' );
		$made   = ! is_wp_error( $result );
		$taken  = ! $made && skyphusion_ai_embed_error_is( $result, 'name_taken' );
		if ( $made ) {
			skyphusion_ai_embed_pin_save( $account, $index, skyphusion_ai_embed_reply_time( $result ) );
		}
		// Another request, or another site, can make the index first.
		$proof = $made ? 'ours' : skyphusion_ai_embed_index_proof( $account, $index, $model, $token, true );
		// The reply to a create can be lost. No read can show that this call made the index, but
		// an index with no entry holds no older entry. A count that cannot be read keeps the notice.
		if ( ! $created && ! $made && 'ours' === $proof ) {
			$info  = skyphusion_ai_vectorize_request( 'GET', skyphusion_ai_vectorize_url( $account, $index, 'info' ), $token, '', 'application/json' );
			$empty = ! is_wp_error( $info ) && isset( $info['result']['vectorCount'] ) && 0 === (int) $info['result']['vectorCount'];
		}
	}
	if ( 'ours' !== $proof ) {
		return array(
			'state'  => 'blocked',
			'reason' => skyphusion_ai_embed_name_reason( $taken, $proof ),
		);
	}
	// The settings can change while Cloudflare answers.
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( skyphusion_ai_embed_option_name(), 'options' );
	}
	$config = skyphusion_ai_embed_config();
	if ( $index !== (string) $config['index'] ) {
		return array( 'state' => 'blocked' );
	}
	$config['account']      = $account;
	$config['account_seen'] = '';
	if ( '1' === (string) get_option( 'skyphusion_ai_embed_note_due', '0' ) ) {
		update_option( 'skyphusion_ai_embed_note_due', '0', true );
	}
	// An index that was there before may hold older entries, so the rebuild notice shows.
	if ( ! $created && ! $made && ! $empty && function_exists( 'delete_option' ) ) {
		delete_option( skyphusion_ai_embed_schema_option() );
	}
	if ( ! $created ) {
		$config['created'] = 1;
		$config['enabled'] = 1;
		$config['model']   = $model;
	}
	update_option( skyphusion_ai_embed_option_name(), $config, false );
	// A change of account is not a rebuild, so only a first create marks the schema.
	if ( ! $created && ( $made || $empty ) ) {
		skyphusion_ai_embed_schema_mark();
	}
	return array( 'state' => 'ready' );
}

/**
 * True when the index was made or found on the account that is saved now.
 *
 * A binding needs no account.
 *
 * @param array<string, mixed> $config Embedding config.
 * @return bool
 */
function skyphusion_ai_embed_index_confirmed( $config ) {
	if ( empty( $config['created'] ) ) {
		return false;
	}
	if ( skyphusion_ai_cf_bridge_on() ) {
		return true;
	}
	$account = skyphusion_ai_embed_account();
	return '' !== $account && isset( $config['account'] ) && $config['account'] === $account;
}

/**
 * Mark at an update that the account in use is still to be noted.
 *
 * An install from 0.9.1 saves no account until the next run. The update step
 * runs before the Connectors key can be read, so it reads no account. The
 * flag is autoloaded, and it is kept as 0 when nothing is due, so the check
 * on each request is an autoloaded read.
 *
 * @return void
 */
function skyphusion_ai_embed_note_due() {
	$config = skyphusion_ai_embed_config();
	$due    = ! empty( $config['created'] ) && '' === $config['account'] && '' === $config['account_seen'];
	update_option( 'skyphusion_ai_embed_note_due', $due ? '1' : '0', true );
}

/**
 * Note the account in use, when an update left that due.
 *
 * WordPress 7.0 and later pass the saved Connectors keys to the AI Client on
 * init at priority 20 (_wp_connectors_pass_default_keys_to_ai_client in
 * wp-includes/connectors.php), so this runs on init at priority 21. That is
 * before admin_init, admin-post, REST, WP-CLI commands and cron events. The
 * note is not the saved account, so the next run still reads the index. With
 * no readable account, the next request tries again.
 *
 * @return void
 */
function skyphusion_ai_embed_take_account_note() {
	if ( '1' !== (string) get_option( 'skyphusion_ai_embed_note_due', '0' ) || skyphusion_ai_embed_site_hold() ) {
		return;
	}
	$config = skyphusion_ai_embed_config();
	if ( ! empty( $config['created'] ) && '' === $config['account'] && '' === $config['account_seen'] ) {
		$account = skyphusion_ai_embed_account();
		if ( '' === $account ) {
			return;
		}
		$config['account_seen'] = $account;
		update_option( skyphusion_ai_embed_option_name(), $config, false );
	}
	update_option( 'skyphusion_ai_embed_note_due', '0', true );
}

/**
 * True when the index in use now may be read by id, written and deleted by name.
 *
 * An index name alone is not proof: another site can use the same name. A
 * record with no account is from 0.9.1, before the next run saves one. The
 * account noted after the update stands in for it then. Both are empty only
 * while no account can be read, or with no update step, and the answer is yes.
 *
 * @param array<string, mixed> $config Embedding config.
 * @return bool
 */
function skyphusion_ai_embed_index_ours( $config ) {
	if ( empty( $config['created'] ) ) {
		return false;
	}
	if ( skyphusion_ai_cf_bridge_on() ) {
		return true;
	}
	$known = (string) ( $config['account'] ?? '' );
	if ( '' === $known ) {
		$known = (string) ( $config['account_seen'] ?? '' );
	}
	return '' === $known || skyphusion_ai_embed_account() === $known;
}

/**
 * Text for a delete of an index that may belong to another site.
 *
 * @return string
 */
function skyphusion_ai_embed_not_ours_text() {
	return __( 'The index was not deleted. The plugin cannot confirm that the index with this name on the saved Cloudflare account belongs to this site. If no other site uses it, delete it in the Cloudflare dashboard.', 'skyphusion-ai' );
}

/**
 * Why this site cannot use an index name.
 *
 * After a delete, Cloudflare can refuse the name while a read finds no index.
 * That does not show an index of another site.
 *
 * @param bool   $taken True when Cloudflare refused to make the index because of its name.
 * @param string $proof Answer of skyphusion_ai_embed_index_proof() after that.
 * @return string name_taken, name_busy or empty.
 */
function skyphusion_ai_embed_name_reason( $taken, $proof ) {
	if ( $taken && 'gone' === $proof ) {
		return 'name_busy';
	}
	return $taken || 'foreign' === $proof ? 'name_taken' : '';
}

/**
 * Text for one of these reasons.
 *
 * @param string $reason name_taken or name_busy.
 * @return string
 */
function skyphusion_ai_embed_name_text( $reason ) {
	if ( 'name_busy' === $reason ) {
		return __( 'Cloudflare does not accept this index name yet. This can happen for some minutes after a delete. Wait and run again, or save an index name that was never used.', 'skyphusion-ai' );
	}
	return skyphusion_ai_embed_name_taken_text();
}

/**
 * Text for an index name that this site cannot use.
 *
 * @return string
 */
function skyphusion_ai_embed_name_taken_text() {
	$text = __( 'An index with this name is already in use on this Cloudflare account, and the plugin cannot confirm that it belongs to this site. Each site needs its own index name. Save another index name. If no other site uses the index, you can delete it in the Cloudflare dashboard instead.', 'skyphusion-ai' );
	if ( skyphusion_ai_embed_worker_in_use() ) {
		$text .= ' ' . __( 'Before you save another name, remove the assistant Worker.', 'skyphusion-ai' );
	}
	return $text;
}

/**
 * Public http address, or an empty string.
 *
 * A page image can be longer than a post address, so the caller sets the cap.
 *
 * @param string $url   Raw address.
 * @param int    $limit Longest address to keep.
 * @return string
 */
function skyphusion_ai_embed_public_url( $url, $limit = 200 ) {
	$url = trim( $url );
	if ( '' === $url || preg_match( '/\s/', $url ) ) {
		return '';
	}
	if ( function_exists( 'wp_parse_url' ) ) {
		$parts = wp_parse_url( $url );
	} else {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$parts = parse_url( $url );
	}
	if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return '';
	}
	if ( ! isset( $parts['scheme'] ) || ! isset( $parts['host'] ) ) {
		return '';
	}
	$scheme = strtolower( (string) $parts['scheme'] );
	if ( 'https' !== $scheme && 'http' !== $scheme ) {
		return '';
	}
	$limit = (int) $limit;
	if ( 1 > $limit ) {
		$limit = 200;
	}
	if ( strlen( $url ) > $limit ) {
		return '';
	}
	return $url;
}

/**
 * The key of this site: host, port and path of the saved Site Address.
 *
 * It does not use home_url(), which other plugins change for each request.
 * WP_HOME and the option_home filter change the saved value too. Where they
 * follow the request host, the key does.
 *
 * @return string Empty when the saved address has no host that can be read.
 */
function skyphusion_ai_embed_site_key() {
	if ( ! function_exists( 'get_option' ) || ! function_exists( 'skyphusion_ai_worker_site_key' ) ) {
		return '';
	}
	$home = trim( (string) get_option( 'home', '' ) );
	if ( '' !== $home && false === strpos( $home, '://' ) ) {
		$home = 'http://' . $home;
	}
	return skyphusion_ai_worker_site_key( $home );
}

/**
 * True when the host of a site key is not ASCII. A server with no intl makes
 * such a key, and another server gives the same site another one.
 *
 * @param string $key Site key.
 * @return bool
 */
function skyphusion_ai_embed_key_is_unicode( $key ) {
	return 1 === preg_match( '#\A[^/]*[\x80-\xFF]#', (string) $key );
}

/**
 * True when one stored entry belongs to this site.
 *
 * The key in the entry decides. An entry with no key is judged by its
 * address. An entry that cannot be judged is not this site's.
 *
 * @param mixed $metadata Metadata of one stored entry.
 * @return bool
 */
function skyphusion_ai_embed_row_is_ours( $metadata ) {
	$own = skyphusion_ai_embed_site_key();
	if ( '' === $own || ! is_array( $metadata ) ) {
		return false;
	}
	if ( isset( $metadata['site'] ) && is_string( $metadata['site'] ) && '' !== $metadata['site'] && ! skyphusion_ai_embed_key_is_unicode( $own ) ) {
		return $metadata['site'] === $own;
	}
	$url = isset( $metadata['url'] ) ? (string) $metadata['url'] : '';
	// The Worker resolves dot segments and reads a backslash as a slash, so neither is judged here.
	$path = (string) strtok( $url, '?#' );
	if ( false !== strpos( $path, '\\' ) || 1 === preg_match( '#/(?:\.|%2e){1,2}(?=/|\z)#i', $path ) ) {
		return false;
	}
	// An address that is not a plain web address gives an empty key, which matches nothing.
	$key = skyphusion_ai_worker_site_key( $url );
	return $key === $own || 0 === strpos( $key, $own . '/' );
}

/**
 * Metadata stored beside the vector. The post body is not included.
 *
 * @param array<string, mixed> $post One post.
 * @return array<string, string|int>
 */
function skyphusion_ai_embed_metadata( $post ) {
	$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
	$title   = '';
	if ( isset( $post['post_title'] ) && is_string( $post['post_title'] ) ) {
		$title = trim( $post['post_title'] );
	}
	if ( strlen( $title ) > 200 ) {
		$title = substr( $title, 0, 200 );
	}
	$type = isset( $post['post_type'] ) ? (string) $post['post_type'] : '';
	$url  = '';
	if ( function_exists( 'get_permalink' ) ) {
		$url = skyphusion_ai_embed_public_url( (string) get_permalink( $post_id ) );
	}
	$metadata = array(
		'post_id'   => (string) $post_id,
		'post_type' => $type,
		'title'     => $title,
	);
	if ( '' !== $url ) {
		$metadata['url'] = $url;
	}
	$site = skyphusion_ai_embed_site_key();
	if ( '' !== $site && ! skyphusion_ai_embed_key_is_unicode( $site ) ) {
		$metadata['site'] = $site;
	}
	$term_line = skyphusion_ai_embed_term_line( $post );
	if ( '' !== $term_line ) {
		$metadata['terms'] = $term_line;
	}
	if ( 'product' === $type && function_exists( 'skyphusion_ai_assistant_product_meta' ) ) {
		$product_meta = skyphusion_ai_assistant_product_meta( $post_id );
		foreach ( array( 'image', 'sku', 'stock_status', 'count' ) as $key ) {
			if ( ! array_key_exists( $key, $product_meta ) ) {
				continue;
			}
			$metadata[ $key ] = $product_meta[ $key ];
		}
	}
	return $metadata;
}

/**
 * Categories and tags stored beside the vector.
 *
 * The line is empty when the post has none. A page view does not call this.
 * A row made from a WP_Post carries no categories or tags key, so the names
 * come from the term API by post type (issue #203).
 *
 * @param array<string, mixed> $post One post.
 * @return string
 */
function skyphusion_ai_embed_term_line( $post ) {
	$names = array();
	foreach ( array( 'categories', 'tags' ) as $bucket ) {
		if ( ! isset( $post[ $bucket ] ) || ! is_array( $post[ $bucket ] ) ) {
			continue;
		}
		foreach ( $post[ $bucket ] as $name ) {
			$name = trim( (string) $name );
			if ( '' === $name || 40 < strlen( $name ) || in_array( $name, $names, true ) ) {
				continue;
			}
			$names[] = $name;
			if ( 8 <= count( $names ) ) {
				return implode( ', ', $names );
			}
		}
	}
	if ( array() !== $names ) {
		return implode( ', ', $names );
	}
	foreach ( skyphusion_ai_embed_api_terms( $post, 'name' ) as $name ) {
		$name = trim( (string) $name );
		if ( '' === $name || 40 < strlen( $name ) || in_array( $name, $names, true ) ) {
			continue;
		}
		$names[] = $name;
		if ( 8 <= count( $names ) ) {
			break;
		}
	}
	return implode( ', ', $names );
}

/**
 * Remove every entry of one post that can be removed now.
 *
 * A place in the saved account is deleted. A place in another account, and
 * a 0.9.1 entry that is not in this index, move to the kept removals, which
 * stay after the post is deleted. A request that fails leaves the record. A
 * place leaves the record only when its kept removal can be read back.
 *
 * @param int                       $post_id     Post id.
 * @param array<string, mixed>      $config      Saved choices.
 * @param array<string, string>     $credentials Account id and token.
 * @param array<string, mixed>|null $row         One kept removal with no account, or null.
 * @param bool                      $keep_other_site True to leave a place that holds another site key.
 * @return array<string, mixed> State removed, kept (nothing failed, but not all is removed), other_site
 *                              (only places of another site are left), or blocked.
 */
function skyphusion_ai_embed_remove( $post_id, $config, $credentials, $row = null, $keep_other_site = false ) {
	$account = skyphusion_ai_provider_account_id( $credentials['account_id'] );
	$index   = (string) $config['index'];
	$key     = skyphusion_ai_embed_place_key( $account, $index );
	$name    = skyphusion_ai_embed_pending_name( $post_id, '', $index );
	if ( isset( $row['name'] ) ) {
		$name = (string) $row['name'];
	}
	$places    = skyphusion_ai_embed_places( $post_id );
	$before    = $places;
	$recorded  = array() !== $places;
	$places    = skyphusion_ai_embed_with_unknown( $places, skyphusion_ai_embed_pending_read( $name ) );
	$kept_here = skyphusion_ai_embed_pending_count( $post_id, $account, $index );
	// Nothing was ever sent for this post, so a new removal has nothing to take out.
	$unsent = 1 > $kept_here && array() === skyphusion_ai_embed_pending_read( $name ) && skyphusion_ai_embed_unsent( $post_id );
	// A failed store with no place may hold as many passages as the text makes.
	$sent = ! $recorded && skyphusion_ai_embed_failed( $post_id ) ? skyphusion_ai_embed_current_passages( $post_id ) : 0;
	$ours = skyphusion_ai_embed_index_ours( $config );
	// With no record, an entry under this name can be of another site, so it is read first.
	$named = 0 < $kept_here;
	if ( 0 > skyphusion_ai_embed_place_at( $places, $account, $index ) && ( 0 < $kept_here || ( array() === $places && ! $unsent && ( $ours || skyphusion_ai_embed_failed( $post_id ) ) ) ) ) {
		$places[] = array(
			'account' => $named ? $account : '',
			'index'   => $named ? $index : '',
			'count'   => max( 1, $kept_here, $sent ),
			'hash'    => '',
			'absent'  => array(),
			'at'      => '',
		);
	}
	$blocked   = false;
	$unreached = false;
	$kept      = false;
	$deleted   = false;
	$sent_to   = array();
	$others    = 0;
	foreach ( $places as $at => $place ) {
		// Another site, such as the original of a copy, stored these entries (issue 345).
		if ( $keep_other_site && skyphusion_ai_embed_other_site_key( $place ) ) {
			++$others;
			continue;
		}
		if ( '' === $place['account'] ) {
			if ( '' === $account ) {
				skyphusion_ai_embed_pending_write( $post_id, '', $index, $place['count'], $place['absent'], $name );
				$blocked = true;
				continue;
			}
			// The row waits until the index in use is known to be ours.
			if ( ! $ours ) {
				if ( ! skyphusion_ai_embed_pending_write( $post_id, '', $index, $place['count'], $place['absent'], $name ) ) {
					$blocked = true;
					continue;
				}
				$kept = true;
				unset( $places[ $at ] );
				continue;
			}
			$result = '';
			$seek   = isset( $place['seek'] ) ? $place['seek'] : array();
			if ( ! in_array( $key, $place['absent'], true ) ) {
				$until = skyphusion_ai_embed_read_until();
				do {
					$here   = skyphusion_ai_embed_ids_here( $post_id, $place['count'], $account, $index, $credentials['token'], $seek, $until );
					$result = '';
					if ( array() !== $here['ids'] ) {
						$result = skyphusion_ai_embed_delete_ids( $here['ids'], $account, $index, $credentials['token'], $post_id );
						// The position stays, so the next try reads these ids again.
						if ( 'removed' !== $result ) {
							break;
						}
						$deleted       = true;
						$place['hash'] = '';
					}
					$seek = $here['seek'];
				} while ( ! $here['done'] && null === $here['error'] && $until > skyphusion_ai_embed_clock() );
				// With the delete passed or not needed, the reads decide the state.
				if ( '' === $result || 'removed' === $result ) {
					if ( null !== $here['error'] ) {
						$result    = 'failed';
						$unreached = $unreached || skyphusion_ai_embed_unreached( $here['error'] );
					} elseif ( ! $here['done'] ) {
						$result = 'unfinished';
					} else {
						$result = $seek['found'] ? 'removed' : '';
					}
				}
			}
			unset( $place['seek'] );
			if ( ! empty( $seek['next'] ) && '' !== $result && 'removed' !== $result && 'missing' !== $result ) {
				$place['seek'] = $seek;
			}
			$places[ $at ] = $place;
			// A removal with no clear answer may have been applied.
			if ( 'refused' === $result || 'unreached' === $result || 'partial' === $result ) {
				$place['hash'] = '';
				$places[ $at ] = $place;
			}
			if ( 'removed' === $result || 'missing' === $result ) {
				skyphusion_ai_embed_removal_forget( $name );
				$deleted         = true;
				$sent_to[ $key ] = true;
				unset( $places[ $at ] );
				continue;
			}
			if ( '' === $result ) {
				$place['absent'] = array_values( array_unique( array_merge( $place['absent'], array( $key ) ) ) );
				if ( ! skyphusion_ai_embed_pending_write( $post_id, '', $index, $place['count'], $place['absent'], $name, null, array() ) ) {
					$blocked = true;
					continue;
				}
				$kept = true;
				unset( $places[ $at ] );
				continue;
			}
			$unreached = $unreached || 'unreached' === $result;
			$blocked   = true;
			skyphusion_ai_embed_pending_write( $post_id, '', $index, $place['count'], $place['absent'], $name, null, isset( $place['seek'] ) ? $place['seek'] : array() );
			continue;
		}
		$count   = max( $place['count'], skyphusion_ai_embed_pending_count( $post_id, $place['account'], $place['index'] ) );
		$open    = skyphusion_ai_embed_store_open( $post_id, $place['account'], $place['index'], isset( $before[ $at ] ) ? $place : null );
		$result  = skyphusion_ai_embed_delete_passages( $post_id, $count, $place['account'], $place['index'], $credentials['token'] );
		$written = 'missing' !== $result && ( 'removed' !== $result || $open );
		$waits   = $written && skyphusion_ai_embed_pending_write( $post_id, $place['account'], $place['index'], $count, array(), '', 'removed' !== $result && $open );
		if ( 'removed' === $result || 'missing' === $result ) {
			$deleted = true;

			$sent_to[ skyphusion_ai_embed_place_key( $place['account'], $place['index'] ) ] = true;
			// A store of a place with no hash can still arrive, so one more delete waits.
			// It does not wait when only a removal that failed made the hash empty.
			// That one finds no recorded place, and it ends the row.
			if ( $written && ! $waits ) {
				$blocked = true;
				continue;
			}
			if ( ! $written ) {
				skyphusion_ai_embed_removal_forget( skyphusion_ai_embed_pending_name( $post_id, $place['account'], $place['index'] ) );
			}
			unset( $places[ $at ] );
			continue;
		}
		// The same here: the entry may be gone, so it is stored again.
		if ( 'held' !== $result ) {
			if ( '' !== $place['hash'] ) {
				$places[ $at ]['emptied'] = true;
			}
			$places[ $at ]['hash'] = '';
		}
		// A request that was not sent does not fail. The row waits for its account.
		if ( 'held' === $result && '' !== $account && $waits ) {
			$kept = true;
			unset( $places[ $at ] );
			continue;
		}
		$unreached = $unreached || 'unreached' === $result;
		$blocked   = true;
	}
	if ( $deleted ) {
		skyphusion_ai_embed_removal_stamp();
	}
	if ( $blocked ) {
		// A removal that changed no place writes no place.
		if ( $recorded && $places !== $before ) {
			skyphusion_ai_embed_places_save( $post_id, $places, $before );
		}
		return array(
			'state'     => 'blocked',
			'unreached' => $unreached,
			'others'    => $others,
		);
	}
	// Only places of another site are left.
	skyphusion_ai_embed_places_save( $post_id, array_values( $places ), $before );
	// A place that another request saved in the meantime keeps its record. Its store can
	// arrive after the delete, so one more delete of that place waits.
	$stored = skyphusion_ai_embed_places_stored( $post_id );
	foreach ( $stored as $place ) {
		if ( isset( $sent_to[ skyphusion_ai_embed_place_key( $place['account'], $place['index'] ) ] ) ) {
			skyphusion_ai_embed_pending_write( $post_id, $place['account'], $place['index'], $place['count'] );
		}
	}
	if ( array() === $stored ) {
		skyphusion_ai_embed_hash_set( $post_id, '' );
		skyphusion_ai_embed_part_set( $post_id, 0 );
		skyphusion_ai_embed_fail_set( $post_id, false );
	}
	$state = $kept ? 'kept' : 'removed';
	if ( 0 < $others && ! $kept && ! $deleted ) {
		$state = 'other_site';
	}
	return array(
		'state'  => $state,
		'others' => $others,
	);
}

/**
 * Delete the passages of one post from one index.
 *
 * @param int    $post_id Post id.
 * @param int    $count   Stored passage count.
 * @param string $account Recorded account id.
 * @param string $index   Recorded index name.
 * @param string $token   API token.
 * @return string removed, missing (no such index), refused, unreached, or held (not sent).
 */
function skyphusion_ai_embed_delete_passages( $post_id, $count, $account, $index, $token ) {
	return skyphusion_ai_embed_delete_ids( skyphusion_ai_embed_passage_ids( $post_id, $count ), $account, $index, $token, $post_id );
}

/**
 * The most ids that Vectorize accepts in one delete by id. Measured on a live
 * account on 2026-12-30 (UTC): 101 ids get HTTP 400, code 40007 (issue 408).
 */
const SKYPHUSION_AI_EMBED_DELETE_IDS = 100;

/**
 * The one vector delete of the plugin.
 *
 * The request goes to the saved account in use now. A record only decides
 * whether it is sent: not for another account, and not for an index name
 * that fails the name rule.
 *
 * The ids go in groups, the highest passage first. A group that does not pass
 * stops the delete. A call also stops when its time is used, and always sends
 * one group. The record of the accepted groups lets the next call go on there.
 *
 * The record is used only for a list of more than one group with no gap. Each
 * call claims it with a new value, and changes it only while it holds that
 * value. So a store or another delete stops the recording of this call.
 *
 * @param array<int, string> $ids     Vector ids, made from the post id.
 * @param string             $account Recorded account id.
 * @param string             $index   Recorded index name.
 * @param string             $token   API token.
 * @param int                $post_id Post id.
 * @return string removed (every group passed), missing (no such index), refused, unreached,
 *                partial (the time is used and groups are left), or held (not sent).
 */
function skyphusion_ai_embed_delete_ids( $ids, $account, $index, $token, $post_id ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return 'held';
	}
	$saved = skyphusion_ai_embed_account();
	if ( '' === $saved || $saved !== $account || '' === skyphusion_ai_embed_index_name( $index ) ) {
		// To remove a record is safe at any time. It costs at most a repeat of groups.
		skyphusion_ai_embed_sent_drop( $post_id, $account, $index );
		return 'held';
	}
	$ids  = array_values( $ids );
	$name = skyphusion_ai_embed_sent_name( $post_id, $account, $index );
	$db   = skyphusion_ai_embed_lock_db();
	$mine = '';
	$top  = 0;
	$from = 0;
	$low  = 0;
	if ( SKYPHUSION_AI_EMBED_DELETE_IDS < count( $ids ) ) {
		$numbers = array_map( 'skyphusion_ai_embed_passage_number', $ids );
		array_multisort( $numbers, SORT_DESC, $ids );
		$top = $numbers[0] + 1;
		$low = min( $numbers );
		// A list with a gap is sent in full. A record of it would cover the gap.
		if ( null !== $db && count( $ids ) === $top - $low ) {
			$old  = skyphusion_ai_embed_lock_row( $name );
			$read = skyphusion_ai_embed_sent_parse( $old );
			$from = null !== $read && $read['top'] === $top ? $read['from'] : $top;
			$mine = skyphusion_ai_embed_sent_value( $top, $from, $low );
			if ( '' === $old ) {
				$claimed = 1 === skyphusion_ai_embed_lock_insert( $db, $mine, $name );
			} else {
				$claimed = skyphusion_ai_embed_sent_change( $db, $name, $old, $mine );
			}
			if ( ! $claimed ) {
				$mine = '';
				$from = $top;
			}
			$left = array_values(
				array_filter(
					$ids,
					static function ( $id ) use ( $from ) {
						return skyphusion_ai_embed_passage_number( $id ) < $from;
					}
				)
			);
			// With nothing left below the record, the whole list is sent. No call ends removed with no request.
			if ( array() !== $left ) {
				$ids = $left;
			}
		}
	}
	$url   = skyphusion_ai_vectorize_url( $saved, $index, 'delete_by_ids' );
	$until = skyphusion_ai_embed_clock() + skyphusion_ai_embed_run_seconds();
	if ( isset( $GLOBALS['skyphusion_ai_embed_send_until'] ) ) {
		$until = min( $until, (float) $GLOBALS['skyphusion_ai_embed_send_until'] );
	}
	foreach ( array_chunk( $ids, SKYPHUSION_AI_EMBED_DELETE_IDS ) as $at => $group ) {
		if ( 0 < $at && $until <= skyphusion_ai_embed_clock() ) {
			return 'partial';
		}
		$body   = wp_json_encode( array( 'ids' => $group ) );
		$result = skyphusion_ai_vectorize_request( 'POST', $url, $token, (string) $body, 'application/json' );
		if ( is_wp_error( $result ) ) {
			if ( skyphusion_ai_embed_unreached( $result ) ) {
				return 'unreached';
			}
			if ( ! skyphusion_ai_embed_index_missing( $saved, $index, $token ) ) {
				return 'refused';
			}
			skyphusion_ai_embed_sent_drop( $post_id, $account, $index );
			return 'missing';
		}
		if ( '' !== $mine ) {
			$from = min( $from, skyphusion_ai_embed_passage_number( end( $group ) ) );
			$next = skyphusion_ai_embed_sent_value( $top, $from, $low );
			$mine = skyphusion_ai_embed_sent_change( $db, $name, $mine, $next ) ? $next : '';
		}
	}
	// An earlier call can have left a record that this call did not use.
	skyphusion_ai_embed_sent_drop( $post_id, $account, $index );
	return 'removed';
}

/**
 * The passage number in a vector id. The first passage has no suffix.
 *
 * @param string $id Vector id.
 * @return int
 */
function skyphusion_ai_embed_passage_number( $id ) {
	$parts = explode( '-', (string) $id );
	return isset( $parts[1] ) ? (int) $parts[1] : 0;
}

/**
 * Option with the accepted groups of a large delete of one post in one index.
 *
 * The value is a stamp, "top", "from" and "low", joined by colons. It says
 * that the passages from "from" up to, not with, "top" were accepted, in a
 * delete whose lowest passage was "low". It is read and written by direct
 * queries only. A value of version 0.9.6 has no "low" and counts as none.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return string
 */
function skyphusion_ai_embed_sent_name( $post_id, $account, $index ) {
	return skyphusion_ai_embed_sent_prefix( $account, $index ) . (int) $post_id;
}

/**
 * The start of the record names of one account and index.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return string
 */
function skyphusion_ai_embed_sent_prefix( $account, $index ) {
	return 'skyphusion_ai_embed_sent_' . md5( $account . '|' . $index ) . '_';
}

/**
 * Remove the record of one post in one index, with one statement.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return void
 */
function skyphusion_ai_embed_sent_drop( $post_id, $account, $index ) {
	$db = skyphusion_ai_embed_lock_db();
	if ( null !== $db ) {
		$db->query( $db->prepare( "DELETE FROM {$db->options} WHERE option_name = %s", skyphusion_ai_embed_sent_name( $post_id, $account, $index ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}

/**
 * Remove the records of all posts in one account and index, after the index
 * is gone.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return void
 */
function skyphusion_ai_embed_sent_sweep( $account, $index ) {
	$db = skyphusion_ai_embed_lock_db();
	if ( null !== $db && '' !== $account && method_exists( $db, 'esc_like' ) ) {
		$like = $db->esc_like( skyphusion_ai_embed_sent_prefix( $account, $index ) ) . '%';
		$db->query( $db->prepare( "DELETE FROM {$db->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}

/**
 * A new record value. The stamp makes each written value different.
 *
 * @param int $top  One more than the highest passage number.
 * @param int $from Lowest accepted passage number, or "top" for none.
 * @param int $low  Lowest passage number of the delete.
 * @return string
 */
function skyphusion_ai_embed_sent_value( $top, $from, $low ) {
	return bin2hex( random_bytes( 8 ) ) . ':' . (int) $top . ':' . (int) $from . ':' . (int) $low;
}

/**
 * The range of a record value. Null for a value that is not whole and in range.
 *
 * @param string $value Stored value.
 * @return array{top: int, from: int, low: int}|null
 */
function skyphusion_ai_embed_sent_parse( $value ) {
	if ( 1 !== preg_match( '/^[0-9a-f]{16}:([1-9][0-9]{0,4}):([1-9][0-9]{0,4}):(0|[1-9][0-9]{0,4})$/D', (string) $value, $found ) || (int) $found[2] > (int) $found[1] || (int) $found[3] > (int) $found[2] ) {
		return null;
	}
	return array(
		'top'  => (int) $found[1],
		'from' => (int) $found[2],
		'low'  => (int) $found[3],
	);
}

/**
 * Change a record only while it still holds the value that was read, in one statement.
 *
 * @param object $db    Database object.
 * @param string $name  Option name.
 * @param string $old   Value read before.
 * @param string $value New value.
 * @return bool True when this call changed it.
 */
function skyphusion_ai_embed_sent_change( $db, $name, $old, $value ) {
	$changed = 1 === (int) $db->query( $db->prepare( "UPDATE {$db->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $name, $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return $changed;
}

/**
 * A store writes the passages under a count, before and after its request.
 *
 * The record of a large delete is removed by one statement that writes, with
 * no read first. A late read replica cannot hide a record from it. The
 * statement keeps one record only: that of a delete whose lowest passage is
 * the count of this store, so the store writes none of its passages. That is
 * the drop of old passages of the same text length, which then goes on.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param int    $count   Passages that the store writes.
 * @return bool False when a record can be left that is not true. The store then keeps no hash.
 */
function skyphusion_ai_embed_sent_stored( $post_id, $account, $index, $count ) {
	$db = skyphusion_ai_embed_lock_db();
	if ( null === $db ) {
		return true;
	}
	$name    = skyphusion_ai_embed_sent_name( $post_id, $account, $index );
	$removed = false !== $db->query( $db->prepare( "DELETE FROM {$db->options} WHERE option_name = %s AND option_value NOT LIKE %s", $name, '%:' . (int) $count ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return $removed;
}

/**
 * The error codes that the embed run decides on. The list is closed.
 *
 * A message is for the person who reads it. No branch reads it.
 *
 * @return array<string, array<int, string>> Codes for each kind of decision.
 */
function skyphusion_ai_embed_error_codes() {
	return array(
		'unreached'  => array( 'skyphusion_ai_embed_unreached', 'cloudflare_ai_embeddings_unreached' ),
		'no_index'   => array( 'skyphusion_ai_embed_no_index' ),
		'not_ready'  => array( 'skyphusion_ai_embed_not_ready' ),
		'name_taken' => array( 'skyphusion_ai_embed_name_taken' ),
	);
}

/**
 * True when an error has a code of the given kind.
 *
 * @param mixed  $error Error from a request.
 * @param string $kind  A key of the code list.
 * @return bool
 */
function skyphusion_ai_embed_error_is( $error, $kind ) {
	$codes = skyphusion_ai_embed_error_codes();
	return is_object( $error ) && method_exists( $error, 'get_error_code' ) && in_array( $error->get_error_code(), $codes[ $kind ], true );
}

/**
 * True when a request got no reply.
 *
 * @param mixed $error Error from a Vectorize request.
 * @return bool
 */
function skyphusion_ai_embed_unreached( $error ) {
	return skyphusion_ai_embed_error_is( $error, 'unreached' );
}

/**
 * True only when a read of the index by name says it does not exist.
 *
 * A refused token, a rate limit, a server error or no reply proves nothing.
 * The bridge cannot read the index, so there the answer is always false.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param string $token   API token.
 * @return bool
 */
function skyphusion_ai_embed_index_missing( $account, $index, $token ) {
	if ( '' === $account || '' === skyphusion_ai_embed_index_name( $index ) ) {
		return false;
	}
	$url = skyphusion_ai_vectorize_url( $account, $index, '' );
	$one = skyphusion_ai_vectorize_request( 'GET', $url, $token, '', 'application/json' );
	return skyphusion_ai_embed_error_is( $one, 'no_index' );
}

/**
 * Start of the option name for a removal that did not finish.
 *
 * There is one option for each post, account and index, so two requests
 * cannot overwrite each other. The options are kept outside the post
 * records, because a deleted post has none.
 *
 * @return string
 */
function skyphusion_ai_embed_pending_prefix() {
	return 'skyphusion_ai_embed_unremoved_';
}

/**
 * Option name for one kept removal.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id, or empty when none was saved.
 * @param string $index   Index name.
 * @return string
 */
function skyphusion_ai_embed_pending_name( $post_id, $account, $index ) {
	return skyphusion_ai_embed_pending_prefix() . (int) $post_id . '_' . skyphusion_ai_embed_place_key( $account, $index );
}

/**
 * Stored data of one kept removal, or an empty array. The read is not cached.
 *
 * @param string $name Option name.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_pending_read( $name ) {
	if ( ! function_exists( 'get_option' ) ) {
		return array();
	}
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
	$row = get_option( $name, array() );
	if ( ! is_array( $row ) ) {
		return array();
	}
	if ( isset( $row['count'] ) ) {
		$row['count'] = skyphusion_ai_embed_capped_count( $row['count'] );
	}
	return $row;
}

/**
 * Passage count kept for one post in one place, or zero.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return int
 */
function skyphusion_ai_embed_pending_count( $post_id, $account, $index ) {
	$row = skyphusion_ai_embed_pending_read( skyphusion_ai_embed_pending_name( $post_id, $account, $index ) );
	return isset( $row['count'] ) ? (int) $row['count'] : 0;
}

/**
 * All removals that did not finish. Null means the list could not be read.
 *
 * @return array<int, array<string, mixed>>|null
 */
function skyphusion_ai_embed_pending_removals() {
	global $wpdb;
	if ( ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'esc_like' ) ) {
		return null;
	}
	$prefix = skyphusion_ai_embed_pending_prefix();
	$found  = array();
	$last   = 0;
	do {
		$page = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT %d", $wpdb->esc_like( $prefix ) . '%', $last, SKYPHUSION_AI_EMBED_LIST_PAGE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_array( $page ) || ! empty( $wpdb->last_error ) ) {
			return null;
		}
		foreach ( $page as $option ) {
			$last    = (int) $option->option_id;
			$found[] = $option;
		}
		$more = SKYPHUSION_AI_EMBED_LIST_PAGE === count( $page );
	} while ( $more );
	$pending = array();
	foreach ( $found as $option ) {
		$name    = (string) $option->option_name;
		$row     = maybe_unserialize( $option->option_value );
		$post_id = (int) substr( $name, strlen( $prefix ) );
		if ( 1 > $post_id || ! is_array( $row ) || ! isset( $row['count'], $row['account'], $row['index'] ) ) {
			continue;
		}
		$pending[] = array(
			'id'      => (int) $option->option_id,
			'name'    => $name,
			'post_id' => $post_id,
			'count'   => max( 1, skyphusion_ai_embed_capped_count( $row['count'] ) ),
			'account' => (string) $row['account'],
			'index'   => (string) $row['index'],
			'absent'  => isset( $row['absent'] ) && is_array( $row['absent'] ) ? $row['absent'] : array(),
			'tried'   => isset( $row['tried'] ) ? (int) $row['tried'] : 0,
		);
	}
	return $pending;
}

/**
 * True when a kept removal can be worked on with the account and index in
 * use now.
 *
 * A row with no account is one until a read shows that it is not here. An
 * unknown current account counts as the recorded one.
 *
 * @param array<string, mixed> $row     One kept removal.
 * @param string               $account Current account id.
 * @param string               $index   Current index name.
 * @return bool
 */
function skyphusion_ai_embed_pending_is_here( $row, $account, $index ) {
	if ( '' === $row['account'] ) {
		return ! in_array( skyphusion_ai_embed_place_key( $account, $index ), $row['absent'], true );
	}
	return $row['index'] === $index && ( '' === $account || $row['account'] === $account );
}

/**
 * Kept removals for the account and index in use now. Null means unread.
 *
 * @return array<int, array<string, mixed>>|null
 */
function skyphusion_ai_embed_pending_here() {
	$pending = skyphusion_ai_embed_pending_removals();
	if ( null === $pending ) {
		return null;
	}
	$account = (string) skyphusion_ai_embed_credentials()['account_id'];
	$index   = (string) skyphusion_ai_embed_config()['index'];
	$here    = array();
	foreach ( $pending as $row ) {
		if ( skyphusion_ai_embed_pending_is_here( $row, $account, $index ) ) {
			$here[] = $row;
		}
	}
	return $here;
}

/**
 * Waiting removals that a retry can send now: this index, or another index of this account.
 *
 * @return array<int, array<string, mixed>>|null Null when the list cannot be read.
 */
function skyphusion_ai_embed_removals_due() {
	$pending = skyphusion_ai_embed_pending_removals();
	if ( null === $pending ) {
		return null;
	}
	$config = skyphusion_ai_embed_config();
	if ( array() === $pending ) {
		return array();
	}
	$account = skyphusion_ai_embed_account();
	$ours    = skyphusion_ai_embed_index_ours( $config );
	$due     = array();
	foreach ( $pending as $row ) {
		// Nothing is sent for a row with no account while the index is not ours.
		if ( '' === $row['account'] && ! $ours ) {
			continue;
		}
		if ( ( '' !== $account && $row['account'] === $account ) || skyphusion_ai_embed_pending_is_here( $row, $account, (string) $config['index'] ) ) {
			$due[] = $row;
		}
	}
	return $due;
}

/**
 * Queue the removal event when a removal can be sent and no event is queued.
 *
 * @return void
 */
function skyphusion_ai_embed_removal_ensure() {
	if ( skyphusion_ai_embed_site_hold() ) {
		return;
	}
	if ( ! function_exists( 'wp_next_scheduled' ) || wp_next_scheduled( skyphusion_ai_embed_removal_hook() ) ) {
		return;
	}
	// "None can be sent" is kept for 5 minutes, for this account, token and
	// index, so an admin request does not read each waiting row.
	$credentials = skyphusion_ai_embed_credentials();
	$config      = skyphusion_ai_embed_config();
	$state       = implode( '|', array( skyphusion_ai_embed_account(), $credentials['token'], $config['index'], (int) skyphusion_ai_embed_index_ours( $config ) ) );
	$state       = function_exists( 'wp_hash' ) ? wp_hash( $state ) : hash( 'sha256', $state );
	if ( function_exists( 'get_transient' ) && get_transient( 'skyphusion_ai_embed_none_due' ) === $state ) {
		return;
	}
	// A list that cannot be read may still hold removals.
	if ( array() !== skyphusion_ai_embed_removals_due() ) {
		skyphusion_ai_embed_schedule( 'removal' );
	} elseif ( function_exists( 'set_transient' ) ) {
		set_transient( 'skyphusion_ai_embed_none_due', $state, 300 );
	}
}

/**
 * Drop the kept answer that no removal can be sent.
 *
 * @return void
 */
function skyphusion_ai_embed_removal_changed() {
	if ( function_exists( 'delete_transient' ) ) {
		delete_transient( 'skyphusion_ai_embed_none_due' );
	}
}

/**
 * A new index name can make a waiting removal possible.
 *
 * @param mixed $old   The saved value before.
 * @param mixed $value The saved value now.
 * @return void
 */
function skyphusion_ai_embed_on_index_saved( $old, $value ) {
	$before = is_array( $old ) && isset( $old['index'] ) ? (string) $old['index'] : '';
	$after  = is_array( $value ) && isset( $value['index'] ) ? (string) $value['index'] : '';
	if ( $before !== $after ) {
		skyphusion_ai_embed_removal_ensure();
	}
}

/**
 * Note the order in which a waiting removal was tried.
 *
 * @param string $name  Option name of the row.
 * @param int    $order Higher than every earlier try.
 * @return void
 */
function skyphusion_ai_embed_pending_tried( $name, $order ) {
	$row = skyphusion_ai_embed_pending_read( $name );
	if ( isset( $row['count'] ) && function_exists( 'update_option' ) ) {
		$row['tried'] = (int) $order;
		update_option( $name, $row, false );
	}
}

/**
 * Keep the removal of one post to try again, one row for each place, and
 * queue the next try.
 *
 * @param int $post_id Post id.
 * @param int $count   Stored passage count.
 * @return void
 */
function skyphusion_ai_embed_removal_pending( $post_id, $count ) {
	$account = skyphusion_ai_embed_account();
	$index   = (string) skyphusion_ai_embed_config()['index'];
	$places  = skyphusion_ai_embed_places( $post_id );
	if ( array() === $places ) {
		$rows = array(
			skyphusion_ai_embed_pending_read( skyphusion_ai_embed_pending_name( $post_id, '', $index ) ),
			skyphusion_ai_embed_pending_read( skyphusion_ai_embed_pending_name( $post_id, $account, $index ) ),
		);
		if ( array( array(), array() ) === $rows && skyphusion_ai_embed_unsent( $post_id ) ) {
			return;
		}
		if ( skyphusion_ai_embed_failed( $post_id ) ) {
			$count = max( (int) $count, skyphusion_ai_embed_current_passages( $post_id ) );
		}
		$named = 0 < skyphusion_ai_embed_pending_count( $post_id, $account, $index );
		skyphusion_ai_embed_pending_write( $post_id, $named ? $account : '', $index, $count );
		return;
	}
	foreach ( $places as $place ) {
		if ( '' === $place['account'] ) {
			skyphusion_ai_embed_pending_write( $post_id, '', $index, $place['count'], $place['absent'] );
		} else {
			$open = skyphusion_ai_embed_store_open( $post_id, $place['account'], $place['index'], $place );
			skyphusion_ai_embed_pending_write( $post_id, $place['account'], $place['index'], $place['count'], array(), '', $open );
		}
	}
}

/**
 * True when a store of a place can still be open, or can have left a record of
 * a large delete that is not true. A delete that passes is then not the last
 * one. That is a place with no hash that no removal emptied, or a waiting row
 * that says so, also after its place is gone.
 *
 * @param int                       $post_id Post id.
 * @param string                    $account Account id.
 * @param string                    $index   Index name.
 * @param array<string, mixed>|null $place   Place on record, or null with none.
 * @return bool
 */
function skyphusion_ai_embed_store_open( $post_id, $account, $index, $place ) {
	$row = skyphusion_ai_embed_pending_read( skyphusion_ai_embed_pending_name( $post_id, $account, $index ) );
	return ! empty( $row['open'] ) || ( null !== $place && '' === $place['hash'] && empty( $place['emptied'] ) );
}

/**
 * Forget a place whose delete passed, outside the removal of a whole post.
 *
 * With a store that can be open, the waiting row stays for one more delete of
 * all the passages. When that row is not saved, the place stays too.
 *
 * @param int                              $post_id Post id.
 * @param string                           $account Account id.
 * @param string                           $index   Index name.
 * @param int                              $count   Passage count of the delete.
 * @param array<int, array<string, mixed>> $places  Places read before the delete.
 * @param bool                             $again   True to delete once more.
 * @param string                           $name    Option name of the row, or empty for the usual one.
 * @return void
 */
function skyphusion_ai_embed_place_deleted( $post_id, $account, $index, $count, $places, $again, $name = '' ) {
	if ( '' === $name ) {
		$name = skyphusion_ai_embed_pending_name( $post_id, $account, $index );
	}
	if ( ! $again ) {
		skyphusion_ai_embed_removal_forget( $name );
	} elseif ( ! skyphusion_ai_embed_pending_write( $post_id, $account, $index, $count, array(), $name, false ) ) {
		return;
	}
	skyphusion_ai_embed_place_drop( $post_id, $account, $index, $places );
}

/**
 * Write one kept removal and queue the next try. The row has its write time.
 *
 * @param int                $post_id Post id.
 * @param string             $account Account id of the place, or empty when it is not known.
 * @param string             $index   Index name.
 * @param int                $count   Passage count.
 * @param array<int, string> $absent  Places where a read did not find an unknown entry.
 * @param string             $name    Option name, or empty for the usual one.
 * @param bool|null          $open    True when a store can be open, or null to keep what the row says.
 * @param array|null         $seek    Read position of an unknown entry, empty for none, or null to keep what the row says.
 * @return bool False when a read does not find the row with this count.
 */
function skyphusion_ai_embed_pending_write( $post_id, $account, $index, $count, $absent = array(), $name = '', $open = null, $seek = null ) {
	if ( ! function_exists( 'update_option' ) ) {
		return false;
	}
	if ( '' === $name ) {
		$name = skyphusion_ai_embed_pending_name( $post_id, $account, $index );
	}
	$old = skyphusion_ai_embed_pending_read( $name );
	$row = array(
		'count'   => max( 1, skyphusion_ai_embed_capped_count( $count ), isset( $old['count'] ) ? (int) $old['count'] : 0 ),
		'account' => $account,
		'index'   => $index,
		'at'      => skyphusion_ai_embed_now(),
	);
	if ( '' === $account && array() !== $absent ) {
		$row['absent'] = array_values( $absent );
	}
	if ( isset( $old['tried'] ) ) {
		$row['tried'] = (int) $old['tried'];
	}
	if ( null === $seek && isset( $old['seek'] ) ) {
		$seek = $old['seek'];
	}
	if ( '' === $account && ! empty( $seek ) ) {
		$row['seek'] = $seek;
	}
	if ( null === $open ? ! empty( $old['open'] ) : $open ) {
		$row['open'] = true;
	}
	update_option( $name, $row, false );
	skyphusion_ai_embed_removal_changed();
	if ( function_exists( 'skyphusion_ai_embed_schedule' ) ) {
		skyphusion_ai_embed_schedule( 'removal' );
	}
	$kept = skyphusion_ai_embed_pending_read( $name );
	return isset( $kept['count'] ) && $row['count'] <= (int) $kept['count'];
}

/**
 * Forget one kept removal.
 *
 * @param string $name Option name.
 * @return void
 */
function skyphusion_ai_embed_removal_forget( $name ) {
	if ( function_exists( 'delete_option' ) ) {
		delete_option( $name );
	}
}

/**
 * Forget the kept removal of a post for the account and index in use now.
 *
 * @param int $post_id Post id.
 * @return void
 */
function skyphusion_ai_embed_removal_done( $post_id ) {
	$account = skyphusion_ai_embed_account();
	$index   = (string) skyphusion_ai_embed_config()['index'];
	skyphusion_ai_embed_removal_forget( skyphusion_ai_embed_pending_name( $post_id, $account, $index ) );
}

/**
 * Rows that one query reads.
 */
const SKYPHUSION_AI_EMBED_LIST_PAGE = 1000;

/**
 * Removals and stores in one run.
 */
const SKYPHUSION_AI_EMBED_RUN_ITEMS = 20;

/**
 * Rows of posts that are not public which one run reads first.
 */
const SKYPHUSION_AI_EMBED_RUN_FIRST = 200;

/**
 * Rows that each run reads, also when it has no time left.
 */
const SKYPHUSION_AI_EMBED_RUN_ROWS = 200;

/**
 * Rows after which a run frees the posts that it loaded.
 */
const SKYPHUSION_AI_EMBED_RUN_FORGET = 200;

/**
 * Seconds in which one run looks for its work.
 */
const SKYPHUSION_AI_EMBED_RUN_SECONDS = 10;

/**
 * The least seconds, on a server with a short PHP time limit.
 */
const SKYPHUSION_AI_EMBED_RUN_SECONDS_FLOOR = 2;

/**
 * Seconds in which one run looks for its work on this server.
 *
 * A PHP time limit can only make it shorter: one third of the limit, and not
 * less than the floor. No limit, or a value that cannot be read, gives the
 * usual time. The run sends no new request after two times this time, but one
 * removal, one removal of the rest and one store are always sent.
 *
 * @param int|null $limit PHP time limit in seconds, or null to read it.
 * @return int
 */
function skyphusion_ai_embed_run_seconds( $limit = null ) {
	$limit = (int) ( null === $limit ? ini_get( 'max_execution_time' ) : $limit );
	if ( 1 > $limit ) {
		return SKYPHUSION_AI_EMBED_RUN_SECONDS;
	}
	return min( SKYPHUSION_AI_EMBED_RUN_SECONDS, max( SKYPHUSION_AI_EMBED_RUN_SECONDS_FLOOR, intdiv( $limit, 3 ) ) );
}

/**
 * Seconds on the clock. A test can set $GLOBALS skyphusion_ai_embed_clock.
 *
 * @return float
 */
function skyphusion_ai_embed_clock() {
	if ( isset( $GLOBALS['skyphusion_ai_embed_clock'] ) && is_callable( $GLOBALS['skyphusion_ai_embed_clock'] ) ) {
		return (float) call_user_func( $GLOBALS['skyphusion_ai_embed_clock'] );
	}
	return microtime( true );
}

/**
 * Send one kept removal.
 *
 * @param array<string, mixed> $row         Row.
 * @param bool                 $here        True for the index in use.
 * @param bool                 $ours        True when the index in use is ours.
 * @param array<string, mixed> $config      Settings.
 * @param array<string, mixed> $credentials Account and token.
 * @param int                  $last        Order of the last try. It goes up by one.
 * @return bool False when a request got no reply.
 */
function skyphusion_ai_embed_removal_send( $row, $here, $ours, $config, $credentials, &$last ) {
	if ( $here ) {
		// A post can be published again while the earlier removals are sent.
		if ( $ours && skyphusion_ai_embed_still_stored( $row['post_id'] ) ) {
			return true;
		}
		skyphusion_ai_embed_pending_tried( $row['name'], ++$last );
		$removed = skyphusion_ai_embed_remove( $row['post_id'], $config, $credentials, '' === $row['account'] ? $row : null );
		if ( 'blocked' === $removed['state'] ) {
			$GLOBALS['skyphusion_ai_embed_refused'][ $row['post_id'] ] = true;
		}
		return empty( $removed['unreached'] );
	}
	skyphusion_ai_embed_pending_tried( $row['name'], ++$last );
	// A copy can write this place again during the delete, and then the place stays.
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $row['post_id'], 'post_meta' );
	}
	$places = skyphusion_ai_embed_places( $row['post_id'] );
	$at     = skyphusion_ai_embed_place_at( $places, $row['account'], $row['index'] );
	$open   = skyphusion_ai_embed_store_open( $row['post_id'], $row['account'], $row['index'], 0 > $at ? null : $places[ $at ] );
	$count  = max( $row['count'], skyphusion_ai_embed_place_count( $row['post_id'], $row['account'], $row['index'] ) );
	$result = skyphusion_ai_embed_delete_passages( $row['post_id'], $count, $row['account'], $row['index'], $credentials['token'] );
	if ( 'removed' === $result || 'missing' === $result ) {
		skyphusion_ai_embed_place_deleted( $row['post_id'], $row['account'], $row['index'], $count, $places, 'removed' === $result && $open, $row['name'] );
	} else {
		// The place can be gone at the next try, so the row keeps this fact.
		if ( $open ) {
			skyphusion_ai_embed_pending_write( $row['post_id'], $row['account'], $row['index'], $count, array(), $row['name'], true );
		}
		if ( 'held' !== $result ) {
			$GLOBALS['skyphusion_ai_embed_refused'][ $row['post_id'] ] = true;
		}
	}
	return 'unreached' !== $result;
}

/**
 * True when a waiting row is for a post that is stored again, not removed.
 *
 * @param array<string, mixed>|null $post   The post, or null when it is gone or the row is not for this index.
 * @param int                       $post_id Post id.
 * @param bool                      $ours   True when the index in use is ours.
 * @param array<string, mixed>      $config Settings.
 * @return bool
 */
function skyphusion_ai_embed_row_is_store( $post, $post_id, $ours, $config ) {
	// With no index of ours nothing is stored, and the removal is sent.
	$unread   = false;
	$included = $ours && null !== $post && skyphusion_ai_embed_included( $post, $config, $unread );
	return ( $included || $unread )
		&& '' !== skyphusion_ai_embed_text( $post, (array) $config['fields'] )
		&& ( skyphusion_ai_embed_is_public( $post_id ) || 'allow' === skyphusion_ai_embed_private_rule() );
}

/**
 * Sort the removals that still wait into those that were refused and the others.
 *
 * A row for a post that is stored again is not a removal.
 *
 * @param array<int, bool> $refused Post ids whose removal was refused in this command.
 * @return array{refused: array<int, bool>, waiting: array<int, bool>}|null Null when the list cannot be read.
 */
function skyphusion_ai_embed_removals_left( $refused ) {
	$pending = skyphusion_ai_embed_pending_removals();
	if ( null === $pending ) {
		return null;
	}
	$config  = skyphusion_ai_embed_config();
	$account = skyphusion_ai_embed_account();
	$ours    = skyphusion_ai_embed_index_ours( $config );
	$left    = array(
		'refused' => array(),
		'waiting' => array(),
	);
	foreach ( $pending as $at => $row ) {
		$post_id = $row['post_id'];
		$here    = skyphusion_ai_embed_pending_is_here( $row, $account, (string) $config['index'] );
		$post    = $here ? skyphusion_ai_embed_load( $post_id ) : null;
		if ( ! skyphusion_ai_embed_row_is_store( $post, $post_id, $ours, $config ) ) {
			$left[ isset( $refused[ $post_id ] ) ? 'refused' : 'waiting' ][ $post_id ] = true;
		}
		if ( 0 === ( $at + 1 ) % SKYPHUSION_AI_EMBED_RUN_FORGET ) {
			skyphusion_ai_embed_forget_batch();
		}
	}
	$left['waiting'] = array_diff_key( $left['waiting'], $left['refused'] );
	return $left;
}

/**
 * Option with the last row of the list that a run has read. The next run goes on after it.
 *
 * @return string
 */
function skyphusion_ai_embed_removal_from_name() {
	return 'skyphusion_ai_embed_removal_from';
}

/**
 * Save the place in the list where the next run goes on.
 *
 * @param int $from Id of the last row of the rest that was read, or 0 for none.
 * @return void
 */
function skyphusion_ai_embed_removal_from( $from ) {
	if ( 0 < $from && function_exists( 'update_option' ) ) {
		update_option( skyphusion_ai_embed_removal_from_name(), $from, false );
	}
}

/**
 * Split the waiting rows into the first rows of a run and the rest of the list.
 *
 * The first rows are of posts that are gone, not published, or have a password,
 * tried longest ago first. An image goes with its parent. The rest is in the
 * order of the list, from the place where the last run ended, and then from the
 * start of the list. A short list is read as a whole, so all of it is first.
 * When the query for the posts gives no answer, all of a long list is the rest,
 * so the time limit and the saved place still apply.
 *
 * @param array<int, array<string, mixed>> $rows Rows, tried longest ago first.
 * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
 */
function skyphusion_ai_embed_removals_split( $rows ) {
	global $wpdb;
	if ( SKYPHUSION_AI_EMBED_RUN_ROWS >= count( $rows ) || ! isset( $wpdb->posts ) ) {
		return array( $rows, array() );
	}
	$public = array();
	foreach ( array_chunk( array_column( $rows, 'post_id' ), SKYPHUSION_AI_EMBED_LIST_PAGE ) as $ids ) {
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql   = "SELECT p.ID FROM {$wpdb->posts} AS p"
			. " LEFT JOIN {$wpdb->posts} AS above ON above.ID = p.post_parent"
			. " WHERE p.ID IN ({$marks}) AND p.post_password = '' AND ( p.post_status = 'publish'"
			. " OR ( p.post_status = 'inherit' AND ( above.ID IS NULL OR ( above.post_password = '' AND above.post_status = 'publish' ) ) ) )";
		$found = $wpdb->get_col( $wpdb->prepare( $sql, $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// With no answer, no row goes first. All of them go from the saved place.
		if ( ! is_array( $found ) || ! empty( $wpdb->last_error ) ) {
			$public = array_fill_keys( array_map( 'intval', array_column( $rows, 'post_id' ) ), true );
			break;
		}
		$public += array_fill_keys( array_map( 'intval', $found ), true );
	}
	$from  = (int) get_option( skyphusion_ai_embed_removal_from_name(), 0 );
	$first = array();
	$after = array();
	$start = array();
	foreach ( $rows as $row ) {
		if ( ! isset( $public[ $row['post_id'] ] ) && SKYPHUSION_AI_EMBED_RUN_FIRST > count( $first ) ) {
			$first[] = $row;
		} elseif ( $from < $row['id'] ) {
			$after[ $row['id'] ] = $row;
		} else {
			$start[ $row['id'] ] = $row;
		}
	}
	ksort( $after );
	ksort( $start );
	return array( $first, array_merge( $after, $start ) );
}

/**
 * Try kept removals again, at most 20 in one run.
 *
 * Only rows of the saved account are sent. The run reads the first rows until it
 * has 20 removals, and then the rest of the list. See the split of the rows. It
 * reads at least 200 rows. After that it stops when it has 20 removals, or after
 * the seconds of skyphusion_ai_embed_run_seconds(). The next run goes on after
 * the last row of the rest, so each row is read in its turn. In a long list the
 * first removals are sent before the rest is read, and the first removal of the
 * rest is sent at once, so a run that the server ends still sends some. After
 * two times the seconds, no new request starts but the first of each kind.
 *
 * A removal gets its place in the run before a store does, and a removal of the
 * first rows before one of the rest. But one place is for the rest, and one place
 * is for the store that was tried longest ago. A post with no text now is a
 * removal. Removals for the current index run first, then removals for another
 * index of this account. A post that belongs in the current index again is stored
 * again last, which also drops the passages it no longer has. A store can stop,
 * so no removal waits for one. A request with no reply ends the run. A refused
 * entry does not stop the entries after it.
 *
 * @param int|null $seconds Seconds in which the run looks for its work.
 * @return int Posts that the run stored.
 */
function skyphusion_ai_embed_retry_removals( $seconds = null ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return 0;
	}
	// One removal run at a time, so two events do not send one removal twice.
	$lock = skyphusion_ai_embed_removal_lock_name();
	$held = skyphusion_ai_embed_lock_take( $lock );
	if ( '' === $held ) {
		return 0;
	}
	// The time limit of PHP ends a request without the finally block.
	register_shutdown_function( 'skyphusion_ai_embed_lock_release', $held, $lock );
	try {
		return skyphusion_ai_embed_removal_run( $seconds );
	} finally {
		unset( $GLOBALS['skyphusion_ai_embed_send_until'] );
		skyphusion_ai_embed_lock_release( $held, $lock );
	}
}

/**
 * One removal run. Call skyphusion_ai_embed_retry_removals(), which holds the lock.
 *
 * @param int|null $seconds Seconds in which the run looks for its work.
 * @return int Posts that the run stored.
 */
function skyphusion_ai_embed_removal_run( $seconds ) {
	$began   = skyphusion_ai_embed_clock();
	$send    = 2 * skyphusion_ai_embed_run_seconds();
	$seconds = null === $seconds ? skyphusion_ai_embed_run_seconds() : $seconds;
	$pending = skyphusion_ai_embed_pending_removals();
	if ( empty( $pending ) ) {
		return 0;
	}
	$config      = skyphusion_ai_embed_config();
	$credentials = skyphusion_ai_embed_credentials();
	$account     = skyphusion_ai_embed_account();
	if ( '' === $account || '' === $credentials['token'] ) {
		return 0;
	}
	// A large delete stops at the time at which the run stops to send.
	$GLOBALS['skyphusion_ai_embed_send_until'] = $began + $send;

	$ours  = skyphusion_ai_embed_index_ours( $config );
	$queue = array();
	$last  = 0;
	foreach ( $pending as $order => $row ) {
		$last = max( $last, $row['tried'] );
		// Another account waits. An unknown row not found here waits too.
		if ( ( '' === $row['account'] && ! $ours ) || ( $row['account'] !== $account && ! skyphusion_ai_embed_pending_is_here( $row, $account, (string) $config['index'] ) ) ) {
			continue;
		}
		$queue[] = array( $row['tried'], $order, $row );
	}
	// The rows tried longest ago come first, so a row that always fails does not hold back the rest.
	sort( $queue );
	list( $first, $rest ) = skyphusion_ai_embed_removals_split( array_column( $queue, 2 ) );

	// Removals of the first rows, removals of the rest, and stores.
	$found = array( array(), array(), array() );
	$from  = 0;
	$read  = 0;
	$lead  = 0;
	$count = count( $first ) + count( $rest );
	// Removals sent while the list is read: the first rows, and one of the rest.
	$sent      = 0;
	$early     = false;
	$rest_sent = false;
	while ( $read < $count ) {
		$items = count( $found[0] ) + count( $found[1] ) + $sent;
		// The run is full. The time counts only when the next run goes on from here.
		if ( SKYPHUSION_AI_EMBED_RUN_ROWS <= $read && ( SKYPHUSION_AI_EMBED_RUN_ITEMS <= $items || ( array() !== $rest && $seconds <= skyphusion_ai_embed_clock() - $began ) ) ) {
			break;
		}
		$leads = ! isset( $rest[ $read - $lead ] ) || ( isset( $first[ $lead ] ) && SKYPHUSION_AI_EMBED_RUN_ITEMS > $items );
		// The first removals are sent before the rest of a long list is read. One
		// place stays for the rest and one for a store.
		if ( ! $leads && ! $early ) {
			$early = true;
			sort( $found[0] );
			foreach ( array_splice( $found[0], 0, SKYPHUSION_AI_EMBED_RUN_ITEMS - 2 ) as list( , , $row, $here ) ) {
				if ( 0 < $sent && $send <= skyphusion_ai_embed_clock() - $began ) {
					break;
				}
				++$sent;
				if ( ! skyphusion_ai_embed_removal_send( $row, $here, $ours, $config, $credentials, $last ) ) {
					return 0;
				}
			}
		}
		if ( $leads ) {
			$row = $first[ $lead ];
			++$lead;
		} else {
			$row  = $rest[ $read - $lead ];
			$from = $row['id'];
		}
		$here = skyphusion_ai_embed_pending_is_here( $row, $account, (string) $config['index'] );
		$post = $here ? skyphusion_ai_embed_load( $row['post_id'] ) : null;
		$kind = $leads ? 0 : 1;
		if ( skyphusion_ai_embed_row_is_store( $post, $row['post_id'], $ours, $config ) ) {
			$kind = 2;
		}
		++$read;
		if ( 1 === $kind && ! $rest_sent ) {
			// Sent at once, so also a run that ends during the list sends one of the rest.
			$rest_sent = true;
			++$sent;
			skyphusion_ai_embed_removal_from( $from );
			if ( ! skyphusion_ai_embed_removal_send( $row, $here, $ours, $config, $credentials, $last ) ) {
				return 0;
			}
		} else {
			$found[ $kind ][] = array( $row['tried'], $read, $row, $here );
		}
		if ( 0 === $read % SKYPHUSION_AI_EMBED_RUN_FORGET ) {
			skyphusion_ai_embed_forget_batch();
			// A removal of the rest that is found and not sent keeps the place before it.
			if ( array() === $found[1] ) {
				skyphusion_ai_embed_removal_from( $from );
			}
		}
	}
	// Saved before the other requests, so a run that ends early does not hold the next one here.
	// The place is the last row that the run read, not the last one that it sends
	// (issue 380). A removal that was found and not sent waits for the next turn
	// of the list, so each row is read in a known number of runs.
	skyphusion_ai_embed_removal_from( $from );
	foreach ( $found as $kind => $rows ) {
		sort( $rows );
		$found[ $kind ] = $rows;
	}
	list( $leading, $others, $stores ) = $found;

	$most     = SKYPHUSION_AI_EMBED_RUN_ITEMS - ( array() === $stores ? 0 : 1 ) - $sent;
	$removals = array_slice( $leading, 0, max( 0, $most - ( array() === $others || $rest_sent ? 0 : 1 ) ) );
	$removals = array_merge( $removals, array_slice( $others, 0, max( 0, $most - count( $removals ) ) ) );

	$drops = array();
	$other = array();
	foreach ( $removals as list( , , $row, $here ) ) {
		if ( $here ) {
			$drops[] = $row;
		} else {
			$other[] = $row;
		}
	}
	$stores = array_slice( $stores, 0, SKYPHUSION_AI_EMBED_RUN_ITEMS - count( $removals ) - $sent );
	foreach ( array_merge( $drops, $other ) as $at => $row ) {
		if ( 0 < $sent && $send <= skyphusion_ai_embed_clock() - $began ) {
			break;
		}
		++$sent;
		if ( ! skyphusion_ai_embed_removal_send( $row, $at < count( $drops ), $ours, $config, $credentials, $last ) ) {
			return 0;
		}
	}
	$stored_one = false;
	$kept       = 0;
	foreach ( $stores as list( , , $row ) ) {
		if ( $stored_one && $send <= skyphusion_ai_embed_clock() - $began ) {
			break;
		}
		$stored_one = true;
		// Called for its fresh read: it clears the cached post and settings.
		skyphusion_ai_embed_still_stored( $row['post_id'] );
		$post = skyphusion_ai_embed_load( $row['post_id'] );
		skyphusion_ai_embed_pending_tried( $row['name'], ++$last );
		// A post that is gone by now is removed. A hidden or empty one is removed below.
		if ( null === $post ) {
			$removed = skyphusion_ai_embed_remove( $row['post_id'], $config, $credentials, '' === $row['account'] ? $row : null );
			if ( 'blocked' === $removed['state'] ) {
				$GLOBALS['skyphusion_ai_embed_refused'][ $row['post_id'] ] = true;
			}
			if ( ! empty( $removed['unreached'] ) ) {
				return $kept;
			}
			continue;
		}
		if ( '' === $row['account'] ) {
			skyphusion_ai_embed_adopt_unknown( $row['post_id'], $row['name'] );
		}
		$stored = skyphusion_ai_embed_sync_post( $post );
		if ( 'embedded' === $stored['state'] ) {
			++$kept;
		}
		if ( ! empty( $stored['unreached'] ) ) {
			return $kept;
		}
		if ( 'blocked' !== $stored['state'] && 'limit' !== $stored['state'] ) {
			continue;
		}
		if ( '' !== $row['account'] && skyphusion_ai_embed_index_missing( $account, $row['index'], $credentials['token'] ) ) {
			skyphusion_ai_embed_removal_forget( $row['name'] );
		}
	}
	return $kept;
}

/**
 * Option with the time of the last removal from the index.
 *
 * @return string
 */
function skyphusion_ai_embed_removed_at_option() {
	return 'skyphusion_ai_embed_removed_at';
}

/**
 * Record that the index accepted a removal now.
 *
 * @return void
 */
function skyphusion_ai_embed_removal_stamp() {
	if ( function_exists( 'update_option' ) ) {
		update_option( skyphusion_ai_embed_removed_at_option(), time(), false );
	}
}

/**
 * True while the index may still hold what was just removed.
 *
 * @return bool
 */
function skyphusion_ai_embed_removal_recent() {
	$at = function_exists( 'get_option' ) ? (int) get_option( skyphusion_ai_embed_removed_at_option(), 0 ) : 0;
	return 0 < $at && 300 > time() - $at;
}

/**
 * Embed passages in batches of 100. Workers AI accepts at most 100 strings.
 *
 * @param array<int, string> $passages Passage texts.
 * @return array<int, array<int, float>>|WP_Error
 */
function skyphusion_ai_embed_passage_vectors( $passages ) {
	$vectors = array();
	$offset  = 0;
	$total   = count( $passages );
	while ( $total > $offset ) {
		$batch = array_slice( $passages, $offset, 100 );
		$got   = skyphusion_ai_provider_embeddings( $batch );
		if ( is_wp_error( $got ) && skyphusion_ai_embed_unreached( $got ) ) {
			return new WP_Error( 'skyphusion_ai_embed_unreached', 'The site could not reach Cloudflare.' );
		}
		if ( is_wp_error( $got ) || ! is_array( $got ) || count( $got ) !== count( $batch ) ) {
			return new WP_Error( 'skyphusion_ai_embed', 'The embeddings model did not return a vector for every passage.' );
		}
		foreach ( $got as $vector ) {
			if ( ! is_array( $vector ) ) {
				return new WP_Error( 'skyphusion_ai_embed', 'The embeddings model did not return a vector for every passage.' );
			}
			$vectors[] = $vector;
		}
		$offset += count( $batch );
	}
	return $vectors;
}

/**
 * Upsert NDJSON lines. One request stays at or under 1000 vectors.
 *
 * @param array<string, mixed>  $config      Saved choices.
 * @param array<string, string> $credentials Account id and token.
 * @param array<int, string>    $lines       NDJSON objects.
 * @return true|WP_Error
 */
function skyphusion_ai_embed_upsert_lines( $config, $credentials, $lines ) {
	$url    = skyphusion_ai_vectorize_url( $credentials['account_id'], (string) $config['index'], 'upsert' );
	$offset = 0;
	$total  = count( $lines );
	if ( 1 > $total ) {
		return new WP_Error( 'skyphusion_ai_embed', 'Vectorize did not accept the change.' );
	}
	while ( $total > $offset ) {
		$batch = array_slice( $lines, $offset, 1000 );
		$save  = skyphusion_ai_vectorize_request(
			'POST',
			$url,
			$credentials['token'],
			implode( "\n", $batch ) . "\n",
			'application/x-ndjson'
		);
		if ( is_wp_error( $save ) ) {
			return $save;
		}
		$offset += count( $batch );
	}
	return true;
}

/**
 * The saved time when the index was made. The read is not cached.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return string Empty when no time is saved for this index.
 */
function skyphusion_ai_embed_made_at( $account, $index ) {
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( 'skyphusion_ai_embed_pin', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
	return skyphusion_ai_embed_pin( $account, $index );
}

/**
 * Store or remove one post. An unchanged post does not call the model.
 *
 * With wait set, the index was just made and does not take a write yet. The
 * post is marked as failed, and a run tries the same post again.
 *
 * @param array<string, mixed> $post One post.
 * @return array{state: string, unreached?: bool, wait?: bool, held?: bool}
 */
function skyphusion_ai_embed_sync_post( $post ) {
	$had = $GLOBALS['skyphusion_ai_embed_send_until'] ?? null;
	$own = skyphusion_ai_embed_clock() + skyphusion_ai_embed_run_seconds();

	$GLOBALS['skyphusion_ai_embed_send_until'] = null === $had ? $own : min( (float) $had, $own );
	try {
		return skyphusion_ai_embed_sync_within( $post );
	} finally {
		if ( null === $had ) {
			unset( $GLOBALS['skyphusion_ai_embed_send_until'] );
		} else {
			$GLOBALS['skyphusion_ai_embed_send_until'] = $had;
		}
	}
}

/**
 * The work of one save, with its one time limit for the large deletes set.
 *
 * Each delete of the save still sends one group, so each place gets one.
 *
 * @param array<string, mixed> $post One post.
 * @return array{state: string, unreached?: bool, wait?: bool, held?: bool}
 */
function skyphusion_ai_embed_sync_within( $post ) {
	$config  = skyphusion_ai_embed_config();
	$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
	$fields  = array();
	if ( isset( $config['fields'] ) && is_array( $config['fields'] ) ) {
		$fields = $config['fields'];
	}
	$text     = skyphusion_ai_embed_text( $post, $fields );
	$unread   = false;
	$included = skyphusion_ai_embed_included( $post, $config, $unread ) && '' !== $text;
	$unread   = $unread && '' !== $text;
	// With no index, only a post that must not be stored and may be held goes on.
	if ( empty( $config['created'] ) && ( $included || ! skyphusion_ai_embed_may_be_held( $post_id ) ) ) {
		return array( 'state' => 'not_created' );
	}
	// What must leave is decided in full before the hold, so that it can wait.
	$hold = skyphusion_ai_embed_site_hold();
	// Under a hold a save sends no request, so only the Worker record answers.
	$live = static function () use ( $hold ) {
		return $hold ? skyphusion_ai_embed_worker_in_use() : 'live' === skyphusion_ai_embed_private_rule();
	};
	// True when the terms could not be read and no rule says that the post leaves.
	$unruled = false;
	if ( $unread ) {
		// A post that a live assistant Worker could read leaves, whatever its terms are.
		if ( skyphusion_ai_embed_is_public( $post_id ) || ! skyphusion_ai_embed_may_be_held( $post_id ) || ! $live() ) {
			if ( ! $hold ) {
				skyphusion_ai_embed_fail_set( $post_id, true );
				return array( 'state' => 'blocked' );
			}
			$unruled = true;
		}
		$included = false;
	}
	// A stored post that an assistant Worker could now read is removed, not kept.
	if ( $included && ! skyphusion_ai_embed_is_public( $post_id ) && skyphusion_ai_embed_may_be_held( $post_id ) && $live() ) {
		$included = false;
	}
	if ( $hold ) {
		// With no ruling it is not known that the post must leave.
		return skyphusion_ai_embed_hold_sync( $post_id, $included || $unruled );
	}
	$hash    = '' === $text ? '' : hash( 'sha256', $text );
	$stored  = skyphusion_ai_embed_hash_get( $post_id );
	$account = skyphusion_ai_embed_account();
	$current = (string) $config['index'];
	if ( $included ) {
		skyphusion_ai_embed_adopt_unknown( $post_id, skyphusion_ai_embed_pending_name( $post_id, '', $current ) );
		$here = skyphusion_ai_embed_stored_here( $post_id, $hash );
		if ( '' !== $here ) {
			// This copy of the post can be old. A waiting removal ends only
			// when a fresh read says that the post may still be stored.
			$waits = array() !== skyphusion_ai_embed_pending_read( skyphusion_ai_embed_pending_name( $post_id, $account, $current ) );
			if ( ! $waits || skyphusion_ai_embed_still_stored( $post_id ) ) {
				skyphusion_ai_embed_removal_done( $post_id );
			}
			skyphusion_ai_embed_fail_set( $post_id, false );
			if ( 'known' === $here && '' !== $account ) {
				// The hash and part count describe the current place.
				skyphusion_ai_embed_hash_set( $post_id, $hash );
				$held = skyphusion_ai_embed_place_count( $post_id, $account, $current );
				if ( 0 < $held ) {
					skyphusion_ai_embed_part_set( $post_id, $held );
				}
			}
			return array( 'state' => 'unchanged' );
		}
	}
	// From here a store can stop before its request, and a removal must know that.
	if ( $included ) {
		skyphusion_ai_embed_unsent_note( $post_id );
	}
	// A save does not write into an index that was not checked for this account.
	if ( $included && ! skyphusion_ai_embed_index_ours( $config ) ) {
		return array( 'state' => 'blocked' );
	}
	$model = '@cf/baai/bge-large-en-v1.5';
	if ( function_exists( 'skyphusion_ai_provider_embeddings_model' ) ) {
		$model = skyphusion_ai_provider_embeddings_model();
	}
	// A removal does not use the model, so another model does not stop it.
	if ( $included && ( ! isset( $config['model'] ) || $config['model'] !== $model ) ) {
		return array( 'state' => 'blocked' );
	}
	$credentials = skyphusion_ai_embed_credentials();
	if ( '' === $credentials['account_id'] || '' === $credentials['token'] ) {
		if ( ! $included && skyphusion_ai_embed_may_be_held( $post_id ) ) {
			skyphusion_ai_embed_removal_pending( $post_id, skyphusion_ai_embed_part_count( $post_id ) );
		}
		return array( 'state' => 'blocked' );
	}
	if ( ! $included ) {
		// A rebuild clears every hash first. Parts above zero mean vectors are still in the index (#234).
		if ( '' === $stored && ! skyphusion_ai_embed_may_be_held( $post_id ) ) {
			skyphusion_ai_embed_fail_set( $post_id, false );
			return array( 'state' => 'removed' );
		}
		$removed = skyphusion_ai_embed_remove( $post_id, $config, $credentials );
		if ( 'blocked' !== $removed['state'] ) {
			skyphusion_ai_embed_fail_set( $post_id, false );
		}
		return $removed;
	}
	if ( ! function_exists( 'skyphusion_ai_provider_embeddings' ) ) {
		return array( 'state' => 'blocked' );
	}
	if ( skyphusion_ai_embed_limit_blocked( skyphusion_ai_embed_config() ) ) {
		return array( 'state' => 'limit' );
	}
	// The text of a post that is not public needs the rule to allow it.
	if ( ! skyphusion_ai_embed_is_public( $post_id ) && 'allow' !== skyphusion_ai_embed_private_rule() ) {
		// Held back on purpose, so a pass does not count it as a failure.
		return array(
			'state' => 'blocked',
			'held'  => true,
		);
	}
	$before = 0;
	if ( function_exists( 'skyphusion_ai_neuron_state' ) ) {
		$before = (int) skyphusion_ai_neuron_state()['neurons'];
	}
	$passages = skyphusion_ai_embed_passages( $text );
	if ( array() === $passages ) {
		return array( 'state' => 'blocked' );
	}
	$refused = skyphusion_ai_embed_store_refusal( $post_id, $account, $current, $model, $credentials['token'] );
	if ( null !== $refused ) {
		return $refused;
	}
	// A 0.9.1 record is read before a store covers it.
	$read = skyphusion_ai_embed_resolve( array( $post_id ) );
	if ( is_wp_error( $read ) ) {
		skyphusion_ai_embed_fail_set( $post_id, true );
		return array(
			'state'     => 'blocked',
			'unreached' => skyphusion_ai_embed_unreached( $read ),
		);
	}
	$vectors = skyphusion_ai_embed_passage_vectors( $passages );
	// The call is counted here, so a store that fails later is in the total too.
	if ( function_exists( 'skyphusion_ai_neuron_state' ) ) {
		skyphusion_ai_embed_add_neurons( (int) skyphusion_ai_neuron_state()['neurons'] - $before );
	}
	if ( is_wp_error( $vectors ) || ! is_array( $vectors ) || count( $vectors ) !== count( $passages ) ) {
		skyphusion_ai_embed_fail_set( $post_id, true );
		return array(
			'state'     => 'blocked',
			'unreached' => skyphusion_ai_embed_unreached( $vectors ),
		);
	}
	$lines = array();
	foreach ( array_keys( $passages ) as $index ) {
		$index = (int) $index;
		if ( ! isset( $vectors[ $index ] ) || ! is_array( $vectors[ $index ] ) ) {
			skyphusion_ai_embed_fail_set( $post_id, true );
			return array( 'state' => 'blocked' );
		}
		$metadata         = skyphusion_ai_embed_metadata( $post );
		$metadata['part'] = (string) $index;
		$encoded          = wp_json_encode(
			array(
				'id'       => skyphusion_ai_embed_passage_id( $post_id, $index ),
				'values'   => $vectors[ $index ],
				'metadata' => $metadata,
			)
		);
		if ( ! is_string( $encoded ) ) {
			skyphusion_ai_embed_fail_set( $post_id, true );
			return array( 'state' => 'blocked' );
		}
		$lines[] = $encoded;
	}
	// The model call can take longer than a proof is kept.
	$refused = skyphusion_ai_embed_store_refusal( $post_id, $account, $current, $model, $credentials['token'] );
	if ( null !== $refused ) {
		return $refused;
	}
	$old       = skyphusion_ai_embed_place_count( $post_id, $account, $current );
	$new_count = count( $passages );
	// The place is recorded first. The reply can be lost after Cloudflare applied the write.
	// The request can arrive from here on, so the mark goes first.
	if ( function_exists( 'delete_post_meta' ) ) {
		delete_post_meta( $post_id, skyphusion_ai_embed_unsent_key() );
	}
	if ( ! skyphusion_ai_embed_sent_stored( $post_id, $account, $current, $new_count ) || ! skyphusion_ai_embed_place_may_hold( $post_id, $account, $current, $new_count ) ) {
		skyphusion_ai_embed_fail_set( $post_id, true );
		return array( 'state' => 'blocked' );
	}
	$made  = skyphusion_ai_embed_made_at( $account, $current );
	$saved = skyphusion_ai_embed_upsert_lines( $config, $credentials, $lines );
	$cut   = skyphusion_ai_embed_sent_stored( $post_id, $account, $current, $new_count );
	// The post can be hidden or deleted while the store is on the way.
	$still = skyphusion_ai_embed_still_stored( $post_id, isset( $post['post_parent'] ) ? (int) $post['post_parent'] : 0 );
	if ( is_wp_error( $saved ) ) {
		skyphusion_ai_embed_fail_set( $post_id, true );
		$unreached = skyphusion_ai_embed_unreached( $saved );
		$not_yet   = skyphusion_ai_embed_error_is( $saved, 'no_index' ) || skyphusion_ai_embed_error_is( $saved, 'not_ready' );
		if ( ! $still ) {
			skyphusion_ai_embed_take_back( $post_id, $credentials, $account, $current, max( $old, $new_count ), $unreached );
		}
		return array(
			'state'     => 'blocked',
			'unreached' => $unreached,
			'wait'      => $still && $not_yet && skyphusion_ai_embed_index_is_new( $account, $current ),
		);
	}
	if ( ! $still ) {
		return skyphusion_ai_embed_take_back( $post_id, $credentials, $account, $current, max( $old, $new_count ), false );
	}
	// Until the extra passages are deleted, this place may hold the higher count.
	// With another index of this name by now, the place has no hash and the text is stored again.
	$held = $cut && skyphusion_ai_embed_made_at( $account, $current ) === $made ? $hash : '';
	// Every passage of the post holds the same site key.
	$site = isset( $metadata['site'] ) ? (string) $metadata['site'] : '';
	skyphusion_ai_embed_place_accepted( $post_id, $account, $current, max( $old, $new_count ), $held, false, false, $site );
	if ( $new_count < $old ) {
		$drop = array();
		$part = $new_count;
		while ( $old > $part ) {
			$drop[] = skyphusion_ai_embed_passage_id( $post_id, $part );
			++$part;
		}
		$deleted = skyphusion_ai_embed_delete_ids( $drop, $account, $current, $credentials['token'], $post_id );
		if ( 'removed' !== $deleted ) {
			// Without the hash, the next try stores the post and drops the old passages again.
			skyphusion_ai_embed_hash_set( $post_id, '' );
			skyphusion_ai_embed_pending_write( $post_id, $account, $current, $old );
			skyphusion_ai_embed_fail_set( $post_id, true );
			return array(
				'state'     => 'blocked',
				'unreached' => 'unreached' === $deleted,
			);
		}
		// The post can be hidden during this request too, and then its removal can wait.
		if ( ! skyphusion_ai_embed_still_stored( $post_id, isset( $post['post_parent'] ) ? (int) $post['post_parent'] : 0 ) ) {
			return skyphusion_ai_embed_take_back( $post_id, $credentials, $account, $current, $old, false );
		}
		$held = $cut && skyphusion_ai_embed_made_at( $account, $current ) === $made ? $hash : '';
		skyphusion_ai_embed_place_accepted( $post_id, $account, $current, $new_count, $held, false, false, $site );
		// Old text of a public post is not hidden, so a deploy need not wait for it.
		if ( ! skyphusion_ai_embed_is_public( $post_id ) ) {
			skyphusion_ai_embed_removal_stamp();
		}
	}
	// The row of the place of this store. The saved account can change during a store.
	skyphusion_ai_embed_removal_forget( skyphusion_ai_embed_pending_name( $post_id, $account, $current ) );
	skyphusion_ai_embed_hash_set( $post_id, $hash );
	skyphusion_ai_embed_part_set( $post_id, $new_count );
	skyphusion_ai_embed_fail_set( $post_id, false );
	return array( 'state' => 'embedded' );
}

/**
 * True when today's embeddings limit is spent.
 *
 * Zero means this job has no limit of its own.
 *
 * @param array<string, mixed> $config Saved choices.
 * @return bool
 */
function skyphusion_ai_embed_limit_blocked( $config ) {
	$limit = isset( $config['limit'] ) ? (int) $config['limit'] : 3000;
	if ( $limit < 1 ) {
		return false;
	}
	$today = function_exists( 'skyphusion_ai_neuron_today' ) ? skyphusion_ai_neuron_today() : gmdate( 'Y-m-d' );
	$used  = 0;
	if ( isset( $config['day'] ) && $config['day'] === $today ) {
		$used = (int) $config['neurons'];
	}
	return $used >= $limit;
}

/**
 * Add measured neurons to today's embeddings total.
 *
 * @param int $neurons Neurons from the call.
 * @return void
 */
function skyphusion_ai_embed_add_neurons( $neurons ) {
	if ( ! function_exists( 'update_option' ) ) {
		return;
	}
	$neurons = (int) $neurons;
	if ( $neurons < 0 ) {
		$neurons = 0;
	}
	// The model call can take long, and another request can change the settings in that time.
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( skyphusion_ai_embed_option_name(), 'options' );
	}
	$config = skyphusion_ai_embed_config();
	$today  = function_exists( 'skyphusion_ai_neuron_today' ) ? skyphusion_ai_neuron_today() : gmdate( 'Y-m-d' );
	$used   = 0;
	if ( isset( $config['day'] ) && $config['day'] === $today ) {
		$used = (int) $config['neurons'];
	}
	$config['day']     = $today;
	$config['neurons'] = $used + $neurons;
	update_option( skyphusion_ai_embed_option_name(), $config, false );
}

/**
 * Query for the posts a run would consider.
 *
 * Images are included only when the admin turned that choice on.
 * Private posts are included only when that choice is saved.
 *
 * @param array<string, mixed> $config Saved choices.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_query_args( $config ) {
	$types = array();
	if ( isset( $config['post_types'] ) && is_array( $config['post_types'] ) ) {
		$types = $config['post_types'];
	}
	if ( ! empty( $config['images'] ) && ! in_array( 'attachment', $types, true ) ) {
		$types[] = 'attachment';
	}
	$statuses = array( 'publish' );
	if ( isset( $config['statuses'] ) && is_array( $config['statuses'] ) && array() !== $config['statuses'] ) {
		$statuses = $config['statuses'];
	}
	if ( ! empty( $config['images'] ) && ! in_array( 'inherit', $statuses, true ) ) {
		$statuses[] = 'inherit';
	}
	return array(
		'post_type'   => $types,
		'post_status' => $statuses,
		'numberposts' => -1,
	);
}

/**
 * Posts in one counting step.
 *
 * Small on purpose. On a WordPress on Cloudflare store one admin request
 * has little memory left, so the screen never loads every post at once.
 *
 * @return int
 */
function skyphusion_ai_embed_count_size() {
	return 100;
}

/**
 * One page of the chosen posts, for the settings screen count.
 *
 * Oldest id first, so the pages do not overlap while nothing is saved.
 * The term cache is loaded only when the category and tag filter is on,
 * because only that filter reads terms.
 *
 * @param int $page Page number, from 1.
 * @param int $size Posts per page.
 * @return array<int, mixed>
 */
function skyphusion_ai_embed_collect_page( $page, $size ) {
	$page = max( 1, (int) $page );
	$size = max( 1, (int) $size );
	if ( isset( $GLOBALS['skyphusion_ai_embed_posts'] ) && is_array( $GLOBALS['skyphusion_ai_embed_posts'] ) ) {
		return array_slice( array_values( $GLOBALS['skyphusion_ai_embed_posts'] ), ( $page - 1 ) * $size, $size );
	}
	if ( ! function_exists( 'get_posts' ) ) {
		return array();
	}
	$config = skyphusion_ai_embed_config();
	$args   = skyphusion_ai_embed_query_args( $config );
	if ( array() === $args['post_type'] ) {
		return array();
	}
	$mode                           = isset( $config['tax_mode'] ) ? (string) $config['tax_mode'] : 'none';
	$args['numberposts']            = $size;
	$args['paged']                  = $page;
	$args['orderby']                = 'ID';
	$args['order']                  = 'ASC';
	$args['update_post_term_cache'] = ( 'include' === $mode || 'exclude' === $mode );
	$posts                          = get_posts( $args );
	if ( ! is_array( $posts ) ) {
		return array();
	}
	$rows = array();
	foreach ( $posts as $post ) {
		if ( is_object( $post ) ) {
			$post = get_object_vars( $post );
		}
		if ( is_array( $post ) ) {
			$rows[] = $post;
		}
	}
	return $rows;
}

/**
 * Option that keeps the last count.
 *
 * @return string
 */
function skyphusion_ai_embed_estimate_option() {
	return 'skyphusion_ai_embed_estimate';
}

/**
 * The last count, or null when the posts were never counted.
 *
 * @return array<string, int>|null
 */
function skyphusion_ai_embed_estimate_stored() {
	if ( ! function_exists( 'get_option' ) ) {
		return null;
	}
	$stored = get_option( skyphusion_ai_embed_estimate_option(), null );
	if ( ! is_array( $stored ) || ! isset( $stored['posts'], $stored['neurons'] ) ) {
		return null;
	}
	return $stored;
}

/**
 * Name of the shared option older versions used for every admin's count.
 *
 * Nothing writes it now. Reset and uninstall still delete it, so a site that
 * upgraded does not keep the stale row (issue #231).
 *
 * @return string
 */
function skyphusion_ai_embed_count_option() {
	return 'skyphusion_ai_embed_count';
}

/**
 * Prefix of the per-admin running count options.
 *
 * @return string
 */
function skyphusion_ai_embed_count_prefix() {
	return 'skyphusion_ai_embed_count_';
}

/**
 * Option that keeps the running count of one admin.
 *
 * One option for each user, so two admins counting at once never overwrite
 * each other. It is not autoloaded. It is not a transient. An external object
 * cache drops a transient before the next request.
 *
 * @param int $user User id.
 * @return string
 */
function skyphusion_ai_embed_count_user_option( $user ) {
	return skyphusion_ai_embed_count_prefix() . (string) max( 0, (int) $user );
}

/**
 * Seconds a running count stays usable. An abandoned count is removed after it.
 *
 * @return int
 */
function skyphusion_ai_embed_count_ttl() {
	return 3600;
}

/**
 * The running count of one admin, or null when there is none or it expired.
 *
 * @param int $user User id.
 * @return array<string, int>|null
 */
function skyphusion_ai_embed_count_get( $user ) {
	if ( ! function_exists( 'get_option' ) ) {
		return null;
	}
	$stored = get_option( skyphusion_ai_embed_count_user_option( $user ), null );
	if ( ! is_array( $stored ) || ! isset( $stored['page'], $stored['time'] ) ) {
		return null;
	}
	if ( (int) $stored['time'] + skyphusion_ai_embed_count_ttl() < time() ) {
		return null;
	}
	return $stored;
}

/**
 * Names of every running count option, the shared legacy one excluded.
 *
 * A database query runs when WordPress exposes $wpdb. The in-memory option
 * store is the test stand-in, read the way reset.php reads its transient store.
 *
 * @return array<int, string>
 */
function skyphusion_ai_embed_count_names() {
	$names  = array();
	$prefix = skyphusion_ai_embed_count_prefix();
	if ( isset( $GLOBALS['cfais_options'] ) && is_array( $GLOBALS['cfais_options'] ) ) {
		foreach ( array_keys( $GLOBALS['cfais_options'] ) as $name ) {
			if ( 0 === strpos( (string) $name, $prefix ) ) {
				$names[] = (string) $name;
			}
		}
	}
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_col' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'esc_like' ) && isset( $wpdb->options ) ) {
		$like = $wpdb->esc_like( $prefix ) . '%';
		// The list exists so the sweep can delete the rows. It is not a cached query.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$names[] = (string) $row;
			}
		}
	}
	return array_values( array_unique( $names ) );
}

/**
 * Delete running counts. Only the expired ones, or every one with $all.
 *
 * @param bool $all True to delete every running count, as reset does.
 * @return void
 */
function skyphusion_ai_embed_count_sweep( $all = false ) {
	if ( ! function_exists( 'delete_option' ) || ! function_exists( 'get_option' ) ) {
		return;
	}
	foreach ( skyphusion_ai_embed_count_names() as $name ) {
		if ( ! $all ) {
			$stored = get_option( $name, null );
			if ( is_array( $stored ) && isset( $stored['time'] ) && (int) $stored['time'] + skyphusion_ai_embed_count_ttl() >= time() ) {
				continue;
			}
		}
		delete_option( $name );
	}
}

/**
 * Count one page and keep the running sum for this admin.
 *
 * Page 1 starts again from zero. A later page only adds to the sum when
 * the page before it was counted, so a lost step cannot count twice.
 * Each admin has their own option, so two counts at once do not touch each
 * other. The last page stores the estimate and clears this admin's sum.
 *
 * @param int $page Page number, from 1.
 * @return array<string, mixed> state more, done, or restart.
 */
function skyphusion_ai_embed_count_step( $page ) {
	$page  = max( 1, (int) $page );
	$user  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	$tally = array(
		'posts'    => 0,
		'passages' => 0,
		'chars'    => 0,
	);
	if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
		return array( 'state' => 'restart' );
	}
	if ( 1 === $page ) {
		skyphusion_ai_embed_count_sweep();
	}
	if ( 1 < $page ) {
		$stored = skyphusion_ai_embed_count_get( $user );
		if ( ! is_array( $stored ) || (int) $stored['page'] !== $page - 1 ) {
			return array( 'state' => 'restart' );
		}
		foreach ( array_keys( $tally ) as $field ) {
			$tally[ $field ] = isset( $stored[ $field ] ) ? (int) $stored[ $field ] : 0;
		}
	}
	$config = skyphusion_ai_embed_config();
	$size   = skyphusion_ai_embed_count_size();
	$rows   = skyphusion_ai_embed_collect_page( $page, $size );
	$part   = skyphusion_ai_embed_estimate_tally( $rows, $config );
	foreach ( array_keys( $tally ) as $field ) {
		$tally[ $field ] += (int) $part[ $field ];
	}
	$seen = ( $page - 1 ) * $size + count( $rows );
	if ( count( $rows ) < $size ) {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( skyphusion_ai_embed_count_user_option( $user ) );
		}
		skyphusion_ai_embed_count_sweep();
		$estimate         = skyphusion_ai_embed_estimate_from( $tally, $config );
		$estimate['time'] = time();
		update_option( skyphusion_ai_embed_estimate_option(), $estimate, false );
		return array(
			'state'    => 'done',
			'seen'     => $seen,
			'estimate' => $estimate,
		);
	}
	$tally['page'] = $page;
	$tally['time'] = time();
	update_option( skyphusion_ai_embed_count_user_option( $user ), $tally, false );
	return array(
		'state' => 'more',
		'seen'  => $seen,
		'next'  => $page + 1,
	);
}

/**
 * The estimate as one plain sentence.
 *
 * @param array<string, mixed> $estimate Output of skyphusion_ai_embed_estimate_from().
 * @return string Plain text. The caller escapes it.
 */
function skyphusion_ai_embed_estimate_sentence( $estimate ) {
	/* translators: 1: number of posts, 2: estimated neurons, 3: passages, 4: days, 5: stored dimensions. */
	$sentence = __( 'This run would embed %1$d posts and %3$d passages. The estimate is %2$d neurons, about %4$d days, and %5$d stored dimensions. The model has not been called.', 'skyphusion-ai' );
	return sprintf(
		$sentence,
		isset( $estimate['posts'] ) ? (int) $estimate['posts'] : 0,
		isset( $estimate['neurons'] ) ? (int) $estimate['neurons'] : 0,
		isset( $estimate['passages'] ) ? (int) $estimate['passages'] : 0,
		isset( $estimate['days'] ) ? (int) $estimate['days'] : 0,
		isset( $estimate['stored'] ) ? (int) $estimate['stored'] : 0
	);
}

/**
 * Count one page for the screen. Called by the count button.
 *
 * @return void
 */
function skyphusion_ai_embed_handle_count() {
	if ( ! skyphusion_ai_embed_admin_allowed() ) {
		wp_send_json_error( null, 403 );
	}
	check_ajax_referer( 'skyphusion_ai_embed_count' );
	$page = 1;
	if ( isset( $_POST['page'] ) ) {
		$page = absint( wp_unslash( $_POST['page'] ) );
	}
	$step = skyphusion_ai_embed_count_step( $page );
	$out  = array(
		'state' => $step['state'],
		'seen'  => isset( $step['seen'] ) ? (int) $step['seen'] : 0,
		'next'  => isset( $step['next'] ) ? (int) $step['next'] : 0,
	);
	if ( 'done' === $step['state'] ) {
		$out['text'] = skyphusion_ai_embed_estimate_sentence( $step['estimate'] );
	}
	wp_send_json_success( $out );
}

/**
 * Ids of the posts that have a place record.
 *
 * @return array<int, int>
 */
function skyphusion_ai_embed_recorded_ids() {
	global $wpdb;
	if ( ! isset( $wpdb->postmeta ) || ! method_exists( $wpdb, 'get_col' ) ) {
		return array();
	}
	$found = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", skyphusion_ai_embed_places_key() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return array_map( 'intval', (array) $found );
}

/**
 * The next 200 posts whose place record has a hash, by post id.
 *
 * @param int $after Post id of the last post that was read.
 * @return array<int, int>|null Null when the query failed.
 */
function skyphusion_ai_embed_hashed_ids( $after ) {
	global $wpdb;
	if ( ! isset( $wpdb->postmeta ) || ! method_exists( $wpdb, 'get_col' ) ) {
		return array();
	}
	// The record is serialized, and an empty hash has the length 0.
	$found = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d AND meta_value REGEXP '\"hash\";s:[1-9]' ORDER BY post_id ASC LIMIT 200", skyphusion_ai_embed_places_key(), $after ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( ! is_array( $found ) || ! empty( $wpdb->last_error ) ) {
		return null;
	}
	return array_map( 'intval', $found );
}

/**
 * Clear the text hash of a post for one index, so the next pass stores the post there again.
 *
 * The place stays, so the removal of its entries is still sent.
 *
 * @param int         $post_id Post id.
 * @param string      $account Account id.
 * @param string      $index   Index name.
 * @param string|null $at_seen Write time that the caller judged. With another time nothing changes.
 * @return void
 */
function skyphusion_ai_embed_unhash( $post_id, $account, $index, $at_seen = null ) {
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $post_id, 'post_meta' );
	}
	$places = skyphusion_ai_embed_places( $post_id );
	$before = $places;
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	if ( 0 > $at || '' === $places[ $at ]['hash'] || ( null !== $at_seen && $at_seen !== $places[ $at ]['at'] ) ) {
		return;
	}
	$places[ $at ]['hash'] = '';
	skyphusion_ai_embed_places_save( $post_id, $places, $before );
}

/**
 * Delete the index only when the admin asked.
 *
 * Another request can make the index again before the records are cleared. So a
 * place and a waiting removal that are written after the delete stay.
 *
 * @param bool $confirmed True only after the admin asked.
 * @return array{state: string}
 */
function skyphusion_ai_embed_delete_index( $confirmed ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return array(
			'state'  => 'blocked',
			'reason' => 'hold',
		);
	}
	if ( ! $confirmed ) {
		return array( 'state' => 'blocked' );
	}
	$config      = skyphusion_ai_embed_config();
	$credentials = skyphusion_ai_embed_credentials();
	// An index that is gone was deleted before this answer.
	$until = skyphusion_ai_embed_now( SKYPHUSION_AI_EMBED_CLOCK_MARGIN );
	if ( skyphusion_ai_cf_bridge_on() ) {
		$proof = skyphusion_ai_embed_index_ours( $config ) ? 'ours' : 'foreign';
	} else {
		$proof = skyphusion_ai_embed_index_proof( skyphusion_ai_embed_account(), (string) $config['index'], '', $credentials['token'], true );
	}
	// The index of the saved settings can still be there on another account.
	$elsewhere = 'gone' === $proof && ! empty( $config['created'] ) && ! ( skyphusion_ai_embed_account_known( $config ) && skyphusion_ai_embed_index_ours( $config ) );
	if ( 'foreign' === $proof || 'unread' === $proof || $elsewhere ) {
		return array(
			'state'  => 'blocked',
			'reason' => 'unread' === $proof ? '' : 'not_ours',
		);
	}
	if ( 'ours' === $proof ) {
		$url    = skyphusion_ai_vectorize_url( $credentials['account_id'], (string) $config['index'], '' );
		$until  = skyphusion_ai_embed_now( SKYPHUSION_AI_EMBED_CLOCK_MARGIN );
		$result = skyphusion_ai_vectorize_request( 'DELETE', $url, $credentials['token'], '', 'application/json' );
		// An index that is not there is deleted.
		if ( is_wp_error( $result ) && ! skyphusion_ai_embed_error_is( $result, 'no_index' ) ) {
			return array( 'state' => 'blocked' );
		}
	}
	unset( $GLOBALS['skyphusion_ai_embed_proof'] );
	// The settings can change while Cloudflare answers. A new index name keeps its own settings.
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( skyphusion_ai_embed_option_name(), 'options' );
	}
	$saved = skyphusion_ai_embed_config();
	if ( $saved['index'] === $config['index'] ) {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( 'skyphusion_ai_embed_cursor' );
			delete_option( 'skyphusion_ai_embed_pin' );
			skyphusion_ai_embed_check_end();
		}
		$saved['created']      = 0;
		$saved['enabled']      = 0;
		$saved['model']        = '';
		$saved['account']      = '';
		$saved['account_seen'] = '';
		update_option( skyphusion_ai_embed_option_name(), $saved, false );
	}
	// Only the rows and places of exactly this account and index are finished.
	$account = skyphusion_ai_provider_account_id( $credentials['account_id'] );
	foreach ( (array) skyphusion_ai_embed_pending_removals() as $row ) {
		$mine = '' !== $account && $row['account'] === $account && $row['index'] === $config['index'];
		// The row is read again here, because another request can write it during this loop.
		if ( $mine && skyphusion_ai_embed_at( skyphusion_ai_embed_pending_read( $row['name'] ) ) < $until ) {
			skyphusion_ai_embed_removal_forget( $row['name'] );
		}
	}
	foreach ( skyphusion_ai_embed_recorded_ids() as $post_id ) {
		skyphusion_ai_embed_place_drop( $post_id, $account, (string) $config['index'], null, $until );
	}
	skyphusion_ai_embed_sent_sweep( $account, (string) $config['index'] );
	return array( 'state' => 'deleted' );
}

/**
 * Search the index. The query is not stored.
 *
 * @param string $query Question text.
 * @param int    $limit        How many matches to ask for.
 * @param bool   $for_operator True only for a command line report. No visitor sees it.
 * @return array<int, array<string, mixed>>|array{state: string}
 */
function skyphusion_ai_embed_search( $query, $limit, $for_operator = false ) {
	$config = skyphusion_ai_embed_config();
	if ( empty( $config['created'] ) ) {
		return array( 'state' => 'not_created' );
	}
	$query = trim( $query );
	if ( '' === $query || ! function_exists( 'skyphusion_ai_provider_embeddings' ) ) {
		return array( 'state' => 'blocked' );
	}
	$vectors = skyphusion_ai_provider_embeddings( array( $query ) );
	if ( is_wp_error( $vectors ) || ! isset( $vectors[0] ) || ! is_array( $vectors[0] ) ) {
		return array( 'state' => 'blocked' );
	}
	$limit = (int) $limit;
	if ( 1 > $limit ) {
		$limit = 5;
	}
	if ( 20 < $limit ) {
		$limit = 20;
	}
	$ask = $limit + 15;
	if ( 50 < $ask ) {
		$ask = 50;
	}
	$credentials = skyphusion_ai_embed_credentials();
	$url         = skyphusion_ai_vectorize_url( $credentials['account_id'], (string) $config['index'], 'query' );
	$body        = wp_json_encode(
		array(
			'vector'         => $vectors[0],
			'topK'           => $ask,
			'returnMetadata' => 'all',
		)
	);
	$decoded     = skyphusion_ai_vectorize_request( 'POST', $url, $credentials['token'], (string) $body, 'application/json' );
	if ( is_wp_error( $decoded ) ) {
		return array( 'state' => 'blocked' );
	}
	$rows = array();
	if ( ! isset( $decoded['result']['matches'] ) || ! is_array( $decoded['result']['matches'] ) ) {
		return $rows;
	}
	$seen = array();
	foreach ( $decoded['result']['matches'] as $match ) {
		if ( ! is_array( $match ) ) {
			continue;
		}
		$metadata = array();
		if ( isset( $match['metadata'] ) && is_array( $match['metadata'] ) ) {
			$metadata = $match['metadata'];
		}
		// Before the duplicate check, so an entry of another site hides nothing.
		if ( ! skyphusion_ai_embed_row_is_ours( $metadata ) ) {
			continue;
		}
		$matched = isset( $metadata['post_id'] ) ? (int) $metadata['post_id'] : 0;
		if ( 0 < $matched ) {
			if ( isset( $seen[ $matched ] ) ) {
				continue;
			}
			$seen[ $matched ] = true;
		}
		// Checked before the limit, so a dropped match leaves its place to the next one.
		if ( ! $for_operator && ! skyphusion_ai_reader_can_see( $matched ) ) {
			continue;
		}
		$title     = isset( $metadata['title'] ) ? (string) $metadata['title'] : '';
		$url_value = isset( $metadata['url'] ) ? skyphusion_ai_embed_public_url( (string) $metadata['url'] ) : '';
		if ( ! $for_operator ) {
			list( $title, $url_value ) = skyphusion_ai_embed_current_link( $matched, $title, $url_value );
		}
		$row = array(
			'id'      => isset( $match['id'] ) ? (string) $match['id'] : '',
			'score'   => isset( $match['score'] ) ? (float) $match['score'] : 0,
			'post_id' => $matched,
			'title'   => $title,
			'url'     => $url_value,
		);
		if ( isset( $metadata['post_type'] ) ) {
			$row['post_type'] = (string) $metadata['post_type'];
		}
		if ( isset( $metadata['image'] ) ) {
			$row['image'] = (string) $metadata['image'];
		}
		if ( isset( $metadata['sku'] ) ) {
			$row['sku'] = (string) $metadata['sku'];
		}
		if ( isset( $metadata['stock_status'] ) ) {
			$row['stock_status'] = (string) $metadata['stock_status'];
		}
		if ( array_key_exists( 'count', $metadata ) ) {
			$row['count'] = $metadata['count'];
		} elseif ( array_key_exists( 'quantity', $metadata ) ) {
			$row['quantity'] = $metadata['quantity'];
		}
		if ( array_key_exists( 'managing_stock', $metadata ) ) {
			$row['managing_stock'] = $metadata['managing_stock'];
		}
		$rows[] = $row;
		if ( count( $rows ) >= $limit ) {
			break;
		}
	}
	return $rows;
}

/**
 * Title and address of the post now, in place of the stored ones.
 *
 * The stored value stays when the post has no current one to read.
 *
 * @param int    $post_id Post id.
 * @param string $title   Stored title.
 * @param string $url     Stored address.
 * @return array{0: string, 1: string}
 */
function skyphusion_ai_embed_current_link( $post_id, $title, $url ) {
	$post = skyphusion_ai_embed_load( (int) $post_id );
	if ( null === $post || ! isset( $post['ID'] ) || (int) $post['ID'] !== (int) $post_id ) {
		return array( $title, $url );
	}
	if ( isset( $post['post_title'] ) ) {
		$title = substr( trim( (string) $post['post_title'] ), 0, 200 );
	}
	if ( function_exists( 'get_permalink' ) ) {
		$now = skyphusion_ai_embed_public_url( (string) get_permalink( (int) $post_id ) );
		if ( '' !== $now ) {
			$url = $now;
		}
	}
	return array( $title, $url );
}

/**
 * True when the current reader may see one matched post.
 *
 * The post must exist and have no password. It must also be publicly
 * viewable, or the current user must be able to read it. A match that
 * cannot be checked is not shown.
 *
 * @param int $post_id Post id.
 * @return bool
 */
function skyphusion_ai_reader_can_see( $post_id ) {
	$post_id = (int) $post_id;
	if ( 1 > $post_id ) {
		return false;
	}
	if ( skyphusion_ai_embed_is_public( $post_id ) ) {
		return true;
	}
	$post = skyphusion_ai_embed_load( $post_id );
	if ( null === $post || skyphusion_ai_embed_locked( $post ) ) {
		return false;
	}
	return function_exists( 'current_user_can' ) && current_user_can( 'read_post', $post_id );
}

/**
 * True when a visitor who is not signed in may see the post.
 *
 * @param int $post_id Post id.
 * @return bool
 */
function skyphusion_ai_embed_is_public( $post_id ) {
	$post = skyphusion_ai_embed_load( (int) $post_id );
	if ( null === $post || skyphusion_ai_embed_locked( $post ) ) {
		return false;
	}
	return function_exists( 'is_post_publicly_viewable' ) && is_post_publicly_viewable( (int) $post_id );
}

/**
 * True when this site has a deployed assistant Worker address.
 *
 * @return bool
 */
function skyphusion_ai_embed_worker_in_use() {
	// A deploy that did not finish saves a record with no address. That Worker may be live.
	return function_exists( 'skyphusion_ai_worker_saved' ) && array() !== skyphusion_ai_worker_saved();
}

/**
 * True when the assistant is on and its audience is public.
 *
 * @return bool
 */
function skyphusion_ai_embed_assistant_public() {
	$assistant = function_exists( 'skyphusion_ai_assistant_config' ) ? skyphusion_ai_assistant_config() : array();
	return ! empty( $assistant['enabled'] ) && isset( $assistant['audience'] ) && 'public' === $assistant['audience'];
}

/**
 * Message for a refused private setting.
 *
 * @return string
 */
function skyphusion_ai_embed_private_refused_text() {
	return __( 'Private posts were not included. The assistant Worker cannot check who reads an answer. Select Remove the Worker before you include private posts. If you cannot reach that Worker, or it is already deleted, use Forget this Worker. Forget this Worker does not stop a live Worker.', 'skyphusion-ai' );
}

/**
 * Cache name of the message for the current user.
 *
 * @return string
 */
function skyphusion_ai_embed_notice_key() {
	$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	return 'skyphusion_ai_embed_notice_' . $user;
}

/**
 * Keep one message for the next admin screen.
 *
 * @param string $text    Message.
 * @param bool   $success True for the message of an action that worked. It is kept as a list with one text.
 * @return void
 */
function skyphusion_ai_embed_notice( $text, $success = false ) {
	if ( function_exists( 'set_transient' ) ) {
		set_transient( skyphusion_ai_embed_notice_key(), $success ? array( (string) $text ) : (string) $text, 300 );
	}
}

/**
 * Print the kept message, and warn about a saved Worker that the settings do not allow.
 *
 * @return void
 */
function skyphusion_ai_embed_print_notice() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$messages = array();
	if ( function_exists( 'get_transient' ) && function_exists( 'delete_transient' ) ) {
		$stored = get_transient( skyphusion_ai_embed_notice_key() );
		if ( is_string( $stored ) && '' !== $stored ) {
			$messages[] = $stored;
			delete_transient( skyphusion_ai_embed_notice_key() );
		} elseif ( is_array( $stored ) && isset( $stored[0] ) && is_string( $stored[0] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $stored[0] ) . '</p></div>';
			delete_transient( skyphusion_ai_embed_notice_key() );
		}
	}
	if ( skyphusion_ai_embed_worker_in_use() && in_array( 'private', skyphusion_ai_embed_config()['statuses'], true ) ) {
		$messages[] = __( 'Private posts are in the index that the assistant Worker reads. Turn off Include private posts. Then select Deploy the Worker, or select Remove the Worker.', 'skyphusion-ai' );
	}
	if ( skyphusion_ai_embed_worker_in_use() && ! skyphusion_ai_embed_assistant_public() ) {
		$messages[] = __( 'The assistant is off or its audience is not public. The saved assistant Worker still answers every visitor. A setting change does not change a live Worker. Select Remove the Worker. If you cannot reach that Worker, or it is already deleted, use Forget this Worker. Forget this Worker does not stop a live Worker.', 'skyphusion-ai' );
	} elseif ( function_exists( 'skyphusion_ai_worker_current_url' ) && '' !== skyphusion_ai_worker_url() && '' === skyphusion_ai_worker_current_url() ) {
		// One notice for the Worker. The one above names the removal, which a deploy would need first.
		$messages[] = __( 'The assistant Worker is from an older version or for another site address. The assistant and member search do not use it. Deploy the Worker again.', 'skyphusion-ai' );
	}
	foreach ( $messages as $message ) {
		echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
	}
}

/**
 * Query for the stored posts that may be hidden.
 *
 * Without a list of viewable types, every stored post is a candidate.
 *
 * @param object $wpdb Database object.
 * @return string
 */
function skyphusion_ai_embed_hidden_query( $wpdb ) {
	$types = array();
	if ( isset( $wpdb->posts ) && function_exists( 'get_post_types' ) && function_exists( 'is_post_type_viewable' ) ) {
		$types = array_values( array_filter( get_post_types(), 'is_post_type_viewable' ) );
	}
	$keys = array( skyphusion_ai_embed_hash_key(), skyphusion_ai_embed_part_key(), skyphusion_ai_embed_places_key(), skyphusion_ai_embed_fail_key() );
	if ( array() === $types ) {
		return $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s)", $keys[0], $keys[1], $keys[2], $keys[3] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$marks = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
	$sql   = "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} AS m"
		. " LEFT JOIN {$wpdb->posts} AS p ON p.ID = m.post_id"
		. " LEFT JOIN {$wpdb->posts} AS above ON above.ID = p.post_parent"
		. ' WHERE m.meta_key IN (%s, %s, %s, %s) AND ( p.ID IS NULL'
		. " OR p.post_password <> '' OR ( p.post_status <> 'publish' AND NOT ( p.post_status = 'inherit' AND p.post_type = 'attachment' ) )"
		. " OR ( p.post_type = 'attachment' AND above.ID IS NOT NULL AND ( above.post_password <> '' OR above.post_status <> 'publish' ) )"
		. " OR p.post_type NOT IN ({$marks}) )";
	return $wpdb->prepare( $sql, array_merge( $keys, $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

/**
 * Ids of stored posts that a visitor must not see.
 *
 * The database first drops the stored posts that are published, open, and
 * of a viewable type. The rest are checked one by one. Null means the list
 * could not be read.
 *
 * With a limit, each call checks another part of a long list. A post with a
 * removal that waits is checked last, because that removal has its own run.
 *
 * @param int $most The number of posts to check, or zero for all.
 * @return array<int, int>|null
 */
function skyphusion_ai_embed_hidden_ids( $most = 0 ) {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) || ! isset( $wpdb->postmeta ) ) {
		return null;
	}
	$query = skyphusion_ai_embed_hidden_query( $wpdb );
	// A current answer is needed here, so this read is not cached.
	$found = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( ! is_array( $found ) || ! empty( $wpdb->last_error ) ) {
		return null;
	}
	if ( 0 < $most ) {
		shuffle( $found );
		$found   = array_map( 'intval', $found );
		$waiting = array_column( (array) skyphusion_ai_embed_pending_removals(), 'post_id' );
		$found   = array_slice( array_merge( array_diff( $found, $waiting ), array_intersect( $found, $waiting ) ), 0, $most );
	}
	$hidden = array();
	$seen   = 0;
	foreach ( $found as $id ) {
		$id = (int) $id;
		// Core can change the parent of an image and leave the old post in the cache.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'posts' );
		}
		if ( skyphusion_ai_embed_may_be_held( $id ) && ! skyphusion_ai_embed_is_public( $id ) ) {
			$hidden[] = $id;
		}
		++$seen;
		if ( 0 === $seen % 100 ) {
			skyphusion_ai_embed_forget_batch();
		}
	}
	return $hidden;
}

/**
 * Why kept removals stop a deploy. An empty string means there are none.
 *
 * @return string
 */
function skyphusion_ai_embed_pending_refusal() {
	// The Worker reads the current index only.
	$pending = skyphusion_ai_embed_pending_here();
	if ( array() === $pending ) {
		return '';
	}
	foreach ( (array) $pending as $row ) {
		if ( skyphusion_ai_embed_is_public( $row['post_id'] ) ) {
			return __( 'The Worker was not deployed. An edited public post could not be stored again, so old text of it may still be in the index. Check the Cloudflare account, the embeddings model, and the daily limit. Then deploy again.', 'skyphusion-ai' );
		}
	}
	return __( 'The Worker was not deployed. Some entries could not be removed from the index. Deploy again after the Cloudflare account and the index work.', 'skyphusion-ai' );
}

/**
 * Why the assistant Worker must not be deployed now, or null.
 *
 * The Worker cannot check a reader. The assistant must be on and public,
 * private posts must be off, and the site records must name no hidden
 * stored post. A hidden post found here is removed. A deploy also stops
 * while a removal has not finished, and for five minutes after one,
 * because the index needs a short time to apply it.
 *
 * @return WP_Error|null
 */
function skyphusion_ai_embed_worker_refusal() {
	$config = skyphusion_ai_embed_config();
	$text   = '';
	if ( ! skyphusion_ai_embed_assistant_public() ) {
		$text = __( 'The Worker was not deployed. It answers every visitor. Turn on the assistant and set its audience to public first.', 'skyphusion-ai' );
	} elseif ( in_array( 'private', $config['statuses'], true ) ) {
		$text = __( 'The Worker was not deployed. It cannot check who reads an answer. Turn off Include private posts first.', 'skyphusion-ai' );
	} else {
		skyphusion_ai_embed_retry_removals();
		$text = skyphusion_ai_embed_remove_hidden( $config );
		if ( '' === $text ) {
			$text = skyphusion_ai_embed_pending_refusal();
		}
		if ( '' === $text && skyphusion_ai_embed_removal_recent() ) {
			$text = __( 'The Worker was not deployed. Entries were removed from the index a short time ago. Wait five minutes, then deploy again.', 'skyphusion-ai' );
		}
	}
	if ( '' === $text ) {
		return null;
	}
	skyphusion_ai_embed_notice( $text );
	return new WP_Error( 'skyphusion_ai_worker', $text );
}

/**
 * Remove stored hidden posts. An empty string means there were none.
 *
 * @param array<string, mixed> $config Saved choices.
 * @return string
 */
function skyphusion_ai_embed_remove_hidden( $config ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_text();
	}
	$failed = __( 'The Worker was not deployed. The plugin could not remove hidden posts from the index, or could not check for them. Deploy again after the Cloudflare account and the index work.', 'skyphusion-ai' );
	$hidden = skyphusion_ai_embed_hidden_ids();
	if ( null === $hidden ) {
		return $failed;
	}
	if ( array() === $hidden ) {
		return '';
	}
	$credentials = skyphusion_ai_embed_credentials();
	if ( '' === $credentials['account_id'] || '' === $credentials['token'] ) {
		return $failed;
	}
	// A post with a removal that waits goes last, so one refused post cannot block the others.
	$waiting = array_map( 'intval', array_column( skyphusion_ai_embed_pending_removals(), 'post_id' ) );
	$hidden  = array_merge( array_diff( $hidden, $waiting ), array_intersect( $hidden, $waiting ) );
	$deleted = false;
	foreach ( $hidden as $id ) {
		$removed = skyphusion_ai_embed_remove( $id, $config, $credentials );
		if ( 'blocked' === $removed['state'] ) {
			return $failed;
		}
		$deleted = $deleted || 'removed' === $removed['state'];
	}
	// Entries that are not in this index do not stop a deploy.
	if ( ! $deleted ) {
		return '';
	}
	return __( 'The Worker was not deployed. Hidden posts were still in the index, and the plugin removed them. Wait a few minutes, then deploy again.', 'skyphusion-ai' );
}

/**
 * Remove some stored posts that are not public, when a step cannot store.
 *
 * One call checks at most 200 posts and removes at most 20. A private post that
 * the owner allowed stays, also when the plugin cannot check for a Worker. It is
 * removed when a Worker can read it. A removal that is refused waits as any other.
 *
 * @param array<string, mixed>  $config      Saved choices.
 * @param array<string, string> $credentials Account id and token.
 * @return void
 */
function skyphusion_ai_embed_remove_some_hidden( $config, $credentials ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return;
	}
	$left = 20;
	foreach ( (array) skyphusion_ai_embed_hidden_ids( 200 ) as $id ) {
		$rule = skyphusion_ai_embed_private_rule();
		if ( skyphusion_ai_embed_still_stored( $id, 0, '', 'cannot' === $rule ? 'allow' : $rule ) ) {
			continue;
		}
		$removed = skyphusion_ai_embed_remove( $id, $config, $credentials );
		--$left;
		if ( ! empty( $removed['unreached'] ) || 0 >= $left ) {
			return;
		}
	}
}

/**
 * Save the admin's choice. This does not call the model.
 *
 * An index of this site keeps its name. A name that is in use can be changed.
 * A name that is not saved gives a message.
 *
 * @param array<string, mixed> $posted Form fields.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_apply( $posted ) {
	$config = skyphusion_ai_embed_config();
	$index  = '';
	if ( isset( $posted['index'] ) ) {
		$index = skyphusion_ai_embed_index_name( $posted['index'] );
	}
	$cursor = skyphusion_ai_embed_cursor();
	$taken  = '' !== $cursor['reason'];
	$told   = array();
	if ( '' !== $index && $index !== $config['index'] && ( skyphusion_ai_embed_site_hold() || skyphusion_ai_embed_copied_index( skyphusion_ai_embed_account(), $index ) ) ) {
		$told[]          = skyphusion_ai_embed_site_hold() ? skyphusion_ai_embed_hold_text() : skyphusion_ai_embed_copied_text();
		$index           = $config['index'];
		$posted['index'] = $index;
	}
	// A saved Worker reads the index by its name, so it is removed first.
	if ( '' !== $index && $index !== $config['index'] && ( ! skyphusion_ai_embed_index_ours( $config ) || ( $taken && ! skyphusion_ai_embed_worker_in_use() ) ) ) {
		// The new index is empty, so a run that stopped goes on from the first post.
		if ( $taken ) {
			$cursor['after']    = 0;
			$cursor['seen']     = 0;
			$cursor['failed']   = 0;
			$cursor['embedded'] = 0;
			$cursor['reason']   = '';
			skyphusion_ai_embed_cursor_save( $cursor );
		}
		// The new name has no index yet, so the next run makes or checks one.
		$config['index']        = $index;
		$config['created']      = 0;
		$config['account']      = '';
		$config['account_seen'] = '';
	} elseif ( $index !== $config['index'] && '' !== trim( (string) ( $posted['index'] ?? '' ) ) ) {
		$told[] = skyphusion_ai_embed_index_kept_text( '' !== $index, $taken );
	}
	if ( isset( $posted['post_types'] ) && is_array( $posted['post_types'] ) ) {
		$config['post_types'] = skyphusion_ai_embed_names( $posted['post_types'] );
	}
	if ( isset( $posted['fields'] ) && is_array( $posted['fields'] ) ) {
		$config['fields'] = skyphusion_ai_embed_field_list( $posted['fields'] );
	}
	if ( isset( $posted['related'] ) ) {
		$config['related'] = empty( $posted['related'] ) ? 0 : 1;
	}
	if ( isset( $posted['related_place'] ) ) {
		$place                   = (string) $posted['related_place'];
		$config['related_place'] = in_array( $place, array( 'after', 'before', 'paragraph' ), true ) ? $place : 'after';
	}
	if ( isset( $posted['related_paragraph'] ) && is_numeric( $posted['related_paragraph'] ) ) {
		$paragraph = (int) $posted['related_paragraph'];
		if ( 1 > $paragraph ) {
			$paragraph = 1;
		}
		if ( 20 < $paragraph ) {
			$paragraph = 20;
		}
		$config['related_paragraph'] = $paragraph;
	}
	if ( isset( $posted['related_why'] ) ) {
		$config['related_why'] = empty( $posted['related_why'] ) ? 0 : 1;
	}
	if ( isset( $posted['private'] ) ) {
		$statuses = array( 'publish' );
		if ( ! empty( $posted['private'] ) ) {
			if ( skyphusion_ai_embed_worker_in_use() ) {
				$told[] = skyphusion_ai_embed_private_refused_text();
			} else {
				$statuses[] = 'private';
			}
		}
		$config['statuses'] = $statuses;
	}
	if ( isset( $posted['images'] ) ) {
		$config['images'] = empty( $posted['images'] ) ? 0 : 1;
	}
	if ( isset( $posted['after'] ) ) {
		$after           = (string) $posted['after'];
		$config['after'] = ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $after ) ) ? $after : '';
	}
	if ( isset( $posted['tax_mode'] ) ) {
		$tax                = (string) $posted['tax_mode'];
		$config['tax_mode'] = in_array( $tax, array( 'include', 'exclude' ), true ) ? $tax : 'none';
	}
	if ( isset( $posted['terms'] ) && is_array( $posted['terms'] ) ) {
		$config['terms'] = skyphusion_ai_embed_names( $posted['terms'] );
	}
	if ( isset( $posted['limit'] ) && is_numeric( $posted['limit'] ) && (int) $posted['limit'] >= 0 ) {
		$config['limit'] = (int) $posted['limit'];
	}
	update_option( skyphusion_ai_embed_option_name(), $config, false );
	if ( array() !== $told ) {
		skyphusion_ai_embed_notice( implode( ' ', $told ) );
	}
	return skyphusion_ai_embed_config();
}

/**
 * Why a posted index name was not saved.
 *
 * @param bool $valid True when the name fits the rule for index names.
 * @param bool $taken True when the saved name cannot be used.
 * @return string
 */
function skyphusion_ai_embed_index_kept_text( $valid, $taken ) {
	if ( ! $valid ) {
		return __( 'The index name was not changed. Use lowercase letters, digits and hyphens. Start with a letter. Use at most 32 characters.', 'skyphusion-ai' );
	}
	if ( ! skyphusion_ai_embed_worker_in_use() ) {
		return __( 'The index name was not changed, because the plugin still uses the saved index. Press Delete index first, then save the new name.', 'skyphusion-ai' );
	}
	$text = __( 'The index name was not changed, because the assistant Worker reads the saved index. Remove the Worker first.', 'skyphusion-ai' );
	return $taken ? $text : $text . ' ' . __( 'Then press Delete index, and save the new name.', 'skyphusion-ai' );
}

/**
 * Load one post as an array.
 *
 * @param int $post_id Post id.
 * @return array<string, mixed>|null
 */
function skyphusion_ai_embed_load( $post_id ) {
	if ( ! function_exists( 'get_post' ) ) {
		return null;
	}
	$post = get_post( (int) $post_id );
	if ( is_object( $post ) ) {
		$post = get_object_vars( $post );
	}
	if ( ! is_array( $post ) ) {
		return null;
	}
	return $post;
}

/**
 * Save hook. Autosave and revisions do not call the model.
 *
 * @param int $post_id Post id.
 * @return void
 */
function skyphusion_ai_embed_on_save( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) {
		return;
	}
	if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) {
		return;
	}
	$post = skyphusion_ai_embed_load( $post_id );
	if ( ! is_array( $post ) ) {
		return;
	}
	skyphusion_ai_embed_sync_post( $post );
	skyphusion_ai_embed_sync_images( $post );
}

/**
 * The images of a post that the index may hold.
 *
 * @param int $parent_id Post id.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_embed_held_images( $parent_id ) {
	if ( 1 > $parent_id || ! function_exists( 'get_posts' ) ) {
		return array();
	}
	$children = get_posts(
		array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'post_parent' => $parent_id,
			'numberposts' => -1,
		)
	);
	$held     = array();
	foreach ( (array) $children as $child ) {
		$child = is_object( $child ) ? get_object_vars( $child ) : $child;
		if ( is_array( $child ) && isset( $child['ID'], $child['post_parent'] ) && (int) $child['post_parent'] === $parent_id && skyphusion_ai_embed_may_be_held( (int) $child['ID'] ) ) {
			$held[] = $child;
		}
	}
	return $held;
}

/**
 * Check the images of a post that visitors cannot open.
 *
 * At most 20 are checked now. After that, or when a request gets no reply, the
 * rest are kept for the cron task.
 *
 * @param array<int, array<string, mixed>> $images Images that the index may hold.
 * @return void
 */
function skyphusion_ai_embed_check_images( $images ) {
	$left = 20;
	foreach ( $images as $image ) {
		if ( 0 === $left ) {
			skyphusion_ai_embed_removal_pending( (int) $image['ID'], skyphusion_ai_embed_part_count( (int) $image['ID'] ) );
			continue;
		}
		$result = skyphusion_ai_embed_sync_post( $image );
		$left   = empty( $result['unreached'] ) ? $left - 1 : 0;
	}
}

/**
 * Remove the stored images of a post that visitors can no longer open.
 *
 * @param array<string, mixed> $post The saved post.
 * @return void
 */
function skyphusion_ai_embed_sync_images( $post ) {
	$parent = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
	if ( 1 > $parent || skyphusion_ai_embed_is_public( $parent ) ) {
		return;
	}
	skyphusion_ai_embed_check_images( skyphusion_ai_embed_held_images( $parent ) );
}

/**
 * Check an image again after the media library attaches or detaches it.
 *
 * Core changes the parent with direct SQL and clears the cache after this
 * action, so the cache is cleared first.
 *
 * @param string $action        attach or detach.
 * @param int    $attachment_id Image ID.
 * @return void
 */
function skyphusion_ai_embed_on_attach( $action, $attachment_id ) {
	unset( $action );
	if ( function_exists( 'clean_post_cache' ) ) {
		clean_post_cache( (int) $attachment_id );
	}
	skyphusion_ai_embed_on_save( (int) $attachment_id );
}

/**
 * Delete hook. The vector is removed when the index exists.
 *
 * Core then moves the images of the post to its parent, so they are noted here
 * and checked after the delete.
 *
 * @param int $post_id Post id.
 * @return void
 */
function skyphusion_ai_embed_on_delete( $post_id ) {
	$post = skyphusion_ai_embed_load( $post_id );
	if ( ! is_array( $post ) ) {
		$post = array(
			'ID'            => (int) $post_id,
			'post_status'   => 'trash',
			'post_type'     => 'post',
			'post_password' => '',
			'post_title'    => '',
			'post_content'  => '',
			'post_excerpt'  => '',
		);
	}
	$post['post_status'] = 'trash';
	skyphusion_ai_embed_sync_post( $post );
	$images = array_column( skyphusion_ai_embed_held_images( (int) $post_id ), 'ID' );
	if ( array() !== $images ) {
		$GLOBALS['skyphusion_ai_embed_moved_images'][ (int) $post_id ] = $images;
	}
}

/**
 * After a delete: check the images that core moved to the parent of the post.
 *
 * Core moves them with direct SQL and does not clear their cache, so the cache
 * is cleared here. An image that visitors can still open stays.
 *
 * @param int $post_id Post id.
 * @return void
 */
function skyphusion_ai_embed_after_delete( $post_id ) {
	$ids = $GLOBALS['skyphusion_ai_embed_moved_images'][ (int) $post_id ] ?? array();
	unset( $GLOBALS['skyphusion_ai_embed_moved_images'][ (int) $post_id ] );
	$hidden = array();
	foreach ( $ids as $id ) {
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( (int) $id );
		}
		$image = skyphusion_ai_embed_load( (int) $id );
		if ( null !== $image && ! skyphusion_ai_embed_is_public( (int) $id ) ) {
			$hidden[] = $image;
		}
	}
	skyphusion_ai_embed_check_images( $hidden );
}

/**
 * Stop when the current user cannot manage the site.
 *
 * @return bool
 */
function skyphusion_ai_embed_admin_allowed() {
	if ( ! function_exists( 'current_user_can' ) ) {
		return false;
	}
	return current_user_can( 'manage_options' );
}

/**
 * Notice for an index written with older metadata.
 *
 * It says what is stale and what a rebuild costs, and offers the button. The
 * re-embed starts only when the admin presses it.
 *
 * @param array<string, mixed>|null $estimate Stored count, or null.
 * @return void
 */
function skyphusion_ai_embed_render_schema_notice( $estimate ) {
	// A rebuild of an index with a refused name stores nothing.
	if ( ! function_exists( 'esc_html' ) || skyphusion_ai_embed_site_hold() || ! skyphusion_ai_embed_schema_behind() || '' !== skyphusion_ai_embed_name_refused() ) {
		return;
	}
	echo '<div class="notice notice-warning inline skyphusion-ai-embed-schema">';
	echo '<p>' . esc_html__( 'The entries in your index were stored by an older version or for another site address. Some pages can be missing from search, related posts and the assistant until you rebuild.', 'skyphusion-ai' ) . '</p>';
	if ( is_array( $estimate ) ) {
		echo '<p>' . esc_html( skyphusion_ai_embed_estimate_sentence( $estimate ) ) . '</p>';
		echo '<p>' . esc_html__( 'A rebuild embeds every included post again, so this is its cost in Workers AI neurons. Press Count the posts for a fresh figure.', 'skyphusion-ai' ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'A rebuild embeds every included post again and spends Workers AI neurons. Press Count the posts to see the cost first.', 'skyphusion-ai' ) . '</p>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_embed_rebuild" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_embed_rebuild' );
	}
	echo '<button type="submit" class="button">' . esc_html__( 'Rebuild the index', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
	echo '</div>';
}

/**
 * Print the estimate and the run control.
 *
 * @return void
 */
function skyphusion_ai_embed_render() {
	if ( ! function_exists( 'esc_html' ) ) {
		return;
	}
	$config   = skyphusion_ai_embed_config();
	$estimate = skyphusion_ai_embed_estimate_stored();
	echo '<hr />';
	echo '<h2>' . esc_html__( 'Embeddings', 'skyphusion-ai' ) . '</h2>';
	echo '<p class="skyphusion-ai-embed-estimate" aria-live="polite">';
	if ( null === $estimate ) {
		echo esc_html__( 'The posts have not been counted. Press Count the posts to see what a run would embed.', 'skyphusion-ai' );
	} else {
		echo esc_html( skyphusion_ai_embed_estimate_sentence( $estimate ) );
	}
	echo '</p>';
	skyphusion_ai_embed_render_schema_notice( $estimate );
	if ( '' === skyphusion_ai_embed_site_key() ) {
		echo '<div class="notice notice-warning inline skyphusion-ai-embed-site"><p>' . esc_html__( 'The plugin cannot read a host from the Site Address in Settings, General. Search, related posts and the assistant show no pages from the index.', 'skyphusion-ai' ) . '</p></div>';
	}
	$nonce = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'skyphusion_ai_embed_count' ) : '';
	/* translators: %d is the number of posts read so far. */
	$working = __( 'Counting. %d posts read so far.', 'skyphusion-ai' );
	echo '<p><button type="button" class="button skyphusion-ai-embed-count"';
	echo ' data-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"';
	echo ' data-nonce="' . esc_attr( $nonce ) . '"';
	echo ' data-working="' . esc_attr( $working ) . '"';
	echo ' data-failed="' . esc_attr( __( 'The count stopped. Press Count the posts to start again.', 'skyphusion-ai' ) ) . '">';
	echo esc_html__( 'Count the posts', 'skyphusion-ai' ) . '</button></p>';
	echo '<p>' . esc_html__( 'The count reads the posts in small steps, so a large store does not slow this screen. Count again after you change the choices below.', 'skyphusion-ai' ) . '</p>';
	echo '<p>' . esc_html__( 'Password-protected posts stay out. The embeddings limit does not stop the other tools.', 'skyphusion-ai' ) . '</p>';
	skyphusion_ai_embed_render_progress();
	skyphusion_ai_embed_render_check();
	skyphusion_ai_embed_render_unfinished();
	skyphusion_ai_embed_render_private();
	// With a refused name, the notice about the name is the only text about the index.
	$named = '' === skyphusion_ai_embed_name_refused();
	if ( $named && skyphusion_ai_embed_index_confirmed( $config ) ) {
		echo '<p>' . esc_html__( 'The index exists. A saved post is sent again only when its text changes.', 'skyphusion-ai' ) . '</p>';
	} elseif ( $named && ! empty( $config['created'] ) ) {
		echo '<p class="notice notice-warning inline">' . esc_html__( 'The index was not checked on the Cloudflare account that is saved now. Press Run. The run checks the account, and creates the index if it is not there.', 'skyphusion-ai' ) . '</p>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_embed_save" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_embed_save' );
	}
	echo '<p><label>' . esc_html__( 'Index name', 'skyphusion-ai' ) . ' ';
	echo '<input type="text" id="skyphusion-ai-embed-index" name="skyphusion_ai_embed_index" value="' . esc_attr( (string) $config['index'] ) . '" /></label></p>';
	echo '<p><label><input type="checkbox" name="skyphusion_ai_related" value="1"';
	if ( ! empty( $config['related'] ) ) {
		echo ' checked="checked"';
	}
	echo ' /> ' . esc_html__( 'Show related posts on a single post or product.', 'skyphusion-ai' ) . '</label></p>';
	echo '<p><label>' . esc_html__( 'Where the list goes.', 'skyphusion-ai' ) . ' ';
	echo '<select name="skyphusion_ai_related_place">';
	$related_places = array(
		'after'     => __( 'After the content.', 'skyphusion-ai' ),
		'before'    => __( 'Before the content.', 'skyphusion-ai' ),
		'paragraph' => __( 'After a paragraph.', 'skyphusion-ai' ),
	);
	foreach ( $related_places as $related_mode => $related_label ) {
		echo '<option value="' . esc_attr( $related_mode ) . '"';
		if ( (string) $config['related_place'] === $related_mode ) {
			echo ' selected="selected"';
		}
		echo '>' . esc_html( $related_label ) . '</option>';
	}
	echo '</select></label></p>';
	echo '<p><label>' . esc_html__( 'Paragraph number.', 'skyphusion-ai' ) . ' ';
	echo '<input type="number" name="skyphusion_ai_related_paragraph" value="' . esc_attr( (string) $config['related_paragraph'] ) . '" min="1" max="20" step="1" /></label></p>';
	echo '<p><label><input type="checkbox" name="skyphusion_ai_related_why" value="1"';
	if ( ! empty( $config['related_why'] ) ) {
		echo ' checked="checked"';
	}
	echo ' /> ' . esc_html__( 'Say why each page matches.', 'skyphusion-ai' ) . '</label></p>';
	echo '<p><label><input type="checkbox" name="skyphusion_ai_embed_private" value="1"';
	if ( in_array( 'private', $config['statuses'], true ) ) {
		echo ' checked="checked"';
	}
	echo ' /> ' . esc_html__( 'Include private posts.', 'skyphusion-ai' ) . '</label></p>';
	echo '<p><label><input type="checkbox" name="skyphusion_ai_embed_images" value="1"';
	if ( ! empty( $config['images'] ) ) {
		echo ' checked="checked"';
	}
	echo ' /> ' . esc_html__( 'Include images.', 'skyphusion-ai' ) . '</label></p>';
	echo '<p><label>' . esc_html__( 'Only posts on or after this date.', 'skyphusion-ai' ) . ' ';
	echo '<input type="text" name="skyphusion_ai_embed_after" value="' . esc_attr( (string) $config['after'] ) . '" /></label></p>';
	echo '<p><label>' . esc_html__( 'Categories and tags.', 'skyphusion-ai' ) . ' ';
	echo '<select name="skyphusion_ai_embed_tax">';
	$tax_labels = array(
		'none'    => __( 'Keep every category and tag.', 'skyphusion-ai' ),
		'include' => __( 'Only these slugs.', 'skyphusion-ai' ),
	);
	foreach ( $tax_labels as $mode => $label ) {
		echo '<option value="' . esc_attr( $mode ) . '"';
		if ( $mode === $config['tax_mode'] ) {
			echo ' selected="selected"';
		}
		echo '>' . esc_html( $label ) . '</option>';
	}
	$leave_out = 'exclude';
	echo '<option value="' . esc_attr( $leave_out ) . '"';
	if ( $leave_out === (string) $config['tax_mode'] ) {
		echo ' selected="selected"';
	}
	echo '>' . esc_html__( 'Leave these slugs out.', 'skyphusion-ai' ) . '</option>';
	echo '</select></label></p>';
	echo '<p><label>' . esc_html__( 'Slugs, separated by commas.', 'skyphusion-ai' ) . ' ';
	echo '<input type="text" name="skyphusion_ai_embed_terms" value="' . esc_attr( implode( ', ', $config['terms'] ) ) . '" /></label></p>';
	echo '<p><label>' . esc_html__( 'Daily embeddings limit, in neurons. Zero means this job has no limit of its own.', 'skyphusion-ai' ) . ' ';
	echo '<input type="number" name="skyphusion_ai_embed_limit" value="' . esc_attr( (string) $config['limit'] ) . '" min="0" step="1" /></label></p>';
	echo '<p>' . esc_html__( 'An editor can leave one post out.', 'skyphusion-ai' ) . '</p>';
	echo '<button type="submit">' . esc_html__( 'Save the embedding choice', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_embed_run" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_embed_run' );
	}
	echo '<button type="submit">' . esc_html__( 'Run the embedding sync', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
	if ( ! empty( $config['created'] ) ) {
		skyphusion_ai_embed_render_delete();
	}
}

/**
 * The form that deletes the index.
 *
 * @return void
 */
function skyphusion_ai_embed_render_delete() {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_embed_delete" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_embed_delete' );
	}
	echo '<p>' . esc_html__( 'Delete index removes the index from Cloudflare and turns embeddings off. The posts of this site stay. To start again, save an index name that was never used, then press Run the embedding sync. The run turns embeddings on and stores every post again.', 'skyphusion-ai' ) . '</p>';
	echo '<p><label><input type="checkbox" name="skyphusion_ai_embed_delete_confirm" value="1" required /> ' . esc_html__( 'I want to delete the index.', 'skyphusion-ai' ) . '</label></p>';
	echo '<button type="submit">' . esc_html__( 'Delete index', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
}

/**
 * Read the save form and store the choice.
 *
 * @return void
 */
function skyphusion_ai_embed_handle_save() {
	if ( ! skyphusion_ai_embed_admin_allowed() ) {
		return;
	}
	check_admin_referer( 'skyphusion_ai_embed_save' );
	$index = '';
	if ( isset( $_POST['skyphusion_ai_embed_index'] ) ) {
		$index = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_embed_index'] ) );
	}
	$related = '';
	if ( isset( $_POST['skyphusion_ai_related'] ) ) {
		$related = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_related'] ) );
	}
	$related_place = '';
	if ( isset( $_POST['skyphusion_ai_related_place'] ) ) {
		$related_place = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_related_place'] ) );
	}
	$related_paragraph = '';
	if ( isset( $_POST['skyphusion_ai_related_paragraph'] ) ) {
		$related_paragraph = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_related_paragraph'] ) );
	}
	$related_why = '';
	if ( isset( $_POST['skyphusion_ai_related_why'] ) ) {
		$related_why = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_related_why'] ) );
	}
	$private = '';
	if ( isset( $_POST['skyphusion_ai_embed_private'] ) ) {
		$private = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_embed_private'] ) );
	}
	$images = '';
	if ( isset( $_POST['skyphusion_ai_embed_images'] ) ) {
		$images = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_embed_images'] ) );
	}
	$after = '';
	if ( isset( $_POST['skyphusion_ai_embed_after'] ) ) {
		$after = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_embed_after'] ) );
	}
	$tax = '';
	if ( isset( $_POST['skyphusion_ai_embed_tax'] ) ) {
		$tax = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_embed_tax'] ) );
	}
	$terms = array();
	if ( isset( $_POST['skyphusion_ai_embed_terms'] ) ) {
		$raw   = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_embed_terms'] ) );
		$terms = array_map( 'trim', explode( ',', $raw ) );
	}
	$limit = null;
	if ( isset( $_POST['skyphusion_ai_embed_limit'] ) ) {
		$limit = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_embed_limit'] ) );
	}
	skyphusion_ai_embed_apply(
		array(
			'index'             => $index,
			'related'           => $related,
			'related_place'     => $related_place,
			'related_paragraph' => $related_paragraph,
			'related_why'       => $related_why,
			'private'           => $private,
			'images'            => $images,
			'after'             => $after,
			'tax_mode'          => $tax,
			'terms'             => $terms,
			'limit'             => $limit,
		)
	);
	skyphusion_ai_embed_redirect();
}

/**
 * Run one step after the admin presses the button.
 *
 * The cron event runs the next steps until the pass is done.
 *
 * @return void
 */
function skyphusion_ai_embed_handle_run() {
	if ( ! skyphusion_ai_embed_admin_allowed() ) {
		return;
	}
	check_admin_referer( 'skyphusion_ai_embed_run' );
	if ( skyphusion_ai_embed_hold_refused() ) {
		return;
	}
	$result = skyphusion_ai_embed_step_now();
	if ( isset( $result['state'] ) && 'busy' === $result['state'] ) {
		skyphusion_ai_embed_busy_flag();
	}
	skyphusion_ai_embed_refused_flag( $result );
	skyphusion_ai_embed_redirect();
}

/**
 * Rebuild the index after the admin presses the button in the notice.
 *
 * @return void
 */
function skyphusion_ai_embed_handle_rebuild() {
	if ( ! skyphusion_ai_embed_admin_allowed() ) {
		return;
	}
	check_admin_referer( 'skyphusion_ai_embed_rebuild' );
	if ( skyphusion_ai_embed_hold_refused() ) {
		return;
	}
	if ( skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		if ( skyphusion_ai_embed_rebuild_start() ) {
			skyphusion_ai_embed_refused_flag( skyphusion_ai_embed_step_now() );
		} else {
			skyphusion_ai_embed_busy_flag();
		}
	}
	skyphusion_ai_embed_redirect();
}

/**
 * Delete the index after the admin presses that button.
 *
 * @return void
 */
function skyphusion_ai_embed_handle_delete() {
	if ( ! skyphusion_ai_embed_admin_allowed() ) {
		return;
	}
	check_admin_referer( 'skyphusion_ai_embed_delete' );
	if ( skyphusion_ai_embed_hold_refused() ) {
		return;
	}
	$confirmed = isset( $_POST['skyphusion_ai_embed_delete_confirm'] );
	$result    = skyphusion_ai_embed_delete_index( $confirmed );
	if ( 'not_ours' === ( $result['reason'] ?? '' ) ) {
		skyphusion_ai_embed_notice( skyphusion_ai_embed_not_ours_text() );
	} elseif ( 'deleted' === $result['state'] ) {
		skyphusion_ai_embed_notice( __( 'The index is deleted. To store the posts again, save an index name that was never used, then press Run the embedding sync.', 'skyphusion-ai' ), true );
	} elseif ( ! $confirmed ) {
		skyphusion_ai_embed_notice( __( 'The index was not deleted. Select the box and press Delete index again.', 'skyphusion-ai' ) );
	} else {
		skyphusion_ai_embed_notice( __( 'The index was not deleted. Cloudflare did not confirm the request. Check the Cloudflare account ID and the API token, then press Delete index again.', 'skyphusion-ai' ) );
	}
	skyphusion_ai_embed_redirect();
}

/**
 * Return to the settings screen.
 *
 * @return void
 */
function skyphusion_ai_embed_redirect() {
	if ( ! function_exists( 'wp_safe_redirect' ) ) {
		return;
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=cloudflare-ai-search' ) );
	exit;
}

/**
 * Count stored, waiting, and failed posts. This does not call the model.
 *
 * @param array<int, mixed>    $posts  Posts to consider.
 * @param array<string, mixed> $config Saved choices.
 * @return array{embedded: int, waiting: int, failed: int}
 */
function skyphusion_ai_embed_tally( $posts, $config ) {
	$embedded = 0;
	$waiting  = 0;
	$failed   = 0;
	$unknown  = 0;
	$fields   = array();
	if ( isset( $config['fields'] ) && is_array( $config['fields'] ) ) {
		$fields = $config['fields'];
	}
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) ) {
			continue;
		}
		$lost = false;
		if ( ! skyphusion_ai_embed_included( $post, $config, $lost ) && ! $lost ) {
			continue;
		}
		$text = skyphusion_ai_embed_text( $post, $fields );
		if ( '' === $text ) {
			continue;
		}
		$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
		if ( skyphusion_ai_embed_failed( $post_id ) ) {
			++$failed;
			continue;
		}
		if ( $lost ) {
			++$unknown;
			continue;
		}
		$here = skyphusion_ai_embed_stored_here( $post_id, hash( 'sha256', $text ) );
		if ( 'known' === $here ) {
			++$embedded;
		} elseif ( 'unknown' === $here ) {
			++$unknown;
		} else {
			++$waiting;
		}
	}
	return array(
		'embedded' => $embedded,
		'waiting'  => $waiting,
		'failed'   => $failed,
		'unknown'  => $unknown,
	);
}

/**
 * Status counts for the whole selection, one batch at a time.
 *
 * @param array<string, mixed> $config Saved choices.
 * @param int                  $batch  Batch size, or zero for the saved size.
 * @return array{embedded: int, waiting: int, failed: int, unknown: int, batches: int}
 */
function skyphusion_ai_embed_tally_all( $config, $batch = 0 ) {
	$sum            = array(
		'embedded' => 0,
		'waiting'  => 0,
		'failed'   => 0,
		'unknown'  => 0,
	);
	$walk           = skyphusion_ai_embed_each_batch(
		function ( $rows ) use ( &$sum, $config ) {
			$part = skyphusion_ai_embed_tally( $rows, $config );
			foreach ( array_keys( $sum ) as $field ) {
				$sum[ $field ] += (int) $part[ $field ];
			}
		},
		$batch
	);
	$sum['batches'] = $walk['batches'];
	return $sum;
}

/**
 * Estimate for the whole selection, one batch at a time. The model is not called.
 *
 * @param array<string, mixed> $config Saved choices.
 * @param int                  $batch  Batch size, or zero for the saved size.
 * @return array<string, int> The estimate, plus batches.
 */
function skyphusion_ai_embed_estimate_all( $config, $batch = 0 ) {
	$sum                 = array(
		'posts'    => 0,
		'passages' => 0,
		'chars'    => 0,
	);
	$walk                = skyphusion_ai_embed_each_batch(
		function ( $rows ) use ( &$sum, $config ) {
			$part = skyphusion_ai_embed_estimate_tally( $rows, $config );
			foreach ( array_keys( $sum ) as $field ) {
				$sum[ $field ] += (int) $part[ $field ];
			}
		},
		$batch
	);
	$estimate            = skyphusion_ai_embed_estimate_from( $sum, $config );
	$estimate['batches'] = $walk['batches'];
	return $estimate;
}

/**
 * Ids of the posts that have a record of a store, of any type and status.
 *
 * @return array<int, int>|null Null when the query failed.
 */
function skyphusion_ai_embed_held_ids() {
	global $wpdb;
	if ( ! isset( $wpdb->postmeta ) || ! method_exists( $wpdb, 'get_col' ) ) {
		return array();
	}
	$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s) ORDER BY post_id", skyphusion_ai_embed_places_key(), skyphusion_ai_embed_hash_key(), skyphusion_ai_embed_part_key(), skyphusion_ai_embed_fail_key() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( ! is_array( $found ) || ! empty( $wpdb->last_error ) ) {
		return null;
	}
	return array_map( 'intval', $found );
}

/**
 * Rows of these posts. A post outside the selection is loaded by its id.
 *
 * @param array<int, int> $ids Post ids.
 * @return array<int, array<string, mixed>> A post that cannot be loaded has a row with its id only.
 */
function skyphusion_ai_embed_load_held( $ids ) {
	$rows = skyphusion_ai_embed_load_page( $ids );
	foreach ( $ids as $id ) {
		if ( ! isset( $rows[ $id ] ) ) {
			$post        = skyphusion_ai_embed_load( $id );
			$rows[ $id ] = null === $post ? array( 'ID' => $id ) : $post;
		}
	}
	return $rows;
}

/**
 * The posts that reconcile reads: the selection, and each post with a record.
 *
 * @return array{ids: callable, load: callable}|null Null when the list cannot be read.
 */
function skyphusion_ai_embed_reconcile_source() {
	$held = skyphusion_ai_embed_held_ids();
	if ( null === $held ) {
		return null;
	}
	return array(
		'ids'  => static function () use ( $held ) {
			$ids = array_values( array_unique( array_filter( array_merge( skyphusion_ai_embed_ids(), $held ) ) ) );
			sort( $ids );
			return $ids;
		},
		'load' => 'skyphusion_ai_embed_load_held',
	);
}

/**
 * True when a row has what is needed to say whether the post belongs.
 *
 * @param mixed $post Row of a post.
 * @return bool
 */
function skyphusion_ai_embed_read_in_full( $post ) {
	return is_array( $post ) && ! empty( $post['post_status'] ) && ! empty( $post['post_type'] );
}

/**
 * Count the posts with a record that the settings leave out. Nothing is changed.
 *
 * @param int $batch Batch size, or zero for the saved size.
 * @return int|null Null when the posts cannot be listed, or the settings give off.
 */
function skyphusion_ai_embed_outside_count( $batch = 0 ) {
	$source = skyphusion_ai_embed_reconcile_source();
	if ( null === $source ) {
		return null;
	}
	$outside = 0;
	$walk    = skyphusion_ai_embed_each_batch(
		function ( $rows ) use ( &$outside ) {
			$config = skyphusion_ai_embed_config();
			if ( ! skyphusion_ai_embed_on( $config ) ) {
				return false;
			}
			foreach ( $rows as $post ) {
				$lost = false;
				if ( skyphusion_ai_embed_read_in_full( $post ) && ! skyphusion_ai_embed_included( $post, $config, $lost ) && ! $lost && skyphusion_ai_embed_may_be_held( (int) $post['ID'] ) ) {
					++$outside;
				}
			}
			return true;
		},
		$batch,
		$source
	);
	return $walk['stopped'] ? null : $outside;
}

/**
 * True when a query that worked found no row for this post. A read that failed
 * is false, so it removes nothing.
 *
 * @param int $post_id Post id.
 * @return bool
 */
function skyphusion_ai_embed_post_gone( $post_id ) {
	global $wpdb;
	if ( 1 > $post_id || ! is_object( $wpdb ) ) {
		return false;
	}
	// A count always gives a row when it works, so null is a failed query.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$found = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	return null !== $found && '' === (string) $wpdb->last_error && 0 === (int) $found;
}

/**
 * Reconcile the selection and each post with a record, one batch at a time.
 *
 * @param int $batch Batch size, or zero for the saved size.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_reconcile_all( $batch = 0 ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_state( array( 'removed' => 0 ) );
	}
	if ( ! skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		return skyphusion_ai_embed_reconcile( array() );
	}
	$sum               = array(
		'state'   => 'reconciled',
		'removed' => 0,
		'failed'  => 0,
		'waiting' => 0,
	);
	$refused           = array();
	$sum['other_site'] = 0;
	$sum['unread']     = 0;
	$source            = skyphusion_ai_embed_reconcile_source();
	// With no list of the records, a post cannot be judged, so nothing is removed.
	if ( null === $source ) {
		// Nothing was read, so no count of it is 0. The removals that this command sent
		// before and that were refused are counted.
		$sent              = isset( $GLOBALS['skyphusion_ai_embed_refused'] ) ? (array) $GLOBALS['skyphusion_ai_embed_refused'] : array();
		$sum['state']      = 'unread';
		$sum['failed']     = array() === $sent ? null : count( $sent );
		$sum['waiting']    = null;
		$sum['other_site'] = null;
		$sum['unread']     = null;
		return $sum;
	}
	$walk = skyphusion_ai_embed_each_batch(
		function ( $rows ) use ( &$sum, &$refused ) {
			$part = skyphusion_ai_embed_reconcile( $rows );
			// The settings can no longer be read as on. No later batch is judged.
			if ( 'off' === $part['state'] ) {
				return false;
			}
			$sum['removed']    += (int) $part['removed'];
			$sum['waiting']    += (int) $part['waiting'];
			$sum['other_site'] += (int) $part['other_site'];
			$sum['unread']     += (int) $part['unread'];
			$refused           += $part['refused'];
			return true;
		},
		$batch,
		$source
	);
	// Removals that were sent before the walk, and that still wait, are part of the report.
	$sent  = isset( $GLOBALS['skyphusion_ai_embed_refused'] ) ? (array) $GLOBALS['skyphusion_ai_embed_refused'] : array();
	$left  = skyphusion_ai_embed_removals_left( $refused + $sent );
	$waits = null;
	if ( null !== $left ) {
		$refused += $left['refused'];
		$waits    = count( array_diff_key( $left['waiting'], $refused ) );
	}
	$sum['failed']           = count( $refused );
	$sum['removals_waiting'] = $waits;
	if ( 0 < $sum['failed'] ) {
		$sum['state'] = 'failed';
	} elseif ( $walk['stopped'] ) {
		$sum['state'] = 'off';
	} elseif ( 0 < $sum['unread'] ) {
		$sum['state'] = 'unread';
	} elseif ( 0 !== $waits ) {
		$sum['state'] = 'waiting';
	}
	$sum['batches'] = $walk['batches'];
	return $sum;
}

/**
 * Retry failed posts in the whole selection, one batch at a time.
 *
 * The daily limit stops the walk. No later batch is loaded.
 *
 * @param int $batch Batch size, or zero for the saved size.
 * @return array{state: string, retried: int, batches?: int}
 */
function skyphusion_ai_embed_retry_all( $batch = 0 ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_state( array( 'retried' => 0 ) );
	}
	if ( ! skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		return skyphusion_ai_embed_retry( array() );
	}
	$sum            = array(
		'state'   => 'retried',
		'retried' => 0,
	);
	$walk           = skyphusion_ai_embed_each_batch(
		function ( $rows ) use ( &$sum ) {
			$part            = skyphusion_ai_embed_retry( $rows );
			$sum['retried'] += (int) $part['retried'];
			if ( 'limit' === $part['state'] ) {
				$sum['state'] = 'limit';
				return false;
			}
			return true;
		},
		$batch
	);
	$sum['batches'] = $walk['batches'];
	return $sum;
}

/**
 * Remove vectors for posts that no longer belong. The model is not called.
 *
 * @param array<int, mixed> $posts Posts to consider.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_reconcile( $posts ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_state( array( 'removed' => 0 ) );
	}
	$config = skyphusion_ai_embed_config();
	if ( ! skyphusion_ai_embed_on( $config ) ) {
		return array(
			'state'      => 'off',
			'removed'    => 0,
			'failed'     => 0,
			'waiting'    => 0,
			'refused'    => array(),
			'other_site' => 0,
			'unread'     => 0,
		);
	}
	$fields = array();
	if ( isset( $config['fields'] ) && is_array( $config['fields'] ) ) {
		$fields = $config['fields'];
	}
	$removed     = 0;
	$failed      = 0;
	$refused     = array();
	$other_site  = 0;
	$unread      = 0;
	$credentials = skyphusion_ai_embed_credentials();
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) ) {
			continue;
		}
		$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
		// A post is judged only after a full read. A record with no post row is of a
		// deleted post, and its entries are removed.
		$gone = false;
		if ( ! skyphusion_ai_embed_read_in_full( $post ) ) {
			if ( ! skyphusion_ai_embed_may_be_held( $post_id ) ) {
				continue;
			}
			$gone = skyphusion_ai_embed_post_gone( $post_id );
			if ( ! $gone ) {
				++$unread;
				continue;
			}
		}
		$text     = $gone ? '' : skyphusion_ai_embed_text( $post, $fields );
		$lost     = false;
		$included = ! $gone && skyphusion_ai_embed_included( $post, $config, $lost );
		// The same rule as in a save: a post with a failed term read stays, and is reported.
		if ( '' !== $text && $lost
			&& ( skyphusion_ai_embed_is_public( $post_id ) || 'live' !== skyphusion_ai_embed_private_rule() ) ) {
			if ( skyphusion_ai_embed_may_be_held( $post_id ) ) {
				++$unread;
			}
			continue;
		}
		if ( ! skyphusion_ai_embed_may_be_held( $post_id ) ) {
			continue;
		}
		// The same rule as in a save: a post that is not public leaves while an assistant Worker is live.
		if ( $included && '' !== $text
			&& ( skyphusion_ai_embed_is_public( $post_id ) || 'live' !== skyphusion_ai_embed_private_rule() ) ) {
			continue;
		}
		// A post with no text keeps the place of another site too: one rule for each removal here.
		$result = skyphusion_ai_embed_remove( $post_id, $config, $credentials, null, true );
		if ( ! empty( $result['others'] ) ) {
			++$other_site;
		}
		if ( 'removed' === $result['state'] ) {
			++$removed;
		} elseif ( 'blocked' === $result['state'] ) {
			++$failed;
			$refused[ $post_id ] = true;
		}
	}
	$tally = skyphusion_ai_embed_tally( $posts, skyphusion_ai_embed_config() );
	return array(
		'state'      => 0 < $failed ? 'failed' : 'reconciled',
		'removed'    => $removed,
		'failed'     => $failed,
		'refused'    => $refused,
		'other_site' => $other_site,
		'unread'     => $unread,
		'waiting'    => $tally['waiting'],
	);
}

/**
 * Store failed posts again.
 *
 * The daily embeddings limit stops the retry on that post, as it stops
 * a run step. The state is then limit. The post stays failed, so the
 * next retry sends it.
 *
 * @param array<int, mixed> $posts Posts to consider.
 * @return array{state: string, retried: int}
 */
function skyphusion_ai_embed_retry( $posts ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_state( array( 'retried' => 0 ) );
	}
	$config = skyphusion_ai_embed_config();
	if ( ! skyphusion_ai_embed_on( $config ) ) {
		return array(
			'state'   => 'off',
			'retried' => 0,
		);
	}
	$retried = 0;
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) ) {
			continue;
		}
		$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
		if ( ! skyphusion_ai_embed_failed( $post_id ) ) {
			continue;
		}
		$result = skyphusion_ai_embed_sync_post( $post );
		if ( 'limit' === $result['state'] ) {
			return array(
				'state'   => 'limit',
				'retried' => $retried,
			);
		}
		if ( 'embedded' === $result['state'] ) {
			++$retried;
		}
	}
	return array(
		'state'   => 'retried',
		'retried' => $retried,
	);
}

/**
 * Vector count from the index.
 *
 * The field is result.vectorCount on GET /vectorize/v2/indexes/{name}/info.
 * See https://developers.cloudflare.com/api/resources/vectorize/
 *
 * @param array<string, mixed> $config Saved choices.
 * @return int|null Null when the index is missing or the call failed.
 */
function skyphusion_ai_embed_store_count( $config ) {
	if ( empty( $config['created'] ) ) {
		return null;
	}
	$credentials = skyphusion_ai_embed_credentials();
	$url         = skyphusion_ai_vectorize_url( $credentials['account_id'], (string) $config['index'], 'info' );
	$read        = skyphusion_ai_vectorize_request( 'GET', $url, $credentials['token'], '', 'application/json' );
	if ( is_wp_error( $read ) || ! isset( $read['result']['vectorCount'] ) ) {
		return null;
	}
	return (int) $read['result']['vectorCount'];
}

/**
 * Copy stored vectors into another Vectorize index. The model is not called.
 *
 * @param string            $destination Index name.
 * @param array<int, mixed> $posts       Posts whose vectors are copied.
 * @return array{state: string, moved: int}
 */
function skyphusion_ai_embed_move( $destination, $posts ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_state( array( 'moved' => 0 ) );
	}
	$check = skyphusion_ai_embed_move_check( $destination );
	if ( '' !== $check['state'] ) {
		return array(
			'state' => $check['state'],
			'moved' => 0,
		);
	}
	$created = false;
	return skyphusion_ai_embed_move_batch( $check['target'], $posts, $created );
}

/**
 * Copy stored vectors for the whole selection, one batch at a time.
 *
 * The destination is created once, before the first batch that has
 * vectors. A batch that cannot be read or written stops the copy. A batch
 * with no entry in the index does not.
 *
 * @param string $destination Index name.
 * @param int    $batch       Batch size, or zero for the saved size.
 * @return array{state: string, moved: int, batches?: int, skipped?: int, not_found?: int, reason?: string}
 */
function skyphusion_ai_embed_move_all( $destination, $batch = 0 ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_state( array( 'moved' => 0 ) );
	}
	$check = skyphusion_ai_embed_move_check( $destination );
	if ( '' !== $check['state'] ) {
		return array(
			'state' => $check['state'],
			'moved' => 0,
		);
	}
	$target         = $check['target'];
	$created        = false;
	$sum            = array(
		'state' => 'copied',
		'moved' => 0,
	);
	$walk           = skyphusion_ai_embed_each_batch(
		function ( $rows ) use ( &$sum, &$created, $target ) {
			$part          = skyphusion_ai_embed_move_batch( $target, $rows, $created );
			$sum['moved'] += (int) $part['moved'];
			foreach ( array( 'skipped', 'not_found' ) as $count ) {
				if ( ! empty( $part[ $count ] ) ) {
					$sum[ $count ] = ( isset( $sum[ $count ] ) ? $sum[ $count ] : 0 ) + $part[ $count ];
				}
			}
			if ( 'copied' !== $part['state'] ) {
				$sum['state']  = $part['state'];
				$sum['reason'] = isset( $part['reason'] ) ? $part['reason'] : '';
				return false;
			}
			return true;
		},
		$batch
	);
	$sum['batches'] = $walk['batches'];
	return $sum;
}

/**
 * Check a move destination.
 *
 * @param string $destination Index name.
 * @return array{state: string, target: string} An empty state means the move may go on.
 */
function skyphusion_ai_embed_move_check( $destination ) {
	$target = skyphusion_ai_embed_index_name( $destination );
	$config = skyphusion_ai_embed_config();
	if ( '' === $target || $target === (string) $config['index'] ) {
		return array(
			'state'  => 'blocked',
			'target' => '',
		);
	}
	if ( empty( $config['created'] ) ) {
		return array(
			'state'  => 'not_created',
			'target' => '',
		);
	}
	if ( ! skyphusion_ai_embed_index_ours( $config ) ) {
		return array(
			'state'  => 'blocked',
			'target' => '',
		);
	}
	// The bridge writes to the configured index only.
	if ( skyphusion_ai_bridge_token_is( skyphusion_ai_embed_credentials()['token'] ) ) {
		return array(
			'state'  => 'blocked',
			'target' => '',
		);
	}
	return array(
		'state'  => '',
		'target' => $target,
	);
}

/**
 * Copy the stored vectors of one batch of posts.
 *
 * A post counts as not found when the index did not return each of its entries.
 * The entries that it returned are copied, and the target place gets no hash.
 *
 * @param string            $target  Checked destination index.
 * @param array<int, mixed> $posts   Posts whose vectors are copied.
 * @param bool              $created True once the destination create was sent. Set here.
 * @return array{state: string, moved: int, skipped?: int, not_found?: int, reason?: string}
 */
function skyphusion_ai_embed_move_batch( $target, $posts, &$created ) {
	$config  = skyphusion_ai_embed_config();
	$ids     = array();
	$owners  = array();
	$skipped = 0;
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) ) {
			continue;
		}
		$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
		if ( '' === skyphusion_ai_embed_hash_get( $post_id ) ) {
			continue;
		}
		// A copy is a store, so the same rule applies.
		if ( ! skyphusion_ai_embed_is_public( $post_id ) && 'allow' !== skyphusion_ai_embed_private_rule( $target ) ) {
			++$skipped;
			continue;
		}
		$held = max( skyphusion_ai_embed_part_count( $post_id ), skyphusion_ai_embed_place_count( $post_id, skyphusion_ai_embed_account(), (string) $config['index'] ) );
		foreach ( skyphusion_ai_embed_passage_ids( $post_id, $held ) as $vector_id ) {
			$ids[]                = $vector_id;
			$owners[ $vector_id ] = $post_id;
		}
	}
	if ( array() === $ids ) {
		return array(
			'state'   => 'copied',
			'moved'   => 0,
			'skipped' => $skipped,
		);
	}
	$credentials = skyphusion_ai_embed_credentials();
	$model       = isset( $config['model'] ) ? (string) $config['model'] : '';
	$create      = $created ? null : skyphusion_ai_embed_create_body( $target, $model );
	// With no create the target is not checked, so nothing is written there.
	if ( ! $created && null === $create ) {
		return array(
			'state'   => 'blocked',
			'moved'   => 0,
			'skipped' => $skipped,
		);
	}
	$account = skyphusion_ai_provider_account_id( $credentials['account_id'] );
	$taken   = false;
	$proof   = '';
	if ( null !== $create ) {
		$create_url = skyphusion_ai_vectorize_url( $credentials['account_id'], '', '' );
		$made       = skyphusion_ai_vectorize_request(
			'POST',
			$create_url,
			$credentials['token'],
			(string) wp_json_encode( $create ),
			'application/json'
		);
		$proof      = is_wp_error( $made ) ? '' : 'ours';
		$taken      = is_wp_error( $made ) && skyphusion_ai_embed_error_is( $made, 'name_taken' );
	}
	// A name that exists can be the index of another site.
	if ( 'ours' !== $proof ) {
		$proof = skyphusion_ai_embed_index_proof( $account, $target, $model, $credentials['token'], ! $created );
	}
	if ( 'ours' !== $proof ) {
		return array(
			'state'   => 'blocked',
			'moved'   => 0,
			'skipped' => $skipped,
			'reason'  => skyphusion_ai_embed_name_reason( $taken, $proof ),
		);
	}
	$created = true;
	$current = (string) $config['index'];
	$hashes  = array();
	foreach ( $owners as $post_id ) {
		$hashes[ $post_id ] = skyphusion_ai_embed_place_hash( $post_id, $account, $current );
	}
	// Every read is done before the first write, so a failed read leaves the target as it was.
	$rows = array();
	foreach ( array_chunk( $ids, SKYPHUSION_AI_EMBED_READ_IDS ) as $group ) {
		$read = skyphusion_ai_embed_read_entries( $group, $account, $current, $credentials['token'] );
		if ( is_wp_error( $read ) ) {
			return array(
				'state'   => 'blocked',
				'moved'   => 0,
				'skipped' => $skipped,
				'reason'  => 'read_failed',
			);
		}
		$rows += $read;
	}
	// Another site can hold an entry under the same id. Such a post is left out whole, with no place in the target, so the next run stores our own.
	$foreign = array();
	foreach ( $owners as $id => $owner ) {
		if ( isset( $rows[ $id ] ) && ! skyphusion_ai_embed_row_is_ours( $rows[ $id ]['metadata'] ) ) {
			$foreign[ $owner ] = true;
		}
	}
	$skipped += count( $foreign );
	$lines    = array();
	$copied   = array();
	$short    = array();
	foreach ( $owners as $id => $owner ) {
		if ( isset( $foreign[ $owner ] ) ) {
			continue;
		}
		$values  = isset( $rows[ $id ] ) ? array_values( $rows[ $id ]['values'] ) : array();
		$encoded = false;
		if ( array() !== $values && array_filter( $values, 'is_numeric' ) === $values ) {
			$line = array(
				'id'     => (string) $id,
				'values' => array_map( 'floatval', $values ),
			);
			if ( array() !== $rows[ $id ]['metadata'] ) {
				$line['metadata'] = $rows[ $id ]['metadata'];
			}
			$encoded = wp_json_encode( $line );
		}
		if ( ! is_string( $encoded ) ) {
			$short[ $owner ] = true;
			continue;
		}
		$copied[ $owner ][ count( $lines ) ] = true;
		$lines[ count( $lines ) ]            = $encoded;
	}
	$not_found = count( $short );
	// With nothing to copy the move goes on. A later run stores these posts.
	if ( array() === $lines ) {
		return array(
			'state'     => 'copied',
			'moved'     => 0,
			'skipped'   => $skipped,
			'not_found' => $not_found,
		);
	}
	// The target places are recorded first. The reply can be lost after Cloudflare applied the write.
	$stores = array();

	foreach ( $copied as $post_id => $at_lines ) {
		$count = max( skyphusion_ai_embed_part_count( $post_id ), skyphusion_ai_embed_place_count( $post_id, $account, (string) $config['index'] ) );

		$stores[ $post_id ] = $count;
		if ( ! skyphusion_ai_embed_sent_stored( $post_id, $account, $target, $count ) || ! skyphusion_ai_embed_place_may_hold( $post_id, $account, $target, $count ) ) {
			$lines = array_diff_key( $lines, $at_lines );
			unset( $copied[ $post_id ] );
		}
	}
	if ( array() === $lines ) {
		return array(
			'state'     => 'blocked',
			'moved'     => 0,
			'skipped'   => $skipped,
			'not_found' => $not_found,
		);
	}
	$write = skyphusion_ai_embed_upsert_lines( array( 'index' => $target ), $credentials, $lines );
	// A post can be hidden or deleted while the copy is on the way.
	foreach ( array_keys( $copied ) as $post_id ) {
		// With a record that can be left, the target gets no hash.
		if ( ! skyphusion_ai_embed_sent_stored( $post_id, $account, $target, $stores[ $post_id ] ) ) {
			$short[ $post_id ] = true;
		}
		if ( ! skyphusion_ai_embed_still_stored( $post_id, 0, $target ) ) {
			$held      = skyphusion_ai_embed_place_count( $post_id, $account, $target );
			$unreached = is_wp_error( $write ) && skyphusion_ai_embed_unreached( $write );
			// The reason can apply to the target only, such as a Worker that reads it (issue 355).
			// A second fresh read for the current index must say that the post can stay there.
			if ( skyphusion_ai_embed_still_stored( $post_id, 0, $current ) ) {
				skyphusion_ai_embed_take_back_target( $post_id, $credentials, $account, $target, $held, $unreached );
			} else {
				skyphusion_ai_embed_take_back( $post_id, $credentials, $account, $target, $held, $unreached );
			}
			unset( $copied[ $post_id ] );
		}
	}
	if ( is_wp_error( $write ) ) {
		return array(
			'state'     => 'blocked',
			'moved'     => 0,
			'skipped'   => $skipped,
			'not_found' => $not_found,
			'reason'    => 'write_failed',
		);
	}
	foreach ( array_keys( $copied ) as $post_id ) {
		// A place with no hash is stored in full by the next run in that index.
		if ( isset( $short[ $post_id ] ) ) {
			skyphusion_ai_embed_place_accepted( $post_id, $account, $target, skyphusion_ai_embed_place_count( $post_id, $account, $target ), '' );
			continue;
		}
		// The read found the post in the current index, so that place is known too.
		// Each place keeps the hash of the text that it holds, not the last one stored elsewhere.
		$hash  = skyphusion_ai_embed_place_hash( $post_id, $account, $current );
		$count = max( skyphusion_ai_embed_part_count( $post_id ), skyphusion_ai_embed_place_count( $post_id, $account, $current ) );
		skyphusion_ai_embed_place_accepted( $post_id, $account, $current, $count, $hash, false, true );
		// A target that may hold more passages is stored again, which trims it. It is also
		// stored again when another request stored a new text during the copy.
		$there = skyphusion_ai_embed_place_count( $post_id, $account, $target );
		// The copy holds the site key that the entries of the current index hold.
		$places = skyphusion_ai_embed_places( $post_id );
		$from   = skyphusion_ai_embed_place_at( $places, $account, $current );
		$site   = 0 <= $from && isset( $places[ $from ]['site'] ) ? $places[ $from ]['site'] : '';
		skyphusion_ai_embed_place_accepted( $post_id, $account, $target, max( $count, $there ), $there > $count || $hashes[ $post_id ] !== $hash ? '' : $hash, false, false, $site );
	}
	return array(
		'state'     => 'copied',
		// The entries of a post that was taken back are not in the target.
		'moved'     => array_sum( array_map( 'count', $copied ) ),
		'skipped'   => $skipped,
		'not_found' => $not_found,
	);
}

/**
 * WP-CLI jobs for the Vectorize index.
 *
 * Marker: embed-cli. run, reconcile, and rebuild stop while embeddings are off.
 * move copies stored vectors and does not call the embeddings model.
 *
 * @param array<int, string>    $args       Positional arguments.
 * @param array<string, string> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_embed_cli( $args, $assoc_args ) {
	if ( ! class_exists( 'WP_CLI' ) ) {
		return;
	}
	$command = '';
	if ( isset( $args[0] ) ) {
		$command = (string) $args[0];
	}
	// WP-CLI gives --no-yes as yes with the value false.
	$confirmed = isset( $assoc_args['yes'] ) && skyphusion_ai_embed_cli_says_yes( $assoc_args['yes'] );
	if ( '' === $command ) {
		$command = $confirmed ? 'run' : 'estimate';
	}
	// A mistyped --dry-run must not run the real command.
	$options = skyphusion_ai_embed_cli_options();
	if ( isset( $options[ $command ] ) ) {
		$other = array_diff( array_keys( $assoc_args ), $options[ $command ] );
		if ( array() !== $other ) {
			/* translators: 1: an action of the embed command, 2: an option name. */
			WP_CLI::error( sprintf( __( 'embed %1$s does not take the option --%2$s. Nothing was done.', 'skyphusion-ai' ), $command, (string) reset( $other ) ) );
			return;
		}
		// Only search takes words after the action. "reconcile dry-run" must not reconcile.
		if ( 'search' !== $command && 'site' !== $command && 1 < count( $args ) ) {
			/* translators: 1: an action of the embed command, 2: a word after it. */
			WP_CLI::error( sprintf( __( 'embed %1$s does not take the word %2$s. Nothing was done.', 'skyphusion-ai' ), $command, (string) $args[1] ) );
			return;
		}
		// --no-dry-run could mean a real run, so it stops.
		if ( array_key_exists( 'dry-run', $assoc_args ) ) {
			if ( ! skyphusion_ai_embed_cli_says_yes( $assoc_args['dry-run'] ) ) {
				WP_CLI::error( __( 'Use --dry-run with no value, or leave it out. Nothing was done.', 'skyphusion-ai' ) );
				return;
			}
		}
	}
	if ( 'site' === $command ) {
		skyphusion_ai_embed_hold_cli( $args, $assoc_args );
		return;
	}
	$reads = in_array( $command, array( 'status', 'estimate', 'search' ), true ) || ( 'reconcile' === $command && isset( $assoc_args['dry-run'] ) );
	if ( ! $reads && skyphusion_ai_embed_hold_cli_stops() ) {
		return;
	}
	if ( 'status' === $command ) {
		skyphusion_ai_embed_cli_status( $assoc_args );
		return;
	}
	if ( 'estimate' === $command ) {
		skyphusion_ai_embed_cli_estimate( $assoc_args );
		return;
	}
	if ( 'run' === $command || 'reconcile' === $command || 'rebuild' === $command ) {
		skyphusion_ai_embed_cli_job( $command, $assoc_args );
		return;
	}
	if ( 'retry' === $command ) {
		skyphusion_ai_embed_cli_retry( $assoc_args );
		return;
	}
	if ( 'search' === $command ) {
		skyphusion_ai_embed_cli_search( $args );
		return;
	}
	if ( 'purge' === $command || 'delete-index' === $command ) {
		skyphusion_ai_embed_cli_purge( $command, $confirmed );
		return;
	}
	if ( 'move' === $command ) {
		skyphusion_ai_embed_cli_move( $assoc_args );
		return;
	}
	WP_CLI::log( 'embed_state=unknown' );
}

/**
 * Whether the value of an option is a yes. Every other value is not.
 *
 * @param mixed $value True for a bare option, false for its --no- form, or the text after "=".
 * @return bool
 */
function skyphusion_ai_embed_cli_says_yes( $value ) {
	return true === $value || in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
}

/**
 * The options that each action of the embed command uses.
 *
 * @return array<string, array<int, string>>
 */
function skyphusion_ai_embed_cli_options() {
	return array(
		'status'       => array( 'batch', 'store' ),
		'estimate'     => array( 'batch', 'yes' ),
		'run'          => array( 'batch', 'yes' ),
		'rebuild'      => array( 'batch' ),
		'reconcile'    => array( 'batch', 'dry-run' ),
		'retry'        => array( 'batch' ),
		'search'       => array(),
		'move'         => array( 'batch', 'index' ),
		'purge'        => array(),
		'delete-index' => array( 'yes' ),
		'site'         => array( 'confirmed', 'now' ),
	);
}

/**
 * Print local counts, and the index count when asked.
 *
 * @param array<string, string> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_embed_cli_status( $assoc_args ) {
	$config = skyphusion_ai_embed_config();
	$tally  = skyphusion_ai_embed_tally_all( $config, skyphusion_ai_embed_cli_batch( $assoc_args ) );
	skyphusion_ai_embed_hold_cli_state();
	WP_CLI::log( 'embed_index=' . $config['index'] );
	$created = (string) $config['created'];
	if ( ! empty( $config['created'] ) && ! skyphusion_ai_embed_index_confirmed( $config ) ) {
		$created = 'unconfirmed';
	}
	WP_CLI::log( 'embed_created=' . $created );
	WP_CLI::log( 'embed_model=' . (string) $config['model'] );
	WP_CLI::log( 'embed_on=' . ( skyphusion_ai_embed_on( $config ) ? '1' : '0' ) );
	WP_CLI::log( 'embed_embedded=' . (string) $tally['embedded'] );
	WP_CLI::log( 'embed_waiting=' . (string) $tally['waiting'] );
	WP_CLI::log( 'embed_failed=' . (string) $tally['failed'] );
	WP_CLI::log( 'embed_place_unknown=' . (string) $tally['unknown'] );
	$unfinished = skyphusion_ai_embed_unfinished();
	if ( null === $unfinished ) {
		WP_CLI::log( 'embed_unremoved=unread' );
	} else {
		WP_CLI::log( 'embed_unremoved_here=' . (string) $unfinished['here'] );
		WP_CLI::log( 'embed_unremoved_other=' . (string) array_sum( $unfinished['other'] ) );
		foreach ( $unfinished['other'] as $account => $count ) {
			$shown = skyphusion_ai_provider_account_id( $account );
			WP_CLI::log( 'embed_unremoved_account=' . ( '' === $shown ? 'invalid' : $shown ) . ':' . (string) $count );
		}
		WP_CLI::log( 'embed_unremoved_unknown=' . (string) $unfinished['unknown'] );
		WP_CLI::log( 'embed_unremoved_not_in_index=' . (string) $unfinished['absent'] );
	}
	$private = skyphusion_ai_embed_private_blocked();
	if ( null !== $private ) {
		WP_CLI::log( 'embed_private=' . ( 'live' === $private['rule'] ? 'not_stored_worker' : 'not_stored_unchecked' ) );
		if ( null !== $private['held'] ) {
			WP_CLI::log( 'embed_private_in_index=' . (string) $private['held'] );
		}
	}
	skyphusion_ai_embed_check_cli();
	WP_CLI::log( 'embed_batches=' . (string) $tally['batches'] );
	if ( ! isset( $assoc_args['store'] ) ) {
		return;
	}
	// Before a run confirms the index, its count can be that of another index.
	if ( ! skyphusion_ai_embed_index_confirmed( $config ) ) {
		WP_CLI::log( 'embed_vectors=' . ( empty( $config['created'] ) ? 'not_created' : 'unconfirmed' ) );
		return;
	}
	$count = skyphusion_ai_embed_store_count( $config );
	if ( null === $count ) {
		WP_CLI::log( 'embed_vectors=unread' );
		return;
	}
	WP_CLI::log( 'embed_vectors=' . (string) $count );
}

/**
 * Batch size from the --batch flag, or zero for the saved size.
 *
 * @param array<string, string> $assoc_args Flags.
 * @return int
 */
function skyphusion_ai_embed_cli_batch( $assoc_args ) {
	if ( ! isset( $assoc_args['batch'] ) ) {
		return 0;
	}
	return skyphusion_ai_embed_batch_size( $assoc_args['batch'] );
}

/**
 * Print the estimate. The model is not called.
 *
 * @param array<string, string> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_embed_cli_estimate( $assoc_args = array() ) {
	$estimate = skyphusion_ai_embed_estimate_all( skyphusion_ai_embed_config(), skyphusion_ai_embed_cli_batch( $assoc_args ) );
	WP_CLI::log( 'embed_posts=' . (string) $estimate['posts'] );
	WP_CLI::log( 'embed_neurons=' . (string) $estimate['neurons'] );
	WP_CLI::log( 'embed_passages=' . (string) $estimate['passages'] );
	WP_CLI::log( 'embed_days=' . (string) $estimate['days'] );
	WP_CLI::log( 'embed_stored=' . (string) $estimate['stored'] );
	WP_CLI::log( 'embed_batches=' . (string) $estimate['batches'] );
	WP_CLI::log( 'embed_called=0' );
}

/**
 * Say that the job stopped because embeddings are off.
 *
 * @return void
 */
function skyphusion_ai_embed_cli_refuse() {
	WP_CLI::log( 'embed_state=off' );
	WP_CLI::log( 'embed_called=0' );
}

/**
 * Run, reconcile, or rebuild. Each stops while embeddings are off.
 *
 * Run and rebuild go one step at a time. --batch=N sets the step size.
 *
 * @param string                $command    Job name.
 * @param array<string, string> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_embed_cli_job( $command, $assoc_args = array() ) {
	if ( ! skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		skyphusion_ai_embed_cli_refuse();
		return;
	}
	if ( 'reconcile' === $command ) {
		skyphusion_ai_embed_cli_reconcile( $assoc_args );
		return;
	}
	skyphusion_ai_embed_retry_removals();
	$batch = skyphusion_ai_embed_cli_batch( $assoc_args );
	if ( 'rebuild' === $command ) {
		// The start holds the lock while it clears the hashes, and answers false when a step is running.
		if ( ! skyphusion_ai_embed_rebuild_start( $batch ) ) {
			WP_CLI::log( 'embed_state=busy' );
			return;
		}
	}
	skyphusion_ai_embed_cli_steps( $batch );
}

/**
 * Reconcile, or with --dry-run only count the posts that the settings leave out.
 *
 * The count is printed before the first removal of the walk.
 *
 * @param array<string, string> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_embed_cli_reconcile( $assoc_args ) {
	$batch   = skyphusion_ai_embed_cli_batch( $assoc_args );
	$outside = skyphusion_ai_embed_outside_count( $batch );
	if ( array() === skyphusion_ai_embed_config()['post_types'] ) {
		WP_CLI::log( __( 'The saved list of post types is empty, so posts of each type are outside the selection.', 'skyphusion-ai' ) );
	}
	WP_CLI::log( 'embed_outside_selection=' . (string) ( $outside ?? 'unread' ) );
	if ( isset( $assoc_args['dry-run'] ) ) {
		WP_CLI::log( 'embed_state=' . ( null === $outside ? 'unread' : 'counted' ) );
		WP_CLI::log( 'embed_called=0' );
		return;
	}
	$GLOBALS['skyphusion_ai_embed_refused'] = array();
	skyphusion_ai_embed_retry_removals();
	$result = skyphusion_ai_embed_reconcile_all( $batch );
	WP_CLI::log( 'embed_state=' . $result['state'] );
	WP_CLI::log( 'embed_removed=' . (string) $result['removed'] );
	WP_CLI::log( 'embed_failed_in_reconcile=' . (string) ( $result['failed'] ?? 'unread' ) );
	WP_CLI::log( 'embed_removals_waiting=' . (string) ( $result['removals_waiting'] ?? 'unread' ) );
	WP_CLI::log( 'embed_kept_other_site=' . (string) ( $result['other_site'] ?? 'unread' ) );
	WP_CLI::log( 'embed_unread_posts=' . (string) ( $result['unread'] ?? 'unread' ) );
	WP_CLI::log( 'embed_waiting=' . (string) ( $result['waiting'] ?? 'unread' ) );
	WP_CLI::log( 'embed_batches=' . (string) ( $result['batches'] ?? 0 ) );
	WP_CLI::log( 'embed_called=0' );
}

/**
 * Run steps until the pass is done or stops.
 *
 * Each step prints one line. The last line is embed_state=ran when the
 * pass is done. When a new index is not ready, the command waits and tries
 * again, at most SKYPHUSION_AI_EMBED_WAITS times in one run.
 *
 * @param int $batch Batch size, or zero for the saved size.
 * @return void
 */
function skyphusion_ai_embed_cli_steps( $batch ) {
	$cursor = skyphusion_ai_embed_cursor();
	if ( empty( $cursor['active'] ) ) {
		skyphusion_ai_embed_cursor_start( $batch );
	}
	$had   = ! empty( skyphusion_ai_embed_config()['created'] );
	$guard = 0;
	$waits = 0;
	do {
		++$guard;
		// Another request can purge during the run, and this process holds copies.
		if ( function_exists( 'wp_cache_delete' ) ) {
			foreach ( array( skyphusion_ai_embed_option_name(), skyphusion_ai_embed_cursor_name(), 'alloptions', 'notoptions' ) as $name ) {
				wp_cache_delete( $name, 'options' );
			}
		}
		$config = skyphusion_ai_embed_config();
		$gone   = $had && empty( $config['created'] );
		if ( $gone || ! skyphusion_ai_embed_on( $config ) ) {
			// A cursor saved over a purge would skip posts in the next run.
			if ( empty( $config['created'] ) ) {
				delete_option( skyphusion_ai_embed_cursor_name() );
			}
			WP_CLI::log( 'embed_state=' . ( skyphusion_ai_embed_on( $config ) ? 'not_created' : 'off' ) );
			return;
		}
		$result = skyphusion_ai_embed_step( $batch );
		$had    = $had || ! empty( skyphusion_ai_embed_config()['created'] );
		WP_CLI::log( 'embed_step=' . (string) $guard . ' processed=' . (string) $result['processed'] . ' embedded=' . (string) $result['embedded'] . ' remaining=' . (string) $result['remaining'] );
		$wait = 'wait' === $result['state'] && SKYPHUSION_AI_EMBED_WAITS > $waits;
		if ( $wait ) {
			++$waits;
			/* translators: %d is a number of seconds. */
			WP_CLI::log( sprintf( __( 'The new index is not ready yet. The run tries again in %d seconds.', 'skyphusion-ai' ), SKYPHUSION_AI_EMBED_WAIT_SECONDS ) );
			skyphusion_ai_embed_pause( SKYPHUSION_AI_EMBED_WAIT_SECONDS );
		}
	} while ( ( $wait || 'step' === $result['state'] ) && 100000 > $guard );
	if ( 'done' === $result['state'] ) {
		WP_CLI::log( 'embed_state=ran' );
		return;
	}
	skyphusion_ai_embed_schedule( $result['state'] );
	if ( 'failed' === $result['state'] ) {
		WP_CLI::log( 'embed_failed_in_run=' . (string) skyphusion_ai_embed_cursor()['failed'] );
	}
	WP_CLI::log( 'embed_state=' . $result['state'] );
	$reason = skyphusion_ai_embed_cursor()['reason'];
	if ( '' !== $reason && 'blocked' === $result['state'] ) {
		WP_CLI::log( skyphusion_ai_embed_name_text( $reason ) );
	}
}

/**
 * Try failed posts again. This stops while embeddings are off.
 *
 * @param array<string, string> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_embed_cli_retry( $assoc_args = array() ) {
	if ( ! skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		skyphusion_ai_embed_cli_refuse();
		return;
	}
	// The try of the waiting removals can store posts too.
	$waited = skyphusion_ai_embed_retry_removals();
	$result = skyphusion_ai_embed_retry_all( skyphusion_ai_embed_cli_batch( $assoc_args ) );
	// The screen reads the record of the last run. It no longer says that posts
	// failed after a retry that stored the last of them.
	$cursor = skyphusion_ai_embed_cursor();
	if ( 'retried' === $result['state'] && 0 < $waited + $result['retried'] && 'failed' === $cursor['state'] ) {
		$tally = skyphusion_ai_embed_tally_all( skyphusion_ai_embed_config() );
		if ( 0 === $tally['failed'] && array() === skyphusion_ai_embed_pending_removals() ) {
			$cursor['state']  = 'done';
			$cursor['failed'] = 0;
			skyphusion_ai_embed_cursor_save( $cursor );
			// The failed pass did not end the rebuild. It ends here only when each
			// post is stored. A post with no current entry keeps the notice.
			if ( 0 === $tally['waiting'] && 0 === $tally['unknown'] ) {
				skyphusion_ai_embed_schema_settle();
			}
		}
	}
	WP_CLI::log( 'embed_state=' . $result['state'] );
	WP_CLI::log( 'embed_retried=' . (string) ( $waited + $result['retried'] ) );
	WP_CLI::log( 'embed_batches=' . (string) ( $result['batches'] ?? 0 ) );
}

/**
 * Search the index. This does not write vectors.
 *
 * @param array<int, string> $args Positional arguments.
 * @return void
 */
function skyphusion_ai_embed_cli_search( $args ) {
	$query = trim( implode( ' ', array_slice( $args, 1 ) ) );
	$rows  = skyphusion_ai_embed_search( $query, 5, true );
	if ( isset( $rows['state'] ) ) {
		WP_CLI::log( 'embed_search=' . (string) $rows['state'] );
		return;
	}
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$title = isset( $row['title'] ) ? (string) $row['title'] : '';
		$id    = isset( $row['id'] ) ? (string) $row['id'] : '';
		WP_CLI::log( $id . ' ' . $title );
	}
}

/**
 * Delete the index. purge always confirms. delete-index waits for the yes flag.
 *
 * @param string $command   purge or delete-index.
 * @param bool   $confirmed True when the yes flag is set.
 * @return void
 */
function skyphusion_ai_embed_cli_purge( $command, $confirmed ) {
	if ( 'delete-index' === $command && ! $confirmed ) {
		$result = skyphusion_ai_embed_delete_index( false );
		WP_CLI::log( 'embed_delete=' . $result['state'] );
		return;
	}
	$result = skyphusion_ai_embed_delete_index( true );
	WP_CLI::log( 'embed_delete=' . $result['state'] );
	if ( 'not_ours' === ( $result['reason'] ?? '' ) ) {
		WP_CLI::log( skyphusion_ai_embed_not_ours_text() );
	}
	WP_CLI::log( 'embed_on=' . ( skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ? '1' : '0' ) );
	WP_CLI::log( 'embed_called=0' );
}

/**
 * Copy vectors to the index named by the flag. The model is not called.
 *
 * @param array<string, string> $assoc_args Flags.
 * @return void
 */
function skyphusion_ai_embed_cli_move( $assoc_args ) {
	$destination = '';
	if ( isset( $assoc_args['index'] ) ) {
		$destination = (string) $assoc_args['index'];
	}
	$result = skyphusion_ai_embed_move_all( $destination, skyphusion_ai_embed_cli_batch( $assoc_args ) );
	WP_CLI::log( 'embed_state=' . $result['state'] );
	WP_CLI::log( 'embed_moved=' . (string) $result['moved'] );
	if ( ! empty( $result['skipped'] ) ) {
		WP_CLI::log( 'embed_skipped=' . (string) $result['skipped'] );
	}
	if ( ! empty( $result['not_found'] ) ) {
		WP_CLI::log( 'embed_not_found=' . (string) $result['not_found'] );
	}
	WP_CLI::log( 'embed_batches=' . (string) ( $result['batches'] ?? 0 ) );
	WP_CLI::log( 'embed_called=0' );
	$reason = $result['reason'] ?? '';
	if ( in_array( $reason, array( 'name_taken', 'name_busy' ), true ) ) {
		WP_CLI::log( skyphusion_ai_embed_name_text( $reason ) );
	}
	if ( 'read_failed' === $reason ) {
		WP_CLI::log( 'embed_reason=read_failed' );
		WP_CLI::log( __( 'Cloudflare did not answer a read of the index. Run the command again.', 'skyphusion-ai' ) );
	}
	if ( 'write_failed' === $reason ) {
		WP_CLI::log( 'embed_reason=write_failed' );
		WP_CLI::log( __( 'Cloudflare did not accept a write to the new index. Run the command again.', 'skyphusion-ai' ) );
	}
	if ( ! empty( $result['not_found'] ) ) {
		WP_CLI::log( __( 'The index did not return all entries of these posts. Wait two minutes after a run, then run the command again.', 'skyphusion-ai' ) );
	}
}

// wp_after_insert_post fires after the REST controller has saved terms and meta; save_post fires before them (issue 232). The plugin requires WordPress 6.4, which has it.
add_action( 'wp_after_insert_post', 'skyphusion_ai_embed_on_save', 20, 1 );
add_action( 'before_delete_post', 'skyphusion_ai_embed_on_delete', 10, 1 );
add_action( 'after_delete_post', 'skyphusion_ai_embed_after_delete', 10, 1 );
// An image does not fire the two post hooks above.
add_action( 'delete_attachment', 'skyphusion_ai_embed_on_delete', 10, 1 );
add_action( 'edit_attachment', 'skyphusion_ai_embed_on_save', 20, 1 );
add_action( 'wp_media_attach_action', 'skyphusion_ai_embed_on_attach', 20, 2 );
add_action( 'admin_notices', 'skyphusion_ai_embed_print_notice' );
// A saved account or index name can make a waiting removal possible. A token from
// the environment changes with no save, so an admin request looks too.
add_action( 'init', 'skyphusion_ai_embed_take_account_note', 21 );
add_action( 'admin_init', 'skyphusion_ai_embed_removal_ensure' );
add_action( 'add_option_skyphusion_ai_settings', 'skyphusion_ai_embed_removal_changed', 9, 0 );
add_action( 'add_option_skyphusion_ai_settings', 'skyphusion_ai_embed_removal_ensure', 10, 0 );
add_action( 'update_option_skyphusion_ai_settings', 'skyphusion_ai_embed_removal_changed', 9, 0 );
add_action( 'update_option_skyphusion_ai_settings', 'skyphusion_ai_embed_removal_ensure', 10, 0 );
add_action( 'update_option_skyphusion_ai_vectorize', 'skyphusion_ai_embed_on_index_saved', 10, 2 );
add_action( 'admin_post_skyphusion_ai_embed_save', 'skyphusion_ai_embed_handle_save' );
add_action( 'admin_post_skyphusion_ai_embed_run', 'skyphusion_ai_embed_handle_run' );
add_action( 'admin_post_skyphusion_ai_embed_rebuild', 'skyphusion_ai_embed_handle_rebuild' );
add_action( 'admin_post_skyphusion_ai_embed_delete', 'skyphusion_ai_embed_handle_delete' );
add_action( 'wp_ajax_skyphusion_ai_embed_count', 'skyphusion_ai_embed_handle_count' );

require_once __DIR__ . '/embed-places.php';
require_once __DIR__ . '/embed-proof.php';
require_once __DIR__ . '/embed-step.php';
require_once __DIR__ . '/embed-check.php';
require_once __DIR__ . '/embed-hold.php';
require_once __DIR__ . '/related.php';
