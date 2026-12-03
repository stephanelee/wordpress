<?php
// Run with ORCHARD_TEST_SITE=disposable wp eval-file on a disposable single-site installation.
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'ORCHARD_TEST_SITE' ) !== 'disposable' ) {
	throw new RuntimeException( 'A disposable WordPress installation is required.' );
}
add_filter( 'pre_http_request', static function () { return new WP_Error( 'offline' ); } );
$config = orchard_page_cache_settings();
foreach ( array( 'edge', 'manage_rules', 'preload', 'early', 'static_headers' ) as $setting ) {
	$config[ $setting ] = 0;
}
update_option( 'orchard_page_cache_settings', $config );
global $wp_rewrite;
$wp_rewrite->set_permalink_structure( '/%category%/%postname%/' );
get_taxonomy( 'category' )->add_rewrite_rules();

function orchard_test_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
function orchard_test_epoch() {
	return get_option( 'orchard_page_cache_epoch' );
}
function orchard_test_post( $type, $status = 'publish', $parent = 0 ) {
	$id = wp_insert_post( array( 'post_type' => $type, 'post_title' => wp_generate_uuid4(), 'post_status' => $status, 'post_parent' => $parent ), true );
	orchard_test_expect( is_int( $id ) && $id > 0, 'Could not create ' . $type );
	return $id;
}
foreach ( array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles' ) as $type ) {
	$epoch = orchard_test_epoch();
	$id = orchard_test_post( $type, 'draft' );
	orchard_test_expect( orchard_test_epoch() === $epoch, "$type draft caused a full purge" );
	foreach ( array( 'publish', 'draft', 'publish' ) as $status ) {
		wp_update_post( array( 'ID' => $id, 'post_status' => $status ) );
		orchard_test_expect( orchard_test_epoch() !== $epoch, "$type transition to $status missed a purge" );
		$epoch = orchard_test_epoch();
	}
	wp_update_post( array( 'ID' => $id, 'post_content' => 'Updated shared content' ) );
	orchard_test_expect( orchard_test_epoch() !== $epoch, "$type content edit missed a purge" );
	$epoch = orchard_test_epoch();
	$epoch_at_delete = null;
	$observe_delete = static function ( $deleted_id ) use ( $id, &$epoch_at_delete ) {
		if ( $id === $deleted_id ) {
			$epoch_at_delete = orchard_test_epoch();
		}
	};
	add_action( 'deleted_post', $observe_delete, PHP_INT_MAX );
	wp_delete_post( $id, true );
	remove_action( 'deleted_post', $observe_delete, PHP_INT_MAX );
	orchard_test_expect( $epoch_at_delete && orchard_test_epoch() !== $epoch_at_delete, "$type deletion missed the purge after core cache cleanup" );
}

$parent = orchard_test_post( 'page' );
$child = orchard_test_post( 'page', 'publish', $parent );
$other = orchard_test_post( 'page' );
$epoch = orchard_test_epoch();
wp_update_post( array( 'ID' => $child, 'post_name' => wp_generate_uuid4() ) );
orchard_test_expect( orchard_test_epoch() === $epoch, 'Renaming a leaf caused a full purge' );
foreach ( array( array( 'post_name' => wp_generate_uuid4() ), array( 'post_parent' => $other ) ) as $change ) {
	$url = get_permalink( $child );
	wp_update_post( $change + array( 'ID' => $parent ) );
	orchard_test_expect( $url !== get_permalink( $child ) && orchard_test_epoch() !== $epoch, 'Descendant URL change missed a purge' );
	$epoch = orchard_test_epoch();
}
wp_delete_post( $parent, true );
orchard_test_expect( orchard_test_epoch() !== $epoch, 'Deleting a parent missed a purge' );

$article = orchard_test_post( 'post' );
$target = orchard_test_post( 'post' );
$comment = wp_insert_comment( array( 'comment_post_ID' => $article, 'comment_approved' => 1, 'comment_content' => 'Public comment' ) );
$epoch = orchard_test_epoch();
$urls = array( get_permalink( $article ), get_permalink( $target ) );
$revisions = array_map( 'orchard_page_cache_revision', $urls );
wp_update_comment( array( 'comment_ID' => $comment, 'comment_post_ID' => $target ) );
foreach ( $urls as $i => $url ) {
	orchard_test_expect( orchard_page_cache_revision( $url ) !== $revisions[ $i ], 'Moving a comment missed an article' );
}
$cat = wp_insert_term( wp_generate_uuid4(), 'category' );
wp_set_object_terms( $article, array( (int) $cat['term_id'] ), 'category' );
$old_url = get_permalink( $article );
$archive = get_category_link( $cat['term_id'] );
$old_rev = orchard_page_cache_revision( $old_url );
$archive_rev = orchard_page_cache_revision( $archive );
wp_remove_object_terms( $article, (int) $cat['term_id'], 'category' );
orchard_test_expect( get_permalink( $article ) !== $old_url && orchard_page_cache_revision( $old_url ) !== $old_rev, 'Term removal missed the former permalink' );
orchard_test_expect( orchard_page_cache_revision( $archive ) !== $archive_rev, 'Term removal missed the former archive' );
orchard_test_expect( orchard_test_epoch() === $epoch, 'A comment move or term removal caused a full purge' );

// Appending an older category can change the permalink without removing any terms.
$lower = wp_insert_term( wp_generate_uuid4(), 'category' );
$higher = wp_insert_term( wp_generate_uuid4(), 'category' );
wp_set_object_terms( $article, array( (int) $higher['term_id'] ), 'category' );
$old_url = get_permalink( $article );
$old_rev = orchard_page_cache_revision( $old_url );
wp_add_object_terms( $article, array( (int) $lower['term_id'] ), 'category' );
orchard_test_expect( get_permalink( $article ) !== $old_url && orchard_page_cache_revision( $old_url ) !== $old_rev, 'Category append missed the former permalink' );

// A field handler can fail after the REST controller has already saved the post.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( $admins[0] );
rest_get_server();
register_rest_field( 'post', 'orchard_test_field', array(
	'schema' => array( 'type' => 'string' ),
	'update_callback' => static function () { return new WP_Error( 'fixture_write_failure', 'Fixture write failed' ); },
) );
$url = get_permalink( $article );
$archive = get_category_link( $lower['term_id'] );
$revisions = array_map( 'orchard_page_cache_revision', array( $url, $archive ) );
$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $article );
$request->set_body_params( array( 'status' => 'private', 'orchard_test_field' => 'fixture' ) );
$enable_edge = static function ( $settings ) { $settings['edge'] = 1; return $settings; };
add_filter( 'option_orchard_page_cache_settings', $enable_edge );
$response = rest_do_request( $request );
remove_filter( 'option_orchard_page_cache_settings', $enable_edge );
wp_set_current_user( 0 );
orchard_test_expect( $response->is_error() && $response->as_error()->get_error_code() === 'fixture_write_failure', 'REST did not reach the failing field handler' );
orchard_test_expect( get_post_status( $article ) === 'private', 'REST did not commit the post update' );
foreach ( array( $url, $archive ) as $i => $affected ) {
	orchard_test_expect( orchard_page_cache_revision( $affected ) !== $revisions[ $i ], 'Partial save missed a disk revision' );
	orchard_test_expect( (bool) get_option( orchard_page_cache_job_name( 'purge', $affected ) ), 'Partial save missed an edge purge' );
}

update_option( 'wp_attachment_pages_enabled', '1' );
foreach ( array( 'post', 'page' ) as $type ) {
	$parent = orchard_test_post( $type );
	$attachment = wp_insert_attachment( array( 'post_title' => wp_generate_uuid4(), 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ), false, $parent );
	$old_url = get_attachment_link( $attachment );
	$revision = orchard_page_cache_revision( $old_url );
	wp_update_post( array( 'ID' => $parent, 'post_name' => wp_generate_uuid4() ) );
	$new_url = get_attachment_link( $attachment );
	orchard_test_expect( $old_url !== $new_url && orchard_page_cache_revision( $old_url ) !== $revision && orchard_page_cache_revision( $new_url ) !== '', 'Rename missed an attachment page' );
	$revision = orchard_page_cache_revision( $new_url );
	wp_update_post( array( 'ID' => $parent, 'post_status' => 'private' ) );
	orchard_test_expect( orchard_page_cache_revision( $new_url ) !== $revision, 'Visibility change missed an attachment page' );
	wp_update_post( array( 'ID' => $parent, 'post_status' => 'publish' ) );
	$revision = orchard_page_cache_revision( $new_url );
	wp_delete_post( $parent, true );
	$moved_url = get_attachment_link( $attachment );
	orchard_test_expect( $moved_url !== $new_url && orchard_page_cache_revision( $new_url ) !== $revision && orchard_page_cache_revision( $moved_url ) !== '', 'Parent deletion missed a reparented attachment' );
}

$protected = orchard_test_post( 'post' );
wp_update_post( array( 'ID' => $protected, 'post_password' => 'fixture' ) );
wp_set_object_terms( $protected, (int) $higher['term_id'], 'category' );
$listing = get_category_link( $higher['term_id'] );
$url = get_permalink( $protected );
orchard_test_expect( ! in_array( $url, orchard_page_cache_post_urls( $protected ), true ), 'Protected permalink entered the warm list' );
$revision = orchard_page_cache_revision( $listing );
wp_update_post( array( 'ID' => $protected, 'post_title' => 'Updated protected title' ) );
orchard_test_expect( orchard_page_cache_revision( $listing ) !== $revision, 'Protected title change missed its listing' );
$revision = orchard_page_cache_revision( $listing );
wp_delete_post( $protected, true );
orchard_test_expect( orchard_page_cache_revision( $listing ) !== $revision, 'Protected post deletion missed its listing' );

WP_CLI::success( 'Cache invalidation regression checks passed, including partial REST saves and attachment pages.' );
