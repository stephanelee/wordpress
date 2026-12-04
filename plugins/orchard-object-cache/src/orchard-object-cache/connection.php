<?php
namespace Orchard\ObjectCache;

/** Binary-safe RESP2 connection for paired reads on hot string groups. */
final class Orchard_Object_Connection {
	private $stream;
	private $socket;

	public function __construct( array $config, array $ssl ) {
		$scheme       = $config['tls'] ? 'tls://' : 'tcp://';
		$context      = stream_context_create( array( 'ssl' => $ssl ) );
		$timeout      = (float) $config['timeout'];
		$this->stream = @stream_socket_client( $scheme . $config['host'] . ':' . $config['port'], $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context );
		if ( ! $this->stream ) {
			throw new Orchard_Object_Store_Failure( 'Redis connection failed.' );
		}
		stream_set_timeout( $this->stream, (int) $timeout, (int) ( ( $timeout - (int) $timeout ) * 1000000 ) );
		if ( '' !== $config['password'] ) {
			$args = '' === $config['username'] ? array( 'AUTH', $config['password'] ) : array( 'AUTH', $config['username'], $config['password'] );
			$this->send( self::command( $args ) );
			$this->expect_ok();
		}
		if ( $config['database'] ) {
			$this->send( self::command( array( 'SELECT', $config['database'] ) ) );
			$this->expect_ok();
		}
		if ( ! $config['tls'] && function_exists( 'socket_import_stream' ) ) {
			$socket = socket_import_stream( $this->stream );
			$limit  = array(
				'sec'  => (int) $timeout,
				'usec' => \max( 1, (int) ( ( $timeout - (int) $timeout ) * 1000000 ) ),
			);
			if ( $socket && socket_set_option( $socket, SOL_SOCKET, SO_RCVTIMEO, $limit ) && socket_set_option( $socket, SOL_SOCKET, SO_SNDTIMEO, $limit ) ) {
				$this->socket = $socket;
			}
		}
	}

	public static function command( array $args ): string {
		$request = '*' . \count( $args ) . "\r\n";
		foreach ( $args as $arg ) {
			$request .= '$' . \strlen( (string) $arg ) . "\r\n" . $arg . "\r\n";
		}
		return $request;
	}

	private function send( string $request ): void {
		do {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes RESP to a Redis network stream.
			$written = $this->socket ? @socket_write( $this->socket, $request ) : @fwrite( $this->stream, $request );
			if ( ! $written ) {
				throw new Orchard_Object_Store_Failure( 'Redis socket write failed.' );
			}
			if ( \strlen( $request ) === $written ) {
				return;
			}
			$request = \substr( $request, $written );
		} while ( true );
	}

	private function expect_ok(): void {
		if ( "+OK\r\n" !== fgets( $this->stream, 128 ) ) {
			throw new Orchard_Object_Store_Failure( 'Redis command was not acknowledged.' );
		}
	}

	private function receive( int $limit ): string {
		if ( $this->socket ) {
			$size = @socket_recv( $this->socket, $chunk, $limit, 0 );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads binary RESP from a Redis network stream.
			$chunk = fread( $this->stream, $limit );
			$size  = \strlen( (string) $chunk );
		}
		if ( ! $size ) {
			throw new Orchard_Object_Store_Failure( 'Incomplete Redis reply.' );
		}
		return $chunk;
	}

	private function bulk( string &$buffer, int &$offset ) {
		while ( false === ( $end = \strpos( $buffer, "\r\n", $offset ) ) ) {
			if ( \strlen( $buffer ) - $offset > 16 ) {
				throw new Orchard_Object_Store_Failure( 'Invalid Redis bulk header.' );
			}
			$buffer .= $this->receive( 8192 );
		}
		$header = \substr( $buffer, $offset, $end - $offset );
		$offset = $end + 2;
		if ( '$-1' === $header ) {
			return false;
		}
		if ( ! preg_match( '/^\$([0-9]{1,9})$/D', $header, $size ) ) {
			throw new Orchard_Object_Store_Failure( 'Invalid Redis bulk reply.' );
		}
		$size = (int) $size[1];
		$end  = $offset + $size;
		while ( \strlen( $buffer ) < $end + 2 ) {
			$buffer .= $this->receive( \min( 65536, $end + 2 - \strlen( $buffer ) ) );
		}
		if ( \substr( $buffer, $end, 2 ) !== "\r\n" ) {
			throw new Orchard_Object_Store_Failure( 'Invalid Redis bulk terminator.' );
		}
		$value  = \substr( $buffer, $offset, $size );
		$offset = $end + 2;
		return $value;
	}

	public function get( string $check, string $key ): array {
		$this->send( "*2\r\n\$3\r\nGET\r\n$" . \strlen( $key ) . "\r\n" . $key . "\r\n" . $check );
		$buffer = $this->receive( 8192 );
		$offset = 0;
		$value  = $this->bulk( $buffer, $offset );
		return array( $value, $this->bulk( $buffer, $offset ) );
	}
}
