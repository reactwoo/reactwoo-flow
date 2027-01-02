<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-authority-delivery-auth.php';
require_once __DIR__ . '/SecurityAuthorityFixture.php';

/**
 * D3 receiver authentication. Vectors are the public synthetic fixtures of
 * reactwoo-api #63 (independent Python hashlib/HMAC): same event, stamp,
 * key 0x42 x 32, nonce 'b' x 32, t = 1798617600.
 */
final class SecurityAuthorityDeliveryAuthTest extends TestCase {
	private function verify( $wire, $headers = null, $generation = SecurityAuthorityFixture::GEN, $method = 'POST', $route = RWF_Security_Authority_Delivery_Auth::ROUTE ) {
		return RWF_Security_Authority_Delivery_Auth::verify( $method, $route, $wire, $headers ?? SecurityAuthorityFixture::headers( $wire ), SecurityAuthorityFixture::NOW,
			function ( $id ) use ( $generation ) {
				return SecurityAuthorityFixture::ID === $id ? array( 'key' => SecurityAuthorityFixture::key(), 'credential_generation' => $generation ) : null;
			} );
	}

	public function test_cross_language_vectors_match_api_63(): void {
		$wire = SecurityAuthorityFixture::wire();
		$this->assertSame( SecurityAuthorityFixture::DIGEST, hash( 'sha256', $wire ) );
		$headers = SecurityAuthorityFixture::headers( $wire );
		$this->assertSame( SecurityAuthorityFixture::REQUEST_MAC, $headers[7] );
		$proof = $this->verify( $wire );
		$this->assertSame( SecurityAuthorityFixture::DIGEST, $proof['payload_sha256'] );
		$this->assertSame( '92355ed20c71465cebd86e07cfc073c54ec88bff36f88bfc1a2d9cddfe513b54', $proof['event_id'] );
		$this->assertSame( 42, $proof['portal_site_id'] );
		$this->assertArrayNotHasKey( 'key', $proof );
		$ack = RWF_Security_Authority_Delivery_Auth::sign_ack( $proof, 'accepted', SecurityAuthorityFixture::key() );
		$this->assertSame( 200, $ack['status'] );
		$this->assertSame( '{"schema":"security.flow-authority-ack/v1","event_id":"92355ed20c71465cebd86e07cfc073c54ec88bff36f88bfc1a2d9cddfe513b54","payload_sha256":"' . SecurityAuthorityFixture::DIGEST . '","outcome":"accepted"}', $ack['wire'] );
		$this->assertSame( SecurityAuthorityFixture::ACK_MAC, $ack['headers']['X-RW-Flow-Ack-Signature'] );
		$this->assertSame( 'replay', json_decode( RWF_Security_Authority_Delivery_Auth::sign_ack( $proof, 'replay', SecurityAuthorityFixture::key() )['wire'], true )['outcome'] );
	}

	public function test_never_signs_a_denial_or_foreign_attempt(): void {
		$proof = $this->verify( SecurityAuthorityFixture::wire() );
		foreach ( array( 'authority_denied', 'invalid', 'denied', 'storage_unavailable', '', null ) as $bad ) {
			$this->assertNull( RWF_Security_Authority_Delivery_Auth::sign_ack( $proof, $bad, SecurityAuthorityFixture::key() ) );
		}
		$this->assertNull( RWF_Security_Authority_Delivery_Auth::sign_ack( $proof, 'accepted', str_repeat( 'x', 31 ) ) );
		$this->assertNull( RWF_Security_Authority_Delivery_Auth::sign_ack( array_merge( $proof, array( 'nonce' => 'bad' ) ), 'accepted', SecurityAuthorityFixture::key() ) );
	}

	public function test_distinct_from_v1_domain_route_and_key_generation(): void {
		$wire = SecurityAuthorityFixture::wire();
		$this->assertNull( $this->verify( $wire, SecurityAuthorityFixture::headers( $wire, '1798617600', null, 'rw-security-flow-request/v1' ) ) );
		$this->assertNull( $this->verify( $wire, SecurityAuthorityFixture::headers( $wire, '1798617600', null, RWF_Security_Authority_Delivery_Auth::REQUEST_DOMAIN, '/wp-json/reactwoo-flow/v1/security/events' ) ) );
		$this->assertNull( $this->verify( $wire, null, SecurityAuthorityFixture::GEN, 'POST', '/wp-json/reactwoo-flow/v1/security/events' ) );
		$this->assertNull( $this->verify( $wire, SecurityAuthorityFixture::headers( $wire, '1798617600', null, RWF_Security_Authority_Delivery_Auth::REQUEST_DOMAIN, RWF_Security_Authority_Delivery_Auth::ROUTE, str_repeat( chr( 0x43 ), 32 ) ) ) );
		$this->assertNull( $this->verify( $wire, null, str_repeat( 'c', 32 ) ), 'a stamp from a rotated/retired generation is refused' );
		$this->assertNull( $this->verify( $wire, null, str_repeat( '0', 32 ) ) );
		$this->assertNull( $this->verify( $wire, null, SecurityAuthorityFixture::GEN, 'GET' ) );
		$this->assertNull( $this->verify( $wire, null, SecurityAuthorityFixture::GEN, 'POST', RWF_Security_Authority_Delivery_Auth::ROUTE . '?x=1' ) );
	}

	public function test_rejects_noncanonical_reordered_duplicate_and_nonaffirmative(): void {
		$bad = array();
		$bad[] = ' ' . SecurityAuthorityFixture::wire();
		$bad[] = SecurityAuthorityFixture::wire() . ' ';
		$bad[] = json_encode( array( 'event' => SecurityAuthorityFixture::event(), 'schema' => 'security.flow-authority-envelope/v1', 'authority' => SecurityAuthorityFixture::stamp() ), JSON_UNESCAPED_SLASHES );
		$bad[] = str_replace( '"tenant_id":9', '"tenant_id":9,"tenant_id":9', SecurityAuthorityFixture::wire() );
		$reordered = SecurityAuthorityFixture::stamp();
		$schema    = array_shift( $reordered );
		$reordered['schema'] = $schema; // same key set, different order
		$bad[] = SecurityAuthorityFixture::wire( $reordered );
		$bad[] = SecurityAuthorityFixture::wire( null, ' ' . SecurityAuthorityFixture::event() );
		foreach ( array( array( 'portal_paused' => true ), array( 'security_enabled' => false ), array( 'writes_allowed' => false ),
			array( 'reasons' => array( 'denied' ) ), array( 'portal_site_id' => 43 ), array( 'site_epoch' => 0 ),
			array( 'portal_epoch' => '3' ), array( 'tenant_id' => -1 ), array( 'installation_id' => '4f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' ) ) as $change ) {
			$bad[] = SecurityAuthorityFixture::wire( array_merge( SecurityAuthorityFixture::stamp(), $change ) );
		}
		$extra          = SecurityAuthorityFixture::stamp();
		$extra['extra'] = true;
		$bad[] = SecurityAuthorityFixture::wire( $extra );
		$bad[] = str_repeat( 'x', 4097 );
		foreach ( $bad as $i => $wire ) {
			$this->assertNull( $this->verify( $wire ), "bad envelope #{$i} (correctly signed) must be refused" );
		}
	}

	public function test_header_ambiguity_and_clock_window(): void {
		$wire = SecurityAuthorityFixture::wire();
		$h    = SecurityAuthorityFixture::headers( $wire );
		$this->assertNull( $this->verify( $wire, array_merge( $h, array( 'x-rw-flow-nonce', str_repeat( 'b', 32 ) ) ) ) );
		$this->assertNull( $this->verify( $wire, array_merge( $h, array( 'X-RW-FLOW-SIGNATURE', $h[7] ) ) ) );
		$this->assertNull( $this->verify( $wire, array( 'X-RW-Flow-Installation', SecurityAuthorityFixture::ID ) ) );
		$this->assertNotNull( $this->verify( $wire, array_merge( $h, array( 'X-Other', 'x' ) ) ) );
		foreach ( array( -60, 5 ) as $offset ) {
			$this->assertNotNull( $this->verify( $wire, SecurityAuthorityFixture::headers( $wire, (string) ( 1798617600 + $offset ) ) ) );
		}
		foreach ( array( -61, 6 ) as $offset ) {
			$this->assertNull( $this->verify( $wire, SecurityAuthorityFixture::headers( $wire, (string) ( 1798617600 + $offset ) ) ) );
		}
		$this->assertNull( RWF_Security_Authority_Delivery_Auth::verify( 'POST', RWF_Security_Authority_Delivery_Auth::ROUTE, $wire, $h, SecurityAuthorityFixture::NOW,
			function () { throw new RuntimeException( 'fixture unavailable' ); } ) );
		$this->assertNull( RWF_Security_Authority_Delivery_Auth::verify( 'POST', RWF_Security_Authority_Delivery_Auth::ROUTE, $wire, $h, SecurityAuthorityFixture::NOW,
			function () { return SecurityAuthorityFixture::key(); } ), 'a bare key without its generation is refused' );
	}
}
