<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-authority-http-adapter.php';
require_once __DIR__ . '/SecurityAuthorityFixture.php';

/** Dormant raw adapter: inputs built from $_SERVER and php://input only. */
final class SecurityAuthorityHttpAdapterTest extends TestCase {
	private function server( $wire, array $over = array() ) {
		$h = SecurityAuthorityFixture::headers( $wire );
		return array_merge( array(
			'REQUEST_METHOD'              => 'POST',
			'REQUEST_URI'                 => RWF_Security_Authority_Delivery_Auth::ROUTE,
			'HTTPS'                       => 'on',
			'CONTENT_LENGTH'              => (string) strlen( $wire ),
			'HTTP_X_RW_FLOW_INSTALLATION' => $h[1],
			'HTTP_X_RW_FLOW_TIMESTAMP'    => $h[3],
			'HTTP_X_RW_FLOW_NONCE'        => $h[5],
			'HTTP_X_RW_FLOW_SIGNATURE'    => $h[7],
		), $over );
	}

	private function reader( $wire ) {
		return function ( $max ) use ( $wire ) {
			return substr( $wire, 0, $max );
		};
	}

	private function verified( array $server, $wire ) {
		$in = RWF_Security_Authority_Http_Adapter::inputs( $server, $this->reader( $wire ) );
		if ( null === $in || true !== $in['tls'] ) {
			return null;
		}
		return RWF_Security_Authority_Delivery_Auth::verify( $in['method'], $in['route'], $in['wire'], $in['headers'], SecurityAuthorityFixture::NOW,
			function () {
				return array( 'key' => SecurityAuthorityFixture::key(), 'credential_generation' => SecurityAuthorityFixture::GEN );
			} );
	}

	public function test_exact_server_inputs_verify_with_the_api_63_vectors(): void {
		$wire  = SecurityAuthorityFixture::wire();
		$proof = $this->verified( $this->server( $wire ), $wire );
		$this->assertSame( SecurityAuthorityFixture::DIGEST, $proof['payload_sha256'] );
	}

	public function test_folded_duplicate_headers_fail_like_duplicates(): void {
		$wire = SecurityAuthorityFixture::wire();
		foreach ( array( 'HTTP_X_RW_FLOW_NONCE', 'HTTP_X_RW_FLOW_SIGNATURE', 'HTTP_X_RW_FLOW_TIMESTAMP', 'HTTP_X_RW_FLOW_INSTALLATION' ) as $key ) {
			$s         = $this->server( $wire );
			$s[ $key ] = $s[ $key ] . ', ' . $s[ $key ]; // What FastCGI/LiteSpeed produce for a repeated header.
			$this->assertNull( $this->verified( $s, $wire ), $key );
		}
	}

	public function test_route_method_query_tls_and_body_bounds(): void {
		$wire = SecurityAuthorityFixture::wire();
		$this->assertNull( RWF_Security_Authority_Http_Adapter::inputs( $this->server( $wire, array( 'REQUEST_URI' => '/wp-json/reactwoo-flow/v1/security/events' ) ), $this->reader( $wire ) ), 'other routes pass through to WordPress' );
		$this->assertNull( $this->verified( $this->server( $wire, array( 'REQUEST_URI' => RWF_Security_Authority_Delivery_Auth::ROUTE . '?x=1' ) ), $wire ) );
		$this->assertNull( $this->verified( $this->server( $wire, array( 'REQUEST_METHOD' => 'PUT' ) ), $wire ) );
		$this->assertNull( $this->verified( $this->server( $wire, array( 'HTTPS' => 'off' ) ), $wire ) );
		$s = $this->server( $wire );
		unset( $s['HTTPS'] );
		$s['HTTP_X_FORWARDED_PROTO'] = 'https';
		$this->assertNull( $this->verified( $s, $wire ), 'X-Forwarded-Proto is never trusted' );
		$this->assertNull( $this->verified( $this->server( $wire, array( 'CONTENT_LENGTH' => (string) ( strlen( $wire ) + 1 ) ) ), $wire ), 'length mismatch' );
		$this->assertNull( $this->verified( $this->server( $wire, array( 'CONTENT_LENGTH' => '4097' ) ), $wire ) );
		$big = str_repeat( 'x', 4097 );
		$this->assertSame( '', RWF_Security_Authority_Http_Adapter::inputs( $this->server( $big, array( 'CONTENT_LENGTH' => null ) ), $this->reader( $big ) )['wire'], 'over-long body is never passed on' );
	}
}
