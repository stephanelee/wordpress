<?php
defined( 'ABSPATH' ) || exit;

/** Prepare only this installation's page-cache storage. Returns its absolute path or false. */
function orchard_page_cache_prepare_directory() {
	return Orchard_Page_Store::directory( true );
}

final class Orchard_Page_Store {
	const LIMIT = 2097152;
	const GUARD = "# Orchard Page Cache\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";

	private static function site_name() {
		$home = wp_parse_url( get_option( 'home' ) );
		if ( empty( $home['host'] ) || ! in_array( $home['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host = strtolower( rtrim( $home['host'], '.' ) );
		if ( filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$host = 'ipv6_' . bin2hex( inet_pton( trim( $host, '[]' ) ) );
		} elseif ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host ) ) {
			return false;
		}
		$port = $home['port'] ?? null;
		if ( $port !== null && $port !== ( $home['scheme'] === 'https' ? 443 : 80 ) ) {
			$host .= '@' . $port;
		}
		$path = rtrim( $home['path'] ?? '', '/' );
		if ( $path !== '' ) {
			$host .= '+' . substr( hash( 'sha256', $path ), 0, 24 );
		}
		return strlen( $host ) <= 250 ? $host : 'site_' . hash( 'sha256', $host );
	}

	// This is the 1.0.0 per-installation child name. Keep custom parent settings compatible.
	private static function legacy_name() {
		return 'orchard-' . substr( hash_hmac( 'sha256', ABSPATH . home_url(), wp_salt() ), 0, 32 );
	}

	private static function child_directory( $parent, $name, $create ) {
		$path = rtrim( $parent, '/\\' ) . DIRECTORY_SEPARATOR . $name;
		clearstatcache( true, $path );
		if ( $create && ! file_exists( $path ) && ! is_link( $path ) ) {
			@mkdir( $path, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create private before publishing any cache files.
			clearstatcache( true, $path );
		}
		$stat = @lstat( $path );
		if ( ! $stat || ( $stat['mode'] & 0170000 ) !== 0040000 || ( $stat['mode'] & 0022 ) !== 0 ) {
			return false;
		}
		return $path;
	}

	// Resolve the administrator-selected anchor once. All plugin-generated descendants
	// must be ordinary directories, including when the configured parent is shared.
	private static function base_directory( $path, $create ) {
		if ( ! is_string( $path ) || $path === '' || preg_match( '~[\x00-\x1f]|(?:^|[/\\\\])\.\.(?:[/\\\\]|$)~', $path ) ||
			! preg_match( '~^(?:/|[A-Za-z]:[/\\\\])~', $path ) || strpos( $path, '//' ) === 0 ) {
			return false;
		}
		if ( is_dir( $path ) ) {
			return realpath( $path );
		}
		if ( ! $create || is_link( $path ) || file_exists( $path ) || dirname( $path ) === $path ) {
			return false;
		}
		$parent = self::base_directory( dirname( $path ), true );
		return $parent ? self::child_directory( $parent, basename( $path ), true ) : false;
	}

	private static function read_file( $path, $limit ) {
		clearstatcache( true, $path );
		$stat = @lstat( $path );
		if ( ! $stat || ( $stat['mode'] & 0170000 ) !== 0100000 || $stat['size'] > $limit ) {
			return false;
		}
		$data = @file_get_contents( $path, false, null, 0, $limit + 1 );
		return false !== $data && strlen( $data ) <= $limit ? $data : false;
	}

	private static function publish( $dir, $name, $data, $exclusive = false ) {
		$target = $dir . '/' . $name;
		clearstatcache( true, $target );
		if ( is_link( $target ) || ( file_exists( $target ) && ! is_file( $target ) ) ) {
			return false;
		}
		$tmp = @tempnam( $dir, '.write-' );
		if ( false === $tmp ) {
			return false;
		}
		$ok = dirname( $tmp ) === $dir && @file_put_contents( $tmp, $data ) === strlen( $data );
		if ( $ok ) {
			// The guard must appear complete and must never replace an existing configuration.
			$ok = $exclusive ? ( function_exists( 'link' ) && @link( $tmp, $target ) ) : @rename( $tmp, $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory POSIX rename atomically replaces the manifest.
		}
		if ( $exclusive || ! $ok ) {
			wp_delete_file( $tmp );
		}
		return $ok;
	}

	private static function guard( $dir, $create ) {
		$path = $dir . '/.htaccess';
		if ( $create && ! file_exists( $path ) && ! is_link( $path ) ) {
			self::publish( $dir, '.htaccess', self::GUARD, true );
		}
		return self::read_file( $path, strlen( self::GUARD ) ) === self::GUARD;
	}

	private static function inherited_guard( $dir ) {
		return ! is_link( $dir . '/.htaccess' ) && ( ! file_exists( $dir . '/.htaccess' ) || self::guard( $dir, false ) );
	}

	public static function directory( $create ) {
		$override = defined( 'ORCHARD_CACHE_DIR' );
		$base = self::base_directory( $override ? ORCHARD_CACHE_DIR : WP_CONTENT_DIR, $override && $create );
		if ( ! $base ) {
			return false;
		}
		$root = self::child_directory( $base, $override ? self::legacy_name() : 'orchard-page-cache', $create );
		if ( ! $root || ! self::guard( $root, $create ) ) {
			return false;
		}
		$site = $root;
		if ( ! $override ) {
			$name = self::site_name();
			$site = $name ? self::child_directory( $root, $name, $create ) : false;
			if ( ! $site || ! self::inherited_guard( $site ) ) {
				return false;
			}
		}
		$leaf = self::child_directory( $site, 'disk_cache', $create );
		if ( ! $leaf || ! self::inherited_guard( $leaf ) ) {
			return false;
		}
		return $leaf;
	}

	private static function valid_key( $key ) {
		return is_string( $key ) && preg_match( '/^[0-9a-f]{64}$/D', $key );
	}

	private static function valid_type( $type ) {
		return is_string( $type ) && preg_match( '/^text\/html(?:\s*;\s*charset=[a-z0-9._-]+)?$/iD', $type );
	}

	public static function read( $key, $ttl ) {
		$dir = self::valid_key( $key ) ? self::directory( false ) : false;
		if ( ! $dir ) {
			return false;
		}
		return self::read_at( $dir, $key, $ttl );
	}

	// Probe at most sixteen manifests. Inspect the fingerprint before reading a body.
	public static function lookup_variant( $context, $ttl, &$key ) {
		$dir = self::directory( false );
		$base = wp_json_encode( array( ORCHARD_CACHE_RELEASE, $context['url'], $context['epoch'], $context['rev'] ) );
		$start = hexdec( $context['variant'][0] );
		for ( $i = 0; $i < 16; ++$i ) {
			$key = hash( 'sha256', $base . ':' . ( ( $start + $i ) % 16 ) );
			$meta = $dir ? self::manifest( $dir, $key, $ttl ) : false;
			if ( ! $meta ) {
				return false;
			}
			if ( ( $meta['context']['variant'] ?? '' ) === $context['variant'] ) {
				return self::read_body( $dir, $meta );
			}
		}
		$key = '';
		return false;
	}

	public static function read_at( $dir, $key, $ttl ) {
		$meta = self::manifest( $dir, $key, $ttl );
		return $meta ? self::read_body( $dir, $meta ) : false;
	}

	private static function manifest( $dir, $key, $ttl ) {
		if ( ! self::valid_key( $key ) ) {
			return false;
		}
		$record = self::read_file( $dir . '/' . $key . '.json', 24576 );
		$meta = $record !== false ? json_decode( $record, true ) : null;
		if ( ! is_array( $meta ) || ! isset( $meta['at'], $meta['hash'], $meta['type'] ) ||
			! is_int( $meta['at'] ) || $meta['at'] > time() || ( $ttl > 0 && $meta['at'] + $ttl <= time() ) ||
			! self::valid_key( $meta['hash'] ) || ! self::valid_type( $meta['type'] ) ) {
			return false;
		}
		return $meta;
	}

	private static function read_body( $dir, $meta ) {
		$body = self::read_file( $dir . '/' . $meta['hash'] . '.html', self::LIMIT );
		if ( $body === false || ! hash_equals( $meta['hash'], hash( 'sha256', $body ) ) ) {
			return false;
		}
		return array( $body, $meta['type'], $meta['at'], $meta['context'] ?? array() );
	}

	public static function write( $key, $body, $type, $context = array() ) {
		if ( ! self::valid_key( $key ) || ! self::valid_type( $type ) || strlen( $body ) > self::LIMIT ) {
			return false;
		}
		$dir = orchard_page_cache_prepare_directory();
		if ( ! $dir ) {
			return false;
		}
		$hash = hash( 'sha256', $body );
		$meta = wp_json_encode( array( 'at' => time(), 'hash' => $hash, 'type' => $type, 'context' => $context ) );
		// Writers of different responses publish different bodies. Replacing the request
		// manifest is the commit point. Readers holding the previous manifest still see its body.
		return is_string( $meta ) && strlen( $meta ) <= 24576 && self::publish( $dir, $hash . '.html', $body ) &&
			self::publish( $dir, $key . '.json', $meta );
	}

	private static function clean_files( $dir, $pattern, $all, $cutoff ) {
		$handle = $dir ? @opendir( $dir ) : false;
		if ( ! $handle ) {
			return;
		}
		while ( false !== ( $name = readdir( $handle ) ) ) {
			if ( preg_match( $pattern, $name ) ) {
				$path = $dir . '/' . $name;
				$stat = @lstat( $path );
				if ( $stat && ( $stat['mode'] & 0170000 ) === 0100000 && ( $all || $stat['mtime'] < $cutoff ) ) {
					wp_delete_file( $path );
				}
			}
		}
		closedir( $handle );
	}

	private static function collect_batch( $batch, $epoch ) {
		global $wpdb;
		if ( ! $batch ) {
			return array();
		}
		$names = array();
		foreach ( $batch as $meta ) {
			$names[] = orchard_page_cache_revision_name( $epoch, $meta['context']['url'] );
		}
		$names = array_values( array_unique( $names ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per name.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->prefix}orchard_pc_index WHERE option_name IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')', $names ) );
		if ( $wpdb->last_error ) {
			$live = array();
			foreach ( $batch as $meta ) {
				$live[ $meta['hash'] ] = true;
			}
			return $live;
		}
		$revisions = array();
		foreach ( (array) $rows as $row ) {
			$revisions[ $row->option_name ] = (string) $row->option_value;
		}
		$live = array();
		foreach ( $batch as $path => $meta ) {
			$name = orchard_page_cache_revision_name( $epoch, $meta['context']['url'] );
			if ( $meta['context']['rev'] === ( $revisions[ $name ] ?? '' ) ) {
				$live[ $meta['hash'] ] = true;
			} else {
				wp_delete_file( $path );
			}
		}
		return $live;
	}
	private static function holds_only_guard( $dir ) {
		$stat = $dir ? @lstat( $dir ) : false;
		if ( ! $stat || ( $stat['mode'] & 0170000 ) !== 0040000 ) {
			return false;
		}
		$entries = @scandir( $dir );
		if ( ! is_array( $entries ) || array_diff( $entries, array( '.', '..', '.htaccess' ) ) ) {
			return false;
		}
		return ! in_array( '.htaccess', $entries, true ) || self::read_file( $dir . '/.htaccess', strlen( self::GUARD ) ) === self::GUARD;
	}

	private static function remove_directory( $dir ) {
		if ( ! self::holds_only_guard( $dir ) ) {
			return false;
		}
		$aside = $dir . '.removing-' . bin2hex( random_bytes( 6 ) );
		if ( ! @rename( $dir, $aside ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Detach the directory so no new writer can reach it before removal.
			return false;
		}
		if ( self::holds_only_guard( $aside ) ) {
			wp_delete_file( $aside . '/.htaccess' );
			if ( @rmdir( $aside ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the detached, now-empty plugin directory.
				return true;
			}
			self::guard( $aside, true );
		}
		@rename( $aside, $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Return a directory that is still in use, with its guard.
		return false;
	}

	public static function remove_all() {
		$leaf = self::directory( false );
		if ( $leaf ) {
			self::clean_files( $leaf, '/^(?:[0-9a-f]{64}\.(?:html|json)|\.write-[a-zA-Z0-9]+)$/D', true, 0 );
			$site = dirname( $leaf );
			self::remove_directory( $leaf );
			self::remove_directory( $site );
			if ( ! defined( 'ORCHARD_CACHE_DIR' ) ) {
				self::remove_directory( dirname( $site ) );
			}
		}
		$base = self::base_directory( defined( 'ORCHARD_CACHE_DIR' ) ? ORCHARD_CACHE_DIR : sys_get_temp_dir(), false );
		$old = $base ? self::child_directory( $base, self::legacy_name(), false ) : false;
		if ( $old && ( @fileperms( $old ) & 0077 ) === 0 ) {
			self::clean_files( $old, '/^(?:[0-9a-f]{64}\.page|\.write-[a-zA-Z0-9]+)$/D', true, 0 );
			self::remove_directory( $old );
		}
	}

	public static function collect( $all = false ) {
		$ttl = (int) orchard_page_cache_settings()['ttl'];
		$cutoff = time() - max( 3600, $ttl );
		$dir = self::directory( false );
		if ( $all ) {
			self::clean_files( $dir, '/^(?:[0-9a-f]{64}\.(?:html|json)|\.write-[a-zA-Z0-9]+)$/D', true, $cutoff );
		} elseif ( $dir ) {
			$live = array();
			$epoch = get_option( 'orchard_page_cache_epoch' );
			$batch = array();
			foreach ( new DirectoryIterator( $dir ) as $file ) {
				if ( ! preg_match( '/^[a-f0-9]{64}\.json$/D', $file->getFilename() ) || $file->isLink() ) {
					continue;
				}
				$raw = self::read_file( $file->getPathname(), 24576 );
				$meta = json_decode( $raw ?: '', true );
				$ctx = $meta['context'] ?? array();
				if ( isset( $ctx['epoch'], $ctx['url'], $ctx['rev'], $meta['at'], $meta['hash'] ) && $ctx['epoch'] === $epoch
					&& is_string( $ctx['url'] ) && ( ! $ttl || $meta['at'] + $ttl > time() ) ) {
					$batch[ $file->getPathname() ] = $meta;
					if ( count( $batch ) >= 500 ) {
						$live += self::collect_batch( $batch, $epoch );
						$batch = array();
					}
				} else {
					wp_delete_file( $file->getPathname() );
				}
			}
			$live += self::collect_batch( $batch, $epoch );
			foreach ( new DirectoryIterator( $dir ) as $file ) {
				if ( preg_match( '/^([a-f0-9]{64})\.html$/D', $file->getFilename(), $match ) && ! isset( $live[ $match[1] ] ) &&
					! $file->isLink() && $file->getMTime() < time() - 3600 ) {
					wp_delete_file( $file->getPathname() );
				}
			}
			self::clean_files( $dir, '/^\.write-[a-zA-Z0-9]+$/D', false, $cutoff );
		}

		// Retire 1.0.0 data in its original private directory. It never participates in lookup.
		$base = self::base_directory( defined( 'ORCHARD_CACHE_DIR' ) ? ORCHARD_CACHE_DIR : sys_get_temp_dir(), false );
		$old = $base ? self::child_directory( $base, self::legacy_name(), false ) : false;
		if ( $old && ( @fileperms( $old ) & 0077 ) === 0 ) {
			self::clean_files( $old, '/^(?:[0-9a-f]{64}\.page|\.write-[a-zA-Z0-9]+)$/D', $all, $cutoff );
		}
	}
}
