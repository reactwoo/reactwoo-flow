<?php
/**
 * Security finding identity helpers.
 *
 * @package ReactWoo_Flow
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RWF_Security_Finding {
	/**
	 * Build an opaque portal/site-scoped key from trusted, canonical finding identity.
	 *
	 * @param string $portal_id Authenticated canonical portal namespace.
	 * @param int    $site_id Managed site ID.
	 * @param string $finding_id Canonical finding identifier.
	 * @return string|null Key, or null for invalid inputs.
	 */
	public static function dedupe_key( $portal_id, $site_id, $finding_id ) {
		if ( ! is_string( $portal_id ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $portal_id ) ) {
			return null;
		}
		if ( ! is_int( $site_id ) || $site_id <= 0 || $site_id > 9007199254740991 || ! is_string( $finding_id ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $finding_id ) ) {
			return null;
		}

		return 'security:' . hash( 'sha256', $portal_id . ':' . $site_id . ':' . $finding_id );
	}

	/**
	 * Plan internal Flow actions for an accepted Security Core checkpoint.
	 *
	 * The integration caller must authenticate the portal/site, load the
	 * existing checkpoint and item under the same canonical key, and serialize
	 * persistence. This does not perform authentication, storage, status
	 * transitions, notifications or payment. Do not expose to a request.
	 *
	 * @param string $portal_id Trusted portal namespace.
	 * @param int    $site_id Managed site ID.
	 * @param string $finding_id Stable finding ID.
	 * @param array  $projection Trusted Security Core projectFinding result.
	 * @param int|null $last_observed_at Last checkpoint timestamp for this key, milliseconds.
	 * @param string|null $item_status Existing Flow status, null if no linked item.
	 * @param int    $now Current UTC epoch milliseconds.
	 * @return array|null Redacted plan, null if invalid or out of order.
	 */
	public static function plan_workflow_update( $portal_id, $site_id, $finding_id, $projection, $last_observed_at, $item_status, $now ) {
		$key = self::dedupe_key( $portal_id, $site_id, $finding_id );
		if ( null === $key || ! is_array( $projection ) || true !== ( $projection['accepted'] ?? null ) || ! is_int( $now ) || $now < 0 || ( null !== $last_observed_at && ( ! is_int( $last_observed_at ) || $last_observed_at < 0 ) ) ) {
			return null;
		}
		$checkpoint = $projection['checkpoint'] ?? null;
		$decision   = $projection['decision'] ?? null;
		if ( ! is_array( $checkpoint ) || ! in_array( $decision, array( 'open', 'retain', 'reopen', 'resolve', 'review', 'ignore' ), true ) ) {
			return null;
		}
		$state        = $checkpoint['state'] ?? null;
		$observed_at  = $checkpoint['lastObservedAt'] ?? null;
		$valid_until  = $checkpoint['validUntil'] ?? null;
		$needs_review = $checkpoint['reviewRequired'] ?? null;
		if ( ! in_array( $state, array( 'open', 'resolved', 'unconfirmed' ), true ) || ! is_int( $observed_at ) || ! is_int( $valid_until ) ||
			$observed_at < 0 || $observed_at > $now || $valid_until <= $now || $valid_until <= $observed_at || $valid_until > 9007199254740991 ||
			( null !== $last_observed_at && $observed_at <= $last_observed_at ) || $needs_review !== ( 'review' === $decision ) ) {
			return null;
		}
		if ( ( in_array( $decision, array( 'open', 'retain', 'reopen' ), true ) && 'open' !== $state ) ||
			( 'resolve' === $decision && 'resolved' !== $state ) ||
			( 'ignore' === $decision && 'open' === $state ) ) {
			return null;
		}
		if ( null !== $item_status && ( ! is_string( $item_status ) || ! isset( RWF_CPT::get_statuses()[ $item_status ] ) ) ) {
			return null;
		}

		$action = 'record_checkpoint';
		$target = null;
		if ( in_array( $decision, array( 'open', 'retain', 'reopen' ), true ) ) {
			if ( null === $item_status ) {
				// Retry through the existing intake dedupe path; never insert directly.
				$action = 'ensure_item';
			} elseif ( 'reopen' === $decision ) {
				$action = 'record_recurrence';
				if ( in_array( $item_status, array( 'resolved', 'closed', 'duplicate', 'wont_fix' ), true ) ) {
					$action = 'request_triage';
					$target = 'needs_triage';
				} elseif ( 'released' === $item_status ) {
					// The current workflow transition map does not allow direct reopening.
					$action = 'manual_triage';
				}
			} elseif ( in_array( $item_status, array( 'resolved', 'closed', 'duplicate', 'wont_fix', 'released' ), true ) ) {
				// An open risk linked to terminal work needs reconciliation, not silent closure.
				$action = 'manual_triage';
			}
		} elseif ( 'resolve' === $decision ) {
			// Evidence resolution is not a Flow status transition or a commercial approval.
			$action = 'record_verification';
		} elseif ( 'review' === $decision ) {
			$action = 'record_review';
		}

		return array(
			'dedupe_key'       => $key,
			'decision'         => $decision,
			'finding_state'    => $state,
			'observed_at_ms'   => $observed_at,
			'valid_until_ms'   => $valid_until,
			'review_required'  => $needs_review,
			'action'           => $action,
			'target_status'    => $target,
		);
	}
}
