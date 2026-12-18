<?php
namespace LearnPress\Background;

use LearnPress\Ajax\AbstractAjax;
use LP_Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Class LPBackgroundAjax
 *
 * Run a method of an AbstractAjax class in background:
 * POST to lp-ajax-handle with 'lp-load-ajax' => method name.
 *
 * Flow:
 * - handle(): build the request now (nonces, cookies of current user) and queue it.
 * - flush() on 'shutdown' (last priority): finish the response to the browser, then send the queue.
 * - send(): via socket without waiting for the response, else wp_remote_post.
 *
 * Cases:
 * - PHP-FPM, LiteSpeed: the browser gets the response before requests are sent.
 * - Other SAPI (mod_php, CLI): requests are sent at the end, the client still waits for them.
 * - handle() during 'shutdown', before flush(): still queued, sent in order.
 * - handle() after flush(): sent immediately.
 * - Non-blocking: the action result is not returned, only transport errors are logged.
 *
 * @since 4.2.9.1
 * @version 1.0.4
 */
class LPBackgroundAjax {
	/**
	 * Wait after writing to the socket before closing it (ms).
	 *
	 * @since 4.5.2
	 */
	const SOCKET_WAIT_BEFORE_CLOSE_MS = 50;

	/**
	 * Requests waiting for flush().
	 *
	 * @var array[] list of [ url, args of wp_remote_post ]
	 */
	protected static $queue = [];

	/**
	 * True once flush() has run: later requests are sent immediately.
	 *
	 * @var bool
	 */
	protected static $flushed = false;

	/**
	 * Build a background request and queue it, or send it now if flush() already ran.
	 * Nonces and cookies are taken now (current user/session), only sending is deferred.
	 *
	 * @param array $data_send POST data, must have 'lp-load-ajax' (method of $ajax_class).
	 * @param array $args args of wp_remote_post, override the defaults.
	 * @param string $ajax_class class of the action (ex: SendEmailAjax::class).
	 * If it declares $action_nonce, a nonce is added to 'data', so only the server can trigger the action.
	 *
	 * @return void
	 */
	public static function handle( array $data_send = [], array $args = [], string $ajax_class = '' ) {
		$url = LP_Settings::url_handle_lp_ajax();

		// 'wp_rest' nonce is always created here - a stale nonce from caller is ignored.
		$data_send = array_merge(
			self::add_action_nonce( $data_send, $ajax_class ),
			[
				'nonce'                        => wp_create_nonce( 'wp_rest' ),
				AbstractAjax::FIELD_BACKGROUND => 1,
			]
		);
		$args      = array_merge(
			[
				'timeout'   => 0.01,
				'blocking'  => false,
				'body'      => $data_send,
				'cookies'   => $_COOKIE ?? [],
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'headers'   => [
					'Referer' => $url,
				],
			],
			$args
		);

		// flush() already ran: nothing will send the queue again.
		if ( self::$flushed ) {
			self::send( $url, $args );
			return;
		}

		if ( empty( self::$queue ) ) {
			if ( did_action( 'shutdown' ) ) {
				// Shutdown running: add_action at the current priority could be skipped, PHP runs this after it.
				register_shutdown_function( [ __CLASS__, 'flush' ] );
			} else {
				// After wp_ob_end_flush_all (priority 1), so output is flushed before finishing the request.
				add_action( 'shutdown', [ __CLASS__, 'flush' ], PHP_INT_MAX );
			}
		}
		self::$queue[] = [ $url, $args ];
	}

	/**
	 * Add the nonce of $ajax_class (if it declares $action_nonce) to field 'data' (JSON) of $data_send.
	 *
	 * @param array $data_send
	 * @param string $ajax_class
	 *
	 * @return array
	 * @since 4.5.2
	 */
	protected static function add_action_nonce( array $data_send, string $ajax_class ): array {
		if ( '' === $ajax_class || ! is_callable( [ $ajax_class, 'create_action_nonce' ] ) ) {
			return $data_send;
		}

		$action_nonce = call_user_func( [ $ajax_class, 'create_action_nonce' ] );
		if ( '' === $action_nonce ) {
			return $data_send;
		}

		$data = json_decode( (string) ( $data_send['data'] ?? '' ), true );
		$data = is_array( $data ) ? $data : [];

		$data[ AbstractAjax::FIELD_ACTION_NONCE ] = $action_nonce;
		$data_send['data']                        = wp_json_encode( $data );

		return $data_send;
	}

	/**
	 * Send queued requests. Run on 'shutdown'.
	 * Finish the response to the browser first when the SAPI allows it (PHP-FPM, LiteSpeed).
	 *
	 * @return void
	 * @since 4.5.2
	 */
	public static function flush() {
		self::$flushed = true;

		if ( empty( self::$queue ) ) {
			return;
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		$queue       = self::$queue;
		self::$queue = [];
		foreach ( $queue as [ $url, $args ] ) {
			self::send( $url, $args );
		}
	}

	/**
	 * Send one request: via socket (fire and forget), else wp_remote_post (non-blocking), log transport errors.
	 *
	 * @param string $url
	 * @param array $args
	 *
	 * @return void
	 */
	protected static function send( string $url, array $args ) {
		if ( self::send_via_socket( $url, $args ) ) {
			return;
		}

		$response = wp_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			error_log(
				sprintf(
					'LPBackgroundAjax: wp_remote_post to %s failed: %s',
					$url,
					$response->get_error_message()
				)
			);
		}
	}

	/**
	 * Write the request to a socket and close it, without waiting for the response.
	 * The receiver keeps running after the close (ignore_user_abort, see AbstractAjax::FIELD_BACKGROUND).
	 *
	 * @param string $url
	 * @param array $args args of wp_remote_post: body, cookies, headers, sslverify, blocking.
	 *
	 * @return bool false: not sent, caller must use wp_remote_post.
	 * @since 4.5.2
	 */
	protected static function send_via_socket( string $url, array $args ): bool {
		/**
		 * Return false to always send with wp_remote_post (ex: host blocks sockets to itself).
		 */
		if ( ! empty( $args['blocking'] )
			|| ! apply_filters( 'learn-press/background-ajax/use-socket', true, $url, $args )
			|| ! self::is_function_usable( 'stream_socket_client' ) ) {
			return false;
		}

		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = (string) ( $parts['host'] ?? '' );
		if ( '' === $host || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return false;
		}

		$is_https     = 'https' === $scheme;
		$default_port = $is_https ? 443 : 80;
		$port         = (int) ( $parts['port'] ?? $default_port );
		$host_header  = $port === $default_port ? $host : $host . ':' . $port;
		$path         = '' !== (string) ( $parts['path'] ?? '' ) ? $parts['path'] : '/';
		if ( '' !== (string) ( $parts['query'] ?? '' ) ) {
			$path .= '?' . $parts['query'];
		}

		$socket = self::open_socket( $url, $host, $port, $is_https, ! empty( $args['sslverify'] ) );
		if ( ! $socket ) {
			return false;
		}

		$request = self::build_socket_request( $host_header, $path, $args );
		if ( ! self::write_all( $socket, $request ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Socket, not a file.
			fclose( $socket );
			// Truncated request is rejected by the server (Content-Length), so sending again is safe.
			error_log( sprintf( 'LPBackgroundAjax: socket to %s could not write the whole request', $url ) );
			return false;
		}

		// nginx drops a request (499, never reaches PHP) when the client closes before it is passed upstream:
		// wait a moment. Measured: 1ms enough on an idle server, 0ms never reaches PHP.
		// shortcut: fixed wait, not a signal from the server; raise it if busy servers drop background requests.
		usleep( self::SOCKET_WAIT_BEFORE_CLOSE_MS * 1000 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Socket, not a file.
		fclose( $socket );

		return true;
	}

	/**
	 * Open a TCP (or TLS for https) connection, log the error on failure.
	 *
	 * @param string $url for the log only.
	 * @param string $host
	 * @param int $port
	 * @param bool $is_https
	 * @param bool $verify verify the TLS certificate.
	 *
	 * @return resource|false
	 * @since 4.5.2
	 */
	protected static function open_socket( string $url, string $host, int $port, bool $is_https, bool $verify ) {
		$context = stream_context_create(
			$is_https ? [
				'ssl' => [
					'peer_name'        => $host,
					'verify_peer'      => $verify,
					'verify_peer_name' => $verify,
				],
			] : []
		);

		$errno  = 0;
		$errstr = '';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled: logged, then wp_remote_post.
		$socket = @stream_socket_client(
			( $is_https ? 'ssl://' : 'tcp://' ) . $host . ':' . $port,
			$errno,
			$errstr,
			1,
			STREAM_CLIENT_CONNECT,
			$context
		);
		if ( ! $socket ) {
			error_log( sprintf( 'LPBackgroundAjax: socket to %s failed: %s (%d)', $url, $errstr, $errno ) );
			return false;
		}

		stream_set_timeout( $socket, 1 );

		return $socket;
	}

	/**
	 * Write all bytes of $data, fwrite on a socket can write only a part.
	 *
	 * @param resource $socket
	 * @param string $data
	 *
	 * @return bool false if not all bytes were written.
	 * @since 4.5.2
	 */
	protected static function write_all( $socket, string $data ): bool {
		$length  = strlen( $data );
		$written = 0;
		while ( $written < $length ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.PHP.NoSilencedErrors.Discouraged -- Socket, not a file.
			$bytes = @fwrite( $socket, substr( $data, $written ) );
			if ( false === $bytes || 0 === $bytes ) {
				return false;
			}
			$written += $bytes;
		}

		return true;
	}

	/**
	 * Build the raw HTTP POST request, same data as wp_remote_post sends.
	 * Cookies/headers with CR, LF (or ';' in a cookie) are dropped: they come from the client ($_COOKIE).
	 *
	 * @param string $host_header host, with ':port' if not the default port.
	 * @param string $path path with query string.
	 * @param array $args args of wp_remote_post: body, cookies, headers.
	 *
	 * @return string
	 * @since 4.5.2
	 */
	protected static function build_socket_request( string $host_header, string $path, array $args ): string {
		$body = $args['body'] ?? '';
		$body = is_array( $body ) ? http_build_query( $body, '', '&' ) : (string) $body;

		$headers = [
			'Host'           => $host_header,
			'User-Agent'     => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
			'Content-Type'   => 'application/x-www-form-urlencoded; charset=UTF-8',
			'Content-Length' => (string) strlen( $body ),
		];
		foreach ( (array) ( $args['headers'] ?? [] ) as $name => $value ) {
			if ( is_scalar( $value ) && ! preg_match( '/[\r\n:]/', (string) $name ) && ! preg_match( '/[\r\n]/', (string) $value ) ) {
				$headers[ (string) $name ] = (string) $value;
			}
		}

		$cookies = [];
		foreach ( (array) ( $args['cookies'] ?? [] ) as $name => $value ) {
			// Raw value, as WP Requests sends it.
			if ( is_scalar( $value ) && ! preg_match( '/[\r\n;=\s]/', (string) $name ) && ! preg_match( '/[\r\n;]/', (string) $value ) ) {
				$cookies[] = $name . '=' . $value;
			}
		}
		if ( ! empty( $cookies ) ) {
			$headers['Cookie'] = implode( '; ', $cookies );
		}
		$headers['Connection'] = 'close';

		$request = 'POST ' . $path . " HTTP/1.1\r\n";
		foreach ( $headers as $name => $value ) {
			$request .= $name . ': ' . $value . "\r\n";
		}

		return $request . "\r\n" . $body;
	}

	/**
	 * Function exists and is not in disable_functions (on PHP 7 a disabled function can still exist).
	 *
	 * @param string $function_name
	 *
	 * @return bool
	 * @since 4.5.2
	 */
	protected static function is_function_usable( string $function_name ): bool {
		if ( ! function_exists( $function_name ) ) {
			return false;
		}

		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );

		return ! in_array( $function_name, $disabled, true );
	}
}
