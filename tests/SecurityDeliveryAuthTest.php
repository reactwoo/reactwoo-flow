<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-delivery-auth.php';

final class SecurityDeliveryAuthTest extends TestCase {
	const WIRE = '{"schema":"security.flow-finding/v1","event_id":"92355ed20c71465cebd86e07cfc073c54ec88bff36f88bfc1a2d9cddfe513b54","installation_id":"3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c","portal_site_id":42,"finding_id":"wp.debug_display_policy","finding_revision":1,"previous_revision":0,"expected_observed_at_ms":null,"source_revision":"native-policy.v1.1","projection":{"accepted":true,"decision":"open","checkpoint":{"state":"open","lastObservedAt":1798617590000,"validUntil":1798617900000,"reviewRequired":false}}}';
	const ACK = '{"schema":"security.flow-finding-ack/v1","event_id":"92355ed20c71465cebd86e07cfc073c54ec88bff36f88bfc1a2d9cddfe513b54","payload_sha256":"3236331841db0ab6830c39418c3021c030eb5878b2ec2739354477a72f4f6740","outcome":"accepted"}';
	const ID = '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c';
	const NOW = 1798617600000;

	private function key() {
		return str_repeat( chr( 0x42 ), 32 ); // public synthetic cross-language fixture
	}

	private function headers( $timestamp = '1798617600' ) {
		$nonce = str_repeat( 'b', 32 );
		$sig = hash_hmac( 'sha256', implode( '|', array( 'rw-security-flow-request/v1', 'POST',
			RWF_Security_Delivery_Auth::ROUTE, self::ID, $timestamp, $nonce, hash( 'sha256', self::WIRE ) ) ), $this->key() );
		return array( 'X-RW-Flow-Installation', self::ID, 'X-RW-Flow-Timestamp', $timestamp,
			'X-RW-Flow-Nonce', $nonce, 'X-RW-Flow-Signature', $sig );
	}

	private function verify( $headers, $wire = self::WIRE, $method = 'POST', $route = RWF_Security_Delivery_Auth::ROUTE ) {
		return RWF_Security_Delivery_Auth::verify( $method, $route, $wire, $headers, self::NOW,
			function ( $id ) { return self::ID === $id ? $this->key() : null; } );
	}

	public function test_cross_language_request_and_ack(): void {
		$headers = $this->headers();
		$this->assertSame( '9ac6d3ab5f3396bdeef825b5ef5eae9538a81f5bf1f201af3d80fbafe1323e2f', $headers[7] );
		$proof = $this->verify( $headers );
		$this->assertSame( '3236331841db0ab6830c39418c3021c030eb5878b2ec2739354477a72f4f6740', $proof['payload_sha256'] );
		$this->assertArrayNotHasKey( 'key', $proof );
		$result = array( 'result' => 'accepted', 'ack' => json_decode( self::ACK, true ) );
		$ack = RWF_Security_Delivery_Auth::sign_ack( $proof, $result, $this->key() );
		$this->assertSame( self::ACK, $ack['wire'] );
		$this->assertSame( 200, $ack['status'] );
		$this->assertSame( 'a22c36a3b31e63fa5248e14df63faf49b53ded2e3b720cca6f058b5fc29b7ed2', $ack['headers']['X-RW-Flow-Ack-Signature'] );
		$result['result'] = 'unavailable';
		$this->assertNull( RWF_Security_Delivery_Auth::sign_ack( $proof, $result, $this->key() ) );
		$result['result'] = 'accepted';
		$result['ack']['event_id'] = str_repeat( 'f', 64 );
		$this->assertNull( RWF_Security_Delivery_Auth::sign_ack( $proof, $result, $this->key() ) );
	}

	public function test_reject_tampering_duplicate_header_method_route_and_clock(): void {
		$h = $this->headers();
		$this->assertNull( $this->verify( array_merge( $h, array( 'x-rw-flow-nonce', str_repeat( 'b', 32 ) ) ) ) );
		$this->assertNull( $this->verify( $h, self::WIRE . ' ' ) );
		$this->assertNull( $this->verify( $h, self::WIRE, 'GET' ) );
		$this->assertNull( $this->verify( $h, self::WIRE, 'POST', RWF_Security_Delivery_Auth::ROUTE . '?x=1' ) );
		$this->assertNull( $this->verify( $h, str_repeat( 'x', 2049 ) ) );
		foreach ( array( -60, 5 ) as $offset ) {
			$this->assertNotNull( $this->verify( $this->headers( (string) ( 1798617600 + $offset ) ) ) );
		}
		foreach ( array( -61, 6 ) as $offset ) {
			$this->assertNull( $this->verify( $this->headers( (string) ( 1798617600 + $offset ) ) ) );
		}
		$h[1] = '4f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c';
		$this->assertNull( $this->verify( $h ) );
		$this->assertNull( RWF_Security_Delivery_Auth::verify( 'POST', RWF_Security_Delivery_Auth::ROUTE,
			self::WIRE, $this->headers(), self::NOW, function () { throw new RuntimeException( 'fixture unavailable' ); } ) );
	}
}
