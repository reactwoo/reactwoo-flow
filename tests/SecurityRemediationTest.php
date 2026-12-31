<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-remediation.php';

final class SecurityRemediationTest extends TestCase {
	private function checkpoint( $changes = array() ) {
		return array_merge( array( 'state' => 'open', 'lastObservedAt' => 1000, 'validUntil' => 6000, 'reviewRequired' => false ), $changes );
	}
	private function draft( $control = 'wp.debug_display_policy', $checkpoint = null, $now = 2000 ) {
		return RWF_Security_Remediation::draft( 'portal-a', 42, $control, $checkpoint ?? $this->checkpoint(), $now );
	}
	public function test_both_controls_have_complete_reviewable_plans_without_commercial_decisions(): void {
		foreach ( array( 'wp.debug_display_policy', 'wp.file_edit_policy' ) as $control ) {
			$draft = $this->draft( $control );
			$this->assertSame( 'security.remediation-draft/v1', $draft['schema'] );
			$this->assertSame( $control, $draft['control_id'] );
			$this->assertSame( 'low', $draft['priority'] );
			$this->assertSame( 'draft', $draft['status'] );
			$this->assertSame( 'unassessed', $draft['coverage'] );
			$this->assertNull( $draft['estimate_minutes'] );
			$this->assertSame( 'not_requested', $draft['approval'] );
			$this->assertArrayNotHasKey( 'price', $draft );
			foreach ( array( 'customer_summary', 'limitation', 'dependencies', 'actions', 'risks', 'rollback', 'verification' ) as $field ) {
				$this->assertNotEmpty( $draft['plan'][ $field ] );
			}
			$this->assertSame( RWF_Security_Finding::dedupe_key( 'portal-a', 42, $control ), $draft['finding_key'] );
			$this->assertSame( 1000, $draft['observed_at_ms'] );
			$this->assertSame( 6000, $draft['valid_until_ms'] );
		}
	}
	public function test_only_fresh_confirmed_open_supported_findings_are_plannable(): void {
		foreach ( array(
			array( 'state' => 'resolved' ), array( 'state' => 'unconfirmed' ),
			array( 'reviewRequired' => true ), array( 'reviewRequired' => 0 ),
			array( 'validUntil' => 2000 ), array( 'lastObservedAt' => 2001 ),
			array( 'lastObservedAt' => -1 ), array( 'validUntil' => '6000' ),
			array( 'validUntil' => 9007199254740992 ),
		) as $changes ) {
			$this->assertNull( $this->draft( 'wp.debug_display_policy', $this->checkpoint( $changes ) ) );
		}
		$this->assertNull( $this->draft( 'wp.component_advisory' ) );
		$this->assertNull( $this->draft( 'arbitrary.control' ) );
		$this->assertNull( $this->draft( 'wp.debug_display_policy', null, 6000 ) );
		$this->assertNull( RWF_Security_Remediation::draft( 'portal-a', '42', 'wp.debug_display_policy', $this->checkpoint(), 2000 ) );
	}
	public function test_agent_context_is_catalogue_only_and_not_tenant_specific(): void {
		$checkpoint = $this->checkpoint( array( 'raw_log' => 'private fixture', 'priority' => 'critical', 'title' => 'untrusted fixture' ) );
		$args = RWF_Security_Remediation::agent_args( 'portal-a', 42, 'wp.debug_display_policy', $checkpoint, 2000 );
		$this->assertSame( 'planning', $args['agent_type'] );
		$this->assertSame( 'security-remediation-draft.md', $args['prompt_template'] );
		$this->assertSame( array( 'control_id', 'catalogue_revision', 'priority', 'baseline' ), array_keys( $args['input_context'] ) );
		$this->assertSame( 'low', $args['input_context']['priority'] );
		$this->assertSame( $args, RWF_Security_Remediation::agent_args( 'portal-b', 99, 'wp.debug_display_policy', $this->checkpoint(), 2000 ) );
		$json = json_encode( $args );
		foreach ( array( 'private fixture', 'untrusted fixture', 'portal-a', 'finding_key', 'observed_at_ms', 'subscription_id' ) as $not_allowed ) {
			$this->assertStringNotContainsString( $not_allowed, $json );
		}
		$this->assertNull( RWF_Security_Remediation::agent_args( 'portal-a', 42, 'wp.debug_display_policy', $checkpoint, 6000 ) );
		$this->assertFileExists( RWF_PLUGIN_DIR . 'prompts/security-remediation-draft.md' );
	}
}
