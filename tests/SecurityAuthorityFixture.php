<?php
/**
 * Public synthetic D3 fixtures shared by the receiver tests: the same event,
 * stamp, key (0x42 x 32), nonce ('b' x 32) and time as reactwoo-api #63's
 * independent Python hashlib/HMAC vectors. Not credentials.
 */
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-authority-delivery-auth.php';

final class SecurityAuthorityFixture {
	const ID = '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c';
	const GEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	const NOW = 1798617600000;
	const DIGEST = 'defc6c11988d6e9c246f000ba26c3d46e1bf2ed4e48d09688aba7f5064be267a';
	const REQUEST_MAC = '71bc13ea9209b536626d0a9425805adfc3ff88aec085154e96a94eb83bb4459d';
	const ACK_MAC = '636a8eeae91bf54fd5c11796b652e4d1b3e221b7407cea4b7fe35a3a05ddce55';

	public static function event() {
		return '{"schema":"security.flow-finding/v1","event_id":"92355ed20c71465cebd86e07cfc073c54ec88bff36f88bfc1a2d9cddfe513b54","installation_id":"3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c","portal_site_id":42,"finding_id":"wp.debug_display_policy","finding_revision":1,"previous_revision":0,"expected_observed_at_ms":null,"source_revision":"native-policy.v1.1","projection":{"accepted":true,"decision":"open","checkpoint":{"state":"open","lastObservedAt":1798617590000,"validUntil":1798617900000,"reviewRequired":false}}}';
	}

	public static function stamp() {
		return array( 'schema' => 'connect.security-authority/v1', 'installation_id' => self::ID, 'portal_site_id' => 42,
			'tenant_id' => 9, 'subscription_id' => 17, 'site_epoch' => 8, 'portal_epoch' => 3, 'portal_paused' => false,
			'credential_generation' => self::GEN, 'security_enabled' => true, 'writes_allowed' => true, 'reasons' => array() );
	}

	public static function wire( $stamp = null, $event = null ) {
		return json_encode( array( 'schema' => 'security.flow-authority-envelope/v1', 'event' => $event ?? self::event(),
			'authority' => $stamp ?? self::stamp() ), JSON_UNESCAPED_SLASHES );
	}

	public static function key() {
		return str_repeat( chr( 0x42 ), 32 ); // public synthetic fixture, not a credential
	}

	public static function headers( $wire, $ts = '1798617600', $nonce = null, $domain = RWF_Security_Authority_Delivery_Auth::REQUEST_DOMAIN, $route = RWF_Security_Authority_Delivery_Auth::ROUTE, $key = null ) {
		$nonce = $nonce ?? str_repeat( 'b', 32 );
		$sig   = hash_hmac( 'sha256', implode( '|', array( $domain, 'POST', $route, self::ID, $ts, $nonce, hash( 'sha256', $wire ) ) ), $key ?? self::key() );
		return array( 'X-RW-Flow-Installation', self::ID, 'X-RW-Flow-Timestamp', $ts, 'X-RW-Flow-Nonce', $nonce, 'X-RW-Flow-Signature', $sig );
	}
}
