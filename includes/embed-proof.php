<?php
/**
 * Whether an index on Cloudflare is the index of this site.
 *
 * An index name is not proof, because two sites on one account can use the
 * same name. The proof is asked before text is stored, before an index that
 * is there already is used, and before an index is deleted. It is never asked
 * before an entry is removed.
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Seconds in which Cloudflare can still refuse a write to an index that was just made. */
const SKYPHUSION_AI_EMBED_NEW_SECONDS = 120;

/** Seconds by which the clock of Cloudflare can be ahead of the clock of this server. */
const SKYPHUSION_AI_EMBED_CLOCK_AHEAD = 300;

/** Entries that one list of an index asks for. */
const SKYPHUSION_AI_EMBED_LIST_IDS = 20;

/**
 * Start of the description of each index that this plugin makes.
 *
 * @return string
 */
function skyphusion_ai_embed_mark_prefix() {
	return 'skyphusion-ai install ';
}

/**
 * Description for a new index. It names this install, not its address.
 *
 * The id is made once and is kept by Reset. It is read again after the write,
 * so two requests use one id.
 *
 * @return string
 */
function skyphusion_ai_embed_mark() {
	$name = 'skyphusion_ai_embed_install';
	if ( '' === (string) get_option( $name, '' ) ) {
		add_option( $name, bin2hex( random_bytes( 16 ) ), '', false );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}
	}
	return skyphusion_ai_embed_mark_prefix() . (string) get_option( $name, '' );
}

/**
 * The time that Cloudflare gave this index when it was made, as this site
 * saw it last.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return string Empty when this site has no such record for this index.
 */
function skyphusion_ai_embed_pin( $account, $index ) {
	$pin = get_option( 'skyphusion_ai_embed_pin', array() );
	if ( ! is_array( $pin ) || ! isset( $pin['account'], $pin['index'], $pin['created_on'] ) ) {
		return '';
	}
	return $account === $pin['account'] && $index === $pin['index'] ? (string) $pin['created_on'] : '';
}

/**
 * The time in a reply about an index, to the second, or an empty string.
 *
 * @param mixed $reply Decoded reply of a create or a read.
 * @return string
 */
function skyphusion_ai_embed_reply_time( $reply ) {
	return is_array( $reply ) && isset( $reply['result']['created_on'] ) ? substr( (string) $reply['result']['created_on'], 0, 19 ) : '';
}

/**
 * Save the time when the index in use was made.
 *
 * There is one record, and it is for the index in use. A copy target does not
 * replace it.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param string $time    Time from skyphusion_ai_embed_reply_time().
 * @return void
 */
function skyphusion_ai_embed_pin_save( $account, $index, $time ) {
	if ( '' === $time || skyphusion_ai_embed_pin( $account, $index ) === $time || (string) skyphusion_ai_embed_config()['index'] !== $index ) {
		return;
	}
	update_option(
		'skyphusion_ai_embed_pin',
		array(
			'account'    => $account,
			'index'      => $index,
			'created_on' => $time,
		),
		false
	);
	// The index is new to this site, so what it keeps is checked after the next pass.
	skyphusion_ai_embed_check_plan( array( 'short' => 0 ) );
}

/**
 * True for the first two minutes after an index was made.
 *
 * The time is the one that the last proof or create saved. Without one the answer is false.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return bool
 */
function skyphusion_ai_embed_index_is_new( $account, $index ) {
	$made = skyphusion_ai_embed_made_at( $account, $index );
	$time = '' === $made ? false : strtotime( $made . 'Z' );
	if ( false === $time ) {
		return false;
	}
	$age = time() - $time;
	return SKYPHUSION_AI_EMBED_NEW_SECONDS > $age && -SKYPHUSION_AI_EMBED_CLOCK_AHEAD <= $age;
}

/**
 * The site keys that name this site: now, at the last full run, and at the
 * deploy of the saved Worker.
 *
 * @return array<int, string>
 */
function skyphusion_ai_embed_own_keys() {
	$worker = function_exists( 'skyphusion_ai_worker_saved' ) ? skyphusion_ai_worker_saved() : array();
	$keys   = array(
		skyphusion_ai_embed_site_key(),
		(string) get_option( skyphusion_ai_embed_site_option(), '' ),
		isset( $worker['site_key'] ) ? (string) $worker['site_key'] : '',
	);
	return array_values( array_filter( $keys, 'strlen' ) );
}

/**
 * The site key that a stored entry names, or an empty string.
 *
 * @param mixed $metadata Metadata of one stored entry.
 * @return string
 */
function skyphusion_ai_embed_row_site( $metadata ) {
	return is_array( $metadata ) && isset( $metadata['site'] ) && is_string( $metadata['site'] ) ? $metadata['site'] : '';
}

/**
 * True when a stored entry names another site.
 *
 * One site can have two forms of a key that is not ASCII, so such a key never
 * shows another site.
 *
 * @param mixed $metadata Metadata of one stored entry.
 * @return bool
 */
function skyphusion_ai_embed_row_is_foreign( $metadata ) {
	$site = skyphusion_ai_embed_row_site( $metadata );
	if ( '' === $site || 1 === preg_match( '/[\x80-\xFF]/', $site . skyphusion_ai_embed_site_key() ) ) {
		return false;
	}
	return ! in_array( $site, skyphusion_ai_embed_own_keys(), true );
}

/**
 * True when a stored entry is one of another site for certain.
 *
 * This keeps a removal from the entry of another site, so any doubt gives
 * false. A key saved at the last full run must also be the key now. With no
 * saved key there was no such run. An entry of ours with no known place then
 * names no site, because version 0.9.1 and earlier wrote none.
 *
 * @param mixed $metadata Metadata of one stored entry.
 * @return bool
 */
function skyphusion_ai_embed_row_is_theirs( $metadata ) {
	$saved = (string) get_option( skyphusion_ai_embed_site_option(), '' );
	$now   = skyphusion_ai_embed_site_key();
	return '' !== $now && ( '' === $saved || $now === $saved ) && skyphusion_ai_embed_row_is_foreign( $metadata );
}

/**
 * True when the settings name the account of the index.
 *
 * @param array<string, mixed> $config Saved choices.
 * @return bool
 */
function skyphusion_ai_embed_account_known( $config ) {
	return '' !== (string) ( $config['account'] ?? '' ) || '' !== (string) ( $config['account_seen'] ?? '' );
}

/**
 * Up to 20 posts with a record of a stored entry: the lowest and highest ids.
 *
 * @return array<int, int>
 */
function skyphusion_ai_embed_sample_posts() {
	global $wpdb;
	if ( ! isset( $wpdb->postmeta ) || ! method_exists( $wpdb, 'get_col' ) ) {
		return array();
	}
	$keys = array( skyphusion_ai_embed_places_key(), skyphusion_ai_embed_hash_key(), skyphusion_ai_embed_part_key() );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$low  = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) ORDER BY post_id ASC LIMIT 10", $keys[0], $keys[1], $keys[2] ) );
	$high = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) ORDER BY post_id DESC LIMIT 10", $keys[0], $keys[1], $keys[2] ) );
	// phpcs:enable
	return array_values( array_unique( array_map( 'intval', array_merge( (array) $low, (array) $high ) ) ) );
}

/**
 * The metadata of some entries of an index: those of our own posts, and those
 * that Cloudflare lists first. Each read asks for at most 20 ids.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param string $token   API token.
 * @param bool   $lost    Set to true when a read got no reply at all.
 * @return array<string, mixed>|null Null when a read failed.
 */
function skyphusion_ai_embed_sample_rows( $account, $index, $token, &$lost = false ) {
	$rows = array();
	$own  = array_map( 'skyphusion_ai_embed_vector_id', skyphusion_ai_embed_sample_posts() );
	$url  = skyphusion_ai_vectorize_url( $account, $index, 'list?count=' . SKYPHUSION_AI_EMBED_LIST_IDS );
	$list = skyphusion_ai_vectorize_request( 'GET', $url, $token, '', 'application/json' );
	if ( is_wp_error( $list ) || ! isset( $list['result']['vectors'] ) || ! is_array( $list['result']['vectors'] ) ) {
		$lost = skyphusion_ai_embed_unreached( $list );
		return null;
	}
	$listed = array_filter( array_column( $list['result']['vectors'], 'id' ), 'is_string' );
	foreach ( array( $own, array_diff( $listed, $own ) ) as $ids ) {
		if ( array() === $ids ) {
			continue;
		}
		$held = skyphusion_ai_embed_read_rows( array_slice( $ids, 0, 20 ), $account, $index, $token );
		if ( is_wp_error( $held ) ) {
			$lost = skyphusion_ai_embed_unreached( $held );
			return null;
		}
		$rows += $held;
	}
	return $rows;
}

/**
 * Judge an index with no mark and no known time by what it holds.
 *
 * An entry of another site decides first. An empty index is ours only when
 * this site saved it on this account and has never seen the time it was made.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param string $token   API token.
 * @param bool   $pinned  True when this site knows another time for this index.
 * @param bool   $lost    Set to true when a read got no reply at all.
 * @return string ours, foreign or unread.
 */
function skyphusion_ai_embed_proof_by_rows( $account, $index, $token, $pinned, &$lost = false ) {
	$rows = skyphusion_ai_embed_sample_rows( $account, $index, $token, $lost );
	if ( null === $rows ) {
		return 'unread';
	}
	if ( array() !== array_filter( $rows, 'skyphusion_ai_embed_row_is_foreign' ) ) {
		return 'foreign';
	}
	$config = skyphusion_ai_embed_config();
	$known  = '' !== (string) $config['account'] ? (string) $config['account'] : (string) $config['account_seen'];
	$saved  = ! $pinned && ! empty( $config['created'] ) && $index === (string) $config['index'] && '' !== $known && $account === $known;
	// On a multisite in subdirectories, the address of a subsite starts with the address of the main site.
	$nested = function_exists( 'is_multisite' ) && is_multisite() && ! ( function_exists( 'is_subdomain_install' ) && is_subdomain_install() );
	foreach ( $rows as $metadata ) {
		$site = skyphusion_ai_embed_row_site( $metadata );
		if ( in_array( $site, skyphusion_ai_embed_own_keys(), true ) ) {
			return 'ours';
		}
		if ( '' === $site && ( $saved || ! $nested ) && skyphusion_ai_embed_row_is_ours( $metadata ) ) {
			return 'ours';
		}
	}
	return $saved ? 'ours' : 'foreign';
}

/**
 * Ask Cloudflare whether an index is ours. See skyphusion_ai_embed_index_proof().
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param string $model   Embeddings model, or empty to accept any shape.
 * @param string $token   API token.
 * @param bool   $lost    Set to true when a read got no reply at all.
 * @return string
 */
function skyphusion_ai_embed_read_proof( $account, $index, $model, $token, &$lost = false ) {
	$url   = skyphusion_ai_vectorize_url( $account, $index, '' );
	$found = skyphusion_ai_vectorize_request( 'GET', $url, $token, '', 'application/json' );
	if ( is_wp_error( $found ) ) {
		$lost = skyphusion_ai_embed_unreached( $found );
		return skyphusion_ai_embed_error_is( $found, 'no_index' ) ? 'gone' : 'unread';
	}
	if ( ! isset( $found['result']['config']['dimensions'], $found['result']['config']['metric'] ) ) {
		return 'unread';
	}
	$shape = $found['result']['config'];
	$sizes = array_combine( skyphusion_ai_embed_presets(), array( 384, 768, 1024 ) );
	if ( '' !== $model && ( ! isset( $sizes[ $model ] ) || (int) $shape['dimensions'] !== $sizes[ $model ] || 'cosine' !== $shape['metric'] ) ) {
		return 'foreign';
	}
	$mark   = isset( $found['result']['description'] ) ? (string) $found['result']['description'] : '';
	$time   = skyphusion_ai_embed_reply_time( $found );
	$pin    = '' === $time ? '' : skyphusion_ai_embed_pin( $account, $index );
	$prefix = skyphusion_ai_embed_mark_prefix();
	if ( 0 === strpos( $mark, $prefix ) ) {
		// An id that is not saved is equal to no mark.
		$id    = (string) get_option( 'skyphusion_ai_embed_install', '' );
		$proof = '' !== $id && substr( $mark, strlen( $prefix ) ) === $id ? 'ours' : 'foreign';
	} elseif ( '' !== $pin && $pin === $time ) {
		$proof = 'ours';
	} else {
		$proof = skyphusion_ai_embed_proof_by_rows( $account, $index, $token, '' !== $pin, $lost );
	}
	if ( 'ours' === $proof ) {
		skyphusion_ai_embed_pin_save( $account, $index, $time );
	}
	return $proof;
}

/**
 * Whether an index is the index of this site.
 *
 * The answers are ours, foreign, gone (no index has this name) and unread
 * (Cloudflare did not say). An answer ours is kept for this request, for 30
 * seconds at most. A bridge has only the index of this site.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param string $model   Embeddings model, or empty to accept any shape.
 * @param string $token   API token.
 * @param bool   $fresh   True to ask Cloudflare again.
 * @param bool   $lost    Set to true when a read got no reply at all.
 * @return string
 */
function skyphusion_ai_embed_index_proof( $account, $index, $model, $token, $fresh = false, &$lost = false ) {
	if ( skyphusion_ai_cf_bridge_on() ) {
		return 'ours';
	}
	// The index of the original is never the index of a copy.
	if ( skyphusion_ai_embed_copied_index( $account, $index ) ) {
		return 'foreign';
	}
	$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	$key  = md5( $blog . '|' . $account . '|' . $index . '|' . $token );
	$kept = $GLOBALS['skyphusion_ai_embed_proof'][ $key ] ?? 0;
	if ( ! $fresh && 30 > time() - $kept ) {
		return 'ours';
	}
	$proof = skyphusion_ai_embed_read_proof( $account, $index, $model, $token, $lost );
	if ( 'ours' === $proof && '' !== $model ) {
		$GLOBALS['skyphusion_ai_embed_proof'][ $key ] = time();
	} elseif ( 'foreign' === $proof || 'gone' === $proof ) {
		unset( $GLOBALS['skyphusion_ai_embed_proof'][ $key ] );
	}
	return $proof;
}

/**
 * Why text of a post must not be stored in an index, or null when it may be.
 *
 * A store that got no clear answer, or found no index, is marked as failed, so
 * it is tried again.
 * With no pass to stop, the screen learns here that the name is in use.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param string $model   Embeddings model.
 * @param string $token   API token.
 * @return array<string, mixed>|null
 */
function skyphusion_ai_embed_store_refusal( $post_id, $account, $index, $model, $token ) {
	$lost  = false;
	$proof = skyphusion_ai_embed_index_proof( $account, $index, $model, $token, false, $lost );
	if ( 'ours' === $proof ) {
		return null;
	}
	if ( 'foreign' !== $proof ) {
		skyphusion_ai_embed_fail_set( $post_id, true );
	}
	$cursor = skyphusion_ai_embed_cursor();
	if ( 'foreign' === $proof && empty( $cursor['active'] ) ) {
		$cursor['state']  = 'blocked';
		$cursor['reason'] = 'name_taken';
		skyphusion_ai_embed_cursor_save( $cursor );
	}
	return array(
		'state'     => 'blocked',
		'unreached' => $lost,
		'wait'      => 'gone' === $proof && skyphusion_ai_embed_index_is_new( $account, $index ),
	);
}
