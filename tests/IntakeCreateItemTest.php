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

	public function test_support_statuses_flow() {
		$this->assertArrayHasKey( 'in_progress', RWF_CPT::get_available_status_transitions( 'needs_triage' ) );
		$this->assertArrayHasKey( 'resolved', RWF_CPT::get_available_status_transitions( 'in_progress' ) );
		$this->assertSame( array( 'closed', 'needs_triage' ), array_keys( RWF_CPT::get_available_status_transitions( 'resolved' ) ) );
	}
}
