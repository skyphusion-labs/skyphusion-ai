<?php
/**
 * Suggest internal links from a phrase that is already in the post.
 *
 * The screen only suggests. It does not change the post. It also lists
 * pages that nothing links to.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * True when the phrase is in the post text.
 *
 * A phrase shorter than three characters is ignored.
 *
 * @param string $phrase  Candidate phrase.
 * @param string $content Post text.
 * @return bool
 */
function skyphusion_ai_link_phrase_in( $phrase, $content ) {
	$phrase = trim( (string) $phrase );
	if ( function_exists( 'mb_strlen' ) ) {
		$length = mb_strlen( $phrase );
	} else {
		$length = strlen( $phrase );
	}
	if ( 3 > $length ) {
		return false;
	}
	$haystack = strtolower( (string) $content );
	$needle   = strtolower( $phrase );
	return false !== strpos( $haystack, $needle );
}

/**
 * True when the phrase is a whole word, and not inside an email.
 *
 * @param string $phrase  Candidate phrase.
 * @param string $content Post text.
 * @return bool
 */
function skyphusion_ai_link_phrase_word( $phrase, $content ) {
	$phrase = trim( (string) $phrase );
	if ( ! skyphusion_ai_link_phrase_in( $phrase, $content ) ) {
		return false;
	}
	$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $phrase, '/' ) . '(?![\p{L}\p{N}])/iu';
	$found   = preg_match_all( $pattern, (string) $content, $matches, PREG_OFFSET_CAPTURE );
	if ( ! is_int( $found ) || 1 > $found ) {
		return false;
	}
	foreach ( $matches[0] as $hit ) {
		$offset = (int) $hit[1];
		$length = strlen( (string) $hit[0] );
		$before = substr( (string) $content, 0, $offset );
		$start  = strrpos( $before, ' ' );
		$start  = false === $start ? 0 : $start + 1;
		$after  = strpos( (string) $content, ' ', $offset + $length );
		$end    = false === $after ? strlen( (string) $content ) : $after;
		$token  = substr( (string) $content, $start, $end - $start );
		if ( false === strpos( $token, '@' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Sentence that already contains the phrase.
 *
 * @param string $phrase  Candidate phrase.
 * @param string $content Post text.
 * @return string
 */
function skyphusion_ai_link_sentence( $phrase, $content ) {
	$text = preg_replace( '/\s+/', ' ', trim( (string) $content ) );
	if ( ! is_string( $text ) || '' === $text ) {
		return '';
	}
	$parts = preg_split( '/(?<=[.!?])\s+/', $text );
	if ( ! is_array( $parts ) ) {
		return '';
	}
	foreach ( $parts as $part ) {
		if ( ! skyphusion_ai_link_phrase_word( $phrase, $part ) ) {
			continue;
		}
		if ( 240 < strlen( $part ) ) {
			return substr( $part, 0, 240 );
		}
		return $part;
	}
	return '';
}

/**
 * True when the content already links to this address.
 *
 * A bare slash is not a link. It would match every page.
 *
 * @param string $url     Page address.
 * @param string $content Post text.
 * @return bool
 */
function skyphusion_ai_link_url_in( $url, $content ) {
	$url = trim( (string) $url );
	if ( 8 > strlen( $url ) ) {
		return false;
	}
	if ( false !== strpos( (string) $content, $url ) ) {
		return true;
	}
	$path = '';
	if ( function_exists( 'wp_parse_url' ) ) {
		$parts = wp_parse_url( $url );
		if ( is_array( $parts ) && isset( $parts['path'] ) ) {
			$path = (string) $parts['path'];
		}
	}
	if ( 2 > strlen( $path ) || '/' === $path ) {
		return false;
	}
	return false !== strpos( (string) $content, $path );
}

/**
 * Post id from a related row. The vector id is p plus the post id.
 *
 * @param array<string, mixed> $row Related row.
 * @return int
 */
function skyphusion_ai_link_row_post_id( $row ) {
	if ( isset( $row['post_id'] ) ) {
		return (int) $row['post_id'];
	}
	$id = isset( $row['id'] ) ? (string) $row['id'] : '';
	if ( preg_match( '/^p(\d+)$/', $id, $match ) ) {
		return (int) $match[1];
	}
	return 0;
}

/**
 * Suggestions whose phrase is already in the post.
 *
 * @param string                           $content Post text.
 * @param array<int, array<string, mixed>> $rows  Neighbour rows.
 * @param int                              $post_id Current post id.
 * @return array<int, array{phrase: string, title: string, url: string, post_id: int}>
 */
function skyphusion_ai_link_suggestions( $content, $rows, $post_id ) {
	$found = array();
	if ( ! is_array( $rows ) ) {
		return $found;
	}
	$post_id = (int) $post_id;
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$title = isset( $row['title'] ) ? trim( (string) $row['title'] ) : '';
		$other = skyphusion_ai_link_row_post_id( $row );
		if ( $other > 0 && $other === $post_id ) {
			continue;
		}
		if ( ! skyphusion_ai_link_phrase_in( $title, $content ) ) {
			continue;
		}
		$url     = isset( $row['url'] ) ? (string) $row['url'] : '';
		$found[] = array(
			'phrase'  => $title,
			'title'   => $title,
			'url'     => $url,
			'post_id' => $other,
		);
		if ( count( $found ) >= 5 ) {
			break;
		}
	}
	return $found;
}

/**
 * Pages whose id is not in the linked set.
 *
 * @param array<int, array<string, mixed>> $posts  Pages to check.
 * @param array<int, int>                  $linked Ids that already have a link.
 * @return array<int, array{post_id: int, title: string, url: string}>
 */
function skyphusion_ai_link_orphans( $posts, $linked ) {
	$out = array();
	if ( ! is_array( $posts ) ) {
		return $out;
	}
	$have = array();
	if ( is_array( $linked ) ) {
		foreach ( $linked as $id ) {
			$have[ (int) $id ] = true;
		}
	}
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) ) {
			continue;
		}
		$post_id = isset( $post['post_id'] ) ? (int) $post['post_id'] : 0;
		if ( 1 > $post_id || isset( $have[ $post_id ] ) ) {
			continue;
		}
		$out[] = array(
			'post_id' => $post_id,
			'title'   => isset( $post['title'] ) ? (string) $post['title'] : '',
			'url'     => isset( $post['url'] ) ? (string) $post['url'] : '',
		);
		if ( count( $out ) >= 20 ) {
			break;
		}
	}
	return $out;
}

/**
 * Neighbour rows. The test stand-in is $GLOBALS['skyphusion_ai_link_rows'].
 *
 * @param array<string, mixed> $post Post fields.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_link_rows( $post ) {
	if ( isset( $GLOBALS['skyphusion_ai_link_rows'] ) && is_array( $GLOBALS['skyphusion_ai_link_rows'] ) ) {
		return $GLOBALS['skyphusion_ai_link_rows'];
	}
	if ( function_exists( 'skyphusion_ai_related_rows' ) ) {
		return skyphusion_ai_related_rows( $post );
	}
	return array();
}

/**
 * Post text. The test stand-in is $GLOBALS['skyphusion_ai_link_content'].
 *
 * @param int $post_id Post id.
 * @return string
 */
function skyphusion_ai_link_content( $post_id ) {
	if ( isset( $GLOBALS['skyphusion_ai_link_content'] ) && is_string( $GLOBALS['skyphusion_ai_link_content'] ) ) {
		return $GLOBALS['skyphusion_ai_link_content'];
	}
	if ( ! function_exists( 'get_post' ) ) {
		return '';
	}
	$post = get_post( (int) $post_id );
	if ( is_object( $post ) && isset( $post->post_content ) ) {
		return (string) $post->post_content;
	}
	if ( is_array( $post ) && isset( $post['post_content'] ) ) {
		return (string) $post['post_content'];
	}
	return '';
}

/**
 * Return links whose phrase is already in the other page.
 *
 * The current page is skipped. Nothing is written.
 *
 * @param string                           $title   Current title.
 * @param array<int, array<string, mixed>> $posts   Published pages.
 * @param int                              $post_id Current post id.
 * @return array<int, array{phrase: string, title: string, url: string, post_id: int, sentence: string}>
 */
function skyphusion_ai_link_returns( $title, $posts, $post_id ) {
	$found   = array();
	$title   = trim( (string) $title );
	$post_id = (int) $post_id;
	if ( ! is_array( $posts ) ) {
		return $found;
	}
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) ) {
			continue;
		}
		$other = isset( $post['post_id'] ) ? (int) $post['post_id'] : 0;
		if ( 1 > $other || $other === $post_id ) {
			continue;
		}
		$content = isset( $post['content'] ) ? (string) $post['content'] : '';
		if ( ! skyphusion_ai_link_phrase_word( $title, $content ) ) {
			continue;
		}
		$found[] = array(
			'phrase'   => $title,
			'title'    => isset( $post['title'] ) ? (string) $post['title'] : '',
			'url'      => isset( $post['url'] ) ? (string) $post['url'] : '',
			'post_id'  => $other,
			'sentence' => skyphusion_ai_link_sentence( $title, $content ),
		);
		if ( count( $found ) >= 5 ) {
			break;
		}
	}
	return $found;
}

/**
 * Ids that another page already links to.
 *
 * @param array<int, array<string, mixed>> $posts Published pages.
 * @return array<int, int>
 */
function skyphusion_ai_link_inbound_ids( $posts ) {
	$ids = array();
	if ( ! is_array( $posts ) ) {
		return $ids;
	}
	foreach ( $posts as $post ) {
		if ( ! is_array( $post ) ) {
			continue;
		}
		$from    = isset( $post['post_id'] ) ? (int) $post['post_id'] : 0;
		$content = isset( $post['content'] ) ? (string) $post['content'] : '';
		if ( '' === $content ) {
			continue;
		}
		foreach ( $posts as $other ) {
			if ( ! is_array( $other ) ) {
				continue;
			}
			$to = isset( $other['post_id'] ) ? (int) $other['post_id'] : 0;
			if ( 1 > $to || $to === $from ) {
				continue;
			}
			$url = isset( $other['url'] ) ? (string) $other['url'] : '';
			if ( skyphusion_ai_link_url_in( $url, $content ) ) {
				$ids[ $to ] = $to;
			}
		}
	}
	return array_values( $ids );
}

/**
 * Rows the editor can scan. A password-protected page stays out.
 *
 * @param array<int, mixed> $posts Raw posts.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_link_public_rows( $posts ) {
	$rows = array();
	if ( ! is_array( $posts ) ) {
		return $rows;
	}
	foreach ( $posts as $post ) {
		if ( is_object( $post ) ) {
			$post = get_object_vars( $post );
		}
		if ( ! is_array( $post ) ) {
			continue;
		}
		$password = isset( $post['post_password'] ) ? (string) $post['post_password'] : '';
		if ( '' !== $password ) {
			continue;
		}
		$status = isset( $post['post_status'] ) ? (string) $post['post_status'] : '';
		$type   = isset( $post['post_type'] ) ? (string) $post['post_type'] : '';
		if ( 'publish' !== $status || ( 'post' !== $type && 'page' !== $type ) ) {
			continue;
		}
		$post_id = isset( $post['ID'] ) ? (int) $post['ID'] : 0;
		if ( 1 > $post_id ) {
			continue;
		}
		$url = '';
		if ( function_exists( 'get_permalink' ) ) {
			$url = (string) get_permalink( $post_id );
		} elseif ( isset( $post['url'] ) ) {
			$url = (string) $post['url'];
		}
		$rows[] = array(
			'post_id' => $post_id,
			'title'   => isset( $post['post_title'] ) ? (string) $post['post_title'] : '',
			'url'     => $url,
			'content' => isset( $post['post_content'] ) ? (string) $post['post_content'] : '',
		);
	}
	return $rows;
}

/**
 * Posts in one link-box batch.
 *
 * The same size as one settings-screen counting step: one admin request
 * has little memory left on a WordPress on Cloudflare store.
 *
 * @return int
 */
function skyphusion_ai_link_batch() {
	return 100;
}

/**
 * Ids of the published posts and pages the link box checks, lowest first.
 *
 * Ids only, so a large store stays cheap. The test stand-in is
 * $GLOBALS['skyphusion_ai_link_posts'].
 *
 * @return array<int, int>
 */
function skyphusion_ai_link_ids() {
	$ids = array();
	if ( isset( $GLOBALS['skyphusion_ai_link_posts'] ) && is_array( $GLOBALS['skyphusion_ai_link_posts'] ) ) {
		foreach ( $GLOBALS['skyphusion_ai_link_posts'] as $row ) {
			if ( is_array( $row ) && isset( $row['post_id'] ) && 0 < (int) $row['post_id'] ) {
				$ids[] = (int) $row['post_id'];
			}
		}
	} elseif ( function_exists( 'get_posts' ) ) {
		$found = get_posts(
			array(
				'post_type'     => array( 'post', 'page' ),
				'post_status'   => 'publish',
				'numberposts'   => -1,
				'fields'        => 'ids',
				'orderby'       => 'ID',
				'order'         => 'ASC',
				'no_found_rows' => true,
			)
		);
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
 * Rows for one batch of ids, keyed by id. A password-protected page stays out.
 *
 * @param array<int, int> $ids Post ids.
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_link_load_page( $ids ) {
	$rows = array();
	if ( array() === $ids ) {
		return $rows;
	}
	if ( isset( $GLOBALS['skyphusion_ai_link_posts'] ) && is_array( $GLOBALS['skyphusion_ai_link_posts'] ) ) {
		foreach ( $GLOBALS['skyphusion_ai_link_posts'] as $row ) {
			if ( is_array( $row ) && isset( $row['post_id'] ) && in_array( (int) $row['post_id'], $ids, true ) ) {
				$rows[ (int) $row['post_id'] ] = $row;
			}
		}
		return $rows;
	}
	if ( ! function_exists( 'get_posts' ) ) {
		return $rows;
	}
	$loaded = get_posts(
		array(
			'post_type'   => array( 'post', 'page' ),
			'post_status' => 'publish',
			'post__in'    => $ids,
			'orderby'     => 'post__in',
			'numberposts' => count( $ids ),
		)
	);
	if ( ! is_array( $loaded ) ) {
		return $rows;
	}
	foreach ( skyphusion_ai_link_public_rows( $loaded ) as $row ) {
		$rows[ (int) $row['post_id'] ] = $row;
	}
	return $rows;
}

/**
 * Transient that keeps the unlinked-pages scan result.
 *
 * @return string
 */
function skyphusion_ai_link_cache_key() {
	return 'skyphusion_ai_link_linked';
}

/**
 * First part of the scan fingerprint.
 *
 * It holds a hash of this file, so a change to the scan code never reuses
 * a result that older code made.
 *
 * @return string
 */
function skyphusion_ai_link_cache_scheme() {
	$code = hash_file( 'sha256', __FILE__ );
	return 'links-1|' . ( is_string( $code ) ? $code : 'nocode' ) . '|';
}

/**
 * The fields of one page that the unlinked-pages result depends on.
 *
 * Id, address and text, each with its length, so two different pages
 * never give the same bytes.
 *
 * @param array<string, mixed> $row One page row.
 * @return string
 */
function skyphusion_ai_link_print_row( $row ) {
	$id      = isset( $row['post_id'] ) ? (string) (int) $row['post_id'] : '0';
	$url     = isset( $row['url'] ) ? (string) $row['url'] : '';
	$content = isset( $row['content'] ) ? (string) $row['content'] : '';
	return $id . '|' . strlen( $url ) . ':' . $url . '|' . strlen( $content ) . ':' . $content . "\n";
}

/**
 * Kept linked ids for this fingerprint, or null when there are none.
 *
 * @param string $fingerprint Fingerprint of every page.
 * @return array<int, int>|null
 */
function skyphusion_ai_link_cached_linked( $fingerprint ) {
	if ( ! function_exists( 'get_transient' ) ) {
		return null;
	}
	$entry = get_transient( skyphusion_ai_link_cache_key() );
	if ( ! is_array( $entry ) || ! isset( $entry['print'], $entry['linked'] ) ) {
		return null;
	}
	if ( ! is_string( $entry['print'] ) || ! is_array( $entry['linked'] ) || ! hash_equals( $entry['print'], (string) $fingerprint ) ) {
		return null;
	}
	$linked = array();
	foreach ( $entry['linked'] as $id ) {
		if ( 0 < (int) $id ) {
			$linked[] = (int) $id;
		}
	}
	return $linked;
}

/**
 * Keep the linked ids for this fingerprint for one day.
 *
 * The day only limits storage. A changed page changes the fingerprint.
 *
 * @param string          $fingerprint Fingerprint of every page.
 * @param array<int, int> $linked      Linked ids.
 * @return void
 */
function skyphusion_ai_link_store_linked( $fingerprint, $linked ) {
	if ( ! function_exists( 'set_transient' ) ) {
		return;
	}
	$ids = array();
	foreach ( $linked as $id ) {
		$ids[] = (int) $id;
	}
	set_transient(
		skyphusion_ai_link_cache_key(),
		array(
			'print'  => (string) $fingerprint,
			'linked' => $ids,
		),
		86400
	);
}

/**
 * Return links and unlinked pages, read one batch at a time.
 *
 * This uses the batch walk of the embed jobs (#205), with the link
 * box's own ids and loader. No request loads every page at once.
 *
 * The first pass keeps each page's id, title and address, and finds the
 * pages that already contain the title. The second pass checks each
 * page's text against every address, for the unlinked list. Both lists
 * put the newest id first, as the newest pages came first before.
 *
 * The second pass checks every page against every address, so it is the
 * slow part on a large store. Its result is kept in a transient, keyed by
 * a fingerprint of every page the first pass read (issue #211). A render
 * uses the kept result only when the fingerprint is the same, so a changed
 * page never gets a stale list.
 *
 * The test stand-in for the linked ids is $GLOBALS['skyphusion_ai_link_linked'].
 *
 * @param string $title   Title of the post on the screen.
 * @param int    $post_id Post on the screen.
 * @return array{returns: array<int, array<string, mixed>>, orphans: array<int, array<string, mixed>>, pages: int, batches: int, cached: bool}
 */
function skyphusion_ai_link_scan( $title, $post_id ) {
	$scan = array(
		'returns' => array(),
		'orphans' => array(),
		'pages'   => 0,
		'batches' => 0,
		'cached'  => false,
	);
	if ( ! function_exists( 'skyphusion_ai_embed_each_batch' ) ) {
		return $scan;
	}
	$source  = array(
		'ids'  => 'skyphusion_ai_link_ids',
		'load' => 'skyphusion_ai_link_load_page',
	);
	$index   = array();
	$returns = array();
	$digest  = hash_init( 'sha256' );
	hash_update( $digest, skyphusion_ai_link_cache_scheme() );
	$first           = skyphusion_ai_embed_each_batch(
		function ( $rows ) use ( &$index, &$returns, $digest, $title, $post_id ) {
			foreach ( $rows as $row ) {
				hash_update( $digest, skyphusion_ai_link_print_row( $row ) );
				$id           = (int) $row['post_id'];
				$index[ $id ] = array(
					'post_id' => $id,
					'title'   => isset( $row['title'] ) ? (string) $row['title'] : '',
					'url'     => isset( $row['url'] ) ? (string) $row['url'] : '',
				);
			}
			foreach ( skyphusion_ai_link_returns( $title, array_reverse( $rows ), $post_id ) as $found ) {
				$returns[ (int) $found['post_id'] ] = $found;
			}
			krsort( $returns );
			$returns = array_slice( $returns, 0, 5, true );
		},
		skyphusion_ai_link_batch(),
		$source
	);
	$scan['returns'] = array_values( $returns );
	$scan['pages']   = count( $index );
	$scan['batches'] = $first['batches'];
	$fingerprint     = hash_final( $digest );
	if ( array() === $index ) {
		return $scan;
	}
	$kept = skyphusion_ai_link_cached_linked( $fingerprint );
	if ( isset( $GLOBALS['skyphusion_ai_link_linked'] ) && is_array( $GLOBALS['skyphusion_ai_link_linked'] ) ) {
		$linked = $GLOBALS['skyphusion_ai_link_linked'];
	} elseif ( null !== $kept ) {
		$linked         = $kept;
		$scan['cached'] = true;
	} else {
		$linked           = array();
		$targets          = array_values( $index );
		$second           = skyphusion_ai_embed_each_batch(
			function ( $rows ) use ( &$linked, $targets ) {
				foreach ( skyphusion_ai_link_inbound_ids( array_merge( $rows, $targets ) ) as $id ) {
					$linked[ (int) $id ] = (int) $id;
				}
			},
			skyphusion_ai_link_batch(),
			$source
		);
		$linked           = array_values( $linked );
		$scan['batches'] += $second['batches'];
		skyphusion_ai_link_store_linked( $fingerprint, $linked );
	}
	krsort( $index );
	$scan['orphans'] = skyphusion_ai_link_orphans( array_values( $index ), $linked );
	return $scan;
}

/**
 * Title of the post on the screen.
 *
 * @param int $post_id Post id.
 * @return string
 */
function skyphusion_ai_link_title( $post_id ) {
	if ( isset( $GLOBALS['skyphusion_ai_link_title'] ) && is_string( $GLOBALS['skyphusion_ai_link_title'] ) ) {
		return $GLOBALS['skyphusion_ai_link_title'];
	}
	if ( ! function_exists( 'get_post' ) ) {
		return '';
	}
	$post = get_post( (int) $post_id );
	if ( is_object( $post ) && isset( $post->post_title ) ) {
		return (string) $post->post_title;
	}
	if ( is_array( $post ) && isset( $post['post_title'] ) ) {
		return (string) $post['post_title'];
	}
	return '';
}

/**
 * Print suggestions and pages that nothing links to.
 *
 * @param mixed $post Post object, or null in the test.
 * @return void
 */
function skyphusion_ai_link_render( $post = null ) {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_posts' ) ) {
		return;
	}
	if ( ! function_exists( 'esc_html' ) ) {
		return;
	}
	$post_id = 0;
	if ( is_object( $post ) && isset( $post->ID ) ) {
		$post_id = (int) $post->ID;
	} elseif ( is_array( $post ) && isset( $post['ID'] ) ) {
		$post_id = (int) $post['ID'];
	}
	echo '<section class="skyphusion-ai-links">';
	echo '<p>' . esc_html__( 'These are suggestions. The post is not changed.', 'skyphusion-ai' ) . '</p>';
	$rows        = skyphusion_ai_link_rows(
		array(
			'ID' => $post_id,
		)
	);
	$suggestions = skyphusion_ai_link_suggestions( skyphusion_ai_link_content( $post_id ), $rows, $post_id );
	if ( array() === $suggestions ) {
		$config = function_exists( 'skyphusion_ai_embed_config' ) ? skyphusion_ai_embed_config() : array();
		if ( empty( $config['created'] ) && array() === $rows ) {
			echo '<p>' . esc_html__( 'The embedding index is needed first.', 'skyphusion-ai' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No phrase in this post matches another page.', 'skyphusion-ai' ) . '</p>';
		}
	} else {
		echo '<ul>';
		foreach ( $suggestions as $row ) {
			echo '<li>';
			if ( '' !== $row['url'] ) {
				echo '<a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a>';
			} else {
				echo esc_html( $row['title'] );
			}
			echo '</li>';
		}
		echo '</ul>';
	}
	$title = '';
	if ( is_object( $post ) && isset( $post->post_title ) ) {
		$title = (string) $post->post_title;
	} elseif ( is_array( $post ) && isset( $post['post_title'] ) ) {
		$title = (string) $post['post_title'];
	}
	if ( '' === $title ) {
		$title = skyphusion_ai_link_title( $post_id );
	}
	$scan = skyphusion_ai_link_scan( $title, $post_id );
	echo '<h3>' . esc_html__( 'Return links', 'skyphusion-ai' ) . '</h3>';
	echo '<p>' . esc_html__( 'A return link is a phrase already in the other page. Nothing is inserted.', 'skyphusion-ai' ) . '</p>';
	$returns = $scan['returns'];
	if ( array() === $returns ) {
		echo '<p>' . esc_html__( 'No other page already contains this title.', 'skyphusion-ai' ) . '</p>';
	} else {
		echo '<ul>';
		foreach ( $returns as $row ) {
			echo '<li>';
			echo esc_html( $row['phrase'] );
			echo ' ';
			if ( '' !== $row['url'] ) {
				echo '<a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a>';
			} else {
				echo esc_html( $row['title'] );
			}
			if ( '' !== $row['sentence'] ) {
				echo ' ' . esc_html( $row['sentence'] );
			}
			echo '</li>';
		}
		echo '</ul>';
	}
	echo '<h3>' . esc_html__( 'Pages that nothing links to', 'skyphusion-ai' ) . '</h3>';
	$orphans = $scan['orphans'];
	if ( 0 === $scan['pages'] ) {
		echo '<p>' . esc_html__( 'No published page was found.', 'skyphusion-ai' ) . '</p>';
	} elseif ( array() === $orphans ) {
		echo '<p>' . esc_html__( 'Every stored page has a link.', 'skyphusion-ai' ) . '</p>';
	} else {
		echo '<ul>';
		foreach ( $orphans as $row ) {
			echo '<li>' . esc_html( $row['title'] ) . '</li>';
		}
		echo '</ul>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="skyphusion_ai_link_ask" />';
	echo '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />';
	if ( function_exists( 'wp_nonce_field' ) ) {
		wp_nonce_field( 'skyphusion_ai_link_ask' );
	}
	echo '<p><label>' . esc_html__( 'Ask about these suggestions.', 'skyphusion-ai' ) . ' ';
	echo '<input type="text" name="skyphusion_ai_link_question" value="" /></label></p>';
	echo '<button type="submit">' . esc_html__( 'Ask', 'skyphusion-ai' ) . '</button>';
	echo '</form>';
	echo '</section>';
}

/**
 * Suggestion list sent with the question.
 *
 * @param int $post_id Post id.
 * @return string
 */
function skyphusion_ai_link_suggestion_text( $post_id ) {
	$rows  = skyphusion_ai_link_rows(
		array(
			'ID' => (int) $post_id,
		)
	);
	$found = skyphusion_ai_link_suggestions( skyphusion_ai_link_content( $post_id ), $rows, (int) $post_id );
	$lines = array();
	foreach ( $found as $row ) {
		if ( '' !== $row['title'] ) {
			$lines[] = $row['title'];
		}
	}
	return implode( "\n", $lines );
}

/**
 * Ask about the suggestions. The post is not changed.
 *
 * @param int    $post_id  Post id.
 * @param string $question Editor question.
 * @return string|WP_Error
 */
function skyphusion_ai_link_ask( $post_id, $question ) {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_posts' ) ) {
		return new WP_Error( 'skyphusion_ai_link_cap', __( 'You cannot edit posts.', 'skyphusion-ai' ) );
	}
	$question = trim( (string) $question );
	if ( '' === $question ) {
		return new WP_Error( 'skyphusion_ai_link_empty', __( 'The question is empty.', 'skyphusion-ai' ) );
	}
	$prompt = '';
	if ( function_exists( 'skyphusion_ai_prompt_fill' ) ) {
		$prompt = trim(
			skyphusion_ai_prompt_fill(
				'links',
				array(
					'suggestions' => skyphusion_ai_link_suggestion_text( $post_id ),
					'question'    => $question,
				)
			)
		);
	}
	if ( '' === $prompt ) {
		return new WP_Error( 'skyphusion_ai_link_empty', __( 'The prompt is empty.', 'skyphusion-ai' ) );
	}
	if ( function_exists( 'skyphusion_ai_neuron_refusal' ) ) {
		$refusal = skyphusion_ai_neuron_refusal();
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}
	}
	if ( function_exists( 'skyphusion_ai_tool_refusal' ) ) {
		$tool_refusal = skyphusion_ai_tool_refusal( 'text' );
		if ( is_wp_error( $tool_refusal ) ) {
			return $tool_refusal;
		}
	}
	$model = '@cf/meta/llama-3.3-70b-instruct-fp8-fast';
	if ( function_exists( 'skyphusion_ai_prompt_model' ) ) {
		$model = skyphusion_ai_prompt_model();
	}
	$credentials = array(
		'account_id' => '',
		'token'      => '',
	);
	if ( function_exists( 'skyphusion_ai_embed_credentials' ) ) {
		$credentials = skyphusion_ai_embed_credentials();
	}
	$gateway = '';
	if ( function_exists( 'skyphusion_ai_settings' ) ) {
		$settings = skyphusion_ai_settings();
		if ( isset( $settings['gateway_id'] ) ) {
			$gateway = (string) $settings['gateway_id'];
		}
	}
	$url   = '';
	$route = array(
		'url'        => '',
		'gateway_id' => '',
		'kind'       => 'run',
	);
	if ( function_exists( 'skyphusion_ai_gateway_text_route' ) ) {
		$route = skyphusion_ai_gateway_text_route( $credentials['account_id'], $gateway, $model );
	} elseif ( function_exists( 'skyphusion_ai_provider_route' ) ) {
		$route = skyphusion_ai_provider_route( 'run', $credentials['account_id'], $gateway, $model );
	}
	$url    = $route['url'];
	$failed = __( 'The link chat could not run.', 'skyphusion-ai' );
	if ( '' === $url || '' === $credentials['token'] || ! function_exists( 'wp_remote_post' ) ) {
		return new WP_Error( 'skyphusion_ai_link_http', $failed );
	}
	$body = array();
	if ( function_exists( 'skyphusion_ai_provider_chat_body' ) ) {
		$body = skyphusion_ai_provider_chat_body(
			array(
				'model'    => $model,
				'messages' => array(
					array(
						'role' => 'user',
						'text' => $prompt,
					),
				),
			)
		);
	}
	if ( function_exists( 'skyphusion_ai_gateway_apply_route' ) ) {
		$body = skyphusion_ai_gateway_apply_route( $body, $route );
	}
	$headers = array(
		'Content-Type'  => 'application/json',
		'Authorization' => 'Bearer ' . $credentials['token'],
	);
	if ( function_exists( 'skyphusion_ai_gateway_metadata_header' ) ) {
		$headers = array_merge( $headers, skyphusion_ai_gateway_metadata_header( $route, 'text', $model, 'links' ) );
	}
	$response = wp_remote_post(
		$url,
		array(
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => $headers,
			'body'        => wp_json_encode( $body ),
		)
	);
	if ( is_wp_error( $response ) ) {
		if ( function_exists( 'skyphusion_ai_gateway_note' ) ) {
			skyphusion_ai_gateway_note( $route, 'text', $response );
		}
		if ( function_exists( 'skyphusion_ai_neuron_record' ) ) {
			skyphusion_ai_neuron_record( 'text', $model, $response, 'text' );
		}
		return new WP_Error( 'skyphusion_ai_link_http', $failed );
	}
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( function_exists( 'skyphusion_ai_neuron_record' ) ) {
		skyphusion_ai_neuron_record( 'text', $model, $decoded, 'text' );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( $status < 200 || $status >= 300 ) {
		if ( function_exists( 'skyphusion_ai_gateway_note' ) ) {
			skyphusion_ai_gateway_note( $route, 'text', $response );
		}
		return new WP_Error( 'skyphusion_ai_link_http', $failed );
	}
	$text = '';
	if ( function_exists( 'skyphusion_ai_prompt_read' ) ) {
		$text = skyphusion_ai_prompt_read( $decoded );
	}
	return $text;
}

/**
 * Register the box on the post editor.
 *
 * @return void
 */
function skyphusion_ai_link_boot() {
	if ( ! function_exists( 'add_meta_box' ) ) {
		return;
	}
	add_meta_box(
		'skyphusion_ai_links',
		__( 'Internal links', 'skyphusion-ai' ),
		'skyphusion_ai_link_render',
		array( 'post', 'page', 'product' ),
		'side'
	);
}

add_action( 'add_meta_boxes', 'skyphusion_ai_link_boot' );

/**
 * Read the ask form. The post is not changed.
 *
 * @return void
 */
function skyphusion_ai_link_handle_ask() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_posts' ) ) {
		return;
	}
	check_admin_referer( 'skyphusion_ai_link_ask' );
	$post_id = 0;
	if ( isset( $_POST['post_id'] ) ) {
		$post_id = (int) sanitize_text_field( wp_unslash( $_POST['post_id'] ) );
	}
	$question = '';
	if ( isset( $_POST['skyphusion_ai_link_question'] ) ) {
		$question = sanitize_text_field( wp_unslash( $_POST['skyphusion_ai_link_question'] ) );
	}
	skyphusion_ai_link_ask( $post_id, $question );
}

add_action( 'admin_post_skyphusion_ai_link_ask', 'skyphusion_ai_link_handle_ask' );
