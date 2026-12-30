<?php
/**
 * The place of each stored entry: which account and which index hold it.
 *
 * A place record is {account, index, count, hash, at}. The time `at` is when
 * the place was written last. A record of version 0.9.3 or earlier has no
 * time. A record written by version 0.9.1 has no place. It is read as one
 * entry with an empty account, the "place not known" entry, which also keeps
 * the list `absent`: the places where a read by id did not find it.
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seconds by which the clocks of two servers of one site can differ.
 */
const SKYPHUSION_AI_EMBED_CLOCK_MARGIN = 5;

/** The most ids that Vectorize accepts in one read by id. */
const SKYPHUSION_AI_EMBED_READ_IDS = 20;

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
		skyphusion_ai_embed_unsent_key(),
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
 * The time now for a record, or a time that is some seconds earlier.
 *
 * It is text of a fixed length, so two times compare in the right order.
 *
 * @param int $less Seconds to take off.
 * @return string
 */
function skyphusion_ai_embed_now( $less = 0 ) {
	return sprintf( '%.6F', microtime( true ) - $less );
}

/**
 * The time when a place or a waiting removal was written.
 *
 * @param array<string, mixed> $row Stored data.
 * @return string Empty when the record has no valid time. That is earlier than every time.
 */
function skyphusion_ai_embed_at( $row ) {
	$at = isset( $row['at'] ) && is_string( $row['at'] ) ? $row['at'] : '';
	return 1 === preg_match( '/^\d{10}\.\d{6}\z/', $at ) ? $at : '';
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
			$bad[] = max( 1, skyphusion_ai_embed_capped_count( $place['count'] ) );
			continue;
		}
		$checked = array(
			'account' => $account,
			'index'   => $index,
			'count'   => max( 1, skyphusion_ai_embed_capped_count( $place['count'] ) ),
			'hash'    => (string) $place['hash'],
			'absent'  => isset( $place['absent'] ) && is_array( $place['absent'] ) ? array_values( $place['absent'] ) : array(),
			'at'      => skyphusion_ai_embed_at( $place ),
		);
		// A removal that failed made the hash empty, and no store was on its way.
		if ( '' === $checked['hash'] && ! empty( $place['emptied'] ) ) {
			$checked['emptied'] = true;
		}
		if ( isset( $place['site'] ) && is_string( $place['site'] ) && '' !== $place['site'] ) {
			$checked['site'] = $place['site'];
		}
		if ( '' === $account && isset( $place['seek'] ) && is_array( $place['seek'] ) ) {
			$checked['seek'] = $place['seek'];
		}
		$places[] = $checked;
	}
	foreach ( $bad as $count ) {
		$places = skyphusion_ai_embed_with_unknown( $places, array( 'count' => $count ) );
	}
	return $places;
}

/**
 * The places of one post. A record with no place is one unknown entry.
 *
 * Version 0.9.1 writes the hash and the part count and leaves the places as
 * they are. So a place holds at least the part count, and with no hash and no
 * part count the text at each place must be stored again.
 *
 * @param int $post_id Post id.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_embed_places( $post_id ) {
	$places = skyphusion_ai_embed_places_stored( $post_id );
	$hash   = skyphusion_ai_embed_hash_get( $post_id );
	$parts  = skyphusion_ai_embed_part_count( $post_id );
	if ( array() !== $places ) {
		foreach ( array_keys( $places ) as $at ) {
			$places[ $at ]['count'] = max( $places[ $at ]['count'], $parts );
			$places[ $at ]['hash']  = '' === $hash && 1 > $parts ? '' : $places[ $at ]['hash'];
		}
		return $places;
	}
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
			'at'      => '',
		),
	);
}

/**
 * Join the change of this request with the change of another request.
 *
 * A place that only one of them changed gets that change. A place that both
 * changed keeps the higher count, the later time and no hash, so its text is
 * stored again.
 *
 * @param array<int, array<string, mixed>> $mine   Places that this request wants.
 * @param array<int, array<string, mixed>> $before Places that this request started from.
 * @param array<int, array<string, mixed>> $theirs Places that are saved now.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_embed_places_merge( $mine, $before, $theirs ) {
	$lists = array();
	foreach ( array( $mine, $before, $theirs ) as $list ) {
		$named = array();
		foreach ( $list as $place ) {
			$named[ $place['account'] . '|' . $place['index'] ] = $place;
		}
		$lists[] = $named;
	}
	$merged = array();
	foreach ( array_keys( $lists[0] + $lists[2] ) as $name ) {
		$mine   = $lists[0][ $name ] ?? null;
		$before = $lists[1][ $name ] ?? null;
		$theirs = $lists[2][ $name ] ?? null;
		if ( $theirs === $before ) {
			$merged[] = $mine;
		} elseif ( $mine === $before ) {
			$merged[] = $theirs;
		} else {
			$place = null === $mine ? $theirs : $mine;
			foreach ( array_filter( array( $before, $theirs ) ) as $other ) {
				$place['count']  = max( $place['count'], $other['count'] );
				$place['absent'] = array_values( array_unique( array_merge( $place['absent'], $other['absent'] ) ) );
				$place['at']     = max( $place['at'], $other['at'] );
			}
			$place['hash'] = '';
			// The other change can be a store.
			unset( $place['emptied'] );
			$merged[] = $place;
		}
	}
	return array_values( array_filter( $merged ) );
}

/**
 * Save the places of one post. False means the record is not saved.
 *
 * Another request can save a place after this one read the record. So the
 * record is read again here, and only the change of this request is saved.
 *
 * @param int                              $post_id Post id.
 * @param array<int, array<string, mixed>> $places  Places.
 * @param array<int, array<string, mixed>> $before  Places that this request started from.
 * @return bool
 */
function skyphusion_ai_embed_places_save( $post_id, $places, $before ) {
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( (int) $post_id, 'post_meta' );
	}
	$places = skyphusion_ai_embed_places_merge( $places, $before, skyphusion_ai_embed_places( $post_id ) );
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
 * Each time is a new write time, because the reply can come late.
 *
 * @param int         $post_id Post id.
 * @param string      $account Account id of the request URL.
 * @param string      $index   Index name of the request URL.
 * @param int         $count   Passage count now held there.
 * @param string      $hash    Hash of the text stored there.
 * @param bool        $always  True to save the place also when it was recorded the same way before.
 * @param bool        $old     True when nothing was written there, so a place on record keeps its time.
 * @param string|null $site    Site key that the stored entries hold, an empty string for none, or null to keep the key on record.
 * @return bool False when the record is not saved.
 */
function skyphusion_ai_embed_place_accepted( $post_id, $account, $index, $count, $hash, $always = false, $old = false, $site = null ) {
	$account = skyphusion_ai_provider_account_id( $account );
	$index   = skyphusion_ai_embed_index_name( $index );
	if ( '' === $account || '' === $index ) {
		return false;
	}
	$places = skyphusion_ai_embed_places( $post_id );
	$before = $places;
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	$place  = array(
		'account' => $account,
		'index'   => $index,
		'count'   => max( 1, (int) $count ),
		'hash'    => (string) $hash,
		'absent'  => array(),
		'at'      => $old && 0 <= $at ? $places[ $at ]['at'] : skyphusion_ai_embed_now(),
	);
	if ( null === $site ) {
		$site = 0 <= $at && isset( $places[ $at ]['site'] ) ? $places[ $at ]['site'] : '';
	}
	if ( '' !== $site ) {
		$place['site'] = $site;
	}
	if ( 0 > $at ) {
		$places[] = $place;
	} else {
		$places[ $at ] = $place;
		// With no place to start from, the place is a change of this request.
		if ( $always ) {
			unset( $before[ $at ] );
		}
	}
	return skyphusion_ai_embed_places_save( $post_id, $places, $before );
}

/**
 * Record that a place may hold this many passages, before a write to it.
 *
 * The hash is empty, so the next save stores the text again. The count never
 * goes down here. The place is saved also when another request drops it at the
 * same time, because this write comes after that.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @param int    $count   Passage count of the write.
 * @return bool False when the record is not saved.
 */
function skyphusion_ai_embed_place_may_hold( $post_id, $account, $index, $count ) {
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( (int) $post_id, 'post_meta' );
	}
	$count = max( (int) $count, skyphusion_ai_embed_place_count( $post_id, $account, $index ) );
	return skyphusion_ai_embed_place_accepted( $post_id, $account, $index, $count, '', true );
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
	if ( ! wp_next_scheduled( skyphusion_ai_embed_hidden_hook() ) && ! skyphusion_ai_embed_site_hold() ) {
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
	if ( skyphusion_ai_embed_site_hold() ) {
		return;
	}
	// A waiting removal has no place to find it by, so the private rule does not gate it.
	skyphusion_ai_embed_retry_removals();
	skyphusion_ai_embed_removal_ensure();
	skyphusion_ai_embed_check_ensure();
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
 * The private rule can ask Cloudflare, so the post is read again after its answer.
 *
 * @param int    $post_id   Post id.
 * @param int    $parent_id Parent id at the start of the store, or zero.
 * @param string $index     The index that the text went to. Empty means this site's index.
 * @param string $rule      Answer of the private rule, or empty to ask for it.
 * @return bool
 */
function skyphusion_ai_embed_still_stored( $post_id, $parent_id = 0, $index = '', $rule = '' ) {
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
	$unread = false;
	if ( ( ! skyphusion_ai_embed_included( $post, $config, $unread ) && ! $unread ) || '' === skyphusion_ai_embed_text( $post, $fields ) ) {
		return false;
	}
	if ( skyphusion_ai_embed_is_public( $post_id ) ) {
		return true;
	}
	if ( '' === $rule ) {
		return skyphusion_ai_embed_still_stored( $post_id, $parent_id, $index, skyphusion_ai_embed_private_rule( $index ) );
	}
	return 'allow' === $rule;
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
	// With no saved place, a waiting removal names the place of this store.
	if ( ! skyphusion_ai_embed_place_may_hold( $post_id, $account, $index, $count ) ) {
		skyphusion_ai_embed_pending_write( $post_id, $account, $index, $count, array(), '', true );
	}
	$removed = skyphusion_ai_embed_remove( $post_id, skyphusion_ai_embed_config(), $credentials );
	// A store with no reply can still arrive after this delete, so one more removal waits.
	if ( $unreached ) {
		skyphusion_ai_embed_pending_write( $post_id, $account, $index, $count );
	}
	return $removed;
}

/**
 * Remove the copy that a move wrote for a post that may be stored in the current
 * index and not in the target. The record of the current place does not change.
 *
 * The target keeps its place and a waiting removal when the delete did not pass,
 * or when the store had no reply and can still arrive.
 *
 * @param int                  $post_id     Post id.
 * @param array<string, mixed> $credentials Account id and token.
 * @param string               $account     Account of the store.
 * @param string               $index       Target index.
 * @param int                  $count       Highest passage count the target may hold.
 * @param bool                 $unreached   True when the store had no reply.
 * @return void
 */
function skyphusion_ai_embed_take_back_target( $post_id, $credentials, $account, $index, $count, $unreached ) {
	$places = skyphusion_ai_embed_places( $post_id );
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	$open   = skyphusion_ai_embed_store_open( $post_id, $account, $index, 0 > $at ? null : $places[ $at ] );
	$result = skyphusion_ai_embed_delete_passages( $post_id, $count, $account, $index, $credentials['token'] );
	$gone   = 'removed' === $result || 'missing' === $result;
	if ( $gone ) {
		skyphusion_ai_embed_removal_stamp();
	}
	if ( ! $gone || $unreached ) {
		skyphusion_ai_embed_pending_write( $post_id, $account, $index, $count, array(), '', $open );
		return;
	}
	skyphusion_ai_embed_place_deleted( $post_id, $account, $index, $count, $places, 'removed' === $result && $open );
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
 * Hash of the text that one place holds. A place that is not known gives the hash of the unknown entry.
 *
 * @param int    $post_id Post id.
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return string
 */
function skyphusion_ai_embed_place_hash( $post_id, $account, $index ) {
	$places = skyphusion_ai_embed_places( $post_id );
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	if ( 0 > $at ) {
		$at = skyphusion_ai_embed_unknown_at( $places );
	}
	return 0 > $at ? '' : $places[ $at ]['hash'];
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
		return $places[ $at ]['hash'] === $hash && ! skyphusion_ai_embed_other_site_key( $places[ $at ] ) ? 'known' : '';
	}
	$at = skyphusion_ai_embed_unknown_at( $places );
	if ( 0 > $at || in_array( skyphusion_ai_embed_place_key( $account, $index ), $places[ $at ]['absent'], true ) ) {
		return '';
	}
	return $places[ $at ]['hash'] === $hash ? 'unknown' : '';
}

/**
 * True when the entries of a place hold another key than this site has now.
 * Search would pass over them, so their text is stored again.
 *
 * The key comes from saved data only. A record with no key, such as one of
 * version 0.9.4 or earlier, counts as the same, so an update stores nothing.
 *
 * @param array<string, mixed> $place One place.
 * @return bool
 */
function skyphusion_ai_embed_other_site_key( $place ) {
	if ( ! isset( $place['site'] ) ) {
		return false;
	}
	// The store writes no key that is not ASCII, so none is compared.
	$key = skyphusion_ai_embed_site_key();
	return '' !== $key && ! skyphusion_ai_embed_key_is_unicode( $key ) && $place['site'] !== $key;
}

/**
 * Forget one known place. The last one takes the hash and part count with it.
 *
 * A place that another request changed after the earlier read stays. So does a
 * place that was written at the given time or later.
 *
 * @param int                                   $post_id Post id.
 * @param string                                $account Account id.
 * @param string                                $index   Index name.
 * @param array<int, array<string, mixed>>|null $before  Places of an earlier read, or null to read them now.
 * @param string                                $until   Time of a record, or empty to forget the place whenever it was written.
 * @return void
 */
function skyphusion_ai_embed_place_drop( $post_id, $account, $index, $before = null, $until = '' ) {
	if ( null === $before ) {
		$before = skyphusion_ai_embed_places( $post_id );
	}
	$places = $before;
	$at     = skyphusion_ai_embed_place_at( $places, $account, $index );
	if ( 0 > $at || ( '' !== $until && $until <= $places[ $at ]['at'] ) ) {
		return;
	}
	unset( $places[ $at ] );
	skyphusion_ai_embed_places_save( $post_id, $places, $before );
	if ( array() === skyphusion_ai_embed_places_stored( $post_id ) ) {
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
	$seek   = isset( $row['seek'] ) && is_array( $row['seek'] ) ? array( 'seek' => $row['seek'] ) : array();
	$at     = skyphusion_ai_embed_unknown_at( $places );
	if ( 0 > $at ) {
		$places[] = $seek + array(
			'account' => '',
			'index'   => '',
			'count'   => max( 1, skyphusion_ai_embed_capped_count( $row['count'] ) ),
			'hash'    => '',
			'absent'  => array_values( $absent ),
			'at'      => '',
		);
		return $places;
	}
	$places[ $at ]['count']  = max( (int) $places[ $at ]['count'], skyphusion_ai_embed_capped_count( $row['count'] ) );
	$places[ $at ]['absent'] = array_values( array_unique( array_merge( $places[ $at ]['absent'], $absent ) ) );
	// The row is written at each try, so its read position is the newer one.
	$places[ $at ] = $seek + $places[ $at ];
	return $places;
}

/**
 * Move a kept removal with no account back into the record of a post that
 * belongs in the index again. The record holds it from then on. The row stays
 * when the saved record does not show the entry.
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
	// The cached record can still have an entry that another request took out.
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( (int) $post_id, 'post_meta' );
	}
	$places = skyphusion_ai_embed_places( $post_id );
	skyphusion_ai_embed_places_save( $post_id, skyphusion_ai_embed_with_unknown( $places, $row ), $places );
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( (int) $post_id, 'post_meta' );
	}
	$saved = skyphusion_ai_embed_places_stored( $post_id );
	$at    = skyphusion_ai_embed_unknown_at( $saved );
	if ( 0 <= $at && (int) $row['count'] <= $saved[ $at ]['count'] ) {
		skyphusion_ai_embed_removal_forget( $name );
	}
}

/**
 * The entries that one index holds under these ids, with their vectors.
 *
 * A failed request and a reply that does not parse are errors. Neither one
 * means that an id is not there.
 *
 * @param array<int, string> $ids     Vector ids, at most SKYPHUSION_AI_EMBED_READ_IDS.
 * @param string             $account Account id.
 * @param string             $index   Index name.
 * @param string             $token   API token.
 * @return array<string, array{metadata: array<string, mixed>, values: array<int|string, mixed>}>|WP_Error
 */
function skyphusion_ai_embed_read_entries( $ids, $account, $index, $token ) {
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
		$held[ $row['id'] ] = array(
			'metadata' => isset( $row['metadata'] ) && is_array( $row['metadata'] ) ? $row['metadata'] : array(),
			'values'   => isset( $row['values'] ) && is_array( $row['values'] ) ? $row['values'] : array(),
		);
	}
	return $held;
}

/**
 * The entries that one index holds under these ids, as id to metadata.
 *
 * @param array<int, string> $ids     Vector ids.
 * @param string             $account Account id.
 * @param string             $index   Index name.
 * @param string             $token   API token.
 * @return array<string, array<string, mixed>>|WP_Error
 */
function skyphusion_ai_embed_read_rows( $ids, $account, $index, $token ) {
	$held = skyphusion_ai_embed_read_entries( $ids, $account, $index, $token );
	return is_wp_error( $held ) ? $held : array_map(
		function ( $entry ) {
			return $entry['metadata'];
		},
		$held
	);
}

/**
 * The time at which the reads of one try must stop.
 *
 * @return float
 */
function skyphusion_ai_embed_read_until() {
	if ( isset( $GLOBALS['skyphusion_ai_embed_send_until'] ) ) {
		return (float) $GLOBALS['skyphusion_ai_embed_send_until'];
	}
	return skyphusion_ai_embed_clock() + skyphusion_ai_embed_run_seconds();
}

/**
 * The next entries of one post to delete from an index where its place is not
 * known.
 *
 * Each passage id is read, at most 20 in one request. Ids of another site are
 * never in the list. The list is empty until one entry that can be ours is
 * found. It has at most one delete group. A call reads at least once, and
 * stops when the list is full or the time is used. The position says where the
 * next call goes on, in the same account and index. In another one it starts
 * again. A read that fails is in the answer, and the position stays before it.
 *
 * @param int                  $post_id Post id.
 * @param int                  $count   Recorded passage count.
 * @param string               $account Account id.
 * @param string               $index   Index name.
 * @param string               $token   API token.
 * @param array<string, mixed> $seek    Position of an earlier call, or empty.
 * @param float                $until   Time on the clock at which to stop.
 * @return array{ids: array<int, string>, seek: array{key: string, next: int, found: bool}, done: bool, error: WP_Error|null}
 */
function skyphusion_ai_embed_ids_here( $post_id, $count, $account, $index, $token, $seek, $until ) {
	$ids   = skyphusion_ai_embed_passage_ids( $post_id, $count );
	$total = count( $ids );
	$key   = skyphusion_ai_embed_place_key( $account, $index );
	$same  = isset( $seek['key'], $seek['next'] ) && $seek['key'] === $key;
	$next  = $same ? max( 0, min( (int) $seek['next'], $total ) ) : 0;
	$found = $same && ! empty( $seek['found'] );
	$send  = array();
	$error = null;
	while ( $next < $total ) {
		$chunk = array_slice( $ids, $next, SKYPHUSION_AI_EMBED_READ_IDS );
		$held  = skyphusion_ai_embed_read_rows( $chunk, $account, $index, $token );
		if ( is_wp_error( $held ) ) {
			$error = $held;
			break;
		}
		foreach ( $chunk as $id ) {
			if ( isset( $held[ $id ] ) && skyphusion_ai_embed_row_is_theirs( $held[ $id ] ) ) {
				continue;
			}
			$found  = $found || isset( $held[ $id ] );
			$send[] = $id;
		}
		$next += count( $chunk );
		$full  = SKYPHUSION_AI_EMBED_DELETE_IDS < count( $send ) + SKYPHUSION_AI_EMBED_READ_IDS;
		if ( $full && ! $found ) {
			// Each of these was read and is not there, so none must be sent.
			$send = array();
			$full = false;
		}
		if ( $full || $until <= skyphusion_ai_embed_clock() ) {
			break;
		}
	}
	return array(
		'ids'   => $found ? $send : array(),
		'seek'  => array(
			'key'   => $key,
			'next'  => $next,
			'found' => $found,
		),
		'done'  => $next >= $total,
		'error' => $error,
	);
}

/**
 * Read the place of 0.9.1 records from the index in use now.
 *
 * One request reads at most 20 posts. Found: the place is written. Not
 * found: the unknown entry remembers this place, so it is not read here
 * again. An entry that is one of another site for certain is not found. When
 * the first passage is not found, the other recorded passages are read too.
 * Nothing is read from an index that is not proven to be ours. When the reads
 * of a post fail or its time is used, the unknown entry keeps the position.
 *
 * @param array<int, int> $post_ids Post ids.
 * @return true|WP_Error True, the error of the first failed read, or an error
 *                       when a post is not read to the end.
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
	if ( array() !== $unread && 'ours' !== skyphusion_ai_embed_index_proof( $account, $index, (string) $config['model'], $token ) ) {
		return new WP_Error( 'skyphusion_ai_embed', 'The index is not known to be the index of this site.' );
	}
	$until      = skyphusion_ai_embed_read_until();
	$unfinished = false;
	foreach ( array_chunk( $unread, 20 ) as $chunk ) {
		$ids   = array_map( 'skyphusion_ai_embed_vector_id', $chunk );
		$asked = skyphusion_ai_embed_now();
		$held  = skyphusion_ai_embed_read_rows( $ids, $account, $index, $token );
		if ( is_wp_error( $held ) ) {
			return $held;
		}
		foreach ( $chunk as $post_id ) {
			$places = skyphusion_ai_embed_places( $post_id );
			$before = $places;
			$at     = skyphusion_ai_embed_unknown_at( $places );
			if ( 0 > $at ) {
				continue;
			}
			$id    = skyphusion_ai_embed_vector_id( $post_id );
			$known = $places[ $at ];
			$found = isset( $held[ $id ] ) && ! skyphusion_ai_embed_row_is_theirs( $held[ $id ] );

			$seek = isset( $known['seek'] ) ? $known['seek'] : array();
			unset( $known['seek'], $places[ $at ]['seek'] );
			if ( ! $found && 1 < $known['count'] ) {
				do {
					$rest = skyphusion_ai_embed_ids_here( $post_id, $known['count'], $account, $index, $token, $seek, $until );
					$seek = $rest['seek'];
				} while ( ! $seek['found'] && ! $rest['done'] && null === $rest['error'] && $until > skyphusion_ai_embed_clock() );
				$found = $seek['found'];
				if ( ! $found && ! $rest['done'] ) {
					// A read that failed at the start leaves nothing to save.
					if ( 0 < $seek['next'] ) {
						$places[ $at ]['seek'] = $seek;
						skyphusion_ai_embed_places_save( $post_id, $places, $before );
					}
					if ( null !== $rest['error'] ) {
						return $rest['error'];
					}
					$unfinished = true;
					continue;
				}
				// The first passage is not ours, so the text is stored again.
				$known['hash'] = '';
			}
			if ( $found ) {
				unset( $places[ $at ] );
				$there = skyphusion_ai_embed_place_at( $places, $account, $index );
				if ( 0 > $there ) {
					$known['account'] = $account;
					$known['index']   = $index;
					$known['absent']  = array();
					$known['at']      = $asked;
					$places[]         = $known;
				} elseif ( $places[ $there ]['count'] < $known['count'] ) {
					// More passages than this place has on record. The next store drops them.
					$places[ $there ]['count'] = $known['count'];
					$places[ $there ]['hash']  = '';
				}
			} else {
				$places[ $at ]['absent'][] = $key;
			}
			skyphusion_ai_embed_places_save( $post_id, $places, $before );
		}
	}
	if ( $unfinished ) {
		return new WP_Error( 'skyphusion_ai_embed', 'Not each passage is read yet. The next try goes on.' );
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
