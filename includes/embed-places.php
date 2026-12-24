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
 * Save the places of one post.
 *
 * @param int                              $post_id Post id.
 * @param array<int, array<string, mixed>> $places  Places.
 * @return void
 */
function skyphusion_ai_embed_places_save( $post_id, $places ) {
	if ( array() === $places ) {
		if ( function_exists( 'delete_post_meta' ) ) {
			delete_post_meta( (int) $post_id, skyphusion_ai_embed_places_key() );
		}
		return;
	}
	if ( function_exists( 'update_post_meta' ) ) {
		update_post_meta( (int) $post_id, skyphusion_ai_embed_places_key(), array_values( $places ) );
	}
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
 * Record a place after Cloudflare accepted a write there. Nothing else writes
 * a known place, except a read that found the entry.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id of the request URL.
 * @param string $index   Index name of the request URL.
 * @param int    $count   Passage count now held there.
 * @param string $hash    Hash of the text stored there.
 * @return void
 */
function skyphusion_ai_embed_place_accepted( $post_id, $account, $index, $count, $hash ) {
	$account = skyphusion_ai_provider_account_id( $account );
	$index   = skyphusion_ai_embed_index_name( $index );
	if ( '' === $account || '' === $index ) {
		return;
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
	skyphusion_ai_embed_places_save( $post_id, $places );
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
	if ( empty( $config['created'] ) || '' === $account || '' === $token ) {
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
