<?php
/**
 * The place of each stored entry: which account and which index hold it.
 *
 * A place record is {account, index, count, hash}. A record written by
 * version 0.9.1 has no place. It is read as one entry with an empty account,
 * the "place not known" entry, which also keeps the list `absent`: the
 * places where a read by id did not find it.
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post meta with the places of one post. The underscore keeps it protected.
 *
 * @return string
 */
function skyphusion_ai_embed_places_key() {
	return '_skyphusion_ai_embed_places';
}

/**
 * Keep the embed records out of the custom fields box and the meta APIs.
 *
 * @param bool   $is_protected Whether the key is protected already.
 * @param string $key          Meta key.
 * @param string $type         Object type.
 * @return bool
 */
function skyphusion_ai_embed_protected_meta( $is_protected, $key, $type = '' ) {
	if ( '' !== $type && 'post' !== $type ) {
		return $is_protected;
	}
	$keys = array(
		skyphusion_ai_embed_hash_key(),
		skyphusion_ai_embed_part_key(),
		skyphusion_ai_embed_fail_key(),
		skyphusion_ai_embed_places_key(),
		'skyphusion_ai_related_list',
	);
	return $is_protected || in_array( $key, $keys, true );
}

/**
 * The saved account id in use now, or an empty string when it is not valid.
 *
 * @return string
 */
function skyphusion_ai_embed_account() {
	return skyphusion_ai_provider_account_id( skyphusion_ai_embed_credentials()['account_id'] );
}

/**
 * Short key of one place. The option name of a kept removal ends with it.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return string
 */
function skyphusion_ai_embed_place_key( $account, $index ) {
	return substr( md5( $account . '|' . $index ), 0, 12 );
}

/**
 * The stored places meta of one post, checked. Empty when there is none.
 *
 * A row whose account or index does not fit its grammar is not used as a
 * place. Its passage count joins the "place not known" entry, so a later
 * save keeps the fact that the post had a stored entry.
 *
 * @param int $post_id Post id.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_embed_places_stored( $post_id ) {
	if ( ! function_exists( 'get_post_meta' ) ) {
		return array();
	}
	$saved = get_post_meta( (int) $post_id, skyphusion_ai_embed_places_key(), true );
	if ( ! is_array( $saved ) ) {
		return array();
	}
	$places = array();
	$bad    = array();
	foreach ( $saved as $place ) {
		if ( ! is_array( $place ) || ! isset( $place['account'], $place['index'], $place['count'], $place['hash'] ) ) {
			continue;
		}
		$account = (string) $place['account'];
		$index   = (string) $place['index'];
		if ( '' === $account ) {
			$index = '';
		} elseif ( skyphusion_ai_provider_account_id( $account ) !== $account || skyphusion_ai_embed_index_name( $index ) !== $index ) {
			$bad[] = max( 1, (int) $place['count'] );
			continue;
		}
		$places[] = array(
			'account' => $account,
			'index'   => $index,
			'count'   => max( 1, (int) $place['count'] ),
			'hash'    => (string) $place['hash'],
			'absent'  => isset( $place['absent'] ) && is_array( $place['absent'] ) ? array_values( $place['absent'] ) : array(),
		);
	}
	foreach ( $bad as $count ) {
		$places = skyphusion_ai_embed_with_unknown( $places, array( 'count' => $count ) );
	}
	return $places;
}

/**
 * The places of one post. A record with no place is one unknown entry.
 *
 * @param int $post_id Post id.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_embed_places( $post_id ) {
	$places = skyphusion_ai_embed_places_stored( $post_id );
	if ( array() !== $places ) {
		return $places;
	}
	$hash  = skyphusion_ai_embed_hash_get( $post_id );
	$parts = skyphusion_ai_embed_part_count( $post_id );
	if ( '' === $hash && 1 > $parts ) {
		return array();
	}
	return array(
		array(
			'account' => '',
			'index'   => '',
			'count'   => max( 1, $parts ),
			'hash'    => $hash,
			'absent'  => array(),
		),
	);
}

/**
 * Save the places of one post. False means the record is not saved.
 *
 * @param int                              $post_id Post id.
 * @param array<int, array<string, mixed>> $places  Places.
 * @return bool
 */
function skyphusion_ai_embed_places_save( $post_id, $places ) {
	if ( array() === $places ) {
		if ( function_exists( 'delete_post_meta' ) ) {
			delete_post_meta( (int) $post_id, skyphusion_ai_embed_places_key() );
		}
		return true;
	}
	if ( ! function_exists( 'update_post_meta' ) ) {
		return false;
	}
	if ( update_post_meta( (int) $post_id, skyphusion_ai_embed_places_key(), array_values( $places ) ) ) {
		return true;
	}
	// WordPress also returns false for a value that is already saved.
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( (int) $post_id, 'post_meta' );
	}
	return get_post_meta( (int) $post_id, skyphusion_ai_embed_places_key(), true ) === array_values( $places );
}

/**
 * Position of one known place in a list, or -1.
 *
 * @param array<int, array<string, mixed>> $places  Places.
 * @param string                           $account Account id.
 * @param string                           $index   Index name.
 * @return int
 */
function skyphusion_ai_embed_place_at( $places, $account, $index ) {
	foreach ( $places as $at => $place ) {
		if ( '' !== $account && $place['account'] === $account && $place['index'] === $index ) {
			return (int) $at;
		}
	}
	return -1;
}

/**
 * Position of the unknown entry in a list, or -1.
 *
 * @param array<int, array<string, mixed>> $places Places.
 * @return int
 */
function skyphusion_ai_embed_unknown_at( $places ) {
	foreach ( $places as $at => $place ) {
		if ( '' === $place['account'] ) {
			return (int) $at;
		}
	}
	return -1;
}

/**
 * Record a place and what it holds. A store records it before the request as
 * one that may hold the entry, and again after Cloudflare accepts the write.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id of the request URL.
 * @param string $index   Index name of the request URL.
 * @param int    $count   Passage count now held there.
 * @param string $hash    Hash of the text stored there.
 * @return bool False when the record is not saved.
 */
function skyphusion_ai_embed_place_accepted( $post_id, $account, $index, $count, $hash ) {
	$account = skyphusion_ai_provider_account_id( $account );
	$index   = skyphusion_ai_embed_index_name( $index );
	if ( '' === $account || '' === $index ) {
		return false;
	}
	$places = skyphusion_ai_embed_places( $post_id );
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	$place  = array(
		'account' => $account,
		'index'   => $index,
		'count'   => max( 1, (int) $count ),
		'hash'    => (string) $hash,
		'absent'  => array(),
	);
	if ( 0 > $at ) {
		$places[] = $place;
	} else {
		$places[ $at ] = $place;
	}
	return skyphusion_ai_embed_places_save( $post_id, $places );
}

/**
 * Record that a place may hold this many passages, before a write to it.
 *
 * The hash is empty, so the next save stores the text again. The count never
 * goes down here.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param int    $count   Passage count of the write.
 * @return bool False when the record is not saved.
 */
function skyphusion_ai_embed_place_may_hold( $post_id, $account, $index, $count ) {
	$count = max( (int) $count, skyphusion_ai_embed_place_count( $post_id, $account, $index ) );
	return skyphusion_ai_embed_place_accepted( $post_id, $account, $index, $count, '' );
}

/**
 * True when an index may hold an entry of the post. A failed store with no
 * place counts, because a reply can be lost after Cloudflare applied it.
 *
 * @param int $post_id Post id.
 * @return bool
 */
function skyphusion_ai_embed_may_be_held( $post_id ) {
	return array() !== skyphusion_ai_embed_places( $post_id ) || skyphusion_ai_embed_failed( $post_id );
}

/**
 * Whether the text of a post that is not public may be stored now.
 *
 * The answer is allow, live (an assistant Worker can read this index) or
 * cannot (the plugin cannot check). One answer is kept for 30 seconds at most.
 *
 * @param string $index The index that the text goes to. Empty means this site's index.
 * @return string
 */
function skyphusion_ai_embed_private_rule( $index = '' ) {
	if ( skyphusion_ai_embed_worker_in_use() ) {
		return 'live';
	}
	$credentials = skyphusion_ai_embed_credentials();
	$account     = skyphusion_ai_embed_account();
	$token       = $credentials['token'];
	if ( '' === $account || '' === $token || skyphusion_ai_bridge_token_is( $token ) || ! function_exists( 'skyphusion_ai_worker_live' ) ) {
		return 'cannot';
	}
	$index = '' !== $index ? $index : (string) skyphusion_ai_embed_config()['index'];
	$key   = md5( $account . '|' . $token . '|' . $index );
	$kept  = isset( $GLOBALS['skyphusion_ai_embed_private_rule'] ) ? $GLOBALS['skyphusion_ai_embed_private_rule'] : null;
	if ( is_array( $kept ) && $kept['key'] === $key && 30 > time() - $kept['at'] ) {
		return $kept['answer'];
	}
	$live   = skyphusion_ai_worker_live( $account, $token, 5 );
	$answer = 'live';
	if ( is_wp_error( $live ) ) {
		$answer = 'cannot';
	} elseif ( 'missing' === $live['state'] || ( 'other' === $live['state'] && '' !== $live['index'] && $live['index'] !== $index ) ) {
		// No script, or the script of another site that reads another index.
		$answer = 'allow';
	}
	$GLOBALS['skyphusion_ai_embed_private_rule'] = array(
		'key'    => $key,
		'at'     => time(),
		'answer' => $answer,
	);
	return $answer;
}

/**
 * The name of the daily check for stored posts that are not public.
 *
 * @return string
 */
function skyphusion_ai_embed_hidden_hook() {
	return 'skyphusion_ai_embed_hidden_event';
}

/**
 * Schedule the daily check once there is an index.
 *
 * @return void
 */
function skyphusion_ai_embed_hidden_ensure() {
	if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) || empty( skyphusion_ai_embed_config()['created'] ) ) {
		return;
	}
	if ( ! wp_next_scheduled( skyphusion_ai_embed_hidden_hook() ) ) {
		wp_schedule_event( time() + 3600, 'daily', skyphusion_ai_embed_hidden_hook() );
	}
}

/**
 * The daily check. It removes stored posts that are not public when an assistant
 * Worker can read them. It removes nothing when it cannot check.
 *
 * @return void
 */
function skyphusion_ai_embed_hidden_event() {
	// A waiting removal has no place to find it by, so the private rule does not gate it.
	skyphusion_ai_embed_retry_removals();
	skyphusion_ai_embed_removal_ensure();
	$config = skyphusion_ai_embed_config();
	if ( empty( $config['created'] ) ) {
		return;
	}
	$hidden = skyphusion_ai_embed_hidden_ids();
	// With nothing to protect, no request is made.
	if ( empty( $hidden ) || 'live' !== skyphusion_ai_embed_private_rule() ) {
		return;
	}
	skyphusion_ai_embed_remove_hidden( $config );
}

/**
 * Why private posts are not stored, when the owner asked for them.
 *
 * @return array{rule: string, held: int|null}|null Null when there is nothing to say.
 */
function skyphusion_ai_embed_private_blocked() {
	$config = skyphusion_ai_embed_config();
	if ( empty( $config['created'] ) || ! in_array( 'private', (array) $config['statuses'], true ) ) {
		return null;
	}
	$rule = skyphusion_ai_embed_private_rule();
	if ( 'allow' === $rule ) {
		return null;
	}
	$hidden = skyphusion_ai_embed_hidden_ids();
	$held   = null === $hidden ? null : count( $hidden );
	return array(
		'rule' => $rule,
		'held' => $held,
	);
}

/**
 * Say on the settings screen why private posts are not stored.
 *
 * @return void
 */
function skyphusion_ai_embed_render_private() {
	$blocked = skyphusion_ai_embed_private_blocked();
	if ( null === $blocked || ! function_exists( 'esc_html' ) ) {
		return;
	}
	$lines = array();
	if ( 'live' === $blocked['rule'] ) {
		$lines[] = __( 'Private posts are not stored, because an assistant Worker is live on this account.', 'skyphusion-ai' );
	} else {
		$lines[] = __( 'Private posts are not stored, because the plugin cannot check for a live assistant Worker. The API token needs the Workers Scripts, Read permission.', 'skyphusion-ai' );
	}
	if ( null !== $blocked['held'] && 0 < $blocked['held'] ) {
		/* translators: %d is a number of posts. */
		$lines[] = sprintf( __( 'Posts that are not public and are still in the index: %d.', 'skyphusion-ai' ), $blocked['held'] );
	}
	foreach ( $lines as $line ) {
		echo '<p class="notice notice-warning inline skyphusion-ai-embed-private">' . esc_html( $line ) . '</p>';
	}
}

/**
 * Read a post and the settings again, without the object cache, and say whether
 * the post may still be stored. Another request can change them during a store.
 *
 * @param int    $post_id   Post id.
 * @param int    $parent_id Parent id at the start of the store, or zero.
 * @param string $index     The index that the text went to. Empty means this site's index.
 * @return bool
 */
function skyphusion_ai_embed_still_stored( $post_id, $parent_id = 0, $index = '' ) {
	if ( function_exists( 'wp_cache_delete' ) ) {
		foreach ( array_filter( array( (int) $post_id, (int) $parent_id ) ) as $id ) {
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
		}
		foreach ( array( skyphusion_ai_embed_option_name(), 'skyphusion_ai_worker', 'alloptions', 'notoptions' ) as $name ) {
			wp_cache_delete( $name, 'options' );
		}
	}
	$post = skyphusion_ai_embed_load( $post_id );
	if ( null === $post ) {
		return false;
	}
	$config = skyphusion_ai_embed_config();
	$fields = isset( $config['fields'] ) && is_array( $config['fields'] ) ? $config['fields'] : array();
	if ( ! skyphusion_ai_embed_included( $post, $config ) || '' === skyphusion_ai_embed_text( $post, $fields ) ) {
		return false;
	}
	return skyphusion_ai_embed_is_public( $post_id ) || 'allow' === skyphusion_ai_embed_private_rule( $index );
}

/**
 * Remove a post that may no longer be stored, after the reply to its store.
 *
 * @param int                  $post_id     Post id.
 * @param array<string, mixed> $credentials Account id and token.
 * @param string               $account     Account of the store.
 * @param string               $index       Index of the store.
 * @param int                  $count       Highest passage count the index may hold.
 * @param bool                 $unreached   True when the store had no reply.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_take_back( $post_id, $credentials, $account, $index, $count, $unreached ) {
	skyphusion_ai_embed_place_may_hold( $post_id, $account, $index, $count );
	$removed = skyphusion_ai_embed_remove( $post_id, skyphusion_ai_embed_config(), $credentials );
	// A store with no reply can still arrive after this delete, so one more removal waits.
	if ( $unreached ) {
		skyphusion_ai_embed_pending_write( $post_id, $account, $index, $count );
	}
	return $removed;
}

/**
 * Passages that the text of a post makes now, or zero.
 *
 * @param int $post_id Post id.
 * @return int
 */
function skyphusion_ai_embed_current_passages( $post_id ) {
	$post = skyphusion_ai_embed_load( $post_id );
	if ( null === $post ) {
		return 0;
	}
	$config = skyphusion_ai_embed_config();
	$fields = isset( $config['fields'] ) && is_array( $config['fields'] ) ? $config['fields'] : array();
	return count( skyphusion_ai_embed_passages( skyphusion_ai_embed_text( $post, $fields ) ) );
}

/**
 * Passage count that one place may hold, or zero.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return int
 */
function skyphusion_ai_embed_place_count( $post_id, $account, $index ) {
	$places = skyphusion_ai_embed_places( $post_id );
	$count  = skyphusion_ai_embed_pending_count( $post_id, $account, $index );
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	if ( 0 <= $at ) {
		return max( $count, $places[ $at ]['count'] );
	}
	$at = skyphusion_ai_embed_unknown_at( $places );
	if ( 0 <= $at && ! in_array( skyphusion_ai_embed_place_key( $account, $index ), $places[ $at ]['absent'], true ) ) {
		return max( $count, $places[ $at ]['count'] );
	}
	return $count;
}

/**
 * How the current place holds this text.
 *
 * @param int    $post_id Post id.
 * @param string $hash    Hash of the text now.
 * @return string known, unknown (a 0.9.1 record not read here yet), or an empty string when it must be stored.
 */
function skyphusion_ai_embed_stored_here( $post_id, $hash ) {
	$account = skyphusion_ai_embed_account();
	$index   = (string) skyphusion_ai_embed_config()['index'];
	// With no account there is no place to compare.
	if ( '' === $account ) {
		return skyphusion_ai_embed_hash_get( $post_id ) === $hash ? 'known' : '';
	}
	$places = skyphusion_ai_embed_places( $post_id );
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	if ( 0 <= $at ) {
		return $places[ $at ]['hash'] === $hash ? 'known' : '';
	}
	$at = skyphusion_ai_embed_unknown_at( $places );
	if ( 0 > $at || in_array( skyphusion_ai_embed_place_key( $account, $index ), $places[ $at ]['absent'], true ) ) {
		return '';
	}
	return $places[ $at ]['hash'] === $hash ? 'unknown' : '';
}

/**
 * Forget one known place. The last one takes the hash and part count with it.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return void
 */
function skyphusion_ai_embed_place_drop( $post_id, $account, $index ) {
	$places = skyphusion_ai_embed_places_stored( $post_id );
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	if ( 0 > $at ) {
		return;
	}
	unset( $places[ $at ] );
	skyphusion_ai_embed_places_save( $post_id, $places );
	if ( array() === $places ) {
		skyphusion_ai_embed_hash_set( $post_id, '' );
		skyphusion_ai_embed_part_set( $post_id, 0 );
	}
}

/**
 * Add the data of a kept removal with no account to a list of places.
 *
 * @param array<int, array<string, mixed>> $places Places.
 * @param array<string, mixed>             $row    Stored data of the row.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_embed_with_unknown( $places, $row ) {
	if ( ! isset( $row['count'] ) ) {
		return $places;
	}
	$absent = isset( $row['absent'] ) && is_array( $row['absent'] ) ? $row['absent'] : array();
	$at     = skyphusion_ai_embed_unknown_at( $places );
	if ( 0 > $at ) {
		$places[] = array(
			'account' => '',
			'index'   => '',
			'count'   => max( 1, (int) $row['count'] ),
			'hash'    => '',
			'absent'  => array_values( $absent ),
		);
		return $places;
	}
	$places[ $at ]['count']  = max( (int) $places[ $at ]['count'], (int) $row['count'] );
	$places[ $at ]['absent'] = array_values( array_unique( array_merge( $places[ $at ]['absent'], $absent ) ) );
	return $places;
}

/**
 * Move a kept removal with no account back into the record of a post that
 * belongs in the index again. The record holds it from then on.
 *
 * @param int    $post_id Post id.
 * @param string $name    Option name of the row.
 * @return void
 */
function skyphusion_ai_embed_adopt_unknown( $post_id, $name ) {
	$row = skyphusion_ai_embed_pending_read( $name );
	if ( ! isset( $row['count'], $row['account'] ) || '' !== $row['account'] ) {
		return;
	}
	skyphusion_ai_embed_places_save( $post_id, skyphusion_ai_embed_with_unknown( skyphusion_ai_embed_places( $post_id ), $row ) );
	skyphusion_ai_embed_removal_forget( $name );
}

/**
 * Which of these ids one index holds.
 *
 * A failed request and a reply that does not parse are errors. Neither one
 * means that an id is not there.
 *
 * @param array<int, string> $ids     Vector ids.
 * @param string             $account Account id.
 * @param string             $index   Index name.
 * @param string             $token   API token.
 * @return array<int, string>|WP_Error
 */
function skyphusion_ai_embed_read_ids( $ids, $account, $index, $token ) {
	$bad = new WP_Error( 'skyphusion_ai_embed', 'Vectorize did not answer the read.' );
	if ( '' === skyphusion_ai_embed_index_name( $index ) || '' === skyphusion_ai_provider_account_id( $account ) ) {
		return $bad;
	}
	$url   = skyphusion_ai_vectorize_url( $account, $index, 'get_by_ids' );
	$reply = skyphusion_ai_vectorize_request( 'POST', $url, $token, (string) wp_json_encode( array( 'ids' => array_values( $ids ) ) ), 'application/json' );
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	if ( ! isset( $reply['result'] ) || ! is_array( $reply['result'] ) ) {
		return $bad;
	}
	$rows = isset( $reply['result']['vectors'] ) && is_array( $reply['result']['vectors'] ) ? $reply['result']['vectors'] : $reply['result'];
	$held = array();
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || ! isset( $row['id'] ) || ! is_string( $row['id'] ) ) {
			return $bad;
		}
		$held[] = $row['id'];
	}
	return $held;
}

/**
 * Read the place of 0.9.1 records from the index in use now.
 *
 * One request reads at most 20 posts. Found: the place is written. Not
 * found: the unknown entry remembers this place, so it is not read here
 * again. A failed read writes nothing.
 *
 * @param array<int, int> $post_ids Post ids.
 * @return true|WP_Error True, or the error of the first failed read.
 */
function skyphusion_ai_embed_resolve( $post_ids ) {
	$config  = skyphusion_ai_embed_config();
	$account = skyphusion_ai_embed_account();
	$index   = (string) $config['index'];
	$token   = (string) skyphusion_ai_embed_credentials()['token'];
	if ( ! skyphusion_ai_embed_index_ours( $config ) || '' === $account || '' === $token ) {
		return true;
	}
	$key    = skyphusion_ai_embed_place_key( $account, $index );
	$unread = array();
	foreach ( $post_ids as $post_id ) {
		$places = skyphusion_ai_embed_places( $post_id );
		$at     = skyphusion_ai_embed_unknown_at( $places );
		if ( 0 <= $at && ! in_array( $key, $places[ $at ]['absent'], true ) ) {
			$unread[] = (int) $post_id;
		}
	}
	foreach ( array_chunk( $unread, 20 ) as $chunk ) {
		$ids  = array_map( 'skyphusion_ai_embed_vector_id', $chunk );
		$held = skyphusion_ai_embed_read_ids( $ids, $account, $index, $token );
		if ( is_wp_error( $held ) ) {
			return $held;
		}
		foreach ( $chunk as $post_id ) {
			$places = skyphusion_ai_embed_places( $post_id );
			$at     = skyphusion_ai_embed_unknown_at( $places );
			if ( 0 > $at ) {
				continue;
			}
			if ( in_array( skyphusion_ai_embed_vector_id( $post_id ), $held, true ) ) {
				$known = $places[ $at ];
				unset( $places[ $at ] );
				$there = skyphusion_ai_embed_place_at( $places, $account, $index );
				if ( 0 > $there ) {
					$known['account'] = $account;
					$known['index']   = $index;
					$known['absent']  = array();
					$places[]         = $known;
				}
			} else {
				$places[ $at ]['absent'][] = $key;
			}
			skyphusion_ai_embed_places_save( $post_id, $places );
		}
	}
	return true;
}

/**
 * Posts with an unfinished removal that a visitor must not see, by place.
 * Null means the list could not be read.
 *
 * @return array{here: int, other: array<string, int>, unknown: int, absent: int}|null
 */
function skyphusion_ai_embed_unfinished() {
	$pending = skyphusion_ai_embed_pending_removals();
	if ( null === $pending ) {
		return null;
	}
	$account = skyphusion_ai_embed_account();
	$key     = skyphusion_ai_embed_place_key( $account, (string) skyphusion_ai_embed_config()['index'] );
	$here    = array();
	$other   = array();
	$unknown = array();
	$absent  = array();
	foreach ( $pending as $row ) {
		$post_id = $row['post_id'];
		if ( skyphusion_ai_embed_is_public( $post_id ) ) {
			continue;
		}
		if ( '' === $row['account'] ) {
			$unknown[ $post_id ] = true;
			if ( in_array( $key, $row['absent'], true ) ) {
				$absent[ $post_id ] = true;
			}
		} elseif ( $row['account'] === $account ) {
			$here[ $post_id ] = true;
		} else {
			$other[ $row['account'] ][ $post_id ] = true;
		}
	}
	return array(
		'here'    => count( $here ),
		'other'   => array_map( 'count', $other ),
		'unknown' => count( $unknown ),
		'absent'  => count( $absent ),
	);
}

/**
 * Say on the settings screen which removals are not finished.
 *
 * @return void
 */
function skyphusion_ai_embed_render_unfinished() {
	if ( ! function_exists( 'esc_html' ) ) {
		return;
	}
	$counts = skyphusion_ai_embed_unfinished();
	$lines  = array();
	if ( null === $counts ) {
		$lines[] = __( 'The list of unfinished removals could not be read.', 'skyphusion-ai' );
	} else {
		if ( 0 < $counts['here'] ) {
			/* translators: %d is a number of posts. */
			$lines[] = sprintf( __( 'Hidden or deleted posts that wait for removal from the index: %d.', 'skyphusion-ai' ), $counts['here'] );
		}
		foreach ( $counts['other'] as $account => $count ) {
			/* translators: 1: number of posts, 2: Cloudflare account id. */
			$lines[] = sprintf( __( 'Hidden or deleted posts with entries in another account: %1$d. Save account %2$s again to remove them.', 'skyphusion-ai' ), $count, $account );
		}
		if ( 0 < $counts['unknown'] ) {
			/* translators: 1: number of posts, 2: number of those posts. */
			$lines[] = sprintf( __( 'Hidden or deleted posts whose entries have no known place: %1$d. Not in this index: %2$d. The plugin has not removed those. Save the account that stored them.', 'skyphusion-ai' ), $counts['unknown'], $counts['absent'] );
		}
	}
	foreach ( $lines as $line ) {
		echo '<p class="notice notice-warning inline skyphusion-ai-embed-unfinished">' . esc_html( $line ) . '</p>';
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'is_protected_meta', 'skyphusion_ai_embed_protected_meta', 10, 3 );
}
if ( function_exists( 'add_action' ) ) {
	add_action( 'admin_init', 'skyphusion_ai_embed_hidden_ensure' );
	add_action( skyphusion_ai_embed_hidden_hook(), 'skyphusion_ai_embed_hidden_event' );
}
