<?php
/**
 * Global GitHub webhook secret: verification, blank saves, and settings output.
 *
 * @package ReactWoo_Flow
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'esc_attr' ) ) {
	/**
	 * @param string $text Text.
	 * @return string
	 */
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_textarea' ) ) {
	/**
	 * @param string $text Text.
	 * @return string
	 */
	function esc_textarea( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return string
	 */
	function esc_html__( $text, $domain = 'default' ) {
		return esc_html( $text );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return void
	 */
	function esc_html_e( $text, $domain = 'default' ) {
		echo esc_html( $text );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * @param string $url URL.
	 * @return string
	 */
	function esc_url( $url ) {
		return (string) $url;
	}
}

if ( ! function_exists( 'selected' ) ) {
	/**
	 * @param mixed $selected Selected value.
	 * @param mixed $current  Current value.
	 * @param bool  $display  Whether to echo.
	 * @return string
	 */
	function selected( $selected, $current = true, $display = true ) {
		$result = ( (string) $selected === (string) $current ) ? ' selected="selected"' : '';
		if ( $display && '' !== $result ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return $result;
	}
}

if ( ! function_exists( 'disabled' ) ) {
	/**
	 * @param mixed $disabled Disabled value.
	 * @param mixed $current  Current value.
	 * @param bool  $display  Whether to echo.
	 * @return string
	 */
	function disabled( $disabled, $current = true, $display = true ) {
		$result = ( (bool) $disabled === (bool) $current ) ? ' disabled="disabled"' : '';
		if ( $display && '' !== $result ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return $result;
	}
}

if ( ! function_exists( 'settings_fields' ) ) {
	/**
	 * @param string $option_group Option group.
	 * @return void
	 */
	function settings_fields( $option_group ) {
		echo '<input type="hidden" name="option_page" value="' . esc_attr( $option_group ) . '" />';
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	/**
	 * @param string|null $text Button text.
	 * @return void
	 */
	function submit_button( $text = null ) {
		echo '<button type="submit">' . esc_html( null === $text ? 'Save Changes' : $text ) . '</button>';
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	/**
	 * @param string $path Route path.
	 * @return string
	 */
	function rest_url( $path = '' ) {
		return 'https://reactwoo.example/wp-json/' . ltrim( (string) $path, '/' );
	}
}

/**
 * @covers RWF_Settings
 * @covers RWF_Integration_GitHub
 */
class GitHubGlobalWebhookSecretTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['rwf_test_options']   = array();
		$GLOBALS['rwf_test_post_meta'] = array();
		unset( $_POST[ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET . '_clear' ] );
	}

	protected function tearDown(): void {
		unset( $_POST[ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET . '_clear' ] );
	}

	public function test_verify_webhook_signature_accepts_global_secret() {
		$body   = '{"action":"opened","repository":{"full_name":"reactwoo/flow"}}';
		$secret = 'global-secret';
		$GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] = $secret;
		$signature = 'sha256=' . hash_hmac( 'sha256', $body, $secret );

		$this->assertTrue( RWF_Integration_GitHub::verify_webhook_signature( $body, $signature, 'reactwoo/flow' ) );

		$GLOBALS['rwf_test_options']['rwf_github_product_map'] = array(
			'reactwoo_core' => array(
				'repository'     => 'reactwoo/flow',
				'webhook_secret' => 'row-secret',
			),
		);

		$this->assertTrue( RWF_Integration_GitHub::verify_webhook_signature( $body, $signature, 'reactwoo/flow' ) );
	}

	public function test_verify_webhook_signature_falls_back_to_per_row_secret() {
		$body       = '{"repository":{"full_name":"reactwoo/flow"}}';
		$row_secret = 'row-secret';
		$GLOBALS['rwf_test_options']['rwf_github_product_map'] = array(
			'reactwoo_core' => array(
				'repository'     => 'reactwoo/flow',
				'webhook_secret' => $row_secret,
			),
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $body, $row_secret );

		$GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] = 'different-global-secret';
		$this->assertTrue( RWF_Integration_GitHub::verify_webhook_signature( $body, $signature, 'reactwoo/flow' ) );

		unset( $GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] );
		$this->assertTrue( RWF_Integration_GitHub::verify_webhook_signature( $body, $signature, 'reactwoo/flow' ) );
	}

	public function test_verify_webhook_signature_rejects_wrong_signature() {
		$body = '{"ok":true}';
		$GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] = 'global-secret';
		$GLOBALS['rwf_test_options']['rwf_github_product_map'] = array(
			'reactwoo_core' => array(
				'repository'     => 'reactwoo/flow',
				'webhook_secret' => 'row-secret',
			),
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $body, 'wrong-secret' );

		$this->assertFalse( RWF_Integration_GitHub::verify_webhook_signature( $body, $signature, 'reactwoo/flow' ) );
		$this->assertFalse( RWF_Integration_GitHub::verify_webhook_signature( $body, 'sha256=deadbeef', 'reactwoo/flow' ) );
		$this->assertFalse( RWF_Integration_GitHub::verify_webhook_signature( $body, '', 'reactwoo/flow' ) );
	}

	public function test_webhook_stays_disabled_until_the_enabled_setting_is_yes() {
		$GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] = 'global-secret';
		$this->assertFalse( RWF_Integration_GitHub::is_webhook_enabled() );

		$GLOBALS['rwf_test_options']['rwf_github_webhook_enabled'] = 'yes';
		$this->assertTrue( RWF_Integration_GitHub::is_webhook_enabled() );
	}

	public function test_blank_settings_save_keeps_global_webhook_secret() {
		$GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] = 'kept-secret';

		$this->assertSame( 'kept-secret', RWF_Settings::sanitize_github_global_webhook_secret( '' ) );
		$this->assertSame( 'kept-secret', RWF_Settings::sanitize_github_global_webhook_secret( '   ' ) );
		$this->assertSame( 'kept-secret', $GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] );

		$_POST[ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET . '_clear' ] = '1';
		$this->assertSame( 'replaced-secret', RWF_Settings::sanitize_github_global_webhook_secret( 'replaced-secret' ) );
		$this->assertSame( '', RWF_Settings::sanitize_github_global_webhook_secret( '' ) );
	}

	public function test_saved_global_webhook_secret_never_appears_in_settings_output() {
		$secret = 'rwf-global-webhook-secret-9f3c1a';
		$GLOBALS['rwf_test_options'][ RWF_Settings::GITHUB_GLOBAL_WEBHOOK_SECRET ] = $secret;

		$html = $this->render_settings();

		$this->assertStringNotContainsString( $secret, $html );
		$this->assertStringContainsString( 'A webhook secret is saved.', $html );
		$this->assertStringContainsString( 'Clear the saved webhook secret', $html );
		$this->assertMatchesRegularExpression(
			'/name="rwf_github_global_webhook_secret"[^>]*value=""/',
			$html
		);
		$this->assertStringContainsString( 'placeholder="••••••••"', $html );
	}

	/**
	 * @return string
	 */
	private function render_settings() {
		$integration_summary      = RWF_Integrations::get_configuration_summary();
		$integration_test_results = array();
		$integration_tested_at    = '';

		ob_start();
		include RWF_PLUGIN_DIR . 'admin/views/settings.php';

		return (string) ob_get_clean();
	}
}
