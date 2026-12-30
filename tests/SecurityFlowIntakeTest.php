<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-flow-intake.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-api-event.php';

final class SecurityFlowIntakeTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['rwf_test_post_meta'] = array();
		$GLOBALS['rwf_test_posts'] = array();
		$GLOBALS['rwf_test_options'] = array();
		$GLOBALS['rwf_test_insert_fail'] = false;
	}
	private function scope() {
		return array( 'portal_id' => 'portal-a', 'site_id' => 42, 'customer_user_id' => 9, 'subscription_id' => 17 );
	}
	public function test_only_implemented_controls_are_allowed_and_redacted(): void {
		$scope = $this->scope();
		$scope['title'] = 'untrusted';
		$scope['site_url'] = 'https://example.test/?secret=private';
		$args = RWF_Security_Flow_Intake::control_args( $scope, 'wp.debug_display_policy' );
		$this->assertSame( 'low', $args['priority'] );
		$this->assertSame( 'security_issue', $args['item_type'] );
		$this->assertFalse( $args['notify'] );
		$this->assertArrayNotHasKey( 'site_url', $args );
		$this->assertStringNotContainsString( 'untrusted', $args['title'] );
		$this->assertStringContainsString( 'does not prove', $args['description'] );
		$this->assertSame( RWF_Security_Finding::dedupe_key( 'portal-a', 42, 'wp.debug_display_policy' ), $args['dedupe_key'] );
		$this->assertNull( RWF_Security_Flow_Intake::control_args( $scope, 'wp.component_advisory' ) );
		$https = RWF_Security_Flow_Intake::control_args( $scope, 'wp.admin_https_policy' );
		$this->assertSame( 'low', $https['priority'] );
		$this->assertFalse( $https['notify'] );
		$this->assertStringContainsString( 'does not prove', $https['description'] );
		$this->assertNull( RWF_Security_Flow_Intake::control_args( array_merge( $scope, array( 'customer_user_id' => '9' ) ), 'wp.file_edit_policy' ) );
		$this->assertNotSame( $args['dedupe_key'], RWF_Security_Flow_Intake::control_args( array_merge( $scope, array( 'portal_id' => 'portal-b' ) ), 'wp.debug_display_policy' )['dedupe_key'] );
	}

	public function test_api_wire_rejects_tampering_and_unapproved_actions(): void {
		$id = '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c';
		$e = array(
			'schema' => 'security.flow-finding/v1',
			'event_id' => hash( 'sha256', 'security.flow-finding/v1|' . $id . '|42|wp.debug_display_policy|1' ),
			'installation_id' => $id,
			'portal_site_id' => 42,
			'finding_id' => 'wp.debug_display_policy',
			'finding_revision' => 1,
			'previous_revision' => 0,
			'expected_observed_at_ms' => null,
			'source_revision' => 'native-policy.v1.1',
			'projection' => array( 'accepted' => true, 'decision' => 'open', 'checkpoint' => array(
				'state' => 'open', 'lastObservedAt' => 1000, 'validUntil' => 60000, 'reviewRequired' => false,
			) ),
		);
		$wire = json_encode( $e, JSON_UNESCAPED_SLASHES );
		$this->assertSame( $e, RWF_Security_API_Event::parse( $wire ) );
		$this->assertNull( RWF_Security_API_Event::parse( $wire . ' ' ) );
		$this->assertNull( RWF_Security_API_Event::parse( '{"schema":"security.flow-finding/v1",' . substr( $wire, 1 ) ) );
		foreach ( array( 'portal_site_id' => '42', 'finding_revision' => 2, 'previous_revision' => 1, 'event_id' => str_repeat( 'f', 64 ), 'verified' => true, 'finding_id' => 'wp.component_advisory' ) as $key => $value ) {
			$this->assertNull( RWF_Security_API_Event::parse( json_encode( array_merge( $e, array( $key => $value ) ), JSON_UNESCAPED_SLASHES ) ), $key );
		}
		$e['projection']['decision'] = 'resolve';
		$this->assertNull( RWF_Security_API_Event::parse( json_encode( $e, JSON_UNESCAPED_SLASHES ) ) );
		$e['projection']['decision'] = 'open';
		$e['projection']['accepted'] = false;
		$this->assertNull( RWF_Security_API_Event::parse( json_encode( $e, JSON_UNESCAPED_SLASHES ) ) );
	}

	public function test_legacy_key_and_exact_ownership_candidate_only(): void {
		$scope = $this->scope();
		$vendor = '0f20a3d4-1111-2222-3333-123456789abc';
		$key = RWF_Security_Flow_Intake::legacy_key( $scope, $vendor, 'plugin', 'contact-form-7' );
		$this->assertSame( 'hub:vuln_found:42:' . substr( hash( 'sha256', $vendor . '|plugin:contact-form-7' ), 0, 16 ), $key );
		$this->assertNotSame( $key, RWF_Security_Flow_Intake::legacy_key( $scope, $vendor, 'theme', 'contact-form-7' ) );
		$this->assertNull( RWF_Security_Flow_Intake::legacy_key( $scope, $vendor, 'core', 'not-wordpress' ) );
		$this->assertSame( 'missing', RWF_Security_Flow_Intake::inspect_legacy( $scope, $vendor, 'plugin', 'contact-form-7' )['result'] );
		$args = RWF_Security_Flow_Intake::control_args( $scope, 'wp.debug_display_policy' );
		$args['dedupe_key'] = $key;
		$args['item_type'] = 'bug_report';
		$created = RWF_Intake::create_item( $args );
		$this->assertSame( array( 'result' => 'legacy_candidate', 'item_id' => $created['item_id'], 'status' => 'needs_triage' ), RWF_Security_Flow_Intake::inspect_legacy( $scope, $vendor, 'plugin', 'contact-form-7' ) );
		$this->assertSame( 'ownership_or_state_mismatch', RWF_Security_Flow_Intake::inspect_legacy( array_merge( $scope, array( 'customer_user_id' => 10 ) ), $vendor, 'plugin', 'contact-form-7' )['result'] );
		$this->assertSame( $key, RWF_CPT::get_meta( $created['item_id'], 'dedupe_key' ) );
		$this->assertCount( 1, $GLOBALS['rwf_test_posts'] );
	}
	public function test_existing_control_with_wrong_owner_trash_or_duplicate_is_not_adopted(): void {
		$scope = $this->scope();
		$args = RWF_Security_Flow_Intake::control_args( $scope, 'wp.file_edit_policy' );
		$item = RWF_Intake::create_item( $args )['item_id'];
		$this->assertSame( 'matched', RWF_Security_Flow_Intake::inspect_control( $scope, 'wp.file_edit_policy' )['result'] );
		$this->assertSame( 'ownership_or_state_mismatch', RWF_Security_Flow_Intake::inspect_control( array_merge( $scope, array( 'subscription_id' => 18 ) ), 'wp.file_edit_policy' )['result'] );
		$GLOBALS['rwf_test_posts'][ $item ]['post_status'] = 'trash';
		$this->assertSame( 'ownership_or_state_mismatch', RWF_Security_Flow_Intake::inspect_control( $scope, 'wp.file_edit_policy' )['result'] );
		$GLOBALS['rwf_test_posts'][ $item ]['post_status'] = 'publish';
		$duplicate = $item + 100;
		$GLOBALS['rwf_test_posts'][ $duplicate ] = $GLOBALS['rwf_test_posts'][ $item ];
		$GLOBALS['rwf_test_post_meta'][ $duplicate ] = $GLOBALS['rwf_test_post_meta'][ $item ];
		$this->assertSame( 'ambiguous', RWF_Security_Flow_Intake::inspect_control( $scope, 'wp.file_edit_policy' )['result'] );
	}
}
