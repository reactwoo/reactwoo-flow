<?php
/** @package ReactWoo_Flow */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../reactwoo-flow/includes/class-rwf-security-finding.php';

class SecurityFindingTest extends TestCase {
	public function test_key_is_stable_and_site_scoped() {
		$key = RWF_Security_Finding::dedupe_key( 'portal-a', 42, 'finding-1' );
		$this->assertNotNull( $key );
		$this->assertNotSame( $key, RWF_Security_Finding::dedupe_key( 'portal-b', 42, 'finding-1' ) );
		$this->assertSame( $key, RWF_Security_Finding::dedupe_key( 'portal-a', 42, 'finding-1' ) );
		$this->assertNotSame( $key, RWF_Security_Finding::dedupe_key( 'portal-a', 43, 'finding-1' ) );
		$this->assertNotSame( $key, RWF_Security_Finding::dedupe_key( 'portal-a', 42, 'finding-2' ) );
	}

	public function test_invalid_identity_rejected() {
		$this->assertNull( RWF_Security_Finding::dedupe_key( '', 42, 'finding-1' ) );
		$this->assertNull( RWF_Security_Finding::dedupe_key( 'portal:a', 42, 'finding-1' ) );
		$this->assertNull( RWF_Security_Finding::dedupe_key( 'portal-a', 0, 'finding-1' ) );
		$this->assertNull( RWF_Security_Finding::dedupe_key( 'portal-a', 42, '' ) );
		$this->assertNull( RWF_Security_Finding::dedupe_key( 'portal-a', 42, "finding\n1" ) );
		$this->assertNull( RWF_Security_Finding::dedupe_key( 'portal-a', 42, str_repeat( 'a', 129 ) ) );
	}
}
