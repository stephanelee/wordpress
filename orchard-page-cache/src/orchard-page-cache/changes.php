<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_post_urls( $post ) {
	$post = get_post( $post );
	if ( ! $post || $post->post_password !== '' || ! is_post_publicly_viewable( $post ) ) {
		return array();
	}
	$urls = array( get_permalink( $post ), home_url( '/' ), get_post_type_archive_link( $post->post_type ) );
	$index = (int) get_option( 'page_for_posts' );
	if ( $index ) {
		$urls[] = get_permalink( $index );
	}
	if ( $post->post_type !== 'page' ) {
		$year = (int) substr( $post->post_date, 0, 4 );
		$month = (int) substr( $post->post_date, 5, 2 );
		$day = (int) substr( $post->post_date, 8, 2 );
		$urls[] = get_author_posts_url( $post->post_author );
		$urls[] = get_year_link( $year );
		$urls[] = get_month_link( $year, $month );
		$urls[] = get_day_link( $year, $month, $day );
	}
	foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
		if ( ! $taxonomy->public ) {
			continue;
		}
		$terms = get_the_terms( $post, $taxonomy->name );
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$urls = array_merge( $urls, orchard_page_cache_term_urls( $term ) );
		}
	}
	return array_values( array_filter( apply_filters( 'orchard_page_cache_related_urls', $urls, $post ), 'is_string' ) );
}

function orchard_page_cache_term_urls( $term ) {
	if ( ! $term || is_wp_error( $term ) ) {
		return array();
	}
	$urls = array( get_term_link( $term ) );
	foreach ( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) as $id ) {
		$urls[] = get_term_link( (int) $id, $term->taxonomy );
	}
	return array_filter( $urls, 'is_string' );
}

final class Orchard_Page_Changes {
	private static $before = array();

	public static function remember( $id ) {
		self::$before[ $id ] = orchard_page_cache_post_urls( $id );
	}

	public static function saved( $id, $post, $updated, $before ) {
		$new = orchard_page_cache_post_urls( $post );
		$old = self::$before[ $id ] ?? ( $before ? orchard_page_cache_post_urls( $before ) : array() );
		unset( self::$before[ $id ] );
		if ( $new || $old ) {
			orchard_page_cache_invalidate_urls( array_merge( $old, $new ), $new );
		}
	}

	public static function removed( $id, $post ) {
		$old = self::$before[ $id ] ?? orchard_page_cache_post_urls( $post );
		unset( self::$before[ $id ] );
		if ( $old ) {
			orchard_page_cache_invalidate_urls( $old, array_diff( $old, array( get_permalink( $post ) ) ) );
		}
	}

	public static function relationships( $id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		$new = orchard_page_cache_post_urls( $id );
		if ( ! $new ) {
			return;
		}
		$old = array();
		foreach ( $old_tt_ids as $tt_id ) {
			$old = array_merge( $old, orchard_page_cache_term_urls( get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy ) ) );
		}
		orchard_page_cache_invalidate_urls( array_merge( $new, $old ), $new );
	}

	public static function term_changed( $id, $tt_id, $taxonomy ) {
		$type = get_taxonomy( $taxonomy );
		if ( $type && $type->public ) {
			// Post bodies, navigation and arbitrary listings can all display a public term.
			orchard_page_cache_content_changed();
		}
	}

	public static function comment( $comment ) {
		$comment = get_comment( $comment );
		if ( ! $comment ) {
			return;
		}
		$urls = orchard_page_cache_post_urls( $comment->comment_post_ID );
		if ( $urls ) {
			orchard_page_cache_invalidate_urls( $urls, $urls );
		}
	}
}

function orchard_page_cache_post_meta( $meta, $id, $key ) {
	if ( $key !== '_edit_lock' && $key !== '_edit_last' ) {
		$urls = orchard_page_cache_post_urls( $id );
		if ( $urls ) {
			orchard_page_cache_invalidate_urls( $urls, $urls );
		}
	}
}

function orchard_page_cache_public_comment( $id, $comment = null ) {
	$comment = $comment instanceof WP_Comment ? $comment : get_comment( $id );
	if ( $comment && (string) $comment->comment_approved === '1' ) {
		Orchard_Page_Changes::comment( $comment );
	}
}

function orchard_page_cache_register_changes() {
	add_action( 'pre_post_update', array( 'Orchard_Page_Changes', 'remember' ) );
	add_action( 'before_delete_post', array( 'Orchard_Page_Changes', 'remember' ) );
	add_action( 'wp_after_insert_post', array( 'Orchard_Page_Changes', 'saved' ), 10, 4 );
	add_action( 'deleted_post', array( 'Orchard_Page_Changes', 'removed' ), 10, 2 );
	add_action( 'set_object_terms', array( 'Orchard_Page_Changes', 'relationships' ), 10, 6 );
	add_action( 'edited_term', array( 'Orchard_Page_Changes', 'term_changed' ), 10, 3 );
	add_action( 'delete_term', array( 'Orchard_Page_Changes', 'term_changed' ), 10, 3 );
	foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
		add_action( $hook, 'orchard_page_cache_post_meta', 10, 3 );
	}
	foreach ( array( 'wp_insert_comment', 'edit_comment', 'deleted_comment' ) as $hook ) {
		add_action( $hook, 'orchard_page_cache_public_comment', 10, 2 );
	}
	add_action( 'transition_comment_status', function ( $new, $old, $comment ) {
		if ( $new === 'approved' || $old === 'approved' ) {
			Orchard_Page_Changes::comment( $comment );
		}
	}, 10, 3 );
	foreach ( array( 'wp_update_nav_menu', 'wp_delete_nav_menu', 'switch_theme', 'customize_save_after', 'upgrader_process_complete',
		'activated_plugin', 'deactivated_plugin', 'profile_update', 'deleted_user' ) as $hook ) {
		add_action( $hook, 'orchard_page_cache_content_changed', 10, 0 );
	}
}
