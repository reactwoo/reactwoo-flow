<?php
/**
 * Dormant D3 receiver authentication for the authority envelope transport
 * (counterpart of reactwoo-api #63 signAuthorityDelivery /
 * verifyAuthorityDeliveryAck). Distinct v2 route and request/ACK domains
 * from the frozen v1 finding transport; never accepts a v1 signature.
 * No endpoint, hooks, secrets, nonce writes or authority grants here.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-api-event.php';
require_once __DIR__ . '/class-rwf-security-authority-fence.php';
require_once __DIR__ . '/class-rwf-security-fenced-event.php';

final class RWF_Security_Authority_Delivery_Auth {
	const ROUTE = '/wp-json/reactwoo-flow/v2/security/events';
	const REQUEST_DOMAIN = 'rw-security-flow-authority-request/v1';
	const ACK_DOMAIN = 'rw-security-flow-authority-ack/v1';
	const ACK_SCHEMA = 'security.flow-authority-ack/v1';
	const MAX_WIRE = 4096;
	const MAX_ACK = 512;
	const OUTER_FIELDS = array( 'schema', 'event', 'authority' );
	const ACK_FIELDS = array( 'schema', 'event_id', 'payload_sha256', 'outcome' );

	private static function hex( $value, $size ) {
		return is_string( $value ) && strlen( $value ) === $size && ! preg_match( '/[^a-f0-9]/', $value );
	}

	private static function uuid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/', $value ) &&
			'00000000-0000-0000-0000-000000000000' !== $value;
	}

	/**
	 * Strict canonical outer envelope: exact outer and authority key order,
	 * exact re-encoding (rejects duplicate keys, whitespace and escape
	 * aliases), affirmative complete stamp, exact canonical inner v1 event
	 * bound to the same installation and site. Scope-free: authorization is
	 * decided only by the fence under the commit transaction.
	 *
	 * @param string $wire Exact request bytes.
	 * @return array|null { event, authority }
	 */
	public static function parse_envelope( $wire ) {
		if ( ! is_string( $wire ) || '' === $wire || strlen( $wire ) > self::MAX_WIRE ) {
			return null;
		}
		$e = json_decode( $wire, true, 12 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $e ) || self::OUTER_FIELDS !== array_keys( $e ) ||
			RWF_Security_Fenced_Event::SCHEMA !== $e['schema'] || ! is_string( $e['event'] ) || strlen( $e['event'] ) > 2048 ||
			json_encode( $e, JSON_UNESCAPED_SLASHES ) !== $wire ) {
			return null;
		}
		$a = $e['authority'];
		// Key ORDER, not just the key set: re-encoding preserves the sender's
		// order, so a reordered stamp would otherwise round-trip unchanged.
		if ( ! is_array( $a ) || RWF_Security_Authority_Fence::FIELDS !== array_keys( $a ) ) {
			return null;
		}
		$self_scope = array(
			'portal_id'             => $a['installation_id'],
			'site_id'               => $a['portal_site_id'],
			'customer_user_id'      => $a['tenant_id'],
			'subscription_id'       => $a['subscription_id'],
			'credential_generation' => $a['credential_generation'],
		);
		if ( ! RWF_Security_Authority_Fence::valid_stamp( $a, $self_scope ) ) {
			return null; // Typing and affirmation only; binding is checked by the caller and the fence.
		}
		$event = RWF_Security_Gap_Event::parse_inner( $e['event'] );
		if ( null === $event || $event['installation_id'] !== $a['installation_id'] || $event['portal_site_id'] !== $a['portal_site_id'] ) {
			return null;
		}
		return array( 'event' => $event, 'authority' => $a );
	}

	/**
	 * Verify an exact signed v2 request. The gateway must provide the actual
	 * method and path (no aliases or query strings) and the original
	 * alternating raw header pairs. resolve_key( installation_id ) is trusted
	 * current credential storage returning array( 'key' => 32 raw bytes,
	 * 'credential_generation' => 32 hex ): the dedicated API-to-Flow service
	 * key for that installation and its current generation (never a connector
	 * or portal credential). A stamp for any other generation is refused.
	 * After this, reserve installation+nonce atomically, then accept inside
	 * the authority fence. Verification alone authorizes nothing.
	 *
	 * @return array|null Proof (no key), or null.
	 */
	public static function verify( $method, $route, $wire, $raw_headers, $now_ms, $resolve_key ) {
		if ( 'POST' !== $method || self::ROUTE !== $route || ! is_string( $wire ) ||
			'' === $wire || strlen( $wire ) > self::MAX_WIRE || ! is_array( $raw_headers ) ||
			array_values( $raw_headers ) !== $raw_headers || 0 !== count( $raw_headers ) % 2 ||
			! is_int( $now_ms ) || $now_ms < 1000 || $now_ms >= 100000000000000 || ! is_callable( $resolve_key ) ) {
			return null;
		}
		$names   = array( 'x-rw-flow-installation', 'x-rw-flow-timestamp', 'x-rw-flow-nonce', 'x-rw-flow-signature' );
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
				return null; // Duplicate security header: ambiguous.
			}
			$headers[ $name ] = $raw_headers[ $i + 1 ];
		}
		$id    = $headers['x-rw-flow-installation'] ?? '';
		$ts    = $headers['x-rw-flow-timestamp'] ?? '';
		$nonce = $headers['x-rw-flow-nonce'] ?? '';
		$sig   = $headers['x-rw-flow-signature'] ?? '';
		$now   = intdiv( $now_ms, 1000 );
		if ( ! self::uuid( $id ) || ! preg_match( '/\A[1-9][0-9]{0,10}\z/', $ts ) ||
			(int) $ts < $now - 60 || (int) $ts > $now + 5 ||
			! self::hex( $nonce, 32 ) || ! self::hex( $sig, 64 ) ) {
			return null;
		}
		try {
			$resolved = call_user_func( $resolve_key, $id );
		} catch ( Throwable $e ) {
			return null;
		}
		$key        = is_array( $resolved ) ? ( $resolved['key'] ?? null ) : null;
		$generation = is_array( $resolved ) ? ( $resolved['credential_generation'] ?? null ) : null;
		if ( ! is_string( $key ) || 32 !== strlen( $key ) || ! self::hex( $generation, 32 ) || str_repeat( '0', 32 ) === $generation ) {
			return null;
		}
		$digest   = hash( 'sha256', $wire );
		$expected = hash_hmac( 'sha256', implode( '|', array( self::REQUEST_DOMAIN, 'POST', self::ROUTE, $id, $ts, $nonce, $digest ) ), $key );
		if ( ! hash_equals( $expected, $sig ) ) {
			return null;
		}
		$parsed = self::parse_envelope( $wire );
		if ( null === $parsed || $id !== $parsed['authority']['installation_id'] ||
			! hash_equals( $generation, $parsed['authority']['credential_generation'] ) ) {
			return null; // Foreign installation, or a stamp from a retired/rotated generation.
		}
		// The key is deliberately not returned or persisted.
		return array(
			'installation_id' => $id,
			'portal_site_id'  => $parsed['authority']['portal_site_id'],
			'event_id'        => $parsed['event']['event_id'],
			'payload_sha256'  => $digest,
			'timestamp'       => $ts,
			'nonce'           => $nonce,
			'gap'             => RWF_Security_Gap_Event::is_gap( $parsed['event'] ),
		);
	}

	/**
	 * Sign the ACK for a committed accepted/replay outcome of THIS verified
	 * attempt only. Never for a denial or any other result. Use the same key
	 * that verified the attempt. Do not re-serialize the returned wire.
	 * 'original_applied' exists only for a gap: the event it would replace
	 * was already committed, and nothing was changed.
	 *
	 * @return array|null { status, wire, headers }
	 */
	public static function sign_ack( $proof, $outcome, $key ) {
		if ( ! is_array( $proof ) || ! in_array( $outcome, true === ( $proof['gap'] ?? false ) ? array( 'accepted', 'replay', 'original_applied' ) : array( 'accepted', 'replay' ), true ) ||
			! is_string( $key ) || 32 !== strlen( $key ) || ! self::uuid( $proof['installation_id'] ?? null ) ||
			! is_string( $proof['timestamp'] ?? null ) || ! preg_match( '/\A[1-9][0-9]{0,10}\z/', $proof['timestamp'] ) ||
			! self::hex( $proof['nonce'] ?? null, 32 ) || ! self::hex( $proof['event_id'] ?? null, 64 ) ||
			! self::hex( $proof['payload_sha256'] ?? null, 64 ) ) {
			return null;
		}
		$wire = json_encode( array(
			'schema'         => self::ACK_SCHEMA,
			'event_id'       => $proof['event_id'],
			'payload_sha256' => $proof['payload_sha256'],
			'outcome'        => $outcome,
		), JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $wire ) || strlen( $wire ) > self::MAX_ACK ) {
			return null;
		}
		$signature = hash_hmac( 'sha256', implode( '|', array( self::ACK_DOMAIN, '200', self::ROUTE,
			$proof['installation_id'], $proof['timestamp'], $proof['nonce'], $proof['payload_sha256'], hash( 'sha256', $wire ) ) ), $key );
		return array(
			'status'  => 200,
			'wire'    => $wire,
			'headers' => array( 'Content-Type' => 'application/json', 'X-RW-Flow-Ack-Signature' => $signature ),
		);
	}
}
