<?php
/**
 * Image events in a real WordPress, run by tests/wp-runtime-smoke.sh.
 *
 * Each case uses its own image, so one failure does not hide another.
 */

require_once ABSPATH . 'wp-admin/includes/media.php';

update_option( 'skyphusion_ai_settings', array( 'account_id' => str_repeat( 'a', 32 ) ) );
update_option(
	'skyphusion_ai_vectorize',
	array(
		'created' => 1,
		'enabled' => 1,
		'images'  => 1,
		'model'   => skyphusion_ai_provider_embeddings_model(),
	)
);

$smoke_failed = array();
$smoke_check  = function ( $label, $id, $stored ) use ( &$smoke_failed ) {
	wp_cache_delete( 'smoke_vectors', 'options' );
	$vectors = (array) get_option( 'smoke_vectors', array() );
	if ( isset( $vectors[ skyphusion_ai_embed_passage_id( $id, 0 ) ] ) !== $stored ) {
		$smoke_failed[] = $label;
		WP_CLI::warning( "image case failed: $label" );
	} else {
		WP_CLI::log( "image case passed: $label" );
	}
};
$smoke_image  = function ( $title ) {
	return wp_insert_attachment(
		array(
			'post_title'     => $title,
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
		)
	);
};
// A stored image that depends on no upload hook.
$smoke_stored = function ( $title ) use ( $smoke_image, $smoke_check ) {
	$id = $smoke_image( $title );
	skyphusion_ai_embed_sync_post( skyphusion_ai_embed_load( $id ) );
	$smoke_check( "setup: $title is stored", $id, true );
	return $id;
};

$smoke_private = wp_insert_post(
	array(
		'post_title'  => 'Smoke private post',
		'post_status' => 'private',
	)
);

delete_option( 'smoke_sent' );
$smoke_upload = $smoke_image( 'Smoke upload' );
$smoke_check( 'a new image is not stored at upload', $smoke_upload, false );
wp_cache_delete( 'smoke_sent', 'options' );
if ( 0 !== (int) get_option( 'smoke_sent', 0 ) ) {
	$smoke_failed[] = 'an upload sends nothing';
	WP_CLI::warning( 'image case failed: an upload sends nothing' );
} else {
	WP_CLI::log( 'image case passed: an upload sends nothing' );
}

$id                = $smoke_stored( 'Smoke attach' );
$_REQUEST['media'] = array( $id );
// Core redirects and exits after the change. The filter stops it before the exit.
add_filter(
	'wp_redirect',
	function () {
		throw new Exception( 'redirect' );
	}
);
try {
	wp_media_attach_action( $smoke_private, 'attach' );
} catch ( Exception $redirect ) {
	remove_all_filters( 'wp_redirect' );
}
$smoke_check( 'an image attached in the media library to a private post is removed', $id, false );

$id = $smoke_stored( 'Smoke edit' );
wp_update_post(
	array(
		'ID'          => $id,
		'post_parent' => $smoke_private,
	)
);
$smoke_check( 'an image edited onto a private post is removed', $id, false );

$id = $smoke_stored( 'Smoke delete' );
wp_delete_attachment( $id, true );
$smoke_check( 'a permanently deleted image is removed', $id, false );

delete_option( 'skyphusion_ai_vectorize' );
delete_option( 'skyphusion_ai_settings' );
delete_option( 'smoke_vectors' );
delete_option( 'smoke_sent' );
if ( $smoke_failed ) {
	WP_CLI::error( count( $smoke_failed ) . ' image cases failed.' );
}
WP_CLI::log( 'image cases done' );
