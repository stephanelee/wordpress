<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_attachment_ids( $parent_id ) {
	global $wpdb;
	if ( ! get_option( 'wp_attachment_pages_enabled' ) ) {
		return array();
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Capture attachment IDs including non-public statuses before core reparents them.
	return $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM $wpdb->posts WHERE post_parent = %d AND post_type = 'attachment'", $parent_id
	) );
}

function orchard_page_cache_attachment_urls( $ids ) {
	$urls = array();
	foreach ( $ids as $id ) {
		if ( is_post_publicly_viewable( $id ) ) {
			$urls[] = get_attachment_link( $id );
		}
	}
	return $urls;
}

function orchard_page_cache_post_urls( $post, $include_attachments = false ) {
	$post = get_post( $post );
	if ( ! $post || ! is_post_publicly_viewable( $post ) ) {
		return array();
	}
	$urls = array( home_url( '/' ), get_post_type_archive_link( $post->post_type ) );
	if ( $post->post_password === '' ) {
		array_unshift( $urls, get_permalink( $post ) );
	}
	if ( $include_attachments ) {
		$urls = array_merge( $urls, orchard_page_cache_attachment_urls( orchard_page_cache_attachment_ids( $post->ID ) ) );
	}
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
	private static $deletions = array();
	private static $deleted_authors = array();
	private static $before_terms = array();
	private static $comment_parents = array();

	// Core reassigns or deletes the user's posts in SQL, so record authorship first.
	public static function deleting_user( $id ) {
		if ( orchard_page_cache_author_posts( $id, 1 ) ) {
			self::$deleted_authors[ $id ] = true;
		}
	}

	public static function deleted_user( $id ) {
		if ( isset( self::$deleted_authors[ $id ] ) ) {
			unset( self::$deleted_authors[ $id ] );
			orchard_page_cache_content_changed();
		}
	}

	public static function shared_content( $post ) {
		return $post && $post->post_status === 'publish' && in_array( $post->post_type,
			array( 'nav_menu_item', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles' ), true );
	}

	private static function has_published_menu_link( $id, $inherited_title_only = false ) {
		foreach ( wp_get_associated_nav_menu_items( $id ) as $item_id ) {
			$item = get_post( $item_id );
			if ( $item && $item->post_status === 'publish' && ( ! $inherited_title_only || $item->post_title === '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function menu_link_changed( $post, $before, $old_link ) {
		if ( $before->post_status !== $post->post_status || ( $old_link !== null && $old_link !== get_permalink( $post ) ) ) {
			return self::has_published_menu_link( $post->ID );
		}
		return $before->post_title !== $post->post_title && self::has_published_menu_link( $post->ID, true );
	}

	private static function has_page_children( $post ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check for any descendant permalink affected by a parent change, across post statuses.
		return is_post_type_hierarchical( $post->post_type ) && $wpdb->get_var( $wpdb->prepare(
			"SELECT ID FROM $wpdb->posts WHERE post_parent = %d AND post_type = %s LIMIT 1", $post->ID, $post->post_type
		) );
	}

	private static function listed_page( $post ) {
		return $post && $post->post_type === 'page' && $post->post_status === 'publish';
	}

	private static function comment_listing_changed( $post, $before, $old_link ) {
		if ( ! $before || (int) $post->comment_count < 1 || ( 'publish' !== $before->post_status && 'publish' !== $post->post_status ) ) {
			return false;
		}
		return $before->post_status !== $post->post_status || $before->post_title !== $post->post_title ||
			$before->post_password !== $post->post_password || ( null !== $old_link && $old_link !== get_permalink( $post ) );
	}

	private static function adjacent_post_changed( $post, $before, $old_link ) {
		$was_public = $before && 'publish' === $before->post_status;
		$is_public  = $post && 'publish' === $post->post_status;
		if ( ! $was_public && ! $is_public ) {
			return false;
		}
		if ( $was_public !== $is_public ) {
			return true;
		}
		return $before->post_title !== $post->post_title || $before->post_name !== $post->post_name ||
			$before->post_date !== $post->post_date || $before->post_date_gmt !== $post->post_date_gmt ||
			$before->post_type !== $post->post_type || $before->post_password !== $post->post_password ||
			( null !== $old_link && $old_link !== get_permalink( $post ) );
	}

	private static function page_list_changed( $post, $before, $old_link ) {
		if ( self::listed_page( $before ) !== self::listed_page( $post ) ) {
			return true;
		}
		return self::listed_page( $post ) && (
			$before->post_title !== $post->post_title || $before->post_name !== $post->post_name ||
			(int) $before->menu_order !== (int) $post->menu_order || (int) $before->post_parent !== (int) $post->post_parent ||
			( $old_link !== null && $old_link !== get_permalink( $post ) )
		);
	}

	public static function remember( $id ) {
		self::$before[ $id ] = array( 'urls' => orchard_page_cache_post_urls( $id, true ), 'permalink' => get_permalink( $id ) );
	}

	public static function before_delete( $id, $post ) {
		$urls = orchard_page_cache_post_urls( $post );
		$attachments = orchard_page_cache_attachment_ids( $id );
		self::$deletions[ $id ] = array(
			'old' => array_merge( $urls, orchard_page_cache_attachment_urls( $attachments ) ),
			'warm' => array_diff( $urls, array( get_permalink( $post ) ) ),
			'attachments' => $attachments,
			'listed_page' => self::listed_page( $post ),
			'published' => $post && 'publish' === $post->post_status,
			'sitewide' => self::shared_content( $post ) || self::has_page_children( $post ),
		);
	}

	private static function page_body_update( $post, $before, $old_link ) {
		if ( ! self::listed_page( $post ) || ! self::listed_page( $before ) || $post->post_password !== '' ||
			( $old_link !== null && $old_link !== get_permalink( $post ) ) ) {
			return false;
		}
		// Save hooks can decorate either snapshot with temporary properties.
		$ignored = array( 'filter', 'post_content', 'post_content_filtered', 'post_excerpt', 'post_modified', 'post_modified_gmt' );
		foreach ( array_diff( array_keys( get_class_vars( 'WP_Post' ) ), $ignored ) as $field ) {
			if ( $before->$field !== $post->$field ) {
				return false;
			}
		}
		return true;
	}

	public static function committed( $id, $post, $before ) {
		$previous = self::$before[ $id ] ?? array();
		unset( self::$before[ $id ] );
		$old_link = $previous['permalink'] ?? null;
		$public_page = self::listed_page( $post ) || self::listed_page( $before );
		if ( $public_page ) {
			orchard_page_cache_rotate_meta_serial( 'page_content' );
		}
		if ( self::page_body_update( $post, $before, $old_link ) ) {
			$permalink = array( get_permalink( $post ) );
			$urls = array_merge( apply_filters( 'orchard_page_cache_related_urls', $permalink, $before ),
				apply_filters( 'orchard_page_cache_related_urls', $permalink, $post ) );
			$dependencies = array();
			foreach ( ORCHARD_PAGE_QUERY_DEPENDENCIES as $field => $dependency ) {
				if ( $before->$field !== $post->$field ) {
					$dependencies[] = $dependency;
				}
			}
			orchard_page_cache_invalidate_urls( $urls, $urls, false, $dependencies, false );
			return;
		}
		$new = orchard_page_cache_post_urls( $post, true );
		$old = $previous['urls'] ?? ( $before ? orchard_page_cache_post_urls( $before, true ) : array() );
		if ( self::shared_content( $post ) || self::shared_content( $before ) ||
			( $before && ( $new || $old ) && self::menu_link_changed( $post, $before, $old_link ) ) ||
			( $before && ( $before->post_name !== $post->post_name || (int) $before->post_parent !== (int) $post->post_parent ) &&
				self::has_page_children( $post ) ) ) {
			orchard_page_cache_content_changed();
			return;
		}
		$page_list_changed = self::page_list_changed( $post, $before, $old_link );
		if ( $new || $old || $page_list_changed ) {
			$dependencies = array( ORCHARD_POST_LIST_DEPENDENCY );
			if ( self::comment_listing_changed( $post, $before, $old_link ) ) {
				$dependencies[] = ORCHARD_COMMENT_LIST_DEPENDENCY;
			}
			if ( self::adjacent_post_changed( $post, $before, $old_link ) ) {
				$dependencies[] = ORCHARD_ADJACENT_POST_DEPENDENCY;
			}
			if ( $public_page ) {
				$dependencies = array_merge( $dependencies, array_values( ORCHARD_PAGE_QUERY_DEPENDENCIES ) );
			}
			orchard_page_cache_invalidate_urls( array_merge( $old, $new ), $new, $page_list_changed, $dependencies );
		}
	}

	public static function saved( $id, $post, $updated, $before ) {
		// Runs again once REST terms and fields are saved.
		self::committed( $id, $post, $before );
	}

	public static function removed( $id ) {
		if ( ! isset( self::$deletions[ $id ] ) ) {
			return;
		}
		$change = self::$deletions[ $id ];
		unset( self::$deletions[ $id ] );
		if ( $change['listed_page'] ) {
			orchard_page_cache_rotate_meta_serial( 'page_content' );
		}
		foreach ( $change['attachments'] as $attachment ) {
			// Core reparents attachments in one SQL update that skips their caches.
			clean_post_cache( $attachment );
		}
		if ( $change['sitewide'] ) {
			orchard_page_cache_content_changed();
			return;
		}
		$new = orchard_page_cache_attachment_urls( $change['attachments'] );
		if ( $change['old'] || $new || $change['listed_page'] ) {
			$dependencies = array( ORCHARD_POST_LIST_DEPENDENCY );
			if ( ! empty( $change['published'] ) ) {
				$dependencies[] = ORCHARD_ADJACENT_POST_DEPENDENCY;
			}
			if ( $change['listed_page'] ) {
				$dependencies = array_merge( $dependencies, array_values( ORCHARD_PAGE_QUERY_DEPENDENCIES ) );
			}
			orchard_page_cache_invalidate_urls( array_merge( $change['old'], $new ), array_merge( $change['warm'], $new ), $change['listed_page'], $dependencies );
		}
	}

	public static function relationships( $id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		self::changed_terms( $id, $old_tt_ids, $taxonomy );
	}

	public static function changing_terms( $id, $tt_ids, $taxonomy ) {
		if ( ! isset( self::$before_terms[ $taxonomy ][ $id ] ) && is_object_in_taxonomy( get_post_type( $id ), $taxonomy ) ) {
			self::$before_terms[ $taxonomy ][ $id ] = array( 'urls' => orchard_page_cache_post_urls( $id, true ), 'permalink' => get_permalink( $id ) );
		}
	}

	public static function removing_terms( $id, $tt_ids, $taxonomy ) {
		if ( isset( self::$before_terms[ $taxonomy ][ $id ] ) || ! is_object_in_taxonomy( get_post_type( $id ), $taxonomy ) ) {
			return;
		}
		// WordPress fires the deletion hooks even when none of these relationships exist.
		$assigned = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'tt_ids' ) );
		if ( is_wp_error( $assigned ) || array_intersect( $tt_ids, $assigned ) ) {
			self::changing_terms( $id, $tt_ids, $taxonomy );
		}
	}

	public static function changed_terms( $id, $old_tt_ids, $taxonomy ) {
		$before = self::$before_terms[ $taxonomy ][ $id ] ?? null;
		unset( self::$before_terms[ $taxonomy ][ $id ] );
		if ( $before && ( ( $taxonomy === 'nav_menu' && self::shared_content( get_post( $id ) ) ) ||
			( $before['urls'] && $before['permalink'] !== get_permalink( $id ) && self::has_published_menu_link( $id ) ) ) ) {
			orchard_page_cache_content_changed();
			return;
		}
		$old = $before['urls'] ?? array();
		$new = orchard_page_cache_post_urls( $id, true );
		if ( ! $new && ! $old ) {
			return;
		}
		foreach ( $old_tt_ids as $tt_id ) {
			$old = array_merge( $old, orchard_page_cache_term_urls( get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy ) ) );
		}
		$dependencies = array( ORCHARD_POST_LIST_DEPENDENCY );
		$post = get_post( $id );
		if ( $before && $post && 'publish' === $post->post_status ) {
			$dependencies[] = ORCHARD_ADJACENT_POST_DEPENDENCY;
		}
		if ( self::comment_link_moved( $id, $before ) ) {
			$dependencies[] = ORCHARD_COMMENT_LIST_DEPENDENCY;
		}
		orchard_page_cache_invalidate_urls( array_merge( $new, $old ), $new, false, $dependencies );
	}

	private static function comment_link_moved( $id, $before ) {
		$post = get_post( $id );
		return $before && $post && 'publish' === $post->post_status && (int) $post->comment_count > 0 && $before['permalink'] !== get_permalink( $post );
	}

	public static function term_changed( $id, $tt_id, $taxonomy ) {
		$type = get_taxonomy( $taxonomy );
		if ( $type && $type->public ) {
			// Any page can display a public term.
			orchard_page_cache_content_changed();
		}
	}

	public static function comment( $comment ) {
		$comment = get_comment( $comment );
		if ( ! $comment ) {
			return;
		}
		self::comment_post_changed( $comment->comment_post_ID );
	}

	private static function comment_post_changed( $post_id ) {
		$urls = orchard_page_cache_post_urls( $post_id );
		if ( $urls ) {
			orchard_page_cache_invalidate_urls( $urls, $urls, false, array( ORCHARD_POST_LIST_DEPENDENCY, ORCHARD_COMMENT_LIST_DEPENDENCY ) );
		}
	}

	public static function remember_comment( $data, $before ) {
		self::$comment_parents[ $before['comment_ID'] ] = (string) $before['comment_approved'] === '1' ? (int) $before['comment_post_ID'] : 0;
		return $data;
	}

	public static function edited_comment( $id ) {
		$old = self::$comment_parents[ $id ] ?? 0;
		unset( self::$comment_parents[ $id ] );
		$comment = get_comment( $id );
		if ( $comment && $old && $old !== (int) $comment->comment_post_ID ) {
			self::comment_post_changed( $old );
		}
		orchard_page_cache_public_comment( $id, $comment );
	}
}

function orchard_page_cache_can_be_listed( $post ) {
	if ( 'inherit' === $post->post_status ) {
		return true;
	}
	$status = get_post_status_object( $post->post_status );
	return $status && $status->public;
}

function orchard_page_cache_meta_prefix( $type ) {
	return 'post' === $type ? '' : $type . '/';
}

function orchard_page_cache_meta_serial_name( $type ) {
	return 'post' === $type ? 'orchard_pc_meta_serial' : 'orchard_pc_meta_serial_' . $type;
}

function orchard_page_cache_rotate_meta_serial( $type ) {
	update_option( orchard_page_cache_meta_serial_name( $type ), wp_generate_uuid4(), false );
}

function orchard_page_cache_private_meta_key( $type, $key ) {
	global $wpdb;
	$keys = array(
		'term' => array( 'product_count_product_cat', 'product_count_product_tag' ),
		'user' => array( 'session_tokens', 'dismissed_wp_pointers', 'community-events-location', $wpdb->get_blog_prefix() . 'user-settings',
			$wpdb->get_blog_prefix() . 'user-settings-time', 'wc_last_active', '_woocommerce_persistent_cart_' . get_current_blog_id() ),
	);
	return in_array( strtolower( (string) $key ), array_map( 'strtolower', $keys[ $type ] ?? array() ), true );
}

function orchard_page_cache_public_meta_object( $type, $id ) {
	if ( 'comment' !== $type ) {
		return true;
	}
	$comment = get_comment( $id );
	return $comment && '1' === (string) $comment->comment_approved && is_post_publicly_viewable( $comment->comment_post_ID );
}

function orchard_page_cache_object_meta_changed( $type, $id, $key ) {
	global $wpdb;
	// Yoast stores dashboard notices in a blog-prefixed user option, including on REST shutdown.
	$invalidate = 'user' !== $type || $wpdb->get_blog_prefix() . 'yoast_notifications' !== $key;
	if ( ! apply_filters( 'orchard_page_cache_meta_invalidates', $invalidate, $key, $id, $type ) ) {
		return;
	}
	if ( ! $id ) {
		orchard_page_cache_content_changed();
	} elseif ( orchard_page_cache_private_meta_key( $type, $key ) || ! orchard_page_cache_public_meta_object( $type, $id ) ) {
		orchard_page_cache_key_readers_changed( $type, $id, $key );
	} else {
		orchard_page_cache_related_meta( $type, $id, $key );
	}
}

function orchard_page_cache_meta_readers( $type, $id, $key ) {
	$prefix = orchard_page_cache_meta_prefix( $type );
	$key = strtolower( $key );
	return array( $prefix . 'meta/' . $id . '/' . $key, $prefix . 'meta/' . $id . '/',
		$prefix . 'meta-query/' . $key, $prefix . 'meta-query/' );
}

function orchard_page_cache_key_readers_changed( $type, $id, $key ) {
	$serial_type = orchard_page_cache_private_meta_key( $type, $key ) ? $type . '_private' : $type;
	orchard_page_cache_rotate_meta_serial( $serial_type );
	orchard_page_cache_invalidate_urls( array(), array(), false, orchard_page_cache_meta_readers( $type, $id, $key ), false );
}

function orchard_page_cache_related_meta( $type, $id, $key ) {
	$readers = orchard_page_cache_meta_readers( $type, $id, $key );
	$urls = array();
	if ( 'term' === $type ) {
		$term = get_term( $id );
		if ( $term && ! is_wp_error( $term ) ) {
			$readers[] = 'term-list/' . $term->taxonomy;
			$readers[] = 'term-list/';
			if ( is_taxonomy_viewable( $term->taxonomy ) ) {
				$urls = orchard_page_cache_term_urls( $term );
				$readers[] = ORCHARD_POST_LIST_DEPENDENCY;
			}
		}
	} elseif ( 'comment' === $type ) {
		$urls[] = get_permalink( get_comment( $id )->comment_post_ID );
	}
	orchard_page_cache_rotate_meta_serial( $type );
	orchard_page_cache_invalidate_urls( $urls, $urls, false, $readers, false );
}

function orchard_page_cache_term_created( $id, $tt_id, $taxonomy ) {
	orchard_page_cache_rotate_meta_serial( 'term' );
	orchard_page_cache_invalidate_urls( array(), array(), false, array( 'term-list-all/' . $taxonomy, 'term-list-all/' ), false );
}

const ORCHARD_PAGE_CACHE_SILENT_POST_META = array( '_edit_lock', '_edit_last', 'post_views_count' );

function orchard_page_cache_post_meta( $meta, $id, $key ) {
	$invalidate = ! in_array( $key, ORCHARD_PAGE_CACHE_SILENT_POST_META, true );
	if ( apply_filters( 'orchard_page_cache_meta_invalidates', $invalidate, $key, $id, 'post' ) ) {
		if ( ! $id ) {
			orchard_page_cache_content_changed();
			return;
		}
		$post = get_post( $id );
		if ( ! $post ) {
			return;
		}
		if ( 'nav_menu_item' === $post->post_type && 'publish' === $post->post_status && 0 === strpos( $key, '_menu_item_' ) ) {
			orchard_page_cache_content_changed();
			return;
		}
		orchard_page_cache_rotate_meta_serial( 'post' );
		$readers = array( 'meta/' . $id . '/' . strtolower( $key ), 'meta/' . $id . '/' );
		if ( ! orchard_page_cache_can_be_listed( $post ) ) {
			orchard_page_cache_invalidate_urls( array(), array(), false, $readers, false );
			return;
		}
		$urls = '' === $post->post_password && is_post_publicly_viewable( $post ) ? array( get_permalink( $post ) ) : array();
		$dependencies = array_merge( $readers, array( 'meta-query/' . strtolower( $key ), 'meta-query/' ) );
		orchard_page_cache_invalidate_urls( $urls, $urls, false, $dependencies, false );
	}
}

function orchard_page_cache_public_comment( $id, $comment = null ) {
	$comment = $comment instanceof WP_Comment ? $comment : get_comment( $id );
	if ( $comment && (string) $comment->comment_approved === '1' ) {
		Orchard_Page_Changes::comment( $comment );
	}
}

function orchard_page_cache_author_posts( $id, $limit, $after = 0 ) {
	global $wpdb;
	$types = array_values( array_filter( get_post_types(), 'is_post_type_viewable' ) );
	if ( ! $types ) {
		return array();
	}
	$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_author = %d AND post_status = 'publish' AND ID > %d AND post_type IN ($in) ORDER BY ID ASC LIMIT %d",
		array_merge( array( (int) $id, (int) $after ), $types, array( (int) $limit ) ) ) );
	return array_map( 'intval', (array) $ids );
}

function orchard_page_cache_author_changed( $id, $old_slug = '', $after = 0 ) {
	$after = max( 0, (int) $after );
	$posts = orchard_page_cache_author_posts( $id, 50, $after );
	if ( ! $posts ) {
		if ( 0 === $after ) {
			orchard_page_cache_invalidate_urls( array(), array(), false, array( 'author/' . $id ), false );
		}
		return;
	}
	$urls = array();
	if ( 0 === $after ) {
		$urls[] = get_author_posts_url( $id );
		if ( $old_slug ) {
			$urls[] = get_author_posts_url( $id, $old_slug );
		}
	}
	$old_structure = static function ( $structure ) use ( $old_slug ) {
		return str_replace( '%author%', $old_slug, $structure );
	};
	foreach ( $posts as $post_id ) {
		$urls = array_merge( $urls, orchard_page_cache_post_urls( $post_id ) );
		if ( $old_slug && 'post' === get_post_type( $post_id ) ) {
			add_filter( 'pre_post_link', $old_structure, PHP_INT_MAX );
			try {
				$urls[] = get_permalink( $post_id );
			} finally {
				remove_filter( 'pre_post_link', $old_structure, PHP_INT_MAX );
			}
		}
	}
	$dependencies = array();
	if ( 0 === $after ) {
		$dependencies = array( 'author/' . $id, ORCHARD_POST_LIST_DEPENDENCY );
		if ( '' !== (string) $old_slug ) {
			$dependencies[] = ORCHARD_ADJACENT_POST_DEPENDENCY;
		}
	}
	orchard_page_cache_invalidate_urls( array_unique( $urls ), array(), false, $dependencies );
	if ( count( $posts ) === 50 ) {
		$args = array( (int) $id, (string) $old_slug, max( $posts ) );
		if ( ! wp_next_scheduled( 'orchard_page_cache_author_batch', $args ) ) {
			wp_schedule_single_event( time() + 5, 'orchard_page_cache_author_batch', $args );
		}
	}
}

function orchard_page_cache_profile_updated( $id, $old ) {
	$user = get_userdata( $id );
	if ( ! $user ) {
		return;
	}
	if ( $old->user_nicename !== $user->user_nicename ) {
		orchard_page_cache_author_changed( $id, $old->user_nicename );
	} elseif ( $old->display_name !== $user->display_name || $old->user_url !== $user->user_url || $old->user_email !== $user->user_email ) {
		// The email sets the Gravatar URL.
		orchard_page_cache_author_changed( $id );
	}
}

function orchard_page_cache_author_meta( $meta, $id, $key ) {
	if ( in_array( $key, array( 'first_name', 'last_name', 'nickname', 'description' ), true ) ) {
		orchard_page_cache_author_changed( $id );
	}
}

function orchard_page_cache_register_changes() {
	add_action( 'pre_post_update', array( 'Orchard_Page_Changes', 'remember' ) );
	add_action( 'before_delete_post', array( 'Orchard_Page_Changes', 'before_delete' ), 10, 2 );
	add_action( 'post_updated', array( 'Orchard_Page_Changes', 'committed' ), 10, 3 );
	add_action( 'wp_insert_post', static function ( $id, $post, $update ) {
		// wp_after_insert_post can be deferred or skipped after the row is committed.
		if ( ! $update ) {
			Orchard_Page_Changes::committed( $id, $post, null );
		}
	}, 10, 3 );
	add_action( 'attachment_updated', array( 'Orchard_Page_Changes', 'committed' ), 10, 3 );
	add_action( 'wp_after_insert_post', array( 'Orchard_Page_Changes', 'saved' ), 10, 4 );
	add_action( 'after_delete_post', array( 'Orchard_Page_Changes', 'removed' ) );
	// Attachment deletion takes a separate core path without after_delete_post.
	add_action( 'delete_attachment', array( 'Orchard_Page_Changes', 'before_delete' ), 10, 2 );
	add_action( 'deleted_post', static function ( $id, $post ) {
		if ( $post->post_type === 'attachment' ) {
			Orchard_Page_Changes::removed( $id );
		}
	}, 10, 2 );
	add_action( 'set_object_terms', array( 'Orchard_Page_Changes', 'relationships' ), 10, 6 );
	add_action( 'add_term_relationship', array( 'Orchard_Page_Changes', 'changing_terms' ), 10, 3 );
	add_action( 'delete_term_relationships', array( 'Orchard_Page_Changes', 'removing_terms' ), 10, 3 );
	add_action( 'deleted_term_relationships', array( 'Orchard_Page_Changes', 'changed_terms' ), 10, 3 );
	add_action( 'created_term', 'orchard_page_cache_term_created', 10, 3 );
	add_action( 'edited_term', array( 'Orchard_Page_Changes', 'term_changed' ), 10, 3 );
	add_action( 'delete_term', array( 'Orchard_Page_Changes', 'term_changed' ), 10, 3 );
	foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
		add_action( $hook, 'orchard_page_cache_post_meta', 10, 3 );
	}
	add_filter( 'wp_update_comment_data', array( 'Orchard_Page_Changes', 'remember_comment' ), 10, 2 );
	add_action( 'edit_comment', array( 'Orchard_Page_Changes', 'edited_comment' ) );
	foreach ( array( 'wp_insert_comment', 'deleted_comment' ) as $hook ) {
		add_action( $hook, 'orchard_page_cache_public_comment', 10, 2 );
	}
	add_action( 'transition_comment_status', function ( $new, $old, $comment ) {
		if ( $new === 'approved' || $old === 'approved' ) {
			Orchard_Page_Changes::comment( $comment );
		}
	}, 10, 3 );
	add_action( 'profile_update', 'orchard_page_cache_profile_updated', 10, 2 );
	foreach ( array( 'added', 'updated', 'deleted' ) as $action ) {
		add_action( "{$action}_user_meta", 'orchard_page_cache_author_meta', 10, 3 );
		foreach ( array( 'term', 'comment', 'user' ) as $type ) {
			add_action( "{$action}_{$type}_meta", static function ( $meta, $id, $key ) use ( $type ) {
				orchard_page_cache_object_meta_changed( $type, $id, $key );
			}, 10, 3 );
		}
	}
	add_action( 'delete_user', array( 'Orchard_Page_Changes', 'deleting_user' ) );
	add_action( 'deleted_user', array( 'Orchard_Page_Changes', 'deleted_user' ) );
	foreach ( array( 'wp_update_nav_menu', 'wp_delete_nav_menu', 'switch_theme', 'customize_save_after', 'upgrader_process_complete',
		'activated_plugin', 'deactivated_plugin' ) as $hook ) {
		add_action( $hook, 'orchard_page_cache_content_changed', 10, 0 );
	}
}
