<?php
/**
 * Draft remediation planning for implemented security controls.
 * No agent execution, WordPress writes, routes, notifications or billing.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-finding.php';

final class RWF_Security_Remediation {
	/**
	 * Build a reviewable plan for a current, confirmed open checkpoint.
	 * Scope and checkpoint MUST be loaded from authenticated storage for
	 * the same finding; this method is not authorization or a verifier.
	 * Fixed catalogue content only, never arbitrary evidence or item text.
	 */
	public static function draft( $portal_id, $site_id, $finding_id, $checkpoint, $now ) {
		$key = RWF_Security_Finding::dedupe_key( $portal_id, $site_id, $finding_id );
		if ( null === $key || ! is_array( $checkpoint ) || ! is_int( $now ) || $now < 0 ||
			$now > 9007199254740991 || 'open' !== ( $checkpoint['state'] ?? null ) ||
			false !== ( $checkpoint['reviewRequired'] ?? null ) ) {
			return null;
		}
		$observed = $checkpoint['lastObservedAt'] ?? null;
		$expires = $checkpoint['validUntil'] ?? null;
		if ( ! is_int( $observed ) || ! is_int( $expires ) || $observed < 0 || $observed > $now ||
			$expires <= $now || $expires <= $observed || $expires > 9007199254740991 ) {
			return null;
		}
		$catalogue = self::catalogue();
		if ( ! isset( $catalogue[ $finding_id ] ) ) {
			return null;
		}
		return array(
			'schema' => 'security.remediation-draft/v1',
			'catalogue_revision' => '1',
			'finding_key' => $key,
			'control_id' => $finding_id,
			'observed_at_ms' => $observed,
			'valid_until_ms' => $expires,
			'priority' => 'low',
			'status' => 'draft',
			'coverage' => 'unassessed',
			'estimate_minutes' => null,
			'approval' => 'not_requested',
			'plan' => $catalogue[ $finding_id ],
		);
	}

	/**
	 * Produce arguments for existing provider-neutral RWF_Agent, but do
	 * not execute it. Rebuild from the same current trusted checkpoint,
	 * rather than accepting editable plan text or raw ticket context.
	 * No tenant, site, item ID, timestamps, keys or customer data leave
	 * this boundary. Caller must separately authorize provider use.
	 */
	public static function agent_args( $portal_id, $site_id, $finding_id, $checkpoint, $now ) {
		$draft = self::draft( $portal_id, $site_id, $finding_id, $checkpoint, $now );
		if ( null === $draft ) {
			return null;
		}
		return array(
			'name' => 'Security remediation drafting',
			'agent_type' => 'planning',
			'prompt_template' => 'security-remediation-draft.md',
			'temperature' => 0.2,
			'input_context' => array(
				'control_id' => $draft['control_id'],
				'catalogue_revision' => $draft['catalogue_revision'],
				'priority' => $draft['priority'],
				'baseline' => $draft['plan'],
			),
		);
	}

	private static function catalogue() {
		return array(
			'wp.debug_display_policy' => array(
				'customer_summary' => 'The website configuration may allow debugging messages to be displayed. Reviewing this setting can reduce the risk of unintentionally exposing technical information.',
				'limitation' => 'The observed configuration does not establish that any information was exposed or that the site was compromised.',
				'dependencies' => array(
					'Confirm the environment and effective debug policy with the site administrator.',
					'Confirm approved access, a recoverable configuration backup and an appropriate change window.',
					'Check whether protected error logging is required for operational diagnostics.',
				),
				'actions' => array(
					'Review the effective debug display policy and confirm the intended production configuration.',
					'If approved and compatible, disable public debug display while retaining protected logging if needed.',
					'Record the specific approved change and its verification evidence in the internal work item.',
				),
				'risks' => array( 'A configuration error can interrupt the website.', 'Disabling required diagnostics can impede troubleshooting.' ),
				'rollback' => array( 'Restore the backed-up configuration if the site fails regression checks.', 'Re-test site availability and record the unresolved security finding if rollback was necessary.' ),
				'verification' => array( 'Obtain a fresh authenticated observation of the same effective debug-display control.', 'Check key public pages and administrator access for regressions.', 'Only trusted positive verification may resolve the evidence finding; operational closure is separate.' ),
			),
			'wp.file_edit_policy' => array(
				'customer_summary' => 'The website configuration does not disable WordPress dashboard file editing. Restricting this capability can reduce opportunities for unintended code changes.',
				'limitation' => 'This configuration recommendation does not prove unauthorized access, file modification or compromise.',
				'dependencies' => array(
					'Confirm the effective file-edit policy and existing administrative workflow.',
					'Confirm approved access, a recoverable configuration backup and a supported alternative for necessary code changes.',
					'Check that the restriction will not interfere with agreed maintenance responsibilities.',
				),
				'actions' => array(
					'Review the effective file-editing policy and document compatibility with administrator workflows.',
					'If approved, disable dashboard file editing using the supported configuration mechanism.',
					'Record the approved change and verification evidence in the internal work item.',
				),
				'risks' => array( 'A configuration error can interrupt the website.', 'Administrators may need a different approved workflow for code changes.' ),
				'rollback' => array( 'Restore the backed-up configuration if an agreed essential workflow fails.', 'Re-test website and administrator access and record the finding as unresolved if reverted.' ),
				'verification' => array( 'Obtain a fresh authenticated observation of the same effective file-edit policy.', 'Confirm required administration and maintenance workflows remain available.', 'Only trusted positive verification may resolve the evidence finding; operational closure is separate.' ),
			),
		);
	}
}
