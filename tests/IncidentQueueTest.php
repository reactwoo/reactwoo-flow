<?php
/**
 * @package ReactWoo_Flow
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers RWF_Incident_Queue
 */
class IncidentQueueTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['rwf_test_post_meta'] = array();
		$GLOBALS['rwf_test_posts']     = array();
		$GLOBALS['rwf_test_options']   = array();
		$GLOBALS['rwf_test_actions']   = array();
		$GLOBALS['rwf_test_mail']      = array();
		$GLOBALS['rwf_test_filters']   = array();
	}

	/**
	 * @param string $local Local time in Johannesburg.
	 * @return int
	 */
	private function sast( $local ) {
		return ( new DateTimeImmutable( $local, new DateTimeZone( 'Africa/Johannesburg' ) ) )->getTimestamp();
	}

	/**
	 * A filed hub incident (as RWF_Intake::create_item() leaves it).
	 *
	 * @param int    $id     Item ID.
	 * @param string $status Status.
	 * @return void
	 */
	private function incident( $id, $status = 'needs_triage' ) {
		$GLOBALS['rwf_test_posts'][ $id ] = (object) array( 'ID' => $id, 'post_type' => RWF_CPT::POST_TYPE, 'post_title' => 'Website down: client.example.com' );
		RWF_CPT::update_meta( $id, 'source', 'system_event' );
		RWF_CPT::update_meta( $id, 'status', $status );
		RWF_CPT::update_meta( $id, 'priority', 'critical' );
		RWF_CPT::update_meta( $id, 'site_url', 'https://client.example.com' );
		RWF_Incident_Queue::on_created( $id, array( 'source' => 'system_event' ) );
	}

	public function test_defaults_are_the_agreed_ones() {
		$cfg = RWF_Incident_Queue::settings();
		$this->assertTrue( $cfg['enabled'] );
		$this->assertSame( 'support@reactwoo.com', $cfg['email'] );
		$this->assertSame( 30, $cfg['minutes'] );
		$this->assertSame( '07:00', $cfg['start'] );
		$this->assertSame( '22:00', $cfg['end'] );
		$this->assertSame( 'Africa/Johannesburg', $cfg['timezone'] );
	}

	public function test_bad_settings_fall_back_to_defaults() {
		$GLOBALS['rwf_test_options'][ RWF_Incident_Queue::OPTION ] = array( 'email' => 'not-an-email', 'start' => '25:00', 'timezone' => 'Mars/Base', 'minutes' => 0 );
		$cfg = RWF_Incident_Queue::settings();
		$this->assertSame( 'support@reactwoo.com', $cfg['email'] );
		$this->assertSame( '07:00', $cfg['start'] );
		$this->assertSame( 'Africa/Johannesburg', $cfg['timezone'] );
		$this->assertSame( 1, $cfg['minutes'] );
	}

	public function test_due_30_minutes_later_inside_cover_hours() {
		$cfg = RWF_Incident_Queue::settings();
		$this->assertSame( $this->sast( '2026-12-16 10:30' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-16 10:00' ), $cfg ) );
		$this->assertSame( $this->sast( '2026-12-16 21:59' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-16 21:29' ), $cfg ) );
	}

	public function test_outside_cover_hours_due_at_the_next_cover_start() {
		$cfg = RWF_Incident_Queue::settings();
		$this->assertSame( $this->sast( '2026-12-17 07:00' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-16 21:45' ), $cfg ) );
		$this->assertSame( $this->sast( '2026-12-17 07:00' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-17 03:00' ), $cfg ) );
		$this->assertSame( $this->sast( '2026-12-17 07:00' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-17 06:29' ), $cfg ) );
		$this->assertSame( $this->sast( '2026-12-17 07:01' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-17 06:31' ), $cfg ) );
	}

	public function test_overnight_cover_window() {
		$cfg = array_merge( RWF_Incident_Queue::settings(), array( 'start' => '18:00', 'end' => '06:00' ) );
		$this->assertSame( $this->sast( '2026-12-17 02:30' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-17 02:00' ), $cfg ) );
		$this->assertSame( $this->sast( '2026-12-17 18:00' ), RWF_Incident_Queue::due_at( $this->sast( '2026-12-17 10:00' ), $cfg ) );
	}

	public function test_only_hub_incidents_wait_for_an_agent() {
		RWF_Incident_Queue::on_created( 5, array( 'source' => 'managed_site' ) );
		$this->assertSame( '', RWF_CPT::get_meta( 5, 'escalation' ) );
		$this->incident( 6 );
		$this->assertSame( 'pending', RWF_CPT::get_meta( 6, 'escalation' ) );
		$this->assertGreaterThan( time(), (int) RWF_CPT::get_meta( 6, 'escalation_due' ) );
	}

	public function test_unclaimed_incident_past_due_emails_support_once() {
		$this->incident( 7 );
		$due = (int) RWF_CPT::get_meta( 7, 'escalation_due' );

		$this->assertSame( array( 'sent' => 0, 'picked_up' => 0 ), RWF_Incident_Queue::check( $due - 60 ) );
		$this->assertSame( array(), $GLOBALS['rwf_test_mail'] );

		$this->assertSame( array( 'sent' => 1, 'picked_up' => 0 ), RWF_Incident_Queue::check( $due ) );
		$this->assertCount( 1, $GLOBALS['rwf_test_mail'] );
		list( $to, $subject, $body, $headers ) = $GLOBALS['rwf_test_mail'][0];
		$this->assertSame( 'support@reactwoo.com', $to );
		$this->assertStringContainsString( 'Not picked up (critical)', $subject );
		$this->assertStringContainsString( '#7', $subject );
		$this->assertStringContainsString( 'https://client.example.com', $body );
		$this->assertStringContainsString( 'still needs a human approval', $body );
		$this->assertContains( 'Auto-Submitted: auto-generated', $headers );
		$this->assertSame( 'sent', RWF_CPT::get_meta( 7, 'escalation' ) );

		RWF_Incident_Queue::check( $due + 600 );
		$this->assertCount( 1, $GLOBALS['rwf_test_mail'] );
	}

	public function test_moving_the_status_on_counts_as_picked_up() {
		$this->incident( 8 );
		RWF_CPT::update_meta( 8, 'status', 'in_progress' );
		$this->assertSame( array( 'sent' => 0, 'picked_up' => 1 ), RWF_Incident_Queue::check( time() + 86400 ) );
		$this->assertSame( 'not_needed', RWF_CPT::get_meta( 8, 'escalation' ) );
		$this->assertSame( array(), $GLOBALS['rwf_test_mail'] );
	}

	public function test_an_agent_claim_counts_as_picked_up() {
		$this->incident( 9 );
		$r = RWF_Incident_Queue::claim( 9, 'Claude', 1765900000 );
		$this->assertIsArray( $r );
		$this->assertSame( 'claude', $r['claimed_by'] );
		$this->assertSame( 1765900000, $r['claimed_at'] );
		$this->assertSame( 'not_needed', RWF_CPT::get_meta( 9, 'escalation' ) );
		RWF_Incident_Queue::check( time() + 86400 );
		$this->assertSame( array(), $GLOBALS['rwf_test_mail'] );
	}

	public function test_claims_are_exclusive_and_repeatable_by_the_same_agent() {
		$this->incident( 10 );
		RWF_Incident_Queue::claim( 10, 'grok', 1765900000 );
		$again = RWF_Incident_Queue::claim( 10, 'grok', 1765909999 );
		$this->assertSame( 1765900000, $again['claimed_at'] );
		$other = RWF_Incident_Queue::claim( 10, 'claude', 1765909999 );
		$this->assertInstanceOf( WP_Error::class, $other );
		$this->assertSame( 409, $other->get_error_data()['status'] );
	}

	public function test_only_hub_incidents_can_be_claimed() {
		$GLOBALS['rwf_test_posts'][11] = (object) array( 'ID' => 11, 'post_type' => RWF_CPT::POST_TYPE );
		RWF_CPT::update_meta( 11, 'source', 'managed_site' );
		$this->assertInstanceOf( WP_Error::class, RWF_Incident_Queue::claim( 11, 'claude', 1 ) );
		$this->incident( 12 );
		$this->assertInstanceOf( WP_Error::class, RWF_Incident_Queue::claim( 12, '', 1 ) );
	}

	public function test_disabled_sends_nothing() {
		$this->incident( 13 );
		$GLOBALS['rwf_test_options'][ RWF_Incident_Queue::OPTION ] = array( 'enabled' => false );
		RWF_Incident_Queue::check( time() + 86400 );
		$this->assertSame( array(), $GLOBALS['rwf_test_mail'] );
		$this->assertSame( 'pending', RWF_CPT::get_meta( 13, 'escalation' ) );
	}

	public function test_email_intake_skips_the_fallback_email() {
		$raw  = "From: ReactWoo <support@reactwoo.com>\nTo: support@reactwoo.com\nSubject: [ReactWoo] Not picked up (critical): Website down (#7)\nAuto-Submitted: auto-generated\nX-RWF-Escalation: 7\n\nNo agent has picked up this incident.";
		$mail = RWF_Email_Intake::parse( $raw );
		$this->assertTrue( RWF_Email_Intake::is_automated( $mail ) );
	}
}
