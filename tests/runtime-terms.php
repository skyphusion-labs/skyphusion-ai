<?php
/**
 * Terms that core did not read, in a real WordPress, run by tests/wp-runtime-smoke.sh.
 *
 * Core caches the empty list of a failed term query and keeps no error (issue #416).
 */

global $wpdb;

update_option( 'skyphusion_ai_settings', array( 'account_id' => str_repeat( 'a', 32 ) ) );
$smoke_config = function ( $mode ) {
	update_option(
		'skyphusion_ai_vectorize',
		array(
			'created'  => 1,
			'enabled'  => 1,
			'model'    => skyphusion_ai_provider_embeddings_model(),
			'tax_mode' => $mode,
			'terms'    => array( 'smoke-news' ),
		)
	);
};

$smoke_news  = wp_insert_term( 'Smoke News', 'category' );
$smoke_other = wp_insert_term( 'Smoke Other', 'category' );
$smoke_post  = function ( $term ) {
	return wp_insert_post(
		array(
			'post_title'    => 'Smoke term post',
			'post_content'  => 'Smoke term post body.',
			'post_status'   => 'publish',
			'post_category' => array( (int) $term['term_id'] ),
		)
	);
};
$smoke_held  = function ( $id ) {
	wp_cache_delete( 'smoke_vectors', 'options' );
	$vectors = (array) get_option( 'smoke_vectors', array() );
	return isset( $vectors[ skyphusion_ai_embed_passage_id( $id, 0 ) ] );
};
// The read that primes the term cache fails, as when the database drops one query.
$smoke_drop = function ( $id ) use ( $wpdb ) {
	$broken = function ( $query ) {
		return false !== strpos( $query, 'term_relationships' ) ? 'SELECT smoke_no_column' : $query;
	};
	clean_post_cache( $id );
	add_filter( 'query', $broken );
	$shown = $wpdb->suppress_errors( true );
	update_object_term_cache( array( $id ), 'post' );
	$wpdb->suppress_errors( $shown );
	remove_filter( 'query', $broken );
	if ( false !== get_the_terms( $id, 'category' ) ) {
		WP_CLI::error( 'term setup: core did not cache an empty list.' );
	}
};

$smoke_failed = array();
$smoke_check  = function ( $label, $passed ) use ( &$smoke_failed ) {
	if ( $passed ) {
		WP_CLI::log( "term case passed: $label" );
	} else {
		$smoke_failed[] = $label;
		WP_CLI::warning( "term case failed: $label" );
	}
};

$smoke_config( 'include' );
$id = $smoke_post( $smoke_news );
skyphusion_ai_embed_sync_post( skyphusion_ai_embed_load( $id ) );
$smoke_check( 'setup: a post in the included category is stored', $smoke_held( $id ) );
$smoke_drop( $id );
skyphusion_ai_embed_sync_post( skyphusion_ai_embed_load( $id ) );
$smoke_check( 'include: a save keeps a post whose terms core did not read', $smoke_held( $id ) );
$smoke_drop( $id );
skyphusion_ai_embed_reconcile( array( skyphusion_ai_embed_load( $id ) ) );
$smoke_check( 'include: a reconcile keeps a post whose terms core did not read', $smoke_held( $id ) );

// An import suspends cache invalidation. The cached empty list is there before it does (issue #448).
wp_cache_flush();
$id = $smoke_post( $smoke_news );
skyphusion_ai_embed_sync_post( skyphusion_ai_embed_load( $id ) );
$smoke_drop( $id );
$smoke_was = wp_suspend_cache_invalidation( true );
skyphusion_ai_embed_reconcile( array( skyphusion_ai_embed_load( $id ) ) );
$smoke_after = wp_suspend_cache_invalidation( $smoke_was );
$smoke_check( 'include: a reconcile keeps that post while cache invalidation is suspended', $smoke_held( $id ) );
$smoke_check( 'and the reconcile leaves invalidation suspended', true === $smoke_after );

$smoke_config( 'exclude' );
wp_cache_flush();
$id = $smoke_post( $smoke_news );
$smoke_drop( $id );
skyphusion_ai_embed_sync_post( skyphusion_ai_embed_load( $id ) );
$smoke_check( 'exclude: an excluded post whose terms core did not read is not stored', ! $smoke_held( $id ) );

// The terms are primed, so no query runs between the old error and the read.
$id = $smoke_post( $smoke_other );
get_the_terms( $id, 'post_tag' );
get_the_terms( $id, 'category' );
$wpdb->last_error = 'an error of another query';
$smoke_unread     = false;
skyphusion_ai_embed_api_terms( skyphusion_ai_embed_load( $id ), 'slug', $smoke_unread, true );
$smoke_check( 'an error of another query does not make the terms unread', ! $smoke_unread );
$wpdb->last_error = '';

delete_option( 'skyphusion_ai_vectorize' );
delete_option( 'skyphusion_ai_settings' );
delete_option( 'smoke_vectors' );
delete_option( 'smoke_sent' );
if ( $smoke_failed ) {
	WP_CLI::error( count( $smoke_failed ) . ' term cases failed.' );
}
WP_CLI::log( 'term cases done' );
