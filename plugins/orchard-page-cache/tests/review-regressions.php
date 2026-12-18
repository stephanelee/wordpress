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

$source = orchard_test_post( 'page' );
$source_url = get_permalink( $source );
$reader = home_url( '/excerpt-reader/' );
$exclude_source = static function ( $settings ) use ( $source_url ) {
	$settings['exclusions'] = wp_parse_url( $source_url, PHP_URL_PATH );
	return $settings;
};
add_filter( 'option_orchard_page_cache_settings', $exclude_source );
orchard_test_expect( ! orchard_page_cache_url( $source_url ), 'Source should be excluded' );
orchard_page_cache_register_dependency( orchard_test_epoch(), $source_url, $reader, orchard_page_cache_revision( $reader ) );
wp_update_post( array( 'ID' => $source, 'post_excerpt' => 'Changed excerpt' ) );
remove_filter( 'option_orchard_page_cache_settings', $exclude_source );
orchard_test_expect( '' !== orchard_page_cache_revision( $reader ), 'Excluded source missed its reader' );

$serial = new ReflectionMethod( 'Orchard_Page_Delivery', 'observe_meta_serial' );
$current = new ReflectionMethod( 'Orchard_Page_Delivery', 'meta_serials_unchanged' );
if ( PHP_VERSION_ID < 80100 ) {
	$serial->setAccessible( true );
	$current->setAccessible( true );
}
$serial->invoke( null, 'render' );
orchard_test_expect( $current->invoke( null ), 'New render should be current' );
orchard_test_post( 'post' );
orchard_test_expect( ! $current->invoke( null ), 'A render started before publication remained current' );

$epoch = orchard_test_epoch();
$fail_lookup = static function ( $sql ) {
	return false !== strpos( $sql, 'SELECT child.option_value' ) ? '' : $sql;
};
add_filter( 'query', $fail_lookup );
orchard_page_cache_invalidate_urls( array( $reader ) );
remove_filter( 'query', $fail_lookup );
orchard_test_expect( $epoch !== orchard_test_epoch(), 'A failed dependency lookup left old readers active' );

// Simulate a failed revision write without breaking the options table used for full invalidation.
$epoch = orchard_test_epoch();
$url = home_url( '/failed-revision/' );
$revision_name = orchard_page_cache_revision_name( $epoch, $url );
$fail_revision = static function ( $sql ) use ( $revision_name ) {
	return 0 === strpos( $sql, 'REPLACE INTO' ) && false !== strpos( $sql, $revision_name ) ? '' : $sql;
};
add_filter( 'query', $fail_revision );
try {
	orchard_page_cache_invalidate_urls( array( $url ) );
} finally {
	remove_filter( 'query', $fail_revision );
}
orchard_test_expect( orchard_test_epoch() !== $epoch, 'A failed URL revision left the old epoch active' );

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
	orchard_test_expect( (bool) orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', $affected ) ), 'Partial save missed an edge purge' );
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

// Old entries have no dependencies for term, comment or user metadata.
$epoch = orchard_test_epoch();
update_option( 'orchard_pc_release', '1.2.19' );
orchard_page_cache_upgrade();
orchard_test_expect( orchard_test_epoch() !== $epoch && ORCHARD_CACHE_RELEASE === get_option( 'orchard_pc_release' ),
	'Upgrading left entries built with the old dependency model active' );

// An option panel can opt into a refresh on creation, update and removal.
add_filter( 'orchard_page_cache_invalidating_options', static function ( $names ) {
	$names[] = 'orchard_fixture_theme_panel';
	return $names;
} );
$epoch = orchard_test_epoch();
add_option( 'orchard_fixture_unrelated', 1 );
orchard_test_expect( $epoch === orchard_test_epoch(), 'Unrelated option changed the epoch' );
foreach ( array( 'add_option', 'update_option', 'delete_option' ) as $operation ) {
	if ( 'delete_option' === $operation ) {
		delete_option( 'orchard_fixture_theme_panel' );
	} else {
		$operation( 'orchard_fixture_theme_panel', $operation );
	}
	orchard_test_expect( $epoch !== orchard_test_epoch(), "Theme panel $operation missed a refresh" );
	$epoch = orchard_test_epoch();
}
delete_option( 'orchard_fixture_unrelated' );

// Business-only updates keep public pages warm. Public author changes and product metadata refresh them.
$article = orchard_test_post( 'post' );
$customer = wp_insert_user( array( 'user_login' => wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$url = get_permalink( $article );
$revision = orchard_page_cache_revision( $url );
$epoch = orchard_test_epoch();
wp_update_user( array( 'ID' => $customer, 'display_name' => 'Customer only' ) );
update_user_meta( $customer, 'billing_city', 'Ottawa' );
update_post_meta( $article, 'post_views_count', 42 );
orchard_test_expect( $epoch === orchard_test_epoch() && $revision === orchard_page_cache_revision( $url ), 'Customer profile or counter invalidated unrelated pages' );
update_post_meta( $article, '_stock', 4 );
orchard_test_expect( $revision !== orchard_page_cache_revision( $url ), 'Stock change left public pages stale' );
$revision = orchard_page_cache_revision( $url );
add_filter( 'orchard_page_cache_meta_invalidates', '__return_true' );
update_post_meta( $article, 'post_views_count', 43 );
remove_filter( 'orchard_page_cache_meta_invalidates', '__return_true' );
orchard_test_expect( $revision !== orchard_page_cache_revision( $url ), 'Counter opt-in did not refresh its post' );
wp_update_post( array( 'ID' => $article, 'post_author' => $customer ) );
foreach ( array( 'display_name', 'description' ) as $field ) {
	$revision = orchard_page_cache_revision( $url );
	$epoch = orchard_test_epoch();
	wp_update_user( array( 'ID' => $customer, $field => wp_generate_uuid4() ) );
	orchard_test_expect( $revision !== orchard_page_cache_revision( $url ) && $epoch === orchard_test_epoch(), 'Public author changes should refresh by URL' );
}

orchard_test_expect( orchard_page_cache_early_path_matches( '/news/article/', "/news/*" ) &&
	! orchard_page_cache_early_path_matches( '/newsroom/article/', '/news/*' ) &&
	! orchard_page_cache_early_path_matches( '/anywhere/', '/*' ), 'Early section boundary failed' );
// An unrelated landing page stays out of the edge queue after a meta edit.
$unrelated = home_url( '/unrelated-landing/' );
$index_url = home_url( '/' );
$row = orchard_page_cache_job_name( 'purge', $index_url );
$before = orchard_page_cache_index_get( $row );
$epoch = orchard_test_epoch();
$wanted = get_option( 'orchard_page_cache_edge_wanted' );
add_filter( 'option_orchard_page_cache_settings', $enable_edge );
update_post_meta( $article, '_price', '3.50' );
orchard_test_expect( $before === orchard_page_cache_index_get( $row ) && orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', $url ) ), 'Post meta caused an unrelated front-page purge or missed its post' );
$count_reader = home_url( '/category-counts/' );
$any_reader = home_url( '/all-counts/' );
orchard_page_cache_register_dependency( $epoch, 'term-list/category', $count_reader );
orchard_page_cache_register_dependency( $epoch, 'term-list/', $any_reader );
wp_update_term_count_now( array( $cat['term_taxonomy_id'] ), 'category' );
foreach ( array( $count_reader, $any_reader ) as $reader ) {
	orchard_test_expect( orchard_page_cache_revision( $reader ) !== '', 'Term recount missed a listing' );
}
$term_reader = home_url( '/ordered-categories/' );
orchard_page_cache_register_dependency( $epoch, 'term-list/category', $term_reader );
update_term_meta( $cat['term_id'], 'order', 42 );
foreach ( array( $archive, $term_reader ) as $affected ) {
	orchard_test_expect( orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', $affected ) ), 'Term ordering missed an edge URL' );
}
$comment_url = get_permalink( $target );
$comment_job = orchard_page_cache_job_name( 'purge', $comment_url );
$previous = orchard_page_cache_index_get( $comment_job );
update_comment_meta( $comment, 'rating', '5' );
orchard_test_expect( $previous !== orchard_page_cache_index_get( $comment_job ), 'Approved rating update missed its post at the edge' );
wp_update_user( array( 'ID' => $customer, 'display_name' => 'New public byline' ) );
orchard_test_expect( orchard_test_epoch() === $epoch && get_option( 'orchard_page_cache_edge_wanted' ) === $wanted &&
	! orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', $unrelated ) ), 'Profile edit queued a full or unrelated purge' );
remove_filter( 'option_orchard_page_cache_settings', $enable_edge );
$post_serial = get_option( 'orchard_pc_meta_serial' );
$term_serial = get_option( 'orchard_pc_meta_serial_term' );
$term_private_serial = get_option( 'orchard_pc_meta_serial_term_private' );
$user_serial = get_option( 'orchard_pc_meta_serial_user' );
$user_private_serial = get_option( 'orchard_pc_meta_serial_user_private' );
$term_revision = orchard_page_cache_revision( $term_reader );
$list_epoch = orchard_test_epoch();
$token_reader = home_url( '/session-reader/' );
$profile_reader = home_url( '/profile-reader/' );
orchard_page_cache_register_dependency( $list_epoch, 'user/meta/' . $customer . '/session_tokens', $token_reader );
orchard_page_cache_register_dependency( $list_epoch, 'user/meta/' . $customer . '/', $profile_reader );
$user_query_reader = home_url( '/user-query-reader/' );
orchard_page_cache_register_dependency( $list_epoch, 'user/meta-query/', $user_query_reader );
$token_revision = orchard_page_cache_revision( $token_reader );
$profile_revision = orchard_page_cache_revision( $profile_reader );
$user_query_revision = orchard_page_cache_revision( $user_query_reader );
// Yoast writes this per-site dashboard option during authenticated REST request shutdown.
add_filter( 'option_orchard_page_cache_settings', $enable_edge );
$profile_job = orchard_page_cache_job_name( 'purge', $profile_reader );
$old_job = orchard_page_cache_index_get( $profile_job );
update_user_option( $customer, 'yoast_notifications', array( 'first' ) );
update_user_option( $customer, 'yoast_notifications', array( 'second' ) );
delete_user_option( $customer, 'yoast_notifications' );
orchard_test_expect( orchard_page_cache_revision( $profile_reader ) === $profile_revision &&
	orchard_page_cache_revision( $user_query_reader ) === $user_query_revision &&
	orchard_page_cache_index_get( $profile_job ) === $old_job, 'Yoast dashboard notifications purged public author readers' );
add_filter( 'orchard_page_cache_meta_invalidates', '__return_true' );
update_user_option( $customer, 'yoast_notifications', array( 'public fixture' ) );
remove_filter( 'orchard_page_cache_meta_invalidates', '__return_true' );
orchard_test_expect( orchard_page_cache_revision( $profile_reader ) !== $profile_revision &&
	orchard_page_cache_index_get( $profile_job ) !== $old_job, 'Explicit notification reader opt-in did not purge' );
remove_filter( 'option_orchard_page_cache_settings', $enable_edge );
$profile_revision = orchard_page_cache_revision( $profile_reader );
$user_query_revision = orchard_page_cache_revision( $user_query_reader );
$user_serial = get_option( 'orchard_pc_meta_serial_user' );
update_term_meta( $cat['term_id'], 'product_count_product_cat', 7 );
update_user_meta( $customer, 'session_tokens', array( wp_generate_uuid4() => array() ) );
orchard_test_expect( orchard_page_cache_revision( $term_reader ) === $term_revision && orchard_test_epoch() === $list_epoch,
	'Private term or user metadata refreshed term listings or the whole cache' );
orchard_test_expect( orchard_page_cache_revision( $token_reader ) !== $token_revision &&
	get_option( 'orchard_pc_meta_serial_user_private' ) !== $user_private_serial &&
	get_option( 'orchard_pc_meta_serial_user' ) === $user_serial &&
	get_option( 'orchard_pc_meta_serial_term_private' ) !== $term_private_serial &&
	get_option( 'orchard_pc_meta_serial_term' ) === $term_serial,
	'Private user/term metadata rotated the public serial or missed its private serial' );
orchard_test_expect( orchard_page_cache_revision( $profile_reader ) !== $profile_revision && orchard_page_cache_revision( $user_query_reader ) !== $user_query_revision,
	'Private user metadata left a whole-object or wildcard query reader stale' );
$user_serial = get_option( 'orchard_pc_meta_serial_user' );
$profile_revision = orchard_page_cache_revision( $profile_reader );
update_user_meta( $customer, 'directory-settings', wp_generate_uuid4() );
orchard_test_expect( orchard_page_cache_revision( $profile_reader ) !== $profile_revision, 'A plugin settings field was treated as private' );
delete_metadata( 'user', 0, 'session_tokens', '', true );
orchard_test_expect( orchard_test_epoch() !== $list_epoch, 'Deleting a private key across all users left its readers stale' );
$user_serial = get_option( 'orchard_pc_meta_serial_user' );
update_user_meta( $customer, 'nickname', wp_generate_uuid4() );
orchard_test_expect( get_option( 'orchard_pc_meta_serial_user' ) !== $user_serial && get_option( 'orchard_pc_meta_serial' ) === $post_serial,
	'User metadata rotated the post metadata serial' );
$all_terms_reader = home_url( '/all-categories/' );
orchard_page_cache_register_dependency( orchard_test_epoch(), 'term-list-all/category', $all_terms_reader );
$all_terms_revision = orchard_page_cache_revision( $all_terms_reader );
$term_revision = orchard_page_cache_revision( $term_reader );
$new_term = wp_insert_term( 'Empty ' . wp_generate_uuid4(), 'category' );
orchard_test_expect( orchard_page_cache_revision( $all_terms_reader ) !== $all_terms_revision && orchard_page_cache_revision( $term_reader ) === $term_revision,
	'A new term refreshed the wrong term listings' );
wp_delete_term( $new_term['term_id'], 'category' );
$observed = new ReflectionProperty( 'Orchard_Page_Delivery', 'observed' );
$observed->setAccessible( true );
$observed_serials = new ReflectionProperty( 'Orchard_Page_Delivery', 'meta_serials' );
$observed_serials->setAccessible( true );
$observed->setValue( null, array() );
$observed_serials->setValue( null, array() );
Orchard_Page_Delivery::observe_term_listing( (object) array( 'query_vars' => array( 'taxonomy' => array( 'category' ), 'object_ids' => array( $article ), 'hide_empty' => false ) ) );
orchard_test_expect( array() === $observed->getValue() && array() === $observed_serials->getValue(), 'Post term lookups registered a term listing' );
Orchard_Page_Delivery::observe_term_listing( (object) array( 'query_vars' => array( 'taxonomy' => array( 'category' ), 'hide_empty' => false ) ) );
orchard_test_expect( array( 'term-list/category', 'term-list-all/category' ) === array_keys( $observed->getValue() ) && array( 'term' ) === array_keys( $observed_serials->getValue() ),
	'A listing of empty terms missed its dependencies' );

// This first render has observed the listing but has no dependency row yet.
$context = array( 'url' => home_url( '/new-counts-' . wp_generate_uuid4() . '/' ), 'epoch' => orchard_test_epoch(), 'rev' => '' );
orchard_test_expect( orchard_page_cache_context_current( $context ), 'New listing should start current' );
$fail_term_serial = static function ( $sql ) {
	return 0 === strpos( $sql, 'UPDATE ' ) && false !== strpos( $sql, 'orchard_pc_meta_serial_term' ) ? '' : $sql;
};
add_filter( 'query', $fail_term_serial );
try {
	wp_update_term_count_now( array( $cat['term_taxonomy_id'] ), 'category' );
} finally {
	remove_filter( 'query', $fail_term_serial );
}
orchard_test_expect( $current->invoke( null ), 'Failed recount write unexpectedly changed the term serial' );
orchard_test_expect( orchard_test_epoch() !== $context['epoch'] && ! orchard_page_cache_context_current( $context ),
	'A failed term serial write left an in-flight listing publishable' );
$observed->setValue( null, array() );
$observed_serials->setValue( null, array() );

// A metadata edit fences renders that capture the new type serial after the write.
$serial->invoke( null, 'render' );
update_post_meta( $article, '_orchard_render_fence', 'changed' );
$serial->invoke( null, 'post' );
orchard_test_expect( ! $current->invoke( null ), 'A post metadata edit left a render started before publication current' );
$observed_serials->setValue( null, array() );

$epoch = orchard_test_epoch();
$post_serial_before = get_option( 'orchard_pc_meta_serial' );
$fail_post_serial = static function ( $sql ) {
	return 0 === strpos( $sql, 'UPDATE ' ) && false !== strpos( $sql, "'orchard_pc_meta_serial'" ) ? '' : $sql;
};
add_filter( 'query', $fail_post_serial );
try {
	update_post_meta( $article, '_orchard_failed_serial', '1.00' );
} finally {
	remove_filter( 'query', $fail_post_serial );
}
orchard_test_expect( get_option( 'orchard_pc_meta_serial' ) === $post_serial_before, 'Failed post serial write unexpectedly changed the serial' );
orchard_test_expect( orchard_test_epoch() !== $epoch, 'Failed post serial write did not fall back to a full invalidation' );

$page_for_serial = orchard_test_post( 'page' );
update_option( 'orchard_pc_meta_serial_page_content', wp_generate_uuid4(), false );
$page_serial_before = get_option( 'orchard_pc_meta_serial_page_content' );
$epoch = orchard_test_epoch();
$fail_page_serial = static function ( $sql ) {
	return 0 === strpos( $sql, 'UPDATE ' ) && false !== strpos( $sql, "'orchard_pc_meta_serial_page_content'" ) ? '' : $sql;
};
add_filter( 'query', $fail_page_serial );
try {
	wp_update_post( array( 'ID' => $page_for_serial, 'post_content' => 'Updated page body with a failed serial write' ) );
} finally {
	remove_filter( 'query', $fail_page_serial );
}
orchard_test_expect( get_option( 'orchard_pc_meta_serial_page_content' ) === $page_serial_before, 'Failed page content serial write unexpectedly changed the serial' );
orchard_test_expect( orchard_test_epoch() !== $epoch, 'Failed page content serial write did not fall back to a full invalidation' );

global $wpdb;
$draft = orchard_test_post( 'post', 'draft' );
$serial = get_option( 'orchard_pc_meta_serial' );
$epoch = orchard_test_epoch();
update_post_meta( $draft, '_price', '9.00' );
orchard_test_expect( get_option( 'orchard_pc_meta_serial' ) !== $serial, 'Draft metadata left overlapping renders cacheable' );
orchard_test_expect( orchard_test_epoch() === $epoch && ! orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', get_permalink( $draft ) ) ),
	'Draft metadata invalidated public pages' );
wp_delete_post( $draft, true );
register_post_type( 'orchard_internal', array( 'public' => false ) );
$internal = orchard_test_post( 'orchard_internal' );
$hours_page = home_url( '/opening-hours/' );
orchard_page_cache_register_dependency( orchard_test_epoch(), 'meta/' . $internal . '/', $hours_page );
$hours_revision = orchard_page_cache_revision( $hours_page );
$serial = get_option( 'orchard_pc_meta_serial' );
update_post_meta( $internal, 'opening_hours', '9:00-17:00' );
orchard_test_expect( orchard_page_cache_revision( $hours_page ) !== $hours_revision, 'Internal post metadata left its public reader cached' );
orchard_test_expect( get_option( 'orchard_pc_meta_serial' ) !== $serial, 'Published internal metadata left overlapping renders cacheable' );
orchard_test_expect( orchard_test_epoch() === $epoch && ! orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', get_permalink( $internal ) ) ),
	'Internal post metadata purged beyond its readers' );
$empty_listing = home_url( '/featured-records/' );
orchard_page_cache_register_dependency( orchard_test_epoch(), 'meta-query/orchard_featured', $empty_listing );
$listing_revision = orchard_page_cache_revision( $empty_listing );
update_post_meta( $internal, 'orchard_featured', 'yes' );
orchard_test_expect( orchard_page_cache_revision( $empty_listing ) !== $listing_revision, 'An empty listing missed its first internal match' );
wp_delete_post( $internal, true );
$internal_draft = orchard_test_post( 'orchard_internal', 'draft' );
$serial = get_option( 'orchard_pc_meta_serial' );
update_post_meta( $internal_draft, 'orchard_featured', 'yes' );
orchard_test_expect( get_option( 'orchard_pc_meta_serial' ) !== $serial, 'Draft internal metadata left overlapping renders cacheable' );
wp_delete_post( $internal_draft, true );
$enable_preload = static function ( $settings ) { $settings['preload'] = 1; $settings['recent_warm'] = 1; return $settings; };
add_filter( 'option_orchard_page_cache_settings', $enable_preload );
$recent_url = home_url( '/recent-landing/' );
update_option( 'orchard_pc_recent', array( $recent_url => time() ), true );
update_post_meta( $article, '_price', '4.25' );
remove_filter( 'option_orchard_page_cache_settings', $enable_preload );
orchard_test_expect( get_option( 'orchard_pc_meta_serial' ) !== $serial, 'Public metadata left the serial unchanged' );
orchard_test_expect( in_array( $wpdb->get_var( "SELECT autoload FROM $wpdb->options WHERE option_name = 'orchard_pc_meta_serial'" ), array( 'no', 'off' ), true ), 'Metadata serial is autoloaded' );
orchard_test_expect( ! orchard_page_cache_index_get( orchard_page_cache_job_name( 'warm', $recent_url ) ), 'Metadata change re-queued an unrelated recent page' );
orchard_test_expect( (bool) orchard_page_cache_index_get( orchard_page_cache_job_name( 'warm', $url ) ), 'Metadata change did not warm its post' );
delete_option( 'orchard_pc_recent' );

$context = array( 'url' => $url, 'epoch' => orchard_test_epoch(), 'rev' => orchard_page_cache_revision( $url ) );
$wpdb->delete( $wpdb->prefix . 'orchard_pc_index', array( 'option_name' => orchard_page_cache_job_name( 'purge', $url ) ) );
update_option( 'orchard_page_cache_edge_done', get_option( 'orchard_page_cache_edge_wanted', '' ), false );
orchard_page_cache_queue( 'purge', $unrelated );
orchard_test_expect( orchard_page_cache_context_current( $context, true ), 'An unrelated purge blocked edge caching' );
orchard_page_cache_queue( 'purge', $url );
orchard_test_expect( ! orchard_page_cache_context_current( $context, true ), 'A pending purge for this URL allowed edge caching' );

global $wpdb;
$option_count = static function () use ( $wpdb ) {
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options" );
};
$initial_count = $option_count();
for ( $n = 0; $n < 1100; ++$n ) {
	$bulk_url = home_url( '/bulk-' . $n . '/' );
	orchard_page_cache_queue( 'purge', $bulk_url );
	orchard_page_cache_index_set( orchard_page_cache_revision_name( $epoch, $bulk_url ), wp_generate_uuid4() );
}
orchard_test_expect( $option_count() === $initial_count, 'Bulk jobs or revisions spilled into wp_options' );
orchard_test_expect( orchard_page_cache_job_count( 'purge' ) < 500 && orchard_page_cache_full_pending(), 'A long purge queue did not become a full purge' );
$wanted = get_option( 'orchard_page_cache_edge_wanted' );
orchard_page_cache_queue( 'purge', home_url( '/after-full-purge/' ) );
orchard_test_expect( get_option( 'orchard_page_cache_edge_wanted' ) === $wanted && orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', home_url( '/after-full-purge/' ) ) ), 'A short queue escalated again' );
update_option( 'orchard_page_cache_edge_done', get_option( 'orchard_page_cache_edge_wanted' ), false );

$purge_job = static function ( $path ) {
	return orchard_page_cache_job_name( 'purge', home_url( $path ) );
};
$queue_purges = static function ( $prefix, $count ) {
	for ( $n = 0; $n < $count; ++$n ) {
		orchard_page_cache_queue( 'purge', home_url( "/$prefix-$n/" ) );
	}
};
$clear_purges = static function () use ( $wpdb ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_purge_' ) . '%' ) ); // phpcs:ignore
};
$small_limit = static function () { return 30; };
add_filter( 'orchard_page_cache_purge_limit', $small_limit );
try {
	$clear_purges();
	$queue_purges( 'interleave', 30 );
	$requeued_before = orchard_page_cache_index_get( $purge_job( '/interleave-0/' ) );
	$other_worker = static function () use ( $purge_job ) {
		orchard_page_cache_index_set( $purge_job( '/queued-meanwhile/' ), wp_json_encode( array( 'url' => home_url( '/queued-meanwhile/' ), 'token' => wp_generate_uuid4() ) ) );
		orchard_page_cache_index_set( $purge_job( '/interleave-0/' ), wp_json_encode( array( 'url' => home_url( '/interleave-0/' ), 'token' => wp_generate_uuid4() ) ) );
	};
	add_action( 'update_option_orchard_page_cache_edge_wanted', $other_worker );
	orchard_page_cache_queue( 'purge', home_url( '/trigger/' ) );
	remove_action( 'update_option_orchard_page_cache_edge_wanted', $other_worker );
	orchard_test_expect( orchard_page_cache_full_pending() && null === orchard_page_cache_index_get( $purge_job( '/interleave-1/' ) ), 'The covered URL purges were not replaced by a full purge' );
	orchard_test_expect( null !== orchard_page_cache_index_get( $purge_job( '/queued-meanwhile/' ) ), 'A purge queued after the full purge request was dropped' );
	$requeued_after = orchard_page_cache_index_get( $purge_job( '/interleave-0/' ) );
	orchard_test_expect( null !== $requeued_after && $requeued_after !== $requeued_before, 'A purge re-queued after the full purge request was dropped' );

	update_option( 'orchard_page_cache_edge_done', get_option( 'orchard_page_cache_edge_wanted' ), false );
	$clear_purges();
	$queue_purges( 'unsaved', 30 );
	$wanted = get_option( 'orchard_page_cache_edge_wanted' );
	$keep_wanted = static function () use ( $wanted ) { return $wanted; };
	add_filter( 'pre_update_option_orchard_page_cache_edge_wanted', $keep_wanted );
	orchard_page_cache_queue( 'purge', home_url( '/unsaved-trigger/' ) );
	remove_filter( 'pre_update_option_orchard_page_cache_edge_wanted', $keep_wanted );
	orchard_test_expect( 31 === orchard_page_cache_job_count( 'purge' ) && ! orchard_page_cache_full_pending(), 'URL purges were dropped although the full purge request was not saved' );
} finally {
	remove_filter( 'orchard_page_cache_purge_limit', $small_limit );
	$clear_purges();
	update_option( 'orchard_page_cache_edge_done', get_option( 'orchard_page_cache_edge_wanted' ), false );
}

$tokens = new ReflectionMethod( 'Orchard_Page_Delivery', 'has_token' );
if ( PHP_VERSION_ID < 80100 ) {
	$tokens->setAccessible( true );
}
$asset = 'orchard-page-cache/guest.js';
$mtime = filemtime( WP_PLUGIN_DIR . '/' . $asset );
$asset_url = plugins_url( $asset );
orchard_test_expect( ! $tokens->invoke( null, '<script src="' . $asset_url . '?ver=' . $mtime . '"></script>' ), 'Verified plugin timestamp blocked caching' );
orchard_test_expect( $tokens->invoke( null, '<script src="' . $asset_url . '?ver=' . ( $mtime + 1 ) . '"></script>' ), 'Unverified asset token was accepted' );
$uploads = wp_get_upload_dir();
$generated = 'orchard-test-' . wp_generate_uuid4() . '.css';
file_put_contents( $uploads['basedir'] . '/' . $generated, 'body{}' );
try {
	$generated_mtime = filemtime( $uploads['basedir'] . '/' . $generated );
	$generated_url = $uploads['baseurl'] . '/' . $generated;
	orchard_test_expect( ! $tokens->invoke( null, '<link rel="stylesheet" href="' . $generated_url . '?ver=' . $generated_mtime . '">' ), 'Verified uploads timestamp blocked caching' );
	orchard_test_expect( $tokens->invoke( null, '<link rel="stylesheet" href="' . $generated_url . '?ver=' . ( $generated_mtime + 1 ) . '">' ), 'Unverified uploads token was accepted' );
} finally {
	wp_delete_file( $uploads['basedir'] . '/' . $generated );
}
orchard_test_expect( $tokens->invoke( null, '<p>Ready</p><!-- guest 9f86d081e4 -->' ), 'A nonce-shaped value in a comment was shared' );
foreach ( array( '<input type="hidden" name="check" value="4821937465">', '<script>var check = "4821937465";</script>', '<div data-check="4821937465"></div>' ) as $fragment ) {
	orchard_test_expect( $tokens->invoke( null, $fragment ), 'A decimal token in an unlabelled context was shared' );
}
orchard_test_expect( ! $tokens->invoke( null, '<script type="application/ld+json">{"faxNumber":"4165551235","phone":"4165551236","time":1733312345}</script><p data-phone="4165551234" data-time="1733312345">Hours</p>' ),
	'Published phone numbers or times blocked caching' );
orchard_test_expect( ! orchard_page_cache_public_path( '/shop/checkout/', '' ) && orchard_page_cache_public_path( '/contact/', '' ), 'Origin route protection changed' );
$rules = orchard_page_cache_rule_specs( array_merge( orchard_page_cache_settings(), array( 'all_public_routes' => 1 ) ) );
orchard_test_expect( strpos( $rules['public']['expression'], '/contact' ) !== false, 'Missing additional Cloudflare contact exclusion' );

$path = get_temp_dir() . 'orchard-' . wp_generate_uuid4();
$option = 'orchard_test_managed_hash';
$source = $path . '-source';
file_put_contents( $source, 'first' );
$deny = static function ( $allowed, $context ) {
	return 'orchard_page_cache_integrations' === $context ? false : $allowed;
};
try {
	add_filter( 'file_mod_allowed', $deny, 10, 2 );
	orchard_page_cache_managed_file( $path, $source, true, $option );
	orchard_test_expect( ! file_exists( $path ) && ! get_option( $option ), 'Policy allowed integration creation' );
	remove_filter( 'file_mod_allowed', $deny, 10 );
	orchard_page_cache_managed_file( $path, $source, true, $option );
	add_filter( 'file_mod_allowed', $deny, 10, 2 );
	file_put_contents( $source, 'second' );
	orchard_page_cache_managed_file( $path, $source, true, $option );
	orchard_page_cache_managed_file( $path, '', false, $option );
	orchard_test_expect( file_get_contents( $path ) === 'first' && get_option( $option ) === hash( 'sha256', 'first' ), 'Blocked update or removal lost file ownership' );
	file_put_contents( $path, 'administrator replacement' );
	orchard_page_cache_managed_file( $path, '', false, $option );
	orchard_test_expect( file_get_contents( $path ) === 'administrator replacement' && ! get_option( $option ), 'Cleanup did not preserve the replacement file' );
} finally {
	remove_filter( 'file_mod_allowed', $deny, 10 );
	wp_delete_file( $path );
	wp_delete_file( $source );
	delete_option( $option );
}

$uniform_locale = new ReflectionMethod( 'Orchard_Page_Delivery', 'uniform_locale' );
$delivery_state = static function ( $name, $value ) {
	$property = new ReflectionProperty( 'Orchard_Page_Delivery', $name );
	if ( PHP_VERSION_ID < 80100 ) {
		$property->setAccessible( true );
	}
	$property->setValue( null, $value );
};
if ( PHP_VERSION_ID < 80100 ) {
	$uniform_locale->setAccessible( true );
}
$delivery_state( 'settings', array( 'edge' => 1, 'early' => 0 ) );
$delivery_state( 'context', array( 'url' => home_url( '/negotiated-' . wp_generate_uuid4() . '/' ), 'epoch' => orchard_test_epoch() ) );
orchard_test_expect( true === $uniform_locale->invoke( null ), 'A default-language route was kept out of the edge cache' );
$negotiated = static function ( $negotiated, $path ) {
	return $negotiated || 0 === strpos( $path, '/negotiated-' );
};
add_filter( 'orchard_page_cache_negotiated_locale', $negotiated, 10, 2 );
orchard_test_expect( false === $uniform_locale->invoke( null ), 'A declared negotiated-locale route was offered to the edge before any other-language visit' );
remove_filter( 'orchard_page_cache_negotiated_locale', $negotiated, 10 );
$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
$early_before = (bool) get_option( 'orchard_pc_dropin_hash' );
orchard_page_cache_sync_early( true );
orchard_test_expect( hash_file( 'sha256', $dropin ) === hash_file( 'sha256', WP_PLUGIN_DIR . '/orchard-page-cache/drop-ins/advanced-cache.php' ), 'Installed drop-in differs from bundled file' );
try {
	add_filter( 'file_mod_allowed', $deny, 10, 2 );
	$failed = orchard_page_cache_remove_integrations();
	orchard_test_expect( isset( $failed[ $dropin ] ) && 'orchard_pc_dropin_hash' === $failed[ $dropin ], 'A stuck drop-in was not reported' );
	orchard_test_expect( false !== strpos( orchard_page_cache_cleanup_warning( $failed ), $dropin ), 'The cleanup warning did not name the stuck file' );
	remove_filter( 'file_mod_allowed', $deny, 10 );
	orchard_test_expect( ! isset( orchard_page_cache_remove_integrations()[ $dropin ] ) && ! file_exists( $dropin ), 'The drop-in was not removed once allowed' );
} finally {
	remove_filter( 'file_mod_allowed', $deny, 10 );
	orchard_page_cache_sync_early( $early_before );
}

$former_uploads = get_temp_dir() . 'orchard-former-uploads-' . wp_generate_uuid4();
$former_rule = $former_uploads . '/.htaccess';
$former_option = 'orchard_pc_static_' . hash( 'sha256', $former_uploads );
wp_mkdir_p( $former_uploads );
$status_before = get_option( 'orchard_pc_static_status', array() );
try {
	file_put_contents( $former_rule, '# former rule' );
	update_option( $former_option, hash_file( 'sha256', $former_rule ) );
	update_option( 'orchard_pc_static_status', array( $former_uploads => 'Installed.' ), false );
	add_filter( 'file_mod_allowed', $deny, 10, 2 );
	$kept = orchard_page_cache_keep_cleanup_record( orchard_page_cache_remove_integrations() );
	remove_filter( 'file_mod_allowed', $deny, 10 );
	orchard_test_expect( in_array( $former_option, $kept, true ) && in_array( 'orchard_pc_static_status', $kept, true ), 'Uninstall would discard the record of a stuck rule' );
	orchard_test_expect( in_array( $former_uploads, orchard_page_cache_previous_static_directories(), true ), 'A reinstall cannot find the former uploads directory' );
	orchard_test_expect( ! isset( orchard_page_cache_remove_integrations()[ $former_rule ] ) && ! file_exists( $former_rule ), 'A reinstall did not remove the former uploads rule' );
} finally {
	remove_filter( 'file_mod_allowed', $deny, 10 );
	wp_delete_file( $former_rule );
	rmdir( $former_uploads );
	delete_option( $former_option );
	update_option( 'orchard_pc_static_status', $status_before, false );
}

$early_before = (bool) get_option( 'orchard_pc_dropin_hash' );
orchard_page_cache_sync_early( true );
$as_ajax = static function () {
	return true;
};
$stop_response = static function () {
	return static function () {
		throw new RuntimeException( 'stopped' );
	};
};
add_filter( 'file_mod_allowed', $deny, 10, 2 );
add_filter( 'wp_doing_ajax', $as_ajax );
add_filter( 'wp_die_ajax_handler', $stop_response );
ob_start();
try {
	orchard_page_cache_settle_failed_cleanup( 'orchard-page-cache/orchard-page-cache.php', orchard_page_cache_remove_integrations(), false );
	$stopped = false;
} catch ( RuntimeException $e ) {
	$stopped = 'stopped' === $e->getMessage();
} finally {
	$reply = json_decode( (string) ob_get_clean(), true );
	remove_filter( 'file_mod_allowed', $deny, 10 );
	remove_filter( 'wp_doing_ajax', $as_ajax );
	remove_filter( 'wp_die_ajax_handler', $stop_response );
}
orchard_test_expect( $stopped && false === ( $reply['success'] ?? null ) && false !== strpos( $reply['data']['errorMessage'] ?? '', $dropin ), 'Plugins screen deletion did not report the stuck drop-in' );
orchard_test_expect( (bool) get_option( 'orchard_pc_dropin_hash' ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'orchard_pc_index' ) ), 'A stopped deletion discarded state needed to retry it' );
orchard_page_cache_sync_early( $early_before );

$enable_recent = static function ( $settings ) { $settings['recent_warm'] = 1; return $settings; };
add_filter( 'option_orchard_page_cache_settings', $enable_recent );
try {
	global $wpdb;
	$clear_slots = static function () use ( $wpdb ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_recent_' ) . '%' ) ); // phpcs:ignore
	};
	$clear_slots();
	$visited = home_url( '/recent-fixture/?a=1|b' );
	orchard_page_cache_recent( $visited );
	$slot_values = static function () use ( $wpdb ) {
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_recent_' ) . '%' ) ); // phpcs:ignore
	};
	$first = $slot_values();
	orchard_page_cache_recent( $visited );
	orchard_test_expect( false === get_option( 'orchard_pc_recent' ) && 1 === count( $first ) && $first === $slot_values(), 'A recent visit wrote an option or was rewritten within 10 minutes' );
	orchard_test_expect( array( $visited ) === orchard_page_cache_recent_urls(), 'A recent visit is missing from the warm list' );
	$wpdb->update( $wpdb->prefix . 'orchard_pc_index', array( 'option_value' => sprintf( '%010d', time() - 2 * DAY_IN_SECONDS ) . '|' . $visited ),
		array( 'option_value' => $first[0] ) );
	orchard_test_expect( array() === orchard_page_cache_recent_urls(), 'A visit older than a day is still warmed' );
	$clear_slots();
	for ( $i = 0; $i < 3000; ++$i ) {
		orchard_page_cache_recent( home_url( '/recent-many/' . $i . '/' ) );
	}
	$stored = count( $slot_values() );
	orchard_test_expect( $stored > 24 && $stored <= 64, "3000 distinct visits stored $stored rows instead of a bounded set" );
	$reads = array();
	$capture = static function ( $sql ) use ( &$reads ) {
		$reads[] = $sql;
		return $sql;
	};
	add_filter( 'query', $capture );
	$recent_urls = orchard_page_cache_recent_urls();
	remove_filter( 'query', $capture );
	orchard_test_expect( 1 === count( $reads ) && false === stripos( $reads[0], 'LIKE' ) && false === stripos( $reads[0], 'ORDER BY' ),
		'Reading recent visits did more than one bounded lookup' );
	orchard_test_expect( 24 === count( $recent_urls ) && count( array_unique( $recent_urls ) ) === 24, 'The warm list is not 24 distinct recent URLs' );
	$clear_slots();
} finally {
	remove_filter( 'option_orchard_page_cache_settings', $enable_recent );
}
$writer = wp_insert_user( array( 'user_login' => wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
$written = array();
for ( $i = 0; $i < 51; ++$i ) {
	$written[] = wp_insert_post( array( 'post_title' => "Batch $i", 'post_status' => 'publish', 'post_author' => $writer ) );
}
$first_url = get_permalink( $written[0] );
$last_url = get_permalink( $written[50] );
$first_rev = orchard_page_cache_revision( $first_url );
$last_rev = orchard_page_cache_revision( $last_url );
$second_last_url = get_permalink( $written[49] );
$second_last_rev = orchard_page_cache_revision( $second_last_url );
orchard_page_cache_author_changed( $writer );
$next = array( (int) $writer, '', $written[49] );
orchard_test_expect( $first_rev !== orchard_page_cache_revision( $first_url ) && $second_last_rev !== orchard_page_cache_revision( $second_last_url ) &&
	$last_rev === orchard_page_cache_revision( $last_url ), 'The first author batch did not stop at 50 posts' );
orchard_test_expect( false !== wp_next_scheduled( 'orchard_page_cache_author_batch', $next ), 'The next author batch was not scheduled after the highest processed post' );
wp_update_post( array( 'ID' => $written[3], 'post_status' => 'draft' ) );
$last_rev = orchard_page_cache_revision( $last_url );
do_action_ref_array( 'orchard_page_cache_author_batch', $next );
orchard_test_expect( $last_rev !== orchard_page_cache_revision( $last_url ), 'A post skipped when an earlier post left the author batch' );
orchard_test_expect( false === wp_next_scheduled( 'orchard_page_cache_author_batch', array( (int) $writer, '', $written[50] ) ), 'A short author batch scheduled another' );
wp_unschedule_hook( 'orchard_page_cache_author_batch' );
foreach ( $written as $post_id ) {
	wp_delete_post( $post_id, true );
}
if ( ! orchard_page_cache_credentials() ) {
	$stuck = home_url( '/stuck-purge/' );
	update_option( 'orchard_page_cache_edge_wanted', wp_generate_uuid4(), false );
	orchard_page_cache_index_set( orchard_page_cache_job_name( 'purge', $stuck ), wp_json_encode( array( 'url' => $stuck ) ) );
	add_filter( 'option_orchard_page_cache_settings', $enable_edge );
	orchard_page_cache_purge_edge();
	remove_filter( 'option_orchard_page_cache_settings', $enable_edge );
	orchard_test_expect( orchard_page_cache_full_pending() && orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', $stuck ) ), 'An enabled integration dropped its pending purge' );
	delete_option( 'orchard_page_cache_edge_retry' );
	wp_clear_scheduled_hook( 'orchard_page_cache_purge_edge' );
	orchard_page_cache_purge_edge();
	orchard_test_expect( orchard_page_cache_full_pending() && orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', $stuck ) ), 'A purge without credentials was dropped instead of kept for later' );
	orchard_test_expect( 'Purge paused until Cloudflare credentials are restored.' === get_option( 'orchard_page_cache_edge_error' ), 'The paused purge left no status' );
	orchard_test_expect( false === wp_next_scheduled( 'orchard_page_cache_purge_edge' ), 'A paused purge kept scheduling retries' );

	$warm_url = home_url( '/' );
	orchard_page_cache_queue( 'warm', $warm_url );
	orchard_page_cache_warm( true );
	orchard_test_expect( false !== strpos( (string) get_option( 'orchard_page_cache_warm_status' ), $warm_url ), 'Warming waited for a paused purge while the integration is off' );
	delete_option( 'orchard_pc_manual_warming' );
	orchard_page_cache_ack( (object) array( 'option_name' => orchard_page_cache_job_name( 'purge', $stuck ), 'option_value' => orchard_page_cache_index_get( orchard_page_cache_job_name( 'purge', $stuck ) ), 'indexed_row' => 1 ) );
	update_option( 'orchard_page_cache_edge_done', get_option( 'orchard_page_cache_edge_wanted' ), false );
	delete_option( 'orchard_page_cache_edge_error' );
}

$edge_copy = static function ( $response, $args, $url ) {
	return array( 'headers' => array( 'cf-cache-status' => 'HIT', 'x-orchard-cache' => 'HIT', 'content-type' => 'text/html' ),
		'body' => '<!DOCTYPE html><html><head><title>Edge</title></head><body>Cached at the edge</body></html>',
		'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
$edge_job = orchard_page_cache_job_name( 'warm', home_url( '/edge-served/' ) );
$wanted_before = get_option( 'orchard_page_cache_edge_wanted' );
update_option( 'orchard_page_cache_edge_wanted', wp_generate_uuid4(), false );
update_option( 'orchard_page_cache_edge_failures', 7, false );
add_filter( 'option_orchard_page_cache_settings', $enable_edge );
add_filter( 'pre_http_request', $edge_copy, 20, 3 );
try {
	orchard_page_cache_queue( 'warm', home_url( '/edge-served/' ) );
	orchard_page_cache_warm( true );
	$edge_state = json_decode( (string) orchard_page_cache_index_get( $edge_job ), true );
	orchard_test_expect( 1 === ( $edge_state['attempts'] ?? 0 ), 'A Cloudflare HIT was counted as an origin warm' );
	orchard_test_expect( 0 === strpos( (string) get_option( 'orchard_page_cache_warm_status' ), 'Retry pending' ), 'An edge-served warm did not schedule a retry' );
	for ( $attempt = 0; $attempt < 2; ++$attempt ) {
		$edge_state['due'] = 0;
		orchard_page_cache_index_set( $edge_job, wp_json_encode( $edge_state ) );
		orchard_page_cache_warm( true );
		$edge_state = json_decode( (string) orchard_page_cache_index_get( $edge_job ), true );
	}
	orchard_test_expect( ! orchard_page_cache_index_get( $edge_job ), 'Edge-served warm retries were not bounded' );
	orchard_test_expect( 0 === strpos( (string) get_option( 'orchard_page_cache_warm_status' ), 'Served by Cloudflare' ), 'An edge-served warm was reported as warmed' );
} finally {
	remove_filter( 'pre_http_request', $edge_copy, 20 );
	remove_filter( 'option_orchard_page_cache_settings', $enable_edge );
	update_option( 'orchard_page_cache_edge_wanted', $wanted_before, false );
	delete_option( 'orchard_page_cache_edge_failures' );
	delete_option( 'orchard_pc_manual_warming' );
	$wpdb->delete( $wpdb->prefix . 'orchard_pc_index', array( 'option_name' => $edge_job ) );
}
$leaf = orchard_page_cache_prepare_directory();
orchard_test_expect( is_string( $leaf ) && is_dir( $leaf ), 'The cache directory could not be prepared' );
if ( ! defined( 'ORCHARD_CACHE_DIR' ) ) {
	orchard_test_expect( dirname( $leaf, 2 ) === realpath( WP_CONTENT_DIR ) . '/cache/orchard-page-cache', 'Incorrect default cache root' );
	$old_root = WP_CONTENT_DIR . '/orchard-page-cache';
	$old_leaf = $old_root . '/' . basename( dirname( $leaf ) ) . '/disk_cache';
	orchard_test_expect( ! file_exists( $old_root ), 'Expected a fresh legacy cache fixture' );
	wp_mkdir_p( $old_leaf );
	chmod( $old_root, 0700 );
	chmod( dirname( $old_leaf ), 0700 );
	chmod( $old_leaf, 0700 );
	file_put_contents( $old_root . '/.htaccess', Orchard_Page_Store::GUARD );
	$old_body = $old_leaf . '/' . hash( 'sha256', 'old' ) . '.html';
	file_put_contents( $old_body, 'old' );
	file_put_contents( $old_leaf . '/keep.txt', 'administrator file' );
	Orchard_Page_Store::clean_old_default();
	orchard_test_expect( ! file_exists( $old_body ) && is_file( $old_leaf . '/keep.txt' ) && is_dir( $leaf ), 'Legacy cleanup affected the wrong files' );
	wp_delete_file( $old_leaf . '/keep.txt' );
	Orchard_Page_Store::clean_old_default();
	orchard_test_expect( ! file_exists( $old_root ), 'Empty legacy cache tree was left behind' );
}
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'plugins' );
wp_set_current_user( $admins[0] );
$guard = $leaf . '/.htaccess';
orchard_test_expect( ! file_exists( $guard ), 'Expected an inherited storage guard' );
try {
	file_put_contents( $guard, '# custom guard' );
	ob_start();
	orchard_page_cache_storage_notice();
	$notice = ob_get_clean();
	orchard_test_expect( false !== strpos( $notice, 'ORCHARD_CACHE_DIR' ) && '# custom guard' === file_get_contents( $guard ), 'Storage failure was silent or replaced an existing guard' );
} finally {
	wp_delete_file( $guard );
}
ob_start();
orchard_page_cache_storage_notice();
orchard_test_expect( '' === ob_get_clean(), 'Storage warning persisted after recovery' );
wp_set_current_user( 0 );

// A fresh variant can sit behind an expired or collected manifest with the same starting slot.
$ctx = array( 'url' => home_url( '/variant-fixture/' ), 'epoch' => wp_generate_uuid4(), 'rev' => '', 'variant' => 'aa' );
$key = '';
Orchard_Page_Store::lookup_variant( $ctx, 0, $key );
$first = $key;
orchard_test_expect( Orchard_Page_Store::write( $first, 'first', 'text/html', $ctx ), 'First variant write failed' );
$ctx['variant'] = 'ab';
Orchard_Page_Store::lookup_variant( $ctx, 0, $key );
$second = $key;
orchard_test_expect( $second !== $first && Orchard_Page_Store::write( $second, 'second', 'text/html', $ctx ), 'Colliding variant write failed' );
$manifest = $leaf . '/' . $first . '.json';
$expired = json_decode( file_get_contents( $manifest ), true );
$expired['at'] -= 120;
file_put_contents( $manifest, wp_json_encode( $expired ) );
foreach ( array( 'expired', 'removed' ) as $state ) {
	if ( 'removed' === $state ) {
		wp_delete_file( $manifest );
	}
	$entry = Orchard_Page_Store::lookup_variant( $ctx, 60, $key );
	orchard_test_expect( $second === $key && 'second' === ( $entry[0] ?? '' ), 'A ' . $state . ' slot hid a fresh variant' );
}
$ctx['variant'] = 'ac';
orchard_test_expect( false === Orchard_Page_Store::lookup_variant( $ctx, 60, $key ) && $first === $key, 'A miss did not select the first reusable slot' );

$old_home = get_option( 'home' );
file_put_contents( $leaf . '/notes.txt', 'not ours' );
try {
	update_option( 'home', $old_home . '/moved' );
	orchard_test_expect( ! is_file( $leaf . '/' . $second . '.json' ) && is_file( $leaf . '/notes.txt' ), 'Home change missed the old cache or removed a foreign file' );
	$moved = orchard_page_cache_prepare_directory();
	orchard_test_expect( $moved && $moved !== $leaf, 'New home reused its previous cache path' );
} finally {
	update_option( 'home', $old_home );
	wp_delete_file( $leaf . '/notes.txt' );
	orchard_page_cache_prepare_directory();
}
try {
	file_put_contents( $leaf . '/' . str_repeat( 'a', 64 ) . '.html', 'cached' );
	file_put_contents( $leaf . '/notes.txt', 'not ours' );
	Orchard_Page_Store::remove_all();
	orchard_test_expect( ! file_exists( $leaf . '/' . str_repeat( 'a', 64 ) . '.html' ) && is_file( $leaf . '/notes.txt' ), 'Uninstall removed an unknown file or kept a cached page' );
	wp_delete_file( $leaf . '/notes.txt' );
	Orchard_Page_Store::remove_all();
	orchard_test_expect( ! file_exists( $leaf ) && ! file_exists( dirname( $leaf ) ), 'Uninstall left the cache folders behind' );
} finally {
	wp_delete_file( $leaf . '/notes.txt' );
	orchard_page_cache_prepare_directory();
}

$leaf = orchard_page_cache_prepare_directory();
$late_file = null;
$late_writer = static function ( $file ) use ( &$late_file ) {
	if ( null === $late_file && '.htaccess' === basename( $file ) ) {
		$late_file = dirname( $file ) . '/' . str_repeat( 'b', 64 ) . '.html';
		file_put_contents( $late_file, 'written during removal' );
	}
	return $file;
};
add_filter( 'wp_delete_file', $late_writer );
try {
	Orchard_Page_Store::remove_all();
} finally {
	remove_filter( 'wp_delete_file', $late_writer );
}
$late_name = basename( (string) $late_file );
orchard_test_expect( null !== $late_file && is_file( $leaf . '/' . $late_name ), 'A file written during removal was lost or left outside the cache directory' );
orchard_test_expect( Orchard_Page_Store::GUARD === file_get_contents( $leaf . '/.htaccess' ), 'A failed removal left the cache directory without its guard' );
wp_delete_file( $leaf . '/' . $late_name );

global $wpdb;
$index = $wpdb->prefix . 'orchard_pc_index';
$old_epoch = wp_generate_uuid4();
$values = array();
for ( $i = 0; $i < 5000; ++$i ) {
	$values[] = $wpdb->prepare( '(%s,%s)', 'orchard_pc_v2_' . $old_epoch . '_prune_' . $i, 'x' );
}
foreach ( array_chunk( $values, 1000 ) as $chunk ) {
	$wpdb->query( "INSERT INTO $index (option_name,option_value) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore
}
$current = 'orchard_pc_v2_' . orchard_test_epoch() . '_prune_current';
orchard_page_cache_index_set( $current, 'keep' );
orchard_page_cache_prune_metadata();
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_v2_' . $old_epoch ) . '%' ) ); // phpcs:ignore
orchard_test_expect( 0 === $left, "Pruning left $left old-epoch rows" );
orchard_test_expect( 'keep' === orchard_page_cache_index_get( $current ), 'Pruning removed a current-epoch row' );
$wpdb->delete( $index, array( 'option_name' => $current ) );

$retained = array();
for ( $i = 0; $i < 260; ++$i ) {
	$retained[] = sprintf( 'orchard_pc_fixture_kept_%03d', $i );
	add_option( end( $retained ), 'owned', '', false );
}
$discarded = array( 'orchard_pc_fixture_late_a', 'orchard_pc_fixture_zz_last' );
foreach ( $discarded as $name ) {
	add_option( $name, 'remove', '', false );
}
orchard_test_expect( true === orchard_page_cache_delete_options( array( 'orchard_pc_fixture_' ), $retained ), 'Option cleanup stopped early' );
orchard_test_expect( false === get_option( 'orchard_pc_fixture_late_a' ) && false === get_option( 'orchard_pc_fixture_zz_last' ),
	'Option cleanup stalled behind 250 retained ownership records' );
orchard_test_expect( 'owned' === get_option( 'orchard_pc_fixture_kept_259' ), 'Option cleanup removed a retained record' );
foreach ( $retained as $name ) {
	delete_option( $name );
}

$guides = array();
foreach ( ORCHARD_PAGE_CACHE_GUIDES as $guide ) {
	$guides[ $guide ] = orchard_page_cache_markdown_html( file_get_contents( WP_PLUGIN_DIR . '/orchard-page-cache/docs/' . $guide . '.md' ) );
	orchard_test_expect( false === strpos( $guides[ $guide ], 'orchard-page-cache/docs/' ) && false === strpos( $guides[ $guide ], '<script' ) &&
		preg_match( '~<h1 id="[a-z0-9-]+">~', $guides[ $guide ] ) && false !== strpos( $guides[ $guide ], '<table' ), "The $guide guide did not render from the bundled file" );
}
foreach ( $guides as $guide => $html ) {
	preg_match_all( '~href="([^"]*)"~', $html, $links );
	foreach ( $links[1] as $link ) {
		$link = html_entity_decode( $link );
		if ( preg_match( '~[?&]guide=([a-z]+)(?:#([a-z0-9-]+))?$~', $link, $target ) || preg_match( '~^#([a-z0-9-]+)$~', $link, $local ) ) {
			$page = isset( $target[1] ) ? $target[1] : $guide;
			$anchor = isset( $target[1] ) ? ( $target[2] ?? '' ) : $local[1];
			orchard_test_expect( isset( $guides[ $page ] ) && ( '' === $anchor || false !== strpos( $guides[ $page ], 'id="' . $anchor . '"' ) ), "Broken guide link $link in $guide" );
		}
		unset( $target, $local );
	}
}
orchard_test_expect( strpos( $guides['settings'], 'page=orchard-page-cache-guide&#038;guide=operations#' ) !== false, 'Guide links did not stay inside WordPress' );
$saved_settings = get_option( 'orchard_page_cache_settings', false );
delete_option( 'orchard_page_cache_settings' );
orchard_test_expect( DAY_IN_SECONDS === orchard_page_cache_settings()['ttl'], 'Fresh installs keep pages without a lifetime' );
orchard_test_expect( 'viewport' === orchard_page_cache_settings()['image_mode'], 'New installations do not default to viewport detection' );
update_option( 'orchard_page_cache_settings', array( 'ttl' => 0, 'image_mode' => 'native' ), true );
orchard_test_expect( 'native' === orchard_page_cache_settings()['image_mode'], 'Viewport default overwrote a saved loading method' );
orchard_page_cache_apply_profile();
orchard_test_expect( DAY_IN_SECONDS === orchard_page_cache_settings()['ttl'], 'The recommended profile keeps pages without a lifetime' );
false === $saved_settings ? delete_option( 'orchard_page_cache_settings' ) : update_option( 'orchard_page_cache_settings', $saved_settings, true );

// Deferred warm retries must stay intact on DB write failure and must not block due jobs behind them.
$warm_fail = home_url( '/warm-retry-fail/' );
$warm_ok = home_url( '/warm-retry-ok/' );
$warm_handler = static function ( $pre, $args, $url ) use ( $warm_fail, $warm_ok ) {
	if ( $url === $warm_fail ) {
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 500, 'message' => 'Error' ), 'cookies' => array(), 'filename' => null );
	}
	if ( $url === $warm_ok ) {
		return array( 'headers' => array( 'x-orchard-cache' => 'MISS', 'content-type' => 'text/html' ), 'body' => '<html><body>ok</body></html>',
			'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	return $pre;
};
$warm_one = static function ( $settings ) {
	$settings['warm_batch'] = 1;
	$settings['edge'] = 0;
	return $settings;
};
$break_retry_update = static function ( $sql ) use ( $wpdb ) {
	if ( 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, $wpdb->prefix . 'orchard_pc_index' ) ) {
		return 'UPDATE invalid_orchard_table SET x = 1';
	}
	return $sql;
};
add_filter( 'option_orchard_page_cache_settings', $warm_one );
add_filter( 'pre_http_request', $warm_handler, 20, 3 );
try {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_warm_' ) . '%' ) ); // phpcs:ignore
	orchard_page_cache_queue( 'warm', $warm_fail );
	$fail_key = orchard_page_cache_job_name( 'warm', $warm_fail );
	$before_error = orchard_page_cache_index_get( $fail_key );
	update_option( 'orchard_page_cache_warm_status', 'Initial status', false );
	$suppressed = $wpdb->suppress_errors( true );
	add_filter( 'query', $break_retry_update );
	try {
		orchard_page_cache_warm( true );
	} finally {
		remove_filter( 'query', $break_retry_update );
		$wpdb->suppress_errors( $suppressed );
	}
	orchard_test_expect( $before_error === orchard_page_cache_index_get( $fail_key ), 'A failed retry write dropped or corrupted the warm job' );
	orchard_test_expect( 'Initial status' === get_option( 'orchard_page_cache_warm_status' ), 'A failed retry write reported retry success' );

	orchard_page_cache_queue( 'warm', $warm_ok );
	orchard_page_cache_warm( true );
	orchard_test_expect( (bool) orchard_page_cache_index_get( $fail_key ), 'Failed warm job was not kept for retry' );
	orchard_test_expect( (bool) orchard_page_cache_index_get( orchard_page_cache_job_name( 'warm', $warm_ok ) ), 'Batch limit was exceeded' );
	orchard_page_cache_warm( true );
	orchard_test_expect( null === orchard_page_cache_index_get( orchard_page_cache_job_name( 'warm', $warm_ok ) ), 'Deferred retry blocked a due warm job behind it' );
} finally {
	remove_filter( 'pre_http_request', $warm_handler, 20 );
	remove_filter( 'option_orchard_page_cache_settings', $warm_one );
	delete_option( 'orchard_pc_manual_warming' );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_warm_' ) . '%' ) ); // phpcs:ignore
}

// Media optimizer counts only eligible images, skips <template>, protects </noscript, and locates the real </head>.
$optimize = new ReflectionMethod( 'Orchard_Page_Delivery', 'optimize' );
if ( PHP_VERSION_ID < 80100 ) {
	$optimize->setAccessible( true );
}
$delivery_state( 'settings', array(
	'media' => 1, 'lazy_images' => 1, 'fixed_skip' => 1, 'eager_images' => 1, 'image_mode' => 'observer',
	'lazy_videos' => 0, 'lazy_iframes' => 0, 'backgrounds' => 1,
) );
$sample_html = '<html><head><!-- </head> --><script>var x = "</head>";</script></head><body>' .
	'<img class="site-logo" src="/logo.png"><img src="/lead.jpg"><img src="/below.jpg">' .
	'<template><img src="/in-template.jpg"></template>' .
	'<img src="/quoted.jpg" alt="bad</noscript>">' .
	'<div data-orchard-background="/bg.webp"></div></body></html>';
orchard_test_expect( false === strpos( $optimize->invoke( null, $sample_html ), 'data-orchard-src=' ), 'Image sources removed without the media script' );
Orchard_Page_Delivery::enqueue_media();
ob_start();
wp_print_styles( 'orchard-page-cache-media' );
wp_print_scripts( array( 'orchard-page-cache-media', 'orchard-page-cache-backgrounds' ) );
$assets = ob_get_clean();
orchard_test_expect( 1 === substr_count( $assets, 'video.js' ) && 1 === substr_count( $assets, 'backgrounds.js' ) && 1 === substr_count( $assets, 'media.css' ), 'Media assets were not printed once' );
$optimized = $optimize->invoke( null, $sample_html );
orchard_test_expect( false !== strpos( $optimized, '--orchard-background:' ), 'Marked background lost its image' );
orchard_test_expect( false === strpos( $optimized, 'data-orchard-src="/logo.png"' ) && false === strpos( $optimized, 'data-orchard-src="/lead.jpg"' ),
	'Ineligible logo consumed the eager-image allowance' );
orchard_test_expect( false !== strpos( $optimized, 'data-orchard-src="/below.jpg"' ), 'Eligible below-the-fold image was not deferred' );
orchard_test_expect( false !== strpos( $optimized, '<template><img src="/in-template.jpg"></template>' ), 'Template image was altered' );
orchard_test_expect( false === strpos( $optimized, 'data-orchard-src="/quoted.jpg"' ), 'Image containing </noscript was wrapped inside noscript' );
orchard_test_expect( false !== strpos( $optimized, '<script>var x = "</head>";</script>' ), 'Script containing </head> was corrupted by head injection' );
$template_only = '<html><head></head><body><template><img src="/only-template.jpg"></template></body></html>';
orchard_test_expect( false === strpos( $optimize->invoke( null, $template_only ), 'video.js' ), 'Template-only image triggered video.js injection' );

$delivery_state( 'settings', array(
	'lazy_images' => 1, 'fixed_skip' => 1, 'eager_images' => 20, 'image_mode' => 'viewport',
	'lazy_videos' => 0, 'lazy_iframes' => 0, 'backgrounds' => 0,
) );
$responsive = '<picture><source srcset="/wide.webp"><img loading="lazy" src="/small.jpg"></picture>';
orchard_test_expect( false === strpos( $optimize->invoke( null, $responsive ), 'data-orchard-viewport' ), 'Viewport images marked without the script' );
Orchard_Page_Delivery::enqueue_media();
ob_start();
wp_print_scripts( array( 'orchard-page-cache-viewport' ) );
$assets = ob_get_clean();
orchard_test_expect( false !== strpos( $assets, 'viewport.js' ), 'Viewport script missing' );
$protected = '<img loading="eager" src="/top.jpg"><img fetchpriority="high" src="/hero.jpg"><img data-orchard-keep src="/keep.jpg">';
$optimized = $optimize->invoke( null, $responsive . $protected );
orchard_test_expect( 1 === substr_count( $optimized, 'data-orchard-viewport' ) && false !== strpos( $optimized, $protected ),
	'Viewport detection missed an eligible image or changed a protected image' );
orchard_test_expect( false !== strpos( $optimized, 'srcset="/wide.webp"' ) && false !== strpos( $optimized, 'src="/small.jpg"' ),
	'Viewport detection hid a responsive source' );

// Ordinary wp_update_post() must also invalidate an intervening cache fill written during save_post_{post_type}.
$shared_block = orchard_test_post( 'wp_block', 'publish' );
$landing_url = home_url( '/block-landing-' . wp_generate_uuid4() . '/' );
$intermediate_epoch = null;
$rendered_field = 'old';
$save_block_callback = static function ( $post_id ) use ( $shared_block, $landing_url, &$intermediate_epoch, &$rendered_field ) {
	if ( (int) $post_id !== (int) $shared_block ) {
		return;
	}
	$intermediate_epoch = orchard_test_epoch();
	$mid_ctx = array( 'url' => $landing_url, 'epoch' => $intermediate_epoch, 'rev' => '', 'variant' => 'bb' );
	$mid_key = '';
	Orchard_Page_Store::lookup_variant( $mid_ctx, 0, $mid_key );
	Orchard_Page_Store::write( $mid_key, '<html><body>' . $rendered_field . '</body></html>', 'text/html', $mid_ctx );
	$rendered_field = 'new';
};
add_action( 'save_post_wp_block', $save_block_callback );
try {
	wp_update_post( array( 'ID' => $shared_block, 'post_content' => 'Updated block' ) );
	$final_epoch = orchard_test_epoch();
	orchard_test_expect( is_string( $intermediate_epoch ) && $final_epoch !== $intermediate_epoch && 'new' === $rendered_field,
		'Ordinary wp_update_post() skipped the final invalidation after save_post_wp_block' );
	$final_ctx = array( 'url' => $landing_url, 'epoch' => $final_epoch, 'rev' => '', 'variant' => 'bb' );
	$lookup_key = '';
	orchard_test_expect( false === Orchard_Page_Store::lookup_variant( $final_ctx, 0, $lookup_key ),
		'Intermediate landing-page cache entry survived ordinary wp_update_post()' );
} finally {
	remove_action( 'save_post_wp_block', $save_block_callback );
	wp_delete_post( $shared_block, true );
}

// A deferred REST save that updates an additional field after post_updated must invalidate an intervening fill at the same URL.
$deferred_post = orchard_test_post( 'post', 'publish' );
$deferred_url = get_permalink( $deferred_post );
$mid_rev = null;
$mid_key = '';
$external_field = 'before';
register_rest_field( 'post', 'orchard_deferred_field', array(
	'schema' => array( 'type' => 'string' ),
	'update_callback' => static function ( $value ) use ( $deferred_url, &$mid_rev, &$mid_key, &$external_field ) {
		$mid_rev = orchard_page_cache_revision( $deferred_url );
		$mid_ctx = array( 'url' => $deferred_url, 'epoch' => orchard_test_epoch(), 'rev' => $mid_rev, 'variant' => 'dd' );
		Orchard_Page_Store::lookup_variant( $mid_ctx, 0, $mid_key );
		Orchard_Page_Store::write( $mid_key, '<html><body>intermediate</body></html>', 'text/html', $mid_ctx );
		$external_field = $value;
		return true;
	},
) );
wp_set_current_user( $admins[0] );
try {
	$before_rev = orchard_page_cache_revision( $deferred_url );
	$rest_req = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $deferred_post );
	$rest_req->set_body_params( array( 'title' => 'Deferred REST title', 'orchard_deferred_field' => 'after' ) );
	$rest_res = rest_do_request( $rest_req );
	orchard_test_expect( ! $rest_res->is_error() && 'after' === $external_field, 'Deferred REST field update failed' );
	$final_rev = orchard_page_cache_revision( $deferred_url );
	orchard_test_expect( is_string( $mid_rev ) && $mid_rev !== $before_rev, 'post_updated did not rotate revision before REST field save' );
	orchard_test_expect( $final_rev !== $mid_rev, 'Deferred wp_after_insert_post skipped invalidation after an intervening cache fill' );
	$final_ctx = array( 'url' => $deferred_url, 'epoch' => orchard_test_epoch(), 'rev' => $final_rev, 'variant' => 'dd' );
	$lookup_key = '';
	orchard_test_expect( false === Orchard_Page_Store::lookup_variant( $final_ctx, 0, $lookup_key ), 'Intermediate cached render survived deferred REST field save' );
} finally {
	wp_set_current_user( 0 );
	wp_delete_post( $deferred_post, true );
}

// Public user meta observation must ignore private user serial rotations, while whole-object/private reads observe user_private.
$observed_prop = new ReflectionProperty( 'Orchard_Page_Delivery', 'observed' );
$serials_prop  = new ReflectionProperty( 'Orchard_Page_Delivery', 'meta_serials' );
$objkeys_prop  = new ReflectionProperty( 'Orchard_Page_Delivery', 'object_keys' );
$deps_ok_prop  = new ReflectionProperty( 'Orchard_Page_Delivery', 'dependencies_registered' );
foreach ( array( $observed_prop, $serials_prop, $objkeys_prop, $deps_ok_prop ) as $prop ) {
	if ( PHP_VERSION_ID < 80100 ) {
		$prop->setAccessible( true );
	}
}
$deps_ok_prop->setValue( null, true );
$observed_prop->setValue( null, array() );
$serials_prop->setValue( null, array() );
$objkeys_prop->setValue( null, array() );
Orchard_Page_Delivery::observe_meta( null, $customer, 'nickname', true, 'user' );
orchard_test_expect( array( 'user' ) === array_keys( $serials_prop->getValue() ), 'Public user meta read observed private user serial' );
$observed_prop->setValue( null, array() );
$serials_prop->setValue( null, array() );
$objkeys_prop->setValue( null, array() );
Orchard_Page_Delivery::observe_meta( null, $customer, 'session_tokens', true, 'user' );
orchard_test_expect( array( 'user_private' ) === array_keys( $serials_prop->getValue() ), 'Private user meta read missed private user serial' );
$observed_prop->setValue( null, array() );
$serials_prop->setValue( null, array() );
$objkeys_prop->setValue( null, array() );
Orchard_Page_Delivery::observe_meta( null, $customer, '', false, 'user' );
orchard_test_expect( array( 'user', 'user_private' ) === array_keys( $serials_prop->getValue() ), 'Whole-object user meta read missed private user serial' );
$observed_prop->setValue( null, array() );
$serials_prop->setValue( null, array() );
$objkeys_prop->setValue( null, array() );

// Zero-post author profile edits still invalidate pages that registered an author/<id> dependency.
$zero_author = wp_insert_user( array( 'user_login' => wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$author_dep_page = home_url( '/zero-post-author-bio/' );
$author_epoch = orchard_test_epoch();
orchard_page_cache_register_dependency( $author_epoch, 'author/' . $zero_author, $author_dep_page );
$author_rev_before = orchard_page_cache_revision( $author_dep_page );
wp_update_user( array( 'ID' => $zero_author, 'display_name' => 'Updated Bio Name' ) );
orchard_test_expect( orchard_page_cache_revision( $author_dep_page ) !== $author_rev_before && orchard_test_epoch() === $author_epoch,
	'Zero-post author profile update missed pages registered on author/<id>' );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $zero_author );

// Early directory validation enforces containment, directory permissions, and symlink checks.
$prepared_dir = orchard_page_cache_prepare_directory();
orchard_test_expect( is_string( $prepared_dir ) && orchard_page_cache_early_dir_valid( $prepared_dir ), 'Prepared cache directory failed early validation' );
$outside_dir = sys_get_temp_dir() . '/orchard-outside-' . wp_generate_uuid4() . '/disk_cache';
mkdir( $outside_dir, 0700, true );
file_put_contents( dirname( $outside_dir ) . '/.htaccess', Orchard_Page_Store::GUARD );
try {
	orchard_test_expect( ! orchard_page_cache_early_dir_valid( realpath( $outside_dir ) ), 'Early directory validation accepted an external directory' );
} finally {
	@unlink( dirname( $outside_dir ) . '/.htaccess' );
	@rmdir( $outside_dir );
	@rmdir( dirname( $outside_dir ) );
}
$orig_perms = fileperms( $prepared_dir ) & 0777;
$leaf_htaccess = $prepared_dir . '/.htaccess';
$saved_htaccess = is_file( $leaf_htaccess ) && ! is_link( $leaf_htaccess ) ? file_get_contents( $leaf_htaccess ) : null;
try {
	chmod( $prepared_dir, 0770 );
	orchard_test_expect( ! orchard_page_cache_early_dir_valid( $prepared_dir ), 'Early directory validation accepted a group-writable directory' );
	chmod( $prepared_dir, $orig_perms );
	file_put_contents( $leaf_htaccess, '# allow override' );
	orchard_test_expect( ! orchard_page_cache_early_dir_valid( $prepared_dir ), 'Early directory validation accepted a modified child .htaccess' );
	@unlink( $leaf_htaccess );
	if ( function_exists( 'symlink' ) && @symlink( '/nonexistent-orchard-target', $leaf_htaccess ) ) {
		orchard_test_expect( ! orchard_page_cache_early_dir_valid( $prepared_dir ), 'Early directory validation accepted a dangling .htaccess symlink' );
		@unlink( $leaf_htaccess );
	}
} finally {
	chmod( $prepared_dir, $orig_perms );
	if ( is_link( $leaf_htaccess ) || file_exists( $leaf_htaccess ) ) {
		@unlink( $leaf_htaccess );
	}
	if ( null !== $saved_htaccess ) {
		file_put_contents( $leaf_htaccess, $saved_htaccess );
	}
}

// Guest Origin comparison normalizes scheme/host case and omits default ports on both home and incoming Origin.
$home_filter = static function () { return 'https://Example.COM:443/blog'; };
add_filter( 'option_home', $home_filter );
orchard_test_expect( 'https://example.com' === orchard_page_cache_expected_origin(), 'Default HTTPS port or uppercase host was not normalized for Origin check' );
remove_filter( 'option_home', $home_filter );
$home_port_filter = static function () { return 'https://Example.COM:8443/blog'; };
add_filter( 'option_home', $home_port_filter );
orchard_test_expect( 'https://example.com:8443' === orchard_page_cache_expected_origin(), 'Non-default port was stripped from expected Origin' );
remove_filter( 'option_home', $home_port_filter );
orchard_test_expect( 'https://example.com' === orchard_page_cache_normalize_origin( 'HTTPS://Example.COM:443' ), 'Explicit default HTTPS port on incoming Origin failed to normalize' );
orchard_test_expect( 'http://example.com' === orchard_page_cache_normalize_origin( 'http://EXAMPLE.com:80' ), 'Explicit default HTTP port on incoming Origin failed to normalize' );
orchard_test_expect( '' === orchard_page_cache_normalize_origin( 'https://example.com/path' ), 'Incoming Origin with path was accepted' );
orchard_test_expect( '' === orchard_page_cache_normalize_origin( 'https://user@example.com' ), 'Incoming Origin with userinfo was accepted' );

// Saving nonce_actions enforces the orchard_page_cache_guest_name() denylist on save.
$saved_post = $_POST;
$saved_request = $_REQUEST;
$saved_method = $_SERVER['REQUEST_METHOD'] ?? null;
$die_status = 0;
$die_message = '';
$die_handler = static function () use ( &$die_status, &$die_message ) {
	return static function ( $message, $title = '', $args = array() ) use ( &$die_status, &$die_message ) {
		$die_status = (int) ( $args['response'] ?? 500 );
		$die_message = (string) $message;
		throw new RuntimeException( 'orchard_test_die' );
	};
};
wp_set_current_user( $admins[0] );
add_filter( 'wp_die_handler', $die_handler );
try {
	$save_nonce = wp_create_nonce( 'orchard_page_cache_save' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array(
		'_wpnonce' => $save_nonce,
		'nonce_actions' => 'orchard_public_admin_action',
	);
	$_REQUEST['_wpnonce'] = $save_nonce;
	try {
		orchard_page_cache_save();
	} catch ( RuntimeException $e ) {
		orchard_test_expect( 'orchard_test_die' === $e->getMessage(), 'Unexpected exception during nonce_actions save check' );
	}
	orchard_test_expect( 400 === $die_status && false !== strpos( $die_message, 'Invalid value for' ), 'Denied guest nonce action name was accepted by settings save' );
} finally {
	remove_filter( 'wp_die_handler', $die_handler );
	wp_set_current_user( 0 );
	$_POST = $saved_post;
	$_REQUEST = $saved_request;
	if ( null === $saved_method ) {
		unset( $_SERVER['REQUEST_METHOD'] );
	} else {
		$_SERVER['REQUEST_METHOD'] = $saved_method;
	}
}

// HTML5 --!> comment closers must not confuse image scanning.
$abrupt_html = '<html><head><!-- </head> --!><title>Ok</title></head><body><!-- <img data-orchard-image src="/commented.png"> --!><img data-orchard-image src="/real.png"></body></html>';
$abrupt_deferred = orchard_page_cache_defer_images( $abrupt_html );
orchard_test_expect( false !== strpos( $abrupt_deferred, '<!-- <img data-orchard-image src="/commented.png"> --!>' ) &&
	false !== strpos( $abrupt_deferred, 'data-orchard-src="/real.png"' ), 'HTML5 --!> comment corrupted image deferral' );

// Edge full-pending check reads directly from wp_options, ignoring stale object-cache entries.
$real_wanted = orchard_page_cache_option_raw( 'orchard_page_cache_edge_wanted' );
$real_done   = orchard_page_cache_option_raw( 'orchard_page_cache_edge_done' );
update_option( 'orchard_page_cache_edge_wanted', 'fresh-wanted-token', false );
update_option( 'orchard_page_cache_edge_done', 'old-done-token', false );
wp_cache_set( 'orchard_page_cache_edge_done', 'fresh-wanted-token', 'options' );
try {
	orchard_test_expect( orchard_page_cache_full_pending(), 'Stale object-cached edge_done hid a pending full Cloudflare purge' );
} finally {
	wp_cache_delete( 'orchard_page_cache_edge_done', 'options' );
	update_option( 'orchard_page_cache_edge_wanted', $real_wanted, false );
	update_option( 'orchard_page_cache_edge_done', $real_done, false );
}

$listing_context = new ReflectionProperty( 'Orchard_Page_Delivery', 'context' );
$listing_names = new ReflectionProperty( 'Orchard_Page_Delivery', 'listings' );
if ( PHP_VERSION_ID < 80100 ) {
	$listing_context->setAccessible( true );
	$listing_names->setAccessible( true );
}
$render_listing = static function ( $url, $observe ) use ( $listing_context, $listing_names ) {
	$listing_context->setValue( null, array( 'url' => $url, 'epoch' => orchard_test_epoch(), 'rev' => orchard_page_cache_revision( $url ) ) );
	$listing_names->setValue( null, array() );
	$observe();
	$listing_context->setValue( null, array() );
};
$navigation_category = static function ( $name ) {
	$term = wp_insert_term( $name . ' ' . wp_generate_uuid4(), 'category' );
	orchard_test_expect( is_array( $term ), 'Could not create a navigation category' );
	return (int) $term['term_id'];
};
$navigation_post = static function ( $date, $category, $status = 'publish' ) {
	$id = wp_insert_post( array( 'post_title' => wp_generate_uuid4(), 'post_status' => $status, 'post_date' => $date, 'post_category' => array( $category ) ), true );
	orchard_test_expect( is_int( $id ) && $id > 0, 'Could not create a navigation post' );
	return $id;
};
$render_navigation = static function ( $id, $in_same_term ) use ( $render_listing ) {
	$render_listing( get_permalink( $id ), static function () use ( $id, $in_same_term ) {
		global $post;
		$post = get_post( $id );
		add_filter( 'get_previous_post_excluded_terms', array( 'Orchard_Page_Delivery', 'observe_adjacent_post' ), 0 );
		add_filter( 'get_next_post_excluded_terms', array( 'Orchard_Page_Delivery', 'observe_adjacent_post' ), 0 );
		get_adjacent_post( $in_same_term, '', true );
		get_adjacent_post( $in_same_term, '', false );
		remove_filter( 'get_previous_post_excluded_terms', array( 'Orchard_Page_Delivery', 'observe_adjacent_post' ), 0 );
		remove_filter( 'get_next_post_excluded_terms', array( 'Orchard_Page_Delivery', 'observe_adjacent_post' ), 0 );
		$post = null;
	} );
};
$category_a = $navigation_category( 'Navigation A' );
$category_b = $navigation_category( 'Navigation B' );
$tied_date = '2001-02-01 10:00:00';
$first_tied = $navigation_post( $tied_date, $category_a );
$render_navigation( $first_tied, false );
$tied_revision = orchard_page_cache_revision( get_permalink( $first_tied ) );
$navigation_post( $tied_date, $category_a );
orchard_test_expect( $tied_revision !== orchard_page_cache_revision( get_permalink( $first_tied ) ), 'A post with the same timestamp missed the next link of an earlier ID' );
$older_a = $navigation_post( '2001-02-02 10:00:00', $category_a );
$navigation_post( '2001-02-03 10:00:00', $category_b );
$render_navigation( $older_a, true );
$same_term_revision = orchard_page_cache_revision( get_permalink( $older_a ) );
$navigation_post( '2001-02-04 10:00:00', $category_a );
orchard_test_expect( $same_term_revision !== orchard_page_cache_revision( get_permalink( $older_a ) ), 'A post in the same category missed the next link that skips another category' );
$newest_a = $navigation_post( '2001-02-05 10:00:00', $category_a );
$render_navigation( $newest_a, true );
$empty_navigation_revision = orchard_page_cache_revision( get_permalink( $newest_a ) );
$navigation_post( '2001-02-06 10:00:00', $category_a );
orchard_test_expect( $empty_navigation_revision !== orchard_page_cache_revision( get_permalink( $newest_a ) ), 'The newest post missed its first next link' );

// Adjacent-post navigation must not invalidate on unrelated comments or body-only edits of another post.
$isolated_nav_rev = orchard_page_cache_revision( get_permalink( $first_tied ) );
wp_insert_comment( array( 'comment_post_ID' => $newest_a, 'comment_approved' => 1, 'comment_content' => 'Unrelated comment' ) );
orchard_test_expect( $isolated_nav_rev === orchard_page_cache_revision( get_permalink( $first_tied ) ), 'An unrelated comment invalidated another post via adjacent-post navigation' );
wp_update_post( array( 'ID' => $newest_a, 'post_content' => 'Body-only edit ' . wp_generate_uuid4() ) );
orchard_test_expect( $isolated_nav_rev === orchard_page_cache_revision( get_permalink( $first_tied ) ), 'A body-only post edit invalidated another post via adjacent-post navigation' );
wp_update_post( array( 'ID' => $newest_a, 'post_title' => 'Renamed neighbor ' . wp_generate_uuid4() ) );
orchard_test_expect( $isolated_nav_rev !== orchard_page_cache_revision( get_permalink( $first_tied ) ), 'A neighbor title edit missed adjacent-post navigation' );

$neighbor_revision = orchard_page_cache_revision( get_permalink( $older_a ) );
wp_set_post_categories( $newest_a, array( $category_b ) );
orchard_test_expect( $neighbor_revision !== orchard_page_cache_revision( get_permalink( $older_a ) ), 'Moving a post between categories missed same-category navigation' );
$neighbor_revision = orchard_page_cache_revision( get_permalink( $older_a ) );
wp_set_post_categories( $newest_a, array( $category_a ), true );
orchard_test_expect( $neighbor_revision !== orchard_page_cache_revision( get_permalink( $older_a ) ), 'Appending a category missed same-category navigation' );
$neighbor_revision = orchard_page_cache_revision( get_permalink( $older_a ) );
wp_set_post_categories( $newest_a, array( $category_a ), true );
orchard_test_expect( $neighbor_revision === orchard_page_cache_revision( get_permalink( $older_a ) ), 'Appending an existing category invalidated same-category navigation' );

$absent_category = $navigation_category( 'Never assigned' );
$neighbor_revision = orchard_page_cache_revision( get_permalink( $older_a ) );
orchard_test_expect( false === wp_remove_object_terms( $newest_a, $absent_category, 'category' ), 'Removing an absent category unexpectedly succeeded' );
orchard_test_expect( $neighbor_revision === orchard_page_cache_revision( get_permalink( $older_a ) ), 'Removing an absent category invalidated same-category navigation' );
orchard_test_expect( true === wp_remove_object_terms( $newest_a, array( $absent_category, $category_a ), 'category' ), 'Mixed removal missed the assigned category' );
orchard_test_expect( $neighbor_revision !== orchard_page_cache_revision( get_permalink( $older_a ) ), 'Removing an assigned category missed same-category navigation' );

$recent_posts_reader = home_url( '/sidebar-recent-posts/' );
$recent_comments_reader = home_url( '/sidebar-recent-comments/' );
$render_listing( $recent_posts_reader, static function () { Orchard_Page_Delivery::observe_post_widget( array() ); } );
$render_listing( $recent_comments_reader, static function () { Orchard_Page_Delivery::observe_comment_widget( array() ); } );
$posts_revision = orchard_page_cache_revision( $recent_posts_reader );
$comments_revision = orchard_page_cache_revision( $recent_comments_reader );
$navigation_post( '2001-02-07 10:00:00', $category_b );
orchard_test_expect( $posts_revision !== orchard_page_cache_revision( $recent_posts_reader ), 'A new post missed a Recent Posts widget' );
wp_insert_comment( array( 'comment_post_ID' => $newest_a, 'comment_approved' => 1, 'comment_content' => 'Sidebar fixture' ) );
orchard_test_expect( $comments_revision !== orchard_page_cache_revision( $recent_comments_reader ), 'A new comment missed a Recent Comments widget' );

$commented_draft = $navigation_post( '2001-02-08 10:00:00', $category_b, 'draft' );
wp_insert_comment( array( 'comment_post_ID' => $commented_draft, 'comment_approved' => 1, 'comment_content' => 'Comment on a draft' ) );
foreach ( array( 'publish', 'draft' ) as $status ) {
	$render_listing( $recent_comments_reader, static function () { Orchard_Page_Delivery::observe_comment_widget( array() ); } );
	$comments_revision = orchard_page_cache_revision( $recent_comments_reader );
	wp_update_post( array( 'ID' => $commented_draft, 'post_status' => $status ) );
	orchard_test_expect( $comments_revision !== orchard_page_cache_revision( $recent_comments_reader ), 'Changing a commented post to ' . $status . ' missed a Recent Comments widget' );
}
$commented_post = $navigation_post( '2001-02-09 10:00:00', $category_b );
wp_insert_comment( array( 'comment_post_ID' => $commented_post, 'comment_approved' => 1, 'comment_content' => 'Comment on a published post' ) );
$parent_edits = array(
	'title' => array( 'post_title' => 'Renamed ' . wp_generate_uuid4() ),
	'slug' => array( 'post_name' => 'moved-' . wp_generate_uuid4() ),
);
foreach ( $parent_edits as $edit => $fields ) {
	$render_listing( $recent_comments_reader, static function () { Orchard_Page_Delivery::observe_comment_widget( array() ); } );
	$comments_revision = orchard_page_cache_revision( $recent_comments_reader );
	wp_update_post( array( 'ID' => $commented_post ) + $fields );
	orchard_test_expect( $comments_revision !== orchard_page_cache_revision( $recent_comments_reader ), 'Changing the ' . $edit . ' of a commented post missed a Recent Comments widget' );
}
$previous_structure = get_option( 'permalink_structure' );
$GLOBALS['wp_rewrite']->set_permalink_structure( '/%category%/%postname%/' );
try {
	$render_listing( $recent_comments_reader, static function () { Orchard_Page_Delivery::observe_comment_widget( array() ); } );
	$comments_revision = orchard_page_cache_revision( $recent_comments_reader );
	$category_link = get_permalink( $commented_post );
	wp_set_post_categories( $commented_post, array( $category_a ) );
	orchard_test_expect( $category_link !== get_permalink( $commented_post ), 'Moving the post to another category kept its permalink' );
	orchard_test_expect( $comments_revision !== orchard_page_cache_revision( $recent_comments_reader ), 'Moving a commented post to another category missed a Recent Comments widget' );
} finally {
	$GLOBALS['wp_rewrite']->set_permalink_structure( $previous_structure );
}
$render_listing( $recent_comments_reader, static function () { Orchard_Page_Delivery::observe_comment_widget( array() ); } );
$comments_revision = orchard_page_cache_revision( $recent_comments_reader );
wp_update_post( array( 'ID' => $commented_post, 'post_content' => 'Body edit ' . wp_generate_uuid4() ) );
orchard_test_expect( $comments_revision === orchard_page_cache_revision( $recent_comments_reader ), 'A body edit of a commented post refreshed a Recent Comments widget' );

$purge_url = home_url( '/failed-purge/' );
$fail_purge = static function ( $sql ) use ( $purge_url ) {
	return 0 === strpos( $sql, 'REPLACE INTO' ) && false !== strpos( $sql, orchard_page_cache_job_name( 'purge', $purge_url ) ) ? '' : $sql;
};
$epoch = orchard_test_epoch();
add_filter( 'option_orchard_page_cache_settings', $enable_edge );
add_filter( 'query', $fail_purge );
orchard_page_cache_invalidate_urls( array( $purge_url ) );
remove_filter( 'query', $fail_purge );
remove_filter( 'option_orchard_page_cache_settings', $enable_edge );
orchard_test_expect( $epoch !== orchard_test_epoch() && orchard_test_epoch() === get_option( 'orchard_page_cache_edge_wanted' ), 'Failed purge job missed full purge' );

WP_CLI::success( 'Cache invalidation and managed file regression checks passed.' );
