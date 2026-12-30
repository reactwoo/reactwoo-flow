<?php
/**
 * Unmounted trusted-ingress seam for verified and atomically claimed delivery.
 * No HTTP route, request globals, authority grant, event commit or ACK.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-delivery-auth.php';
require_once __DIR__ . '/class-rwf-security-delivery-nonces.php';

final class RWF_Security_Delivery_Ingress {
	/**
	 * TLS and raw header pairs must be provided by the trusted ingress,
	 * never X-Forwarded-* or a WordPress normalized request header map.
	 * A successful claim is still not authorization to commit. Resolve
	 * live site/customer/subscription/entitlement and credential generation
	 * and lock those authoritative rows inside the observation transaction.
	 * No route may be mounted until that commit fence is implemented.
	 */
	public static function verify_and_claim( RWF_Security_Delivery_Nonces $store, $tls_verified, $method, $route, $wire, $raw_headers, $now_ms, $resolve_key ) {
		if ( true !== $tls_verified || ! is_array( $raw_headers ) || count( $raw_headers ) > 128 ) {
			return array( 'result' => 'invalid' );
		}
		$bytes = 0;
		foreach ( $raw_headers as $header ) {
			if ( ! is_string( $header ) ) {
				return array( 'result' => 'invalid' );
			}
			$bytes += strlen( $header ) + 2;
			if ( $bytes > 8192 ) {
				return array( 'result' => 'invalid' );
			}
		}
		$proof = RWF_Security_Delivery_Auth::verify( $method, $route, $wire, $raw_headers, $now_ms, $resolve_key );
		if ( null === $proof ) {
			return array( 'result' => 'invalid' );
		}
		$result = $store->claim( $proof );
		if ( 'claimed' !== $result ) {
			return array( 'result' => $result );
		}
		return array( 'result' => 'claimed', 'proof' => $proof );
	}
}
