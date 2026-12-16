<?php
/**
 * Main plugin orchestrator.
 *
 * @package ReactWoo_Flow
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads and wires the ReactWoo Flow components.
 */
final class RWF_Plugin {
	/**
	 * Plugin instance.
	 *
	 * @var RWF_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Return the singleton instance.
	 *
	 * @return RWF_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Run plugin hooks.
	 */
	public function run() {
		$this->load_dependencies();

		RWF_CPT::init();
		RWF_Capabilities::init();
		RWF_Settings::init();
		RWF_Admin::init();
		RWF_REST::init();
		RWF_Intake::init();
		RWF_Email_Intake::init();
		RWF_Incident_Queue::init();

		add_action( 'init', array( 'RWF_Updater', 'init' ), 0 );
	}

	/**
	 * Load required classes.
	 */
	private function load_dependencies() {
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-capabilities.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-cpt.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-settings.php';
		require_once RWF_PLUGIN_DIR . 'includes/providers/interface-rwf-provider.php';
		require_once RWF_PLUGIN_DIR . 'includes/providers/class-rwf-provider-openai.php';
		require_once RWF_PLUGIN_DIR . 'includes/providers/class-rwf-provider-anthropic.php';
		require_once RWF_PLUGIN_DIR . 'includes/providers/class-rwf-provider-cursor-mcp.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-agent.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-ai.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-handoff-markdown.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-uploads.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-rest.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-admin.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-intake.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-email-intake.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-incident-queue.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-updater.php';
		require_once RWF_PLUGIN_DIR . 'includes/integrations/class-rwf-integration-http.php';
		require_once RWF_PLUGIN_DIR . 'includes/integrations/class-rwf-integration-jira.php';
		require_once RWF_PLUGIN_DIR . 'includes/integrations/class-rwf-integration-github.php';
		require_once RWF_PLUGIN_DIR . 'includes/integrations/class-rwf-integration-confluence.php';
		require_once RWF_PLUGIN_DIR . 'includes/integrations/class-rwf-integration-cursor-mcp.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-automation.php';
		require_once RWF_PLUGIN_DIR . 'includes/class-rwf-integrations.php';
	}

	/**
	 * Prevent direct construction.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Prevent unserialization.
	 */
	public function __wakeup() {
		throw new Exception( 'Cannot unserialize singleton.' );
	}
}
