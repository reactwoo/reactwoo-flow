<?php
/**
 * Public [reactwoo_flow_intake] spam protection: per-IP rate limiting and
 * Cloudflare Turnstile for logged-out visitors only (RG-114).
 *
 * @package ReactWoo_Flow
 */

use PHPUnit\Framework\TestCase;

// Rendering and submission stubs (shared with IntakeFormUxTest when both load).
if ( ! function_exists( 'shortcode_atts' ) ) {
	function shortcode_atts( $pairs, $atts, $shortcode = '' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$atts = (array) $atts;
		$out  = array();
		foreach ( $pairs as $name => $default ) {
			$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
		}
		return $out;
	}
}
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle ) {} // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = null ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		echo esc_html( $text );
	}
}
if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $text, $domain = null ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		echo esc_attr( $text );
	}
}
if ( ! function_exists( 'selected' ) ) {
	function selected( $selected, $current = true, $echo = true ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$result = ( (string) $selected === (string) $current ) ? " selected='selected'" : '';
		if ( $echo ) {
			echo $result;
		}
		return $result;
	}
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$field = '<input type="hidden" name="' . $name . '" value="test-nonce-' . $action . '" />';
		if ( $echo ) {
			echo $field;
		}
		return $field;
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return 'https://reactwoo.example/wp-admin/' . $path;
	}
}
if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return true;
	}
}
if ( ! function_exists( 'remove_query_arg' ) ) {
	function remove_query_arg( $keys, $url ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return $url;
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return ! empty( $GLOBALS['rwf_test_logged_in'] );
	}
}
if ( ! class_exists( 'RWF_Uploads' ) ) {
	class RWF_Uploads {
		public static function handle_intake_uploads( $post_id ) {
			$GLOBALS['rwf_test_uploads_called'][] = $post_id;
		}
	}
}
if ( ! class_exists( 'RWF_Test_Redirect' ) ) {
	/**
	 * Thrown by the wp_redirect stub so handle_submission() stops like exit would.
	 */
	class RWF_Test_Redirect extends Exception {}
}
if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return 'test-nonce-' . $action === $nonce ? 1 : false;
	}
}
if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( $location, $status = 302 ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$GLOBALS['rwf_test_redirect'] = $location;
		throw new RWF_Test_Redirect( $location );
	}
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $in_footer = false ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$GLOBALS['rwf_test_enqueued_scripts'][ $handle ] = $src;
	}
}

/**
 * @covers RWF_Intake::handle_submission
 * @covers RWF_Intake::render_shortcode
 * @covers RWF_Intake::is_rate_limited
 * @covers RWF_Intake::should_require_turnstile
 * @covers RWF_Intake::verify_turnstile_response
 */
class IntakeSpamProtectionTest extends TestCase {
	const SITE_KEY   = '0x-test-site-key';
	const SECRET_KEY = '0x-test-secret-key';

	protected function setUp(): void {
		$GLOBALS['rwf_test_post_meta']         = array();
		$GLOBALS['rwf_test_posts']             = array();
		$GLOBALS['rwf_test_options']           = array();
		$GLOBALS['rwf_test_actions']           = array();
		$GLOBALS['rwf_test_mail']              = array();
		$GLOBALS['rwf_test_insert_fail']       = false;
		$GLOBALS['rwf_test_caps']              = array();
		$GLOBALS['rwf_test_filters']           = array();
		$GLOBALS['rwf_test_logged_in']         = false;
		$GLOBALS['rwf_test_redirect']          = '';
		$GLOBALS['rwf_test_transients']        = array();
		$GLOBALS['rwf_test_transient_ttls']    = array();
		$GLOBALS['rwf_test_http_requests']     = array();
		$GLOBALS['rwf_test_http_handler']      = null;
		$GLOBALS['rwf_test_enqueued_scripts']  = array();
		$_GET    = array();
		$_POST   = array();
		$_SERVER['HTTP_HOST']   = 'reactwoo.example';
		$_SERVER['REQUEST_URI'] = '/support/';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
	}

	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		$GLOBALS['rwf_test_filters']      = array();
		$GLOBALS['rwf_test_logged_in']    = false;
		$GLOBALS['rwf_test_http_handler'] = null;
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
	}

	private function configure_keys() {
		$GLOBALS['rwf_test_options']['rwf_turnstile_site_key']   = self::SITE_KEY;
		$GLOBALS['rwf_test_options']['rwf_turnstile_secret_key'] = self::SECRET_KEY;
	}

	private function login() {
		$GLOBALS['rwf_test_logged_in'] = true;
	}

	private function staff() {
		$this->login();
		$GLOBALS['rwf_test_caps']['edit_rwf_items'] = true;
	}

	private function siteverify( $result ) {
		$GLOBALS['rwf_test_http_handler'] = function ( $url, $args ) use ( $result ) {
			if ( $result instanceof WP_Error ) {
				return $result;
			}
			if ( is_array( $result ) && isset( $result['code'] ) ) {
				return array( 'response' => array( 'code' => $result['code'] ), 'body' => $result['body'] );
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => is_string( $result ) ? $result : json_encode( $result ) );
		};
	}

	private function submit( array $post ) {
		$_POST = array_merge(
			array(
				'_wpnonce'     => 'test-nonce-rwf_submit_intake',
				'rwf_redirect' => 'https://reactwoo.example/support/',
			),
			$post
		);
		try {
			RWF_Intake::handle_submission();
		} catch ( RWF_Test_Redirect $e ) {
			return $GLOBALS['rwf_test_redirect'];
		}
		$this->fail( 'handle_submission() did not redirect.' );
	}

	private function valid_post( array $overrides = array() ) {
		return array_merge(
			array(
				'rwf_title'          => 'Checkout button does nothing',
				'rwf_description'    => 'Clicking Place order spins forever.',
				'rwf_product'        => 'geocore_pro',
				'rwf_item_type'      => 'bug_report',
				'rwf_reporter'       => 'Jane',
				'rwf_customer_email' => 'jane@example.com',
			),
			$overrides
		);
	}

	private function items() {
		return count( $GLOBALS['rwf_test_posts'] );
	}

	private function render_error( $code ) {
		$_GET['rwf_intake_error'] = $code;
		return RWF_Intake::render_shortcode( array() );
	}

	/* ---------- Turnstile: logged-out visitors ---------- */

	public function test_logged_out_visitor_with_keys_sees_widget_and_script_above_submit() {
		$this->configure_keys();
		$html = RWF_Intake::render_shortcode( array() );

		$this->assertStringContainsString( '<div class="rwf-intake-turnstile cf-turnstile" data-sitekey="' . self::SITE_KEY . '"></div>', $html );
		$this->assertLessThan( strpos( $html, '<button type="submit"' ), strpos( $html, 'cf-turnstile' ) );
		$this->assertGreaterThan( strpos( $html, '</details>' ), strpos( $html, 'cf-turnstile' ) );
		$this->assertSame( 'https://challenges.cloudflare.com/turnstile/v0/api.js', $GLOBALS['rwf_test_enqueued_scripts']['rwf-cf-turnstile'] );
		$this->assertStringNotContainsString( self::SECRET_KEY, $html );
	}

	public function test_site_key_is_escaped_in_widget() {
		$GLOBALS['rwf_test_options']['rwf_turnstile_site_key']   = '"><script>alert(1)</script>';
		$GLOBALS['rwf_test_options']['rwf_turnstile_secret_key'] = self::SECRET_KEY;
		$html = RWF_Intake::render_shortcode( array() );
		$this->assertStringContainsString( 'cf-turnstile', $html );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
	}

	public function test_turnstile_script_tag_gets_async_defer_only_for_its_handle() {
		$tag = "<script src='https://challenges.cloudflare.com/turnstile/v0/api.js'></script>";
		$this->assertStringContainsString( '<script async defer src=', RWF_Intake::turnstile_script_tag( $tag, 'rwf-cf-turnstile' ) );
		$this->assertSame( $tag, RWF_Intake::turnstile_script_tag( $tag, 'other-script' ) );
		$already = "<script async defer src='x'></script>";
		$this->assertSame( $already, RWF_Intake::turnstile_script_tag( $already, 'rwf-cf-turnstile' ) );
	}

	public function test_logged_out_success_token_is_verified_and_creates_item() {
		$this->configure_keys();
		$this->siteverify( array( 'success' => true ) );

		$redirect = $this->submit( $this->valid_post( array( 'cf-turnstile-response' => 'good-token' ) ) );

		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$this->assertSame( 1, $this->items() );
		$this->assertCount( 1, $GLOBALS['rwf_test_http_requests'] );
		$req = $GLOBALS['rwf_test_http_requests'][0];
		$this->assertSame( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', $req['url'] );
		$this->assertSame( 'POST', $req['args']['method'] );
		$this->assertSame( 8, $req['args']['timeout'] );
		$this->assertSame( self::SECRET_KEY, $req['args']['body']['secret'] );
		$this->assertSame( 'good-token', $req['args']['body']['response'] );
		$this->assertSame( '203.0.113.10', $req['args']['body']['remoteip'] );
	}

	public function test_logged_out_missing_token_is_rejected_without_calling_cloudflare() {
		$this->configure_keys();
		$this->siteverify( array( 'success' => true ) );

		$redirect = $this->submit( $this->valid_post() );

		$this->assertStringContainsString( 'rwf_intake_error=turnstile', $redirect );
		$this->assertSame( 0, $this->items() );
		$this->assertCount( 0, $GLOBALS['rwf_test_http_requests'] );
	}

	public function turnstile_failure_provider() {
		return array(
			'success false'   => array( array( 'success' => false, 'error-codes' => array( 'invalid-input-response' ) ) ),
			'http 500'        => array( array( 'code' => 500, 'body' => '{"success":true}' ) ),
			'malformed json'  => array( 'not json' ),
			'json not object' => array( '"success"' ),
			'wp error'        => array( new WP_Error( 'http_request_failed', 'timeout' ) ),
		);
	}

	/**
	 * @dataProvider turnstile_failure_provider
	 */
	public function test_logged_out_failed_verification_returns_turnstile_error_and_creates_nothing( $result ) {
		$this->configure_keys();
		$this->siteverify( $result );

		$redirect = $this->submit( $this->valid_post( array( 'cf-turnstile-response' => 'bad-token' ) ) );

		$this->assertStringContainsString( 'rwf_intake_error=turnstile', $redirect );
		$this->assertSame( 0, $this->items() );
	}

	public function test_verify_filter_can_override_result() {
		$this->configure_keys();
		$this->siteverify( array( 'success' => false ) );
		$GLOBALS['rwf_test_filters']['rwf_intake_verify_turnstile'] = function () { return true; };

		$redirect = $this->submit( $this->valid_post( array( 'cf-turnstile-response' => 'tok' ) ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
	}

	public function test_turnstile_error_message_is_friendly() {
		$html = $this->render_error( 'turnstile' );
		$this->assertStringContainsString( 'We could not verify that you are human.', $html );
		$this->assertStringContainsString( 'rwf-intake-notice-error', $html );
	}

	/* ---------- Turnstile: logged-in visitors ---------- */

	public function test_logged_in_customer_does_not_see_widget_and_submits_without_token() {
		$this->configure_keys();
		$this->login();
		$this->siteverify( array( 'success' => false ) );

		$html = RWF_Intake::render_shortcode( array() );
		$this->assertStringNotContainsString( 'cf-turnstile', $html );
		$this->assertArrayNotHasKey( 'rwf-cf-turnstile', $GLOBALS['rwf_test_enqueued_scripts'] );

		$redirect = $this->submit( $this->valid_post() );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$this->assertSame( 1, $this->items() );
		$this->assertCount( 0, $GLOBALS['rwf_test_http_requests'] );
	}

	public function test_logged_in_staff_does_not_see_widget_and_submits_without_token() {
		$this->configure_keys();
		$this->staff();

		$this->assertStringNotContainsString( 'cf-turnstile', RWF_Intake::render_shortcode( array() ) );
		$redirect = $this->submit( $this->valid_post( array( 'rwf_product' => 'internal_infrastructure', 'rwf_item_type' => 'release_task' ) ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$this->assertCount( 0, $GLOBALS['rwf_test_http_requests'] );
	}

	/* ---------- Turnstile: unconfigured / bypass ---------- */

	public function test_unconfigured_keys_fail_open_but_nonce_honeypot_and_rate_limit_still_enforce() {
		$html = RWF_Intake::render_shortcode( array() );
		$this->assertStringNotContainsString( 'cf-turnstile', $html );
		$this->assertArrayNotHasKey( 'rwf-cf-turnstile', $GLOBALS['rwf_test_enqueued_scripts'] );

		$redirect = $this->submit( $this->valid_post() );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );

		$redirect = $this->submit( $this->valid_post( array( '_wpnonce' => 'bad' ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=nonce', $redirect );

		$redirect = $this->submit( $this->valid_post( array( 'rwf_company_website' => 'http://spam.example' ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=spam', $redirect );

		// One success so far; four more reach the limit of 5, the next is blocked.
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
		}
		$this->assertStringContainsString( 'rwf_intake_error=rate_limit', $this->submit( $this->valid_post() ) );
		$this->assertSame( 5, $this->items() );
	}

	public function test_only_site_key_configured_fails_open() {
		$GLOBALS['rwf_test_options']['rwf_turnstile_site_key'] = self::SITE_KEY;
		$this->assertStringNotContainsString( 'cf-turnstile', RWF_Intake::render_shortcode( array() ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
	}

	public function test_only_secret_key_configured_fails_open() {
		$GLOBALS['rwf_test_options']['rwf_turnstile_secret_key'] = self::SECRET_KEY;
		$this->assertFalse( RWF_Intake::should_require_turnstile() );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
	}

	public function test_whitespace_only_option_keys_count_as_unconfigured() {
		$GLOBALS['rwf_test_options']['rwf_turnstile_site_key']   = '   ';
		$GLOBALS['rwf_test_options']['rwf_turnstile_secret_key'] = '  ';
		$this->assertFalse( RWF_Intake::should_require_turnstile() );
	}

	public function test_require_turnstile_filter_skips_turnstile() {
		$this->configure_keys();
		$GLOBALS['rwf_test_filters']['rwf_intake_require_turnstile'] = function () { return false; };

		$this->assertStringNotContainsString( 'cf-turnstile', RWF_Intake::render_shortcode( array() ) );
		$redirect = $this->submit( $this->valid_post() );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$this->assertCount( 0, $GLOBALS['rwf_test_http_requests'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_bypass_constant_skips_turnstile_and_rate_limit() {
		define( 'REACTWOO_FLOW_BYPASS_BOT_CHECK', true );
		$this->configure_keys();

		$this->assertStringNotContainsString( 'cf-turnstile', RWF_Intake::render_shortcode( array() ) );
		for ( $i = 0; $i < 7; $i++ ) {
			$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
		}
		$this->assertSame( 7, $this->items() );
		$this->assertCount( 0, $GLOBALS['rwf_test_http_requests'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constants_take_precedence_over_options_when_non_empty() {
		define( 'RWF_TURNSTILE_SITE_KEY', 'const-site' );
		define( 'RWF_TURNSTILE_SECRET_KEY', 'const-secret' );
		$this->configure_keys();
		$this->siteverify( array( 'success' => true ) );

		$this->assertSame( 'const-site', RWF_Intake::get_turnstile_site_key() );
		$this->assertSame( 'const-secret', RWF_Intake::get_turnstile_secret_key() );
		$this->assertStringContainsString( 'data-sitekey="const-site"', RWF_Intake::render_shortcode( array() ) );

		$this->submit( $this->valid_post( array( 'cf-turnstile-response' => 'tok' ) ) );
		$this->assertSame( 'const-secret', $GLOBALS['rwf_test_http_requests'][0]['args']['body']['secret'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_empty_constants_fall_back_to_trimmed_options() {
		define( 'RWF_TURNSTILE_SITE_KEY', '' );
		define( 'RWF_TURNSTILE_SECRET_KEY', ' ' );
		$GLOBALS['rwf_test_options']['rwf_turnstile_site_key']   = '  ' . self::SITE_KEY . ' ';
		$GLOBALS['rwf_test_options']['rwf_turnstile_secret_key'] = self::SECRET_KEY . '  ';

		$this->assertSame( self::SITE_KEY, RWF_Intake::get_turnstile_site_key() );
		$this->assertSame( self::SECRET_KEY, RWF_Intake::get_turnstile_secret_key() );
		$this->assertTrue( RWF_Intake::should_require_turnstile() );
	}

	/* ---------- Existing nonce + honeypot with Turnstile configured ---------- */

	public function test_nonce_and_honeypot_still_enforced_before_turnstile() {
		$this->configure_keys();
		$this->siteverify( array( 'success' => true ) );

		$redirect = $this->submit( $this->valid_post( array( '_wpnonce' => 'bad', 'cf-turnstile-response' => 'tok' ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=nonce', $redirect );

		$redirect = $this->submit( $this->valid_post( array( 'rwf_company_website' => 'x', 'cf-turnstile-response' => 'tok' ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=spam', $redirect );

		$this->assertSame( 0, $this->items() );
		$this->assertCount( 0, $GLOBALS['rwf_test_http_requests'] );
		$html = RWF_Intake::render_shortcode( array() );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'name="rwf_company_website"', $html );
	}

	/* ---------- Rate limiting ---------- */

	public function test_rate_limit_allows_five_and_blocks_sixth_for_same_ip() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ), "submission $i" );
		}
		$before   = $this->items();
		$redirect = $this->submit( $this->valid_post() );

		$this->assertSame( 5, $before );
		$this->assertStringContainsString( 'rwf_intake_error=rate_limit', $redirect );
		$this->assertSame( 5, $this->items() );
	}

	public function test_rate_limit_is_per_ip_and_does_not_store_raw_ip() {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->submit( $this->valid_post() );
		}
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );

		$this->assertNotEmpty( $GLOBALS['rwf_test_transients'] );
		foreach ( array_keys( $GLOBALS['rwf_test_transients'] ) as $key ) {
			$this->assertStringStartsWith( 'rwf_intake_rl_', $key );
			$this->assertStringNotContainsString( '203.0.113.10', $key );
			$this->assertStringNotContainsString( '198.51.100.7', $key );
			$this->assertLessThanOrEqual( 600, $GLOBALS['rwf_test_transient_ttls'][ $key ] );
		}
	}

	public function test_cloudflare_connecting_ip_is_preferred_when_valid() {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.55';
		$this->assertSame( '192.0.2.55', RWF_Intake::get_client_ip() );

		$_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
		$this->assertSame( '203.0.113.10', RWF_Intake::get_client_ip() );

		$_SERVER['HTTP_CF_CONNECTING_IP'] = '2001:db8::1';
		$this->assertSame( '2001:db8::1', RWF_Intake::get_client_ip() );
	}

	public function test_client_ip_filter_is_applied() {
		$GLOBALS['rwf_test_filters']['rwf_intake_client_ip'] = function () { return '198.51.100.99'; };
		$this->assertSame( '198.51.100.99', RWF_Intake::get_client_ip() );
	}

	public function test_rate_limit_counts_cloudflare_ip_not_proxy_ip() {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.1';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->submit( $this->valid_post() );
		}
		// Same proxy REMOTE_ADDR, different visitor behind Cloudflare.
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.2';
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.1';
		$this->assertStringContainsString( 'rwf_intake_error=rate_limit', $this->submit( $this->valid_post() ) );
	}

	public function test_staff_bypass_rate_limit() {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->submit( $this->valid_post() );
		}
		$this->staff();
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
		}
	}

	public function test_logged_in_customer_is_still_rate_limited() {
		$this->login();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->submit( $this->valid_post() );
		}
		$this->assertStringContainsString( 'rwf_intake_error=rate_limit', $this->submit( $this->valid_post() ) );
	}

	public function test_bypass_rate_limit_filter() {
		$GLOBALS['rwf_test_filters']['rwf_intake_bypass_rate_limit'] = function () { return true; };
		for ( $i = 0; $i < 7; $i++ ) {
			$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
		}
	}

	public function test_rate_limit_max_and_window_filters() {
		$GLOBALS['rwf_test_filters']['rwf_intake_rate_limit_max']    = function () { return 2; };
		$GLOBALS['rwf_test_filters']['rwf_intake_rate_limit_window'] = function () { return 120; };

		$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $this->submit( $this->valid_post() ) );
		$this->assertStringContainsString( 'rwf_intake_error=rate_limit', $this->submit( $this->valid_post() ) );
		foreach ( $GLOBALS['rwf_test_transient_ttls'] as $ttl ) {
			$this->assertLessThanOrEqual( 120, $ttl );
		}
	}

	public function test_failed_turnstile_attempts_count_toward_rate_limit() {
		$this->configure_keys();
		$this->siteverify( array( 'success' => false ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertStringContainsString( 'rwf_intake_error=turnstile', $this->submit( $this->valid_post( array( 'cf-turnstile-response' => 'bad' ) ) ) );
		}
		$this->assertStringContainsString( 'rwf_intake_error=rate_limit', $this->submit( $this->valid_post( array( 'cf-turnstile-response' => 'bad' ) ) ) );
		$this->assertSame( 0, $this->items() );
	}

	public function test_rate_limit_error_message_is_friendly_and_other_errors_keep_generic_message() {
		$this->assertStringContainsString( 'Too many requests have been sent from your connection.', $this->render_error( 'rate_limit' ) );
		$this->assertStringContainsString( 'Your request could not be submitted. Please check the form and try again.', $this->render_error( 'nonce' ) );
	}

	/* ---------- create_item() unaffected ---------- */

	public function test_create_item_unaffected_by_turnstile_and_rate_limit() {
		$this->configure_keys();
		$this->siteverify( array( 'success' => false ) );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->submit( $this->valid_post() );
		}
		$this->assertStringContainsString( 'rwf_intake_error=rate_limit', $this->submit( $this->valid_post() ) );

		foreach ( array( 'customer_portal', 'support_email', 'managed_site' ) as $source ) {
			for ( $i = 0; $i < 4; $i++ ) {
				$result = RWF_Intake::create_item(
					array(
						'title'          => 'Portal request ' . $source . $i,
						'description'    => 'Created by trusted server-side code.',
						'source'         => $source,
						'category'       => 'question',
						'customer_email' => 'jane@example.com',
						'notify'         => false,
					)
				);
				$this->assertIsArray( $result, $source . ': ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
				$this->assertTrue( $result['created'] );
			}
		}
		$this->assertCount( 0, $GLOBALS['rwf_test_http_requests'] );
	}
}
