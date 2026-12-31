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
		$GLOBALS['rwf_test_transients']  = array(); // RG-114 per-IP rate-limit counters.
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

	private function option_labels( $html, $select_name ) {
		$this->assertSame( 1, preg_match( '/<select name="' . preg_quote( $select_name, '/' ) . '"[^>]*>(.*?)<\/select>/s', $html, $m ) );
		preg_match_all( '/<option value="[^"]*"[^>]*>(.*?)<\/option>/s', $m[1], $opts );
		return array_map( function ( $label ) { return html_entity_decode( trim( $label ), ENT_QUOTES, 'UTF-8' ); }, $opts[1] );
	}

	private function selected_option( $html, $select_name ) {
		$this->assertSame( 1, preg_match( '/<select name="' . preg_quote( $select_name, '/' ) . '"[^>]*>(.*?)<\/select>/s', $html, $m ) );
		preg_match_all( '/<option value="([^"]*)"[^>]*selected/', $m[1], $opts );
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

	/* ---------- 4. Public allowlists (Paul, 30 Dec 2026 15:53 SAST) ---------- */

	private function public_products() {
		return array(
			'geo_core'                => 'Geo Core',
			'geocore_pro'             => 'Geo Core Pro',
			'geo_commerce'            => 'Geo Commerce',
			'geo_optimise'            => 'Geo Optimise',
			'decision_cloud'          => 'Decision Cloud',
			'atomic_free'             => 'Atomic Free',
			'atomic_pro'              => 'Atomic Pro',
			'ai_insights'             => 'AI Insights',
			'social_feed_linkedin'    => 'Social Feed for LinkedIn',
			'google_reviews'          => 'Google Reviews',
			'whmcs_bridge'            => 'WHMCS CPT Bridge',
			'managed_maintenance'     => 'WordPress Maintenance',
			'managed_hosting_domains' => 'Managed Hosting & Domains',
			'wordpress_support'       => 'WordPress Support',
		);
	}

	private function public_item_types() {
		return array(
			'support_ticket'  => 'Support Ticket',
			'bug_report'      => 'Bug Report',
			'licence_issue'   => 'Licence & Billing Issue',
			'migration'       => 'Migration',
			'feature_request' => 'Feature Request',
			'security_issue'  => 'Security Issue',
		);
	}

	private function hidden_products() {
		return array( 'reactwoo_core', 'wooaliai', 'licensing_platform', 'api_platform', 'customer_portal', 'reactwoo_website', 'internal_infrastructure' );
	}

	private function hidden_item_types() {
		return array( 'idea', 'ux_ui_issue', 'documentation_request', 'technical_debt', 'research_spike', 'release_task' );
	}

	public function test_registry_keeps_existing_keys_and_labels_and_adds_new_ones() {
		$products = RWF_CPT::get_products();
		$existing = array(
			'reactwoo_core'           => 'ReactWoo Core',
			'wooaliai'                => 'WooAliAI',
			'geocore_pro'             => 'GeoCore Pro',
			'google_reviews'          => 'Google Reviews',
			'whmcs_bridge'            => 'WHMCS Bridge',
			'licensing_platform'      => 'Licensing Platform',
			'api_platform'            => 'API Platform',
			'customer_portal'         => 'Customer Portal',
			'reactwoo_website'        => 'ReactWoo Website',
			'internal_infrastructure' => 'Internal Infrastructure',
			'managed_maintenance'     => 'Managed Maintenance',
		);
		foreach ( $existing as $key => $label ) {
			$this->assertArrayHasKey( $key, $products );
			$this->assertSame( $label, $products[ $key ], "registry label for $key changed" );
		}
		$this->assertSame( array_keys( $existing ), array_slice( array_keys( $products ), 0, count( $existing ) ), 'existing product order changed' );
		foreach ( array_keys( $this->public_products() ) as $key ) {
			$this->assertArrayHasKey( $key, $products, "public product $key missing from registry" );
		}
		$this->assertCount( 21, $products );

		$types = RWF_CPT::get_item_types();
		$existing_types = array(
			'idea'                  => 'Idea',
			'feature_request'       => 'Feature Request',
			'bug_report'            => 'Bug Report',
			'support_ticket'        => 'Support Ticket',
			'ux_ui_issue'           => 'UX/UI Issue',
			'technical_debt'        => 'Technical Debt',
			'security_issue'        => 'Security Issue',
			'documentation_request' => 'Documentation Request',
			'research_spike'        => 'Research Spike',
			'release_task'          => 'Release Task',
		);
		foreach ( $existing_types as $key => $label ) {
			$this->assertArrayHasKey( $key, $types );
			$this->assertSame( $label, $types[ $key ] );
		}
		$this->assertSame( array_keys( $existing_types ), array_slice( array_keys( $types ), 0, count( $existing_types ) ) );
		$this->assertSame( 'Licence & Billing Issue', $types['licence_issue'] );
		$this->assertSame( 'Migration', $types['migration'] );
		$this->assertCount( 12, $types );
	}

	public function test_public_allowlists_partition_the_registries() {
		$this->assertSame( $this->public_products(), RWF_CPT::get_public_intake_products() );
		$this->assertSame( $this->public_item_types(), RWF_CPT::get_public_intake_item_types() );
		$this->assertEqualsCanonicalizing(
			array_keys( RWF_CPT::get_products() ),
			array_merge( array_keys( $this->public_products() ), $this->hidden_products() )
		);
		$this->assertEqualsCanonicalizing(
			array_keys( RWF_CPT::get_item_types() ),
			array_merge( array_keys( $this->public_item_types() ), $this->hidden_item_types() )
		);
	}

	public function test_non_staff_see_exact_public_products_in_order_with_menu_names() {
		foreach ( array( false, true ) as $logged_in ) {
			if ( $logged_in ) {
				$this->login();
			}
			$html   = $this->render();
			$values = $this->option_values( $html, 'rwf_product' );
			$this->assertSame( '', $values[0], 'placeholder stays first' );
			$this->assertSame( array_keys( $this->public_products() ), array_slice( $values, 1 ) );
			$this->assertSame( array_merge( array( 'Select product' ), array_values( $this->public_products() ) ), $this->option_labels( $html, 'rwf_product' ) );
			foreach ( $this->hidden_products() as $hidden ) {
				$this->assertNotContains( $hidden, $values );
			}
		}
	}

	public function test_non_staff_see_exact_public_request_types_in_order_with_support_ticket_default() {
		$html = $this->render();
		$this->assertSame( array_keys( $this->public_item_types() ), $this->option_values( $html, 'rwf_item_type' ) );
		$this->assertSame( array_values( $this->public_item_types() ), $this->option_labels( $html, 'rwf_item_type' ) );
		$this->assertSame( array( 'support_ticket' ), $this->selected_option( $html, 'rwf_item_type' ) );
		foreach ( $this->hidden_item_types() as $hidden ) {
			$this->assertNotContains( $hidden, $this->option_values( $html, 'rwf_item_type' ) );
		}
	}

	public function test_staff_see_every_registered_product_and_type_with_registry_labels() {
		$this->staff();
		$html = $this->render();
		$this->assertSame( array_keys( RWF_CPT::get_products() ), array_slice( $this->option_values( $html, 'rwf_product' ), 1 ) );
		$this->assertSame( array_keys( RWF_CPT::get_item_types() ), $this->option_values( $html, 'rwf_item_type' ) );
		$labels = $this->option_labels( $html, 'rwf_product' );
		$this->assertContains( 'GeoCore Pro', $labels );
		$this->assertContains( 'WHMCS Bridge', $labels );
		$this->assertContains( 'Managed Maintenance', $labels );
		foreach ( array_merge( $this->hidden_products(), array_keys( $this->public_products() ) ) as $key ) {
			$this->assertContains( $key, $this->option_values( $html, 'rwf_product' ) );
		}
		foreach ( array_merge( $this->hidden_item_types(), array_keys( $this->public_item_types() ) ) as $key ) {
			$this->assertContains( $key, $this->option_values( $html, 'rwf_item_type' ) );
		}
	}

	public function public_product_provider() {
		$out = array();
		foreach ( array_keys( $this->public_products() ) as $key ) {
			$out[ $key ] = array( $key );
		}
		return $out;
	}

	public function public_item_type_provider() {
		$out = array();
		foreach ( array_keys( $this->public_item_types() ) as $key ) {
			$out[ $key ] = array( $key );
		}
		return $out;
	}

	public function hidden_product_provider() {
		$out = array();
		foreach ( $this->hidden_products() as $key ) {
			$out[ $key ] = array( $key );
		}
		return $out;
	}

	public function hidden_item_type_provider() {
		$out = array();
		foreach ( $this->hidden_item_types() as $key ) {
			$out[ $key ] = array( $key );
		}
		return $out;
	}

	/**
	 * @dataProvider public_product_provider
	 */
	public function test_non_staff_can_submit_every_public_product( $product ) {
		$redirect = $this->submit( $this->valid_post( array( 'rwf_product' => $product ) ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$id = max( array_keys( $GLOBALS['rwf_test_posts'] ) );
		$this->assertSame( $product, RWF_CPT::get_meta( $id, 'product' ) );
	}

	/**
	 * @dataProvider public_item_type_provider
	 */
	public function test_non_staff_can_submit_every_public_request_type( $type ) {
		$redirect = $this->submit( $this->valid_post( array( 'rwf_item_type' => $type ) ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$id = max( array_keys( $GLOBALS['rwf_test_posts'] ) );
		$this->assertSame( $type, RWF_CPT::get_meta( $id, 'item_type' ) );
	}

	/**
	 * @dataProvider hidden_product_provider
	 */
	public function test_non_staff_cannot_submit_any_hidden_product( $product ) {
		$before   = count( $GLOBALS['rwf_test_posts'] );
		$redirect = $this->submit( $this->valid_post( array( 'rwf_product' => $product ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=internal_option', $redirect );
		$this->assertCount( $before, $GLOBALS['rwf_test_posts'] );
	}

	/**
	 * @dataProvider hidden_item_type_provider
	 */
	public function test_non_staff_cannot_submit_any_hidden_request_type( $type ) {
		$this->login();
		$before   = count( $GLOBALS['rwf_test_posts'] );
		$redirect = $this->submit( $this->valid_post( array( 'rwf_item_type' => $type ) ) );
		$this->assertStringContainsString( 'rwf_intake_error=internal_option', $redirect );
		$this->assertCount( $before, $GLOBALS['rwf_test_posts'] );
	}

	/**
	 * @dataProvider hidden_product_provider
	 */
	public function test_staff_can_submit_every_hidden_product_from_form( $product ) {
		$this->staff();
		$redirect = $this->submit( $this->valid_post( array( 'rwf_product' => $product ) ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$id = max( array_keys( $GLOBALS['rwf_test_posts'] ) );
		$this->assertSame( $product, RWF_CPT::get_meta( $id, 'product' ) );
	}

	/**
	 * @dataProvider hidden_item_type_provider
	 */
	public function test_staff_can_submit_every_hidden_request_type_from_form( $type ) {
		$this->staff();
		$redirect = $this->submit( $this->valid_post( array( 'rwf_item_type' => $type ) ) );
		$this->assertStringContainsString( 'rwf_intake_submitted=1', $redirect );
		$id = max( array_keys( $GLOBALS['rwf_test_posts'] ) );
		$this->assertSame( $type, RWF_CPT::get_meta( $id, 'item_type' ) );
	}

	/**
	 * @dataProvider hidden_product_provider
	 */
	public function test_create_item_still_accepts_every_hidden_product( $product ) {
		$result = RWF_Intake::create_item(
			array(
				'title'       => 'Internal product item',
				'description' => 'Created by trusted server-side code.',
				'source'      => 'developer_note',
				'product'     => $product,
				'notify'      => false,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( $product, RWF_CPT::get_meta( $result['item_id'], 'product' ) );
	}

	/**
	 * @dataProvider hidden_item_type_provider
	 */
	public function test_create_item_still_accepts_every_hidden_request_type( $type ) {
		$result = RWF_Intake::create_item(
			array(
				'title'       => 'Internal type item',
				'description' => 'Created by email intake.',
				'source'      => 'support_email',
				'category'    => 'question',
				'item_type'   => $type,
				'notify'      => false,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( $type, RWF_CPT::get_meta( $result['item_id'], 'item_type' ) );
	}

	public function test_create_item_accepts_new_public_keys_too() {
		$result = RWF_Intake::create_item(
			array(
				'title'       => 'Licence renewal failed',
				'description' => 'Portal request.',
				'source'      => 'customer_portal',
				'category'    => 'question',
				'product'     => 'decision_cloud',
				'item_type'   => 'licence_issue',
				'notify'      => false,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 'decision_cloud', RWF_CPT::get_meta( $result['item_id'], 'product' ) );
		$this->assertSame( 'licence_issue', RWF_CPT::get_meta( $result['item_id'], 'item_type' ) );
	}
}
