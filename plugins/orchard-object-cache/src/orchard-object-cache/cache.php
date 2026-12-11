<?php
namespace Orchard\ObjectCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Orchard_Object_Cache {
	private const ZERO_EXPIRY_RETENTION_SECONDS = 604800;
	private const MAX_DECOMPRESSED_BYTES        = 33554432;
	public $cache_hits   = 0;
	public $cache_misses = 0;
	private $local       = array();
	private $globals     = array();
	private $volatile    = array();
	private $blog_prefix;
	private $multisite;
	private $store;
	private $local_hits      = 0;
	private $cold_reads      = array();
	private $ahead           = array();
	private $ahead_budget    = 65536;
	private $read_ahead_hits = 0;
	private $remote_hits     = 0;
	private $prefetched      = 0;
	private $compress;
	private $compressed = 0;
	private $bytes_saved = 0;
	private $decompressed_bytes = 0;
	private $route;
	private $route_groups = array( 'posts' => true, 'post_meta' => true, 'terms' => true, 'term_meta' => true, 'options' => true, 'post-queries' => true, 'term-queries' => true, 'category_relationships' => true, 'post_tag_relationships' => true, 'post_format_relationships' => true );
	private $learned = array();
	private $learned_count = 0;
	private $route_loaded = 0;
	private $route_hits = 0;

	public function __construct( ?Orchard_Object_Store $store = null, ?bool $multisite = null, ?int $blog = null ) {
		$this->compress  = ( settings()['compression'] ?? false ) && function_exists( 'gzcompress' );
		$this->store     = $store ?? make_store();
		$this->multisite = $multisite ?? is_multisite();
		$this->switch_to_blog( $blog ?? (int) get_current_blog_id() );
	}

	public function switch_to_blog( $blog_id ) {
		$this->blog_prefix = 'b' . ( $this->multisite ? (int) $blog_id : 1 ) . ':';
	}

	public function add_global_groups( $groups ) {
		$this->globals += array_fill_keys( (array) $groups, true );
	}

	public function add_non_persistent_groups( $groups ) {
		$this->volatile += array_fill_keys( (array) $groups, true );
		// A plugin can register a group after an earlier read primed other keys.
		foreach ( $this->ahead as $scope => $unused ) {
			$group = substr( $scope, strpos( $scope, ':' ) + 1 );
			if ( isset( $this->volatile[ $group ] ) ) {
				unset( $this->ahead[ $scope ] );
			}
		}
	}

	private static function plans_by_id( $plans ): array {
		if ( isset( $plans['id'] ) ) {
			$plans = array( $plans['id'] => $plans );
		}
		$now = time();
		return array_filter( is_array( $plans ) ? $plans : array(), static function ( $plan ) use ( $now ) {
			$saved = $plan['saved'] ?? null;
			return is_int( $saved ) && $saved <= $now && $saved > $now - 86400;
		} );
	}

	private function scope( $group ): string {
		return ( isset( $this->globals[ $group ] ) ? 'g:' : $this->blog_prefix ) . $group;
	}

	// The NUL prefix cannot start a legacy PHP-serialized value.
	private function encode( array $entry, string $scope, $key ): string {
		$wire = $this->encode_payload( $entry );
		$mac  = $this->store->signature( $scope, (string) $key, $wire );
		return null === $mac ? $wire : "\x00OCS1" . $mac . $wire;
	}

	private function verified_payload( string $wire, string $scope, $key ): ?string {
		$marked  = str_starts_with( $wire, "\x00OCS1" );
		$signed  = $marked && strlen( $wire ) >= 37;
		$payload = $signed ? substr( $wire, 37 ) : $wire;
		$mac     = $this->store->signature( $scope, (string) $key, $payload );
		if ( null === $mac ) {
			return $marked ? null : $wire;
		}
		return $signed && hash_equals( $mac, substr( $wire, 5, 32 ) ) ? $payload : null;
	}

	private function encode_payload( array $entry ): string {
		$plain = serialize( $entry );
		$size  = strlen( $plain );
		if ( ! $this->compress || $size < 1024 || $size > 8388608 ) {
			return $plain;
		}
		$body = gzcompress( $plain, 1 );
		if ( false === $body || strlen( $body ) + 5 >= $size ) {
			return $plain;
		}
		$wire = "\x00OCZ1" . $body;
		++$this->compressed;
		$this->bytes_saved += $size - strlen( $wire );
		return $wire;
	}

	private function decode( string $wire, string $scope, $key, bool &$discard = true ): ?array {
		$discard = true;
		$wire    = $this->verified_payload( $wire, $scope, $key );
		if ( null === $wire ) {
			return null;
		}
		if ( str_starts_with( $wire, "\x00OCZ1" ) ) {
			if ( ! function_exists( 'gzuncompress' ) ) {
				$discard = false;
				return null;
			}
			$remaining = self::MAX_DECOMPRESSED_BYTES - $this->decompressed_bytes;
			if ( $remaining <= 0 ) {
				$discard = false;
				return null;
			}
			$limit = min( 8388608, $remaining );
			$wire  = @gzuncompress( substr( $wire, 5 ), $limit );
			if ( false === $wire ) {
				if ( $remaining < 8388608 ) {
					$discard = false;
				}
				return null;
			}
			$this->decompressed_bytes += strlen( $wire );
		}
		try {
			$entry = @unserialize( $wire );
		} catch ( \Throwable $error ) {
			return null;
		}
		if ( ! is_array( $entry ) || ! array_key_exists( 0, $entry ) || ! isset( $entry[1] ) ) {
			return null;
		}
		$deadline = $entry[1];
		$numeric  = is_int( $deadline ) || is_float( $deadline ) || ( is_string( $deadline ) && is_numeric( $deadline ) );
		if ( $this->store->is_signed() ) {
			if ( ! $numeric || ! is_finite( (float) $deadline ) || (float) $deadline <= 0 || (float) $deadline <= microtime( true ) ) {
				return null;
			}
		} elseif ( 0 !== $deadline && ( ! $numeric || ! is_finite( (float) $deadline ) || (float) $deadline <= microtime( true ) ) ) {
			return null;
		}
		return $entry;
	}

	private function read_entry( $scope, $key, string $wire ): ?array {
		$discard = true;
		$entry   = $this->decode( $wire, $scope, $key, $discard );
		if ( null === $entry && $discard ) {
			$this->store->run( 'discard', $scope, array( $key, $wire ) );
		}
		return $entry;
	}

	private function valid( $key ): bool {
		if ( \is_int( $key ) || ( \is_string( $key ) && \trim( $key ) !== '' ) ) {
			return true;
		}
		// Translation files can themselves use the object cache during bootstrap.
		_doing_it_wrong(
			'WP_Object_Cache',
			did_action( 'init' ) ? esc_html__( 'Cache keys must be integers or non-empty strings.', 'orchard-object-cache' ) : 'Cache keys must be integers or non-empty strings.',
			'6.1.0'
		);
		return false;
	}

	private function present( $scope, $key ): bool {
		if ( ! isset( $this->local[ $scope ][ $key ] ) ) {
			return false;
		}
		if ( $this->local[ $scope ][ $key ][1] && $this->local[ $scope ][ $key ][1] <= \microtime( true ) ) {
			unset( $this->local[ $scope ][ $key ] );
			return false;
		}
		return true;
	}

	private function copy( $value ) {
		return \is_object( $value ) ? clone $value : $value;
	}

	// URL plans wrap raw values so their hits are counted separately.
	private function take_ahead( $scope, $key ) {
		$raw = $this->ahead[ $scope ][ $key ];
		unset( $this->ahead[ $scope ][ $key ] );
		$planned = is_array( $raw );
		$entry   = $this->read_entry( $scope, $key, $planned ? $raw[0] : $raw );
		if ( null === $entry ) {
			return null;
		}
		if ( $planned ) {
			++$this->route_hits;
		} else {
			++$this->read_ahead_hits;
		}
		return $entry;
	}

	// Keep prefetched bytes until Redis confirms either a value or a miss.
	private function read_reply( $scope, $key, ?array $reply, int $index ): ?array {
		if ( isset( $this->ahead[ $scope ][ $key ] ) ) {
			if ( null === $reply ) {
				return $this->take_ahead( $scope, $key );
			}
			unset( $this->ahead[ $scope ][ $key ] );
		}
		$raw = $reply[ $index ] ?? null;
		return \is_string( $raw ) ? $this->read_entry( $scope, $key, $raw ) : null;
	}

	public function get_multiple( $keys, $group = '', $force = false ) {
		$group  = $group ?: 'default';
		$scope  = $this->scope( $group );
		$values = $pending = array();
		$use_local = ! empty( $this->local[ $scope ] ) &&
			( ! $force || isset( $this->volatile[ $group ] ) || $this->store->error !== '' );
		foreach ( $keys as $key ) {
			if ( ! \is_int( $key ) && ! $this->valid( $key ) ) {
				if ( \is_string( $key ) ) {
					$values[ $key ] = false;
				}
				continue;
			}
			$values[ $key ] = false;
			if ( $use_local && $this->present( $scope, $key ) ) {
				$values[ $key ] = $this->copy( $this->local[ $scope ][ $key ][0] );
				++$this->local_hits;
				++$this->cache_hits;
				continue;
			}
			if ( null !== $this->route && ! $force ) {
				$this->learn_key( $group, $key );
			}
			if ( ! $force && isset( $this->ahead[ $scope ][ $key ] ) && null !== ( $entry = $this->take_ahead( $scope, $key ) ) ) {
				$this->local[ $scope ][ $key ] = $entry;
				$values[ $key ] = $this->copy( $entry[0] );
				++$this->cache_hits;
				++$this->remote_hits;
			} else {
				$pending[ $key ] = $key;
			}
		}
		if ( ! $pending ) {
			return $values;
		}
		$batches = \count( $pending ) <= 256 ? array( array_values( $pending ) ) : array_chunk( $pending, 256 );
		foreach ( $batches as $batch ) {
			$reply = isset( $this->volatile[ $group ] ) ? null : $this->store->run( 'get', $scope, $batch );
			$hits  = 0;
			$local_hits = 0;
			foreach ( $batch as $i => $key ) {
				if ( null === $reply && $this->present( $scope, $key ) ) {
					$values[ $key ] = $this->copy( $this->local[ $scope ][ $key ][0] );
					++$local_hits;
					continue;
				}
				$entry = $this->read_reply( $scope, $key, $reply, $i );
				if ( null === $entry ) {
					unset( $this->local[ $scope ][ $key ] );
					continue;
				}
				$this->local[ $scope ][ $key ] = $entry;
				$value                         = $entry[0];
				$values[ $key ]                = \is_object( $value ) ? clone $value : $value;
				++$hits;
			}
			$this->cache_misses += \count( $batch ) - $hits - $local_hits;
			$this->remote_hits  += $hits;
			$this->local_hits   += $local_hits;
			$this->cache_hits   += $hits + $local_hits;
		}
		return $values;
	}

	public function get( $key, $group = '', $force = false, &$found = null ) {
		$group = $group ?: 'default';
		$scope = $this->scope( $group );
		// Only valid int and string keys are cached locally, so a hit skips trimming the key.
		$usable = ! $force || isset( $this->volatile[ $group ] ) || $this->store->error !== '';
		if ( $usable && ( \is_string( $key ) || \is_int( $key ) ) && isset( $this->local[ $scope ][ $key ] ) ) {
			$entry = $this->local[ $scope ][ $key ];
			if ( ! $entry[1] || $entry[1] > \microtime( true ) ) {
				$found = true;
				++$this->local_hits;
				++$this->cache_hits;
				return \is_object( $entry[0] ) ? clone $entry[0] : $entry[0];
			}
			unset( $this->local[ $scope ][ $key ] );
		}
		$found = false;
		if ( ! \is_int( $key ) && ! $this->valid( $key ) ) {
			return false;
		}
		$volatile = isset( $this->volatile[ $group ] );
		if ( null !== $this->route && ! $force ) {
			$this->learn_key( $group, $key );
		}
		$entry = ! $force && isset( $this->ahead[ $scope ][ $key ] ) ? $this->take_ahead( $scope, $key ) : null;
		if ( $entry === null && ! $volatile ) {
			$cold = $this->cold_reads[ $scope ] ?? null;
			// WordPress reads several shared translation directories during bootstrap.
			$first_directory = null === $cold && 'g:translation_files' === $scope;
			if ( ! $force && ( $first_directory || is_string( $cold ) ) && $this->ahead_budget > 0 && $this->store->can_read_ahead( $scope, $first_directory ) ) {
				$this->cold_reads[ $scope ] = false;
				$reply                      = $this->store->run( 'prime', $scope, array( $key, $this->ahead_budget, $cold ?? '' ) );
				for ( $i = 1, $n = \count( $reply ?? array() ); $i < $n; $i += 2 ) {
					$name                           = $reply[ $i ];
					$encoded                        = $reply[ $i + 1 ];
					$this->ahead[ $scope ][ $name ] = $encoded;
					$this->ahead_budget            -= \strlen( $name ) + \strlen( $encoded );
				}
			} else {
				$reply = $this->store->run( 'get', $scope, array( $key ) );
			}
			if ( null === $reply && $this->present( $scope, $key ) ) {
				$found = true;
				++$this->local_hits;
				++$this->cache_hits;
				return $this->copy( $this->local[ $scope ][ $key ][0] );
			}
			$raw   = $reply[0] ?? null;
			$entry = $this->read_reply( $scope, $key, $reply, 0 );
			if ( ! $force && null === $cold && \is_string( $raw ) ) {
				$this->cold_reads[ $scope ] = (string) $key;
			}
		}
		if ( null === $entry ) {
			unset( $this->local[ $scope ][ $key ] );
			++$this->cache_misses;
			return false;
		}
		$this->local[ $scope ][ $key ] = $entry;
		$found                         = true;
		++$this->remote_hits;
		++$this->cache_hits;
		return \is_object( $entry[0] ) ? clone $entry[0] : $entry[0];
	}

	public function start_route( string $path, bool $rendering = true ) {
		$id = hash( 'sha256', $path );
		if ( null !== $this->route ) {
			if ( $this->route['id'] === $id && $this->route['blog'] === $this->blog_prefix ) {
				if ( $rendering ) {
					$this->route['rendering'] = true;
				}
				return;
			}
			$this->finish_route();
		}
		// A fixed number of slots bounds metadata even on sites with millions of URLs.
		$slot = hexdec( substr( $id, 0, 3 ) );
		$plans = $this->get( $slot, 'orchard-url-plans' );
		$plans = self::plans_by_id( $plans );
		$plan = $plans[ $id ] ?? null;
		if ( is_array( $plan ) && ( $plan['id'] ?? '' ) === $id ) {
			$args = array( $this->ahead_budget );
			$remaining = 64;
			foreach ( $plan['keys'] as $group => $keys ) {
				if ( ! isset( $this->route_groups[ $group ] ) || isset( $this->volatile[ $group ] ) ) {
					continue;
				}
				$scope = $this->scope( $group );
				$keys = array_filter( $keys, function ( $key ) use ( $scope ) {
					return ! isset( $this->ahead[ $scope ][ $key ] ) && ! $this->present( $scope, $key );
				} );
				if ( $keys ) {
					$keys = array_slice( $keys, 0, $remaining );
					$remaining -= count( $keys );
					$args[] = $scope;
					$args[] = count( $keys );
					array_push( $args, ...$keys );
					if ( ! $remaining ) {
						break;
					}
				}
			}
			if ( count( $args ) > 1 && $this->ahead_budget > 0 ) {
				$items = $this->store->run( 'route_prime', '', $args ) ?? array();
				for ( $i = 0, $n = count( $items ); $i < $n; $i += 3 ) {
					$scope = $items[ $i ];
					$key   = $items[ $i + 1 ];
					$value = $items[ $i + 2 ];
					$this->ahead[ $scope ][ $key ] = array( $value );
					$this->ahead_budget -= strlen( $scope ) + strlen( $key ) + strlen( $value );
					++$this->route_loaded;
				}
			}
		}
		$this->route = array( 'slot' => $slot, 'id' => $id, 'blog' => $this->blog_prefix, 'plans' => $plans, 'rendering' => $rendering );
	}

	private function learn_key( $group, $key ) {
		if ( isset( $this->route_groups[ $group ] ) && ! isset( $this->volatile[ $group ] ) &&
			$this->route['blog'] === $this->blog_prefix && $this->learned_count < 64 &&
			strlen( (string) $key ) <= 128 && ! isset( $this->learned[ $group ][ $key ] ) ) {
			$this->learned[ $group ][ $key ] = $key;
			++$this->learned_count;
		}
	}

	public function finish_route() {
		if ( null === $this->route ) {
			return;
		}
		$route = $this->route;
		$this->route = null;
		if ( $route['rendering'] && $route['blog'] === $this->blog_prefix && $this->learned_count >= 3 ) {
			ksort( $this->learned, SORT_STRING );
			$keys = array_map( static function ( $group ) {
				ksort( $group, SORT_STRING );
				return array_values( $group );
			}, $this->learned );
			$plans = self::plans_by_id( $route['plans'] );
			$previous = $plans[ $route['id'] ] ?? null;
			if ( ! $previous || $previous['keys'] !== $keys || time() - $previous['saved'] > 3600 ) {
				unset( $plans[ $route['id'] ] );
				$plans[ $route['id'] ] = array( 'id' => $route['id'], 'keys' => $keys, 'saved' => time() );
				// A busy path must never extend the retention of a quieter sibling.
				$plans = array_slice( $plans, -4, null, true );
				$ttl = min( array_column( $plans, 'saved' ) ) + 86400 - (int) ceil( microtime( true ) );
				if ( $ttl > 0 ) {
					$this->set( $route['slot'], $plans, 'orchard-url-plans', $ttl );
				}
			}
		}
		$this->learned = array();
		$this->learned_count = 0;
	}

	public function prefetch( array $keys, $group = '' ) {
		$before = $this->remote_hits;
		$this->get_multiple( $keys, $group );
		$loaded            = $this->remote_hits - $before;
		$this->prefetched += $loaded;
		return $loaded;
	}

	private function deadline( $expire ) {
		$seconds = (int) $expire;
		if ( $seconds > 0 ) {
			// A decimal string keeps millisecond precision under any PHP serialize_precision setting.
			return sprintf( '%.3F', \microtime( true ) + $seconds );
		}
		// Signed zero-expiry entries bind the retention ceiling inside the authenticated envelope.
		return $this->store->is_signed() ? sprintf( '%.3F', \microtime( true ) + self::ZERO_EXPIRY_RETENTION_SECONDS ) : 0;
	}

	private function redis_expiry( $deadline ) {
		return $deadline ? '@' . str_replace( '.', '', $deadline ) : self::ZERO_EXPIRY_RETENTION_SECONDS;
	}

	private function write( string $op, array $data, $group, $expire ): array {
		$group  = $group ?: 'default';
		$scope  = $this->scope( $group );
		$until  = $this->deadline( $expire );
		$result = array_fill_keys( array_keys( $data ), false );
		if ( $op === 'add' && wp_suspend_cache_addition() ) {
			return $result;
		}
		// With the circuit open there is no Redis payload to bound. Check the
		// recovery marker once per bulk operation, never across separate calls.
		$batches = $this->store->error !== '' || \count( $data ) <= 256 ? array( $data ) : array_chunk( $data, 256, true );
		foreach ( $batches as $batch ) {
			$args       = array( $this->redis_expiry( $until ) );
			$entries    = array();
			$persistent = ! isset( $this->volatile[ $group ] ) && $this->store->error === '';
			foreach ( $batch as $key => $value ) {
				if ( ! \is_int( $key ) && ! $this->valid( $key ) ) {
					continue;
				}
				$entry = array( \is_object( $value ) ? clone $value : $value, $until );
				if ( $persistent ) {
					try {
						$encoded = $this->encode( $entry, $scope, $key );
					} catch ( Orchard_Object_Store_Failure $e ) {
						$persistent = false;
						$encoded    = null;
					} catch ( \Throwable $e ) {
						continue;
					}
					if ( null !== $encoded ) {
						$args[] = $key;
						$args[] = $encoded;
					}
				}
				$entries[ $key ] = $entry;
			}
			$reply = $persistent && $entries ? $this->store->run( $op, $scope, $args ) : null;
			$reached = $persistent && $entries && $this->store->may_have_applied();
			if ( null === $reply && $entries && ! isset( $this->volatile[ $group ] ) && ( 'add' !== $op || $reached ) ) {
				$this->store->mark_unconfirmed();
			}
			if ( $op === 'set' ) {
				if ( empty( $this->local[ $scope ] ) ) {
					$this->local[ $scope ] = $entries;
				} else {
					foreach ( $entries as $key => $entry ) {
						$this->local[ $scope ][ $key ] = $entry;
					}
				}
				foreach ( $entries as $key => $entry ) {
					unset( $this->ahead[ $scope ][ $key ] );
					$result[ $key ] = true;
				}
				continue;
			}
			// A persistent conditional write needs confirmation from Redis, even in fallback mode.
			if ( null === $reply && ! isset( $this->volatile[ $group ] ) ) {
				if ( 'add' === $op ) {
					$this->keep_unconfirmed_additions( $scope, $entries );
				}
				continue;
			}
			$i = 0;
			foreach ( $entries as $key => $entry ) {
				if ( $reply === null ) {
					$exists = $this->present( $scope, $key );
					$ok     = $op === 'replace' ? $exists : ! $exists;
				} else {
					$ok = (bool) $reply[ $i++ ];
				}
				unset( $this->ahead[ $scope ][ $key ] );
				if ( $ok ) {
					$this->local[ $scope ][ $key ] = $entry;
				} elseif ( $reply !== null ) {
					unset( $this->local[ $scope ][ $key ] );
				}
				$result[ $key ] = $ok;
			}
		}
		return $result;
	}

	private function keep_unconfirmed_additions( string $scope, array $entries ): void {
		foreach ( $entries as $key => $entry ) {
			if ( ! $this->present( $scope, $key ) ) {
				$this->local[ $scope ][ $key ] = $this->prefetched_entry( $scope, $key ) ?? $entry;
			}
		}
	}

	private function prefetched_entry( string $scope, $key ): ?array {
		if ( ! isset( $this->ahead[ $scope ][ $key ] ) ) {
			return null;
		}
		$raw = $this->ahead[ $scope ][ $key ];
		unset( $this->ahead[ $scope ][ $key ] );
		$discard = false;
		return $this->decode( \is_array( $raw ) ? $raw[0] : $raw, $scope, $key, $discard );
	}

	private function one( string $op, $key, $value, $group, $expire ) {
		if ( ! $this->valid( $key ) ) {
			return false;
		}
		return $this->write( $op, array( $key => $value ), $group, $expire )[ $key ];
	}

	public function set( $key, $data, $group = '', $expire = 0 ) {
		if ( ! $this->valid( $key ) ) {
			return false;
		}
		$group = $group ?: 'default';
		$scope = $this->scope( $group );
		$until = $this->deadline( $expire );
		$entry = array( \is_object( $data ) ? clone $data : $data, $until );
		if ( ! isset( $this->volatile[ $group ] ) ) {
			if ( '' !== $this->store->error ) {
				$this->store->mark_unconfirmed();
			} else {
				try {
					$raw = $this->encode( $entry, $scope, $key );
				} catch ( Orchard_Object_Store_Failure $error ) {
					$this->store->mark_unconfirmed();
					$raw = null;
				} catch ( \Throwable $error ) {
					return false;
				}
				if ( null !== $raw && null === $this->store->run( 'set', $scope, array( $this->redis_expiry( $until ), $key, $raw ) ) ) {
					$this->store->mark_unconfirmed();
				}
			}
		}
		unset( $this->ahead[ $scope ][ $key ] );
		$this->local[ $scope ][ $key ] = $entry;
		return true;
	}

	public function add( $key, $data, $group = '', $expire = 0 ) {
		return $this->one( 'add', $key, $data, $group, $expire );
	}

	public function replace( $key, $data, $group = '', $expire = 0 ) {
		return $this->one( 'replace', $key, $data, $group, $expire );
	}

	public function set_multiple( array $data, $group = '', $expire = 0 ) {
		return $this->write( 'set', $data, $group, $expire );
	}

	public function add_multiple( array $data, $group = '', $expire = 0 ) {
		return $this->write( 'add', $data, $group, $expire );
	}

	public function delete_multiple( array $keys, $group = '' ) {
		$group  = $group ?: 'default';
		$scope  = $this->scope( $group );
		$result = $pending = array();
		foreach ( $keys as $key ) {
			if ( $this->valid( $key ) ) {
				$result[ $key ] = isset( $this->volatile[ $group ] ) && $this->present( $scope, $key );
				unset( $this->local[ $scope ][ $key ] );
				unset( $this->ahead[ $scope ][ $key ] );
				$pending[ $key ] = $key;
			} elseif ( \is_string( $key ) ) {
				$result[ $key ] = false;
			}
		}
		if ( $pending && ! isset( $this->volatile[ $group ] ) ) {
			foreach ( $this->store->error !== '' ? array( $pending ) : array_chunk( $pending, 256 ) as $batch ) {
				$reply = $this->store->run( 'delete', $scope, $batch );
				if ( null === $reply ) {
					$this->store->mark_unconfirmed();
				}
				foreach ( $reply ?? array() as $i => $deleted ) {
					$result[ $batch[ $i ] ] = (bool) $deleted;
				}
			}
		}
		return $result;
	}

	public function delete( $key, $group = '' ) {
		$result = $this->delete_multiple( array( $key ), $group );
		return reset( $result );
	}

	private function change( $key, $offset, $group ) {
		$group = $group ?: 'default';
		$scope = $this->scope( $group );
		if ( ! $this->valid( $key ) ) {
			return false;
		}
		for ( $attempt = 0; $attempt < 32; ++$attempt ) {
			$raw = null;
			if ( isset( $this->volatile[ $group ] ) ) {
				$entry = $this->present( $scope, $key ) ? $this->local[ $scope ][ $key ] : null;
			} else {
				$reply = $this->store->run( 'get', $scope, array( $key ) );
				if ( null === $reply ) {
					return false;
				}
				$raw   = $reply[0] ?? null;
				$entry = \is_string( $raw ) ? $this->read_entry( $scope, $key, $raw ) : null;
			}
			if ( null === $entry ) {
				unset( $this->local[ $scope ][ $key ], $this->ahead[ $scope ][ $key ] );
				return false;
			}
			$entry[0] = \max( 0, ( is_numeric( $entry[0] ) ? $entry[0] : 0 ) + $offset );
			if ( $raw !== null ) {
				$reply = $this->store->run( 'cas', $scope, array( $key, $raw, $this->encode( $entry, $scope, $key ), $entry[1] ) );
				if ( $reply === null ) {
					if ( $this->store->may_have_applied() ) {
						$this->store->mark_unconfirmed();
					}
					return false;
				}
				if ( -1 === $reply[0] ) {
					unset( $this->local[ $scope ][ $key ], $this->ahead[ $scope ][ $key ] );
					return false;
				}
				if ( ! $reply[0] ) {
					// Let overlapping writers finish before rereading the counter.
					if ( $attempt >= 3 ) {
						usleep( random_int( 25, 250 ) );
					}
					continue;
				}
			}
			unset( $this->ahead[ $scope ][ $key ] );
			$this->local[ $scope ][ $key ] = $entry;
			return $entry[0];
		}
		unset( $this->local[ $scope ][ $key ], $this->ahead[ $scope ][ $key ] );
		return false;
	}

	public function incr( $key, $offset = 1, $group = '' ) {
		return $this->change( $key, (int) $offset, $group );
	}

	public function decr( $key, $offset = 1, $group = '' ) {
		return $this->change( $key, - (int) $offset, $group );
	}

	public function disconnect_for_uninstall(): void {
		$this->store->disconnect_for_uninstall();
		$this->flush_runtime();
	}

	public function flush_runtime() {
		$this->local              = $this->ahead = $this->cold_reads = array();
		$this->ahead_budget       = 65536;
		$this->decompressed_bytes = 0;
		return true;
	}

	public function reset() {
		$this->ahead        = $this->cold_reads = array();
		$this->ahead_budget = 65536;
		foreach ( array_keys( $this->local ) as $scope ) {
			if ( $scope[0] !== 'g' ) {
				unset( $this->local[ $scope ] );
			}
		}
	}

	public function flush() {
		$this->flush_runtime();
		return $this->store->flush();
	}

	public function sweep_pending( float $seconds = 20.0 ): ?bool {
		return $this->store->sweep_pending( $seconds );
	}

	public function connection_error(): string {
		return $this->store->error;
	}

	public function connection_state(): string {
		return $this->store->state();
	}

	public function flush_group( $group ) {
		$group = $group ?: 'default';
		$scope = $this->scope( $group );
		unset( $this->local[ $scope ], $this->ahead[ $scope ], $this->cold_reads[ $scope ] );
		return isset( $this->volatile[ $group ] ) || $this->store->flush( $scope );
	}

	public function metrics(): array {
		return array(
			'requests'        => 1,
			'url_prefetch_hits' => $this->route_hits,
			'url_prefetched'  => $this->route_loaded,
			'compressed_encodings' => $this->compressed,
			'encoded_bytes_saved'  => $this->bytes_saved,
			'local_hits'      => $this->local_hits,
			'redis_hits'      => $this->remote_hits,
			'misses'          => $this->cache_misses,
			'prefetched'      => $this->prefetched,
			'read_ahead_hits' => $this->read_ahead_hits,
			'redis_calls'     => $this->store->calls,
			'redis_us'        => $this->store->micros,
		);
	}

	public function stats() {
		if ( ! did_action( 'init' ) ) {
			echo '<p>Cache hits: ' . (int) $this->cache_hits . ' &middot; Misses: ' . (int) $this->cache_misses . '</p>';
			return;
		}
		/* translators: 1: Number of cache hits, 2: Number of cache misses. */
		echo '<p>' . esc_html( sprintf( __( 'Cache hits: %1$s · Misses: %2$s', 'orchard-object-cache' ), number_format_i18n( $this->cache_hits ), number_format_i18n( $this->cache_misses ) ) ) . '</p>';
	}

	public function history(): array {
		$hours = array();
		$now = time();
		for ( $i = 0; $i < 24; ++$i ) {
			$hours[] = gmdate( 'YmdH', $now - 3600 * $i );
		}
		$buckets = $this->store->run( 'history', '', $hours ) ?? array();
		$rows = array();
		foreach ( $buckets as $i => $pairs ) {
			if ( ! $pairs ) {
				continue;
			}
			$row = array();
			for ( $j = 0; $j < count( $pairs ); $j += 2 ) {
				$row[ $pairs[ $j ] ] = (int) $pairs[ $j + 1 ];
			}
			$rows[ $hours[ $i ] ] = $row;
		}
		return $rows;
	}

	public function record( string $context = 'frontend' ) {
		$args = array();
		$metrics = $this->metrics();
		$metrics[ $context . '_requests' ] = 1;
		$metrics[ $context . '_redis_us' ] = $metrics['redis_us'];
		$metrics['requests_20ms_plus'] = (int) ( $metrics['redis_us'] >= 20000 );
		foreach ( $metrics as $name => $value ) {
			$args[] = $name;
			$args[] = $value;
		}
		$this->store->run( 'record', gmdate( 'YmdH' ), $args );
	}

	public function hourly(): ?array {
		$pairs = $this->store->run( 'stats', gmdate( 'YmdH' ) );
		if ( $pairs === null ) {
			return null;
		}
		$metrics = array_fill_keys( array_keys( $this->metrics() ), 0 );
		for ( $i = 0; $i < \count( $pairs ); $i += 2 ) {
			$metrics[ $pairs[ $i ] ] = (int) $pairs[ $i + 1 ];
		}
		return $metrics;
	}

	public function health(): string {
		$token = bin2hex( random_bytes( 12 ) );
		$group = 'orchard-health';
		$this->set( $token, $token, $group, 10 );
		$read    = $this->get( $token, $group, true );
		$removed = $this->delete( $token, $group );
		if ( $this->store->error !== '' ) {
			return $this->store->error;
		}
		return $read === $token && $removed ? '' : 'The Redis write/read/delete check failed.';
	}
}
