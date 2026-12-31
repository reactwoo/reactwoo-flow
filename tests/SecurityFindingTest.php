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

	private function projection( $decision, $state, $observed = 1500, $expires = 3000, $accepted = true ) {
		return array(
			'accepted'   => $accepted,
			'decision'   => $decision,
			'checkpoint' => array(
				'state'          => $state,
				'lastObservedAt' => $observed,
				'validUntil'     => $expires,
				'reviewRequired' => 'review' === $decision,
			),
		);
	}

	private function plan( $projection, $status = null, $last = 1000, $site = 42, $portal = 'portal-a' ) {
		return RWF_Security_Finding::plan_workflow_update( $portal, $site, 'finding-1', $projection, $last, $status, 2000 );
	}

	public function test_new_and_repeated_findings_use_same_intake_identity() {
		$first = $this->plan( $this->projection( 'open', 'open' ), null, null );
		$this->assertSame( 'ensure_item', $first['action'] );
		$this->assertSame( $first['dedupe_key'], $this->plan( $this->projection( 'retain', 'open' ), 'in_progress' )['dedupe_key'] );
		$this->assertSame( 'record_checkpoint', $this->plan( $this->projection( 'retain', 'open' ), 'in_progress' )['action'] );
		$this->assertSame( 'ensure_item', $this->plan( $this->projection( 'retain', 'open' ) )['action'] );
		$this->assertSame( 'manual_triage', $this->plan( $this->projection( 'retain', 'open' ), 'closed' )['action'] );
		$this->assertNotSame( $first['dedupe_key'], $this->plan( $this->projection( 'open', 'open' ), null, null, 43 )['dedupe_key'] );
		$this->assertNotSame( $first['dedupe_key'], $this->plan( $this->projection( 'open', 'open' ), null, null, 42, 'portal-b' )['dedupe_key'] );
	}

	public function test_recurrence_requests_existing_item_triage_without_inserting() {
		foreach ( array( 'resolved', 'closed', 'duplicate', 'wont_fix' ) as $status ) {
			$plan = $this->plan( $this->projection( 'reopen', 'open' ), $status );
			$this->assertSame( 'request_triage', $plan['action'] );
			$this->assertSame( 'needs_triage', $plan['target_status'] );
		}
		$this->assertSame( 'record_recurrence', $this->plan( $this->projection( 'reopen', 'open' ), 'in_progress' )['action'] );
		$this->assertSame( 'manual_triage', $this->plan( $this->projection( 'reopen', 'open' ), 'released' )['action'] );
		$this->assertSame( 'ensure_item', $this->plan( $this->projection( 'reopen', 'open' ) )['action'] );
	}

	public function test_verification_and_unknown_never_automatically_close_work() {
		$verified = $this->plan( $this->projection( 'resolve', 'resolved' ), 'in_progress' );
		$this->assertSame( 'record_verification', $verified['action'] );
		$this->assertNull( $verified['target_status'] );
		$unknown = $this->plan( $this->projection( 'review', 'open' ), 'in_progress' );
		$this->assertSame( 'record_review', $unknown['action'] );
		$this->assertTrue( $unknown['review_required'] );
		$this->assertNull( $unknown['target_status'] );
		$this->assertSame( 'record_checkpoint', $this->plan( $this->projection( 'ignore', 'unconfirmed' ) )['action'] );
	}

	public function test_replays_expired_and_inconsistent_projections_are_rejected() {
		$this->assertNull( $this->plan( $this->projection( 'resolve', 'resolved', 1000 ), 'in_progress' ) );
		$this->assertNull( $this->plan( $this->projection( 'resolve', 'resolved', 1500, 2000 ), 'in_progress' ) );
		$this->assertNull( $this->plan( $this->projection( 'resolve', 'resolved', 2001 ), 'in_progress' ) );
		$this->assertNull( $this->plan( $this->projection( 'resolve', 'resolved', 1500, 3000, false ), 'in_progress' ) );
		$this->assertNull( $this->plan( $this->projection( 'resolve', 'open' ), 'in_progress' ) );
		$this->assertNull( $this->plan( $this->projection( 'reopen', 'resolved' ), 'closed' ) );
		$this->assertNull( $this->plan( $this->projection( 'retain', 'open' ), 'invalid_status' ) );
	}
}
