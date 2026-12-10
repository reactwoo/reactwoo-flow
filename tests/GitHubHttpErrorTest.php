<?php
/**
 * GitHub upstream failures must not become HTTP 500, and must not reveal the token.
 *
 * @package ReactWoo_Flow
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers RWF_Integration_GitHub
 * @covers RWF_Integration_Http
 */
class GitHubHttpErrorTest extends TestCase {
	const TOKEN = 'ghp_SUPER_SECRET_TOKEN_VALUE';

	const REJECTED = 'GitHub rejected the saved token. Check it has not expired and has access to the mapped repositories.';

	protected function setUp(): void {
		$GLOBALS['rwf_test_options']       = array();
		$GLOBALS['rwf_test_posts']         = array();
		$GLOBALS['rwf_test_post_meta']     = array();
		$GLOBALS['rwf_test_http_requests'] = array();
		$GLOBALS['rwf_test_http_handler']  = null;
	}

	protected function tearDown(): void {
		$GLOBALS['rwf_test_http_handler'] = null;
	}

	public function test_repository_endpoint_maps_github_401_to_unauthorized() {
		$this->configure_github();
		$this->respond( 401, array(
			'message' => 'Bad credentials ' . self::TOKEN,
			'token'   => self::TOKEN,
		) );

		$result = RWF_REST::list_github_repositories();

		$this->assertSame( 'rwf_github_unauthorized', $result->get_error_code() );
		$this->assertSame( self::REJECTED, $result->get_error_message() );
		$this->assertSame( RWF_Integration_GitHub::rejected_token_message(), $result->get_error_message() );
		$this->assertSame( 401, $this->rest_status( $result ) );
		$this->assertNotSame( 500, $this->rest_status( $result ) );
		$this->assert_secret_hidden( $result );
	}

	public function test_repository_endpoint_maps_non_json_401_without_echoing_body() {
		$this->configure_github();
		$this->respond_raw( 401, 'upstream blew up ' . self::TOKEN );

		$result = RWF_Integration_GitHub::list_accessible_repositories();

		$this->assertSame( 'rwf_github_unauthorized', $result->get_error_code() );
		$this->assertSame( self::REJECTED, $result->get_error_message() );
		$this->assertSame( 401, $this->rest_status( $result ) );
		$this->assert_secret_hidden( $result );
	}

	public function test_repository_endpoint_maps_github_403_to_unauthorized() {
		$this->configure_github();
		$this->respond( 403, array( 'message' => 'Resource not accessible by integration' ) );

		$result = RWF_Integration_GitHub::list_accessible_repositories();

		$this->assertSame( 'rwf_github_unauthorized', $result->get_error_code() );
		$this->assertSame( self::REJECTED, $result->get_error_message() );
		$this->assertSame( 403, $this->rest_status( $result ) );
		$this->assertNotSame( 500, $this->rest_status( $result ) );
		$this->assert_secret_hidden( $result );
	}

	public function test_repository_endpoint_maps_network_error_to_502() {
		$this->configure_github();
		$GLOBALS['rwf_test_http_handler'] = function () {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect. ' . GitHubHttpErrorTest::TOKEN );
		};

		$result = RWF_Integration_GitHub::list_accessible_repositories();

		$this->assertSame( 'http_request_failed', $result->get_error_code() );
		$this->assertSame( 502, $this->rest_status( $result ) );
		$this->assertNotSame( 500, $this->rest_status( $result ) );
		$this->assertSame( 'GitHub could not be reached. Try again in a moment.', $result->get_error_message() );
		$this->assert_secret_hidden( $result );
	}

	public function test_repository_endpoint_maps_timeout_to_504() {
		$this->configure_github();
		$GLOBALS['rwf_test_http_handler'] = function () {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30000 milliseconds ' . GitHubHttpErrorTest::TOKEN );
		};

		$result = RWF_Integration_GitHub::list_accessible_repositories();

		$this->assertSame( 'http_request_failed', $result->get_error_code() );
		$this->assertSame( 504, $this->rest_status( $result ) );
		$this->assertNotSame( 500, $this->rest_status( $result ) );
		$this->assertSame( 'GitHub did not respond in time. Try again in a moment.', $result->get_error_message() );
		$this->assert_secret_hidden( $result );
	}

	public function test_connection_test_shows_rejected_token_message() {
		$this->configure_github();
		$this->respond( 401, array( 'message' => 'Bad credentials ' . self::TOKEN ) );

		$results = RWF_Integrations::test_connections();

		$this->assertArrayHasKey( 'github', $results );
		$this->assertFalse( $results['github']['ok'] );
		$this->assertSame( self::REJECTED, $results['github']['message'] );
		$this->assertStringNotContainsString( self::TOKEN, (string) wp_json_encode( $results ) );
		$this->assertStringNotContainsString( 'whsec_should_not_leak', (string) wp_json_encode( $results ) );
	}

	public function test_sync_surfaces_unauthorized_instead_of_missing_pull() {
		$this->configure_github();
		$this->item_with_pull_url();
		$this->respond( 401, array( 'message' => 'Bad credentials ' . self::TOKEN ) );

		$result = RWF_Integration_GitHub::sync_pull_request( 42 );

		$this->assertSame( 'rwf_github_unauthorized', $result->get_error_code() );
		$this->assertSame( self::REJECTED, $result->get_error_message() );
		$this->assertSame( 401, $this->rest_status( $result ) );
		$this->assertNotSame( 'rwf_github_pr_not_found', $result->get_error_code() );
		$this->assert_secret_hidden( $result );
	}

	public function test_sync_by_branch_surfaces_unauthorized() {
		$this->configure_github();
		$this->item_with_branch();
		$this->respond( 401, array( 'message' => 'Bad credentials' ) );

		$result = RWF_Integration_GitHub::sync_pull_request( 42 );

		$this->assertSame( 'rwf_github_unauthorized', $result->get_error_code() );
		$this->assertSame( 401, $this->rest_status( $result ) );
	}

	public function test_sync_keeps_not_found_for_github_404() {
		$this->configure_github();
		$this->item_with_pull_url();
		$this->respond( 404, array( 'message' => 'Not Found' ) );

		$result = RWF_Integration_GitHub::sync_pull_request( 42 );

		$this->assertSame( 'rwf_github_pr_not_found', $result->get_error_code() );
	}

	public function test_sync_success_still_stores_pull_metadata() {
		$this->configure_github();
		$this->item_with_pull_url();
		$GLOBALS['rwf_test_http_handler'] = function ( $url ) {
			if ( false !== strpos( (string) $url, '/commits/' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'state' => 'success' ) ),
				);
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'state'     => 'open',
						'html_url'  => 'https://github.com/reactwoo/reactwoo-flow/pull/9',
						'number'    => 9,
						'title'     => 'Fix status',
						'merged_at' => null,
						'head'      => array(
							'ref' => 'feature/token-status',
							'sha' => 'abc123',
						),
						'base'      => array(
							'repo' => array( 'full_name' => 'reactwoo/reactwoo-flow' ),
						),
					)
				),
			);
		};

		$result = RWF_Integration_GitHub::sync_pull_request( 42 );

		$this->assertIsArray( $result );
		$this->assertSame( 'open', $result['github_pr_state'] );
		$this->assertSame( 'success', $result['github_ci_status'] );
		$this->assertSame( 'https://github.com/reactwoo/reactwoo-flow/pull/9', $result['pr_url'] );
		$this->assertSame( 'feature/token-status', $result['github_branch'] );
	}

	public function test_ci_auth_failure_does_not_fail_a_synced_pull() {
		$this->configure_github();
		$this->item_with_pull_url();
		$GLOBALS['rwf_test_http_handler'] = function ( $url ) {
			if ( false !== strpos( (string) $url, '/commits/' ) ) {
				return array(
					'response' => array( 'code' => 401 ),
					'body'     => wp_json_encode( array( 'message' => 'Bad credentials ' . GitHubHttpErrorTest::TOKEN ) ),
				);
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'state'    => 'open',
						'html_url' => 'https://github.com/reactwoo/reactwoo-flow/pull/9',
						'number'   => 9,
						'title'    => 'Fix status',
						'head'     => array(
							'ref' => 'feature/token-status',
							'sha' => 'abc123',
						),
						'base'     => array(
							'repo' => array( 'full_name' => 'reactwoo/reactwoo-flow' ),
						),
					)
				),
			);
		};

		$result = RWF_Integration_GitHub::sync_pull_request( 42 );

		$this->assertIsArray( $result );
		$this->assertSame( 'open', $result['github_pr_state'] );
		$this->assertSame( '', $result['github_ci_status'] );
	}

	public function test_repository_list_success_is_unchanged() {
		$this->configure_github();
		$this->respond(
			200,
			array(
				array(
					'full_name' => 'reactwoo/reactwoo-flow',
					'name'      => 'reactwoo-flow',
					'private'   => false,
				),
			)
		);

		$result = RWF_Integration_GitHub::list_accessible_repositories();

		$this->assertIsArray( $result );
		$this->assertCount( 1, $result );
		$this->assertSame( 'reactwoo/reactwoo-flow', $result[0]['full_name'] );
		$this->assertSame( 'reactwoo-flow', $result[0]['name'] );
		$this->assertFalse( $result[0]['private'] );
		$this->assertStringNotContainsString( self::TOKEN, (string) $GLOBALS['rwf_test_http_requests'][0]['url'] );
	}

	public function test_request_json_maps_upstream_500_and_network_errors() {
		$this->respond( 500, array( 'message' => 'Internal Server Error ' . self::TOKEN ) );
		$upstream = RWF_Integration_Http::request_json( 'GET', 'https://api.github.com/user' );
		$this->assertSame( 'rwf_integration_http_error', $upstream->get_error_code() );
		$this->assertSame( 502, $this->rest_status( $upstream ) );
		$this->assertSame( 500, $upstream->get_error_data()['http_code'] );

		$GLOBALS['rwf_test_http_handler'] = function () {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		};
		$network = RWF_Integration_Http::request_json( 'GET', 'https://api.github.com/user' );
		$this->assertSame( 502, $this->rest_status( $network ) );

		$GLOBALS['rwf_test_http_handler'] = function () {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		$timeout = RWF_Integration_Http::request_json( 'GET', 'https://api.github.com/user' );
		$this->assertSame( 504, $this->rest_status( $timeout ) );

		$this->respond( 401, array( 'message' => 'Bad credentials' ) );
		$auth = RWF_Integration_Http::request_json( 'GET', 'https://api.github.com/user' );
		$this->assertSame( 401, $this->rest_status( $auth ) );

		$this->respond( 200, array( 'login' => 'reactwoo' ) );
		$ok = RWF_Integration_Http::request_json( 'GET', 'https://api.github.com/user' );
		$this->assertIsArray( $ok );
		$this->assertSame( 200, $ok['code'] );
		$this->assertSame( 'reactwoo', $ok['data']['login'] );
	}

	public function test_upstream_github_500_redacts_token_and_drops_body() {
		$this->configure_github();
		$this->respond( 500, array(
			'message' => 'exploded ' . self::TOKEN,
			'token'   => self::TOKEN,
		) );

		$result = RWF_Integration_GitHub::list_accessible_repositories();

		$this->assertSame( 502, $this->rest_status( $result ) );
		$this->assertSame( 'exploded [redacted]', $result->get_error_message() );
		$this->assert_secret_hidden( $result );
	}

	public function test_missing_token_is_400_not_500() {
		$result = RWF_Integration_GitHub::list_accessible_repositories();

		$this->assertSame( 'rwf_github_not_configured', $result->get_error_code() );
		$this->assertSame( 400, $this->rest_status( $result ) );
	}

	/**
	 * @param WP_Error $error Error returned to REST.
	 * @return int
	 */
	private function rest_status( $error ) {
		$this->assertInstanceOf( WP_Error::class, $error );
		$data = $error->get_error_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'status', $data );

		return (int) $data['status'];
	}

	/**
	 * @param WP_Error $error Error that might be shown or stored.
	 */
	private function assert_secret_hidden( $error ) {
		$message = $error->get_error_message();
		$encoded = (string) wp_json_encode( $error->get_error_data() );

		$this->assertStringNotContainsString( self::TOKEN, $message );
		$this->assertStringNotContainsString( 'SUPER_SECRET', $message );
		$this->assertStringNotContainsString( 'ghp_', $message );
		$this->assertStringNotContainsString( self::TOKEN, $encoded );
		$this->assertStringNotContainsString( 'SUPER_SECRET', $encoded );
		$this->assertStringNotContainsString( 'Bearer', $encoded );
		$this->assertStringNotContainsString( 'whsec_should_not_leak', $message . $encoded );
		$this->assertArrayNotHasKey( 'body', $error->get_error_data() );

		foreach ( $GLOBALS['rwf_test_http_requests'] as $request ) {
			$this->assertStringNotContainsString( self::TOKEN, (string) $request['url'] );
		}
	}

	private function configure_github() {
		$GLOBALS['rwf_test_options']['rwf_github_token']       = self::TOKEN;
		$GLOBALS['rwf_test_options']['rwf_github_product_map'] = array(
			'reactwoo_core' => array(
				'repository'     => 'reactwoo/reactwoo-flow',
				'webhook_secret' => 'whsec_should_not_leak',
			),
		);
	}

	/**
	 * @param int                  $code HTTP status.
	 * @param array<string, mixed> $body JSON body.
	 */
	private function respond( $code, $body ) {
		$this->respond_raw( $code, wp_json_encode( $body ) );
	}

	/**
	 * @param int    $code HTTP status.
	 * @param string $body Raw body.
	 */
	private function respond_raw( $code, $body ) {
		$GLOBALS['rwf_test_http_handler'] = function () use ( $code, $body ) {
			return array(
				'response' => array( 'code' => $code ),
				'body'     => $body,
			);
		};
	}

	private function item_with_pull_url() {
		$GLOBALS['rwf_test_posts'][42] = (object) array(
			'ID'         => 42,
			'post_type'  => RWF_CPT::POST_TYPE,
			'post_title' => 'Flow item',
		);
		$GLOBALS['rwf_test_post_meta'][42] = array(
			'_rwf_pr_url'  => 'https://github.com/reactwoo/reactwoo-flow/pull/9',
			'_rwf_product' => 'reactwoo_core',
		);
	}

	private function item_with_branch() {
		$GLOBALS['rwf_test_posts'][42] = (object) array(
			'ID'         => 42,
			'post_type'  => RWF_CPT::POST_TYPE,
			'post_title' => 'Flow item',
		);
		$GLOBALS['rwf_test_post_meta'][42] = array(
			'_rwf_github_branch' => 'feature/token-status',
			'_rwf_product'       => 'reactwoo_core',
		);
	}
}
