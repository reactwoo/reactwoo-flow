<?php
/**
 * @package ReactWoo_Flow
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers RWF_Intake::create_item
 */
class IntakeCreateItemTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['rwf_test_post_meta']   = array();
		$GLOBALS['rwf_test_posts']       = array();
		$GLOBALS['rwf_test_options']     = array();
		$GLOBALS['rwf_test_actions']     = array();
		$GLOBALS['rwf_test_mail']        = array();
		$GLOBALS['rwf_test_insert_fail'] = false;
		unset( $GLOBALS['rwf_test_filters']['rwf_email_own_address'] );
	}

	/**
	 * @param array<string, mixed> $overrides Overrides.
	 * @return array<string, mixed>
	 */
	private function args( $overrides = array() ) {
		return array_merge(
			array(
				'title'            => 'Contact form stopped sending',
				'description'      => 'Since this morning the form shows a spinner and never sends.',
				'source'           => 'managed_site',
				'category'         => 'problem',
				'customer_email'   => 'owner@client.example.com',
				'customer_user_id' => 41,
				'subscription_id'  => 7001,
				'managed_site_id'  => 501,
				'site_url'         => 'https://client.example.com',
				'page_url'         => 'https://client.example.com/contact/',
				'dedupe_key'       => 'portal:site:501:req:abc123',
				'environment'      => array( 'wordpress_version' => '6.9', 'php_version' => '8.2', 'license_key' => 'SECRET' ),
				'notify'           => false,
			),
			$overrides
		);
	}

	public function test_creates_support_item_with_all_fields() {
		$result = RWF_Intake::create_item( $this->args() );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$id = $result['item_id'];
		$this->assertSame( 'Contact form stopped sending', $GLOBALS['rwf_test_posts'][ $id ]['post_title'] );
		$this->assertSame( 0, $GLOBALS['rwf_test_posts'][ $id ]['post_author'] );
		$this->assertSame( 'support_ticket', RWF_CPT::get_meta( $id, 'item_type' ) );
		$this->assertSame( 'managed_maintenance', RWF_CPT::get_meta( $id, 'product' ) );
		$this->assertSame( 'managed_site', RWF_CPT::get_meta( $id, 'source' ) );
		$this->assertSame( 'problem', RWF_CPT::get_meta( $id, 'support_category' ) );
		$this->assertSame( '41', RWF_CPT::get_meta( $id, 'customer_user_id' ) );
		$this->assertSame( '7001', RWF_CPT::get_meta( $id, 'subscription_id' ) );
		$this->assertSame( '501', RWF_CPT::get_meta( $id, 'managed_site_id' ) );
		$this->assertSame( 'https://client.example.com/contact/', RWF_CPT::get_meta( $id, 'page_url' ) );
		$this->assertSame( '6.9', RWF_CPT::get_meta( $id, 'wordpress_version' ) );
		$this->assertSame( 'needs_triage', RWF_CPT::get_meta( $id, 'status' ) );
		$this->assertSame( '', RWF_CPT::get_meta( $id, 'reply_to' ) );
		$this->assertSame( '', RWF_CPT::get_meta( $id, 'from_name' ) );
		$this->assertSame( '', RWF_CPT::get_meta( $id, 'admin_email' ) );
		$this->assertSame( '', RWF_CPT::get_meta( $id, 'maintenance_plan' ) );
		$this->assertSame( '', RWF_CPT::get_meta( $id, 'site_name' ) );
	}

	public function test_environment_only_passes_allowed_fields() {
		$result = RWF_Intake::create_item( $this->args() );
		$this->assertSame( '', RWF_CPT::get_meta( $result['item_id'], 'license_key' ) );
	}

	public function test_same_dedupe_key_returns_the_first_item() {
		$first  = RWF_Intake::create_item( $this->args() );
		$second = RWF_Intake::create_item( $this->args( array( 'title' => 'Retry' ) ) );

		$this->assertTrue( $first['created'] );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $first['item_id'], $second['item_id'] );
		$this->assertCount( 1, $GLOBALS['rwf_test_posts'] );
	}

	public function test_lock_is_released_after_create() {
		RWF_Intake::create_item( $this->args() );
		$this->assertSame( array(), array_filter( array_keys( $GLOBALS['rwf_test_options'] ), function ( $k ) {
			return 0 === strpos( $k, 'rwf_dedupe_lock_' );
		} ) );
	}

	public function test_concurrent_create_with_same_key_is_refused_not_duplicated() {
		$GLOBALS['rwf_test_options'][ 'rwf_dedupe_lock_' . md5( 'portal:site:501:req:abc123' ) ] = time();
		$result = RWF_Intake::create_item( $this->args() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rwf_dedupe_busy', $result->get_error_code() );
		$this->assertCount( 0, $GLOBALS['rwf_test_posts'] );
	}

	public function test_stale_lock_does_not_block_forever() {
		$GLOBALS['rwf_test_options'][ 'rwf_dedupe_lock_' . md5( 'portal:site:501:req:abc123' ) ] = time() - 300;
		$result = RWF_Intake::create_item( $this->args() );
		$this->assertTrue( $result['created'] );
	}

	public function test_without_dedupe_key_each_call_creates() {
		RWF_Intake::create_item( $this->args( array( 'dedupe_key' => '' ) ) );
		RWF_Intake::create_item( $this->args( array( 'dedupe_key' => '' ) ) );
		$this->assertCount( 2, $GLOBALS['rwf_test_posts'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public function invalid_args() {
		return array(
			'no title'             => array( array( 'title' => '' ), 'rwf_missing_fields' ),
			'no description'       => array( array( 'description' => '   ' ), 'rwf_missing_fields' ),
			'title too long'       => array( array( 'title' => str_repeat( 'a', 201 ) ), 'rwf_too_long' ),
			'unknown source'       => array( array( 'source' => 'hacker' ), 'rwf_invalid_source' ),
			'support without cat'  => array( array( 'category' => '' ), 'rwf_invalid_category' ),
			'unknown category'     => array( array( 'category' => 'refund' ), 'rwf_invalid_category' ),
			'unknown product'      => array( array( 'product' => 'nope' ), 'rwf_invalid_option' ),
			'bad email'            => array( array( 'customer_email' => 'not-an-email' ), 'rwf_invalid_email' ),
			'bad reply-to'         => array( array( 'reply_to' => 'not-an-email' ), 'rwf_invalid_email' ),
			'bad admin email'      => array( array( 'admin_email' => 'admin@' ), 'rwf_invalid_email' ),
			'reply-to injection'   => array( array( 'reply_to' => "editor@client.example.com\nBcc: evil@example.com" ), 'rwf_invalid_email' ),
			'javascript url'       => array( array( 'page_url' => 'javascript:alert(1)' ), 'rwf_invalid_url' ),
			'bad dedupe key'       => array( array( 'dedupe_key' => 'has spaces' ), 'rwf_invalid_dedupe_key' ),
			'dedupe key too long'  => array( array( 'dedupe_key' => str_repeat( 'k', 192 ) ), 'rwf_invalid_dedupe_key' ),
		);
	}

	/**
	 * @dataProvider invalid_args
	 * @param array<string, mixed> $overrides Overrides.
	 * @param string               $code      Expected error code.
	 */
	public function test_invalid_input_is_refused( $overrides, $code ) {
		$result = RWF_Intake::create_item( $this->args( $overrides ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertCount( 0, $GLOBALS['rwf_test_posts'] );
	}

	public function test_system_event_needs_no_category() {
		$result = RWF_Intake::create_item( $this->args( array( 'source' => 'system_event', 'category' => '', 'item_type' => 'bug_report' ) ) );
		$this->assertTrue( $result['created'] );
	}

	public function test_insert_failure_releases_lock_and_reports_error() {
		$GLOBALS['rwf_test_insert_fail'] = true;
		$result = RWF_Intake::create_item( $this->args() );

		$this->assertSame( 'rwf_insert_failed', $result->get_error_code() );
		$this->assertArrayNotHasKey( 'rwf_dedupe_lock_' . md5( 'portal:site:501:req:abc123' ), $GLOBALS['rwf_test_options'] );
	}

	public function test_created_hook_fires_once() {
		RWF_Intake::create_item( $this->args() );
		RWF_Intake::create_item( $this->args() );
		$hooks = array_filter( $GLOBALS['rwf_test_actions'], function ( $a ) {
			return 'rwf_item_created' === $a[0];
		} );
		$this->assertCount( 1, $hooks );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function contact_support_categories() {
		return array(
			'backups'     => array( 'backups', 'Backups' ),
			'security'    => array( 'security', 'Security' ),
			'performance' => array( 'performance', 'Performance' ),
			'bugs'        => array( 'bugs', 'Bugs' ),
			'content'     => array( 'content', 'Content' ),
			'site_down'   => array( 'site_down', 'Site down / urgent' ),
			'other'       => array( 'other', 'Other' ),
		);
	}

	/**
	 * @dataProvider contact_support_categories
	 * @param string $key   Category key from the portal payload.
	 * @param string $label Expected label.
	 */
	public function test_contact_support_categories_stay_with_the_original_four( $key, $label ) {
		$categories = RWF_CPT::get_support_categories();

		$this->assertSame( 'Website change', $categories['website_change'] );
		$this->assertSame( 'Report a problem', $categories['problem'] );
		$this->assertSame( 'Improve my website', $categories['improvement'] );
		$this->assertSame( 'Ask a question', $categories['question'] );
		$this->assertSame( $label, $categories[ $key ] );

		$result = RWF_Intake::create_item(
			$this->args(
				array(
					'category'   => $key,
					'dedupe_key' => 'portal:site:501:req:' . $key,
					'priority'   => 'site_down' === $key ? 'high' : 'medium',
					'title'      => 'Branding Marketing · ' . $label . ': Last night failed',
				)
			)
		);

		$this->assertTrue( $result['created'] );
		$this->assertSame( $key, RWF_CPT::get_meta( $result['item_id'], 'support_category' ) );
		if ( 'site_down' === $key ) {
			$this->assertSame( 'high', RWF_CPT::get_meta( $result['item_id'], 'priority' ) );
		}
	}

	public function test_contact_support_payload_is_stored_on_the_item() {
		$result = RWF_Intake::create_item(
			$this->args(
				array(
					'title'            => 'Branding Marketing · Bugs: Contact form spinner',
					'category'         => 'bugs',
					'priority'         => 'medium',
					'site_name'        => "Branding\nMarketing",
					'from_name'        => "Branding Marketing\r\nBcc: evil@example.com",
					'reply_to'         => 'editor@client.example.com',
					'admin_email'      => 'admin@client.example.com',
					'maintenance_plan' => 'Standard Maintenance',
					'dedupe_key'       => 'portal:site:501:req:bugs-meta',
				)
			)
		);

		$this->assertTrue( $result['created'] );
		$id = $result['item_id'];
		$this->assertSame( 'editor@client.example.com', $GLOBALS['rwf_test_post_meta'][ $id ]['_rwf_reply_to'] );
		$this->assertSame( 'Branding Marketing Bcc: evil@example.com', RWF_CPT::get_meta( $id, 'from_name' ) );
		$this->assertSame( 'admin@client.example.com', RWF_CPT::get_meta( $id, 'admin_email' ) );
		$this->assertSame( 'Standard Maintenance', RWF_CPT::get_meta( $id, 'maintenance_plan' ) );
		$this->assertSame( 'Branding Marketing', RWF_CPT::get_meta( $id, 'site_name' ) );
		$this->assertArrayNotHasKey( '_rwf_support_type', $GLOBALS['rwf_test_post_meta'][ $id ] );
	}

	public function test_managed_site_group_shows_the_contact_fields() {
		$fields = RWF_CPT::get_field_groups()['support']['fields'];

		$this->assertSame( 'text', $fields['site_name']['type'] );
		$this->assertSame( 'text', $fields['maintenance_plan']['type'] );
		$this->assertSame( 'email', $fields['reply_to']['type'] );
		$this->assertSame( 'email', $fields['admin_email']['type'] );
		$this->assertSame( 'text', $fields['from_name']['type'] );
		$this->assertArrayHasKey( 'support_category', $fields );
	}

	public function test_notification_uses_site_name_and_reactwoo_address() {
		$GLOBALS['rwf_test_options']['admin_email']                   = 'flow@reactwoo.example';
		$GLOBALS['rwf_test_options']['rwf_intake_notification_email'] = 'inbox@reactwoo.example';

		$result = RWF_Intake::create_item(
			$this->args(
				array(
					'notify'           => true,
					'category'         => 'bugs',
					'title'            => 'Branding Marketing · Bugs: Contact form spinner',
					'site_name'        => 'Branding Marketing',
					'from_name'        => 'Branding Marketing',
					'reply_to'         => 'editor@client.example.com',
					'admin_email'      => 'admin@client.example.com',
					'maintenance_plan' => 'Standard Maintenance',
					'site_url'         => 'https://client.example.com',
					'dedupe_key'       => 'portal:site:501:req:mail-headers',
				)
			)
		);

		$this->assertTrue( $result['created'] );
		$this->assertCount( 1, $GLOBALS['rwf_test_mail'] );
		$mail = $GLOBALS['rwf_test_mail'][0];
		$this->assertSame( 'inbox@reactwoo.example', $mail[0] );
		$this->assertSame(
			array(
				'From: Branding Marketing <flow@reactwoo.example>',
				'Reply-To: editor@client.example.com',
			),
			$mail[3]
		);
		$this->assertStringNotContainsString( 'client.example.com', $mail[3][0] );
		$this->assertStringNotContainsString( 'admin@client.example.com', implode( "\n", $mail[3] ) );
	}

	public function test_notification_from_address_follows_the_existing_filter() {
		$GLOBALS['rwf_test_options']['admin_email']                   = 'wrong@client.example.com';
		$GLOBALS['rwf_test_options']['rwf_intake_notification_email'] = 'inbox@reactwoo.example';
		$GLOBALS['rwf_test_filters']['rwf_email_own_address']         = function () {
			return 'flow@reactwoo.example';
		};

		RWF_Intake::create_item(
			$this->args(
				array(
					'notify'     => true,
					'from_name'  => 'Branding Marketing',
					'reply_to'   => 'editor@client.example.com',
					'dedupe_key' => 'portal:site:501:req:mail-filter',
				)
			)
		);

		$this->assertSame( 'From: Branding Marketing <flow@reactwoo.example>', $GLOBALS['rwf_test_mail'][0][3][0] );
		unset( $GLOBALS['rwf_test_filters']['rwf_email_own_address'] );
	}

	public function test_notification_without_contact_fields_keeps_the_old_call() {
		$GLOBALS['rwf_test_options']['rwf_intake_notification_email'] = 'inbox@reactwoo.example';

		RWF_Intake::create_item(
			$this->args(
				array(
					'notify'     => true,
					'dedupe_key' => 'portal:site:501:req:mail-plain',
				)
			)
		);

		$this->assertCount( 1, $GLOBALS['rwf_test_mail'] );
		$this->assertSame( array(), $GLOBALS['rwf_test_mail'][0][3] );
	}

	public function test_notification_from_name_cannot_add_another_header() {
		$GLOBALS['rwf_test_options']['admin_email']                   = 'flow@reactwoo.example';
		$GLOBALS['rwf_test_options']['rwf_intake_notification_email'] = 'inbox@reactwoo.example';

		RWF_Intake::create_item(
			$this->args(
				array(
					'notify'     => true,
					'from_name'  => "Branding Marketing\r\nBcc: evil@example.com",
					'reply_to'   => 'editor@client.example.com',
					'dedupe_key' => 'portal:site:501:req:mail-inject',
				)
			)
		);

		$headers = $GLOBALS['rwf_test_mail'][0][3];
		$this->assertCount( 2, $headers );
		$this->assertSame( 'From: "Branding Marketing Bcc: evil@example.com" <flow@reactwoo.example>', $headers[0] );
		$this->assertStringNotContainsString( "\n", $headers[0] );
		$this->assertSame( 'Reply-To: editor@client.example.com', $headers[1] );
	}

	public function test_notification_reply_to_without_from_name_sets_only_reply_to() {
		$GLOBALS['rwf_test_options']['admin_email']                   = 'flow@reactwoo.example';
		$GLOBALS['rwf_test_options']['rwf_intake_notification_email'] = 'inbox@reactwoo.example';

		RWF_Intake::create_item(
			$this->args(
				array(
					'notify'     => true,
					'reply_to'   => 'editor@client.example.com',
					'dedupe_key' => 'portal:site:501:req:mail-reply-only',
				)
			)
		);

		$this->assertSame( array( 'Reply-To: editor@client.example.com' ), $GLOBALS['rwf_test_mail'][0][3] );
	}

	public function test_support_statuses_flow() {
		$this->assertArrayHasKey( 'in_progress', RWF_CPT::get_available_status_transitions( 'needs_triage' ) );
		$this->assertArrayHasKey( 'resolved', RWF_CPT::get_available_status_transitions( 'in_progress' ) );
		$this->assertSame( array( 'closed', 'needs_triage' ), array_keys( RWF_CPT::get_available_status_transitions( 'resolved' ) ) );
	}
}

if ( ! class_exists( 'RWF_Admin' ) ) {
	/**
	 * Page constant the intake notification uses for its admin link.
	 */
	class RWF_Admin {
		const PAGE_ITEM = 'rwf-item';
	}
}
