<?php
namespace Orchard\ObjectCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Throwable;
require_once __DIR__ . '/connection.php';

final class Orchard_Object_Store_Failure extends \RuntimeException {}

final class Orchard_Object_Store {
	private $config;
	private $redis;
	private $root;
	private $recovery_option;
	private $socket;
	private $ssl;
	private $strings = array();
	private $singles = 0;
	private $stage   = '';
	private $signing_key;
	private $dispatched = false;
	// Must equal sha1 of cache.lua. The release test checks it.
	private const SCRIPT_SHA = 'ee1644cd8e2669408bca5207097e2c7e51ee834e';
	private $generations = array();
	private $bootstrap_markers;
	private $identity;
	private const CLAIMED = ':recovering';
	private $unrecorded  = false;
	public $error        = '';
	public $calls        = 0;
	public $micros       = 0;

	public function __construct( array $config, $namespace, bool $automatic = false ) {
		$this->config = $config + array(
			'host'       => '127.0.0.1',
			'port'       => 6379,
			'database'   => 0,
			'timeout'    => 0.5,
			'tls'        => false,
			'password'   => '',
			'username'   => '',
			'log'        => false,
			'read_ahead' => true,
			'read_connection' => false,
		);
		$this->recovery_option = $automatic ? 'orchard_object_cache_recovery_auto' : 'orchard_object_cache_recovery_' . hash( 'sha256', (string) $namespace );
		if ( array_key_exists( 'signing_key', $this->config ) ) {
			if ( ! is_string( $this->config['signing_key'] ) || '' === $this->config['signing_key'] ) {
				$this->error = 'Invalid Redis signing key. Set signing_key to a non-empty string or remove it.';
				return;
			}
			$this->signing_key = $this->config['signing_key'];
		}
		if ( $namespace instanceof \Closure ) {
			$this->identity = $namespace;
			return;
		}
		if ( null === $namespace ) {
			$this->error = 'The cache installation identity is unavailable.';
			return;
		}
		$this->root = 'orchard:v1:' . hash( 'sha256', $namespace );
	}

	// A WP-CLI uninstall may continue with the drop-in already loaded in this process.
	public function state(): string {
		if ( '' !== $this->error ) {
			return 'failed';
		}
		return $this->redis ? 'connected' : 'untried';
	}

	public function disconnect_for_uninstall(): void {
		$this->error = 'Redis caching has been deactivated.';
		$this->recovery_option = null;
	}

	public function mark_unconfirmed(): void {
		global $wpdb;
		if ( null === $this->recovery_option ) {
			return;
		}
		if ( ! self::is_unclaimed_marker( $this->read_marker( $this->claim_option() ) ) ) {
			$this->record_unconfirmed();
		}
	}

	private function resolve_identity( bool $keep_markers ): void {
		if ( null === $this->identity ) {
			return;
		}
		list( $namespace, $legacy, $claim ) = ( $this->identity )();
		$this->identity                     = null;
		if ( null === $namespace ) {
			$this->error = 'The cache installation identity is unavailable.';
			throw new Orchard_Object_Store_Failure( 'The cache installation identity is unavailable.' );
		}
		$this->root = 'orchard:v1:' . hash( 'sha256', $namespace );
		if ( $keep_markers && false !== $legacy && false !== $claim ) {
			$this->bootstrap_markers = array( $legacy, $claim );
		}
	}

	private function pending_markers(): array {
		if ( null !== $this->bootstrap_markers ) {
			$markers                 = $this->bootstrap_markers;
			$this->bootstrap_markers = null;
			return $markers;
		}
		return array( $this->read_marker( $this->recovery_option ), $this->read_marker( $this->claim_option() ) );
	}

	private function claim_option(): string {
		return $this->recovery_option . '_claim';
	}

	private function read_marker( string $option ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$marker = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $option ) );
		return $wpdb->last_error ? false : $marker;
	}

	private static function is_unclaimed_marker( $marker ): bool {
		return is_string( $marker ) && '' !== $marker && false === strpos( $marker, self::CLAIMED );
	}

	public function finish_unconfirmed(): void {
		if ( $this->unrecorded && null !== $this->recovery_option ) {
			$this->record_unconfirmed();
		}
	}

	private function record_unconfirmed(): void {
		$recorded = $this->publish_marker( bin2hex( random_bytes( 16 ) ) );
		if ( ! $recorded ) {
			if ( ! $this->unrecorded ) {
				register_shutdown_function( array( $this, 'finish_unconfirmed' ) );
			}
			$this->unrecorded = true;
			$this->fail( new Orchard_Object_Store_Failure( 'Cache recovery could not be recorded. Flush the object cache after database access is restored.' ) );
			return;
		}
		$this->unrecorded = false;
	}

	private function publish_marker( string $token ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->query( $wpdb->prepare( "REPLACE INTO {$wpdb->base_prefix}options (option_name, option_value, autoload) VALUES (%s, %s, 'no'), (%s, %s, 'no')",
			$this->claim_option(), $token, $this->recovery_option, $token ) );
	}

	private function recover( $client ): void {
		global $wpdb;
		list( $legacy, $marker ) = $this->pending_markers();
		if ( false === $legacy || false === $marker ) {
			throw new Orchard_Object_Store_Failure( 'Cache recovery could not be verified.' );
		}
		$claimed = null === $marker ? null : $this->claim_marker( $marker, str_replace( self::CLAIMED, '', $marker ) . self::CLAIMED );
		if ( null === $legacy && null === $claimed ) {
			return;
		}
		// Invalidate once per token, so concurrent workers never evict new data twice.
		if ( 1 !== $this->invalidate_and_queue_cleanup( $client, $this->acknowledgements( $legacy, $claimed ) ) ) {
			throw new Orchard_Object_Store_Failure( 'Cache recovery could not be verified.' );
		}
		$this->retire_marker( $this->claim_option(), $claimed );
		$this->retire_marker( $this->recovery_option, $legacy );
	}

	private function acknowledgements( ?string $legacy, ?string $claimed ): array {
		$tokens = array();
		if ( null !== $legacy ) {
			$tokens[] = $legacy;
		}
		if ( null !== $claimed ) {
			$tokens[] = str_replace( self::CLAIMED, '', $claimed );
		}
		$keys = array();
		foreach ( array_unique( $tokens ) as $token ) {
			$keys[] = $this->root . ':recovered:v2:' . $token;
		}
		return $keys;
	}

	private function retire_marker( string $option, ?string $value ): void {
		global $wpdb;
		if ( null === $value ) {
			return;
		}
		// A failure recorded meanwhile stays pending, and this request bypasses Redis.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$removed = $wpdb->delete( $wpdb->base_prefix . 'options', array( 'option_name' => $option, 'option_value' => $value ) );
		if ( 0 === $removed && null === $this->read_marker( $option ) ) {
			return;
		}
		if ( 1 !== $removed ) {
			throw new Orchard_Object_Store_Failure( 'Cache recovery could not be verified.' );
		}
	}

	private function claim_marker( string $marker, string $claimed ): ?string {
		global $wpdb;
		if ( $marker === $claimed ) {
			return $claimed;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$updated = $wpdb->update( $wpdb->base_prefix . 'options', array( 'option_value' => $claimed ), array( 'option_name' => $this->claim_option(), 'option_value' => $marker ) );
		if ( 1 === $updated ) {
			return $claimed;
		}
		$current = $this->read_marker( $this->claim_option() );
		if ( null === $current ) {
			return null;
		}
		if ( $current !== $claimed ) {
			throw new Orchard_Object_Store_Failure( 'Cache recovery could not be verified.' );
		}
		return $claimed;
	}

	private static function valid_host( string $host ): bool {
		if ( ! preg_match( '/^[a-zA-Z0-9.:[\]_-]+$/D', $host ) ) {
			return false;
		}
		if ( false !== strpbrk( $host, ':[]' ) ) {
			$bracketed   = '[' === $host[0] && ']' === $host[ strlen( $host ) - 1 ];
			$unbracketed = $bracketed ? substr( $host, 1, -1 ) : $host;
			return false === strpbrk( $unbracketed, '[]' ) && false !== filter_var( $unbracketed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}
		return true;
	}

	private function connect() {
		$c = $this->config;
		if ( ! class_exists( 'Redis' ) ) {
			throw new Orchard_Object_Store_Failure( 'PhpRedis is unavailable.' );
		}
		$valid_port = is_int( $c['port'] ) || ( is_string( $c['port'] ) && ctype_digit( $c['port'] ) );
		$valid_db   = is_int( $c['database'] ) || ( is_string( $c['database'] ) && ctype_digit( $c['database'] ) );
		$valid_time = ( is_int( $c['timeout'] ) || is_float( $c['timeout'] ) || ( is_string( $c['timeout'] ) && is_numeric( $c['timeout'] ) ) ) && is_finite( (float) $c['timeout'] );
		if ( ! is_bool( $c['tls'] ) || ! is_string( $c['host'] ) || ! self::valid_host( $c['host'] ) ||
			! is_string( $c['password'] ) || ! is_string( $c['username'] ) ||
			! $valid_port || ! $valid_db || ! $valid_time ||
			(float) $c['timeout'] <= 0 || (int) $c['port'] < 1 || (int) $c['port'] > 65535 || (int) $c['database'] < 0 ) {
			throw new Orchard_Object_Store_Failure( 'Invalid Redis connection settings.' );
		}
		$ssl         = array_intersect_key( $c, array_flip( array( 'cafile', 'capath', 'local_cert', 'local_pk', 'passphrase' ) ) );
		$ssl        += array(
			'verify_peer'       => true,
			'verify_peer_name'  => true,
			'allow_self_signed' => false,
		);
		$this->ssl   = $ssl;
		$host        = ( $c['tls'] ? 'tls://' : '' ) . Orchard_Object_Connection::normalize_host( $c['host'], $c['tls'] );
		$client      = new \Redis();
		$this->stage = $c['tls'] ? 'TLS connection failed. Check the hostname, CA and port.' : 'Redis connection failed. Check the host and port.';
		if ( ! @$client->connect(
			$host,
			(int) $c['port'],
			(float) $c['timeout'],
			null,
			0,
			(float) $c['timeout'],
			$c['tls'] ? array( 'stream' => $ssl ) : array()
		) ) {
			throw new \RuntimeException( 'Redis connection failed.' ); // fail() reports the connection stage.
		}
		if ( $c['password'] !== '' ) {
			$this->stage = 'Redis authentication failed. Check the ACL user and password.';
			$auth        = $c['username'] === '' ? $c['password'] : array( $c['username'], $c['password'] );
			if ( ! $client->auth( $auth ) ) {
				throw new Orchard_Object_Store_Failure( 'Redis authentication failed.' );
			}
		}
		$this->stage = 'Redis database selection failed.';
		if ( $c['database'] && ! $client->select( (int) $c['database'] ) ) {
			throw new Orchard_Object_Store_Failure( 'Redis database selection failed.' );
		}
		$this->resolve_identity( true );
		$this->recover( $client );
		$this->redis  = $client;
	}

	public function is_signed(): bool {
		return null !== $this->signing_key;
	}

	public function signature( string $scope, string $key, string $payload ): ?string {
		if ( null === $this->signing_key ) {
			return null;
		}
		$this->resolve_identity( false );
		$message = '';
		foreach ( array( (string) $this->root, $scope, $key, $payload ) as $part ) {
			$message .= pack( 'N', strlen( $part ) ) . $part;
		}
		return hash_hmac( 'sha256', $message, $this->signing_key, true );
	}

	// Uninstall may only clear the endpoint, database and namespace the installer used.
	public function target_id(): string {
		try {
			$this->resolve_identity( false );
		} catch ( Orchard_Object_Store_Failure $e ) {
			return '';
		}
		if ( null === $this->root ) {
			return '';
		}
		return hash( 'sha256', implode( '|', array( strtolower( $this->config['host'] ), $this->config['port'],
			(int) $this->config['tls'], (int) $this->config['database'], $this->root ) ) );
	}

	public function namespace_key(): string {
		return (string) $this->root;
	}

	public function retire_namespace(): bool {
		return null !== $this->run( 'flush', '' );
	}

	public function remove_namespace(): bool {
		return $this->remove_root( null );
	}

	public function remove_other_namespace( string $root ): bool {
		if ( ! preg_match( '/^orchard:v1:[0-9a-f]{64}$/D', $root ) ) {
			return false;
		}
		return $this->remove_root( $root );
	}

	private function remove_root( ?string $other_root ): bool {
		if ( '' !== $this->error ) {
			return false;
		}
		try {
			$this->resolve_identity( false );
			if ( null === $this->root || $other_root === $this->root ) {
				return false;
			}
			$root = $other_root ?? $this->root;
			$this->connect();
			if ( false === $this->redis->unlink( $root ) ) {
				return false;
			}
			$cursor = '0';
			do {
				// rawCommand distinguishes an empty scan page from a Redis error.
				$page = $this->redis->rawCommand( 'SCAN', $cursor, 'MATCH', $root . ':*', 'COUNT', 256 );
				if ( ! is_array( $page ) || count( $page ) !== 2 || ! is_array( $page[1] ) ) {
					return false;
				}
				if ( $page[1] && false === $this->redis->unlink( $page[1] ) ) {
					return false;
				}
				$cursor = (string) $page[0];
			} while ( '0' !== $cursor );
			return true;
		} catch ( Throwable $e ) {
			$this->fail( $e );
			return false;
		}
	}

	public function can_read_ahead( string $scope, bool $first_directory = false ): bool {
		return $this->config['read_ahead'] && ( $first_directory || isset( $this->generations[ $scope ] ) );
	}

	private function use_socket(): bool {
		if ( ! $this->config['read_connection'] ) {
			return false;
		}
		// Keep short requests on the existing PhpRedis connection.
		if ( ++$this->singles === 8 ) {
			try {
				$this->socket = new Orchard_Object_Connection( $this->config, $this->ssl );
			} catch ( Throwable $e ) {
				// Setup has issued no data writes. PhpRedis remains available.
				$this->socket = null;
			}
		}
		return $this->socket !== null;
	}

	public function flush( string $scope = '' ): bool {
		$retired = $this->run( '' === $scope ? 'flush' : 'flush_group', $scope, array( bin2hex( random_bytes( 16 ) ) ) );
		if ( $retired === null ) {
			$this->mark_unconfirmed();
			return false;
		}
		return true;
	}

	public function sweep_pending( float $seconds = 20.0 ): ?bool {
		if ( $this->error !== '' ) {
			return null;
		}
		$until = microtime( true ) + $seconds;
		try {
			if ( ! $this->redis ) {
				$this->connect();
			}
			do {
				$next = $this->next_sweep();
				if ( null === $next ) {
					return true;
				}
				if ( ! $this->sweep_batch( $next ) ) {
					return null;
				}
			} while ( microtime( true ) < $until );
			return null === $this->next_sweep();
		} catch ( Throwable $e ) {
			$this->fail( $e );
			return null;
		}
	}

	private function pending_sweeps(): string {
		return $this->root . ':pending-sweeps';
	}

	private function next_sweep(): ?string {
		$items = $this->redis->lRange( $this->pending_sweeps(), 0, 0 );
		if ( ! is_array( $items ) ) {
			throw new Orchard_Object_Store_Failure( 'Redis command failed. Check endpoint, ACLs and memory.' );
		}
		return $items[0] ?? null;
	}

	private function sweep_progress(): string {
		return $this->root . ':sweep-progress';
	}

	private function invalidate_and_queue_cleanup( $client, array $acknowledgements ): int {
		$job    = bin2hex( random_bytes( 16 ) );
		$script = "local fresh = false for i = 5, #KEYS do if redis.call('EXISTS', KEYS[i]) == 0 then fresh = true end end " .
			"if fresh then redis.call('UNLINK', KEYS[1]) " .
			"local tail = redis.call('LRANGE', KEYS[3], -1, -1)[1] " .
			"if tail and tail:sub(1, 1) == '|' and not redis.call('HGET', KEYS[4], tail) then " .
			"redis.call('EXPIRE', KEYS[3], 86400) else " .
			"redis.call('HSET', KEYS[2], 'pending', '1') redis.call('EXPIRE', KEYS[2], 86400) " .
			"redis.call('RPUSH', KEYS[3], ARGV[1]) redis.call('EXPIRE', KEYS[3], 86400) end end " .
			"for i = 5, #KEYS do redis.call('SET', KEYS[i], '1', 'EX', 86400) end return 1";
		$keys   = array_merge( array( $this->root, $this->root . ':cleanup:' . $job, $this->pending_sweeps(), $this->sweep_progress() ), $acknowledgements );
		return (int) $client->eval( $script, array_merge( $keys, array( '|' . $job ) ), count( $keys ) );
	}

	private function sweep_batch( string $entry ): bool {
		return $this->sweep_page( $entry, (string) $this->redis->hGet( $this->sweep_progress(), $entry ) );
	}

	private function sweep_page( string $entry, string $progress ): bool {
		list( $generation, $job ) = array_pad( explode( '|', $entry, 2 ), 2, '' );
		$phases = '' === $generation ? array( 'collect', 'protect', 'sweep' ) : array( 'sweep' );
		list( $step, $cursor ) = array_pad( explode( '|', '' === $progress ? '0|0' : $progress, 2 ), 2, '0' );
		$step = (int) $step;
		if ( ! isset( $phases[ $step ] ) ) {
			$this->redis->lRem( $this->pending_sweeps(), $entry, 1 );
			$this->redis->hDel( $this->sweep_progress(), $entry );
			return true;
		}
		$next = isset( $phases[ $step + 1 ] ) ? (string) ( $step + 1 ) : 'done';
		return null !== $this->run( $phases[ $step ], $generation, array( $cursor, $job, $entry, $progress, (string) $step, $next ) );
	}

	private const CLUSTER_ERRORS = array( 'CROSSSLOT', 'MOVED ', 'ASK ', 'CLUSTERDOWN', 'non local key', 'same slot', 'undeclared key' );

	private static function script_failure_message( string $redis_error ): string {
		foreach ( self::CLUSTER_ERRORS as $signature ) {
			if ( stripos( $redis_error, $signature ) !== false ) {
				return 'Redis rejected the cache script because the endpoint is a Redis Cluster or a proxy that requires declared keys. Use a standalone Redis server.';
			}
		}
		return 'Redis command failed. Check endpoint, ACLs and memory.';
	}

	private function read_pipeline( $pipe ): array {
		// A failed GET can look like a nil reply even if the generation check succeeds.
		$this->redis->clearLastError();
		$batch = $pipe->exec();
		$error = $this->redis->getLastError();
		if ( $error || ! is_array( $batch ) || 2 !== count( $batch ) ) {
			throw new Orchard_Object_Store_Failure( 'Redis command failed. Check endpoint, ACLs and memory.' );
		}
		return $batch;
	}

	private function script_call( string $method, ...$args ): array {
		try {
			$reply = $this->redis->$method( ...$args );
			return array( $reply, false === $reply ? $this->redis->getLastError() : null );
		} catch ( \RedisException $e ) {
			return array( false, $e->getMessage() );
		}
	}

	private function fail( Throwable $e ): void {
		$this->error = $e instanceof Orchard_Object_Store_Failure ? $e->getMessage() : ( $this->stage ?: 'Redis configuration error.' );
		if ( $this->config['log'] ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Explicitly enabled by the site's Redis log setting. Only fixed diagnostics are logged.
			error_log( 'Orchard Object Cache: ' . $this->error );
		}
	}

	// A null result opens the circuit for this request. Never retry an ambiguous write.
	public function may_have_applied(): bool {
		return $this->dispatched;
	}

	public function run( string $op, string $scope = '', array $args = array() ): ?array {
		$this->dispatched = false;
		if ( $this->error !== '' ) {
			return null;
		}
		$start = \hrtime( true );
		try {
			if ( ! $this->redis ) {
				$this->connect();
			}
			$this->stage = 'Redis command failed. Check connectivity, ACLs and memory.';
			$root        = $this->root;
			if ( $op === 'flush' ) {
				$this->generations = $this->strings = array();
			} elseif ( $op === 'flush_group' ) {
				unset( $this->generations[ $scope ], $this->strings[ $scope ] );
			}
			$hint = $this->generations[ $scope ] ?? '';
			if ( $op === 'get' && isset( $this->strings[ $scope ] ) ) {
				$prefix = $this->strings[ $scope ]['prefix'];
				$single = \count( $args ) === 1;
				++$this->calls;
				if ( $single && ( $this->socket || $this->use_socket() ) ) {
					try {
						$batch = $this->socket->get( $this->strings[ $scope ]['check'], $prefix . $args[0] );
					} catch ( Orchard_Object_Store_Failure $e ) {
						$this->socket = null;
						$batch        = null;
					}
				} else {
					$pipe = $this->redis->multi( \Redis::PIPELINE );
					if ( $single ) {
						$pipe->get( $prefix . $args[0] );
					} else {
						$keys = array();
						foreach ( $args as $key ) {
							$keys[] = $prefix . $key;
						}
						$pipe->mGet( $keys );
					}
					$pipe->hGet( $root, $scope );
					$batch = $this->read_pipeline( $pipe );
				}
				if ( \is_array( $batch ) && $batch[1] === $hint ) {
					$this->micros += (int) ( ( \hrtime( true ) - $start ) / 1000 );
					return \count( $args ) === 1 ? array( $batch[0] ) : $batch[0];
				}
				unset( $this->generations[ $scope ], $this->strings[ $scope ] );
			} elseif ( $op === 'get' && \count( $args ) > 1 && $hint !== '' && $hint[0] !== '+' ) {
				$pipe = $this->redis->multi( \Redis::PIPELINE );
				$pipe->rawCommand( 'HMGET', $root . ':' . $hint, ...$args );
				$pipe->hGet( $root, $scope );
				++$this->calls;
				$batch = $this->read_pipeline( $pipe );
				if ( \is_array( $batch ) && $batch[1] === $hint && \is_array( $batch[0] ) ) {
					$this->micros += (int) ( ( \hrtime( true ) - $start ) / 1000 );
					return $batch[0];
				}
				unset( $this->generations[ $scope ], $this->strings[ $scope ] );
			}
			$generation = ( $op === 'set' || $op === 'add' || $op === 'replace' ) ? bin2hex( random_bytes( 16 ) ) : '';
			$params     = array_merge( array( $root, $op, $scope, $generation ), $args );
			++$this->calls;
			$this->dispatched = true;
			list( $reply, $error ) = $this->script_call( 'evalSha', self::SCRIPT_SHA, $params, 1 );
			if ( $reply === false && strncmp( (string) $error, 'NOSCRIPT', 8 ) === 0 ) {
				$this->redis->clearLastError();
				++$this->calls;
				list( $reply, $error ) = $this->script_call( 'eval', file_get_contents( __DIR__ . '/cache.lua' ), $params, 1 );
			}
			if ( ! \is_array( $reply ) ) {
				throw new Orchard_Object_Store_Failure( self::script_failure_message( (string) $error ) );
			}
			if ( $op === 'get' || $op === 'set' || $op === 'prime' ) {
				$hint = array_pop( $reply );
				if ( $hint ) {
					if ( ( $this->generations[ $scope ] ?? '' ) !== $hint ) {
						$this->generations[ $scope ] = $hint;
						unset( $this->strings[ $scope ] );
						if ( '~' !== $hint[0] && '!' !== $hint[0] && '+' !== $hint[0] ) {
							$this->strings[ $scope ] = array(
								'prefix' => $root . ':' . $hint . ':',
								'check'  => Orchard_Object_Connection::command( array( 'HGET', $root, $scope ) ),
							);
						}
					}
				} else {
					unset( $this->generations[ $scope ], $this->strings[ $scope ] );
				}
			}
		} catch ( Throwable $e ) {
			$this->fail( $e );
			$reply = null;
		}
		$this->micros += (int) ( ( \hrtime( true ) - $start ) / 1000 );
		return $reply;
	}
}
