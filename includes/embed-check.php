<?php
/**
 * Compare the index with the records of this site after an index is made again.
 *
 * Cloudflare can accept an entry and not keep it when an index is made again
 * under a name that was used before. Some minutes after a pass, the check
 * compares the number of entries with the records. When there are fewer, it
 * asks for the entries by id, and a new pass stores the posts that are not
 * complete.
 *
 * The check runs in a cron event only. It does not run while a pass is active,
 * and not through a bridge, which has no time for its index.
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Seconds from a write, or from the end of a pass, to the check of it. */
const SKYPHUSION_AI_EMBED_CHECK_AGE = 600;

/** Reads by id in one event. */
const SKYPHUSION_AI_EMBED_CHECK_READS = 25;

/** Seconds between two events of one check. */
const SKYPHUSION_AI_EMBED_CHECK_PAUSE = 60;

/** Passes that the check can start for one account and index name, and the time in which they count. */
const SKYPHUSION_AI_EMBED_CHECK_ROUNDS = 2;
const SKYPHUSION_AI_EMBED_CHECK_WINDOW = 86400;

/**
 * Option that holds the check.
 *
 * @return string
 */
function skyphusion_ai_embed_check_name() {
	return 'skyphusion_ai_embed_check';
}

/**
 * The saved check of the index in use, with defaults filled in.
 *
 * The due key is the time of the next event, or zero with no check to do. The
 * after key is the last post id read. The missing key counts the posts of this
 * check that are not complete. The short key is that count when no more passes
 * are started. The young key is one when this check left out a write that was
 * too new. The extra key is one for the check that follows for such a write.
 * The rounds key has the passes for each account and index name.
 *
 * @return array{account: string, index: string, due: int, after: int, missing: int, short: int, young: int, extra: int, rounds: array<string, array{since: int, count: int}>}
 */
function skyphusion_ai_embed_check() {
	$stored = get_option( skyphusion_ai_embed_check_name(), array() );
	$stored = is_array( $stored ) ? $stored : array();
	$check  = array(
		'account' => skyphusion_ai_embed_account(),
		'index'   => (string) skyphusion_ai_embed_config()['index'],
	);
	$same   = '' !== $check['account'] && isset( $stored['account'], $stored['index'] ) && $check['account'] === $stored['account'] && $check['index'] === $stored['index'];
	foreach ( array( 'due', 'after', 'missing', 'short', 'young', 'extra', 'starting' ) as $key ) {
		$check[ $key ] = $same && isset( $stored[ $key ] ) ? max( 0, (int) $stored[ $key ] ) : 0;
	}
	$check['rounds'] = array();
	foreach ( isset( $stored['rounds'] ) && is_array( $stored['rounds'] ) ? $stored['rounds'] : array() as $name => $round ) {
		if ( isset( $round['since'], $round['count'] ) && (int) $round['since'] > time() - SKYPHUSION_AI_EMBED_CHECK_WINDOW ) {
			$check['rounds'][ $name ] = array(
				'since' => (int) $round['since'],
				'count' => (int) $round['count'],
			);
		}
	}
	return $check;
}

/**
 * Save the check.
 *
 * @param array<string, mixed> $check  Check.
 * @param array<string, mixed> $change Values to change.
 * @return array<string, mixed> The check with these changes.
 */
function skyphusion_ai_embed_check_save( $check, $change = array() ) {
	$check = array_merge( $check, $change );
	update_option( skyphusion_ai_embed_check_name(), $check, false );
	return $check;
}

/**
 * End the check. The passes of the last 24 hours stay on record.
 *
 * @return void
 */
function skyphusion_ai_embed_check_end() {
	$rounds = skyphusion_ai_embed_check()['rounds'];
	if ( array() === $rounds ) {
		delete_option( skyphusion_ai_embed_check_name() );
		return;
	}
	update_option( skyphusion_ai_embed_check_name(), array( 'rounds' => $rounds ), false );
}

/**
 * Plan a check of the index in use from the first post.
 *
 * @param array<string, mixed> $change Other values to change.
 * @return void
 */
function skyphusion_ai_embed_check_plan( $change = array() ) {
	$first = array(
		'due'      => time() + SKYPHUSION_AI_EMBED_CHECK_AGE,
		'after'    => 0,
		'missing'  => 0,
		'young'    => 0,
		'extra'    => 0,
		'starting' => 0,
	);
	skyphusion_ai_embed_check_save( skyphusion_ai_embed_check(), array_merge( $first, $change ) );
	skyphusion_ai_embed_check_ensure();
}

/**
 * Option that says that an update left one check to plan.
 *
 * @return string
 */
function skyphusion_ai_embed_update_check_name() {
	return 'skyphusion_ai_embed_update_check';
}

/**
 * Note, in the upgrade routine, that one check of the index in use is due.
 *
 * Version 0.9.3 saved the creation time of its index, so no check follows that
 * alone. Version 0.9.4 planned none for such an index, and a site that is on it
 * cannot say whether it came from 0.9.3, so an update from 0.9.4 notes one too.
 * No account can be read yet, so init plans the check.
 *
 * @param string $seen Version before the update, or an empty string.
 * @return void
 */
function skyphusion_ai_embed_update_check_due( $seen ) {
	if ( '' !== $seen && version_compare( $seen, '0.9.4', '>' ) ) {
		return;
	}
	// Once for each version, also when the version stamp cannot be written.
	$noted = (string) get_option( skyphusion_ai_embed_update_check_name(), '' );
	if ( SKYPHUSION_AI_VERSION !== explode( ' ', $noted )[0] ) {
		update_option( skyphusion_ai_embed_update_check_name(), SKYPHUSION_AI_VERSION, true );
	}
}

/**
 * Plan the check that an update noted. It asks Cloudflare nothing.
 *
 * None is planned with no index, with embeddings off or through the bridge. A
 * check that is planned, or that gave a number of posts, stays as it is.
 *
 * @return void
 */
function skyphusion_ai_embed_take_update_check() {
	if ( ! defined( 'SKYPHUSION_AI_VERSION' ) ) {
		return;
	}
	// The version, and after a try with nothing to read, the time of the next try.
	$noted = explode( ' after ', (string) get_option( skyphusion_ai_embed_update_check_name(), '' ) );
	if ( SKYPHUSION_AI_VERSION !== $noted[0] || ( isset( $noted[1] ) && time() < (int) $noted[1] ) || skyphusion_ai_embed_site_hold() ) {
		return;
	}
	$config = skyphusion_ai_embed_config();
	if ( ! empty( $config['created'] ) && skyphusion_ai_embed_on( $config ) && ! skyphusion_ai_cf_bridge_on() ) {
		// The check is kept for one account. With none to read, a request 5 minutes on tries again.
		if ( '' === skyphusion_ai_embed_account() || ! skyphusion_ai_embed_check_can() ) {
			update_option( skyphusion_ai_embed_update_check_name(), SKYPHUSION_AI_VERSION . ' after ' . ( time() + 300 ), true );
			return;
		}
		$check = skyphusion_ai_embed_check();
		if ( 0 === $check['due'] && 0 === $check['short'] ) {
			skyphusion_ai_embed_check_plan();
		}
	}
	update_option( skyphusion_ai_embed_update_check_name(), SKYPHUSION_AI_VERSION . ' done', true );
}

add_action( 'init', 'skyphusion_ai_embed_take_update_check', 21 );

/**
 * A pass has ended, so a check that is planned or that found posts starts from here.
 *
 * @return void
 */
function skyphusion_ai_embed_check_after_pass() {
	$check = skyphusion_ai_embed_check();
	if ( 0 < $check['due'] || 0 < $check['short'] ) {
		skyphusion_ai_embed_check_plan();
	}
}

/**
 * True when this site can ask Cloudflare about the index in use.
 *
 * A bridge has no time for its index, so nothing says that it was made again.
 *
 * @return bool
 */
function skyphusion_ai_embed_check_can() {
	$config = skyphusion_ai_embed_config();
	$token  = skyphusion_ai_embed_credentials()['token'];
	return ! empty( $config['created'] ) && skyphusion_ai_embed_on( $config ) && ! skyphusion_ai_cf_bridge_on() && '' !== $token && ! skyphusion_ai_bridge_token_is( $token );
}

/**
 * Queue the step event for a planned check. A pass queues its own events.
 *
 * @return void
 */
function skyphusion_ai_embed_check_ensure() {
	if ( skyphusion_ai_embed_site_hold() ) {
		return;
	}
	$due = skyphusion_ai_embed_check()['due'];
	if ( 0 < $due && empty( skyphusion_ai_embed_cursor()['active'] ) && skyphusion_ai_embed_check_can() ) {
		skyphusion_ai_embed_schedule_at( max( $due, time() + SKYPHUSION_AI_EMBED_CHECK_PAUSE ) );
	}
}

/**
 * True when the check may ask Cloudflare now.
 *
 * @return bool
 */
function skyphusion_ai_embed_check_is_due() {
	$due = skyphusion_ai_embed_check()['due'];
	return 0 < $due && time() >= $due && empty( skyphusion_ai_embed_cursor()['active'] );
}

/**
 * Do one part of the check when it is due.
 *
 * @return string Empty when there was nothing to do, wait when Cloudflare gave
 *                no clear answer, more when posts are left to read, done when
 *                the index is complete, later when one more check follows for a
 *                new write, again when a new pass was started, and short when
 *                posts are not complete and no pass was started.
 */
function skyphusion_ai_embed_check_run() {
	if ( skyphusion_ai_embed_site_hold() ) {
		return '';
	}
	if ( ! skyphusion_ai_embed_check_is_due() || ! skyphusion_ai_embed_check_can() ) {
		return '';
	}
	// A step cannot start while the check reads.
	$held = skyphusion_ai_embed_lock_take();
	if ( '' === $held ) {
		return '';
	}
	try {
		return skyphusion_ai_embed_check_part( skyphusion_ai_embed_credentials()['token'] );
	} finally {
		skyphusion_ai_embed_lock_release( $held );
	}
}

/**
 * The part itself. The caller holds the step lock.
 *
 * @param string $token API token.
 * @return string See skyphusion_ai_embed_check_run().
 */
function skyphusion_ai_embed_check_part( $token ) {
	$config = skyphusion_ai_embed_config();
	$index  = (string) $config['index'];
	$proof  = skyphusion_ai_embed_index_proof( skyphusion_ai_embed_account(), $index, (string) $config['model'], $token, true );
	// The proof plans a new check when the index was made again. A pass can have started too.
	if ( ! skyphusion_ai_embed_check_is_due() ) {
		return '';
	}
	if ( 'foreign' === $proof || 'gone' === $proof ) {
		skyphusion_ai_embed_check_end();
		return '';
	}
	$check = skyphusion_ai_embed_check();
	$later = array( 'due' => time() + SKYPHUSION_AI_EMBED_CHECK_AGE );
	$count = 'ours' === $proof ? skyphusion_ai_embed_store_count( $config ) : null;
	if ( null === $count ) {
		skyphusion_ai_embed_check_save( $check, $later );
		return 'wait';
	}
	// A round is on record and the request ended before its run was saved. This
	// comes before the count compare, which no longer sees the posts to store.
	if ( 0 < $check['starting'] ) {
		return skyphusion_ai_embed_check_start( $check, $later );
	}
	if ( 0 === $check['after'] ) {
		$recorded = skyphusion_ai_embed_check_recorded( $check );
		if ( null === $recorded ) {
			skyphusion_ai_embed_check_save( $check, $later );
			return 'wait';
		}
		if ( $count >= $recorded ) {
			skyphusion_ai_embed_check_end();
			return 'done';
		}
	}
	$name  = $check['account'] . '|' . $index;
	$round = $check['rounds'][ $name ] ?? array(
		'since' => time(),
		'count' => 0,
	);
	$again = SKYPHUSION_AI_EMBED_CHECK_ROUNDS > $round['count'];
	$state = skyphusion_ai_embed_check_walk( $check, $token, $count, $again );
	if ( 'end' !== $state ) {
		$pause = 'more' === $state ? SKYPHUSION_AI_EMBED_CHECK_PAUSE : SKYPHUSION_AI_EMBED_CHECK_AGE;
		skyphusion_ai_embed_check_save( $check, array( 'due' => time() + $pause ) );
		return $state;
	}
	// The settings can change while Cloudflare answers.
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( skyphusion_ai_embed_option_name(), 'options' );
	}
	if ( (string) skyphusion_ai_embed_config()['index'] !== $index || ! skyphusion_ai_embed_check_can() ) {
		return '';
	}
	if ( 0 === $check['missing'] ) {
		// Only one check follows, so a site with many saves does not read its index without an end.
		if ( 0 < $check['young'] && 0 === $check['extra'] ) {
			$next = array(
				'extra' => 1,
				'short' => 0,
			);
			skyphusion_ai_embed_check_plan( $next );
			return 'later';
		}
		skyphusion_ai_embed_check_end();
		return 'done';
	}
	if ( ! $again ) {
		$stop = array(
			'due'     => 0,
			'after'   => 0,
			'missing' => 0,
			'short'   => $check['missing'],
		);
		skyphusion_ai_embed_check_save( $check, $stop );
		return 'short';
	}
	// The round and a mark are saved before the pass, so a request that ends here
	// does not count one more, and the next event starts the counted pass.
	++$round['count'];
	$check['rounds'][ $name ] = $round;
	$check['starting']        = 1;
	return skyphusion_ai_embed_check_start( $check, $later );
}

/**
 * Start the pass of a round that is on record, then clear its mark.
 *
 * @param array<string, mixed> $check Check, with the mark set.
 * @param array<string, int>   $later When the check is due again.
 * @return string again.
 */
function skyphusion_ai_embed_check_start( $check, $later ) {
	$check = skyphusion_ai_embed_check_save( $check, $later );
	skyphusion_ai_embed_schedule( 'step' );
	skyphusion_ai_embed_cursor_start();
	skyphusion_ai_embed_check_save( $check, array( 'starting' => 0 ) );
	return 'again';
}

/**
 * The place record of a post for the index of a check, when its text is stored there.
 *
 * @param int                  $post_id Post id.
 * @param array<string, mixed> $check   Check.
 * @return array<string, mixed>|null
 */
function skyphusion_ai_embed_check_place( $post_id, $check ) {
	$places = skyphusion_ai_embed_places( $post_id );
	$at     = skyphusion_ai_embed_place_at( $places, $check['account'], $check['index'] );
	return 0 <= $at && '' !== $places[ $at ]['hash'] ? $places[ $at ] : null;
}

/**
 * The number of entries that the index has by the records of this site.
 *
 * @param array<string, mixed> $check Check.
 * @return int|null Null when the records cannot be read.
 */
function skyphusion_ai_embed_check_recorded( $check ) {
	$after = 0;
	$count = 0;
	do {
		$ids = skyphusion_ai_embed_hashed_ids( $after );
		if ( null === $ids ) {
			return null;
		}
		foreach ( $ids as $post_id ) {
			$after  = $post_id;
			$place  = skyphusion_ai_embed_check_place( $post_id, $check );
			$count += null === $place ? 0 : max( 1, (int) $place['count'] );
		}
		skyphusion_ai_embed_forget_batch();
	} while ( array() !== $ids );
	return $count;
}

/**
 * An id that the index lists now. Each read asks for it too.
 *
 * A reply without it is not complete, so it says nothing about the other ids.
 *
 * @param array<string, mixed> $check Check.
 * @param string               $token API token.
 * @param int                  $count Number of entries that the index has.
 * @return string|null Empty for an index with no entries. Null when there is no clear answer.
 */
function skyphusion_ai_embed_check_witness( $check, $token, $count ) {
	$url  = skyphusion_ai_vectorize_url( $check['account'], $check['index'], 'list?count=' . SKYPHUSION_AI_EMBED_LIST_IDS );
	$list = skyphusion_ai_vectorize_request( 'GET', $url, $token, '', 'application/json' );
	if ( is_wp_error( $list ) || ! isset( $list['result']['vectors'] ) || ! is_array( $list['result']['vectors'] ) ) {
		return null;
	}
	$ids = array_values( array_filter( array_column( $list['result']['vectors'], 'id' ), 'is_string' ) );
	if ( array() !== $ids ) {
		return $ids[0];
	}
	return 0 === $count ? '' : null;
}

/**
 * Read the entries of the posts after the saved position.
 *
 * A write that is less than ten minutes old is not judged, and the check notes
 * that it left one out when the position is past that post. A saved time that is
 * more than five minutes in the future comes from a clock that was set back, and
 * is judged as an old one. The position is
 * saved after each read. A post that needs more reads than one event has is
 * read to its end, so each event moves the position.
 *
 * @param array<string, mixed> $check Check. The position, the count and the young key change here.
 * @param string               $token API token.
 * @param int                  $count Number of entries that the index has.
 * @param bool                 $again True to let the next pass store a post that is not complete.
 * @return string end, more, or wait for a read with no clear answer.
 */
function skyphusion_ai_embed_check_walk( &$check, $token, $count, $again ) {
	$witness = skyphusion_ai_embed_check_witness( $check, $token, $count );
	if ( null === $witness ) {
		return 'wait';
	}
	$start = $check['after'];
	$until = skyphusion_ai_embed_now( SKYPHUSION_AI_EMBED_CHECK_AGE );
	$ahead = skyphusion_ai_embed_now( -SKYPHUSION_AI_EMBED_CLOCK_AHEAD );
	$reads = 0;
	while ( true ) {
		$posts = skyphusion_ai_embed_hashed_ids( $check['after'] );
		if ( null === $posts ) {
			return 'wait';
		}
		if ( array() === $posts ) {
			return 'end';
		}
		$entries = array();
		$written = array();
		// The first post of this page with a write that is too new.
		$fresh = 0;
		foreach ( $posts as $post_id ) {
			$place = skyphusion_ai_embed_check_place( $post_id, $check );
			if ( null === $place ) {
				continue;
			}
			if ( $place['at'] >= $until && $place['at'] <= $ahead ) {
				$fresh = 0 === $fresh ? $post_id : $fresh;
				continue;
			}
			$written[ $post_id ] = $place['at'];
			foreach ( skyphusion_ai_embed_passage_ids( $post_id, $place['count'] ) as $id ) {
				$entries[] = array( $post_id, $id );
			}
		}
		$groups = array_chunk( $entries, SKYPHUSION_AI_EMBED_READ_IDS - 1 );
		$lost   = array();
		foreach ( $groups as $at => $group ) {
			if ( SKYPHUSION_AI_EMBED_CHECK_READS <= $reads && $start < $check['after'] ) {
				return 'more';
			}
			++$reads;
			$ids  = array_column( $group, 1 );
			$ask  = array_values( array_unique( array_filter( array_merge( $ids, array( $witness ) ), 'strlen' ) ) );
			$held = skyphusion_ai_embed_read_entries( $ask, $check['account'], $check['index'], $token );
			if ( is_wp_error( $held ) || ( '' !== $witness && ! isset( $held[ $witness ] ) ) ) {
				return 'wait';
			}
			foreach ( $group as $entry ) {
				if ( ! isset( $held[ $entry[1] ] ) ) {
					$lost[ $entry[0] ] = true;
				}
			}
			// The last post of this group can go on in the next one.
			$next  = $groups[ $at + 1 ][0][0] ?? 0;
			$ready = array_diff( array_unique( array_column( $group, 0 ) ), array( $next ) );
			if ( array() === $ready ) {
				continue;
			}
			$found             = array_intersect( $ready, array_keys( $lost ) );
			$check['after']    = max( $ready );
			$check['missing'] += count( $found );
			if ( 0 < $fresh && $fresh <= $check['after'] ) {
				$check['young'] = 1;
			}
			// This is saved first. A post that a request does not reach is found by the next check.
			skyphusion_ai_embed_check_save( $check );
			foreach ( $again ? $found : array() as $post_id ) {
				skyphusion_ai_embed_unhash( $post_id, $check['account'], $check['index'], $written[ $post_id ] );
			}
		}
		$check['after'] = max( $posts );
		if ( 0 < $fresh ) {
			$check['young'] = 1;
		}
		skyphusion_ai_embed_forget_batch();
	}
}

/**
 * Text for posts that are not complete after the last pass of the check.
 *
 * @param int $count Number of posts.
 * @return string
 */
function skyphusion_ai_embed_check_text( $count ) {
	/* translators: %d is a number of posts. */
	return sprintf( __( 'Cloudflare did not keep the entries of some posts: %d. Delete the index, save an index name that was never used, then run again.', 'skyphusion-ai' ), $count );
}

/**
 * Say on the settings screen what the check does or found.
 *
 * @return void
 */
function skyphusion_ai_embed_render_check() {
	$check = skyphusion_ai_embed_check();
	if ( 0 < $check['short'] ) {
		echo '<p class="notice notice-warning inline skyphusion-ai-embed-check">' . esc_html( skyphusion_ai_embed_check_text( $check['short'] ) ) . '</p>';
	} elseif ( 0 < $check['due'] ) {
		echo '<p class="skyphusion-ai-embed-check">' . esc_html__( 'The index was made or accepted a short time ago. Some minutes after a run, the plugin checks that Cloudflare kept the entries.', 'skyphusion-ai' ) . '</p>';
	}
}

/**
 * Print the check for the status command.
 *
 * @return void
 */
function skyphusion_ai_embed_check_cli() {
	$check = skyphusion_ai_embed_check();
	if ( 0 < $check['due'] ) {
		WP_CLI::log( 'embed_check=waiting' );
	}
	if ( 0 < $check['short'] ) {
		WP_CLI::log( 'embed_missing=' . (string) $check['short'] );
		WP_CLI::log( skyphusion_ai_embed_check_text( $check['short'] ) );
	}
}
