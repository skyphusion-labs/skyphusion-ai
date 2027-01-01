<?php
/**
 * The hold: a site whose address is not the confirmed one changes nothing at Cloudflare.
 *
 * A copy of a site has the credentials, the index name, the index records and
 * the Worker record of the original. While the address of this site is not the
 * address that was confirmed for its records, the plugin sends no request that
 * changes an index or a Worker. A person then gives one of two answers: the
 * address changed, or this is a copy.
 *
 * The hold is worked out from saved data on each request. It is not saved.
 *
 * @package Skyphusion_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Seconds in which one request trusts its last read of the saved values. */
const SKYPHUSION_AI_EMBED_HOLD_READ_SECONDS = 10;

/** Seconds that one request uses to clear the records of a copy. */
const SKYPHUSION_AI_EMBED_COPY_SECONDS = 15;

/** Rows that one query of the copy answer clears. */
const SKYPHUSION_AI_EMBED_COPY_ROWS = 500;

/** Post records that are read, from each end, to find the first confirmed address. */
const SKYPHUSION_AI_EMBED_HOLD_SAMPLE = 50;

/**
 * Option with the confirmed key: the site address that the saved records belong to.
 *
 * It has three writers: the first value and the two answers.
 *
 * @return string
 */
function skyphusion_ai_embed_confirmed_name() {
	return 'skyphusion_ai_embed_confirmed_site';
}

/**
 * Option that exists while the records of a copy are being cleared.
 *
 * @return string
 */
function skyphusion_ai_embed_copy_name() {
	return 'skyphusion_ai_embed_copy_clearing';
}

/**
 * Option with the address before an "address changed" answer.
 *
 * @return string
 */
function skyphusion_ai_embed_moved_name() {
	return 'skyphusion_ai_embed_moved_from';
}

/**
 * Option with the hashes of the index names that a copy took from its original.
 *
 * @return string
 */
function skyphusion_ai_embed_copied_name() {
	return 'skyphusion_ai_embed_copied_indexes';
}

/**
 * Id of the site in use. A network has one confirmed key for each site.
 *
 * @return int
 */
function skyphusion_ai_embed_hold_blog() {
	return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
}

/**
 * Run a read query, and tell a failure from an empty answer.
 *
 * @param string $sql Prepared query.
 * @return array<int, object>|null Null when the database did not answer.
 */
function skyphusion_ai_embed_hold_query( $sql ) {
	global $wpdb;
	$wpdb->last_error = '';
	$rows             = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The callers prepare the query. A cached value cannot show that a read failed.
	return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : null;
}

/**
 * Read options from the database, not from a cache.
 *
 * The option siteurl is on each site. An answer without it is a failed read.
 *
 * @param array<int, string> $names Option names.
 * @return array<string, mixed>|null The options that exist, or null when the read failed.
 */
function skyphusion_ai_embed_hold_options( $names ) {
	global $wpdb;
	if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
		return null;
	}
	$names[] = 'siteurl';
	$marks   = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
	$rows    = skyphusion_ai_embed_hold_query( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({$marks})", $names ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The marks are only %s.
	if ( null === $rows ) {
		return null;
	}
	$found = array();
	foreach ( $rows as $row ) {
		$found[ (string) $row->option_name ] = maybe_unserialize( $row->option_value );
	}
	if ( ! array_key_exists( 'siteurl', $found ) ) {
		return null;
	}
	unset( $found['siteurl'] );
	return $found;
}

/**
 * The confirmed key and the clearing marker, as they are saved.
 *
 * The answer is kept for this request and this site, for a few seconds, so a
 * long command sees an answer that another request gave.
 *
 * @param bool $forget True to drop what this request kept.
 * @return array{key: string, clearing: bool}|null Null when a value cannot be read.
 */
function skyphusion_ai_embed_hold_saved( $forget = false ) {
	$blog = skyphusion_ai_embed_hold_blog();
	if ( $forget ) {
		unset( $GLOBALS['skyphusion_ai_embed_hold_kept'][ $blog ] );
		return null;
	}
	if ( isset( $GLOBALS['skyphusion_ai_embed_hold_kept'][ $blog ] ) && time() < $GLOBALS['skyphusion_ai_embed_hold_kept'][ $blog ]['until'] ) {
		return $GLOBALS['skyphusion_ai_embed_hold_kept'][ $blog ]['saved'];
	}
	$key    = skyphusion_ai_embed_confirmed_name();
	$marker = skyphusion_ai_embed_copy_name();
	$read   = skyphusion_ai_embed_hold_options( array( $key, $marker ) );
	if ( null !== $read && ! isset( $read[ $key ] ) && ! array_key_exists( $marker, $read ) ) {
		$first = skyphusion_ai_embed_hold_first();
		if ( null === $first ) {
			return null;
		}
		if ( '' !== $first ) {
			add_option( $key, $first, '', false );
			$read = skyphusion_ai_embed_hold_options( array( $key, $marker ) );
			// A value that was not saved is not known.
			if ( ! isset( $read[ $key ] ) ) {
				return null;
			}
		}
	}
	if ( null === $read ) {
		return null;
	}
	$saved = array(
		'key'      => isset( $read[ $key ] ) && is_string( $read[ $key ] ) ? $read[ $key ] : '',
		'clearing' => array_key_exists( $marker, $read ),
	);
	$GLOBALS['skyphusion_ai_embed_hold_kept'][ $blog ] = array(
		'until' => time() + SKYPHUSION_AI_EMBED_HOLD_READ_SECONDS,
		'saved' => $saved,
	);
	return $saved;
}

/**
 * The first confirmed key, from saved data only. No request is sent.
 *
 * A record of another address wins, so a copy or a moved site starts in a
 * hold. The address of now is the first value only when no record is against it.
 *
 * @return string|null Null when a read failed. Empty when the address cannot be read.
 */
function skyphusion_ai_embed_hold_first() {
	global $wpdb;
	$now  = skyphusion_ai_embed_site_key();
	$site = 'skyphusion_ai_embed_site';
	$work = skyphusion_ai_worker_option_name();
	$read = skyphusion_ai_embed_hold_options( array( $site, $work ) );
	if ( null === $read ) {
		return null;
	}
	$seen = array();
	if ( isset( $read[ $site ] ) && is_string( $read[ $site ] ) ) {
		$seen[] = $read[ $site ];
	}
	if ( isset( $read[ $work ]['site_key'] ) && is_string( $read[ $work ]['site_key'] ) ) {
		$seen[] = $read[ $work ]['site_key'];
	}
	foreach ( array( 'ASC', 'DESC' ) as $order ) {
		$rows = skyphusion_ai_embed_hold_query( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id {$order} LIMIT %d", skyphusion_ai_embed_places_key(), SKYPHUSION_AI_EMBED_HOLD_SAMPLE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The order is one of two fixed words.
		if ( null === $rows ) {
			return null;
		}
		foreach ( $rows as $row ) {
			$places = maybe_unserialize( $row->meta_value );
			foreach ( is_array( $places ) ? $places : array() as $place ) {
				if ( isset( $place['site'] ) && is_string( $place['site'] ) ) {
					$seen[] = $place['site'];
				}
			}
		}
	}
	foreach ( $seen as $key ) {
		if ( '' !== $key && $key !== $now ) {
			return $key;
		}
	}
	return $now;
}

/**
 * Why this site is on hold.
 *
 * @return string Empty with no hold, or one of: unread, clearing, no_address, address.
 */
function skyphusion_ai_embed_hold_reason() {
	$saved = skyphusion_ai_embed_hold_saved();
	$now   = skyphusion_ai_embed_site_key();
	if ( null === $saved ) {
		return 'unread';
	}
	if ( $saved['clearing'] ) {
		return 'clearing';
	}
	if ( '' === $now ) {
		return 'no_address';
	}
	return $saved['key'] === $now ? '' : 'address';
}

/**
 * True while this site must not change an index or a Worker.
 *
 * @return bool
 */
function skyphusion_ai_embed_site_hold() {
	return '' !== skyphusion_ai_embed_hold_reason();
}

/**
 * The one error of a call that the hold stopped. The code is in no list that
 * means unreached, missing, not ready or removed.
 *
 * @return WP_Error
 */
function skyphusion_ai_embed_hold_error() {
	return new WP_Error( 'skyphusion_ai_embed_site_hold', skyphusion_ai_embed_hold_text() );
}

/**
 * True when the hold stops this Vectorize request. A read passes.
 *
 * @param string $method HTTP method.
 * @param string $url    Address of the request.
 * @return bool
 */
function skyphusion_ai_embed_hold_stops( $method, $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 'GET' === $method || ( 'POST' === $method && 1 === preg_match( '#/(query|get_by_ids)\z#', $path ) ) ) {
		return false;
	}
	return skyphusion_ai_embed_site_hold();
}

/**
 * True when the hold stops this call of the host. A model call and a read pass.
 *
 * @param string $name    Op name.
 * @param mixed  $payload Op body.
 * @return bool
 */
function skyphusion_ai_embed_hold_stops_op( $name, $payload ) {
	$op = is_array( $payload ) && isset( $payload['op'] ) ? $payload['op'] : '';
	if ( 'vectorize' !== $name || in_array( $op, array( 'query', 'getByIds' ), true ) ) {
		return false;
	}
	return skyphusion_ai_embed_site_hold();
}

/**
 * A saved post under a hold. A post that must leave the index waits as a
 * removal. No request is sent, and no record of a stored post changes.
 *
 * @param int  $post_id  Post id.
 * @param bool $included True when the settings store this post.
 * @return array{state: string, held: bool}
 */
function skyphusion_ai_embed_hold_sync( $post_id, $included ) {
	if ( ! $included && skyphusion_ai_embed_may_be_held( $post_id ) ) {
		skyphusion_ai_embed_removal_pending( $post_id, skyphusion_ai_embed_part_count( $post_id ) );
	}
	return array(
		'state' => 'blocked',
		'held'  => true,
	);
}

/**
 * The result of a job that the hold stopped, with the state hold.
 *
 * @param array<string, mixed> $counts The counts of this job.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_hold_state( $counts ) {
	return array_merge( array( 'state' => 'hold' ), $counts );
}

/**
 * The result of a step that the hold stopped.
 *
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_hold_step() {
	return array(
		'state'     => 'hold',
		'processed' => 0,
		'embedded'  => 0,
		'after'     => (int) skyphusion_ai_embed_cursor()['after'],
		'remaining' => 0,
		'batch'     => 0,
		'message'   => skyphusion_ai_embed_hold_text(),
	);
}

/**
 * Stop a button of the settings screen while this site is on hold.
 *
 * @return bool True when the button must do nothing.
 */
function skyphusion_ai_embed_hold_refused() {
	if ( ! skyphusion_ai_embed_site_hold() ) {
		return false;
	}
	skyphusion_ai_embed_notice( skyphusion_ai_embed_hold_text() );
	skyphusion_ai_embed_redirect();
	return true;
}

/**
 * One sentence for a person whose action did nothing.
 *
 * @return string
 */
function skyphusion_ai_embed_hold_text() {
	return __( 'Skyphusion AI is on hold on this site, because the site address is not the confirmed one. Nothing was changed. Answer the question on the Skyphusion AI settings screen, or use wp skyphusion-ai embed site.', 'skyphusion-ai' );
}

/**
 * A site key that is safe to print, or fixed words.
 *
 * @param string|null $key Site key.
 * @return string
 */
function skyphusion_ai_embed_hold_shown( $key ) {
	$key = (string) $key;
	if ( 255 >= strlen( $key ) && 1 === preg_match( '#\A[a-z0-9._\-\[\]:]+(/[a-z0-9._~%/\-]*)?\z#', $key ) ) {
		return $key;
	}
	return __( 'not readable', 'skyphusion-ai' );
}

/**
 * The confirmed address and the address of now, as they are printed.
 *
 * @return array{saved: string, now: string}
 */
function skyphusion_ai_embed_hold_keys() {
	$saved = skyphusion_ai_embed_hold_saved();
	return array(
		'saved' => skyphusion_ai_embed_hold_shown( null === $saved ? '' : $saved['key'] ),
		'now'   => skyphusion_ai_embed_hold_shown( skyphusion_ai_embed_site_key() ),
	);
}

/**
 * Text for the number of posts that wait to be removed.
 *
 * @return string
 */
function skyphusion_ai_embed_hold_waiting_text() {
	$pending = skyphusion_ai_embed_pending_removals();
	if ( null === $pending ) {
		$first = __( 'The number of index entries that wait to be removed cannot be read.', 'skyphusion-ai' );
	} else {
		/* translators: %d: number of waiting removals. */
		$first = sprintf( __( 'Index entries that wait to be removed: %d.', 'skyphusion-ai' ), count( $pending ) );
	}
	return $first . ' ' . __( 'A post that you hide or delete stays in the answers of the old index until you answer.', 'skyphusion-ai' );
}

/**
 * What the "address changed" answer does. It is next to that answer on each surface.
 *
 * @return string
 */
function skyphusion_ai_embed_hold_moved_text() {
	return __( 'Choose this only if the old address is no longer a separate live site. If the old address is still live, this site is a copy, and this answer lets this site delete and replace index entries of the old site and replace its Worker.', 'skyphusion-ai' );
}

/**
 * What the "copy" answer does.
 *
 * @return string
 */
function skyphusion_ai_embed_hold_copy_text() {
	return __( 'This site forgets the index records and the Worker record that it took from the original, and gets a new index name. Nothing at Cloudflare changes. Then this site makes its own index when you create it.', 'skyphusion-ai' );
}

/**
 * Text for the owner of a copy on a host that sends the Cloudflare calls itself.
 *
 * @return string
 */
function skyphusion_ai_embed_hold_bridge_text() {
	return __( 'Your host sends the Cloudflare calls for this site, so the plugin cannot separate a copy from its original. If this site is a copy, do not say that the address changed. Ask your host to give the copy its own index.', 'skyphusion-ai' );
}

/**
 * True when the host sends the Cloudflare calls. The copy answer cannot work there.
 *
 * @return bool
 */
function skyphusion_ai_embed_hold_bridge() {
	return function_exists( 'skyphusion_ai_cf_bridge_on' ) && skyphusion_ai_cf_bridge_on();
}

/**
 * The state of the hold in short sentences, for a notice, Site Health and WP-CLI.
 *
 * @param string $reason Reason of the hold.
 * @return array<int, string>
 */
function skyphusion_ai_embed_hold_lines( $reason ) {
	$keys  = skyphusion_ai_embed_hold_keys();
	$lines = array();
	if ( 'unread' === $reason ) {
		$lines[] = __( 'Skyphusion AI is on hold. It could not read the confirmed address of this site from the database. It changes nothing at Cloudflare until it can read it.', 'skyphusion-ai' );
	} elseif ( 'clearing' === $reason ) {
		$lines[] = __( 'Skyphusion AI is on hold. You said that this site is a copy, and the records of the original are not all cleared. Give the same answer again to continue.', 'skyphusion-ai' );
	} elseif ( 'no_address' === $reason ) {
		$lines[] = __( 'Skyphusion AI is on hold. It cannot read the Site Address of this site. Correct it in Settings, General.', 'skyphusion-ai' );
	} else {
		$lines[] = __( 'Skyphusion AI is on hold. This site has another address than the one its records belong to. It changes nothing at Cloudflare until you say if the address changed or if this site is a copy.', 'skyphusion-ai' );
	}
	/* translators: 1: the confirmed site address, 2: the site address of now. */
	$lines[] = sprintf( __( 'Confirmed address: %1$s. Address now: %2$s.', 'skyphusion-ai' ), $keys['saved'], $keys['now'] );
	$lines[] = skyphusion_ai_embed_hold_waiting_text();
	$lines[] = __( 'If this is the real site and a hidden post must leave the answers now, turn off the assistant and AI search, or remove the Worker in the Cloudflare dashboard.', 'skyphusion-ai' );
	$lines[] = __( 'If you delete this plugin during the hold, the Worker is not removed.', 'skyphusion-ai' );
	return $lines;
}

/**
 * Check an answer before it changes anything.
 *
 * @param string $answer moved or copy.
 * @param string $saved  Confirmed address that the person saw.
 * @param string $now    Address of now that the person saw.
 * @return true|WP_Error
 */
function skyphusion_ai_embed_hold_check( $answer, $saved, $now ) {
	skyphusion_ai_embed_hold_saved( true );
	$reason = skyphusion_ai_embed_hold_reason();
	$keys   = skyphusion_ai_embed_hold_keys();
	if ( 'moved' !== $answer && 'copy' !== $answer ) {
		return new WP_Error( 'skyphusion_ai_embed_hold_no_answer', __( 'Select one of the two answers. Nothing was changed.', 'skyphusion-ai' ) );
	}
	if ( 'unread' === $reason ) {
		return new WP_Error( 'skyphusion_ai_embed_hold_unread', __( 'The saved address could not be read. Nothing was changed. Try again.', 'skyphusion-ai' ) );
	}
	if ( $keys['saved'] !== $saved || $keys['now'] !== $now ) {
		return new WP_Error( 'skyphusion_ai_embed_hold_stale', __( 'An address changed after you opened this question. Nothing was changed. Read the two addresses and answer again.', 'skyphusion-ai' ) );
	}
	if ( '' === skyphusion_ai_embed_site_key() ) {
		return new WP_Error( 'skyphusion_ai_embed_hold_no_address', __( 'The Site Address of this site cannot be read. Nothing was changed. Correct it in Settings, General, and answer again.', 'skyphusion-ai' ) );
	}
	if ( 'copy' === $answer && skyphusion_ai_embed_hold_bridge() ) {
		return new WP_Error( 'skyphusion_ai_embed_hold_host', skyphusion_ai_embed_hold_bridge_text() );
	}
	if ( 'moved' === $answer && 'clearing' === $reason ) {
		return new WP_Error( 'skyphusion_ai_embed_hold_clearing', __( 'The records of the original are partly cleared. Nothing was changed. Say again that this site is a copy to continue.', 'skyphusion-ai' ) );
	}
	if ( '' === $reason && ( 'moved' === $answer || '' === (string) get_option( skyphusion_ai_embed_moved_name(), '' ) ) ) {
		return new WP_Error( 'skyphusion_ai_embed_hold_none', __( 'This site is not on hold. Nothing was changed.', 'skyphusion-ai' ) );
	}
	return true;
}

/**
 * Answer the question of the hold.
 *
 * The answer is checked before the locks, so a wrong one takes none. It is
 * checked again under the last lock, on the state that it will change.
 *
 * @param string $answer moved or copy.
 * @param string $saved  Confirmed address that the person saw.
 * @param string $now    Address of now that the person saw.
 * @return array{state: string}|WP_Error State moved, copied, or more (the same answer must be given again).
 */
function skyphusion_ai_embed_hold_answer( $answer, $saved, $now ) {
	$checked = skyphusion_ai_embed_hold_check( $answer, $saved, $now );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$busy    = new WP_Error( 'skyphusion_ai_embed_hold_busy', __( 'Another task of Skyphusion AI holds a lock. Nothing was changed. Try again. A request that ended early can leave its lock for up to 15 minutes.', 'skyphusion-ai' ) );
	$removal = skyphusion_ai_embed_removal_lock_name();
	$step    = skyphusion_ai_embed_lock_take();
	if ( '' === $step ) {
		return $busy;
	}
	register_shutdown_function( 'skyphusion_ai_embed_lock_release', $step );
	try {
		$held = skyphusion_ai_embed_lock_take( $removal );
		if ( '' === $held ) {
			return $busy;
		}
		register_shutdown_function( 'skyphusion_ai_embed_lock_release', $held, $removal );
		try {
			if ( 'moved' === $answer ) {
				$checked = skyphusion_ai_embed_hold_check( $answer, $saved, $now );
				return is_wp_error( $checked ) ? $checked : skyphusion_ai_embed_hold_moved();
			}
			if ( ! skyphusion_ai_worker_lock() ) {
				return $busy;
			}
			// A fatal error skips the finally block, so the end of the request releases too.
			$GLOBALS['skyphusion_ai_embed_hold_worker_lock'] = true;
			register_shutdown_function( 'skyphusion_ai_embed_hold_worker_release' );
			try {
				$checked = skyphusion_ai_embed_hold_check( $answer, $saved, $now );
				return is_wp_error( $checked ) ? $checked : skyphusion_ai_embed_hold_copy();
			} finally {
				skyphusion_ai_embed_hold_worker_release();
			}
		} finally {
			skyphusion_ai_embed_lock_release( $held, $removal );
		}
	} finally {
		skyphusion_ai_embed_lock_release( $step );
	}
}

/**
 * Release the Worker lock that this request took for an answer. Once only, so
 * a later holder of the lock keeps it.
 *
 * @return void
 */
function skyphusion_ai_embed_hold_worker_release() {
	if ( empty( $GLOBALS['skyphusion_ai_embed_hold_worker_lock'] ) ) {
		return;
	}
	unset( $GLOBALS['skyphusion_ai_embed_hold_worker_lock'] );
	WP_Upgrader::release_lock( 'skyphusion_ai_worker_deploy' );
}

/**
 * Save the address of now as the confirmed key, and read it back.
 *
 * @return bool
 */
function skyphusion_ai_embed_hold_confirm() {
	update_option( skyphusion_ai_embed_confirmed_name(), skyphusion_ai_embed_site_key(), false );
	$read = skyphusion_ai_embed_hold_options( array( skyphusion_ai_embed_confirmed_name() ) );
	skyphusion_ai_embed_hold_saved( true );
	return is_array( $read ) && ( $read[ skyphusion_ai_embed_confirmed_name() ] ?? '' ) === skyphusion_ai_embed_site_key();
}

/**
 * The single options that show that this site can have something at Cloudflare.
 *
 * These are the copied options, without the three that a site with nothing
 * there also writes, plus the install id and the note of a copy.
 *
 * @return array<int, string>
 */
function skyphusion_ai_embed_hold_record_options() {
	$other = array( 'skyphusion_ai_embed_update_check', 'skyphusion_ai_embed_count', 'skyphusion_ai_embed_estimate' );
	return array_merge(
		array_values( array_diff( skyphusion_ai_embed_copy_options(), $other ) ),
		array( 'skyphusion_ai_embed_install', skyphusion_ai_embed_copied_name() )
	);
}

/**
 * True only when each record is read from the database and each one is empty.
 *
 * @return bool False also when a read failed.
 */
function skyphusion_ai_embed_hold_nothing_kept() {
	global $wpdb;
	$config = skyphusion_ai_embed_option_name();
	$names  = skyphusion_ai_embed_hold_record_options();
	$read   = skyphusion_ai_embed_hold_options( array_merge( $names, array( $config ) ) );
	if ( null === $read ) {
		return false;
	}
	foreach ( $names as $name ) {
		// A row that cannot be unserialized reads as false, and it holds.
		if ( array_key_exists( $name, $read ) && '' !== $read[ $name ] && array() !== $read[ $name ] ) {
			return false;
		}
	}
	if ( array_key_exists( $config, $read ) ) {
		$saved = $read[ $config ];
		if ( ! is_array( $saved ) || ! empty( $saved['created'] ) || ! empty( $saved['account'] ) || ! empty( $saved['account_seen'] ) ) {
			return false;
		}
	}
	$meta = skyphusion_ai_embed_hold_query( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s, %s) LIMIT %d", array_merge( skyphusion_ai_embed_copy_meta(), array( 1 ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Five keys and one limit.
	if ( array() !== $meta ) {
		return false;
	}
	$rows = skyphusion_ai_embed_hold_query( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s LIMIT %d", array_merge( skyphusion_ai_embed_copy_prefixes(), array( 1 ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Three patterns and one limit.
	return array() === $rows;
}

/**
 * A site with no index, no Worker and no record of them confirms a changed
 * address itself. Nothing is sent.
 *
 * The callers run for a person who can manage the plugin, or on WP-CLI. A
 * visitor request does not come here. With the bridge of a host, the host
 * has the records, so this site cannot know that nothing is there. While
 * WP_HOME follows the request, the address of now comes from this request and
 * not from a person, so the question stays (issues 536 and 544). It also stays
 * when the saved Site Address cannot be read.
 *
 * @return void
 */
function skyphusion_ai_embed_hold_self_confirm() {
	if ( skyphusion_ai_embed_hold_bridge() || 'address' !== skyphusion_ai_embed_hold_reason() ) {
		return;
	}
	// Another request can have given an answer since the value was kept.
	skyphusion_ai_embed_hold_saved( true );
	if ( 'address' !== skyphusion_ai_embed_hold_reason() || '' !== skyphusion_ai_embed_hold_home_check() || ! skyphusion_ai_embed_hold_nothing_kept() ) {
		return;
	}
	// A value that is not read back leaves the hold.
	skyphusion_ai_embed_hold_confirm();
}

/**
 * The error of an answer that the database did not keep.
 *
 * @return WP_Error
 */
function skyphusion_ai_embed_hold_unsaved() {
	return new WP_Error( 'skyphusion_ai_embed_hold_unsaved', __( 'The database did not keep the answer. This site stays on hold. Try again.', 'skyphusion-ai' ) );
}

/**
 * The address changed. The records stay, and the waiting work starts again.
 *
 * @return array{state: string}|WP_Error
 */
function skyphusion_ai_embed_hold_moved() {
	$before = skyphusion_ai_embed_hold_saved();
	if ( null === $before ) {
		return skyphusion_ai_embed_hold_unsaved();
	}
	update_option( skyphusion_ai_embed_moved_name(), '' === $before['key'] ? '-' : $before['key'], false );
	if ( ! skyphusion_ai_embed_hold_confirm() ) {
		return skyphusion_ai_embed_hold_unsaved();
	}
	skyphusion_ai_embed_removal_changed();
	skyphusion_ai_embed_removal_ensure();
	$cursor = skyphusion_ai_embed_cursor();
	if ( ! empty( $cursor['active'] ) && skyphusion_ai_embed_on( skyphusion_ai_embed_config() ) ) {
		skyphusion_ai_embed_schedule( 'step' );
	}
	// Under the hold, only the local Worker record said if a Worker can read a
	// post. So check the hidden posts soon, not at the daily time (issue 530).
	// A single event keeps the daily one. WordPress refuses it when the same
	// hook is due in the next 10 minutes, and then that run does the check.
	if ( function_exists( 'wp_schedule_single_event' ) ) {
		wp_schedule_single_event( time() + 300, skyphusion_ai_embed_hidden_hook() );
	}
	return array( 'state' => 'moved' );
}

/**
 * The option names that a copy took from its original, as LIKE patterns.
 *
 * @return array<int, string>
 */
function skyphusion_ai_embed_copy_prefixes() {
	global $wpdb;
	return array(
		$wpdb->esc_like( skyphusion_ai_embed_pending_prefix() ) . '%',
		$wpdb->esc_like( 'skyphusion_ai_embed_sent_' ) . '%',
		$wpdb->esc_like( skyphusion_ai_embed_count_prefix() ) . '%',
	);
}

/**
 * The single options that a copy took from its original.
 *
 * @return array<int, string>
 */
function skyphusion_ai_embed_copy_options() {
	return array(
		'skyphusion_ai_embed_pin',
		'skyphusion_ai_embed_check',
		'skyphusion_ai_embed_update_check',
		'skyphusion_ai_embed_cursor',
		'skyphusion_ai_embed_schema',
		'skyphusion_ai_embed_schema_pending',
		'skyphusion_ai_embed_site',
		'skyphusion_ai_embed_removal_from',
		'skyphusion_ai_embed_removed_at',
		'skyphusion_ai_embed_count',
		'skyphusion_ai_embed_estimate',
		skyphusion_ai_embed_moved_name(),
		skyphusion_ai_worker_option_name(),
		skyphusion_ai_worker_pending_name(),
	);
}

/**
 * The post meta that a copy took from its original.
 *
 * @return array<int, string>
 */
function skyphusion_ai_embed_copy_meta() {
	return array( skyphusion_ai_embed_places_key(), skyphusion_ai_embed_hash_key(), skyphusion_ai_embed_part_key(), skyphusion_ai_embed_fail_key(), skyphusion_ai_embed_unsent_key() );
}

/**
 * Clear one batch of copied rows.
 *
 * @return bool|null True when rows were found, false when none is left, null when a query failed.
 */
function skyphusion_ai_embed_copy_clear_batch() {
	global $wpdb;
	$rows = skyphusion_ai_embed_hold_query( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s LIMIT %d", array_merge( skyphusion_ai_embed_copy_prefixes(), array( SKYPHUSION_AI_EMBED_COPY_ROWS ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Three patterns and one limit.
	if ( null === $rows ) {
		return null;
	}
	$deleted = 0;
	foreach ( $rows as $row ) {
		$deleted += delete_option( (string) $row->option_name ) ? 1 : 0;
	}
	if ( array() !== $rows ) {
		return 0 < $deleted ? true : null;
	}
	$rows = skyphusion_ai_embed_hold_query( $wpdb->prepare( "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s, %s) LIMIT %d", array_merge( skyphusion_ai_embed_copy_meta(), array( SKYPHUSION_AI_EMBED_COPY_ROWS ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Five keys and one limit.
	if ( null === $rows ) {
		return null;
	}
	if ( array() !== $rows ) {
		$ids   = array();
		$posts = array();
		foreach ( $rows as $row ) {
			$ids[]                        = (int) $row->meta_id;
			$posts[ (int) $row->post_id ] = true;
		}
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ({$marks})", $ids ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The marks are only %d. The cache of each post is cleared below.
			return null;
		}
		foreach ( array_keys( $posts ) as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
		return true;
	}
	$names = skyphusion_ai_embed_copy_options();
	foreach ( $names as $name ) {
		delete_option( $name );
	}
	// A row that is there after its delete is a failure, not work that is left.
	return array() === skyphusion_ai_embed_hold_options( $names ) ? false : null;
}

/**
 * Hash of an account and an index name. It does not show the account id.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return string
 */
function skyphusion_ai_embed_copied_hash( $account, $index ) {
	return hash( 'sha256', $account . '|' . $index );
}

/**
 * True when this site is a copy, and the index is the one of its original.
 *
 * @param string $account Account id.
 * @param string $index   Index name.
 * @return bool
 */
function skyphusion_ai_embed_copied_index( $account, $index ) {
	$hashes = get_option( skyphusion_ai_embed_copied_name(), array() );
	return is_array( $hashes ) && in_array( skyphusion_ai_embed_copied_hash( $account, $index ), $hashes, true );
}

/**
 * Text for the refused index name of the original.
 *
 * @return string
 */
function skyphusion_ai_embed_copied_text() {
	return __( 'That index is the one of the original site. You said that this site is a copy, so it cannot use it. Save another index name.', 'skyphusion-ai' );
}

/**
 * Note the index of the original before its name is cleared.
 *
 * @return bool False when the note is not saved.
 */
function skyphusion_ai_embed_copied_note() {
	$config = skyphusion_ai_embed_config();
	$pin    = get_option( 'skyphusion_ai_embed_pin', array() );
	$hashes = get_option( skyphusion_ai_embed_copied_name(), array() );
	$hashes = is_array( $hashes ) ? $hashes : array();
	$pairs  = array();
	foreach ( array( $config['account'], $config['account_seen'], skyphusion_ai_embed_account() ) as $account ) {
		$pairs[] = array( (string) $account, (string) $config['index'] );
	}
	if ( is_array( $pin ) && isset( $pin['account'], $pin['index'] ) ) {
		$pairs[] = array( (string) $pin['account'], (string) $pin['index'] );
	}
	foreach ( $pairs as $pair ) {
		if ( '' !== $pair[0] ) {
			$hashes[] = skyphusion_ai_embed_copied_hash( $pair[0], $pair[1] );
		}
	}
	$hashes = array_values( array_unique( $hashes ) );
	update_option( skyphusion_ai_embed_copied_name(), $hashes, false );
	return get_option( skyphusion_ai_embed_copied_name(), array() ) === $hashes;
}

/**
 * This site is a copy. Forget what it took from the original.
 *
 * No request is sent. The marker is written first and deleted last, so a stop
 * at any point leaves the hold, and the same answer goes on from there.
 *
 * @return array{state: string}|WP_Error
 */
function skyphusion_ai_embed_hold_copy() {
	$marker = skyphusion_ai_embed_copy_name();
	$read   = skyphusion_ai_embed_hold_options( array( $marker ) );
	if ( null === $read ) {
		return skyphusion_ai_embed_hold_unsaved();
	}
	$index = isset( $read[ $marker ] ) ? skyphusion_ai_embed_index_name( $read[ $marker ] ) : '';
	if ( '' === $index ) {
		if ( ! skyphusion_ai_embed_copied_note() ) {
			return skyphusion_ai_embed_hold_unsaved();
		}
		$index = 'skyphusion-ai-' . bin2hex( random_bytes( 4 ) );
		update_option( $marker, $index, false );
		$read = skyphusion_ai_embed_hold_options( array( $marker ) );
		if ( ! is_array( $read ) || ( $read[ $marker ] ?? '' ) !== $index ) {
			return skyphusion_ai_embed_hold_unsaved();
		}
	}
	skyphusion_ai_embed_hold_saved( true );
	foreach ( array( skyphusion_ai_embed_step_hook(), skyphusion_ai_embed_removal_hook(), skyphusion_ai_embed_hidden_hook() ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
	$until = skyphusion_ai_embed_clock() + SKYPHUSION_AI_EMBED_COPY_SECONDS;
	do {
		$found = skyphusion_ai_embed_copy_clear_batch();
		if ( null === $found ) {
			return skyphusion_ai_embed_hold_unsaved();
		}
		if ( $found && $until <= skyphusion_ai_embed_clock() ) {
			return array( 'state' => 'more' );
		}
	} while ( $found );
	$install = bin2hex( random_bytes( 16 ) );
	update_option( 'skyphusion_ai_embed_install', $install, false );
	$config = get_option( skyphusion_ai_embed_option_name(), array() );
	$config = array_merge(
		is_array( $config ) ? $config : array(),
		array(
			'index'        => $index,
			'created'      => 0,
			'account'      => '',
			'account_seen' => '',
			// Without this, a site that never saved the switch would turn off here.
			'enabled'      => (int) skyphusion_ai_embed_config()['enabled'],
		)
	);
	update_option( skyphusion_ai_embed_option_name(), $config );
	foreach ( array( 'skyphusion_ai_embed_store_status', 'skyphusion_ai_embed_none_due' ) as $name ) {
		delete_transient( $name );
	}
	$read = skyphusion_ai_embed_hold_options( array( 'skyphusion_ai_embed_install', skyphusion_ai_embed_option_name() ) );
	if ( ! is_array( $read ) || ( $read['skyphusion_ai_embed_install'] ?? '' ) !== $install || ( $read[ skyphusion_ai_embed_option_name() ]['index'] ?? '' ) !== $index ) {
		return skyphusion_ai_embed_hold_unsaved();
	}
	// A save during the clearing can have left rows. The hold ends only when a read finds none.
	$found = skyphusion_ai_embed_copy_clear_batch();
	if ( null === $found ) {
		return skyphusion_ai_embed_hold_unsaved();
	}
	if ( $found ) {
		return array( 'state' => 'more' );
	}
	if ( ! skyphusion_ai_embed_hold_confirm() ) {
		return skyphusion_ai_embed_hold_unsaved();
	}
	delete_option( $marker );
	skyphusion_ai_embed_hold_saved( true );
	return array( 'state' => 'copied' );
}

/**
 * The result of an answer in one sentence.
 *
 * @param string $state State from skyphusion_ai_embed_hold_answer().
 * @return string
 */
function skyphusion_ai_embed_hold_result_text( $state ) {
	if ( 'moved' === $state ) {
		return __( 'The new address is confirmed. The waiting work starts again.', 'skyphusion-ai' );
	}
	if ( 'more' === $state ) {
		return __( 'A part of the records of the original is cleared. This site stays on hold. Give the same answer again to continue.', 'skyphusion-ai' );
	}
	return __( 'This site is now separate from the original. The copied records are cleared, and nothing at Cloudflare changed. To use AI search or the assistant here, create the index of this site on the settings screen.', 'skyphusion-ai' );
}

/**
 * Take the answer from the form.
 *
 * @return void
 */
function skyphusion_ai_embed_handle_hold() {
	if ( ! skyphusion_ai_embed_admin_allowed() ) {
		return;
	}
	check_admin_referer( 'skyphusion_ai_embed_hold' );
	$sent = array();
	foreach ( array( 'answer', 'saved', 'now' ) as $field ) {
		$name = 'skyphusion_ai_embed_hold_' . $field;
		// sanitize_text_field() drops the percent codes of a path. This rule keeps only a site key or fixed words.
		$sent[ $field ] = isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? skyphusion_ai_embed_hold_shown( wp_unslash( $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
	$result = skyphusion_ai_embed_hold_answer( $sent['answer'], $sent['saved'], $sent['now'] );
	if ( is_wp_error( $result ) ) {
		skyphusion_ai_embed_notice( $result->get_error_message() );
	} else {
		skyphusion_ai_embed_notice( skyphusion_ai_embed_hold_result_text( $result['state'] ), 'more' !== $result['state'] );
	}
	skyphusion_ai_embed_redirect();
}

/**
 * True on the settings screen of this plugin, which has the form.
 *
 * @return bool
 */
function skyphusion_ai_embed_hold_on_settings() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	return is_object( $screen ) && 'settings_page_cloudflare-ai-search' === $screen->id;
}

/**
 * Print the question with its answers.
 *
 * @param bool $moved True to offer the "address changed" answer.
 * @param bool $copy  True to offer the "copy" answer.
 * @return void
 */
function skyphusion_ai_embed_hold_form( $moved, $copy ) {
	$keys    = skyphusion_ai_embed_hold_keys();
	$answers = array();
	if ( $moved ) {
		$answers['moved'] = array( __( 'The address of this site changed', 'skyphusion-ai' ), skyphusion_ai_embed_hold_moved_text() );
	}
	if ( $copy ) {
		$answers['copy'] = array( __( 'This site is a copy', 'skyphusion-ai' ), skyphusion_ai_embed_hold_copy_text() );
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_embed_hold" />';
	echo '<input type="hidden" name="skyphusion_ai_embed_hold_saved" value="' . esc_attr( $keys['saved'] ) . '" />';
	echo '<input type="hidden" name="skyphusion_ai_embed_hold_now" value="' . esc_attr( $keys['now'] ) . '" />';
	wp_nonce_field( 'skyphusion_ai_embed_hold', '_wpnonce', true );
	echo '<fieldset><legend><strong>' . esc_html__( 'What is true for this site?', 'skyphusion-ai' ) . '</strong></legend>';
	foreach ( $answers as $value => $text ) {
		$id = 'skyphusion-ai-embed-hold-' . $value;
		echo '<p><input type="radio" required name="skyphusion_ai_embed_hold_answer" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" aria-describedby="' . esc_attr( $id ) . '-text" /> ';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $text[0] ) . '</label><br />';
		echo '<span class="description" id="' . esc_attr( $id ) . '-text">' . esc_html( $text[1] ) . '</span></p>';
	}
	echo '</fieldset>';
	echo '<p><button type="submit" class="button">' . esc_html__( 'Save the answer', 'skyphusion-ai' ) . '</button></p>';
	echo '</form>';
}

/**
 * Notice on each admin screen while this site is on hold. It cannot be dismissed.
 *
 * @return void
 */
function skyphusion_ai_embed_hold_notice() {
	if ( ! skyphusion_ai_embed_admin_allowed() ) {
		return;
	}
	skyphusion_ai_embed_hold_self_confirm();
	$reason   = skyphusion_ai_embed_hold_reason();
	$settings = skyphusion_ai_embed_hold_on_settings();
	$bridge   = skyphusion_ai_embed_hold_bridge();
	if ( '' === $reason ) {
		// A wrong "address changed" can still be corrected.
		if ( $settings && ! $bridge && '' !== (string) get_option( skyphusion_ai_embed_moved_name(), '' ) ) {
			echo '<div class="notice notice-info"><details><summary>' . esc_html__( 'You said that the address of this site changed. Open this if the site is a copy.', 'skyphusion-ai' ) . '</summary>';
			skyphusion_ai_embed_hold_form( false, true );
			echo '</details></div>';
		}
		return;
	}
	echo '<div class="notice notice-error skyphusion-ai-embed-hold" id="skyphusion-ai-embed-hold">';
	foreach ( skyphusion_ai_embed_hold_lines( $reason ) as $line ) {
		echo '<p>' . esc_html( $line ) . '</p>';
	}
	if ( $bridge ) {
		echo '<p>' . esc_html( skyphusion_ai_embed_hold_bridge_text() ) . '</p>';
	}
	$moved = 'address' === $reason;
	$copy  = ! $bridge && in_array( $reason, array( 'address', 'clearing' ), true );
	if ( $settings && ( $moved || $copy ) ) {
		skyphusion_ai_embed_hold_form( $moved, $copy );
	} elseif ( ! $settings ) {
		echo '<p><a href="' . esc_url( admin_url( 'options-general.php?page=cloudflare-ai-search#skyphusion-ai-embed-hold' ) ) . '">' . esc_html__( 'Answer on the Skyphusion AI settings screen', 'skyphusion-ai' ) . '</a></p>';
	}
	echo '</div>';
}

/**
 * How the saved Site Address compares with the address in use, for a request
 * on the address in use. The saved value is read from the database, in the
 * form of the site key: host, port and path.
 *
 * @return string Empty when nothing is against the address in use: the two are
 *                the same, the request names another host, or there is no
 *                request host (WP-CLI). 'host' when the host or the port is not
 *                the saved one, 'path' when only the path is not, and 'unread'
 *                when the saved address cannot be read.
 */
function skyphusion_ai_embed_hold_home_check() {
	if ( ! isset( $_SERVER['HTTP_HOST'] ) || ! is_string( $_SERVER['HTTP_HOST'] ) ) {
		return '';
	}
	$read = skyphusion_ai_embed_hold_options( array( 'home' ) );
	$home = is_array( $read ) && isset( $read['home'] ) && is_string( $read['home'] ) ? trim( $read['home'] ) : '';
	if ( '' !== $home && false === strpos( $home, '://' ) ) {
		$home = 'http://' . $home;
	}
	$saved = '' === $home ? '' : skyphusion_ai_worker_site_key( $home );
	if ( '' === $saved ) {
		return 'unread';
	}
	$now = skyphusion_ai_embed_site_key();
	if ( $saved === $now ) {
		return '';
	}
	$asked = array( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) );
	// A proxy can give the host of the browser here, and WP_HOME can follow it.
	if ( isset( $_SERVER['HTTP_X_FORWARDED_HOST'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_HOST'] ) ) {
		$asked = array_merge( $asked, explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_HOST'] ) ) ) );
	}
	$host = strtolower( (string) wp_parse_url( (string) get_option( 'home', '' ), PHP_URL_HOST ) );
	foreach ( $asked as $name ) {
		if ( '' !== $host && strtolower( (string) wp_parse_url( 'http://' . trim( $name ), PHP_URL_HOST ) ) === $host ) {
			return strtok( $saved, '/' ) === strtok( $now, '/' ) ? 'path' : 'host';
		}
	}
	return '';
}

/**
 * True when the saved Site Address is changed for this request and is then the
 * host that the browser asked for. WP_HOME can then follow the request, and the
 * guard cannot tell a copy from its original.
 *
 * @return bool
 */
function skyphusion_ai_embed_hold_home_follows() {
	return 'host' === skyphusion_ai_embed_hold_home_check();
}

/**
 * Site Health tests for the hold.
 *
 * @param mixed $tests Site Health tests.
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_hold_tests( $tests ) {
	$tests = is_array( $tests ) ? $tests : array();
	if ( skyphusion_ai_embed_admin_allowed() ) {
		skyphusion_ai_embed_hold_self_confirm();
	}
	if ( skyphusion_ai_embed_site_hold() || skyphusion_ai_embed_hold_home_follows() ) {
		$tests['direct']['skyphusion_ai_site_hold'] = array(
			'label' => __( 'Skyphusion AI site address', 'skyphusion-ai' ),
			'test'  => 'skyphusion_ai_embed_hold_health',
		);
	}
	return $tests;
}

/**
 * Site Health result for the hold, or for an address that follows the request.
 *
 * @return array<string, mixed>
 */
function skyphusion_ai_embed_hold_health() {
	if ( skyphusion_ai_embed_admin_allowed() ) {
		skyphusion_ai_embed_hold_self_confirm();
	}
	$reason = skyphusion_ai_embed_hold_reason();
	$lines  = '' === $reason ? array() : skyphusion_ai_embed_hold_lines( $reason );
	if ( skyphusion_ai_embed_hold_home_follows() ) {
		$lines[] = __( 'The address of this site is not the one in the database, and it is the host of this request. If WP_HOME in wp-config.php follows the request host, Skyphusion AI cannot tell a copy from its original. Set WP_HOME to a fixed address.', 'skyphusion-ai' );
	}
	return array(
		'label'       => '' === $reason ? __( 'Skyphusion AI may not be able to detect a copy of this site', 'skyphusion-ai' ) : __( 'Skyphusion AI is on hold because the site address changed', 'skyphusion-ai' ),
		'status'      => '' === $reason ? 'recommended' : 'critical',
		'badge'       => array(
			'label' => __( 'Skyphusion AI', 'skyphusion-ai' ),
			'color' => 'blue',
		),
		'description' => '<p>' . implode( '</p><p>', array_map( 'esc_html', $lines ) ) . '</p>',
		'actions'     => '<p><a href="' . esc_url( admin_url( 'options-general.php?page=cloudflare-ai-search' ) ) . '">' . esc_html__( 'Open the Skyphusion AI settings screen', 'skyphusion-ai' ) . '</a></p>',
		'test'        => 'skyphusion_ai_site_hold',
	);
}

/**
 * Print the state of the hold on WP-CLI.
 *
 * @return void
 */
function skyphusion_ai_embed_hold_cli_state() {
	skyphusion_ai_embed_hold_self_confirm();
	$reason = skyphusion_ai_embed_hold_reason();
	$keys   = skyphusion_ai_embed_hold_keys();
	WP_CLI::log( 'embed_hold=' . ( '' === $reason ? 'none' : $reason ) );
	WP_CLI::log( 'embed_site_confirmed=' . $keys['saved'] );
	WP_CLI::log( 'embed_site_now=' . $keys['now'] );
	if ( '' === $reason ) {
		return;
	}
	foreach ( skyphusion_ai_embed_hold_lines( $reason ) as $line ) {
		WP_CLI::log( $line );
	}
	WP_CLI::log( 'moved: ' . skyphusion_ai_embed_hold_moved_text() );
	WP_CLI::log( 'copy: ' . ( skyphusion_ai_embed_hold_bridge() ? skyphusion_ai_embed_hold_bridge_text() : skyphusion_ai_embed_hold_copy_text() ) );
}

/**
 * Stop a command that would change something while this site is on hold.
 *
 * @return bool True when the command must stop.
 */
function skyphusion_ai_embed_hold_cli_stops() {
	skyphusion_ai_embed_hold_self_confirm();
	if ( ! skyphusion_ai_embed_site_hold() ) {
		return false;
	}
	skyphusion_ai_embed_hold_cli_state();
	WP_CLI::error( __( 'Nothing was done. This site is on hold. Use wp skyphusion-ai embed site moved or wp skyphusion-ai embed site copy.', 'skyphusion-ai' ) );
	return true;
}

/**
 * The command embed site: show the hold, or answer it.
 *
 * @param array<int, string>   $args       Positional arguments. The second is the answer.
 * @param array<string, mixed> $assoc_args The two addresses: --confirmed and --now.
 * @return void
 */
function skyphusion_ai_embed_hold_cli( $args, $assoc_args ) {
	$answer = isset( $args[1] ) ? (string) $args[1] : '';
	if ( 2 < count( $args ) || ( 'moved' !== $answer && 'copy' !== $answer ) || ! isset( $assoc_args['confirmed'], $assoc_args['now'] ) ) {
		skyphusion_ai_embed_hold_cli_state();
		WP_CLI::error( __( 'Nothing was done. Give one answer, moved or copy, and the two addresses above: wp skyphusion-ai embed site copy --confirmed="address" --now="address".', 'skyphusion-ai' ) );
		return;
	}
	$saved = (string) $assoc_args['confirmed'];
	$now   = (string) $assoc_args['now'];
	do {
		$result = skyphusion_ai_embed_hold_answer( $answer, $saved, $now );
		if ( is_wp_error( $result ) ) {
			WP_CLI::log( 'embed_hold_error=' . $result->get_error_code() );
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		if ( 'more' === $result['state'] ) {
			WP_CLI::log( 'embed_hold=clearing' );
		}
	} while ( 'more' === $result['state'] );
	WP_CLI::success( skyphusion_ai_embed_hold_result_text( $result['state'] ) );
}

add_action( 'admin_notices', 'skyphusion_ai_embed_hold_notice', 5 );
add_action( 'admin_post_skyphusion_ai_embed_hold', 'skyphusion_ai_embed_handle_hold' );
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'site_status_tests', 'skyphusion_ai_embed_hold_tests' );
}
