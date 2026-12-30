<?php
/**
 * Front-end [reactwoo_flow_intake] UX: collapsible optional details,
 * internal-only options hidden from non-staff, logged-in name/email prefill (RG-113).
 *
 * @package ReactWoo_Flow
 */

use PHPUnit\Framework\TestCase;

// Rendering stubs not needed by the existing unit tests.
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

/**
 * Thrown by the wp_redirect stub so handle_submission() stops like exit would.
 */
class RWF_Test_Redirect extends Exception {}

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

/**
 * @covers RWF_Intake::render_shortcode
 * @covers RWF_Intake::handle_submission
 */
class IntakeFormUxTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['rwf_test_post_meta']   = array();
		$GLOBALS['rwf_test_posts']       = array();
		$GLOBALS['rwf_test_options']     = array();
		$GLOBALS['rwf_test_actions']     = array();
		$GLOBALS['rwf_test_mail']        = array();
		$GLOBALS['rwf_test_insert_fail'] = false;
		$GLOBALS['rwf_test_caps']        = array();
		$GLOBALS['rwf_test_filters']     = array();
		$GLOBALS['rwf_test_logged_in']   = false;
		$GLOBALS['rwf_test_redirect']    = '';
		$_GET    = array();
		$_POST   = array();
		$_SERVER['HTTP_HOST']   = 'reactwoo.example';
		$_SERVER['REQUEST_URI'] = '/support/';
	}

	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		$GLOBALS['rwf_test_filters']   = array();
		$GLOBALS['rwf_test_logged_in'] = false;
	}

	private function render( $atts = array() ) {
		return RWF_Intake::render_shortcode( $atts );
	}

	private function login( $name = 'Jane Customer', $email = 'jane@example.com' ) {
		$GLOBALS['rwf_test_logged_in'] = true;
		$user = new WP_User();
		$user->display_name = $name;
		$user->user_email   = $email;
		$GLOBALS['rwf_test_current_user'] = $user;
	}

	private function staff() {
		$GLOBALS['rwf_test_caps']['edit_rwf_items'] = true;
	}

	private function input_value( $html, $name ) {
		$this->assertSame( 1, preg_match( '/<input[^>]*name="' . preg_quote( $name, '/' ) . '"[^>]*>/', $html, $m ), "input $name missing" );
		if ( preg_match( '/\svalue="([^"]*)"/', $m[0], $v ) ) {
			return html_entity_decode( $v[1], ENT_QUOTES, 'UTF-8' );
		}
		return null;
	}

	private function option_values( $html, $select_name ) {
		$this->assertSame( 1, preg_match( '/<select name="' . preg_quote( $select_name, '/' ) . '"[^>]*>(.*?)<\/select>/s', $html, $m ) );
		preg_match_all( '/<option value="([^"]*)"/', $m[1], $opts );
		return $opts[1];
	}

	private function details_inner( $html ) {
		$this->assertSame( 1, preg_match( '/<details\b[^>]*>(.*)<\/details>/s', $html, $m ), 'details panel missing' );
		return $m[1];
	}

	private function outside_details( $html ) {
		return preg_replace( '/<details\b[^>]*>.*<\/details>/s', '', $html );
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

	/* ---------- 1. Progressive disclosure ---------- */

	public function test_optional_fields_are_inside_collapsed_details_panel() {
		$html  = $this->render();
		$inner = $this->details_inner( $html );

		$this->assertStringContainsString( '<summary>Add technical details &amp; attachments (optional)</summary>', $inner );
		$this->assertDoesNotMatchRegularExpression( '/<details\b[^>]*\sopen/', $html );

		$optional = array(
			'rwf_plugin_version', 'rwf_site_url', 'rwf_wordpress_version', 'rwf_woocommerce_version',
			'rwf_php_version', 'rwf_theme', 'rwf_browser', 'rwf_device', 'rwf_error_message',
			'rwf_steps_to_reproduce', 'rwf_expected_behaviour', 'rwf_actual_behaviour',
			'rwf_screenshots', 'rwf_screenshot_files[]', 'rwf_log_files', 'rwf_log_file_uploads[]',
		);
		foreach ( $optional as $name ) {
			$this->assertStringContainsString( 'name="' . $name . '"', $inner, "$name should be inside <details>" );
		}
		$this->assertSame( 14, count( array_diff( $optional, array( 'rwf_screenshot_files[]', 'rwf_log_file_uploads[]' ) ) ) );
	}

	public function test_six_core_fields_stay_outside_details() {
		$outside = $this->outside_details( $this->render() );
		foreach ( array( 'rwf_product', 'rwf_item_type', 'rwf_reporter', 'rwf_customer_email', 'rwf_title', 'rwf_description' ) as $name ) {
			$this->assertStringContainsString( 'name="' . $name . '"', $outside, "$name should stay visible" );
		}
		$this->assertStringContainsString( 'type="submit"', $outside );
	}

	public function test_form_submission_contract_is_unchanged() {
		$html = $this->render();
		$this->assertStringContainsString( 'action="https://reactwoo.example/wp-admin/admin-post.php"', $html );
		$this->assertStringContainsString( 'enctype="multipart/form-data"', $html );
		$this->assertStringContainsString( 'name="_wpnonce" value="test-nonce-rwf_submit_intake"', $html );
		$this->assertStringContainsString( 'name="action" value="rwf_submit_intake"', $html );
		$this->assertStringContainsString( 'name="rwf_redirect"', $html );
		$this->assertStringContainsString( 'name="rwf_company_website"', $html );
		$this->assertSame( 1, substr_count( $html, '<form ' ) );
		$this->assertSame( 1, preg_match( '/<select name="rwf_product" required>/', $html ) );
		$this->assertSame( 1, preg_match( '/<select name="rwf_item_type" required>/', $html ) );
	}

	public function test_details_open_after_submission_error() {
		$_GET['rwf_intake_error'] = 'required';
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<details\b[^>]*\sopen/', $html );
		$this->assertStringContainsString( 'rwf-intake-notice-error', $html );
	}

	public function test_details_open_when_optional_field_posted_back() {
		$_POST['rwf_steps_to_reproduce'] = 'Open checkout';
		$this->assertMatchesRegularExpression( '/<details\b[^>]*\sopen/', $this->render() );
	}

	public function test_closed_panel_fields_are_still_saved_on_submit() {
		$redirect = $this->submit(
			$this->valid_post(
				array(
					'rwf_plugin_version'     => '1.2.3',
					'rwf_steps_to_reproduce' => 'Open checkout and click Place order',
					'rwf_log_files'          => 'PHP Fatal error',
				)
			)
		);
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$id = max( array_keys( $GLOBALS['rwf_test_posts'] ) );
		$this->assertSame( '1.2.3', RWF_CPT::get_meta( $id, 'plugin_version' ) );
		$this->assertSame( 'Open checkout and click Place order', RWF_CPT::get_meta( $id, 'steps_to_reproduce' ) );
		$this->assertSame( 'PHP Fatal error', RWF_CPT::get_meta( $id, 'log_files' ) );
		$this->assertSame( 'website_form', RWF_CPT::get_meta( $id, 'source' ) );
	}

	/* ---------- 2. Internal options ---------- */

	public function test_logged_out_visitor_does_not_see_internal_options() {
		$html = $this->render();
		$this->assertNotContains( 'internal_infrastructure', $this->option_values( $html, 'rwf_product' ) );
		$types = $this->option_values( $html, 'rwf_item_type' );
		foreach ( array( 'release_task', 'technical_debt', 'research_spike' ) as $internal ) {
			$this->assertNotContains( $internal, $types );
		}
		$this->assertStringNotContainsString( 'Internal Infrastructure', $html );
		$this->assertStringNotContainsString( 'Release Task', $html );
		$this->assertStringNotContainsString( 'Technical Debt', $html );
		$this->assertStringNotContainsString( 'Research Spike', $html );
	}

	public function test_logged_in_customer_does_not_see_internal_options() {
		$this->login();
		$html = $this->render();
		$this->assertNotContains( 'internal_infrastructure', $this->option_values( $html, 'rwf_product' ) );
		$this->assertNotContains( 'release_task', $this->option_values( $html, 'rwf_item_type' ) );
	}

	public function test_customer_facing_options_are_kept_for_public_visitors() {
		$html = $this->render();
		$products = $this->option_values( $html, 'rwf_product' );
		foreach ( array_diff( array_keys( RWF_CPT::get_products() ), array( 'internal_infrastructure' ) ) as $key ) {
			$this->assertContains( $key, $products );
		}
		$types = $this->option_values( $html, 'rwf_item_type' );
		foreach ( array_diff( array_keys( RWF_CPT::get_item_types() ), array( 'release_task', 'technical_debt', 'research_spike' ) ) as $key ) {
			$this->assertContains( $key, $types );
		}
		$this->assertContains( 'support_ticket', $types );
		$this->assertContains( 'security_issue', $types );
	}

	public function test_flow_staff_still_see_internal_options() {
		$this->staff();
		$html = $this->render();
		$this->assertContains( 'internal_infrastructure', $this->option_values( $html, 'rwf_product' ) );
		$types = $this->option_values( $html, 'rwf_item_type' );
		foreach ( array( 'release_task', 'technical_debt', 'research_spike' ) as $internal ) {
			$this->assertContains( $internal, $types );
		}
	}

	public function test_manage_rwf_capability_counts_as_staff() {
		$GLOBALS['rwf_test_caps']['manage_rwf'] = true;
		$this->assertTrue( RWF_Intake::current_user_can_use_internal_options() );
		$this->assertContains( 'internal_infrastructure', $this->option_values( $this->render(), 'rwf_product' ) );
	}

	public function test_non_staff_cannot_submit_internal_product() {
		$before   = count( $GLOBALS['rwf_test_posts'] );
		$redirect = $this->submit( $this->valid_post( array( 'rwf_product' => 'internal_infrastructure' ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=internal_option', $redirect );
		$this->assertCount( $before, $GLOBALS['rwf_test_posts'] );
	}

	/**
	 * @dataProvider internal_item_types
	 */
	public function test_non_staff_cannot_submit_internal_item_type( $type ) {
		$before   = count( $GLOBALS['rwf_test_posts'] );
		$redirect = $this->submit( $this->valid_post( array( 'rwf_item_type' => $type ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=internal_option', $redirect );
		$this->assertCount( $before, $GLOBALS['rwf_test_posts'] );
	}

	public function internal_item_types() {
		return array(
			'release task'   => array( 'release_task' ),
			'technical debt' => array( 'technical_debt' ),
			'research spike' => array( 'research_spike' ),
		);
	}

	public function test_staff_can_submit_internal_options_from_form() {
		$this->staff();
		$redirect = $this->submit( $this->valid_post( array( 'rwf_product' => 'internal_infrastructure', 'rwf_item_type' => 'release_task' ) ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$id = max( array_keys( $GLOBALS['rwf_test_posts'] ) );
		$this->assertSame( 'internal_infrastructure', RWF_CPT::get_meta( $id, 'product' ) );
		$this->assertSame( 'release_task', RWF_CPT::get_meta( $id, 'item_type' ) );
	}

	public function test_non_staff_public_submission_still_succeeds() {
		$redirect = $this->submit( $this->valid_post() );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$id = max( array_keys( $GLOBALS['rwf_test_posts'] ) );
		$this->assertSame( 'bug_report', RWF_CPT::get_meta( $id, 'item_type' ) );
		$this->assertSame( 'Jane', RWF_CPT::get_meta( $id, 'reporter' ) );
	}

	public function test_invalid_nonce_still_rejected() {
		$redirect = $this->submit( $this->valid_post( array( '_wpnonce' => 'bad' ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=nonce', $redirect );
	}

	public function test_create_item_api_still_accepts_internal_options_for_trusted_callers() {
		$result = RWF_Intake::create_item(
			array(
				'title'       => 'Rotate staging credentials',
				'description' => 'Internal maintenance task.',
				'source'      => 'developer_note',
				'product'     => 'internal_infrastructure',
				'item_type'   => 'technical_debt',
				'notify'      => false,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 'internal_infrastructure', RWF_CPT::get_meta( $result['item_id'], 'product' ) );
		$this->assertSame( 'technical_debt', RWF_CPT::get_meta( $result['item_id'], 'item_type' ) );

		$release = RWF_Intake::validate_item_args(
			array(
				'title'       => 'Release',
				'description' => 'Ship it.',
				'source'      => 'support_email',
				'category'    => 'question',
				'item_type'   => 'research_spike',
			)
		);
		$this->assertIsArray( $release );
	}

	/* ---------- 3. Logged-in prefill ---------- */

	public function test_logged_out_visitor_gets_empty_name_and_email() {
		$html = $this->render();
		$this->assertSame( '', (string) $this->input_value( $html, 'rwf_reporter' ) );
		$this->assertSame( '', (string) $this->input_value( $html, 'rwf_customer_email' ) );
	}

	public function test_logged_in_visitor_gets_name_and_email_prefilled() {
		$this->login( 'Jane Customer', 'jane@example.com' );
		$html = $this->render();
		$this->assertSame( 'Jane Customer', $this->input_value( $html, 'rwf_reporter' ) );
		$this->assertSame( 'jane@example.com', $this->input_value( $html, 'rwf_customer_email' ) );
	}

	public function test_prefill_is_escaped() {
		$this->login( '"><script>alert(1)<\/script>', 'x"onfocus="alert(1)' );
		$html = $this->render();
		$this->assertStringNotContainsString( '<script>alert(1)<\/script>', $html );
		$this->assertStringNotContainsString( 'x"onfocus', $html );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $html );
	}

	public function test_posted_values_win_over_prefill_on_rerender() {
		$this->login( 'Jane Customer', 'jane@example.com' );
		$_POST['rwf_reporter']       = 'Janet Other';
		$_POST['rwf_customer_email'] = 'janet@example.com';
		$html = $this->render();
		$this->assertSame( 'Janet Other', $this->input_value( $html, 'rwf_reporter' ) );
		$this->assertSame( 'janet@example.com', $this->input_value( $html, 'rwf_customer_email' ) );
	}

	public function test_empty_posted_value_is_not_replaced_by_prefill() {
		$this->login( 'Jane Customer', 'jane@example.com' );
		$_POST['rwf_reporter']       = '';
		$_POST['rwf_customer_email'] = '';
		$html = $this->render();
		$this->assertSame( '', $this->input_value( $html, 'rwf_reporter' ) );
		$this->assertSame( '', $this->input_value( $html, 'rwf_customer_email' ) );
	}
}
