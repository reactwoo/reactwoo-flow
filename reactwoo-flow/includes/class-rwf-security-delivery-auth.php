<?php
/**
 * Dormant exact-byte authentication for Security Core API delivery.
 * No endpoint, hooks, secrets, nonce writes or authority grants.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-api-event.php';

final class RWF_Security_Delivery_Auth {
	const ROUTE = '/wp-json/reactwoo-flow/v1/security/events';
	const NONCE_RETENTION_SECONDS = 66;
	const REQUEST_DOMAIN = 'rw-security-flow-request/v1';
	const ACK_DOMAIN = 'rw-security-flow-ack/v1';

	private static function hex( $value, $size ) {
		return is_string( $value ) && strlen( $value ) === $size && ! preg_match( '/[^a-f0-9]/', $value );
	}

	/**
	 * The gateway must provide the actual method/path (without rewriting or
	 * accepting aliases/query strings) and original alternating header pairs.
	 * A WP REST normalized header map alone cannot prove header uniqueness.
	 * resolve_key is trusted current per-installation credential storage,
	 * returning a dedicated 32-byte binary key (never a connector key).
	 * After this check, reserve installation+nonce atomically for >=66s,
	 * resolve site authority independently, and fence it at durable commit.
	 * No claim of nonce or authorization is made here.
	 */
	public static function verify( $method, $route, $wire, $raw_headers, $now_ms, $resolve_key ) {
		if ( 'POST' !== $method || self::ROUTE !== $route || ! is_string( $wire ) ||
			'' === $wire || strlen( $wire ) > 2048 || ! is_array( $raw_headers ) ||
			array_values( $raw_headers ) !== $raw_headers || 0 !== count( $raw_headers ) % 2 ||
			! is_int( $now_ms ) || $now_ms < 1000 || $now_ms >= 100000000000000 || ! is_callable( $resolve_key ) ) {
			return null;
		}
		$names = array( 'x-rw-flow-installation', 'x-rw-flow-timestamp', 'x-rw-flow-nonce', 'x-rw-flow-signature' );
		$headers = array();
		for ( $i = 0; $i < count( $raw_headers ); $i += 2 ) {
			if ( ! is_string( $raw_headers[ $i ] ) || ! is_string( $raw_headers[ $i + 1 ] ) ) {
				return null;
			}
			$name = strtolower( $raw_headers[ $i ] );
			if ( ! in_array( $name, $names, true ) ) {
				continue;
			}
			if ( isset( $headers[ $name ] ) ) {
				return null;
			}
			$headers[ $name ] = $raw_headers[ $i + 1 ];
		}
		$id = $headers['x-rw-flow-installation'] ?? '';
		$ts = $headers['x-rw-flow-timestamp'] ?? '';
		$nonce = $headers['x-rw-flow-nonce'] ?? '';
		$sig = $headers['x-rw-flow-signature'] ?? '';
		$now = intdiv( $now_ms, 1000 );
		if ( ! preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/', $id ) ||
			! preg_match( '/\A[1-9][0-9]{0,10}\z/', $ts ) ||
			(int) $ts < $now - 60 || (int) $ts > $now + 5 ||
			! self::hex( $nonce, 32 ) || ! self::hex( $sig, 64 ) ) {
			return null;
		}
		try {
			$key = call_user_func( $resolve_key, $id );
		} catch ( Throwable $e ) {
			return null;
		}
		if ( ! is_string( $key ) || 32 !== strlen( $key ) ) {
			return null;
		}
		$digest = hash( 'sha256', $wire );
		$expected = hash_hmac( 'sha256', implode( '|', array( self::REQUEST_DOMAIN, 'POST', self::ROUTE, $id, $ts, $nonce, $digest ) ), $key );
		if ( ! hash_equals( $expected, $sig ) ) {
			return null;
		}
		$event = RWF_Security_API_Event::parse( $wire );
		if ( null === $event || $id !== $event['installation_id'] ) {
			return null;
		}
		// Secret is deliberately not returned or persisted.
		return array( 'installation_id' => $id, 'event_id' => $event['event_id'],
			'payload_sha256' => $digest, 'timestamp' => $ts, 'nonce' => $nonce );
	}

	/**
	 * Sign only the exact wire ACK returned from a durable accepted/replay
	 * result of RWF_Security_API_Event::accept(). Caller must have completed
	 * the nonce and authority commit fence; never pass client-provided results.
	 * Use the same dedicated service credential used to verify the attempt.
	 * Do not serialize the response again after computing the signature.
	 */
	public static function sign_ack( $proof, $result, $key ) {
		if ( ! is_array( $proof ) || ! is_array( $result ) || ! is_string( $key ) || 32 !== strlen( $key ) ||
			! in_array( $result['result'] ?? null, array( 'accepted', 'replay' ), true ) ||
			! is_string( $proof['installation_id'] ?? null ) ||
			! preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/', $proof['installation_id'] ) ||
			! is_string( $proof['timestamp'] ?? null ) || ! preg_match( '/\A[1-9][0-9]{0,10}\z/', $proof['timestamp'] ) ||
			! self::hex( $proof['nonce'] ?? null, 32 ) || ! self::hex( $proof['event_id'] ?? null, 64 ) ||
			! self::hex( $proof['payload_sha256'] ?? null, 64 ) ) {
			return null;
		}
		$ack = $result['ack'] ?? null;
		if ( ! is_array( $ack ) || 4 !== count( $ack ) ||
			RWF_Security_API_Event::ACK_SCHEMA !== ( $ack['schema'] ?? null ) ||
			$proof['event_id'] !== ( $ack['event_id'] ?? null ) ||
			$proof['payload_sha256'] !== ( $ack['payload_sha256'] ?? null ) ||
			$result['result'] !== ( $ack['outcome'] ?? null ) ) {
			return null;
		}
		$wire = json_encode( $ack, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $wire ) || strlen( $wire ) > 512 ) {
			return null;
		}
		$signature = hash_hmac( 'sha256', implode( '|', array( self::ACK_DOMAIN, '200', self::ROUTE,
			$proof['installation_id'], $proof['timestamp'], $proof['nonce'], $proof['payload_sha256'], hash( 'sha256', $wire ) ) ), $key );
		return array( 'status' => 200, 'wire' => $wire, 'headers' => array( 'X-RW-Flow-Ack-Signature' => $signature, 'Content-Type' => 'application/json' ) );
	}
}
