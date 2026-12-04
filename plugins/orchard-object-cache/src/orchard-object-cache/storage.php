<?php
namespace Orchard\ObjectCache;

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
	private $dispatched = false;
	// The release test checks this against cache.lua. Redis normally has the script.
	private const SCRIPT_SHA = '62b30d39cf0df5cab0b1373c568f7a04549ae88e';
	private $generations = array();
	private $bootstrap_marker;
	private $identity;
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

	// Use SQL directly: the option API itself calls the object cache.
	public function mark_unconfirmed(): void {
		global $wpdb;
		if ( null === $this->recovery_option ) {
			return;
		}
		// A fresh token for each failure prevents a concurrent recovery from acknowledging a later write.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$recorded = $wpdb->replace( $wpdb->base_prefix . 'options', array( 'option_name' => $this->recovery_option,
			'option_value' => bin2hex( random_bytes( 16 ) ), 'autoload' => 'no' ) );
		if ( false === $recorded ) {
			$this->fail( new Orchard_Object_Store_Failure( 'Cache recovery could not be recorded. Flush the object cache after database access is restored.' ) );
		}
	}

	private function resolve_identity( bool $keep_marker ): void {
		if ( null === $this->identity ) {
			return;
		}
		list( $namespace, $marker ) = ( $this->identity )();
		$this->identity             = null;
		if ( null === $namespace ) {
			throw new Orchard_Object_Store_Failure( 'The cache installation identity is unavailable.' );
		}
		$this->root = 'orchard:v1:' . hash( 'sha256', $namespace );
		if ( $keep_marker && false !== $marker ) {
			$this->bootstrap_marker = array( $marker );
		}
	}

	private function pending_marker(): ?string {
		global $wpdb;
		if ( null !== $this->bootstrap_marker ) {
			list( $marker )         = $this->bootstrap_marker;
			$this->bootstrap_marker = null;
			return $marker;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read the shared marker before allowing any Redis reads.
		$marker = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $this->recovery_option ) );
		if ( $wpdb->last_error ) {
			throw new Orchard_Object_Store_Failure( 'Cache recovery could not be verified.' );
		}
		return $marker;
	}

	private function recover( $client ): void {
		global $wpdb;
		$table = $wpdb->base_prefix . 'options';
		$token = $this->pending_marker();
		if ( null === $token ) {
			return;
		}
		// Invalidate the generation directory once per token. Concurrent workers must not evict new data twice.
		$script = "if redis.call('EXISTS', KEYS[2]) == 0 then redis.call('UNLINK', KEYS[1]); redis.call('SET', KEYS[2], '1', 'EX', 86400) end return 1";
		if ( 1 !== $client->eval( $script, array( $this->root, $this->root . ':recovered:' . $token ), 2 ) ) {
			throw new Orchard_Object_Store_Failure( 'Cache recovery could not be verified.' );
		}
		// If a new failure raced with us, leave it pending and bypass Redis for this request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$removed = $wpdb->delete( $table, array( 'option_name' => $this->recovery_option, 'option_value' => $token ) );
		if ( 0 === $removed ) {
			// Another worker may already have acknowledged this exact marker.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$pending = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $this->recovery_option ) );
			if ( null === $pending && ! $wpdb->last_error ) {
				return;
			}
		}
		if ( 1 !== $removed ) {
			throw new Orchard_Object_Store_Failure( 'Cache recovery could not be verified.' );
		}
	}

	private function connect() {
		$c = $this->config;
		if ( ! class_exists( 'Redis' ) ) {
			throw new Orchard_Object_Store_Failure( 'PhpRedis is unavailable.' );
		}
		if ( ! is_bool( $c['tls'] ) || ! preg_match( '/^[a-zA-Z0-9.:[\]_-]+$/D', $c['host'] ) ||
			$c['timeout'] <= 0 || $c['port'] < 1 || $c['port'] > 65535 || $c['database'] < 0 ) {
			throw new Orchard_Object_Store_Failure( 'Invalid Redis connection settings.' );
		}
		$ssl         = array_intersect_key( $c, array_flip( array( 'cafile', 'capath', 'local_cert', 'local_pk', 'passphrase' ) ) );
		$ssl        += array(
			'verify_peer'       => true,
			'verify_peer_name'  => true,
			'allow_self_signed' => false,
		);
		$this->ssl   = $ssl;
		$host        = ( $c['tls'] ? 'tls://' : '' ) . $c['host'];
		$client      = new \Redis();
		$this->stage = $c['tls'] ? 'TLS connection failed. Check the hostname, CA and port.' : 'Redis connection failed. Check the host and port.';
		if ( ! @$client->connect(
			$host,
			(int) $c['port'],
			(float) $c['timeout'],
			null,
			0,
			(float) $c['timeout'],
			$c['tls'] ? array( 'stream' => $ssl ) : null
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

	// Bind uninstall permission to the endpoint, database and namespace used by the installer.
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

	public function remove_namespace(): bool {
		if ( '' !== $this->error ) {
			return false;
		}
		try {
			$this->connect();
			if ( false === $this->redis->unlink( $this->root ) ) {
				return false;
			}
			$cursor = '0';
			do {
				// rawCommand distinguishes an empty scan page from a Redis error.
				$page = $this->redis->rawCommand( 'SCAN', $cursor, 'MATCH', $this->root . ':*', 'COUNT', 256 );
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

	/** Invalidate first, then reclaim retired storage before reporting success. */
	public function flush( string $scope = '' ): bool {
		$full    = $scope === '';
		$job     = $full ? bin2hex( random_bytes( 16 ) ) : '';
		$retired = $full ? $this->run( 'flush', '', array( $job ) ) : $this->run( 'flush_group', $scope );
		if ( $retired === null ) {
			$this->mark_unconfirmed();
			return false;
		}
		if ( ! $full && ! $retired[0] ) {
			return true;
		}
		$generation = $full ? '' : $retired[0];
		$phases     = $full ? array( 'collect', 'protect', 'sweep' ) : array( 'sweep' );
		foreach ( $phases as $phase ) {
			$cursor = '0';
			do {
				$page = $this->run( $phase, $generation, array( $cursor, $job ) );
				if ( $page === null ) {
					return false;
				}
				$cursor = (string) $page[0];
			} while ( $cursor !== '0' );
		}
		return true;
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
						// Resolve the read against the current generation on the primary connection.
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
					$batch = $pipe->hGet( $root, $scope )->exec();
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
				$batch = $pipe->exec();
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
