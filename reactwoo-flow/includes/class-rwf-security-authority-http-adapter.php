<?php
/**
 * Dormant raw HTTP adapter for the D3 v2 receiver. NOT mounted: no hooks,
 * routes, rewrite rules or credentials are registered here. A future,
 * separately approved mount would call handle() from an early bootstrap
 * (before WP REST) and exit.
 *
 * PHP SAPIs fold duplicate request headers into one HTTP_* value ("a, b").
 * The four X-RW-Flow-* values have comma-free strict formats (UUID, digits,
 * hex), so a folded duplicate fails verification exactly like a duplicate.
 * Each is passed to the verifier as one raw pair; no other header is used.
 *
 * TLS comes only from the server's own HTTPS flag. X-Forwarded-* is never
 * trusted here; a trusted-proxy allowlist is a separate security decision.
 * The response is written raw (status, exact Content-Type, signature,
 * Content-Length, exact bytes) so WP REST never re-encodes it.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-authority-receiver.php';

final class RWF_Security_Authority_Http_Adapter {
	const HEADERS = array(
		'HTTP_X_RW_FLOW_INSTALLATION' => 'X-RW-Flow-Installation',
		'HTTP_X_RW_FLOW_TIMESTAMP'    => 'X-RW-Flow-Timestamp',
		'HTTP_X_RW_FLOW_NONCE'        => 'X-RW-Flow-Nonce',
		'HTTP_X_RW_FLOW_SIGNATURE'    => 'X-RW-Flow-Signature',
	);

	/**
	 * Build trusted receiver inputs from the server array and a body reader.
	 * Returns null when the request is not for the v2 route (let WordPress
	 * continue), or an array of inputs otherwise.
	 *
	 * @param array    $server    $_SERVER.
	 * @param callable $read_body fn( int $max ): string|false. Reads at most $max bytes of php://input.
	 * @return array|null { tls, method, route, wire, headers }
	 */
	public static function inputs( array $server, callable $read_body ) {
		$uri = isset( $server['REQUEST_URI'] ) && is_string( $server['REQUEST_URI'] ) ? $server['REQUEST_URI'] : '';
		$path = '' === $uri ? '' : (string) parse_url( $uri, PHP_URL_PATH );
		if ( RWF_Security_Authority_Delivery_Auth::ROUTE !== $path ) {
			return null;
		}
		$route = ( false !== strpos( $uri, '?' ) || false !== strpos( $uri, '#' ) ) ? $uri : $path; // A query string never matches ROUTE.
		$method = isset( $server['REQUEST_METHOD'] ) && is_string( $server['REQUEST_METHOD'] ) ? $server['REQUEST_METHOD'] : '';
		$https  = isset( $server['HTTPS'] ) && is_string( $server['HTTPS'] ) && ( 'on' === strtolower( $server['HTTPS'] ) || '1' === $server['HTTPS'] );
		$headers = array();
		foreach ( self::HEADERS as $key => $name ) {
			if ( isset( $server[ $key ] ) && is_string( $server[ $key ] ) ) {
				$headers[] = $name;
				$headers[] = $server[ $key ];
			}
		}
		$length = $server['CONTENT_LENGTH'] ?? null;
		if ( null !== $length && ( ! is_string( $length ) || ! preg_match( '/\A(0|[1-9][0-9]{0,3})\z/', $length ) || (int) $length > RWF_Security_Authority_Delivery_Auth::MAX_WIRE ) ) {
			$wire = false;
		} else {
			$wire = call_user_func( $read_body, RWF_Security_Authority_Delivery_Auth::MAX_WIRE + 1 );
			if ( ! is_string( $wire ) || strlen( $wire ) > RWF_Security_Authority_Delivery_Auth::MAX_WIRE ||
				( null !== $length && strlen( $wire ) !== (int) $length ) ) {
				$wire = false;
			}
		}
		return array( 'tls' => $https, 'method' => $method, 'route' => $route, 'wire' => false === $wire ? '' : $wire, 'headers' => $headers );
	}

	/**
	 * Run the receiver and return the exact response to write.
	 *
	 * @return array|null { status, headers, body } or null when not the v2 route.
	 */
	public static function handle( array $server, callable $read_body, RWF_Security_Delivery_Nonces $nonces, RWF_Security_Persistence $store, $now_ms, $resolve_key, $resolve_scope, $resolve_item = null ) {
		$in = self::inputs( $server, $read_body );
		if ( null === $in ) {
			return null;
		}
		$r = RWF_Security_Authority_Receiver::receive( $nonces, $store, $in['tls'], $in['method'], $in['route'], $in['wire'], $in['headers'], $now_ms, $resolve_key, $resolve_scope, $resolve_item );
		if ( 200 === $r['status'] ) {
			return array(
				'status'  => 200,
				'headers' => array(
					'Content-Type'            => 'application/json',
					'Content-Length'          => (string) strlen( $r['wire'] ),
					'X-RW-Flow-Ack-Signature' => $r['headers']['X-RW-Flow-Ack-Signature'],
					'Cache-Control'           => 'no-store',
				),
				'body'    => $r['wire'],
			);
		}
		return array( 'status' => $r['status'], 'headers' => array( 'Content-Length' => '0', 'Cache-Control' => 'no-store' ), 'body' => '' );
	}

	/**
	 * Write a response from handle() exactly, with no WordPress encoding.
	 * The caller (a future approved mount) must exit immediately after.
	 */
	public static function emit( array $response ) {
		if ( headers_sent() ) {
			return false;
		}
		http_response_code( (int) $response['status'] );
		header_remove();
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value, true );
		}
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- exact signed ACK bytes.
		return true;
	}
}
