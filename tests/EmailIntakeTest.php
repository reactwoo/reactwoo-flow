<?php
/**
 * @package ReactWoo_Flow
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers RWF_Email_Intake
 */
class EmailIntakeTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['rwf_test_post_meta']   = array();
		$GLOBALS['rwf_test_posts']       = array();
		$GLOBALS['rwf_test_options']     = array( 'admin_email' => 'support@reactwoo.example' );
		$GLOBALS['rwf_test_actions']     = array();
		$GLOBALS['rwf_test_mail']        = array();
		$GLOBALS['rwf_test_filters']     = array();
		$GLOBALS['rwf_test_insert_fail'] = false;
		$user                            = new WP_User();
		$user->ID                        = 41;
		$user->user_email                = 'owner@client.example.com';
		$GLOBALS['rwf_test_users']       = array( $user );
	}

	/**
	 * @param array<string,string> $headers Extra or replacement headers.
	 * @param string               $body    Body.
	 * @return string
	 */
	private function raw( $headers = array(), $body = "Hi,\r\nThe contact form on client.example.com stopped sending.\r\n\r\nOn Tue, 8 Dec 2026 at 10:00 Support <support@reactwoo.example> wrote:\r\n> Old thread\r\n" ) {
		$h = array_merge(
			array(
				'From'         => 'Jo Owner <owner@client.example.com>',
				'To'           => 'support@reactwoo.example',
				'Subject'      => 'Contact form broken',
				'Message-ID'   => '<abc123@mail.client.example.com>',
				'Date'         => 'Wed, 9 Dec 2026 09:00:00 +0000',
				'Content-Type' => 'text/plain; charset=utf-8',
			),
			$headers
		);
		$out = '';
		foreach ( $h as $k => $v ) {
			if ( null !== $v ) {
				$out .= $k . ': ' . $v . "\r\n";
			}
		}
		return $out . "\r\n" . $body;
	}

	public function test_a_customer_email_becomes_a_held_item_and_asks_the_account_to_confirm() {
		$GLOBALS['rwf_test_filters']['rwf_email_resolve_sender'] = function ( $found ) {
			$found['sites'] = array( array( 'id' => 501, 'url' => 'https://client.example.com' ), array( 'id' => 502, 'url' => 'https://other.example.org' ) );
			return $found;
		};
		$r = RWF_Email_Intake::ingest( $this->raw(), 'imap' );
		$this->assertSame( 'created', $r['status'] );
		$id = $r['item_id'];
		$this->assertSame( 'support_email', RWF_CPT::get_meta( $id, 'source' ) );
		$this->assertSame( '41', RWF_CPT::get_meta( $id, 'customer_user_id' ) );
		$this->assertSame( '501', RWF_CPT::get_meta( $id, 'managed_site_id' ) );
		$this->assertSame( 'pending', RWF_CPT::get_meta( $id, 'email_verification' ) );
		$this->assertTrue( RWF_Email_Intake::is_held( $id ) );
		$post = $GLOBALS['rwf_test_posts'][ $id ];
		$this->assertStringContainsString( 'stopped sending', $post['post_content'] );
		$this->assertStringNotContainsString( 'Old thread', $post['post_content'] );
		$this->assertStringContainsString( 'Sender not verified yet', $post['post_content'] );
		$confirm = end( $GLOBALS['rwf_test_mail'] );
		$this->assertSame( 'owner@client.example.com', $confirm[0] );
		$this->assertStringContainsString( 'rwf_email_confirm=' . $id, $confirm[2] );
		$this->assertContains( 'Auto-Submitted: auto-replied', $confirm[3] );
	}

	public function test_the_same_message_is_filed_once() {
		$first  = RWF_Email_Intake::ingest( $this->raw() );
		$second = RWF_Email_Intake::ingest( $this->raw( array( 'Subject' => 'Fwd: Contact form broken' ) ) );
		$this->assertSame( 'duplicate', $second['status'] );
		$this->assertSame( $first['item_id'], $second['item_id'] );
	}

	public function test_an_unknown_sender_gets_no_email_and_waits_for_an_operator() {
		$r = RWF_Email_Intake::ingest( $this->raw( array( 'From' => 'someone@elsewhere.example' ) ) );
		$this->assertSame( 'created', $r['status'] );
		$this->assertSame( 'unmatched', RWF_CPT::get_meta( $r['item_id'], 'email_verification' ) );
		$this->assertSame( '', RWF_CPT::get_meta( $r['item_id'], 'customer_user_id' ) );
		foreach ( $GLOBALS['rwf_test_mail'] as $mail ) {
			$this->assertNotSame( 'someone@elsewhere.example', $mail[0] );
		}
	}

	/**
	 * @return array<string,array{0:array<string,string>}>
	 */
	public function automated_provider() {
		return array(
			'out of office' => array( array( 'Auto-Submitted' => 'auto-replied' ) ),
			'bulk'          => array( array( 'Precedence' => 'bulk' ) ),
			'mailing list'  => array( array( 'List-Id' => '<news.example.com>' ) ),
			'bounce'        => array( array( 'From' => 'MAILER-DAEMON@mx.example.com' ) ),
			'own address'   => array( array( 'From' => 'ReactWoo <support@reactwoo.example>' ) ),
		);
	}

	/**
	 * @dataProvider automated_provider
	 * @param array<string,string> $headers Headers.
	 */
	public function test_automated_mail_is_never_filed( $headers ) {
		$r = RWF_Email_Intake::ingest( $this->raw( $headers ) );
		$this->assertSame( 'skipped', $r['status'] );
		$this->assertEmpty( $GLOBALS['rwf_test_posts'] );
	}

	public function test_mail_from_a_person_with_sending_service_headers_is_filed() {
		$r = RWF_Email_Intake::ingest( $this->raw( array( 'From' => 'someone@elsewhere.example', 'List-Unsubscribe' => '<mailto:unsub@mailer.example>', 'X-Auto-Response-Suppress' => 'All' ) ) );
		$this->assertSame( 'created', $r['status'] );
		$this->assertSame( 'unmatched', RWF_CPT::get_meta( $r['item_id'], 'email_verification' ) );
	}

	public function test_skipped_mail_is_recorded_for_operators() {
		RWF_Email_Intake::ingest( $this->raw( array( 'Auto-Submitted' => 'auto-replied', 'Subject' => 'Out of office' ) ) );
		$log = get_option( RWF_Email_Intake::SKIPPED );
		$this->assertCount( 1, $log );
		$this->assertSame( 'automated', $log[0]['reason'] );
		$this->assertSame( 'Out of office', $log[0]['subject'] );
		$this->assertSame( 'owner@client.example.com', $log[0]['from'] );
		for ( $i = 0; $i < 60; $i++ ) {
			RWF_Email_Intake::ingest( $this->raw( array( 'Precedence' => 'bulk', 'Message-ID' => '<b' . $i . '@x>' ) ) );
		}
		$this->assertCount( RWF_Email_Intake::SKIPPED_KEEP, get_option( RWF_Email_Intake::SKIPPED ) );
	}

	public function test_multipart_prefers_plain_text_and_decodes_headers() {
		$body = "--b1\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>HTML version</p>\r\n--b1\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode( "Plain caf\xc3\xa9 version" ) . "\r\n--b1--\r\n";
		$mail = RWF_Email_Intake::parse( $this->raw( array( 'Content-Type' => 'multipart/alternative; boundary="b1"', 'Subject' => '=?UTF-8?B?' . base64_encode( "Caf\xc3\xa9 menu" ) . '?=' ), $body ) );
		$this->assertSame( "Plain caf\xc3\xa9 version", $mail['body'] );
		$this->assertSame( "Caf\xc3\xa9 menu", $mail['subject'] );
		$this->assertSame( 'abc123@mail.client.example.com', $mail['message_id'] );
		$this->assertSame( 'Jo Owner', $mail['from_name'] );
	}

	public function test_html_only_mail_is_reduced_to_text() {
		$mail = RWF_Email_Intake::parse( $this->raw( array( 'Content-Type' => 'text/html; charset=utf-8' ), '<p>Hello<br>there</p><script>alert(1)</script>' ) );
		$this->assertSame( "Hello\nthere", $mail['body'] );
	}

	public function test_site_is_picked_only_when_unambiguous() {
		$sites = array( array( 'id' => 1, 'url' => 'https://www.alpha.example' ), array( 'id' => 2, 'url' => 'https://beta.example' ) );
		$this->assertSame( 1, RWF_Email_Intake::pick_site( $sites, 'problem on alpha.example today' )['id'] );
		$this->assertNull( RWF_Email_Intake::pick_site( $sites, 'both alpha.example and beta.example' ) );
		$this->assertNull( RWF_Email_Intake::pick_site( $sites, 'notalpha.example.com' ) );
		$this->assertSame( 2, RWF_Email_Intake::pick_site( array( $sites[1] ), 'no host named' )['id'] );
	}

	public function test_confirmation_token_is_bound_to_item_address_and_expiry() {
		$id = RWF_Email_Intake::ingest( $this->raw() )['item_id'];
		$exp = time() + 3600;
		$good = RWF_Email_Intake::token( $id, 'owner@client.example.com', $exp );
		$this->assertTrue( RWF_Email_Intake::check_token( $id, $exp, $good ) );
		$this->assertFalse( RWF_Email_Intake::check_token( $id, $exp + 1, $good ) );
		$this->assertFalse( RWF_Email_Intake::check_token( $id, time() - 1, RWF_Email_Intake::token( $id, 'owner@client.example.com', time() - 1 ) ) );
		$this->assertFalse( RWF_Email_Intake::check_token( $id, $exp, RWF_Email_Intake::token( $id, 'attacker@example.com', $exp ) ) );
	}

	public function test_held_items_cannot_be_worked_on_until_verified() {
		$id = RWF_Email_Intake::ingest( $this->raw() )['item_id'];
		$GLOBALS['rwf_test_filters']['rwf_status_transition_allowed'] = array( 'RWF_Email_Intake', 'filter_transition' );
		$refused = RWF_CPT::transition_status( $id, 'in_progress' );
		$this->assertInstanceOf( 'WP_Error', $refused );
		$this->assertSame( 'rwf_email_unverified', $refused->get_error_code() );
		$this->assertTrue( RWF_CPT::transition_status( $id, 'awaiting_information' ) );

		$this->assertTrue( RWF_Email_Intake::mark_verified( $id, 'customer' ) );
		$this->assertFalse( RWF_Email_Intake::is_held( $id ) );
		$this->assertFalse( RWF_Email_Intake::check_token( $id, time() + 60, RWF_Email_Intake::token( $id, 'owner@client.example.com', time() + 60 ) ) );
		$this->assertTrue( true === RWF_Email_Intake::filter_transition( true, $id, 'needs_triage', 'in_progress' ) );
	}

	public function test_confirmation_emails_are_rate_limited_per_address() {
		for ( $i = 0; $i < 7; $i++ ) {
			RWF_Email_Intake::ingest( $this->raw( array( 'Message-ID' => '<m' . $i . '@x>' ) ) );
		}
		$this->assertCount( RWF_Email_Intake::CONFIRM_LIMIT, array_filter( $GLOBALS['rwf_test_mail'], function ( $m ) { return 'Please confirm your support request' === $m[1]; } ) );
	}

	public function test_items_from_other_sources_are_never_held() {
		$r = RWF_Intake::create_item( array( 'title' => 'T', 'description' => 'D', 'source' => 'customer_portal', 'category' => 'problem', 'notify' => false ) );
		$this->assertFalse( RWF_Email_Intake::is_held( $r['item_id'] ) );
	}
}
