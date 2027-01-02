<?php
/**
 * Dormant D3 receiver pipeline for the v2 authority envelope transport.
 * Unmounted: no HTTP route, request globals, hooks or credentials. A future
 * route (separately approved) would pass trusted gateway inputs here.
 *
 * Order: TLS and header bounds -> exact request MAC and canonical envelope
 * -> atomic nonce reservation -> trusted server scope -> accept inside the
 * #15 authority fence (accepted AND replay both lock current authority in
 * the commit transaction) -> ACK signed only for a committed accepted or
 * replay outcome. Denials, invalid input and storage failures return no
 * ACK and no signature.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-authority-delivery-auth.php';
require_once __DIR__ . '/class-rwf-security-delivery-nonces.php';
require_once __DIR__ . '/class-rwf-security-fenced-event.php';

final class RWF_Security_Authority_Receiver {
	/** Result codes mapped to HTTP status; only the 200 outcomes carry an ACK. */
	const STATUS = array(
		'accepted'            => 200,
		'replay'              => 200,
		'original_applied'    => 200, // Gap only: the original event had already committed.
		'invalid'             => 400,
		'authority_denied'    => 403,
		'scope_unavailable'   => 403,
		'nonce_replayed'      => 409,
		'nonce_unavailable'   => 503,
		'storage_unavailable' => 503,
	);

	private static function deny( $code ) {
		$status = self::STATUS[ $code ] ?? 409; // Conflicts from persistence (stale, out of order): no ACK.
		return array( 'status' => $status, 'result' => $code, 'wire' => '', 'headers' => array() );
	}

	/**
	 * @param RWF_Security_Delivery_Nonces $nonces        Dedicated autocommit nonce store.
	 * @param RWF_Security_Persistence     $store         Persistence on its own PDO (fence tables in the same DB).
	 * @param bool                         $tls_verified  From the trusted ingress, never X-Forwarded-*.
	 * @param string                       $method        Actual method.
	 * @param string                       $route         Actual path, no query string.
	 * @param string                       $wire          Exact body bytes.
	 * @param array                        $raw_headers   Original alternating header pairs.
	 * @param int                          $now_ms        Server clock.
	 * @param callable                     $resolve_key   fn( installation_id ): array{ key, credential_generation }|null.
	 * @param callable                     $resolve_scope fn( installation_id, portal_site_id ): trusted current scope
	 *                                                    array{ portal_id, site_id, customer_user_id, subscription_id,
	 *                                                    credential_generation }|null, from server records only.
	 * @param callable|null                $resolve_item  fn( installation_id, portal_site_id, finding_id ): ownership-verified
	 *                                                    linked item snapshot or null.
	 * @return array { status, result, wire, headers }
	 */
	public static function receive( RWF_Security_Delivery_Nonces $nonces, RWF_Security_Persistence $store, $tls_verified, $method, $route, $wire, $raw_headers, $now_ms, $resolve_key, $resolve_scope, $resolve_item = null ) {
		if ( true !== $tls_verified || ! is_array( $raw_headers ) || count( $raw_headers ) > 128 || ! is_callable( $resolve_key ) || ! is_callable( $resolve_scope ) ) {
			return self::deny( 'invalid' );
		}
		$bytes = 0;
		foreach ( $raw_headers as $header ) {
			if ( ! is_string( $header ) ) {
				return self::deny( 'invalid' );
			}
			$bytes += strlen( $header ) + 2;
			if ( $bytes > 8192 ) {
				return self::deny( 'invalid' );
			}
		}
		// Resolve the key once; the ACK must be signed with the same key
		// that verified this attempt, even if storage rotates meanwhile.
		$resolved = null;
		$once     = static function ( $id ) use ( $resolve_key, &$resolved ) {
			$resolved = call_user_func( $resolve_key, $id );
			return $resolved;
		};
		$proof = RWF_Security_Authority_Delivery_Auth::verify( $method, $route, $wire, $raw_headers, $now_ms, $once );
		if ( null === $proof ) {
			return self::deny( 'invalid' );
		}
		$claim = $nonces->claim( $proof );
		if ( 'claimed' !== $claim ) {
			return self::deny( 'replayed' === $claim ? 'nonce_replayed' : ( 'invalid' === $claim ? 'invalid' : 'nonce_unavailable' ) );
		}
		try {
			$scope = call_user_func( $resolve_scope, $proof['installation_id'], $proof['portal_site_id'] );
		} catch ( Throwable $e ) {
			$scope = null;
		}
		if ( ! is_array( $scope ) ) {
			return self::deny( 'scope_unavailable' );
		}
		$parsed = RWF_Security_Authority_Delivery_Auth::parse_envelope( $wire );
		if ( null === $parsed || ! RWF_Security_Authority_Fence::valid_stamp( $parsed['authority'], $scope ) ) {
			// Authenticated, canonical stamp that does not bind to the server's
			// current scope (other tenant, subscription or generation): an
			// authority denial, not malformed input. No ACK either way.
			return self::deny( 'authority_denied' );
		}
		$item   = null;
		if ( null !== $resolve_item && ! $proof['gap'] ) { // A gap never touches or checks an item.
			try {
				$item = is_callable( $resolve_item ) ? call_user_func( $resolve_item, $proof['installation_id'], $proof['portal_site_id'], $parsed['event']['finding_id'] ) : null;
			} catch ( Throwable $e ) {
				return self::deny( 'storage_unavailable' );
			}
		}
		$result  = RWF_Security_Fenced_Event::accept_authenticated( $store, $wire, $scope, $item, $now_ms );
		$outcome = is_array( $result ) ? ( $result['result'] ?? 'storage_unavailable' ) : 'storage_unavailable';
		if ( ! in_array( $outcome, array( 'accepted', 'replay', 'original_applied' ), true ) ) {
			return self::deny( is_string( $outcome ) ? $outcome : 'storage_unavailable' );
		}
		$ack = RWF_Security_Authority_Delivery_Auth::sign_ack( $proof, $outcome, is_array( $resolved ) ? ( $resolved['key'] ?? null ) : null );
		if ( null === $ack ) {
			return self::deny( 'storage_unavailable' ); // Committed but unsignable: sender retries; replay then ACKs.
		}
		return array( 'status' => 200, 'result' => $outcome, 'wire' => $ack['wire'], 'headers' => $ack['headers'] );
	}
}
