<?php
/**
 * Embed the selection in small steps.
 *
 * One request used to embed every chosen post. On a large store that
 * does not fit in one request, and loading every post costs memory. A
 * step now embeds at most one batch. A cursor, the last post id done,
 * is saved after each post. The next step starts after it. A step that
 * stops part-way loses at most the post it was on. Each post saves its
 * own hash right after its own upsert.
 *
 * The admin button, WP-CLI, the REST route, and the cron event call the
 * same step.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Seconds from one removal event to the next. */
const SKYPHUSION_AI_EMBED_REMOVAL_WAIT = 300;

/**
 * Seconds that the lock of a removal run lives. The server can end a run and
 * leave the lock, so it is shorter than the wait for the next removal event.
 * It is above the seconds of a run whose requests each take the full timeout,
 * for a post of one model call.
 */
const SKYPHUSION_AI_EMBED_REMOVAL_LOCK_SECONDS = 240;

/** Seconds that the run command waits for a new index, and how many times in one run. */
const SKYPHUSION_AI_EMBED_WAIT_SECONDS = 20;
const SKYPHUSION_AI_EMBED_WAITS        = 6;

/**
 * Option that holds the cursor.
 *
 * @return string
 */
function skyphusion_ai_embed_cursor_name() {
	return 'skyphusion_ai_embed_cursor';
}

/**
 * Cron hook for the next step.
 *
 * @return string
 */
function skyphusion_ai_embed_step_hook() {
	return 'skyphusion_ai_embed_step_event';
}

/**
 * Cron hook for the next try of waiting removals. It has its own timer, so a
 * waiting removal does not delay the next step of a run.
 *
 * @return string
 */
function skyphusion_ai_embed_removal_hook() {
	return 'skyphusion_ai_embed_removal_event';
}

/**
 * Option that holds the lock of a removal run.
 *
 * @return string
 */
function skyphusion_ai_embed_removal_lock_name() {
	return 'skyphusion_ai_embed_removal_lock';
}

/**
 * Posts in one step when nothing else is saved.
 *
 * @return int
 */
function skyphusion_ai_embed_batch_default() {
	return 25;
}

/**
 * Batch size from one to two hundred.
 *
 * @param mixed $value Raw size.
 * @return int
 */
function skyphusion_ai_embed_batch_size( $value ) {
	if ( ! is_numeric( $value ) ) {
		return skyphusion_ai_embed_batch_default();
	}
	$size = (int) $value;
	if ( 1 > $size ) {
		return skyphusion_ai_embed_batch_default();
	}
	if ( 200 < $size ) {
		return 200;
	}
	return $size;
}

/**
 * Saved cursor, with defaults filled in.
 *
 * The after key is the last post id done. The active key is 1 while a pass runs.
 *
 * @return array{after: int, batch: int, active: int, seen: int, embedded: int, state: string}
 */
function skyphusion_ai_embed_cursor() {
	$stored = array();
	if ( function_exists( 'get_option' ) ) {
		$stored = get_option( skyphusion_ai_embed_cursor_name(), array() );
	}
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	$state = 'idle';
	if ( isset( $stored['state'] ) && in_array( (string) $stored['state'], array( 'idle', 'running', 'done', 'limit', 'blocked', 'failed' ), true ) ) {
		$state = (string) $stored['state'];
	}
	return array(
		'after'    => isset( $stored['after'] ) ? max( 0, (int) $stored['after'] ) : 0,
		'batch'    => skyphusion_ai_embed_batch_size( isset( $stored['batch'] ) ? $stored['batch'] : null ),
		'active'   => empty( $stored['active'] ) ? 0 : 1,
		'seen'     => isset( $stored['seen'] ) ? max( 0, (int) $stored['seen'] ) : 0,
		'embedded' => isset( $stored['embedded'] ) ? max( 0, (int) $stored['embedded'] ) : 0,
		'failed'   => isset( $stored['failed'] ) ? max( 0, (int) $stored['failed'] ) : 0,
		'state'    => $state,
		'reason'   => isset( $stored['reason'] ) && in_array( $stored['reason'], array( 'name_taken', 'name_busy' ), true ) ? $stored['reason'] : '',
	);
}

/**
 * Save the cursor.
 *
 * @param array<string, mixed> $cursor Cursor.
 * @return void
 */
function skyphusion_ai_embed_cursor_save( $cursor ) {
	if ( function_exists( 'update_option' ) ) {
		update_option( skyphusion_ai_embed_cursor_name(), $cursor, false );
	}
}

/**
 * Start a new pass from the first post.
 *
 * @param int $batch Batch size, or zero to keep the saved size.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_cursor_start( $batch = 0 ) {
	$cursor             = skyphusion_ai_embed_cursor();
	$cursor['after']    = 0;
	$cursor['active']   = 1;
	$cursor['seen']     = 0;
	$cursor['embedded'] = 0;
	$cursor['failed']   = 0;
	$cursor['state']    = 'running';
	$cursor['reason']   = '';
	if ( 0 < (int) $batch ) {
		$cursor['batch'] = skyphusion_ai_embed_batch_size( $batch );
	}
	skyphusion_ai_embed_cursor_save( $cursor );
	return $cursor;
}

/**
 * Post ids a run considers, lowest first.
 *
 * Ids only, so a large store stays cheap. A test may set
 * skyphusion_ai_embed_posts.
 *
 * @return array<int, int>
 */
function skyphusion_ai_embed_ids() {
	$ids = array();
	if ( isset( $GLOBALS['skyphusion_ai_embed_posts'] ) && is_array( $GLOBALS['skyphusion_ai_embed_posts'] ) ) {
		foreach ( $GLOBALS['skyphusion_ai_embed_posts'] as $post ) {
			if ( is_array( $post ) && isset( $post['ID'] ) && 0 < (int) $post['ID'] ) {
				$ids[] = (int) $post['ID'];
			}
		}
	} elseif ( function_exists( 'get_posts' ) ) {
		$args = skyphusion_ai_embed_query_args( skyphusion_ai_embed_config() );
		if ( array() === $args['post_type'] ) {
			return array();
		}
		$args['fields']        = 'ids';
		$args['orderby']       = 'ID';
		$args['order']         = 'ASC';
		$args['no_found_rows'] = true;
		$found                 = get_posts( $args );
		if ( is_array( $found ) ) {
			foreach ( $found as $id ) {
				if ( 0 < (int) $id ) {
					$ids[] = (int) $id;
				}
			}
		}
	}
	$ids = array_values( array_unique( $ids ) );
	sort( $ids );
	return $ids;
}

/**
 * Load the posts for one step, keyed by id.
 *
 * @param array<int, int> $ids Post ids.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_embed_load_page( $ids ) {
	$rows = array();
	if ( array() === $ids ) {
		return $rows;
	}
	if ( isset( $GLOBALS['skyphusion_ai_embed_posts'] ) && is_array( $GLOBALS['skyphusion_ai_embed_posts'] ) ) {
		foreach ( $GLOBALS['skyphusion_ai_embed_posts'] as $post ) {
			if ( is_array( $post ) && isset( $post['ID'] ) && in_array( (int) $post['ID'], $ids, true ) ) {
				$rows[ (int) $post['ID'] ] = $post;
			}
		}
		return $rows;
	}
	if ( ! function_exists( 'get_posts' ) ) {
		return $rows;
	}
	$args                = skyphusion_ai_embed_query_args( skyphusion_ai_embed_config() );
	$args['post__in']    = $ids;
	$args['orderby']     = 'post__in';
	$args['numberposts'] = count( $ids );
	$found               = get_posts( $args );
	if ( ! is_array( $found ) ) {
		return $rows;
	}
	foreach ( $found as $post ) {
		if ( is_object( $post ) ) {
			$post = get_object_vars( $post );
		}
		if ( is_array( $post ) && isset( $post['ID'] ) ) {
			$rows[ (int) $post['ID'] ] = $post;
		}
	}
	return $rows;
}

/**
 * Option that holds the step lock.
 *
 * @return string
 */
function skyphusion_ai_embed_lock_name() {
	return 'skyphusion_ai_embed_step_lock';
}

/**
 * Seconds a step may hold the lock before another step may take it.
 *
 * A step that ends normally or throws releases the lock. This limit covers a
 * request that is killed.
 *
 * @return int
 */
function skyphusion_ai_embed_lock_ttl() {
	return 900;
}

/**
 * The database object, or null when WordPress has none.
 *
 * The lock is one row in the options table, written with plain SQL. The
 * function add_option is not atomic: it reads the row first and then runs an
 * upsert, so two steps that start together can both think they added it.
 *
 * @return object|null
 */
function skyphusion_ai_embed_lock_db() {
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) && isset( $wpdb->options ) ) {
		return $wpdb;
	}
	return null;
}

/**
 * The stored lock value, or an empty string when no row exists.
 *
 * The value is a random token, a colon, and the expiry time.
 *
 * @param string $name Lock option, or empty for the step lock.
 * @return string
 */
function skyphusion_ai_embed_lock_row( $name = '' ) {
	$db = skyphusion_ai_embed_lock_db();
	if ( null === $db ) {
		return '';
	}
	// A direct read on purpose: the lock must not come from the object cache.
	$value = $db->get_var( $db->prepare( "SELECT option_value FROM {$db->options} WHERE option_name = %s", '' === $name ? skyphusion_ai_embed_lock_name() : $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return is_string( $value ) ? $value : '';
}

/**
 * Expiry time inside a stored lock value.
 *
 * @param string $value Stored value.
 * @return int
 */
function skyphusion_ai_embed_lock_expiry( $value ) {
	$at = strrpos( $value, ':' );
	if ( false === $at ) {
		return 0;
	}
	return (int) substr( $value, $at + 1 );
}

/**
 * True while a step holds an unexpired lock.
 *
 * @return bool
 */
function skyphusion_ai_embed_step_locked() {
	$value = skyphusion_ai_embed_lock_row();
	return '' !== $value && skyphusion_ai_embed_lock_expiry( $value ) > time();
}

/**
 * Take the step lock. An expired lock is replaced.
 *
 * INSERT IGNORE adds the row only when none exists, in one statement, so one
 * caller gets 1 row affected and any other gets 0. An expired row is removed
 * with a delete that names the exact value read, so a caller that lost the race
 * cannot remove the winner's fresh lock.
 *
 * @param string $name Lock option, or empty for the step lock.
 * @return string The value this caller holds, or an empty string when it is busy.
 */
function skyphusion_ai_embed_lock_take( $name = '' ) {
	$name = '' === $name ? skyphusion_ai_embed_lock_name() : $name;
	$db   = skyphusion_ai_embed_lock_db();
	if ( null === $db ) {
		// No database object means a harness, never a live site. There is nothing to lock on.
		return 'unlocked';
	}
	$lives = skyphusion_ai_embed_removal_lock_name() === $name ? SKYPHUSION_AI_EMBED_REMOVAL_LOCK_SECONDS : skyphusion_ai_embed_lock_ttl();
	$value = bin2hex( random_bytes( 8 ) ) . ':' . (string) ( time() + $lives );
	if ( 1 === skyphusion_ai_embed_lock_insert( $db, $value, $name ) ) {
		return $value;
	}
	$row = skyphusion_ai_embed_lock_row( $name );
	if ( '' === $row || skyphusion_ai_embed_lock_expiry( $row ) > time() ) {
		return '';
	}
	if ( 1 === skyphusion_ai_embed_lock_delete( $db, $row, $name ) && 1 === skyphusion_ai_embed_lock_insert( $db, $value, $name ) ) {
		return $value;
	}
	return '';
}

/**
 * Insert the lock row if none exists.
 *
 * @param object $db    Database object.
 * @param string $value Lock value.
 * @param string $name  Lock option.
 * @return int Rows added, 1 or 0.
 */
function skyphusion_ai_embed_lock_insert( $db, $value, $name ) {
	return (int) $db->query( $db->prepare( "INSERT IGNORE INTO {$db->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/**
 * Delete the lock row only while it still holds this exact value.
 *
 * @param object $db    Database object.
 * @param string $value Lock value the caller holds or read.
 * @param string $name  Lock option.
 * @return int Rows deleted, 1 or 0.
 */
function skyphusion_ai_embed_lock_delete( $db, $value, $name ) {
	return (int) $db->query( $db->prepare( "DELETE FROM {$db->options} WHERE option_name = %s AND option_value = %s", $name, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/**
 * Release the step lock, but only the one this caller took.
 *
 * A step that ran past the expiry finds another step's lock here and leaves it.
 *
 * @param string $held Value returned by skyphusion_ai_embed_lock_take().
 * @param string $name Lock option, or empty for the step lock.
 * @return void
 */
function skyphusion_ai_embed_lock_release( $held = '', $name = '' ) {
	$db = skyphusion_ai_embed_lock_db();
	if ( null === $db || '' === $held || 'unlocked' === $held ) {
		return;
	}
	skyphusion_ai_embed_lock_delete( $db, $held, '' === $name ? skyphusion_ai_embed_lock_name() : $name );
}

/**
 * Answer for a step that found the lock held.
 *
 * @param int $batch Batch size in use.
 * @param int $after Cursor position.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_busy_result( $batch, $after ) {
	return array(
		'state'     => 'busy',
		'processed' => 0,
		'embedded'  => 0,
		'after'     => (int) $after,
		'remaining' => 0,
		'batch'     => (int) $batch,
		'message'   => 'A step is already running. This one did nothing.',
	);
}

/**
 * Embed at most one batch of posts after the cursor.
 *
 * The cursor moves after each post. A post the model cannot store is
 * marked failed and the step moves on; retry sends it again. The daily
 * embeddings limit stops the step on that post, and the next step
 * starts there. An index that was just made and does not take a write yet
 * does the same, with the state wait.
 *
 * @param int           $batch Batch size, or zero for the saved size.
 * @param callable|null $sync  Stores one post. Tests pass a stand-in.
 * @return array<string, mixed> The step result. State busy means another step holds the lock and this one did nothing.
 */
function skyphusion_ai_embed_step( $batch = 0, $sync = null ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_step();
	}
	$held = skyphusion_ai_embed_lock_take();
	if ( '' === $held ) {
		$cursor = skyphusion_ai_embed_cursor();
		$size   = 0 < (int) $batch ? skyphusion_ai_embed_batch_size( $batch ) : (int) $cursor['batch'];
		return skyphusion_ai_embed_busy_result( $size, (int) $cursor['after'] );
	}
	try {
		return skyphusion_ai_embed_step_locked_run( $batch, $sync );
	} finally {
		skyphusion_ai_embed_lock_release( $held );
	}
}

/**
 * The step itself. The caller holds the lock.
 *
 * @param int           $batch Batch size, or zero for the saved size.
 * @param callable|null $sync  Stores one post. Tests pass a stand-in.
 * @return array{state: string, processed: int, embedded: int, after: int, remaining: int, batch: int}
 */
function skyphusion_ai_embed_step_locked_run( $batch, $sync ) {
	if ( null === $sync ) {
		$sync = 'skyphusion_ai_embed_sync_post';
	}
	$ready = skyphusion_ai_embed_ensure( skyphusion_ai_embed_config() );
	// Read after the check, because an index that was made again starts the pass again.
	$cursor = skyphusion_ai_embed_cursor();
	$size   = 0 < (int) $batch ? skyphusion_ai_embed_batch_size( $batch ) : (int) $cursor['batch'];
	$result = array(
		'state'     => 'blocked',
		'processed' => 0,
		'embedded'  => 0,
		'after'     => (int) $cursor['after'],
		'remaining' => 0,
		'batch'     => $size,
	);

	$cursor['reason'] = isset( $ready['reason'] ) ? $ready['reason'] : '';
	if ( 'wait' === $ready['state'] ) {
		return skyphusion_ai_embed_step_wait( $cursor, $result, skyphusion_ai_embed_ids() );
	}
	$credentials = skyphusion_ai_embed_credentials();
	if ( 'ready' !== $ready['state'] || '' === $credentials['account_id'] || '' === $credentials['token'] ) {
		$cursor['state'] = 'blocked';
		skyphusion_ai_embed_cursor_save( $cursor );
		// A post that is not public must leave also when nothing can be stored.
		if ( '' !== $credentials['account_id'] && '' !== $credentials['token'] ) {
			skyphusion_ai_embed_remove_some_hidden( skyphusion_ai_embed_config(), $credentials );
		}
		return $result;
	}
	$ids   = skyphusion_ai_embed_ids();
	$todo  = skyphusion_ai_embed_next_ids( $ids, (int) $cursor['after'], $size );
	$posts = skyphusion_ai_embed_load_page( $todo );
	// Records from 0.9.1 get their place from one read for each 20 posts. A
	// failed read writes nothing, and the store of that post reads again.
	skyphusion_ai_embed_resolve( $todo );
	foreach ( $todo as $id ) {
		if ( isset( $posts[ $id ] ) ) {
			$done  = call_user_func( $sync, $posts[ $id ] );
			$state = is_array( $done ) && isset( $done['state'] ) ? (string) $done['state'] : '';
			if ( 'limit' === $state ) {
				$cursor['state'] = 'limit';
				skyphusion_ai_embed_cursor_save( $cursor );
				$result['state']     = 'limit';
				$result['after']     = (int) $cursor['after'];
				$result['remaining'] = skyphusion_ai_embed_left( $ids, (int) $cursor['after'] );
				return $result;
			}
			// A new index is not ready. The cursor stays, so the next step tries this post again.
			if ( ! empty( $done['wait'] ) ) {
				return skyphusion_ai_embed_step_wait( $cursor, $result, $ids );
			}
			if ( 'embedded' === $state ) {
				++$result['embedded'];
				++$cursor['embedded'];
			} elseif ( 'blocked' === $state && empty( $done['held'] ) ) {
				++$cursor['failed'];
			}
		}
		++$result['processed'];
		++$cursor['seen'];
		$cursor['after']  = $id;
		$cursor['active'] = 1;
		$cursor['state']  = 'running';
		skyphusion_ai_embed_cursor_save( $cursor );
	}
	$result['after']     = (int) $cursor['after'];
	$result['remaining'] = skyphusion_ai_embed_left( $ids, (int) $cursor['after'] );
	if ( 0 === $result['remaining'] ) {
		$cursor['after']  = 0;
		$cursor['active'] = 0;
		// A pass with a post that could not be stored or removed did not do its work.
		$result['state'] = 0 < $cursor['failed'] ? 'failed' : 'done';
		$cursor['state'] = $result['state'];
		skyphusion_ai_embed_cursor_save( $cursor );
		if ( 'done' === $result['state'] ) {
			skyphusion_ai_embed_schema_settle();
		}
		skyphusion_ai_embed_check_after_pass();
		return $result;
	}
	$result['state'] = 'step';
	return $result;
}

/**
 * End a step that waits for a new index. The next step tries the same post.
 *
 * @param array<string, mixed> $cursor Cursor.
 * @param array<string, mixed> $result Result so far.
 * @param array<int, int>      $ids    Sorted ids.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_step_wait( $cursor, $result, $ids ) {
	$cursor['active'] = 1;
	$cursor['state']  = 'running';
	skyphusion_ai_embed_cursor_save( $cursor );
	$result['state']     = 'wait';
	$result['after']     = (int) $cursor['after'];
	$result['remaining'] = skyphusion_ai_embed_left( $ids, (int) $cursor['after'] );
	return $result;
}

/**
 * The next ids after the cursor, at most one batch.
 *
 * The step and the batch walk both pick their posts here.
 *
 * @param array<int, int> $ids   Sorted ids.
 * @param int             $after Last id done.
 * @param int             $size  Batch size.
 * @return array<int, int>
 */
function skyphusion_ai_embed_next_ids( $ids, $after, $size ) {
	$todo = array();
	foreach ( $ids as $id ) {
		if ( $id > $after ) {
			$todo[] = $id;
			if ( count( $todo ) >= $size ) {
				break;
			}
		}
	}
	return $todo;
}

/**
 * Give the selection to a job one batch at a time.
 *
 * Status, estimate, retry, reconcile, move and the related refresh use
 * this. It reads the same ids and pages as the step, so no job loads
 * every post at once. The cursor lives only in this request. It does
 * not change the saved run cursor, so a job cannot move a run that is
 * in progress. After each batch the runtime object cache is cleared
 * when the cache can do that, so the posts of earlier batches do not
 * stay in memory.
 *
 * A job over another set of posts, such as the link box, passes its
 * own ids and page loader as the source. The cursor, the batch size and
 * the cache clearing stay the same.
 *
 * @param callable                                  $job    Gets one batch of posts in id order. Return false to stop.
 * @param int                                       $batch  Batch size, or zero for the saved size.
 * @param array{ids: callable, load: callable}|null $source Sorted ids, and a loader that returns rows keyed by id. Null for the embed selection.
 * @return array{batches: int, posts: int, stopped: bool}
 */
function skyphusion_ai_embed_each_batch( $job, $batch = 0, $source = null ) {
	$ids_of  = 'skyphusion_ai_embed_ids';
	$load_of = 'skyphusion_ai_embed_load_page';
	if ( is_array( $source ) && isset( $source['ids'], $source['load'] ) && is_callable( $source['ids'] ) && is_callable( $source['load'] ) ) {
		$ids_of  = $source['ids'];
		$load_of = $source['load'];
	}
	$size  = 0 < (int) $batch ? skyphusion_ai_embed_batch_size( $batch ) : (int) skyphusion_ai_embed_cursor()['batch'];
	$ids   = call_user_func( $ids_of );
	$after = 0;
	$walk  = array(
		'batches' => 0,
		'posts'   => 0,
		'stopped' => false,
	);
	while ( true ) {
		$todo = skyphusion_ai_embed_next_ids( $ids, $after, $size );
		if ( array() === $todo ) {
			break;
		}
		$after = (int) $todo[ count( $todo ) - 1 ];
		$page  = call_user_func( $load_of, $todo );
		$rows  = array();
		foreach ( $todo as $id ) {
			if ( isset( $page[ $id ] ) ) {
				$rows[] = $page[ $id ];
			}
		}
		unset( $page );
		++$walk['batches'];
		$walk['posts'] += count( $rows );
		$more           = call_user_func( $job, $rows );
		unset( $rows );
		skyphusion_ai_embed_forget_batch();
		if ( false === $more ) {
			$walk['stopped'] = true;
			break;
		}
	}
	return $walk;
}

/**
 * Drop the posts of the last batch from the runtime object cache.
 *
 * Only when the cache says it can clear its runtime part. A persistent
 * cache keeps what it stores.
 *
 * @return void
 */
function skyphusion_ai_embed_forget_batch() {
	if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
		wp_cache_flush_runtime();
	}
}

/**
 * Ids still after the cursor.
 *
 * @param array<int, int> $ids   Sorted ids.
 * @param int             $after Last id done.
 * @return int
 */
function skyphusion_ai_embed_left( $ids, $after ) {
	$left = 0;
	foreach ( $ids as $id ) {
		if ( $id > $after ) {
			++$left;
		}
	}
	return $left;
}

/**
 * Wait some seconds. Only a WP-CLI command calls this. A test may set
 * skyphusion_ai_embed_pause.
 *
 * @param int $seconds Seconds.
 * @return void
 */
function skyphusion_ai_embed_pause( $seconds ) {
	if ( isset( $GLOBALS['skyphusion_ai_embed_pause'] ) && is_callable( $GLOBALS['skyphusion_ai_embed_pause'] ) ) {
		call_user_func( $GLOBALS['skyphusion_ai_embed_pause'], $seconds );
		return;
	}
	sleep( $seconds );
}

/**
 * Queue the next step while a pass runs.
 *
 * A pass stopped by the daily limit waits an hour. Otherwise the next
 * step runs in about a minute, also when another step held the lock or
 * when a new index was not ready.
 *
 * @param string $state State of the step that just ran.
 * @return void
 */
function skyphusion_ai_embed_schedule( $state ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return;
	}
	if ( ! in_array( $state, array( 'step', 'wait', 'limit', 'busy', 'removal' ), true ) ) {
		return;
	}
	$waits = array(
		'limit'   => 3600,
		'removal' => SKYPHUSION_AI_EMBED_REMOVAL_WAIT,
	);
	$wait  = isset( $waits[ $state ] ) ? $waits[ $state ] : 60;
	skyphusion_ai_embed_schedule_at( time() + $wait, 'removal' === $state ? skyphusion_ai_embed_removal_hook() : '' );
}

/**
 * Queue an event for this time. An event of the same hook that comes earlier stays.
 *
 * There is one step event and one removal event. A later one is replaced, so a
 * check that is planned does not delay a pass.
 *
 * @param int    $when Time.
 * @param string $hook Hook, or empty for the step hook.
 * @return void
 */
function skyphusion_ai_embed_schedule_at( $when, $hook = '' ) {
	$hook = '' === $hook ? skyphusion_ai_embed_step_hook() : $hook;
	if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' ) ) {
		return;
	}
	$next = wp_next_scheduled( $hook );
	if ( $next && $next <= $when ) {
		return;
	}
	if ( $next && function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( $hook );
	}
	wp_schedule_single_event( $when, $hook );
}

/**
 * Cron callback. One step, then queue the next.
 *
 * A pass stops while embeddings are off. Kept removals are tried first,
 * also with no pass. With no pass, a check that is due comes next.
 *
 * @return void
 */
function skyphusion_ai_embed_on_step_event() {
	if ( skyphusion_ai_embed_site_hold() ) {
		return;
	}
	skyphusion_ai_embed_retry_removals();
	skyphusion_ai_embed_removal_ensure();
	$cursor = skyphusion_ai_embed_cursor();
	if ( empty( $cursor['active'] ) ) {
		skyphusion_ai_embed_check_run();
		skyphusion_ai_embed_check_ensure();
		return;
	}
	if ( ! skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		return;
	}
	$result = skyphusion_ai_embed_step();
	skyphusion_ai_embed_schedule( $result['state'] );
}

/**
 * Cron callback for waiting removals. WordPress takes the event out before this
 * runs, so the next one is queued first, and a run that the server ends still has
 * one. It is taken out again when no removal can be sent.
 *
 * @return void
 */
function skyphusion_ai_embed_on_removal_event() {
	if ( skyphusion_ai_embed_site_hold() ) {
		return;
	}
	skyphusion_ai_embed_schedule( 'removal' );
	skyphusion_ai_embed_retry_removals();
	if ( array() === skyphusion_ai_embed_removals_due() && function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( skyphusion_ai_embed_removal_hook() );
		// Another request can write a removal, and queue its event, before the
		// clear. It saves its row first, so a second read finds it.
		if ( array() !== skyphusion_ai_embed_removals_due() ) {
			skyphusion_ai_embed_schedule( 'removal' );
		}
	}
}

/**
 * Resume the pass, or start one, then run one step.
 *
 * The admin button and the REST route use this.
 *
 * @param int $batch Batch size, or zero for the saved size.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_step_now( $batch = 0 ) {
	if ( skyphusion_ai_embed_site_hold() ) {
		return skyphusion_ai_embed_hold_step();
	}
	skyphusion_ai_embed_retry_removals();
	$cursor = skyphusion_ai_embed_cursor();
	if ( empty( $cursor['active'] ) ) {
		skyphusion_ai_embed_cursor_start( $batch );
	}
	$result = skyphusion_ai_embed_step( $batch );
	skyphusion_ai_embed_schedule( $result['state'] );
	return $result;
}

/**
 * Register the step route. Only an admin can call it.
 *
 * POST /wp-json/skyphusion-ai/v1/embed/step runs one step and returns
 * where it stopped. A site with no WP-CLI can call it in a loop until
 * the state is done.
 *
 * @return void
 */
function skyphusion_ai_embed_register_rest() {
	if ( ! function_exists( 'register_rest_route' ) ) {
		return;
	}
	register_rest_route(
		'skyphusion-ai/v1',
		'/embed/step',
		array(
			'methods'             => 'POST',
			'callback'            => 'skyphusion_ai_embed_rest_step',
			'permission_callback' => 'skyphusion_ai_embed_admin_allowed',
		)
	);
}

/**
 * REST callback for one step.
 *
 * @param mixed $request REST request.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_rest_step( $request ) {
	$batch = 0;
	if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
		$batch = (int) $request->get_param( 'batch' );
	}
	return skyphusion_ai_embed_step_now( $batch );
}

add_action( 'rest_api_init', 'skyphusion_ai_embed_register_rest' );
add_action( skyphusion_ai_embed_step_hook(), 'skyphusion_ai_embed_on_step_event' );
add_action( skyphusion_ai_embed_removal_hook(), 'skyphusion_ai_embed_on_removal_event' );

/**
 * Transient that carries the busy notice to the next screen load of one admin.
 *
 * @return string
 */
function skyphusion_ai_embed_busy_key() {
	$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	return 'skyphusion_ai_embed_busy_' . (string) $user;
}

/**
 * Remember that this admin pressed Run while a step held the lock.
 *
 * @return void
 */
function skyphusion_ai_embed_busy_flag() {
	if ( function_exists( 'set_transient' ) ) {
		set_transient( skyphusion_ai_embed_busy_key(), 1, 120 );
	}
}

/**
 * Why the index name is refused now.
 *
 * @return string name_taken, name_busy or empty.
 */
function skyphusion_ai_embed_name_refused() {
	$cursor = skyphusion_ai_embed_cursor();
	return 'blocked' === $cursor['state'] ? $cursor['reason'] : '';
}

/**
 * Transient that carries the refused name notice to the next screen load of one admin.
 *
 * @return string
 */
function skyphusion_ai_embed_refused_key() {
	$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	return 'skyphusion_ai_embed_refused_' . (string) $user;
}

/**
 * Remember that a button of this admin started a run that the index name stopped.
 *
 * @param array<string, mixed> $result Result of the step.
 * @return void
 */
function skyphusion_ai_embed_refused_flag( $result ) {
	if ( 'blocked' === ( $result['state'] ?? '' ) && '' !== skyphusion_ai_embed_name_refused() && function_exists( 'set_transient' ) ) {
		set_transient( skyphusion_ai_embed_refused_key(), 1, 120 );
	}
}

/**
 * Say at the top of the screen that the run was refused, with a link to the field.
 *
 * @return void
 */
function skyphusion_ai_embed_print_refused_notice() {
	if ( ! skyphusion_ai_embed_admin_allowed() || ! function_exists( 'get_transient' ) || ! get_transient( skyphusion_ai_embed_refused_key() ) ) {
		return;
	}
	if ( function_exists( 'delete_transient' ) ) {
		delete_transient( skyphusion_ai_embed_refused_key() );
	}
	$reason = skyphusion_ai_embed_name_refused();
	if ( '' === $reason ) {
		return;
	}
	$field = admin_url( 'options-general.php?page=cloudflare-ai-search#skyphusion-ai-embed-index' );
	echo '<div class="notice notice-warning"><p>' . esc_html__( 'The run was refused.', 'skyphusion-ai' ) . ' ' . esc_html( skyphusion_ai_embed_name_text( $reason ) ) . ' ';
	echo '<a href="' . esc_url( $field ) . '">' . esc_html__( 'Go to Index name', 'skyphusion-ai' ) . '</a></p></div>';
}
add_action( 'admin_notices', 'skyphusion_ai_embed_print_refused_notice' );

/**
 * Say how far the current pass is.
 *
 * @return void
 */
function skyphusion_ai_embed_render_progress() {
	if ( ! function_exists( 'esc_html' ) ) {
		return;
	}
	if ( function_exists( 'get_transient' ) && get_transient( skyphusion_ai_embed_busy_key() ) ) {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( skyphusion_ai_embed_busy_key() );
		}
		echo '<p class="notice notice-warning inline">' . esc_html__( 'An embedding step is already running. Your press of Run did nothing. Wait for it to finish.', 'skyphusion-ai' ) . '</p>';
	} elseif ( skyphusion_ai_embed_step_locked() ) {
		echo '<p>' . esc_html__( 'An embedding step is already running.', 'skyphusion-ai' ) . '</p>';
	}
	$cursor = skyphusion_ai_embed_cursor();
	if ( 'failed' === $cursor['state'] ) {
		/* translators: %d is a number of posts. */
		$sentence = __( 'The last run did not finish its work. Posts that failed: %d. Check the Cloudflare account ID, the API token and the index name, then press Run.', 'skyphusion-ai' );
		echo '<p class="notice notice-warning inline">' . esc_html( sprintf( $sentence, (int) $cursor['failed'] ) ) . '</p>';
		return;
	}
	// A store outside a run can find this too.
	if ( 'blocked' === $cursor['state'] && '' !== $cursor['reason'] ) {
		echo '<p class="notice notice-warning inline">' . esc_html( skyphusion_ai_embed_name_text( $cursor['reason'] ) ) . '</p>';
		return;
	}
	if ( empty( $cursor['active'] ) ) {
		return;
	}
	if ( 'blocked' === $cursor['state'] ) {
		echo '<p>' . esc_html__( 'The run is blocked. Check the Cloudflare account ID, the API token and the embeddings model, then press Run to resume it.', 'skyphusion-ai' ) . '</p>';
		return;
	}
	if ( 'limit' === $cursor['state'] ) {
		echo '<p>' . esc_html__( 'The run stopped at the daily embeddings limit. It starts again later.', 'skyphusion-ai' ) . '</p>';
		return;
	}
	/* translators: 1: number of posts done, 2: posts in one step. */
	$sentence = __( 'A run is in progress. %1$d posts are done. Each step does %2$d posts. The next step runs in the background.', 'skyphusion-ai' );
	echo '<p>' . esc_html( sprintf( $sentence, (int) $cursor['seen'], (int) $cursor['batch'] ) ) . '</p>';
}
